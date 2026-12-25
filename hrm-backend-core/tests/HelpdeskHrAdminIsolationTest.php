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
    foreach (['Super Admin', 'HR Admin', 'Manager', 'Employee'] as $rName) {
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
    $hrAdminA = $createUserAndEmp('hra', 'HR Admin', null, true);
    $mgrA1 = $createUserAndEmp('ma1', 'Manager', $hrAdminA['employee_id'], true);
    $empA2 = $createUserAndEmp('ea2', 'Employee', $mgrA1['employee_id'], true);
    $hrAdminB = $createUserAndEmp('hrb', 'HR Admin', null, true);
    $empB1 = $createUserAndEmp('eb1', 'Employee', $hrAdminB['employee_id'], true);
    $unlinkedHrAdmin = $createUserAndEmp('uhra', 'HR Admin', null, false);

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

    // 3. Status updates & IDOR
    assertTrue(apiCall('PATCH', "/api/support-tickets/$tB1Id/status", $hrAdminA['user_id'], ['status' => 'In Progress'])['status'] === 403, 'HR Admin A blocked from updating B1 unassigned ticket (403)');
    assertTrue(apiCall('PATCH', "/api/support-tickets/$tAssignedId/status", $hrAdminA['user_id'], ['status' => 'In Progress'])['status'] === 200, 'HR Admin A updates ticket assigned to self (200)');
    assertTrue(apiCall('PATCH', "/api/support-tickets/$tA2Id/status", $hrAdminA['user_id'], ['status' => 'Resolved'])['status'] === 200, 'HR Admin A updates reportee A2 ticket (200)');
    assertTrue(apiCall('PATCH', "/api/support-tickets/$tB1Id/status", $empA2['user_id'], ['status' => 'Closed'])['status'] === 403, 'Employee A2 blocked from updating B1 ticket by ID (403)');
} finally {
    proc_terminate($serverProc);
    @proc_close($serverProc);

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
