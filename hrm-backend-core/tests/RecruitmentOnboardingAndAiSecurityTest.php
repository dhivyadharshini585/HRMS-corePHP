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
