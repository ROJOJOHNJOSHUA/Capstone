<?php

function marriageAutoApprovalEnabled(): bool
{
    return filter_var(getenv('MARRIAGE_AUTO_APPROVAL_ENABLED') ?: 'false', FILTER_VALIDATE_BOOLEAN);
}

function marriageAutoApprovalTestModeEnabled(): bool
{
    if (
        strtolower((string) (getenv('APP_ENV') ?: '')) !== 'development'
        || !filter_var(getenv('MARRIAGE_AUTO_APPROVAL_TEST_MODE') ?: 'false', FILTER_VALIDATE_BOOLEAN)
    ) {
        return false;
    }

    $host = strtolower((string) parse_url('http://' . (string) ($_SERVER['HTTP_HOST'] ?? ''), PHP_URL_HOST));
    $remoteAddress = (string) ($_SERVER['REMOTE_ADDR'] ?? '');
    return in_array($host, ['localhost', '127.0.0.1', '::1'], true)
        && in_array($remoteAddress, ['127.0.0.1', '::1'], true);
}

function marriageValidationPolicy(): array
{
    return require __DIR__ . '/../config/marriage_validation.php';
}

function marriageBookingApprovalPolicy(array $policy): array
{
    $configured = is_array($policy['booking_approval'] ?? null)
        ? $policy['booking_approval']
        : [];
    $configuredMode = strtolower(trim((string) (getenv('MARRIAGE_BOOKING_APPROVAL_POLICY') ?: ($configured['mode'] ?? 'authenticity_required'))));
    $mode = in_array($configuredMode, ['authenticity_required', 'ocr_only'], true)
        ? $configuredMode
        : 'authenticity_required';

    return [
        'mode' => $mode,
        'ocr_only_authorized' => filter_var(
            getenv('MARRIAGE_OCR_BOOKING_POLICY_AUTHORIZED')
                ?: (!empty($configured['ocr_only_authorized']) ? 'true' : 'false'),
            FILTER_VALIDATE_BOOLEAN
        ),
    ];
}

function isAllowedMarriageReservationTransition(string $previousStatus, string $nextStatus, bool $isAdmin): bool
{
    $transitions = $isAdmin
        ? [
            'Pending' => ['Cancelled'],
            'Under Review' => ['Cancelled'],
            'Approved' => ['Paid', 'Cancelled'],
            'Paid' => ['Completed', 'Cancelled'],
        ]
        : [
            'Pending' => ['Cancelled'],
            'Under Review' => ['Cancelled'],
        ];

    return in_array($nextStatus, $transitions[$previousStatus] ?? [], true);
}

function normalizeMarriageValidationText(string $value): string
{
    if (function_exists('iconv')) {
        $ascii = iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $value);
        if (is_string($ascii)) {
            $value = $ascii;
        }
    }

    return trim((string) preg_replace('/[^a-z0-9]+/', ' ', strtolower($value)));
}

function marriageValidationAnalysisText(array $analysis): string
{
    $parts = [(string) ($analysis['content'] ?? '')];
    foreach (($analysis['pages'] ?? []) as $page) {
        foreach (($page['lines'] ?? []) as $line) {
            if (is_array($line)) {
                $parts[] = (string) ($line['content'] ?? '');
            }
        }
    }

    return normalizeMarriageValidationText(implode(' ', $parts));
}

function marriageValidationNameTokens(?array $person, bool $allowMiddleInitial = false): array
{
    $required = [];
    foreach (['firstName', 'lastName', 'suffix'] as $field) {
        $normalized = normalizeMarriageValidationText((string) ($person[$field] ?? ''));
        if ($normalized !== '') {
            array_push($required, ...explode(' ', $normalized));
        }
    }

    $middle = normalizeMarriageValidationText((string) ($person['middleName'] ?? ''));
    $middleTokens = $middle === '' ? [] : explode(' ', $middle);
    if ($allowMiddleInitial) {
        $middleTokens = array_map(static fn(string $token): string => substr($token, 0, 1), $middleTokens);
    }

    return [$required, $middleTokens];
}

function marriageValidationNameMatches(string $text, ?array $person, bool $allowMiddleInitial = false): bool
{
    [$required, $middleTokens] = marriageValidationNameTokens($person, $allowMiddleInitial);
    $documentTokens = array_fill_keys(explode(' ', $text), true);

    if ($required === [] || array_diff_key(array_fill_keys($required, true), $documentTokens) !== []) {
        return false;
    }

    if ($allowMiddleInitial) {
        $fullMiddle = normalizeMarriageValidationText((string) ($person['middleName'] ?? ''));
        $fullTokens = $fullMiddle === '' ? [] : explode(' ', $fullMiddle);
        foreach ($fullTokens as $token) {
            if (!isset($documentTokens[$token]) && !isset($documentTokens[substr($token, 0, 1)])) {
                return false;
            }
        }
        return true;
    }

    return array_diff_key(array_fill_keys($middleTokens, true), $documentTokens) === [];
}

function marriageValidationIdentityHash(
    string $documentType,
    ?array $brideName,
    ?array $groomName
): string {
    $names = [];
    if (str_starts_with($documentType, 'bride_')) {
        $names[] = $brideName ?? [];
    } elseif (str_starts_with($documentType, 'groom_')) {
        $names[] = $groomName ?? [];
    } else {
        $names = [$brideName ?? [], $groomName ?? []];
    }

    $canonical = array_map(static function (array $person): array {
        return array_map(
            static fn(string $key): string => normalizeMarriageValidationText((string) ($person[$key] ?? '')),
            ['firstName', 'middleName', 'lastName', 'suffix', 'dateOfBirth']
        );
    }, $names);

    return hash('sha256', json_encode($canonical, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
}

function marriageValidationDateMatches(string $text, string $date): bool
{
    $parsed = DateTimeImmutable::createFromFormat('!Y-m-d', $date);
    if (!$parsed || $parsed->format('Y-m-d') !== $date) {
        return false;
    }

    $formats = [
        'j F Y',
        'F j Y',
        'n j Y',
        'j n Y',
        'Y n j',
        'Y m d',
        'm d Y',
        'd m Y',
    ];
    $normalizedText = normalizeMarriageValidationText($text);
    $dobLabelPosition = strpos($normalizedText, 'date of birth');
    $searchText = $dobLabelPosition === false
        ? $normalizedText
        : substr($normalizedText, $dobLabelPosition, 100);

    foreach ($formats as $format) {
        $candidate = normalizeMarriageValidationText($parsed->format($format));
        if ($candidate !== '' && str_contains($searchText, $candidate)) {
            return true;
        }
    }
    return false;
}

function validateMarriageDocumentAnalysis(
    string $documentType,
    array $analysis,
    ?array $brideName,
    ?array $groomName
): array {
    $text = marriageValidationAnalysisText($analysis);
    if ($text === '') {
        return ['status' => 'review-required', 'message' => 'OCR could not read document text.'];
    }

    $policy = marriageValidationPolicy();
    $patterns = $policy['document_type_patterns'][$documentType] ?? [];
    $typeRecognized = false;
    foreach ($patterns as $pattern) {
        if (str_contains($text, normalizeMarriageValidationText((string) $pattern))) {
            $typeRecognized = true;
            break;
        }
    }

    $allowMiddleInitial = $documentType === 'pre_cana_certificate';
    if (str_starts_with($documentType, 'bride_') && !marriageValidationNameMatches($text, $brideName, $allowMiddleInitial)) {
        return ['status' => 'review-required', 'message' => 'The Bride name could not be matched to the document.'];
    }
    if (str_starts_with($documentType, 'groom_') && !marriageValidationNameMatches($text, $groomName, $allowMiddleInitial)) {
        return ['status' => 'review-required', 'message' => 'The Groom name could not be matched to the document.'];
    }
    if (
        $documentType === 'pre_cana_certificate'
        && (!marriageValidationNameMatches($text, $brideName, true)
            || !marriageValidationNameMatches($text, $groomName, true))
    ) {
        return ['status' => 'review-required', 'message' => 'Both Bride and Groom names must appear on the Pre-Cana document.'];
    }
    if ($documentType === 'bride_birth_certificate') {
        $dateOfBirth = (string) ($brideName['dateOfBirth'] ?? '');
        if ($dateOfBirth === '' || !marriageValidationDateMatches($text, $dateOfBirth)) {
            return ['status' => 'review-required', 'message' => "The Bride's birth date could not be matched to the birth certificate."];
        }
    }
    if ($documentType === 'groom_birth_certificate') {
        $dateOfBirth = (string) ($groomName['dateOfBirth'] ?? '');
        if ($dateOfBirth === '' || !marriageValidationDateMatches($text, $dateOfBirth)) {
            return ['status' => 'review-required', 'message' => "The Groom's birth date could not be matched to the birth certificate."];
        }
    }

    if ($documentType === 'bride_cenomar' || $documentType === 'groom_cenomar') {
        $index = '(?:our )?national (?:indices|indicies|indicis|indexes?|index) of marriage';
        $preposition = '(?:in|on)';
        $absentPattern = '/\b(?:does not|do not|did not|not) appear ' . $preposition . ' ' . $index . '\b/';
        $indicatesIndexAbsence = preg_match($absentPattern, $text) === 1;
        $textWithoutNegativeIndexStatement = preg_replace($absentPattern, ' ', $text);
        $indicatesNoMarriage = preg_match('/\bno (?:record of )?marriage(?: record)?\b/', $text) === 1
            || $indicatesIndexAbsence;
        $indicatesMarriage = preg_match('/\b(?:already married|previously married|formerly married|has been married|is married|married before)\b/', $text) === 1
            || preg_match('/\b(?:appears?|is listed|was found|is found|appeared) ' . $preposition . ' ' . $index . '\b/', (string) $textWithoutNegativeIndexStatement) === 1;
        $indexStatementPresent = preg_match('/\b(?:appears?|does not appear|do not appear|did not appear|not appear) ' . $preposition . ' ' . $index . '\b/', $text) === 1;

        if ($indicatesMarriage && !$indicatesNoMarriage) {
            return ['status' => 'ineligible', 'message' => 'The matching name appears to have a marriage record. Contact the parish office for further verification.'];
        }
        if (
            $indicatesMarriage
            || !$indicatesNoMarriage
            || (!$typeRecognized && !$indexStatementPresent)
        ) {
            return ['status' => 'review-required', 'message' => 'OCR could not reliably determine the CENOMAR result. Replace the document or contact the parish office for exceptional review.'];
        }
        if (!$typeRecognized && !$indicatesIndexAbsence) {
            return ['status' => 'review-required', 'message' => 'OCR could not confirm the CENOMAR document type.'];
        }
        return ['status' => 'verified', 'message' => 'The matching name has a clear no-marriage-record result.'];
    }

    if (!$typeRecognized) {
        return ['status' => 'review-required', 'message' => 'OCR could not confirm the required document type.'];
    }

    return ['status' => 'verified', 'message' => 'OCR document type and identity checks passed.'];
}

function storeMarriageDocumentValidationEvidence(
    string $stageId,
    int $userId,
    string $documentType,
    string $fileHash,
    string $identityHash,
    array $validation,
    int $reservationId = 0
): void {
    if (!preg_match('/^[a-f0-9-]{36}$/', $stageId)) {
        return;
    }

    $_SESSION['marriage_validation_evidence'] = is_array($_SESSION['marriage_validation_evidence'] ?? null)
        ? $_SESSION['marriage_validation_evidence']
        : [];
    $now = time();
    foreach ($_SESSION['marriage_validation_evidence'] as $knownStage => $stage) {
        if (!is_array($stage) || (int) ($stage['expires_at'] ?? 0) <= $now) {
            unset($_SESSION['marriage_validation_evidence'][$knownStage]);
        }
    }

    $stage = $_SESSION['marriage_validation_evidence'][$stageId] ?? [];
    if (!is_array($stage) || (int) ($stage['user_id'] ?? $userId) !== $userId) {
        $stage = [];
    }
    $stage['user_id'] = $userId;
    $stage['reservation_id'] = $reservationId;
    $stage['created_at'] = (int) ($stage['created_at'] ?? $now);
    $stage['expires_at'] = $now + 3600;
    $stage['documents'] = is_array($stage['documents'] ?? null) ? $stage['documents'] : [];
    $stage['documents'][$documentType] = [
        'document_type' => $documentType,
        'file_hash' => $fileHash,
        'identity_hash' => $identityHash,
        'ocr_status' => (string) ($validation['status'] ?? 'review-required'),
        'validation_source' => (string) ($validation['source'] ?? 'azure_ocr'),
        'message' => substr((string) ($validation['message'] ?? 'OCR validation requires review.'), 0, 400),
        'authenticity_status' => 'unavailable',
        'validated_at' => $now,
    ];
    $_SESSION['marriage_validation_evidence'][$stageId] = $stage;
}

function validateMarriageSubmissionEvidence(
    string $stageId,
    int $userId,
    array $requiredTypes,
    array $files,
    array $serviceDetails,
    int $reservationId = 0
): array {
    $brideName = [
        'firstName' => (string) ($serviceDetails['bride_first_name'] ?? ''),
        'middleName' => (string) ($serviceDetails['bride_middle_name'] ?? ''),
        'lastName' => (string) ($serviceDetails['bride_last_name'] ?? ''),
        'suffix' => (string) ($serviceDetails['bride_suffix'] ?? ''),
        'dateOfBirth' => (string) ($serviceDetails['bride_birthdate'] ?? ''),
    ];
    $groomName = [
        'firstName' => (string) ($serviceDetails['groom_first_name'] ?? ''),
        'middleName' => (string) ($serviceDetails['groom_middle_name'] ?? ''),
        'lastName' => (string) ($serviceDetails['groom_last_name'] ?? ''),
        'suffix' => (string) ($serviceDetails['groom_suffix'] ?? ''),
        'dateOfBirth' => (string) ($serviceDetails['groom_birthdate'] ?? ''),
    ];
    $stages = $_SESSION['marriage_validation_evidence'] ?? [];
    $stage = is_array($stages) ? ($stages[$stageId] ?? null) : null;
    $stageIsUsable = is_array($stage)
        && (int) ($stage['user_id'] ?? 0) === $userId
        && (int) ($stage['reservation_id'] ?? 0) === $reservationId
        && (int) ($stage['expires_at'] ?? 0) > time();
    $results = [];
    $hashOwners = [];

    foreach ($requiredTypes as $documentType) {
        $file = $files[$documentType] ?? null;
        $evidence = $stageIsUsable && is_array($file)
            ? ($stage['documents'][$documentType] ?? null)
            : null;
        $filePath = is_array($file) ? (string) ($file['tmp_name'] ?? '') : '';
        $fileHash = $filePath !== '' && is_file($filePath) ? hash_file('sha256', $filePath) : false;
        $identityHash = marriageValidationIdentityHash($documentType, $brideName, $groomName);
        $reason = null;
        if (!is_string($fileHash)) {
            $reason = 'The uploaded file could not be hashed.';
        } elseif (!is_array($evidence)) {
            $reason = 'Server-side OCR evidence is missing or expired.';
        } elseif (
            !hash_equals((string) ($evidence['file_hash'] ?? ''), $fileHash)
            || (string) ($evidence['document_type'] ?? '') !== $documentType
            || !hash_equals((string) ($evidence['identity_hash'] ?? ''), $identityHash)
        ) {
            $reason = 'The document or corresponding identity changed after validation.';
        } elseif (($evidence['ocr_status'] ?? '') !== 'verified') {
            $reason = (string) ($evidence['message'] ?? 'OCR validation requires parish review.');
        } elseif (isset($hashOwners[$fileHash])) {
            $reason = "The file duplicates {$hashOwners[$fileHash]}.";
        }

        if (is_string($fileHash) && !isset($hashOwners[$fileHash])) {
            $hashOwners[$fileHash] = $documentType;
        }

        $results[$documentType] = [
            'status' => $reason === null
                ? 'verified'
                : ((string) ($evidence['ocr_status'] ?? '') === 'ineligible' ? 'ineligible' : 'review-required'),
            'reason' => $reason,
            'ocr_status' => is_array($evidence) ? (string) ($evidence['ocr_status'] ?? '') : '',
            'validation_source' => is_array($evidence)
                ? (string) ($evidence['validation_source'] ?? 'unknown')
                : 'unknown',
            'authenticity_status' => is_array($evidence)
                ? (string) ($evidence['authenticity_status'] ?? 'unavailable')
                : 'unavailable',
            'message' => is_array($evidence)
                ? (string) ($evidence['message'] ?? '')
                : '',
        ];
    }

    return $results;
}

function marriageOfficialAuthenticityVerified(array $documents, array $serviceDetails, array $policy): bool
{
    if (!function_exists('parishVerifyMarriageDocumentAuthenticity')) {
        return false;
    }

    $result = parishVerifyMarriageDocumentAuthenticity($documents, $serviceDetails, $policy);
    if (
        !is_array($result)
        || ($result['verified'] ?? false) !== true
        || !is_array($result['documents'] ?? null)
    ) {
        return false;
    }

    $brideName = [
        'firstName' => (string) ($serviceDetails['bride_first_name'] ?? ''),
        'middleName' => (string) ($serviceDetails['bride_middle_name'] ?? ''),
        'lastName' => (string) ($serviceDetails['bride_last_name'] ?? ''),
        'suffix' => (string) ($serviceDetails['bride_suffix'] ?? ''),
        'dateOfBirth' => (string) ($serviceDetails['bride_birthdate'] ?? ''),
    ];
    $groomName = [
        'firstName' => (string) ($serviceDetails['groom_first_name'] ?? ''),
        'middleName' => (string) ($serviceDetails['groom_middle_name'] ?? ''),
        'lastName' => (string) ($serviceDetails['groom_last_name'] ?? ''),
        'suffix' => (string) ($serviceDetails['groom_suffix'] ?? ''),
        'dateOfBirth' => (string) ($serviceDetails['groom_birthdate'] ?? ''),
    ];

    foreach ($documents as $documentType => $file) {
        if (!is_array($file) || !is_array($result['documents'][$documentType] ?? null)) {
            return false;
        }
        $filePath = (string) ($file['tmp_name'] ?? '');
        $fileHash = $filePath !== '' && is_file($filePath) ? hash_file('sha256', $filePath) : false;
        $identityHash = marriageValidationIdentityHash((string) $documentType, $brideName, $groomName);
        $check = $result['documents'][$documentType];
        if (
            !is_string($fileHash)
            || ($check['authenticity_verified'] ?? false) !== true
            || ($check['issuer_verified'] ?? false) !== true
            || ($check['validity_verified'] ?? false) !== true
            || (string) ($check['document_type'] ?? '') !== (string) $documentType
            || !hash_equals($fileHash, (string) ($check['file_hash'] ?? ''))
            || !hash_equals($identityHash, (string) ($check['identity_hash'] ?? ''))
        ) {
            return false;
        }
    }

    return $documents !== [];
}

function evaluateMarriageAutoApproval(
    bool $enabled,
    array $requiredTypes,
    array $validationResults,
    bool $authenticityVerified,
    array $policy,
    bool $testMode = false,
    ?array $bookingApprovalPolicy = null
): array {
    if (!$enabled) {
        return ['status' => 'Under Review', 'reason' => 'Automatic Marriage approval is disabled.'];
    }
    if ($requiredTypes === []) {
        return ['status' => 'Under Review', 'reason' => 'No required Marriage documents are configured.'];
    }
    foreach (['bride_cenomar', 'groom_cenomar'] as $cenomarType) {
        if (!in_array($cenomarType, $requiredTypes, true)) {
            return ['status' => 'Under Review', 'reason' => 'Both Bride and Groom CENOMAR requirements must be configured.'];
        }
        $cenomarResult = $validationResults[$cenomarType] ?? [];
        $cenomarMessage = normalizeMarriageValidationText((string) ($cenomarResult['message'] ?? ''));
        if (
            ($cenomarResult['status'] ?? '') !== 'verified'
            || !str_contains($cenomarMessage, 'clear no marriage record result')
        ) {
            return [
                'status' => 'Under Review',
                'reason' => $cenomarResult['reason']
                    ?? "The {$cenomarType} does not contain a reliable clear no-marriage-record result.",
            ];
        }
    }

    $syntheticFixtureSet = $testMode && $requiredTypes !== [];
    foreach ($requiredTypes as $documentType) {
        if (
            ($validationResults[$documentType]['status'] ?? '') !== 'verified'
            || ($validationResults[$documentType]['validation_source'] ?? '') !== 'synthetic-fixture'
        ) {
            $syntheticFixtureSet = false;
            break;
        }
    }
    if ($syntheticFixtureSet) {
        return [
            'status' => 'Approved',
            'reason' => 'LOCAL TEST MODE: synthetic fixture validations passed; this does not authenticate real documents.',
            'test_mode' => true,
        ];
    }

    foreach ($requiredTypes as $documentType) {
        $result = $validationResults[$documentType] ?? [];
        if (($result['status'] ?? '') !== 'verified') {
            return [
                'status' => 'Under Review',
                'reason' => $result['reason']
                    ?? "The {$documentType} validation requires parish review.",
            ];
        }
        if (($result['validation_source'] ?? '') === 'synthetic-fixture') {
            return [
                'status' => 'Under Review',
                'reason' => 'Synthetic validation evidence is accepted only by the isolated localhost test path.',
            ];
        }
    }

    $bookingApprovalPolicy = $bookingApprovalPolicy ?? marriageBookingApprovalPolicy($policy);
    if (($bookingApprovalPolicy['mode'] ?? '') === 'ocr_only') {
        if (empty($bookingApprovalPolicy['ocr_only_authorized'])) {
            return ['status' => 'Under Review', 'reason' => 'The OCR-only booking policy has not been authorized by the parish.'];
        }

        return [
            'status' => 'Approved',
            'reason' => 'All configured OCR, identity, CENOMAR, and schedule checks passed under the authorized OCR-only booking policy. Official authenticity was not verified.',
            'authenticity_status' => $authenticityVerified ? 'verified' : 'not_verified',
        ];
    }

    if (empty($policy['authorized'])) {
        return ['status' => 'Under Review', 'reason' => 'Parish validation policy is not authorized.'];
    }
    foreach ($requiredTypes as $documentType) {
        if (
            empty($policy['allowed_issuers'][$documentType])
            || !array_key_exists($documentType, $policy['validity_period_days'])
        ) {
            return ['status' => 'Under Review', 'reason' => 'Parish issuer or document-validity rules are not configured.'];
        }
    }
    if (!$authenticityVerified) {
        return ['status' => 'Under Review', 'reason' => 'Official document authenticity could not be verified.'];
    }

    return ['status' => 'Approved', 'reason' => 'All configured Marriage validation checks passed.'];
}
