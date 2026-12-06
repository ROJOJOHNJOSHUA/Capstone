<?php

require_once __DIR__ . '/../utils/mass_intention_receipts.php';

function assertMassReceipt(bool $condition, string $message): void
{
    if (!$condition) {
        fwrite(STDERR, $message . PHP_EOL);
        exit(1);
    }
}

$policy = [
    'required_amount_cents' => 10000,
    'recipient_name_aliases' => ['Holy Family Parish'],
    'recipient_account_numbers' => ['09673941188'],
    'ocr_confidence_minimum' => 0.65,
    'amount_only_validation' => false,
];
$validAnalysis = [
    'keyValuePairs' => [
        ['key' => ['content' => 'Transaction Fee'], 'value' => ['content' => 'PHP 5.00']],
        ['key' => ['content' => 'Remaining Balance'], 'value' => ['content' => 'PHP 200.00']],
        ['key' => ['content' => 'Total Amount Sent'], 'value' => ['content' => '₱100.00'], 'confidence' => 0.98],
        ['key' => ['content' => 'Recipient Name'], 'value' => ['content' => 'Holy Family Parish']],
        ['key' => ['content' => 'Transaction Reference Number'], 'value' => ['content' => 'GC12345678']],
        ['key' => ['content' => 'Transaction Status'], 'value' => ['content' => 'Successful']],
        ['key' => ['content' => 'Transaction Date'], 'value' => ['content' => '2025-03-01']],
    ],
];

$valid = massIntentionReceiptValidateAnalysis($validAnalysis, $policy);
assertMassReceipt($valid['status'] === 'Passed', 'A fully labeled PHP 100 receipt should pass.');
assertMassReceipt($valid['amount_cents'] === 10000, 'Total Amount Sent must take priority over fees and balances.');
assertMassReceipt($valid['detected_amount'] === 'PHP 100.00', 'The detected amount should use a normalized currency format.');
assertMassReceipt($valid['settlement_verified'] === false, 'OCR must not claim payment settlement was verified.');

foreach (['PHP 100.00', '₱100.00', '100.00', '100'] as $amount) {
    assertMassReceipt(
        massIntentionReceiptParseAmountCents($amount) === 10000,
        "Equivalent PHP 100 amount format was not parsed: {$amount}"
    );
}
foreach (['PHP 50.00', '₱150.00'] as $amount) {
    $analysis = $validAnalysis;
    $analysis['keyValuePairs'][2]['value']['content'] = $amount;
    assertMassReceipt(
        massIntentionReceiptValidateAnalysis($analysis, $policy)['amount_status'] === 'Failed',
        "Incorrect amount should fail: {$amount}"
    );
}

$unreadable = $validAnalysis;
$unreadable['keyValuePairs'][2]['value']['content'] = 'one hundred pesos';
assertMassReceipt(
    massIntentionReceiptValidateAnalysis($unreadable, $policy)['status'] === 'Requires Review',
    'An unreadable amount must require review.'
);

$wrongRecipient = $validAnalysis;
$wrongRecipient['keyValuePairs'][3]['value']['content'] = 'Unknown Store';
$wrongRecipientValidation = massIntentionReceiptValidateAnalysis($wrongRecipient, $policy);
assertMassReceipt(
    $wrongRecipientValidation['amount_status'] === 'Passed'
        && $wrongRecipientValidation['recipient_status'] === 'Failed'
        && $wrongRecipientValidation['status'] === 'Failed'
        && massIntentionReceiptReservationDecision($wrongRecipientValidation, true)['status'] === null,
    'An incorrect recipient must fail the overall receipt validation.'
);

$pending = $validAnalysis;
$pending['keyValuePairs'][5]['value']['content'] = 'Pending';
assertMassReceipt(
    massIntentionReceiptValidateAnalysis($pending, $policy)['transaction_status_result'] === 'Failed'
        && massIntentionReceiptValidateAnalysis($pending, $policy)['status'] === 'Failed',
    'A pending transaction must fail the overall receipt validation.'
);

$missingReference = $validAnalysis;
array_splice($missingReference['keyValuePairs'], 4, 1);
assertMassReceipt(
    massIntentionReceiptValidateAnalysis($missingReference, $policy)['status'] === 'Requires Review'
        && massIntentionReceiptValidateAnalysis($missingReference, $policy)['reference_status'] === 'Requires Review',
    'A missing transaction reference must require review.'
);
$amountOnlyPolicy = array_merge($policy, ['amount_only_validation' => true]);
$screenshotReceipt = [
    'keyValuePairs' => array_values(array_filter(
        $validAnalysis['keyValuePairs'],
        static fn(array $pair): bool => in_array(
            $pair['key']['content'] ?? '',
            ['Total Amount Sent', 'Transaction Reference Number', 'Transaction Date'],
            true
        )
    )),
];
$screenshotValidation = massIntentionReceiptValidateAnalysis($screenshotReceipt, $amountOnlyPolicy);
assertMassReceipt(
    $screenshotValidation['status'] === 'Passed'
        && $screenshotValidation['amount_status'] === 'Passed'
        && $screenshotValidation['recipient_status'] === 'Requires Review'
        && $screenshotValidation['transaction_status_result'] === 'Requires Review'
        && $screenshotValidation['reference_status'] === 'Passed'
        && massIntentionReceiptReservationDecision($screenshotValidation, true)['status'] === 'Approved',
    'A labelled PHP 100 receipt with a reference must pass when recipient/status are unreadable.'
);
$explicitWrongRecipient = massIntentionReceiptValidateAnalysis($wrongRecipient, $amountOnlyPolicy);
$explicitPending = massIntentionReceiptValidateAnalysis($pending, $amountOnlyPolicy);
assertMassReceipt(
    $explicitWrongRecipient['status'] === 'Passed'
        && $explicitWrongRecipient['recipient_status'] === 'Failed'
        && $explicitPending['status'] === 'Passed'
        && $explicitPending['transaction_status_result'] === 'Failed',
    'Amount-only validation must not block on recipient or transaction-status results.'
);
assertMassReceipt(
    massIntentionReceiptValidateAnalysis($validAnalysis, $policy, true)['status'] === 'Failed',
    'A reused receipt must fail validation.'
);
assertMassReceipt(
    massIntentionReceiptValidateAnalysis($validAnalysis, $policy, true)['message'] === 'Reference already used',
    'A reused receipt must display the concise duplicate-reference message.'
);
$amountSentOnly = $validAnalysis;
$amountSentOnly['keyValuePairs'][2]['key']['content'] = 'Amount Sent';
assertMassReceipt(
    massIntentionReceiptValidateAnalysis($amountSentOnly, $policy)['status'] === 'Requires Review',
    'An amount without the exact Total Amount Sent label must require review.'
);

$stageId = 'c03c880c-3a4b-41fd-9dcf-755e50b79d83';
$fileHash = hash('sha256', 'synthetic receipt');
$evidence = [
    'user_id' => 42,
    'stage_id' => $stageId,
    'file_hash' => $fileHash,
    'expires_at' => time() + 60,
    'validation' => $valid,
];
assertMassReceipt(
    massIntentionReceiptEvidenceMatches($evidence, 42, $stageId, $fileHash),
    'Matching server-side receipt evidence should be accepted.'
);
$amountOnlyEvidence = $evidence;
$amountOnlyEvidence['validation'] = $screenshotValidation;
assertMassReceipt(
    massIntentionReceiptEvidenceMatches($amountOnlyEvidence, 42, $stageId, $fileHash),
    'Server-side evidence must accept unreadable recipient/status fields in amount-only mode.'
);
$amountOnlyEvidence['validation'] = massIntentionReceiptValidateAnalysis($pending, $policy, true);
assertMassReceipt(
    !massIntentionReceiptEvidenceMatches($amountOnlyEvidence, 42, $stageId, $fileHash),
    'Server-side evidence must reject failed transaction and duplicate checks.'
);
assertMassReceipt(
    !massIntentionReceiptEvidenceMatches($evidence, 43, $stageId, $fileHash),
    'Receipt evidence bound to a different user must be rejected.'
);
assertMassReceipt(
    massIntentionReceiptReservationDecision($valid, true)['status'] === 'Approved',
    'The enabled approval policy should approve a passed receipt.'
);
assertMassReceipt(
    massIntentionReceiptReservationDecision($valid, false)['status'] === null,
    'The disabled approval policy must not create an unapproved reservation.'
);
$testPolicy = [
    'auto_approval_enabled' => true,
    'test_mode_enabled' => true,
    'booking_policy_authorized' => false,
];
assertMassReceipt(
    massIntentionReceiptAutoApprovalAllowed(
        'mass-e2e-123@example.invalid',
        'development',
        '127.0.0.1',
        $testPolicy
    ),
    'Loopback synthetic identities should be allowed in isolated test mode.'
);
assertMassReceipt(
    !massIntentionReceiptAutoApprovalAllowed(
        'parishioner@example.com',
        'development',
        '127.0.0.1',
        $testPolicy
    )
        && !massIntentionReceiptAutoApprovalAllowed(
            'mass-e2e-123@example.invalid',
            'development',
            '192.0.2.1',
            $testPolicy
        ),
    'Test mode must reject real parishioner identities and non-loopback requests.'
);
$authorizedPolicy = $testPolicy;
$authorizedPolicy['booking_policy_authorized'] = true;
assertMassReceipt(
    massIntentionReceiptAutoApprovalAllowed(
        'parishioner@example.com',
        'production',
        '203.0.113.1',
        $authorizedPolicy
    ),
    'An explicitly authorized booking policy should support the parish-approved live workflow.'
);
assertMassReceipt(
    isAllowedMassIntentionReservationTransition('Approved', 'Paid', true)
        && isAllowedMassIntentionReservationTransition('Approved', 'Completed', true)
        && isAllowedMassIntentionReservationTransition('Approved', 'Cancelled', true)
        && isAllowedMassIntentionReservationTransition('Paid', 'Completed', true)
        && isAllowedMassIntentionReservationTransition('Paid', 'Cancelled', true)
        && !isAllowedMassIntentionReservationTransition('Under Review', 'Approved', true),
    'Mass Intention status transitions must follow the configured booking lifecycle.'
);

$previousAutoApproval = getenv('MASS_INTENTION_AUTO_APPROVAL_ENABLED');
$previousTestMode = getenv('MASS_INTENTION_AUTO_APPROVAL_TEST_MODE');
$previousAuthorization = getenv('MASS_INTENTION_OCR_BOOKING_POLICY_AUTHORIZED');
putenv('MASS_INTENTION_AUTO_APPROVAL_ENABLED=true');
putenv('MASS_INTENTION_AUTO_APPROVAL_TEST_MODE=true');
putenv('MASS_INTENTION_OCR_BOOKING_POLICY_AUTHORIZED=false');
$enabledPolicy = require __DIR__ . '/../config/mass_intention_receipt.php';
assertMassReceipt($enabledPolicy['auto_approval_enabled'] === true, 'The approval configuration must load a true environment value.');
assertMassReceipt($enabledPolicy['test_mode_enabled'] === true, 'The approval test-mode configuration must load.');
assertMassReceipt($enabledPolicy['booking_policy_authorized'] === false, 'The local test must not imply parish authorization.');
putenv('MASS_INTENTION_AUTO_APPROVAL_ENABLED=false');
$disabledPolicy = require __DIR__ . '/../config/mass_intention_receipt.php';
assertMassReceipt($disabledPolicy['auto_approval_enabled'] === false, 'The approval configuration must load a false environment value.');
foreach ([
    'MASS_INTENTION_AUTO_APPROVAL_ENABLED' => $previousAutoApproval,
    'MASS_INTENTION_AUTO_APPROVAL_TEST_MODE' => $previousTestMode,
    'MASS_INTENTION_OCR_BOOKING_POLICY_AUTHORIZED' => $previousAuthorization,
] as $name => $value) {
    putenv($value === false ? $name : $name . '=' . $value);
}

echo "Mass Intention receipt validation tests passed.\n";
