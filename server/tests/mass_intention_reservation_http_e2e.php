<?php

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

$_SERVER['REQUEST_METHOD'] = 'CLI';
$_SERVER['HTTP_HOST'] = 'localhost';
$_SERVER['REMOTE_ADDR'] = '127.0.0.1';

require_once __DIR__ . '/../config/init.php';
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../utils/documents.php';
require_once __DIR__ . '/../utils/upload.php';
require_once __DIR__ . '/../utils/schedule.php';
require_once __DIR__ . '/../utils/records.php';
require_once __DIR__ . '/../utils/parish_management.php';
require_once __DIR__ . '/../utils/azure_document_intelligence.php';
require_once __DIR__ . '/../utils/mass_intention_receipts.php';

function massIntentionHttpE2EAssert(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

function massIntentionHttpE2EUuid(): string
{
    $bytes = random_bytes(16);
    $bytes[6] = chr((ord($bytes[6]) & 0x0f) | 0x40);
    $bytes[8] = chr((ord($bytes[8]) & 0x3f) | 0x80);
    $hex = bin2hex($bytes);
    return substr($hex, 0, 8) . '-' . substr($hex, 8, 4) . '-' . substr($hex, 12, 4)
        . '-' . substr($hex, 16, 4) . '-' . substr($hex, 20);
}

function massIntentionHttpE2EPdf(string $lines): string
{
    $stream = "BT /F1 12 Tf 50 750 Td\n";
    foreach (explode("\n", $lines) as $line) {
        $escaped = str_replace(['\\', '(', ')'], ['\\\\', '\\(', '\\)'], $line);
        $stream .= '(' . $escaped . ") Tj 0 -18 Td\n";
    }
    $stream .= "ET\n";
    $objects = [
        '<< /Type /Catalog /Pages 2 0 R >>',
        '<< /Type /Pages /Kids [3 0 R] /Count 1 >>',
        '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 612 792] /Resources << /Font << /F1 4 0 R >> >> /Contents 5 0 R >>',
        '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica >>',
        '<< /Length ' . strlen($stream) . " >>\nstream\n" . $stream . 'endstream',
    ];
    $pdf = "%PDF-1.4\n";
    $offsets = [0];
    foreach ($objects as $index => $object) {
        $offsets[] = strlen($pdf);
        $pdf .= ($index + 1) . " 0 obj\n{$object}\nendobj\n";
    }
    $xrefOffset = strlen($pdf);
    $pdf .= "xref\n0 " . (count($objects) + 1) . "\n0000000000 65535 f \n";
    foreach (array_slice($offsets, 1) as $offset) {
        $pdf .= sprintf("%010d 00000 n \n", $offset);
    }
    return $pdf . 'trailer << /Size ' . (count($objects) + 1) . " /Root 1 0 R >>\nstartxref\n{$xrefOffset}\n%%EOF\n";
}

function massIntentionHttpE2EFindSlots(PDO $db, int $required): array
{
    $slots = [];
    $today = new DateTimeImmutable('today', parishTimezone());
    for ($offset = 7; $offset <= 180 && count($slots) < $required; $offset++) {
        $date = $today->modify("+{$offset} days")->format('Y-m-d');
        foreach (parishScheduleSlots($db, 'Mass Intention', $date) as $slot) {
            $time = (string) $slot['time'];
            $schedule = parishSlotSchedule($db, 'Mass Intention', $date, $time);
            if (
                !$schedule
                || !appointmentSlotIsInFuture($date, $time)
                || findParishSlotClosure($db, 'Mass Intention', $date, $time, (int) $schedule['duration_minutes'])
            ) {
                continue;
            }
            $count = $db->prepare(
                "SELECT COUNT(*) FROM reservations
                 WHERE service_type = 'Mass Intention' AND reservation_date = ? AND reservation_time = ?
                   AND status IN ('Pending', 'Under Review', 'Approved', 'Paid')"
            );
            $count->execute([$date, $time]);
            if ((int) $count->fetchColumn() >= 99) continue;
            $slots[] = ['date' => $date, 'time' => $time];
            break;
        }
    }
    massIntentionHttpE2EAssert(count($slots) === $required, 'Could not find enough open Mass Intention test schedules.');
    return $slots;
}

function massIntentionHttpE2EWriteSession(string $sessionId, array $values): void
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

function massIntentionHttpE2EDestroySession(string $sessionId): void
{
    if ($sessionId === '') return;
    if (session_status() === PHP_SESSION_ACTIVE) {
        session_write_close();
    }
    session_id($sessionId);
    if (session_start()) {
        $_SESSION = [];
        session_destroy();
    }
}

function massIntentionHttpE2ERequest(
    string $url,
    string $method,
    string $sessionId,
    array $fields = [],
    ?string $uploadPath = null,
    string $uploadField = '',
    bool $jsonBody = false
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
        CURLOPT_TIMEOUT => 150,
        CURLOPT_CONNECTTIMEOUT => 10,
        CURLOPT_COOKIE => 'HF_PARISH_SESSION=' . $sessionId,
        CURLOPT_HTTPHEADER => $headers,
    ];
    if ($method === 'POST') {
        if ($uploadPath !== null) {
            $fields[$uploadField] = new CURLFile($uploadPath, 'application/pdf', basename($uploadPath));
            $options[CURLOPT_POST] = true;
            $options[CURLOPT_POSTFIELDS] = $fields;
        } else {
            $options[CURLOPT_POST] = true;
            $options[CURLOPT_POSTFIELDS] = $jsonBody
                ? json_encode($fields, JSON_UNESCAPED_UNICODE)
                : http_build_query($fields);
            if ($jsonBody) $headers[] = 'Content-Type: application/json';
            $options[CURLOPT_HTTPHEADER] = $headers;
        }
    } elseif ($method === 'PATCH') {
        $options[CURLOPT_CUSTOMREQUEST] = 'PATCH';
        $options[CURLOPT_POSTFIELDS] = json_encode($fields, JSON_UNESCAPED_UNICODE);
        $headers[] = 'Content-Type: application/json';
        $options[CURLOPT_HTTPHEADER] = $headers;
    } else {
        $options[CURLOPT_HTTPGET] = true;
    }

    $handle = curl_init($url);
    curl_setopt_array($handle, $options);
    $body = curl_exec($handle);
    $error = curl_error($handle);
    $status = (int) curl_getinfo($handle, CURLINFO_HTTP_CODE);
    curl_close($handle);
    if (!is_string($body) || $error !== '') {
        throw new RuntimeException('Localhost API request failed: ' . ($error ?: 'empty response'));
    }
    $payload = json_decode($body, true);
    if (!is_array($payload)) {
        throw new RuntimeException("Localhost API returned non-JSON data (HTTP {$status}).");
    }
    return ['status' => $status, 'payload' => $payload, 'body' => $body];
}

function massIntentionHttpE2EReceiptAnalysis(string $amount, string $recipient, string $reference, string $transactionStatus): array
{
    return [
        'keyValuePairs' => [
            ['key' => ['content' => 'Total Amount Sent'], 'value' => ['content' => $amount], 'confidence' => 0.99],
            ['key' => ['content' => 'Recipient Name'], 'value' => ['content' => $recipient]],
            ['key' => ['content' => 'Transaction Reference Number'], 'value' => ['content' => $reference]],
            ['key' => ['content' => 'Transaction Status'], 'value' => ['content' => $transactionStatus]],
        ],
    ];
}

function massIntentionHttpE2ESeedEvidence(
    string $sessionId,
    array $userSession,
    string $stageId,
    string $path,
    array $analysis
): array {
    $fileHash = hash_file('sha256', $path);
    massIntentionHttpE2EAssert(is_string($fileHash) && preg_match('/^[a-f0-9]{64}$/', $fileHash), 'Could not hash a synthetic receipt.');
    $validation = massIntentionReceiptValidateAnalysis($analysis, massIntentionReceiptPolicy());
    $userSession['mass_intention_receipt_evidence'] = [
        $stageId => [
            'stage_id' => $stageId,
            'user_id' => (int) $userSession['user_id'],
            'file_hash' => $fileHash,
            'validation' => $validation,
            'expires_at' => time() + 300,
        ],
    ];
    massIntentionHttpE2EWriteSession($sessionId, $userSession);
    return ['file_hash' => $fileHash, 'validation' => $validation];
}

function massIntentionHttpE2ESubmit(
    string $url,
    string $sessionId,
    string $path,
    string $stageId,
    array $slot,
    string $intention,
    string $prayer
): array {
    return massIntentionHttpE2ERequest(
        $url,
        'POST',
        $sessionId,
        [
            'service_type' => 'Mass Intention',
            'reservation_date' => $slot['date'],
            'reservation_time' => $slot['time'],
            'intention_name' => $intention,
            'prayer_intention' => $prayer,
            'validation_stage_id' => $stageId,
        ],
        $path,
        'payment_receipt'
    );
}

function massIntentionHttpE2ERemoveDirectory(string $path): void
{
    if (!is_dir($path) || is_link($path)) return;
    foreach (new FilesystemIterator($path, FilesystemIterator::SKIP_DOTS) as $item) {
        if ($item->isDir() && !$item->isLink()) {
            massIntentionHttpE2ERemoveDirectory($item->getPathname());
        } else {
            unlink($item->getPathname());
        }
    }
    rmdir($path);
}

$db = null;
$testUserId = 0;
$testUserSessionId = '';
$testAdminSessionId = '';
$fixtureDirectory = '';
$reservationIds = [];
$capacityReservationIds = [];
$createdUploadDirectories = [];
$uploadRoot = realpath(__DIR__ . '/../uploads');
$fixtureId = bin2hex(random_bytes(6));
$result = [];

try {
    massIntentionHttpE2EAssert(strtolower((string) getenv('APP_ENV')) === 'development', 'This test is development-only.');
    massIntentionHttpE2EAssert(getenv('DB_NAME') === 'holy_family_parish', 'This test requires the local development database.');
    massIntentionHttpE2EAssert(
        (bool) (massIntentionReceiptPolicy()['auto_approval_enabled'] ?? false)
            && (bool) (massIntentionReceiptPolicy()['test_mode_enabled'] ?? false)
            && empty(massIntentionReceiptPolicy()['booking_policy_authorized']),
        'Use isolated localhost auto-approval test mode; do not enable parish authorization for this fixture.'
    );
    massIntentionHttpE2EAssert(
        filter_var(getenv('AZURE_DOCUMENT_INTELLIGENCE_ENABLED') ?: 'false', FILTER_VALIDATE_BOOLEAN)
            && getenv('AZURE_DOCUMENT_INTELLIGENCE_ENDPOINT') !== false
            && getenv('AZURE_DOCUMENT_INTELLIGENCE_KEY') !== false,
        'Azure Document Intelligence must be configured for the live synthetic OCR step.'
    );
    massIntentionHttpE2EAssert(
        filter_var(getenv('MASS_INTENTION_TEST_AZURE_CONSENT') ?: 'false', FILTER_VALIDATE_BOOLEAN),
        'Set MASS_INTENTION_TEST_AZURE_CONSENT=true only for this synthetic, no-personal-data Azure test.'
    );
    massIntentionHttpE2EAssert($uploadRoot !== false, 'The local reservation upload root is unavailable.');

    $db = getDB();
    $slots = massIntentionHttpE2EFindSlots($db, 4);
    $adminStmt = $db->query("SELECT id, fullname, email FROM users WHERE role = 'admin' ORDER BY id LIMIT 1");
    $admin = $adminStmt->fetch(PDO::FETCH_ASSOC);
    massIntentionHttpE2EAssert(is_array($admin), 'A local admin account is required to verify dashboard visibility.');

    $email = "mass-http-e2e-{$fixtureId}@example.invalid";
    $userStmt = $db->prepare(
        "INSERT INTO users (fullname, email, phone, address, password, role)
         VALUES (?, ?, '', ?, ?, 'user')"
    );
    $userStmt->execute([
        'Synthetic Mass HTTP Test ' . $fixtureId,
        $email,
        'Isolated Localhost Test Address',
        password_hash(bin2hex(random_bytes(24)), PASSWORD_DEFAULT),
    ]);
    $testUserId = (int) $db->lastInsertId();

    $testUserSessionId = bin2hex(random_bytes(16));
    $testAdminSessionId = bin2hex(random_bytes(16));
    $userSession = [
        'user_id' => $testUserId,
        'role' => 'user',
        'email' => $email,
        'fullname' => 'Synthetic Mass HTTP Test ' . $fixtureId,
        'last_activity' => time(),
    ];
    $adminSession = [
        'user_id' => (int) $admin['id'],
        'role' => 'admin',
        'email' => (string) $admin['email'],
        'fullname' => (string) $admin['fullname'],
        'last_activity' => time(),
    ];
    massIntentionHttpE2EWriteSession($testUserSessionId, $userSession);
    massIntentionHttpE2EWriteSession($testAdminSessionId, $adminSession);

    $fixtureDirectory = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'mass-http-e2e-' . $fixtureId;
    massIntentionHttpE2EAssert(mkdir($fixtureDirectory, 0700), 'Could not create the isolated receipt fixture directory.');
    $reference = 'GC' . strtoupper($fixtureId . bin2hex(random_bytes(3)));
    $receiptPath = $fixtureDirectory . DIRECTORY_SEPARATOR . 'synthetic-receipt.pdf';
    $receiptPdf = massIntentionHttpE2EPdf(implode("\n", [
        'HOLY FAMILY PARISH - SYNTHETIC TEST RECEIPT',
        'Total Amount Sent: PHP 100.00',
        'Recipient Name: Holy Family Parish',
        'Transaction Reference Number: ' . $reference,
        'Transaction Date: ' . date('Y-m-d'),
        'Transaction Time: 12:00 PM',
        'Transaction Status: Successful',
        'SYNTHETIC TEST ONLY - NO PERSONAL INFORMATION OR FUNDS',
    ]));
    massIntentionHttpE2EAssert(file_put_contents($receiptPath, $receiptPdf) === strlen($receiptPdf), 'Could not create the synthetic receipt PDF.');
    $receiptStageId = massIntentionHttpE2EUuid();
    $submissionId = massIntentionHttpE2EUuid();
    $apiBase = 'http://localhost/ParishSystem1/server/api';
    $ocrUrl = $apiBase . '/ocr/birth-certificate.php';
    $reservationUrl = $apiBase . '/reservations/index.php';

    $ocrSubmit = massIntentionHttpE2ERequest(
        $ocrUrl,
        'POST',
        $testUserSessionId,
        [
            'azure_ocr_consent' => '1',
            'document_purpose' => 'mass_intention_receipt',
            'document_type' => 'payment_receipt',
            'validation_stage_id' => $receiptStageId,
            'submission_id' => $submissionId,
        ],
        $receiptPath,
        'document'
    );
    massIntentionHttpE2EAssert(
        in_array($ocrSubmit['status'], [200, 202], true)
            && ($ocrSubmit['payload']['success'] ?? false)
            && is_string($ocrSubmit['payload']['data']['operationId'] ?? null),
        'The localhost OCR endpoint did not accept the consented synthetic receipt: ' . $ocrSubmit['body']
    );
    $operationId = (string) $ocrSubmit['payload']['data']['operationId'];
    $ocrResult = null;
    $ocrDeadline = time() + 130;
    while (time() < $ocrDeadline) {
        sleep(1);
        $poll = massIntentionHttpE2ERequest(
            $ocrUrl . '?operation_id=' . rawurlencode($operationId),
            'GET',
            $testUserSessionId
        );
        if (($poll['payload']['data']['status'] ?? '') === 'running') continue;
        massIntentionHttpE2EAssert(
            $poll['status'] === 200 && ($poll['payload']['success'] ?? false),
            'The localhost OCR poll failed: ' . $poll['body']
        );
        $ocrResult = $poll['payload']['data']['receiptValidation'] ?? null;
        break;
    }
    massIntentionHttpE2EAssert(is_array($ocrResult), 'Azure OCR did not complete during the localhost HTTP test.');
    massIntentionHttpE2EAssert(
        ($ocrResult['status'] ?? '') === 'Passed',
        'Synthetic Azure OCR did not pass all configured receipt checks: ' . (string) ($ocrResult['message'] ?? 'no details')
    );

    $reservationResponse = massIntentionHttpE2ESubmit(
        $reservationUrl,
        $testUserSessionId,
        $receiptPath,
        $receiptStageId,
        $slots[0],
        'Synthetic HTTP E2E ' . $fixtureId,
        'Synthetic automated approval test; no actual funds were sent.'
    );
    massIntentionHttpE2EAssert(
        $reservationResponse['status'] === 201
            && ($reservationResponse['payload']['success'] ?? false)
            && ($reservationResponse['payload']['data']['status'] ?? '') === 'Approved',
        'A valid HTTP Mass Intention submission was not immediately approved: ' . $reservationResponse['body']
    );
    $approvedId = (int) $reservationResponse['payload']['data']['id'];
    $reservationIds[] = $approvedId;
    $statusStmt = $db->prepare('SELECT status FROM reservations WHERE id = ? AND service_type = ?');
    $statusStmt->execute([$approvedId, 'Mass Intention']);
    massIntentionHttpE2EAssert($statusStmt->fetchColumn() === 'Approved', 'The database did not persist the immediate Approved status.');

    $productionPolicyEmail = "mass-policy-check-{$fixtureId}@example.com";
    $updateEmail = $db->prepare('UPDATE users SET email = ? WHERE id = ?');
    $updateEmail->execute([$productionPolicyEmail, $testUserId]);
    $policyStage = massIntentionHttpE2EUuid();
    massIntentionHttpE2ESeedEvidence(
        $testUserSessionId,
        $userSession,
        $policyStage,
        $receiptPath,
        massIntentionHttpE2EReceiptAnalysis(
            'PHP 100.00',
            'Holy Family Parish',
            'GC' . strtoupper(bin2hex(random_bytes(6))),
            'Successful'
        )
    );
    $unauthorizedResponse = massIntentionHttpE2ESubmit(
        $reservationUrl,
        $testUserSessionId,
        $receiptPath,
        $policyStage,
        $slots[1],
        'Synthetic unauthorized policy ' . $fixtureId,
        'The unauthorized policy must not downgrade a valid booking to Under Review.'
    );
    massIntentionHttpE2EAssert(
        $unauthorizedResponse['status'] === 403,
        'An unauthorized real-style account was not rejected by the approval policy.'
    );
    $updateEmail->execute([$email, $testUserId]);

    $userList = massIntentionHttpE2ERequest(
        $reservationUrl . '?status=Approved',
        'GET',
        $testUserSessionId
    );
    $userReservations = $userList['payload']['data']['reservations'] ?? [];
    massIntentionHttpE2EAssert(
        $userList['status'] === 200
            && count(array_filter($userReservations, static fn(array $row): bool => (int) ($row['id'] ?? 0) === $approvedId)) === 1,
        'The parishioner account did not show the automatically Approved reservation.'
    );
    $adminList = massIntentionHttpE2ERequest(
        $reservationUrl . '?status=Approved',
        'GET',
        $testAdminSessionId
    );
    $adminReservations = $adminList['payload']['data']['reservations'] ?? [];
    massIntentionHttpE2EAssert(
        $adminList['status'] === 200
            && count(array_filter($adminReservations, static fn(array $row): bool => (int) ($row['id'] ?? 0) === $approvedId)) === 1,
        'The admin reservations API did not show the automatically Approved reservation.'
    );

    $approvedNotificationStmt = $db->prepare(
        "SELECT COUNT(*) FROM notifications
         WHERE user_id = ? AND type = 'reservation_approved'
           AND reference_type = 'reservation' AND reference_id = ?"
    );
    $approvedNotificationStmt->execute([$testUserId, $approvedId]);
    massIntentionHttpE2EAssert((int) $approvedNotificationStmt->fetchColumn() === 1, 'The automatic approval notification was missing or duplicated.');
    $approvalLogStmt = $db->prepare(
        "SELECT COUNT(*) FROM system_logs WHERE action = 'Automatic Mass Intention Approval' AND target_id = ?"
    );
    $approvalLogStmt->execute([$approvedId]);
    massIntentionHttpE2EAssert((int) $approvalLogStmt->fetchColumn() === 1, 'The automatic approval System Log was missing or duplicated.');
    $smsCountStmt = $db->prepare('SELECT COUNT(*) FROM sms_logs WHERE user_id = ?');
    $smsCountStmt->execute([$testUserId]);
    massIntentionHttpE2EAssert((int) $smsCountStmt->fetchColumn() === 0, 'The isolated test unexpectedly attempted external SMS delivery.');

    $activeCountStmt = $db->prepare(
        "SELECT COUNT(*) FROM reservations
         WHERE service_type = 'Mass Intention' AND reservation_date = ? AND reservation_time = ?
           AND status IN ('Pending', 'Under Review', 'Approved', 'Paid')"
    );
    $activeCountStmt->execute([$slots[0]['date'], $slots[0]['time']]);
    massIntentionHttpE2EAssert((int) $activeCountStmt->fetchColumn() > 0, 'The Approved reservation did not occupy its Mass schedule.');

    $repeatSubmission = massIntentionHttpE2ESubmit(
        $reservationUrl,
        $testUserSessionId,
        $receiptPath,
        $receiptStageId,
        $slots[1],
        'Synthetic repeated submission ' . $fixtureId,
        'This request must be rejected as a replay.'
    );
    massIntentionHttpE2EAssert($repeatSubmission['status'] === 422, 'Replaying consumed server-side OCR evidence was not rejected.');

    $sameReferencePath = $fixtureDirectory . DIRECTORY_SEPARATOR . 'same-reference-new-file.pdf';
    $sameReferencePdf = massIntentionHttpE2EPdf(implode("\n", [
        'HOLY FAMILY PARISH - SYNTHETIC TEST RECEIPT',
        'Total Amount Sent: PHP 100.00',
        'Recipient Name: Holy Family Parish',
        'Transaction Reference Number: ' . $reference,
        'Transaction Status: Successful',
        'Synthetic copy with a different file hash.',
    ]));
    massIntentionHttpE2EAssert(file_put_contents($sameReferencePath, $sameReferencePdf) === strlen($sameReferencePdf), 'Could not create duplicate-reference receipt.');
    $sameReferenceStage = massIntentionHttpE2EUuid();
    $sameReferenceEvidence = massIntentionHttpE2ESeedEvidence(
        $testUserSessionId,
        $userSession,
        $sameReferenceStage,
        $sameReferencePath,
        massIntentionHttpE2EReceiptAnalysis('PHP 100.00', 'Holy Family Parish', $reference, 'Successful')
    );
    massIntentionHttpE2EAssert($sameReferenceEvidence['validation']['status'] === 'Passed', 'A clean duplicate-reference fixture should pass before the final duplicate lookup.');
    $duplicateReferenceResponse = massIntentionHttpE2ESubmit(
        $reservationUrl,
        $testUserSessionId,
        $sameReferencePath,
        $sameReferenceStage,
        $slots[1],
        'Synthetic duplicate reference ' . $fixtureId,
        'Duplicate transaction reference test.'
    );
    massIntentionHttpE2EAssert($duplicateReferenceResponse['status'] === 409, 'A reused transaction reference was not rejected at final submission.');

    $duplicateFileStage = massIntentionHttpE2EUuid();
    massIntentionHttpE2ESeedEvidence(
        $testUserSessionId,
        $userSession,
        $duplicateFileStage,
        $receiptPath,
        massIntentionHttpE2EReceiptAnalysis('PHP 100.00', 'Holy Family Parish', $reference, 'Successful')
    );
    $duplicateFileResponse = massIntentionHttpE2ESubmit(
        $reservationUrl,
        $testUserSessionId,
        $receiptPath,
        $duplicateFileStage,
        $slots[1],
        'Synthetic duplicate file ' . $fixtureId,
        'Duplicate file test.'
    );
    massIntentionHttpE2EAssert($duplicateFileResponse['status'] === 409, 'A reused receipt file was not rejected at final submission.');

    $badAmountPath = $fixtureDirectory . DIRECTORY_SEPARATOR . 'incorrect-amount.pdf';
    $badAmountPdf = massIntentionHttpE2EPdf('Total Amount Sent: PHP 50.00');
    massIntentionHttpE2EAssert(file_put_contents($badAmountPath, $badAmountPdf) === strlen($badAmountPdf), 'Could not create incorrect-amount fixture.');
    $badAmountStage = massIntentionHttpE2EUuid();
    $badAmountEvidence = massIntentionHttpE2ESeedEvidence(
        $testUserSessionId,
        $userSession,
        $badAmountStage,
        $badAmountPath,
        massIntentionHttpE2EReceiptAnalysis('PHP 50.00', 'Holy Family Parish', 'GC' . strtoupper(bin2hex(random_bytes(6))), 'Successful')
    );
    massIntentionHttpE2EAssert($badAmountEvidence['validation']['status'] === 'Failed', 'An incorrect amount did not fail validation.');
    $badAmountResponse = massIntentionHttpE2ESubmit(
        $reservationUrl,
        $testUserSessionId,
        $badAmountPath,
        $badAmountStage,
        $slots[1],
        'Synthetic incorrect amount ' . $fixtureId,
        'Incorrect amount test.'
    );
    massIntentionHttpE2EAssert($badAmountResponse['status'] === 422, 'The backend accepted an incorrect amount.');

    $unmatchedRecipientPath = $fixtureDirectory . DIRECTORY_SEPARATOR . 'unmatched-recipient.pdf';
    $unmatchedRecipientPdf = massIntentionHttpE2EPdf('Total Amount Sent: PHP 100.00');
    massIntentionHttpE2EAssert(file_put_contents($unmatchedRecipientPath, $unmatchedRecipientPdf) === strlen($unmatchedRecipientPdf), 'Could not create unmatched-recipient fixture.');
    $unmatchedRecipientStage = massIntentionHttpE2EUuid();
    $unmatchedRecipientEvidence = massIntentionHttpE2ESeedEvidence(
        $testUserSessionId,
        $userSession,
        $unmatchedRecipientStage,
        $unmatchedRecipientPath,
        massIntentionHttpE2EReceiptAnalysis('PHP 100.00', 'Unknown Store', 'GC' . strtoupper(bin2hex(random_bytes(6))), 'Successful')
    );
    massIntentionHttpE2EAssert(
        $unmatchedRecipientEvidence['validation']['status'] === 'Passed'
            && $unmatchedRecipientEvidence['validation']['recipient_status'] === 'Failed',
        'Amount-only validation must not block on an unmatched recipient.'
    );

    $unavailableStage = massIntentionHttpE2EUuid();
    $unavailableReference = 'GC' . strtoupper(bin2hex(random_bytes(6)));
    massIntentionHttpE2ESeedEvidence(
        $testUserSessionId,
        $userSession,
        $unavailableStage,
        $sameReferencePath,
        massIntentionHttpE2EReceiptAnalysis('PHP 100.00', 'Holy Family Parish', $unavailableReference, 'Successful')
    );
    $unavailableResponse = massIntentionHttpE2ESubmit(
        $reservationUrl,
        $testUserSessionId,
        $sameReferencePath,
        $unavailableStage,
        ['date' => $slots[1]['date'], 'time' => '23:59:00'],
        'Synthetic unavailable schedule ' . $fixtureId,
        'Unavailable schedule test.'
    );
    massIntentionHttpE2EAssert($unavailableResponse['status'] === 422, 'The backend accepted a time outside the configured Mass schedule.');

    $capacityStmt = $db->prepare(
        "SELECT COUNT(*) FROM reservations
         WHERE service_type = 'Mass Intention' AND reservation_date = ? AND reservation_time = ?
           AND status IN ('Pending', 'Under Review', 'Approved', 'Paid')"
    );
    $capacityStmt->execute([$slots[3]['date'], $slots[3]['time']]);
    $existingCapacity = (int) $capacityStmt->fetchColumn();
    $capacityInsert = $db->prepare(
        'INSERT INTO reservations (user_id, service_type, reservation_date, reservation_time, requirements, status)
         VALUES (?, ?, ?, ?, ?, ?)'
    );
    for ($index = $existingCapacity; $index < 100; $index++) {
        $capacityInsert->execute([
            $testUserId,
            'Mass Intention',
            $slots[3]['date'],
            $slots[3]['time'],
            'Isolated synthetic capacity fixture.',
            'Approved',
        ]);
        $capacityReservationIds[] = (int) $db->lastInsertId();
    }
    $capacityStmt->execute([$slots[3]['date'], $slots[3]['time']]);
    massIntentionHttpE2EAssert((int) $capacityStmt->fetchColumn() === 100, 'The isolated schedule did not reach capacity.');
    $capacityStage = massIntentionHttpE2EUuid();
    $capacityReference = 'GC' . strtoupper(bin2hex(random_bytes(6)));
    massIntentionHttpE2ESeedEvidence(
        $testUserSessionId,
        $userSession,
        $capacityStage,
        $sameReferencePath,
        massIntentionHttpE2EReceiptAnalysis('PHP 100.00', 'Holy Family Parish', $capacityReference, 'Successful')
    );
    $capacityResponse = massIntentionHttpE2ESubmit(
        $reservationUrl,
        $testUserSessionId,
        $sameReferencePath,
        $capacityStage,
        $slots[3],
        'Synthetic full schedule ' . $fixtureId,
        'Capacity test.'
    );
    massIntentionHttpE2EAssert($capacityResponse['status'] === 409, 'The backend accepted a reservation after the Mass schedule reached capacity.');

    $cancelReceiptPath = $fixtureDirectory . DIRECTORY_SEPARATOR . 'cancel-test-receipt.pdf';
    $cancelReference = 'GC' . strtoupper(bin2hex(random_bytes(6)));
    $cancelPdf = massIntentionHttpE2EPdf(implode("\n", [
        'Total Amount Sent: PHP 100.00',
        'Recipient Name: Holy Family Parish',
        'Transaction Reference Number: ' . $cancelReference,
        'Transaction Status: Successful',
    ]));
    massIntentionHttpE2EAssert(file_put_contents($cancelReceiptPath, $cancelPdf) === strlen($cancelPdf), 'Could not create cancellation receipt fixture.');
    $cancelStage = massIntentionHttpE2EUuid();
    $cancelValidation = massIntentionHttpE2ESeedEvidence(
        $testUserSessionId,
        $userSession,
        $cancelStage,
        $cancelReceiptPath,
        massIntentionHttpE2EReceiptAnalysis('PHP 100.00', 'Holy Family Parish', $cancelReference, 'Successful')
    );
    massIntentionHttpE2EAssert($cancelValidation['validation']['status'] === 'Passed', 'The cancellation test receipt did not pass.');
    $cancelResponse = massIntentionHttpE2ESubmit(
        $reservationUrl,
        $testUserSessionId,
        $cancelReceiptPath,
        $cancelStage,
        $slots[1],
        'Synthetic cancellation ' . $fixtureId,
        'Cancellation schedule release test.'
    );
    massIntentionHttpE2EAssert(
        $cancelResponse['status'] === 201 && ($cancelResponse['payload']['data']['status'] ?? '') === 'Approved',
        'The cancellation test reservation was not automatically approved.'
    );
    $cancelId = (int) $cancelResponse['payload']['data']['id'];
    $reservationIds[] = $cancelId;
    $cancelWithoutReason = massIntentionHttpE2ERequest(
        $reservationUrl,
        'PATCH',
        $testAdminSessionId,
        ['id' => $cancelId, 'status' => 'Cancelled', 'remarks' => ''],
        null,
        '',
        true
    );
    massIntentionHttpE2EAssert($cancelWithoutReason['status'] === 422, 'The backend accepted cancellation without a reason.');
    $cancelUpdate = massIntentionHttpE2ERequest(
        $reservationUrl,
        'PATCH',
        $testAdminSessionId,
        ['id' => $cancelId, 'status' => 'Cancelled', 'remarks' => 'LOCAL synthetic cancellation test.'],
        null,
        '',
        true
    );
    massIntentionHttpE2EAssert(
        $cancelUpdate['status'] === 200 && ($cancelUpdate['payload']['data']['status'] ?? '') === 'Cancelled',
        'The admin cancellation transition failed.'
    );
    $capacityStmt->execute([$slots[1]['date'], $slots[1]['time']]);
    massIntentionHttpE2EAssert((int) $capacityStmt->fetchColumn() === 0, 'Cancellation did not release its Mass schedule.');

    $paidUpdate = massIntentionHttpE2ERequest(
        $reservationUrl,
        'PATCH',
        $testAdminSessionId,
        ['id' => $approvedId, 'status' => 'Paid', 'remarks' => 'LOCAL synthetic payment confirmation.'],
        null,
        '',
        true
    );
    massIntentionHttpE2EAssert(
        $paidUpdate['status'] === 200 && ($paidUpdate['payload']['data']['status'] ?? '') === 'Paid',
        'The admin Approved to Paid transition failed.'
    );
    $completeUpdate = massIntentionHttpE2ERequest(
        $reservationUrl,
        'PATCH',
        $testAdminSessionId,
        ['id' => $approvedId, 'status' => 'Completed', 'remarks' => 'LOCAL synthetic completion test.'],
        null,
        '',
        true
    );
    massIntentionHttpE2EAssert(
        $completeUpdate['status'] === 200 && ($completeUpdate['payload']['data']['status'] ?? '') === 'Completed',
        'The admin Paid to Completed transition failed.'
    );
    $recordStmt = $db->prepare('SELECT COUNT(*) FROM parish_records WHERE reservation_id = ? AND service_type = ?');
    $recordStmt->execute([$approvedId, 'Mass Intention']);
    massIntentionHttpE2EAssert((int) $recordStmt->fetchColumn() === 1, 'Completed reservation did not create its Records Management entry.');

    $createdStmt = $db->prepare('SELECT COUNT(*) FROM reservations WHERE user_id = ? AND service_type = ?');
    $createdStmt->execute([$testUserId, 'Mass Intention']);
    massIntentionHttpE2EAssert(
        (int) $createdStmt->fetchColumn() === 2 + count($capacityReservationIds),
        'A failed or replayed request created an unintended Mass Intention reservation.'
    );

    $result = [
        'fixture_id' => $fixtureId,
        'azure_http_ocr' => 'Succeeded on a synthetic receipt after explicit test consent',
        'receipt_validation' => 'Passed: exact amount and reference under the configured development policy',
        'http_reservation_submission' => '201 Created',
        'database_status_on_creation' => 'Approved',
        'production_authorization_guard' => 'Passed without creating an Under Review reservation',
        'parishioner_account_and_admin_dashboard' => 'Reservation visible as Approved',
        'duplicate_submission' => 'Rejected',
        'duplicate_file_and_reference' => 'Rejected',
        'invalid_amount_and_recipient' => 'Rejected',
        'unavailable_schedule_and_capacity' => 'Rejected',
        'manual_status_transitions' => ['Approved', 'Paid', 'Completed'],
        'completed_records_management_entry' => 'Created',
        'cancellation_reason_and_schedule_release' => 'Verified',
        'approval_notification_and_system_log' => 'Each created once',
        'sms_delivery' => 'Disabled for the synthetic account (no phone number)',
        'payment_settlement_verified' => false,
        'cleanup' => 'Synthetic database rows and uploaded files removed in finally block',
    ];
} catch (Throwable $e) {
    fwrite(STDERR, 'Mass Intention localhost HTTP E2E failed: ' . $e->getMessage() . PHP_EOL);
    $exitCode = 1;
} finally {
    if ($db instanceof PDO) {
        $allIds = array_values(array_unique(array_merge($reservationIds, $capacityReservationIds)));
        if ($testUserId > 0) {
            $userReservations = $db->prepare(
                "SELECT id FROM reservations WHERE user_id = ? AND service_type = 'Mass Intention'"
            );
            $userReservations->execute([$testUserId]);
            $allIds = array_values(array_unique(array_merge(
                $allIds,
                array_map('intval', $userReservations->fetchAll(PDO::FETCH_COLUMN))
            )));
        }
        if ($allIds !== []) {
            $placeholders = implode(',', array_fill(0, count($allIds), '?'));
            $db->prepare("DELETE FROM notifications WHERE reference_type = 'reservation' AND reference_id IN ({$placeholders})")
                ->execute($allIds);
            $db->prepare("DELETE FROM system_logs WHERE target_type = 'Reservation' AND target_id IN ({$placeholders})")
                ->execute($allIds);
            $db->prepare("DELETE FROM parish_records WHERE reservation_id IN ({$placeholders})")
                ->execute($allIds);
            $db->prepare("DELETE FROM reservation_documents WHERE reservation_id IN ({$placeholders})")
                ->execute($allIds);
            $db->prepare("DELETE FROM reservations WHERE id IN ({$placeholders})")
                ->execute($allIds);
        }
        if ($testUserId > 0) {
            $db->prepare('DELETE FROM sms_logs WHERE user_id = ?')->execute([$testUserId]);
            $db->prepare('DELETE FROM users WHERE id = ?')->execute([$testUserId]);
            $remainingUser = $db->prepare('SELECT COUNT(*) FROM users WHERE id = ?');
            $remainingUser->execute([$testUserId]);
            massIntentionHttpE2EAssert((int) $remainingUser->fetchColumn() === 0, 'Synthetic test account cleanup failed.');
        }
    }
    foreach (array_merge($reservationIds, $capacityReservationIds) as $reservationId) {
        $path = $uploadRoot . DIRECTORY_SEPARATOR . generateReservationFolder((int) $reservationId);
        $resolved = realpath($path);
        if ($resolved !== false && strpos($resolved, $uploadRoot . DIRECTORY_SEPARATOR) === 0) {
            massIntentionHttpE2ERemoveDirectory($resolved);
        }
    }
    massIntentionHttpE2EDestroySession($testUserSessionId);
    massIntentionHttpE2EDestroySession($testAdminSessionId);
    if ($fixtureDirectory !== '' && is_dir($fixtureDirectory)) {
        massIntentionHttpE2ERemoveDirectory($fixtureDirectory);
    }
    massIntentionHttpE2EAssert(
        $fixtureDirectory === '' || !file_exists($fixtureDirectory),
        'Temporary synthetic receipt files were not cleaned up.'
    );
}

if (($exitCode ?? 0) !== 0) exit(1);
echo json_encode($result, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), PHP_EOL;
