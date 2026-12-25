<?php
/**
 * Company-Configurable Weekly Off, Shift Overrides, Employee Exceptions,
 * Absent Cutoff Configuration, and Schedule-Aware Attendance Calculation.
 */

if (!function_exists('normalizeWeeklyOffDays')) {
    /**
     * @param mixed $raw Null to inherit/unconfigured, or array of weekday ints 0 (Sun)..6 (Sat)
     * @return array|null|false Array of unique sorted ints, null if $raw is null, or false if invalid
     */
    function normalizeWeeklyOffDays($raw) {
        if ($raw === null) {
            return null;
        }
        if (!is_array($raw)) {
            return false;
        }
        $days = [];
        foreach ($raw as $item) {
            if (is_bool($item) || !is_numeric($item)) {
                return false;
            }
            $day = (int)$item;
            if ((string)$day !== trim((string)$item) && !is_int($item)) {
                return false;
            }
            if ($day < 0 || $day > 6) {
                return false;
            }
            $days[$day] = $day;
        }
        ksort($days);
        return array_values($days);
    }
}

if (!function_exists('normalizeCutoffTime')) {
    /**
     * @param mixed $raw Null/empty string to inherit/unconfigured, or HH:MM(:SS)
     * @return string|null|false Normalized HH:MM:SS, null if empty/null, or false if invalid
     */
    function normalizeCutoffTime($raw) {
        if ($raw === null) {
            return null;
        }
        $str = trim((string)$raw);
        if ($str === '') {
            return null;
        }
        if (preg_match('/^([01]\d|2[0-3]):([0-5]\d)$/', $str, $m)) {
            return $m[1] . ':' . $m[2] . ':00';
        }
        if (preg_match('/^([01]\d|2[0-3]):([0-5]\d):([0-5]\d)$/', $str, $m)) {
            return $m[1] . ':' . $m[2] . ':' . $m[3];
        }
        return false;
    }
}

if (!function_exists('decodeWeeklyOffJson')) {
    function decodeWeeklyOffJson($json): ?array {
        if ($json === null || $json === '') {
            return null;
        }
        $decoded = json_decode((string)$json, true);
        if (!is_array($decoded)) {
            return null;
        }
        $normalized = normalizeWeeklyOffDays($decoded);
        return $normalized === false ? null : $normalized;
    }
}

if (!function_exists('requireAttendanceScheduleAdmin')) {
    function requireAttendanceScheduleAdmin(): ?array {
        $caller = Auth::user();
        $roles = $caller['roles'] ?? [];
        $primary = $caller['role'] ?? '';
        $isAllowed = in_array($primary, ['Super Admin', 'HR Admin'], true)
            || in_array('Super Admin', $roles, true)
            || in_array('HR Admin', $roles, true);

        if (!$isAllowed) {
            http_response_code(403);
            echo json_encode(['message' => 'Unauthorized: Attendance schedule settings require Super Admin or HR Admin access.']);
            return null;
        }
        return $caller;
    }
}

if (!function_exists('calculateOrganizationAttendanceSummary')) {
    /**
     * Computes organization-wide attendance summary for a given date & evaluation timestamp.
     * Priority for weekly offs: Employee Exception -> Effective Shift (Rotation or Assigned) -> Company Default.
     * Priority for absent cutoff: Effective Shift Override -> Company Default.
     */
    function calculateOrganizationAttendanceSummary(PDO $db, ?string $dateStr = null, ?string $nowDateTimeStr = null): array {
        $today = $dateStr ?: date('Y-m-d');
        $nowDateTime = $nowDateTimeStr ?: date('Y-m-d H:i:s');
        $nowTs = strtotime($nowDateTime);
        $dayOfWeek = (int)date('w', strtotime($today)); // 0=Sunday .. 6=Saturday

        // 1. Check active company holiday
        $holidayStmt = $db->prepare("SELECT name FROM holidays WHERE holiday_date = :today AND is_active = 1 LIMIT 1");
        $holidayStmt->execute(['today' => $today]);
        $holidayName = $holidayStmt->fetchColumn();
        $isHoliday = $holidayName !== false;

        // 2. Load company default attendance settings (single-company key 'default')
        $companyWeeklyOffs = null;
        $companyCutoffTime = null;
        $compStmt = $db->prepare("SELECT weekly_off_days, absent_cutoff_time FROM company_attendance_settings WHERE company_key = 'default' LIMIT 1");
        $compStmt->execute();
        $compRow = $compStmt->fetch(PDO::FETCH_ASSOC);
        if ($compRow) {
            $companyWeeklyOffs = decodeWeeklyOffJson($compRow['weekly_off_days']);
            $companyCutoffTime = !empty($compRow['absent_cutoff_time']) ? $compRow['absent_cutoff_time'] : null;
        }

        // 3. Load shifts map
        $shiftsMap = [];
        $shiftStmt = $db->query("SELECT id, name, start_time, end_time, grace_period_minutes, weekly_off_days, absent_cutoff_time, is_active FROM shifts");
        foreach ($shiftStmt->fetchAll(PDO::FETCH_ASSOC) as $s) {
            $shiftsMap[(int)$s['id']] = [
                'id' => (int)$s['id'],
                'name' => $s['name'],
                'weekly_off_days' => decodeWeeklyOffJson($s['weekly_off_days']),
                'absent_cutoff_time' => !empty($s['absent_cutoff_time']) ? $s['absent_cutoff_time'] : null,
            ];
        }

        // 4. Load active shift rotations for $today (latest matching rotation wins)
        $rotationShiftByEmp = [];
        $rotStmt = $db->prepare("
            SELECT employee_id, shift_id
            FROM employee_shift_rotations
            WHERE start_date <= :today
              AND end_date >= :today
              AND status IN ('Scheduled', 'Active')
            ORDER BY id ASC
        ");
        $rotStmt->execute(['today' => $today]);
        foreach ($rotStmt->fetchAll(PDO::FETCH_ASSOC) as $rot) {
            $rotationShiftByEmp[(int)$rot['employee_id']] = (int)$rot['shift_id'];
        }

        // 5. Load individual employee weekly-off exceptions
        $exceptionsMap = [];
        $excStmt = $db->query("SELECT employee_id, weekly_off_days FROM employee_weekly_off_exceptions");
        foreach ($excStmt->fetchAll(PDO::FETCH_ASSOC) as $exc) {
            $decoded = decodeWeeklyOffJson($exc['weekly_off_days']);
            if ($decoded !== null) {
                $exceptionsMap[(int)$exc['employee_id']] = $decoded;
            }
        }

        // 6. Load active employees
        $empStmt = $db->query("
            SELECT id, date_of_joining, employment_status, shift_id, work_location, work_shift
            FROM employees
            WHERE deleted_at IS NULL
        ");
        $employees = $empStmt->fetchAll(PDO::FETCH_ASSOC);
        $totalEmployees = count($employees);

        // 7. Load qualifying attendance today (preserving overnight & flexible punch-out)
        $attStmt = $db->prepare("
            SELECT employee_id, LOWER(status) AS st
            FROM attendances
            WHERE (
                attendance_date = :today
                OR DATE(check_in) = :today
                OR DATE(check_out) = :today
                OR (check_out IS NULL AND check_in IS NOT NULL)
            )
        ");
        $attStmt->execute(['today' => $today]);
        $presentEmpIds = [];
        $explicitAbsentEmpIds = [];
        foreach ($attStmt->fetchAll(PDO::FETCH_ASSOC) as $a) {
            $eid = (int)$a['employee_id'];
            $st = (string)$a['st'];
            if (in_array($st, ['present', 'late', 'half day', 'remote'], true)) {
                $presentEmpIds[$eid] = true;
            } elseif ($st === 'absent') {
                $explicitAbsentEmpIds[$eid] = true;
            }
        }

        // 8. Load approved leave today
        $leaveStmt = $db->prepare("
            SELECT DISTINCT employee_id
            FROM leave_requests
            WHERE status = 'Approved'
              AND :today BETWEEN from_date AND to_date
        ");
        $leaveStmt->execute(['today' => $today]);
        $approvedLeaveEmpIds = [];
        foreach ($leaveStmt->fetchAll(PDO::FETCH_COLUMN) as $eid) {
            $approvedLeaveEmpIds[(int)$eid] = true;
        }

        $presentCount = count($presentEmpIds);
        $leaveCount = count($approvedLeaveEmpIds);
        $remoteCount = 0;
        $absentCount = 0;
        $expectedWorkingCount = 0;
        $unconfiguredEmployees = 0;

        foreach ($employees as $emp) {
            $eid = (int)$emp['id'];

            if (isset($presentEmpIds[$eid])) {
                $loc = (string)($emp['work_location'] ?? '');
                $wShift = (string)($emp['work_shift'] ?? '');
                if (stripos($loc, 'Remote') !== false || stripos($wShift, 'Remote') !== false) {
                    $remoteCount++;
                }
                continue;
            }

            // Explicit absent record in DB (if any) counts regardless, unless on approved leave
            if (isset($explicitAbsentEmpIds[$eid]) && !isset($approvedLeaveEmpIds[$eid])) {
                $absentCount++;
                $expectedWorkingCount++;
                continue;
            }

            // Approved leave is never counted as absent
            if (isset($approvedLeaveEmpIds[$eid])) {
                continue;
            }

            // Company holiday -> not expected to work
            if ($isHoliday) {
                continue;
            }

            // Check joining date and employment status eligibility
            $joinDate = $emp['date_of_joining'] ?? null;
            if (!empty($joinDate) && $joinDate > $today) {
                continue;
            }
            $empStatus = (string)($emp['employment_status'] ?? 'Active');
            if (!in_array($empStatus, ['Active', 'Probation'], true)) {
                continue;
            }

            // Resolve effective shift (active rotation overrides assigned shift_id)
            $effectiveShiftId = $rotationShiftByEmp[$eid] ?? (!empty($emp['shift_id']) ? (int)$emp['shift_id'] : null);
            $effectiveShift = ($effectiveShiftId !== null && isset($shiftsMap[$effectiveShiftId])) ? $shiftsMap[$effectiveShiftId] : null;

            // Priority 1: Employee exception -> Priority 2: Shift override -> Priority 3: Company default
            if (array_key_exists($eid, $exceptionsMap)) {
                $effectiveWeeklyOffs = $exceptionsMap[$eid];
            } elseif ($effectiveShift !== null && $effectiveShift['weekly_off_days'] !== null) {
                $effectiveWeeklyOffs = $effectiveShift['weekly_off_days'];
            } else {
                $effectiveWeeklyOffs = $companyWeeklyOffs;
            }

            // Do not silently assume Sunday if no schedule is configured
            if ($effectiveWeeklyOffs === null) {
                $unconfiguredEmployees++;
                continue;
            }

            // Weekly off -> not expected to work
            if (in_array($dayOfWeek, $effectiveWeeklyOffs, true)) {
                continue;
            }

            // Employee is expected to work today
            $expectedWorkingCount++;

            // Absent cutoff: Shift override -> Company default
            $effectiveCutoff = ($effectiveShift !== null && $effectiveShift['absent_cutoff_time'] !== null)
                ? $effectiveShift['absent_cutoff_time']
                : $companyCutoffTime;

            if ($effectiveCutoff === null) {
                continue;
            }

            $cutoffTs = strtotime($today . ' ' . $effectiveCutoff);
            if ($cutoffTs !== false && $nowTs >= $cutoffTs) {
                $absentCount++;
            }
        }

        return [
            'stats' => [
                'present' => $presentCount,
                'leave' => $leaveCount,
                'absent' => $absentCount,
                'remote' => $remoteCount,
                'total' => $totalEmployees,
            ],
            'schedule_meta' => [
                'date' => $today,
                'day_of_week' => $dayOfWeek,
                'configured' => $companyWeeklyOffs !== null,
                'weekly_off_days' => $companyWeeklyOffs,
                'absent_cutoff_time' => $companyCutoffTime,
                'is_holiday' => $isHoliday,
                'holiday_name' => $isHoliday ? (string)$holidayName : null,
                'expected_working' => $expectedWorkingCount,
                'unconfigured_employees' => $unconfiguredEmployees,
            ],
        ];
    }
}

// ==========================================
// ATTENDANCE SCHEDULE & CUTOFF SETTINGS API
// ==========================================

Router::get('/api/attendance-settings', function() {
    $caller = requireAttendanceScheduleAdmin();
    if (!$caller) return;
    $db = Database::getConnection();
    $hrScope = function_exists('resolveHrAdminHierarchyScope') ? resolveHrAdminHierarchyScope($db, $caller) : null;

    $compStmt = $db->prepare("SELECT weekly_off_days, absent_cutoff_time, updated_at FROM company_attendance_settings WHERE company_key = 'default' LIMIT 1");
    $compStmt->execute();
    $compRow = $compStmt->fetch(PDO::FETCH_ASSOC);

    $companyWeeklyOffs = $compRow ? decodeWeeklyOffJson($compRow['weekly_off_days']) : null;
    $companyCutoffTime = ($compRow && !empty($compRow['absent_cutoff_time'])) ? $compRow['absent_cutoff_time'] : null;

    $shiftStmt = $db->query("
        SELECT s.id, s.name, s.start_time, s.end_time, s.grace_period_minutes,
               s.weekly_off_days, s.absent_cutoff_time, s.is_active,
               COUNT(e.id) AS assigned_employees
        FROM shifts s
        LEFT JOIN employees e ON s.id = e.shift_id AND e.deleted_at IS NULL
        GROUP BY s.id
        ORDER BY s.id ASC
    ");
    $shifts = array_map(function($s) use ($companyWeeklyOffs, $companyCutoffTime) {
        $shiftWeeklyOff = decodeWeeklyOffJson($s['weekly_off_days']);
        $shiftCutoff = !empty($s['absent_cutoff_time']) ? $s['absent_cutoff_time'] : null;
        return [
            'id' => (int)$s['id'],
            'name' => $s['name'],
            'start_time' => $s['start_time'],
            'end_time' => $s['end_time'],
            'grace_period_minutes' => (int)$s['grace_period_minutes'],
            'is_active' => (bool)$s['is_active'],
            'assigned_employees' => (int)$s['assigned_employees'],
            'weekly_off_days' => $shiftWeeklyOff,
            'effective_weekly_off_days' => $shiftWeeklyOff !== null ? $shiftWeeklyOff : $companyWeeklyOffs,
            'weekly_off_inherited' => $shiftWeeklyOff === null,
            'absent_cutoff_time' => $shiftCutoff,
            'effective_absent_cutoff_time' => $shiftCutoff !== null ? $shiftCutoff : $companyCutoffTime,
            'cutoff_inherited' => $shiftCutoff === null,
        ];
    }, $shiftStmt->fetchAll(PDO::FETCH_ASSOC));

    $excRows = [];
    if ($hrScope === null) {
        $excStmt = $db->query("
            SELECT ex.id, ex.employee_id, ex.weekly_off_days, ex.reason, ex.updated_at,
                   e.employee_code, e.first_name, e.last_name, e.shift_id,
                   s.name AS shift_name
            FROM employee_weekly_off_exceptions ex
            JOIN employees e ON e.id = ex.employee_id AND e.deleted_at IS NULL
            LEFT JOIN shifts s ON s.id = e.shift_id
            ORDER BY e.first_name ASC, e.last_name ASC
        ");
        $excRows = $excStmt->fetchAll(PDO::FETCH_ASSOC);
    } else {
        $callerEmpId = (int)($hrScope['caller_emp_id'] ?? 0);
        $allowedIds = $callerEmpId > 0
            ? array_values(array_unique(array_merge([$callerEmpId], array_map('intval', $hrScope['team_ids'] ?? []))))
            : [];
        if (!empty($allowedIds)) {
            $placeholders = implode(',', array_fill(0, count($allowedIds), '?'));
            $excStmt = $db->prepare("
                SELECT ex.id, ex.employee_id, ex.weekly_off_days, ex.reason, ex.updated_at,
                       e.employee_code, e.first_name, e.last_name, e.shift_id,
                       s.name AS shift_name
                FROM employee_weekly_off_exceptions ex
                JOIN employees e ON e.id = ex.employee_id AND e.deleted_at IS NULL
                LEFT JOIN shifts s ON s.id = e.shift_id
                WHERE ex.employee_id IN ($placeholders)
                ORDER BY e.first_name ASC, e.last_name ASC
            ");
            $excStmt->execute($allowedIds);
            $excRows = $excStmt->fetchAll(PDO::FETCH_ASSOC);
        }
    }
    $exceptions = array_map(function($ex) {
        return [
            'id' => (int)$ex['id'],
            'employee_id' => (int)$ex['employee_id'],
            'employee_code' => $ex['employee_code'],
            'employee_name' => trim($ex['first_name'] . ' ' . $ex['last_name']),
            'shift_id' => $ex['shift_id'] ? (int)$ex['shift_id'] : null,
            'shift_name' => $ex['shift_name'],
            'weekly_off_days' => decodeWeeklyOffJson($ex['weekly_off_days']) ?? [],
            'reason' => $ex['reason'],
            'updated_at' => $ex['updated_at'],
        ];
    }, $excRows);

    echo json_encode([
        'company_settings' => [
            'weekly_off_days' => $companyWeeklyOffs,
            'absent_cutoff_time' => $companyCutoffTime,
            'configured' => $companyWeeklyOffs !== null,
            'updated_at' => $compRow['updated_at'] ?? null,
        ],
        'shifts' => $shifts,
        'employee_exceptions' => $exceptions,
    ]);
});

Router::put('/api/attendance-settings', function() {
    $caller = requireAttendanceScheduleAdmin();
    if (!$caller) return;

    global $input;
    $data = $input ?: [];
    $db = Database::getConnection();

    $weeklyOffDays = array_key_exists('weekly_off_days', $data)
        ? normalizeWeeklyOffDays($data['weekly_off_days'])
        : null;
    if ($weeklyOffDays === false) {
        http_response_code(422);
        echo json_encode(['message' => 'Invalid weekly_off_days. Expected an array of weekday numbers (0=Sunday to 6=Saturday).']);
        return;
    }

    $cutoffTime = array_key_exists('absent_cutoff_time', $data)
        ? normalizeCutoffTime($data['absent_cutoff_time'])
        : null;
    if ($cutoffTime === false) {
        http_response_code(422);
        echo json_encode(['message' => 'Invalid absent_cutoff_time. Expected HH:MM or HH:MM:SS (24-hour format).']);
        return;
    }

    $weeklyOffJson = $weeklyOffDays !== null ? json_encode($weeklyOffDays) : null;
    $userId = (int)$caller['user_id'];

    $stmt = $db->prepare("
        INSERT INTO company_attendance_settings (company_key, weekly_off_days, absent_cutoff_time, updated_by, created_at, updated_at)
        VALUES ('default', :weekly_off_days, :cutoff_time, :updated_by, NOW(), NOW())
        ON DUPLICATE KEY UPDATE
            weekly_off_days = VALUES(weekly_off_days),
            absent_cutoff_time = VALUES(absent_cutoff_time),
            updated_by = VALUES(updated_by),
            updated_at = NOW()
    ");
    $stmt->execute([
        'weekly_off_days' => $weeklyOffJson,
        'cutoff_time' => $cutoffTime,
        'updated_by' => $userId,
    ]);

    echo json_encode([
        'message' => 'Company attendance schedule settings saved successfully.',
        'company_settings' => [
            'weekly_off_days' => $weeklyOffDays,
            'absent_cutoff_time' => $cutoffTime,
            'configured' => $weeklyOffDays !== null,
        ],
    ]);
});

Router::put('/api/shifts/{id}/schedule-override', function($id) {
    if (!requireAttendanceScheduleAdmin()) return;

    global $input;
    $data = $input ?: [];
    $db = Database::getConnection();
    $shiftId = (int)$id;

    $checkStmt = $db->prepare("SELECT id FROM shifts WHERE id = :id LIMIT 1");
    $checkStmt->execute(['id' => $shiftId]);
    if (!$checkStmt->fetchColumn()) {
        http_response_code(404);
        echo json_encode(['message' => 'Shift not found.']);
        return;
    }

    $weeklyOffDays = array_key_exists('weekly_off_days', $data)
        ? normalizeWeeklyOffDays($data['weekly_off_days'])
        : null;
    if ($weeklyOffDays === false) {
        http_response_code(422);
        echo json_encode(['message' => 'Invalid weekly_off_days. Expected null (inherit) or array of weekday numbers (0..6).']);
        return;
    }

    $cutoffTime = array_key_exists('absent_cutoff_time', $data)
        ? normalizeCutoffTime($data['absent_cutoff_time'])
        : null;
    if ($cutoffTime === false) {
        http_response_code(422);
        echo json_encode(['message' => 'Invalid absent_cutoff_time. Expected null (inherit) or HH:MM(:SS).']);
        return;
    }

    $stmt = $db->prepare("
        UPDATE shifts
        SET weekly_off_days = :weekly_off_days,
            absent_cutoff_time = :cutoff_time,
            updated_at = NOW()
        WHERE id = :id
    ");
    $stmt->execute([
        'weekly_off_days' => $weeklyOffDays !== null ? json_encode($weeklyOffDays) : null,
        'cutoff_time' => $cutoffTime,
        'id' => $shiftId,
    ]);

    echo json_encode([
        'message' => 'Shift schedule override updated successfully.',
        'shift_id' => $shiftId,
        'weekly_off_days' => $weeklyOffDays,
        'absent_cutoff_time' => $cutoffTime,
    ]);
});

Router::put('/api/employees/{id}/weekly-off-exception', function($id) {
    $caller = requireAttendanceScheduleAdmin();
    if (!$caller) return;

    global $input;
    $data = $input ?: [];
    $db = Database::getConnection();
    $empId = (int)$id;

    $empStmt = $db->prepare("SELECT id FROM employees WHERE id = :id AND deleted_at IS NULL LIMIT 1");
    $empStmt->execute(['id' => $empId]);
    if (!$empStmt->fetchColumn()) {
        http_response_code(404);
        echo json_encode(['message' => 'Employee not found.']);
        return;
    }

    if (function_exists('authorizeHrAdminTargetEmployee')) {
        $authCheck = authorizeHrAdminTargetEmployee($db, $caller, $empId, true);
        if (empty($authCheck['ok'])) {
            http_response_code($authCheck['status'] ?? 403);
            echo json_encode(['message' => $authCheck['message'] ?? 'Unauthorized: Employee is outside your reporting hierarchy.']);
            return;
        }
    }

    if (!array_key_exists('weekly_off_days', $data) || $data['weekly_off_days'] === null) {
        http_response_code(422);
        echo json_encode(['message' => 'weekly_off_days is required for an employee exception.']);
        return;
    }

    $weeklyOffDays = normalizeWeeklyOffDays($data['weekly_off_days']);
    if ($weeklyOffDays === false) {
        http_response_code(422);
        echo json_encode(['message' => 'Invalid weekly_off_days. Expected an array of weekday numbers (0..6).']);
        return;
    }

    $reason = isset($data['reason']) ? trim((string)$data['reason']) : null;
    if ($reason === '') $reason = null;

    $stmt = $db->prepare("
        INSERT INTO employee_weekly_off_exceptions (employee_id, weekly_off_days, reason, updated_by, created_at, updated_at)
        VALUES (:emp_id, :weekly_off_days, :reason, :updated_by, NOW(), NOW())
        ON DUPLICATE KEY UPDATE
            weekly_off_days = VALUES(weekly_off_days),
            reason = VALUES(reason),
            updated_by = VALUES(updated_by),
            updated_at = NOW()
    ");
    $stmt->execute([
        'emp_id' => $empId,
        'weekly_off_days' => json_encode($weeklyOffDays),
        'reason' => $reason,
        'updated_by' => (int)$caller['user_id'],
    ]);

    echo json_encode([
        'message' => 'Employee weekly-off exception saved successfully.',
        'employee_id' => $empId,
        'weekly_off_days' => $weeklyOffDays,
        'reason' => $reason,
    ]);
});

Router::delete('/api/employees/{id}/weekly-off-exception', function($id) {
    $caller = requireAttendanceScheduleAdmin();
    if (!$caller) return;

    $db = Database::getConnection();
    $empId = (int)$id;

    if (function_exists('authorizeHrAdminTargetEmployee')) {
        $authCheck = authorizeHrAdminTargetEmployee($db, $caller, $empId, true);
        if (empty($authCheck['ok'])) {
            http_response_code($authCheck['status'] ?? 403);
            echo json_encode(['message' => $authCheck['message'] ?? 'Unauthorized: Employee is outside your reporting hierarchy.']);
            return;
        }
    }

    $stmt = $db->prepare("DELETE FROM employee_weekly_off_exceptions WHERE employee_id = :emp_id");
    $stmt->execute(['emp_id' => $empId]);

    echo json_encode([
        'message' => 'Employee weekly-off exception removed. Employee now inherits shift/company schedule.',
        'employee_id' => $empId,
    ]);
});
