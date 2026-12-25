<?php
require_once __DIR__ . '/core/Router.php';
require_once __DIR__ . '/core/Database.php';
require_once __DIR__ . '/core/Auth.php';

// ==========================================
// HELPDESK CRUD (Support Tickets)
// ==========================================

if (!function_exists('resolveHelpdeskAccessScope')) {
    function resolveHelpdeskAccessScope(PDO $db, array $user): array {
        $roles = $user['roles'] ?? [];
        if (!empty($user['role']) && !in_array($user['role'], $roles, true)) {
            $roles[] = $user['role'];
        }
        $userId = (int)($user['user_id'] ?? $user['id'] ?? 0);
        $callerEmpId = !empty($user['employee_id'])
            ? (int)$user['employee_id']
            : (function_exists('getLoggedInEmployeeId') ? (int)getLoggedInEmployeeId($userId, $db) : 0);

        if (in_array('Super Admin', $roles, true)) {
            return ['type' => 'all', 'caller_user_id' => $userId, 'caller_emp_id' => $callerEmpId, 'allowed_emp_ids' => []];
        }

        if (in_array('HR Admin', $roles, true)) {
            $hrScope = function_exists('resolveHrAdminHierarchyScope')
                ? resolveHrAdminHierarchyScope($db, $user)
                : ['caller_emp_id' => 0, 'team_ids' => []];
            $hrEmpId = (int)($hrScope['caller_emp_id'] ?? 0);
            $teamIds = array_values(array_map('intval', $hrScope['team_ids'] ?? []));
            $allowedIds = $hrEmpId > 0 ? array_values(array_unique(array_merge([$hrEmpId], $teamIds))) : [];
            return ['type' => 'hr_admin', 'caller_user_id' => $userId, 'caller_emp_id' => $hrEmpId, 'allowed_emp_ids' => $allowedIds];
        }

        if (in_array('Manager', $roles, true)) {
            $mgrScope = function_exists('resolveManagerHierarchyScope')
                ? resolveManagerHierarchyScope($db, $user)
                : null;
            if ($mgrScope !== null) {
                $mgrEmpId = (int)($mgrScope['caller_emp_id'] ?? 0);
                $teamIds = array_values(array_map('intval', $mgrScope['team_ids'] ?? []));
                $allowedIds = $mgrEmpId > 0 ? array_values(array_unique(array_merge([$mgrEmpId], $teamIds))) : [];
                return ['type' => 'manager', 'caller_user_id' => $userId, 'caller_emp_id' => $mgrEmpId, 'allowed_emp_ids' => $allowedIds];
            }
            $desc = ($callerEmpId > 0 && function_exists('getEmployeeDescendantIds'))
                ? array_map('intval', getEmployeeDescendantIds($db, $callerEmpId))
                : [];
            $allowedIds = $callerEmpId > 0 ? array_values(array_unique(array_merge([$callerEmpId], $desc))) : [];
            return ['type' => 'manager', 'caller_user_id' => $userId, 'caller_emp_id' => $callerEmpId, 'allowed_emp_ids' => $allowedIds];
        }

        return ['type' => 'self', 'caller_user_id' => $userId, 'caller_emp_id' => $callerEmpId, 'allowed_emp_ids' => $callerEmpId > 0 ? [$callerEmpId] : []];
    }
}

if (!function_exists('buildHelpdeskScopeWhere')) {
    function buildHelpdeskScopeWhere(array $scope, string $alias = 'st'): array {
        $colEmp = $alias ? "$alias.employee_id" : 'employee_id';
        $colAsg = $alias ? "$alias.assigned_to" : 'assigned_to';
        $callerEmpId = (int)($scope['caller_emp_id'] ?? 0);
        $callerUserId = (int)($scope['caller_user_id'] ?? 0);

        if ($scope['type'] === 'all') {
            return ['1=1', []];
        }
        if ($scope['type'] === 'hr_admin') {
            if (empty($scope['allowed_emp_ids'])) {
                return ['1=0', []];
            }
            $placeholders = implode(',', array_fill(0, count($scope['allowed_emp_ids']), '?'));
            $params = array_merge($scope['allowed_emp_ids'], [$callerUserId]);
            return ["($colEmp IN ($placeholders) OR $colAsg = ?)", $params];
        }
        if ($scope['type'] === 'manager') {
            if (empty($scope['allowed_emp_ids'])) {
                return $callerUserId > 0 ? ["$colAsg = ?", [$callerUserId]] : ['1=0', []];
            }
            $placeholders = implode(',', array_fill(0, count($scope['allowed_emp_ids']), '?'));
            $params = array_merge($scope['allowed_emp_ids'], [$callerUserId]);
            return ["($colEmp IN ($placeholders) OR $colAsg = ?)", $params];
        }
        if ($callerEmpId <= 0) {
            return ['1=0', []];
        }
        return ["($colEmp = ? OR $colAsg = ?)", [$callerEmpId, $callerUserId]];
    }
}

Router::get('/api/support-tickets', function() {
    $user = Auth::user();
    $db = Database::getConnection();
    $scope = resolveHelpdeskAccessScope($db, $user);

    [$whereSql, $params] = buildHelpdeskScopeWhere($scope, 'st');
    if ($whereSql === '1=0') {
        echo json_encode(['data' => [], 'current_page' => 1, 'last_page' => 1, 'total' => 0]);
        return;
    }

    $sql = "
        SELECT st.*, 
               e.first_name as emp_fn, e.last_name as emp_ln, e.employee_code,
               a.first_name as asg_fn, a.last_name as asg_ln
        FROM support_tickets st
        LEFT JOIN employees e ON st.employee_id = e.id
        LEFT JOIN employees a ON st.assigned_to = a.user_id AND a.deleted_at IS NULL
        WHERE $whereSql
        ORDER BY st.id DESC
    ";
    
    $stmt = $db->prepare($sql);
    $stmt->execute($params);
    $tickets = $stmt->fetchAll(PDO::FETCH_ASSOC);
    
    $formatted = [];
    foreach ($tickets as $t) {
        $formatted[] = [
            'id' => $t['id'],
            'ticket_number' => $t['ticket_number'],
            'problem' => $t['problem'],
            'category' => $t['category'],
            'priority' => $t['priority'],
            'status' => $t['status'],
            'resolution_notes' => $t['resolution_notes'],
            'created_at' => $t['created_at'],
            'updated_at' => $t['updated_at'],
            'employee' => [
                'id' => $t['employee_id'],
                'first_name' => $t['emp_fn'],
                'last_name' => $t['emp_ln'],
                'employee_code' => $t['employee_code']
            ],
            'assigned_agent' => $t['assigned_to'] ? [
                'id' => $t['assigned_to'],
                'first_name' => $t['asg_fn'],
                'last_name' => $t['asg_ln']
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

Router::post('/api/support-tickets', function() {
    $user = Auth::user();
    $db = Database::getConnection();
    $scope = resolveHelpdeskAccessScope($db, $user);
    global $input;
    $data = $input ?: [];
    
    if (empty($data['problem']) || empty($data['category']) || empty($data['priority'])) {
        http_response_code(422);
        echo json_encode(['message' => 'Validation error', 'errors' => ['fields' => ['Required fields missing']]]);
        return;
    }
    
    $hasExplicitEmp = isset($data['employee_id']) && $data['employee_id'] !== '' && $data['employee_id'] !== null;
    $employee_id = $hasExplicitEmp ? (int)$data['employee_id'] : (int)$scope['caller_emp_id'];

    if ($employee_id <= 0) {
        http_response_code($scope['type'] === 'all' ? 422 : 403);
        echo json_encode(['message' => 'No employee record associated with this user.']);
        return;
    }

    $empCheck = $db->prepare("SELECT id FROM employees WHERE id = ? AND deleted_at IS NULL LIMIT 1");
    $empCheck->execute([$employee_id]);
    if (!$empCheck->fetchColumn()) {
        http_response_code(404);
        echo json_encode(['message' => 'Target employee not found.']);
        return;
    }

    if ($scope['type'] === 'hr_admin') {
        $auth = authorizeHrAdminTargetEmployee($db, $user, $employee_id, true);
        if (empty($auth['ok'])) {
            http_response_code(403);
            echo json_encode(['message' => $auth['message'] ?? 'Unauthorized: Employee is outside your reporting hierarchy.']);
            return;
        }
    } elseif ($scope['type'] !== 'all' && $employee_id !== $scope['caller_emp_id']) {
        http_response_code(403);
        echo json_encode(['message' => 'Unauthorized: You can only create support tickets for yourself.']);
        return;
    }
    
    // Generate ticket number e.g. TKT-20261008-0001
    $ticket_number = 'TKT-' . date('Ymd') . '-' . rand(1000, 9999);
    
    $stmt = $db->prepare("
        INSERT INTO support_tickets (ticket_number, employee_id, problem, category, priority, status, created_at, updated_at)
        VALUES (?, ?, ?, ?, ?, 'Open', NOW(), NOW())
    ");
    
    try {
        $stmt->execute([
            $ticket_number,
            $employee_id,
            $data['problem'],
            $data['category'],
            $data['priority']
        ]);
        
        $id = $db->lastInsertId();
        $newRecord = $db->query("SELECT * FROM support_tickets WHERE id = $id")->fetch(PDO::FETCH_ASSOC);
        echo json_encode($newRecord);
    } catch (PDOException $e) {
        http_response_code(500);
        echo json_encode(['message' => 'Database error', 'error' => $e->getMessage()]);
    }
});

Router::patch('/api/support-tickets/{id}/status', function($id) {
    $user = Auth::user();
    $db = Database::getConnection();
    $scope = resolveHelpdeskAccessScope($db, $user);
    global $input;
    $data = $input ?: [];
    
    if (empty($data['status'])) {
        http_response_code(422);
        echo json_encode(['message' => 'Validation error', 'errors' => ['status' => ['Status is required']]]);
        return;
    }

    $tStmt = $db->prepare("
        SELECT st.*, e.manager_id
        FROM support_tickets st
        LEFT JOIN employees e ON st.employee_id = e.id
        WHERE st.id = ?
        LIMIT 1
    ");
    $tStmt->execute([$id]);
    $ticket = $tStmt->fetch(PDO::FETCH_ASSOC);
    if (!$ticket) {
        http_response_code(404);
        echo json_encode(['message' => 'Ticket not found']);
        return;
    }

    $callerEmpId = (int)$scope['caller_emp_id'];
    $callerUserId = (int)($scope['caller_user_id'] ?? 0);
    $ticketEmpId = (int)($ticket['employee_id'] ?? 0);
    $ticketAsgId = (int)($ticket['assigned_to'] ?? 0);
    $isAssignee = ($callerUserId > 0 && $ticketAsgId === $callerUserId);

    if ($scope['type'] === 'hr_admin') {
        $auth = authorizeHrAdminTargetEmployee($db, $user, $ticketEmpId, true);
        if (empty($auth['ok']) && !$isAssignee) {
            http_response_code(403);
            echo json_encode(['message' => 'Unauthorized: Ticket is outside your reporting hierarchy.']);
            return;
        }
    } elseif ($scope['type'] === 'manager') {
        $isTeam = $callerEmpId > 0 && in_array($ticketEmpId, $scope['allowed_emp_ids'], true);
        if (!$isTeam && !$isAssignee) {
            http_response_code(403);
            echo json_encode(['message' => 'Unauthorized: You do not have permission to update this ticket.']);
            return;
        }
    } elseif ($scope['type'] !== 'all') {
        $isOwner = ($callerEmpId > 0 && $ticketEmpId === $callerEmpId);
        if (!$isOwner && !$isAssignee) {
            http_response_code(403);
            echo json_encode(['message' => 'Unauthorized: You can only update your own or assigned tickets.']);
            return;
        }
    }
    
    $stmt = $db->prepare("UPDATE support_tickets SET status = ?, updated_at = NOW() WHERE id = ?");
    $stmt->execute([$data['status'], $id]);
    
    echo json_encode(['message' => 'Ticket status updated successfully']);
});

Router::get('/api/support-tickets-status-counts', function() {
    $user = Auth::user();
    $db = Database::getConnection();
    $scope = resolveHelpdeskAccessScope($db, $user);

    [$whereSql, $params] = buildHelpdeskScopeWhere($scope, '');
    $counts = [];
    if ($whereSql !== '1=0') {
        $sql = "SELECT status, COUNT(*) as count FROM support_tickets WHERE $whereSql GROUP BY status";
        $stmt = $db->prepare($sql);
        $stmt->execute($params);
        $counts = $stmt->fetchAll(PDO::FETCH_KEY_PAIR);
    }
    
    // Ensure all standard statuses are present
    $standard_statuses = ['Open', 'Assigned', 'In Progress', 'Waiting', 'Resolved', 'Closed'];
    $result = [];
    $total = 0;
    
    foreach ($standard_statuses as $status) {
        $count = (int)($counts[$status] ?? 0);
        $result[$status] = $count;
        $total += $count;
    }
    
    $result['Total'] = $total;
    
    echo json_encode($result);
});
