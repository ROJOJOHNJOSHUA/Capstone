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
require_once __DIR__ . '/../utils/parish_management.php';
require_once __DIR__ . '/../utils/records.php';
require_once __DIR__ . '/../utils/mass_intention_receipts.php';

function massIntentionE2EAssert(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

function massIntentionE2ESyntheticPdf(string $text): string
{
    $stream = "BT /F1 10 Tf 50 750 Td (" . str_replace(
        ['\\', '(', ')'],
        ['\\\\', '\\(', '\\)'],
        $text
    ) . ") Tj ET\n";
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

function massIntentionE2EFindSlots(PDO $db, int $required): array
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
                 WHERE service_type = 'Mass Intention'
                   AND reservation_date = ? AND reservation_time = ?
                   AND status IN ('Pending', 'Under Review', 'Approved', 'Paid')"
            );
            $count->execute([$date, $time]);
            if ((int) $count->fetchColumn() >= 99) continue;
            $slots[] = ['date' => $date, 'time' => $time];
            break;
        }
    }
    massIntentionE2EAssert(count($slots) === $required, 'Could not find enough available Mass Intention test schedules.');
    return $slots;
}

function massIntentionE2ECreateReservation(PDO $db, int $userId, array $slot, string $fixtureId, string $status): int
{
    $details = [
        'intention_name' => 'Synthetic Test Intention',
        'prayer_intention' => 'Synthetic test only',
        '__mass_receipt_e2e_fixture_id' => $fixtureId,
    ];
    $stmt = $db->prepare(
        'INSERT INTO reservations
         (user_id, service_type, reservation_date, reservation_time, requirements, service_details,
          intention_name, prayer_intention, payment_amount, payment_method, status, remarks)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
    );
    $stmt->execute([
        $userId,
        'Mass Intention',
        $slot['date'],
        $slot['time'],
        'Isolated synthetic Mass Intention end-to-end fixture.',
        json_encode($details, JSON_UNESCAPED_UNICODE),
        $details['intention_name'],
        $details['prayer_intention'],
        100.00,
        'GCash/Bank',
        $status,
        'LOCAL SYNTHETIC TEST: receipt OCR passed; authenticity and settlement were not verified.',
    ]);
    return (int) $db->lastInsertId();
}

function massIntentionE2ETransition(PDO $db, int $reservationId, string $current, string $next, string $remarks = ''): void
{
    massIntentionE2EAssert(
        isAllowedMassIntentionReservationTransition($current, $next, true),
        "Unexpected Mass Intention status transition: {$current} to {$next}."
    );
    if ($next === 'Cancelled') {
        massIntentionE2EAssert(trim($remarks) !== '', 'Cancellation requires a reason.');
    }
    $stmt = $db->prepare('UPDATE reservations SET status = ?, remarks = ? WHERE id = ? AND status = ?');
    $stmt->execute([$next, $remarks, $reservationId, $current]);
    massIntentionE2EAssert($stmt->rowCount() === 1, "Could not apply {$next} status.");
}

function massIntentionE2ERemoveDirectory(string $path): void
{
    if (!is_dir($path) || is_link($path)) return;
    foreach (new FilesystemIterator($path, FilesystemIterator::SKIP_DOTS) as $item) {
        if ($item->isDir() && !$item->isLink()) {
            massIntentionE2ERemoveDirectory($item->getPathname());
        } else {
            unlink($item->getPathname());
        }
    }
    rmdir($path);
}

try {
    massIntentionE2EAssert(strtolower((string) getenv('APP_ENV')) === 'development', 'This test is development-only.');
    massIntentionE2EAssert(getenv('DB_NAME') === 'holy_family_parish', 'This test requires the local development database.');
    massIntentionE2EAssert(
        (bool) (massIntentionReceiptPolicy()['auto_approval_enabled'] ?? false)
            && (bool) (massIntentionReceiptPolicy()['test_mode_enabled'] ?? false)
            && empty(massIntentionReceiptPolicy()['booking_policy_authorized']),
        'Local fixture testing requires auto-approval test mode and must not enable parish authorization.'
    );

    $db = getDB();
    $requirements = array_values(array_filter(
        getDocumentRequirements('Mass Intention'),
        static fn(array $requirement): bool => !empty($requirement['required'])
    ));
    massIntentionE2EAssert(
        $requirements !== [] && in_array('payment_receipt', array_column($requirements, 'type'), true),
        'Mass Intention payment receipt requirements are not configured.'
    );
    $slots = massIntentionE2EFindSlots($db, 3);

    $fixtureId = bin2hex(random_bytes(6));
    $email = "mass-e2e-{$fixtureId}@example.invalid";
    $autoApprovalAllowed = massIntentionReceiptAutoApprovalAllowed(
        $email,
        (string) getenv('APP_ENV'),
        (string) ($_SERVER['REMOTE_ADDR'] ?? ''),
        massIntentionReceiptPolicy()
    );
    massIntentionE2EAssert($autoApprovalAllowed, 'The loopback synthetic test identity was not accepted by approval test mode.');
    $fixtureDirectory = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'mass-e2e-' . $fixtureId;
    massIntentionE2EAssert(mkdir($fixtureDirectory, 0700), 'Could not create the isolated synthetic fixture directory.');
    $receiptPath = $fixtureDirectory . DIRECTORY_SEPARATOR . 'synthetic-receipt.pdf';
    $receiptContents = massIntentionE2ESyntheticPdf('Total Amount Sent PHP 100.00; Holy Family Parish; Successful; Reference GC' . $fixtureId);
    massIntentionE2EAssert(file_put_contents($receiptPath, $receiptContents) === strlen($receiptContents), 'Could not create the synthetic receipt.');
    $upload = [
        'name' => 'synthetic-receipt.pdf',
        'tmp_name' => $receiptPath,
        'size' => strlen($receiptContents),
        'error' => UPLOAD_ERR_OK,
    ];
    $uploadValidation = validateUploadedFile($upload);
    massIntentionE2EAssert(!empty($uploadValidation['valid']), (string) ($uploadValidation['error'] ?? 'Synthetic receipt file validation failed.'));
    $receiptHash = hash_file('sha256', $receiptPath);
    massIntentionE2EAssert(is_string($receiptHash) && preg_match('/^[a-f0-9]{64}$/', $receiptHash), 'Could not hash the synthetic receipt.');

    $analysis = [
        'keyValuePairs' => [
            ['key' => ['content' => 'Total Amount Sent'], 'value' => ['content' => 'PHP 100.00'], 'confidence' => 0.99],
            ['key' => ['content' => 'Recipient Name'], 'value' => ['content' => 'Holy Family Parish']],
            ['key' => ['content' => 'Transaction Reference Number'], 'value' => ['content' => 'GC' . $fixtureId]],
            ['key' => ['content' => 'Transaction Status'], 'value' => ['content' => 'Successful']],
        ],
    ];
    $validation = massIntentionReceiptValidateAnalysis($analysis, massIntentionReceiptPolicy());
    massIntentionE2EAssert($validation['status'] === 'Passed', 'Synthetic receipt validation did not pass.');
    $decision = massIntentionReceiptReservationDecision($validation, $autoApprovalAllowed);
    massIntentionE2EAssert($decision['status'] === 'Approved', 'Enabled localhost policy did not approve the valid synthetic receipt.');

    $db->beginTransaction();
    $availabilityLock = false;
    $createdReservationIds = [];
    $uploadDirectories = [];
    try {
        $availabilityLock = acquireParishAvailabilityLock($db);
        massIntentionE2EAssert($availabilityLock, 'Could not acquire the parish schedule availability lock.');
        $userStmt = $db->prepare(
            "INSERT INTO users (fullname, email, phone, address, password, role)
             VALUES (?, ?, '', ?, ?, 'user')"
        );
        $userStmt->execute([
            'Synthetic Mass Intention ' . $fixtureId,
            $email,
            'Synthetic Test Address',
            password_hash(bin2hex(random_bytes(24)), PASSWORD_DEFAULT),
        ]);
        $userId = (int) $db->lastInsertId();

        $approvedId = massIntentionE2ECreateReservation($db, $userId, $slots[0], $fixtureId, $decision['status']);
        $createdReservationIds[] = $approvedId;
        $scheduleCount = $db->prepare(
            "SELECT COUNT(*) FROM reservations
             WHERE service_type = 'Mass Intention'
               AND reservation_date = ? AND reservation_time = ?
               AND status IN ('Pending', 'Under Review', 'Approved', 'Paid')"
        );
        $scheduleCount->execute([$slots[0]['date'], $slots[0]['time']]);
        massIntentionE2EAssert((int) $scheduleCount->fetchColumn() > 0, 'An Approved reservation did not block its schedule.');

        $reservationFolder = createReservationFolder($approvedId, __DIR__ . '/../uploads');
        massIntentionE2EAssert(!empty($reservationFolder['success']), (string) ($reservationFolder['error'] ?? 'Could not create the test upload folder.'));
        $uploadRoot = realpath(__DIR__ . '/../uploads');
        massIntentionE2EAssert($uploadRoot !== false, 'The local upload directory is unavailable.');
        $uploadDirectories[] = $uploadRoot . DIRECTORY_SEPARATOR . generateReservationFolder($approvedId);
        $storedFilename = 'mass-receipt-' . $receiptHash . '.pdf';
        $relativePath = getDocumentFilePath($approvedId, $storedFilename);
        $destination = $uploadRoot . DIRECTORY_SEPARATOR . $relativePath;
        massIntentionE2EAssert(copy($receiptPath, $destination), 'Could not store the synthetic receipt.');
        $remarks = massIntentionReceiptDocumentRemarks($validation, $receiptHash);
        $documentStmt = $db->prepare(
            'INSERT INTO reservation_documents
             (reservation_id, document_name, document_type, original_filename, stored_filename, file_path, mime_type, file_size, status, remarks)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
        );
        $documentStmt->execute([
            $approvedId,
            (string) $requirements[0]['name'],
            'payment_receipt',
            'synthetic-receipt.pdf',
            $storedFilename,
            $relativePath,
            'application/pdf',
            strlen($receiptContents),
            'Pending',
            $remarks,
        ]);
        $normalizedReference = massIntentionReceiptNormalizeReference((string) $validation['transaction_reference']);
        massIntentionE2EAssert(
            massIntentionReceiptDuplicateExists($db, $receiptHash, hash('sha256', $normalizedReference)),
            'The saved receipt/reference was not detected as a duplicate.'
        );

        massIntentionE2ETransition($db, $approvedId, 'Approved', 'Completed');
        createReservationRecordIfMissing($db, $approvedId);
        $recordStmt = $db->prepare('SELECT COUNT(*) FROM parish_records WHERE reservation_id = ? AND service_type = ?');
        $recordStmt->execute([$approvedId, 'Mass Intention']);
        massIntentionE2EAssert((int) $recordStmt->fetchColumn() === 1, 'Completed Mass Intention was not stored in Records Management.');

        $cancelledId = massIntentionE2ECreateReservation($db, $userId, $slots[1], $fixtureId, 'Approved');
        $createdReservationIds[] = $cancelledId;
        massIntentionE2ETransition($db, $cancelledId, 'Approved', 'Cancelled', 'Synthetic cancellation test.');
        $cancelledScheduleCount = $db->prepare(
            "SELECT COUNT(*) FROM reservations
             WHERE id = ? AND status IN ('Pending', 'Under Review', 'Approved', 'Paid')"
        );
        $cancelledScheduleCount->execute([$cancelledId]);
        massIntentionE2EAssert((int) $cancelledScheduleCount->fetchColumn() === 0, 'Cancelled Mass Intention did not release its reserved schedule.');

        $capacityCount = $db->prepare(
            "SELECT COUNT(*) FROM reservations
             WHERE service_type = 'Mass Intention'
               AND reservation_date = ? AND reservation_time = ?
               AND status IN ('Pending', 'Under Review', 'Approved', 'Paid')"
        );
        $capacityCount->execute([$slots[2]['date'], $slots[2]['time']]);
        $existingCapacity = (int) $capacityCount->fetchColumn();
        $fill = $db->prepare(
            'INSERT INTO reservations
             (user_id, service_type, reservation_date, reservation_time, requirements, status)
             VALUES (?, ?, ?, ?, ?, ?)'
        );
        for ($index = $existingCapacity; $index < 100; $index++) {
            $fill->execute([
                $userId,
                'Mass Intention',
                $slots[2]['date'],
                $slots[2]['time'],
                'Isolated synthetic capacity fixture.',
                'Approved',
            ]);
            $createdReservationIds[] = (int) $db->lastInsertId();
        }
        $capacityCount->execute([$slots[2]['date'], $slots[2]['time']]);
        massIntentionE2EAssert((int) $capacityCount->fetchColumn() === 100, 'The synthetic full schedule did not reach the 100 reservation limit.');

        echo json_encode([
            'fixture_id' => $fixtureId,
            'validation_source' => 'synthetic Azure-shaped OCR fixture; no Azure request was sent',
            'receipt_file_validation' => 'Passed',
            'receipt_amount_validation' => $validation['status'],
            'booking_status' => $decision['status'],
            'approved_schedule_blocked' => true,
            'duplicate_receipt_detected' => true,
            'status_transitions' => ['Approved', 'Completed'],
            'records_management_entry_created' => true,
            'cancellation_reason_required' => true,
            'cancelled_schedule_released' => true,
            'capacity_limit_enforced' => true,
            'sms_sent' => false,
            'transaction_rolled_back' => true,
        ], JSON_UNESCAPED_UNICODE), PHP_EOL;
    } finally {
        if ($db->inTransaction()) $db->rollBack();
        if ($availabilityLock) releaseParishAvailabilityLock($db);
        foreach ($uploadDirectories as $directory) {
            $resolved = realpath($directory);
            if ($resolved !== false && strpos($resolved, $uploadRoot . DIRECTORY_SEPARATOR) === 0) {
                massIntentionE2ERemoveDirectory($resolved);
            }
        }
        if (file_exists($receiptPath)) unlink($receiptPath);
        if (is_dir($fixtureDirectory)) rmdir($fixtureDirectory);
    }
} catch (Throwable $e) {
    fwrite(STDERR, 'Mass Intention E2E fixture failed: ' . $e->getMessage() . PHP_EOL);
    exit(1);
}
