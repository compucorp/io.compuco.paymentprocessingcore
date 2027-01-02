<?php

use CRM_Paymentprocessingcore_BAO_PaymentAttempt as PaymentAttempt;
use Civi\Api4\Contact;
use Civi\Api4\Contribution;

/**
 * Tests for CRM_Paymentprocessingcore_BAO_PaymentAttempt.
 *
 * @group headless
 */
class CRM_Paymentprocessingcore_BAO_PaymentAttemptTest extends BaseHeadlessTest {

  /**
   * @var int
   */
  private $contactId;

  /**
   * @var int
   */
  private $contributionId;

  /**
   * Set up test fixtures.
   */
  public function setUp(): void {
    parent::setUp();

    // Create test contact
    $this->contactId = Contact::create(FALSE)
      ->addValue('contact_type', 'Individual')
      ->addValue('first_name', 'Test')
      ->addValue('last_name', 'Donor')
      ->execute()
      ->first()['id'];

    // Create test contribution
    $this->contributionId = Contribution::create(FALSE)
      ->addValue('contact_id', $this->contactId)
      ->addValue('financial_type_id:name', 'Donation')
      ->addValue('total_amount', 100.00)
      ->addValue('currency', 'GBP')
      ->addValue('contribution_status_id:name', 'Pending')
      ->execute()
      ->first()['id'];
  }

  /**
   * Tests creating a payment attempt record.
   */
  public function testCreate() {
    $params = [
      'contribution_id' => $this->contributionId,
      'contact_id' => $this->contactId,
      'processor_type' => 'stripe',
      'status' => 'pending',
      'processor_session_id' => 'cs_test_123',
      'processor_payment_id' => 'pi_test_456',
    ];

    $attempt = PaymentAttempt::create($params);

    $this->assertNotNull($attempt->id);
    foreach ($params as $key => $value) {
      $this->assertEquals($value, $attempt->{$key}, "Field {$key} should match");
    }
  }

  /**
   * Tests finding payment attempt by contribution ID.
   */
  public function testFindByContributionId() {
    // Create attempt
    $params = [
      'contribution_id' => $this->contributionId,
      'contact_id' => $this->contactId,
      'processor_type' => 'stripe',
      'status' => 'pending',
    ];

    PaymentAttempt::create($params);

    // Find by contribution ID
    $found = PaymentAttempt::findByContributionId($this->contributionId);

    $this->assertNotNull($found);
    $this->assertEquals($this->contributionId, $found['contribution_id']);
    $this->assertEquals($this->contactId, $found['contact_id']);
    $this->assertEquals('stripe', $found['processor_type']);
  }

  /**
   * Tests finding payment attempt by session ID.
   */
  public function testFindBySessionId() {
    $sessionId = 'cs_test_session_123';

    // Create attempt
    $params = [
      'contribution_id' => $this->contributionId,
      'contact_id' => $this->contactId,
      'processor_type' => 'stripe',
      'status' => 'pending',
      'processor_session_id' => $sessionId,
    ];

    PaymentAttempt::create($params);

    // Find by session ID
    $found = PaymentAttempt::findBySessionId($sessionId, 'stripe');

    $this->assertNotNull($found);
    $this->assertEquals($sessionId, $found['processor_session_id']);
    $this->assertEquals('stripe', $found['processor_type']);
  }

  /**
   * Tests finding payment attempt by session ID with wrong processor type returns null.
   */
  public function testFindBySessionIdWrongProcessorType() {
    $sessionId = 'cs_test_session_456';

    // Create Stripe attempt
    PaymentAttempt::create([
      'contribution_id' => $this->contributionId,
      'contact_id' => $this->contactId,
      'processor_type' => 'stripe',
      'status' => 'pending',
      'processor_session_id' => $sessionId,
    ]);

    // Try to find with wrong processor type
    $found = PaymentAttempt::findBySessionId($sessionId, 'gocardless');

    $this->assertNull($found);
  }

  /**
   * Tests finding payment attempt by payment ID.
   */
  public function testFindByPaymentId() {
    $paymentId = 'pi_test_payment_789';

    // Create attempt
    $params = [
      'contribution_id' => $this->contributionId,
      'contact_id' => $this->contactId,
      'processor_type' => 'stripe',
      'status' => 'pending',
      'processor_payment_id' => $paymentId,
    ];

    PaymentAttempt::create($params);

    // Find by payment ID
    $found = PaymentAttempt::findByPaymentId($paymentId, 'stripe');

    $this->assertNotNull($found);
    $this->assertEquals($paymentId, $found['processor_payment_id']);
    $this->assertEquals('stripe', $found['processor_type']);
  }

  /**
   * Tests finding payment attempt by payment ID with wrong processor type returns null.
   */
  public function testFindByPaymentIdWrongProcessorType() {
    $paymentId = 'pi_test_payment_101';

    // Create Stripe attempt
    PaymentAttempt::create([
      'contribution_id' => $this->contributionId,
      'contact_id' => $this->contactId,
      'processor_type' => 'stripe',
      'status' => 'pending',
      'processor_payment_id' => $paymentId,
    ]);

    // Try to find with wrong processor type
    $found = PaymentAttempt::findByPaymentId($paymentId, 'gocardless');

    $this->assertNull($found);
  }

  /**
   * Tests getStatuses returns correct status options including processing.
   */
  public function testGetStatuses() {
    $statuses = PaymentAttempt::getStatuses();

    $this->assertIsArray($statuses);
    $this->assertArrayHasKey('pending', $statuses);
    $this->assertArrayHasKey('processing', $statuses);
    $this->assertArrayHasKey('completed', $statuses);
    $this->assertArrayHasKey('failed', $statuses);
    $this->assertArrayHasKey('cancelled', $statuses);

    $this->assertEquals('Pending', $statuses['pending']);
    $this->assertEquals('Processing', $statuses['processing']);
    $this->assertEquals('Completed', $statuses['completed']);
    $this->assertEquals('Failed', $statuses['failed']);
    $this->assertEquals('Cancelled', $statuses['cancelled']);
  }

  /**
   * Tests validateStatus accepts processing status.
   */
  public function testValidateStatusAcceptsProcessing(): void {
    // Should not throw exception.
    PaymentAttempt::validateStatus('processing');
    $this->assertTrue(TRUE);
  }

  /**
   * Tests validateStatus rejects invalid status.
   */
  public function testValidateStatusRejectsInvalid(): void {
    $this->expectException(\InvalidArgumentException::class);
    $this->expectExceptionMessage('Invalid PaymentAttempt status "invalid"');
    PaymentAttempt::validateStatus('invalid');
  }

  /**
   * Tests updateStatusAtomic succeeds when status matches.
   */
  public function testUpdateStatusAtomicSucceedsOnMatch(): void {
    // Create attempt with pending status.
    $attempt = PaymentAttempt::create([
      'contribution_id' => $this->contributionId,
      'contact_id' => $this->contactId,
      'processor_type' => 'stripe',
      'status' => 'pending',
    ]);

    // Atomic update from pending to processing should succeed.
    $this->assertNotNull($attempt);
    $result = PaymentAttempt::updateStatusAtomic((int) $attempt->id, 'pending', 'processing');

    $this->assertTrue($result);

    // Verify status was updated.
    $found = PaymentAttempt::findByContributionId($this->contributionId);
    $this->assertNotNull($found);
    $this->assertIsArray($found);
    $this->assertEquals('processing', $found['status']);
  }

  /**
   * Tests that a failed attempt can be put back to processing once, and without the payment that failed.
   */
  public function testStartRetryOnlyOnce(): void {
    $attempt = PaymentAttempt::create([
      'contribution_id' => $this->contributionId,
      'contact_id' => $this->contactId,
      'processor_type' => 'stripe',
      'processor_payment_id' => 'pi_failed',
      'status' => 'failed',
    ]);
    $this->assertNotNull($attempt);
    $failed = PaymentAttempt::findByContributionId($this->contributionId);
    $this->assertIsArray($failed);
    $this->assertIsString($failed['updated_date']);

    $this->assertFalse(PaymentAttempt::startRetry((int) $attempt->id, '2020-01-01 00:00:00'), 'The attempt failed again in the meantime');
    $this->assertTrue(PaymentAttempt::startRetry((int) $attempt->id, $failed['updated_date']));
    $this->assertFalse(PaymentAttempt::startRetry((int) $attempt->id, $failed['updated_date']), 'Another run started the retry');

    $started = PaymentAttempt::findByContributionId($this->contributionId);
    $this->assertIsArray($started);
    $this->assertSame('processing', $started['status']);
    $this->assertEmpty($started['processor_payment_id'] ?? NULL);
  }

  /**
   * Tests updateStatusAtomic fails when status does not match.
   */
  public function testUpdateStatusAtomicFailsOnMismatch(): void {
    // Create attempt with completed status.
    $attempt = PaymentAttempt::create([
      'contribution_id' => $this->contributionId,
      'contact_id' => $this->contactId,
      'processor_type' => 'stripe',
      'status' => 'completed',
    ]);

    // Atomic update expecting pending should fail.
    $this->assertNotNull($attempt);
    $result = PaymentAttempt::updateStatusAtomic((int) $attempt->id, 'pending', 'processing');

    $this->assertFalse($result);

    // Verify status was NOT updated.
    $found = PaymentAttempt::findByContributionId($this->contributionId);
    $this->assertNotNull($found);
    $this->assertIsArray($found);
    $this->assertEquals('completed', $found['status']);
  }

  /**
   * Tests updating an existing payment attempt.
   */
  public function testUpdate() {
    // Create initial attempt
    $params = [
      'contribution_id' => $this->contributionId,
      'contact_id' => $this->contactId,
      'processor_type' => 'stripe',
      'status' => 'pending',
    ];

    $attempt = PaymentAttempt::create($params);
    $attemptId = $attempt->id;

    // Update with session ID
    $updateParams = [
      'id' => $attemptId,
      'processor_session_id' => 'cs_test_updated_123',
      'status' => 'completed',
    ];

    $updated = PaymentAttempt::create($updateParams);

    $this->assertEquals($attemptId, $updated->id);
    $this->assertEquals('cs_test_updated_123', $updated->processor_session_id);
    $this->assertEquals('completed', $updated->status);
  }

  /**
   * Tests that contribution_id has UNIQUE constraint.
   *
   * This test verifies that attempting to create duplicate attempts for the
   * same contribution will fail, maintaining data integrity.
   */
  public function testContributionIdUniqueConstraint() {
    // Create first attempt
    $params = [
      'contribution_id' => $this->contributionId,
      'contact_id' => $this->contactId,
      'processor_type' => 'stripe',
      'status' => 'pending',
    ];

    PaymentAttempt::create($params);

    // Try to create duplicate attempt
    $this->expectException(\Exception::class);
    PaymentAttempt::create($params);
  }

  /**
   * Tests finding payment attempt returns NULL when not found.
   */
  public function testFindByContributionIdNotFound() {
    $nonExistentId = 999999;
    $found = PaymentAttempt::findByContributionId($nonExistentId);

    $this->assertNull($found);
  }

  /**
   * Tests finding payment attempt by session ID returns NULL when not found.
   */
  public function testFindBySessionIdNotFound() {
    $found = PaymentAttempt::findBySessionId('cs_nonexistent', 'stripe');

    $this->assertNull($found);
  }

  /**
   * Tests finding payment attempt by payment ID returns NULL when not found.
   */
  public function testFindByPaymentIdNotFound() {
    $found = PaymentAttempt::findByPaymentId('pi_nonexistent', 'stripe');

    $this->assertNull($found);
  }

}
