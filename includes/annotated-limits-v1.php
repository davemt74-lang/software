<?php
declare(strict_types=1);
require_once __DIR__.'/annotated-schema-v1.php';

/** Server-owned trace, shared with the DDD process record when enabled. */
function vp3_annotated_request_id_v1(): string
{
    static $id = null;
    if ($id === null) {
        $trace = method_exists('Vp3CloudProcessV1', 'requestId') ? Vp3CloudProcessV1::requestId() : '';
        $id = $trace !== '' ? $trace : bin2hex(random_bytes(8));
        if (!headers_sent()) {
            header('X-VP3-Request-ID: '.$id);
            header('Access-Control-Expose-Headers: X-VP3-Request-ID, Retry-After', false);
        }
    }
    return $id;
}

/** Install only from setup or upgrade. One current window per subject and action. */
function vp3_annotated_limits_install_v1(PDO $pdo): void
{
    $sqlite = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite';
    $engine = $sqlite ? '' : ' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci';
    $index = $sqlite ? '' : ', INDEX idx_annotated_limits_expiry_v1 (window_start)';
    $pdo->exec("CREATE TABLE IF NOT EXISTS annotated_limits_v1 (
        subject_key VARCHAR(68) NOT NULL,
        rate_scope VARCHAR(40) NOT NULL,
        user_id INT UNSIGNED NULL,
        window_start BIGINT NOT NULL,
        hit_count INT NOT NULL,
        PRIMARY KEY (subject_key, rate_scope),
        CONSTRAINT fk_annotated_limits_user_v1 FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
        {$index}
    ){$engine}");
    if ($sqlite) {
        $pdo->exec('CREATE INDEX IF NOT EXISTS idx_annotated_limits_expiry_v1 ON annotated_limits_v1(window_start)');
        $pdo->exec('CREATE INDEX IF NOT EXISTS idx_annotated_limits_user_v1 ON annotated_limits_v1(user_id)');
    }
    if (!vp3_annotated_limits_ready_v1($pdo)) {
        throw new RuntimeException('Annotated usage controls are unavailable. Check the database upgrade.');
    }
}

function vp3_annotated_limits_ready_v1(PDO $pdo): bool
{
    try {
        return $pdo->query('SELECT subject_key, rate_scope, user_id, window_start, hit_count FROM annotated_limits_v1 WHERE 1=0') !== false
            && vp3_annotated_key_ready_v1($pdo, 'annotated_limits_v1', ['subject_key','rate_scope']);
    } catch (PDOException) {
        return false;
    }
}

/** Each scope is shared by web and paired devices. Values are [requests, seconds]. */
function vp3_annotated_limit_policy_v1(string $scope): array
{
    return match ($scope) {
        'browser_share_create', 'annotation_publish' => [30, 60],
        'media_upload', 'annotation_comment', 'source_follow', 'research_write',
        'source_observe', 'search_write' => [60, 60],
        'live_create' => [10, 600],
        'live_send', 'search_read', 'release_state' => [120, 60],
        'live_read' => [240, 60],
        'claim_create', 'report_create' => [20, 3600],
        default => throw new InvalidArgumentException('Unknown Annotated usage control.'),
    };
}

function vp3_annotated_limit_subject_v1(int $userId, string $scope, int $now): string
{
    if ($userId > 0) {
        return 'u:'.$userId;
    }
    if (!in_array($scope, ['search_read', 'live_read'], true)) {
        throw new InvalidArgumentException('A signed-in account is required.');
    }
    // Public reads have no account. Rotate their pseudonyms daily and never
    // trust client-supplied forwarding headers or store network addresses.
    $ip = (string)($_SERVER['REMOTE_ADDR'] ?? '');
    $key = function_exists('ai_master_key') ? ai_master_key() : null;
    $day = gmdate('Y-m-d', $now);
    // Without an installation secret the only safe fallback is an anonymous pool.
    if (!is_string($key) || $key === '') return 'g:anonymous:'.$day;
    return 'g:'.hash_hmac('sha256', "annotated-guest-v1|{$day}|{$ip}", $key);
}

/** Zero admits the request. A positive result is seconds until the next window. */
function vp3_annotated_limit_retry_v1(PDO $pdo, int $userId, string $scope, ?int $now = null): int
{
    [$limit, $seconds] = vp3_annotated_limit_policy_v1($scope);
    $now ??= time();
    $start = intdiv($now, $seconds) * $seconds;
    $subject = vp3_annotated_limit_subject_v1($userId, $scope, $now);
    // Compare and consume in one statement, including in a caller's transaction.
    // A delayed request must never reset a newer counter. VP3's PDO connection
    // uses changed rows (MYSQL_ATTR_FOUND_ROWS is off), so a capped upsert is 0.
    $sql = 'INSERT INTO annotated_limits_v1 (subject_key, rate_scope, user_id, window_start, hit_count)
            VALUES (?, ?, ?, ?, 1) ';
    if ($pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite') {
        $sql .= "ON CONFLICT(subject_key, rate_scope) DO UPDATE SET
            hit_count=CASE WHEN window_start<excluded.window_start THEN 1 ELSE hit_count+1 END,
            window_start=excluded.window_start
            WHERE window_start<excluded.window_start OR (window_start=excluded.window_start AND hit_count<{$limit})";
    } else {
        $sql .= "ON DUPLICATE KEY UPDATE
            hit_count=CASE WHEN window_start<VALUES(window_start) THEN 1
                           WHEN window_start=VALUES(window_start) AND hit_count<{$limit} THEN hit_count+1
                           ELSE hit_count END,
            window_start=GREATEST(window_start, VALUES(window_start))";
    }
    try {
        $stmt = $pdo->prepare($sql);
        $stmt->execute([$subject, $scope, $userId > 0 ? $userId : null, $start]);
        return $stmt->rowCount() > 0 ? 0 : $start + $seconds - $now;
    } catch (PDOException $error) {
        // Keep pre-existing routes usable while an installation awaits upgrade.
        // Never treat a storage error, invalid column or denied access as "absent".
        $missing = (($error->errorInfo[1] ?? null) === 1146 &&
            str_contains($error->getMessage(), ".annotated_limits_v1'")) ||
            str_ends_with($error->getMessage(), 'no such table: annotated_limits_v1');
        if ($missing && $scope !== 'release_state') {
            if (!headers_sent()) {
                header('X-VP3-Usage-Control: upgrade-required');
            }
            return 0;
        }
        throw $error;
    }
}

function vp3_annotated_guard_v1(PDO $pdo, int $userId, string $scope, ?callable $respond = null): void
{
    $requestId = vp3_annotated_request_id_v1();
    try {
        $retry = vp3_annotated_limit_retry_v1($pdo, $userId, $scope);
        if ($retry === 0) {
            return;
        }
        $status = 429;
        $error = ['code'=>'rate_limited', 'message'=>'Too many requests. Try again shortly.'];
        header('Retry-After: '.$retry);
    } catch (Throwable) {
        error_log('Annotated usage control unavailable ['.$requestId.']');
        $status = 503;
        $error = ['code'=>'service_unavailable', 'message'=>'Usage controls are temporarily unavailable.'];
    }
    $payload = ['ok'=>false, 'request_id'=>$requestId, 'error'=>$error];
    if ($respond !== null) {
        $respond($status, $payload);
    }
    http_response_code($status);
    header('Content-Type: application/json; charset=UTF-8');
    echo json_encode($payload);
    exit;
}
