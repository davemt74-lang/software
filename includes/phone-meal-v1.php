<?php
declare(strict_types=1);

require_once __DIR__.'/phone-tracking-v1.php';
require_once __DIR__.'/fitness-client-v1.php';
require_once __DIR__.'/fitness-connection-v2.php';

const VP3_PHONE_MEAL_SECONDS_V1 = 600;

/** Both ends recheck live access under the account lock. Identity-only Fitness links suffice. */
function vp3_phone_meal_grant_v1(PDO $pdo,int $owner): ?int
{
    if (vp3_phone_authorized_owner_v1($pdo,$owner,true)===null
        || (function_exists('vp3_participant_scope_v1') && vp3_participant_scope_v1()!==null)
        || !schema_metadata_table_exists($pdo,'user_connected_sites')
        || !vp3_phone_dashboard_ready_v1($pdo)) return null;
    $grant=vp3_fitness_grant_v2($pdo,$owner,true);
    return !empty($grant['linked']) ? (int)$grant['id'] : null;
}

function vp3_phone_meal_personal_v1(PDO $pdo,array $device): bool
{
    $now=time();
    if ($device['device_status']!=='approved' || (int)$device['expires_at']<=$now
        || $device['device_role']!=='owner') return false;
    // A personal phone can subsequently be assigned to an employee or family member.
    $policy=vp3_phone_dashboard_control_v1($pdo,$device)['policy'];
    return $policy['role']==='owner' && $policy['assigned']===false
        && ($policy['expires']===null || (int)$policy['expires']>$now);
}

/** The browser sees only an expiry, random nonce and MAC. This cannot sign anyone in. */
function vp3_phone_meal_mac_v1(string $secret,array $device,int $grant,string $challenge): string
{
    return hash_hmac('sha256',implode("\n",['VP3-Phone-Meal/1',$device['owner_user_id'],$grant,
        $device['id'],$device['token_hash'],$challenge]),$secret);
}

function vp3_phone_meal_holder_v1(PDO $pdo,string $token,string $action,array $input): array
{
    $id=$input['device_id']??null;
    if (!in_array($action,['meal_status','meal_open','connected_apps'],true) || count($input)!==1
        || !is_string($id) || !preg_match('/^[a-f0-9]{32}$/D',$id)) {
        throw new RuntimeException('Check the phone request.',422);
    }
    $apps=$action==='connected_apps';
    $off=$apps?['fitness'=>false,'fourbag'=>false,'eligible'=>false]:['eligible'=>false];
    if (!vp3_phone_secret_valid_v1($token)) return $off;
    $hash=vp3_extension_hash_v2000($token);
    $owner=(int)vp3_phone_sql_v1($pdo,'SELECT owner_user_id FROM vp3_phone_devices_v1 WHERE id=? AND token_hash=?',
        [$id,$hash])->fetchColumn();
    $secret=vp3_fitness_client_secret_v1();
    if (!$owner || (!$apps && $secret==='')) return $off;
    return vp3_phone_transaction_v1($pdo,static function()use($pdo,$owner,$id,$hash,$secret,$action,$apps,$off):array {
        if ($apps) {
            if (vp3_phone_authorized_owner_v1($pdo,$owner,true)===null
                || (function_exists('vp3_participant_scope_v1') && vp3_participant_scope_v1()!==null)
                || !vp3_phone_dashboard_ready_v1($pdo)) return $off;
        } else {
            $grant=vp3_phone_meal_grant_v1($pdo,$owner);
            if ($grant===null) return $off;
        }
        $device=vp3_phone_row_v1($pdo,$owner,$id);
        if (!hash_equals($device['token_hash'],$hash) || !vp3_phone_meal_personal_v1($pdo,$device)) return $off;
        if ($apps) {
            // Home needs link flags only. Never open either app, issue a meal proof,
            // read a player token or poll a third-party gateway on a phone refresh.
            $fitness=!empty(vp3_fitness_grant_v2($pdo,$owner)['linked']);
            $fourbag=false;
            if (schema_metadata_table_exists($pdo,'vp3_fourbag_v33')) {
                $check=$pdo->prepare("SELECT 1 FROM vp3_fourbag_v33 WHERE owner_id=? AND link_state='linked' AND created_at>?");
                $check->execute([$owner,time()-90*86400]);
                $fourbag=(bool)$check->fetchColumn();
            }
            return ['fitness'=>$fitness,'fourbag'=>$fourbag,'eligible'=>$fitness&&$secret!==''];
        }
        if ($action==='meal_status') return ['eligible'=>true];
        $challenge=(time()+VP3_PHONE_MEAL_SECONDS_V1).'.'.bin2hex(random_bytes(16));
        return ['eligible'=>true,'proof'=>$challenge.'.'.vp3_phone_meal_mac_v1($secret,$device,$grant,$challenge)];
    });
}

/** Only a signed request from Fitness for its currently signed-in VP3 identity reaches here. */
function vp3_phone_meal_verify_v1(PDO $pdo,array $user,string $secret,string $proof): array
{
    if (!preg_match('/^([0-9]{10})\.([0-9a-f]{32})\.([0-9a-f]{64})$/D',$proof,$parts)
        || !vp3_fitness_private_v2($user) || !schema_metadata_table_exists($pdo,'vp3_phone_devices_v1')) {
        return ['state'=>'locked'];
    }
    $owner=(int)$user['id'];
    return vp3_phone_transaction_v1($pdo,static function()use($pdo,$owner,$secret,$parts):array {
        $grant=vp3_phone_meal_grant_v1($pdo,$owner);
        $now=time();
        if ($grant===null || (int)$parts[1]<=$now || (int)$parts[1]>$now+VP3_PHONE_MEAL_SECONDS_V1) {
            return ['state'=>'locked'];
        }
        // No device identifier travels to Fitness. A VP3 account can have up to 32 active pairings.
        $devices=vp3_phone_sql_v1($pdo,"SELECT id,owner_user_id,device_status,device_role,expires_at,token_hash
            FROM vp3_phone_devices_v1 WHERE owner_user_id=? AND device_status='approved'
            AND device_role='owner' AND expires_at>? ORDER BY id LIMIT 32".vp3_phone_lock_v1($pdo),
            [$owner,$now])->fetchAll(PDO::FETCH_ASSOC);
        foreach ($devices as $device) {
            $mac=vp3_phone_meal_mac_v1($secret,$device,$grant,$parts[1].'.'.$parts[2]);
            if (hash_equals($mac,$parts[3]) && vp3_phone_meal_personal_v1($pdo,$device)) return ['state'=>'ready'];
        }
        return ['state'=>'locked'];
    });
}
