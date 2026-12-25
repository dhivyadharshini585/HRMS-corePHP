<?php
declare(strict_types=1);

/**
 * GlobalSearchHrAdminIsolationTest.php
 *
 * Stage 8: Global Search - HR Admin Hierarchy Isolation Test Suite.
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
$activeDb = (string)$db->query("SELECT DATABASE()")->fetchColumn();
echo "Active Test Database: $activeDb\n";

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
        $extra = $debugRes !== null ? ' | status=' . ($debugRes['status'] ?? '?') . ' body=' . substr(json_encode($debugRes['body'] ?? null), 0, 220) : '';
        echo "FAIL [$label]$extra\n";
    }
}

$port = 18111;
$tmpDir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'hrms_gs_stage8_' . uniqid();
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
$createdDeptId = null;
$createdDesigId = null;

try {
    $suffix = (string)time() . '_' . rand(100, 999);
    $commonToken = "S8GS_$suffix";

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

    $deptId = (int)$db->query("SELECT id FROM departments LIMIT 1")->fetchColumn();
    if ($deptId <= 0) {
        $db->prepare("INSERT INTO departments (name, description, created_at, updated_at) VALUES (?, 'Stage 8 test dept', NOW(), NOW())")
            ->execute(["Stage8 Dept $suffix"]);
        $deptId = (int)$db->lastInsertId();
        $createdDeptId = $deptId;
    }
    $desigId = (int)$db->query("SELECT id FROM designations LIMIT 1")->fetchColumn();
    if ($desigId <= 0) {
        $db->prepare("INSERT INTO designations (title, description, created_at, updated_at) VALUES (?, 'Stage 8 test desig', NOW(), NOW())")
            ->execute(["Stage8 Desig $suffix"]);
        $desigId = (int)$db->lastInsertId();
        $createdDesigId = $desigId;
    }

    $createUserAndEmp = function (string $tag, string $roleName, ?int $managerEmpId = null, bool $withEmployee = true) use ($db, $roleIds, $deptId, $desigId, $suffix, $commonToken, &$createdUserIds, &$createdEmpIds): array {
        $email = "s8_{$tag}_{$suffix}@test.local";
        $hash = password_hash('Test@123', PASSWORD_BCRYPT);
        $db->prepare("INSERT INTO users (name, email, password, created_at, updated_at) VALUES (?, ?, ?, NOW(), NOW())")
            ->execute(["Stage8 $tag", $email, $hash]);
        $uid = (int)$db->lastInsertId();
        $createdUserIds[] = $uid;

        $db->prepare("INSERT INTO model_has_roles (role_id, model_type, model_id) VALUES (?, 'App\\\\Models\\\\User', ?)")
            ->execute([$roleIds[$roleName], $uid]);

        $empId = null;
        $empCode = null;
        $firstName = null;
        if ($withEmployee) {
            $empCode = "S8-{$tag}-" . substr($suffix, -5);
            $firstName = "{$commonToken}_{$tag}";
            $db->prepare("INSERT INTO employees (employee_code, first_name, last_name, email, department_id, designation_id, manager_id, employment_status, date_of_joining, user_id, created_at, updated_at) VALUES (?, ?, 'Person', ?, ?, ?, ?, 'Active', '2025-01-01', ?, NOW(), NOW())")
                ->execute([$empCode, $firstName, $email, $deptId, $desigId, $managerEmpId, $uid]);
            $empId = (int)$db->lastInsertId();
            $createdEmpIds[] = $empId;
        }
        return [
            'user_id' => $uid,
            'employee_id' => $empId,
            'emp_code' => $empCode,
            'first_name' => $firstName,
            'email' => $email,
        ];
    };

    $superAdmin = $createUserAndEmp('sa', 'Super Admin', null, true);
    $hrAdminA = $createUserAndEmp('hra', 'HR Admin', null, true);
    $mgrA1 = $createUserAndEmp('m1', 'Manager', $hrAdminA['employee_id'], true);      // direct reportee of HR Admin A
    $empA2 = $createUserAndEmp('e2', 'Employee', $mgrA1['employee_id'], true);        // indirect reportee of HR Admin A
    $hrAdminB = $createUserAndEmp('hrb', 'HR Admin', null, true);
    $empB1 = $createUserAndEmp('b1', 'Employee', $hrAdminB['employee_id'], true);     // reportee of HR Admin B
    $unlinkedHrAdmin = $createUserAndEmp('uhra', 'HR Admin', null, false);
    $hrExec = $createUserAndEmp('hre', 'HR Executive', $hrAdminA['employee_id'], true);
    $hrExecTeam = $createUserAndEmp('hret', 'HR Executive', $hrAdminA['employee_id'], true);
    $empHreDirect = $createUserAndEmp('hred', 'Manager', $hrExecTeam['employee_id'], true);
    $empHreIndirect = $createUserAndEmp('hrei', 'Employee', $empHreDirect['employee_id'], true);
    $payrollAdmin = $createUserAndEmp('pay', 'Finance/Payroll Admin', null, true);

    $extractIds = fn(array $res): array => array_map(fn($r) => (int)$r['id'], $res['body']['data'] ?? []);

    // 1. HR Admin A can search direct reportees and indirect reportees (and can view own detail on /api/employees/{id})
    $resHRA = apiCall('GET', '/api/employees?search=' . urlencode($commonToken), $hrAdminA['user_id']);
    $idsHRA = $extractIds($resHRA);
    assertTrue(
        $resHRA['status'] === 200
        && in_array($mgrA1['employee_id'], $idsHRA, true)
        && in_array($empA2['employee_id'], $idsHRA, true),
        '1. HR Admin A searches direct reportee and indirect reportee',
        $resHRA
    );

    // 2. HR Admin A cannot discover HR Admin B or B's reportees through name, employee code, or email searches
    assertTrue(
        !in_array($hrAdminB['employee_id'], $idsHRA, true) && !in_array($empB1['employee_id'], $idsHRA, true),
        '2a. HR Admin A common search excludes HR Admin B and B1'
    );
    $byNameB1 = apiCall('GET', '/api/employees?search=' . urlencode($empB1['first_name']), $hrAdminA['user_id']);
    assertTrue($byNameB1['status'] === 200 && empty($byNameB1['body']['data']), '2b. HR Admin A cannot discover B1 by name', $byNameB1);

    $byCodeB1 = apiCall('GET', '/api/employees?search=' . urlencode($empB1['emp_code']), $hrAdminA['user_id']);
    assertTrue($byCodeB1['status'] === 200 && empty($byCodeB1['body']['data']), '2c. HR Admin A cannot discover B1 by employee code', $byCodeB1);

    $byEmailHRB = apiCall('GET', '/api/employees?search=' . urlencode($hrAdminB['email']), $hrAdminA['user_id']);
    assertTrue($byEmailHRB['status'] === 200 && empty($byEmailHRB['body']['data']), '2d. HR Admin A cannot discover HR Admin B by email', $byEmailHRB);

    // 3. Unlinked HR Admin receives empty search results & 403 on detail
    $resUnlinked = apiCall('GET', '/api/employees?search=' . urlencode($commonToken), $unlinkedHrAdmin['user_id']);
    assertTrue($resUnlinked['status'] === 200 && empty($resUnlinked['body']['data']), '3a. Unlinked HR Admin receives empty search results', $resUnlinked);
    assertTrue(apiCall('GET', '/api/employees/' . $mgrA1['employee_id'], $unlinkedHrAdmin['user_id'])['status'] === 403, '3b. Unlinked HR Admin blocked on detail endpoint (403)');

    // 4. HR Admin A can access own and reportee employee details
    assertTrue(apiCall('GET', '/api/employees/' . $hrAdminA['employee_id'], $hrAdminA['user_id'])['status'] === 200, '4a. HR Admin A views own employee detail (200)');
    assertTrue(apiCall('GET', '/api/employees/' . $mgrA1['employee_id'], $hrAdminA['user_id'])['status'] === 200, '4b. HR Admin A views direct reportee detail (200)');
    assertTrue(apiCall('GET', '/api/employees/' . $empA2['employee_id'], $hrAdminA['user_id'])['status'] === 200, '4c. HR Admin A views indirect reportee detail (200)');

    // 5. HR Admin A receives HTTP 403 for another HR Admin's employee details
    assertTrue(apiCall('GET', '/api/employees/' . $hrAdminB['employee_id'], $hrAdminA['user_id'])['status'] === 403, '5a. HR Admin A blocked from HR Admin B detail (403)');
    assertTrue(apiCall('GET', '/api/employees/' . $empB1['employee_id'], $hrAdminA['user_id'])['status'] === 403, '5b. HR Admin A blocked from B1 detail (403)');

    // 6. Super Admin retains organization-wide search access
    $resSA = apiCall('GET', '/api/employees?search=' . urlencode($commonToken), $superAdmin['user_id']);
    $idsSA = $extractIds($resSA);
    assertTrue(
        $resSA['status'] === 200
        && in_array($hrAdminA['employee_id'], $idsSA, true)
        && in_array($empA2['employee_id'], $idsSA, true)
        && in_array($hrAdminB['employee_id'], $idsSA, true)
        && in_array($empB1['employee_id'], $idsSA, true),
        '6. Super Admin retains organization-wide search access',
        $resSA
    );

    // 7. HR Executive hierarchy-scoped search & Finance/Payroll Admin org-wide search
    $resHREZero = apiCall('GET', '/api/employees?search=' . urlencode($commonToken), $hrExec['user_id']);
    assertTrue(
        $resHREZero['status'] === 200 && empty($resHREZero['body']['data']),
        '7a1. HR Executive with no reportees receives empty administrative search results',
        $resHREZero
    );

    $resHRETeam = apiCall('GET', '/api/employees?search=' . urlencode($commonToken), $hrExecTeam['user_id']);
    $idsHRETeam = $extractIds($resHRETeam);
    assertTrue(
        $resHRETeam['status'] === 200
        && in_array($empHreDirect['employee_id'], $idsHRETeam, true)
        && in_array($empHreIndirect['employee_id'], $idsHRETeam, true)
        && !in_array($hrExecTeam['employee_id'], $idsHRETeam, true)
        && !in_array($empB1['employee_id'], $idsHRETeam, true)
        && !in_array($empA2['employee_id'], $idsHRETeam, true),
        '7a2. HR Executive searches direct & indirect reportees only (excludes self and out-of-hierarchy employees)',
        $resHRETeam
    );

    $resPay = apiCall('GET', '/api/employees?search=' . urlencode($commonToken), $payrollAdmin['user_id']);
    $idsPay = $extractIds($resPay);
    assertTrue(
        $resPay['status'] === 200
        && in_array($empA2['employee_id'], $idsPay, true)
        && in_array($empB1['employee_id'], $idsPay, true),
        '7b. Finance/Payroll Admin retains organization-wide search access',
        $resPay
    );

    // 8. Manager retains existing hierarchy-scoped search behavior (reportees only)
    $resMgr = apiCall('GET', '/api/employees?search=' . urlencode($commonToken), $mgrA1['user_id']);
    $idsMgr = $extractIds($resMgr);
    assertTrue(
        $resMgr['status'] === 200
        && in_array($empA2['employee_id'], $idsMgr, true)
        && !in_array($hrAdminA['employee_id'], $idsMgr, true)
        && !in_array($empB1['employee_id'], $idsMgr, true),
        '8. Manager retains hierarchy-scoped search behavior (reportees only)',
        $resMgr
    );
} finally {
    proc_terminate($serverProc);
    @proc_close($serverProc);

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
    @array_map('unlink', glob($tmpDir . DIRECTORY_SEPARATOR . '*'));
    @rmdir($tmpDir);
}

echo "\nSUMMARY: Passed=$passed, Failed=$failed\n";
exit($failed > 0 ? 1 : 0);
