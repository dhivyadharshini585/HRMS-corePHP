<?php
declare(strict_types=1);

/**
 * TimesheetsHrAdminIsolationTest.php
 *
 * Stage 10B: Timesheets - HR Admin Hierarchy Isolation Test Suite.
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
        $extra = $debugRes !== null ? ' | status=' . ($debugRes['status'] ?? '?') . ' body=' . substr(json_encode($debugRes['body'] ?? null), 0, 260) : '';
        echo "FAIL [$label]$extra\n";
    }
}

$port = 18116;
$tmpDir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'hrms_ts_s10b_' . uniqid();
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
$createdTsIds = [];
$createdProjectId = null;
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

    $deptId = (int)$db->query("SELECT id FROM departments LIMIT 1")->fetchColumn();
    if ($deptId <= 0) {
        $db->prepare("INSERT INTO departments (name, description, created_at, updated_at) VALUES (?, 'S10B', NOW(), NOW())")->execute(["S10TS Dept $suffix"]);
        $deptId = (int)$db->lastInsertId();
        $createdDeptId = $deptId;
    }
    $desigId = (int)$db->query("SELECT id FROM designations LIMIT 1")->fetchColumn();
    if ($desigId <= 0) {
        $db->prepare("INSERT INTO designations (title, description, created_at, updated_at) VALUES (?, 'S10B', NOW(), NOW())")->execute(["S10TS Desig $suffix"]);
        $desigId = (int)$db->lastInsertId();
        $createdDesigId = $desigId;
    }
    $projectId = (int)$db->query("SELECT id FROM projects LIMIT 1")->fetchColumn();
    if ($projectId <= 0) {
        $db->prepare("INSERT INTO projects (name, status, created_at, updated_at) VALUES (?, 'Active', NOW(), NOW())")->execute(["S10TS Project $suffix"]);
        $projectId = (int)$db->lastInsertId();
        $createdProjectId = $projectId;
    }

    $createUserAndEmp = function (string $tag, string $roleName, ?int $managerEmpId = null, bool $withEmployee = true) use ($db, $roleIds, $deptId, $desigId, $suffix, &$createdUserIds, &$createdEmpIds): array {
        $email = "s10ts_{$tag}_{$suffix}@test.local";
        $hash = password_hash('Test@123', PASSWORD_BCRYPT);
        $db->prepare("INSERT INTO users (name, email, password, created_at, updated_at) VALUES (?, ?, ?, NOW(), NOW())")->execute(["S10TS $tag", $email, $hash]);
        $uid = (int)$db->lastInsertId();
        $createdUserIds[] = $uid;
        $db->prepare("INSERT INTO model_has_roles (role_id, model_type, model_id) VALUES (?, 'App\\\\Models\\\\User', ?)")->execute([$roleIds[$roleName], $uid]);

        $empId = null;
        if ($withEmployee) {
            $empCode = "S10TS-{$tag}-" . substr($suffix, -4);
            $db->prepare("INSERT INTO employees (employee_code, first_name, last_name, email, department_id, designation_id, manager_id, employment_status, date_of_joining, user_id, created_at, updated_at) VALUES (?, ?, 'User', ?, ?, ?, ?, 'Active', '2025-01-01', ?, NOW(), NOW())")
                ->execute([$empCode, "S10TS_$tag", $email, $deptId, $desigId, $managerEmpId, $uid]);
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

    // 1. Create timesheets
    $tsOwn = apiCall('POST', '/api/timesheets', $hrAdminA['user_id'], ['project_id' => $projectId, 'date' => '2026-12-20', 'hours' => 8, 'status' => 'Submitted']);
    assertTrue($tsOwn['status'] === 200 && !empty($tsOwn['body']['id']), 'HR Admin A creates own timesheet (200)', $tsOwn);
    $tsOwnId = (int)($tsOwn['body']['id'] ?? 0);
    if ($tsOwnId > 0) $createdTsIds[] = $tsOwnId;

    $tsA1 = apiCall('POST', '/api/timesheets', $hrAdminA['user_id'], ['employee_id' => $mgrA1['employee_id'], 'project_id' => $projectId, 'date' => '2026-12-20', 'hours' => 8, 'status' => 'Draft']);
    assertTrue($tsA1['status'] === 200 && !empty($tsA1['body']['id']), 'HR Admin A creates timesheet for direct reportee (200)', $tsA1);
    $tsA1Id = (int)($tsA1['body']['id'] ?? 0);
    if ($tsA1Id > 0) $createdTsIds[] = $tsA1Id;

    $tsA2 = apiCall('POST', '/api/timesheets', $empA2['user_id'], ['project_id' => $projectId, 'date' => '2026-12-20', 'hours' => 8]);
    assertTrue($tsA2['status'] === 200 && !empty($tsA2['body']['id']), 'Employee A2 creates own Draft timesheet (200)', $tsA2);
    $tsA2Id = (int)($tsA2['body']['id'] ?? 0);
    if ($tsA2Id > 0) $createdTsIds[] = $tsA2Id;

    assertTrue(apiCall('POST', '/api/timesheets', $hrAdminA['user_id'], ['employee_id' => $empB1['employee_id'], 'project_id' => $projectId, 'date' => '2026-12-20', 'hours' => 8])['status'] === 403, 'HR Admin A blocked from creating timesheet for B1 (403)');
    assertTrue(apiCall('POST', '/api/timesheets/weekly', $hrAdminA['user_id'], ['employee_id' => $empB1['employee_id'], 'entries' => [['project_id' => $projectId, 'date' => '2026-12-21', 'hours' => 8]]])['status'] === 403, 'HR Admin A blocked from weekly submit for B1 (403)');

    $tsB1 = apiCall('POST', '/api/timesheets', $hrAdminB['user_id'], ['employee_id' => $empB1['employee_id'], 'project_id' => $projectId, 'date' => '2026-12-20', 'hours' => 8, 'status' => 'Submitted']);
    assertTrue($tsB1['status'] === 200 && !empty($tsB1['body']['id']), 'HR Admin B creates timesheet for B1 (200)', $tsB1);
    $tsB1Id = (int)($tsB1['body']['id'] ?? 0);
    if ($tsB1Id > 0) $createdTsIds[] = $tsB1Id;

    // 2. Listing isolation
    $extractIds = fn(array $res): array => array_map(fn($r) => (int)$r['id'], $res['body']['data'] ?? []);
    $listA = apiCall('GET', '/api/timesheets', $hrAdminA['user_id']);
    $idsA = $extractIds($listA);
    assertTrue($listA['status'] === 200 && !in_array($tsOwnId, $idsA, true) && in_array($tsA1Id, $idsA, true) && in_array($tsA2Id, $idsA, true) && !in_array($tsB1Id, $idsA, true), 'HR Admin A lists direct/indirect reportees only (excludes self and B1)', $listA);
    assertTrue(apiCall('GET', '/api/timesheets?employee_id=' . $empB1['employee_id'], $hrAdminA['user_id'])['status'] === 403, 'HR Admin A blocked from ?employee_id=B1 (403)');

    $listAMine = apiCall('GET', '/api/timesheets?scope=mine', $hrAdminA['user_id']);
    $idsAMine = $extractIds($listAMine);
    assertTrue(
        $listAMine['status'] === 200
        && in_array($tsOwnId, $idsAMine, true)
        && !in_array($tsA1Id, $idsAMine, true)
        && !in_array($tsA2Id, $idsAMine, true)
        && !in_array($tsB1Id, $idsAMine, true),
        'HR Admin A ?scope=mine returns own timesheets only (excludes reportees and B1)',
        $listAMine
    );
    assertTrue(apiCall('GET', '/api/timesheets?scope=mine&employee_id=' . $mgrA1['employee_id'], $hrAdminA['user_id'])['status'] === 403, 'HR Admin A ?scope=mine&employee_id=other returns 403');
    assertTrue(apiCall('GET', '/api/timesheets?scope=bogus', $hrAdminA['user_id'])['status'] === 422, 'Invalid scope parameter returns 422');

    $listU = apiCall('GET', '/api/timesheets', $unlinkedHrAdmin['user_id']);
    assertTrue($listU['status'] === 200 && empty($listU['body']['data']), 'Unlinked HR Admin gets empty timesheets list');

    $listHRE = apiCall('GET', '/api/timesheets', $hrExec['user_id']);
    $idsHRE = $extractIds($listHRE);
    assertTrue($listHRE['status'] === 200 && !in_array($tsA1Id, $idsHRE, true) && !in_array($tsB1Id, $idsHRE, true), 'HR Executive without reportees is isolated from A1 and B1 timesheets');

    $listSA = apiCall('GET', '/api/timesheets', $superAdmin['user_id']);
    $idsSA = $extractIds($listSA);
    assertTrue($listSA['status'] === 200 && in_array($tsA1Id, $idsSA, true) && in_array($tsB1Id, $idsSA, true), 'Super Admin retains org-wide timesheet list');

    $listEmp = apiCall('GET', '/api/timesheets', $empA2['user_id']);
    $idsEmp = $extractIds($listEmp);
    assertTrue($listEmp['status'] === 200 && in_array($tsA2Id, $idsEmp, true) && !in_array($tsA1Id, $idsEmp, true), 'Employee sees own timesheets only');

    // 3. Submit, Approve, Reject, Delete
    assertTrue(apiCall('POST', "/api/timesheets/$tsA1Id/submit", $hrAdminA['user_id'])['status'] === 200, 'HR Admin A submits reportee A1 timesheet (200)');
    assertTrue(apiCall('POST', "/api/timesheets/$tsA2Id/submit", $empA2['user_id'])['status'] === 200, 'Employee A2 submits own timesheet (200)');
    assertTrue(apiCall('POST', "/api/timesheets/$tsA2Id/approve", $mgrA1['user_id'])['status'] === 200, 'Manager A1 approves direct reportee A2 timesheet (200)');
    assertTrue(apiCall('POST', "/api/timesheets/$tsOwnId/approve", $hrAdminA['user_id'])['status'] === 403, 'HR Admin A blocked from self-approving own timesheet (403)');
    assertTrue(apiCall('POST', "/api/timesheets/$tsOwnId/reject", $hrAdminA['user_id'])['status'] === 403, 'HR Admin A blocked from self-rejecting own timesheet (403)');
    assertTrue(apiCall('POST', "/api/timesheets/$tsB1Id/approve", $hrAdminA['user_id'])['status'] === 403, 'HR Admin A blocked from approving B1 timesheet (403)');
    assertTrue(apiCall('POST', "/api/timesheets/$tsB1Id/reject", $hrAdminA['user_id'])['status'] === 403, 'HR Admin A blocked from rejecting B1 timesheet (403)');
    assertTrue(apiCall('POST', "/api/timesheets/$tsA1Id/approve", $hrAdminA['user_id'])['status'] === 200, 'HR Admin A approves reportee A1 timesheet (200)');
    assertTrue(apiCall('POST', "/api/timesheets/$tsB1Id/reject", $hrAdminB['user_id'])['status'] === 200, 'HR Admin B rejects B1 timesheet (200)');

    assertTrue(apiCall('DELETE', "/api/timesheets/$tsB1Id", $hrAdminA['user_id'])['status'] === 403, 'HR Admin A blocked from deleting B1 timesheet (403)');
    assertTrue(apiCall('DELETE', "/api/timesheets/$tsA1Id", $hrAdminA['user_id'])['status'] === 204, 'HR Admin A deletes reportee A1 timesheet (204)');
} finally {
    proc_terminate($serverProc);
    @proc_close($serverProc);

    if (!empty($createdTsIds)) {
        $in = implode(',', array_map('intval', $createdTsIds));
        $db->exec("DELETE FROM timesheets WHERE id IN ($in)");
    }
    if (!empty($createdEmpIds)) {
        $in = implode(',', array_map('intval', $createdEmpIds));
        $db->exec("DELETE FROM employees WHERE id IN ($in)");
    }
    if (!empty($createdUserIds)) {
        $in = implode(',', array_map('intval', $createdUserIds));
        $db->exec("DELETE FROM model_has_roles WHERE model_id IN ($in)");
        $db->exec("DELETE FROM users WHERE id IN ($in)");
    }
    if ($createdProjectId !== null) $db->prepare("DELETE FROM projects WHERE id = ?")->execute([$createdProjectId]);
    if ($createdDesigId !== null) $db->prepare("DELETE FROM designations WHERE id = ?")->execute([$createdDesigId]);
    if ($createdDeptId !== null) $db->prepare("DELETE FROM departments WHERE id = ?")->execute([$createdDeptId]);
    @array_map('unlink', glob($tmpDir . DIRECTORY_SEPARATOR . '*'));
    @rmdir($tmpDir);
}

echo "\nSUMMARY: Passed=$passed, Failed=$failed\n";
exit($failed > 0 ? 1 : 0);
