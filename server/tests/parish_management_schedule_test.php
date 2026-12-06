<?php

declare(strict_types=1);

require_once __DIR__ . '/../utils/parish_management.php';

function assertParishManagementSchedule(bool $condition, string $label): void
{
    if (!$condition) {
        fwrite(STDERR, "[FAIL] {$label}\n");
        exit(1);
    }

    echo "[PASS] {$label}\n";
}

$weeklySchedule = [
    'id' => 1,
    'status' => 'Active',
    'schedule_type' => 'weekly',
    'days_of_week' => '["Monday","Wednesday"]',
    'start_time' => '09:00:00',
    'end_time' => '10:00:00',
    'slot_interval_minutes' => 30,
    'duration_minutes' => 30,
    'schedule_name' => 'Weekly test',
];
$monday = '2026-01-05';
$tuesday = '2026-01-06';

assertParishManagementSchedule(scheduleRowAppliesToDate($weeklySchedule, $monday), 'Weekly schedule applies on configured weekdays');
assertParishManagementSchedule(!scheduleRowAppliesToDate($weeklySchedule, $tuesday), 'Weekly schedule excludes unconfigured weekdays');
assertParishManagementSchedule(
    array_column(parishScheduleSlotsFromRows([$weeklySchedule], $monday), 'time') === ['09:00:00', '09:30:00'],
    'Schedule slots honor the configured interval and end boundary'
);

$dateSchedule = array_merge($weeklySchedule, [
    'schedule_type' => 'specific_date',
    'specific_date' => $tuesday,
    'start_time' => '13:00:00',
    'end_time' => '13:00:00',
    'slot_interval_minutes' => 0,
]);
assertParishManagementSchedule(!scheduleRowAppliesToDate($dateSchedule, $monday), 'Specific-date schedule does not apply on other dates');
assertParishManagementSchedule(scheduleRowAppliesToDate($dateSchedule, $tuesday), 'Specific-date schedule applies on its configured date');

$customClosure = [
    'closure_name' => 'Maintenance',
    'start_date' => $monday,
    'end_date' => '2026-01-07',
    'closure_period' => 'custom',
    'start_time' => '09:00:00',
    'end_time' => '10:00:00',
];
assertParishManagementSchedule(parishClosureOverlapsSlot($customClosure, $monday, '09:00:00', 30), 'Custom closure overlaps a slot starting at closure start');
assertParishManagementSchedule(parishClosureOverlapsSlot($customClosure, $monday, '08:45:00', 30), 'Custom closure overlaps a slot that runs into the closure');
assertParishManagementSchedule(!parishClosureOverlapsSlot($customClosure, $monday, '10:00:00', 30), 'Custom closure does not overlap a slot starting at closure end');
assertParishManagementSchedule(
    findParishSlotClosureInRows([$customClosure], '2026-01-06', '09:30:00', 30) !== null,
    'Multi-day custom closure applies across its inclusive dates'
);

$morningClosure = ['closure_period' => 'morning'];
assertParishManagementSchedule(parishClosureOverlapsSlot($morningClosure, $monday, '11:30:00', 60), 'Morning closure blocks slots overlapping noon');
assertParishManagementSchedule(!parishClosureOverlapsSlot($morningClosure, $monday, '12:00:00', 60), 'Morning closure ends at noon');

$afternoonClosure = ['closure_period' => 'afternoon'];
assertParishManagementSchedule(parishClosureOverlapsSlot($afternoonClosure, $monday, '11:30:00', 60), 'Afternoon closure blocks slots overlapping noon');
assertParishManagementSchedule(!parishClosureOverlapsSlot($afternoonClosure, $monday, '11:00:00', 60), 'Afternoon closure does not block a slot ending at noon');

assertParishManagementSchedule(
    parishClosureOverlapsSlot(['closure_period' => 'whole_day'], $monday, '23:30:00', 30),
    'Whole-day closure blocks every slot'
);
