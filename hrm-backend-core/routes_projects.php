<?php
require_once __DIR__ . '/core/Router.php';
require_once __DIR__ . '/core/Database.php';
require_once __DIR__ . '/core/Auth.php';

// ==========================================
// PROJECTS HIERARCHY HELPERS
// ==========================================

if (!function_exists('resolveProjectsAccessScope')) {
    /**
     * Resolves project visibility and utilization scope using existing hierarchy helpers.
     *
     * @return array{role_group:string, mode:string, caller_emp_id:int, allowed_manager_ids:int[], team_ids:int[]}
     */
    function resolveProjectsAccessScope(PDO $db, array $user): array {
        $roles = $user['roles'] ?? (!empty($user['role']) ? [$user['role']] : []);
        $callerEmpId = !empty($user['employee_id'])
            ? (int)$user['employee_id']
            : (function_exists('getLoggedInEmployeeId') ? (int)getLoggedInEmployeeId((int)($user['user_id'] ?? $user['id'] ?? 0), $db) : 0);

        if (in_array('Super Admin', $roles, true)) {
            return [
                'role_group' => 'super_admin',
                'mode' => 'all',
                'caller_emp_id' => $callerEmpId,
                'allowed_manager_ids' => [],
                'team_ids' => [],
            ];
        }

        if (in_array('HR Admin', $roles, true)) {
            $hrScope = function_exists('resolveHrAdminHierarchyScope')
                ? resolveHrAdminHierarchyScope($db, $user)
                : ['caller_emp_id' => $callerEmpId, 'team_ids' => []];
            $empId = (int)($hrScope['caller_emp_id'] ?? 0);
            $teamIds = array_values(array_unique(array_filter(array_map('intval', $hrScope['team_ids'] ?? []))));
            if ($empId <= 0 || empty($teamIds)) {
                return [
                    'role_group' => 'hr_admin',
                    'mode' => 'empty',
                    'caller_emp_id' => $empId,
                    'allowed_manager_ids' => $empId > 0 ? [$empId] : [],
                    'team_ids' => [],
                ];
            }
            return [
                'role_group' => 'hr_admin',
                'mode' => 'hierarchy',
                'caller_emp_id' => $empId,
                'allowed_manager_ids' => array_values(array_unique(array_merge([$empId], $teamIds))),
                'team_ids' => $teamIds,
            ];
        }

        if (in_array('HR Executive', $roles, true)) {
            $hrExecScope = function_exists('resolveHrExecutiveHierarchyScope')
                ? resolveHrExecutiveHierarchyScope($db, $user)
                : ['caller_emp_id' => $callerEmpId, 'team_ids' => []];
            $empId = (int)($hrExecScope['caller_emp_id'] ?? 0);
            $teamIds = array_values(array_unique(array_filter(array_map('intval', $hrExecScope['team_ids'] ?? []))));
            if ($empId <= 0 || empty($teamIds)) {
                return [
                    'role_group' => 'hr_executive',
                    'mode' => 'empty',
                    'caller_emp_id' => $empId,
                    'allowed_manager_ids' => [],
                    'team_ids' => [],
                ];
            }
            return [
                'role_group' => 'hr_executive',
                'mode' => 'hierarchy',
                'caller_emp_id' => $empId,
                'allowed_manager_ids' => array_values(array_unique(array_merge([$empId], $teamIds))),
                'team_ids' => $teamIds,
            ];
        }

        if (in_array('Manager', $roles, true)) {
            $mgrScope = function_exists('resolveManagerHierarchyScope')
                ? resolveManagerHierarchyScope($db, $user)
                : ['caller_emp_id' => $callerEmpId, 'team_ids' => []];
            $empId = (int)($mgrScope['caller_emp_id'] ?? 0);
            $teamIds = array_values(array_unique(array_filter(array_map('intval', $mgrScope['team_ids'] ?? []))));
            if ($empId <= 0) {
                return [
                    'role_group' => 'manager',
                    'mode' => 'empty',
                    'caller_emp_id' => 0,
                    'allowed_manager_ids' => [],
                    'team_ids' => [],
                ];
            }
            return [
                'role_group' => 'manager',
                'mode' => 'hierarchy',
                'caller_emp_id' => $empId,
                'allowed_manager_ids' => array_values(array_unique(array_merge([$empId], $teamIds))),
                'team_ids' => $teamIds,
            ];
        }

        return [
            'role_group' => 'employee',
            'mode' => $callerEmpId > 0 ? 'self' : 'empty',
            'caller_emp_id' => $callerEmpId,
            'allowed_manager_ids' => [],
            'team_ids' => [],
        ];
    }
}

if (!function_exists('authorizeProjectMutation')) {
    /**
     * Authorizes project/task mutations for Super Admin, HR Admin (hierarchy-scoped), and owning Manager.
     *
     * @return array{ok:bool, status?:int, message?:string, is_super_admin?:bool, is_hr_admin?:bool, is_manager?:bool, caller_emp_id?:int}
     */
    function authorizeProjectMutation(PDO $db, array $user, ?int $projectManagerId): array {
        $roles = $user['roles'] ?? (!empty($user['role']) ? [$user['role']] : []);
        $isSuperAdmin = in_array('Super Admin', $roles, true);
        if ($isSuperAdmin) {
            return ['ok' => true, 'is_super_admin' => true, 'is_hr_admin' => false, 'is_manager' => false, 'caller_emp_id' => (int)($user['employee_id'] ?? 0)];
        }

        if (in_array('HR Admin', $roles, true)) {
            if ($projectManagerId === null || $projectManagerId <= 0) {
                return ['ok' => false, 'status' => 403, 'message' => 'Unauthorized: Project manager is outside your reporting hierarchy.'];
            }
            $auth = function_exists('authorizeHrAdminTargetEmployee')
                ? authorizeHrAdminTargetEmployee($db, $user, $projectManagerId, true)
                : ['ok' => false, 'status' => 403, 'message' => 'Unauthorized: Project manager is outside your reporting hierarchy.'];
            if (!$auth['ok']) {
                return ['ok' => false, 'status' => $auth['status'] ?? 403, 'message' => $auth['message'] ?? 'Unauthorized project access.'];
            }
            return ['ok' => true, 'is_super_admin' => false, 'is_hr_admin' => true, 'is_manager' => false, 'caller_emp_id' => (int)($auth['caller_emp_id'] ?? 0)];
        }

        $callerEmpId = !empty($user['employee_id'])
            ? (int)$user['employee_id']
            : (function_exists('getLoggedInEmployeeId') ? (int)getLoggedInEmployeeId((int)($user['user_id'] ?? $user['id'] ?? 0), $db) : 0);
        if (in_array('Manager', $roles, true) && $callerEmpId > 0 && $projectManagerId !== null && $projectManagerId === $callerEmpId) {
            return ['ok' => true, 'is_super_admin' => false, 'is_hr_admin' => false, 'is_manager' => true, 'caller_emp_id' => $callerEmpId];
        }

        return ['ok' => false, 'status' => 403, 'message' => 'Unauthorized project access.'];
    }
}

// ==========================================
// PROJECTS CRUD
// ==========================================

if (!function_exists('notifyProjectManagerAssigned')) {
    /**
     * Notify an assigned Project Manager (resolving employees.id -> users.id).
     * Never throws or blocks project creation/reassignment.
     */
    function notifyProjectManagerAssigned(PDO $db, int $managerEmpId, int $callerUserId, int $projectId, string $projectName): void {
        if ($managerEmpId <= 0 || $projectId <= 0) {
            return;
        }
        if (!function_exists('getNotificationEmployeeUserInfo') || !function_exists('createUserNotification')) {
            return;
        }
        try {
            $empInfo = getNotificationEmployeeUserInfo($db, $managerEmpId);
            $targetUserId = (int)($empInfo['user_id'] ?? 0);
            if ($targetUserId <= 0 || $targetUserId === $callerUserId) {
                return;
            }
            $cleanName = trim($projectName) !== '' ? trim($projectName) : "Project #{$projectId}";
            createUserNotification(
                $db,
                $targetUserId,
                'project_assigned',
                'Project Assigned',
                "You have been assigned as Project Manager for {$cleanName}.",
                '/projects',
                [
                    'project_id'   => $projectId,
                    'project_name' => $cleanName,
                    'manager_id'   => $managerEmpId,
                ]
            );
        } catch (\Throwable $e) {
            error_log('[Projects] Failed project assignment notification for project ' . $projectId . ': ' . $e->getMessage());
        }
    }
}

Router::get('/api/projects', function() {
    $user = Auth::user();
    $db = Database::getConnection();

    $scope = resolveProjectsAccessScope($db, $user);
    if ($scope['mode'] === 'empty') {
        echo json_encode([
            'data' => [],
            'current_page' => 1,
            'last_page' => 1,
            'total' => 0
        ]);
        return;
    }

    $status = $_GET['status'] ?? null;
    $search = $_GET['search'] ?? null;

    $sql = "
        SELECT p.*, e.first_name as m_fn, e.last_name as m_ln
        FROM projects p
        LEFT JOIN employees e ON p.manager_id = e.id
        WHERE p.deleted_at IS NULL
    ";
    $params = [];

    if ($scope['mode'] === 'hierarchy') {
        $allowedIds = $scope['allowed_manager_ids'];
        $placeholders = implode(',', array_fill(0, count($allowedIds), '?'));
        $sql .= " AND p.manager_id IN ($placeholders)";
        $params = array_merge($params, $allowedIds);
    } elseif ($scope['mode'] === 'self') {
        $sql .= " AND (
            p.id IN (SELECT DISTINCT project_id FROM timesheets WHERE employee_id = ?)
            OR p.status = 'Active'
        )";
        $params[] = $scope['caller_emp_id'];
    }

    if (!empty($status)) {
        $sql .= " AND p.status = ?";
        $params[] = $status;
    }

    if (!empty($search)) {
        $sql .= " AND p.name LIKE ?";
        $params[] = "%$search%";
    }

    $sql .= " ORDER BY p.created_at DESC";

    $stmt = $db->prepare($sql);
    $stmt->execute($params);
    $projects = $stmt->fetchAll(PDO::FETCH_ASSOC);

    $formatted = [];
    foreach ($projects as $p) {
        $formatted[] = [
            'id' => $p['id'],
            'name' => $p['name'],
            'client' => $p['client'],
            'description' => $p['description'],
            'manager_id' => $p['manager_id'],
            'status' => $p['status'],
            'start_date' => $p['start_date'],
            'end_date' => $p['end_date'],
            'created_at' => $p['created_at'],
            'updated_at' => $p['updated_at'],
            'manager' => $p['manager_id'] ? [
                'id' => $p['manager_id'],
                'first_name' => $p['m_fn'],
                'last_name' => $p['m_ln']
            ] : null
        ];
    }

    echo json_encode([
        'data' => $formatted,
        'current_page' => 1,
        'last_page' => 1,
        'total' => count($formatted)
    ]);
});

Router::post('/api/projects', function() {
    $user = Auth::user();
    $db = Database::getConnection();
    global $input;
    $data = $input ?: json_decode(file_get_contents('php://input'), true) ?: [];

    $user_roles = $user['roles'] ?? (!empty($user['role']) ? [$user['role']] : []);
    $user_employee_id = !empty($user['employee_id'])
        ? (int)$user['employee_id']
        : (function_exists('getLoggedInEmployeeId') ? (int)getLoggedInEmployeeId((int)($user['user_id'] ?? $user['id'] ?? 0), $db) : 0);
    $is_super_admin = in_array('Super Admin', $user_roles, true);
    $is_hr_admin = !$is_super_admin && in_array('HR Admin', $user_roles, true);
    $is_manager = !$is_super_admin && !$is_hr_admin && in_array('Manager', $user_roles, true) && $user_employee_id > 0;

    if (!$is_super_admin && !$is_hr_admin && !$is_manager) {
        http_response_code(403);
        echo json_encode(['message' => 'Unauthorized: Insufficient permissions to create projects.']);
        return;
    }

    if ($is_hr_admin) {
        $hrScope = function_exists('resolveHrAdminHierarchyScope')
            ? resolveHrAdminHierarchyScope($db, $user)
            : ['caller_emp_id' => 0, 'team_ids' => []];
        if ((int)($hrScope['caller_emp_id'] ?? 0) <= 0) {
            http_response_code(403);
            echo json_encode(['message' => 'Unauthorized: Your HR Admin account is not linked to an active employee record.']);
            return;
        }
    }

    if (empty($data['name']) || trim($data['name']) === '') {
        http_response_code(422);
        echo json_encode(['message' => 'Validation error', 'errors' => ['name' => ['Name is required']]]);
        return;
    }

    if ($is_super_admin) {
        $manager_id = !empty($data['manager_id']) && is_numeric($data['manager_id']) ? (int)$data['manager_id'] : null;
        if ($manager_id !== null) {
            $checkEmp = $db->prepare("SELECT id FROM employees WHERE id = ? AND deleted_at IS NULL");
            $checkEmp->execute([$manager_id]);
            if (!$checkEmp->fetch()) {
                http_response_code(422);
                echo json_encode(['message' => 'Validation error', 'errors' => ['manager_id' => ['Assigned manager employee not found']]]);
                return;
            }
        }
    } elseif ($is_hr_admin) {
        $manager_id = !empty($data['manager_id']) && is_numeric($data['manager_id']) ? (int)$data['manager_id'] : (int)$user_employee_id;
        $checkEmp = $db->prepare("SELECT id FROM employees WHERE id = ? AND deleted_at IS NULL");
        $checkEmp->execute([$manager_id]);
        if (!$checkEmp->fetch()) {
            http_response_code(422);
            echo json_encode(['message' => 'Validation error', 'errors' => ['manager_id' => ['Assigned manager employee not found']]]);
            return;
        }
        $authTarget = authorizeHrAdminTargetEmployee($db, $user, $manager_id, true);
        if (!$authTarget['ok']) {
            http_response_code($authTarget['status'] ?? 403);
            echo json_encode(['message' => $authTarget['message'] ?? 'Unauthorized: Assigned manager is outside your reporting hierarchy.']);
            return;
        }
    } else {
        $manager_id = $user_employee_id;
    }

    $allowed_statuses = ['Active', 'Completed', 'On Hold', 'Archived'];
    $status = !empty($data['status']) && in_array($data['status'], $allowed_statuses, true) ? $data['status'] : 'Active';

    $stmt = $db->prepare("
        INSERT INTO projects (name, client, description, manager_id, status, start_date, end_date, created_at, updated_at)
        VALUES (?, ?, ?, ?, ?, ?, ?, NOW(), NOW())
    ");

    $stmt->execute([
        trim($data['name']),
        !empty($data['client']) ? trim($data['client']) : null,
        !empty($data['description']) ? trim($data['description']) : null,
        $manager_id,
        $status,
        !empty($data['start_date']) ? $data['start_date'] : null,
        !empty($data['end_date']) ? $data['end_date'] : null
    ]);

    $id = $db->lastInsertId();
    $newRecordStmt = $db->prepare("SELECT * FROM projects WHERE id = ?");
    $newRecordStmt->execute([$id]);
    $newRecord = $newRecordStmt->fetch(PDO::FETCH_ASSOC);

    if (!empty($manager_id)) {
        $callerUserId = (int)($user['user_id'] ?? $user['id'] ?? 0);
        notifyProjectManagerAssigned($db, (int)$manager_id, $callerUserId, (int)$id, (string)($newRecord['name'] ?? $data['name']));
    }

    http_response_code(201);
    echo json_encode($newRecord);
});

Router::get('/api/projects/{id}', function($id) {
    $user = Auth::user();
    $db = Database::getConnection();

    $scope = resolveProjectsAccessScope($db, $user);

    $stmt = $db->prepare("
        SELECT p.*, e.first_name as m_fn, e.last_name as m_ln
        FROM projects p
        LEFT JOIN employees e ON p.manager_id = e.id
        WHERE p.id = ? AND p.deleted_at IS NULL
    ");
    $stmt->execute([$id]);
    $p = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$p) {
        http_response_code(404);
        echo json_encode(['message' => 'Project not found']);
        return;
    }

    if ($scope['mode'] === 'empty') {
        http_response_code(403);
        echo json_encode(['message' => 'Unauthorized project access.']);
        return;
    } elseif ($scope['mode'] === 'hierarchy') {
        $projMgrId = !empty($p['manager_id']) ? (int)$p['manager_id'] : 0;
        if ($projMgrId <= 0 || !in_array($projMgrId, $scope['allowed_manager_ids'], true)) {
            http_response_code(403);
            echo json_encode(['message' => 'Unauthorized project access.']);
            return;
        }
    } elseif ($scope['mode'] === 'self') {
        if ($p['status'] !== 'Active') {
            $checkTs = $db->prepare("SELECT 1 FROM timesheets WHERE project_id = ? AND employee_id = ? LIMIT 1");
            $checkTs->execute([$id, $scope['caller_emp_id']]);
            if (!$checkTs->fetch()) {
                http_response_code(403);
                echo json_encode(['message' => 'Unauthorized project access.']);
                return;
            }
        }
    }

    $formatted = [
        'id' => $p['id'],
        'name' => $p['name'],
        'client' => $p['client'],
        'description' => $p['description'],
        'manager_id' => $p['manager_id'],
        'status' => $p['status'],
        'start_date' => $p['start_date'],
        'end_date' => $p['end_date'],
        'created_at' => $p['created_at'],
        'updated_at' => $p['updated_at'],
        'manager' => $p['manager_id'] ? [
            'id' => $p['manager_id'],
            'first_name' => $p['m_fn'],
            'last_name' => $p['m_ln']
        ] : null,
        'tasks' => []
    ];

    $tasksStmt = $db->prepare("SELECT * FROM tasks WHERE project_id = ? AND deleted_at IS NULL ORDER BY created_at ASC");
    $tasksStmt->execute([$id]);
    $formatted['tasks'] = $tasksStmt->fetchAll(PDO::FETCH_ASSOC);

    echo json_encode($formatted);
});

Router::put('/api/projects/{id}', function($id) {
    $user = Auth::user();
    $db = Database::getConnection();
    global $input;
    $data = $input ?: json_decode(file_get_contents('php://input'), true) ?: [];

    $stmt = $db->prepare("SELECT * FROM projects WHERE id = ? AND deleted_at IS NULL");
    $stmt->execute([$id]);
    $existing = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$existing) {
        http_response_code(404);
        echo json_encode(['message' => 'Project not found']);
        return;
    }

    $auth = authorizeProjectMutation($db, $user, !empty($existing['manager_id']) ? (int)$existing['manager_id'] : null);
    if (!$auth['ok']) {
        http_response_code($auth['status'] ?? 403);
        echo json_encode(['message' => $auth['message'] ?? 'Unauthorized project access.']);
        return;
    }

    $name = isset($data['name']) && trim($data['name']) !== '' ? trim($data['name']) : $existing['name'];
    $client = array_key_exists('client', $data) ? $data['client'] : $existing['client'];
    $description = array_key_exists('description', $data) ? $data['description'] : $existing['description'];

    if (($auth['is_super_admin'] || $auth['is_hr_admin']) && array_key_exists('manager_id', $data)) {
        $target_mgr = !empty($data['manager_id']) && is_numeric($data['manager_id']) ? (int)$data['manager_id'] : null;
        if ($target_mgr !== null) {
            $checkEmp = $db->prepare("SELECT id FROM employees WHERE id = ? AND deleted_at IS NULL");
            $checkEmp->execute([$target_mgr]);
            if (!$checkEmp->fetch()) {
                http_response_code(422);
                echo json_encode(['message' => 'Validation error', 'errors' => ['manager_id' => ['Assigned manager employee not found']]]);
                return;
            }
        }
        if ($auth['is_hr_admin']) {
            if ($target_mgr === null) {
                http_response_code(403);
                echo json_encode(['message' => 'Unauthorized: Assigned manager is outside your reporting hierarchy.']);
                return;
            }
            $authTarget = authorizeHrAdminTargetEmployee($db, $user, $target_mgr, true);
            if (!$authTarget['ok']) {
                http_response_code($authTarget['status'] ?? 403);
                echo json_encode(['message' => $authTarget['message'] ?? 'Unauthorized: Assigned manager is outside your reporting hierarchy.']);
                return;
            }
        }
        $manager_id = $target_mgr;
    } else {
        $manager_id = $existing['manager_id'];
    }

    $allowed_statuses = ['Active', 'Completed', 'On Hold', 'Archived'];
    $status = isset($data['status']) && in_array($data['status'], $allowed_statuses, true) ? $data['status'] : $existing['status'];
    $start_date = array_key_exists('start_date', $data) ? $data['start_date'] : $existing['start_date'];
    $end_date = array_key_exists('end_date', $data) ? $data['end_date'] : $existing['end_date'];

    $updateStmt = $db->prepare("
        UPDATE projects 
        SET name = ?, client = ?, description = ?, manager_id = ?, status = ?, start_date = ?, end_date = ?, updated_at = NOW()
        WHERE id = ?
    ");

    $updateStmt->execute([
        $name, $client, $description, $manager_id, $status, $start_date, $end_date, $id
    ]);

    $fetchStmt = $db->prepare("SELECT * FROM projects WHERE id = ?");
    $fetchStmt->execute([$id]);
    $updated = $fetchStmt->fetch(PDO::FETCH_ASSOC);

    $oldManagerId = !empty($existing['manager_id']) ? (int)$existing['manager_id'] : 0;
    $newManagerId = !empty($manager_id) ? (int)$manager_id : 0;
    if ($newManagerId > 0 && $newManagerId !== $oldManagerId) {
        $callerUserId = (int)($user['user_id'] ?? $user['id'] ?? 0);
        notifyProjectManagerAssigned($db, $newManagerId, $callerUserId, (int)$id, (string)($updated['name'] ?? $name));
    }

    echo json_encode($updated);
});

Router::delete('/api/projects/{id}', function($id) {
    $user = Auth::user();
    $db = Database::getConnection();

    $user_roles = $user['roles'] ?? (!empty($user['role']) ? [$user['role']] : []);
    $is_admin = !empty(array_intersect(['Super Admin', 'HR Admin'], $user_roles));

    if (!$is_admin) {
        http_response_code(403);
        echo json_encode(['message' => 'Unauthorized: Only Super Admin or HR Admin can delete projects.']);
        return;
    }

    $stmt = $db->prepare("SELECT * FROM projects WHERE id = ? AND deleted_at IS NULL");
    $stmt->execute([$id]);
    $existing = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$existing) {
        http_response_code(404);
        echo json_encode(['message' => 'Project not found']);
        return;
    }

    $auth = authorizeProjectMutation($db, $user, !empty($existing['manager_id']) ? (int)$existing['manager_id'] : null);
    if (!$auth['ok']) {
        http_response_code($auth['status'] ?? 403);
        echo json_encode(['message' => $auth['message'] ?? 'Unauthorized project access.']);
        return;
    }

    $db->prepare("UPDATE projects SET deleted_at = NOW() WHERE id = ?")->execute([$id]);

    http_response_code(204);
});

// ==========================================
// TASKS CRUD
// ==========================================

Router::post('/api/projects/{id}/tasks', function($id) {
    $user = Auth::user();
    $db = Database::getConnection();
    global $input;
    $data = $input ?: json_decode(file_get_contents('php://input'), true) ?: [];

    $stmt = $db->prepare("SELECT * FROM projects WHERE id = ? AND deleted_at IS NULL");
    $stmt->execute([$id]);
    $existing = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$existing) {
        http_response_code(404);
        echo json_encode(['message' => 'Project not found']);
        return;
    }

    $auth = authorizeProjectMutation($db, $user, !empty($existing['manager_id']) ? (int)$existing['manager_id'] : null);
    if (!$auth['ok']) {
        http_response_code($auth['status'] ?? 403);
        echo json_encode(['message' => $auth['message'] ?? 'Unauthorized project access.']);
        return;
    }

    if (empty($data['name']) || trim($data['name']) === '') {
        http_response_code(422);
        echo json_encode(['message' => 'Validation error', 'errors' => ['name' => ['Name is required']]]);
        return;
    }

    $allowed_statuses = ['To Do', 'In Progress', 'Done', 'Blocked'];
    $status = !empty($data['status']) && in_array($data['status'], $allowed_statuses, true) ? $data['status'] : 'To Do';

    $insertStmt = $db->prepare("
        INSERT INTO tasks (project_id, name, description, status, created_at, updated_at)
        VALUES (?, ?, ?, ?, NOW(), NOW())
    ");

    $insertStmt->execute([
        $id,
        trim($data['name']),
        !empty($data['description']) ? trim($data['description']) : null,
        $status
    ]);

    $taskId = $db->lastInsertId();
    $taskStmt = $db->prepare("SELECT * FROM tasks WHERE id = ?");
    $taskStmt->execute([$taskId]);
    $task = $taskStmt->fetch(PDO::FETCH_ASSOC);

    http_response_code(201);
    echo json_encode($task);
});

Router::put('/api/projects/{projectId}/tasks/{taskId}', function($projectId, $taskId) {
    $user = Auth::user();
    $db = Database::getConnection();
    global $input;
    $data = $input ?: json_decode(file_get_contents('php://input'), true) ?: [];

    $stmt = $db->prepare("SELECT * FROM projects WHERE id = ? AND deleted_at IS NULL");
    $stmt->execute([$projectId]);
    $project = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$project) {
        http_response_code(404);
        echo json_encode(['message' => 'Project not found']);
        return;
    }

    $auth = authorizeProjectMutation($db, $user, !empty($project['manager_id']) ? (int)$project['manager_id'] : null);
    if (!$auth['ok']) {
        http_response_code($auth['status'] ?? 403);
        echo json_encode(['message' => $auth['message'] ?? 'Unauthorized project access.']);
        return;
    }

    $taskStmt = $db->prepare("SELECT * FROM tasks WHERE id = ? AND project_id = ? AND deleted_at IS NULL");
    $taskStmt->execute([$taskId, $projectId]);
    $task = $taskStmt->fetch(PDO::FETCH_ASSOC);

    if (!$task) {
        http_response_code(404);
        echo json_encode(['message' => 'Task not found in the specified project']);
        return;
    }

    $name = isset($data['name']) && trim($data['name']) !== '' ? trim($data['name']) : $task['name'];
    $description = array_key_exists('description', $data) ? $data['description'] : $task['description'];

    $allowed_statuses = ['To Do', 'In Progress', 'Done', 'Blocked'];
    $status = isset($data['status']) && in_array($data['status'], $allowed_statuses, true) ? $data['status'] : $task['status'];

    $updateStmt = $db->prepare("
        UPDATE tasks 
        SET name = ?, description = ?, status = ?, updated_at = NOW()
        WHERE id = ? AND project_id = ?
    ");

    $updateStmt->execute([$name, $description, $status, $taskId, $projectId]);

    $fetchTaskStmt = $db->prepare("SELECT * FROM tasks WHERE id = ? AND project_id = ?");
    $fetchTaskStmt->execute([$taskId, $projectId]);
    $updated = $fetchTaskStmt->fetch(PDO::FETCH_ASSOC);

    echo json_encode($updated);
});

Router::delete('/api/projects/{projectId}/tasks/{taskId}', function($projectId, $taskId) {
    $user = Auth::user();
    $db = Database::getConnection();

    $stmt = $db->prepare("SELECT * FROM projects WHERE id = ? AND deleted_at IS NULL");
    $stmt->execute([$projectId]);
    $project = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$project) {
        http_response_code(404);
        echo json_encode(['message' => 'Project not found']);
        return;
    }

    $auth = authorizeProjectMutation($db, $user, !empty($project['manager_id']) ? (int)$project['manager_id'] : null);
    if (!$auth['ok']) {
        http_response_code($auth['status'] ?? 403);
        echo json_encode(['message' => $auth['message'] ?? 'Unauthorized project access.']);
        return;
    }

    $taskStmt = $db->prepare("SELECT * FROM tasks WHERE id = ? AND project_id = ? AND deleted_at IS NULL");
    $taskStmt->execute([$taskId, $projectId]);
    $task = $taskStmt->fetch(PDO::FETCH_ASSOC);

    if (!$task) {
        http_response_code(404);
        echo json_encode(['message' => 'Task not found in the specified project']);
        return;
    }

    $db->prepare("UPDATE tasks SET deleted_at = NOW() WHERE id = ? AND project_id = ?")->execute([$taskId, $projectId]);

    http_response_code(204);
});

// ==========================================
// PROJECTS UTILIZATION
// ==========================================

Router::get('/api/projects-utilization', function() {
    $user = Auth::user();
    $db = Database::getConnection();

    $scope = resolveProjectsAccessScope($db, $user);

    $scopeParam = isset($_GET['scope']) ? trim((string)$_GET['scope']) : '';
    if ($scopeParam !== '' && $scopeParam !== 'mine') {
        http_response_code(422);
        echo json_encode(['message' => 'Validation error', 'errors' => ['scope' => ['Invalid scope parameter']]]);
        return;
    }

    $timesheetsTableExists = $db->query("SHOW TABLES LIKE 'timesheets'")->rowCount() > 0;

    if (!$timesheetsTableExists || ($scope['mode'] === 'empty' && $scopeParam !== 'mine')) {
        echo json_encode([
            'billable' => 0,
            'non_billable' => 0,
            'projects' => []
        ]);
        return;
    }

    $from = $_GET['from'] ?? null;
    $to = $_GET['to'] ?? null;

    $sql = "
        SELECT p.id as project_id, p.name, 
               COALESCE(SUM(t.hours), 0) as hours, 
               COALESCE(SUM(t.billable_hours), 0) as billable_hours, 
               COALESCE(SUM(t.non_billable_hours), 0) as non_billable_hours
        FROM projects p
        JOIN timesheets t ON p.id = t.project_id
        WHERE p.deleted_at IS NULL
    ";

    $params = [];

    if (in_array($scope['role_group'], ['hr_admin', 'hr_executive', 'manager'], true)) {
        if ($scopeParam === 'mine') {
            $callerEmpId = (int)($scope['caller_emp_id'] ?? 0);
            if ($callerEmpId <= 0) {
                echo json_encode([
                    'billable' => 0,
                    'non_billable' => 0,
                    'projects' => []
                ]);
                return;
            }
            $sql .= " AND t.employee_id = ?";
            $params[] = $callerEmpId;
        } else {
            $teamIds = array_values(array_unique(array_filter(array_map('intval', $scope['team_ids'] ?? []))));
            if (empty($teamIds)) {
                echo json_encode([
                    'billable' => 0,
                    'non_billable' => 0,
                    'projects' => []
                ]);
                return;
            }
            $placeholders = implode(',', array_fill(0, count($teamIds), '?'));
            $sql .= " AND t.employee_id IN ($placeholders)";
            $params = array_merge($params, $teamIds);
        }
    } elseif ($scope['mode'] === 'self') {
        $sql .= " AND t.employee_id = ?";
        $params[] = $scope['caller_emp_id'];
    }

    if (!empty($from)) {
        $sql .= " AND t.date >= ?";
        $params[] = $from;
    }
    if (!empty($to)) {
        $sql .= " AND t.date <= ?";
        $params[] = $to;
    }

    $sql .= " GROUP BY p.id, p.name";

    $stmt = $db->prepare($sql);
    $stmt->execute($params);
    $projects = $stmt->fetchAll(PDO::FETCH_ASSOC);

    $totalBillable = 0;
    $totalNonBillable = 0;

    foreach ($projects as $p) {
        $totalBillable += $p['billable_hours'];
        $totalNonBillable += $p['non_billable_hours'];
    }

    echo json_encode([
        'billable' => $totalBillable,
        'non_billable' => $totalNonBillable,
        'projects' => $projects
    ]);
});
