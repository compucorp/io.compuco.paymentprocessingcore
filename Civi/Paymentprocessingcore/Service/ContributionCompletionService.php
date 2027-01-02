<?php

namespace Civi\Paymentprocessingcore\Service;

use Civi\Api4\Contribution;
use Civi\Api4\ContributionPage;
use Civi\Api4\PaymentAttempt;
use Civi\Paymentprocessingcore\Exception\ContributionCompletionException;

/**
 * Service for completing contributions with payment processor transaction details.
 *
 * Generic service shared across all payment processors (Stripe, GoCardless, etc.).
 * Ensures idempotent completion (safe to call multiple times).
 *
 * @package Civi\Paymentprocessingcore\Service
 */
class ContributionCompletionService {

  /**
   * Record a processor payment against a contribution, and complete it when it is paid in full.
   *
   * The contribution can be Pending or Partially paid. A contribution that is already owed (pay
   * later, or part paid) gets a payment for the amount that was taken. If that amount does not
   * cover what is owed, the contribution stays Partially paid.
   *
   * This method is idempotent - calling it multiple times with the same
   * contribution will not create duplicate accounting entries.
   *
   * @param int $contributionId CiviCRM contribution ID
   * @param string $transactionId Payment processor transaction ID (e.g., Stripe charge ID ch_..., GoCardless payment ID pm_...)
   * @param float|null $feeAmount Optional fee amount charged by payment processor
   * @param bool|null $sendReceipt Whether to send email receipt. If NULL, will check the contribution page setting, or the recurring contribution setting when there is no page. Default: NULL
   * @param int|null $paymentProcessorId Payment processor that took the payment. If NULL, it is resolved from the
   *   contribution's payment attempts or its recurring contribution. Recording it on the financial transaction is what
   *   allows downstream features (for example Finance Extras refunds) to know which processor to refund through.
   * @param float|null $amount Amount the payment processor took. If NULL, it is what is still owed. Only used for
   *   contributions that are already owed: any other contribution is always completed for its total.
   *
   * @return array<string, mixed> Completion result with keys: 'success' => TRUE, 'contribution_id' => int, 'already_completed' => bool
   *
   * @phpstan-return array{success: true, contribution_id: int, already_completed: bool}
   *
   * @throws \Civi\Paymentprocessingcore\Exception\ContributionCompletionException If completion fails
   */
  public function complete(int $contributionId, string $transactionId, ?float $feeAmount = NULL, ?bool $sendReceipt = NULL, ?int $paymentProcessorId = NULL, ?float $amount = NULL): array {
    $contribution = $this->getContribution($contributionId);

    // Check if already completed (idempotency)
    if ($this->isAlreadyCompleted($contribution, $transactionId) || $this->isPaymentRecorded($contributionId, $transactionId)) {
      return [
        'success' => TRUE,
        'contribution_id' => $contributionId,
        'already_completed' => TRUE,
      ];
    }

    // Validate contribution status
    if (!$this->isPending($contribution) && !$this->isPartiallyPaid($contribution)) {
      throw new ContributionCompletionException(
        "Cannot complete contribution {$contributionId}: status is '{$contribution['contribution_status_id:name']}', expected 'Pending' or 'Partially paid'",
        ['contribution_id' => $contributionId, 'status' => $contribution['contribution_status_id:name']]
      );
    }

    // Determine receipt setting
    if ($sendReceipt === NULL) {
      $sendReceipt = $this->shouldSendReceipt($contribution);
    }

    if ($paymentProcessorId === NULL) {
      $paymentProcessorId = $this->resolvePaymentProcessorId($contribution);
    }

    $isRecordedNow = TRUE;
    $amount ??= $this->getOutstandingAmount($contributionId);
    if ($this->isAlreadyOwed($contribution) && ($amount > 0 || !$this->isFree($contribution))) {
      $isRecordedNow = $this->recordPayment($contribution, $transactionId, $amount, $feeAmount, $sendReceipt, $paymentProcessorId);
    }
    else {
      $this->completeTransaction($contribution, $transactionId, $feeAmount, $sendReceipt, $paymentProcessorId);
    }

    $this->resetFailureCount($contribution);

    return [
      'success' => TRUE,
      'contribution_id' => $contributionId,
      'already_completed' => !$isRecordedNow,
    ];
  }

  /**
   * Start the recurring contribution's count of failures again, as it is the count since the last success.
   *
   * One that failed too often, and is not charged any more, stays like that. Otherwise everything that
   * became due in the meantime would be charged at once.
   *
   * @param array $contribution Contribution data
   *
   * @phpstan-param array<string, mixed> $contribution
   */
  private function resetFailureCount(array $contribution): void {
    $recurId = is_numeric($contribution['contribution_recur_id'] ?? NULL) ? (int) $contribution['contribution_recur_id'] : 0;
    if ($recurId === 0) {
      return;
    }

    \CRM_Core_DAO::executeQuery(
      'UPDATE civicrm_contribution_recur SET failure_count = 0 WHERE id = %1 AND failure_count BETWEEN 1 AND %2',
      [1 => [$recurId, 'Integer'], 2 => [$this->getMaxFailureCount(), 'Integer']]
    );
  }

  /**
   * Get the highest count of failures with which a recurring contribution is still charged.
   *
   * It is a parameter of the charge job, so each site can have its own.
   */
  private function getMaxFailureCount(): int {
    $parameters = \CRM_Core_DAO::singleValueQuery(
      "SELECT parameters FROM civicrm_job WHERE api_entity = 'InstalmentCharge' AND api_action = 'run' ORDER BY is_active DESC, id LIMIT 1"
    );

    return is_string($parameters) && preg_match('/^\s*max_retry_count\s*=\s*(\d+)/m', $parameters, $matches) === 1
      ? (int) $matches[1]
      : InstalmentChargeService::DEFAULT_MAX_RETRY_COUNT;
  }

  /**
   * Get contribution by ID.
   *
   * @param int $contributionId Contribution ID
   *
   * @return array Contribution data
   *
   * @throws \Civi\Paymentprocessingcore\Exception\ContributionCompletionException If contribution not found
   */
  private function getContribution(int $contributionId): array {
    try {
      $contribution = Contribution::get(FALSE)
        ->addSelect('id', 'contribution_status_id:name', 'is_pay_later', 'total_amount', 'currency', 'financial_type_id', 'contribution_page_id', 'trxn_id', 'contribution_recur_id', 'contribution_recur_id.payment_processor_id', 'contribution_recur_id.is_email_receipt')
        ->addWhere('id', '=', $contributionId)
        ->execute()
        ->first();

      if (!$contribution) {
        throw new ContributionCompletionException(
          "Contribution not found: {$contributionId}",
          ['contribution_id' => $contributionId]
        );
      }

      return $contribution;
    }
    catch (\Exception $e) {
      if ($e instanceof ContributionCompletionException) {
        throw $e;
      }
      throw new ContributionCompletionException(
        "Failed to load contribution {$contributionId}: " . $e->getMessage(),
        ['contribution_id' => $contributionId, 'error' => $e->getMessage()],
        $e
      );
    }
  }

  /**
   * Work out which payment processor took the payment.
   *
   * Callers that know the processor should pass it in. When they do not, the payment attempt recorded for the
   * contribution is the most reliable source, since every processor that uses this service records one. Recurring
   * contributions carry the processor themselves, so they are used as a second source.
   *
   * A contribution can only have one payment attempt - contribution_id is unique on the table.
   *
   * Resolution never blocks completion: if it fails, the contribution still completes, only without the processor
   * recorded on the financial transaction.
   *
   * @param array $contribution Contribution data
   *
   * @phpstan-param array<string, mixed> $contribution
   *
   * @return int|null Payment processor ID, or NULL when it cannot be determined
   */
  private function resolvePaymentProcessorId(array $contribution): ?int {
    try {
      $attempt = PaymentAttempt::get(FALSE)
        ->addSelect('payment_processor_id')
        ->addWhere('contribution_id', '=', $contribution['id'])
        ->addWhere('payment_processor_id', 'IS NOT NULL')
        ->addOrderBy('id', 'DESC')
        ->setLimit(1)
        ->execute()
        ->first();

      $attemptProcessorId = is_array($attempt) ? ($attempt['payment_processor_id'] ?? NULL) : NULL;
      if (is_numeric($attemptProcessorId)) {
        return (int) $attemptProcessorId;
      }
    }
    catch (\Exception $e) {
      \Civi::log()->warning('ContributionCompletionService: Failed to resolve payment processor from payment attempts', [
        'contribution_id' => $contribution['id'],
        'error' => $e->getMessage(),
      ]);
    }

    $recurProcessorId = $contribution['contribution_recur_id.payment_processor_id'] ?? NULL;
    if (is_numeric($recurProcessorId)) {
      return (int) $recurProcessorId;
    }

    // Back office payments have neither a payment attempt nor a recurring contribution, so this is
    // an ordinary outcome rather than something to flag.
    \Civi::log()->info('ContributionCompletionService: No payment processor to record against the contribution', [
      'contribution_id' => $contribution['id'],
    ]);

    return NULL;
  }

  /**
   * Check if contribution is already completed (idempotency).
   *
   * @param array $contribution Contribution data
   * @param string $transactionId Transaction ID
   *
   * @return bool TRUE if already completed
   */
  private function isAlreadyCompleted(array $contribution, string $transactionId): bool {
    if ($contribution['contribution_status_id:name'] === 'Completed') {
      \Civi::log()->info('ContributionCompletionService: Contribution already completed - idempotency check', [
        'contribution_id' => $contribution['id'],
        'transaction_id' => $transactionId,
        'existing_trxn_id' => $contribution['trxn_id'] ?? NULL,
      ]);
      return TRUE;
    }

    return FALSE;
  }

  /**
   * Check if contribution is Pending (can be completed).
   *
   * @param array $contribution Contribution data
   *
   * @return bool TRUE if Pending
   */
  private function isPending(array $contribution): bool {
    return $contribution['contribution_status_id:name'] === 'Pending';
  }

  /**
   * Check if part of the contribution was paid before, for example by cash or bank transfer.
   *
   * @param array $contribution Contribution data
   *
   * @phpstan-param array<string, mixed> $contribution
   *
   * @return bool TRUE if Partially paid
   */
  private function isPartiallyPaid(array $contribution): bool {
    return $contribution['contribution_status_id:name'] === 'Partially paid';
  }

  /**
   * Check if the contribution is already in the accounts as money owed.
   *
   * CiviCRM records a pay later contribution against Accounts Receivable when it is created. An
   * online contribution that is waiting for its payment is not in the accounts yet.
   *
   * @param array $contribution Contribution data
   *
   * @phpstan-param array<string, mixed> $contribution
   *
   * @return bool TRUE if a payment has to be recorded against the amount owed
   */
  private function isAlreadyOwed(array $contribution): bool {
    return $this->isPartiallyPaid($contribution) || !empty($contribution['is_pay_later']);
  }

  /**
   * Check if there is nothing to pay on a contribution, for example a free membership.
   *
   * @param array $contribution Contribution data
   *
   * @phpstan-param array<string, mixed> $contribution
   *
   * @return bool TRUE if the total is zero
   */
  private function isFree(array $contribution): bool {
    return !is_numeric($contribution['total_amount']) || (float) $contribution['total_amount'] <= 0;
  }

  /**
   * Get what is still owed on a contribution.
   *
   * @param int $contributionId Contribution ID
   *
   * @return float Outstanding amount
   */
  private function getOutstandingAmount(int $contributionId): float {
    return round((float) \CRM_Contribute_BAO_Contribution::getContributionBalance($contributionId), 2);
  }

  /**
   * Check if a processor payment is already recorded against a contribution (idempotency).
   *
   * A contribution that is still Partially paid after a payment can be sent the same payment
   * again, for example by a webhook that arrives after the donor's return to the site.
   *
   * @param int $contributionId Contribution ID
   * @param string $transactionId Payment processor transaction ID
   *
   * @return bool TRUE if the payment is recorded
   */
  private function isPaymentRecorded(int $contributionId, string $transactionId): bool {
    return (bool) \CRM_Core_DAO::singleValueQuery(
      "SELECT ft.id
         FROM civicrm_financial_trxn ft
         JOIN civicrm_entity_financial_trxn eft ON eft.financial_trxn_id = ft.id
        WHERE eft.entity_table = 'civicrm_contribution'
          AND eft.entity_id = %1
          AND ft.is_payment = 1
          AND ft.trxn_id = %2
        LIMIT 1",
      [1 => [$contributionId, 'Integer'], 2 => [$transactionId, 'String']]
    );
  }

  /**
   * Determine if a receipt should be sent for the contribution.
   *
   * @param array $contribution Contribution data
   *
   * @phpstan-param array<string, mixed> $contribution
   *
   * @return bool TRUE if receipt should be sent
   */
  private function shouldSendReceipt(array $contribution): bool {
    if (!empty($contribution['contribution_page_id'])) {
      return $this->getContributionPageReceiptSetting($contribution);
    }

    return is_numeric($contribution['contribution_recur_id'] ?? NULL)
      && !empty($contribution['contribution_recur_id.is_email_receipt']);
  }

  /**
   * Get the is_email_receipt setting from the contribution page.
   *
   * @param array $contribution Contribution data
   *
   * @phpstan-param array<string, mixed> $contribution
   *
   * @return bool TRUE if the contribution page is set to send receipts
   */
  private function getContributionPageReceiptSetting(array $contribution): bool {
    if (empty($contribution['contribution_page_id'])) {
      // No contribution page (e.g., backend contribution) - default to no receipt
      return FALSE;
    }

    try {
      $contributionPage = ContributionPage::get(FALSE)
        ->addSelect('is_email_receipt')
        ->addWhere('id', '=', $contribution['contribution_page_id'])
        ->execute()
        ->first();

      return !empty($contributionPage['is_email_receipt']);
    }
    catch (\Exception $e) {
      \Civi::log()->warning('ContributionCompletionService: Failed to load contribution page settings', [
        'contribution_id' => $contribution['id'] ?? NULL,
        'contribution_page_id' => $contribution['contribution_page_id'],
        'error' => $e->getMessage(),
      ]);
      return FALSE;
    }
  }

  /**
   * Record a payment against a contribution that is already owed.
   *
   * Contribution.completetransaction is not used here, because it always records the whole total. It
   * also takes the payment, reverses it and takes it again when the contribution's payment method
   * is not the processor's one. An unpaid invoice has the Accounts Receivable method, so that is
   * the usual case for a pay later contribution.
   *
   * Payment.create saves the payment before it completes the contribution, so both run in one
   * transaction. The contribution is locked first, because the donor's return to the site and the
   * webhook can bring the same payment at the same moment.
   *
   * @param array $contribution Contribution data
   * @param string $transactionId Payment processor transaction ID
   * @param float $amount Amount the payment processor took
   * @param float|null $feeAmount Optional fee amount
   * @param bool $sendReceipt Whether to send email receipt when the contribution is paid in full
   * @param int|null $paymentProcessorId Payment processor that took the payment, recorded on the financial transaction
   *
   * @phpstan-param array<string, mixed> $contribution
   *
   * @return bool TRUE if the payment was recorded, FALSE if another process had already done it
   *
   * @throws \Civi\Paymentprocessingcore\Exception\ContributionCompletionException If the payment cannot be recorded
   */
  private function recordPayment(array $contribution, string $transactionId, float $amount, ?float $feeAmount, bool $sendReceipt, ?int $paymentProcessorId): bool {
    $contributionId = is_numeric($contribution['id']) ? (int) $contribution['id'] : 0;
    $params = [
      'contribution_id' => $contributionId,
      'total_amount' => $amount,
      'trxn_id' => $transactionId,
      'is_send_contribution_notification' => $sendReceipt ? 1 : 0,
      'skipCleanMoney' => TRUE,
      // The API would open its own transaction and leave it open after a PHP error, so the one
      // below could not be rolled back.
      'is_transactional' => 0,
    ];

    if ($feeAmount !== NULL) {
      $params['fee_amount'] = $feeAmount;
    }

    if ($paymentProcessorId !== NULL) {
      $params['payment_processor_id'] = $paymentProcessorId;
    }

    $transaction = new \CRM_Core_Transaction(TRUE);
    try {
      if ($this->lockAndCheckIfPaid($contributionId, $transactionId)) {
        $transaction->commit();
        return FALSE;
      }

      if ($amount <= 0) {
        throw new \RuntimeException('nothing is owed on it, so the amount to record is not known');
      }

      if ($feeAmount !== NULL) {
        $this->removeFeeRecordedBeforePayment($contribution);
      }

      civicrm_api3('Payment', 'create', $params);
      $transaction->commit();
    }
    catch (\Throwable $e) {
      $transaction->rollback()->commit();
      throw new ContributionCompletionException(
        "Failed to record payment on contribution {$contributionId}: " . $e->getMessage(),
        ['contribution_id' => $contributionId, 'transaction_id' => $transactionId, 'error' => $e->getMessage()],
        $e
      );
    }

    \Civi::log()->info('ContributionCompletionService: Payment recorded successfully', [
      'contribution_id' => $contributionId,
      'transaction_id' => $transactionId,
      'fee_amount' => $feeAmount,
      'amount' => $amount,
      'currency' => $contribution['currency'],
      'receipt_requested' => $sendReceipt,
      'payment_processor_id' => $paymentProcessorId,
    ]);

    return TRUE;
  }

  /**
   * Lock a contribution, then check if another process paid it in the meantime.
   *
   * The status comes from the locking read, so it is the one that is saved now, also when the
   * surrounding transaction started before the other process saved it.
   *
   * @param int $contributionId Contribution ID
   * @param string $transactionId Payment processor transaction ID
   *
   * @return bool TRUE if there is nothing left to record
   */
  private function lockAndCheckIfPaid(int $contributionId, string $transactionId): bool {
    $statusId = \CRM_Core_DAO::singleValueQuery(
      'SELECT contribution_status_id FROM civicrm_contribution WHERE id = %1 FOR UPDATE',
      [1 => [$contributionId, 'Integer']]
    );
    $status = \CRM_Core_PseudoConstant::getName('CRM_Contribute_BAO_Contribution', 'contribution_status_id', (int) $statusId);

    return $status === 'Completed' || $this->isPaymentRecorded($contributionId, $transactionId);
  }

  /**
   * Take a fee that belongs to no payment out of the accounts.
   *
   * An unpaid instalment can have a fee: Membership Extras copies the fee of the first instalment to
   * the later ones, and CiviCRM records it when it creates them. Payment.create adds the fee of the
   * payment without looking at that one, so the instalment would have two.
   *
   * @param array $contribution Contribution data
   *
   * @phpstan-param array<string, mixed> $contribution
   *
   * @return void
   */
  private function removeFeeRecordedBeforePayment(array $contribution): void {
    $contributionId = is_numeric($contribution['id']) ? (int) $contribution['id'] : 0;
    $feeWithoutPayment = round((float) \CRM_Core_DAO::singleValueQuery(
      "SELECT c.fee_amount - COALESCE(SUM(ft.fee_amount), 0)
         FROM civicrm_contribution c
         LEFT JOIN civicrm_entity_financial_trxn eft ON eft.entity_table = 'civicrm_contribution' AND eft.entity_id = c.id
         LEFT JOIN civicrm_financial_trxn ft ON ft.id = eft.financial_trxn_id AND ft.is_payment = 1
        WHERE c.id = %1
        GROUP BY c.id",
      [1 => [$contributionId, 'Integer']]
    ), 2);

    if ($feeWithoutPayment <= 0) {
      return;
    }

    $financialTypeId = is_numeric($contribution['financial_type_id']) ? (int) $contribution['financial_type_id'] : 0;
    \CRM_Core_BAO_FinancialTrxn::recordFees([
      'contribution_id' => $contributionId,
      'contribution_status_id' => \CRM_Core_PseudoConstant::getKey('CRM_Contribute_BAO_Contribution', 'contribution_status_id', 'Completed'),
      'financial_type_id' => $financialTypeId,
      'to_financial_account_id' => \CRM_Financial_BAO_FinancialAccount::getFinancialAccountForFinancialTypeByRelationship($financialTypeId, 'Accounts Receivable Account is'),
      'fee_amount' => -$feeWithoutPayment,
      'trxnParams' => [
        'trxn_date' => date('YmdHis'),
        'currency' => $contribution['currency'],
      ],
    ]);
  }

  /**
   * Complete a contribution that is not in the accounts yet.
   *
   * Calls Contribution.completetransaction API which automatically:
   * - Creates payment record
   * - Posts accounting entries (A/R + Payment)
   * - Updates contribution status to Completed
   * - Sends receipt email if requested
   *
   * @param array $contribution Contribution data
   * @param string $transactionId Payment processor transaction ID
   * @param float|null $feeAmount Optional fee amount
   * @param bool $sendReceipt Whether to send email receipt
   * @param int|null $paymentProcessorId Payment processor that took the payment, recorded on the financial transaction
   *
   * @return void
   *
   * @throws \Civi\Paymentprocessingcore\Exception\ContributionCompletionException If completion fails
   */
  private function completeTransaction(array $contribution, string $transactionId, ?float $feeAmount, bool $sendReceipt, ?int $paymentProcessorId = NULL): void {
    try {
      $params = [
        'id' => $contribution['id'],
        'trxn_id' => $transactionId,
        'is_email_receipt' => $sendReceipt ? 1 : 0,
      ];

      // Add fee amount if provided
      if ($feeAmount !== NULL) {
        $params['fee_amount'] = $feeAmount;
      }

      // Core records this against the financial transaction it creates, which is how refunds know
      // which processor to go back through. Without it the transaction is left with no processor.
      if ($paymentProcessorId !== NULL) {
        $params['payment_processor_id'] = $paymentProcessorId;
      }

      civicrm_api3('Contribution', 'completetransaction', $params);

      \Civi::log()->info('ContributionCompletionService: Contribution completed successfully', [
        'contribution_id' => $contribution['id'],
        'transaction_id' => $transactionId,
        'fee_amount' => $feeAmount,
        'amount' => $contribution['total_amount'],
        'currency' => $contribution['currency'],
        'receipt_sent' => $sendReceipt,
        'payment_processor_id' => $paymentProcessorId,
      ]);
    }
    catch (\CiviCRM_API3_Exception $e) {
      throw new ContributionCompletionException(
        "Failed to complete contribution {$contribution['id']}: " . $e->getMessage(),
        [
          'contribution_id' => $contribution['id'],
          'transaction_id' => $transactionId,
          'error' => $e->getMessage(),
          'error_data' => $e->getExtraParams(),
        ],
        $e
      );
    }
  }

}
