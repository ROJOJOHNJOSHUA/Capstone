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
require_once __DIR__ . '/../utils/marriage_reservation_validation.php';
require_once __DIR__ . '/../utils/records.php';

function marriageE2EAssert(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

function marriageE2EFixtureText(string $documentType, array $bride, array $groom): string
{
    $brideFullName = trim(implode(' ', array_filter([
        $bride['firstName'],
        $bride['middleName'],
        $bride['lastName'],
    ])));
    $groomFullName = trim(implode(' ', array_filter([
        $groom['firstName'],
        $groom['middleName'],
        $groom['lastName'],
    ])));

    switch ($documentType) {
        case 'bride_birth_certificate':
            return "Certificate of Live Birth. Name: {$brideFullName}. Date of Birth: "
                . DateTimeImmutable::createFromFormat('!Y-m-d', $bride['dateOfBirth'], parishTimezone())->format('F j, Y') . '.';
        case 'groom_birth_certificate':
            return "Certificate of Live Birth. Name: {$groomFullName}. Date of Birth: "
                . DateTimeImmutable::createFromFormat('!Y-m-d', $groom['dateOfBirth'], parishTimezone())->format('F j, Y') . '.';
        case 'bride_cenomar':
            return "CENOMAR. We certify that {$brideFullName} does not appear in our National Indicis of Marriage.";
        case 'groom_cenomar':
            return "CENOMAR. We certify that {$groomFullName} does not appear in our National Indicis of Marriage.";
        case 'bride_baptismal_certificate':
        case 'groom_baptismal_certificate':
            return "Baptismal Certificate. Name: "
                . (str_starts_with($documentType, 'bride_') ? $brideFullName : $groomFullName) . '.';
        case 'bride_confirmation_certificate':
        case 'groom_confirmation_certificate':
            return "Confirmation Certificate. Name: "
                . (str_starts_with($documentType, 'bride_') ? $brideFullName : $groomFullName) . '.';
        case 'marriage_certificate_of_sponsor':
            return 'Marriage Certificate of Sponsor. Sponsor: Synthetic Test Sponsor.';
        case 'pre_cana_certificate':
            return "Pre-Cana Seminar Certificate. Bride: {$brideFullName}. Groom: {$groomFullName}.";
        default:
            throw new RuntimeException("No synthetic OCR fixture is defined for {$documentType}.");
    }
}

function marriageE2ESyntheticPdf(string $text): string
{
    $lines = explode("\n", wordwrap($text, 78, "\n", true));
    $stream = "BT /F1 10 Tf 50 750 Td\n";
    foreach ($lines as $line) {
        $escaped = str_replace(['\\', '(', ')'], ['\\\\', '\\(', '\\)'], $line);
        $stream .= '(' . $escaped . ") Tj 0 -16 Td\n";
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
    $pdf .= 'trailer << /Size ' . (count($objects) + 1) . " /Root 1 0 R >>\n";
    $pdf .= "startxref\n{$xrefOffset}\n%%EOF\n";
    return $pdf;
}

function marriageE2ESlotIsAvailable(PDO $db, string $date, string $time, int $excludeReservationId = 0): bool
{
    $schedule = parishSlotSchedule($db, 'Marriage', $date, $time);
    if (
        !$schedule
        || !appointmentSlotIsInFuture($date, $time)
        || findParishSlotClosure($db, 'Marriage', $date, $time, (int) $schedule['duration_minutes'])
    ) {
        return false;
    }

    $sharedStmt = $db->prepare(
        "SELECT reservation_time FROM reservations
         WHERE reservation_date = ?
           AND id <> ?
           AND service_type IN ('Marriage', 'Funeral', 'Baptism', 'Private Mass')
           AND status IN ('Pending', 'Under Review', 'Approved')"
    );
    $sharedStmt->execute([$date, $excludeReservationId]);
    $period = reservationTimePriestPeriod($time);
    while ($row = $sharedStmt->fetch(PDO::FETCH_ASSOC)) {
        if (reservationTimePriestPeriod((string) $row['reservation_time']) === $period) {
            return false;
        }
    }

    $slotStmt = $db->prepare(
        "SELECT id FROM reservations
         WHERE reservation_date = ? AND reservation_time = ? AND id <> ?
           AND status NOT IN ('Rejected', 'Cancelled')
         LIMIT 1"
    );
    $slotStmt->execute([$date, $time, $excludeReservationId]);
    return !$slotStmt->fetchColumn();
}

function marriageE2EFindSlots(PDO $db, int $count): array
{
    $slots = [];
    $claimedDays = [];
    $today = parishToday();
    for ($offset = 7; $offset <= 180 && count($slots) < $count; $offset++) {
        $date = $today->modify("+{$offset} days")->format('Y-m-d');
        foreach (parishScheduleSlots($db, 'Marriage', $date) as $scheduleSlot) {
            $time = (string) $scheduleSlot['time'];
            $period = reservationTimePriestPeriod($time);
            if (isset($claimedDays[$date][$period]) || !marriageE2ESlotIsAvailable($db, $date, $time)) {
                continue;
            }
            $slots[] = ['date' => $date, 'time' => $time];
            $claimedDays[$date][$period] = true;
            break;
        }
    }
    marriageE2EAssert(count($slots) === $count, 'Could not find enough unreserved Marriage test slots.');
    return $slots;
}

function marriageE2ECreateFixture(PDO $db, string $fixtureId, int $userId, array $details, array $requirements, array $slot, array $files): int
{
    marriageE2EAssert(
        marriageE2ESlotIsAvailable($db, $slot['date'], $slot['time']),
        'A selected Marriage test slot became unavailable.'
    );
    $stmt = $db->prepare(
        'INSERT INTO reservations
         (user_id, service_type, reservation_date, reservation_time, requirements, service_details, status, remarks)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?)'
    );
    $stmt->execute([
        $userId,
        'Marriage',
        $slot['date'],
        $slot['time'],
        'Isolated synthetic Marriage end-to-end fixture.',
        json_encode($details, JSON_UNESCAPED_UNICODE),
        'Approved',
        'LOCAL SYNTHETIC TEST: ' . $fixtureId . '. OCR checks passed; official authenticity was not verified.',
    ]);
    $reservationId = (int) $db->lastInsertId();

    try {
        $folder = createReservationFolder($reservationId, __DIR__ . '/../uploads');
        marriageE2EAssert(!empty($folder['success']), (string) ($folder['error'] ?? 'Could not create fixture upload folder.'));
        foreach ($requirements as $requirement) {
            $type = (string) $requirement['type'];
            $source = (string) $files[$type]['tmp_name'];
            $storedFilename = $type . '_e2e_' . $fixtureId . '.pdf';
            $relativePath = getDocumentFilePath($reservationId, $storedFilename);
            $destination = __DIR__ . '/../uploads/' . $relativePath;
            marriageE2EAssert(copy($source, $destination), "Could not store the {$type} synthetic upload.");
            $size = filesize($destination);
            $documentStmt = $db->prepare(
                'INSERT INTO reservation_documents
                 (reservation_id, document_name, document_type, original_filename, stored_filename, file_path, mime_type, file_size, status, remarks)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
            );
            $documentStmt->execute([
                $reservationId,
                (string) $requirement['name'],
                $type,
                $storedFilename,
                $storedFilename,
                $relativePath,
                'application/pdf',
                (int) $size,
                'Verified',
                'LOCAL SYNTHETIC TEST: OCR Validation Passed. Official Authenticity Not Verified.',
            ]);
        }
    } catch (Throwable $e) {
        $uploadRoot = realpath(__DIR__ . '/../uploads');
        $folderPath = $uploadRoot === false
            ? false
            : realpath($uploadRoot . DIRECTORY_SEPARATOR . generateReservationFolder($reservationId));
        if ($folderPath !== false && strpos($folderPath, $uploadRoot . DIRECTORY_SEPARATOR) === 0) {
            marriageE2ERemoveDirectory($folderPath);
        }
        throw $e;
    }

    return $reservationId;
}

function marriageE2ERemoveDirectory(string $path): void
{
    if (!is_dir($path) || is_link($path)) {
        return;
    }
    foreach (new FilesystemIterator($path, FilesystemIterator::SKIP_DOTS) as $item) {
        if ($item->isDir() && !$item->isLink()) {
            marriageE2ERemoveDirectory($item->getPathname());
        } else {
            unlink($item->getPathname());
        }
    }
    rmdir($path);
}

function marriageE2ECleanup(PDO $db, string $fixtureId): void
{
    marriageE2EAssert((bool) preg_match('/^[a-f0-9]{12}$/', $fixtureId), 'Fixture ID format is invalid.');
    $email = "marriage-e2e-{$fixtureId}@example.invalid";
    $userId = 0;
    $reservationIds = [];
    $userStmt = $db->prepare('SELECT id FROM users WHERE email = ? LIMIT 1');
    $userStmt->execute([$email]);
    $userId = (int) $userStmt->fetchColumn();
    if ($userId === 0) {
        echo json_encode(['fixture_id' => $fixtureId, 'cleaned' => true, 'already_absent' => true]), PHP_EOL;
        return;
    }

    $reservationStmt = $db->prepare(
        "SELECT id FROM reservations
         WHERE user_id = ? AND service_type = 'Marriage'
           AND JSON_UNQUOTE(JSON_EXTRACT(service_details, '$.__marriage_e2e_fixture_id')) = ?"
    );
    $reservationStmt->execute([$userId, $fixtureId]);
    $reservationIds = array_map('intval', $reservationStmt->fetchAll(PDO::FETCH_COLUMN));
    $db->beginTransaction();
    if ($reservationIds !== []) {
        $placeholders = implode(',', array_fill(0, count($reservationIds), '?'));
        $db->prepare("DELETE FROM parish_records WHERE reservation_id IN ({$placeholders})")->execute($reservationIds);
        $db->prepare(
            "DELETE FROM system_logs WHERE target_type = 'Reservation' AND target_id IN ({$placeholders})"
        )->execute($reservationIds);
        $db->prepare("DELETE FROM reservations WHERE id IN ({$placeholders})")->execute($reservationIds);
    }
    $db->prepare('DELETE FROM users WHERE id = ? AND email = ?')->execute([$userId, $email]);
    $db->commit();

    $uploadRoot = realpath(__DIR__ . '/../uploads');
    if ($uploadRoot !== false) {
        foreach ($reservationIds as $reservationId) {
            $folder = realpath($uploadRoot . DIRECTORY_SEPARATOR . generateReservationFolder($reservationId));
            if ($folder !== false && strpos($folder, $uploadRoot . DIRECTORY_SEPARATOR) === 0) {
                marriageE2ERemoveDirectory($folder);
            }
        }
    }
    echo json_encode(['fixture_id' => $fixtureId, 'cleaned' => true, 'reservation_ids' => $reservationIds]), PHP_EOL;
}

try {
    marriageE2EAssert(strtolower((string) getenv('APP_ENV')) === 'development', 'E2E fixtures are development-only.');
    marriageE2EAssert(getenv('DB_NAME') === 'holy_family_parish', 'E2E fixtures require the local development database.');
    marriageE2EAssert(marriageAutoApprovalEnabled(), 'MARRIAGE_AUTO_APPROVAL_ENABLED must be true.');
    marriageE2EAssert(marriageAutoApprovalTestModeEnabled(), 'The localhost synthetic fixture gate is not active.');
    $db = getDB();
    $mode = $argv[1] ?? 'setup';
    $fixtureId = strtolower(trim((string) ($argv[2] ?? '')));

    if ($mode === 'cleanup') {
        marriageE2ECleanup($db, $fixtureId);
        exit(0);
    }
    if ($mode === 'verify') {
        marriageE2EAssert((bool) preg_match('/^[a-f0-9]{12}$/', $fixtureId), 'Fixture ID format is invalid.');
        $email = "marriage-e2e-{$fixtureId}@example.invalid";
        $userStmt = $db->prepare('SELECT id FROM users WHERE email = ? LIMIT 1');
        $userStmt->execute([$email]);
        $userId = (int) $userStmt->fetchColumn();
        marriageE2EAssert($userId > 0, 'Synthetic test identity is missing.');
        $stmt = $db->prepare(
            "SELECT id, reservation_date, reservation_time, status, remarks
             FROM reservations
             WHERE user_id = ? AND service_type = 'Marriage'
               AND JSON_UNQUOTE(JSON_EXTRACT(service_details, '$.__marriage_e2e_fixture_id')) = ?
             ORDER BY reservation_date"
        );
        $stmt->execute([$userId, $fixtureId]);
        $reservations = $stmt->fetchAll(PDO::FETCH_ASSOC);
        marriageE2EAssert(count($reservations) === 2, 'Expected exactly two isolated test reservations.');

        $completed = null;
        $cancelled = null;
        foreach ($reservations as $reservation) {
            if ($reservation['status'] === 'Completed') $completed = $reservation;
            if ($reservation['status'] === 'Cancelled') $cancelled = $reservation;
        }
        marriageE2EAssert($completed !== null, 'The main test reservation did not reach Completed.');
        marriageE2EAssert($cancelled !== null && trim((string) $cancelled['remarks']) !== '', 'The cancellation test did not preserve its reason.');

        $recordStmt = $db->prepare('SELECT COUNT(*) FROM parish_records WHERE reservation_id = ? AND service_type = ?');
        $recordStmt->execute([(int) $completed['id'], 'Marriage']);
        marriageE2EAssert((int) $recordStmt->fetchColumn() === 1, 'The completed reservation was not stored in Records Management.');
        foreach (['Paid Reservation', 'Completed Reservation'] as $action) {
            $logStmt = $db->prepare(
                'SELECT COUNT(*) FROM system_logs WHERE target_type = ? AND target_id = ? AND action = ?'
            );
            $logStmt->execute(['Reservation', (int) $completed['id'], $action]);
            marriageE2EAssert((int) $logStmt->fetchColumn() > 0, "The {$action} transition was not logged.");
        }

        $released = marriageE2ESlotIsAvailable($db, (string) $cancelled['reservation_date'], (string) $cancelled['reservation_time']);
        marriageE2EAssert($released, 'The cancelled test schedule was not released.');
        echo json_encode([
            'fixture_id' => $fixtureId,
            'completed_reservation_id' => (int) $completed['id'],
            'completed_status' => $completed['status'],
            'record_count' => 1,
            'paid_and_completed_logs' => true,
            'cancelled_reservation_id' => (int) $cancelled['id'],
            'cancellation_reason_recorded' => true,
            'cancelled_schedule_released' => true,
            'sms_sent' => false,
        ]), PHP_EOL;
        exit(0);
    }

    marriageE2EAssert($mode === 'setup', 'Usage: php marriage_reservation_e2e.php [setup|verify|cleanup] [fixture-id].');
    $fixtureId = bin2hex(random_bytes(6));
    $email = "marriage-e2e-{$fixtureId}@example.invalid";
    $requirements = array_values(array_filter(
        getDocumentRequirements('Marriage'),
        static fn(array $requirement): bool => !empty($requirement['required'])
    ));
    marriageE2EAssert($requirements !== [], 'No Marriage requirements are configured.');

    $bride = [
        'firstName' => 'Mara',
        'middleName' => 'Synthetic',
        'lastName' => 'Bride' . $fixtureId,
        'suffix' => '',
        'dateOfBirth' => '1990-04-14',
    ];
    $groom = [
        'firstName' => 'Marco',
        'middleName' => 'Synthetic',
        'lastName' => 'Groom' . $fixtureId,
        'suffix' => '',
        'dateOfBirth' => '1991-08-20',
    ];
    $brideBirthDate = DateTimeImmutable::createFromFormat('!Y-m-d', $bride['dateOfBirth'], parishTimezone());
    $groomBirthDate = DateTimeImmutable::createFromFormat('!Y-m-d', $groom['dateOfBirth'], parishTimezone());
    $details = [
        'fullname' => "Marriage E2E {$fixtureId}",
        'email' => $email,
        'phone' => '',
        'address' => 'Synthetic Test Address',
        'bride_full_name' => "{$bride['firstName']} {$bride['middleName']} {$bride['lastName']}",
        'bride_first_name' => $bride['firstName'],
        'bride_middle_name' => $bride['middleName'],
        'bride_last_name' => $bride['lastName'],
        'bride_suffix' => '',
        'bride_age' => $brideBirthDate->diff(parishToday())->y,
        'bride_birthdate' => $bride['dateOfBirth'],
        'bride_birth_place' => 'Synthetic City',
        'bride_address' => 'Synthetic Bride Address',
        'bride_contact_number' => '',
        'bride_father_name' => 'Synthetic Bride Father',
        'bride_mother_name' => 'Synthetic Bride Mother',
        'groom_full_name' => "{$groom['firstName']} {$groom['middleName']} {$groom['lastName']}",
        'groom_first_name' => $groom['firstName'],
        'groom_middle_name' => $groom['middleName'],
        'groom_last_name' => $groom['lastName'],
        'groom_suffix' => '',
        'groom_age' => $groomBirthDate->diff(parishToday())->y,
        'groom_birthdate' => $groom['dateOfBirth'],
        'groom_birth_place' => 'Synthetic Town',
        'groom_address' => 'Synthetic Groom Address',
        'groom_contact_number' => '',
        'groom_father_name' => 'Synthetic Groom Father',
        'groom_mother_name' => 'Synthetic Groom Mother',
        'marriage_birth_certificate_ocr_version' => 1,
        'marriage_requirements_version' => 3,
        '__marriage_e2e_fixture_id' => $fixtureId,
    ];
    $userStmt = $db->prepare(
        "INSERT INTO users (fullname, email, phone, address, password, role)
         VALUES (?, ?, '', ?, ?, 'user')"
    );
    $userStmt->execute([
        $details['fullname'],
        $email,
        $details['address'],
        password_hash(bin2hex(random_bytes(24)), PASSWORD_DEFAULT),
    ]);
    $userId = (int) $db->lastInsertId();
    $stageDir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'marriage-e2e-' . $fixtureId;
    marriageE2EAssert(mkdir($stageDir, 0700), 'Could not create the temporary fixture upload directory.');
    $stageId = bin2hex(random_bytes(16));
    $stageId = substr($stageId, 0, 8) . '-' . substr($stageId, 8, 4) . '-4'
        . substr($stageId, 13, 3) . '-a' . substr($stageId, 17, 3) . '-' . substr($stageId, 20, 12);
    $_SESSION['marriage_validation_evidence'] = [];
    $files = [];
    $validationResults = [];
    foreach ($requirements as $requirement) {
        $type = (string) $requirement['type'];
        $text = marriageE2EFixtureText($type, $bride, $groom);
        $path = $stageDir . DIRECTORY_SEPARATOR . $type . '.pdf';
        $pdf = marriageE2ESyntheticPdf($text);
        marriageE2EAssert(file_put_contents($path, $pdf) === strlen($pdf), "Could not create the {$type} synthetic upload.");
        $upload = ['name' => $type . '.pdf', 'tmp_name' => $path, 'size' => strlen($pdf), 'error' => UPLOAD_ERR_OK];
        $uploadValidation = validateUploadedFile($upload);
        marriageE2EAssert(!empty($uploadValidation['valid']), (string) ($uploadValidation['error'] ?? "Invalid synthetic {$type} upload."));
        $files[$type] = ['tmp_name' => $path];
        $validation = validateMarriageDocumentAnalysis($type, ['content' => $text], $bride, $groom);
        $validation['source'] = 'synthetic-fixture';
        marriageE2EAssert($validation['status'] === 'verified', "{$type} synthetic OCR check failed: {$validation['message']}");
        storeMarriageDocumentValidationEvidence(
            $stageId,
            $userId,
            $type,
            hash_file('sha256', $path),
            marriageValidationIdentityHash($type, $bride, $groom),
            $validation
        );
    }
    $validationResults = validateMarriageSubmissionEvidence($stageId, $userId, array_column($requirements, 'type'), $files, $details);
    $policy = marriageValidationPolicy();
    $decision = evaluateMarriageAutoApproval(
        true,
        array_column($requirements, 'type'),
        $validationResults,
        false,
        $policy,
        true,
        marriageBookingApprovalPolicy($policy)
    );
    marriageE2EAssert($decision['status'] === 'Approved', 'The complete synthetic OCR validation set was not auto-approved.');
    foreach ($validationResults as $type => $result) {
        marriageE2EAssert(($result['validation_source'] ?? '') === 'synthetic-fixture', "{$type} evidence was not isolated as synthetic.");
    }

    $slots = marriageE2EFindSlots($db, 2);
    $db->beginTransaction();
    $availabilityLock = false;
    try {
        $availabilityLock = acquireParishAvailabilityLock($db);
        marriageE2EAssert($availabilityLock, 'Could not acquire the parish schedule lock.');
        foreach ($slots as $slot) {
            marriageE2EAssert(marriageE2ESlotIsAvailable($db, $slot['date'], $slot['time']), 'A Marriage test schedule became unavailable.');
        }
        foreach ($slots as $slot) {
            $reservationIds[] = marriageE2ECreateFixture(
                $db,
                $fixtureId,
                $userId,
                $details,
                $requirements,
                $slot,
                $files
            );
        }
        $db->commit();
    } catch (Throwable $e) {
        if ($db->inTransaction()) $db->rollBack();
        $uploadRoot = realpath(__DIR__ . '/../uploads');
        if ($uploadRoot !== false) {
            foreach ($reservationIds as $reservationId) {
                $folder = realpath($uploadRoot . DIRECTORY_SEPARATOR . generateReservationFolder($reservationId));
                if ($folder !== false && strpos($folder, $uploadRoot . DIRECTORY_SEPARATOR) === 0) {
                    marriageE2ERemoveDirectory($folder);
                }
            }
        }
        throw $e;
    } finally {
        if ($availabilityLock) releaseParishAvailabilityLock($db);
        marriageE2ERemoveDirectory($stageDir);
        unset($_SESSION['marriage_validation_evidence'][$stageId]);
    }

    echo json_encode([
        'fixture_id' => $fixtureId,
        'synthetic_identity' => $email,
        'reservation_ids' => $reservationIds,
        'required_documents' => count($requirements),
        'ocr_validations' => count($validationResults),
        'cenomar_results' => [
            $validationResults['bride_cenomar']['message'] ?? '',
            $validationResults['groom_cenomar']['message'] ?? '',
        ],
        'status' => $decision['status'],
        'booking_policy' => 'localhost-only synthetic fixture; no real-document authenticity claim',
        'sms_sent' => false,
        'schedules' => $slots,
    ], JSON_UNESCAPED_UNICODE), PHP_EOL;
} catch (Throwable $e) {
    if (($mode ?? '') === 'setup' && isset($db, $fixtureId) && is_string($fixtureId) && preg_match('/^[a-f0-9]{12}$/', $fixtureId)) {
        try {
            marriageE2ECleanup($db, $fixtureId);
        } catch (Throwable $cleanupError) {
            error_log('Marriage E2E fixture cleanup failed: ' . $cleanupError->getMessage());
        }
    }
    fwrite(STDERR, 'Marriage E2E fixture failed: ' . $e->getMessage() . PHP_EOL);
    exit(1);
}
