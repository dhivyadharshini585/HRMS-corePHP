<?php
declare(strict_types=1);

/**
 * TeamRequestsHrAdminIsolationTest.php
 *
 * Stage 6: Team Member Requests - HR Admin Hierarchy Isolation Test Suite.
 * Runs exclusively against hrms_backend_test via TestConnectionBridge + local HTTP router.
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
        $extra = $debugRes !== null ? ' | status=' . ($debugRes['status'] ?? '?') . ' body=' . substr(json_encode($debugRes['body'] ?? null), 0, 200) : '';
        echo "FAIL [$label]$extra\n";
    }
}

$port = 18109;
$tmpDir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'hrms_tr_stage6_' . uniqid();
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

function apiCall(string $method, string $path, int $userId, array $payload = []): array {
    global $port;
    $token = Auth::generateToken($userId);
    $url = "http://localhost:$port$path";
    $ch = curl_init($url);
    $headers = [
        "Authorization: Bearer $token",
        "Accept: application/json",
    ];
    curl_setopt($ch, CURLOPT_PROXY, '');
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_CUSTOMREQUEST, $method);
    if (in_array($method, ['POST', 'PUT', 'PATCH'], true)) {
        $json = json_encode($payload);
        $headers[] = "Content-Type: application/json";
        curl_setopt($ch, CURLOPT_POSTFIELDS, $json);
    }
    curl_setopt($ch, CURLOPT_HTTPHEADER, $headers);
    curl_setopt($ch, CURLOPT_TIMEOUT, 10);
    $raw = curl_exec($ch);
    $status = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    $decoded = is_string($raw) ? json_decode($raw, true) : null;
    return [
        'status' => $status,
        'body' => is_array($decoded) ? $decoded : ['raw' => $raw],
    ];
}

$createdUserIds = [];
$createdEmpIds = [];
$createdRequestIds = [];
$createdJobIds = [];
$createdDeptId = null;
$createdDesigId = null;
$notifMaxIdBefore = (int)$db->query("SELECT COALESCE(MAX(id), 0) FROM notifications")->fetchColumn();

try {
    $suffix = (string)time() . '_' . rand(100, 999);

    // Ensure roles exist
    $roleIds = [];
    foreach (['Super Admin', 'HR Admin', 'HR Executive', 'Manager', 'Employee', 'Finance/Payroll Admin'] as $rName) {
        $stmt = $db->prepare("SELECT id FROM roles WHERE name = ? LIMIT 1");
        $stmt->execute([$rName]);
        $rid = $stmt->fetchColumn();
        if (!$rid) {
            throw new RuntimeException("Missing role '$rName' in test DB");
        }
        $roleIds[$rName] = (int)$rid;
    }

    // Department & Designation
    $deptId = (int)$db->query("SELECT id FROM departments LIMIT 1")->fetchColumn();
    if ($deptId <= 0) {
        $db->prepare("INSERT INTO departments (name, description, created_at, updated_at) VALUES (?, 'Stage 6 test dept', NOW(), NOW())")
            ->execute(["Stage6 Dept $suffix"]);
        $deptId = (int)$db->lastInsertId();
        $createdDeptId = $deptId;
    }
    $desigId = (int)$db->query("SELECT id FROM designations LIMIT 1")->fetchColumn();
    if ($desigId <= 0) {
        $db->prepare("INSERT INTO designations (title, description, created_at, updated_at) VALUES (?, 'Stage 6 test desig', NOW(), NOW())")
            ->execute(["Stage6 Desig $suffix"]);
        $desigId = (int)$db->lastInsertId();
        $createdDesigId = $desigId;
    }

    $createUserAndEmp = function (string $tag, string $roleName, ?int $managerEmpId = null, bool $withEmployee = true) use ($db, $roleIds, $deptId, $desigId, $suffix, &$createdUserIds, &$createdEmpIds): array {
        $email = "s6_{$tag}_{$suffix}@test.local";
        $hash = password_hash('Test@123', PASSWORD_BCRYPT);
        $db->prepare("INSERT INTO users (name, email, password, created_at, updated_at) VALUES (?, ?, ?, NOW(), NOW())")
            ->execute(["Stage6 $tag", $email, $hash]);
        $uid = (int)$db->lastInsertId();
        $createdUserIds[] = $uid;

        $db->prepare("INSERT INTO model_has_roles (role_id, model_type, model_id) VALUES (?, 'App\\\\Models\\\\User', ?)")
            ->execute([$roleIds[$roleName], $uid]);

        $empId = null;
        if ($withEmployee) {
            $empCode = "S6-{$tag}-" . substr($suffix, -5);
            $db->prepare("INSERT INTO employees (employee_code, first_name, last_name, email, department_id, designation_id, manager_id, employment_status, date_of_joining, user_id, created_at, updated_at) VALUES (?, ?, 'User', ?, ?, ?, ?, 'Active', '2025-01-01', ?, NOW(), NOW())")
                ->execute([$empCode, "S6_$tag", $email, $deptId, $desigId, $managerEmpId, $uid]);
            $empId = (int)$db->lastInsertId();
            $createdEmpIds[] = $empId;
        }
        return ['user_id' => $uid, 'employee_id' => $empId];
    };

    $superAdmin = $createUserAndEmp('sa', 'Super Admin', null, true);
    $hrAdminA = $createUserAndEmp('hra', 'HR Admin', null, true);
    $mgrA1 = $createUserAndEmp('m1', 'Manager', $hrAdminA['employee_id'], true);
    $subMgrA2 = $createUserAndEmp('m2', 'Manager', $mgrA1['employee_id'], true);
    $hrAdminB = $createUserAndEmp('hrb', 'HR Admin', null, true);
    $mgrB1 = $createUserAndEmp('mb', 'Manager', $hrAdminB['employee_id'], true);
    $unlinkedHrAdmin = $createUserAndEmp('uhra', 'HR Admin', null, false);
    $hrExec = $createUserAndEmp('hre', 'HR Executive', $hrAdminA['employee_id'], true);
    $subMgrUnderHre = $createUserAndEmp('mhre', 'Manager', $hrExec['employee_id'], true);
    $employee = $createUserAndEmp('emp', 'Employee', $mgrA1['employee_id'], true);
    $payrollAdmin = $createUserAndEmp('pay', 'Finance/Payroll Admin', null, true);

    $basePayload = function (string $title) use ($deptId, $desigId): array {
        return [
            'role_title' => $title,
            'department_id' => $deptId,
            'designation_id' => $desigId,
            'headcount_requested' => 1,
            'employment_type' => 'Full-time',
            'priority' => 'Medium',
            'business_justification' => "Stage 6 isolation test: $title",
        ];
    };

    // 1. Create requests
    $rA1 = apiCall('POST', '/api/team-requests', $mgrA1['user_id'], $basePayload("Role A1 $suffix"));
    assertTrue($rA1['status'] === 201 && !empty($rA1['body']['data']['id']), 'Mgr A1 creates reqA1 (201)', $rA1);
    $reqA1Id = (int)($rA1['body']['data']['id'] ?? 0);
    if ($reqA1Id > 0) $createdRequestIds[] = $reqA1Id;

    $rA2 = apiCall('POST', '/api/team-requests', $subMgrA2['user_id'], $basePayload("Role A2 $suffix"));
    assertTrue($rA2['status'] === 201 && !empty($rA2['body']['data']['id']), 'SubMgr A2 creates reqA2 (201)');
    $reqA2Id = (int)($rA2['body']['data']['id'] ?? 0);
    if ($reqA2Id > 0) $createdRequestIds[] = $reqA2Id;

    $rUnderHre = apiCall('POST', '/api/team-requests', $subMgrUnderHre['user_id'], $basePayload("Role UnderHRE $suffix"));
    assertTrue($rUnderHre['status'] === 201 && !empty($rUnderHre['body']['data']['id']), 'SubMgrUnderHRE creates reqUnderHre (201)');
    $reqUnderHreId = (int)($rUnderHre['body']['data']['id'] ?? 0);
    if ($reqUnderHreId > 0) $createdRequestIds[] = $reqUnderHreId;

    $rB1 = apiCall('POST', '/api/team-requests', $mgrB1['user_id'], $basePayload("Role B1 $suffix"));
    assertTrue($rB1['status'] === 201 && !empty($rB1['body']['data']['id']), 'Mgr B1 creates reqB1 (201)');
    $reqB1Id = (int)($rB1['body']['data']['id'] ?? 0);
    if ($reqB1Id > 0) $createdRequestIds[] = $reqB1Id;

    $rHRA = apiCall('POST', '/api/team-requests', $hrAdminA['user_id'], $basePayload("Role HRA $suffix"));
    assertTrue($rHRA['status'] === 201 && !empty($rHRA['body']['data']['id']), 'HR Admin A creates own reqHRA (201)');
    $reqHRAId = (int)($rHRA['body']['data']['id'] ?? 0);
    if ($reqHRAId > 0) $createdRequestIds[] = $reqHRAId;

    $rEmpPost = apiCall('POST', '/api/team-requests', $employee['user_id'], $basePayload("Role Emp $suffix"));
    assertTrue($rEmpPost['status'] === 403, 'Employee cannot create team request (403)');

    // 2. Notification isolation check (when POST /api/team-requests ran for reqA1)
    $reqA1Code = (string)($rA1['body']['data']['request_code'] ?? '');
    $notifCols = $db->query("SHOW COLUMNS FROM notifications")->fetchAll(PDO::FETCH_COLUMN);
    $notifTargetCol = in_array('user_id', $notifCols, true) ? 'user_id' : (in_array('notifiable_id', $notifCols, true) ? 'notifiable_id' : null);
    if ($notifTargetCol !== null && $reqA1Code !== '') {
        $stmtN = $db->prepare("SELECT $notifTargetCol, data FROM notifications WHERE id > ? AND data LIKE ?");
        $stmtN->execute([$notifMaxIdBefore, "%$reqA1Code%"]);
        $nRows = $stmtN->fetchAll();
        $notifiedIds = array_map(fn($r) => (int)$r[$notifTargetCol], $nRows);
        $nDebug = ['status' => 200, 'body' => $nRows];
        assertTrue(in_array($hrAdminA['user_id'], $notifiedIds, true), 'Hierarchy HR Admin A notified for reqA1', $nDebug);
        assertTrue(!in_array($hrAdminB['user_id'], $notifiedIds, true), 'Unrelated HR Admin B NOT notified for reqA1', $nDebug);
        assertTrue(in_array($superAdmin['user_id'], $notifiedIds, true), 'Super Admin notified for reqA1', $nDebug);
    }

    // 3. GET /api/team-requests list scoping
    $extractIds = fn(array $res): array => array_map(fn($row) => (int)$row['id'], $res['body']['data'] ?? []);

    $listHRA = apiCall('GET', '/api/team-requests?per_page=100', $hrAdminA['user_id']);
    $idsHRA = $extractIds($listHRA);
    assertTrue($listHRA['status'] === 200, 'HR Admin A list returns 200');
    assertTrue(in_array($reqA1Id, $idsHRA, true) && in_array($reqA2Id, $idsHRA, true) && in_array($reqHRAId, $idsHRA, true), 'HR Admin A sees direct, indirect, and own requests');
    assertTrue(!in_array($reqB1Id, $idsHRA, true), 'HR Admin A does NOT see HR Admin B request');

    $listHRB = apiCall('GET', '/api/team-requests?per_page=100', $hrAdminB['user_id']);
    $idsHRB = $extractIds($listHRB);
    assertTrue($listHRB['status'] === 200, 'HR Admin B list returns 200');
    assertTrue(in_array($reqB1Id, $idsHRB, true), 'HR Admin B sees reqB1');
    assertTrue(!in_array($reqA1Id, $idsHRB, true) && !in_array($reqA2Id, $idsHRB, true) && !in_array($reqHRAId, $idsHRB, true), 'HR Admin B does NOT see HR Admin A requests');

    $listUnlinked = apiCall('GET', '/api/team-requests?per_page=100', $unlinkedHrAdmin['user_id']);
    assertTrue($listUnlinked['status'] === 200 && empty($listUnlinked['body']['data']), 'Unlinked HR Admin receives empty list');

    $listSA = apiCall('GET', '/api/team-requests?per_page=100', $superAdmin['user_id']);
    $idsSA = $extractIds($listSA);
    assertTrue($listSA['status'] === 200 && in_array($reqA1Id, $idsSA, true) && in_array($reqB1Id, $idsSA, true), 'Super Admin sees all requests');

    $listMgrA1 = apiCall('GET', '/api/team-requests?per_page=100', $mgrA1['user_id']);
    $idsMgrA1 = $extractIds($listMgrA1);
    assertTrue($listMgrA1['status'] === 200 && in_array($reqA1Id, $idsMgrA1, true) && !in_array($reqA2Id, $idsMgrA1, true) && !in_array($reqB1Id, $idsMgrA1, true), 'Manager sees only own requests');

    $listPay = apiCall('GET', '/api/team-requests?per_page=100', $payrollAdmin['user_id']);
    assertTrue($listPay['status'] === 200 && empty($listPay['body']['data']), 'Finance/Payroll Admin sees empty own-requests list on GET /api/team-requests', $listPay);

    // 4. GET /api/team-requests/{id} IDOR protection
    assertTrue(apiCall('GET', "/api/team-requests/$reqA1Id", $hrAdminA['user_id'])['status'] === 200, 'HR Admin A views reqA1 (200)');
    assertTrue(apiCall('GET', "/api/team-requests/$reqA2Id", $hrAdminA['user_id'])['status'] === 200, 'HR Admin A views indirect reqA2 (200)');
    assertTrue(apiCall('GET', "/api/team-requests/$reqHRAId", $hrAdminA['user_id'])['status'] === 200, 'HR Admin A views own reqHRA (200)');
    assertTrue(apiCall('GET', "/api/team-requests/$reqB1Id", $hrAdminA['user_id'])['status'] === 403, 'HR Admin A blocked from reqB1 (403)');
    assertTrue(apiCall('GET', "/api/team-requests/$reqA1Id", $hrAdminB['user_id'])['status'] === 403, 'HR Admin B blocked from reqA1 (403)');
    assertTrue(apiCall('GET', "/api/team-requests/$reqA1Id", $unlinkedHrAdmin['user_id'])['status'] === 403, 'Unlinked HR Admin blocked from reqA1 (403)');
    assertTrue(apiCall('GET', "/api/team-requests/$reqB1Id", $superAdmin['user_id'])['status'] === 200, 'Super Admin views reqB1 (200)');

    // 5. PUT request-info
    $riB = apiCall('PUT', "/api/team-requests/$reqA1Id/request-info", $hrAdminB['user_id'], ['clarification_notes' => 'Cross info']);
    assertTrue($riB['status'] === 403, 'HR Admin B blocked from request-info on reqA1 (403)', $riB);
    $riSelf = apiCall('PUT', "/api/team-requests/$reqHRAId/request-info", $hrAdminA['user_id'], ['clarification_notes' => 'Self info']);
    assertTrue($riSelf['status'] === 403, 'HR Admin A blocked from self request-info on reqHRA (403)', $riSelf);
    $riA1 = apiCall('PUT', "/api/team-requests/$reqA1Id/request-info", $hrAdminA['user_id'], ['clarification_notes' => 'Need budget']);
    assertTrue($riA1['status'] === 200, 'HR Admin A request-info on reqA1 (200)', $riA1);
    $riHREOut = apiCall('PUT', "/api/team-requests/$reqA2Id/request-info", $hrExec['user_id'], ['clarification_notes' => 'Cross-branch info']);
    assertTrue($riHREOut['status'] === 403, 'HR Executive blocked from request-info outside own hierarchy on reqA2 (403)', $riHREOut);
    $riA2ByHra = apiCall('PUT', "/api/team-requests/$reqA2Id/request-info", $hrAdminA['user_id'], ['clarification_notes' => 'HRA info on A2']);
    assertTrue($riA2ByHra['status'] === 200, 'HR Admin A request-info on indirect reqA2 (200)', $riA2ByHra);
    $riHREIn = apiCall('PUT', "/api/team-requests/$reqUnderHreId/request-info", $hrExec['user_id'], ['clarification_notes' => 'HR Exec info']);
    assertTrue($riHREIn['status'] === 200, 'HR Executive request-info allowed within own hierarchy on reqUnderHre (200)', $riHREIn);

    // 6. PUT resubmit
    $rsA1 = apiCall('PUT', "/api/team-requests/$reqA1Id/resubmit", $mgrA1['user_id'], ['clarification_response' => 'Updated budget']);
    assertTrue($rsA1['status'] === 200, 'Mgr A1 resubmits reqA1 (200)', $rsA1);
    $rsA2 = apiCall('PUT', "/api/team-requests/$reqA2Id/resubmit", $subMgrA2['user_id'], ['clarification_response' => 'Updated info']);
    assertTrue($rsA2['status'] === 200, 'SubMgr A2 resubmits reqA2 (200)', $rsA2);

    // 7. PUT approve & reject
    assertTrue(apiCall('PUT', "/api/team-requests/$reqA1Id/approve", $hrAdminB['user_id'], ['reviewer_remarks' => 'Cross approve'])['status'] === 403, 'HR Admin B blocked from approving reqA1 (403)');
    $rejCross = apiCall('PUT', "/api/team-requests/$reqA2Id/reject", $hrAdminB['user_id'], ['reviewer_remarks' => 'Cross reject']);
    assertTrue($rejCross['status'] === 403, 'HR Admin B blocked from rejecting reqA2 (403)', $rejCross);
    assertTrue(apiCall('PUT', "/api/team-requests/$reqHRAId/approve", $hrAdminA['user_id'], ['reviewer_remarks' => 'Self approve'])['status'] === 403, 'HR Admin A blocked from self-approving reqHRA (403)');
    $rejSelf = apiCall('PUT', "/api/team-requests/$reqHRAId/reject", $hrAdminA['user_id'], ['reviewer_remarks' => 'Self reject']);
    assertTrue($rejSelf['status'] === 403, 'HR Admin A blocked from self-rejecting reqHRA (403)', $rejSelf);

    $appA1 = apiCall('PUT', "/api/team-requests/$reqA1Id/approve", $hrAdminA['user_id'], ['reviewer_remarks' => 'Approved direct']);
    assertTrue($appA1['status'] === 200 && (($appA1['body']['data']['status'] ?? '') === 'Approved'), 'HR Admin A approves direct reqA1 (200)');
    if (!empty($appA1['body']['data']['linked_job_id'])) $createdJobIds[] = (int)$appA1['body']['data']['linked_job_id'];

    $appA2 = apiCall('PUT', "/api/team-requests/$reqA2Id/approve", $hrAdminA['user_id'], ['reviewer_remarks' => 'Approved indirect']);
    assertTrue($appA2['status'] === 200 && (($appA2['body']['data']['status'] ?? '') === 'Approved'), 'HR Admin A approves indirect reqA2 (200)');
    if (!empty($appA2['body']['data']['linked_job_id'])) $createdJobIds[] = (int)$appA2['body']['data']['linked_job_id'];

    $rejB1 = apiCall('PUT', "/api/team-requests/$reqB1Id/reject", $hrAdminB['user_id'], ['reviewer_remarks' => 'Rejected B1']);
    assertTrue($rejB1['status'] === 200 && (($rejB1['body']['data']['status'] ?? '') === 'Rejected'), 'HR Admin B rejects direct reqB1 (200)', $rejB1);

    $appHRA = apiCall('PUT', "/api/team-requests/$reqHRAId/approve", $superAdmin['user_id'], ['reviewer_remarks' => 'SA override']);
    assertTrue($appHRA['status'] === 200 && (($appHRA['body']['data']['status'] ?? '') === 'Approved'), 'Super Admin approves reqHRA (200)');
    if (!empty($appHRA['body']['data']['linked_job_id'])) $createdJobIds[] = (int)$appHRA['body']['data']['linked_job_id'];

    // 8. PUT cancel
    $rCancel = apiCall('POST', '/api/team-requests', $mgrA1['user_id'], $basePayload("Role Cancel $suffix"));
    $reqCancelId = (int)($rCancel['body']['data']['id'] ?? 0);
    if ($reqCancelId > 0) $createdRequestIds[] = $reqCancelId;
    $resCancel = apiCall('PUT', "/api/team-requests/$reqCancelId/cancel", $mgrA1['user_id'], ['reason' => 'No longer needed']);
    assertTrue($reqCancelId > 0 && $resCancel['status'] === 200, 'Mgr A1 cancels own request (200)', $resCancel);

    // 9. Cross-department Manager Team Request submission & validation
    $db->prepare("INSERT INTO departments (name, description, created_at, updated_at) VALUES (?, 'Cross-dept test', NOW(), NOW())")
        ->execute(["CrossDept $suffix"]);
    $otherDeptId = (int)$db->lastInsertId();

    $crossPayload = $basePayload("CrossDept Vacancy $suffix");
    $crossPayload['department_id'] = $otherDeptId;
    $rCross = apiCall('POST', '/api/team-requests', $mgrA1['user_id'], $crossPayload);
    $reqCrossId = (int)($rCross['body']['data']['id'] ?? 0);
    if ($reqCrossId > 0) $createdRequestIds[] = $reqCrossId;
    assertTrue(
        $rCross['status'] === 201
        && $reqCrossId > 0
        && (int)($rCross['body']['data']['department_id'] ?? 0) === $otherDeptId
        && (int)($rCross['body']['data']['designation_id'] ?? 0) === $desigId
        && (int)($rCross['body']['data']['manager_employee_id'] ?? 0) === $mgrA1['employee_id'],
        'Mgr A1 submits cross-department request (201) with target department_id and own manager_employee_id',
        $rCross
    );

    // Invalid department & designation rejected with 422
    $badDeptPayload = $basePayload("BadDept $suffix");
    $badDeptPayload['department_id'] = 99999999;
    $rBadDept = apiCall('POST', '/api/team-requests', $mgrA1['user_id'], $badDeptPayload);
    assertTrue($rBadDept['status'] === 422, 'Non-existent department_id rejected with 422', $rBadDept);

    $badDesigPayload = $basePayload("BadDesig $suffix");
    $badDesigPayload['department_id'] = $otherDeptId;
    $badDesigPayload['designation_id'] = 99999999;
    $rBadDesig = apiCall('POST', '/api/team-requests', $mgrA1['user_id'], $badDesigPayload);
    assertTrue($rBadDesig['status'] === 422, 'Non-existent designation_id rejected with 422', $rBadDesig);

    // Cross-department request follows requesting Manager's hierarchy isolation & approval routing
    assertTrue(
        apiCall('GET', "/api/team-requests/$reqCrossId", $mgrB1['user_id'])['status'] === 403
        && apiCall('GET', "/api/team-requests/$reqCrossId", $hrAdminB['user_id'])['status'] === 403
        && apiCall('GET', "/api/team-requests/$reqCrossId", $mgrA1['user_id'])['status'] === 200
        && apiCall('GET', "/api/team-requests/$reqCrossId", $hrAdminA['user_id'])['status'] === 200,
        'Cross-department request preserves requesting Manager ownership and HR Admin hierarchy isolation'
    );

    // Cross-department request under HR Executive notifies HR Exec & HR Admin A, remains view-only for HR Exec
    $crossHrePayload = $basePayload("CrossDept HRE $suffix");
    $crossHrePayload['department_id'] = $otherDeptId;
    $rCrossHre = apiCall('POST', '/api/team-requests', $subMgrUnderHre['user_id'], $crossHrePayload);
    $reqCrossHreId = (int)($rCrossHre['body']['data']['id'] ?? 0);
    if ($reqCrossHreId > 0) $createdRequestIds[] = $reqCrossHreId;
    assertTrue(
        $rCrossHre['status'] === 201
        && apiCall('GET', "/api/team-requests/$reqCrossHreId", $hrExec['user_id'])['status'] === 200
        && apiCall('PUT', "/api/team-requests/$reqCrossHreId/approve", $hrExec['user_id'], ['remarks' => 'No'])['status'] === 403
        && apiCall('PUT', "/api/team-requests/$reqCrossHreId/approve", $hrAdminB['user_id'], ['remarks' => 'No'])['status'] === 403,
        'Cross-department request preserves HR Executive view-only visibility and blocks out-of-hierarchy HR Admin B'
    );
} finally {
    proc_terminate($serverProc);
    @proc_close($serverProc);

    // Cleanup synthetic test records from hrms_backend_test
    $db->prepare("DELETE FROM notifications WHERE id > ?")->execute([$notifMaxIdBefore]);
    if (!empty($createdRequestIds)) {
        $in = implode(',', array_map('intval', $createdRequestIds));
        $db->exec("DELETE FROM team_member_requests WHERE id IN ($in)");
    }
    if (!empty($createdJobIds)) {
        $in = implode(',', array_map('intval', $createdJobIds));
        $db->exec("DELETE FROM job_openings WHERE id IN ($in)");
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
    if ($createdDesigId !== null) {
        $db->prepare("DELETE FROM designations WHERE id = ?")->execute([$createdDesigId]);
    }
    if ($createdDeptId !== null) {
        $db->prepare("DELETE FROM departments WHERE id = ?")->execute([$createdDeptId]);
    }
    if (!empty($otherDeptId)) {
        $db->prepare("DELETE FROM departments WHERE id = ?")->execute([$otherDeptId]);
    }
    @array_map('unlink', glob($tmpDir . DIRECTORY_SEPARATOR . '*'));
    @rmdir($tmpDir);
}

echo "\nSUMMARY: Passed=$passed, Failed=$failed\n";
exit($failed > 0 ? 1 : 0);
