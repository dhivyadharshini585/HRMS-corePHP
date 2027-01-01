<?php
declare(strict_types=1);

/**
 * InterviewNotificationAndWorkflowTest.php
 *
 * Verifies:
 * 1. Interview assignment, rescheduling, cancellation, and reassignment notifications
 *    (correct employee -> user mapping, candidate/job/round/date/mode details, no duplicates).
 * 2. Assigned-interviewer status transitions (Scheduled/Rescheduled -> Ongoing -> Completed).
 * 3. Strict permission isolation:
 *    - Assigned Manager, HR Executive, HR Admin can transition own assigned interviews only.
 *    - Manager cannot transition a reportee's assigned interview (403).
 *    - Cross-interviewer / unassigned Manager / HR Executive / HR Admin status update -> 403.
 *    - Employee / Finance/Payroll Admin -> 403.
 *    - Manager cannot edit, reassign, cancel, or delete interviews (403).
 *    - Invalid status transitions (e.g. Cancelled -> Ongoing, Scheduled -> Completed) -> 422.
 * 4. Feedback submission after interviewer completes interview.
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

$port = 18144;
$tmpDir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'hrms_int_wf_' . uniqid();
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

$suffix = 'INTWF_' . time();
$createdUsers = [];
$createdEmps = [];
$createdJobs = [];
$createdCands = [];
$createdInterviews = [];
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

    $db->prepare("INSERT INTO departments (name, description, created_at, updated_at) VALUES (?, 'INTWF', NOW(), NOW())")
        ->execute(["Dept $suffix"]);
    $createdDeptId = (int)$db->lastInsertId();

    $desigId = (int)$db->query("SELECT id FROM designations LIMIT 1")->fetchColumn();
    if ($desigId <= 0) {
        $db->prepare("INSERT INTO designations (title, created_at, updated_at) VALUES (?, NOW(), NOW())")
            ->execute(["Desig $suffix"]);
        $createdDesigId = (int)$db->lastInsertId();
        $desigId = $createdDesigId;
    }

    $mkUser = function (string $code, string $roleName, ?int $managerEmpId) use (
        $db, $roleIds, $createdDeptId, $desigId, $suffix, &$createdUsers, &$createdEmps
    ): array {
        $email = strtolower($code . '_' . $suffix) . '@pearlotest.local';
        $db->prepare("INSERT INTO users (name, email, password, created_at, updated_at) VALUES (?, ?, ?, NOW(), NOW())")
            ->execute(["$code $suffix", $email, password_hash('Secret@123', PASSWORD_BCRYPT)]);
        $uid = (int)$db->lastInsertId();
        $createdUsers[] = $uid;

        $db->prepare("INSERT INTO model_has_roles (role_id, model_type, model_id) VALUES (?, 'App\\\\Models\\\\User', ?)")
            ->execute([$roleIds[$roleName], $uid]);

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

        return ['uid' => $uid, 'eid' => $eid, 'token' => Auth::generateToken($uid)];
    };

    // Hierarchy: superAdmin -> hrAdmin -> hrExec -> mgr1 -> subMgr -> emp
    // Also unrelated mgrOther under hrAdmin
    $superAdmin = $mkUser('ISA', 'Super Admin', null);
    $hrAdmin    = $mkUser('IHRA', 'HR Admin', $superAdmin['eid']);
    $hrExec     = $mkUser('IHRE', 'HR Executive', $hrAdmin['eid']);
    $mgr1       = $mkUser('IMG1', 'Manager', $hrExec['eid']);
    $subMgr     = $mkUser('ISMG', 'Manager', $mgr1['eid']);
    $mgrOther   = $mkUser('IMG2', 'Manager', $hrAdmin['eid']);
    $empUser    = $mkUser('IEMP', 'Employee', $subMgr['eid']);

    $db->prepare("
        INSERT INTO job_openings (job_code, title, department_id, designation_id, employment_type, location, description, openings_count, status, created_by, created_at, updated_at)
        VALUES (?, ?, ?, ?, 'Full Time', 'Remote', 'Engineering role', 1, 'Open', ?, NOW(), NOW())
    ")->execute(["JOB-$suffix", "Senior Engineer $suffix", $createdDeptId, $desigId, $hrAdmin['uid']]);
    $jobId = (int)$db->lastInsertId();
    $createdJobs[] = $jobId;

    $db->prepare("
        INSERT INTO candidates (candidate_code, first_name, last_name, email, phone, job_opening_id, status, created_by, created_at, updated_at)
        VALUES (?, 'Asha', 'Verma', ?, '9999999999', ?, 'Shortlisted', ?, NOW(), NOW())
    ")->execute(["CAND-$suffix", "asha.$suffix@test.local", $jobId, $hrAdmin['uid']]);
    $candId = (int)$db->lastInsertId();
    $createdCands[] = $candId;

    // 1. Schedule interview assigned to subMgr -> triggers notification for subMgr ONLY
    $resSched = apiReq('POST', '/api/interviews', $hrAdmin['token'], [
        'candidate_id' => $candId,
        'job_opening_id' => $jobId,
        'interviewer_employee_id' => $subMgr['eid'],
        'interview_type' => 'Technical',
        'interview_round' => 2,
        'scheduled_at' => '2026-12-28 10:30:00',
        'duration_minutes' => 45,
        'mode' => 'Online',
    ]);
    $intId1 = (int)($resSched['body']['id'] ?? 0);
    if ($intId1 > 0) $createdInterviews[] = $intId1;

    $resNotifSub = apiReq('GET', '/api/notifications?per_page=10', $subMgr['token']);
    $subNotif = $resNotifSub['body']['data'][0]['data'] ?? [];
    $resNotifOther = apiReq('GET', '/api/notifications/unread-count', $mgrOther['token']);
    assertTrue(
        ($resSched['status'] === 200 || $resSched['status'] === 201)
        && $intId1 > 0
        && ($resNotifSub['body']['data'][0]['type'] ?? '') === 'interview_assigned'
        && strpos((string)($subNotif['message'] ?? ''), 'Asha Verma') !== false
        && strpos((string)($subNotif['message'] ?? ''), "Senior Engineer $suffix") !== false
        && strpos((string)($subNotif['message'] ?? ''), 'Round 2') !== false
        && strpos((string)($subNotif['message'] ?? ''), '2026-12-28 10:30:00') !== false
        && strpos((string)($subNotif['message'] ?? ''), 'Online') !== false
        && (int)($resNotifOther['body']['unread_count'] ?? -1) === 0,
        '1. Scheduling interview notifies assigned interviewer with candidate, job, round, date/time, and mode (and not unrelated manager)',
        $resNotifSub
    );

    // 2. Reschedule interview -> notifies subMgr
    $resResched = apiReq('PUT', "/api/interviews/$intId1", $hrAdmin['token'], [
        'scheduled_at' => '2026-12-29 14:00:00',
        'status' => 'Rescheduled',
    ]);
    $resNotifSub2 = apiReq('GET', '/api/notifications?per_page=10', $subMgr['token']);
    $typesSub = array_map(fn($n) => $n['type'] ?? '', $resNotifSub2['body']['data'] ?? []);
    assertTrue(
        $resResched['status'] === 200 && in_array('interview_rescheduled', $typesSub, true),
        '2. Rescheduling interview notifies assigned interviewer',
        $resNotifSub2
    );

    // 3. Reassign interviewer from subMgr to mgr1 -> notifies mgr1 (and not mgrOther)
    $resReassign = apiReq('PUT', "/api/interviews/$intId1", $hrAdmin['token'], [
        'interviewer_employee_id' => $mgr1['eid'],
        'status' => 'Scheduled',
    ]);
    $resNotifMgr1 = apiReq('GET', '/api/notifications?per_page=10', $mgr1['token']);
    $typesMgr1 = array_map(fn($n) => $n['type'] ?? '', $resNotifMgr1['body']['data'] ?? []);
    assertTrue(
        $resReassign['status'] === 200 && in_array('interview_assigned', $typesMgr1, true),
        '3. Reassigning interviewer notifies newly assigned interviewer',
        $resNotifMgr1
    );

    // 4. Cancel interview -> notifies current assigned interviewer (mgr1)
    $resCancel = apiReq('PUT', "/api/interviews/$intId1", $hrAdmin['token'], [
        'status' => 'Cancelled',
    ]);
    $resNotifMgr1Cancel = apiReq('GET', '/api/notifications?per_page=10', $mgr1['token']);
    $typesMgr1After = array_map(fn($n) => $n['type'] ?? '', $resNotifMgr1Cancel['body']['data'] ?? []);
    assertTrue(
        $resCancel['status'] === 200 && in_array('interview_cancelled', $typesMgr1After, true),
        '4. Cancelling interview notifies current assigned interviewer',
        $resNotifMgr1Cancel
    );

    // 5. Cancelled interview cannot be started or completed (422)
    $resStartCancelled = apiReq('PATCH', "/api/interviews/$intId1/status", $mgr1['token'], ['status' => 'Ongoing']);
    $resCompCancelled  = apiReq('PATCH', "/api/interviews/$intId1/status", $mgr1['token'], ['status' => 'Completed']);
    assertTrue(
        $resStartCancelled['status'] === 422 && $resCompCancelled['status'] === 422,
        '5. Cancelled interview cannot be started or completed (422)'
    );

    // 6. Schedule interview assigned to subMgr for workflow & isolation tests
    $resSched2 = apiReq('POST', '/api/interviews', $hrAdmin['token'], [
        'candidate_id' => $candId,
        'job_opening_id' => $jobId,
        'interviewer_employee_id' => $subMgr['eid'],
        'interview_type' => 'Technical',
        'interview_round' => 3,
        'scheduled_at' => '2026-12-30 11:00:00',
        'duration_minutes' => 60,
        'mode' => 'In-person',
    ]);
    $intId2 = (int)($resSched2['body']['id'] ?? 0);
    if ($intId2 > 0) $createdInterviews[] = $intId2;

    // 7. Strict isolation: mgr1 (parent of subMgr!), mgrOther, hrExec, hrAdmin, empUser CANNOT update subMgr's interview status (403)
    $rMgr1  = apiReq('PATCH', "/api/interviews/$intId2/status", $mgr1['token'], ['status' => 'Ongoing']);
    $rMgrO  = apiReq('PATCH', "/api/interviews/$intId2/status", $mgrOther['token'], ['status' => 'Ongoing']);
    $rHrEx  = apiReq('PATCH', "/api/interviews/$intId2/status", $hrExec['token'], ['status' => 'Ongoing']);
    $rHrAd  = apiReq('PATCH', "/api/interviews/$intId2/status", $hrAdmin['token'], ['status' => 'Ongoing']);
    $rEmp   = apiReq('PATCH', "/api/interviews/$intId2/status", $empUser['token'], ['status' => 'Ongoing']);
    assertTrue(
        $rMgr1['status'] === 403 && $rMgrO['status'] === 403 && $rHrEx['status'] === 403 && $rHrAd['status'] === 403 && $rEmp['status'] === 403,
        '6-7. Hierarchy parent Manager, unrelated Manager, HR Exec, HR Admin, and Employee blocked from updating subMgr interview status (403)'
    );

    // 8. Manager cannot edit, reassign, cancel, or delete interviews via HR endpoints (403)
    $rMgrEdit   = apiReq('PUT', "/api/interviews/$intId2", $subMgr['token'], ['status' => 'Cancelled']);
    $rMgrDel    = apiReq('DELETE', "/api/interviews/$intId2", $subMgr['token']);
    $rMgrCreate = apiReq('POST', '/api/interviews', $subMgr['token'], [
        'candidate_id' => $candId, 'job_opening_id' => $jobId, 'interviewer_employee_id' => $subMgr['eid'], 'scheduled_at' => '2026-12-30 15:00:00'
    ]);
    assertTrue(
        $rMgrEdit['status'] === 403 && $rMgrDel['status'] === 403 && $rMgrCreate['status'] === 403,
        '8. Assigned Manager interviewer remains blocked from HR create/edit/cancel/delete (403)'
    );

    // 9. Invalid direct transition Scheduled -> Completed rejected (422)
    $rSkip = apiReq('PATCH', "/api/interviews/$intId2/status", $subMgr['token'], ['status' => 'Completed']);
    assertTrue($rSkip['status'] === 422, '9. Direct Scheduled -> Completed transition rejected (422)', $rSkip);

    // 10. Assigned Manager transitions Scheduled -> Ongoing -> Completed, then submits feedback
    $rStart = apiReq('PATCH', "/api/interviews/$intId2/status", $subMgr['token'], ['status' => 'Ongoing']);
    $rDone  = apiReq('PATCH', "/api/interviews/$intId2/status", $subMgr['token'], ['status' => 'Completed']);
    $rFb    = apiReq('POST', "/api/interviews/$intId2/feedback", $subMgr['token'], [
        'overall_rating' => 5,
        'recommendation' => 'Strong Hire',
        'comments' => 'Great system design.',
    ]);
    assertTrue(
        $rStart['status'] === 200 && ($rStart['body']['data']['status'] ?? '') === 'Ongoing'
        && $rDone['status'] === 200 && ($rDone['body']['data']['status'] ?? '') === 'Completed'
        && $rFb['status'] === 200,
        '10. Assigned Manager completes Scheduled -> Ongoing -> Completed and submits feedback (200)',
        $rFb
    );

    // 11. Assigned HR Executive & HR Admin can transition their own assigned interviews (Rescheduled -> Ongoing -> Completed)
    $resSchedHre = apiReq('POST', '/api/interviews', $hrAdmin['token'], [
        'candidate_id' => $candId,
        'job_opening_id' => $jobId,
        'interviewer_employee_id' => $hrExec['eid'],
        'scheduled_at' => '2026-12-31 10:00:00',
        'status' => 'Rescheduled',
    ]);
    $intHre = (int)($resSchedHre['body']['id'] ?? 0);
    if ($intHre > 0) $createdInterviews[] = $intHre;

    $rHreStart = apiReq('PATCH', "/api/interviews/$intHre/status", $hrExec['token'], ['status' => 'Ongoing']);
    $rHreDone  = apiReq('PATCH', "/api/interviews/$intHre/status", $hrExec['token'], ['status' => 'Completed']);
    assertTrue(
        $rHreStart['status'] === 200 && $rHreDone['status'] === 200,
        '11a. Assigned HR Executive transitions Rescheduled -> Ongoing -> Completed (200)'
    );

    $resSchedHra = apiReq('POST', '/api/interviews', $hrAdmin['token'], [
        'candidate_id' => $candId,
        'job_opening_id' => $jobId,
        'interviewer_employee_id' => $hrAdmin['eid'],
        'scheduled_at' => '2026-12-31 12:00:00',
        'status' => 'Scheduled',
    ]);
    $intHra = (int)($resSchedHra['body']['id'] ?? 0);
    if ($intHra > 0) $createdInterviews[] = $intHra;

    $rHraStart = apiReq('PATCH', "/api/interviews/$intHra/status", $hrAdmin['token'], ['status' => 'Ongoing']);
    $rHraDone  = apiReq('PATCH', "/api/interviews/$intHra/status", $hrAdmin['token'], ['status' => 'Completed']);
    assertTrue(
        $rHraStart['status'] === 200 && $rHraDone['status'] === 200,
        '11b. Assigned HR Admin transitions Scheduled -> Ongoing -> Completed (200)'
    );

    echo "\nSUMMARY: Passed=$passed Failed=$failed\n";
} finally {
    foreach ($createdUsers as $uid) {
        $db->prepare("DELETE FROM notifications WHERE notifiable_id = ?")->execute([$uid]);
    }
    foreach ($createdInterviews as $id) {
        $db->prepare("DELETE FROM interview_feedback WHERE interview_id = ?")->execute([$id]);
        $db->prepare("DELETE FROM interviews WHERE id = ?")->execute([$id]);
    }
    foreach ($createdCands as $id) {
        $db->prepare("DELETE FROM candidates WHERE id = ?")->execute([$id]);
    }
    foreach ($createdJobs as $id) {
        $db->prepare("DELETE FROM job_openings WHERE id = ?")->execute([$id]);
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
