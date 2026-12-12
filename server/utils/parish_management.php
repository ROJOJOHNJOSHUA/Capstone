<?php

require_once __DIR__ . '/schedule.php';

function parishManagementServiceTypes(): array
{
    return ['Marriage', 'Funeral', 'Baptism', 'Private Mass', 'Mass Intention', 'Appointment', 'Certificate'];
}

function parishManagementDayNames(): array
{
    return ['Sunday', 'Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday'];
}

function getParishScheduleRows(PDO $db, string $serviceType, bool $includeInactive = false): array
{
    $sql = 'SELECT * FROM church_schedules WHERE service_type = ?';
    if (!$includeInactive) {
        $sql .= " AND status = 'Active'";
    }
    $sql .= ' ORDER BY display_order, id';
    $stmt = $db->prepare($sql);
    $stmt->execute([$serviceType]);
    return $stmt->fetchAll(PDO::FETCH_ASSOC);
}

function scheduleRowAppliesToDate(array $schedule, string $date): bool
{
    if (($schedule['schedule_type'] ?? '') === 'specific_date') {
        return (string) ($schedule['specific_date'] ?? '') === $date;
    }

    $parsedDate = DateTimeImmutable::createFromFormat('!Y-m-d', $date, parishTimezone());
    if (!$parsedDate || $parsedDate->format('Y-m-d') !== $date) {
        return false;
    }
    $days = json_decode((string) ($schedule['days_of_week'] ?? '[]'), true);
    return is_array($days) && in_array($parsedDate->format('l'), $days, true);
}

function parishScheduleSlotsFromRows(array $schedules, string $date): array
{
    $slots = [];
    foreach ($schedules as $schedule) {
        if (($schedule['status'] ?? 'Active') !== 'Active' || !scheduleRowAppliesToDate($schedule, $date)) {
            continue;
        }

        $startTime = normalizeTime((string) ($schedule['start_time'] ?? ''));
        $endTime = normalizeTime((string) ($schedule['end_time'] ?? ''));
        $start = DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', "$date $startTime", parishTimezone());
        $end = DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', "$date $endTime", parishTimezone());
        if (!$start || !$end || $end < $start) {
            continue;
        }

        $interval = max(0, (int) ($schedule['slot_interval_minutes'] ?? 0));
        $duration = max(0, (int) ($schedule['duration_minutes'] ?? 0));
        $times = [];
        if ($start == $end) {
            $times[] = $start;
        } elseif ($interval > 0) {
            for ($slot = $start, $count = 0; $slot < $end && $count < 500; $slot = $slot->modify("+{$interval} minutes"), $count++) {
                $times[] = $slot;
            }
        } else {
            $times[] = $start;
        }

        foreach ($times as $slot) {
            $time = $slot->format('H:i:s');
            if (!isset($slots[$time]) || $duration > (int) $slots[$time]['duration_minutes']) {
                $slots[$time] = [
                    'time' => $time,
                    'duration_minutes' => $duration,
                    'schedule_id' => (int) ($schedule['id'] ?? 0),
                    'schedule_name' => (string) ($schedule['schedule_name'] ?? ''),
                ];
            }
        }
    }

    ksort($slots);
    return array_values($slots);
}

function parishScheduleSlots(PDO $db, string $serviceType, string $date): array
{
    return parishScheduleSlotsFromRows(getParishScheduleRows($db, $serviceType), $date);
}

function getActiveParishClosures(PDO $db, string $serviceType, string $date, ?int $excludeClosureId = null): array
{
    $sql = "SELECT c.id, c.closure_name, c.start_date, c.end_date, c.closure_period,
                   c.start_time, c.end_time, c.reason,
                   EXISTS (SELECT 1 FROM parish_holiday_seed hs WHERE hs.closure_id = c.id) AS is_holiday
            FROM parish_closures c
            INNER JOIN parish_closure_services cs ON cs.closure_id = c.id
            WHERE c.status = 'Active'
              AND c.start_date <= ? AND c.end_date >= ?
              AND cs.service_type = ?";
    $params = [$date, $date, $serviceType];
    if ($excludeClosureId !== null) {
        $sql .= ' AND c.id <> ?';
        $params[] = $excludeClosureId;
    }
    $sql .= ' ORDER BY c.id';
    $stmt = $db->prepare($sql);
    $stmt->execute($params);
    return $stmt->fetchAll(PDO::FETCH_ASSOC);
}

function getActiveParishClosuresForRange(PDO $db, string $serviceType, string $startDate, string $endDate): array
{
    $stmt = $db->prepare(
        "SELECT c.id, c.closure_name, c.start_date, c.end_date, c.closure_period,
                c.start_time, c.end_time, c.reason,
                EXISTS (SELECT 1 FROM parish_holiday_seed hs WHERE hs.closure_id = c.id) AS is_holiday
         FROM parish_closures c
         INNER JOIN parish_closure_services cs ON cs.closure_id = c.id
         WHERE c.status = 'Active'
           AND c.start_date <= ? AND c.end_date >= ?
           AND cs.service_type = ?
         ORDER BY c.id"
    );
    $stmt->execute([$endDate, $startDate, $serviceType]);
    return $stmt->fetchAll(PDO::FETCH_ASSOC);
}

function parishClosureInterval(array $closure, string $date): ?array
{
    $period = (string) ($closure['closure_period'] ?? '');
    if ($period === 'whole_day') {
        return null;
    }
    if ($period === 'morning') {
        $startTime = '00:00:00';
        $endDate = $date;
        $endTime = '12:00:00';
    } elseif ($period === 'afternoon') {
        $startTime = '12:00:00';
        $endDate = (new DateTimeImmutable($date, parishTimezone()))->modify('+1 day')->format('Y-m-d');
        $endTime = '00:00:00';
    } elseif ($period === 'custom') {
        $startTime = normalizeTime((string) ($closure['start_time'] ?? ''));
        $endDate = $date;
        $endTime = normalizeTime((string) ($closure['end_time'] ?? ''));
    } else {
        return null;
    }

    $start = DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', "$date $startTime", parishTimezone());
    $end = DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', "$endDate $endTime", parishTimezone());
    if (!$start || !$end || $end <= $start) {
        return null;
    }
    return [$start, $end];
}

function parishClosureOverlapsSlot(array $closure, string $date, string $time, int $durationMinutes): bool
{
    if (($closure['closure_period'] ?? '') === 'whole_day') {
        return true;
    }

    $slotStart = DateTimeImmutable::createFromFormat(
        '!Y-m-d H:i:s',
        "$date " . normalizeTime($time),
        parishTimezone()
    );
    $interval = parishClosureInterval($closure, $date);
    if (!$slotStart || !$interval) {
        return false;
    }
    [$closureStart, $closureEnd] = $interval;
    if ($durationMinutes <= 0) {
        return $slotStart >= $closureStart && $slotStart < $closureEnd;
    }
    $slotEnd = $slotStart->modify("+{$durationMinutes} minutes");
    return $slotStart < $closureEnd && $slotEnd > $closureStart;
}

function findParishSlotClosure(
    PDO $db,
    string $serviceType,
    string $date,
    string $time,
    int $durationMinutes = 0
): ?array {
    foreach (getActiveParishClosures($db, $serviceType, $date) as $closure) {
        if (parishClosureOverlapsSlot($closure, $date, $time, $durationMinutes)) {
            return $closure;
        }
    }
    return null;
}

function findParishSlotClosureInRows(array $closures, string $date, string $time, int $durationMinutes = 0): ?array
{
    foreach ($closures as $closure) {
        if ($date < (string) $closure['start_date'] || $date > (string) $closure['end_date']) {
            continue;
        }

        if (parishClosureOverlapsSlot($closure, $date, $time, $durationMinutes)) {
            return $closure;
        }
    }
    return null;
}

function parishHolidayNamesInRows(array $closures, string $date): array
{
    $names = [];
    foreach ($closures as $closure) {
        if (!empty($closure['is_holiday']) && $closure['closure_period'] === 'whole_day'
            && $date >= $closure['start_date'] && $date <= $closure['end_date']) {
            $names[(string) $closure['closure_name']] = true;
        }
    }
    return array_keys($names);
}

function parishHolidayIsRestricted(PDO $db, string $serviceType, string $date): bool
{
    return parishHolidayNamesInRows(getActiveParishClosures($db, $serviceType, $date), $date) !== [];
}

function parishSlotSchedule(PDO $db, string $serviceType, string $date, string $time): ?array
{
    foreach (parishScheduleSlots($db, $serviceType, $date) as $slot) {
        if ($slot['time'] === normalizeTime($time)) {
            return $slot;
        }
    }
    return null;
}

function acquireParishAvailabilityLock(PDO $db, int $timeoutSeconds = 10): bool
{
    $stmt = $db->prepare('SELECT GET_LOCK(?, ?)');
    $stmt->execute(['parish_availability_update', $timeoutSeconds]);
    return (int) $stmt->fetchColumn() === 1;
}

function releaseParishAvailabilityLock(PDO $db): void
{
    $stmt = $db->prepare('SELECT RELEASE_LOCK(?)');
    $stmt->execute(['parish_availability_update']);
}

function parishBookingRows(PDO $db, string $serviceType, ?string $startDate = null, ?string $endDate = null): array
{
    $startDate = $startDate ?? parishToday()->format('Y-m-d');
    $endDate = $endDate ?? '9999-12-31';
    if ($serviceType === 'Appointment') {
        $stmt = $db->prepare(
            "SELECT a.id, 'Appointment' AS service_type, a.purpose, a.appointment_date AS booking_date,
                    a.appointment_time AS booking_time, a.status, u.fullname
             FROM appointments a
             INNER JOIN users u ON u.id = a.user_id
             WHERE a.appointment_date BETWEEN ? AND ?
               AND a.status IN ('Pending', 'Approved')"
        );
    } elseif ($serviceType === 'Certificate') {
        $stmt = $db->prepare(
            "SELECT c.id, 'Certificate' AS service_type, c.certificate_type AS purpose,
                    c.claiming_date AS booking_date, NULL AS booking_time, c.status, c.fullname
             FROM certificate_requests c
             WHERE c.claiming_date BETWEEN ? AND ?
               AND c.status IN ('Pending', 'Approved')"
        );
    } else {
        $stmt = $db->prepare(
            "SELECT r.id, r.service_type, r.reservation_date AS booking_date,
                    r.reservation_time AS booking_time, r.status, u.fullname,
                    COALESCE(r.intention_name, r.service_type) AS purpose
             FROM reservations r
             INNER JOIN users u ON u.id = r.user_id
             WHERE r.service_type = ?
               AND r.reservation_date BETWEEN ? AND ?
               AND r.status IN ('Pending', 'Under Review', 'Approved', 'Paid')"
        );
        $stmt->execute([$serviceType, $startDate, $endDate]);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    $stmt->execute([$startDate, $endDate]);
    return $stmt->fetchAll(PDO::FETCH_ASSOC);
}

function parishScheduleChangeConflicts(PDO $db, string $serviceType, array $candidateSchedules): array
{
    $conflicts = [];
    foreach (parishBookingRows($db, $serviceType) as $booking) {
        $date = (string) $booking['booking_date'];
        $time = normalizeTime((string) $booking['booking_time']);
        $covered = false;
        foreach (parishScheduleSlotsFromRows($candidateSchedules, $date) as $slot) {
            if ($slot['time'] === $time) {
                $covered = true;
                break;
            }
        }
        if (!$covered) {
            $conflicts[] = formatParishBookingConflict($booking);
        }
    }
    return $conflicts;
}

function parishClosureChangeConflicts(PDO $db, array $closure, array $serviceTypes): array
{
    if (($closure['status'] ?? 'Active') !== 'Active') {
        return [];
    }

    $conflicts = [];
    foreach ($serviceTypes as $serviceType) {
        foreach (parishBookingRows(
            $db,
            $serviceType,
            (string) $closure['start_date'],
            (string) $closure['end_date']
        ) as $booking) {
            if ($serviceType === 'Certificate') {
                $conflicts[] = formatParishBookingConflict($booking);
                continue;
            }
            $time = normalizeTime((string) $booking['booking_time']);
            $schedule = parishSlotSchedule($db, $serviceType, (string) $booking['booking_date'], $time);
            $duration = (int) ($schedule['duration_minutes'] ?? 0);
            if (parishClosureOverlapsSlot($closure, (string) $booking['booking_date'], $time, $duration)) {
                $conflicts[] = formatParishBookingConflict($booking);
            }
        }
    }
    return $conflicts;
}

function formatParishBookingConflict(array $booking): array
{
    $type = (string) ($booking['service_type'] ?? '');
    $id = (int) ($booking['id'] ?? 0);
    return [
        'booking_key' => ($type === 'Appointment' ? 'appointment:' : ($type === 'Certificate' ? 'certificate:' : 'reservation:')) . $id,
        'id' => $id,
        'display_id' => ($type === 'Appointment' ? 'APT-' : ($type === 'Certificate' ? 'CRT-' : 'RES-')) . str_pad((string) $id, 5, '0', STR_PAD_LEFT),
        'parishioner_name' => (string) ($booking['fullname'] ?? ''),
        'service_type' => $type,
        'purpose' => (string) ($booking['purpose'] ?? $type),
        'date' => (string) ($booking['booking_date'] ?? ''),
        'time' => $type === 'Certificate' ? null : normalizeTime((string) ($booking['booking_time'] ?? '')),
        'status' => (string) ($booking['status'] ?? ''),
    ];
}

function parishConflictsAcknowledged(array $conflicts, array $acknowledgedKeys): bool
{
    $acknowledged = array_fill_keys(array_map('strval', $acknowledgedKeys), true);
    foreach ($conflicts as $conflict) {
        if (!isset($acknowledged[$conflict['booking_key']])) {
            return false;
        }
    }
    return true;
}

function storeParishImage(array $file): string
{
    require_once __DIR__ . '/upload.php';

    $validation = validateUploadedFile($file, 5 * 1024 * 1024, true);
    if (!$validation['valid']) {
        throw new DomainException($validation['error']);
    }

    $allowedTypes = [
        'image/jpeg' => 'jpg',
        'image/png' => 'png',
        'image/webp' => 'webp',
    ];
    $mimeType = (string) ($validation['mime_type'] ?? '');
    $imageInfo = @getimagesize((string) ($file['tmp_name'] ?? ''));
    if (!isset($allowedTypes[$mimeType]) || !$imageInfo || ($imageInfo['mime'] ?? '') !== $mimeType) {
        throw new DomainException('Upload a valid JPG, PNG, or WebP image.');
    }

    $directory = __DIR__ . '/../uploads/parish-management';
    if (!is_dir($directory) && !mkdir($directory, 0755, true)) {
        throw new RuntimeException('Unable to create the parish image directory.');
    }
    $storedName = bin2hex(random_bytes(16)) . '.' . $allowedTypes[$mimeType];
    $relativePath = 'uploads/parish-management/' . $storedName;
    $moved = moveUploadedFileSecurely($file, __DIR__ . '/../' . $relativePath);
    if (!$moved['success']) {
        throw new RuntimeException((string) ($moved['error'] ?? 'Unable to save the uploaded image.'));
    }
    return $relativePath;
}

function deleteParishImage(?string $relativePath): void
{
    if (!$relativePath || !str_starts_with($relativePath, 'uploads/parish-management/')) {
        return;
    }
    require_once __DIR__ . '/upload.php';
    $result = deleteUploadedFile($relativePath, __DIR__ . '/../uploads');
    if (!$result['success']) {
        error_log((string) ($result['error'] ?? 'Unable to remove a parish management image.'));
    }
}
