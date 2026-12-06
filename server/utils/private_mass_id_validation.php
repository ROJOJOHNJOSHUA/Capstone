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

function privateMassIdNameTokensWithoutSeparators(string $value): array
{
    return array_values(array_filter(
        privateMassIdNormalizeNameTokens($value),
        static fn(string $token): bool => $token !== ','
    ));
}

function privateMassIdParseName(string $value): ?array
{
    $tokens = privateMassIdNormalizeNameTokens($value);
    while ($tokens !== [] && in_array($tokens[0], ['mr', 'mrs', 'ms', 'miss', 'dr'], true)) {
        array_shift($tokens);
    }

    $suffixes = ['jr', 'sr', 'ii', 'iii', 'iv', 'v'];
    $suffix = '';
    if ($tokens !== [] && in_array(end($tokens), $suffixes, true)) {
        $suffix = (string) array_pop($tokens);
    }
    if (count($tokens) < 2) {
        return null;
    }

    $commaIndex = array_search(',', $tokens, true);
    if ($commaIndex !== false) {
        $surname = array_slice($tokens, 0, $commaIndex);
        $given = array_slice($tokens, $commaIndex + 1);
        if ($surname === [] || $given === []) {
            return null;
        }
        return [
            'first' => array_shift($given),
            'middle' => $given,
            'last' => implode(' ', $surname),
            'suffix' => $suffix,
        ];
    }

    $first = array_shift($tokens);
    $last = array_pop($tokens);
    return [
        'first' => $first,
        'middle' => $tokens,
        'last' => $last,
        'suffix' => $suffix,
    ];
}

function privateMassIdParseNameCandidates(string $value): array
{
    $standard = privateMassIdParseName($value);
    if ($standard === null) {
        return [];
    }

    $candidates = [$standard];
    $tokens = privateMassIdNormalizeNameTokens($value);
    if (in_array(',', $tokens, true)) {
        return $candidates;
    }
    while ($tokens !== [] && in_array($tokens[0], ['mr', 'mrs', 'ms', 'miss', 'dr'], true)) {
        array_shift($tokens);
    }
    $suffixes = ['jr', 'sr', 'ii', 'iii', 'iv', 'v'];
    $suffix = '';
    if ($tokens !== [] && in_array(end($tokens), $suffixes, true)) {
        $suffix = (string) array_pop($tokens);
    }
    if (count($tokens) >= 2) {
        $reversed = [
            'first' => $tokens[1],
            'middle' => array_slice($tokens, 2),
            'last' => $tokens[0],
            'suffix' => $suffix,
        ];
        if ($reversed !== $standard) {
            $candidates[] = $reversed;
        }
    }
    return $candidates;
}

function privateMassIdPrimaryNamesMatch(array $expected, array $extracted): bool
{
    return $expected['first'] === $extracted['first']
        && $expected['last'] === $extracted['last'];
}

function privateMassIdField(array $fields, array $aliases): ?array
{
    foreach ($fields as $name => $field) {
        if (!is_string($name) || !is_array($field)) {
            continue;
        }
        $normalizedName = strtolower(preg_replace('/[^a-z0-9]/i', '', $name) ?? '');
        if (!in_array($normalizedName, $aliases, true)) {
            continue;
        }
        $value = $field['valueString'] ?? $field['content'] ?? null;
        if (!is_string($value) || trim($value) === '') {
            return ['uncertain' => true];
        }
        $confidence = $field['confidence'] ?? null;
        if (!is_numeric($confidence) || (float) $confidence < 0.75) {
            return ['uncertain' => true];
        }
        return ['value' => trim($value)];
    }
    return null;
}

function privateMassIdLineHasNameLabel(string $content): bool
{
    return preg_match(
        '/(?:^|[\s\/,:;-])(?:given\s+names?|first\s+names?|middle\s+names?|middle\s+initial|last\s+names?|family\s+names?|surname|suffix|apelyido|pangalan)(?:\s*[:：=–-]\s*|\s+|$)/iu',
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

function privateMassIdLabeledField(array $analysis, array $aliases): ?array
{
    $lines = privateMassIdOcrLines($analysis);
    $aliasPattern = implode('|', $aliases);
    $labelPattern = '/(?:^|[\s\/,:;-])(?:' . $aliasPattern . ')(?:\s*[:：=–-]\s*|\s+|$)(.*)$/iu';
    foreach ($lines as $index => $line) {
        $content = trim($line['content']);
        if (preg_match($labelPattern, $content, $matches) !== 1) {
            continue;
        }
        if (!is_numeric($line['confidence'] ?? null) || (float) $line['confidence'] < 0.75) {
            return ['uncertain' => true];
        }

        $value = trim((string) ($matches[1] ?? ''), " \t\n\r\0\x0B:：=–-");
        $confidence = (float) $line['confidence'];
        if ($value === '') {
            $nextLine = $lines[$index + 1] ?? null;
            if (
                !is_array($nextLine)
                || !is_string($nextLine['content'] ?? null)
                || !is_numeric($nextLine['confidence'] ?? null)
                || (float) $nextLine['confidence'] < 0.75
                || privateMassIdLineHasNameLabel((string) $nextLine['content'])
            ) {
                return ['uncertain' => true];
            }
            $value = trim((string) $nextLine['content']);
            $confidence = min($confidence, (float) $nextLine['confidence']);
        }
        if ($value === '' || $confidence < 0.75) {
            return ['uncertain' => true];
        }
        return ['value' => $value];
    }

    return null;
}

function privateMassIdAnalysisLineMatches(array $analysis, array $expected): bool
{
    foreach (privateMassIdOcrLines($analysis) as $line) {
        if (
            !is_array($line)
            || !is_string($line['content'] ?? null)
            || !is_numeric($line['confidence'] ?? null)
            || (float) $line['confidence'] < 0.75
        ) {
            continue;
        }
        $lineTokens = privateMassIdNameTokensWithoutSeparators((string) $line['content']);
        $lastTokens = explode(' ', $expected['last']);
        foreach ($lineTokens as $index => $token) {
            if (
                $token === $expected['first']
                && privateMassIdTokenSequenceOccursAtOrAfter($lineTokens, $lastTokens, $index + 1)
            ) {
                return true;
            }
            if (
                privateMassIdTokenSequenceMatchesAt($lineTokens, $lastTokens, $index)
                && privateMassIdTokenSequenceOccursAtOrAfter(
                    $lineTokens,
                    [$expected['first']],
                    $index + count($lastTokens)
                )
            ) {
                return true;
            }
        }
    }
    return false;
}

function privateMassIdTokenSequenceMatchesAt(array $tokens, array $expected, int $offset): bool
{
    if ($expected === [] || $offset < 0 || $offset + count($expected) > count($tokens)) {
        return false;
    }
    foreach ($expected as $index => $token) {
        if ($tokens[$offset + $index] !== $token) {
            return false;
        }
    }
    return true;
}

function privateMassIdTokenSequenceOccursAtOrAfter(array $tokens, array $expected, int $start): bool
{
    for ($offset = max(0, $start); $offset + count($expected) <= count($tokens); $offset++) {
        if (privateMassIdTokenSequenceMatchesAt($tokens, $expected, $offset)) {
            return true;
        }
    }
    return false;
}

function privateMassIdAnalysisLineMatchesAny(array $analysis, array $expectedNames): bool
{
    foreach ($expectedNames as $expected) {
        if (privateMassIdAnalysisLineMatches($analysis, $expected)) {
            return true;
        }
    }
    return false;
}

function privateMassIdValidateAnalysis(array $analysis, string $registeredName): array
{
    $expectedNames = privateMassIdParseNameCandidates($registeredName);
    if ($expectedNames === []) {
        return ['status' => 'REUPLOAD REQUIRED'];
    }

    $fields = $analysis['documents'][0]['fields'] ?? [];
    $fields = is_array($fields) ? $fields : [];

    $first = privateMassIdField($fields, ['firstname', 'givenname', 'givennames']);
    $last = privateMassIdField($fields, ['lastname', 'surname', 'familyname']);
    $fullName = privateMassIdField($fields, ['fullname', 'cardholdername', 'personname']);
    $first = $first ?? privateMassIdLabeledField($analysis, ['given\s+names?', 'first\s+names?', 'pangalan']);
    $last = $last ?? privateMassIdLabeledField(
        $analysis,
        ['last\s+names?', 'family\s+names?', 'surname', 'apelyido']
    );
    foreach ([$first, $last, $fullName] as $field) {
        if (is_array($field) && !empty($field['uncertain'])) {
            return ['status' => 'REUPLOAD REQUIRED'];
        }
    }

    if (is_array($first) && is_array($last)) {
        $firstTokens = privateMassIdNameTokensWithoutSeparators((string) $first['value']);
        $lastTokens = privateMassIdNameTokensWithoutSeparators((string) $last['value']);
        $knownSuffixes = ['jr', 'sr', 'ii', 'iii', 'iv', 'v'];
        if ($lastTokens !== [] && in_array(end($lastTokens), $knownSuffixes, true)) {
            array_pop($lastTokens);
        }
        $extracted = $firstTokens !== [] && $lastTokens !== []
            ? [
                'first' => $firstTokens[0],
                'middle' => [],
                'last' => implode(' ', $lastTokens),
                'suffix' => '',
            ]
            : null;
    } elseif (is_array($fullName)) {
        $extractedNames = privateMassIdParseNameCandidates((string) $fullName['value']);
        $extracted = $extractedNames[0] ?? null;
    } else {
        return [
            'status' => privateMassIdAnalysisLineMatchesAny($analysis, $expectedNames)
                ? 'PASS'
                : 'REUPLOAD REQUIRED',
        ];
    }

    if ($extracted === null) {
        return ['status' => 'REUPLOAD REQUIRED'];
    }
    if (!isset($extractedNames)) {
        $extractedNames = [$extracted];
    }
    foreach ($expectedNames as $expected) {
        foreach ($extractedNames as $candidate) {
            if (privateMassIdPrimaryNamesMatch($expected, $candidate)) {
                return ['status' => 'PASS'];
            }
        }
    }
    return ['status' => 'FAILED'];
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
