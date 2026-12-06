<?php

require_once __DIR__ . '/../../config/init.php';
require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../../utils/response.php';
require_once __DIR__ . '/../../utils/validation.php';
require_once __DIR__ . '/../../utils/schedule.php';
require_once __DIR__ . '/../../middleware/auth.php';
require_once __DIR__ . '/../../utils/notifications.php';
require_once __DIR__ . '/../../utils/sms.php';
require_once __DIR__ . '/../../utils/system_logs.php';
require_once __DIR__ . '/../../utils/parish_management.php';

$auth = requireAuth();
$db = getDB();
$isAdmin = ($auth['role'] ?? '') === 'admin';

if ($_SERVER['REQUEST_METHOD'] === 'GET') {
    $status = $_GET['status'] ?? '';
    if ($isAdmin) {
        $sql = 'SELECT a.*, u.fullname, u.email, u.phone FROM appointments a JOIN users u ON a.user_id = u.id WHERE 1=1';
        $params = [];
        if ($status !== '') {
            $sql .= ' AND a.status = ?';
            $params[] = $status;
        }
        $sql .= ' ORDER BY a.created_at DESC';
        $stmt = $db->prepare($sql);
        $stmt->execute($params);
    } else {
        $sql = 'SELECT * FROM appointments WHERE user_id = ?';
        $params = [(int) $auth['user_id']];
        if ($status !== '') {
            $sql .= ' AND status = ?';
            $params[] = $status;
        }
        $sql .= ' ORDER BY created_at DESC';
        $stmt = $db->prepare($sql);
        $stmt->execute($params);
    }
    successResponse(['appointments' => $stmt->fetchAll()]);
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if ($isAdmin) {
        errorResponse('Admins cannot create appointments via this endpoint.', 403);
    }
    $data = getJsonInput();
    $errors = validateRequired(['appointment_date', 'appointment_time', 'purpose'], $data);
    if (!empty($errors)) {
        errorResponse('Validation failed.', 422, $errors);
    }

    $profileStmt = $db->prepare('SELECT fullname, email, phone, address FROM users WHERE id = ? LIMIT 1');
    $profileStmt->execute([(int) $auth['user_id']]);
    $profile = $profileStmt->fetch(PDO::FETCH_ASSOC);
    if (!$profile) {
        errorResponse('Parishioner account not found.', 401);
    }

    $personalErrors = [];
    if (trim((string) $profile['fullname']) === '') {
        $personalErrors['fullname'] = 'Full name is required.';
    }
    if (!validateEmail((string) $profile['email'])) {
        $personalErrors['email'] = 'Please provide a valid email address.';
    }
    if (!validatePhilippinePhone((string) $profile['phone'])) {
        $personalErrors['phone'] = 'Please provide a valid Philippine mobile number.';
    }
    if (trim((string) ($profile['address'] ?? '')) === '') {
        $personalErrors['address'] = 'Address is required.';
    }
    if (!empty($personalErrors)) {
        errorResponse('Please update your profile before booking an appointment.', 422, $personalErrors);
    }

    $date = (string) ($data['appointment_date'] ?? '');
    $time = normalizeTime((string) ($data['appointment_time'] ?? ''));
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) {
        errorResponse('Invalid appointment_date.', 422, ['appointment_date' => 'Please choose a valid date.']);
    }
    if (!preg_match('/^\d{2}:\d{2}:\d{2}$/', $time)) {
        errorResponse('Invalid appointment_time.', 422, ['appointment_time' => 'Please choose a valid time slot.']);
    }

    $purposeSelection = trim((string) ($data['purpose'] ?? ''));
    $purposeOptions = [
        'Request Certificate of Marriage',
        'Request Pre-Cana Seminar Certificate',
        'Request Certificate of Baptism',
        'Request Certificate of Confirmation',
        'Request Certificate of Death/Burial',
        'Request Correction for Church Record',
        'Request Copy of Church Record',
        'Sacramental Inquiry',
        'Other (Please Specify)',
    ];
    if ($purposeSelection === 'Other (Please Specify)') {
        $purposeToSave = trim((string) ($data['custom_purpose'] ?? ''));
        if ($purposeToSave === '') {
            errorResponse(
                'Validation failed.',
                422,
                ['custom_purpose' => 'Please specify your appointment purpose.']
            );
        }
    } elseif (in_array($purposeSelection, $purposeOptions, true)) {
        $purposeToSave = $purposeSelection;
    } else {
        errorResponse('Please choose a valid appointment purpose.', 422, ['purpose' => 'Please choose a valid appointment purpose.']);
    }

    $expiredSlotMessage = 'The selected appointment time is no longer available. Please select another time slot.';
    if (!appointmentSlotIsInFuture($date, $time)) {
        errorResponse($expiredSlotMessage, 422, ['appointment_time' => $expiredSlotMessage]);
    }

    $availabilityChangedMessage = 'The selected date or time is no longer available due to a parish schedule adjustment. Please select another schedule.';
    $appointmentSchedule = parishSlotSchedule($db, 'Appointment', $date, $time);
    if (!$appointmentSchedule
        || findParishSlotClosure($db, 'Appointment', $date, $time, (int) $appointmentSchedule['duration_minutes'])) {
        errorResponse($availabilityChangedMessage, 422, ['appointment_time' => $availabilityChangedMessage]);
    }

    $check = $db->prepare(
        "SELECT id FROM appointments WHERE appointment_date = ? AND appointment_time = ? AND status != 'Rejected' AND status != 'Cancelled' LIMIT 1"
    );
    $stmt = $db->prepare(
        'INSERT INTO appointments (user_id, appointment_date, appointment_time, purpose, status) VALUES (?, ?, ?, ?, ?)'
    );

    $availabilityLockAcquired = false;
    try {
        $db->beginTransaction();
        $availabilityLockAcquired = acquireParishAvailabilityLock($db);
        if (!$availabilityLockAcquired) {
            throw new RuntimeException('Parish availability is being updated. Please try again.');
        }

        $appointmentSchedule = parishSlotSchedule($db, 'Appointment', $date, $time);
        if (!$appointmentSchedule
            || findParishSlotClosure($db, 'Appointment', $date, $time, (int) ($appointmentSchedule['duration_minutes'] ?? 0))) {
            throw new DomainException($availabilityChangedMessage);
        }

        $check->execute([$date, $time]);
        if ($check->fetch()) {
            $db->rollBack();
            releaseParishAvailabilityLock($db);
            $availabilityLockAcquired = false;
            errorResponse('This date and time slot is already booked.', 409);
        }

        if (!appointmentSlotIsInFuture($date, $time)) {
            $db->rollBack();
            releaseParishAvailabilityLock($db);
            $availabilityLockAcquired = false;
            errorResponse($expiredSlotMessage, 422, ['appointment_time' => $expiredSlotMessage]);
        }

        $stmt->execute([
            (int) $auth['user_id'],
            $date,
            $time,
            sanitizeString($purposeToSave),
            'Approved',
        ]);

        $newId = (int) $db->lastInsertId();
        $db->commit();
        releaseParishAvailabilityLock($db);
        $availabilityLockAcquired = false;
    } catch (DomainException $e) {
        if ($db->inTransaction()) {
            $db->rollBack();
        }
        if ($availabilityLockAcquired) {
            releaseParishAvailabilityLock($db);
        }
        errorResponse($e->getMessage(), 422, ['appointment_time' => $e->getMessage()]);
    } catch (PDOException $e) {
        if ($db->inTransaction()) {
            $db->rollBack();
        }
        if ($availabilityLockAcquired) {
            releaseParishAvailabilityLock($db);
        }
        $sqlState = (string) $e->getCode();
        $driverCode = (int) ($e->errorInfo[1] ?? 0);
        if ($sqlState === '23000' || $driverCode === 1062) {
            errorResponse('This date and time slot is already booked.', 409);
        }
        throw $e;
    } catch (Throwable $e) {
        if ($db->inTransaction()) {
            $db->rollBack();
        }
        if ($availabilityLockAcquired) {
            releaseParishAvailabilityLock($db);
        }
        throw $e;
    }
    $appointmentDateLabel = (new DateTimeImmutable($date, parishTimezone()))->format('F j, Y');
    $appointmentTimeValue = DateTimeImmutable::createFromFormat('!H:i:s', $time, parishTimezone());
    $appointmentTimeLabel = $appointmentTimeValue
        ? $appointmentTimeValue->format('g:i A')
        : $time;
    $appointmentLabel = 'APT-' . str_pad((string) $newId, 5, '0', STR_PAD_LEFT);

    notifyAdmins(
        $db,
        'appointment',
        'New Appointment Booked',
        "{$profile['fullname']} has successfully booked an appointment for {$purposeToSave} on {$appointmentDateLabel} at {$appointmentTimeLabel}. The appointment has been automatically approved.",
        '/admin/appointments',
        'appointment',
        $newId
    );

    if ($purposeSelection === 'Request Pre-Cana Seminar Certificate') {
        $priestContactStmt = $db->prepare('SELECT contact_number FROM priest_contacts WHERE id = 1 LIMIT 1');
        $priestContactStmt->execute();
        $priestPhone = trim((string) $priestContactStmt->fetchColumn());
        if ($priestPhone !== '') {
            $priestSmsMessage = "Good day, Father! You have a Pre-Cana Seminar on {$appointmentDateLabel} at {$appointmentTimeLabel} at Holy Family Parish.";
            sendSMS($db, (int) $auth['user_id'], $priestPhone, $priestSmsMessage);
        } else {
            error_log('Pre-Cana appointment SMS not sent: Priest Contact number is not configured.');
        }
    }

    $wantsUpdates = userWantsAppointmentUpdates($db, (int) $auth['user_id']);

    if ($wantsUpdates) {
        notifyAppointmentStatusChange($db, $newId, 'Approved');

        $userPhone = (string) $profile['phone'];
        if ($userPhone) {
            $smsMessage = "Holy Family Parish: Your appointment for {$purposeToSave} has been approved for {$appointmentDateLabel} at {$appointmentTimeLabel}. Appointment ID: {$appointmentLabel}. Please arrive on time. Thank you.";
            sendSMS($db, (int) $auth['user_id'], $userPhone, $smsMessage);
        }
    }

    logSystemAction($db, (int) $auth['user_id'], 'Appointment Created', 'Appointment', "Booked and automatically approved an appointment for {$date} at {$time}.", 'Appointment', $newId);

    successResponse(
        ['id' => $newId, 'appointment_id' => $appointmentLabel, 'status' => 'Approved'],
        'Appointment booked and approved.',
        201
    );
}

if ($_SERVER['REQUEST_METHOD'] === 'PATCH') {
    $data = getJsonInput();
    $id = (int) ($data['id'] ?? 0);
    $status = $data['status'] ?? '';

    if ($id <= 0 || !in_array($status, allowedStatuses(), true)) {
        errorResponse('Invalid update.', 422);
    }

    if ($isAdmin && $status === 'Rejected' && trim((string) ($data['remarks'] ?? '')) === '') {
        errorResponse('A rejection reason is required.', 422, ['remarks' => 'Please provide a reason for rejecting this appointment.']);
    }

    $stmt = $db->prepare('SELECT id, user_id, status, remarks, appointment_date, appointment_time, purpose FROM appointments WHERE id = ?');
    $stmt->execute([$id]);
    $existing = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$existing) {
        errorResponse('Appointment not found.', 404);
    }

    // Parishioners may cancel their own Pending or Approved appointments.
    // Admins retain full status-update workflow.
    if (!$isAdmin) {
        if ((int) $existing['user_id'] !== (int) $auth['user_id']) {
            errorResponse('You do not have permission to update this appointment.', 403);
        }
        if ($status !== 'Cancelled') {
            errorResponse('Parishioners can only cancel appointments.', 403);
        }
        if (!in_array((string) $existing['status'], ['Pending', 'Approved'], true)) {
            errorResponse('Only pending or approved appointments can be cancelled by parishioners.', 422);
        }
    }

    $previousStatus = (string) $existing['status'];
    $statusChanged = $status !== $previousStatus;

    if ($statusChanged) {
        $allowedTransitions = [
            'Pending' => ['Approved', 'Rejected', 'Cancelled'],
            'Approved' => ['Completed', 'Cancelled'],
            'Rejected' => [],
            'Completed' => [],
            'Cancelled' => [],
        ];
        $allowedNext = $allowedTransitions[$previousStatus] ?? [];
        if (!in_array($status, $allowedNext, true)) {
            errorResponse('Invalid appointment status transition.', 422);
        }
    }

    // Update remarks when provided by admin; omit the field to leave existing remarks unchanged.
    // Parishioner cancel never changes remarks.
    if ($isAdmin && array_key_exists('remarks', $data)) {
        $remarks = sanitizeString((string) ($data['remarks'] ?? ''));
        $remarksValue = $remarks !== '' ? $remarks : null;
    } else {
        $remarksValue = $existing['remarks'];
    }

    $approvedBy = null;
    if ($isAdmin && in_array($status, ['Approved', 'Rejected', 'Completed', 'Cancelled'], true)) {
        $approvedBy = (int) $auth['user_id'];
    }

    $cancelGuard = !$isAdmin && $status === 'Cancelled'
        ? " AND status IN ('Pending', 'Approved')"
        : '';
    $upd = $db->prepare(
        "UPDATE appointments
         SET status = ?, remarks = ?, updated_at = NOW(),
             approved_by = COALESCE(?, approved_by),
             cancelled_at = CASE WHEN ? = 'Cancelled' THEN NOW() ELSE cancelled_at END
         WHERE id = ?{$cancelGuard}"
    );
    $upd->execute([$status, $remarksValue, $approvedBy, $status, $id]);

    if (!$isAdmin && $status === 'Cancelled' && $upd->rowCount() !== 1) {
        errorResponse('This appointment cannot be cancelled.', 422);
    }

    if ($statusChanged) {
        logSystemAction($db, (int) $auth['user_id'], "Appointment {$status}", 'Appointment', "Appointment #{$id} was marked {$status}.", 'Appointment', $id);
    }

    // Notify / SMS only when status actually changes (remarks-only saves must not spam).
    if ($statusChanged) {
        if (!$isAdmin && $status === 'Cancelled') {
            notifyAdminsOfAppointmentCancellation($db, $id);
        }

        $appointmentUserId = (int) $existing['user_id'];
        $wantsUpdates = userWantsAppointmentUpdates($db, $appointmentUserId);

        if ($wantsUpdates) {
            notifyAppointmentStatusChange($db, $id, $status);

            $smsStmt = $db->prepare(
                'SELECT user_id, phone FROM appointments a JOIN users u ON a.user_id = u.id WHERE a.id = ?'
            );
            $smsStmt->execute([$id]);
            $appointment = $smsStmt->fetch(PDO::FETCH_ASSOC);

            if ($appointment && $appointment['phone']) {
                $apptDate = (string) $existing['appointment_date'];
                $apptTime = (string) $existing['appointment_time'];
                $smsMessages = [
                    'Approved' => "Holy Family Parish: Your appointment for {$apptDate} at {$apptTime} has been approved.",
                    'Rejected' => "Holy Family Parish: Your appointment for {$apptDate} at {$apptTime} has been rejected." . ($remarksValue ? " Reason: {$remarksValue}." : ''),
                    'Cancelled' => "Holy Family Parish: Your appointment for {$apptDate} at {$apptTime} has been cancelled.",
                    'Completed' => "Holy Family Parish: Your appointment for {$apptDate} at {$apptTime} has been marked completed.",
                ];

                if (isset($smsMessages[$status])) {
                    sendSMS($db, (int) $appointment['user_id'], $appointment['phone'], $smsMessages[$status]);
                }
            }
        }
    }

    successResponse(
        [
            'id' => $id,
            'status' => $status,
            'remarks' => $remarksValue,
        ],
        $statusChanged ? "Appointment $status." : 'Appointment remarks updated.'
    );
}

errorResponse('Method not allowed.', 405);
