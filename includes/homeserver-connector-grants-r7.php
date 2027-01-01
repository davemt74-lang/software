<?php
declare(strict_types=1);

require_once __DIR__.'/homeserver-readiness-r7.php';

// The connection belongs to the existing pairing lifecycle. A reverse connector
// gets an independent, revocable grant. Status and authentication never run DDL.
function homeserver_grant_r7_ensure_schema(PDO $pdo): void
{
    $pdo->exec("CREATE TABLE IF NOT EXISTS homeserver_connector_grants (
        user_id INT UNSIGNED NOT NULL,
        connector VARCHAR(24) NOT NULL,
        revision BIGINT UNSIGNED NOT NULL,
        binding CHAR(64) NOT NULL,
        state ENUM('pending','active','blocked','revoked') NOT NULL,
        updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        PRIMARY KEY (user_id,connector),
        CONSTRAINT fk_hs_connector_grant_owner FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
}

function homeserver_grant_r7_table(string $kind): string
{
    return match ($kind) {
        'scheduling' => 'homeserver_scheduling_tokens',
        'commerce' => 'homeserver_commerce_agent_tokens',
    };
}

function homeserver_grant_r7_route(?array $row): string
{
    if ((int)($row['owner_active'] ?? 0) !== 1 || !in_array($row['status'] ?? '', ['paired','connected','offline'], true)
        || empty($row['device_id']) || empty($row['relay_token_enc']) || empty($row['homeserver_token_enc'])) return '';
    return hash('sha256', json_encode([
        $row['device_id'], $row['relay_token_enc'], $row['homeserver_token_enc'],
    ], JSON_THROW_ON_ERROR));
}

function homeserver_grant_r7_row(PDO $pdo, int $userId, string $kind, bool $lock = false): array
{
    $table = homeserver_grant_r7_table($kind);
    $query = $pdo->prepare("SELECT u.is_active AS owner_active,c.device_id,c.status,c.relay_token_enc,c.homeserver_token_enc,
        g.revision,g.binding,g.state,t.token_hash,t.token_prefix,t.status AS token_status,t.provisioned_at,t.last_used_at,t.updated_at
        FROM homeserver_connections c
        JOIN users u ON u.id=c.user_id
        LEFT JOIN homeserver_connector_grants g ON g.user_id=c.user_id AND g.connector=?
        LEFT JOIN $table t ON t.user_id=c.user_id
        WHERE c.user_id=?" . ($lock ? ' FOR UPDATE' : ''));
    $query->execute([$kind,$userId]);
    return $query->fetch(PDO::FETCH_ASSOC) ?: [];
}

function homeserver_grant_r7_active(array $row): bool
{
    $route = homeserver_grant_r7_route($row);
    return $route !== '' && (int)($row['revision'] ?? 0)>0 && !homeserver_grant_r7_blocked($row)
        && ($row['state'] ?? '') === 'active' && $row['token_status'] === 'active'
        && !empty($row['provisioned_at']) && !empty($row['token_hash'])
        && hash_equals($row['binding'], hash('sha256', $route . $row['token_hash']));
}

function homeserver_grant_r7_blocked(array $row): bool
{
    if (($row['state'] ?? '') === 'blocked') return true;
    // If the first denial write failed, the independent token invalidation
    // cleared its prefix. Demand a successful explicit revoke before setup.
    return in_array($row['state'] ?? '', ['pending','active'],true) && empty($row['token_prefix']);
}

function homeserver_grant_r7_status(int $userId, string $kind): array
{
    $pdo = db();
    if (!$pdo || $userId < 1) throw new RuntimeException('Connector database unavailable.');
    if (!homeserver_readiness_r7($pdo,$kind)['ready']) {
        return ['configured'=>false,'provisioned'=>false,'supported'=>false,'blocker'=>'connector_upgrade_required',
            'grant_revision'=>0,'last_used_at'=>null,'updated_at'=>null];
    }
    $row = homeserver_grant_r7_row($pdo,$userId,$kind);
    $active = homeserver_grant_r7_active($row);
    $supported = homeserver_grant_r7_route($row) !== '';
    $blocker = match (true) {
        homeserver_grant_r7_blocked($row) => 'revocation_unconfirmed',
        $row && (int)$row['owner_active'] !== 1 => 'account_inactive',
        !$supported => 'unsupported_transport',
        $active => '',
        ($row['state'] ?? '') === 'pending' => 'setup_pending',
        ($row['state'] ?? '') === 'revoked' => 'revoked',
        default => 'connector_setup_required',
    };
    return [
        'configured'=>$active,'provisioned'=>$active,'supported'=>$supported,'blocker'=>$blocker,
        'grant_revision'=>(int)($row['revision'] ?? 0),
        'last_used_at'=>$row['last_used_at'] ?? null,'updated_at'=>$row['updated_at'] ?? null,
    ];
}

// A legacy credential without a binding cannot be imported implicitly.
// Each explicit setup attempt gets a distinct revision and a fresh, initially
// disabled credential. Release all database locks before contacting the PC.
function homeserver_grant_r7_setup(int $userId, string $kind, bool $rotate, string $endpoint,
    string $operation, array $contract, callable $accept): array
{
    $table = homeserver_grant_r7_table($kind);
    $pdo = db();
    if (!$pdo || $userId < 1 || $pdo->inTransaction()) throw new RuntimeException('Connector setup is unavailable.');
    if (!homeserver_readiness_r7($pdo,$kind)['ready']) throw new RuntimeException('The connector database requires an upgrade.');
    $snapshot = homeserver_grant_r7_row($pdo,$userId,$kind);
    $route = homeserver_grant_r7_route($snapshot);
    // Current HTTPS relay payloads persist in the general request queue.
    // Do not place reverse credentials there or manufacture a relay token.
    if ($snapshot && (int)$snapshot['owner_active'] !== 1) throw new RuntimeException('Connector access is disabled for this account.');
    if ($route === '') throw new RuntimeException('This connector does not support VP3 HTTPS. It requires a compatible custom WebSocket relay. Your saved HomeServer connection is unchanged.');
    $status = homeserver_vp3_status($userId,false);
    if (($status['transport'] ?? '') !== 'custom_websocket' || empty($status['connected']) || empty($status['paired'])
        || ($status['device_id'] ?? '') !== $snapshot['device_id']) {
        throw new RuntimeException('Connector setup requires a compatible online HomeServer.');
    }
    $parts = parse_url($endpoint);
    if (!$parts || empty($parts['host']) || array_intersect(['user','pass','query','fragment'],array_keys($parts))
        || !(($parts['scheme'] ?? '') === 'https' || (($parts['scheme'] ?? '') === 'http'
            && in_array($parts['host'], ['127.0.0.1','localhost'],true)))) {
        throw new RuntimeException('The connector endpoint requires HTTPS.');
    }
    $relay = homeserver_vp3_decrypt($snapshot['relay_token_enc'],true);
    $home = homeserver_vp3_decrypt($snapshot['homeserver_token_enc'],true);
    if ($relay === '' || $home === '') throw new RuntimeException('The connector transport is unavailable.');
    $token = ($kind === 'commerce' ? 'vpc_' : 'vps_') . rtrim(strtr(base64_encode(random_bytes(36)),'+/','-_'),'=');
    $hash = hash('sha256',$token);
    $binding = hash('sha256',$route . $hash);
    $revision = (int)($snapshot['revision'] ?? 0) + 1;
    $encrypted = homeserver_vp3_encrypt($token);
    $pdo->beginTransaction();
    try {
        $current = homeserver_grant_r7_row($pdo,$userId,$kind,true);
        if (!hash_equals($route,homeserver_grant_r7_route($current))
            || (int)($current['revision'] ?? 0) !== $revision - 1 || homeserver_grant_r7_blocked($current)) {
            throw new RuntimeException('Connector access changed. Refresh connector status.');
        }
        if (!$rotate && $current['state'] === 'pending') throw new RuntimeException('Connector setup is pending. Check its status before rotating.');
        if (!$rotate && homeserver_grant_r7_active($current)) {
            $pdo->commit();
            return homeserver_grant_r7_status($userId,$kind);
        }
        $pdo->prepare("INSERT INTO homeserver_connector_grants (user_id,connector,revision,binding,state)
            VALUES(?,?,?,?,'pending') ON DUPLICATE KEY UPDATE revision=VALUES(revision),binding=VALUES(binding),state='pending'")
            ->execute([$userId,$kind,$revision,$binding]);
        $pdo->prepare("INSERT INTO $table(user_id,token_hash,token_enc,token_prefix,status,provisioned_at)
            VALUES(?,?,?,?,'revoked',NULL) ON DUPLICATE KEY UPDATE token_hash=VALUES(token_hash),token_enc=VALUES(token_enc),
            token_prefix=VALUES(token_prefix),status='revoked',provisioned_at=NULL,last_used_at=NULL,updated_at=NOW()")
            ->execute([$userId,$hash,$encrypted,substr($token,0,12)]);
        $pdo->commit();
    } catch (Throwable $error) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $error;
    }

    try {
        $response = homeserver_vp3_remote_operation($relay,$operation,['endpoint'=>$endpoint,'token'=>$token] + $contract,$home);
        $accepted = $response['payload'] ?? $response;
        if (($response['ok'] ?? true) !== true || !is_array($accepted) || ($accepted['configured'] ?? null) !== true
            || ($accepted['pairing_bound'] ?? null) !== true || !$accept($accepted)) {
            throw new RuntimeException('Connector setup was declined.');
        }
        // The local client filters unsupported operations before acknowledging
        // setup. This grant covers the full connector, so a subset cannot pass.
        $capabilities = $accepted['capabilities'] ?? null;
        if (!is_array($capabilities) || !array_is_list($capabilities)) throw new RuntimeException('Missing capabilities.');
        foreach ($contract['capabilities'] as $capability) {
            if (!in_array($capability,$capabilities,true)) throw new RuntimeException('Connector capability is disabled.');
        }
        if (!homeserver_readiness_r7($pdo,$kind)['ready']) throw new RuntimeException('Connector readiness changed.');
        $pdo->beginTransaction();
        $current = homeserver_grant_r7_row($pdo,$userId,$kind,true);
        if (!hash_equals($route,homeserver_grant_r7_route($current)) || (int)$current['revision'] !== $revision
            || $current['state'] !== 'pending' || $current['binding'] !== $binding || $current['token_hash'] !== $hash) {
            throw new RuntimeException('Stale connector result.');
        }
        $pdo->prepare("UPDATE $table SET status='active',provisioned_at=NOW() WHERE user_id=? AND token_hash=?")
            ->execute([$userId,$hash]);
        $pdo->prepare("UPDATE homeserver_connector_grants SET state='active'
            WHERE user_id=? AND connector=? AND revision=? AND binding=? AND state='pending'")
            ->execute([$userId,$kind,$revision,$binding]);
        $pdo->commit();
    } catch (Throwable $error) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        // Never revoke a replacement in response to a late error. If this
        // cleanup also fails, pending credentials still cannot authenticate.
        // A concurrent fallback revocation may already have invalidated the
        // token. Leave that blocked until the owner confirms revocation.
        $pdo->prepare("UPDATE homeserver_connector_grants SET state='revoked'
            WHERE user_id=? AND connector=? AND revision=? AND binding=? AND state='pending'
            AND EXISTS (SELECT 1 FROM $table WHERE user_id=? AND token_hash=?)")
            ->execute([$userId,$kind,$revision,$binding,$userId,$hash]);
        throw new RuntimeException('Connector setup did not complete. Refresh connector status.');
    }
    return homeserver_grant_r7_status($userId,$kind);
}

function homeserver_grant_r7_revoke(int $userId, string $kind): void
{
    $table = homeserver_grant_r7_table($kind);
    $pdo = db();
    if (!$pdo || $userId < 1 || $pdo->inTransaction()) throw new RuntimeException('Connector revocation unavailable.');
    // Commit a durable denial first. Even a failed token-table update cannot
    // restore access. Only a successful retry can release the blocked state.
    $disable = static function () use ($pdo,$table,$userId): void {
        // Invalidate the token hash too, including an in-flight setup when
        // the grant table is temporarily unwritable.
        $pdo->prepare("UPDATE $table SET token_hash=?,token_enc='',token_prefix='',status='revoked',provisioned_at=NULL WHERE user_id=?")
            ->execute([bin2hex(random_bytes(32)),$userId]);
    };
    try {
        $pdo->prepare("INSERT INTO homeserver_connector_grants(user_id,connector,revision,binding,state)
            VALUES(?,?,1,'','blocked') ON DUPLICATE KEY UPDATE revision=revision+1,binding='',state='blocked'")
            ->execute([$userId,$kind]);
    } catch (Throwable $error) {
        $disable();
        throw $error;
    }
    $pdo->beginTransaction();
    try {
        $lock = $pdo->prepare('SELECT state FROM homeserver_connector_grants WHERE user_id=? AND connector=? FOR UPDATE');
        $lock->execute([$userId,$kind]);
        if ($lock->fetchColumn() === 'blocked') {
            $disable();
            $pdo->prepare("UPDATE homeserver_connector_grants SET state='revoked' WHERE user_id=? AND connector=?")
                ->execute([$userId,$kind]);
        }
        $pdo->commit();
    } catch (Throwable $error) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $error;
    }
}

function homeserver_grant_r7_authenticate(string $kind, string $rawToken): ?int
{
    $rawToken = trim($rawToken);
    if ($rawToken === '' || strlen($rawToken) > 256) return null;
    try {
        $table = homeserver_grant_r7_table($kind);
        $pdo = db();
        if (!$pdo || $pdo->inTransaction()) return null;
        $hash = hash('sha256',$rawToken);
        $query = $pdo->prepare("SELECT user_id FROM $table WHERE token_hash=? AND status='active' AND provisioned_at IS NOT NULL");
        $query->execute([$hash]);
        $userId = (int)$query->fetchColumn();
        // Missing unique keys or a non-transactional table invalidate the
        // grant and replay guarantees. Revocation remains available separately.
        if ($userId < 1 || !homeserver_readiness_r7($pdo,$kind)['ready']) return null;
        $row = homeserver_grant_r7_row($pdo,$userId,$kind);
        if (!homeserver_grant_r7_active($row) || !hash_equals($hash,$row['token_hash'])) return null;
        $pdo->prepare("UPDATE $table SET last_used_at=NOW() WHERE user_id=? AND token_hash=? AND status='active'")
            ->execute([$userId,$hash]);
        return $userId;
    } catch (Throwable $error) {
        return null;
    }
}
