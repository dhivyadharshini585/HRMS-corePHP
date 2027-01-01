<?php
declare(strict_types=1);

/**
 * RecruitmentOnboardingAndAiSecurityTest.php
 *
 * Stage M8-B1: Verifies granular RBAC & Manager interviewer scoping across
 * routes_recruitment.php, routes_onboarding.php, routes_candidates_ai.php,
 * and routes_reports.php (/api/reports/recruitment/*).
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
            ? ' | status=' . ($debugRes['status'] ?? '?') . ' body=' . substr(json_encode($debugRes['body'] ?? null), 0, 260)
            : '';
        echo "FAIL [$label]$extra\n";
    }
}

$port = 18130;
$tmpDir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'hrms_m8_rec_' . uniqid();
@mkdir($tmpDir, 0777, true);
$routerScript = $tmpDir . DIRECTORY_SEPARATOR . 'router.php';

$cfg = [
    'host'       => $dbHost,
    'port'       => $dbPort,
    'db'         => $testDbName,
    'user'       => $dbUser,
    'pass'       => $dbPass,
    'backendDir' => $backendDir,
    'bridgeFile' => __DIR__ . '/TestConnectionBridge.php',
];

$routerCode = '<?php
$cfg = ' . var_export($cfg, true) . ';
putenv("MAIL_DRIVER=log");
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

function apiReq(string $method, string $path, string $token, $body = null): array {
    global $port;
    $url = "http://127.0.0.1:$port$path";
    $headers = "Authorization: Bearer $token\r\nAccept: application/json\r\n";
    $content = null;
    if ($body !== null) {
        $headers .= "Content-Type: application/json\r\n";
        $content = json_encode($body);
    }
    $ctx = stream_context_create([
        'http' => [
            'method'        => $method,
            'header'        => $headers,
            'content'       => $content,
            'ignore_errors' => true,
            'timeout'       => 15,
        ],
    ]);
    $raw = @file_get_contents($url, false, $ctx);
    $status = 0;
    if (!empty($http_response_header[0]) && preg_match('/\s(\d{3})\s/', $http_response_header[0], $m)) {
        $status = (int)$m[1];
    }
    $decoded = is_string($raw) ? json_decode($raw, true) : null;
    return [
        'status'  => $status,
        'body'    => $decoded ?? $raw,
        'raw'     => $raw,
        'headers' => $http_response_header ?? [],
    ];
}

function apiUpload(string $path, string $token, string $fieldName, string $filename, string $contentType, string $binaryBody): array {
    global $port;
    $url = "http://127.0.0.1:$port$path";
    $boundary = '----HrmsTestBoundary' . bin2hex(random_bytes(8));
    $payload = "--$boundary\r\n"
        . "Content-Disposition: form-data; name=\"$fieldName\"; filename=\"$filename\"\r\n"
        . "Content-Type: $contentType\r\n\r\n"
        . $binaryBody . "\r\n"
        . "--$boundary--\r\n";
    $ctx = stream_context_create([
        'http' => [
            'method'        => 'POST',
            'header'        => "Authorization: Bearer $token\r\nAccept: application/json\r\nContent-Type: multipart/form-data; boundary=$boundary\r\n",
            'content'       => $payload,
            'ignore_errors' => true,
            'timeout'       => 20,
        ],
    ]);
    $raw = @file_get_contents($url, false, $ctx);
    $status = 0;
    if (!empty($http_response_header[0]) && preg_match('/\s(\d{3})\s/', $http_response_header[0], $m)) {
        $status = (int)$m[1];
    }
    $decoded = is_string($raw) ? json_decode($raw, true) : null;
    return [
        'status'  => $status,
        'body'    => $decoded ?? $raw,
        'raw'     => $raw,
        'headers' => $http_response_header ?? [],
    ];
}

$suffix = 'M8REC_' . time();
$createdUsers = [];
$createdEmps = [];
$createdJobs = [];
$createdCandidates = [];
$createdInterviews = [];
$createdFeedbacks = [];
$createdOffers = [];
$createdOnboardings = [];
$baseDeptId = null;
$baseDesigId = null;

try {
    $db->exec("INSERT INTO departments (name, description, created_at, updated_at) VALUES ('M8 Dept $suffix', 'Temp', NOW(), NOW())");
    $baseDeptId = (int)$db->lastInsertId();
    $db->exec("INSERT INTO designations (title, description, created_at, updated_at) VALUES ('M8 Desig $suffix', 'Temp', NOW(), NOW())");
    $baseDesigId = (int)$db->lastInsertId();

    $roleIds = [];
    foreach (['Super Admin', 'HR Admin', 'HR Executive', 'Manager', 'Employee', 'Finance/Payroll Admin'] as $rName) {
        $st = $db->prepare("SELECT id FROM roles WHERE name = ? LIMIT 1");
        $st->execute([$rName]);
        $rid = (int)$st->fetchColumn();
        if ($rid <= 0) throw new RuntimeException("Missing role $rName");
        $roleIds[$rName] = $rid;
    }

    $createUser = function (string $roleName, string $code, string $first, string $last, ?int $managerId, bool $linkEmp = true) use ($db, $roleIds, $baseDeptId, $baseDesigId, $suffix, &$createdUsers, &$createdEmps): array {
        $email = strtolower($code) . ".$suffix@test.local";
        $pwd = password_hash('TestPass123!', PASSWORD_BCRYPT);
        $uStmt = $db->prepare("INSERT INTO users (name, email, password, created_at, updated_at) VALUES (?, ?, ?, NOW(), NOW())");
        $uStmt->execute(["$first $last", $email, $pwd]);
        $uid = (int)$db->lastInsertId();
        $createdUsers[] = $uid;

        $mhr = $db->prepare("INSERT INTO model_has_roles (role_id, model_type, model_id) VALUES (?, 'App\\\\Models\\\\User', ?)");
        $mhr->execute([$roleIds[$roleName], $uid]);

        $eid = 0;
        if ($linkEmp) {
            $eStmt = $db->prepare("INSERT INTO employees (user_id, employee_code, first_name, last_name, email, department_id, designation_id, manager_id, employment_status, date_of_joining, created_at, updated_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, 'Active', CURDATE(), NOW(), NOW())");
            $eStmt->execute([$uid, "$code-$suffix", $first, $last, $email, $baseDeptId, $baseDesigId, $managerId]);
            $eid = (int)$db->lastInsertId();
            $createdEmps[] = $eid;
        }
        return ['user_id' => $uid, 'emp_id' => $eid, 'email' => $email, 'token' => Auth::generateToken($uid)];
    };

    $superAdmin = $createUser('Super Admin', 'M8SA', 'M8Super', 'Admin', null);
    $hrAdmin    = $createUser('HR Admin', 'M8HRA', 'M8Hr', 'Admin', $superAdmin['emp_id']);
    $hrAdminB   = $createUser('HR Admin', 'M8HRB', 'M8Hr', 'AdminB', $superAdmin['emp_id']);
    $zeroHra    = $createUser('HR Admin', 'M8ZHRA', 'M8Zero', 'Hra', $superAdmin['emp_id']);
    $unlinkedHra = $createUser('HR Admin', 'M8UHRA', 'M8Unlinked', 'Hra', null, false);
    $hrExec     = $createUser('HR Executive', 'M8HRE', 'M8Hr', 'Exec', $hrAdmin['emp_id']);
    $hrExecB    = $createUser('HR Executive', 'M8HREB', 'M8Hr', 'ExecB', $hrAdminB['emp_id']);
    $zeroHre    = $createUser('HR Executive', 'M8ZHRE', 'M8Zero', 'Hre', $hrAdmin['emp_id']);
    $unlinkedHre = $createUser('HR Executive', 'M8UHRE', 'M8Unlinked', 'Hre', null, false);
    $mgrA       = $createUser('Manager', 'M8MGRA', 'M8Mgr', 'A', $hrExec['emp_id']);
    $subMgrA    = $createUser('Manager', 'M8SMGRA', 'M8SubMgr', 'A', $mgrA['emp_id']);
    $indEmpA    = $createUser('Employee', 'M8EMPA', 'M8IndEmp', 'A', $subMgrA['emp_id']);
    $zeroMgr    = $createUser('Manager', 'M8ZMGR', 'M8ZeroMgr', 'Z', $hrAdmin['emp_id']);
    $unlinkedMgr = $createUser('Manager', 'M8UMGR', 'M8UnlinkedMgr', 'U', null, false);
    $mgrB       = $createUser('Manager', 'M8MGRB', 'M8Mgr', 'B', $hrExecB['emp_id']);
    $finAdmin   = $createUser('Finance/Payroll Admin', 'M8FIN', 'M8Fin', 'Admin', $superAdmin['emp_id']);

    // Seed Job, Candidate, Interviews, Offer, Onboarding directly via SQL
    $jobStmt = $db->prepare("INSERT INTO job_openings (job_code, title, department_id, designation_id, location, description, requirements, status, created_by, created_at, updated_at) VALUES (?, ?, ?, ?, 'Remote', 'Test', 'Test', 'Open', ?, NOW(), NOW())");
    $jobStmt->execute(["JOB-$suffix", "M8 Engineer $suffix", $baseDeptId, $baseDesigId, $hrAdmin['user_id']]);
    $jobId = (int)$db->lastInsertId();
    $createdJobs[] = $jobId;

    $candStmt = $db->prepare("INSERT INTO candidates (candidate_code, job_opening_id, first_name, last_name, email, phone, ai_match_score, created_by, created_at, updated_at) VALUES (?, ?, 'Cand', ?, ?, '9999999999', 77, ?, NOW(), NOW())");
    $candStmt->execute(["CAND-$suffix", $jobId, $suffix, "cand.$suffix@test.local", $hrAdmin['user_id']]);
    $candId = (int)$db->lastInsertId();
    $createdCandidates[] = $candId;

    $makeInterview = function (int $interviewerEmpId, string $status) use ($db, $candId, $jobId, $hrAdmin, &$createdInterviews): int {
        $st = $db->prepare("INSERT INTO interviews (candidate_id, job_opening_id, interviewer_employee_id, interview_round, interview_type, scheduled_at, status, created_by, created_at, updated_at) VALUES (?, ?, ?, 1, 'Technical', NOW(), ?, ?, NOW(), NOW())");
        $st->execute([$candId, $jobId, $interviewerEmpId, $status, $hrAdmin['user_id']]);
        $iid = (int)$db->lastInsertId();
        $createdInterviews[] = $iid;
        return $iid;
    };

    $intMgrACompleted  = $makeInterview($mgrA['emp_id'], 'Completed');
    $intMgrAScheduled  = $makeInterview($mgrA['emp_id'], 'Scheduled');
    $intDirectRep      = $makeInterview($subMgrA['emp_id'], 'Completed');
    $intIndirectRep    = $makeInterview($indEmpA['emp_id'], 'Completed');
    $intMgrB           = $makeInterview($mgrB['emp_id'], 'Completed');
    $intZeroMgr        = $makeInterview($zeroMgr['emp_id'], 'Completed');
    $intHrAdminA       = $makeInterview($hrAdmin['emp_id'], 'Completed');
    $intHrExecA        = $makeInterview($hrExec['emp_id'], 'Completed');
    $intHrExecB        = $makeInterview($hrExecB['emp_id'], 'Completed');
    $intZeroHra        = $makeInterview($zeroHra['emp_id'], 'Completed');
    $intZeroHre        = $makeInterview($zeroHre['emp_id'], 'Completed');

    // Seed feedback on direct, indirect, and MgrB interviews
    $seedFeedback = function (int $interviewId, int $interviewerEmpId, string $rec) use ($db, &$createdFeedbacks): void {
        $st = $db->prepare("INSERT INTO interview_feedback (interview_id, interviewer_employee_id, overall_rating, recommendation, comments, submitted_at, created_at, updated_at) VALUES (?, ?, 4, ?, 'Initial feedback', NOW(), NOW(), NOW())");
        $st->execute([$interviewId, $interviewerEmpId, $rec]);
        $createdFeedbacks[] = (int)$db->lastInsertId();
    };
    $seedFeedback($intDirectRep, $subMgrA['emp_id'], 'Hire');
    $seedFeedback($intIndirectRep, $indEmpA['emp_id'], 'Hold');
    $seedFeedback($intMgrB, $mgrB['emp_id'], 'Hold');

    // Seed Offer Letter & Onboarding directly via SQL
    $offerStmt = $db->prepare("INSERT INTO offer_letters (offer_code, candidate_id, job_opening_id, department_id, designation, work_location, offer_date, joining_date, salary_amount, offer_status, created_by, created_at, updated_at) VALUES (?, ?, ?, ?, 'Engineer', 'Remote', CURDATE(), DATE_ADD(CURDATE(), INTERVAL 14 DAY), 100000, 'Sent', ?, NOW(), NOW())");
    $offerStmt->execute(["OFR-$suffix", $candId, $jobId, $baseDeptId, $hrAdmin['user_id']]);
    $offerId = (int)$db->lastInsertId();
    $createdOffers[] = $offerId;

    $onbStmt = $db->prepare("INSERT INTO onboardings (candidate_id, offer_letter_id, joining_date, status, it_account_status, laptop_allocation_status, started_at, created_by, created_at, updated_at) VALUES (?, ?, DATE_ADD(CURDATE(), INTERVAL 14 DAY), 'In Progress', 'Pending', 'Pending', NOW(), ?, NOW(), NOW())");
    $onbStmt->execute([$candId, $offerId, $hrAdmin['user_id']]);
    $onbId = (int)$db->lastInsertId();
    $createdOnboardings[] = $onbId;

    // ---------------------------------------------------------
    // 1-5: Manager Interview Viewing Scope
    // ---------------------------------------------------------
    $mgrList = apiReq('GET', '/api/interviews', $mgrA['token']);
    $mgrListIds = array_map(fn($r) => (int)$r['id'], $mgrList['body']['data'] ?? []);
    assertTrue(
        $mgrList['status'] === 200
        && in_array($intMgrACompleted, $mgrListIds, true)
        && in_array($intDirectRep, $mgrListIds, true)
        && in_array($intIndirectRep, $mgrListIds, true)
        && !in_array($intMgrB, $mgrListIds, true)
        && !in_array($intZeroMgr, $mgrListIds, true),
        '1-4. Manager GET /api/interviews includes own, direct, indirect reportees and excludes unrelated interviews',
        $mgrList
    );

    $dOwn = apiReq('GET', "/api/interviews/$intMgrACompleted", $mgrA['token']);
    $dDir = apiReq('GET', "/api/interviews/$intDirectRep", $mgrA['token']);
    $dInd = apiReq('GET', "/api/interviews/$intIndirectRep", $mgrA['token']);
    $dUnr = apiReq('GET', "/api/interviews/$intMgrB", $mgrA['token']);
    assertTrue(
        $dOwn['status'] === 200 && $dDir['status'] === 200 && $dInd['status'] === 200 && $dUnr['status'] === 403,
        '5. Manager GET /api/interviews/{id} allows own/direct/indirect (200) and blocks unrelated (403)',
        $dUnr
    );

    $zList = apiReq('GET', '/api/interviews', $zeroMgr['token']);
    $zIds = array_map(fn($r) => (int)$r['id'], $zList['body']['data'] ?? []);
    $uList = apiReq('GET', '/api/interviews', $unlinkedMgr['token']);
    $uDetail = apiReq('GET', "/api/interviews/$intMgrACompleted", $unlinkedMgr['token']);
    assertTrue(
        $zList['status'] === 200 && $zIds === [$intZeroMgr]
        && $uList['status'] === 200 && empty($uList['body']['data'])
        && $uDetail['status'] === 403,
        '5b. Zero-reportee Manager sees own interview only; unlinked Manager fails closed',
        $zList
    );

    // ---------------------------------------------------------
    // 6-12: Manager Interview Feedback Permissions & Anti-Spoofing
    // ---------------------------------------------------------
    $fbDir = apiReq('GET', "/api/interviews/$intDirectRep/feedback", $mgrA['token']);
    $fbInd = apiReq('GET', "/api/interviews/$intIndirectRep/feedback", $mgrA['token']);
    $fbUnr = apiReq('GET', "/api/interviews/$intMgrB/feedback", $mgrA['token']);
    assertTrue(
        $fbDir['status'] === 200 && $fbInd['status'] === 200 && $fbUnr['status'] === 403,
        '6. Manager GET feedback allowed for direct/indirect reportees (200) and blocked for unrelated (403)',
        $fbUnr
    );

    $fbIncomplete = apiReq('POST', "/api/interviews/$intMgrAScheduled/feedback", $mgrA['token'], [
        'overall_rating' => 5,
        'recommendation' => 'Hire',
    ]);
    $schedStatus = $db->query("SELECT status FROM interviews WHERE id = $intMgrAScheduled")->fetchColumn();
    assertTrue(
        $fbIncomplete['status'] === 400 && $schedStatus === 'Scheduled',
        '7a. Manager cannot submit feedback on incomplete interview (400) and status remains Scheduled',
        $fbIncomplete
    );

    $fbOwnPost = apiReq('POST', "/api/interviews/$intMgrACompleted/feedback", $mgrA['token'], [
        'interviewer_employee_id' => $mgrB['emp_id'], // spoof attempt
        'overall_rating' => 5,
        'recommendation' => 'Hire',
        'comments' => 'Great candidate',
    ]);
    $fbRow = $db->query("SELECT id, interviewer_employee_id FROM interview_feedback WHERE interview_id = $intMgrACompleted AND deleted_at IS NULL")->fetch();
    if (!empty($fbRow['id'])) $createdFeedbacks[] = (int)$fbRow['id'];
    assertTrue(
        $fbOwnPost['status'] === 200 && (int)($fbRow['interviewer_employee_id'] ?? 0) === $mgrA['emp_id'],
        '7b & 9. Manager submits feedback on own completed interview (200) and spoofed interviewer_employee_id is ignored',
        $fbOwnPost
    );

    $fbRepPost = apiReq('POST', "/api/interviews/$intDirectRep/feedback", $mgrA['token'], [
        'overall_rating' => 2,
        'recommendation' => 'Reject',
    ]);
    assertTrue(
        $fbRepPost['status'] === 403,
        '8. Manager cannot submit feedback for reportee interview (403)',
        $fbRepPost
    );

    $fbOwnPut = apiReq('PUT', "/api/interviews/$intMgrACompleted/feedback", $mgrA['token'], [
        'comments' => 'Updated by assigned manager',
    ]);
    $fbRepPut = apiReq('PUT', "/api/interviews/$intDirectRep/feedback", $mgrA['token'], [
        'comments' => 'Hijacked by upper manager',
    ]);
    $repRec = $db->query("SELECT comments FROM interview_feedback WHERE interview_id = $intDirectRep AND deleted_at IS NULL")->fetchColumn();
    assertTrue(
        $fbOwnPut['status'] === 200 && $fbRepPut['status'] === 403 && $repRec === 'Initial feedback',
        '10 & 11. Manager edits own feedback (200), blocked from editing reportee feedback (403)',
        $fbRepPut
    );

    $fbDel = apiReq('DELETE', "/api/interviews/$intMgrACompleted/feedback", $mgrA['token']);
    assertTrue($fbDel['status'] === 403, '12. Manager cannot delete feedback (403)', $fbDel);

    // ---------------------------------------------------------
    // 13-15: Manager Denied All Other Recruitment, Onboarding, AI & Reports
    // ---------------------------------------------------------
    $mgrCreateInt = apiReq('POST', '/api/interviews', $mgrA['token'], ['candidate_id' => $candId, 'job_opening_id' => $jobId, 'interviewer_employee_id' => $mgrA['emp_id'], 'scheduled_at' => date('Y-m-d H:i:s')]);
    $mgrEditInt   = apiReq('PUT', "/api/interviews/$intMgrACompleted", $mgrA['token'], ['status' => 'Cancelled']);
    $mgrDelInt    = apiReq('DELETE', "/api/interviews/$intMgrACompleted", $mgrA['token']);
    assertTrue(
        $mgrCreateInt['status'] === 403 && $mgrEditInt['status'] === 403 && $mgrDelInt['status'] === 403,
        '13. Manager denied POST/PUT/DELETE /api/interviews (403)',
        $mgrCreateInt
    );

    $mgrDeniedEndpoints = [
        ['GET', '/api/job-openings'],
        ['POST', '/api/job-openings'],
        ['GET', "/api/job-openings/$jobId"],
        ['GET', '/api/candidates'],
        ['GET', "/api/candidates/$candId"],
        ['PATCH', "/api/candidates/$candId/status"],
        ['GET', "/api/candidates/$candId/resume"],
        ['GET', '/api/offer-letters'],
        ['GET', "/api/offer-letters/$offerId"],
        ['PATCH', "/api/offer-letters/$offerId/accept"],
        ['GET', '/api/onboarding'],
        ['GET', "/api/onboarding/$onbId"],
        ['POST', "/api/onboarding/$onbId/create-employee"],
        ['POST', "/api/candidates/$candId/ai-screen"],
    ];
    $allMgr403 = true;
    $badEndpoint = null;
    foreach ($mgrDeniedEndpoints as [$m, $p]) {
        $r = apiReq($m, $p, $mgrA['token'], ['status' => 'Hired']);
        if ($r['status'] !== 403) {
            $allMgr403 = false;
            $badEndpoint = ['endpoint' => "$m $p", 'res' => $r];
            break;
        }
    }
    $scoreAfterMgr = (int)$db->query("SELECT ai_match_score FROM candidates WHERE id = $candId")->fetchColumn();
    assertTrue(
        $allMgr403 && $scoreAfterMgr === 77,
        '14. Manager denied jobs, candidates, resumes, offer letters, onboarding, and AI screen (403); AI score unchanged',
        $badEndpoint
    );

    $reportPaths = [
        '/api/reports/recruitment/applications',
        '/api/reports/recruitment/shortlisted',
        '/api/reports/recruitment/interviews',
        '/api/reports/recruitment/selected',
        '/api/reports/recruitment/time-to-hire',
        '/api/reports/recruitment/hiring-cost',
    ];
    $allReports403 = true;
    foreach ($reportPaths as $rp) {
        if (apiReq('GET', $rp, $mgrA['token'])['status'] !== 403) {
            $allReports403 = false;
            break;
        }
    }
    assertTrue($allReports403, '15. Manager denied all 6 recruitment reports (403)');

    // ---------------------------------------------------------
    // 16: Employee & Finance/Payroll Admin Denied Everything
    // ---------------------------------------------------------
    $nonRecDenied = true;
    $nonRecBad = null;
    foreach ([$indEmpA['token'], $finAdmin['token']] as $tok) {
        foreach ([
            ['GET', '/api/interviews'],
            ['GET', "/api/interviews/$intIndirectRep"],
            ['GET', "/api/interviews/$intIndirectRep/feedback"],
            ['POST', "/api/interviews/$intIndirectRep/feedback"],
            ['GET', '/api/candidates'],
            ['GET', '/api/onboarding'],
            ['POST', "/api/candidates/$candId/ai-screen"],
            ['GET', '/api/reports/recruitment/applications'],
        ] as [$m, $p]) {
            $r = apiReq($m, $p, $tok, ['overall_rating' => 1, 'recommendation' => 'Reject']);
            if ($r['status'] !== 403) {
                $nonRecDenied = false;
                $nonRecBad = $r;
                break 2;
            }
        }
    }
    assertTrue($nonRecDenied, '16. Employee and Finance/Payroll Admin denied all recruitment, interview, onboarding, AI, and report endpoints (403)', $nonRecBad);

    // ---------------------------------------------------------
    // 17: HR Executive Preserves 25 Permissions + Delete/Complete Restrictions
    // ---------------------------------------------------------
    $hreJobsGet    = apiReq('GET', '/api/job-openings', $hrExec['token']);
    $hreJobsDel    = apiReq('DELETE', "/api/job-openings/$jobId", $hrExec['token']);
    $hreCandDel    = apiReq('DELETE', "/api/candidates/$candId", $hrExec['token']);
    $hreIntGet     = apiReq('GET', "/api/interviews/$intDirectRep", $hrExec['token']);
    $hreIntDel     = apiReq('DELETE', "/api/interviews/$intDirectRep", $hrExec['token']);
    $hreFbDel      = apiReq('DELETE', "/api/interviews/$intDirectRep/feedback", $hrExec['token']);
    $hreOfferDel   = apiReq('DELETE', "/api/offer-letters/$offerId", $hrExec['token']);
    $hreOnbGet     = apiReq('GET', "/api/onboarding/$onbId", $hrExec['token']);
    $hreOnbComp    = apiReq('PUT', "/api/onboarding/$onbId/complete", $hrExec['token']);
    $hreRepGet     = apiReq('GET', '/api/reports/recruitment/applications', $hrExec['token']);
    $hreAi         = apiReq('POST', '/api/candidates/99999999/ai-screen', $hrExec['token']);
    assertTrue(
        $hreJobsGet['status'] === 200 && $hreIntGet['status'] === 200 && $hreOnbGet['status'] === 200 && $hreRepGet['status'] === 200
        && $hreAi['status'] === 404,
        '17a. HR Executive preserves view, report, and AI access (passes auth to 404 lookup)',
        $hreAi
    );
    assertTrue(
        $hreJobsDel['status'] === 403 && $hreCandDel['status'] === 403 && $hreIntDel['status'] === 403
        && $hreFbDel['status'] === 403 && $hreOfferDel['status'] === 403 && $hreOnbComp['status'] === 403,
        '17b. HR Executive remains denied on delete & onboarding complete (403)',
        $hreOnbComp
    );

    // ---------------------------------------------------------
    // 18: HR Admin & Super Admin Full Access Preserved
    // ---------------------------------------------------------
    $saRep   = apiReq('GET', '/api/reports/recruitment/applications', $superAdmin['token']);
    $saList  = apiReq('GET', '/api/interviews', $superAdmin['token']);
    $saListIds = array_map(fn($r) => (int)$r['id'], $saList['body']['data'] ?? []);
    $saFbDel = apiReq('DELETE', "/api/interviews/$intMgrB/feedback", $superAdmin['token']);
    assertTrue(
        $saRep['status'] === 200 && $saFbDel['status'] === 200
        && in_array($intHrAdminA, $saListIds, true) && in_array($intHrExecB, $saListIds, true) && in_array($intMgrB, $saListIds, true),
        '18. HR Admin & Super Admin preserve full access including org-wide interviews and feedback delete (200)',
        $saFbDel
    );

    $saIntDetail = apiReq('GET', "/api/interviews/$intHrAdminA", $superAdmin['token']);
    $saIntListRow = null;
    foreach (($saList['body']['data'] ?? []) as $ir) {
        if ((int)($ir['id'] ?? 0) === $intHrAdminA) {
            $saIntListRow = $ir;
            break;
        }
    }
    assertTrue(
        $saIntDetail['status'] === 200
        && !empty($saIntListRow['candidate']['full_name'])
        && !empty($saIntListRow['candidate']['candidate_code'])
        && !empty($saIntListRow['candidate']['email'])
        && ($saIntDetail['body']['data']['candidate']['full_name'] ?? '') === ($saIntListRow['candidate']['full_name'] ?? '')
        && ($saIntDetail['body']['data']['candidate']['candidate_code'] ?? '') === ($saIntListRow['candidate']['candidate_code'] ?? '')
        && ($saIntDetail['body']['data']['candidate']['email'] ?? '') === ($saIntListRow['candidate']['email'] ?? ''),
        '18b. GET /api/interviews and GET /api/interviews/{id} return candidate full_name, candidate_code, and email'
    );

    // ---------------------------------------------------------
    // 19-21: HR Executive Interview & Feedback Hierarchy Isolation
    // ---------------------------------------------------------
    $hreList = apiReq('GET', '/api/interviews', $hrExec['token']);
    $hreListIds = array_map(fn($r) => (int)$r['id'], $hreList['body']['data'] ?? []);
    assertTrue(
        $hreList['status'] === 200
        && in_array($intHrExecA, $hreListIds, true)
        && in_array($intMgrACompleted, $hreListIds, true)
        && in_array($intDirectRep, $hreListIds, true)
        && in_array($intIndirectRep, $hreListIds, true)
        && !in_array($intHrExecB, $hreListIds, true)
        && !in_array($intMgrB, $hreListIds, true)
        && !in_array($intZeroMgr, $hreListIds, true),
        '19. HR Executive GET /api/interviews scoped to self + direct/indirect reportees (excludes HRE B, Mgr B, ZeroMgr)',
        $hreList
    );

    $hreOutDetail = apiReq('GET', "/api/interviews/$intHrExecB", $hrExec['token']);
    $hreOutMgr    = apiReq('GET', "/api/interviews/$intMgrB", $hrExec['token']);
    $hreOutFb     = apiReq('GET', "/api/interviews/$intMgrB/feedback", $hrExec['token']);
    $hreInFb      = apiReq('GET', "/api/interviews/$intIndirectRep/feedback", $hrExec['token']);
    $zhreList     = apiReq('GET', '/api/interviews', $zeroHre['token']);
    $zhreIds      = array_map(fn($r) => (int)$r['id'], $zhreList['body']['data'] ?? []);
    $uhreList     = apiReq('GET', '/api/interviews', $unlinkedHre['token']);
    $uhreDetail   = apiReq('GET', "/api/interviews/$intHrExecA", $unlinkedHre['token']);
    assertTrue(
        $hreOutDetail['status'] === 403 && $hreOutMgr['status'] === 403 && $hreOutFb['status'] === 403
        && $hreInFb['status'] === 200
        && $zhreList['status'] === 200 && $zhreIds === [$intZeroHre]
        && $uhreList['status'] === 200 && empty($uhreList['body']['data'])
        && $uhreDetail['status'] === 403,
        '20. HR Executive detail/feedback IDOR blocked (403); zero-reportee sees self only; unlinked fails closed',
        $hreOutDetail
    );

    $hreSchedIn  = apiReq('POST', '/api/interviews', $hrExec['token'], [
        'candidate_id' => $candId, 'job_opening_id' => $jobId, 'interviewer_employee_id' => $indEmpA['emp_id'],
        'scheduled_at' => date('Y-m-d H:i:s', strtotime('+1 day')),
    ]);
    $newHreIntId = (int)($hreSchedIn['body']['id'] ?? 0);
    if ($newHreIntId > 0) $createdInterviews[] = $newHreIntId;
    $hreSchedOut = apiReq('POST', '/api/interviews', $hrExec['token'], [
        'candidate_id' => $candId, 'job_opening_id' => $jobId, 'interviewer_employee_id' => $mgrB['emp_id'],
        'scheduled_at' => date('Y-m-d H:i:s', strtotime('+1 day')),
    ]);
    $hreUpdOut = apiReq('PUT', "/api/interviews/$intMgrB", $hrExec['token'], ['status' => 'Cancelled']);
    $hreUpdMoveOut = apiReq('PUT', "/api/interviews/$newHreIntId", $hrExec['token'], ['interviewer_employee_id' => $mgrB['emp_id']]);
    $hreFbPostOut = apiReq('POST', "/api/interviews/$intMgrB/feedback", $hrExec['token'], ['overall_rating' => 5, 'recommendation' => 'Hire']);
    $hreFbPutIn   = apiReq('PUT', "/api/interviews/$intIndirectRep/feedback", $hrExec['token'], ['comments' => 'HRE hierarchy edit']);
    $hreFbPutOut  = apiReq('PUT', "/api/interviews/$intMgrB/feedback", $hrExec['token'], ['comments' => 'HRE cross-hierarchy hijack']);
    assertTrue(
        $hreSchedIn['status'] === 200 && $hreSchedOut['status'] === 403
        && $hreUpdOut['status'] === 403 && $hreUpdMoveOut['status'] === 403
        && $hreFbPostOut['status'] === 403 && $hreFbPutIn['status'] === 200 && $hreFbPutOut['status'] === 403,
        '21. HR Executive interview create/update & feedback create/update scoped to own hierarchy (403 outside)',
        $hreUpdMoveOut
    );

    // ---------------------------------------------------------
    // 22-24: HR Admin Interview & Feedback Hierarchy Isolation
    // ---------------------------------------------------------
    $hraList = apiReq('GET', '/api/interviews', $hrAdmin['token']);
    $hraListIds = array_map(fn($r) => (int)$r['id'], $hraList['body']['data'] ?? []);
    assertTrue(
        $hraList['status'] === 200
        && in_array($intHrAdminA, $hraListIds, true)
        && in_array($intHrExecA, $hraListIds, true)
        && in_array($intIndirectRep, $hraListIds, true)
        && in_array($intZeroMgr, $hraListIds, true)
        && !in_array($intHrExecB, $hraListIds, true)
        && !in_array($intMgrB, $hraListIds, true),
        '22. HR Admin GET /api/interviews scoped to own + reportees (excludes HR Admin B hierarchy)',
        $hraList
    );

    $hraOutDetail = apiReq('GET', "/api/interviews/$intHrExecB", $hrAdmin['token']);
    $hraOutFb     = apiReq('GET', "/api/interviews/$intHrExecB/feedback", $hrAdmin['token']);
    $zhraList     = apiReq('GET', '/api/interviews', $zeroHra['token']);
    $zhraIds      = array_map(fn($r) => (int)$r['id'], $zhraList['body']['data'] ?? []);
    $uhraList     = apiReq('GET', '/api/interviews', $unlinkedHra['token']);
    $uhraDetail   = apiReq('GET', "/api/interviews/$intHrAdminA", $unlinkedHra['token']);
    assertTrue(
        $hraOutDetail['status'] === 403 && $hraOutFb['status'] === 403
        && $zhraList['status'] === 200 && $zhraIds === [$intZeroHra]
        && $uhraList['status'] === 200 && empty($uhraList['body']['data'])
        && $uhraDetail['status'] === 403,
        '23. HR Admin detail/feedback IDOR blocked (403); zero-reportee sees self only; unlinked fails closed',
        $hraOutDetail
    );

    $hraSchedOut = apiReq('POST', '/api/interviews', $hrAdmin['token'], [
        'candidate_id' => $candId, 'job_opening_id' => $jobId, 'interviewer_employee_id' => $hrExecB['emp_id'],
        'scheduled_at' => date('Y-m-d H:i:s', strtotime('+1 day')),
    ]);
    $hraUpdOut   = apiReq('PUT', "/api/interviews/$intHrExecB", $hrAdmin['token'], ['status' => 'Cancelled']);
    $hraDelOut   = apiReq('DELETE', "/api/interviews/$intHrExecB", $hrAdmin['token']);
    $hraFbDelOut = apiReq('DELETE', "/api/interviews/$intMgrB/feedback", $hrAdmin['token']);
    $hraFbDelIn  = apiReq('DELETE', "/api/interviews/$intIndirectRep/feedback", $hrAdmin['token']);
    assertTrue(
        $hraSchedOut['status'] === 403 && $hraUpdOut['status'] === 403
        && $hraDelOut['status'] === 403 && $hraFbDelOut['status'] === 403
        && $hraFbDelIn['status'] === 200,
        '24. HR Admin interview/feedback mutations blocked outside hierarchy (403) and allowed within hierarchy (200)',
        $hraFbDelIn
    );

    // ---------------------------------------------------------
    // 25: M8-B2A Resume Upload Security & Disk Cleanup
    // ---------------------------------------------------------
    $validPdf = "%PDF-1.4\n1 0 obj\n<<>>\nendobj\ntrailer\n<<>>\n%%EOF\n";
    $upBadExt = apiUpload("/api/candidates/$candId/resume", $hrAdmin['token'], 'resume', 'shell.php', 'application/x-php', "<?php echo 1; ?>");
    $upSpoof  = apiUpload("/api/candidates/$candId/resume", $hrAdmin['token'], 'resume', 'fake.pdf', 'application/pdf', "<?php echo 'spoof'; ?>");
    $upBig    = apiUpload("/api/candidates/$candId/resume", $hrAdmin['token'], 'resume', 'big.pdf', 'application/pdf', $validPdf . str_repeat('A', 5 * 1024 * 1024 + 64));
    $upOk1    = apiUpload("/api/candidates/$candId/resume", $hrAdmin['token'], 'resume', 'cv_v1.pdf', 'application/pdf', $validPdf);
    $path1    = $db->query("SELECT resume_path FROM candidates WHERE id = $candId")->fetchColumn();
    $full1    = $path1 ? ($backendDir . '/' . $path1) : '';

    $upOk2    = apiUpload("/api/candidates/$candId/resume", $hrAdmin['token'], 'resume', 'cv_v2.pdf', 'application/pdf', $validPdf . "\n%v2");
    $path2    = $db->query("SELECT resume_path FROM candidates WHERE id = $candId")->fetchColumn();
    $full2    = $path2 ? ($backendDir . '/' . $path2) : '';

    $dlRes    = apiReq('GET', "/api/candidates/$candId/resume", $hrAdmin['token']);
    $hasNosniff = false;
    foreach ($dlRes['headers'] ?? [] as $h) {
        if (stripos($h, 'X-Content-Type-Options: nosniff') !== false) $hasNosniff = true;
    }

    $delRes   = apiReq('DELETE', "/api/candidates/$candId/resume", $hrAdmin['token']);
    assertTrue(
        $upBadExt['status'] === 400 && $upSpoof['status'] === 400 && $upBig['status'] === 400
        && $upOk1['status'] === 200 && $full1 !== '' && !file_exists($full1)
        && $upOk2['status'] === 200 && $full2 !== '' && $path1 !== $path2
        && $dlRes['status'] === 200 && $hasNosniff && strpos((string)$dlRes['raw'], '%PDF-1.4') === 0
        && $delRes['status'] === 200 && !file_exists($full2),
        '25. Resume upload blocks bad ext/MIME spoof/oversize, cleans up replaced & deleted files, sets nosniff on download',
        $upOk2
    );

    // ---------------------------------------------------------
    // 26: M8-B2A Onboarding Upload Security & Checklist Containment
    // ---------------------------------------------------------
    $db->prepare("INSERT INTO onboarding_checklist_items (onboarding_id, item_type, status) VALUES (?, 'ID Proof', 'Pending')")->execute([$onbId]);
    $itemId = (int)$db->lastInsertId();
    $onbBadExt = apiUpload("/api/onboarding/$onbId/checklist/$itemId/submit", $hrAdmin['token'], 'document', 'evil.php', 'application/x-php', "<?php phpinfo(); ?>");
    $onbSpoof  = apiUpload("/api/onboarding/$onbId/checklist/$itemId/submit", $hrAdmin['token'], 'document', 'spoof.pdf', 'application/pdf', "plain text not pdf");
    $onbWrong  = apiUpload("/api/onboarding/99999999/checklist/$itemId/submit", $hrAdmin['token'], 'document', 'ok.pdf', 'application/pdf', $validPdf);
    $onbOk1    = apiUpload("/api/onboarding/$onbId/checklist/$itemId/submit", $hrAdmin['token'], 'document', 'id1.pdf', 'application/pdf', $validPdf);
    $onbPath1  = $db->query("SELECT d.file_path FROM onboarding_documents d JOIN onboarding_checklist_items ci ON ci.document_id = d.id WHERE ci.id = $itemId")->fetchColumn();
    $onbFull1  = $onbPath1 ? (dirname($backendDir) . '/' . $onbPath1) : '';
    $onbOk2    = apiUpload("/api/onboarding/$onbId/checklist/$itemId/submit", $hrAdmin['token'], 'document', 'id2.pdf', 'application/pdf', $validPdf . "\n%v2");
    $onbPath2  = $db->query("SELECT d.file_path FROM onboarding_documents d JOIN onboarding_checklist_items ci ON ci.document_id = d.id WHERE ci.id = $itemId")->fetchColumn();
    $onbFull2  = $onbPath2 ? (dirname($backendDir) . '/' . $onbPath2) : '';
    $onbDl     = apiReq('GET', "/api/onboarding/$onbId/checklist/$itemId/download", $hrAdmin['token']);
    $onbNosniff = false;
    foreach ($onbDl['headers'] ?? [] as $h) {
        if (stripos($h, 'X-Content-Type-Options: nosniff') !== false) $onbNosniff = true;
    }
    if ($onbFull2 && file_exists($onbFull2)) @unlink($onbFull2);
    assertTrue(
        $onbBadExt['status'] === 400 && $onbSpoof['status'] === 400 && $onbWrong['status'] === 404
        && $onbOk1['status'] === 200 && $onbFull1 !== '' && !file_exists($onbFull1)
        && $onbOk2['status'] === 200 && $onbFull2 !== '' && $onbPath1 !== $onbPath2
        && $onbDl['status'] === 200 && $onbNosniff,
        '26. Onboarding upload blocks bad ext/MIME spoof/cross-record item, cleans replaced file, sets nosniff on download',
        $onbOk2
    );

    // ---------------------------------------------------------
    // 27: M8-B2A Offer Lifecycle & Soft-Delete Protection
    // ---------------------------------------------------------
    $draftOfferStmt = $db->prepare("INSERT INTO offer_letters (offer_code, candidate_id, job_opening_id, department_id, designation, work_location, offer_date, joining_date, salary_amount, offer_status, created_by, created_at, updated_at) VALUES (?, ?, ?, ?, 'Engineer', 'Remote', CURDATE(), DATE_ADD(CURDATE(), INTERVAL 14 DAY), 120000, 'Draft', ?, NOW(), NOW())");
    $draftOfferStmt->execute(["OFRD-$suffix", $candId, $jobId, $baseDeptId, $hrAdmin['user_id']]);
    $draftOfferId = (int)$db->lastInsertId();
    $createdOffers[] = $draftOfferId;

    $putStatusOverwrite = apiReq('PUT', "/api/offer-letters/$draftOfferId", $hrAdmin['token'], ['offer_status' => 'Accepted']);
    $acceptDraft        = apiReq('PATCH', "/api/offer-letters/$draftOfferId/accept", $hrAdmin['token']);
    $sendDraft          = apiReq('PATCH', "/api/offer-letters/$draftOfferId/send", $hrAdmin['token']);
    $acceptSent         = apiReq('PATCH', "/api/offer-letters/$draftOfferId/accept", $hrAdmin['token']);
    $dupAccept          = apiReq('PATCH', "/api/offer-letters/$draftOfferId/accept", $hrAdmin['token']);
    $candStatusAfter    = $db->query("SELECT status FROM candidates WHERE id = $candId")->fetchColumn();
    $delOffer           = apiReq('DELETE', "/api/offer-letters/$draftOfferId", $hrAdmin['token']);
    $dlDeletedOffer     = apiReq('GET', "/api/offer-letters/$draftOfferId/download", $hrAdmin['token']);
    assertTrue(
        $putStatusOverwrite['status'] === 400 && $acceptDraft['status'] === 400
        && $sendDraft['status'] === 200 && $acceptSent['status'] === 200 && $dupAccept['status'] === 400
        && $candStatusAfter === 'Hired' && $delOffer['status'] === 200 && $dlDeletedOffer['status'] === 404,
        '27. Offer lifecycle blocks direct status overwrite, Draft accept, duplicate accept, and soft-deleted download',
        $acceptSent
    );

    // ---------------------------------------------------------
    // 28: M8-B2A Onboarding Lifecycle & Employee Creation
    // ---------------------------------------------------------
    $unacceptedStart = apiReq('POST', '/api/onboarding', $hrAdmin['token'], ['offer_letter_id' => $offerId]); // $offerId is 'Sent'
    $dupOnbStart     = apiReq('POST', '/api/onboarding', $hrAdmin['token'], ['offer_letter_id' => $offerId]);
    $prematureComp   = apiReq('PUT', "/api/onboarding/$onbId/complete", $hrAdmin['token']);
    $verifyItem      = apiReq('PUT', "/api/onboarding/$onbId/checklist/$itemId/verify", $hrAdmin['token']);
    $setIt           = apiReq('PUT', "/api/onboarding/$onbId/it-account", $hrAdmin['token'], ['status' => 'Completed']);
    $setLap          = apiReq('PUT', "/api/onboarding/$onbId/laptop-allocation", $hrAdmin['token'], ['status' => 'Completed']);
    $createEmp1      = apiReq('POST', "/api/onboarding/$onbId/create-employee", $hrAdmin['token']);
    $newEmpId        = (int)($createEmp1['body']['employee_id'] ?? 0);
    if ($newEmpId > 0) $createdEmps[] = $newEmpId;
    $createEmpDup    = apiReq('POST', "/api/onboarding/$onbId/create-employee", $hrAdmin['token']);
    $hreCompBlocked  = apiReq('PUT', "/api/onboarding/$onbId/complete", $hrExec['token']);
    $hraCompOk       = apiReq('PUT', "/api/onboarding/$onbId/complete", $hrAdmin['token']);
    $cancelCompleted = apiReq('PUT', "/api/onboarding/$onbId/cancel", $hrAdmin['token']);
    assertTrue(
        $unacceptedStart['status'] === 400 && $dupOnbStart['status'] === 400 && $prematureComp['status'] === 400
        && $verifyItem['status'] === 200 && $setIt['status'] === 200 && $setLap['status'] === 200
        && $createEmp1['status'] === 200 && $newEmpId > 0 && $createEmpDup['status'] === 400
        && $hreCompBlocked['status'] === 403 && $hraCompOk['status'] === 200 && $cancelCompleted['status'] === 400,
        '28. Onboarding enforces Accepted offer, prerequisites before complete, no duplicate employee, HRE complete=403',
        $hraCompOk
    );

    // ---------------------------------------------------------
    // 30: Onboarding Not Started -> In Progress Transition Lifecycle
    // ---------------------------------------------------------
    $mkAcceptedOnb = function (string $tag) use ($db, $jobId, $hrAdmin, $hrExec, &$createdCandidates, &$createdOffers, &$createdOnboardings): array {
        $sfx = (string)time();
        $db->prepare("INSERT INTO candidates (candidate_code, first_name, last_name, email, phone, source, job_opening_id, status, created_by, created_at, updated_at) VALUES (?, 'Onb', ?, ?, '9444444441', 'LinkedIn', ?, 'Hired', ?, NOW(), NOW())")
            ->execute(["OBC-$tag-$sfx", $tag, strtolower("obc_{$tag}_{$sfx}") . '@pearlotest.local', $jobId, $hrAdmin['user_id']]);
        $cid = (int)$db->lastInsertId();
        $createdCandidates[] = $cid;

        $db->prepare("INSERT INTO offer_letters (offer_code, candidate_id, job_opening_id, designation, offer_date, joining_date, salary_amount, salary_currency, salary_frequency, offer_status, created_by, created_at, updated_at) VALUES (?, ?, ?, 'Engineer', '2026-12-28', '2027-01-20', 80000, 'INR', 'Monthly', 'Accepted', ?, NOW(), NOW())")
            ->execute(["OBO-$tag-$sfx", $cid, $jobId, $hrAdmin['user_id']]);
        $oid = (int)$db->lastInsertId();
        $createdOffers[] = $oid;

        $startRes = apiReq('POST', '/api/onboarding', $hrExec['token'], ['offer_letter_id' => $oid]);
        $onbNewId = (int)($startRes['body']['id'] ?? 0);
        if ($onbNewId > 0) $createdOnboardings[] = $onbNewId;
        $firstItemId = (int)$db->query("SELECT id FROM onboarding_checklist_items WHERE onboarding_id = $onbNewId ORDER BY id ASC LIMIT 1")->fetchColumn();
        return ['onb_id' => $onbNewId, 'item_id' => $firstItemId, 'start_status' => $startRes['status']];
    };

    $getOnbState = static function (PDO $db, int $oid): array {
        $s = $db->prepare("SELECT status, started_at FROM onboardings WHERE id = ?");
        $s->execute([$oid]);
        return $s->fetch(PDO::FETCH_ASSOC) ?: [];
    };

    // 30a: Start -> Not Started (started_at NULL), GET keeps Not Started, failed upload keeps Not Started, first submit -> In Progress, subsequent activity preserves started_at
    $ob1 = $mkAcceptedOnb('SUB');
    $st1Init = $getOnbState($db, $ob1['onb_id']);
    apiReq('GET', "/api/onboarding/{$ob1['onb_id']}", $hrExec['token']);
    $st1AfterGet = $getOnbState($db, $ob1['onb_id']);
    $failUpload = apiUpload("/api/onboarding/{$ob1['onb_id']}/checklist/{$ob1['item_id']}/submit", $hrExec['token'], 'document', 'bad.php', 'application/x-php', "<?php echo 1; ?>");
    $st1AfterFail = $getOnbState($db, $ob1['onb_id']);
    $okUpload = apiUpload("/api/onboarding/{$ob1['onb_id']}/checklist/{$ob1['item_id']}/submit", $hrExec['token'], 'document', 'ok.pdf', 'application/pdf', $validPdf);
    $st1AfterSub = $getOnbState($db, $ob1['onb_id']);
    $startedAt1 = $st1AfterSub['started_at'] ?? null;
    sleep(1);
    apiReq('PUT', "/api/onboarding/{$ob1['onb_id']}/it-account", $hrExec['token'], ['status' => 'Completed']);
    $st1AfterSecond = $getOnbState($db, $ob1['onb_id']);
    assertTrue(
        $ob1['start_status'] === 200
        && ($st1Init['status'] ?? '') === 'Not Started' && $st1Init['started_at'] === null
        && ($st1AfterGet['status'] ?? '') === 'Not Started' && $st1AfterGet['started_at'] === null
        && $failUpload['status'] !== 200 && ($st1AfterFail['status'] ?? '') === 'Not Started' && $st1AfterFail['started_at'] === null
        && $okUpload['status'] === 200 && ($st1AfterSub['status'] ?? '') === 'In Progress' && !empty($startedAt1)
        && ($st1AfterSecond['status'] ?? '') === 'In Progress' && ($st1AfterSecond['started_at'] ?? null) === $startedAt1,
        '30a. Onboarding starts Not Started, ignores GET/failed upload, transitions to In Progress on first submit, and preserves started_at'
    );

    // 30b: Verify & Reject as first transition -> In Progress
    $obVer = $mkAcceptedOnb('VER');
    $db->prepare("UPDATE onboarding_checklist_items SET status = 'Submitted' WHERE id = ?")->execute([$obVer['item_id']]);
    $verRes = apiReq('PUT', "/api/onboarding/{$obVer['onb_id']}/checklist/{$obVer['item_id']}/verify", $hrExec['token']);
    $stVer = $getOnbState($db, $obVer['onb_id']);

    $obRej = $mkAcceptedOnb('REJ');
    $db->prepare("UPDATE onboarding_checklist_items SET status = 'Submitted' WHERE id = ?")->execute([$obRej['item_id']]);
    $rejRes = apiReq('PUT', "/api/onboarding/{$obRej['onb_id']}/checklist/{$obRej['item_id']}/reject", $hrExec['token'], ['remarks' => 'Blurry scan']);
    $stRej = $getOnbState($db, $obRej['onb_id']);
    assertTrue(
        $verRes['status'] === 200 && ($stVer['status'] ?? '') === 'In Progress' && !empty($stVer['started_at'])
        && $rejRes['status'] === 200 && ($stRej['status'] ?? '') === 'In Progress' && !empty($stRej['started_at']),
        '30b. Checklist verify and reject transition Not Started -> In Progress with started_at'
    );

    // 30c: IT account & Laptop allocation as first transition -> In Progress
    $obIt = $mkAcceptedOnb('ITA');
    $itRes = apiReq('PUT', "/api/onboarding/{$obIt['onb_id']}/it-account", $hrExec['token'], ['status' => 'Completed']);
    $stIt = $getOnbState($db, $obIt['onb_id']);

    $obLap = $mkAcceptedOnb('LAP');
    $lapRes = apiReq('PUT', "/api/onboarding/{$obLap['onb_id']}/laptop-allocation", $hrExec['token'], ['status' => 'Completed']);
    $stLap = $getOnbState($db, $obLap['onb_id']);
    assertTrue(
        $itRes['status'] === 200 && ($stIt['status'] ?? '') === 'In Progress' && !empty($stIt['started_at'])
        && $lapRes['status'] === 200 && ($stLap['status'] ?? '') === 'In Progress' && !empty($stLap['started_at']),
        '30c. IT account and laptop allocation updates transition Not Started -> In Progress with started_at'
    );

    // 30d: Employee creation as first transition -> In Progress
    $obEmp = $mkAcceptedOnb('EMP');
    $empRes = apiReq('POST', "/api/onboarding/{$obEmp['onb_id']}/create-employee", $hrExec['token']);
    $obEmpNewId = (int)($empRes['body']['employee_id'] ?? 0);
    if ($obEmpNewId > 0) $createdEmps[] = $obEmpNewId;
    $stEmp = $getOnbState($db, $obEmp['onb_id']);
    assertTrue(
        $empRes['status'] === 200 && $obEmpNewId > 0 && ($stEmp['status'] ?? '') === 'In Progress' && !empty($stEmp['started_at']),
        '30d. Create Employee transitions Not Started -> In Progress with started_at'
    );

    // 30e: Terminal Completed and Cancelled states cannot transition to In Progress
    $obCan = $mkAcceptedOnb('CAN');
    $canRes = apiReq('PUT', "/api/onboarding/{$obCan['onb_id']}/cancel", $hrAdmin['token']);
    $canItTry = apiReq('PUT', "/api/onboarding/{$obCan['onb_id']}/it-account", $hrAdmin['token'], ['status' => 'Completed']);
    $stCan = $getOnbState($db, $obCan['onb_id']);
    $compItTry = apiReq('PUT', "/api/onboarding/$onbId/it-account", $hrAdmin['token'], ['status' => 'Completed']);
    $stComp = $getOnbState($db, $onbId);
    assertTrue(
        $canRes['status'] === 200 && $canItTry['status'] === 400 && ($stCan['status'] ?? '') === 'Cancelled'
        && $compItTry['status'] === 400 && ($stComp['status'] ?? '') === 'Completed',
        '30e. Terminal Cancelled and Completed onboardings remain unchanged on subsequent activity attempts'
    );

    // ---------------------------------------------------------
    // 31: Onboarding Joining Date Propagation & Validation
    // ---------------------------------------------------------
    $futureJoinDate = '2027-03-15';
    $sfxJoin = (string)time();

    // 31a: Accepted offer with future joining_date -> onboardings.joining_date & list/detail APIs & new employee date_of_joining
    $db->prepare("INSERT INTO candidates (candidate_code, first_name, last_name, email, phone, source, job_opening_id, status, created_by, created_at, updated_at) VALUES (?, 'Future', 'Joiner', ?, '9444444442', 'LinkedIn', ?, 'Hired', ?, NOW(), NOW())")
        ->execute(["JDC-NEW-$sfxJoin", strtolower("jdc_new_{$sfxJoin}") . '@pearlotest.local', $jobId, $hrAdmin['user_id']]);
    $jdCandId = (int)$db->lastInsertId();
    $createdCandidates[] = $jdCandId;

    $db->prepare("INSERT INTO offer_letters (offer_code, candidate_id, job_opening_id, designation, offer_date, joining_date, salary_amount, salary_currency, salary_frequency, offer_status, created_by, created_at, updated_at) VALUES (?, ?, ?, 'Engineer', '2026-12-28', ?, 90000, 'INR', 'Monthly', 'Accepted', ?, NOW(), NOW())")
        ->execute(["JDO-NEW-$sfxJoin", $jdCandId, $jobId, $futureJoinDate, $hrAdmin['user_id']]);
    $jdOfferId = (int)$db->lastInsertId();
    $createdOffers[] = $jdOfferId;

    $jdStartRes = apiReq('POST', '/api/onboarding', $hrExec['token'], ['offer_letter_id' => $jdOfferId]);
    $jdOnbId = (int)($jdStartRes['body']['id'] ?? 0);
    if ($jdOnbId > 0) $createdOnboardings[] = $jdOnbId;
    $jdOnbRow = $jdOnbId > 0 ? ($db->query("SELECT joining_date, status, started_at FROM onboardings WHERE id = $jdOnbId")->fetch(PDO::FETCH_ASSOC) ?: []) : [];

    $jdListRes = apiReq('GET', '/api/onboarding?per_page=50', $hrExec['token']);
    $jdListRow = null;
    foreach (($jdListRes['body']['data'] ?? []) as $row) {
        if ((int)($row['id'] ?? 0) === $jdOnbId) {
            $jdListRow = $row;
            break;
        }
    }
    $jdDetailRes = apiReq('GET', "/api/onboarding/$jdOnbId", $hrExec['token']);

    $jdEmpRes = apiReq('POST', "/api/onboarding/$jdOnbId/create-employee", $hrExec['token']);
    $jdEmpId = (int)($jdEmpRes['body']['employee_id'] ?? 0);
    if ($jdEmpId > 0) $createdEmps[] = $jdEmpId;
    $jdEmpDoj = $jdEmpId > 0 ? (string)$db->query("SELECT date_of_joining FROM employees WHERE id = $jdEmpId")->fetchColumn() : '';
    $jdOnbAfterEmp = $jdOnbId > 0 ? ($db->query("SELECT status, started_at FROM onboardings WHERE id = $jdOnbId")->fetch(PDO::FETCH_ASSOC) ?: []) : [];

    assertTrue(
        $jdStartRes['status'] === 200
        && ($jdOnbRow['joining_date'] ?? '') === $futureJoinDate
        && ($jdOnbRow['status'] ?? '') === 'Not Started'
        && $jdOnbRow['started_at'] === null
        && $jdListRes['status'] === 200 && ($jdListRow['joining_date'] ?? '') === $futureJoinDate
        && ($jdListRow['candidate_code'] ?? '') === "JDC-NEW-$sfxJoin"
        && ($jdListRow['candidate']['candidate_code'] ?? '') === "JDC-NEW-$sfxJoin"
        && $jdDetailRes['status'] === 200 && ($jdDetailRes['body']['data']['joining_date'] ?? '') === $futureJoinDate
        && ($jdDetailRes['body']['data']['candidate']['candidate_code'] ?? '') === "JDC-NEW-$sfxJoin"
        && $jdEmpRes['status'] === 200 && $jdEmpDoj === $futureJoinDate
        && ($jdOnbAfterEmp['status'] ?? '') === 'In Progress' && !empty($jdOnbAfterEmp['started_at']),
        '31a. Offer future joining_date and candidate_code propagate to onboarding list/detail APIs and new employee date_of_joining while preserving status transition'
    );

    // 31b: Existing employee linking preserves existing employees.date_of_joining
    $existingDoj = '2025-06-01';
    $existingEmail = strtolower("jdc_existing_{$sfxJoin}") . '@pearlotest.local';
    $db->prepare("INSERT INTO employees (employee_code, first_name, last_name, email, department_id, designation_id, employment_status, date_of_joining, created_at, updated_at) VALUES (?, 'Existing', 'Joiner', ?, ?, ?, 'Active', ?, NOW(), NOW())")
        ->execute(["EMP-EX-$sfxJoin", $existingEmail, $baseDeptId, $baseDesigId, $existingDoj]);
    $existingEmpId = (int)$db->lastInsertId();
    $createdEmps[] = $existingEmpId;

    $db->prepare("INSERT INTO candidates (candidate_code, first_name, last_name, email, phone, source, job_opening_id, status, created_by, created_at, updated_at) VALUES (?, 'Existing', 'Joiner', ?, '9444444443', 'LinkedIn', ?, 'Hired', ?, NOW(), NOW())")
        ->execute(["JDC-EX-$sfxJoin", $existingEmail, $jobId, $hrAdmin['user_id']]);
    $exCandId = (int)$db->lastInsertId();
    $createdCandidates[] = $exCandId;

    $db->prepare("INSERT INTO offer_letters (offer_code, candidate_id, job_opening_id, designation, offer_date, joining_date, salary_amount, salary_currency, salary_frequency, offer_status, created_by, created_at, updated_at) VALUES (?, ?, ?, 'Engineer', '2026-12-28', '2027-04-20', 95000, 'INR', 'Monthly', 'Accepted', ?, NOW(), NOW())")
        ->execute(["JDO-EX-$sfxJoin", $exCandId, $jobId, $hrAdmin['user_id']]);
    $exOfferId = (int)$db->lastInsertId();
    $createdOffers[] = $exOfferId;

    $exStartRes = apiReq('POST', '/api/onboarding', $hrExec['token'], ['offer_letter_id' => $exOfferId]);
    $exOnbId = (int)($exStartRes['body']['id'] ?? 0);
    if ($exOnbId > 0) $createdOnboardings[] = $exOnbId;
    $exLinkRes = apiReq('POST', "/api/onboarding/$exOnbId/create-employee", $hrExec['token']);
    $linkedEmpId = (int)($exLinkRes['body']['employee_id'] ?? 0);
    $existingDojAfter = (string)$db->query("SELECT date_of_joining FROM employees WHERE id = $existingEmpId")->fetchColumn();

    assertTrue(
        $exStartRes['status'] === 200
        && $exLinkRes['status'] === 200
        && $linkedEmpId === $existingEmpId
        && $existingDojAfter === $existingDoj,
        '31b. Linking an existing employee via create-employee preserves existing date_of_joining'
    );

    // 31c: Missing (0000-00-00) and invalid calendar (2027-02-30) offer joining_date return HTTP 400 and create no onboarding
    $origSqlMode = (string)$db->query("SELECT @@SESSION.sql_mode")->fetchColumn();
    $db->exec("SET SESSION sql_mode = 'ALLOW_INVALID_DATES'");
    $badDates = ['ZERO' => '0000-00-00', 'INVAL' => '2027-02-30'];
    $badDateAllOk = true;
    foreach ($badDates as $bTag => $bDate) {
        $db->prepare("INSERT INTO candidates (candidate_code, first_name, last_name, email, phone, source, job_opening_id, status, created_by, created_at, updated_at) VALUES (?, 'BadDate', ?, ?, '9444444444', 'LinkedIn', ?, 'Hired', ?, NOW(), NOW())")
            ->execute(["JDC-$bTag-$sfxJoin", $bTag, strtolower("jdc_{$bTag}_{$sfxJoin}") . '@pearlotest.local', $jobId, $hrAdmin['user_id']]);
        $bCandId = (int)$db->lastInsertId();
        $createdCandidates[] = $bCandId;

        $db->prepare("INSERT INTO offer_letters (offer_code, candidate_id, job_opening_id, designation, offer_date, joining_date, salary_amount, salary_currency, salary_frequency, offer_status, created_by, created_at, updated_at) VALUES (?, ?, ?, 'Engineer', '2026-12-28', ?, 80000, 'INR', 'Monthly', 'Accepted', ?, NOW(), NOW())")
            ->execute(["JDO-$bTag-$sfxJoin", $bCandId, $jobId, $bDate, $hrAdmin['user_id']]);
        $bOfferId = (int)$db->lastInsertId();
        $createdOffers[] = $bOfferId;

        $bStartRes = apiReq('POST', '/api/onboarding', $hrExec['token'], ['offer_letter_id' => $bOfferId]);
        $bOnbCount = (int)$db->query("SELECT COUNT(*) FROM onboardings WHERE offer_letter_id = $bOfferId")->fetchColumn();
        if ($bStartRes['status'] !== 400 || $bOnbCount !== 0) {
            $badDateAllOk = false;
        }
    }
    $db->exec("SET SESSION sql_mode = " . $db->quote($origSqlMode));

    assertTrue(
        $badDateAllOk,
        '31c. Missing (0000-00-00) and invalid calendar (2027-02-30) offer joining_date return HTTP 400 and create no onboarding record'
    );

    // ---------------------------------------------------------
    // 29: M8-B2A Soft-Delete 404 Protections (Job, Candidate, Feedback)
    // ---------------------------------------------------------
    $delCand = apiReq('DELETE', "/api/candidates/$candId", $hrAdmin['token']);
    $putDelCand = apiReq('PUT', "/api/candidates/$candId", $hrAdmin['token'], ['first_name' => 'Ghost']);
    $patchDelCand = apiReq('PATCH', "/api/candidates/$candId/status", $hrAdmin['token'], ['status' => 'Shortlisted']);
    $histDelCand = apiReq('GET', "/api/candidates/$candId/status-history", $hrAdmin['token']);
    $upDelCand = apiUpload("/api/candidates/$candId/resume", $hrAdmin['token'], 'resume', 'ghost.pdf', 'application/pdf', $validPdf);
    $delJob = apiReq('DELETE', "/api/job-openings/$jobId", $hrAdmin['token']);
    $putDelJob = apiReq('PUT', "/api/job-openings/$jobId", $hrAdmin['token'], ['title' => 'Ghost']);
    $delMissingFb = apiReq('DELETE', "/api/interviews/$intMgrB/feedback", $superAdmin['token']); // already deleted in test 18
    assertTrue(
        $delCand['status'] === 200 && $putDelCand['status'] === 404 && $patchDelCand['status'] === 404
        && $histDelCand['status'] === 404 && $upDelCand['status'] === 404
        && $delJob['status'] === 200 && $putDelJob['status'] === 404 && $delMissingFb['status'] === 404,
        '29. Soft-deleted candidate, job opening, and feedback return 404 on mutations, uploads, and history',
        $delMissingFb
    );
} finally {
    if ($serverProc) {
        proc_terminate($serverProc);
        proc_close($serverProc);
    }
    foreach ($createdFeedbacks as $fid) {
        $db->prepare("DELETE FROM interview_feedback WHERE id = ?")->execute([$fid]);
    }
    foreach ($createdOnboardings as $oid) {
        $db->prepare("DELETE FROM onboarding_documents WHERE onboarding_id = ?")->execute([$oid]);
        $db->prepare("DELETE FROM onboarding_checklist_items WHERE onboarding_id = ?")->execute([$oid]);
        $db->prepare("DELETE FROM onboardings WHERE id = ?")->execute([$oid]);
    }
    foreach ($createdOffers as $olid) {
        $db->prepare("DELETE FROM offer_letters WHERE id = ?")->execute([$olid]);
    }
    foreach ($createdInterviews as $iid) {
        $db->prepare("DELETE FROM interviews WHERE id = ?")->execute([$iid]);
    }
    foreach ($createdCandidates as $cid) {
        $db->prepare("DELETE FROM candidate_status_histories WHERE candidate_id = ?")->execute([$cid]);
        $db->prepare("DELETE FROM candidates WHERE id = ?")->execute([$cid]);
    }
    foreach ($createdJobs as $jid) {
        $db->prepare("DELETE FROM job_openings WHERE id = ?")->execute([$jid]);
    }
    foreach ($createdEmps as $eid) {
        $db->prepare("DELETE FROM employees WHERE id = ?")->execute([$eid]);
    }
    foreach ($createdUsers as $uid) {
        $db->prepare("DELETE FROM model_has_roles WHERE model_id = ? AND model_type = 'App\\\\Models\\\\User'")->execute([$uid]);
        $db->prepare("DELETE FROM users WHERE id = ?")->execute([$uid]);
    }
    if ($baseDeptId) $db->prepare("DELETE FROM departments WHERE id = ?")->execute([$baseDeptId]);
    if ($baseDesigId) $db->prepare("DELETE FROM designations WHERE id = ?")->execute([$baseDesigId]);
    @array_map('unlink', glob($tmpDir . DIRECTORY_SEPARATOR . '*'));
    @rmdir($tmpDir);
}

echo "\nSUMMARY: Passed=$passed, Failed=$failed\n";
exit($failed > 0 ? 1 : 0);
