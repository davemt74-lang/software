<?php
declare(strict_types=1);

require_once __DIR__.'/phone-tracking-http-v1.php';
require_once __DIR__.'/phone-tracking-v1.php';
require_once __DIR__.'/profile-browser-phone-schema-v1.php';

// Diagnostics never call the normal status, camera, grant or call actions.
// Even those actions' read paths can refresh leases or reconcile records.
function phone_diagnostics_holder_hash_r7(): string
{
    vp3_phone_http_transport_v1();
    if (($_SERVER['REQUEST_METHOD']??'') !== 'POST') throw new RuntimeException('POST required.',405);
    $origin = (vp3_phone_http_secure_v1() ? 'https://' : 'http://').($_SERVER['HTTP_HOST']??'');
    if (($_SERVER['HTTP_X_VP3_PHONE']??'') !== '1'
        || (isset($_SERVER['HTTP_ORIGIN']) && strcasecmp($origin,$_SERVER['HTTP_ORIGIN']) !== 0)
        || ($_SERVER['HTTP_SEC_FETCH_SITE']??'same-origin') !== 'same-origin') {
        throw new RuntimeException('Invalid origin.',403);
    }
    $token = $_COOKIE['vp3_phone_device_v1']??null;
    if (!vp3_phone_secret_valid_v1($token)) throw new RuntimeException('Phone unavailable.',403);
    return vp3_extension_hash_v2000($token);
}

// Calling can be absent on an otherwise fully configured phone. If installed,
// a read failure is not evidence of an idle call.
function phone_diagnostics_call_rows_r7(PDO $db, string $sql, array $args): array
{
    try {
        return vp3_phone_sql_v1($db,$sql,$args)->fetchAll(PDO::FETCH_COLUMN);
    } catch (PDOException $e) {
        if ($e->getCode()==='42S02' || ($db->getAttribute(PDO::ATTR_DRIVER_NAME)==='sqlite'
            && str_contains($e->getMessage(),'no such table: phone_'))) return [];
        throw $e;
    }
}

/** The holder lookup and the HomeServer selector use identical fences.
 *  The opaque revision is for comparing observations, never a credential.
 *  Server time limits both the ordinary heartbeat and the existing policy.
 *  Diagnostic reads do not renew either one. */
function phone_diagnostics_rows_r7(PDO $db, int $owner, ?string $hash=null): array
{
    if ($owner<1 || vp3_phone_authorized_owner_v1($db,$owner,false)===null) {
        throw new RuntimeException('Phone unavailable.',403);
    }
    $now = time();
    $call = phone_diagnostics_call_rows_r7($db,
        "SELECT 1 FROM phone_browser_calls_v1 WHERE owner_user_id=?
            AND ((state='prepared' AND intent_expires_epoch>?) OR state IN ('dialing','ringing','answered')) LIMIT 1",
        [$owner,$now]) || vp3_profile_browser_phone_active_v1($db,$owner);
    $callback = $call ? [] : phone_diagnostics_call_rows_r7($db,
        "SELECT DISTINCT device_id FROM phone_managed_callback_requests_v1 WHERE owner_user_id=?
            AND state IN ('pending','approved','dispatch_claimed') AND expires_epoch>?",[$owner,$now]);

    $sql = "SELECT d.id,d.token_hash,d.generation,d.device_name,d.device_role,d.device_status,
        d.expires_at,d.last_seen_at,c.policy,c.revision,
        EXISTS (SELECT 1 FROM vp3_phone_camera_sessions_v1 s
            WHERE s.owner_user_id=d.owner_user_id AND s.device_id=d.id AND s.state IN ('sharing','answered')
            AND s.expires_at>? AND (s.holder_seen IS NULL OR s.holder_seen>?)) AS camera_busy,
        EXISTS (SELECT 1 FROM vp3_phone_transcript_grants g WHERE g.device_id=d.id AND g.take_id IS NOT NULL
            AND g.heartbeat>=?) AS mic_busy
        FROM vp3_phone_devices_v1 d LEFT JOIN vp3_phone_controls_v1 c
            ON c.owner_user_id=d.owner_user_id AND c.device_id=d.id
        WHERE d.owner_user_id=? AND d.device_status='approved' AND d.device_role='owner'
            AND d.expires_at>? AND d.last_seen_at>?";
    $args = [$now,$now-VP3_PHONE_CAMERA_LEASE_SECONDS_V1,$now*1000-65000,$owner,$now,$now-VP3_PHONE_FRESH_SECONDS_V1];
    if ($hash!==null) {
        $sql.=' AND d.token_hash=?';
        $args[]=$hash;
    }
    $rows=vp3_phone_sql_v1($db,$sql.' ORDER BY d.id LIMIT 32',$args)->fetchAll(PDO::FETCH_ASSOC);
    // A regular status update can cross a second boundary during this read.
    $now=time();
    $out=[];
    foreach ($rows as $r) {
        if (!preg_match('/^[a-f0-9]{32}$/D',$r['id']) || !preg_match('/^[a-f0-9]{64}$/D',$r['token_hash'])
            || ($hash!==null && !hash_equals($hash,$r['token_hash'])) || (int)$r['generation']<1
            || (int)$r['expires_at']<=$now || (int)$r['last_seen_at']>$now || (int)$r['last_seen_at']<=$now-VP3_PHONE_FRESH_SECONDS_V1
            || $r['device_role']!=='owner' || $r['device_status']!=='approved') continue;
        $policy = $r['policy']===null ? [] : json_decode($r['policy'],true,32,JSON_THROW_ON_ERROR);
        if (!is_array($policy)) continue;
        $policy += vp3_phone_dashboard_defaults_v1($r);
        if ($policy['role']!=='owner' || $policy['assigned']!==false
            || ($policy['expires']!==null && (!is_int($policy['expires']) || $policy['expires']<=$now))) continue;
        $revision=hash('sha256',implode('|',['phone.diagnostics.r7',$owner,$r['id'],$r['generation'],
            $r['token_hash'],$r['revision']??0]));
        $out[]=['owner'=>$owner,'device'=>$r['id'],'revision'=>$revision,
            'generation'=>(int)$r['generation'],'label'=>$r['device_name'],
            'expires_at'=>min((int)$r['expires_at'],$policy['expires']??PHP_INT_MAX),
            'busy'=>$call || in_array($r['id'],$callback,true) || $r['camera_busy'] || $r['mic_busy']];
    }
    return $out;
}

function phone_diagnostics_holder_r7(PDO $db): array
{
    $hash=phone_diagnostics_holder_hash_r7();
    $owner=(int)vp3_phone_sql_v1($db,'SELECT owner_user_id FROM vp3_phone_devices_v1 WHERE token_hash=?',[$hash])->fetchColumn();
    $rows=phone_diagnostics_rows_r7($db,$owner,$hash);
    if (count($rows)!==1) throw new RuntimeException('Phone unavailable.',403);
    return $rows[0];
}

function phone_diagnostics_authority_r7(PDO $db): array
{
    $phone=phone_diagnostics_holder_r7($db);
    if ($phone['busy']) throw new RuntimeException('Phone in use.',409);
    return array_intersect_key($phone,array_flip(['owner','device','revision']));
}

function phone_diagnostics_devices_r7(PDO $db, int $owner): array
{
    $devices=[];
    foreach (phone_diagnostics_rows_r7($db,$owner) as $phone) {
        if (!$phone['busy']) $devices[]=['device'=>$phone['device'],'label'=>$phone['label'],'revision'=>$phone['revision']];
    }
    return $devices;
}

function phone_diagnostics_check_r7(PDO $db, array $input): array
{
    if (($input['action']??null)!=='check' || !is_string($input['device_id']??null)
        || !is_int($input['generation']??null) || count($input)!==3) throw new RuntimeException('Invalid check.',422);
    $phone=phone_diagnostics_holder_r7($db);
    if ($phone['device']!==$input['device_id'] || $phone['generation']!==$input['generation']) {
        throw new RuntimeException('Phone changed.',403);
    }
    return ['device_id'=>$phone['device'],'generation'=>$phone['generation'],'revision'=>$phone['revision'],
        'expires_at'=>$phone['expires_at'],'busy'=>$phone['busy'],'receiver_id'=>null];
}
