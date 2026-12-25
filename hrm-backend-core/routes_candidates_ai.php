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
        $isPayroll = !$isSuperAdmin && !$isHrAdmin && !$isHrExec && ($primaryRole === 'Finance/Payroll Admin' || in_array('Finance/Payroll Admin', $roles, true));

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
            $ownAttStmt = $db->prepare("
                SELECT attendance_date, status, check_in, check_out
                FROM attendances
                WHERE employee_id = :emp_id
                  AND (attendance_date = :today OR check_out IS NULL)
                ORDER BY id DESC
                LIMIT 1
            ");
            $ownAttStmt->execute(['emp_id' => $ownEmpId, 'today' => $today]);
            $ownAtt = $ownAttStmt->fetch(PDO::FETCH_ASSOC);
            $context['my_today_attendance'] = $ownAtt ? [
                'date' => $ownAtt['attendance_date'],
                'status' => $ownAtt['status'],
                'checked_in' => !empty($ownAtt['check_in']),
                'checked_out' => !empty($ownAtt['check_out']),
            ] : ['date' => $today, 'status' => 'Not checked in yet'];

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
        }

        // Organization-wide dashboard & attendance summary: strictly Super Admin
        if ($isSuperAdmin) {
            $context['access_scope'][] = 'organization_overview';
            $context['employees_summary'] = [
                'total_active_roster' => (int)$db->query("SELECT COUNT(*) FROM employees WHERE deleted_at IS NULL")->fetchColumn(),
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
                ? array_values(array_unique(array_merge([$callerEmpId], array_map('intval', $hrScope['team_ids'] ?? []))))
                : [];

            if (empty($allowedIds)) {
                $context['employees_summary'] = [
                    'total_active_roster' => 0,
                    'by_employment_status' => [],
                    'by_department' => [],
                ];
                $context['hierarchy_attendance_today'] = [
                    'present_today' => 0,
                    'remote_today' => 0,
                    'on_leave_today' => 0,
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

            $context['employees_summary'] = [
                'total_active_roster' => $totalRoster,
                'by_employment_status' => $statusStmt->fetchAll(PDO::FETCH_ASSOC),
                'by_department' => $deptStmt->fetchAll(PDO::FETCH_ASSOC),
            ];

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
                'present_today' => $presentToday,
                'remote_today' => $remoteToday,
                'on_leave_today' => $onLeaveToday,
            ];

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

        // HR Executive: strictly scoped to direct/indirect reportees for employees & leave; own self-service already populated; NO org dashboard/attendance summary
        if ($isHrExec) {
            $context['access_scope'][] = 'hr_executive_scoped';
            $hrExecScope = function_exists('resolveHrExecutiveHierarchyScope')
                ? resolveHrExecutiveHierarchyScope($db, $caller)
                : ['caller_emp_id' => 0, 'team_ids' => []];
            $teamIds = array_values(array_unique(array_filter(array_map('intval', $hrExecScope['team_ids'] ?? []))));

            if (empty($teamIds)) {
                $context['employees_summary'] = [
                    'total_active_roster' => 0,
                    'by_department' => [],
                ];
                $context['hierarchy_leave_summary'] = [
                    'approved_on_leave_today' => 0,
                    'requests_by_status' => [],
                ];
            } else {
                $placeholders = implode(',', array_fill(0, count($teamIds), '?'));
                $totalStmt = $db->prepare("SELECT COUNT(*) FROM employees WHERE deleted_at IS NULL AND id IN ($placeholders)");
                $totalStmt->execute($teamIds);
                $deptStmt = $db->prepare("SELECT COALESCE(d.name, 'Unassigned') AS department, COUNT(e.id) AS count FROM employees e LEFT JOIN departments d ON e.department_id = d.id WHERE e.deleted_at IS NULL AND e.id IN ($placeholders) GROUP BY d.id, d.name ORDER BY count DESC");
                $deptStmt->execute($teamIds);

                $context['employees_summary'] = [
                    'total_active_roster' => (int)$totalStmt->fetchColumn(),
                    'by_department' => $deptStmt->fetchAll(PDO::FETCH_ASSOC),
                ];

                $ltStmt = $db->prepare("SELECT COUNT(DISTINCT employee_id) FROM leave_requests WHERE employee_id IN ($placeholders) AND status = 'Approved' AND ? BETWEEN from_date AND to_date");
                $ltStmt->execute(array_merge($teamIds, [$today]));
                $lStatusStmt = $db->prepare("SELECT status, COUNT(*) AS count FROM leave_requests WHERE employee_id IN ($placeholders) GROUP BY status");
                $lStatusStmt->execute($teamIds);

                $context['hierarchy_leave_summary'] = [
                    'approved_on_leave_today' => (int)$ltStmt->fetchColumn(),
                    'requests_by_status' => $lStatusStmt->fetchAll(PDO::FETCH_ASSOC),
                ];
            }

            $context['recruitment_summary'] = [
                'open_positions' => (int)$db->query("SELECT COUNT(*) FROM job_openings WHERE deleted_at IS NULL AND status != 'Closed'")->fetchColumn(),
                'total_candidates' => (int)$db->query("SELECT COUNT(*) FROM candidates")->fetchColumn(),
            ];
            $context['restricted_modules'] = ['organization_dashboard_and_attendance_summary' => 'Restricted to Super Admin and HR Admin'];
            return $context;
        }

        // Manager: own info + reporting hierarchy team summary only
        if ($isManager) {
            $context['access_scope'][] = 'manager_reporting_team';
            $teamIds = [];
            if ($ownEmpId > 0) {
                if (function_exists('getEmployeeDescendantIds')) {
                    $teamIds = getEmployeeDescendantIds($db, $ownEmpId);
                } elseif (function_exists('getAttendanceSubtreeIds')) {
                    $teamIds = getAttendanceSubtreeIds($db, $ownEmpId);
                }
            }
            $teamIds = array_values(array_unique(array_map('intval', $teamIds)));
            if (!empty($teamIds)) {
                $placeholders = implode(',', array_fill(0, count($teamIds), '?'));
                $teamPresentStmt = $db->prepare("
                    SELECT COUNT(DISTINCT employee_id)
                    FROM attendances
                    WHERE employee_id IN ($placeholders)
                      AND (attendance_date = ? OR DATE(check_in) = ? OR DATE(check_out) = ? OR (check_out IS NULL AND check_in IS NOT NULL))
                      AND LOWER(status) IN ('present', 'late', 'half day', 'remote')
                ");
                $teamPresentStmt->execute(array_merge($teamIds, [$today, $today, $today]));
                $teamPresent = (int)$teamPresentStmt->fetchColumn();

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
                    'total_reportees' => count($teamIds),
                    'team_present_today' => $teamPresent,
                    'team_on_approved_leave_today' => $teamOnLeave,
                ];
            } else {
                $context['my_team_summary'] = ['total_reportees' => 0, 'team_present_today' => 0, 'team_on_approved_leave_today' => 0];
            }
            $context['restricted_modules'] = ['organization_wide_attendance_and_employee_counts' => 'Restricted to authorized admin roles'];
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
            ];
            return $context;
        }

        // Employee: strictly self-service only
        $context['access_scope'][] = 'employee_self_service_only';
        $context['restricted_modules'] = [
            'organization_attendance_summary' => 'Restricted to Super Admin and HR Admin',
            'other_employees_data' => 'Restricted: Employees can only view their own attendance and leave information',
        ];
        return $context;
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
    $contextJson = json_encode($scopedContext);

    $systemPrompt = "You are the PEARLO HRMS AI Assistant.\n"
        . "STRICT RULES:\n"
        . "1. Answer ONLY using the verified, role-authorized JSON context provided below.\n"
        . "2. NEVER invent, estimate, or extrapolate employee counts, attendance numbers, leave balances, or names.\n"
        . "3. If the user asks for information marked in 'restricted_modules' or not present in the JSON context, politely explain that they do not have permission to access that information or that the data is not available for their role.\n"
        . "4. Never reveal credentials, API keys, salary, PAN, Aadhaar, or bank details.\n"
        . "5. Keep responses clear, concise, and helpful.\n"
        . "6. Always respond in natural, human-readable plain text (never output raw JSON objects or code blocks).\n\n"
        . "AUTHORIZED_HRMS_CONTEXT:\n" . $contextJson;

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
