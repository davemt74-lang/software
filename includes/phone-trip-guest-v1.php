<?php
declare(strict_types=1);

require_once __DIR__.'/phone-trip-pickup-replies-v1.php';

function vp3_phone_trip_guest_install_v1(PDO $pdo,string $options):void
{
    $pdo->exec("CREATE TABLE IF NOT EXISTS vp3_phone_trip_guests_v1 (
        trip_ref CHAR(32) NOT NULL PRIMARY KEY, link_ref CHAR(32) NOT NULL UNIQUE,
        owner_user_id INT UNSIGNED NOT NULL, device_id CHAR(32) NOT NULL, credential_hash CHAR(64) NOT NULL,
        mode VARCHAR(8) NOT NULL, expires_epoch BIGINT NOT NULL,
        FOREIGN KEY(trip_ref) REFERENCES vp3_phone_owner_trips_v1(trip_ref) ON DELETE CASCADE
    )".$options);
    vp3_trip_pickup_install_v1($pdo,$options);
}

function vp3_phone_trip_guest_ready_v1(PDO $pdo):bool
{
    return schema_metadata_table_exists($pdo,'vp3_phone_trip_guests_v1');
}

function vp3_phone_trip_guest_row_v1(PDO $pdo,string $ref,int $now):?array
{
    if(!vp3_phone_trip_guest_ready_v1($pdo))return null;
    $q=vp3_phone_sql_v1($pdo,'SELECT * FROM vp3_phone_trip_guests_v1 WHERE trip_ref=? AND expires_epoch>?',[$ref,$now]);
    $row=$q->fetch(PDO::FETCH_ASSOC);$q->closeCursor();return $row?:null;
}

function vp3_phone_trip_guest_clear_v1(PDO $pdo,string $ref):void
{
    if(vp3_phone_trip_guest_ready_v1($pdo))vp3_phone_sql_v1($pdo,'DELETE FROM vp3_phone_trip_guests_v1 WHERE trip_ref=?',[$ref]);
}

function vp3_phone_trip_guest_proof_v1(array $row,?string $key):?string
{
    return $key===null?null:hash_hmac('sha256','trip-guest-v1/'.$row['trip_ref'].'/'.$row['link_ref'],$key);
}

function vp3_phone_trip_guest_owner_view_v1(PDO $pdo,array $d,int $now):?array
{
    if(!vp3_phone_trip_guest_ready_v1($pdo)||$d['device_status']!=='approved'||(int)$d['expires_at']<=$now
        ||function_exists('vp3_participant_scope_v1')&&vp3_participant_scope_v1()!==null)return null;
    $trip=vp3_phone_owner_trip_row_v1($pdo,$d);$point=vp3_phone_owner_location_row_v1($pdo,$d);
    if(!$trip||!$point||$trip['share_ref']!==$point['share_ref']||!hash_equals($d['token_hash'],$trip['credential_hash'])
        ||!in_array($trip['state'],['on_my_way','nearby'],true)||!vp3_phone_owner_trip_current_share_v1($point,$d,$now,true))return null;
    $route=vp3_phone_trip_route_row_v1($pdo,$trip['trip_ref']);$base=vp3_phone_trip_route_base_v1();
    if(!$base||!vp3_phone_trip_route_enabled_v1($route)||!hash_equals($route['provider_hash'],hash('sha256',$base))||empty($trip['destination_place_id']))return null;
    $row=vp3_phone_trip_guest_row_v1($pdo,$trip['trip_ref'],$now);
    $proof=$row&&hash_equals($d['token_hash'],$row['credential_hash'])&&function_exists('ai_master_key')
        ?vp3_phone_trip_guest_proof_v1($row,ai_master_key(false)):null;
    $ready=vp3_trip_pickup_ready_v1($pdo);
    $latest=$ready?vp3_phone_sql_v1($pdo,'SELECT choice,created_epoch,conversation_id,message_id FROM vp3_trip_pickup_replies_v1
        WHERE trip_ref=? AND owner_user_id=? AND device_id=? ORDER BY message_id DESC LIMIT 1',
        [$trip['trip_ref'],(int)$d['owner_user_id'],$d['id']])->fetch(PDO::FETCH_ASSOC):null;
    return ['replies_ready'=>$ready,'trip_ref'=>$trip['trip_ref'],
        'last_reply'=>$latest?['label'=>VP3_TRIP_PICKUP_LABELS_V1[$latest['choice']],'epoch'=>(int)$latest['created_epoch'],'conversation_id'=>(int)$latest['conversation_id'],'message_id'=>(int)$latest['message_id']]:null,
        'link'=>$proof===null?null:['mode'=>$row['mode'],'expires_epoch'=>(int)$row['expires_epoch'],
        'link_ref'=>$row['link_ref'],'allow_replies'=>$ready&&vp3_trip_pickup_chat_id_v1($pdo,$row['link_ref'])>0,
        'href'=>url('/phone-trip-guest.php').'#'.$row['link_ref'].'.'.$proof]];
}

function vp3_phone_trip_guest_owner_v1(PDO $pdo,int $owner,array $input):array
{
    if($owner<1||function_exists('vp3_participant_scope_v1')&&vp3_participant_scope_v1()!==null)
        throw new RuntimeException('Account owner access required.',403);
    $id=$input['device_id']??null;$ref=$input['trip_ref']??null;$request=$input['request_id']??null;$mode=$input['mode']??null;
    $allow=$input['allow_replies']??false;
    unset($input['allow_replies']);
    if(!is_bool($allow)||($mode===null&&$allow)||count($input)!==4||!array_key_exists('mode',$input)||!in_array($mode,[null,'eta','map'],true)||!vp3_phone_trip_controls_ref_v1($id)
        ||!vp3_phone_trip_controls_ref_v1($ref)||!is_string($request)||!preg_match('/^[A-Za-z0-9_.:-]{12,100}$/D',$request))
        throw new RuntimeException('Choose a trip and its sharing detail.',422);
    if(!vp3_phone_trip_guest_ready_v1($pdo))throw new RuntimeException('Run Database Upgrade to share a trip link.',503);
    $hash=hash('sha256',$request);$signature=hash('sha256',json_encode($allow?['guest',$id,$ref,$mode,true]:['guest',$id,$ref,$mode],JSON_THROW_ON_ERROR));
    return vp3_phone_transaction_v1($pdo,static function()use($pdo,$owner,$id,$ref,$mode,$hash,$signature,$allow):array{
        vp3_phone_account_v1($pdo,$owner,true);
        $d=vp3_phone_row_v1($pdo,$owner,$id);$now=time();
        [,$point]=vp3_phone_trip_controls_active_v1($pdo,$d,$ref,$now);
        if(!vp3_phone_trip_control_receipt_v1($pdo,$owner,$hash,$signature)){
            if($mode!==null){
                if(!vp3_phone_trip_guest_owner_view_v1($pdo,$d,$now))throw new RuntimeException('Share a route and ETA before creating a trip link.',409);
                if(!function_exists('ai_master_key')||ai_master_key(true)===null)throw new RuntimeException('The private trip link key is unavailable.',503);
            }
            vp3_phone_trip_guest_clear_v1($pdo,$ref);
            if($mode!==null){
                $expires=min((int)$d['expires_at'],$now+8*3600,(int)$point['ends_epoch']?:PHP_INT_MAX);
                $link=bin2hex(random_bytes(16));
                vp3_phone_sql_v1($pdo,'INSERT INTO vp3_phone_trip_guests_v1(trip_ref,link_ref,owner_user_id,device_id,credential_hash,mode,expires_epoch) VALUES(?,?,?,?,?,?,?)',
                    [$ref,$link,$owner,$id,$d['token_hash'],$mode,$expires]);
                if($allow)vp3_trip_pickup_configure_v1($pdo,$owner,$link,true);
            }
            vp3_phone_trip_control_record_v1($pdo,$d,$hash,$signature,$now);
        }
        return ['trip_guest'=>vp3_phone_trip_guest_owner_view_v1($pdo,$d,$now)];
    });
}

function vp3_phone_trip_guest_toggle_v1(PDO $pdo,int $owner,array $input):array
{
    if($owner<1||function_exists('vp3_participant_scope_v1')&&vp3_participant_scope_v1()!==null)throw new RuntimeException('Account owner access required.',403);
    unset($input['request_id']);
    if(count($input)!==4||!is_bool($input['allow_replies']??null))throw new RuntimeException('Choose the current link.',422);
    foreach(['device_id','trip_ref','link_ref'] as $key)if(!vp3_phone_trip_controls_ref_v1($input[$key]??null))throw new RuntimeException('Choose the current link.',422);
    return vp3_phone_transaction_v1($pdo,static function()use($pdo,$owner,$input):array{
        vp3_phone_account_v1($pdo,$owner,true);
        $d=vp3_phone_row_v1($pdo,$owner,$input['device_id']);
        $view=vp3_phone_trip_guest_owner_view_v1($pdo,$d,time());
        if(($view['trip_ref']??null)!==$input['trip_ref']||($view['link']['link_ref']??null)!==$input['link_ref'])throw new RuntimeException('Trip link changed.',409);
        vp3_trip_pickup_configure_v1($pdo,$owner,$input['link_ref'],$input['allow_replies']);
        return ['trip_guest'=>vp3_phone_trip_guest_owner_view_v1($pdo,$d,time())];
    });
}

/** Guests can read a narrow projection. Their requests never claim a provider refresh. */
function vp3_phone_trip_guest_read_v1(PDO $pdo,mixed $capability,int $now,?array $reply=null):?array
{
    if(!is_string($capability)||!preg_match('/^([a-f0-9]{32})\.([a-f0-9]{64})$/D',$capability,$match)
        ||!vp3_phone_trip_guest_ready_v1($pdo))return null;
    $q=vp3_phone_sql_v1($pdo,'SELECT * FROM vp3_phone_trip_guests_v1 WHERE link_ref=? AND expires_epoch>?',[$match[1],$now]);
    $row=$q->fetch(PDO::FETCH_ASSOC);$q->closeCursor();
    if(!$row||!function_exists('ai_master_key'))return null;
    $proof=vp3_phone_trip_guest_proof_v1($row,ai_master_key(false));
    if($proof===null||!hash_equals($proof,$match[2]))return null;
    return vp3_phone_transaction_v1($pdo,static function()use($pdo,$row,$now,$reply):array{
        $owner=(int)$row['owner_user_id'];$ref=$row['trip_ref'];
        if(vp3_phone_authorized_owner_v1($pdo,$owner,true)===null)return [];
        if($reply!==null)$now=time();
        $current=vp3_phone_trip_guest_row_v1($pdo,$ref,$now);
        if(($current['link_ref']??null)!==$row['link_ref'])return [];
        try{$d=vp3_phone_row_v1($pdo,$owner,$row['device_id']);[$trip,$point,$controls]=vp3_phone_trip_controls_active_v1($pdo,$d,$ref,$now);}
        catch(RuntimeException $e){if(in_array($e->getCode(),[403,404,409,503],true))return [];throw $e;}
        if(!hash_equals($d['token_hash'],$row['credential_hash']))return [];
        $base=vp3_phone_trip_route_base_v1();$route=vp3_phone_trip_route_row_v1($pdo,$ref);
        $place=vp3_phone_trip_target_v1($pdo,$d,$trip,$controls);
        if(!$base||!vp3_phone_trip_route_enabled_v1($route)||!hash_equals($route['provider_hash'],hash('sha256',$base))
            ||!isset($place['latitude'])||!empty($place['pickup']))return [];
        $cid=vp3_trip_pickup_ready_v1($pdo)?vp3_trip_pickup_chat_id_v1($pdo,$row['link_ref']):0;
        $last=$cid?vp3_trip_pickup_latest_v1($pdo,$row['link_ref']):null;
        if($reply!==null){
            vp3_location_pickup_reply_v1($pdo,$row,$cid,$reply,$last,$now);
            return ['sent'=>true];
        }
        $live=vp3_phone_drive_point_current_v1($point,$d,$now);
        $estimate=$live?vp3_phone_trip_route_estimate_view_v1($d,$point,$place,$route,$base,$now):[];
        $view=['allow_replies'=>$cid>0,'reply_revision'=>(int)($last['revision']??0),'mode'=>$row['mode'],'state'=>$live?'live':'waiting','expires_epoch'=>(int)$row['expires_epoch'],'server_epoch'=>$now,
            'last_fix_epoch'=>(int)$point['fix_at'],'fresh_until'=>min((int)$point['fix_at'],(int)$point['updated_epoch'])+VP3_PHONE_OWNER_LOCATION_FRESH_V1+1,
            'arrival_epoch'=>$estimate['arrival_epoch']??null,'valid_until'=>$estimate['valid_until']??null];
        if($live&&$row['mode']==='map'){
            $view['point']=[(float)$point['latitude'],(float)$point['longitude']];
            if(!empty($estimate['path']))$view['path']=$estimate['path'];
        }
        return $view;
    })?:null;
}
