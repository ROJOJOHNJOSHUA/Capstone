<?php

require_once __DIR__ . '/../../config/init.php';
require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../../utils/response.php';
require_once __DIR__ . '/../../utils/validation.php';
require_once __DIR__ . '/../../utils/appointment_duplicates.php';
require_once __DIR__ . '/../../middleware/auth.php';

$auth = requireAuth();
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    errorResponse('Method not allowed.', 405);
}
if (($auth['role'] ?? '') === 'admin') {
    errorResponse('Admins cannot create appointments via this endpoint.', 403);
}

$data = getJsonInput();
$date = trim((string) ($data['appointment_date'] ?? ''));
$purpose = trim((string) ($data['purpose'] ?? ''));
$parsedDate = DateTimeImmutable::createFromFormat('!Y-m-d', $date);
if (!$parsedDate || $parsedDate->format('Y-m-d') !== $date || $purpose === '') {
    errorResponse('A valid appointment date and purpose are required.', 422);
}

successResponse([
    'duplicate' => appointmentPurposeAlreadyBooked(getDB(), (int) $auth['user_id'], $date, sanitizeString($purpose)),
]);
