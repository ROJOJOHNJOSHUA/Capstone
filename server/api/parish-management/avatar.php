<?php

require_once __DIR__ . '/../../config/init.php';
require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../../middleware/auth.php';
require_once __DIR__ . '/../../utils/upload.php';

$memberId = (int) ($_GET['member_id'] ?? 0);
if ($memberId <= 0) {
    http_response_code(400);
    exit;
}

$db = getDB();
$stmt = $db->prepare('SELECT image_path, status FROM organizational_members WHERE id = ?');
$stmt->execute([$memberId]);
$member = $stmt->fetch(PDO::FETCH_ASSOC);
if (!$member || empty($member['image_path']) || !str_starts_with((string) $member['image_path'], 'uploads/parish-management/')) {
    http_response_code(404);
    exit;
}

if ($member['status'] !== 'Active') {
    $admin = requireAdmin();
}

$base = realpath(__DIR__ . '/../../uploads');
$path = getAbsoluteFilePath((string) $member['image_path'], __DIR__ . '/../../uploads');
if ($base === false || $path === null || !str_starts_with($path, $base . DIRECTORY_SEPARATOR) || !is_file($path)) {
    http_response_code(404);
    exit;
}

$finfo = new finfo(FILEINFO_MIME_TYPE);
$mime = $finfo->file($path);
if (!in_array($mime, ['image/jpeg', 'image/png', 'image/webp'], true)) {
    http_response_code(404);
    exit;
}

header('Content-Type: ' . $mime);
header('Content-Length: ' . filesize($path));
header('X-Content-Type-Options: nosniff');
header('Cache-Control: public, max-age=3600');
readfile($path);
