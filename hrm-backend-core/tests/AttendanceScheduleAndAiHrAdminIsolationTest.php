<?php
declare(strict_types=1);

/**
 * AttendanceScheduleAndAiHrAdminIsolationTest.php
 *
 * Stage 10A: Weekly-Off Exceptions & AI HR Assistant - HR Admin Hierarchy Isolation Test Suite.
 * Runs exclusively against hrms_backend_test.
 */

$testDbName = getenv('HRMS_TEST_DB_NAME') ?: 'hrms_backend_test';
$backendDir = dirname(__DIR__);
$envFile = "$backendDir/.env";
$devEnv = file_exists($envFile) ? @parse_ini_file($envFile) : [];
$devDbName = $devEnv['DB_DATABASE'] ?? 'hrms_project';
if (strcasecmp($testDbName, $devDbName) === 0 || stripos($testDbName, 'test') === false) {
    fwrite(STDERR, "FATAL: Unsafe test DB '$testDbName'\n");
    exit(1);
}

$dbHost = getenv('HRMS_TEST_DB_HOST') ?: ($devEnv['DB_HOST'] ?? '127.0.0.1');
$dbPort = getenv('HRMS_TEST_DB_PORT') ?: ($devEnv['DB_PORT'] ?? '3306');
$dbUser = getenv('HRMS_TEST_DB_USERNAME') ?: ($devEnv['DB_USERNAME'] ?? 'root');
$dbPass = getenv('HRMS_TEST_DB_PASSWORD') ?: ($devEnv['DB_PASSWORD'] ?? '');

$db = new PDO("mysql:host=$dbHost;port=$dbPort;dbname=$testDbName;charset=utf8mb4", $dbUser, $dbPass, [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
]);

require_once __DIR__ . '/TestConnectionBridge.php';
TestConnectionBridge::injectAndVerify($db, $testDbName);
echo "Active Test Database: " . $db->query("SELECT DATABASE()")->fetchColumn() . "\n";

require_once "$backendDir/core/Auth.php";
require_once "$backendDir/core/Router.php";

$passed = 0;
$failed = 0;

function assertTrue(bool $cond, string $label, ?array $debugRes = null): void {
    global $passed, $failed;
    if ($cond) {
        $passed++;
        echo "PASS [$label]\n";
    } else {
        $failed++;
        $extra = $debugRes !== null ? ' | status=' . ($debugRes['status'] ?? '?') . ' body=' . substr(json_encode($debugRes['body'] ?? null), 0, 260) : '';
        echo "FAIL [$label]$extra\n";
    }
}

$port = 18115;
$tmpDir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'hrms_wsai_s10a_' . uniqid();
@mkdir($tmpDir, 0777, true);
$routerScript = $tmpDir . DIRECTORY_SEPARATOR . 'router.php';

$cfg = [
    'host' => $dbHost,
    'port' => $dbPort,
    'db' => $testDbName,
    'user' => $dbUser,
    'pass' => $dbPass,
    'backendDir' => $backendDir,
    'bridgeFile' => __DIR__ . '/TestConnectionBridge.php',
];

$routerCode = '<?php
$cfg = ' . var_export($cfg, true) . ';
$subDb = new PDO(
    "mysql:host={$cfg[\'host\']};port={$cfg[\'port\']};dbname={$cfg[\'db\']};charset=utf8mb4",
    $cfg["user"],
    $cfg["pass"],
    [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    ]
);
require_once $cfg["bridgeFile"];
TestConnectionBridge::injectAndVerify($subDb, $cfg["db"]);
chdir($cfg["backendDir"]);
require_once $cfg["backendDir"] . "/index.php";
';
file_put_contents($routerScript, $routerCode);

$phpExe = defined('PHP_BINARY') && PHP_BINARY ? PHP_BINARY : 'php';
$descriptors = [
    0 => ['pipe', 'r'],
    1 => ['file', $tmpDir . DIRECTORY_SEPARATOR . 'server_out.log', 'w'],
    2 => ['file', $tmpDir . DIRECTORY_SEPARATOR . 'server_err.log', 'w'],
];
$serverProc = proc_open("\"$phpExe\" -S 127.0.0.1:$port \"$routerScript\"", $descriptors, $pipes, $backendDir);
if (!is_resource($serverProc)) {
    fwrite(STDERR, "FATAL: Failed to start test HTTP server\n");
    exit(1);
}

$ready = false;
for ($i = 0; $i < 30; $i++) {
    $fp = @fsockopen('127.0.0.1', $port, $errno, $errstr, 0.2);
    if ($fp) {
        fclose($fp);
        $ready = true;
        break;
    }
    usleep(100000);
}
if (!$ready) {
    proc_terminate($serverProc);
    fwrite(STDERR, "FATAL: Test HTTP server did not become ready\n");
    exit(1);
}

function apiCall(string $method, string $path, int $userId, array $payload = []): array {
    global $port;
    $token = Auth::generateToken($userId);
    $url = "http://localhost:$port$path";
    $ch = curl_init($url);
    $headers = [
        "Authorization: Bearer $token",
        "Accept: application/json",
    ];
    curl_setopt($ch, CURLOPT_PROXY, '');
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_CUSTOMREQUEST, $method);
    if (in_array($method, ['POST', 'PUT', 'PATCH'], true)) {
        $headers[] = "Content-Type: application/json";
        curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($payload));
    }
    curl_setopt($ch, CURLOPT_HTTPHEADER, $headers);
    curl_setopt($ch, CURLOPT_TIMEOUT, 10);
    $raw = curl_exec($ch);
    $status = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    $decoded = is_string($raw) ? json_decode($raw, true) : null;
    return [
        'status' => $status,
        'body' => is_array($decoded) ? $decoded : ['raw' => $raw],
    ];
}

$createdUserIds = [];
$createdEmpIds = [];
$createdAttIds = [];
$createdDeptId = null;
$createdDesigId = null;

try {
    $suffix = (string)time() . '_' . rand(100, 999);
    $roleIds = [];
    foreach (['Super Admin', 'HR Admin', 'HR Executive', 'Manager', 'Employee'] as $rName) {
        $stmt = $db->prepare("SELECT id FROM roles WHERE name = ? LIMIT 1");
        $stmt->execute([$rName]);
        $rid = $stmt->fetchColumn();
        if (!$rid) throw new RuntimeException("Missing role '$rName'");
        $roleIds[$rName] = (int)$rid;
    }

    $createdPermId = null;
    $createdRolePerm = false;
    $permId = $db->query("SELECT id FROM permissions WHERE name = 'dashboard.view' LIMIT 1")->fetchColumn();
    if (!$permId) {
        $db->prepare("INSERT INTO permissions (name, guard_name, created_at, updated_at) VALUES ('dashboard.view', 'web', NOW(), NOW())")->execute();
        $permId = (int)$db->lastInsertId();
        $createdPermId = $permId;
    }
    $hasPerm = $db->prepare("SELECT 1 FROM role_has_permissions WHERE permission_id = ? AND role_id = ?");
    $hasPerm->execute([$permId, $roleIds['HR Admin']]);
    if (!$hasPerm->fetchColumn()) {
        $db->prepare("INSERT INTO role_has_permissions (permission_id, role_id) VALUES (?, ?)")->execute([$permId, $roleIds['HR Admin']]);
        $createdRolePerm = true;
    }

    $deptId = (int)$db->query("SELECT id FROM departments LIMIT 1")->fetchColumn();
    if ($deptId <= 0) {
        $db->prepare("INSERT INTO departments (name, description, created_at, updated_at) VALUES (?, 'S10A', NOW(), NOW())")->execute(["S10AW Dept $suffix"]);
        $deptId = (int)$db->lastInsertId();
        $createdDeptId = $deptId;
    }
    $desigId = (int)$db->query("SELECT id FROM designations LIMIT 1")->fetchColumn();
    if ($desigId <= 0) {
        $db->prepare("INSERT INTO designations (title, description, created_at, updated_at) VALUES (?, 'S10A', NOW(), NOW())")->execute(["S10AW Desig $suffix"]);
        $desigId = (int)$db->lastInsertId();
        $createdDesigId = $desigId;
    }

    $createUserAndEmp = function (string $tag, string $roleName, ?int $managerEmpId = null, bool $withEmployee = true) use ($db, $roleIds, $deptId, $desigId, $suffix, &$createdUserIds, &$createdEmpIds): array {
        $email = "s10aw_{$tag}_{$suffix}@test.local";
        $hash = password_hash('Test@123', PASSWORD_BCRYPT);
        $db->prepare("INSERT INTO users (name, email, password, created_at, updated_at) VALUES (?, ?, ?, NOW(), NOW())")->execute(["S10AW $tag", $email, $hash]);
        $uid = (int)$db->lastInsertId();
        $createdUserIds[] = $uid;
        $db->prepare("INSERT INTO model_has_roles (role_id, model_type, model_id) VALUES (?, 'App\\\\Models\\\\User', ?)")->execute([$roleIds[$roleName], $uid]);

        $empId = null;
        if ($withEmployee) {
            $empCode = "S10AW-{$tag}-" . substr($suffix, -4);
            $db->prepare("INSERT INTO employees (employee_code, first_name, last_name, email, department_id, designation_id, manager_id, employment_status, date_of_joining, user_id, created_at, updated_at) VALUES (?, ?, 'User', ?, ?, ?, ?, 'Active', '2025-01-01', ?, NOW(), NOW())")
                ->execute([$empCode, "S10AW_$tag", $email, $deptId, $desigId, $managerEmpId, $uid]);
            $empId = (int)$db->lastInsertId();
            $createdEmpIds[] = $empId;
        }
        return ['user_id' => $uid, 'employee_id' => $empId];
    };

    $superAdmin = $createUserAndEmp('sa', 'Super Admin', null, true);
    $hrAdminA = $createUserAndEmp('hra', 'HR Admin', null, true);
    $mgrA1 = $createUserAndEmp('ma1', 'Manager', $hrAdminA['employee_id'], true);
    $empA2 = $createUserAndEmp('ea2', 'Employee', $mgrA1['employee_id'], true);
    $hrAdminB = $createUserAndEmp('hrb', 'HR Admin', null, true);
    $empB1 = $createUserAndEmp('eb1', 'Employee', $hrAdminB['employee_id'], true);
    $unlinkedHrAdmin = $createUserAndEmp('uhra', 'HR Admin', null, false);
    $hrExec = $createUserAndEmp('hre', 'HR Executive', null, true);

    // 1. Weekly-off Exceptions
    assertTrue(apiCall('PUT', '/api/employees/' . $hrAdminA['employee_id'] . '/weekly-off-exception', $hrAdminA['user_id'], ['weekly_off_days' => [0], 'reason' => 'Self'])['status'] === 200, 'HR Admin A sets own weekly-off exception (200)');
    assertTrue(apiCall('PUT', '/api/employees/' . $empA2['employee_id'] . '/weekly-off-exception', $hrAdminA['user_id'], ['weekly_off_days' => [0, 6], 'reason' => 'Team'])['status'] === 200, 'HR Admin A sets indirect reportee weekly-off exception (200)');
    assertTrue(apiCall('PUT', '/api/employees/' . $empB1['employee_id'] . '/weekly-off-exception', $hrAdminA['user_id'], ['weekly_off_days' => [0], 'reason' => 'Cross'])['status'] === 403, 'HR Admin A blocked from setting B1 weekly-off exception (403)');
    assertTrue(apiCall('PUT', '/api/employees/' . $empA2['employee_id'] . '/weekly-off-exception', $unlinkedHrAdmin['user_id'], ['weekly_off_days' => [0]])['status'] === 403, 'Unlinked HR Admin blocked from setting weekly-off exception (403)');
    assertTrue(apiCall('PUT', '/api/employees/' . $empB1['employee_id'] . '/weekly-off-exception', $superAdmin['user_id'], ['weekly_off_days' => [5], 'reason' => 'SA'])['status'] === 200, 'Super Admin sets B1 weekly-off exception (200)');
    assertTrue(apiCall('PUT', '/api/employees/' . $empA2['employee_id'] . '/weekly-off-exception', $mgrA1['user_id'], ['weekly_off_days' => [0]])['status'] === 403, 'Manager remains denied on weekly-off exception (403)');

    // GET /api/attendance-settings employee_exceptions filtering
    $setA = apiCall('GET', '/api/attendance-settings', $hrAdminA['user_id']);
    $excIdsA = array_map(fn($r) => (int)$r['employee_id'], $setA['body']['employee_exceptions'] ?? []);
    assertTrue(
        $setA['status'] === 200
        && in_array($hrAdminA['employee_id'], $excIdsA, true)
        && in_array($empA2['employee_id'], $excIdsA, true)
        && !in_array($empB1['employee_id'], $excIdsA, true),
        'GET /api/attendance-settings for HR Admin A includes only own + reportees exceptions',
        $setA
    );

    $setU = apiCall('GET', '/api/attendance-settings', $unlinkedHrAdmin['user_id']);
    assertTrue($setU['status'] === 200 && empty($setU['body']['employee_exceptions']), 'Unlinked HR Admin gets empty employee_exceptions');

    $setSA = apiCall('GET', '/api/attendance-settings', $superAdmin['user_id']);
    $excIdsSA = array_map(fn($r) => (int)$r['employee_id'], $setSA['body']['employee_exceptions'] ?? []);
    assertTrue($setSA['status'] === 200 && in_array($empA2['employee_id'], $excIdsSA, true) && in_array($empB1['employee_id'], $excIdsSA, true), 'Super Admin sees all employee_exceptions');

    // DELETE weekly-off exception
    assertTrue(apiCall('DELETE', '/api/employees/' . $empB1['employee_id'] . '/weekly-off-exception', $hrAdminA['user_id'])['status'] === 403, 'HR Admin A blocked from deleting B1 weekly-off exception (403)');
    assertTrue(apiCall('DELETE', '/api/employees/' . $empA2['employee_id'] . '/weekly-off-exception', $hrAdminA['user_id'])['status'] === 200, 'HR Admin A deletes A2 weekly-off exception (200)');
    assertTrue(apiCall('DELETE', '/api/employees/' . $hrAdminA['employee_id'] . '/weekly-off-exception', $hrAdminA['user_id'])['status'] === 200, 'HR Admin A deletes own weekly-off exception (200)');
    assertTrue(apiCall('DELETE', '/api/employees/' . $empB1['employee_id'] . '/weekly-off-exception', $superAdmin['user_id'])['status'] === 200, 'Super Admin deletes B1 weekly-off exception (200)');

    // 2. AI HR Assistant Context Isolation (direct call to buildHrAssistantContext)
    $today = date('Y-m-d');
    $db->prepare("INSERT INTO attendances (employee_id, attendance_date, check_in, status, created_at, updated_at) VALUES (?, ?, NOW(), 'Present', NOW(), NOW())")->execute([$empB1['employee_id'], $today]);
    $createdAttIds[] = (int)$db->lastInsertId();
    $db->prepare("INSERT INTO attendances (employee_id, attendance_date, check_in, status, created_at, updated_at) VALUES (?, ?, NOW(), 'Present', NOW(), NOW())")->execute([$empA2['employee_id'], $today]);
    $createdAttIds[] = (int)$db->lastInsertId();

    require_once "$backendDir/routes_organization.php";
    require_once "$backendDir/routes_attendance_schedule.php";
    require_once "$backendDir/routes_candidates_ai.php";

    if (!function_exists('resolveHrAdminHierarchyScope')) {
        function resolveHrAdminHierarchyScope(PDO $db, array $caller): ?array {
            $roles = $caller['roles'] ?? [];
            if (!empty($caller['role']) && !in_array($caller['role'], $roles, true)) $roles[] = $caller['role'];
            if (in_array('Super Admin', $roles, true) || !in_array('HR Admin', $roles, true)) return null;
            $callerEmpId = !empty($caller['employee_id']) ? (int)$caller['employee_id'] : 0;
            $teamIds = ($callerEmpId > 0 && function_exists('getEmployeeDescendantIds'))
                ? array_values(array_filter(array_unique(array_map('intval', getEmployeeDescendantIds($db, $callerEmpId))), fn($id) => $id !== $callerEmpId))
                : [];
            return ['is_hr_admin' => true, 'caller_emp_id' => $callerEmpId, 'team_ids' => $teamIds];
        }
    }

    $resolveCaller = function (int $uid): array {
        $u = Auth::resolveUser($uid);
        if (!isset($u['user_id'])) $u['user_id'] = $uid;
        return $u;
    };

    $ctxHRA = buildRoleScopedAssistantContext($db, $resolveCaller($hrAdminA['user_id']));
    assertTrue(
        in_array('hr_admin_reporting_hierarchy', $ctxHRA['access_scope'] ?? [], true)
        && (int)($ctxHRA['employees_summary']['total_active_roster'] ?? -1) === 2
        && (int)($ctxHRA['employees_summary']['total_employees'] ?? -1) === 2
        && !isset($ctxHRA['organization_attendance_today'])
        && (int)($ctxHRA['hierarchy_attendance_today']['present_today'] ?? -1) === 1
        && isset($ctxHRA['my_today_attendance'], $ctxHRA['my_leave_balances'], $ctxHRA['my_leave_requests_summary']),
        'AI Assistant HR Admin A context scoped to 2 reportees (1 present, excludes self and B1) while preserving personal my_* context',
        ['status' => 200, 'body' => $ctxHRA]
    );

    $ctxHRU = buildRoleScopedAssistantContext($db, $resolveCaller($unlinkedHrAdmin['user_id']));
    assertTrue(
        in_array('hr_admin_reporting_hierarchy', $ctxHRU['access_scope'] ?? [], true)
        && (int)($ctxHRU['employees_summary']['total_active_roster'] ?? -1) === 0
        && (int)($ctxHRU['hierarchy_attendance_today']['present_today'] ?? -1) === 0,
        'AI Assistant Unlinked HR Admin receives zeroed scoped context',
        ['status' => 200, 'body' => $ctxHRU]
    );

    $ctxSA = buildRoleScopedAssistantContext($db, $resolveCaller($superAdmin['user_id']));
    $saPrompt = buildHrAssistantSystemPrompt($ctxSA);
    assertTrue(
        in_array('organization_overview', $ctxSA['access_scope'] ?? [], true)
        && !empty($ctxSA['hierarchy_scope_note'])
        && stripos((string)$ctxSA['hierarchy_scope_note'], 'organization-wide') !== false
        && (int)($ctxSA['employees_summary']['total_active_roster'] ?? 0) >= 7
        && isset($ctxSA['organization_attendance_today'])
        && strpos($saPrompt, 'hierarchy_scope_note') !== false
        && strpos($saPrompt, 'Do NOT introduce unrelated metrics') !== false
        && strpos($saPrompt, 'ask which two counts they are comparing') !== false
        && strpos($saPrompt, 'data synchronization problems') !== false
        && strpos($saPrompt, '0 is a valid count') !== false,
        'AI Assistant Super Admin retains organization-wide context, hierarchy_scope_note, and grounding rules',
        ['status' => 200, 'body' => $ctxSA]
    );

    $ctxHRE = buildRoleScopedAssistantContext($db, $resolveCaller($hrExec['user_id']));
    assertTrue(
        in_array('hr_executive_scoped', $ctxHRE['access_scope'] ?? [], true)
        && strpos((string)($ctxHRE['hierarchy_scope_note'] ?? ''), 'HR Executive') !== false
        && stripos((string)($ctxHRE['hierarchy_scope_note'] ?? ''), 'organization-wide') === false,
        'AI Assistant HR Executive retains existing scope with HR Executive hierarchy note (not Super Admin note)'
    );

    $ctxMgr = buildRoleScopedAssistantContext($db, $resolveCaller($mgrA1['user_id']));
    assertTrue(
        in_array('manager_reporting_team', $ctxMgr['access_scope'] ?? [], true)
        && isset($ctxMgr['hierarchy_scope_note'])
        && stripos((string)$ctxMgr['hierarchy_scope_note'], 'organization-wide') === false
        && isset($ctxMgr['employees_summary']['total_reportees'], $ctxMgr['my_team_summary']['team_absent_today'], $ctxMgr['team_leave_summary']['pending_my_approval']),
        'AI Assistant Manager retains reporting team scope with Manager hierarchy note and scoped summaries'
    );

    $ctxEmp = buildRoleScopedAssistantContext($db, $resolveCaller($empA2['user_id']));
    assertTrue(
        in_array('employee_self_service_only', $ctxEmp['access_scope'] ?? [], true)
        && !isset($ctxEmp['employees_summary'])
        && isset($ctxEmp['my_today_attendance'], $ctxEmp['my_attendance_summary'], $ctxEmp['my_leave_balances'], $ctxEmp['my_leave_requests_summary'], $ctxEmp['my_recent_leave_requests']),
        'AI Assistant Employee retains self-service only scope with personal attendance and leave context'
    );
} finally {
    proc_terminate($serverProc);
    @proc_close($serverProc);

    if (!empty($createdAttIds)) {
        $in = implode(',', array_map('intval', $createdAttIds));
        $db->exec("DELETE FROM attendances WHERE id IN ($in)");
    }
    if (!empty($createdEmpIds)) {
        $in = implode(',', array_map('intval', $createdEmpIds));
        $db->exec("DELETE FROM employee_weekly_off_exceptions WHERE employee_id IN ($in)");
        $db->exec("DELETE FROM employees WHERE id IN ($in)");
    }
    if (!empty($createdUserIds)) {
        $in = implode(',', array_map('intval', $createdUserIds));
        $db->exec("DELETE FROM model_has_roles WHERE model_id IN ($in)");
        $db->exec("DELETE FROM users WHERE id IN ($in)");
    }
    if (!empty($createdRolePerm) && !empty($permId) && !empty($roleIds['HR Admin'])) {
        $db->prepare("DELETE FROM role_has_permissions WHERE permission_id = ? AND role_id = ?")->execute([$permId, $roleIds['HR Admin']]);
    }
    if (!empty($createdPermId)) {
        $db->prepare("DELETE FROM permissions WHERE id = ?")->execute([$createdPermId]);
    }
    if ($createdDesigId !== null) $db->prepare("DELETE FROM designations WHERE id = ?")->execute([$createdDesigId]);
    if ($createdDeptId !== null) $db->prepare("DELETE FROM departments WHERE id = ?")->execute([$createdDeptId]);
    @array_map('unlink', glob($tmpDir . DIRECTORY_SEPARATOR . '*'));
    @rmdir($tmpDir);
}

echo "\nSUMMARY: Passed=$passed, Failed=$failed\n";
exit($failed > 0 ? 1 : 0);
