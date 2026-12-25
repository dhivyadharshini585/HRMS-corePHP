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
    assertTrue($repDedA['status'] === 200 && abs((float)($repDedA['body']['PF_total'] ?? 0) - 4000.0) < 0.01, 'HR Admin A deductions report sums only reportees (PF=4000)', $repDedA);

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
} finally {
    proc_terminate($serverProc);
    @proc_close($serverProc);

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
