<?php
declare(strict_types=1);

/**
 * OrganizationHrAdminIsolationTest.php
 *
 * Stage 9: Organization & Reporting Management - HR Admin Hierarchy Isolation Test Suite.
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
        $extra = $debugRes !== null ? ' | status=' . ($debugRes['status'] ?? '?') . ' body=' . substr(json_encode($debugRes['body'] ?? null), 0, 500) : '';
        echo "FAIL [$label]$extra\n";
    }
}

$port = 18112;
$tmpDir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'hrms_org_stage9_' . uniqid();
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
    curl_setopt($ch, CURLOPT_TIMEOUT, 15);
    $raw = curl_exec($ch);
    $status = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    $decoded = is_string($raw) ? json_decode($raw, true) : null;
    return [
        'status' => $status,
        'body' => is_array($decoded) ? $decoded : ['raw' => $raw],
    ];
}

function collectTreeIds(array $nodes): array {
    $ids = [];
    foreach ($nodes as $n) {
        if (isset($n['id'])) $ids[] = (int)$n['id'];
        if (!empty($n['children'])) {
            $ids = array_merge($ids, collectTreeIds($n['children']));
        }
    }
    return $ids;
}

$createdUserIds = [];
$createdEmpIds = [];
$createdDeptId = null;
$createdDesigId = null;
$bulkCreatedCodes = [];

try {
    $suffix = (string)time() . '_' . rand(100, 999);

    $roleIds = [];
    foreach (['Super Admin', 'HR Admin', 'HR Executive', 'Manager', 'Employee'] as $rName) {
        $stmt = $db->prepare("SELECT id FROM roles WHERE name = ? LIMIT 1");
        $stmt->execute([$rName]);
        $rid = $stmt->fetchColumn();
        if (!$rid) {
            throw new RuntimeException("Missing role '$rName' in test DB");
        }
        $roleIds[$rName] = (int)$rid;
    }

    $deptId = (int)$db->query("SELECT id FROM departments LIMIT 1")->fetchColumn();
    $deptName = (string)$db->query("SELECT name FROM departments LIMIT 1")->fetchColumn();
    if ($deptId <= 0) {
        $deptName = "Stage9 Dept $suffix";
        $db->prepare("INSERT INTO departments (name, description, created_at, updated_at) VALUES (?, 'Stage 9 test dept', NOW(), NOW())")
            ->execute([$deptName]);
        $deptId = (int)$db->lastInsertId();
        $createdDeptId = $deptId;
    }
    $desigId = (int)$db->query("SELECT id FROM designations LIMIT 1")->fetchColumn();
    $desigTitle = (string)$db->query("SELECT title FROM designations LIMIT 1")->fetchColumn();
    if ($desigId <= 0) {
        $desigTitle = "Stage9 Desig $suffix";
        $db->prepare("INSERT INTO designations (title, description, created_at, updated_at) VALUES (?, 'Stage 9 test desig', NOW(), NOW())")
            ->execute([$desigTitle]);
        $desigId = (int)$db->lastInsertId();
        $createdDesigId = $desigId;
    }

    $createUserAndEmp = function (string $tag, string $roleName, ?int $managerEmpId = null, bool $withEmployee = true) use ($db, $roleIds, $deptId, $desigId, $suffix, &$createdUserIds, &$createdEmpIds): array {
        $email = "s9_{$tag}_{$suffix}@test.local";
        $hash = password_hash('Test@123', PASSWORD_BCRYPT);
        $db->prepare("INSERT INTO users (name, email, password, created_at, updated_at) VALUES (?, ?, ?, NOW(), NOW())")
            ->execute(["Stage9 $tag", $email, $hash]);
        $uid = (int)$db->lastInsertId();
        $createdUserIds[] = $uid;

        $db->prepare("INSERT INTO model_has_roles (role_id, model_type, model_id) VALUES (?, 'App\\\\Models\\\\User', ?)")
            ->execute([$roleIds[$roleName], $uid]);

        $empId = null;
        $empCode = null;
        if ($withEmployee) {
            $empCode = "S9-{$tag}-" . substr($suffix, -5);
            $db->prepare("INSERT INTO employees (employee_code, first_name, last_name, email, department_id, designation_id, manager_id, employment_status, date_of_joining, user_id, created_at, updated_at) VALUES (?, ?, 'Person', ?, ?, ?, ?, 'Active', '2025-01-01', ?, NOW(), NOW())")
                ->execute([$empCode, "S9_$tag", $email, $deptId, $desigId, $managerEmpId, $uid]);
            $empId = (int)$db->lastInsertId();
            $createdEmpIds[] = $empId;
        }
        return ['user_id' => $uid, 'employee_id' => $empId, 'emp_code' => $empCode, 'first_name' => "S9_$tag", 'email' => $email];
    };

    // 1. Two independent HR Admin hierarchies
    $superAdmin = $createUserAndEmp('sa', 'Super Admin', null, true);
    $hrAdminA = $createUserAndEmp('hra', 'HR Admin', $superAdmin['employee_id'], true);
    $mgrA1 = $createUserAndEmp('ma1', 'Manager', $hrAdminA['employee_id'], true);
    $empA2 = $createUserAndEmp('ea2', 'Employee', $mgrA1['employee_id'], true);
    $hrAdminB = $createUserAndEmp('hrb', 'HR Admin', $superAdmin['employee_id'], true);
    $mgrB1 = $createUserAndEmp('mb1', 'Manager', $hrAdminB['employee_id'], true);
    $empB2 = $createUserAndEmp('eb2', 'Employee', $mgrB1['employee_id'], true);
    $unlinkedHrAdmin = $createUserAndEmp('uhra', 'HR Admin', null, false);

    // 2 & 3 & 4. Organization Tree isolation
    $treeA = apiCall('GET', '/api/organization/tree', $hrAdminA['user_id']);
    $treeIdsA = collectTreeIds($treeA['body']['roots'] ?? []);
    assertTrue(
        $treeA['status'] === 200
        && in_array($hrAdminA['employee_id'], $treeIdsA, true)
        && in_array($mgrA1['employee_id'], $treeIdsA, true)
        && in_array($empA2['employee_id'], $treeIdsA, true)
        && !in_array($hrAdminB['employee_id'], $treeIdsA, true)
        && !in_array($empB2['employee_id'], $treeIdsA, true)
        && !in_array($superAdmin['employee_id'], $treeIdsA, true),
        '2. HR Admin A sees only A organization tree',
        $treeA
    );

    $treeB = apiCall('GET', '/api/organization/tree', $hrAdminB['user_id']);
    $treeIdsB = collectTreeIds($treeB['body']['roots'] ?? []);
    assertTrue(
        $treeB['status'] === 200
        && in_array($hrAdminB['employee_id'], $treeIdsB, true)
        && in_array($mgrB1['employee_id'], $treeIdsB, true)
        && in_array($empB2['employee_id'], $treeIdsB, true)
        && !in_array($hrAdminA['employee_id'], $treeIdsB, true)
        && !in_array($empA2['employee_id'], $treeIdsB, true),
        '3. HR Admin B sees only B organization tree',
        $treeB
    );

    $treeU = apiCall('GET', '/api/organization/tree', $unlinkedHrAdmin['user_id']);
    assertTrue(
        $treeU['status'] === 200
        && empty($treeU['body']['roots'])
        && (int)($treeU['body']['total_employees'] ?? -1) === 0,
        '4. Unlinked HR Admin receives empty tree and zero counts',
        $treeU
    );

    // 5 & 6. Reporting Chain
    $chainA = apiCall('GET', '/api/organization/chain?employee_id=' . $empA2['employee_id'], $hrAdminA['user_id']);
    assertTrue($chainA['status'] === 200 && (int)($chainA['body']['employee']['id'] ?? 0) === $empA2['employee_id'], '5. HR Admin A views chain within own hierarchy (200)', $chainA);
    assertTrue(apiCall('GET', '/api/organization/chain?employee_id=' . $empB2['employee_id'], $hrAdminA['user_id'])['status'] === 403, '6a. Cross-hierarchy chain employee_id returns 403');
    assertTrue(apiCall('GET', '/api/organization/chain?search=' . urlencode($empB2['emp_code']), $hrAdminA['user_id'])['status'] === 404, '6b. Cross-hierarchy chain search does not find B2 (404)');

    // 7 & 8. Manager Candidate Lists
    $candA2 = apiCall('GET', '/api/organization/candidates/' . $empA2['employee_id'], $hrAdminA['user_id']);
    $candIdsA2 = array_map(fn($r) => (int)$r['id'], $candA2['body']['data'] ?? []);
    assertTrue(
        $candA2['status'] === 200
        && in_array($hrAdminA['employee_id'], $candIdsA2, true)
        && in_array($mgrA1['employee_id'], $candIdsA2, true)
        && !in_array($empA2['employee_id'], $candIdsA2, true)
        && !in_array($hrAdminB['employee_id'], $candIdsA2, true)
        && !in_array($mgrB1['employee_id'], $candIdsA2, true),
        '7a. /candidates/{id} is hierarchy-scoped for HR Admin A',
        $candA2
    );

    $rmCandA2 = apiCall('GET', '/api/organization/reporting-manager-candidates/' . $empA2['employee_id'], $hrAdminA['user_id']);
    $rmCandIdsA2 = array_map(fn($r) => (int)$r['id'], $rmCandA2['body']['data'] ?? []);
    assertTrue(
        $rmCandA2['status'] === 200
        && in_array($hrAdminA['employee_id'], $rmCandIdsA2, true)
        && in_array($mgrA1['employee_id'], $rmCandIdsA2, true)
        && !in_array($empA2['employee_id'], $rmCandIdsA2, true)
        && !in_array($mgrB1['employee_id'], $rmCandIdsA2, true),
        '7b. /reporting-manager-candidates/{id} is hierarchy-scoped for HR Admin A',
        $rmCandA2
    );

    assertTrue(apiCall('GET', '/api/organization/candidates/' . $empB2['employee_id'], $hrAdminA['user_id'])['status'] === 403, '8a. Unauthorized /candidates/{id} returns 403');
    assertTrue(apiCall('GET', '/api/organization/reporting-manager-candidates/' . $empB2['employee_id'], $hrAdminA['user_id'])['status'] === 403, '8b. Unauthorized /reporting-manager-candidates/{id} returns 403');
    assertTrue(apiCall('GET', '/api/organization/reporting-manager-candidates/' . $hrAdminA['employee_id'], $hrAdminA['user_id'])['status'] === 403, '8c. Self target on /reporting-manager-candidates returns 403');

    // 9. Manageable Employees
    $mgA = apiCall('GET', '/api/organization/manageable-employees', $hrAdminA['user_id']);
    $mgIdsA = array_map(fn($r) => (int)$r['id'], $mgA['body']['data'] ?? []);
    assertTrue(
        $mgA['status'] === 200
        && in_array($mgrA1['employee_id'], $mgIdsA, true)
        && in_array($empA2['employee_id'], $mgIdsA, true)
        && !in_array($hrAdminA['employee_id'], $mgIdsA, true)
        && !in_array($empB2['employee_id'], $mgIdsA, true),
        '9a. Manageable employees scoped to reportees only for HR Admin A',
        $mgA
    );
    $mgU = apiCall('GET', '/api/organization/manageable-employees', $unlinkedHrAdmin['user_id']);
    assertTrue($mgU['status'] === 200 && empty($mgU['body']['data']), '9b. Unlinked HR Admin receives empty manageable-employees');

    // 10–15. Reporting Relationship Updates
    $updOk1 = apiCall('PUT', '/api/organization/reporting-relationship', $hrAdminA['user_id'], [
        'employee_id' => $empA2['employee_id'],
        'manager_id' => $hrAdminA['employee_id'],
    ]);
    assertTrue($updOk1['status'] === 200 && (int)($updOk1['body']['data']['manager_id'] ?? 0) === $hrAdminA['employee_id'], '10a. HR Admin A reassigns reportee to self (200)', $updOk1);

    $updOk2 = apiCall('PUT', '/api/employees/' . $empA2['employee_id'] . '/reporting-relationship', $hrAdminA['user_id'], [
        'manager_id' => $mgrA1['employee_id'],
    ]);
    assertTrue($updOk2['status'] === 200 && (int)($updOk2['body']['data']['manager_id'] ?? 0) === $mgrA1['employee_id'], '10b. HR Admin A reassigns reportee back to Mgr A1 (200)', $updOk2);

    assertTrue(apiCall('PUT', '/api/organization/reporting-relationship', $hrAdminA['user_id'], [
        'employee_id' => $empB2['employee_id'],
        'manager_id' => $hrAdminA['employee_id'],
    ])['status'] === 403, '11. Cross-hierarchy employee modification returns 403');

    assertTrue(apiCall('PUT', '/api/organization/reporting-relationship', $hrAdminA['user_id'], [
        'employee_id' => $empA2['employee_id'],
        'manager_id' => $mgrB1['employee_id'],
    ])['status'] === 403, '12. Cross-hierarchy manager assignment returns 403');

    assertTrue(apiCall('PUT', '/api/organization/reporting-relationship', $hrAdminA['user_id'], [
        'employee_id' => $empA2['employee_id'],
        'manager_id' => null,
    ])['status'] === 403, '13. Setting manager_id = NULL blocked for HR Admin (403)');

    assertTrue(apiCall('PUT', '/api/organization/reporting-relationship', $hrAdminA['user_id'], [
        'employee_id' => $hrAdminA['employee_id'],
        'manager_id' => $mgrA1['employee_id'],
    ])['status'] === 403, '14. Self reporting relationship modification blocked (403)');

    assertTrue(apiCall('PUT', '/api/organization/reporting-relationship', $unlinkedHrAdmin['user_id'], [
        'employee_id' => $empA2['employee_id'],
        'manager_id' => $mgrA1['employee_id'],
    ])['status'] === 403, '15. Unlinked HR Admin cannot modify relationships (403)');

    // 16–18. Super Admin, Manager, Employee preserved
    $saTree = apiCall('GET', '/api/organization/tree', $superAdmin['user_id']);
    $saTreeIds = collectTreeIds($saTree['body']['roots'] ?? []);
    assertTrue($saTree['status'] === 200 && in_array($empA2['employee_id'], $saTreeIds, true) && in_array($empB2['employee_id'], $saTreeIds, true), '16a. Super Admin retains organization-wide tree');

    $saNullUpd = apiCall('PUT', '/api/organization/reporting-relationship', $superAdmin['user_id'], [
        'employee_id' => $empA2['employee_id'],
        'manager_id' => null,
    ]);
    assertTrue($saNullUpd['status'] === 200, '16b. Super Admin can set manager_id = NULL (200)', $saNullUpd);
    // Restore Emp A2 under Mgr A1
    apiCall('PUT', '/api/organization/reporting-relationship', $superAdmin['user_id'], [
        'employee_id' => $empA2['employee_id'],
        'manager_id' => $mgrA1['employee_id'],
    ]);

    $mgrMg = apiCall('GET', '/api/organization/manageable-employees', $mgrA1['user_id']);
    $mgrMgIds = array_map(fn($r) => (int)$r['id'], $mgrMg['body']['data'] ?? []);
    assertTrue($mgrMg['status'] === 200 && in_array($empA2['employee_id'], $mgrMgIds, true) && !in_array($empB2['employee_id'], $mgrMgIds, true), '17. Manager existing subtree behavior preserved');

    assertTrue(apiCall('GET', '/api/organization/manageable-employees', $empA2['user_id'])['status'] === 403, '18a. Employee blocked from manageable-employees (403)');
    assertTrue(apiCall('PUT', '/api/organization/reporting-relationship', $empA2['user_id'], [
        'employee_id' => $empA2['employee_id'],
        'manager_id' => $mgrA1['employee_id'],
    ])['status'] === 403, '18b. Employee blocked from updating reporting relationship (403)');

    // 19–22. Bulk Employee Import manager validation (confirm endpoint re-validates server-side)
    $makeBulkRow = function (int $excelRow, string $code, string $email, string $mgrCode) use ($deptName, $desigTitle): array {
        return [
            'excel_row' => $excelRow,
            'raw' => [
                'Employee ID' => $code,
                'First Name' => 'Bulk',
                'Last Name' => 'User',
                'Full Name' => 'Bulk User',
                'Gender' => 'Male',
                'Date of Birth' => '1995-01-15',
                'Work Email' => $email,
                'Date of Joining' => '2025-02-01',
                'Employment Status' => 'Active',
                'Location' => 'Headquarters',
                'Department' => $deptName,
                'Designation' => $desigTitle,
                'Reporting Manager (Manager ID)' => $mgrCode,
                'Employment Type' => 'Full-time',
                'Create User Login Account' => 'No',
            ],
        ];
    };

    $bCodeBlank = "S9BK1-" . substr($suffix, -4);
    $bCodeCross = "S9BK2-" . substr($suffix, -4);
    $bCodeOk = "S9BK3-" . substr($suffix, -4);
    $bCodeSub = "S9BK4-" . substr($suffix, -4);
    $bulkCreatedCodes = [$bCodeBlank, $bCodeCross, $bCodeOk, $bCodeSub];

    $bulkFailRes = apiCall('POST', '/api/employees/bulk-import', $hrAdminA['user_id'], [
        'rows' => [
            $makeBulkRow(2, $bCodeBlank, "s9bk1_$suffix@test.local", ''),
            $makeBulkRow(3, $bCodeCross, "s9bk2_$suffix@test.local", $mgrB1['emp_code']),
        ],
    ]);
    $failErr0 = implode(' | ', $bulkFailRes['body']['failed_rows'][0]['errors'] ?? []);
    $failErr1 = implode(' | ', $bulkFailRes['body']['failed_rows'][1]['errors'] ?? []);
    assertTrue(
        $bulkFailRes['status'] === 200
        && (int)($bulkFailRes['body']['imported_count'] ?? -1) === 0
        && (int)($bulkFailRes['body']['failed_count'] ?? 0) === 2
        && stripos($failErr0, 'required') !== false
        && stripos($failErr1, 'outside your reporting hierarchy') !== false,
        '19 & 20 & 22. Bulk import rejects blank and cross-HR-Admin manager IDs for HR Admin',
        $bulkFailRes
    );

    // 21. Validate valid HR Admin bulk rows (direct + same-batch chain) and same-batch cross-hierarchy rejection
    require_once "$backendDir/routes_bulk_employees.php";
    $refData = getBulkImportReferenceData($db, false);
    $hrAScope = [
        'is_hr_admin' => true,
        'caller_emp_id' => $hrAdminA['employee_id'],
        'team_ids' => [$mgrA1['employee_id'], $empA2['employee_id']],
    ];
    $validBatchRes = validateBulkEmployeeRows([
        ['excel_row' => 2, 'assoc' => $makeBulkRow(2, $bCodeOk, "s9bk3_$suffix@test.local", $mgrA1['emp_code'])['raw']],
        ['excel_row' => 3, 'assoc' => $makeBulkRow(3, $bCodeSub, "s9bk4_$suffix@test.local", $bCodeOk)['raw']],
    ], $refData, false, true, $hrAScope);
    assertTrue(
        (int)$validBatchRes['valid_count'] === 2 && (int)$validBatchRes['invalid_count'] === 0,
        '21a. Valid HR Admin bulk rows (direct + same-batch chain) pass validation',
        ['status' => 200, 'body' => $validBatchRes]
    );

    $crossBatchRes = validateBulkEmployeeRows([
        ['excel_row' => 2, 'assoc' => $makeBulkRow(2, $bCodeCross, "s9bk5_$suffix@test.local", $mgrB1['emp_code'])['raw']],
        ['excel_row' => 3, 'assoc' => $makeBulkRow(3, $bCodeSub, "s9bk6_$suffix@test.local", $bCodeCross)['raw']],
    ], $refData, false, true, $hrAScope);
    assertTrue(
        (int)$crossBatchRes['valid_count'] === 0 && (int)$crossBatchRes['invalid_count'] === 2,
        '21b. Same-batch chain terminating outside HR Admin hierarchy is rejected'
    );
} finally {
    proc_terminate($serverProc);
    @proc_close($serverProc);

    if (!empty($bulkCreatedCodes)) {
        $inCodes = implode(',', array_map(fn($c) => $db->quote($c), $bulkCreatedCodes));
        $db->exec("DELETE FROM employees WHERE employee_code IN ($inCodes)");
    }
    if (!empty($createdEmpIds)) {
        $in = implode(',', array_map('intval', $createdEmpIds));
        $db->exec("DELETE FROM audit_logs WHERE entity_type = 'Employee' AND entity_id IN ($in)");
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
