<?php
declare(strict_types=1);

/**
 * A workspace grant proves administrator consent for one installation. Only a
 * separate origin proof can assert domain control. Never use a claimed host
 * for an automatic browser redirect or send a bearer through that browser.
 */
const MUSIC_CONNECT_V2_ACTIONS = ['connect.prepare','connect.cancel','connect.renew','connect.revoke'];
const MUSIC_CONNECT_V2_DAY = 86400000;

function music_connect_v2_install(PDO $pdo): void
{
    $tail = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql' ? ' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4' : '';
    $pdo->exec("CREATE TABLE IF NOT EXISTS music_provider_requests_v2 (
        request_hash CHAR(64) PRIMARY KEY, installation_id CHAR(36) NOT NULL, origin VARCHAR(261) NOT NULL,
        control_hash CHAR(64) NOT NULL, credential_hash CHAR(64) NOT NULL, security VARCHAR(16) NOT NULL,
        challenge CHAR(64) NOT NULL, ttl_days INTEGER NOT NULL, expires_at BIGINT NOT NULL, state VARCHAR(12) NOT NULL,
        bucket CHAR(64) NOT NULL
    )".$tail);
    $pdo->exec("CREATE TABLE IF NOT EXISTS music_provider_bindings_v2 (
        site_id CHAR(36) PRIMARY KEY, site_revision INTEGER NOT NULL, origin VARCHAR(261) NOT NULL,
        installation_id CHAR(36) NOT NULL, control_hash CHAR(64) NOT NULL, security VARCHAR(16) NOT NULL,
        challenge CHAR(64) NOT NULL, ttl_days INTEGER NOT NULL, previous_hash CHAR(64) NULL, renewed_ms BIGINT NULL
    )".$tail);
}

function music_connect_v2_ready(PDO $pdo): bool
{
    try {
        $fields = [
            'music_provider_requests_v2'=>['request_hash','installation_id','origin','control_hash','credential_hash','security','challenge','ttl_days','expires_at','state','bucket'],
            'music_provider_bindings_v2'=>['site_id','site_revision','origin','installation_id','control_hash','security','challenge','ttl_days','previous_hash','renewed_ms'],
        ];
        foreach ($fields as $table=>$columns) {
            if (array_diff($columns, music_provider_v1_columns($pdo,$table))
                || !in_array([$columns[0]],music_provider_v1_unique_keys($pdo,$table),true)) return false;
        }
        return true;
    } catch (Throwable) { return false; }
}

function music_connect_v2_lock(PDO $pdo, bool $lock): string
{
    return $lock && $pdo->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql' ? ' FOR UPDATE' : '';
}

function music_connect_v2_binding(PDO $pdo, array $site, bool $lock=false, bool $shared=false): ?array
{
    $suffix=music_connect_v2_lock($pdo,$lock);
    $q=$pdo->prepare('SELECT * FROM music_provider_bindings_v2 WHERE site_id=? AND site_revision=? AND origin=?'.($shared&&$suffix!==''?' LOCK IN SHARE MODE':$suffix));
    $q->execute([$site['site_id'],$site['revision'],$site['origin']]);
    $row=$q->fetch(PDO::FETCH_ASSOC);
    return $row ?: null;
}

function music_connect_v2_active(PDO $pdo, array $site, bool $lock=false, bool $shared=false): bool
{
    // Existing verified sites retain their v1 contract without a lookup.
    if ($site['verified_ms']!==null) return true;
    if ($site['status']!=='active' || $site['environment']!=='production') return false;
    $binding=music_connect_v2_binding($pdo,$site,$lock,$shared);
    return ($binding['security']??null)==='standard' && hash_equals($binding['challenge'],$site['challenge']);
}

function music_connect_v2_require_domain(array $site): void
{
    if (($site['verified_ms']??null)===null)
        music_provider_v1_error('domain_required',403,'This feature requires Enhanced security with a verified domain.');
}

function music_connect_v2_hex(mixed $value): string
{
    if (!is_string($value) || !preg_match('/^[a-f0-9]{64}$/D',$value))
        music_provider_v1_error('invalid_request',422,'Start a new Stoneward connection.');
    return $value;
}

function music_connect_v2_conflict(): never
{
    music_provider_v1_error('connection_conflict',409,'The connection changed or does not match this installation. Review it in VP3 Connect.');
}

function music_connect_v2_request(PDO $pdo, array $request, int $now, bool $lock=false): array
{
    $q=$pdo->prepare('SELECT * FROM music_provider_requests_v2 WHERE request_hash=?'.music_connect_v2_lock($pdo,$lock));
    $q->execute([$request['request_hash']]);
    $row=$q->fetch(PDO::FETCH_ASSOC);
    if (!$row || $row['state']!=='pending' || $row['origin']!==$request['origin']
        || $row['installation_id']!==music_provider_v1_installation($pdo)['installation_id'])
        music_provider_v1_error('request_conflict',409,'This sign-in was cancelled, replaced or already used. Start a new request from Stoneward.');
    music_site_connect_v1_check(['expires_at'=>(int)$row['expires_at']],intdiv($now,1000));
    return $row;
}

/** The consent form is bound to the exact prepared record. Re-read it under lock before granting. */
function music_connect_v2_review(PDO $pdo,array $request,int $now): array
{
    $row=music_connect_v2_request($pdo,$request,$now);
    $request['prepared']=$row;
    $request['expires_at']=(int)$row['expires_at'];
    return $request;
}

function music_connect_v2_approve_proof(PDO $pdo,array $request,int $now,array $context): array
{
    $row=music_connect_v2_request($pdo,$request,$now);
    if ($row!==($request['prepared']??null)) music_connect_v2_conflict();
    require_once __DIR__.'/music-connect-domain-v2.php';
    music_connect_domain_v2_verify($row,$context);
    return ['credential_hash'=>$row['credential_hash'],'expires_at'=>(int)$row['expires_at']];
}

/** Bind this request exactly once. A fresh verified proof may recover a lost installation. */
function music_connect_v2_claim(PDO $pdo,array $request,?string $siteId,int $now): void
{
    $row=music_connect_v2_request($pdo,$request,$now,true);
    if ($row!==($request['prepared']??null)) music_connect_v2_conflict();
    if ($siteId!==null) {
        $site=music_provider_v1_site($pdo,$siteId,true);
        if (!$site) music_connect_v2_conflict();
        $bound=music_connect_v2_binding($pdo,$site,true);
        if ($row['security']==='standard' && ($site['verified_ms']!==null || !$bound
            || $bound['security']!=='standard' || !hash_equals($bound['control_hash'],$row['control_hash']))) {
            music_provider_v1_error('domain_required',403,'This registration requires independent proof. Reconnect with Enhanced security.');
        }
        if ($bound && $bound['security']==='managed' && $row['security']!=='managed')
            music_provider_v1_error('domain_required',403,'A managed site requires its provisioned installation.');
    }
    $q=$pdo->prepare("UPDATE music_provider_requests_v2 SET state='approved' WHERE request_hash=? AND state='pending'");
    $q->execute([$row['request_hash']]);
    if ($q->rowCount()!==1) music_connect_v2_conflict();
}

function music_connect_v2_bind(PDO $pdo,string $siteId,int $revision,array $row): void
{
    $pdo->prepare('DELETE FROM music_provider_bindings_v2 WHERE site_id=?')->execute([$siteId]);
    $pdo->prepare('INSERT INTO music_provider_bindings_v2
        (site_id,site_revision,origin,installation_id,control_hash,security,challenge,ttl_days)
        VALUES(?,?,?,?,?,?,?,?)')->execute([$siteId,$revision,$row['origin'],$row['installation_id'],
            $row['control_hash'],$row['security'],$row['challenge'],$row['ttl_days']]);
}

function music_connect_v2_prepare(PDO $pdo,array $provider,array $input,string $control,int $now): array
{
    $key=music_connect_v2_hex($input['request_hash']??null);
    $credential=music_connect_v2_hex($input['credential_hash']??null);
    $mode=$input['security']??null;
    $days=$input['ttl_days']??null;
    if (!in_array($mode,['standard','https','dns','managed'],true)
        || !in_array($days,$mode==='standard'?[90]:[30,60,90],true) || $key===$credential)
        music_provider_v1_error('invalid_request',422,'Select a supported verification method and access period.');
    $origin=$input['origin'];
    $installation=$provider['installation_id'];
    // Stable for DNS propagation, never transferable to another method, installation or domain.
    $challenge=hash_hmac('sha256',implode('|',['vp3-domain-v2',$installation,$origin,$mode,$control]),$provider['signing_key']);
    $bucket=hash_hmac('sha256','pair|'.($_SERVER['REMOTE_ADDR']??'local'),$provider['signing_key']);
    return music_provider_v1_atomic($pdo,static function() use ($pdo,$key,$credential,$mode,$days,$control,$origin,$installation,$challenge,$bucket,$now) {
        $suffix=music_connect_v2_lock($pdo,true);
        $pdo->query('SELECT id FROM music_provider_settings_v1 WHERE id=1'.$suffix)->fetchColumn();
        $seconds=intdiv($now,1000);
        $pdo->prepare('DELETE FROM music_provider_requests_v2 WHERE expires_at<=?')->execute([$seconds]);
        $q=$pdo->prepare('SELECT COUNT(*),SUM(CASE WHEN bucket=? THEN 1 ELSE 0 END) FROM music_provider_requests_v2');
        $q->execute([$bucket]);[$total,$recent]=$q->fetch(PDO::FETCH_NUM);
        if ((int)$total>=5000 || (int)$recent>=120)
            music_provider_v1_error('rate_limited',429,'Wait before starting another connection.');
        $q=$pdo->prepare('SELECT 1 FROM music_provider_requests_v2 WHERE request_hash=?');
        $q->execute([$key]);
        if ($q->fetchColumn()) music_provider_v1_error('request_conflict',409,'Start a new sign-in request.');
        // A stale approval tab must not replace the credential for a newer sign-in.
        $pdo->prepare("UPDATE music_provider_requests_v2 SET state='cancelled'
            WHERE installation_id=? AND origin=? AND control_hash=? AND state='pending'")
            ->execute([$installation,$origin,$control]);
        $expires=$seconds+600;
        $pdo->prepare("INSERT INTO music_provider_requests_v2
            (request_hash,installation_id,origin,control_hash,credential_hash,security,challenge,ttl_days,expires_at,state,bucket)
            VALUES(?,?,?,?,?,?,?,?,?,'pending',?)")->execute([$key,$installation,$origin,$control,$credential,$mode,$challenge,$days,$expires,$bucket]);
        return ['ok'=>true,'installation_id'=>$installation,'request_hash'=>$key,'security'=>$mode,
            'ttl_days'=>$days,'challenge'=>$challenge,'expires_at'=>$expires];
    });
}

/** Validate both the installation secret and the current site token. Only a committed renewal
 * can acknowledge an exact replay of its immediate predecessor after a lost HTTP response. */
function music_connect_v2_access(PDO $pdo,array $input,string $control,string $tokenHash,?string $next,int $now,bool $lock): array
{
    $site=music_provider_v1_authorize_site($pdo,music_provider_v1_uuid($input['site_id']??null),$now,$lock);
    $binding=music_connect_v2_binding($pdo,$site,$lock);
    if (!$binding || $binding['origin']!==$input['origin'] || $binding['installation_id']!==$input['installation_id']
        || !hash_equals($binding['control_hash'],$control) || !hash_equals($binding['challenge'],$site['challenge']))
        music_provider_v1_error('invalid_credential',401,'This installation does not match the active site.');
    $replay=$next!==null && hash_equals($site['token_hash'],$next)
        && hash_equals((string)$binding['previous_hash'],$tokenHash);
    if (!$replay && !hash_equals($site['token_hash'],$tokenHash))
        music_provider_v1_error('invalid_credential',401,'This credential is no longer active.');
    return [$site,$binding,$replay];
}

function music_connect_v2_action(PDO $pdo,string $bearer,array $input,array $context=[]): array
{
    $action=$input['action']??'';
    $fields=match($action) {
        'connect.prepare'=>['request_hash','credential_hash','security','ttl_days'],
        'connect.cancel'=>['request_hash'],
        'connect.renew'=>['site_id','credential_hash'],
        'connect.revoke'=>['site_id'],
        default=>music_provider_v1_error('unsupported_action',422,'Choose a supported connection action.'),
    };
    if (($input['protocol']??null)!==MUSIC_PROVIDER_V1_PROTOCOL
        || array_diff(array_keys($input),['protocol','action','installation_id','origin','control',...$fields]))
        music_provider_v1_error('invalid_request',422,'Unexpected connection fields.');
    $provider=music_provider_v1_installation($pdo);
    $installation=$provider['installation_id'];
    $origin=music_provider_v1_management_origin($input['origin']??null);
    if ($input['origin']!==$origin || ($input['installation_id']??null)!==$installation) music_connect_v2_conflict();
    $control=hash('sha256',music_connect_v2_hex($input['control']??null));
    $now=music_provider_v1_now($context);
    if (in_array($action,['connect.prepare','connect.cancel'],true)) {
        if ($bearer!=='') music_provider_v1_error('invalid_request',422,'Unexpected pairing authorization.');
        if ($action==='connect.prepare') return music_connect_v2_prepare($pdo,$provider,$input,$control,$now);
        $key=music_connect_v2_hex($input['request_hash']??null);
        $q=$pdo->prepare("UPDATE music_provider_requests_v2 SET state='cancelled'
            WHERE request_hash=? AND installation_id=? AND origin=? AND control_hash=? AND state='pending'");
        $q->execute([$key,$installation,$origin,$control]);
        if ($q->rowCount()!==1) music_connect_v2_conflict();
        return ['ok'=>true,'installation_id'=>$installation,'cancelled'=>true];
    }
    $tokenHash=music_provider_v1_management_credential($bearer);
    $next=$action==='connect.renew'?music_connect_v2_hex($input['credential_hash']??null):null;
    [$site,$binding,$replay]=music_connect_v2_access($pdo,$input,$control,$tokenHash,$next,$now,false);
    if ($next!==null && !$replay) {
        if ($now+7*MUSIC_CONNECT_V2_DAY < (int)$site['credential_expires_ms'])
            music_provider_v1_error('renewal_early',409,'Renew in the final seven days of access.');
        // No database lock is held during DNS or HTTPS verification.
        require_once __DIR__.'/music-site-connect-v1.php';
        require_once __DIR__.'/music-connect-domain-v2.php';
        music_connect_domain_v2_verify($binding,$context);
    }
    return music_provider_v1_atomic($pdo,static function() use ($pdo,$site,$binding,$input,$control,$tokenHash,$next,$installation,$context) {
        $pdo->query('SELECT id FROM music_provider_settings_v1 WHERE id=1'.music_connect_v2_lock($pdo,true))->fetchColumn();
        $now=music_provider_v1_now($context);
        [$current,$currentBinding,$replayed]=music_connect_v2_access($pdo,$input,$control,$tokenHash,$next,$now,true);
        $id=$current['site_id'];
        if ((int)$site['revision']!==(int)$current['revision']) music_connect_v2_conflict();
        $base=['ok'=>true,'installation_id'=>$installation,'site_id'=>$id];
        if ($next===null) {
            // A voluntary disconnect invalidates all current grants. A subsequent
            // login needs a new manager approval and proof of the same installation.
            $pdo->prepare("UPDATE music_provider_sites_v1 SET status='revoked',revision=revision+1,
                verified_ms=NULL,updated_ms=? WHERE site_id=?")->execute([$now,$id]);
            $pdo->prepare('UPDATE music_provider_bindings_v2 SET site_revision=site_revision+1,previous_hash=NULL WHERE site_id=?')
                ->execute([$id]);
            return $base+['revoked'=>true];
        }
        $settings=['security'=>$binding['security'],'ttl_days'=>(int)$binding['ttl_days']];
        if ($replayed) return $base+$settings+['credential_expires_ms'=>(int)$current['credential_expires_ms']];
        if ($binding!==$currentBinding || !hash_equals($current['token_hash'],$tokenHash)) music_connect_v2_conflict();
        $q=$pdo->prepare('SELECT 1 FROM music_provider_credentials_v1 WHERE token_hash=?');
        $q->execute([$next]);
        if ($q->fetchColumn()) music_provider_v1_error('credential_conflict',409,'This credential was already used.');
        $expires=$now+(int)$binding['ttl_days']*MUSIC_CONNECT_V2_DAY;
        // A rotation keeps the approved site revision and grants. A reconnect does not.
        $pdo->prepare('INSERT INTO music_provider_credentials_v1(token_hash,site_id,issued_revision,expires_ms,created_ms) VALUES(?,?,?,?,?)')
            ->execute([$next,$id,$current['revision'],$expires,$now]);
        $pdo->prepare('UPDATE music_provider_sites_v1 SET token_hash=?,credential_expires_ms=?,verified_ms=?,updated_ms=? WHERE site_id=?')
            ->execute([$next,$expires,$binding['security']==='standard'?null:$now,$now,$id]);
        $pdo->prepare('UPDATE music_provider_bindings_v2 SET previous_hash=?,renewed_ms=? WHERE site_id=?')
            ->execute([$tokenHash,$now,$id]);
        return $base+$settings+['credential_expires_ms'=>$expires];
    });
}
