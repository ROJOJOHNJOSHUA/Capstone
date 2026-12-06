<?php

$developmentAmountValidation = strtolower((string) (getenv('APP_ENV') ?: 'production')) === 'development';

return [
    'required_amount_cents' => 10000,
    'recipient_name_aliases' => ['Holy Family Parish'],
    'recipient_account_numbers' => ['09673941188'],
    'ocr_confidence_minimum' => 0.65,
    'amount_only_validation' => filter_var(
        getenv('MASS_INTENTION_AMOUNT_ONLY_RECEIPT_VALIDATION')
            ?: ($developmentAmountValidation ? 'true' : 'false'),
        FILTER_VALIDATE_BOOLEAN
    ),
    // Keep disabled outside isolated localhost testing until the parish authorizes OCR-based booking approval.
    'auto_approval_enabled' => filter_var(
        getenv('MASS_INTENTION_AUTO_APPROVAL_ENABLED') ?: 'false',
        FILTER_VALIDATE_BOOLEAN
    ),
    'test_mode_enabled' => filter_var(
        getenv('MASS_INTENTION_AUTO_APPROVAL_TEST_MODE') ?: 'false',
        FILTER_VALIDATE_BOOLEAN
    ),
    'booking_policy_authorized' => filter_var(
        getenv('MASS_INTENTION_OCR_BOOKING_POLICY_AUTHORIZED') ?: 'false',
        FILTER_VALIDATE_BOOLEAN
    ),
];
