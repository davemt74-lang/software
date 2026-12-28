<?php
declare(strict_types=1);

require_once __DIR__.'/music-provider-v1.php';
require_once __DIR__.'/connected-site-http-v1.php';

/** Only the digest survives the first redirect. No site credential travels via the browser. */
function music_site_connect_v1_start(array $query, int $now): array
{
    // A launch only needs the Stoneward hostname. VP3 fixes the scheme and
    // the proof path. Older clients still submit one canonical HTTPS origin.
    $hostOnly = array_key_exists('site', $query);
    if ($hostOnly && (!is_string($query['site']) || !preg_match('/^[a-z0-9.-]{1,253}$/D', $query['site']))) {
        music_provider_v1_error('invalid_origin', 422, 'Start the connection from the public Stoneward site.');
    }
    $input = $hostOnly ? 'https://'.$query['site'] : ($query['origin'] ?? null);
    $origin = music_provider_v1_management_origin($input);
    $request = $query['request'] ?? null;
    if ($origin !== $input || !is_string($request) || !preg_match('/^[a-f0-9]{64}$/D', $request)
        || (array_key_exists('popup', $query) && $query['popup'] !== '1')
        || array_diff(array_keys($query), [$hostOnly ? 'site' : 'origin', 'request', 'popup'])) {
        music_provider_v1_error('invalid_request', 422, 'Open a new connection request from your Stoneward admin.');
    }
    return ['origin'=>$origin, 'request_hash'=>hash('sha256', $request), 'expires_at'=>$now + 600,
        'popup'=>isset($query['popup'])];
}

function music_site_connect_v1_check(array $request, int $now): void
{
    if (($request['expires_at'] ?? 0) <= $now || $request['expires_at'] > $now + 600) {
        music_provider_v1_error('expired', 410, 'This request expired. Start a new connection in Stoneward.');
    }
}

/** Each review is bound to one signed-in account and its current connection permissions. */
function music_site_connect_v1_workspace(PDO $pdo, int $workspaceId, int $userId, string $origin, int $nowMs, bool $lock): ?array
{
    if (!music_provider_v1_manager($pdo, $workspaceId, $userId)) return null;
    $suffix = $lock && $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql' ? ' FOR UPDATE' : '';
    $q = $pdo->prepare('SELECT * FROM music_provider_sites_v1 WHERE workspace_id=? AND origin=?'.$suffix);
    $q->execute([$workspaceId, $origin]);
    $site = $q->fetch(PDO::FETCH_ASSOC);
    if (!$site) return ['site_id'=>null, 'revision'=>0, 'publishing_revision'=>0];
    if ((int)$site['creator_user_id'] !== $userId || $site['environment'] !== 'production'
        || !in_array($site['status'], ['pending','active'], true)) return null;
    $access = music_provider_publish_state($pdo, $site, $nowMs, $lock)['status'];
    return ['site_id'=>$site['site_id'], 'revision'=>(int)$site['revision'], 'publishing_revision'=>$access['revision']];
}

/** Suggest only an eligible target. Never use the first row of an ambiguous workspace list. */
function music_site_connect_v1_preferred(array $workspaces, int $active): ?int
{
    $existing = array_filter($workspaces, static fn(array $w): bool => $w['snapshot']['site_id'] !== null);
    $targets = $existing ?: $workspaces;
    if (count($targets) === 1) return array_key_first($targets);
    if (isset($targets[$active])) return $active;
    $owned = array_filter($targets, static fn(array $w): bool => $w['owner']);
    return count($owned) === 1 ? array_key_first($owned) : null;
}

function music_site_connect_v1_review(PDO $pdo, array $user, array $request, int $nowMs, int $active=0): array
{
    music_site_connect_v1_check($request, intdiv($nowMs, 1000));
    music_provider_v1_require_schema($pdo);
    music_provider_publish_require_schema($pdo);
    music_provider_v1_base_url();
    $workspaces = [];
    foreach (music_workspace_resources_v330_accessible_workspaces($pdo, $user) as $workspace) {
        $id = (int)$workspace['id'];
        $snapshot = music_site_connect_v1_workspace($pdo, $id, (int)$user['id'], $request['origin'], $nowMs, false);
        if ($snapshot !== null) {
            $workspaces[$id] = ['name'=>trim((string)$workspace['workspace_name']) ?: 'Workspace #'.$id,
                'owner'=>(int)$workspace['artist_user_id'] === (int)$user['id'], 'snapshot'=>$snapshot];
        }
    }
    if (!$workspaces) {
        music_provider_v1_error('unavailable', 403, 'No eligible music workspace. Sign in as a workspace owner or manager. For a previously connected site, check its status in Sites & streaming with the original manager.');
    }
    return [
        'request'=>$request, 'user_id'=>(int)$user['id'], 'form_id'=>bin2hex(random_bytes(16)), 'workspaces'=>$workspaces,
        'preferred'=>music_site_connect_v1_preferred($workspaces, $active),
    ];
}

/** No redirects, callback paths, secrets or browser-provided network overrides. */
function music_site_connect_v1_proof(array $request, array $context): array
{
    $provider = music_provider_v1_base_url().'/api/music-provider-v1.php';
    try {
        $fetch = $context['verify_request'] ?? vp3_connected_site_transport_v1(
            $request['origin'], '/api/vp3-music-pair.php', 'Stoneward'
        );
        $proof = $fetch();
    } catch (Throwable) {
        music_provider_v1_error('verification_unavailable', 502, 'VP3 could not verify this site. Check that Stoneward is reachable over HTTPS and start a new connection.');
    }
    if (!is_array($proof) || ($proof['ok'] ?? null) !== true || ($proof['protocol'] ?? null) !== 'vp3_music_pair_v1'
        || ($proof['origin'] ?? null) !== $request['origin'] || ($proof['provider_url'] ?? null) !== $provider
        || !is_string($proof['request_hash'] ?? null) || !hash_equals($request['request_hash'], $proof['request_hash'])
        || !is_string($proof['credential_hash'] ?? null) || !preg_match('/^[a-f0-9]{64}$/D', $proof['credential_hash'])
        || !is_int($proof['expires_at'] ?? null)
        || array_diff(array_keys($proof), ['ok','protocol','origin','provider_url','request_hash','credential_hash','expires_at'])) {
        music_provider_v1_error('verification_failed', 422, 'The request did not match this site. Open the latest connection request in Stoneward.');
    }
    music_site_connect_v1_check($proof, intdiv(music_provider_v1_now($context), 1000));
    return ['credential_hash'=>$proof['credential_hash'], 'expires_at'=>$proof['expires_at']];
}

/** Only called after native login, CSRF and explicit approval. The test adapter is never sourced from HTTP. */
function music_site_connect_v1_approve(PDO $pdo, int $userId, array $review, array $input, array $context = []): array
{
    // New consent buttons describe the exact operation. Older open forms required separate checkboxes.
    $action = $input['action'] ?? null;
    $legacy = $action === 'approve' && ($input['confirm'] ?? null) === '1';
    if ($userId < 1 || ($review['user_id'] ?? 0) !== $userId || !is_string($input['form_id'] ?? null)
        || !hash_equals($review['form_id'], $input['form_id'])
        || (!$legacy && !in_array($action, ['connect','reconnect'], true))) {
        music_provider_v1_error('forbidden', 403, 'Review the latest request and confirm that the codes match.');
    }
    $request = $review['request'];
    $now = music_provider_v1_now($context);
    music_site_connect_v1_check($request, intdiv($now, 1000));
    music_provider_v1_require_schema($pdo);
    music_provider_publish_require_schema($pdo);
    $workspaceId = filter_var($input['workspace_id'] ?? null, FILTER_VALIDATE_INT, ['options'=>['min_range'=>1]]);
    $choice = $review['workspaces'][$workspaceId] ?? null;
    if (!$choice || $choice['snapshot'] !== music_site_connect_v1_workspace($pdo, $workspaceId, $userId, $request['origin'], $now, false)) {
        music_provider_v1_error('site_conflict', 409, 'The workspace or connection changed. Review the site before connecting.');
    }
    $reconnect = $choice['snapshot']['site_id'] !== null;
    if ($reconnect && $action !== 'reconnect' && !($legacy && ($input['reconnect'] ?? null) === '1')) {
        music_provider_v1_error('reconnect_required', 422, 'Confirm that you want to replace the current connection.');
    }
    if (!$reconnect && $action === 'reconnect') {
        music_provider_v1_error('site_conflict', 409, 'This workspace has no existing connection to replace.');
    }
    $publish = ($input['publish'] ?? null) === '1';
    // Never hold the database transaction across a network request.
    $proof = music_site_connect_v1_proof($request, $context);
    return music_provider_v1_atomic($pdo, static function () use (
        $pdo, $workspaceId, $userId, $choice, $request, $proof, $publish, $reconnect, $context
    ): array {
        // Serialize pairing receipts across workspaces, then use the normal workspace → site → grant order.
        $suffix = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql' ? ' FOR UPDATE' : '';
        if (!$pdo->query('SELECT id FROM music_provider_settings_v1 WHERE id=1'.$suffix)->fetchColumn()) {
            music_provider_v1_error('schema_unavailable', 503, 'The music provider is unavailable.');
        }
        $q = $pdo->prepare('SELECT id FROM artist_workspaces_v181 WHERE id=?'.$suffix);
        $q->execute([$workspaceId]);
        if (!$q->fetchColumn()) music_provider_v1_error('unavailable', 403, 'The workspace is unavailable.');
        $origin = $request['origin'];
        $snapshot = music_site_connect_v1_workspace($pdo, $workspaceId, $userId, $origin, music_provider_v1_now($context), true);
        if (!$snapshot || $snapshot !== $choice['snapshot']) {
            music_provider_v1_error('site_conflict', 409, 'This connection or its permissions changed during verification. Review it again.');
        }
        $actor = hash('sha256', 'stoneward-connect:'.$origin);
        $q = $pdo->prepare('SELECT 1 FROM music_provider_management_receipts_v1 WHERE actor_key=? AND request_hash=? LIMIT 1');
        $q->execute([$actor, $request['request_hash']]);
        if ($q->fetchColumn()) music_provider_v1_error('request_conflict', 409, 'This connection request was already approved.');
        $tokenHash = $proof['credential_hash'];
        $q = $pdo->prepare('SELECT 1 FROM music_provider_credentials_v1 WHERE token_hash=?');
        $q->execute([$tokenHash]);
        if ($q->fetchColumn()) music_provider_v1_error('credential_conflict', 409, 'Start a fresh connection from Stoneward.');
        $now = music_provider_v1_now($context);
        music_site_connect_v1_check($request, intdiv($now, 1000));
        music_site_connect_v1_check($proof, intdiv($now, 1000));
        $siteId = $snapshot['site_id'] ?? music_song_metadata_v1_uuid();
        $revision = $snapshot['revision'] + 1;
        $expires = $now + MUSIC_PROVIDER_V1_CREDENTIAL_TTL_MS;
        $challenge = bin2hex(random_bytes(32));
        if ($reconnect) {
            $pdo->prepare("UPDATE music_provider_sites_v1 SET revision=?,status='active',challenge=?,token_hash=?,
                credential_expires_ms=?,updated_ms=?,verified_ms=? WHERE site_id=?")
                ->execute([$revision, $challenge, $tokenHash, $expires, $now, $now, $siteId]);
        } else {
            $q = $pdo->prepare('SELECT COUNT(*) FROM music_provider_sites_v1 WHERE workspace_id=?');
            $q->execute([$workspaceId]);
            if ((int)$q->fetchColumn() >= MUSIC_PROVIDER_V1_MAX_SITES) {
                music_provider_v1_error('site_limit', 429, 'This workspace reached its site registration limit.');
            }
            $pdo->prepare("INSERT INTO music_provider_sites_v1 (site_id,workspace_id,creator_user_id,origin,label,
                environment,revision,selection_revision,status,challenge,token_hash,credential_expires_ms,created_ms,updated_ms,verified_ms)
                VALUES(?,?,?,?,?,'production',1,0,'active',?,?,?,?,?,?)")
                ->execute([$siteId, $workspaceId, $userId, $origin, substr($origin, 8, 120), $challenge, $tokenHash, $expires, $now, $now, $now]);
        }
        $pdo->prepare('INSERT INTO music_provider_credentials_v1(token_hash,site_id,issued_revision,expires_ms,created_ms) VALUES(?,?,?,?,?)')
            ->execute([$tokenHash, $siteId, $revision, $expires, $now]);
        $site = music_provider_v1_authorize_site($pdo, $siteId, $now, true);
        // Grants bind to the new site revision. An unchecked box never carries an old grant forward.
        if ($publish) music_provider_publish_set($pdo, $site, $userId, true, $now, 0);
        return music_provider_v1_management_save_receipt($pdo, $workspaceId, $actor, music_song_metadata_v1_uuid(),
            $request['request_hash'], $siteId, ['site_id'=>$siteId, 'revision'=>$revision, 'publishing'=>$publish]);
    });
}
