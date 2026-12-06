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

    $prefixLengths = [1];
    $compoundSurnameStarts = [
        ['de', 'la'],
        ['de', 'los'],
        ['de', 'las'],
        ['dela'],
        ['del'],
        ['de'],
        ['san'],
        ['santa'],
        ['sta'],
        ['dos'],
        ['das'],
        ['van'],
        ['von'],
        ['da'],
        ['di'],
    ];
    foreach ($compoundSurnameStarts as $particle) {
        if (
            count($tokens) > count($particle)
            && array_slice($tokens, 0, count($particle)) === $particle
        ) {
            $prefixLengths[] = count($particle) + 1;
            break;
        }
    }

    $candidates = [['tokens' => $tokens, 'suffix' => $suffix]];
    foreach (array_unique($prefixLengths) as $prefixLength) {
        if ($prefixLength >= count($tokens)) {
            continue;
        }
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

function privateMassIdCompoundSurnameLength(array $tokens): int
{
    $compoundSurnameStarts = [
        ['de', 'la'],
        ['de', 'los'],
        ['de', 'las'],
        ['dela'],
        ['del'],
        ['de'],
        ['san'],
        ['santa'],
        ['sta'],
        ['dos'],
        ['das'],
        ['van'],
        ['von'],
        ['da'],
        ['di'],
    ];
    for ($length = 2; $length >= 1; $length--) {
        if (count($tokens) <= $length) {
            continue;
        }
        $prefix = array_slice($tokens, -$length - 1, $length);
        foreach ($compoundSurnameStarts as $particle) {
            if ($prefix === $particle) {
                return $length + 1;
            }
        }
    }
    return 1;
}

function privateMassIdNameSequencesMatch(array $expected, array $extracted): bool
{
    if (count($expected['tokens']) !== count($extracted['tokens'])) {
        return false;
    }

    $tokens = $expected['tokens'];
    $suffixLength = privateMassIdCompoundSurnameLength($tokens);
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
            $candidate = [
                'value' => trim($value),
                'confidence' => (float) $confidence,
                'labels' => [trim($name)],
            ];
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
        '/(?:^|[\s\/,:;-])(?:mga\s+pangal(?:an)?|given\s+names?|first\s+names?|middle\s+names?|middle\s+initial|gitnang\s+(?:pangal(?:an)?|apelyido)|last\s+names?|family\s+names?|surname|apelyido|name\s+suffix|suffix|hulapi|full\s+name|buong\s+pangal(?:an)?|cardholder\s+name|name\s+of\s+(?:holder|cardholder)|pangalan)(?:\s*[:：=–-]\s*|\s*[\/|,]\s*|\s+|$)/iu',
        $content
    ) === 1;
}

function privateMassIdLineHasOtherFieldLabel(string $content): bool
{
    return preg_match(
        '/(?:^|[\s\/,:;-])(?:date\s+of\s+birth|birth\s+date|dob|address|sex|gender|nationality|citizenship|document\s+(?:number|no)|id\s+(?:number|no)|license\s+(?:number|no)|passport\s+(?:number|no)|place\s+of\s+birth|date\s+issued|expiry|expiration|height|blood\s+type)(?:\s*[:：=–-]\s*|\s+|$)/iu',
        $content
    ) === 1 || str_contains($content, ':') || str_contains($content, '：');
}

function privateMassIdMatchLabeledNameText(string $content, string $aliasPattern): ?array
{
    $pattern = '/^\s*(?:[\/|,;:-]\s*)?(' . $aliasPattern . ')(?:\s*[:：=–-]\s*|\s*[\/|,]\s*|\s+|$)(.*)$/iu';
    if (preg_match($pattern, trim($content), $matches) !== 1) {
        return null;
    }

    return [
        'label' => trim((string) $matches[1]),
        'value' => trim((string) ($matches[2] ?? ''), " \t\n\r\0\x0B:：=–-|,;/"),
    ];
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
    foreach (($analysis['pages'] ?? []) as $pageIndex => $page) {
        if (!is_array($page)) {
            continue;
        }
        foreach (($page['lines'] ?? []) as $lineIndex => $line) {
            if (!is_array($line) || !is_string($line['content'] ?? null)) {
                continue;
            }
            $line['confidence'] = privateMassIdLineConfidence($page, $line);
            $line['page_index'] = (int) $pageIndex;
            $line['line_index'] = (int) $lineIndex;
            $lines[] = $line;
        }
    }
    return $lines;
}

function privateMassIdLabeledField(array $analysis, array $aliases, bool $isFullName = false): ?array
{
    usort($aliases, static fn(string $left, string $right): int => strlen($right) <=> strlen($left));
    $aliasPattern = implode('|', $aliases);
    $matchedField = null;
    $detectedLabels = [];
    foreach (($analysis['keyValuePairs'] ?? []) as $pair) {
        if (!is_array($pair)) {
            continue;
        }
        $key = $pair['key'] ?? null;
        $keyContent = is_array($key)
            ? (string) ($key['content'] ?? $key['valueString'] ?? '')
            : (is_string($key) ? $key : '');
        $match = privateMassIdMatchLabeledNameText($keyContent, $aliasPattern);
        if ($match === null) {
            continue;
        }
        $labels = [$match['label']];
        $remainingKey = $match['value'];
        while ($remainingKey !== '') {
            $followingLabel = privateMassIdMatchLabeledNameText($remainingKey, $aliasPattern);
            if ($followingLabel === null) {
                break;
            }
            $labels[] = $followingLabel['label'];
            $remainingKey = $followingLabel['value'];
        }
        if ($remainingKey !== '') {
            continue;
        }
        $valueField = $pair['value'] ?? null;
        $value = is_array($valueField)
            ? (string) ($valueField['content'] ?? $valueField['valueString'] ?? '')
            : (is_string($valueField) ? $valueField : '');
        $confidence = $pair['confidence'] ?? null;
        if (is_array($key) && is_numeric($key['confidence'] ?? null)) {
            $confidence = $confidence === null ? $key['confidence'] : min((float) $confidence, (float) $key['confidence']);
        }
        if (is_array($valueField) && is_numeric($valueField['confidence'] ?? null)) {
            $confidence = $confidence === null ? $valueField['confidence'] : min((float) $confidence, (float) $valueField['confidence']);
        }
        if (!is_numeric($confidence) || (float) $confidence < 0.75 || trim($value) === '') {
            return [
                'uncertain' => true,
                'confidence' => is_numeric($confidence) ? (float) $confidence : null,
                'labels' => $labels,
            ];
        }
        $candidate = [
            'value' => trim($value),
            'confidence' => (float) $confidence,
            'labels' => $labels,
        ];
        if (
            is_array($matchedField)
            && privateMassIdFieldValuesDisagree($matchedField, $candidate, $isFullName)
        ) {
            return [
                'uncertain' => true,
                'reason' => 'conflicting_name_fields',
                'confidence' => min($matchedField['confidence'], (float) $confidence),
                'labels' => array_values(array_unique(array_merge($matchedField['labels'], $labels))),
            ];
        }
        if (is_array($matchedField)) {
            $candidate['labels'] = array_values(array_unique(array_merge($matchedField['labels'], $labels)));
            $candidate['confidence'] = min($matchedField['confidence'], (float) $confidence);
        }
        $matchedField = $candidate;
    }

    $lines = privateMassIdOcrLines($analysis);
    foreach ($lines as $index => $line) {
        $match = privateMassIdMatchLabeledNameText((string) $line['content'], $aliasPattern);
        if ($match === null) {
            continue;
        }
        $detectedLabels[] = $match['label'];
        $confidence = is_numeric($line['confidence'] ?? null) ? (float) $line['confidence'] : null;
        $value = $match['value'];
        while ($value !== '') {
            $followingLabel = privateMassIdMatchLabeledNameText($value, $aliasPattern);
            if ($followingLabel === null) {
                break;
            }
            $detectedLabels[] = $followingLabel['label'];
            $value = $followingLabel['value'];
        }
        if ($value === '') {
            $nextIndex = $index + 1;
            $previousLineIndex = (int) ($line['line_index'] ?? -1);
            $nextLine = $lines[$nextIndex] ?? null;
            while (
                is_array($nextLine)
                && (int) ($nextLine['page_index'] ?? -1) === (int) ($line['page_index'] ?? -2)
                && (int) ($nextLine['line_index'] ?? -1) === $previousLineIndex + 1
            ) {
                $nextLabel = privateMassIdMatchLabeledNameText((string) ($nextLine['content'] ?? ''), $aliasPattern);
                if ($nextLabel !== null) {
                    $detectedLabels[] = $nextLabel['label'];
                    $confidence = is_numeric($nextLine['confidence'] ?? null)
                        ? ($confidence === null ? (float) $nextLine['confidence'] : min($confidence, (float) $nextLine['confidence']))
                        : null;
                    $value = $nextLabel['value'];
                    $previousLineIndex = (int) ($nextLine['line_index'] ?? -1);
                    if ($value !== '') {
                        break;
                    }
                    $nextIndex++;
                    $nextLine = $lines[$nextIndex] ?? null;
                    continue;
                }
                if (
                    !is_string($nextLine['content'] ?? null)
                    || privateMassIdLineHasNameLabel((string) $nextLine['content'])
                    || privateMassIdLineHasOtherFieldLabel((string) $nextLine['content'])
                ) {
                    if (is_array($matchedField) && empty($matchedField['uncertain'])) {
                        break;
                    }
                    return ['uncertain' => true, 'confidence' => $confidence, 'labels' => $detectedLabels];
                }
                $value = trim((string) $nextLine['content']);
                $confidence = is_numeric($nextLine['confidence'] ?? null)
                    ? ($confidence === null ? (float) $nextLine['confidence'] : min($confidence, (float) $nextLine['confidence']))
                    : null;
                break;
            }
        }
        if ($value === '' || $confidence === null || $confidence < 0.75) {
            if (is_array($matchedField) && empty($matchedField['uncertain'])) {
                continue;
            }
            return ['uncertain' => true, 'confidence' => $confidence, 'labels' => $detectedLabels];
        }
        $candidate = ['value' => $value, 'confidence' => $confidence, 'labels' => $detectedLabels];
        if (
            is_array($matchedField)
            && privateMassIdFieldValuesDisagree($matchedField, $candidate, $isFullName)
        ) {
            return [
                'uncertain' => true,
                'reason' => 'conflicting_name_fields',
                'confidence' => min($matchedField['confidence'], $confidence),
                'labels' => array_values(array_unique(array_merge($matchedField['labels'], $detectedLabels))),
            ];
        }
        if (is_array($matchedField)) {
            $candidate['labels'] = array_values(array_unique(array_merge($matchedField['labels'], $detectedLabels)));
            $candidate['confidence'] = min($matchedField['confidence'], $confidence);
        }
        $matchedField = $candidate;
    }

    return $matchedField;
}

function privateMassIdNameFieldsConflict(
    ?array $first,
    ?array $middle,
    ?array $last,
    ?array $fullName,
    ?array $suffix
): bool
{
    if (!is_array($first) || !is_array($last) || !is_array($fullName)) {
        return false;
    }

    $firstTokens = privateMassIdCleanNameTokens((string) $first['value']);
    $middleTokens = is_array($middle) && empty($middle['uncertain'])
        ? privateMassIdCleanNameTokens((string) $middle['value'])
        : [];
    $lastTokens = privateMassIdCleanNameTokens((string) $last['value']);
    $suffixTokens = is_array($suffix) && empty($suffix['uncertain'])
        ? privateMassIdCleanNameTokens((string) $suffix['value'])
        : [];
    $separateSuffix = count($suffixTokens) === 1 ? $suffixTokens[0] : '';
    foreach (privateMassIdNameCandidates((string) $fullName['value']) as $candidate) {
        $tokens = $candidate['tokens'];
        $hasAnchoredParts = count($tokens) >= count($firstTokens) + count($lastTokens)
            && array_slice($tokens, 0, count($firstTokens)) === $firstTokens
            && array_slice($tokens, -count($lastTokens)) === $lastTokens;
        if (!$hasAnchoredParts) {
            continue;
        }
        if (
            $candidate['suffix'] !== ''
            && $separateSuffix !== ''
            && $candidate['suffix'] !== $separateSuffix
        ) {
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

function privateMassIdGivenNameTokensMatch(array $expected, array $extracted): bool
{
    if (count($expected) !== count($extracted)) {
        return false;
    }
    foreach ($expected as $index => $expectedToken) {
        $extractedToken = $extracted[$index];
        if ($expectedToken === $extractedToken) {
            continue;
        }
        if (
            $index === 0
            || !(
                (strlen($extractedToken) === 1 && str_starts_with($expectedToken, $extractedToken))
                || (strlen($expectedToken) === 1 && str_starts_with($extractedToken, $expectedToken))
            )
        ) {
            return false;
        }
    }
    return true;
}

function privateMassIdNameComparison(
    array $registeredCandidates,
    array $extractedCandidates,
    bool $fullNameMatch
): array
{
    $comparison = [
        'given_name_match' => $fullNameMatch,
        'surname_match' => $fullNameMatch,
    ];
    if ($fullNameMatch || $registeredCandidates === [] || $extractedCandidates === []) {
        return $comparison;
    }

    $registeredTokens = $registeredCandidates[0]['tokens'];
    $extractedTokens = $extractedCandidates[0]['tokens'];
    $surnameLength = privateMassIdCompoundSurnameLength($registeredTokens);
    if (count($extractedTokens) < $surnameLength) {
        return $comparison;
    }
    $registeredSurname = array_slice($registeredTokens, -$surnameLength);
    $extractedSurname = array_slice($extractedTokens, -$surnameLength);
    $comparison['surname_match'] = $registeredSurname === $extractedSurname;
    $comparison['given_name_match'] = privateMassIdGivenNameTokensMatch(
        array_slice($registeredTokens, 0, -$surnameLength),
        array_slice($extractedTokens, 0, -$surnameLength)
    );
    return $comparison;
}

function privateMassIdValidationResult(
    string $status,
    string $model,
    array $available,
    array $confidence,
    string $reason,
    array $labelsDetected = [],
    array $nameComparison = [],
    array $labeledFieldsDetected = []
): array
{
    return [
        'status' => $status,
        'diagnostics' => [
            'model' => $model,
            'fields_available' => $available,
            'confidence' => $confidence,
            'reason' => $reason,
            'labels_detected' => array_values(array_unique($labelsDetected)),
            'name_comparison' => [
                'given_name_match' => (bool) ($nameComparison['given_name_match'] ?? false),
                'surname_match' => (bool) ($nameComparison['surname_match'] ?? false),
            ],
            'labeled_fields_detected' => [
                'given_names' => (bool) ($labeledFieldsDetected['given_names'] ?? false),
                'middle_name' => (bool) ($labeledFieldsDetected['middle_name'] ?? false),
                'surname' => (bool) ($labeledFieldsDetected['surname'] ?? false),
                'suffix' => (bool) ($labeledFieldsDetected['suffix'] ?? false),
                'full_name' => (bool) ($labeledFieldsDetected['full_name'] ?? false),
            ],
        ],
    ];
}

function privateMassIdShouldUseLayoutFallback(array $validation): bool
{
    if (($validation['diagnostics']['model'] ?? '') !== 'prebuilt-idDocument') {
        return false;
    }
    if (($validation['status'] ?? '') === 'FAILED') {
        return ($validation['diagnostics']['reason'] ?? '') === 'name_mismatch';
    }

    return ($validation['status'] ?? '') === 'REUPLOAD REQUIRED'
        && in_array(
            (string) ($validation['diagnostics']['reason'] ?? ''),
            [
                'conflicting_name_fields',
                'extracted_suffix_uncertain',
                'name_fields_missing',
                'low_confidence_or_incomplete_name',
                'extracted_name_incomplete',
            ],
            true
        );
}

function privateMassIdHasLabeledNameEvidence(array $validation): bool
{
    $labels = is_array($validation['diagnostics']['labeled_fields_detected'] ?? null)
        ? $validation['diagnostics']['labeled_fields_detected']
        : [];
    return !empty($labels['full_name'])
        || (!empty($labels['given_names']) && !empty($labels['surname']));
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
    $labeledFirst = privateMassIdLabeledField(
        $analysis,
        ['mga\s+pangal(?:an)?', 'given\s+names?', 'first\s+names?', 'pangalan']
    );
    $structuredMiddle = privateMassIdField($fields, ['middlename', 'middleinitial', 'middlenames']);
    $labeledMiddle = privateMassIdLabeledField(
        $analysis,
        ['middle\s+names?', 'middle\s+initial', 'gitnang\s+pangal(?:an)?', 'gitnang\s+apelyido']
    );
    $structuredLast = privateMassIdField($fields, ['lastname', 'surname', 'familyname']);
    $labeledLast = privateMassIdLabeledField($analysis, ['last\s+names?', 'family\s+names?', 'surname', 'apelyido']);
    $structuredSuffix = privateMassIdField($fields, ['suffix', 'namesuffix']);
    $labeledSuffix = privateMassIdLabeledField($analysis, ['name\s+suffix', 'suffix', 'hulapi']);
    $structuredFullName = privateMassIdField($fields, ['fullname', 'cardholdername', 'personname']);
    $labeledFullName = privateMassIdLabeledField(
        $analysis,
        ['full\s+name', 'buong\s+pangal(?:an)?', 'cardholder\s+name', 'name\s+of\s+(?:holder|cardholder)'],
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
    $allSourceFields = [
        $structuredFirst,
        $labeledFirst,
        $structuredMiddle,
        $labeledMiddle,
        $structuredLast,
        $labeledLast,
        $structuredSuffix,
        $labeledSuffix,
        $structuredFullName,
        $labeledFullName,
    ];
    $labelsDetected = [];
    foreach ($sourceFields as $key => $field) {
        $available[$key] = is_array($field);
        if (is_array($field) && is_numeric($field['confidence'] ?? null)) {
            $confidence[$key] = round((float) $field['confidence'], 3);
        }
    }
    foreach ($allSourceFields as $field) {
        if (is_array($field) && is_array($field['labels'] ?? null)) {
            $labelsDetected = array_merge($labelsDetected, $field['labels']);
        }
    }
    $labelsDetected = array_values(array_unique(array_filter($labelsDetected, 'is_string')));
    $labeledFieldsDetected = [
        'given_names' => is_array($labeledFirst) && empty($labeledFirst['uncertain']),
        'middle_name' => is_array($labeledMiddle) && empty($labeledMiddle['uncertain']),
        'surname' => is_array($labeledLast) && empty($labeledLast['uncertain']),
        'suffix' => is_array($labeledSuffix) && empty($labeledSuffix['uncertain']),
        'full_name' => is_array($labeledFullName) && empty($labeledFullName['uncertain']),
    ];

    if ($conflictingFieldSources) {
        return privateMassIdValidationResult(
            'REUPLOAD REQUIRED',
            $model,
            $available,
            $confidence,
            'conflicting_name_fields',
            $labelsDetected,
            [],
            $labeledFieldsDetected
        );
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
        return privateMassIdValidationResult(
            'REUPLOAD REQUIRED',
            $model,
            $available,
            $confidence,
            $reason,
            $labelsDetected,
            [],
            $labeledFieldsDetected
        );
    }

    if (
        $hasReliableFullName
        && $hasReliableParts
        && privateMassIdNameFieldsConflict($first, $middle, $last, $fullName, $suffix)
    ) {
        return privateMassIdValidationResult(
            'REUPLOAD REQUIRED',
            $model,
            $available,
            $confidence,
            'conflicting_name_fields',
            $labelsDetected,
            [],
            $labeledFieldsDetected
        );
    }

    if ($hasReliableFullName) {
        $extractedNames = privateMassIdNameCandidates((string) $fullName['value']);
        if (is_array($suffix) && empty($suffix['uncertain'])) {
            $suffixTokens = privateMassIdCleanNameTokens((string) $suffix['value']);
            if ($suffixTokens !== []) {
                if (
                    count($suffixTokens) !== 1
                    || !in_array($suffixTokens[0], ['jr', 'sr', 'ii', 'iii', 'iv', 'v'], true)
                ) {
                    return privateMassIdValidationResult(
                        'REUPLOAD REQUIRED',
                        $model,
                        $available,
                        $confidence,
                        'extracted_suffix_uncertain',
                        $labelsDetected,
                        [],
                        $labeledFieldsDetected
                    );
                }
                foreach ($extractedNames as &$extractedName) {
                    if ($extractedName['suffix'] !== '' && $extractedName['suffix'] !== $suffixTokens[0]) {
                        unset($extractedName);
                        return privateMassIdValidationResult(
                            'REUPLOAD REQUIRED',
                            $model,
                            $available,
                            $confidence,
                            'conflicting_name_fields',
                            $labelsDetected,
                            [],
                            $labeledFieldsDetected
                        );
                    }
                    $extractedName['suffix'] = $suffixTokens[0];
                }
                unset($extractedName);
            }
        }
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
        return privateMassIdValidationResult(
            'REUPLOAD REQUIRED',
            $model,
            $available,
            $confidence,
            'extracted_name_incomplete',
            $labelsDetected,
            [],
            $labeledFieldsDetected
        );
    }
    $fullNameMatch = privateMassIdMatchedCandidate($expectedNames, $extractedNames);
    $nameComparison = privateMassIdNameComparison($expectedNames, $extractedNames, $fullNameMatch);
    if ($fullNameMatch) {
        return privateMassIdValidationResult(
            'PASS',
            $model,
            $available,
            $confidence,
            'name_match',
            $labelsDetected,
            $nameComparison,
            $labeledFieldsDetected
        );
    }

    $expectedTokenCount = count($expectedNames[0]['tokens']);
    $extractedTokenCount = count($extractedNames[0]['tokens']);
    if ($extractedTokenCount < $expectedTokenCount) {
        return privateMassIdValidationResult(
            'REUPLOAD REQUIRED',
            $model,
            $available,
            $confidence,
            'extracted_name_incomplete',
            $labelsDetected,
            $nameComparison,
            $labeledFieldsDetected
        );
    }
    return privateMassIdValidationResult(
        'FAILED',
        $model,
        $available,
        $confidence,
        'name_mismatch',
        $labelsDetected,
        $nameComparison,
        $labeledFieldsDetected
    );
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
