<?php

require_once __DIR__ . '/../utils/birth_certificate_ocr.php';

$fields = [
    'firstName' => 'Maria',
    'middleName' => 'Lourdes',
    'lastName' => 'Santos',
    'suffix' => 'Jr.',
    'fullName' => 'untrusted model result',
    'dateOfBirth' => '1994-06-14',
    'placeOfBirth' => 'Pilar, Sorsogon',
    'sex' => 'female',
    'fatherFullName' => 'Juan Santos',
    'fatherCitizenship' => 'Filipino',
    'motherMaidenName' => 'Ana Reyes',
    'motherCitizenship' => 'Filipino',
    'address' => 'Putiao, Pilar, Sorsogon',
    'contactNumber' => '09991234567',
];
$normalized = normalizeLocalBirthCertificateOcrFields($fields);
$futureDate = (new DateTimeImmutable('today', new DateTimeZone('Asia/Manila')))
    ->modify('+1 year')
    ->format('Y-m-d');

if (
    $normalized === null
    || $normalized['fullName'] !== 'Maria Lourdes Santos Jr.'
    || $normalized['sex'] !== 'Female'
    || $normalized['dateOfBirth'] !== '1994-06-14'
    || $normalized['address'] !== 'Putiao, Pilar, Sorsogon'
    || $normalized['contactNumber'] !== '09991234567'
    || normalizeLocalBirthCertificateOcrFields(array_merge($fields, ['unexpected' => 'value'])) !== null
    || normalizeLocalBirthCertificateOcrFields(array_merge($fields, ['dateOfBirth' => $futureDate]))['dateOfBirth'] !== null
    || countBirthCertificatePdfPages("%PDF-1.7\n1 0 obj << /Type /Page >> endobj") !== 1
) {
    fwrite(STDERR, "Birth certificate OCR field validation failed.\n");
    exit(1);
}

$testUserId = random_int(1, PHP_INT_MAX);
$ratePath = rtrim(sys_get_temp_dir(), DIRECTORY_SEPARATOR)
    . DIRECTORY_SEPARATOR
    . 'holy-family-local-birth-ocr-'
    . hash('sha256', 'holy-family-local-birth-ocr:' . $testUserId)
    . '.json';
$rateResults = [
    consumeBirthCertificateOcrRateLimit($testUserId, 2, 60),
    consumeBirthCertificateOcrRateLimit($testUserId, 2, 60),
    consumeBirthCertificateOcrRateLimit($testUserId, 2, 60),
];
if ($rateResults !== [true, true, false]) {
    if (file_exists($ratePath)) {
        unlink($ratePath);
    }
    fwrite(STDERR, "Birth certificate OCR rate limiting failed.\n");
    exit(1);
}
if (file_exists($ratePath) && !unlink($ratePath)) {
    fwrite(STDERR, "Could not clean up the temporary rate-limit test file.\n");
    exit(1);
}

echo "Birth certificate OCR validation and rate-limit tests passed.\n";
