<?php
require_once __DIR__ . '/core/Router.php';
require_once __DIR__ . '/core/Database.php';
require_once __DIR__ . '/core/Auth.php';

// ==========================================
// ASSETS CRUD
// ==========================================

if (!function_exists('resolveAssetAccessScope')) {
    function resolveAssetAccessScope(PDO $db, array $user): array {
        $roles = $user['roles'] ?? [];
        if (!empty($user['role']) && !in_array($user['role'], $roles, true)) {
            $roles[] = $user['role'];
        }
        $userId = (int)($user['user_id'] ?? $user['id'] ?? 0);
        $callerEmpId = !empty($user['employee_id'])
            ? (int)$user['employee_id']
            : (function_exists('getLoggedInEmployeeId') ? (int)getLoggedInEmployeeId($userId, $db) : 0);

        if (in_array('Super Admin', $roles, true)) {
            return ['type' => 'all', 'can_manage' => true, 'caller_emp_id' => $callerEmpId, 'allowed_emp_ids' => []];
        }

        if (in_array('HR Admin', $roles, true)) {
            $hrScope = function_exists('resolveHrAdminHierarchyScope')
                ? resolveHrAdminHierarchyScope($db, $user)
                : ['caller_emp_id' => 0, 'team_ids' => []];
            $hrEmpId = (int)($hrScope['caller_emp_id'] ?? 0);
            $teamIds = array_values(array_map('intval', $hrScope['team_ids'] ?? []));
            $allowedIds = $hrEmpId > 0 ? array_values(array_unique(array_merge([$hrEmpId], $teamIds))) : [];
            return ['type' => 'hr_admin', 'can_manage' => true, 'caller_emp_id' => $hrEmpId, 'allowed_emp_ids' => $allowedIds];
        }

        if (in_array('HR Executive', $roles, true)) {
            $hrExecScope = function_exists('resolveHrExecutiveHierarchyScope')
                ? resolveHrExecutiveHierarchyScope($db, $user)
                : ['caller_emp_id' => 0, 'team_ids' => []];
            $hreEmpId = (int)($hrExecScope['caller_emp_id'] ?? 0);
            $teamIds = array_values(array_map('intval', $hrExecScope['team_ids'] ?? []));
            $allowedIds = $hreEmpId > 0 ? array_values(array_unique(array_merge([$hreEmpId], $teamIds))) : [];
            return ['type' => 'hr_executive', 'can_manage' => true, 'caller_emp_id' => $hreEmpId, 'allowed_emp_ids' => $allowedIds];
        }

        if (in_array('Manager', $roles, true) && $callerEmpId > 0) {
            $desc = function_exists('getEmployeeDescendantIds')
                ? array_map('intval', getEmployeeDescendantIds($db, $callerEmpId))
                : [];
            $allowedIds = array_values(array_unique(array_merge([$callerEmpId], $desc)));
            return ['type' => 'manager', 'can_manage' => false, 'caller_emp_id' => $callerEmpId, 'allowed_emp_ids' => $allowedIds];
        }

        return ['type' => 'self', 'can_manage' => false, 'caller_emp_id' => $callerEmpId, 'allowed_emp_ids' => $callerEmpId > 0 ? [$callerEmpId] : []];
    }
}

if (!function_exists('requireAssetManagerOrFail')) {
    function requireAssetManagerOrFail(array $scope): void {
        if (empty($scope['can_manage'])) {
            http_response_code(403);
            echo json_encode(['message' => 'Unauthorized: Only Super Admin, HR Admin, or HR Executive can manage assets.']);
            exit();
        }
    }
}

Router::get('/api/assets', function() {
    $user = Auth::user();
    $db = Database::getConnection();
    $scope = resolveAssetAccessScope($db, $user);
    
    $stmt = $db->query("
        SELECT a.*, 
               aa.employee_id, e.first_name, e.last_name, e.employee_code
        FROM assets a
        LEFT JOIN asset_assignments aa ON a.id = aa.asset_id AND aa.status = 'Active'
        LEFT JOIN employees e ON aa.employee_id = e.id
        WHERE a.deleted_at IS NULL
        ORDER BY a.id DESC
    ");
    $assets = $stmt->fetchAll(PDO::FETCH_ASSOC);
    
    $formatted = [];
    foreach ($assets as $a) {
        $assigneeEmpId = $a['employee_id'] ? (int)$a['employee_id'] : 0;
        $canSeeAssignee = $assigneeEmpId > 0 && ($scope['type'] === 'all' || in_array($assigneeEmpId, $scope['allowed_emp_ids'], true));
        $formatted[] = [
            'id' => $a['id'],
            'asset_id' => $a['asset_id'],
            'type' => $a['type'],
            'name' => $a['name'],
            'serial_number' => $a['serial_number'],
            'purchase_date' => $a['purchase_date'],
            'condition' => $a['condition'],
            'status' => $a['status'],
            'created_at' => $a['created_at'],
            'updated_at' => $a['updated_at'],
            'current_assignee' => $canSeeAssignee ? [
                'id' => $a['employee_id'],
                'first_name' => $a['first_name'],
                'last_name' => $a['last_name'],
                'employee_code' => $a['employee_code']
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

Router::post('/api/assets', function() {
    $user = Auth::user();
    $db = Database::getConnection();
    $scope = resolveAssetAccessScope($db, $user);
    requireAssetManagerOrFail($scope);
    global $input;
    $data = $input ?: [];
    
    if (empty($data['name']) || empty($data['asset_id']) || empty($data['type'])) {
        http_response_code(422);
        echo json_encode(['message' => 'Validation error', 'errors' => ['fields' => ['Required fields missing']]]);
        return;
    }
    
    $stmt = $db->prepare("
        INSERT INTO assets (asset_id, type, name, serial_number, purchase_date, `condition`, status, created_at, updated_at)
        VALUES (?, ?, ?, ?, ?, ?, 'Unassigned', NOW(), NOW())
    ");
    
    try {
        $stmt->execute([
            $data['asset_id'],
            $data['type'],
            $data['name'],
            $data['serial_number'] ?? null,
            $data['purchase_date'] ?? null,
            $data['condition'] ?? 'New'
        ]);
        
        $id = $db->lastInsertId();
        $newRecord = $db->query("SELECT * FROM assets WHERE id = $id")->fetch(PDO::FETCH_ASSOC);
        echo json_encode($newRecord);
    } catch (PDOException $e) {
        http_response_code(500);
        echo json_encode(['message' => 'Database error', 'error' => $e->getMessage()]);
    }
});

Router::put('/api/assets/{id}', function($id) {
    $user = Auth::user();
    $db = Database::getConnection();
    $scope = resolveAssetAccessScope($db, $user);
    requireAssetManagerOrFail($scope);
    global $input;
    $data = $input ?: [];
    
    $stmt = $db->prepare("
        UPDATE assets 
        SET type = ?, name = ?, serial_number = ?, purchase_date = ?, `condition` = ?, updated_at = NOW()
        WHERE id = ?
    ");
    $stmt->execute([
        $data['type'] ?? '',
        $data['name'] ?? '',
        $data['serial_number'] ?? null,
        $data['purchase_date'] ?? null,
        $data['condition'] ?? 'Good',
        $id
    ]);
    
    echo json_encode(['message' => 'Asset updated successfully']);
});

Router::delete('/api/assets/{id}', function($id) {
    $user = Auth::user();
    $db = Database::getConnection();
    $scope = resolveAssetAccessScope($db, $user);
    requireAssetManagerOrFail($scope);
    $db->prepare("UPDATE assets SET deleted_at = NOW() WHERE id = ?")->execute([$id]);
    http_response_code(204);
});

Router::post('/api/assets/{id}/assign', function($id) {
    $user = Auth::user();
    $db = Database::getConnection();
    $scope = resolveAssetAccessScope($db, $user);
    requireAssetManagerOrFail($scope);
    global $input;
    $data = $input ?: [];
    
    if (empty($data['employee_id']) || empty($data['assigned_date'])) {
        http_response_code(422);
        echo json_encode(['message' => 'Validation error', 'errors' => ['fields' => ['Required fields missing']]]);
        return;
    }

    $assetStmt = $db->prepare("SELECT id, status FROM assets WHERE id = ? AND deleted_at IS NULL LIMIT 1");
    $assetStmt->execute([$id]);
    $asset = $assetStmt->fetch(PDO::FETCH_ASSOC);
    if (!$asset) {
        http_response_code(404);
        echo json_encode(['message' => 'Asset not found']);
        return;
    }
    if ($asset['status'] === 'Assigned') {
        http_response_code(422);
        echo json_encode(['message' => 'Asset is already assigned']);
        return;
    }

    $targetEmpId = (int)$data['employee_id'];
    $empStmt = $db->prepare("SELECT id FROM employees WHERE id = ? AND deleted_at IS NULL LIMIT 1");
    $empStmt->execute([$targetEmpId]);
    if (!$empStmt->fetchColumn()) {
        http_response_code(404);
        echo json_encode(['message' => 'Employee not found']);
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
    
    $db->beginTransaction();
    try {
        // Insert assignment
        $stmt = $db->prepare("
            INSERT INTO asset_assignments (asset_id, employee_id, assigned_date, condition_at_assignment, status, notes, created_at, updated_at)
            VALUES (?, ?, ?, ?, 'Active', ?, NOW(), NOW())
        ");
        $stmt->execute([
            $id,
            $data['employee_id'],
            $data['assigned_date'],
            $data['condition_at_assignment'] ?? 'Good',
            $data['notes'] ?? null
        ]);
        
        // Update asset status
        $db->prepare("UPDATE assets SET status = 'Assigned', updated_at = NOW() WHERE id = ?")->execute([$id]);
        
        $db->commit();
        echo json_encode(['message' => 'Asset assigned successfully']);
    } catch (Exception $e) {
        $db->rollBack();
        http_response_code(500);
        echo json_encode(['message' => 'Failed to assign asset', 'error' => $e->getMessage()]);
    }
});

Router::post('/api/assets/{id}/return', function($id) {
    $user = Auth::user();
    $db = Database::getConnection();
    $scope = resolveAssetAccessScope($db, $user);
    requireAssetManagerOrFail($scope);
    global $input;
    $data = $input ?: [];
    
    if (empty($data['returned_date'])) {
        http_response_code(422);
        echo json_encode(['message' => 'Validation error', 'errors' => ['returned_date' => ['Return date is required']]]);
        return;
    }

    $actStmt = $db->prepare("SELECT id, employee_id FROM asset_assignments WHERE asset_id = ? AND status = 'Active' LIMIT 1");
    $actStmt->execute([$id]);
    $activeAssign = $actStmt->fetch(PDO::FETCH_ASSOC);
    if (!$activeAssign) {
        http_response_code(404);
        echo json_encode(['message' => 'No active assignment found for this asset']);
        return;
    }

    if ($scope['type'] === 'hr_admin') {
        $auth = authorizeHrAdminTargetEmployee($db, $user, (int)$activeAssign['employee_id'], true);
        if (empty($auth['ok'])) {
            http_response_code(403);
            echo json_encode(['message' => $auth['message'] ?? 'Unauthorized: Assignee is outside your reporting hierarchy.']);
            return;
        }
    } elseif ($scope['type'] === 'hr_executive') {
        $auth = authorizeHrExecutiveTargetEmployee($db, $user, (int)$activeAssign['employee_id'], true);
        if (empty($auth['ok'])) {
            http_response_code(403);
            echo json_encode(['message' => $auth['message'] ?? 'Unauthorized: Assignee is outside your reporting hierarchy.']);
            return;
        }
    }
    
    $db->beginTransaction();
    try {
        // Update assignment
        $stmt = $db->prepare("
            UPDATE asset_assignments 
            SET returned_date = ?, condition_at_return = ?, status = 'Returned', notes = CONCAT_WS('\n', notes, ?), updated_at = NOW()
            WHERE asset_id = ? AND status = 'Active'
        ");
        $stmt->execute([
            $data['returned_date'],
            $data['condition_at_return'] ?? 'Good',
            $data['notes'] ?? null,
            $id
        ]);
        
        // Update asset status and condition
        $db->prepare("UPDATE assets SET status = 'Unassigned', `condition` = ?, updated_at = NOW() WHERE id = ?")->execute([
            $data['condition_at_return'] ?? 'Good',
            $id
        ]);
        
        $db->commit();
        echo json_encode(['message' => 'Asset returned successfully']);
    } catch (Exception $e) {
        $db->rollBack();
        http_response_code(500);
        echo json_encode(['message' => 'Failed to return asset', 'error' => $e->getMessage()]);
    }
});

Router::get('/api/asset-assignments', function() {
    $user = Auth::user();
    $db = Database::getConnection();
    $scope = resolveAssetAccessScope($db, $user);

    $whereSql = '';
    $params = [];
    if ($scope['type'] !== 'all') {
        if (empty($scope['allowed_emp_ids'])) {
            echo json_encode(['data' => [], 'current_page' => 1, 'last_page' => 1, 'total' => 0]);
            return;
        }
        $placeholders = implode(',', array_fill(0, count($scope['allowed_emp_ids']), '?'));
        $whereSql = "WHERE aa.employee_id IN ($placeholders)";
        $params = $scope['allowed_emp_ids'];
    }
    
    $stmt = $db->prepare("
        SELECT aa.*, 
               a.name as asset_name, a.asset_id as asset_code, a.type as asset_type,
               e.first_name, e.last_name, e.employee_code
        FROM asset_assignments aa
        JOIN assets a ON aa.asset_id = a.id
        JOIN employees e ON aa.employee_id = e.id
        $whereSql
        ORDER BY aa.id DESC
    ");
    $stmt->execute($params);
    $assignments = $stmt->fetchAll(PDO::FETCH_ASSOC);
    
    $formatted = [];
    foreach ($assignments as $aa) {
        $formatted[] = [
            'id' => $aa['id'],
            'asset_id' => $aa['asset_id'],
            'employee_id' => $aa['employee_id'],
            'assigned_date' => $aa['assigned_date'],
            'returned_date' => $aa['returned_date'],
            'condition_at_assignment' => $aa['condition_at_assignment'],
            'condition_at_return' => $aa['condition_at_return'],
            'status' => $aa['status'],
            'notes' => $aa['notes'],
            'created_at' => $aa['created_at'],
            'updated_at' => $aa['updated_at'],
            'asset' => [
                'id' => $aa['asset_id'],
                'name' => $aa['asset_name'],
                'asset_id' => $aa['asset_code'],
                'type' => $aa['asset_type']
            ],
            'employee' => [
                'id' => $aa['employee_id'],
                'first_name' => $aa['first_name'],
                'last_name' => $aa['last_name'],
                'employee_code' => $aa['employee_code']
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
