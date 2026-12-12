<?php

require_once __DIR__ . '/../../config/init.php';
require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../../utils/response.php';
require_once __DIR__ . '/../../utils/validation.php';
require_once __DIR__ . '/../../utils/certificate_availability.php';
require_once __DIR__ . '/../../utils/notifications.php';
require_once __DIR__ . '/../../utils/sms.php';
require_once __DIR__ . '/../../utils/system_logs.php';
require_once __DIR__ . '/../../middleware/auth.php';

$auth = requireAuth();
$db = getDB();
$isAdmin = ($auth['role'] ?? '') === 'admin';
$certificateTypes = [
    'Certificate of Marriage',
    'Certificate of Death/Burial',
    'Certificate of Baptism',
    'Certificate of Confirmation',
];

function validClaimingDate(string $date): bool
{
    $parsed = DateTimeImmutable::createFromFormat('!Y-m-d', $date, parishTimezone());
    return $parsed !== false && $parsed->format('Y-m-d') === $date;
}

function certificateRequestLabel(int $id): string
{
    return 'CRT-' . str_pad((string) $id, 5, '0', STR_PAD_LEFT);
}

function sendCertificateSmsDeduplicated(PDO $db, int $userId, string $phone, string $message): void
{
    $check = $db->prepare(
        "SELECT id FROM sms_logs
         WHERE user_id = ? AND phone_number = ? AND message = ?
         LIMIT 1"
    );
    $check->execute([$userId, $phone, $message]);
    if ($check->fetch()) {
        return;
    }
    sendSMS($db, $userId, $phone, $message);
}

if ($_SERVER['REQUEST_METHOD'] === 'GET') {
    $status = trim((string) ($_GET['status'] ?? ''));
    $search = trim((string) ($_GET['search'] ?? ''));
    if ($isAdmin) {
        $sql = 'SELECT c.*, u.fullname AS account_fullname, u.email, u.phone AS account_phone
                FROM certificate_requests c
                JOIN users u ON u.id = c.user_id
                WHERE 1=1';
        $params = [];
        if (in_array($status, ['Pending', 'Approved', 'Completed', 'Cancelled'], true)) {
            $sql .= ' AND c.status = ?';
            $params[] = $status;
        }
        if ($search !== '') {
            $sql .= ' AND (c.fullname LIKE ? OR c.phone LIKE ? OR u.email LIKE ? OR c.certificate_type LIKE ?)';
            $term = '%' . $search . '%';
            array_push($params, $term, $term, $term, $term);
        }
        $sql .= ' ORDER BY c.created_at DESC, c.id DESC';
        $stmt = $db->prepare($sql);
        $stmt->execute($params);
    } else {
        $sql = 'SELECT c.* FROM certificate_requests c WHERE c.user_id = ?';
        $params = [(int) $auth['user_id']];
        if (in_array($status, ['Pending', 'Approved', 'Completed', 'Cancelled'], true)) {
            $sql .= ' AND c.status = ?';
            $params[] = $status;
        }
        $sql .= ' ORDER BY c.created_at DESC, c.id DESC';
        $stmt = $db->prepare($sql);
        $stmt->execute($params);
    }
    $items = $stmt->fetchAll(PDO::FETCH_ASSOC);
    foreach ($items as &$item) {
        $item['reference_number'] = certificateRequestLabel((int) $item['id']);
    }
    successResponse(['requests' => $items, 'certificate_types' => $certificateTypes]);
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if ($isAdmin) {
        errorResponse('Admins cannot submit certificate requests.', 403);
    }
    $data = getJsonInput();
    $errors = validateRequired(['fullname', 'phone', 'address', 'certificate_type', 'claiming_date'], $data);
    $certificateType = trim((string) ($data['certificate_type'] ?? ''));
    $claimingDate = trim((string) ($data['claiming_date'] ?? ''));
    $holidayMessage = 'The selected date is unavailable due to a holiday or parish closure. Please choose another date.';
    if (!in_array($certificateType, $certificateTypes, true)) {
        $errors['certificate_type'] = 'Please choose a valid certificate type.';
    }
    if (!validClaimingDate($claimingDate)) {
        $errors['claiming_date'] = 'Please choose a valid claiming date.';
    } elseif ($claimingDate < parishNow()->format('Y-m-d')) {
        $errors['claiming_date'] = 'Past dates cannot be selected.';
    }
    if (!validatePhilippinePhone((string) ($data['phone'] ?? ''))) {
        $errors['phone'] = 'Please enter a valid Philippine mobile number.';
    }
    if ($errors) {
        errorResponse('Validation failed.', 422, $errors);
    }
    if (parishHolidayIsRestricted($db, 'Certificate', $claimingDate)) {
        errorResponse($holidayMessage, 422, ['claiming_date' => $holidayMessage]);
    }

    $profileStmt = $db->prepare('SELECT fullname, phone, address FROM users WHERE id = ? LIMIT 1');
    $profileStmt->execute([(int) $auth['user_id']]);
    $profile = $profileStmt->fetch(PDO::FETCH_ASSOC);
    if (!$profile) {
        errorResponse('Parishioner account not found.', 401);
    }

    $fullname = trim((string) ($profile['fullname'] ?: $data['fullname']));
    $phone = trim((string) ($profile['phone'] ?: $data['phone']));
    $address = trim((string) ($profile['address'] ?: $data['address']));

    $availabilityLockAcquired = false;
    try {
        $availabilityLockAcquired = acquireParishAvailabilityLock($db);
        if (!$availabilityLockAcquired) {
            throw new RuntimeException('Certificate request availability is busy. Please try again.');
        }
        $db->beginTransaction();
        $date = new DateTimeImmutable($claimingDate, parishTimezone());
        $availability = certificateDateStatuses($db, $date, $date, parishNow())[$claimingDate];
        if ($availability['status'] !== 'available') {
            if ($availability['holiday_name'] !== '') throw new DomainException($holidayMessage);
            throw new DomainException('The selected claiming date is no longer available. Please choose another date.');
        }

        $stmt = $db->prepare(
            'INSERT INTO certificate_requests
             (user_id, fullname, phone, address, certificate_type, claiming_date, status)
             VALUES (?, ?, ?, ?, ?, ?, ?)'
        );
        $stmt->execute([
            (int) $auth['user_id'], sanitizeString($fullname), sanitizeString($phone),
            sanitizeString($address), $certificateType, $claimingDate, 'Pending',
        ]);
        $id = (int) $db->lastInsertId();
        $db->commit();
        releaseParishAvailabilityLock($db);
        $availabilityLockAcquired = false;
    } catch (DomainException $e) {
        if ($db->inTransaction()) $db->rollBack();
        if ($availabilityLockAcquired) releaseParishAvailabilityLock($db);
        errorResponse($e->getMessage(), 422, ['claiming_date' => $e->getMessage()]);
    } catch (PDOException $e) {
        if ($db->inTransaction()) $db->rollBack();
        if ($availabilityLockAcquired) releaseParishAvailabilityLock($db);
        error_log('Certificate request insert failed: ' . $e->getMessage());
        errorResponse('The certificate request could not be saved.', 500);
    } catch (Throwable $e) {
        if ($db->inTransaction()) $db->rollBack();
        if ($availabilityLockAcquired) releaseParishAvailabilityLock($db);
        error_log('Certificate request availability failed: ' . $e->getMessage());
        errorResponse($e->getMessage(), 409);
    }

    sleep(5);

    $dateLabel = (new DateTimeImmutable($claimingDate, parishTimezone()))->format('F j, Y');
    $reference = certificateRequestLabel($id);
    $availabilityLockAcquired = false;
    try {
        $availabilityLockAcquired = acquireParishAvailabilityLock($db);
        if (!$availabilityLockAcquired) {
            throw new RuntimeException('Parish availability is being updated.');
        }
        $appointmentStatus = appointmentDateStatuses($db, $date, $date, parishNow())[$claimingDate];
        $closed = getActiveParishClosures($db, 'Certificate', $claimingDate) !== []
            || $appointmentStatus['status'] === 'closed'
            || $appointmentStatus['holiday_name'] !== '';
        if (!$closed) {
            $update = $db->prepare(
                "UPDATE certificate_requests
                 SET status = 'Approved', approved_at = NOW(), updated_at = NOW()
                 WHERE id = ? AND status = 'Pending'"
            );
            $update->execute([$id]);
            $approved = $update->rowCount() === 1;
        } else {
            $approved = false;
        }
        releaseParishAvailabilityLock($db);
        $availabilityLockAcquired = false;
    } catch (Throwable $e) {
        if ($availabilityLockAcquired) releaseParishAvailabilityLock($db);
        error_log('Certificate approval recheck failed: ' . $e->getMessage());
        notifyAdmins($db, 'certificate_request', 'Certificate request needs review',
            "{$reference} remains pending because its availability could not be rechecked.",
            '/admin/certificate-requests', 'certificate_request', $id);
        errorResponse("{$reference} was saved as Pending, but automatic approval could not be completed. Contact the parish office.", 503);
    }

    if (!$approved) {
        $statusStmt = $db->prepare('SELECT status FROM certificate_requests WHERE id = ?');
        $statusStmt->execute([$id]);
        $currentStatus = $statusStmt->fetchColumn();
        if ($currentStatus === 'Pending' && $closed) {
            notifyAdmins($db, 'certificate_request', 'Certificate request needs review',
                "{$reference} remains pending because a parish closure was added for {$dateLabel}.",
                '/admin/certificate-requests', 'certificate_request', $id);
        }
        successResponse([
            'id' => $id,
            'reference_number' => $reference,
            'status' => $currentStatus,
            'certificate_type' => $certificateType,
            'claiming_date' => $claimingDate,
        ], $currentStatus === 'Pending'
            ? 'The request remains pending because the claiming date is now closed. Please contact the parish office.'
            : 'The request status changed before automatic approval.');
    }

    notifyAdmins(
        $db,
        'certificate_request',
        'Certificate Request Approved',
        "{$fullname} submitted {$certificateType}. Claiming date: {$dateLabel}. It was automatically approved.",
        '/admin/certificate-requests',
        'certificate_request',
        $id
    );

    if (userWantsAppointmentUpdates($db, (int) $auth['user_id'])) {
        createNotification(
            $db,
            (int) $auth['user_id'],
            'certificate_request_approved',
            'Certificate Request Approved',
            "Your {$certificateType} request ({$reference}) was approved for claiming on {$dateLabel}.",
            '/certificate-requests',
            'certificate_request',
            $id
        );

        $sms = "Holy Family Parish: {$fullname}, your {$certificateType} request ({$reference}) has been approved for claiming on {$dateLabel}. Request approval status: Approved. If a representative will claim the certificate on your behalf, please bring an authorization letter.";
        sendCertificateSmsDeduplicated($db, (int) $auth['user_id'], $phone, $sms);
    }

    logSystemAction(
        $db,
        (int) $auth['user_id'],
        'Certificate Request Approved',
        'Certificate Request',
        "Automatically approved {$certificateType} request {$reference} for claiming on {$claimingDate}.",
        'Certificate Request',
        $id
    );

    successResponse([
        'id' => $id,
        'reference_number' => $reference,
        'status' => 'Approved',
        'certificate_type' => $certificateType,
        'claiming_date' => $claimingDate,
    ], 'Certificate request submitted and approved.', 201);
}

if ($_SERVER['REQUEST_METHOD'] === 'PATCH') {
    if (!$isAdmin) {
        errorResponse('Only administrators can update certificate requests.', 403);
    }
    $data = getJsonInput();
    $id = (int) ($data['id'] ?? 0);
    $status = trim((string) ($data['status'] ?? ''));
    if ($id <= 0) {
        errorResponse('A certificate request is required.', 422);
    }
    if (!in_array($status, ['Completed', 'Cancelled'], true)) {
        errorResponse('Only Completed or Cancelled status can be assigned.', 422);
    }

    $stmt = $db->prepare(
        'SELECT c.*, u.fullname AS account_fullname, u.phone AS account_phone
         FROM certificate_requests c JOIN users u ON u.id = c.user_id
         WHERE c.id = ?'
    );
    $stmt->execute([$id]);
    $existing = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$existing) {
        errorResponse('Certificate request not found.', 404);
    }
    if ($existing['status'] === 'Cancelled' || $existing['status'] === 'Completed') {
        errorResponse('This certificate request can no longer be updated.', 422);
    }
    if ($status === 'Completed' && $existing['status'] !== 'Approved') {
        errorResponse('Only approved certificate requests can be completed.', 422);
    }
    if ($status === 'Cancelled' && trim((string) ($data['remarks'] ?? '')) === '') {
        errorResponse('A cancellation reason is required.', 422, ['remarks' => 'Please provide a cancellation reason.']);
    }

    $remarks = sanitizeString((string) ($data['remarks'] ?? ''));
    $remarksValue = $remarks !== '' ? $remarks : null;
    $upd = $db->prepare(
        "UPDATE certificate_requests
         SET status = ?, remarks = ?, updated_at = NOW(),
             completed_at = CASE WHEN ? = 'Completed' THEN NOW() ELSE completed_at END,
             cancelled_at = CASE WHEN ? = 'Cancelled' THEN NOW() ELSE cancelled_at END
         WHERE id = ?"
    );
    $upd->execute([$status, $remarksValue, $status, $status, $id]);

    $dateLabel = (new DateTimeImmutable((string) $existing['claiming_date'], parishTimezone()))->format('F j, Y');
    $reference = certificateRequestLabel($id);
    $title = "Certificate Request {$status}";
    $message = $status === 'Completed'
        ? "Your {$existing['certificate_type']} request ({$reference}) has been completed and marked ready for collection."
        : "Your {$existing['certificate_type']} request ({$reference}) was cancelled." . ($remarksValue ? " Reason: {$remarksValue}" : '');
    createNotification(
        $db,
        (int) $existing['user_id'],
        'certificate_request_' . strtolower($status),
        $title,
        $message,
        '/certificate-requests',
        'certificate_request',
        $id
    );

    $sms = "Holy Family Parish: {$existing['fullname']}, your {$existing['certificate_type']} request ({$reference}) for claiming on {$dateLabel} has been marked {$status}.";
    if ($status === 'Cancelled' && $remarksValue) {
        $sms .= " Reason: {$remarksValue}.";
    }
    $sms .= ' If a representative will claim the certificate on your behalf, please bring an authorization letter.';
    sendSMS($db, (int) $existing['user_id'], (string) $existing['account_phone'], $sms);

    logSystemAction(
        $db,
        (int) $auth['user_id'],
        "Certificate Request {$status}",
        'Certificate Request',
        "Certificate request {$reference} was marked {$status}.",
        'Certificate Request',
        $id
    );

    successResponse([
        'reference_number' => $reference,
        'status' => $status,
    ], "Certificate request marked {$status}.");
}
