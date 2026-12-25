<?php
declare(strict_types=1);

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

require_once "$backendDir/core/Router.php";
require_once "$backendDir/core/Auth.php";

function assertDyn(bool $cond, string $label): void {
    if (!$cond) {
        throw new RuntimeException("FAIL [$label]");
    }
    echo "PASS [$label]\n";
}

function callDyn(string $method, string $uri, int $userId, array $payload = []): array {
    global $backendDir, $dbHost, $dbPort, $testDbName, $dbUser, $dbPass;
    $phpExe = defined('PHP_BINARY') && PHP_BINARY ? PHP_BINARY : 'php';
    $tmpDir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'hrms_dyn_runners';
    if (!is_dir($tmpDir)) @mkdir($tmpDir, 0777, true);
    $script = $tmpDir . DIRECTORY_SEPARATOR . uniqid('dyn_', true) . '.php';

    $cfg = ['host' => $dbHost, 'port' => $dbPort, 'db' => $testDbName, 'user' => $dbUser, 'pass' => $dbPass];
    $code = '<?php
        $cfg = ' . var_export($cfg, true) . ';
        $subDb = new PDO("mysql:host={$cfg[\'host\']};port={$cfg[\'port\']};dbname={$cfg[\'db\']};charset=utf8mb4", $cfg["user"], $cfg["pass"], [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC
        ]);
        require_once ' . var_export(__DIR__ . '/TestConnectionBridge.php', true) . ';
        TestConnectionBridge::injectAndVerify($subDb, $cfg["db"]);
        require_once ' . var_export("$backendDir/core/Router.php", true) . ';
        require_once ' . var_export("$backendDir/core/Auth.php", true) . ';
        $_SERVER["HTTP_AUTHORIZATION"] = "Bearer " . Auth::generateToken(' . (int)$userId . ');
        $GLOBALS["input"] = ' . var_export($payload, true) . ';
        require_once ' . var_export("$backendDir/routes_organization.php", true) . ';
        require_once ' . var_export("$backendDir/routes_notifications.php", true) . ';
        if (!function_exists("resolveHrAdminHierarchyScope")) {
            function resolveHrAdminHierarchyScope(PDO $db, array $caller): ?array {
                $roles = $caller["roles"] ?? [];
                if (!empty($caller["role"]) && !in_array($caller["role"], $roles, true)) { $roles[] = $caller["role"]; }
                if (in_array("Super Admin", $roles, true) || !in_array("HR Admin", $roles, true)) { return null; }
                $callerEmpId = !empty($caller["employee_id"]) ? (int)$caller["employee_id"] : 0;
                $teamIds = ($callerEmpId > 0 && function_exists("getEmployeeDescendantIds"))
                    ? array_values(array_filter(array_unique(array_map("intval", getEmployeeDescendantIds($db, $callerEmpId))), fn($id) => $id !== $callerEmpId))
                    : [];
                return ["is_hr_admin" => true, "caller_emp_id" => $callerEmpId, "team_ids" => $teamIds];
            }
        }
        if (!function_exists("authorizeHrAdminTargetEmployee")) {
            function authorizeHrAdminTargetEmployee(PDO $db, array $caller, int $targetEmpId, bool $allowSelf = false): array {
                $scope = resolveHrAdminHierarchyScope($db, $caller);
                if ($scope === null) return ["ok" => true];
                if ($scope["caller_emp_id"] <= 0 || $targetEmpId <= 0) return ["ok" => false, "status" => 403, "message" => "Unauthorized"];
                if ($allowSelf && $targetEmpId === $scope["caller_emp_id"]) return ["ok" => true];
                if (!in_array($targetEmpId, $scope["team_ids"], true)) return ["ok" => false, "status" => 403, "message" => "Unauthorized"];
                return ["ok" => true];
            }
        }
        require_once ' . var_export("$backendDir/routes_attendance_corrections.php", true) . ';
        $parsed = parse_url(' . var_export($uri, true) . ');
        if (!empty($parsed["query"])) parse_str($parsed["query"], $_GET);
        ob_start();
        Router::run(' . var_export($method, true) . ', $parsed["path"] ?? ' . var_export($uri, true) . ');
        $out = ob_get_clean();
        echo json_encode(["code" => http_response_code() ?: 200, "body" => json_decode((string)$out, true) ?: [], "raw" => $out]);
    ';
    file_put_contents($script, $code);
    try {
        $out = shell_exec(escapeshellarg($phpExe) . ' ' . escapeshellarg($script));
    } finally {
        @unlink($script);
    }
    $res = json_decode((string)$out, true);
    return is_array($res) ? $res : ['code' => 0, 'body' => [], 'raw' => $out];
}

$synUsers = [];
$synEmps = [];
$synAtts = [];
$synCorrs = [];
$preNotifIds = [];

// Ensure notifications table exists in test DB
$hasNotifTable = (int)$db->query("SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = '$testDbName' AND TABLE_NAME = 'notifications'")->fetchColumn();
if ($hasNotifTable) {
    $preNotifIds = array_flip($db->query("SELECT id FROM notifications")->fetchAll(PDO::FETCH_COLUMN));
}

try {
    $rolesMap = $db->query("SELECT name, id FROM roles")->fetchAll(PDO::FETCH_KEY_PAIR);

    $mk = function (string $code, string $roleName, ?int $mgrEmpId) use ($db, $rolesMap, &$synUsers, &$synEmps): array {
        $email = strtolower($code) . '@dynacorr.local';
        $db->prepare("INSERT INTO users (name, email, password, created_at, updated_at) VALUES (?, ?, 'hash', NOW(), NOW())")->execute([$code, $email]);
        $uid = (int)$db->lastInsertId();
        $synUsers[] = $uid;
        $db->prepare("INSERT INTO model_has_roles (role_id, model_type, model_id) VALUES (?, 'App\\\\Models\\\\User', ?)")->execute([(int)$rolesMap[$roleName], $uid]);

        $db->prepare("INSERT INTO employees (user_id, employee_code, first_name, last_name, email, date_of_joining, manager_id, employment_status, created_at, updated_at) VALUES (?, ?, ?, 'DynCorr', ?, '2026-01-01', ?, 'Active', NOW(), NOW())")
           ->execute([$uid, $code, $code, $email, $mgrEmpId]);
        $eid = (int)$db->lastInsertId();
        $synEmps[] = $eid;
        return ['uid' => $uid, 'eid' => $eid];
    };

    $mkAtt = function (int $empId, string $date) use ($db, &$synAtts): int {
        $db->prepare("INSERT INTO attendances (employee_id, attendance_date, check_in, check_out, working_minutes, status, created_at, updated_at) VALUES (?, ?, ?, ?, 420, 'Present', NOW(), NOW())")
           ->execute([$empId, $date, "$date 10:00:00", "$date 17:00:00"]);
        $aid = (int)$db->lastInsertId();
        $synAtts[] = $aid;
        return $aid;
    };

    $sa   = $mk('DC_SA', 'Super Admin', null);
    $hrA  = $mk('DC_HRA', 'HR Admin', $sa['eid']);
    $hrB  = $mk('DC_HRB', 'HR Admin', $sa['eid']);

    // A: 4-level (Emp -> Mgr -> HR Exec -> HR Admin A)
    $hreA = $mk('DC_HREA', 'HR Executive', $hrA['eid']);
    $mgrA = $mk('DC_MGRA', 'Manager', $hreA['eid']);
    $emp4 = $mk('DC_EMP4', 'Employee', $mgrA['eid']);

    // C: Emp -> HR Exec -> HR Admin A
    $empHre = $mk('DC_EMPHRE', 'Employee', $hreA['eid']);

    // D: Emp -> HR Admin A directly
    $empDirHr = $mk('DC_EMPHRA', 'Employee', $hrA['eid']);

    // H: Emp under HR Admin B
    $empB = $mk('DC_EMPB', 'Employee', $hrB['eid']);

    // I: Emp -> MgrNoHr (no HR Admin above)
    $mgrNoHr = $mk('DC_MGRNOHR', 'Manager', null);
    $empNoHr = $mk('DC_EMPNOHR', 'Employee', $mgrNoHr['eid']);

    // J: Cycle EmpCyc1 <-> EmpCyc2
    $cyc1 = $mk('DC_CYC1', 'Employee', null);
    $cyc2 = $mk('DC_CYC2', 'Employee', $cyc1['eid']);
    $db->prepare("UPDATE employees SET manager_id = ? WHERE id = ?")->execute([$cyc2['eid'], $cyc1['eid']]);

    // A. Full 4-level flow: Emp4 -> MgrA -> HreA -> HrA
    $att4 = $mkAtt($emp4['eid'], '2026-11-01');
    $sub4 = callDyn('POST', '/api/attendance/corrections', $emp4['uid'], [
        'attendance_id' => $att4, 'requested_check_in' => '2026-11-01 09:00:00', 'requested_check_out' => '2026-11-01 18:00:00', 'reason' => '4-stage test'
    ]);
    $c4 = (int)($sub4['body']['data']['id'] ?? 0);
    if ($c4) $synCorrs[] = $c4;
    assertDyn($sub4['code'] === 201 && (int)$sub4['body']['data']['current_approver_id'] === $mgrA['eid'], "A1. Submit assigns to immediate Manager");

    // Skipping check: HR Exec & HR Admin cannot approve at Manager stage
    assertDyn(callDyn('PUT', "/api/attendance/corrections/$c4/approve", $hreA['uid'])['code'] === 403, "L1. HR Exec cannot skip Manager stage (403)");
    assertDyn(callDyn('PUT', "/api/attendance/corrections/$c4/approve", $hrA['uid'])['code'] === 403, "L2. HR Admin cannot skip Manager/HR Exec stages (403)");

    // Stage 1: Manager approves -> forwards to HR Exec
    $s1 = callDyn('PUT', "/api/attendance/corrections/$c4/approve", $mgrA['uid'], ['remarks' => 'Mgr ok']);
    assertDyn($s1['code'] === 200 && $s1['body']['data']['status'] === 'Stage Approved' && (int)$s1['body']['data']['current_approver_id'] === $hreA['eid'], "A2. Manager approves -> Stage Approved, forwarded to HR Exec");
    $live4 = $db->query("SELECT working_minutes FROM attendances WHERE id = $att4")->fetchColumn();
    assertDyn((int)$live4 === 420, "M1. Live attendance unchanged after Manager intermediate approval");

    // Duplicate active request blocked during Stage Approved
    $dup = callDyn('POST', '/api/attendance/corrections', $emp4['uid'], [
        'attendance_id' => $att4, 'requested_check_in' => '2026-11-01 09:00:00', 'requested_check_out' => '2026-11-01 18:00:00', 'reason' => 'Dup test'
    ]);
    assertDyn($dup['code'] === 409, "K1. Duplicate active request blocked during Stage Approved (409)");

    // Stage 2: HR Exec approves -> forwards to HR Admin
    $s2 = callDyn('PUT', "/api/attendance/corrections/$c4/approve", $hreA['uid'], ['remarks' => 'HRE ok']);
    assertDyn($s2['code'] === 200 && $s2['body']['data']['status'] === 'Stage Approved' && (int)$s2['body']['data']['current_approver_id'] === $hrA['eid'], "A3. HR Exec approves -> Stage Approved, forwarded to HR Admin");
    $live4b = $db->query("SELECT working_minutes FROM attendances WHERE id = $att4")->fetchColumn();
    assertDyn((int)$live4b === 420, "M2. Live attendance unchanged after HR Exec intermediate approval");

    // HR Admin B cannot approve HR Admin A's request
    assertDyn(callDyn('PUT', "/api/attendance/corrections/$c4/approve", $hrB['uid'])['code'] === 403, "H1. HR Admin B blocked from HR Admin A's request (403)");

    // Stage 3: HR Admin A final approves
    $s3 = callDyn('PUT', "/api/attendance/corrections/$c4/approve", $hrA['uid'], ['remarks' => 'Final ok']);
    assertDyn($s3['code'] === 200 && $s3['body']['data']['status'] === 'Approved' && (float)$s3['body']['data']['working_hours'] === 9.0, "A4. HR Admin final approves -> Approved (9.00 hrs)");
    $live4c = $db->query("SELECT working_minutes FROM attendances WHERE id = $att4")->fetchColumn();
    assertDyn((int)$live4c === 540, "M3. Live attendance updated only after final HR Admin approval (540 min)");

    $histActions = $db->query("SELECT action FROM attendance_correction_history WHERE correction_id = $c4 ORDER BY id ASC")->fetchAll(PDO::FETCH_COLUMN);
    assertDyn($histActions === ['submitted', 'stage_approved', 'stage_approved', 'approved'], "O1. Complete 4-stage audit history recorded");

    // C. Employee -> HR Executive -> HR Admin
    $attHre = $mkAtt($empHre['eid'], '2026-11-02');
    $subHre = callDyn('POST', '/api/attendance/corrections', $empHre['uid'], [
        'attendance_id' => $attHre, 'requested_check_in' => '2026-11-02 09:00:00', 'requested_check_out' => '2026-11-02 18:00:00', 'reason' => 'HRE chain'
    ]);
    $cHre = (int)($subHre['body']['data']['id'] ?? 0);
    if ($cHre) $synCorrs[] = $cHre;
    assertDyn((int)$subHre['body']['data']['current_approver_id'] === $hreA['eid'], "C1. Assigned to HR Exec");
    $hreFwd = callDyn('PUT', "/api/attendance/corrections/$cHre/approve", $hreA['uid']);
    assertDyn($hreFwd['body']['data']['status'] === 'Stage Approved' && (int)$hreFwd['body']['data']['current_approver_id'] === $hrA['eid'], "C2. HR Exec forwards to HR Admin (not final)");
    $hraFin = callDyn('PUT', "/api/attendance/corrections/$cHre/approve", $hrA['uid']);
    assertDyn($hraFin['body']['data']['status'] === 'Approved', "C3. HR Admin finalizes");

    // D. Employee -> HR Admin directly
    $attDir = $mkAtt($empDirHr['eid'], '2026-11-03');
    $subDir = callDyn('POST', '/api/attendance/corrections', $empDirHr['uid'], [
        'attendance_id' => $attDir, 'requested_check_in' => '2026-11-03 09:00:00', 'requested_check_out' => '2026-11-03 18:00:00', 'reason' => 'Direct HR Admin'
    ]);
    $cDir = (int)($subDir['body']['data']['id'] ?? 0);
    if ($cDir) $synCorrs[] = $cDir;
    $dirFin = callDyn('PUT', "/api/attendance/corrections/$cDir/approve", $hrA['uid']);
    assertDyn($dirFin['code'] === 200 && $dirFin['body']['data']['status'] === 'Approved', "D1. Direct HR Admin reportee approved in single stage");

    // E & F. Intermediate rejection & Final HR Admin rejection + Super Admin override
    $attRej = $mkAtt($emp4['eid'], '2026-11-04');
    $subRej = callDyn('POST', '/api/attendance/corrections', $emp4['uid'], [
        'attendance_id' => $attRej, 'requested_check_in' => '2026-11-04 09:00:00', 'requested_check_out' => '2026-11-04 18:00:00', 'reason' => 'Reject test'
    ]);
    $cRej = (int)($subRej['body']['data']['id'] ?? 0);
    if ($cRej) $synCorrs[] = $cRej;
    callDyn('PUT', "/api/attendance/corrections/$cRej/approve", $mgrA['uid']);
    $rejHre = callDyn('PUT', "/api/attendance/corrections/$cRej/reject", $hreA['uid'], ['remarks' => 'Rejected at intermediate stage']);
    assertDyn($rejHre['code'] === 200 && $rejHre['body']['data']['status'] === 'Rejected', "E1. Intermediate HR Exec rejection succeeds");

    $attRej2 = $mkAtt($emp4['eid'], '2026-11-05');
    $subRej2 = callDyn('POST', '/api/attendance/corrections', $emp4['uid'], [
        'attendance_id' => $attRej2, 'requested_check_in' => '2026-11-05 09:00:00', 'requested_check_out' => '2026-11-05 18:00:00', 'reason' => 'Override test'
    ]);
    $cRej2 = (int)($subRej2['body']['data']['id'] ?? 0);
    if ($cRej2) $synCorrs[] = $cRej2;
    callDyn('PUT', "/api/attendance/corrections/$cRej2/approve", $mgrA['uid']);
    $saOv = callDyn('PUT', "/api/attendance/corrections/$cRej2/approve", $sa['uid'], ['remarks' => 'Super Admin override']);
    assertDyn($saOv['code'] === 200 && $saOv['body']['data']['status'] === 'Approved', "G1. Super Admin override succeeds at Stage Approved");

    // I & J. Missing HR Admin & Cycle
    $attNoHr = $mkAtt($empNoHr['eid'], '2026-11-06');
    $resNoHr = callDyn('POST', '/api/attendance/corrections', $empNoHr['uid'], [
        'attendance_id' => $attNoHr, 'requested_check_in' => '2026-11-06 09:00:00', 'requested_check_out' => '2026-11-06 18:00:00', 'reason' => 'Missing HR Admin'
    ]);
    assertDyn($resNoHr['code'] === 422, "I1. Missing HR Admin in manager chain rejected with 422");

    $attCyc = $mkAtt($cyc1['eid'], '2026-11-07');
    $resCyc = callDyn('POST', '/api/attendance/corrections', $cyc1['uid'], [
        'attendance_id' => $attCyc, 'requested_check_in' => '2026-11-07 09:00:00', 'requested_check_out' => '2026-11-07 18:00:00', 'reason' => 'Cycle test'
    ]);
    assertDyn($resCyc['code'] === 422, "J1. Circular reporting hierarchy rejected with 422");

    // N. Notification recipient check (HR Admin B got zero notifications)
    if ($hasNotifTable) {
        $notifCols = $db->query("SHOW COLUMNS FROM notifications")->fetchAll(PDO::FETCH_COLUMN);
        if (in_array('user_id', $notifCols, true)) {
            $hrBNotifs = (int)$db->query("SELECT COUNT(*) FROM notifications WHERE user_id = {$hrB['uid']}")->fetchColumn();
            assertDyn($hrBNotifs === 0, "N1. Unrelated HR Admin B received 0 notifications");
        }
    }
} finally {
    if (!empty($synCorrs)) {
        $ph = implode(',', array_fill(0, count($synCorrs), '?'));
        $db->prepare("DELETE FROM attendance_correction_history WHERE correction_id IN ($ph)")->execute($synCorrs);
        $db->prepare("DELETE FROM attendance_corrections WHERE id IN ($ph)")->execute($synCorrs);
    }
    if (!empty($synAtts)) {
        $ph = implode(',', array_fill(0, count($synAtts), '?'));
        $db->prepare("DELETE FROM attendances WHERE id IN ($ph)")->execute($synAtts);
    }
    if (!empty($synEmps)) {
        $ph = implode(',', array_fill(0, count($synEmps), '?'));
        $db->prepare("DELETE FROM employees WHERE id IN ($ph)")->execute($synEmps);
    }
    if (!empty($synUsers)) {
        $ph = implode(',', array_fill(0, count($synUsers), '?'));
        $db->prepare("DELETE FROM model_has_roles WHERE model_id IN ($ph) AND model_type = 'App\\\\Models\\\\User'")->execute($synUsers);
        $db->prepare("DELETE FROM users WHERE id IN ($ph)")->execute($synUsers);
    }
    if ($hasNotifTable) {
        $currNotifs = $db->query("SELECT id FROM notifications")->fetchAll(PDO::FETCH_COLUMN);
        foreach ($currNotifs as $nid) {
            if (!isset($preNotifIds[$nid])) {
                $db->prepare("DELETE FROM notifications WHERE id = ?")->execute([$nid]);
            }
        }
    }
}
echo "ALL_DYNAMIC_CORRECTION_HIERARCHY_TESTS_PASSED\n";
