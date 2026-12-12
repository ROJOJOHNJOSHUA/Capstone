<?php

require_once __DIR__ . '/../../config/init.php';
require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../../utils/response.php';
require_once __DIR__ . '/../../utils/certificate_availability.php';
require_once __DIR__ . '/../../middleware/auth.php';

$auth = requireAuth();
$db = getDB();

if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    errorResponse('Method not allowed.', 405);
}

$month = trim((string) ($_GET['month'] ?? parishNow()->format('Y-m')));
if (!preg_match('/^\d{4}-\d{2}$/', $month)) {
    errorResponse('Invalid month.', 422);
}
$monthStart = DateTimeImmutable::createFromFormat('!Y-m-d', $month . '-01', parishTimezone());
if (!$monthStart || $monthStart->format('Y-m') !== $month) {
    errorResponse('Invalid month.', 422);
}
$monthEnd = $monthStart->modify('last day of this month');
$now = parishNow();
$capacity = max(1, (int) (getenv('CERTIFICATE_REQUEST_DAILY_CAPACITY') ?: 20));

successResponse([
    'dates' => certificateDateStatuses($db, $monthStart, $monthEnd, $now),
    'capacity' => $capacity,
    'today' => $now->format('Y-m-d'),
]);
