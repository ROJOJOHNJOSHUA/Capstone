<?php

declare(strict_types=1);

require_once __DIR__ . '/../config/env.php';
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../utils/parish_management.php';
require_once __DIR__ . '/../utils/documents.php';

ob_start();

function baptismE2EAssert(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
    echo "[PASS] {$message}\n";
}

function baptismE2ERequest(
    string $apiBase,
    string $path,
    string $method,
    string $sessionId,
    array $fields = [],
    array $files = [],
    bool $multipart = false
): array {
    if (!function_exists('curl_init')) {
        throw new RuntimeException('PHP cURL is required for the localhost HTTP test.');
    }

    $headers = [
        'Accept: application/json',
        'Origin: http://localhost:5173',
        'X-Requested-With: XMLHttpRequest',
    ];
    $options = [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => 60,
        CURLOPT_CONNECTTIMEOUT => 10,
        CURLOPT_COOKIE => 'HF_PARISH_SESSION=' . $sessionId,
        CURLOPT_HTTPHEADER => $headers,
    ];

    if ($method === 'GET') {
        $options[CURLOPT_HTTPGET] = true;
    } elseif ($method === 'PATCH') {
        $options[CURLOPT_CUSTOMREQUEST] = 'PATCH';
        $options[CURLOPT_POSTFIELDS] = json_encode($fields, JSON_UNESCAPED_UNICODE);
        $headers[] = 'Content-Type: application/json';
        $options[CURLOPT_HTTPHEADER] = $headers;
    } elseif ($method === 'POST') {
        foreach ($files as $field => $file) {
            $fields[$field] = new CURLFile($file['path'], $file['mime'], $file['name']);
        }
        $options[CURLOPT_POST] = true;
        if ($multipart || $files !== []) {
            $options[CURLOPT_POSTFIELDS] = $fields;
        } else {
            $options[CURLOPT_POSTFIELDS] = json_encode($fields, JSON_UNESCAPED_UNICODE);
            $headers[] = 'Content-Type: application/json';
            $options[CURLOPT_HTTPHEADER] = $headers;
        }
    } else {
        throw new RuntimeException("Unsupported test HTTP method: {$method}");
    }

    $handle = curl_init($apiBase . $path);
    curl_setopt_array($handle, $options);
    $body = curl_exec($handle);
    $error = curl_error($handle);
    $status = (int) curl_getinfo($handle, CURLINFO_HTTP_CODE);
    curl_close($handle);
    if (!is_string($body) || $error !== '') {
        throw new RuntimeException('Localhost API request failed: ' . ($error ?: 'empty response'));
    }

    $payload = json_decode($body, true);
    return [
        'status' => $status,
        'body' => is_array($payload) ? $payload : [],
        'raw' => $body,
    ];
}

function baptismE2EWriteSession(string $sessionId, array $values): void
{
    if (session_status() === PHP_SESSION_ACTIVE) {
        session_write_close();
    }
    session_id($sessionId);
    if (!session_start()) {
        throw new RuntimeException('Could not write an isolated localhost test session.');
    }
    $_SESSION = $values;
    session_write_close();
}

function baptismE2EDestroySession(string $sessionId): void
{
    if ($sessionId === '') {
        return;
    }
    if (session_status() === PHP_SESSION_ACTIVE) {
        session_write_close();
    }
    session_id($sessionId);
    if (session_start()) {
        $_SESSION = [];
        session_destroy();
    }
}

function baptismE2ERemoveDirectory(string $path): void
{
    if (!is_dir($path) || is_link($path)) {
        return;
    }
    foreach (new FilesystemIterator($path, FilesystemIterator::SKIP_DOTS) as $item) {
        if ($item->isDir() && !$item->isLink()) {
            baptismE2ERemoveDirectory($item->getPathname());
        } else {
            unlink($item->getPathname());
        }
    }
    rmdir($path);
}

function baptismE2EFindSlot(PDO $db): array
{
    $today = parishToday();
    $nonBaptismAtSlot = $db->prepare(
        "SELECT COUNT(*) FROM reservations
         WHERE reservation_date = ? AND reservation_time = ?
           AND service_type <> 'Baptism'
           AND status NOT IN ('Rejected', 'Cancelled')"
    );
    $baptismCount = $db->prepare(
        "SELECT COUNT(*) FROM reservations
         WHERE service_type = 'Baptism'
           AND reservation_date = ? AND reservation_time = ?
           AND status IN ('Pending', 'Under Review', 'Approved', 'Paid')"
    );

    for ($offset = 7; $offset <= 180; $offset++) {
        $date = $today->modify("+{$offset} days")->format('Y-m-d');
        foreach (parishScheduleSlots($db, 'Baptism', $date) as $slot) {
            $time = normalizeTime((string) $slot['time']);
            $schedule = parishSlotSchedule($db, 'Baptism', $date, $time);
            if (
                !$schedule
                || !appointmentSlotIsInFuture($date, $time)
                || findParishSlotClosure($db, 'Baptism', $date, $time, (int) $schedule['duration_minutes'])
            ) {
                continue;
            }

            $conflicts = sharedPriestConflictPeriodsForDate($db, $date, 'Baptism');
            if ($conflicts['morning'] || $conflicts['afternoon']) {
                continue;
            }

            $nonBaptismAtSlot->execute([$date, $time]);
            if ((int) $nonBaptismAtSlot->fetchColumn() > 0) {
                continue;
            }
            $baptismCount->execute([$date, $time]);
            $count = (int) $baptismCount->fetchColumn();
            if ($count > 18) {
                continue;
            }
            return ['date' => $date, 'time' => $time, 'count' => $count];
        }
    }

    throw new RuntimeException('Could not find an open future Baptism schedule for the local test.');
}

function baptismE2EContainsReservation(array $events, int $reservationId): bool
{
    foreach ($events as $event) {
        if ((int) ($event['record_id'] ?? 0) === $reservationId) {
            return true;
        }
    }
    return false;
}

$apiBase = rtrim(getenv('API_BASE') ?: 'http://localhost/ParishSystem1/server/api', '/');
$db = null;
$testUserId = 0;
$userSessionId = '';
$adminSessionId = '';
$fixtureDirectory = '';
$uploadRoot = realpath(__DIR__ . '/../uploads');
$fixtureId = bin2hex(random_bytes(6));
$exitCode = 0;

try {
    baptismE2EAssert(
        strtolower((string) getenv('APP_ENV')) === 'development'
            && getenv('DB_NAME') === 'holy_family_parish',
        'Test is limited to the local development database.'
    );
    $apiHost = strtolower((string) parse_url($apiBase, PHP_URL_HOST));
    baptismE2EAssert(
        in_array($apiHost, ['localhost', '127.0.0.1'], true)
            && str_ends_with($apiBase, '/ParishSystem1/server/api'),
        'Test API base is localhost only.'
    );
    baptismE2EAssert($uploadRoot !== false, 'Local reservation upload root is available.');

    $db = getDB();
    $slot = baptismE2EFindSlot($db);
    $adminStmt = $db->query("SELECT id, fullname, email FROM users WHERE role = 'admin' ORDER BY id LIMIT 1");
    $admin = $adminStmt->fetch(PDO::FETCH_ASSOC);
    baptismE2EAssert(is_array($admin), 'A local admin account is available.');

    $fullname = 'Synthetic Baptism Test ' . $fixtureId;
    $email = "baptism-e2e-{$fixtureId}@example.invalid";
    $userInsert = $db->prepare(
        "INSERT INTO users (fullname, email, phone, address, password, role)
         VALUES (?, ?, '', ?, ?, 'user')"
    );
    $userInsert->execute([
        $fullname,
        $email,
        'Synthetic localhost test address',
        password_hash(bin2hex(random_bytes(24)), PASSWORD_DEFAULT),
    ]);
    $testUserId = (int) $db->lastInsertId();

    $userSessionId = bin2hex(random_bytes(16));
    $adminSessionId = bin2hex(random_bytes(16));
    baptismE2EWriteSession($userSessionId, [
        'user_id' => $testUserId,
        'role' => 'user',
        'email' => $email,
        'fullname' => $fullname,
        'last_activity' => time(),
    ]);
    baptismE2EWriteSession($adminSessionId, [
        'user_id' => (int) $admin['id'],
        'role' => 'admin',
        'email' => (string) $admin['email'],
        'fullname' => (string) $admin['fullname'],
        'last_activity' => time(),
    ]);

    $fixtureDirectory = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'baptism-e2e-' . $fixtureId;
    baptismE2EAssert(mkdir($fixtureDirectory, 0700), 'Isolated synthetic file directory created.');
    $validImagePath = $fixtureDirectory . DIRECTORY_SEPARATOR . 'synthetic.png';
    $png = base64_decode(
        'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==',
        true
    );
    baptismE2EAssert(
        is_string($png) && file_put_contents($validImagePath, $png) === strlen($png),
        'Synthetic upload image created.'
    );
    $invalidFilePath = $fixtureDirectory . DIRECTORY_SEPARATOR . 'invalid.txt';
    file_put_contents($invalidFilePath, 'not a supported document');

    $serviceDetails = [
        'child_first_name' => 'Synthetic',
        'child_middle_name' => 'Test',
        'child_last_name' => $fixtureId,
        'child_birthdate' => parishToday()->modify('-30 days')->format('Y-m-d'),
        'child_birth_place' => 'Synthetic Test Hospital',
        'child_sex' => 'Male',
        'child_address_street' => 'Test Street',
        'child_address_barangay' => 'Test Barangay',
        'child_address_municipality' => 'Pilar',
        'child_address_province' => 'Sorsogon',
        'father_full_name' => 'Synthetic Father ' . $fixtureId,
        'mother_full_name' => 'Synthetic Mother ' . $fixtureId,
        'requester_contact_number' => '09123456789',
        'sponsor_name' => 'Synthetic Sponsor ' . $fixtureId,
        'sponsor_contact_number' => '09123456788',
    ];
    $baseFields = [
        'service_type' => 'Baptism',
        'reservation_date' => $slot['date'],
        'reservation_time' => $slot['time'],
        'serviceDetails' => json_encode($serviceDetails, JSON_UNESCAPED_UNICODE),
        'requirements' => 'Synthetic local E2E fixture',
    ];
    $documentTypes = [
        'baptismal_certificate',
        'sponsor_baptismal_certificate',
        'mother_birth_certificate',
        'father_birth_certificate',
    ];
    $validFiles = [];
    foreach ($documentTypes as $documentType) {
        $validFiles[$documentType] = [
            'path' => $validImagePath,
            'mime' => 'image/png',
            'name' => $documentType . '.png',
        ];
    }

    $missingDocuments = baptismE2ERequest(
        $apiBase,
        '/reservations/index.php',
        'POST',
        $userSessionId,
        $baseFields,
        ['unused_test_field' => ['path' => $validImagePath, 'mime' => 'image/png', 'name' => 'unused.png']],
        true
    );
    baptismE2EAssert(
        $missingDocuments['status'] === 422,
        'Reject reservation when required documents are missing.'
    );

    $missingPersonalDetails = $serviceDetails;
    unset($missingPersonalDetails['child_birth_place']);
    $missingDetailsFields = $baseFields;
    $missingDetailsFields['serviceDetails'] = json_encode($missingPersonalDetails, JSON_UNESCAPED_UNICODE);
    $missingDetails = baptismE2ERequest(
        $apiBase,
        '/reservations/index.php',
        'POST',
        $userSessionId,
        $missingDetailsFields,
        $validFiles
    );
    baptismE2EAssert(
        $missingDetails['status'] === 422,
        'Reject reservation when mandatory child information is missing.'
    );

    $invalidFiles = $validFiles;
    $invalidFiles['father_birth_certificate'] = [
        'path' => $invalidFilePath,
        'mime' => 'text/plain',
        'name' => 'invalid.txt',
    ];
    $invalidUpload = baptismE2ERequest(
        $apiBase,
        '/reservations/index.php',
        'POST',
        $userSessionId,
        $baseFields,
        $invalidFiles
    );
    baptismE2EAssert($invalidUpload['status'] === 422, 'Reject an unsupported document file.');

    $created = baptismE2ERequest(
        $apiBase,
        '/reservations/index.php',
        'POST',
        $userSessionId,
        $baseFields,
        $validFiles
    );
    $reservationId = (int) ($created['body']['data']['id'] ?? 0);
    baptismE2EAssert(
        $created['status'] === 201
            && $reservationId > 0
            && ($created['body']['data']['status'] ?? '') === 'Approved',
        'Automatically approve a complete Baptism reservation.'
    );

    $duplicate = baptismE2ERequest(
        $apiBase,
        '/reservations/index.php',
        'POST',
        $userSessionId,
        $baseFields,
        $validFiles
    );
    $activeAtSlot = $db->prepare(
        "SELECT COUNT(*) FROM reservations
         WHERE service_type = 'Baptism' AND reservation_date = ? AND reservation_time = ?
           AND status IN ('Pending', 'Under Review', 'Approved', 'Paid')"
    );
    $activeAtSlot->execute([$slot['date'], $slot['time']]);
    baptismE2EAssert(
        $duplicate['status'] === 409
            && (int) $activeAtSlot->fetchColumn() === (int) $slot['count'] + 1,
        'Reject duplicate child reservations without creating a second entry.'
    );

    $capacityFixtureCount = max(0, 20 - ((int) $slot['count'] + 1));
    if ($capacityFixtureCount > 0) {
        $filler = $db->prepare(
            "INSERT INTO reservations
             (user_id, service_type, reservation_date, reservation_time, requirements, service_details, status)
             VALUES (?, 'Baptism', ?, ?, 'Synthetic capacity fixture', '{}', 'Approved')"
        );
        for ($index = 0; $index < $capacityFixtureCount; $index++) {
            $filler->execute([$testUserId, $slot['date'], $slot['time']]);
        }
    }

    $documentList = baptismE2ERequest(
        $apiBase,
        '/reservations/documents.php?reservation_id=' . $reservationId,
        'GET',
        $userSessionId
    );
    $uploadedDocuments = $documentList['body']['data']['documents'] ?? [];
    $uploadedTypes = [];
    $documentsRemainPending = true;
    $firstDocumentId = 0;
    foreach ($uploadedDocuments as $document) {
        if (!in_array((string) ($document['document_type'] ?? ''), $documentTypes, true)) {
            continue;
        }
        $uploadedTypes[] = (string) $document['document_type'];
        if ($firstDocumentId === 0) {
            $firstDocumentId = (int) ($document['id'] ?? 0);
        }
        if (($document['status'] ?? '') !== 'Pending') {
            $documentsRemainPending = false;
        }
    }
    sort($uploadedTypes);
    $expectedTypes = $documentTypes;
    sort($expectedTypes);
    baptismE2EAssert(
        $uploadedTypes === $expectedTypes && $documentsRemainPending,
        'Store all four documents as uploaded but not verified.'
    );
    baptismE2EAssert(
        (bool) ($documentList['body']['data']['document_summary']['complete'] ?? false),
        'Count valid Baptism uploads as satisfying requirements without verification.'
    );

    $verifyAttempt = baptismE2ERequest(
        $apiBase,
        '/reservations/documents.php',
        'PATCH',
        $adminSessionId,
        ['document_id' => $firstDocumentId, 'status' => 'Verified']
    );
    baptismE2EAssert(
        $verifyAttempt['status'] === 409,
        'Prevent manual document verification for Baptism.'
    );

    $capacityStatus = baptismE2ERequest(
        $apiBase,
        '/reservations/availability.php?date=' . $slot['date'] . '&service_type=Baptism',
        'GET',
        $userSessionId
    );
    $baptismSchedule = $capacityStatus['body']['data']['slots'][0] ?? [];
    baptismE2EAssert(
        ($baptismSchedule['status'] ?? '') === 'full'
            && (int) ($baptismSchedule['reservation_count'] ?? 0) === 20,
        'Mark the schedule full at 20 Approved/Paid Baptisms.'
    );

    $twentyFirst = baptismE2ERequest(
        $apiBase,
        '/reservations/index.php',
        'POST',
        $userSessionId,
        $baseFields,
        $validFiles
    );
    baptismE2EAssert(
        in_array($twentyFirst['status'], [409, 422], true),
        'Reject the 21st reservation for the full schedule.'
    );

    $marriageAvailability = baptismE2ERequest(
        $apiBase,
        '/reservations/availability.php?date=' . $slot['date'] . '&service_type=Marriage',
        'GET',
        $userSessionId
    );
    $morningSlotBlocked = false;
    foreach ($marriageAvailability['body']['data']['slots'] ?? [] as $availabilitySlot) {
        if (
            normalizeTime((string) ($availabilitySlot['time'] ?? '')) === '09:00:00'
            && ($availabilitySlot['status'] ?? '') === 'full'
            && !empty($availabilitySlot['blocked_by_priest'])
        ) {
            $morningSlotBlocked = true;
        }
    }
    baptismE2EAssert(
        $morningSlotBlocked,
        'An Approved Baptism blocks conflicting shared-priest schedules.'
    );

    $approvedCalendar = baptismE2ERequest(
        $apiBase,
        '/calendar/index.php',
        'GET',
        $adminSessionId
    );
    baptismE2EAssert(
        !baptismE2EContainsReservation(
            $approvedCalendar['body']['data']['events'] ?? [],
            $reservationId
        ),
        'Keep Approved Baptism reservations hidden from the Parish Calendar.'
    );

    $parishionerPaid = baptismE2ERequest(
        $apiBase,
        '/reservations/index.php',
        'PATCH',
        $userSessionId,
        ['id' => $reservationId, 'status' => 'Paid']
    );
    baptismE2EAssert(
        $parishionerPaid['status'] === 409,
        'Prevent parishioners from confirming payment.'
    );

    $adminPaid = baptismE2ERequest(
        $apiBase,
        '/reservations/index.php',
        'PATCH',
        $adminSessionId,
        ['id' => $reservationId, 'status' => 'Paid']
    );
    baptismE2EAssert($adminPaid['status'] === 200, 'Allow an administrator to confirm payment.');

    $paidAvailability = baptismE2ERequest(
        $apiBase,
        '/reservations/availability.php?date=' . $slot['date'] . '&service_type=Marriage',
        'GET',
        $userSessionId
    );
    $paidBaptismStillBlocksPriest = false;
    foreach ($paidAvailability['body']['data']['slots'] ?? [] as $availabilitySlot) {
        if (
            normalizeTime((string) ($availabilitySlot['time'] ?? '')) === '09:00:00'
            && ($availabilitySlot['status'] ?? '') === 'full'
            && !empty($availabilitySlot['blocked_by_priest'])
        ) {
            $paidBaptismStillBlocksPriest = true;
        }
    }
    baptismE2EAssert(
        $paidBaptismStillBlocksPriest,
        'A Paid Baptism continues to block conflicting shared-priest schedules.'
    );

    $paidCalendar = baptismE2ERequest(
        $apiBase,
        '/calendar/index.php',
        'GET',
        $adminSessionId
    );
    $paidEntries = array_values(array_filter(
        $paidCalendar['body']['data']['events'] ?? [],
        static fn(array $event): bool => (int) ($event['record_id'] ?? 0) === $reservationId
            && ($event['status'] ?? '') === 'Paid'
    ));
    baptismE2EAssert(count($paidEntries) === 1, 'Display one Paid Baptism entry on the Parish Calendar.');

    $notificationCounts = $db->prepare(
        "SELECT user_id, type, COUNT(*) AS total
         FROM notifications
         WHERE reference_type = 'reservation' AND reference_id = ?
         GROUP BY user_id, type"
    );
    $notificationCounts->execute([$reservationId]);
    $notificationRows = $notificationCounts->fetchAll(PDO::FETCH_ASSOC);
    $userApprovalNoticeCount = 0;
    $userPaidNoticeCount = 0;
    $adminApprovalNoticeCount = 0;
    foreach ($notificationRows as $notification) {
        if ((int) $notification['user_id'] === $testUserId && $notification['type'] === 'reservation_approved') {
            $userApprovalNoticeCount = (int) $notification['total'];
        }
        if ((int) $notification['user_id'] === $testUserId && $notification['type'] === 'reservation_paid') {
            $userPaidNoticeCount = (int) $notification['total'];
        }
        if (
            $notification['type'] === 'reservation'
            && (int) $notification['user_id'] === (int) $admin['id']
        ) {
            $adminApprovalNoticeCount += (int) $notification['total'];
        }
    }
    baptismE2EAssert(
        $userApprovalNoticeCount === 1 && $userPaidNoticeCount === 1,
        'Send one parishioner notification for approval and one for payment.'
    );
    baptismE2EAssert(
        $adminApprovalNoticeCount === 1,
        'Notify the administrator exactly once about the automatically approved reservation.'
    );

    $funeralDetails = [
        'deceased_name' => 'Synthetic Test Deceased',
        'date_of_death' => parishToday()->modify('-10 days')->format('Y-m-d'),
        'age' => '70',
        'sex' => 'Male',
        'civil_status' => 'Married',
        'residence' => 'Synthetic Test Address',
        'date_of_inquiry' => parishToday()->format('Y-m-d'),
        'cemetery_type' => 'Ossuary',
        'funeral_service' => 'Funeral Mass',
        'ossuary_chamber' => 'Synthetic test chamber',
        'rental' => 'Synthetic test rental',
        'maintenance_fee' => 'Synthetic test fee',
    ];
    $funeralConflict = baptismE2ERequest(
        $apiBase,
        '/reservations/index.php',
        'POST',
        $userSessionId,
        [
            'service_type' => 'Funeral',
            'reservation_date' => $slot['date'],
            'reservation_time' => '09:00:00',
            'serviceDetails' => json_encode($funeralDetails, JSON_UNESCAPED_UNICODE),
            'requirements' => 'Synthetic shared-priest conflict test',
        ],
        [],
        true
    );
    baptismE2EAssert(
        $funeralConflict['status'] === 409,
        'Reject a conflicting service against a Paid Baptism.'
    );

    $completed = baptismE2ERequest(
        $apiBase,
        '/reservations/index.php',
        'PATCH',
        $adminSessionId,
        ['id' => $reservationId, 'status' => 'Completed']
    );
    baptismE2EAssert($completed['status'] === 200, 'Allow completion after all requirements are uploaded.');
    $completedAgain = baptismE2ERequest(
        $apiBase,
        '/reservations/index.php',
        'PATCH',
        $adminSessionId,
        ['id' => $reservationId, 'status' => 'Completed']
    );
    $recordCount = $db->prepare('SELECT COUNT(*) FROM parish_records WHERE reservation_id = ?');
    $recordCount->execute([$reservationId]);
    baptismE2EAssert(
        $completedAgain['status'] === 200 && (int) $recordCount->fetchColumn() === 1,
        'Create exactly one Centralized Digital Record on completion.'
    );

    $completedCalendar = baptismE2ERequest(
        $apiBase,
        '/calendar/index.php',
        'GET',
        $adminSessionId
    );
    baptismE2EAssert(
        !baptismE2EContainsReservation(
            $completedCalendar['body']['data']['events'] ?? [],
            $reservationId
        ),
        'Keep Completed Baptism reservations hidden from the Parish Calendar.'
    );

    $smsCount = $db->prepare('SELECT COUNT(*) FROM sms_logs WHERE user_id = ?');
    $smsCount->execute([$testUserId]);
    baptismE2EAssert(
        (int) $smsCount->fetchColumn() === 0,
        'Keep SMS delivery disabled for the synthetic account with no phone number.'
    );
} catch (Throwable $e) {
    fwrite(STDERR, 'Baptism localhost HTTP E2E failed: ' . $e->getMessage() . PHP_EOL);
    $exitCode = 1;
} finally {
    if ($db instanceof PDO) {
        try {
            $reservationIds = [];
            if ($testUserId > 0) {
                $userReservations = $db->prepare(
                    "SELECT id FROM reservations WHERE user_id = ? AND service_type = 'Baptism'"
                );
                $userReservations->execute([$testUserId]);
                $reservationIds = array_map('intval', $userReservations->fetchAll(PDO::FETCH_COLUMN));
            }

            if ($reservationIds !== []) {
                $placeholders = implode(',', array_fill(0, count($reservationIds), '?'));
                $db->prepare(
                    "DELETE FROM notifications
                     WHERE reference_type = 'reservation' AND reference_id IN ({$placeholders})"
                )->execute($reservationIds);
                $db->prepare(
                    "DELETE FROM system_logs
                     WHERE target_type = 'Reservation' AND target_id IN ({$placeholders})"
                )->execute($reservationIds);
                $db->prepare(
                    "DELETE FROM parish_records WHERE reservation_id IN ({$placeholders})"
                )->execute($reservationIds);
                $db->prepare(
                    "DELETE FROM reservation_documents WHERE reservation_id IN ({$placeholders})"
                )->execute($reservationIds);
                $db->prepare(
                    "DELETE FROM reservations WHERE id IN ({$placeholders})"
                )->execute($reservationIds);
            }

            if ($testUserId > 0) {
                $db->prepare('DELETE FROM sms_logs WHERE user_id = ?')->execute([$testUserId]);
                $db->prepare('DELETE FROM users WHERE id = ?')->execute([$testUserId]);
                $remainingUser = $db->prepare('SELECT COUNT(*) FROM users WHERE id = ?');
                $remainingUser->execute([$testUserId]);
                if ((int) $remainingUser->fetchColumn() !== 0) {
                    throw new RuntimeException('Synthetic test account cleanup failed.');
                }
            }

            if ($uploadRoot !== false) {
                foreach ($reservationIds as $reservationId) {
                    $path = $uploadRoot . DIRECTORY_SEPARATOR . generateReservationFolder($reservationId);
                    $resolved = realpath($path);
                    if ($resolved !== false && strpos($resolved, $uploadRoot . DIRECTORY_SEPARATOR) === 0) {
                        baptismE2ERemoveDirectory($resolved);
                    }
                }
            }
        } catch (Throwable $cleanupError) {
            fwrite(STDERR, 'Baptism E2E cleanup failed: ' . $cleanupError->getMessage() . PHP_EOL);
            $exitCode = 1;
        }
    }

    baptismE2EDestroySession($userSessionId);
    baptismE2EDestroySession($adminSessionId);
    if ($fixtureDirectory !== '' && is_dir($fixtureDirectory)) {
        baptismE2ERemoveDirectory($fixtureDirectory);
    }
    if ($fixtureDirectory !== '' && file_exists($fixtureDirectory)) {
        fwrite(STDERR, 'Baptism E2E temporary files were not cleaned up.' . PHP_EOL);
        $exitCode = 1;
    }
}

ob_end_flush();
exit($exitCode);
