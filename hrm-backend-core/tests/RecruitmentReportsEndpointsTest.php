<?php
declare(strict_types=1);

/**
 * RecruitmentReportsEndpointsTest.php
 *
 * Verifies record-level responses, date/salary calculations, filters, pagination,
 * soft-delete exclusions, RBAC, and interview hierarchy isolation across all 6
 * /api/reports/recruitment/* endpoints.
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
        $extra = $debugRes !== null
            ? ' | status=' . ($debugRes['status'] ?? '?') . ' body=' . substr(json_encode($debugRes['body'] ?? null), 0, 280)
            : '';
        echo "FAIL [$label]$extra\n";
    }
}

$port = 18145;
$tmpDir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'hrms_rec_rep_' . uniqid();
@mkdir($tmpDir, 0777, true);
$routerScript = $tmpDir . DIRECTORY_SEPARATOR . 'router.php';

$cfg = [
    'host' => $dbHost, 'port' => $dbPort, 'db' => $testDbName,
    'user' => $dbUser, 'pass' => $dbPass,
    'bridgeFile' => __DIR__ . '/TestConnectionBridge.php',
    'backendDir' => $backendDir,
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
$serverProc = proc_open(
    "\"$phpExe\" -S 127.0.0.1:$port \"$routerScript\"",
    [0 => ['pipe', 'r'], 1 => ['file', $tmpDir . '/out.log', 'w'], 2 => ['file', $tmpDir . '/err.log', 'w']],
    $pipes,
    $backendDir
);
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

function apiReq(string $method, string $path, string $token): array {
    global $port;
    $ctx = stream_context_create([
        'http' => [
            'method' => $method,
            'header' => "Authorization: Bearer $token\r\nAccept: application/json\r\n",
            'ignore_errors' => true,
            'timeout' => 15,
        ],
    ]);
    $raw = @file_get_contents("http://127.0.0.1:$port$path", false, $ctx);
    $status = 0;
    if (!empty($http_response_header[0]) && preg_match('/\s(\d{3})\s/', $http_response_header[0], $m)) {
        $status = (int)$m[1];
    }
    return ['status' => $status, 'body' => is_string($raw) ? (json_decode($raw, true) ?? $raw) : null];
}

$suffix = (string)time();
$createdUsers = [];
$createdEmps = [];
$createdJobs = [];
$createdCands = [];
$createdHist = [];
$createdInts = [];
$createdOffers = [];
$createdDeptId = null;
$createdDesigId = null;

try {
    $roleIds = [];
    foreach (['Super Admin', 'HR Admin', 'HR Executive', 'Manager', 'Employee', 'Finance/Payroll Admin'] as $rName) {
        $stmt = $db->prepare("SELECT id FROM roles WHERE name = ? LIMIT 1");
        $stmt->execute([$rName]);
        $roleIds[$rName] = (int)$stmt->fetchColumn();
    }

    $db->prepare("INSERT INTO departments (name, description, created_at, updated_at) VALUES (?, 'RecRep', NOW(), NOW())")
        ->execute(["RecDept $suffix"]);
    $createdDeptId = (int)$db->lastInsertId();

    $desigId = (int)$db->query("SELECT id FROM designations LIMIT 1")->fetchColumn();
    if ($desigId <= 0) {
        $db->prepare("INSERT INTO designations (title, created_at, updated_at) VALUES (?, NOW(), NOW())")->execute(["RecDesig $suffix"]);
        $createdDesigId = (int)$db->lastInsertId();
        $desigId = $createdDesigId;
    }

    $mkUser = function (string $code, string $roleName, ?int $mgrEmpId) use ($db, $roleIds, $createdDeptId, $desigId, $suffix, &$createdUsers, &$createdEmps): array {
        $email = strtolower($code . '_' . $suffix) . '@pearlotest.local';
        $db->prepare("INSERT INTO users (name, email, password, created_at, updated_at) VALUES (?, ?, ?, NOW(), NOW())")
            ->execute(["$code $suffix", $email, password_hash('Secret@123', PASSWORD_BCRYPT)]);
        $uid = (int)$db->lastInsertId();
        $createdUsers[] = $uid;
        $db->prepare("INSERT INTO model_has_roles (role_id, model_type, model_id) VALUES (?, 'App\\\\Models\\\\User', ?)")
            ->execute([$roleIds[$roleName], $uid]);
        $db->prepare("INSERT INTO employees (user_id, employee_code, first_name, last_name, email, department_id, designation_id, manager_id, employment_status, date_of_joining, created_at, updated_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, 'Active', CURDATE(), NOW(), NOW())")
            ->execute([$uid, strtoupper($code) . '-' . substr($suffix, -4), $code, $suffix, $email, $createdDeptId, $desigId, $mgrEmpId]);
        $eid = (int)$db->lastInsertId();
        $createdEmps[] = $eid;
        return ['uid' => $uid, 'eid' => $eid, 'token' => Auth::generateToken($uid)];
    };

    $superAdmin = $mkUser('RSA', 'Super Admin', null);
    $hrAdminA   = $mkUser('RHRA', 'HR Admin', $superAdmin['eid']);
    $hrExecA    = $mkUser('RHRE', 'HR Executive', $hrAdminA['eid']);
    $mgrA       = $mkUser('RMGA', 'Manager', $hrExecA['eid']);
    $empA       = $mkUser('REMP', 'Employee', $mgrA['eid']);
    $hrAdminB   = $mkUser('RHRB', 'HR Admin', $superAdmin['eid']);
    $mgrB       = $mkUser('RMGB', 'Manager', $hrAdminB['eid']);
    $finAdmin   = $mkUser('RFIN', 'Finance/Payroll Admin', $superAdmin['eid']);

    // Job openings: activeJob, deletedJob
    $db->prepare("INSERT INTO job_openings (job_code, title, department_id, designation_id, location, description, status, created_by, created_at, updated_at) VALUES (?, ?, ?, ?, 'Remote', 'Test job desc', 'Open', ?, NOW(), NOW())")
        ->execute(["JOB-$suffix-1", "Backend Engineer $suffix", $createdDeptId, $desigId, $superAdmin['uid']]);
    $activeJobId = (int)$db->lastInsertId();
    $createdJobs[] = $activeJobId;

    $db->prepare("INSERT INTO job_openings (job_code, title, department_id, designation_id, location, description, status, created_by, created_at, updated_at, deleted_at) VALUES (?, ?, ?, ?, 'Remote', 'Test job desc', 'Open', ?, NOW(), NOW(), NOW())")
        ->execute(["JOB-$suffix-DEL", "Deleted Job $suffix", $createdDeptId, $desigId, $superAdmin['uid']]);
    $deletedJobId = (int)$db->lastInsertId();
    $createdJobs[] = $deletedJobId;

    // Candidates:
    // 1) Shortlisted
    $db->prepare("INSERT INTO candidates (candidate_code, first_name, last_name, email, phone, source, job_opening_id, status, created_by, created_at, updated_at) VALUES (?, 'Short', 'List', ?, '9000000001', 'LinkedIn', ?, 'Shortlisted', ?, '2026-12-01 10:00:00', '2026-12-05 12:00:00')")
        ->execute(["CAN-$suffix-1", "short_$suffix@pearlotest.local", $activeJobId, $superAdmin['uid']]);
    $candShortId = (int)$db->lastInsertId();
    $createdCands[] = $candShortId;

    // 2) Hired with history (created 2026-12-01, hired 2026-12-11 -> 10 days)
    $db->prepare("INSERT INTO candidates (candidate_code, first_name, last_name, email, phone, source, job_opening_id, status, created_by, created_at, updated_at) VALUES (?, 'Hired', 'WithHist', ?, '9000000002', 'Referral', ?, 'Hired', ?, '2026-12-01 09:00:00', '2026-12-20 09:00:00')")
        ->execute(["CAN-$suffix-2", "hired1_$suffix@pearlotest.local", $activeJobId, $superAdmin['uid']]);
    $candHiredHistId = (int)$db->lastInsertId();
    $createdCands[] = $candHiredHistId;
    $db->prepare("INSERT INTO candidate_status_histories (candidate_id, from_status, to_status, changed_by, changed_at, created_at, updated_at) VALUES (?, 'Shortlisted', 'Hired', ?, '2026-12-11 15:30:00', NOW(), NOW())")
        ->execute([$candHiredHistId, $superAdmin['uid']]);
    $createdHist[] = (int)$db->lastInsertId();

    // 3) Hired without history (falls back to updated_at: created 2026-12-02, updated 2026-12-06 -> 4 days)
    $db->prepare("INSERT INTO candidates (candidate_code, first_name, last_name, email, phone, source, job_opening_id, status, created_by, created_at, updated_at) VALUES (?, 'Hired', 'NoHist', ?, '9000000003', 'Job Portal', ?, 'Hired', ?, '2026-12-02 09:00:00', '2026-12-06 11:00:00')")
        ->execute(["CAN-$suffix-3", "hired2_$suffix@pearlotest.local", $activeJobId, $superAdmin['uid']]);
    $candHiredFallbackId = (int)$db->lastInsertId();
    $createdCands[] = $candHiredFallbackId;

    // 4) Soft-deleted candidate (must be excluded)
    $db->prepare("INSERT INTO candidates (candidate_code, first_name, last_name, email, phone, source, job_opening_id, status, created_by, created_at, updated_at, deleted_at) VALUES (?, 'Del', 'Cand', ?, '9000000004', 'LinkedIn', ?, 'Hired', ?, '2026-12-01 09:00:00', '2026-12-05 09:00:00', NOW())")
        ->execute(["CAN-$suffix-DEL", "delc_$suffix@pearlotest.local", $activeJobId, $superAdmin['uid']]);
    $createdCands[] = (int)$db->lastInsertId();

    // 5) Candidate under soft-deleted job opening (must be excluded)
    $db->prepare("INSERT INTO candidates (candidate_code, first_name, last_name, email, phone, source, job_opening_id, status, created_by, created_at, updated_at) VALUES (?, 'DelJob', 'Cand', ?, '9000000005', 'LinkedIn', ?, 'Hired', ?, '2026-12-01 09:00:00', '2026-12-05 09:00:00')")
        ->execute(["CAN-$suffix-DJ", "delj_$suffix@pearlotest.local", $deletedJobId, $superAdmin['uid']]);
    $createdCands[] = (int)$db->lastInsertId();

    // Interviews:
    // - intA assigned to mgrA (within hrAdminA & hrExecA hierarchy)
    // - intB assigned to mgrB (outside hrAdminA & hrExecA hierarchy)
    // - intDel soft-deleted (must be excluded)
    $db->prepare("INSERT INTO interviews (candidate_id, job_opening_id, interviewer_employee_id, interview_type, interview_round, scheduled_at, mode, status, created_by, created_at, updated_at) VALUES (?, ?, ?, 'Technical', 1, '2026-12-10 10:00:00', 'Online', 'Completed', ?, NOW(), NOW())")
        ->execute([$candShortId, $activeJobId, $mgrA['eid'], $superAdmin['uid']]);
    $intAId = (int)$db->lastInsertId();
    $createdInts[] = $intAId;

    $db->prepare("INSERT INTO interviews (candidate_id, job_opening_id, interviewer_employee_id, interview_type, interview_round, scheduled_at, mode, status, created_by, created_at, updated_at) VALUES (?, ?, ?, 'HR', 2, '2026-12-12 10:00:00', 'Online', 'Scheduled', ?, NOW(), NOW())")
        ->execute([$candShortId, $activeJobId, $mgrB['eid'], $superAdmin['uid']]);
    $intBId = (int)$db->lastInsertId();
    $createdInts[] = $intBId;

    $db->prepare("INSERT INTO interviews (candidate_id, job_opening_id, interviewer_employee_id, interview_type, interview_round, scheduled_at, mode, status, created_by, created_at, updated_at, deleted_at) VALUES (?, ?, ?, 'Final', 3, '2026-12-13 10:00:00', 'Online', 'Scheduled', ?, NOW(), NOW(), NOW())")
        ->execute([$candShortId, $activeJobId, $mgrA['eid'], $superAdmin['uid']]);
    $createdInts[] = (int)$db->lastInsertId();

    // 1. Hiring Cost BEFORE creating accepted offers (empty state)
    $hcEmpty = apiReq('GET', "/api/reports/recruitment/hiring-cost?job_opening_id=$activeJobId", $superAdmin['token']);
    assertTrue(
        $hcEmpty['status'] === 200
        && ($hcEmpty['body']['data'] ?? null) === []
        && (int)($hcEmpty['body']['summary']['total_accepted_offers'] ?? -1) === 0
        && (float)($hcEmpty['body']['summary']['total_offered_salary'] ?? -1) === 0.0,
        '1. Hiring Cost returns empty data and zero totals when no accepted offers exist',
        $hcEmpty
    );

    // 2. Applications
    $appsRes = apiReq('GET', "/api/reports/recruitment/applications?job_opening_id=$activeJobId&per_page=2&page=1", $superAdmin['token']);
    $appCodes = array_column($appsRes['body']['data'] ?? [], 'candidate_code');
    assertTrue(
        $appsRes['status'] === 200
        && (int)($appsRes['body']['meta']['total'] ?? -1) === 3
        && count($appsRes['body']['data'] ?? []) === 2
        && (int)($appsRes['body']['summary']['total'] ?? -1) === 3
        && isset($appsRes['body']['data'][0]['first_name'], $appsRes['body']['data'][0]['job_opening']['title'], $appsRes['body']['data'][0]['created_at'])
        && !in_array("CAN-$suffix-DEL", $appCodes, true)
        && !in_array("CAN-$suffix-DJ", $appCodes, true),
        '2. Applications returns paginated candidate records with summary/meta and excludes soft-deleted candidates/jobs',
        $appsRes
    );

    // 3. Shortlisted
    $shortRes = apiReq('GET', "/api/reports/recruitment/shortlisted?job_opening_id=$activeJobId", $superAdmin['token']);
    assertTrue(
        $shortRes['status'] === 200
        && count($shortRes['body']['data'] ?? []) === 1
        && ($shortRes['body']['data'][0]['candidate_code'] ?? '') === "CAN-$suffix-1"
        && ($shortRes['body']['data'][0]['status'] ?? '') === 'Shortlisted',
        '3. Shortlisted returns only Shortlisted candidates with full record fields',
        $shortRes
    );

    // 4. Interviews + Hierarchy Isolation
    $intSaRes = apiReq('GET', "/api/reports/recruitment/interviews?job_opening_id=$activeJobId", $superAdmin['token']);
    $intSaIds = array_column($intSaRes['body']['data'] ?? [], 'id');
    $intHraRes = apiReq('GET', "/api/reports/recruitment/interviews?job_opening_id=$activeJobId", $hrAdminA['token']);
    $intHraIds = array_column($intHraRes['body']['data'] ?? [], 'id');
    $intHreRes = apiReq('GET', "/api/reports/recruitment/interviews?job_opening_id=$activeJobId", $hrExecA['token']);
    $intHreIds = array_column($intHreRes['body']['data'] ?? [], 'id');
    assertTrue(
        $intSaRes['status'] === 200
        && in_array($intAId, $intSaIds, true)
        && in_array($intBId, $intSaIds, true)
        && count($intSaIds) === 2
        && in_array($intAId, $intHraIds, true)
        && !in_array($intBId, $intHraIds, true)
        && in_array($intAId, $intHreIds, true)
        && !in_array($intBId, $intHreIds, true),
        '4. Interviews returns actual records, excludes soft-deleted, and enforces HR Admin/HR Executive hierarchy isolation',
        $intHraRes
    );

    // 5. Hired (/selected) with history + updated_at fallback
    $hiredRes = apiReq('GET', "/api/reports/recruitment/selected?job_opening_id=$activeJobId", $superAdmin['token']);
    $hiredById = [];
    foreach ($hiredRes['body']['data'] ?? [] as $row) {
        $hiredById[(int)$row['id']] = $row;
    }
    assertTrue(
        $hiredRes['status'] === 200
        && (int)($hiredRes['body']['meta']['total'] ?? -1) === 2
        && ($hiredById[$candHiredHistId]['status'] ?? '') === 'Hired'
        && ($hiredById[$candHiredHistId]['hired_at'] ?? '') === '2026-12-11 15:30:00'
        && ($hiredById[$candHiredFallbackId]['hired_at'] ?? '') === '2026-12-06 11:00:00',
        '5. Hired (/selected) filters status=Hired and resolves hired_at from status history with updated_at fallback',
        $hiredRes
    );

    // 6. Time to Hire calculations (10 days and 4 days -> avg 7.0, min 4, max 10)
    $tthRes = apiReq('GET', "/api/reports/recruitment/time-to-hire?job_opening_id=$activeJobId", $superAdmin['token']);
    $tthById = [];
    foreach ($tthRes['body']['data'] ?? [] as $row) {
        $tthById[(int)$row['id']] = $row;
    }
    assertTrue(
        $tthRes['status'] === 200
        && (int)($tthRes['body']['summary']['total_hired'] ?? -1) === 2
        && (int)($tthById[$candHiredHistId]['days_to_hire'] ?? -1) === 10
        && (int)($tthById[$candHiredFallbackId]['days_to_hire'] ?? -1) === 4
        && (float)($tthRes['body']['summary']['avg_days_to_hire'] ?? -1) === 7.0
        && (int)($tthRes['body']['summary']['min_days_to_hire'] ?? -1) === 4
        && (int)($tthRes['body']['summary']['max_days_to_hire'] ?? -1) === 10,
        '6. Time to Hire computes actual days_to_hire and summary min/max/avg',
        $tthRes
    );

    // 7. Hiring Cost with Accepted offer, Draft offer (excluded), and soft-deleted offer (excluded)
    $db->prepare("INSERT INTO offer_letters (offer_code, candidate_id, job_opening_id, designation, offer_date, joining_date, salary_amount, salary_currency, salary_frequency, offer_status, created_by, created_at, updated_at) VALUES (?, ?, ?, 'Backend Engineer', '2026-12-12', '2026-12-20', 1200000.00, 'INR', 'Annual', 'Accepted', ?, NOW(), NOW())")
        ->execute(["OFF-$suffix-ACC", $candHiredHistId, $activeJobId, $superAdmin['uid']]);
    $createdOffers[] = (int)$db->lastInsertId();
    $db->prepare("INSERT INTO offer_letters (offer_code, candidate_id, job_opening_id, designation, offer_date, joining_date, salary_amount, salary_currency, salary_frequency, offer_status, created_by, created_at, updated_at) VALUES (?, ?, ?, 'Backend Engineer', '2026-12-12', '2026-12-20', 900000.00, 'INR', 'Annual', 'Draft', ?, NOW(), NOW())")
        ->execute(["OFF-$suffix-DRF", $candHiredFallbackId, $activeJobId, $superAdmin['uid']]);
    $createdOffers[] = (int)$db->lastInsertId();
    $db->prepare("INSERT INTO offer_letters (offer_code, candidate_id, job_opening_id, designation, offer_date, joining_date, salary_amount, salary_currency, salary_frequency, offer_status, created_by, created_at, updated_at, deleted_at) VALUES (?, ?, ?, 'Backend Engineer', '2026-12-12', '2026-12-20', 800000.00, 'INR', 'Annual', 'Accepted', ?, NOW(), NOW(), NOW())")
        ->execute(["OFF-$suffix-DEL", $candHiredFallbackId, $activeJobId, $superAdmin['uid']]);
    $createdOffers[] = (int)$db->lastInsertId();

    $hcRes = apiReq('GET', "/api/reports/recruitment/hiring-cost?job_opening_id=$activeJobId", $superAdmin['token']);
    assertTrue(
        $hcRes['status'] === 200
        && count($hcRes['body']['data'] ?? []) === 1
        && ($hcRes['body']['data'][0]['offer_code'] ?? '') === "OFF-$suffix-ACC"
        && (float)($hcRes['body']['data'][0]['salary_amount'] ?? 0) === 1200000.0
        && ($hcRes['body']['data'][0]['candidate']['first_name'] ?? '') === 'Hired'
        && (int)($hcRes['body']['summary']['total_accepted_offers'] ?? -1) === 1
        && (float)($hcRes['body']['summary']['total_offered_salary'] ?? 0) === 1200000.0,
        '7. Hiring Cost returns only non-deleted Accepted offers with candidate/job/salary fields',
        $hcRes
    );

    // 8. Unauthorized roles receive 403 on all 6 endpoints
    $unauthOk = true;
    foreach ([$mgrA['token'], $empA['token'], $finAdmin['token']] as $tok) {
        foreach (['applications', 'shortlisted', 'interviews', 'selected', 'time-to-hire', 'hiring-cost'] as $ep) {
            if (apiReq('GET', "/api/reports/recruitment/$ep", $tok)['status'] !== 403) {
                $unauthOk = false;
            }
        }
    }
    assertTrue($unauthOk, '8. Manager, Employee, and Finance/Payroll Admin receive 403 on all 6 recruitment report endpoints');
} finally {
    proc_terminate($serverProc);
    @unlink($routerScript);
    @unlink($tmpDir . '/out.log');
    @unlink($tmpDir . '/err.log');
    @rmdir($tmpDir);

    if (!empty($createdOffers)) {
        $db->exec("DELETE FROM offer_letters WHERE id IN (" . implode(',', array_map('intval', $createdOffers)) . ")");
    }
    if (!empty($createdInts)) {
        $db->exec("DELETE FROM interviews WHERE id IN (" . implode(',', array_map('intval', $createdInts)) . ")");
    }
    if (!empty($createdHist)) {
        $db->exec("DELETE FROM candidate_status_histories WHERE id IN (" . implode(',', array_map('intval', $createdHist)) . ")");
    }
    if (!empty($createdCands)) {
        $db->exec("DELETE FROM candidates WHERE id IN (" . implode(',', array_map('intval', $createdCands)) . ")");
    }
    if (!empty($createdJobs)) {
        $db->exec("DELETE FROM job_openings WHERE id IN (" . implode(',', array_map('intval', $createdJobs)) . ")");
    }
    if (!empty($createdEmps)) {
        $db->exec("DELETE FROM employees WHERE id IN (" . implode(',', array_map('intval', $createdEmps)) . ")");
    }
    if (!empty($createdUsers)) {
        $in = implode(',', array_map('intval', $createdUsers));
        $db->exec("DELETE FROM model_has_roles WHERE model_id IN ($in) AND model_type = 'App\\\\Models\\\\User'");
        $db->exec("DELETE FROM users WHERE id IN ($in)");
    }
    if ($createdDesigId) {
        $db->exec("DELETE FROM designations WHERE id = " . (int)$createdDesigId);
    }
    if ($createdDeptId) {
        $db->exec("DELETE FROM departments WHERE id = " . (int)$createdDeptId);
    }
}

echo "\nSUMMARY: Passed=$passed, Failed=$failed\n";
exit($failed > 0 ? 1 : 0);
