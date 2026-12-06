<?php

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require_once __DIR__ . '/../config/env.php';
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../utils/documents.php';
require_once __DIR__ . '/../utils/records.php';
require_once __DIR__ . '/../utils/schedule.php';

function privateMassScheduleAssert(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

privateMassScheduleAssert(
    strtolower((string) getenv('APP_ENV')) === 'development'
        && getenv('DB_NAME') === 'holy_family_parish',
    'Private Mass scheduling regression test is restricted to the local development database.'
);

$db = getDB();
$userId = (int) $db->query('SELECT id FROM users ORDER BY id LIMIT 1')->fetchColumn();
privateMassScheduleAssert($userId > 0, 'A local test user is required for the scheduling regression test.');

$testDate = '2099-12-31';
$insert = $db->prepare(
    'INSERT INTO reservations
     (user_id, service_type, reservation_date, reservation_time, requirements, status)
     VALUES (?, ?, ?, ?, ?, ?)'
);

$db->beginTransaction();
try {
    foreach ([
        ['Private Mass', 'Approved', '08:00:00', true, 'approved Private Mass blocks morning priest period'],
        ['Private Mass', 'Paid', '13:00:00', true, 'paid Private Mass blocks afternoon priest period'],
        ['Private Mass', 'Completed', '08:00:00', false, 'completed Private Mass keeps existing availability behavior'],
        ['Funeral', 'Paid', '08:00:00', true, 'paid Funeral remains a priest conflict'],
    ] as [$service, $status, $time, $expectedBlocked, $label]) {
        $insert->execute([$userId, $service, $testDate, $time, 'Synthetic regression test only.', $status]);
        $reservationId = (int) $db->lastInsertId();
        $periods = sharedPriestConflictPeriodsForDate($db, $testDate);
        $period = reservationTimePriestPeriod($time);
        privateMassScheduleAssert(
            $periods[$period] === $expectedBlocked,
            "Unexpected availability result: {$label}."
        );
        $db->prepare('DELETE FROM reservations WHERE id = ?')->execute([$reservationId]);
    }
    echo "PASS: Approved/Paid Private Mass reservations block shared priest periods; Completed availability remains unchanged.", PHP_EOL;
    echo "PASS: Paid Funeral scheduling conflicts remain unchanged.", PHP_EOL;

    $recordDetails = json_encode(['purpose' => 'Synthetic Private Mass completion test.']);
    $insert->execute([
        $userId,
        'Private Mass',
        $testDate,
        '13:00:00',
        'Synthetic completed-record test only.',
        'Completed',
    ]);
    $completedId = (int) $db->lastInsertId();
    $db->prepare('UPDATE reservations SET service_details = ? WHERE id = ?')->execute([$recordDetails, $completedId]);
    createReservationRecordIfMissing($db, $completedId);
    createReservationRecordIfMissing($db, $completedId);
    $recordCount = $db->prepare('SELECT COUNT(*) FROM parish_records WHERE reservation_id = ?');
    $recordCount->execute([$completedId]);
    privateMassScheduleAssert(
        (int) $recordCount->fetchColumn() === 1,
        'Completing a Private Mass reservation must create exactly one Centralized Digital Record.'
    );
    echo "PASS: Completed Private Mass creates exactly one Centralized Digital Record.", PHP_EOL;
} finally {
    if ($db->inTransaction()) {
        $db->rollBack();
    }
}
