<?php
/**
 * BUG-03: Parishioner appointment cancellation regression
 * Run: php server/tests/appointment_cancel_parishioner.php
 */
declare(strict_types=1);

$base = getenv('API_BASE') ?: 'http://localhost/ParishSystem1/server/api';
$cookieA = sys_get_temp_dir() . '/parish_cancel_user_a.txt';
$cookieB = sys_get_temp_dir() . '/parish_cancel_user_b.txt';
$cookieAdmin = sys_get_temp_dir() . '/parish_cancel_admin.txt';
@unlink($cookieA);
@unlink($cookieB);
@unlink($cookieAdmin);

function request(string $method, string $url, string $cookieFile, ?array $json = null): array
{
    $ch = curl_init($url);
    $headers = ['Accept: application/json'];
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CUSTOMREQUEST => $method,
        CURLOPT_COOKIEJAR => $cookieFile,
        CURLOPT_COOKIEFILE => $cookieFile,
    ]);
    if ($json !== null) {
        $headers[] = 'Content-Type: application/json';
        curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($json));
    }
    curl_setopt($ch, CURLOPT_HTTPHEADER, $headers);
    $body = curl_exec($ch);
    $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    return ['status' => $status, 'body' => json_decode((string) $body, true), 'raw' => $body];
}

function assertTrue(bool $ok, string $label, array &$results): void
{
    $results[] = ['pass' => $ok, 'label' => $label];
    echo ($ok ? '[PASS] ' : '[FAIL] ') . $label . PHP_EOL;
}

function findSlot(string $base, string $cookie): ?array
{
    $scan = new DateTimeImmutable('first day of this month');
    for ($m = 0; $m < 6; $m++) {
        $month = $scan->format('Y-m');
        $avail = request('GET', "$base/appointments/availability.php?month=$month", $cookie);
        foreach ($avail['body']['data']['dates'] ?? [] as $date => $info) {
            if (($info['status'] ?? '') === 'available' && $date >= date('Y-m-d')) {
                $day = request('GET', "$base/appointments/availability.php?date=$date", $cookie);
                $slot = $day['body']['data']['available'][0] ?? null;
                if ($slot) {
                    return ['date' => $date, 'time' => $slot];
                }
            }
        }
        $scan = $scan->modify('+1 month');
    }
    return null;
}

$results = [];
$pw = 'TestPass123!';
$ts = time();

echo "=== Parishioner Appointment Cancellation (BUG-03) ===\n";

$regA = request('POST', "$base/auth/register.php", $cookieA, [
    'fullname' => 'Cancel User A',
    'email' => "cancel_a_{$ts}@test.com",
    'phone' => '09171110001',
    'address' => 'Test',
    'password' => $pw,
    'confirm_password' => $pw,
]);
assertTrue($regA['status'] === 201 || $regA['status'] === 200, 'Register user A', $results);

$regB = request('POST', "$base/auth/register.php", $cookieB, [
    'fullname' => 'Cancel User B',
    'email' => "cancel_b_{$ts}@test.com",
    'phone' => '09171110002',
    'address' => 'Test',
    'password' => $pw,
    'confirm_password' => $pw,
]);
assertTrue($regB['status'] === 201 || $regB['status'] === 200, 'Register user B', $results);

request('POST', "$base/auth/login.php", $cookieAdmin, [
    'email' => 'admin@holyfamilyparish.com',
    'password' => 'admin123',
]);

$slot1 = findSlot($base, $cookieA);
assertTrue($slot1 !== null, 'Find available slot 1', $results);

$createAutoApproved = request('POST', "$base/appointments/index.php", $cookieA, [
    'appointment_date' => $slot1['date'],
    'appointment_time' => $slot1['time'],
    'purpose' => 'Other (Please Specify)',
    'custom_purpose' => 'Pending cancel test',
]);
$autoApprovedId = (int) ($createAutoApproved['body']['data']['id'] ?? 0);
assertTrue(
    $createAutoApproved['status'] === 201
        && $autoApprovedId > 0
        && ($createAutoApproved['body']['data']['status'] ?? '') === 'Approved',
    "Create automatically approved appointment #$autoApprovedId",
    $results
);

// Approved → Cancelled by owner
$cancelAutoApproved = request('PATCH', "$base/appointments/index.php", $cookieA, [
    'id' => $autoApprovedId,
    'status' => 'Cancelled',
]);
assertTrue(
    $cancelAutoApproved['status'] === 200 && ($cancelAutoApproved['body']['data']['status'] ?? '') === 'Cancelled',
    'Approved → Cancelled by parishioner',
    $results
);

// One cancellation creates one admin notification with the appointment details.
$adminNotifications = request('GET', "$base/notifications/index.php", $cookieAdmin);
$matchingCancellationNotifications = array_values(array_filter(
    $adminNotifications['body']['data']['notifications'] ?? [],
    static fn(array $notification): bool =>
        ($notification['type'] ?? '') === 'appointment_cancelled'
        && (int) ($notification['reference_id'] ?? 0) === $autoApprovedId
));
assertTrue(count($matchingCancellationNotifications) === 1, 'One admin cancellation notification', $results);
if (count($matchingCancellationNotifications) === 1) {
    $notification = $matchingCancellationNotifications[0];
    $notificationMessage = (string) ($notification['message'] ?? '');
    assertTrue(str_contains($notificationMessage, 'Cancel User A'), 'Cancellation notification contains parishioner name', $results);
    assertTrue(str_contains($notificationMessage, 'Pending cancel test'), 'Cancellation notification contains purpose', $results);
    assertTrue(str_contains($notificationMessage, $slot1['date']), 'Cancellation notification contains date', $results);
    assertTrue(str_contains($notificationMessage, substr($slot1['time'], 0, 5)), 'Cancellation notification contains time', $results);
}

$repeatCancel = request('PATCH', "$base/appointments/index.php", $cookieA, [
    'id' => $autoApprovedId,
    'status' => 'Cancelled',
]);
assertTrue($repeatCancel['status'] === 422, 'Repeated cancellation is rejected', $results);
$adminNotificationsAfterRepeat = request('GET', "$base/notifications/index.php", $cookieAdmin);
$matchingAfterRepeat = array_values(array_filter(
    $adminNotificationsAfterRepeat['body']['data']['notifications'] ?? [],
    static fn(array $notification): bool =>
        ($notification['type'] ?? '') === 'appointment_cancelled'
        && (int) ($notification['reference_id'] ?? 0) === $autoApprovedId
));
assertTrue(count($matchingAfterRepeat) === 1, 'Repeated cancellation creates no duplicate notification', $results);

// Slot free again
$afterApprovedCancel = request('GET', "$base/appointments/availability.php?date={$slot1['date']}", $cookieA);
$slotFree = in_array($slot1['time'], $afterApprovedCancel['body']['data']['available'] ?? [], true);
assertTrue($slotFree, 'Slot available again after parishioner cancellation', $results);

// A second automatically approved appointment also remains cancellable by its owner.
$slot2 = findSlot($base, $cookieA);
assertTrue($slot2 !== null, 'Find available slot 2', $results);
$createApproved = request('POST', "$base/appointments/index.php", $cookieA, [
    'appointment_date' => $slot2['date'],
    'appointment_time' => $slot2['time'],
    'purpose' => 'Request Certificate of Marriage',
]);
$approvedId = (int) ($createApproved['body']['data']['id'] ?? 0);
assertTrue(
    $approvedId > 0 && ($createApproved['body']['data']['status'] ?? '') === 'Approved',
    "Create second automatically approved appointment #$approvedId",
    $results
);

$cancelApproved = request('PATCH', "$base/appointments/index.php", $cookieA, [
    'id' => $approvedId,
    'status' => 'Cancelled',
]);
assertTrue(
    $cancelApproved['status'] === 200,
    'Approved appointment cancellation by parishioner succeeds',
    $results
);

$afterApprovedCancel = request('GET', "$base/appointments/availability.php?date={$slot2['date']}", $cookieA);
assertTrue(
    in_array($slot2['time'], $afterApprovedCancel['body']['data']['available'] ?? [], true),
    'Approved appointment slot is released after cancellation',
    $results
);

// Completed → blocked
$slot3 = findSlot($base, $cookieA);
$createDone = request('POST', "$base/appointments/index.php", $cookieA, [
    'appointment_date' => $slot3['date'],
    'appointment_time' => $slot3['time'],
    'purpose' => 'Request Certificate of Marriage',
]);
$doneId = (int) ($createDone['body']['data']['id'] ?? 0);
request('PATCH', "$base/appointments/index.php", $cookieAdmin, ['id' => $doneId, 'status' => 'Completed']);
$cancelDone = request('PATCH', "$base/appointments/index.php", $cookieA, [
    'id' => $doneId,
    'status' => 'Cancelled',
]);
assertTrue($cancelDone['status'] === 422, 'Completed → cancel blocked (422)', $results);

// Another user's appointment → 403
$slot5 = findSlot($base, $cookieA);
$createOwn = request('POST', "$base/appointments/index.php", $cookieA, [
    'appointment_date' => $slot5['date'],
    'appointment_time' => $slot5['time'],
    'purpose' => 'Request Certificate of Marriage',
]);
$ownId = (int) ($createOwn['body']['data']['id'] ?? 0);
$otherCancel = request('PATCH', "$base/appointments/index.php", $cookieB, [
    'id' => $ownId,
    'status' => 'Cancelled',
]);
assertTrue($otherCancel['status'] === 403, "Another user's appointment → 403", $results);

// Parishioner cannot approve
$parishApprove = request('PATCH', "$base/appointments/index.php", $cookieA, [
    'id' => $ownId,
    'status' => 'Approved',
]);
assertTrue($parishApprove['status'] === 403, 'Parishioner cannot approve (403)', $results);

// Admin workflow still works
$adminCancel = request('PATCH', "$base/appointments/index.php", $cookieAdmin, [
    'id' => $ownId,
    'status' => 'Cancelled',
]);
assertTrue($adminCancel['status'] === 200, 'Admin cancel workflow preserved', $results);

// cancelled_at + notification check via DB if available
require_once __DIR__ . '/../config/database.php';
$db = getDB();
$row = $db->prepare('SELECT status, cancelled_at FROM appointments WHERE id = ?');
$row->execute([$autoApprovedId]);
$cancelledRow = $row->fetch(PDO::FETCH_ASSOC);
assertTrue(
    ($cancelledRow['status'] ?? '') === 'Cancelled' && !empty($cancelledRow['cancelled_at']),
    'cancelled_at saved on parishioner cancel',
    $results
);

$notif = $db->prepare(
    "SELECT COUNT(*) FROM notifications WHERE reference_type = 'appointment' AND reference_id = ? AND title LIKE '%Cancelled%'"
);
$notif->execute([$autoApprovedId]);
assertTrue((int) $notif->fetchColumn() >= 1, 'Cancellation notification created (no missing helper)', $results);

$failed = count(array_filter($results, fn($r) => !$r['pass']));
echo "\n" . ($failed === 0 ? "ALL PASSED" : "$failed FAILED") . " (" . count($results) . " checks)\n";
exit($failed === 0 ? 0 : 1);
