<?php

require_once __DIR__ . '/../utils/documents.php';

$db = new PDO('sqlite::memory:');
$db->exec('CREATE TABLE reservations (id INTEGER PRIMARY KEY, service_details TEXT)');
$insert = $db->prepare('INSERT INTO reservations (id, service_details) VALUES (?, ?)');
$insert->execute([1, json_encode([])]);
$insert->execute([2, json_encode(['marriage_birth_certificate_ocr_version' => 1])]);
$insert->execute([3, json_encode([
    'marriage_birth_certificate_ocr_version' => 1,
    'marriage_requirements_version' => 2,
])]);
$insert->execute([4, json_encode([
    'marriage_birth_certificate_ocr_version' => 1,
    'marriage_requirements_version' => 3,
])]);

$legacyRequirements = getReservationDocumentRequirements($db, 1, 'Marriage');
$previousOcrRequirements = getReservationDocumentRequirements($db, 2, 'Marriage');
$previousCurrentRequirements = getReservationDocumentRequirements($db, 3, 'Marriage');
$currentRequirements = getReservationDocumentRequirements($db, 4, 'Marriage');
$legacyTypes = array_column($legacyRequirements, 'type');
$previousOcrTypes = array_column($previousOcrRequirements, 'type');
$previousCurrentTypes = array_column($previousCurrentRequirements, 'type');
$currentTypes = array_column($currentRequirements, 'type');
$brideRequirements = array_filter($currentRequirements, static fn(array $requirement): bool => strpos($requirement['type'], 'bride_') === 0);
$groomRequirements = array_filter($currentRequirements, static fn(array $requirement): bool => strpos($requirement['type'], 'groom_') === 0);
$sharedRequirements = array_filter($currentRequirements, static fn(array $requirement): bool => strpos($requirement['type'], 'bride_') !== 0 && strpos($requirement['type'], 'groom_') !== 0);
$allCurrentTypesValid = true;
foreach ($currentTypes as $type) {
    $allCurrentTypesValid = $allCurrentTypesValid && documentTypeExists('Marriage', $type);
}

if (
    count($legacyRequirements) !== 5 ||
    in_array('bride_birth_certificate', $legacyTypes, true) ||
    in_array('groom_birth_certificate', $legacyTypes, true) ||
    count($previousOcrRequirements) !== 7 ||
    !in_array('cenomar', $previousOcrTypes, true) ||
    !in_array('baptismal_certificate', $previousOcrTypes, true) ||
    !in_array('confirmation_certificate', $previousOcrTypes, true) ||
    count($previousCurrentRequirements) !== 11 ||
    !in_array('shared_confirmation_certificate', $previousCurrentTypes, true) ||
    count($currentRequirements) !== 10 ||
    count(array_unique($currentTypes)) !== 10 ||
    count($brideRequirements) !== 4 ||
    count($groomRequirements) !== 4 ||
    count($sharedRequirements) !== 2 ||
    !$allCurrentTypesValid ||
    getDocumentTypeName('Marriage', 'shared_confirmation_certificate') !== 'Shared Confirmation Certificate' ||
    !in_array('bride_cenomar', $currentTypes, true) ||
    !in_array('groom_cenomar', $currentTypes, true) ||
    !in_array('bride_confirmation_certificate', $currentTypes, true) ||
    !in_array('groom_confirmation_certificate', $currentTypes, true) ||
    in_array('shared_confirmation_certificate', $currentTypes, true) ||
    documentTypeExists('Marriage', 'shared_confirmation_certificate') !== true
) {
    fwrite(STDERR, "Marriage document requirements were not versioned or assigned correctly.\n");
    exit(1);
}

echo "Legacy reservations retain prior requirements; new Marriage reservations require 10 distinct documents without Shared Confirmation Certificate.\n";
