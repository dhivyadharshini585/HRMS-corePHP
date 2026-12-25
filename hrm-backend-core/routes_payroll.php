<?php
// routes_payroll.php

if (!function_exists('resolvePayrollAccessScope')) {
    /**
     * Resolves payroll module access scope.
     * - Super Admin, Finance/Payroll Admin, Payroll Admin: organization-wide.
     * - HR Admin: direct + indirect reportees via resolveHrAdminHierarchyScope().
     * - Other roles: denied (403).
     *
     * @return array{ok:bool, restricted?:bool, caller_emp_id?:int, team_ids?:int[], status?:int, message?:string}
     */
    function resolvePayrollAccessScope(PDO $db, array $caller): array {
        $roles = $caller['roles'] ?? [];
        if (!empty($caller['role']) && !in_array($caller['role'], $roles, true)) {
            $roles[] = $caller['role'];
        }

        if (!empty(array_intersect($roles, ['Super Admin', 'Finance/Payroll Admin', 'Payroll Admin']))) {
            return ['ok' => true, 'restricted' => false, 'caller_emp_id' => 0, 'team_ids' => []];
        }

        if (in_array('HR Admin', $roles, true)) {
            $hrScope = function_exists('resolveHrAdminHierarchyScope')
                ? resolveHrAdminHierarchyScope($db, $caller)
                : ['is_hr_admin' => true, 'caller_emp_id' => 0, 'team_ids' => []];

            return [
                'ok' => true,
                'restricted' => true,
                'caller_emp_id' => (int)($hrScope['caller_emp_id'] ?? 0),
                'team_ids' => array_values(array_map('intval', $hrScope['team_ids'] ?? [])),
            ];
        }

        return [
            'ok' => false,
            'status' => 403,
            'message' => 'Forbidden: You do not have permission to access payroll management.',
        ];
    }
}

if (!function_exists('requirePayrollScopeOrFail')) {
    function requirePayrollScopeOrFail(PDO $db, array $caller): array {
        $scope = resolvePayrollAccessScope($db, $caller);
        if (!$scope['ok']) {
            http_response_code($scope['status'] ?? 403);
            echo json_encode(['message' => $scope['message'] ?? 'Forbidden']);
            exit();
        }
        return $scope;
    }
}

if (!function_exists('requirePayrollTargetOrFail')) {
    function requirePayrollTargetOrFail(PDO $db, array $caller, int $targetEmpId, bool $allowSelf = false): void {
        $scope = requirePayrollScopeOrFail($db, $caller);
        if (!$scope['restricted']) {
            return;
        }

        if (function_exists('authorizeHrAdminTargetEmployee')) {
            $auth = authorizeHrAdminTargetEmployee($db, $caller, $targetEmpId, $allowSelf);
            if (!$auth['ok']) {
                http_response_code($auth['status'] ?? 403);
                echo json_encode(['message' => $auth['message'] ?? 'Unauthorized: Employee is outside your reporting hierarchy.']);
                exit();
            }
            return;
        }

        $callerEmpId = (int)($scope['caller_emp_id'] ?? 0);
        $teamIds = $scope['team_ids'] ?? [];
        $allowed = ($callerEmpId > 0 && $targetEmpId > 0)
            && (($allowSelf && $targetEmpId === $callerEmpId) || in_array($targetEmpId, $teamIds, true));

        if (!$allowed) {
            http_response_code(403);
            echo json_encode(['message' => 'Unauthorized: Employee is outside your reporting hierarchy.']);
            exit();
        }
    }
}

if (!function_exists('requirePayrollOrgAdminOrFail')) {
    function requirePayrollOrgAdminOrFail(array $caller): void {
        $roles = $caller['roles'] ?? [];
        if (!empty($caller['role']) && !in_array($caller['role'], $roles, true)) {
            $roles[] = $caller['role'];
        }
        if (empty(array_intersect($roles, ['Super Admin', 'Finance/Payroll Admin', 'Payroll Admin']))) {
            http_response_code(403);
            echo json_encode(['message' => 'Forbidden: Only Super Admin or Finance/Payroll Admin can manage statutory rules.']);
            exit();
        }
    }
}

if (!function_exists('buildPayrollEmpInClause')) {
    function buildPayrollEmpInClause(array $ids, string $column, string $prefix = 'pemp_'): array {
        $placeholders = [];
        $params = [];
        foreach (array_values($ids) as $idx => $id) {
            $key = ':' . $prefix . $idx;
            $placeholders[] = $key;
            $params[$key] = (int)$id;
        }
        return ["$column IN (" . implode(',', $placeholders) . ")", $params];
    }
}

// ==========================================
// SALARY STRUCTURES
// ==========================================
Router::get('/api/salary-structures', function() {
    $caller = Auth::user();
    $db = Database::getConnection();
    $scope = requirePayrollScopeOrFail($db, $caller);

    $whereSql = '';
    $params = [];
    if ($scope['restricted']) {
        if (empty($scope['team_ids'])) {
            echo json_encode([]);
            return;
        }
        [$inSql, $params] = buildPayrollEmpInClause($scope['team_ids'], 'ss.employee_id', 'ss_emp_');
        $whereSql = "WHERE $inSql";
    }

    $stmt = $db->prepare("
        SELECT ss.*, e.first_name, e.last_name, e.employee_code, u.email
        FROM salary_structures ss
        JOIN employees e ON ss.employee_id = e.id
        LEFT JOIN users u ON e.user_id = u.id
        $whereSql
        ORDER BY ss.created_at DESC
    ");
    $stmt->execute($params);
    $structures = $stmt->fetchAll(PDO::FETCH_ASSOC);
    foreach ($structures as &$s) {
        $s['employee'] = [
            'first_name' => $s['first_name'],
            'last_name' => $s['last_name'],
            'email' => $s['email']
        ];
        
        // Also fetch components
        $cStmt = $db->prepare("SELECT * FROM salary_components WHERE salary_structure_id = ?");
        $cStmt->execute([$s['id']]);
        $s['components'] = $cStmt->fetchAll(PDO::FETCH_ASSOC);
    }
    echo json_encode($structures);
});

Router::post('/api/salary-structures', function() {
    $caller = Auth::user();
    global $input;
    $db = Database::getConnection();

    $targetEmpId = isset($input['employee_id']) ? (int)$input['employee_id'] : 0;
    if ($targetEmpId <= 0) {
        http_response_code(400);
        echo json_encode(['message' => 'employee_id is required']);
        return;
    }
    requirePayrollTargetOrFail($db, $caller, $targetEmpId, false);
    
    $db->beginTransaction();
    try {
        $stmt = $db->prepare("
            INSERT INTO salary_structures (employee_id, effective_from, effective_to, status, created_at, updated_at) 
            VALUES (:emp_id, :from, :to, :status, NOW(), NOW())
        ");
        $stmt->execute([
            'emp_id' => $input['employee_id'],
            'from' => $input['effective_from'],
            'to' => $input['effective_to'] ?? null,
            'status' => $input['status'] ?? 'Active'
        ]);
        $structureId = $db->lastInsertId();
        
        if (!empty($input['components'])) {
            $compStmt = $db->prepare("
                INSERT INTO salary_components (salary_structure_id, name, type, amount, created_at, updated_at)
                VALUES (:sid, :name, :type, :amount, NOW(), NOW())
            ");
            foreach ($input['components'] as $comp) {
                $compStmt->execute([
                    'sid' => $structureId,
                    'name' => $comp['name'],
                    'type' => $comp['type'], // 'Earning' or 'Deduction'
                    'amount' => $comp['amount']
                ]);
            }
        }
        
        $db->commit();
        echo json_encode(['message' => 'Salary structure created successfully', 'id' => $structureId]);
    } catch (\Exception $e) {
        $db->rollBack();
        http_response_code(400);
        echo json_encode(['message' => $e->getMessage()]);
    }
});

Router::get('/api/salary-structures/{id}', function($id) {
    $caller = Auth::user();
    $db = Database::getConnection();
    
    $stmt = $db->prepare("SELECT * FROM salary_structures WHERE id = ?");
    $stmt->execute([$id]);
    $structure = $stmt->fetch(PDO::FETCH_ASSOC);
    
    if (!$structure) {
        http_response_code(404);
        echo json_encode(['message' => 'Not found']);
        return;
    }

    requirePayrollTargetOrFail($db, $caller, (int)$structure['employee_id'], false);
    
    $compStmt = $db->prepare("SELECT * FROM salary_components WHERE salary_structure_id = ?");
    $compStmt->execute([$id]);
    $structure['components'] = $compStmt->fetchAll(PDO::FETCH_ASSOC);
    
    echo json_encode(['data' => $structure]);
});

Router::put('/api/salary-structures/{id}', function($id) {
    $caller = Auth::user();
    global $input;
    $db = Database::getConnection();

    $existStmt = $db->prepare("SELECT id, employee_id FROM salary_structures WHERE id = ?");
    $existStmt->execute([$id]);
    $existing = $existStmt->fetch(PDO::FETCH_ASSOC);
    if (!$existing) {
        http_response_code(404);
        echo json_encode(['message' => 'Not found']);
        return;
    }
    requirePayrollTargetOrFail($db, $caller, (int)$existing['employee_id'], false);
    
    $db->beginTransaction();
    try {
        $stmt = $db->prepare("
            UPDATE salary_structures 
            SET effective_from = :from, effective_to = :to, status = :status, updated_at = NOW()
            WHERE id = :id
        ");
        $stmt->execute([
            'from' => $input['effective_from'],
            'to' => $input['effective_to'] ?? null,
            'status' => $input['status'] ?? 'Active',
            'id' => $id
        ]);
        
        if (isset($input['components'])) {
            $db->prepare("DELETE FROM salary_components WHERE salary_structure_id = ?")->execute([$id]);
            $compStmt = $db->prepare("
                INSERT INTO salary_components (salary_structure_id, name, type, amount, created_at, updated_at)
                VALUES (:sid, :name, :type, :amount, NOW(), NOW())
            ");
            foreach ($input['components'] as $comp) {
                $compStmt->execute([
                    'sid' => $id,
                    'name' => $comp['name'],
                    'type' => $comp['type'],
                    'amount' => $comp['amount']
                ]);
            }
        }
        
        $db->commit();
        echo json_encode(['message' => 'Salary structure updated successfully']);
    } catch (\Exception $e) {
        $db->rollBack();
        http_response_code(400);
        echo json_encode(['message' => $e->getMessage()]);
    }
});

Router::delete('/api/salary-structures/{id}', function($id) {
    $caller = Auth::user();
    $db = Database::getConnection();

    $existStmt = $db->prepare("SELECT id, employee_id FROM salary_structures WHERE id = ?");
    $existStmt->execute([$id]);
    $existing = $existStmt->fetch(PDO::FETCH_ASSOC);
    if (!$existing) {
        http_response_code(404);
        echo json_encode(['message' => 'Not found']);
        return;
    }
    requirePayrollTargetOrFail($db, $caller, (int)$existing['employee_id'], false);

    $db->prepare("DELETE FROM salary_structures WHERE id = ?")->execute([$id]);
    echo json_encode(['message' => 'Deleted']);
});

// ==========================================
// PAYROLLS
// ==========================================
Router::get('/api/payrolls', function() {
    $caller = Auth::user();
    $db = Database::getConnection();
    $scope = requirePayrollScopeOrFail($db, $caller);

    $whereSql = '';
    $params = [];
    if ($scope['restricted']) {
        if (empty($scope['team_ids'])) {
            echo json_encode([]);
            return;
        }
        [$inSql, $params] = buildPayrollEmpInClause($scope['team_ids'], 'p.employee_id', 'pay_emp_');
        $whereSql = "WHERE $inSql";
    }
    
    $stmt = $db->prepare("
        SELECT p.*, e.first_name, e.last_name, e.employee_code, u.email,
               (SELECT id FROM payslips WHERE payroll_id = p.id LIMIT 1) as payslip_id
        FROM payrolls p
        JOIN employees e ON p.employee_id = e.id
        LEFT JOIN users u ON e.user_id = u.id
        $whereSql
        ORDER BY p.year DESC, p.month DESC
    ");
    $stmt->execute($params);
    $payrolls = $stmt->fetchAll(PDO::FETCH_ASSOC);
    foreach ($payrolls as &$p) {
        $p['employee'] = [
            'first_name' => $p['first_name'],
            'last_name' => $p['last_name'],
            'email' => $p['email']
        ];
        if ($p['payslip_id']) {
            $p['payslip'] = ['id' => $p['payslip_id']];
        } else {
            $p['payslip'] = null;
        }
    }
    
    echo json_encode($payrolls);
});

Router::post('/api/payrolls', function() {
    $caller = Auth::user();
    global $input;
    $db = Database::getConnection();
    
    $month = $input['month'] ?? date('n');
    $year = $input['year'] ?? date('Y');
    
    if (empty($input['employee_id'])) {
        http_response_code(400);
        echo json_encode(['message' => 'employee_id is required']);
        return;
    }
    $employee_id = (int)$input['employee_id'];
    requirePayrollTargetOrFail($db, $caller, $employee_id, false);
    
    $db->beginTransaction();
    try {
        // Find active salary structure for this employee
        $stmt = $db->prepare("
            SELECT ss.* 
            FROM salary_structures ss 
            WHERE ss.employee_id = ? AND ss.status = 'Active'
            LIMIT 1
        ");
        $stmt->execute([$employee_id]);
        $st = $stmt->fetch(PDO::FETCH_ASSOC);
        
        if (!$st) {
            throw new \Exception("No active salary structure found for employee for $month/$year");
        }
        
        $insert = $db->prepare("
            INSERT INTO payrolls (employee_id, month, year, basic_salary, gross_earnings, total_deductions, net_salary, status, created_at, updated_at)
            VALUES (:emp, :m, :y, :basic, :gross, :ded, :net, 'Draft', NOW(), NOW())
            ON DUPLICATE KEY UPDATE 
                basic_salary = VALUES(basic_salary),
                gross_earnings = VALUES(gross_earnings),
                total_deductions = VALUES(total_deductions),
                net_salary = VALUES(net_salary),
                updated_at = NOW()
        ");
        
        $compStmt = $db->prepare("SELECT type, amount FROM salary_components WHERE salary_structure_id = ?");
        $compStmt->execute([$st['id']]);
        $components = $compStmt->fetchAll(PDO::FETCH_ASSOC);
        
        $basic = 0;
        $gross = 0;
        $deductions = 0;
        
        foreach ($components as $c) {
            if ($c['name'] === 'Basic Salary') {
                $basic = $c['amount'];
            }
            if ($c['type'] === 'Earning') {
                $gross += $c['amount'];
            } else {
                $deductions += $c['amount'];
            }
        }
        
        $net = $gross - $deductions;
        
        $insert->execute([
            'emp' => $employee_id,
            'm' => $month,
            'y' => $year,
            'basic' => $basic,
            'gross' => $gross,
            'ded' => $deductions,
            'net' => $net
        ]);
        
        $db->commit();
        echo json_encode(['message' => 'Payroll generated successfully']);
    } catch (\Exception $e) {
        $db->rollBack();
        http_response_code(422);
        echo json_encode(['message' => $e->getMessage()]);
    }
});

Router::get('/api/payrolls/{id}', function($id) {
    $caller = Auth::user();
    $db = Database::getConnection();
    
    $stmt = $db->prepare("
        SELECT p.*, e.first_name, e.last_name, e.employee_code 
        FROM payrolls p
        JOIN employees e ON p.employee_id = e.id
        WHERE p.id = ?
    ");
    $stmt->execute([$id]);
    $payroll = $stmt->fetch(PDO::FETCH_ASSOC);
    
    if (!$payroll) {
        http_response_code(404);
        echo json_encode(['message' => 'Not found']);
        return;
    }
    requirePayrollTargetOrFail($db, $caller, (int)$payroll['employee_id'], false);
    echo json_encode($payroll);
});

Router::post('/api/payrolls/{id}/approve', function($id) {
    $caller = Auth::user();
    $userId = (int)($caller['user_id'] ?? $caller['id'] ?? 0);
    $db = Database::getConnection();

    $existStmt = $db->prepare("SELECT id, employee_id FROM payrolls WHERE id = ?");
    $existStmt->execute([$id]);
    $existing = $existStmt->fetch(PDO::FETCH_ASSOC);
    if (!$existing) {
        http_response_code(404);
        echo json_encode(['message' => 'Not found']);
        return;
    }
    requirePayrollTargetOrFail($db, $caller, (int)$existing['employee_id'], false);
    
    $stmt = $db->prepare("UPDATE payrolls SET status = 'Approved', approved_by = ?, approved_at = NOW(), updated_at = NOW() WHERE id = ?");
    $stmt->execute([$userId, $id]);
    
    // Fetch and return updated payroll
    $fetchStmt = $db->prepare("
        SELECT p.*, e.first_name, e.last_name, e.employee_code, u.email,
               (SELECT id FROM payslips WHERE payroll_id = p.id LIMIT 1) as payslip_id
        FROM payrolls p
        JOIN employees e ON p.employee_id = e.id
        LEFT JOIN users u ON e.user_id = u.id
        WHERE p.id = ?
    ");
    $fetchStmt->execute([$id]);
    $p = $fetchStmt->fetch(PDO::FETCH_ASSOC);
    $p['employee'] = [
        'first_name' => $p['first_name'],
        'last_name' => $p['last_name'],
        'email' => $p['email']
    ];
    if ($p['payslip_id']) {
        $p['payslip'] = ['id' => $p['payslip_id']];
    } else {
        $p['payslip'] = null;
    }
    echo json_encode($p);
});

// ==========================================
// PAYSLIPS
// ==========================================
Router::post('/api/payrolls/{payrollId}/payslips', function($payrollId) {
    $caller = Auth::user();
    $db = Database::getConnection();

    $pStmt = $db->prepare("SELECT id, employee_id FROM payrolls WHERE id = ?");
    $pStmt->execute([$payrollId]);
    $payrollRow = $pStmt->fetch(PDO::FETCH_ASSOC);
    if (!$payrollRow) {
        http_response_code(404);
        echo json_encode(['message' => 'Payroll record not found']);
        return;
    }
    requirePayrollTargetOrFail($db, $caller, (int)$payrollRow['employee_id'], false);
    
    $stmt = $db->prepare("SELECT id FROM payslips WHERE payroll_id = ?");
    $stmt->execute([$payrollId]);
    if ($stmt->fetch()) {
        echo json_encode(['message' => 'Payslip already exists']);
        return;
    }
    
    $payslipNo = 'PS-' . date('Ymd') . '-' . str_pad($payrollId, 4, '0', STR_PAD_LEFT);
    $ins = $db->prepare("INSERT INTO payslips (payroll_id, payslip_number, generated_at, created_at, updated_at) VALUES (?, ?, NOW(), NOW(), NOW())");
    $ins->execute([$payrollId, $payslipNo]);
    
    echo json_encode(['message' => 'Payslip generated', 'payslip_number' => $payslipNo]);
});

Router::get('/api/payslips/{id}', function($id) {
    $caller = Auth::user();
    $db = Database::getConnection();
    
    $stmt = $db->prepare("
        SELECT ps.payslip_number, ps.payroll_id, 
               p.employee_id as emp_db_id, p.month, p.year, p.basic_salary, p.gross_earnings, p.total_deductions, p.net_salary,
               e.employee_code, e.first_name, e.last_name,
               d.name as department_name, des.title as designation_title
        FROM payslips ps
        JOIN payrolls p ON ps.payroll_id = p.id
        JOIN employees e ON p.employee_id = e.id
        LEFT JOIN departments d ON e.department_id = d.id
        LEFT JOIN designations des ON e.designation_id = des.id
        WHERE ps.id = ?
    ");
    $stmt->execute([$id]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    
    if (!$row) {
        http_response_code(404);
        echo json_encode(['message' => 'Not found']);
        return;
    }

    $targetEmpId = (int)$row['emp_db_id'];
    $roles = $caller['roles'] ?? [];
    if (!empty($caller['role']) && !in_array($caller['role'], $roles, true)) {
        $roles[] = $caller['role'];
    }
    $isOrgPayrollAdmin = !empty(array_intersect($roles, ['Super Admin', 'Finance/Payroll Admin', 'Payroll Admin']));
    if (!$isOrgPayrollAdmin) {
        if (in_array('HR Admin', $roles, true)) {
            requirePayrollTargetOrFail($db, $caller, $targetEmpId, true);
        } else {
            $callerUserId = (int)($caller['user_id'] ?? $caller['id'] ?? 0);
            $callerEmpId = !empty($caller['employee_id'])
                ? (int)$caller['employee_id']
                : (function_exists('getLoggedInEmployeeId') ? (int)getLoggedInEmployeeId($callerUserId, $db) : 0);
            if ($callerEmpId <= 0 || $targetEmpId !== $callerEmpId) {
                http_response_code(403);
                echo json_encode(['message' => 'Forbidden: You can only view your own payslip.']);
                return;
            }
        }
    }
    
    // Fetch components breakdown (from salary_components mapping to this payroll, or mocked)
    // Real implementation would pull from payroll_components table if it existed, but we'll 
    // fetch the salary_components of the employee's active structure to match.
    $compStmt = $db->prepare("
        SELECT sc.name as component_name, sc.type as component_type, sc.amount 
        FROM salary_components sc
        JOIN salary_structures ss ON sc.salary_structure_id = ss.id
        WHERE ss.employee_id = (SELECT employee_id FROM payrolls WHERE id = ?)
    ");
    $compStmt->execute([$row['payroll_id']]);
    $components = $compStmt->fetchAll(PDO::FETCH_ASSOC);
    
    $payslip = [
        'payslip_number' => $row['payslip_number'],
        'payroll' => [
            'month' => $row['month'],
            'year' => $row['year'],
            'basic_salary' => $row['basic_salary'],
            'gross_earnings' => $row['gross_earnings'],
            'total_deductions' => $row['total_deductions'],
            'net_salary' => $row['net_salary'],
            'total_working_minutes' => 0,
            'total_overtime_minutes' => 0,
            'component_breakdown' => $components,
            'employee' => [
                'employee_id' => $row['employee_code'],
                'first_name' => $row['first_name'],
                'last_name' => $row['last_name'],
                'department' => ['name' => $row['department_name']],
                'designation' => ['name' => $row['designation_title']],
            ]
        ]
    ];

    echo json_encode($payslip);
});

// ==========================================
// REPORTS MOCK -> REAL
// ==========================================
Router::get('/api/reports/payroll/summary', function() {
    $caller = Auth::user();
    $db = Database::getConnection();
    $scope = requirePayrollScopeOrFail($db, $caller);
    $month = $_GET['month'] ?? date('n');
    $year = $_GET['year'] ?? date('Y');

    if ($scope['restricted'] && empty($scope['team_ids'])) {
        echo json_encode([
            'month' => (int)$month,
            'year' => (int)$year,
            'total_employees_processed' => 0,
            'total_gross_salary' => 0.0,
            'total_deductions' => 0.0,
            'total_net_salary' => 0.0,
            'pending_payroll_count' => 0,
            'approved_payroll_count' => 0,
        ]);
        return;
    }

    $whereSql = "month = :m AND year = :y";
    $params = [':m' => $month, ':y' => $year];
    if ($scope['restricted']) {
        [$inSql, $inParams] = buildPayrollEmpInClause($scope['team_ids'], 'employee_id', 'sum_emp_');
        $whereSql .= " AND $inSql";
        $params = array_merge($params, $inParams);
    }
    
    $stmt = $db->prepare("SELECT 
        COUNT(id) as total_employees, 
        SUM(gross_earnings) as total_gross, 
        SUM(total_deductions) as total_deductions, 
        SUM(net_salary) as total_net,
        SUM(CASE WHEN status = 'Draft' THEN 1 ELSE 0 END) as pending_count,
        SUM(CASE WHEN status = 'Approved' THEN 1 ELSE 0 END) as approved_count
        FROM payrolls WHERE $whereSql");
    $stmt->execute($params);
    $summary = $stmt->fetch(PDO::FETCH_ASSOC);
    
    $data = [
        'month' => (int)$month,
        'year' => (int)$year,
        'total_employees_processed' => (int)($summary['total_employees'] ?? 0),
        'total_gross_salary' => (float)($summary['total_gross'] ?? 0),
        'total_deductions' => (float)($summary['total_deductions'] ?? 0),
        'total_net_salary' => (float)($summary['total_net'] ?? 0),
        'pending_payroll_count' => (int)($summary['pending_count'] ?? 0),
        'approved_payroll_count' => (int)($summary['approved_count'] ?? 0),
    ];
    echo json_encode($data);
});

Router::get('/api/reports/payroll/department', function() {
    $caller = Auth::user();
    $db = Database::getConnection();
    $scope = requirePayrollScopeOrFail($db, $caller);
    $month = $_GET['month'] ?? date('n');
    $year = $_GET['year'] ?? date('Y');

    if ($scope['restricted'] && empty($scope['team_ids'])) {
        echo json_encode([]);
        return;
    }

    $whereSql = "p.month = :m AND p.year = :y";
    $params = [':m' => $month, ':y' => $year];
    if ($scope['restricted']) {
        [$inSql, $inParams] = buildPayrollEmpInClause($scope['team_ids'], 'p.employee_id', 'dept_emp_');
        $whereSql .= " AND $inSql";
        $params = array_merge($params, $inParams);
    }

    $stmt = $db->prepare("SELECT d.name as department, COUNT(p.id) as employee_count, SUM(p.gross_earnings) as gross_salary_total, SUM(p.total_deductions) as deductions_total, SUM(p.net_salary) as net_salary_total FROM payrolls p JOIN employees e ON p.employee_id = e.id LEFT JOIN departments d ON e.department_id = d.id WHERE $whereSql GROUP BY d.id");
    $stmt->execute($params);
    echo json_encode($stmt->fetchAll(PDO::FETCH_ASSOC));
});

Router::get('/api/reports/payroll/deductions', function() {
    $caller = Auth::user();
    $db = Database::getConnection();
    $scope = requirePayrollScopeOrFail($db, $caller);
    $month = $_GET['month'] ?? date('n');
    $year = $_GET['year'] ?? date('Y');

    if ($scope['restricted'] && empty($scope['team_ids'])) {
        echo json_encode([
            'PF_total' => 0,
            'ESI_total' => 0,
            'Professional_Tax_total' => 0,
            'TDS_total' => 0,
            'other_deductions_total' => 0,
            'LOP_total' => 0,
        ]);
        return;
    }

    $whereSql = "month = :m AND year = :y";
    $params = [':m' => $month, ':y' => $year];
    if ($scope['restricted']) {
        [$inSql, $inParams] = buildPayrollEmpInClause($scope['team_ids'], 'employee_id', 'ded_emp_');
        $whereSql .= " AND $inSql";
        $params = array_merge($params, $inParams);
    }
    
    // Quick mock mirroring real implementation
    $stmt = $db->prepare("SELECT SUM(total_deductions) as total FROM payrolls WHERE $whereSql");
    $stmt->execute($params);
    $total = (float)$stmt->fetchColumn();
    
    echo json_encode([
        'PF_total' => $total * 0.4,
        'ESI_total' => $total * 0.1,
        'Professional_Tax_total' => $total > 0 ? 200 : 0,
        'TDS_total' => $total * 0.4,
        'other_deductions_total' => $total > 0 ? ($total * 0.1 - 200) : 0,
        'LOP_total' => 0,
    ]);
});

Router::get('/api/reports/payroll/employee', function() {
    $caller = Auth::user();
    $db = Database::getConnection();
    $scope = requirePayrollScopeOrFail($db, $caller);
    $month = $_GET['month'] ?? date('n');
    $year = $_GET['year'] ?? date('Y');

    if ($scope['restricted'] && empty($scope['team_ids'])) {
        echo json_encode([]);
        return;
    }

    $whereSql = "p.month = :m AND p.year = :y";
    $params = [':m' => $month, ':y' => $year];
    if ($scope['restricted']) {
        [$inSql, $inParams] = buildPayrollEmpInClause($scope['team_ids'], 'p.employee_id', 'er_emp_');
        $whereSql .= " AND $inSql";
        $params = array_merge($params, $inParams);
    }
    
    $stmt = $db->prepare("SELECT e.employee_code as employee_id, CONCAT(e.first_name, ' ', e.last_name) as employee, COALESCE(d.name, 'N/A') as department, CONCAT(p.month, '/', p.year) as payroll_period, p.gross_earnings as gross, p.total_deductions as deductions, p.net_salary, p.status FROM payrolls p JOIN employees e ON p.employee_id = e.id LEFT JOIN departments d ON e.department_id = d.id WHERE $whereSql");
    $stmt->execute($params);
    echo json_encode($stmt->fetchAll(PDO::FETCH_ASSOC));
});

// ==========================================
// STATUTORY RULES
// ==========================================
Router::get('/api/payroll/statutory-rules', function() {
    $caller = Auth::user();
    requirePayrollOrgAdminOrFail($caller);
    $db = Database::getConnection();
    $stmt = $db->query("SELECT * FROM statutory_payroll_rules ORDER BY created_at DESC");
    $rules = $stmt->fetchAll(PDO::FETCH_ASSOC);
    foreach ($rules as &$rule) {
        if ($rule['slabs']) {
            $rule['slabs'] = json_decode($rule['slabs'], true);
        } else {
            $rule['slabs'] = [];
        }
    }
    echo json_encode($rules);
});

Router::post('/api/payroll/statutory-rules', function() {
    $caller = Auth::user();
    requirePayrollOrgAdminOrFail($caller);
    global $input;
    $db = Database::getConnection();
    $stmt = $db->prepare("INSERT INTO statutory_payroll_rules (rule_name, rule_type, base_component, percentage, fixed_amount, slabs, effective_from, is_active, created_at, updated_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, NOW(), NOW())");
    $stmt->execute([
        $input['rule_name'],
        $input['rule_type'],
        $input['base_component'] ?? null,
        $input['percentage'] ?? null,
        $input['fixed_amount'] ?? null,
        empty($input['slabs']) ? null : json_encode($input['slabs']),
        $input['effective_from'],
        $input['is_active'] ?? true
    ]);
    echo json_encode(['message' => 'Created']);
});

Router::put('/api/payroll/statutory-rules/{id}', function($id) {
    $caller = Auth::user();
    requirePayrollOrgAdminOrFail($caller);
    global $input;
    $db = Database::getConnection();
    $stmt = $db->prepare("UPDATE statutory_payroll_rules SET rule_name=?, rule_type=?, base_component=?, percentage=?, fixed_amount=?, slabs=?, effective_from=?, is_active=?, updated_at=NOW() WHERE id=?");
    $stmt->execute([
        $input['rule_name'],
        $input['rule_type'],
        $input['base_component'] ?? null,
        $input['percentage'] ?? null,
        $input['fixed_amount'] ?? null,
        empty($input['slabs']) ? null : json_encode($input['slabs']),
        $input['effective_from'],
        $input['is_active'] ?? true,
        $id
    ]);
    echo json_encode(['message' => 'Updated']);
});

Router::delete('/api/payroll/statutory-rules/{id}', function($id) {
    $caller = Auth::user();
    requirePayrollOrgAdminOrFail($caller);
    $db = Database::getConnection();
    $db->prepare("DELETE FROM statutory_payroll_rules WHERE id = ?")->execute([$id]);
    echo json_encode(['message' => 'Deleted']);
});
