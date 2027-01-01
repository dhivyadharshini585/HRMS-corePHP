<?php
declare(strict_types=1);

/**
 * OfferLettersHardeningAndConcurrencyTest.php
 *
 * Tests:
 * 1. Multi-page Offer Letter PDF structure, wrapping, currency, and download parity.
 * 2. Durable outbox dispatch recovery (Failed -> retryable, Uncertain -> blocked, Post-Send DB fail -> Uncertain).
 * 3. Candidate status history recording on acceptance (single entry, none on Reject).
 * 4. Genuine parallel multi-process concurrency using two independent PHP HTTP servers
 *    on ports 18151 & 18152 + curl_multi_exec() against hrms_backend_test.
 *
 * Uses MAIL_DRIVER=log / fail / uncertain (never sends real emails).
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
            ? ' | debug=' . substr(json_encode($debugRes), 0, 320)
            : '';
        echo "FAIL [$label]$extra\n";
    }
}

$ports = [18151, 18152];
$tmpDir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'hrms_offer_conc_' . uniqid();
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
putenv("MAIL_DRIVER=" . (!empty($_SERVER["HTTP_X_TEST_MAIL_DRIVER"]) ? $_SERVER["HTTP_X_TEST_MAIL_DRIVER"] : "log"));
putenv("MAIL_TEST_DELAY_MS=" . (!empty($_SERVER["HTTP_X_TEST_MAIL_DELAY_MS"]) ? $_SERVER["HTTP_X_TEST_MAIL_DELAY_MS"] : "0"));
putenv("OFFER_TEST_SIMULATE_POST_SEND_DB_FAIL=" . (!empty($_SERVER["HTTP_X_TEST_POST_DB_FAIL"]) ? "1" : "0"));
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
$procs = [];
foreach ($ports as $idx => $p) {
    $proc = proc_open(
        "\"$phpExe\" -S 127.0.0.1:$p \"$routerScript\"",
        [0 => ['pipe', 'r'], 1 => ['file', "$tmpDir/out_$idx.log", 'w'], 2 => ['file', "$tmpDir/err_$idx.log", 'w']],
        $pipes,
        $backendDir
    );
    if (!is_resource($proc)) {
        fwrite(STDERR, "FATAL: Failed to start server on $p\n");
        exit(1);
    }
    $procs[] = $proc;
}

foreach ($ports as $p) {
    $ready = false;
    for ($i = 0; $i < 30; $i++) {
        $fp = @fsockopen('127.0.0.1', $p, $errno, $errstr, 0.2);
        if ($fp) {
            fclose($fp);
            $ready = true;
            break;
        }
        usleep(100000);
    }
    if (!$ready) {
        foreach ($procs as $pr) { @proc_terminate($pr); }
        fwrite(STDERR, "FATAL: Server on port $p not ready\n");
        exit(1);
    }
}

function singleReq(int $port, string $method, string $path, ?string $token = null, ?array $body = null, array $extraHeaders = []): array {
    $ch = curl_init("http://127.0.0.1:$port$path");
    $hdrs = ['Accept: application/json'];
    if ($token !== null) $hdrs[] = "Authorization: Bearer $token";
    foreach ($extraHeaders as $k => $v) $hdrs[] = "$k: $v";
    if ($body !== null) {
        $hdrs[] = 'Content-Type: application/json';
        curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($body));
    }
    curl_setopt($ch, CURLOPT_CUSTOMREQUEST, $method);
    curl_setopt($ch, CURLOPT_HTTPHEADER, $hdrs);
    curl_setopt($ch, CURLOPT_PROXY, '');
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_TIMEOUT, 20);
    $raw = curl_exec($ch);
    $status = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    return ['status' => $status, 'body' => is_string($raw) ? (json_decode($raw, true) ?? $raw) : null, 'raw' => $raw];
}

function parallelReqs(array $reqs): array {
    $mh = curl_multi_init();
    $handles = [];
    foreach ($reqs as $idx => $r) {
        $ch = curl_init("http://127.0.0.1:{$r['port']}{$r['path']}");
        $hdrs = ['Accept: application/json'];
        if (!empty($r['token'])) $hdrs[] = "Authorization: Bearer {$r['token']}";
        foreach ($r['headers'] ?? [] as $k => $v) $hdrs[] = "$k: $v";
        if (isset($r['body'])) {
            $hdrs[] = 'Content-Type: application/json';
            curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($r['body']));
        }
        curl_setopt($ch, CURLOPT_CUSTOMREQUEST, $r['method']);
        curl_setopt($ch, CURLOPT_HTTPHEADER, $hdrs);
        curl_setopt($ch, CURLOPT_PROXY, '');
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_TIMEOUT, 20);
        curl_multi_add_handle($mh, $ch);
        $handles[$idx] = $ch;
    }
    do {
        $status = curl_multi_exec($mh, $active);
        if ($active) curl_multi_select($mh, 0.05);
    } while ($active && $status === CURLM_OK);

    $results = [];
    foreach ($handles as $idx => $ch) {
        $raw = curl_multi_getcontent($ch);
        $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $results[$idx] = ['status' => $code, 'body' => is_string($raw) ? (json_decode($raw, true) ?? $raw) : null];
        curl_multi_remove_handle($mh, $ch);
        curl_close($ch);
    }
    curl_multi_close($mh);
    return $results;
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
    foreach (['Super Admin', 'HR Executive'] as $rName) {
        $stmt = $db->prepare("SELECT id FROM roles WHERE name = ? LIMIT 1");
        $stmt->execute([$rName]);
        $roleIds[$rName] = (int)$stmt->fetchColumn();
    }

    $db->prepare("INSERT INTO departments (name, description, created_at, updated_at) VALUES (?, 'ConcDept', NOW(), NOW())")
        ->execute(["ConcDept $suffix"]);
    $createdDeptId = (int)$db->lastInsertId();

    $desigId = (int)$db->query("SELECT id FROM designations LIMIT 1")->fetchColumn();
    if ($desigId <= 0) {
        $db->prepare("INSERT INTO designations (title, created_at, updated_at) VALUES (?, NOW(), NOW())")->execute(["ConcDesig $suffix"]);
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

    $superAdmin = $mkUser('CSA', 'Super Admin');
    $hrExec     = $mkUser('CHRE', 'HR Executive');

    $db->prepare("INSERT INTO job_openings (job_code, title, department_id, designation_id, location, description, status, created_by, created_at, updated_at) VALUES (?, ?, ?, ?, 'Bengaluru', 'Long title job', 'Open', ?, NOW(), NOW())")
        ->execute(["CJOB-$suffix", "Principal Distributed Systems Architect & Engineering Lead $suffix", $createdDeptId, $desigId, $superAdmin['uid']]);
    $jobId = (int)$db->lastInsertId();
    $createdJobs[] = $jobId;

    $mkCand = function (string $tag) use ($db, $jobId, $superAdmin, $suffix, &$createdCands): int {
        $db->prepare("INSERT INTO candidates (candidate_code, first_name, last_name, email, phone, source, job_opening_id, status, created_by, created_at, updated_at) VALUES (?, 'LongName', ?, ?, '9333333331', 'LinkedIn', ?, 'Shortlisted', ?, NOW(), NOW())")
            ->execute(["CCAN-$suffix-$tag", "CandidateWithLongSurname-$tag", "ccan_{$tag}_{$suffix}@pearlotest.local", $jobId, $superAdmin['uid']]);
        $cid = (int)$db->lastInsertId();
        $createdCands[] = $cid;
        return $cid;
    };

    $cand1 = $mkCand('1');
    $cand2 = $mkCand('2');
    $cand3 = $mkCand('3');
    $cand4 = $mkCand('4');
    $cand5 = $mkCand('5');

    $longTerms = str_repeat("This offer is subject to background verification, confidentiality, and standard PEARLO employment policies (including intellectual property assignment & notice terms). ", 25);
    $longBenefits = "1. Health & term insurance coverage for employee and dependents.\n2. Annual performance bonus & learning allowance.\n3. Flexible hybrid work policy.";

    $mkOffer = function (string $code, int $cId, string $curr = '₹') use ($db, $jobId, $createdDeptId, $longBenefits, $longTerms, $superAdmin, &$createdOffers): int {
        $db->prepare("INSERT INTO offer_letters (offer_code, candidate_id, job_opening_id, department_id, designation, employment_type, work_location, offer_date, joining_date, expiry_date, salary_amount, salary_currency, salary_frequency, probation_period_months, notice_period_days, benefits, terms_and_conditions, offer_status, created_by, created_at, updated_at) VALUES (?, ?, ?, ?, 'Principal Distributed Systems Architect', 'Full-time', 'Bengaluru Outer Ring Road Tech Park, Tower B, Floor 9', '2026-12-28', '2027-02-01', '2027-01-15', 2400000.00, ?, 'Annual', 6, 60, ?, ?, 'Draft', ?, NOW(), NOW())")
            ->execute([$code, $cId, $jobId, $createdDeptId, $curr, $longBenefits, $longTerms, $superAdmin['uid']]);
        $oid = (int)$db->lastInsertId();
        $createdOffers[] = $oid;
        return $oid;
    };

    $offerPdfId      = $mkOffer("COFF-$suffix-PDF", $cand1, '₹');
    $offerParSendId  = $mkOffer("COFF-$suffix-PS", $cand2, 'INR');
    $offerParAccId   = $mkOffer("COFF-$suffix-PA", $cand3, 'INR');
    $offerAccVsRejId = $mkOffer("COFF-$suffix-AR", $cand4, 'INR');
    $offerRecovId    = $mkOffer("COFF-$suffix-RC", $cand5, 'INR');

    // 1. Multi-page Offer Letter PDF validation
    $pdfRes = singleReq($ports[0], 'GET', "/api/offer-letters/$offerPdfId/download", $hrExec['token']);
    $pdfRaw = (string)($pdfRes['raw'] ?? '');
    assertTrue(
        $pdfRes['status'] === 200
        && strpos($pdfRaw, '%PDF-1.4') === 0
        && strpos($pdfRaw, '%%EOF') !== false
        && strpos($pdfRaw, 'xref') !== false
        && strpos($pdfRaw, 'trailer') !== false
        && strpos($pdfRaw, 'Page 1 of ') !== false
        && strpos($pdfRaw, 'Page 2 of ') !== false
        && strpos($pdfRaw, 'Rs. 2,400,000.00') !== false
        && strpos($pdfRaw, 'PEARLO HRMS - OFFICIAL OFFER LETTER') !== false
        && strpos($pdfRaw, 'TERMS AND CONDITIONS') !== false,
        '1. Offer Letter PDF generates valid multi-page %PDF-1.4 with Rs. currency, wrapping, benefits, and terms',
        ['status' => $pdfRes['status'], 'head' => substr($pdfRaw, 0, 150)]
    );

    // 2. Parallel Simultaneous Send (two separate server processes via curl_multi)
    $logBeforePar = file_exists($mailLogFile) ? strlen((string)file_get_contents($mailLogFile)) : 0;
    $parSendRes = parallelReqs([
        ['port' => $ports[0], 'method' => 'PATCH', 'path' => "/api/offer-letters/$offerParSendId/send", 'token' => $hrExec['token'], 'headers' => ['X-Test-Mail-Delay-Ms' => '150']],
        ['port' => $ports[1], 'method' => 'PATCH', 'path' => "/api/offer-letters/$offerParSendId/send", 'token' => $hrExec['token'], 'headers' => ['X-Test-Mail-Delay-Ms' => '150']],
    ]);
    $logSlicePar = file_exists($mailLogFile) ? substr((string)file_get_contents($mailLogFile), $logBeforePar) : '';
    $sendStatuses = [$parSendRes[0]['status'], $parSendRes[1]['status']];
    sort($sendStatuses);
    $dispRow = $db->query("SELECT dispatch_status, attempt_count FROM offer_letter_dispatches WHERE offer_letter_id = $offerParSendId")->fetch(PDO::FETCH_ASSOC);
    $tokCnt = (int)$db->query("SELECT COUNT(*) FROM offer_letter_response_tokens WHERE offer_letter_id = $offerParSendId")->fetchColumn();
    $sentSt = $db->query("SELECT offer_status FROM offer_letters WHERE id = $offerParSendId")->fetchColumn();
    assertTrue(
        $sendStatuses[0] === 200
        && in_array($sendStatuses[1], [400, 409], true)
        && ($dispRow['dispatch_status'] ?? '') === 'Sent'
        && (int)($dispRow['attempt_count'] ?? 0) === 1
        && $tokCnt === 2
        && $sentSt === 'Sent'
        && substr_count($logSlicePar, "ccan_2_$suffix@pearlotest.local") === 1,
        '2. Parallel simultaneous Send produces exactly 1 email dispatch, 1 token set, and Sent status',
        ['statuses' => $sendStatuses, 'disp' => $dispRow]
    );

    // 3. Parallel Simultaneous Accept (same valid Accept token across 2 processes)
    singleReq($ports[0], 'PATCH', "/api/offer-letters/$offerParAccId/send", $hrExec['token']);
    $rawAcc = bin2hex(random_bytes(32));
    $db->prepare("UPDATE offer_letter_response_tokens SET token_hash = ? WHERE offer_letter_id = ? AND action = 'Accept'")
        ->execute([hash('sha256', $rawAcc), $offerParAccId]);

    $parAccRes = parallelReqs([
        ['port' => $ports[0], 'method' => 'POST', 'path' => '/api/offer-response/confirm', 'body' => ['token' => $rawAcc, 'action' => 'accept']],
        ['port' => $ports[1], 'method' => 'POST', 'path' => '/api/offer-response/confirm', 'body' => ['token' => $rawAcc, 'action' => 'accept']],
    ]);
    $accStatuses = [$parAccRes[0]['status'], $parAccRes[1]['status']];
    sort($accStatuses);
    $cand3St = $db->query("SELECT status FROM candidates WHERE id = $cand3")->fetchColumn();
    $histCnt3 = (int)$db->query("SELECT COUNT(*) FROM candidate_status_histories WHERE candidate_id = $cand3 AND to_status = 'Hired'")->fetchColumn();
    $offer3St = $db->query("SELECT offer_status FROM offer_letters WHERE id = $offerParAccId")->fetchColumn();
    assertTrue(
        $accStatuses === [200, 409]
        && $offer3St === 'Accepted'
        && $cand3St === 'Hired'
        && $histCnt3 === 1,
        '3. Parallel simultaneous Accept allows only 1 success and records exactly 1 Hired history row',
        ['statuses' => $accStatuses, 'hist' => $histCnt3]
    );

    // 4. Parallel Accept vs Reject on the same offer
    singleReq($ports[0], 'PATCH', "/api/offer-letters/$offerAccVsRejId/send", $hrExec['token']);
    $rawA4 = bin2hex(random_bytes(32));
    $rawR4 = bin2hex(random_bytes(32));
    $db->prepare("UPDATE offer_letter_response_tokens SET token_hash = ? WHERE offer_letter_id = ? AND action = 'Accept'")
        ->execute([hash('sha256', $rawA4), $offerAccVsRejId]);
    $db->prepare("UPDATE offer_letter_response_tokens SET token_hash = ? WHERE offer_letter_id = ? AND action = 'Reject'")
        ->execute([hash('sha256', $rawR4), $offerAccVsRejId]);

    $parARRes = parallelReqs([
        ['port' => $ports[0], 'method' => 'POST', 'path' => '/api/offer-response/confirm', 'body' => ['token' => $rawA4, 'action' => 'accept']],
        ['port' => $ports[1], 'method' => 'POST', 'path' => '/api/offer-response/confirm', 'body' => ['token' => $rawR4, 'action' => 'reject']],
    ]);
    $arStatuses = [$parARRes[0]['status'], $parARRes[1]['status']];
    sort($arStatuses);
    $offer4St = $db->query("SELECT offer_status FROM offer_letters WHERE id = $offerAccVsRejId")->fetchColumn();
    $cand4St = $db->query("SELECT status FROM candidates WHERE id = $cand4")->fetchColumn();
    $unusedTok4 = (int)$db->query("SELECT COUNT(*) FROM offer_letter_response_tokens WHERE offer_letter_id = $offerAccVsRejId AND used_at IS NULL")->fetchColumn();
    $hist4 = (int)$db->query("SELECT COUNT(*) FROM candidate_status_histories WHERE candidate_id = $cand4 AND to_status = 'Hired'")->fetchColumn();
    $arValidOutcome = ($offer4St === 'Accepted' && $cand4St === 'Hired' && $hist4 === 1)
        || ($offer4St === 'Rejected' && $cand4St === 'Shortlisted' && $hist4 === 0);
    assertTrue(
        $arStatuses === [200, 409]
        && $unusedTok4 === 0
        && $arValidOutcome,
        '4. Parallel Accept vs Reject lets exactly 1 win, consumes all tokens, and keeps candidate/history consistent',
        ['statuses' => $arStatuses, 'offerSt' => $offer4St, 'candSt' => $cand4St]
    );

    // 5. Failure & Uncertain recovery semantics:
    // 5a) MAIL_DRIVER=fail -> Failed, Draft, retry with MAIL_DRIVER=log succeeds (attempt_count=2)
    $rFail = singleReq($ports[0], 'PATCH', "/api/offer-letters/$offerRecovId/send", $hrExec['token'], null, ['X-Test-Mail-Driver' => 'fail']);
    $dFail = $db->query("SELECT dispatch_status, attempt_count FROM offer_letter_dispatches WHERE offer_letter_id = $offerRecovId")->fetch(PDO::FETCH_ASSOC);
    $rRetry = singleReq($ports[0], 'PATCH', "/api/offer-letters/$offerRecovId/send", $hrExec['token']);
    $dRetry = $db->query("SELECT dispatch_status, attempt_count FROM offer_letter_dispatches WHERE offer_letter_id = $offerRecovId")->fetch(PDO::FETCH_ASSOC);
    assertTrue(
        $rFail['status'] === 502 && ($dFail['dispatch_status'] ?? '') === 'Failed'
        && $rRetry['status'] === 200 && ($dRetry['dispatch_status'] ?? '') === 'Sent' && (int)($dRetry['attempt_count'] ?? 0) === 2,
        '5a. Confirmed provider failure marks Failed (Draft) and allows safe retry',
        ['rFail' => $rFail['status'], 'dFail' => $dFail, 'rRetry' => $rRetry['status'], 'dRetry' => $dRetry]
    );

    // 5b) MAIL_DRIVER=uncertain -> Uncertain (504), Draft, blind retry blocked (409)
    $offerUncId = $mkOffer("COFF-$suffix-UNC", $cand5, 'INR');
    $rUnc = singleReq($ports[0], 'PATCH', "/api/offer-letters/$offerUncId/send", $hrExec['token'], null, ['X-Test-Mail-Driver' => 'uncertain']);
    $rUncRetry = singleReq($ports[0], 'PATCH', "/api/offer-letters/$offerUncId/send", $hrExec['token']);
    $dUnc = $db->query("SELECT dispatch_status FROM offer_letter_dispatches WHERE offer_letter_id = $offerUncId")->fetchColumn();
    $oUncSt = $db->query("SELECT offer_status FROM offer_letters WHERE id = $offerUncId")->fetchColumn();
    assertTrue(
        $rUnc['status'] === 504 && $dUnc === 'Uncertain' && $oUncSt === 'Draft' && $rUncRetry['status'] === 409,
        '5b. Uncertain SMTP timeout marks Uncertain (Draft) and blocks unsafe duplicate retry (409)',
        ['rUnc' => $rUnc['status'], 'rUncRetry' => $rUncRetry['status']]
    );

    // 5c) Post-send DB commit failure -> Uncertain (500), Draft, 0 active tokens, blind retry blocked (409)
    $offerDbFailId = $mkOffer("COFF-$suffix-DBF", $cand5, 'INR');
    $rDbFail = singleReq($ports[0], 'PATCH', "/api/offer-letters/$offerDbFailId/send", $hrExec['token'], null, ['X-Test-Post-Db-Fail' => '1']);
    $rDbRetry = singleReq($ports[0], 'PATCH', "/api/offer-letters/$offerDbFailId/send", $hrExec['token']);
    $dDbFail = $db->query("SELECT dispatch_status FROM offer_letter_dispatches WHERE offer_letter_id = $offerDbFailId")->fetchColumn();
    $tokDbFail = (int)$db->query("SELECT COUNT(*) FROM offer_letter_response_tokens WHERE offer_letter_id = $offerDbFailId")->fetchColumn();
    assertTrue(
        $rDbFail['status'] === 500 && $dDbFail === 'Uncertain' && $tokDbFail === 0 && $rDbRetry['status'] === 409,
        '5c. Post-send DB commit failure marks Uncertain, leaves 0 active tokens, and blocks duplicate retry (409)',
        ['rDbFail' => $rDbFail['status'], 'rDbRetry' => $rDbRetry['status']]
    );
} finally {
    foreach ($procs as $pr) {
        @proc_terminate($pr);
    }
    @unlink($routerScript);
    foreach ([0, 1] as $idx) {
        @unlink("$tmpDir/out_$idx.log");
        @unlink("$tmpDir/err_$idx.log");
    }
    @rmdir($tmpDir);

    if ($mailLogBackup === null) {
        @unlink($mailLogFile);
    } else {
        @file_put_contents($mailLogFile, $mailLogBackup);
    }

    if (!empty($createdOffers)) {
        $in = implode(',', array_map('intval', $createdOffers));
        $db->exec("DELETE FROM offer_letter_dispatches WHERE offer_letter_id IN ($in)");
        $db->exec("DELETE FROM offer_letter_response_tokens WHERE offer_letter_id IN ($in)");
        $db->exec("DELETE FROM offer_letters WHERE id IN ($in)");
    }
    if (!empty($createdCands)) {
        $in = implode(',', array_map('intval', $createdCands));
        $db->exec("DELETE FROM candidate_status_histories WHERE candidate_id IN ($in)");
        $db->exec("DELETE FROM candidates WHERE id IN ($in)");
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
