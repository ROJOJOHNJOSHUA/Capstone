<?php

declare(strict_types=1);
require_once __DIR__ . '/../utils/certificate_availability.php';

function assertCertificateAvailability(bool $condition, string $label): void
{
    if (!$condition) {
        fwrite(STDERR, "[FAIL] {$label}\n");
        exit(1);
    }
    echo "[PASS] {$label}\n";
}

$date = '2030-01-07';
$now = new DateTimeImmutable('2030-01-06 12:00:00', parishTimezone());
$schedules = [[
    'id' => 1,
    'status' => 'Active',
    'schedule_type' => 'specific_date',
    'specific_date' => $date,
    'start_time' => '08:00:00',
    'end_time' => '09:00:00',
    'slot_interval_minutes' => 30,
    'duration_minutes' => 30,
]];
$appointment = appointmentDateStatusFromRows($date, $schedules, [], [], $now);
assertCertificateAvailability($appointment['status'] === 'available', 'Scheduled appointment day is available');
assertCertificateAvailability(
    certificateDateStatusFromRows($date, $appointment, [], 2, 20)['status'] === 'available',
    'Multiple certificate requests do not consume appointment slots'
);

$full = appointmentDateStatusFromRows($date, $schedules, [], ['08:00:00' => true, '08:30:00' => true], $now);
assertCertificateAvailability(
    $full['status'] === 'full' && certificateDateStatusFromRows($date, $full, [], 0, 20)['status'] === 'full',
    'Fully booked appointment day is unavailable for certificates'
);
$unscheduled = appointmentDateStatusFromRows($date, [], [], [], $now);
assertCertificateAvailability(
    certificateDateStatusFromRows($date, $unscheduled, [], 0, 20)['status'] === 'unavailable',
    'Unscheduled appointment day is unavailable for certificates'
);
$closure = [[
    'start_date' => $date,
    'end_date' => $date,
    'closure_name' => 'Office closure',
    'closure_period' => 'whole_day',
]];
$closed = appointmentDateStatusFromRows($date, $schedules, $closure, [], $now);
assertCertificateAvailability(
    certificateDateStatusFromRows($date, $closed, [], 0, 20)['status'] === 'closed',
    'Appointment closure disables the certificate date'
);
$partialClosure = $closure;
$partialClosure[0]['closure_period'] = 'custom';
$partialClosure[0]['start_time'] = '08:00:00';
$partialClosure[0]['end_time'] = '08:30:00';
$partiallyOpen = appointmentDateStatusFromRows($date, $schedules, $partialClosure, [], $now);
assertCertificateAvailability(
    $partiallyOpen['status'] === 'available' && certificateDateStatusFromRows($date, $partiallyOpen, [], 0, 20)['status'] === 'available',
    'Partially closed appointment day remains available while an appointment slot is open'
);
assertCertificateAvailability(
    certificateDateStatusFromRows($date, $appointment, $closure, 0, 20)['status'] === 'closed',
    'Certificate-specific closure disables the date'
);
assertCertificateAvailability(
    certificateDateStatusFromRows($date, $appointment, [], 20, 20)['status'] === 'full',
    'Certificate capacity still limits the date'
);
$afterSlots = new DateTimeImmutable('2030-01-07 09:00:00', parishTimezone());
$expired = appointmentDateStatusFromRows($date, $schedules, [], [], $afterSlots);
assertCertificateAvailability(
    certificateDateStatusFromRows($date, $expired, [], 0, 20)['status'] === 'unavailable',
    'Today becomes unavailable after all appointment slots start'
);

$holiday = $closure;
$holiday[0]['closure_name'] = 'Test holiday';
$holiday[0]['is_holiday'] = 1;
$holidayStatus = appointmentDateStatusFromRows($date, [], $holiday, [], $now);
assertCertificateAvailability(
    $holidayStatus['holiday_name'] === 'Test holiday' && $holidayStatus['status'] !== 'available',
    'Holiday name is returned even on an unscheduled day'
);
assertCertificateAvailability(
    certificateDateStatusFromRows($date, $holidayStatus, $holiday, 0, 20)['holiday_name'] === 'Test holiday',
    'Certificate calendar retains the holiday name without duplication'
);
$holiday[0]['closure_period'] = 'morning';
assertCertificateAvailability(
    parishHolidayNamesInRows($holiday, $date) === [],
    'A partial-day exception is not presented as an all-day holiday'
);
