<?php

require_once __DIR__ . '/../../config/init.php';
require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../../utils/response.php';
require_once __DIR__ . '/../../utils/validation.php';
require_once __DIR__ . '/../../utils/system_logs.php';
require_once __DIR__ . '/../../middleware/auth.php';

$admin = requireAdmin();
$db = getDB();

function getPriestContactNumber(PDO $db): string
{
    $stmt = $db->query('SELECT contact_number FROM priest_contacts WHERE id = 1');
    $number = $stmt->fetchColumn();
    return $number === false || $number === null ? '' : (string) $number;
}

if ($_SERVER['REQUEST_METHOD'] === 'GET') {
    successResponse(['contact' => ['contact_number' => getPriestContactNumber($db)]]);
}

if ($_SERVER['REQUEST_METHOD'] === 'PUT' || $_SERVER['REQUEST_METHOD'] === 'POST') {
    $data = getJsonInput();
    $phone = trim((string) ($data['contact_number'] ?? ''));
    if ($phone !== '' && !validatePhilippinePhone($phone)) {
        errorResponse('Enter a valid Philippine mobile number.', 422, [
            'contact_number' => 'Enter a valid Philippine mobile number.',
        ]);
    }

    try {
        $stmt = $db->prepare(
            'INSERT INTO priest_contacts (id, member_id, contact_number)
             VALUES (1, NULL, ?)
             ON DUPLICATE KEY UPDATE contact_number = VALUES(contact_number)'
        );
        $stmt->execute([$phone !== '' ? $phone : null]);
    } catch (Throwable $e) {
        error_log('Priest contact number update failed: ' . $e->getMessage());
        errorResponse('Unable to save the priest contact number. Please try again.', 500);
    }

    logSystemAction($db, (int) $admin['user_id'], 'Priest Contact Updated', 'Parish Management', 'Updated the priest contact number.', 'Priest Contact', 1);
    successResponse(['contact' => ['contact_number' => getPriestContactNumber($db)]], 'Priest contact number updated.');
}

errorResponse('Method not allowed.', 405);
