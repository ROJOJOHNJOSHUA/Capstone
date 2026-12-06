<?php

require_once __DIR__ . '/../../config/init.php';
require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../../utils/response.php';

if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    errorResponse('Method not allowed.', 405);
}

$db = getDB();
$members = $db->query(
    "SELECT m.id, m.full_name, m.position, m.department, m.parent_id, m.image_path, m.display_order, m.updated_at,
            parent.full_name AS parent_name
     FROM organizational_members m
     LEFT JOIN organizational_members parent ON parent.id = m.parent_id AND parent.status = 'Active'
     WHERE m.status = 'Active'
     ORDER BY m.department, m.display_order, m.id"
)->fetchAll(PDO::FETCH_ASSOC);
$schedules = $db->query(
    "SELECT id, schedule_name, service_type, schedule_type, days_of_week, specific_date,
            start_time, end_time, slot_interval_minutes, duration_minutes, description, display_order
     FROM church_schedules
     WHERE status = 'Active'
     ORDER BY display_order, service_type, start_time"
)->fetchAll(PDO::FETCH_ASSOC);

successResponse([
    'members' => $members,
    'schedules' => $schedules,
]);
