<?php
declare(strict_types=1);

/**
 * PayrollHrAdminIsolationTest.php
 *
 * Stage 7: Payroll - HR Admin Hierarchy Isolation Test Suite.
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
        $extra = $debugRes !== null ? ' | status=' . ($debugRes['status'] ?? '?') . ' body=' . substr(json_encode($debugRes['body'] ?? null), 0, 220) : '';
        echo "FAIL [$label]$extra\n";
    }
}

$port = 18110;
$tmpDir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'hrms_pay_stage7_' . uniqid();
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
$createdStructureIds = [];
$createdPayrollIds = [];
$createdPayslipIds = [];
$createdRuleIds = [];
$createdDeptId = null;
$createdDesigId = null;

try {
    $suffix = (string)time() . '_' . rand(100, 999);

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
        $db->prepare("INSERT INTO departments (name, description, created_at, updated_at) VALUES (?, 'Stage 7 test dept', NOW(), NOW())")
            ->execute(["Stage7 Dept $suffix"]);
        $deptId = (int)$db->lastInsertId();
        $createdDeptId = $deptId;
    }
    $desigId = (int)$db->query("SELECT id FROM designations LIMIT 1")->fetchColumn();
    if ($desigId <= 0) {
        $db->prepare("INSERT INTO designations (title, description, created_at, updated_at) VALUES (?, 'Stage 7 test desig', NOW(), NOW())")
            ->execute(["Stage7 Desig $suffix"]);
        $desigId = (int)$db->lastInsertId();
        $createdDesigId = $desigId;
    }

    $createUserAndEmp = function (string $tag, string $roleName, ?int $managerEmpId = null, bool $withEmployee = true) use ($db, $roleIds, $deptId, $desigId, $suffix, &$createdUserIds, &$createdEmpIds): array {
        $email = "s7_{$tag}_{$suffix}@test.local";
        $hash = password_hash('Test@123', PASSWORD_BCRYPT);
        $db->prepare("INSERT INTO users (name, email, password, created_at, updated_at) VALUES (?, ?, ?, NOW(), NOW())")
            ->execute(["Stage7 $tag", $email, $hash]);
        $uid = (int)$db->lastInsertId();
        $createdUserIds[] = $uid;

        $db->prepare("INSERT INTO model_has_roles (role_id, model_type, model_id) VALUES (?, 'App\\\\Models\\\\User', ?)")
            ->execute([$roleIds[$roleName], $uid]);

        $empId = null;
        if ($withEmployee) {
            $empCode = "S7-{$tag}-" . substr($suffix, -5);
            $db->prepare("INSERT INTO employees (employee_code, first_name, last_name, email, department_id, designation_id, manager_id, employment_status, date_of_joining, user_id, created_at, updated_at) VALUES (?, ?, 'User', ?, ?, ?, ?, 'Active', '2025-01-01', ?, NOW(), NOW())")
                ->execute([$empCode, "S7_$tag", $email, $deptId, $desigId, $managerEmpId, $uid]);
            $empId = (int)$db->lastInsertId();
            $createdEmpIds[] = $empId;
        }
        return ['user_id' => $uid, 'employee_id' => $empId, 'emp_code' => $withEmployee ? "S7-{$tag}-" . substr($suffix, -5) : null];
    };

    $superAdmin = $createUserAndEmp('sa', 'Super Admin', null, true);
    $payrollAdmin = $createUserAndEmp('pay', 'Finance/Payroll Admin', null, true);
    $hrAdminA = $createUserAndEmp('hra', 'HR Admin', null, true);
    $empA1 = $createUserAndEmp('a1', 'Manager', $hrAdminA['employee_id'], true);       // direct reportee
    $empA2 = $createUserAndEmp('a2', 'Employee', $empA1['employee_id'], true);        // indirect reportee
    $hrAdminB = $createUserAndEmp('hrb', 'HR Admin', null, true);
    $empB1 = $createUserAndEmp('b1', 'Employee', $hrAdminB['employee_id'], true);     // other HR Admin hierarchy
    $unlinkedHrAdmin = $createUserAndEmp('uhra', 'HR Admin', null, false);
    $hrExec = $createUserAndEmp('hre', 'HR Executive', $hrAdminA['employee_id'], true);

    $testMonth = 11;
    $testYear = 2029; // isolated future period so existing test DB rows do not pollute report sums

    $makeStructPayload = function (int $empId, float $basic = 50000): array {
        return [
            'employee_id' => $empId,
            'effective_from' => '2025-01-01',
            'status' => 'Active',
            'components' => [
                ['name' => 'Basic Salary', 'type' => 'Earning', 'amount' => $basic],
                ['name' => 'PF', 'type' => 'Deduction', 'amount' => 5000],
            ],
        ];
    };

    // 1. Salary Structures: create & isolation
    $ssA1 = apiCall('POST', '/api/salary-structures', $hrAdminA['user_id'], $makeStructPayload($empA1['employee_id'], 60000));
    assertTrue($ssA1['status'] === 200 && !empty($ssA1['body']['id']), 'HR Admin A creates structure for direct Emp A1 (200)', $ssA1);
    $ssA1Id = (int)($ssA1['body']['id'] ?? 0);
    if ($ssA1Id > 0) $createdStructureIds[] = $ssA1Id;

    $ssA2 = apiCall('POST', '/api/salary-structures', $hrAdminA['user_id'], $makeStructPayload($empA2['employee_id'], 40000));
    assertTrue($ssA2['status'] === 200 && !empty($ssA2['body']['id']), 'HR Admin A creates structure for indirect Emp A2 (200)', $ssA2);
    $ssA2Id = (int)($ssA2['body']['id'] ?? 0);
    if ($ssA2Id > 0) $createdStructureIds[] = $ssA2Id;

    $ssB1Fail = apiCall('POST', '/api/salary-structures', $hrAdminA['user_id'], $makeStructPayload($empB1['employee_id'], 30000));
    assertTrue($ssB1Fail['status'] === 403, 'HR Admin A blocked from creating structure for Emp B1 (403)', $ssB1Fail);

    $ssSelfFail = apiCall('POST', '/api/salary-structures', $hrAdminA['user_id'], $makeStructPayload($hrAdminA['employee_id'], 80000));
    assertTrue($ssSelfFail['status'] === 403, 'HR Admin A blocked from creating own structure (403)', $ssSelfFail);

    $ssB1 = apiCall('POST', '/api/salary-structures', $hrAdminB['user_id'], $makeStructPayload($empB1['employee_id'], 30000));
    assertTrue($ssB1['status'] === 200 && !empty($ssB1['body']['id']), 'HR Admin B creates structure for Emp B1 (200)', $ssB1);
    $ssB1Id = (int)($ssB1['body']['id'] ?? 0);
    if ($ssB1Id > 0) $createdStructureIds[] = $ssB1Id;

    // Super Admin creates structure for HR Admin A (so HR Admin A can have own payroll/payslip tested)
    $ssHRA = apiCall('POST', '/api/salary-structures', $superAdmin['user_id'], $makeStructPayload($hrAdminA['employee_id'], 90000));
    assertTrue($ssHRA['status'] === 200 && !empty($ssHRA['body']['id']), 'Super Admin creates structure for HR Admin A (200)', $ssHRA);
    $ssHRAId = (int)($ssHRA['body']['id'] ?? 0);
    if ($ssHRAId > 0) $createdStructureIds[] = $ssHRAId;

    assertTrue(apiCall('POST', '/api/salary-structures', $empA2['user_id'], $makeStructPayload($empA2['employee_id'], 40000))['status'] === 403, 'Employee blocked from creating salary structure (403)');
    assertTrue(apiCall('POST', '/api/salary-structures', $unlinkedHrAdmin['user_id'], $makeStructPayload($empA1['employee_id'], 40000))['status'] === 403, 'Unlinked HR Admin blocked from creating salary structure (403)');

    // GET /api/salary-structures list & IDOR
    $listSS_A = apiCall('GET', '/api/salary-structures', $hrAdminA['user_id']);
    $idsSS_A = array_map(fn($r) => (int)$r['id'], is_array($listSS_A['body']) ? $listSS_A['body'] : []);
    assertTrue($listSS_A['status'] === 200 && in_array($ssA1Id, $idsSS_A, true) && in_array($ssA2Id, $idsSS_A, true) && !in_array($ssB1Id, $idsSS_A, true) && !in_array($ssHRAId, $idsSS_A, true), 'HR Admin A salary structures list scoped to reportees only', $listSS_A);

    $listSS_Unlinked = apiCall('GET', '/api/salary-structures', $unlinkedHrAdmin['user_id']);
    assertTrue($listSS_Unlinked['status'] === 200 && empty($listSS_Unlinked['body']), 'Unlinked HR Admin gets empty salary structures list');

    $listSS_Pay = apiCall('GET', '/api/salary-structures', $payrollAdmin['user_id']);
    $idsSS_Pay = array_map(fn($r) => (int)$r['id'], is_array($listSS_Pay['body']) ? $listSS_Pay['body'] : []);
    assertTrue($listSS_Pay['status'] === 200 && in_array($ssA1Id, $idsSS_Pay, true) && in_array($ssB1Id, $idsSS_Pay, true), 'Finance/Payroll Admin sees all salary structures');

    assertTrue(apiCall('GET', "/api/salary-structures/$ssB1Id", $hrAdminA['user_id'])['status'] === 403, 'HR Admin A blocked from GET Emp B1 structure (403)');
    assertTrue(apiCall('PUT', "/api/salary-structures/$ssB1Id", $hrAdminA['user_id'], $makeStructPayload($empB1['employee_id'], 35000))['status'] === 403, 'HR Admin A blocked from PUT Emp B1 structure (403)');
    assertTrue(apiCall('DELETE', "/api/salary-structures/$ssB1Id", $hrAdminA['user_id'])['status'] === 403, 'HR Admin A blocked from DELETE Emp B1 structure (403)');
    assertTrue(apiCall('GET', "/api/salary-structures/$ssHRAId", $hrAdminA['user_id'])['status'] === 403, 'HR Admin A blocked from GET own structure (403)');

    // 2. Payroll Generation & Approval
    assertTrue(apiCall('POST', '/api/payrolls', $hrAdminA['user_id'], ['employee_id' => $empA1['employee_id'], 'month' => $testMonth, 'year' => $testYear])['status'] === 200, 'HR Admin A generates payroll for Emp A1 (200)');
    assertTrue(apiCall('POST', '/api/payrolls', $hrAdminA['user_id'], ['employee_id' => $empA2['employee_id'], 'month' => $testMonth, 'year' => $testYear])['status'] === 200, 'HR Admin A generates payroll for Emp A2 (200)');
    assertTrue(apiCall('POST', '/api/payrolls', $hrAdminA['user_id'], ['employee_id' => $empB1['employee_id'], 'month' => $testMonth, 'year' => $testYear])['status'] === 403, 'HR Admin A blocked from generating payroll for Emp B1 (403)');
    assertTrue(apiCall('POST', '/api/payrolls', $hrAdminA['user_id'], ['employee_id' => $hrAdminA['employee_id'], 'month' => $testMonth, 'year' => $testYear])['status'] === 403, 'HR Admin A blocked from generating own payroll (403)');
    assertTrue(apiCall('POST', '/api/payrolls', $hrAdminB['user_id'], ['employee_id' => $empB1['employee_id'], 'month' => $testMonth, 'year' => $testYear])['status'] === 200, 'HR Admin B generates payroll for Emp B1 (200)');
    assertTrue(apiCall('POST', '/api/payrolls', $payrollAdmin['user_id'], ['employee_id' => $hrAdminA['employee_id'], 'month' => $testMonth, 'year' => $testYear])['status'] === 200, 'Finance/Payroll Admin generates payroll for HR Admin A (200)');

    $findPayrollId = function (int $empId) use ($db, $testMonth, $testYear, &$createdPayrollIds): int {
        $st = $db->prepare("SELECT id FROM payrolls WHERE employee_id = ? AND month = ? AND year = ? LIMIT 1");
        $st->execute([$empId, $testMonth, $testYear]);
        $pid = (int)$st->fetchColumn();
        if ($pid > 0 && !in_array($pid, $createdPayrollIds, true)) $createdPayrollIds[] = $pid;
        return $pid;
    };
    $payA1Id = $findPayrollId($empA1['employee_id']);
    $payA2Id = $findPayrollId($empA2['employee_id']);
    $payB1Id = $findPayrollId($empB1['employee_id']);
    $payHRAId = $findPayrollId($hrAdminA['employee_id']);

    // GET /api/payrolls list & IDOR
    $listP_A = apiCall('GET', '/api/payrolls', $hrAdminA['user_id']);
    $idsP_A = array_map(fn($r) => (int)$r['id'], is_array($listP_A['body']) ? $listP_A['body'] : []);
    assertTrue($listP_A['status'] === 200 && in_array($payA1Id, $idsP_A, true) && in_array($payA2Id, $idsP_A, true) && !in_array($payB1Id, $idsP_A, true) && !in_array($payHRAId, $idsP_A, true), 'HR Admin A payroll list scoped to reportees only');

    $listP_Unlinked = apiCall('GET', '/api/payrolls', $unlinkedHrAdmin['user_id']);
    assertTrue($listP_Unlinked['status'] === 200 && empty($listP_Unlinked['body']), 'Unlinked HR Admin gets empty payroll list');

    assertTrue(apiCall('GET', '/api/payrolls', $empA2['user_id'])['status'] === 403, 'Employee blocked from GET /api/payrolls (403)');
    assertTrue(apiCall('GET', "/api/payrolls/$payB1Id", $hrAdminA['user_id'])['status'] === 403, 'HR Admin A blocked from GET Emp B1 payroll (403)');
    assertTrue(apiCall('GET', "/api/payrolls/$payHRAId", $hrAdminA['user_id'])['status'] === 403, 'HR Admin A blocked from GET own payroll detail (403)');

    // Approve payrolls
    assertTrue(apiCall('POST', "/api/payrolls/$payB1Id/approve", $hrAdminA['user_id'])['status'] === 403, 'HR Admin A blocked from approving Emp B1 payroll (403)');
    assertTrue(apiCall('POST', "/api/payrolls/$payHRAId/approve", $hrAdminA['user_id'])['status'] === 403, 'HR Admin A blocked from approving own payroll (403)');
    assertTrue(apiCall('POST', "/api/payrolls/$payA1Id/approve", $hrAdminA['user_id'])['status'] === 200, 'HR Admin A approves direct Emp A1 payroll (200)');
    assertTrue(apiCall('POST', "/api/payrolls/$payA2Id/approve", $hrAdminA['user_id'])['status'] === 200, 'HR Admin A approves indirect Emp A2 payroll (200)');
    assertTrue(apiCall('POST', "/api/payrolls/$payB1Id/approve", $hrAdminB['user_id'])['status'] === 200, 'HR Admin B approves Emp B1 payroll (200)');
    assertTrue(apiCall('POST', "/api/payrolls/$payHRAId/approve", $superAdmin['user_id'])['status'] === 200, 'Super Admin approves HR Admin A payroll (200)');

    // 3. Payslips generation & viewing
    assertTrue(apiCall('POST', "/api/payrolls/$payB1Id/payslips", $hrAdminA['user_id'])['status'] === 403, 'HR Admin A blocked from generating Emp B1 payslip (403)');
    assertTrue(apiCall('POST', "/api/payrolls/$payHRAId/payslips", $hrAdminA['user_id'])['status'] === 403, 'HR Admin A blocked from generating own payslip (403)');
    assertTrue(apiCall('POST', "/api/payrolls/$payA1Id/payslips", $hrAdminA['user_id'])['status'] === 200, 'HR Admin A generates Emp A1 payslip (200)');
    assertTrue(apiCall('POST', "/api/payrolls/$payA2Id/payslips", $hrAdminA['user_id'])['status'] === 200, 'HR Admin A generates Emp A2 payslip (200)');
    assertTrue(apiCall('POST', "/api/payrolls/$payB1Id/payslips", $hrAdminB['user_id'])['status'] === 200, 'HR Admin B generates Emp B1 payslip (200)');
    assertTrue(apiCall('POST', "/api/payrolls/$payHRAId/payslips", $payrollAdmin['user_id'])['status'] === 200, 'Finance/Payroll Admin generates HR Admin A payslip (200)');

    $findPayslipId = function (int $payrollId) use ($db, &$createdPayslipIds): int {
        $st = $db->prepare("SELECT id FROM payslips WHERE payroll_id = ? LIMIT 1");
        $st->execute([$payrollId]);
        $psId = (int)$st->fetchColumn();
        if ($psId > 0 && !in_array($psId, $createdPayslipIds, true)) $createdPayslipIds[] = $psId;
        return $psId;
    };
    $psA1Id = $findPayslipId($payA1Id);
    $psA2Id = $findPayslipId($payA2Id);
    $psB1Id = $findPayslipId($payB1Id);
    $psHRAId = $findPayslipId($payHRAId);

    assertTrue(apiCall('GET', "/api/payslips/$psA2Id", $hrAdminA['user_id'])['status'] === 200, 'HR Admin A views reportee Emp A2 payslip (200)');
    assertTrue(apiCall('GET', "/api/payslips/$psHRAId", $hrAdminA['user_id'])['status'] === 200, 'HR Admin A views own payslip (200)');
    assertTrue(apiCall('GET', "/api/payslips/$psB1Id", $hrAdminA['user_id'])['status'] === 403, 'HR Admin A blocked from Emp B1 payslip (403)');
    assertTrue(apiCall('GET', "/api/payslips/$psA2Id", $empA2['user_id'])['status'] === 200, 'Employee A2 views own payslip (200)');
    assertTrue(apiCall('GET', "/api/payslips/$psA1Id", $empA2['user_id'])['status'] === 403, 'Employee A2 blocked from Emp A1 payslip (403)');
    assertTrue(apiCall('GET', "/api/payslips/$psB1Id", $empA1['user_id'])['status'] === 403, 'Manager A1 blocked from Emp B1 payslip (403)');
    assertTrue(apiCall('GET', "/api/payslips/$psB1Id", $hrExec['user_id'])['status'] === 403, 'HR Executive blocked from Emp B1 payslip (403)');
    assertTrue(apiCall('GET', "/api/payslips/$psB1Id", $superAdmin['user_id'])['status'] === 200, 'Super Admin views any payslip (200)');

    // 4. Payroll Reports (all 4 endpoints)
    $repSumA = apiCall('GET', "/api/reports/payroll/summary?month=$testMonth&year=$testYear", $hrAdminA['user_id']);
    assertTrue($repSumA['status'] === 200 && (int)($repSumA['body']['total_employees_processed'] ?? -1) === 2, 'HR Admin A summary report counts only 2 reportees', $repSumA);

    $repSumB = apiCall('GET', "/api/reports/payroll/summary?month=$testMonth&year=$testYear", $hrAdminB['user_id']);
    assertTrue($repSumB['status'] === 200 && (int)($repSumB['body']['total_employees_processed'] ?? -1) === 1, 'HR Admin B summary report counts only 1 reportee', $repSumB);

    $repSumU = apiCall('GET', "/api/reports/payroll/summary?month=$testMonth&year=$testYear", $unlinkedHrAdmin['user_id']);
    assertTrue($repSumU['status'] === 200 && (int)($repSumU['body']['total_employees_processed'] ?? -1) === 0, 'Unlinked HR Admin summary report returns 0', $repSumU);

    $repSumPay = apiCall('GET', "/api/reports/payroll/summary?month=$testMonth&year=$testYear", $payrollAdmin['user_id']);
    assertTrue($repSumPay['status'] === 200 && (int)($repSumPay['body']['total_employees_processed'] ?? -1) >= 4, 'Finance/Payroll Admin summary report sees org-wide total (>=4)', $repSumPay);

    $repDeptA = apiCall('GET', "/api/reports/payroll/department?month=$testMonth&year=$testYear", $hrAdminA['user_id']);
    $deptCountA = array_sum(array_map(fn($r) => (int)($r['employee_count'] ?? 0), is_array($repDeptA['body']) ? $repDeptA['body'] : []));
    assertTrue($repDeptA['status'] === 200 && $deptCountA === 2, 'HR Admin A department report sums only 2 reportees', $repDeptA);

    $repDedA = apiCall('GET', "/api/reports/payroll/deductions?month=$testMonth&year=$testYear", $hrAdminA['user_id']);
    assertTrue($repDedA['status'] === 200 && abs((float)($repDedA['body']['PF_total'] ?? 0) - 10000.0) < 0.01 && (float)($repDedA['body']['Professional_Tax_total'] ?? -1) === 0.0 && (float)($repDedA['body']['LOP_total'] ?? -1) === 0.0, 'HR Admin A deductions report sums actual reportee PF=10000 without mocked PT/ESI/TDS', $repDedA);

    $repDedU = apiCall('GET', "/api/reports/payroll/deductions?month=$testMonth&year=$testYear", $unlinkedHrAdmin['user_id']);
    assertTrue($repDedU['status'] === 200 && (float)($repDedU['body']['Professional_Tax_total'] ?? -1) === 0.0, 'Unlinked HR Admin deductions report returns 0s', $repDedU);

    $repEmpA = apiCall('GET', "/api/reports/payroll/employee?month=$testMonth&year=$testYear", $hrAdminA['user_id']);
    $repCodesA = array_map(fn($r) => $r['employee_id'] ?? '', is_array($repEmpA['body']) ? $repEmpA['body'] : []);
    assertTrue($repEmpA['status'] === 200 && in_array($empA1['emp_code'], $repCodesA, true) && in_array($empA2['emp_code'], $repCodesA, true) && !in_array($empB1['emp_code'], $repCodesA, true), 'HR Admin A employee report includes only reportees', $repEmpA);

    assertTrue(apiCall('GET', "/api/reports/payroll/summary?month=$testMonth&year=$testYear", $empA2['user_id'])['status'] === 403, 'Employee blocked from payroll summary report (403)');
    assertTrue(apiCall('GET', "/api/reports/payroll/employee?month=$testMonth&year=$testYear", $hrExec['user_id'])['status'] === 403, 'HR Executive blocked from employee payroll report (403)');

    // 5. Statutory Rules RBAC
    assertTrue(apiCall('GET', '/api/payroll/statutory-rules', $hrAdminA['user_id'])['status'] === 403, 'HR Admin blocked from statutory rules (403)');
    assertTrue(apiCall('GET', '/api/payroll/statutory-rules', $empA2['user_id'])['status'] === 403, 'Employee blocked from statutory rules (403)');
    assertTrue(apiCall('GET', '/api/payroll/statutory-rules', $payrollAdmin['user_id'])['status'] === 200, 'Finance/Payroll Admin accesses statutory rules (200)');
    assertTrue(apiCall('GET', '/api/payroll/statutory-rules', $superAdmin['user_id'])['status'] === 200, 'Super Admin accesses statutory rules (200)');

    // 6. Salary Structures: Employee Metadata, Percentage Calculation, Validation & Historical Payslip Snapshot
    // 6a. GET /api/employees returns date_of_joining, employee_code, department, designation, manager and supports search
    $empListAll = apiCall('GET', '/api/employees', $payrollAdmin['user_id']);
    $empA2Row = null;
    foreach (($empListAll['body']['data'] ?? []) as $er) {
        if ((int)($er['id'] ?? 0) === $empA2['employee_id']) {
            $empA2Row = $er;
            break;
        }
    }
    $empSearchByCode = apiCall('GET', '/api/employees?search=' . urlencode($empA2['emp_code']), $payrollAdmin['user_id']);
    $empSearchByName = apiCall('GET', '/api/employees?search=' . urlencode('S7_a2'), $hrAdminA['user_id']);
    assertTrue(
        $empListAll['status'] === 200
        && $empA2Row !== null
        && !empty($empA2Row['date_of_joining'])
        && ($empA2Row['employee_code'] ?? '') === $empA2['emp_code']
        && !empty($empA2Row['department']['name'])
        && !empty($empA2Row['designation']['title'])
        && (int)($empA2Row['manager']['id'] ?? 0) === $empA1['employee_id']
        && ($empA2Row['manager']['employee_code'] ?? '') === $empA1['emp_code']
        && $empSearchByCode['status'] === 200 && count($empSearchByCode['body']['data'] ?? []) >= 1
        && $empSearchByName['status'] === 200 && count($empSearchByName['body']['data'] ?? []) >= 1,
        '6a. GET /api/employees returns date_of_joining, employee_code, department, designation, manager & supports search'
    );

    // 6b. Validation rejects missing Basic for percentage, invalid calculation_type, and negative amount
    $badNoBasic = apiCall('POST', '/api/salary-structures', $payrollAdmin['user_id'], [
        'employee_id' => $empA2['employee_id'],
        'effective_from' => '2026-06-01',
        'status' => 'Inactive',
        'components' => [
            ['name' => 'HRA', 'type' => 'Earning', 'calculation_type' => 'percentage', 'amount' => 20]
        ]
    ]);
    $badCalcType = apiCall('POST', '/api/salary-structures', $payrollAdmin['user_id'], [
        'employee_id' => $empA2['employee_id'],
        'effective_from' => '2026-06-01',
        'status' => 'Inactive',
        'components' => [
            ['name' => 'Basic', 'type' => 'Earning', 'calculation_type' => 'formula', 'amount' => 20000]
        ]
    ]);
    $badNegAmt = apiCall('POST', '/api/salary-structures', $payrollAdmin['user_id'], [
        'employee_id' => $empA2['employee_id'],
        'effective_from' => '2026-06-01',
        'status' => 'Inactive',
        'components' => [
            ['name' => 'Basic', 'type' => 'Earning', 'calculation_type' => 'fixed', 'amount' => -100]
        ]
    ]);
    assertTrue(
        $badNoBasic['status'] === 422 && $badCalcType['status'] === 422 && $badNegAmt['status'] === 422,
        '6b. POST /api/salary-structures rejects missing Basic with percentage, invalid calculation_type, and negative amount (422)'
    );

    // 6c. POST & PUT persist calculation_type & percentage_basis; POST /api/payrolls computes Basic 20000 + HRA 20% + Special 5000 = 29000, Deduction 5% = 1000
    // Deactivate empA2's earlier test structure first so the new percentage structure is the Active one
    $db->prepare("UPDATE salary_structures SET status = 'Inactive' WHERE employee_id = ?")->execute([$empA2['employee_id']]);

    $pctCreate = apiCall('POST', '/api/salary-structures', $payrollAdmin['user_id'], [
        'employee_id' => $empA2['employee_id'],
        'effective_from' => '2026-07-01',
        'status' => 'Active',
        'components' => [
            ['name' => 'HRA', 'type' => 'Earning', 'calculation_type' => 'percentage', 'amount' => 20],
            ['name' => 'Basic', 'type' => 'Earning', 'calculation_type' => 'fixed', 'amount' => 20000],
            ['name' => 'Special Allowance', 'type' => 'Earning', 'calculation_type' => 'fixed', 'amount' => 5000],
            ['name' => 'Professional Deduction', 'type' => 'Deduction', 'calculation_type' => 'percentage', 'amount' => 5],
        ]
    ]);
    $pctStructId = (int)($pctCreate['body']['id'] ?? 0);
    if ($pctStructId > 0) $createdStructureIds[] = $pctStructId;

    $pctDetail = apiCall('GET', "/api/salary-structures/$pctStructId", $payrollAdmin['user_id']);
    $pctComps = $pctDetail['body']['data']['components'] ?? [];
    $hraComp = null;
    foreach ($pctComps as $pc) {
        if ($pc['name'] === 'HRA') $hraComp = $pc;
    }

    $pctMonth = 11;
    $pctYear = 2028;
    $pctPayRes = apiCall('POST', '/api/payrolls', $payrollAdmin['user_id'], [
        'employee_id' => $empA2['employee_id'],
        'month' => $pctMonth,
        'year' => $pctYear,
    ]);
    $pctPayRow = $db->query("SELECT id, basic_salary, gross_earnings, total_deductions, net_salary, component_breakdown FROM payrolls WHERE employee_id = {$empA2['employee_id']} AND month = $pctMonth AND year = $pctYear")->fetch(PDO::FETCH_ASSOC);
    $pctPayId = (int)($pctPayRow['id'] ?? 0);
    if ($pctPayId > 0) $createdPayrollIds[] = $pctPayId;

    $pctPsRes = apiCall('POST', "/api/payrolls/$pctPayId/payslips", $payrollAdmin['user_id']);
    $pctPsId = (int)$db->query("SELECT id FROM payslips WHERE payroll_id = $pctPayId")->fetchColumn();
    if ($pctPsId > 0) $createdPayslipIds[] = $pctPsId;

    assertTrue(
        $pctCreate['status'] === 200 && $pctStructId > 0
        && ($hraComp['calculation_type'] ?? '') === 'percentage'
        && ($hraComp['percentage_basis'] ?? '') === 'Basic'
        && $pctPayRes['status'] === 200
        && abs((float)($pctPayRow['basic_salary'] ?? 0) - 20000.0) < 0.01
        && abs((float)($pctPayRow['gross_earnings'] ?? 0) - 29000.0) < 0.01
        && abs((float)($pctPayRow['total_deductions'] ?? 0) - 1000.0) < 0.01
        && abs((float)($pctPayRow['net_salary'] ?? 0) - 28000.0) < 0.01
        && !empty($pctPayRow['component_breakdown']),
        '6c. Percentage calculation works regardless of component order (Basic=20000, HRA 20%=4000, Special=5000 => Gross=29000, Ded 5%=1000, Net=28000)'
    );

    // 6d. Editing structure via PUT updates future payrolls without altering existing payroll totals or historical payslip snapshot
    $pctEditRes = apiCall('PUT', "/api/salary-structures/$pctStructId", $payrollAdmin['user_id'], [
        'effective_from' => '2026-07-01',
        'status' => 'Active',
        'components' => [
            ['name' => 'Basic Salary', 'type' => 'Earning', 'calculation_type' => 'fixed', 'amount' => 30000],
            ['name' => 'HRA', 'type' => 'Earning', 'calculation_type' => 'percentage', 'amount' => 25],
        ]
    ]);
    $oldPayAfterEdit = $db->query("SELECT gross_earnings, total_deductions, net_salary FROM payrolls WHERE id = $pctPayId")->fetch(PDO::FETCH_ASSOC);
    $oldPsView = apiCall('GET', "/api/payslips/$pctPsId", $payrollAdmin['user_id']);
    $oldPsGross = (float)($oldPsView['body']['payroll']['gross_earnings'] ?? 0);
    $oldPsBreakdown = $oldPsView['body']['payroll']['component_breakdown'] ?? [];
    $oldPsHraAmt = null;
    foreach ($oldPsBreakdown as $bItem) {
        if (($bItem['component_name'] ?? '') === 'HRA') $oldPsHraAmt = (float)$bItem['amount'];
    }

    // Legacy payroll without component_breakdown uses backward-compatible fallback safely
    $db->prepare("INSERT INTO payrolls (employee_id, month, year, basic_salary, gross_earnings, total_deductions, net_salary, component_breakdown, status, created_at, updated_at) VALUES (?, 12, 2028, 30000, 37500, 0, 37500, NULL, 'Draft', NOW(), NOW())")
        ->execute([$empA2['employee_id']]);
    $legPayId = (int)$db->lastInsertId();
    $createdPayrollIds[] = $legPayId;
    apiCall('POST', "/api/payrolls/$legPayId/payslips", $payrollAdmin['user_id']);
    $legPsId = (int)$db->query("SELECT id FROM payslips WHERE payroll_id = $legPayId")->fetchColumn();
    if ($legPsId > 0) $createdPayslipIds[] = $legPsId;
    $legPsView = apiCall('GET', "/api/payslips/$legPsId", $payrollAdmin['user_id']);

    assertTrue(
        $pctEditRes['status'] === 200
        && abs((float)($oldPayAfterEdit['gross_earnings'] ?? 0) - 29000.0) < 0.01
        && abs((float)($oldPayAfterEdit['net_salary'] ?? 0) - 28000.0) < 0.01
        && $oldPsView['status'] === 200
        && abs($oldPsGross - 29000.0) < 0.01
        && $oldPsHraAmt !== null && abs($oldPsHraAmt - 4000.0) < 0.01
        && $legPsView['status'] === 200
        && count($legPsView['body']['payroll']['component_breakdown'] ?? []) === 2,
        '6d. PUT /api/salary-structures updates components while preserving historical payroll totals, payslip snapshot, and legacy fallback'
    );

    // 7. Statutory Payroll Rules: Normalization, Persistence, Activate/Deactivate & RBAC
    // 7a. Percentage rule with empty fixed_amount & is_active=false persists and appears in GET
    $rulePctRes = apiCall('POST', '/api/payroll/statutory-rules', $payrollAdmin['user_id'], [
        'rule_name' => "PF Rule $suffix",
        'rule_type' => 'Percentage',
        'base_component' => 'Basic Salary',
        'percentage' => '12',
        'fixed_amount' => '',
        'slabs' => [],
        'effective_from' => '2026-12-01',
        'is_active' => false,
    ]);
    $rulePctId = (int)($rulePctRes['body']['id'] ?? 0);
    if ($rulePctId > 0) $createdRuleIds[] = $rulePctId;

    // 7b. Fixed rule with empty percentage persists
    $ruleFixRes = apiCall('POST', '/api/payroll/statutory-rules', $payrollAdmin['user_id'], [
        'rule_name' => "PT Rule $suffix",
        'rule_type' => 'Fixed',
        'base_component' => '',
        'percentage' => '',
        'fixed_amount' => '200',
        'slabs' => [],
        'effective_from' => '2026-12-01',
        'is_active' => true,
    ]);
    $ruleFixId = (int)($ruleFixRes['body']['id'] ?? 0);
    if ($ruleFixId > 0) $createdRuleIds[] = $ruleFixId;

    // 7c. Slab rule persists correctly
    $ruleSlabRes = apiCall('POST', '/api/payroll/statutory-rules', $superAdmin['user_id'], [
        'rule_name' => "TDS Slab $suffix",
        'rule_type' => 'Slab',
        'percentage' => '',
        'fixed_amount' => '',
        'slabs' => [
            ['min' => '0', 'max' => '25000', 'amount' => '0'],
            ['min' => '25001', 'max' => null, 'amount' => '1500'],
        ],
        'effective_from' => '2026-12-01',
        'is_active' => true,
    ]);
    $ruleSlabId = (int)($ruleSlabRes['body']['id'] ?? 0);
    if ($ruleSlabId > 0) $createdRuleIds[] = $ruleSlabId;

    $rulesListRes = apiCall('GET', '/api/payroll/statutory-rules', $payrollAdmin['user_id']);
    $rulesById = [];
    foreach (($rulesListRes['body'] ?? []) as $rr) {
        if (is_array($rr) && isset($rr['id'])) {
            $rulesById[(int)$rr['id']] = $rr;
        }
    }
    assertTrue(
        $rulePctRes['status'] === 200 && $rulePctId > 0
        && $ruleFixRes['status'] === 200 && $ruleFixId > 0
        && $ruleSlabRes['status'] === 200 && $ruleSlabId > 0
        && isset($rulesById[$rulePctId], $rulesById[$ruleFixId], $rulesById[$ruleSlabId])
        && $rulesById[$rulePctId]['fixed_amount'] === null
        && (int)$rulesById[$rulePctId]['is_active'] === 0
        && $rulesById[$ruleFixId]['percentage'] === null
        && count($rulesById[$ruleSlabId]['slabs'] ?? []) === 2,
        '7a-c. Statutory Percentage, Fixed, and Slab rules normalize empty strings, persist is_active=0/1, and appear in GET listing'
    );

    // 7d. PUT updates rule, PATCH activate/deactivate work, invalid payload returns 422, unauthorized roles get 403
    $rulePutRes = apiCall('PUT', "/api/payroll/statutory-rules/$rulePctId", $payrollAdmin['user_id'], [
        'rule_name' => "PF Rule Updated $suffix",
        'rule_type' => 'Percentage',
        'base_component' => 'Basic Salary',
        'percentage' => '12.5',
        'fixed_amount' => '',
        'effective_from' => '2026-12-15',
        'is_active' => false,
    ]);
    $actRes = apiCall('PATCH', "/api/payroll/statutory-rules/$rulePctId/activate", $payrollAdmin['user_id']);
    $isActAfterAct = (int)$db->query("SELECT is_active FROM statutory_payroll_rules WHERE id = $rulePctId")->fetchColumn();
    $deactRes = apiCall('PATCH', "/api/payroll/statutory-rules/$rulePctId/deactivate", $payrollAdmin['user_id']);
    $isActAfterDeact = (int)$db->query("SELECT is_active FROM statutory_payroll_rules WHERE id = $rulePctId")->fetchColumn();

    $badRuleRes = apiCall('POST', '/api/payroll/statutory-rules', $payrollAdmin['user_id'], [
        'rule_name' => "Invalid Rule $suffix",
        'rule_type' => 'Percentage',
        'percentage' => '',
        'effective_from' => '2026-12-01',
    ]);
    $badRuleCount = (int)$db->query("SELECT COUNT(*) FROM statutory_payroll_rules WHERE rule_name = " . $db->quote("Invalid Rule $suffix"))->fetchColumn();

    $hraPostRule = apiCall('POST', '/api/payroll/statutory-rules', $hrAdminA['user_id'], [
        'rule_name' => 'Blocked Rule',
        'rule_type' => 'Fixed',
        'fixed_amount' => '100',
        'effective_from' => '2026-12-01',
    ]);
    $empActRule = apiCall('PATCH', "/api/payroll/statutory-rules/$rulePctId/activate", $empA2['user_id']);

    assertTrue(
        $rulePutRes['status'] === 200
        && ($rulePutRes['body']['data']['rule_name'] ?? '') === "PF Rule Updated $suffix"
        && $actRes['status'] === 200 && $isActAfterAct === 1
        && $deactRes['status'] === 200 && $isActAfterDeact === 0
        && $badRuleRes['status'] === 422 && $badRuleCount === 0
        && $hraPostRule['status'] === 403 && $empActRule['status'] === 403,
        '7d. PUT, PATCH activate/deactivate, 422 validation (no DB insert), and 403 RBAC enforced for statutory rules'
    );

    // 8. Phase A: Approved Payroll Protection, Finalize RBAC & Real Deduction Report
    // 8a. Draft regeneration updates in place (no duplicates); Approved payroll returns 409 and cannot be overwritten
    $p8Month = 1;
    $p8Year = 2030;
    $p8Draft1 = apiCall('POST', '/api/payrolls', $payrollAdmin['user_id'], [
        'employee_id' => $empA1['employee_id'],
        'month' => $p8Month,
        'year' => $p8Year,
    ]);
    $p8Id = (int)($p8Draft1['body']['id'] ?? 0);
    if ($p8Id > 0) $createdPayrollIds[] = $p8Id;

    $p8Draft2 = apiCall('POST', '/api/payrolls', $payrollAdmin['user_id'], [
        'employee_id' => $empA1['employee_id'],
        'month' => $p8Month,
        'year' => $p8Year,
    ]);
    $p8Count = (int)$db->query("SELECT COUNT(*) FROM payrolls WHERE employee_id = {$empA1['employee_id']} AND month = $p8Month AND year = $p8Year")->fetchColumn();

    // Finalize RBAC: HR Admin, HRE, Manager, Employee => 403; Finance/Payroll Admin & Super Admin => 200
    $finHra = apiCall('POST', "/api/payrolls/$p8Id/finalize", $hrAdminA['user_id']);
    $finHre = apiCall('POST', "/api/payrolls/$p8Id/finalize", $hrExec['user_id']);
    $finMgr = apiCall('POST', "/api/payrolls/$p8Id/finalize", $empA1['user_id']);
    $finEmp = apiCall('POST', "/api/payrolls/$p8Id/finalize", $empA2['user_id']);
    $finPay = apiCall('POST', "/api/payrolls/$p8Id/finalize", $payrollAdmin['user_id']);

    // Second Draft attempt on Approved/Finalized payroll must be blocked with 409 and preserve snapshot
    $p8BeforeBlocked = $db->query("SELECT gross_earnings, net_salary, component_breakdown, status FROM payrolls WHERE id = $p8Id")->fetch(PDO::FETCH_ASSOC);
    $p8Blocked = apiCall('POST', '/api/payrolls', $superAdmin['user_id'], [
        'employee_id' => $empA1['employee_id'],
        'month' => $p8Month,
        'year' => $p8Year,
    ]);
    $p8AfterBlocked = $db->query("SELECT gross_earnings, net_salary, component_breakdown, status FROM payrolls WHERE id = $p8Id")->fetch(PDO::FETCH_ASSOC);

    // Super Admin finalize on another Draft payroll
    $p8SaGen = apiCall('POST', '/api/payrolls', $superAdmin['user_id'], [
        'employee_id' => $empB1['employee_id'],
        'month' => $p8Month,
        'year' => $p8Year,
    ]);
    $p8B1Id = (int)($p8SaGen['body']['id'] ?? 0);
    if ($p8B1Id > 0) $createdPayrollIds[] = $p8B1Id;
    $finSa = apiCall('POST', "/api/payrolls/$p8B1Id/finalize", $superAdmin['user_id']);

    assertTrue(
        $p8Draft1['status'] === 200 && $p8Draft2['status'] === 200 && $p8Count === 1
        && $finHra['status'] === 403 && $finHre['status'] === 403 && $finMgr['status'] === 403 && $finEmp['status'] === 403
        && $finPay['status'] === 200 && $finSa['status'] === 200
        && $p8Blocked['status'] === 409
        && $p8BeforeBlocked['gross_earnings'] === $p8AfterBlocked['gross_earnings']
        && $p8BeforeBlocked['component_breakdown'] === $p8AfterBlocked['component_breakdown']
        && $p8AfterBlocked['status'] === 'Approved',
        '8a. Draft updates in place, Finalize enforces OrgAdmin RBAC (403/200), and Approved payroll blocks overwrite (409)'
    );

    // 8b. Deduction report aggregates actual PF, ESI, PT, TDS, Other, and LOP from component_breakdown
    $p8DedRep = apiCall('GET', "/api/reports/payroll/deductions?month=$p8Month&year=$p8Year", $payrollAdmin['user_id']);
    assertTrue(
        $p8DedRep['status'] === 200
        && abs((float)($p8DedRep['body']['PF_total'] ?? 0) - 10000.0) < 0.01
        && (float)($p8DedRep['body']['ESI_total'] ?? -1) === 0.0
        && (float)($p8DedRep['body']['Professional_Tax_total'] ?? -1) === 0.0
        && (float)($p8DedRep['body']['TDS_total'] ?? -1) === 0.0
        && (float)($p8DedRep['body']['LOP_total'] ?? -1) === 0.0,
        '8b. Deduction report aggregates actual recorded PF=10000 with zero fabricated ESI/PT/TDS/LOP'
    );

    // 9. Phase B: Attendance, Leave, Half-Day, LOP, Calendar-Day Proration & Exit Date
    // Create synthetic shift (Sunday weekly off), paid/unpaid leave types, holiday, and test employees
    $db->prepare("INSERT INTO shifts (name, start_time, end_time, grace_period_minutes, weekly_off_days, absent_cutoff_time, is_active, created_at, updated_at) VALUES (?, '09:00:00', '18:00:00', 15, ?, '11:00:00', 1, NOW(), NOW())")
        ->execute(["PShift-$suffix", json_encode(['Sunday'])]);
    $pbShiftId = (int)$db->lastInsertId();

    $db->prepare("INSERT INTO leave_types (name, description, default_annual_allocation, is_active, is_unpaid, created_at, updated_at) VALUES (?, 'Paid', 12, 1, 0, NOW(), NOW())")
        ->execute(["PB_Paid_$suffix"]);
    $pbPaidLtId = (int)$db->lastInsertId();
    $db->prepare("INSERT INTO leave_types (name, description, default_annual_allocation, is_active, is_unpaid, created_at, updated_at) VALUES (?, 'Unpaid', 0, 1, 1, NOW(), NOW())")
        ->execute(["PB_Unpaid_$suffix"]);
    $pbUnpaidLtId = (int)$db->lastInsertId();

    // Holiday on 2026-04-14 (Tuesday) - reuse if already seeded in test DB
    $existingHolId = (int)$db->query("SELECT id FROM holidays WHERE holiday_date = '2026-04-14' LIMIT 1")->fetchColumn();
    $pbHolCreated = false;
    if ($existingHolId > 0) {
        $pbHolId = $existingHolId;
    } else {
        $db->prepare("INSERT INTO holidays (name, holiday_date, holiday_type, is_active, created_at, updated_at) VALUES (?, '2026-04-14', 'Public', 1, NOW(), NOW())")
            ->execute(["PB_Holiday_$suffix"]);
        $pbHolId = (int)$db->lastInsertId();
        $pbHolCreated = true;
    }

    // Employee for 2026-04 (30 days): Monthly Gross = 30000 (Basic 20000 + Special 10000), Deduction = 3000
    $db->prepare("INSERT INTO employees (employee_code, first_name, last_name, email, date_of_joining, department_id, designation_id, shift_id, employment_status, created_at, updated_at) VALUES (?, 'PhaseB', 'One', ?, '2025-01-01', ?, ?, ?, 'Active', NOW(), NOW())")
        ->execute(["PB-E1-$suffix", "pb_e1_{$suffix}@test.local", $deptId, $desigId, $pbShiftId]);
    $pbEmp1Id = (int)$db->lastInsertId();
    $createdEmpIds[] = $pbEmp1Id;

    // Invalid exit_date < date_of_joining rejected (422)
    $badExitRes = apiCall('PUT', "/api/employees/$pbEmp1Id", $superAdmin['user_id'], [
        'first_name' => 'PhaseB',
        'last_name' => 'One',
        'email' => "pb_e1_{$suffix}@test.local",
        'date_of_joining' => '2025-01-01',
        'exit_date' => '2024-12-31',
    ]);

    $pbStruct1 = apiCall('POST', '/api/salary-structures', $payrollAdmin['user_id'], [
        'employee_id' => $pbEmp1Id,
        'effective_from' => '2026-01-01',
        'status' => 'Active',
        'components' => [
            ['name' => 'Basic', 'type' => 'Earning', 'calculation_type' => 'fixed', 'amount' => 20000],
            ['name' => 'Special Allowance', 'type' => 'Earning', 'calculation_type' => 'fixed', 'amount' => 10000],
            ['name' => 'PF', 'type' => 'Deduction', 'calculation_type' => 'fixed', 'amount' => 3000],
        ]
    ]);
    if (!empty($pbStruct1['body']['id'])) $createdStructureIds[] = (int)$pbStruct1['body']['id'];

    // Seed 2026-04 (30 days; Sundays: Apr 5, 12, 19, 26; Holiday: Apr 14):
    // - Mark Present on all working days EXCEPT Apr 1, 2, 3, 4, 6, 7, 8, 9
    $skipDays = ['2026-04-01', '2026-04-02', '2026-04-03', '2026-04-04', '2026-04-06', '2026-04-07', '2026-04-08', '2026-04-09'];
    for ($day = 1; $day <= 30; $day++) {
        $ds = sprintf('2026-04-%02d', $day);
        $dow = (new DateTimeImmutable($ds))->format('l');
        if ($dow === 'Sunday' || $ds === '2026-04-14' || in_array($ds, $skipDays, true)) continue;
        $db->prepare("INSERT INTO attendances (employee_id, attendance_date, check_in, check_out, status, working_minutes, created_at, updated_at) VALUES (?, ?, ?, ?, 'Present', 480, NOW(), NOW())")
            ->execute([$pbEmp1Id, $ds, "$ds 09:00:00", "$ds 17:00:00"]);
    }
    // Apr 1: Approved Paid Leave (1 day)
    // Apr 2: Approved Unpaid Leave (1 day) + duplicate overlapping Approved Unpaid Leave on Apr 2 (must NOT double count!)
    // Apr 3: Pending Leave (must NOT be treated as paid; becomes 1 day unauthorised absence)
    // Apr 4: No attendance, no leave (1 day unauthorised absence)
    // Apr 6: Half Day attendance (0.5) + Approved Half-Day Paid Leave First Half (0.5) => 1.0 payable, 0 LOP
    // Apr 7: Half Day attendance (0.5) + Approved Half-Day Unpaid Leave Second Half (0.5) => 0.5 payable, 0.5 LOP
    // Apr 8: Half Day attendance (0.5) + no leave => 0.5 payable, 0.5 absence LOP
    // Apr 9: Present attendance + Approved Unpaid Leave overlap => Present takes precedence (1.0 payable, 0 LOP)
    // Apr 12-15: Approved Unpaid Leave spanning Sunday Apr 12, Mon Apr 13, Holiday Apr 14, Wed Apr 15 => only Apr 13 & Apr 15 are LOP (2 days)!
    // Wait: we marked Apr 13 & Apr 15 Present above; delete Present on Apr 13 & Apr 15 so unpaid leave applies cleanly on Apr 13 & Apr 15
    $db->prepare("DELETE FROM attendances WHERE employee_id = ? AND attendance_date IN ('2026-04-13', '2026-04-15')")->execute([$pbEmp1Id]);
    $db->prepare("INSERT INTO attendances (employee_id, attendance_date, check_in, check_out, status, working_minutes, created_at, updated_at) VALUES (?, '2026-04-06', '2026-04-06 13:00:00', '2026-04-06 16:30:00', 'Half Day', 210, NOW(), NOW()), (?, '2026-04-07', '2026-04-07 09:00:00', '2026-04-07 12:30:00', 'Half Day', 210, NOW(), NOW()), (?, '2026-04-08', '2026-04-08 09:00:00', '2026-04-08 12:30:00', 'Half Day', 210, NOW(), NOW()), (?, '2026-04-09', '2026-04-09 09:00:00', '2026-04-09 17:00:00', 'Present', 480, NOW(), NOW())")
        ->execute([$pbEmp1Id, $pbEmp1Id, $pbEmp1Id, $pbEmp1Id]);

    $db->prepare("INSERT INTO leave_requests (employee_id, leave_type_id, from_date, to_date, number_of_days, is_half_day, half_day_session, reason, status, created_at, updated_at) VALUES
        (?, ?, '2026-04-01', '2026-04-01', 1, 0, NULL, 'Paid', 'Approved', NOW(), NOW()),
        (?, ?, '2026-04-02', '2026-04-02', 1, 0, NULL, 'Unpaid 1', 'Approved', NOW(), NOW()),
        (?, ?, '2026-04-02', '2026-04-02', 1, 0, NULL, 'Unpaid dup', 'Approved', NOW(), NOW()),
        (?, ?, '2026-04-03', '2026-04-03', 1, 0, NULL, 'Pending', 'Pending', NOW(), NOW()),
        (?, ?, '2026-04-06', '2026-04-06', 0.5, 1, 'First Half', 'Half Paid', 'Approved', NOW(), NOW()),
        (?, ?, '2026-04-07', '2026-04-07', 0.5, 1, 'Second Half', 'Half Unpaid', 'Approved', NOW(), NOW()),
        (?, ?, '2026-04-09', '2026-04-09', 1, 0, NULL, 'Overlap Present', 'Approved', NOW(), NOW()),
        (?, ?, '2026-04-12', '2026-04-15', 4, 0, NULL, 'Span Hol/WO', 'Approved', NOW(), NOW())
    ")->execute([
        $pbEmp1Id, $pbPaidLtId,
        $pbEmp1Id, $pbUnpaidLtId,
        $pbEmp1Id, $pbUnpaidLtId,
        $pbEmp1Id, $pbPaidLtId,
        $pbEmp1Id, $pbPaidLtId,
        $pbEmp1Id, $pbUnpaidLtId,
        $pbEmp1Id, $pbUnpaidLtId,
        $pbEmp1Id, $pbUnpaidLtId,
    ]);

    // Expected for 2026-04 (30 days):
    // paid_leave_days = 1.0 (Apr 1) + 0.5 (Apr 6) = 1.5
    // unpaid_leave_days = 1.0 (Apr 2) + 0.5 (Apr 7) + 2.0 (Apr 13, 15) = 3.5
    // absent_days = 1.0 (Apr 3) + 1.0 (Apr 4) + 0.5 (Apr 8) = 2.5
    // lop_days = 3.5 + 2.5 = 6.0; payable_days = 30 - 6.0 = 24.0
    // earned_gross = 30000 * 24 / 30 = 24000; lop_amount = 30000 * 6 / 30 = 6000; prorated_ded = 3000 * 24 / 30 = 2400; net = 21600
    $pbPayApr = apiCall('POST', '/api/payrolls', $payrollAdmin['user_id'], [
        'employee_id' => $pbEmp1Id,
        'month' => 4,
        'year' => 2026,
    ]);
    $pbAprId = (int)($pbPayApr['body']['id'] ?? 0);
    if ($pbAprId > 0) $createdPayrollIds[] = $pbAprId;
    $pbAprRow = $pbAprId > 0 ? $db->query("SELECT * FROM payrolls WHERE id = $pbAprId")->fetch(PDO::FETCH_ASSOC) : [];

    assertTrue(
        $badExitRes['status'] === 422
        && $pbPayApr['status'] === 200
        && (int)($pbAprRow['calendar_days'] ?? 0) === 30
        && abs((float)($pbAprRow['paid_leave_days'] ?? 0) - 1.5) < 0.01
        && abs((float)($pbAprRow['unpaid_leave_days'] ?? 0) - 3.5) < 0.01
        && abs((float)($pbAprRow['absent_days'] ?? 0) - 2.5) < 0.01
        && abs((float)($pbAprRow['lop_days'] ?? 0) - 6.0) < 0.01
        && abs((float)($pbAprRow['payable_days'] ?? 0) - 24.0) < 0.01
        && abs((float)($pbAprRow['lop_amount'] ?? 0) - 6000.0) < 0.01
        && abs((float)($pbAprRow['gross_earnings'] ?? 0) - 24000.0) < 0.01
        && abs((float)($pbAprRow['total_deductions'] ?? 0) - 2400.0) < 0.01
        && abs((float)($pbAprRow['net_salary'] ?? 0) - 21600.0) < 0.01,
        '9a. Phase B consolidates paid/unpaid/half-day leave, half-day/present attendance, holidays/weekly offs, and single LOP deduction'
    );

    // 9b. Mid-month joining (2026-06-16) + 2 unpaid leaves => eligible=15, payable=13, lop_days=2, lop_amount=2000 (NOT 17000!)
    $db->prepare("INSERT INTO employees (employee_code, first_name, last_name, email, date_of_joining, shift_id, employment_status, created_at, updated_at) VALUES (?, 'MidJoin', 'Emp', ?, '2026-06-16', ?, 'Active', NOW(), NOW())")
        ->execute(["PB-MJ-$suffix", "pb_mj_{$suffix}@test.local", $pbShiftId]);
    $pbMjId = (int)$db->lastInsertId();
    $createdEmpIds[] = $pbMjId;
    $mjStruct = apiCall('POST', '/api/salary-structures', $payrollAdmin['user_id'], [
        'employee_id' => $pbMjId,
        'effective_from' => '2026-06-01',
        'status' => 'Active',
        'components' => [
            ['name' => 'Basic', 'type' => 'Earning', 'calculation_type' => 'fixed', 'amount' => 30000],
        ]
    ]);
    if (!empty($mjStruct['body']['id'])) $createdStructureIds[] = (int)$mjStruct['body']['id'];
    for ($d = 16; $d <= 30; $d++) {
        $ds = sprintf('2026-06-%02d', $d);
        if ((new DateTimeImmutable($ds))->format('l') === 'Sunday' || $ds === '2026-06-18' || $ds === '2026-06-19') continue;
        $db->prepare("INSERT INTO attendances (employee_id, attendance_date, status, working_minutes, created_at, updated_at) VALUES (?, ?, 'Present', 480, NOW(), NOW())")
            ->execute([$pbMjId, $ds]);
    }
    $db->prepare("INSERT INTO leave_requests (employee_id, leave_type_id, from_date, to_date, number_of_days, is_half_day, reason, status, created_at, updated_at) VALUES (?, ?, '2026-06-18', '2026-06-19', 2, 0, 'Unpaid', 'Approved', NOW(), NOW())")
        ->execute([$pbMjId, $pbUnpaidLtId]);
    $mjPay = apiCall('POST', '/api/payrolls', $payrollAdmin['user_id'], ['employee_id' => $pbMjId, 'month' => 6, 'year' => 2026]);
    $mjPayId = (int)($mjPay['body']['id'] ?? 0);
    if ($mjPayId > 0) $createdPayrollIds[] = $mjPayId;
    $mjRow = $mjPayId > 0 ? $db->query("SELECT calendar_days, payable_days, lop_days, lop_amount, gross_earnings, net_salary FROM payrolls WHERE id = $mjPayId")->fetch(PDO::FETCH_ASSOC) : [];

    // 9c. Mid-month exit (2026-05-15 in 31-day month) + multi-month unpaid leave split (2026-01-30..2026-02-02) + overlapping structure 422
    $db->prepare("INSERT INTO employees (employee_code, first_name, last_name, email, date_of_joining, exit_date, shift_id, employment_status, created_at, updated_at) VALUES (?, 'MidExit', 'Emp', ?, '2025-01-01', '2026-05-15', ?, 'Active', NOW(), NOW())")
        ->execute(["PB-ME-$suffix", "pb_me_{$suffix}@test.local", $pbShiftId]);
    $pbMeId = (int)$db->lastInsertId();
    $createdEmpIds[] = $pbMeId;
    $meStruct = apiCall('POST', '/api/salary-structures', $payrollAdmin['user_id'], [
        'employee_id' => $pbMeId,
        'effective_from' => '2026-01-01',
        'status' => 'Active',
        'components' => [
            ['name' => 'Basic', 'type' => 'Earning', 'calculation_type' => 'fixed', 'amount' => 31000],
        ]
    ]);
    if (!empty($meStruct['body']['id'])) $createdStructureIds[] = (int)$meStruct['body']['id'];
    for ($d = 1; $d <= 15; $d++) {
        $ds = sprintf('2026-05-%02d', $d);
        if ((new DateTimeImmutable($ds))->format('l') === 'Sunday') continue;
        $db->prepare("INSERT INTO attendances (employee_id, attendance_date, status, working_minutes, created_at, updated_at) VALUES (?, ?, 'Present', 480, NOW(), NOW())")
            ->execute([$pbMeId, $ds]);
    }
    $mePay = apiCall('POST', '/api/payrolls', $payrollAdmin['user_id'], ['employee_id' => $pbMeId, 'month' => 5, 'year' => 2026]);
    $mePayId = (int)($mePay['body']['id'] ?? 0);
    if ($mePayId > 0) $createdPayrollIds[] = $mePayId;
    $meRow = $mePayId > 0 ? $db->query("SELECT calendar_days, payable_days, lop_days, lop_amount, gross_earnings FROM payrolls WHERE id = $mePayId")->fetch(PDO::FETCH_ASSOC) : [];

    // Overlapping salary structure rejection (422)
    $dupStruct = apiCall('POST', '/api/salary-structures', $payrollAdmin['user_id'], [
        'employee_id' => $pbMeId,
        'effective_from' => '2026-01-15',
        'status' => 'Active',
        'components' => [
            ['name' => 'Basic', 'type' => 'Earning', 'calculation_type' => 'fixed', 'amount' => 35000],
        ]
    ]);
    if (!empty($dupStruct['body']['id'])) $createdStructureIds[] = (int)$dupStruct['body']['id'];
    $overlapPay = apiCall('POST', '/api/payrolls', $payrollAdmin['user_id'], ['employee_id' => $pbMeId, 'month' => 3, 'year' => 2026]);

    assertTrue(
        $mjPay['status'] === 200
        && (int)($mjRow['calendar_days'] ?? 0) === 30
        && abs((float)($mjRow['payable_days'] ?? 0) - 13.0) < 0.01
        && abs((float)($mjRow['lop_days'] ?? 0) - 2.0) < 0.01
        && abs((float)($mjRow['lop_amount'] ?? 0) - 2000.0) < 0.01
        && abs((float)($mjRow['gross_earnings'] ?? 0) - 13000.0) < 0.01
        && $mePay['status'] === 200
        && (int)($meRow['calendar_days'] ?? 0) === 31
        && abs((float)($meRow['payable_days'] ?? 0) - 15.0) < 0.01
        && abs((float)($meRow['lop_days'] ?? 0) - 0.0) < 0.01
        && abs((float)($meRow['lop_amount'] ?? 0) - 0.0) < 0.01
        && abs((float)($meRow['gross_earnings'] ?? 0) - 15000.0) < 0.01
        && $overlapPay['status'] === 422,
        '9b-c. Mid-month joining & exit prorate accurately without treating unemployed days as LOP, and overlapping structures return 422'
    );

    // Cleanup Phase B extra tables
    $db->prepare("DELETE FROM attendances WHERE employee_id IN (?, ?, ?)")->execute([$pbEmp1Id, $pbMjId, $pbMeId]);
    $db->prepare("DELETE FROM leave_requests WHERE employee_id IN (?, ?, ?)")->execute([$pbEmp1Id, $pbMjId, $pbMeId]);
    if ($pbHolCreated) $db->prepare("DELETE FROM holidays WHERE id = ?")->execute([$pbHolId]);
    $db->prepare("DELETE FROM leave_types WHERE id IN (?, ?)")->execute([$pbPaidLtId, $pbUnpaidLtId]);
    $db->prepare("DELETE FROM shifts WHERE id = ?")->execute([$pbShiftId]);
} finally {
    proc_terminate($serverProc);
    @proc_close($serverProc);

    if (!empty($createdRuleIds)) {
        $in = implode(',', array_map('intval', $createdRuleIds));
        $db->exec("DELETE FROM statutory_payroll_rules WHERE id IN ($in)");
    }
    if (!empty($createdPayslipIds)) {
        $in = implode(',', array_map('intval', $createdPayslipIds));
        $db->exec("DELETE FROM payslips WHERE id IN ($in)");
    }
    if (!empty($createdPayrollIds)) {
        $in = implode(',', array_map('intval', $createdPayrollIds));
        $db->exec("DELETE FROM payrolls WHERE id IN ($in)");
    }
    if (!empty($createdStructureIds)) {
        $in = implode(',', array_map('intval', $createdStructureIds));
        $db->exec("DELETE FROM salary_components WHERE salary_structure_id IN ($in)");
        $db->exec("DELETE FROM salary_structures WHERE id IN ($in)");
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
    @array_map('unlink', glob($tmpDir . DIRECTORY_SEPARATOR . '*'));
    @rmdir($tmpDir);
}

echo "\nSUMMARY: Passed=$passed, Failed=$failed\n";
exit($failed > 0 ? 1 : 0);
