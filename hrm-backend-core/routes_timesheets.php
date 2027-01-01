<?php
require_once __DIR__ . '/core/Router.php';
require_once __DIR__ . '/core/Database.php';
require_once __DIR__ . '/core/Auth.php';

// ==========================================
// TIMESHEETS CRUD
// ==========================================

if (!function_exists('resolveTimesheetAccessScope')) {
    function resolveTimesheetAccessScope(PDO $db, array $user): array {
        $roles = $user['roles'] ?? [];
        if (!empty($user['role']) && !in_array($user['role'], $roles, true)) {
            $roles[] = $user['role'];
        }
        $userId = (int)($user['user_id'] ?? $user['id'] ?? 0);
        $callerEmpId = !empty($user['employee_id'])
            ? (int)$user['employee_id']
            : (function_exists('getLoggedInEmployeeId') ? (int)getLoggedInEmployeeId($userId, $db) : 0);

        if (in_array('Super Admin', $roles, true)) {
            return ['type' => 'all', 'caller_emp_id' => $callerEmpId, 'allowed_emp_ids' => []];
        }

        if (in_array('HR Admin', $roles, true)) {
            $hrScope = function_exists('resolveHrAdminHierarchyScope')
                ? resolveHrAdminHierarchyScope($db, $user)
                : ['caller_emp_id' => 0, 'team_ids' => []];
            $hrEmpId = (int)($hrScope['caller_emp_id'] ?? 0);
            $teamIds = array_values(array_map('intval', $hrScope['team_ids'] ?? []));
            $allowedIds = $hrEmpId > 0 ? array_values(array_unique(array_merge([$hrEmpId], $teamIds))) : [];
            return ['type' => 'hr_admin', 'caller_emp_id' => $hrEmpId, 'allowed_emp_ids' => $allowedIds];
        }

        if (in_array('HR Executive', $roles, true)) {
            $hrExecScope = function_exists('resolveHrExecutiveHierarchyScope')
                ? resolveHrExecutiveHierarchyScope($db, $user)
                : ['caller_emp_id' => 0, 'team_ids' => []];
            $hreEmpId = (int)($hrExecScope['caller_emp_id'] ?? 0);
            $teamIds = array_values(array_map('intval', $hrExecScope['team_ids'] ?? []));
            $allowedIds = $hreEmpId > 0 ? array_values(array_unique(array_merge([$hreEmpId], $teamIds))) : [];
            return ['type' => 'hr_executive', 'caller_emp_id' => $hreEmpId, 'allowed_emp_ids' => $allowedIds];
        }

        if (in_array('Manager', $roles, true)) {
            $mgrScope = function_exists('resolveManagerHierarchyScope')
                ? resolveManagerHierarchyScope($db, $user)
                : null;
            if ($mgrScope !== null) {
                $mgrEmpId = (int)($mgrScope['caller_emp_id'] ?? 0);
                $teamIds = array_values(array_map('intval', $mgrScope['team_ids'] ?? []));
                $allowedIds = $mgrEmpId > 0 ? array_values(array_unique(array_merge([$mgrEmpId], $teamIds))) : [];
                return ['type' => 'manager', 'caller_emp_id' => $mgrEmpId, 'allowed_emp_ids' => $allowedIds];
            }
            $desc = ($callerEmpId > 0 && function_exists('getEmployeeDescendantIds'))
                ? array_map('intval', getEmployeeDescendantIds($db, $callerEmpId))
                : [];
            $allowedIds = $callerEmpId > 0 ? array_values(array_unique(array_merge([$callerEmpId], $desc))) : [];
            return ['type' => 'manager', 'caller_emp_id' => $callerEmpId, 'allowed_emp_ids' => $allowedIds];
        }

        return ['type' => 'self', 'caller_emp_id' => $callerEmpId, 'allowed_emp_ids' => $callerEmpId > 0 ? [$callerEmpId] : []];
    }
}

if (!function_exists('resolveTimesheetListingAccessScope')) {
    /**
     * Listing-specific scope for GET /api/timesheets:
     * - Super Admin: org-wide
     * - HR Admin, HR Executive & Manager: direct + indirect reportees by default; own records when scope=mine
     * - Employee / Finance/Payroll Admin: self only
     */
    function resolveTimesheetListingAccessScope(PDO $db, array $user, string $scopeParam = ''): array {
        $scope = resolveTimesheetAccessScope($db, $user);
        if (in_array($scope['type'], ['hr_admin', 'hr_executive', 'manager'], true)) {
            $callerEmpId = (int)($scope['caller_emp_id'] ?? 0);
            if ($scopeParam === 'mine') {
                return [
                    'type' => 'self',
                    'caller_emp_id' => $callerEmpId,
                    'allowed_emp_ids' => $callerEmpId > 0 ? [$callerEmpId] : [],
                ];
            }
            $reporteeIds = array_values(array_filter(
                array_map('intval', $scope['allowed_emp_ids'] ?? []),
                fn(int $eid): bool => $eid > 0 && $eid !== $callerEmpId
            ));
            $scope['allowed_emp_ids'] = $reporteeIds;
        }
        return $scope;
    }
}

Router::get('/api/timesheets', function() {
    $user = Auth::user();
    $db = Database::getConnection();

    $scopeParam = isset($_GET['scope']) ? trim((string)$_GET['scope']) : '';
    if ($scopeParam !== '' && $scopeParam !== 'mine') {
        http_response_code(422);
        echo json_encode(['message' => 'Validation error', 'errors' => ['scope' => ['Invalid scope parameter']]]);
        return;
    }

    $scope = resolveTimesheetListingAccessScope($db, $user, $scopeParam);

    $status = $_GET['status'] ?? null;
    $employee_id_filter = $_GET['employee_id'] ?? null;
    $from = $_GET['from'] ?? null;
    $to = $_GET['to'] ?? null;

    if ($scopeParam === 'mine' && $scope['type'] === 'self' && !empty($employee_id_filter) && is_numeric($employee_id_filter)) {
        if ((int)$employee_id_filter !== (int)$scope['caller_emp_id']) {
            http_response_code(403);
            echo json_encode(['message' => 'Unauthorized: Cannot request another employee\'s records in personal scope.']);
            return;
        }
    }

    if (in_array($scope['type'], ['hr_admin', 'hr_executive', 'manager'], true)) {
        if (!empty($employee_id_filter) && is_numeric($employee_id_filter)) {
            if (!in_array((int)$employee_id_filter, $scope['allowed_emp_ids'], true)) {
                http_response_code(403);
                echo json_encode(['message' => 'Unauthorized: Employee is outside your reporting hierarchy.']);
                return;
            }
        }
        if (empty($scope['allowed_emp_ids'])) {
            echo json_encode(['data' => [], 'current_page' => 1, 'last_page' => 1, 'total' => 0]);
            return;
        }
    }

    $sql = "
        SELECT t.*, 
               p.name as project_name,
               e.first_name, e.last_name, e.employee_code
        FROM timesheets t
        JOIN projects p ON t.project_id = p.id
        JOIN employees e ON t.employee_id = e.id
        WHERE 1=1
    ";
    $params = [];

    // RBAC Scoping
    if ($scope['type'] === 'all') {
        if (!empty($employee_id_filter) && is_numeric($employee_id_filter)) {
            $sql .= " AND t.employee_id = ?";
            $params[] = (int)$employee_id_filter;
        }
    } elseif (in_array($scope['type'], ['hr_admin', 'hr_executive', 'manager'], true)) {
        $placeholders = implode(',', array_fill(0, count($scope['allowed_emp_ids']), '?'));
        $sql .= " AND t.employee_id IN ($placeholders)";
        $params = array_merge($params, $scope['allowed_emp_ids']);
        if (!empty($employee_id_filter) && is_numeric($employee_id_filter)) {
            $sql .= " AND t.employee_id = ?";
            $params[] = (int)$employee_id_filter;
        }
    } else {
        $user_employee_id = $scope['caller_emp_id'];
        if ($user_employee_id <= 0) {
            echo json_encode([
                'data' => [],
                'current_page' => 1,
                'last_page' => 1,
                'total' => 0
            ]);
            return;
        }
        $sql .= " AND t.employee_id = ?";
        $params[] = $user_employee_id;
    }

    if (!empty($status)) {
        $sql .= " AND t.status = ?";
        $params[] = $status;
    }
    if (!empty($from)) {
        $sql .= " AND t.date >= ?";
        $params[] = $from;
    }
    if (!empty($to)) {
        $sql .= " AND t.date <= ?";
        $params[] = $to;
    }

    $sql .= " ORDER BY t.date DESC, t.id DESC";

    $stmt = $db->prepare($sql);
    $stmt->execute($params);
    $timesheets = $stmt->fetchAll(PDO::FETCH_ASSOC);

    $formatted = [];
    foreach ($timesheets as $t) {
        $formatted[] = [
            'id' => $t['id'],
            'employee_id' => $t['employee_id'],
            'project_id' => $t['project_id'],
            'date' => $t['date'],
            'hours' => $t['hours'],
            'billable_hours' => $t['billable_hours'],
            'non_billable_hours' => $t['non_billable_hours'],
            'task_id' => $t['task_id'],
            'client' => $t['client'],
            'status' => $t['status'],
            'created_at' => $t['created_at'],
            'updated_at' => $t['updated_at'],
            'project' => [
                'id' => $t['project_id'],
                'name' => $t['project_name']
            ],
            'employee' => [
                'id' => $t['employee_id'],
                'first_name' => $t['first_name'],
                'last_name' => $t['last_name'],
                'employee_code' => $t['employee_code']
            ]
        ];
    }

    echo json_encode([
        'data' => $formatted,
        'current_page' => 1,
        'last_page' => 1,
        'total' => count($formatted)
    ]);
});

Router::post('/api/timesheets', function() {
    $user = Auth::user();
    $db = Database::getConnection();
    global $input;
    $data = $input ?: [];
    $scope = resolveTimesheetAccessScope($db, $user);
    $is_admin = in_array($scope['type'], ['all', 'hr_admin', 'hr_executive'], true);

    // Resolve employee_id strictly
    if ($is_admin && !empty($data['employee_id']) && is_numeric($data['employee_id'])) {
        $targetEmpId = (int)$data['employee_id'];
        $checkStmt = $db->prepare("SELECT id FROM employees WHERE id = ? AND deleted_at IS NULL");
        $checkStmt->execute([$targetEmpId]);
        if (!$checkStmt->fetch()) {
            http_response_code(422);
            echo json_encode(['message' => 'Validation error', 'errors' => ['employee_id' => ['Target employee not found']]]);
            return;
        }
        if ($scope['type'] === 'hr_admin') {
            $auth = authorizeHrAdminTargetEmployee($db, $user, $targetEmpId, true);
            if (empty($auth['ok'])) {
                http_response_code(403);
                echo json_encode(['message' => $auth['message'] ?? 'Unauthorized: Employee is outside your reporting hierarchy.']);
                return;
            }
        } elseif ($scope['type'] === 'hr_executive') {
            $auth = authorizeHrExecutiveTargetEmployee($db, $user, $targetEmpId, true);
            if (empty($auth['ok'])) {
                http_response_code(403);
                echo json_encode(['message' => $auth['message'] ?? 'Unauthorized: Employee is outside your reporting hierarchy.']);
                return;
            }
        }
        $employee_id = $targetEmpId;
    } else {
        if ($scope['caller_emp_id'] <= 0) {
            http_response_code(403);
            echo json_encode(['message' => 'No employee profile linked to authenticated user.']);
            return;
        }
        $employee_id = $scope['caller_emp_id'];
    }

    if (empty($data['project_id']) || empty($data['date']) || empty($data['hours'])) {
        http_response_code(422);
        echo json_encode(['message' => 'Validation error', 'errors' => ['fields' => ['Required fields missing']]]);
        return;
    }

    // Fix 1: Force initial status to Draft for non-administrators
    // Administrators may specify an explicit status, validated against an allowlist
    $allowed_statuses = ['Draft', 'Submitted', 'Approved', 'Rejected'];
    $status = 'Draft';
    if ($is_admin && !empty($data['status']) && in_array($data['status'], $allowed_statuses, true)) {
        $status = $data['status'];
    }

    $stmt = $db->prepare("
        INSERT INTO timesheets (employee_id, project_id, date, hours, billable_hours, non_billable_hours, task_id, client, status, created_at, updated_at)
        VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, NOW(), NOW())
    ");

    $stmt->execute([
        $employee_id,
        $data['project_id'],
        $data['date'],
        $data['hours'],
        $data['billable_hours'] ?? 0,
        $data['non_billable_hours'] ?? 0,
        $data['task_id'] ?? null,
        $data['client'] ?? null,
        $status
    ]);

    $id = $db->lastInsertId();
    $newRecord = $db->query("SELECT * FROM timesheets WHERE id = $id")->fetch(PDO::FETCH_ASSOC);

    echo json_encode($newRecord);
});

Router::post('/api/timesheets/weekly', function() {
    $user = Auth::user();
    $db = Database::getConnection();
    global $input;
    $data = $input ?: [];

    $entries = $data['entries'] ?? [];
    if (empty($entries) || !is_array($entries)) {
        http_response_code(422);
        echo json_encode(['message' => 'Validation error', 'errors' => ['entries' => ['Entries are required']]]);
        return;
    }

    $scope = resolveTimesheetAccessScope($db, $user);
    $is_admin = in_array($scope['type'], ['all', 'hr_admin', 'hr_executive'], true);

    // Resolve employee_id strictly
    if ($is_admin && !empty($data['employee_id']) && is_numeric($data['employee_id'])) {
        $targetEmpId = (int)$data['employee_id'];
        $checkStmt = $db->prepare("SELECT id FROM employees WHERE id = ? AND deleted_at IS NULL");
        $checkStmt->execute([$targetEmpId]);
        if (!$checkStmt->fetch()) {
            http_response_code(422);
            echo json_encode(['message' => 'Validation error', 'errors' => ['employee_id' => ['Target employee not found']]]);
            return;
        }
        if ($scope['type'] === 'hr_admin') {
            $auth = authorizeHrAdminTargetEmployee($db, $user, $targetEmpId, true);
            if (empty($auth['ok'])) {
                http_response_code(403);
                echo json_encode(['message' => $auth['message'] ?? 'Unauthorized: Employee is outside your reporting hierarchy.']);
                return;
            }
        } elseif ($scope['type'] === 'hr_executive') {
            $auth = authorizeHrExecutiveTargetEmployee($db, $user, $targetEmpId, true);
            if (empty($auth['ok'])) {
                http_response_code(403);
                echo json_encode(['message' => $auth['message'] ?? 'Unauthorized: Employee is outside your reporting hierarchy.']);
                return;
            }
        }
        $employee_id = $targetEmpId;
    } else {
        if ($scope['caller_emp_id'] <= 0) {
            http_response_code(403);
            echo json_encode(['message' => 'No employee profile linked to authenticated user.']);
            return;
        }
        $employee_id = $scope['caller_emp_id'];
    }

    $db->beginTransaction();
    try {
        $stmt = $db->prepare("
            INSERT INTO timesheets (employee_id, project_id, date, hours, billable_hours, non_billable_hours, task_id, client, status, created_at, updated_at)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, 'Submitted', NOW(), NOW())
        ");

        foreach ($entries as $e) {
            if (empty($e['project_id']) || empty($e['date']) || !isset($e['hours'])) {
                continue;
            }
            $stmt->execute([
                $employee_id,
                $e['project_id'],
                $e['date'],
                $e['hours'],
                $e['billable_hours'] ?? $e['hours'],
                $e['non_billable_hours'] ?? 0,
                $e['task_id'] ?? null,
                $e['client'] ?? null
            ]);
        }

        $db->commit();
        echo json_encode(['message' => 'Timesheets saved successfully']);
    } catch (Throwable $e) {
        if ($db->inTransaction()) {
            $db->rollBack();
        }
        error_log('[Timesheets] Weekly submit failed: ' . $e->getMessage());
        http_response_code(500);
        echo json_encode(['message' => 'Failed to save timesheets']);
    }
});

Router::post('/api/timesheets/{id}/submit', function($id) {
    $user = Auth::user();
    $db = Database::getConnection();

    $stmt = $db->prepare("SELECT * FROM timesheets WHERE id = ?");
    $stmt->execute([$id]);
    $timesheet = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$timesheet) {
        http_response_code(404);
        echo json_encode(['message' => 'Timesheet not found']);
        return;
    }

    $scope = resolveTimesheetAccessScope($db, $user);
    $is_unrestricted = ($scope['type'] === 'all');
    $is_owner = ($scope['caller_emp_id'] > 0 && (int)$timesheet['employee_id'] === $scope['caller_emp_id']);

    if ($scope['type'] === 'hr_admin') {
        $auth = authorizeHrAdminTargetEmployee($db, $user, (int)$timesheet['employee_id'], true);
        if (empty($auth['ok'])) {
            http_response_code(403);
            echo json_encode(['message' => $auth['message'] ?? 'Unauthorized action']);
            return;
        }
    } elseif ($scope['type'] === 'hr_executive') {
        $auth = authorizeHrExecutiveTargetEmployee($db, $user, (int)$timesheet['employee_id'], true);
        if (empty($auth['ok'])) {
            http_response_code(403);
            echo json_encode(['message' => $auth['message'] ?? 'Unauthorized action']);
            return;
        }
    } elseif (!$is_unrestricted && !$is_owner) {
        http_response_code(403);
        echo json_encode(['message' => 'Unauthorized action']);
        return;
    }

    if ($timesheet['status'] !== 'Draft') {
        http_response_code(422);
        echo json_encode(['message' => 'Only Draft timesheets can be submitted']);
        return;
    }

    $db->prepare("UPDATE timesheets SET status = 'Submitted', updated_at = NOW() WHERE id = ? AND status = 'Draft'")->execute([$id]);
    echo json_encode(['message' => 'Submitted successfully']);
});

Router::post('/api/timesheets/{id}/approve', function($id) {
    $user = Auth::user();
    $db = Database::getConnection();

    $stmt = $db->prepare("
        SELECT t.*, e.manager_id
        FROM timesheets t
        JOIN employees e ON t.employee_id = e.id
        WHERE t.id = ?
    ");
    $stmt->execute([$id]);
    $timesheet = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$timesheet) {
        http_response_code(404);
        echo json_encode(['message' => 'Timesheet not found']);
        return;
    }

    // Fix 2: Allow approval only when current status is Submitted
    if ($timesheet['status'] !== 'Submitted') {
        http_response_code(422);
        echo json_encode(['message' => 'Only Submitted timesheets can be approved']);
        return;
    }

    $scope = resolveTimesheetAccessScope($db, $user);
    $user_employee_id = $scope['caller_emp_id'];
    $is_unrestricted = ($scope['type'] === 'all');
    $is_direct_manager = ($scope['type'] === 'manager' && $user_employee_id > 0 && (int)$timesheet['manager_id'] === $user_employee_id);

    if ($scope['type'] === 'hr_admin') {
        if ($user_employee_id > 0 && (int)$timesheet['employee_id'] === $user_employee_id) {
            http_response_code(403);
            echo json_encode(['message' => 'Self-approval of timesheets is prohibited']);
            return;
        }
        $auth = authorizeHrAdminTargetEmployee($db, $user, (int)$timesheet['employee_id'], false);
        if (empty($auth['ok'])) {
            http_response_code(403);
            echo json_encode(['message' => $auth['message'] ?? 'Unauthorized action: Employee is outside your reporting hierarchy']);
            return;
        }
    } elseif ($scope['type'] === 'hr_executive') {
        if ($user_employee_id > 0 && (int)$timesheet['employee_id'] === $user_employee_id) {
            http_response_code(403);
            echo json_encode(['message' => 'Self-approval of timesheets is prohibited']);
            return;
        }
        $auth = authorizeHrExecutiveTargetEmployee($db, $user, (int)$timesheet['employee_id'], false);
        if (empty($auth['ok'])) {
            http_response_code(403);
            echo json_encode(['message' => $auth['message'] ?? 'Unauthorized action: Employee is outside your reporting hierarchy']);
            return;
        }
    } elseif (!$is_unrestricted && !$is_direct_manager) {
        http_response_code(403);
        echo json_encode(['message' => 'Unauthorized action: Only direct managers or administrators can approve timesheets']);
        return;
    }

    // Prohibit self-approval even if a manager
    if (!$is_unrestricted && $user_employee_id > 0 && (int)$timesheet['employee_id'] === $user_employee_id) {
        http_response_code(403);
        echo json_encode(['message' => 'Self-approval of timesheets is prohibited']);
        return;
    }

    // Atomic conditional update prevents race conditions between checking status and updating it
    $updateStmt = $db->prepare("UPDATE timesheets SET status = 'Approved', updated_at = NOW() WHERE id = ? AND status = 'Submitted'");
    $updateStmt->execute([$id]);

    if ($updateStmt->rowCount() === 0) {
        http_response_code(422);
        echo json_encode(['message' => 'Timesheet status was modified concurrently']);
        return;
    }

    echo json_encode(['message' => 'Approved successfully']);
});

Router::post('/api/timesheets/{id}/reject', function($id) {
    $user = Auth::user();
    $db = Database::getConnection();

    $stmt = $db->prepare("
        SELECT t.*, e.manager_id
        FROM timesheets t
        JOIN employees e ON t.employee_id = e.id
        WHERE t.id = ?
    ");
    $stmt->execute([$id]);
    $timesheet = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$timesheet) {
        http_response_code(404);
        echo json_encode(['message' => 'Timesheet not found']);
        return;
    }

    // Fix 2: Allow rejection only when current status is Submitted
    if ($timesheet['status'] !== 'Submitted') {
        http_response_code(422);
        echo json_encode(['message' => 'Only Submitted timesheets can be rejected']);
        return;
    }

    $scope = resolveTimesheetAccessScope($db, $user);
    $user_employee_id = $scope['caller_emp_id'];
    $is_unrestricted = ($scope['type'] === 'all');
    $is_direct_manager = ($scope['type'] === 'manager' && $user_employee_id > 0 && (int)$timesheet['manager_id'] === $user_employee_id);

    if ($scope['type'] === 'hr_admin') {
        if ($user_employee_id > 0 && (int)$timesheet['employee_id'] === $user_employee_id) {
            http_response_code(403);
            echo json_encode(['message' => 'Self-rejection of timesheets is prohibited']);
            return;
        }
        $auth = authorizeHrAdminTargetEmployee($db, $user, (int)$timesheet['employee_id'], false);
        if (empty($auth['ok'])) {
            http_response_code(403);
            echo json_encode(['message' => $auth['message'] ?? 'Unauthorized action: Employee is outside your reporting hierarchy']);
            return;
        }
    } elseif ($scope['type'] === 'hr_executive') {
        if ($user_employee_id > 0 && (int)$timesheet['employee_id'] === $user_employee_id) {
            http_response_code(403);
            echo json_encode(['message' => 'Self-rejection of timesheets is prohibited']);
            return;
        }
        $auth = authorizeHrExecutiveTargetEmployee($db, $user, (int)$timesheet['employee_id'], false);
        if (empty($auth['ok'])) {
            http_response_code(403);
            echo json_encode(['message' => $auth['message'] ?? 'Unauthorized action: Employee is outside your reporting hierarchy']);
            return;
        }
    } elseif (!$is_unrestricted && !$is_direct_manager) {
        http_response_code(403);
        echo json_encode(['message' => 'Unauthorized action: Only direct managers or administrators can reject timesheets']);
        return;
    }

    // Explicitly prohibit self-rejection
    if (!$is_unrestricted && $user_employee_id > 0 && (int)$timesheet['employee_id'] === $user_employee_id) {
        http_response_code(403);
        echo json_encode(['message' => 'Self-rejection of timesheets is prohibited']);
        return;
    }

    // Atomic conditional update prevents race conditions
    $updateStmt = $db->prepare("UPDATE timesheets SET status = 'Rejected', updated_at = NOW() WHERE id = ? AND status = 'Submitted'");
    $updateStmt->execute([$id]);

    if ($updateStmt->rowCount() === 0) {
        http_response_code(422);
        echo json_encode(['message' => 'Timesheet status was modified concurrently']);
        return;
    }

    echo json_encode(['message' => 'Rejected successfully']);
});

Router::delete('/api/timesheets/{id}', function($id) {
    $user = Auth::user();
    $db = Database::getConnection();

    $stmt = $db->prepare("SELECT * FROM timesheets WHERE id = ?");
    $stmt->execute([$id]);
    $timesheet = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$timesheet) {
        http_response_code(404);
        echo json_encode(['message' => 'Timesheet not found']);
        return;
    }

    $scope = resolveTimesheetAccessScope($db, $user);
    $is_admin = in_array($scope['type'], ['all', 'hr_admin', 'hr_executive'], true);
    $is_owner = ($scope['caller_emp_id'] > 0 && (int)$timesheet['employee_id'] === $scope['caller_emp_id']);

    if ($scope['type'] === 'hr_admin') {
        $auth = authorizeHrAdminTargetEmployee($db, $user, (int)$timesheet['employee_id'], true);
        if (empty($auth['ok'])) {
            http_response_code(403);
            echo json_encode(['message' => $auth['message'] ?? 'Unauthorized action']);
            return;
        }
    } elseif ($scope['type'] === 'hr_executive') {
        $auth = authorizeHrExecutiveTargetEmployee($db, $user, (int)$timesheet['employee_id'], true);
        if (empty($auth['ok'])) {
            http_response_code(403);
            echo json_encode(['message' => $auth['message'] ?? 'Unauthorized action']);
            return;
        }
    } elseif ($scope['type'] !== 'all' && !$is_owner) {
        http_response_code(403);
        echo json_encode(['message' => 'Unauthorized action']);
        return;
    }

    // Only Draft or Rejected timesheets can be deleted by regular employees
    if (!$is_admin && !in_array($timesheet['status'], ['Draft', 'Rejected'], true)) {
        http_response_code(422);
        echo json_encode(['message' => 'Cannot delete a timesheet that is Submitted or Approved']);
        return;
    }

    $db->prepare("DELETE FROM timesheets WHERE id = ?")->execute([$id]);
    http_response_code(204);
});
