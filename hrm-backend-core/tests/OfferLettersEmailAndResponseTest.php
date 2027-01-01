<?php
declare(strict_types=1);

/**
 * OfferLettersEmailAndResponseTest.php
 *
 * Covers all 25 mandatory test cases for:
 * - Offer Letter email delivery + PDF attachment + failure rollback
 * - Secure candidate Accept/Reject token verification & confirmation
 * - RBAC & hierarchy preservation
 *
 * Uses MAIL_DRIVER=log / MAIL_DRIVER=fail (never sends real emails).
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

$port = 18149;
$tmpDir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'hrms_offer_email_' . uniqid();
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
if (!empty($_SERVER["HTTP_X_TEST_MAIL_DRIVER"])) {
    putenv("MAIL_DRIVER=" . $_SERVER["HTTP_X_TEST_MAIL_DRIVER"]);
} else {
    putenv("MAIL_DRIVER=log");
}
if (!empty($_SERVER["HTTP_X_TEST_PDF_FAIL"])) {
    putenv("OFFER_PDF_SIMULATE_FAIL=1");
} else {
    putenv("OFFER_PDF_SIMULATE_FAIL=0");
}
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

function apiReq(string $method, string $path, ?string $token = null, ?array $body = null, array $extraHeaders = []): array {
    global $port;
    $headers = "Accept: application/json\r\n";
    if ($token !== null) {
        $headers .= "Authorization: Bearer $token\r\n";
    }
    foreach ($extraHeaders as $k => $v) {
        $headers .= "$k: $v\r\n";
    }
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
    return ['status' => $status, 'body' => is_string($raw) ? (json_decode($raw, true) ?? $raw) : null, 'raw' => $raw];
}

$suffix = (string)time();
$createdUsers = [];
$createdEmps = [];
$createdJobs = [];
$createdCands = [];
$createdOffers = [];
$createdDeptId = null;
$createdDesigId = null;
$mailLogFile = "$backendDir/logs/mail.log";
$mailLogBackup = file_exists($mailLogFile) ? file_get_contents($mailLogFile) : null;

try {
    $roleIds = [];
    foreach (['Super Admin', 'HR Executive', 'Manager', 'Employee', 'Finance/Payroll Admin'] as $rName) {
        $stmt = $db->prepare("SELECT id FROM roles WHERE name = ? LIMIT 1");
        $stmt->execute([$rName]);
        $roleIds[$rName] = (int)$stmt->fetchColumn();
    }

    $db->prepare("INSERT INTO departments (name, description, created_at, updated_at) VALUES (?, 'MailTest', NOW(), NOW())")
        ->execute(["MailDept $suffix"]);
    $createdDeptId = (int)$db->lastInsertId();

    $desigId = (int)$db->query("SELECT id FROM designations LIMIT 1")->fetchColumn();
    if ($desigId <= 0) {
        $db->prepare("INSERT INTO designations (title, created_at, updated_at) VALUES (?, NOW(), NOW())")->execute(["MailDesig $suffix"]);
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

    $superAdmin = $mkUser('MSA', 'Super Admin');
    $hrExec     = $mkUser('MHRE', 'HR Executive');
    $mgr        = $mkUser('MMGR', 'Manager');
    $emp        = $mkUser('MEMP', 'Employee');
    $finAdmin   = $mkUser('MFIN', 'Finance/Payroll Admin');

    $db->prepare("INSERT INTO job_openings (job_code, title, department_id, designation_id, location, description, status, created_by, created_at, updated_at) VALUES (?, ?, ?, ?, 'Remote', 'Mail test job', 'Open', ?, NOW(), NOW())")
        ->execute(["MJOB-$suffix", "Mail Engineer $suffix", $createdDeptId, $desigId, $superAdmin['uid']]);
    $jobId = (int)$db->lastInsertId();
    $createdJobs[] = $jobId;

    $candEmail = "cand_$suffix@pearlotest.local";
    $db->prepare("INSERT INTO candidates (candidate_code, first_name, last_name, email, phone, source, job_opening_id, status, created_by, created_at, updated_at) VALUES (?, 'Mail', 'Cand', ?, '9222222221', 'LinkedIn', ?, 'Shortlisted', ?, NOW(), NOW())")
        ->execute(["MCAN-$suffix", $candEmail, $jobId, $superAdmin['uid']]);
    $candValidId = (int)$db->lastInsertId();
    $createdCands[] = $candValidId;

    $db->prepare("INSERT INTO candidates (candidate_code, first_name, last_name, email, phone, source, job_opening_id, status, created_by, created_at, updated_at) VALUES (?, 'NoMail', 'Cand', '', '9222222222', 'LinkedIn', ?, 'Shortlisted', ?, NOW(), NOW())")
        ->execute(["MCAN-$suffix-NM", $jobId, $superAdmin['uid']]);
    $candNoMailId = (int)$db->lastInsertId();
    $createdCands[] = $candNoMailId;

    $mkOffer = function (string $code, int $cId) use ($db, $jobId, $superAdmin, &$createdOffers): int {
        $db->prepare("INSERT INTO offer_letters (offer_code, candidate_id, job_opening_id, designation, offer_date, joining_date, expiry_date, salary_amount, salary_currency, salary_frequency, offer_status, created_by, created_at, updated_at) VALUES (?, ?, ?, 'Mail Engineer', '2026-12-28', '2027-01-20', '2027-01-15', 95000.00, 'INR', 'Monthly', 'Draft', ?, NOW(), NOW())")
            ->execute([$code, $cId, $jobId, $superAdmin['uid']]);
        $oid = (int)$db->lastInsertId();
        $createdOffers[] = $oid;
        return $oid;
    };

    $offerOkId      = $mkOffer("MOFF-$suffix-1", $candValidId);
    $offerNoMailId  = $mkOffer("MOFF-$suffix-NM", $candNoMailId);
    $offerRejectId  = $mkOffer("MOFF-$suffix-2", $candValidId);
    $offerOtherId   = $mkOffer("MOFF-$suffix-3", $candValidId);

    // 5. Missing candidate email keeps Draft
    $resNoMail = apiReq('PATCH', "/api/offer-letters/$offerNoMailId/send", $hrExec['token']);
    $stNoMail = $db->query("SELECT offer_status FROM offer_letters WHERE id = $offerNoMailId")->fetchColumn();
    assertTrue($resNoMail['status'] === 422 && $stNoMail === 'Draft', '5. Missing candidate email prevents dispatch and keeps Draft', $resNoMail);

    // 6. PDF generation failure keeps Draft
    $resPdfFail = apiReq('PATCH', "/api/offer-letters/$offerOkId/send", $hrExec['token'], null, ['X-Test-Pdf-Fail' => '1']);
    $stPdfFail = $db->query("SELECT offer_status FROM offer_letters WHERE id = $offerOkId")->fetchColumn();
    assertTrue($resPdfFail['status'] === 500 && $stPdfFail === 'Draft', '6. PDF generation failure keeps Draft', $resPdfFail);

    // 7. Email provider failure keeps Draft
    $resMailFail = apiReq('PATCH', "/api/offer-letters/$offerOkId/send", $hrExec['token'], null, ['X-Test-Mail-Driver' => 'fail']);
    $stMailFail = $db->query("SELECT offer_status FROM offer_letters WHERE id = $offerOkId")->fetchColumn();
    assertTrue($resMailFail['status'] === 502 && $stMailFail === 'Draft', '7. Email provider failure keeps Draft', $resMailFail);

    // 1-4. Valid Draft offer dispatches to candidates.email with PDF attachment and moves to Sent
    $logBefore = file_exists($mailLogFile) ? strlen((string)file_get_contents($mailLogFile)) : 0;
    $resSendOk = apiReq('PATCH', "/api/offer-letters/$offerOkId/send", $hrExec['token']);
    $logAfter = file_exists($mailLogFile) ? substr((string)file_get_contents($mailLogFile), $logBefore) : '';
    $stSent = $db->query("SELECT offer_status FROM offer_letters WHERE id = $offerOkId")->fetchColumn();
    $tokCount1 = (int)$db->query("SELECT COUNT(*) FROM offer_letter_response_tokens WHERE offer_letter_id = $offerOkId")->fetchColumn();
    assertTrue(
        $resSendOk['status'] === 200
        && $stSent === 'Sent'
        && $tokCount1 === 2
        && strpos($logAfter, "TO: $candEmail") !== false
        && strpos($logAfter, "offer_letter_MOFF-$suffix-1.pdf") !== false,
        '1-4. Valid Draft offer dispatches to candidates.email with PDF attachment and transitions to Sent',
        $resSendOk
    );

    // PDF download endpoint also generates valid %PDF-1.4
    $pdfRes = apiReq('GET', "/api/offer-letters/$offerOkId/download", $hrExec['token']);
    assertTrue($pdfRes['status'] === 200 && strpos((string)$pdfRes['raw'], '%PDF-1.4') === 0, '3b. Offer Letter PDF endpoint generates valid %PDF-1.4');

    // 8. Duplicate send attempt rejected without duplicate email
    $logLenBeforeDup = file_exists($mailLogFile) ? strlen((string)file_get_contents($mailLogFile)) : 0;
    $resDupSend = apiReq('PATCH', "/api/offer-letters/$offerOkId/send", $hrExec['token']);
    $logLenAfterDup = file_exists($mailLogFile) ? strlen((string)file_get_contents($mailLogFile)) : 0;
    assertTrue($resDupSend['status'] === 400 && $logLenAfterDup === $logLenBeforeDup, '8. Duplicate send attempt rejected and sends no duplicate email', $resDupSend);

    // 9-10. Unauthorized roles cannot send offers
    $unauthSendOk = true;
    foreach ([$mgr['token'], $emp['token'], $finAdmin['token']] as $tok) {
        if (apiReq('PATCH', "/api/offer-letters/$offerOtherId/send", $tok)['status'] !== 403) {
            $unauthSendOk = false;
        }
    }
    assertTrue($unauthSendOk, '9-10. Manager, Employee, and Finance/Payroll Admin receive 403 on send');

    // Prepare known raw tokens on offerOkId (for Accept) and offerRejectId (for Reject) by replacing token_hash in test DB
    $rawAccept1 = bin2hex(random_bytes(32));
    $rawReject1 = bin2hex(random_bytes(32));
    $db->prepare("UPDATE offer_letter_response_tokens SET token_hash = ? WHERE offer_letter_id = ? AND action = 'Accept'")
        ->execute([hash('sha256', $rawAccept1), $offerOkId]);
    $db->prepare("UPDATE offer_letter_response_tokens SET token_hash = ? WHERE offer_letter_id = ? AND action = 'Reject'")
        ->execute([hash('sha256', $rawReject1), $offerOkId]);

    // 11 & 23. Valid Accept GET verify opens confirmation without changing status
    $verAcc = apiReq('GET', "/api/offer-response/verify?action=accept&token=$rawAccept1");
    $stAfterGet = $db->query("SELECT offer_status FROM offer_letters WHERE id = $offerOkId")->fetchColumn();
    assertTrue(
        $verAcc['status'] === 200
        && ($verAcc['body']['valid'] ?? false) === true
        && ($verAcc['body']['offer_code'] ?? '') === "MOFF-$suffix-1"
        && !isset($verAcc['body']['id'], $verAcc['body']['candidate_id'])
        && $stAfterGet === 'Sent',
        '11 & 23. Valid Accept GET verify loads offer details without exposing DB IDs or changing Sent status',
        $verAcc
    );

    // 18 & 19. Action mismatch rejected (Accept token for Reject, Reject token for Accept)
    $mis1 = apiReq('GET', "/api/offer-response/verify?action=reject&token=$rawAccept1");
    $mis2 = apiReq('POST', '/api/offer-response/confirm', null, ['token' => $rawReject1, 'action' => 'accept']);
    assertTrue($mis1['status'] === 400 && $mis2['status'] === 400, '18 & 19. Accept/Reject token action mismatch is rejected');

    // 12 & 20. Confirmed Accept changes Sent -> Accepted and candidate -> Hired, leaving offerOtherId untouched
    $confAcc = apiReq('POST', '/api/offer-response/confirm', null, ['token' => $rawAccept1, 'action' => 'accept', 'remarks' => 'Glad to join']);
    $stAccepted = $db->query("SELECT offer_status FROM offer_letters WHERE id = $offerOkId")->fetchColumn();
    $candSt = $db->query("SELECT status FROM candidates WHERE id = $candValidId")->fetchColumn();
    $otherSt = $db->query("SELECT offer_status FROM offer_letters WHERE id = $offerOtherId")->fetchColumn();
    assertTrue(
        $confAcc['status'] === 200
        && ($confAcc['body']['offer_status'] ?? '') === 'Accepted'
        && $stAccepted === 'Accepted'
        && $candSt === 'Hired'
        && $otherSt === 'Draft',
        '12 & 20. Confirmed Accept transitions offer to Accepted and candidate to Hired without affecting other offers',
        $confAcc
    );

    // 17, 21, 22, 24. Reused token, paired Reject token, and already-Accepted offer cannot be changed
    $reuseAcc = apiReq('POST', '/api/offer-response/confirm', null, ['token' => $rawAccept1, 'action' => 'accept']);
    $pairedRej = apiReq('POST', '/api/offer-response/confirm', null, ['token' => $rawReject1, 'action' => 'reject']);
    assertTrue(
        $reuseAcc['status'] === 409 && $pairedRej['status'] === 409
        && $db->query("SELECT offer_status FROM offer_letters WHERE id = $offerOkId")->fetchColumn() === 'Accepted',
        '17, 21, 22, 24. Reused token and paired Reject token cannot modify already Accepted offer'
    );

    // 13 & 14. Valid Reject flow on offerRejectId
    apiReq('PATCH', "/api/offer-letters/$offerRejectId/send", $hrExec['token']);
    $rawReject2 = bin2hex(random_bytes(32));
    $db->prepare("UPDATE offer_letter_response_tokens SET token_hash = ? WHERE offer_letter_id = ? AND action = 'Reject'")
        ->execute([hash('sha256', $rawReject2), $offerRejectId]);
    $verRej = apiReq('GET', "/api/offer-response/verify?action=reject&token=$rawReject2");
    $stBeforeRejConf = $db->query("SELECT offer_status FROM offer_letters WHERE id = $offerRejectId")->fetchColumn();
    $confRej = apiReq('POST', '/api/offer-response/confirm', null, ['token' => $rawReject2, 'action' => 'reject', 'remarks' => 'Declined']);
    $stAfterRejConf = $db->query("SELECT offer_status FROM offer_letters WHERE id = $offerRejectId")->fetchColumn();
    assertTrue(
        $verRej['status'] === 200
        && $stBeforeRejConf === 'Sent'
        && $confRej['status'] === 200
        && $stAfterRejConf === 'Rejected',
        '13 & 14. Valid Reject link opens confirmation without mutation, then transitions Sent -> Rejected on confirm'
    );

    // 15 & 16. Invalid and expired tokens rejected
    $invTok = apiReq('GET', '/api/offer-response/verify?action=accept&token=invalid_nonexistent_token');
    apiReq('PATCH', "/api/offer-letters/$offerOtherId/send", $hrExec['token']);
    $rawExpired = bin2hex(random_bytes(32));
    $db->prepare("UPDATE offer_letter_response_tokens SET token_hash = ?, expires_at = '2020-01-01 00:00:00' WHERE offer_letter_id = ? AND action = 'Accept'")
        ->execute([hash('sha256', $rawExpired), $offerOtherId]);
    $expRes = apiReq('POST', '/api/offer-response/confirm', null, ['token' => $rawExpired, 'action' => 'accept']);
    assertTrue($invTok['status'] === 404 && $expRes['status'] === 410, '15 & 16. Invalid (404) and expired (410) tokens are rejected');

    // 25. Public response endpoints do not grant access to HR/admin APIs
    $noAuthHr = apiReq('GET', '/api/offer-letters', null);
    assertTrue($noAuthHr['status'] === 401, '25. Authenticated HR/admin APIs remain protected (401 without token)');
} finally {
    proc_terminate($serverProc);
    @unlink($routerScript);
    @unlink($tmpDir . '/out.log');
    @unlink($tmpDir . '/err.log');
    @rmdir($tmpDir);

    if ($mailLogBackup === null) {
        @unlink($mailLogFile);
    } else {
        @file_put_contents($mailLogFile, $mailLogBackup);
    }

    if (!empty($createdOffers)) {
        $in = implode(',', array_map('intval', $createdOffers));
        $db->exec("DELETE FROM offer_letter_response_tokens WHERE offer_letter_id IN ($in)");
        $db->exec("DELETE FROM offer_letters WHERE id IN ($in)");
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
