<?php

require_once __DIR__ . '/parish_management.php';

function appointmentDateStatusFromRows(
    string $day,
    array $schedules,
    array $closures,
    array $bookedTimes,
    DateTimeImmutable $now
): array {
    $slots = parishScheduleSlotsFromRows($schedules, $day);
    $availableCount = 0;
    $closedCount = 0;
    $eligibleStatuses = [];
    $closureNames = [];
    $holidayNames = parishHolidayNamesInRows($closures, $day);

    foreach ($slots as $slot) {
        $closure = findParishSlotClosureInRows($closures, $day, $slot['time'], $slot['duration_minutes']);
        if ($closure) {
            $closedCount++;
            $closureNames[$closure['closure_name']] = true;
            continue;
        }
        if (!appointmentSlotIsInFuture($day, $slot['time'], $now)) {
            continue;
        }
        $status = isset($bookedTimes[$slot['time']]) ? 'booked' : 'available';
        $eligibleStatuses[] = $status;
        if ($status === 'available') $availableCount++;
    }

    if ($slots === []) {
        $status = $day < $now->format('Y-m-d') ? 'past' : 'unavailable';
    } elseif ($availableCount > 0) {
        $status = 'available';
    } elseif ($eligibleStatuses !== [] && count(array_filter($eligibleStatuses, static fn(string $value): bool => $value === 'booked')) === count($eligibleStatuses)) {
        $status = 'full';
    } elseif ($closedCount === count($slots)) {
        $status = 'closed';
    } elseif ($day < $now->format('Y-m-d')) {
        $status = 'past';
    } else {
        $status = 'unavailable';
    }

    return [
        'status' => $status,
        'available_count' => $availableCount,
        'total_slots' => count($slots),
        'closure_name' => implode(', ', array_keys($closureNames)),
        'holiday_name' => implode(', ', $holidayNames),
    ];
}

function appointmentDateStatuses(PDO $db, DateTimeImmutable $start, DateTimeImmutable $end, DateTimeImmutable $now): array
{
    $startDate = $start->format('Y-m-d');
    $endDate = $end->format('Y-m-d');
    $stmt = $db->prepare(
        "SELECT appointment_date, appointment_time
         FROM appointments
         WHERE appointment_date BETWEEN ? AND ? AND status NOT IN ('Rejected', 'Cancelled')"
    );
    $stmt->execute([$startDate, $endDate]);
    $bookedByDate = [];
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $bookedByDate[(string) $row['appointment_date']][normalizeTime((string) $row['appointment_time'])] = true;
    }

    $schedules = getParishScheduleRows($db, 'Appointment');
    $closures = getActiveParishClosuresForRange($db, 'Appointment', $startDate, $endDate);
    $dates = [];
    for ($cursor = $start; $cursor <= $end; $cursor = $cursor->modify('+1 day')) {
        $day = $cursor->format('Y-m-d');
        $dates[$day] = appointmentDateStatusFromRows($day, $schedules, $closures, $bookedByDate[$day] ?? [], $now);
    }
    return $dates;
}
