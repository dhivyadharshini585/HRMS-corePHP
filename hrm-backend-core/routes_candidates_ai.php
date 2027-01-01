<?php

function getGroqApiKey() {
    $envPath = __DIR__ . '/.env';
    if (file_exists($envPath)) {
        $env = @parse_ini_file($envPath);
        if (is_array($env) && isset($env['GROQ_API_KEY'])) {
            $key = trim((string)$env['GROQ_API_KEY']);
            return $key !== '' ? $key : null;
        }
    }
    return null;
}

Router::post('/api/candidates/{id}/ai-screen', function($id) {
    $db = Database::getConnection();
    if (!function_exists('requireRecruitmentPermission') || !requireRecruitmentPermission($db, ['recruitment.candidates.update', 'recruitment.manage'], 'Unauthorized: You do not have permission to run AI screening.')) {
        return;
    }

    // Fetch candidate and job opening
    $stmt = $db->prepare("
        SELECT c.*, j.title as job_title, j.description as job_description, j.requirements as job_requirements
        FROM candidates c
        LEFT JOIN job_openings j ON c.job_opening_id = j.id
        WHERE c.id = ? AND c.deleted_at IS NULL
    ");
    $stmt->execute([$id]);
    $candidate = $stmt->fetch(PDO::FETCH_ASSOC);
    
    if (!$candidate) {
        http_response_code(404);
        echo json_encode(['error' => 'Candidate not found']);
        return;
    }

    $apiKey = getGroqApiKey();
    if (!$apiKey) {
        http_response_code(500);
        echo json_encode(['error' => 'GROQ API key not configured in .env']);
        return;
    }

    // Build the prompt
    $candidateProfile = "Name: {$candidate['first_name']} {$candidate['last_name']}\n";
    $candidateProfile .= "Qualification: {$candidate['highest_qualification']}\n";
    $candidateProfile .= "Total Experience: {$candidate['total_experience_years']} years\n";
    $candidateProfile .= "Current Designation: {$candidate['current_designation']}\n";
    $candidateProfile .= "Extracted Skills (if any): {$candidate['ai_extracted_skills']}\n";
    
    $jobProfile = "Job Title: {$candidate['job_title']}\n";
    $jobProfile .= "Job Description: {$candidate['job_description']}\n";
    $jobProfile .= "Requirements: {$candidate['job_requirements']}\n";

    $prompt = "You are an expert technical recruiter and HR assistant. Please screen the following candidate profile against the job opening details provided below.
    
Job Opening Details:
$jobProfile

Candidate Profile:
$candidateProfile

Based on this limited structured data (since full resume text may not be available), evaluate the candidate's fit for the role.

Respond ONLY with a JSON object in the exact following format:
{
  \"score\": <integer from 0 to 100 representing the match percentage>,
  \"summary\": \"<A brief paragraph explaining the strengths and weaknesses of this candidate for this role>\",
  \"extracted_skills\": \"<A comma-separated list of key skills you infer from the candidate's profile>\"
}
Do not include any markdown formatting, code blocks, or additional text.";

    // Call Groq API
    $ch = curl_init('https://api.groq.com/openai/v1/chat/completions');
    $payload = json_encode([
        "model" => "openai/gpt-oss-20b",
        "messages" => [
            [
                "role" => "user",
                "content" => $prompt
            ]
        ],
        "temperature" => 0.2,
        "response_format" => ["type" => "json_object"]
    ]);

    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_HTTPHEADER, [
        'Authorization: Bearer ' . $apiKey,
        'Content-Type: application/json'
    ]);
    curl_setopt($ch, CURLOPT_POST, true);
    curl_setopt($ch, CURLOPT_POSTFIELDS, $payload);
    curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, false); // Disable SSL for local dev
    
    $response = curl_exec($ch);
    $curlErr = $response === false ? curl_error($ch) : '';
    $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);

    if ($httpCode !== 200) {
        $errorDetails = $response === false ? ($curlErr ?: 'cURL request failed') : $response;
        file_put_contents(__DIR__ . '/ai_error.log', $errorDetails);
        http_response_code($httpCode > 0 ? $httpCode : 500);
        echo json_encode(['error' => 'AI Provider error: ' . substr($errorDetails, 0, 100), 'details' => $errorDetails]);
        return;
    }

    $result = json_decode($response, true);
    $aiContent = $result['choices'][0]['message']['content'] ?? '{}';
    $aiData = json_decode($aiContent, true);

    $score = $aiData['score'] ?? 0;
    $summary = $aiData['summary'] ?? 'No summary provided.';
    $skills = $aiData['extracted_skills'] ?? '';

    // Update database
    $updStmt = $db->prepare("
        UPDATE candidates 
        SET ai_match_score = ?, ai_extracted_experience = ?, ai_extracted_skills = COALESCE(ai_extracted_skills, ?)
        WHERE id = ?
    ");
    $updStmt->execute([$score, $summary, $skills, $id]);

    echo json_encode([
        'message' => 'AI Screening completed successfully',
        'score' => $score,
        'summary' => $summary,
        'skills' => $skills
    ]);
});

if (!function_exists('buildRoleScopedAssistantContext')) {
    /**
     * Builds strictly read-only, role-authorized HRMS context for the AI Assistant.
     * Never includes PII, credentials, salary, PAN, Aadhaar, or bank details.
     */
    function buildRoleScopedAssistantContext(PDO $db, array $caller): array {
        $userId = (int)($caller['user_id'] ?? 0);
        $roles = $caller['roles'] ?? [];
        $primaryRole = (string)($caller['role'] ?? 'Employee');

        $isSuperAdmin = $primaryRole === 'Super Admin' || in_array('Super Admin', $roles, true);
        $isHrAdmin = $primaryRole === 'HR Admin' || in_array('HR Admin', $roles, true);
        $isHrExec = !$isSuperAdmin && !$isHrAdmin && ($primaryRole === 'HR Executive' || in_array('HR Executive', $roles, true));
        $isManager = !$isSuperAdmin && !$isHrAdmin && !$isHrExec && ($primaryRole === 'Manager' || in_array('Manager', $roles, true));
        $isPayroll = !$isSuperAdmin && !$isHrAdmin && !$isHrExec && (
            in_array($primaryRole, ['Finance/Payroll Admin', 'Payroll Admin'], true)
            || !empty(array_intersect($roles, ['Finance/Payroll Admin', 'Payroll Admin']))
        );

        // Verify dashboard.view permission for HR Admin (Super Admin always allowed; others denied per TC_000)
        $canViewOrgDashboard = $isSuperAdmin;
        if (!$isSuperAdmin && $isHrAdmin) {
            $permStmt = $db->prepare("
                SELECT 1
                FROM permissions p
                JOIN role_has_permissions rhp ON rhp.permission_id = p.id
                JOIN model_has_roles mhr ON mhr.role_id = rhp.role_id
                WHERE mhr.model_id = :user_id
                  AND mhr.model_type = 'App\\\\Models\\\\User'
                  AND p.name = 'dashboard.view'
                LIMIT 1
            ");
            $permStmt->execute(['user_id' => $userId]);
            $canViewOrgDashboard = (bool)$permStmt->fetchColumn();
        }

        $ownEmpId = !empty($caller['employee_id'])
            ? (int)$caller['employee_id']
            : (function_exists('getLoggedInEmployeeId') ? (int)getLoggedInEmployeeId($userId, $db) : 0);

        $today = date('Y-m-d');
        $thirtyDaysAgo = date('Y-m-d', strtotime('-30 days', strtotime($today)));
        $context = [
            'current_date' => $today,
            'user_role' => $primaryRole,
            'access_scope' => [],
        ];

        // Upcoming company holidays (safe for all authenticated roles)
        $holStmt = $db->prepare("
            SELECT name, holiday_date, holiday_type
            FROM holidays
            WHERE is_active = 1 AND holiday_date >= :today
            ORDER BY holiday_date ASC
            LIMIT 5
        ");
        $holStmt->execute(['today' => $today]);
        $context['upcoming_holidays'] = $holStmt->fetchAll(PDO::FETCH_ASSOC);

        // Own attendance & leave context (if linked to an employee profile)
        if ($ownEmpId > 0) {
            $hasWorkMode = (bool)$db->query("SHOW COLUMNS FROM attendances LIKE 'work_mode'")->fetchColumn();
            $workModeSelect = $hasWorkMode ? ', work_mode' : '';
            $ownAttStmt = $db->prepare("
                SELECT attendance_date, status, check_in, check_out{$workModeSelect}
                FROM attendances
                WHERE employee_id = :emp_id
                  AND (attendance_date = :today OR check_out IS NULL)
                ORDER BY id DESC
                LIMIT 1
            ");
            $ownAttStmt->execute(['emp_id' => $ownEmpId, 'today' => $today]);
            $ownAtt = $ownAttStmt->fetch(PDO::FETCH_ASSOC);

            if ($ownAtt) {
                $ownStatus = (string)$ownAtt['status'];
                if ($hasWorkMode && ($ownAtt['work_mode'] ?? '') === 'Remote' && strcasecmp($ownStatus, 'Remote') !== 0) {
                    $ownStatus = 'Remote';
                }
                $context['my_today_attendance'] = [
                    'date' => $ownAtt['attendance_date'],
                    'status' => $ownStatus,
                    'checked_in' => !empty($ownAtt['check_in']),
                    'checked_out' => !empty($ownAtt['check_out']),
                    'check_in_time' => !empty($ownAtt['check_in']) ? $ownAtt['check_in'] : null,
                    'check_out_time' => !empty($ownAtt['check_out']) ? $ownAtt['check_out'] : null,
                ];
            } else {
                $derivedStatus = 'Not checked in yet';
                if (function_exists('calculateScopedAttendanceSummary')) {
                    $selfAttSummary = calculateScopedAttendanceSummary($db, [$ownEmpId]);
                    $selfStats = $selfAttSummary['stats'] ?? [];
                    if ((int)($selfStats['total'] ?? 0) === 1) {
                        if ((int)($selfStats['leave'] ?? 0) === 1) {
                            $derivedStatus = 'On approved leave';
                        } elseif ((int)($selfStats['holiday'] ?? 0) === 1) {
                            $derivedStatus = 'Holiday';
                        } elseif ((int)($selfStats['weekly_off'] ?? 0) === 1) {
                            $derivedStatus = 'Weekly off';
                        } elseif ((int)($selfStats['unconfigured_schedule'] ?? 0) === 1) {
                            $derivedStatus = 'Unconfigured schedule';
                        } elseif ((int)($selfStats['before_cutoff'] ?? 0) === 1) {
                            $derivedStatus = 'Before attendance cutoff';
                        } elseif ((int)($selfStats['absent'] ?? 0) === 1) {
                            $derivedStatus = 'Absent';
                        } elseif ((int)($selfStats['remote'] ?? 0) === 1) {
                            $derivedStatus = 'Remote';
                        } elseif ((int)($selfStats['present'] ?? 0) === 1) {
                            $derivedStatus = 'Present';
                        }
                    }
                } else {
                    $selfHolStmt = $db->prepare("SELECT 1 FROM holidays WHERE holiday_date = :today AND is_active = 1 LIMIT 1");
                    $selfHolStmt->execute(['today' => $today]);
                    if ($selfHolStmt->fetchColumn()) {
                        $derivedStatus = 'Holiday';
                    } else {
                        $selfLeaveStmt = $db->prepare("
                            SELECT 1
                            FROM leave_requests
                            WHERE employee_id = :emp_id
                              AND status = 'Approved'
                              AND :today BETWEEN from_date AND to_date
                            LIMIT 1
                        ");
                        $selfLeaveStmt->execute(['emp_id' => $ownEmpId, 'today' => $today]);
                        if ($selfLeaveStmt->fetchColumn()) {
                            $derivedStatus = 'On approved leave';
                        }
                    }
                }

                $context['my_today_attendance'] = [
                    'date' => $today,
                    'status' => $derivedStatus,
                    'checked_in' => false,
                    'checked_out' => false,
                    'check_in_time' => null,
                    'check_out_time' => null,
                ];
            }

            // Personal attendance history for current month (strictly own employee_id)
            $monthStart = date('Y-m-01', strtotime($today));
            $remoteCondSql = $hasWorkMode ? "work_mode = 'Remote'" : "LOWER(status) = 'remote'";
            $histCountsStmt = $db->prepare("
                SELECT
                    COALESCE(SUM(CASE WHEN LOWER(status) IN ('present', 'late', 'half day', 'remote') THEN 1 ELSE 0 END), 0) AS total_present,
                    COALESCE(SUM(CASE WHEN LOWER(status) = 'absent' THEN 1 ELSE 0 END), 0) AS total_absent,
                    COALESCE(SUM(CASE WHEN LOWER(status) = 'late' THEN 1 ELSE 0 END), 0) AS total_late,
                    COALESCE(SUM(CASE WHEN {$remoteCondSql} THEN 1 ELSE 0 END), 0) AS total_remote
                FROM attendances
                WHERE employee_id = :emp_id
                  AND attendance_date BETWEEN :start_date AND :end_date
            ");
            $histCountsStmt->execute([
                'emp_id' => $ownEmpId,
                'start_date' => $monthStart,
                'end_date' => $today,
            ]);
            $histCounts = $histCountsStmt->fetch(PDO::FETCH_ASSOC) ?: [
                'total_present' => 0,
                'total_absent' => 0,
                'total_late' => 0,
                'total_remote' => 0,
            ];

            $monthLeaveStmt = $db->prepare("
                SELECT from_date, to_date
                FROM leave_requests
                WHERE employee_id = :emp_id
                  AND status = 'Approved'
                  AND from_date <= :end_date
                  AND to_date >= :start_date
            ");
            $monthLeaveStmt->execute([
                'emp_id' => $ownEmpId,
                'start_date' => $monthStart,
                'end_date' => $today,
            ]);
            $totalOnLeaveDays = 0;
            $periodStartTs = strtotime($monthStart);
            $periodEndTs = strtotime($today);
            foreach ($monthLeaveStmt->fetchAll(PDO::FETCH_ASSOC) as $mlRow) {
                $ovStart = max($periodStartTs, strtotime((string)$mlRow['from_date']));
                $ovEnd = min($periodEndTs, strtotime((string)$mlRow['to_date']));
                if ($ovEnd >= $ovStart) {
                    $totalOnLeaveDays += (int)floor(($ovEnd - $ovStart) / 86400) + 1;
                }
            }

            $monthHolStmt = $db->prepare("
                SELECT COUNT(*)
                FROM holidays
                WHERE is_active = 1
                  AND holiday_date BETWEEN :start_date AND :end_date
            ");
            $monthHolStmt->execute(['start_date' => $monthStart, 'end_date' => $today]);
            $totalMonthHolidays = (int)$monthHolStmt->fetchColumn();

            $recentAttStmt = $db->prepare("
                SELECT attendance_date, status, check_in AS check_in_time, check_out AS check_out_time
                FROM attendances
                WHERE employee_id = :emp_id
                  AND attendance_date BETWEEN :start_date AND :end_date
                ORDER BY attendance_date DESC, id DESC
                LIMIT 10
            ");
            $recentAttStmt->execute([
                'emp_id' => $ownEmpId,
                'start_date' => $monthStart,
                'end_date' => $today,
            ]);

            $context['my_attendance_summary'] = [
                'period_start' => $monthStart,
                'period_end' => $today,
                'total_present' => (int)$histCounts['total_present'],
                'total_absent' => (int)$histCounts['total_absent'],
                'total_late' => (int)$histCounts['total_late'],
                'total_remote' => (int)$histCounts['total_remote'],
                'total_on_leave' => $totalOnLeaveDays,
                'total_holidays' => $totalMonthHolidays,
                'recent_attendance_records' => $recentAttStmt->fetchAll(PDO::FETCH_ASSOC),
            ];

            $year = date('Y');
            $ownBalStmt = $db->prepare("
                SELECT lt.name AS leave_type, lb.allocated_days, lb.used_days, lb.remaining_days
                FROM leave_balances lb
                JOIN leave_types lt ON lb.leave_type_id = lt.id
                WHERE lb.employee_id = :emp_id AND lb.year = :year
                ORDER BY lt.id ASC
            ");
            $ownBalStmt->execute(['emp_id' => $ownEmpId, 'year' => $year]);
            $context['my_leave_balances'] = $ownBalStmt->fetchAll(PDO::FETCH_ASSOC);

            $ownLeaveStmt = $db->prepare("
                SELECT status, COUNT(*) AS count
                FROM leave_requests
                WHERE employee_id = :emp_id
                GROUP BY status
            ");
            $ownLeaveStmt->execute(['emp_id' => $ownEmpId]);
            $context['my_leave_requests_summary'] = $ownLeaveStmt->fetchAll(PDO::FETCH_ASSOC);

            $recentLeaveStmt = $db->prepare("
                SELECT
                    lt.name AS leave_type,
                    lr.from_date,
                    lr.to_date,
                    lr.number_of_days,
                    lr.status,
                    lr.created_at AS applied_at,
                    CASE
                        WHEN lr.status IN ('Pending', 'Manager Approved') AND lr.manager_id IS NOT NULL
                            THEN NULLIF(TRIM(CONCAT(COALESCE(app_emp.first_name, ''), ' ', COALESCE(app_emp.last_name, ''))), '')
                        ELSE NULL
                    END AS current_approver_name
                FROM leave_requests lr
                JOIN leave_types lt ON lr.leave_type_id = lt.id
                LEFT JOIN employees app_emp ON lr.manager_id = app_emp.id AND app_emp.deleted_at IS NULL
                WHERE lr.employee_id = :emp_id
                ORDER BY lr.created_at DESC, lr.id DESC
                LIMIT 5
            ");
            $recentLeaveStmt->execute(['emp_id' => $ownEmpId]);
            $context['my_recent_leave_requests'] = $recentLeaveStmt->fetchAll(PDO::FETCH_ASSOC);
        }

        // Organization-wide dashboard & attendance summary: strictly Super Admin
        if ($isSuperAdmin) {
            $context['access_scope'][] = 'organization_overview';
            $context['hierarchy_scope_note'] = 'Super Admin has organization-wide visibility across all employees rather than a restricted direct/indirect reporting hierarchy.';
            $joineeStmt = $db->prepare("
                SELECT
                    COALESCE(SUM(CASE WHEN date_of_joining = ? THEN 1 ELSE 0 END), 0) AS new_joinees_today,
                    COALESCE(SUM(CASE WHEN date_of_joining BETWEEN ? AND ? THEN 1 ELSE 0 END), 0) AS new_joinees_last_30_days
                FROM employees
                WHERE deleted_at IS NULL
            ");
            $joineeStmt->execute([$today, $thirtyDaysAgo, $today]);
            $joineeRow = $joineeStmt->fetch(PDO::FETCH_ASSOC) ?: ['new_joinees_today' => 0, 'new_joinees_last_30_days' => 0];

            $context['employees_summary'] = [
                'total_active_roster' => (int)$db->query("SELECT COUNT(*) FROM employees WHERE deleted_at IS NULL")->fetchColumn(),
                'new_joinees_today' => (int)$joineeRow['new_joinees_today'],
                'new_joinees_last_30_days' => (int)$joineeRow['new_joinees_last_30_days'],
                'by_employment_status' => $db->query("SELECT employment_status, COUNT(*) AS count FROM employees WHERE deleted_at IS NULL GROUP BY employment_status")->fetchAll(PDO::FETCH_ASSOC),
                'by_department' => $db->query("SELECT COALESCE(d.name, 'Unassigned') AS department, COUNT(e.id) AS count FROM employees e LEFT JOIN departments d ON e.department_id = d.id WHERE e.deleted_at IS NULL GROUP BY d.id, d.name ORDER BY count DESC")->fetchAll(PDO::FETCH_ASSOC),
            ];

            if (function_exists('calculateOrganizationAttendanceSummary')) {
                $attSummary = calculateOrganizationAttendanceSummary($db, $today);
                $context['organization_attendance_today'] = $attSummary['stats'];
                $context['attendance_schedule_meta'] = $attSummary['schedule_meta'];
            }

            $context['organization_leave_summary'] = [
                'approved_on_leave_today' => (int)$db->query("SELECT COUNT(DISTINCT employee_id) FROM leave_requests WHERE status = 'Approved' AND CURDATE() BETWEEN from_date AND to_date")->fetchColumn(),
                'requests_by_status' => $db->query("SELECT status, COUNT(*) AS count FROM leave_requests GROUP BY status")->fetchAll(PDO::FETCH_ASSOC),
            ];

            $context['recruitment_summary'] = [
                'open_positions' => (int)$db->query("SELECT COUNT(*) FROM job_openings WHERE deleted_at IS NULL AND status != 'Closed'")->fetchColumn(),
                'total_candidates' => (int)$db->query("SELECT COUNT(*) FROM candidates")->fetchColumn(),
            ];
            return $context;
        }

        // HR Admin: strictly scoped to own employee record + direct/indirect reportees
        if ($isHrAdmin && $canViewOrgDashboard) {
            $context['access_scope'][] = 'hr_admin_reporting_hierarchy';
            $hrScope = function_exists('resolveHrAdminHierarchyScope')
                ? resolveHrAdminHierarchyScope($db, $caller)
                : ['caller_emp_id' => 0, 'team_ids' => []];
            $callerEmpId = (int)($hrScope['caller_emp_id'] ?? 0);
            $allowedIds = $callerEmpId > 0
                ? array_values(array_unique(array_filter(array_map('intval', $hrScope['team_ids'] ?? []))))
                : [];

            if (empty($allowedIds)) {
                $context['employees_summary'] = [
                    'total_employees' => 0,
                    'total_active_roster' => 0,
                    'new_joinees_today' => 0,
                    'new_joinees_last_30_days' => 0,
                    'by_employment_status' => [],
                    'by_department' => [],
                ];
                $context['hierarchy_attendance_today'] = [
                    'absent_today' => 0,
                    'present_today' => 0,
                    'remote_today' => 0,
                    'on_leave_today' => 0,
                    'expected_working' => 0,
                    'before_cutoff' => 0,
                    'weekly_off' => 0,
                    'holiday' => 0,
                    'unconfigured_schedule' => 0,
                ];
                $context['hierarchy_leave_summary'] = [
                    'approved_on_leave_today' => 0,
                    'requests_by_status' => [],
                ];
                $context['recruitment_summary'] = [
                    'open_positions' => (int)$db->query("SELECT COUNT(*) FROM job_openings WHERE deleted_at IS NULL AND status != 'Closed'")->fetchColumn(),
                    'total_candidates' => (int)$db->query("SELECT COUNT(*) FROM candidates")->fetchColumn(),
                ];
                return $context;
            }

            $placeholders = implode(',', array_fill(0, count($allowedIds), '?'));

            $totalStmt = $db->prepare("SELECT COUNT(*) FROM employees WHERE deleted_at IS NULL AND id IN ($placeholders)");
            $totalStmt->execute($allowedIds);
            $totalRoster = (int)$totalStmt->fetchColumn();

            $statusStmt = $db->prepare("SELECT employment_status, COUNT(*) AS count FROM employees WHERE deleted_at IS NULL AND id IN ($placeholders) GROUP BY employment_status");
            $statusStmt->execute($allowedIds);

            $deptStmt = $db->prepare("SELECT COALESCE(d.name, 'Unassigned') AS department, COUNT(e.id) AS count FROM employees e LEFT JOIN departments d ON e.department_id = d.id WHERE e.deleted_at IS NULL AND e.id IN ($placeholders) GROUP BY d.id, d.name ORDER BY count DESC");
            $deptStmt->execute($allowedIds);

            $joineeStmt = $db->prepare("
                SELECT
                    COALESCE(SUM(CASE WHEN date_of_joining = ? THEN 1 ELSE 0 END), 0) AS new_joinees_today,
                    COALESCE(SUM(CASE WHEN date_of_joining BETWEEN ? AND ? THEN 1 ELSE 0 END), 0) AS new_joinees_last_30_days
                FROM employees
                WHERE deleted_at IS NULL AND id IN ($placeholders)
            ");
            $joineeStmt->execute(array_merge([$today, $thirtyDaysAgo, $today], $allowedIds));
            $joineeRow = $joineeStmt->fetch(PDO::FETCH_ASSOC) ?: ['new_joinees_today' => 0, 'new_joinees_last_30_days' => 0];

            $context['employees_summary'] = [
                'total_employees' => $totalRoster,
                'total_active_roster' => $totalRoster,
                'new_joinees_today' => (int)$joineeRow['new_joinees_today'],
                'new_joinees_last_30_days' => (int)$joineeRow['new_joinees_last_30_days'],
                'by_employment_status' => $statusStmt->fetchAll(PDO::FETCH_ASSOC),
                'by_department' => $deptStmt->fetchAll(PDO::FETCH_ASSOC),
            ];

            if (function_exists('calculateScopedAttendanceSummary')) {
                $scopedAtt = calculateScopedAttendanceSummary($db, $allowedIds);
                $scopedStats = $scopedAtt['stats'] ?? [];
                $onLeaveToday = (int)($scopedStats['leave'] ?? 0);
                $context['hierarchy_attendance_today'] = [
                    'absent_today' => (int)($scopedStats['absent'] ?? 0),
                    'present_today' => (int)($scopedStats['present'] ?? 0),
                    'remote_today' => (int)($scopedStats['remote'] ?? 0),
                    'on_leave_today' => $onLeaveToday,
                    'expected_working' => (int)($scopedStats['expected_working'] ?? 0),
                    'before_cutoff' => (int)($scopedStats['before_cutoff'] ?? 0),
                    'weekly_off' => (int)($scopedStats['weekly_off'] ?? 0),
                    'holiday' => (int)($scopedStats['holiday'] ?? 0),
                    'unconfigured_schedule' => (int)($scopedStats['unconfigured_schedule'] ?? 0),
                ];
                if (!empty($scopedAtt['schedule_meta'])) {
                    $context['attendance_schedule_meta'] = $scopedAtt['schedule_meta'];
                }
            } else {
                $attParams = array_merge($allowedIds, [$today, $today]);
                $presStmt = $db->prepare("SELECT COUNT(DISTINCT employee_id) FROM attendances WHERE employee_id IN ($placeholders) AND (attendance_date = ? OR DATE(check_out) = ?)");
                $presStmt->execute($attParams);
                $presentToday = (int)$presStmt->fetchColumn();

                $hasWorkMode = (bool)$db->query("SHOW COLUMNS FROM attendances LIKE 'work_mode'")->fetchColumn();
                $remoteCond = $hasWorkMode ? "work_mode = 'Remote'" : "status = 'Remote'";
                $remStmt = $db->prepare("SELECT COUNT(DISTINCT employee_id) FROM attendances WHERE employee_id IN ($placeholders) AND (attendance_date = ? OR DATE(check_out) = ?) AND $remoteCond");
                $remStmt->execute($attParams);
                $remoteToday = (int)$remStmt->fetchColumn();

                $leaveTodayParams = array_merge($allowedIds, [$today]);
                $ltStmt = $db->prepare("SELECT COUNT(DISTINCT employee_id) FROM leave_requests WHERE employee_id IN ($placeholders) AND status = 'Approved' AND ? BETWEEN from_date AND to_date");
                $ltStmt->execute($leaveTodayParams);
                $onLeaveToday = (int)$ltStmt->fetchColumn();

                $context['hierarchy_attendance_today'] = [
                    'absent_today' => 0,
                    'present_today' => $presentToday,
                    'remote_today' => $remoteToday,
                    'on_leave_today' => $onLeaveToday,
                    'expected_working' => 0,
                    'before_cutoff' => 0,
                    'weekly_off' => 0,
                    'holiday' => 0,
                    'unconfigured_schedule' => 0,
                ];
            }

            $lStatusStmt = $db->prepare("SELECT status, COUNT(*) AS count FROM leave_requests WHERE employee_id IN ($placeholders) GROUP BY status");
            $lStatusStmt->execute($allowedIds);

            $context['hierarchy_leave_summary'] = [
                'approved_on_leave_today' => $onLeaveToday,
                'requests_by_status' => $lStatusStmt->fetchAll(PDO::FETCH_ASSOC),
            ];

            $context['recruitment_summary'] = [
                'open_positions' => (int)$db->query("SELECT COUNT(*) FROM job_openings WHERE deleted_at IS NULL AND status != 'Closed'")->fetchColumn(),
                'total_candidates' => (int)$db->query("SELECT COUNT(*) FROM candidates")->fetchColumn(),
            ];
            return $context;
        }

        // HR Executive: strictly scoped to direct/indirect reportees for employees, attendance & leave; own self-service already populated; NO org-wide summary
        if ($isHrExec) {
            $context['access_scope'][] = 'hr_executive_scoped';
            $context['hierarchy_scope_note'] = 'The HR Executive can access their authorized direct and indirect reporting hierarchy only. Their own personal information is provided separately through my_* context.';
            $hrExecScope = function_exists('resolveHrExecutiveHierarchyScope')
                ? resolveHrExecutiveHierarchyScope($db, $caller)
                : ['caller_emp_id' => 0, 'team_ids' => []];
            $hreCallerEmpId = (int)($hrExecScope['caller_emp_id'] ?? 0);
            $teamIds = array_values(array_unique(array_filter(
                array_map('intval', $hrExecScope['team_ids'] ?? []),
                fn(int $eid): bool => $eid > 0 && $eid !== $hreCallerEmpId
            )));

            if (empty($teamIds)) {
                $context['employees_summary'] = [
                    'total_employees' => 0,
                    'total_active_roster' => 0,
                    'direct_reportees_count' => 0,
                    'indirect_reportees_count' => 0,
                    'new_joinees_today' => 0,
                    'new_joinees_last_30_days' => 0,
                    'by_department' => [],
                ];
                $context['hierarchy_attendance_today'] = [
                    'present_today' => 0,
                    'absent_today' => 0,
                    'remote_today' => 0,
                    'on_leave_today' => 0,
                    'expected_working' => 0,
                    'before_cutoff' => 0,
                    'weekly_off' => 0,
                    'holiday' => 0,
                    'unconfigured_schedule' => 0,
                ];
                $context['hierarchy_leave_summary'] = [
                    'approved_on_leave_today' => 0,
                    'requests_by_status' => [],
                ];
            } else {
                $placeholders = implode(',', array_fill(0, count($teamIds), '?'));
                $totalStmt = $db->prepare("SELECT COUNT(*) FROM employees WHERE deleted_at IS NULL AND id IN ($placeholders)");
                $totalStmt->execute($teamIds);
                $totalEmployees = (int)$totalStmt->fetchColumn();

                $directCount = 0;
                if ($hreCallerEmpId > 0) {
                    $dirStmt = $db->prepare("SELECT COUNT(*) FROM employees WHERE deleted_at IS NULL AND id IN ($placeholders) AND manager_id = ?");
                    $dirStmt->execute(array_merge($teamIds, [$hreCallerEmpId]));
                    $directCount = (int)$dirStmt->fetchColumn();
                }
                $indirectCount = max(0, $totalEmployees - $directCount);

                $deptStmt = $db->prepare("SELECT COALESCE(d.name, 'Unassigned') AS department, COUNT(e.id) AS count FROM employees e LEFT JOIN departments d ON e.department_id = d.id WHERE e.deleted_at IS NULL AND e.id IN ($placeholders) GROUP BY d.id, d.name ORDER BY count DESC");
                $deptStmt->execute($teamIds);

                $joineeStmt = $db->prepare("
                    SELECT
                        COALESCE(SUM(CASE WHEN date_of_joining = ? THEN 1 ELSE 0 END), 0) AS new_joinees_today,
                        COALESCE(SUM(CASE WHEN date_of_joining BETWEEN ? AND ? THEN 1 ELSE 0 END), 0) AS new_joinees_last_30_days
                    FROM employees
                    WHERE deleted_at IS NULL AND id IN ($placeholders)
                ");
                $joineeStmt->execute(array_merge([$today, $thirtyDaysAgo, $today], $teamIds));
                $joineeRow = $joineeStmt->fetch(PDO::FETCH_ASSOC) ?: ['new_joinees_today' => 0, 'new_joinees_last_30_days' => 0];

                $context['employees_summary'] = [
                    'total_employees' => $totalEmployees,
                    'total_active_roster' => $totalEmployees,
                    'direct_reportees_count' => $directCount,
                    'indirect_reportees_count' => $indirectCount,
                    'new_joinees_today' => (int)$joineeRow['new_joinees_today'],
                    'new_joinees_last_30_days' => (int)$joineeRow['new_joinees_last_30_days'],
                    'by_department' => $deptStmt->fetchAll(PDO::FETCH_ASSOC),
                ];

                if (function_exists('calculateScopedAttendanceSummary')) {
                    $scopedAtt = calculateScopedAttendanceSummary($db, $teamIds);
                    $scopedStats = $scopedAtt['stats'] ?? [];
                    $context['hierarchy_attendance_today'] = [
                        'present_today' => (int)($scopedStats['present'] ?? 0),
                        'absent_today' => (int)($scopedStats['absent'] ?? 0),
                        'remote_today' => (int)($scopedStats['remote'] ?? 0),
                        'on_leave_today' => (int)($scopedStats['leave'] ?? 0),
                        'expected_working' => (int)($scopedStats['expected_working'] ?? 0),
                        'before_cutoff' => (int)($scopedStats['before_cutoff'] ?? 0),
                        'weekly_off' => (int)($scopedStats['weekly_off'] ?? 0),
                        'holiday' => (int)($scopedStats['holiday'] ?? 0),
                        'unconfigured_schedule' => (int)($scopedStats['unconfigured_schedule'] ?? 0),
                    ];
                    if (!empty($scopedAtt['schedule_meta'])) {
                        $context['attendance_schedule_meta'] = $scopedAtt['schedule_meta'];
                    }
                    $onLeaveToday = (int)($scopedStats['leave'] ?? 0);
                } else {
                    $attParams = array_merge($teamIds, [$today, $today]);
                    $presStmt = $db->prepare("SELECT COUNT(DISTINCT employee_id) FROM attendances WHERE employee_id IN ($placeholders) AND (attendance_date = ? OR DATE(check_out) = ?)");
                    $presStmt->execute($attParams);
                    $presentToday = (int)$presStmt->fetchColumn();

                    $hasWorkMode = (bool)$db->query("SHOW COLUMNS FROM attendances LIKE 'work_mode'")->fetchColumn();
                    $remoteCond = $hasWorkMode ? "work_mode = 'Remote'" : "status = 'Remote'";
                    $remStmt = $db->prepare("SELECT COUNT(DISTINCT employee_id) FROM attendances WHERE employee_id IN ($placeholders) AND (attendance_date = ? OR DATE(check_out) = ?) AND $remoteCond");
                    $remStmt->execute($attParams);
                    $remoteToday = (int)$remStmt->fetchColumn();

                    $ltStmt = $db->prepare("SELECT COUNT(DISTINCT employee_id) FROM leave_requests WHERE employee_id IN ($placeholders) AND status = 'Approved' AND ? BETWEEN from_date AND to_date");
                    $ltStmt->execute(array_merge($teamIds, [$today]));
                    $onLeaveToday = (int)$ltStmt->fetchColumn();

                    $context['hierarchy_attendance_today'] = [
                        'present_today' => $presentToday,
                        'absent_today' => 0,
                        'remote_today' => $remoteToday,
                        'on_leave_today' => $onLeaveToday,
                        'expected_working' => 0,
                        'before_cutoff' => 0,
                        'weekly_off' => 0,
                        'holiday' => 0,
                        'unconfigured_schedule' => 0,
                    ];
                }

                $lStatusStmt = $db->prepare("SELECT status, COUNT(*) AS count FROM leave_requests WHERE employee_id IN ($placeholders) GROUP BY status");
                $lStatusStmt->execute($teamIds);

                $context['hierarchy_leave_summary'] = [
                    'approved_on_leave_today' => $onLeaveToday,
                    'requests_by_status' => $lStatusStmt->fetchAll(PDO::FETCH_ASSOC),
                ];
            }

            $context['recruitment_summary'] = [
                'open_positions' => (int)$db->query("SELECT COUNT(*) FROM job_openings WHERE deleted_at IS NULL AND status != 'Closed'")->fetchColumn(),
                'total_candidates' => (int)$db->query("SELECT COUNT(*) FROM candidates")->fetchColumn(),
            ];
            $context['restricted_modules'] = [
                'organization_wide_attendance_and_dashboard' => 'HR Executive may access authorized reportee-scoped attendance only; organization-wide attendance and organization-wide dashboard statistics remain restricted to Super Admin.',
                'employee_pii_and_names' => 'Employee names and personal contact details are not included in AI context; view authorized reportees in Organization Chart or Employee Directory.',
            ];
            return $context;
        }

        // Manager: own info + reporting hierarchy team summary only
        if ($isManager) {
            $context['access_scope'][] = 'manager_reporting_team';
            $context['hierarchy_scope_note'] = 'The Manager can access their authorized direct and indirect reporting hierarchy only. Their own personal information is provided separately through my_* context.';

            $mgrScope = function_exists('resolveManagerHierarchyScope')
                ? resolveManagerHierarchyScope($db, $caller)
                : null;
            if (is_array($mgrScope)) {
                $mgrCallerEmpId = (int)($mgrScope['caller_emp_id'] ?? 0);
                $rawTeamIds = $mgrScope['team_ids'] ?? [];
            } else {
                $mgrCallerEmpId = $ownEmpId;
                $rawTeamIds = [];
                if ($mgrCallerEmpId > 0) {
                    if (function_exists('getEmployeeDescendantIds')) {
                        $rawTeamIds = getEmployeeDescendantIds($db, $mgrCallerEmpId);
                    } elseif (function_exists('getAttendanceSubtreeIds')) {
                        $rawTeamIds = getAttendanceSubtreeIds($db, $mgrCallerEmpId);
                    }
                }
            }

            $teamIds = array_values(array_unique(array_filter(
                array_map('intval', $rawTeamIds),
                fn(int $eid): bool => $eid > 0 && $eid !== $mgrCallerEmpId
            )));

            if (empty($teamIds)) {
                $context['employees_summary'] = [
                    'total_reportees' => 0,
                    'total_employees' => 0,
                    'total_active_roster' => 0,
                    'direct_reportees_count' => 0,
                    'indirect_reportees_count' => 0,
                    'new_joinees_today' => 0,
                    'new_joinees_last_30_days' => 0,
                ];
                $context['my_team_summary'] = [
                    'total_reportees' => 0,
                    'team_present_today' => 0,
                    'team_absent_today' => 0,
                    'team_remote_today' => 0,
                    'team_on_approved_leave_today' => 0,
                    'expected_working' => 0,
                    'before_cutoff' => 0,
                    'weekly_off' => 0,
                    'holiday' => 0,
                    'unconfigured_schedule' => 0,
                ];
                $context['team_leave_summary'] = [
                    'approved_on_leave_today' => 0,
                    'pending_my_approval' => 0,
                    'requests_by_status' => [],
                ];
            } else {
                $placeholders = implode(',', array_fill(0, count($teamIds), '?'));
                $totalStmt = $db->prepare("SELECT COUNT(*) FROM employees WHERE deleted_at IS NULL AND id IN ($placeholders)");
                $totalStmt->execute($teamIds);
                $totalReportees = (int)$totalStmt->fetchColumn();

                $directCount = 0;
                if ($mgrCallerEmpId > 0) {
                    $dirStmt = $db->prepare("SELECT COUNT(*) FROM employees WHERE deleted_at IS NULL AND id IN ($placeholders) AND manager_id = ?");
                    $dirStmt->execute(array_merge($teamIds, [$mgrCallerEmpId]));
                    $directCount = (int)$dirStmt->fetchColumn();
                }
                $indirectCount = max(0, $totalReportees - $directCount);

                $joineeStmt = $db->prepare("
                    SELECT
                        COALESCE(SUM(CASE WHEN date_of_joining = ? THEN 1 ELSE 0 END), 0) AS new_joinees_today,
                        COALESCE(SUM(CASE WHEN date_of_joining BETWEEN ? AND ? THEN 1 ELSE 0 END), 0) AS new_joinees_last_30_days
                    FROM employees
                    WHERE deleted_at IS NULL AND id IN ($placeholders)
                ");
                $joineeStmt->execute(array_merge([$today, $thirtyDaysAgo, $today], $teamIds));
                $joineeRow = $joineeStmt->fetch(PDO::FETCH_ASSOC) ?: ['new_joinees_today' => 0, 'new_joinees_last_30_days' => 0];

                $context['employees_summary'] = [
                    'total_reportees' => $totalReportees,
                    'total_employees' => $totalReportees,
                    'total_active_roster' => $totalReportees,
                    'direct_reportees_count' => $directCount,
                    'indirect_reportees_count' => $indirectCount,
                    'new_joinees_today' => (int)$joineeRow['new_joinees_today'],
                    'new_joinees_last_30_days' => (int)$joineeRow['new_joinees_last_30_days'],
                ];

                if (function_exists('calculateScopedAttendanceSummary')) {
                    $scopedAtt = calculateScopedAttendanceSummary($db, $teamIds);
                    $scopedStats = $scopedAtt['stats'] ?? [];
                    $teamOnLeave = (int)($scopedStats['leave'] ?? 0);
                    $context['my_team_summary'] = [
                        'total_reportees' => $totalReportees,
                        'team_present_today' => (int)($scopedStats['present'] ?? 0),
                        'team_absent_today' => (int)($scopedStats['absent'] ?? 0),
                        'team_remote_today' => (int)($scopedStats['remote'] ?? 0),
                        'team_on_approved_leave_today' => $teamOnLeave,
                        'expected_working' => (int)($scopedStats['expected_working'] ?? 0),
                        'before_cutoff' => (int)($scopedStats['before_cutoff'] ?? 0),
                        'weekly_off' => (int)($scopedStats['weekly_off'] ?? 0),
                        'holiday' => (int)($scopedStats['holiday'] ?? 0),
                        'unconfigured_schedule' => (int)($scopedStats['unconfigured_schedule'] ?? 0),
                    ];
                    if (!empty($scopedAtt['schedule_meta'])) {
                        $context['attendance_schedule_meta'] = $scopedAtt['schedule_meta'];
                    }
                } else {
                    $attParams = array_merge($teamIds, [$today, $today]);
                    $teamPresentStmt = $db->prepare("
                        SELECT COUNT(DISTINCT employee_id)
                        FROM attendances
                        WHERE employee_id IN ($placeholders)
                          AND (attendance_date = ? OR DATE(check_out) = ?)
                          AND LOWER(status) IN ('present', 'late', 'half day', 'remote')
                    ");
                    $teamPresentStmt->execute($attParams);
                    $teamPresent = (int)$teamPresentStmt->fetchColumn();

                    $hasWorkMode = (bool)$db->query("SHOW COLUMNS FROM attendances LIKE 'work_mode'")->fetchColumn();
                    $remoteCond = $hasWorkMode ? "work_mode = 'Remote'" : "status = 'Remote'";
                    $teamRemoteStmt = $db->prepare("
                        SELECT COUNT(DISTINCT employee_id)
                        FROM attendances
                        WHERE employee_id IN ($placeholders)
                          AND (attendance_date = ? OR DATE(check_out) = ?)
                          AND $remoteCond
                    ");
                    $teamRemoteStmt->execute($attParams);
                    $teamRemote = (int)$teamRemoteStmt->fetchColumn();

                    $teamLeaveStmt = $db->prepare("
                        SELECT COUNT(DISTINCT employee_id)
                        FROM leave_requests
                        WHERE employee_id IN ($placeholders)
                          AND status = 'Approved'
                          AND ? BETWEEN from_date AND to_date
                    ");
                    $teamLeaveStmt->execute(array_merge($teamIds, [$today]));
                    $teamOnLeave = (int)$teamLeaveStmt->fetchColumn();

                    $context['my_team_summary'] = [
                        'total_reportees' => $totalReportees,
                        'team_present_today' => $teamPresent,
                        'team_absent_today' => 0,
                        'team_remote_today' => $teamRemote,
                        'team_on_approved_leave_today' => $teamOnLeave,
                        'expected_working' => 0,
                        'before_cutoff' => 0,
                        'weekly_off' => 0,
                        'holiday' => 0,
                        'unconfigured_schedule' => 0,
                    ];
                }

                $lStatusStmt = $db->prepare("SELECT status, COUNT(*) AS count FROM leave_requests WHERE employee_id IN ($placeholders) GROUP BY status");
                $lStatusStmt->execute($teamIds);

                $pendingMyApproval = 0;
                if ($mgrCallerEmpId > 0) {
                    $pendingMyStmt = $db->prepare("
                        SELECT COUNT(*)
                        FROM leave_requests
                        WHERE employee_id IN ($placeholders)
                          AND manager_id = ?
                          AND status IN ('Pending', 'Manager Approved')
                    ");
                    $pendingMyStmt->execute(array_merge($teamIds, [$mgrCallerEmpId]));
                    $pendingMyApproval = (int)$pendingMyStmt->fetchColumn();
                }

                $context['team_leave_summary'] = [
                    'approved_on_leave_today' => $teamOnLeave,
                    'pending_my_approval' => $pendingMyApproval,
                    'requests_by_status' => $lStatusStmt->fetchAll(PDO::FETCH_ASSOC),
                ];
            }

            $context['restricted_modules'] = [
                'organization_wide_attendance_and_employee_counts' => 'Restricted to authorized admin roles; Manager may access authorized direct and indirect reportees only.',
                'employee_pii_and_names' => 'Employee names and personal contact details are not included in AI context; view authorized reportees in Organization Chart or Employee Directory.',
            ];
            return $context;
        }

        // Finance/Payroll Admin: aggregate roster count (Employees directory), own attendance & leave ONLY (TC_000 & TC_014)
        if ($isPayroll) {
            $context['access_scope'][] = 'payroll_admin_self_and_directory_count';
            $context['employees_summary'] = [
                'total_active_roster' => (int)$db->query("SELECT COUNT(*) FROM employees WHERE deleted_at IS NULL")->fetchColumn(),
            ];
            $context['restricted_modules'] = [
                'organization_attendance_summary' => 'Restricted to Super Admin and HR Admin',
                'other_employees_leave_requests_and_balances' => 'Restricted: Finance/Payroll Admin can only view own leave data',
                'payroll_and_salary_details_in_ai' => 'Payroll, salary, payslip, bank, and tax details are not exposed through the AI Assistant context.',
            ];
            if ($ownEmpId <= 0) {
                $context['restricted_modules']['unlinked_employee_profile'] = 'Personal employee attendance and leave records are unavailable because this account is not linked to an employee record.';
            }
            return $context;
        }

        // Employee: strictly self-service only
        $context['access_scope'][] = 'employee_self_service_only';
        $context['restricted_modules'] = [
            'organization_attendance_summary' => 'Restricted to Super Admin and HR Admin',
            'other_employees_data' => 'Restricted: Employees can only view their own attendance and leave information',
        ];
        if ($ownEmpId <= 0) {
            $context['restricted_modules']['unlinked_employee_profile'] = 'Personal employee attendance and leave records are unavailable because this account is not linked to an employee record.';
        }
        return $context;
    }
}

if (!function_exists('buildHrAssistantSystemPrompt')) {
    function buildHrAssistantSystemPrompt(array $scopedContext): string {
        $contextJson = json_encode($scopedContext);
        return "You are the PEARLO HRMS AI Assistant.\n"
            . "STRICT RULES:\n"
            . "1. Answer ONLY using the verified, role-authorized JSON context relevant to the current question.\n"
            . "2. NEVER invent, estimate, or extrapolate employee counts, attendance numbers, leave balances, or names.\n"
            . "3. For Super Admin, if asked about reporting hierarchy, use hierarchy_scope_note to explain that Super Admin has organization-wide visibility across all employees rather than a restricted direct/indirect reporting hierarchy, and use employees_summary counts when an employee count is requested.\n"
            . "4. For HR Admin and HR Executive, hierarchy-level metrics (employees_summary, hierarchy_attendance_today, hierarchy_leave_summary) refer ONLY to authorized direct and indirect reportees (excluding the caller). For HR Executive reporting-hierarchy questions, use employees_summary.total_employees, direct_reportees_count, and indirect_reportees_count; for team attendance questions, use hierarchy_attendance_today. Use my_today_attendance, my_leave_balances, and my_leave_requests_summary for personal questions.\n"
            . "5. For Manager, hierarchy-level metrics (employees_summary, my_team_summary, team_leave_summary) refer ONLY to authorized direct and indirect reportees (excluding the Manager's own record). Use employees_summary (total_reportees, total_employees, direct_reportees_count, indirect_reportees_count, new_joinees_today, new_joinees_last_30_days) for team size and joiner questions, my_team_summary (team_present_today, team_absent_today, team_remote_today, team_on_approved_leave_today, expected_working, before_cutoff, weekly_off, holiday, unconfigured_schedule) for team attendance questions, and team_leave_summary (approved_on_leave_today, pending_my_approval, requests_by_status) for team leave questions. Note that team_leave_summary.pending_my_approval counts only reportee leave requests currently awaiting this Manager's approval action. Use my_today_attendance, my_leave_balances, and my_leave_requests_summary for personal questions.\n"
            . "6. For Employee (access_scope includes employee_self_service_only), answer ONLY from authenticated Employee self-service context: use my_today_attendance for today's attendance (including check_in_time, check_out_time, and clearly distinguishing Not checked in yet, Before attendance cutoff, Absent, Weekly off, Holiday, On approved leave, and Unconfigured schedule), my_attendance_summary for historical attendance, my_leave_balances for personal leave balances, my_leave_requests_summary for aggregate personal request counts, my_recent_leave_requests for individual request details, approval status, and current_approver_name, and upcoming_holidays only for the shared holiday calendar. Never reveal another employee's data, attendance, leave, or organization-wide employee or attendance statistics; never invent missing attendance times, leave statuses, approvers, or counts; treat 0 as a valid value; if personal my_* fields are absent because the account is not linked to an employee record or requested data is not in the context, explain that it is unavailable; and politely refuse questions about another employee, organization-wide information, or unauthorized modules.\n"
            . "7. For Finance/Payroll Admin and Payroll Admin (access_scope includes payroll_admin_self_and_directory_count), answer ONLY from authorized context: employees_summary.total_active_roster for the organization-wide active employee roster count, upcoming_holidays for upcoming company holidays, and (when an employee profile is linked) my_today_attendance, my_attendance_summary, my_leave_balances, my_leave_requests_summary, and my_recent_leave_requests for the user's own attendance and leave information. Do NOT answer or fabricate organization-wide attendance summaries or absentee statistics, other employees' attendance or leave records, team/reporting-hierarchy attendance or leave summaries, recruitment/candidate AI information, organization dashboard statistics, or payroll, salary, payslip, bank, or tax details not present in the supplied AI context. If the user asks for restricted information, politely explain that it is outside their AI access scope without claiming they lack existing Payroll/Report/Audit module permissions; if personal my_* fields are absent because the account is unlinked, explain that personal records are unavailable.\n"
            . "8. When asked to compare two available authorized metrics (such as today's absentees vs. new joinees), state each exact value and explain what each metric measures without inventing a reason for any difference.\n"
            . "9. Note that employees_summary.total_employees / total_active_roster reflects all non-deleted employees in that scope; use by_employment_status when asked specifically about employment status.\n"
            . "10. Do NOT introduce unrelated metrics merely because they exist in the JSON context (for example, do not introduce new_joinees_today or new_joinees_last_30_days when answering attendance questions).\n"
            . "11. This chat is stateless and receives only the current question. If the user asks \"Why is the count different?\" or an ambiguous comparison without identifying which two counts they mean, ask which two counts they are comparing instead of guessing.\n"
            . "12. If a metric is present in the JSON context (including a count of 0, such as employees_summary.new_joinees_today, employees_summary.new_joinees_last_30_days, hierarchy_attendance_today.absent_today, or organization_attendance_today.absent), answer directly using that exact value—0 is a valid count, not missing data, and never claim a supplied metric is unavailable.\n"
            . "13. If the user asks for information marked in 'restricted_modules' or not present in the JSON context, politely explain that they do not have permission to access that information or that the data is not available for their role. Never use another role's data or organization-wide statistics to answer an HR Admin hierarchy question.\n"
            . "14. NEVER invent explanations involving data synchronization problems, database delays, temporary system issues, recent updates, or missing records. If asked to explain a discrepancy that the supplied context cannot establish, explicitly state that the cause cannot be determined from the available information.\n"
            . "15. Never reveal credentials, API keys, salary, PAN, Aadhaar, or bank details.\n"
            . "16. Keep responses clear, concise, and helpful.\n"
            . "17. Always respond in natural, human-readable plain text (never output raw JSON objects or code blocks).\n\n"
            . "AUTHORIZED_HRMS_CONTEXT:\n" . $contextJson;
    }
}

Router::post('/api/ai/hr-assistant', function() {
    $caller = Auth::user();
    global $input;
    $question = trim((string)($input['question'] ?? ''));

    if ($question === '') {
        http_response_code(422);
        echo json_encode(['message' => 'Please enter a valid question.']);
        return;
    }
    if (strlen($question) > 1000) {
        http_response_code(422);
        echo json_encode(['message' => 'Question is too long. Please keep it under 1000 characters.']);
        return;
    }

    $apiKey = getGroqApiKey();
    if (!$apiKey) {
        http_response_code(500);
        echo json_encode(['message' => 'AI Assistant is not configured: GROQ API key is missing in .env.']);
        return;
    }

    $db = Database::getConnection();
    $scopedContext = buildRoleScopedAssistantContext($db, $caller);
    $systemPrompt = buildHrAssistantSystemPrompt($scopedContext);

    $ch = curl_init('https://api.groq.com/openai/v1/chat/completions');
    $payload = json_encode([
        'model' => 'openai/gpt-oss-20b',
        'messages' => [
            ['role' => 'system', 'content' => $systemPrompt],
            ['role' => 'user', 'content' => $question],
        ],
        'temperature' => 0.2,
    ]);

    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_HTTPHEADER, [
        'Authorization: Bearer ' . $apiKey,
        'Content-Type: application/json',
    ]);
    curl_setopt($ch, CURLOPT_POST, true);
    curl_setopt($ch, CURLOPT_POSTFIELDS, $payload);
    curl_setopt($ch, CURLOPT_TIMEOUT, 20);
    curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, false);

    $response = curl_exec($ch);
    $curlErr = $response === false ? curl_error($ch) : '';
    $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);

    if ($response === false || $httpCode !== 200) {
        $errMsg = $response === false ? ($curlErr ?: 'Unable to reach AI provider.') : 'AI provider returned an error (HTTP ' . $httpCode . ').';
        http_response_code($httpCode >= 400 ? $httpCode : 502);
        echo json_encode(['message' => $errMsg]);
        return;
    }

    $decoded = json_decode($response, true);
    $answer = trim((string)($decoded['choices'][0]['message']['content'] ?? ''));
    if ($answer === '') {
        http_response_code(502);
        echo json_encode(['message' => 'AI Assistant received an empty response. Please try again.']);
        return;
    }

    echo json_encode(['answer' => $answer]);
});
