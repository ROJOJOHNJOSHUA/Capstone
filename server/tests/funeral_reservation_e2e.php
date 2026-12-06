<?php
/**
 * Funeral reservation workflow test (CLI)
 * Run: php server/tests/funeral_reservation_e2e.php
 */

declare(strict_types=1);

require_once __DIR__ . '/../config/env.php';
require_once __DIR__ . '/../config/database.php';

$base = getenv('API_BASE') ?: 'http://localhost/ParishSystem1/server/api';
$cookieFile = sys_get_temp_dir() . '/parish_funeral_e2e_cookies.txt';
@unlink($cookieFile);

function funeralRequest(string $method, string $url, ?array $json = null, $multipart = null): array
{
    global $cookieFile;
    $ch = curl_init($url);
    $headers = ['Accept: application/json'];
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CUSTOMREQUEST => $method,
        CURLOPT_COOKIEJAR => $cookieFile,
        CURLOPT_COOKIEFILE => $cookieFile,
        CURLOPT_HEADER => true,
    ]);

    if ($json !== null) {
        $headers[] = 'Content-Type: application/json';
        curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($json));
    } elseif ($multipart !== null) {
        curl_setopt($ch, CURLOPT_POSTFIELDS, $multipart);
    }

    curl_setopt($ch, CURLOPT_HTTPHEADER, $headers);
    $raw = curl_exec($ch);
    $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $headerSize = (int) curl_getinfo($ch, CURLINFO_HEADER_SIZE);
    curl_close($ch);
    $body = substr((string) $raw, $headerSize);

    return ['status' => $status, 'body' => json_decode($body, true), 'raw' => $body];
}

function funeralAssert(bool $condition, string $label, array &$results): void
{
    $results[] = $condition;
    echo ($condition ? '[PASS] ' : '[FAIL] ') . $label . PHP_EOL;
}

function funeralLogin(string $base, string $email, string $password): array
{
    return funeralRequest('POST', "$base/auth/login.php", [
        'email' => $email,
        'password' => $password,
    ]);
}

$results = [];
$email = 'funeral_e2e_' . bin2hex(random_bytes(5)) . '@gmail.com';
$fullname = 'Funeral Workflow Tester ' . substr(hash('sha256', $email), 0, 8);
$phone = '09' . str_pad((string) random_int(0, 999999999), 9, '0', STR_PAD_LEFT);
$password = 'FuneralTest123!';
$db = getDB();

echo "=== Funeral Reservation E2E ===\nAPI base: {$base}\n\n";

$register = funeralRequest('POST', "$base/auth/register.php", [
    'fullname' => $fullname,
    'email' => $email,
    'phone' => $phone,
    'address' => 'Test Address',
    'password' => $password,
    'confirm_password' => $password,
]);
funeralAssert(
    in_array($register['status'], [200, 201], true),
    'Register test parishioner (HTTP ' . $register['status'] . ': ' . ($register['body']['message'] ?? 'no API message') . ')',
    $results
);

$userStmt = $db->prepare('SELECT id FROM users WHERE email = ? LIMIT 1');
$userStmt->execute([$email]);
$userId = (int) $userStmt->fetchColumn();
if ($userId > 0) {
    // Keep this test from sending an SMS to a real phone if TextBee is configured.
    $db->prepare('UPDATE users SET phone = ? WHERE id = ?')->execute(['not-a-phone', $userId]);
}
funeralAssert($userId > 0, 'Test parishioner is available', $results);

$login = funeralLogin($base, $email, $password);
funeralAssert($login['status'] === 200, 'Login test parishioner', $results);

$date = null;
$time = null;
$created = null;
$serviceDetails = [
    'deceased_name' => 'Test Deceased',
    'date_of_death' => (new DateTimeImmutable('-10 days'))->format('Y-m-d'),
    'age' => '70',
    'sex' => 'Male',
    'civil_status' => 'Married',
    'residence' => 'Test Address',
    'date_of_inquiry' => date('Y-m-d'),
    'cemetery_type' => 'Ossuary',
    'funeral_service' => 'Funeral Mass',
    'ossuary_chamber' => 'Test chamber',
    'rental' => 'Test rental',
    'maintenance_fee' => 'Test fee',
];
$month = new DateTimeImmutable('first day of this month');
for ($offset = 0; $offset < 8 && $date === null; $offset++) {
    $monthValue = $month->format('Y-m');
    $monthly = funeralRequest('GET', "$base/reservations/availability.php?month={$monthValue}&service_type=Funeral");
    foreach (($monthly['body']['data']['dates'] ?? []) as $candidateDate => $info) {
        if (
            ($info['status'] ?? '') !== 'available'
            || $candidateDate < (new DateTimeImmutable('+8 days'))->format('Y-m-d')
        ) {
            continue;
        }
        $daily = funeralRequest('GET', "$base/reservations/availability.php?date={$candidateDate}&service_type=Funeral");
        $availableTimes = $daily['body']['data']['available'] ?? [];
        foreach ($availableTimes as $candidateTime) {
            $candidatePayload = [
                'service_type' => 'Funeral',
                'reservation_date' => $candidateDate,
                'reservation_time' => (string) $candidateTime,
                'serviceDetails' => $serviceDetails,
                'requirements' => 'Funeral workflow test',
            ];
            $candidateCreated = funeralRequest('POST', "$base/reservations/index.php", $candidatePayload);
            if ($candidateCreated['status'] === 409) {
                continue;
            }
            $date = $candidateDate;
            $time = (string) $candidateTime;
            $created = $candidateCreated;
            break 3;
        }
    }
    $month = $month->modify('+1 month');
}
funeralAssert($date !== null && $time !== null, 'Find an available Funeral schedule', $results);

$reservationId = 0;
if ($date !== null && $time !== null) {
    $payload = [
        'service_type' => 'Funeral',
        'reservation_date' => $date,
        'reservation_time' => $time,
        'serviceDetails' => $serviceDetails,
        'requirements' => 'Funeral workflow test',
    ];

    $reservationId = (int) ($created['body']['data']['id'] ?? 0);
    funeralAssert(
        $created['status'] === 201 && ($created['body']['data']['status'] ?? '') === 'Approved',
        'Create Funeral reservation with no documents and auto-approve',
        $results
    );

    $duplicate = funeralRequest('POST', "$base/reservations/index.php", $payload);
    funeralAssert($duplicate['status'] === 409, 'Reject duplicate conflicting Funeral reservation', $results);
    $parishionerPaid = funeralRequest('PATCH', "$base/reservations/index.php", [
        'id' => $reservationId,
        'status' => 'Paid',
    ]);
    funeralAssert($parishionerPaid['status'] === 409, 'Prevent parishioner payment confirmation', $results);

    $notifications = funeralRequest('GET', "$base/notifications/index.php");
    $approvalNotices = array_filter(
        $notifications['body']['data']['notifications'] ?? [],
        static fn(array $notice): bool => (int) ($notice['reference_id'] ?? 0) === $reservationId
            && ($notice['type'] ?? '') === 'reservation_approved'
    );
    funeralAssert(count($approvalNotices) === 1, 'Create one parishioner approval notification', $results);

    $adminLogin = funeralLogin($base, 'admin@holyfamilyparish.com', 'admin123');
    funeralAssert($adminLogin['status'] === 200, 'Login administrator', $results);
    $adminNotifications = funeralRequest('GET', "$base/notifications/index.php");
    $adminApprovalNotices = array_filter(
        $adminNotifications['body']['data']['notifications'] ?? [],
        static fn(array $notice): bool => (int) ($notice['reference_id'] ?? 0) === $reservationId
            && ($notice['title'] ?? '') === 'Funeral reservation automatically approved'
    );
    funeralAssert(count($adminApprovalNotices) === 1, 'Notify administrator of automatic approval once', $results);
    $calendar = funeralRequest('GET', "$base/calendar/index.php");
    $approvedIsVisible = false;
    foreach ($calendar['body']['data']['events'] ?? [] as $event) {
        if ((int) ($event['record_id'] ?? 0) === $reservationId) $approvedIsVisible = true;
    }
    funeralAssert(!$approvedIsVisible, 'Hide Approved Funeral reservation from Parish Calendar', $results);

    $sharedAvailability = funeralRequest(
        'GET',
        "$base/reservations/availability.php?date={$date}&service_type=Marriage"
    );
    $approvedFuneralBlocksPriest = false;
    foreach ($sharedAvailability['body']['data']['slots'] ?? [] as $slot) {
        if (($slot['time'] ?? '') === $time && ($slot['status'] ?? '') !== 'available') {
            $approvedFuneralBlocksPriest = true;
        }
    }
    funeralAssert($approvedFuneralBlocksPriest, 'Approved Funeral blocks conflicting priest availability', $results);

    $reservationStmt = $db->prepare("UPDATE reservations SET status = 'Under Review' WHERE id = ? AND service_type = 'Funeral'");
    $reservationStmt->execute([$reservationId]);
    $manualApproval = funeralRequest('PATCH', "$base/reservations/index.php", [
        'id' => $reservationId,
        'status' => 'Approved',
    ]);
    funeralAssert($manualApproval['status'] === 409, 'Reject manual Funeral approval', $results);
    $db->prepare("UPDATE reservations SET status = 'Approved' WHERE id = ? AND service_type = 'Funeral'")->execute([$reservationId]);

    $prematureCompletion = funeralRequest('PATCH', "$base/reservations/index.php", [
        'id' => $reservationId,
        'status' => 'Completed',
    ]);
    funeralAssert($prematureCompletion['status'] === 422, 'Block completion while requirements are missing', $results);

    @unlink($cookieFile);
    funeralLogin($base, $email, $password);
    $pngPath = tempnam(sys_get_temp_dir(), 'funeral-doc-');
    file_put_contents($pngPath, base64_decode(
        'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg=='
    ));
    $documentTypes = ['death_certificate', 'funeral_permit', 'endorsement_form'];
    foreach ($documentTypes as $documentType) {
        $upload = funeralRequest('POST', "$base/reservations/documents.php", null, [
            'reservation_id' => (string) $reservationId,
            'document_type' => $documentType,
            'document' => new CURLFile($pngPath, 'image/png', "{$documentType}.png"),
        ]);
        funeralAssert($upload['status'] === 201, "Upload {$documentType}", $results);
    }

    $uploaded = funeralRequest('GET', "$base/reservations/documents.php?reservation_id={$reservationId}");
    $requiredDocuments = array_values(array_filter(
        $uploaded['body']['data']['documents'] ?? [],
        static fn(array $document): bool => in_array(
            (string) ($document['document_type'] ?? ''),
            $documentTypes,
            true
        )
    ));
    $allPending = count($requiredDocuments) === count($documentTypes);
    foreach ($requiredDocuments as $document) {
        if (($document['status'] ?? '') !== 'Pending') $allPending = false;
    }
    funeralAssert($allPending, 'Keep newly uploaded documents pending review', $results);

    $documents = $requiredDocuments;
    $firstDocumentId = (int) ($documents[0]['id'] ?? 0);
    @unlink($cookieFile);
    funeralLogin($base, 'admin@holyfamilyparish.com', 'admin123');
    $rejected = funeralRequest('PATCH', "$base/reservations/documents.php", [
        'document_id' => $firstDocumentId,
        'status' => 'Rejected',
        'remarks' => 'Please replace this test document.',
    ]);
    funeralAssert(
        $rejected['status'] === 200,
        'Reject a document for replacement (HTTP ' . $rejected['status'] . ': ' . ($rejected['body']['message'] ?? 'no API message') . ')',
        $results
    );

    @unlink($cookieFile);
    funeralLogin($base, $email, $password);
    $replace = funeralRequest('POST', "$base/reservations/documents.php", null, [
        'reservation_id' => (string) $reservationId,
        'document_type' => (string) ($documents[0]['document_type'] ?? ''),
        'document' => new CURLFile($pngPath, 'image/png', 'replacement.png'),
    ]);
    funeralAssert(
        $replace['status'] === 201,
        'Replace rejected document after approval (HTTP ' . $replace['status'] . ': ' . ($replace['body']['message'] ?? 'no API message') . ')',
        $results
    );
    @unlink($pngPath);

    @unlink($cookieFile);
    funeralLogin($base, 'admin@holyfamilyparish.com', 'admin123');
    $uploaded = funeralRequest('GET', "$base/reservations/documents.php?reservation_id={$reservationId}");
    foreach ($uploaded['body']['data']['documents'] ?? [] as $document) {
        if (!in_array((string) ($document['document_type'] ?? ''), $documentTypes, true)) continue;
        if (($document['status'] ?? '') === 'Pending') {
            funeralRequest('PATCH', "$base/reservations/documents.php", [
                'document_id' => (int) $document['id'],
                'status' => 'Verified',
            ]);
        }
    }
    $verified = funeralRequest('GET', "$base/reservations/documents.php?reservation_id={$reservationId}");
    funeralAssert(
        (bool) ($verified['body']['data']['document_summary']['complete'] ?? false),
        'Complete all applicable Funeral requirements',
        $results
    );

    $paid = funeralRequest('PATCH', "$base/reservations/index.php", [
        'id' => $reservationId,
        'status' => 'Paid',
    ]);
    funeralAssert($paid['status'] === 200, 'Administrator manually confirms payment', $results);
    $sharedAvailability = funeralRequest(
        'GET',
        "$base/reservations/availability.php?date={$date}&service_type=Marriage"
    );
    $paidFuneralBlocksPriest = false;
    foreach ($sharedAvailability['body']['data']['slots'] ?? [] as $slot) {
        if (($slot['time'] ?? '') === $time && ($slot['status'] ?? '') !== 'available') {
            $paidFuneralBlocksPriest = true;
        }
    }
    funeralAssert($paidFuneralBlocksPriest, 'Paid Funeral continues to block conflicting priest availability', $results);
    $paidAgain = funeralRequest('PATCH', "$base/reservations/index.php", [
        'id' => $reservationId,
        'status' => 'Paid',
    ]);
    funeralAssert($paidAgain['status'] === 200, 'Repeated Paid update is idempotent', $results);

    $calendar = funeralRequest('GET', "$base/calendar/index.php");
    $paidCalendarEntries = 0;
    foreach ($calendar['body']['data']['events'] ?? [] as $event) {
        if ((int) ($event['record_id'] ?? 0) === $reservationId && ($event['status'] ?? '') === 'Paid') {
            $paidCalendarEntries++;
        }
    }
    funeralAssert($paidCalendarEntries === 1, 'Display one Paid Funeral entry on Parish Calendar', $results);

    @unlink($cookieFile);
    funeralLogin($base, $email, $password);
    $notifications = funeralRequest('GET', "$base/notifications/index.php");
    $paidNotices = array_filter(
        $notifications['body']['data']['notifications'] ?? [],
        static fn(array $notice): bool => (int) ($notice['reference_id'] ?? 0) === $reservationId
            && ($notice['type'] ?? '') === 'reservation_paid'
    );
    funeralAssert(count($paidNotices) === 1, 'Create one payment confirmation notification', $results);

    $smsStmt = $db->prepare('SELECT message FROM sms_logs WHERE user_id = ? ORDER BY id DESC LIMIT 20');
    $smsStmt->execute([$userId]);
    $smsMessages = implode("\n", $smsStmt->fetchAll(PDO::FETCH_COLUMN));
    $approvalSmsCount = substr_count($smsMessages, "Funeral reservation has been approved for {$date}");
    $paymentSmsCount = substr_count($smsMessages, 'Your payment has been confirmed');
    funeralAssert($approvalSmsCount === 1, 'Log Funeral approval SMS exactly once', $results);
    funeralAssert($paymentSmsCount === 1, 'Log Funeral payment confirmation SMS exactly once', $results);

    @unlink($cookieFile);
    funeralLogin($base, 'admin@holyfamilyparish.com', 'admin123');
    $completed = funeralRequest('PATCH', "$base/reservations/index.php", [
        'id' => $reservationId,
        'status' => 'Completed',
    ]);
    funeralAssert($completed['status'] === 200, 'Complete Funeral reservation after all requirements are verified', $results);
}

@unlink($cookieFile);
$passed = count(array_filter($results));
$failed = count($results) - $passed;
echo "\n=== Summary: {$passed} passed, {$failed} failed ===\n";
exit($failed > 0 ? 1 : 0);
