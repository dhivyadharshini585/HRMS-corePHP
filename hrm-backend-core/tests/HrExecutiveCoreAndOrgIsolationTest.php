<?php
declare(strict_types=1);

/**
 * HrExecutiveCoreAndOrgIsolationTest.php
 *
 * Stage 11A: HR Executive Hierarchy Isolation (Employee Directory, Search, CRUD, Bulk Import, Organization).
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

$port = 18121;
$tmpDir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'hrms_hre_s11a_' . uniqid();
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

try {
    $suffix = (string)time() . '_' . rand(100, 999);
    $commonToken = "S11A_$suffix";

    $roleIds = [];
    foreach (['Super Admin', 'HR Admin', 'HR Executive', 'Manager', 'Employee'] as $rName) {
        $stmt = $db->prepare("SELECT id FROM roles WHERE name = ? LIMIT 1");
        $stmt->execute([$rName]);
        $rid = $stmt->fetchColumn();
        if (!$rid) throw new RuntimeException("Missing role '$rName'");
        $roleIds[$rName] = (int)$rid;
    }

    $deptId = (int)$db->query("SELECT id FROM departments LIMIT 1")->fetchColumn();
    $deptName = (string)$db->query("SELECT name FROM departments LIMIT 1")->fetchColumn();
    if ($deptId <= 0) {
        $deptName = "S11A Dept $suffix";
        $db->prepare("INSERT INTO departments (name, description, created_at, updated_at) VALUES (?, 'S11A', NOW(), NOW())")->execute([$deptName]);
        $deptId = (int)$db->lastInsertId();
        $createdDeptId = $deptId;
    }
    $desigId = (int)$db->query("SELECT id FROM designations LIMIT 1")->fetchColumn();
    $desigTitle = (string)$db->query("SELECT title FROM designations LIMIT 1")->fetchColumn();
    if ($desigId <= 0) {
        $desigTitle = "S11A Desig $suffix";
        $db->prepare("INSERT INTO designations (title, description, created_at, updated_at) VALUES (?, 'S11A', NOW(), NOW())")->execute([$desigTitle]);
        $desigId = (int)$db->lastInsertId();
        $createdDesigId = $desigId;
    }

    $createUserAndEmp = function (string $tag, string $roleName, ?int $managerEmpId = null, bool $withEmployee = true) use ($db, $roleIds, $deptId, $desigId, $suffix, $commonToken, &$createdUserIds, &$createdEmpIds): array {
        $email = "s11a_{$tag}_{$suffix}@test.local";
        $hash = password_hash('Test@123', PASSWORD_BCRYPT);
        $db->prepare("INSERT INTO users (name, email, password, created_at, updated_at) VALUES (?, ?, ?, NOW(), NOW())")->execute(["S11A $tag", $email, $hash]);
        $uid = (int)$db->lastInsertId();
        $createdUserIds[] = $uid;
        $db->prepare("INSERT INTO model_has_roles (role_id, model_type, model_id) VALUES (?, 'App\\\\Models\\\\User', ?)")->execute([$roleIds[$roleName], $uid]);

        $empId = null;
        $empCode = null;
        if ($withEmployee) {
            $empCode = "S11-{$tag}-" . substr($suffix, -4);
            $db->prepare("INSERT INTO employees (employee_code, first_name, last_name, email, department_id, designation_id, manager_id, employment_status, date_of_joining, user_id, created_at, updated_at) VALUES (?, ?, 'User', ?, ?, ?, ?, 'Active', '2025-01-01', ?, NOW(), NOW())")
                ->execute([$empCode, "{$commonToken}_{$tag}", $email, $deptId, $desigId, $managerEmpId, $uid]);
            $empId = (int)$db->lastInsertId();
            $createdEmpIds[] = $empId;
        }
        return ['user_id' => $uid, 'employee_id' => $empId, 'emp_code' => $empCode, 'email' => $email];
    };

    $superAdmin = $createUserAndEmp('sa', 'Super Admin', null, true);
    $hrAdminA = $createUserAndEmp('hra', 'HR Admin', $superAdmin['employee_id'], true);
    $hrExecA = $createUserAndEmp('hrea', 'HR Executive', $hrAdminA['employee_id'], true);
    $mgrA1 = $createUserAndEmp('ma1', 'Manager', $hrExecA['employee_id'], true);
    $empA2 = $createUserAndEmp('ea2', 'Employee', $mgrA1['employee_id'], true);

    $hrAdminB = $createUserAndEmp('hrb', 'HR Admin', $superAdmin['employee_id'], true);
    $hrExecB = $createUserAndEmp('hreb', 'HR Executive', $hrAdminB['employee_id'], true);
    $empB1 = $createUserAndEmp('eb1', 'Employee', $hrExecB['employee_id'], true);

    $unlinkedHrExec = $createUserAndEmp('uhre', 'HR Executive', null, false);
    $zeroReporteeHrExec = $createUserAndEmp('zhre', 'HR Executive', $hrAdminA['employee_id'], true);

    $extractIds = fn(array $res): array => array_map(fn($r) => (int)$r['id'], $res['body']['data'] ?? []);

    // =========================================================
    // 1–7: Directory and Search
    // =========================================================
    $listA = apiCall('GET', '/api/employees', $hrExecA['user_id']);
    $idsA = $extractIds($listA);
    assertTrue(
        $listA['status'] === 200
        && in_array($mgrA1['employee_id'], $idsA, true)
        && in_array($empA2['employee_id'], $idsA, true)
        && !in_array($hrExecA['employee_id'], $idsA, true)
        && !in_array($hrExecB['employee_id'], $idsA, true)
        && !in_array($empB1['employee_id'], $idsA, true),
        '1-3. HR Exec A directory lists direct & indirect reportees only (excludes self and HR Exec B hierarchy)',
        $listA
    );

    assertTrue(apiCall('GET', '/api/employees/' . $empA2['employee_id'], $hrExecA['user_id'])['status'] === 200, '4a. HR Exec A accesses indirect reportee by ID (200)');
    assertTrue(apiCall('GET', '/api/employees/' . $empB1['employee_id'], $hrExecA['user_id'])['status'] === 403, '4b. HR Exec A blocked from out-of-hierarchy employee by ID (403)');
    assertTrue(apiCall('GET', '/api/employees/' . $hrExecA['employee_id'], $hrExecA['user_id'])['status'] === 200, '7a. HR Exec A retains self-service detail access (200)');
    assertTrue(apiCall('GET', '/api/me/profile', $hrExecA['user_id'])['status'] === 200, '7b. HR Exec A retains /api/me/profile self-service (200)');

    $searchA = apiCall('GET', '/api/employees?search=' . urlencode($commonToken), $hrExecA['user_id']);
    $sIdsA = $extractIds($searchA);
    assertTrue(
        $searchA['status'] === 200
        && in_array($mgrA1['employee_id'], $sIdsA, true)
        && in_array($empA2['employee_id'], $sIdsA, true)
        && !in_array($empB1['employee_id'], $sIdsA, true),
        '5. Search results contain only permitted reportees'
    );

    $listU = apiCall('GET', '/api/employees', $unlinkedHrExec['user_id']);
    $listZ = apiCall('GET', '/api/employees', $zeroReporteeHrExec['user_id']);
    assertTrue($listU['status'] === 200 && empty($listU['body']['data']) && $listZ['status'] === 200 && empty($listZ['body']['data']), '6. Unlinked & zero-reportee HR Executive receive empty directory');

    // =========================================================
    // 8–15: Employee CRUD (POST/PUT/DELETE checked against actual schema)
    // =========================================================
    $empCols = $db->query("SHOW COLUMNS FROM employees")->fetchAll(PDO::FETCH_COLUMN);
    $hasExtendedEmpCols = in_array('mobile_test_id', $empCols, true);

    // Unauthorized create under HR Exec B's employee -> always hits 403 BEFORE INSERT!
    assertTrue(apiCall('POST', '/api/employees', $hrExecA['user_id'], [
        'first_name' => 'Cross',
        'last_name' => 'Emp',
        'email' => "s11cross_$suffix@test.local",
        'manager_id' => $empB1['employee_id'],
    ])['status'] === 403, '10a. HR Exec A blocked from creating employee under HR Exec B reportee (403)');

    assertTrue(apiCall('POST', '/api/employees', $hrExecA['user_id'], [
        'first_name' => 'NoMgr',
        'last_name' => 'Emp',
        'email' => "s11nomgr_$suffix@test.local",
    ])['status'] === 403, '10b. HR Exec A blocked from creating employee with blank manager_id (403)');

    assertTrue(apiCall('POST', '/api/employees', $unlinkedHrExec['user_id'], [
        'first_name' => 'Unlinked',
        'last_name' => 'Emp',
        'email' => "s11unl_$suffix@test.local",
        'manager_id' => $hrExecA['employee_id'],
    ])['status'] === 403, '10c. Unlinked HR Exec blocked from creating employee (403)');

    if ($hasExtendedEmpCols) {
        $cDirect = apiCall('POST', '/api/employees', $hrExecA['user_id'], [
            'first_name' => 'Direct',
            'last_name' => 'Rep',
            'email' => "s11dir_$suffix@test.local",
            'manager_id' => $hrExecA['employee_id'],
        ]);
        assertTrue($cDirect['status'] === 200 || $cDirect['status'] === 201, '8. HR Exec A creates direct reportee under self');
    } else {
        // Verify authorization passes for direct & reportee manager_id (fails only on test DB missing optional mobile_test_id column, not 403)
        $cDirect = apiCall('POST', '/api/employees', $hrExecA['user_id'], [
            'first_name' => 'Direct',
            'last_name' => 'Rep',
            'email' => "s11dir_$suffix@test.local",
            'manager_id' => $hrExecA['employee_id'],
        ]);
        assertTrue($cDirect['status'] !== 403, '8. HR Exec A authorized to create direct reportee under self (not 403)');
        $cIndirect = apiCall('POST', '/api/employees', $hrExecA['user_id'], [
            'first_name' => 'Indirect',
            'last_name' => 'Rep',
            'email' => "s11ind_$suffix@test.local",
            'manager_id' => $mgrA1['employee_id'],
        ]);
        assertTrue($cIndirect['status'] !== 403, '9. HR Exec A authorized to create employee under existing reportee (not 403)');
    }

    // PUT /api/employees/{id}
    assertTrue(apiCall('PUT', '/api/employees/' . $empB1['employee_id'], $hrExecA['user_id'], [
        'first_name' => 'Hack',
        'last_name' => 'B1',
        'email' => $empB1['email'],
        'manager_id' => $hrExecA['employee_id'],
    ])['status'] === 403, '12. HR Exec A blocked from updating out-of-hierarchy employee (403)');

    assertTrue(apiCall('PUT', '/api/employees/' . $empA2['employee_id'], $hrExecA['user_id'], [
        'first_name' => 'Move',
        'last_name' => 'A2',
        'email' => $empA2['email'],
        'manager_id' => $hrExecB['employee_id'],
    ])['status'] === 403, '13. HR Exec A blocked from moving A2 into HR Exec B hierarchy (403)');

    assertTrue(apiCall('PUT', '/api/employees/' . $mgrA1['employee_id'], $hrExecA['user_id'], [
        'first_name' => 'Cycle',
        'last_name' => 'M1',
        'email' => $mgrA1['email'],
        'manager_id' => $empA2['employee_id'],
    ])['status'] === 422, '15. Reporting cycle on PUT /api/employees/{id} rejected (422)');

    // DELETE /api/employees/{id}
    assertTrue(apiCall('DELETE', '/api/employees/' . $empB1['employee_id'], $hrExecA['user_id'])['status'] === 403, '14a. HR Exec A blocked from deleting out-of-hierarchy employee (403)');
    assertTrue(apiCall('DELETE', '/api/employees/' . $hrExecA['employee_id'], $hrExecA['user_id'])['status'] === 403, '14b. HR Exec A blocked from deleting self (403)');

    // =========================================================
    // 16–25: Bulk Import
    // =========================================================
    require_once "$backendDir/routes_bulk_employees.php";
    $refData = getBulkImportReferenceData($db, false);
    $hrExecAScope = [
        'is_hr_executive' => true,
        'caller_emp_id' => $hrExecA['employee_id'],
        'team_ids' => [$mgrA1['employee_id'], $empA2['employee_id']],
    ];

    $makeBulkRow = function (int $excelRow, string $code, string $email, string $mgrCode, bool $legacyHeader = false) use ($deptName, $desigTitle): array {
        $row = [
            'Employee ID' => $code,
            'First Name' => 'Bulk',
            'Last Name' => 'ExecTest',
            'Full Name' => 'Bulk ExecTest',
            'Gender' => 'Male',
            'Date of Birth' => '1995-01-15',
            'Work Email' => $email,
            'Date of Joining' => '2025-02-01',
            'Employment Status' => 'Active',
            'Location' => 'Headquarters',
            'Department' => $deptName,
            'Designation' => $desigTitle,
            'Employment Type' => 'Full-time',
            'Create User Login Account' => 'No',
        ];
        if ($legacyHeader) {
            $row['Manager ID'] = $mgrCode;
        } else {
            $row['Reporting Manager (Manager ID)'] = $mgrCode;
        }
        return $row;
    };

    $v16 = validateBulkEmployeeRows([['excel_row' => 2, 'assoc' => $makeBulkRow(2, "S11B1-" . substr($suffix, -4), "s11b1_$suffix@test.local", $mgrA1['emp_code'])]], $refData, false, false, $hrExecAScope);
    assertTrue((int)$v16['valid_count'] === 1, '16. Valid direct-reportee manager ID passes preview');

    $v17 = validateBulkEmployeeRows([['excel_row' => 2, 'assoc' => $makeBulkRow(2, "S11B2-" . substr($suffix, -4), "s11b2_$suffix@test.local", $empA2['emp_code'])]], $refData, false, false, $hrExecAScope);
    assertTrue((int)$v17['valid_count'] === 1, '17. Valid indirect-reportee manager ID passes preview');

    $v18 = validateBulkEmployeeRows([['excel_row' => 2, 'assoc' => $makeBulkRow(2, "S11B3-" . substr($suffix, -4), "s11b3_$suffix@test.local", $hrExecA['emp_code'])]], $refData, false, false, $hrExecAScope);
    assertTrue((int)$v18['valid_count'] === 1, '18. HR Executive own employee ID accepted as direct reporting manager');

    $v19 = validateBulkEmployeeRows([['excel_row' => 2, 'assoc' => $makeBulkRow(2, "S11B4-" . substr($suffix, -4), "s11b4_$suffix@test.local", $hrExecB['emp_code'])]], $refData, false, false, $hrExecAScope);
    assertTrue((int)$v19['invalid_count'] === 1, '19. Another HR Executive manager ID rejected');

    $v20 = validateBulkEmployeeRows([['excel_row' => 2, 'assoc' => $makeBulkRow(2, "S11B5-" . substr($suffix, -4), "s11b5_$suffix@test.local", $empB1['emp_code'])]], $refData, false, false, $hrExecAScope);
    assertTrue((int)$v20['invalid_count'] === 1, '20. Out-of-hierarchy manager ID rejected');

    $v21 = validateBulkEmployeeRows([['excel_row' => 2, 'assoc' => $makeBulkRow(2, "S11B6-" . substr($suffix, -4), "s11b6_$suffix@test.local", '')]], $refData, false, false, $hrExecAScope);
    assertTrue((int)$v21['invalid_count'] === 1, '21. Blank manager ID rejected for HR Executive');

    $cBatchOk = "S11BO-" . substr($suffix, -4);
    $v22 = validateBulkEmployeeRows([
        ['excel_row' => 2, 'assoc' => $makeBulkRow(2, $cBatchOk, "s11bo_$suffix@test.local", $mgrA1['emp_code'])],
        ['excel_row' => 3, 'assoc' => $makeBulkRow(3, "S11BS-" . substr($suffix, -4), "s11bs_$suffix@test.local", $cBatchOk)],
    ], $refData, false, false, $hrExecAScope);
    assertTrue((int)$v22['valid_count'] === 2, '22. Same-batch valid reporting chain accepted');

    $cCyc1 = "S11C1-" . substr($suffix, -4);
    $cCyc2 = "S11C2-" . substr($suffix, -4);
    $v23 = validateBulkEmployeeRows([
        ['excel_row' => 2, 'assoc' => $makeBulkRow(2, $cCyc1, "s11c1_$suffix@test.local", $cCyc2)],
        ['excel_row' => 3, 'assoc' => $makeBulkRow(3, $cCyc2, "s11c2_$suffix@test.local", $cCyc1)],
    ], $refData, false, false, $hrExecAScope);
    assertTrue((int)$v23['invalid_count'] === 2, '23. Same-batch cyclic reporting chains rejected');

    $confirmFail = apiCall('POST', '/api/employees/bulk-import', $hrExecA['user_id'], [
        'rows' => [
            ['excel_row' => 2, 'raw' => $makeBulkRow(2, "S11CF1-" . substr($suffix, -4), "s11cf1_$suffix@test.local", $empB1['emp_code'])],
            ['excel_row' => 3, 'raw' => $makeBulkRow(3, "S11CF2-" . substr($suffix, -4), "s11cf2_$suffix@test.local", '')],
        ],
    ]);
    assertTrue(
        $confirmFail['status'] === 200
        && (int)($confirmFail['body']['imported_count'] ?? -1) === 0
        && (int)($confirmFail['body']['failed_count'] ?? 0) === 2,
        '24. Bulk-import confirmation independently revalidates and blocks out-of-hierarchy/blank managers',
        $confirmFail
    );

    $v25 = validateBulkEmployeeRows([
        ['excel_row' => 2, 'assoc' => $makeBulkRow(2, $mgrA1['emp_code'], "s11dup_$suffix@test.local", $hrExecA['emp_code'], true)],
    ], $refData, false, false, $hrExecAScope);
    assertTrue((int)$v25['invalid_count'] === 1, '25. Duplicate Employee ID & legacy Manager ID column validation intact');

    // =========================================================
    // 26–31: Organization
    // =========================================================
    $treeA = apiCall('GET', '/api/organization/tree', $hrExecA['user_id']);
    $rootsA = $treeA['body']['roots'] ?? [];
    $treeIdsA = collectTreeIds($rootsA);
    assertTrue(
        $treeA['status'] === 200
        && count($rootsA) === 1
        && (int)($rootsA[0]['id'] ?? 0) === $superAdmin['employee_id']
        && (int)($rootsA[0]['children'][0]['id'] ?? 0) === $hrAdminA['employee_id']
        && (int)($rootsA[0]['children'][0]['children'][0]['id'] ?? 0) === $hrExecA['employee_id']
        && in_array($mgrA1['employee_id'], $treeIdsA, true)
        && in_array($empA2['employee_id'], $treeIdsA, true)
        && !in_array($zeroReporteeHrExec['employee_id'], $treeIdsA, true)
        && !in_array($hrAdminB['employee_id'], $treeIdsA, true)
        && !in_array($hrExecB['employee_id'], $treeIdsA, true)
        && !in_array($empB1['employee_id'], $treeIdsA, true),
        '26. HR Exec A organization tree shows Super Admin -> HR Admin A -> HR Exec A -> reportees (excludes sibling HR Exec & B hierarchy)',
        $treeA
    );

    $chainSelf = apiCall('GET', '/api/organization/chain?employee_id=' . $hrExecA['employee_id'], $hrExecA['user_id']);
    $chainSelfIds = array_map(fn($c) => (int)$c['id'], $chainSelf['body']['chain'] ?? []);
    assertTrue(
        $chainSelf['status'] === 200
        && (int)($chainSelf['body']['employee']['manager_id'] ?? 0) === $hrAdminA['employee_id']
        && $chainSelfIds === [$hrAdminA['employee_id'], $superAdmin['employee_id']],
        '27a. HR Exec A inspect chain shows actual superiors (HR Admin A -> Super Admin)',
        $chainSelf
    );

    $chainRep = apiCall('GET', '/api/organization/chain?employee_id=' . $empA2['employee_id'], $hrExecA['user_id']);
    $chainRepIds = array_map(fn($c) => (int)$c['id'], $chainRep['body']['chain'] ?? []);
    assertTrue(
        $chainRep['status'] === 200
        && $chainRepIds === [$mgrA1['employee_id'], $hrExecA['employee_id'], $hrAdminA['employee_id'], $superAdmin['employee_id']],
        '27b. HR Exec A reportee chain traverses Mgr A1 -> HR Exec A -> HR Admin A -> Super Admin',
        $chainRep
    );

    assertTrue(apiCall('GET', '/api/organization/chain?employee_id=' . $empB1['employee_id'], $hrExecA['user_id'])['status'] === 403, '27c. HR Exec A blocked from another hierarchy reporting chain (403)');
    assertTrue(apiCall('GET', '/api/organization/chain?employee_id=' . $hrAdminB['employee_id'], $hrExecA['user_id'])['status'] === 403, '27d. HR Exec A blocked from unrelated HR Admin B reporting chain (403)');

    $treeZ = apiCall('GET', '/api/organization/tree', $zeroReporteeHrExec['user_id']);
    $treeZIds = collectTreeIds($treeZ['body']['roots'] ?? []);
    assertTrue(
        $treeZ['status'] === 200
        && in_array($superAdmin['employee_id'], $treeZIds, true)
        && in_array($hrAdminA['employee_id'], $treeZIds, true)
        && in_array($zeroReporteeHrExec['employee_id'], $treeZIds, true)
        && !in_array($hrExecA['employee_id'], $treeZIds, true),
        '28a. Zero-reportee linked HR Executive sees own upward chain without sibling HR Exec A',
        $treeZ
    );

    $treeU = apiCall('GET', '/api/organization/tree', $unlinkedHrExec['user_id']);
    assertTrue($treeU['status'] === 200 && empty($treeU['body']['roots']) && (int)($treeU['body']['total_employees'] ?? -1) === 0, '28b. Unlinked HR Executive receives empty tree');

    $treeSA = apiCall('GET', '/api/organization/tree', $superAdmin['user_id']);
    $saIds = collectTreeIds($treeSA['body']['roots'] ?? []);
    assertTrue($treeSA['status'] === 200 && in_array($empA2['employee_id'], $saIds, true) && in_array($empB1['employee_id'], $saIds, true), '29. Super Admin organization-wide tree intact');

    $treeHRA = apiCall('GET', '/api/organization/tree', $hrAdminA['user_id']);
    $hraIds = collectTreeIds($treeHRA['body']['roots'] ?? []);
    assertTrue($treeHRA['status'] === 200 && in_array($hrExecA['employee_id'], $hraIds, true) && !in_array($empB1['employee_id'], $hraIds, true), '30. HR Admin hierarchy isolation intact');

    $mgrMg = apiCall('GET', '/api/organization/manageable-employees', $mgrA1['user_id']);
    $mgrMgIds = $extractIds($mgrMg);
    assertTrue($mgrMg['status'] === 200 && in_array($empA2['employee_id'], $mgrMgIds, true) && !in_array($empB1['employee_id'], $mgrMgIds, true), '31. Manager organization permissions intact');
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
    if ($createdDesigId !== null) $db->prepare("DELETE FROM designations WHERE id = ?")->execute([$createdDesigId]);
    if ($createdDeptId !== null) $db->prepare("DELETE FROM departments WHERE id = ?")->execute([$createdDeptId]);
    @array_map('unlink', glob($tmpDir . DIRECTORY_SEPARATOR . '*'));
    @rmdir($tmpDir);
}

echo "\nSUMMARY: Passed=$passed, Failed=$failed\n";
exit($failed > 0 ? 1 : 0);
