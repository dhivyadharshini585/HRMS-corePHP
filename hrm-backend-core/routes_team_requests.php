<?php

/**
 * Team Member Requests (Requisition) Routes
 * Module: routes_team_requests.php
 */

require_once __DIR__ . '/core/Auth.php';
require_once __DIR__ . '/core/Database.php';

// Safe helper to obtain the logged in employee ID across environments
if (!function_exists('getLoggedInEmployeeId')) {
    function getLoggedInEmployeeId($userId, $db) {
        $stmt = $db->prepare("SELECT id FROM employees WHERE user_id = :uid AND deleted_at IS NULL LIMIT 1");
        $stmt->execute([':uid' => $userId]);
        $id = $stmt->fetchColumn();
        if ($id) return (int)$id;

        $userStmt = $db->prepare("SELECT email FROM users WHERE id = :uid LIMIT 1");
        $userStmt->execute([':uid' => $userId]);
        $email = $userStmt->fetchColumn();
        if ($email) {
            $empStmt = $db->prepare("SELECT id FROM employees WHERE email = :email AND deleted_at IS NULL LIMIT 1");
            $empStmt->execute([':email' => $email]);
            $empId = $empStmt->fetchColumn();
            if ($empId) {
                $update = $db->prepare("UPDATE employees SET user_id = :uid WHERE id = :eid");
                $update->execute([':uid' => $userId, ':eid' => $empId]);
                return (int)$empId;
            }
        }
        return null;
    }
}

if (!function_exists('resolveTeamRequestHierarchyHrAdminUserId')) {
    /**
     * Walks employees.manager_id upward from $employeeId to find the first HR Admin's user_id.
     */
    function resolveTeamRequestHierarchyHrAdminUserId(PDO $db, int $employeeId, int $maxDepth = 20): ?int {
        if ($employeeId <= 0) {
            return null;
        }
        $empStmt = $db->prepare("SELECT id, manager_id, user_id, deleted_at FROM employees WHERE id = :id LIMIT 1");
        $roleStmt = $db->prepare("
            SELECT r.name
            FROM roles r
            JOIN model_has_roles mhr ON mhr.role_id = r.id
            WHERE mhr.model_id = :uid AND mhr.model_type = 'App\\\\Models\\\\User'
        ");

        $visited = [$employeeId => true];
        $empStmt->execute([':id' => $employeeId]);
        $curr = $empStmt->fetch(PDO::FETCH_ASSOC);
        if (!$curr || !empty($curr['deleted_at']) || empty($curr['manager_id'])) {
            return null;
        }

        $currMgrId = (int)$curr['manager_id'];
        for ($depth = 0; $depth < $maxDepth && $currMgrId > 0; $depth++) {
            if (isset($visited[$currMgrId])) {
                return null;
            }
            $visited[$currMgrId] = true;

            $empStmt->execute([':id' => $currMgrId]);
            $mgr = $empStmt->fetch(PDO::FETCH_ASSOC);
            if (!$mgr || !empty($mgr['deleted_at'])) {
                return null;
            }

            if (!empty($mgr['user_id'])) {
                $roleStmt->execute([':uid' => (int)$mgr['user_id']]);
                $roles = $roleStmt->fetchAll(PDO::FETCH_COLUMN);
                if (in_array('HR Admin', $roles, true)) {
                    return (int)$mgr['user_id'];
                }
            }

            $currMgrId = !empty($mgr['manager_id']) ? (int)$mgr['manager_id'] : 0;
        }
        return null;
    }
}

if (!function_exists('resolveTeamRequestHierarchyHrExecutiveUserIds')) {
    /**
     * Walks employees.manager_id upward from $employeeId and collects user_ids of any
     * HR Executive nodes in the reporting chain before reaching the first HR Admin or Super Admin.
     *
     * @return int[]
     */
    function resolveTeamRequestHierarchyHrExecutiveUserIds(PDO $db, int $employeeId, int $maxDepth = 20): array {
        if ($employeeId <= 0) {
            return [];
        }
        $empStmt = $db->prepare("SELECT id, manager_id, user_id, deleted_at FROM employees WHERE id = :id LIMIT 1");
        $roleStmt = $db->prepare("
            SELECT r.name
            FROM roles r
            JOIN model_has_roles mhr ON mhr.role_id = r.id
            WHERE mhr.model_id = :uid AND mhr.model_type = 'App\\\\Models\\\\User'
        ");

        $visited = [$employeeId => true];
        $empStmt->execute([':id' => $employeeId]);
        $curr = $empStmt->fetch(PDO::FETCH_ASSOC);
        if (!$curr || !empty($curr['deleted_at']) || empty($curr['manager_id'])) {
            return [];
        }

        $hrExecUserIds = [];
        $currMgrId = (int)$curr['manager_id'];
        for ($depth = 0; $depth < $maxDepth && $currMgrId > 0; $depth++) {
            if (isset($visited[$currMgrId])) {
                break;
            }
            $visited[$currMgrId] = true;

            $empStmt->execute([':id' => $currMgrId]);
            $mgr = $empStmt->fetch(PDO::FETCH_ASSOC);
            if (!$mgr || !empty($mgr['deleted_at'])) {
                break;
            }

            if (!empty($mgr['user_id'])) {
                $uid = (int)$mgr['user_id'];
                $roleStmt->execute([':uid' => $uid]);
                $roles = $roleStmt->fetchAll(PDO::FETCH_COLUMN);
                if (in_array('HR Admin', $roles, true) || in_array('Super Admin', $roles, true)) {
                    break;
                }
                if (in_array('HR Executive', $roles, true)) {
                    $hrExecUserIds[] = $uid;
                }
            }

            $currMgrId = !empty($mgr['manager_id']) ? (int)$mgr['manager_id'] : 0;
        }
        return array_values(array_unique($hrExecUserIds));
    }
}

if (!function_exists('notifyTeamRequestHierarchyStakeholders')) {
    /**
     * Notifies Super Admin, ONLY the first HR Admin in the submitting manager's upward
     * reporting hierarchy, and (when requested) ONLY HR Executives in that reporting chain.
     */
    function notifyTeamRequestHierarchyStakeholders(
        PDO $db,
        int $managerEmpId,
        int $actorUserId,
        string $type,
        string $title,
        string $message,
        int $requestId,
        string $reqCode,
        bool $includeHrExecutive = false
    ): void {
        if (function_exists('notifyUsersByRoles')) {
            notifyUsersByRoles(
                $db,
                ['Super Admin'],
                $type,
                $title,
                $message,
                '/team-requests',
                [$actorUserId],
                ['team_request_id' => $requestId, 'request_code' => $reqCode]
            );
        }

        $notifiedUserIds = [$actorUserId => true];

        $hrAdminUserId = resolveTeamRequestHierarchyHrAdminUserId($db, $managerEmpId);
        if ($hrAdminUserId && !isset($notifiedUserIds[$hrAdminUserId]) && function_exists('createUserNotification')) {
            $notifiedUserIds[$hrAdminUserId] = true;
            createUserNotification(
                $db,
                $hrAdminUserId,
                $type,
                $title,
                $message,
                '/team-requests',
                ['team_request_id' => $requestId, 'request_code' => $reqCode]
            );
        }

        if ($includeHrExecutive && function_exists('createUserNotification')) {
            $hrExecUserIds = resolveTeamRequestHierarchyHrExecutiveUserIds($db, $managerEmpId);
            foreach ($hrExecUserIds as $hreUid) {
                if ($hreUid > 0 && !isset($notifiedUserIds[$hreUid])) {
                    $notifiedUserIds[$hreUid] = true;
                    createUserNotification(
                        $db,
                        $hreUid,
                        $type,
                        $title,
                        $message,
                        '/team-requests',
                        ['team_request_id' => $requestId, 'request_code' => $reqCode]
                    );
                }
            }
        }
    }
}

if (!function_exists('authorizeTeamRequestHrAdminAction')) {
    /**
     * Enforces HR Admin hierarchy isolation on a team_member_requests record.
     * Super Admin retains organization-wide access.
     *
     * @return array{ok:bool, status?:int, message?:string}
     */
    function authorizeTeamRequestHrAdminAction(PDO $db, array $user, int $targetManagerEmpId, bool $allowSelf = false): array {
        $userRoles = array_map('strtolower', $user['roles'] ?? []);
        if (in_array('super admin', $userRoles, true) || in_array('admin', $userRoles, true)) {
            return ['ok' => true];
        }
        if (!in_array('hr admin', $userRoles, true)) {
            return ['ok' => true];
        }

        if (function_exists('authorizeHrAdminTargetEmployee')) {
            return authorizeHrAdminTargetEmployee($db, $user, $targetManagerEmpId, $allowSelf);
        }

        return [
            'ok' => false,
            'status' => 403,
            'message' => 'Forbidden: Request is outside your reporting hierarchy.',
        ];
    }
}

// Decimal-safe helper to validate and normalize DECIMAL(12,2) strings without float conversion
if (!function_exists('validateAndNormalizeDecimal12_2')) {
    function validateAndNormalizeDecimal12_2($value, &$errorMessage) {
        if ($value === null || $value === '') {
            return null;
        }

        if (!is_string($value) && !is_int($value) && !is_float($value)) {
            $errorMessage = 'must be a valid numeric value';
            return false;
        }

        $str = trim((string)$value);
        if ($str === '') {
            return null;
        }

        if (!preg_match('/^\d{1,10}(\.\d{1,2})?$/', $str)) {
            $errorMessage = 'must be a positive decimal value up to 9,999,999,999.99 with at most 2 decimal places';
            return false;
        }

        $parts = explode('.', $str);
        $intPart = ltrim($parts[0], '0');
        if ($intPart === '') {
            $intPart = '0';
        }
        $fracPart = isset($parts[1]) ? str_pad($parts[1], 2, '0', STR_PAD_RIGHT) : '00';

        return $intPart . '.' . $fracPart;
    }
}

// Decimal-safe string comparison: returns -1 if a < b, 0 if a == b, 1 if a > b
if (!function_exists('compareDecimalStrings')) {
    function compareDecimalStrings($a, $b) {
        if (function_exists('bccomp')) {
            return bccomp($a, $b, 2);
        }

        list($intA, $fracA) = explode('.', $a);
        list($intB, $fracB) = explode('.', $b);

        if (strlen($intA) !== strlen($intB)) {
            return strlen($intA) < strlen($intB) ? -1 : 1;
        }

        $cmpInt = strcmp($intA, $intB);
        if ($cmpInt !== 0) {
            return $cmpInt < 0 ? -1 : 1;
        }

        $cmpFrac = strcmp($fracA, $fracB);
        if ($cmpFrac !== 0) {
            return $cmpFrac < 0 ? -1 : 1;
        }

        return 0;
    }
}

// Helper to fetch full request details after status updates
if (!function_exists('fetchTeamRequestById')) {
    function fetchTeamRequestById($id, $db) {
        $stmt = $db->prepare("
            SELECT
                tmr.*,
                CONCAT(e.first_name, ' ', e.last_name) AS manager_name,
                e.employee_code AS manager_code,
                e.email AS manager_email,
                d.name AS department_name,
                des.title AS designation_title,
                u.name AS reviewer_name,
                jo.job_code,
                jo.title AS job_opening_title
            FROM team_member_requests tmr
            JOIN employees e ON tmr.manager_employee_id = e.id
            JOIN departments d ON tmr.department_id = d.id
            LEFT JOIN designations des ON tmr.designation_id = des.id
            LEFT JOIN users u ON tmr.reviewed_by = u.id
            LEFT JOIN job_openings jo ON tmr.job_opening_id = jo.id
            WHERE tmr.id = :id
            LIMIT 1
        ");
        $stmt->execute([':id' => (int)$id]);
        return $stmt->fetch(PDO::FETCH_ASSOC);
    }
}

// -------------------------------------------------------------
// POST /api/team-requests - Submit Team Member Request
// -------------------------------------------------------------
Router::post('/api/team-requests', function() {
    $userId = Auth::authenticate();
    $user = Auth::resolveUser($userId);

    if (!$user) {
        http_response_code(401);
        echo json_encode(['error' => 'Unauthenticated']);
        exit;
    }

    $userRoles = array_map('strtolower', $user['roles'] ?? []);
    $allowedRoles = ['admin', 'super admin', 'hr admin', 'manager'];
    $hasRole = false;
    foreach ($userRoles as $r) {
        if (in_array($r, $allowedRoles, true)) {
            $hasRole = true;
            break;
        }
    }

    if (!$hasRole) {
        http_response_code(403);
        echo json_encode(['message' => 'Forbidden: Only managers and administrators can submit team requests']);
        exit;
    }

    $isHrOrAdmin = false;
    foreach ($userRoles as $r) {
        if (in_array($r, ['admin', 'super admin', 'hr admin'], true)) {
            $isHrOrAdmin = true;
            break;
        }
    }

    $db = Database::getConnection();

    $managerEmpId = $user['employee_id'] ?? getLoggedInEmployeeId($user['user_id'], $db);
    if (!$managerEmpId) {
        http_response_code(404);
        echo json_encode(['message' => 'Active employee profile not found for current user']);
        exit;
    }

    $empStmt = $db->prepare("SELECT id, department_id, employment_status FROM employees WHERE id = :id AND deleted_at IS NULL LIMIT 1");
    $empStmt->execute([':id' => $managerEmpId]);
    $emp = $empStmt->fetch(PDO::FETCH_ASSOC);

    if (!$emp || strtolower($emp['employment_status'] ?? '') !== 'active') {
        http_response_code(403);
        echo json_encode(['message' => 'Forbidden: Requester profile is inactive or suspended']);
        exit;
    }

    $inputJSON = file_get_contents('php://input');
    $input = json_decode($inputJSON, true) ?: [];

    $errors = [];

    if (!$isHrOrAdmin) {
        if (!empty($input['department_id']) && (int)$input['department_id'] !== (int)$emp['department_id']) {
            http_response_code(403);
            echo json_encode(['message' => 'Managers can only submit requests for their own department']);
            exit;
        }
        $departmentId = (int)$emp['department_id'];
    } else {
        $departmentId = !empty($input['department_id']) ? (int)$input['department_id'] : (int)$emp['department_id'];
    }

    if (empty($departmentId)) {
        $errors['department_id'] = 'Department is required';
    } else {
        $deptCheck = $db->prepare("SELECT id FROM departments WHERE id = :id LIMIT 1");
        $deptCheck->execute([':id' => $departmentId]);
        if (!$deptCheck->fetch()) {
            $errors['department_id'] = 'Selected department does not exist';
        }
    }

    $designationId = !empty($input['designation_id']) ? (int)$input['designation_id'] : null;
    if ($designationId !== null) {
        $desCheck = $db->prepare("SELECT id FROM designations WHERE id = :id LIMIT 1");
        $desCheck->execute([':id' => $designationId]);
        if (!$desCheck->fetch()) {
            $errors['designation_id'] = 'Selected designation does not exist';
        }
    }

    $openingsCount = isset($input['openings_count']) ? (int)$input['openings_count'] : 1;
    if ($openingsCount < 1 || $openingsCount > 50) {
        $errors['openings_count'] = 'Openings count must be between 1 and 50';
    }

    $allowedEmploymentTypes = ['Full-time', 'Part-time', 'Contract', 'Internship'];
    $employmentType = !empty($input['employment_type']) ? trim($input['employment_type']) : 'Full-time';
    if (!in_array($employmentType, $allowedEmploymentTypes, true)) {
        $errors['employment_type'] = 'Employment type must be one of: ' . implode(', ', $allowedEmploymentTypes);
    }

    $experienceLevel = !empty($input['experience_level']) ? trim($input['experience_level']) : null;
    if ($experienceLevel !== null && strlen($experienceLevel) > 50) {
        $errors['experience_level'] = 'Experience level cannot exceed 50 characters';
    }

    $skillsRequired = !empty($input['skills_required']) ? trim($input['skills_required']) : null;

    $salaryMin = null;
    $salaryMax = null;

    if (array_key_exists('salary_min', $input)) {
        $errMin = '';
        $normMin = validateAndNormalizeDecimal12_2($input['salary_min'], $errMin);
        if ($normMin === false) {
            $errors['salary_min'] = 'salary_min ' . $errMin;
        } else {
            $salaryMin = $normMin;
        }
    }

    if (array_key_exists('salary_max', $input)) {
        $errMax = '';
        $normMax = validateAndNormalizeDecimal12_2($input['salary_max'], $errMax);
        if ($normMax === false) {
            $errors['salary_max'] = 'salary_max ' . $errMax;
        } else {
            $salaryMax = $normMax;
        }
    }

    if ($salaryMin !== null && $salaryMax !== null && !isset($errors['salary_min']) && !isset($errors['salary_max'])) {
        if (compareDecimalStrings($salaryMin, $salaryMax) > 0) {
            $errors['salary_max'] = 'salary_max must be greater than or equal to salary_min';
        }
    }

    $justification = !empty($input['business_justification']) ? trim($input['business_justification']) : '';
    if ($justification === '') {
        $errors['business_justification'] = 'Business justification is required';
    }

    $allowedUrgency = ['Low', 'Medium', 'High', 'Critical'];
    $urgency = !empty($input['urgency']) ? trim($input['urgency']) : 'Medium';
    if (!in_array($urgency, $allowedUrgency, true)) {
        $errors['urgency'] = 'Urgency must be one of: ' . implode(', ', $allowedUrgency);
    }

    if (!empty($errors)) {
        http_response_code(422);
        echo json_encode(['errors' => $errors]);
        exit;
    }

    $maxAttempts = 3;
    $insertedId = null;

    for ($attempt = 0; $attempt < $maxAttempts; $attempt++) {
        $requestCode = 'TMR-' . date('Ymd') . '-' . strtoupper(substr(bin2hex(random_bytes(3)), 0, 4));

        try {
            $db->beginTransaction();

            $insertSql = "INSERT INTO team_member_requests (
                request_code,
                manager_employee_id,
                department_id,
                designation_id,
                openings_count,
                employment_type,
                experience_level,
                skills_required,
                salary_min,
                salary_max,
                business_justification,
                urgency,
                status
            ) VALUES (
                :request_code,
                :manager_emp_id,
                :department_id,
                :designation_id,
                :openings_count,
                :employment_type,
                :experience_level,
                :skills_required,
                :salary_min,
                :salary_max,
                :justification,
                :urgency,
                'Pending'
            )";

            $stmt = $db->prepare($insertSql);
            $stmt->execute([
                ':request_code'     => $requestCode,
                ':manager_emp_id'   => $managerEmpId,
                ':department_id'    => $departmentId,
                ':designation_id'   => $designationId,
                ':openings_count'   => $openingsCount,
                ':employment_type'  => $employmentType,
                ':experience_level' => $experienceLevel,
                ':skills_required'  => $skillsRequired,
                ':salary_min'       => $salaryMin,
                ':salary_max'       => $salaryMax,
                ':justification'    => $justification,
                ':urgency'          => $urgency
            ]);

            $insertedId = (int)$db->lastInsertId();
            $db->commit();
            break;
        } catch (PDOException $e) {
            if ($db->inTransaction()) {
                $db->rollBack();
            }

            if ($e->getCode() == 23000 && strpos($e->getMessage(), 'uniq_tmr_request_code') !== false) {
                if ($attempt < $maxAttempts - 1) {
                    continue;
                }
            }

            http_response_code(500);
            echo json_encode(['message' => 'Unable to submit team member request']);
            exit;
        }
    }

    if (!$insertedId) {
        http_response_code(500);
        echo json_encode(['message' => 'Unable to generate unique request code. Please try again.']);
        exit;
    }

    $newRecord = fetchTeamRequestById($insertedId, $db);

    $mgrName = trim((string)($newRecord['manager_name'] ?? 'A manager'));
    $reqCode = (string)($newRecord['request_code'] ?? ('#' . $insertedId));
    notifyTeamRequestHierarchyStakeholders(
        $db,
        (int)$managerEmpId,
        (int)$user['user_id'],
        'team_request_submitted',
        'New Team Member Request',
        "A new team member request ({$reqCode}) has been submitted by {$mgrName}.",
        (int)$insertedId,
        $reqCode,
        true
    );

    http_response_code(201);
    echo json_encode([
        'message' => 'Team member request submitted successfully',
        'data'    => $newRecord
    ]);
    exit;
});

// -------------------------------------------------------------
// PUT /api/team-requests/{id}/request-info - HR Requests Clarification
// Allowed: Super Admin, HR Admin, HR Executive
// -------------------------------------------------------------
Router::put('/api/team-requests/{id}/request-info', function($id) {
    $userId = Auth::authenticate();
    $user = Auth::resolveUser($userId);

    if (!$user) {
        http_response_code(401);
        echo json_encode(['error' => 'Unauthenticated']);
        exit;
    }

    $userRoles = array_map('strtolower', $user['roles'] ?? []);
    $allowedRoles = ['admin', 'super admin', 'hr admin', 'hr executive'];
    $authorized = false;
    foreach ($userRoles as $r) {
        if (in_array($r, $allowedRoles, true)) {
            $authorized = true;
            break;
        }
    }

    if (!$authorized) {
        http_response_code(403);
        echo json_encode(['message' => 'Forbidden: Only HR personnel can request information']);
        exit;
    }

    $input = json_decode(file_get_contents('php://input'), true) ?: [];
    $message = trim($input['clarification_notes'] ?? $input['message'] ?? $input['remarks'] ?? '');

    if ($message === '') {
        http_response_code(422);
        echo json_encode(['errors' => ['clarification_notes' => 'Clarification message is required']]);
        exit;
    }

    if (strlen($message) > 2000) {
        http_response_code(422);
        echo json_encode(['errors' => ['clarification_notes' => 'Clarification message cannot exceed 2000 characters']]);
        exit;
    }

    $db = Database::getConnection();
    $id = (int)$id;

    $existing = $db->prepare("SELECT id, manager_employee_id, status, clarification_notes FROM team_member_requests WHERE id = :id");
    $existing->execute([':id' => $id]);
    $rec = $existing->fetch(PDO::FETCH_ASSOC);

    if (!$rec) {
        http_response_code(404);
        echo json_encode(['message' => 'Team member request not found']);
        exit;
    }

    $isSuperAdmin = !empty(array_intersect(['admin', 'super admin'], $userRoles));
    $isHrAdmin = !$isSuperAdmin && in_array('hr admin', $userRoles, true);
    if ($isSuperAdmin) {
        // Super Admin retains unrestricted behavior
    } elseif ($isHrAdmin) {
        $hrCheck = authorizeTeamRequestHrAdminAction($db, $user, (int)$rec['manager_employee_id'], false);
        if (!$hrCheck['ok']) {
            http_response_code(403);
            echo json_encode(['message' => $hrCheck['message']]);
            exit;
        }
    } else {
        // HR Executive must pass hierarchy authorization for target manager_employee_id (allowSelf = false)
        $hreCheck = function_exists('authorizeHrExecutiveTargetEmployee')
            ? authorizeHrExecutiveTargetEmployee($db, $user, (int)$rec['manager_employee_id'], false)
            : ['ok' => false, 'status' => 403, 'message' => 'Unauthorized: Employee is outside your reporting hierarchy.'];
        if (!$hreCheck['ok']) {
            http_response_code(403);
            echo json_encode(['message' => $hreCheck['message']]);
            exit;
        }
    }

    if ($rec['status'] !== 'Pending') {
        http_response_code(409);
        echo json_encode(['message' => "Request cannot be transitioned to 'Needs Information' from status '{$rec['status']}'"]);
        exit;
    }

    $timestamp = date('Y-m-d H:i:s');
    $formattedNotes = ($rec['clarification_notes'] ? $rec['clarification_notes'] . "\n\n" : "") .
                      "[$timestamp HR Query]: " . $message;

    $stmt = $db->prepare("
        UPDATE team_member_requests
        SET status = 'Needs Information',
            clarification_notes = :notes,
            reviewed_by = :reviewer_id,
            reviewed_at = NOW(),
            reviewer_remarks = :remarks
        WHERE id = :id AND status = 'Pending'
    ");

    $stmt->execute([
        ':notes'       => $formattedNotes,
        ':reviewer_id' => $user['user_id'],
        ':remarks'     => $message,
        ':id'          => $id
    ]);

    if ($stmt->rowCount() === 0) {
        http_response_code(409);
        echo json_encode(['message' => 'Request was modified by another process or is no longer in Pending status']);
        exit;
    }

    $updated = fetchTeamRequestById($id, $db);
    if (function_exists('createUserNotification') && function_exists('getNotificationEmployeeUserInfo') && !empty($updated['manager_employee_id'])) {
        $mgrInfo = getNotificationEmployeeUserInfo($db, (int)$updated['manager_employee_id']);
        if ($mgrInfo && !empty($mgrInfo['user_id'])) {
            $reqCode = (string)($updated['request_code'] ?? ('#' . $id));
            createUserNotification(
                $db,
                (int)$mgrInfo['user_id'],
                'team_request_info_requested',
                'Clarification Requested on Team Request',
                "HR requested additional information for team member request {$reqCode}.",
                '/team-requests',
                ['team_request_id' => (int)$id, 'request_code' => $reqCode]
            );
        }
    }
    echo json_encode([
        'message' => 'Clarification requested successfully',
        'data'    => $updated
    ]);
    exit;
});

// -------------------------------------------------------------
// PUT /api/team-requests/{id}/approve - HR Approves Requisition
// Allowed: Super Admin, HR Admin only
// -------------------------------------------------------------
Router::put('/api/team-requests/{id}/approve', function($id) {
    $userId = Auth::authenticate();
    $user = Auth::resolveUser($userId);

    if (!$user) {
        http_response_code(401);
        echo json_encode(['error' => 'Unauthenticated']);
        exit;
    }

    $userRoles = array_map('strtolower', $user['roles'] ?? []);
    $allowedRoles = ['admin', 'super admin', 'hr admin'];
    $authorized = false;
    foreach ($userRoles as $r) {
        if (in_array($r, $allowedRoles, true)) {
            $authorized = true;
            break;
        }
    }

    if (!$authorized) {
        http_response_code(403);
        echo json_encode(['message' => 'Forbidden: Only HR Administrators can approve requests']);
        exit;
    }

    $input = json_decode(file_get_contents('php://input'), true) ?: [];
    $remarks = isset($input['reviewer_remarks']) ? trim($input['reviewer_remarks']) : null;

    if ($remarks !== null && strlen($remarks) > 2000) {
        http_response_code(422);
        echo json_encode(['errors' => ['reviewer_remarks' => 'Reviewer remarks cannot exceed 2000 characters']]);
        exit;
    }

    $db = Database::getConnection();
    $id = (int)$id;

    $existing = $db->prepare("SELECT id, manager_employee_id, status FROM team_member_requests WHERE id = :id");
    $existing->execute([':id' => $id]);
    $rec = $existing->fetch(PDO::FETCH_ASSOC);

    if (!$rec) {
        http_response_code(404);
        echo json_encode(['message' => 'Team member request not found']);
        exit;
    }

    $hrCheck = authorizeTeamRequestHrAdminAction($db, $user, (int)$rec['manager_employee_id'], false);
    if (!$hrCheck['ok']) {
        http_response_code(403);
        echo json_encode(['message' => $hrCheck['message']]);
        exit;
    }

    if (!in_array($rec['status'], ['Pending', 'Needs Information'], true)) {
        http_response_code(409);
        echo json_encode(['message' => "Request cannot be approved from status '{$rec['status']}'"]);
        exit;
    }

    $stmt = $db->prepare("
        UPDATE team_member_requests
        SET status = 'Approved',
            reviewed_by = :reviewer_id,
            reviewed_at = NOW(),
            reviewer_remarks = :remarks
        WHERE id = :id AND status IN ('Pending', 'Needs Information')
    ");

    $stmt->execute([
        ':reviewer_id' => $user['user_id'],
        ':remarks'     => $remarks,
        ':id'          => $id
    ]);

    if ($stmt->rowCount() === 0) {
        http_response_code(409);
        echo json_encode(['message' => 'Request was modified by another process. Please refresh and try again.']);
        exit;
    }

    $updated = fetchTeamRequestById($id, $db);
    if (function_exists('createUserNotification') && function_exists('getNotificationEmployeeUserInfo') && !empty($updated['manager_employee_id'])) {
        $mgrInfo = getNotificationEmployeeUserInfo($db, (int)$updated['manager_employee_id']);
        if ($mgrInfo && !empty($mgrInfo['user_id'])) {
            $reqCode = (string)($updated['request_code'] ?? ('#' . $id));
            createUserNotification(
                $db,
                (int)$mgrInfo['user_id'],
                'team_request_approved',
                'Team Member Request Approved',
                "Your team member request {$reqCode} has been approved.",
                '/team-requests',
                ['team_request_id' => (int)$id, 'request_code' => $reqCode]
            );
        }
    }
    echo json_encode([
        'message' => 'Team member request approved successfully',
        'data'    => $updated
    ]);
    exit;
});

// -------------------------------------------------------------
// PUT /api/team-requests/{id}/reject - HR Rejects Requisition
// Allowed: Super Admin, HR Admin only
// -------------------------------------------------------------
Router::put('/api/team-requests/{id}/reject', function($id) {
    $userId = Auth::authenticate();
    $user = Auth::resolveUser($userId);

    if (!$user) {
        http_response_code(401);
        echo json_encode(['error' => 'Unauthenticated']);
        exit;
    }

    $userRoles = array_map('strtolower', $user['roles'] ?? []);
    $allowedRoles = ['admin', 'super admin', 'hr admin'];
    $authorized = false;
    foreach ($userRoles as $r) {
        if (in_array($r, $allowedRoles, true)) {
            $authorized = true;
            break;
        }
    }

    if (!$authorized) {
        http_response_code(403);
        echo json_encode(['message' => 'Forbidden: Only HR Administrators can reject requests']);
        exit;
    }

    $input = json_decode(file_get_contents('php://input'), true) ?: [];
    $remarks = trim($input['reviewer_remarks'] ?? $input['reason'] ?? '');

    if ($remarks === '') {
        http_response_code(422);
        echo json_encode(['errors' => ['reviewer_remarks' => 'Rejection reason is required']]);
        exit;
    }

    if (strlen($remarks) > 2000) {
        http_response_code(422);
        echo json_encode(['errors' => ['reviewer_remarks' => 'Rejection reason cannot exceed 2000 characters']]);
        exit;
    }

    $db = Database::getConnection();
    $id = (int)$id;

    $existing = $db->prepare("SELECT id, manager_employee_id, status FROM team_member_requests WHERE id = :id");
    $existing->execute([':id' => $id]);
    $rec = $existing->fetch(PDO::FETCH_ASSOC);

    if (!$rec) {
        http_response_code(404);
        echo json_encode(['message' => 'Team member request not found']);
        exit;
    }

    $hrCheck = authorizeTeamRequestHrAdminAction($db, $user, (int)$rec['manager_employee_id'], false);
    if (!$hrCheck['ok']) {
        http_response_code(403);
        echo json_encode(['message' => $hrCheck['message']]);
        exit;
    }

    if (!in_array($rec['status'], ['Pending', 'Needs Information'], true)) {
        http_response_code(409);
        echo json_encode(['message' => "Request cannot be rejected from status '{$rec['status']}'"]);
        exit;
    }

    $stmt = $db->prepare("
        UPDATE team_member_requests
        SET status = 'Rejected',
            reviewed_by = :reviewer_id,
            reviewed_at = NOW(),
            reviewer_remarks = :remarks
        WHERE id = :id AND status IN ('Pending', 'Needs Information')
    ");

    $stmt->execute([
        ':reviewer_id' => $user['user_id'],
        ':remarks'     => $remarks,
        ':id'          => $id
    ]);

    if ($stmt->rowCount() === 0) {
        http_response_code(409);
        echo json_encode(['message' => 'Request was modified by another process. Please refresh and try again.']);
        exit;
    }

    $updated = fetchTeamRequestById($id, $db);
    if (function_exists('createUserNotification') && function_exists('getNotificationEmployeeUserInfo') && !empty($updated['manager_employee_id'])) {
        $mgrInfo = getNotificationEmployeeUserInfo($db, (int)$updated['manager_employee_id']);
        if ($mgrInfo && !empty($mgrInfo['user_id'])) {
            $reqCode = (string)($updated['request_code'] ?? ('#' . $id));
            createUserNotification(
                $db,
                (int)$mgrInfo['user_id'],
                'team_request_rejected',
                'Team Member Request Rejected',
                "Your team member request {$reqCode} has been rejected.",
                '/team-requests',
                ['team_request_id' => (int)$id, 'request_code' => $reqCode]
            );
        }
    }
    echo json_encode([
        'message' => 'Team member request rejected',
        'data'    => $updated
    ]);
    exit;
});

// -------------------------------------------------------------
// PUT /api/team-requests/{id}/resubmit - Manager Resubmits Clarification
// Allowed: Original Requesting Manager Only
// -------------------------------------------------------------
Router::put('/api/team-requests/{id}/resubmit', function($id) {
    $userId = Auth::authenticate();
    $user = Auth::resolveUser($userId);

    if (!$user) {
        http_response_code(401);
        echo json_encode(['error' => 'Unauthenticated']);
        exit;
    }

    $db = Database::getConnection();
    $managerEmpId = $user['employee_id'] ?? getLoggedInEmployeeId($user['user_id'], $db);

    if (!$managerEmpId) {
        http_response_code(404);
        echo json_encode(['message' => 'Active employee profile not found for current user']);
        exit;
    }

    $input = json_decode(file_get_contents('php://input'), true) ?: [];
    $response = trim($input['clarification_response'] ?? $input['response'] ?? $input['clarification_notes'] ?? '');

    if ($response === '') {
        http_response_code(422);
        echo json_encode(['errors' => ['clarification_response' => 'Clarification response is required']]);
        exit;
    }

    if (strlen($response) > 2000) {
        http_response_code(422);
        echo json_encode(['errors' => ['clarification_response' => 'Clarification response cannot exceed 2000 characters']]);
        exit;
    }

    $id = (int)$id;

    $existing = $db->prepare("SELECT id, manager_employee_id, status, clarification_notes FROM team_member_requests WHERE id = :id");
    $existing->execute([':id' => $id]);
    $rec = $existing->fetch(PDO::FETCH_ASSOC);

    if (!$rec) {
        http_response_code(404);
        echo json_encode(['message' => 'Team member request not found']);
        exit;
    }

    if ((int)$rec['manager_employee_id'] !== (int)$managerEmpId) {
        http_response_code(403);
        echo json_encode(['message' => 'Forbidden: You can only resubmit clarification for your own request']);
        exit;
    }

    if ($rec['status'] !== 'Needs Information') {
        http_response_code(409);
        echo json_encode(['message' => "Request cannot be resubmitted from status '{$rec['status']}'. It must be in 'Needs Information' status."]);
        exit;
    }

    $timestamp = date('Y-m-d H:i:s');
    $updatedNotes = ($rec['clarification_notes'] ? $rec['clarification_notes'] . "\n\n" : "") .
                    "[$timestamp Manager Response]: " . $response;

    $stmt = $db->prepare("
        UPDATE team_member_requests
        SET status = 'Pending',
            clarification_notes = :notes
        WHERE id = :id AND manager_employee_id = :mgr_emp_id AND status = 'Needs Information'
    ");

    $stmt->execute([
        ':notes'      => $updatedNotes,
        ':id'         => $id,
        ':mgr_emp_id' => $managerEmpId
    ]);

    if ($stmt->rowCount() === 0) {
        http_response_code(409);
        echo json_encode(['message' => 'Request was modified by another process. Please refresh and try again.']);
        exit;
    }

    $updated = fetchTeamRequestById($id, $db);
    $mgrName = trim((string)($updated['manager_name'] ?? 'A manager'));
    $reqCode = (string)($updated['request_code'] ?? ('#' . $id));
    notifyTeamRequestHierarchyStakeholders(
        $db,
        (int)$managerEmpId,
        (int)$user['user_id'],
        'team_request_resubmitted',
        'Team Request Clarification Resubmitted',
        "{$mgrName} resubmitted clarification for team member request {$reqCode}.",
        (int)$id,
        $reqCode,
        true
    );
    echo json_encode([
        'message' => 'Clarification resubmitted successfully. Request returned to Pending status.',
        'data'    => $updated
    ]);
    exit;
});

// -------------------------------------------------------------
// PUT /api/team-requests/{id}/cancel - Manager Cancels Requisition
// Allowed: Original Requesting Manager Only
// -------------------------------------------------------------
Router::put('/api/team-requests/{id}/cancel', function($id) {
    $userId = Auth::authenticate();
    $user = Auth::resolveUser($userId);

    if (!$user) {
        http_response_code(401);
        echo json_encode(['error' => 'Unauthenticated']);
        exit;
    }

    $db = Database::getConnection();
    $managerEmpId = $user['employee_id'] ?? getLoggedInEmployeeId($user['user_id'], $db);

    if (!$managerEmpId) {
        http_response_code(404);
        echo json_encode(['message' => 'Active employee profile not found for current user']);
        exit;
    }

    $input = json_decode(file_get_contents('php://input'), true) ?: [];
    $reason = trim($input['reason'] ?? $input['cancellation_reason'] ?? $input['remarks'] ?? '');

    if ($reason === '') {
        http_response_code(422);
        echo json_encode(['errors' => ['reason' => 'Cancellation reason is required']]);
        exit;
    }

    if (strlen($reason) > 2000) {
        http_response_code(422);
        echo json_encode(['errors' => ['reason' => 'Cancellation reason cannot exceed 2000 characters']]);
        exit;
    }

    $id = (int)$id;

    $existing = $db->prepare("SELECT id, manager_employee_id, status, reviewer_remarks FROM team_member_requests WHERE id = :id");
    $existing->execute([':id' => $id]);
    $rec = $existing->fetch(PDO::FETCH_ASSOC);

    if (!$rec) {
        http_response_code(404);
        echo json_encode(['message' => 'Team member request not found']);
        exit;
    }

    if ((int)$rec['manager_employee_id'] !== (int)$managerEmpId) {
        http_response_code(403);
        echo json_encode(['message' => 'Forbidden: You can only cancel your own request']);
        exit;
    }

    if (!in_array($rec['status'], ['Pending', 'Needs Information'], true)) {
        http_response_code(409);
        echo json_encode(['message' => "Request cannot be cancelled from status '{$rec['status']}'"]);
        exit;
    }

    $cancellationEntry = "[Cancelled by Manager]: " . $reason;
    $formattedRemarks = !empty($rec['reviewer_remarks'])
        ? $rec['reviewer_remarks'] . "\n\n" . $cancellationEntry
        : $cancellationEntry;

    $stmt = $db->prepare("
        UPDATE team_member_requests
        SET status = 'Cancelled',
            reviewer_remarks = :remarks
        WHERE id = :id AND manager_employee_id = :mgr_emp_id AND status IN ('Pending', 'Needs Information')
    ");

    $stmt->execute([
        ':remarks'    => $formattedRemarks,
        ':id'         => $id,
        ':mgr_emp_id' => $managerEmpId
    ]);

    if ($stmt->rowCount() === 0) {
        http_response_code(409);
        echo json_encode(['message' => 'Request was modified by another process. Please refresh and try again.']);
        exit;
    }

    $updated = fetchTeamRequestById($id, $db);
    $mgrName = trim((string)($updated['manager_name'] ?? 'A manager'));
    $reqCode = (string)($updated['request_code'] ?? ('#' . $id));
    notifyTeamRequestHierarchyStakeholders(
        $db,
        (int)$managerEmpId,
        (int)$user['user_id'],
        'team_request_cancelled',
        'Team Member Request Cancelled',
        "Team member request {$reqCode} was cancelled by {$mgrName}.",
        (int)$id,
        $reqCode,
        false
    );
    echo json_encode([
        'message' => 'Team member request cancelled successfully',
        'data'    => $updated
    ]);
    exit;
});

// -------------------------------------------------------------
// GET /api/team-requests - List Requests (Pagination & Filter)
// -------------------------------------------------------------
Router::get('/api/team-requests', function() {
    $userId = Auth::authenticate();
    $user = Auth::resolveUser($userId);

    if (!$user) {
        http_response_code(401);
        echo json_encode(['error' => 'Unauthenticated']);
        exit;
    }

    $userRoles = array_map('strtolower', $user['roles'] ?? []);
    $db = Database::getConnection();

    $page = isset($_GET['page']) ? max(1, (int)$_GET['page']) : 1;
    $limit = isset($_GET['limit']) ? max(1, min(100, (int)$_GET['limit'])) : 10;
    $offset = ($page - 1) * $limit;

    $where = [];
    $params = [];

    $isSuperAdmin = false;
    $isHrAdmin = false;
    $isHrExec = false;
    foreach ($userRoles as $r) {
        if (in_array($r, ['admin', 'super admin'], true)) {
            $isSuperAdmin = true;
            break;
        }
        if ($r === 'hr admin') {
            $isHrAdmin = true;
        }
        if ($r === 'hr executive') {
            $isHrExec = true;
        }
    }
    $isHrExec = !$isSuperAdmin && !$isHrAdmin && $isHrExec;

    if ($isSuperAdmin) {
        // Super Admin retains organization-wide visibility
    } elseif ($isHrAdmin) {
        $hrScope = function_exists('resolveHrAdminHierarchyScope')
            ? resolveHrAdminHierarchyScope($db, $user)
            : ['is_hr_admin' => true, 'caller_emp_id' => 0, 'team_ids' => []];
        $callerEmpId = (int)($hrScope['caller_emp_id'] ?? 0);
        if ($callerEmpId <= 0) {
            http_response_code(200);
            echo json_encode(['data' => [], 'meta' => ['total' => 0, 'page' => $page, 'limit' => $limit, 'total_pages' => 0]]);
            exit;
        }
        $allowedIds = array_values(array_unique(array_merge([$callerEmpId], array_map('intval', $hrScope['team_ids'] ?? []))));
        $inPlaceholders = [];
        foreach ($allowedIds as $idx => $aid) {
            $k = ':tr_emp_' . $idx;
            $inPlaceholders[] = $k;
            $params[$k] = $aid;
        }
        $where[] = "tmr.manager_employee_id IN (" . implode(',', $inPlaceholders) . ")";
    } elseif ($isHrExec) {
        $hrExecScope = function_exists('resolveHrExecutiveHierarchyScope')
            ? resolveHrExecutiveHierarchyScope($db, $user)
            : ['is_hr_executive' => true, 'caller_emp_id' => 0, 'team_ids' => []];
        $callerEmpId = (int)($hrExecScope['caller_emp_id'] ?? 0);
        if ($callerEmpId <= 0) {
            http_response_code(200);
            echo json_encode(['data' => [], 'meta' => ['total' => 0, 'page' => $page, 'limit' => $limit, 'total_pages' => 0]]);
            exit;
        }
        $allowedIds = array_values(array_unique(array_merge([$callerEmpId], array_map('intval', $hrExecScope['team_ids'] ?? []))));
        $inPlaceholders = [];
        foreach ($allowedIds as $idx => $aid) {
            $k = ':tr_hre_emp_' . $idx;
            $inPlaceholders[] = $k;
            $params[$k] = $aid;
        }
        $where[] = "tmr.manager_employee_id IN (" . implode(',', $inPlaceholders) . ")";
    } else {
        $managerEmpId = $user['employee_id'] ?? getLoggedInEmployeeId($user['user_id'], $db);
        if (!$managerEmpId) {
            http_response_code(200);
            echo json_encode(['data' => [], 'meta' => ['total' => 0, 'page' => $page, 'limit' => $limit]]);
            exit;
        }
        $where[] = "tmr.manager_employee_id = :mgr_id";
        $params[':mgr_id'] = $managerEmpId;
    }

    if (!empty($_GET['status'])) {
        $where[] = "tmr.status = :status";
        $params[':status'] = trim($_GET['status']);
    }

    if (!empty($_GET['department_id'])) {
        $where[] = "tmr.department_id = :dept_id";
        $params[':dept_id'] = (int)$_GET['department_id'];
    }

    $whereSql = !empty($where) ? "WHERE " . implode(" AND ", $where) : "";

    $countSql = "SELECT COUNT(*) FROM team_member_requests tmr $whereSql";
    $countStmt = $db->prepare($countSql);
    $countStmt->execute($params);
    $total = (int)$countStmt->fetchColumn();

    $sql = "
        SELECT
            tmr.*,
            CONCAT(e.first_name, ' ', e.last_name) AS manager_name,
            e.employee_code AS manager_code,
            e.email AS manager_email,
            d.name AS department_name,
            des.title AS designation_title,
            u.name AS reviewer_name,
            jo.job_code,
            jo.title AS job_opening_title
        FROM team_member_requests tmr
        JOIN employees e ON tmr.manager_employee_id = e.id
        JOIN departments d ON tmr.department_id = d.id
        LEFT JOIN designations des ON tmr.designation_id = des.id
        LEFT JOIN users u ON tmr.reviewed_by = u.id
        LEFT JOIN job_openings jo ON tmr.job_opening_id = jo.id
        $whereSql
        ORDER BY tmr.id DESC
        LIMIT :limit OFFSET :offset
    ";

    $stmt = $db->prepare($sql);
    foreach ($params as $k => $v) {
        $stmt->bindValue($k, $v);
    }
    $stmt->bindValue(':limit', $limit, PDO::PARAM_INT);
    $stmt->bindValue(':offset', $offset, PDO::PARAM_INT);
    $stmt->execute();
    $records = $stmt->fetchAll(PDO::FETCH_ASSOC);

    echo json_encode([
        'data' => $records,
        'meta' => [
            'total'        => $total,
            'page'         => $page,
            'limit'        => $limit,
            'total_pages'  => ceil($total / $limit)
        ]
    ]);
    exit;
});

// -------------------------------------------------------------
// GET /api/team-requests/{id} - View Single Request
// -------------------------------------------------------------
Router::get('/api/team-requests/{id}', function($id) {
    $userId = Auth::authenticate();
    $user = Auth::resolveUser($userId);

    if (!$user) {
        http_response_code(401);
        echo json_encode(['error' => 'Unauthenticated']);
        exit;
    }

    $userRoles = array_map('strtolower', $user['roles'] ?? []);
    $db = Database::getConnection();

    $record = fetchTeamRequestById($id, $db);

    if (!$record) {
        http_response_code(404);
        echo json_encode(['message' => 'Team member request not found']);
        exit;
    }

    $isSuperAdmin = false;
    $isHrAdmin = false;
    $isHrExec = false;
    foreach ($userRoles as $r) {
        if (in_array($r, ['admin', 'super admin'], true)) {
            $isSuperAdmin = true;
            break;
        }
        if ($r === 'hr admin') {
            $isHrAdmin = true;
        }
        if ($r === 'hr executive') {
            $isHrExec = true;
        }
    }
    $isHrExec = !$isSuperAdmin && !$isHrAdmin && $isHrExec;

    if ($isSuperAdmin) {
        // Super Admin retains organization-wide visibility
    } elseif ($isHrAdmin) {
        $hrCheck = authorizeTeamRequestHrAdminAction($db, $user, (int)$record['manager_employee_id'], true);
        if (!$hrCheck['ok']) {
            http_response_code(403);
            echo json_encode(['message' => $hrCheck['message']]);
            exit;
        }
    } elseif ($isHrExec) {
        $hreCheck = function_exists('authorizeHrExecutiveTargetEmployee')
            ? authorizeHrExecutiveTargetEmployee($db, $user, (int)$record['manager_employee_id'], true)
            : ['ok' => false, 'status' => 403, 'message' => 'Unauthorized: Employee is outside your reporting hierarchy.'];
        if (!$hreCheck['ok']) {
            http_response_code(403);
            echo json_encode(['message' => $hreCheck['message']]);
            exit;
        }
    } else {
        $managerEmpId = $user['employee_id'] ?? getLoggedInEmployeeId($user['user_id'], $db);
        if ((int)$record['manager_employee_id'] !== (int)$managerEmpId) {
            http_response_code(403);
            echo json_encode(['message' => 'Forbidden']);
            exit;
        }
    }

    echo json_encode(['data' => $record]);
    exit;
});
