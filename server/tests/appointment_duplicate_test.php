<?php

declare(strict_types=1);
require_once __DIR__ . '/../config/env.php';
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../utils/validation.php';
require_once __DIR__ . '/../utils/appointment_duplicates.php';

$db = getDB();
$db->exec('CREATE TEMPORARY TABLE appointments (
    user_id INT NOT NULL,
    appointment_date DATE NOT NULL,
    appointment_time TIME NOT NULL,
    purpose TEXT NOT NULL,
    status VARCHAR(30) NOT NULL
) ENGINE=InnoDB');
$insert = $db->prepare('INSERT INTO appointments VALUES (?, ?, ?, ?, ?)');

function assertDuplicate(bool $condition, string $label): void
{
    if (!$condition) {
        fwrite(STDERR, "[FAIL] {$label}\n");
        exit(1);
    }
    echo "[PASS] {$label}\n";
}

$date = '2030-01-07';
foreach (['Pending', 'Under Review', 'Approved', 'Completed'] as $status) {
    $insert->execute([1, $date, '08:00:00', '  Parish   Consultation  ', $status]);
    assertDuplicate(appointmentPurposeAlreadyBooked($db, 1, $date, 'parish consultation'), "{$status} appointment matches the same normalized purpose");
    $db->exec('DELETE FROM appointments');
}

$insert->execute([1, $date, '08:00:00', '  Parish   Consultation  ', 'Approved']);
assertDuplicate(appointmentPurposeAlreadyBooked($db, 1, $date, 'PARISH consultation', true), 'Changing the appointment time cannot bypass the check');
assertDuplicate(!appointmentPurposeAlreadyBooked($db, 1, '2030-01-08', 'parish consultation'), 'Different dates are allowed');
assertDuplicate(!appointmentPurposeAlreadyBooked($db, 1, $date, 'another purpose'), 'Different purposes are allowed');
assertDuplicate(!appointmentPurposeAlreadyBooked($db, 2, $date, 'parish consultation'), 'Different parishioners are allowed');

$db->exec('DELETE FROM appointments');
foreach (['Cancelled', 'Rejected'] as $status) {
    $insert->execute([1, $date, '08:00:00', 'parish consultation', $status]);
    assertDuplicate(!appointmentPurposeAlreadyBooked($db, 1, $date, 'parish consultation'), "{$status} appointments are not considered duplicates");
}

$db->exec('DELETE FROM appointments');
$insert->execute([1, $date, '08:00:00', sanitizeString("  Église\t& consultation "), 'Approved']);
assertDuplicate(appointmentPurposeAlreadyBooked($db, 1, $date, sanitizeString('éGLISE &   CONSULTATION')), 'Unicode case, whitespace and stored HTML entities normalize consistently');
$insert->execute([1, $date, '09:00:00', '0', 'Approved']);
assertDuplicate(appointmentPurposeAlreadyBooked($db, 1, $date, '0'), 'A purpose containing zero is checked');
