<?php
declare(strict_types=1);

// Default to in-memory SQLite. Optional MariaDB run uses a new throwaway database.
if (PHP_SAPI !== 'cli') exit;
require_once dirname(__DIR__).'/includes/annotated-limits-v1.php';
require_once dirname(__DIR__).'/includes/browser-share-v2010.php';

function ai_master_key(): ?string { return $GLOBALS['testGuestKey'] ?? null; }

function check_usage_v1(bool $value, string $message): void
{
    if (!$value) throw new RuntimeException($message);
}

$dsn = getenv('VP3_LIMITS_MARIADB_DSN');
$mysql = (bool)$dsn;
$pdo = new PDO($dsn ?: 'sqlite::memory:', getenv('VP3_LIMITS_DB_USER') ?: 'root', getenv('VP3_LIMITS_DB_PASSWORD') ?: '', [
    PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION, PDO::ATTR_EMULATE_PREPARES=>false,
]);
if ($mysql) {
    $database = 'vp3_limits_test_'.bin2hex(random_bytes(8));
    $pdo->exec("CREATE DATABASE `{$database}`");
    $pdo->exec("USE `{$database}`");
} else {
    $pdo->exec('PRAGMA foreign_keys = ON');
}

try {
    $pdo->exec('CREATE TABLE users (id INT UNSIGNED PRIMARY KEY)'.($mysql ? ' ENGINE=InnoDB' : ''));
    $pdo->exec('INSERT INTO users (id) VALUES (1),(2)');
    $now = 1_800_000_000;
    check_usage_v1(!vp3_annotated_limits_ready_v1($pdo), 'No false readiness before upgrade');
    check_usage_v1(vp3_annotated_limit_retry_v1($pdo, 1, 'search_read', $now) === 0, 'Pre-upgrade access');
    check_usage_v1(!vp3_annotated_limits_ready_v1($pdo), 'Never install schema from requests');
    try {
        vp3_annotated_limit_retry_v1($pdo, 1, 'release_state', $now);
        throw new RuntimeException('New features must wait for their usage controls');
    } catch (PDOException) {}
    vp3_annotated_limits_install_v1($pdo);
    check_usage_v1(vp3_annotated_limits_ready_v1($pdo), 'Schema ready');
    $_SERVER['HTTP_X_REQUEST_ID'] = 'untrusted-supplied-id';
    $id = vp3_annotated_request_id_v1();
    check_usage_v1((bool)preg_match('/^[0-9a-f]{16}$/D', $id) && vp3_annotated_request_id_v1() === $id, 'Stable server-issued request ID');

    $cases = [
        'browser_share_create'=>[30,60], 'annotation_publish'=>[30,60], 'annotation_comment'=>[60,60],
        'source_follow'=>[60,60], 'research_write'=>[60,60], 'media_upload'=>[60,60],
        'live_create'=>[10,600], 'live_send'=>[120,60], 'live_read'=>[240,60],
        'source_observe'=>[60,60], 'claim_create'=>[20,3600], 'report_create'=>[20,3600],
        'search_read'=>[120,60], 'search_write'=>[60,60], 'release_state'=>[120,60],
    ];
    foreach ($cases as $scope => [$capacity, $window]) {
        for ($n = 0; $n < $capacity; $n++) {
            check_usage_v1(vp3_annotated_limit_retry_v1($pdo, 1, $scope, $now) === 0, "Early throttle at {$scope} {$n}");
        }
        check_usage_v1(vp3_annotated_limit_retry_v1($pdo, 1, $scope, $now+2) === $window-2, "Wait for {$scope}");
        check_usage_v1(vp3_annotated_limit_retry_v1($pdo, 1, $scope, $now+$window-1) === 1, "Positive Retry-After for {$scope}");
        check_usage_v1(vp3_annotated_limit_retry_v1($pdo, 2, $scope, $now) === 0, "Account isolation for {$scope}");
        check_usage_v1(vp3_annotated_limit_retry_v1($pdo, 1, $scope, $now+$window) === 0, "Reset {$scope}");
        check_usage_v1(vp3_annotated_limit_retry_v1($pdo, 1, $scope, $now) > 0, "Delayed request cannot reset {$scope}");
    }
    vp3_annotated_limits_install_v1($pdo);
    $rows = $pdo->query('SELECT COUNT(*) FROM annotated_limits_v1 WHERE hit_count=1')->fetchColumn();
    check_usage_v1((int)$rows === count($cases)*2, 'Bounded counters survive reinstall');
    $pdo->exec('DELETE FROM users WHERE id=2');
    check_usage_v1((int)$pdo->query('SELECT COUNT(*) FROM annotated_limits_v1')->fetchColumn() === count($cases), 'Account removal clears usage');
    $pdo->beginTransaction();
    check_usage_v1(vp3_annotated_limit_retry_v1($pdo, 1, 'browser_share_create', $now+60) === 0, 'Charge inside share transaction');
    $pdo->rollBack();
    check_usage_v1((int)$pdo->query("SELECT hit_count FROM annotated_limits_v1 WHERE rate_scope='browser_share_create'")->fetchColumn() === 1, 'Failed share rolls back usage');
    $_SERVER['REMOTE_ADDR'] = '192.0.2.12';
    check_usage_v1(str_starts_with(vp3_annotated_limit_subject_v1(0, 'search_read', $now), 'g:anonymous:'), 'No IP-derived guest key without a secret');
    $GLOBALS['testGuestKey'] = random_bytes(32);
    $first = vp3_annotated_limit_subject_v1(0, 'search_read', $now);
    $_SERVER['HTTP_X_FORWARDED_FOR'] = '192.0.2.99';
    check_usage_v1($first === vp3_annotated_limit_subject_v1(0, 'search_read', $now+1), 'Forwarded header cannot split guest budget');
    check_usage_v1(!str_contains($first, $_SERVER['REMOTE_ADDR']) && $first !== vp3_annotated_limit_subject_v1(0, 'search_read', $now+86400), 'Guest keys rotate and contain no IP');
    $_SERVER['REMOTE_ADDR'] = '192.0.2.13';
    check_usage_v1($first !== vp3_annotated_limit_subject_v1(0, 'search_read', $now), 'Guest isolation');
    check_usage_v1(vp3_annotated_limit_retry_v1($pdo, 0, 'search_read', $now) === 0, 'Guest search remains available');
    check_usage_v1(vp3_annotated_limit_retry_v1($pdo, 0, 'live_read', $now) === 0, 'Guest room reads remain available');
    try {
        vp3_annotated_limit_retry_v1($pdo, 0, 'media_upload', $now);
        throw new RuntimeException('Anonymous writes must not use public fallback');
    } catch (InvalidArgumentException) {}

    if ($mysql) {
        $pdo->exec('CREATE TABLE browser_shares_v2010 (device_id INT, created_at DATETIME)');
        $pdo->exec('INSERT INTO browser_shares_v2010 VALUES '.implode(',', array_fill(0, 300, '(77,DATE_SUB(NOW(),INTERVAL 50 MINUTE))')));
        vp3_browser_share_enforce_rate_v2010($pdo, 78);
        try {
            vp3_browser_share_enforce_rate_v2010($pdo, 77);
            throw new RuntimeException('Device guard must remain active');
        } catch (VP3BrowserShareExceptionV2010 $e) {
            check_usage_v1($e->httpStatus===429 && $e->retryAfter>590 && $e->retryAfter<=601, 'Existing hourly device quota has a real retry delay');
        }
    }

    // Exercise the same response path used by the API controllers, including
    // their existing response envelope. Keep a full counter through rollover.
    $pdo->prepare("UPDATE annotated_limits_v1 SET hit_count=120, window_start=? WHERE rate_scope='release_state'")
        ->execute([time()+60]);
    $capture = static function (int $status, array $payload) use ($id): never {
        check_usage_v1($status===429 && $payload['error']['code']==='rate_limited', 'HTTP 429 JSON contract');
        check_usage_v1($payload['request_id']===$id, 'Throttle correlated to the current request');
        throw new LengthException('Throttled as expected');
    };
    try {
        vp3_annotated_guard_v1($pdo, 1, 'release_state', $capture);
        throw new RuntimeException('Guard did not return the expected throttle');
    } catch (LengthException) {}

    $pdo->exec('ALTER TABLE annotated_limits_v1 DROP COLUMN hit_count');
    check_usage_v1(!vp3_annotated_limits_ready_v1($pdo), 'Partial schema is not ready');
    try {
        vp3_annotated_limit_retry_v1($pdo, 1, 'search_read', $now);
        throw new RuntimeException('Partial schema cannot silently bypass a quota');
    } catch (PDOException) {}
    echo 'Annotated usage limits passed for 15 scopes on '.($mysql ? 'MariaDB' : 'SQLite').PHP_EOL;
} finally {
    if ($mysql) $pdo->exec("DROP DATABASE `{$database}`");
}
