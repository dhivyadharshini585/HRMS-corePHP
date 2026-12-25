<?php
declare(strict_types=1);

/**
 * HrExecutiveAttendanceIsolationTest.php
 *
 * Stage 11B: HR Executive Hierarchy Isolation (Attendance, Attendance Corrections, Attendance Reports).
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

$port = 18122;
$tmpDir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'hrms_hre_s11b_' . uniqid();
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

$suffix = 'S11B_' . time();
$createdUsers = [];
$createdEmps = [];
$createdAtts = [];
$createdCorrs = [];
$createdRotations = [];
$createdDeptId = null;
$createdDesigId = null;
$createdShiftId = null;

try {
    // Resolve required roles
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

    // Resolve or create temporary department, designation, and shift
    $deptId = (int)$db->query("SELECT id FROM departments LIMIT 1")->fetchColumn();
    if ($deptId <= 0) {
        $db->prepare("INSERT INTO departments (name, description, created_at, updated_at) VALUES (?, 'S11B', NOW(), NOW())")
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

    $existingShift = $db->query("SELECT id FROM shifts LIMIT 1")->fetchColumn();
    if ($existingShift) {
        $shiftId = (int)$existingShift;
    } else {
        $db->prepare("INSERT INTO shifts (name, start_time, end_time, created_at, updated_at) VALUES (?, '09:00:00', '18:00:00', NOW(), NOW())")
            ->execute(["Shift $suffix"]);
        $createdShiftId = (int)$db->lastInsertId();
        $shiftId = $createdShiftId;
    }

    $mkUser = function (string $code, string $roleName, ?int $managerEmpId, bool $createEmp = true) use (
        $db, $roleIds, $deptId, $desigId, $shiftId, $suffix, &$createdUsers, &$createdEmps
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
                    department_id, designation_id, manager_id, shift_id,
                    employment_status, date_of_joining, created_at, updated_at
                ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, 'Active', CURDATE(), NOW(), NOW())
            ")->execute([
                $uid, $empCode, $code, $suffix, $email,
                $deptId, $desigId, $managerEmpId, $shiftId,
            ]);
            $eid = (int)$db->lastInsertId();
            $createdEmps[] = $eid;
        }

        $token = Auth::generateToken($uid);

        return ['uid' => $uid, 'eid' => $eid, 'token' => $token, 'code' => $code];
    };

    // Hierarchy:
    // superAdmin
    //   ├── hrAdminA -> hrExecA -> directEmpA (direct)
    //   │                       -> mgrA1 -> indirectEmpA (indirect)
    //   ├── hrAdminB -> hrExecB -> empB1
    //   ├── zeroHrExec (linked, no reportees)
    //   ├── unlinkedHrExec (no employee row)
    //   └── managerlessEmp (manager_id = NULL)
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
    $managerlessEmp = $mkUser('MGLS', 'Employee', null);

    // Seed attendance records (today for stats + a distinct past date for clean report assertions)
    $today = date('Y-m-d');
    $mkAtt = function (int $empId, string $date, string $status = 'Present', int $mins = 480) use ($db, &$createdAtts): int {
        $db->prepare("
            INSERT INTO attendances (employee_id, attendance_date, check_in, check_out, working_minutes, status, created_at, updated_at)
            VALUES (?, ?, ?, ?, ?, ?, NOW(), NOW())
        ")->execute([
            $empId,
            $date,
            "$date 09:00:00",
            "$date 17:00:00",
            $mins,
            $status,
        ]);
        $aid = (int)$db->lastInsertId();
        $createdAtts[] = $aid;
        return $aid;
    };

    $attHrExecA     = $mkAtt($hrExecA['eid'], $today);
    $attDirectA     = $mkAtt($directEmpA['eid'], $today);
    $attMgrA1       = $mkAtt($mgrA1['eid'], $today);
    $yesterday = date('Y-m-d', strtotime('-1 day'));
    $attDirectAPast   = $mkAtt($directEmpA['eid'], $yesterday);
    $attIndirectAPast = $mkAtt($indirectEmpA['eid'], $yesterday);
    $attIndirectA   = $mkAtt($indirectEmpA['eid'], $today);
    $attEmpB1       = $mkAtt($empB1['eid'], $today);
    $attManagerless = $mkAtt($managerlessEmp['eid'], $today);

    // =========================================================================
    // PART 1: ATTENDANCE & SHIFTS ISOLATION
    // =========================================================================

    // 1. /api/attendance/today: self today_attendance + scoped stats (3 reportees: directEmpA, mgrA1, indirectEmpA)
    $resToday = apiReq('GET', '/api/attendance/today', $hrExecA['token']);
    assertTrue(
        $resToday['status'] === 200
        && (int)($resToday['body']['today_attendance']['employee_id'] ?? 0) === $hrExecA['eid']
        && (int)($resToday['body']['stats']['total'] ?? -1) === 3,
        '1. HR Exec A /api/attendance/today preserves self attendance and scopes stats to 3 reportees',
        $resToday
    );

    // 2. Zero-reportee and unlinked HR Exec /api/attendance/today stats are 0
    $resZeroToday = apiReq('GET', '/api/attendance/today', $zeroHrExec['token']);
    assertTrue(
        $resZeroToday['status'] === 200 && (int)($resZeroToday['body']['stats']['total'] ?? -1) === 0,
        '2a. Zero-reportee HR Exec /api/attendance/today stats total is 0',
        $resZeroToday
    );
    $resUnlinkedToday = apiReq('GET', '/api/attendance/today', $unlinkedHrExec['token']);
    assertTrue(
        $resUnlinkedToday['status'] === 403,
        '2b. Unlinked HR Exec /api/attendance/today fails closed (403)',
        $resUnlinkedToday
    );

    // 3. /api/attendance/team-employees: direct + indirect reportees only (excludes self and B hierarchy)
    $resTeam = apiReq('GET', '/api/attendance/team-employees', $hrExecA['token']);
    $teamIds = array_map('intval', array_column($resTeam['body']['data'] ?? [], 'id'));
    sort($teamIds);
    $expectedTeam = [$directEmpA['eid'], $mgrA1['eid'], $indirectEmpA['eid']];
    sort($expectedTeam);
    assertTrue(
        $resTeam['status'] === 200 && $teamIds === $expectedTeam,
        '3. HR Exec A /api/attendance/team-employees lists direct & indirect reportees only',
        $resTeam
    );

    // 4. Zero-reportee and unlinked HR Exec /api/attendance/team-employees fail closed
    $resZeroTeam = apiReq('GET', '/api/attendance/team-employees', $zeroHrExec['token']);
    $resUnlinkedTeam = apiReq('GET', '/api/attendance/team-employees', $unlinkedHrExec['token']);
    assertTrue(
        $resZeroTeam['status'] === 200 && empty($resZeroTeam['body']['data'])
        && $resUnlinkedTeam['status'] === 200 && empty($resUnlinkedTeam['body']['data']),
        '4. Zero-reportee & unlinked HR Exec /api/attendance/team-employees return empty list'
    );

    // 5. /api/attendance: scoped to reportees, preserves scope=mine, blocks out-of-hierarchy employee_id
    $resAttList = apiReq('GET', '/api/attendance?per_page=100', $hrExecA['token']);
    $attEmpIds = array_values(array_unique(array_map('intval', array_column($resAttList['body']['data'] ?? [], 'employee_id'))));
    sort($attEmpIds);
    assertTrue(
        $resAttList['status'] === 200
        && $attEmpIds === $expectedTeam
        && !in_array($hrExecA['eid'], $attEmpIds, true)
        && !in_array($empB1['eid'], $attEmpIds, true),
        '5a. HR Exec A /api/attendance lists reportees only (excludes self and HR Exec B hierarchy)',
        $resAttList
    );

    $resAttMine = apiReq('GET', '/api/attendance?scope=mine', $hrExecA['token']);
    $mineEmpIds = array_values(array_unique(array_map('intval', array_column($resAttMine['body']['data'] ?? [], 'employee_id'))));
    assertTrue(
        $resAttMine['status'] === 200 && $mineEmpIds === [$hrExecA['eid']],
        '5b. HR Exec A /api/attendance?scope=mine preserves own attendance self-service',
        $resAttMine
    );

    $resAttOut = apiReq('GET', '/api/attendance?employee_id=' . $empB1['eid'], $hrExecA['token']);
    assertTrue(
        $resAttOut['status'] === 403,
        '5c. HR Exec A /api/attendance with out-of-hierarchy employee_id returns 403',
        $resAttOut
    );

    $resZeroAtt = apiReq('GET', '/api/attendance', $zeroHrExec['token']);
    $resUnlinkedAtt = apiReq('GET', '/api/attendance', $unlinkedHrExec['token']);
    assertTrue(
        $resZeroAtt['status'] === 200 && empty($resZeroAtt['body']['data'])
        && $resUnlinkedAtt['status'] === 200 && empty($resUnlinkedAtt['body']['data']),
        '5d. Zero-reportee & unlinked HR Exec /api/attendance return empty list'
    );

    // 6. Shift assignment & shift rotations authorization
    $resAssignIn = apiReq('POST', "/api/employees/{$indirectEmpA['eid']}/assign-shift", $hrExecA['token'], ['shift_id' => $shiftId]);
    $resAssignOut = apiReq('POST', "/api/employees/{$empB1['eid']}/assign-shift", $hrExecA['token'], ['shift_id' => $shiftId]);
    $resAssignSelf = apiReq('POST', "/api/employees/{$hrExecA['eid']}/assign-shift", $hrExecA['token'], ['shift_id' => $shiftId]);
    assertTrue(
        $resAssignIn['status'] === 200 && $resAssignOut['status'] === 403 && $resAssignSelf['status'] === 403,
        '6a. HR Exec A assign-shift allowed for reportee, blocked (403) for out-of-hierarchy and self'
    );

    $resRotCreateIn = apiReq('POST', "/api/employees/{$indirectEmpA['eid']}/shift-rotations", $hrExecA['token'], [
        'shift_id' => $shiftId, 'start_date' => $today, 'end_date' => $today,
    ]);
    $resRotCreateOut = apiReq('POST', "/api/employees/{$empB1['eid']}/shift-rotations", $hrExecA['token'], [
        'shift_id' => $shiftId, 'start_date' => $today, 'end_date' => $today,
    ]);
    assertTrue(
        $resRotCreateIn['status'] === 200 && $resRotCreateOut['status'] === 403,
        '6b. HR Exec A POST shift-rotations allowed for reportee, blocked (403) for out-of-hierarchy'
    );

    $resRotViewSelf = apiReq('GET', "/api/employees/{$hrExecA['eid']}/shift-rotations", $hrExecA['token']);
    $resRotViewIn = apiReq('GET', "/api/employees/{$indirectEmpA['eid']}/shift-rotations", $hrExecA['token']);
    $resRotViewOut = apiReq('GET', "/api/employees/{$empB1['eid']}/shift-rotations", $hrExecA['token']);
    assertTrue(
        $resRotViewSelf['status'] === 200 && $resRotViewIn['status'] === 200 && $resRotViewOut['status'] === 403,
        '6c. HR Exec A GET shift-rotations allowed for self & reportee, blocked (403) for out-of-hierarchy'
    );

    // Create a rotation on empB1 (as Super Admin) and on indirectEmpA, test DELETE authorization
    $rotIdIn = (int)($resRotViewIn['body']['data'][0]['id'] ?? 0);
    $resRotCreateB = apiReq('POST', "/api/employees/{$empB1['eid']}/shift-rotations", $superAdmin['token'], [
        'shift_id' => $shiftId, 'start_date' => $today, 'end_date' => $today,
    ]);
    $resRotViewB = apiReq('GET', "/api/employees/{$empB1['eid']}/shift-rotations", $superAdmin['token']);
    $rotIdB = (int)($resRotViewB['body']['data'][0]['id'] ?? 0);
    if ($rotIdB > 0) {
        $createdRotations[] = $rotIdB;
    }

    $resDelOut = apiReq('DELETE', "/api/shift-rotations/{$rotIdB}", $hrExecA['token']);
    $resDelIn = apiReq('DELETE', "/api/shift-rotations/{$rotIdIn}", $hrExecA['token']);
    assertTrue(
        $rotIdB > 0 && $rotIdIn > 0 && $resDelOut['status'] === 403 && $resDelIn['status'] === 200,
        '6d. HR Exec A DELETE shift-rotation blocked (403) for out-of-hierarchy, allowed (200) for reportee'
    );

    // =========================================================================
    // PART 2: ATTENDANCE REPORTS & EXPORTS
    // =========================================================================

    $resRepA = apiReq('GET', "/api/reports/attendance?date_from=$today&date_to=$today", $hrExecA['token']);
    $repCodes = array_column(array_column($resRepA['body']['data'] ?? [], 'employee'), 'employee_code');
    assertTrue(
        $resRepA['status'] === 200
        && count($repCodes) === 3
        && !in_array($hrExecA['eid'], array_column($resRepA['body']['data'] ?? [], 'employee_id'), true),
        '7a. HR Exec A /api/reports/attendance scoped to 3 reportees only',
        $resRepA
    );

    $resRepOut = apiReq('GET', "/api/reports/attendance?employee_id={$empB1['eid']}", $hrExecA['token']);
    $resExpOut = apiReq('GET', "/api/reports/attendance/export?employee_id={$empB1['eid']}", $hrExecA['token']);
    assertTrue(
        $resRepOut['status'] === 403 && $resExpOut['status'] === 403,
        '7b. HR Exec A report and CSV export return 403 for out-of-hierarchy employee_id'
    );

    $resExpA = apiReq('GET', "/api/reports/attendance/export?date_from=$today&date_to=$today", $hrExecA['token']);
    $expLines = array_values(array_filter(explode("\n", trim((string)$resExpA['raw']))));
    assertTrue(
        $resExpA['status'] === 200 && count($expLines) === 4, // 1 header + 3 reportees
        '7c. HR Exec A /api/reports/attendance/export CSV contains only header + 3 reportees'
    );

    $resRepZero = apiReq('GET', "/api/reports/attendance?date_from=$today&date_to=$today", $zeroHrExec['token']);
    $resExpZero = apiReq('GET', "/api/reports/attendance/export?date_from=$today&date_to=$today", $zeroHrExec['token']);
    $expZeroLines = array_values(array_filter(explode("\n", trim((string)$resExpZero['raw']))));
    assertTrue(
        $resRepZero['status'] === 200 && (int)($resRepZero['body']['total'] ?? -1) === 0
        && $resExpZero['status'] === 200 && count($expZeroLines) === 1,
        '7d. Zero-reportee HR Exec report & CSV export fail closed with empty data / header-only CSV'
    );

    // =========================================================================
    // PART 3: ATTENDANCE CORRECTIONS SECURITY & DYNAMIC WORKFLOW
    // =========================================================================

    $mkCorr = function (int $empId, int $attId, string $status, ?int $approverId, ?string $escalatedTo = null) use ($db, $today, &$createdCorrs): int {
        $db->prepare("
            INSERT INTO attendance_corrections (
                attendance_id, employee_id, current_approver_id,
                requested_check_in, requested_check_out, reason,
                status, escalated_to, created_at, updated_at
            ) VALUES (?, ?, ?, ?, ?, 'Stage 11B test correction', ?, ?, NOW(), NOW())
        ")->execute([
            $attId, $empId, $approverId,
            "$today 09:05:00", "$today 17:30:00",
            $status, $escalatedTo,
        ]);
        $cid = (int)$db->lastInsertId();
        $createdCorrs[] = $cid;
        return $cid;
    };

    // A) Dynamic chain: indirectEmpA -> mgrA1 -> hrExecA -> hrAdminA
    $corrDyn = $mkCorr($indirectEmpA['eid'], $attIndirectA, 'Pending', $mgrA1['eid']);

    // B) Escalated to HR Admin A (employee is in HR Exec A hierarchy, but Escalated -> HR Admin A!)
    $corrEscA = $mkCorr($directEmpA['eid'], $attDirectA, 'Escalated', $hrAdminA['eid'], 'HR Admin');

    // C) Out-of-hierarchy correction (empB1 assigned to hrExecB)
    $corrOutB = $mkCorr($empB1['eid'], $attEmpB1, 'Pending', $hrExecB['eid']);

    // D) Legacy unassigned (current_approver_id = NULL) cases:
    //    - Direct reportee (directEmpA, manager = hrExecA) -> actionable
    //    - Indirect reportee (indirectEmpA, manager = mgrA1) -> NOT actionable
    //    - target_is_manager = 1 (mgrA1, manager = hrExecA) -> NOT actionable
    //    - managerless (managerlessEmp, manager = NULL) -> NOT actionable
    $corrLegDirect      = $mkCorr($directEmpA['eid'], $attDirectAPast, 'Pending', null);
    $corrLegIndirect    = $mkCorr($indirectEmpA['eid'], $attIndirectAPast, 'Pending', null);
    $corrLegMgr         = $mkCorr($mgrA1['eid'], $attMgrA1, 'Pending', null);
    $corrLegManagerless = $mkCorr($managerlessEmp['eid'], $attManagerless, 'Pending', null);

    // 8. Pending queue check for HR Exec A
    $resQueue = apiReq('GET', '/api/attendance/corrections/pending', $hrExecA['token']);
    $qIds = array_map('intval', array_column($resQueue['body']['data'] ?? [], 'id'));
    assertTrue(
        $resQueue['status'] === 200
        && in_array($corrLegDirect, $qIds, true)
        && !in_array($corrDyn, $qIds, true)
        && !in_array($corrEscA, $qIds, true)
        && !in_array($corrOutB, $qIds, true)
        && !in_array($corrLegIndirect, $qIds, true)
        && !in_array($corrLegMgr, $qIds, true)
        && !in_array($corrLegManagerless, $qIds, true),
        '8a. HR Exec A pending queue shows only actionable assigned/legacy-direct requests (excludes Escalated, Manager-stage, out-of-hierarchy, indirect legacy, target_is_manager, managerless)',
        $resQueue
    );

    $resEscQueue = apiReq('GET', '/api/attendance/corrections/pending?status=Escalated', $hrExecA['token']);
    assertTrue(
        $resEscQueue['status'] === 200 && empty($resEscQueue['body']['data']),
        '8b. HR Exec A ?status=Escalated queue is empty'
    );

    // 9. Detail view authorization
    $resDetIn = apiReq('GET', "/api/attendance/corrections/$corrDyn", $hrExecA['token']);
    $resDetOut = apiReq('GET', "/api/attendance/corrections/$corrOutB", $hrExecA['token']);
    assertTrue(
        $resDetIn['status'] === 200 && $resDetOut['status'] === 403,
        '9. HR Exec A GET correction detail allowed for reportee, blocked (403) for out-of-hierarchy'
    );

    // 10. Escalated request assigned to HR Admin CANNOT be approved or rejected by HR Exec A
    $resEscApp = apiReq('PUT', "/api/attendance/corrections/$corrEscA/approve", $hrExecA['token'], ['remarks' => 'Attempt']);
    $resEscRej = apiReq('PUT', "/api/attendance/corrections/$corrEscA/reject", $hrExecA['token'], ['remarks' => 'Attempt reject']);
    assertTrue(
        $resEscApp['status'] === 403 && $resEscRej['status'] === 403,
        '10. Escalated request assigned to HR Admin cannot be approved or rejected by HR Exec A (403)'
    );

    // 11. Legacy unassigned restrictions
    $resLegIndApp = apiReq('PUT', "/api/attendance/corrections/$corrLegIndirect/approve", $hrExecA['token'], ['remarks' => 'Bypass']);
    $resLegMgrApp = apiReq('PUT', "/api/attendance/corrections/$corrLegMgr/approve", $hrExecA['token'], ['remarks' => 'Mgr bypass']);
    $resLegMlsApp = apiReq('PUT', "/api/attendance/corrections/$corrLegManagerless/approve", $hrExecA['token'], ['remarks' => 'Mls bypass']);
    assertTrue(
        $resLegIndApp['status'] === 403 && $resLegMgrApp['status'] === 403 && $resLegMlsApp['status'] === 403,
        '11a. Legacy indirect, target_is_manager, and managerless requests blocked for HR Exec A (403)'
    );

    $resLegDirApp = apiReq('PUT', "/api/attendance/corrections/$corrLegDirect/approve", $hrExecA['token'], ['remarks' => 'Direct legacy ok']);
    assertTrue(
        $resLegDirApp['status'] === 200,
        '11b. Legacy direct-reportee Pending request can be processed by HR Exec A (200)',
        $resLegDirApp
    );

    // 12. Dynamic approval chain: mgrA1 -> hrExecA -> hrAdminA
    $resBypassMgr = apiReq('PUT', "/api/attendance/corrections/$corrDyn/approve", $hrExecA['token'], ['remarks' => 'Bypass mgr']);
    assertTrue(
        $resBypassMgr['status'] === 403,
        '12a. HR Exec A cannot bypass intermediate Manager on dynamic Pending request (403)'
    );

    $resMgrFwd = apiReq('PUT', "/api/attendance/corrections/$corrDyn/approve", $mgrA1['token'], ['remarks' => 'Mgr ok']);
    $rowAfterMgr = $db->query("SELECT status, current_approver_id FROM attendance_corrections WHERE id = $corrDyn")->fetch();
    assertTrue(
        $resMgrFwd['status'] === 200
        && $rowAfterMgr['status'] === 'Stage Approved'
        && (int)$rowAfterMgr['current_approver_id'] === $hrExecA['eid'],
        '12b. Manager approval forwards to HR Exec A with Stage Approved',
        $resMgrFwd
    );

    $resHreFwd = apiReq('PUT', "/api/attendance/corrections/$corrDyn/approve", $hrExecA['token'], ['remarks' => 'HRE ok']);
    $rowAfterHre = $db->query("SELECT status, current_approver_id FROM attendance_corrections WHERE id = $corrDyn")->fetch();
    assertTrue(
        $resHreFwd['status'] === 200
        && $rowAfterHre['status'] === 'Stage Approved'
        && (int)$rowAfterHre['current_approver_id'] === $hrAdminA['eid'],
        '12c. HR Exec A approval forwards to HR Admin A with Stage Approved (not final Approved)',
        $resHreFwd
    );

    $resHraFinal = apiReq('PUT', "/api/attendance/corrections/$corrDyn/approve", $hrAdminA['token'], ['remarks' => 'HRA final']);
    $rowAfterHra = $db->query("SELECT status FROM attendance_corrections WHERE id = $corrDyn")->fetch();
    assertTrue(
        $resHraFinal['status'] === 200 && $rowAfterHra['status'] === 'Approved',
        '12d. HR Admin A performs final approval (Approved)',
        $resHraFinal
    );

    // 13. HR Admin A can still approve Escalated request in own hierarchy, Super Admin retains org-wide access
    $resHraEsc = apiReq('PUT', "/api/attendance/corrections/$corrEscA/approve", $hrAdminA['token'], ['remarks' => 'HRA esc ok']);
    $resSaTeam = apiReq('GET', '/api/attendance/team-employees', $superAdmin['token']);
    assertTrue(
        $resHraEsc['status'] === 200 && $resSaTeam['status'] === 200 && count($resSaTeam['body']['data'] ?? []) >= 10,
        '13. HR Admin Escalated approval and Super Admin org-wide access remain intact'
    );
} finally {
    proc_terminate($serverProc);
    @unlink($routerScript);
    @rmdir($tmpDir);

    // Clean up synthetic test records in reverse dependency order
    if (!empty($createdCorrs)) {
        $in = implode(',', array_map('intval', $createdCorrs));
        $db->exec("DELETE FROM attendance_correction_history WHERE correction_id IN ($in)");
        $db->exec("DELETE FROM attendance_corrections WHERE id IN ($in)");
    }
    if (!empty($createdRotations)) {
        $in = implode(',', array_map('intval', $createdRotations));
        $db->exec("DELETE FROM employee_shift_rotations WHERE id IN ($in)");
    }
    if (!empty($createdEmps)) {
        $in = implode(',', array_map('intval', $createdEmps));
        $db->exec("DELETE FROM employee_shift_rotations WHERE employee_id IN ($in)");
        $db->exec("DELETE FROM attendances WHERE employee_id IN ($in)");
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
    if ($createdShiftId) {
        $db->exec("DELETE FROM shifts WHERE id = " . (int)$createdShiftId);
    }
}

echo "\nSUMMARY: Passed=$passed, Failed=$failed\n";
exit($failed > 0 ? 1 : 0);
