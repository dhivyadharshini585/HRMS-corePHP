<?php
error_reporting(0); // Prevent PHP errors/warnings from breaking JSON output

// Safe environment loading
$envPath = __DIR__ . '/.env';
$appEnv = [];
if (file_exists($envPath)) {
    $appEnv = @parse_ini_file($envPath) ?: [];
}

// Request logging (strictly gated behind explicit APP_DEBUG=true)
$appDebug = filter_var($appEnv['APP_DEBUG'] ?? getenv('APP_DEBUG') ?? false, FILTER_VALIDATE_BOOLEAN);
if ($appDebug) {
    file_put_contents(__DIR__ . '/global_req.log', date('Y-m-d H:i:s') . " - URI: " . $_SERVER['REQUEST_URI'] . " Method: " . $_SERVER['REQUEST_METHOD'] . "\n", FILE_APPEND);
}

date_default_timezone_set('Asia/Kolkata');


// CORS Hardening: Explicit matching against configured allowed origins
$rawConfiguredOrigin = trim($appEnv['CORS_ALLOWED_ORIGIN'] ?? getenv('CORS_ALLOWED_ORIGIN') ?: 'http://localhost:5174,http://localhost:5173');
$allowedOrigins = array_filter(array_map('trim', explode(',', $rawConfiguredOrigin)));
$requestOrigin = $_SERVER['HTTP_ORIGIN'] ?? '';

if ($requestOrigin && in_array($requestOrigin, $allowedOrigins, true)) {
    header("Access-Control-Allow-Origin: $requestOrigin");
}
header("Access-Control-Allow-Methods: OPTIONS,GET,POST,PUT,DELETE,PATCH");
header("Access-Control-Max-Age: 3600");
header("Access-Control-Allow-Headers: Accept, Content-Type, Authorization, X-Requested-With");


// Handle preflight OPTIONS request
if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(200);
    exit();
}
require_once __DIR__ . '/core/Database.php';
require_once __DIR__ . '/core/Router.php';

// Parse the request URL
$requestUri = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
// Strip the base path if your local server includes the folder name
$scriptName = dirname($_SERVER['SCRIPT_NAME']);
if (strpos($requestUri, $scriptName) === 0 && $scriptName !== '/') {
    $requestUri = substr($requestUri, strlen($scriptName));
}

require_once __DIR__ . '/core/Auth.php';
require_once __DIR__ . '/routes_bulk_employees.php';
require_once __DIR__ . '/routes_self_service_password.php';
// Parse JSON input
$inputJSON = file_get_contents('php://input');
$input = json_decode($inputJSON, TRUE) ?: ($GLOBALS['input'] ?? []);

Router::post('/api/login', function() use ($input) {
    $email = $input['email'] ?? '';
    $password = $input['password'] ?? '';

    $db = Database::getConnection();
    $stmt = $db->prepare("SELECT id, name, email, password FROM users WHERE email = :email");
    $stmt->execute(['email' => $email]);
    $user = $stmt->fetch(PDO::FETCH_ASSOC);

    // Laravel uses password_hash with bcrypt, which password_verify supports natively
    if ($user && password_verify($password, $user['password'])) {
        $token = Auth::generateToken($user['id']);
        if ($token === false) {
            http_response_code(500);
            echo json_encode(['error' => 'Authentication service configuration error']);
            exit();
        }

        // Fetch roles
        $roleStmt = $db->prepare("
            SELECT r.name
            FROM roles r
            JOIN model_has_roles mhr ON r.id = mhr.role_id
            WHERE mhr.model_id = :user_id AND mhr.model_type = 'App\\\\Models\\\\User'
        ");
        $roleStmt->execute(['user_id' => $user['id']]);
        $roles = $roleStmt->fetchAll(PDO::FETCH_COLUMN);

        // Fetch Permissions
        if (in_array('Super Admin', $roles)) {
            $permStmt = $db->query("SELECT name FROM permissions");
            $permissions = $permStmt->fetchAll(PDO::FETCH_COLUMN);
        } else {
            $permStmt = $db->prepare("
                SELECT p.name
                FROM permissions p
                JOIN role_has_permissions rhp ON p.id = rhp.permission_id
                WHERE rhp.role_id IN (
                    SELECT role_id FROM model_has_roles WHERE model_id = :user_id AND model_type = 'App\\\\Models\\\\User'
                )
            ");
            $permStmt->execute(['user_id' => $user['id']]);
            $permissions = $permStmt->fetchAll(PDO::FETCH_COLUMN);
        }

        // Standard Laravel response format expected by frontend AuthContext
        unset($user['password']); // don't send password
        $user['roles'] = $roles;
        $user['permissions'] = $permissions;

        // Resolve authoritative employee identity from server-side identity
        $identity = Auth::resolveUser($user['id']);
        $user['employee_id'] = $identity['employee_id'] ?? null;
        $user['employee'] = $identity['employee'] ?? null;

        echo json_encode([
            'access_token' => $token,
            'user' => $user
        ]);
    } else {
        http_response_code(401);
        echo json_encode(['message' => 'Invalid credentials']);
    }
});

Router::get('/api/user', function() {
    $user_id = Auth::authenticate(); // Protects route and gets ID

    $db = Database::getConnection();
    $stmt = $db->prepare("SELECT id, name, email FROM users WHERE id = :id");
    $stmt->execute(['id' => $user_id]);
    $user = $stmt->fetch(PDO::FETCH_ASSOC);

    if ($user) {
        $roleStmt = $db->prepare("
            SELECT r.name
            FROM roles r
            JOIN model_has_roles mhr ON r.id = mhr.role_id
            WHERE mhr.model_id = :user_id AND mhr.model_type = 'App\\\\Models\\\\User'
        ");
        $roleStmt->execute(['user_id' => $user['id']]);
        $roles = $roleStmt->fetchAll(PDO::FETCH_COLUMN);
        $user['roles'] = $roles;

        // Fetch Permissions
        if (in_array('Super Admin', $roles)) {
            $permStmt = $db->query("SELECT name FROM permissions");
            $permissions = $permStmt->fetchAll(PDO::FETCH_COLUMN);
        } else {
            $permStmt = $db->prepare("
                SELECT p.name
                FROM permissions p
                JOIN role_has_permissions rhp ON p.id = rhp.permission_id
                WHERE rhp.role_id IN (
                    SELECT role_id FROM model_has_roles WHERE model_id = :user_id AND model_type = 'App\\\\Models\\\\User'
                )
            ");
            $permStmt->execute(['user_id' => $user['id']]);
            $permissions = $permStmt->fetchAll(PDO::FETCH_COLUMN);
        }
        $user['permissions'] = $permissions;

        // Resolve authoritative employee identity from server-side identity
        $identity = Auth::resolveUser($user['id']);
        $user['employee_id'] = $identity['employee_id'] ?? null;
        $user['employee'] = $identity['employee'] ?? null;

        echo json_encode($user);
    } else {
        http_response_code(404);
        echo json_encode(['message' => 'User not found']);
    }
});

Router::post('/api/logout', function() {
    Auth::authenticate();
    echo json_encode(['message' => 'Logged out successfully']);
});

// ==========================================
// DEPARTMENTS CRUD
// ==========================================
Router::get('/api/departments', function() {
    Auth::authenticate();
    $db = Database::getConnection();
    $query = "
        SELECT d.id, d.name, d.description, COUNT(e.id) as employees_count
        FROM departments d
        LEFT JOIN employees e ON d.id = e.department_id AND e.deleted_at IS NULL
    ";

    $params = [];
    if (!empty($_GET['search'])) {
        $query .= " WHERE d.name LIKE :search";
        $params['search'] = '%' . $_GET['search'] . '%';
    }

    $query .= " GROUP BY d.id ORDER BY d.id DESC";

    $stmt = $db->prepare($query);
    $stmt->execute($params);
    echo json_encode($stmt->fetchAll(PDO::FETCH_ASSOC));
});

Router::get('/api/departments/{id}', function($id) {
    Auth::authenticate();
    $db = Database::getConnection();
    $stmt = $db->prepare("SELECT * FROM departments WHERE id = :id");
    $stmt->execute(['id' => $id]);
    $dept = $stmt->fetch(PDO::FETCH_ASSOC);
    if ($dept) echo json_encode($dept);
    else { http_response_code(404); echo json_encode(['message' => 'Not found']); }
});

function callerHasAnyRole(array $caller, array $allowedRoles): bool {
    $callerRoles = $caller['roles'] ?? [];
    if (!empty($caller['role']) && !in_array($caller['role'], $callerRoles, true)) {
        $callerRoles[] = $caller['role'];
    }
    foreach ($allowedRoles as $role) {
        if (in_array($role, $callerRoles, true)) {
            return true;
        }
    }
    return false;
}

Router::post('/api/departments', function() {
    $caller = Auth::user();
    if (!callerHasAnyRole($caller, ['Super Admin', 'HR Admin', 'HR Executive'])) {
        http_response_code(403);
        echo json_encode(['message' => 'Unauthorized: Only Super Admin, HR Admin, or HR Executive can create departments.']);
        return;
    }
    global $input;
    $db = Database::getConnection();
    try {
        $stmt = $db->prepare("INSERT INTO departments (name, description, created_at, updated_at) VALUES (:name, :description, NOW(), NOW())");
        $stmt->execute(['name' => $input['name'] ?? '', 'description' => $input['description'] ?? '']);
        echo json_encode(['message' => 'Department created', 'id' => $db->lastInsertId()]);
    } catch(Exception $e) { http_response_code(400); echo json_encode(['error' => $e->getMessage()]); }
});

Router::put('/api/departments/{id}', function($id) {
    $caller = Auth::user();
    if (!callerHasAnyRole($caller, ['Super Admin', 'HR Admin', 'HR Executive'])) {
        http_response_code(403);
        echo json_encode(['message' => 'Unauthorized: Only Super Admin, HR Admin, or HR Executive can update departments.']);
        return;
    }
    global $input;
    $db = Database::getConnection();
    try {
        $stmt = $db->prepare("UPDATE departments SET name = :name, description = :description, updated_at = NOW() WHERE id = :id");
        $stmt->execute(['name' => $input['name'] ?? '', 'description' => $input['description'] ?? '', 'id' => $id]);
        echo json_encode(['message' => 'Department updated']);
    } catch(Exception $e) { http_response_code(400); echo json_encode(['error' => $e->getMessage()]); }
});

Router::delete('/api/departments/{id}', function($id) {
    try {
        $caller = Auth::user();
        if (!callerHasAnyRole($caller, ['Super Admin', 'HR Admin'])) {
            http_response_code(403);
            echo json_encode(['message' => 'Unauthorized: Only Super Admin or HR Admin can delete departments.']);
            return;
        }
        $db = Database::getConnection();
        // Check if employees depend on it
        $check = $db->prepare("SELECT COUNT(*) FROM employees WHERE department_id = :id AND deleted_at IS NULL");
        $check->execute(['id' => $id]);
        if ($check->fetchColumn() > 0) {
            http_response_code(422);
            echo json_encode(['message' => 'Cannot delete department as it has active employees.']);
            return;
        }
        $stmt = $db->prepare("DELETE FROM departments WHERE id = :id");
        $stmt->execute(['id' => $id]);
        echo json_encode(['message' => 'Department deleted']);
    } catch (\Throwable $e) {
        file_put_contents(__DIR__ . '/error_log.txt', date('Y-m-d H:i:s') . ' [DELETE Dept] ' . $e->getMessage() . PHP_EOL, FILE_APPEND);
        http_response_code(500);
        echo json_encode(['error' => $e->getMessage()]);
    }
});

// ==========================================
// DESIGNATIONS CRUD
// ==========================================
Router::get('/api/designations', function() {
    Auth::authenticate();
    $db = Database::getConnection();
    $query = "
        SELECT d.id, d.title, d.description, COUNT(e.id) as employees_count
        FROM designations d
        LEFT JOIN employees e ON d.id = e.designation_id AND e.deleted_at IS NULL
    ";

    $params = [];
    if (!empty($_GET['search'])) {
        $query .= " WHERE d.title LIKE :search";
        $params['search'] = '%' . $_GET['search'] . '%';
    }

    $query .= " GROUP BY d.id ORDER BY d.id DESC";

    $stmt = $db->prepare($query);
    $stmt->execute($params);
    echo json_encode($stmt->fetchAll(PDO::FETCH_ASSOC));
});

Router::get('/api/designations/{id}', function($id) {
    Auth::authenticate();
    $db = Database::getConnection();
    $stmt = $db->prepare("SELECT * FROM designations WHERE id = :id");
    $stmt->execute(['id' => $id]);
    $desig = $stmt->fetch(PDO::FETCH_ASSOC);
    if ($desig) echo json_encode($desig);
    else { http_response_code(404); echo json_encode(['message' => 'Not found']); }
});

Router::post('/api/designations', function() {
    $caller = Auth::user();
    if (!callerHasAnyRole($caller, ['Super Admin', 'HR Admin', 'HR Executive'])) {
        http_response_code(403);
        echo json_encode(['message' => 'Unauthorized: Only Super Admin, HR Admin, or HR Executive can create designations.']);
        return;
    }
    global $input;
    $db = Database::getConnection();
    try {
        $stmt = $db->prepare("INSERT INTO designations (title, description, created_at, updated_at) VALUES (:title, :description, NOW(), NOW())");
        $stmt->execute(['title' => $input['title'] ?? '', 'description' => $input['description'] ?? '']);
        echo json_encode(['message' => 'Designation created', 'id' => $db->lastInsertId()]);
    } catch(Exception $e) { http_response_code(400); echo json_encode(['error' => $e->getMessage()]); }
});

Router::put('/api/designations/{id}', function($id) {
    $caller = Auth::user();
    if (!callerHasAnyRole($caller, ['Super Admin', 'HR Admin', 'HR Executive'])) {
        http_response_code(403);
        echo json_encode(['message' => 'Unauthorized: Only Super Admin, HR Admin, or HR Executive can update designations.']);
        return;
    }
    global $input;
    $db = Database::getConnection();
    try {
        $stmt = $db->prepare("UPDATE designations SET title = :title, description = :description, updated_at = NOW() WHERE id = :id");
        $stmt->execute(['title' => $input['title'] ?? '', 'description' => $input['description'] ?? '', 'id' => $id]);
        echo json_encode(['message' => 'Designation updated']);
    } catch(Exception $e) { http_response_code(400); echo json_encode(['error' => $e->getMessage()]); }
});

Router::delete('/api/designations/{id}', function($id) {
    $caller = Auth::user();
    if (!callerHasAnyRole($caller, ['Super Admin', 'HR Admin'])) {
        http_response_code(403);
        echo json_encode(['message' => 'Unauthorized: Only Super Admin or HR Admin can delete designations.']);
        return;
    }
    $db = Database::getConnection();
    // Check if employees depend on it
    $check = $db->prepare("SELECT COUNT(*) FROM employees WHERE designation_id = :id AND deleted_at IS NULL");
    $check->execute(['id' => $id]);
    if ($check->fetchColumn() > 0) {
        http_response_code(422);
        echo json_encode(['message' => 'Cannot delete designation as it has active employees.']);
        return;
    }
    $stmt = $db->prepare("DELETE FROM designations WHERE id = :id");
    $stmt->execute(['id' => $id]);
    echo json_encode(['message' => 'Designation deleted']);
});

if (!function_exists('resolveRoleHierarchyScope')) {
    /**
     * Shared role-hierarchy scope resolver.
     * Returns null when caller holds any bypass role or does not hold $targetRole.
     * Otherwise returns caller employee ID and direct/indirect reportee IDs (excluding self).
     *
     * @return array{is_scoped:bool, caller_emp_id:int, team_ids:int[]}|null
     */
    function resolveRoleHierarchyScope(PDO $db, array $caller, string $targetRole, array $bypassRoles): ?array {
        $roles = $caller['roles'] ?? [];
        if (!empty($caller['role']) && !in_array($caller['role'], $roles, true)) {
            $roles[] = $caller['role'];
        }

        if (!empty(array_intersect($roles, $bypassRoles)) || !in_array($targetRole, $roles, true)) {
            return null;
        }

        $userId = (int)($caller['user_id'] ?? $caller['id'] ?? 0);
        $callerEmpId = !empty($caller['employee_id'])
            ? (int)$caller['employee_id']
            : (function_exists('getLoggedInEmployeeId') ? (int)getLoggedInEmployeeId($userId, $db) : 0);

        $teamIds = ($callerEmpId > 0 && function_exists('getEmployeeDescendantIds'))
            ? array_values(array_filter(
                array_unique(array_map('intval', getEmployeeDescendantIds($db, $callerEmpId))),
                function ($id) use ($callerEmpId) { return $id !== $callerEmpId; }
            ))
            : [];

        return [
            'is_scoped'     => true,
            'caller_emp_id' => $callerEmpId,
            'team_ids'      => $teamIds,
        ];
    }
}

if (!function_exists('resolveHrAdminHierarchyScope')) {
    /**
     * Returns null when caller has Super Admin (unrestricted) or non-HR-Admin access.
     * For HR Admin without Super Admin, returns their employee ID and direct/indirect reportee IDs.
     *
     * @return array{is_hr_admin:bool, caller_emp_id:int, team_ids:int[]}|null
     */
    function resolveHrAdminHierarchyScope(PDO $db, array $caller): ?array {
        $scope = resolveRoleHierarchyScope($db, $caller, 'HR Admin', ['Super Admin']);
        if ($scope === null) {
            return null;
        }
        return [
            'is_hr_admin'   => true,
            'caller_emp_id' => $scope['caller_emp_id'],
            'team_ids'      => $scope['team_ids'],
        ];
    }
}

if (!function_exists('resolveHrExecutiveHierarchyScope')) {
    /**
     * Returns null when caller has Super Admin / HR Admin or non-HR-Executive access.
     * For HR Executive without higher admin roles, returns their employee ID and direct/indirect reportee IDs.
     *
     * @return array{is_hr_executive:bool, caller_emp_id:int, team_ids:int[]}|null
     */
    function resolveHrExecutiveHierarchyScope(PDO $db, array $caller): ?array {
        $scope = resolveRoleHierarchyScope($db, $caller, 'HR Executive', ['Super Admin', 'HR Admin']);
        if ($scope === null) {
            return null;
        }
        return [
            'is_hr_executive' => true,
            'caller_emp_id'   => $scope['caller_emp_id'],
            'team_ids'        => $scope['team_ids'],
        ];
    }
}

if (!function_exists('authorizeHrExecutiveTargetEmployee')) {
    /**
     * Validates that an HR Executive (without Super Admin / HR Admin) can access/modify $targetEmpId.
     *
     * @return array{ok:bool, status?:int, message?:string}
     */
    function authorizeHrExecutiveTargetEmployee(PDO $db, array $caller, int $targetEmpId, bool $allowSelf = false): array {
        $scope = resolveHrExecutiveHierarchyScope($db, $caller);
        if ($scope === null) {
            return ['ok' => true];
        }

        if ($scope['caller_emp_id'] <= 0 || $targetEmpId <= 0) {
            return [
                'ok' => false,
                'status' => 403,
                'message' => 'Unauthorized: Employee is outside your reporting hierarchy.',
            ];
        }

        if ($allowSelf && $targetEmpId === $scope['caller_emp_id']) {
            return ['ok' => true];
        }

        if (!in_array($targetEmpId, $scope['team_ids'], true)) {
            return [
                'ok' => false,
                'status' => 403,
                'message' => 'Unauthorized: Employee is outside your reporting hierarchy.',
            ];
        }

        return ['ok' => true];
    }
}

if (!function_exists('resolveManagerHierarchyScope')) {
    /**
     * Returns null when caller holds Super Admin / HR Admin / HR Executive or non-Manager access.
     * For Manager without higher admin roles, returns their employee ID and direct/indirect reportee IDs.
     *
     * @return array{is_manager:bool, caller_emp_id:int, team_ids:int[]}|null
     */
    function resolveManagerHierarchyScope(PDO $db, array $caller): ?array {
        $scope = resolveRoleHierarchyScope($db, $caller, 'Manager', ['Super Admin', 'HR Admin', 'HR Executive']);
        if ($scope === null) {
            return null;
        }
        return [
            'is_manager'    => true,
            'caller_emp_id' => $scope['caller_emp_id'],
            'team_ids'      => $scope['team_ids'],
        ];
    }
}

if (!function_exists('authorizeManagerTargetEmployee')) {
    /**
     * Validates that a Manager (without Super Admin / HR Admin / HR Executive) can access/modify $targetEmpId.
     *
     * @return array{ok:bool, status?:int, message?:string}
     */
    function authorizeManagerTargetEmployee(PDO $db, array $caller, int $targetEmpId, bool $allowSelf = false): array {
        $scope = resolveManagerHierarchyScope($db, $caller);
        if ($scope === null) {
            return ['ok' => true];
        }

        if ($scope['caller_emp_id'] <= 0 || $targetEmpId <= 0) {
            return [
                'ok' => false,
                'status' => 403,
                'message' => 'Unauthorized: Employee is outside your reporting hierarchy.',
            ];
        }

        if ($allowSelf && $targetEmpId === $scope['caller_emp_id']) {
            return ['ok' => true];
        }

        if (!in_array($targetEmpId, $scope['team_ids'], true)) {
            return [
                'ok' => false,
                'status' => 403,
                'message' => 'Unauthorized: Employee is outside your reporting hierarchy.',
            ];
        }

        return ['ok' => true];
    }
}

if (!function_exists('authorizeHrAdminTargetEmployee')) {
    /**
     * Validates that an HR Admin (without Super Admin) can access/modify $targetEmpId.
     *
     * @return array{ok:bool, status?:int, message?:string}
     */
    function authorizeHrAdminTargetEmployee(PDO $db, array $caller, int $targetEmpId, bool $allowSelf = false): array {
        $scope = resolveHrAdminHierarchyScope($db, $caller);
        if ($scope === null) {
            return ['ok' => true];
        }

        if ($scope['caller_emp_id'] <= 0 || $targetEmpId <= 0) {
            return [
                'ok' => false,
                'status' => 403,
                'message' => 'Unauthorized: Employee is outside your reporting hierarchy.',
            ];
        }

        if ($allowSelf && $targetEmpId === $scope['caller_emp_id']) {
            return ['ok' => true];
        }

        if (!in_array($targetEmpId, $scope['team_ids'], true)) {
            return [
                'ok' => false,
                'status' => 403,
                'message' => 'Unauthorized: Employee is outside your reporting hierarchy.',
            ];
        }

        return ['ok' => true];
    }
}

if (!function_exists('resolveEffectiveWeeklyOff')) {
    /**
     * Resolves effective weekly-off days:
     * Priority 1: Employee weekly-off exception
     * Priority 2: Effective shift (active rotation or assigned shift)
     * Priority 3: Company default weekly-off days
     *
     * @return array{days:?array, source:string}
     */
    function resolveEffectiveWeeklyOff(
        int $employeeId,
        ?int $effectiveShiftId,
        array $exceptionsMap,
        array $shiftsMap,
        ?array $companyWeeklyOffs
    ): array {
        if (array_key_exists($employeeId, $exceptionsMap)) {
            return ['days' => $exceptionsMap[$employeeId], 'source' => 'employee_exception'];
        }
        $effectiveShift = ($effectiveShiftId !== null && isset($shiftsMap[$effectiveShiftId]))
            ? $shiftsMap[$effectiveShiftId]
            : null;
        if ($effectiveShift !== null && $effectiveShift['weekly_off_days'] !== null) {
            return ['days' => $effectiveShift['weekly_off_days'], 'source' => 'shift'];
        }
        if ($companyWeeklyOffs !== null) {
            return ['days' => $companyWeeklyOffs, 'source' => 'company_default'];
        }
        return ['days' => null, 'source' => 'unconfigured'];
    }
}

if (!function_exists('resolveEffectiveCutoffTime')) {
    /**
     * Resolves effective absent cutoff time:
     * Priority 1: Effective shift's absent_cutoff_time
     * Priority 2: Company default absent_cutoff_time
     *
     * @return array{time:?string, source:string}
     */
    function resolveEffectiveCutoffTime(
        ?int $effectiveShiftId,
        array $shiftsMap,
        ?string $companyCutoffTime
    ): array {
        $effectiveShift = ($effectiveShiftId !== null && isset($shiftsMap[$effectiveShiftId]))
            ? $shiftsMap[$effectiveShiftId]
            : null;
        if ($effectiveShift !== null && $effectiveShift['absent_cutoff_time'] !== null) {
            return ['time' => $effectiveShift['absent_cutoff_time'], 'source' => 'shift'];
        }
        if ($companyCutoffTime !== null) {
            return ['time' => $companyCutoffTime, 'source' => 'company_default'];
        }
        return ['time' => null, 'source' => 'unconfigured'];
    }
}

if (!function_exists('calculateScopedAttendanceSummary')) {
    /**
     * Computes today's schedule-aware attendance stats restricted to $scopedEmployeeIds.
     * Reuses the existing schedule helpers from routes_attendance_schedule.php.
     */
    function calculateScopedAttendanceSummary(PDO $db, array $scopedEmployeeIds): array {
        $today = date('Y-m-d');
        $nowDateTime = date('Y-m-d H:i:s');
        $nowTs = strtotime($nowDateTime);
        $dayOfWeek = (int)date('w', strtotime($today));

        $holidayStmt = $db->prepare("SELECT name FROM holidays WHERE holiday_date = :today AND is_active = 1 LIMIT 1");
        $holidayStmt->execute(['today' => $today]);
        $holidayName = $holidayStmt->fetchColumn();
        $isHoliday = $holidayName !== false;

        $scopedEmployeeIds = array_values(array_unique(array_map('intval', $scopedEmployeeIds)));
        if (empty($scopedEmployeeIds)) {
            return [
                'stats' => [
                    'present' => 0, 'absent' => 0, 'leave' => 0, 'remote' => 0,
                    'total' => 0, 'expected_working' => 0, 'weekly_off' => 0,
                    'holiday' => 0, 'unconfigured_schedule' => 0, 'before_cutoff' => 0,
                ],
                'schedule_meta' => [
                    'date' => $today,
                    'is_holiday' => $isHoliday,
                    'holiday_name' => $isHoliday ? $holidayName : null,
                ],
            ];
        }

        $companyWeeklyOffs = null;
        $companyCutoffTime = null;
        $compStmt = $db->prepare("SELECT weekly_off_days, absent_cutoff_time FROM company_attendance_settings WHERE company_key = 'default' LIMIT 1");
        $compStmt->execute();
        $compRow = $compStmt->fetch(PDO::FETCH_ASSOC);
        if ($compRow) {
            $companyWeeklyOffs = function_exists('decodeWeeklyOffJson') ? decodeWeeklyOffJson($compRow['weekly_off_days']) : null;
            $companyCutoffTime = !empty($compRow['absent_cutoff_time']) ? $compRow['absent_cutoff_time'] : null;
        }

        $shiftsMap = [];
        $shiftStmt = $db->query("SELECT id, name, weekly_off_days, absent_cutoff_time FROM shifts");
        foreach ($shiftStmt->fetchAll(PDO::FETCH_ASSOC) as $s) {
            $shiftsMap[(int)$s['id']] = [
                'id' => (int)$s['id'],
                'name' => $s['name'],
                'weekly_off_days' => function_exists('decodeWeeklyOffJson') ? decodeWeeklyOffJson($s['weekly_off_days']) : null,
                'absent_cutoff_time' => !empty($s['absent_cutoff_time']) ? $s['absent_cutoff_time'] : null,
            ];
        }

        $ph = implode(',', array_fill(0, count($scopedEmployeeIds), '?'));

        $rotationShiftByEmp = [];
        $rotStmt = $db->prepare("
            SELECT employee_id, shift_id
            FROM employee_shift_rotations
            WHERE start_date <= ? AND end_date >= ? AND status IN ('Scheduled', 'Active')
              AND employee_id IN ($ph)
            ORDER BY id ASC
        ");
        $rotStmt->execute(array_merge([$today, $today], $scopedEmployeeIds));
        foreach ($rotStmt->fetchAll(PDO::FETCH_ASSOC) as $rot) {
            $rotationShiftByEmp[(int)$rot['employee_id']] = (int)$rot['shift_id'];
        }

        $exceptionsMap = [];
        $excStmt = $db->prepare("SELECT employee_id, weekly_off_days FROM employee_weekly_off_exceptions WHERE employee_id IN ($ph)");
        $excStmt->execute($scopedEmployeeIds);
        foreach ($excStmt->fetchAll(PDO::FETCH_ASSOC) as $exc) {
            $decoded = function_exists('decodeWeeklyOffJson') ? decodeWeeklyOffJson($exc['weekly_off_days']) : null;
            if ($decoded !== null) {
                $exceptionsMap[(int)$exc['employee_id']] = $decoded;
            }
        }

        $empStmt = $db->prepare("
            SELECT id, date_of_joining, employment_status, shift_id, work_location, work_shift
            FROM employees
            WHERE deleted_at IS NULL AND id IN ($ph)
        ");
        $empStmt->execute($scopedEmployeeIds);
        $employees = $empStmt->fetchAll(PDO::FETCH_ASSOC);

        $attStmt = $db->prepare("
            SELECT employee_id, LOWER(status) AS st
            FROM attendances
            WHERE employee_id IN ($ph)
              AND (
                attendance_date = ?
                OR DATE(check_in) = ?
                OR DATE(check_out) = ?
                OR (check_out IS NULL AND check_in IS NOT NULL)
              )
        ");
        $attStmt->execute(array_merge($scopedEmployeeIds, [$today, $today, $today]));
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

        $leaveStmt = $db->prepare("
            SELECT DISTINCT employee_id
            FROM leave_requests
            WHERE status = 'Approved' AND from_date <= ? AND to_date >= ?
              AND employee_id IN ($ph)
        ");
        $leaveStmt->execute(array_merge([$today, $today], $scopedEmployeeIds));
        $onLeaveEmpIds = [];
        foreach ($leaveStmt->fetchAll(PDO::FETCH_COLUMN) as $lid) {
            $onLeaveEmpIds[(int)$lid] = true;
        }

        $presentCount = count($presentEmpIds);
        $leaveCount = 0;
        $absentCount = 0;
        $remoteCount = 0;
        $expectedWorkingCount = 0;
        $weeklyOffCount = 0;
        $holidayCount = 0;
        $unconfiguredCount = 0;
        $beforeCutoffCount = 0;

        $remoteStmt = $db->prepare("
            SELECT COUNT(DISTINCT employee_id)
            FROM attendances
            WHERE employee_id IN ($ph)
              AND (attendance_date = ? OR DATE(check_in) = ? OR DATE(check_out) = ?)
              AND (LOWER(status) = 'remote' OR LOWER(COALESCE(remarks, '')) LIKE '%remote%')
        ");
        $remoteStmt->execute(array_merge($scopedEmployeeIds, [$today, $today, $today]));
        $remoteCount = (int)$remoteStmt->fetchColumn();

        foreach ($employees as $emp) {
            $eid = (int)$emp['id'];
            $empStatus = strtolower(trim((string)($emp['employment_status'] ?? 'Active')));
            if (!in_array($empStatus, ['active', 'probation'], true)) {
                continue;
            }
            if (!empty($emp['date_of_joining']) && $emp['date_of_joining'] > $today) {
                continue;
            }
            if (isset($presentEmpIds[$eid])) {
                $expectedWorkingCount++;
                continue;
            }
            if (isset($onLeaveEmpIds[$eid])) {
                $leaveCount++;
                continue;
            }
            if ($isHoliday) {
                $holidayCount++;
                continue;
            }

            $effectiveShiftId = $rotationShiftByEmp[$eid] ?? (!empty($emp['shift_id']) ? (int)$emp['shift_id'] : null);
            $weeklyInfo = function_exists('resolveEffectiveWeeklyOff')
                ? resolveEffectiveWeeklyOff($eid, $effectiveShiftId, $exceptionsMap, $shiftsMap, $companyWeeklyOffs)
                : ['days' => null, 'source' => 'unconfigured'];

            if ($weeklyInfo['days'] === null) {
                $unconfiguredCount++;
                if (isset($explicitAbsentEmpIds[$eid])) {
                    $absentCount++;
                }
                continue;
            }
            if (in_array($dayOfWeek, $weeklyInfo['days'], true)) {
                $weeklyOffCount++;
                continue;
            }

            $expectedWorkingCount++;
            $cutoffInfo = function_exists('resolveEffectiveCutoffTime')
                ? resolveEffectiveCutoffTime($effectiveShiftId, $shiftsMap, $companyCutoffTime)
                : ['time' => null, 'source' => 'unconfigured'];

            if ($cutoffInfo['time'] === null) {
                $unconfiguredCount++;
                if (isset($explicitAbsentEmpIds[$eid])) {
                    $absentCount++;
                }
                continue;
            }

            $cutoffTs = strtotime($today . ' ' . $cutoffInfo['time']);
            if ($nowTs >= $cutoffTs || isset($explicitAbsentEmpIds[$eid])) {
                $absentCount++;
            } else {
                $beforeCutoffCount++;
            }
        }

        return [
            'stats' => [
                'present' => $presentCount,
                'absent' => $absentCount,
                'leave' => $leaveCount,
                'remote' => $remoteCount,
                'total' => count($employees),
                'expected_working' => $expectedWorkingCount,
                'weekly_off' => $weeklyOffCount,
                'holiday' => $holidayCount,
                'unconfigured_schedule' => $unconfiguredCount,
                'before_cutoff' => $beforeCutoffCount,
            ],
            'schedule_meta' => [
                'date' => $today,
                'is_holiday' => $isHoliday,
                'holiday_name' => $isHoliday ? $holidayName : null,
            ],
        ];
    }
}

Router::get('/api/employees', function() {
    $caller = Auth::user();
    $db = Database::getConnection();
    $roles = $caller['roles'] ?? [];
    if (!empty($caller['role']) && !in_array($caller['role'], $roles, true)) {
        $roles[] = $caller['role'];
    }

    $hasFullDirectoryRole = !empty(array_intersect($roles, [
        'Super Admin',
        'Finance/Payroll Admin',
        'Payroll Admin',
    ]));
    $isHierarchyScoped = !$hasFullDirectoryRole && (!empty(array_intersect($roles, ['HR Admin', 'HR Executive', 'Manager'])));

    $hasExitDateCol = false;
    try {
        $hasExitDateCol = (bool)$db->query("SHOW COLUMNS FROM employees LIKE 'exit_date'")->fetchColumn();
    } catch (\Throwable $e) {}
    $exitDateSelect = $hasExitDateCol ? 'e.exit_date' : 'NULL AS exit_date';

    $query = "
        SELECT
            e.id, e.user_id, e.employee_code, e.first_name, e.last_name, e.email, e.employment_status,
            e.date_of_joining, {$exitDateSelect}, e.manager_id, e.shift_id,
            d.id as dept_id, d.name as dept_name,
            des.id as desig_id, des.title as desig_title,
            s.name as shift_name, s.start_time as shift_start_time, s.end_time as shift_end_time,
            m.employee_code as manager_employee_code, m.first_name as manager_first_name, m.last_name as manager_last_name
        FROM employees e
        LEFT JOIN departments d ON e.department_id = d.id
        LEFT JOIN designations des ON e.designation_id = des.id
        LEFT JOIN shifts s ON e.shift_id = s.id
        LEFT JOIN employees m ON e.manager_id = m.id AND m.deleted_at IS NULL
        WHERE e.deleted_at IS NULL
    ";

    $params = [];

    if ($isHierarchyScoped) {
        $userId = (int)($caller['user_id'] ?? $caller['id'] ?? 0);
        $callerEmpId = !empty($caller['employee_id'])
            ? (int)$caller['employee_id']
            : (function_exists('getLoggedInEmployeeId') ? (int)getLoggedInEmployeeId($userId, $db) : 0);

        if ($callerEmpId <= 0) {
            echo json_encode(['data' => []]);
            return;
        }

        $teamIds = function_exists('getEmployeeDescendantIds')
            ? array_values(array_unique(array_map('intval', getEmployeeDescendantIds($db, $callerEmpId))))
            : [];

        if (empty($teamIds)) {
            echo json_encode(['data' => []]);
            return;
        }

        $inPlaceholders = [];
        foreach ($teamIds as $idx => $tid) {
            $key = 'team_id_' . $idx;
            $inPlaceholders[] = ':' . $key;
            $params[$key] = $tid;
        }
        $query .= " AND e.id IN (" . implode(',', $inPlaceholders) . ")";
    } elseif (!$hasFullDirectoryRole) {
        $userId = (int)($caller['user_id'] ?? $caller['id'] ?? 0);
        $callerEmpId = !empty($caller['employee_id'])
            ? (int)$caller['employee_id']
            : (function_exists('getLoggedInEmployeeId') ? (int)getLoggedInEmployeeId($userId, $db) : 0);

        if ($callerEmpId <= 0) {
            echo json_encode(['data' => []]);
            return;
        }
        $query .= " AND e.id = :self_emp_id";
        $params['self_emp_id'] = $callerEmpId;
    }

    if (!empty($_GET['search'])) {
        $query .= " AND (e.first_name LIKE :search OR e.last_name LIKE :search OR e.email LIKE :search OR e.employee_code LIKE :search)";
        $params['search'] = '%' . $_GET['search'] . '%';
    }
    if (!empty($_GET['department_id'])) {
        $query .= " AND e.department_id = :dept";
        $params['dept'] = $_GET['department_id'];
    }
    if (!empty($_GET['designation_id'])) {
        $query .= " AND e.designation_id = :desig";
        $params['desig'] = $_GET['designation_id'];
    }
    if (!empty($_GET['employment_status'])) {
        $query .= " AND e.employment_status = :status";
        $params['status'] = $_GET['employment_status'];
    }

    $query .= " ORDER BY e.id DESC";

    $stmt = $db->prepare($query);
    $stmt->execute($params);
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

    $employees = [];
    foreach ($rows as $row) {
        $emp = [
            'id' => $row['id'],
            'user_id' => $row['user_id'] !== null ? (int)$row['user_id'] : null,
            'employee_code' => $row['employee_code'],
            'first_name' => $row['first_name'],
            'last_name' => $row['last_name'],
            'email' => $row['email'],
            'employment_status' => $row['employment_status'],
            'date_of_joining' => $row['date_of_joining'],
            'exit_date' => $row['exit_date'],
            'shift_id' => $row['shift_id'] !== null ? (int)$row['shift_id'] : null,
            'shift' => !empty($row['shift_id']) ? [
                'id' => (int)$row['shift_id'],
                'name' => $row['shift_name'],
                'start_time' => $row['shift_start_time'],
                'end_time' => $row['shift_end_time'],
            ] : null,
            'manager_id' => $row['manager_id'] !== null ? (int)$row['manager_id'] : null,
            'manager' => !empty($row['manager_id']) ? [
                'id' => (int)$row['manager_id'],
                'employee_code' => $row['manager_employee_code'],
                'first_name' => $row['manager_first_name'],
                'last_name' => $row['manager_last_name'],
            ] : null,
        ];
        if ($row['dept_id']) {
            $emp['department'] = ['id' => $row['dept_id'], 'name' => $row['dept_name']];
        }
        if ($row['desig_id']) {
            $emp['designation'] = ['id' => $row['desig_id'], 'title' => $row['desig_title']];
        }
        $employees[] = $emp;
    }

    echo json_encode(['data' => $employees]);
});

Router::get('/api/employees/{id}', function($id) {
    $caller = Auth::user();
    $db = Database::getConnection();
    $roles = $caller['roles'] ?? [];
    if (!empty($caller['role']) && !in_array($caller['role'], $roles, true)) {
        $roles[] = $caller['role'];
    }

    $hasFullDirectoryRole = !empty(array_intersect($roles, [
        'Super Admin',
        'Finance/Payroll Admin',
        'Payroll Admin',
    ]));
    $isHierarchyScoped = !$hasFullDirectoryRole && (!empty(array_intersect($roles, ['HR Admin', 'HR Executive', 'Manager'])));

    if ($isHierarchyScoped) {
        $userId = (int)($caller['user_id'] ?? $caller['id'] ?? 0);
        $callerEmpId = !empty($caller['employee_id'])
            ? (int)$caller['employee_id']
            : (function_exists('getLoggedInEmployeeId') ? (int)getLoggedInEmployeeId($userId, $db) : 0);

        if ($callerEmpId <= 0) {
            http_response_code(403);
            echo json_encode(['message' => 'Unauthorized: You can only view employees within your reporting hierarchy.']);
            return;
        }

        $targetId = is_numeric($id) ? (int)$id : 0;
        if ($targetId !== $callerEmpId) {
            $teamIds = function_exists('getEmployeeDescendantIds')
                ? array_map('intval', getEmployeeDescendantIds($db, $callerEmpId))
                : [];
            if (!in_array($targetId, $teamIds, true)) {
                http_response_code(403);
                echo json_encode(['message' => 'Unauthorized: You can only view employees within your reporting hierarchy.']);
                return;
            }
        }
    } elseif (!$hasFullDirectoryRole) {
        $userId = (int)($caller['user_id'] ?? $caller['id'] ?? 0);
        $callerEmpId = !empty($caller['employee_id'])
            ? (int)$caller['employee_id']
            : (function_exists('getLoggedInEmployeeId') ? (int)getLoggedInEmployeeId($userId, $db) : 0);
        $targetId = is_numeric($id) ? (int)$id : 0;
        if ($callerEmpId <= 0 || $targetId !== $callerEmpId) {
            http_response_code(403);
            echo json_encode(['message' => 'Unauthorized: You can only view your own employee record.']);
            return;
        }
    }

    $stmt = $db->prepare("
        SELECT
            e.*,
            d.id as dept_id, d.name as dept_name,
            des.id as desig_id, des.title as desig_title
        FROM employees e
        LEFT JOIN departments d ON e.department_id = d.id
        LEFT JOIN designations des ON e.designation_id = des.id
        WHERE e.id = :id AND e.deleted_at IS NULL
    ");
    $stmt->execute(['id' => $id]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);

    if ($row) {
        if ($row['dept_id']) {
            $row['department'] = ['id' => $row['dept_id'], 'name' => $row['dept_name']];
        }
        if ($row['desig_id']) {
            $row['designation'] = ['id' => $row['desig_id'], 'title' => $row['desig_title']];
        }

        // Fetch User Info if user_id exists
        if ($row['user_id']) {
            $userStmt = $db->prepare("SELECT email FROM users WHERE id = :user_id");
            $userStmt->execute(['user_id' => $row['user_id']]);
            $userRow = $userStmt->fetch(PDO::FETCH_ASSOC);
            if ($userRow) {
                $row['user'] = ['email' => $userRow['email']];
            }
        }

        // Fetch Manager Info if manager_id exists
        if ($row['manager_id']) {
            $mgrStmt = $db->prepare("SELECT first_name, last_name, designation_id FROM employees WHERE id = :manager_id");
            $mgrStmt->execute(['manager_id' => $row['manager_id']]);
            $mgrRow = $mgrStmt->fetch(PDO::FETCH_ASSOC);
            if ($mgrRow) {
                $row['manager'] = [
                    'first_name' => $mgrRow['first_name'],
                    'last_name' => $mgrRow['last_name']
                ];
            }
        }

        // Fetch Employment Histories
        $histStmt = $db->prepare("SELECT * FROM employment_histories WHERE employee_id = :employee_id ORDER BY start_date DESC");
        $histStmt->execute(['employee_id' => $id]);
        $row['employment_histories'] = $histStmt->fetchAll(PDO::FETCH_ASSOC);

        echo json_encode($row);
    } else {
        http_response_code(404);
        echo json_encode(['message' => 'Employee not found']);
    }
});

// Helper function to create user credentials and assign role to an employee
function createEmployeeUserCredentials($db, $employeeId, $password, $requestedRole, $caller) {
    $callerRoles = $caller['roles'] ?? [];
    $isSuperAdmin = in_array('Super Admin', $callerRoles, true);
    $isHrAdmin = in_array('HR Admin', $callerRoles, true);

    if (!$isSuperAdmin && !$isHrAdmin) {
        throw new Exception("Unauthorized: Only Super Admin or HR Admin can create login accounts.", 403);
    }

    if (strlen($password) < 8) {
        throw new Exception("Password must be at least 8 characters.", 400);
    }

    $requestedRole = trim($requestedRole ?: 'Employee');
    if ($requestedRole === '') {
        $requestedRole = 'Employee';
    }

    // Role validation from database
    $roleStmt = $db->prepare("SELECT id, name FROM roles WHERE name = :name LIMIT 1");
    $roleStmt->execute(['name' => $requestedRole]);
    $roleRow = $roleStmt->fetch(PDO::FETCH_ASSOC);

    if (!$roleRow) {
        throw new Exception("Invalid role specified: '{$requestedRole}'.", 400);
    }

    // Authorization check: Only Super Admin can grant Super Admin
    if ($requestedRole === 'Super Admin' && !$isSuperAdmin) {
        throw new Exception("Unauthorized: Only Super Admin can assign the Super Admin role.", 403);
    }

    $empStmt = $db->prepare("SELECT id, first_name, last_name, email, user_id FROM employees WHERE id = :id AND deleted_at IS NULL");
    $empStmt->execute(['id' => $employeeId]);
    $emp = $empStmt->fetch(PDO::FETCH_ASSOC);

    if (!$emp) {
        throw new Exception("Employee not found", 404);
    }

    if (!empty($emp['user_id'])) {
        throw new Exception("This employee already has a linked login account.", 400);
    }

    if (empty($emp['email'])) {
        throw new Exception("Employee must have an email address to create a login account.", 400);
    }

    // Check duplicate email in users
    $checkEmail = $db->prepare("SELECT id FROM users WHERE email = :email LIMIT 1");
    $checkEmail->execute(['email' => $emp['email']]);
    if ($checkEmail->fetch()) {
        throw new Exception("A user account with email '{$emp['email']}' already exists.", 400);
    }

    $hashed = password_hash($password, PASSWORD_BCRYPT);
    $userName = trim(($emp['first_name'] ?? '') . ' ' . ($emp['last_name'] ?? ''));
    if ($userName === '') {
        $userName = $requestedRole . ' User';
    }

    $userStmt = $db->prepare("INSERT INTO users (name, email, password, created_at, updated_at) VALUES (:name, :email, :password, NOW(), NOW())");
    $userStmt->execute([
        'name' => $userName,
        'email' => $emp['email'],
        'password' => $hashed
    ]);

    $userId = $db->lastInsertId();

    // Assign role in model_has_roles
    $assignStmt = $db->prepare("
        INSERT INTO model_has_roles (role_id, model_type, model_id)
        VALUES (:role_id, :model_type, :model_id)
    ");
    $assignStmt->execute([
        'role_id' => $roleRow['id'],
        'model_type' => 'App\Models\User',
        'model_id' => $userId
    ]);

    $updateEmp = $db->prepare("UPDATE employees SET user_id = :user_id, updated_at = NOW() WHERE id = :id");
    $updateEmp->execute(['user_id' => $userId, 'id' => $employeeId]);

    return [
        'user_id' => $userId,
        'email' => $emp['email'],
        'role' => $roleRow['name']
    ];
}

Router::post('/api/employees', function() {
    $caller = Auth::user();
    if (!callerHasAnyRole($caller, ['Super Admin', 'HR Admin', 'HR Executive'])) {
        http_response_code(403);
        echo json_encode(['message' => 'Unauthorized: You do not have permission to create employees.']);
        return;
    }
    global $input;
    $db = Database::getConnection();

    $hrScope = resolveHrAdminHierarchyScope($db, $caller) ?? resolveHrExecutiveHierarchyScope($db, $caller);
    if ($hrScope !== null) {
        if ($hrScope['caller_emp_id'] <= 0) {
            http_response_code(403);
            echo json_encode(['message' => 'Unauthorized: Your account is not linked to an employee profile.']);
            return;
        }
        $proposedManagerId = !empty($input['manager_id']) ? (int)$input['manager_id'] : null;
        if ($proposedManagerId === null || ($proposedManagerId !== $hrScope['caller_emp_id'] && !in_array($proposedManagerId, $hrScope['team_ids'], true))) {
            http_response_code(403);
            echo json_encode(['message' => 'Unauthorized: You can only create employees within your own reporting hierarchy.']);
            return;
        }
    }

    $createCreds = !empty($input['create_credentials']);
    $password = $input['password'] ?? '';
    $requestedRole = $input['role'] ?? 'Employee';

    // Validate inputs
    $email = trim($input['email'] ?? '');
    if ($email === '') {
        http_response_code(400);
        echo json_encode(['message' => 'Email address is required.']);
        return;
    }

    $doj = !empty($input['date_of_joining']) ? trim((string)$input['date_of_joining']) : date('Y-m-d');
    $exitDate = !empty($input['exit_date']) ? trim((string)$input['exit_date']) : null;
    if ($exitDate !== null) {
        $dtExit = DateTimeImmutable::createFromFormat('!Y-m-d', $exitDate);
        if (!$dtExit || $dtExit->format('Y-m-d') !== $exitDate) {
            http_response_code(422);
            echo json_encode(['message' => 'Validation error: exit_date must be a valid YYYY-MM-DD date.']);
            return;
        }
        if ($exitDate < $doj) {
            http_response_code(422);
            echo json_encode(['message' => 'Validation error: exit_date cannot be earlier than date_of_joining.']);
            return;
        }
    }

    try {
        $db->beginTransaction();

        // Check if employee with same email already exists (active)
        $checkEmp = $db->prepare("SELECT id FROM employees WHERE email = :email AND deleted_at IS NULL LIMIT 1");
        $checkEmp->execute(['email' => $email]);
        if ($checkEmp->fetch()) {
            throw new Exception("An employee with email '{$email}' already exists.", 400);
        }

        $stmt = $db->prepare("
            INSERT INTO employees (
                employee_code, first_name, last_name, email, phone, mobile_test_id, gender,
                date_of_birth, date_of_joining, exit_date, department_id, designation_id,
                job_level, grade, manager_id, employment_type, employment_status,
                work_location, business_unit, work_shift, address, city, state, country,
                postal_code, emergency_contact_name, emergency_contact_relationship, emergency_contact_phone,
                demo_uan, pf_member, pf_contribution_basis, esi_member, gratuity_eligible,
                demo_pan, masked_aadhaar, masked_bank_account, demo_ifsc,
                created_at, updated_at
            ) VALUES (
                :employee_code, :first_name, :last_name, :email, :phone, :mobile_test_id, :gender,
                :date_of_birth, :date_of_joining, :exit_date, :department_id, :designation_id,
                :job_level, :grade, :manager_id, :employment_type, :employment_status,
                :work_location, :business_unit, :work_shift, :address, :city, :state, :country,
                :postal_code, :emergency_contact_name, :emergency_contact_relationship, :emergency_contact_phone,
                :demo_uan, :pf_member, :pf_contribution_basis, :esi_member, :gratuity_eligible,
                :demo_pan, :masked_aadhaar, :masked_bank_account, :demo_ifsc,
                NOW(), NOW()
            )
        ");

        $stmt->execute([
            'employee_code' => !empty($input['employee_code']) ? $input['employee_code'] : null,
            'first_name' => $input['first_name'] ?? null,
            'last_name' => $input['last_name'] ?? null,
            'email' => $email,
            'phone' => !empty($input['phone']) ? $input['phone'] : null,
            'mobile_test_id' => !empty($input['mobile_test_id']) ? $input['mobile_test_id'] : null,
            'gender' => !empty($input['gender']) ? $input['gender'] : null,
            'date_of_birth' => !empty($input['date_of_birth']) ? $input['date_of_birth'] : null,
            'date_of_joining' => $doj,
            'exit_date' => $exitDate,
            'department_id' => !empty($input['department_id']) ? $input['department_id'] : null,
            'designation_id' => !empty($input['designation_id']) ? $input['designation_id'] : null,
            'job_level' => !empty($input['job_level']) ? $input['job_level'] : 'Mid-Level',
            'grade' => !empty($input['grade']) ? $input['grade'] : null,
            'manager_id' => !empty($input['manager_id']) ? $input['manager_id'] : null,
            'employment_type' => !empty($input['employment_type']) ? $input['employment_type'] : 'Full-time',
            'employment_status' => !empty($input['employment_status']) ? $input['employment_status'] : 'Active',
            'work_location' => !empty($input['work_location']) ? $input['work_location'] : 'Headquarters',
            'business_unit' => !empty($input['business_unit']) ? $input['business_unit'] : null,
            'work_shift' => !empty($input['work_shift']) ? $input['work_shift'] : 'Day Shift (9 AM - 5 PM)',
            'address' => !empty($input['address']) ? $input['address'] : null,
            'city' => !empty($input['city']) ? $input['city'] : null,
            'state' => !empty($input['state']) ? $input['state'] : null,
            'country' => !empty($input['country']) ? $input['country'] : null,
            'postal_code' => !empty($input['postal_code']) ? $input['postal_code'] : null,
            'emergency_contact_name' => !empty($input['emergency_contact_name']) ? $input['emergency_contact_name'] : null,
            'emergency_contact_relationship' => !empty($input['emergency_contact_relationship']) ? $input['emergency_contact_relationship'] : null,
            'emergency_contact_phone' => !empty($input['emergency_contact_phone']) ? $input['emergency_contact_phone'] : null,
            'demo_uan' => !empty($input['demo_uan']) ? $input['demo_uan'] : null,
            'pf_member' => in_array(($input['pf_member'] ?? ''), ['Yes', 'No'], true) ? $input['pf_member'] : null,
            'pf_contribution_basis' => !empty($input['pf_contribution_basis']) ? $input['pf_contribution_basis'] : null,
            'esi_member' => in_array(($input['esi_member'] ?? ''), ['Yes', 'No'], true) ? $input['esi_member'] : null,
            'gratuity_eligible' => in_array(($input['gratuity_eligible'] ?? ''), ['Yes', 'No'], true) ? $input['gratuity_eligible'] : null,
            'demo_pan' => !empty($input['demo_pan']) ? $input['demo_pan'] : null,
            'masked_aadhaar' => !empty($input['masked_aadhaar']) ? $input['masked_aadhaar'] : null,
            'masked_bank_account' => !empty($input['masked_bank_account']) ? $input['masked_bank_account'] : null,
            'demo_ifsc' => !empty($input['demo_ifsc']) ? $input['demo_ifsc'] : null,
        ]);

        $employeeId = $db->lastInsertId();

        $credResult = null;
        if ($createCreds) {
            $credResult = createEmployeeUserCredentials($db, $employeeId, $password, $requestedRole, $caller);
        }

        $db->commit();

        $response = [
            'message' => 'Employee created successfully',
            'id' => $employeeId
        ];
        if ($credResult) {
            $response['user'] = $credResult;
        }

        echo json_encode($response);
    } catch (Exception $e) {
        if ($db->inTransaction()) {
            $db->rollBack();
        }
        $code = $e->getCode();
        http_response_code(($code >= 400 && $code < 600) ? $code : 400);
        echo json_encode(['message' => $e->getMessage()]);
    }
});

Router::put('/api/employees/{id}', function($id) {
    $caller = Auth::user();
    if (!callerHasAnyRole($caller, ['Super Admin', 'HR Admin', 'HR Executive'])) {
        http_response_code(403);
        echo json_encode(['message' => 'Unauthorized: You do not have permission to update employees.']);
        return;
    }
    global $input;
    $db = Database::getConnection();

    $targetEmpId = is_numeric($id) ? (int)$id : 0;
    $authCheck = authorizeHrAdminTargetEmployee($db, $caller, $targetEmpId, false);
    if ($authCheck['ok']) {
        $authCheck = authorizeHrExecutiveTargetEmployee($db, $caller, $targetEmpId, false);
    }
    if (!$authCheck['ok']) {
        http_response_code($authCheck['status']);
        echo json_encode(['message' => $authCheck['message']]);
        return;
    }

    $hrScope = resolveHrAdminHierarchyScope($db, $caller) ?? resolveHrExecutiveHierarchyScope($db, $caller);
    if ($hrScope !== null) {
        $proposedManagerId = !empty($input['manager_id']) ? (int)$input['manager_id'] : null;
        if (
            $proposedManagerId === null
            || $proposedManagerId === $targetEmpId
            || ($proposedManagerId !== $hrScope['caller_emp_id'] && !in_array($proposedManagerId, $hrScope['team_ids'], true))
        ) {
            http_response_code(403);
            echo json_encode(['message' => 'Unauthorized: You cannot assign a reporting manager outside your reporting hierarchy.']);
            return;
        }
        if (function_exists('getEmployeeDescendantIds') && in_array($proposedManagerId, getEmployeeDescendantIds($db, $targetEmpId), true)) {
            http_response_code(422);
            echo json_encode(['message' => 'Validation error: Circular reporting relationship detected.']);
            return;
        }
    }

    $doj = !empty($input['date_of_joining']) ? trim((string)$input['date_of_joining']) : date('Y-m-d');
    $exitDate = !empty($input['exit_date']) ? trim((string)$input['exit_date']) : null;
    if ($exitDate !== null) {
        $dtExit = DateTimeImmutable::createFromFormat('!Y-m-d', $exitDate);
        if (!$dtExit || $dtExit->format('Y-m-d') !== $exitDate) {
            http_response_code(422);
            echo json_encode(['message' => 'Validation error: exit_date must be a valid YYYY-MM-DD date.']);
            return;
        }
        if ($exitDate < $doj) {
            http_response_code(422);
            echo json_encode(['message' => 'Validation error: exit_date cannot be earlier than date_of_joining.']);
            return;
        }
    }

    try {
        $stmt = $db->prepare("
            UPDATE employees SET
                employee_code = :employee_code, first_name = :first_name, last_name = :last_name,
                email = :email, phone = :phone, mobile_test_id = :mobile_test_id, gender = :gender, date_of_birth = :date_of_birth,
                date_of_joining = :date_of_joining, exit_date = :exit_date, department_id = :department_id,
                designation_id = :designation_id, job_level = :job_level, grade = :grade, manager_id = :manager_id,
                employment_type = :employment_type, employment_status = :employment_status,
                work_location = :work_location, business_unit = :business_unit, work_shift = :work_shift, address = :address,
                city = :city, state = :state, country = :country, postal_code = :postal_code,
                emergency_contact_name = :emergency_contact_name,
                emergency_contact_relationship = :emergency_contact_relationship,
                emergency_contact_phone = :emergency_contact_phone,
                demo_uan = :demo_uan, pf_member = :pf_member, pf_contribution_basis = :pf_contribution_basis,
                esi_member = :esi_member, gratuity_eligible = :gratuity_eligible, demo_pan = :demo_pan,
                masked_aadhaar = :masked_aadhaar, masked_bank_account = :masked_bank_account, demo_ifsc = :demo_ifsc,
                updated_at = NOW()
            WHERE id = :id
        ");
        $stmt->execute([
            'id' => $id,
            'employee_code' => !empty($input['employee_code']) ? $input['employee_code'] : null,
            'first_name' => $input['first_name'] ?? null,
            'last_name' => $input['last_name'] ?? null,
            'email' => $input['email'] ?? null,
            'phone' => !empty($input['phone']) ? $input['phone'] : null,
            'mobile_test_id' => !empty($input['mobile_test_id']) ? $input['mobile_test_id'] : null,
            'gender' => !empty($input['gender']) ? $input['gender'] : null,
            'date_of_birth' => !empty($input['date_of_birth']) ? $input['date_of_birth'] : null,
            'date_of_joining' => $doj,
            'exit_date' => $exitDate,
            'department_id' => !empty($input['department_id']) ? $input['department_id'] : null,
            'designation_id' => !empty($input['designation_id']) ? $input['designation_id'] : null,
            'job_level' => !empty($input['job_level']) ? $input['job_level'] : 'Mid-Level',
            'grade' => !empty($input['grade']) ? $input['grade'] : null,
            'manager_id' => !empty($input['manager_id']) ? $input['manager_id'] : null,
            'employment_type' => !empty($input['employment_type']) ? $input['employment_type'] : 'Full-time',
            'employment_status' => !empty($input['employment_status']) ? $input['employment_status'] : 'Active',
            'work_location' => !empty($input['work_location']) ? $input['work_location'] : 'Headquarters',
            'business_unit' => !empty($input['business_unit']) ? $input['business_unit'] : null,
            'work_shift' => !empty($input['work_shift']) ? $input['work_shift'] : 'Day Shift (9 AM - 5 PM)',
            'address' => !empty($input['address']) ? $input['address'] : null,
            'city' => !empty($input['city']) ? $input['city'] : null,
            'state' => !empty($input['state']) ? $input['state'] : null,
            'country' => !empty($input['country']) ? $input['country'] : null,
            'postal_code' => !empty($input['postal_code']) ? $input['postal_code'] : null,
            'emergency_contact_name' => !empty($input['emergency_contact_name']) ? $input['emergency_contact_name'] : null,
            'emergency_contact_relationship' => !empty($input['emergency_contact_relationship']) ? $input['emergency_contact_relationship'] : null,
            'emergency_contact_phone' => !empty($input['emergency_contact_phone']) ? $input['emergency_contact_phone'] : null,
            'demo_uan' => !empty($input['demo_uan']) ? $input['demo_uan'] : null,
            'pf_member' => in_array(($input['pf_member'] ?? ''), ['Yes', 'No'], true) ? $input['pf_member'] : null,
            'pf_contribution_basis' => !empty($input['pf_contribution_basis']) ? $input['pf_contribution_basis'] : null,
            'esi_member' => in_array(($input['esi_member'] ?? ''), ['Yes', 'No'], true) ? $input['esi_member'] : null,
            'gratuity_eligible' => in_array(($input['gratuity_eligible'] ?? ''), ['Yes', 'No'], true) ? $input['gratuity_eligible'] : null,
            'demo_pan' => !empty($input['demo_pan']) ? $input['demo_pan'] : null,
            'masked_aadhaar' => !empty($input['masked_aadhaar']) ? $input['masked_aadhaar'] : null,
            'masked_bank_account' => !empty($input['masked_bank_account']) ? $input['masked_bank_account'] : null,
            'demo_ifsc' => !empty($input['demo_ifsc']) ? $input['demo_ifsc'] : null,
        ]);
        echo json_encode(['message' => 'Employee updated successfully']);
    } catch (PDOException $e) {
        http_response_code(400);
        echo json_encode(['message' => $e->getMessage()]);
    }
});

Router::delete('/api/employees/{id}', function($id) {
    $caller = Auth::user();
    if (!callerHasAnyRole($caller, ['Super Admin', 'HR Admin', 'HR Executive'])) {
        http_response_code(403);
        echo json_encode(['message' => 'Unauthorized: You do not have permission to delete employees.']);
        return;
    }
    $db = Database::getConnection();
    $targetEmpId = is_numeric($id) ? (int)$id : 0;
    $authCheck = authorizeHrAdminTargetEmployee($db, $caller, $targetEmpId, false);
    if ($authCheck['ok']) {
        $authCheck = authorizeHrExecutiveTargetEmployee($db, $caller, $targetEmpId, false);
    }
    if (!$authCheck['ok']) {
        http_response_code($authCheck['status']);
        echo json_encode(['message' => $authCheck['message']]);
        return;
    }
    $stmt = $db->prepare("UPDATE employees SET deleted_at = NOW() WHERE id = :id");
    $stmt->execute(['id' => $id]);
    echo json_encode(['message' => 'Employee deleted successfully']);
});

Router::post('/api/employees/{id}/credentials', function($id) {
    $caller = Auth::user();
    global $input;
    $db = Database::getConnection();

    $authCheck = authorizeHrAdminTargetEmployee($db, $caller, is_numeric($id) ? (int)$id : 0, false);
    if (!$authCheck['ok']) {
        http_response_code($authCheck['status']);
        echo json_encode(['message' => $authCheck['message']]);
        return;
    }

    $password = $input['password'] ?? '';
    $requestedRole = $input['role'] ?? 'Employee';

    try {
        $db->beginTransaction();
        $credResult = createEmployeeUserCredentials($db, $id, $password, $requestedRole, $caller);
        $db->commit();

        echo json_encode([
            'message' => 'Credentials created successfully',
            'user_id' => $credResult['user_id'],
            'email' => $credResult['email'],
            'role' => $credResult['role']
        ]);
    } catch (Exception $e) {
        if ($db->inTransaction()) {
            $db->rollBack();
        }
        $code = $e->getCode();
        http_response_code(($code >= 400 && $code < 600) ? $code : 400);
        echo json_encode(['message' => $e->getMessage()]);
    }
});

Router::post('/api/employees/{id}/password', function($id) {
    $caller = Auth::user();
    global $input;
    $db = Database::getConnection();

    $callerRoles = $caller['roles'] ?? [];
    if (!empty($caller['role']) && !in_array($caller['role'], $callerRoles, true)) {
        $callerRoles[] = $caller['role'];
    }
    if (!in_array('Super Admin', $callerRoles, true) && !in_array('HR Admin', $callerRoles, true)) {
        http_response_code(403);
        echo json_encode(['message' => 'Unauthorized: Only Super Admin or HR Admin can change employee passwords.']);
        return;
    }

    $authCheck = authorizeHrAdminTargetEmployee($db, $caller, is_numeric($id) ? (int)$id : 0, false);
    if (!$authCheck['ok']) {
        http_response_code($authCheck['status']);
        echo json_encode(['message' => $authCheck['message']]);
        return;
    }

    $password = $input['password'] ?? '';
    if (strlen($password) < 8) {
        http_response_code(400);
        echo json_encode(['message' => 'Password must be at least 8 characters.']);
        return;
    }

    try {
        $empStmt = $db->prepare("SELECT user_id FROM employees WHERE id = :id");
        $empStmt->execute(['id' => $id]);
        $emp = $empStmt->fetch(PDO::FETCH_ASSOC);

        if (!$emp || !$emp['user_id']) throw new Exception("User account not found");

        $hashed = password_hash($password, PASSWORD_BCRYPT);
        $updateStmt = $db->prepare("UPDATE users SET password = :password, updated_at = NOW() WHERE id = :user_id");
        $updateStmt->execute(['password' => $hashed, 'user_id' => $emp['user_id']]);

        echo json_encode(['message' => 'Password changed successfully']);
    } catch (Exception $e) {
        http_response_code(400);
        echo json_encode(['message' => $e->getMessage()]);
    }
});

Router::get('/api/me/profile', function() {
    $userId = Auth::authenticate();
    $db = Database::getConnection();

    $stmt = $db->prepare("SELECT id FROM employees WHERE user_id = :user_id AND deleted_at IS NULL");
    $stmt->execute(['user_id' => $userId]);
    $emp = $stmt->fetch(PDO::FETCH_ASSOC);

    if ($emp) {
        // Mocking a redirect by changing URI and re-running the GET logic
        // For simplicity, returning just ID to let frontend fetch it, or doing internal redirect
        $_SERVER['REQUEST_METHOD'] = 'GET';
        Router::run('GET', '/api/employees/' . $emp['id']);
        exit;
    } else {
        http_response_code(404);
        echo json_encode(['message' => 'Employee profile not found for current user']);
    }
});

Router::get('/api/dashboard/summary', function() {
    $caller = Auth::user();
    $db = Database::getConnection();

    $roles = $caller['roles'] ?? [];
    $isSuperAdmin = in_array('Super Admin', $roles, true);
    $isHrAdmin = in_array('HR Admin', $roles, true);

    if (!$isSuperAdmin && !$isHrAdmin) {
        http_response_code(403);
        echo json_encode(['message' => 'Unauthorized: Dashboard access is restricted to Super Admin and HR Admin.']);
        return;
    }

    // Also verify dashboard.view permission in DB for non-Super Admin roles
    if (!$isSuperAdmin) {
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
        $permStmt->execute(['user_id' => (int)$caller['user_id']]);
        if (!$permStmt->fetchColumn()) {
            http_response_code(403);
            echo json_encode(['message' => 'Unauthorized: Missing dashboard.view permission.']);
            return;
        }
    }

    // Departments
    $departments = $db->query("SELECT id, name FROM departments ORDER BY name ASC")->fetchAll(PDO::FETCH_ASSOC);

    $hrScope = resolveHrAdminHierarchyScope($db, $caller);
    if ($hrScope !== null) {
        $teamIds = $hrScope['team_ids'];
        if (empty($teamIds)) {
            echo json_encode([
                'employees' => [],
                'attendance' => calculateScopedAttendanceSummary($db, []),
                'leaves' => [],
                'job_openings' => [],
                'audit_logs' => [],
                'departments' => $departments,
            ]);
            return;
        }

        $ph = implode(',', array_fill(0, count($teamIds), '?'));

        $empStmt = $db->prepare("
            SELECT e.id, e.user_id, e.first_name, e.last_name, e.date_of_joining AS join_date, e.created_at,
                   d.id AS dept_id, d.name AS dept_name
            FROM employees e
            LEFT JOIN departments d ON e.department_id = d.id
            WHERE e.deleted_at IS NULL AND e.id IN ($ph)
            ORDER BY e.id DESC
        ");
        $empStmt->execute($teamIds);
        $empRows = $empStmt->fetchAll(PDO::FETCH_ASSOC);

        $teamUserIds = [(int)($caller['user_id'] ?? $caller['id'] ?? 0)];
        $employees = [];
        foreach ($empRows as $r) {
            if (!empty($r['user_id'])) {
                $teamUserIds[] = (int)$r['user_id'];
            }
            $employees[] = [
                'id' => $r['id'],
                'first_name' => $r['first_name'],
                'last_name' => $r['last_name'],
                'join_date' => $r['join_date'],
                'created_at' => $r['created_at'],
                'department' => $r['dept_id'] ? ['id' => $r['dept_id'], 'name' => $r['dept_name']] : null,
            ];
        }
        $teamUserIds = array_values(array_unique(array_filter($teamUserIds)));

        $attendanceSummary = calculateScopedAttendanceSummary($db, $teamIds);

        $leaveStmt = $db->prepare("
            SELECT lr.id, lr.status, lt.name AS leave_type
            FROM leave_requests lr
            LEFT JOIN leave_types lt ON lr.leave_type_id = lt.id
            WHERE lr.employee_id IN ($ph)
            ORDER BY lr.id DESC
            LIMIT 200
        ");
        $leaveStmt->execute($teamIds);
        $leaves = $leaveStmt->fetchAll(PDO::FETCH_ASSOC);

        $jobOpenings = $db->query("SELECT id, title, status FROM job_openings WHERE deleted_at IS NULL ORDER BY id DESC")->fetchAll(PDO::FETCH_ASSOC);

        $auditLogs = [];
        if (function_exists('resolveAuditLogAccessScope') && function_exists('buildAuditLogHrAdminWhereClause')) {
            $auditScope = resolveAuditLogAccessScope($db, $caller);
            if (!empty($auditScope['ok']) && !empty($auditScope['restricted']) && !empty($auditScope['allowed_emp_ids'])) {
                [$alWhere, $alParams] = buildAuditLogHrAdminWhereClause($auditScope['allowed_emp_ids']);
                $auditStmt = $db->prepare("
                    SELECT a.id, a.action, a.entity_type AS module, a.created_at
                    FROM audit_logs a
                    WHERE $alWhere
                    ORDER BY a.id DESC
                    LIMIT 5
                ");
                $auditStmt->execute($alParams);
                $auditLogs = $auditStmt->fetchAll(PDO::FETCH_ASSOC);
            }
        }

        echo json_encode([
            'employees' => $employees,
            'attendance' => [
                'stats' => $attendanceSummary['stats'],
                'schedule_meta' => $attendanceSummary['schedule_meta'],
            ],
            'leaves' => $leaves,
            'job_openings' => $jobOpenings,
            'audit_logs' => $auditLogs,
            'departments' => $departments,
        ]);
        return;
    }

    // Employees with department
    $empRows = $db->query("
        SELECT e.id, e.first_name, e.last_name, e.date_of_joining AS join_date, e.created_at,
               d.id AS dept_id, d.name AS dept_name
        FROM employees e
        LEFT JOIN departments d ON e.department_id = d.id
        WHERE e.deleted_at IS NULL
        ORDER BY e.id DESC
    ")->fetchAll(PDO::FETCH_ASSOC);

    $employees = array_map(function($r) {
        return [
            'id' => $r['id'],
            'first_name' => $r['first_name'],
            'last_name' => $r['last_name'],
            'join_date' => $r['join_date'],
            'created_at' => $r['created_at'],
            'department' => $r['dept_id'] ? ['id' => $r['dept_id'], 'name' => $r['dept_name']] : null,
        ];
    }, $empRows);

    // Today's schedule-aware attendance stats (Present, Leave, Absent, Remote, Total)
    $attendanceSummary = calculateOrganizationAttendanceSummary($db);

    // Leave requests
    $leaves = $db->query("
        SELECT lr.id, lr.status, lt.name AS leave_type
        FROM leave_requests lr
        LEFT JOIN leave_types lt ON lr.leave_type_id = lt.id
        ORDER BY lr.id DESC
        LIMIT 200
    ")->fetchAll(PDO::FETCH_ASSOC);

    // Job openings
    $jobOpenings = $db->query("SELECT id, title, status FROM job_openings WHERE deleted_at IS NULL ORDER BY id DESC")->fetchAll(PDO::FETCH_ASSOC);

    // Recent audit logs
    $auditLogs = $db->query("SELECT id, action, entity_type AS module, created_at FROM audit_logs ORDER BY id DESC LIMIT 5")->fetchAll(PDO::FETCH_ASSOC);

    echo json_encode([
        'employees' => $employees,
        'attendance' => [
            'stats' => $attendanceSummary['stats'],
            'schedule_meta' => $attendanceSummary['schedule_meta'],
        ],
        'leaves' => $leaves,
        'job_openings' => $jobOpenings,
        'audit_logs' => $auditLogs,
        'departments' => $departments,
    ]);
});

// Include Module Routes
require_once __DIR__ . '/routes_leave.php';
require_once __DIR__ . '/routes_payroll.php';
require_once __DIR__ . '/routes_overtime.php';
require_once __DIR__ . '/routes_reports.php';
require_once __DIR__ . '/routes_recruitment.php';
require_once __DIR__ . '/routes_performance.php';
require_once __DIR__ . '/routes_training.php';
require_once __DIR__ . '/routes_projects.php';
require_once __DIR__ . '/routes_timesheets.php';
require_once __DIR__ . '/routes_assets.php';
require_once __DIR__ . '/routes_helpdesk.php';
require_once __DIR__ . '/routes_documents.php';
require_once __DIR__ . '/routes_holidays.php';
require_once __DIR__ . '/routes_audit_logs.php';
require_once __DIR__ . '/routes_security.php';
require_once __DIR__ . '/routes_onboarding.php';
require_once __DIR__ . '/routes_candidates_ai.php';
require_once __DIR__ . '/routes_notifications.php';
require_once __DIR__ . '/routes_attendance.php';
require_once __DIR__ . '/routes_attendance_schedule.php';
require_once __DIR__ . '/routes_attendance_corrections.php';
require_once __DIR__ . '/routes_organization.php';
require_once __DIR__ . '/routes_team_requests.php';

// Run the router
Router::run($_SERVER['REQUEST_METHOD'], $requestUri);

