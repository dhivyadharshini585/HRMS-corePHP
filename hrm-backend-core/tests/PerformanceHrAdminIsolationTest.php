<?php
declare(strict_types=1);

/**
 * PerformanceHrAdminIsolationTest.php
 *
 * Stage 10B: Performance - HR Admin Hierarchy Isolation & IDOR Test Suite.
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

$port = 18119;
$tmpDir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'hrms_pf_s10b_' . uniqid();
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
$createdCycleIds = [];
$createdGoalIds = [];
$createdReviewIds = [];
$createdDeptId = null;
$createdDesigId = null;

try {
    $suffix = (string)time() . '_' . rand(100, 999);
    $roleIds = [];
    foreach (['Super Admin', 'HR Admin', 'HR Executive', 'Manager', 'Employee'] as $rName) {
        $stmt = $db->prepare("SELECT id FROM roles WHERE name = ? LIMIT 1");
        $stmt->execute([$rName]);
        $rid = $stmt->fetchColumn();
        if (!$rid) throw new RuntimeException("Missing role '$rName'");
        $roleIds[$rName] = (int)$rid;
    }

    $deptId = (int)$db->query("SELECT id FROM departments LIMIT 1")->fetchColumn();
    if ($deptId <= 0) {
        $db->prepare("INSERT INTO departments (name, description, created_at, updated_at) VALUES (?, 'S10B', NOW(), NOW())")->execute(["S10PF Dept $suffix"]);
        $deptId = (int)$db->lastInsertId();
        $createdDeptId = $deptId;
    }
    $desigId = (int)$db->query("SELECT id FROM designations LIMIT 1")->fetchColumn();
    if ($desigId <= 0) {
        $db->prepare("INSERT INTO designations (title, description, created_at, updated_at) VALUES (?, 'S10B', NOW(), NOW())")->execute(["S10PF Desig $suffix"]);
        $desigId = (int)$db->lastInsertId();
        $createdDesigId = $desigId;
    }

    $createUserAndEmp = function (string $tag, string $roleName, ?int $managerEmpId = null, bool $withEmployee = true) use ($db, $roleIds, $deptId, $desigId, $suffix, &$createdUserIds, &$createdEmpIds): array {
        $email = "s10pf_{$tag}_{$suffix}@test.local";
        $hash = password_hash('Test@123', PASSWORD_BCRYPT);
        $db->prepare("INSERT INTO users (name, email, password, created_at, updated_at) VALUES (?, ?, ?, NOW(), NOW())")->execute(["S10PF $tag", $email, $hash]);
        $uid = (int)$db->lastInsertId();
        $createdUserIds[] = $uid;
        $db->prepare("INSERT INTO model_has_roles (role_id, model_type, model_id) VALUES (?, 'App\\\\Models\\\\User', ?)")->execute([$roleIds[$roleName], $uid]);

        $empId = null;
        if ($withEmployee) {
            $empCode = "S10PF-{$tag}-" . substr($suffix, -4);
            $db->prepare("INSERT INTO employees (employee_code, first_name, last_name, email, department_id, designation_id, manager_id, employment_status, date_of_joining, user_id, created_at, updated_at) VALUES (?, ?, 'User', ?, ?, ?, ?, 'Active', '2025-01-01', ?, NOW(), NOW())")
                ->execute([$empCode, "S10PF_$tag", $email, $deptId, $desigId, $managerEmpId, $uid]);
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
    $hrExec = $createUserAndEmp('hre', 'HR Executive', null, true);

    // 1. Shared performance cycles
    $cyc = apiCall('POST', '/api/performance-cycles', $hrAdminA['user_id'], ['name' => "Cycle $suffix", 'start_date' => '2026-01-01', 'end_date' => '2026-12-31', 'status' => 'active']);
    assertTrue($cyc['status'] === 200 && !empty($cyc['body']['id']), 'HR Admin creates shared performance cycle (200)', $cyc);
    $cycleId = (int)($cyc['body']['id'] ?? 0);
    if ($cycleId > 0) $createdCycleIds[] = $cycleId;

    assertTrue(apiCall('GET', '/api/performance-cycles', $empA2['user_id'])['status'] === 200, 'Employee reads shared performance cycles (200)');
    assertTrue(apiCall('POST', '/api/performance-cycles', $empA2['user_id'], ['name' => 'Fail'])['status'] === 403, 'Employee blocked from creating cycle (403)');
    assertTrue(apiCall('DELETE', "/api/performance-cycles/$cycleId", $mgrA1['user_id'])['status'] === 403, 'Manager blocked from deleting cycle (403)');

    // 2. Performance Goals isolation
    $gA2 = apiCall('POST', '/api/performance-goals', $hrAdminA['user_id'], ['employee_id' => $empA2['employee_id'], 'cycle_id' => $cycleId, 'goal' => 'Ship feature', 'target' => '100%', 'deadline' => '2026-06-30', 'progress' => 50, 'status' => 'in_progress']);
    assertTrue($gA2['status'] === 200 && !empty($gA2['body']['id']), 'HR Admin A creates goal for indirect reportee A2 (200)', $gA2);
    $gA2Id = (int)($gA2['body']['id'] ?? 0);
    if ($gA2Id > 0) $createdGoalIds[] = $gA2Id;

    $gB1 = apiCall('POST', '/api/performance-goals', $hrAdminB['user_id'], ['employee_id' => $empB1['employee_id'], 'cycle_id' => $cycleId, 'goal' => 'B1 Goal', 'target' => '100%', 'deadline' => '2026-06-30', 'progress' => 100, 'status' => 'completed']);
    assertTrue($gB1['status'] === 200 && !empty($gB1['body']['id']), 'HR Admin B creates goal for B1 (200)', $gB1);
    $gB1Id = (int)($gB1['body']['id'] ?? 0);
    if ($gB1Id > 0) $createdGoalIds[] = $gB1Id;

    assertTrue(apiCall('POST', '/api/performance-goals', $hrAdminA['user_id'], ['employee_id' => $empB1['employee_id'], 'cycle_id' => $cycleId, 'goal' => 'Cross', 'target' => '1', 'deadline' => '2026-06-30'])['status'] === 403, 'HR Admin A blocked from creating goal for B1 (403)');
    $listGA = apiCall('GET', '/api/performance-goals', $hrAdminA['user_id']);
    $gIdsA = array_map(fn($r) => (int)$r['id'], is_array($listGA['body']) ? $listGA['body'] : []);
    assertTrue($listGA['status'] === 200 && in_array($gA2Id, $gIdsA, true) && !in_array($gB1Id, $gIdsA, true), 'HR Admin A goals list scoped to hierarchy');
    assertTrue(apiCall('GET', "/api/performance-goals/$gB1Id", $hrAdminA['user_id'])['status'] === 403, 'HR Admin A blocked from GET B1 goal (403)');
    assertTrue(apiCall('PUT', "/api/performance-goals/$gB1Id", $hrAdminA['user_id'], ['progress' => 90])['status'] === 403, 'HR Admin A blocked from PUT B1 goal (403)');
    assertTrue(apiCall('DELETE', "/api/performance-goals/$gB1Id", $hrAdminA['user_id'])['status'] === 403, 'HR Admin A blocked from DELETE B1 goal (403)');
    assertTrue(apiCall('GET', "/api/performance-goals/$gA2Id", $empA2['user_id'])['status'] === 200, 'Employee A2 views own goal (200)');
    assertTrue(apiCall('GET', "/api/performance-goals/$gB1Id", $empA2['user_id'])['status'] === 403, 'Employee A2 blocked from B1 goal (403)');

    // 3. Performance Reviews isolation
    $revA2 = apiCall('POST', '/api/performance-reviews', $hrAdminA['user_id'], ['cycle_id' => $cycleId, 'employee_id' => $empA2['employee_id'], 'reviewer_id' => $mgrA1['employee_id'], 'rating_technical_skills' => 4, 'status' => 'submitted']);
    assertTrue($revA2['status'] === 200 && !empty($revA2['body']['id']), 'HR Admin A creates review for reportee A2 (200)', $revA2);
    $revA2Id = (int)($revA2['body']['id'] ?? 0);
    if ($revA2Id > 0) $createdReviewIds[] = $revA2Id;

    $revB1 = apiCall('POST', '/api/performance-reviews', $hrAdminB['user_id'], ['cycle_id' => $cycleId, 'employee_id' => $empB1['employee_id'], 'reviewer_id' => $hrAdminB['employee_id'], 'rating_technical_skills' => 5, 'status' => 'submitted']);
    assertTrue($revB1['status'] === 200 && !empty($revB1['body']['id']), 'HR Admin B creates review for B1 (200)', $revB1);
    $revB1Id = (int)($revB1['body']['id'] ?? 0);
    if ($revB1Id > 0) $createdReviewIds[] = $revB1Id;

    // Cross-hierarchy review with HR Admin A listed as reviewer_id must still be blocked for HR Admin A
    assertTrue(apiCall('POST', '/api/performance-reviews', $hrAdminA['user_id'], ['cycle_id' => $cycleId, 'employee_id' => $empB1['employee_id'], 'reviewer_id' => $hrAdminA['employee_id']])['status'] === 403, 'HR Admin A blocked from creating review for B1 even as reviewer (403)');
    assertTrue(apiCall('GET', "/api/performance-reviews/$revB1Id", $hrAdminA['user_id'])['status'] === 403, 'HR Admin A blocked from GET B1 review (403)');
    assertTrue(apiCall('PUT', "/api/performance-reviews/$revB1Id", $hrAdminA['user_id'], ['comments' => 'hack'])['status'] === 403, 'HR Admin A blocked from PUT B1 review (403)');
    assertTrue(apiCall('DELETE', "/api/performance-reviews/$revB1Id", $hrAdminA['user_id'])['status'] === 403, 'HR Admin A blocked from DELETE B1 review (403)');

    // Manager reviewer access preserved
    assertTrue(apiCall('GET', "/api/performance-reviews/$revA2Id", $mgrA1['user_id'])['status'] === 200, 'Manager A1 views assigned/team review (200)');
    assertTrue(apiCall('PUT', "/api/performance-reviews/$revA2Id", $mgrA1['user_id'], ['comments' => 'Good job'])['status'] === 200, 'Manager A1 updates assigned/team review (200)');
    assertTrue(apiCall('POST', '/api/performance-reviews', $empA2['user_id'], ['cycle_id' => $cycleId, 'employee_id' => $empA2['employee_id'], 'reviewer_id' => $empA2['employee_id']])['status'] === 403, 'Employee blocked from creating review (403)');

    // 4. Performance Reports scoping
    $repRatingsA = apiCall('GET', '/api/reports/performance/employee-ratings', $hrAdminA['user_id']);
    $rrEmpIdsA = array_map(fn($r) => (int)$r['employee_id'], $repRatingsA['body']['data'] ?? []);
    assertTrue($repRatingsA['status'] === 200 && in_array($empA2['employee_id'], $rrEmpIdsA, true) && !in_array($empB1['employee_id'], $rrEmpIdsA, true), 'HR Admin A employee-ratings report scoped to hierarchy');

    $repGoalA = apiCall('GET', '/api/reports/performance/goal-completion', $hrAdminA['user_id']);
    $rgEmpIdsA = array_map(fn($r) => (int)$r['employee_id'], $repGoalA['body']['data'] ?? []);
    assertTrue($repGoalA['status'] === 200 && in_array($empA2['employee_id'], $rgEmpIdsA, true) && !in_array($empB1['employee_id'], $rgEmpIdsA, true), 'HR Admin A goal-completion report scoped to hierarchy');

    $repGoalU = apiCall('GET', '/api/reports/performance/goal-completion', $unlinkedHrAdmin['user_id']);
    assertTrue($repGoalU['status'] === 200 && empty($repGoalU['body']['data']) && (int)($repGoalU['body']['summary']['total_goals'] ?? -1) === 0, 'Unlinked HR Admin gets empty goal-completion report');

    $repRatingsSA = apiCall('GET', '/api/reports/performance/employee-ratings', $superAdmin['user_id']);
    $rrEmpIdsSA = array_map(fn($r) => (int)$r['employee_id'], $repRatingsSA['body']['data'] ?? []);
    assertTrue($repRatingsSA['status'] === 200 && in_array($empA2['employee_id'], $rrEmpIdsSA, true) && in_array($empB1['employee_id'], $rrEmpIdsSA, true), 'Super Admin retains org-wide performance reports');

    $repRatingsHRE = apiCall('GET', '/api/reports/performance/employee-ratings', $hrExec['user_id']);
    $rrEmpIdsHRE = array_map(fn($r) => (int)$r['employee_id'], $repRatingsHRE['body']['data'] ?? []);
    assertTrue($repRatingsHRE['status'] === 200 && !in_array($empA2['employee_id'], $rrEmpIdsHRE, true) && !in_array($empB1['employee_id'], $rrEmpIdsHRE, true), 'HR Executive without reportees is isolated from A2 and B1 performance reports');
} finally {
    proc_terminate($serverProc);
    @proc_close($serverProc);

    if (!empty($createdReviewIds)) {
        $in = implode(',', array_map('intval', $createdReviewIds));
        $db->exec("DELETE FROM performance_reviews WHERE id IN ($in)");
    }
    if (!empty($createdGoalIds)) {
        $in = implode(',', array_map('intval', $createdGoalIds));
        $db->exec("DELETE FROM performance_goals WHERE id IN ($in)");
    }
    if (!empty($createdCycleIds)) {
        $in = implode(',', array_map('intval', $createdCycleIds));
        $db->exec("DELETE FROM performance_cycles WHERE id IN ($in)");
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
