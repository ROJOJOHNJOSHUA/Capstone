<?php

declare(strict_types=1);

require_once __DIR__ . '/../utils/schedule.php';

function assertSchedule(bool $condition, string $label): void
{
    if (!$condition) {
        fwrite(STDERR, "[FAIL] {$label}\n");
        exit(1);
    }

    echo "[PASS] {$label}\n";
}

function atParishTime(string $date, string $time): DateTimeImmutable
{
    $value = DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', "{$date} {$time}", parishTimezone());
    if ($value === false) {
        throw new RuntimeException("Unable to create test time {$date} {$time}.");
    }
    return $value;
}

function nextOpenDate(DateTimeImmutable $date): DateTimeImmutable
{
    do {
        $date = $date->modify('+1 day');
    } while ((int) $date->format('w') === 2);

    return $date;
}

$date = nextOpenDate(parishToday())->format('Y-m-d');
$slotsAt = static function (string $time) use ($date): array {
    return array_column(
        appointmentSlotsForDate($date, [], atParishTime($date, $time))['slots'],
        'status',
        'time'
    );
};

$expectedTimes = [
    '08:00:00', '08:30:00', '09:00:00', '09:30:00', '10:00:00', '10:30:00',
    '13:00:00', '13:30:00', '14:00:00', '14:30:00', '15:00:00', '15:30:00',
    '16:00:00', '16:30:00',
];
$actualTimes = array_column(appointmentSlotsForDate($date, [], atParishTime($date, '07:00:00'))['slots'], 'time');
assertSchedule($actualTimes === $expectedTimes, 'Existing office hours and 30-minute slots are unchanged');

$statuses = $slotsAt('09:55:00');
assertSchedule($statuses['09:30:00'] === 'past' && $statuses['10:00:00'] === 'available', '9:55 AM leaves 10:00 AM available');
$statuses = $slotsAt('09:59:59');
assertSchedule($statuses['10:00:00'] === 'available', '9:59:59 AM leaves 10:00 AM available');
assertSchedule(
    appointmentSlotIsInFuture($date, '10:00:00', atParishTime($date, '09:59:59')),
    'Backend accepts a slot until its exact start time'
);
$statuses = $slotsAt('10:00:00');
assertSchedule($statuses['10:00:00'] === 'past' && $statuses['10:30:00'] === 'available', '10:00 AM expires only the 10:00 AM slot');
assertSchedule(
    !appointmentSlotIsInFuture($date, '10:00:00', atParishTime($date, '10:00:00')),
    'Backend rejects a slot at its exact start time'
);
$statuses = $slotsAt('10:01:00');
assertSchedule($statuses['10:00:00'] === 'past' && $statuses['10:30:00'] === 'available', '10:01 AM leaves 10:30 AM available');
$statuses = $slotsAt('12:59:00');
assertSchedule($statuses['13:00:00'] === 'available', '12:59 PM leaves 1:00 PM available');
$statuses = $slotsAt('16:29:00');
assertSchedule($statuses['16:30:00'] === 'available', '4:29 PM leaves 4:30 PM available');
$statuses = $slotsAt('16:30:00');
assertSchedule($statuses['16:30:00'] === 'past', '4:30 PM expires the 4:30 PM slot');

$availabilityAt955 = appointmentDateAvailability($date, [], atParishTime($date, '09:55:00'));
assertSchedule($availabilityAt955['status'] === 'available', 'Date stays available while a future slot remains');
$availabilityAt430 = appointmentDateAvailability($date, [], atParishTime($date, '16:30:00'));
assertSchedule($availabilityAt430['status'] === 'unavailable', 'Date becomes unavailable after all slots have started');

$futureDate = nextOpenDate(new DateTimeImmutable($date, parishTimezone()))->format('Y-m-d');
$futureAvailability = appointmentDateAvailability($futureDate, [], atParishTime($date, '16:30:00'));
assertSchedule($futureAvailability['status'] === 'available', 'Future open dates follow the regular schedule');

$pastDate = parishToday()->modify('-1 day');
while ((int) $pastDate->format('w') === 2) {
    $pastDate = $pastDate->modify('-1 day');
}
$pastAvailability = appointmentDateAvailability($pastDate->format('Y-m-d'), [], parishNow());
assertSchedule($pastAvailability['status'] === 'past', 'Past dates remain unavailable');

$allTimes = array_column(appointmentSlotsForDate($date, [], atParishTime($date, '07:00:00'))['slots'], 'time');
$fullAvailability = appointmentDateAvailability($date, $allTimes, atParishTime($date, '07:00:00'));
assertSchedule($fullAvailability['status'] === 'full', 'Fully booked dates retain the full status');
$bookedSlots = appointmentSlotsForDate($date, $allTimes, atParishTime($date, '07:00:00'));
assertSchedule(count($bookedSlots['available']) === 0 && count($bookedSlots['booked']) === count($allTimes), 'Fully booked slots remain unavailable');
