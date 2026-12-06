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
$serviceTypes = parishManagementServiceTypes();

function parishClosureDateIsValid(string $date): bool
{
    $parsed = DateTimeImmutable::createFromFormat('!Y-m-d', $date, parishTimezone());
    return $parsed !== false && $parsed->format('Y-m-d') === $date;
}

function validateParishClosure(array $data, array $serviceTypes): array
{
    $name = trim((string) ($data['closure_name'] ?? ''));
    $startDate = trim((string) ($data['start_date'] ?? ''));
    $endDate = trim((string) ($data['end_date'] ?? ''));
    $period = (string) ($data['closure_period'] ?? '');
    $status = (string) ($data['status'] ?? 'Active');
    $services = $data['service_types'] ?? [];
    $startTime = normalizeTime((string) ($data['start_time'] ?? ''));
    $endTime = normalizeTime((string) ($data['end_time'] ?? ''));
    $errors = [];

    if ($name === '' || strlen($name) > 150) $errors['closure_name'] = 'Enter a closure name of up to 150 characters.';
    if (!parishClosureDateIsValid($startDate)) $errors['start_date'] = 'Choose a valid start date.';
    if (!parishClosureDateIsValid($endDate)) $errors['end_date'] = 'Choose a valid end date.';
    if ($startDate !== '' && $endDate !== '' && $endDate < $startDate) $errors['end_date'] = 'End date cannot be earlier than start date.';
    if (!in_array($period, ['whole_day', 'morning', 'afternoon', 'custom'], true)) $errors['closure_period'] = 'Choose a valid closure period.';
    if (!in_array($status, ['Active', 'Inactive'], true)) $errors['status'] = 'Choose Active or Inactive.';
    if (!is_array($services) || $services === [] || array_diff($services, $serviceTypes)) {
        $errors['service_types'] = 'Select at least one affected service.';
    }
    if ($period === 'custom') {
        if (!preg_match('/^\d{2}:\d{2}:\d{2}$/', $startTime) || !preg_match('/^\d{2}:\d{2}:\d{2}$/', $endTime)) {
            $errors['start_time'] = 'Enter a valid custom start and end time.';
        } elseif ($endTime <= $startTime) {
            $errors['end_time'] = 'Custom end time must be later than the start time.';
        }
    }

    if ($errors) errorResponse('Please correct the closure details.', 422, $errors);

    return [
        'closure_name' => sanitizeString($name),
        'start_date' => $startDate,
        'end_date' => $endDate,
        'closure_period' => $period,
        'start_time' => $period === 'custom' ? $startTime : null,
        'end_time' => $period === 'custom' ? $endTime : null,
        'reason' => sanitizeString((string) ($data['reason'] ?? '')),
        'status' => $status,
        'service_types' => array_values(array_unique($services)),
    ];
}

function getParishClosureWithServices(PDO $db, int $id): ?array
{
    $stmt = $db->prepare('SELECT * FROM parish_closures WHERE id = ?');
    $stmt->execute([$id]);
    $closure = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$closure) return null;
    $services = $db->prepare('SELECT service_type FROM parish_closure_services WHERE closure_id = ? ORDER BY service_type');
    $services->execute([$id]);
    $closure['service_types'] = array_column($services->fetchAll(PDO::FETCH_ASSOC), 'service_type');
    return $closure;
}

if ($_SERVER['REQUEST_METHOD'] === 'GET') {
    $where = [];
    $params = [];
    $status = trim((string) ($_GET['status'] ?? ''));
    $service = trim((string) ($_GET['service_type'] ?? ''));
    $date = trim((string) ($_GET['date'] ?? ''));
    $search = trim((string) ($_GET['search'] ?? ''));
    if (in_array($status, ['Active', 'Inactive'], true)) {
        $where[] = 'c.status = ?';
        $params[] = $status;
    }
    if (in_array($service, $serviceTypes, true)) {
        $where[] = 'EXISTS (SELECT 1 FROM parish_closure_services cs WHERE cs.closure_id = c.id AND cs.service_type = ?)';
        $params[] = $service;
    }
    if (parishClosureDateIsValid($date)) {
        $where[] = 'c.start_date <= ? AND c.end_date >= ?';
        $params[] = $date;
        $params[] = $date;
    }
    if ($search !== '') {
        $where[] = '(c.closure_name LIKE ? OR c.reason LIKE ?)';
        $params[] = '%' . $search . '%';
        $params[] = '%' . $search . '%';
    }
    $sql = 'SELECT c.* FROM parish_closures c';
    if ($where) $sql .= ' WHERE ' . implode(' AND ', $where);
    $sql .= ' ORDER BY c.start_date DESC, c.id DESC';
    $stmt = $db->prepare($sql);
    $stmt->execute($params);
    $closures = $stmt->fetchAll(PDO::FETCH_ASSOC);
    $serviceStmt = $db->prepare('SELECT service_type FROM parish_closure_services WHERE closure_id = ? ORDER BY service_type');
    foreach ($closures as &$closure) {
        $serviceStmt->execute([(int) $closure['id']]);
        $closure['service_types'] = array_column($serviceStmt->fetchAll(PDO::FETCH_ASSOC), 'service_type');
    }
    unset($closure);
    successResponse(['closures' => $closures, 'service_types' => $serviceTypes]);
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' || $_SERVER['REQUEST_METHOD'] === 'PUT') {
    $data = getJsonInput();
    $closure = validateParishClosure($data, $serviceTypes);
    $id = (int) ($data['id'] ?? 0);
    if ($_SERVER['REQUEST_METHOD'] === 'PUT' && $id <= 0) errorResponse('A closure ID is required.', 422);

    if (($data['action'] ?? '') === 'preview_conflicts') {
        successResponse([
            'affected_bookings' => parishClosureChangeConflicts($db, $closure, $closure['service_types']),
        ]);
    }

    $lockAcquired = false;
    try {
        $db->beginTransaction();
        $lockAcquired = acquireParishAvailabilityLock($db);
        if (!$lockAcquired) throw new RuntimeException('Parish availability is being updated. Please try again.');
        if ($id > 0) {
            $lockStmt = $db->prepare('SELECT id FROM parish_closures WHERE id = ? FOR UPDATE');
            $lockStmt->execute([$id]);
            if (!$lockStmt->fetch()) throw new DomainException('Closure not found.');
        }

        $affected = parishClosureChangeConflicts($db, $closure, $closure['service_types']);
        if ($affected && !parishConflictsAcknowledged($affected, $data['acknowledged_conflicts'] ?? [])) {
            $db->rollBack();
            releaseParishAvailabilityLock($db);
            errorResponse(
                'This closure affects existing reservations or appointments. Review and acknowledge each affected booking before saving.',
                409,
                ['affected_bookings' => $affected]
            );
        }

        if ($id > 0) {
            $stmt = $db->prepare(
                'UPDATE parish_closures
                 SET closure_name = ?, start_date = ?, end_date = ?, closure_period = ?,
                     start_time = ?, end_time = ?, reason = ?, status = ?
                 WHERE id = ?'
            );
            $stmt->execute([
                $closure['closure_name'], $closure['start_date'], $closure['end_date'],
                $closure['closure_period'], $closure['start_time'], $closure['end_time'],
                $closure['reason'], $closure['status'], $id,
            ]);
            $db->prepare('DELETE FROM parish_closure_services WHERE closure_id = ?')->execute([$id]);
            $action = $closure['status'] === 'Inactive' ? 'Holiday or Closure Deactivated' : 'Holiday or Closure Updated';
            $message = 'Holiday or closure updated.';
        } else {
            $stmt = $db->prepare(
                'INSERT INTO parish_closures
                 (closure_name, start_date, end_date, closure_period, start_time, end_time, reason, status)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?)'
            );
            $stmt->execute([
                $closure['closure_name'], $closure['start_date'], $closure['end_date'],
                $closure['closure_period'], $closure['start_time'], $closure['end_time'],
                $closure['reason'], $closure['status'],
            ]);
            $id = (int) $db->lastInsertId();
            $action = 'Holiday or Closure Added';
            $message = 'Holiday or closure added.';
        }

        $serviceInsert = $db->prepare('INSERT INTO parish_closure_services (closure_id, service_type) VALUES (?, ?)');
        foreach ($closure['service_types'] as $serviceType) {
            $serviceInsert->execute([$id, $serviceType]);
        }
        $db->commit();
        releaseParishAvailabilityLock($db);
        $lockAcquired = false;
        logSystemAction($db, (int) $admin['user_id'], $action, 'Parish Management', $message, 'Parish Closure', $id);
        successResponse(['id' => $id, 'affected_bookings' => $affected], $message);
    } catch (DomainException $e) {
        if ($db->inTransaction()) $db->rollBack();
        if ($lockAcquired) releaseParishAvailabilityLock($db);
        errorResponse($e->getMessage(), 404);
    } catch (Throwable $e) {
        if ($db->inTransaction()) $db->rollBack();
        if ($lockAcquired) releaseParishAvailabilityLock($db);
        error_log('Parish closure update failed: ' . $e->getMessage());
        errorResponse('Unable to save the holiday or closure. Please try again.', 500);
    }
}

if ($_SERVER['REQUEST_METHOD'] === 'DELETE') {
    $data = getJsonInput();
    $id = (int) ($data['id'] ?? $_GET['id'] ?? 0);
    if ($id <= 0) errorResponse('A closure ID is required.', 422);
    $lockAcquired = false;
    try {
        $db->beginTransaction();
        $lockAcquired = acquireParishAvailabilityLock($db);
        if (!$lockAcquired) throw new RuntimeException('Parish availability is being updated. Please try again.');
        $stmt = $db->prepare('SELECT closure_name FROM parish_closures WHERE id = ? FOR UPDATE');
        $stmt->execute([$id]);
        $closure = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$closure) throw new DomainException('Closure not found.');
        $db->prepare('DELETE FROM parish_closures WHERE id = ?')->execute([$id]);
        $db->commit();
        releaseParishAvailabilityLock($db);
        $lockAcquired = false;
        logSystemAction($db, (int) $admin['user_id'], 'Holiday or Closure Deleted', 'Parish Management', 'Deleted closure ' . $closure['closure_name'] . '.', 'Parish Closure', $id);
        successResponse(['id' => $id], 'Holiday or closure deleted.');
    } catch (DomainException $e) {
        if ($db->inTransaction()) $db->rollBack();
        if ($lockAcquired) releaseParishAvailabilityLock($db);
        errorResponse($e->getMessage(), 404);
    } catch (Throwable $e) {
        if ($db->inTransaction()) $db->rollBack();
        if ($lockAcquired) releaseParishAvailabilityLock($db);
        error_log('Parish closure deletion failed: ' . $e->getMessage());
        errorResponse('Unable to delete the holiday or closure. Please try again.', 500);
    }
}

errorResponse('Method not allowed.', 405);
