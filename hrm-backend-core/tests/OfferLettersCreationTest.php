<?php
declare(strict_types=1);

/**
 * OfferLettersCreationTest.php
 *
 * Verifies POST /api/offer-letters optional numeric/date normalization,
 * validation, error handling, response structure, immediate GET /api/offer-letters
 * visibility, and existing RBAC.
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

$port = 18148;
$tmpDir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'hrms_offer_create_' . uniqid();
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

function apiReq(string $method, string $path, string $token, ?array $body = null): array {
    global $port;
    $headers = "Authorization: Bearer $token\r\nAccept: application/json\r\n";
    $content = null;
    if ($body !== null) {
        $headers .= "Content-Type: application/json\r\n";
        $content = json_encode($body);
    }
    $ctx = stream_context_create([
        'http' => [
            'method' => $method,
            'header' => $headers,
            'content' => $content,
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
$createdOffers = [];
$createdDeptId = null;
$createdDesigId = null;

try {
    $roleIds = [];
    foreach (['Super Admin', 'HR Executive', 'Manager', 'Employee', 'Finance/Payroll Admin'] as $rName) {
        $stmt = $db->prepare("SELECT id FROM roles WHERE name = ? LIMIT 1");
        $stmt->execute([$rName]);
        $roleIds[$rName] = (int)$stmt->fetchColumn();
    }

    $db->prepare("INSERT INTO departments (name, description, created_at, updated_at) VALUES (?, 'OffTest', NOW(), NOW())")
        ->execute(["OffDept $suffix"]);
    $createdDeptId = (int)$db->lastInsertId();

    $desigId = (int)$db->query("SELECT id FROM designations LIMIT 1")->fetchColumn();
    if ($desigId <= 0) {
        $db->prepare("INSERT INTO designations (title, created_at, updated_at) VALUES (?, NOW(), NOW())")->execute(["OffDesig $suffix"]);
        $createdDesigId = (int)$db->lastInsertId();
        $desigId = $createdDesigId;
    }

    $mkUser = function (string $code, string $roleName) use ($db, $roleIds, $createdDeptId, $desigId, $suffix, &$createdUsers, &$createdEmps): array {
        $email = strtolower($code . '_' . $suffix) . '@pearlotest.local';
        $db->prepare("INSERT INTO users (name, email, password, created_at, updated_at) VALUES (?, ?, ?, NOW(), NOW())")
            ->execute(["$code $suffix", $email, password_hash('Secret@123', PASSWORD_BCRYPT)]);
        $uid = (int)$db->lastInsertId();
        $createdUsers[] = $uid;
        $db->prepare("INSERT INTO model_has_roles (role_id, model_type, model_id) VALUES (?, 'App\\\\Models\\\\User', ?)")
            ->execute([$roleIds[$roleName], $uid]);
        $db->prepare("INSERT INTO employees (user_id, employee_code, first_name, last_name, email, department_id, designation_id, employment_status, date_of_joining, created_at, updated_at) VALUES (?, ?, ?, ?, ?, ?, ?, 'Active', CURDATE(), NOW(), NOW())")
            ->execute([$uid, strtoupper($code) . '-' . substr($suffix, -4), $code, $suffix, $email, $createdDeptId, $desigId]);
        $eid = (int)$db->lastInsertId();
        $createdEmps[] = $eid;
        return ['uid' => $uid, 'eid' => $eid, 'token' => Auth::generateToken($uid)];
    };

    $superAdmin = $mkUser('OSA', 'Super Admin');
    $hrExec     = $mkUser('OHRE', 'HR Executive');
    $mgr        = $mkUser('OMGR', 'Manager');
    $emp        = $mkUser('OEMP', 'Employee');
    $finAdmin   = $mkUser('OFIN', 'Finance/Payroll Admin');

    $db->prepare("INSERT INTO job_openings (job_code, title, department_id, designation_id, location, description, status, created_by, created_at, updated_at) VALUES (?, ?, ?, ?, 'Remote', 'Offer test job', 'Open', ?, NOW(), NOW())")
        ->execute(["OJOB-$suffix", "Offer Engineer $suffix", $createdDeptId, $desigId, $superAdmin['uid']]);
    $jobId = (int)$db->lastInsertId();
    $createdJobs[] = $jobId;

    $db->prepare("INSERT INTO job_openings (job_code, title, department_id, designation_id, location, description, status, created_by, created_at, updated_at, deleted_at) VALUES (?, ?, ?, ?, 'Remote', 'Deleted job', 'Open', ?, NOW(), NOW(), NOW())")
        ->execute(["OJOB-$suffix-DEL", "Deleted Offer Job $suffix", $createdDeptId, $desigId, $superAdmin['uid']]);
    $deletedJobId = (int)$db->lastInsertId();
    $createdJobs[] = $deletedJobId;

    $db->prepare("INSERT INTO candidates (candidate_code, first_name, last_name, email, phone, source, job_opening_id, status, created_by, created_at, updated_at) VALUES (?, 'Offer', 'Candidate', ?, '9111111111', 'LinkedIn', ?, 'Hired', ?, NOW(), NOW())")
        ->execute(["OCAN-$suffix", "ocan_$suffix@pearlotest.local", $jobId, $superAdmin['uid']]);
    $candId = (int)$db->lastInsertId();
    $createdCands[] = $candId;

    $db->prepare("INSERT INTO candidates (candidate_code, first_name, last_name, email, phone, source, job_opening_id, status, created_by, created_at, updated_at, deleted_at) VALUES (?, 'Del', 'Candidate', ?, '9111111112', 'LinkedIn', ?, 'Hired', ?, NOW(), NOW(), NOW())")
        ->execute(["OCAN-$suffix-DEL", "ocandel_$suffix@pearlotest.local", $jobId, $superAdmin['uid']]);
    $deletedCandId = (int)$db->lastInsertId();
    $createdCands[] = $deletedCandId;

    // A & C & D & E. Empty optional numeric fields + empty expiry_date succeed with NULL DB values and appear immediately in GET /api/offer-letters
    $resEmptyOpt = apiReq('POST', '/api/offer-letters', $hrExec['token'], [
        'candidate_id' => $candId,
        'job_opening_id' => $jobId,
        'department_id' => '',
        'designation' => 'Software Engineer',
        'employment_type' => 'Full-time',
        'work_location' => '   ',
        'salary_amount' => 75000,
        'salary_currency' => 'INR',
        'salary_frequency' => 'Monthly',
        'offer_date' => '2026-12-28',
        'joining_date' => '2027-01-15',
        'expiry_date' => '',
        'probation_period_months' => '',
        'notice_period_days' => '   ',
        'benefits' => '',
        'terms_and_conditions' => '',
    ]);
    $emptyOptId = (int)($resEmptyOpt['body']['id'] ?? 0);
    if ($emptyOptId > 0) {
        $createdOffers[] = $emptyOptId;
    }

    $dbRow1 = $emptyOptId > 0
        ? $db->query("SELECT department_id, probation_period_months, notice_period_days, expiry_date, offer_status FROM offer_letters WHERE id = $emptyOptId")->fetch(PDO::FETCH_ASSOC)
        : null;

    $listRes = apiReq('GET', '/api/offer-letters', $hrExec['token']);
    $listedIds = array_map('intval', array_column($listRes['body']['data'] ?? [], 'id'));

    assertTrue(
        $resEmptyOpt['status'] === 200
        && $emptyOptId > 0
        && (int)($resEmptyOpt['body']['data']['id'] ?? 0) === $emptyOptId
        && !empty($resEmptyOpt['body']['data']['offer_code'])
        && ($resEmptyOpt['body']['data']['offer_status'] ?? '') === 'Draft'
        && $dbRow1 !== null
        && (int)($dbRow1['department_id'] ?? 0) === $createdDeptId
        && $dbRow1['probation_period_months'] === null
        && $dbRow1['notice_period_days'] === null
        && $dbRow1['expiry_date'] === null
        && $listRes['status'] === 200
        && in_array($emptyOptId, $listedIds, true),
        '1. Empty optional numeric fields normalize to NULL, department_id derives from job opening, and offer appears in GET /api/offer-letters',
        $resEmptyOpt
    );

    // B. Valid numeric values are preserved
    $resValidNum = apiReq('POST', '/api/offer-letters', $superAdmin['token'], [
        'candidate_id' => $candId,
        'job_opening_id' => $jobId,
        'department_id' => $createdDeptId,
        'designation' => 'Senior Engineer',
        'salary_amount' => 120000,
        'offer_date' => '2026-12-28',
        'joining_date' => '2027-02-01',
        'expiry_date' => '2027-01-10',
        'probation_period_months' => 6,
        'notice_period_days' => 30,
    ]);
    $validNumId = (int)($resValidNum['body']['id'] ?? 0);
    if ($validNumId > 0) {
        $createdOffers[] = $validNumId;
    }
    $dbRow2 = $validNumId > 0
        ? $db->query("SELECT department_id, probation_period_months, notice_period_days, expiry_date FROM offer_letters WHERE id = $validNumId")->fetch(PDO::FETCH_ASSOC)
        : null;
    assertTrue(
        $resValidNum['status'] === 200
        && $validNumId > 0
        && (int)($dbRow2['department_id'] ?? 0) === $createdDeptId
        && (int)($dbRow2['probation_period_months'] ?? 0) === 6
        && (int)($dbRow2['notice_period_days'] ?? 0) === 30
        && ($dbRow2['expiry_date'] ?? '') === '2027-01-10',
        '2. Valid optional numeric and expiry_date values are preserved accurately',
        $resValidNum
    );

    // F & G. Invalid numeric value, deleted candidate, deleted job, and non-existent references fail cleanly without success
    $badInt = apiReq('POST', '/api/offer-letters', $superAdmin['token'], [
        'candidate_id' => $candId,
        'job_opening_id' => $jobId,
        'department_id' => 'abc',
        'designation' => 'Engineer',
        'salary_amount' => 50000,
        'offer_date' => '2026-12-28',
        'joining_date' => '2027-01-15',
    ]);
    $badCand = apiReq('POST', '/api/offer-letters', $superAdmin['token'], [
        'candidate_id' => $deletedCandId,
        'job_opening_id' => $jobId,
        'designation' => 'Engineer',
        'salary_amount' => 50000,
        'offer_date' => '2026-12-28',
        'joining_date' => '2027-01-15',
    ]);
    $badJob = apiReq('POST', '/api/offer-letters', $superAdmin['token'], [
        'candidate_id' => $candId,
        'job_opening_id' => $deletedJobId,
        'designation' => 'Engineer',
        'salary_amount' => 50000,
        'offer_date' => '2026-12-28',
        'joining_date' => '2027-01-15',
    ]);
    assertTrue(
        $badInt['status'] === 422
        && !isset($badInt['body']['id'])
        && $badCand['status'] === 422
        && !isset($badCand['body']['id'])
        && $badJob['status'] === 422
        && !isset($badJob['body']['id']),
        '3. Invalid numeric input and deleted candidate/job references return 422 JSON without inserting',
        ['badInt' => $badInt, 'badCand' => $badCand, 'badJob' => $badJob]
    );

    // H. Unauthorized roles remain denied (403)
    $rbacOk = true;
    foreach ([$mgr['token'], $emp['token'], $finAdmin['token']] as $tok) {
        $rPost = apiReq('POST', '/api/offer-letters', $tok, [
            'candidate_id' => $candId, 'job_opening_id' => $jobId, 'designation' => 'X',
            'salary_amount' => 50000, 'offer_date' => '2026-12-28', 'joining_date' => '2027-01-15',
        ]);
        $rGet = apiReq('GET', '/api/offer-letters', $tok);
        if ($rPost['status'] !== 403 || $rGet['status'] !== 403) {
            $rbacOk = false;
        }
    }
    assertTrue($rbacOk, '4. Manager, Employee, and Finance/Payroll Admin remain denied (403) on GET/POST /api/offer-letters');

    // 5. Onboarding dropdown filtering (?offer_status=Accepted and ?status=Accepted) & Draft block
    $statusOfferIds = [];
    foreach (['Accepted', 'Draft', 'Sent', 'Rejected', 'Withdrawn', 'Expired'] as $stName) {
        $db->prepare("INSERT INTO offer_letters (offer_code, candidate_id, job_opening_id, designation, offer_date, joining_date, salary_amount, salary_currency, salary_frequency, offer_status, created_by, created_at, updated_at) VALUES (?, ?, ?, 'Filter Eng', '2026-12-28', '2027-01-15', 60000, 'INR', 'Monthly', ?, ?, NOW(), NOW())")
            ->execute(["OFLT-$suffix-$stName", $candId, $jobId, $stName, $superAdmin['uid']]);
        $oid = (int)$db->lastInsertId();
        $createdOffers[] = $oid;
        $statusOfferIds[$stName] = $oid;
    }

    $accByOfferStatus = apiReq('GET', "/api/offer-letters?offer_status=Accepted&candidate_id=$candId", $hrExec['token']);
    $accByStatus      = apiReq('GET', "/api/offer-letters?status=Accepted&candidate_id=$candId", $hrExec['token']);
    $idsByOfferStatus = array_map('intval', array_column($accByOfferStatus['body']['data'] ?? [], 'id'));
    $idsByStatus      = array_map('intval', array_column($accByStatus['body']['data'] ?? [], 'id'));

    $draftOnb = apiReq('POST', '/api/onboarding', $hrExec['token'], ['offer_letter_id' => $statusOfferIds['Draft']]);
    $accOnb   = apiReq('POST', '/api/onboarding', $hrExec['token'], ['offer_letter_id' => $statusOfferIds['Accepted']]);
    $createdOnbId = (int)($accOnb['body']['id'] ?? ($accOnb['body']['data']['id'] ?? 0));
    if ($createdOnbId > 0) {
        $db->exec("DELETE FROM onboarding_checklist_items WHERE onboarding_id = $createdOnbId");
        $db->exec("DELETE FROM onboardings WHERE id = $createdOnbId");
    }

    assertTrue(
        $accByOfferStatus['status'] === 200
        && $accByStatus['status'] === 200
        && $idsByOfferStatus === [$statusOfferIds['Accepted']]
        && $idsByStatus === [$statusOfferIds['Accepted']]
        && in_array($draftOnb['status'], [400, 422], true)
        && in_array($accOnb['status'], [200, 201], true),
        '5. GET /api/offer-letters Accepted filter excludes Draft/Sent/Rejected/Withdrawn/Expired and onboarding blocks Draft',
        ['ids' => $idsByOfferStatus, 'draftOnb' => $draftOnb['status'], 'accOnb' => $accOnb['status']]
    );

    // 6. Department auto-binding, NULL-department display fallback, mismatched department rejection, and candidate_code in offer APIs
    $candListRes = apiReq('GET', '/api/candidates', $hrExec['token']);
    $candFound = null;
    foreach (($candListRes['body']['data'] ?? []) as $cItem) {
        if ((int)($cItem['id'] ?? 0) === $candId) {
            $candFound = $cItem;
            break;
        }
    }

    $db->exec("SET FOREIGN_KEY_CHECKS = 0");
    $db->prepare("INSERT INTO candidates (candidate_code, first_name, last_name, email, phone, source, job_opening_id, status, created_by, created_at, updated_at) VALUES (?, 'NoJob', 'Cand', ?, '9111111199', 'LinkedIn', 999999, 'Hired', ?, NOW(), NOW())")
        ->execute(["OCAN-$suffix-NJ", "ocandnj_$suffix@pearlotest.local", $superAdmin['uid']]);
    $noJobCandId = (int)$db->lastInsertId();
    $db->exec("SET FOREIGN_KEY_CHECKS = 1");
    $createdCands[] = $noJobCandId;
    $candListNoJobRes = apiReq('GET', '/api/candidates', $hrExec['token']);
    $noJobFound = null;
    foreach (($candListNoJobRes['body']['data'] ?? []) as $cItem) {
        if ((int)($cItem['id'] ?? 0) === $noJobCandId) {
            $noJobFound = $cItem;
            break;
        }
    }

    $badDeptRes = apiReq('POST', '/api/offer-letters', $hrExec['token'], [
        'candidate_id' => $candId,
        'job_opening_id' => $jobId,
        'department_id' => $createdDeptId + 99999,
        'designation' => 'Software Engineer',
        'salary_amount' => 75000,
        'offer_date' => '2026-12-28',
        'joining_date' => '2027-01-15',
    ]);

    // Legacy NULL-department offer row: API must resolve job opening department without modifying DB
    $db->prepare("INSERT INTO offer_letters (offer_code, candidate_id, job_opening_id, department_id, designation, offer_date, joining_date, salary_amount, salary_currency, salary_frequency, offer_status, created_by, created_at, updated_at) VALUES (?, ?, ?, NULL, 'Legacy Eng', '2026-12-28', '2027-01-15', 70000, 'INR', 'Monthly', 'Draft', ?, NOW(), NOW())")
        ->execute(["OFF-NULLD-$suffix", $candId, $jobId, $superAdmin['uid']]);
    $nullDeptOfferId = (int)$db->lastInsertId();
    $createdOffers[] = $nullDeptOfferId;

    $nullDeptDetail = apiReq('GET', "/api/offer-letters/$nullDeptOfferId", $hrExec['token']);
    $nullDeptList = apiReq('GET', '/api/offer-letters', $hrExec['token']);
    $nullDeptListRow = null;
    foreach (($nullDeptList['body']['data'] ?? []) as $oItem) {
        if ((int)($oItem['id'] ?? 0) === $nullDeptOfferId) {
            $nullDeptListRow = $oItem;
            break;
        }
    }
    $storedNullDept = $db->query("SELECT department_id FROM offer_letters WHERE id = $nullDeptOfferId")->fetchColumn();

    assertTrue(
        $candListRes['status'] === 200
        && ($candFound['full_name'] ?? '') === 'Offer Candidate'
        && (int)($candFound['job_opening']['department_id'] ?? 0) === $createdDeptId
        && (int)($candFound['job_opening']['department']['id'] ?? 0) === $createdDeptId
        && !empty($candFound['job_opening']['department']['name'])
        && $candListNoJobRes['status'] === 200
        && $noJobFound !== null
        && $noJobFound['job_opening'] === null
        && $badDeptRes['status'] === 422
        && $nullDeptDetail['status'] === 200
        && (int)($nullDeptDetail['body']['data']['department']['id'] ?? 0) === $createdDeptId
        && !empty($nullDeptDetail['body']['data']['department']['name'])
        && ($nullDeptDetail['body']['data']['candidate']['candidate_code'] ?? '') === "OCAN-$suffix"
        && ($nullDeptListRow['candidate']['candidate_code'] ?? '') === "OCAN-$suffix"
        && (int)($nullDeptListRow['department']['id'] ?? 0) === $createdDeptId
        && $storedNullDept === null,
        '6. Candidates include job_opening department, offer APIs return candidate_code & fallback department without mutating NULL DB rows, and invalid department is rejected'
    );
} finally {
    proc_terminate($serverProc);
    @unlink($routerScript);
    @unlink($tmpDir . '/out.log');
    @unlink($tmpDir . '/err.log');
    @rmdir($tmpDir);

    if (!empty($createdOffers)) {
        $db->exec("DELETE FROM offer_letters WHERE id IN (" . implode(',', array_map('intval', $createdOffers)) . ")");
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
