<?php
declare(strict_types=1);

/**
 * AssetsHrAdminIsolationTest.php
 *
 * Stage 10B: Assets - HR Admin Hierarchy Isolation Test Suite.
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

$port = 18118;
$tmpDir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'hrms_as_s10b_' . uniqid();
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
$createdAssetIds = [];
$createdDeptId = null;
$createdDesigId = null;

try {
    $suffix = (string)time() . '_' . rand(100, 999);
    $roleIds = [];
    foreach (['Super Admin', 'HR Admin', 'HR Executive', 'Employee'] as $rName) {
        $stmt = $db->prepare("SELECT id FROM roles WHERE name = ? LIMIT 1");
        $stmt->execute([$rName]);
        $rid = $stmt->fetchColumn();
        if (!$rid) throw new RuntimeException("Missing role '$rName'");
        $roleIds[$rName] = (int)$rid;
    }

    $deptId = (int)$db->query("SELECT id FROM departments LIMIT 1")->fetchColumn();
    if ($deptId <= 0) {
        $db->prepare("INSERT INTO departments (name, description, created_at, updated_at) VALUES (?, 'S10B', NOW(), NOW())")->execute(["S10AS Dept $suffix"]);
        $deptId = (int)$db->lastInsertId();
        $createdDeptId = $deptId;
    }
    $desigId = (int)$db->query("SELECT id FROM designations LIMIT 1")->fetchColumn();
    if ($desigId <= 0) {
        $db->prepare("INSERT INTO designations (title, description, created_at, updated_at) VALUES (?, 'S10B', NOW(), NOW())")->execute(["S10AS Desig $suffix"]);
        $desigId = (int)$db->lastInsertId();
        $createdDesigId = $desigId;
    }

    $createUserAndEmp = function (string $tag, string $roleName, ?int $managerEmpId = null, bool $withEmployee = true) use ($db, $roleIds, $deptId, $desigId, $suffix, &$createdUserIds, &$createdEmpIds): array {
        $email = "s10as_{$tag}_{$suffix}@test.local";
        $hash = password_hash('Test@123', PASSWORD_BCRYPT);
        $db->prepare("INSERT INTO users (name, email, password, created_at, updated_at) VALUES (?, ?, ?, NOW(), NOW())")->execute(["S10AS $tag", $email, $hash]);
        $uid = (int)$db->lastInsertId();
        $createdUserIds[] = $uid;
        $db->prepare("INSERT INTO model_has_roles (role_id, model_type, model_id) VALUES (?, 'App\\\\Models\\\\User', ?)")->execute([$roleIds[$roleName], $uid]);

        $empId = null;
        if ($withEmployee) {
            $empCode = "S10AS-{$tag}-" . substr($suffix, -4);
            $db->prepare("INSERT INTO employees (employee_code, first_name, last_name, email, department_id, designation_id, manager_id, employment_status, date_of_joining, user_id, created_at, updated_at) VALUES (?, ?, 'User', ?, ?, ?, ?, 'Active', '2025-01-01', ?, NOW(), NOW())")
                ->execute([$empCode, "S10AS_$tag", $email, $deptId, $desigId, $managerEmpId, $uid]);
            $empId = (int)$db->lastInsertId();
            $createdEmpIds[] = $empId;
        }
        return ['user_id' => $uid, 'employee_id' => $empId];
    };

    $superAdmin = $createUserAndEmp('sa', 'Super Admin', null, true);
    $hrAdminA = $createUserAndEmp('hra', 'HR Admin', null, true);
    $empA1 = $createUserAndEmp('ea1', 'Employee', $hrAdminA['employee_id'], true);
    $hrAdminB = $createUserAndEmp('hrb', 'HR Admin', null, true);
    $empB1 = $createUserAndEmp('eb1', 'Employee', $hrAdminB['employee_id'], true);
    $unlinkedHrAdmin = $createUserAndEmp('uhra', 'HR Admin', null, false);
    $hrExec = $createUserAndEmp('hre', 'HR Executive', null, true);

    // 1. Shared inventory
    $as1 = apiCall('POST', '/api/assets', $hrAdminA['user_id'], ['asset_id' => "AST1-$suffix", 'type' => 'Laptop', 'name' => 'MacBook Pro']);
    assertTrue($as1['status'] === 200 && !empty($as1['body']['id']), 'HR Admin A creates shared asset 1 (200)', $as1);
    $as1Id = (int)($as1['body']['id'] ?? 0);
    if ($as1Id > 0) $createdAssetIds[] = $as1Id;

    $as2 = apiCall('POST', '/api/assets', $hrAdminB['user_id'], ['asset_id' => "AST2-$suffix", 'type' => 'Laptop', 'name' => 'ThinkPad']);
    assertTrue($as2['status'] === 200 && !empty($as2['body']['id']), 'HR Admin B creates shared asset 2 (200)', $as2);
    $as2Id = (int)($as2['body']['id'] ?? 0);
    if ($as2Id > 0) $createdAssetIds[] = $as2Id;

    assertTrue(apiCall('POST', '/api/assets', $empA1['user_id'], ['asset_id' => "ASTF-$suffix", 'type' => 'Phone', 'name' => 'iPhone'])['status'] === 403, 'Employee blocked from creating asset inventory (403)');

    // 2. Assignment isolation
    assertTrue(apiCall('POST', "/api/assets/$as1Id/assign", $hrAdminA['user_id'], ['employee_id' => $empB1['employee_id'], 'assigned_date' => '2026-12-20'])['status'] === 403, 'HR Admin A blocked from assigning asset to B1 (403)');
    assertTrue(apiCall('POST', "/api/assets/$as1Id/assign", $hrAdminA['user_id'], ['employee_id' => $empA1['employee_id'], 'assigned_date' => '2026-12-20'])['status'] === 200, 'HR Admin A assigns asset to reportee A1 (200)');
    assertTrue(apiCall('POST', "/api/assets/$as2Id/assign", $hrAdminB['user_id'], ['employee_id' => $empB1['employee_id'], 'assigned_date' => '2026-12-20'])['status'] === 200, 'HR Admin B assigns asset to B1 (200)');
    assertTrue(apiCall('POST', "/api/assets/$as2Id/return", $empA1['user_id'], ['returned_date' => '2026-12-22'])['status'] === 403, 'Employee blocked from returning asset (403)');

    // 3. Asset listing redacts out-of-hierarchy current_assignee for HR Admin A
    $listAssetsA = apiCall('GET', '/api/assets', $hrAdminA['user_id']);
    $mapA = [];
    foreach ($listAssetsA['body']['data'] ?? [] as $row) {
        $mapA[(int)$row['id']] = $row;
    }
    assertTrue(
        isset($mapA[$as1Id]['current_assignee']) && (int)$mapA[$as1Id]['current_assignee']['id'] === $empA1['employee_id']
        && isset($mapA[$as2Id]) && $mapA[$as2Id]['current_assignee'] === null,
        'HR Admin A sees shared inventory; current_assignee redacted for B1'
    );

    // 4. GET /api/asset-assignments scoping
    $aaA = apiCall('GET', '/api/asset-assignments', $hrAdminA['user_id']);
    $aaEmpIdsA = array_map(fn($r) => (int)$r['employee_id'], $aaA['body']['data'] ?? []);
    assertTrue($aaA['status'] === 200 && in_array($empA1['employee_id'], $aaEmpIdsA, true) && !in_array($empB1['employee_id'], $aaEmpIdsA, true), 'HR Admin A asset-assignments scoped to hierarchy');

    $aaU = apiCall('GET', '/api/asset-assignments', $unlinkedHrAdmin['user_id']);
    assertTrue($aaU['status'] === 200 && empty($aaU['body']['data']), 'Unlinked HR Admin gets empty asset-assignments');

    $aaHRE = apiCall('GET', '/api/asset-assignments', $hrExec['user_id']);
    $aaEmpIdsHRE = array_map(fn($r) => (int)$r['employee_id'], $aaHRE['body']['data'] ?? []);
    assertTrue($aaHRE['status'] === 200 && !in_array($empA1['employee_id'], $aaEmpIdsHRE, true) && !in_array($empB1['employee_id'], $aaEmpIdsHRE, true), 'HR Executive without reportees is isolated from A1 and B1 asset-assignments');

    $aaSA = apiCall('GET', '/api/asset-assignments', $superAdmin['user_id']);
    $aaEmpIdsSA = array_map(fn($r) => (int)$r['employee_id'], $aaSA['body']['data'] ?? []);
    assertTrue($aaSA['status'] === 200 && in_array($empA1['employee_id'], $aaEmpIdsSA, true) && in_array($empB1['employee_id'], $aaEmpIdsSA, true), 'Super Admin retains org-wide asset-assignments');

    // 5. Return isolation
    assertTrue(apiCall('POST', "/api/assets/$as2Id/return", $hrAdminA['user_id'], ['returned_date' => '2026-12-22'])['status'] === 403, 'HR Admin A blocked from returning B1 asset (403)');
    assertTrue(apiCall('POST', "/api/assets/$as1Id/return", $hrAdminA['user_id'], ['returned_date' => '2026-12-22'])['status'] === 200, 'HR Admin A returns reportee A1 asset (200)');
    assertTrue(apiCall('POST', "/api/assets/$as2Id/return", $hrAdminB['user_id'], ['returned_date' => '2026-12-22'])['status'] === 200, 'HR Admin B returns B1 asset (200)');
} finally {
    proc_terminate($serverProc);
    @proc_close($serverProc);

    if (!empty($createdAssetIds)) {
        $in = implode(',', array_map('intval', $createdAssetIds));
        $db->exec("DELETE FROM asset_assignments WHERE asset_id IN ($in)");
        $db->exec("DELETE FROM assets WHERE id IN ($in)");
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
