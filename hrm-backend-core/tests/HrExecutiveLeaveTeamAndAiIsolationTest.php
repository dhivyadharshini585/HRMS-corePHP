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
        && !isset($ctxHreA['organization_leave_summary'])
        && (int)($ctxHreA['employees_summary']['total_active_roster'] ?? -1) === 4
        && isset($ctxHreA['hierarchy_leave_summary'])
        && isset($ctxHreA['recruitment_summary'])
        && isset($ctxHreA['restricted_modules']['organization_dashboard_and_attendance_summary']),
        '6a. AI context for HR Exec A contains reportee-only summaries (4 reportees) + self-service, no org leave summary'
    );

    assertTrue(
        (int)($ctxZero['employees_summary']['total_active_roster'] ?? -1) === 0
        && (int)($ctxUnl['employees_summary']['total_active_roster'] ?? -1) === 0
        && (int)($ctxZero['hierarchy_leave_summary']['approved_on_leave_today'] ?? -1) === 0
        && (int)($ctxUnl['hierarchy_leave_summary']['approved_on_leave_today'] ?? -1) === 0,
        '6b. Zero-reportee & unlinked HR Exec AI context returns zeroed hierarchy summaries'
    );
} finally {
    proc_terminate($serverProc);
    @unlink($routerScript);
    @rmdir($tmpDir);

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
    if ($createdLeaveTypeId) {
        $db->exec("DELETE FROM leave_types WHERE id = " . (int)$createdLeaveTypeId);
    }
}

echo "\nSUMMARY: Passed=$passed, Failed=$failed\n";
exit($failed > 0 ? 1 : 0);
