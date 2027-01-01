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

if (!function_exists('isSalaryBasicComponentName')) {
    function isSalaryBasicComponentName(string $name): bool {
        $lower = strtolower(trim($name));
        return $lower === 'basic' || $lower === 'basic salary' || strpos($lower, 'basic') !== false;
    }
}

if (!function_exists('validateAndNormalizeSalaryComponents')) {
    /**
     * Validates and normalizes salary structure components (fixed & percentage).
     *
     * @return array{ok:bool, components?:array, message?:string}
     */
    function validateAndNormalizeSalaryComponents($rawComponents): array {
        if (!is_array($rawComponents) || empty($rawComponents)) {
            return ['ok' => false, 'message' => 'At least one salary component is required.'];
        }

        $normalized = [];
        $hasPercentage = false;
        $hasFixedBasic = false;

        foreach ($rawComponents as $comp) {
            if (!is_array($comp)) {
                return ['ok' => false, 'message' => 'Invalid salary component format.'];
            }
            $name = trim((string)($comp['name'] ?? ''));
            if ($name === '') {
                return ['ok' => false, 'message' => 'Component name is required for all components.'];
            }
            $type = (string)($comp['type'] ?? '');
            if (!in_array($type, ['Earning', 'Deduction'], true)) {
                return ['ok' => false, 'message' => "Invalid component type for '{$name}'. Must be Earning or Deduction."];
            }
            $calcType = strtolower(trim((string)($comp['calculation_type'] ?? 'fixed')));
            if (!in_array($calcType, ['fixed', 'percentage'], true)) {
                return ['ok' => false, 'message' => "Invalid calculation_type for '{$name}'. Must be fixed or percentage."];
            }
            if (!isset($comp['amount']) || $comp['amount'] === '' || !is_numeric($comp['amount'])) {
                return ['ok' => false, 'message' => "Valid numeric amount is required for '{$name}'."];
            }
            $amount = round((float)$comp['amount'], 2);
            if ($amount < 0) {
                return ['ok' => false, 'message' => "Amount cannot be negative for '{$name}'."];
            }
            if ($calcType === 'percentage') {
                if (isSalaryBasicComponentName($name)) {
                    return ['ok' => false, 'message' => 'Basic Salary component cannot use percentage calculation.'];
                }
                if ($amount > 100) {
                    return ['ok' => false, 'message' => "Percentage for '{$name}' must be between 0 and 100."];
                }
                $hasPercentage = true;
                $basis = 'Basic';
            } else {
                if (isSalaryBasicComponentName($name)) {
                    $hasFixedBasic = true;
                }
                $basis = null;
            }

            $normalized[] = [
                'name' => $name,
                'type' => $type,
                'calculation_type' => $calcType,
                'percentage_basis' => $basis,
                'amount' => $amount,
            ];
        }

        if ($hasPercentage && !$hasFixedBasic) {
            return ['ok' => false, 'message' => 'A fixed Basic Salary component is required when percentage components are configured.'];
        }

        return ['ok' => true, 'components' => $normalized];
    }
}

if (!function_exists('calculateSalaryStructureBreakdown')) {
    /**
     * Shared payroll calculation engine for fixed and Basic-percentage components.
     *
     * @return array{basic_salary:float, gross_earnings:float, total_deductions:float, net_salary:float, breakdown:array}
     */
    function calculateSalaryStructureBreakdown(array $components): array {
        $basicSalary = 0.0;
        foreach ($components as $c) {
            $calcType = strtolower(trim((string)($c['calculation_type'] ?? 'fixed')));
            if ($calcType !== 'percentage' && isSalaryBasicComponentName((string)($c['name'] ?? ''))) {
                $basicSalary = round((float)$c['amount'], 2);
                break;
            }
        }

        $grossEarnings = 0.0;
        $totalDeductions = 0.0;
        $breakdown = [];

        foreach ($components as $c) {
            $name = (string)($c['name'] ?? '');
            $type = (string)($c['type'] ?? 'Earning');
            $calcType = strtolower(trim((string)($c['calculation_type'] ?? 'fixed')));
            $rawAmount = (float)($c['amount'] ?? 0);

            if ($calcType === 'percentage') {
                $calcAmount = round(($rawAmount / 100.0) * $basicSalary, 2);
                $pctVal = round($rawAmount, 2);
                $basis = !empty($c['percentage_basis']) ? (string)$c['percentage_basis'] : 'Basic';
            } else {
                $calcAmount = round($rawAmount, 2);
                $pctVal = null;
                $basis = null;
            }

            if ($type === 'Earning') {
                $grossEarnings = round($grossEarnings + $calcAmount, 2);
            } else {
                $totalDeductions = round($totalDeductions + $calcAmount, 2);
            }

            $breakdown[] = [
                'component_name' => $name,
                'component_type' => $type,
                'calculation_type' => $calcType,
                'percentage_value' => $pctVal,
                'percentage_basis' => $basis,
                'amount' => $calcAmount,
            ];
        }

        $netSalary = round($grossEarnings - $totalDeductions, 2);

        return [
            'basic_salary' => $basicSalary,
            'gross_earnings' => $grossEarnings,
            'total_deductions' => $totalDeductions,
            'net_salary' => $netSalary,
            'breakdown' => $breakdown,
        ];
    }
}

if (!function_exists('calculateMonthlyAttendanceAndLop')) {
    /**
     * Consolidates daily attendance, approved paid/unpaid/half-day leave, holidays,
     * per-date shift rotations & weekly offs, and joining/exit dates for payroll.
     */
    function calculateMonthlyAttendanceAndLop(PDO $db, array $empRow, int $month, int $year): array {
        $empId = (int)$empRow['id'];
        $calendarDays = cal_days_in_month(CAL_GREGORIAN, $month, $year);
        $monthStart = sprintf('%04d-%02d-01', $year, $month);
        $monthEnd = sprintf('%04d-%02d-%02d', $year, $month, $calendarDays);

        $doj = !empty($empRow['date_of_joining']) ? (string)$empRow['date_of_joining'] : $monthStart;
        $exitDate = !empty($empRow['exit_date']) ? (string)$empRow['exit_date'] : null;

        $winStart = ($doj > $monthStart) ? $doj : $monthStart;
        $winEnd = ($exitDate !== null && $exitDate < $monthEnd) ? $exitDate : $monthEnd;

        if ($winStart > $winEnd) {
            return [
                'calendar_days' => $calendarDays,
                'eligible_days' => 0.0,
                'payable_days' => 0.0,
                'paid_leave_days' => 0.0,
                'unpaid_leave_days' => 0.0,
                'absent_days' => 0.0,
                'lop_days' => 0.0,
                'total_working_minutes' => 0,
            ];
        }

        // 1. Company attendance settings
        $companyWeeklyOffs = null;
        $companyCutoffTime = null;
        try {
            $csRow = $db->query("SELECT weekly_off_days, absent_cutoff_time FROM company_attendance_settings LIMIT 1")->fetch(PDO::FETCH_ASSOC);
            if ($csRow) {
                if (!empty($csRow['weekly_off_days'])) {
                    $decodedWo = json_decode((string)$csRow['weekly_off_days'], true);
                    if (is_array($decodedWo)) {
                        $companyWeeklyOffs = $decodedWo;
                    }
                }
                $companyCutoffTime = $csRow['absent_cutoff_time'] ?? null;
            }
        } catch (\Throwable $e) {
            // Optional table fallback
        }

        // 2. Employee weekly-off exception
        $exceptionsMap = [];
        try {
            $exStmt = $db->prepare("SELECT weekly_off_days FROM employee_weekly_off_exceptions WHERE employee_id = ? LIMIT 1");
            $exStmt->execute([$empId]);
            $exRow = $exStmt->fetch(PDO::FETCH_ASSOC);
            if ($exRow && !empty($exRow['weekly_off_days'])) {
                $decodedEx = json_decode((string)$exRow['weekly_off_days'], true);
                if (is_array($decodedEx)) {
                    $exceptionsMap[$empId] = $decodedEx;
                }
            }
        } catch (\Throwable $e) {}

        // 3. Shifts map & active rotations overlapping [winStart, winEnd]
        $shiftsMap = [];
        try {
            foreach ($db->query("SELECT id, weekly_off_days, absent_cutoff_time FROM shifts")->fetchAll(PDO::FETCH_ASSOC) as $sh) {
                $shWo = !empty($sh['weekly_off_days']) ? json_decode((string)$sh['weekly_off_days'], true) : null;
                $shiftsMap[(int)$sh['id']] = [
                    'weekly_off_days' => is_array($shWo) ? $shWo : null,
                    'absent_cutoff_time' => $sh['absent_cutoff_time'] ?? null,
                ];
            }
        } catch (\Throwable $e) {}

        $rotations = [];
        try {
            $rotStmt = $db->prepare("
                SELECT shift_id, start_date, end_date
                FROM employee_shift_rotations
                WHERE employee_id = ?
                  AND status = 'Active'
                  AND start_date <= ?
                  AND (end_date IS NULL OR end_date >= ?)
                ORDER BY start_date DESC, id DESC
            ");
            $rotStmt->execute([$empId, $winEnd, $winStart]);
            $rotations = $rotStmt->fetchAll(PDO::FETCH_ASSOC);
        } catch (\Throwable $e) {}

        // 4. Holidays in [winStart, winEnd]
        $holidaysMap = [];
        try {
            $hStmt = $db->prepare("SELECT holiday_date FROM holidays WHERE is_active = 1 AND holiday_date BETWEEN ? AND ?");
            $hStmt->execute([$winStart, $winEnd]);
            foreach ($hStmt->fetchAll(PDO::FETCH_COLUMN) as $hd) {
                $holidaysMap[(string)$hd] = true;
            }
        } catch (\Throwable $e) {}

        // 5. Attendances in [winStart, winEnd]
        $attMap = [];
        $attStmt = $db->prepare("
            SELECT attendance_date, status, working_minutes
            FROM attendances
            WHERE employee_id = ? AND attendance_date BETWEEN ? AND ?
        ");
        $attStmt->execute([$empId, $winStart, $winEnd]);
        foreach ($attStmt->fetchAll(PDO::FETCH_ASSOC) as $ar) {
            $attMap[(string)$ar['attendance_date']] = $ar;
        }

        // 6. Approved leave requests overlapping [winStart, winEnd]
        $leaveStmt = $db->prepare("
            SELECT lr.from_date, lr.to_date, lr.is_half_day, lr.half_day_session, lt.is_unpaid
            FROM leave_requests lr
            JOIN leave_types lt ON lr.leave_type_id = lt.id
            WHERE lr.employee_id = ?
              AND lr.status = 'Approved'
              AND lr.from_date <= ?
              AND lr.to_date >= ?
        ");
        $leaveStmt->execute([$empId, $winEnd, $winStart]);
        $approvedLeaves = $leaveStmt->fetchAll(PDO::FETCH_ASSOC);

        $today = date('Y-m-d');
        $nowTime = date('H:i:s');

        $eligibleDays = 0.0;
        $payableDays = 0.0;
        $paidLeaveDays = 0.0;
        $unpaidLeaveDays = 0.0;
        $absentDays = 0.0;
        $totalWorkingMinutes = 0;

        $cursor = new DateTimeImmutable($winStart);
        $endDt = new DateTimeImmutable($winEnd);

        while ($cursor <= $endDt) {
            $d = $cursor->format('Y-m-d');
            $dayName = $cursor->format('l');
            $eligibleDays += 1.0;

            // Resolve per-date shift
            $effectiveShiftId = !empty($empRow['shift_id']) ? (int)$empRow['shift_id'] : null;
            foreach ($rotations as $rot) {
                if ($rot['start_date'] <= $d && ($rot['end_date'] === null || $rot['end_date'] >= $d)) {
                    $effectiveShiftId = (int)$rot['shift_id'];
                    break;
                }
            }

            $weeklyInfo = function_exists('resolveEffectiveWeeklyOff')
                ? resolveEffectiveWeeklyOff($empId, $effectiveShiftId, $exceptionsMap, $shiftsMap, $companyWeeklyOffs)
                : ['days' => [], 'source' => 'unconfigured'];
            $isWeeklyOff = is_array($weeklyInfo['days']) && in_array($dayName, $weeklyInfo['days'], true);
            $isHoliday = isset($holidaysMap[$d]);

            $attRow = $attMap[$d] ?? null;
            if ($attRow && !empty($attRow['working_minutes'])) {
                $totalWorkingMinutes += (int)$attRow['working_minutes'];
            }

            // Holiday or Weekly Off always counts as 1.0 paid non-working day (even if leave spans over it)
            if ($isHoliday || $isWeeklyOff) {
                $payableDays += 1.0;
                $cursor = $cursor->modify('+1 day');
                continue;
            }

            // Deduplicate approved leaves covering date $d
            $hasFullPaid = false;
            $hasFullUnpaid = false;
            $paidSessions = [];
            $unpaidSessions = [];

            foreach ($approvedLeaves as $lr) {
                if ($lr['from_date'] <= $d && $lr['to_date'] >= $d) {
                    $isUnpaid = !empty($lr['is_unpaid']);
                    $isHalf = !empty($lr['is_half_day']);
                    if (!$isHalf) {
                        if ($isUnpaid) $hasFullUnpaid = true;
                        else $hasFullPaid = true;
                    } else {
                        $sess = !empty($lr['half_day_session']) ? (string)$lr['half_day_session'] : 'First Half';
                        if ($isUnpaid) $unpaidSessions[$sess] = true;
                        else $paidSessions[$sess] = true;
                    }
                }
            }

            $attStatus = $attRow ? strtolower(trim((string)$attRow['status'])) : '';
            $isPresentFull = in_array($attStatus, ['present', 'late', 'remote'], true);
            $isPresentHalf = ($attStatus === 'half day');

            $cutoffInfo = function_exists('resolveEffectiveCutoffTime')
                ? resolveEffectiveCutoffTime($effectiveShiftId, $shiftsMap, $companyCutoffTime)
                : ['time' => null];
            $cutoffPassed = ($d < $today) || ($d === $today && !empty($cutoffInfo['time']) && $nowTime >= (string)$cutoffInfo['time']);
            $isFutureOrBeforeCutoff = ($d > $today) || ($d === $today && !$cutoffPassed);
            $isUnconfiguredSchedule = (($weeklyInfo['source'] ?? 'unconfigured') === 'unconfigured');

            if ($isPresentFull) {
                $payableDays += 1.0;
            } elseif ($isPresentHalf) {
                // 0.5 worked; resolve remaining 0.5 against approved leave (considering half_day_session)
                $worked = 0.5;
                $remPaid = 0.0;
                $remUnpaid = 0.0;

                if ($hasFullPaid || !empty($paidSessions)) {
                    $remPaid = 0.5;
                } elseif ($hasFullUnpaid || !empty($unpaidSessions)) {
                    $remUnpaid = 0.5;
                }

                $unaccounted = round(1.0 - $worked - $remPaid - $remUnpaid, 2);
                $dayAbsent = 0.0;
                if ($unaccounted > 0) {
                    if ($isFutureOrBeforeCutoff || $isUnconfiguredSchedule) {
                        $worked += $unaccounted;
                    } else {
                        $dayAbsent = $unaccounted;
                    }
                }

                $paidLeaveDays += $remPaid;
                $unpaidLeaveDays += $remUnpaid;
                $absentDays += $dayAbsent;
                $payableDays += ($worked + $remPaid);
            } else {
                // No full/half attendance punch
                if ($hasFullPaid) {
                    $paidLeaveDays += 1.0;
                    $payableDays += 1.0;
                } elseif ($hasFullUnpaid) {
                    $unpaidLeaveDays += 1.0;
                } elseif (!empty($paidSessions) || !empty($unpaidSessions)) {
                    // Combine distinct half-day sessions (e.g. First Half + Second Half) without exceeding 1.0
                    $allSessions = ['First Half', 'Second Half'];
                    $dayPaid = 0.0;
                    $dayUnpaid = 0.0;
                    foreach ($allSessions as $sName) {
                        if (isset($paidSessions[$sName])) {
                            $dayPaid += 0.5;
                        } elseif (isset($unpaidSessions[$sName])) {
                            $dayUnpaid += 0.5;
                        }
                    }
                    $dayPaid = min(1.0, $dayPaid);
                    $dayUnpaid = min(1.0 - $dayPaid, $dayUnpaid);
                    $rem = round(1.0 - $dayPaid - $dayUnpaid, 2);
                    $dayAbsent = 0.0;
                    $dayPayable = $dayPaid;
                    if ($rem > 0) {
                        if ($isFutureOrBeforeCutoff || $isUnconfiguredSchedule) {
                            $dayPayable += $rem;
                        } else {
                            $dayAbsent = $rem;
                        }
                    }
                    $paidLeaveDays += $dayPaid;
                    $unpaidLeaveDays += $dayUnpaid;
                    $absentDays += $dayAbsent;
                    $payableDays += $dayPayable;
                } else {
                    if ($isFutureOrBeforeCutoff || $isUnconfiguredSchedule) {
                        $payableDays += 1.0;
                    } else {
                        $absentDays += 1.0;
                    }
                }
            }

            $cursor = $cursor->modify('+1 day');
        }

        $lopDays = round($unpaidLeaveDays + $absentDays, 2);

        return [
            'calendar_days' => $calendarDays,
            'eligible_days' => round($eligibleDays, 2),
            'payable_days' => round($payableDays, 2),
            'paid_leave_days' => round($paidLeaveDays, 2),
            'unpaid_leave_days' => round($unpaidLeaveDays, 2),
            'absent_days' => round($absentDays, 2),
            'lop_days' => $lopDays,
            'total_working_minutes' => $totalWorkingMinutes,
        ];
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
            'employee_code' => $s['employee_code'],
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

    if (empty($input['effective_from'])) {
        http_response_code(400);
        echo json_encode(['message' => 'effective_from is required']);
        return;
    }
    $compCheck = validateAndNormalizeSalaryComponents($input['components'] ?? []);
    if (!$compCheck['ok']) {
        http_response_code(422);
        echo json_encode(['message' => $compCheck['message']]);
        return;
    }
    $normalizedComponents = $compCheck['components'];
    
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
        
        $compStmt = $db->prepare("
            INSERT INTO salary_components (salary_structure_id, name, type, calculation_type, percentage_basis, amount, created_at, updated_at)
            VALUES (:sid, :name, :type, :calc_type, :pct_basis, :amount, NOW(), NOW())
        ");
        foreach ($normalizedComponents as $comp) {
            $compStmt->execute([
                'sid' => $structureId,
                'name' => $comp['name'],
                'type' => $comp['type'],
                'calc_type' => $comp['calculation_type'],
                'pct_basis' => $comp['percentage_basis'],
                'amount' => $comp['amount'],
            ]);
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

    if (empty($input['effective_from'])) {
        http_response_code(400);
        echo json_encode(['message' => 'effective_from is required']);
        return;
    }

    $normalizedComponents = null;
    if (isset($input['components'])) {
        $compCheck = validateAndNormalizeSalaryComponents($input['components']);
        if (!$compCheck['ok']) {
            http_response_code(422);
            echo json_encode(['message' => $compCheck['message']]);
            return;
        }
        $normalizedComponents = $compCheck['components'];
    }
    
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
        
        if ($normalizedComponents !== null) {
            $db->prepare("DELETE FROM salary_components WHERE salary_structure_id = ?")->execute([$id]);
            $compStmt = $db->prepare("
                INSERT INTO salary_components (salary_structure_id, name, type, calculation_type, percentage_basis, amount, created_at, updated_at)
                VALUES (:sid, :name, :type, :calc_type, :pct_basis, :amount, NOW(), NOW())
            ");
            foreach ($normalizedComponents as $comp) {
                $compStmt->execute([
                    'sid' => $id,
                    'name' => $comp['name'],
                    'type' => $comp['type'],
                    'calc_type' => $comp['calculation_type'],
                    'pct_basis' => $comp['percentage_basis'],
                    'amount' => $comp['amount'],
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
        // Lock any existing payroll row for this employee/month/year to protect Approved/Finalized records
        $existStmt = $db->prepare("
            SELECT id, status
            FROM payrolls
            WHERE employee_id = ? AND month = ? AND year = ?
            LIMIT 1
            FOR UPDATE
        ");
        $existStmt->execute([$employee_id, $month, $year]);
        $existingPayroll = $existStmt->fetch(PDO::FETCH_ASSOC);

        if ($existingPayroll && in_array($existingPayroll['status'], ['Approved', 'Finalized'], true)) {
            $db->rollBack();
            http_response_code(409);
            echo json_encode([
                'message' => "Payroll for {$month}/{$year} is already {$existingPayroll['status']} and cannot be overwritten."
            ]);
            return;
        }

        $calendarDays = cal_days_in_month(CAL_GREGORIAN, (int)$month, (int)$year);
        $monthStart = sprintf('%04d-%02d-01', (int)$year, (int)$month);
        $monthEnd = sprintf('%04d-%02d-%02d', (int)$year, (int)$month, $calendarDays);

        $empStmt = $db->prepare("SELECT id, date_of_joining, exit_date, shift_id FROM employees WHERE id = ? AND deleted_at IS NULL LIMIT 1");
        $empStmt->execute([$employee_id]);
        $empRow = $empStmt->fetch(PDO::FETCH_ASSOC);
        if (!$empRow) {
            throw new \Exception("Employee not found");
        }

        // Find effective active salary structure for this employee & month
        $stmt = $db->prepare("
            SELECT ss.* 
            FROM salary_structures ss 
            WHERE ss.employee_id = ?
              AND ss.status = 'Active'
              AND ss.effective_from <= ?
              AND (ss.effective_to IS NULL OR ss.effective_to >= ?)
            ORDER BY ss.effective_from DESC, ss.id DESC
        ");
        $stmt->execute([$employee_id, $monthEnd, $monthStart]);
        $matchingStructures = $stmt->fetchAll(PDO::FETCH_ASSOC);
        
        if (empty($matchingStructures)) {
            throw new \Exception("No active salary structure found for employee for $month/$year");
        }
        if (count($matchingStructures) > 1) {
            throw new \Exception("Multiple overlapping active salary structures found for employee for $month/$year");
        }
        $st = $matchingStructures[0];
        
        $compStmt = $db->prepare("SELECT name, type, calculation_type, percentage_basis, amount FROM salary_components WHERE salary_structure_id = ? ORDER BY id ASC");
        $compStmt->execute([$st['id']]);
        $components = $compStmt->fetchAll(PDO::FETCH_ASSOC);

        $monthlyCalc = calculateSalaryStructureBreakdown($components);
        $attStats = calculateMonthlyAttendanceAndLop($db, $empRow, (int)$month, (int)$year);

        $prorationFactor = $attStats['calendar_days'] > 0
            ? ($attStats['payable_days'] / $attStats['calendar_days'])
            : 0.0;

        // Mandatory separation:
        // Earned Gross = Monthly Gross * Payable Days / Calendar Days
        // LOP Amount   = Monthly Gross * LOP Days / Calendar Days (never includes pre-joining/post-exit days)
        $earnedBasic = round($monthlyCalc['basic_salary'] * $prorationFactor, 2);
        $earnedGross = round($monthlyCalc['gross_earnings'] * $prorationFactor, 2);
        $proratedDeductions = round($monthlyCalc['total_deductions'] * $prorationFactor, 2);
        $lopAmount = $attStats['calendar_days'] > 0
            ? round($monthlyCalc['gross_earnings'] * ($attStats['lop_days'] / $attStats['calendar_days']), 2)
            : 0.0;
        $netSalary = round($earnedGross - $proratedDeductions, 2);

        $proratedBreakdown = array_map(static function (array $item) use ($prorationFactor): array {
            $item['monthly_amount'] = $item['amount'];
            $item['amount'] = round(((float)$item['amount']) * $prorationFactor, 2);
            return $item;
        }, $monthlyCalc['breakdown']);

        // Phase C: Overtime & Carry-Forward Adjustments
        if ($existingPayroll) {
            $db->prepare("UPDATE overtime_requests SET payroll_id = NULL WHERE payroll_id = ?")->execute([(int)$existingPayroll['id']]);
            $db->prepare("UPDATE overtime_requests SET adjustment_payroll_id = NULL WHERE adjustment_payroll_id = ?")->execute([(int)$existingPayroll['id']]);
            $db->prepare("UPDATE payroll_adjustments SET target_payroll_id = NULL WHERE target_payroll_id = ?")->execute([(int)$existingPayroll['id']]);
        }

        $otSettings = function_exists('getCompanyPayrollSettings') ? getCompanyPayrollSettings($db) : null;
        $totalOvertimeMinutes = 0;
        $totalOvertimeAmount = 0.0;
        $otWarning = null;
        $consumedOtIds = [];
        $consumedCarryIds = [];
        $consumedAdjIds = [];

        // Lock eligible Approved overtime requests not yet paid in any payroll
        $otLockStmt = $db->prepare("
            SELECT ot.*, sh.start_time AS shift_start_time, sh.end_time AS shift_end_time
            FROM overtime_requests ot
            LEFT JOIN shifts sh ON ot.shift_id = sh.id
            WHERE ot.employee_id = ?
              AND ot.status = 'Approved'
              AND ot.payroll_id IS NULL
              AND ot.adjustment_payroll_id IS NULL
              AND ot.overtime_date <= ?
            FOR UPDATE
        ");
        $otLockStmt->execute([$employee_id, $monthEnd]);
        $eligibleOtRows = $otLockStmt->fetchAll(PDO::FETCH_ASSOC);

        // Lock unconsumed payroll adjustments (e.g. post-payroll OT corrections)
        $adjLockStmt = $db->prepare("
            SELECT pa.*, ot.day_type AS parent_day_type, ot.shift_id AS parent_shift_id,
                   sh.start_time AS shift_start_time, sh.end_time AS shift_end_time
            FROM payroll_adjustments pa
            LEFT JOIN overtime_correction_requests ocr ON pa.source_type = 'overtime_correction' AND pa.source_id = ocr.id
            LEFT JOIN overtime_requests ot ON ocr.overtime_request_id = ot.id
            LEFT JOIN shifts sh ON ot.shift_id = sh.id
            WHERE pa.employee_id = ?
              AND pa.target_payroll_id IS NULL
            FOR UPDATE
        ");
        $adjLockStmt->execute([$employee_id]);
        $pendingAdjustments = $adjLockStmt->fetchAll(PDO::FETCH_ASSOC);

        if ($otSettings === null) {
            if (!empty($eligibleOtRows) || !empty($pendingAdjustments)) {
                $otWarning = 'Overtime settings are not configured. Approved overtime was carried forward unpaid.';
            }
        } else {
            $cutoffDay = min($attStats['calendar_days'], max(1, (int)$otSettings['overtime_cutoff_day']));
            $cutoffDatetime = sprintf('%04d-%02d-%02d 23:59:59', (int)$year, (int)$month, $cutoffDay);

            $calcShiftMins = static function (?string $st, ?string $et): int {
                if (empty($st) || empty($et)) return 0;
                $sMin = (int)substr($st, 0, 2) * 60 + (int)substr($st, 3, 2);
                $eMin = (int)substr($et, 0, 2) * 60 + (int)substr($et, 3, 2);
                if ($eMin <= $sMin) $eMin += 24 * 60;
                return max(0, $eMin - $sMin);
            };

            foreach ($eligibleOtRows as $otRow) {
                $otDate = (string)$otRow['overtime_date'];
                $approvedAt = (string)($otRow['approved_at'] ?? $otRow['updated_at'] ?? '');
                $inCurrentMonth = ($otDate >= $monthStart && $otDate <= $monthEnd);

                // If in current month but approved after cutoff, carry forward to NEXT payroll (skip here)
                if ($inCurrentMonth && $approvedAt !== '' && $approvedAt > $cutoffDatetime) {
                    continue;
                }

                $shiftMins = $calcShiftMins($otRow['shift_start_time'] ?? null, $otRow['shift_end_time'] ?? null);
                $otMins = (int)$otRow['calculated_minutes'];
                $otAmt = function_exists('calculateOvertimeAmountFromSettings')
                    ? calculateOvertimeAmountFromSettings(
                        $otMins,
                        (string)$otRow['day_type'],
                        $otSettings,
                        $monthlyCalc['basic_salary'],
                        $monthlyCalc['gross_earnings'],
                        $attStats['calendar_days'],
                        $shiftMins
                    )
                    : null;

                if ($otAmt === null) {
                    $otWarning = 'Overtime amount could not be calculated due to missing salary/working-hours basis.';
                    continue;
                }

                $totalOvertimeMinutes += $otMins;
                $totalOvertimeAmount = round($totalOvertimeAmount + $otAmt, 2);
                if ($inCurrentMonth) {
                    $consumedOtIds[] = ['id' => (int)$otRow['id'], 'amount' => $otAmt];
                } else {
                    $consumedCarryIds[] = ['id' => (int)$otRow['id'], 'amount' => $otAmt];
                }
            }

            foreach ($pendingAdjustments as $adjRow) {
                $minsDelta = (int)($adjRow['minutes_delta'] ?? 0);
                $shiftMins = $calcShiftMins($adjRow['shift_start_time'] ?? null, $adjRow['shift_end_time'] ?? null);
                $adjAmt = (float)($adjRow['amount'] ?? 0);
                $adjCalculated = ($adjAmt != 0.0 || $minsDelta === 0);
                if (!$adjCalculated && function_exists('calculateOvertimeAmountFromSettings')) {
                    $absCalc = calculateOvertimeAmountFromSettings(
                        abs($minsDelta),
                        (string)($adjRow['parent_day_type'] ?? 'Normal'),
                        $otSettings,
                        $monthlyCalc['basic_salary'],
                        $monthlyCalc['gross_earnings'],
                        $attStats['calendar_days'],
                        $shiftMins
                    );
                    if ($absCalc !== null) {
                        $adjAmt = ($minsDelta >= 0) ? $absCalc : -$absCalc;
                        $adjCalculated = true;
                    }
                }
                if (!$adjCalculated) {
                    $otWarning = 'Overtime adjustment amount could not be calculated due to missing salary/working-hours basis.';
                    continue;
                }
                $totalOvertimeMinutes += $minsDelta;
                $totalOvertimeAmount = round($totalOvertimeAmount + $adjAmt, 2);
                $consumedAdjIds[] = ['id' => (int)$adjRow['id'], 'amount' => $adjAmt];
            }
        }

        $finalGross = round($earnedGross + $totalOvertimeAmount, 2);
        $netSalary = round($finalGross - $proratedDeductions, 2);

        if ($existingPayroll) {
            $upd = $db->prepare("
                UPDATE payrolls
                SET basic_salary = :basic,
                    gross_earnings = :gross,
                    total_deductions = :ded,
                    net_salary = :net,
                    total_working_minutes = :work_mins,
                    total_overtime_minutes = :ot_mins,
                    calendar_days = :cal_days,
                    payable_days = :pay_days,
                    paid_leave_days = :paid_leave,
                    unpaid_leave_days = :unpaid_leave,
                    absent_days = :abs_days,
                    lop_days = :lop_days,
                    lop_amount = :lop_amt,
                    overtime_amount = :ot_amt,
                    component_breakdown = :breakdown,
                    updated_at = NOW()
                WHERE id = :id AND status = 'Draft'
            ");
            $upd->execute([
                'basic' => $earnedBasic,
                'gross' => $finalGross,
                'ded' => $proratedDeductions,
                'net' => $netSalary,
                'work_mins' => $attStats['total_working_minutes'],
                'ot_mins' => $totalOvertimeMinutes,
                'cal_days' => $attStats['calendar_days'],
                'pay_days' => $attStats['payable_days'],
                'paid_leave' => $attStats['paid_leave_days'],
                'unpaid_leave' => $attStats['unpaid_leave_days'],
                'abs_days' => $attStats['absent_days'],
                'lop_days' => $attStats['lop_days'],
                'lop_amt' => $lopAmount,
                'ot_amt' => $totalOvertimeAmount,
                'breakdown' => json_encode($proratedBreakdown),
                'id' => (int)$existingPayroll['id'],
            ]);
            $payrollId = (int)$existingPayroll['id'];
        } else {
            $insert = $db->prepare("
                INSERT INTO payrolls (
                    employee_id, month, year, basic_salary, gross_earnings, total_deductions, net_salary,
                    total_working_minutes, total_overtime_minutes, calendar_days, payable_days, paid_leave_days, unpaid_leave_days,
                    absent_days, lop_days, lop_amount, overtime_amount, component_breakdown, status, created_at, updated_at
                )
                VALUES (
                    :emp, :m, :y, :basic, :gross, :ded, :net,
                    :work_mins, :ot_mins, :cal_days, :pay_days, :paid_leave, :unpaid_leave,
                    :abs_days, :lop_days, :lop_amt, :ot_amt, :breakdown, 'Draft', NOW(), NOW()
                )
            ");
            $insert->execute([
                'emp' => $employee_id,
                'm' => (int)$month,
                'y' => (int)$year,
                'basic' => $earnedBasic,
                'gross' => $finalGross,
                'ded' => $proratedDeductions,
                'net' => $netSalary,
                'work_mins' => $attStats['total_working_minutes'],
                'ot_mins' => $totalOvertimeMinutes,
                'cal_days' => $attStats['calendar_days'],
                'pay_days' => $attStats['payable_days'],
                'paid_leave' => $attStats['paid_leave_days'],
                'unpaid_leave' => $attStats['unpaid_leave_days'],
                'abs_days' => $attStats['absent_days'],
                'lop_days' => $attStats['lop_days'],
                'lop_amt' => $lopAmount,
                'ot_amt' => $totalOvertimeAmount,
                'breakdown' => json_encode($proratedBreakdown),
            ]);
            $payrollId = (int)$db->lastInsertId();
        }

        // Link consumed overtime & adjustments to this payroll
        foreach ($consumedOtIds as $cOt) {
            $db->prepare("UPDATE overtime_requests SET payroll_id = ?, calculated_amount = ?, updated_at = NOW() WHERE id = ?")
                ->execute([$payrollId, $cOt['amount'], $cOt['id']]);
        }
        foreach ($consumedCarryIds as $cCarry) {
            $db->prepare("UPDATE overtime_requests SET adjustment_payroll_id = ?, calculated_amount = ?, updated_at = NOW() WHERE id = ?")
                ->execute([$payrollId, $cCarry['amount'], $cCarry['id']]);
        }
        foreach ($consumedAdjIds as $cAdj) {
            $db->prepare("UPDATE payroll_adjustments SET target_payroll_id = ?, amount = ?, updated_at = NOW() WHERE id = ?")
                ->execute([$payrollId, $cAdj['amount'], $cAdj['id']]);
        }
        
        $db->commit();
        $resp = ['message' => 'Payroll generated successfully', 'id' => $payrollId];
        if ($otWarning !== null) {
            $resp['warning'] = $otWarning;
        }
        echo json_encode($resp);
    } catch (\PDOException $e) {
        if ($db->inTransaction()) {
            $db->rollBack();
        }
        if ($e->getCode() === '23000' || strpos($e->getMessage(), '1062') !== false || strpos($e->getMessage(), 'Duplicate entry') !== false) {
            http_response_code(409);
            echo json_encode(['message' => "Payroll for {$month}/{$year} already exists."]);
            return;
        }
        http_response_code(422);
        echo json_encode(['message' => $e->getMessage()]);
    } catch (\Exception $e) {
        if ($db->inTransaction()) {
            $db->rollBack();
        }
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

Router::post('/api/payrolls/{id}/finalize', function($id) {
    $caller = Auth::user();
    requirePayrollOrgAdminOrFail($caller);
    $userId = (int)($caller['user_id'] ?? $caller['id'] ?? 0);
    $db = Database::getConnection();

    $existStmt = $db->prepare("SELECT id, status, approved_by, approved_at FROM payrolls WHERE id = ?");
    $existStmt->execute([(int)$id]);
    $existing = $existStmt->fetch(PDO::FETCH_ASSOC);
    if (!$existing) {
        http_response_code(404);
        echo json_encode(['message' => 'Payroll not found']);
        return;
    }

    if ($existing['status'] !== 'Approved') {
        $stmt = $db->prepare("UPDATE payrolls SET status = 'Approved', approved_by = COALESCE(approved_by, ?), approved_at = COALESCE(approved_at, NOW()), updated_at = NOW() WHERE id = ?");
        $stmt->execute([$userId, (int)$id]);
    }

    $fetchStmt = $db->prepare("
        SELECT p.*, e.first_name, e.last_name, e.employee_code, u.email,
               (SELECT id FROM payslips WHERE payroll_id = p.id LIMIT 1) as payslip_id
        FROM payrolls p
        JOIN employees e ON p.employee_id = e.id
        LEFT JOIN users u ON e.user_id = u.id
        WHERE p.id = ?
    ");
    $fetchStmt->execute([(int)$id]);
    $p = $fetchStmt->fetch(PDO::FETCH_ASSOC);
    $p['employee'] = [
        'first_name' => $p['first_name'],
        'last_name' => $p['last_name'],
        'email' => $p['email']
    ];
    $p['payslip'] = $p['payslip_id'] ? ['id' => $p['payslip_id']] : null;
    $p['finalized'] = true;

    echo json_encode(['message' => 'Payroll finalized successfully', 'finalized' => true, 'data' => $p]);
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
               p.total_working_minutes, p.total_overtime_minutes,
               p.calendar_days, p.payable_days, p.paid_leave_days, p.unpaid_leave_days, p.absent_days, p.lop_days, p.lop_amount, p.overtime_amount,
               p.component_breakdown,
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
    
    $components = null;
    if (!empty($row['component_breakdown'])) {
        $decoded = json_decode((string)$row['component_breakdown'], true);
        if (is_array($decoded)) {
            $components = $decoded;
        }
    }

    if ($components === null) {
        // Backward-compatible fallback for legacy payroll records generated before component_breakdown snapshots
        $compStmt = $db->prepare("
            SELECT sc.name, sc.type, sc.calculation_type, sc.percentage_basis, sc.amount
            FROM salary_components sc
            JOIN salary_structures ss ON sc.salary_structure_id = ss.id
            WHERE ss.employee_id = (SELECT employee_id FROM payrolls WHERE id = ?)
              AND ss.status = 'Active'
            ORDER BY sc.id ASC
        ");
        $compStmt->execute([$row['payroll_id']]);
        $legacyRows = $compStmt->fetchAll(PDO::FETCH_ASSOC);
        $components = calculateSalaryStructureBreakdown($legacyRows)['breakdown'];
    }
    
    $payslip = [
        'payslip_number' => $row['payslip_number'],
        'payroll' => [
            'month' => $row['month'],
            'year' => $row['year'],
            'basic_salary' => $row['basic_salary'],
            'gross_earnings' => $row['gross_earnings'],
            'total_deductions' => $row['total_deductions'],
            'net_salary' => $row['net_salary'],
            'total_working_minutes' => (int)($row['total_working_minutes'] ?? 0),
            'total_overtime_minutes' => (int)($row['total_overtime_minutes'] ?? 0),
            'calendar_days' => $row['calendar_days'] !== null ? (int)$row['calendar_days'] : null,
            'payable_days' => $row['payable_days'] !== null ? (float)$row['payable_days'] : null,
            'paid_leave_days' => $row['paid_leave_days'] !== null ? (float)$row['paid_leave_days'] : null,
            'unpaid_leave_days' => $row['unpaid_leave_days'] !== null ? (float)$row['unpaid_leave_days'] : null,
            'absent_days' => $row['absent_days'] !== null ? (float)$row['absent_days'] : null,
            'lop_days' => $row['lop_days'] !== null ? (float)$row['lop_days'] : null,
            'lop_amount' => $row['lop_amount'] !== null ? (float)$row['lop_amount'] : null,
            'overtime_amount' => $row['overtime_amount'] !== null ? (float)$row['overtime_amount'] : 0.0,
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
    
    $stmt = $db->prepare("SELECT id, employee_id, total_deductions, lop_amount, component_breakdown FROM payrolls WHERE $whereSql");
    $stmt->execute($params);
    $payrollRows = $stmt->fetchAll(PDO::FETCH_ASSOC);

    $pfTotal = 0.0;
    $esiTotal = 0.0;
    $ptTotal = 0.0;
    $tdsTotal = 0.0;
    $lopTotal = 0.0;
    $otherTotal = 0.0;
    $totalDeductions = 0.0;

    foreach ($payrollRows as $pr) {
        $rowTotalDed = (float)($pr['total_deductions'] ?? 0);
        $totalDeductions = round($totalDeductions + $rowTotalDed, 2);
        if (isset($pr['lop_amount']) && $pr['lop_amount'] !== null) {
            $lopTotal = round($lopTotal + (float)$pr['lop_amount'], 2);
        }

        $breakdown = null;
        if (!empty($pr['component_breakdown'])) {
            $decoded = json_decode((string)$pr['component_breakdown'], true);
            if (is_array($decoded)) {
                $breakdown = $decoded;
            }
        }

        if ($breakdown === null) {
            $compStmt = $db->prepare("
                SELECT sc.name, sc.type, sc.calculation_type, sc.percentage_basis, sc.amount
                FROM salary_components sc
                JOIN salary_structures ss ON sc.salary_structure_id = ss.id
                WHERE ss.employee_id = ? AND ss.status = 'Active'
                ORDER BY sc.id ASC
            ");
            $compStmt->execute([(int)$pr['employee_id']]);
            $legacyRows = $compStmt->fetchAll(PDO::FETCH_ASSOC);
            if (!empty($legacyRows)) {
                $breakdown = calculateSalaryStructureBreakdown($legacyRows)['breakdown'];
            }
        }

        if (!empty($breakdown)) {
            foreach ($breakdown as $comp) {
                $cType = (string)($comp['component_type'] ?? $comp['type'] ?? '');
                if ($cType !== 'Deduction') {
                    continue;
                }
                $cName = strtolower(trim((string)($comp['component_name'] ?? $comp['name'] ?? '')));
                $cAmt = round((float)($comp['amount'] ?? 0), 2);

                if (strpos($cName, 'provident fund') !== false || preg_match('/\bpf\b/', $cName)) {
                    $pfTotal = round($pfTotal + $cAmt, 2);
                } elseif (preg_match('/\besi\b/', $cName)) {
                    $esiTotal = round($esiTotal + $cAmt, 2);
                } elseif (strpos($cName, 'professional tax') !== false || $cName === 'pt') {
                    $ptTotal = round($ptTotal + $cAmt, 2);
                } elseif (strpos($cName, 'tax deducted') !== false || preg_match('/\btds\b/', $cName)) {
                    $tdsTotal = round($tdsTotal + $cAmt, 2);
                } elseif (strpos($cName, 'loss of pay') !== false || preg_match('/\blop\b/', $cName)) {
                    $lopTotal = round($lopTotal + $cAmt, 2);
                } else {
                    $otherTotal = round($otherTotal + $cAmt, 2);
                }
            }
        } elseif ($rowTotalDed > 0) {
            $otherTotal = round($otherTotal + $rowTotalDed, 2);
        }
    }

    echo json_encode([
        'PF_total' => $pfTotal,
        'ESI_total' => $esiTotal,
        'Professional_Tax_total' => $ptTotal,
        'TDS_total' => $tdsTotal,
        'other_deductions_total' => $otherTotal,
        'LOP_total' => $lopTotal,
        'total_deductions' => $totalDeductions,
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
if (!function_exists('validateAndNormalizeStatutoryRulePayload')) {
    /**
     * Validates and normalizes statutory payroll rule inputs.
     *
     * @return array{ok:bool, data?:array, message?:string}
     */
    function validateAndNormalizeStatutoryRulePayload(array $input): array {
        $ruleName = trim((string)($input['rule_name'] ?? ''));
        if ($ruleName === '') {
            return ['ok' => false, 'message' => 'Rule name is required.'];
        }

        $ruleType = (string)($input['rule_type'] ?? '');
        if (!in_array($ruleType, ['Percentage', 'Fixed', 'Slab'], true)) {
            return ['ok' => false, 'message' => 'Invalid rule_type. Must be Percentage, Fixed, or Slab.'];
        }

        $effectiveFrom = trim((string)($input['effective_from'] ?? ''));
        $dt = $effectiveFrom !== '' ? DateTimeImmutable::createFromFormat('!Y-m-d', $effectiveFrom) : false;
        if (!$dt || $dt->format('Y-m-d') !== $effectiveFrom) {
            return ['ok' => false, 'message' => 'Valid effective_from date (YYYY-MM-DD) is required.'];
        }

        $isActiveRaw = $input['is_active'] ?? true;
        $isActive = is_bool($isActiveRaw)
            ? ($isActiveRaw ? 1 : 0)
            : (filter_var($isActiveRaw, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE) ?? true ? 1 : 0);

        $baseComponent = null;
        $percentage = null;
        $fixedAmount = null;
        $slabsJson = null;

        if ($ruleType === 'Percentage') {
            $rawPct = $input['percentage'] ?? null;
            if ($rawPct === null || trim((string)$rawPct) === '' || !is_numeric($rawPct)) {
                return ['ok' => false, 'message' => 'Valid numeric percentage is required for Percentage rules.'];
            }
            $pctVal = round((float)$rawPct, 2);
            if ($pctVal < 0 || $pctVal > 100) {
                return ['ok' => false, 'message' => 'Percentage must be between 0 and 100.'];
            }
            $percentage = $pctVal;
            $baseStr = trim((string)($input['base_component'] ?? ''));
            $baseComponent = $baseStr !== '' ? $baseStr : 'Basic Salary';
        } elseif ($ruleType === 'Fixed') {
            $rawFixed = $input['fixed_amount'] ?? null;
            if ($rawFixed === null || trim((string)$rawFixed) === '' || !is_numeric($rawFixed)) {
                return ['ok' => false, 'message' => 'Valid numeric fixed_amount is required for Fixed rules.'];
            }
            $fixedVal = round((float)$rawFixed, 2);
            if ($fixedVal < 0) {
                return ['ok' => false, 'message' => 'Fixed amount cannot be negative.'];
            }
            $fixedAmount = $fixedVal;
        } elseif ($ruleType === 'Slab') {
            $rawSlabs = $input['slabs'] ?? null;
            if (!is_array($rawSlabs) || empty($rawSlabs)) {
                return ['ok' => false, 'message' => 'At least one slab is required for Slab rules.'];
            }
            $cleanSlabs = [];
            foreach ($rawSlabs as $slab) {
                if (!is_array($slab) || !isset($slab['min']) || $slab['min'] === '' || !is_numeric($slab['min'])
                    || !isset($slab['amount']) || $slab['amount'] === '' || !is_numeric($slab['amount'])) {
                    return ['ok' => false, 'message' => 'Each slab must include valid numeric min and amount values.'];
                }
                $minVal = round((float)$slab['min'], 2);
                $amtVal = round((float)$slab['amount'], 2);
                $maxRaw = $slab['max'] ?? null;
                $maxVal = ($maxRaw === null || trim((string)$maxRaw) === '') ? null : (is_numeric($maxRaw) ? round((float)$maxRaw, 2) : false);
                if ($maxVal === false || $minVal < 0 || $amtVal < 0 || ($maxVal !== null && $maxVal < $minVal)) {
                    return ['ok' => false, 'message' => 'Invalid slab range or negative slab values.'];
                }
                $cleanSlabs[] = [
                    'min' => $minVal,
                    'max' => $maxVal,
                    'amount' => $amtVal,
                ];
            }
            $slabsJson = json_encode($cleanSlabs);
        }

        return [
            'ok' => true,
            'data' => [
                'rule_name' => $ruleName,
                'rule_type' => $ruleType,
                'base_component' => $baseComponent,
                'percentage' => $percentage,
                'fixed_amount' => $fixedAmount,
                'slabs' => $slabsJson,
                'effective_from' => $effectiveFrom,
                'is_active' => $isActive,
            ],
        ];
    }
}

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
    $check = validateAndNormalizeStatutoryRulePayload(is_array($input) ? $input : []);
    if (!$check['ok']) {
        http_response_code(422);
        echo json_encode(['message' => $check['message']]);
        return;
    }
    $d = $check['data'];

    $db = Database::getConnection();
    try {
        $stmt = $db->prepare("INSERT INTO statutory_payroll_rules (rule_name, rule_type, base_component, percentage, fixed_amount, slabs, effective_from, is_active, created_at, updated_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, NOW(), NOW())");
        $stmt->execute([
            $d['rule_name'],
            $d['rule_type'],
            $d['base_component'],
            $d['percentage'],
            $d['fixed_amount'],
            $d['slabs'],
            $d['effective_from'],
            $d['is_active'],
        ]);
        $newId = (int)$db->lastInsertId();
        $fetch = $db->prepare("SELECT * FROM statutory_payroll_rules WHERE id = ?");
        $fetch->execute([$newId]);
        $saved = $fetch->fetch(PDO::FETCH_ASSOC) ?: null;
        if ($saved) {
            $saved['slabs'] = !empty($saved['slabs']) ? json_decode($saved['slabs'], true) : [];
        }
        echo json_encode(['message' => 'Created', 'id' => $newId, 'data' => $saved]);
    } catch (\Throwable $e) {
        http_response_code(500);
        echo json_encode(['message' => 'Failed to create statutory rule.']);
    }
});

Router::put('/api/payroll/statutory-rules/{id}', function($id) {
    $caller = Auth::user();
    requirePayrollOrgAdminOrFail($caller);
    global $input;
    $ruleId = (int)$id;
    $db = Database::getConnection();

    $existStmt = $db->prepare("SELECT id FROM statutory_payroll_rules WHERE id = ?");
    $existStmt->execute([$ruleId]);
    if (!$existStmt->fetchColumn()) {
        http_response_code(404);
        echo json_encode(['message' => 'Statutory rule not found.']);
        return;
    }

    $check = validateAndNormalizeStatutoryRulePayload(is_array($input) ? $input : []);
    if (!$check['ok']) {
        http_response_code(422);
        echo json_encode(['message' => $check['message']]);
        return;
    }
    $d = $check['data'];

    try {
        $stmt = $db->prepare("UPDATE statutory_payroll_rules SET rule_name=?, rule_type=?, base_component=?, percentage=?, fixed_amount=?, slabs=?, effective_from=?, is_active=?, updated_at=NOW() WHERE id=?");
        $stmt->execute([
            $d['rule_name'],
            $d['rule_type'],
            $d['base_component'],
            $d['percentage'],
            $d['fixed_amount'],
            $d['slabs'],
            $d['effective_from'],
            $d['is_active'],
            $ruleId,
        ]);
        $fetch = $db->prepare("SELECT * FROM statutory_payroll_rules WHERE id = ?");
        $fetch->execute([$ruleId]);
        $saved = $fetch->fetch(PDO::FETCH_ASSOC) ?: null;
        if ($saved) {
            $saved['slabs'] = !empty($saved['slabs']) ? json_decode($saved['slabs'], true) : [];
        }
        echo json_encode(['message' => 'Updated', 'data' => $saved]);
    } catch (\Throwable $e) {
        http_response_code(500);
        echo json_encode(['message' => 'Failed to update statutory rule.']);
    }
});

Router::patch('/api/payroll/statutory-rules/{id}/activate', function($id) {
    $caller = Auth::user();
    requirePayrollOrgAdminOrFail($caller);
    $ruleId = (int)$id;
    $db = Database::getConnection();

    $existStmt = $db->prepare("SELECT id FROM statutory_payroll_rules WHERE id = ?");
    $existStmt->execute([$ruleId]);
    if (!$existStmt->fetchColumn()) {
        http_response_code(404);
        echo json_encode(['message' => 'Statutory rule not found.']);
        return;
    }

    try {
        $db->prepare("UPDATE statutory_payroll_rules SET is_active = 1, updated_at = NOW() WHERE id = ?")->execute([$ruleId]);
        echo json_encode(['message' => 'Activated', 'is_active' => 1]);
    } catch (\Throwable $e) {
        http_response_code(500);
        echo json_encode(['message' => 'Failed to activate statutory rule.']);
    }
});

Router::patch('/api/payroll/statutory-rules/{id}/deactivate', function($id) {
    $caller = Auth::user();
    requirePayrollOrgAdminOrFail($caller);
    $ruleId = (int)$id;
    $db = Database::getConnection();

    $existStmt = $db->prepare("SELECT id FROM statutory_payroll_rules WHERE id = ?");
    $existStmt->execute([$ruleId]);
    if (!$existStmt->fetchColumn()) {
        http_response_code(404);
        echo json_encode(['message' => 'Statutory rule not found.']);
        return;
    }

    try {
        $db->prepare("UPDATE statutory_payroll_rules SET is_active = 0, updated_at = NOW() WHERE id = ?")->execute([$ruleId]);
        echo json_encode(['message' => 'Deactivated', 'is_active' => 0]);
    } catch (\Throwable $e) {
        http_response_code(500);
        echo json_encode(['message' => 'Failed to deactivate statutory rule.']);
    }
});

Router::delete('/api/payroll/statutory-rules/{id}', function($id) {
    $caller = Auth::user();
    requirePayrollOrgAdminOrFail($caller);
    $db = Database::getConnection();
    $db->prepare("DELETE FROM statutory_payroll_rules WHERE id = ?")->execute([$id]);
    echo json_encode(['message' => 'Deleted']);
});
