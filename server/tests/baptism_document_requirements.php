<?php

$requirements = require __DIR__ . '/../config/document_requirements.php';
$baptismRequirements = $requirements['Baptism'] ?? [];
$byType = [];
foreach ($baptismRequirements as $requirement) {
    $byType[$requirement['type']] = $requirement;
}

$expectedRequiredTypes = [
    'baptismal_certificate',
    'sponsor_baptismal_certificate',
    'mother_birth_certificate',
    'father_birth_certificate',
];
foreach ($expectedRequiredTypes as $type) {
    if (empty($byType[$type]['required'])) {
        fwrite(STDERR, "Missing required Baptism document: {$type}\n");
        exit(1);
    }
}

if (($byType['mother_birth_certificate']['name'] ?? '') !== "Mother's Birth Certificate"
    || ($byType['father_birth_certificate']['name'] ?? '') !== "Father's Birth Certificate"
    || !empty($byType['birth_certificate']['required'])
    || !array_key_exists('home_church_permit', $byType)
    || !empty($byType['home_church_permit']['required'])) {
    fwrite(STDERR, "Baptism document requirement labels or existing optional requirement are incorrect.\n");
    exit(1);
}

echo "Baptism document requirement tests passed.\n";
