<?php
declare(strict_types=1);

/**
 * NotificationHierarchyFixesTest.php
 *
 * Verifies:
 * 1. Attendance Correction submission notification fallback when immediate approver has no linked user_id.
 * 2. Leave cancellation notification routes to current reporting manager after manager reassignment (never stale manager).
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

$port = 18142;
$tmpDir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'hrms_notif_fix_' . uniqid();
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

$suffix = 'NOTIF_' . time();
$createdUsers = [];
$createdEmps = [];
$createdAtts = [];
$createdCorrs = [];
$createdLeaves = [];
$createdDeptId = null;
$createdDesigId = null;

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

    $db->prepare("INSERT INTO departments (name, description, created_at, updated_at) VALUES (?, 'NOTIF', NOW(), NOW())")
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
        throw new RuntimeException("No active leave_type found in $testDbName");
    }

    $mkUser = function (string $code, string $roleName, ?int $managerEmpId, bool $linkUser = true) use (
        $db, $roleIds, $createdDeptId, $desigId, $suffix, &$createdUsers, &$createdEmps
    ): array {
        $uid = null;
        $token = '';
        $email = strtolower($code . '_' . $suffix) . '@pearlotest.local';
        if ($linkUser) {
            $db->prepare("INSERT INTO users (name, email, password, created_at, updated_at) VALUES (?, ?, ?, NOW(), NOW())")
                ->execute(["$code $suffix", $email, password_hash('Secret@123', PASSWORD_BCRYPT)]);
            $uid = (int)$db->lastInsertId();
            $createdUsers[] = $uid;
            $db->prepare("INSERT INTO model_has_roles (role_id, model_type, model_id) VALUES (?, 'App\\\\Models\\\\User', ?)")
                ->execute([$roleIds[$roleName], $uid]);
            $token = Auth::generateToken($uid);
        }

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

        return ['uid' => $uid ?? 0, 'eid' => $eid, 'token' => $token];
    };

    $superAdmin = $mkUser('NSA', 'Super Admin', null, true);
    $hrAdmin    = $mkUser('NHRA', 'HR Admin', $superAdmin['eid'], true);
    $mgrLinked  = $mkUser('NMGR1', 'Manager', $hrAdmin['eid'], true);
    $mgrNew     = $mkUser('NMGR2', 'Manager', $hrAdmin['eid'], true);
    $mgrUnlinked = $mkUser('NMGRU', 'Manager', $hrAdmin['eid'], false); // user_id = NULL

    $empUnderLinked   = $mkUser('NEMP1', 'Employee', $mgrLinked['eid'], true);
    $empUnderUnlinked = $mkUser('NEMP2', 'Employee', $mgrUnlinked['eid'], true);

    $today = date('Y-m-d');
    $mkAtt = function (int $empId) use ($db, $today, &$createdAtts): int {
        $db->prepare("
            INSERT INTO attendances (employee_id, attendance_date, check_in, check_out, working_minutes, status, created_at, updated_at)
            VALUES (?, ?, ?, ?, 480, 'Present', NOW(), NOW())
        ")->execute([$empId, $today, "$today 09:00:00", "$today 17:00:00"]);
        $aid = (int)$db->lastInsertId();
        $createdAtts[] = $aid;
        return $aid;
    };

    $att1 = $mkAtt($empUnderLinked['eid']);
    $att2 = $mkAtt($empUnderUnlinked['eid']);

    // =========================================================================
    // 1. Attendance Correction Notification Fallback
    // =========================================================================
    $res1 = apiReq('POST', '/api/attendance/corrections', $empUnderLinked['token'], [
        'attendance_id' => $att1,
        'requested_check_in' => '09:00',
        'requested_check_out' => '18:00',
        'reason' => 'Test linked approver',
    ]);
    $corr1 = (int)($res1['body']['data']['id'] ?? 0);
    if ($corr1 > 0) $createdCorrs[] = $corr1;

    $cntMgr = $db->prepare("SELECT COUNT(*) FROM notifications WHERE notifiable_id = ? AND type = 'attendance_correction_submitted' AND data LIKE ?");
    $cntMgr->execute([$mgrLinked['uid'], '%"correction_id":' . $corr1 . '%']);
    $mgrGot = (int)$cntMgr->fetchColumn();

    $cntSa = $db->prepare("SELECT COUNT(*) FROM notifications WHERE notifiable_id = ? AND type = 'attendance_correction_submitted' AND data LIKE ?");
    $cntSa->execute([$superAdmin['uid'], '%"correction_id":' . $corr1 . '%']);
    $saGot = (int)$cntSa->fetchColumn();

    assertTrue($res1['status'] === 201 && $mgrGot === 1 && $saGot === 0, '1a. Linked immediate approver receives notification without duplicate Super Admin fallback', $res1);

    $res2 = apiReq('POST', '/api/attendance/corrections', $empUnderUnlinked['token'], [
        'attendance_id' => $att2,
        'requested_check_in' => '09:00',
        'requested_check_out' => '18:00',
        'reason' => 'Test unlinked approver fallback',
    ]);
    $corr2 = (int)($res2['body']['data']['id'] ?? 0);
    if ($corr2 > 0) $createdCorrs[] = $corr2;

    $cntSa2 = $db->prepare("SELECT COUNT(*) FROM notifications WHERE notifiable_id = ? AND type = 'attendance_correction_submitted' AND data LIKE ?");
    $cntSa2->execute([$superAdmin['uid'], '%"correction_id":' . $corr2 . '%']);
    $saGot2 = (int)$cntSa2->fetchColumn();

    assertTrue($res2['status'] === 201 && $saGot2 === 1, '1b. Unlinked immediate approver triggers Super Admin fallback notification', $res2);

    // =========================================================================
    // 2. Leave Cancellation Notification After Manager Reassignment
    // =========================================================================
    $year = (int)date('Y');
    $db->prepare("
        INSERT INTO leave_balances (employee_id, leave_type_id, year, allocated_days, used_days, remaining_days, created_at, updated_at)
        VALUES (?, ?, ?, 12.00, 0.00, 12.00, NOW(), NOW())
    ")->execute([$empUnderLinked['eid'], $leaveTypeId, $year]);

    $resLeave = apiReq('POST', '/api/leave-requests', $empUnderLinked['token'], [
        'leave_type_id' => $leaveTypeId,
        'from_date' => $today,
        'to_date' => $today,
        'reason' => 'Reassignment cancel test',
    ]);
    $lrId = (int)($resLeave['body']['id'] ?? 0);
    if ($lrId > 0) $createdLeaves[] = $lrId;

    // Reassign employee from mgrLinked to mgrNew after submission
    $db->prepare("UPDATE employees SET manager_id = ? WHERE id = ?")->execute([$mgrNew['eid'], $empUnderLinked['eid']]);

    $resCancel = apiReq('POST', "/api/leave-requests/$lrId/cancel", $empUnderLinked['token']);

    $cntOldMgr = $db->prepare("SELECT COUNT(*) FROM notifications WHERE notifiable_id = ? AND type = 'leave_cancelled' AND data LIKE ?");
    $cntOldMgr->execute([$mgrLinked['uid'], '%"leave_request_id":' . $lrId . '%']);
    $oldGot = (int)$cntOldMgr->fetchColumn();

    $cntNewMgr = $db->prepare("SELECT COUNT(*) FROM notifications WHERE notifiable_id = ? AND type = 'leave_cancelled' AND data LIKE ?");
    $cntNewMgr->execute([$mgrNew['uid'], '%"leave_request_id":' . $lrId . '%']);
    $newGot = (int)$cntNewMgr->fetchColumn();

    assertTrue(
        $resCancel['status'] === 200 && $oldGot === 0 && $newGot === 1,
        '2. Leave cancellation notifies current reporting manager after reassignment and NOT stale manager',
        $resCancel
    );

    echo "\nSUMMARY: Passed=$passed Failed=$failed\n";
} finally {
    foreach ($createdUsers as $uid) {
        $db->prepare("DELETE FROM notifications WHERE notifiable_id = ?")->execute([$uid]);
    }
    foreach ($createdCorrs as $id) {
        $db->prepare("DELETE FROM attendance_corrections WHERE id = ?")->execute([$id]);
    }
    foreach ($createdLeaves as $id) {
        $db->prepare("DELETE FROM leave_requests WHERE id = ?")->execute([$id]);
    }
    foreach ($createdAtts as $id) {
        $db->prepare("DELETE FROM attendances WHERE id = ?")->execute([$id]);
    }
    foreach ($createdEmps as $id) {
        $db->prepare("DELETE FROM leave_balances WHERE employee_id = ?")->execute([$id]);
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
