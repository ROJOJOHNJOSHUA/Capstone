<?php

require_once __DIR__ . '/../../config/init.php';
require_once __DIR__ . '/../../utils/response.php';
require_once __DIR__ . '/../../middleware/auth.php';
require_once __DIR__ . '/../../utils/birth_certificate_ocr.php';
require_once __DIR__ . '/../../utils/azure_document_intelligence.php';
require_once __DIR__ . '/../../utils/documents.php';
require_once __DIR__ . '/../../utils/marriage_reservation_validation.php';
require_once __DIR__ . '/../../utils/mass_intention_receipts.php';
require_once __DIR__ . '/../../utils/private_mass_id_validation.php';

header('Cache-Control: no-store, private');

function logPrivateMassIdValidationDiagnostics(array $validation): void
{
    $diagnostics = is_array($validation['diagnostics'] ?? null) ? $validation['diagnostics'] : [];
    error_log('[PrivateMassID] OCR validation ' . json_encode([
        'status' => (string) ($validation['status'] ?? 'REUPLOAD REQUIRED'),
        'model' => (string) ($diagnostics['model'] ?? 'unknown'),
        'fields_available' => is_array($diagnostics['fields_available'] ?? null)
            ? $diagnostics['fields_available']
            : [],
        'confidence' => is_array($diagnostics['confidence'] ?? null)
            ? $diagnostics['confidence']
            : [],
        'labels_detected' => is_array($diagnostics['labels_detected'] ?? null)
            ? $diagnostics['labels_detected']
            : [],
        'name_comparison' => is_array($diagnostics['name_comparison'] ?? null)
            ? $diagnostics['name_comparison']
            : [],
        'labeled_fields_detected' => is_array($diagnostics['labeled_fields_detected'] ?? null)
            ? $diagnostics['labeled_fields_detected']
            : [],
        'reason' => (string) ($diagnostics['reason'] ?? 'unknown'),
        'primary_model' => (string) ($diagnostics['primary_model'] ?? ''),
        'primary_fields_available' => is_array($diagnostics['primary_fields_available'] ?? null)
            ? $diagnostics['primary_fields_available']
            : [],
        'primary_confidence' => is_array($diagnostics['primary_confidence'] ?? null)
            ? $diagnostics['primary_confidence']
            : [],
        'primary_labels_detected' => is_array($diagnostics['primary_labels_detected'] ?? null)
            ? $diagnostics['primary_labels_detected']
            : [],
        'primary_name_comparison' => is_array($diagnostics['primary_name_comparison'] ?? null)
            ? $diagnostics['primary_name_comparison']
            : [],
        'primary_labeled_fields_detected' => is_array($diagnostics['primary_labeled_fields_detected'] ?? null)
            ? $diagnostics['primary_labeled_fields_detected']
            : [],
        'fallback_used' => (bool) ($diagnostics['fallback_used'] ?? false),
        'fallback_reason' => (string) ($diagnostics['fallback_reason'] ?? ''),
    ], JSON_UNESCAPED_SLASHES));
}

$auth = requireUser();
$db = null;
$method = strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? ''));
if (!in_array($method, ['POST', 'GET'], true)) {
    header('Allow: POST, GET, OPTIONS');
    errorResponse('Only POST and GET are allowed.', 405);
}

$origin = (string) ($_SERVER['HTTP_ORIGIN'] ?? '');
$allowedRequestOrigins = $allowedOrigins ?? [];
if (!isAzureOcrRequestVerified(
    $method,
    $origin,
    $allowedRequestOrigins,
    (string) ($_SERVER['HTTP_X_REQUESTED_WITH'] ?? ''),
    (string) ($_SERVER['HTTP_SEC_FETCH_SITE'] ?? '')
)) {
    errorResponse('The request could not be verified. Reload the page and try again.', 403);
}

$provider = strtolower(trim((string) (getenv('OCR_PROVIDER') ?: '')));
$enabled = filter_var(
    getenv('AZURE_DOCUMENT_INTELLIGENCE_ENABLED') ?: 'false',
    FILTER_VALIDATE_BOOLEAN
);
if ($provider !== 'azure' || !$enabled) {
    errorResponse('Azure Document Intelligence OCR is not enabled. You can enter the information manually.', 503);
}

$endpoint = trim((string) (getenv('AZURE_DOCUMENT_INTELLIGENCE_ENDPOINT') ?: ''));
$endpointParts = azureDocumentEndpointParts($endpoint);
$apiKey = trim((string) (getenv('AZURE_DOCUMENT_INTELLIGENCE_KEY') ?: ''));
$model = trim((string) (getenv('AZURE_DOCUMENT_INTELLIGENCE_MODEL') ?: 'prebuilt-layout'));
$apiVersion = trim((string) (getenv('AZURE_DOCUMENT_INTELLIGENCE_API_VERSION') ?: '2024-11-30'));
$timeout = filter_var(
    getenv('AZURE_DOCUMENT_INTELLIGENCE_TIMEOUT') ?: '120',
    FILTER_VALIDATE_INT
);
if ($apiKey === '') {
    errorResponse('Azure Document Intelligence is not configured yet. Enter the key privately in server/.env.local or use manual entry.', 503);
}
if ($endpointParts === null) {
    errorResponse('The Azure Document Intelligence endpoint configuration is invalid.', 503);
}
if (!preg_match('/^[a-zA-Z0-9][a-zA-Z0-9._~-]{1,63}$/', $model)) {
    errorResponse('The Azure Document Intelligence model configuration is invalid.', 503);
}
if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $apiVersion)) {
    errorResponse('The Azure Document Intelligence API version configuration is invalid.', 503);
}
if ($timeout === false || $timeout < 1 || $timeout > 300) {
    errorResponse('The Azure Document Intelligence timeout configuration is invalid.', 503);
}
if (!function_exists('curl_init')) {
    errorResponse('PHP cURL is unavailable. You can enter the information manually.', 503);
}

$_SESSION['azure_ocr_operations'] = is_array($_SESSION['azure_ocr_operations'] ?? null)
    ? $_SESSION['azure_ocr_operations']
    : [];

if ($method === 'GET') {
    $operationId = strtolower(trim((string) ($_GET['operation_id'] ?? '')));
    if (!preg_match('/^[a-f0-9-]{36}$/', $operationId)) {
        errorResponse('The Azure analysis request is invalid. Retry extraction or enter the information manually.', 422);
    }

    $operation = $_SESSION['azure_ocr_operations'][$operationId] ?? null;
    if (!is_array($operation)) {
        errorResponse('The Azure analysis request expired or is no longer available. Retry extraction or enter the information manually.', 410);
    }
    if ((int) ($operation['user_id'] ?? 0) !== (int) $auth['user_id']) {
        errorResponse('The Azure analysis request could not be verified.', 403);
    }
    $operationModel = (string) ($operation['model'] ?? $model);
    if (!preg_match('/^[a-zA-Z0-9][a-zA-Z0-9._~-]{1,63}$/', $operationModel)) {
        unset($_SESSION['azure_ocr_operations'][$operationId]);
        errorResponse('The Azure analysis request is invalid. Retry extraction or enter the information manually.', 422);
    }

    $elapsedSeconds = microtime(true) - (float) ($operation['started_at'] ?? 0);
    if ($elapsedSeconds >= $timeout) {
        unset($_SESSION['azure_ocr_operations'][$operationId]);
        errorResponse('Azure Document Intelligence analysis timed out. Retry once or enter the information manually.', 504);
    }

    $resultId = validateAzureDocumentOperationLocation(
        (string) ($operation['operation_location'] ?? ''),
        $endpoint,
        $operationModel,
        $apiVersion
    );
    if ($resultId === null) {
        unset($_SESSION['azure_ocr_operations'][$operationId]);
        errorResponse('Azure returned an invalid analysis operation URL. Retry or enter the information manually.', 502);
    }

    $remainingSeconds = max(1, (int) ceil($timeout - $elapsedSeconds));
    $pollResponse = azureDocumentHttpRequest(
        (string) $operation['operation_location'],
        'GET',
        $apiKey,
        null,
        min(20, $remainingSeconds)
    );
    if ($pollResponse['error'] !== null) {
        if ($pollResponse['too_large']) {
            unset($_SESSION['azure_ocr_operations'][$operationId]);
            errorResponse('Azure returned an unexpectedly large analysis response.', 502);
        }
        errorResponse(
            $pollResponse['error'] === 'timeout'
                ? 'Azure status polling timed out. The same analysis can be retried without resubmitting the document.'
                : 'Could not retrieve the Azure analysis status. Retry polling or enter the information manually.',
            $pollResponse['error'] === 'timeout' ? 504 : 503
        );
    }

    $retryAfter = azureDocumentRetryAfter($pollResponse['headers']);
    $pollStatus = (int) $pollResponse['status'];
    if ($pollStatus === 429) {
        errorResponse(
            'Azure rate limited the status check. Polling will resume after the indicated delay.',
            429,
            ['retryAfter' => $retryAfter]
        );
    }
    if ($pollStatus >= 500) {
        errorResponse('Azure status polling is temporarily unavailable. The same analysis can be polled again.', 503);
    }
    if ($pollStatus < 200 || $pollStatus >= 300) {
        unset($_SESSION['azure_ocr_operations'][$operationId]);
        errorResponse(
            azureDocumentSafeErrorMessage(
                $pollStatus,
                is_array(json_decode($pollResponse['body'], true))
                    ? (string) (json_decode($pollResponse['body'], true)['error']['code'] ?? '')
                    : null
            ),
            $pollStatus === 401 || $pollStatus === 403 ? 502 : 422
        );
    }

    $providerResponse = json_decode($pollResponse['body'], true);
    if (!is_array($providerResponse)) {
        unset($_SESSION['azure_ocr_operations'][$operationId]);
        errorResponse('Azure returned an invalid analysis status response.', 502);
    }

    $status = strtolower((string) ($providerResponse['status'] ?? ''));
    if (in_array($status, ['notstarted', 'running'], true)) {
        successResponse([
            'status' => 'running',
            'retryAfter' => $retryAfter,
            'httpStatus' => $pollStatus,
        ], 'Azure is analyzing the document.');
    }
    if ($status === 'failed') {
        unset($_SESSION['azure_ocr_operations'][$operationId]);
        $providerCode = (string) ($providerResponse['error']['code'] ?? '');
        errorResponse(
            azureDocumentSafeErrorMessage(422, $providerCode),
            422
        );
    }
    if ($status !== 'succeeded' || !is_array($providerResponse['analyzeResult'] ?? null)) {
        unset($_SESSION['azure_ocr_operations'][$operationId]);
        errorResponse('Azure completed without a usable analysis result. Retry or enter the information manually.', 502);
    }

    $analyzeResult = $providerResponse['analyzeResult'];
    $marriageValidation = null;
    $receiptValidation = null;
    $privateMassIdValidation = null;
    if (($operation['document_purpose'] ?? '') === 'marriage_requirement') {
        $marriageValidation = validateMarriageDocumentAnalysis(
            (string) ($operation['document_type'] ?? ''),
            $analyzeResult,
            is_array($operation['bride_name'] ?? null) ? $operation['bride_name'] : null,
            is_array($operation['groom_name'] ?? null) ? $operation['groom_name'] : null
        );
        storeMarriageDocumentValidationEvidence(
            (string) ($operation['validation_stage_id'] ?? ''),
            (int) $auth['user_id'],
            (string) ($operation['document_type'] ?? ''),
            (string) ($operation['file_hash'] ?? ''),
            (string) ($operation['identity_hash'] ?? ''),
            $marriageValidation,
            (int) ($operation['validation_reservation_id'] ?? 0)
        );
    } elseif (($operation['document_purpose'] ?? '') === 'mass_intention_receipt') {
        require_once __DIR__ . '/../../config/database.php';
        $db = getDB();
        $receiptValidation = massIntentionReceiptValidateAnalysis(
            $analyzeResult,
            massIntentionReceiptPolicy()
        );
        $normalizedReference = massIntentionReceiptNormalizeReference(
            (string) ($receiptValidation['transaction_reference'] ?? '')
        );
        $referenceHash = $normalizedReference !== '' ? hash('sha256', $normalizedReference) : '';
        $duplicateReceipt = massIntentionReceiptDuplicateExists(
            $db,
            (string) ($operation['file_hash'] ?? ''),
            $referenceHash
        );
        $receiptValidation = massIntentionReceiptValidateAnalysis(
            $analyzeResult,
            massIntentionReceiptPolicy(),
            $duplicateReceipt
        );
        storeMassIntentionReceiptEvidence(
            (string) ($operation['validation_stage_id'] ?? ''),
            (int) $auth['user_id'],
            (string) ($operation['file_hash'] ?? ''),
            $receiptValidation
        );
    } elseif (($operation['document_purpose'] ?? '') === 'private_mass_id') {
        require_once __DIR__ . '/../../config/database.php';
        $db = getDB();
        $profileStmt = $db->prepare('SELECT fullname FROM users WHERE id = ? LIMIT 1');
        $profileStmt->execute([(int) $auth['user_id']]);
        $registeredName = trim((string) ($profileStmt->fetchColumn() ?: ''));
        $identityHash = privateMassIdIdentityHash($registeredName);
        $stageId = (string) ($operation['validation_stage_id'] ?? '');
        $operationModel = (string) ($operation['model'] ?? 'prebuilt-idDocument');
        if (
            $registeredName === ''
            || !hash_equals((string) ($operation['identity_hash'] ?? ''), $identityHash)
        ) {
            $privateMassIdValidation = privateMassIdValidationResult(
                'REUPLOAD REQUIRED',
                $operationModel,
                [],
                [],
                'registered_identity_changed_or_missing'
            );
        } else {
            $privateMassIdValidation = privateMassIdValidateAnalysis($analyzeResult, $registeredName, $operationModel);
        }

        $primaryReason = (string) ($privateMassIdValidation['diagnostics']['reason'] ?? '');
        $primaryDiagnostics = is_array($privateMassIdValidation['diagnostics'] ?? null)
            ? $privateMassIdValidation['diagnostics']
            : [];
        $fallbackLocation = trim((string) ($operation['fallback_operation_location'] ?? ''));
        if (
            $registeredName !== ''
            && hash_equals((string) ($operation['identity_hash'] ?? ''), $identityHash)
            && privateMassIdShouldUseLayoutFallback($privateMassIdValidation)
        ) {
            $fallbackModel = (string) ($operation['fallback_model'] ?? 'prebuilt-layout');
            $fallbackResultId = $fallbackLocation !== ''
                ? validateAzureDocumentOperationLocation($fallbackLocation, $endpoint, $fallbackModel, $apiVersion)
                : null;
            if ($fallbackResultId === null) {
                $privateMassIdValidation['diagnostics']['fallback_used'] = false;
                $privateMassIdValidation['diagnostics']['fallback_reason'] = 'layout_fallback_unavailable';
            } else {
                $fallbackResponse = azureDocumentHttpRequest(
                    $fallbackLocation,
                    'GET',
                    $apiKey,
                    null,
                    min(20, max(1, (int) ceil($timeout - $elapsedSeconds)))
                );
                if ($fallbackResponse['error'] !== null) {
                    if ($fallbackResponse['too_large']) {
                        unset($_SESSION['azure_ocr_operations'][$operationId]);
                        errorResponse('Azure returned an unexpectedly large fallback analysis response.', 502);
                    }
                    errorResponse(
                        $fallbackResponse['error'] === 'timeout'
                            ? 'Azure fallback status polling timed out. The same analysis can be polled again.'
                            : 'Could not retrieve the Azure fallback analysis status. Retry polling.',
                        $fallbackResponse['error'] === 'timeout' ? 504 : 503
                    );
                }

                $fallbackRetryAfter = azureDocumentRetryAfter($fallbackResponse['headers']);
                $fallbackStatusCode = (int) $fallbackResponse['status'];
                if ($fallbackStatusCode === 429) {
                    errorResponse(
                        'Azure rate limited the fallback status check. Polling will resume after the indicated delay.',
                        429,
                        ['retryAfter' => $fallbackRetryAfter]
                    );
                }
                if ($fallbackStatusCode >= 500) {
                    errorResponse('Azure fallback status polling is temporarily unavailable. Retry polling.', 503);
                }
                if ($fallbackStatusCode < 200 || $fallbackStatusCode >= 300) {
                    $privateMassIdValidation['diagnostics']['fallback_used'] = false;
                    $privateMassIdValidation['diagnostics']['fallback_reason'] = 'layout_fallback_unavailable';
                } else {
                    $fallbackProviderResponse = json_decode($fallbackResponse['body'], true);
                    $fallbackAnalysisStatus = is_array($fallbackProviderResponse)
                        ? strtolower((string) ($fallbackProviderResponse['status'] ?? ''))
                        : '';
                    if (in_array($fallbackAnalysisStatus, ['notstarted', 'running'], true)) {
                        successResponse([
                            'status' => 'running',
                            'retryAfter' => $fallbackRetryAfter,
                            'httpStatus' => $fallbackStatusCode,
                        ], 'The layout fallback is analyzing the ID name fields.');
                    }
                    if (
                        $fallbackAnalysisStatus === 'succeeded'
                        && is_array($fallbackProviderResponse['analyzeResult'] ?? null)
                    ) {
                        $privateMassIdValidation = privateMassIdValidateAnalysis(
                            $fallbackProviderResponse['analyzeResult'],
                            $registeredName,
                            $fallbackModel
                        );
                        if (!privateMassIdHasLabeledNameEvidence($privateMassIdValidation)) {
                            $privateMassIdValidation['status'] = 'REUPLOAD REQUIRED';
                            $privateMassIdValidation['diagnostics']['reason'] = 'layout_labeled_name_fields_missing';
                        }
                        $privateMassIdValidation['diagnostics']['primary_fields_available'] =
                            $primaryDiagnostics['fields_available'] ?? [];
                        $privateMassIdValidation['diagnostics']['primary_confidence'] =
                            $primaryDiagnostics['confidence'] ?? [];
                        $privateMassIdValidation['diagnostics']['primary_labels_detected'] =
                            $primaryDiagnostics['labels_detected'] ?? [];
                        $privateMassIdValidation['diagnostics']['primary_name_comparison'] =
                            $primaryDiagnostics['name_comparison'] ?? [];
                        $privateMassIdValidation['diagnostics']['primary_labeled_fields_detected'] =
                            $primaryDiagnostics['labeled_fields_detected'] ?? [];
                        $privateMassIdValidation['diagnostics']['primary_model'] = $operationModel;
                        $privateMassIdValidation['diagnostics']['primary_reason'] = $primaryReason;
                        $privateMassIdValidation['diagnostics']['fallback_used'] = true;
                        $privateMassIdValidation['diagnostics']['fallback_reason'] = $primaryReason === 'name_mismatch'
                            ? 'layout_rechecked_primary_name_mismatch'
                            : 'primary_name_incomplete';
                    } else {
                        $privateMassIdValidation['diagnostics']['fallback_used'] = false;
                        $privateMassIdValidation['diagnostics']['fallback_reason'] = 'layout_analysis_failed';
                    }
                }
            }
        }
        logPrivateMassIdValidationDiagnostics($privateMassIdValidation);
        storePrivateMassIdEvidence(
            $stageId,
            (int) $auth['user_id'],
            (string) ($operation['file_hash'] ?? ''),
            $identityHash,
            (string) ($privateMassIdValidation['status'] ?? 'REUPLOAD REQUIRED')
        );
    }
    $deleteResponse = azureDocumentHttpRequest(
        (string) $operation['operation_location'],
        'DELETE',
        $apiKey,
        null,
        10,
        1024 * 1024
    );
    $deleteRequested = $deleteResponse['error'] === null
        && in_array((int) $deleteResponse['status'], [200, 202, 204], true);
    $fallbackDeleteRequested = null;
    $fallbackLocation = trim((string) ($operation['fallback_operation_location'] ?? ''));
    if ($fallbackLocation !== '') {
        $fallbackDeleteResponse = azureDocumentHttpRequest(
            $fallbackLocation,
            'DELETE',
            $apiKey,
            null,
            10,
            1024 * 1024
        );
        $fallbackDeleteRequested = $fallbackDeleteResponse['error'] === null
            && in_array((int) $fallbackDeleteResponse['status'], [200, 202, 204], true);
    }
    $processingDurationMs = max(0, (int) round((microtime(true) - (float) $operation['started_at']) * 1000));
    $debugAllowed = isAzureOcrDebugAllowed($auth, $origin, $allowedRequestOrigins)
        && !empty($operation['debug_requested']);
    unset($_SESSION['azure_ocr_operations'][$operationId]);

    $responseData = [
        'status' => 'succeeded',
        'processingDurationMs' => $processingDurationMs,
        'httpStatus' => $pollStatus,
        'submissionHttpStatus' => (int) ($operation['submission_http_status'] ?? 202),
        'debugAllowed' => $debugAllowed,
        'deleteRequested' => $deleteRequested,
    ];
    if (($operation['document_purpose'] ?? '') === 'private_mass_id') {
        $responseData['fallbackDeleteRequested'] = $fallbackDeleteRequested;
        $responseData['privateMassIdValidation'] = [
            'status' => (string) ($privateMassIdValidation['status'] ?? 'REUPLOAD REQUIRED'),
            'message' => match ((string) ($privateMassIdValidation['status'] ?? '')) {
                'PASS' => 'ID verification successful. The name on your uploaded ID matches your registered name.',
                'FAILED' => 'ID verification failed. The name on your uploaded ID does not match your registered name. Please upload your own valid ID.',
                default => 'Unable to read your uploaded ID. Please upload a clearer image or document.',
            },
            'diagnostics' => is_array($privateMassIdValidation['diagnostics'] ?? null)
                ? $privateMassIdValidation['diagnostics']
                : [],
        ];
    } elseif (($operation['document_purpose'] ?? '') === 'mass_intention_receipt') {
        $responseData['receiptValidation'] = $receiptValidation;
    } else {
        $responseData['analysis'] = $analyzeResult;
        $responseData['marriageValidation'] = $marriageValidation;
    }
    successResponse($responseData, 'Azure Document Intelligence analysis completed.');
}

if (($_POST['azure_ocr_consent'] ?? '') !== '1') {
    errorResponse('Confirm Microsoft Azure Document Intelligence processing before requesting extraction.', 422);
}

$documentPurpose = strtolower(trim((string) ($_POST['document_purpose'] ?? 'birth_certificate')));
$documentType = strtolower(trim((string) ($_POST['document_type'] ?? '')));
if (!in_array($documentPurpose, ['birth_certificate', 'marriage_requirement', 'mass_intention_receipt', 'private_mass_id'], true)) {
    errorResponse('The requested document check is invalid.', 422);
}
$marriageRequirementTypes = getDocumentTypesForService('Marriage');
if ($documentPurpose === 'marriage_requirement' && !in_array($documentType, $marriageRequirementTypes, true)) {
    errorResponse('The marriage document type is not supported for OCR verification.', 422);
}
if ($documentPurpose === 'mass_intention_receipt' && $documentType !== 'payment_receipt') {
    errorResponse('The Mass Intention document type is not supported for OCR verification.', 422);
}
if ($documentPurpose === 'private_mass_id' && $documentType !== 'valid_id') {
    errorResponse('The Private Mass document type is not supported for ID verification.', 422);
}

$validationStageId = '';
$validationReservationId = (int) ($_POST['validation_reservation_id'] ?? 0);
$validationReservationDocumentId = (int) ($_POST['validation_reservation_document_id'] ?? 0);
$brideName = null;
$groomName = null;
$identityHash = '';
if ($documentPurpose === 'marriage_requirement') {
    $validationStageId = strtolower(trim((string) ($_POST['validation_stage_id'] ?? '')));
    if (!preg_match('/^[a-f0-9-]{36}$/', $validationStageId)) {
        errorResponse('The Marriage validation session is invalid. Reload the reservation form and retry.', 422);
    }
    $brideName = json_decode((string) ($_POST['bride_name'] ?? ''), true);
    $groomName = json_decode((string) ($_POST['groom_name'] ?? ''), true);
    $normalizePerson = static function ($person): ?array {
        if (!is_array($person)) {
            return null;
        }
        $normalized = [];
        foreach (['firstName', 'middleName', 'lastName', 'suffix', 'dateOfBirth'] as $field) {
            $value = $person[$field] ?? '';
            if (!is_scalar($value)) {
                return null;
            }
            $normalized[$field] = substr(trim((string) $value), 0, 100);
        }
        return $normalized;
    };
    $brideName = $normalizePerson($brideName);
    $groomName = $normalizePerson($groomName);
    if ($validationReservationId > 0 || $validationReservationDocumentId > 0) {
        if (
            ($auth['role'] ?? '') !== 'admin'
            || $validationReservationId <= 0
            || $validationReservationDocumentId <= 0
        ) {
            errorResponse('Only administrators can revalidate documents for an existing Marriage reservation.', 403);
        }
        require_once __DIR__ . '/../../config/database.php';
        $db = getDB();
        $reservationStmt = $db->prepare(
            'SELECT r.id, r.service_type, r.status, r.service_details, rd.document_type
             FROM reservations r
             JOIN reservation_documents rd ON rd.reservation_id = r.id
             WHERE r.id = ? AND rd.id = ?
             LIMIT 1'
        );
        $reservationStmt->execute([$validationReservationId, $validationReservationDocumentId]);
        $reservationDocument = $reservationStmt->fetch(PDO::FETCH_ASSOC);
        if (
            !$reservationDocument
            || $reservationDocument['service_type'] !== 'Marriage'
            || !in_array($reservationDocument['status'], ['Pending', 'Under Review'], true)
            || (string) $reservationDocument['document_type'] !== $documentType
        ) {
            errorResponse('The selected document is not eligible for Marriage revalidation.', 409);
        }
        $savedDetails = json_decode((string) ($reservationDocument['service_details'] ?? ''), true);
        if (!is_array($savedDetails)) {
            errorResponse('The saved Marriage details cannot be revalidated.', 422);
        }
        $brideName = $normalizePerson([
            'firstName' => $savedDetails['bride_first_name'] ?? '',
            'middleName' => $savedDetails['bride_middle_name'] ?? '',
            'lastName' => $savedDetails['bride_last_name'] ?? '',
            'suffix' => $savedDetails['bride_suffix'] ?? '',
            'dateOfBirth' => $savedDetails['bride_birthdate'] ?? '',
        ]);
        $groomName = $normalizePerson([
            'firstName' => $savedDetails['groom_first_name'] ?? '',
            'middleName' => $savedDetails['groom_middle_name'] ?? '',
            'lastName' => $savedDetails['groom_last_name'] ?? '',
            'suffix' => $savedDetails['groom_suffix'] ?? '',
            'dateOfBirth' => $savedDetails['groom_birthdate'] ?? '',
        ]);
        if ($brideName === null || $groomName === null) {
            errorResponse('The saved Bride and Groom identity details are incomplete.', 422);
        }
    } elseif ($validationReservationId !== 0 || $validationReservationDocumentId !== 0) {
        errorResponse('The Marriage revalidation target is invalid.', 422);
    }
    $identityHash = marriageValidationIdentityHash($documentType, $brideName, $groomName);
} elseif ($documentPurpose === 'mass_intention_receipt') {
    $validationStageId = strtolower(trim((string) ($_POST['validation_stage_id'] ?? '')));
    if (!preg_match('/^[a-f0-9-]{36}$/', $validationStageId)) {
        errorResponse('The Mass Intention receipt validation session is invalid. Reload the reservation form and retry.', 422);
    }
} elseif ($documentPurpose === 'private_mass_id') {
    $validationStageId = strtolower(trim((string) ($_POST['validation_stage_id'] ?? '')));
    if (!preg_match('/^[a-f0-9-]{36}$/', $validationStageId)) {
        errorResponse('The Private Mass ID validation session is invalid. Reload the reservation form and retry.', 422);
    }
    require_once __DIR__ . '/../../config/database.php';
    $db = getDB();
    $profileStmt = $db->prepare('SELECT fullname FROM users WHERE id = ? LIMIT 1');
    $profileStmt->execute([(int) $auth['user_id']]);
    $registeredName = trim((string) ($profileStmt->fetchColumn() ?: ''));
    if ($registeredName === '') {
        errorResponse('Your registered account name is required for ID verification.', 422);
    }
    $identityHash = privateMassIdIdentityHash($registeredName);
}

$submissionId = strtolower(trim((string) ($_POST['submission_id'] ?? '')));
if (!preg_match('/^[a-f0-9-]{36}$/', $submissionId)) {
    errorResponse('The extraction request could not be verified. Retry the extraction button.', 422);
}

foreach ($_SESSION['azure_ocr_operations'] as $knownId => $knownOperation) {
    if (
        !is_array($knownOperation)
        || (microtime(true) - (float) ($knownOperation['started_at'] ?? 0)) > $timeout + 60
    ) {
        unset($_SESSION['azure_ocr_operations'][$knownId]);
    }
}
if (isset($_SESSION['azure_ocr_operations'][$submissionId])) {
    successResponse([
        'operationId' => $submissionId,
        'status' => 'running',
        'retryAfter' => 1,
        'httpStatus' => 202,
    ], 'The existing Azure analysis request is still in progress.', 202);
}

if (!class_exists('finfo')) {
    errorResponse('The server cannot validate document types because PHP fileinfo is unavailable.', 503);
}
if (!isset($_FILES['document']) || !is_array($_FILES['document'])) {
    errorResponse('Choose a document to analyze.', 422);
}

$file = $_FILES['document'];
$uploadError = (int) ($file['error'] ?? UPLOAD_ERR_NO_FILE);
if ($uploadError !== UPLOAD_ERR_OK) {
    $status = in_array($uploadError, [UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE], true) ? 413 : 422;
    errorResponse(
        $status === 413 ? 'The file exceeds the server upload limit.' : 'The document could not be uploaded.',
        $status
    );
}

$temporaryPath = (string) ($file['tmp_name'] ?? '');
if ($temporaryPath === '' || !is_uploaded_file($temporaryPath)) {
    errorResponse('The uploaded document is invalid.', 422);
}
$fileSize = filesize($temporaryPath);
if ($fileSize === false || $fileSize <= 0 || $fileSize > 5 * 1024 * 1024) {
    errorResponse('Documents must be no larger than 5 MB.', 413);
}

$extension = strtolower(pathinfo((string) ($file['name'] ?? ''), PATHINFO_EXTENSION));
$finfo = new finfo(FILEINFO_MIME_TYPE);
$mimeType = $finfo->file($temporaryPath);
$allowedExtensions = [
    'jpg' => 'image/jpeg',
    'jpeg' => 'image/jpeg',
    'png' => 'image/png',
    'pdf' => 'application/pdf',
];
if (
    !is_string($mimeType)
    || !isset($allowedExtensions[$extension])
    || $allowedExtensions[$extension] !== $mimeType
) {
    errorResponse('Only matching JPG, JPEG, PNG, and PDF documents are supported.', 422);
}
if ($mimeType === 'application/pdf') {
    $pdfContents = file_get_contents($temporaryPath);
    if (!is_string($pdfContents) || substr($pdfContents, 0, 5) !== '%PDF-') {
        errorResponse('The uploaded PDF is invalid.', 422);
    }
    $pageCount = countBirthCertificatePdfPages($pdfContents);
    if ($pageCount === null) {
        errorResponse('The PDF page count could not be verified. Upload a standard PDF or an image instead.', 422);
    }
    if ($pageCount > 10) {
        errorResponse('PDF documents may contain at most 10 pages.', 422);
    }
} elseif (getimagesize($temporaryPath) === false) {
    errorResponse('The uploaded image is invalid.', 422);
}

$rateLimitAllowed = $documentPurpose === 'marriage_requirement'
    ? consumeAzureMarriageRequirementOcrRateLimit((int) $auth['user_id'])
    : ($documentPurpose === 'mass_intention_receipt'
        ? consumeAzureMassIntentionReceiptOcrRateLimit((int) $auth['user_id'])
        : ($documentPurpose === 'private_mass_id'
            ? consumeAzurePrivateMassIdOcrRateLimit((int) $auth['user_id'])
            : consumeAzureBirthCertificateOcrRateLimit((int) $auth['user_id'])));
if ($rateLimitAllowed === null) {
    errorResponse('The server could not check the Azure OCR rate limit. Retry later.', 503);
}
if (!$rateLimitAllowed) {
    errorResponse('The Azure OCR limit was reached. Wait 15 minutes or review this document manually.', 429);
}

$documentBytes = file_get_contents($temporaryPath);
if (!is_string($documentBytes) || $documentBytes === '') {
    errorResponse('The uploaded document could not be read.', 422);
}
$fileHash = hash('sha256', $documentBytes);
$analysisModel = $documentPurpose === 'private_mass_id'
    ? trim((string) (getenv('AZURE_DOCUMENT_INTELLIGENCE_ID_MODEL') ?: 'prebuilt-idDocument'))
    : $model;
if (!preg_match('/^[a-zA-Z0-9][a-zA-Z0-9._~-]{1,63}$/', $analysisModel)) {
    errorResponse('The Azure Document Intelligence model configuration is invalid.', 503);
}

// Leave locale unset so Azure can detect English, Filipino, and mixed-language text.
$queryParameters = ['api-version' => $apiVersion];
if ($documentPurpose !== 'private_mass_id') {
    $queryParameters['features'] = 'keyValuePairs';
}
$query = http_build_query($queryParameters);
$analyzeUrl = rtrim($endpoint, '/')
    . '/documentintelligence/documentModels/'
    . rawurlencode($analysisModel)
    . ':analyze?'
    . $query;
$submissionResponse = azureDocumentHttpRequest(
    $analyzeUrl,
    'POST',
    $apiKey,
    $documentBytes,
    30
);
if ($submissionResponse['error'] !== null) {
    if ($submissionResponse['too_large']) {
        errorResponse('Azure returned an unexpectedly large submission response.', 502);
    }
    errorResponse(
        $submissionResponse['error'] === 'timeout'
            ? 'The Azure submission request timed out. Retry or enter the information manually.'
            : 'Could not connect to Azure Document Intelligence. Check the endpoint, network, and PHP cURL configuration.',
        $submissionResponse['error'] === 'timeout' ? 504 : 503
    );
}

$submissionStatus = (int) $submissionResponse['status'];
if ($submissionStatus !== 202) {
    $errorData = json_decode($submissionResponse['body'], true);
    $providerCode = is_array($errorData) ? (string) ($errorData['error']['code'] ?? '') : '';
    errorResponse(
        azureDocumentSafeErrorMessage($submissionStatus, $providerCode),
        in_array($submissionStatus, [400, 413, 415, 422], true) ? 422
            : ($submissionStatus === 429 ? 429
                : ($submissionStatus === 401 || $submissionStatus === 403 ? 502
                    : ($submissionStatus >= 500 ? 503 : 502)))
    );
}

$operationLocation = (string) ($submissionResponse['headers']['operation-location'] ?? '');
if (validateAzureDocumentOperationLocation($operationLocation, $endpoint, $analysisModel, $apiVersion) === null) {
    errorResponse('Azure accepted the request but returned an invalid operation URL.', 502);
}

$fallbackModel = '';
$fallbackOperationLocation = '';
$fallbackSubmissionStatus = 0;
if ($documentPurpose === 'private_mass_id') {
    $fallbackModel = 'prebuilt-layout';
    $fallbackQuery = http_build_query([
        'api-version' => $apiVersion,
        'features' => 'keyValuePairs',
    ]);
    $fallbackUrl = rtrim($endpoint, '/')
        . '/documentintelligence/documentModels/'
        . rawurlencode($fallbackModel)
        . ':analyze?'
        . $fallbackQuery;
    $fallbackSubmissionResponse = azureDocumentHttpRequest(
        $fallbackUrl,
        'POST',
        $apiKey,
        $documentBytes,
        30
    );
    if ($fallbackSubmissionResponse['error'] === null && (int) $fallbackSubmissionResponse['status'] === 202) {
        $candidateFallbackLocation = (string) ($fallbackSubmissionResponse['headers']['operation-location'] ?? '');
        if (validateAzureDocumentOperationLocation($candidateFallbackLocation, $endpoint, $fallbackModel, $apiVersion) !== null) {
            $fallbackOperationLocation = $candidateFallbackLocation;
            $fallbackSubmissionStatus = (int) $fallbackSubmissionResponse['status'];
        } else {
            error_log('[PrivateMassID] layout fallback returned an invalid operation location');
        }
    } else {
        $fallbackSubmissionStatus = (int) ($fallbackSubmissionResponse['status'] ?? 0);
        $fallbackSubmissionError = (string) ($fallbackSubmissionResponse['error'] ?? '');
        error_log(
            '[PrivateMassID] layout fallback submission unavailable; http_status='
            . $fallbackSubmissionStatus
            . '; transport_error='
            . $fallbackSubmissionError
        );
    }
}
unset($documentBytes);

$startedAt = microtime(true);
$_SESSION['azure_ocr_operations'][$submissionId] = [
    'operation_location' => $operationLocation,
    'started_at' => $startedAt,
    'user_id' => (int) $auth['user_id'],
    'debug_requested' => ($_POST['debug_requested'] ?? '') === '1',
    'submission_http_status' => $submissionStatus,
    'document_purpose' => $documentPurpose,
    'document_type' => $documentType,
    'model' => $analysisModel,
    'validation_stage_id' => $validationStageId,
    'file_hash' => $fileHash,
    'identity_hash' => $identityHash,
    'bride_name' => $brideName,
    'groom_name' => $groomName,
    'validation_reservation_id' => $validationReservationId,
    'fallback_model' => $fallbackModel,
    'fallback_operation_location' => $fallbackOperationLocation,
    'fallback_submission_http_status' => $fallbackSubmissionStatus,
];
successResponse([
    'operationId' => $submissionId,
    'status' => 'running',
    'retryAfter' => azureDocumentRetryAfter($submissionResponse['headers']),
    'httpStatus' => 202,
], 'Azure accepted the document for analysis.', 202);
