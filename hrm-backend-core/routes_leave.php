<?php
if (!function_exists('getLoggedInEmployeeId')) {
    function getLoggedInEmployeeId($userId, $db) {
        $stmt = $db->prepare("SELECT id FROM employees WHERE user_id = :uid AND deleted_at IS NULL");
        $stmt->execute(['uid' => $userId]);
        $id = $stmt->fetchColumn();
        if ($id) return $id;
        $userStmt = $db->prepare("SELECT email FROM users WHERE id = :uid");
        $userStmt->execute(['uid' => $userId]);
        $email = $userStmt->fetchColumn();
        if ($email) {
            $empStmt = $db->prepare("SELECT id FROM employees WHERE email = :email AND deleted_at IS NULL");
            $empStmt->execute(['email' => $email]);
            $empId = $empStmt->fetchColumn();
            if ($empId) {
                $update = $db->prepare("UPDATE employees SET user_id = :uid WHERE id = :eid");
                $update->execute(['uid' => $userId, 'eid' => $empId]);
                return $empId;
            }
        }
        return false;
    }
}
// routes_leave.php

// ==========================================
// LEAVE TYPES CRUD
// ==========================================
Router::get('/api/leave-types', function() {
    Auth::authenticate();
    $db = Database::getConnection();
    
    $stmt = $db->query("SELECT * FROM leave_types ORDER BY id ASC");
    $types = $stmt->fetchAll(PDO::FETCH_ASSOC);
    
    // Convert boolean-like fields if needed
    foreach ($types as &$type) {
        $type['is_active'] = (bool)$type['is_active'];
        $type['is_unpaid'] = (bool)$type['is_unpaid'];
    }
    
    echo json_encode(['data' => $types]);
});

Router::post('/api/leave-types', function() {
    $caller = Auth::user();
    if (!function_exists('callerHasAnyRole') || !callerHasAnyRole($caller, ['Super Admin', 'HR Admin', 'HR Executive'])) {
        http_response_code(403);
        echo json_encode(['message' => 'Unauthorized: Only Super Admin, HR Admin, or HR Executive can create leave types.']);
        return;
    }
    global $input;
    $db = Database::getConnection();
    
    try {
        $stmt = $db->prepare("
            INSERT INTO leave_types (name, description, default_annual_allocation, is_active, is_unpaid, created_at, updated_at) 
            VALUES (:name, :description, :default_annual_allocation, :is_active, :is_unpaid, NOW(), NOW())
        ");
        $stmt->execute([
            'name' => $input['name'] ?? '',
            'description' => $input['description'] ?? '',
            'default_annual_allocation' => $input['default_annual_allocation'] ?? 0,
            'is_active' => isset($input['is_active']) ? (int)$input['is_active'] : 1,
            'is_unpaid' => isset($input['is_unpaid']) ? (int)$input['is_unpaid'] : 0,
        ]);
        $id = $db->lastInsertId();
        
        $newType = $db->query("SELECT * FROM leave_types WHERE id = $id")->fetch(PDO::FETCH_ASSOC);
        echo json_encode(['message' => 'Leave type created successfully', 'data' => $newType]);
    } catch (\PDOException $e) {
        http_response_code(400);
        echo json_encode(['message' => 'Error: ' . $e->getMessage()]);
    }
});

Router::put('/api/leave-types/{id}', function($id) {
    $caller = Auth::user();
    if (!function_exists('callerHasAnyRole') || !callerHasAnyRole($caller, ['Super Admin', 'HR Admin', 'HR Executive'])) {
        http_response_code(403);
        echo json_encode(['message' => 'Unauthorized: Only Super Admin, HR Admin, or HR Executive can update leave types.']);
        return;
    }
    global $input;
    $db = Database::getConnection();
    
    try {
        $stmt = $db->prepare("
            UPDATE leave_types 
            SET name = :name, description = :description, default_annual_allocation = :default_annual_allocation, 
                is_active = :is_active, is_unpaid = :is_unpaid, updated_at = NOW()
            WHERE id = :id
        ");
        $stmt->execute([
            'name' => $input['name'] ?? '',
            'description' => $input['description'] ?? '',
            'default_annual_allocation' => $input['default_annual_allocation'] ?? 0,
            'is_active' => isset($input['is_active']) ? (int)$input['is_active'] : 1,
            'is_unpaid' => isset($input['is_unpaid']) ? (int)$input['is_unpaid'] : 0,
            'id' => $id
        ]);
        
        $updatedType = $db->query("SELECT * FROM leave_types WHERE id = " . (int)$id)->fetch(PDO::FETCH_ASSOC);
        echo json_encode(['message' => 'Leave type updated successfully', 'data' => $updatedType]);
    } catch (\PDOException $e) {
        http_response_code(400);
        echo json_encode(['message' => 'Error: ' . $e->getMessage()]);
    }
});

Router::delete('/api/leave-types/{id}', function($id) {
    $caller = Auth::user();
    if (!function_exists('callerHasAnyRole') || !callerHasAnyRole($caller, ['Super Admin', 'HR Admin', 'HR Executive'])) {
        http_response_code(403);
        echo json_encode(['message' => 'Unauthorized: Only Super Admin, HR Admin, or HR Executive can delete leave types.']);
        return;
    }
    $db = Database::getConnection();
    
    try {
        $stmt = $db->prepare("DELETE FROM leave_types WHERE id = :id");
        $stmt->execute(['id' => $id]);
        echo json_encode(['message' => 'Leave type deleted successfully']);
    } catch (\PDOException $e) {
        http_response_code(400);
        echo json_encode(['message' => 'Cannot delete this leave type because it is in use.']);
    }
});

// ==========================================
// LEAVE BALANCES
// ==========================================
Router::get('/api/leave-balances', function() {
    $caller = Auth::user();
    $db = Database::getConnection();
    $userId = (int)$caller['user_id'];
    $roles = $caller['roles'] ?? [];

    $isUnrestrictedBalanceViewer = in_array('Super Admin', $roles, true);
    $isHrAdmin = !$isUnrestrictedBalanceViewer && in_array('HR Admin', $roles, true);
    $isHrExec = !$isUnrestrictedBalanceViewer && !$isHrAdmin && in_array('HR Executive', $roles, true);
    $isManager = !$isUnrestrictedBalanceViewer && !$isHrAdmin && !$isHrExec && in_array('Manager', $roles, true);
    $ownEmpId = !empty($caller['employee_id']) ? (int)$caller['employee_id'] : (int)getLoggedInEmployeeId($userId, $db);

    $requestedEmpId = (isset($_GET['employee_id']) && $_GET['employee_id'] !== '' && is_numeric($_GET['employee_id']))
        ? (int)$_GET['employee_id']
        : null;

    if ($isUnrestrictedBalanceViewer) {
        $employeeId = $requestedEmpId ?: $ownEmpId;
    } elseif ($isHrAdmin || $isHrExec || $isManager) {
        if ($requestedEmpId !== null && $requestedEmpId !== $ownEmpId) {
            if (!$ownEmpId) {
                http_response_code(403);
                echo json_encode(['message' => 'Unauthorized: You can only view leave balances for yourself or your reporting team.']);
                return;
            }
            $teamIds = function_exists('getEmployeeDescendantIds') ? array_map('intval', getEmployeeDescendantIds($db, $ownEmpId)) : [];
            if (!in_array($requestedEmpId, $teamIds, true)) {
                http_response_code(403);
                echo json_encode(['message' => 'Unauthorized: You can only view leave balances for yourself or your reporting team.']);
                return;
            }
            $employeeId = $requestedEmpId;
        } else {
            $employeeId = $ownEmpId;
        }
    } else {
        if ($requestedEmpId !== null && $requestedEmpId !== $ownEmpId) {
            http_response_code(403);
            echo json_encode(['message' => 'Unauthorized: You can only view your own leave balances.']);
            return;
        }
        $employeeId = $ownEmpId;
    }

    $year = $_GET['year'] ?? date('Y');

    if (!$employeeId) {
        echo json_encode(['data' => [], 'year' => (int)$year, 'has_allocations' => false]);
        return;
    }

    $stmt = $db->prepare("
        SELECT lb.*, lt.name as type_name, lt.is_unpaid
        FROM leave_balances lb
        JOIN leave_types lt ON lb.leave_type_id = lt.id
        WHERE lb.employee_id = :emp_id AND lb.year = :year
        ORDER BY lt.id ASC
    ");
    $stmt->execute(['emp_id' => $employeeId, 'year' => $year]);
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

    echo json_encode([
        'data' => $rows,
        'year' => (int)$year,
        'has_allocations' => count($rows) > 0,
    ]);
});

if (!function_exists('initializeAnnualLeaveBalances')) {
    /**
     * Idempotently initializes missing leave_balances rows for all eligible active employees
     * for a given target year using leave_types.default_annual_allocation.
     * Never overwrites existing records or copies balances from other years.
     */
    function initializeAnnualLeaveBalances(PDO $db, int $year): array {
        $empIds = $db->query("
            SELECT id
            FROM employees
            WHERE deleted_at IS NULL
              AND employment_status IN ('Active', 'Probation', 'On Leave')
            ORDER BY id ASC
        ")->fetchAll(PDO::FETCH_COLUMN);

        $leaveTypes = $db->query("
            SELECT id, default_annual_allocation
            FROM leave_types
            WHERE is_active = 1
            ORDER BY id ASC
        ")->fetchAll(PDO::FETCH_ASSOC);

        $insStmt = $db->prepare("
            INSERT IGNORE INTO leave_balances (
                employee_id, leave_type_id, year, allocated_days, used_days, remaining_days, created_at, updated_at
            ) VALUES (
                :emp_id, :type_id, :year, :allocated, 0.00, :remaining, NOW(), NOW()
            )
        ");

        $created = 0;
        $total = 0;
        foreach ($empIds as $eid) {
            foreach ($leaveTypes as $lt) {
                $total++;
                $alloc = number_format((float)$lt['default_annual_allocation'], 2, '.', '');
                $insStmt->execute([
                    'emp_id'    => (int)$eid,
                    'type_id'   => (int)$lt['id'],
                    'year'      => $year,
                    'allocated' => $alloc,
                    'remaining' => $alloc,
                ]);
                $created += $insStmt->rowCount();
            }
        }

        return [
            'year'               => $year,
            'eligible_employees' => count($empIds),
            'active_leave_types' => count($leaveTypes),
            'created'            => $created,
            'skipped'            => $total - $created,
        ];
    }
}

Router::post('/api/leave-balances/initialize', function() {
    $caller = Auth::user();
    $roles = $caller['roles'] ?? [];
    $isAllowed = in_array('Super Admin', $roles, true) || in_array('HR Admin', $roles, true);
    if (!$isAllowed) {
        http_response_code(403);
        echo json_encode(['message' => 'Unauthorized: Only Super Admin and HR Admin can initialize annual leave balances.']);
        return;
    }

    global $input;
    $rawYear = $input['year'] ?? date('Y');
    if (!is_numeric($rawYear) || (int)$rawYear < 2000 || (int)$rawYear > 2100) {
        http_response_code(422);
        echo json_encode(['message' => 'Invalid target year. Please provide a year between 2000 and 2100.']);
        return;
    }

    $db = Database::getConnection();
    $summary = initializeAnnualLeaveBalances($db, (int)$rawYear);

    echo json_encode([
        'message' => "Leave balances initialized for {$summary['year']}.",
        'data'    => $summary,
    ]);
});

Router::get('/api/leave-balances/adjustable-employees', function() {
    $caller = Auth::user();
    $roles = $caller['roles'] ?? [];
    $isAdmin = in_array('Super Admin', $roles, true);
    $isHierarchyScoped = !$isAdmin && (in_array('HR Admin', $roles, true) || in_array('HR Executive', $roles, true));

    if (!$isAdmin && !$isHierarchyScoped) {
        http_response_code(403);
        echo json_encode(['message' => 'Unauthorized: You do not have permission to adjust employee leave balances.']);
        return;
    }

    $db = Database::getConnection();

    if ($isAdmin) {
        $stmt = $db->query("
            SELECT id, employee_code, first_name, last_name, email, employment_status, manager_id
            FROM employees
            WHERE deleted_at IS NULL
            ORDER BY first_name ASC, last_name ASC
        ");
        echo json_encode(['data' => $stmt->fetchAll(PDO::FETCH_ASSOC)]);
        return;
    }

    // HR Executive: strictly scoped to direct and indirect reportees
    $userId = (int)($caller['user_id'] ?? $caller['id'] ?? 0);
    $callerEmpId = !empty($caller['employee_id']) ? (int)$caller['employee_id'] : getLoggedInEmployeeId($userId, $db);
    if (!$callerEmpId) {
        echo json_encode(['data' => []]);
        return;
    }

    $teamIds = function_exists('getEmployeeDescendantIds')
        ? getEmployeeDescendantIds($db, (int)$callerEmpId)
        : [];
    $teamIds = array_values(array_filter(array_map('intval', $teamIds), function ($id) use ($callerEmpId) {
        return $id !== (int)$callerEmpId;
    }));

    if (empty($teamIds)) {
        echo json_encode(['data' => []]);
        return;
    }

    $placeholders = implode(',', array_fill(0, count($teamIds), '?'));
    $stmt = $db->prepare("
        SELECT id, employee_code, first_name, last_name, email, employment_status, manager_id
        FROM employees
        WHERE deleted_at IS NULL AND id IN ($placeholders)
        ORDER BY first_name ASC, last_name ASC
    ");
    $stmt->execute($teamIds);
    echo json_encode(['data' => $stmt->fetchAll(PDO::FETCH_ASSOC)]);
});

Router::post('/api/employees/{employeeId}/leave-balances/adjust', function($employeeId) {
    $caller = Auth::user();
    $roles = $caller['roles'] ?? [];
    $isAdmin = in_array('Super Admin', $roles, true);
    $isHierarchyScoped = !$isAdmin && (in_array('HR Admin', $roles, true) || in_array('HR Executive', $roles, true));

    if (!$isAdmin && !$isHierarchyScoped) {
        http_response_code(403);
        echo json_encode(['message' => 'Unauthorized: You do not have permission to adjust employee leave balances.']);
        return;
    }

    global $input;
    $db = Database::getConnection();

    $targetEmpId = is_numeric($employeeId) ? (int)$employeeId : 0;
    if ($targetEmpId <= 0) {
        http_response_code(404);
        echo json_encode(['message' => 'Employee not found.']);
        return;
    }

    $empCheckStmt = $db->prepare("SELECT id FROM employees WHERE id = :id AND deleted_at IS NULL LIMIT 1");
    $empCheckStmt->execute(['id' => $targetEmpId]);
    if (!$empCheckStmt->fetchColumn()) {
        http_response_code(404);
        echo json_encode(['message' => 'Employee not found.']);
        return;
    }

    if (!$isAdmin) {
        $userId = (int)($caller['user_id'] ?? $caller['id'] ?? 0);
        $callerEmpId = !empty($caller['employee_id']) ? (int)$caller['employee_id'] : getLoggedInEmployeeId($userId, $db);
        if (!$callerEmpId || $targetEmpId === (int)$callerEmpId) {
            http_response_code(403);
            echo json_encode(['message' => 'Unauthorized: You cannot adjust your own leave balance.']);
            return;
        }

        $allowedIds = function_exists('getEmployeeDescendantIds')
            ? getEmployeeDescendantIds($db, (int)$callerEmpId)
            : [];
        $allowedIds = array_map('intval', $allowedIds);

        if (!in_array($targetEmpId, $allowedIds, true)) {
            http_response_code(403);
            echo json_encode(['message' => 'Unauthorized: You can only adjust leave balances for employees within your reporting hierarchy.']);
            return;
        }
    }

    $leaveTypeId = $input['leave_type_id'] ?? null;
    $allocatedDays = isset($input['allocated_days']) ? (float)$input['allocated_days'] : null;
    $usedDays = isset($input['used_days']) ? (float)$input['used_days'] : null;
    $year = $input['year'] ?? date('Y');
    
    if (!$leaveTypeId || $allocatedDays === null || $usedDays === null) {
        http_response_code(400);
        echo json_encode(['message' => 'Missing required fields']);
        return;
    }
    
    $remainingDays = $allocatedDays - $usedDays;
    
    $stmt = $db->prepare("
        INSERT INTO leave_balances (employee_id, leave_type_id, year, allocated_days, used_days, remaining_days, created_at, updated_at)
        VALUES (:emp_id, :type_id, :year, :allocated, :used, :remaining, NOW(), NOW())
        ON DUPLICATE KEY UPDATE 
            allocated_days = VALUES(allocated_days),
            used_days = VALUES(used_days),
            remaining_days = VALUES(remaining_days),
            updated_at = NOW()
    ");
    $stmt->execute([
        'emp_id' => $targetEmpId,
        'type_id' => $leaveTypeId,
        'year' => $year,
        'allocated' => $allocatedDays,
        'used' => $usedDays,
        'remaining' => $remainingDays
    ]);
    
    echo json_encode(['message' => 'Leave balance adjusted successfully']);
});

// ==========================================
// LEAVE REQUESTS & DYNAMIC APPROVAL HIERARCHY
// ==========================================

if (!function_exists('resolveLeaveApprovalChain')) {
    /**
     * Traverses employees.manager_id upward from $employeeId, stopping at the first HR Admin.
     * Detects missing reporting manager, missing HR Admin, unlinked user accounts,
     * circular relationships, and excessive depth.
     *
     * @return array{ok:bool, error?:string, chain?:array<int,array<string,mixed>>}
     */
    function resolveLeaveApprovalChain(PDO $db, int $employeeId, int $maxDepth = 20): array {
        $visited = [$employeeId => true];
        $chain = [];
        $currId = $employeeId;

        $empStmt = $db->prepare("
            SELECT e.id, e.first_name, e.last_name, e.manager_id, e.user_id, e.deleted_at
            FROM employees e
            WHERE e.id = :id
            LIMIT 1
        ");
        $roleStmt = $db->prepare("
            SELECT r.name
            FROM roles r
            JOIN model_has_roles mhr ON mhr.role_id = r.id
            WHERE mhr.model_id = :uid
              AND mhr.model_type = 'App\\\\Models\\\\User'
        ");

        for ($depth = 0; $depth < $maxDepth; $depth++) {
            $empStmt->execute(['id' => $currId]);
            $curr = $empStmt->fetch(PDO::FETCH_ASSOC);
            if (!$curr || !empty($curr['deleted_at'])) {
                return ['ok' => false, 'error' => 'Employee record is missing or inactive in the reporting hierarchy.'];
            }

            if (empty($curr['manager_id'])) {
                if (empty($chain)) {
                    return ['ok' => false, 'error' => 'No reporting manager is assigned to your employee profile. Please contact HR.'];
                }
                return ['ok' => false, 'error' => 'Your reporting hierarchy does not reach an HR Admin for final approval. Please contact HR.'];
            }

            $nextId = (int)$curr['manager_id'];
            if (isset($visited[$nextId])) {
                return ['ok' => false, 'error' => 'Circular reporting hierarchy detected. Please contact HR to correct the reporting structure.'];
            }
            $visited[$nextId] = true;

            $empStmt->execute(['id' => $nextId]);
            $nextEmp = $empStmt->fetch(PDO::FETCH_ASSOC);
            if (!$nextEmp || !empty($nextEmp['deleted_at'])) {
                return ['ok' => false, 'error' => 'An assigned reporting manager in your approval chain is inactive or missing.'];
            }
            if (empty($nextEmp['user_id'])) {
                return ['ok' => false, 'error' => 'A reporting manager in your approval chain does not have an active user account.'];
            }

            $roleStmt->execute(['uid' => (int)$nextEmp['user_id']]);
            $nextRoles = $roleStmt->fetchAll(PDO::FETCH_COLUMN) ?: [];
            $isHrAdmin = in_array('HR Admin', $nextRoles, true);
            $isSuperAdmin = in_array('Super Admin', $nextRoles, true);

            // Super Admin is not a mandatory approval stage; stopping at Super Admin without HR Admin means missing HR Admin
            if ($isSuperAdmin && !$isHrAdmin) {
                return ['ok' => false, 'error' => 'Your reporting hierarchy reached Super Admin without an HR Admin for final approval. Please contact HR.'];
            }

            $chain[] = [
                'id'          => (int)$nextEmp['id'],
                'user_id'     => (int)$nextEmp['user_id'],
                'name'        => trim($nextEmp['first_name'] . ' ' . $nextEmp['last_name']),
                'roles'       => $nextRoles,
                'is_hr_admin' => $isHrAdmin,
            ];

            if ($isHrAdmin) {
                return ['ok' => true, 'chain' => $chain];
            }

            $currId = $nextId;
        }

        return ['ok' => false, 'error' => 'Reporting hierarchy exceeds maximum supported depth without reaching an HR Admin.'];
    }
}

Router::get('/api/leave-requests', function() {
    $caller = Auth::user();
    $db = Database::getConnection();
    $userId = (int)$caller['user_id'];
    $roles = $caller['roles'] ?? [];

    $isSuperAdmin = in_array('Super Admin', $roles, true);
    $isHrAdmin = !$isSuperAdmin && in_array('HR Admin', $roles, true);
    $isHrExec = !$isSuperAdmin && !$isHrAdmin && in_array('HR Executive', $roles, true);
    $isManager = !$isSuperAdmin && !$isHrAdmin && !$isHrExec && in_array('Manager', $roles, true);
    $empId = !empty($caller['employee_id']) ? (int)$caller['employee_id'] : (int)getLoggedInEmployeeId($userId, $db);

    $explicitScope = $_GET['scope'] ?? null;

    $query = "
        SELECT lr.*, 
               e.first_name, e.last_name, e.employee_code,
               lt.name as leave_type_name,
               CONCAT(app_emp.first_name, ' ', app_emp.last_name) AS assigned_approver_name
        FROM leave_requests lr
        JOIN employees e ON lr.employee_id = e.id
        JOIN leave_types lt ON lr.leave_type_id = lt.id
        LEFT JOIN employees app_emp ON lr.manager_id = app_emp.id
        WHERE 1=1
    ";

    $params = [];

    if ($isSuperAdmin) {
        if ($explicitScope === 'mine') {
            if (!$empId) {
                echo json_encode(['data' => [], 'current_page' => 1, 'last_page' => 1, 'total' => 0]);
                return;
            }
            $query .= " AND lr.employee_id = ?";
            $params[] = $empId;
        }
    } elseif ($isHrAdmin) {
        if ($explicitScope === 'mine') {
            if (!$empId) {
                echo json_encode(['data' => [], 'current_page' => 1, 'last_page' => 1, 'total' => 0]);
                return;
            }
            $query .= " AND lr.employee_id = ?";
            $params[] = $empId;
        } else {
            // HR Admin sees only requests in their reporting hierarchy (or directly assigned to them)
            $teamIds = ($empId && function_exists('getEmployeeDescendantIds'))
                ? getEmployeeDescendantIds($db, $empId)
                : [];
            if ($explicitScope === 'all' || $explicitScope === 'team') {
                if (empty($teamIds) && !$empId) {
                    echo json_encode(['data' => [], 'current_page' => 1, 'last_page' => 1, 'total' => 0]);
                    return;
                }
                $clauses = [];
                if (!empty($teamIds)) {
                    $placeholders = implode(',', array_fill(0, count($teamIds), '?'));
                    $clauses[] = "lr.employee_id IN ($placeholders)";
                    foreach ($teamIds as $tid) {
                        $params[] = (int)$tid;
                    }
                }
                if ($empId) {
                    $clauses[] = "lr.manager_id = ?";
                    $params[] = $empId;
                }
                $query .= " AND (" . implode(' OR ', $clauses) . ")";
            } else {
                $allowedIds = array_values(array_unique(array_merge($empId ? [$empId] : [], $teamIds)));
                if (empty($allowedIds)) {
                    echo json_encode(['data' => [], 'current_page' => 1, 'last_page' => 1, 'total' => 0]);
                    return;
                }
                $placeholders = implode(',', array_fill(0, count($allowedIds), '?'));
                $query .= " AND lr.employee_id IN ($placeholders)";
                foreach ($allowedIds as $aid) {
                    $params[] = (int)$aid;
                }
            }
        }
    } elseif ($isHrExec || $isManager) {
        if ($explicitScope === 'mine') {
            if (!$empId) {
                echo json_encode(['data' => [], 'current_page' => 1, 'last_page' => 1, 'total' => 0]);
                return;
            }
            $query .= " AND lr.employee_id = ?";
            $params[] = $empId;
        } elseif ($explicitScope === 'all' || $explicitScope === 'team') {
            // Managers & HR Executives see only requests currently assigned to them in approval queue
            if (!$empId) {
                echo json_encode(['data' => [], 'current_page' => 1, 'last_page' => 1, 'total' => 0]);
                return;
            }
            $query .= " AND lr.manager_id = ? AND lr.status IN ('Pending', 'Manager Approved')";
            $params[] = $empId;
        } else {
            if (!$empId) {
                echo json_encode(['data' => [], 'current_page' => 1, 'last_page' => 1, 'total' => 0]);
                return;
            }
            $query .= " AND (lr.employee_id = ? OR (lr.manager_id = ? AND lr.status IN ('Pending', 'Manager Approved')))";
            $params[] = $empId;
            $params[] = $empId;
        }
    } else {
        // Employee, Finance/Payroll Admin, and other non-approver roles
        if ($explicitScope === 'all' || $explicitScope === 'team') {
            http_response_code(403);
            echo json_encode(['message' => 'Unauthorized: You do not have permission to view other employees\' leave requests.']);
            return;
        }
        if (!$empId) {
            echo json_encode(['data' => [], 'current_page' => 1, 'last_page' => 1, 'total' => 0]);
            return;
        }
        $query .= " AND lr.employee_id = ?";
        $params[] = $empId;
    }

    if (!empty($_GET['status'])) {
        $query .= " AND lr.status = ?";
        $params[] = $_GET['status'];
    }

    $query .= " ORDER BY lr.created_at DESC";

    $stmt = $db->prepare($query);
    $stmt->execute($params);
    $results = $stmt->fetchAll(PDO::FETCH_ASSOC);

    // Enrich rows with assigned-approver / final-stage metadata for UI
    $hrAdminRoleStmt = $db->prepare("
        SELECT 1
        FROM employees e
        JOIN model_has_roles mhr ON mhr.model_id = e.user_id AND mhr.model_type = 'App\\\\Models\\\\User'
        JOIN roles r ON r.id = mhr.role_id
        WHERE e.id = ? AND r.name = 'HR Admin'
        LIMIT 1
    ");
    $hrAdminCache = [];
    foreach ($results as &$row) {
        $assignedId = !empty($row['manager_id']) ? (int)$row['manager_id'] : null;
        $isFinalStage = false;
        if ($assignedId !== null) {
            if (!array_key_exists($assignedId, $hrAdminCache)) {
                $hrAdminRoleStmt->execute([$assignedId]);
                $hrAdminCache[$assignedId] = (bool)$hrAdminRoleStmt->fetchColumn();
            }
            $isFinalStage = $hrAdminCache[$assignedId];
        }
        $row['is_current_approver'] = ($empId && $assignedId !== null && $assignedId === $empId && in_array($row['status'], ['Pending', 'Manager Approved'], true));
        $row['is_final_stage'] = $isFinalStage;
    }
    unset($row);

    // Add pagination wrapper for frontend table standard
    echo json_encode([
        'data' => $results,
        'current_page' => 1,
        'last_page' => 1,
        'total' => count($results)
    ]);
});

Router::get('/api/leave-requests/{id}', function($id) {
    $caller = Auth::user();
    $db = Database::getConnection();
    $userId = (int)$caller['user_id'];
    $roles = $caller['roles'] ?? [];

    $isSuperAdmin = in_array('Super Admin', $roles, true);
    $isHrAdmin = !$isSuperAdmin && in_array('HR Admin', $roles, true);
    $isHrExec = !$isSuperAdmin && !$isHrAdmin && in_array('HR Executive', $roles, true);
    $isManager = !$isSuperAdmin && !$isHrAdmin && !$isHrExec && in_array('Manager', $roles, true);
    $empId = !empty($caller['employee_id']) ? (int)$caller['employee_id'] : (int)getLoggedInEmployeeId($userId, $db);

    $stmt = $db->prepare("
        SELECT lr.*, 
               e.first_name, e.last_name, e.employee_code, e.department_id, e.designation_id,
               lt.name as leave_type_name
        FROM leave_requests lr
        JOIN employees e ON lr.employee_id = e.id
        JOIN leave_types lt ON lr.leave_type_id = lt.id
        WHERE lr.id = :id
    ");
    $stmt->execute(['id' => $id]);
    $request = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$request) {
        http_response_code(404);
        echo json_encode(['message' => 'Request not found']);
        return;
    }

    $targetEmpId = (int)$request['employee_id'];
    $assignedId = !empty($request['manager_id']) ? (int)$request['manager_id'] : null;
    $authorized = false;
    if ($isSuperAdmin) {
        $authorized = true;
    } elseif ($isHrAdmin) {
        if ($empId && ($targetEmpId === $empId || $assignedId === $empId)) {
            $authorized = true;
        } elseif ($empId && function_exists('getEmployeeDescendantIds')) {
            $authorized = in_array($targetEmpId, getEmployeeDescendantIds($db, $empId), true);
        }
    } elseif ($isHrExec || $isManager) {
        if ($empId && ($targetEmpId === $empId || $assignedId === $empId)) {
            $authorized = true;
        }
    } else {
        $authorized = ($empId && $targetEmpId === $empId);
    }

    if (!$authorized) {
        http_response_code(403);
        echo json_encode(['message' => 'Unauthorized: You do not have permission to view this leave request.']);
        return;
    }

    echo json_encode(['data' => $request]);
});

Router::post('/api/leave-requests', function() {
    $userId = Auth::authenticate();
    global $input;
    $db = Database::getConnection();
    
    $empId = getLoggedInEmployeeId($userId, $db);
    if (!$empId) {
        http_response_code(404);
        echo json_encode(['message' => 'Employee profile not found']);
        return;
    }
    
    // Validate required dates and date order before calculating duration or inserting
    $leaveTypeId = $input['leave_type_id'] ?? null;
    $fromDateStr = trim((string)($input['from_date'] ?? ''));
    $toDateStr = trim((string)($input['to_date'] ?? ''));

    if ($fromDateStr === '' || $toDateStr === '') {
        http_response_code(422);
        echo json_encode(['message' => 'Both From Date and To Date are required.']);
        return;
    }

    try {
        $from = new DateTime($fromDateStr);
        $to = new DateTime($toDateStr);
    } catch (\Throwable $e) {
        http_response_code(422);
        echo json_encode(['message' => 'Invalid leave date format provided.']);
        return;
    }

    if ($to < $from) {
        http_response_code(422);
        echo json_encode(['message' => 'Invalid leave date range: To Date cannot be earlier than From Date.']);
        return;
    }

    $year = $from->format('Y');
    $toYear = $to->format('Y');
    if ($year !== $toYear) {
        http_response_code(422);
        echo json_encode(['message' => 'Leave requests cannot span multiple calendar years. Please submit separate requests for each calendar year.']);
        return;
    }

    $isHalfDay = !empty($input['is_half_day']) ? 1 : 0;
    $halfDaySession = null;
    if ($isHalfDay === 1) {
        if ($input['from_date'] !== $input['to_date']) {
            http_response_code(422);
            echo json_encode(['message' => 'Half-day leave can only be applied for a single date.']);
            return;
        }
        $rawSession = trim((string)($input['half_day_session'] ?? 'First Half'));
        if (!in_array($rawSession, ['First Half', 'Second Half'], true)) {
            http_response_code(422);
            echo json_encode(['message' => 'half_day_session must be First Half or Second Half.']);
            return;
        }
        $halfDaySession = $rawSession;
        $days = 0.5;
    } else {
        // Calculate number of days if not provided
        $days = (float)($input['number_of_days'] ?? 0);
        if ($days <= 0) {
            $diff = $from->diff($to);
            $days = (float)($diff->days + 1); // Inclusive
        }
    }

    
    if (!$leaveTypeId || $days <= 0) {
        http_response_code(400);
        echo json_encode(['message' => 'Invalid leave type or duration']);
        return;
    }
    
    // Check balance if not unpaid
    $typeStmt = $db->prepare("SELECT is_unpaid FROM leave_types WHERE id = ?");
    $typeStmt->execute([$leaveTypeId]);
    $isUnpaid = $typeStmt->fetchColumn();
    
    if (!$isUnpaid) {
        $balStmt = $db->prepare("SELECT remaining_days FROM leave_balances WHERE employee_id = ? AND leave_type_id = ? AND year = ?");
        $balStmt->execute([$empId, $leaveTypeId, $year]);
        $rawRemaining = $balStmt->fetchColumn();
        if ($rawRemaining === false) {
            http_response_code(422);
            echo json_encode(['message' => "Leave allocations for {$year} have not been configured yet. Please contact HR."]);
            return;
        }
        $remaining = (float)$rawRemaining;
        
        if ($remaining < $days) {
            http_response_code(400);
            echo json_encode(['message' => 'Insufficient leave balance']);
            return;
        }
    }
    
    // Resolve and validate reporting hierarchy before inserting
    $chainRes = resolveLeaveApprovalChain($db, (int)$empId);
    if (!$chainRes['ok']) {
        http_response_code(422);
        echo json_encode(['message' => $chainRes['error']]);
        return;
    }
    $firstApprover = $chainRes['chain'][0];

    // Insert request assigned to the immediate Reporting Manager
    $stmt = $db->prepare("
        INSERT INTO leave_requests (
            employee_id, leave_type_id, from_date, to_date, number_of_days, is_half_day, half_day_session, reason, status, manager_id, created_at, updated_at
        ) VALUES (
            :emp_id, :type_id, :from, :to, :days, :is_half_day, :half_day_session, :reason, 'Pending', :manager_id, NOW(), NOW()
        )
    ");
    $stmt->execute([
        'emp_id' => $empId,
        'type_id' => $leaveTypeId,
        'from' => $input['from_date'],
        'to' => $input['to_date'],
        'days' => $days,
        'is_half_day' => $isHalfDay,
        'half_day_session' => $halfDaySession,
        'reason' => $input['reason'] ?? '',
        'manager_id' => $firstApprover['id'],
    ]);
    $leaveReqId = (int)$db->lastInsertId();

    if (function_exists('getNotificationEmployeeUserInfo')) {
        $empInfo = getNotificationEmployeeUserInfo($db, (int)$empId);
        $empName = $empInfo ? trim($empInfo['first_name'] . ' ' . $empInfo['last_name']) : 'An employee';
        $rangeText = $input['from_date'] . ' to ' . $input['to_date'];

        if (function_exists('createUserNotification') && !empty($firstApprover['user_id'])) {
            createUserNotification(
                $db,
                (int)$firstApprover['user_id'],
                'leave_request_submitted',
                'New Leave Request',
                "{$empName} submitted a leave request ({$rangeText}).",
                '/leave',
                ['leave_request_id' => $leaveReqId]
            );
        }
        if (function_exists('notifyUsersByRoles')) {
            $excludeIds = array_filter([
                $empInfo && !empty($empInfo['user_id']) ? (int)$empInfo['user_id'] : null,
                !empty($firstApprover['user_id']) ? (int)$firstApprover['user_id'] : null,
            ]);
            notifyUsersByRoles(
                $db,
                ['Super Admin'],
                'leave_request_submitted_oversight',
                'New Leave Request',
                "{$empName} submitted a leave request ({$rangeText}) awaiting {$firstApprover['name']}.",
                '/leave',
                $excludeIds,
                ['leave_request_id' => $leaveReqId]
            );
        }
    }
    
    echo json_encode(['message' => 'Leave request submitted successfully', 'id' => $leaveReqId]);
});

Router::post('/api/leave-requests/{id}/manager-approve', function($id) {
    $caller = Auth::user();
    global $input;
    $db = Database::getConnection();

    $roles = $caller['roles'] ?? [];
    $isSuperAdmin = in_array('Super Admin', $roles, true);
    $callerEmpId = !empty($caller['employee_id']) ? (int)$caller['employee_id'] : (int)getLoggedInEmployeeId((int)$caller['user_id'], $db);

    $reqStmt = $db->prepare("SELECT * FROM leave_requests WHERE id = ? LIMIT 1");
    $reqStmt->execute([$id]);
    $request = $reqStmt->fetch(PDO::FETCH_ASSOC);
    if (!$request) {
        http_response_code(404);
        echo json_encode(['message' => 'Leave request not found']);
        return;
    }

    if (!in_array($request['status'], ['Pending', 'Manager Approved'], true)) {
        http_response_code(409);
        echo json_encode(['message' => "Leave request cannot be approved from status '{$request['status']}'"]);
        return;
    }

    if ($callerEmpId && (int)$request['employee_id'] === $callerEmpId) {
        http_response_code(403);
        echo json_encode(['message' => 'Forbidden: Employees cannot approve their own leave requests.']);
        return;
    }

    $chainRes = resolveLeaveApprovalChain($db, (int)$request['employee_id']);
    if (!$chainRes['ok']) {
        http_response_code(422);
        echo json_encode(['message' => $chainRes['error']]);
        return;
    }
    $chain = $chainRes['chain'];
    $assignedId = !empty($request['manager_id']) ? (int)$request['manager_id'] : (int)$chain[0]['id'];

    $currentIdx = null;
    foreach ($chain as $idx => $node) {
        if ((int)$node['id'] === $assignedId) {
            $currentIdx = $idx;
            break;
        }
    }
    if ($currentIdx === null) {
        http_response_code(422);
        echo json_encode(['message' => 'Assigned approver is no longer in the employee reporting hierarchy.']);
        return;
    }

    if (!$isSuperAdmin && (!$callerEmpId || $callerEmpId !== $assignedId)) {
        http_response_code(403);
        echo json_encode(['message' => 'Forbidden: Only the currently assigned reporting approver can approve this request.']);
        return;
    }

    if ($currentIdx >= count($chain) - 1) {
        http_response_code(400);
        echo json_encode(['message' => 'This request is at the final HR Admin stage and requires final approval.']);
        return;
    }

    $currentApprover = $chain[$currentIdx];
    $nextApprover = $chain[$currentIdx + 1];
    $remarks = $input['manager_remarks'] ?? ($input['remarks'] ?? null);

    $stmt = $db->prepare("
        UPDATE leave_requests
        SET status = 'Manager Approved',
            manager_id = :next_manager_id,
            reviewed_by = :reviewed_by,
            manager_remarks = :remarks,
            updated_at = NOW()
        WHERE id = :id AND status IN ('Pending', 'Manager Approved')
    ");
    $stmt->execute([
        'next_manager_id' => $nextApprover['id'],
        'reviewed_by' => (int)$caller['user_id'],
        'remarks' => $remarks,
        'id' => $id,
    ]);

    if (function_exists('getNotificationEmployeeUserInfo')) {
        $empInfo = getNotificationEmployeeUserInfo($db, (int)$request['employee_id']);
        $empName = $empInfo ? trim($empInfo['first_name'] . ' ' . $empInfo['last_name']) : 'An employee';
        $rangeText = $request['from_date'] . ' to ' . $request['to_date'];

        if (function_exists('createUserNotification') && !empty($nextApprover['user_id'])) {
            createUserNotification(
                $db,
                (int)$nextApprover['user_id'],
                'leave_manager_approved',
                'Leave Request Pending Your Approval',
                "{$currentApprover['name']} approved {$empName}'s leave request ({$rangeText}).",
                '/leave',
                ['leave_request_id' => (int)$id]
            );
        }
        if ($empInfo && !empty($empInfo['user_id']) && function_exists('createUserNotification')) {
            createUserNotification(
                $db,
                (int)$empInfo['user_id'],
                'leave_manager_approved_employee',
                'Leave Approved by ' . $currentApprover['name'],
                "Your leave request ({$rangeText}) was approved by {$currentApprover['name']} and forwarded to {$nextApprover['name']}.",
                '/leave',
                ['leave_request_id' => (int)$id]
            );
        }
    }
    
    echo json_encode([
        'message' => 'Request approved and forwarded to ' . $nextApprover['name'],
        'next_approver' => $nextApprover['name'],
    ]);
});

Router::post('/api/leave-requests/{id}/hr-approve', function($id) {
    $caller = Auth::user();
    global $input;
    $db = Database::getConnection();

    $roles = $caller['roles'] ?? [];
    $isSuperAdmin = in_array('Super Admin', $roles, true);
    $isHrAdmin = in_array('HR Admin', $roles, true);
    $callerEmpId = !empty($caller['employee_id']) ? (int)$caller['employee_id'] : (int)getLoggedInEmployeeId((int)$caller['user_id'], $db);

    if (!$isSuperAdmin && !$isHrAdmin) {
        http_response_code(403);
        echo json_encode(['message' => 'Forbidden: Only the assigned HR Admin or Super Admin can perform final approval.']);
        return;
    }

    $db->beginTransaction();
    try {
        $reqStmt = $db->prepare("SELECT * FROM leave_requests WHERE id = ? FOR UPDATE");
        $reqStmt->execute([$id]);
        $request = $reqStmt->fetch(PDO::FETCH_ASSOC);
        
        if (!$request) {
            $db->rollBack();
            http_response_code(404);
            echo json_encode(['message' => 'Request not found']);
            return;
        }

        if (!in_array($request['status'], ['Pending', 'Manager Approved'], true)) {
            $db->rollBack();
            http_response_code(409);
            echo json_encode(['message' => "Request cannot be approved from status '{$request['status']}'"]);
            return;
        }

        if ($callerEmpId && (int)$request['employee_id'] === $callerEmpId) {
            $db->rollBack();
            http_response_code(403);
            echo json_encode(['message' => 'Forbidden: Employees cannot approve their own leave requests.']);
            return;
        }

        if (!$isSuperAdmin) {
            $chainRes = resolveLeaveApprovalChain($db, (int)$request['employee_id']);
            if (!$chainRes['ok']) {
                $db->rollBack();
                http_response_code(422);
                echo json_encode(['message' => $chainRes['error']]);
                return;
            }
            $chain = $chainRes['chain'];
            $finalHrAdmin = end($chain);
            $assignedId = !empty($request['manager_id']) ? (int)$request['manager_id'] : (int)$chain[0]['id'];

            if (!$callerEmpId || $callerEmpId !== (int)$finalHrAdmin['id'] || $assignedId !== (int)$finalHrAdmin['id']) {
                $db->rollBack();
                http_response_code(403);
                echo json_encode(['message' => 'Forbidden: This leave request is not currently assigned to you for final HR Admin approval.']);
                return;
            }
        }
        
        // Check if unpaid
        $typeStmt = $db->prepare("SELECT is_unpaid FROM leave_types WHERE id = ?");
        $typeStmt->execute([$request['leave_type_id']]);
        $isUnpaid = $typeStmt->fetchColumn();
        
        // Deduct balance exactly once on final approval
        if (!$isUnpaid) {
            $year = date('Y', strtotime($request['from_date']));
            $balStmt = $db->prepare("
                UPDATE leave_balances 
                SET used_days = used_days + :days,
                    remaining_days = remaining_days - :days
                WHERE employee_id = :emp_id AND leave_type_id = :type_id AND year = :year
            ");
            $balStmt->execute([
                'days' => $request['number_of_days'],
                'emp_id' => $request['employee_id'],
                'type_id' => $request['leave_type_id'],
                'year' => $year
            ]);
        }
        
        $hrRemarks = $input['hr_remarks'] ?? ($input['remarks'] ?? null);
        $stmt = $db->prepare("
            UPDATE leave_requests
            SET status = 'Approved',
                manager_id = NULL,
                reviewed_by = :reviewed_by,
                hr_remarks = :remarks,
                updated_at = NOW()
            WHERE id = :id
        ");
        $stmt->execute([
            'reviewed_by' => (int)$caller['user_id'],
            'remarks' => $hrRemarks,
            'id' => $id
        ]);
        
        $db->commit();

        if (function_exists('getNotificationEmployeeUserInfo') && function_exists('createUserNotification')) {
            $empInfo = getNotificationEmployeeUserInfo($db, (int)$request['employee_id']);
            if ($empInfo && !empty($empInfo['user_id'])) {
                $rangeText = $request['from_date'] . ' to ' . $request['to_date'];
                createUserNotification(
                    $db,
                    (int)$empInfo['user_id'],
                    'leave_approved',
                    'Leave Request Approved',
                    "Your leave request ({$rangeText}) has been approved.",
                    '/leave',
                    ['leave_request_id' => (int)$id]
                );
            }
        }

        echo json_encode(['message' => 'Request approved by HR']);
    } catch (\Exception $e) {
        if ($db->inTransaction()) {
            $db->rollBack();
        }
        http_response_code(400);
        echo json_encode(['message' => $e->getMessage()]);
    }
});

Router::post('/api/leave-requests/{id}/reject', function($id) {
    $caller = Auth::user();
    global $input;
    $db = Database::getConnection();

    $roles = $caller['roles'] ?? [];
    $isSuperAdmin = in_array('Super Admin', $roles, true);
    $callerEmpId = !empty($caller['employee_id']) ? (int)$caller['employee_id'] : (int)getLoggedInEmployeeId((int)$caller['user_id'], $db);

    $lrStmt = $db->prepare("SELECT * FROM leave_requests WHERE id = ? LIMIT 1");
    $lrStmt->execute([$id]);
    $lr = $lrStmt->fetch(PDO::FETCH_ASSOC);
    if (!$lr) {
        http_response_code(404);
        echo json_encode(['message' => 'Leave request not found']);
        return;
    }

    if (!in_array($lr['status'], ['Pending', 'Manager Approved'], true)) {
        http_response_code(409);
        echo json_encode(['message' => "Leave request cannot be rejected from status '{$lr['status']}'"]);
        return;
    }

    if ($callerEmpId && (int)$lr['employee_id'] === $callerEmpId) {
        http_response_code(403);
        echo json_encode(['message' => 'Forbidden: Employees cannot reject their own leave requests.']);
        return;
    }

    if (!$isSuperAdmin) {
        $assignedId = !empty($lr['manager_id']) ? (int)$lr['manager_id'] : null;
        if ($assignedId === null) {
            $chainRes = resolveLeaveApprovalChain($db, (int)$lr['employee_id']);
            if ($chainRes['ok']) {
                $assignedId = (int)$chainRes['chain'][0]['id'];
            }
        }
        if (!$callerEmpId || $assignedId === null || $callerEmpId !== $assignedId) {
            http_response_code(403);
            echo json_encode(['message' => 'Forbidden: Only the currently assigned approver can reject this leave request.']);
            return;
        }
    }

    $remarks = $input['remarks'] ?? null;
    $stmt = $db->prepare("
        UPDATE leave_requests
        SET status = 'Rejected',
            manager_id = NULL,
            reviewed_by = :reviewed_by,
            hr_remarks = :remarks,
            manager_remarks = :mgr_remarks,
            updated_at = NOW()
        WHERE id = :id
    ");
    $stmt->execute([
        'reviewed_by' => (int)$caller['user_id'],
        'remarks' => $remarks,
        'mgr_remarks' => $remarks,
        'id' => $id
    ]);

    if (function_exists('getNotificationEmployeeUserInfo') && function_exists('createUserNotification')) {
        $empInfo = getNotificationEmployeeUserInfo($db, (int)$lr['employee_id']);
        if ($empInfo && !empty($empInfo['user_id'])) {
            $rangeText = $lr['from_date'] . ' to ' . $lr['to_date'];
            createUserNotification(
                $db,
                (int)$empInfo['user_id'],
                'leave_rejected',
                'Leave Request Rejected',
                "Your leave request ({$rangeText}) has been rejected.",
                '/leave',
                ['leave_request_id' => (int)$id]
            );
        }
    }
    
    echo json_encode(['message' => 'Request rejected']);
});

Router::post('/api/leave-requests/{id}/cancel', function($id) {
    $caller = Auth::user();
    $db = Database::getConnection();

    $roles = $caller['roles'] ?? [];
    $isSuperAdmin = in_array('Super Admin', $roles, true);
    $callerEmpId = !empty($caller['employee_id']) ? (int)$caller['employee_id'] : (int)getLoggedInEmployeeId((int)$caller['user_id'], $db);

    $lrStmt = $db->prepare("SELECT * FROM leave_requests WHERE id = ? LIMIT 1");
    $lrStmt->execute([$id]);
    $lr = $lrStmt->fetch(PDO::FETCH_ASSOC);
    if (!$lr) {
        http_response_code(404);
        echo json_encode(['message' => 'Leave request not found']);
        return;
    }

    if (!$isSuperAdmin && (!$callerEmpId || (int)$lr['employee_id'] !== $callerEmpId)) {
        http_response_code(403);
        echo json_encode(['message' => 'Forbidden: You can only cancel your own leave requests.']);
        return;
    }

    $stmt = $db->prepare("UPDATE leave_requests SET status = 'Cancelled', manager_id = NULL, updated_at = NOW() WHERE id = :id AND status = 'Pending'");
    $stmt->execute(['id' => $id]);

    if ($stmt->rowCount() > 0 && function_exists('getNotificationEmployeeUserInfo')) {
        $empInfo = getNotificationEmployeeUserInfo($db, (int)$lr['employee_id']);
        $empName = $empInfo ? trim($empInfo['first_name'] . ' ' . $empInfo['last_name']) : 'An employee';
        $rangeText = $lr['from_date'] . ' to ' . $lr['to_date'];

        $recipientUserId = 0;
        if (function_exists('resolveLeaveApprovalChain')) {
            $chainRes = resolveLeaveApprovalChain($db, (int)$lr['employee_id']);
            if (!empty($chainRes['ok']) && !empty($chainRes['chain'][0]['user_id'])) {
                $recipientUserId = (int)$chainRes['chain'][0]['user_id'];
            }
        }
        if ($recipientUserId <= 0 && $empInfo && !empty($empInfo['manager_id'])) {
            $mgrInfo = getNotificationEmployeeUserInfo($db, (int)$empInfo['manager_id']);
            if ($mgrInfo && !empty($mgrInfo['user_id'])) {
                $recipientUserId = (int)$mgrInfo['user_id'];
            }
        }

        $notifiedManager = false;
        if ($recipientUserId > 0 && function_exists('createUserNotification')) {
            $notifiedManager = createUserNotification(
                $db,
                $recipientUserId,
                'leave_cancelled',
                'Leave Request Cancelled',
                "{$empName} cancelled their leave request ({$rangeText}).",
                '/leave',
                ['leave_request_id' => (int)$id]
            );
        }
        if (!$notifiedManager && function_exists('notifyUsersByRoles')) {
            notifyUsersByRoles(
                $db,
                ['Super Admin'],
                'leave_cancelled',
                'Leave Request Cancelled',
                "{$empName} cancelled their leave request ({$rangeText}).",
                '/leave',
                [(int)$caller['user_id']],
                ['leave_request_id' => (int)$id]
            );
        }
    }
    
    echo json_encode(['message' => 'Request cancelled']);
});
