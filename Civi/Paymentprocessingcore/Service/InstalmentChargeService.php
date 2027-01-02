<?php

namespace Civi\Paymentprocessingcore\Service;

use Civi\Core\Transaction\Manager;
use Civi\Paymentprocessingcore\DTO\ChargeInstalmentItem;
use Civi\Paymentprocessingcore\Event\ChargeInstalmentBatchEvent;
use Civi\Paymentprocessingcore\Helper\DebugLoggerTrait;
use Civi\Paymentprocessingcore\Helper\InstalmentRetrySchedule;
use CRM_Paymentprocessingcore_BAO_PaymentAttempt as PaymentAttemptBAO;

/**
 * Service to charge due instalment contributions.
 *
 * Selects eligible contributions, creates/manages PaymentAttempt records,
 * and dispatches Symfony events for processor-specific charging.
 *
 * This service handles the core logic while payment processor extensions
 * (Stripe, GoCardless, etc.) subscribe to the ChargeInstalmentBatchEvent
 * to perform the actual payment API calls.
 */
class InstalmentChargeService {

  use DebugLoggerTrait;

  /**
   * Failed instalments in a row after which a recurring contribution is not charged any more.
   */
  public const DEFAULT_MAX_RETRY_COUNT = 3;

  /**
   * Days to wait before each retry of a failed instalment.
   */
  public const DEFAULT_RETRY_DAYS = [3, 5, 7];

  /**
   * Charge due instalments for specified processor types.
   *
   * Processes each processor type sequentially to avoid OOM issues.
   * Each processor type charges up to batchSize contributions.
   *
   * @param array<string> $processorTypes
   *   Payment processor type names (e.g., ["Stripe", "GoCardless"]).
   *   Must be explicitly specified - no "all" default.
   * @param int $batchSize
   *   Maximum number of records to process PER processor type.
   * @param int $maxRetryCount
   *   Maximum failure count before skipping recurring contribution.
   * @param array<int> $retryDays
   *   Days to wait before each retry of a failed instalment. No days means no retries.
   *
   * @return array{charged: int, unconfirmed: int, failed: int, skipped: int, errored: int, processors_processed: array<string>, message: string}
   *   Summary of processing results.
   */
  public function chargeInstalments(array $processorTypes, int $batchSize, int $maxRetryCount, array $retryDays = self::DEFAULT_RETRY_DAYS): array {
    $retrySchedule = new InstalmentRetrySchedule($retryDays);

    $this->logDebug('InstalmentChargeService::chargeInstalments: Starting', [
      'processorTypes' => $processorTypes,
      'batchSize' => $batchSize,
      'maxRetryCount' => $maxRetryCount,
      'retryDays' => $retryDays,
    ]);

    $totalSummary = [
      'charged' => 0,
      'unconfirmed' => 0,
      'failed' => 0,
      'skipped' => 0,
      'errored' => 0,
      'processors_processed' => [],
    ];

    // Process each processor type sequentially to avoid OOM.
    foreach ($processorTypes as $processorType) {
      $result = $this->chargeInstalmentsByProcessor($processorType, $batchSize, $maxRetryCount, $retrySchedule);

      // Aggregate results.
      $totalSummary['charged'] += $result['charged'];
      $totalSummary['unconfirmed'] += $result['unconfirmed'];
      $totalSummary['failed'] += $result['failed'];
      $totalSummary['skipped'] += $result['skipped'];
      $totalSummary['errored'] += $result['errored'];
      $totalSummary['processors_processed'][] = $processorType;

      $this->logDebug('InstalmentChargeService::chargeInstalments: Processor completed', [
        'processorType' => $processorType,
        'result' => $result,
      ]);

      // Memory is freed after each processor's batch is processed.
    }

    $totalSummary['message'] = sprintf(
      'Processed %d processor type(s): %d charged, %d not confirmed yet, %d failed, %d skipped, %d errors.',
      count($totalSummary['processors_processed']),
      $totalSummary['charged'],
      $totalSummary['unconfirmed'],
      $totalSummary['failed'],
      $totalSummary['skipped'],
      $totalSummary['errored']
    );

    $this->logDebug('InstalmentChargeService::chargeInstalments: Completed', $totalSummary);

    return $totalSummary;
  }

  /**
   * Charge due instalments for a single processor type.
   *
   * @param string $processorType
   *   Payment processor type name (e.g., "Stripe").
   * @param int $batchSize
   *   Maximum number of records to process.
   * @param int $maxRetryCount
   *   Maximum failure count before skipping recurring contribution.
   * @param \Civi\Paymentprocessingcore\Helper\InstalmentRetrySchedule $retrySchedule
   *   When failed instalments are tried again.
   *
   * @return array{charged: int, unconfirmed: int, failed: int, skipped: int, errored: int}
   *   Summary of processing results for this processor.
   */
  private function chargeInstalmentsByProcessor(string $processorType, int $batchSize, int $maxRetryCount, InstalmentRetrySchedule $retrySchedule): array {
    $summary = [
      'charged' => 0,
      'unconfirmed' => 0,
      'failed' => 0,
      'skipped' => 0,
      'errored' => 0,
    ];

    // Step 1: Select contributions to charge.
    $contributions = $this->getEligibleContributions($processorType, $batchSize, $maxRetryCount, $retrySchedule);

    $this->logDebug('InstalmentChargeService::chargeInstalmentsByProcessor: Found eligible contributions', [
      'processorType' => $processorType,
      'count' => count($contributions),
    ]);

    if (empty($contributions)) {
      return $summary;
    }

    // Step 2: Charge the contributions one by one, so an error, a timeout or a crash only affects the
    // current one. The ones that were not reached have no claimed attempt, and are charged by the next run.
    $attemptIds = [];
    foreach ($contributions as $contrib) {
      $openTransaction = Manager::singleton()->getFrame();
      try {
        $item = $this->claimContribution($contrib, $processorType, $retrySchedule);
        if ($item === NULL) {
          $summary['skipped']++;
          continue;
        }

        $event = new ChargeInstalmentBatchEvent($processorType, [$item->contributionId => $item], $maxRetryCount);
        \Civi::dispatcher()->dispatch(ChargeInstalmentBatchEvent::NAME, $event);
        $attemptIds[] = $item->paymentAttemptId;
      }
      catch (\Throwable $e) {
        \Civi::log()->error('InstalmentChargeService: Error charging contribution', [
          'contributionId' => $contrib['id'],
          'error' => $e->getMessage(),
        ]);
        $summary['errored']++;
        if (Manager::singleton()->getFrame() !== $openTransaction) {
          // CiviCRM did not close its transaction, so records of further charges could be lost.
          throw $e;
        }
      }
    }

    return array_merge($summary, $this->countResults($attemptIds));
  }

  /**
   * Claim a contribution, so no other run charges it.
   *
   * @param array<string, mixed> $contrib
   *   Contribution record.
   * @param string $processorType
   *   Payment processor type name.
   * @param \Civi\Paymentprocessingcore\Helper\InstalmentRetrySchedule $retrySchedule
   *   When failed instalments are tried again.
   *
   * @return \Civi\Paymentprocessingcore\DTO\ChargeInstalmentItem|null
   *   The item to charge, or NULL if the contribution can't be claimed.
   */
  private function claimContribution(array $contrib, string $processorType, InstalmentRetrySchedule $retrySchedule): ?ChargeInstalmentItem {
    // Extract typed values from contribution record.
    $contribId = is_int($contrib['id']) ? $contrib['id'] : 0;
    $totalAmount = is_float($contrib['total_amount']) ? $contrib['total_amount'] : 0.0;
    $paidAmount = is_float($contrib['paid_amount']) ? $contrib['paid_amount'] : 0.0;

    // Looked up here and not for the whole batch, as another run may have claimed it since this one started.
    $existingAttempt = PaymentAttemptBAO::findByContributionId($contribId);
    $firstTry = $this->getFirstTry($existingAttempt, $contrib);
    $retryNumber = 0;
    if ($existingAttempt !== NULL && $existingAttempt['status'] === 'failed') {
      $retryNumber = $this->claimRetry($existingAttempt, $contrib, $retrySchedule);
      if ($retryNumber === NULL) {
        return NULL;
      }
      $paymentAttemptId = self::toInt($existingAttempt['id']);
    }
    else {
      $paymentAttemptId = $this->getOrCreatePaymentAttempt($contrib, $existingAttempt, $processorType);
      if ($paymentAttemptId === NULL) {
        return NULL;
      }

      // Atomic transition pending -> processing.
      if (!PaymentAttemptBAO::updateStatusAtomic($paymentAttemptId, 'pending', 'processing')) {
        // Another worker claimed it.
        $this->logDebug('InstalmentChargeService: Atomic transition failed', [
          'contributionId' => $contribId,
          'paymentAttemptId' => $paymentAttemptId,
        ]);
        return NULL;
      }
    }

    return new ChargeInstalmentItem(
      contributionId: $contribId,
      paymentAttemptId: $paymentAttemptId,
      recurringContributionId: is_int($contrib['contribution_recur_id']) ? $contrib['contribution_recur_id'] : 0,
      contactId: is_int($contrib['contact_id']) ? $contrib['contact_id'] : 0,
      amount: $totalAmount - $paidAmount,
      currency: is_string($contrib['currency']) ? $contrib['currency'] : '',
      paymentTokenId: is_int($contrib['payment_token_id']) ? $contrib['payment_token_id'] : 0,
      paymentProcessorId: is_int($contrib['payment_processor_id']) ? $contrib['payment_processor_id'] : 0,
      retryNumber: $retryNumber,
      nextRetryDate: $retrySchedule->getNextRetryDate($firstTry, 'now'),
    );
  }

  /**
   * Claim a failed attempt whose retry is due, so no other run tries it again.
   *
   * @param array<string, mixed> $attempt
   *   The failed PaymentAttempt.
   * @param array<string, mixed> $contrib
   *   Contribution record.
   * @param \Civi\Paymentprocessingcore\Helper\InstalmentRetrySchedule $retrySchedule
   *   When failed instalments are tried again.
   *
   * @return int|null
   *   Number of the retry, or NULL if it isn't due or another run claimed it.
   */
  private function claimRetry(array $attempt, array $contrib, InstalmentRetrySchedule $retrySchedule): ?int {
    $firstTry = $this->getFirstTry($attempt, $contrib);
    $lastTry = $this->getLastTry($attempt, $contrib);
    if (!$retrySchedule->isRetryDue($firstTry, $lastTry)) {
      return NULL;
    }

    if (!PaymentAttemptBAO::startRetry(self::toInt($attempt['id']), self::toString($attempt['updated_date']))) {
      $this->logDebug('InstalmentChargeService: Retry claimed by another run', [
        'contributionId' => $contrib['id'],
        'paymentAttemptId' => $attempt['id'],
      ]);
      return NULL;
    }

    // The count is of instalments that failed in a row, not of tries: otherwise the retries of one
    // instalment would stop the whole recurring contribution. If this try fails, it is added again.
    \CRM_Core_DAO::executeQuery(
      'UPDATE civicrm_contribution_recur SET failure_count = failure_count - 1 WHERE id = %1 AND failure_count > 0',
      [1 => [self::toInt($contrib['contribution_recur_id']), 'Integer']]
    );

    return $retrySchedule->getNextRetryNumber($firstTry, $lastTry);
  }

  /**
   * Get the date of the first try of an instalment.
   *
   * "Pay now" can create the attempt before the instalment is due, and the job doesn't try it before that.
   *
   * @param array<string, mixed>|null $attempt
   *   The PaymentAttempt, or NULL if the instalment was not tried yet.
   * @param array<string, mixed> $contrib
   *   Contribution record.
   *
   * @return string
   *   Date and time.
   */
  private function getFirstTry(?array $attempt, array $contrib): string {
    if ($attempt === NULL) {
      return date('Y-m-d H:i:s');
    }

    return max(self::toString($attempt['created_date']), self::toString($contrib['receive_date']));
  }

  /**
   * Get the date of the last try of an instalment.
   *
   * @param array<string, mixed> $attempt
   *   The PaymentAttempt. It is not changed any more after it has failed.
   * @param array<string, mixed> $contrib
   *   Contribution record.
   *
   * @return string
   *   Date and time.
   */
  private function getLastTry(array $attempt, array $contrib): string {
    return max(self::toString($attempt['updated_date']), $this->getFirstTry($attempt, $contrib));
  }

  /**
   * Count the payments by what happened to each of them.
   *
   * @param array<int> $attemptIds
   *   The PaymentAttempts that were sent to the processor.
   *
   * @return array{charged: int, unconfirmed: int, failed: int}
   *   Unconfirmed payments are the ones the processor has not answered for yet.
   */
  private function countResults(array $attemptIds): array {
    $counts = [];
    if ($attemptIds !== []) {
      $counts = array_count_values(\Civi\Api4\PaymentAttempt::get(FALSE)
        ->addSelect('status')
        ->addWhere('id', 'IN', $attemptIds)
        ->execute()
        ->column('status'));
    }

    return [
      'charged' => $counts['completed'] ?? 0,
      'unconfirmed' => $counts['processing'] ?? 0,
      'failed' => ($counts['failed'] ?? 0) + ($counts['cancelled'] ?? 0),
    ];
  }

  /**
   * Get contributions eligible for charging.
   *
   * Selection criteria:
   * - contribution_status_id IN (Pending, Partially Paid)
   * - total_amount - paid_amount > 0
   * - receive_date <= CURRENT_DATE()
   * - contribution_recur_id IS NOT NULL
   * - Parent recurring: status != Cancelled, payment_token_id IS NOT NULL
   * - contribution_recur.failure_count <= max_retry_count
   * - Contact is not deceased and not in the trash
   * - No PaymentAttempt with status IN ('processing', 'completed', 'cancelled')
   * - No failed PaymentAttempt, unless its next retry is due
   * - Filter by payment_processor_type.name = processorType
   *
   * @param string $processorType
   *   Payment processor type name.
   * @param int $batchSize
   *   Maximum number of records to return.
   * @param int $maxRetryCount
   *   Maximum failure count allowed.
   * @param \Civi\Paymentprocessingcore\Helper\InstalmentRetrySchedule|null $retrySchedule
   *   When failed instalments are tried again. NULL for the default days.
   *
   * @return array<int, array<string, mixed>>
   *   Array of contribution records.
   */
  public function getEligibleContributions(string $processorType, int $batchSize, int $maxRetryCount, ?InstalmentRetrySchedule $retrySchedule = NULL): array {
    // Get contribution IDs that have blocking PaymentAttempts.
    $blockingAttemptContribIds = $this->getContributionIdsWithBlockingAttempts($retrySchedule ?? new InstalmentRetrySchedule(self::DEFAULT_RETRY_DAYS));

    // Use API4 with explicit joins for multi-level relationships.
    // Implicit FK paths don't work reliably for 4+ level deep joins.
    $query = \Civi\Api4\Contribution::get(FALSE)
      ->addSelect(
        'id',
        'contact_id',
        'total_amount',
        'paid_amount',
        'currency',
        'receive_date',
        'contribution_recur_id',
        'cr.payment_token_id',
        'pt.payment_processor_id'
      )
      ->addJoin(
        'ContributionRecur AS cr',
        'INNER',
        NULL,
        ['contribution_recur_id', '=', 'cr.id']
      )
      ->addJoin(
        'PaymentToken AS pt',
        'INNER',
        NULL,
        ['cr.payment_token_id', '=', 'pt.id']
      )
      ->addJoin(
        'PaymentProcessor AS pp',
        'INNER',
        NULL,
        ['pt.payment_processor_id', '=', 'pp.id']
      )
      ->addJoin(
        'PaymentProcessorType AS ppt',
        'INNER',
        NULL,
        ['pp.payment_processor_type_id', '=', 'ppt.id']
      )
      ->addWhere('contribution_status_id:name', 'IN', ['Pending', 'Partially paid'])
      ->addWhere('receive_date', '<=', 'now')
      ->addWhere('cr.contribution_status_id:name', '!=', 'Cancelled')
      ->addWhere('cr.payment_token_id', 'IS NOT NULL')
      ->addWhere('contact_id.is_deceased', '=', FALSE)
      ->addWhere('contact_id.is_deleted', '=', FALSE)
      // Handle NULL failure_count (treat as 0) - OR condition for NULL-safe comparison.
      ->addClause('OR', ['cr.failure_count', '<=', $maxRetryCount], ['cr.failure_count', 'IS NULL'])
      ->addWhere('ppt.name', '=', $processorType)
      ->addOrderBy('receive_date', 'ASC')
      ->setLimit($batchSize);

    // Exclude contributions with blocking PaymentAttempts.
    if (!empty($blockingAttemptContribIds)) {
      $query->addWhere('id', 'NOT IN', $blockingAttemptContribIds);
    }

    $contributions = $query->execute();

    $results = [];
    foreach ($contributions as $contrib) {
      if (!is_array($contrib)) {
        continue;
      }

      $id = intval($contrib['id'] ?? 0);
      $contactId = intval($contrib['contact_id'] ?? 0);
      $totalAmount = floatval($contrib['total_amount'] ?? 0);
      $paidAmount = floatval($contrib['paid_amount'] ?? 0);
      $currency = strval($contrib['currency'] ?? '');
      $recurId = intval($contrib['contribution_recur_id'] ?? 0);
      $tokenId = intval($contrib['cr.payment_token_id'] ?? 0);
      $processorId = intval($contrib['pt.payment_processor_id'] ?? 0);

      // Only include if there's an outstanding balance.
      if ($totalAmount - $paidAmount <= 0) {
        continue;
      }

      $results[] = [
        'id' => $id,
        'contact_id' => $contactId,
        'total_amount' => $totalAmount,
        'currency' => $currency,
        'receive_date' => strval($contrib['receive_date'] ?? ''),
        'contribution_recur_id' => $recurId,
        'paid_amount' => $paidAmount,
        'payment_token_id' => $tokenId,
        'payment_processor_id' => $processorId,
      ];
    }

    return $results;
  }

  /**
   * Get contribution IDs that have blocking PaymentAttempts.
   *
   * A blocking attempt is one that is not pending, and not a failed one whose retry is due. The others
   * are not charged, so they must not take up places in the batch either.
   *
   * @param \Civi\Paymentprocessingcore\Helper\InstalmentRetrySchedule $retrySchedule
   *   When failed instalments are tried again.
   *
   * @return array<int>
   *   Array of contribution IDs.
   */
  private function getContributionIdsWithBlockingAttempts(InstalmentRetrySchedule $retrySchedule): array {
    $attempts = \Civi\Api4\PaymentAttempt::get(FALSE)
      ->addSelect('contribution_id')
      ->addWhere('status', 'IN', ['processing', 'completed', 'failed', 'cancelled'])
      ->execute();

    $ids = [];
    foreach ($attempts as $attempt) {
      if (!is_array($attempt)) {
        continue;
      }
      if (isset($attempt['contribution_id'])) {
        $ids[] = intval($attempt['contribution_id']);
      }
    }

    return array_values(array_diff($ids, $this->getContributionIdsToRetry($retrySchedule)));
  }

  /**
   * Get contribution IDs that failed and whose next retry is due.
   *
   * @param \Civi\Paymentprocessingcore\Helper\InstalmentRetrySchedule $retrySchedule
   *   When failed instalments are tried again.
   *
   * @return array<int>
   *   Array of contribution IDs.
   */
  private function getContributionIdsToRetry(InstalmentRetrySchedule $retrySchedule): array {
    $oldestLastTry = $retrySchedule->getOldestLastTry();
    if ($oldestLastTry === NULL) {
      return [];
    }

    $attempts = \Civi\Api4\PaymentAttempt::get(FALSE)
      ->addSelect('contribution_id', 'created_date', 'updated_date', 'contribution_id.receive_date')
      ->addWhere('status', '=', 'failed')
      ->addClause('OR', ['updated_date', '>=', $oldestLastTry], ['contribution_id.receive_date', '>=', $oldestLastTry])
      ->execute();

    $ids = [];
    foreach ($attempts as $attempt) {
      if (!is_array($attempt)) {
        continue;
      }
      $contrib = ['receive_date' => $attempt['contribution_id.receive_date'] ?? ''];
      if ($retrySchedule->isRetryDue($this->getFirstTry($attempt, $contrib), $this->getLastTry($attempt, $contrib))) {
        $ids[] = self::toInt($attempt['contribution_id'] ?? 0);
      }
    }

    return $ids;
  }

  /**
   * Cast a value from a database record to int.
   *
   * @param mixed $value
   *   The value.
   */
  private static function toInt($value): int {
    return is_numeric($value) ? (int) $value : 0;
  }

  /**
   * Cast a value from a database record to string.
   *
   * @param mixed $value
   *   The value.
   */
  private static function toString($value): string {
    return is_scalar($value) ? (string) $value : '';
  }

  /**
   * Get or create PaymentAttempt for a contribution.
   *
   * Returns the PaymentAttempt ID if it's in 'pending' status (new or existing).
   * Returns NULL if the attempt exists with a non-pending status.
   *
   * @param array<string, mixed> $contribution
   *   Contribution record.
   * @param array<string, mixed>|null $existingAttempt
   *   Existing PaymentAttempt or NULL.
   * @param string $processorType
   *   Payment processor type name.
   *
   * @return int|null
   *   PaymentAttempt ID or NULL if not eligible.
   */
  private function getOrCreatePaymentAttempt(array $contribution, ?array $existingAttempt, string $processorType): ?int {
    if ($existingAttempt !== NULL) {
      // Check if existing attempt is in pending status.
      if ($existingAttempt['status'] !== 'pending') {
        $this->logDebug('InstalmentChargeService: Skipping non-pending attempt', [
          'contributionId' => $contribution['id'],
          'status' => $existingAttempt['status'],
        ]);
        return NULL;
      }
      $attemptId = $existingAttempt['id'] ?? 0;
      return is_int($attemptId) ? $attemptId : (is_string($attemptId) ? intval($attemptId) : 0);
    }

    // Create new PaymentAttempt with pending status.
    $attempt = PaymentAttemptBAO::create([
      'contribution_id' => $contribution['id'],
      'contact_id' => $contribution['contact_id'],
      'payment_processor_id' => $contribution['payment_processor_id'],
      'processor_type' => strtolower($processorType),
      'status' => 'pending',
    ]);

    if (is_null($attempt)) {
      return NULL;
    }

    return intval($attempt->id);
  }

}
