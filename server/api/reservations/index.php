<?php

require_once __DIR__ . '/../../config/init.php';
require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../../utils/response.php';
require_once __DIR__ . '/../../utils/validation.php';
require_once __DIR__ . '/../../utils/schedule.php';
require_once __DIR__ . '/../../middleware/auth.php';
require_once __DIR__ . '/../../utils/notifications.php';
require_once __DIR__ . '/../../utils/sms.php';
require_once __DIR__ . '/../../utils/documents.php';
require_once __DIR__ . '/../../utils/upload.php';
require_once __DIR__ . '/../../utils/reservation_details_pdf.php';
require_once __DIR__ . '/../../utils/system_logs.php';
require_once __DIR__ . '/../../utils/records.php';
require_once __DIR__ . '/../../utils/parish_management.php';
require_once __DIR__ . '/../../utils/marriage_reservation_validation.php';
require_once __DIR__ . '/../../utils/mass_intention_receipts.php';
require_once __DIR__ . '/../../utils/private_mass_id_validation.php';

$auth = requireAuth();
$db = getDB();
$isAdmin = ($auth['role'] ?? '') === 'admin';

function revalidateMarriageReservation(PDO $db, array $auth, int $reservationId, string $stageId): void
{
    if (($auth['role'] ?? '') !== 'admin') {
        errorResponse('Administrator access is required for reservation revalidation.', 403);
    }

    $reservationStmt = $db->prepare(
        'SELECT id, user_id, service_type, status, reservation_date, reservation_time, service_details
         FROM reservations WHERE id = ? LIMIT 1'
    );
    $reservationStmt->execute([$reservationId]);
    $reservation = $reservationStmt->fetch(PDO::FETCH_ASSOC);
    if (!$reservation) {
        errorResponse('Reservation not found.', 404);
    }
    if (
        $reservation['service_type'] !== 'Marriage'
        || !in_array($reservation['status'], ['Pending', 'Under Review'], true)
    ) {
        errorResponse('Only Marriage reservations under review can be revalidated.', 409);
    }
    if (!preg_match('/^[a-f0-9-]{36}$/', $stageId)) {
        errorResponse('The Marriage revalidation session is invalid.', 422);
    }

    $serviceDetails = json_decode((string) ($reservation['service_details'] ?? ''), true);
    if (!is_array($serviceDetails)) {
        errorResponse('The saved Marriage details cannot be revalidated.', 422);
    }
    $configuredRequirements = getReservationDocumentRequirements($db, $reservationId, 'Marriage');
    $requiredTypes = array_values(array_map(
        static fn(array $requirement): string => (string) $requirement['type'],
        array_filter($configuredRequirements, static fn(array $requirement): bool => !empty($requirement['required']))
    ));
    $currentTypes = getDocumentTypesForService('Marriage');
    if ($requiredTypes !== $currentTypes) {
        successResponse([
            'id' => $reservationId,
            'status' => $reservation['status'],
            'validation_reason' => 'This reservation uses an older Marriage requirements version and needs exceptional parish review.',
        ], 'Legacy Marriage reservation was not automatically approved.');
    }

    $documentStmt = $db->prepare(
        "SELECT id, document_type, file_path
         FROM reservation_documents
         WHERE reservation_id = ? AND document_type <> 'reservation_details_deleted'"
    );
    $documentStmt->execute([$reservationId]);
    $documentRows = $documentStmt->fetchAll(PDO::FETCH_ASSOC);
    $uploadRoot = realpath(__DIR__ . '/../../uploads');
    if ($uploadRoot === false) {
        errorResponse('Reservation document storage is unavailable.', 503);
    }
    $files = [];
    $documentIds = [];
    foreach ($documentRows as $documentRow) {
        $documentType = (string) $documentRow['document_type'];
        if (!in_array($documentType, $requiredTypes, true)) {
            continue;
        }
        $filePath = realpath($uploadRoot . DIRECTORY_SEPARATOR . str_replace(
            ['/', '\\'],
            DIRECTORY_SEPARATOR,
            (string) $documentRow['file_path']
        ));
        if (
            $filePath === false
            || strpos($filePath, $uploadRoot . DIRECTORY_SEPARATOR) !== 0
            || !is_file($filePath)
        ) {
            successResponse([
                'id' => $reservationId,
                'status' => $reservation['status'],
                'validation_reason' => "The {$documentType} file is missing and must be replaced.",
            ], 'Marriage reservation remains under exceptional review.');
        }
        $files[$documentType] = ['tmp_name' => $filePath];
        $documentIds[$documentType] = (int) $documentRow['id'];
    }
    if (count($files) !== count($requiredTypes)) {
        successResponse([
            'id' => $reservationId,
            'status' => $reservation['status'],
            'validation_reason' => 'One or more required Marriage documents are missing.',
        ], 'Marriage reservation remains under exceptional review.');
    }

    $validationResults = validateMarriageSubmissionEvidence(
        $stageId,
        (int) $auth['user_id'],
        $requiredTypes,
        $files,
        $serviceDetails,
        $reservationId
    );
    $policy = marriageValidationPolicy();
    $authenticityVerified = marriageOfficialAuthenticityVerified($files, $serviceDetails, $policy);
    $decision = evaluateMarriageAutoApproval(
        marriageAutoApprovalEnabled(),
        $requiredTypes,
        $validationResults,
        $authenticityVerified,
        $policy,
        false,
        marriageBookingApprovalPolicy($policy)
    );

    $availabilityLockAcquired = false;
    try {
        $db->beginTransaction();
        $currentStmt = $db->prepare('SELECT status FROM reservations WHERE id = ? FOR UPDATE');
        $currentStmt->execute([$reservationId]);
        $currentStatus = (string) $currentStmt->fetchColumn();
        if (!in_array($currentStatus, ['Pending', 'Under Review'], true)) {
            throw new DomainException('The reservation changed while revalidation was in progress.');
        }

        if ($decision['status'] === 'Approved') {
            $availabilityLockAcquired = acquireParishAvailabilityLock($db);
            if (!$availabilityLockAcquired) {
                throw new RuntimeException('Parish availability is being updated. Try revalidation again.');
            }
            $schedule = parishSlotSchedule(
                $db,
                'Marriage',
                (string) $reservation['reservation_date'],
                (string) $reservation['reservation_time']
            );
            $availabilityError = null;
            if (
                !$schedule
                || findParishSlotClosure(
                    $db,
                    'Marriage',
                    (string) $reservation['reservation_date'],
                    (string) $reservation['reservation_time'],
                    (int) ($schedule['duration_minutes'] ?? 0)
                )
            ) {
                $availabilityError = 'The selected schedule is no longer available because of a parish schedule change.';
            } elseif (!appointmentSlotIsInFuture(
                (string) $reservation['reservation_date'],
                (string) $reservation['reservation_time']
            )) {
                $availabilityError = 'The selected reservation time has already passed.';
            } else {
                $conflictStmt = $db->prepare(
                    "SELECT reservation_time, service_type
                     FROM reservations
                     WHERE reservation_date = ?
                       AND id <> ?
                       AND service_type IN ('Marriage', 'Funeral', 'Baptism', 'Private Mass')
                       AND (
                           status IN ('Pending', 'Under Review', 'Approved')
                           OR (service_type IN ('Funeral', 'Baptism', 'Private Mass') AND status = 'Paid')
                       )"
                );
                $conflictStmt->execute([$reservation['reservation_date'], $reservationId]);
                $targetPeriod = reservationTimePriestPeriod((string) $reservation['reservation_time']);
                while ($conflict = $conflictStmt->fetch(PDO::FETCH_ASSOC)) {
                    if (reservationTimePriestPeriod((string) $conflict['reservation_time']) === $targetPeriod) {
                        $availabilityError = "The shared priest {$targetPeriod} schedule is already reserved for another service.";
                        break;
                    }
                }
                if ($availabilityError === null) {
                    $slotStmt = $db->prepare(
                        "SELECT id FROM reservations
                         WHERE reservation_date = ? AND reservation_time = ? AND id <> ?
                           AND status NOT IN ('Rejected', 'Cancelled')
                         LIMIT 1"
                    );
                    $slotStmt->execute([
                        $reservation['reservation_date'],
                        $reservation['reservation_time'],
                        $reservationId,
                    ]);
                    if ($slotStmt->fetchColumn()) {
                        $availabilityError = 'The selected date and time have already been reserved.';
                    }
                }
            }
            if ($availabilityError !== null) {
                $decision = ['status' => 'Under Review', 'reason' => $availabilityError];
            }
        }

        foreach ($requiredTypes as $documentType) {
            $result = $validationResults[$documentType] ?? [];
            $documentStatus = ($result['status'] ?? '') === 'verified'
                ? 'Verified'
                : ((($result['status'] ?? '') === 'ineligible') ? 'Rejected' : 'Pending');
            $documentRemarks = trim((string) ($result['reason'] ?? ''));
            if ($documentRemarks === '' && $documentStatus === 'Verified') {
                $documentRemarks = $authenticityVerified
                    ? 'Automated OCR and identity checks passed; official authenticity verification passed.'
                    : 'Automated OCR, document-type, and identity checks passed. Official authenticity is unverified.';
            }
            $updateDocument = $db->prepare(
                'UPDATE reservation_documents SET status = ?, remarks = ? WHERE id = ? AND reservation_id = ?'
            );
            $updateDocument->execute([
                $documentStatus,
                $documentRemarks !== '' ? $documentRemarks : 'Automatic revalidation requires parish review.',
                $documentIds[$documentType],
                $reservationId,
            ]);
        }

        $nextStatus = $decision['status'] === 'Approved' ? 'Approved' : $currentStatus;
        $updateReservation = $db->prepare(
            'UPDATE reservations SET status = ?, remarks = ? WHERE id = ? AND status = ?'
        );
        $updateReservation->execute([
            $nextStatus,
            'Automatic revalidation: ' . (string) $decision['reason'],
            $reservationId,
            $currentStatus,
        ]);
        if ($updateReservation->rowCount() !== 1 && $nextStatus === 'Approved') {
            throw new DomainException('The reservation changed before automatic approval could be saved.');
        }
        $db->commit();
    } catch (DomainException $e) {
        if ($db->inTransaction()) $db->rollBack();
        if ($availabilityLockAcquired) releaseParishAvailabilityLock($db);
        errorResponse($e->getMessage(), 409);
    } catch (Throwable $e) {
        if ($db->inTransaction()) $db->rollBack();
        if ($availabilityLockAcquired) releaseParishAvailabilityLock($db);
        error_log('Marriage reservation revalidation failed: ' . $e->getMessage());
        errorResponse('Unable to revalidate this Marriage reservation right now.', 500);
    }
    if ($availabilityLockAcquired) releaseParishAvailabilityLock($db);

    if ($nextStatus === 'Approved') {
        notifyReservationStatusChange($db, $reservationId, 'Approved');
        $phoneStmt = $db->prepare(
            'SELECT u.phone FROM reservations r JOIN users u ON u.id = r.user_id WHERE r.id = ?'
        );
        $phoneStmt->execute([$reservationId]);
        $phone = (string) ($phoneStmt->fetchColumn() ?: '');
        if ($phone !== '') {
            sendSMS(
                $db,
                (int) $reservation['user_id'],
                $phone,
                "Holy Family Parish: Your Marriage reservation has been automatically approved for {$reservation['reservation_date']} at {$reservation['reservation_time']}. Reservation ID: {$reservationId}. Please contact the parish office for payment instructions."
            );
        }
        logSystemAction(
            $db,
            (int) $auth['user_id'],
            'Automatic Marriage Approval',
            'Reservation',
            "Marriage reservation #{$reservationId} was automatically approved after server-side revalidation.",
            'Reservation',
            $reservationId
        );
    } else {
        logSystemAction(
            $db,
            (int) $auth['user_id'],
            'Marriage Reservation Revalidated',
            'Reservation',
            "Marriage reservation #{$reservationId} remains under review: {$decision['reason']}",
            'Reservation',
            $reservationId
        );
    }

    successResponse(
        ['id' => $reservationId, 'status' => $nextStatus, 'validation_reason' => $decision['reason']],
        $nextStatus === 'Approved'
            ? 'Marriage reservation revalidated and automatically approved.'
            : 'Marriage reservation remains under exceptional review.'
    );
}

if ($_SERVER['REQUEST_METHOD'] === 'GET') {
    $status = $_GET['status'] ?? '';
    if ($isAdmin) {
        $sql = 'SELECT r.*, u.fullname, u.email, u.phone, u.address FROM reservations r JOIN users u ON r.user_id = u.id WHERE 1=1';
        $params = [];
        if ($status !== '') {
            if ($status === 'Pending') {
                $sql .= " AND r.status IN ('Pending', 'Under Review')";
            } else {
                $sql .= ' AND r.status = ?';
                $params[] = $status;
            }
        }
        $sql .= ' ORDER BY r.created_at DESC';
        $stmt = $db->prepare($sql);
        $stmt->execute($params);
    } else {
        $sql = 'SELECT * FROM reservations WHERE user_id = ?';
        $params = [(int) $auth['user_id']];
        if ($status !== '') {
            $sql .= ' AND status = ?';
            $params[] = $status;
        }
        $sql .= ' ORDER BY created_at DESC';
        $stmt = $db->prepare($sql);
        $stmt->execute($params);
    }
    $reservationRows = $stmt->fetchAll(PDO::FETCH_ASSOC);
    foreach ($reservationRows as &$reservationRow) {
        $details = json_decode((string) ($reservationRow['service_details'] ?? ''), true);
        if (is_array($details)) {
            $reservationRow['service_details'] = json_encode(
                stripReservationInternalDetails($details),
                JSON_UNESCAPED_UNICODE
            );
        }
    }
    unset($reservationRow);
    successResponse(['reservations' => $reservationRows]);
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if ($isAdmin) {
        errorResponse('Admins cannot create reservations via this endpoint.', 403);
    }
    $contentType = $_SERVER['CONTENT_TYPE'] ?? '';
    $data = str_contains($contentType, 'multipart/form-data') ? $_POST : getJsonInput();
    $errors = validateRequired(['service_type', 'reservation_date', 'reservation_time'], $data);
    if (!empty($errors)) {
        errorResponse('Validation failed.', 422, $errors);
    }
    if (!in_array($data['service_type'], allowedServiceTypes(), true)) {
        errorResponse('Invalid service type.', 422);
    }

    $date = (string) ($data['reservation_date'] ?? '');
    $time = normalizeTime((string) ($data['reservation_time'] ?? ''));
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) {
        errorResponse('Invalid reservation_date.', 422, ['reservation_date' => 'Please choose a valid date.']);
    }
    $holidayMessage = 'The selected date is unavailable due to a holiday or parish closure. Please choose another date.';
    if (parishHolidayIsRestricted($db, (string) $data['service_type'], $date)) {
        errorResponse($holidayMessage, 422, ['reservation_date' => $holidayMessage]);
    }
    if ($date < parishToday()->format('Y-m-d')) {
        errorResponse('Reservation date cannot be in the past.', 422, ['reservation_date' => 'Please choose today or a future date.']);
    }
    if (!preg_match('/^\d{2}:\d{2}:\d{2}$/', $time)) {
        errorResponse('Invalid reservation_time.', 422, ['reservation_time' => 'Please choose a valid time slot.']);
    }

    $isMassIntention = $data['service_type'] === 'Mass Intention';
    $isMarriage = $data['service_type'] === 'Marriage';
    $isFuneral = $data['service_type'] === 'Funeral';
    $isBaptism = $data['service_type'] === 'Baptism';
    $isPrivateMass = $data['service_type'] === 'Private Mass';
    if ($isMassIntention) {
        $massErrors = validateRequired(['intention_name', 'prayer_intention'], $data);
        foreach (getDocumentRequirements('Mass Intention') as $requirement) {
            if (empty($requirement['required'])) continue;
            $documentType = (string) ($requirement['type'] ?? '');
            if (
                $documentType === ''
                || !isset($_FILES[$documentType])
                || !is_uploaded_file($_FILES[$documentType]['tmp_name'])
            ) {
                $massErrors[$documentType !== '' ? $documentType : 'documents'] =
                    (string) ($requirement['name'] ?? 'A required document') . ' is required.';
            }
        }
        if ($massErrors !== []) {
            errorResponse('Mass Intention validation failed.', 422, $massErrors);
        }
    } elseif ($isPrivateMass) {
        $validIdUpload = $_FILES['valid_id'] ?? null;
        if (!is_array($validIdUpload) || !is_uploaded_file((string) ($validIdUpload['tmp_name'] ?? ''))) {
            errorResponse('Private Mass validation failed.', 422, ['valid_id' => 'A valid ID is required.']);
        }
    }
    $serviceDetails = is_array($data['serviceDetails'] ?? null)
        ? $data['serviceDetails']
        : json_decode((string) ($data['serviceDetails'] ?? ''), true);
    $serviceDetails = is_array($serviceDetails) ? $serviceDetails : [];
    if ($isBaptism) {
        $baptismErrors = validateRequired([
            'child_first_name',
            'child_middle_name',
            'child_last_name',
            'child_birthdate',
            'child_birth_place',
            'child_sex',
            'child_address_street',
            'child_address_barangay',
            'child_address_municipality',
            'child_address_province',
            'father_full_name',
            'mother_full_name',
            'requester_contact_number',
            'sponsor_name',
            'sponsor_contact_number',
        ], $serviceDetails);
        $childBirthdate = DateTimeImmutable::createFromFormat(
            '!Y-m-d',
            (string) ($serviceDetails['child_birthdate'] ?? ''),
            parishTimezone()
        );
        if (
            !$childBirthdate
            || $childBirthdate->format('Y-m-d') !== ($serviceDetails['child_birthdate'] ?? '')
            || $childBirthdate > parishToday()
        ) {
            $baptismErrors['child_birthdate'] = 'Please enter a valid date of birth.';
        }
        if (!in_array($serviceDetails['child_sex'] ?? '', ['Male', 'Female'], true)) {
            $baptismErrors['child_sex'] = 'Please choose Male or Female.';
        }

        foreach (getDocumentRequirements('Baptism') as $requirement) {
            if (empty($requirement['required'])) {
                continue;
            }
            $documentType = (string) ($requirement['type'] ?? '');
            $uploadedFile = $documentType !== '' ? ($_FILES[$documentType] ?? null) : null;
            if (
                !is_array($uploadedFile)
                || (int) ($uploadedFile['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK
                || !is_uploaded_file((string) ($uploadedFile['tmp_name'] ?? ''))
            ) {
                $baptismErrors[$documentType !== '' ? $documentType : 'documents'] =
                    (string) ($requirement['name'] ?? 'A required document') . ' is required.';
                continue;
            }
            $uploadValidation = validateUploadedFile($uploadedFile);
            if (empty($uploadValidation['valid'])) {
                $baptismErrors[$documentType] = (string) ($uploadValidation['error'] ?? 'This document is invalid.');
            }
        }
        if ($baptismErrors !== []) {
            errorResponse('Baptism reservation validation failed.', 422, $baptismErrors);
        }

        $serviceDetails['child_name'] = trim(implode(' ', array_filter([
            $serviceDetails['child_first_name'] ?? '',
            $serviceDetails['child_middle_name'] ?? '',
            $serviceDetails['child_last_name'] ?? '',
        ], static fn($part): bool => trim((string) $part) !== '')));
    }
    $massIntentionReceiptValidation = null;
    $massIntentionApprovalDecision = ['status' => null, 'reason' => ''];
    $massIntentionReceiptHash = '';
    $massIntentionValidationStageId = '';
    $privateMassIdHash = '';
    $privateMassIdValidationStageId = '';
    if ($isPrivateMass) {
        $validIdUpload = $_FILES['valid_id'];
        $validIdValidation = validateUploadedFile($validIdUpload);
        if (empty($validIdValidation['valid'])) {
            $validationError = (string) ($validIdValidation['error'] ?? 'The uploaded valid ID is invalid.');
            errorResponse($validationError, 422, ['valid_id' => $validationError]);
        }
        $privateMassIdHash = hash_file('sha256', (string) $validIdUpload['tmp_name']) ?: '';
        $privateMassIdValidationStageId = strtolower(trim((string) ($data['id_validation_stage_id'] ?? '')));
        $profileStmt = $db->prepare('SELECT fullname FROM users WHERE id = ? LIMIT 1');
        $profileStmt->execute([(int) $auth['user_id']]);
        $registeredName = trim((string) ($profileStmt->fetchColumn() ?: ''));
        if (
            !preg_match('/^[a-f0-9-]{36}$/', $privateMassIdValidationStageId)
            || !preg_match('/^[a-f0-9]{64}$/', $privateMassIdHash)
            || $registeredName === ''
        ) {
            errorResponse('The Private Mass ID validation session is invalid. Select your ID again and wait for verification.', 422);
        }
        $privateMassIdEvidence = $_SESSION['private_mass_id_evidence'][$privateMassIdValidationStageId] ?? null;
        if (
            !is_array($privateMassIdEvidence)
            || !privateMassIdEvidenceIsValid(
                $privateMassIdEvidence,
                (int) $auth['user_id'],
                $privateMassIdValidationStageId,
                $privateMassIdHash,
                privateMassIdIdentityHash($registeredName)
            )
        ) {
            errorResponse(
                'The uploaded ID changed or its verification expired. Upload it again and wait for verification to finish.',
                422,
                ['valid_id' => 'ID verification does not match this upload.']
            );
        }
    }
    if ($isMassIntention) {
        $profileStmt = $db->prepare('SELECT fullname, email FROM users WHERE id = ? LIMIT 1');
        $profileStmt->execute([(int) $auth['user_id']]);
        $profile = $profileStmt->fetch(PDO::FETCH_ASSOC);
        if (
            !$profile
            || trim((string) ($profile['fullname'] ?? '')) === ''
            || !filter_var((string) ($profile['email'] ?? ''), FILTER_VALIDATE_EMAIL)
        ) {
            errorResponse('Complete your account name and email before submitting a Mass Intention reservation.', 422);
        }

        $receiptUpload = $_FILES['payment_receipt'] ?? null;
        if (!is_array($receiptUpload)) {
            errorResponse('A payment receipt is required.', 422, ['payment_receipt' => 'Upload the receipt that passed OCR validation.']);
        }
        $receiptUploadValidation = validateUploadedFile($receiptUpload);
        if (empty($receiptUploadValidation['valid'])) {
            errorResponse(
                (string) ($receiptUploadValidation['error'] ?? 'The payment receipt is invalid.'),
                422,
                ['payment_receipt' => (string) ($receiptUploadValidation['error'] ?? 'The payment receipt is invalid.')]
            );
        }
        $massIntentionReceiptHash = hash_file('sha256', (string) $receiptUpload['tmp_name']) ?: '';
        $massIntentionValidationStageId = strtolower(trim((string) ($data['validation_stage_id'] ?? '')));
        if (
            !preg_match('/^[a-f0-9-]{36}$/', $massIntentionValidationStageId)
            || !preg_match('/^[a-f0-9]{64}$/', $massIntentionReceiptHash)
        ) {
            errorResponse('The receipt validation session is invalid. Select the receipt again and wait for OCR validation.', 422);
        }
        $massEvidence = $_SESSION['mass_intention_receipt_evidence'][$massIntentionValidationStageId] ?? null;
        if (
            !is_array($massEvidence)
            || !massIntentionReceiptEvidenceIsBound(
                $massEvidence,
                (int) $auth['user_id'],
                $massIntentionValidationStageId,
                $massIntentionReceiptHash
            )
        ) {
            errorResponse(
                'The uploaded receipt changed or its OCR validation expired. Replace the receipt and wait for validation to finish.',
                422,
                ['payment_receipt' => 'Receipt OCR evidence does not match this upload.']
            );
        }
        $massIntentionReceiptValidation = is_array($massEvidence['validation'] ?? null)
            ? $massEvidence['validation']
            : [];
        if (($massIntentionReceiptValidation['status'] ?? '') !== 'Passed') {
            errorResponse(
                (string) ($massIntentionReceiptValidation['message'] ?? 'The receipt could not be validated. Replace it with a clearer receipt.'),
                422,
                ['payment_receipt' => $massIntentionReceiptValidation]
            );
        }
        if (!massIntentionReceiptEvidenceMatches(
            $massEvidence,
            (int) $auth['user_id'],
            $massIntentionValidationStageId,
            $massIntentionReceiptHash
        )) {
            errorResponse('The receipt validation is incomplete or expired. Replace the receipt and try again.', 422);
        }
        $receiptPolicy = massIntentionReceiptPolicy();
        $massIntentionAutoApprovalAllowed = massIntentionReceiptAutoApprovalAllowed(
            (string) $profile['email'],
            (string) (getenv('APP_ENV') ?: ''),
            (string) ($_SERVER['REMOTE_ADDR'] ?? '')
        );
        $massIntentionApprovalDecision = massIntentionReceiptReservationDecision(
            $massIntentionReceiptValidation,
            $massIntentionAutoApprovalAllowed,
            empty($receiptPolicy['auto_approval_enabled'])
                ? 'Automatic Mass Intention approval is disabled.'
                : 'Automatic approval for real parishioner reservations requires parish authorization; test mode is restricted to synthetic localhost identities.'
        );
        if ($massIntentionApprovalDecision['status'] !== 'Approved') {
            errorResponse(
                (string) $massIntentionApprovalDecision['reason'],
                empty($receiptPolicy['auto_approval_enabled']) ? 503 : 403
            );
        }
    }
    $marriageValidationResults = [];
    $marriageApprovalDecision = ['status' => 'Under Review', 'reason' => ''];
    if ($isFuneral) {
        $funeralErrors = validateRequired(
            ['deceased_name', 'date_of_death', 'age', 'sex', 'civil_status', 'residence', 'date_of_inquiry', 'cemetery_type', 'funeral_service'],
            $serviceDetails
        );
        $validSexes = ['Male', 'Female'];
        $validCivilStatuses = ['Single', 'Married', 'Widowed', 'Separated', 'Divorced', 'Other'];
        $validCemeteries = ['Old Cemetery', 'New Cemetery', 'New Cemetery Phase 1', 'New Cemetery Phase 2', 'Old Niche', 'Ossuary'];
        $validFuneralServices = ['Funeral Mass', 'Funeral Oration', 'Funeral Blessing', 'Burial / Sepulture', 'Other'];
        if (!in_array($serviceDetails['sex'] ?? '', $validSexes, true)) $funeralErrors['sex'] = 'Please choose Male or Female.';
        if (!in_array($serviceDetails['civil_status'] ?? '', $validCivilStatuses, true)) $funeralErrors['civil_status'] = 'Please choose a valid civil status.';
        if (!in_array($serviceDetails['cemetery_type'] ?? '', $validCemeteries, true)) $funeralErrors['cemetery_type'] = 'Please choose a valid cemetery type.';
        if (!in_array($serviceDetails['funeral_service'] ?? '', $validFuneralServices, true)) $funeralErrors['funeral_service'] = 'Please choose a valid funeral service.';
        if (($serviceDetails['civil_status'] ?? '') === 'Other' && trim((string) ($serviceDetails['civil_status_other'] ?? '')) === '') $funeralErrors['civil_status_other'] = 'Please specify the civil status.';
        if (($serviceDetails['funeral_service'] ?? '') === 'Other' && trim((string) ($serviceDetails['funeral_service_other'] ?? '')) === '') $funeralErrors['funeral_service_other'] = 'Please specify the funeral service.';
        if (!filter_var($serviceDetails['age'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0, 'max_range' => 150]])) $funeralErrors['age'] = 'Please enter a valid age.';
        foreach (['date_of_death', 'date_of_inquiry'] as $dateField) {
            $parsed = DateTimeImmutable::createFromFormat('!Y-m-d', (string) ($serviceDetails[$dateField] ?? ''), parishTimezone());
            if (!$parsed || $parsed->format('Y-m-d') !== ($serviceDetails[$dateField] ?? '')) $funeralErrors[$dateField] = 'Please enter a valid date.';
        }
        $requiredByCemetery = [
            'Old Cemetery' => ['lot_location', 'kalot_pancheon'],
            'New Cemetery' => ['lot_location', 'kalot_pancheon', 'new_burial_lot'],
            'New Cemetery Phase 1' => ['lot_location', 'kalot_pancheon', 'new_burial_lot'],
            'New Cemetery Phase 2' => ['lot_location', 'kalot_pancheon', 'new_burial_lot'],
            'Old Niche' => ['previous_niche_occupant', 'previous_niche_death_date', 'book', 'page'],
            'Ossuary' => ['ossuary_chamber', 'rental', 'maintenance_fee'],
        ];
        $cemeteryKey = $serviceDetails['cemetery_type'] ?? '';
        foreach (($requiredByCemetery[$cemeteryKey] ?? []) as $field) {
            if (trim((string) ($serviceDetails[$field] ?? '')) === '') $funeralErrors[$field] = ucfirst(str_replace('_', ' ', $field)) . ' is required.';
        }
        if (!empty($funeralErrors)) errorResponse('Funeral reservation validation failed.', 422, $funeralErrors);
    }
    if ($isPrivateMass) {
        $privateErrors = validateRequired(['fullname', 'contact_number', 'purpose', 'location_type', 'location_contact_name', 'location_contact_number'], $serviceDetails);
        $purposes = ['House Blessing', 'Thanksgiving', 'Memorial / Death Anniversary', 'Family Gathering', 'Others'];
        $locations = ['Private Residence/House', 'New House', 'Other Private Location'];
        if (!in_array($serviceDetails['purpose'] ?? '', $purposes, true)) $privateErrors['purpose'] = 'Please choose a valid Private Mass purpose.';
        if (!in_array($serviceDetails['location_type'] ?? '', $locations, true)) $privateErrors['location_type'] = 'Please choose a valid Private Mass location.';
        $purposeRequired = [
            'House Blessing' => ['family_name', 'family_members', 'preferred_time'],
            'Thanksgiving' => ['person_family_name', 'preferred_time'],
            'Memorial / Death Anniversary' => ['deceased_name', 'date_of_death', 'relationship', 'preferred_time'],
            'Family Gathering' => ['person_family_name', 'preferred_time'],
            'Others' => ['custom_purpose'],
        ];
        foreach ($purposeRequired[$serviceDetails['purpose'] ?? ''] ?? [] as $field) {
            if (trim((string) ($serviceDetails[$field] ?? '')) === '') $privateErrors[$field] = ucfirst(str_replace('_', ' ', $field)) . ' is required.';
        }
        if (isset($serviceDetails['family_members']) && (!filter_var($serviceDetails['family_members'], FILTER_VALIDATE_INT) || (int) $serviceDetails['family_members'] < 1)) {
            $privateErrors['family_members'] = 'Number of family members must be a positive whole number.';
        }
        if (($serviceDetails['purpose'] ?? '') === 'Memorial / Death Anniversary') {
            $deathDate = DateTimeImmutable::createFromFormat('!Y-m-d', (string) ($serviceDetails['date_of_death'] ?? ''), parishTimezone());
            if (!$deathDate || $deathDate->format('Y-m-d') !== ($serviceDetails['date_of_death'] ?? '')) $privateErrors['date_of_death'] = 'Please enter a valid date of death.';
        }
        foreach (['house_block_lot', 'barangay', 'municipality', 'province'] as $field) {
            if (trim((string) ($serviceDetails[$field] ?? '')) === '') $privateErrors[$field] = ucfirst(str_replace('_', ' ', $field)) . ' is required.';
        }
        if (!empty($privateErrors)) errorResponse('Private Mass reservation validation failed.', 422, $privateErrors);
    }
    if ($isMarriage) {
        $marriagePolicy = marriageValidationPolicy();
        $marriageErrors = validateRequired([
            'fullname', 'email', 'phone', 'address',
            'bride_full_name', 'bride_first_name', 'bride_last_name', 'bride_age', 'bride_birthdate', 'bride_birth_place', 'bride_address', 'bride_contact_number', 'bride_father_name', 'bride_mother_name',
            'groom_full_name', 'groom_first_name', 'groom_last_name', 'groom_age', 'groom_birthdate', 'groom_birth_place', 'groom_address', 'groom_contact_number', 'groom_father_name', 'groom_mother_name',
        ], $serviceDetails);
        $minimumAge = max(0, (int) ($marriagePolicy['minimum_age_years'] ?? 18));
        foreach (['bride', 'groom'] as $person) {
            $dateField = $person . '_birthdate';
            $ageField = $person . '_age';
            $parsed = DateTimeImmutable::createFromFormat('!Y-m-d', (string) ($serviceDetails[$dateField] ?? ''), parishTimezone());
            if (
                !$parsed
                || $parsed->format('Y-m-d') !== ($serviceDetails[$dateField] ?? '')
                || $parsed > parishToday()
            ) {
                $marriageErrors[$dateField] = 'Please enter a valid date of birth.';
                continue;
            }
            $calculatedAge = $parsed->diff(parishToday())->y;
            if ($calculatedAge < $minimumAge || $calculatedAge > 120) {
                $marriageErrors[$ageField] = "Age must be at least {$minimumAge}.";
            } elseif ((int) ($serviceDetails[$ageField] ?? -1) !== $calculatedAge) {
                $marriageErrors[$ageField] = 'Age does not match the date of birth.';
            }
        }
        if (!empty($marriageErrors)) errorResponse('Marriage reservation validation failed.', 422, $marriageErrors);

        $requiredMarriageTypes = [];
        foreach (getDocumentRequirements('Marriage') as $requirement) {
            if (!empty($requirement['required'])) {
                $requiredMarriageTypes[] = (string) $requirement['type'];
            }
        }
        $missingMarriageDocuments = [];
        foreach ($requiredMarriageTypes as $documentType) {
            $file = $_FILES[$documentType] ?? null;
            if (
                !is_array($file)
                || (int) ($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK
                || !is_uploaded_file((string) ($file['tmp_name'] ?? ''))
            ) {
                $missingMarriageDocuments[$documentType] = 'Upload this required Marriage document before submitting.';
                continue;
            }
            $uploadValidation = validateUploadedFile($file);
            if (empty($uploadValidation['valid'])) {
                $missingMarriageDocuments[$documentType] = (string) ($uploadValidation['error'] ?? 'This document is invalid.');
            }
        }
        if ($missingMarriageDocuments !== []) {
            errorResponse('Marriage reservation requires all valid documents before submission.', 422, $missingMarriageDocuments);
        }

        $serviceDetails['marriage_birth_certificate_ocr_version'] = 1;
        $serviceDetails['marriage_requirements_version'] = 3;
        $validationStageId = strtolower(trim((string) ($data['validation_stage_id'] ?? '')));
        $marriageValidationResults = validateMarriageSubmissionEvidence(
            $validationStageId,
            (int) $auth['user_id'],
            $requiredMarriageTypes,
            $_FILES,
            $serviceDetails
        );
        foreach ($marriageValidationResults as $documentType => $result) {
            if (($result['status'] ?? '') === 'ineligible') {
                errorResponse(
                    (string) ($result['reason'] ?? 'A CENOMAR indicates a marriage record. Contact the parish office for further verification.'),
                    422,
                    [$documentType => (string) ($result['reason'] ?? 'Contact the parish office for further verification.')]
                );
            }
        }
        $authenticityVerified = marriageOfficialAuthenticityVerified(
            $_FILES,
            $serviceDetails,
            $marriagePolicy
        );
        $marriageApprovalDecision = evaluateMarriageAutoApproval(
            marriageAutoApprovalEnabled(),
            $requiredMarriageTypes,
            $marriageValidationResults,
            $authenticityVerified,
            $marriagePolicy,
            marriageAutoApprovalTestModeEnabled(),
            marriageBookingApprovalPolicy($marriagePolicy)
        );
    }

    $availabilityChangedMessage = 'The selected date or time is no longer available due to a parish schedule adjustment. Please select another schedule.';
    $selectedSchedule = parishSlotSchedule($db, (string) $data['service_type'], $date, $time);
    if (!$selectedSchedule) {
        errorResponse(
            'Selected date/time is not available for this service.',
            422,
            ['reservation_time' => 'Selected date/time is not available for this service.']
        );
    }
    if (!appointmentSlotIsInFuture($date, $time)) {
        errorResponse('The selected reservation time has already passed. Please select another schedule.', 422, [
            'reservation_time' => 'The selected reservation time has already passed.',
        ]);
    }
    if (findParishSlotClosure($db, (string) $data['service_type'], $date, $time, (int) $selectedSchedule['duration_minutes'])) {
        errorResponse($availabilityChangedMessage, 422, ['reservation_time' => $availabilityChangedMessage]);
    }

    $lockName = "mass_intention:{$date}:{$time}";
    $lockAcquired = false;
    $receiptDedupeLockAcquired = false;
    $receiptDedupeLockName = 'mass_intention_receipt_dedupe';
    $availabilityLockAcquired = false;
    try {
        $db->beginTransaction();
        $availabilityLockAcquired = acquireParishAvailabilityLock($db);
        if (!$availabilityLockAcquired) {
            throw new RuntimeException('Parish availability is being updated. Please try again.');
        }
        if (parishHolidayIsRestricted($db, (string) $data['service_type'], $date)) {
            throw new DomainException($holidayMessage);
        }
        $selectedSchedule = parishSlotSchedule($db, (string) $data['service_type'], $date, $time);
        if (!$selectedSchedule
            || findParishSlotClosure($db, (string) $data['service_type'], $date, $time, (int) ($selectedSchedule['duration_minutes'] ?? 0))) {
            throw new DomainException($availabilityChangedMessage);
        }
        if (!appointmentSlotIsInFuture($date, $time)) {
            throw new DomainException('The selected reservation time has already passed. Please select another schedule.');
        }

        if ($isMassIntention) {
            $lockStmt = $db->prepare('SELECT GET_LOCK(?, 10)');
            $lockStmt->execute([$lockName]);
            $lockAcquired = (int) $lockStmt->fetchColumn() === 1;
            if (!$lockAcquired) {
                throw new RuntimeException('The selected Mass schedule is busy. Please try again.');
            }
            $receiptLockStmt = $db->prepare('SELECT GET_LOCK(?, 10)');
            $receiptLockStmt->execute([$receiptDedupeLockName]);
            $receiptDedupeLockAcquired = (int) $receiptLockStmt->fetchColumn() === 1;
            if (!$receiptDedupeLockAcquired) {
                throw new RuntimeException('Receipt validation is being finalized. Please try again.');
            }
            $normalizedReference = massIntentionReceiptNormalizeReference(
                (string) ($massIntentionReceiptValidation['transaction_reference'] ?? '')
            );
            $referenceHash = hash('sha256', $normalizedReference);
            if (massIntentionReceiptDuplicateExists($db, $massIntentionReceiptHash, $referenceHash)) {
                throw new DomainException('This payment receipt or transaction reference has already been used.');
            }
            $countStmt = $db->prepare(
                "SELECT COUNT(*) FROM reservations
                 WHERE service_type = 'Mass Intention' AND reservation_date = ? AND reservation_time = ?
                   AND status IN ('Pending', 'Under Review', 'Approved', 'Paid')"
            );
            $countStmt->execute([$date, $time]);
            if ((int) $countStmt->fetchColumn() >= 100) {
                throw new DomainException('This Mass schedule is already full (100/100). Please select another available schedule.');
            }
        } else {
            $sharedServiceTypes = sharedPriestServiceTypes();
            if ($isBaptism) {
                $submittedChildName = (string) ($serviceDetails['child_name'] ?? '');
                $normalizeChildName = static function (string $name): string {
                    $normalized = preg_replace('/\s+/u', ' ', trim($name));
                    $normalized = is_string($normalized) ? $normalized : trim($name);
                    return function_exists('mb_strtolower')
                        ? mb_strtolower($normalized, 'UTF-8')
                        : strtolower($normalized);
                };
                $normalizedSubmittedChildName = $normalizeChildName($submittedChildName);
                $duplicateStmt = $db->prepare(
                    "SELECT service_details FROM reservations
                     WHERE user_id = ? AND service_type = 'Baptism'
                       AND reservation_date = ? AND reservation_time = ?
                       AND status IN ('Pending', 'Under Review', 'Approved', 'Paid')"
                );
                $duplicateStmt->execute([(int) $auth['user_id'], $date, $time]);
                foreach ($duplicateStmt->fetchAll(PDO::FETCH_COLUMN) as $existingDetailsJson) {
                    $existingDetails = json_decode((string) $existingDetailsJson, true);
                    $existingChildName = is_array($existingDetails)
                        ? $normalizeChildName((string) ($existingDetails['child_name'] ?? ''))
                        : '';
                    if ($existingChildName !== '' && $existingChildName === $normalizedSubmittedChildName) {
                        throw new DomainException('A Baptism reservation for this child already exists on this schedule.');
                    }
                }
            }

            if (in_array($data['service_type'], $sharedServiceTypes, true)) {
                $sameBaptismFilter = $isBaptism ? " AND service_type <> 'Baptism'" : '';
                $conflictStmt = $db->prepare(
                    "SELECT reservation_time, service_type
                     FROM reservations
                     WHERE reservation_date = ?
                       AND service_type IN ('Marriage', 'Funeral', 'Baptism', 'Private Mass')
                       {$sameBaptismFilter}
                       AND (
                           status IN ('Pending', 'Under Review', 'Approved')
                           OR (service_type IN ('Funeral', 'Baptism', 'Private Mass') AND status = 'Paid')
                       )"
                );
                $conflictStmt->execute([$date]);
                $targetPeriod = reservationTimePriestPeriod($time);
                $conflict = null;
                while ($conflictRow = $conflictStmt->fetch(PDO::FETCH_ASSOC)) {
                    $existingTime = (string) ($conflictRow['reservation_time'] ?? '');
                    if ($existingTime === '' || reservationTimePriestPeriod($existingTime) !== $targetPeriod) {
                        continue;
                    }
                    $conflict = (string) ($conflictRow['service_type'] ?? 'Reservation');
                    break;
                }
                if ($conflict !== null) {
                    throw new DomainException("This {$targetPeriod} period is already booked for another service ({$conflict}). Please select another available time.");
                }
            }

            if ($isBaptism) {
                $capacityStmt = $db->prepare(
                    "SELECT COUNT(*) FROM reservations
                     WHERE service_type = 'Baptism'
                       AND reservation_date = ? AND reservation_time = ?
                       AND status IN ('Pending', 'Under Review', 'Approved', 'Paid')"
                );
                $capacityStmt->execute([$date, $time]);
                if ((int) $capacityStmt->fetchColumn() >= 20) {
                    throw new DomainException('This Baptism schedule is already full (20/20). Please select another available schedule.');
                }
            }

            $slotQuery = "SELECT id FROM reservations
                          WHERE reservation_date = ? AND reservation_time = ?
                            AND status NOT IN ('Rejected', 'Cancelled')";
            if ($isBaptism) {
                $slotQuery .= " AND service_type <> 'Baptism'";
            }
            $slotQuery .= ' LIMIT 1';
            $check = $db->prepare($slotQuery);
            $check->execute([$date, $time]);
            if ($check->fetch()) {
                throw new DomainException('This date and time slot is already booked.');
            }
        }

        $stmt = $db->prepare(
            'INSERT INTO reservations
             (user_id, service_type, reservation_date, reservation_time, requirements, service_details, intention_name, prayer_intention, payment_amount, payment_method, status, remarks)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
        );
        $stmt->execute([
            (int) $auth['user_id'], $data['service_type'], $date, $time,
            sanitizeString($data['requirements'] ?? ''),
            ($isMarriage || $isFuneral || $isBaptism || $isPrivateMass) ? json_encode($serviceDetails, JSON_UNESCAPED_UNICODE) : null,
            $isMassIntention ? sanitizeString($data['intention_name'] ?? '') : null,
            $isMassIntention ? sanitizeString($data['prayer_intention'] ?? '') : null,
            $isMassIntention ? 100.00 : null,
            $isMassIntention ? 'GCash/Bank' : null,
            $isMarriage
                ? $marriageApprovalDecision['status']
                : ($isMassIntention
                    ? $massIntentionApprovalDecision['status']
                    : (($isFuneral || $isBaptism || $isPrivateMass) ? 'Approved' : 'Under Review')),
            $isMarriage
                ? $marriageApprovalDecision['reason']
                : ($isMassIntention ? $massIntentionApprovalDecision['reason'] : null),
        ]);
        $newId = (int) $db->lastInsertId();

        $uploadedDocumentFields = [];
        foreach ($_FILES as $fieldName => $uploadedFile) {
            if (!is_array($uploadedFile) || !isset($uploadedFile['tmp_name']) || !is_uploaded_file($uploadedFile['tmp_name'])) {
                continue;
            }

            $documentType = (string) $fieldName;
            if (!documentTypeExists($data['service_type'], $documentType)) {
                continue;
            }

            $uploadedDocumentFields[] = $documentType;
            $validation = validateUploadedFile($uploadedFile);
            if (!$validation['valid']) {
                throw new DomainException($validation['error']);
            }

            $baseUploadDir = __DIR__ . '/../../uploads';
            $folderResult = createReservationFolder($newId, $baseUploadDir);
            if (!$folderResult['success']) {
                throw new RuntimeException($folderResult['error']);
            }

            $originalFilename = basename($uploadedFile['name']);
            $storedFilename = $isMassIntention && $documentType === 'payment_receipt'
                ? 'mass-receipt-' . $massIntentionReceiptHash . '.' . getExtensionFromMimeType($validation['mime_type'])
                : generateStoredFilename($originalFilename, $documentType);
            $filePath = getDocumentFilePath($newId, $storedFilename);
            $destination = $baseUploadDir . '/' . $filePath;
            $moveResult = moveUploadedFileSecurely($uploadedFile, $destination);
            if (!$moveResult['success']) {
                throw new RuntimeException($moveResult['error']);
            }
            if (
                $isMassIntention
                && $documentType === 'payment_receipt'
                && !hash_equals($massIntentionReceiptHash, (string) (hash_file('sha256', $destination) ?: ''))
            ) {
                throw new RuntimeException('The saved receipt did not match the validated upload.');
            }
            if (
                $isPrivateMass
                && $documentType === 'valid_id'
                && !hash_equals($privateMassIdHash, (string) (hash_file('sha256', $destination) ?: ''))
            ) {
                throw new RuntimeException('The saved ID did not match the verified upload.');
            }

            $documentStmt = $db->prepare(
                'INSERT INTO reservation_documents
                 (reservation_id, document_name, document_type, original_filename, stored_filename, file_path, mime_type, file_size, status, remarks)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
            );
            $documentRemarks = null;
            if ($isMarriage) {
                $validationResult = $marriageValidationResults[$documentType] ?? [];
                $documentRemarks = trim((string) ($validationResult['reason'] ?? ''));
                if ($documentRemarks === '') {
                    $documentRemarks = ($validationResult['status'] ?? '') === 'verified'
                        ? (($validationResult['validation_source'] ?? '') === 'synthetic-fixture'
                            ? 'LOCAL TEST FIXTURE: automated OCR/identity checks passed; authenticity was not tested.'
                            : ($authenticityVerified
                                ? 'Automated OCR, document-type, and identity checks passed. Official authenticity verification passed.'
                                : 'Automated OCR, document-type, and identity checks passed. Official authenticity is not verified.'))
                        : 'Server OCR validation evidence is missing or expired. Parish review is required.';
                }
            } elseif ($isMassIntention && $documentType === 'payment_receipt') {
                $documentRemarks = massIntentionReceiptDocumentRemarks(
                    $massIntentionReceiptValidation,
                    $massIntentionReceiptHash
                );
            } elseif (
                $isPrivateMass
                && $documentType === 'valid_id'
                && ($privateMassIdEvidence['status'] ?? '') === 'PASS'
            ) {
                $documentRemarks = 'Given-name and surname OCR matching passed against the registered account. ID authenticity was not verified.';
            }
            $documentStatus = (
                $isMarriage && ($marriageValidationResults[$documentType]['status'] ?? '') === 'verified'
            ) || (
                $isPrivateMass
                && $documentType === 'valid_id'
                && ($privateMassIdEvidence['status'] ?? '') === 'PASS'
            )
                ? 'Verified'
                : 'Pending';
            $documentStmt->execute([
                $newId,
                getDocumentTypeName($data['service_type'], $documentType),
                $documentType,
                $originalFilename,
                $storedFilename,
                $filePath,
                $validation['mime_type'],
                (int) $uploadedFile['size'],
                $documentStatus,
                $documentRemarks,
            ]);
        }
        ensureReservationDetailsPdf($db, $newId, __DIR__ . '/../../uploads');
        $db->commit();
        if ($receiptDedupeLockAcquired) $db->query('SELECT RELEASE_LOCK(' . $db->quote($receiptDedupeLockName) . ')');
        if ($lockAcquired) $db->query('SELECT RELEASE_LOCK(' . $db->quote($lockName) . ')');
        if ($availabilityLockAcquired) releaseParishAvailabilityLock($db);
    } catch (DomainException $e) {
        if ($db->inTransaction()) $db->rollBack();
        if ($receiptDedupeLockAcquired) $db->query('SELECT RELEASE_LOCK(' . $db->quote($receiptDedupeLockName) . ')');
        if ($lockAcquired) $db->query('SELECT RELEASE_LOCK(' . $db->quote($lockName) . ')');
        if ($availabilityLockAcquired) releaseParishAvailabilityLock($db);
        errorResponse($e->getMessage(), 409);
    } catch (Throwable $e) {
        if ($db->inTransaction()) $db->rollBack();
        if ($receiptDedupeLockAcquired) $db->query('SELECT RELEASE_LOCK(' . $db->quote($receiptDedupeLockName) . ')');
        if ($lockAcquired) $db->query('SELECT RELEASE_LOCK(' . $db->quote($lockName) . ')');
        if ($availabilityLockAcquired) releaseParishAvailabilityLock($db);
        error_log('Reservation creation failed: ' . $e->getMessage());
        errorResponse('Unable to create the reservation at this time. Please try again later.', 500);
    }
    if ($isMarriage && is_array($_SESSION['marriage_validation_evidence'] ?? null)) {
        unset($_SESSION['marriage_validation_evidence'][$validationStageId]);
    }
    if ($isMassIntention && is_array($_SESSION['mass_intention_receipt_evidence'] ?? null)) {
        unset($_SESSION['mass_intention_receipt_evidence'][$massIntentionValidationStageId]);
    }
    if ($isPrivateMass && is_array($_SESSION['private_mass_id_evidence'] ?? null)) {
        unset($_SESSION['private_mass_id_evidence'][$privateMassIdValidationStageId]);
    }
    $massIntentionAutoApproved = $isMassIntention && $massIntentionApprovalDecision['status'] === 'Approved';
    $funeralAutoApproved = $isFuneral;
    $baptismAutoApproved = $isBaptism;
    $privateMassAutoApproved = $isPrivateMass;
    $adminReservationMessage = $isMarriage && $marriageApprovalDecision['status'] === 'Approved'
        ? "{$auth['fullname']}'s Marriage reservation for {$date} was automatically approved."
        : ($massIntentionAutoApproved
            ? "{$auth['fullname']}'s Mass Intention reservation for {$date} was automatically approved after receipt OCR validation."
            : ($funeralAutoApproved
                ? "{$auth['fullname']}'s Funeral reservation for {$date} was automatically approved."
                : ($baptismAutoApproved
                    ? "{$auth['fullname']}'s Baptism reservation for {$date} was automatically approved."
                    : ($privateMassAutoApproved
                        ? "{$auth['fullname']}'s Private Mass reservation for {$date} was automatically approved after ID name verification."
                        : "{$auth['fullname']} submitted a {$data['service_type']} reservation for {$date}."))));
    notifyAdmins(
        $db,
        'reservation',
        $isMarriage && $marriageApprovalDecision['status'] === 'Approved'
            ? 'Marriage reservation automatically approved'
            : ($massIntentionAutoApproved
                ? 'Mass Intention reservation automatically approved'
                : ($funeralAutoApproved
                    ? 'Funeral reservation automatically approved'
                    : ($baptismAutoApproved
                        ? 'Baptism reservation automatically approved'
                        : ($privateMassAutoApproved
                            ? 'Private Mass reservation automatically approved'
                            : 'New reservation request')))),
        $adminReservationMessage,
        '/admin/reservations',
        'reservation',
        $newId
    );

    if (
        ($isMarriage && $marriageApprovalDecision['status'] === 'Approved')
        || $massIntentionAutoApproved
        || $funeralAutoApproved
        || $baptismAutoApproved
        || $privateMassAutoApproved
    ) {
        notifyReservationStatusChange($db, $newId, 'Approved');
    } else {
        notifyReservationSubmitted(
            $db,
            $newId,
            (int) $auth['user_id'],
            $data['service_type'],
            $date
        );
    }

    // Send SMS notification to user
    $phoneStmt = $db->prepare('SELECT phone FROM users WHERE id = ? LIMIT 1');
    $phoneStmt->execute([(int) $auth['user_id']]);
    $userPhone = (string) ($phoneStmt->fetchColumn() ?: '');
    if ($userPhone) {
        if ($isMarriage && $marriageApprovalDecision['status'] === 'Approved') {
            $smsMessage = "Holy Family Parish: Your Marriage reservation has been automatically approved for {$date} at {$time}. Reservation ID: {$newId}. Please contact the parish office for payment instructions.";
        } elseif ($massIntentionAutoApproved) {
            $smsMessage = "Holy Family Parish: Your Mass Intention reservation has been approved for {$date} at {$time}. Reservation ID: {$newId}. Receipt OCR validation does not confirm funds received; the parish office will confirm payment.";
        } elseif ($funeralAutoApproved) {
            $reservationDate = DateTimeImmutable::createFromFormat('!Y-m-d', $date, parishTimezone());
            $approvalDate = parishToday();
            $advanceDays = $reservationDate && $reservationDate >= $approvalDate
                ? (int) $approvalDate->diff($reservationDate)->days
                : 0;
            $deadline = $approvalDate->modify('+' . (int) floor($advanceDays * 0.5) . ' days');
            $smsMessage = "Holy Family Parish: Your Funeral reservation has been approved for {$date} at {$time}. Reservation ID: {$newId}. You can now visit our office to settle your payment. Due of Payment until {$deadline->format('M j, Y')}. Please settle your payment by the deadline to confirm your reservation. Thank you.";
        } elseif ($baptismAutoApproved) {
            $reservationDate = DateTimeImmutable::createFromFormat('!Y-m-d', $date, parishTimezone());
            $approvalDate = parishToday();
            $advanceDays = $reservationDate && $reservationDate >= $approvalDate
                ? (int) $approvalDate->diff($reservationDate)->days
                : 0;
            $deadline = $approvalDate->modify('+' . (int) floor($advanceDays * 0.6) . ' days');
            $smsMessage = "Holy Family Parish: Your Baptism reservation has been approved for {$date} at {$time}. Reservation ID: {$newId}. You can now visit our office to settle your payment. Due of Payment until {$deadline->format('M j, Y')}. Please settle your payment by the deadline to confirm your reservation. Thank you.";
        } elseif ($privateMassAutoApproved) {
            $reservationDate = DateTimeImmutable::createFromFormat('!Y-m-d', $date, parishTimezone());
            $approvalDate = parishToday();
            $deadline = $approvalDate->modify('+7 days');
            if ($reservationDate && $reservationDate < $deadline) {
                $deadline = $reservationDate;
            }
            $smsMessage = "Holy Family Parish: Your Private Mass reservation has been approved for {$date} at {$time}. Reservation ID: {$newId}. You can now visit our office to settle your payment. Due of Payment until {$deadline->format('M j, Y')}. Please settle your payment by the deadline to confirm your reservation. Thank you.";
        } else {
            $smsMessage = "Holy Family Parish: Your {$data['service_type']} reservation request for {$date} has been received and is under review.";
        }
        sendSMS($db, (int) $auth['user_id'], $userPhone, $smsMessage);
    }

    logSystemAction($db, (int) $auth['user_id'], 'Reservation Created', 'Reservation', "Submitted a {$data['service_type']} reservation.", 'Reservation', $newId);
    if ($isMarriage && $marriageApprovalDecision['status'] === 'Approved') {
        logSystemAction(
            $db,
            (int) $auth['user_id'],
            'Automatic Marriage Approval',
            'Reservation',
            "Marriage reservation #{$newId} was automatically approved after server-side validation.",
            'Reservation',
            $newId
        );
    } elseif ($massIntentionAutoApproved) {
        logSystemAction(
            $db,
            (int) $auth['user_id'],
            'Automatic Mass Intention Approval',
            'Reservation',
            "Mass Intention reservation #{$newId} was automatically approved after server-side receipt OCR validation. Actual payment settlement was not verified.",
            'Reservation',
            $newId
        );
    } elseif ($funeralAutoApproved) {
        logSystemAction(
            $db,
            (int) $auth['user_id'],
            'Automatic Funeral Approval',
            'Reservation',
            "Funeral reservation #{$newId} was automatically approved after information and availability validation.",
            'Reservation',
            $newId
        );
    } elseif ($baptismAutoApproved) {
        logSystemAction(
            $db,
            (int) $auth['user_id'],
            'Automatic Baptism Approval',
            'Reservation',
            "Baptism reservation #{$newId} was automatically approved after information, document upload, and availability validation.",
            'Reservation',
            $newId
        );
    } elseif ($privateMassAutoApproved) {
        logSystemAction(
            $db,
            (int) $auth['user_id'],
            'Automatic Private Mass Approval',
            'Reservation',
            "Private Mass reservation #{$newId} was automatically approved after server-side ID name and availability validation.",
            'Reservation',
            $newId
        );
    }

    successResponse(
        [
            'id' => $newId,
            'status' => $isMarriage
                ? $marriageApprovalDecision['status']
                : ($isMassIntention
                    ? $massIntentionApprovalDecision['status']
                    : (($funeralAutoApproved || $baptismAutoApproved || $privateMassAutoApproved) ? 'Approved' : 'Under Review')),
            'validation_reason' => $isMarriage
                ? $marriageApprovalDecision['reason']
                : ($isMassIntention ? $massIntentionApprovalDecision['reason'] : null),
        ],
        $isMarriage && $marriageApprovalDecision['status'] === 'Approved'
            ? 'Marriage reservation submitted and automatically approved.'
            : ($massIntentionAutoApproved
                ? 'Mass Intention reservation submitted and automatically approved. Receipt OCR does not confirm payment settlement.'
                : ($funeralAutoApproved
                    ? 'Funeral reservation submitted and automatically approved.'
                    : ($baptismAutoApproved
                        ? 'Baptism reservation submitted and automatically approved.'
                        : ($privateMassAutoApproved
                            ? 'Private Mass reservation submitted and automatically approved after ID name verification.'
                            : 'Reservation submitted successfully.')))),
        201
    );
}

if ($_SERVER['REQUEST_METHOD'] === 'PATCH') {
    $data = getJsonInput();
    $id = (int) ($data['id'] ?? 0);
    if (($data['action'] ?? '') === 'revalidate_marriage') {
        if ($id <= 0) {
            errorResponse('Invalid reservation update.', 422);
        }
        revalidateMarriageReservation(
            $db,
            $auth,
            $id,
            strtolower(trim((string) ($data['validation_stage_id'] ?? '')))
        );
    }
    $status = $data['status'] ?? '';
    $remarks = sanitizeString($data['remarks'] ?? '');

    if ($id <= 0 || !in_array($status, allowedStatuses(), true)) {
        errorResponse('Invalid reservation update.', 422);
    }
    if ($status === 'Rejected' && trim((string) ($data['remarks'] ?? '')) === '') {
        errorResponse('A rejection reason is required.', 422, ['remarks' => 'Please provide a rejection reason.']);
    }

    $stmt = $db->prepare('SELECT id, user_id, service_type, status, reservation_date, reservation_time, intention_name, service_details, remarks FROM reservations WHERE id = ?');
    $stmt->execute([$id]);
    $reservation = $stmt->fetch(PDO::FETCH_ASSOC);
    
    if (!$reservation) {
        errorResponse('Reservation not found.', 404);
    }

    $previousStatus = (string) $reservation['status'];
    $isFuneralReservation = $reservation['service_type'] === 'Funeral';
    $isMarriageReservation = $reservation['service_type'] === 'Marriage';
    $isBaptismReservation = $reservation['service_type'] === 'Baptism';
    $isMassIntentionReservation = $reservation['service_type'] === 'Mass Intention';
    $isPrivateMassReservation = $reservation['service_type'] === 'Private Mass';
    if (
        $isMarriageReservation
        && $status !== $previousStatus
        && !isAllowedMarriageReservationTransition($previousStatus, (string) $status, $isAdmin)
    ) {
        errorResponse('This Marriage reservation status transition is not allowed.', 422);
    }
    if (
        $isMassIntentionReservation
        && $status !== $previousStatus
        && !isAllowedMassIntentionReservationTransition($previousStatus, (string) $status, $isAdmin)
    ) {
        errorResponse('This Mass Intention reservation status transition is not allowed.', 422);
    }
    if ($isFuneralReservation && $status !== $previousStatus) {
        if ($status === 'Approved') {
            errorResponse('Funeral reservations are automatically approved after submission.', 409);
        }
        if ($status === 'Paid' && (!$isAdmin || $previousStatus !== 'Approved')) {
            errorResponse('Only an administrator can mark an approved Funeral reservation as paid.', 409);
        }
    }
    if ($isBaptismReservation && $status !== $previousStatus) {
        if ($status === 'Approved') {
            errorResponse('Baptism reservations are automatically approved after submission.', 409);
        }
        if ($status === 'Paid' && (!$isAdmin || $previousStatus !== 'Approved')) {
            errorResponse('Only an administrator can mark an approved Baptism reservation as paid.', 409);
        }
    }
    if (
        $isPrivateMassReservation
        && $status !== $previousStatus
        && !isAllowedPrivateMassReservationTransition($previousStatus, (string) $status, $isAdmin)
    ) {
        if ($status === 'Approved') {
            errorResponse('Private Mass reservations are automatically approved after ID and availability validation.', 409);
        }
        if ($status === 'Paid') {
            errorResponse('Only an administrator can mark an approved Private Mass reservation as paid.', 409);
        }
        if ($status === 'Completed') {
            errorResponse('Only an administrator can complete a paid Private Mass reservation.', 409);
        }
    }
    if ($isMarriageReservation && $status === 'Cancelled' && trim((string) ($data['remarks'] ?? '')) === '') {
        errorResponse('A cancellation reason is required.', 422, ['remarks' => 'Please provide a cancellation reason.']);
    }
    if ($isMassIntentionReservation && $status === 'Cancelled' && trim((string) ($data['remarks'] ?? '')) === '') {
        errorResponse('A cancellation reason is required.', 422, ['remarks' => 'Please provide a cancellation reason.']);
    }
    if (!$isAdmin) {
        if ((int) $reservation['user_id'] !== (int) $auth['user_id']) {
            errorResponse('You do not have permission to update this reservation.', 403);
        }
        if ($status !== 'Cancelled') {
            errorResponse('Parishioners can only cancel reservations.', 403);
        }
        if (!in_array($previousStatus, ['Pending', 'Under Review'], true)) {
            errorResponse('Only reservations under review can be cancelled by parishioners.', 422);
        }
    }

    $statusChanged = $status !== $previousStatus;
    $remarksValue = $isAdmin
        ? ($remarks ?: null)
        : (($isMarriageReservation || $isMassIntentionReservation) && $status === 'Cancelled'
            ? $remarks
            : $reservation['remarks']);

    if ($status === 'Approved' && $statusChanged && !$isFuneralReservation) {
        if (!areRequiredDocumentsVerified($db, $id, $reservation['service_type'])) {
            $summary = getReservationDocumentSummary($db, $id, $reservation['service_type']);
            errorResponse(
                'All required documents must be verified before approving this reservation. ' .
                "Verified: {$summary['verified']}/{$summary['total_required']}, " .
                "Rejected: {$summary['rejected']}, " .
                "Missing: {$summary['missing']}.",
                422
            );
        }
    }
    if ($isFuneralReservation && $status === 'Completed' && $statusChanged
        && !areRequiredDocumentsVerified($db, $id, 'Funeral')) {
        $summary = getReservationDocumentSummary($db, $id, 'Funeral');
        errorResponse(
            'All applicable Funeral requirements must be verified before completing this reservation. ' .
            "Verified: {$summary['verified']}/{$summary['total_required']}, " .
            "Rejected: {$summary['rejected']}, Missing: {$summary['missing']}.",
            422
        );
    }

    if ($isMarriageReservation && $statusChanged) {
        $cancellationLockAcquired = false;
        try {
            $db->beginTransaction();
            if ($status === 'Cancelled') {
                $cancellationLockAcquired = acquireParishAvailabilityLock($db);
                if (!$cancellationLockAcquired) {
                    throw new RuntimeException('Parish availability is being updated. Please try again.');
                }
            }
            $upd = $db->prepare(
                'UPDATE reservations SET status = ?, remarks = ?
                 WHERE id = ? AND status = ?'
            );
            $upd->execute([$status, $remarksValue, $id, $previousStatus]);
            if ($upd->rowCount() !== 1) {
                throw new DomainException('This reservation changed before your update could be saved. Refresh the list and try again.');
            }
            if ($status === 'Completed') {
                createReservationRecordIfMissing($db, $id);
            }
            $db->commit();
        } catch (DomainException $e) {
            if ($db->inTransaction()) $db->rollBack();
            if ($cancellationLockAcquired) releaseParishAvailabilityLock($db);
            errorResponse($e->getMessage(), 409);
        } catch (Throwable $e) {
            if ($db->inTransaction()) $db->rollBack();
            if ($cancellationLockAcquired) releaseParishAvailabilityLock($db);
            error_log('Marriage reservation status update failed: ' . $e->getMessage());
            errorResponse('Unable to update the Marriage reservation at this time. Please try again later.', 500);
        }
        if ($cancellationLockAcquired) releaseParishAvailabilityLock($db);
    } elseif ($isMassIntentionReservation && $statusChanged) {
        $massCancellationLockAcquired = false;
        $massCancellationLockName = 'mass_intention:' . $reservation['reservation_date'] . ':' . normalizeTime((string) $reservation['reservation_time']);
        try {
            $db->beginTransaction();
            if ($status === 'Cancelled') {
                $lockStmt = $db->prepare('SELECT GET_LOCK(?, 10)');
                $lockStmt->execute([$massCancellationLockName]);
                $massCancellationLockAcquired = (int) $lockStmt->fetchColumn() === 1;
                if (!$massCancellationLockAcquired) {
                    throw new RuntimeException('The selected Mass schedule is being updated. Please try again.');
                }
            }
            $upd = $db->prepare(
                'UPDATE reservations SET status = ?, remarks = ?
                 WHERE id = ? AND status = ?'
            );
            $upd->execute([$status, $remarksValue, $id, $previousStatus]);
            if ($upd->rowCount() !== 1) {
                throw new DomainException('This reservation changed before your update could be saved. Refresh the list and try again.');
            }
            if ($status === 'Completed') {
                createReservationRecordIfMissing($db, $id);
            }
            $db->commit();
        } catch (DomainException $e) {
            if ($db->inTransaction()) $db->rollBack();
            if ($massCancellationLockAcquired) $db->query('SELECT RELEASE_LOCK(' . $db->quote($massCancellationLockName) . ')');
            errorResponse($e->getMessage(), 409);
        } catch (Throwable $e) {
            if ($db->inTransaction()) $db->rollBack();
            if ($massCancellationLockAcquired) $db->query('SELECT RELEASE_LOCK(' . $db->quote($massCancellationLockName) . ')');
            error_log('Mass Intention reservation status update failed: ' . $e->getMessage());
            errorResponse('Unable to update the Mass Intention reservation at this time. Please try again later.', 500);
        }
        if ($massCancellationLockAcquired) $db->query('SELECT RELEASE_LOCK(' . $db->quote($massCancellationLockName) . ')');
    } else {
        $ownerGuard = $isAdmin
            ? ' AND status = ?'
            : " AND user_id = ? AND status IN ('Pending', 'Under Review')";
        $upd = $db->prepare("UPDATE reservations SET status = ?, remarks = ? WHERE id = ?{$ownerGuard}");
        $updateParams = [$status, $remarksValue, $id];
        if ($isAdmin) {
            $updateParams[] = $previousStatus;
        } else {
            $updateParams[] = (int) $auth['user_id'];
        }
        $upd->execute($updateParams);
        if ($statusChanged && $upd->rowCount() !== 1) {
            errorResponse('This reservation changed before your update could be saved. Refresh the list and try again.', 409);
        }

        if ($status === 'Completed' && $statusChanged) {
            createReservationRecordIfMissing($db, $id);
        }
    }

    // A decision notification is created only after a real status transition.
    if ($statusChanged) {
        notifyReservationStatusChange($db, $id, $status);
        if (!$isAdmin && $status === 'Cancelled') {
            notifyAdminsOfReservationCancellation($db, $id);
        }
    }

    // Send SMS only when status actually changes
    if ($statusChanged) {
        $smsStmt = $db->prepare('SELECT user_id, phone FROM reservations r JOIN users u ON r.user_id = u.id WHERE r.id = ?');
        $smsStmt->execute([$id]);
        $reservationUser = $smsStmt->fetch(PDO::FETCH_ASSOC);

        if ($reservationUser && $reservationUser['phone']) {
            $serviceLabel = (string) $reservation['service_type'];
            $resDate = (string) $reservation['reservation_date'];
            $resTime = (string) $reservation['reservation_time'];

            if ($status === 'Cancelled') {
                $smsMessages = [
                    'Cancelled' => "Holy Family Parish: Your {$serviceLabel} reservation for {$resDate} at {$resTime} has been cancelled. Reservation ID: {$id}."
                        . ($isMarriageReservation && $remarks !== '' ? " Reason: {$remarks}" : ''),
                ];
            } elseif ($serviceLabel === 'Mass Intention') {
                // Mass Intention uses its own dedicated wording, not the generic reservation message.
                $massIntentionLabel = (string) ($reservation['intention_name'] ?: 'Mass Intention');
                $smsMessages = [
                    'Approved' => "Holy Family Parish: Your Mass Intention reservation has been approved for {$resDate} at {$resTime}. Reservation ID: {$id}. Thank you.",
                    'Completed' => "Holy Family Parish: Your Mass Intention reservation for {$resDate} at {$resTime} has been marked completed. Reservation ID: {$id}.",
                    'Rejected' => "Holy Family Parish: Your Mass Intention reservation has been rejected." . ($remarks !== '' ? " Reason: {$remarks}." : '') . " Reservation ID: {$id}.",
                ];
            } elseif ($serviceLabel === 'Funeral') {
                $reservationDate = DateTimeImmutable::createFromFormat('!Y-m-d', $resDate, parishTimezone());
                $approvalDate = parishToday();
                $advanceDays = $reservationDate && $reservationDate >= $approvalDate
                    ? (int) $approvalDate->diff($reservationDate)->days
                    : 0;
                $deadline = $approvalDate->modify('+' . (int) floor($advanceDays * 0.5) . ' days');

                $smsMessages = [
                    'Approved' => "Holy Family Parish: Your Funeral reservation has been approved for {$resDate} at {$resTime}. Reservation ID: {$id}. You can now visit our office to settle your payment. Due of Payment until {$deadline->format('M j, Y')}. Please settle your payment by the deadline to confirm your reservation. Thank you.",
                    'Paid' => "Holy Family Parish: Your payment has been confirmed. Your Funeral reservation is confirmed for {$resDate} at {$resTime}. Please arrive at least 30 minutes before your scheduled time. Thank you.",
                    'Rejected' => "Holy Family Parish: Your Funeral reservation has been rejected." . ($remarks !== '' ? " Reason: {$remarks}." : '') . " Reservation ID: {$id}.",
                ];
            } elseif ($serviceLabel === 'Baptism') {
                $reservationDate = DateTimeImmutable::createFromFormat('!Y-m-d', $resDate, parishTimezone());
                $approvalDate = parishToday();
                $advanceDays = $reservationDate && $reservationDate >= $approvalDate
                    ? (int) $approvalDate->diff($reservationDate)->days
                    : 0;
                $deadline = $approvalDate->modify('+' . (int) floor($advanceDays * 0.6) . ' days');

                $smsMessages = [
                    'Approved' => "Holy Family Parish: Your Baptism reservation has been approved for {$resDate} at {$resTime}. Reservation ID: {$id}. You can now visit our office to settle your payment. Due of Payment until {$deadline->format('M j, Y')}. Please settle your payment by the deadline to confirm your reservation. Thank you.",
                    'Paid' => "Holy Family Parish: Your payment has been confirmed. Your Baptism reservation is confirmed for {$resDate} at {$resTime}. Please arrive at least 30 minutes before your scheduled time for seminar. Thank you!",
                    'Rejected' => "Holy Family Parish: Your Baptism reservation has been rejected." . ($remarks !== '' ? " Reason: {$remarks}." : '') . " Reservation ID: {$id}.",
                ];
            } elseif ($serviceLabel === 'Marriage') {
                $reservationDate = DateTimeImmutable::createFromFormat('!Y-m-d', $resDate, parishTimezone());
                $approvalDate = parishToday();
                $twoMonthsFromApproval = $approvalDate->modify('+2 months');

                if ($reservationDate && $reservationDate >= $twoMonthsFromApproval) {
                    $advanceDays = (int) $approvalDate->diff($reservationDate)->days;
                    $deadline = $approvalDate->modify('+' . (int) floor($advanceDays / 2) . ' days');
                    $paymentGuidance = 'You can now visit our office to settle your payment. Due of Payment until ' . $deadline->format('M j, Y') . ' , or the reservation will be cancelled.';
                } else {
                    $oneWeekDeadline = $approvalDate->modify('+7 days');
                    if ($reservationDate && $reservationDate < $oneWeekDeadline) {
                        $oneWeekDeadline = $reservationDate;
                    }
                    $paymentGuidance = 'You can now visit our office to settle your payment. Due of Payment until ' . $oneWeekDeadline->format('M j, Y') . ' , or the reservation will be cancelled.';
                }

                $smsMessages = [
                    'Approved' => "Holy Family Parish: Your Marriage reservation has been approved for {$resDate} at {$resTime}. Reservation ID: {$id}.{$paymentGuidance} Thank you.",
                    'Paid' => "Holy Family Parish: Your payment has been confirmed. Your Marriage reservation is confirmed for {$resDate} at {$resTime}. Please arrive at least 30 minutes before your scheduled time. Thank you!",
                    'Rejected' => "Holy Family Parish: Your Marriage reservation has been rejected." . ($remarks !== '' ? " Reason: {$remarks}." : '') . " Reservation ID: {$id}.",
                    'Completed' => "Holy Family Parish: Your Marriage reservation for {$resDate} at {$resTime} has been completed. Reservation ID: {$id}.",
                ];
            } elseif ($serviceLabel === 'Private Mass') {
                $reservationDate = DateTimeImmutable::createFromFormat('!Y-m-d', $resDate, parishTimezone());
                $approvalDate = parishToday();
                $deadline = $approvalDate->modify('+7 days');
                if ($reservationDate && $reservationDate < $deadline) {
                    $deadline = $reservationDate;
                }

                $smsMessages = [
                    'Approved' => "Holy Family Parish: Your Private Mass reservation has been approved for {$resDate} at {$resTime}. Reservation ID: {$id}. You can now visit our office to settle your payment. Due of Payment until {$deadline->format('M j, Y')}. Please settle your payment by the deadline to confirm your reservation. Thank you.",
                    'Paid' => "Holy Family Parish: Your payment has been confirmed. Your Private Mass reservation is confirmed for {$resDate} at {$resTime}. Thank you!",
                    'Rejected' => "Holy Family Parish: Your Private Mass reservation has been rejected." . ($remarks !== '' ? " Reason: {$remarks}." : '') . " Reservation ID: {$id}.",
                ];
            } else {
                $smsMessages = [
                    'Approved' => "Holy Family Parish: Your {$serviceLabel} reservation has been approved for {$resDate} at {$resTime}. Reservation ID: {$id}. You can now visit our office to settle your payment. Due of Payment until {$deadline->format('M j, Y')}. Please settle your payment by the deadline to confirm your reservation. Thank you.",
                    'Paid' => "Holy Family Parish: Your payment has been confirmed. Your {$serviceLabel} reservation is confirmed for {$resDate} at {$resTime}. Thank you!",
                    'Rejected' => "Holy Family Parish: Your {$serviceLabel} reservation has been rejected." . ($remarks !== '' ? " Reason: {$remarks}." : '') . " Reservation ID: {$id}.",
                ];
            }

            if (isset($smsMessages[$status])) {
                sendSMS($db, (int) $reservationUser['user_id'], $reservationUser['phone'], $smsMessages[$status]);
            }
        }
    }

    if ($statusChanged) {
        logSystemAction($db, (int) $auth['user_id'], "$status Reservation", 'Reservation', "$status {$reservation['service_type']} reservation #{$id}.", 'Reservation', $id);
    }

    successResponse(
        ['id' => $id, 'status' => $status, 'remarks' => $remarksValue],
        "Reservation $status."
    );
}

errorResponse('Method not allowed.', 405);
