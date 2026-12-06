<?php

function privateMassIdNormalizeNameTokens(string $value): array
{
    if (class_exists('Normalizer')) {
        $normalized = Normalizer::normalize($value, Normalizer::FORM_C);
        if (is_string($normalized)) {
            $value = $normalized;
        }
    }
    $value = function_exists('mb_strtolower')
        ? mb_strtolower($value, 'UTF-8')
        : strtolower($value);
    $value = preg_replace('/[^\pL\pN,]+/u', ' ', $value) ?? '';
    return array_values(array_filter(array_map('trim', explode(' ', str_replace(',', ' , ', $value)))));
}

function privateMassIdCleanNameTokens(string $value): array
{
    return array_values(array_filter(
        privateMassIdNormalizeNameTokens($value),
        static fn(string $token): bool => $token !== ','
    ));
}

function privateMassIdNameCandidates(string $value): array
{
    $tokens = privateMassIdNormalizeNameTokens($value);
    while ($tokens !== [] && in_array($tokens[0], ['mr', 'mrs', 'ms', 'miss', 'dr'], true)) {
        array_shift($tokens);
    }

    $suffixes = ['jr', 'sr', 'ii', 'iii', 'iv', 'v'];
    $suffix = '';
    if ($tokens !== [] && in_array(str_replace('.', '', (string) end($tokens)), $suffixes, true)) {
        $suffix = str_replace('.', '', (string) array_pop($tokens));
    }
    $commaIndex = array_search(',', $tokens, true);
    if ($commaIndex !== false) {
        $surname = array_values(array_filter(array_slice($tokens, 0, $commaIndex), static fn(string $token): bool => $token !== ','));
        $given = array_values(array_filter(array_slice($tokens, $commaIndex + 1), static fn(string $token): bool => $token !== ','));
        if ($surname === [] || $given === []) {
            return [];
        }
        return [['tokens' => array_merge($given, $surname), 'suffix' => $suffix]];
    }

    $tokens = array_values(array_filter($tokens, static fn(string $token): bool => $token !== ','));
    if (count($tokens) < 2) {
        return [];
    }

    $candidates = [['tokens' => $tokens, 'suffix' => $suffix]];
    for ($prefixLength = 1; $prefixLength < count($tokens); $prefixLength++) {
        $candidate = [
            'tokens' => array_merge(array_slice($tokens, $prefixLength), array_slice($tokens, 0, $prefixLength)),
            'suffix' => $suffix,
        ];
        $exists = false;
        foreach ($candidates as $known) {
            if ($known['tokens'] === $candidate['tokens']) {
                $exists = true;
                break;
            }
        }
        if (!$exists) {
            $candidates[] = $candidate;
        }
    }
    return $candidates;
}

function privateMassIdNameSequencesMatch(array $expected, array $extracted): bool
{
    if (count($expected['tokens']) !== count($extracted['tokens'])) {
        return false;
    }

    $suffixLength = 1;
    $compoundSurnameStarts = [
        ['de', 'la'],
        ['dela'],
        ['del'],
        ['de'],
        ['san'],
        ['santa'],
        ['dos'],
        ['das'],
        ['van'],
        ['von'],
        ['da'],
        ['di'],
    ];
    $tokens = $expected['tokens'];
    for ($length = 2; $length >= 1; $length--) {
        if (count($tokens) <= $length) {
            continue;
        }
        $prefix = array_slice($tokens, -$length - 1, $length);
        foreach ($compoundSurnameStarts as $particle) {
            if ($prefix === $particle) {
                $suffixLength = $length + 1;
                break 2;
            }
        }
    }

    $middleEnd = count($expected['tokens']) - $suffixLength;
    foreach ($expected['tokens'] as $index => $expectedToken) {
        $extractedToken = $extracted['tokens'][$index];
        if ($expectedToken === $extractedToken) {
            continue;
        }
        $isMiddleInitial = $index > 0
            && $index < $middleEnd
            && (
                (strlen($extractedToken) === 1 && str_starts_with($expectedToken, $extractedToken))
                || (strlen($expectedToken) === 1 && str_starts_with($extractedToken, $expectedToken))
            );
        if (!$isMiddleInitial) {
            return false;
        }
    }

    return $expected['suffix'] === ''
        || $extracted['suffix'] === ''
        || $expected['suffix'] === $extracted['suffix'];
}

function privateMassIdField(array $fields, array $aliases): ?array
{
    $matchedField = null;
    foreach ($fields as $name => $field) {
        if (!is_string($name) || !is_array($field)) {
            continue;
        }
        $normalizedName = strtolower(preg_replace('/[^a-z0-9]/i', '', $name) ?? '');
        if (!in_array($normalizedName, $aliases, true)) {
            continue;
        }
        $value = $field['valueString'] ?? $field['content'] ?? null;
        $confidence = $field['confidence'] ?? null;
        if (!is_string($value) || trim($value) === '' || !is_numeric($confidence) || (float) $confidence < 0.75) {
            $candidate = [
                'uncertain' => true,
                'confidence' => is_numeric($confidence) ? (float) $confidence : null,
            ];
        } else {
            $candidate = ['value' => trim($value), 'confidence' => (float) $confidence];
        }
        if (
            is_array($matchedField)
            && empty($matchedField['uncertain'])
            && empty($candidate['uncertain'])
            && privateMassIdFieldValuesDisagree($matchedField, $candidate, in_array('fullname', $aliases, true))
        ) {
            return ['uncertain' => true, 'reason' => 'conflicting_name_fields'];
        }
        if (!is_array($matchedField) || !empty($matchedField['uncertain'])) {
            $matchedField = $candidate;
        }
    }
    return $matchedField;
}

function privateMassIdFieldValuesDisagree(?array $first, ?array $second, bool $isFullName = false): bool
{
    if (
        !is_array($first)
        || !is_array($second)
        || !empty($first['uncertain'])
        || !empty($second['uncertain'])
    ) {
        return false;
    }
    if ($isFullName) {
        return !privateMassIdMatchedCandidate(
            privateMassIdNameCandidates((string) $first['value']),
            privateMassIdNameCandidates((string) $second['value'])
        );
    }

    $firstTokens = privateMassIdCleanNameTokens((string) $first['value']);
    $secondTokens = privateMassIdCleanNameTokens((string) $second['value']);
    if (count($firstTokens) !== count($secondTokens)) {
        return true;
    }
    foreach ($firstTokens as $index => $token) {
        $other = $secondTokens[$index];
        if (
            $token !== $other
            && !(strlen($token) === 1 && str_starts_with($other, $token))
            && !(strlen($other) === 1 && str_starts_with($token, $other))
        ) {
            return true;
        }
    }
    return false;
}

function privateMassIdPreferredField(?array $structured, ?array $labeled): ?array
{
    if (is_array($structured) && empty($structured['uncertain'])) {
        return $structured;
    }
    if (is_array($labeled) && empty($labeled['uncertain'])) {
        return $labeled;
    }
    return $structured ?? $labeled;
}

function privateMassIdLineHasNameLabel(string $content): bool
{
    return preg_match(
        '/(?:^|[\s\/,:;-])(?:given\s+names?|first\s+names?|middle\s+names?|middle\s+initial|last\s+names?|family\s+names?|surname|suffix|full\s+name|cardholder\s+name|name\s+of\s+(?:holder|cardholder)|apelyido|pangalan)(?:\s*[:：=–-]\s*|\s+|$)/iu',
        $content
    ) === 1;
}

function privateMassIdLineConfidence(array $page, array $line): ?float
{
    if (is_numeric($line['confidence'] ?? null)) {
        return (float) $line['confidence'];
    }

    $lineSpans = $line['spans'] ?? [];
    $words = $page['words'] ?? [];
    if (!is_array($lineSpans) || $lineSpans === [] || !is_array($words) || $words === []) {
        return null;
    }
    $confidence = null;
    foreach ($words as $word) {
        if (
            !is_array($word)
            || !is_numeric($word['confidence'] ?? null)
            || !is_array($word['spans'] ?? null)
            || $word['spans'] === []
        ) {
            return null;
        }
        foreach (($word['spans'] ?? []) as $wordSpan) {
            if (!is_array($wordSpan) || !is_numeric($wordSpan['offset'] ?? null) || !is_numeric($wordSpan['length'] ?? null)) {
                return null;
            }
            $wordStart = (int) $wordSpan['offset'];
            $wordEnd = $wordStart + (int) $wordSpan['length'];
            foreach ($lineSpans as $lineSpan) {
                if (!is_array($lineSpan) || !is_numeric($lineSpan['offset'] ?? null) || !is_numeric($lineSpan['length'] ?? null)) {
                    continue;
                }
                $lineStart = (int) $lineSpan['offset'];
                $lineEnd = $lineStart + (int) $lineSpan['length'];
                if ($wordStart < $lineEnd && $lineStart < $wordEnd) {
                    $wordConfidence = (float) $word['confidence'];
                    $confidence = $confidence === null ? $wordConfidence : min($confidence, $wordConfidence);
                    break;
                }
            }
        }
    }
    return $confidence;
}

function privateMassIdOcrLines(array $analysis): array
{
    $lines = [];
    foreach (($analysis['pages'] ?? []) as $page) {
        if (!is_array($page)) {
            continue;
        }
        foreach (($page['lines'] ?? []) as $line) {
            if (!is_array($line) || !is_string($line['content'] ?? null)) {
                continue;
            }
            $line['confidence'] = privateMassIdLineConfidence($page, $line);
            $lines[] = $line;
        }
    }
    return $lines;
}

function privateMassIdLabeledField(array $analysis, array $aliases, bool $isFullName = false): ?array
{
    $lines = privateMassIdOcrLines($analysis);
    $aliasPattern = implode('|', $aliases);
    $labelPattern = '/(?:^|[\s\/,:;-])(?:' . $aliasPattern . ')(?:\s*[:：=–-]\s*|\s+|$)(.*)$/iu';
    $matchedField = null;
    foreach ($lines as $index => $line) {
        $content = trim($line['content']);
        if (preg_match($labelPattern, $content, $matches) !== 1) {
            continue;
        }
        $confidence = is_numeric($line['confidence'] ?? null) ? (float) $line['confidence'] : null;
        $value = trim((string) ($matches[1] ?? ''), " \t\n\r\0\x0B:：=–-");
        if ($value === '') {
            $nextLine = $lines[$index + 1] ?? null;
            if (
                !is_array($nextLine)
                || !is_string($nextLine['content'] ?? null)
                || !is_numeric($nextLine['confidence'] ?? null)
                || (float) $nextLine['confidence'] < 0.75
                || privateMassIdLineHasNameLabel((string) $nextLine['content'])
            ) {
                return ['uncertain' => true, 'confidence' => $confidence];
            }
            $value = trim((string) $nextLine['content']);
            $confidence = $confidence === null ? (float) $nextLine['confidence'] : min($confidence, (float) $nextLine['confidence']);
        }
        if ($value === '' || $confidence === null || $confidence < 0.75) {
            return ['uncertain' => true, 'confidence' => $confidence];
        }
        $candidate = ['value' => $value, 'confidence' => $confidence];
        if (
            is_array($matchedField)
            && privateMassIdFieldValuesDisagree($matchedField, $candidate, $isFullName)
        ) {
            return [
                'uncertain' => true,
                'reason' => 'conflicting_name_fields',
                'confidence' => min($matchedField['confidence'], $confidence),
            ];
        }
        $matchedField = $candidate;
    }

    return $matchedField;
}

function privateMassIdNameFieldsConflict(?array $first, ?array $middle, ?array $last, ?array $fullName): bool
{
    if (!is_array($first) || !is_array($last) || !is_array($fullName)) {
        return false;
    }

    $firstTokens = privateMassIdCleanNameTokens((string) $first['value']);
    $middleTokens = is_array($middle) && empty($middle['uncertain'])
        ? privateMassIdCleanNameTokens((string) $middle['value'])
        : [];
    $lastTokens = privateMassIdCleanNameTokens((string) $last['value']);
    foreach (privateMassIdNameCandidates((string) $fullName['value']) as $candidate) {
        $tokens = $candidate['tokens'];
        $hasAnchoredParts = count($tokens) >= count($firstTokens) + count($lastTokens)
            && array_slice($tokens, 0, count($firstTokens)) === $firstTokens
            && array_slice($tokens, -count($lastTokens)) === $lastTokens;
        if (!$hasAnchoredParts) {
            continue;
        }
        if ($middleTokens === []) {
            return false;
        }
        $assembled = array_merge($firstTokens, $middleTokens, $lastTokens);
        if (privateMassIdNameSequencesMatch(
            $candidate,
            ['tokens' => $assembled, 'suffix' => $candidate['suffix']]
        )) {
            return false;
        }
    }
    return true;
}

function privateMassIdMatchedCandidate(array $registeredCandidates, array $extractedCandidates): bool
{
    foreach ($registeredCandidates as $expected) {
        foreach ($extractedCandidates as $extracted) {
            if (privateMassIdNameSequencesMatch($expected, $extracted)) {
                return true;
            }
        }
    }
    return false;
}

function privateMassIdValidationResult(string $status, string $model, array $available, array $confidence, string $reason): array
{
    return [
        'status' => $status,
        'diagnostics' => [
            'model' => $model,
            'fields_available' => $available,
            'confidence' => $confidence,
            'reason' => $reason,
        ],
    ];
}

function privateMassIdShouldUseLayoutFallback(array $validation): bool
{
    return ($validation['status'] ?? '') === 'REUPLOAD REQUIRED'
        && in_array(
            (string) ($validation['diagnostics']['reason'] ?? ''),
            [
                'name_fields_missing',
                'low_confidence_or_incomplete_name',
                'extracted_name_incomplete',
            ],
            true
        );
}

function privateMassIdValidateAnalysis(array $analysis, string $registeredName, string $model = 'unknown'): array
{
    $expectedNames = privateMassIdNameCandidates($registeredName);
    $available = [
        'first_name' => false,
        'middle_name' => false,
        'last_name' => false,
        'suffix' => false,
        'full_name' => false,
    ];
    $confidence = [];
    if ($expectedNames === []) {
        return privateMassIdValidationResult('REUPLOAD REQUIRED', $model, $available, $confidence, 'registered_name_unparseable');
    }

    $fields = $analysis['documents'][0]['fields'] ?? [];
    $fields = is_array($fields) ? $fields : [];

    $structuredFirst = privateMassIdField($fields, ['firstname', 'givenname', 'givennames']);
    $labeledFirst = privateMassIdLabeledField($analysis, ['given\s+names?', 'first\s+names?', 'pangalan']);
    $structuredMiddle = privateMassIdField($fields, ['middlename', 'middleinitial', 'middlenames']);
    $labeledMiddle = privateMassIdLabeledField($analysis, ['middle\s+names?', 'middle\s+initial', 'gitnang\s+pangalan']);
    $structuredLast = privateMassIdField($fields, ['lastname', 'surname', 'familyname']);
    $labeledLast = privateMassIdLabeledField($analysis, ['last\s+names?', 'family\s+names?', 'surname', 'apelyido']);
    $structuredSuffix = privateMassIdField($fields, ['suffix', 'namesuffix']);
    $labeledSuffix = privateMassIdLabeledField($analysis, ['suffix']);
    $structuredFullName = privateMassIdField($fields, ['fullname', 'cardholdername', 'personname']);
    $labeledFullName = privateMassIdLabeledField(
        $analysis,
        ['full\s+name', 'cardholder\s+name', 'name\s+of\s+(?:holder|cardholder)'],
        true
    );
    $first = privateMassIdPreferredField($structuredFirst, $labeledFirst);
    $middle = privateMassIdPreferredField($structuredMiddle, $labeledMiddle);
    $last = privateMassIdPreferredField($structuredLast, $labeledLast);
    $suffix = privateMassIdPreferredField($structuredSuffix, $labeledSuffix);
    $fullName = privateMassIdPreferredField($structuredFullName, $labeledFullName);

    $conflictingFieldSources = privateMassIdFieldValuesDisagree($structuredFirst, $labeledFirst)
        || privateMassIdFieldValuesDisagree($structuredMiddle, $labeledMiddle)
        || privateMassIdFieldValuesDisagree($structuredLast, $labeledLast)
        || privateMassIdFieldValuesDisagree($structuredSuffix, $labeledSuffix)
        || privateMassIdFieldValuesDisagree($structuredFullName, $labeledFullName, true)
        || in_array('conflicting_name_fields', array_map(
            static fn($field): string => is_array($field) ? (string) ($field['reason'] ?? '') : '',
            [$structuredFirst, $labeledFirst, $structuredMiddle, $labeledMiddle, $structuredLast, $labeledLast, $structuredSuffix, $labeledSuffix, $structuredFullName, $labeledFullName]
        ), true);

    $sourceFields = [
        'first_name' => $first,
        'middle_name' => $middle,
        'last_name' => $last,
        'suffix' => $suffix,
        'full_name' => $fullName,
    ];
    foreach ($sourceFields as $key => $field) {
        $available[$key] = is_array($field);
        if (is_array($field) && is_numeric($field['confidence'] ?? null)) {
            $confidence[$key] = round((float) $field['confidence'], 3);
        }
    }

    if ($conflictingFieldSources) {
        return privateMassIdValidationResult('REUPLOAD REQUIRED', $model, $available, $confidence, 'conflicting_name_fields');
    }

    $hasReliableFullName = is_array($fullName) && empty($fullName['uncertain']);
    $hasReliableParts = is_array($first)
        && empty($first['uncertain'])
        && is_array($last)
        && empty($last['uncertain']);
    if (!$hasReliableFullName && !$hasReliableParts) {
        $reason = in_array(true, array_map(
            static fn($field): bool => is_array($field) && !empty($field['uncertain']),
            $sourceFields
        ), true) ? 'low_confidence_or_incomplete_name' : 'name_fields_missing';
        return privateMassIdValidationResult('REUPLOAD REQUIRED', $model, $available, $confidence, $reason);
    }

    if ($hasReliableFullName && $hasReliableParts && privateMassIdNameFieldsConflict($first, $middle, $last, $fullName)) {
        return privateMassIdValidationResult('REUPLOAD REQUIRED', $model, $available, $confidence, 'conflicting_name_fields');
    }

    if ($hasReliableFullName) {
        $extractedNames = privateMassIdNameCandidates((string) $fullName['value']);
    } else {
        $structuredName = trim(
            (string) $first['value'] . ' '
            . (is_array($middle) && empty($middle['uncertain']) ? (string) $middle['value'] . ' ' : '')
            . (string) $last['value'] . ' '
            . (is_array($suffix) && empty($suffix['uncertain']) ? (string) $suffix['value'] : '')
        );
        $extractedNames = privateMassIdNameCandidates($structuredName);
    }

    if ($extractedNames === []) {
        return privateMassIdValidationResult('REUPLOAD REQUIRED', $model, $available, $confidence, 'extracted_name_incomplete');
    }
    if (privateMassIdMatchedCandidate($expectedNames, $extractedNames)) {
        return privateMassIdValidationResult('PASS', $model, $available, $confidence, 'name_match');
    }

    $expectedTokenCount = count($expectedNames[0]['tokens']);
    $extractedTokenCount = count($extractedNames[0]['tokens']);
    if ($extractedTokenCount < $expectedTokenCount) {
        return privateMassIdValidationResult('REUPLOAD REQUIRED', $model, $available, $confidence, 'extracted_name_incomplete');
    }
    return privateMassIdValidationResult('FAILED', $model, $available, $confidence, 'name_mismatch');
}

function privateMassIdIdentityHash(string $registeredName): string
{
    $tokens = privateMassIdNormalizeNameTokens($registeredName);
    return hash('sha256', implode(' ', $tokens));
}

function storePrivateMassIdEvidence(
    string $stageId,
    int $userId,
    string $fileHash,
    string $identityHash,
    string $status,
    int $lifetimeSeconds = 3600
): void {
    $_SESSION['private_mass_id_evidence'] = is_array($_SESSION['private_mass_id_evidence'] ?? null)
        ? $_SESSION['private_mass_id_evidence']
        : [];
    foreach ($_SESSION['private_mass_id_evidence'] as $knownStage => $evidence) {
        if (!is_array($evidence) || (int) ($evidence['expires_at'] ?? 0) < time()) {
            unset($_SESSION['private_mass_id_evidence'][$knownStage]);
        }
    }
    $_SESSION['private_mass_id_evidence'][$stageId] = [
        'stage_id' => $stageId,
        'user_id' => $userId,
        'file_hash' => $fileHash,
        'identity_hash' => $identityHash,
        'status' => $status,
        'expires_at' => time() + max(60, min(3600, $lifetimeSeconds)),
    ];
}

function privateMassIdEvidenceIsValid(
    array $evidence,
    int $userId,
    string $stageId,
    string $fileHash,
    string $identityHash
): bool {
    return (int) ($evidence['user_id'] ?? 0) === $userId
        && hash_equals((string) ($evidence['stage_id'] ?? ''), $stageId)
        && hash_equals((string) ($evidence['file_hash'] ?? ''), $fileHash)
        && hash_equals((string) ($evidence['identity_hash'] ?? ''), $identityHash)
        && ($evidence['status'] ?? '') === 'PASS'
        && (int) ($evidence['expires_at'] ?? 0) >= time();
}

function isAllowedPrivateMassReservationTransition(string $previous, string $next, bool $isAdmin): bool
{
    if ($next === 'Approved') {
        return false;
    }
    if ($next === 'Paid') {
        return $isAdmin && $previous === 'Approved';
    }
    if ($next === 'Completed') {
        return $isAdmin && $previous === 'Paid';
    }
    return true;
}
