<?php
require_once __DIR__ . '/core/Router.php';
require_once __DIR__ . '/core/Database.php';
require_once __DIR__ . '/core/Auth.php';

// ==========================================
// REPORTING HIERARCHY & ORGANIZATION HELPERS
// ==========================================

/**
 * Returns all descendant employee IDs (direct + indirect) for a given employee ID.
 * Uses in-memory BFS on an adjacency list to support any MySQL version and prevent recursion limits.
 *
 * @param PDO $db
 * @param int|null $rootId
 * @return int[]
 */
function getEmployeeDescendantIds($db, $rootId) {
    if (!$rootId) {
        return [];
    }

    $stmt = $db->query("SELECT id, manager_id FROM employees WHERE deleted_at IS NULL");
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

    // Build children mapping
    $childrenMap = [];
    foreach ($rows as $r) {
        $mId = $r['manager_id'] ? (int)$r['manager_id'] : 0;
        if (!isset($childrenMap[$mId])) {
            $childrenMap[$mId] = [];
        }
        $childrenMap[$mId][] = (int)$r['id'];
    }

    $descendants = [];
    $queue = [(int)$rootId];
    $visited = [(int)$rootId => true];

    while (!empty($queue)) {
        $curr = array_shift($queue);
        if (isset($childrenMap[$curr])) {
            foreach ($childrenMap[$curr] as $childId) {
                if (!isset($visited[$childId])) {
                    $visited[$childId] = true;
                    $descendants[] = $childId;
                    $queue[] = $childId;
                }
            }
        }
    }

    return $descendants;
}

/**
 * Returns upward ancestor employee IDs (direct manager up to top-level root) for a given employee ID.
 * Cycle-safe and bounded by $maxDepth; ignores soft-deleted or missing ancestors.
 *
 * @param PDO $db
 * @param int $empId
 * @param int $maxDepth
 * @return int[]
 */
function getEmployeeAncestorIds(PDO $db, int $empId, int $maxDepth = 50): array {
    if ($empId <= 0) {
        return [];
    }

    $ancestors = [];
    $visited = [$empId => true];
    $currId = $empId;
    $depth = 0;

    $stmt = $db->prepare("SELECT manager_id FROM employees WHERE id = :id AND deleted_at IS NULL LIMIT 1");
    while ($depth < $maxDepth) {
        $stmt->execute(['id' => $currId]);
        $mgrRaw = $stmt->fetchColumn();
        if ($mgrRaw === false || $mgrRaw === null || (int)$mgrRaw <= 0) {
            break;
        }
        $mgrId = (int)$mgrRaw;
        if (isset($visited[$mgrId])) {
            break;
        }
        $visited[$mgrId] = true;

        $existsStmt = $db->prepare("SELECT id FROM employees WHERE id = :id AND deleted_at IS NULL LIMIT 1");
        $existsStmt->execute(['id' => $mgrId]);
        if (!$existsStmt->fetchColumn()) {
            break;
        }

        $ancestors[] = $mgrId;
        $currId = $mgrId;
        $depth++;
    }

    return $ancestors;
}

/**
 * Validates a manager assignment according to authorization rules and hierarchy integrity.
 * Returns array: ['valid' => bool, 'sanitized_manager_id' => int|null, 'status' => int, 'error' => string|null]
 *
 * @param PDO $db
 * @param array $user Context returned by Auth::user()
 * @param int|null $targetEmployeeId
 * @param mixed $rawManagerId
 * @param bool $isCreate
 * @return array
 */
function getOrgHrAdminHierarchyScope(PDO $db, array $user): ?array {
    $scope = function_exists('resolveHrAdminHierarchyScope')
        ? resolveHrAdminHierarchyScope($db, $user)
        : null;
    if ($scope === null) {
        return null;
    }
    $callerEmpId = (int)($scope['caller_emp_id'] ?? 0);
    $teamIds = array_values(array_map('intval', $scope['team_ids'] ?? []));
    $allowedManagerIds = $callerEmpId > 0
        ? array_values(array_unique(array_merge([$callerEmpId], $teamIds)))
        : [];
    return [
        'caller_emp_id' => $callerEmpId,
        'team_ids' => $teamIds,
        'allowed_manager_ids' => $allowedManagerIds,
    ];
}

function validateHierarchyAssignment($db, array $user, $targetEmployeeId, $rawManagerId, $isCreate = false) {
    $targetEmployeeId = $targetEmployeeId ? (int)$targetEmployeeId : null;
    $hasManager = ($rawManagerId !== '' && $rawManagerId !== null);
    $managerId = $hasManager ? (int)$rawManagerId : null;

    $userRoles = $user['roles'] ?? [];
    if (!empty($user['role']) && !in_array($user['role'], $userRoles, true)) {
        $userRoles[] = $user['role'];
    }
    $isSuperAdmin = in_array('Super Admin', $userRoles, true);
    $isHrAdmin = !$isSuperAdmin && in_array('HR Admin', $userRoles, true);
    $isManager = !$isSuperAdmin && !$isHrAdmin && in_array('Manager', $userRoles, true);

    // Top-Level / Unassigned Assignment (manager_id = NULL)
    if (!$hasManager) {
        // Only Super Admin can detach an employee to top-level root (HR Admin cannot orphan employees)
        if (!$isSuperAdmin) {
            return [
                'valid' => false,
                'status' => 403,
                'error' => 'Unauthorized: Only Super Admin can assign employees to top-level (No Manager).'
            ];
        }
        return [
            'valid' => true,
            'sanitized_manager_id' => null,
            'status' => 200,
            'error' => null
        ];
    }

    // Self-reporting prevention
    if ($targetEmployeeId !== null && $managerId === $targetEmployeeId) {
        return [
            'valid' => false,
            'status' => 422,
            'error' => 'Validation error: An employee cannot be their own reporting manager.'
        ];
    }

    // Authorization checks BEFORE hierarchy/cycle inspection to prevent unauthorized probing
    if ($isHrAdmin) {
        $hrScope = getOrgHrAdminHierarchyScope($db, $user);
        if (!$hrScope || $hrScope['caller_emp_id'] <= 0) {
            return [
                'valid' => false,
                'status' => 403,
                'error' => 'Unauthorized: Your HR Admin account is not linked to an active employee record.'
            ];
        }
        if (!$isCreate && $targetEmployeeId !== null) {
            if ($targetEmployeeId === $hrScope['caller_emp_id'] || !in_array($targetEmployeeId, $hrScope['team_ids'], true)) {
                return [
                    'valid' => false,
                    'status' => 403,
                    'error' => 'Unauthorized: Target employee is outside your reporting hierarchy.'
                ];
            }
        }
        if (!in_array($managerId, $hrScope['allowed_manager_ids'], true)) {
            return [
                'valid' => false,
                'status' => 403,
                'error' => 'Unauthorized: Selected reporting manager is outside your reporting hierarchy.'
            ];
        }
    } elseif ($isManager) {
        $mgrScope = getOrgManagerHierarchyScope($db, $user);
        if (!$mgrScope || $mgrScope['caller_emp_id'] <= 0) {
            return [
                'valid' => false,
                'status' => 403,
                'error' => 'Unauthorized: Your user account is not linked to an active employee record.'
            ];
        }
        if (!$isCreate && $targetEmployeeId !== null) {
            if ($targetEmployeeId === $mgrScope['caller_emp_id'] || !in_array($targetEmployeeId, $mgrScope['team_ids'], true)) {
                return [
                    'valid' => false,
                    'status' => 403,
                    'error' => 'Unauthorized: Target employee is not within your authorized reporting team.'
                ];
            }
        }
        if (!in_array($managerId, $mgrScope['allowed_manager_ids'], true)) {
            return [
                'valid' => false,
                'status' => 403,
                'error' => 'Unauthorized: Selected reporting manager is outside your reporting hierarchy.'
            ];
        }
    } elseif (!$isSuperAdmin) {
        return [
            'valid' => false,
            'status' => 403,
            'error' => 'Unauthorized: You do not have permission to modify reporting relationships.'
        ];
    }

    // Manager existence and active status
    $mgrStmt = $db->prepare("SELECT id, first_name, last_name, employment_status, deleted_at FROM employees WHERE id = :id");
    $mgrStmt->execute(['id' => $managerId]);
    $mgr = $mgrStmt->fetch(PDO::FETCH_ASSOC);

    if (!$mgr || $mgr['deleted_at'] !== null) {
        return [
            'valid' => false,
            'status' => 422,
            'error' => 'Validation error: The selected reporting manager does not exist.'
        ];
    }

    if ($mgr['employment_status'] !== 'Active') {
        return [
            'valid' => false,
            'status' => 422,
            'error' => 'Validation error: Selected manager must be an Active employee (current status: ' . ($mgr['employment_status'] ?: 'Unknown') . ').'
        ];
    }

    // Circular reporting prevention (only relevant when updating existing employee)
    if ($targetEmployeeId !== null) {
        $descendants = getEmployeeDescendantIds($db, $targetEmployeeId);
        if (in_array($managerId, $descendants, true)) {
            return [
                'valid' => false,
                'status' => 422,
                'error' => 'Validation error: Circular reporting relationship detected. Selected manager is already a direct or indirect report of this employee.'
            ];
        }
    }

    return [
        'valid' => true,
        'sanitized_manager_id' => $managerId,
        'status' => 200,
        'error' => null
    ];
}

// ==========================================
// ORGANIZATION CHART & HIERARCHY ENDPOINTS
// ==========================================

/**
 * GET /api/organization/tree
 * Returns the entire reporting hierarchy as nested trees supporting multiple roots,
 * arbitrary depth, and defensive handling of malformed/orphaned data.
 */
function getOrgHrExecutiveHierarchyScope(PDO $db, array $user): ?array {
    $scope = function_exists('resolveHrExecutiveHierarchyScope')
        ? resolveHrExecutiveHierarchyScope($db, $user)
        : null;
    if ($scope === null) {
        return null;
    }
    $callerEmpId = (int)($scope['caller_emp_id'] ?? 0);
    $teamIds = array_values(array_map('intval', $scope['team_ids'] ?? []));
    $allowedManagerIds = $callerEmpId > 0
        ? array_values(array_unique(array_merge([$callerEmpId], $teamIds)))
        : [];
    return [
        'caller_emp_id' => $callerEmpId,
        'team_ids' => $teamIds,
        'allowed_manager_ids' => $allowedManagerIds,
    ];
}

function getOrgManagerHierarchyScope(PDO $db, array $user): ?array {
    $scope = function_exists('resolveManagerHierarchyScope')
        ? resolveManagerHierarchyScope($db, $user)
        : null;
    if ($scope === null && !function_exists('resolveManagerHierarchyScope')) {
        $userRoles = $user['roles'] ?? [];
        if (!empty($user['role']) && !in_array($user['role'], $userRoles, true)) {
            $userRoles[] = $user['role'];
        }
        if (empty(array_intersect($userRoles, ['Super Admin', 'HR Admin', 'HR Executive'])) && in_array('Manager', $userRoles, true)) {
            $userId = (int)($user['user_id'] ?? $user['id'] ?? 0);
            $callerEmpId = !empty($user['employee_id'])
                ? (int)$user['employee_id']
                : (function_exists('getLoggedInEmployeeId') ? (int)getLoggedInEmployeeId($userId, $db) : 0);
            $teamIds = ($callerEmpId > 0 && function_exists('getEmployeeDescendantIds'))
                ? array_values(array_filter(array_unique(array_map('intval', getEmployeeDescendantIds($db, $callerEmpId))), fn($id) => $id !== $callerEmpId))
                : [];
            $scope = ['is_manager' => true, 'caller_emp_id' => $callerEmpId, 'team_ids' => $teamIds];
        }
    }
    if ($scope === null) {
        return null;
    }
    $callerEmpId = (int)($scope['caller_emp_id'] ?? 0);
    $teamIds = array_values(array_map('intval', $scope['team_ids'] ?? []));
    $allowedManagerIds = $callerEmpId > 0
        ? array_values(array_unique(array_merge([$callerEmpId], $teamIds)))
        : [];
    return [
        'caller_emp_id' => $callerEmpId,
        'team_ids' => $teamIds,
        'allowed_manager_ids' => $allowedManagerIds,
    ];
}

Router::get('/api/organization/tree', function() {
    $user = Auth::user();
    $db = Database::getConnection();
    $hrScope = getOrgHrAdminHierarchyScope($db, $user);
    $hrExecScope = $hrScope === null ? getOrgHrExecutiveHierarchyScope($db, $user) : null;
    $mgrScope = ($hrScope === null && $hrExecScope === null) ? getOrgManagerHierarchyScope($db, $user) : null;
    $roles = $user['roles'] ?? (isset($user['role']) ? [$user['role']] : []);
    $hasFullOrgAccess = !empty(array_intersect($roles, ['Super Admin', 'Finance/Payroll Admin', 'Payroll Admin']));

    $whereSql = "WHERE e.deleted_at IS NULL";
    $params = [];
    if ($hrScope !== null) {
        if ($hrScope['caller_emp_id'] <= 0 || empty($hrScope['allowed_manager_ids'])) {
            echo json_encode([
                'roots' => [],
                'orphans' => [],
                'total_employees' => 0,
                'active_employees' => 0
            ]);
            return;
        }
        $placeholders = implode(',', array_fill(0, count($hrScope['allowed_manager_ids']), '?'));
        $whereSql .= " AND e.id IN ($placeholders)";
        $params = $hrScope['allowed_manager_ids'];
    } elseif ($hrExecScope !== null) {
        if ($hrExecScope['caller_emp_id'] <= 0 || empty($hrExecScope['allowed_manager_ids'])) {
            echo json_encode([
                'roots' => [],
                'orphans' => [],
                'total_employees' => 0,
                'active_employees' => 0
            ]);
            return;
        }
        $ancestorIds = getEmployeeAncestorIds($db, (int)$hrExecScope['caller_emp_id']);
        $visibleIds = array_values(array_unique(array_merge($ancestorIds, $hrExecScope['allowed_manager_ids'])));
        $placeholders = implode(',', array_fill(0, count($visibleIds), '?'));
        $whereSql .= " AND e.id IN ($placeholders)";
        $params = $visibleIds;
    } elseif ($mgrScope !== null) {
        if ($mgrScope['caller_emp_id'] <= 0 || empty($mgrScope['allowed_manager_ids'])) {
            echo json_encode([
                'roots' => [],
                'orphans' => [],
                'total_employees' => 0,
                'active_employees' => 0
            ]);
            return;
        }
        $ancestorIds = getEmployeeAncestorIds($db, (int)$mgrScope['caller_emp_id']);
        $visibleIds = array_values(array_unique(array_merge($ancestorIds, $mgrScope['allowed_manager_ids'])));
        $placeholders = implode(',', array_fill(0, count($visibleIds), '?'));
        $whereSql .= " AND e.id IN ($placeholders)";
        $params = $visibleIds;
    } elseif (!$hasFullOrgAccess) {
        $callerEmpId = getLoggedInEmployeeId((int)($user['user_id'] ?? $user['id'] ?? 0), $db);
        if ($callerEmpId <= 0) {
            echo json_encode([
                'roots' => [],
                'orphans' => [],
                'total_employees' => 0,
                'active_employees' => 0
            ]);
            return;
        }
        $ancestorIds = getEmployeeAncestorIds($db, $callerEmpId);
        $visibleIds = array_values(array_unique(array_merge([$callerEmpId], $ancestorIds)));
        $placeholders = implode(',', array_fill(0, count($visibleIds), '?'));
        $whereSql .= " AND e.id IN ($placeholders)";
        $params = $visibleIds;
    }

    $query = "
        SELECT 
            e.id, e.employee_code, e.first_name, e.last_name, e.email, e.employment_status,
            e.department_id, d.name as department_name,
            e.designation_id, des.title as designation_title,
            e.manager_id,
            m.first_name as manager_first_name, m.last_name as manager_last_name, m.employee_code as manager_code
        FROM employees e
        LEFT JOIN departments d ON e.department_id = d.id
        LEFT JOIN designations des ON e.designation_id = des.id
        LEFT JOIN employees m ON e.manager_id = m.id AND m.deleted_at IS NULL
        $whereSql
        ORDER BY e.first_name ASC, e.last_name ASC
    ";

    $stmt = $db->prepare($query);
    $stmt->execute($params);
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];

    $employeeMap = [];
    $totalActive = 0;

    foreach ($rows as $row) {
        $id = (int)$row['id'];
        if ($row['employment_status'] === 'Active') {
            $totalActive++;
        }

        $employeeMap[$id] = [
            'id' => $id,
            'employee_code' => $row['employee_code'],
            'first_name' => $row['first_name'],
            'last_name' => $row['last_name'],
            'name' => trim($row['first_name'] . ' ' . $row['last_name']),
            'email' => $row['email'],
            'employment_status' => $row['employment_status'] ?: 'Active',
            'department' => $row['department_name'] ? [
                'id' => (int)$row['department_id'],
                'name' => $row['department_name']
            ] : null,
            'designation' => $row['designation_title'] ? [
                'id' => (int)$row['designation_id'],
                'title' => $row['designation_title']
            ] : null,
            'manager_id' => $row['manager_id'] ? (int)$row['manager_id'] : null,
            'manager_name' => $row['manager_first_name'] ? trim($row['manager_first_name'] . ' ' . $row['manager_last_name']) : null,
            'manager_code' => $row['manager_code'] ?: null,
            'direct_reports_count' => 0,
            'children' => []
        ];
    }

    $roots = [];
    $orphans = [];

    // Assemble parent-child tree relationships defensively
    foreach ($employeeMap as $id => &$emp) {
        $mId = $emp['manager_id'];

        if ($mId === null) {
            // Natural root (Top-level leadership)
            $roots[] = &$emp;
        } elseif (isset($employeeMap[$mId])) {
            // Prevent immediate self loop defensively
            if ($mId !== $id) {
                $employeeMap[$mId]['children'][] = &$emp;
                $employeeMap[$mId]['direct_reports_count']++;
            } else {
                $orphans[] = &$emp;
            }
        } else {
            // Manager ID refers to non-existent or out-of-scope parent (e.g. HR Admin / Manager root); treat as detached root
            $isExpectedScopedRoot = ($hrScope !== null && $id === (int)$hrScope['caller_emp_id'])
                || ($mgrScope !== null && $id === (int)$mgrScope['caller_emp_id']);
            if (!$isExpectedScopedRoot) {
                $emp['manager_invalid'] = true;
            }
            $roots[] = &$emp;
        }
    }
    unset($emp);

    echo json_encode([
        'roots' => $roots,
        'orphans' => $orphans,
        'total_employees' => count($rows),
        'active_employees' => $totalActive
    ]);
});

/**
 * GET /api/organization/chain
 * Returns upward reporting chain from employee to top-level manager.
 * Parameters: ?employee_id={id} OR ?search={query}
 */
Router::get('/api/organization/chain', function() {
    $user = Auth::user();
    $db = Database::getConnection();
    $hrScope = getOrgHrAdminHierarchyScope($db, $user);
    $hrExecScope = $hrScope === null ? getOrgHrExecutiveHierarchyScope($db, $user) : null;
    $mgrScope = ($hrScope === null && $hrExecScope === null) ? getOrgManagerHierarchyScope($db, $user) : null;
    $roles = $user['roles'] ?? (isset($user['role']) ? [$user['role']] : []);
    $hasFullOrgAccess = !empty(array_intersect($roles, ['Super Admin', 'Finance/Payroll Admin', 'Payroll Admin']));

    $targetId = isset($_GET['employee_id']) && is_numeric($_GET['employee_id']) ? (int)$_GET['employee_id'] : null;
    $search = trim($_GET['search'] ?? '');
    $roles = $user['roles'] ?? (isset($user['role']) ? [$user['role']] : []);
    $hasFullOrgAccess = !empty(array_intersect($roles, ['Super Admin', 'Finance/Payroll Admin', 'Payroll Admin']));
    $employeeSelfId = null;

    if (!$targetId && empty($search)) {
        http_response_code(400);
        echo json_encode(['message' => 'Please provide an employee_id or search query.']);
        return;
    }

    if ($hrScope !== null) {
        if ($hrScope['caller_emp_id'] <= 0 || empty($hrScope['allowed_manager_ids'])) {
            http_response_code(403);
            echo json_encode(['message' => 'Unauthorized: Your HR Admin account is not linked to an active employee record.']);
            return;
        }
        if ($targetId && !in_array($targetId, $hrScope['allowed_manager_ids'], true)) {
            http_response_code(403);
            echo json_encode(['message' => 'Unauthorized: Employee is outside your reporting hierarchy.']);
            return;
        }
    } elseif ($hrExecScope !== null) {
        if ($hrExecScope['caller_emp_id'] <= 0 || empty($hrExecScope['allowed_manager_ids'])) {
            http_response_code(403);
            echo json_encode(['message' => 'Unauthorized: Your HR Executive account is not linked to an active employee record.']);
            return;
        }
        if ($targetId && !in_array($targetId, $hrExecScope['allowed_manager_ids'], true)) {
            http_response_code(403);
            echo json_encode(['message' => 'Unauthorized: Employee is outside your reporting hierarchy.']);
            return;
        }
    } elseif ($mgrScope !== null) {
        if ($mgrScope['caller_emp_id'] <= 0 || empty($mgrScope['allowed_manager_ids'])) {
            http_response_code(403);
            echo json_encode(['message' => 'Unauthorized: Your Manager account is not linked to an active employee record.']);
            return;
        }
        if ($targetId && !in_array($targetId, $mgrScope['allowed_manager_ids'], true)) {
            http_response_code(403);
            echo json_encode(['message' => 'Unauthorized: Employee is outside your reporting hierarchy.']);
            return;
        }
    } elseif (!$hasFullOrgAccess) {
        $callerEmpId = getLoggedInEmployeeId((int)($user['user_id'] ?? $user['id'] ?? 0), $db);
        if ($callerEmpId <= 0) {
            http_response_code(403);
            echo json_encode(['message' => 'Unauthorized: Your account is not linked to an active employee record.']);
            return;
        }
        if ($targetId && $targetId !== $callerEmpId) {
            http_response_code(403);
            echo json_encode(['message' => 'Unauthorized: You can only inspect your own reporting chain.']);
            return;
        }
        $employeeSelfId = $callerEmpId;
    }

    // Find the target employee
    if ($targetId) {
        $stmt = $db->prepare("
            SELECT e.*, d.name as department_name, des.title as designation_title
            FROM employees e
            LEFT JOIN departments d ON e.department_id = d.id
            LEFT JOIN designations des ON e.designation_id = des.id
            WHERE e.id = :id AND e.deleted_at IS NULL
        ");
        $stmt->execute(['id' => $targetId]);
        $target = $stmt->fetch(PDO::FETCH_ASSOC);
    } else {
        $scopeFilterSql = '';
        $searchParams = ['s' => '%' . $search . '%', 'exact' => $search];
        $activeChainIds = $hrScope !== null
            ? $hrScope['allowed_manager_ids']
            : ($hrExecScope !== null
                ? $hrExecScope['allowed_manager_ids']
                : ($mgrScope !== null
                    ? $mgrScope['allowed_manager_ids']
                    : ($employeeSelfId !== null ? [$employeeSelfId] : null)));
        if ($activeChainIds !== null) {
            $inParts = [];
            foreach ($activeChainIds as $idx => $aid) {
                $k = 'chain_emp_' . $idx;
                $inParts[] = ':' . $k;
                $searchParams[$k] = $aid;
            }
            $scopeFilterSql = ' AND e.id IN (' . implode(',', $inParts) . ')';
        }

        $stmt = $db->prepare("
            SELECT e.*, d.name as department_name, des.title as designation_title
            FROM employees e
            LEFT JOIN departments d ON e.department_id = d.id
            LEFT JOIN designations des ON e.designation_id = des.id
            WHERE e.deleted_at IS NULL $scopeFilterSql AND (
                e.first_name LIKE :s OR e.last_name LIKE :s OR 
                CONCAT(e.first_name, ' ', e.last_name) LIKE :s OR 
                e.employee_code LIKE :s OR e.email LIKE :s
            )
            ORDER BY (CONCAT(e.first_name, ' ', e.last_name) = :exact) DESC, e.id ASC
            LIMIT 1
        ");
        $stmt->execute($searchParams);
        $target = $stmt->fetch(PDO::FETCH_ASSOC);
    }

    if (!$target) {
        http_response_code(404);
        echo json_encode(['message' => 'Employee not found.']);
        return;
    }

    // Traverse upward chain (bounded to HR Admin / HR Executive scope when restricted)
    $chain = [];
    $currManagerId = $target['manager_id'] ? (int)$target['manager_id'] : null;
    $visited = [(int)$target['id'] => true];
    $level = 1;

    while ($currManagerId && !isset($visited[$currManagerId]) && $level <= 50) {
        if ($hrScope !== null && !in_array($currManagerId, $hrScope['allowed_manager_ids'], true)) {
            break;
        }
        $visited[$currManagerId] = true;

        $mStmt = $db->prepare("
            SELECT e.id, e.employee_code, e.first_name, e.last_name, e.email, e.employment_status, e.manager_id,
                   d.name as department_name, des.title as designation_title
            FROM employees e
            LEFT JOIN departments d ON e.department_id = d.id
            LEFT JOIN designations des ON e.designation_id = des.id
            WHERE e.id = :id AND e.deleted_at IS NULL
        ");
        $mStmt->execute(['id' => $currManagerId]);
        $mRow = $mStmt->fetch(PDO::FETCH_ASSOC);

        if (!$mRow) {
            break;
        }

        $relationship = ($level === 1) ? 'Direct Manager' : (($level === 2) ? 'Second-Level Manager' : 'Executive Leadership (Level ' . $level . ')');

        $chain[] = [
            'level' => $level,
            'relationship' => $relationship,
            'id' => (int)$mRow['id'],
            'employee_code' => $mRow['employee_code'],
            'first_name' => $mRow['first_name'],
            'last_name' => $mRow['last_name'],
            'name' => trim($mRow['first_name'] . ' ' . $mRow['last_name']),
            'email' => $mRow['email'],
            'employment_status' => $mRow['employment_status'],
            'department' => $mRow['department_name'] ?: 'No Department',
            'designation' => $mRow['designation_title'] ?: 'No Designation'
        ];

        $currManagerId = $mRow['manager_id'] ? (int)$mRow['manager_id'] : null;
        $level++;
    }

    echo json_encode([
        'employee' => [
            'id' => (int)$target['id'],
            'employee_code' => $target['employee_code'],
            'first_name' => $target['first_name'],
            'last_name' => $target['last_name'],
            'name' => trim($target['first_name'] . ' ' . $target['last_name']),
            'email' => $target['email'],
            'employment_status' => $target['employment_status'],
            'department' => $target['department_name'] ?: 'No Department',
            'designation' => $target['designation_title'] ?: 'No Designation',
            'manager_id' => $target['manager_id'] ? (int)$target['manager_id'] : null,
        ],
        'chain' => $chain
    ]);
});

/**
 * GET /api/organization/candidates/{id}
 * Returns filtered, valid manager options for an employee create/edit form.
 * Excludes self, all descendants, and inactive/terminated/deleted candidates.
 * For Managers, scopes candidate list to their authorized team.
 */
Router::get('/api/organization/candidates/{id}', function($id) {
    $user = Auth::user();
    $db = Database::getConnection();

    $userRoles = $user['roles'] ?? [];
    if (!empty($user['role']) && !in_array($user['role'], $userRoles, true)) {
        $userRoles[] = $user['role'];
    }
    $isSuperAdmin = in_array('Super Admin', $userRoles, true);
    $isHrAdmin = !$isSuperAdmin && in_array('HR Admin', $userRoles, true);
    $isHrExec = !$isSuperAdmin && !$isHrAdmin && in_array('HR Executive', $userRoles, true);
    $isManager = !$isSuperAdmin && !$isHrAdmin && !$isHrExec && in_array('Manager', $userRoles, true);

    if (!$isSuperAdmin && !$isHrAdmin && !$isHrExec && !$isManager) {
        http_response_code(403);
        echo json_encode(['message' => 'Unauthorized: Insufficient permissions to view manager candidates.']);
        return;
    }

    $targetEmpId = (is_numeric($id) && (int)$id > 0) ? (int)$id : null;
    $hrScope = $isHrAdmin ? getOrgHrAdminHierarchyScope($db, $user) : null;
    $hrExecScope = $isHrExec ? getOrgHrExecutiveHierarchyScope($db, $user) : null;
    $mgrScope = $isManager ? getOrgManagerHierarchyScope($db, $user) : null;

    if ($isHrAdmin || $isHrExec || $isManager) {
        $activeScope = $isHrAdmin ? $hrScope : ($isHrExec ? $hrExecScope : $mgrScope);
        if (!$activeScope || $activeScope['caller_emp_id'] <= 0) {
            if ($targetEmpId !== null) {
                http_response_code(403);
                echo json_encode(['message' => 'Unauthorized: Your account is not linked to an active employee record.']);
                return;
            }
            echo json_encode(['data' => []]);
            return;
        }
        if ($targetEmpId !== null) {
            if ($targetEmpId === $activeScope['caller_emp_id'] || !in_array($targetEmpId, $activeScope['team_ids'], true)) {
                http_response_code(403);
                echo json_encode(['message' => 'Unauthorized: Target employee is outside your reporting hierarchy.']);
                return;
            }
        }
    }

    // Determine excluded IDs (self + all direct & indirect subordinates)
    $excludedIds = [];
    if ($targetEmpId) {
        $excludedIds = array_merge([$targetEmpId], getEmployeeDescendantIds($db, $targetEmpId));
    }

    // Fetch active candidates
    $query = "
        SELECT 
            e.id, e.employee_code, e.first_name, e.last_name, e.email, e.employment_status,
            d.name as department_name, des.title as designation_title
        FROM employees e
        LEFT JOIN departments d ON e.department_id = d.id
        LEFT JOIN designations des ON e.designation_id = des.id
        WHERE e.deleted_at IS NULL AND e.employment_status = 'Active'
        ORDER BY e.first_name ASC, e.last_name ASC
    ";
    $candidates = $db->query($query)->fetchAll(PDO::FETCH_ASSOC) ?: [];

    // Filter out excluded IDs
    $filtered = [];

    foreach ($candidates as $c) {
        $cId = (int)$c['id'];
        if (in_array($cId, $excludedIds, true)) {
            continue;
        }

        if ($isHrAdmin && !in_array($cId, $hrScope['allowed_manager_ids'], true)) {
            continue;
        }
        if ($isHrExec && !in_array($cId, $hrExecScope['allowed_manager_ids'], true)) {
            continue;
        }
        if ($isManager && !in_array($cId, $mgrScope['allowed_manager_ids'], true)) {
            continue;
        }

        $filtered[] = [
            'id' => $cId,
            'employee_code' => $c['employee_code'],
            'first_name' => $c['first_name'],
            'last_name' => $c['last_name'],
            'name' => trim($c['first_name'] . ' ' . $c['last_name']),
            'email' => $c['email'],
            'department' => $c['department_name'] ?: 'No Department',
            'designation' => $c['designation_title'] ?: 'No Designation'
        ];
    }

    echo json_encode(['data' => $filtered]);
});

/**
 * Dedicated Reporting Manager Candidates Endpoint Handler
 * GET /api/organization/reporting-manager-candidates
 * GET /api/organization/reporting-manager-candidates/{id}
 */
function handleReportingManagerCandidates($empIdFromUrl = null) {
    $user = Auth::user();
    $db = Database::getConnection();

    $userRoles = $user['roles'] ?? [];
    if (!empty($user['role']) && !in_array($user['role'], $userRoles, true)) {
        $userRoles[] = $user['role'];
    }
    $isSuperAdmin = in_array('Super Admin', $userRoles, true);
    $isHrAdmin = !$isSuperAdmin && in_array('HR Admin', $userRoles, true);
    $isManager = !$isSuperAdmin && !$isHrAdmin && in_array('Manager', $userRoles, true);

    if (!$isSuperAdmin && !$isHrAdmin && !$isManager) {
        http_response_code(403);
        echo json_encode([
            'message' => 'Unauthorized: You do not have permission to view reporting manager candidates.'
        ]);
        return;
    }

    $targetEmpId = ($empIdFromUrl !== null && is_numeric($empIdFromUrl) && (int)$empIdFromUrl > 0)
        ? (int)$empIdFromUrl
        : (isset($_GET['employee_id']) && is_numeric($_GET['employee_id']) ? (int)$_GET['employee_id'] : null);

    $hrScope = $isHrAdmin ? getOrgHrAdminHierarchyScope($db, $user) : null;
    if ($isHrAdmin) {
        if (!$hrScope || $hrScope['caller_emp_id'] <= 0) {
            http_response_code(403);
            echo json_encode([
                'message' => 'Unauthorized: Your HR Admin account is not linked to an active employee record.'
            ]);
            return;
        }
        if ($targetEmpId) {
            if ($targetEmpId === $hrScope['caller_emp_id'] || !in_array($targetEmpId, $hrScope['team_ids'], true)) {
                http_response_code(403);
                echo json_encode([
                    'message' => 'Unauthorized: Target employee is outside your reporting hierarchy.'
                ]);
                return;
            }
        }
    }

    // If caller is Manager, validate Manager employee record and target employee scope
    $mgrScope = $isManager ? getOrgManagerHierarchyScope($db, $user) : null;
    if ($isManager) {
        if (!$mgrScope || $mgrScope['caller_emp_id'] <= 0) {
            http_response_code(403);
            echo json_encode([
                'message' => 'Unauthorized: Your user account is not linked to an active employee record.'
            ]);
            return;
        }

        if ($targetEmpId) {
            if (!in_array($targetEmpId, $mgrScope['team_ids'], true)) {
                http_response_code(403);
                echo json_encode([
                    'message' => 'Unauthorized: Target employee is not within your authorized reporting team.'
                ]);
                return;
            }
        }
    }

    // Determine excluded IDs (self + descendants) if target employee is specified
    $excludedIds = [];
    if ($targetEmpId) {
        // Verify target employee exists
        $empStmt = $db->prepare("SELECT id, employment_status FROM employees WHERE id = :id AND deleted_at IS NULL");
        $empStmt->execute(['id' => $targetEmpId]);
        $targetEmp = $empStmt->fetch(PDO::FETCH_ASSOC);

        if (!$targetEmp) {
            http_response_code(404);
            echo json_encode(['message' => 'Target employee not found.']);
            return;
        }

        $excludedIds = array_merge([$targetEmpId], getEmployeeDescendantIds($db, $targetEmpId));
    }

    // Query active candidates
    $query = "
        SELECT 
            e.id, e.employee_code, e.first_name, e.last_name, e.email, e.employment_status,
            d.name as department_name, des.title as designation_title
        FROM employees e
        LEFT JOIN departments d ON e.department_id = d.id
        LEFT JOIN designations des ON e.designation_id = des.id
        WHERE e.deleted_at IS NULL AND e.employment_status = 'Active'
        ORDER BY e.first_name ASC, e.last_name ASC
    ";
    $candidates = $db->query($query)->fetchAll(PDO::FETCH_ASSOC) ?: [];

    $filtered = [];
    foreach ($candidates as $c) {
        $cId = (int)$c['id'];
        if (in_array($cId, $excludedIds, true)) {
            continue;
        }

        if ($isHrAdmin && !in_array($cId, $hrScope['allowed_manager_ids'], true)) {
            continue;
        }
        if ($isHrExec && !in_array($cId, $hrExecScope['allowed_manager_ids'], true)) {
            continue;
        }
        if ($isManager && !in_array($cId, $mgrScope['allowed_manager_ids'], true)) {
            continue;
        }

        $filtered[] = [
            'id' => $cId,
            'employee_code' => $c['employee_code'],
            'first_name' => $c['first_name'],
            'last_name' => $c['last_name'],
            'name' => trim($c['first_name'] . ' ' . $c['last_name']),
            'email' => $c['email'],
            'department' => $c['department_name'] ?: 'No Department',
            'designation' => $c['designation_title'] ?: 'No Designation'
        ];
    }

    echo json_encode(['data' => $filtered]);
}

Router::get('/api/organization/reporting-manager-candidates', function() {
    handleReportingManagerCandidates(null);
});

Router::get('/api/organization/reporting-manager-candidates/{id}', function($id) {
    handleReportingManagerCandidates($id);
});

/**
 * GET /api/organization/manageable-employees
 * Returns the list of employees the authenticated user is authorized to manage reporting relationships for.
 * Super Admin & HR Admin: All active employees.
 * Managers: Only active employees within the manager's reporting subtree.
 * Other roles: 403 Forbidden.
 */
Router::get('/api/organization/manageable-employees', function() {
    $user = Auth::user();
    $db = Database::getConnection();

    $userRoles = $user['roles'] ?? [];
    if (!empty($user['role']) && !in_array($user['role'], $userRoles, true)) {
        $userRoles[] = $user['role'];
    }
    $isSuperAdmin = in_array('Super Admin', $userRoles, true);
    $isHrAdmin = !$isSuperAdmin && in_array('HR Admin', $userRoles, true);
    $isManager = !$isSuperAdmin && !$isHrAdmin && in_array('Manager', $userRoles, true);

    if (!$isSuperAdmin && !$isHrAdmin && !$isManager) {
        http_response_code(403);
        echo json_encode([
            'message' => 'Unauthorized: You do not have permission to manage reporting relationships.'
        ]);
        return;
    }

    $where = "WHERE e.deleted_at IS NULL AND e.employment_status = 'Active'";
    $params = [];

    if ($isHrAdmin) {
        $hrScope = getOrgHrAdminHierarchyScope($db, $user);
        if (!$hrScope || $hrScope['caller_emp_id'] <= 0 || empty($hrScope['team_ids'])) {
            echo json_encode(['data' => []]);
            return;
        }
        $placeholders = implode(',', array_fill(0, count($hrScope['team_ids']), '?'));
        $where .= " AND e.id IN ($placeholders)";
        $params = $hrScope['team_ids'];
    } elseif ($isManager) {
        $myEmpId = $user['employee_id'] ?? null;
        if (!$myEmpId) {
            http_response_code(403);
            echo json_encode([
                'message' => 'Unauthorized: Your user account is not linked to an active employee record.'
            ]);
            return;
        }

        $subtreeIds = getEmployeeDescendantIds($db, $myEmpId);
        if (empty($subtreeIds)) {
            echo json_encode(['data' => []]);
            return;
        }

        $placeholders = implode(',', array_fill(0, count($subtreeIds), '?'));
        $where .= " AND e.id IN ($placeholders)";
        $params = $subtreeIds;
    }

    $sql = "
        SELECT 
            e.id, e.employee_code, e.first_name, e.last_name, e.email, e.employment_status,
            e.department_id, d.name as department_name,
            e.designation_id, des.title as designation_title,
            e.manager_id,
            m.first_name as manager_first_name, m.last_name as manager_last_name, m.employee_code as manager_code
        FROM employees e
        LEFT JOIN departments d ON e.department_id = d.id
        LEFT JOIN designations des ON e.designation_id = des.id
        LEFT JOIN employees m ON e.manager_id = m.id AND m.deleted_at IS NULL
        $where
        ORDER BY e.first_name ASC, e.last_name ASC
    ";

    $stmt = $db->prepare($sql);
    $stmt->execute($params);
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];

    $data = [];
    foreach ($rows as $r) {
        $data[] = [
            'id' => (int)$r['id'],
            'employee_code' => $r['employee_code'],
            'first_name' => $r['first_name'],
            'last_name' => $r['last_name'],
            'name' => trim($r['first_name'] . ' ' . $r['last_name']),
            'email' => $r['email'],
            'department' => $r['department_name'] ?: 'No Department',
            'designation' => $r['designation_title'] ?: 'No Designation',
            'manager_id' => $r['manager_id'] ? (int)$r['manager_id'] : null,
            'current_manager' => $r['manager_id'] ? [
                'id' => (int)$r['manager_id'],
                'employee_code' => $r['manager_code'],
                'name' => trim($r['manager_first_name'] . ' ' . $r['manager_last_name']),
            ] : null
        ];
    }

    echo json_encode(['data' => $data]);
});

/**
 * Dedicated Reporting Relationship Update Handler
 * Updates ONLY employees.manager_id. Rejects any attempt to modify unrelated employee profile fields.
 * Validates scope:
 * - Super Admin & HR Admin: Organization-wide.
 * - Manager: Subtree scope only.
 * Rejects circular relationships, self-reporting, inactive/invalid employees, unauthorized assignments.
 */
function handleReportingRelationshipUpdate($targetEmpIdFromUrl = null) {
    $user = Auth::user();
    global $input;
    $db = Database::getConnection();

    $userRoles = $user['roles'] ?? [];
    $isAdmin = in_array($user['role'] ?? '', ['Super Admin', 'HR Admin'], true)
        || in_array('Super Admin', $userRoles, true)
        || in_array('HR Admin', $userRoles, true);
    $isManager = ($user['role'] ?? '') === 'Manager' || in_array('Manager', $userRoles, true);

    if (!$isAdmin && !$isManager) {
        http_response_code(403);
        echo json_encode([
            'message' => 'Unauthorized: You do not have permission to manage reporting relationships.'
        ]);
        return;
    }

    $targetEmployeeId = $targetEmpIdFromUrl 
        ? (int)$targetEmpIdFromUrl 
        : (isset($input['employee_id']) && is_numeric($input['employee_id']) ? (int)$input['employee_id'] : null);

    if (!$targetEmployeeId) {
        http_response_code(400);
        echo json_encode(['message' => 'Target employee ID is required.']);
        return;
    }

    // Verify target employee exists and is active
    $empStmt = $db->prepare("SELECT id, employee_code, first_name, last_name, manager_id, employment_status FROM employees WHERE id = :id AND deleted_at IS NULL");
    $empStmt->execute(['id' => $targetEmployeeId]);
    $targetEmp = $empStmt->fetch(PDO::FETCH_ASSOC);

    if (!$targetEmp) {
        http_response_code(404);
        echo json_encode(['message' => 'Target employee not found.']);
        return;
    }

    if ($targetEmp['employment_status'] !== 'Active') {
        http_response_code(422);
        echo json_encode(['message' => 'Cannot update reporting relationship for an inactive or terminated employee.']);
        return;
    }

    $rawManagerId = array_key_exists('manager_id', $input) ? $input['manager_id'] : null;

    // Validate hierarchy assignment using rule validation engine
    $val = validateHierarchyAssignment($db, $user, $targetEmployeeId, $rawManagerId, false);
    if (!$val['valid']) {
        http_response_code($val['status']);
        echo json_encode([
            'message' => $val['error'],
            'errors' => ['manager_id' => [$val['error']]]
        ]);
        return;
    }

    $newManagerId = $val['sanitized_manager_id'];
    $oldManagerId = $targetEmp['manager_id'] !== null ? (int)$targetEmp['manager_id'] : null;

    try {
        // STRICT FIELD PROTECTION: Only update manager_id and updated_at!
        $stmt = $db->prepare("UPDATE employees SET manager_id = :manager_id, updated_at = NOW() WHERE id = :id");
        $stmt->execute([
            'manager_id' => $newManagerId,
            'id' => $targetEmployeeId
        ]);

        // Audit Logging (if manager changed)
        if ($oldManagerId !== $newManagerId) {
            try {
                $auditStmt = $db->prepare("
                    INSERT INTO audit_logs 
                        (user_id, employee_id, action, entity_type, entity_id, description, old_values, new_values, ip_address, user_agent, created_at, updated_at)
                    VALUES 
                        (:user_id, :employee_id, :action, :entity_type, :entity_id, :description, :old_values, :new_values, :ip_address, :user_agent, NOW(), NOW())
                ");
                $auditStmt->execute([
                    'user_id' => $user['user_id'],
                    'employee_id' => $user['employee_id'] ?? null,
                    'action' => 'reporting_relationship_updated',
                    'entity_type' => 'Employee',
                    'entity_id' => $targetEmployeeId,
                    'description' => "Updated reporting manager for employee #{$targetEmployeeId} ({$targetEmp['first_name']} {$targetEmp['last_name']})",
                    'old_values' => json_encode(['manager_id' => $oldManagerId]),
                    'new_values' => json_encode(['manager_id' => $newManagerId]),
                    'ip_address' => $_SERVER['REMOTE_ADDR'] ?? null,
                    'user_agent' => $_SERVER['HTTP_USER_AGENT'] ?? null,
                ]);
            } catch (Exception $e) {
                // Ignore audit log error so primary operation is not blocked
            }
        }

        // Fetch new manager info for response
        $mgrInfo = null;
        if ($newManagerId) {
            $mStmt = $db->prepare("
                SELECT m.id, m.employee_code, m.first_name, m.last_name, m.email,
                       d.name as department_name, des.title as designation_title
                FROM employees m
                LEFT JOIN departments d ON m.department_id = d.id
                LEFT JOIN designations des ON m.designation_id = des.id
                WHERE m.id = :id
            ");
            $mStmt->execute(['id' => $newManagerId]);
            $mRow = $mStmt->fetch(PDO::FETCH_ASSOC);
            if ($mRow) {
                $mgrInfo = [
                    'id' => (int)$mRow['id'],
                    'employee_code' => $mRow['employee_code'],
                    'name' => trim($mRow['first_name'] . ' ' . $mRow['last_name']),
                    'department' => $mRow['department_name'] ?: 'No Department',
                    'designation' => $mRow['designation_title'] ?: 'No Designation',
                ];
            }
        }

        echo json_encode([
            'message' => 'Reporting relationship updated successfully.',
            'data' => [
                'employee_id' => $targetEmployeeId,
                'manager_id' => $newManagerId,
                'manager' => $mgrInfo
            ]
        ]);
    } catch (PDOException $e) {
        http_response_code(400);
        echo json_encode(['error' => $e->getMessage()]);
    }
}

Router::put('/api/organization/reporting-relationship', function() {
    handleReportingRelationshipUpdate(null);
});

Router::put('/api/employees/{id}/reporting-relationship', function($id) {
    handleReportingRelationshipUpdate($id);
});