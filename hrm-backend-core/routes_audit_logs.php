<?php
require_once __DIR__ . '/core/Router.php';
require_once __DIR__ . '/core/Database.php';
require_once __DIR__ . '/core/Auth.php';

// ==========================================
// AUDIT LOGS MODULE
// ==========================================

if (!function_exists('resolveAuditLogAccessScope')) {
    /**
     * Resolves audit-log access scope.
     * - Super Admin & Finance/Payroll Admin: organization-wide (unrestricted).
     * - HR Admin: restricted to logs reliably tied to own/reportee employees.
     * - Other roles: denied (403).
     */
    function resolveAuditLogAccessScope(PDO $db, array $caller): array {
        $roles = $caller['roles'] ?? [];
        if (!empty($caller['role']) && !in_array($caller['role'], $roles, true)) {
            $roles[] = $caller['role'];
        }

        if (in_array('Super Admin', $roles, true) || in_array('Finance/Payroll Admin', $roles, true)) {
            return ['ok' => true, 'restricted' => false, 'allowed_emp_ids' => [], 'allowed_user_ids' => []];
        }

        if (in_array('HR Admin', $roles, true)) {
            $hrScope = function_exists('resolveHrAdminHierarchyScope')
                ? resolveHrAdminHierarchyScope($db, $caller)
                : ['caller_emp_id' => 0, 'team_ids' => []];

            $callerEmpId = (int)($hrScope['caller_emp_id'] ?? 0);
            $teamIds = array_values(array_map('intval', $hrScope['team_ids'] ?? []));
            $allowedEmpIds = $callerEmpId > 0
                ? array_values(array_unique(array_merge([$callerEmpId], $teamIds)))
                : [];

            $allowedUserIds = [];
            if (!empty($allowedEmpIds)) {
                $placeholders = implode(',', array_fill(0, count($allowedEmpIds), '?'));
                $uStmt = $db->prepare("SELECT DISTINCT user_id FROM employees WHERE id IN ($placeholders) AND deleted_at IS NULL AND user_id IS NOT NULL");
                $uStmt->execute($allowedEmpIds);
                $allowedUserIds = array_values(array_map('intval', $uStmt->fetchAll(PDO::FETCH_COLUMN)));
                $callerUserId = (int)($caller['user_id'] ?? $caller['id'] ?? 0);
                if ($callerUserId > 0 && !in_array($callerUserId, $allowedUserIds, true)) {
                    $allowedUserIds[] = $callerUserId;
                }
            }

            return [
                'ok' => true,
                'restricted' => true,
                'caller_emp_id' => $callerEmpId,
                'allowed_emp_ids' => $allowedEmpIds,
                'allowed_user_ids' => $allowedUserIds,
            ];
        }

        return [
            'ok' => false,
            'status' => 403,
            'message' => 'Unauthorized: Audit logs access denied.',
        ];
    }
}

if (!function_exists('buildAuditLogHrAdminWhereClause')) {
    function buildAuditLogHrAdminWhereClause(array $allowedEmpIds): array {
        $empIn1 = [];
        $empIn2 = [];
        $params = [];
        foreach (array_values($allowedEmpIds) as $idx => $eid) {
            $k1 = ':al_emp1_' . $idx;
            $k2 = ':al_emp2_' . $idx;
            $empIn1[] = $k1;
            $empIn2[] = $k2;
            $params[$k1] = (int)$eid;
            $params[$k2] = (int)$eid;
        }
        $inSql1 = implode(',', $empIn1);
        $inSql2 = implode(',', $empIn2);

        // Only expose records reliably tied to an employee in the HR Admin's hierarchy:
        // 1. Employee entity records whose target entity_id is in allowedEmpIds.
        // 2. Non-Employee, non-payroll/salary/org-config records whose employee_id is in allowedEmpIds.
        $sql = "(
            (a.entity_type = 'Employee' AND a.entity_id IN ($inSql1))
            OR (
                (a.entity_type IS NULL OR a.entity_type NOT IN ('Employee', 'Payroll', 'SalaryStructure', 'Payslip', 'StatutoryRule', 'CompanySetting'))
                AND a.employee_id IN ($inSql2)
            )
        )";
        return [$sql, $params];
    }
}

if (!function_exists('isAuditLogRecordAllowedForHrAdmin')) {
    function isAuditLogRecordAllowedForHrAdmin(array $log, array $allowedEmpIds): bool {
        if (empty($allowedEmpIds)) {
            return false;
        }
        $entityType = (string)($log['entity_type'] ?? '');
        $entityId = isset($log['entity_id']) ? (int)$log['entity_id'] : 0;
        $empId = isset($log['employee_id']) ? (int)$log['employee_id'] : 0;

        if ($entityType === 'Employee') {
            return $entityId > 0 && in_array($entityId, $allowedEmpIds, true);
        }

        if (in_array($entityType, ['Payroll', 'SalaryStructure', 'Payslip', 'StatutoryRule', 'CompanySetting'], true)) {
            return false;
        }

        return $empId > 0 && in_array($empId, $allowedEmpIds, true);
    }
}

Router::get('/api/audit-logs', function() {
    $caller = Auth::user();
    $db = Database::getConnection();
    $scope = resolveAuditLogAccessScope($db, $caller);
    if (!$scope['ok']) {
        http_response_code($scope['status'] ?? 403);
        echo json_encode(['message' => $scope['message'] ?? 'Unauthorized: Audit logs access denied.']);
        return;
    }

    $page = isset($_GET['page']) ? max(1, (int)$_GET['page']) : 1;
    $limit = isset($_GET['per_page']) ? max(1, min(100, (int)$_GET['per_page'])) : 15;
    $offset = ($page - 1) * $limit;

    if ($scope['restricted']) {
        if (!empty($_GET['user_id'])) {
            $reqUid = is_numeric($_GET['user_id']) ? (int)$_GET['user_id'] : 0;
            if ($reqUid <= 0 || !in_array($reqUid, $scope['allowed_user_ids'], true)) {
                http_response_code(403);
                echo json_encode(['message' => 'Unauthorized: Requested user is outside your reporting hierarchy.']);
                return;
            }
        }
        if (empty($scope['allowed_emp_ids'])) {
            echo json_encode([
                'data' => [],
                'current_page' => $page,
                'last_page' => 1,
                'total' => 0
            ]);
            return;
        }
    }
    
    $where = [];
    $params = [];

    if ($scope['restricted']) {
        [$hrWhereSql, $hrParams] = buildAuditLogHrAdminWhereClause($scope['allowed_emp_ids']);
        $where[] = $hrWhereSql;
        $params = array_merge($params, $hrParams);
    }
    
    if (!empty($_GET['action'])) {
        $where[] = "a.action = :al_action";
        $params[':al_action'] = $_GET['action'];
    }
    
    if (!empty($_GET['user_id'])) {
        $where[] = "a.user_id = :al_user_id";
        $params[':al_user_id'] = (int)$_GET['user_id'];
    }
    
    if (!empty($_GET['date_from'])) {
        $where[] = "DATE(a.created_at) >= :al_date_from";
        $params[':al_date_from'] = $_GET['date_from'];
    }
    
    if (!empty($_GET['date_to'])) {
        $where[] = "DATE(a.created_at) <= :al_date_to";
        $params[':al_date_to'] = $_GET['date_to'];
    }
    
    $whereClause = !empty($where) ? "WHERE " . implode(' AND ', $where) : "";
    
    // Total count
    $countStmt = $db->prepare("SELECT COUNT(*) FROM audit_logs a $whereClause");
    $countStmt->execute($params);
    $total = (int)$countStmt->fetchColumn();
    $last_page = $total > 0 ? (int)ceil($total / $limit) : 1;
    
    // Fetch records
    $query = "
        SELECT 
            a.*,
            u.name as user_name,
            u.email as user_email
        FROM audit_logs a
        LEFT JOIN users u ON a.user_id = u.id
        $whereClause
        ORDER BY a.created_at DESC
        LIMIT $limit OFFSET $offset
    ";
    
    $stmt = $db->prepare($query);
    $stmt->execute($params);
    $logs = $stmt->fetchAll(PDO::FETCH_ASSOC);
    
    $formatted = [];
    foreach ($logs as $log) {
        $log['old_values'] = json_decode($log['old_values'], true);
        $log['new_values'] = json_decode($log['new_values'], true);
        
        $log['user'] = $log['user_id'] ? [
            'id' => $log['user_id'],
            'name' => $log['user_name'],
            'email' => $log['user_email']
        ] : null;
        
        unset($log['user_name'], $log['user_email']);
        $formatted[] = $log;
    }
    
    echo json_encode([
        'data' => $formatted,
        'current_page' => $page,
        'last_page' => $last_page,
        'total' => $total
    ]);
});

Router::get('/api/audit-logs/{id}', function($id) {
    $caller = Auth::user();
    $db = Database::getConnection();
    $scope = resolveAuditLogAccessScope($db, $caller);
    if (!$scope['ok']) {
        http_response_code($scope['status'] ?? 403);
        echo json_encode(['message' => $scope['message'] ?? 'Unauthorized: Audit logs access denied.']);
        return;
    }
    
    $stmt = $db->prepare("
        SELECT 
            a.*,
            u.name as user_name,
            u.email as user_email
        FROM audit_logs a
        LEFT JOIN users u ON a.user_id = u.id
        WHERE a.id = ?
    ");
    
    $stmt->execute([$id]);
    $log = $stmt->fetch(PDO::FETCH_ASSOC);
    
    if (!$log) {
        http_response_code(404);
        echo json_encode(['message' => 'Log not found']);
        return;
    }

    if ($scope['restricted'] && !isAuditLogRecordAllowedForHrAdmin($log, $scope['allowed_emp_ids'])) {
        http_response_code(403);
        echo json_encode(['message' => 'Unauthorized: Audit log is outside your reporting hierarchy.']);
        return;
    }
    
    $log['old_values'] = json_decode($log['old_values'], true);
    $log['new_values'] = json_decode($log['new_values'], true);
    
    $log['user'] = $log['user_id'] ? [
        'id' => $log['user_id'],
        'name' => $log['user_name'],
        'email' => $log['user_email']
    ] : null;
    
    unset($log['user_name'], $log['user_email']);
    
    echo json_encode(['data' => $log]);
});
