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

    // 17. Project Assignment Notifications
    $countProjNotif = function (int $uid, int $projectId) use ($db): int {
        $st = $db->prepare("SELECT COUNT(*) FROM notifications WHERE notifiable_id = ? AND type = 'project_assigned' AND data LIKE ?");
        $st->execute([$uid, '%"project_id":' . $projectId . '%']);
        return (int)$st->fetchColumn();
    };
    $getLatestProjNotif = function (int $uid, int $projectId) use ($db): ?array {
        $st = $db->prepare("SELECT * FROM notifications WHERE notifiable_id = ? AND type = 'project_assigned' AND data LIKE ? ORDER BY created_at DESC LIMIT 1");
        $st->execute([$uid, '%"project_id":' . $projectId . '%']);
        $row = $st->fetch(PDO::FETCH_ASSOC);
        return $row ?: null;
    };

    // 17a. Direct reportee creation notification (HR Admin A -> direct reportee hrExecA)
    $directProjRes = apiReq('POST', '/api/projects', $hrAdminA['token'], [
        'name' => "NotifDirect $suffix",
        'manager_id' => $hrExecA['eid'],
    ]);
    $directNotifPid = (int)($directProjRes['body']['id'] ?? 0);
    if ($directNotifPid > 0) $createdProjects[] = $directNotifPid;
    $directNotifRow = $getLatestProjNotif($hrExecA['uid'], $directNotifPid);
    $directNotifData = $directNotifRow ? json_decode((string)$directNotifRow['data'], true) : [];
    assertTrue(
        ($directProjRes['status'] === 200 || $directProjRes['status'] === 201)
        && $directNotifPid > 0
        && $countProjNotif($hrExecA['uid'], $directNotifPid) === 1
        && (int)($directNotifRow['notifiable_id'] ?? 0) === $hrExecA['uid']
        && ($directNotifData['title'] ?? '') === 'Project Assigned'
        && ($directNotifData['action_url'] ?? '') === '/projects'
        && (int)($directNotifData['project_id'] ?? 0) === $directNotifPid
        && (int)($directNotifData['manager_id'] ?? 0) === $hrExecA['eid']
        && $countProjNotif($hrAdminA['uid'], $directNotifPid) === 0
        && $countProjNotif($mgrB['uid'], $directNotifPid) === 0,
        '17a. HR Admin creates project for direct reportee: assigned recipient notified with users.id, actor & unrelated excluded',
        $directProjRes
    );

    // 17b. Indirect reportee creation notification (createdValidPid assigned to subMgrA earlier)
    $indirectNotifRow = $getLatestProjNotif($subMgrA['uid'], $createdValidPid);
    assertTrue(
        $createdValidPid > 0
        && $countProjNotif($subMgrA['uid'], $createdValidPid) === 1
        && (int)($indirectNotifRow['notifiable_id'] ?? 0) === $subMgrA['uid']
        && $countProjNotif($hrAdminA['uid'], $createdValidPid) === 0
        && $countProjNotif($mgrA['uid'], $createdValidPid) === 0
        && $countProjNotif($mgrB['uid'], $createdValidPid) === 0,
        '17b. HR Admin creates project for indirect reportee: only indirect Manager notified'
    );

    // 17c. Editing unrelated project fields does NOT create another assignment notification
    $editUnrelated = apiReq('PUT', "/api/projects/$createdValidPid", $hrAdminA['token'], [
        'description' => 'Updated unrelated field',
    ]);
    assertTrue(
        $editUnrelated['status'] === 200
        && $countProjNotif($subMgrA['uid'], $createdValidPid) === 1,
        '17c. Editing unrelated project fields does not create duplicate assignment notification'
    );

    // 17d. Reassignment notifies newly assigned Manager (mgrA) and does NOT re-notify previous Manager (subMgrA)
    $reassignRes = apiReq('PUT', "/api/projects/$createdValidPid", $hrAdminA['token'], [
        'manager_id' => $mgrA['eid'],
    ]);
    assertTrue(
        $reassignRes['status'] === 200
        && $countProjNotif($mgrA['uid'], $createdValidPid) === 1
        && $countProjNotif($subMgrA['uid'], $createdValidPid) === 1
        && $countProjNotif($hrAdminA['uid'], $createdValidPid) === 0,
        '17d. Reassignment notifies newly assigned Manager only, not previous Manager or actor'
    );

    // 17e. Self-assignment does NOT create self-notification
    $selfProjRes = apiReq('POST', '/api/projects', $hrAdminA['token'], [
        'name' => "SelfAssign $suffix",
        'manager_id' => $hrAdminA['eid'],
    ]);
    $selfProjId = (int)($selfProjRes['body']['id'] ?? 0);
    if ($selfProjId > 0) $createdProjects[] = $selfProjId;
    assertTrue(
        ($selfProjRes['status'] === 200 || $selfProjRes['status'] === 201)
        && $countProjNotif($hrAdminA['uid'], $selfProjId) === 0,
        '17e. Self-assignment does not create self-notification'
    );

    // 17f. Unlinked Manager (user_id IS NULL) does not cause project assignment to fail
    $unlinkedMgrEmp = $mkUser('PULM', 'Manager', $hrAdminA['eid'], true);
    $db->prepare("UPDATE employees SET user_id = NULL WHERE id = ?")->execute([$unlinkedMgrEmp['eid']]);
    $unlinkedProjRes = apiReq('POST', '/api/projects', $hrAdminA['token'], [
        'name' => "UnlinkedMgrProj $suffix",
        'manager_id' => $unlinkedMgrEmp['eid'],
    ]);
    $unlinkedProjId = (int)($unlinkedProjRes['body']['id'] ?? 0);
    if ($unlinkedProjId > 0) $createdProjects[] = $unlinkedProjId;
    assertTrue(
        ($unlinkedProjRes['status'] === 200 || $unlinkedProjRes['status'] === 201)
        && $unlinkedProjId > 0
        && $countProjNotif($unlinkedMgrEmp['uid'], $unlinkedProjId) === 0,
        '17f. Assigning unlinked Manager (user_id=NULL) succeeds without error or notification'
    );

    // 17g. Duplicate unread notification suppression & notification failure safety
    require_once "$backendDir/routes_notifications.php";
    require_once "$backendDir/routes_projects.php";
    $dupOk = createUserNotification(
        $db,
        $mgrA['uid'],
        'project_assigned',
        'Project Assigned',
        "You have been assigned as Project Manager for ValidAssign $suffix.",
        '/projects',
        ['project_id' => $createdValidPid, 'project_name' => "ValidAssign $suffix", 'manager_id' => $mgrA['eid']]
    );
    assertTrue(
        $dupOk && $countProjNotif($mgrA['uid'], $createdValidPid) === 1,
        '17g. Duplicate unread project_assigned notification is suppressed'
    );

    // Verify notification helper never throws even if notification insert fails (e.g. non-existent user)
    $noThrow = true;
    try {
        notifyProjectManagerAssigned($db, 99999999, $hrAdminA['uid'], $createdValidPid, 'Safe Test');
    } catch (\Throwable $e) {
        $noThrow = false;
    }
    assertTrue($noThrow, '17h. Notification failure/missing target never throws or invalidates project operation');

    // 18. Timesheet Records vs Project Utilization Scope Alignment
    // Log hours on projIndirectA (managed by mgrA) by:
    // - hrAdminA (3h, superior)
    // - hrExecA (2h, superior)
    // - mgrA (4h, self)
    // - empB (7h, unrelated hierarchy)
    // Existing baseline on projIndirectA: empA (5h billable + 1h non-billable = 6h)
    $mkTimesheet($hrAdminA['eid'], $projIndirectA, 3.0, 0.0);
    $mkTimesheet($hrExecA['eid'], $projIndirectA, 2.0, 0.0);
    $mkTimesheet($mgrA['eid'], $projIndirectA, 4.0, 0.0);
    $mkTimesheet($empB['eid'], $projIndirectA, 7.0, 0.0);

    $sumTsHours = function (array $rows): float {
        $sum = 0.0;
        foreach ($rows as $r) {
            $sum += (float)($r['hours'] ?? 0);
        }
        return $sum;
    };
    $sumUtilHours = function (array $body): float {
        return (float)($body['billable'] ?? 0) + (float)($body['non_billable'] ?? 0);
    };

    // Manager A Team: sees reportee empA (6h) only; excludes mgrA self (4h), superior hrExecA (2h), hrAdminA (3h), and empB (7h + 10h)
    $mgrTsRes = apiReq('GET', '/api/timesheets', $mgrA['token']);
    $mgrUtilRes = apiReq('GET', '/api/projects-utilization', $mgrA['token']);
    $mgrTsTotal = $sumTsHours($mgrTsRes['body']['data'] ?? []);
    $mgrUtilTotal = $sumUtilHours($mgrUtilRes['body'] ?? []);
    assertTrue(
        $mgrTsRes['status'] === 200
        && $mgrUtilRes['status'] === 200
        && abs($mgrTsTotal - 6.0) < 0.01
        && abs($mgrUtilTotal - 6.0) < 0.01,
        "18a. Manager A Team Timesheet Records ($mgrTsTotal) and Project Utilization ($mgrUtilTotal) both include reportees only (6h) and exclude self/superiors/unrelated"
    );

    // Manager A My: sees own 4h only
    $mgrTsMineRes = apiReq('GET', '/api/timesheets?scope=mine', $mgrA['token']);
    $mgrUtilMineRes = apiReq('GET', '/api/projects-utilization?scope=mine', $mgrA['token']);
    assertTrue(
        $mgrTsMineRes['status'] === 200
        && $mgrUtilMineRes['status'] === 200
        && abs($sumTsHours($mgrTsMineRes['body']['data'] ?? []) - 4.0) < 0.01
        && abs($sumUtilHours($mgrUtilMineRes['body'] ?? []) - 4.0) < 0.01,
        '18a-mine. Manager A My Timesheet Records and Project Utilization both return own hours only (4h)'
    );

    // HR Executive A: Team = reportees only (mgrA 4h + empA 6h = 10h); My = own 2h only
    $hreTsRes = apiReq('GET', '/api/timesheets', $hrExecA['token']);
    $hreUtilRes = apiReq('GET', '/api/projects-utilization', $hrExecA['token']);
    $hreTsTotal = $sumTsHours($hreTsRes['body']['data'] ?? []);
    $hreUtilTotal = $sumUtilHours($hreUtilRes['body'] ?? []);
    $hreTsMine = apiReq('GET', '/api/timesheets?scope=mine', $hrExecA['token']);
    $hreUtilMine = apiReq('GET', '/api/projects-utilization?scope=mine', $hrExecA['token']);
    assertTrue(
        $hreTsRes['status'] === 200
        && $hreUtilRes['status'] === 200
        && abs($hreTsTotal - 10.0) < 0.01
        && abs($hreUtilTotal - 10.0) < 0.01
        && abs($sumTsHours($hreTsMine['body']['data'] ?? []) - 2.0) < 0.01
        && abs($sumUtilHours($hreUtilMine['body'] ?? []) - 2.0) < 0.01,
        "18b. HR Executive A Team ($hreTsTotal/$hreUtilTotal=10h) and My (2h) match across Records and Utilization"
    );

    // HR Admin A: Team = reportees only (hrExecA 2h + mgrA 4h + empA 6h = 12h); My = own 3h only
    $hraTsRes = apiReq('GET', '/api/timesheets', $hrAdminA['token']);
    $hraUtilRes = apiReq('GET', '/api/projects-utilization', $hrAdminA['token']);
    $hraTsTotal = $sumTsHours($hraTsRes['body']['data'] ?? []);
    $hraUtilTotal = $sumUtilHours($hraUtilRes['body'] ?? []);
    $hraTsMine = apiReq('GET', '/api/timesheets?scope=mine', $hrAdminA['token']);
    $hraUtilMine = apiReq('GET', '/api/projects-utilization?scope=mine', $hrAdminA['token']);
    assertTrue(
        $hraTsRes['status'] === 200
        && $hraUtilRes['status'] === 200
        && abs($hraTsTotal - 12.0) < 0.01
        && abs($hraUtilTotal - 12.0) < 0.01
        && abs($sumTsHours($hraTsMine['body']['data'] ?? []) - 3.0) < 0.01
        && abs($sumUtilHours($hraUtilMine['body'] ?? []) - 3.0) < 0.01,
        "18c. HR Admin A Team ($hraTsTotal/$hraUtilTotal=12h) and My (3h) match across Records and Utilization"
    );

    // Employee A: own only = 6h
    $empTsRes = apiReq('GET', '/api/timesheets', $empA['token']);
    $empUtilRes = apiReq('GET', '/api/projects-utilization', $empA['token']);
    assertTrue(
        abs($sumTsHours($empTsRes['body']['data'] ?? []) - 6.0) < 0.01
        && abs($sumUtilHours($empUtilRes['body'] ?? []) - 6.0) < 0.01,
        '18d. Employee A sees own records and utilization only (6h)'
    );

    echo "\nSUMMARY: Passed=$passed Failed=$failed\n";
} finally {
    if (!empty($createdUsers)) {
        $inU = implode(',', array_map('intval', $createdUsers));
        $db->exec("DELETE FROM notifications WHERE notifiable_id IN ($inU)");
    }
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
