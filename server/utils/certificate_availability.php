<?php

require_once __DIR__ . '/appointment_availability.php';

function certificateDateStatusFromRows(string $date, array $appointment, array $closures, int $count, int $capacity): array
{
    $status = $appointment['status'];
    $holidayNames = parishHolidayNamesInRows($closures, $date);
    if (!empty($appointment['holiday_name'])) $holidayNames[] = $appointment['holiday_name'];
    $holidayNames = array_unique($holidayNames);
    $reason = $status === 'closed' ? $appointment['closure_name'] : null;
    if ($status === 'available') {
        foreach ($closures as $closure) {
            if ($date >= $closure['start_date'] && $date <= $closure['end_date']) {
                $status = 'closed';
                $reason = $closure['closure_name'];
                break;
            }
        }
    }
    if ($status === 'available' && $count >= $capacity) {
        $status = 'full';
        $reason = 'Daily certificate request capacity reached';
    }
    return [
        'status' => $status,
        'reason' => $reason,
        'available_count' => max(0, $capacity - $count),
        'total_capacity' => $capacity,
        'holiday_name' => implode(', ', $holidayNames),
    ];
}

function certificateDateStatuses(PDO $db, DateTimeImmutable $start, DateTimeImmutable $end, DateTimeImmutable $now): array
{
    $startDate = $start->format('Y-m-d');
    $endDate = $end->format('Y-m-d');
    $capacity = max(1, (int) (getenv('CERTIFICATE_REQUEST_DAILY_CAPACITY') ?: 20));
    $appointments = appointmentDateStatuses($db, $start, $end, $now);
    $closures = getActiveParishClosuresForRange($db, 'Certificate', $startDate, $endDate);

    $stmt = $db->prepare(
        "SELECT claiming_date, COUNT(*) AS request_count
         FROM certificate_requests
         WHERE claiming_date BETWEEN ? AND ?
           AND status IN ('Pending', 'Approved', 'Completed')
         GROUP BY claiming_date"
    );
    $stmt->execute([$startDate, $endDate]);
    $counts = [];
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $counts[$row['claiming_date']] = (int) $row['request_count'];
    }

    $dates = [];
    foreach ($appointments as $date => $appointment) {
        $dates[$date] = certificateDateStatusFromRows($date, $appointment, $closures, $counts[$date] ?? 0, $capacity);
    }
    return $dates;
}
