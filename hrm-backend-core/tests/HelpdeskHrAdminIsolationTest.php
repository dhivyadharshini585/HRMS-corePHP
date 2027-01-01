<?php
declare(strict_types=1);

/**
 * HelpdeskHrAdminIsolationTest.php
 *
 * Stage 10B: Helpdesk - HR Admin Hierarchy Isolation & IDOR Test Suite.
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
        $extra = $debugRes !== null ? ' | status=' . ($debugRes['status'] ?? '?') . ' body=' . substr(json_encode($debugRes['body'] ?? null), 0, 260) : '';
        echo "FAIL [$label]$extra\n";
    }
}

$port = 18117;
$tmpDir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'hrms_hd_s10b_' . uniqid();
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
        $headers[] = "Content-Type: application/json";
        curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($payload));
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
$createdTicketIds = [];
$createdDeptId = null;
$createdDesigId = null;

try {
    $suffix = (string)time() . '_' . rand(100, 999);
    $roleIds = [];
    foreach (['Super Admin', 'HR Admin', 'HR Executive', 'Manager', 'Employee', 'Finance/Payroll Admin'] as $rName) {
        $stmt = $db->prepare("SELECT id FROM roles WHERE name = ? LIMIT 1");
        $stmt->execute([$rName]);
        $rid = $stmt->fetchColumn();
        if (!$rid) throw new RuntimeException("Missing role '$rName'");
        $roleIds[$rName] = (int)$rid;
    }

    $deptId = (int)$db->query("SELECT id FROM departments LIMIT 1")->fetchColumn();
    if ($deptId <= 0) {
        $db->prepare("INSERT INTO departments (name, description, created_at, updated_at) VALUES (?, 'S10B', NOW(), NOW())")->execute(["S10HD Dept $suffix"]);
        $deptId = (int)$db->lastInsertId();
        $createdDeptId = $deptId;
    }
    $desigId = (int)$db->query("SELECT id FROM designations LIMIT 1")->fetchColumn();
    if ($desigId <= 0) {
        $db->prepare("INSERT INTO designations (title, description, created_at, updated_at) VALUES (?, 'S10B', NOW(), NOW())")->execute(["S10HD Desig $suffix"]);
        $desigId = (int)$db->lastInsertId();
        $createdDesigId = $desigId;
    }

    $createUserAndEmp = function (string $tag, string $roleName, ?int $managerEmpId = null, bool $withEmployee = true) use ($db, $roleIds, $deptId, $desigId, $suffix, &$createdUserIds, &$createdEmpIds): array {
        $email = "s10hd_{$tag}_{$suffix}@test.local";
        $hash = password_hash('Test@123', PASSWORD_BCRYPT);
        $db->prepare("INSERT INTO users (name, email, password, created_at, updated_at) VALUES (?, ?, ?, NOW(), NOW())")->execute(["S10HD $tag", $email, $hash]);
        $uid = (int)$db->lastInsertId();
        $createdUserIds[] = $uid;
        $db->prepare("INSERT INTO model_has_roles (role_id, model_type, model_id) VALUES (?, 'App\\\\Models\\\\User', ?)")->execute([$roleIds[$roleName], $uid]);

        $empId = null;
        if ($withEmployee) {
            $empCode = "S10HD-{$tag}-" . substr($suffix, -4);
            $db->prepare("INSERT INTO employees (employee_code, first_name, last_name, email, department_id, designation_id, manager_id, employment_status, date_of_joining, user_id, created_at, updated_at) VALUES (?, ?, 'User', ?, ?, ?, ?, 'Active', '2025-01-01', ?, NOW(), NOW())")
                ->execute([$empCode, "S10HD_$tag", $email, $deptId, $desigId, $managerEmpId, $uid]);
            $empId = (int)$db->lastInsertId();
            $createdEmpIds[] = $empId;
        }
        return ['user_id' => $uid, 'employee_id' => $empId];
    };

    $superAdmin = $createUserAndEmp('sa', 'Super Admin', null, true);
    $hrAdminA = $createUserAndEmp('hra', 'HR Admin', $superAdmin['employee_id'], true);
    $hrExecA = $createUserAndEmp('hre', 'HR Executive', $hrAdminA['employee_id'], true);
    $mgrA1 = $createUserAndEmp('ma1', 'Manager', $hrExecA['employee_id'], true);
    $empA2 = $createUserAndEmp('ea2', 'Employee', $mgrA1['employee_id'], true);
    $hrAdminB = $createUserAndEmp('hrb', 'HR Admin', null, true);
    $empB1 = $createUserAndEmp('eb1', 'Employee', $hrAdminB['employee_id'], true);
    $finUser = $createUserAndEmp('fin', 'Finance/Payroll Admin', null, true);
    $unlinkedHrAdmin = $createUserAndEmp('uhra', 'HR Admin', null, false);
    $unlinkedHrExec = $createUserAndEmp('uhre', 'HR Executive', null, false);

    // 1. Creation & fallback removal
    $tA2 = apiCall('POST', '/api/support-tickets', $empA2['user_id'], ['problem' => 'Laptop issue', 'category' => 'IT Support', 'priority' => 'High']);
    assertTrue($tA2['status'] === 200 && (int)($tA2['body']['employee_id'] ?? 0) === $empA2['employee_id'], 'Employee A2 creates own ticket (200)', $tA2);
    $tA2Id = (int)($tA2['body']['id'] ?? 0);
    if ($tA2Id > 0) $createdTicketIds[] = $tA2Id;

    $tB1 = apiCall('POST', '/api/support-tickets', $empB1['user_id'], ['problem' => 'VPN issue', 'category' => 'IT Support', 'priority' => 'Medium']);
    assertTrue($tB1['status'] === 200 && (int)($tB1['body']['employee_id'] ?? 0) === $empB1['employee_id'], 'Employee B1 creates own ticket (200)', $tB1);
    $tB1Id = (int)($tB1['body']['id'] ?? 0);
    if ($tB1Id > 0) $createdTicketIds[] = $tB1Id;

    assertTrue(apiCall('POST', '/api/support-tickets', $hrAdminA['user_id'], ['employee_id' => $empB1['employee_id'], 'problem' => 'Cross', 'category' => 'IT Support', 'priority' => 'Low'])['status'] === 403, 'HR Admin A blocked from creating ticket for B1 (403)');
    assertTrue(apiCall('POST', '/api/support-tickets', $unlinkedHrAdmin['user_id'], ['problem' => 'Unlinked', 'category' => 'IT Support', 'priority' => 'Low'])['status'] === 403, 'Unlinked HR Admin blocked from creating ticket without employee_id (403)');

    // Assigned-agent ticket: B1 ticket assigned to HR Admin A (users.id)
    $db->prepare("INSERT INTO support_tickets (ticket_number, employee_id, assigned_to, problem, category, priority, status, created_at, updated_at) VALUES (?, ?, ?, 'Assigned to HRA', 'IT Support', 'Medium', 'Assigned', NOW(), NOW())")
        ->execute(["TKT-ASG-$suffix", $empB1['employee_id'], $hrAdminA['user_id']]);
    $tAssignedId = (int)$db->lastInsertId();
    $createdTicketIds[] = $tAssignedId;

    // 2. Listing & Counts
    $extractIds = fn(array $res): array => array_map(fn($r) => (int)$r['id'], $res['body']['data'] ?? []);
    $listA = apiCall('GET', '/api/support-tickets', $hrAdminA['user_id']);
    $idsA = $extractIds($listA);
    assertTrue($listA['status'] === 200 && in_array($tA2Id, $idsA, true) && in_array($tAssignedId, $idsA, true) && !in_array($tB1Id, $idsA, true), 'HR Admin A sees hierarchy + assigned tickets, excludes B1 unassigned ticket', $listA);

    $cntA = apiCall('GET', '/api/support-tickets-status-counts', $hrAdminA['user_id']);
    assertTrue($cntA['status'] === 200 && (int)($cntA['body']['Total'] ?? -1) === count($idsA), 'HR Admin A ticket counts match list scope', $cntA);

    $listU = apiCall('GET', '/api/support-tickets', $unlinkedHrAdmin['user_id']);
    $cntU = apiCall('GET', '/api/support-tickets-status-counts', $unlinkedHrAdmin['user_id']);
    assertTrue($listU['status'] === 200 && empty($listU['body']['data']) && (int)($cntU['body']['Total'] ?? -1) === 0, 'Unlinked HR Admin gets empty list and zero counts');

    $listSA = apiCall('GET', '/api/support-tickets', $superAdmin['user_id']);
    $idsSA = $extractIds($listSA);
    assertTrue($listSA['status'] === 200 && in_array($tA2Id, $idsSA, true) && in_array($tB1Id, $idsSA, true), 'Super Admin retains org-wide ticket list');

    $listMgr = apiCall('GET', '/api/support-tickets', $mgrA1['user_id']);
    $idsMgr = $extractIds($listMgr);
    assertTrue($listMgr['status'] === 200 && in_array($tA2Id, $idsMgr, true) && !in_array($tB1Id, $idsMgr, true), 'Manager A1 retains team ticket access');

    $listEmp = apiCall('GET', '/api/support-tickets', $empA2['user_id']);
    $idsEmp = $extractIds($listEmp);
    assertTrue($listEmp['status'] === 200 && in_array($tA2Id, $idsEmp, true) && !in_array($tB1Id, $idsEmp, true), 'Employee A2 sees own tickets only');

    // 2b. HR Executive visibility & status counts
    $listHre = apiCall('GET', '/api/support-tickets', $hrExecA['user_id']);
    $idsHre = $extractIds($listHre);
    $cntHre = apiCall('GET', '/api/support-tickets-status-counts', $hrExecA['user_id']);
    assertTrue(
        $listHre['status'] === 200 && in_array($tA2Id, $idsHre, true) && !in_array($tB1Id, $idsHre, true)
        && $cntHre['status'] === 200 && (int)($cntHre['body']['Total'] ?? -1) === count($idsHre),
        'HR Executive A sees reportee tickets and matching status counts (excludes B1)'
    );
    $listUnlHre = apiCall('GET', '/api/support-tickets', $unlinkedHrExec['user_id']);
    $cntUnlHre = apiCall('GET', '/api/support-tickets-status-counts', $unlinkedHrExec['user_id']);
    assertTrue(
        $listUnlHre['status'] === 200 && empty($listUnlHre['body']['data']) && (int)($cntUnlHre['body']['Total'] ?? -1) === 0,
        'Unlinked HR Executive fails closed with empty list and zero counts'
    );

    // 3. Status updates & IDOR
    assertTrue(apiCall('PATCH', "/api/support-tickets/$tB1Id/status", $hrAdminA['user_id'], ['status' => 'In Progress'])['status'] === 403, 'HR Admin A blocked from updating B1 unassigned ticket (403)');
    assertTrue(apiCall('PATCH', "/api/support-tickets/$tAssignedId/status", $hrAdminA['user_id'], ['status' => 'In Progress'])['status'] === 200, 'HR Admin A updates ticket assigned to self (200)');
    assertTrue(apiCall('PATCH', "/api/support-tickets/$tA2Id/status", $hrExecA['user_id'], ['status' => 'In Progress'])['status'] === 200, 'HR Executive A updates indirect reportee ticket (200)');
    assertTrue(apiCall('PATCH', "/api/support-tickets/$tB1Id/status", $hrExecA['user_id'], ['status' => 'In Progress'])['status'] === 403, 'HR Executive A blocked from updating B1 ticket (403)');
    assertTrue(apiCall('PATCH', "/api/support-tickets/$tA2Id/status", $mgrA1['user_id'], ['status' => 'Waiting'])['status'] === 200, 'Manager A1 retains status update on reportee ticket (200)');
    assertTrue(apiCall('PATCH', "/api/support-tickets/$tA2Id/status", $hrAdminA['user_id'], ['status' => 'Resolved'])['status'] === 200, 'HR Admin A updates reportee A2 ticket (200)');
    assertTrue(apiCall('PATCH', "/api/support-tickets/$tA2Id/status", $hrAdminA['user_id'], ['status' => 'BogusStatus'])['status'] === 422, 'Invalid status value rejected with 422');
    assertTrue(apiCall('PATCH', "/api/support-tickets/$tA2Id/status", $empA2['user_id'], ['status' => 'Closed'])['status'] === 403, 'Employee A2 blocked from updating own ticket status (403)');
    assertTrue(apiCall('PATCH', "/api/support-tickets/$tB1Id/status", $empA2['user_id'], ['status' => 'Closed'])['status'] === 403, 'Employee A2 blocked from updating B1 ticket by ID (403)');

    $tFin = apiCall('POST', '/api/support-tickets', $finUser['user_id'], ['problem' => 'Payroll access', 'category' => 'IT Support', 'priority' => 'Low']);
    $tFinId = (int)($tFin['body']['id'] ?? 0);
    if ($tFinId > 0) $createdTicketIds[] = $tFinId;
    assertTrue(apiCall('PATCH', "/api/support-tickets/$tFinId/status", $finUser['user_id'], ['status' => 'Closed'])['status'] === 403, 'Finance/Payroll Admin blocked from updating own ticket status (403)');

    // 4. Upward reporting-chain notifications (empA2 -> mgrA1 -> hrExecA -> hrAdminA -> superAdmin)
    $hasTicketNotif = function (int $uid, int $ticketId) use ($db): int {
        $st = $db->prepare("SELECT COUNT(*) FROM notifications WHERE notifiable_id = ? AND type = 'helpdesk_ticket_submitted' AND data LIKE ?");
        $st->execute([$uid, '%"ticket_id":' . $ticketId . '%']);
        return (int)$st->fetchColumn();
    };
    assertTrue(
        $hasTicketNotif($mgrA1['user_id'], $tA2Id) === 1
        && $hasTicketNotif($hrExecA['user_id'], $tA2Id) === 1
        && $hasTicketNotif($hrAdminA['user_id'], $tA2Id) === 1
        && $hasTicketNotif($superAdmin['user_id'], $tA2Id) === 1
        && $hasTicketNotif($empA2['user_id'], $tA2Id) === 0
        && $hasTicketNotif($hrAdminB['user_id'], $tA2Id) === 0,
        'Ticket creation notifies full upward chain (Manager, HR Exec, HR Admin, Super Admin) and excludes submitter & unrelated HR Admin B'
    );

    // Circular reporting & inactive/unlinked manager safety
    $db->prepare("UPDATE employees SET manager_id = ? WHERE id = ?")->execute([$empA2['employee_id'], $mgrA1['employee_id']]);
    $tCycle = apiCall('POST', '/api/support-tickets', $empA2['user_id'], ['problem' => 'Cycle test ticket', 'category' => 'IT Support', 'priority' => 'Low']);
    $tCycleId = (int)($tCycle['body']['id'] ?? 0);
    if ($tCycleId > 0) $createdTicketIds[] = $tCycleId;
    assertTrue($tCycle['status'] === 200 && $tCycleId > 0 && $hasTicketNotif($mgrA1['user_id'], $tCycleId) === 1, 'Circular reporting chain terminates safely without infinite loop');
    $db->prepare("UPDATE employees SET manager_id = ? WHERE id = ?")->execute([$hrExecA['employee_id'], $mgrA1['employee_id']]);

    // 5. Ticket assignment, reassignment, assigned-employee responsibility & notifications
    $hasTypedTicketNotif = function (int $uid, string $type, int $ticketId) use ($db): int {
        $st = $db->prepare("SELECT COUNT(*) FROM notifications WHERE notifiable_id = ? AND type = ? AND data LIKE ?");
        $st->execute([$uid, $type, '%"ticket_id":' . $ticketId . '%']);
        return (int)$st->fetchColumn();
    };

    $tWorkflow = apiCall('POST', '/api/support-tickets', $empA2['user_id'], ['problem' => 'Workflow assign test', 'category' => 'IT Support', 'priority' => 'Medium']);
    $tWorkflowId = (int)($tWorkflow['body']['id'] ?? 0);
    if ($tWorkflowId > 0) $createdTicketIds[] = $tWorkflowId;
    assertTrue($tWorkflow['status'] === 200 && $tWorkflowId > 0, 'Created Open workflow ticket for assignment tests');

    // Creator who is NOT assigned cannot update status even to In Progress
    assertTrue(apiCall('PATCH', "/api/support-tickets/$tWorkflowId/status", $empA2['user_id'], ['status' => 'In Progress'])['status'] === 403, 'Unassigned creator Employee blocked from updating own ticket status (403)');

    // Employee & Finance/Payroll Admin cannot assign tickets
    assertTrue(apiCall('PATCH', "/api/support-tickets/$tWorkflowId/assign", $empA2['user_id'], ['employee_id' => $empA2['employee_id']])['status'] === 403, 'Employee blocked from assigning tickets (403)');
    assertTrue(apiCall('PATCH', "/api/support-tickets/$tWorkflowId/assign", $finUser['user_id'], ['employee_id' => $empA2['employee_id']])['status'] === 403, 'Finance/Payroll Admin blocked from assigning tickets (403)');

    // Cross-hierarchy assignment & ticket scope enforcement
    assertTrue(apiCall('PATCH', "/api/support-tickets/$tB1Id/assign", $hrAdminA['user_id'], ['employee_id' => $empB1['employee_id']])['status'] === 403, 'HR Admin A blocked from assigning outside-hierarchy ticket B1 (403)');
    assertTrue(apiCall('PATCH', "/api/support-tickets/$tWorkflowId/assign", $hrAdminA['user_id'], ['employee_id' => $empB1['employee_id']])['status'] === 403, 'HR Admin A blocked from assigning ticket to outside-hierarchy employee B1 (403)');
    assertTrue(apiCall('PATCH', "/api/support-tickets/$tWorkflowId/assign", $hrExecA['user_id'], ['employee_id' => $empB1['employee_id']])['status'] === 403, 'HR Executive A blocked from assigning ticket to outside-hierarchy employee B1 (403)');
    assertTrue(apiCall('PATCH', "/api/support-tickets/$tWorkflowId/assign", $mgrA1['user_id'], ['employee_id' => $empB1['employee_id']])['status'] === 403, 'Manager A1 blocked from assigning ticket to outside-hierarchy employee B1 (403)');

    // Invalid / unlinked / inactive employee validation (422)
    assertTrue(apiCall('PATCH', "/api/support-tickets/$tWorkflowId/assign", $superAdmin['user_id'], ['employee_id' => 99999999])['status'] === 422, 'Assigning non-existent employee returns 422');
    $unlinkedEmp = $createUserAndEmp('unlinked_emp', 'Employee', $mgrA1['employee_id'], true);
    $db->prepare("UPDATE employees SET user_id = NULL WHERE id = ?")->execute([$unlinkedEmp['employee_id']]);
    assertTrue(apiCall('PATCH', "/api/support-tickets/$tWorkflowId/assign", $superAdmin['user_id'], ['employee_id' => $unlinkedEmp['employee_id']])['status'] === 422, 'Assigning employee without linked user account returns 422');

    // Manager A1 assigns Open ticket within hierarchy -> status becomes Assigned, assigned_agent populated, notification sent
    $assignMgr = apiCall('PATCH', "/api/support-tickets/$tWorkflowId/assign", $mgrA1['user_id'], ['employee_id' => $empA2['employee_id']]);
    assertTrue(
        $assignMgr['status'] === 200
        && (int)($assignMgr['body']['data']['assigned_to'] ?? 0) === $empA2['user_id']
        && ($assignMgr['body']['data']['status'] ?? '') === 'Assigned'
        && (int)($assignMgr['body']['data']['assigned_agent']['id'] ?? 0) === $empA2['user_id']
        && $hasTypedTicketNotif($empA2['user_id'], 'helpdesk_ticket_assigned', $tWorkflowId) === 1,
        'Manager A1 assigns Open ticket within hierarchy: status becomes Assigned, assigned_agent returned, and assignee notified'
    );

    // Assigning same assignee again does not create duplicate assignment notification
    $assignSame = apiCall('PATCH', "/api/support-tickets/$tWorkflowId/assign", $hrExecA['user_id'], ['employee_id' => $empA2['employee_id']]);
    assertTrue(
        $assignSame['status'] === 200 && $hasTypedTicketNotif($empA2['user_id'], 'helpdesk_ticket_assigned', $tWorkflowId) === 1,
        'Assigning same assignee again does not duplicate helpdesk_ticket_assigned notification'
    );

    // Assigned Employee can see ticket and update status to In Progress and Resolved, but not Closed (422)
    $listEmpA2 = apiCall('GET', '/api/support-tickets', $empA2['user_id']);
    $idsEmpA2 = array_map(fn($r) => (int)$r['id'], $listEmpA2['body']['data'] ?? []);
    assertTrue($listEmpA2['status'] === 200 && in_array($tWorkflowId, $idsEmpA2, true), 'Assigned Employee sees assigned ticket in listing');
    assertTrue(apiCall('PATCH', "/api/support-tickets/$tWorkflowId/status", $empA2['user_id'], ['status' => 'In Progress'])['status'] === 200, 'Assigned Employee updates assigned ticket to In Progress (200)');
    assertTrue(apiCall('PATCH', "/api/support-tickets/$tWorkflowId/status", $empA2['user_id'], ['status' => 'Closed'])['status'] === 422, 'Assigned Employee cannot set status to Closed (422)');
    assertTrue(apiCall('PATCH', "/api/support-tickets/$tWorkflowId/status", $empA2['user_id'], ['status' => 'Resolved'])['status'] === 200, 'Assigned Employee updates assigned ticket to Resolved (200)');

    // Reassigning a Resolved ticket preserves Resolved status (does NOT reset to Assigned) and notifies new assignee
    $reassignExec = apiCall('PATCH', "/api/support-tickets/$tWorkflowId/assign", $hrExecA['user_id'], ['employee_id' => $mgrA1['employee_id']]);
    assertTrue(
        $reassignExec['status'] === 200
        && (int)($reassignExec['body']['data']['assigned_to'] ?? 0) === $mgrA1['user_id']
        && ($reassignExec['body']['data']['status'] ?? '') === 'Resolved'
        && $hasTypedTicketNotif($mgrA1['user_id'], 'helpdesk_ticket_assigned', $tWorkflowId) === 1,
        'HR Executive A reassigns Resolved ticket within hierarchy: status preserved and new assignee notified'
    );

    // Status update notification sent to creator & assigned handler (excluding actor)
    $closeByHrAdmin = apiCall('PATCH', "/api/support-tickets/$tWorkflowId/status", $hrAdminA['user_id'], ['status' => 'Closed']);
    assertTrue(
        $closeByHrAdmin['status'] === 200
        && $hasTypedTicketNotif($empA2['user_id'], 'helpdesk_ticket_status_updated', $tWorkflowId) === 1
        && $hasTypedTicketNotif($mgrA1['user_id'], 'helpdesk_ticket_status_updated', $tWorkflowId) === 1
        && $hasTypedTicketNotif($hrAdminA['user_id'], 'helpdesk_ticket_status_updated', $tWorkflowId) === 0,
        'Status update notifies creator and assigned handler while excluding actor'
    );

    // Super Admin can assign organization-wide (e.g. ticket B1 -> empB1)
    $assignSa = apiCall('PATCH', "/api/support-tickets/$tB1Id/assign", $superAdmin['user_id'], ['employee_id' => $empB1['employee_id']]);
    assertTrue(
        $assignSa['status'] === 200 && (int)($assignSa['body']['data']['assigned_to'] ?? 0) === $empB1['user_id'],
        'Super Admin assigns ticket organization-wide (200)'
    );

    // Finance/Payroll Admin remains blocked from updating status even when ticket is assigned to them
    $finAssign = apiCall('PATCH', "/api/support-tickets/$tFinId/assign", $superAdmin['user_id'], ['employee_id' => $finUser['employee_id']]);
    assertTrue(
        $finAssign['status'] === 200
        && apiCall('PATCH', "/api/support-tickets/$tFinId/status", $finUser['user_id'], ['status' => 'In Progress'])['status'] === 403,
        'Finance/Payroll Admin remains blocked from updating status even on assigned ticket (403)'
    );

    // 6. Helpdesk assignment dropdown employee lookup (/api/employees returns id + user_id with hierarchy isolation)
    $findEmp = function (array $rows, int $empId): ?array {
        foreach ($rows as $row) {
            if ((int)($row['id'] ?? 0) === $empId) return $row;
        }
        return null;
    };
    $empListSa = apiCall('GET', '/api/employees?per_page=200&employment_status=Active', $superAdmin['user_id']);
    $saRows = $empListSa['body']['data'] ?? [];
    $saEmpA2 = $findEmp($saRows, $empA2['employee_id']);
    $saEmpB1 = $findEmp($saRows, $empB1['employee_id']);
    $saUnlinked = $findEmp($saRows, $unlinkedEmp['employee_id']);
    $dropdownEligibleSa = array_values(array_filter($saRows, fn($e) => !empty($e['user_id']) && ($e['employment_status'] ?? '') === 'Active'));
    assertTrue(
        $empListSa['status'] === 200
        && $saEmpA2 !== null && (int)$saEmpA2['id'] === $empA2['employee_id'] && $saEmpA2['user_id'] === $empA2['user_id']
        && $saEmpB1 !== null && (int)$saEmpB1['id'] === $empB1['employee_id'] && $saEmpB1['user_id'] === $empB1['user_id']
        && $saUnlinked !== null && array_key_exists('user_id', $saUnlinked) && $saUnlinked['user_id'] === null
        && $findEmp($dropdownEligibleSa, $empA2['employee_id']) !== null
        && $findEmp($dropdownEligibleSa, $unlinkedEmp['employee_id']) === null,
        'Super Admin /api/employees returns id + user_id for linked employees, user_id=null for unlinked, and dropdown filter excludes unlinked'
    );

    foreach ([
        ['HR Admin A', $hrAdminA['user_id']],
        ['HR Executive A', $hrExecA['user_id']],
        ['Manager A1', $mgrA1['user_id']],
    ] as [$label, $actorUid]) {
        $resList = apiCall('GET', '/api/employees?per_page=200&employment_status=Active', $actorUid);
        $rows = $resList['body']['data'] ?? [];
        $foundA2 = $findEmp($rows, $empA2['employee_id']);
        $foundB1 = $findEmp($rows, $empB1['employee_id']);
        assertTrue(
            $resList['status'] === 200
            && $foundA2 !== null && (int)$foundA2['id'] === $empA2['employee_id'] && $foundA2['user_id'] === $empA2['user_id']
            && $foundB1 === null,
            "$label /api/employees returns hierarchy-scoped employee with id + user_id and excludes B1"
        );
    }
} finally {
    proc_terminate($serverProc);
    @proc_close($serverProc);

    if (!empty($createdUserIds)) {
        $inU = implode(',', array_map('intval', $createdUserIds));
        $db->exec("DELETE FROM notifications WHERE notifiable_id IN ($inU)");
    }

    if (!empty($createdTicketIds)) {
        $in = implode(',', array_map('intval', $createdTicketIds));
        $db->exec("DELETE FROM support_tickets WHERE id IN ($in)");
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
    if ($createdDesigId !== null) $db->prepare("DELETE FROM designations WHERE id = ?")->execute([$createdDesigId]);
    if ($createdDeptId !== null) $db->prepare("DELETE FROM departments WHERE id = ?")->execute([$createdDeptId]);
    @array_map('unlink', glob($tmpDir . DIRECTORY_SEPARATOR . '*'));
    @rmdir($tmpDir);
}

echo "\nSUMMARY: Passed=$passed, Failed=$failed\n";
exit($failed > 0 ? 1 : 0);
