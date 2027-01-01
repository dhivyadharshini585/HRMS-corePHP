<?php
declare(strict_types=1);

/**
 * HrExecutiveLeaveTeamAndAiIsolationTest.php
 *
 * Stage 11C: HR Executive Hierarchy Isolation (Leave Balances/Reports, Team Member Requests, AI Assistant).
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
require_once "$backendDir/routes_organization.php";
require_once "$backendDir/routes_notifications.php";

// Load shared helpers from index.php safely without dispatching Router
// Instead, test HTTP routes via isolated built-in PHP server and test buildRoleScopedAssistantContext directly.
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

$port = 18123;
$tmpDir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'hrms_hre_s11c_' . uniqid();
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
require_once $cfg["backendDir"] . "/core/Router.php";
if (($_SERVER["REQUEST_URI"] ?? "") === "/api/_test_ai_ctx") {
    Router::get("/api/_test_ai_ctx", function() use ($subDb) {
        $u = Auth::user();
        echo json_encode(buildRoleScopedAssistantContext($subDb, $u));
    });
}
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

$suffix = 'S11C_' . time();
$createdUsers = [];
$createdEmps = [];
$createdLeaveReqs = [];
$createdTeamReqs = [];
$createdDeptId = null;
$createdDesigId = null;
$createdLeaveTypeId = null;
$createdDashPermId = null;
$grantedHrAdminDash = false;
$createdShiftIds = [];
$createdExcEmpIds = [];
$createdHolidayIds = [];
$createdRotIds = [];
$createdAttIds = [];

try {
    $roleIds = [];
    foreach (['Super Admin', 'HR Admin', 'HR Executive', 'Manager', 'Employee', 'Finance/Payroll Admin'] as $rName) {
        $stmt = $db->prepare("SELECT id FROM roles WHERE name = ? LIMIT 1");
        $stmt->execute([$rName]);
        $rId = $stmt->fetchColumn();
        if (!$rId) {
            throw new RuntimeException("Required role '$rName' not found in $testDbName");
        }
        $roleIds[$rName] = (int)$rId;
    }

    // Create a dedicated department for clean AI/report assertions
    $db->prepare("INSERT INTO departments (name, description, created_at, updated_at) VALUES (?, 'S11C', NOW(), NOW())")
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
        $db->prepare("INSERT INTO leave_types (name, default_annual_allocation, is_unpaid, is_active, created_at, updated_at) VALUES (?, 12.00, 0, 1, NOW(), NOW())")
            ->execute(["Annual $suffix"]);
        $createdLeaveTypeId = (int)$db->lastInsertId();
        $leaveTypeId = $createdLeaveTypeId;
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
            ")->execute([
                $uid, $empCode, $code, $suffix, $email,
                $createdDeptId, $desigId, $managerEmpId,
            ]);
            $eid = (int)$db->lastInsertId();
            $createdEmps[] = $eid;
        }

        $token = Auth::generateToken($uid);
        return ['uid' => $uid, 'eid' => $eid, 'token' => $token, 'code' => $code];
    };

    // Hierarchy:
    // superAdmin
    //   ├── hrAdminA -> hrExecA -> directEmpA
    //   │                       -> mgrA1 -> indirectEmpA
    //   ├── hrAdminB -> hrExecB -> mgrB1 -> empB1
    //   ├── zeroHrExec (linked, no reportees)
    //   └── unlinkedHrExec (no employee row)
    $superAdmin     = $mkUser('SA', 'Super Admin', null);
    $hrAdminA       = $mkUser('HRA', 'HR Admin', $superAdmin['eid']);
    $hrExecA        = $mkUser('HREA', 'HR Executive', $hrAdminA['eid']);
    $directEmpA     = $mkUser('DIRA', 'Employee', $hrExecA['eid']);
    $mgrA1          = $mkUser('MGRA', 'Manager', $hrExecA['eid']);
    $indMgrA        = $mkUser('IMGA', 'Manager', $mgrA1['eid']);
    $indirectEmpA   = $mkUser('INDA', 'Employee', $mgrA1['eid']);

    $hrAdminB       = $mkUser('HRB', 'HR Admin', $superAdmin['eid']);
    $hrExecB        = $mkUser('HREB', 'HR Executive', $hrAdminB['eid']);
    $mgrB1          = $mkUser('MGRB', 'Manager', $hrExecB['eid']);
    $empB1          = $mkUser('EMPB', 'Employee', $mgrB1['eid']);

    $zeroHrExec     = $mkUser('ZHRE', 'HR Executive', $hrAdminA['eid']);
    $unlinkedHrExec = $mkUser('UHRE', 'HR Executive', null, false);

    // Seed leave balances for current year
    $year = (int)date('Y');
    $mkBal = function (int $empId, float $alloc, float $used) use ($db, $leaveTypeId, $year): void {
        $rem = $alloc - $used;
        $db->prepare("
            INSERT INTO leave_balances (employee_id, leave_type_id, year, allocated_days, used_days, remaining_days, created_at, updated_at)
            VALUES (?, ?, ?, ?, ?, ?, NOW(), NOW())
        ")->execute([$empId, $leaveTypeId, $year, $alloc, $used, $rem]);
    };
    $mkBal($hrExecA['eid'], 12, 1);
    $mkBal($directEmpA['eid'], 12, 2);
    $mkBal($indirectEmpA['eid'], 12, 3);
    $mkBal($empB1['eid'], 12, 4);

    // =========================================================================
    // PART 1: LEAVE BALANCES & LEAVE REPORTS / EXPORTS
    // =========================================================================

    $resBalSelf = apiReq('GET', "/api/leave-balances?year=$year", $hrExecA['token']);
    $resBalDir  = apiReq('GET', "/api/leave-balances?year=$year&employee_id={$directEmpA['eid']}", $hrExecA['token']);
    $resBalInd  = apiReq('GET', "/api/leave-balances?year=$year&employee_id={$indirectEmpA['eid']}", $hrExecA['token']);
    $resBalOut  = apiReq('GET', "/api/leave-balances?year=$year&employee_id={$empB1['eid']}", $hrExecA['token']);
    $resBalUnl  = apiReq('GET', "/api/leave-balances?year=$year&employee_id={$directEmpA['eid']}", $unlinkedHrExec['token']);
    $resBalUnlSelf = apiReq('GET', "/api/leave-balances?year=$year", $unlinkedHrExec['token']);

    assertTrue(
        $resBalSelf['status'] === 200 && count($resBalSelf['body']['data'] ?? []) >= 1
        && $resBalDir['status'] === 200 && (float)($resBalDir['body']['data'][0]['used_days'] ?? -1) === 2.0
        && $resBalInd['status'] === 200 && (float)($resBalInd['body']['data'][0]['used_days'] ?? -1) === 3.0,
        '1a. HR Exec A views own, direct reportee, and indirect reportee leave balances (200)'
    );
    assertTrue(
        $resBalOut['status'] === 403 && $resBalUnl['status'] === 403
        && $resBalUnlSelf['status'] === 200 && empty($resBalUnlSelf['body']['data']),
        '1b. Outside employee balance (403) and unlinked HR Exec fail closed'
    );

    // Seed leave requests for report + dynamic approval chain tests (same calendar year as seeded balance)
    $leaveDate = date('Y-m-d');
    $resLrInd = apiReq('POST', '/api/leave-requests', $indirectEmpA['token'], [
        'leave_type_id' => $leaveTypeId,
        'from_date'     => $leaveDate,
        'to_date'       => $leaveDate,
        'reason'        => "S11C dynamic chain $suffix",
    ]);
    $lrIndId = (int)($resLrInd['body']['id'] ?? 0);
    if ($lrIndId > 0) $createdLeaveReqs[] = $lrIndId;

    $resLrB = apiReq('POST', '/api/leave-requests', $empB1['token'], [
        'leave_type_id' => $leaveTypeId,
        'from_date'     => $leaveDate,
        'to_date'       => $leaveDate,
        'reason'        => "S11C B hierarchy $suffix",
    ]);
    $lrBId = (int)($resLrB['body']['id'] ?? 0);
    if ($lrBId > 0) $createdLeaveReqs[] = $lrBId;

    $resLrHre = apiReq('POST', '/api/leave-requests', $hrExecA['token'], [
        'leave_type_id' => $leaveTypeId,
        'from_date'     => $leaveDate,
        'to_date'       => $leaveDate,
        'reason'        => "S11C self leave $suffix",
    ]);
    $lrHreId = (int)($resLrHre['body']['id'] ?? 0);
    if ($lrHreId > 0) $createdLeaveReqs[] = $lrHreId;

    // 2. Dynamic Leave Approval Chain preserved: indirectEmpA -> mgrA1 -> hrExecA -> hrAdminA
    $resSkipMgr = apiReq('POST', "/api/leave-requests/$lrIndId/manager-approve", $hrExecA['token'], ['remarks' => 'Skip']);
    assertTrue($resSkipMgr['status'] === 403, '2a. HR Exec A cannot bypass intermediate Manager on leave request (403)', $resSkipMgr);

    $resMgrFwd = apiReq('POST', "/api/leave-requests/$lrIndId/manager-approve", $mgrA1['token'], ['remarks' => 'Mgr ok']);
    $resHreFwd = apiReq('POST', "/api/leave-requests/$lrIndId/manager-approve", $hrExecA['token'], ['remarks' => 'HRE ok']);
    $rowAfterHre = $db->query("SELECT status, manager_id FROM leave_requests WHERE id = $lrIndId")->fetch();
    assertTrue(
        $resMgrFwd['status'] === 200
        && $resHreFwd['status'] === 200
        && $rowAfterHre['status'] === 'Manager Approved'
        && (int)$rowAfterHre['manager_id'] === $hrAdminA['eid'],
        '2b. Intermediate HR Exec A approval forwards to HR Admin A (Manager Approved)'
    );

    $resHreFinalBlock = apiReq('POST', "/api/leave-requests/$lrIndId/hr-approve", $hrExecA['token'], ['remarks' => 'Final attempt']);
    $resHraFinal = apiReq('POST', "/api/leave-requests/$lrIndId/hr-approve", $hrAdminA['token'], ['remarks' => 'HRA final']);
    assertTrue(
        $resHreFinalBlock['status'] === 403 && $resHraFinal['status'] === 200,
        '2c. HR Exec A blocked from hr-approve (403); HR Admin A finalizes (200)'
    );

    // 3. Leave Reports & CSV Export isolation
    $resLRepA = apiReq('GET', "/api/reports/leave?department_id=$createdDeptId", $hrExecA['token']);
    $repCodes = array_column(array_column($resLRepA['body']['data'] ?? [], 'employee'), 'employee_code');
    assertTrue(
        $resLRepA['status'] === 200
        && (int)($resLRepA['body']['summary']['total_requests'] ?? -1) === 1
        && count($repCodes) === 1,
        '3a. HR Exec A /api/reports/leave returns only reportee leave requests (excludes self & B hierarchy)',
        $resLRepA
    );

    $resLRepOut = apiReq('GET', "/api/reports/leave?employee_id={$empB1['eid']}", $hrExecA['token']);
    $resLExpOut = apiReq('GET', "/api/reports/leave/export?employee_id={$empB1['eid']}", $hrExecA['token']);
    assertTrue(
        $resLRepOut['status'] === 403 && $resLExpOut['status'] === 403,
        '3b. HR Exec A leave report and CSV export return 403 for out-of-hierarchy employee_id'
    );

    $resLExpA = apiReq('GET', "/api/reports/leave/export?department_id=$createdDeptId", $hrExecA['token']);
    $lExpLines = array_values(array_filter(explode("\n", trim((string)$resLExpA['raw']))));
    assertTrue(
        $resLExpA['status'] === 200 && count($lExpLines) === 2, // header + 1 reportee
        '3c. HR Exec A /api/reports/leave/export CSV contains only header + reportee row'
    );

    $resLRepZero = apiReq('GET', "/api/reports/leave?department_id=$createdDeptId", $zeroHrExec['token']);
    $resLExpUnl  = apiReq('GET', "/api/reports/leave/export?department_id=$createdDeptId", $unlinkedHrExec['token']);
    $lExpUnlLines = array_values(array_filter(explode("\n", trim((string)$resLExpUnl['raw']))));
    assertTrue(
        $resLRepZero['status'] === 200 && (int)($resLRepZero['body']['summary']['total_requests'] ?? -1) === 0
        && $resLExpUnl['status'] === 200 && count($lExpUnlLines) === 1,
        '3d. Zero-reportee & unlinked HR Exec leave report & CSV export fail closed'
    );

    // =========================================================================
    // PART 2: TEAM MEMBER REQUESTS & RESUBMISSION NOTIFICATIONS
    // =========================================================================

    $trPayload = function (string $title) use ($createdDeptId, $desigId, $suffix): array {
        return [
            'role_title'             => $title,
            'department_id'          => $createdDeptId,
            'designation_id'         => $desigId,
            'headcount_requested'    => 1,
            'employment_type'        => 'Full-time',
            'priority'               => 'Medium',
            'business_justification' => "Stage 11C test: $title $suffix",
        ];
    };

    $notifIdsBeforeSubmit = array_flip($db->query("SELECT id FROM notifications")->fetchAll(PDO::FETCH_COLUMN));
    $resTrMgrA = apiReq('POST', '/api/team-requests', $mgrA1['token'], $trPayload("TR MgrA $suffix"));
    $trMgrAId = (int)($resTrMgrA['body']['data']['id'] ?? 0);
    $trMgrACode = (string)($resTrMgrA['body']['data']['request_code'] ?? '');
    if ($trMgrAId > 0) $createdTeamReqs[] = $trMgrAId;

    // Verify initial submission notification reaches reporting-chain HR Exec A ONLY (not HR Exec B or zeroHrExec)
    $stmtInitN = $db->prepare("SELECT id, notifiable_id FROM notifications WHERE type = 'team_request_submitted' AND data LIKE ?");
    $stmtInitN->execute(["%$trMgrACode%"]);
    $initNotifTargets = [];
    foreach ($stmtInitN->fetchAll() as $nr) {
        if (!isset($notifIdsBeforeSubmit[$nr['id']])) {
            $initNotifTargets[] = (int)$nr['notifiable_id'];
        }
    }
    assertTrue(
        in_array($hrExecA['uid'], $initNotifTargets, true)
        && in_array($hrAdminA['uid'], $initNotifTargets, true)
        && in_array($superAdmin['uid'], $initNotifTargets, true)
        && !in_array($hrExecB['uid'], $initNotifTargets, true)
        && !in_array($zeroHrExec['uid'], $initNotifTargets, true)
        && !in_array($hrAdminB['uid'], $initNotifTargets, true),
        '4a0. Initial POST /api/team-requests notification reaches reporting-chain HR Exec A, HR Admin A, Super Admin ONLY'
    );

    $resTrIndMgrA = apiReq('POST', '/api/team-requests', $indMgrA['token'], $trPayload("TR IndMgrA $suffix"));
    $trIndMgrAId = (int)($resTrIndMgrA['body']['data']['id'] ?? 0);
    if ($trIndMgrAId > 0) $createdTeamReqs[] = $trIndMgrAId;

    $resTrMgrB = apiReq('POST', '/api/team-requests', $mgrB1['token'], $trPayload("TR MgrB $suffix"));
    $trMgrBId = (int)($resTrMgrB['body']['data']['id'] ?? 0);
    if ($trMgrBId > 0) $createdTeamReqs[] = $trMgrBId;

    // Seed an own team request for HR Exec A + one for HR Exec B to test own + reportee visibility
    $db->prepare("
        INSERT INTO team_member_requests (
            request_code, manager_employee_id, department_id, designation_id,
            openings_count, employment_type, business_justification,
            status, created_at, updated_at
        ) VALUES (?, ?, ?, ?, 1, 'Full-time', 'Own HRE A test', 'Pending', NOW(), NOW())
    ")->execute(["TMR-HREA-$suffix", $hrExecA['eid'], $createdDeptId, $desigId]);
    $trOwnHreAId = (int)$db->lastInsertId();
    if ($trOwnHreAId > 0) $createdTeamReqs[] = $trOwnHreAId;

    $db->prepare("
        INSERT INTO team_member_requests (
            request_code, manager_employee_id, department_id, designation_id,
            openings_count, employment_type, business_justification,
            status, created_at, updated_at
        ) VALUES (?, ?, ?, ?, 1, 'Full-time', 'Own HRE B test', 'Pending', NOW(), NOW())
    ")->execute(["TMR-HREB-$suffix", $hrExecB['eid'], $createdDeptId, $desigId]);
    $trOwnHreBId = (int)$db->lastInsertId();
    if ($trOwnHreBId > 0) $createdTeamReqs[] = $trOwnHreBId;

    // 4. List & detail scoping (HR Executive sees own + direct/indirect reportee requests; excludes other HRE hierarchies)
    $resTrListA = apiReq('GET', '/api/team-requests?limit=100', $hrExecA['token']);
    $trListAIds = array_map(fn($r) => (int)$r['id'], $resTrListA['body']['data'] ?? []);
    assertTrue(
        $resTrListA['status'] === 200
        && in_array($trOwnHreAId, $trListAIds, true)
        && in_array($trMgrAId, $trListAIds, true)
        && in_array($trIndMgrAId, $trListAIds, true)
        && !in_array($trMgrBId, $trListAIds, true)
        && !in_array($trOwnHreBId, $trListAIds, true),
        '4a. HR Exec A GET /api/team-requests returns own, direct, and indirect reportee requests (excludes MgrB and HRE B)',
        $resTrListA
    );

    $resTrListUnl = apiReq('GET', '/api/team-requests?limit=100', $unlinkedHrExec['token']);
    assertTrue(
        $resTrListUnl['status'] === 200 && empty($resTrListUnl['body']['data']),
        '4b. Unlinked HR Exec GET /api/team-requests fails closed (empty)'
    );

    $resTrDetOwn  = apiReq('GET', "/api/team-requests/$trOwnHreAId", $hrExecA['token']);
    $resTrDetDir  = apiReq('GET', "/api/team-requests/$trMgrAId", $hrExecA['token']);
    $resTrDetInd  = apiReq('GET', "/api/team-requests/$trIndMgrAId", $hrExecA['token']);
    $resTrDetOutM = apiReq('GET', "/api/team-requests/$trMgrBId", $hrExecA['token']);
    $resTrDetOutB = apiReq('GET', "/api/team-requests/$trOwnHreBId", $hrExecA['token']);
    assertTrue(
        $resTrDetOwn['status'] === 200
        && $resTrDetDir['status'] === 200
        && $resTrDetInd['status'] === 200
        && $resTrDetOutM['status'] === 403
        && $resTrDetOutB['status'] === 403,
        '4c. HR Exec A GET /api/team-requests/{id} allowed for own/direct/indirect (200), blocked (403) outside hierarchy'
    );

    $resHreApprove = apiReq('PUT', "/api/team-requests/$trMgrAId/approve", $hrExecA['token'], ['remarks' => 'Attempt']);
    $resHreReject  = apiReq('PUT', "/api/team-requests/$trMgrAId/reject", $hrExecA['token'], ['remarks' => 'Attempt reject']);
    assertTrue(
        $resHreApprove['status'] === 403 && $resHreReject['status'] === 403,
        '4d. HR Exec A remains blocked from approve and reject (403)'
    );

    // 5. Request-info authorization & Resubmission notifications
    $resRiOut = apiReq('PUT', "/api/team-requests/$trMgrBId/request-info", $hrExecA['token'], ['clarification_notes' => 'Cross info']);
    $resRiIn  = apiReq('PUT', "/api/team-requests/$trMgrAId/request-info", $hrExecA['token'], ['clarification_notes' => 'Need details']);
    assertTrue(
        $resRiOut['status'] === 403 && $resRiIn['status'] === 200,
        '5a. HR Exec A request-info blocked outside hierarchy (403) and allowed within hierarchy (200)'
    );

    $notifIdsBeforeResub = array_flip($db->query("SELECT id FROM notifications")->fetchAll(PDO::FETCH_COLUMN));
    $resResub = apiReq('PUT', "/api/team-requests/$trMgrAId/resubmit", $mgrA1['token'], ['clarification_response' => 'Details added']);
    assertTrue($resResub['status'] === 200, '5b. Mgr A1 resubmits clarification (200)', $resResub);

    $stmtN = $db->prepare("SELECT id, notifiable_id FROM notifications WHERE type = 'team_request_resubmitted' AND data LIKE ?");
    $stmtN->execute(["%$trMgrACode%"]);
    $newNotifTargets = [];
    foreach ($stmtN->fetchAll() as $nr) {
        if (!isset($notifIdsBeforeResub[$nr['id']])) {
            $newNotifTargets[] = (int)$nr['notifiable_id'];
        }
    }
    assertTrue(
        in_array($hrExecA['uid'], $newNotifTargets, true)
        && in_array($hrAdminA['uid'], $newNotifTargets, true)
        && in_array($superAdmin['uid'], $newNotifTargets, true)
        && !in_array($hrExecB['uid'], $newNotifTargets, true)
        && !in_array($zeroHrExec['uid'], $newNotifTargets, true)
        && !in_array($hrAdminB['uid'], $newNotifTargets, true),
        '5c. Resubmission notification reaches reporting-chain HR Exec A, HR Admin A, Super Admin ONLY (excludes HR Exec B, zeroHrExec, HR Admin B)'
    );

    // =========================================================================
    // PART 3: HR AI ASSISTANT CONTEXT (NO EXTERNAL GROQ CALL)
    // =========================================================================
    require_once "$backendDir/routes_candidates_ai.php";
    // Define the shared helpers in this CLI process if not already defined
    if (!function_exists('resolveRoleHierarchyScope')) {
        function resolveRoleHierarchyScope(PDO $db, array $caller, string $targetRole, array $bypassRoles): ?array {
            $roles = $caller['roles'] ?? [];
            if (!empty($caller['role']) && !in_array($caller['role'], $roles, true)) { $roles[] = $caller['role']; }
            if (!empty(array_intersect($roles, $bypassRoles)) || !in_array($targetRole, $roles, true)) { return null; }
            $callerEmpId = !empty($caller['employee_id']) ? (int)$caller['employee_id'] : 0;
            $teamIds = ($callerEmpId > 0 && function_exists('getEmployeeDescendantIds'))
                ? array_values(array_filter(array_unique(array_map('intval', getEmployeeDescendantIds($db, $callerEmpId))), fn($id) => $id !== $callerEmpId))
                : [];
            return ['is_scoped' => true, 'caller_emp_id' => $callerEmpId, 'team_ids' => $teamIds];
        }
    }
    if (!function_exists('resolveHrExecutiveHierarchyScope')) {
        function resolveHrExecutiveHierarchyScope(PDO $db, array $caller): ?array {
            $scope = resolveRoleHierarchyScope($db, $caller, 'HR Executive', ['Super Admin', 'HR Admin']);
            return $scope ? ['is_hr_executive' => true, 'caller_emp_id' => $scope['caller_emp_id'], 'team_ids' => $scope['team_ids']] : null;
        }
    }

    $ctxHreA = buildRoleScopedAssistantContext($db, [
        'user_id' => $hrExecA['uid'], 'employee_id' => $hrExecA['eid'], 'role' => 'HR Executive', 'roles' => ['HR Executive'],
    ]);
    $ctxZero = buildRoleScopedAssistantContext($db, [
        'user_id' => $zeroHrExec['uid'], 'employee_id' => $zeroHrExec['eid'], 'role' => 'HR Executive', 'roles' => ['HR Executive'],
    ]);
    $ctxUnl = buildRoleScopedAssistantContext($db, [
        'user_id' => $unlinkedHrExec['uid'], 'employee_id' => null, 'role' => 'HR Executive', 'roles' => ['HR Executive'],
    ]);

    assertTrue(
        in_array('hr_executive_scoped', $ctxHreA['access_scope'] ?? [], true)
        && isset($ctxHreA['my_today_attendance'])
        && isset($ctxHreA['my_leave_balances'])
        && isset($ctxHreA['my_leave_requests_summary'])
        && !empty($ctxHreA['hierarchy_scope_note'])
        && !isset($ctxHreA['organization_leave_summary'])
        && (int)($ctxHreA['employees_summary']['total_active_roster'] ?? -1) === 4
        && (int)($ctxHreA['employees_summary']['total_employees'] ?? -1) === 4
        && (int)($ctxHreA['employees_summary']['direct_reportees_count'] ?? -1) === 2
        && (int)($ctxHreA['employees_summary']['indirect_reportees_count'] ?? -1) === 2
        && isset($ctxHreA['hierarchy_leave_summary'])
        && isset($ctxHreA['recruitment_summary'])
        && isset($ctxHreA['restricted_modules']['organization_wide_attendance_and_dashboard']),
        '6a. AI context for HR Exec A contains reportee-only summaries (4 total: 2 direct, 2 indirect) + self-service, no org leave summary'
    );

    assertTrue(
        (int)($ctxZero['employees_summary']['total_active_roster'] ?? -1) === 0
        && (int)($ctxZero['employees_summary']['total_employees'] ?? -1) === 0
        && (int)($ctxZero['employees_summary']['direct_reportees_count'] ?? -1) === 0
        && (int)($ctxZero['employees_summary']['indirect_reportees_count'] ?? -1) === 0
        && (int)($ctxUnl['employees_summary']['total_active_roster'] ?? -1) === 0
        && (int)($ctxZero['hierarchy_attendance_today']['absent_today'] ?? -1) === 0
        && (int)($ctxUnl['hierarchy_attendance_today']['absent_today'] ?? -1) === 0
        && (int)($ctxZero['hierarchy_leave_summary']['approved_on_leave_today'] ?? -1) === 0
        && (int)($ctxUnl['hierarchy_leave_summary']['approved_on_leave_today'] ?? -1) === 0,
        '6b. Zero-reportee & unlinked HR Exec AI context returns zeroed hierarchy summaries'
    );

    // 6c. New Joinees Today & Last 30 Days AI Context (Super Admin, HR Admin, HR Exec, Manager/Employee/Payroll)
    if (!function_exists('resolveHrAdminHierarchyScope')) {
        function resolveHrAdminHierarchyScope(PDO $db, array $caller): ?array {
            $scope = resolveRoleHierarchyScope($db, $caller, 'HR Admin', ['Super Admin']);
            return $scope ? ['is_hr_admin' => true, 'caller_emp_id' => $scope['caller_emp_id'], 'team_ids' => $scope['team_ids']] : null;
        }
    }

    $todayStr = date('Y-m-d');
    $yesterdayStr = date('Y-m-d', strtotime('-1 day', strtotime($todayStr)));
    $tomorrowStr = date('Y-m-d', strtotime('+1 day', strtotime($todayStr)));
    $day30Str = date('Y-m-d', strtotime('-30 days', strtotime($todayStr)));
    $day31Str = date('Y-m-d', strtotime('-31 days', strtotime($todayStr)));

    $baselineTodayCount = (int)$db->query("SELECT COUNT(*) FROM employees WHERE deleted_at IS NULL AND date_of_joining = " . $db->quote($todayStr))->fetchColumn();
    $baseline30Count = (int)$db->query("SELECT COUNT(*) FROM employees WHERE deleted_at IS NULL AND date_of_joining BETWEEN " . $db->quote($day30Str) . " AND " . $db->quote($todayStr))->fetchColumn();

    $ctxSaZeroCheck = buildRoleScopedAssistantContext($db, [
        'user_id' => $superAdmin['uid'], 'employee_id' => $superAdmin['eid'], 'role' => 'Super Admin', 'roles' => ['Super Admin'],
    ]);
    assertTrue(
        is_int($ctxSaZeroCheck['employees_summary']['new_joinees_today'] ?? null)
        && $ctxSaZeroCheck['employees_summary']['new_joinees_today'] === $baselineTodayCount
        && is_int($ctxSaZeroCheck['employees_summary']['new_joinees_last_30_days'] ?? null)
        && $ctxSaZeroCheck['employees_summary']['new_joinees_last_30_days'] === $baseline30Count,
        '6c0. Super Admin AI context returns exact integer baseline new_joinees_today & new_joinees_last_30_days (0 when none)'
    );

    // Ensure dashboard.view permission exists for HR Admin test
    $dashPermId = (int)$db->query("SELECT id FROM permissions WHERE name = 'dashboard.view' LIMIT 1")->fetchColumn();
    if ($dashPermId <= 0) {
        $db->prepare("INSERT INTO permissions (name, guard_name, created_at, updated_at) VALUES ('dashboard.view', 'web', NOW(), NOW())")->execute();
        $dashPermId = (int)$db->lastInsertId();
        $createdDashPermId = $dashPermId;
    }
    $hasHraDash = $db->prepare("SELECT 1 FROM role_has_permissions WHERE permission_id = ? AND role_id = ? LIMIT 1");
    $hasHraDash->execute([$dashPermId, $roleIds['HR Admin']]);
    if (!$hasHraDash->fetchColumn()) {
        $db->prepare("INSERT INTO role_has_permissions (permission_id, role_id) VALUES (?, ?)")->execute([$dashPermId, $roleIds['HR Admin']]);
        $grantedHrAdminDash = true;
    }

    $ctxHraBefore = buildRoleScopedAssistantContext($db, [
        'user_id' => $hrAdminA['uid'], 'employee_id' => $hrAdminA['eid'], 'role' => 'HR Admin', 'roles' => ['HR Admin'],
    ]);
    $hraBaseToday = (int)($ctxHraBefore['employees_summary']['new_joinees_today'] ?? -1);
    $hraBase30 = (int)($ctxHraBefore['employees_summary']['new_joinees_last_30_days'] ?? -1);

    $ctxHreBefore = buildRoleScopedAssistantContext($db, [
        'user_id' => $hrExecA['uid'], 'employee_id' => $hrExecA['eid'], 'role' => 'HR Executive', 'roles' => ['HR Executive'],
    ]);
    $hreBaseToday = (int)($ctxHreBefore['employees_summary']['new_joinees_today'] ?? -1);
    $hreBase30 = (int)($ctxHreBefore['employees_summary']['new_joinees_last_30_days'] ?? -1);

    $mkJoiner = function (string $tag, ?int $mgrId, string $doj, ?string $deletedAt = null) use ($db, $createdDeptId, $desigId, $suffix, &$createdEmps): int {
        $code = "J{$tag}_" . substr($suffix, -4);
        $email = strtolower("joiner_{$tag}_{$suffix}") . '@pearlotest.local';
        $db->prepare("
            INSERT INTO employees (
                employee_code, first_name, last_name, email,
                department_id, designation_id, manager_id,
                employment_status, date_of_joining, deleted_at, created_at, updated_at
            ) VALUES (?, 'Joiner', ?, ?, ?, ?, ?, 'Active', ?, ?, NOW(), NOW())
        ")->execute([$code, $tag, $email, $createdDeptId, $desigId, $mgrId, $doj, $deletedAt]);
        $eid = (int)$db->lastInsertId();
        $createdEmps[] = $eid;
        return $eid;
    };

    // Hierarchy A joiners
    $mkJoiner('A_TODAY', $mgrA1['eid'], $todayStr);
    $mkJoiner('A_YEST', $mgrA1['eid'], $yesterdayStr);
    $mkJoiner('A_TOM', $mgrA1['eid'], $tomorrowStr);
    $mkJoiner('A_D30', $mgrA1['eid'], $day30Str);
    $mkJoiner('A_D31', $mgrA1['eid'], $day31Str);
    $mkJoiner('A_DEL', $mgrA1['eid'], $todayStr, date('Y-m-d H:i:s'));
    // Hierarchy B joiner today (outside HR Admin A & HR Exec A)
    $mkJoiner('B_TODAY', $mgrB1['eid'], $todayStr);

    $ctxSa = buildRoleScopedAssistantContext($db, [
        'user_id' => $superAdmin['uid'], 'employee_id' => $superAdmin['eid'], 'role' => 'Super Admin', 'roles' => ['Super Admin'],
    ]);
    assertTrue(
        ($ctxSa['employees_summary']['new_joinees_today'] ?? -1) === ($baselineTodayCount + 2)
        && ($ctxSa['employees_summary']['new_joinees_last_30_days'] ?? -1) === ($baseline30Count + 4),
        '6c1. Super Admin AI context counts org-wide today (+2) and inclusive 30d (+4), excluding yesterday/tomorrow/31d/soft-deleted'
    );

    $ctxHra = buildRoleScopedAssistantContext($db, [
        'user_id' => $hrAdminA['uid'], 'employee_id' => $hrAdminA['eid'], 'role' => 'HR Admin', 'roles' => ['HR Admin'],
    ]);
    $ctxHraUnl = buildRoleScopedAssistantContext($db, [
        'user_id' => $hrAdminA['uid'], 'employee_id' => 0, 'role' => 'HR Admin', 'roles' => ['HR Admin'],
    ]);
    assertTrue(
        ($ctxHra['employees_summary']['new_joinees_today'] ?? -1) === ($hraBaseToday + 1)
        && ($ctxHra['employees_summary']['new_joinees_last_30_days'] ?? -1) === ($hraBase30 + 3)
        && ($ctxHraUnl['employees_summary']['new_joinees_today'] ?? -1) === 0
        && ($ctxHraUnl['employees_summary']['new_joinees_last_30_days'] ?? -1) === 0,
        '6d. HR Admin AI context counts hierarchy-only new_joinees_today (+1) & 30d (+3), excludes B, and unlinked returns 0'
    );

    // HR Executive A (reportees include A_TODAY, A_YEST, A_D30, excludes B_TODAY)
    $ctxHreAfter = buildRoleScopedAssistantContext($db, [
        'user_id' => $hrExecA['uid'], 'employee_id' => $hrExecA['eid'], 'role' => 'HR Executive', 'roles' => ['HR Executive'],
    ]);
    $ctxHreZeroAfter = buildRoleScopedAssistantContext($db, [
        'user_id' => $zeroHrExec['uid'], 'employee_id' => $zeroHrExec['eid'], 'role' => 'HR Executive', 'roles' => ['HR Executive'],
    ]);
    assertTrue(
        ($ctxHreAfter['employees_summary']['new_joinees_today'] ?? -1) === ($hreBaseToday + 1)
        && ($ctxHreAfter['employees_summary']['new_joinees_last_30_days'] ?? -1) === ($hreBase30 + 3)
        && ($ctxHreZeroAfter['employees_summary']['new_joinees_today'] ?? -1) === 0
        && ($ctxHreZeroAfter['employees_summary']['new_joinees_last_30_days'] ?? -1) === 0,
        '6e. HR Exec A AI context counts reportee-only new_joinees_today (+1) & 30d (+3), excludes B, zero-reportee returns 0'
    );

    // Manager, Employee, Finance/Payroll Admin must NOT receive organization-wide new_joinees_today
    $ctxMgr = buildRoleScopedAssistantContext($db, [
        'user_id' => $mgrA1['uid'], 'employee_id' => $mgrA1['eid'], 'role' => 'Manager', 'roles' => ['Manager'],
    ]);
    $ctxEmp = buildRoleScopedAssistantContext($db, [
        'user_id' => $directEmpA['uid'], 'employee_id' => $directEmpA['eid'], 'role' => 'Employee', 'roles' => ['Employee'],
    ]);
    $ctxPay = buildRoleScopedAssistantContext($db, [
        'user_id' => $directEmpA['uid'], 'employee_id' => $directEmpA['eid'], 'role' => 'Finance/Payroll Admin', 'roles' => ['Finance/Payroll Admin'],
    ]);
    assertTrue(
        ($ctxMgr['employees_summary']['new_joinees_today'] ?? -1) === 3
        && ($ctxMgr['employees_summary']['new_joinees_today'] ?? 0) < ($ctxSa['employees_summary']['new_joinees_today'] ?? 0)
        && !isset($ctxEmp['employees_summary']['new_joinees_today'])
        && !isset($ctxPay['employees_summary']['new_joinees_today']),
        '6f. Manager receives reportee-only new_joinees_today (not org-wide), while Employee and Finance/Payroll Admin receive none'
    );

    // 6g. HR Admin AI absent_today reuses calculateScopedAttendanceSummary() & respects cutoff/leave/weekly-off/holiday/isolation
    $todayDow = (int)date('w', strtotime($todayStr));
    $nonTodayDowJson = json_encode([($todayDow + 1) % 7]);
    $db->prepare("INSERT INTO shifts (name, start_time, end_time, weekly_off_days, absent_cutoff_time, is_active, created_at, updated_at) VALUES (?, '09:00:00', '18:00:00', ?, '00:00:01', 1, NOW(), NOW())")
        ->execute(["PastCut_$suffix", $nonTodayDowJson]);
    $pastShiftId = (int)$db->lastInsertId();
    $createdShiftIds[] = $pastShiftId;

    $db->prepare("INSERT INTO shifts (name, start_time, end_time, weekly_off_days, absent_cutoff_time, is_active, created_at, updated_at) VALUES (?, '09:00:00', '18:00:00', ?, '23:59:59', 1, NOW(), NOW())")
        ->execute(["BefCut_$suffix", $nonTodayDowJson]);
    $beforeShiftId = (int)$db->lastInsertId();
    $createdShiftIds[] = $beforeShiftId;

    // Assign shifts:
    // - directEmpA: past cutoff, no punch, no leave -> ABSENT
    // - hrAdminA: past cutoff, no punch, no leave -> self is ALSO absent, must NOT inflate hierarchy absent_today
    // - mgrA1: before cutoff -> NOT absent (before_cutoff)
    // - zeroHrExec: past cutoff + weekly-off exception today -> NOT absent (weekly_off)
    // - indMgrA: past cutoff + approved leave today -> NOT absent (leave)
    // - empB1: past cutoff in HR Admin B hierarchy -> EXCLUDED from HR Admin A
    $db->prepare("UPDATE employees SET shift_id = ? WHERE id IN (?, ?, ?, ?, ?)")->execute([$pastShiftId, $hrAdminA['eid'], $directEmpA['eid'], $zeroHrExec['eid'], $indMgrA['eid'], $empB1['eid']]);
    $db->prepare("UPDATE employees SET shift_id = ? WHERE id = ?")->execute([$beforeShiftId, $mgrA1['eid']]);

    $db->prepare("INSERT INTO employee_weekly_off_exceptions (employee_id, weekly_off_days, reason, created_at, updated_at) VALUES (?, ?, 'Test WO', NOW(), NOW())")
        ->execute([$zeroHrExec['eid'], json_encode([$todayDow])]);
    $createdExcEmpIds[] = $zeroHrExec['eid'];

    $db->prepare("INSERT INTO leave_requests (employee_id, leave_type_id, from_date, to_date, number_of_days, reason, status, created_at, updated_at) VALUES (?, ?, ?, ?, 1, 'Test Leave', 'Approved', NOW(), NOW())")
        ->execute([$indMgrA['eid'], $leaveTypeId, $todayStr, $todayStr]);
    $createdLeaveReqs[] = (int)$db->lastInsertId();

    // Additional employees under mgrA1 to test:
    // - rotationEmp: assigned beforeShiftId, active rotation to pastShiftId -> Absent until punched -> Present
    // - inactiveEmp: pastShiftId, Inactive status -> excluded
    // - unconfigEmp: no shift & no company default -> unconfigured_schedule, not Absent
    $rotationEmp = $mkUser('ROTA', 'Employee', $mgrA1['eid']);
    $inactiveEmp = $mkUser('INAA', 'Employee', $mgrA1['eid']);
    $db->prepare("UPDATE employees SET employment_status = 'Inactive', shift_id = ? WHERE id = ?")->execute([$pastShiftId, $inactiveEmp['eid']]);
    $db->prepare("UPDATE employees SET shift_id = ? WHERE id = ?")->execute([$beforeShiftId, $rotationEmp['eid']]);
    $db->prepare("INSERT INTO employee_shift_rotations (employee_id, shift_id, start_date, end_date, status, created_at, updated_at) VALUES (?, ?, ?, ?, 'Active', NOW(), NOW())")
        ->execute([$rotationEmp['eid'], $pastShiftId, $todayStr, $todayStr]);
    $createdRotIds[] = (int)$db->lastInsertId();

    $dashHraRes = apiReq('GET', '/api/dashboard/summary', $hrAdminA['token']);
    $dashHraStats = $dashHraRes['body']['attendance']['stats'] ?? [];
    $dashHraEmpCount = is_array($dashHraRes['body']['employees'] ?? null) ? count($dashHraRes['body']['employees']) : -1;
    $ctxHraAbsRes = apiReq('GET', '/api/_test_ai_ctx', $hrAdminA['token']);
    $ctxHraBody = $ctxHraAbsRes['body'] ?? [];
    $hAtt = $ctxHraBody['hierarchy_attendance_today'] ?? [];
    $zeroReporteeHra = $mkUser('ZHRA', 'HR Admin', $superAdmin['eid']);
    $ctxZeroHra = buildRoleScopedAssistantContext($db, [
        'user_id' => $zeroReporteeHra['uid'], 'employee_id' => $zeroReporteeHra['eid'], 'role' => 'HR Admin', 'roles' => ['HR Admin'],
    ]);
    assertTrue(
        $dashHraRes['status'] === 200
        && $ctxHraAbsRes['status'] === 200
        && isset($hAtt['absent_today'], $hAtt['present_today'], $hAtt['remote_today'], $hAtt['on_leave_today'], $hAtt['expected_working'], $hAtt['before_cutoff'], $hAtt['weekly_off'], $hAtt['holiday'], $hAtt['unconfigured_schedule'])
        && $hAtt['absent_today'] === (int)($dashHraStats['absent'] ?? -1)
        && $hAtt['absent_today'] === 2
        && (int)($ctxHraBody['employees_summary']['total_employees'] ?? -1) === $dashHraEmpCount
        && (int)($ctxHraBody['employees_summary']['total_active_roster'] ?? -1) === $dashHraEmpCount
        && isset($ctxHraBody['my_today_attendance'], $ctxHraBody['my_leave_balances'], $ctxHraBody['my_leave_requests_summary'])
        && $hAtt['on_leave_today'] >= 1
        && $hAtt['weekly_off'] >= 1
        && $hAtt['before_cutoff'] >= 1
        && $hAtt['unconfigured_schedule'] >= 1
        && ($ctxHraUnl['hierarchy_attendance_today']['absent_today'] ?? -1) === 0
        && (int)($ctxZeroHra['employees_summary']['total_employees'] ?? -1) === 0
        && (int)($ctxZeroHra['hierarchy_attendance_today']['absent_today'] ?? -1) === 0
        && isset($ctxZeroHra['my_today_attendance']),
        '6g1. HR Admin AI absent_today (2) & total_employees match Dashboard (self excluded even when self absent), personal my_* preserved, zero-reportee=0',
        ['status' => $dashHraRes['status'], 'body' => ['dash' => $dashHraStats, 'dashEmpCount' => $dashHraEmpCount, 'ai' => $hAtt, 'aiEmp' => $ctxHraBody['employees_summary'] ?? null]]
    );

    // Valid punch for rotationEmp changes Absent (2 -> 1) and Present (0 -> 1)
    $db->prepare("INSERT INTO attendances (employee_id, attendance_date, check_in, status, created_at, updated_at) VALUES (?, ?, NOW(), 'Present', NOW(), NOW())")
        ->execute([$rotationEmp['eid'], $todayStr]);
    $createdAttIds[] = (int)$db->lastInsertId();
    $dashAfterPunch = apiReq('GET', '/api/dashboard/summary', $hrAdminA['token'])['body']['attendance']['stats'] ?? [];
    $ctxAfterPunch = apiReq('GET', '/api/_test_ai_ctx', $hrAdminA['token'])['body']['hierarchy_attendance_today'] ?? [];
    assertTrue(
        (int)($dashAfterPunch['absent'] ?? -1) === 1
        && (int)($ctxAfterPunch['absent_today'] ?? -1) === 1
        && (int)($ctxAfterPunch['present_today'] ?? -1) >= 1,
        '6g1b. Valid attendance punch moves rotationEmp from Absent to Present across both Dashboard and AI'
    );

    // Holiday exclusion check (if no active holiday already exists today)
    $existingHolToday = $db->prepare("SELECT id FROM holidays WHERE holiday_date = ? AND is_active = 1 LIMIT 1");
    $existingHolToday->execute([$todayStr]);
    if (!$existingHolToday->fetchColumn()) {
        $db->prepare("INSERT INTO holidays (name, holiday_date, holiday_type, is_active, created_at, updated_at) VALUES (?, ?, 'Company', 1, NOW(), NOW())")
            ->execute(["TempHol_$suffix", $todayStr]);
        $tempHolId = (int)$db->lastInsertId();
        $createdHolidayIds[] = $tempHolId;

        $ctxHraHolRes = apiReq('GET', '/api/_test_ai_ctx', $hrAdminA['token']);
        $ctxHraHol = $ctxHraHolRes['body'] ?? [];
        assertTrue(
            ($ctxHraHol['hierarchy_attendance_today']['absent_today'] ?? -1) === 0
            && ($ctxHraHol['hierarchy_attendance_today']['holiday'] ?? 0) >= 1,
            '6g2. Active holiday excludes employees from HR Admin AI absent_today (0)'
        );
        $db->prepare("DELETE FROM holidays WHERE id = ?")->execute([$tempHolId]);
        $createdHolidayIds = [];
    }

    assertTrue(
        !isset($ctxMgr['hierarchy_attendance_today']['absent_today'])
        && !isset($ctxEmp['hierarchy_attendance_today']['absent_today'])
        && !isset($ctxPay['hierarchy_attendance_today']['absent_today']),
        '6g3. Manager, Employee, and Finance/Payroll Admin do not receive HR Admin/HR Exec hierarchy_attendance_today'
    );

    // 6h. HR Executive AI team attendance matches /api/attendance/today (excludes self, includes reportees, zero PII)
    $db->prepare("UPDATE employees SET shift_id = ? WHERE id = ?")->execute([$pastShiftId, $hrExecA['eid']]);
    $attTodayHreRes = apiReq('GET', '/api/attendance/today', $hrExecA['token']);
    $attTodayHreStats = $attTodayHreRes['body']['stats'] ?? [];
    $ctxHreLiveRes = apiReq('GET', '/api/_test_ai_ctx', $hrExecA['token']);
    $ctxHreLive = $ctxHreLiveRes['body'] ?? [];
    $hreAtt = $ctxHreLive['hierarchy_attendance_today'] ?? [];
    $hreJsonStr = json_encode($ctxHreLive);
    assertTrue(
        $attTodayHreRes['status'] === 200
        && $ctxHreLiveRes['status'] === 200
        && (int)($hreAtt['absent_today'] ?? -1) === (int)($attTodayHreStats['absent'] ?? -2)
        && (int)($hreAtt['present_today'] ?? -1) === (int)($attTodayHreStats['present'] ?? -2)
        && (int)($hreAtt['on_leave_today'] ?? -1) === (int)($attTodayHreStats['leave'] ?? -2)
        && (int)($hreAtt['absent_today'] ?? -1) === 1
        && (int)($hreAtt['present_today'] ?? -1) >= 1
        && isset($hreAtt['expected_working'], $hreAtt['before_cutoff'], $hreAtt['weekly_off'], $hreAtt['holiday'], $hreAtt['unconfigured_schedule'])
        && (int)($ctxHreLive['employees_summary']['direct_reportees_count'] ?? -1) === 2
        && strpos($hreJsonStr, 'Joiner') === false
        && strpos($hreJsonStr, '@pearlotest.local') === false,
        '6h. HR Executive AI hierarchy_attendance_today matches /api/attendance/today (excludes self & B, zero PII)'
    );

    // 7a. Manager AI hierarchy counts, new joinees, team attendance parity with /api/attendance/today, team_leave_summary, fail-closed, zero PII
    $mgrIndirectLeaf = $mkUser('MILA', 'Employee', $indMgrA['eid']);
    $zeroMgr         = $mkUser('ZMGR', 'Manager', $hrExecA['eid']);
    $unlinkedMgr     = $mkUser('UMGR', 'Manager', null, false);

    // Set distinct joining dates for Manager reportees (and keep Manager self = today to verify self exclusion)
    $tenDaysAgo   = date('Y-m-d', strtotime('-10 days'));
    $sixtyDaysAgo = date('Y-m-d', strtotime('-60 days'));
    $db->prepare("UPDATE employees SET date_of_joining = ? WHERE id = ?")->execute([$sixtyDaysAgo, $indMgrA['eid']]);
    $db->prepare("UPDATE employees SET date_of_joining = ? WHERE id = ?")->execute([$tenDaysAgo, $indirectEmpA['eid']]);
    $db->prepare("UPDATE employees SET date_of_joining = ? WHERE id = ?")->execute([$todayStr, $mgrIndirectLeaf['eid']]);
    $db->prepare("UPDATE employees SET shift_id = ? WHERE id = ?")->execute([$pastShiftId, $mgrIndirectLeaf['eid']]);

    // Leave requests for Manager's reportees:
    // 1) Direct reportee Pending assigned to mgrA1 -> counts in pending_my_approval
    // 2) Indirect reportee Pending assigned to indMgrA -> NOT awaiting mgrA1
    // 3) Direct reportee Manager Approved forwarded to hrAdminA -> NOT awaiting mgrA1
    $db->prepare("
        INSERT INTO leave_requests (employee_id, leave_type_id, from_date, to_date, number_of_days, reason, status, manager_id, created_at, updated_at)
        VALUES (?, ?, ?, ?, 1.00, 'Mgr direct pending', 'Pending', ?, NOW(), NOW())
    ")->execute([$indMgrA['eid'], $leaveTypeId, $todayStr, $todayStr, $mgrA1['eid']]);
    $createdLeaveReqs[] = (int)$db->lastInsertId();

    $db->prepare("
        INSERT INTO leave_requests (employee_id, leave_type_id, from_date, to_date, number_of_days, reason, status, manager_id, created_at, updated_at)
        VALUES (?, ?, ?, ?, 1.00, 'Sub-mgr pending', 'Pending', ?, NOW(), NOW())
    ")->execute([$mgrIndirectLeaf['eid'], $leaveTypeId, $todayStr, $todayStr, $indMgrA['eid']]);
    $createdLeaveReqs[] = (int)$db->lastInsertId();

    $db->prepare("
        INSERT INTO leave_requests (employee_id, leave_type_id, from_date, to_date, number_of_days, reason, status, manager_id, created_at, updated_at)
        VALUES (?, ?, ?, ?, 1.00, 'Forwarded to HR Admin', 'Manager Approved', ?, NOW(), NOW())
    ")->execute([$indirectEmpA['eid'], $leaveTypeId, $todayStr, $todayStr, $hrAdminA['eid']]);
    $createdLeaveReqs[] = (int)$db->lastInsertId();

    $attTodayMgrRes   = apiReq('GET', '/api/attendance/today', $mgrA1['token']);
    $attTodayMgrStats = $attTodayMgrRes['body']['stats'] ?? [];
    $ctxMgrLiveRes    = apiReq('GET', '/api/_test_ai_ctx', $mgrA1['token']);
    $ctxMgrLive       = $ctxMgrLiveRes['body'] ?? [];
    $mgrEmpSum        = $ctxMgrLive['employees_summary'] ?? [];
    $mgrTeamAtt       = $ctxMgrLive['my_team_summary'] ?? [];
    $mgrLeaveSum      = $ctxMgrLive['team_leave_summary'] ?? [];
    $mgrJsonStr       = json_encode($ctxMgrLive);

    assertTrue(
        $attTodayMgrRes['status'] === 200
        && $ctxMgrLiveRes['status'] === 200
        && in_array('manager_reporting_team', $ctxMgrLive['access_scope'] ?? [], true)
        && !empty($ctxMgrLive['hierarchy_scope_note'])
        && (int)($mgrEmpSum['total_reportees'] ?? -1) === 10
        && (int)($mgrEmpSum['total_employees'] ?? -1) === 10
        && (int)($mgrEmpSum['total_active_roster'] ?? -1) === 10
        && (int)($mgrEmpSum['direct_reportees_count'] ?? -1) === 9
        && (int)($mgrEmpSum['indirect_reportees_count'] ?? -1) === 1
        && (int)($mgrEmpSum['new_joinees_today'] ?? -1) === 4
        && (int)($mgrEmpSum['new_joinees_last_30_days'] ?? -1) === 7
        && (int)($mgrTeamAtt['total_reportees'] ?? -1) === 10
        && (int)($mgrTeamAtt['team_present_today'] ?? -1) === (int)($attTodayMgrStats['present'] ?? -2)
        && (int)($mgrTeamAtt['team_absent_today'] ?? -1) === (int)($attTodayMgrStats['absent'] ?? -2)
        && (int)($mgrTeamAtt['team_remote_today'] ?? -1) === (int)($attTodayMgrStats['remote'] ?? -2)
        && (int)($mgrTeamAtt['team_on_approved_leave_today'] ?? -1) === (int)($attTodayMgrStats['leave'] ?? -2)
        && isset($mgrTeamAtt['expected_working'], $mgrTeamAtt['before_cutoff'], $mgrTeamAtt['weekly_off'], $mgrTeamAtt['holiday'], $mgrTeamAtt['unconfigured_schedule'])
        && (int)($mgrLeaveSum['approved_on_leave_today'] ?? -1) === (int)($attTodayMgrStats['leave'] ?? -2)
        && (int)($mgrLeaveSum['pending_my_approval'] ?? -1) === 1
        && !empty($mgrLeaveSum['requests_by_status'])
        && isset($ctxMgrLive['my_today_attendance'], $ctxMgrLive['my_leave_balances'], $ctxMgrLive['my_leave_requests_summary'])
        && strpos($mgrJsonStr, '@pearlotest.local') === false
        && strpos($mgrJsonStr, 'MILA') === false,
        '7a. Manager AI hierarchy counts, new joinees, my_team_summary parity with /api/attendance/today, team_leave_summary.pending_my_approval=1, my_* preserved, zero PII',
        ['status' => $ctxMgrLiveRes['status'], 'body' => ['emp' => $mgrEmpSum, 'att' => $mgrTeamAtt, 'dash' => $attTodayMgrStats, 'leave' => $mgrLeaveSum]]
    );

    // 7b. Zero-reportee Manager and Unlinked Manager fail closed with 0 counts
    $ctxZeroMgr = apiReq('GET', '/api/_test_ai_ctx', $zeroMgr['token'])['body'] ?? [];
    $ctxUnlMgr  = apiReq('GET', '/api/_test_ai_ctx', $unlinkedMgr['token'])['body'] ?? [];
    assertTrue(
        (int)($ctxZeroMgr['employees_summary']['total_reportees'] ?? -1) === 0
        && (int)($ctxZeroMgr['my_team_summary']['total_reportees'] ?? -1) === 0
        && (int)($ctxZeroMgr['my_team_summary']['team_absent_today'] ?? -1) === 0
        && (int)($ctxZeroMgr['team_leave_summary']['pending_my_approval'] ?? -1) === 0
        && isset($ctxZeroMgr['my_today_attendance'])
        && (int)($ctxUnlMgr['employees_summary']['total_reportees'] ?? -1) === 0
        && (int)($ctxUnlMgr['my_team_summary']['total_reportees'] ?? -1) === 0
        && (int)($ctxUnlMgr['my_team_summary']['team_absent_today'] ?? -1) === 0
        && (int)($ctxUnlMgr['team_leave_summary']['pending_my_approval'] ?? -1) === 0,
        '7b. Zero-reportee and unlinked Manager fail closed with zero team counts'
    );

    // 8a. Linked Employee: check-in/out timestamps, my_attendance_summary, my_leave_balances, my_leave_requests_summary, isolation
    $empSelf     = $mkUser('ESLF', 'Employee', $mgrA1['eid']);
    $empOther    = $mkUser('EOTH', 'Employee', $mgrB1['eid']);
    $empNoLeave  = $mkUser('ENOL', 'Employee', $mgrA1['eid']);
    $empUnlinked = $mkUser('EUNL', 'Employee', null, false);

    $curYear = (int)date('Y');
    $db->prepare("INSERT INTO leave_balances (employee_id, leave_type_id, year, allocated_days, used_days, remaining_days, created_at, updated_at) VALUES (?, ?, ?, 12.00, 2.00, 10.00, NOW(), NOW())")
        ->execute([$empSelf['eid'], $leaveTypeId, $curYear]);
    $db->prepare("INSERT INTO leave_balances (employee_id, leave_type_id, year, allocated_days, used_days, remaining_days, created_at, updated_at) VALUES (?, ?, ?, 20.00, 5.00, 15.00, NOW(), NOW())")
        ->execute([$empOther['eid'], $leaveTypeId, $curYear]);

    $checkInTs  = $todayStr . ' 09:05:00';
    $checkOutTs = $todayStr . ' 18:10:00';
    $db->prepare("INSERT INTO attendances (employee_id, attendance_date, check_in, status, created_at, updated_at) VALUES (?, ?, ?, 'Present', NOW(), NOW())")
        ->execute([$empSelf['eid'], $todayStr, $checkInTs]);
    $selfAttId = (int)$db->lastInsertId();
    $createdAttIds[] = $selfAttId;

    $ctxEmpIn = apiReq('GET', '/api/_test_ai_ctx', $empSelf['token'])['body'] ?? [];
    assertTrue(
        ($ctxEmpIn['my_today_attendance']['checked_in'] ?? false) === true
        && ($ctxEmpIn['my_today_attendance']['checked_out'] ?? true) === false
        && ($ctxEmpIn['my_today_attendance']['check_in_time'] ?? null) === $checkInTs
        && array_key_exists('check_out_time', $ctxEmpIn['my_today_attendance'] ?? [])
        && $ctxEmpIn['my_today_attendance']['check_out_time'] === null,
        '8a1. Linked Employee checked-in context includes exact check_in_time and null check_out_time'
    );

    $db->prepare("UPDATE attendances SET check_out = ? WHERE id = ?")->execute([$checkOutTs, $selfAttId]);
    $histDay = date('Y-m-02');
    if ($histDay === $todayStr) {
        $histDay = date('Y-m-01');
    }
    $db->prepare("INSERT INTO attendances (employee_id, attendance_date, check_in, check_out, status, created_at, updated_at) VALUES (?, ?, ?, ?, 'Late', NOW(), NOW())")
        ->execute([$empSelf['eid'], $histDay, $histDay . ' 09:45:00', $histDay . ' 18:00:00']);
    $createdAttIds[] = (int)$db->lastInsertId();
    // Other employee attendance must not leak into empSelf
    $db->prepare("INSERT INTO attendances (employee_id, attendance_date, check_in, status, created_at, updated_at) VALUES (?, ?, ?, 'Present', NOW(), NOW())")
        ->execute([$empOther['eid'], $todayStr, $todayStr . ' 08:30:00']);
    $createdAttIds[] = (int)$db->lastInsertId();

    $ctxEmpOut = apiReq('GET', '/api/_test_ai_ctx', $empSelf['token'])['body'] ?? [];
    $empSum = $ctxEmpOut['my_attendance_summary'] ?? [];
    $empBal0 = $ctxEmpOut['my_leave_balances'][0] ?? [];
    assertTrue(
        ($ctxEmpOut['my_today_attendance']['checked_out'] ?? false) === true
        && ($ctxEmpOut['my_today_attendance']['check_out_time'] ?? null) === $checkOutTs
        && ($empSum['period_start'] ?? '') === date('Y-m-01')
        && ($empSum['period_end'] ?? '') === $todayStr
        && (int)($empSum['total_present'] ?? 0) >= 2
        && (int)($empSum['total_late'] ?? 0) >= 1
        && count($empSum['recent_attendance_records'] ?? []) >= 2
        && (float)($empBal0['allocated_days'] ?? 0) === 12.0
        && (float)($empBal0['remaining_days'] ?? 0) === 10.0,
        '8a2. Linked Employee checked-out timestamp, my_attendance_summary, and my_leave_balances reflect self only'
    );

    // 8b. Employee attendance edge cases when no row exists today
    $empEdge = $mkUser('EEDG', 'Employee', $mgrA1['eid']);
    $db->prepare("UPDATE employees SET shift_id = ? WHERE id = ?")->execute([$beforeShiftId, $empEdge['eid']]);
    $ctxBef = apiReq('GET', '/api/_test_ai_ctx', $empEdge['token'])['body'] ?? [];

    $db->prepare("UPDATE employees SET shift_id = ? WHERE id = ?")->execute([$pastShiftId, $empEdge['eid']]);
    $ctxAft = apiReq('GET', '/api/_test_ai_ctx', $empEdge['token'])['body'] ?? [];

    $db->prepare("INSERT INTO employee_weekly_off_exceptions (employee_id, weekly_off_days, reason, created_at, updated_at) VALUES (?, ?, 'Emp WO', NOW(), NOW())")
        ->execute([$empEdge['eid'], json_encode([$todayDow])]);
    $createdExcEmpIds[] = $empEdge['eid'];
    $ctxWo = apiReq('GET', '/api/_test_ai_ctx', $empEdge['token'])['body'] ?? [];

    $db->prepare("DELETE FROM employee_weekly_off_exceptions WHERE employee_id = ?")->execute([$empEdge['eid']]);
    $db->prepare("INSERT INTO leave_requests (employee_id, leave_type_id, from_date, to_date, number_of_days, reason, status, created_at, updated_at) VALUES (?, ?, ?, ?, 1.00, 'Emp Leave', 'Approved', NOW(), NOW())")
        ->execute([$empEdge['eid'], $leaveTypeId, $todayStr, $todayStr]);
    $edgeLeaveId = (int)$db->lastInsertId();
    $createdLeaveReqs[] = $edgeLeaveId;
    $ctxLv = apiReq('GET', '/api/_test_ai_ctx', $empEdge['token'])['body'] ?? [];
    $db->prepare("DELETE FROM leave_requests WHERE id = ?")->execute([$edgeLeaveId]);

    $holCheck = $db->prepare("SELECT id FROM holidays WHERE holiday_date = ? AND is_active = 1 LIMIT 1");
    $holCheck->execute([$todayStr]);
    $holStatusOk = true;
    if (!$holCheck->fetchColumn()) {
        $db->prepare("INSERT INTO holidays (name, holiday_date, holiday_type, is_active, created_at, updated_at) VALUES (?, ?, 'Company', 1, NOW(), NOW())")
            ->execute(["EmpHol_$suffix", $todayStr]);
        $empHolId = (int)$db->lastInsertId();
        $ctxHol = apiReq('GET', '/api/_test_ai_ctx', $empEdge['token'])['body'] ?? [];
        $holStatusOk = (($ctxHol['my_today_attendance']['status'] ?? '') === 'Holiday');
        $db->prepare("DELETE FROM holidays WHERE id = ?")->execute([$empHolId]);
    }

    assertTrue(
        ($ctxBef['my_today_attendance']['status'] ?? '') === 'Before attendance cutoff'
        && ($ctxAft['my_today_attendance']['status'] ?? '') === 'Absent'
        && ($ctxWo['my_today_attendance']['status'] ?? '') === 'Weekly off'
        && ($ctxLv['my_today_attendance']['status'] ?? '') === 'On approved leave'
        && $holStatusOk,
        '8b. Employee unpunched attendance distinguishes Before attendance cutoff, Absent, Weekly off, On approved leave, and Holiday'
    );

    // 8c. Leave approval edge cases: my_recent_leave_requests + current_approver_name
    $db->prepare("INSERT INTO leave_requests (employee_id, leave_type_id, from_date, to_date, number_of_days, reason, status, manager_id, created_at, updated_at) VALUES (?, ?, ?, ?, 1.00, 'Pending mgr', 'Pending', ?, NOW(), NOW())")
        ->execute([$empSelf['eid'], $leaveTypeId, $todayStr, $todayStr, $mgrA1['eid']]);
    $createdLeaveReqs[] = (int)$db->lastInsertId();
    $db->prepare("INSERT INTO leave_requests (employee_id, leave_type_id, from_date, to_date, number_of_days, reason, status, manager_id, created_at, updated_at) VALUES (?, ?, ?, ?, 1.00, 'Fwd HR', 'Manager Approved', ?, NOW(), NOW())")
        ->execute([$empSelf['eid'], $leaveTypeId, $todayStr, $todayStr, $hrAdminA['eid']]);
    $createdLeaveReqs[] = (int)$db->lastInsertId();
    $db->prepare("INSERT INTO leave_requests (employee_id, leave_type_id, from_date, to_date, number_of_days, reason, status, manager_id, created_at, updated_at) VALUES (?, ?, ?, ?, 1.00, 'Other mgr', 'Pending', ?, NOW(), NOW())")
        ->execute([$empSelf['eid'], $leaveTypeId, $todayStr, $todayStr, $indMgrA['eid']]);
    $createdLeaveReqs[] = (int)$db->lastInsertId();
    $db->prepare("INSERT INTO leave_requests (employee_id, leave_type_id, from_date, to_date, number_of_days, reason, status, manager_id, created_at, updated_at) VALUES (?, ?, ?, ?, 1.00, 'Done approved', 'Approved', NULL, NOW(), NOW())")
        ->execute([$empSelf['eid'], $leaveTypeId, $todayStr, $todayStr]);
    $createdLeaveReqs[] = (int)$db->lastInsertId();
    $db->prepare("INSERT INTO leave_requests (employee_id, leave_type_id, from_date, to_date, number_of_days, reason, status, manager_id, created_at, updated_at) VALUES (?, ?, ?, ?, 1.00, 'Done rejected', 'Rejected', NULL, NOW(), NOW())")
        ->execute([$empSelf['eid'], $leaveTypeId, $todayStr, $todayStr]);
    $createdLeaveReqs[] = (int)$db->lastInsertId();
    // Other employee leave request (must never appear in empSelf)
    $db->prepare("INSERT INTO leave_requests (employee_id, leave_type_id, from_date, to_date, number_of_days, reason, status, manager_id, created_at, updated_at) VALUES (?, ?, ?, ?, 1.00, 'Other emp leave', 'Pending', ?, NOW(), NOW())")
        ->execute([$empOther['eid'], $leaveTypeId, $todayStr, $todayStr, $mgrB1['eid']]);
    $createdLeaveReqs[] = (int)$db->lastInsertId();

    $ctxEmpLv = apiReq('GET', '/api/_test_ai_ctx', $empSelf['token'])['body'] ?? [];
    $ctxNoLv  = apiReq('GET', '/api/_test_ai_ctx', $empNoLeave['token'])['body'] ?? [];
    $recentReqs = $ctxEmpLv['my_recent_leave_requests'] ?? [];
    $approversFound = array_column($recentReqs, 'current_approver_name');
    assertTrue(
        count($recentReqs) === 5
        && in_array("MGRA $suffix", $approversFound, true)
        && in_array("HRA $suffix", $approversFound, true)
        && in_array("IMGA $suffix", $approversFound, true)
        && !in_array("MGRB $suffix", $approversFound, true)
        && count(array_filter($recentReqs, fn($r) => in_array($r['status'], ['Approved', 'Rejected'], true) && $r['current_approver_name'] === null)) === 2
        && ($ctxNoLv['my_recent_leave_requests'] ?? null) === []
        && ($ctxNoLv['my_leave_requests_summary'] ?? null) === [],
        '8c. my_recent_leave_requests returns bounded 5 items with exact current_approver_name per stage and null on terminal states'
    );

    // 8d & 8e. Employee isolation and Unlinked Employee fail-closed
    $empSelfJson = json_encode($ctxEmpLv);
    $ctxUnlEmp = apiReq('GET', '/api/_test_ai_ctx', $empUnlinked['token'])['body'] ?? [];
    assertTrue(
        ($ctxEmpLv['access_scope'] ?? []) === ['employee_self_service_only']
        && !isset(
            $ctxEmpLv['employees_summary'],
            $ctxEmpLv['my_team_summary'],
            $ctxEmpLv['team_leave_summary'],
            $ctxEmpLv['hierarchy_attendance_today'],
            $ctxEmpLv['hierarchy_leave_summary'],
            $ctxEmpLv['organization_attendance_today'],
            $ctxEmpLv['recruitment_summary']
        )
        && strpos($empSelfJson, 'EOTH') === false
        && strpos($empSelfJson, '@pearlotest.local') === false
        && ($ctxUnlEmp['access_scope'] ?? []) === ['employee_self_service_only']
        && isset($ctxUnlEmp['restricted_modules']['unlinked_employee_profile'])
        && !isset(
            $ctxUnlEmp['my_today_attendance'],
            $ctxUnlEmp['my_attendance_summary'],
            $ctxUnlEmp['my_leave_balances'],
            $ctxUnlEmp['my_leave_requests_summary'],
            $ctxUnlEmp['my_recent_leave_requests']
        ),
        '8d/8e. Employee AI strictly isolates self-only data and unlinked Employee fails closed'
    );

    // 9a. Linked Finance/Payroll Admin AI context: roster count + own my_* only, no team/org-att/recruitment/payroll PII
    $payLinked   = $mkUser('PAYL', 'Finance/Payroll Admin', $superAdmin['eid']);
    $payUnlinked = $mkUser('PAYU', 'Finance/Payroll Admin', null, false);

    $db->prepare("INSERT INTO attendances (employee_id, attendance_date, check_in, status, created_at, updated_at) VALUES (?, ?, ?, 'Present', NOW(), NOW())")
        ->execute([$payLinked['eid'], $todayStr, $todayStr . ' 09:15:00']);
    $createdAttIds[] = (int)$db->lastInsertId();
    $db->prepare("INSERT INTO leave_balances (employee_id, leave_type_id, year, allocated_days, used_days, remaining_days, created_at, updated_at) VALUES (?, ?, ?, 14.00, 3.00, 11.00, NOW(), NOW())")
        ->execute([$payLinked['eid'], $leaveTypeId, $curYear]);
    $db->prepare("INSERT INTO leave_requests (employee_id, leave_type_id, from_date, to_date, number_of_days, reason, status, manager_id, created_at, updated_at) VALUES (?, ?, ?, ?, 1.00, 'Pay self leave', 'Pending', ?, NOW(), NOW())")
        ->execute([$payLinked['eid'], $leaveTypeId, $todayStr, $todayStr, $superAdmin['eid']]);
    $createdLeaveReqs[] = (int)$db->lastInsertId();

    $expectedRosterCount = (int)$db->query("SELECT COUNT(*) FROM employees WHERE deleted_at IS NULL")->fetchColumn();
    $ctxPayLinked = apiReq('GET', '/api/_test_ai_ctx', $payLinked['token'])['body'] ?? [];
    $ctxPayJson = json_encode($ctxPayLinked);
    assertTrue(
        ($ctxPayLinked['access_scope'] ?? []) === ['payroll_admin_self_and_directory_count']
        && (int)($ctxPayLinked['employees_summary']['total_active_roster'] ?? -1) === $expectedRosterCount
        && !isset(
            $ctxPayLinked['employees_summary']['new_joinees_today'],
            $ctxPayLinked['employees_summary']['new_joinees_last_30_days'],
            $ctxPayLinked['employees_summary']['by_department'],
            $ctxPayLinked['my_team_summary'],
            $ctxPayLinked['team_leave_summary'],
            $ctxPayLinked['hierarchy_attendance_today'],
            $ctxPayLinked['hierarchy_leave_summary'],
            $ctxPayLinked['organization_attendance_today'],
            $ctxPayLinked['recruitment_summary']
        )
        && ($ctxPayLinked['my_today_attendance']['check_in_time'] ?? null) === ($todayStr . ' 09:15:00')
        && isset($ctxPayLinked['my_attendance_summary'])
        && (float)($ctxPayLinked['my_leave_balances'][0]['allocated_days'] ?? 0) === 14.0
        && count($ctxPayLinked['my_recent_leave_requests'] ?? []) === 1
        && ($ctxPayLinked['my_recent_leave_requests'][0]['current_approver_name'] ?? '') === "SA $suffix"
        && isset(
            $ctxPayLinked['restricted_modules']['organization_attendance_summary'],
            $ctxPayLinked['restricted_modules']['other_employees_leave_requests_and_balances'],
            $ctxPayLinked['restricted_modules']['payroll_and_salary_details_in_ai']
        )
        && strpos($ctxPayJson, 'ESLF') === false
        && strpos($ctxPayJson, 'EOTH') === false
        && strpos($ctxPayJson, '@pearlotest.local') === false,
        '9a. Linked Finance/Payroll Admin receives roster count and own my_* only (no team/org attendance/recruitment/other employee/payroll PII)'
    );

    // 9b. Role alias recognition: both 'Finance/Payroll Admin' and 'Payroll Admin' enter the same branch
    $ctxAlias1 = buildRoleScopedAssistantContext($db, [
        'user_id' => $payLinked['uid'], 'employee_id' => $payLinked['eid'],
        'role' => 'Finance/Payroll Admin', 'roles' => ['Finance/Payroll Admin'],
    ]);
    $ctxAlias2 = buildRoleScopedAssistantContext($db, [
        'user_id' => $payLinked['uid'], 'employee_id' => $payLinked['eid'],
        'role' => 'Payroll Admin', 'roles' => ['Payroll Admin'],
    ]);
    assertTrue(
        ($ctxAlias1['access_scope'] ?? []) === ['payroll_admin_self_and_directory_count']
        && ($ctxAlias2['access_scope'] ?? []) === ['payroll_admin_self_and_directory_count']
        && !in_array('employee_self_service_only', $ctxAlias1['access_scope'] ?? [], true)
        && !in_array('employee_self_service_only', $ctxAlias2['access_scope'] ?? [], true),
        '9b. Both Finance/Payroll Admin and Payroll Admin enter payroll_admin_self_and_directory_count without falling through to Employee'
    );

    // 9c. Unlinked Finance/Payroll Admin fails closed for personal my_* while retaining roster count
    $ctxPayUnl = apiReq('GET', '/api/_test_ai_ctx', $payUnlinked['token'])['body'] ?? [];
    assertTrue(
        ($ctxPayUnl['access_scope'] ?? []) === ['payroll_admin_self_and_directory_count']
        && (int)($ctxPayUnl['employees_summary']['total_active_roster'] ?? -1) === $expectedRosterCount
        && isset($ctxPayUnl['restricted_modules']['unlinked_employee_profile'])
        && !isset(
            $ctxPayUnl['my_today_attendance'],
            $ctxPayUnl['my_attendance_summary'],
            $ctxPayUnl['my_leave_balances'],
            $ctxPayUnl['my_leave_requests_summary'],
            $ctxPayUnl['my_recent_leave_requests']
        ),
        '9c. Unlinked Finance/Payroll Admin fails closed for all personal my_* data while preserving roster count'
    );
} finally {
    proc_terminate($serverProc);
    @unlink($routerScript);
    @rmdir($tmpDir);

    if (!empty($createdAttIds)) {
        $in = implode(',', array_map('intval', $createdAttIds));
        $db->exec("DELETE FROM attendances WHERE id IN ($in)");
    }
    if (!empty($createdRotIds)) {
        $in = implode(',', array_map('intval', $createdRotIds));
        $db->exec("DELETE FROM employee_shift_rotations WHERE id IN ($in)");
    }
    if (!empty($createdHolidayIds)) {
        $in = implode(',', array_map('intval', $createdHolidayIds));
        $db->exec("DELETE FROM holidays WHERE id IN ($in)");
    }
    if (!empty($createdExcEmpIds)) {
        $in = implode(',', array_map('intval', $createdExcEmpIds));
        $db->exec("DELETE FROM employee_weekly_off_exceptions WHERE employee_id IN ($in)");
    }
    if (!empty($createdTeamReqs)) {
        $in = implode(',', array_map('intval', $createdTeamReqs));
        $db->exec("DELETE FROM team_member_requests WHERE id IN ($in)");
    }
    if (!empty($createdLeaveReqs)) {
        $in = implode(',', array_map('intval', $createdLeaveReqs));
        $db->exec("DELETE FROM leave_requests WHERE id IN ($in)");
    }
    if (!empty($createdEmps)) {
        $in = implode(',', array_map('intval', $createdEmps));
        $db->exec("DELETE FROM leave_balances WHERE employee_id IN ($in)");
        $db->exec("DELETE FROM employees WHERE id IN ($in)");
    }
    if (!empty($createdShiftIds)) {
        $in = implode(',', array_map('intval', $createdShiftIds));
        $db->exec("DELETE FROM shifts WHERE id IN ($in)");
    }
    if (!empty($createdUsers)) {
        $in = implode(',', array_map('intval', $createdUsers));
        $db->exec("DELETE FROM notifications WHERE notifiable_id IN ($in)");
        $db->exec("DELETE FROM model_has_roles WHERE model_id IN ($in) AND model_type = 'App\\\\Models\\\\User'");
        $db->exec("DELETE FROM users WHERE id IN ($in)");
    }
    if ($createdDesigId) {
        $db->exec("DELETE FROM designations WHERE id = " . (int)$createdDesigId);
    }
    if ($createdDeptId) {
        $db->exec("DELETE FROM departments WHERE id = " . (int)$createdDeptId);
    }
    if ($grantedHrAdminDash && $createdDashPermId === null) {
        $dashPid = (int)$db->query("SELECT id FROM permissions WHERE name = 'dashboard.view' LIMIT 1")->fetchColumn();
        if ($dashPid > 0) {
            $db->prepare("DELETE FROM role_has_permissions WHERE permission_id = ? AND role_id = ?")->execute([$dashPid, $roleIds['HR Admin']]);
        }
    }
    if ($createdDashPermId !== null) {
        $db->prepare("DELETE FROM role_has_permissions WHERE permission_id = ?")->execute([$createdDashPermId]);
        $db->prepare("DELETE FROM permissions WHERE id = ?")->execute([$createdDashPermId]);
    }
    if ($createdLeaveTypeId) {
        $db->exec("DELETE FROM leave_types WHERE id = " . (int)$createdLeaveTypeId);
    }
}

echo "\nSUMMARY: Passed=$passed, Failed=$failed\n";
exit($failed > 0 ? 1 : 0);
