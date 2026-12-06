<?php

require_once __DIR__ . '/../utils/marriage_reservation_validation.php';

function assertMarriageValidation(bool $condition, string $message): void
{
    if (!$condition) {
        fwrite(STDERR, $message . PHP_EOL);
        exit(1);
    }
}

$bride = [
    'firstName' => 'Airah',
    'middleName' => 'Cardiente',
    'lastName' => 'Vibar',
    'suffix' => '',
    'dateOfBirth' => '2004-10-14',
];
$groom = [
    'firstName' => 'Juan',
    'middleName' => 'Santos',
    'lastName' => 'Dela Cruz',
    'suffix' => '',
    'dateOfBirth' => '2000-01-02',
];
$noMarriage = validateMarriageDocumentAnalysis(
    'bride_cenomar',
    ['content' => 'CENOMAR. We certify that AIRAH CARDIENTE VIBAR does not appear in our National Indicis of Marriage.'],
    $bride,
    $groom
);
$married = validateMarriageDocumentAnalysis(
    'bride_cenomar',
    ['content' => 'CENOMAR. AIRAH CARDIENTE VIBAR appears in our National Indicis of Marriage.'],
    $bride,
    $groom
);
$uncertain = validateMarriageDocumentAnalysis(
    'bride_cenomar',
    ['content' => 'Certificate issued to AIRAH CARDIENTE VIBAR.'],
    $bride,
    $groom
);
$birthCertificate = validateMarriageDocumentAnalysis(
    'bride_birth_certificate',
    ['content' => 'Certificate of Live Birth. Name: AIRAH CARDIENTE VIBAR. Date of Birth: October 14, 2004.'],
    $bride,
    $groom
);
$groomNoMarriage = validateMarriageDocumentAnalysis(
    'groom_cenomar',
    ['content' => 'CENOMAR. JUAN SANTOS DELA CRUZ does not appear on our National Indicis of Marriage.'],
    $bride,
    $groom
);

assertMarriageValidation($noMarriage['status'] === 'verified', 'A clear no-marriage index statement must pass OCR validation.');
assertMarriageValidation($married['status'] === 'ineligible', 'A positive marriage-index statement must be ineligible.');
assertMarriageValidation($uncertain['status'] === 'review-required', 'An uncertain CENOMAR must require review.');
assertMarriageValidation($birthCertificate['status'] === 'verified', 'A matching birth certificate name and date must pass OCR validation.');
assertMarriageValidation($groomNoMarriage['status'] === 'verified', 'The Groom CENOMAR must independently confirm no marriage record.');

$testFile = tempnam(sys_get_temp_dir(), 'marriage-validation-');
if ($testFile === false) {
    fwrite(STDERR, "Could not create a temporary validation fixture.\n");
    exit(1);
}
file_put_contents($testFile, 'synthetic marriage requirement document');
$fileHash = hash_file('sha256', $testFile);
$stageId = '9b554677-0ef0-46ae-91a2-e3812fc7da15';
$requiredTypes = ['bride_cenomar'];
$brideIdentity = marriageValidationIdentityHash('bride_cenomar', $bride, $groom);
$_SESSION = [];
storeMarriageDocumentValidationEvidence($stageId, 17, 'bride_cenomar', $fileHash, $brideIdentity, $noMarriage);
$files = ['bride_cenomar' => ['tmp_name' => $testFile]];
$details = [
    'bride_first_name' => 'Airah',
    'bride_middle_name' => 'Cardiente',
    'bride_last_name' => 'Vibar',
    'bride_suffix' => '',
    'bride_birthdate' => '2004-10-14',
    'groom_first_name' => 'Juan',
    'groom_middle_name' => 'Santos',
    'groom_last_name' => 'Dela Cruz',
    'groom_suffix' => '',
    'groom_birthdate' => '2000-01-02',
];
$validEvidence = validateMarriageSubmissionEvidence($stageId, 17, $requiredTypes, $files, $details);
assertMarriageValidation($validEvidence['bride_cenomar']['status'] === 'verified', 'Evidence bound to the same user, file, type, and identity must pass.');
assertMarriageValidation($validEvidence['bride_cenomar']['authenticity_status'] === 'unavailable', 'OCR must not imply official authenticity verification.');

$missingEvidence = validateMarriageSubmissionEvidence(
    $stageId,
    17,
    ['bride_cenomar', 'groom_cenomar'],
    $files,
    $details
);
assertMarriageValidation($missingEvidence['groom_cenomar']['status'] === 'review-required', 'Missing required documents must block approval.');
$wrongUser = validateMarriageSubmissionEvidence($stageId, 18, $requiredTypes, $files, $details);
assertMarriageValidation($wrongUser['bride_cenomar']['status'] === 'review-required', 'Evidence from another parishioner must not be accepted.');

$duplicateStageId = 'c454b628-ecdf-40d1-8cbb-ecbda20549b9';
storeMarriageDocumentValidationEvidence(
    $duplicateStageId,
    17,
    'bride_cenomar',
    $fileHash,
    marriageValidationIdentityHash('bride_cenomar', $bride, $groom),
    $noMarriage
);
storeMarriageDocumentValidationEvidence(
    $duplicateStageId,
    17,
    'groom_cenomar',
    $fileHash,
    marriageValidationIdentityHash('groom_cenomar', $bride, $groom),
    $noMarriage
);
$duplicateFiles = [
    'bride_cenomar' => ['tmp_name' => $testFile],
    'groom_cenomar' => ['tmp_name' => $testFile],
];
$duplicateResults = validateMarriageSubmissionEvidence(
    $duplicateStageId,
    17,
    ['bride_cenomar', 'groom_cenomar'],
    $duplicateFiles,
    $details
);
assertMarriageValidation($duplicateResults['groom_cenomar']['status'] === 'review-required', 'One file cannot satisfy two distinct requirements.');

$changedDetails = $details;
$changedDetails['bride_birthdate'] = '2004-10-15';
$changedIdentity = validateMarriageSubmissionEvidence($stageId, 17, $requiredTypes, $files, $changedDetails);
assertMarriageValidation($changedIdentity['bride_cenomar']['status'] === 'review-required', 'Changing personal information must invalidate evidence.');

$expiredStage = $_SESSION['marriage_validation_evidence'][$stageId];
$expiredStage['expires_at'] = time() - 1;
$_SESSION['marriage_validation_evidence'][$stageId] = $expiredStage;
$expiredEvidence = validateMarriageSubmissionEvidence($stageId, 17, $requiredTypes, $files, $details);
assertMarriageValidation($expiredEvidence['bride_cenomar']['status'] === 'review-required', 'Expired validation evidence must not be accepted.');

file_put_contents($testFile, 'replacement document');
$changedFile = validateMarriageSubmissionEvidence($stageId, 17, $requiredTypes, $files, $details);
assertMarriageValidation($changedFile['bride_cenomar']['status'] === 'review-required', 'Replacing a document must invalidate evidence.');
unlink($testFile);

$policy = [
    'authorized' => true,
    'allowed_issuers' => ['bride_cenomar' => ['authorized issuer']],
    'validity_period_days' => ['bride_cenomar' => 180],
];
$marriageRequirements = require __DIR__ . '/../config/document_requirements.php';
$allRequiredTypes = array_column(
    array_values(array_filter($marriageRequirements['Marriage'], static fn(array $requirement): bool => !empty($requirement['required']))),
    'type'
);
$allValidationResults = array_fill_keys($allRequiredTypes, ['status' => 'verified']);
$allValidationResults['bride_cenomar'] = [
    'status' => $noMarriage['status'],
    'message' => $noMarriage['message'],
];
$allValidationResults['groom_cenomar'] = [
    'status' => $groomNoMarriage['status'],
    'message' => $groomNoMarriage['message'],
];
$completePolicy = [
    'authorized' => true,
    'allowed_issuers' => array_fill_keys($allRequiredTypes, ['synthetic authorized issuer']),
    'validity_period_days' => array_fill_keys($allRequiredTypes, 180),
];
$syntheticValidationResults = array_fill_keys($allRequiredTypes, [
    'status' => 'verified',
    'validation_source' => 'synthetic-fixture',
]);
$syntheticValidationResults['bride_cenomar']['message'] = $noMarriage['message'];
$syntheticValidationResults['groom_cenomar']['message'] = $groomNoMarriage['message'];
$azureValidationResults = array_fill_keys($allRequiredTypes, [
    'status' => 'verified',
    'validation_source' => 'azure_ocr',
]);
$azureValidationResults['bride_cenomar'] = [
    'status' => 'verified',
    'validation_source' => 'azure_ocr',
    'message' => 'The matching name has a clear no-marriage-record result.',
];
$azureValidationResults['groom_cenomar'] = [
    'status' => 'verified',
    'validation_source' => 'azure_ocr',
    'message' => 'The matching name has a clear no-marriage-record result.',
];
$syntheticTestModeDecision = evaluateMarriageAutoApproval(
    true,
    $allRequiredTypes,
    $syntheticValidationResults,
    false,
    ['authorized' => false],
    true
);
$azureEvidenceInTestMode = $allValidationResults;
$azureEvidenceInTestMode['bride_cenomar']['validation_source'] = 'azure_ocr';
$azureEvidenceInTestMode['groom_cenomar']['validation_source'] = 'azure_ocr';
$realDocumentTestModeDecision = evaluateMarriageAutoApproval(
    true,
    $allRequiredTypes,
    $azureEvidenceInTestMode,
    false,
    ['authorized' => false],
    true
);
$authorizedOcrOnlyDecision = evaluateMarriageAutoApproval(
    true,
    $allRequiredTypes,
    $azureValidationResults,
    false,
    ['authorized' => false],
    false,
    ['mode' => 'ocr_only', 'ocr_only_authorized' => true]
);
$unauthorizedOcrOnlyDecision = evaluateMarriageAutoApproval(
    true,
    $allRequiredTypes,
    $azureValidationResults,
    false,
    ['authorized' => false],
    false,
    ['mode' => 'ocr_only', 'ocr_only_authorized' => false]
);
$ocrOnlyExistingMarriage = $azureValidationResults;
$ocrOnlyExistingMarriage['groom_cenomar'] = [
    'status' => 'ineligible',
    'validation_source' => 'azure_ocr',
    'message' => 'The matching name appears to have a marriage record.',
];
$ocrOnlyMarriageDecision = evaluateMarriageAutoApproval(
    true,
    $allRequiredTypes,
    $ocrOnlyExistingMarriage,
    false,
    ['authorized' => false],
    false,
    ['mode' => 'ocr_only', 'ocr_only_authorized' => true]
);
$approval = evaluateMarriageAutoApproval(true, $allRequiredTypes, $allValidationResults, true, $completePolicy);
$disabled = evaluateMarriageAutoApproval(false, $allRequiredTypes, $allValidationResults, true, $completePolicy);
$missingAuthenticity = evaluateMarriageAutoApproval(true, $allRequiredTypes, $allValidationResults, false, $completePolicy);
$missingPolicy = evaluateMarriageAutoApproval(true, $allRequiredTypes, $allValidationResults, true, ['authorized' => false]);
$missingRequirement = $allValidationResults;
unset($missingRequirement['pre_cana_certificate']);
$missingRequiredValidation = evaluateMarriageAutoApproval(true, $allRequiredTypes, $missingRequirement, true, $completePolicy);
$existingMarriageValidation = $allValidationResults;
$existingMarriageValidation['groom_cenomar'] = ['status' => 'ineligible'];
$existingMarriageDecision = evaluateMarriageAutoApproval(true, $allRequiredTypes, $existingMarriageValidation, true, $completePolicy);
$failedOcr = evaluateMarriageAutoApproval(true, $requiredTypes, $changedFile, true, $policy);
assertMarriageValidation($approval['status'] === 'Approved', 'All 10 passing synthetic requirements, including both clear CENOMAR results, may be approved when every authorization input is supplied.');
assertMarriageValidation($syntheticTestModeDecision['status'] === 'Approved', 'Local test mode accepts only controlled synthetic validation fixtures.');
assertMarriageValidation(str_contains($syntheticTestModeDecision['reason'], 'does not authenticate real documents'), 'Synthetic approval is explicitly identified as non-authenticating test output.');
assertMarriageValidation($realDocumentTestModeDecision['status'] === 'Under Review', 'Local test mode must not bypass policy/authenticity for actual Azure results.');
assertMarriageValidation($authorizedOcrOnlyDecision['status'] === 'Approved', 'An explicitly authorized OCR-only booking policy may approve passing Azure evidence without claiming authenticity.');
assertMarriageValidation($authorizedOcrOnlyDecision['authenticity_status'] === 'not_verified', 'OCR-only approval must preserve the separate not-verified authenticity result.');
assertMarriageValidation($unauthorizedOcrOnlyDecision['status'] === 'Under Review', 'OCR-only booking must remain blocked until the parish authorizes the policy.');
assertMarriageValidation($ocrOnlyMarriageDecision['status'] === 'Under Review', 'A positive CENOMAR must block even an authorized OCR-only booking policy.');
assertMarriageValidation($disabled['status'] === 'Under Review', 'Disabled automatic approval must preserve Under Review.');
assertMarriageValidation(!marriageOfficialAuthenticityVerified([], [], []), 'No official authenticity verifier must fail closed.');
assertMarriageValidation($missingAuthenticity['status'] === 'Under Review', 'Missing official authenticity verification must block approval.');
assertMarriageValidation($missingPolicy['status'] === 'Under Review', 'Unauthorized parish policy must block approval.');
assertMarriageValidation($missingRequiredValidation['status'] === 'Under Review', 'A missing required validation must block approval.');
assertMarriageValidation($existingMarriageDecision['status'] === 'Under Review', 'An existing marriage record must block automatic approval.');
assertMarriageValidation($failedOcr['status'] === 'Under Review', 'Invalidated OCR evidence must block approval.');
assertMarriageValidation(isAllowedMarriageReservationTransition('Approved', 'Paid', true), 'Administrators may mark approved Marriage reservations as paid.');
assertMarriageValidation(isAllowedMarriageReservationTransition('Paid', 'Completed', true), 'Administrators may complete paid Marriage reservations.');
assertMarriageValidation(isAllowedMarriageReservationTransition('Paid', 'Cancelled', true), 'Administrators may cancel paid Marriage reservations.');
assertMarriageValidation(isAllowedMarriageReservationTransition('Under Review', 'Cancelled', false), 'Parishioners may cancel reservations under review.');
assertMarriageValidation(!isAllowedMarriageReservationTransition('Under Review', 'Approved', true), 'Marriage reservations cannot be manually approved outside server-side revalidation.');
assertMarriageValidation(!isAllowedMarriageReservationTransition('Under Review', 'Rejected', true), 'Marriage reservations cannot be manually rejected through routine status controls.');
assertMarriageValidation(!isAllowedMarriageReservationTransition('Approved', 'Completed', true), 'Administrators cannot bypass payment before completion.');
assertMarriageValidation(!isAllowedMarriageReservationTransition('Completed', 'Cancelled', true), 'Completed Marriage reservations are terminal.');

$previousAppEnv = getenv('APP_ENV');
$previousTestMode = getenv('MARRIAGE_AUTO_APPROVAL_TEST_MODE');
putenv('APP_ENV=development');
putenv('MARRIAGE_AUTO_APPROVAL_TEST_MODE=true');
$_SERVER['HTTP_HOST'] = 'localhost:8000';
$_SERVER['REMOTE_ADDR'] = '127.0.0.1';
assertMarriageValidation(marriageAutoApprovalTestModeEnabled(), 'Synthetic test mode is enabled only on a localhost development request.');
$_SERVER['REMOTE_ADDR'] = '192.0.2.10';
assertMarriageValidation(!marriageAutoApprovalTestModeEnabled(), 'Synthetic test mode rejects non-loopback clients.');
if ($previousAppEnv === false) {
    putenv('APP_ENV');
} else {
    putenv('APP_ENV=' . $previousAppEnv);
}
if ($previousTestMode === false) {
    putenv('MARRIAGE_AUTO_APPROVAL_TEST_MODE');
} else {
    putenv('MARRIAGE_AUTO_APPROVAL_TEST_MODE=' . $previousTestMode);
}

echo "Synthetic Marriage OCR/evidence and approval-gate tests passed; no Azure OCR or official authenticity verification was performed.\n";
