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
    $outbound = array_key_exists('v',$query);
    if ($outbound && (!$hostOnly || $query['v']!=='2')) {
        music_provider_v1_error('invalid_request',422,'Use a supported Stoneward sign-in request.');
    }
    if ($hostOnly && (!is_string($query['site']) || !preg_match('/^[a-z0-9.-]{1,253}$/D', $query['site']))) {
        music_provider_v1_error('invalid_origin', 422, 'Start the connection from the public Stoneward site.');
    }
    $input = $hostOnly ? 'https://'.$query['site'] : ($query['origin'] ?? null);
    $origin = music_provider_v1_management_origin($input);
    $request = $query['request'] ?? null;
    if ($origin !== $input || !is_string($request) || !preg_match('/^[a-f0-9]{64}$/D', $request)
        || (array_key_exists('popup', $query) && $query['popup'] !== '1')
        || array_diff(array_keys($query), [$hostOnly ? 'site' : 'origin', 'request', 'popup', 'v'])) {
        music_provider_v1_error('invalid_request', 422, 'Open a new connection request from your Stoneward admin.');
    }
    return ['origin'=>$origin, 'request_hash'=>hash('sha256', $request), 'expires_at'=>$now + 600,
        'popup'=>isset($query['popup'])] + ($outbound ? ['v'=>2] : []);
}

function music_site_connect_v1_check(array $request, int $now): void
{
    if (($request['expires_at'] ?? 0) <= $now || $request['expires_at'] > $now + 600) {
        music_provider_v1_error('expired', 410, 'This request expired. Start a new connection in Stoneward.');
    }
}

/** Each review is bound to one signed-in account and its current connection permissions. */
function music_site_connect_v1_workspace(PDO $pdo, int $workspaceId, int $userId, string $origin, int $nowMs, bool $lock, ?array $prepared=null): ?array
{
    if (!music_provider_v1_manager($pdo, $workspaceId, $userId)) return null;
    $suffix = $lock && $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql' ? ' FOR UPDATE' : '';
    $q = $pdo->prepare('SELECT * FROM music_provider_sites_v1 WHERE workspace_id=? AND origin=?'.$suffix);
    $q->execute([$workspaceId, $origin]);
    $site = $q->fetch(PDO::FETCH_ASSOC);
    if (!$site) return ['site_id'=>null, 'revision'=>0, 'publishing_revision'=>0];
    if ((int)$site['creator_user_id'] !== $userId || $site['environment'] !== 'production') return null;
    if (!in_array($site['status'], ['pending','active'], true)) {
        // Only a voluntary Stoneward disconnect leaves a binding on the revoked revision.
        $binding=$prepared ? music_connect_v2_binding($pdo,$site,$lock) : null;
        if ($site['status']!=='revoked' || !$binding || !hash_equals($binding['control_hash'],$prepared['control_hash'])) return null;
    }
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
    if (($request['v']??1)===2) {
        if (!music_connect_v2_ready($pdo)) music_provider_v1_error('schema_unavailable',503,'Run Database Upgrade on VP3 before using this request.');
        $request=music_connect_v2_review($pdo,$request,$nowMs);
    }
    $workspaces = [];
    foreach (music_workspace_resources_v330_accessible_workspaces($pdo, $user) as $workspace) {
        $id = (int)$workspace['id'];
        $snapshot = music_site_connect_v1_workspace($pdo, $id, (int)$user['id'], $request['origin'], $nowMs, false, $request['prepared']??null);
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

/** Only show a local explanation and a strictly formatted incident reference to the signed-in manager. */
function music_site_connect_v1_unavailable(string $origin, string $reason, int $status, string $ray, bool $domainProof = false): never
{
    $guidance = match ($reason) {
        'challenge' => 'Cloudflare requested browser verification. VP3 cannot complete an interactive challenge. Check Cloudflare Security Events for this request.',
        'blocked' => 'The artist site refused the verification request. Check the site’s access and hosting security logs.',
        'redirect' => 'The artist site redirected verification. Check the Public base URL in Stoneward, including www. VP3 must reach the exact HTTPS address directly.',
        'missing' => 'No current verification record was found. Check that the endpoint is installed on the displayed host and start one fresh connection in Stoneward within ten minutes.',
        'dns' => 'VP3 could not confirm a public address for this site. Check the artist domain and its public DNS records.',
        'tls' => 'VP3 could not establish verified HTTPS. Check the artist site’s certificate, chain and hostname.',
        'timeout' => 'The verification request timed out. Check the artist site’s response time and try again from Stoneward.',
        'busy' => 'The artist site is temporarily unavailable or rate limited. Wait before starting a new connection.',
        'response' => 'The artist site returned an unexpected response. Check that the verification endpoint serves current JSON during pairing.',
        default => 'VP3 could not complete the HTTPS request. Check PHP cURL and outbound HTTPS on the VP3 host.',
    };
    $line = 'GET '.$origin.($domainProof ? '/api/vp3-connect-domain.php' : '/api/vp3-music-pair.php');
    if ($status >= 100 && $status <= 599) $line .= ' · HTTP '.$status;
    $line .= ' · '.gmdate('Y-m-d H:i:s').' UTC';
    if (preg_match('/\A[a-f0-9]{16}(?:-[a-z0-9]{3,5})?\z/iD', $ray)) $line .= ' · Ray ID '.$ray;
    music_provider_v1_error('verification_unavailable', 502, $guidance, ['proof_reason'=>$reason, 'check'=>$line]);
}

function music_site_connect_v1_observer(int &$status, string &$ray, string &$reason): Closure
{
    return static function (int $http, string $type, array $headers, string $ip, int $errno) use (&$status, &$ray, &$reason): void {
        $status = $http;
        $ray = $headers['cf-ray'] ?? '';
        $reason = match (true) {
            strtolower($headers['cf-mitigated'] ?? '') === 'challenge' => 'challenge',
            $http >= 300 && $http < 400 => 'redirect',
            in_array($http, [401,403,406], true) => 'blocked',
            $http === 404 => 'missing',
            $http === 429 || $http >= 500 => 'busy',
            $errno === 28 || $http === 408 => 'timeout',
            in_array($errno, [35,51,58,60,77,83,90,91], true) => 'tls',
            $http === 0 => 'transport',
            default => 'response',
        };
    };
}

/** No redirects, callback paths, secrets or browser-provided network overrides. */
function music_site_connect_v1_proof(array $request, array $context): array
{
    $provider = music_provider_v1_base_url().'/api/music-provider-v1.php';
    $status = 0;
    $ray = '';
    $reason = 'dns';
    $observe = music_site_connect_v1_observer($status, $ray, $reason);
    try {
        $fetch = $context['verify_request'] ?? vp3_connected_site_transport_v1(
            $request['origin'], '/api/vp3-music-pair.php', 'Stoneward', observeDiscovery:$observe, freshProof:true
        );
        $reason = 'transport';
        $proof = $fetch();
    } catch (Throwable $error) {
        if ($reason === 'dns' && $error->getCode() === 503) $reason = 'transport';
        music_site_connect_v1_unavailable($request['origin'], $reason, $status, $ray);
    }
    if ($reason === 'challenge') {
        music_site_connect_v1_unavailable($request['origin'], $reason, $status, $ray);
    }
    if (!is_array($proof) || ($proof['ok'] ?? null) !== true || ($proof['protocol'] ?? null) !== 'vp3_music_pair_v1'
        || ($proof['origin'] ?? null) !== $request['origin'] || ($proof['provider_url'] ?? null) !== $provider
        || !is_string($proof['request_hash'] ?? null) || !hash_equals($request['request_hash'], $proof['request_hash'])
        || !is_string($proof['credential_hash'] ?? null) || !preg_match('/^[a-f0-9]{64}$/D', $proof['credential_hash'])
        || !is_int($proof['expires_at'] ?? null)
        || array_diff(array_keys($proof), ['ok','protocol','origin','provider_url','request_hash','credential_hash','expires_at'])) {
        music_provider_v1_error('verification_failed', 422, 'The request did not match this site. Open the latest connection request in Stoneward.', ['proof_reason'=>'mismatch']);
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
    if (!$choice || $choice['snapshot'] !== music_site_connect_v1_workspace($pdo, $workspaceId, $userId, $request['origin'], $now, false, $request['prepared']??null)) {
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
    if (($request['v']??1)===2) {
        if ($legacy || ($input['confirm']??null)!=='1')
            music_provider_v1_error('forbidden',403,'Check the code in Stoneward before approving this installation.');
        $proof=music_connect_v2_approve_proof($pdo,$request,$now,$context);
    } else {
        $proof = music_site_connect_v1_proof($request, $context);
    }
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
        $snapshot = music_site_connect_v1_workspace($pdo, $workspaceId, $userId, $origin, music_provider_v1_now($context), true, $request['prepared']??null);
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
        $prepared = ($request['v']??1)===2 ? $request['prepared'] : null;
        if ($prepared) {
            music_connect_v2_claim($pdo,$request,$snapshot['site_id'],$now);
        } elseif ($reconnect && music_connect_v2_ready($pdo)
            && music_connect_v2_binding($pdo,music_provider_v1_site($pdo,$siteId,true),true)) {
            music_provider_v1_error('connection_conflict',409,'Update Stoneward before reconnecting this installation.');
        }
        $expires = $now + ($prepared ? (int)$prepared['ttl_days']*MUSIC_CONNECT_V2_DAY : MUSIC_PROVIDER_V1_CREDENTIAL_TTL_MS);
        $challenge = $prepared['challenge'] ?? bin2hex(random_bytes(32));
        $verified = ($prepared['security']??null)==='standard' ? null : $now;
        if ($reconnect) {
            $pdo->prepare("UPDATE music_provider_sites_v1 SET revision=?,status='active',challenge=?,token_hash=?,
                credential_expires_ms=?,updated_ms=?,verified_ms=? WHERE site_id=?")
                ->execute([$revision, $challenge, $tokenHash, $expires, $now, $verified, $siteId]);
        } else {
            $q = $pdo->prepare('SELECT COUNT(*) FROM music_provider_sites_v1 WHERE workspace_id=?');
            $q->execute([$workspaceId]);
            if ((int)$q->fetchColumn() >= MUSIC_PROVIDER_V1_MAX_SITES) {
                music_provider_v1_error('site_limit', 429, 'This workspace reached its site registration limit.');
            }
            $pdo->prepare("INSERT INTO music_provider_sites_v1 (site_id,workspace_id,creator_user_id,origin,label,
                environment,revision,selection_revision,status,challenge,token_hash,credential_expires_ms,created_ms,updated_ms,verified_ms)
                VALUES(?,?,?,?,?,'production',1,0,'active',?,?,?,?,?,?)")
                ->execute([$siteId, $workspaceId, $userId, $origin, substr($origin, 8, 120), $challenge, $tokenHash, $expires, $now, $now, $verified]);
        }
        $pdo->prepare('INSERT INTO music_provider_credentials_v1(token_hash,site_id,issued_revision,expires_ms,created_ms) VALUES(?,?,?,?,?)')
            ->execute([$tokenHash, $siteId, $revision, $expires, $now]);
        if ($prepared) music_connect_v2_bind($pdo,$siteId,$revision,$prepared);
        $site = music_provider_v1_authorize_site($pdo, $siteId, $now, true);
        // Grants bind to the new site revision. An unchecked box never carries an old grant forward.
        if ($publish) music_provider_publish_set($pdo, $site, $userId, true, $now, 0);
        return music_provider_v1_management_save_receipt($pdo, $workspaceId, $actor, music_song_metadata_v1_uuid(),
            $request['request_hash'], $siteId, ['site_id'=>$siteId, 'revision'=>$revision, 'publishing'=>$publish]);
    });
}
