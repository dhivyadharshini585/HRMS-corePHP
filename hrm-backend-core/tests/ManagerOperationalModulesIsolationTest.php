<?php
declare(strict_types=1);

/**
 * ManagerOperationalModulesIsolationTest.php
 *
 * Stage M3: Manager Hierarchy Isolation across Timesheets, Helpdesk, and Performance Reviews.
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

$port = 18127;
$tmpDir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'hrms_mgr_m3_' . uniqid();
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

$suffix = 'M3_' . time();
$createdUsers = [];
$createdEmps = [];
$createdTimesheets = [];
$createdTickets = [];
$createdCycles = [];
$createdReviews = [];
$createdDeptId = null;
$createdDesigId = null;
$createdProjectId = null;

try {
    $roleIds = [];
    foreach (['Super Admin', 'HR Admin', 'Manager', 'Employee'] as $rName) {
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
        $db->prepare("INSERT INTO departments (name, description, created_at, updated_at) VALUES (?, 'M3', NOW(), NOW())")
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

    // Hierarchy:
    // superAdmin -> hrAdminA -> mgrA1 -> directEmpA
    //                                 -> subMgrA2 -> indirectEmpA
    //            -> mgrB1 -> empB1
    //            -> zeroMgr (linked, no reportees)
    //            -> unlinkedMgr (no employee row)
    $superAdmin   = $mkUser('SA', 'Super Admin', null);
    $hrAdminA     = $mkUser('HRA', 'HR Admin', $superAdmin['eid']);
    $mgrA1        = $mkUser('MGRA', 'Manager', $hrAdminA['eid']);
    $directEmpA   = $mkUser('DIRA', 'Employee', $mgrA1['eid']);
    $subMgrA2     = $mkUser('SMGA', 'Manager', $mgrA1['eid']);
    $indirectEmpA = $mkUser('INDA', 'Employee', $subMgrA2['eid']);

    $mgrB1        = $mkUser('MGRB', 'Manager', null);
    $empB1        = $mkUser('EMPB', 'Employee', $mgrB1['eid']);

    $zeroMgr      = $mkUser('ZMGR', 'Manager', $hrAdminA['eid']);
    $unlinkedMgr  = $mkUser('UMGR', 'Manager', null, false);

    $today = date('Y-m-d');

    // =========================================================================
    // 1. TIMESHEETS ISOLATION & APPROVAL BOUNDARIES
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

    $tsSelf     = $mkTs($mgrA1['eid'], 'Submitted');
    $tsDirA     = $mkTs($directEmpA['eid'], 'Submitted');
    $tsDirARej  = $mkTs($directEmpA['eid'], 'Submitted');
    $tsIndA     = $mkTs($indirectEmpA['eid'], 'Submitted');
    $tsEmpB     = $mkTs($empB1['eid'], 'Submitted');
    $tsIndDraft = $mkTs($indirectEmpA['eid'], 'Draft');

    $resTsList = apiReq('GET', '/api/timesheets', $mgrA1['token']);
    $tsIds = array_map(fn($r) => (int)$r['id'], $resTsList['body']['data'] ?? []);
    assertTrue(
        $resTsList['status'] === 200
        && !in_array($tsSelf, $tsIds, true)
        && in_array($tsDirA, $tsIds, true)
        && in_array($tsIndA, $tsIds, true)
        && !in_array($tsEmpB, $tsIds, true),
        '1a. Manager Team GET /api/timesheets sees direct and indirect reportees only (excludes self and B)'
    );

    $resTsMine = apiReq('GET', '/api/timesheets?scope=mine', $mgrA1['token']);
    $tsMineIds = array_map(fn($r) => (int)$r['id'], $resTsMine['body']['data'] ?? []);
    assertTrue(
        $resTsMine['status'] === 200
        && in_array($tsSelf, $tsMineIds, true)
        && !in_array($tsDirA, $tsMineIds, true)
        && !in_array($tsIndA, $tsMineIds, true)
        && !in_array($tsEmpB, $tsMineIds, true),
        '1a-mine. Manager My GET /api/timesheets?scope=mine sees own timesheets only'
    );

    assertTrue(
        apiReq('GET', "/api/timesheets?employee_id={$empB1['eid']}", $mgrA1['token'])['status'] === 403,
        '1b. Manager ?employee_id=out-of-hierarchy returns 403'
    );

    $resTsUnl  = apiReq('GET', '/api/timesheets', $unlinkedMgr['token']);
    $resTsZero = apiReq('GET', '/api/timesheets', $zeroMgr['token']);
    assertTrue(
        $resTsUnl['status'] === 200 && empty($resTsUnl['body']['data'])
        && $resTsZero['status'] === 200 && empty($resTsZero['body']['data']),
        '1c. Unlinked and zero-reportee Manager GET /api/timesheets fail closed'
    );

    // Approval/rejection: direct reportee allowed; indirect, self, and out-of-hierarchy blocked (403)
    assertTrue(
        apiReq('POST', "/api/timesheets/$tsDirA/approve", $mgrA1['token'])['status'] === 200
        && apiReq('POST', "/api/timesheets/$tsDirARej/reject", $mgrA1['token'])['status'] === 200,
        '1d. Manager approves and rejects direct reportee timesheets (200)'
    );

    assertTrue(
        apiReq('POST', "/api/timesheets/$tsIndA/approve", $mgrA1['token'])['status'] === 403
        && apiReq('POST', "/api/timesheets/$tsIndA/reject", $mgrA1['token'])['status'] === 403,
        '1e. Manager blocked from approving/rejecting indirect reportee timesheets (403)'
    );

    assertTrue(
        apiReq('POST', "/api/timesheets/$tsSelf/approve", $mgrA1['token'])['status'] === 403
        && apiReq('POST', "/api/timesheets/$tsSelf/reject", $mgrA1['token'])['status'] === 403
        && apiReq('POST', "/api/timesheets/$tsEmpB/approve", $mgrA1['token'])['status'] === 403,
        '1f. Manager blocked from self and out-of-hierarchy timesheet approval/rejection (403)'
    );

    // Create/submit/delete others' timesheets remain blocked
    $resCreateOther = apiReq('POST', '/api/timesheets', $mgrA1['token'], [
        'employee_id' => $directEmpA['eid'], 'project_id' => $projectId, 'date' => $today, 'hours' => 4,
    ]);
    if (!empty($resCreateOther['body']['id'])) $createdTimesheets[] = (int)$resCreateOther['body']['id'];
    assertTrue(
        (int)($resCreateOther['body']['employee_id'] ?? 0) === $mgrA1['eid']
        && apiReq('POST', "/api/timesheets/$tsIndDraft/submit", $mgrA1['token'])['status'] === 403
        && apiReq('DELETE', "/api/timesheets/$tsIndDraft", $mgrA1['token'])['status'] === 403,
        '1g. Manager cannot create, submit, or delete other employees timesheets'
    );

    // =========================================================================
    // 2. HELPDESK ISOLATION (SELF + DIRECT + INDIRECT + ASSIGNED)
    // =========================================================================
    $mkTkt = function (int $empId, ?int $assignedToUid = null) use ($db, $suffix, &$createdTickets): int {
        $db->prepare("
            INSERT INTO support_tickets (ticket_number, employee_id, assigned_to, problem, category, priority, status, created_at, updated_at)
            VALUES (?, ?, ?, 'M3 ticket', 'IT Support', 'Medium', 'Open', NOW(), NOW())
        ")->execute(["TKT-$suffix-" . count($createdTickets), $empId, $assignedToUid]);
        $tid = (int)$db->lastInsertId();
        $createdTickets[] = $tid;
        return $tid;
    };

    $tktSelf     = $mkTkt($mgrA1['eid']);
    $tktDirA     = $mkTkt($directEmpA['eid']);
    $tktIndA     = $mkTkt($indirectEmpA['eid']);
    $tktAssigned = $mkTkt($empB1['eid'], $mgrA1['uid']);
    $tktOutB     = $mkTkt($empB1['eid']);

    $resTkts = apiReq('GET', '/api/support-tickets', $mgrA1['token']);
    $tktIds = array_map(fn($r) => (int)$r['id'], $resTkts['body']['data'] ?? []);
    assertTrue(
        $resTkts['status'] === 200
        && in_array($tktSelf, $tktIds, true)
        && in_array($tktDirA, $tktIds, true)
        && in_array($tktIndA, $tktIds, true)
        && in_array($tktAssigned, $tktIds, true)
        && !in_array($tktOutB, $tktIds, true),
        '2a. Manager Helpdesk sees own, direct, indirect, and assigned tickets (excludes other Manager unassigned ticket)'
    );

    assertTrue(
        apiReq('PATCH', "/api/support-tickets/$tktIndA/status", $mgrA1['token'], ['status' => 'In Progress'])['status'] === 200
        && apiReq('PATCH', "/api/support-tickets/$tktAssigned/status", $mgrA1['token'], ['status' => 'In Progress'])['status'] === 200
        && apiReq('PATCH', "/api/support-tickets/$tktOutB/status", $mgrA1['token'], ['status' => 'In Progress'])['status'] === 403,
        '2b. Manager updates indirect reportee and assigned tickets (200), blocked on cross-Manager unassigned ticket (403)'
    );

    assertTrue(
        apiReq('POST', '/api/support-tickets', $mgrA1['token'], [
            'employee_id' => $directEmpA['eid'], 'problem' => 'Cross', 'category' => 'IT Support', 'priority' => 'Low',
        ])['status'] === 403,
        '2c. Manager blocked from creating support ticket for another employee (403)'
    );

    $resTktsUnl = apiReq('GET', '/api/support-tickets', $unlinkedMgr['token']);
    assertTrue(
        $resTktsUnl['status'] === 200 && empty($resTktsUnl['body']['data']),
        '2d. Unlinked Manager Helpdesk returns empty ticket list'
    );

    $mgrA1Fn = (string)$db->query("SELECT first_name FROM employees WHERE id = {$mgrA1['eid']}")->fetchColumn();
    $assignedMatch = null;
    foreach ($resTkts['body']['data'] ?? [] as $row) {
        if ((int)($row['id'] ?? 0) === $tktAssigned) {
            $assignedMatch = $row;
            break;
        }
    }
    assertTrue(
        $assignedMatch !== null
        && ($assignedMatch['assigned_agent']['first_name'] ?? '') === $mgrA1Fn,
        '2e. Helpdesk assigned_agent joins via employees.user_id (matches assignee name even when users.id != employees.id)',
        $assignedMatch
    );

    // =========================================================================
    // 3. PERFORMANCE REVIEW IDOR FIX
    // =========================================================================
    $resCyc = apiReq('POST', '/api/performance-cycles', $superAdmin['token'], [
        'name' => "Cycle $suffix", 'start_date' => $today, 'end_date' => $today, 'status' => 'Active',
    ]);
    $cycleId = (int)($resCyc['body']['id'] ?? 0);
    if ($cycleId > 0) $createdCycles[] = $cycleId;

    $resIdor = apiReq('POST', '/api/performance-reviews', $mgrA1['token'], [
        'cycle_id' => $cycleId, 'employee_id' => $empB1['eid'], 'reviewer_id' => $mgrA1['eid'],
        'rating_technical_skills' => 4, 'status' => 'submitted',
    ]);
    assertTrue(
        $resIdor['status'] === 403,
        '3a. Manager blocked from creating out-of-hierarchy performance review even with reviewer_id = self (403)',
        $resIdor
    );

    $resRevInd = apiReq('POST', '/api/performance-reviews', $mgrA1['token'], [
        'cycle_id' => $cycleId, 'employee_id' => $indirectEmpA['eid'], 'reviewer_id' => $mgrA1['eid'],
        'rating_technical_skills' => 4, 'status' => 'submitted',
    ]);
    if (!empty($resRevInd['body']['id'])) $createdReviews[] = (int)$resRevInd['body']['id'];
    assertTrue(
        $resRevInd['status'] === 200 && !empty($resRevInd['body']['id']),
        '3b. Manager creates performance review for indirect reportee (200)'
    );

    // Legitimately assigned review (created by Super Admin for empB1 with reviewer_id = mgrA1)
    $resRevAsg = apiReq('POST', '/api/performance-reviews', $superAdmin['token'], [
        'cycle_id' => $cycleId, 'employee_id' => $empB1['eid'], 'reviewer_id' => $mgrA1['eid'],
        'rating_technical_skills' => 3, 'status' => 'draft',
    ]);
    $revAsgId = (int)($resRevAsg['body']['id'] ?? 0);
    if ($revAsgId > 0) $createdReviews[] = $revAsgId;

    $resGetAsg = apiReq('GET', "/api/performance-reviews/$revAsgId", $mgrA1['token']);
    $resPutAsg = apiReq('PUT', "/api/performance-reviews/$revAsgId", $mgrA1['token'], ['comments' => 'Assigned reviewer feedback']);
    assertTrue(
        $resGetAsg['status'] === 200 && $resPutAsg['status'] === 200,
        '3c. Legitimately assigned-reviewer GET and PUT remain valid for Manager (200)'
    );

    $revIndId = (int)($resRevInd['body']['id'] ?? 0);
    $resMgrPostBadRev = apiReq('POST', '/api/performance-reviews', $mgrA1['token'], [
        'cycle_id' => $cycleId, 'employee_id' => $indirectEmpA['eid'], 'reviewer_id' => $mgrB1['eid'],
        'rating_technical_skills' => 4, 'status' => 'submitted',
    ]);
    $resMgrPutBadRev = apiReq('PUT', "/api/performance-reviews/$revIndId", $mgrA1['token'], [
        'reviewer_id' => $mgrB1['eid'],
    ]);
    $resMgrPutSameRev = apiReq('PUT', "/api/performance-reviews/$revAsgId", $mgrA1['token'], [
        'reviewer_id' => $mgrA1['eid'], 'comments' => 'Same reviewer preserved',
    ]);
    $resHraPostBadRev = apiReq('POST', '/api/performance-reviews', $hrAdminA['token'], [
        'cycle_id' => $cycleId, 'employee_id' => $indirectEmpA['eid'], 'reviewer_id' => $mgrB1['eid'],
        'rating_technical_skills' => 4, 'status' => 'draft',
    ]);
    $resHraPostOkRev = apiReq('POST', '/api/performance-reviews', $hrAdminA['token'], [
        'cycle_id' => $cycleId, 'employee_id' => $indirectEmpA['eid'], 'reviewer_id' => $mgrA1['eid'],
        'rating_technical_skills' => 4, 'status' => 'draft',
    ]);
    $hraRevId = (int)($resHraPostOkRev['body']['id'] ?? 0);
    if ($hraRevId > 0) $createdReviews[] = $hraRevId;
    $resHraPutBadRev = apiReq('PUT', "/api/performance-reviews/$hraRevId", $hrAdminA['token'], [
        'reviewer_id' => $mgrB1['eid'],
    ]);
    assertTrue(
        $resMgrPostBadRev['status'] === 403
        && $resMgrPutBadRev['status'] === 403
        && $resMgrPutSameRev['status'] === 200
        && $resHraPostBadRev['status'] === 403
        && $resHraPostOkRev['status'] === 200
        && $resHraPutBadRev['status'] === 403,
        '3d. Out-of-hierarchy reviewer_id rejected (403) on POST/PUT for Manager & HR Admin; valid & unchanged reviewer_id preserved (200)',
        $resHraPutBadRev
    );
} finally {
    proc_terminate($serverProc);
    @unlink($routerScript);
    @rmdir($tmpDir);

    if (!empty($createdReviews)) {
        $in = implode(',', array_map('intval', $createdReviews));
        $db->exec("DELETE FROM performance_reviews WHERE id IN ($in)");
    }
    if (!empty($createdCycles)) {
        $in = implode(',', array_map('intval', $createdCycles));
        $db->exec("DELETE FROM performance_cycles WHERE id IN ($in)");
    }
    if (!empty($createdTickets)) {
        $in = implode(',', array_map('intval', $createdTickets));
        $db->exec("DELETE FROM support_tickets WHERE id IN ($in)");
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
