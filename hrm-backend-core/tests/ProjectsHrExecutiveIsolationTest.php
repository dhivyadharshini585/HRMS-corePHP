<?php
declare(strict_types=1);

/**
 * ProjectsHrExecutiveIsolationTest.php
 *
 * Stage 11E: Projects Utilization HR Executive Hierarchy Isolation.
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

$port = 18125;
$tmpDir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'hrms_hre_s11e_' . uniqid();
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

$suffix = 'S11E_' . time();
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

    $deptId = (int)$db->query("SELECT id FROM departments LIMIT 1")->fetchColumn();
    if ($deptId <= 0) {
        $db->prepare("INSERT INTO departments (name, description, created_at, updated_at) VALUES (?, 'S11E', NOW(), NOW())")
            ->execute(["Dept $suffix"]);
        $createdDeptId = (int)$db->lastInsertId();
        $deptId = $createdDeptId;
    }

    $desigId = (int)$db->query("SELECT id FROM designations LIMIT 1")->fetchColumn();
    if ($desigId <= 0) {
        $db->prepare("INSERT INTO designations (title, created_at, updated_at) VALUES (?, NOW(), NOW())")
            ->execute(["Desig $suffix"]);
        $createdDesigId = (int)$db->lastInsertId();
        $desigId = $createdDesigId;
    }

    $mkUser = function (string $code, string $roleName, ?int $managerEmpId, bool $createEmp = true) use (
        $db, $roleIds, $deptId, $desigId, $suffix, &$createdUsers, &$createdEmps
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
            ")->execute([
                $uid, $empCode, $code, $suffix, $email,
                $deptId, $desigId, $managerEmpId,
            ]);
            $eid = (int)$db->lastInsertId();
            $createdEmps[] = $eid;
        }

        return ['uid' => $uid, 'eid' => $eid, 'token' => Auth::generateToken($uid), 'code' => $code];
    };

    $superAdmin     = $mkUser('SA', 'Super Admin', null);
    $hrAdminA       = $mkUser('HRA', 'HR Admin', $superAdmin['eid']);
    $hrExecA        = $mkUser('HREA', 'HR Executive', $hrAdminA['eid']);
    $directEmpA     = $mkUser('DIRA', 'Employee', $hrExecA['eid']);
    $mgrA1          = $mkUser('MGRA', 'Manager', $hrExecA['eid']);
    $indirectEmpA   = $mkUser('INDA', 'Employee', $mgrA1['eid']);

    $hrAdminB       = $mkUser('HRB', 'HR Admin', $superAdmin['eid']);
    $hrExecB        = $mkUser('HREB', 'HR Executive', $hrAdminB['eid']);
    $empB1          = $mkUser('EMPB', 'Employee', $hrExecB['eid']);

    $zeroHrExec     = $mkUser('ZHRE', 'HR Executive', $hrAdminA['eid']);
    $unlinkedHrExec = $mkUser('UHRE', 'HR Executive', null, false);

    // Create dedicated projects (distinct date window so utilization assertions are isolated from baseline data)
    $testDate = '2099-07-15';
    $mkProj = function (string $name, int $managerEmpId) use ($db, &$createdProjects): int {
        $db->prepare("
            INSERT INTO projects (name, manager_id, status, created_at, updated_at)
            VALUES (?, ?, 'Active', NOW(), NOW())
        ")->execute([$name, $managerEmpId]);
        $pid = (int)$db->lastInsertId();
        $createdProjects[] = $pid;
        return $pid;
    };

    $projDirA  = $mkProj("ProjDirA $suffix", $mgrA1['eid']);
    $projIndA  = $mkProj("ProjIndA $suffix", $mgrA1['eid']);
    $projSelf  = $mkProj("ProjSelf $suffix", $hrExecA['eid']);
    $projOutB  = $mkProj("ProjOutB $suffix", $hrExecB['eid']);

    $db->prepare("INSERT INTO tasks (project_id, name, status, created_at, updated_at) VALUES (?, ?, 'To Do', NOW(), NOW())")
        ->execute([$projDirA, "Task $suffix"]);
    $taskId = (int)$db->lastInsertId();
    $createdTasks[] = $taskId;

    $mkTs = function (int $empId, int $projId, float $billable, float $nonBillable) use ($db, $testDate, &$createdTimesheets): int {
        $hours = $billable + $nonBillable;
        $db->prepare("
            INSERT INTO timesheets (employee_id, project_id, date, hours, billable_hours, non_billable_hours, status, created_at, updated_at)
            VALUES (?, ?, ?, ?, ?, ?, 'Approved', NOW(), NOW())
        ")->execute([$empId, $projId, $testDate, $hours, $billable, $nonBillable]);
        $tid = (int)$db->lastInsertId();
        $createdTimesheets[] = $tid;
        return $tid;
    };

    // Direct reportee: 5 billable + 1 non-billable
    $mkTs($directEmpA['eid'], $projDirA, 5.0, 1.0);
    // Indirect reportee: 3 billable + 2 non-billable
    $mkTs($indirectEmpA['eid'], $projIndA, 3.0, 2.0);
    // HR Exec A self: 4 billable + 1 non-billable (must be EXCLUDED from HR Exec A administrative utilization!)
    $mkTs($hrExecA['eid'], $projSelf, 4.0, 1.0);
    // Other HR Exec B's reportee: 10 billable + 5 non-billable (must be EXCLUDED!)
    $mkTs($empB1['eid'], $projOutB, 10.0, 5.0);

    $q = "?from=$testDate&to=$testDate";

    // 1 & 2 & 3 & 4: Direct + indirect reportees included, own & HR Exec B excluded
    $resHreA = apiReq('GET', "/api/projects-utilization$q", $hrExecA['token']);
    $projIdsHreA = array_map(fn($p) => (int)$p['project_id'], $resHreA['body']['projects'] ?? []);
    assertTrue(
        $resHreA['status'] === 200
        && (float)($resHreA['body']['billable'] ?? -1) === 8.0
        && (float)($resHreA['body']['non_billable'] ?? -1) === 3.0
        && in_array($projDirA, $projIdsHreA, true)
        && in_array($projIndA, $projIdsHreA, true)
        && !in_array($projSelf, $projIdsHreA, true)
        && !in_array($projOutB, $projIdsHreA, true),
        '1-4. HR Exec A utilization includes direct + indirect reportees (8/3) and excludes self & HR Exec B hierarchy',
        $resHreA
    );

    // 5 & 6: Unlinked and zero-reportee HR Executive receive empty/zero utilization
    $resUnl = apiReq('GET', "/api/projects-utilization$q", $unlinkedHrExec['token']);
    $resZero = apiReq('GET', "/api/projects-utilization$q", $zeroHrExec['token']);
    assertTrue(
        $resUnl['status'] === 200
        && (float)($resUnl['body']['billable'] ?? -1) === 0.0
        && (float)($resUnl['body']['non_billable'] ?? -1) === 0.0
        && empty($resUnl['body']['projects']),
        '5. Unlinked HR Exec receives empty/zero utilization'
    );
    assertTrue(
        $resZero['status'] === 200
        && (float)($resZero['body']['billable'] ?? -1) === 0.0
        && (float)($resZero['body']['non_billable'] ?? -1) === 0.0
        && empty($resZero['body']['projects']),
        '6. Zero-reportee HR Exec receives empty/zero utilization'
    );

    // 7: Shared project & task viewing preserved
    $resProjs = apiReq('GET', '/api/projects', $hrExecA['token']);
    $resProjDet = apiReq('GET', "/api/projects/$projDirA", $hrExecA['token']);
    $listedProjIds = array_map(fn($p) => (int)$p['id'], $resProjs['body']['data'] ?? []);
    assertTrue(
        $resProjs['status'] === 200
        && in_array($projDirA, $listedProjIds, true)
        && $resProjDet['status'] === 200
        && !empty($resProjDet['body']['tasks']),
        '7. Shared project and task viewing remains accessible for HR Executive'
    );

    // 8: Project & task mutations remain forbidden (403) for HR Executive
    $resCreateP = apiReq('POST', '/api/projects', $hrExecA['token'], ['name' => "Fail $suffix"]);
    $resUpdP    = apiReq('PUT', "/api/projects/$projDirA", $hrExecA['token'], ['name' => "Fail $suffix"]);
    $resDelP    = apiReq('DELETE', "/api/projects/$projDirA", $hrExecA['token']);
    $resAddT    = apiReq('POST', "/api/projects/$projDirA/tasks", $hrExecA['token'], ['name' => "Fail $suffix"]);
    assertTrue(
        $resCreateP['status'] === 403
        && $resUpdP['status'] === 403
        && $resDelP['status'] === 403
        && $resAddT['status'] === 403,
        '8. Project/task mutations remain forbidden (403) for HR Executive'
    );

    // 9 & 10: Super Admin, HR Admin, Manager, and Employee behavior unchanged
    $resSA  = apiReq('GET', "/api/projects-utilization$q", $superAdmin['token']);
    $resHRA = apiReq('GET', "/api/projects-utilization$q", $hrAdminA['token']);
    $resMgr = apiReq('GET', "/api/projects-utilization$q", $mgrA1['token']);
    $resEmp = apiReq('GET', "/api/projects-utilization$q", $directEmpA['token']);
    assertTrue(
        $resSA['status'] === 200 && (float)($resSA['body']['billable'] ?? 0) >= 22.0
        && $resHRA['status'] === 200 && (float)($resHRA['body']['billable'] ?? -1) === 12.0
        && $resMgr['status'] === 200 && (float)($resMgr['body']['billable'] ?? -1) === 8.0
        && $resEmp['status'] === 200 && (float)($resEmp['body']['billable'] ?? -1) === 5.0,
        '9-10. Super Admin, HR Admin, Manager, and Employee utilization behavior remains unchanged'
    );
} finally {
    proc_terminate($serverProc);
    @unlink($routerScript);
    @rmdir($tmpDir);

    if (!empty($createdTimesheets)) {
        $in = implode(',', array_map('intval', $createdTimesheets));
        $db->exec("DELETE FROM timesheets WHERE id IN ($in)");
    }
    if (!empty($createdTasks)) {
        $in = implode(',', array_map('intval', $createdTasks));
        $db->exec("DELETE FROM tasks WHERE id IN ($in)");
    }
    if (!empty($createdProjects)) {
        $in = implode(',', array_map('intval', $createdProjects));
        $db->exec("DELETE FROM projects WHERE id IN ($in)");
    }
    if (!empty($createdEmps)) {
        $in = implode(',', array_map('intval', $createdEmps));
        $db->exec("DELETE FROM employees WHERE id IN ($in)");
    }
    if (!empty($createdUsers)) {
        $in = implode(',', array_map('intval', $createdUsers));
        $db->exec("DELETE FROM model_has_roles WHERE model_id IN ($in) AND model_type = 'App\\\\Models\\\\User'");
        $db->exec("DELETE FROM users WHERE id IN ($in)");
    }
    if ($createdDesigId) $db->exec("DELETE FROM designations WHERE id = " . (int)$createdDesigId);
    if ($createdDeptId) $db->exec("DELETE FROM departments WHERE id = " . (int)$createdDeptId);
}

echo "\nSUMMARY: Passed=$passed, Failed=$failed\n";
exit($failed > 0 ? 1 : 0);
