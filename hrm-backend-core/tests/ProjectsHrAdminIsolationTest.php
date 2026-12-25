<?php
declare(strict_types=1);

/**
 * ProjectsHrAdminIsolationTest.php
 *
 * Verifies Project & Task hierarchy isolation across:
 * - HR Admin (direct & indirect reportees, cross-hierarchy isolation, unlinked fail-closed)
 * - HR Executive (read-only hierarchy isolation, unlinked fail-closed)
 * - Manager (read/utilization includes direct & indirect reportees' projects, write restricted to own projects)
 * - Super Admin (org-wide), Employee & Finance/Payroll Admin (preserved Active/own-timesheet visibility)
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

$port = 18141;
$tmpDir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'hrms_proj_iso_' . uniqid();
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

$suffix = 'PROJ_' . time();
$createdUsers = [];
$createdEmps = [];
$createdProjects = [];
$createdTasks = [];
$createdTimesheets = [];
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

    $db->prepare("INSERT INTO departments (name, description, created_at, updated_at) VALUES (?, 'PROJ', NOW(), NOW())")
        ->execute(["Dept $suffix"]);
    $createdDeptId = (int)$db->lastInsertId();

    $desigId = (int)$db->query("SELECT id FROM designations LIMIT 1")->fetchColumn();
    if ($desigId <= 0) {
        $db->prepare("INSERT INTO designations (title, created_at, updated_at) VALUES (?, NOW(), NOW())")
            ->execute(["Desig $suffix"]);
        $createdDesigId = (int)$db->lastInsertId();
        $desigId = $createdDesigId;
    }

    $mkUser = function (string $code, string $roleName, ?int $managerEmpId, bool $createEmp = true) use (
        $db, $roleIds, $createdDeptId, $desigId, $suffix, &$createdUsers, &$createdEmps
    ): array {
        $email = strtolower($code . '_' . $suffix) . '@pearlotest.local';
        $db->prepare("INSERT INTO users (name, email, password, created_at, updated_at) VALUES (?, ?, ?, NOW(), NOW())")
            ->execute(["$code $suffix", $email, password_hash('Secret@123', PASSWORD_BCRYPT)]);
        $uid = (int)$db->lastInsertId();
        $createdUsers[] = $uid;

        $db->prepare("INSERT INTO model_has_roles (role_id, model_type, model_id) VALUES (?, 'App\\\\Models\\\\User', ?)")
            ->execute([$roleIds[$roleName], $uid]);

        $eid = 0;
        if ($createEmp) {
            $empCode = strtoupper($code) . '-' . substr($suffix, -4);
            $db->prepare("
                INSERT INTO employees (
                    user_id, employee_code, first_name, last_name, email,
                    department_id, designation_id, manager_id,
                    employment_status, date_of_joining, created_at, updated_at
                ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, 'Active', CURDATE(), NOW(), NOW())
            ")->execute([$uid, $empCode, $code, $suffix, $email, $createdDeptId, $desigId, $managerEmpId]);
            $eid = (int)$db->lastInsertId();
            $createdEmps[] = $eid;
        }

        return ['uid' => $uid, 'eid' => $eid, 'token' => Auth::generateToken($uid)];
    };

    // Hierarchy A: superAdmin -> hrAdminA -> hrExecA -> mgrA -> subMgrA -> empA
    // Hierarchy B: superAdmin -> hrAdminB -> hrExecB -> mgrB -> empB
    $superAdmin = $mkUser('PSA', 'Super Admin', null);
    $hrAdminA   = $mkUser('PHRA', 'HR Admin', $superAdmin['eid']);
    $hrExecA    = $mkUser('PHREA', 'HR Executive', $hrAdminA['eid']);
    $mgrA       = $mkUser('PMGA', 'Manager', $hrExecA['eid']);
    $subMgrA    = $mkUser('PSMA', 'Manager', $mgrA['eid']);
    $empA       = $mkUser('PEMA', 'Employee', $subMgrA['eid']);

    $hrAdminB   = $mkUser('PHRB', 'HR Admin', $superAdmin['eid']);
    $hrExecB    = $mkUser('PHREB', 'HR Executive', $hrAdminB['eid']);
    $mgrB       = $mkUser('PMGB', 'Manager', $hrExecB['eid']);
    $empB       = $mkUser('PEMB', 'Employee', $mgrB['eid']);

    $unlHrAdmin = $mkUser('PUHRA', 'HR Admin', null, false);
    $unlHrExec  = $mkUser('PUHRE', 'HR Executive', null, false);

    $mkProject = function (string $name, int $managerId, string $status = 'Active') use ($db, &$createdProjects): int {
        $db->prepare("
            INSERT INTO projects (name, client, description, manager_id, status, created_at, updated_at)
            VALUES (?, 'Test Client', 'Isolation test', ?, ?, NOW(), NOW())
        ")->execute([$name, $managerId, $status]);
        $pid = (int)$db->lastInsertId();
        $createdProjects[] = $pid;
        return $pid;
    };

    $mkTask = function (int $projectId, string $name) use ($db, &$createdTasks): int {
        $db->prepare("
            INSERT INTO tasks (project_id, name, description, status, created_at, updated_at)
            VALUES (?, ?, 'Task', 'To Do', NOW(), NOW())
        ")->execute([$projectId, $name]);
        $tid = (int)$db->lastInsertId();
        $createdTasks[] = $tid;
        return $tid;
    };

    $mkTimesheet = function (int $empId, int $projectId, float $billable, float $nonBillable) use ($db, &$createdTimesheets): void {
        $total = $billable + $nonBillable;
        $db->prepare("
            INSERT INTO timesheets (employee_id, project_id, date, hours, billable_hours, non_billable_hours, status, created_at, updated_at)
            VALUES (?, ?, CURDATE(), ?, ?, ?, 'Submitted', NOW(), NOW())
        ")->execute([$empId, $projectId, $total, $billable, $nonBillable]);
        $createdTimesheets[] = (int)$db->lastInsertId();
    };

    $projDirectA   = $mkProject("DirectMgrA $suffix", $hrExecA['eid'], 'On Hold');
    $projIndirectA = $mkProject("IndirectMgrA $suffix", $mgrA['eid'], 'Active');
    $projSubMgrA   = $mkProject("SubMgrA $suffix", $subMgrA['eid'], 'On Hold');
    $projB         = $mkProject("MgrB $suffix", $mgrB['eid'], 'Active');
    $taskB         = $mkTask($projB, "TaskB $suffix");
    $taskDirectA   = $mkTask($projDirectA, "TaskA $suffix");

    $mkTimesheet($empA['eid'], $projIndirectA, 5.0, 1.0);
    $mkTimesheet($empB['eid'], $projB, 8.0, 2.0);

    // 1 & 2. HR Admin A views direct and indirect reportee projects
    $res = apiReq('GET', '/api/projects', $hrAdminA['token']);
    $idsA = array_map(fn($p) => (int)$p['id'], $res['body']['data'] ?? []);
    assertTrue(
        $res['status'] === 200
        && in_array($projDirectA, $idsA, true)
        && in_array($projIndirectA, $idsA, true)
        && in_array($projSubMgrA, $idsA, true)
        && !in_array($projB, $idsA, true),
        '1-3. HR Admin A sees direct/indirect reportee projects and excludes HR Admin B projects',
        $res
    );

    // 4. HR Admin A blocked from outside project detail (403)
    $res = apiReq('GET', "/api/projects/$projB", $hrAdminA['token']);
    assertTrue($res['status'] === 403, '4. HR Admin A blocked from HR Admin B project detail (403)', $res);

    $res = apiReq('GET', "/api/projects/$projIndirectA", $hrAdminA['token']);
    assertTrue($res['status'] === 200 && (int)($res['body']['id'] ?? 0) === $projIndirectA, '4b. HR Admin A views indirect reportee project detail (200)', $res);

    // 5. HR Admin A cannot assign project to outside employee
    $res = apiReq('POST', '/api/projects', $hrAdminA['token'], [
        'name' => "CrossAssign $suffix",
        'manager_id' => $mgrB['eid'],
    ]);
    assertTrue($res['status'] === 403, '5a. HR Admin A blocked from creating project assigned to outside manager (403)', $res);

    $res = apiReq('POST', '/api/projects', $hrAdminA['token'], [
        'name' => "ValidAssign $suffix",
        'manager_id' => $subMgrA['eid'],
    ]);
    $createdValidPid = (int)($res['body']['id'] ?? 0);
    if ($createdValidPid > 0) $createdProjects[] = $createdValidPid;
    assertTrue($res['status'] === 200 || $res['status'] === 201, '5b. HR Admin A creates project assigned to indirect reportee (200/201)', $res);

    // 6. HR Admin A cannot modify or delete outside project (and cannot reassign to outside manager)
    $res = apiReq('PUT', "/api/projects/$projB", $hrAdminA['token'], ['name' => 'Hacked']);
    assertTrue($res['status'] === 403, '6a. HR Admin A blocked from updating outside project (403)', $res);

    $res = apiReq('PUT', "/api/projects/$projDirectA", $hrAdminA['token'], ['manager_id' => $mgrB['eid']]);
    assertTrue($res['status'] === 403, '6b. HR Admin A blocked from reassigning project to outside manager (403)', $res);

    $res = apiReq('DELETE', "/api/projects/$projB", $hrAdminA['token']);
    assertTrue($res['status'] === 403, '6c. HR Admin A blocked from deleting outside project (403)', $res);

    // 7. HR Admin A cannot create, modify, or delete tasks on outside project
    $res = apiReq('POST', "/api/projects/$projB/tasks", $hrAdminA['token'], ['name' => 'HackedTask']);
    assertTrue($res['status'] === 403, '7a. HR Admin A blocked from creating task on outside project (403)', $res);

    $res = apiReq('PUT', "/api/projects/$projB/tasks/$taskB", $hrAdminA['token'], ['status' => 'Done']);
    assertTrue($res['status'] === 403, '7b. HR Admin A blocked from updating task on outside project (403)', $res);

    $res = apiReq('DELETE', "/api/projects/$projB/tasks/$taskB", $hrAdminA['token']);
    assertTrue($res['status'] === 403, '7c. HR Admin A blocked from deleting task on outside project (403)', $res);

    // 8. HR Admin A utilization excludes outside hierarchy
    $res = apiReq('GET', '/api/projects-utilization', $hrAdminA['token']);
    $utilProjIdsA = array_map(fn($p) => (int)$p['project_id'], $res['body']['projects'] ?? []);
    assertTrue(
        $res['status'] === 200
        && in_array($projIndirectA, $utilProjIdsA, true)
        && !in_array($projB, $utilProjIdsA, true),
        '8. HR Admin A utilization includes own hierarchy and excludes HR Admin B',
        $res
    );

    // 9. Unlinked HR Admin fails closed
    $resList = apiReq('GET', '/api/projects', $unlHrAdmin['token']);
    $resDet  = apiReq('GET', "/api/projects/$projDirectA", $unlHrAdmin['token']);
    $resUtil = apiReq('GET', '/api/projects-utilization', $unlHrAdmin['token']);
    $resPost = apiReq('POST', '/api/projects', $unlHrAdmin['token'], ['name' => 'Unlinked', 'manager_id' => $mgrA['eid']]);
    assertTrue(
        $resList['status'] === 200 && empty($resList['body']['data'])
        && $resDet['status'] === 403
        && $resUtil['status'] === 200 && empty($resUtil['body']['projects'])
        && $resPost['status'] === 403,
        '9. Unlinked HR Admin fails closed across list, detail, utilization, and create'
    );

    // 10 & 11. HR Executive isolation & unlinked fail closed
    $res = apiReq('GET', '/api/projects', $hrExecA['token']);
    $hreIds = array_map(fn($p) => (int)$p['id'], $res['body']['data'] ?? []);
    $resDetOwn = apiReq('GET', "/api/projects/$projIndirectA", $hrExecA['token']);
    $resDetOut = apiReq('GET', "/api/projects/$projB", $hrExecA['token']);
    assertTrue(
        $res['status'] === 200 && in_array($projIndirectA, $hreIds, true) && !in_array($projB, $hreIds, true)
        && $resDetOwn['status'] === 200 && $resDetOut['status'] === 403,
        '10. HR Executive A sees own hierarchy projects and is blocked from HR Executive B projects (403)'
    );

    $resUnlHreList = apiReq('GET', '/api/projects', $unlHrExec['token']);
    $resUnlHreDet  = apiReq('GET', "/api/projects/$projIndirectA", $unlHrExec['token']);
    assertTrue(
        $resUnlHreList['status'] === 200 && empty($resUnlHreList['body']['data']) && $resUnlHreDet['status'] === 403,
        '11. Unlinked HR Executive fails closed on list and detail'
    );

    // 12-14. Manager visibility (own + direct/indirect reportees) vs write (own only)
    $resMgrList = apiReq('GET', '/api/projects', $mgrA['token']);
    $mgrIds = array_map(fn($p) => (int)$p['id'], $resMgrList['body']['data'] ?? []);
    $resMgrDetSub = apiReq('GET', "/api/projects/$projSubMgrA", $mgrA['token']);
    $resMgrDetOut = apiReq('GET', "/api/projects/$projB", $mgrA['token']);
    $resMgrUtil   = apiReq('GET', '/api/projects-utilization', $mgrA['token']);
    $mgrUtilIds   = array_map(fn($p) => (int)$p['project_id'], $resMgrUtil['body']['projects'] ?? []);
    assertTrue(
        $resMgrList['status'] === 200
        && in_array($projIndirectA, $mgrIds, true)
        && in_array($projSubMgrA, $mgrIds, true)
        && !in_array($projB, $mgrIds, true)
        && $resMgrDetSub['status'] === 200
        && $resMgrDetOut['status'] === 403
        && in_array($projIndirectA, $mgrUtilIds, true)
        && !in_array($projB, $mgrUtilIds, true),
        '12-13. Manager A views own and reportee projects/utilization, blocked from Manager B (403)'
    );

    // Manager write permissions remain restricted to own managed projects only
    $resMgrPutSub  = apiReq('PUT', "/api/projects/$projSubMgrA", $mgrA['token'], ['name' => 'No']);
    $resMgrTaskSub = apiReq('POST', "/api/projects/$projSubMgrA/tasks", $mgrA['token'], ['name' => 'No']);
    $resMgrDelOwn  = apiReq('DELETE', "/api/projects/$projIndirectA", $mgrA['token']);
    $resMgrPutOwn  = apiReq('PUT', "/api/projects/$projIndirectA", $mgrA['token'], ['description' => 'Updated by owner']);
    assertTrue(
        $resMgrPutSub['status'] === 403
        && $resMgrTaskSub['status'] === 403
        && $resMgrDelOwn['status'] === 403
        && $resMgrPutOwn['status'] === 200,
        '14. Manager write permissions remain strictly limited to own managed projects'
    );

    // 15. Super Admin retains org-wide access
    $resSaList = apiReq('GET', '/api/projects', $superAdmin['token']);
    $saIds = array_map(fn($p) => (int)$p['id'], $resSaList['body']['data'] ?? []);
    assertTrue(
        $resSaList['status'] === 200 && in_array($projDirectA, $saIds, true) && in_array($projB, $saIds, true),
        '15. Super Admin retains organization-wide project access'
    );

    // 16. Employee & Finance/Payroll Admin preserve existing Active / own-timesheet access
    $resEmpList = apiReq('GET', '/api/projects', $empA['token']);
    $empIds = array_map(fn($p) => (int)$p['id'], $resEmpList['body']['data'] ?? []);
    assertTrue(
        $resEmpList['status'] === 200 && in_array($projIndirectA, $empIds, true) && in_array($projB, $empIds, true),
        '16a. Employee preserves existing Active-project visibility'
    );

    if (!empty($roleIds['Finance/Payroll Admin'])) {
        $finAdmin = $mkUser('PFIN', 'Finance/Payroll Admin', null);
        $resFinList = apiReq('GET', '/api/projects', $finAdmin['token']);
        $finIds = array_map(fn($p) => (int)$p['id'], $resFinList['body']['data'] ?? []);
        assertTrue(
            $resFinList['status'] === 200 && in_array($projIndirectA, $finIds, true) && in_array($projB, $finIds, true),
            '16b. Finance/Payroll Admin preserves existing project visibility'
        );
    }

    echo "\nSUMMARY: Passed=$passed Failed=$failed\n";
} finally {
    foreach ($createdTimesheets as $id) {
        $db->prepare("DELETE FROM timesheets WHERE id = ?")->execute([$id]);
    }
    foreach ($createdTasks as $id) {
        $db->prepare("DELETE FROM tasks WHERE id = ?")->execute([$id]);
    }
    foreach ($createdProjects as $id) {
        $db->prepare("DELETE FROM projects WHERE id = ?")->execute([$id]);
    }
    foreach ($createdEmps as $id) {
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
