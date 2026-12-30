<?php
declare(strict_types=1);
require_once __DIR__.'/web-login-v1.php';

function reset_current_user_cache(): void
{
    unset($GLOBALS['__stonefellow_current_user'],$GLOBALS['vp3_auth_unavailable']);
}

function auth_password_fingerprint(int $userId,string $passwordHash): string
{
    return hash('sha256',$userId.':'.$passwordHash);
}

function current_user(): ?array
{
    if (array_key_exists('__stonefellow_current_user', $GLOBALS)) {
        $cached = $GLOBALS['__stonefellow_current_user'];
        return is_array($cached) ? $cached : null;
    }

    $userId = (int)($_SESSION['user_id'] ?? 0);
    if ($userId < 1) {
        $GLOBALS['__stonefellow_current_user'] = null;
        return null;
    }

    $started = hrtime(true);
    try {
        $pdo = db();
        if (!$pdo) throw new RuntimeException('Account unavailable.');
        if (isset($_SESSION['vp3_web_login'])) {
            $stmt = $pdo->prepare('SELECT u.*,b.password_revision AS web_revision FROM users u
                LEFT JOIN vp3_web_logins_v1 b ON b.user_id=u.id AND b.id=? AND b.revoked_at IS NULL
                    AND b.expires_at>? WHERE u.id=? LIMIT 1');
            $stmt->execute([$_SESSION['vp3_web_login'],time(),$userId]);
        } else {
            $stmt = $pdo->prepare('SELECT * FROM users WHERE id = ? LIMIT 1');
            $stmt->execute([$userId]);
        }
        $user = $stmt->fetch();
        if (isset($_SESSION['vp3_web_login']) && $user && (!is_string($user['web_revision'])
            || !hash_equals($user['web_revision'],(string)($_SESSION['auth_password_fingerprint'] ?? '')))) {
            vp3_web_diag_v1('revoked');
            $user = false;
        }

        if (!$user) {
            unset($_SESSION['user_id'],$_SESSION['auth_password_fingerprint'],$_SESSION['vp3_web_login'],$_SESSION['vp3_web_checked']);
            $GLOBALS['__stonefellow_current_user'] = null;
            return null;
        }

        if (array_key_exists('is_active', $user) && (int)$user['is_active'] !== 1) {
            vp3_web_diag_v1('disabled');
            if (isset($_SESSION['vp3_web_login'])) vp3_web_revoke_v1($pdo,$userId,$_SESSION['vp3_web_login'],'disabled');
            unset($_SESSION['user_id'],$_SESSION['auth_password_fingerprint'],$_SESSION['vp3_web_login'],$_SESSION['vp3_web_checked']);
            $GLOBALS['__stonefellow_current_user'] = null;
            return null;
        }

        $revision=(string)($_SESSION['auth_password_fingerprint']??'');
        if($revision===''||!hash_equals(auth_password_fingerprint((int)$user['id'],(string)$user['password_hash']),$revision)){
            unset($_SESSION['user_id'],$_SESSION['auth_password_fingerprint'],$_SESSION['vp3_web_login'],$_SESSION['vp3_web_checked']);
            vp3_web_diag_v1('changed');
            $GLOBALS['__stonefellow_current_user']=null;
            return null;
        }
        $primaryRole = (string)$user['role'];
        $current = [
            'id' => (int)$user['id'],
            'email' => (string)$user['email'],
            'display_name' => (string)$user['display_name'],
            'role' => $primaryRole,
            'roles' => user_account_types_for_user_id((int)$user['id'], $primaryRole),
            'avatar_path' => (string)($user['avatar_path'] ?? ''),
            'is_active' => array_key_exists('is_active', $user) ? (int)$user['is_active'] : 1,
            'last_login_at' => $user['last_login_at'] ?? null,
        ];
        $GLOBALS['__stonefellow_current_user'] = $current;
        return $current;
    } catch (Throwable $e) {
        $GLOBALS['vp3_auth_unavailable'] = true;
        vp3_web_diag_v1('lookup_unavailable');
        $GLOBALS['__stonefellow_current_user'] = null;
        if (PHP_SAPI !== 'cli' && basename($_SERVER['SCRIPT_NAME'] ?? '') !== 'logout.php') {
            vp3_web_unavailable_v1();
        }
        return null;
    } finally {
        if (method_exists('Vp3CloudProcessV1','duration')) Vp3CloudProcessV1::duration('db.account_read',$started);
    }
}

function is_logged_in(): bool
{
    return current_user() !== null;
}

function require_login(): void
{
    if (!is_logged_in()) {
        vp3_web_diag_v1('login_required');
        flash('error', 'Please sign in to continue.');
        redirect(url('/login.php'));
    }
}

function login_attempt(string $email, string $password): bool
{
    $email = strtolower(trim($email));
    if ($email === '' || $password === '') return false;

    $now = time();
    $attempts = $_SESSION['login_attempts'] ?? [];
    $attempts = array_values(array_filter($attempts, static fn($time): bool => is_int($time) && $time > ($now - 900)));
    if (count($attempts) >= 5) {
        $_SESSION['login_attempts'] = $attempts;
        return false;
    }

    $pdo = db();
    if (!$pdo) return false;

    $stmt = $pdo->prepare('SELECT * FROM users WHERE email = ? LIMIT 1');
    $stmt->execute([$email]);
    $user = $stmt->fetch();
    $inactive = $user && array_key_exists('is_active', $user) && (int)$user['is_active'] !== 1;

    if (!$user || $inactive || !password_verify($password, (string)$user['password_hash'])) {
        $attempts[] = $now;
        $_SESSION['login_attempts'] = $attempts;
        return false;
    }

    session_regenerate_id(true);
    $_SESSION['user_id'] = (int)$user['id'];
    $_SESSION['auth_password_fingerprint']=auth_password_fingerprint((int)$user['id'],(string)$user['password_hash']);
    $_SESSION['login_attempts'] = [];
    unset($_SESSION['vp3_web_login'],$_SESSION['vp3_web_checked']);
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
    vp3_web_issue_v1($pdo,(int)$user['id'],$_SESSION['auth_password_fingerprint']);
    reset_current_user_cache();

    if (column_exists('users', 'last_login_at')) {
        try {
            // last_login_at is advisory. A worker holding users.PRIMARY must
            // never hold every tab behind the full database timeout.
            $update = static function() use ($pdo,$user): void {
                $stmt = $pdo->prepare('UPDATE users SET last_login_at = NOW() WHERE id = ?');
                $stmt->execute([(int)$user['id']]);
            };
            if (function_exists('request_performance_poll_transaction_v1')) request_performance_poll_transaction_v1($pdo,$update);
            else $update();
        } catch (Throwable $e) {
            error_log('VP3 last login update failed: ' . $e->getMessage());
        }
    }
    return true;
}

function login_destination(): string
{
    $user = current_user();
    if (!$user) return url('/index.php');
    if (has_permission('chat.access', $user) || has_permission('account.access', $user)) return url('/home.php');
    if (has_permission('admin.access', $user)) return url('/admin/index.php');
    if (has_permission('investor.access', $user)) return url('/investor.php');
    return url('/home.php');
}

function redirect_logged_in_public_page(): void
{
    if (is_logged_in()) redirect(login_destination());
}

function logout_user(): void
{
    $user = current_user();
    $lastBrowser = vp3_web_end_v1(db());
    if ($user && $lastBrowser && function_exists('agent_activity_v101_logout')) agent_activity_v101_logout($user);
    if ($user && session_id() !== '') {
        try {
            $pdo=db();
            if ($pdo && table_exists('vp3_main_push_v1')) {
                $pdo->prepare('DELETE FROM vp3_main_push_v1 WHERE owner_user_id=? AND session_hash=?')
                    ->execute([(int)$user['id'],hash('sha256','vp3-main-push:'.session_id())]);
            }
        } catch (Throwable) { error_log('VP3 Main Feed subscription logout cleanup unavailable.'); }
    }
    $_SESSION = isset($_SESSION['vp3_logout_pending']) ? ['vp3_logout_pending'=>$_SESSION['vp3_logout_pending']] : [];
    reset_current_user_cache();
    session_regenerate_id(true);
}

function auth_change_password(PDO $pdo,int $userId,string $currentPassword,string $newPassword): bool
{
    if($userId<1||strlen($newPassword)<12||strlen($newPassword)>4096)return false;
    $q=$pdo->prepare('SELECT password_hash FROM users WHERE id=? AND is_active=1 LIMIT 1');
    $q->execute([$userId]);$before=$q->fetchColumn();
    if(!is_string($before)||!password_verify($currentPassword,$before))return false;
    $after=password_hash($newPassword,PASSWORD_DEFAULT);
    // Reject a reset/disable that happened while verifying or hashing.
    $q=$pdo->prepare('UPDATE users SET password_hash=?,updated_at=NOW() WHERE id=? AND password_hash=? AND is_active=1');
    $q->execute([$after,$userId,$before]);
    if($q->rowCount()!==1)return false;
    if((int)($_SESSION['user_id']??0)===$userId){
        session_regenerate_id(true);
        $_SESSION['auth_password_fingerprint']=auth_password_fingerprint($userId,$after);
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
        if (isset($_SESSION['vp3_web_login'])) {
            $pdo->prepare("UPDATE vp3_web_logins_v1 SET revoked_at=?,revoke_reason='password_change'
                WHERE user_id=? AND revoked_at IS NULL AND id<>?")->execute([time(),$userId,$_SESSION['vp3_web_login']]);
            $new = bin2hex(random_bytes(32));
            $change = $pdo->prepare('UPDATE vp3_web_logins_v1 SET password_revision=?,credential_hash=?,
                previous_hash=NULL,previous_until=NULL,expires_at=? WHERE id=? AND user_id=? AND revoked_at IS NULL');
            $change->execute([$_SESSION['auth_password_fingerprint'],hash('sha256',$new),time()+VP3_WEB_LIFETIME,
                $_SESSION['vp3_web_login'],$userId]);
            if ($change->rowCount() === 1) vp3_web_cookie_v1($_SESSION['vp3_web_login'].'.'.$new);
        }
        reset_current_user_cache();
    }
    return true;
}

function password_reset_schema_ready(): bool
{
    return table_exists('password_reset_tokens');
}

function password_reset_ensure_schema(): void
{
    $pdo = db();
    if (!$pdo) throw new RuntimeException('Database unavailable.');
    $pdo->exec(
        "CREATE TABLE IF NOT EXISTS password_reset_tokens (
            id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            user_id INT UNSIGNED NOT NULL,
            token_hash CHAR(64) NOT NULL UNIQUE,
            expires_at DATETIME NOT NULL,
            used_at DATETIME NULL,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            request_ip VARCHAR(45) NOT NULL DEFAULT '',
            INDEX idx_password_reset_user (user_id, created_at),
            INDEX idx_password_reset_expiry (expires_at, used_at),
            CONSTRAINT fk_password_reset_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
    );
}

function password_reset_absolute_url(string $token): string
{
    $path = url('/reset-password.php?token=' . rawurlencode($token));
    $baseUrl = rtrim(trim((string)site_config('base_url', '')), '/');
    if ($baseUrl !== '') {
        $scheme = strtolower((string)parse_url($baseUrl, PHP_URL_SCHEME));
        if (in_array($scheme, ['http', 'https'], true) && filter_var($baseUrl, FILTER_VALIDATE_URL)) {
            return $baseUrl . $path;
        }
    }

    // Fall back to the server-configured name, never the request Host header,
    // so a hostile Host value cannot be reflected into a password-reset email.
    $host = strtolower(trim((string)($_SERVER['SERVER_NAME'] ?? '')));
    if ($host === '' || !preg_match('/^(?:localhost|[a-z0-9](?:[a-z0-9.-]*[a-z0-9])?)$/', $host)) {
        return '';
    }
    $https = isset($_SERVER['HTTPS']) && strtolower((string)$_SERVER['HTTPS']) !== 'off' && (string)$_SERVER['HTTPS'] !== '';
    $scheme = $https ? 'https' : 'http';
    $port = (int)($_SERVER['SERVER_PORT'] ?? 0);
    $portSuffix = ($port > 0 && !(($scheme === 'https' && $port === 443) || ($scheme === 'http' && $port === 80))) ? ':' . $port : '';
    return $scheme . '://' . $host . $portSuffix . $path;
}

function password_reset_request(string $email): void
{
    $email = strtolower(trim($email));
    if (!filter_var($email, FILTER_VALIDATE_EMAIL) || !password_reset_schema_ready()) return;

    $now = time();
    $attempts = $_SESSION['password_reset_attempts'] ?? [];
    $attempts = array_values(array_filter($attempts, static fn($time): bool => is_int($time) && $time > ($now - 3600)));
    if (count($attempts) >= 5) {
        $_SESSION['password_reset_attempts'] = $attempts;
        return;
    }
    $attempts[] = $now;
    $_SESSION['password_reset_attempts'] = $attempts;

    $pdo = db();
    if (!$pdo) return;
    $stmt = $pdo->prepare('SELECT id,email,is_active FROM users WHERE email=? LIMIT 1');
    $stmt->execute([$email]);
    $user = $stmt->fetch();
    if (!$user || (array_key_exists('is_active', $user) && (int)$user['is_active'] !== 1)) return;

    try {
        $pdo->beginTransaction();
        $lock=$pdo->prepare('SELECT is_active FROM users WHERE id=? FOR UPDATE');
        $lock->execute([(int)$user['id']]);
        if((int)$lock->fetchColumn()!==1){$pdo->commit();return;}
        // A database-backed per-account cooldown complements the anonymous
        // session throttle. Repeated requests cannot invalidate a reset email
        // that may already be in flight or flood the same account with links.
        $cooldown = $pdo->prepare(
            'SELECT id FROM password_reset_tokens
             WHERE user_id=? AND used_at IS NULL
               AND created_at>=DATE_SUB(NOW(),INTERVAL 5 MINUTE)
             ORDER BY id DESC LIMIT 1'
        );
        $cooldown->execute([(int)$user['id']]);
        if ($cooldown->fetchColumn()) {$pdo->commit();return;}

        $token = bin2hex(random_bytes(32));
        $hash = hash('sha256', $token);
        $pdo->prepare('UPDATE password_reset_tokens SET used_at=NOW() WHERE user_id=? AND used_at IS NULL')->execute([(int)$user['id']]);
        $insert = $pdo->prepare(
            'INSERT INTO password_reset_tokens (user_id,token_hash,expires_at,request_ip) VALUES (?,?,DATE_ADD(NOW(),INTERVAL 60 MINUTE),?)'
        );
        $insert->execute([(int)$user['id'], $hash, substr((string)($_SERVER['REMOTE_ADDR'] ?? ''), 0, 45)]);
        $pdo->commit();
    } catch (Throwable $e) {
        if($pdo->inTransaction())$pdo->rollBack();
        error_log('VP3 password reset token creation failed: ' . $e->getMessage());
        return;
    }

    $sender = (string)setting('contact_email', (string)site_config('email', ''));
    $enabled = (bool)site_config('send_password_reset_email', (bool)site_config('send_contact_email', false));
    if (!$enabled || !filter_var($sender, FILTER_VALIDATE_EMAIL)) return;

    $resetUrl = password_reset_absolute_url($token);
    if ($resetUrl === '') {
        error_log('VP3 password reset email skipped: configure site.base_url or SERVER_NAME.');
        return;
    }
    $subject = 'VP3 password reset';
    $body = "A password reset was requested for your VP3 account.\n\nReset your password within 60 minutes:\n{$resetUrl}\n\nIf you did not request this, you can ignore this email.";
    $headers = ['From: ' . $sender, 'Reply-To: ' . $sender, 'Content-Type: text/plain; charset=UTF-8'];
    if (!@mail((string)$user['email'], $subject, $body, implode("\r\n", $headers))) {
        error_log('VP3 password reset email delivery failed.');
    }
}

function password_reset_token_record(string $token): ?array
{
    if (!password_reset_schema_ready() || !preg_match('/^[a-f0-9]{64}$/', $token)) return null;
    $pdo = db();
    if (!$pdo) return null;
    try {
        $stmt = $pdo->prepare(
            'SELECT prt.id,prt.user_id,prt.expires_at,u.email
             FROM password_reset_tokens prt
             INNER JOIN users u ON u.id=prt.user_id
             WHERE prt.token_hash=? AND prt.used_at IS NULL AND prt.expires_at>NOW() AND u.is_active=1
             LIMIT 1'
        );
        $stmt->execute([hash('sha256', $token)]);
        $row = $stmt->fetch();
        return is_array($row) ? $row : null;
    } catch (Throwable $e) {
        return null;
    }
}

function password_reset_complete(string $token, string $password): bool
{
    if (strlen($password) < 12 || strlen($password) > 4096) return false;
    $record = password_reset_token_record($token);
    if (!$record) return false;
    $pdo = db();
    if (!$pdo) return false;

    $passwordHash=password_hash($password, PASSWORD_DEFAULT);
    try {
        $pdo->beginTransaction();
        $lock=$pdo->prepare('SELECT is_active FROM users WHERE id=? FOR UPDATE');
        $lock->execute([(int)$record['user_id']]);
        if((int)$lock->fetchColumn()!==1){$pdo->rollBack();return false;}
        $consume = $pdo->prepare(
            'UPDATE password_reset_tokens
             SET used_at=NOW()
             WHERE id=? AND user_id=? AND token_hash=? AND used_at IS NULL AND expires_at>NOW()'
        );
        $consume->execute([(int)$record['id'], (int)$record['user_id'], hash('sha256', $token)]);
        if ($consume->rowCount() !== 1) {
            $pdo->rollBack();
            return false;
        }

        $pdo->prepare('UPDATE users SET password_hash=?,updated_at=NOW() WHERE id=?')->execute([
            $passwordHash,
            (int)$record['user_id'],
        ]);
        $pdo->prepare('UPDATE password_reset_tokens SET used_at=NOW() WHERE user_id=? AND used_at IS NULL')->execute([(int)$record['user_id']]);
        if (vp3_web_schema_ready_v1($pdo)) {
            $pdo->prepare("UPDATE vp3_web_logins_v1 SET revoked_at=?,revoke_reason='password_reset'
                WHERE user_id=? AND revoked_at IS NULL")->execute([time(),(int)$record['user_id']]);
        }
        $pdo->commit();
        return true;
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        error_log('VP3 password reset failed: ' . $e->getMessage());
        return false;
    }
}
