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
$serviceType = (string) ($_GET['service_type'] ?? '');
if (!in_array($serviceType, parishManagementServiceTypes(), true) || $serviceType === 'Appointment') {
    errorResponse('A valid reservation service_type parameter is required.', 400);
}
$month = (string) ($_GET['month'] ?? '');
$date = (string) ($_GET['date'] ?? '');
$now = parishNow();
$capacity = $serviceType === 'Mass Intention' ? 100 : ($serviceType === 'Baptism' ? 20 : 1);

function reservationSlotStatuses(
    PDO $db,
    string $serviceType,
    string $date,
    array $scheduleSlots,
    array $counts,
    array $sharedPeriods,
    array $closures,
    DateTimeImmutable $now,
    int $capacity
): array {
    $slots = [];
    foreach ($scheduleSlots as $slot) {
        $time = $slot['time'];
        $closure = findParishSlotClosureInRows($closures, $date, $time, $slot['duration_minutes']);
        $count = (int) ($counts[$time] ?? 0);
        $period = reservationTimePriestPeriod($time);
        $blockedByPriest = in_array($serviceType, sharedPriestServiceTypes(), true)
            && (bool) ($sharedPeriods[$period] ?? false);

        if ($closure) {
            $status = 'closed';
        } elseif (!appointmentSlotIsInFuture($date, $time, $now)) {
            $status = 'past';
        } elseif ($blockedByPriest || $count >= $capacity) {
            $status = 'full';
        } else {
            $status = 'available';
        }

        $slots[] = [
            'time' => $time,
            'status' => $status,
            'reservation_count' => $count,
            'capacity' => $capacity,
            'remaining' => max(0, $capacity - $count),
            'blocked_by_priest' => $blockedByPriest,
            'closure_name' => $closure['closure_name'] ?? null,
            'closure_reason' => $closure['reason'] ?? null,
        ];
    }
    return $slots;
}

function reservationDateStatus(array $slots, string $date, DateTimeImmutable $now): array
{
    $availableCount = count(array_filter($slots, static fn(array $slot): bool => $slot['status'] === 'available'));
    $openStatuses = array_values(array_filter(
        $slots,
        static fn(array $slot): bool => !in_array($slot['status'], ['closed', 'past'], true)
    ));
    $closedCount = count(array_filter($slots, static fn(array $slot): bool => $slot['status'] === 'closed'));
    if ($availableCount > 0) {
        $status = 'available';
    } elseif ($openStatuses !== [] && count(array_filter($openStatuses, static fn(array $slot): bool => $slot['status'] === 'full')) === count($openStatuses)) {
        $status = 'full';
    } elseif ($slots !== [] && $closedCount === count($slots)) {
        $status = 'closed';
    } elseif ($date < $now->format('Y-m-d')) {
        $status = 'past';
    } elseif ($closedCount > 0 && $openStatuses === []) {
        $status = 'closed';
    } else {
        $status = 'unavailable';
    }

    $closures = [];
    foreach ($slots as $slot) {
        if ($slot['status'] === 'closed' && $slot['closure_name']) {
            $closures[$slot['closure_name']] = true;
        }
    }
    return [
        'status' => $status,
        'available_count' => $availableCount,
        'total_slots' => count($slots),
        'closure_name' => implode(', ', array_keys($closures)),
    ];
}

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

    $serviceFilter = in_array($serviceType, ['Mass Intention', 'Baptism'], true)
        ? ' AND service_type = ?'
        : '';
    $stmt = $db->prepare(
        "SELECT reservation_date, reservation_time, COUNT(*) AS reservation_count
         FROM reservations
         WHERE reservation_date BETWEEN ? AND ?
           AND status IN ('Pending', 'Under Review', 'Approved', 'Paid'){$serviceFilter}
         GROUP BY reservation_date, reservation_time"
    );
    $params = [$startDate, $endDate];
    if ($serviceFilter !== '') $params[] = $serviceType;
    $stmt->execute($params);
    $bookedByDate = [];
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $day = (string) $row['reservation_date'];
        $time = normalizeTime((string) $row['reservation_time']);
        $bookedByDate[$day][$time] = (int) $row['reservation_count'];
    }

    $sharedConflictByDate = [];
    if (in_array($serviceType, sharedPriestServiceTypes(), true)) {
        $sameBaptismFilter = $serviceType === 'Baptism' ? " AND service_type <> 'Baptism'" : '';
        $sharedStmt = $db->prepare(
            "SELECT reservation_date, reservation_time
             FROM reservations
             WHERE reservation_date BETWEEN ? AND ?
               AND service_type IN ('Marriage', 'Funeral', 'Baptism', 'Private Mass')
               {$sameBaptismFilter}
               AND (
                   status IN ('Pending', 'Under Review', 'Approved')
                   OR (service_type IN ('Funeral', 'Baptism', 'Private Mass') AND status = 'Paid')
               )"
        );
        $sharedStmt->execute([$startDate, $endDate]);
        foreach ($sharedStmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $day = (string) $row['reservation_date'];
            $sharedConflictByDate[$day][reservationTimePriestPeriod((string) $row['reservation_time'])] = true;
        }
    }

    $schedules = getParishScheduleRows($db, $serviceType);
    $closures = getActiveParishClosuresForRange($db, $serviceType, $startDate, $endDate);
    $dates = [];
    for ($cursor = $monthStart; $cursor <= $monthEnd; $cursor = $cursor->modify('+1 day')) {
        $day = $cursor->format('Y-m-d');
        $dayClosures = array_values(array_filter(
            $closures,
            static fn(array $closure): bool => $day >= $closure['start_date'] && $day <= $closure['end_date']
        ));
        $scheduleSlots = parishScheduleSlotsFromRows($schedules, $day);
        $slotItems = reservationSlotStatuses(
            $db,
            $serviceType,
            $day,
            $scheduleSlots,
            $bookedByDate[$day] ?? [],
            $sharedConflictByDate[$day] ?? ['morning' => false, 'afternoon' => false],
            $dayClosures,
            $now,
            $capacity
        );
        $dateInfo = reservationDateStatus($slotItems, $day, $now);
        $dateInfo['holiday_name'] = implode(', ', parishHolidayNamesInRows($dayClosures, $day));
        if (!$scheduleSlots && $day < $now->format('Y-m-d')) $dateInfo['status'] = 'past';
        $dates[$day] = $dateInfo;
    }

    successResponse([
        'month' => $month,
        'service_type' => $serviceType,
        'dates' => $dates,
    ]);
}

$parsedDate = DateTimeImmutable::createFromFormat('!Y-m-d', $date, parishTimezone());
if (!$parsedDate || $parsedDate->format('Y-m-d') !== $date) {
    errorResponse('Valid date parameter required (YYYY-MM-DD).', 400);
}

$serviceFilter = in_array($serviceType, ['Mass Intention', 'Baptism'], true)
    ? ' AND service_type = ?'
    : '';
$stmt = $db->prepare(
    "SELECT reservation_time, COUNT(*) AS reservation_count
     FROM reservations
     WHERE reservation_date = ? AND status IN ('Pending', 'Under Review', 'Approved', 'Paid'){$serviceFilter}
     GROUP BY reservation_time"
);
$params = [$date];
if ($serviceFilter !== '') $params[] = $serviceType;
$stmt->execute($params);
$counts = [];
foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
    $counts[normalizeTime((string) $row['reservation_time'])] = (int) $row['reservation_count'];
}

$sharedPeriods = ['morning' => false, 'afternoon' => false];
if (in_array($serviceType, sharedPriestServiceTypes(), true)) {
    $sharedPeriods = sharedPriestConflictPeriodsForDate($db, $date, $serviceType);
}
$scheduleSlots = parishScheduleSlots($db, $serviceType, $date);
$closures = getActiveParishClosures($db, $serviceType, $date);
$slots = reservationSlotStatuses($db, $serviceType, $date, $scheduleSlots, $counts, $sharedPeriods, $closures, $now, $capacity);
$available = [];
$booked = [];
foreach ($slots as $slot) {
    if ($slot['status'] === 'available') $available[] = $slot['time'];
    if ($slot['status'] === 'full') $booked[] = $slot['time'];
}
$dateInfo = reservationDateStatus($slots, $date, $now);
$closureLabels = [];
foreach ($closures as $closure) {
    if ($date >= $closure['start_date'] && $date <= $closure['end_date']) {
        $closureLabels[$closure['closure_name']] = $closure['reason'] ?? '';
    }
}

successResponse([
    'date' => $date,
    'service_type' => $serviceType,
    'slots' => $slots,
    'booked' => $booked,
    'available' => $available,
    'date_status' => $dateInfo,
    'closures' => array_map(
        static fn(string $name, string $reason): array => ['name' => $name, 'reason' => $reason],
        array_keys($closureLabels),
        array_values($closureLabels)
    ),
]);
