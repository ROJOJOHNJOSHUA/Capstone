<?php

require_once __DIR__ . '/../../config/init.php';
require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../../utils/response.php';
require_once __DIR__ . '/../../utils/validation.php';
require_once __DIR__ . '/../../utils/parish_management.php';
require_once __DIR__ . '/../../utils/system_logs.php';
require_once __DIR__ . '/../../middleware/auth.php';

$admin = requireAdmin();
$db = getDB();
$allowedScheduleServices = array_merge(parishManagementServiceTypes(), ['Office Hours']);

function parishScheduleDateIsValid(string $date): bool
{
    $parsed = DateTimeImmutable::createFromFormat('!Y-m-d', $date, parishTimezone());
    return $parsed !== false && $parsed->format('Y-m-d') === $date;
}

function validateParishSchedule(array $data, array $allowedServices): array
{
    $name = trim((string) ($data['schedule_name'] ?? ''));
    $service = (string) ($data['service_type'] ?? '');
    $type = (string) ($data['schedule_type'] ?? 'weekly');
    $status = (string) ($data['status'] ?? 'Active');
    $start = normalizeTime((string) ($data['start_time'] ?? ''));
    $end = normalizeTime((string) ($data['end_time'] ?? ''));
    $days = $data['days_of_week'] ?? [];
    $specificDate = trim((string) ($data['specific_date'] ?? ''));
    $interval = filter_var($data['slot_interval_minutes'] ?? 0, FILTER_VALIDATE_INT);
    $duration = filter_var($data['duration_minutes'] ?? 0, FILTER_VALIDATE_INT);
    $errors = [];

    if ($name === '' || strlen($name) > 150) $errors['schedule_name'] = 'Enter a schedule name of up to 150 characters.';
    if (!in_array($service, $allowedServices, true)) $errors['service_type'] = 'Choose a supported service.';
    if (!in_array($type, ['weekly', 'specific_date'], true)) $errors['schedule_type'] = 'Choose a valid schedule type.';
    if (!in_array($status, ['Active', 'Inactive'], true)) $errors['status'] = 'Choose Active or Inactive.';
    if (!preg_match('/^\d{2}:\d{2}:\d{2}$/', $start) || !preg_match('/^\d{2}:\d{2}:\d{2}$/', $end)) {
        $errors['start_time'] = 'Enter valid start and end times.';
    } elseif ($end < $start) {
        $errors['end_time'] = 'End time cannot be earlier than start time.';
    } elseif ($end !== $start && ($interval === false || $interval < 1)) {
        $errors['slot_interval_minutes'] = 'A time range requires a slot interval greater than zero.';
    }

    if ($type === 'weekly') {
        $validDays = parishManagementDayNames();
        if (!is_array($days) || $days === [] || array_diff($days, $validDays)) {
            $errors['days_of_week'] = 'Select at least one valid day.';
        }
    } elseif (!parishScheduleDateIsValid($specificDate)) {
        $errors['specific_date'] = 'Choose a valid schedule date.';
    }

    if ($interval === false || $interval < 0 || $interval > 720) {
        $errors['slot_interval_minutes'] = 'Slot interval must be between 0 and 720 minutes.';
    }
    if ($duration === false || $duration < 0 || $duration > 1440) {
        $errors['duration_minutes'] = 'Duration must be between 0 and 1440 minutes.';
    }

    if ($errors) {
        errorResponse('Please correct the schedule details.', 422, $errors);
    }

    return [
        'schedule_name' => sanitizeString($name),
        'service_type' => $service,
        'schedule_type' => $type,
        'days_of_week' => $type === 'weekly' ? array_values(array_unique($days)) : [],
        'specific_date' => $type === 'specific_date' ? $specificDate : null,
        'start_time' => $start,
        'end_time' => $end,
        'slot_interval_minutes' => (int) $interval,
        'duration_minutes' => (int) $duration,
        'description' => sanitizeString((string) ($data['description'] ?? '')),
        'status' => $status,
        'display_order' => max(-10000, min(10000, (int) ($data['display_order'] ?? 0))),
    ];
}

function scheduleConflictCandidateRows(PDO $db, string $service, array $candidate, ?int $excludeId): array
{
    $rows = array_values(array_filter(
        getParishScheduleRows($db, $service, true),
        static fn(array $row): bool => $excludeId === null || (int) $row['id'] !== $excludeId
    ));
    if ($candidate['status'] === 'Active') {
        $rows[] = $candidate;
    }
    return $rows;
}

function scheduleAcknowledgedKeys(array $data): array
{
    $keys = $data['acknowledged_conflicts'] ?? [];
    return is_array($keys) ? $keys : [];
}

if ($_SERVER['REQUEST_METHOD'] === 'GET') {
    $stmt = $db->query('SELECT * FROM church_schedules ORDER BY display_order, service_type, schedule_name, id');
    successResponse([
        'schedules' => $stmt->fetchAll(PDO::FETCH_ASSOC),
        'services' => $allowedScheduleServices,
        'days' => parishManagementDayNames(),
    ]);
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' || $_SERVER['REQUEST_METHOD'] === 'PUT') {
    $data = getJsonInput();
    $candidate = validateParishSchedule($data, $allowedScheduleServices);
    $id = (int) ($data['id'] ?? 0);
    if ($_SERVER['REQUEST_METHOD'] === 'PUT' && $id <= 0) {
        errorResponse('A schedule ID is required.', 422);
    }

    if (($data['action'] ?? '') === 'preview_conflicts') {
        $excludeId = $id > 0 ? $id : null;
        $conflicts = scheduleConflictCandidateRows($db, $candidate['service_type'], $candidate, $excludeId);
        $affected = parishScheduleChangeConflicts($db, $candidate['service_type'], $conflicts);
        successResponse(['affected_bookings' => $affected]);
    }

    $lockAcquired = false;
    try {
        $db->beginTransaction();
        $lockAcquired = acquireParishAvailabilityLock($db);
        if (!$lockAcquired) {
            throw new RuntimeException('Parish availability is being updated. Please try again.');
        }

        $existing = null;
        if ($id > 0) {
            $existingStmt = $db->prepare('SELECT * FROM church_schedules WHERE id = ? FOR UPDATE');
            $existingStmt->execute([$id]);
            $existing = $existingStmt->fetch(PDO::FETCH_ASSOC);
            if (!$existing) {
                throw new DomainException('Schedule not found.');
            }
        }

        $affected = [];
        if ($existing && $existing['service_type'] !== $candidate['service_type']) {
            $oldRows = array_values(array_filter(
                getParishScheduleRows($db, (string) $existing['service_type'], true),
                static fn(array $row): bool => (int) $row['id'] !== $id
            ));
            $affected = parishScheduleChangeConflicts($db, (string) $existing['service_type'], $oldRows);
            $newRows = scheduleConflictCandidateRows($db, $candidate['service_type'], $candidate, $id);
            $affected = array_merge(
                $affected,
                parishScheduleChangeConflicts($db, $candidate['service_type'], $newRows)
            );
        } else {
            $rows = scheduleConflictCandidateRows($db, $candidate['service_type'], $candidate, $id > 0 ? $id : null);
            $affected = parishScheduleChangeConflicts($db, $candidate['service_type'], $rows);
        }
        if ($affected && !parishConflictsAcknowledged($affected, scheduleAcknowledgedKeys($data))) {
            $db->rollBack();
            releaseParishAvailabilityLock($db);
            errorResponse(
                'This schedule adjustment affects existing bookings. Review and acknowledge each affected booking before saving.',
                409,
                ['affected_bookings' => $affected]
            );
        }

        if ($id > 0) {
            $stmt = $db->prepare(
                'UPDATE church_schedules
                 SET schedule_name = ?, service_type = ?, schedule_type = ?, days_of_week = ?,
                     specific_date = ?, start_time = ?, end_time = ?, slot_interval_minutes = ?,
                     duration_minutes = ?, description = ?, status = ?, display_order = ?
                 WHERE id = ?'
            );
            $stmt->execute([
                $candidate['schedule_name'],
                $candidate['service_type'],
                $candidate['schedule_type'],
                $candidate['schedule_type'] === 'weekly' ? json_encode($candidate['days_of_week']) : null,
                $candidate['specific_date'],
                $candidate['start_time'],
                $candidate['end_time'],
                $candidate['slot_interval_minutes'],
                $candidate['duration_minutes'],
                $candidate['description'],
                $candidate['status'],
                $candidate['display_order'],
                $id,
            ]);
            $action = 'Church Schedule Updated';
            $message = 'Church schedule updated.';
        } else {
            $stmt = $db->prepare(
                'INSERT INTO church_schedules
                 (schedule_name, service_type, schedule_type, days_of_week, specific_date, start_time, end_time,
                  slot_interval_minutes, duration_minutes, description, status, display_order)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
            );
            $stmt->execute([
                $candidate['schedule_name'],
                $candidate['service_type'],
                $candidate['schedule_type'],
                $candidate['schedule_type'] === 'weekly' ? json_encode($candidate['days_of_week']) : null,
                $candidate['specific_date'],
                $candidate['start_time'],
                $candidate['end_time'],
                $candidate['slot_interval_minutes'],
                $candidate['duration_minutes'],
                $candidate['description'],
                $candidate['status'],
                $candidate['display_order'],
            ]);
            $id = (int) $db->lastInsertId();
            $action = 'Church Schedule Added';
            $message = 'Church schedule added.';
        }

        $db->commit();
        releaseParishAvailabilityLock($db);
        $lockAcquired = false;
        logSystemAction($db, (int) $admin['user_id'], $action, 'Parish Management', $message, 'Church Schedule', $id);
        successResponse(['id' => $id, 'affected_bookings' => $affected], $message);
    } catch (DomainException $e) {
        if ($db->inTransaction()) $db->rollBack();
        if ($lockAcquired) releaseParishAvailabilityLock($db);
        errorResponse($e->getMessage(), 404);
    } catch (Throwable $e) {
        if ($db->inTransaction()) $db->rollBack();
        if ($lockAcquired) releaseParishAvailabilityLock($db);
        error_log('Parish schedule update failed: ' . $e->getMessage());
        errorResponse('Unable to save the church schedule. Please try again.', 500);
    }
}

if ($_SERVER['REQUEST_METHOD'] === 'DELETE') {
    $data = getJsonInput();
    $id = (int) ($_GET['id'] ?? 0);
    if ($id <= 0) errorResponse('A schedule ID is required.', 422);

    $lockAcquired = false;
    try {
        $db->beginTransaction();
        $lockAcquired = acquireParishAvailabilityLock($db);
        if (!$lockAcquired) throw new RuntimeException('Parish availability is being updated. Please try again.');
        $stmt = $db->prepare('SELECT * FROM church_schedules WHERE id = ? FOR UPDATE');
        $stmt->execute([$id]);
        $schedule = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$schedule) throw new DomainException('Schedule not found.');

        $rows = array_values(array_filter(
            getParishScheduleRows($db, (string) $schedule['service_type'], true),
            static fn(array $row): bool => (int) $row['id'] !== $id
        ));
        $affected = parishScheduleChangeConflicts($db, (string) $schedule['service_type'], $rows);
        if ($affected && !parishConflictsAcknowledged($affected, $data['acknowledged_conflicts'] ?? [])) {
            $db->rollBack();
            releaseParishAvailabilityLock($db);
            errorResponse(
                'Deleting this schedule affects existing bookings. Review and acknowledge each affected booking before deleting.',
                409,
                ['affected_bookings' => $affected]
            );
        }
        $deleteStmt = $db->prepare('DELETE FROM church_schedules WHERE id = ?');
        $deleteStmt->execute([$id]);
        $db->commit();
        releaseParishAvailabilityLock($db);
        $lockAcquired = false;
        logSystemAction($db, (int) $admin['user_id'], 'Church Schedule Deleted', 'Parish Management', 'Deleted church schedule ' . $schedule['schedule_name'] . '.', 'Church Schedule', $id);
        successResponse(['id' => $id, 'affected_bookings' => $affected], 'Church schedule deleted.');
    } catch (DomainException $e) {
        if ($db->inTransaction()) $db->rollBack();
        if ($lockAcquired) releaseParishAvailabilityLock($db);
        errorResponse($e->getMessage(), 404);
    } catch (Throwable $e) {
        if ($db->inTransaction()) $db->rollBack();
        if ($lockAcquired) releaseParishAvailabilityLock($db);
        error_log('Parish schedule deletion failed: ' . $e->getMessage());
        errorResponse('Unable to delete the church schedule. Please try again.', 500);
    }
}

errorResponse('Method not allowed.', 405);
