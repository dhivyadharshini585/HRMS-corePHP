<?php
declare(strict_types=1);

/**
 * ManagerAttendanceAndLeaveReportIsolationTest.php
 *
 * Stage M2: Manager Hierarchy Isolation for /api/attendance/today stats and Leave Reports/Exports.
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

$port = 18126;
$tmpDir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'hrms_mgr_m2_' . uniqid();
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

$suffix = 'M2_' . time();
$createdUsers = [];
$createdEmps = [];
$createdAtts = [];
$createdLeaveReqs = [];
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

    $db->prepare("INSERT INTO departments (name, description, created_at, updated_at) VALUES (?, 'M2', NOW(), NOW())")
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

        return ['uid' => $uid, 'eid' => $eid, 'token' => Auth::generateToken($uid), 'code' => $code];
    };

    // Hierarchy:
    // superAdmin -> hrAdminA -> hrExecA -> mgrA1 -> directEmpA
    //                                            -> subMgrA2 -> indirectEmpA
    //            -> hrAdminB -> mgrB1 -> empB1
    //            -> zeroMgr (linked Manager, no reportees)
    //            -> unlinkedMgr (no employee row)
    $superAdmin   = $mkUser('SA', 'Super Admin', null);
    $hrAdminA     = $mkUser('HRA', 'HR Admin', $superAdmin['eid']);
    $hrExecA      = $mkUser('HREA', 'HR Executive', $hrAdminA['eid']);
    $mgrA1        = $mkUser('MGRA', 'Manager', $hrExecA['eid']);
    $directEmpA   = $mkUser('DIRA', 'Employee', $mgrA1['eid']);
    $subMgrA2     = $mkUser('SMGA', 'Manager', $mgrA1['eid']);
    $indirectEmpA = $mkUser('INDA', 'Employee', $subMgrA2['eid']);

    $hrAdminB     = $mkUser('HRB', 'HR Admin', $superAdmin['eid']);
    $mgrB1        = $mkUser('MGRB', 'Manager', $hrAdminB['eid']);
    $empB1        = $mkUser('EMPB', 'Employee', $mgrB1['eid']);

    $zeroMgr      = $mkUser('ZMGR', 'Manager', $hrAdminA['eid']);
    $unlinkedMgr  = $mkUser('UMGR', 'Manager', null, false);

    $today = date('Y-m-d');
    $mkAtt = function (int $empId, string $date) use ($db, &$createdAtts): int {
        $db->prepare("
            INSERT INTO attendances (employee_id, attendance_date, check_in, check_out, working_minutes, status, created_at, updated_at)
            VALUES (?, ?, ?, ?, 480, 'Present', NOW(), NOW())
        ")->execute([$empId, $date, "$date 09:00:00", "$date 17:00:00"]);
        $aid = (int)$db->lastInsertId();
        $createdAtts[] = $aid;
        return $aid;
    };

    // Attendance today: mgrA1 (self), directEmpA, subMgrA2, indirectEmpA (3 reportees), empB1 (other manager)
    $mkAtt($mgrA1['eid'], $today);
    $mkAtt($directEmpA['eid'], $today);
    $mkAtt($subMgrA2['eid'], $today);
    $mkAtt($indirectEmpA['eid'], $today);
    $mkAtt($empB1['eid'], $today);

    // =========================================================================
    // 1. /api/attendance/today STATS ISOLATION
    // =========================================================================
    $resTodayMgrA = apiReq('GET', '/api/attendance/today', $mgrA1['token']);
    assertTrue(
        $resTodayMgrA['status'] === 200
        && (int)($resTodayMgrA['body']['today_attendance']['employee_id'] ?? 0) === $mgrA1['eid']
        && (int)($resTodayMgrA['body']['stats']['total'] ?? -1) === 3
        && (int)($resTodayMgrA['body']['stats']['present'] ?? -1) === 3,
        '1a. Manager /api/attendance/today preserves self attendance and scopes stats to 3 reportees (direct + indirect, excludes self & Mgr B)',
        $resTodayMgrA
    );

    $resTodaySubMgr = apiReq('GET', '/api/attendance/today', $subMgrA2['token']);
    assertTrue(
        $resTodaySubMgr['status'] === 200
        && (int)($resTodaySubMgr['body']['stats']['total'] ?? -1) === 1,
        '1b. Sub-Manager /api/attendance/today stats scoped to own 1 reportee'
    );

    $resTodayZero = apiReq('GET', '/api/attendance/today', $zeroMgr['token']);
    $resTodayUnl  = apiReq('GET', '/api/attendance/today', $unlinkedMgr['token']);
    assertTrue(
        $resTodayZero['status'] === 200 && (int)($resTodayZero['body']['stats']['total'] ?? -1) === 0
        && $resTodayUnl['status'] === 403,
        '1c. Zero-reportee Manager gets 0 stats and unlinked Manager fails closed (403)'
    );

    // =========================================================================
    // 2. LEAVE REPORTS & EXPORTS ISOLATION
    // =========================================================================
    $year = (int)date('Y');
    foreach ([$mgrA1['eid'], $directEmpA['eid'], $indirectEmpA['eid'], $empB1['eid']] as $eid) {
        $db->prepare("
            INSERT INTO leave_balances (employee_id, leave_type_id, year, allocated_days, used_days, remaining_days, created_at, updated_at)
            VALUES (?, ?, ?, 12.00, 0.00, 12.00, NOW(), NOW())
        ")->execute([$eid, $leaveTypeId, $year]);
    }

    $mkLr = function (string $token) use ($leaveTypeId, $today, &$createdLeaveReqs): int {
        $res = apiReq('POST', '/api/leave-requests', $token, [
            'leave_type_id' => $leaveTypeId, 'from_date' => $today, 'to_date' => $today, 'reason' => 'M2 test',
        ]);
        $lid = (int)($res['body']['id'] ?? 0);
        if ($lid > 0) $createdLeaveReqs[] = $lid;
        return $lid;
    };

    $lrMgrA1 = $mkLr($mgrA1['token']);
    $lrDirA  = $mkLr($directEmpA['token']);
    $lrIndA  = $mkLr($indirectEmpA['token']);
    $lrEmpB1 = $mkLr($empB1['token']);

    $resLRepMgr = apiReq('GET', "/api/reports/leave?department_id=$createdDeptId", $mgrA1['token']);
    $repIds = array_map(fn($r) => (int)$r['id'], $resLRepMgr['body']['data'] ?? []);
    assertTrue(
        $resLRepMgr['status'] === 200
        && (int)($resLRepMgr['body']['summary']['total_requests'] ?? -1) === 2
        && in_array($lrDirA, $repIds, true)
        && in_array($lrIndA, $repIds, true)
        && !in_array($lrMgrA1, $repIds, true)
        && !in_array($lrEmpB1, $repIds, true),
        '2a. Manager /api/reports/leave returns direct + indirect reportees only (excludes self & Mgr B)',
        $resLRepMgr
    );

    $resLRepOut = apiReq('GET', "/api/reports/leave?employee_id={$empB1['eid']}", $mgrA1['token']);
    $resLExpOut = apiReq('GET', "/api/reports/leave/export?employee_id={$empB1['eid']}", $mgrA1['token']);
    assertTrue(
        $resLRepOut['status'] === 403 && $resLExpOut['status'] === 403,
        '2b. Manager leave report and CSV export return 403 for out-of-hierarchy employee_id'
    );

    $resLExpMgr = apiReq('GET', "/api/reports/leave/export?department_id=$createdDeptId", $mgrA1['token']);
    $expLines = array_values(array_filter(explode("\n", trim((string)$resLExpMgr['raw']))));
    assertTrue(
        $resLExpMgr['status'] === 200 && count($expLines) === 3, // header + 2 reportees
        '2c. Manager /api/reports/leave/export CSV contains only header + 2 reportee rows'
    );

    $resLRepZero = apiReq('GET', "/api/reports/leave?department_id=$createdDeptId", $zeroMgr['token']);
    $resLExpUnl  = apiReq('GET', "/api/reports/leave/export?department_id=$createdDeptId", $unlinkedMgr['token']);
    $expUnlLines = array_values(array_filter(explode("\n", trim((string)$resLExpUnl['raw']))));
    assertTrue(
        $resLRepZero['status'] === 200 && (int)($resLRepZero['body']['summary']['total_requests'] ?? -1) === 0
        && $resLExpUnl['status'] === 200 && count($expUnlLines) === 1,
        '2d. Zero-reportee & unlinked Manager leave report & CSV export fail closed'
    );

    // =========================================================================
    // 3. SUPER ADMIN, HR ADMIN, HR EXEC & LEAVE APPROVAL PRESERVED
    // =========================================================================
    $resLRepSA  = apiReq('GET', "/api/reports/leave?department_id=$createdDeptId", $superAdmin['token']);
    $resLRepHRA = apiReq('GET', "/api/reports/leave?department_id=$createdDeptId", $hrAdminA['token']);
    $resLRepHRE = apiReq('GET', "/api/reports/leave?department_id=$createdDeptId", $hrExecA['token']);
    $resApprove = apiReq('POST', "/api/leave-requests/$lrDirA/manager-approve", $mgrA1['token'], ['remarks' => 'Mgr ok']);
    assertTrue(
        $resLRepSA['status'] === 200 && (int)($resLRepSA['body']['summary']['total_requests'] ?? 0) === 4
        && $resLRepHRA['status'] === 200 && (int)($resLRepHRA['body']['summary']['total_requests'] ?? 0) === 3
        && $resLRepHRE['status'] === 200 && (int)($resLRepHRE['body']['summary']['total_requests'] ?? 0) === 3
        && $resApprove['status'] === 200,
        '3. Super Admin, HR Admin, HR Executive report scopes and Manager leave approval workflow remain intact'
    );

    // =========================================================================
    // 4. MANAGER SHIFT ROTATIONS ISOLATION
    // =========================================================================
    $resRotSelf = apiReq('GET', "/api/employees/{$mgrA1['eid']}/shift-rotations", $mgrA1['token']);
    $resRotDir  = apiReq('GET', "/api/employees/{$directEmpA['eid']}/shift-rotations", $mgrA1['token']);
    $resRotInd  = apiReq('GET', "/api/employees/{$indirectEmpA['eid']}/shift-rotations", $mgrA1['token']);
    $resRotOut  = apiReq('GET', "/api/employees/{$empB1['eid']}/shift-rotations", $mgrA1['token']);
    $resRotUnl  = apiReq('GET', "/api/employees/{$directEmpA['eid']}/shift-rotations", $unlinkedMgr['token']);

    assertTrue(
        $resRotSelf['status'] === 200
        && $resRotDir['status'] === 200
        && $resRotInd['status'] === 200,
        '4a. Manager views own, direct reportee, and indirect reportee shift rotations (200)'
    );
    assertTrue(
        $resRotOut['status'] === 403 && $resRotUnl['status'] === 403,
        '4b. Manager blocked from other Manager employee shift rotations (403) and unlinked Manager fails closed (403)'
    );

    // =========================================================================
    // 5. MANAGER LEAVE BALANCES ISOLATION
    // =========================================================================
    $resBalSelf = apiReq('GET', "/api/leave-balances?year=$year", $mgrA1['token']);
    $resBalDir  = apiReq('GET', "/api/leave-balances?year=$year&employee_id={$directEmpA['eid']}", $mgrA1['token']);
    $resBalInd  = apiReq('GET', "/api/leave-balances?year=$year&employee_id={$indirectEmpA['eid']}", $mgrA1['token']);
    $resBalOut  = apiReq('GET', "/api/leave-balances?year=$year&employee_id={$empB1['eid']}", $mgrA1['token']);
    $resBalUnlE = apiReq('GET', "/api/leave-balances?year=$year&employee_id={$directEmpA['eid']}", $unlinkedMgr['token']);
    $resBalUnlS = apiReq('GET', "/api/leave-balances?year=$year", $unlinkedMgr['token']);

    assertTrue(
        $resBalSelf['status'] === 200 && count($resBalSelf['body']['data'] ?? []) >= 1
        && $resBalDir['status'] === 200 && count($resBalDir['body']['data'] ?? []) >= 1
        && $resBalInd['status'] === 200 && count($resBalInd['body']['data'] ?? []) >= 1,
        '5a. Manager views own, direct reportee, and indirect reportee leave balances (200)'
    );
    assertTrue(
        $resBalOut['status'] === 403
        && $resBalUnlE['status'] === 403
        && $resBalUnlS['status'] === 200 && empty($resBalUnlS['body']['data']),
        '5b. Manager blocked from outside-hierarchy leave balance (403) and unlinked Manager fails closed'
    );

    // =========================================================================
    // 6. LEAVE TYPES MUTATION RBAC (M9)
    // =========================================================================
    $ltCountBefore = (int)$db->query("SELECT COUNT(*) FROM leave_types")->fetchColumn();
    $resLtGetMgr   = apiReq('GET', '/api/leave-types', $mgrA1['token']);
    $resLtPostMgr  = apiReq('POST', '/api/leave-types', $mgrA1['token'], ['name' => "MgrLT_$suffix", 'default_annual_allocation' => 5]);
    $resLtPutMgr   = apiReq('PUT', "/api/leave-types/$leaveTypeId", $mgrA1['token'], ['name' => "HackedLT_$suffix", 'default_annual_allocation' => 99]);
    $resLtDelMgr   = apiReq('DELETE', "/api/leave-types/$leaveTypeId", $mgrA1['token']);
    $resLtPostEmp  = apiReq('POST', '/api/leave-types', $directEmpA['token'], ['name' => "EmpLT_$suffix", 'default_annual_allocation' => 5]);
    $resLtPutEmp   = apiReq('PUT', "/api/leave-types/$leaveTypeId", $directEmpA['token'], ['name' => "HackedLT2_$suffix", 'default_annual_allocation' => 99]);
    $resLtDelEmp   = apiReq('DELETE', "/api/leave-types/$leaveTypeId", $directEmpA['token']);
    $ltCountAfter  = (int)$db->query("SELECT COUNT(*) FROM leave_types")->fetchColumn();
    assertTrue(
        $resLtGetMgr['status'] === 200
        && $resLtPostMgr['status'] === 403 && $resLtPutMgr['status'] === 403 && $resLtDelMgr['status'] === 403
        && $resLtPostEmp['status'] === 403 && $resLtPutEmp['status'] === 403 && $resLtDelEmp['status'] === 403
        && $ltCountBefore === $ltCountAfter,
        '6a. Manager & Employee denied POST/PUT/DELETE /api/leave-types (403) while GET works (200) and DB unchanged',
        $resLtPostMgr
    );

    $resLtPostHre = apiReq('POST', '/api/leave-types', $hrExecA['token'], ['name' => "HreLT_$suffix", 'default_annual_allocation' => 7]);
    $hreLtId      = (int)($resLtPostHre['body']['data']['id'] ?? 0);
    $resLtPutHra  = apiReq('PUT', "/api/leave-types/$hreLtId", $hrAdminA['token'], ['name' => "HraLT_$suffix", 'default_annual_allocation' => 8]);
    $resLtDelSa   = apiReq('DELETE', "/api/leave-types/$hreLtId", $superAdmin['token']);
    assertTrue(
        $resLtPostHre['status'] === 200 && $hreLtId > 0 && $resLtPutHra['status'] === 200 && $resLtDelSa['status'] === 200,
        '6b. Super Admin, HR Admin, and HR Executive retain leave types POST/PUT/DELETE (200)',
        $resLtPostHre
    );
} finally {
    proc_terminate($serverProc);
    @unlink($routerScript);
    @rmdir($tmpDir);

    if (!empty($createdLeaveReqs)) {
        $in = implode(',', array_map('intval', $createdLeaveReqs));
        $db->exec("DELETE FROM leave_requests WHERE id IN ($in)");
    }
    if (!empty($createdEmps)) {
        $in = implode(',', array_map('intval', $createdEmps));
        $db->exec("DELETE FROM leave_balances WHERE employee_id IN ($in)");
        $db->exec("DELETE FROM attendances WHERE employee_id IN ($in)");
        $db->exec("DELETE FROM employees WHERE id IN ($in)");
    }
    if (!empty($createdUsers)) {
        $in = implode(',', array_map('intval', $createdUsers));
        $db->exec("DELETE FROM notifications WHERE notifiable_id IN ($in)");
        $db->exec("DELETE FROM model_has_roles WHERE model_id IN ($in) AND model_type = 'App\\\\Models\\\\User'");
        $db->exec("DELETE FROM users WHERE id IN ($in)");
    }
    if ($createdDesigId) $db->exec("DELETE FROM designations WHERE id = " . (int)$createdDesigId);
    if ($createdDeptId) $db->exec("DELETE FROM departments WHERE id = " . (int)$createdDeptId);
    if ($createdLeaveTypeId) $db->exec("DELETE FROM leave_types WHERE id = " . (int)$createdLeaveTypeId);
}

echo "\nSUMMARY: Passed=$passed, Failed=$failed\n";
exit($failed > 0 ? 1 : 0);
