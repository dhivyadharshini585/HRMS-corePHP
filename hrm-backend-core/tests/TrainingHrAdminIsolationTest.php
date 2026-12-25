<?php
declare(strict_types=1);

/**
 * TrainingHrAdminIsolationTest.php
 *
 * Stage 10B: Training - HR Admin Hierarchy Isolation & IDOR Test Suite.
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

$port = 18120;
$tmpDir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'hrms_tr_s10b_' . uniqid();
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
$createdTrainingIds = [];
$createdAttendeeIds = [];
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
        $db->prepare("INSERT INTO departments (name, description, created_at, updated_at) VALUES (?, 'S10B', NOW(), NOW())")->execute(["S10TR Dept $suffix"]);
        $deptId = (int)$db->lastInsertId();
        $createdDeptId = $deptId;
    }
    $desigId = (int)$db->query("SELECT id FROM designations LIMIT 1")->fetchColumn();
    if ($desigId <= 0) {
        $db->prepare("INSERT INTO designations (title, description, created_at, updated_at) VALUES (?, 'S10B', NOW(), NOW())")->execute(["S10TR Desig $suffix"]);
        $desigId = (int)$db->lastInsertId();
        $createdDesigId = $desigId;
    }

    $createUserAndEmp = function (string $tag, string $roleName, ?int $managerEmpId = null, bool $withEmployee = true) use ($db, $roleIds, $deptId, $desigId, $suffix, &$createdUserIds, &$createdEmpIds): array {
        $email = "s10tr_{$tag}_{$suffix}@test.local";
        $hash = password_hash('Test@123', PASSWORD_BCRYPT);
        $db->prepare("INSERT INTO users (name, email, password, created_at, updated_at) VALUES (?, ?, ?, NOW(), NOW())")->execute(["S10TR $tag", $email, $hash]);
        $uid = (int)$db->lastInsertId();
        $createdUserIds[] = $uid;
        $db->prepare("INSERT INTO model_has_roles (role_id, model_type, model_id) VALUES (?, 'App\\\\Models\\\\User', ?)")->execute([$roleIds[$roleName], $uid]);

        $empId = null;
        if ($withEmployee) {
            $empCode = "S10TR-{$tag}-" . substr($suffix, -4);
            $db->prepare("INSERT INTO employees (employee_code, first_name, last_name, email, department_id, designation_id, manager_id, employment_status, date_of_joining, user_id, created_at, updated_at) VALUES (?, ?, 'User', ?, ?, ?, ?, 'Active', '2025-01-01', ?, NOW(), NOW())")
                ->execute([$empCode, "S10TR_$tag", $email, $deptId, $desigId, $managerEmpId, $uid]);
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

    // 1. Shared training catalogue
    $tr = apiCall('POST', '/api/trainings', $hrAdminA['user_id'], ['training_name' => "Security $suffix", 'start_date' => '2026-06-01', 'end_date' => '2026-06-02', 'status' => 'scheduled']);
    assertTrue($tr['status'] === 200 && !empty($tr['body']['data']['id']), 'HR Admin creates shared training (200)', $tr);
    $trainingId = (int)($tr['body']['data']['id'] ?? 0);
    if ($trainingId > 0) $createdTrainingIds[] = $trainingId;

    assertTrue(apiCall('GET', '/api/trainings', $empA2['user_id'])['status'] === 200, 'Employee reads shared training catalogue (200)');
    assertTrue(apiCall('POST', '/api/trainings', $empA2['user_id'], ['training_name' => 'Fail', 'start_date' => '2026-06-01', 'end_date' => '2026-06-02', 'status' => 'scheduled'])['status'] === 403, 'Employee blocked from creating training (403)');

    // 2. Enrollment & duplicate validation
    $attA2 = apiCall('POST', '/api/training-attendees', $hrAdminA['user_id'], ['training_id' => $trainingId, 'employee_id' => $empA2['employee_id']]);
    assertTrue($attA2['status'] === 200 && !empty($attA2['body']['data']['id']), 'HR Admin A enrolls indirect reportee A2 (200)', $attA2);
    $attA2Id = (int)($attA2['body']['data']['id'] ?? 0);
    if ($attA2Id > 0) $createdAttendeeIds[] = $attA2Id;

    assertTrue(apiCall('POST', '/api/training-attendees', $hrAdminA['user_id'], ['training_id' => $trainingId, 'employee_id' => $empA2['employee_id']])['status'] === 422, 'Duplicate enrollment validation preserved (422)');
    assertTrue(apiCall('POST', '/api/training-attendees', $hrAdminA['user_id'], ['training_id' => $trainingId, 'employee_id' => $empB1['employee_id']])['status'] === 403, 'HR Admin A blocked from enrolling B1 (403)');
    assertTrue(apiCall('POST', '/api/training-attendees', $unlinkedHrAdmin['user_id'], ['training_id' => $trainingId, 'employee_id' => $empA2['employee_id']])['status'] === 403, 'Unlinked HR Admin blocked from enrolling (403)');

    $attB1 = apiCall('POST', '/api/training-attendees', $hrAdminB['user_id'], ['training_id' => $trainingId, 'employee_id' => $empB1['employee_id']]);
    assertTrue($attB1['status'] === 200 && !empty($attB1['body']['data']['id']), 'HR Admin B enrolls B1 (200)', $attB1);
    $attB1Id = (int)($attB1['body']['data']['id'] ?? 0);
    if ($attB1Id > 0) $createdAttendeeIds[] = $attB1Id;

    // 3. Embedded attendees filtering in GET /api/trainings/{id}
    $trDetA = apiCall('GET', "/api/trainings/$trainingId", $hrAdminA['user_id']);
    $detEmpIdsA = array_map(fn($a) => (int)$a['employee_id'], $trDetA['body']['attendees'] ?? []);
    assertTrue($trDetA['status'] === 200 && in_array($empA2['employee_id'], $detEmpIdsA, true) && !in_array($empB1['employee_id'], $detEmpIdsA, true), 'GET /api/trainings/{id} scopes embedded attendees for HR Admin A');

    // 4. Attendee list, detail, update, delete isolation
    $listA = apiCall('GET', '/api/training-attendees', $hrAdminA['user_id']);
    $listEmpIdsA = array_map(fn($r) => (int)$r['employee_id'], is_array($listA['body']) ? $listA['body'] : []);
    assertTrue($listA['status'] === 200 && in_array($empA2['employee_id'], $listEmpIdsA, true) && !in_array($empB1['employee_id'], $listEmpIdsA, true), 'HR Admin A training-attendees list scoped to hierarchy');
    assertTrue(apiCall('GET', '/api/training-attendees?employee_id=' . $empB1['employee_id'], $hrAdminA['user_id'])['status'] === 403, 'HR Admin A blocked from ?employee_id=B1 (403)');

    $listU = apiCall('GET', '/api/training-attendees', $unlinkedHrAdmin['user_id']);
    assertTrue($listU['status'] === 200 && empty($listU['body']), 'Unlinked HR Admin gets empty training-attendees list');

    assertTrue(apiCall('GET', "/api/training-attendees/$attB1Id", $hrAdminA['user_id'])['status'] === 403, 'HR Admin A blocked from GET B1 attendee detail (403)');
    assertTrue(apiCall('PUT', "/api/training-attendees/$attB1Id", $hrAdminA['user_id'], ['completion_status' => 'completed'])['status'] === 403, 'HR Admin A blocked from PUT B1 attendee (403)');
    assertTrue(apiCall('DELETE', "/api/training-attendees/$attB1Id", $hrAdminA['user_id'])['status'] === 403, 'HR Admin A blocked from DELETE B1 attendee (403)');
    assertTrue(apiCall('PUT', "/api/training-attendees/$attA2Id", $hrAdminA['user_id'], ['completion_status' => 'completed'])['status'] === 200, 'HR Admin A updates reportee A2 completion status (200)');

    // Employee, Manager, HR Executive, Super Admin preserved
    assertTrue(apiCall('GET', "/api/training-attendees/$attA2Id", $empA2['user_id'])['status'] === 200, 'Employee A2 views own attendee record (200)');
    assertTrue(apiCall('GET', "/api/training-attendees/$attB1Id", $empA2['user_id'])['status'] === 403, 'Employee A2 blocked from B1 attendee record (403)');
    assertTrue(apiCall('GET', "/api/training-attendees/$attA2Id", $mgrA1['user_id'])['status'] === 200, 'Manager A1 views reportee A2 attendee record (200)');
    assertTrue(apiCall('GET', "/api/training-attendees/$attB1Id", $hrExec['user_id'])['status'] === 403, 'HR Executive blocked from out-of-hierarchy B1 attendee record (403)');
    assertTrue(apiCall('GET', "/api/training-attendees/$attB1Id", $superAdmin['user_id'])['status'] === 200, 'Super Admin views any attendee record (200)');
} finally {
    proc_terminate($serverProc);
    @proc_close($serverProc);

    if (!empty($createdAttendeeIds)) {
        $in = implode(',', array_map('intval', $createdAttendeeIds));
        $db->exec("DELETE FROM training_attendees WHERE id IN ($in)");
    }
    if (!empty($createdTrainingIds)) {
        $in = implode(',', array_map('intval', $createdTrainingIds));
        $db->exec("DELETE FROM trainings WHERE id IN ($in)");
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
