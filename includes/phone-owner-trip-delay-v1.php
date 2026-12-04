<?php
declare(strict_types=1);

const VP3_PHONE_TRIP_DELAY_MINUTES_V1 = [5,10,15];

function vp3_phone_trip_delay_install_v1(PDO $pdo,string $options):void
{
    $pdo->exec("CREATE TABLE IF NOT EXISTS vp3_phone_trip_delays_v1 (
        delay_ref CHAR(32) NOT NULL PRIMARY KEY,owner_user_id INT UNSIGNED NOT NULL,device_id CHAR(32) NOT NULL,
        trip_ref CHAR(32) NOT NULL,credential_hash CHAR(64) NOT NULL,request_hash CHAR(64) NOT NULL,
        revision BIGINT NOT NULL,minutes SMALLINT NOT NULL,created_epoch BIGINT NOT NULL,expires_epoch BIGINT NOT NULL,
        UNIQUE(trip_ref,request_hash),UNIQUE(trip_ref,revision),
        FOREIGN KEY(owner_user_id,device_id) REFERENCES vp3_phone_devices_v1(owner_user_id,id) ON DELETE CASCADE
    )".$options);
}

function vp3_phone_trip_delay_latest_v1(PDO $pdo,array $d,string $tripRef):?array
{
    $q=vp3_phone_sql_v1($pdo,'SELECT * FROM vp3_phone_trip_delays_v1 WHERE trip_ref=? AND owner_user_id=? AND device_id=? AND credential_hash=? ORDER BY revision DESC LIMIT 1',
        [$tripRef,(int)$d['owner_user_id'],$d['id'],$d['token_hash']]);
    $row=$q->fetch(PDO::FETCH_ASSOC);$q->closeCursor();
    return $row?:null;
}

function vp3_phone_trip_delay_active_v1(?array $trip,?array $share,array $d,int $now):bool
{
    return $trip&&in_array($trip['state'],['on_my_way','nearby'],true)&&hash_equals($d['token_hash'],$trip['credential_hash'])
        &&vp3_phone_owner_trip_current_share_v1($share,$d,$now,true)&&$trip['share_ref']===$share['share_ref'];
}

/** The worker and authenticated tap both use the exact latest update. */
function vp3_phone_trip_delay_source_minutes_v1(PDO $pdo,array $d,array $source,int $now):?int
{
    if(($source['type']??null)!=='owner_trip_delay'||!vp3_phone_owner_trip_ready_v1($pdo)
        ||!vp3_phone_owner_location_ready_v1($pdo)||!schema_metadata_table_exists($pdo,'vp3_phone_trip_delays_v1'))return null;
    $trip=vp3_phone_owner_trip_row_v1($pdo,$d);
    $share=vp3_phone_owner_location_row_v1($pdo,$d);
    if(!vp3_phone_trip_delay_active_v1($trip,$share,$d,$now))return null;
    $delay=vp3_phone_trip_delay_latest_v1($pdo,$d,$trip['trip_ref']);
    if(!$delay||$delay['delay_ref']!==($source['id']??null)||(int)$delay['revision']!==($source['revision']??null)
        ||(int)$delay['expires_epoch']!==($source['expires_epoch']??null)||(int)$delay['expires_epoch']<=$now)return null;
    $minutes=(int)$delay['minutes'];
    return in_array($minutes,VP3_PHONE_TRIP_DELAY_MINUTES_V1,true)?$minutes:null;
}

function vp3_phone_trip_delay_view_v1(PDO $pdo,array $d,array $delay):array
{
    $notice=null;
    if(vp3_phone_push_delivery_ready_v1($pdo)){
        $q=vp3_phone_sql_v1($pdo,"SELECT * FROM vp3_phone_push_outbox_v1 WHERE owner_user_id=? AND device_id=? AND credential_hash=? AND source_type='owner_trip_delay' AND source_id=?",
            [(int)$d['owner_user_id'],$d['id'],$d['token_hash'],$delay['delay_ref']]);
        $notice=$q->fetch(PDO::FETCH_ASSOC);$q->closeCursor();
    }
    return ['minutes'=>(int)$delay['minutes'],'created_epoch'=>(int)$delay['created_epoch'],'revision'=>(int)$delay['revision'],
        'notification'=>$notice?vp3_phone_push_delivery_public_v1($notice):null];
}

/** Only the authenticated owner may send a preset for the selected trip. */
function vp3_phone_trip_delay_owner_v1(PDO $pdo,int $owner,array $input):array
{
    if($owner<1||function_exists('vp3_participant_scope_v1')&&vp3_participant_scope_v1()!==null)
        throw new RuntimeException('Account owner access required.',403);
    $id=$input['device_id']??null;$tripRef=$input['trip_ref']??null;$request=$input['request_id']??null;$minutes=$input['delay_minutes']??null;
    if(count($input)!==4||!is_string($id)||!preg_match('/^[a-f0-9]{32}$/D',$id)||!is_string($tripRef)||!preg_match('/^[a-f0-9]{32}$/D',$tripRef)
        ||!is_string($request)||!preg_match('/^[A-Za-z0-9_.:-]{12,100}$/D',$request)||!in_array($minutes,VP3_PHONE_TRIP_DELAY_MINUTES_V1,true))
        throw new RuntimeException('Choose 5, 10, or 15 minutes for the active trip.',422);
    if(!vp3_phone_owner_trip_ready_v1($pdo)||!vp3_phone_owner_location_ready_v1($pdo)||!schema_metadata_table_exists($pdo,'vp3_phone_trip_delays_v1'))
        throw new RuntimeException('Run Database Upgrade to send trip updates.',503);
    $hash=hash('sha256',$request);
    return vp3_phone_transaction_v1($pdo,static function()use($pdo,$owner,$id,$tripRef,$hash,$minutes):array{
        vp3_phone_account_v1($pdo,$owner,true);
        $now=time();$d=vp3_phone_row_v1($pdo,$owner,$id);
        if($d['device_status']!=='approved'||(int)$d['expires_at']<=$now)throw new RuntimeException('This phone is unavailable.',403);
        $trip=vp3_phone_owner_trip_row_v1($pdo,$d);
        if(!$trip||$trip['trip_ref']!==$tripRef||!hash_equals($d['token_hash'],$trip['credential_hash']))
            throw new RuntimeException('This trip ended or changed.',409);
        $q=vp3_phone_sql_v1($pdo,'SELECT * FROM vp3_phone_trip_delays_v1 WHERE trip_ref=? AND request_hash=? AND owner_user_id=? AND device_id=? AND credential_hash=?',
            [$tripRef,$hash,$owner,$id,$d['token_hash']]);
        $prior=$q->fetch(PDO::FETCH_ASSOC);$q->closeCursor();
        if($prior){
            if((int)$prior['minutes']!==$minutes)throw new RuntimeException('This request has already been used.',409);
            return ['delay'=>vp3_phone_trip_delay_view_v1($pdo,$d,$prior),'duplicate'=>true];
        }
        $share=vp3_phone_owner_location_row_v1($pdo,$d);
        if(!vp3_phone_trip_delay_active_v1($trip,$share,$d,$now))throw new RuntimeException('This trip ended or changed.',409);
        vp3_phone_sql_v1($pdo,'DELETE FROM vp3_phone_trip_delays_v1 WHERE owner_user_id=? AND device_id=? AND created_epoch<?',[$owner,$id,$now-30*86400]);
        $latest=vp3_phone_trip_delay_latest_v1($pdo,$d,$tripRef);
        $ref=bin2hex(random_bytes(16));$revision=(int)($latest['revision']??0)+1;
        $expires=min($now+600,(int)$share['ends_epoch']?:PHP_INT_MAX);
        vp3_phone_sql_v1($pdo,'INSERT INTO vp3_phone_trip_delays_v1(delay_ref,owner_user_id,device_id,trip_ref,credential_hash,request_hash,revision,minutes,created_epoch,expires_epoch) VALUES(?,?,?,?,?,?,?,?,?,?)',
            [$ref,$owner,$id,$tripRef,$d['token_hash'],$hash,$revision,$minutes,$now,$expires]);
        $notice=vp3_phone_push_event_enqueue_v1($pdo,$d,['type'=>'owner_trip_delay','id'=>$ref,'revision'=>$revision,'expires_epoch'=>$expires],$now);
        return ['delay'=>['minutes'=>$minutes,'created_epoch'=>$now,'revision'=>$revision,'notification'=>$notice],'duplicate'=>false];
    });
}
