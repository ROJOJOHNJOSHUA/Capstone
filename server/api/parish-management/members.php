<?php

require_once __DIR__ . '/../../config/init.php';
require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../../utils/response.php';
require_once __DIR__ . '/../../utils/validation.php';
require_once __DIR__ . '/../../utils/parish_management.php';
require_once __DIR__ . '/../../utils/system_logs.php';
require_once __DIR__ . '/../../middleware/auth.php';

$admin = requireAdmin();
$db = getDB();

function parishMemberPayload(): array
{
    $contentType = $_SERVER['CONTENT_TYPE'] ?? '';
    return str_contains($contentType, 'multipart/form-data') ? $_POST : getJsonInput();
}

function validateParishMember(array $data): array
{
    $fullName = trim((string) ($data['full_name'] ?? ''));
    $position = trim((string) ($data['position'] ?? ''));
    $department = trim((string) ($data['department'] ?? ''));
    $parentId = trim((string) ($data['parent_id'] ?? ''));
    $status = (string) ($data['status'] ?? 'Active');
    $errors = [];
    if ($fullName === '' || strlen($fullName) > 150) $errors['full_name'] = 'Enter a member name of up to 150 characters.';
    if ($position === '' || strlen($position) > 150) $errors['position'] = 'Enter a position of up to 150 characters.';
    if ($department === '' || strlen($department) > 100) $errors['department'] = 'Enter a group or department of up to 100 characters.';
    if ($parentId !== '' && (!ctype_digit($parentId) || (int) $parentId <= 0)) $errors['parent_id'] = 'Choose a valid supervising member.';
    if (!in_array($status, ['Active', 'Inactive'], true)) $errors['status'] = 'Choose Active or Inactive.';
    if ($errors) errorResponse('Please correct the organizational member details.', 422, $errors);
    return [
        'full_name' => sanitizeString($fullName),
        'position' => sanitizeString($position),
        'department' => sanitizeString($department),
        'parent_id' => $parentId === '' ? null : (int) $parentId,
        'status' => $status,
        'display_order' => max(-10000, min(10000, (int) ($data['display_order'] ?? 0))),
    ];
}

function ensureMemberParentIsValid(PDO $db, ?int $parentId, int $memberId = 0): void
{
    if ($parentId === null) return;
    $seen = [];
    $cursor = $parentId;
    while ($cursor > 0) {
        if ($cursor === $memberId || isset($seen[$cursor])) {
            errorResponse('A member cannot supervise itself or one of its descendants.', 422, ['parent_id' => 'Choose a different supervising member.']);
        }
        $seen[$cursor] = true;
        $stmt = $db->prepare('SELECT parent_id FROM organizational_members WHERE id = ?');
        $stmt->execute([$cursor]);
        $next = $stmt->fetchColumn();
        if ($next === false) {
            errorResponse('The selected supervising member does not exist.', 422, ['parent_id' => 'Choose an existing member.']);
        }
        $cursor = $next === null ? 0 : (int) $next;
    }
}

function parishMemberImagePath(?string $path): ?string
{
    return $path !== null && $path !== '' ? $path : null;
}

function saveParishMemberImagePath(array $data, ?string $currentPath): ?string
{
    if (isset($_FILES['avatar']) && (int) ($_FILES['avatar']['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE) {
        return storeParishImage($_FILES['avatar']);
    }
    if (filter_var($data['remove_avatar'] ?? false, FILTER_VALIDATE_BOOLEAN)) {
        return null;
    }
    return $currentPath;
}

function getParishMemberRecord(PDO $db, int $id): ?array
{
    $stmt = $db->prepare(
        'SELECT m.*, parent.full_name AS parent_name
         FROM organizational_members m
         LEFT JOIN organizational_members parent ON parent.id = m.parent_id
         WHERE m.id = ?'
    );
    $stmt->execute([$id]);
    $member = $stmt->fetch(PDO::FETCH_ASSOC);
    return $member ?: null;
}

if ($_SERVER['REQUEST_METHOD'] === 'GET') {
    $stmt = $db->query(
        'SELECT m.id, m.full_name, m.position, m.department, m.parent_id, parent.full_name AS parent_name,
                m.image_path, m.display_order, m.status, m.created_at, m.updated_at
         FROM organizational_members m
         LEFT JOIN organizational_members parent ON parent.id = m.parent_id
         ORDER BY m.department, m.display_order, m.id'
    );
    successResponse(['members' => $stmt->fetchAll(PDO::FETCH_ASSOC)]);
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' || $_SERVER['REQUEST_METHOD'] === 'PUT') {
    $data = parishMemberPayload();
    $id = (int) ($data['id'] ?? 0);
    if ($_SERVER['REQUEST_METHOD'] === 'PUT' && $id <= 0) errorResponse('A member ID is required.', 422);
    $existing = $id > 0 ? getParishMemberRecord($db, $id) : null;
    if ($id > 0 && !$existing) errorResponse('Organizational member not found.', 404);
    if ($existing) $data['position'] = $existing['position'];
    $member = validateParishMember($data);
    ensureMemberParentIsValid($db, $member['parent_id'], $id);

    if ($member['department'] === 'Parish Priest' && ($existing['department'] ?? '') !== 'Parish Priest') {
        errorResponse('Manage the linked parish priest through Priest Contact.', 422);
    }
    if (($existing['department'] ?? '') === 'Parish Priest' && $member['department'] !== 'Parish Priest') {
        errorResponse('Edit the parish priest profile through Priest Contact to keep the public profiles linked.', 422);
    }

    $newImagePath = null;
    try {
        $newImagePath = saveParishMemberImagePath($data, parishMemberImagePath($existing['image_path'] ?? null));
    } catch (DomainException $e) {
        errorResponse($e->getMessage(), 422, ['avatar' => $e->getMessage()]);
    } catch (Throwable $e) {
        error_log('Parish member image upload failed: ' . $e->getMessage());
        errorResponse('Unable to upload the member photo. Please try again.', 500);
    }

    try {
        if ($id > 0) {
            $stmt = $db->prepare(
                'UPDATE organizational_members
                 SET full_name = ?, position = ?, department = ?, parent_id = ?, image_path = ?, display_order = ?, status = ?
                 WHERE id = ?'
            );
            $stmt->execute([
                $member['full_name'], $member['position'], $member['department'], $member['parent_id'],
                $newImagePath, $member['display_order'], $member['status'], $id,
            ]);
            $action = 'Organizational Member Updated';
            $message = 'Organizational member updated.';
        } else {
            $stmt = $db->prepare(
                'INSERT INTO organizational_members
                 (full_name, position, department, parent_id, image_path, display_order, status)
                 VALUES (?, ?, ?, ?, ?, ?, ?)'
            );
            $stmt->execute([
                $member['full_name'], $member['position'], $member['department'], $member['parent_id'],
                $newImagePath, $member['display_order'], $member['status'],
            ]);
            $id = (int) $db->lastInsertId();
            $action = 'Organizational Member Added';
            $message = 'Organizational member added.';
        }
    } catch (Throwable $e) {
        if ($newImagePath !== ($existing['image_path'] ?? null)) deleteParishImage($newImagePath);
        error_log('Parish member save failed: ' . $e->getMessage());
        errorResponse('Unable to save the organizational member. Please try again.', 500);
    }

    if (($existing['image_path'] ?? null) !== $newImagePath) deleteParishImage($existing['image_path'] ?? null);
    logSystemAction($db, (int) $admin['user_id'], $action, 'Parish Management', $message, 'Organizational Member', $id);
    successResponse(['member' => getParishMemberRecord($db, $id)], $message, $existing ? 200 : 201);
}

if ($_SERVER['REQUEST_METHOD'] === 'DELETE') {
    $id = (int) ($_GET['id'] ?? 0);
    if ($id <= 0) errorResponse('A member ID is required.', 422);
    $existing = getParishMemberRecord($db, $id);
    if (!$existing) errorResponse('Organizational member not found.', 404);
    if (($existing['department'] ?? '') === 'Parish Priest') {
        errorResponse('The linked parish priest profile cannot be deleted here.', 422);
    }
    $stmt = $db->prepare('DELETE FROM organizational_members WHERE id = ?');
    $stmt->execute([$id]);
    deleteParishImage($existing['image_path'] ?? null);
    logSystemAction($db, (int) $admin['user_id'], 'Organizational Member Deleted', 'Parish Management', 'Deleted organizational member ' . $existing['full_name'] . '.', 'Organizational Member', $id);
    successResponse(['id' => $id], 'Organizational member deleted.');
}

errorResponse('Method not allowed.', 405);
