<?php
// routes_reports.php

if (!function_exists('resolveAttendanceReportScope')) {
    /**
     * Resolves Manager reporting-hierarchy scope for Attendance Report & Export.
     *
     * @return array{ok:bool, restricted?:bool, team_ids?:int[], status?:int, message?:string}
     */
    function resolveAttendanceReportScope(PDO $db, array $caller, $requestedEmployeeId): array {
        $roles = $caller['roles'] ?? [];
        if (!empty($caller['role']) && !in_array($caller['role'], $roles, true)) {
            $roles[] = $caller['role'];
        }

        $hasFullAccess = !empty(array_intersect($roles, [
            'Super Admin',
            'Finance/Payroll Admin',
            'Payroll Admin',
        ]));
        if ($hasFullAccess) {
            return ['ok' => true, 'restricted' => false, 'team_ids' => []];
        }

        $isHierarchyScoped = !empty(array_intersect($roles, ['HR Admin', 'HR Executive', 'Manager']));

        $userId = (int)($caller['user_id'] ?? $caller['id'] ?? 0);
        $callerEmpId = !empty($caller['employee_id'])
            ? (int)$caller['employee_id']
            : (function_exists('getLoggedInEmployeeId') ? (int)getLoggedInEmployeeId($userId, $db) : 0);

        if (!$isHierarchyScoped) {
            $selfIds = $callerEmpId > 0 ? [$callerEmpId] : [];
            if ($requestedEmployeeId !== null && $requestedEmployeeId !== '') {
                if ($callerEmpId <= 0 || !is_numeric($requestedEmployeeId) || (int)$requestedEmployeeId !== $callerEmpId) {
                    return [
                        'ok' => false,
                        'status' => 403,
                        'message' => 'Unauthorized: You can only view your own attendance report.',
                    ];
                }
            }
            return [
                'ok' => true,
                'restricted' => true,
                'team_ids' => $selfIds,
            ];
        }

        $teamIds = ($callerEmpId > 0 && function_exists('getEmployeeDescendantIds'))
            ? array_values(array_filter(
                array_unique(array_map('intval', getEmployeeDescendantIds($db, $callerEmpId))),
                function ($id) use ($callerEmpId) { return $id !== $callerEmpId; }
            ))
            : [];

        if ($requestedEmployeeId !== null && $requestedEmployeeId !== '') {
            if ($callerEmpId <= 0 || !is_numeric($requestedEmployeeId) || !in_array((int)$requestedEmployeeId, $teamIds, true)) {
                return [
                    'ok' => false,
                    'status' => 403,
                    'message' => 'Unauthorized: Employee is outside your reporting hierarchy.',
                ];
            }
        }

        return [
            'ok' => true,
            'restricted' => true,
            'team_ids' => $teamIds,
        ];
    }
}

Router::get('/api/reports/attendance', function() {
    $caller = Auth::user();
    $db = Database::getConnection();
    
    // Filters
    $dateFrom = $_GET['date_from'] ?? null;
    $dateTo = $_GET['date_to'] ?? null;
    $status = $_GET['status'] ?? null;
    $departmentId = $_GET['department_id'] ?? null;
    $employeeId = $_GET['employee_id'] ?? null;

    $scope = resolveAttendanceReportScope($db, $caller, $employeeId);
    if (!$scope['ok']) {
        http_response_code($scope['status']);
        echo json_encode(['message' => $scope['message']]);
        return;
    }

    if ($scope['restricted'] && empty($scope['team_ids'])) {
        echo json_encode([
            'data' => [],
            'summary' => [
                'total_records' => 0,
                'total_working_hours' => 0,
                'avg_working_hours' => 0,
                'late_count' => 0,
                'overtime_count' => 0,
            ],
            'current_page' => 1,
            'last_page' => 1,
            'total' => 0,
        ]);
        return;
    }
    
    $query = "
        SELECT a.*, 
               e.first_name, e.last_name, e.employee_code, e.department_id,
               d.name as department_name,
               COALESCE(a.working_minutes, 0) as working_minutes
        FROM attendances a
        JOIN employees e ON a.employee_id = e.id
        LEFT JOIN departments d ON e.department_id = d.id
        WHERE 1=1
    ";
    
    $params = [];

    if ($scope['restricted']) {
        $inPlaceholders = [];
        foreach ($scope['team_ids'] as $idx => $tid) {
            $key = 'team_id_' . $idx;
            $inPlaceholders[] = ':' . $key;
            $params[$key] = $tid;
        }
        $query .= " AND e.deleted_at IS NULL AND a.employee_id IN (" . implode(',', $inPlaceholders) . ")";
    }
    
    if ($dateFrom) {
        $query .= " AND a.attendance_date >= :date_from";
        $params['date_from'] = $dateFrom;
    }
    if ($dateTo) {
        $query .= " AND a.attendance_date <= :date_to";
        $params['date_to'] = $dateTo;
    }
    if ($status) {
        $query .= " AND a.status = :status";
        $params['status'] = $status;
    }
    if ($departmentId) {
        $query .= " AND e.department_id = :dept_id";
        $params['dept_id'] = $departmentId;
    }
    if ($employeeId) {
        $query .= " AND a.employee_id = :emp_id";
        $params['emp_id'] = $employeeId;
    }
    
    $query .= " ORDER BY a.attendance_date DESC";
    
    $stmt = $db->prepare($query);
    $stmt->execute($params);
    $records = $stmt->fetchAll(PDO::FETCH_ASSOC);
    
    // Structure data for frontend
    $data = [];
    $totalWorkingMinutes = 0;
    $lateCount = 0;
    $overtimeCount = 0;
    
    foreach ($records as $row) {
        // Try to fetch overtime_minutes if column exists, otherwise default 0
        $overtime = isset($row['overtime_minutes']) ? $row['overtime_minutes'] : 0;
        
        $data[] = [
            'id' => $row['id'],
            'attendance_date' => $row['attendance_date'],
            'employee' => [
                'first_name' => $row['first_name'],
                'last_name' => $row['last_name'],
                'employee_code' => $row['employee_code'],
                'department' => $row['department_name'] ? ['name' => $row['department_name']] : null
            ],
            'check_in' => $row['check_in'],
            'check_out' => $row['check_out'],
            'working_minutes' => $row['working_minutes'],
            'overtime_minutes' => $overtime,
            'status' => $row['status'],
            'remarks' => $row['remarks']
        ];
        
        $totalWorkingMinutes += $row['working_minutes'];
        if ($row['status'] === 'Late') $lateCount++;
        if ($overtime > 0) $overtimeCount++;
    }
    
    $totalRecords = count($data);
    $avgWorkingMinutes = $totalRecords > 0 ? round($totalWorkingMinutes / $totalRecords) : 0;
    
    $summary = [
        'total_records' => $totalRecords,
        'total_working_hours' => round($totalWorkingMinutes / 60, 1),
        'avg_working_hours' => round($avgWorkingMinutes / 60, 1),
        'late_count' => $lateCount,
        'overtime_count' => $overtimeCount
    ];
    
    echo json_encode([
        'data' => $data,
        'summary' => $summary,
        'current_page' => 1,
        'last_page' => 1,
        'total' => $totalRecords
    ]);
});

if (!function_exists('resolveLeaveReportScope')) {
    /**
     * Resolves HR Admin reporting-hierarchy scope for Leave Report & Export.
     * Preserves Super Admin and all other roles' existing behavior.
     *
     * @return array{ok:bool, restricted?:bool, team_ids?:int[], status?:int, message?:string}
     */
    function resolveLeaveReportScope(PDO $db, array $caller, $requestedEmployeeId): array {
        $roles = $caller['roles'] ?? [];
        if (!empty($caller['role']) && !in_array($caller['role'], $roles, true)) {
            $roles[] = $caller['role'];
        }

        if (!empty(array_intersect($roles, ['Super Admin', 'Finance/Payroll Admin', 'Payroll Admin']))) {
            return ['ok' => true, 'restricted' => false, 'team_ids' => []];
        }

        $hrScope = null;
        if (in_array('HR Admin', $roles, true)) {
            $hrScope = function_exists('resolveHrAdminHierarchyScope')
                ? resolveHrAdminHierarchyScope($db, $caller)
                : ['is_hr_admin' => true, 'caller_emp_id' => 0, 'team_ids' => []];
        } elseif (in_array('HR Executive', $roles, true)) {
            $hrScope = function_exists('resolveHrExecutiveHierarchyScope')
                ? resolveHrExecutiveHierarchyScope($db, $caller)
                : ['is_hr_executive' => true, 'caller_emp_id' => 0, 'team_ids' => []];
        } elseif (in_array('Manager', $roles, true)) {
            $hrScope = function_exists('resolveManagerHierarchyScope')
                ? resolveManagerHierarchyScope($db, $caller)
                : ['is_manager' => true, 'caller_emp_id' => 0, 'team_ids' => []];
        } else {
            $userId = (int)($caller['user_id'] ?? $caller['id'] ?? 0);
            $callerEmpId = !empty($caller['employee_id'])
                ? (int)$caller['employee_id']
                : (function_exists('getLoggedInEmployeeId') ? (int)getLoggedInEmployeeId($userId, $db) : 0);
            $selfIds = $callerEmpId > 0 ? [$callerEmpId] : [];
            if ($requestedEmployeeId !== null && $requestedEmployeeId !== '') {
                if ($callerEmpId <= 0 || !is_numeric($requestedEmployeeId) || (int)$requestedEmployeeId !== $callerEmpId) {
                    return [
                        'ok' => false,
                        'status' => 403,
                        'message' => 'Unauthorized: You can only view your own leave report.',
                    ];
                }
            }
            return [
                'ok' => true,
                'restricted' => true,
                'team_ids' => $selfIds,
            ];
        }

        $callerEmpId = (int)($hrScope['caller_emp_id'] ?? 0);
        $teamIds = array_values(array_map('intval', $hrScope['team_ids'] ?? []));

        if ($requestedEmployeeId !== null && $requestedEmployeeId !== '') {
            if ($callerEmpId <= 0 || !is_numeric($requestedEmployeeId) || !in_array((int)$requestedEmployeeId, $teamIds, true)) {
                return [
                    'ok' => false,
                    'status' => 403,
                    'message' => 'Unauthorized: Employee is outside your reporting hierarchy.',
                ];
            }
        }

        return [
            'ok' => true,
            'restricted' => true,
            'team_ids' => $teamIds,
        ];
    }
}

Router::get('/api/reports/leave', function() {
    $caller = Auth::user();
    $db = Database::getConnection();
    
    // Filters
    $fromDate = $_GET['from_date'] ?? null;
    $toDate = $_GET['to_date'] ?? null;
    $status = $_GET['status'] ?? null;
    $departmentId = $_GET['department_id'] ?? null;
    $employeeId = $_GET['employee_id'] ?? null;
    $leaveTypeId = $_GET['leave_type_id'] ?? null;

    $scope = resolveLeaveReportScope($db, $caller, $employeeId);
    if (!$scope['ok']) {
        http_response_code($scope['status']);
        echo json_encode(['message' => $scope['message']]);
        return;
    }

    if ($scope['restricted'] && empty($scope['team_ids'])) {
        $perPage = min(100, max(1, (int)($_GET['per_page'] ?? 15)));
        echo json_encode([
            'data' => [],
            'summary' => [
                'total_requests' => 0,
                'approved_requests' => 0,
                'manager_approved_requests' => 0,
                'approved_days' => 0,
                'total_days_taken' => 0,
                'pending_requests' => 0,
                'rejected_requests' => 0,
            ],
            'meta' => [
                'current_page' => 1,
                'last_page' => 1,
                'total' => 0,
                'per_page' => $perPage,
            ],
            'current_page' => 1,
            'last_page' => 1,
            'total' => 0,
        ]);
        return;
    }
    
    $query = "
        SELECT lr.*, 
               e.first_name, e.last_name, e.employee_code,
               d.name as department_name,
               lt.name as leave_type_name
        FROM leave_requests lr
        JOIN employees e ON lr.employee_id = e.id
        LEFT JOIN departments d ON e.department_id = d.id
        JOIN leave_types lt ON lr.leave_type_id = lt.id
        WHERE 1=1
    ";
    
    $params = [];

    if ($scope['restricted']) {
        $inPlaceholders = [];
        foreach ($scope['team_ids'] as $idx => $tid) {
            $key = 'team_id_' . $idx;
            $inPlaceholders[] = ':' . $key;
            $params[$key] = $tid;
        }
        $query .= " AND e.deleted_at IS NULL AND lr.employee_id IN (" . implode(',', $inPlaceholders) . ")";
    }
    
    if ($fromDate) {
        $query .= " AND lr.from_date >= :from_date";
        $params['from_date'] = $fromDate;
    }
    if ($toDate) {
        $query .= " AND lr.to_date <= :to_date";
        $params['to_date'] = $toDate;
    }
    if ($status) {
        $query .= " AND lr.status = :status";
        $params['status'] = $status;
    }
    if ($departmentId) {
        $query .= " AND e.department_id = :dept_id";
        $params['dept_id'] = $departmentId;
    }
    if ($employeeId) {
        $query .= " AND lr.employee_id = :emp_id";
        $params['emp_id'] = $employeeId;
    }
    if ($leaveTypeId) {
        $query .= " AND lr.leave_type_id = :lt_id";
        $params['lt_id'] = $leaveTypeId;
    }
    
    $query .= " ORDER BY lr.created_at DESC";
    
    $stmt = $db->prepare($query);
    $stmt->execute($params);
    $records = $stmt->fetchAll(PDO::FETCH_ASSOC);
    
    $data = [];
    $totalRequests = count($records);
    $approvedDays = 0;
    $approvedRequests = 0;
    $managerApprovedRequests = 0;
    $pendingRequests = 0;
    $rejectedRequests = 0;

    $page = max(1, (int)($_GET['page'] ?? 1));
    $perPage = min(100, max(1, (int)($_GET['per_page'] ?? 15)));
    $lastPage = max(1, (int)ceil($totalRequests / $perPage));
    $page = min($page, $lastPage);
    $offset = ($page - 1) * $perPage;
    $pagedRecords = array_slice($records, $offset, $perPage);

    foreach ($records as $row) {
        if ($row['status'] === 'Approved') {
            $approvedRequests++;
            $approvedDays += (float)$row['number_of_days'];
        } elseif ($row['status'] === 'Manager Approved') {
            $managerApprovedRequests++;
        } elseif ($row['status'] === 'Pending') {
            $pendingRequests++;
        } elseif ($row['status'] === 'Rejected') {
            $rejectedRequests++;
        }
    }

    foreach ($pagedRecords as $row) {
        $data[] = [
            'id' => $row['id'],
            'employee' => [
                'first_name' => $row['first_name'],
                'last_name' => $row['last_name'],
                'employee_code' => $row['employee_code'],
                'department' => $row['department_name'] ? ['name' => $row['department_name']] : null
            ],
            'leave_type' => ['name' => $row['leave_type_name']],
            'from_date' => $row['from_date'],
            'to_date' => $row['to_date'],
            'number_of_days' => $row['number_of_days'],
            'status' => $row['status'],
            'manager_remarks' => $row['manager_remarks'],
            'hr_remarks' => $row['hr_remarks'],
            'reason' => $row['reason']
        ];
    }

    $summary = [
        'total_requests' => $totalRequests,
        'approved_requests' => $approvedRequests,
        'manager_approved_requests' => $managerApprovedRequests,
        'approved_days' => $approvedDays,
        'total_days_taken' => $approvedDays,
        'pending_requests' => $pendingRequests,
        'rejected_requests' => $rejectedRequests
    ];

    echo json_encode([
        'data' => $data,
        'summary' => $summary,
        'meta' => [
            'current_page' => $page,
            'last_page' => $lastPage,
            'total' => $totalRequests,
            'per_page' => $perPage,
        ],
        'current_page' => $page,
        'last_page' => $lastPage,
        'total' => $totalRequests
    ]);
});

// EXPORT ATTENDANCE REPORT
Router::get('/api/reports/attendance/export', function() {
    $caller = Auth::user();
    $db = Database::getConnection();
    
    // Filters (Same as above)
    $dateFrom = $_GET['date_from'] ?? null;
    $dateTo = $_GET['date_to'] ?? null;
    $status = $_GET['status'] ?? null;
    $departmentId = $_GET['department_id'] ?? null;
    $employeeId = $_GET['employee_id'] ?? null;

    $scope = resolveAttendanceReportScope($db, $caller, $employeeId);
    if (!$scope['ok']) {
        http_response_code($scope['status']);
        echo json_encode(['message' => $scope['message']]);
        return;
    }

    if ($scope['restricted'] && empty($scope['team_ids'])) {
        header('Content-Type: text/csv');
        header('Content-Disposition: attachment; filename="attendance_report.csv"');
        $output = fopen('php://output', 'w');
        fputcsv($output, ['Date', 'Employee ID', 'Employee Name', 'Department', 'Check In', 'Check Out', 'Working Minutes', 'Overtime Minutes', 'Status', 'Remarks']);
        fclose($output);
        return;
    }
    
    $query = "
        SELECT a.*, 
               e.first_name, e.last_name, e.employee_code,
               d.name as department_name,
               COALESCE(a.working_minutes, 0) as working_minutes
        FROM attendances a
        JOIN employees e ON a.employee_id = e.id
        LEFT JOIN departments d ON e.department_id = d.id
        WHERE 1=1
    ";
    
    $params = [];
    if ($scope['restricted']) {
        $inPlaceholders = [];
        foreach ($scope['team_ids'] as $idx => $tid) {
            $key = 'team_id_' . $idx;
            $inPlaceholders[] = ':' . $key;
            $params[$key] = $tid;
        }
        $query .= " AND e.deleted_at IS NULL AND a.employee_id IN (" . implode(',', $inPlaceholders) . ")";
    }
    if ($dateFrom) { $query .= " AND a.attendance_date >= :date_from"; $params['date_from'] = $dateFrom; }
    if ($dateTo) { $query .= " AND a.attendance_date <= :date_to"; $params['date_to'] = $dateTo; }
    if ($status) { $query .= " AND a.status = :status"; $params['status'] = $status; }
    if ($departmentId) { $query .= " AND e.department_id = :dept_id"; $params['dept_id'] = $departmentId; }
    if ($employeeId) { $query .= " AND a.employee_id = :emp_id"; $params['emp_id'] = $employeeId; }
    
    $query .= " ORDER BY a.attendance_date DESC";
    
    $stmt = $db->prepare($query);
    $stmt->execute($params);
    $records = $stmt->fetchAll(PDO::FETCH_ASSOC);
    
    header('Content-Type: text/csv');
    header('Content-Disposition: attachment; filename="attendance_report.csv"');
    
    $output = fopen('php://output', 'w');
    fputcsv($output, ['Date', 'Employee ID', 'Employee Name', 'Department', 'Check In', 'Check Out', 'Working Minutes', 'Overtime Minutes', 'Status', 'Remarks']);
    
    foreach ($records as $row) {
        $overtime = isset($row['overtime_minutes']) ? $row['overtime_minutes'] : 0;
        fputcsv($output, [
            $row['attendance_date'],
            $row['employee_code'],
            $row['first_name'] . ' ' . $row['last_name'],
            $row['department_name'],
            $row['check_in'],
            $row['check_out'],
            $row['working_minutes'],
            $overtime,
            $row['status'],
            $row['remarks']
        ]);
    }
    fclose($output);
});

// EXPORT LEAVE REPORT
Router::get('/api/reports/leave/export', function() {
    $caller = Auth::user();
    $db = Database::getConnection();
    
    // Filters
    $fromDate = $_GET['from_date'] ?? null;
    $toDate = $_GET['to_date'] ?? null;
    $status = $_GET['status'] ?? null;
    $departmentId = $_GET['department_id'] ?? null;
    $employeeId = $_GET['employee_id'] ?? null;
    $leaveTypeId = $_GET['leave_type_id'] ?? null;

    $scope = resolveLeaveReportScope($db, $caller, $employeeId);
    if (!$scope['ok']) {
        http_response_code($scope['status']);
        echo json_encode(['message' => $scope['message']]);
        return;
    }

    if ($scope['restricted'] && empty($scope['team_ids'])) {
        header('Content-Type: text/csv');
        header('Content-Disposition: attachment; filename="leave_report.csv"');
        $output = fopen('php://output', 'w');
        fputcsv($output, ['Request ID', 'Employee ID', 'Employee Name', 'Department', 'Leave Type', 'From Date', 'To Date', 'Days', 'Status', 'Reason']);
        fclose($output);
        return;
    }
    
    $query = "
        SELECT lr.*, 
               e.first_name, e.last_name, e.employee_code,
               d.name as department_name,
               lt.name as leave_type_name
        FROM leave_requests lr
        JOIN employees e ON lr.employee_id = e.id
        LEFT JOIN departments d ON e.department_id = d.id
        JOIN leave_types lt ON lr.leave_type_id = lt.id
        WHERE 1=1
    ";
    
    $params = [];
    if ($scope['restricted']) {
        $inPlaceholders = [];
        foreach ($scope['team_ids'] as $idx => $tid) {
            $key = 'team_id_' . $idx;
            $inPlaceholders[] = ':' . $key;
            $params[$key] = $tid;
        }
        $query .= " AND e.deleted_at IS NULL AND lr.employee_id IN (" . implode(',', $inPlaceholders) . ")";
    }
    if ($fromDate) { $query .= " AND lr.from_date >= :from_date"; $params['from_date'] = $fromDate; }
    if ($toDate) { $query .= " AND lr.to_date <= :to_date"; $params['to_date'] = $toDate; }
    if ($status) { $query .= " AND lr.status = :status"; $params['status'] = $status; }
    if ($departmentId) { $query .= " AND e.department_id = :dept_id"; $params['dept_id'] = $departmentId; }
    if ($employeeId) { $query .= " AND lr.employee_id = :emp_id"; $params['emp_id'] = $employeeId; }
    if ($leaveTypeId) { $query .= " AND lr.leave_type_id = :lt_id"; $params['lt_id'] = $leaveTypeId; }
    
    $query .= " ORDER BY lr.created_at DESC";
    
    $stmt = $db->prepare($query);
    $stmt->execute($params);
    $records = $stmt->fetchAll(PDO::FETCH_ASSOC);
    
    header('Content-Type: text/csv');
    header('Content-Disposition: attachment; filename="leave_report.csv"');
    
    $output = fopen('php://output', 'w');
    fputcsv($output, ['Request ID', 'Employee ID', 'Employee Name', 'Department', 'Leave Type', 'From Date', 'To Date', 'Days', 'Status', 'Reason']);
    
    foreach ($records as $row) {
        fputcsv($output, [
            $row['id'],
            $row['employee_code'],
            $row['first_name'] . ' ' . $row['last_name'],
            $row['department_name'],
            $row['leave_type_name'],
            $row['from_date'],
            $row['to_date'],
            $row['number_of_days'],
            $row['status'],
            $row['reason']
        ]);
    }
    fclose($output);
});

// ==========================================
// RECRUITMENT REPORTS
// ==========================================

if (!function_exists('parseRecruitmentReportFilters')) {
    function parseRecruitmentReportFilters(): array {
        $page = max(1, (int)($_GET['page'] ?? 1));
        $perPage = min(100, max(1, (int)($_GET['per_page'] ?? ($_GET['limit'] ?? 10))));
        $dateFrom = !empty($_GET['date_from']) && preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)$_GET['date_from']) ? (string)$_GET['date_from'] : null;
        $dateTo = !empty($_GET['date_to']) && preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)$_GET['date_to']) ? (string)$_GET['date_to'] : null;
        $jobOpeningId = !empty($_GET['job_opening_id']) && is_numeric($_GET['job_opening_id']) ? (int)$_GET['job_opening_id'] : null;
        $status = !empty($_GET['status']) ? trim((string)$_GET['status']) : null;
        $interviewerId = !empty($_GET['interviewer_employee_id']) && is_numeric($_GET['interviewer_employee_id']) ? (int)$_GET['interviewer_employee_id'] : null;
        return compact('page', 'perPage', 'dateFrom', 'dateTo', 'jobOpeningId', 'status', 'interviewerId');
    }
}

if (!function_exists('formatRecruitmentPaginationMeta')) {
    function formatRecruitmentPaginationMeta(int $total, int $page, int $perPage): array {
        $lastPage = max(1, (int)ceil($total / max(1, $perPage)));
        return [
            'total' => $total,
            'current_page' => $page,
            'last_page' => $lastPage,
            'per_page' => $perPage,
            'page' => $page,
            'limit' => $perPage,
        ];
    }
}

if (!function_exists('fetchCandidateTransitionTimestamps')) {
    /**
     * Returns latest changed_at timestamp per candidate_id for a given to_status.
     *
     * @param int[] $candidateIds
     * @return array<int, string>
     */
    function fetchCandidateTransitionTimestamps(PDO $db, array $candidateIds, string $toStatus): array {
        $candidateIds = array_values(array_unique(array_filter(array_map('intval', $candidateIds), fn($id) => $id > 0)));
        if (empty($candidateIds)) {
            return [];
        }
        $ph = implode(',', array_fill(0, count($candidateIds), '?'));
        $stmt = $db->prepare("
            SELECT candidate_id, MAX(changed_at) AS transition_at
            FROM candidate_status_histories
            WHERE candidate_id IN ($ph) AND to_status = ?
            GROUP BY candidate_id
        ");
        $stmt->execute(array_merge($candidateIds, [$toStatus]));
        $map = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            if (!empty($row['transition_at'])) {
                $map[(int)$row['candidate_id']] = (string)$row['transition_at'];
            }
        }
        return $map;
    }
}

Router::get('/api/reports/recruitment/applications', function() {
    $db = Database::getConnection();
    if (!function_exists('requireRecruitmentPermission') || !requireRecruitmentPermission($db, 'recruitment.reports.view', 'Unauthorized: You do not have permission to view recruitment reports.')) {
        return;
    }

    $f = parseRecruitmentReportFilters();
    $where = ["c.deleted_at IS NULL", "j.deleted_at IS NULL"];
    $params = [];

    if ($f['dateFrom'] !== null) {
        $where[] = "DATE(c.created_at) >= ?";
        $params[] = $f['dateFrom'];
    }
    if ($f['dateTo'] !== null) {
        $where[] = "DATE(c.created_at) <= ?";
        $params[] = $f['dateTo'];
    }
    if ($f['jobOpeningId'] !== null) {
        $where[] = "c.job_opening_id = ?";
        $params[] = $f['jobOpeningId'];
    }
    if ($f['status'] !== null) {
        $where[] = "c.status = ?";
        $params[] = $f['status'];
    }

    $whereSql = implode(' AND ', $where);
    $countStmt = $db->prepare("SELECT COUNT(*) FROM candidates c JOIN job_openings j ON c.job_opening_id = j.id WHERE $whereSql");
    $countStmt->execute($params);
    $total = (int)$countStmt->fetchColumn();

    $statusStmt = $db->prepare("SELECT c.status, COUNT(*) AS cnt FROM candidates c JOIN job_openings j ON c.job_opening_id = j.id WHERE $whereSql GROUP BY c.status");
    $statusStmt->execute($params);
    $byStatus = [];
    foreach ($statusStmt->fetchAll(PDO::FETCH_ASSOC) as $sr) {
        $byStatus[$sr['status']] = (int)$sr['cnt'];
    }

    $offset = ($f['page'] - 1) * $f['perPage'];
    $dataStmt = $db->prepare("
        SELECT c.id, c.first_name, c.last_name, c.candidate_code, c.status, c.created_at,
               j.id AS job_id, j.title AS job_title, j.job_code AS job_code
        FROM candidates c
        JOIN job_openings j ON c.job_opening_id = j.id
        WHERE $whereSql
        ORDER BY c.created_at DESC, c.id DESC
        LIMIT {$f['perPage']} OFFSET {$offset}
    ");
    $dataStmt->execute($params);
    $rows = array_map(fn(array $r): array => [
        'id' => (int)$r['id'],
        'first_name' => $r['first_name'],
        'last_name' => $r['last_name'],
        'candidate_code' => $r['candidate_code'],
        'status' => $r['status'],
        'created_at' => $r['created_at'],
        'job_opening' => [
            'id' => (int)$r['job_id'],
            'title' => $r['job_title'],
            'job_code' => $r['job_code'],
        ],
    ], $dataStmt->fetchAll(PDO::FETCH_ASSOC));

    echo json_encode([
        'data' => $rows,
        'summary' => ['total' => $total, 'by_status' => $byStatus],
        'meta' => formatRecruitmentPaginationMeta($total, $f['page'], $f['perPage']),
    ]);
});

Router::get('/api/reports/recruitment/shortlisted', function() {
    $db = Database::getConnection();
    if (!function_exists('requireRecruitmentPermission') || !requireRecruitmentPermission($db, 'recruitment.reports.view', 'Unauthorized: You do not have permission to view recruitment reports.')) {
        return;
    }

    $f = parseRecruitmentReportFilters();
    $where = ["c.deleted_at IS NULL", "j.deleted_at IS NULL", "c.status = 'Shortlisted'"];
    $params = [];

    if ($f['dateFrom'] !== null) {
        $where[] = "DATE(c.created_at) >= ?";
        $params[] = $f['dateFrom'];
    }
    if ($f['dateTo'] !== null) {
        $where[] = "DATE(c.created_at) <= ?";
        $params[] = $f['dateTo'];
    }
    if ($f['jobOpeningId'] !== null) {
        $where[] = "c.job_opening_id = ?";
        $params[] = $f['jobOpeningId'];
    }

    $whereSql = implode(' AND ', $where);
    $countStmt = $db->prepare("SELECT COUNT(*) FROM candidates c JOIN job_openings j ON c.job_opening_id = j.id WHERE $whereSql");
    $countStmt->execute($params);
    $total = (int)$countStmt->fetchColumn();

    $offset = ($f['page'] - 1) * $f['perPage'];
    $dataStmt = $db->prepare("
        SELECT c.id, c.first_name, c.last_name, c.candidate_code, c.status, c.created_at, c.updated_at,
               j.id AS job_id, j.title AS job_title, j.job_code AS job_code
        FROM candidates c
        JOIN job_openings j ON c.job_opening_id = j.id
        WHERE $whereSql
        ORDER BY c.updated_at DESC, c.id DESC
        LIMIT {$f['perPage']} OFFSET {$offset}
    ");
    $dataStmt->execute($params);
    $rawRows = $dataStmt->fetchAll(PDO::FETCH_ASSOC);
    $shortlistedMap = fetchCandidateTransitionTimestamps($db, array_column($rawRows, 'id'), 'Shortlisted');

    $rows = array_map(fn(array $r): array => [
        'id' => (int)$r['id'],
        'first_name' => $r['first_name'],
        'last_name' => $r['last_name'],
        'candidate_code' => $r['candidate_code'],
        'status' => $r['status'],
        'created_at' => $r['created_at'],
        'shortlisted_at' => $shortlistedMap[(int)$r['id']] ?? ($r['updated_at'] ?: null),
        'job_opening' => [
            'id' => (int)$r['job_id'],
            'title' => $r['job_title'],
            'job_code' => $r['job_code'],
        ],
    ], $rawRows);

    echo json_encode([
        'data' => $rows,
        'summary' => ['total' => $total],
        'meta' => formatRecruitmentPaginationMeta($total, $f['page'], $f['perPage']),
    ]);
});

Router::get('/api/reports/recruitment/interviews', function() {
    $db = Database::getConnection();
    $caller = function_exists('requireRecruitmentPermission')
        ? requireRecruitmentPermission($db, 'recruitment.reports.view', 'Unauthorized: You do not have permission to view recruitment reports.')
        : null;
    if (!$caller) {
        return;
    }

    $f = parseRecruitmentReportFilters();
    $scopeIds = function_exists('resolveInterviewHierarchyScope') ? resolveInterviewHierarchyScope($db, $caller) : null;
    if ($scopeIds !== null && empty($scopeIds)) {
        echo json_encode([
            'data' => [],
            'summary' => ['total' => 0, 'by_status' => []],
            'meta' => formatRecruitmentPaginationMeta(0, $f['page'], $f['perPage']),
        ]);
        return;
    }

    $where = ["i.deleted_at IS NULL", "c.deleted_at IS NULL", "j.deleted_at IS NULL"];
    $params = [];

    if ($scopeIds !== null) {
        $ph = implode(',', array_fill(0, count($scopeIds), '?'));
        $where[] = "i.interviewer_employee_id IN ($ph)";
        $params = array_merge($params, $scopeIds);
    }
    if ($f['dateFrom'] !== null) {
        $where[] = "DATE(i.scheduled_at) >= ?";
        $params[] = $f['dateFrom'];
    }
    if ($f['dateTo'] !== null) {
        $where[] = "DATE(i.scheduled_at) <= ?";
        $params[] = $f['dateTo'];
    }
    if ($f['jobOpeningId'] !== null) {
        $where[] = "i.job_opening_id = ?";
        $params[] = $f['jobOpeningId'];
    }
    if ($f['status'] !== null) {
        $where[] = "i.status = ?";
        $params[] = $f['status'];
    }
    if ($f['interviewerId'] !== null) {
        $where[] = "i.interviewer_employee_id = ?";
        $params[] = $f['interviewerId'];
    }

    $whereSql = implode(' AND ', $where);
    $baseFrom = "FROM interviews i JOIN candidates c ON i.candidate_id = c.id JOIN job_openings j ON i.job_opening_id = j.id";

    $countStmt = $db->prepare("SELECT COUNT(*) $baseFrom WHERE $whereSql");
    $countStmt->execute($params);
    $total = (int)$countStmt->fetchColumn();

    $statusStmt = $db->prepare("SELECT i.status, COUNT(*) AS cnt $baseFrom WHERE $whereSql GROUP BY i.status");
    $statusStmt->execute($params);
    $byStatus = [];
    foreach ($statusStmt->fetchAll(PDO::FETCH_ASSOC) as $sr) {
        $byStatus[$sr['status']] = (int)$sr['cnt'];
    }

    $offset = ($f['page'] - 1) * $f['perPage'];
    $dataStmt = $db->prepare("
        SELECT i.id, i.interview_round, i.interview_type, i.mode, i.scheduled_at, i.status,
               c.id AS cand_id, c.first_name, c.last_name, c.candidate_code,
               j.id AS job_id, j.title AS job_title, j.job_code
        $baseFrom
        WHERE $whereSql
        ORDER BY i.scheduled_at DESC, i.id DESC
        LIMIT {$f['perPage']} OFFSET {$offset}
    ");
    $dataStmt->execute($params);
    $rows = array_map(fn(array $r): array => [
        'id' => (int)$r['id'],
        'interview_round' => (int)$r['interview_round'],
        'interview_type' => $r['interview_type'],
        'mode' => $r['mode'],
        'scheduled_at' => $r['scheduled_at'],
        'status' => $r['status'],
        'candidate' => [
            'id' => (int)$r['cand_id'],
            'first_name' => $r['first_name'],
            'last_name' => $r['last_name'],
            'candidate_code' => $r['candidate_code'],
        ],
        'job_opening' => [
            'id' => (int)$r['job_id'],
            'title' => $r['job_title'],
            'job_code' => $r['job_code'],
        ],
    ], $dataStmt->fetchAll(PDO::FETCH_ASSOC));

    echo json_encode([
        'data' => $rows,
        'summary' => ['total' => $total, 'by_status' => $byStatus],
        'meta' => formatRecruitmentPaginationMeta($total, $f['page'], $f['perPage']),
    ]);
});

Router::get('/api/reports/recruitment/selected', function() {
    $db = Database::getConnection();
    if (!function_exists('requireRecruitmentPermission') || !requireRecruitmentPermission($db, 'recruitment.reports.view', 'Unauthorized: You do not have permission to view recruitment reports.')) {
        return;
    }

    $f = parseRecruitmentReportFilters();
    $where = ["c.deleted_at IS NULL", "j.deleted_at IS NULL", "c.status = 'Hired'"];
    $params = [];

    if ($f['dateFrom'] !== null) {
        $where[] = "DATE(c.created_at) >= ?";
        $params[] = $f['dateFrom'];
    }
    if ($f['dateTo'] !== null) {
        $where[] = "DATE(c.created_at) <= ?";
        $params[] = $f['dateTo'];
    }
    if ($f['jobOpeningId'] !== null) {
        $where[] = "c.job_opening_id = ?";
        $params[] = $f['jobOpeningId'];
    }

    $whereSql = implode(' AND ', $where);
    $countStmt = $db->prepare("SELECT COUNT(*) FROM candidates c JOIN job_openings j ON c.job_opening_id = j.id WHERE $whereSql");
    $countStmt->execute($params);
    $total = (int)$countStmt->fetchColumn();

    $offset = ($f['page'] - 1) * $f['perPage'];
    $dataStmt = $db->prepare("
        SELECT c.id, c.first_name, c.last_name, c.candidate_code, c.status, c.created_at, c.updated_at,
               j.id AS job_id, j.title AS job_title, j.job_code
        FROM candidates c
        JOIN job_openings j ON c.job_opening_id = j.id
        WHERE $whereSql
        ORDER BY c.updated_at DESC, c.id DESC
        LIMIT {$f['perPage']} OFFSET {$offset}
    ");
    $dataStmt->execute($params);
    $rawRows = $dataStmt->fetchAll(PDO::FETCH_ASSOC);
    $hiredMap = fetchCandidateTransitionTimestamps($db, array_column($rawRows, 'id'), 'Hired');

    $rows = array_map(fn(array $r): array => [
        'id' => (int)$r['id'],
        'first_name' => $r['first_name'],
        'last_name' => $r['last_name'],
        'candidate_code' => $r['candidate_code'],
        'status' => $r['status'],
        'created_at' => $r['created_at'],
        'hired_at' => $hiredMap[(int)$r['id']] ?? (!empty($r['updated_at']) ? $r['updated_at'] : null),
        'job_opening' => [
            'id' => (int)$r['job_id'],
            'title' => $r['job_title'],
            'job_code' => $r['job_code'],
        ],
    ], $rawRows);

    echo json_encode([
        'data' => $rows,
        'summary' => ['total' => $total],
        'meta' => formatRecruitmentPaginationMeta($total, $f['page'], $f['perPage']),
    ]);
});

Router::get('/api/reports/recruitment/time-to-hire', function() {
    $db = Database::getConnection();
    if (!function_exists('requireRecruitmentPermission') || !requireRecruitmentPermission($db, 'recruitment.reports.view', 'Unauthorized: You do not have permission to view recruitment reports.')) {
        return;
    }

    $f = parseRecruitmentReportFilters();
    $where = ["c.deleted_at IS NULL", "j.deleted_at IS NULL", "c.status = 'Hired'"];
    $params = [];

    if ($f['dateFrom'] !== null) {
        $where[] = "DATE(c.created_at) >= ?";
        $params[] = $f['dateFrom'];
    }
    if ($f['dateTo'] !== null) {
        $where[] = "DATE(c.created_at) <= ?";
        $params[] = $f['dateTo'];
    }
    if ($f['jobOpeningId'] !== null) {
        $where[] = "c.job_opening_id = ?";
        $params[] = $f['jobOpeningId'];
    }

    $whereSql = implode(' AND ', $where);
    $allStmt = $db->prepare("
        SELECT c.id, c.first_name, c.last_name, c.candidate_code, c.created_at, c.updated_at,
               j.id AS job_id, j.title AS job_title, j.job_code
        FROM candidates c
        JOIN job_openings j ON c.job_opening_id = j.id
        WHERE $whereSql
        ORDER BY c.updated_at DESC, c.id DESC
    ");
    $allStmt->execute($params);
    $allRows = $allStmt->fetchAll(PDO::FETCH_ASSOC);
    $total = count($allRows);
    $hiredMap = fetchCandidateTransitionTimestamps($db, array_column($allRows, 'id'), 'Hired');

    $durations = [];
    $enrichedAll = [];
    foreach ($allRows as $r) {
        $cid = (int)$r['id'];
        $hiredAt = $hiredMap[$cid] ?? (!empty($r['updated_at']) ? (string)$r['updated_at'] : null);
        $daysToHire = null;
        if (!empty($r['created_at']) && !empty($hiredAt)) {
            $cTs = strtotime(substr((string)$r['created_at'], 0, 10));
            $hTs = strtotime(substr($hiredAt, 0, 10));
            if ($cTs !== false && $hTs !== false && $hTs >= $cTs) {
                $daysToHire = (int)round(($hTs - $cTs) / 86400);
                $durations[] = $daysToHire;
            }
        }
        $enrichedAll[] = [
            'id' => $cid,
            'first_name' => $r['first_name'],
            'last_name' => $r['last_name'],
            'candidate_code' => $r['candidate_code'],
            'created_at' => $r['created_at'],
            'hired_at' => $hiredAt,
            'days_to_hire' => $daysToHire,
            'job_opening' => [
                'id' => (int)$r['job_id'],
                'title' => $r['job_title'],
                'job_code' => $r['job_code'],
            ],
        ];
    }

    $avgDays = !empty($durations) ? round(array_sum($durations) / count($durations), 1) : null;
    $minDays = !empty($durations) ? min($durations) : null;
    $maxDays = !empty($durations) ? max($durations) : null;
    $offset = ($f['page'] - 1) * $f['perPage'];
    $pagedRows = array_slice($enrichedAll, $offset, $f['perPage']);

    echo json_encode([
        'data' => $pagedRows,
        'calculation_note' => 'Days to hire is calculated from candidate application date (created_at) to Hired status timestamp.',
        'summary' => [
            'total_hired' => $total,
            'avg_days_to_hire' => $avgDays,
            'min_days_to_hire' => $minDays,
            'max_days_to_hire' => $maxDays,
            'average_days_to_hire' => $avgDays,
            'minimum_days_to_hire' => $minDays,
            'maximum_days_to_hire' => $maxDays,
        ],
        'meta' => formatRecruitmentPaginationMeta($total, $f['page'], $f['perPage']),
    ]);
});

Router::get('/api/reports/recruitment/hiring-cost', function() {
    $db = Database::getConnection();
    if (!function_exists('requireRecruitmentPermission') || !requireRecruitmentPermission($db, 'recruitment.reports.view', 'Unauthorized: You do not have permission to view recruitment reports.')) {
        return;
    }

    $f = parseRecruitmentReportFilters();
    $where = ["ol.deleted_at IS NULL", "c.deleted_at IS NULL", "j.deleted_at IS NULL", "ol.offer_status = 'Accepted'"];
    $params = [];

    if ($f['dateFrom'] !== null) {
        $where[] = "ol.offer_date >= ?";
        $params[] = $f['dateFrom'];
    }
    if ($f['dateTo'] !== null) {
        $where[] = "ol.offer_date <= ?";
        $params[] = $f['dateTo'];
    }
    if ($f['jobOpeningId'] !== null) {
        $where[] = "ol.job_opening_id = ?";
        $params[] = $f['jobOpeningId'];
    }

    $whereSql = implode(' AND ', $where);
    $baseFrom = "FROM offer_letters ol JOIN candidates c ON ol.candidate_id = c.id JOIN job_openings j ON ol.job_opening_id = j.id";

    $sumStmt = $db->prepare("
        SELECT COUNT(*) AS total_offers,
               COALESCE(SUM(CASE WHEN ol.salary_amount IS NOT NULL THEN ol.salary_amount ELSE 0 END), 0) AS total_salary,
               AVG(ol.salary_amount) AS avg_salary
        $baseFrom
        WHERE $whereSql
    ");
    $sumStmt->execute($params);
    $sumRow = $sumStmt->fetch(PDO::FETCH_ASSOC) ?: ['total_offers' => 0, 'total_salary' => 0, 'avg_salary' => null];
    $total = (int)$sumRow['total_offers'];

    $offset = ($f['page'] - 1) * $f['perPage'];
    $dataStmt = $db->prepare("
        SELECT ol.id, ol.offer_code, ol.offer_date, ol.salary_amount, ol.salary_currency, ol.salary_frequency,
               c.id AS cand_id, c.first_name, c.last_name, c.candidate_code,
               j.id AS job_id, j.title AS job_title, j.job_code
        $baseFrom
        WHERE $whereSql
        ORDER BY ol.offer_date DESC, ol.id DESC
        LIMIT {$f['perPage']} OFFSET {$offset}
    ");
    $dataStmt->execute($params);
    $rows = array_map(fn(array $r): array => [
        'id' => (int)$r['id'],
        'offer_code' => $r['offer_code'],
        'offer_date' => $r['offer_date'],
        'salary_amount' => $r['salary_amount'] !== null ? (float)$r['salary_amount'] : null,
        'salary_currency' => $r['salary_currency'],
        'salary_frequency' => $r['salary_frequency'],
        'candidate' => [
            'id' => (int)$r['cand_id'],
            'first_name' => $r['first_name'],
            'last_name' => $r['last_name'],
            'candidate_code' => $r['candidate_code'],
        ],
        'job_opening' => [
            'id' => (int)$r['job_id'],
            'title' => $r['job_title'],
            'job_code' => $r['job_code'],
        ],
    ], $dataStmt->fetchAll(PDO::FETCH_ASSOC));

    echo json_encode([
        'data' => $rows,
        'disclaimer' => 'Based on accepted offer letters only; excludes soft-deleted offers, candidates, and job openings.',
        'summary' => [
            'total_accepted_offers' => $total,
            'total_offered_salary' => $total > 0 ? round((float)$sumRow['total_salary'], 2) : 0,
            'avg_offered_salary' => ($total > 0 && $sumRow['avg_salary'] !== null) ? round((float)$sumRow['avg_salary'], 2) : 0,
        ],
        'meta' => formatRecruitmentPaginationMeta($total, $f['page'], $f['perPage']),
    ]);
});

// ==========================================
// PERFORMANCE REPORTS
// ==========================================

Router::get('/api/reports/performance/employee-ratings', function() {
    Auth::authenticate();
    echo json_encode(['data' => []]);
});

Router::get('/api/reports/performance/department-performance', function() {
    Auth::authenticate();
    echo json_encode(['data' => []]);
});

Router::get('/api/reports/performance/goal-completion', function() {
    Auth::authenticate();
    echo json_encode(['data' => []]);
});

Router::get('/api/reports/performance/training-completion', function() {
    Auth::authenticate();
    echo json_encode(['data' => []]);
});
