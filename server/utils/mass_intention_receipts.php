<?php

function massIntentionReceiptPolicy(): array
{
    static $policy = null;
    if ($policy === null) {
        $policy = require __DIR__ . '/../config/mass_intention_receipt.php';
    }
    return $policy;
}

function massIntentionReceiptNormalizeText(string $value): string
{
    $value = function_exists('mb_strtolower') ? mb_strtolower($value, 'UTF-8') : strtolower($value);
    return preg_replace('/[^\pL\pN]+/u', '', $value) ?? '';
}

function massIntentionReceiptNormalizeReference(string $value): string
{
    $normalized = strtoupper(preg_replace('/[^a-zA-Z0-9]+/', '', trim($value)) ?? '');
    return strlen($normalized) >= 4 && strlen($normalized) <= 100 ? $normalized : '';
}

function massIntentionReceiptParseAmountCents(string $value): ?int
{
    $value = preg_replace('/\bPHP\b|₱/iu', '', trim($value)) ?? '';
    if (!preg_match_all('/(?<![\d.,])(?:\d{1,3}(?:,\d{3})+|\d+)(?:\.\d{1,2})?(?![\d.,])/', $value, $matches)) {
        return null;
    }
    if (count($matches[0]) !== 1) {
        return null;
    }

    $amount = str_replace(',', '', $matches[0][0]);
    [$whole, $fraction] = array_pad(explode('.', $amount, 2), 2, '');
    if (strlen($whole) > 8) {
        return null;
    }
    return ((int) $whole * 100) + (int) str_pad($fraction, 2, '0');
}

function massIntentionReceiptFieldValue(array $field): ?string
{
    foreach (['valueString', 'valuePhoneNumber', 'valueInteger', 'valueNumber', 'valueDate', 'valueTime'] as $key) {
        if (isset($field[$key]) && is_scalar($field[$key])) {
            return trim((string) $field[$key]);
        }
    }
    if (is_array($field['valueCurrency'] ?? null)) {
        $currency = $field['valueCurrency'];
        if (is_numeric($currency['amount'] ?? null)) {
            return (string) $currency['amount'];
        }
    }
    if (is_scalar($field['content'] ?? null)) {
        return trim((string) $field['content']);
    }
    return null;
}

function massIntentionReceiptLines(array $analysis): array
{
    $lines = [];
    foreach (($analysis['pages'] ?? []) as $page) {
        foreach (($page['lines'] ?? []) as $line) {
            if (is_scalar($line['content'] ?? null)) {
                $value = trim((string) $line['content']);
                if ($value !== '') $lines[] = $value;
            }
        }
    }
    if ($lines === [] && is_string($analysis['content'] ?? null)) {
        $lines = array_values(array_filter(array_map('trim', preg_split('/\R/u', $analysis['content']) ?: [])));
    }
    return $lines;
}

function massIntentionReceiptLookup(
    array $analysis,
    array $labels,
    array $fieldNames = []
): array {
    $normalizedLabels = array_map('massIntentionReceiptNormalizeText', $labels);

    foreach (($analysis['keyValuePairs'] ?? []) as $pair) {
        $key = is_scalar($pair['key']['content'] ?? null) ? (string) $pair['key']['content'] : '';
        $normalizedKey = massIntentionReceiptNormalizeText($key);
        if ($normalizedKey === '' || !in_array($normalizedKey, $normalizedLabels, true)) continue;
        $value = is_scalar($pair['value']['content'] ?? null) ? trim((string) $pair['value']['content']) : '';
        if ($value !== '') {
            return [
                'value' => $value,
                'confidence' => is_numeric($pair['confidence'] ?? null) ? (float) $pair['confidence'] : null,
            ];
        }
    }

    $documentFields = $analysis['documents'][0]['fields'] ?? [];
    foreach ($fieldNames as $fieldName) {
        if (!is_array($documentFields[$fieldName] ?? null)) continue;
        $value = massIntentionReceiptFieldValue($documentFields[$fieldName]);
        if ($value !== null && $value !== '') {
            return [
                'value' => $value,
                'confidence' => is_numeric($documentFields[$fieldName]['confidence'] ?? null)
                    ? (float) $documentFields[$fieldName]['confidence']
                    : null,
            ];
        }
    }

    $lines = massIntentionReceiptLines($analysis);
    $alternation = implode('|', array_map(
        static fn(string $label): string => preg_quote($label, '~'),
        array_values(array_unique($labels))
    ));
    foreach ($lines as $index => $line) {
        if (preg_match('~^\s*(?:' . $alternation . ')\s*(?:[:：=\-]\s*)?(.+?)\s*$~iu', $line, $match) && trim($match[1]) !== '') {
            return ['value' => trim($match[1]), 'confidence' => null];
        }
        if (preg_match('~^\s*(?:' . $alternation . ')\s*[:：=\-]?\s*$~iu', $line) && isset($lines[$index + 1])) {
            $nextLine = trim($lines[$index + 1]);
            if ($nextLine !== '' && !preg_match('~^[\pL][\pL\s]{0,40}\s*[:：=]~u', $nextLine)) {
                return ['value' => $nextLine, 'confidence' => null];
            }
        }
    }
    return ['value' => null, 'confidence' => null];
}

function massIntentionReceiptNormalizeAccount(string $value): string
{
    $digits = preg_replace('/\D+/', '', $value) ?? '';
    if (str_starts_with($digits, '63') && strlen($digits) === 12) {
        return '0' . substr($digits, 2);
    }
    return $digits;
}

function massIntentionReceiptValidateAnalysis(
    array $analysis,
    array $policy,
    bool $duplicateReceipt = false
): array {
    $amountField = massIntentionReceiptLookup(
        $analysis,
        ['total amount sent'],
        ['TotalAmountSent']
    );
    $amountCents = is_string($amountField['value'] ?? null)
        ? massIntentionReceiptParseAmountCents($amountField['value'])
        : null;
    $minimumConfidence = (float) ($policy['ocr_confidence_minimum'] ?? 0.65);
    $amountStatus = $amountCents === null
        ? 'Requires Review'
        : (is_numeric($amountField['confidence'] ?? null) && (float) $amountField['confidence'] < $minimumConfidence
            ? 'Requires Review'
            : ($amountCents === (int) ($policy['required_amount_cents'] ?? 10000) ? 'Passed' : 'Failed'));
    $amountDisplay = $amountCents === null
        ? (is_string($amountField['value'] ?? null) ? trim($amountField['value']) : null)
        : sprintf('PHP %d.%02d', intdiv($amountCents, 100), $amountCents % 100);

    $recipientNameField = massIntentionReceiptLookup(
        $analysis,
        ['recipient name', 'recipient', 'sent to', 'paid to', 'receiver name', 'receiver', 'account name'],
        ['RecipientName', 'MerchantName']
    );
    $recipientAccountField = massIntentionReceiptLookup(
        $analysis,
        ['recipient account number', 'account number', 'recipient mobile number', 'mobile number', 'gcash number', 'recipient number'],
        ['RecipientAccountNumber', 'AccountNumber']
    );
    $recipientName = is_string($recipientNameField['value'] ?? null) ? trim($recipientNameField['value']) : '';
    $recipientAccount = is_string($recipientAccountField['value'] ?? null) ? trim($recipientAccountField['value']) : '';
    $normalizedName = massIntentionReceiptNormalizeText($recipientName);
    $nameMatches = false;
    foreach (($policy['recipient_name_aliases'] ?? []) as $alias) {
        $normalizedAlias = massIntentionReceiptNormalizeText((string) $alias);
        if ($normalizedAlias !== '' && str_contains($normalizedName, $normalizedAlias)) {
            $nameMatches = true;
            break;
        }
    }
    $normalizedAccount = massIntentionReceiptNormalizeAccount($recipientAccount);
    $accountMatches = false;
    foreach (($policy['recipient_account_numbers'] ?? []) as $account) {
        if ($normalizedAccount !== '' && $normalizedAccount === massIntentionReceiptNormalizeAccount((string) $account)) {
            $accountMatches = true;
            break;
        }
    }
    $recipientStatus = ($nameMatches || $accountMatches)
        ? 'Passed'
        : (($recipientName !== '' || $recipientAccount !== '') ? 'Failed' : 'Requires Review');

    $referenceField = massIntentionReceiptLookup(
        $analysis,
        ['transaction reference number', 'reference number', 'reference no', 'transaction id', 'transaction reference', 'ref no'],
        ['TransactionId', 'TransactionReference', 'ReferenceNumber']
    );
    $referenceNumber = is_string($referenceField['value'] ?? null) ? trim($referenceField['value']) : '';
    $normalizedReference = massIntentionReceiptNormalizeReference($referenceNumber);
    $referenceStatus = $normalizedReference !== '' ? 'Passed' : 'Requires Review';

    $dateField = massIntentionReceiptLookup($analysis, ['transaction date', 'date and time', 'date/time'], ['TransactionDate']);
    $timeField = massIntentionReceiptLookup($analysis, ['transaction time', 'time'], ['TransactionTime']);
    $transactionDate = is_string($dateField['value'] ?? null) ? trim($dateField['value']) : '';
    $transactionTime = is_string($timeField['value'] ?? null) ? trim($timeField['value']) : '';

    $statusField = massIntentionReceiptLookup(
        $analysis,
        ['transaction status', 'status', 'transaction result'],
        ['TransactionStatus', 'Status']
    );
    $transactionStatus = is_string($statusField['value'] ?? null) ? trim($statusField['value']) : '';
    $statusText = strtolower($transactionStatus);
    $isFailedTransaction = (bool) preg_match('/\b(failed|failure|pending|processing|declined|reversed|refunded|cancelled|canceled|unsuccessful)\b/i', $statusText);
    $isSuccessfulTransaction = (bool) preg_match('/\b(success|successful|successfully|completed|paid)\b/i', $statusText);
    $transactionStatusResult = $isFailedTransaction
        ? 'Failed'
        : ($isSuccessfulTransaction ? 'Passed' : 'Requires Review');
    if ($transactionStatus === '' && $isSuccessfulTransaction) {
        $transactionStatus = 'Successful';
    }

    $duplicateCheck = $duplicateReceipt ? 'Failed' : 'Passed';
    $amountOnlyValidation = filter_var(
        $policy['amount_only_validation'] ?? false,
        FILTER_VALIDATE_BOOLEAN
    );
    $checks = [$amountStatus, $referenceStatus, $duplicateCheck];
    if (!$amountOnlyValidation) {
        $checks[] = $recipientStatus;
        $checks[] = $transactionStatusResult;
    }
    $overallStatus = in_array('Failed', $checks, true)
        ? 'Failed'
        : (in_array('Requires Review', $checks, true) ? 'Requires Review' : 'Passed');
    $amountMessage = $amountStatus === 'Passed'
        ? 'Payment amount validated successfully. Amount sent: PHP 100.00.'
        : ($amountStatus === 'Failed'
            ? 'Invalid payment amount. The required payment for Mass Intention is PHP 100.00.'
            : 'Could not reliably read the amount sent. Please upload a clearer receipt.');
    $reasons = [];
    if ($amountStatus !== 'Passed') $reasons[] = $amountMessage;
    if (!$amountOnlyValidation && $recipientStatus === 'Failed') $reasons[] = 'The receipt recipient does not match the configured parish payment account.';
    elseif (!$amountOnlyValidation && $recipientStatus === 'Requires Review') $reasons[] = 'The receipt recipient could not be reliably identified.';
    if ($referenceStatus !== 'Passed') $reasons[] = 'A transaction reference number could not be reliably identified.';
    if (!$amountOnlyValidation && $transactionStatusResult === 'Failed') $reasons[] = 'The receipt indicates a failed, pending, reversed, or cancelled transaction.';
    elseif (!$amountOnlyValidation && $transactionStatusResult === 'Requires Review') $reasons[] = 'A successful transaction status could not be reliably identified.';
    if ($duplicateReceipt) $reasons = ['Reference already used'];

    return [
        'status' => $overallStatus,
        'amount_status' => $amountStatus,
        'amount_cents' => $amountCents,
        'detected_amount' => $amountDisplay,
        'amount_message' => $amountMessage,
        'recipient_status' => $recipientStatus,
        'recipient_name' => $recipientName ?: null,
        'recipient_account' => $recipientAccount ?: null,
        'transaction_reference' => $referenceNumber ?: null,
        'normalized_reference' => $normalizedReference ?: null,
        'reference_status' => $referenceStatus,
        'transaction_date' => $transactionDate ?: null,
        'transaction_time' => $transactionTime ?: null,
        'transaction_status' => $transactionStatus ?: null,
        'transaction_status_result' => $transactionStatusResult,
        'duplicate_check' => $duplicateCheck,
        'amount_only_validation' => $amountOnlyValidation,
        'settlement_verified' => false,
        'message' => $overallStatus === 'Passed' ? $amountMessage : implode(' ', $reasons),
    ];
}

function massIntentionReceiptDuplicateExists(PDO $db, string $fileHash, string $referenceHash = ''): bool
{
    if (
        !preg_match('/^[a-f0-9]{64}$/', $fileHash)
        || ($referenceHash !== '' && !preg_match('/^[a-f0-9]{64}$/', $referenceHash))
    ) {
        return true;
    }

    $extensions = ['jpg', 'jpeg', 'png', 'pdf'];
    $filenames = array_map(static fn(string $extension): string => "mass-receipt-{$fileHash}.{$extension}", $extensions);
    $duplicateCondition = 'rd.stored_filename IN (' . implode(',', array_fill(0, count($filenames), '?')) . ')';
    $parameters = $filenames;
    if ($referenceHash !== '') {
        $duplicateCondition .= ' OR rd.remarks LIKE ? OR rd.remarks LIKE ?';
        $parameters[] = '%"reference_sha256":"' . $referenceHash . '"%';
        $parameters[] = '%reference_sha256=' . $referenceHash . '%';
    }
    $stmt = $db->prepare(
        "SELECT 1
         FROM reservation_documents rd
         INNER JOIN reservations r ON r.id = rd.reservation_id
         WHERE r.service_type = 'Mass Intention'
           AND rd.document_type = 'payment_receipt'
           AND ({$duplicateCondition})
         LIMIT 1"
    );
    $stmt->execute($parameters);
    return (bool) $stmt->fetchColumn();
}

function massIntentionReceiptEvidenceIsBound(
    array $evidence,
    int $userId,
    string $stageId,
    string $fileHash
): bool {
    return (int) ($evidence['user_id'] ?? 0) === $userId
        && hash_equals((string) ($evidence['stage_id'] ?? ''), $stageId)
        && hash_equals((string) ($evidence['file_hash'] ?? ''), $fileHash)
        && (int) ($evidence['expires_at'] ?? 0) >= time();
}

function massIntentionReceiptEvidenceMatches(
    array $evidence,
    int $userId,
    string $stageId,
    string $fileHash
): bool {
    $validation = $evidence['validation'] ?? null;
    if (!is_array($validation)) return false;
    $amountOnlyValidation = !empty($validation['amount_only_validation']);

    return massIntentionReceiptEvidenceIsBound($evidence, $userId, $stageId, $fileHash)
        && ($validation['status'] ?? '') === 'Passed'
        && ($validation['amount_status'] ?? '') === 'Passed'
        && ($validation['amount_cents'] ?? null) === 10000
        && ($amountOnlyValidation || ($validation['recipient_status'] ?? '') === 'Passed')
        && ($validation['reference_status'] ?? '') === 'Passed'
        && ($amountOnlyValidation || ($validation['transaction_status_result'] ?? '') === 'Passed')
        && ($validation['duplicate_check'] ?? '') === 'Passed';
}

function massIntentionReceiptReservationDecision(
    array $validation,
    bool $autoApprovalEnabled,
    string $disabledReason = 'Automatic Mass Intention approval is disabled.'
): array
{
    if (($validation['status'] ?? '') !== 'Passed') {
        return ['status' => null, 'reason' => (string) ($validation['message'] ?? 'Receipt validation did not pass.')];
    }
    return $autoApprovalEnabled
        ? ['status' => 'Approved', 'reason' => 'Receipt checks passed, including Total Amount Sent PHP 100.00; actual payment settlement remains unverified.']
        : ['status' => null, 'reason' => $disabledReason];
}

function massIntentionReceiptAutoApprovalAllowed(
    string $userEmail,
    string $appEnvironment,
    string $remoteAddress,
    ?array $policy = null
): bool {
    $policy = $policy ?? massIntentionReceiptPolicy();
    if (empty($policy['auto_approval_enabled'])) {
        return false;
    }
    if (!empty($policy['booking_policy_authorized'])) {
        return true;
    }
    return !empty($policy['test_mode_enabled'])
        && strtolower(trim($appEnvironment)) === 'development'
        && in_array($remoteAddress, ['127.0.0.1', '::1'], true)
        && preg_match('/@example\.invalid$/i', trim($userEmail)) === 1;
}

function isAllowedMassIntentionReservationTransition(string $previous, string $next, bool $isAdmin): bool
{
    if (!$isAdmin) {
        return $next === 'Cancelled' && in_array($previous, ['Pending', 'Under Review'], true);
    }

    $allowed = [
        'Approved' => ['Paid', 'Completed', 'Cancelled'],
        'Paid' => ['Completed', 'Cancelled'],
        'Completed' => [],
        'Cancelled' => [],
    ];
    return in_array($next, $allowed[$previous] ?? [], true);
}

function massIntentionReceiptDocumentRemarks(array $validation, string $fileHash): string
{
    $reference = (string) ($validation['normalized_reference'] ?? '');
    $referenceHash = $reference !== '' ? hash('sha256', $reference) : '';
    $metadata = [
        'validation' => 'mass_intention_receipt_ocr_v1',
        'receipt_status' => (string) ($validation['status'] ?? 'Requires Review'),
        'amount_status' => (string) ($validation['amount_status'] ?? 'Requires Review'),
        'amount_cents' => $validation['amount_cents'] ?? null,
        'recipient_status' => (string) ($validation['recipient_status'] ?? 'Requires Review'),
        'transaction_reference' => $validation['transaction_reference'] ?? null,
        'reference_sha256' => $referenceHash,
        'file_sha256' => $fileHash,
        'transaction_status' => $validation['transaction_status'] ?? null,
        'duplicate_check' => (string) ($validation['duplicate_check'] ?? 'Requires Review'),
        'funds_received_verified' => false,
    ];
    $encoded = json_encode($metadata, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    if (!is_string($encoded)) {
        throw new RuntimeException('Receipt validation details could not be stored.');
    }
    return $encoded;
}

function storeMassIntentionReceiptEvidence(
    string $stageId,
    int $userId,
    string $fileHash,
    array $validation,
    int $lifetimeSeconds = 3600
): void {
    $_SESSION['mass_intention_receipt_evidence'] = is_array($_SESSION['mass_intention_receipt_evidence'] ?? null)
        ? $_SESSION['mass_intention_receipt_evidence']
        : [];
    foreach ($_SESSION['mass_intention_receipt_evidence'] as $knownStage => $knownEvidence) {
        if (
            !is_array($knownEvidence)
            || (int) ($knownEvidence['expires_at'] ?? 0) < time()
        ) {
            unset($_SESSION['mass_intention_receipt_evidence'][$knownStage]);
        }
    }
    $_SESSION['mass_intention_receipt_evidence'][$stageId] = [
        'stage_id' => $stageId,
        'user_id' => $userId,
        'file_hash' => $fileHash,
        'validation' => $validation,
        'expires_at' => time() + max(60, min(3600, $lifetimeSeconds)),
    ];
}
