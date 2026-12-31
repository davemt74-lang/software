<?php
declare(strict_types=1);

// The selector locates a profile. Only a random validator can restore it.
// PHP sessions are still short-lived and all authorization gates still apply.
const VP3_WEB_COOKIE = '__Host-vp3-browser-v1';
const VP3_WEB_PENDING = '__Host-vp3-signout-v1';
const VP3_WEB_LIFETIME = 365 * 86400;
const VP3_WEB_RETENTION = 35 * 86400;
const VP3_WEB_OVERLAP = 45;

function vp3_web_diag_v1(string $reason): void
{
    if (method_exists('Vp3CloudProcessV1', 'decision')) Vp3CloudProcessV1::decision('auth', $reason);
}

function vp3_web_schema_ready_v1(PDO $db): bool
{
    try {
        $db->query('SELECT id, credential_hash, previous_hash, previous_until, password_revision, revoked_at,
                           user_id, restored_at, last_active_at, expires_at FROM vp3_web_logins_v1 WHERE 1=0');
        return true;
    } catch (Throwable) { return false; }
}

function vp3_web_upgrade_ready_v1(?PDO $db): bool
{
    if (!$db || !vp3_web_schema_ready_v1($db)) return false;
    try {
        $db->query('SELECT login_id, tab_key, first_seq, last_seq, start_at, end_at, is_active, has_gap
                    FROM vp3_usage_intervals_v1 WHERE 1=0');
        return true;
    } catch (Throwable) { return false; }
}

function vp3_web_install_v1(PDO $db): void
{
    if ($db->inTransaction()) throw new LogicException('Install browser tables outside a transaction.');
    foreach (['web-logins-v1', 'usage-intervals-v1'] as $table) {
        $sql = file_get_contents(dirname(__DIR__).'/sql/'.$table.'.sql');
        if (!$sql) throw new RuntimeException('Missing browser schema.');
        $db->exec($sql);
    }
    if (!vp3_web_upgrade_ready_v1($db)) throw new RuntimeException('Browser schema incomplete.');
}

function vp3_web_labels_v1(string $ua): array
{
    $ua = substr($ua, 0, 512);
    $device = match (true) {
        (bool)preg_match('/iPad|Tablet|Android(?!.*Mobile)/i', $ua) => 'Tablet',
        (bool)preg_match('/Mobile|iPhone|Android/i', $ua) => 'Phone',
        (bool)preg_match('/Windows|Macintosh|X11|CrOS/i', $ua) => 'Computer',
        default => 'Unknown'
    };
    $browser = match (true) {
        (bool)preg_match('~Edg(e|A|iOS)?/~', $ua) => 'Edge',
        str_contains($ua, 'OPR/') => 'Opera',
        (bool)preg_match('~Firefox/|FxiOS/~', $ua) => 'Firefox',
        (bool)preg_match('~Chrome/|CriOS/~', $ua) => 'Chrome',
        str_contains($ua, 'Safari/') => 'Safari',
        default => 'Unknown'
    };
    $platform = match (true) {
        (bool)preg_match('/iPhone|iPad|iPod/', $ua) => 'iOS',
        str_contains($ua, 'Android') => 'Android',
        str_contains($ua, 'Windows') => 'Windows',
        str_contains($ua, 'CrOS') => 'ChromeOS',
        str_contains($ua, 'Macintosh') => 'macOS',
        str_contains($ua, 'Linux') => 'Linux',
        default => 'Unknown'
    };
    return [$device, $browser, $platform];
}

function vp3_web_enabled_v1(): bool
{
    // Behind an HTTPS terminator the public origin must be set by the operator.
    return PHP_SAPI !== 'cli' && !headers_sent() && session_status() === PHP_SESSION_ACTIVE
        && site_config('web_login_enabled', true)
        && ((!empty($_SERVER['HTTPS']) && strtolower((string)$_SERVER['HTTPS']) !== 'off')
            || parse_url((string)site_config('base_url',''), PHP_URL_SCHEME) === 'https');
}

function vp3_web_document_v1(): bool
{
    if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'GET' || !vp3_web_enabled_v1()) return false;
    $path = (string)($_SERVER['SCRIPT_NAME'] ?? '');
    return !preg_match('~/(api|workers|jobs|cron)/~', $path)
        && ($_SERVER['HTTP_SEC_FETCH_DEST'] ?? 'document') === 'document'
        && str_contains((string)($_SERVER['HTTP_ACCEPT'] ?? ''), 'text/html')
        && !str_contains(strtolower(($_SERVER['HTTP_SEC_PURPOSE'] ?? '').($_SERVER['HTTP_PURPOSE'] ?? '')), 'prefetch');
}

function vp3_web_cookie_v1(string $value, string $name = VP3_WEB_COOKIE): void
{
    if (!setcookie($name, $value, ['expires'=>$value === '' ? 1 : time()+VP3_WEB_LIFETIME,
        'secure'=>true,'httponly'=>true,'samesite'=>'Lax','path'=>'/'])) {
        throw new RuntimeException('Could not set browser authorization.');
    }
}

function vp3_web_decode_v1(mixed $value): ?array
{
    if (!is_string($value) || !preg_match('/\A([0-9a-f]{32})\.([0-9a-f]{64})\z/D',$value,$m)) return null;
    return [$m[1], hash('sha256',$m[2])];
}

function vp3_web_unavailable_v1(): never
{
    if (session_status() === PHP_SESSION_ACTIVE) session_write_close();
    http_response_code(503);
    header('Retry-After: 3');
    header('Cache-Control: private, no-store');
    if (str_contains((string)($_SERVER['SCRIPT_NAME'] ?? ''),'/api/')
        || !str_contains((string)($_SERVER['HTTP_ACCEPT'] ?? ''),'text/html')) {
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(['ok'=>false,'error'=>'Account check temporarily unavailable.','retryable'=>true]);
        exit;
    }
    header('Content-Type: text/html; charset=utf-8');
    $pending = !empty($_SESSION['vp3_logout_pending']) || isset($_COOKIE[VP3_WEB_PENDING]);
    $href = $pending || ($_SERVER['REQUEST_METHOD'] ?? '') !== 'GET' ? url('/home.php') : '';
    echo '<!doctype html><html lang="en"><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">'
        .'<title>VP3 · Reconnecting</title><main style="max-width:34em;margin:15vh auto;padding:1.5em;font:17px/1.5 system-ui">'
        .'<h1>'.($pending ? 'Sign-out pending' : 'Reconnecting to VP3').'</h1><p>'
        .($pending ? 'Access on this browser is paused. Retry to confirm sign-out when the connection returns.'
                   : 'VP3 could not verify your account right now. Your sign-in has been preserved. Please try again in a moment.')
        .'</p><a href="'.e($href).'">Retry</a></main></html>';
    exit;
}

function vp3_web_issue_v1(PDO $db, int $uid, string $revision): void
{
    if (!vp3_web_enabled_v1() || !vp3_web_schema_ready_v1($db)) return;
    // A short owner-lock conflict cannot turn a valid password into a login
    // failure. The next authenticated document retries enrolling this session.
    $write = static fn() => vp3_web_create_v1($db,$uid,$revision);
    try {
        if (function_exists('request_performance_poll_transaction_v1')) request_performance_poll_transaction_v1($db,$write);
        else $write();
    } catch (PDOException) {
        vp3_web_diag_v1('retry');
        error_log('VP3 browser registration deferred.');
    }
}

function vp3_web_create_v1(PDO $db, int $uid, string $revision): void
{
    $id = bin2hex(random_bytes(16));
    $secret = bin2hex(random_bytes(32));
    $now = time();
    [$device,$browser,$platform] = vp3_web_labels_v1((string)($_SERVER['HTTP_USER_AGENT'] ?? ''));
    // Only replace a profile for which this browser proved possession.
    // Never infer a device match from the label, address or user agent.
    $old = vp3_web_decode_v1($_COOKIE[VP3_WEB_COOKIE] ?? null);
    $own = $old && !$db->inTransaction();
    if ($own) $db->beginTransaction();
    try {
        $q = $db->prepare('INSERT INTO vp3_web_logins_v1
            (id,user_id,credential_hash,password_revision,device,browser,platform,signed_in_at,last_seen_at,expires_at)
            VALUES(?,?,?,?,?,?,?,?,?,?)');
        // A successful insert alone does not confirm receipt of the cookie.
        $q->execute([$id,$uid,hash('sha256',$secret),$revision,$device,$browser,$platform,$now,0,$now+VP3_WEB_LIFETIME]);
        if ($old) {
            $replace = $db->prepare("UPDATE vp3_web_logins_v1 SET revoked_at=?, revoke_reason='replaced',
                previous_hash=NULL, previous_until=NULL WHERE id=? AND user_id=? AND password_revision=?
                AND revoked_at IS NULL AND expires_at>? AND (credential_hash=? OR (previous_hash=? AND previous_until>?))");
            $replace->execute([$now,$old[0],$uid,$revision,$now,$old[1],$old[1],$now]);
        }
        if ($own) $db->commit();
    } catch (Throwable $error) {
        if ($own && $db->inTransaction()) $db->rollBack();
        throw $error;
    }
    vp3_web_cookie_v1($id.'.'.$secret);
    $_SESSION['vp3_web_login'] = $id;
    $_SESSION['vp3_web_checked'] = $now;
    $_SESSION['vp3_web_confirm'] = true;
    vp3_web_diag_v1('signed_in');
}

function vp3_web_session_valid_v1(PDO $db, array $session): bool
{
    if (!isset($session['vp3_web_login'])) return true;
    $q = $db->prepare('SELECT password_revision FROM vp3_web_logins_v1
        WHERE id=? AND user_id=? AND revoked_at IS NULL AND expires_at>?');
    $q->execute([$session['vp3_web_login'],$session['user_id'] ?? 0,time()]);
    $value = $q->fetchColumn();
    return is_string($value) && hash_equals($value, (string)($session['auth_password_fingerprint'] ?? ''));
}

// The same pending response must be safe to deliver twice, in either order.
// The browser holds the raw random validator. Only its digest is in the DB.
// Scope the successor to the profile, its server-side revision and the ORIGINAL
// expiry. Neither a DB snapshot nor the old cookie alone yields the successor.
function vp3_web_successor_v1(string $id, string $revision, int $expiry): string
{
    $validator = substr((string)$_COOKIE[VP3_WEB_COOKIE],33);
    return hash_hmac('sha256','vp3-browser-renew-v1|'.$id.'|'.$expiry.'|'.$validator,$revision);
}

// Only a top-level navigation can renew or acknowledge a credential. Keep the
// last confirmed validator until its own deadline or a successful round trip.
// After acknowledgement the existing short parallel-tab overlap applies.
function vp3_web_restore_v1(PDO $db, array $token, bool $returning): bool
{
    [$id,$hash] = $token;
    $now = time();
    $q = $db->prepare('SELECT b.*,u.is_active,u.password_hash FROM vp3_web_logins_v1 b
        JOIN users u ON u.id=b.user_id WHERE b.id=?');
    for ($attempt=0; $attempt<2; ++$attempt) {
        $q->execute([$id]);
        $row = $q->fetch(PDO::FETCH_ASSOC);
        if (!$row || $row['revoked_at'] !== null || (int)$row['expires_at'] <= $now) {
            vp3_web_diag_v1(!$row ? 'invalid' : ($row['revoked_at'] !== null ? 'revoked' : 'expired'));
            return false;
        }
        $uid = (int)$row['user_id'];
        $current = hash_equals($row['credential_hash'],$hash);
        if (!$current && ((int)$row['previous_until'] <= $now || !hash_equals((string)$row['previous_hash'],$hash))) {
            vp3_web_diag_v1('invalid');
            return false;
        }
        $revision = auth_password_fingerprint($uid,$row['password_hash']);
        if ((int)$row['is_active'] !== 1 || !hash_equals($row['password_revision'],$revision)) {
            vp3_web_diag_v1((int)$row['is_active'] !== 1 ? 'disabled' : 'changed');
            vp3_web_revoke_v1($db,$uid,$id,'credential_changed');
            return false;
        }
        if (!$returning && ($_SESSION['vp3_web_login'] !== $id || (int)$_SESSION['user_id'] !== $uid
            || !hash_equals((string)$_SESSION['auth_password_fingerprint'],$revision))) return false;
        $previousUntil = (int)$row['previous_until'];
        $pending = $previousUntil > $now + VP3_WEB_OVERLAP;
        $confirm = false;
        if ($current && $pending) {
            $ack = $db->prepare('UPDATE vp3_web_logins_v1 SET previous_until=?, last_seen_at=?
                WHERE id=? AND credential_hash=? AND previous_until=? AND password_revision=?
                AND revoked_at IS NULL AND expires_at>?');
            $ack->execute([$now+VP3_WEB_OVERLAP,$now,$id,$hash,$previousUntil,$revision,$now]);
            if ($ack->rowCount() !== 1) continue;
        } elseif (!$current && $pending) {
            $confirm = true;
            // A simultaneous tab never competes with the initial response.
            // After a lost response, reissue exactly the committed candidate.
            if ((int)$row['last_seen_at'] <= $now - VP3_WEB_OVERLAP) {
                $secret = vp3_web_successor_v1($id,$revision,$previousUntil);
                if (!hash_equals($row['credential_hash'],hash('sha256',$secret))) return false;
                $resume = $db->prepare('UPDATE vp3_web_logins_v1 SET last_seen_at=?
                    WHERE id=? AND credential_hash=? AND previous_hash=? AND previous_until=?
                    AND last_seen_at=? AND password_revision=? AND revoked_at IS NULL AND expires_at>?');
                $resume->execute([$now,$id,$row['credential_hash'],$hash,$previousUntil,$row['last_seen_at'],$revision,$now]);
                if ($resume->rowCount() !== 1) continue;
                vp3_web_cookie_v1($id.'.'.$secret);
            }
        } elseif ($current && ($returning || (int)$row['expires_at'] < $now + VP3_WEB_LIFETIME - 86400)) {
            $expiry = (int)$row['expires_at'];
            $secret = vp3_web_successor_v1($id,$revision,$expiry);
            $rotate = $db->prepare('UPDATE vp3_web_logins_v1 SET previous_hash=credential_hash,previous_until=?,
                credential_hash=?,last_seen_at=?,expires_at=?'.($returning?',restored_at=?':'').'
                WHERE id=? AND credential_hash=? AND password_revision=? AND revoked_at IS NULL AND expires_at>?');
            $args = [$expiry,hash('sha256',$secret),$now,$now+VP3_WEB_LIFETIME];
            if ($returning) $args[]=$now;
            $rotate->execute([...$args,$id,$hash,$revision,$now]);
            if ($rotate->rowCount() !== 1) continue;
            vp3_web_cookie_v1($id.'.'.$secret);
            $confirm = true;
        } elseif (!$returning && (int)$row['last_seen_at'] < $now-300) {
            $db->prepare('UPDATE vp3_web_logins_v1 SET last_seen_at=? WHERE id=? AND last_seen_at<? AND revoked_at IS NULL')
                ->execute([$now,$id,$now-300]);
        }
        if ($returning) {
            if (!session_regenerate_id(true)) throw new RuntimeException('Cannot rotate application session.');
            $_SESSION = ['user_id'=>$uid,'auth_password_fingerprint'=>$revision,
                'vp3_web_login'=>$id,'csrf_token'=>bin2hex(random_bytes(32))];
            reset_current_user_cache();
            vp3_web_diag_v1('restored');
        }
        if ($confirm) $_SESSION['vp3_web_confirm'] = true;
        else unset($_SESSION['vp3_web_confirm']);
        return true;
    }
    throw new RuntimeException('Concurrent sign-in change.');
}

function vp3_web_revoke_v1(PDO $db, int $uid, string $id, string $reason): void
{
    $q = $db->prepare('UPDATE vp3_web_logins_v1 SET revoked_at=?,revoke_reason=?,previous_hash=NULL,
        previous_until=NULL WHERE id=? AND user_id=? AND revoked_at IS NULL');
    $q->execute([time(),$reason,$id,$uid]);
}

function vp3_web_cleanup_v1(PDO $db): void
{
    $cut = time()-VP3_WEB_RETENTION;
    $db->prepare('DELETE FROM vp3_usage_intervals_v1 WHERE end_at < ? LIMIT 500')->execute([$cut]);
    foreach (['revoked_at','expires_at'] as $column) {
        $db->prepare("DELETE FROM vp3_web_logins_v1 WHERE $column < ? LIMIT 100")->execute([$cut]);
    }
}

// Sign-out wins even if a concurrent response recreates a PHP session. During
// a database outage keep only a pending revocation, never a usable local login.
function vp3_web_end_v1(?PDO $db): bool
{
    $id = (string)($_SESSION['vp3_web_login'] ?? '');
    $uid = (int)($_SESSION['user_id'] ?? 0);
    if ($id === '' || $uid < 1) {
        if (isset($_COOKIE[VP3_WEB_COOKIE])) vp3_web_cookie_v1('');
        vp3_web_diag_v1('logout');
        return true;
    }
    $cookie = $_COOKIE[VP3_WEB_COOKIE] ?? '';
    vp3_web_cookie_v1('');
    try {
        if (!$db) throw new RuntimeException('Account unavailable.');
        $revoke = static fn() => vp3_web_revoke_v1($db,$uid,$id,'logout');
        if (function_exists('request_performance_poll_transaction_v1')) request_performance_poll_transaction_v1($db,$revoke);
        else $revoke();
    } catch (Throwable) {
        $_SESSION['vp3_logout_pending'] = [$uid,$id];
        // This cookie can only revoke. It contains no usable validator.
        $decoded = vp3_web_decode_v1($cookie);
        if (($decoded[0] ?? '') === $id) vp3_web_cookie_v1($id.'.'.$decoded[1],VP3_WEB_PENDING);
        vp3_web_diag_v1('logout_pending');
        return false;
    }
    vp3_web_diag_v1('logout');
    // Shared presence may still belong to another browser.
    try {
        $other = $db->prepare('SELECT 1 FROM vp3_web_logins_v1
            WHERE user_id=? AND revoked_at IS NULL AND expires_at>? AND password_revision=? LIMIT 1');
        $other->execute([$uid,time(),$_SESSION['auth_password_fingerprint'] ?? '']);
        return !$other->fetchColumn();
    } catch (Throwable) { return false; }
}

function vp3_web_finish_pending_v1(): void
{
    $pending = $_SESSION['vp3_logout_pending'] ?? null;
    $raw = $_COOKIE[VP3_WEB_PENDING] ?? '';
    $token = is_string($raw) && preg_match('/\A[0-9a-f]{32}\.[0-9a-f]{64}\z/D',$raw) ? explode('.',$raw,2) : null;
    if (!$pending && !$token) return;
    $db = db();
    if (!$db) vp3_web_unavailable_v1();
    $finish = static function() use ($db,$pending,$token): void {
        if ($pending) vp3_web_revoke_v1($db,(int)$pending[0],(string)$pending[1],'logout');
        if ($token) {
            $q = $db->prepare("UPDATE vp3_web_logins_v1 SET revoked_at=?,revoke_reason='logout',
                previous_hash=NULL, previous_until=NULL WHERE id=? AND revoked_at IS NULL
                AND (credential_hash=? OR previous_hash=?)");
            $q->execute([time(),$token[0],$token[1],$token[1]]);
        }
    };
    if (function_exists('request_performance_poll_transaction_v1')) request_performance_poll_transaction_v1($db,$finish);
    else $finish();
    if ($token) vp3_web_cookie_v1('',VP3_WEB_PENDING);
    unset($_SESSION['vp3_logout_pending']);
}

function vp3_web_boot_v1(): void
{
    if (PHP_SAPI === 'cli') return;
    try {
        if (isset($_SESSION['vp3_logout_pending']) || isset($_COOKIE[VP3_WEB_PENDING])) vp3_web_finish_pending_v1();
        if (!vp3_web_document_v1()) return;
        $returning = empty($_SESSION['user_id']);
        $token = vp3_web_decode_v1($_COOKIE[VP3_WEB_COOKIE] ?? null);
        if (!$token && $returning) {
            if (in_array(basename($_SERVER['SCRIPT_NAME'] ?? ''),['home.php','chat.php','account.php'],true))
                vp3_web_diag_v1('credential_missing');
            return;
        }
        // Leave established browser reads to the normal session-release path.
        if (!$returning && isset($_SESSION['vp3_web_login']) && empty($_SESSION['vp3_web_confirm']) && (int)($_SESSION['vp3_web_checked'] ?? 0) >= time()-300) return;
        $db = db();
        if (!$db) throw new RuntimeException('Account unavailable.');
        if ($returning) {
            vp3_web_diag_v1('session_missing');
            $start = hrtime(true);
            $restore = static fn() => vp3_web_restore_v1($db,$token,true);
            try {
                $restored = function_exists('request_performance_poll_transaction_v1')
                    ? request_performance_poll_transaction_v1($db,$restore) : $restore();
            } finally {
                if (method_exists('Vp3CloudProcessV1','duration')) Vp3CloudProcessV1::duration('session.restore',$start);
            }
            if (!$restored) {
                // Do not expire a newer cookie from another in-flight tab.
                return;
            }
        } elseif (empty($_SESSION['vp3_web_login'])) {
            // Adopt a pre-upgrade account only after the existing password
            // fingerprint and active account have been checked by current_user().
            if (!current_user()) {
                if (!empty($GLOBALS['vp3_auth_unavailable'])) vp3_web_unavailable_v1();
                return;
            }
            vp3_web_issue_v1($db,(int)$_SESSION['user_id'],$_SESSION['auth_password_fingerprint']);
        } elseif ($token && $token[0] === $_SESSION['vp3_web_login']
            && (!empty($_SESSION['vp3_web_confirm']) || (int)($_SESSION['vp3_web_checked'] ?? 0) < time()-300)) {
            $touch = static fn() => vp3_web_restore_v1($db,$token,false);
            try {
                if (function_exists('request_performance_poll_transaction_v1')) request_performance_poll_transaction_v1($db,$touch);
                else $touch();
            } catch (PDOException) {
                // The authoritative account read below still validates the
                // revocation, expiry and password. Metadata may wait.
                vp3_web_diag_v1('retry');
                return;
            }
        }
        $_SESSION['vp3_web_checked'] = time();
    } catch (Throwable) {
        vp3_web_diag_v1('lookup_unavailable');
        vp3_web_unavailable_v1();
    }
}

function vp3_web_logout_form_v1(string $label, string $class = ''): string
{
    return '<form action="'.e(url('/logout.php')).'" method="post" style="margin:0">'.csrf_field()
        .'<button type="submit" class="'.e($class).'" style="display:flex;align-items:center;justify-content:space-between;'
        .'border:0;background:transparent;font:inherit;color:inherit;text-align:left;width:100%;padding:.7em;cursor:pointer">'
        .'<span>'.e($label).'</span><span aria-hidden="true">↗</span></button></form>';
}
