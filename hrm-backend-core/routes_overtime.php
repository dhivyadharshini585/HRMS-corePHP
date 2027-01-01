<?php
// routes_overtime.php - Phase C: Overtime Management, Approval Workflow & Payroll Integration

if (!function_exists('getCompanyPayrollSettings')) {
    function getCompanyPayrollSettings(PDO $db): ?array {
        try {
            $row = $db->query("SELECT * FROM company_payroll_settings WHERE company_key = 'default' LIMIT 1")->fetch(PDO::FETCH_ASSOC);
            return $row ?: null;
        } catch (\Throwable $e) {
            return null;
        }
    }
}

if (!function_exists('resolveEffectiveShiftAndDayType')) {
    function resolveEffectiveShiftAndDayType(PDO $db, int $empId, string $date): array {
        $empStmt = $db->prepare("SELECT shift_id FROM employees WHERE id = ? LIMIT 1");
        $empStmt->execute([$empId]);
        $empShiftId = $empStmt->fetchColumn();
        $effectiveShiftId = $empShiftId ? (int)$empShiftId : null;

        try {
            $rotStmt = $db->prepare("
                SELECT shift_id
                FROM employee_shift_rotations
                WHERE employee_id = ?
                  AND status = 'Active'
                  AND start_date <= ?
                  AND (end_date IS NULL OR end_date >= ?)
                ORDER BY start_date DESC, id DESC
                LIMIT 1
            ");
            $rotStmt->execute([$empId, $date, $date]);
            $rotShiftId = $rotStmt->fetchColumn();
            if ($rotShiftId) {
                $effectiveShiftId = (int)$rotShiftId;
            }
        } catch (\Throwable $e) {}

        $shiftRow = null;
        $shiftsMap = [];
        if ($effectiveShiftId) {
            $shStmt = $db->prepare("SELECT id, start_time, end_time, weekly_off_days, absent_cutoff_time, overtime_enabled, overtime_threshold_minutes FROM shifts WHERE id = ? LIMIT 1");
            $shStmt->execute([$effectiveShiftId]);
            $shiftRow = $shStmt->fetch(PDO::FETCH_ASSOC) ?: null;
            if ($shiftRow) {
                $shWo = !empty($shiftRow['weekly_off_days']) ? json_decode((string)$shiftRow['weekly_off_days'], true) : null;
                $shiftsMap[$effectiveShiftId] = [
                    'weekly_off_days' => is_array($shWo) ? $shWo : null,
                    'absent_cutoff_time' => $shiftRow['absent_cutoff_time'] ?? null,
                ];
            }
        }

        $companyWeeklyOffs = null;
        try {
            $cs = $db->query("SELECT weekly_off_days FROM company_attendance_settings LIMIT 1")->fetchColumn();
            if ($cs) {
                $decoded = json_decode((string)$cs, true);
                if (is_array($decoded)) {
                    $companyWeeklyOffs = $decoded;
                }
            }
        } catch (\Throwable $e) {}

        $exceptionsMap = [];
        try {
            $ex = $db->prepare("SELECT weekly_off_days FROM employee_weekly_off_exceptions WHERE employee_id = ? LIMIT 1");
            $ex->execute([$empId]);
            $exVal = $ex->fetchColumn();
            if ($exVal) {
                $decodedEx = json_decode((string)$exVal, true);
                if (is_array($decodedEx)) {
                    $exceptionsMap[$empId] = $decodedEx;
                }
            }
        } catch (\Throwable $e) {}

        $dayName = (new DateTimeImmutable($date))->format('l');
        $weeklyInfo = function_exists('resolveEffectiveWeeklyOff')
            ? resolveEffectiveWeeklyOff($empId, $effectiveShiftId, $exceptionsMap, $shiftsMap, $companyWeeklyOffs)
            : ['days' => [], 'source' => 'unconfigured'];
        $isWeeklyOff = is_array($weeklyInfo['days']) && in_array($dayName, $weeklyInfo['days'], true);

        $hStmt = $db->prepare("SELECT id FROM holidays WHERE is_active = 1 AND holiday_date = ? LIMIT 1");
        $hStmt->execute([$date]);
        $isHoliday = (bool)$hStmt->fetchColumn();

        $dayType = $isHoliday ? 'Holiday' : ($isWeeklyOff ? 'Weekly Off' : 'Normal');

        $shiftWorkingMinutes = 0;
        if ($shiftRow && !empty($shiftRow['start_time']) && !empty($shiftRow['end_time'])) {
            $sMin = (int)substr((string)$shiftRow['start_time'], 0, 2) * 60 + (int)substr((string)$shiftRow['start_time'], 3, 2);
            $eMin = (int)substr((string)$shiftRow['end_time'], 0, 2) * 60 + (int)substr((string)$shiftRow['end_time'], 3, 2);
            if ($eMin <= $sMin) {
                $eMin += 24 * 60;
            }
            $shiftWorkingMinutes = max(0, $eMin - $sMin);
        }

        return [
            'shift_id' => $effectiveShiftId,
            'overtime_enabled' => $shiftRow ? !empty($shiftRow['overtime_enabled']) : false,
            'overtime_threshold_minutes' => $shiftRow ? (int)($shiftRow['overtime_threshold_minutes'] ?? 0) : 0,
            'shift_working_minutes' => $shiftWorkingMinutes,
            'day_type' => $dayType,
        ];
    }
}

if (!function_exists('calculateEligibleOvertimeMinutes')) {
    function calculateEligibleOvertimeMinutes(PDO $db, int $empId, string $date, int $actualWorkingMinutes, ?array $settings = null): array {
        $info = resolveEffectiveShiftAndDayType($db, $empId, $date);
        if (!$info['overtime_enabled'] || $actualWorkingMinutes <= 0) {
            return [
                'eligible' => false,
                'minutes' => 0,
                'day_type' => $info['day_type'],
                'shift_id' => $info['shift_id'],
                'reason' => !$info['overtime_enabled'] ? 'Overtime is not enabled for the effective shift.' : 'No working minutes recorded.',
            ];
        }

        $threshold = max(0, (int)$info['overtime_threshold_minutes']);
        if ($info['day_type'] === 'Normal') {
            $scheduledMinutes = $info['shift_working_minutes'];
            if ($settings && ($settings['daily_working_hours_method'] ?? '') === 'company' && !empty($settings['standard_daily_working_hours'])) {
                $scheduledMinutes = (int)round((float)$settings['standard_daily_working_hours'] * 60);
            }
            if ($scheduledMinutes <= 0) {
                return [
                    'eligible' => false,
                    'minutes' => 0,
                    'day_type' => $info['day_type'],
                    'shift_id' => $info['shift_id'],
                    'reason' => 'Scheduled daily working hours are not configured.',
                ];
            }
            $rawOt = $actualWorkingMinutes - $scheduledMinutes;
            if ($rawOt <= 0 || $rawOt < $threshold) {
                return [
                    'eligible' => false,
                    'minutes' => 0,
                    'day_type' => $info['day_type'],
                    'shift_id' => $info['shift_id'],
                    'reason' => 'Worked overtime minutes do not meet the shift overtime threshold.',
                ];
            }
            return [
                'eligible' => true,
                'minutes' => $rawOt,
                'day_type' => $info['day_type'],
                'shift_id' => $info['shift_id'],
                'scheduled_minutes' => $scheduledMinutes,
            ];
        }

        // Weekly Off or Holiday: threshold is an eligibility gate, not subtracted
        if ($actualWorkingMinutes < $threshold) {
            return [
                'eligible' => false,
                'minutes' => 0,
                'day_type' => $info['day_type'],
                'shift_id' => $info['shift_id'],
                'reason' => 'Worked minutes do not meet the minimum threshold for weekly-off/holiday overtime.',
            ];
        }

        return [
            'eligible' => true,
            'minutes' => $actualWorkingMinutes,
            'day_type' => $info['day_type'],
            'shift_id' => $info['shift_id'],
            'scheduled_minutes' => $info['shift_working_minutes'],
        ];
    }
}

if (!function_exists('computeOvertimeApprovalDeadline')) {
    function computeOvertimeApprovalDeadline(PDO $db, int $empId, string $startDate, int $durationDays, string $unit): string {
        $dt = new DateTimeImmutable($startDate);
        if ($durationDays <= 0) {
            return $dt->format('Y-m-d 23:59:59');
        }
        if ($unit === 'calendar') {
            return $dt->modify("+{$durationDays} days")->format('Y-m-d 23:59:59');
        }
        $added = 0;
        $cursor = $dt;
        $maxIterations = max(365, $durationDays * 14);
        $iter = 0;
        while ($added < $durationDays && $iter < $maxIterations) {
            $iter++;
            $cursor = $cursor->modify('+1 day');
            $d = $cursor->format('Y-m-d');
            $info = resolveEffectiveShiftAndDayType($db, $empId, $d);
            if ($info['day_type'] === 'Normal') {
                $added++;
            }
        }
        if ($added < $durationDays) {
            return $dt->modify("+{$durationDays} days")->format('Y-m-d 23:59:59');
        }
        return $cursor->format('Y-m-d 23:59:59');
    }
}

if (!function_exists('calculateOvertimeAmountFromSettings')) {
    function calculateOvertimeAmountFromSettings(
        int $minutes,
        string $dayType,
        array $settings,
        float $monthlyBasic,
        float $monthlyGross,
        int $calendarDays,
        int $shiftWorkingMinutes = 0
    ): ?float {
        if ($minutes <= 0 || $calendarDays <= 0) {
            return 0.0;
        }
        $basis = ($settings['hourly_salary_basis'] ?? '') === 'Gross' ? $monthlyGross : $monthlyBasic;
        if ($basis <= 0) {
            return null;
        }
        $dailyHours = (($settings['daily_working_hours_method'] ?? 'shift') === 'company' && !empty($settings['standard_daily_working_hours']))
            ? (float)$settings['standard_daily_working_hours']
            : ($shiftWorkingMinutes > 0 ? ($shiftWorkingMinutes / 60.0) : (float)($settings['standard_daily_working_hours'] ?? 0));
        if ($dailyHours <= 0) {
            return null;
        }
        $hourlyRate = $basis / ($calendarDays * $dailyHours);
        $multiplier = (float)($settings['normal_ot_multiplier'] ?? 0);
        if ($dayType === 'Weekly Off') {
            $multiplier = (float)($settings['weekly_off_ot_multiplier'] ?? 0);
        } elseif ($dayType === 'Holiday') {
            $multiplier = (float)($settings['holiday_ot_multiplier'] ?? 0);
        }
        if ($multiplier <= 0) {
            return null;
        }
        return round(($minutes / 60.0) * $hourlyRate * $multiplier, 2);
    }
}

// ==========================================
// OVERTIME SETTINGS (PAYROLL ADMIN / SUPER ADMIN)
// ==========================================
Router::get('/api/payroll/overtime-settings', function() {
    $caller = Auth::user();
    requirePayrollOrgAdminOrFail($caller);
    $db = Database::getConnection();
    $settings = getCompanyPayrollSettings($db);
    echo json_encode(['configured' => $settings !== null, 'data' => $settings]);
});

Router::put('/api/payroll/overtime-settings', function() {
    $caller = Auth::user();
    requirePayrollOrgAdminOrFail($caller);
    $userId = (int)($caller['user_id'] ?? $caller['id'] ?? 0);
    global $input;
    $data = is_array($input) ? $input : [];

    $method = (string)($data['daily_working_hours_method'] ?? '');
    if (!in_array($method, ['shift', 'company'], true)) {
        http_response_code(422);
        echo json_encode(['message' => 'daily_working_hours_method must be shift or company.']);
        return;
    }
    $stdHours = null;
    if ($method === 'company') {
        if (!isset($data['standard_daily_working_hours']) || !is_numeric($data['standard_daily_working_hours']) || (float)$data['standard_daily_working_hours'] <= 0 || (float)$data['standard_daily_working_hours'] > 24) {
            http_response_code(422);
            echo json_encode(['message' => 'Valid standard_daily_working_hours (0 < h <= 24) is required when using company-wide hours.']);
            return;
        }
        $stdHours = round((float)$data['standard_daily_working_hours'], 2);
    } elseif (isset($data['standard_daily_working_hours']) && $data['standard_daily_working_hours'] !== '' && $data['standard_daily_working_hours'] !== null) {
        $stdHours = round((float)$data['standard_daily_working_hours'], 2);
    }

    $basis = (string)($data['hourly_salary_basis'] ?? '');
    if (!in_array($basis, ['Basic', 'Gross'], true)) {
        http_response_code(422);
        echo json_encode(['message' => 'hourly_salary_basis must be Basic or Gross.']);
        return;
    }

    foreach (['normal_ot_multiplier', 'weekly_off_ot_multiplier', 'holiday_ot_multiplier'] as $mField) {
        if (!isset($data[$mField]) || !is_numeric($data[$mField]) || (float)$data[$mField] <= 0) {
            http_response_code(422);
            echo json_encode(['message' => "{$mField} must be greater than 0."]);
            return;
        }
    }

    $cutoffDay = filter_var($data['overtime_cutoff_day'] ?? null, FILTER_VALIDATE_INT);
    $deadlineDays = filter_var($data['ot_approval_deadline_days'] ?? null, FILTER_VALIDATE_INT);
    $deadlineUnit = (string)($data['ot_deadline_unit'] ?? '');
    $corrDays = filter_var($data['post_payroll_correction_days'] ?? 7, FILTER_VALIDATE_INT);

    if ($cutoffDay === false || $cutoffDay < 1 || $cutoffDay > 31) {
        http_response_code(422);
        echo json_encode(['message' => 'overtime_cutoff_day must be between 1 and 31.']);
        return;
    }
    if ($deadlineDays === false || $deadlineDays < 1) {
        http_response_code(422);
        echo json_encode(['message' => 'ot_approval_deadline_days must be at least 1.']);
        return;
    }
    if (!in_array($deadlineUnit, ['calendar', 'working'], true)) {
        http_response_code(422);
        echo json_encode(['message' => 'ot_deadline_unit must be calendar or working.']);
        return;
    }
    if ($corrDays === false || $corrDays < 0) {
        http_response_code(422);
        echo json_encode(['message' => 'post_payroll_correction_days must be 0 or greater.']);
        return;
    }

    $db = Database::getConnection();
    $stmt = $db->prepare("
        INSERT INTO company_payroll_settings (
            company_key, daily_working_hours_method, standard_daily_working_hours, hourly_salary_basis,
            normal_ot_multiplier, weekly_off_ot_multiplier, holiday_ot_multiplier,
            overtime_cutoff_day, ot_approval_deadline_days, ot_deadline_unit, post_payroll_correction_days,
            updated_by, created_at, updated_at
        ) VALUES (
            'default', ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, NOW(), NOW()
        )
        ON DUPLICATE KEY UPDATE
            daily_working_hours_method = VALUES(daily_working_hours_method),
            standard_daily_working_hours = VALUES(standard_daily_working_hours),
            hourly_salary_basis = VALUES(hourly_salary_basis),
            normal_ot_multiplier = VALUES(normal_ot_multiplier),
            weekly_off_ot_multiplier = VALUES(weekly_off_ot_multiplier),
            holiday_ot_multiplier = VALUES(holiday_ot_multiplier),
            overtime_cutoff_day = VALUES(overtime_cutoff_day),
            ot_approval_deadline_days = VALUES(ot_approval_deadline_days),
            ot_deadline_unit = VALUES(ot_deadline_unit),
            post_payroll_correction_days = VALUES(post_payroll_correction_days),
            updated_by = VALUES(updated_by),
            updated_at = NOW()
    ");
    $stmt->execute([
        $method,
        $stdHours,
        $basis,
        round((float)$data['normal_ot_multiplier'], 2),
        round((float)$data['weekly_off_ot_multiplier'], 2),
        round((float)$data['holiday_ot_multiplier'], 2),
        $cutoffDay,
        $deadlineDays,
        $deadlineUnit,
        $corrDays,
        $userId,
    ]);

    echo json_encode(['message' => 'Overtime settings saved.', 'configured' => true, 'data' => getCompanyPayrollSettings($db)]);
});

// ==========================================
// OVERTIME SUBMISSIONS, APPROVALS & CORRECTIONS
// ==========================================
Router::get('/api/overtime/eligible-days', function() {
    $caller = Auth::user();
    $db = Database::getConnection();
    $userId = (int)($caller['user_id'] ?? $caller['id'] ?? 0);
    $empId = !empty($caller['employee_id']) ? (int)$caller['employee_id'] : (function_exists('getLoggedInEmployeeId') ? (int)getLoggedInEmployeeId($userId, $db) : 0);
    if ($empId <= 0) {
        echo json_encode(['data' => []]);
        return;
    }

    try {
        $settings = getCompanyPayrollSettings($db);
        $stmt = $db->prepare("
            SELECT a.id AS attendance_id, a.attendance_date, a.working_minutes, a.check_in, a.check_out,
                   ot.id AS existing_overtime_id, ot.status AS existing_status
            FROM attendances a
            LEFT JOIN overtime_requests ot ON ot.employee_id = a.employee_id AND ot.overtime_date = a.attendance_date
            WHERE a.employee_id = ?
              AND a.working_minutes > 0
              AND a.check_out IS NOT NULL
              AND (a.status IS NULL OR a.status NOT IN ('Invalid', 'Absent'))
            ORDER BY a.attendance_date DESC
            LIMIT 60
        ");
        $stmt->execute([$empId]);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

        $eligible = [];
        foreach ($rows as $r) {
            $calc = calculateEligibleOvertimeMinutes($db, $empId, (string)$r['attendance_date'], (int)$r['working_minutes'], $settings);
            if ($calc['eligible']) {
                $eligible[] = [
                    'attendance_id' => (int)$r['attendance_id'],
                    'overtime_date' => $r['attendance_date'],
                    'working_minutes' => (int)$r['working_minutes'],
                    'eligible_minutes' => (int)$calc['minutes'],
                    'day_type' => $calc['day_type'],
                    'existing_overtime_id' => $r['existing_overtime_id'] ? (int)$r['existing_overtime_id'] : null,
                    'existing_status' => $r['existing_status'],
                ];
            }
        }

        echo json_encode(['data' => $eligible]);
    } catch (\Throwable $e) {
        http_response_code(503);
        echo json_encode(['message' => 'Overtime service is unavailable. Please ensure overtime database migrations are applied.']);
    }
});

Router::post('/api/overtime', function() {
    $caller = Auth::user();
    $db = Database::getConnection();
    $userId = (int)($caller['user_id'] ?? $caller['id'] ?? 0);
    $empId = !empty($caller['employee_id']) ? (int)$caller['employee_id'] : (function_exists('getLoggedInEmployeeId') ? (int)getLoggedInEmployeeId($userId, $db) : 0);
    if ($empId <= 0) {
        http_response_code(403);
        echo json_encode(['message' => 'Employee profile is required to submit overtime.']);
        return;
    }

    global $input;
    $data = is_array($input) ? $input : [];
    $otDate = trim((string)($data['overtime_date'] ?? ''));
    $explanation = trim((string)($data['employee_explanation'] ?? ''));
    if ($otDate === '' || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $otDate)) {
        http_response_code(422);
        echo json_encode(['message' => 'Valid overtime_date (YYYY-MM-DD) is required.']);
        return;
    }
    if ($explanation === '') {
        http_response_code(422);
        echo json_encode(['message' => 'employee_explanation is required.']);
        return;
    }

    // Check duplicate daily submission
    $dupStmt = $db->prepare("SELECT id FROM overtime_requests WHERE employee_id = ? AND overtime_date = ? LIMIT 1");
    $dupStmt->execute([$empId, $otDate]);
    if ($dupStmt->fetchColumn()) {
        http_response_code(409);
        echo json_encode(['message' => "An overtime request already exists for {$otDate}."]);
        return;
    }

    // Fetch trusted attendance record (never trust client-submitted minutes)
    $attStmt = $db->prepare("SELECT id, working_minutes, check_out, status FROM attendances WHERE employee_id = ? AND attendance_date = ? LIMIT 1");
    $attStmt->execute([$empId, $otDate]);
    $att = $attStmt->fetch(PDO::FETCH_ASSOC);
    if (!$att || empty($att['check_out']) || (int)$att['working_minutes'] <= 0 || in_array((string)($att['status'] ?? ''), ['Invalid', 'Absent'], true)) {
        http_response_code(422);
        echo json_encode(['message' => "No valid completed attendance record found for {$otDate}."]);
        return;
    }

    $settings = getCompanyPayrollSettings($db);
    $calc = calculateEligibleOvertimeMinutes($db, $empId, $otDate, (int)$att['working_minutes'], $settings);
    if (!$calc['eligible'] || (int)$calc['minutes'] <= 0) {
        http_response_code(422);
        echo json_encode(['message' => $calc['reason'] ?? 'Not eligible for overtime on this date.']);
        return;
    }

    if (!function_exists('resolveLeaveApprovalChain')) {
        http_response_code(500);
        echo json_encode(['message' => 'Approval hierarchy resolver is unavailable.']);
        return;
    }
    $chainRes = resolveLeaveApprovalChain($db, $empId);
    if (!$chainRes['ok'] || empty($chainRes['chain'])) {
        http_response_code(422);
        echo json_encode(['message' => $chainRes['error'] ?? 'Unable to resolve overtime approval hierarchy.']);
        return;
    }
    $firstApprover = $chainRes['chain'][0];
    $deadlineAt = ($settings && !empty($settings['ot_approval_deadline_days']))
        ? computeOvertimeApprovalDeadline($db, $empId, $otDate, (int)$settings['ot_approval_deadline_days'], (string)$settings['ot_deadline_unit'])
        : null;

    try {
        $ins = $db->prepare("
            INSERT INTO overtime_requests (
                employee_id, attendance_id, overtime_date, day_type, shift_id,
                calculated_minutes, original_calculated_minutes, status, current_approver_id,
                employee_explanation, deadline_at, created_at, updated_at
            ) VALUES (
                ?, ?, ?, ?, ?, ?, ?, 'Pending', ?, ?, ?, NOW(), NOW()
            )
        ");
        $ins->execute([
            $empId,
            (int)$att['id'],
            $otDate,
            $calc['day_type'],
            $calc['shift_id'],
            (int)$calc['minutes'],
            (int)$calc['minutes'],
            (int)$firstApprover['id'],
            $explanation,
            $deadlineAt,
        ]);
        $newId = (int)$db->lastInsertId();

        if (function_exists('createUserNotification') && !empty($firstApprover['user_id'])) {
            createUserNotification(
                $db,
                (int)$firstApprover['user_id'],
                'overtime_request_submitted',
                'New Overtime Request',
                "Overtime request for {$otDate} ({$calc['minutes']} mins) awaiting your approval.",
                '/overtime',
                ['overtime_request_id' => $newId]
            );
        }

        echo json_encode([
            'message' => 'Overtime request submitted successfully',
            'id' => $newId,
            'calculated_minutes' => (int)$calc['minutes'],
            'day_type' => $calc['day_type'],
            'status' => 'Pending',
        ]);
    } catch (\PDOException $e) {
        if ($e->getCode() === '23000' || strpos($e->getMessage(), '1062') !== false) {
            http_response_code(409);
            echo json_encode(['message' => "An overtime request already exists for {$otDate}."]);
            return;
        }
        http_response_code(500);
        echo json_encode(['message' => 'Failed to submit overtime request.']);
    }
});

Router::get('/api/overtime', function() {
    $caller = Auth::user();
    $db = Database::getConnection();
    $userId = (int)($caller['user_id'] ?? $caller['id'] ?? 0);
    $empId = !empty($caller['employee_id']) ? (int)$caller['employee_id'] : (function_exists('getLoggedInEmployeeId') ? (int)getLoggedInEmployeeId($userId, $db) : 0);

    $roles = $caller['roles'] ?? [];
    if (!empty($caller['role']) && !in_array($caller['role'], $roles, true)) {
        $roles[] = $caller['role'];
    }
    $isOrgAdmin = !empty(array_intersect($roles, ['Super Admin', 'Finance/Payroll Admin', 'Payroll Admin']));

    $where = "1=1";
    $params = [];
    if (!$isOrgAdmin) {
        if ($empId <= 0) {
            echo json_encode(['data' => []]);
            return;
        }
        $allowedEmpIds = [$empId];
        if (in_array('HR Admin', $roles, true) && function_exists('resolveHrAdminHierarchyScope')) {
            $scope = resolveHrAdminHierarchyScope($db, $caller);
            $allowedEmpIds = array_values(array_unique(array_merge($allowedEmpIds, $scope['team_ids'] ?? [])));
        } elseif (!empty(array_intersect($roles, ['Manager', 'HR Executive'])) && function_exists('getEmployeeDescendantIds')) {
            $desc = getEmployeeDescendantIds($db, $empId);
            $allowedEmpIds = array_values(array_unique(array_merge($allowedEmpIds, array_map('intval', $desc))));
        }

        $placeholders = [];
        foreach ($allowedEmpIds as $idx => $eid) {
            $key = "ot_eid_{$idx}";
            $placeholders[] = ":{$key}";
            $params[$key] = (int)$eid;
        }
        $params['ot_curr_app'] = $empId;
        $where = "(ot.employee_id IN (" . implode(',', $placeholders) . ") OR ot.current_approver_id = :ot_curr_app)";
    }

    $stmt = $db->prepare("
        SELECT ot.*, e.first_name, e.last_name, e.employee_code
        FROM overtime_requests ot
        JOIN employees e ON ot.employee_id = e.id
        WHERE {$where}
        ORDER BY ot.overtime_date DESC, ot.id DESC
    ");
    $stmt->execute($params);
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

    foreach ($rows as &$r) {
        $cStmt = $db->prepare("SELECT * FROM overtime_correction_requests WHERE overtime_request_id = ? ORDER BY id DESC");
        $cStmt->execute([(int)$r['id']]);
        $r['correction_requests'] = $cStmt->fetchAll(PDO::FETCH_ASSOC);
    }

    echo json_encode(['data' => $rows]);
});

Router::post('/api/overtime/{id}/approve', function($id) {
    $caller = Auth::user();
    $db = Database::getConnection();
    $userId = (int)($caller['user_id'] ?? $caller['id'] ?? 0);
    $callerEmpId = !empty($caller['employee_id']) ? (int)$caller['employee_id'] : (function_exists('getLoggedInEmployeeId') ? (int)getLoggedInEmployeeId($userId, $db) : 0);

    $db->beginTransaction();
    try {
        $stmt = $db->prepare("SELECT * FROM overtime_requests WHERE id = ? LIMIT 1 FOR UPDATE");
        $stmt->execute([(int)$id]);
        $ot = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$ot) {
            $db->rollBack();
            http_response_code(404);
            echo json_encode(['message' => 'Overtime request not found']);
            return;
        }
        if ((int)$ot['employee_id'] === $callerEmpId) {
            $db->rollBack();
            http_response_code(403);
            echo json_encode(['message' => 'Unauthorized: You cannot approve your own overtime request.']);
            return;
        }
        if (!in_array($ot['status'], ['Pending', 'Manager Approved'], true)) {
            $db->rollBack();
            http_response_code(400);
            echo json_encode(['message' => "Overtime request cannot be approved from status '{$ot['status']}'."]);
            return;
        }
        if ($callerEmpId <= 0 || (int)$ot['current_approver_id'] !== $callerEmpId) {
            $db->rollBack();
            http_response_code(403);
            echo json_encode(['message' => 'Unauthorized: You are not the current approver for this overtime request.']);
            return;
        }

        $chainRes = resolveLeaveApprovalChain($db, (int)$ot['employee_id']);
        if (!$chainRes['ok'] || empty($chainRes['chain'])) {
            $db->rollBack();
            http_response_code(422);
            echo json_encode(['message' => $chainRes['error'] ?? 'Approval chain error.']);
            return;
        }
        $chain = $chainRes['chain'];
        $currIdx = null;
        foreach ($chain as $idx => $node) {
            if ((int)$node['id'] === $callerEmpId) {
                $currIdx = $idx;
                break;
            }
        }
        if ($currIdx === null) {
            $db->rollBack();
            http_response_code(403);
            echo json_encode(['message' => 'Unauthorized: Approver is not in employee reporting chain.']);
            return;
        }

        $isFinalHrStage = !empty($chain[$currIdx]['is_hr_admin']) || ($currIdx === count($chain) - 1);
        if (!$isFinalHrStage) {
            $nextApprover = $chain[$currIdx + 1];
            $db->prepare("
                UPDATE overtime_requests
                SET status = 'Manager Approved',
                    current_approver_id = ?,
                    manager_approved_by = ?,
                    manager_approved_at = NOW(),
                    reminder_sent_at = NULL,
                    updated_at = NOW()
                WHERE id = ?
            ")->execute([(int)$nextApprover['id'], $userId, (int)$id]);
            $db->commit();

            if (function_exists('createUserNotification') && !empty($nextApprover['user_id'])) {
                createUserNotification(
                    $db,
                    (int)$nextApprover['user_id'],
                    'overtime_manager_approved',
                    'Overtime Pending HR Approval',
                    "Manager approved overtime for {$ot['overtime_date']} ({$ot['calculated_minutes']} mins). Awaiting final HR Admin approval.",
                    '/overtime',
                    ['overtime_request_id' => (int)$id]
                );
            }
            echo json_encode(['message' => 'Overtime approved and forwarded to HR Admin', 'status' => 'Manager Approved']);
            return;
        }

        $db->prepare("
            UPDATE overtime_requests
            SET status = 'Approved',
                current_approver_id = NULL,
                approved_by = ?,
                approved_at = NOW(),
                updated_at = NOW()
            WHERE id = ?
        ")->execute([$userId, (int)$id]);
        $db->commit();

        $empUidStmt = $db->prepare("SELECT user_id FROM employees WHERE id = ? LIMIT 1");
        $empUidStmt->execute([(int)$ot['employee_id']]);
        $empUid = (int)$empUidStmt->fetchColumn();
        if ($empUid > 0 && function_exists('createUserNotification')) {
            createUserNotification(
                $db,
                $empUid,
                'overtime_approved',
                'Overtime Request Approved',
                "Your overtime request for {$ot['overtime_date']} ({$ot['calculated_minutes']} mins) has been approved.",
                '/overtime',
                ['overtime_request_id' => (int)$id]
            );
        }

        echo json_encode(['message' => 'Overtime request approved', 'status' => 'Approved']);
    } catch (\Throwable $e) {
        if ($db->inTransaction()) {
            $db->rollBack();
        }
        http_response_code(500);
        echo json_encode(['message' => 'Failed to approve overtime request.']);
    }
});

Router::post('/api/overtime/{id}/reject', function($id) {
    $caller = Auth::user();
    $db = Database::getConnection();
    $userId = (int)($caller['user_id'] ?? $caller['id'] ?? 0);
    $callerEmpId = !empty($caller['employee_id']) ? (int)$caller['employee_id'] : (function_exists('getLoggedInEmployeeId') ? (int)getLoggedInEmployeeId($userId, $db) : 0);

    global $input;
    $reason = trim((string)($input['rejection_reason'] ?? ''));
    if ($reason === '') {
        http_response_code(422);
        echo json_encode(['message' => 'rejection_reason is required.']);
        return;
    }

    $stmt = $db->prepare("SELECT * FROM overtime_requests WHERE id = ? LIMIT 1");
    $stmt->execute([(int)$id]);
    $ot = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$ot) {
        http_response_code(404);
        echo json_encode(['message' => 'Overtime request not found']);
        return;
    }
    if (!in_array($ot['status'], ['Pending', 'Manager Approved'], true)) {
        http_response_code(400);
        echo json_encode(['message' => "Overtime request cannot be rejected from status '{$ot['status']}'."]);
        return;
    }
    if ($callerEmpId <= 0 || (int)$ot['current_approver_id'] !== $callerEmpId) {
        http_response_code(403);
        echo json_encode(['message' => 'Unauthorized: You are not the current approver for this overtime request.']);
        return;
    }

    $db->prepare("
        UPDATE overtime_requests
        SET status = 'Rejected',
            current_approver_id = NULL,
            rejected_by = ?,
            rejection_reason = ?,
            updated_at = NOW()
        WHERE id = ?
    ")->execute([$userId, $reason, (int)$id]);

    $empUidStmt = $db->prepare("SELECT user_id FROM employees WHERE id = ? LIMIT 1");
    $empUidStmt->execute([(int)$ot['employee_id']]);
    $empUid = (int)$empUidStmt->fetchColumn();
    if ($empUid > 0 && function_exists('createUserNotification')) {
        createUserNotification(
            $db,
            $empUid,
            'overtime_rejected',
            'Overtime Request Rejected',
            "Your overtime request for {$ot['overtime_date']} was rejected: {$reason}",
            '/overtime',
            ['overtime_request_id' => (int)$id]
        );
    }

    echo json_encode(['message' => 'Overtime request rejected', 'status' => 'Rejected']);
});

Router::post('/api/overtime/{id}/resubmit', function($id) {
    $caller = Auth::user();
    $db = Database::getConnection();
    $userId = (int)($caller['user_id'] ?? $caller['id'] ?? 0);
    $callerEmpId = !empty($caller['employee_id']) ? (int)$caller['employee_id'] : (function_exists('getLoggedInEmployeeId') ? (int)getLoggedInEmployeeId($userId, $db) : 0);

    global $input;
    $explanation = trim((string)($input['employee_explanation'] ?? ''));
    if ($explanation === '') {
        http_response_code(422);
        echo json_encode(['message' => 'employee_explanation is required for resubmission.']);
        return;
    }

    $db->beginTransaction();
    try {
        $stmt = $db->prepare("SELECT * FROM overtime_requests WHERE id = ? LIMIT 1 FOR UPDATE");
        $stmt->execute([(int)$id]);
        $ot = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$ot) {
            $db->rollBack();
            http_response_code(404);
            echo json_encode(['message' => 'Overtime request not found']);
            return;
        }
        if ((int)$ot['employee_id'] !== $callerEmpId) {
            $db->rollBack();
            http_response_code(403);
            echo json_encode(['message' => 'Unauthorized: You can only resubmit your own overtime request.']);
            return;
        }
        if ($ot['status'] !== 'Rejected') {
            $db->rollBack();
            http_response_code(400);
            echo json_encode(['message' => 'Only Rejected overtime requests can be resubmitted.']);
            return;
        }

        // Revalidate trusted attendance record & recalculate OT minutes
        $attStmt = $db->prepare("SELECT id, working_minutes, check_out, status FROM attendances WHERE employee_id = ? AND attendance_date = ? LIMIT 1");
        $attStmt->execute([$callerEmpId, (string)$ot['overtime_date']]);
        $att = $attStmt->fetch(PDO::FETCH_ASSOC);
        if (!$att || empty($att['check_out']) || (int)$att['working_minutes'] <= 0 || in_array((string)($att['status'] ?? ''), ['Invalid', 'Absent'], true)) {
            $db->rollBack();
            http_response_code(422);
            echo json_encode(['message' => "No valid completed attendance record found for {$ot['overtime_date']}."]);
            return;
        }

        $settings = getCompanyPayrollSettings($db);
        $calc = calculateEligibleOvertimeMinutes($db, $callerEmpId, (string)$ot['overtime_date'], (int)$att['working_minutes'], $settings);
        if (!$calc['eligible'] || (int)$calc['minutes'] <= 0) {
            $db->rollBack();
            http_response_code(422);
            echo json_encode(['message' => $calc['reason'] ?? 'Overtime request is no longer eligible for resubmission.']);
            return;
        }

        $chainRes = resolveLeaveApprovalChain($db, $callerEmpId);
        if (!$chainRes['ok'] || empty($chainRes['chain'])) {
            $db->rollBack();
            http_response_code(422);
            echo json_encode(['message' => $chainRes['error'] ?? 'Unable to resolve approval hierarchy.']);
            return;
        }
        $firstApprover = $chainRes['chain'][0];
        $newDeadline = ($settings && !empty($settings['ot_approval_deadline_days']))
            ? computeOvertimeApprovalDeadline($db, $callerEmpId, date('Y-m-d'), (int)$settings['ot_approval_deadline_days'], (string)$settings['ot_deadline_unit'])
            : null;

        $db->prepare("
            UPDATE overtime_requests
            SET status = 'Pending',
                current_approver_id = ?,
                calculated_minutes = ?,
                day_type = ?,
                employee_explanation = ?,
                resubmission_count = resubmission_count + 1,
                rejected_by = NULL,
                rejection_reason = NULL,
                manager_approved_by = NULL,
                manager_approved_at = NULL,
                approved_by = NULL,
                approved_at = NULL,
                reminder_sent_at = NULL,
                deadline_at = ?,
                updated_at = NOW()
            WHERE id = ?
        ")->execute([(int)$firstApprover['id'], (int)$calc['minutes'], (string)$calc['day_type'], $explanation, $newDeadline, (int)$id]);

        if (function_exists('logAudit')) {
            logAudit($db, $userId, 'overtime_resubmitted', 'overtime_request', (int)$id, [
                'old_minutes' => (int)$ot['calculated_minutes'],
                'new_minutes' => (int)$calc['minutes'],
                'previous_rejection_reason' => $ot['rejection_reason'] ?? null,
            ]);
        }
        $db->commit();

        if (function_exists('createUserNotification') && !empty($firstApprover['user_id'])) {
            createUserNotification(
                $db,
                (int)$firstApprover['user_id'],
                'overtime_resubmitted',
                'Overtime Request Resubmitted',
                "Overtime request for {$ot['overtime_date']} ({$calc['minutes']} mins) was resubmitted.",
                '/overtime',
                ['overtime_request_id' => (int)$id]
            );
        }

        echo json_encode(['message' => 'Overtime request resubmitted', 'status' => 'Pending', 'calculated_minutes' => (int)$calc['minutes']]);
    } catch (\Throwable $e) {
        if ($db->inTransaction()) {
            $db->rollBack();
        }
        http_response_code(500);
        echo json_encode(['message' => 'Failed to resubmit overtime request.']);
    }
});

Router::post('/api/overtime/{id}/corrections', function($id) {
    $caller = Auth::user();
    $db = Database::getConnection();
    $userId = (int)($caller['user_id'] ?? $caller['id'] ?? 0);
    $callerEmpId = !empty($caller['employee_id']) ? (int)$caller['employee_id'] : (function_exists('getLoggedInEmployeeId') ? (int)getLoggedInEmployeeId($userId, $db) : 0);

    global $input;
    $proposedMins = filter_var($input['proposed_minutes'] ?? null, FILTER_VALIDATE_INT);
    $reason = trim((string)($input['reason'] ?? ''));
    if ($proposedMins === false || $proposedMins < 0 || $proposedMins > 1440 || $reason === '') {
        http_response_code(422);
        echo json_encode(['message' => 'Valid proposed_minutes (0-1440) and reason are required.']);
        return;
    }

    $stmt = $db->prepare("SELECT * FROM overtime_requests WHERE id = ? LIMIT 1");
    $stmt->execute([(int)$id]);
    $ot = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$ot) {
        http_response_code(404);
        echo json_encode(['message' => 'Overtime request not found']);
        return;
    }
    if ((int)$ot['employee_id'] !== $callerEmpId) {
        http_response_code(403);
        echo json_encode(['message' => 'Unauthorized: You can only request corrections for your own overtime.']);
        return;
    }
    if ($ot['status'] !== 'Approved') {
        http_response_code(422);
        echo json_encode(['message' => 'Corrections can only be requested for Approved overtime requests.']);
        return;
    }

    // Prevent multiple active correction requests for the same overtime request
    $activeCorr = $db->prepare("SELECT id FROM overtime_correction_requests WHERE overtime_request_id = ? AND status = 'Pending' LIMIT 1");
    $activeCorr->execute([(int)$id]);
    if ($activeCorr->fetchColumn()) {
        http_response_code(409);
        echo json_encode(['message' => 'An active pending correction request already exists for this overtime request.']);
        return;
    }

    // Check post-payroll correction window if already paid
    if (!empty($ot['payroll_id'])) {
        $settings = getCompanyPayrollSettings($db);
        $windowDays = $settings ? (int)$settings['post_payroll_correction_days'] : 7;
        $pStmt = $db->prepare("SELECT created_at FROM payrolls WHERE id = ? LIMIT 1");
        $pStmt->execute([(int)$ot['payroll_id']]);
        $pCreated = $pStmt->fetchColumn();
        if ($pCreated) {
            $deadline = (new DateTimeImmutable((string)$pCreated))->modify("+{$windowDays} days");
            if (new DateTimeImmutable('now') > $deadline) {
                http_response_code(422);
                echo json_encode(['message' => 'Post-payroll overtime correction window has expired.']);
                return;
            }
        }
    }

    $chainRes = resolveLeaveApprovalChain($db, $callerEmpId);
    if (!$chainRes['ok'] || empty($chainRes['chain'])) {
        http_response_code(422);
        echo json_encode(['message' => $chainRes['error'] ?? 'Approval chain unavailable.']);
        return;
    }
    $firstApprover = $chainRes['chain'][0];

    $ins = $db->prepare("
        INSERT INTO overtime_correction_requests (
            overtime_request_id, employee_id, original_minutes, proposed_minutes, reason,
            status, current_approver_id, created_at, updated_at
        ) VALUES (?, ?, ?, ?, ?, 'Pending', ?, NOW(), NOW())
    ");
    $ins->execute([(int)$id, $callerEmpId, (int)$ot['calculated_minutes'], $proposedMins, $reason, (int)$firstApprover['id']]);
    $corrId = (int)$db->lastInsertId();

    if (function_exists('createUserNotification') && !empty($firstApprover['user_id'])) {
        createUserNotification(
            $db,
            (int)$firstApprover['user_id'],
            'overtime_correction_requested',
            'Overtime Correction Requested',
            "Correction requested for {$ot['overtime_date']}: {$ot['calculated_minutes']} -> {$proposedMins} mins.",
            '/overtime',
            ['overtime_correction_id' => $corrId]
        );
    }

    echo json_encode(['message' => 'Overtime correction request submitted', 'id' => $corrId, 'status' => 'Pending']);
});

Router::post('/api/overtime/corrections/{corrId}/decide', function($corrId) {
    $caller = Auth::user();
    $db = Database::getConnection();
    $userId = (int)($caller['user_id'] ?? $caller['id'] ?? 0);
    $callerEmpId = !empty($caller['employee_id']) ? (int)$caller['employee_id'] : (function_exists('getLoggedInEmployeeId') ? (int)getLoggedInEmployeeId($userId, $db) : 0);

    global $input;
    $decision = (string)($input['decision'] ?? '');
    $remarks = trim((string)($input['remarks'] ?? ''));
    if (!in_array($decision, ['Approved', 'Rejected'], true)) {
        http_response_code(422);
        echo json_encode(['message' => 'decision must be Approved or Rejected.']);
        return;
    }

    $db->beginTransaction();
    try {
        $stmt = $db->prepare("
            SELECT c.*, ot.overtime_date, ot.day_type, ot.shift_id, ot.status AS ot_status, ot.payroll_id AS ot_payroll_id
            FROM overtime_correction_requests c
            JOIN overtime_requests ot ON c.overtime_request_id = ot.id
            WHERE c.id = ? LIMIT 1 FOR UPDATE
        ");
        $stmt->execute([(int)$corrId]);
        $corr = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$corr) {
            $db->rollBack();
            http_response_code(404);
            echo json_encode(['message' => 'Overtime correction request not found']);
            return;
        }
        if ((int)$corr['employee_id'] === $callerEmpId) {
            $db->rollBack();
            http_response_code(403);
            echo json_encode(['message' => 'Unauthorized: You cannot decide your own correction request.']);
            return;
        }
        if ($corr['status'] !== 'Pending') {
            $db->rollBack();
            http_response_code(400);
            echo json_encode(['message' => 'Correction request has already been decided.']);
            return;
        }
        if ($callerEmpId <= 0 || (int)$corr['current_approver_id'] !== $callerEmpId) {
            $db->rollBack();
            http_response_code(403);
            echo json_encode(['message' => 'Unauthorized: You are not the assigned approver for this correction request.']);
            return;
        }

        $chainRes = resolveLeaveApprovalChain($db, (int)$corr['employee_id']);
        if (!$chainRes['ok'] || empty($chainRes['chain'])) {
            $db->rollBack();
            http_response_code(422);
            echo json_encode(['message' => $chainRes['error'] ?? 'Approval chain unavailable.']);
            return;
        }
        $chain = $chainRes['chain'];
        $currIdx = null;
        foreach ($chain as $idx => $node) {
            if ((int)$node['id'] === $callerEmpId) {
                $currIdx = $idx;
                break;
            }
        }
        if ($currIdx === null) {
            $db->rollBack();
            http_response_code(403);
            echo json_encode(['message' => 'Unauthorized: Approver is not in employee reporting chain.']);
            return;
        }

        $isFinalHrStage = !empty($chain[$currIdx]['is_hr_admin']) || ($currIdx === count($chain) - 1);
        if ($decision === 'Approved' && !$isFinalHrStage) {
            $nextApprover = $chain[$currIdx + 1];
            $db->prepare("
                UPDATE overtime_correction_requests
                SET current_approver_id = ?, decision_remarks = ?, updated_at = NOW()
                WHERE id = ?
            ")->execute([(int)$nextApprover['id'], $remarks, (int)$corrId]);
            $db->commit();

            if (function_exists('createUserNotification') && !empty($nextApprover['user_id'])) {
                createUserNotification(
                    $db,
                    (int)$nextApprover['user_id'],
                    'overtime_correction_forwarded',
                    'Overtime Correction Pending HR Approval',
                    "Manager approved overtime correction for {$corr['overtime_date']}. Awaiting final HR Admin approval.",
                    '/overtime',
                    ['overtime_correction_id' => (int)$corrId]
                );
            }
            echo json_encode(['message' => 'Overtime correction forwarded to HR Admin', 'status' => 'Pending']);
            return;
        }

        $db->prepare("
            UPDATE overtime_correction_requests
            SET status = ?, current_approver_id = NULL, decided_by = ?, decision_remarks = ?, decided_at = NOW(), updated_at = NOW()
            WHERE id = ?
        ")->execute([$decision, $userId, $remarks, (int)$corrId]);

        if ($decision === 'Approved') {
            $deltaMinutes = (int)$corr['proposed_minutes'] - (int)$corr['original_minutes'];
            if (empty($corr['ot_payroll_id'])) {
                // Not yet paid in a payroll: update calculated_minutes on overtime_requests (original_calculated_minutes remains preserved)
                $db->prepare("UPDATE overtime_requests SET calculated_minutes = ?, updated_at = NOW() WHERE id = ?")
                    ->execute([(int)$corr['proposed_minutes'], (int)$corr['overtime_request_id']]);
            } else {
                // Already paid in a historical payroll: NEVER overwrite historical payroll; create a next-payroll adjustment
                $dupAdj = $db->prepare("SELECT id FROM payroll_adjustments WHERE source_type = 'overtime_correction' AND source_id = ? LIMIT 1");
                $dupAdj->execute([(int)$corrId]);
                if (!$dupAdj->fetchColumn()) {
                    $db->prepare("
                        INSERT INTO payroll_adjustments (
                            employee_id, source_type, source_id, original_payroll_id, target_payroll_id,
                            minutes_delta, amount, description, created_at, updated_at
                        ) VALUES (?, 'overtime_correction', ?, ?, NULL, ?, 0.00, ?, NOW(), NOW())
                    ")->execute([
                        (int)$corr['employee_id'],
                        (int)$corrId,
                        (int)$corr['ot_payroll_id'],
                        $deltaMinutes,
                        "Post-payroll OT correction for {$corr['overtime_date']} ({$deltaMinutes} mins)",
                    ]);
                }
            }
        }

        $db->commit();

        $empUidStmt = $db->prepare("SELECT user_id FROM employees WHERE id = ? LIMIT 1");
        $empUidStmt->execute([(int)$corr['employee_id']]);
        $empUid = (int)$empUidStmt->fetchColumn();
        if ($empUid > 0 && function_exists('createUserNotification')) {
            createUserNotification(
                $db,
                $empUid,
                'overtime_correction_decided',
                "Overtime Correction {$decision}",
                "Your overtime correction request for {$corr['overtime_date']} was {$decision}.",
                '/overtime',
                ['overtime_correction_id' => (int)$corrId]
            );
        }

        echo json_encode(['message' => "Overtime correction {$decision}", 'status' => $decision]);
    } catch (\Throwable $e) {
        if ($db->inTransaction()) {
            $db->rollBack();
        }
        http_response_code(500);
        echo json_encode(['message' => 'Failed to decide overtime correction request.']);
    }
});

Router::post('/api/overtime/send-deadline-reminders', function() {
    $caller = Auth::user();
    requirePayrollOrgAdminOrFail($caller);
    $db = Database::getConnection();

    $stmt = $db->query("
        SELECT ot.id, ot.overtime_date, ot.calculated_minutes, ot.current_approver_id, app.user_id AS approver_user_id
        FROM overtime_requests ot
        JOIN employees app ON ot.current_approver_id = app.id
        WHERE ot.status IN ('Pending', 'Manager Approved')
          AND ot.deadline_at IS NOT NULL
          AND ot.deadline_at < NOW()
          AND ot.reminder_sent_at IS NULL
    ");
    $overdue = $stmt->fetchAll(PDO::FETCH_ASSOC);
    $sent = 0;

    foreach ($overdue as $row) {
        if (!empty($row['approver_user_id']) && function_exists('createUserNotification')) {
            createUserNotification(
                $db,
                (int)$row['approver_user_id'],
                'overtime_approval_reminder',
                'Overtime Approval Reminder',
                "Pending overtime request for {$row['overtime_date']} ({$row['calculated_minutes']} mins) has passed its approval deadline.",
                '/overtime',
                ['overtime_request_id' => (int)$row['id']]
            );
            $db->prepare("UPDATE overtime_requests SET reminder_sent_at = NOW(), updated_at = NOW() WHERE id = ?")->execute([(int)$row['id']]);
            $sent++;
        }
    }

    echo json_encode(['message' => 'Reminders processed', 'reminders_sent' => $sent]);
});
