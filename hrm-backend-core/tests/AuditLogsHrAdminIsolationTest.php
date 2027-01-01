<?php
declare(strict_types=1);

/**
 * AuditLogsHrAdminIsolationTest.php
 *
 * Stage 10A: Audit Logs - HR Admin Hierarchy Isolation & IDOR Test Suite.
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

$port = 18114;
$tmpDir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'hrms_al_s10a_' . uniqid();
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

function apiCall(string $method, string $path, int $userId): array {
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
$createdLogIds = [];
$createdDeptId = null;
$createdDesigId = null;
$createdDashPermId = null;
$grantedDashPermId = null;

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
        $db->prepare("INSERT INTO departments (name, description, created_at, updated_at) VALUES (?, 'S10A', NOW(), NOW())")->execute(["S10AL Dept $suffix"]);
        $deptId = (int)$db->lastInsertId();
        $createdDeptId = $deptId;
    }
    $desigId = (int)$db->query("SELECT id FROM designations LIMIT 1")->fetchColumn();
    if ($desigId <= 0) {
        $db->prepare("INSERT INTO designations (title, description, created_at, updated_at) VALUES (?, 'S10A', NOW(), NOW())")->execute(["S10AL Desig $suffix"]);
        $desigId = (int)$db->lastInsertId();
        $createdDesigId = $desigId;
    }

    $createUserAndEmp = function (string $tag, string $roleName, ?int $managerEmpId = null, bool $withEmployee = true) use ($db, $roleIds, $deptId, $desigId, $suffix, &$createdUserIds, &$createdEmpIds): array {
        $email = "s10al_{$tag}_{$suffix}@test.local";
        $hash = password_hash('Test@123', PASSWORD_BCRYPT);
        $db->prepare("INSERT INTO users (name, email, password, created_at, updated_at) VALUES (?, ?, ?, NOW(), NOW())")->execute(["S10AL $tag", $email, $hash]);
        $uid = (int)$db->lastInsertId();
        $createdUserIds[] = $uid;
        $db->prepare("INSERT INTO model_has_roles (role_id, model_type, model_id) VALUES (?, 'App\\\\Models\\\\User', ?)")->execute([$roleIds[$roleName], $uid]);

        $empId = null;
        if ($withEmployee) {
            $empCode = "S10AL-{$tag}-" . substr($suffix, -4);
            $db->prepare("INSERT INTO employees (employee_code, first_name, last_name, email, department_id, designation_id, manager_id, employment_status, date_of_joining, user_id, created_at, updated_at) VALUES (?, ?, 'User', ?, ?, ?, ?, 'Active', '2025-01-01', ?, NOW(), NOW())")
                ->execute([$empCode, "S10AL_$tag", $email, $deptId, $desigId, $managerEmpId, $uid]);
            $empId = (int)$db->lastInsertId();
            $createdEmpIds[] = $empId;
        }
        return ['user_id' => $uid, 'employee_id' => $empId];
    };

    $superAdmin = $createUserAndEmp('sa', 'Super Admin', null, true);
    $payrollAdmin = $createUserAndEmp('pay', 'Finance/Payroll Admin', null, true);
    $hrAdminA = $createUserAndEmp('hra', 'HR Admin', null, true);
    $empA1 = $createUserAndEmp('ea1', 'Manager', $hrAdminA['employee_id'], true);
    $hrAdminB = $createUserAndEmp('hrb', 'HR Admin', null, true);
    $empB1 = $createUserAndEmp('eb1', 'Employee', $hrAdminB['employee_id'], true);
    $unlinkedHrAdmin = $createUserAndEmp('uhra', 'HR Admin', null, false);
    $hrExec = $createUserAndEmp('hre', 'HR Executive', $hrAdminA['employee_id'], true);

    $insertLog = function (int $actorUid, ?int $actorEmpId, string $action, string $entityType, ?int $entityId) use ($db, &$createdLogIds): int {
        $db->prepare("INSERT INTO audit_logs (user_id, employee_id, action, entity_type, entity_id, description, old_values, new_values, created_at, updated_at) VALUES (?, ?, ?, ?, ?, ?, '{}', '{}', NOW(), NOW())")
            ->execute([$actorUid, $actorEmpId, $action, $entityType, $entityId, "Test log $action"]);
        $id = (int)$db->lastInsertId();
        $createdLogIds[] = $id;
        return $id;
    };

    $logA1 = $insertLog($hrAdminA['user_id'], $hrAdminA['employee_id'], "s10_a_$suffix", 'Employee', $empA1['employee_id']);
    $logSaOnA1 = $insertLog($superAdmin['user_id'], $superAdmin['employee_id'], "s10_sa_on_a1_$suffix", 'Employee', $empA1['employee_id']);
    $logB1 = $insertLog($hrAdminB['user_id'], $hrAdminB['employee_id'], "s10_b_$suffix", 'Employee', $empB1['employee_id']);
    // Sensitive payroll log where actor happens to be HR Admin A, but entity_type is Payroll (must NOT leak via actor-only match)
    $logPayrollSensitive = $insertLog($hrAdminA['user_id'], $hrAdminA['employee_id'], "s10_pay_$suffix", 'Payroll', 999);
    // Cross-actor Employee log where actor is HR Admin A acting on B1 (target is outside A's hierarchy -> blocked)
    $logCrossTarget = $insertLog($hrAdminA['user_id'], $hrAdminA['employee_id'], "s10_cross_$suffix", 'Employee', $empB1['employee_id']);

    $extractLogIds = fn(array $res): array => array_map(fn($r) => (int)$r['id'], $res['body']['data'] ?? []);

    $listA = apiCall('GET', '/api/audit-logs?per_page=100', $hrAdminA['user_id']);
    $idsA = $extractLogIds($listA);
    assertTrue($listA['status'] === 200 && in_array($logA1, $idsA, true) && in_array($logSaOnA1, $idsA, true), 'HR Admin A sees own hierarchy audit logs including Super Admin action on reportee A1', $listA);
    assertTrue(!in_array($logB1, $idsA, true), 'HR Admin A does NOT see HR Admin B audit log');
    assertTrue(!in_array($logPayrollSensitive, $idsA, true), 'HR Admin A does NOT see sensitive Payroll log via actor-only match');
    assertTrue(!in_array($logCrossTarget, $idsA, true), 'HR Admin A does NOT see log targeting Emp B1 via actor-only match');

    $pageA = apiCall('GET', '/api/audit-logs?per_page=1&page=1', $hrAdminA['user_id']);
    assertTrue(
        $pageA['status'] === 200
        && (int)($pageA['body']['total'] ?? -1) === count($idsA)
        && (int)($pageA['body']['last_page'] ?? -1) === max(1, count($idsA)),
        'HR Admin A pagination total and last_page match hierarchy-scoped records'
    );

    // Dashboard audit-log preview isolation for HR Admin A
    $dashPermId = (int)$db->query("SELECT id FROM permissions WHERE name = 'dashboard.view' LIMIT 1")->fetchColumn();
    if ($dashPermId <= 0) {
        $db->prepare("INSERT INTO permissions (name, guard_name, created_at, updated_at) VALUES ('dashboard.view', 'web', NOW(), NOW())")->execute();
        $dashPermId = (int)$db->lastInsertId();
        $createdDashPermId = $dashPermId;
    }
    if ($dashPermId > 0) {
        $hasPermStmt = $db->prepare("SELECT 1 FROM role_has_permissions WHERE permission_id = ? AND role_id = ? LIMIT 1");
        $hasPermStmt->execute([$dashPermId, $roleIds['HR Admin']]);
        if (!$hasPermStmt->fetchColumn()) {
            $db->prepare("INSERT INTO role_has_permissions (permission_id, role_id) VALUES (?, ?)")->execute([$dashPermId, $roleIds['HR Admin']]);
            $grantedDashPermId = $dashPermId;
        }
    }
    $dashA = apiCall('GET', '/api/dashboard/summary', $hrAdminA['user_id']);
    $dashLogIdsA = array_map(fn($r) => (int)$r['id'], $dashA['body']['audit_logs'] ?? []);
    assertTrue(
        $dashA['status'] === 200
        && in_array($logSaOnA1, $dashLogIdsA, true)
        && !in_array($logPayrollSensitive, $dashLogIdsA, true)
        && !in_array($logCrossTarget, $dashLogIdsA, true)
        && !in_array($logB1, $dashLogIdsA, true),
        'HR Admin A dashboard audit_logs preview matches hierarchy scope and blocks Payroll/cross-hierarchy leaks',
        $dashA
    );

    assertTrue(apiCall('GET', '/api/audit-logs?user_id=' . $hrAdminB['user_id'], $hrAdminA['user_id'])['status'] === 403, 'Cross-hierarchy user_id filter returns 403');
    assertTrue(apiCall('GET', "/api/audit-logs/$logB1", $hrAdminA['user_id'])['status'] === 403, 'Cross-hierarchy detail ID returns 403');
    assertTrue(apiCall('GET', "/api/audit-logs/$logA1", $hrAdminA['user_id'])['status'] === 200, 'HR Admin A accesses own hierarchy detail ID (200)');

    $listU = apiCall('GET', '/api/audit-logs?per_page=100', $unlinkedHrAdmin['user_id']);
    assertTrue($listU['status'] === 200 && empty($listU['body']['data']), 'Unlinked HR Admin gets empty audit log list');
    assertTrue(apiCall('GET', "/api/audit-logs/$logA1", $unlinkedHrAdmin['user_id'])['status'] === 403, 'Unlinked HR Admin blocked from detail ID (403)');

    // Non-audit roles remain denied on both list and detail
    assertTrue(apiCall('GET', '/api/audit-logs', $empB1['user_id'])['status'] === 403, 'Employee denied GET /api/audit-logs (403)');
    assertTrue(apiCall('GET', "/api/audit-logs/$logA1", $empB1['user_id'])['status'] === 403, 'Employee denied GET /api/audit-logs/{id} (403)');
    assertTrue(apiCall('GET', "/api/audit-logs/$logA1", $empA1['user_id'])['status'] === 403, 'Manager denied GET /api/audit-logs/{id} (403)');
    assertTrue(apiCall('GET', "/api/audit-logs/$logA1", $hrExec['user_id'])['status'] === 403, 'HR Executive denied GET /api/audit-logs/{id} (403)');

    // Super Admin & Finance/Payroll Admin retain org-wide access
    $listSA = apiCall('GET', '/api/audit-logs?per_page=100', $superAdmin['user_id']);
    $idsSA = $extractLogIds($listSA);
    assertTrue($listSA['status'] === 200 && in_array($logA1, $idsSA, true) && in_array($logB1, $idsSA, true) && in_array($logPayrollSensitive, $idsSA, true), 'Super Admin retains org-wide audit logs');

    $listPay = apiCall('GET', '/api/audit-logs?per_page=100', $payrollAdmin['user_id']);
    $idsPay = $extractLogIds($listPay);
    assertTrue($listPay['status'] === 200 && in_array($logA1, $idsPay, true) && in_array($logB1, $idsPay, true) && in_array($logPayrollSensitive, $idsPay, true), 'Finance/Payroll Admin retains org-wide audit logs');
} finally {
    proc_terminate($serverProc);
    @proc_close($serverProc);

    if ($grantedDashPermId !== null) {
        $db->prepare("DELETE FROM role_has_permissions WHERE permission_id = ? AND role_id = ?")->execute([$grantedDashPermId, $roleIds['HR Admin']]);
    }
    if ($createdDashPermId !== null) {
        $db->prepare("DELETE FROM permissions WHERE id = ?")->execute([$createdDashPermId]);
    }
    if (!empty($createdLogIds)) {
        $in = implode(',', array_map('intval', $createdLogIds));
        $db->exec("DELETE FROM audit_logs WHERE id IN ($in)");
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
