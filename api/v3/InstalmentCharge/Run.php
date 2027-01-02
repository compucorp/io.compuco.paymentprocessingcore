<?php

use Civi\Paymentprocessingcore\Service\InstalmentChargeService;

/**
 * InstalmentCharge.Run API.
 *
 * Charge due instalment contributions by selecting eligible Pending/Partially
 * paid contributions and dispatching events for processor-specific charging.
 *
 * @param array $params
 *   API parameters:
 *   - processor_type: (required) Payment processor type name(s). Can be:
 *     - Single type: "Stripe"
 *     - Comma-separated: "Stripe,GoCardless"
 *     - Array: ["Stripe", "GoCardless"]
 *   - batch_size: (required) Max records to process PER processor type.
 *   - max_retry_count: (optional, default: 3) Max failure count before skipping.
 *   - retry_days: (optional, default: "3,5,7") Days to wait before each retry of a
 *     failed instalment, comma-separated. Empty for no retries.
 *
 * @return array
 *   API result with processing summary.
 *
 * @throws \CRM_Core_Exception
 */
function civicrm_api3_instalment_charge_Run(array $params): array {
  // Parse processor_type following CiviCRM patterns.
  $processorTypes = _civicrm_api3_instalment_charge_parse_processor_types($params);

  if (empty($processorTypes)) {
    throw new \CRM_Core_Exception('processor_type is required. Specify which processor type(s) to charge (e.g., "Stripe" or "Stripe,GoCardless").');
  }

  $batchSize = (int) $params['batch_size'];
  $maxRetryCount = (int) ($params['max_retry_count'] ?? InstalmentChargeService::DEFAULT_MAX_RETRY_COUNT);
  $retryDays = _civicrm_api3_instalment_charge_parse_retry_days($params);

  if ($batchSize <= 0) {
    throw new \CRM_Core_Exception('batch_size must be a positive integer');
  }

  if ($maxRetryCount < 0) {
    throw new \CRM_Core_Exception('max_retry_count must be a non-negative integer');
  }

  $service = \Civi::service('paymentprocessingcore.instalment_charge');
  if (!$service instanceof InstalmentChargeService) {
    throw new \CRM_Core_Exception('instalment_charge service must return InstalmentChargeService');
  }

  $result = $service->chargeInstalments($processorTypes, $batchSize, $maxRetryCount, $retryDays);

  return civicrm_api3_create_success($result, $params, 'InstalmentCharge', 'Run');
}

/**
 * Parse processor_type parameter into array.
 *
 * Handles multiple input formats following CiviCRM patterns:
 * - Already an array: use as-is
 * - Array with 'IN' key: extract values (CiviCRM API convention)
 * - Comma-separated string: split into array
 * - Single string: wrap in array
 *
 * @param array $params
 *   API parameters.
 *
 * @return array<string>
 *   Array of processor type names (may be empty).
 */
function _civicrm_api3_instalment_charge_parse_processor_types(array $params): array {
  if (empty($params['processor_type'])) {
    return [];
  }

  $value = $params['processor_type'];

  // Already an array.
  if (is_array($value)) {
    // Handle CiviCRM API 'IN' format: ['IN' => ['Stripe', 'GoCardless']].
    if (!empty($value['IN'])) {
      $value = $value['IN'];
    }
    // Filter and return.
    return array_values(array_filter(array_map('trim', $value)));
  }

  // String value - could be comma-separated or single value.
  if (is_string($value)) {
    $types = array_map('trim', explode(',', $value));
    return array_values(array_filter($types));
  }

  return [];
}

/**
 * Parse retry_days parameter into array.
 *
 * @param array $params
 *   API parameters.
 *
 * @return array<int>
 *   Days to wait before each retry (may be empty).
 *
 * @throws \CRM_Core_Exception
 */
function _civicrm_api3_instalment_charge_parse_retry_days(array $params): array {
  $value = $params['retry_days'] ?? InstalmentChargeService::DEFAULT_RETRY_DAYS;
  $days = is_array($value) ? $value : explode(',', (string) $value);
  $days = array_filter(array_map('trim', $days), fn(string $wait): bool => $wait !== '');

  foreach ($days as $wait) {
    if (!ctype_digit($wait) || (int) $wait < 1) {
      throw new \CRM_Core_Exception('retry_days must be whole numbers of 1 or more, separated by commas (e.g., "3,5,7")');
    }
  }

  return array_values(array_map('intval', $days));
}

/**
 * InstalmentCharge.Run API specification.
 *
 * @param array $spec
 *   API specification array.
 */
function _civicrm_api3_instalment_charge_Run_spec(array &$spec): void {
  $spec['processor_type'] = [
    'title' => 'Processor Type',
    'description' => 'Payment processor type name(s) to charge. Comma-separated for multiple (e.g., "Stripe,GoCardless"), or array. Only processors with event subscribers will process charges.',
    'type' => CRM_Utils_Type::T_STRING,
    'api.required' => TRUE,
  ];
  $spec['batch_size'] = [
    'title' => 'Batch Size',
    'description' => 'Maximum number of contributions to process PER processor type.',
    'type' => CRM_Utils_Type::T_INT,
    'api.required' => TRUE,
  ];
  $spec['max_retry_count'] = [
    'title' => 'Max Retry Count',
    'description' => 'Maximum recurring contribution failure count before skipping. It counts the instalments that failed in a row, not the retries of each one.',
    'type' => CRM_Utils_Type::T_INT,
    'api.required' => FALSE,
    'api.default' => InstalmentChargeService::DEFAULT_MAX_RETRY_COUNT,
  ];
  $spec['retry_days'] = [
    'title' => 'Retry Days',
    'description' => 'Days to wait before each retry of a failed instalment, separated by commas. "3,5,7" makes 3 retries: 3 days after the first try, 5 days after that, and 7 days after that. Empty for no retries.',
    'type' => CRM_Utils_Type::T_STRING,
    'api.required' => FALSE,
    'api.default' => implode(',', InstalmentChargeService::DEFAULT_RETRY_DAYS),
  ];
}
