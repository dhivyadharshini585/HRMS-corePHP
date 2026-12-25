<?php
declare(strict_types=1);

/**
 * EmployeeDataIsolationTest.php
 *
 * Verifies Employee-role data isolation across:
 * 1. Attendance Reports & CSV Export
 * 2. Leave Reports & CSV Export
 * 3. Organization Tree & Upward Chain
 * 4. Employee Directory & Detail endpoints + /api/me/profile
 *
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

$passed = 0;
$failed = 0;

function assertTrue(bool $cond, string $label, ?array $debugRes = null): void {
    global $passed, $failed;
    if ($cond) {
        $passed++;
        echo "PASS [$label]\n";
    } else {
        $failed++;
        $extra = $debugRes !== null
            ? ' | status=' . ($debugRes['status'] ?? '?') . ' body=' . substr(json_encode($debugRes['body'] ?? null), 0, 260)
            : '';
        echo "FAIL [$label]$extra\n";
    }
}

function collectTreeIds(array $nodes): array {
    $ids = [];
    foreach ($nodes as $n) {
        if (isset($n['id'])) $ids[] = (int)$n['id'];
        if (!empty($n['children'])) {
            $ids = array_merge($ids, collectTreeIds($n['children']));
        }
    }
    return $ids;
}

$port = 18139;
$tmpDir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'hrms_emp_iso_' . uniqid();
@mkdir($tmpDir, 0777, true);
$routerScript = $tmpDir . DIRECTORY_SEPARATOR . 'router.php';

$cfg = [
    'host'       => $dbHost,
    'port'       => $dbPort,
    'db'         => $testDbName,
    'user'       => $dbUser,
    'pass'       => $dbPass,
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

function apiReq(string $method, string $path, string $token, $body = null): array {
    global $port;
    $url = "http://127.0.0.1:$port$path";
    $headers = "Authorization: Bearer $token\r\nAccept: application/json\r\n";
    $content = null;
    if ($body !== null) {
        $headers .= "Content-Type: application/json\r\n";
        $content = json_encode($body);
    }
    $ctx = stream_context_create([
        'http' => [
            'method'        => $method,
            'header'        => $headers,
            'content'       => $content,
            'ignore_errors' => true,
            'timeout'       => 15,
        ],
    ]);
    $raw = @file_get_contents($url, false, $ctx);
    $status = 0;
    if (!empty($http_response_header[0]) && preg_match('/\s(\d{3})\s/', $http_response_header[0], $m)) {
        $status = (int)$m[1];
    }
    $decoded = is_string($raw) ? json_decode($raw, true) : null;
    return [
        'status' => $status,
        'body'   => $decoded ?? $raw,
        'raw'    => $raw,
    ];
}

$suffix = 'EMPISO_' . time();
$createdUsers = [];
$createdEmps = [];
$createdAtts = [];
$createdLeaveReqs = [];
$createdDeptId = null;
$createdDesigId = null;

try {
    $roleIds = [];
    foreach (['Super Admin', 'HR Admin', 'HR Executive', 'Manager', 'Employee'] as $rName) {
        $stmt = $db->prepare("SELECT id FROM roles WHERE name = ? LIMIT 1");
        $stmt->execute([$rName]);
        $rId = $stmt->fetchColumn();
        if (!$rId) {
            throw new RuntimeException("Required role '$rName' not found in $testDbName");
        }
        $roleIds[$rName] = (int)$rId;
    }
    $finRoleId = $db->query("SELECT id FROM roles WHERE name = 'Finance/Payroll Admin' LIMIT 1")->fetchColumn();
    if ($finRoleId) {
        $roleIds['Finance/Payroll Admin'] = (int)$finRoleId;
    }

    $db->prepare("INSERT INTO departments (name, description, created_at, updated_at) VALUES (?, 'EMPISO', NOW(), NOW())")
        ->execute(["Dept $suffix"]);
    $createdDeptId = (int)$db->lastInsertId();

    $desigId = (int)$db->query("SELECT id FROM designations LIMIT 1")->fetchColumn();
    if ($desigId <= 0) {
        $db->prepare("INSERT INTO designations (title, created_at, updated_at) VALUES (?, NOW(), NOW())")
            ->execute(["Desig $suffix"]);
        $createdDesigId = (int)$db->lastInsertId();
        $desigId = $createdDesigId;
    }

    $leaveTypeId = (int)$db->query("SELECT id FROM leave_types WHERE is_active = 1 AND is_unpaid = 0 LIMIT 1")->fetchColumn();
    if ($leaveTypeId <= 0) {
        throw new RuntimeException("No active leave_type found in $testDbName");
    }

    $createUserWithRole = function (string $key, string $roleName) use ($db, $roleIds, $suffix, &$createdUsers): array {
        $email = strtolower($key) . ".$suffix@test.local";
        $passHash = password_hash('Test@1234', PASSWORD_BCRYPT);
        $db->prepare("INSERT INTO users (name, email, password, created_at, updated_at) VALUES (?, ?, ?, NOW(), NOW())")
            ->execute(["$key $suffix", $email, $passHash]);
        $uId = (int)$db->lastInsertId();
        $createdUsers[] = $uId;
        $db->prepare("INSERT INTO model_has_roles (role_id, model_type, model_id) VALUES (?, 'App\\\\Models\\\\User', ?)")
            ->execute([$roleIds[$roleName], $uId]);
        $token = Auth::generateToken($uId);
        return ['user_id' => $uId, 'email' => $email, 'token' => $token];
    };

    $createEmp = function (int $userId, string $code, string $first, string $last, ?int $mgrId) use ($db, $createdDeptId, $desigId, $suffix, &$createdEmps): int {
        $email = strtolower($code) . ".$suffix@test.local";
        $db->prepare("
            INSERT INTO employees (user_id, employee_code, first_name, last_name, email, department_id, designation_id, manager_id, employment_status, date_of_joining, created_at, updated_at)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, 'Active', CURDATE(), NOW(), NOW())
        ")->execute([$userId, $code, $first, $last, $email, $createdDeptId, $desigId, $mgrId]);
        $empId = (int)$db->lastInsertId();
        $createdEmps[] = $empId;
        return $empId;
    };

    // Hierarchy: SUPER -> HRADMIN -> HREXEC -> MGR -> EMP (and SIBLING_EMP under MGR)
    // Plus unrelated branch: OTHER_MGR -> OTHER_EMP
    $uSuper = $createUserWithRole('super', 'Super Admin');
    $uHrAdmin = $createUserWithRole('hradmin', 'HR Admin');
    $uHrExec = $createUserWithRole('hrexec', 'HR Executive');
    $uMgr = $createUserWithRole('mgr', 'Manager');
    $uEmp = $createUserWithRole('emp', 'Employee');
    $uSibling = $createUserWithRole('sibling', 'Employee');
    $uOtherMgr = $createUserWithRole('othermgr', 'Manager');
    $uOtherEmp = $createUserWithRole('otheremp', 'Employee');
    $uUnlinkedEmp = $createUserWithRole('unlinked', 'Employee');

    $empSuper = $createEmp($uSuper['user_id'], "SUP-$suffix", 'Super', 'Chain', null);
    $empHrAdmin = $createEmp($uHrAdmin['user_id'], "HRA-$suffix", 'HrAdmin', 'Chain', $empSuper);
    $empHrExec = $createEmp($uHrExec['user_id'], "HRE-$suffix", 'HrExec', 'Chain', $empHrAdmin);
    $empMgr = $createEmp($uMgr['user_id'], "MGR-$suffix", 'Manager', 'Chain', $empHrExec);
    $empSelf = $createEmp($uEmp['user_id'], "EMP-$suffix", 'Self', 'Employee', $empMgr);
    $empSibling = $createEmp($uSibling['user_id'], "SIB-$suffix", 'Sibling', 'Employee', $empMgr);
    $empOtherMgr = $createEmp($uOtherMgr['user_id'], "OMGR-$suffix", 'Other', 'Manager', $empHrAdmin);
    $empOther = $createEmp($uOtherEmp['user_id'], "OEMP-$suffix", 'Other', 'Employee', $empOtherMgr);

    $reportDate = date('Y-m-d');
    $insertAtt = function (int $empId, string $status) use ($db, $reportDate, &$createdAtts): void {
        $db->prepare("
            INSERT INTO attendances (employee_id, attendance_date, check_in, check_out, working_minutes, status, created_at, updated_at)
            VALUES (?, ?, ?, ?, 480, ?, NOW(), NOW())
        ")->execute([$empId, $reportDate, "$reportDate 09:00:00", "$reportDate 17:00:00", $status]);
        $createdAtts[] = (int)$db->lastInsertId();
    };
    $insertAtt($empSelf, 'Present');
    $insertAtt($empSibling, 'Late');
    $insertAtt($empOther, 'Absent');

    $year = (int)date('Y');
    foreach ([$empSelf, $empSibling, $empOther] as $eid) {
        $db->prepare("
            INSERT INTO leave_balances (employee_id, leave_type_id, year, allocated_days, used_days, remaining_days, created_at, updated_at)
            VALUES (?, ?, ?, 12.00, 0.00, 12.00, NOW(), NOW())
        ")->execute([$eid, $leaveTypeId, $year]);
    }

    $insertLeave = function (string $token) use ($leaveTypeId, $reportDate, &$createdLeaveReqs): void {
        $res = apiReq('POST', '/api/leave-requests', $token, [
            'leave_type_id' => $leaveTypeId,
            'from_date'     => $reportDate,
            'to_date'       => $reportDate,
            'reason'        => 'Employee isolation test',
        ]);
        $lid = (int)($res['body']['id'] ?? 0);
        if ($lid <= 0) {
            throw new RuntimeException('Failed to create leave request: status=' . $res['status'] . ' body=' . json_encode($res['body']));
        }
        $createdLeaveReqs[] = $lid;
    };
    $insertLeave($uEmp['token']);
    $insertLeave($uSibling['token']);
    $insertLeave($uOtherEmp['token']);

    // =========================================================================
    // 1. Attendance Reports & CSV Export
    // =========================================================================
    $res = apiReq('GET', "/api/reports/attendance?from_date=$reportDate&to_date=$reportDate&department_id=$createdDeptId", $uEmp['token']);
    $attRows = $res['body']['data'] ?? [];
    $attCodes = array_values(array_unique(array_map(fn($r) => (string)($r['employee']['employee_code'] ?? ''), $attRows)));
    assertTrue($res['status'] === 200 && $attCodes === ["EMP-$suffix"], '1a. Employee attendance report returns only own record even with dept filter', $res);
    assertTrue((int)($res['body']['summary']['total_records'] ?? -1) === 1, '1b. Employee attendance report summary counts only own record', $res);

    $res = apiReq('GET', "/api/reports/attendance?from_date=$reportDate&to_date=$reportDate&employee_id=$empSelf", $uEmp['token']);
    assertTrue($res['status'] === 200 && count($res['body']['data'] ?? []) === 1, '1c. Employee attendance report allows explicit own employee_id', $res);

    $res = apiReq('GET', "/api/reports/attendance?from_date=$reportDate&to_date=$reportDate&employee_id=$empOther", $uEmp['token']);
    assertTrue($res['status'] === 403, '1d. Employee attendance report blocks other employee_id with 403', $res);

    $res = apiReq('GET', "/api/reports/attendance?from_date=$reportDate&to_date=$reportDate&employee_id=$empSibling", $uEmp['token']);
    assertTrue($res['status'] === 403, '1e. Employee attendance report blocks sibling employee_id with 403', $res);

    $res = apiReq('GET', "/api/reports/attendance/export?from_date=$reportDate&to_date=$reportDate&department_id=$createdDeptId", $uEmp['token']);
    $csv = (string)$res['raw'];
    assertTrue($res['status'] === 200 && strpos($csv, "EMP-$suffix") !== false && strpos($csv, "SIB-$suffix") === false && strpos($csv, "OEMP-$suffix") === false, '1f. Employee attendance CSV export contains only own employee');

    $res = apiReq('GET', "/api/reports/attendance/export?from_date=$reportDate&to_date=$reportDate&employee_id=$empOther", $uEmp['token']);
    assertTrue($res['status'] === 403, '1g. Employee attendance CSV export blocks other employee_id with 403', $res);

    $res = apiReq('GET', "/api/reports/attendance?from_date=$reportDate&to_date=$reportDate", $uUnlinkedEmp['token']);
    assertTrue($res['status'] === 200 && empty($res['body']['data']) && (int)($res['body']['summary']['total_records'] ?? -1) === 0, '1h. Unlinked Employee attendance report fails closed with empty data', $res);

    // =========================================================================
    // 2. Leave Reports & CSV Export
    // =========================================================================
    $res = apiReq('GET', "/api/reports/leave?from_date=$reportDate&to_date=$reportDate&department_id=$createdDeptId", $uEmp['token']);
    $leaveRows = $res['body']['data'] ?? [];
    $leaveCodes = array_values(array_unique(array_map(fn($r) => (string)($r['employee']['employee_code'] ?? ''), $leaveRows)));
    assertTrue($res['status'] === 200 && $leaveCodes === ["EMP-$suffix"], '2a. Employee leave report returns only own record even with dept filter', $res);
    assertTrue((int)($res['body']['summary']['total_requests'] ?? -1) === 1, '2b. Employee leave report summary counts only own record', $res);

    $res = apiReq('GET', "/api/reports/leave?from_date=$reportDate&to_date=$reportDate&employee_id=$empSelf", $uEmp['token']);
    assertTrue($res['status'] === 200 && count($res['body']['data'] ?? []) === 1, '2c. Employee leave report allows explicit own employee_id', $res);

    $res = apiReq('GET', "/api/reports/leave?from_date=$reportDate&to_date=$reportDate&employee_id=$empOther", $uEmp['token']);
    assertTrue($res['status'] === 403, '2d. Employee leave report blocks other employee_id with 403', $res);

    $res = apiReq('GET', "/api/reports/leave/export?from_date=$reportDate&to_date=$reportDate&department_id=$createdDeptId", $uEmp['token']);
    $leaveCsv = (string)$res['raw'];
    assertTrue($res['status'] === 200 && strpos($leaveCsv, "EMP-$suffix") !== false && strpos($leaveCsv, "SIB-$suffix") === false && strpos($leaveCsv, "OEMP-$suffix") === false, '2e. Employee leave CSV export contains only own employee');

    $res = apiReq('GET', "/api/reports/leave/export?from_date=$reportDate&to_date=$reportDate&employee_id=$empOther", $uEmp['token']);
    assertTrue($res['status'] === 403, '2f. Employee leave CSV export blocks other employee_id with 403', $res);

    $res = apiReq('GET', "/api/reports/leave?from_date=$reportDate&to_date=$reportDate", $uUnlinkedEmp['token']);
    assertTrue($res['status'] === 200 && empty($res['body']['data']) && (int)($res['body']['summary']['total_requests'] ?? -1) === 0, '2g. Unlinked Employee leave report fails closed with empty data', $res);

    // =========================================================================
    // 3. Organization Tree & Upward Chain
    // =========================================================================
    $res = apiReq('GET', '/api/organization/tree', $uEmp['token']);
    $treeIds = collectTreeIds($res['body']['roots'] ?? []);
    $orphans = $res['body']['orphans'] ?? [];
    $expectedChain = [$empSuper, $empHrAdmin, $empHrExec, $empMgr, $empSelf];
    $hasAllChain = count(array_intersect($expectedChain, $treeIds)) === count($expectedChain);
    $noExtras = !in_array($empSibling, $treeIds, true) && !in_array($empOtherMgr, $treeIds, true) && !in_array($empOther, $treeIds, true);
    assertTrue($res['status'] === 200 && $hasAllChain && $noExtras && empty($orphans), '3a. Employee org tree shows only own node and upward chain to Super Admin', $res);

    $res = apiReq('GET', '/api/organization/tree', $uUnlinkedEmp['token']);
    assertTrue($res['status'] === 200 && empty($res['body']['roots']) && empty($res['body']['orphans']) && (int)($res['body']['total_employees'] ?? -1) === 0, '3b. Unlinked Employee org tree fails closed with empty tree', $res);

    $res = apiReq('GET', "/api/organization/chain?employee_id=$empSelf", $uEmp['token']);
    $chainIds = array_map(fn($c) => (int)$c['id'], $res['body']['chain'] ?? []);
    assertTrue($res['status'] === 200 && (int)($res['body']['employee']['id'] ?? 0) === $empSelf && $chainIds === [$empMgr, $empHrExec, $empHrAdmin, $empSuper], '3c. Employee org chain returns own upward chain to Super Admin', $res);

    $res = apiReq('GET', "/api/organization/chain?employee_id=$empSibling", $uEmp['token']);
    assertTrue($res['status'] === 403, '3d. Employee org chain blocks sibling employee_id with 403', $res);

    $res = apiReq('GET', "/api/organization/chain?employee_id=$empOther", $uEmp['token']);
    assertTrue($res['status'] === 403, '3e. Employee org chain blocks other employee_id with 403', $res);

    $res = apiReq('GET', "/api/organization/chain?search=OEMP-$suffix", $uEmp['token']);
    assertTrue($res['status'] === 404, '3f. Employee org chain search cannot discover other employee', $res);

    $res = apiReq('GET', "/api/organization/chain?employee_id=$empSelf", $uUnlinkedEmp['token']);
    assertTrue($res['status'] === 403, '3g. Unlinked Employee org chain returns 403', $res);

    // =========================================================================
    // 4. Employee Directory & Detail Endpoints + /api/me/profile
    // =========================================================================
    $res = apiReq('GET', '/api/employees', $uEmp['token']);
    $dirIds = array_map(fn($e) => (int)$e['id'], $res['body']['data'] ?? []);
    assertTrue($res['status'] === 200 && $dirIds === [$empSelf], '4a. Employee directory returns only own record', $res);

    $res = apiReq('GET', "/api/employees/$empSelf", $uEmp['token']);
    assertTrue($res['status'] === 200 && (int)($res['body']['id'] ?? 0) === $empSelf, '4b. Employee detail allows own record', $res);

    $res = apiReq('GET', "/api/employees/$empSibling", $uEmp['token']);
    assertTrue($res['status'] === 403, '4c. Employee detail blocks sibling record with 403', $res);

    $res = apiReq('GET', "/api/employees/$empOther", $uEmp['token']);
    assertTrue($res['status'] === 403, '4d. Employee detail blocks other employee record with 403', $res);

    $res = apiReq('GET', '/api/me/profile', $uEmp['token']);
    assertTrue($res['status'] === 200 && (int)($res['body']['id'] ?? 0) === $empSelf, '4e. Employee /api/me/profile continues to work', $res);

    $res = apiReq('GET', '/api/employees', $uUnlinkedEmp['token']);
    assertTrue($res['status'] === 200 && empty($res['body']['data']), '4f. Unlinked Employee directory returns empty list', $res);

    $res = apiReq('GET', "/api/employees/$empSelf", $uUnlinkedEmp['token']);
    assertTrue($res['status'] === 403, '4g. Unlinked Employee detail returns 403', $res);

    // =========================================================================
    // 5. Preserve Finance/Payroll Admin Organization-Wide Access
    // =========================================================================
    if (!empty($roleIds['Finance/Payroll Admin'])) {
        $uFin = $createUserWithRole('finadmin', 'Finance/Payroll Admin');
        $res = apiReq('GET', "/api/reports/attendance?from_date=$reportDate&to_date=$reportDate&department_id=$createdDeptId", $uFin['token']);
        assertTrue($res['status'] === 200 && count($res['body']['data'] ?? []) === 3, '5a. Finance/Payroll Admin retains organization-wide attendance report access', $res);

        $res = apiReq('GET', "/api/reports/leave?from_date=$reportDate&to_date=$reportDate&department_id=$createdDeptId", $uFin['token']);
        assertTrue($res['status'] === 200 && count($res['body']['data'] ?? []) === 3, '5b. Finance/Payroll Admin retains organization-wide leave report access', $res);

        $res = apiReq('GET', '/api/employees', $uFin['token']);
        $finDirIds = array_map(fn($e) => (int)$e['id'], $res['body']['data'] ?? []);
        assertTrue($res['status'] === 200 && in_array($empSelf, $finDirIds, true) && in_array($empOther, $finDirIds, true), '5c. Finance/Payroll Admin retains organization-wide directory access', $res);
    }

    echo "\nSUMMARY: Passed=$passed Failed=$failed\n";
} finally {
    foreach ($createdAtts as $id) {
        $db->prepare("DELETE FROM attendances WHERE id = ?")->execute([$id]);
    }
    foreach ($createdLeaveReqs as $id) {
        $db->prepare("DELETE FROM leave_requests WHERE id = ?")->execute([$id]);
    }
    foreach ($createdEmps as $id) {
        $db->prepare("DELETE FROM leave_balances WHERE employee_id = ?")->execute([$id]);
        $db->prepare("DELETE FROM employees WHERE id = ?")->execute([$id]);
    }
    foreach ($createdUsers as $id) {
        $db->prepare("DELETE FROM model_has_roles WHERE model_id = ?")->execute([$id]);
        $db->prepare("DELETE FROM users WHERE id = ?")->execute([$id]);
    }
    if ($createdDeptId) {
        $db->prepare("DELETE FROM departments WHERE id = ?")->execute([$createdDeptId]);
    }
    if ($createdDesigId) {
        $db->prepare("DELETE FROM designations WHERE id = ?")->execute([$createdDesigId]);
    }
    if (is_resource($serverProc)) {
        proc_terminate($serverProc);
        proc_close($serverProc);
    }
    @unlink($routerScript);
    @unlink($tmpDir . DIRECTORY_SEPARATOR . 'server_out.log');
    @unlink($tmpDir . DIRECTORY_SEPARATOR . 'server_err.log');
    @rmdir($tmpDir);
}

exit($failed > 0 ? 1 : 0);
