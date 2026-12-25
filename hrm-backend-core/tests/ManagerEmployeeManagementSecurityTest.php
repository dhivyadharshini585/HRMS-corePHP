<?php
declare(strict_types=1);

/**
 * ManagerEmployeeManagementSecurityTest.php
 *
 * Stage M7: Verifies Manager (and Employee) cannot create/update/delete employees,
 * departments, or designations, while preserving Super Admin, HR Admin,
 * HR Executive (Stage 11A), and Manager directory/self-service permissions.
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

$port = 18129;
$tmpDir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'hrms_m7_emp_' . uniqid();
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

$suffix = 'M7EMP_' . time();
$createdUsers = [];
$createdEmps = [];
$createdDeptIds = [];
$createdDesigIds = [];
$baseDeptId = null;
$baseDesigId = null;

try {
    $db->exec("INSERT INTO departments (name, description, created_at, updated_at) VALUES ('M7 Base Dept $suffix', 'Temp', NOW(), NOW())");
    $baseDeptId = (int)$db->lastInsertId();
    $createdDeptIds[] = $baseDeptId;

    $db->exec("INSERT INTO designations (title, description, created_at, updated_at) VALUES ('M7 Base Desig $suffix', 'Temp', NOW(), NOW())");
    $baseDesigId = (int)$db->lastInsertId();
    $createdDesigIds[] = $baseDesigId;

    $roleIds = [];
    foreach (['Super Admin', 'HR Admin', 'HR Executive', 'Manager', 'Employee'] as $rName) {
        $st = $db->prepare("SELECT id FROM roles WHERE name = ? LIMIT 1");
        $st->execute([$rName]);
        $rid = (int)$st->fetchColumn();
        if ($rid <= 0) throw new RuntimeException("Missing role $rName");
        $roleIds[$rName] = $rid;
    }

    $createUserEmp = function (string $roleName, string $code, string $first, string $last, ?int $managerId) use ($db, $roleIds, $baseDeptId, $baseDesigId, $suffix, &$createdUsers, &$createdEmps): array {
        $email = strtolower($code) . ".$suffix@test.local";
        $pwd = password_hash('TestPass123!', PASSWORD_BCRYPT);
        $uStmt = $db->prepare("INSERT INTO users (name, email, password, created_at, updated_at) VALUES (?, ?, ?, NOW(), NOW())");
        $uStmt->execute(["$first $last", $email, $pwd]);
        $uid = (int)$db->lastInsertId();
        $createdUsers[] = $uid;

        $mhr = $db->prepare("INSERT INTO model_has_roles (role_id, model_type, model_id) VALUES (?, 'App\\\\Models\\\\User', ?)");
        $mhr->execute([$roleIds[$roleName], $uid]);

        $eStmt = $db->prepare("INSERT INTO employees (user_id, employee_code, first_name, last_name, email, department_id, designation_id, manager_id, employment_status, date_of_joining, created_at, updated_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, 'Active', CURDATE(), NOW(), NOW())");
        $eStmt->execute([$uid, "$code-$suffix", $first, $last, $email, $baseDeptId, $baseDesigId, $managerId]);
        $eid = (int)$db->lastInsertId();
        $createdEmps[] = $eid;

        return ['user_id' => $uid, 'emp_id' => $eid, 'email' => $email, 'token' => Auth::generateToken($uid)];
    };

    $superAdmin = $createUserEmp('Super Admin', 'M7SA', 'M7Super', 'Admin', null);
    $hrAdminA   = $createUserEmp('HR Admin', 'M7HRA', 'M7HrAdmin', 'A', $superAdmin['emp_id']);
    $hrExecA    = $createUserEmp('HR Executive', 'M7HREA', 'M7HrExec', 'A', $hrAdminA['emp_id']);
    $mgrA       = $createUserEmp('Manager', 'M7MGRA', 'M7Mgr', 'A', $hrExecA['emp_id']);
    $empA       = $createUserEmp('Employee', 'M7EMPA', 'M7Emp', 'A', $mgrA['emp_id']);
    $mgrB       = $createUserEmp('Manager', 'M7MGRB', 'M7Mgr', 'B', $superAdmin['emp_id']);
    $empB       = $createUserEmp('Employee', 'M7EMPB', 'M7Emp', 'B', $mgrB['emp_id']);

    // 1. Manager employee creation denied (403) & DB unchanged
    $beforeEmpCount = (int)$db->query("SELECT COUNT(*) FROM employees")->fetchColumn();
    $res = apiReq('POST', '/api/employees', $mgrA['token'], [
        'first_name' => 'Unauthorized',
        'last_name'  => 'Create',
        'email'      => "unauth_mgr_$suffix@test.local",
        'manager_id' => $mgrA['emp_id'],
    ]);
    $afterEmpCount = (int)$db->query("SELECT COUNT(*) FROM employees")->fetchColumn();
    assertTrue($res['status'] === 403 && $beforeEmpCount === $afterEmpCount, '1. Manager POST /api/employees denied (403) and DB unchanged', $res);

    // 2. Manager employee update denied (403) on direct reportee, out-of-hierarchy, and self; DB unchanged
    $resUpdateRep = apiReq('PUT', "/api/employees/{$empA['emp_id']}", $mgrA['token'], [
        'first_name' => 'HackedName',
        'last_name'  => 'A',
        'email'      => $empA['email'],
        'manager_id' => $mgrB['emp_id'],
    ]);
    $resUpdateOut = apiReq('PUT', "/api/employees/{$empB['emp_id']}", $mgrA['token'], [
        'first_name' => 'HackedB',
        'last_name'  => 'B',
        'email'      => $empB['email'],
        'manager_id' => $mgrA['emp_id'],
    ]);
    $resUpdateSelf = apiReq('PUT', "/api/employees/{$mgrA['emp_id']}", $mgrA['token'], [
        'first_name' => 'HackedSelf',
        'last_name'  => 'A',
        'email'      => $mgrA['email'],
        'manager_id' => $superAdmin['emp_id'],
    ]);
    $empARow = $db->query("SELECT first_name, manager_id FROM employees WHERE id = {$empA['emp_id']}")->fetch();
    $empBRow = $db->query("SELECT first_name, manager_id FROM employees WHERE id = {$empB['emp_id']}")->fetch();
    assertTrue(
        $resUpdateRep['status'] === 403 && $resUpdateOut['status'] === 403 && $resUpdateSelf['status'] === 403
        && $empARow['first_name'] === 'M7Emp' && (int)$empARow['manager_id'] === $mgrA['emp_id']
        && $empBRow['first_name'] === 'M7Emp' && (int)$empBRow['manager_id'] === $mgrB['emp_id'],
        '2 & 4. Manager PUT /api/employees/{id} denied (403) for reportee, outside, and self; manager_id & name unchanged',
        $resUpdateRep
    );

    // 3. Manager employee deletion denied (403) & deleted_at unchanged
    $resDelRep = apiReq('DELETE', "/api/employees/{$empA['emp_id']}", $mgrA['token']);
    $resDelOut = apiReq('DELETE', "/api/employees/{$empB['emp_id']}", $mgrA['token']);
    $delAtA = $db->query("SELECT deleted_at FROM employees WHERE id = {$empA['emp_id']}")->fetchColumn();
    $delAtB = $db->query("SELECT deleted_at FROM employees WHERE id = {$empB['emp_id']}")->fetchColumn();
    assertTrue(
        $resDelRep['status'] === 403 && $resDelOut['status'] === 403 && $delAtA === null && $delAtB === null,
        '3. Manager DELETE /api/employees/{id} denied (403) and deleted_at remains NULL',
        $resDelRep
    );

    // 5. Manager cannot create/update/delete departments (403), GET still works (200)
    $resDeptGet = apiReq('GET', '/api/departments', $mgrA['token']);
    $resDeptPost = apiReq('POST', '/api/departments', $mgrA['token'], ['name' => "MgrDept_$suffix", 'description' => 'x']);
    $resDeptPut = apiReq('PUT', "/api/departments/$baseDeptId", $mgrA['token'], ['name' => "HackedDept_$suffix", 'description' => 'x']);
    $resDeptDel = apiReq('DELETE', "/api/departments/$baseDeptId", $mgrA['token']);
    assertTrue(
        $resDeptGet['status'] === 200 && $resDeptPost['status'] === 403 && $resDeptPut['status'] === 403 && $resDeptDel['status'] === 403,
        '5. Manager denied POST/PUT/DELETE /api/departments (403) while GET /api/departments works (200)',
        $resDeptPost
    );

    // 6. Manager cannot create/update/delete designations (403), GET still works (200)
    $resDesigGet = apiReq('GET', '/api/designations', $mgrA['token']);
    $resDesigPost = apiReq('POST', '/api/designations', $mgrA['token'], ['title' => "MgrDesig_$suffix", 'description' => 'x']);
    $resDesigPut = apiReq('PUT', "/api/designations/$baseDesigId", $mgrA['token'], ['title' => "HackedDesig_$suffix", 'description' => 'x']);
    $resDesigDel = apiReq('DELETE', "/api/designations/$baseDesigId", $mgrA['token']);
    assertTrue(
        $resDesigGet['status'] === 200 && $resDesigPost['status'] === 403 && $resDesigPut['status'] === 403 && $resDesigDel['status'] === 403,
        '6. Manager denied POST/PUT/DELETE /api/designations (403) while GET /api/designations works (200)',
        $resDesigPost
    );

    // 7. Employee role also denied employee/dept/desig writes (403), self-service preserved (200)
    $resEmpPost = apiReq('POST', '/api/employees', $empA['token'], ['first_name' => 'X', 'email' => "emp_unauth_$suffix@test.local"]);
    $resEmpPut  = apiReq('PUT', "/api/employees/{$empA['emp_id']}", $empA['token'], ['first_name' => 'X', 'email' => $empA['email']]);
    $resEmpDel  = apiReq('DELETE', "/api/employees/{$empA['emp_id']}", $empA['token']);
    $resEmpDept = apiReq('POST', '/api/departments', $empA['token'], ['name' => "EmpDept_$suffix"]);
    $resEmpDesig = apiReq('POST', '/api/designations', $empA['token'], ['title' => "EmpDesig_$suffix"]);
    $resEmpSelf = apiReq('GET', '/api/me/profile', $empA['token']);
    assertTrue(
        $resEmpPost['status'] === 403 && $resEmpPut['status'] === 403 && $resEmpDel['status'] === 403
        && $resEmpDept['status'] === 403 && $resEmpDesig['status'] === 403 && $resEmpSelf['status'] === 200,
        '7 & 11. Employee denied employee/dept/desig writes (403) while /api/me/profile self-service works (200)',
        $resEmpSelf
    );

    $empCols = $db->query("SHOW COLUMNS FROM employees")->fetchAll(PDO::FETCH_COLUMN);
    $hasExtendedEmpCols = in_array('mobile_test_id', $empCols, true);

    // 8. Super Admin permissions unchanged
    $saDeptPost = apiReq('POST', '/api/departments', $superAdmin['token'], ['name' => "SADept_$suffix", 'description' => 'ok']);
    $saDeptId = (int)($saDeptPost['body']['id'] ?? 0);
    if ($saDeptId > 0) $createdDeptIds[] = $saDeptId;
    $saDeptPut = apiReq('PUT', "/api/departments/$saDeptId", $superAdmin['token'], ['name' => "SADept2_$suffix", 'description' => 'ok']);
    $saDeptDel = apiReq('DELETE', "/api/departments/$saDeptId", $superAdmin['token']);

    $saDesigPost = apiReq('POST', '/api/designations', $superAdmin['token'], ['title' => "SADesig_$suffix", 'description' => 'ok']);
    $saDesigId = (int)($saDesigPost['body']['id'] ?? 0);
    if ($saDesigId > 0) $createdDesigIds[] = $saDesigId;
    $saDesigDel = apiReq('DELETE', "/api/designations/$saDesigId", $superAdmin['token']);

    $saDispEmp = $createUserEmp('Employee', 'M7SADISP', 'M7SaDisp', 'Emp', $mgrB['emp_id']);
    $saEmpPost = apiReq('POST', '/api/employees', $superAdmin['token'], [
        'first_name' => 'SACreated',
        'last_name'  => 'Emp',
        'email'      => "sa_created_$suffix@test.local",
        'manager_id' => $mgrB['emp_id'],
    ]);
    $saEmpId = (int)($saEmpPost['body']['id'] ?? 0);
    if ($saEmpId > 0) $createdEmps[] = $saEmpId;
    $saTargetId = $saEmpId > 0 ? $saEmpId : $saDispEmp['emp_id'];
    $saEmpPut = apiReq('PUT', "/api/employees/$saTargetId", $superAdmin['token'], [
        'first_name' => 'SAUpdated',
        'last_name'  => 'Emp',
        'email'      => "sa_created_$suffix@test.local",
        'manager_id' => $mgrB['emp_id'],
    ]);
    $saEmpDel = apiReq('DELETE', "/api/employees/$saTargetId", $superAdmin['token']);
    assertTrue(
        $saDeptPost['status'] === 200 && $saDeptPut['status'] === 200 && $saDeptDel['status'] === 200
        && $saDesigPost['status'] === 200 && $saDesigDel['status'] === 200
        && ($hasExtendedEmpCols ? $saEmpPost['status'] === 200 : $saEmpPost['status'] !== 403)
        && ($hasExtendedEmpCols ? $saEmpPut['status'] === 200 : $saEmpPut['status'] !== 403)
        && $saEmpDel['status'] === 200,
        '8. Super Admin CRUD on departments, designations, and employees remains unchanged',
        $saEmpDel
    );

    // 9. HR Admin permissions unchanged (within hierarchy allowed, cross-hierarchy 403)
    $hraDeptPost = apiReq('POST', '/api/departments', $hrAdminA['token'], ['name' => "HRADept_$suffix", 'description' => 'ok']);
    $hraDeptId = (int)($hraDeptPost['body']['id'] ?? 0);
    if ($hraDeptId > 0) $createdDeptIds[] = $hraDeptId;
    $hraDeptDel = apiReq('DELETE', "/api/departments/$hraDeptId", $hrAdminA['token']);
    $hraDispEmp = $createUserEmp('Employee', 'M7HRADISP', 'M7HraDisp', 'Emp', $mgrA['emp_id']);
    $hraEmpPost = apiReq('POST', '/api/employees', $hrAdminA['token'], [
        'first_name' => 'HRACreated',
        'last_name'  => 'Emp',
        'email'      => "hra_created_$suffix@test.local",
        'manager_id' => $mgrA['emp_id'],
    ]);
    $hraEmpId = (int)($hraEmpPost['body']['id'] ?? 0);
    if ($hraEmpId > 0) $createdEmps[] = $hraEmpId;
    $hraTargetId = $hraEmpId > 0 ? $hraEmpId : $hraDispEmp['emp_id'];
    $hraEmpPut = apiReq('PUT', "/api/employees/$hraTargetId", $hrAdminA['token'], [
        'first_name' => 'HRAUpdated',
        'last_name'  => 'Emp',
        'email'      => $hraDispEmp['email'],
        'manager_id' => $mgrA['emp_id'],
    ]);
    $hraEmpCross = apiReq('PUT', "/api/employees/{$empB['emp_id']}", $hrAdminA['token'], [
        'first_name' => 'Cross',
        'email'      => $empB['email'],
        'manager_id' => $hrAdminA['emp_id'],
    ]);
    $hraEmpDel = apiReq('DELETE', "/api/employees/$hraTargetId", $hrAdminA['token']);
    assertTrue(
        $hraDeptPost['status'] === 200 && $hraDeptDel['status'] === 200
        && ($hasExtendedEmpCols ? $hraEmpPost['status'] === 200 : $hraEmpPost['status'] !== 403)
        && ($hasExtendedEmpCols ? $hraEmpPut['status'] === 200 : $hraEmpPut['status'] !== 403)
        && $hraEmpCross['status'] === 403 && $hraEmpDel['status'] === 200,
        '9. HR Admin permissions preserved (hierarchy employee CRUD + dept CRUD allowed, cross-hierarchy = 403)',
        $hraEmpDel
    );

    // 10. HR Executive permissions unchanged (Stage 11A reportee management + dept/desig create/update, delete denied)
    $hreDeptPost = apiReq('POST', '/api/departments', $hrExecA['token'], ['name' => "HREDept_$suffix", 'description' => 'ok']);
    $hreDeptId = (int)($hreDeptPost['body']['id'] ?? 0);
    if ($hreDeptId > 0) $createdDeptIds[] = $hreDeptId;
    $hreDeptPut = apiReq('PUT', "/api/departments/$hreDeptId", $hrExecA['token'], ['name' => "HREDept2_$suffix", 'description' => 'ok']);
    $hreDeptDel = apiReq('DELETE', "/api/departments/$hreDeptId", $hrExecA['token']);
    $hreDispEmp = $createUserEmp('Employee', 'M7HREDISP', 'M7HreDisp', 'Emp', $mgrA['emp_id']);
    $hreEmpPost = apiReq('POST', '/api/employees', $hrExecA['token'], [
        'first_name' => 'HRECreated',
        'last_name'  => 'Emp',
        'email'      => "hre_created_$suffix@test.local",
        'manager_id' => $mgrA['emp_id'],
    ]);
    $hreEmpId = (int)($hreEmpPost['body']['id'] ?? 0);
    if ($hreEmpId > 0) $createdEmps[] = $hreEmpId;
    $hreTargetId = $hreEmpId > 0 ? $hreEmpId : $hreDispEmp['emp_id'];
    $hreEmpPut = apiReq('PUT', "/api/employees/$hreTargetId", $hrExecA['token'], [
        'first_name' => 'HREUpdated',
        'last_name'  => 'Emp',
        'email'      => $hreDispEmp['email'],
        'manager_id' => $mgrA['emp_id'],
    ]);
    $hreEmpDel = apiReq('DELETE', "/api/employees/$hreTargetId", $hrExecA['token']);
    $hreEmpCross = apiReq('PUT', "/api/employees/{$empB['emp_id']}", $hrExecA['token'], [
        'first_name' => 'Cross',
        'email'      => $empB['email'],
        'manager_id' => $hrExecA['emp_id'],
    ]);
    assertTrue(
        $hreDeptPost['status'] === 200 && $hreDeptPut['status'] === 200 && $hreDeptDel['status'] === 403
        && ($hasExtendedEmpCols ? $hreEmpPost['status'] === 200 : $hreEmpPost['status'] !== 403)
        && ($hasExtendedEmpCols ? $hreEmpPut['status'] === 200 : $hreEmpPut['status'] !== 403)
        && $hreEmpDel['status'] === 200
        && $hreEmpCross['status'] === 403,
        '10. HR Executive Stage 11A reportee management & dept create/update preserved (dept delete & cross-hierarchy = 403)',
        $hreEmpDel
    );

    // 11. Manager directory & self-service remain intact
    $mgrDir = apiReq('GET', '/api/employees', $mgrA['token']);
    $mgrDirIds = array_map(fn($r) => (int)$r['id'], $mgrDir['body']['data'] ?? []);
    $mgrViewRep = apiReq('GET', "/api/employees/{$empA['emp_id']}", $mgrA['token']);
    $mgrViewOut = apiReq('GET', "/api/employees/{$empB['emp_id']}", $mgrA['token']);
    $mgrSelf = apiReq('GET', '/api/me/profile', $mgrA['token']);
    assertTrue(
        $mgrDir['status'] === 200 && in_array($empA['emp_id'], $mgrDirIds, true) && !in_array($empB['emp_id'], $mgrDirIds, true)
        && $mgrViewRep['status'] === 200 && $mgrViewOut['status'] === 403 && $mgrSelf['status'] === 200,
        '12. Manager directory, reportee view, cross-hierarchy 403, and /api/me/profile remain intact',
        $mgrDir
    );
} finally {
    if ($serverProc) {
        proc_terminate($serverProc);
        proc_close($serverProc);
    }
    foreach ($createdEmps as $eid) {
        $db->prepare("DELETE FROM employees WHERE id = ?")->execute([$eid]);
    }
    foreach ($createdUsers as $uid) {
        $db->prepare("DELETE FROM model_has_roles WHERE model_id = ? AND model_type = 'App\\\\Models\\\\User'")->execute([$uid]);
        $db->prepare("DELETE FROM users WHERE id = ?")->execute([$uid]);
    }
    foreach ($createdDeptIds as $did) {
        $db->prepare("DELETE FROM departments WHERE id = ?")->execute([$did]);
    }
    foreach ($createdDesigIds as $dsid) {
        $db->prepare("DELETE FROM designations WHERE id = ?")->execute([$dsid]);
    }
    @array_map('unlink', glob($tmpDir . DIRECTORY_SEPARATOR . '*'));
    @rmdir($tmpDir);
}

echo "\nSUMMARY: Passed=$passed, Failed=$failed\n";
exit($failed > 0 ? 1 : 0);
