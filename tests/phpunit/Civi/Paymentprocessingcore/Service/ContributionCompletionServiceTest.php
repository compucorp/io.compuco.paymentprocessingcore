<?php

namespace Civi\Paymentprocessingcore\Service;

use Civi\Api4\Contact;
use Civi\Api4\Contribution;
use Civi\Api4\ContributionPage;
use Civi\Api4\ContributionRecur;
use Civi\Api4\EntityFinancialTrxn;
use Civi\Api4\PaymentAttempt;
use Civi\Api4\PaymentProcessor;
use Civi\Core\Event\GenericHookEvent;
use Civi\Paymentprocessingcore\Exception\ContributionCompletionException;

/**
 * Tests for ContributionCompletionService.
 *
 * @group headless
 */
class ContributionCompletionServiceTest extends \BaseHeadlessTest {

  /**
   * @var \Civi\Paymentprocessingcore\Service\ContributionCompletionService
   */
  private $service;

  /**
   * @var int
   */
  private $contactId;

  /**
   * @var int
   */
  private $contributionPageId;

  /**
   * Workflow names of template mails (receipts) sent during the test.
   *
   * @var array<int, string>
   */
  private array $sentMails = [];

  /**
   * Listener that records each template mail in $sentMails.
   *
   * @var callable
   */
  private $mailSpy;

  /**
   * Set up test fixtures.
   */
  public function setUp(): void {
    parent::setUp();

    // Get service from container
    $this->service = \Civi::service('paymentprocessingcore.contribution_completion');

    // Create test contact (with an email so receipts can be sent)
    $this->contactId = Contact::create(FALSE)
      ->addValue('contact_type', 'Individual')
      ->addValue('first_name', 'Test')
      ->addValue('last_name', 'Donor')
      ->addValue('email_primary.email', 'test.donor@example.org')
      ->execute()
      ->first()['id'];

    // Create test contribution page
    $this->contributionPageId = ContributionPage::create(FALSE)
      ->addValue('title', 'Test Contribution Page')
      ->addValue('financial_type_id:name', 'Donation')
      ->addValue('is_email_receipt', TRUE)
      ->execute()
      ->first()['id'];

    $this->sentMails = [];
    $this->mailSpy = function (GenericHookEvent $event): void {
      // alterMailParams hook values are [0 => $params, 1 => $context].
      $hookValues = $event->getHookValues();
      $params = $hookValues[0] ?? NULL;
      $context = $hookValues[1] ?? NULL;
      if ($context !== 'messageTemplate' || !is_array($params)) {
        return;
      }
      $workflow = $params['workflow'] ?? $params['valueName'] ?? NULL;
      if (is_string($workflow)) {
        $this->sentMails[] = $workflow;
      }
    };
    \Civi::dispatcher()->addListener('hook_civicrm_alterMailParams', $this->mailSpy);
  }

  /**
   * Remove the mail spy listener.
   */
  public function tearDown(): void {
    \Civi::dispatcher()->removeListener('hook_civicrm_alterMailParams', $this->mailSpy);
    parent::tearDown();
  }

  /**
   * Tests completing a Pending contribution successfully.
   */
  public function testCompletesPendingContribution(): void {
    $contributionId = $this->createPendingContribution();
    $transactionId = 'ch_test_12345';
    $feeAmount = 2.50;

    $result = $this->service->complete($contributionId, $transactionId, $feeAmount, FALSE);

    $this->assertTrue($result['success']);
    $this->assertEquals($contributionId, $result['contribution_id']);
    $this->assertFalse($result['already_completed']);

    // Verify contribution status updated
    $contribution = Contribution::get(FALSE)
      ->addSelect('contribution_status_id:name', 'trxn_id')
      ->addWhere('id', '=', $contributionId)
      ->execute()
      ->first();

    $this->assertEquals('Completed', $contribution['contribution_status_id:name']);
    $this->assertEquals($transactionId, $contribution['trxn_id']);
  }

  /**
   * Tests idempotency - completing already completed contribution returns success.
   */
  public function testIdempotencyAlreadyCompleted(): void {
    $contributionId = $this->createPendingContribution();
    $transactionId = 'ch_test_67890';

    // Complete first time
    $this->service->complete($contributionId, $transactionId, NULL, FALSE);

    // Complete second time (idempotency check)
    $result = $this->service->complete($contributionId, $transactionId, NULL, FALSE);

    $this->assertTrue($result['success']);
    $this->assertTrue($result['already_completed']);
  }

  /**
   * Tests completing non-Pending contribution throws exception.
   */
  public function testThrowsExceptionForNonPendingContribution(): void {
    $contributionId = $this->createPendingContribution();

    $this->expectException(ContributionCompletionException::class);
    $this->expectExceptionMessage("status is 'Cancelled', expected 'Pending' or 'Partially paid'");

    // Mark as Cancelled first
    Contribution::update(FALSE)
      ->addWhere('id', '=', $contributionId)
      ->addValue('contribution_status_id:name', 'Cancelled')
      ->execute();

    $this->service->complete($contributionId, 'ch_test_cancelled', NULL, FALSE);
  }

  /**
   * Tests completing invalid contribution ID throws exception.
   */
  public function testThrowsExceptionForInvalidContributionId(): void {
    $invalidId = 999999;

    $this->expectException(ContributionCompletionException::class);
    $this->expectExceptionMessage('Contribution not found');

    $this->service->complete($invalidId, 'ch_test_invalid', NULL, FALSE);
  }

  /**
   * Tests fee amount is recorded correctly.
   */
  public function testRecordsFeeAmount(): void {
    $contributionId = $this->createPendingContribution(100.00);
    $feeAmount = 3.20;

    $this->service->complete($contributionId, 'ch_test_fee', $feeAmount, FALSE);

    $contribution = Contribution::get(FALSE)
      ->addSelect('fee_amount', 'net_amount')
      ->addWhere('id', '=', $contributionId)
      ->execute()
      ->first();

    $this->assertEquals($feeAmount, $contribution['fee_amount']);
    // 100.00 - 3.20.
    $this->assertEquals(96.80, $contribution['net_amount']);
  }

  /**
   * Tests the payment processor passed by the caller is recorded on the payment transaction.
   *
   * This is what lets features that refund a payment - Finance Extras in particular - work out
   * which processor to send the refund through.
   */
  public function testRecordsGivenPaymentProcessorOnPaymentTransaction(): void {
    $processorId = $this->createPaymentProcessor();
    $contributionId = $this->createPendingContribution();

    $this->service->complete($contributionId, 'ch_test_given_processor', NULL, FALSE, $processorId);

    $this->assertEquals([$processorId], $this->getRecordedPaymentProcessorIds($contributionId));
  }

  /**
   * Tests the processor is taken from the contribution's payment attempt when the caller omits it.
   */
  public function testResolvesPaymentProcessorFromPaymentAttempt(): void {
    $processorId = $this->createPaymentProcessor();
    $contributionId = $this->createPendingContribution();
    $this->createPaymentAttempt($contributionId, $processorId);

    $this->service->complete($contributionId, 'ch_test_attempt_processor', NULL, FALSE);

    $this->assertEquals([$processorId], $this->getRecordedPaymentProcessorIds($contributionId));
  }

  /**
   * Tests the caller's processor is used even when a payment attempt names a different one.
   */
  public function testGivenPaymentProcessorTakesPrecedenceOverPaymentAttempt(): void {
    $attemptProcessorId = $this->createPaymentProcessor();
    $givenProcessorId = $this->createPaymentProcessor();
    $contributionId = $this->createPendingContribution();
    $this->createPaymentAttempt($contributionId, $attemptProcessorId);

    $this->service->complete($contributionId, 'ch_test_caller_wins', NULL, FALSE, $givenProcessorId);

    $this->assertEquals([$givenProcessorId], $this->getRecordedPaymentProcessorIds($contributionId));
  }

  /**
   * Tests attempts recorded without a processor do not stop the recurring contribution being used.
   */
  public function testFallsBackToRecurringContributionWhenPaymentAttemptHasNoProcessor(): void {
    $processorId = $this->createPaymentProcessor();
    $recurId = $this->createRecurringContribution($processorId);
    $contributionId = $this->createPendingContribution(100.00, NULL, $recurId);
    $this->createPaymentAttempt($contributionId, NULL);

    $this->service->complete($contributionId, 'ch_test_recur_processor', NULL, FALSE);

    $this->assertEquals([$processorId], $this->getRecordedPaymentProcessorIds($contributionId));
  }

  /**
   * Tests the processor is taken from the recurring contribution when there is no payment attempt.
   */
  public function testResolvesPaymentProcessorFromRecurringContribution(): void {
    $processorId = $this->createPaymentProcessor();
    $recurId = $this->createRecurringContribution($processorId);
    $contributionId = $this->createPendingContribution(100.00, NULL, $recurId);

    $this->service->complete($contributionId, 'ch_test_recur_only', NULL, FALSE);

    $this->assertEquals([$processorId], $this->getRecordedPaymentProcessorIds($contributionId));
  }

  /**
   * Tests another contribution's payment attempt is not used.
   */
  public function testIgnoresPaymentAttemptsBelongingToAnotherContribution(): void {
    $processorId = $this->createPaymentProcessor();
    $otherContributionId = $this->createPendingContribution();
    $this->createPaymentAttempt($otherContributionId, $processorId);
    $contributionId = $this->createPendingContribution();

    $this->service->complete($contributionId, 'ch_test_other_contribution', NULL, FALSE);

    $this->assertEquals([NULL], $this->getRecordedPaymentProcessorIds($contributionId));
  }

  /**
   * Tests a contribution still completes when the processor cannot be worked out.
   *
   * Back office payments have neither a payment attempt nor a recurring contribution, and they
   * must not start failing because of this.
   */
  public function testCompletesWithoutAProcessorWhenNoneCanBeResolved(): void {
    $contributionId = $this->createPendingContribution();

    $result = $this->service->complete($contributionId, 'ch_test_no_processor', NULL, FALSE);

    $this->assertTrue($result['success']);
    $this->assertEquals([NULL], $this->getRecordedPaymentProcessorIds($contributionId));

    $contribution = Contribution::get(FALSE)
      ->addSelect('contribution_status_id:name')
      ->addWhere('id', '=', $contributionId)
      ->execute()
      ->first() ?? [];

    $this->assertEquals('Completed', $contribution['contribution_status_id:name']);
  }

  /**
   * Tests the contribution takes its payment instrument from the processor.
   *
   * Core does this whenever a processor is passed to Contribution.completetransaction, so it is a
   * consequence of the fix rather than something this extension asks for. Pinned here so that any
   * future change in that behaviour is noticed.
   */
  public function testContributionTakesItsPaymentInstrumentFromTheProcessor(): void {
    $processorId = $this->createPaymentProcessor();
    $contributionId = $this->createPendingContribution();

    $this->service->complete($contributionId, 'ch_test_instrument', NULL, FALSE, $processorId);

    $processor = PaymentProcessor::get(FALSE)
      ->addSelect('payment_instrument_id')
      ->addWhere('id', '=', $processorId)
      ->execute()
      ->first() ?? [];

    $contribution = Contribution::get(FALSE)
      ->addSelect('payment_instrument_id')
      ->addWhere('id', '=', $contributionId)
      ->execute()
      ->first() ?? [];

    $this->assertEquals($processor['payment_instrument_id'], $contribution['payment_instrument_id']);
  }

  /**
   * Tests receipt is sent for a recurring instalment with no contribution page.
   *
   * Instalments created by the scheduled job only have contribution_recur_id,
   * so the recurring contribution's is_email_receipt setting must be used.
   */
  public function testSendsReceiptWhenRecurringContributionIsSetToReceipt(): void {
    $recurId = $this->createRecurringContribution(NULL, TRUE);
    $contributionId = $this->createPendingContribution(100.00, NULL, $recurId);

    $this->service->complete($contributionId, 'ch_test_recur_receipt');

    $this->assertContributionCompleted($contributionId);
    $this->assertReceiptSent();
  }

  /**
   * Tests no receipt is sent when the recurring contribution disables receipts.
   */
  public function testDoesNotSendReceiptWhenRecurringContributionIsNotSetToReceipt(): void {
    $recurId = $this->createRecurringContribution(NULL, FALSE);
    $contributionId = $this->createPendingContribution(100.00, NULL, $recurId);

    $this->service->complete($contributionId, 'ch_test_recur_no_receipt');

    $this->assertContributionCompleted($contributionId);
    $this->assertNoReceiptSent();
  }

  /**
   * Tests the contribution page setting takes precedence over the recurring one.
   */
  public function testContributionPageSettingTakesPrecedenceOverRecurringContribution(): void {
    $recurId = $this->createRecurringContribution(NULL, FALSE);
    $contributionId = $this->createPendingContribution(100.00, $this->contributionPageId, $recurId);

    $this->service->complete($contributionId, 'ch_test_page_over_recur');

    $this->assertContributionCompleted($contributionId);
    $this->assertReceiptSent();
  }

  /**
   * Tests a page set not to receipt wins over a recur left at the DB default.
   *
   * webform_civicrm creates the recurring contribution without
   * is_email_receipt, so it gets the DB default of 1. The first payment must
   * still follow the page and not send a receipt.
   */
  public function testDoesNotSendReceiptWhenPageIsNotSetToReceiptAndRecurUsesDefault(): void {
    $noReceiptPageId = $this->createContributionPage(FALSE);
    $recurId = $this->createRecurringContribution(NULL);
    $contributionId = $this->createPendingContribution(100.00, $noReceiptPageId, $recurId);

    $this->service->complete($contributionId, 'ch_test_webform_first_payment');

    $this->assertContributionCompleted($contributionId);
    $this->assertNoReceiptSent();
  }

  /**
   * Tests contribution page setting is used for non-recurring contributions.
   */
  public function testSendsReceiptWhenContributionPageIsSetToReceipt(): void {
    $contributionId = $this->createPendingContribution(100.00, $this->contributionPageId);

    $this->service->complete($contributionId, 'ch_test_page_receipt');

    $this->assertContributionCompleted($contributionId);
    $this->assertReceiptSent();
  }

  /**
   * Tests no receipt is sent without a contribution page or recurring record.
   */
  public function testDoesNotSendReceiptWithoutContributionPageOrRecurringContribution(): void {
    $contributionId = $this->createPendingContribution();

    $this->service->complete($contributionId, 'ch_test_no_page_no_recur');

    $this->assertContributionCompleted($contributionId);
    $this->assertNoReceiptSent();
  }

  /**
   * Tests an explicit $sendReceipt overrides the recurring contribution setting.
   */
  public function testExplicitSendReceiptOverridesRecurringContributionSetting(): void {
    $recurId = $this->createRecurringContribution(NULL, TRUE);
    $contributionId = $this->createPendingContribution(100.00, NULL, $recurId);

    $this->service->complete($contributionId, 'ch_test_explicit_no_receipt', NULL, FALSE);

    $this->assertContributionCompleted($contributionId);
    $this->assertNoReceiptSent();
  }

  /**
   * Tests the rest of a part-paid contribution can be paid by card.
   */
  public function testCompletesPartiallyPaidContribution(): void {
    $processorId = $this->createPaymentProcessor();
    $contributionId = $this->createPayLaterContribution(10.00);
    $this->recordManualPayment($contributionId, 7.00);

    $result = $this->service->complete($contributionId, 'ch_test_rest', 0.30, FALSE, $processorId, 3.00);

    $this->assertFalse($result['already_completed']);
    $this->assertContributionCompleted($contributionId);
    $this->assertSame([7.00, 3.00], $this->getPaymentAmounts($contributionId));
  }

  /**
   * Tests what is still owed is recorded when the caller does not know the amount.
   */
  public function testRecordsOutstandingAmountWhenAmountIsNotGiven(): void {
    $contributionId = $this->createPayLaterContribution(10.00);
    $this->recordManualPayment($contributionId, 7.10);

    $this->service->complete($contributionId, 'ch_test_outstanding', NULL, FALSE);

    $this->assertContributionCompleted($contributionId);
    $this->assertSame([7.10, 2.90], $this->getPaymentAmounts($contributionId));
  }

  /**
   * Tests a payment that does not cover what is owed is recorded once, and leaves the rest owed.
   */
  public function testPaymentBelowOutstandingAmountIsRecordedOnce(): void {
    $contributionId = $this->createPayLaterContribution(10.00);

    $first = $this->service->complete($contributionId, 'ch_test_part', NULL, FALSE, NULL, 4.00);
    $second = $this->service->complete($contributionId, 'ch_test_part', NULL, FALSE, NULL, 4.00);

    $this->assertFalse($first['already_completed']);
    $this->assertTrue($second['already_completed']);
    $this->assertSame('Partially paid', $this->getStatusName($contributionId));
    $this->assertSame([4.00], $this->getPaymentAmounts($contributionId));
  }

  /**
   * Tests an amount above what is owed is recorded in full, so no money taken is lost.
   *
   * It happens when staff record a payment while the donor has the payment page open.
   */
  public function testRecordsWholeAmountWhenMoreThanOutstandingIsTaken(): void {
    $contributionId = $this->createPayLaterContribution(10.00);
    $this->recordManualPayment($contributionId, 7.00);

    $this->service->complete($contributionId, 'ch_test_more', NULL, FALSE, NULL, 10.00);

    $this->assertSame([7.00, 10.00], $this->getPaymentAmounts($contributionId));
  }

  /**
   * Tests an invoice with nothing left to pay does not get its whole total recorded again.
   */
  public function testRecordsNothingWhenNothingIsOwed(): void {
    $contributionId = $this->createPayLaterContribution(10.00);
    $this->recordManualPayment($contributionId, 10.00);
    // The payment is saved, but the status is not Completed yet.
    $this->setStatus($contributionId, 'Partially paid');

    try {
      $this->service->complete($contributionId, 'ch_test_nothing_owed', NULL, FALSE);
      $this->fail('Expected an error, because nothing is owed');
    }
    catch (ContributionCompletionException $e) {
      $this->assertStringContainsString('nothing is owed', $e->getMessage());
    }

    $this->assertSame([10.00], $this->getPaymentAmounts($contributionId));
  }

  /**
   * Tests a free pay later contribution is still completed.
   */
  public function testCompletesFreePayLaterContribution(): void {
    $contributionId = $this->createPayLaterContribution(0.00);

    $this->service->complete($contributionId, 'ch_test_free', NULL, FALSE);

    $this->assertContributionCompleted($contributionId);
  }

  /**
   * Tests a pay later contribution gets one payment when its method is not the processor's one.
   *
   * Contribution.completetransaction records the payment, its reversal and the payment again.
   */
  public function testPayLaterContributionWithAnotherMethodGetsOnePayment(): void {
    $processorId = $this->createPaymentProcessor();
    $contributionId = $this->createPayLaterContribution(10.00, 'EFT');
    $this->assertNotSame(
      $this->getPaymentInstrumentId('civicrm_payment_processor', $processorId),
      $this->getPaymentInstrumentId('civicrm_contribution', $contributionId)
    );

    $this->service->complete($contributionId, 'ch_test_one_payment', 0.30, FALSE, $processorId, 10.00);

    $this->assertContributionCompleted($contributionId);
    $this->assertSame([10.00], $this->getPaymentAmounts($contributionId));
    $this->assertEquals([$processorId], $this->getRecordedPaymentProcessorIds($contributionId));
    $this->assertSame(
      $this->getPaymentInstrumentId('civicrm_payment_processor', $processorId),
      $this->getPaymentInstrumentId('civicrm_contribution', $contributionId)
    );
  }

  /**
   * Tests the fee is recorded on a pay later contribution.
   */
  public function testRecordsFeeAmountOnPayLaterContribution(): void {
    $contributionId = $this->createPayLaterContribution(100.00);

    $this->service->complete($contributionId, 'ch_test_pay_later_fee', 3.20, FALSE);

    $contribution = Contribution::get(FALSE)
      ->addSelect('fee_amount', 'net_amount')
      ->addWhere('id', '=', $contributionId)
      ->execute()
      ->first() ?? [];

    $this->assertEquals(3.20, $contribution['fee_amount']);
    $this->assertEquals(96.80, $contribution['net_amount']);
  }

  /**
   * Tests a fee that was in the accounts before the payment is replaced by the fee of the payment.
   *
   * Membership Extras copies the fee of the first instalment to the ones that are not paid yet.
   *
   * @dataProvider provideFeesBeforeAndAfterPayment
   */
  public function testReplacesFeeRecordedBeforePayment(float $copiedFee, float $manualPayment, float $realFee): void {
    $contributionId = $this->createPayLaterContribution(10.00, NULL, $copiedFee);
    if ($manualPayment > 0) {
      $this->recordManualPayment($contributionId, $manualPayment);
    }
    $this->assertSame($copiedFee, $this->getFeesInAccounts($contributionId));

    $this->service->complete($contributionId, 'ch_test_copied_fee', $realFee, FALSE);

    $contribution = Contribution::get(FALSE)
      ->addSelect('fee_amount', 'net_amount')
      ->addWhere('id', '=', $contributionId)
      ->execute()
      ->first() ?? [];

    $this->assertContributionCompleted($contributionId);
    $this->assertSame($realFee, $this->getFeesInAccounts($contributionId));
    $this->assertEquals($realFee, $contribution['fee_amount']);
    $this->assertEquals(10.00 - $realFee, $contribution['net_amount']);
  }

  /**
   * Provides the fee copied to the contribution, what staff recorded, and the fee of the card payment.
   *
   * @return array<string, array{float, float, float}>
   */
  public function provideFeesBeforeAndAfterPayment(): array {
    return [
      'same fee' => [0.34, 0.00, 0.34],
      'another fee' => [0.34, 0.00, 0.28],
      'part paid by staff' => [0.34, 7.00, 0.24],
    ];
  }

  /**
   * Tests an online contribution is not taken out of Accounts Receivable, where it never was.
   */
  public function testOnlineContributionDoesNotTouchAccountsReceivable(): void {
    $contributionId = $this->createPendingContribution(10.00);

    $this->service->complete($contributionId, 'ch_test_online', NULL, FALSE);

    $this->assertContributionCompleted($contributionId);
    $this->assertSame(0, $this->countPaymentsFromAccountsReceivable($contributionId));
  }

  /**
   * Tests a receipt is sent when the payment completes a pay later contribution.
   */
  public function testSendsReceiptForPayLaterContribution(): void {
    $contributionId = $this->createPayLaterContribution(10.00);

    $this->service->complete($contributionId, 'ch_test_pay_later_receipt', NULL, TRUE);

    $this->assertReceiptSent();
  }

  /**
   * Tests a payment that fails half way leaves nothing behind, so it can be recorded again.
   */
  public function testFailedPaymentLeavesNothingBehind(): void {
    $contributionId = $this->createPayLaterContribution(10.00);
    $fail = function (): void {
      throw new \TypeError('Something broke while the order was completed');
    };
    \Civi::dispatcher()->addListener('civi.order.complete', $fail);

    try {
      $this->service->complete($contributionId, 'ch_test_retry', NULL, FALSE);
      $this->fail('Expected the payment to fail');
    }
    catch (ContributionCompletionException $e) {
      $this->assertStringContainsString('Something broke', $e->getMessage());
    }
    finally {
      \Civi::dispatcher()->removeListener('civi.order.complete', $fail);
    }

    $this->assertSame('Pending', $this->getStatusName($contributionId));
    $this->assertSame([], $this->getPaymentAmounts($contributionId));

    $this->service->complete($contributionId, 'ch_test_retry', NULL, FALSE);

    $this->assertContributionCompleted($contributionId);
    $this->assertSame([10.00], $this->getPaymentAmounts($contributionId));
  }

  /**
   * Tests that a payment starts the count of failures again, unless there were too many of them.
   *
   * @dataProvider provideFailureCounts
   */
  public function testPaymentResetsFailureCount(int $failureCount, int $expectedFailureCount, string $jobParameters): void {
    \CRM_Core_DAO::executeQuery("UPDATE civicrm_job SET parameters = %1 WHERE api_entity = 'InstalmentCharge'", [1 => [$jobParameters, 'String']]);
    $this->assertGreaterThan(0, (int) \CRM_Core_DAO::singleValueQuery("SELECT COUNT(*) FROM civicrm_job WHERE api_entity = 'InstalmentCharge'"));
    $recurId = $this->createRecurringContribution(NULL);
    ContributionRecur::update(FALSE)
      ->addWhere('id', '=', $recurId)
      ->addValue('failure_count', $failureCount)
      ->execute();

    $this->service->complete($this->createPendingContribution(100.00, NULL, $recurId), 'ch_test_reset', NULL, FALSE);

    $recur = ContributionRecur::get(FALSE)->addSelect('failure_count')->addWhere('id', '=', $recurId)->execute()->single();
    $this->assertSame($expectedFailureCount, $recur['failure_count']);
  }

  /**
   * Provides the failure count before and after a payment, and the parameters of the charge job.
   *
   * @return array<string, array{int, int, string}>
   */
  public function provideFailureCounts(): array {
    return [
      'some failures' => [3, 0, "processor_type=Stripe Connect\nmax_retry_count=3"],
      'so many that it is not charged any more' => [4, 4, "processor_type=Stripe Connect\nmax_retry_count=3"],
      'the site allows more failures' => [4, 0, "processor_type=Stripe Connect\nmax_retry_count=5"],
      'the site allows fewer failures' => [3, 3, "processor_type=Stripe Connect\nmax_retry_count=2"],
      'the job has no maximum' => [3, 0, 'processor_type=Stripe Connect'],
    ];
  }

  /**
   * Tests service is accessible via container.
   */
  public function testServiceAccessibleViaContainer(): void {
    $service = \Civi::service('paymentprocessingcore.contribution_completion');

    $this->assertInstanceOf(ContributionCompletionService::class, $service);
  }

  /**
   * Helper: The id of a record the API just returned, as an int.
   *
   * @phpstan-param array<string, mixed>|null $record
   */
  private function idOf(?array $record): int {
    $id = $record['id'] ?? NULL;

    return is_numeric($id) ? (int) $id : 0;
  }

  /**
   * Helper: Create Pending contribution.
   */
  private function createPendingContribution(float $amount = 100.00, ?int $contributionPageId = NULL, ?int $contributionRecurId = NULL): int {
    $params = [
      'contact_id' => $this->contactId,
      'financial_type_id:name' => 'Donation',
      'total_amount' => $amount,
      'currency' => 'GBP',
      'contribution_status_id:name' => 'Pending',
    ];

    if ($contributionPageId !== NULL) {
      $params['contribution_page_id'] = $contributionPageId;
    }

    if ($contributionRecurId !== NULL) {
      $params['contribution_recur_id'] = $contributionRecurId;
    }

    return $this->idOf(Contribution::create(FALSE)
      ->setValues($params)
      ->execute()
      ->first());
  }

  /**
   * Helper: Create a contribution that is already owed.
   */
  private function createPayLaterContribution(float $amount, ?string $paymentMethod = NULL, float $feeAmount = 0.00): int {
    $params = [
      'contact_id' => $this->contactId,
      'financial_type_id:name' => 'Donation',
      'total_amount' => $amount,
      'fee_amount' => $feeAmount,
      'currency' => 'GBP',
      'contribution_status_id:name' => 'Pending',
      'is_pay_later' => TRUE,
    ];

    if ($paymentMethod !== NULL) {
      $params['payment_instrument_id:name'] = $paymentMethod;
    }

    return $this->idOf(Contribution::create(FALSE)
      ->setValues($params)
      ->execute()
      ->first());
  }

  /**
   * Helper: Record a payment the way staff do.
   */
  private function recordManualPayment(int $contributionId, float $amount): void {
    civicrm_api3('Payment', 'create', [
      'contribution_id' => $contributionId,
      'total_amount' => $amount,
      'is_send_contribution_notification' => 0,
    ]);
  }

  /**
   * Helper: Get the fees the accounts have for a contribution.
   */
  private function getFeesInAccounts(int $contributionId): float {
    return round((float) \CRM_Core_DAO::singleValueQuery(
      "SELECT SUM(ft.total_amount)
         FROM civicrm_financial_trxn ft
         JOIN civicrm_entity_financial_trxn eft ON eft.financial_trxn_id = ft.id
         JOIN civicrm_financial_account fa ON fa.id = ft.to_financial_account_id
        WHERE eft.entity_table = 'civicrm_contribution'
          AND eft.entity_id = %1
          AND fa.name = 'Banking Fees'",
      [1 => [$contributionId, 'Integer']]
    ), 2);
  }

  /**
   * Helper: Set the status of a contribution without touching its payments.
   */
  private function setStatus(int $contributionId, string $status): void {
    $statusId = \CRM_Core_PseudoConstant::getKey('CRM_Contribute_BAO_Contribution', 'contribution_status_id', $status);
    \CRM_Core_DAO::executeQuery('UPDATE civicrm_contribution SET contribution_status_id = %1 WHERE id = %2', [
      1 => [$statusId, 'Integer'],
      2 => [$contributionId, 'Integer'],
    ]);
  }

  /**
   * Helper: Get the status name of a contribution.
   */
  private function getStatusName(int $contributionId): string {
    $contribution = Contribution::get(FALSE)
      ->addSelect('contribution_status_id:name')
      ->addWhere('id', '=', $contributionId)
      ->execute()
      ->first() ?? [];
    $status = $contribution['contribution_status_id:name'] ?? NULL;

    return is_string($status) ? $status : '';
  }

  /**
   * Helper: Get the amounts of the payments on a contribution, in the order they were recorded.
   *
   * @return array<int, float>
   */
  private function getPaymentAmounts(int $contributionId): array {
    $payments = EntityFinancialTrxn::get(FALSE)
      ->addSelect('amount')
      ->addWhere('entity_table', '=', 'civicrm_contribution')
      ->addWhere('entity_id', '=', $contributionId)
      ->addWhere('financial_trxn_id.is_payment', '=', TRUE)
      ->addOrderBy('financial_trxn_id', 'ASC')
      ->execute();

    $amounts = [];
    foreach ($payments as $payment) {
      $amount = is_array($payment) ? ($payment['amount'] ?? NULL) : NULL;
      $amounts[] = is_numeric($amount) ? (float) $amount : 0.0;
    }

    return $amounts;
  }

  /**
   * Helper: Get the payment method saved on a contribution or a payment processor.
   */
  private function getPaymentInstrumentId(string $table, int $id): int {
    $instrumentId = \CRM_Core_DAO::singleValueQuery("SELECT payment_instrument_id FROM {$table} WHERE id = %1", [
      1 => [$id, 'Integer'],
    ]);

    return is_numeric($instrumentId) ? (int) $instrumentId : 0;
  }

  /**
   * Helper: Count the payments that were taken out of an Accounts Receivable account.
   */
  private function countPaymentsFromAccountsReceivable(int $contributionId): int {
    return EntityFinancialTrxn::get(FALSE)
      ->addWhere('entity_table', '=', 'civicrm_contribution')
      ->addWhere('entity_id', '=', $contributionId)
      ->addWhere('financial_trxn_id.is_payment', '=', TRUE)
      ->addWhere('financial_trxn_id.from_financial_account_id', 'IS NOT NULL')
      ->execute()
      ->count();
  }

  /**
   * Helper: Create a contribution page with the given receipt setting.
   */
  private function createContributionPage(bool $isEmailReceipt): int {
    return $this->idOf(ContributionPage::create(FALSE)
      ->addValue('title', 'Test Contribution Page ' . uniqid())
      ->addValue('financial_type_id:name', 'Donation')
      ->addValue('is_email_receipt', $isEmailReceipt)
      ->execute()
      ->first());
  }

  /**
   * Helper: Create an active payment processor.
   */
  private function createPaymentProcessor(): int {
    return $this->idOf(PaymentProcessor::create(FALSE)
      ->addValue('name', 'Test Processor ' . uniqid())
      ->addValue('payment_processor_type_id:name', 'Dummy')
      ->addValue('class_name', 'Payment_Dummy')
      ->addValue('is_active', TRUE)
      ->addValue('is_test', FALSE)
      ->addValue('domain_id', 1)
      ->execute()
      ->first());
  }

  /**
   * Helper: Create a payment attempt against a contribution.
   */
  private function createPaymentAttempt(int $contributionId, ?int $paymentProcessorId, string $status = 'pending'): int {
    $attempt = PaymentAttempt::create(FALSE)
      ->addValue('contribution_id', $contributionId)
      ->addValue('contact_id', $this->contactId)
      ->addValue('processor_type', 'dummy')
      ->addValue('status', $status);

    if ($paymentProcessorId !== NULL) {
      $attempt->addValue('payment_processor_id', $paymentProcessorId);
    }

    return $this->idOf($attempt->execute()->first());
  }

  /**
   * Helper: Create a recurring contribution.
   *
   * @param int|null $paymentProcessorId
   *   Payment processor to link, if any.
   * @param bool|null $isEmailReceipt
   *   Receipt setting to store, or NULL to leave the default.
   */
  private function createRecurringContribution(?int $paymentProcessorId, ?bool $isEmailReceipt = NULL): int {
    $recur = ContributionRecur::create(FALSE)
      ->addValue('contact_id', $this->contactId)
      ->addValue('amount', 100.00)
      ->addValue('currency', 'GBP')
      ->addValue('frequency_unit:name', 'month')
      ->addValue('frequency_interval', 1)
      ->addValue('contribution_status_id:name', 'Pending');

    if ($paymentProcessorId !== NULL) {
      $recur->addValue('payment_processor_id', $paymentProcessorId);
    }

    if ($isEmailReceipt !== NULL) {
      $recur->addValue('is_email_receipt', $isEmailReceipt);
    }

    return $this->idOf($recur->execute()->first());
  }

  /**
   * Helper: Assert the contribution is Completed.
   */
  private function assertContributionCompleted(int $contributionId): void {
    $contribution = Contribution::get(FALSE)
      ->addSelect('contribution_status_id:name')
      ->addWhere('id', '=', $contributionId)
      ->execute()
      ->first();

    $this->assertIsArray($contribution);
    $this->assertSame('Completed', $contribution['contribution_status_id:name']);
  }

  /**
   * Helper: Assert a contribution receipt was sent.
   */
  private function assertReceiptSent(): void {
    $this->assertNotEmpty(
      $this->getSentContributionReceipts(),
      'Expected a contribution receipt to be sent'
    );
  }

  /**
   * Helper: Assert no contribution receipt was sent.
   */
  private function assertNoReceiptSent(): void {
    $this->assertSame(
      [],
      $this->getSentContributionReceipts(),
      'Expected no contribution receipt to be sent'
    );
  }

  /**
   * Helper: Get sent contribution receipt workflow names.
   *
   * @return array<int, string>
   */
  private function getSentContributionReceipts(): array {
    return array_values(array_filter(
      $this->sentMails,
      static fn (string $workflow): bool => strpos($workflow, 'contribution_') === 0
    ));
  }

  /**
   * Helper: The distinct payment processors recorded across a contribution's payment transactions.
   *
   * Completing a contribution writes several payment transactions, and they all carry the same
   * processor, so the distinct values are what the assertions are about.
   *
   * @return array<int, int|null>
   */
  private function getRecordedPaymentProcessorIds(int $contributionId): array {
    $entityTrxns = EntityFinancialTrxn::get(FALSE)
      ->addSelect('financial_trxn_id.payment_processor_id')
      ->addWhere('entity_table', '=', 'civicrm_contribution')
      ->addWhere('entity_id', '=', $contributionId)
      ->addWhere('financial_trxn_id.is_payment', '=', TRUE)
      ->execute();

    $processorIds = [];
    foreach ($entityTrxns as $entityTrxn) {
      $processorId = is_array($entityTrxn) ? ($entityTrxn['financial_trxn_id.payment_processor_id'] ?? NULL) : NULL;
      $processorIds[] = is_numeric($processorId) ? (int) $processorId : NULL;
    }

    return array_values(array_unique($processorIds, SORT_REGULAR));
  }

}
