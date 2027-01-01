<?php
declare(strict_types=1);

/**
 * HolidayYearFilterAndPermissionsTest.php
 *
 * Verifies organization-wide Holiday visibility across all years by default,
 * optional ?year=YYYY / ?year=all filtering, global duplicate-date rejection,
 * and role-based create/update/delete permissions.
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

$port = 18119;
$tmpDir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'hrms_hol_' . uniqid();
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
    fwrite(STDERR, "Failed to start test HTTP server\n");
    exit(1);
}

$ready = false;
for ($i = 0; $i < 40; $i++) {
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
    fwrite(STDERR, "Test HTTP server failed to become ready\n");
    exit(1);
}

function apiCall(string $method, string $path, int $userId, ?array $body = null): array {
    global $port;
    $token = Auth::generateToken($userId);
    $headers = [
        'Accept: application/json',
        'Authorization: Bearer ' . $token,
    ];
    $opts = [
        'http' => [
            'method' => $method,
            'ignore_errors' => true,
            'timeout' => 10,
        ],
    ];
    if ($body !== null) {
        $headers[] = 'Content-Type: application/json';
        $opts['http']['content'] = json_encode($body);
    }
    $opts['http']['header'] = implode("\r\n", $headers);
    $ctx = stream_context_create($opts);
    $raw = @file_get_contents("http://127.0.0.1:$port$path", false, $ctx);
    $status = 0;
    if (!empty($http_response_header) && preg_match('/\s(\d{3})\s/', $http_response_header[0], $m)) {
        $status = (int)$m[1];
    }
    return ['status' => $status, 'body' => $raw !== false ? json_decode($raw, true) : null];
}

$createdUserIds = [];
$createdHolidayIds = [];

try {
    $suffix = (string)time() . '_' . rand(100, 999);
    $roleIds = [];
    foreach (['Super Admin', 'HR Admin', 'HR Executive', 'Manager', 'Employee'] as $rName) {
        $rid = $db->query("SELECT id FROM roles WHERE name = " . $db->quote($rName) . " LIMIT 1")->fetchColumn();
        if (!$rid) {
            throw new RuntimeException("Role '$rName' missing in test DB");
        }
        $roleIds[$rName] = (int)$rid;
    }

    $createUser = function (string $tag, string $roleName) use ($db, $roleIds, $suffix, &$createdUserIds): int {
        $email = "hol_{$tag}_{$suffix}@test.local";
        $hash = password_hash('Test@123', PASSWORD_BCRYPT);
        $db->prepare("INSERT INTO users (name, email, password, created_at, updated_at) VALUES (?, ?, ?, NOW(), NOW())")
            ->execute(["HOL $tag", $email, $hash]);
        $uid = (int)$db->lastInsertId();
        $createdUserIds[] = $uid;
        $db->prepare("INSERT INTO model_has_roles (role_id, model_type, model_id) VALUES (?, 'App\\\\Models\\\\User', ?)")
            ->execute([$roleIds[$roleName], $uid]);
        return $uid;
    };

    $saUid = $createUser('sa', 'Super Admin');
    $hraUid = $createUser('hra', 'HR Admin');
    $hreUid = $createUser('hre', 'HR Executive');
    $mgrUid = $createUser('mgr', 'Manager');
    $empUid = $createUser('emp', 'Employee');

    $curYear = (int)date('Y');
    $nextYear = $curYear + 1;
    $dateCur = sprintf('%04d-11-28', $curYear);
    $dateNextSa = sprintf('%04d-11-28', $nextYear);
    $dateNextHra = sprintf('%04d-11-29', $nextYear);
    $dateNextHre = sprintf('%04d-11-30', $nextYear);

    // Ensure clean dates in test DB
    $db->prepare("DELETE FROM holidays WHERE holiday_date IN (?, ?, ?, ?)")->execute([$dateCur, $dateNextSa, $dateNextHra, $dateNextHre]);

    // 1. Super Admin creates current-year & next-year holidays
    $saCur = apiCall('POST', '/api/holidays', $saUid, [
        'name' => "SA Cur $suffix",
        'holiday_date' => $dateCur,
        'holiday_type' => 'National',
    ]);
    $saCurId = (int)($saCur['body']['id'] ?? 0);
    if ($saCurId > 0) $createdHolidayIds[] = $saCurId;

    $saNext = apiCall('POST', '/api/holidays', $saUid, [
        'name' => "SA Next $suffix",
        'holiday_date' => $dateNextSa,
        'holiday_type' => 'Company',
    ]);
    $saNextId = (int)($saNext['body']['id'] ?? 0);
    if ($saNextId > 0) $createdHolidayIds[] = $saNextId;

    assertTrue($saCur['status'] === 200 && $saCurId > 0 && $saNext['status'] === 200 && $saNextId > 0, 'Super Admin creates current-year and next-year holidays (200)', $saNext);

    // 2. HR Admin creates next-year holiday and immediately sees it in default GET /api/holidays
    $hraNext = apiCall('POST', '/api/holidays', $hraUid, [
        'name' => "HRA Next $suffix",
        'holiday_date' => $dateNextHra,
        'holiday_type' => 'Regional',
    ]);
    $hraNextId = (int)($hraNext['body']['id'] ?? 0);
    if ($hraNextId > 0) $createdHolidayIds[] = $hraNextId;
    assertTrue($hraNext['status'] === 200 && $hraNextId > 0, 'HR Admin creates next-year holiday (200)', $hraNext);

    $hraList = apiCall('GET', '/api/holidays', $hraUid);
    $hraIds = array_map(fn($r) => (int)$r['id'], $hraList['body']['data'] ?? []);
    assertTrue(
        $hraList['status'] === 200
        && in_array($saCurId, $hraIds, true)
        && in_array($saNextId, $hraIds, true)
        && in_array($hraNextId, $hraIds, true),
        'HR Admin default GET /api/holidays immediately shows current-year and next-year org-wide holidays'
    );

    // 3. HR Executive sees org-wide holidays and creates own holiday
    $hreList = apiCall('GET', '/api/holidays', $hreUid);
    $hreIds = array_map(fn($r) => (int)$r['id'], $hreList['body']['data'] ?? []);
    assertTrue(
        $hreList['status'] === 200 && in_array($hraNextId, $hreIds, true) && in_array($saCurId, $hreIds, true),
        'HR Executive sees organization-wide holidays across years'
    );

    $hreNext = apiCall('POST', '/api/holidays', $hreUid, [
        'name' => "HRE Next $suffix",
        'holiday_date' => $dateNextHre,
        'holiday_type' => 'Optional',
    ]);
    $hreNextId = (int)($hreNext['body']['id'] ?? 0);
    if ($hreNextId > 0) $createdHolidayIds[] = $hreNextId;
    assertTrue($hreNext['status'] === 200 && $hreNextId > 0, 'HR Executive creates holiday on unused date (200)', $hreNext);

    // 4. Duplicate date globally rejected regardless of creator role
    $dupHre = apiCall('POST', '/api/holidays', $hreUid, [
        'name' => 'Dup by HRE',
        'holiday_date' => $dateNextHra,
        'holiday_type' => 'Company',
    ]);
    $dupSa = apiCall('POST', '/api/holidays', $saUid, [
        'name' => 'Dup by SA',
        'holiday_date' => $dateNextHre,
        'holiday_type' => 'Company',
    ]);
    assertTrue($dupHre['status'] === 422 && $dupSa['status'] === 422, 'Duplicate holiday_date globally rejected with 422 regardless of creator role');

    // 5. Explicit year filter & year=all & invalid year
    $onlyCur = apiCall('GET', "/api/holidays?year=$curYear", $saUid);
    $onlyCurIds = array_map(fn($r) => (int)$r['id'], $onlyCur['body']['data'] ?? []);
    assertTrue(
        $onlyCur['status'] === 200 && in_array($saCurId, $onlyCurIds, true) && !in_array($hraNextId, $onlyCurIds, true),
        "GET /api/holidays?year=$curYear returns only $curYear holidays"
    );

    $onlyNext = apiCall('GET', "/api/holidays?year=$nextYear", $saUid);
    $onlyNextIds = array_map(fn($r) => (int)$r['id'], $onlyNext['body']['data'] ?? []);
    assertTrue(
        $onlyNext['status'] === 200 && in_array($hraNextId, $onlyNextIds, true) && !in_array($saCurId, $onlyNextIds, true),
        "GET /api/holidays?year=$nextYear returns only $nextYear holidays"
    );

    $allParam = apiCall('GET', '/api/holidays?year=all', $saUid);
    $allParamIds = array_map(fn($r) => (int)$r['id'], $allParam['body']['data'] ?? []);
    assertTrue(
        $allParam['status'] === 200 && in_array($saCurId, $allParamIds, true) && in_array($hraNextId, $allParamIds, true) && in_array($hreNextId, $allParamIds, true),
        'GET /api/holidays?year=all returns holidays across all years'
    );

    $invalidYear = apiCall('GET', '/api/holidays?year=abc', $saUid);
    assertTrue($invalidYear['status'] === 422, 'Invalid year query parameter rejected with 422');

    // 6. Manager and Employee visibility & write restrictions
    foreach ([['Manager', $mgrUid], ['Employee', $empUid]] as [$roleLabel, $uid]) {
        $list = apiCall('GET', '/api/holidays', $uid);
        $ids = array_map(fn($r) => (int)$r['id'], $list['body']['data'] ?? []);
        assertTrue(
            $list['status'] === 200 && in_array($saCurId, $ids, true) && in_array($hraNextId, $ids, true),
            "$roleLabel sees organization-wide holidays across years (200)"
        );
        $postDenied = apiCall('POST', '/api/holidays', $uid, [
            'name' => 'Unauthorized',
            'holiday_date' => sprintf('%04d-12-01', $nextYear),
            'holiday_type' => 'Company',
        ])['status'] === 403;
        $putDenied = apiCall('PUT', "/api/holidays/$hraNextId", $uid, [
            'name' => 'Unauthorized Put',
            'holiday_date' => $dateNextHra,
            'holiday_type' => 'Company',
        ])['status'] === 403;
        $delDenied = apiCall('DELETE', "/api/holidays/$hraNextId", $uid)['status'] === 403;
        assertTrue($postDenied && $putDenied && $delDenied, "$roleLabel blocked from POST, PUT, DELETE holidays (403)");
    }

    // 7. Existing PUT / DELETE permissions preserved
    $hrePut = apiCall('PUT', "/api/holidays/$hreNextId", $hreUid, [
        'name' => "HRE Updated $suffix",
        'holiday_date' => $dateNextHre,
        'holiday_type' => 'Optional',
    ]);
    $hreDel = apiCall('DELETE', "/api/holidays/$hreNextId", $hreUid);
    assertTrue($hrePut['status'] === 200 && $hreDel['status'] === 403, 'HR Executive can PUT (200) but remains blocked from DELETE (403)');

    $hraDel = apiCall('DELETE', "/api/holidays/$hreNextId", $hraUid);
    $saDel = apiCall('DELETE', "/api/holidays/$saNextId", $saUid);
    assertTrue($hraDel['status'] === 200 && $saDel['status'] === 200, 'HR Admin and Super Admin retain DELETE holiday permission (200)');
} finally {
    proc_terminate($serverProc);
    @proc_close($serverProc);

    if (!empty($createdHolidayIds)) {
        $inH = implode(',', array_map('intval', $createdHolidayIds));
        $db->exec("DELETE FROM holidays WHERE id IN ($inH)");
    }
    if (!empty($createdUserIds)) {
        $inU = implode(',', array_map('intval', $createdUserIds));
        $db->exec("DELETE FROM model_has_roles WHERE model_id IN ($inU)");
        $db->exec("DELETE FROM users WHERE id IN ($inU)");
    }
    @array_map('unlink', glob($tmpDir . DIRECTORY_SEPARATOR . '*'));
    @rmdir($tmpDir);
}

echo "\nSUMMARY: Passed=$passed, Failed=$failed\n";
exit($failed > 0 ? 1 : 0);
