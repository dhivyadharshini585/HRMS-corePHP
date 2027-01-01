<?php
declare(strict_types=1);

/**
 * HrExecutiveOperationalModulesIsolationTest.php
 *
 * Stage 11D: HR Executive Hierarchy Isolation across Timesheets, Performance, Training, Assets, and Helpdesk.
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

$port = 18124;
$tmpDir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'hrms_hre_s11d_' . uniqid();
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

$suffix = 'S11D_' . time();
$createdUsers = [];
$createdEmps = [];
$createdTimesheets = [];
$createdCycles = [];
$createdGoals = [];
$createdReviews = [];
$createdTrainings = [];
$createdAttendees = [];
$createdAssets = [];
$createdTickets = [];
$createdDeptId = null;
$createdDesigId = null;
$createdProjectId = null;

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
        $db->prepare("INSERT INTO departments (name, description, created_at, updated_at) VALUES (?, 'S11D', NOW(), NOW())")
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

    $projectId = (int)$db->query("SELECT id FROM projects LIMIT 1")->fetchColumn();
    if ($projectId <= 0) {
        $db->prepare("INSERT INTO projects (name, created_at, updated_at) VALUES (?, NOW(), NOW())")
            ->execute(["Project $suffix"]);
        $createdProjectId = (int)$db->lastInsertId();
        $projectId = $createdProjectId;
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

    $today = date('Y-m-d');

    // =========================================================================
    // 1. TIMESHEETS ISOLATION
    // =========================================================================
    $mkTs = function (int $empId, string $status = 'Submitted') use ($db, $projectId, $today, &$createdTimesheets): int {
        $db->prepare("
            INSERT INTO timesheets (employee_id, project_id, date, hours, billable_hours, non_billable_hours, status, created_at, updated_at)
            VALUES (?, ?, ?, 8.0, 8.0, 0, ?, NOW(), NOW())
        ")->execute([$empId, $projectId, $today, $status]);
        $tid = (int)$db->lastInsertId();
        $createdTimesheets[] = $tid;
        return $tid;
    };

    $tsSelf = $mkTs($hrExecA['eid'], 'Submitted');
    $tsDirA = $mkTs($directEmpA['eid'], 'Submitted');
    $tsIndA = $mkTs($indirectEmpA['eid'], 'Submitted');
    $tsEmpB = $mkTs($empB1['eid'], 'Submitted');

    $resTsList = apiReq('GET', '/api/timesheets', $hrExecA['token']);
    $tsIds = array_map(fn($r) => (int)$r['id'], $resTsList['body']['data'] ?? []);
    assertTrue(
        $resTsList['status'] === 200
        && !in_array($tsSelf, $tsIds, true)
        && in_array($tsDirA, $tsIds, true)
        && in_array($tsIndA, $tsIds, true)
        && !in_array($tsEmpB, $tsIds, true),
        '1a. HR Exec A GET /api/timesheets sees direct and indirect reportees only (excludes self and B)'
    );

    assertTrue(
        apiReq('GET', "/api/timesheets?employee_id={$empB1['eid']}", $hrExecA['token'])['status'] === 403,
        '1b. HR Exec A ?employee_id=out-of-hierarchy returns 403'
    );

    $resTsMine = apiReq('GET', '/api/timesheets?scope=mine', $hrExecA['token']);
    $tsMineIds = array_map(fn($r) => (int)$r['id'], $resTsMine['body']['data'] ?? []);
    assertTrue(
        $resTsMine['status'] === 200
        && in_array($tsSelf, $tsMineIds, true)
        && !in_array($tsDirA, $tsMineIds, true)
        && !in_array($tsIndA, $tsMineIds, true)
        && !in_array($tsEmpB, $tsMineIds, true)
        && apiReq('GET', "/api/timesheets?scope=mine&employee_id={$directEmpA['eid']}", $hrExecA['token'])['status'] === 403,
        '1b-mine. HR Exec A ?scope=mine returns own timesheets only and rejects other employee_id (403)'
    );

    $resTsZero = apiReq('GET', '/api/timesheets', $zeroHrExec['token']);
    $resTsUnl  = apiReq('GET', '/api/timesheets', $unlinkedHrExec['token']);
    assertTrue(
        $resTsZero['status'] === 200 && empty($resTsZero['body']['data'])
        && $resTsUnl['status'] === 200 && empty($resTsUnl['body']['data']),
        '1c. Zero-reportee & unlinked HR Exec GET /api/timesheets fail closed'
    );

    assertTrue(
        apiReq('POST', "/api/timesheets/$tsSelf/approve", $hrExecA['token'])['status'] === 403
        && apiReq('POST', "/api/timesheets/$tsSelf/reject", $hrExecA['token'])['status'] === 403,
        '1d. HR Exec A blocked from self-approving and self-rejecting timesheets (403)'
    );

    assertTrue(
        apiReq('POST', "/api/timesheets/$tsEmpB/approve", $hrExecA['token'])['status'] === 403
        && apiReq('POST', "/api/timesheets/$tsEmpB/reject", $hrExecA['token'])['status'] === 403,
        '1e. HR Exec A blocked from approving/rejecting out-of-hierarchy timesheet (403)'
    );

    assertTrue(
        apiReq('POST', "/api/timesheets/$tsDirA/approve", $hrExecA['token'])['status'] === 200
        && apiReq('POST', "/api/timesheets/$tsIndA/reject", $hrExecA['token'])['status'] === 200,
        '1f. HR Exec A approves direct reportee and rejects indirect reportee timesheets (200)'
    );

    $resTsCreateOut = apiReq('POST', '/api/timesheets', $hrExecA['token'], [
        'employee_id' => $empB1['eid'], 'project_id' => $projectId, 'date' => $today, 'hours' => 4,
    ]);
    $resTsCreateSelf = apiReq('POST', '/api/timesheets', $hrExecA['token'], [
        'project_id' => $projectId, 'date' => $today, 'hours' => 4,
    ]);
    if (!empty($resTsCreateSelf['body']['id'])) $createdTimesheets[] = (int)$resTsCreateSelf['body']['id'];
    assertTrue(
        $resTsCreateOut['status'] === 403 && in_array($resTsCreateSelf['status'], [200, 201], true),
        '1g. HR Exec A POST /api/timesheets blocked for out-of-hierarchy (403), self-service preserved'
    );

    // =========================================================================
    // 2. PERFORMANCE ISOLATION
    // =========================================================================
    $resCyc = apiReq('POST', '/api/performance-cycles', $hrExecA['token'], [
        'name' => "Cycle $suffix", 'start_date' => $today, 'end_date' => $today, 'status' => 'Active',
    ]);
    $cycleId = (int)($resCyc['body']['id'] ?? 0);
    if ($cycleId > 0) $createdCycles[] = $cycleId;
    assertTrue(
        in_array($resCyc['status'], [200, 201], true) && $cycleId > 0,
        '2a. HR Exec A retains shared performance-cycle creation permission'
    );

    $mkGoal = function (int $empId, string $token) use ($cycleId, $suffix, &$createdGoals): int {
        $res = apiReq('POST', '/api/performance-goals', $token, [
            'employee_id' => $empId, 'cycle_id' => $cycleId, 'goal' => "Goal $suffix",
            'target' => '100%', 'deadline' => '2026-12-31', 'progress' => 10, 'status' => 'in_progress',
        ]);
        $gid = (int)($res['body']['id'] ?? 0);
        if ($gid > 0) $createdGoals[] = $gid;
        return $gid;
    };
    $goalSelf = $mkGoal($hrExecA['eid'], $hrExecA['token']);
    $goalIndA = $mkGoal($indirectEmpA['eid'], $hrExecA['token']);
    $goalEmpB = $mkGoal($empB1['eid'], $superAdmin['token']);

    $resGoals = apiReq('GET', '/api/performance-goals', $hrExecA['token']);
    $goalIds = array_map(fn($r) => (int)$r['id'], is_array($resGoals['body']) ? $resGoals['body'] : []);
    assertTrue(
        $resGoals['status'] === 200
        && in_array($goalSelf, $goalIds, true)
        && in_array($goalIndA, $goalIds, true)
        && !in_array($goalEmpB, $goalIds, true),
        '2b. HR Exec A performance-goals scoped to self + reportees'
    );

    assertTrue(
        apiReq('GET', "/api/performance-goals/$goalIndA", $hrExecA['token'])['status'] === 200
        && apiReq('GET', "/api/performance-goals/$goalEmpB", $hrExecA['token'])['status'] === 403
        && apiReq('PUT', "/api/performance-goals/$goalEmpB", $hrExecA['token'], ['progress' => 90])['status'] === 403,
        '2c. HR Exec A goal detail/update allowed for indirect reportee (200), blocked outside hierarchy (403)'
    );

    $resRevIndA = apiReq('POST', '/api/performance-reviews', $hrExecA['token'], [
        'cycle_id' => $cycleId, 'employee_id' => $indirectEmpA['eid'], 'reviewer_id' => $mgrA1['eid'],
        'rating_technical_skills' => 4, 'status' => 'submitted',
    ]);
    $revIndA = (int)($resRevIndA['body']['id'] ?? 0);
    if ($revIndA > 0) $createdReviews[] = $revIndA;

    $resRevEmpB = apiReq('POST', '/api/performance-reviews', $superAdmin['token'], [
        'cycle_id' => $cycleId, 'employee_id' => $empB1['eid'], 'reviewer_id' => $hrExecB['eid'],
        'rating_technical_skills' => 5, 'status' => 'submitted',
    ]);
    $revEmpB = (int)($resRevEmpB['body']['id'] ?? 0);
    if ($revEmpB > 0) $createdReviews[] = $revEmpB;

    $resRep = apiReq('GET', '/api/reports/performance/employee-ratings', $hrExecA['token']);
    $repEmpIds = array_map(fn($r) => (int)$r['employee_id'], $resRep['body']['data'] ?? []);
    assertTrue(
        $resRep['status'] === 200
        && in_array($indirectEmpA['eid'], $repEmpIds, true)
        && !in_array($empB1['eid'], $repEmpIds, true),
        '2d. HR Exec A performance ratings report scoped to reportees only'
    );

    // =========================================================================
    // 3. TRAINING ISOLATION
    // =========================================================================
    $resTr = apiReq('POST', '/api/trainings', $hrExecA['token'], [
        'training_name' => "Training $suffix", 'start_date' => $today, 'end_date' => $today, 'status' => 'scheduled',
    ]);
    $trId = (int)($resTr['body']['data']['id'] ?? 0);
    if ($trId > 0) $createdTrainings[] = $trId;
    assertTrue(
        in_array($resTr['status'], [200, 201], true) && $trId > 0,
        '3a. HR Exec A retains shared training catalog creation permission'
    );

    $resEnrInd = apiReq('POST', '/api/training-attendees', $hrExecA['token'], ['training_id' => $trId, 'employee_id' => $indirectEmpA['eid']]);
    $attIndId = (int)($resEnrInd['body']['data']['id'] ?? 0);
    if ($attIndId > 0) $createdAttendees[] = $attIndId;

    $resEnrOut = apiReq('POST', '/api/training-attendees', $hrExecA['token'], ['training_id' => $trId, 'employee_id' => $empB1['eid']]);

    $resEnrB = apiReq('POST', '/api/training-attendees', $superAdmin['token'], ['training_id' => $trId, 'employee_id' => $empB1['eid']]);
    $attBId = (int)($resEnrB['body']['data']['id'] ?? 0);
    if ($attBId > 0) $createdAttendees[] = $attBId;

    assertTrue(
        in_array($resEnrInd['status'], [200, 201], true) && $resEnrOut['status'] === 403,
        '3b. HR Exec A enrolls indirect reportee (200/201), blocked for out-of-hierarchy employee (403)'
    );

    assertTrue(
        apiReq('GET', "/api/training-attendees/$attIndId", $hrExecA['token'])['status'] === 200
        && apiReq('GET', "/api/training-attendees/$attBId", $hrExecA['token'])['status'] === 403
        && apiReq('DELETE', "/api/training-attendees/$attBId", $hrExecA['token'])['status'] === 403,
        '3c. HR Exec A views reportee attendee (200), blocked from out-of-hierarchy view/delete (403)'
    );

    // =========================================================================
    // 4. ASSETS ISOLATION
    // =========================================================================
    $resAsset = apiReq('POST', '/api/assets', $hrExecA['token'], [
        'asset_id' => "AST-$suffix", 'type' => 'Laptop', 'name' => "Laptop $suffix", 'condition' => 'Good',
    ]);
    $assetId = (int)($resAsset['body']['id'] ?? 0);
    if ($assetId > 0) $createdAssets[] = $assetId;
    assertTrue(
        in_array($resAsset['status'], [200, 201], true) && $assetId > 0,
        '4a. HR Exec A retains shared asset catalog creation permission'
    );

    $resAssignOut = apiReq('POST', "/api/assets/$assetId/assign", $hrExecA['token'], [
        'employee_id' => $empB1['eid'], 'assigned_date' => $today,
    ]);
    $resAssignIn = apiReq('POST', "/api/assets/$assetId/assign", $hrExecA['token'], [
        'employee_id' => $indirectEmpA['eid'], 'assigned_date' => $today,
    ]);
    assertTrue(
        $resAssignOut['status'] === 403 && $resAssignIn['status'] === 200,
        '4b. HR Exec A asset assign blocked outside hierarchy (403), allowed for indirect reportee (200)'
    );

    // Assign a second asset to empB1 via Super Admin and verify HR Exec A cannot see assignee or return it
    $resAssetB = apiReq('POST', '/api/assets', $superAdmin['token'], [
        'asset_id' => "ASTB-$suffix", 'type' => 'Laptop', 'name' => "LaptopB $suffix", 'condition' => 'Good',
    ]);
    $assetBId = (int)($resAssetB['body']['id'] ?? 0);
    if ($assetBId > 0) $createdAssets[] = $assetBId;
    apiReq('POST', "/api/assets/$assetBId/assign", $superAdmin['token'], [
        'employee_id' => $empB1['eid'], 'assigned_date' => $today,
    ]);

    $resAssetsList = apiReq('GET', '/api/assets', $hrExecA['token']);
    $assigneeMasked = false;
    foreach ($resAssetsList['body']['data'] ?? [] as $row) {
        if ((int)$row['id'] === $assetBId) {
            $assigneeMasked = ($row['current_assignee'] === null);
        }
    }
    $resHistA = apiReq('GET', '/api/asset-assignments', $hrExecA['token']);
    $histEmpIds = array_map(fn($r) => (int)$r['employee_id'], $resHistA['body']['data'] ?? []);
    assertTrue(
        $assigneeMasked
        && in_array($indirectEmpA['eid'], $histEmpIds, true)
        && !in_array($empB1['eid'], $histEmpIds, true),
        '4c. HR Exec A asset list masks out-of-hierarchy assignee and asset-assignments excludes B1'
    );

    $resRetOut = apiReq('POST', "/api/assets/$assetBId/return", $hrExecA['token'], ['returned_date' => $today]);
    assertTrue($resRetOut['status'] === 403, '4d. HR Exec A blocked from returning out-of-hierarchy asset (403)');

    // =========================================================================
    // 5. HELPDESK PRESERVATION (NO TEAM-WIDE EXPANSION)
    // =========================================================================
    $db->prepare("
        INSERT INTO support_tickets (ticket_number, employee_id, problem, category, priority, status, created_at, updated_at)
        VALUES (?, ?, 'Own issue', 'IT Support', 'Medium', 'Open', NOW(), NOW())
    ")->execute(["TKT-OWN-$suffix", $hrExecA['eid']]);
    $tktOwn = (int)$db->lastInsertId();
    $createdTickets[] = $tktOwn;

    $db->prepare("
        INSERT INTO support_tickets (ticket_number, employee_id, assigned_to, problem, category, priority, status, created_at, updated_at)
        VALUES (?, ?, ?, 'Assigned issue', 'IT Support', 'Medium', 'Open', NOW(), NOW())
    ")->execute(["TKT-ASG-$suffix", $empB1['eid'], $hrExecA['uid']]);
    $tktAsg = (int)$db->lastInsertId();
    $createdTickets[] = $tktAsg;

    $db->prepare("
        INSERT INTO support_tickets (ticket_number, employee_id, problem, category, priority, status, created_at, updated_at)
        VALUES (?, ?, 'Reportee unassigned issue', 'IT Support', 'Medium', 'Open', NOW(), NOW())
    ")->execute(["TKT-REP-$suffix", $directEmpA['eid']]);
    $tktRep = (int)$db->lastInsertId();
    $createdTickets[] = $tktRep;

    $resTkts = apiReq('GET', '/api/support-tickets', $hrExecA['token']);
    $tktIds = array_map(fn($r) => (int)$r['id'], $resTkts['body']['data'] ?? []);
    assertTrue(
        $resTkts['status'] === 200
        && in_array($tktOwn, $tktIds, true)
        && in_array($tktAsg, $tktIds, true)
        && in_array($tktRep, $tktIds, true),
        '5a. Helpdesk: HR Exec A sees own, assigned, and reportee tickets (hierarchy-scoped)'
    );

    assertTrue(
        apiReq('PATCH', "/api/support-tickets/$tktAsg/status", $hrExecA['token'], ['status' => 'In Progress'])['status'] === 200
        && apiReq('PATCH', "/api/support-tickets/$tktRep/status", $hrExecA['token'], ['status' => 'In Progress'])['status'] === 200,
        '5b. Helpdesk update allowed for assigned ticket (200) and reportee ticket (200)'
    );
} finally {
    proc_terminate($serverProc);
    @unlink($routerScript);
    @rmdir($tmpDir);

    if (!empty($createdTickets)) {
        $in = implode(',', array_map('intval', $createdTickets));
        $db->exec("DELETE FROM support_tickets WHERE id IN ($in)");
    }
    if (!empty($createdAssets)) {
        $in = implode(',', array_map('intval', $createdAssets));
        $db->exec("DELETE FROM asset_assignments WHERE asset_id IN ($in)");
        $db->exec("DELETE FROM assets WHERE id IN ($in)");
    }
    if (!empty($createdAttendees)) {
        $in = implode(',', array_map('intval', $createdAttendees));
        $db->exec("DELETE FROM training_attendees WHERE id IN ($in)");
    }
    if (!empty($createdTrainings)) {
        $in = implode(',', array_map('intval', $createdTrainings));
        $db->exec("DELETE FROM trainings WHERE id IN ($in)");
    }
    if (!empty($createdReviews)) {
        $in = implode(',', array_map('intval', $createdReviews));
        $db->exec("DELETE FROM performance_reviews WHERE id IN ($in)");
    }
    if (!empty($createdGoals)) {
        $in = implode(',', array_map('intval', $createdGoals));
        $db->exec("DELETE FROM performance_goals WHERE id IN ($in)");
    }
    if (!empty($createdCycles)) {
        $in = implode(',', array_map('intval', $createdCycles));
        $db->exec("DELETE FROM performance_cycles WHERE id IN ($in)");
    }
    if (!empty($createdTimesheets)) {
        $in = implode(',', array_map('intval', $createdTimesheets));
        $db->exec("DELETE FROM timesheets WHERE id IN ($in)");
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
    if ($createdProjectId) $db->exec("DELETE FROM projects WHERE id = " . (int)$createdProjectId);
    if ($createdDesigId) $db->exec("DELETE FROM designations WHERE id = " . (int)$createdDesigId);
    if ($createdDeptId) $db->exec("DELETE FROM departments WHERE id = " . (int)$createdDeptId);
}

echo "\nSUMMARY: Passed=$passed, Failed=$failed\n";
exit($failed > 0 ? 1 : 0);
