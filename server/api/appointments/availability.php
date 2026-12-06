<?php

require_once __DIR__ . '/../../config/init.php';
require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../../utils/response.php';
require_once __DIR__ . '/../../middleware/auth.php';
require_once __DIR__ . '/../../utils/parish_management.php';

requireAuth();
if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    errorResponse('Method not allowed.', 405);
}

$db = getDB();
$month = (string) ($_GET['month'] ?? '');
$date = (string) ($_GET['date'] ?? '');
$now = parishNow();

if ($month !== '') {
    if (!preg_match('/^\d{4}-\d{2}$/', $month)) {
        errorResponse('Valid month parameter required (YYYY-MM).', 400);
    }
    $monthStart = DateTimeImmutable::createFromFormat('!Y-m-d', $month . '-01', parishTimezone());
    if (!$monthStart || $monthStart->format('Y-m') !== $month) {
        errorResponse('Valid month parameter required (YYYY-MM).', 400);
    }
    $monthEnd = $monthStart->modify('last day of this month');
    $startDate = $monthStart->format('Y-m-d');
    $endDate = $monthEnd->format('Y-m-d');

    $stmt = $db->prepare(
        "SELECT appointment_date, appointment_time
         FROM appointments
         WHERE appointment_date BETWEEN ? AND ? AND status NOT IN ('Rejected', 'Cancelled')"
    );
    $stmt->execute([$startDate, $endDate]);
    $bookedByDate = [];
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $day = (string) $row['appointment_date'];
        $bookedByDate[$day][normalizeTime((string) $row['appointment_time'])] = true;
    }

    $schedules = getParishScheduleRows($db, 'Appointment');
    $closures = getActiveParishClosuresForRange($db, 'Appointment', $startDate, $endDate);
    $dates = [];
    for ($cursor = $monthStart; $cursor <= $monthEnd; $cursor = $cursor->modify('+1 day')) {
        $day = $cursor->format('Y-m-d');
        $slots = parishScheduleSlotsFromRows($schedules, $day);
        $dayClosures = array_values(array_filter(
            $closures,
            static fn(array $closure): bool => $day >= $closure['start_date'] && $day <= $closure['end_date']
        ));
        $availableCount = 0;
        $closedCount = 0;
        $eligibleStatuses = [];
        $closureNames = [];

        foreach ($slots as $slot) {
            $closure = findParishSlotClosureInRows($dayClosures, $day, $slot['time'], $slot['duration_minutes']);
            if ($closure) {
                $closedCount++;
                $closureNames[$closure['closure_name']] = true;
                continue;
            }
            if (!appointmentSlotIsInFuture($day, $slot['time'], $now)) {
                continue;
            }
            $status = isset($bookedByDate[$day][$slot['time']]) ? 'booked' : 'available';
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

        $dates[$day] = [
            'status' => $status,
            'available_count' => $availableCount,
            'total_slots' => count($slots),
            'closure_name' => implode(', ', array_keys($closureNames)),
        ];
    }

    successResponse([
        'month' => $month,
        'dates' => $dates,
        'current_datetime' => $now->format(DATE_ATOM),
    ]);
}

if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) {
    errorResponse('Valid date parameter required (YYYY-MM-DD).', 400);
}
$parsedDate = DateTimeImmutable::createFromFormat('!Y-m-d', $date, parishTimezone());
if (!$parsedDate || $parsedDate->format('Y-m-d') !== $date) {
    errorResponse('Valid date parameter required (YYYY-MM-DD).', 400);
}

$bookedStmt = $db->prepare(
    "SELECT appointment_time FROM appointments
     WHERE appointment_date = ? AND status NOT IN ('Rejected', 'Cancelled')"
);
$bookedStmt->execute([$date]);
$bookedTimes = array_fill_keys(uniqueNormalizedTimes(array_column($bookedStmt->fetchAll(PDO::FETCH_ASSOC), 'appointment_time')), true);
$schedules = getParishScheduleRows($db, 'Appointment');
$closures = getActiveParishClosures($db, 'Appointment', $date);
$slots = [];
$available = [];
$booked = [];
$dateClosures = [];

foreach (parishScheduleSlotsFromRows($schedules, $date) as $slot) {
    $closure = findParishSlotClosureInRows($closures, $date, $slot['time'], $slot['duration_minutes']);
    if ($closure) {
        $status = 'closed';
        $dateClosures[$closure['closure_name']] = $closure['reason'] ?? '';
    } elseif (!appointmentSlotIsInFuture($date, $slot['time'], $now)) {
        $status = 'past';
    } elseif (isset($bookedTimes[$slot['time']])) {
        $status = 'booked';
        $booked[] = $slot['time'];
    } else {
        $status = 'available';
        $available[] = $slot['time'];
    }
    $slots[] = [
        'time' => $slot['time'],
        'status' => $status,
        'closure_name' => $closure['closure_name'] ?? null,
        'closure_reason' => $closure['reason'] ?? null,
    ];
}

successResponse([
    'date' => $date,
    'slots' => $slots,
    'booked' => $booked,
    'available' => $available,
    'closures' => array_map(
        static fn(string $name, string $reason): array => ['name' => $name, 'reason' => $reason],
        array_keys($dateClosures),
        array_values($dateClosures)
    ),
    'current_datetime' => $now->format(DATE_ATOM),
]);
