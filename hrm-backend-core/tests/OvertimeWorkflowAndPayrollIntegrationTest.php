<?php
declare(strict_types=1);

/**
 * OvertimeWorkflowAndPayrollIntegrationTest.php
 *
 * Phase C: Overtime Management, Approval Workflow & Payroll Integration.
 * Runs exclusively against hrms_backend_test via TestConnectionBridge.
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
        $extra = $debugRes !== null ? ' | status=' . ($debugRes['status'] ?? '?') . ' body=' . substr(json_encode($debugRes['body'] ?? null), 0, 240) : '';
        echo "FAIL [$label]$extra\n";
    }
}

$port = 18160;
$tmpDir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'hrms_phase_c_' . uniqid();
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

$routerCode = "<?php\n"
    . "\$cfg = " . var_export($cfg, true) . ";\n"
    . "\$_SERVER['REQUEST_URI'] = \$_SERVER['REQUEST_URI'] ?? '/';\n"
    . "require_once \$cfg['backendDir'] . '/core/Database.php';\n"
    . "require_once \$cfg['bridgeFile'];\n"
    . "\$subDb = new PDO(\"mysql:host={\$cfg['host']};port={\$cfg['port']};dbname={\$cfg['db']};charset=utf8mb4\", \$cfg['user'], \$cfg['pass'], [\n"
    . "    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,\n"
    . "    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,\n"
    . "]);\n"
    . "TestConnectionBridge::injectAndVerify(\$subDb, \$cfg['db']);\n"
    . "require \$cfg['backendDir'] . '/index.php';\n";
file_put_contents($routerScript, $routerCode);

$cmd = sprintf('php -S 127.0.0.1:%d -t %s %s', $port, escapeshellarg($backendDir), escapeshellarg($routerScript));
$descriptors = [0 => ['pipe', 'r'], 1 => ['file', $tmpDir . '/out.log', 'w'], 2 => ['file', $tmpDir . '/err.log', 'w']];
$serverProc = proc_open($cmd, $descriptors, $pipes);
if (!is_resource($serverProc)) {
    fwrite(STDERR, "FATAL: Failed to start test HTTP server\n");
    exit(1);
}

$ready = false;
for ($i = 0; $i < 40; $i++) {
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
    $headers = ["Authorization: Bearer $token", "Accept: application/json"];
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
    return ['status' => $status, 'body' => is_array($decoded) ? $decoded : ['raw' => $raw]];
}

$createdUserIds = [];
$createdEmpIds = [];
$createdStructIds = [];
$createdPayrollIds = [];
$createdPayslipIds = [];
$createdOtIds = [];
$createdShiftIds = [];
$createdAttIds = [];
$createdNotifUsers = [];
$origSettings = null;
$holCreated = false;
$holId = 0;

try {
    $suffix = (string)time();
    $origSettings = $db->query("SELECT * FROM company_payroll_settings WHERE company_key = 'default' LIMIT 1")->fetch(PDO::FETCH_ASSOC) ?: null;
    $db->exec("DELETE FROM company_payroll_settings WHERE company_key = 'default'");

    $roleIds = [];
    foreach (['Super Admin', 'Finance/Payroll Admin', 'HR Admin', 'Manager', 'Employee'] as $rName) {
        $st = $db->prepare("SELECT id FROM roles WHERE name = ? LIMIT 1");
        $st->execute([$rName]);
        $roleIds[$rName] = (int)$st->fetchColumn();
    }
    $deptId = (int)$db->query("SELECT id FROM departments LIMIT 1")->fetchColumn();
    $desigId = (int)$db->query("SELECT id FROM designations LIMIT 1")->fetchColumn();

    $db->prepare("INSERT INTO shifts (name, start_time, end_time, grace_period_minutes, weekly_off_days, absent_cutoff_time, overtime_enabled, overtime_threshold_minutes, is_active, created_at, updated_at) VALUES (?, '09:00:00', '17:00:00', 15, ?, '11:00:00', 1, 30, 1, NOW(), NOW())")
        ->execute(["PC_OT_Shift_$suffix", json_encode(['Sunday'])]);
    $otShiftId = (int)$db->lastInsertId();
    $createdShiftIds[] = $otShiftId;

    $db->prepare("INSERT INTO shifts (name, start_time, end_time, grace_period_minutes, weekly_off_days, absent_cutoff_time, overtime_enabled, overtime_threshold_minutes, is_active, created_at, updated_at) VALUES (?, '09:00:00', '17:00:00', 15, ?, '11:00:00', 0, 30, 1, NOW(), NOW())")
        ->execute(["PC_NoOT_Shift_$suffix", json_encode(['Sunday'])]);
    $noOtShiftId = (int)$db->lastInsertId();
    $createdShiftIds[] = $noOtShiftId;

    $mk = function (string $tag, string $role, ?int $mgrEmpId = null, ?int $shiftId = null) use ($db, $roleIds, $deptId, $desigId, $suffix, &$createdUserIds, &$createdEmpIds, &$createdNotifUsers): array {
        $email = "pc_{$tag}_{$suffix}@test.local";
        $db->prepare("INSERT INTO users (name, email, password, created_at, updated_at) VALUES (?, ?, ?, NOW(), NOW())")
            ->execute(["PC $tag", $email, password_hash('Test@123', PASSWORD_BCRYPT)]);
        $uid = (int)$db->lastInsertId();
        $createdUserIds[] = $uid;
        $createdNotifUsers[] = $uid;
        $db->prepare("INSERT INTO model_has_roles (role_id, model_type, model_id) VALUES (?, 'App\\\\Models\\\\User', ?)")
            ->execute([$roleIds[$role], $uid]);
        $db->prepare("INSERT INTO employees (employee_code, first_name, last_name, email, department_id, designation_id, manager_id, shift_id, employment_status, date_of_joining, user_id, created_at, updated_at) VALUES (?, ?, 'Emp', ?, ?, ?, ?, ?, 'Active', '2025-01-01', ?, NOW(), NOW())")
            ->execute(["PC-$tag-$suffix", "PC_$tag", $email, $deptId, $desigId, $mgrEmpId, $shiftId, $uid]);
        $eid = (int)$db->lastInsertId();
        $createdEmpIds[] = $eid;
        return ['uid' => $uid, 'eid' => $eid];
    };

    $superAdmin = $mk('sa', 'Super Admin');
    $payAdmin = $mk('pay', 'Finance/Payroll Admin');
    $hrAdmin  = $mk('hra', 'HR Admin');
    $mgr      = $mk('mgr', 'Manager', $hrAdmin['eid'], $otShiftId);
    $emp      = $mk('emp', 'Employee', $mgr['eid'], $otShiftId);
    $empNoOt  = $mk('noot', 'Employee', $mgr['eid'], $noOtShiftId);
    $otherMgr = $mk('omgr', 'Manager', $hrAdmin['eid'], $otShiftId);

    // Salary structure for $emp: Basic = 24000 (in 30-day month with 8h/day => hourly = 24000 / 240 = 100/hr)
    $stRes = apiCall('POST', '/api/salary-structures', $payAdmin['uid'], [
        'employee_id' => $emp['eid'],
        'effective_from' => '2026-01-01',
        'status' => 'Active',
        'components' => [
            ['name' => 'Basic', 'type' => 'Earning', 'calculation_type' => 'fixed', 'amount' => 24000],
        ]
    ]);
    if (!empty($stRes['body']['id'])) $createdStructIds[] = (int)$stRes['body']['id'];

    // Holiday on 2027-01-26
    $existingHol = (int)$db->query("SELECT id FROM holidays WHERE holiday_date = '2027-01-26' LIMIT 1")->fetchColumn();
    if ($existingHol > 0) {
        $holId = $existingHol;
    } else {
        $db->prepare("INSERT INTO holidays (name, holiday_date, holiday_type, is_active, created_at, updated_at) VALUES (?, '2027-01-26', 'Public', 1, NOW(), NOW())")
            ->execute(["PC_Hol_$suffix"]);
        $holId = (int)$db->lastInsertId();
        $holCreated = true;
    }

    // Seed attendance for $emp:
    // 2027-06-01 (Tue, Normal): 527 mins => 480 + 47 = 47 exact mins OT (above 30 threshold)
    // 2027-06-02 (Wed, Normal): 495 mins => 15 mins OT (below 30 threshold -> rejected 422)
    // 2027-06-06 (Sun, Weekly Off): 120 mins => 120 mins OT (threshold 30 met, not subtracted!)
    // 2027-01-26 (Holiday): 90 mins => 90 mins OT
    // 2027-06-03 (Wed, Normal): 540 mins => 60 mins OT (used for rejection & resubmission + correction)
    $seedAtt = function (int $eid, string $d, int $mins) use ($db, &$createdAttIds): int {
        $db->prepare("INSERT INTO attendances (employee_id, attendance_date, check_in, check_out, status, working_minutes, created_at, updated_at) VALUES (?, ?, ?, ?, 'Present', ?, NOW(), NOW())")
            ->execute([$eid, $d, "$d 09:00:00", "$d 18:00:00", $mins]);
        $aid = (int)$db->lastInsertId();
        $createdAttIds[] = $aid;
        return $aid;
    };
    $aidNorm = $seedAtt($emp['eid'], '2027-06-01', 527);
    $seedAtt($emp['eid'], '2027-06-02', 495);
    $seedAtt($emp['eid'], '2027-06-06', 120);
    $seedAtt($emp['eid'], '2027-01-26', 90);
    $aidRej = $seedAtt($emp['eid'], '2027-06-03', 540);
    $seedAtt($empNoOt['eid'], '2027-06-01', 600);

    // 1. Submission, exact minutes (ignoring spoofed client minutes), duplicate 409, below threshold 422, shift OT disabled 422
    $subOk = apiCall('POST', '/api/overtime', $emp['uid'], ['overtime_date' => '2027-06-01', 'calculated_minutes' => 999, 'employee_explanation' => 'Release work']);
    $ot1Id = (int)($subOk['body']['id'] ?? 0);
    if ($ot1Id > 0) $createdOtIds[] = $ot1Id;
    $subDup = apiCall('POST', '/api/overtime', $emp['uid'], ['overtime_date' => '2027-06-01', 'employee_explanation' => 'Dup']);
    $subBelow = apiCall('POST', '/api/overtime', $emp['uid'], ['overtime_date' => '2027-06-02', 'employee_explanation' => 'Below']);
    $subDisabled = apiCall('POST', '/api/overtime', $empNoOt['uid'], ['overtime_date' => '2027-06-01', 'employee_explanation' => 'Disabled']);
    $subWo = apiCall('POST', '/api/overtime', $emp['uid'], ['overtime_date' => '2027-06-06', 'employee_explanation' => 'Sunday deploy']);
    $otWoId = (int)($subWo['body']['id'] ?? 0);
    if ($otWoId > 0) $createdOtIds[] = $otWoId;
    $subHol = apiCall('POST', '/api/overtime', $emp['uid'], ['overtime_date' => '2027-01-26', 'employee_explanation' => 'Holiday support']);
    $otHolId = (int)($subHol['body']['id'] ?? 0);
    if ($otHolId > 0) $createdOtIds[] = $otHolId;

    assertTrue(
        $subOk['status'] === 200 && (int)($subOk['body']['calculated_minutes'] ?? 0) === 47
        && $subDup['status'] === 409 && $subBelow['status'] === 422 && $subDisabled['status'] === 422
        && $subWo['status'] === 200 && (int)($subWo['body']['calculated_minutes'] ?? 0) === 120
        && $subHol['status'] === 200 && (int)($subHol['body']['calculated_minutes'] ?? 0) === 90,
        '1. Server calculates exact OT minutes (47 normal, 120 weekly-off, 90 holiday), blocks dup (409), below-threshold (422), and disabled-shift (422)',
        $subOk
    );

    // 2. Hierarchy approval (Employee -> Manager -> HR Admin), cross-hierarchy 403, self-approve 403, rejection + resubmission
    $appOther = apiCall('POST', "/api/overtime/$ot1Id/approve", $otherMgr['uid']);
    $appSelf  = apiCall('POST', "/api/overtime/$ot1Id/approve", $emp['uid']);
    $appMgr   = apiCall('POST', "/api/overtime/$ot1Id/approve", $mgr['uid']);
    $appHra   = apiCall('POST', "/api/overtime/$ot1Id/approve", $hrAdmin['uid']);

    $subRej = apiCall('POST', '/api/overtime', $emp['uid'], ['overtime_date' => '2027-06-03', 'employee_explanation' => 'Initial']);
    $otRejId = (int)($subRej['body']['id'] ?? 0);
    if ($otRejId > 0) $createdOtIds[] = $otRejId;
    $rejRes = apiCall('POST', "/api/overtime/$otRejId/reject", $mgr['uid'], ['rejection_reason' => 'Need ticket ref']);
    $resubRes = apiCall('POST', "/api/overtime/$otRejId/resubmit", $emp['uid'], ['employee_explanation' => 'Ticket #123']);

    assertTrue(
        $appOther['status'] === 403 && $appSelf['status'] === 403
        && $appMgr['status'] === 200 && ($appMgr['body']['status'] ?? '') === 'Manager Approved'
        && $appHra['status'] === 200 && ($appHra['body']['status'] ?? '') === 'Approved'
        && $rejRes['status'] === 200 && $resubRes['status'] === 200 && ($resubRes['body']['status'] ?? '') === 'Pending',
        '2. Manager -> HR Admin approval chain, cross-hierarchy/self 403, rejection & resubmission work'
    );

    // 3. Attendance correction while Pending recalculates OT minutes & preserves original_calculated_minutes
    $db->prepare("INSERT INTO attendance_corrections (employee_id, attendance_id, requested_check_out, reason, status, current_approver_id, created_at, updated_at) VALUES (?, ?, '2027-06-03 19:00:00', 'Missed punch', 'Pending', ?, NOW(), NOW())")
        ->execute([$emp['eid'], $aidRej, $mgr['eid']]);
    $attCorrId = (int)$db->lastInsertId();
    $acDecide = apiCall('PUT', "/api/attendance/corrections/$attCorrId/approve", $mgr['uid'], ['remarks' => 'OK']);
    if ($acDecide['status'] === 200 && (($acDecide['body']['data']['is_final'] ?? true) === false)) {
        $acDecide = apiCall('PUT', "/api/attendance/corrections/$attCorrId/approve", $hrAdmin['uid'], ['remarks' => 'HR OK']);
    }
    $otRejRow = $db->query("SELECT calculated_minutes, original_calculated_minutes FROM overtime_requests WHERE id = $otRejId")->fetch(PDO::FETCH_ASSOC);
    $db->prepare("DELETE FROM attendance_corrections WHERE id = ?")->execute([$attCorrId]);

    assertTrue(
        $acDecide['status'] === 200
        && (int)($otRejRow['original_calculated_minutes'] ?? 0) === 60
        && (int)($otRejRow['calculated_minutes'] ?? 0) === 120,
        '3. Attendance correction while Pending recalculates overtime (60 -> 120) and preserves original_calculated_minutes',
        ['acDecide' => $acDecide, 'otRejRow' => $otRejRow]
    );

    // 4. Missing settings: payroll succeeds with warning and carries forward Approved OT unpaid
    $payNoSet = apiCall('POST', '/api/payrolls', $payAdmin['uid'], ['employee_id' => $emp['eid'], 'month' => 6, 'year' => 2027]);
    $payJuneId = (int)($payNoSet['body']['id'] ?? 0);
    if ($payJuneId > 0) $createdPayrollIds[] = $payJuneId;
    $ot1AfterNoSet = $db->query("SELECT payroll_id FROM overtime_requests WHERE id = $ot1Id")->fetchColumn();
    assertTrue(
        $payNoSet['status'] === 200 && !empty($payNoSet['body']['warning']) && $ot1AfterNoSet === null,
        '4. Missing overtime settings continues payroll with warning and leaves Approved OT unpaid for carry-forward'
    );

    // 5. Configure settings (Company-wide 8h, Basic, Normal 1.5x, WeeklyOff 2.0x, Holiday 2.0x, Cutoff 25) & verify RBAC
    $setHra = apiCall('PUT', '/api/payroll/overtime-settings', $hrAdmin['uid'], ['daily_working_hours_method' => 'company']);
    $setOk = apiCall('PUT', '/api/payroll/overtime-settings', $payAdmin['uid'], [
        'daily_working_hours_method' => 'company',
        'standard_daily_working_hours' => 8,
        'hourly_salary_basis' => 'Basic',
        'normal_ot_multiplier' => 1.5,
        'weekly_off_ot_multiplier' => 2.0,
        'holiday_ot_multiplier' => 2.0,
        'overtime_cutoff_day' => 25,
        'ot_approval_deadline_days' => 3,
        'ot_deadline_unit' => 'working',
        'post_payroll_correction_days' => 7,
    ]);

    // Regenerate June 2027 Draft payroll: $ot1Id (47 mins Normal, approved_at NOW > 2027-06-25? Wait: 2026-12-31 <= 2027-06-25!)
    // So $ot1Id (47 mins * (24000/(30*8))/60 * 1.5 = 47/60 * 100 * 1.5 = 117.50) IS included!
    // Also approve $otWoId with approved_at = '2027-06-28 10:00:00' (AFTER June 25 cutoff) -> must carry forward to July 2027!
    $db->prepare("UPDATE overtime_requests SET status = 'Approved', approved_at = '2027-06-28 10:00:00' WHERE id = ?")->execute([$otWoId]);
    $payJune2 = apiCall('POST', '/api/payrolls', $payAdmin['uid'], ['employee_id' => $emp['eid'], 'month' => 6, 'year' => 2027]);
    $payJuneRow = $db->query("SELECT total_overtime_minutes, overtime_amount, gross_earnings FROM payrolls WHERE id = $payJuneId")->fetch(PDO::FETCH_ASSOC);
    $otWoAfterJune = $db->query("SELECT payroll_id FROM overtime_requests WHERE id = $otWoId")->fetchColumn();

    // Finalize June payroll, then submit post-payroll OT correction on $ot1Id (47 -> 107 mins, +60 mins) => creates adjustment for July 2027
    apiCall('POST', "/api/payrolls/$payJuneId/finalize", $payAdmin['uid']);
    $corrReq = apiCall('POST', "/api/overtime/$ot1Id/corrections", $emp['uid'], ['proposed_minutes' => 107, 'reason' => 'Extra hour']);
    $corrId = (int)($corrReq['body']['id'] ?? 0);
    $corrMgrDec = apiCall('POST', "/api/overtime/corrections/$corrId/decide", $mgr['uid'], ['decision' => 'Approved', 'remarks' => 'Verified']);
    $corrDec = apiCall('POST', "/api/overtime/corrections/$corrId/decide", $hrAdmin['uid'], ['decision' => 'Approved', 'remarks' => 'HR Verified']);

    // Process July 2027 payroll: consumes carried-forward $otWoId (120 mins) + $corrId (+60 mins) = 180 mins total!
    $payJuly = apiCall('POST', '/api/payrolls', $payAdmin['uid'], ['employee_id' => $emp['eid'], 'month' => 7, 'year' => 2027]);
    $payJulyId = (int)($payJuly['body']['id'] ?? 0);
    if ($payJulyId > 0) $createdPayrollIds[] = $payJulyId;
    $payJulyRow = $db->query("SELECT total_overtime_minutes, overtime_amount FROM payrolls WHERE id = $payJulyId")->fetch(PDO::FETCH_ASSOC);
    $juneAfterJuly = $db->query("SELECT overtime_amount, gross_earnings FROM payrolls WHERE id = $payJuneId")->fetch(PDO::FETCH_ASSOC);

    // Payslip for June shows overtime_amount
    apiCall('POST', "/api/payrolls/$payJuneId/payslips", $payAdmin['uid']);
    $psJuneId = (int)$db->query("SELECT id FROM payslips WHERE payroll_id = $payJuneId")->fetchColumn();
    if ($psJuneId > 0) $createdPayslipIds[] = $psJuneId;
    $psJuneView = apiCall('GET', "/api/payslips/$psJuneId", $payAdmin['uid']);

    assertTrue(
        $setHra['status'] === 403 && $setOk['status'] === 200
        && $payJune2['status'] === 200
        && (int)($payJuneRow['total_overtime_minutes'] ?? 0) === 47
        && abs((float)($payJuneRow['overtime_amount'] ?? 0) - 117.50) < 0.01
        && $otWoAfterJune === null
        && $corrReq['status'] === 200 && $corrMgrDec['status'] === 200 && ($corrMgrDec['body']['status'] ?? '') === 'Pending'
        && $corrDec['status'] === 200 && ($corrDec['body']['status'] ?? '') === 'Approved'
        && $payJuly['status'] === 200
        && (int)($payJulyRow['total_overtime_minutes'] ?? 0) === 180
        && (float)($payJulyRow['overtime_amount'] ?? 0) > 0
        && abs((float)($juneAfterJuly['overtime_amount'] ?? 0) - 117.50) < 0.01
        && abs((float)($psJuneView['body']['payroll']['overtime_amount'] ?? 0) - 117.50) < 0.01,
        '5. Settings RBAC, exact OT pay (47 mins=117.50), post-cutoff carry-forward, 2-stage post-payroll correction, Approved immutability & Payslip display'
    );

    // 6. Punch-out overtime persistence & duplicate punch-out safety
    $todayStr = date('Y-m-d');
    $tenHoursAgo = date('Y-m-d H:i:s', strtotime('-10 hours'));
    $db->prepare("INSERT INTO attendances (employee_id, attendance_date, check_in, check_out, working_minutes, status, created_at, updated_at) VALUES (?, ?, ?, NULL, 0, 'Present', NOW(), NOW())")
        ->execute([$emp['eid'], $todayStr, $tenHoursAgo]);
    $aidPunch = (int)$db->lastInsertId();
    $createdAttIds[] = $aidPunch;
    $punchOutRes = apiCall('POST', '/api/attendance/check-out', $emp['uid'], ['remarks' => 'Done']);
    $punchOutDup = apiCall('POST', '/api/attendance/check-out', $emp['uid'], ['remarks' => 'Dup']);
    $punchOtMins = (int)$db->query("SELECT overtime_minutes FROM attendances WHERE id = $aidPunch")->fetchColumn();
    assertTrue(
        $punchOutRes['status'] === 200 && $punchOutDup['status'] === 400 && $punchOtMins > 0,
        '6. Punch-out persists overtime_minutes (>0) and duplicate punch-out returns 400'
    );

    // 7. Invalid and Absent attendance excluded from eligible-days and submission
    $db->prepare("INSERT INTO attendances (employee_id, attendance_date, check_in, check_out, working_minutes, status, created_at, updated_at) VALUES (?, '2027-06-10', '2027-06-10 09:00:00', '2027-06-10 19:00:00', 600, 'Invalid', NOW(), NOW())")
        ->execute([$emp['eid']]);
    $createdAttIds[] = (int)$db->lastInsertId();
    $db->prepare("INSERT INTO attendances (employee_id, attendance_date, check_in, check_out, working_minutes, status, created_at, updated_at) VALUES (?, '2027-06-11', '2027-06-11 09:00:00', '2027-06-11 19:00:00', 600, 'Absent', NOW(), NOW())")
        ->execute([$emp['eid']]);
    $createdAttIds[] = (int)$db->lastInsertId();
    $eligList = apiCall('GET', '/api/overtime/eligible-days', $emp['uid']);
    $eligDates = array_column($eligList['body']['data'] ?? [], 'overtime_date');
    $subInvalid = apiCall('POST', '/api/overtime', $emp['uid'], ['overtime_date' => '2027-06-10', 'employee_explanation' => 'Invalid']);
    $subAbsent  = apiCall('POST', '/api/overtime', $emp['uid'], ['overtime_date' => '2027-06-11', 'employee_explanation' => 'Absent']);
    assertTrue(
        !in_array('2027-06-10', $eligDates, true) && !in_array('2027-06-11', $eligDates, true)
        && $subInvalid['status'] === 422 && $subAbsent['status'] === 422,
        '7. Invalid and Absent attendance excluded from eligible-days and blocked on submission (422)'
    );

    // 8. Resubmission after attendance correction recalculates OT and clears stale metadata
    $db->prepare("INSERT INTO attendances (employee_id, attendance_date, check_in, check_out, working_minutes, status, created_at, updated_at) VALUES (?, '2027-06-14', '2027-06-14 09:00:00', '2027-06-14 18:00:00', 540, 'Present', NOW(), NOW())")
        ->execute([$emp['eid']]);
    $aidResub = (int)$db->lastInsertId();
    $createdAttIds[] = $aidResub;
    $subR = apiCall('POST', '/api/overtime', $emp['uid'], ['overtime_date' => '2027-06-14', 'employee_explanation' => 'First']);
    $otRId = (int)($subR['body']['id'] ?? 0);
    if ($otRId > 0) $createdOtIds[] = $otRId;
    apiCall('POST', "/api/overtime/$otRId/reject", $mgr['uid'], ['rejection_reason' => 'Stale reason']);
    $db->prepare("UPDATE overtime_requests SET reminder_sent_at = NOW(), manager_approved_by = ? WHERE id = ?")->execute([$mgr['uid'], $otRId]);
    $db->prepare("UPDATE attendances SET working_minutes = 600 WHERE id = ?")->execute([$aidResub]);
    $resubOk = apiCall('POST', "/api/overtime/$otRId/resubmit", $emp['uid'], ['employee_explanation' => 'Updated']);
    $otRRow = $db->query("SELECT status, calculated_minutes, rejected_by, rejection_reason, manager_approved_by, reminder_sent_at, deadline_at FROM overtime_requests WHERE id = $otRId")->fetch(PDO::FETCH_ASSOC);
    assertTrue(
        $resubOk['status'] === 200
        && ($otRRow['status'] ?? '') === 'Pending'
        && (int)($otRRow['calculated_minutes'] ?? 0) === 120
        && $otRRow['rejected_by'] === null && $otRRow['rejection_reason'] === null
        && $otRRow['manager_approved_by'] === null && $otRRow['reminder_sent_at'] === null
        && !empty($otRRow['deadline_at']),
        '8. Resubmission recalculates OT (60 -> 120) and clears stale rejection/approval/reminder metadata'
    );

    // 9. Correction authorization, bounds, duplicate block, 2-stage rejection & notification
    $corrOnPending = apiCall('POST', "/api/overtime/$otRId/corrections", $emp['uid'], ['proposed_minutes' => 90, 'reason' => 'Pending']);
    $corrExcessive = apiCall('POST', "/api/overtime/$ot1Id/corrections", $emp['uid'], ['proposed_minutes' => 2000, 'reason' => 'Too high']);
    $corrNeg = apiCall('POST', "/api/overtime/$ot1Id/corrections", $emp['uid'], ['proposed_minutes' => 10, 'reason' => 'Reduce']);
    $corrNegId = (int)($corrNeg['body']['id'] ?? 0);
    $corrDup = apiCall('POST', "/api/overtime/$ot1Id/corrections", $emp['uid'], ['proposed_minutes' => 20, 'reason' => 'Dup']);
    $corrNegMgr = apiCall('POST', "/api/overtime/corrections/$corrNegId/decide", $mgr['uid'], ['decision' => 'Approved', 'remarks' => 'Mgr ok']);
    $corrNegHrRej = apiCall('POST', "/api/overtime/corrections/$corrNegId/decide", $hrAdmin['uid'], ['decision' => 'Rejected', 'remarks' => 'Denied']);
    assertTrue(
        $corrOnPending['status'] === 422 && $corrExcessive['status'] === 422
        && $corrNeg['status'] === 200 && $corrDup['status'] === 409
        && ($corrNegMgr['body']['status'] ?? '') === 'Pending'
        && ($corrNegHrRej['body']['status'] ?? '') === 'Rejected',
        '9. Correction blocks Pending OT & >1440 mins (422), blocks duplicate (409), enforces 2-stage & rejects cleanly'
    );

    // 10. Deadline loop safety & independent Manager/HR Admin stage reminders
    $db->prepare("INSERT INTO employee_weekly_off_exceptions (employee_id, weekly_off_days, created_at, updated_at) VALUES (?, '[\"Monday\",\"Tuesday\",\"Wednesday\",\"Thursday\",\"Friday\",\"Saturday\",\"Sunday\"]', NOW(), NOW())")
        ->execute([$emp['eid']]);
    require_once "$backendDir/core/Router.php";
    require_once "$backendDir/routes_overtime.php";
    $safeDeadline = computeOvertimeApprovalDeadline($db, $emp['eid'], '2027-06-01', 3, 'working');
    $db->prepare("DELETE FROM employee_weekly_off_exceptions WHERE employee_id = ?")->execute([$emp['eid']]);

    $db->prepare("UPDATE overtime_requests SET deadline_at = '2026-01-01 00:00:00', reminder_sent_at = NULL WHERE id = ?")->execute([$otRId]);
    $rem1 = apiCall('POST', '/api/overtime/send-deadline-reminders', $payAdmin['uid']);
    $rem2 = apiCall('POST', '/api/overtime/send-deadline-reminders', $payAdmin['uid']);
    apiCall('POST', "/api/overtime/$otRId/approve", $mgr['uid']);
    $rem3 = apiCall('POST', '/api/overtime/send-deadline-reminders', $payAdmin['uid']);
    assertTrue(
        !empty($safeDeadline)
        && ($rem1['body']['reminders_sent'] ?? 0) >= 1
        && ($rem2['body']['reminders_sent'] ?? -1) === 0
        && ($rem3['body']['reminders_sent'] ?? 0) >= 1,
        '10. Deadline loop terminates safely and reminders fire independently per Manager and HR Admin stage'
    );

    // 11. Shift-based daily hours, Gross salary basis & Holiday 2.0x multiplier
    apiCall('PUT', '/api/payroll/overtime-settings', $payAdmin['uid'], [
        'daily_working_hours_method' => 'shift',
        'hourly_salary_basis' => 'Gross',
        'normal_ot_multiplier' => 1.5,
        'weekly_off_ot_multiplier' => 2.0,
        'holiday_ot_multiplier' => 2.0,
        'overtime_cutoff_day' => 25,
        'ot_approval_deadline_days' => 3,
        'ot_deadline_unit' => 'calendar',
        'post_payroll_correction_days' => 7,
    ]);
    $db->prepare("UPDATE overtime_requests SET status = 'Approved', approved_at = '2027-08-10 10:00:00' WHERE id = ?")->execute([$otHolId]);
    $payAug = apiCall('POST', '/api/payrolls', $payAdmin['uid'], ['employee_id' => $emp['eid'], 'month' => 8, 'year' => 2027]);
    $payAugId = (int)($payAug['body']['id'] ?? 0);
    if ($payAugId > 0) $createdPayrollIds[] = $payAugId;
    $payAugRow = $db->query("SELECT total_overtime_minutes, overtime_amount FROM payrolls WHERE id = $payAugId")->fetch(PDO::FETCH_ASSOC);
    // 90 mins on Holiday (2.0x), Gross=24000, Aug=31 days, Shift=8h => (24000/(31*8))*(90/60)*2.0 = 290.32
    assertTrue(
        $payAug['status'] === 200
        && (int)($payAugRow['total_overtime_minutes'] ?? 0) === 90
        && abs((float)($payAugRow['overtime_amount'] ?? 0) - 290.32) < 0.05,
        '11. Shift-based daily hours, Gross basis & Holiday 2.0x multiplier calculate 290.32',
        ['status' => $payAug['status'], 'body' => $payAugRow]
    );

    // 12. Payroll adjustment failure safety: uncalculated adjustment is NOT consumed as 0.00
    $db->exec("DELETE FROM company_payroll_settings WHERE company_key = 'default'");
    $db->prepare("INSERT INTO payroll_adjustments (employee_id, source_type, source_id, original_payroll_id, target_payroll_id, minutes_delta, amount, description, created_at, updated_at) VALUES (?, 'overtime_correction', 999999, ?, NULL, 30, 0.00, 'Missing settings test', NOW(), NOW())")
        ->execute([$emp['eid'], $payJuneId]);
    $adjFailId = (int)$db->lastInsertId();
    $paySep = apiCall('POST', '/api/payrolls', $payAdmin['uid'], ['employee_id' => $emp['eid'], 'month' => 9, 'year' => 2027]);
    $paySepId = (int)($paySep['body']['id'] ?? 0);
    if ($paySepId > 0) $createdPayrollIds[] = $paySepId;
    $adjTargetAfter = $db->query("SELECT target_payroll_id FROM payroll_adjustments WHERE id = $adjFailId")->fetchColumn();
    assertTrue(
        $paySep['status'] === 200 && !empty($paySep['body']['warning']) && $adjTargetAfter === null,
        '12. Uncalculated payroll adjustment is NOT prematurely consumed (target_payroll_id stays NULL with warning)'
    );

    // 13. Stale punch-out (> 24h) is blocked with 422 without modifying historical row; valid overnight (<= 24h) succeeds
    $staleDate = date('Y-m-d', strtotime('-3 days'));
    $staleIn = date('Y-m-d H:i:s', strtotime('-72 hours'));
    $db->prepare("INSERT INTO attendances (employee_id, attendance_date, check_in, check_out, working_minutes, status, created_at, updated_at) VALUES (?, ?, ?, NULL, 0, 'Present', NOW(), NOW())")
        ->execute([$emp['eid'], $staleDate, $staleIn]);
    $aidStale = (int)$db->lastInsertId();
    $createdAttIds[] = $aidStale;
    $staleOut = apiCall('POST', '/api/attendance/check-out', $emp['uid']);
    $staleRow = $db->query("SELECT check_out, working_minutes FROM attendances WHERE id = $aidStale")->fetch(PDO::FETCH_ASSOC);
    $db->prepare("UPDATE attendances SET check_out = NOW(), working_minutes = 480 WHERE id = ?")->execute([$aidStale]);

    $overnightDate = date('Y-m-d', strtotime('-1 day'));
    $overnightIn = date('Y-m-d H:i:s', strtotime('-10 hours'));
    $db->prepare("INSERT INTO attendances (employee_id, attendance_date, check_in, check_out, working_minutes, status, created_at, updated_at) VALUES (?, ?, ?, NULL, 0, 'Present', NOW(), NOW())")
        ->execute([$emp['eid'], $overnightDate, $overnightIn]);
    $aidOvernight = (int)$db->lastInsertId();
    $createdAttIds[] = $aidOvernight;
    $overnightOut = apiCall('POST', '/api/attendance/check-out', $emp['uid']);
    assertTrue(
        $staleOut['status'] === 422
        && ($staleOut['body']['code'] ?? '') === 'STALE_ATTENDANCE_SESSION'
        && $staleRow['check_out'] === null
        && (int)$staleRow['working_minutes'] === 0
        && $overnightOut['status'] === 200,
        '13. Stale punch-out (>24h) blocked (422) preserving row, while valid overnight (<=24h) succeeds (200)'
    );

    // 14. Shift OT config (POST/PUT /api/shifts), Shift Assignment RBAC, shift_id in GET /api/employees & OT eligibility after assignment
    $newShiftRes = apiCall('POST', '/api/shifts', $hrAdmin['uid'], [
        'name' => "PC_DynShift_$suffix",
        'start_time' => '09:00:00',
        'end_time' => '17:00:00',
        'overtime_enabled' => false,
        'overtime_threshold_minutes' => 45,
    ]);
    $dynShiftId = (int)($newShiftRes['body']['id'] ?? 0);
    if ($dynShiftId > 0) $createdShiftIds[] = $dynShiftId;
    $dynShiftRow1 = $db->query("SELECT overtime_enabled, overtime_threshold_minutes FROM shifts WHERE id = $dynShiftId")->fetch(PDO::FETCH_ASSOC);

    $updShiftRes = apiCall('PUT', "/api/shifts/$dynShiftId", $hrAdmin['uid'], [
        'name' => "PC_DynShift_$suffix",
        'start_time' => '09:00:00',
        'end_time' => '17:00:00',
        'overtime_enabled' => true,
        'overtime_threshold_minutes' => 30,
    ]);
    $dynShiftRow2 = $db->query("SELECT overtime_enabled, overtime_threshold_minutes FROM shifts WHERE id = $dynShiftId")->fetch(PDO::FETCH_ASSOC);

    $empNoShift = $mk('noshift', 'Employee', $mgr['eid'], null);
    $seedAtt($empNoShift['eid'], '2027-06-15', 540);
    $eligBeforeAssign = apiCall('GET', '/api/overtime/eligible-days', $empNoShift['uid']);

    $assignMgrDenied = apiCall('POST', "/api/employees/{$empNoShift['eid']}/assign-shift", $mgr['uid'], ['shift_id' => $dynShiftId]);
    $assignEmpDenied = apiCall('POST', "/api/employees/{$empNoShift['eid']}/assign-shift", $emp['uid'], ['shift_id' => $dynShiftId]);
    $assignHrOk      = apiCall('POST', "/api/employees/{$empNoShift['eid']}/assign-shift", $hrAdmin['uid'], ['shift_id' => $dynShiftId]);
    $empListHra      = apiCall('GET', '/api/employees', $hrAdmin['uid']);
    $foundShiftId = null;
    foreach (($empListHra['body']['data'] ?? []) as $eItem) {
        if ((int)$eItem['id'] === $empNoShift['eid']) {
            $foundShiftId = $eItem['shift_id'] ?? null;
            break;
        }
    }
    $empListSa = apiCall('GET', '/api/employees', $superAdmin['uid']);
    $rotSaRes  = apiCall('POST', "/api/employees/{$empNoShift['eid']}/shift-rotations", $superAdmin['uid'], [
        'shift_id' => $dynShiftId,
        'start_date' => '2027-07-01',
        'end_date' => '2027-07-07',
    ]);
    $eligAfterAssign = apiCall('GET', '/api/overtime/eligible-days', $empNoShift['uid']);
    assertTrue(
        $newShiftRes['status'] === 200 && (int)($dynShiftRow1['overtime_enabled'] ?? -1) === 0
        && $updShiftRes['status'] === 200 && (int)($dynShiftRow2['overtime_enabled'] ?? 0) === 1 && (int)($dynShiftRow2['overtime_threshold_minutes'] ?? 0) === 30
        && $assignMgrDenied['status'] === 403 && $assignEmpDenied['status'] === 403 && $assignHrOk['status'] === 200
        && $empListSa['status'] === 200 && count($empListSa['body']['data'] ?? []) >= 6
        && $rotSaRes['status'] === 200
        && (int)$foundShiftId === $dynShiftId
        && count($eligBeforeAssign['body']['data'] ?? []) === 0
        && count($eligAfterAssign['body']['data'] ?? []) >= 1,
        '14. Super Admin sees all employees & assigns rotation, Shift OT config persists, Assignment RBAC enforced & OT eligibility activates'
    );
} finally {
    proc_terminate($serverProc);
    @proc_close($serverProc);

    if (!empty($createdNotifUsers)) {
        $in = implode(',', array_map('intval', $createdNotifUsers));
        try {
            $db->exec("DELETE FROM notifications WHERE notifiable_id IN ($in)");
        } catch (\Throwable $e) {}
    }
    if (!empty($createdPayslipIds)) {
        $in = implode(',', array_map('intval', $createdPayslipIds));
        $db->exec("DELETE FROM payslips WHERE id IN ($in)");
    }
    if (!empty($createdEmpIds)) {
        $in = implode(',', array_map('intval', $createdEmpIds));
        $db->exec("DELETE FROM employee_shift_rotations WHERE employee_id IN ($in)");
        $db->exec("DELETE FROM payroll_adjustments WHERE employee_id IN ($in)");
        $db->exec("DELETE FROM overtime_correction_requests WHERE employee_id IN ($in)");
        $db->exec("DELETE FROM overtime_requests WHERE employee_id IN ($in)");
    }
    if (!empty($createdPayrollIds)) {
        $in = implode(',', array_map('intval', $createdPayrollIds));
        $db->exec("DELETE FROM payrolls WHERE id IN ($in)");
    }
    if (!empty($createdStructIds)) {
        $in = implode(',', array_map('intval', $createdStructIds));
        $db->exec("DELETE FROM salary_components WHERE salary_structure_id IN ($in)");
        $db->exec("DELETE FROM salary_structures WHERE id IN ($in)");
    }
    if (!empty($createdAttIds)) {
        $in = implode(',', array_map('intval', $createdAttIds));
        $db->exec("DELETE FROM attendances WHERE id IN ($in)");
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
    if (!empty($createdShiftIds)) {
        $in = implode(',', array_map('intval', $createdShiftIds));
        $db->exec("DELETE FROM shifts WHERE id IN ($in)");
    }
    if ($holCreated && $holId > 0) {
        $db->prepare("DELETE FROM holidays WHERE id = ?")->execute([$holId]);
    }
    $db->exec("DELETE FROM company_payroll_settings WHERE company_key = 'default'");
    if ($origSettings) {
        $db->prepare("INSERT INTO company_payroll_settings (company_key, daily_working_hours_method, standard_daily_working_hours, hourly_salary_basis, normal_ot_multiplier, weekly_off_ot_multiplier, holiday_ot_multiplier, overtime_cutoff_day, ot_approval_deadline_days, ot_deadline_unit, post_payroll_correction_days, updated_by, created_at, updated_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, NOW(), NOW())")
            ->execute([$origSettings['company_key'], $origSettings['daily_working_hours_method'], $origSettings['standard_daily_working_hours'], $origSettings['hourly_salary_basis'], $origSettings['normal_ot_multiplier'], $origSettings['weekly_off_ot_multiplier'], $origSettings['holiday_ot_multiplier'], $origSettings['overtime_cutoff_day'], $origSettings['ot_approval_deadline_days'], $origSettings['ot_deadline_unit'], $origSettings['post_payroll_correction_days'], $origSettings['updated_by']]);
    }
    @array_map('unlink', glob($tmpDir . DIRECTORY_SEPARATOR . '*'));
    @rmdir($tmpDir);
}

echo "\nSUMMARY: Passed=$passed, Failed=$failed\n";
exit($failed > 0 ? 1 : 0);
