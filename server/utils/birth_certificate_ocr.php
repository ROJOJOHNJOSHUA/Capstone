<?php

function countBirthCertificatePdfPages(string $contents): ?int
{
    $count = preg_match_all('~/Type\s*/Page\b~i', $contents);
    return is_int($count) && $count > 0 ? $count : null;
}

function normalizeLocalBirthCertificateOcrFields($fields): ?array
{
    $limits = [
        'firstName' => 100,
        'middleName' => 100,
        'lastName' => 100,
        'suffix' => 20,
        'fullName' => 200,
        'dateOfBirth' => 10,
        'placeOfBirth' => 200,
        'sex' => 10,
        'fatherFullName' => 200,
        'fatherCitizenship' => 100,
        'motherMaidenName' => 200,
        'motherCitizenship' => 100,
        'address' => 300,
        'contactNumber' => 40,
    ];
    if (!is_array($fields) || count($fields) !== count($limits)) {
        return null;
    }

    $normalized = [];
    foreach ($limits as $field => $maximumLength) {
        if (!array_key_exists($field, $fields)) {
            return null;
        }
        $value = $fields[$field];
        if ($value !== null && !is_string($value)) {
            return null;
        }
        $value = $value === null ? null : trim($value);
        if ($value === '') {
            $value = null;
        }
        if ($value !== null && strlen($value) > $maximumLength * 4) {
            return null;
        }
        $normalized[$field] = $value;
    }

    if ($normalized['sex'] !== null) {
        $sex = strtolower($normalized['sex']);
        if ($sex === 'male') {
            $normalized['sex'] = 'Male';
        } elseif ($sex === 'female') {
            $normalized['sex'] = 'Female';
        } else {
            $normalized['sex'] = null;
        }
    }

    if ($normalized['dateOfBirth'] !== null) {
        $timezone = new DateTimeZone('Asia/Manila');
        $dateOfBirth = DateTimeImmutable::createFromFormat(
            '!Y-m-d',
            $normalized['dateOfBirth'],
            $timezone
        );
        $dateErrors = DateTimeImmutable::getLastErrors();
        $hasDateErrors = $dateErrors !== false
            && ($dateErrors['warning_count'] > 0 || $dateErrors['error_count'] > 0);
        if (
            !$dateOfBirth
            || $hasDateErrors
            || $dateOfBirth->format('Y-m-d') !== $normalized['dateOfBirth']
            || $dateOfBirth > new DateTimeImmutable('today', $timezone)
        ) {
            $normalized['dateOfBirth'] = null;
        }
    }

    $nameParts = array_filter(
        [
            $normalized['firstName'],
            $normalized['middleName'],
            $normalized['lastName'],
            $normalized['suffix'],
        ],
        static fn(?string $part): bool => $part !== null
    );
    if ($nameParts) {
        $normalized['fullName'] = implode(' ', $nameParts);
    }

    return $normalized;
}

function consumeBirthCertificateOcrRateLimit(
    int $userId,
    int $maximumRequests = 6,
    int $windowSeconds = 900
): ?bool {
    $rateKey = hash('sha256', 'holy-family-local-birth-ocr:' . $userId);
    $path = rtrim(sys_get_temp_dir(), DIRECTORY_SEPARATOR)
        . DIRECTORY_SEPARATOR
        . 'holy-family-local-birth-ocr-' . $rateKey . '.json';
    $handle = fopen($path, 'c+');
    if ($handle === false) {
        return null;
    }

    $locked = false;
    try {
        if (!flock($handle, LOCK_EX)) {
            return null;
        }
        $locked = true;

        rewind($handle);
        $rawTimestamps = stream_get_contents($handle);
        $timestamps = $rawTimestamps === '' ? [] : json_decode((string) $rawTimestamps, true);
        if (!is_array($timestamps)) {
            return null;
        }

        $now = time();
        $timestamps = array_values(array_filter(
            $timestamps,
            static fn($timestamp): bool => is_int($timestamp) && $timestamp > $now - $windowSeconds
        ));
        if (count($timestamps) >= $maximumRequests) {
            return false;
        }

        $timestamps[] = $now;
        $encoded = json_encode($timestamps);
        if (!is_string($encoded)) {
            return null;
        }
        rewind($handle);
        $bytesWritten = ftruncate($handle, 0) ? fwrite($handle, $encoded) : false;
        if ($bytesWritten !== strlen($encoded) || !fflush($handle)) {
            return null;
        }
        return true;
    } finally {
        if ($locked) {
            flock($handle, LOCK_UN);
        }
        fclose($handle);
    }
}
