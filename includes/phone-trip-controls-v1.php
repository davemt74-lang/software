<?php
declare(strict_types=1);

const VP3_PHONE_TRIP_AUTO_END_V1=[0,2,5,10];

function vp3_phone_trip_controls_install_v1(PDO $pdo,string $options):void
{
    $pdo->exec("CREATE TABLE IF NOT EXISTS vp3_phone_trip_controls_v1 (
        trip_ref CHAR(32) NOT NULL PRIMARY KEY, destination_revision BIGINT NOT NULL DEFAULT 0,
        changed_ref CHAR(32) NULL, changed_epoch BIGINT NOT NULL DEFAULT 0, changed_expires BIGINT NOT NULL DEFAULT 0,
        pickup_active SMALLINT NOT NULL DEFAULT 0, auto_end_minutes SMALLINT NOT NULL DEFAULT 0, auto_end_epoch BIGINT NOT NULL DEFAULT 0,
        FOREIGN KEY(trip_ref) REFERENCES vp3_phone_owner_trips_v1(trip_ref) ON DELETE CASCADE
    )".$options);
    $pdo->exec("CREATE TABLE IF NOT EXISTS vp3_phone_trip_pickups_v1 (
        trip_ref CHAR(32) NOT NULL, state VARCHAR(12) NOT NULL, pickup_ref CHAR(32) NOT NULL,
        latitude DOUBLE NOT NULL, longitude DOUBLE NOT NULL, accuracy DOUBLE NOT NULL,
        created_epoch BIGINT NOT NULL, expires_epoch BIGINT NOT NULL,
        PRIMARY KEY(trip_ref,state), FOREIGN KEY(trip_ref) REFERENCES vp3_phone_owner_trips_v1(trip_ref) ON DELETE CASCADE
    )".$options);
}

function vp3_phone_trip_shortcuts_install_v1(PDO $pdo,string $options):void
{
    $pdo->exec("CREATE TABLE IF NOT EXISTS vp3_phone_trip_shortcuts_v1 (
        owner_user_id INT UNSIGNED NOT NULL, device_id CHAR(32) NOT NULL, place_id CHAR(32) NOT NULL,
        duration_minutes SMALLINT NOT NULL, shortcut_ref CHAR(32) NOT NULL, created_epoch BIGINT NOT NULL,
        PRIMARY KEY(owner_user_id,shortcut_ref), UNIQUE(owner_user_id,device_id,place_id,duration_minutes),
        FOREIGN KEY(owner_user_id,device_id) REFERENCES vp3_phone_devices_v1(owner_user_id,id) ON DELETE CASCADE,
        FOREIGN KEY(owner_user_id,place_id) REFERENCES vp3_phone_places_v1(owner_user_id,id) ON DELETE CASCADE
    )".$options);
}

function vp3_phone_trip_controls_ready_v1(PDO $pdo):bool
{
    return schema_metadata_table_exists($pdo,'vp3_phone_trip_controls_v1')&&schema_metadata_table_exists($pdo,'vp3_phone_trip_pickups_v1')
        &&schema_metadata_column_exists($pdo,'vp3_phone_owner_trips_v1','destination_place_id');
}

function vp3_phone_trip_controls_row_v1(PDO $pdo,string $ref):array
{
    if(!schema_metadata_table_exists($pdo,'vp3_phone_trip_controls_v1'))return [];
    $q=vp3_phone_sql_v1($pdo,'SELECT * FROM vp3_phone_trip_controls_v1 WHERE trip_ref=?',[$ref]);
    $row=$q->fetch(PDO::FETCH_ASSOC);$q->closeCursor();return $row?:[];
}

function vp3_phone_trip_pickup_row_v1(PDO $pdo,string $tripRef,string $state):?array
{
    if(!schema_metadata_table_exists($pdo,'vp3_phone_trip_pickups_v1'))return null;
    $q=vp3_phone_sql_v1($pdo,'SELECT * FROM vp3_phone_trip_pickups_v1 WHERE trip_ref=? AND state=?',[$tripRef,$state]);
    $row=$q->fetch(PDO::FETCH_ASSOC);$q->closeCursor();return $row?:null;
}

function vp3_phone_trip_pickup_location_v1(array $pin):array
{
    return ['name'=>'Pickup pin','latitude'=>(float)$pin['latitude'],'longitude'=>(float)$pin['longitude'],'accuracy'=>(float)$pin['accuracy']];
}

/** Returns a target, an unavailable fixed target, or null for receiver-relative trips. */
function vp3_phone_trip_target_v1(PDO $pdo,array $d,array $trip,array $controls):?array
{
    if(!empty($controls['pickup_active'])){
        if($trip['state']==='ended')return ['name'=>'Pickup pin'];
        $pin=vp3_phone_trip_pickup_row_v1($pdo,$trip['trip_ref'],'accepted');
        return $pin?vp3_phone_trip_pickup_location_v1($pin)+['pickup'=>true]:['unavailable'=>true];
    }
    $place=$trip['destination_place_id']??null;
    return $place!==null?(vp3_phone_trip_destination_v1($pdo,(int)$d['owner_user_id'],$place)??['unavailable'=>true]):null;
}

function vp3_phone_trip_plan_view_v1(PDO $pdo,array $trip,array $controls,int $now):array
{
    $view=['destination_revision'=>(int)($controls['destination_revision']??0),'destination_changed_epoch'=>(int)($controls['changed_epoch']??0),
        'auto_end_minutes'=>(int)($controls['auto_end_minutes']??0),'auto_end_epoch'=>(int)($controls['auto_end_epoch']??0)];
    if(in_array($trip['state'],['on_my_way','nearby'],true)){
        $pin=vp3_phone_trip_pickup_row_v1($pdo,$trip['trip_ref'],'pending');
        if($pin&&(int)$pin['expires_epoch']>$now){
            $view['pickup']=vp3_phone_trip_pickup_location_v1($pin)+[
                'pickup_ref'=>$pin['pickup_ref'],'expires_epoch'=>(int)$pin['expires_epoch'],'created_epoch'=>(int)$pin['created_epoch']];
        }elseif($pin){
            vp3_phone_sql_v1($pdo,"DELETE FROM vp3_phone_trip_pickups_v1 WHERE trip_ref=? AND state='pending' AND pickup_ref=? AND expires_epoch<=?",
                [$trip['trip_ref'],$pin['pickup_ref'],$now]);
        }
    }
    return $view;
}

function vp3_phone_trip_controls_ref_v1(mixed $ref):bool
{return is_string($ref)&&preg_match('/^[a-f0-9]{32}$/D',$ref)===1;}

function vp3_phone_trip_controls_active_v1(PDO $pdo,array $d,string $ref,int $now):array
{
    if(!vp3_phone_trip_controls_ready_v1($pdo)||!vp3_phone_owner_trip_ready_v1($pdo)||!vp3_phone_owner_location_ready_v1($pdo))
        throw new RuntimeException('Run Database Upgrade to enable trip destination controls.',503);
    $trip=vp3_phone_owner_trip_row_v1($pdo,$d);
    $share=vp3_phone_owner_location_row_v1($pdo,$d);
    if($d['device_status']!=='approved'||(int)$d['expires_at']<=$now||!$trip||$trip['trip_ref']!==$ref||!in_array($trip['state'],['on_my_way','nearby'],true)
        ||!hash_equals($d['token_hash'],$trip['credential_hash'])||!vp3_phone_owner_trip_current_share_v1($share,$d,$now,true)||$share['share_ref']!==$trip['share_ref'])
        throw new RuntimeException('This trip ended or changed.',409);
    return [$trip,$share,vp3_phone_trip_controls_row_v1($pdo,$ref)];
}

/** Match an exact retry before checking a revision that the original write may have advanced. */
function vp3_phone_trip_control_receipt_v1(PDO $pdo,int $owner,string $hash,string $signature):bool
{
    $q=vp3_phone_sql_v1($pdo,'SELECT signature FROM vp3_phone_requests_v1 WHERE owner_user_id=? AND request_hash=?',[$owner,$hash]);
    $saved=$q->fetchColumn();$q->closeCursor();
    if($saved!==false&&!hash_equals($saved,$signature))throw new RuntimeException('This request has already been used.',409);
    return $saved!==false;
}

function vp3_phone_trip_control_record_v1(PDO $pdo,array $d,string $hash,string $signature,int $now):void
{
    vp3_phone_sql_v1($pdo,'INSERT INTO vp3_phone_requests_v1(owner_user_id,request_hash,signature,device_id,expires_at,created_at) VALUES(?,?,?,?,?,?)',
        [(int)$d['owner_user_id'],$hash,$signature,$d['id'],$now+86400,$now]);
}

function vp3_phone_trip_destination_owner_v1(PDO $pdo,int $owner,string $action,array $input):array
{
    if($owner<1||function_exists('vp3_participant_scope_v1')&&vp3_participant_scope_v1()!==null)throw new RuntimeException('Account owner access required.',403);
    $device=$input['device_id']??null;$ref=$input['trip_ref']??null;$place=$input['destination_place_id']??null;
    $pickup=$input['pickup_ref']??null;$revision=$input['destination_revision']??null;$request=$input['request_id']??null;
    $dismiss=$action==='owner_trip_dismiss_pickup';
    if(count($input)!==5||!vp3_phone_trip_controls_ref_v1($device)||!vp3_phone_trip_controls_ref_v1($ref)
        ||!is_int($revision)||$revision<0||!is_string($request)||!preg_match('/^[A-Za-z0-9_.:-]{12,100}$/D',$request)
        ||!($place===null&&vp3_phone_trip_controls_ref_v1($pickup)||!$dismiss&&$pickup===null&&vp3_phone_trip_controls_ref_v1($place)))
        throw new RuntimeException('Choose a destination for this trip.',422);
    $hash=hash('sha256',$request);
    $signature=hash('sha256',json_encode([$action,$device,$ref,$revision,$place,$pickup],JSON_THROW_ON_ERROR));
    return vp3_phone_transaction_v1($pdo,static function()use($pdo,$owner,$device,$ref,$place,$pickup,$revision,$dismiss,$hash,$signature):array{
        vp3_phone_account_v1($pdo,$owner,true);
        $d=vp3_phone_row_v1($pdo,$owner,$device);$now=time();
        [$trip,$share,$controls]=vp3_phone_trip_controls_active_v1($pdo,$d,$ref,$now);
        if(vp3_phone_trip_control_receipt_v1($pdo,$owner,$hash,$signature))return ['owner_location'=>vp3_phone_owner_location_view_v1($pdo,$d,$now),'duplicate'=>true];
        if((int)($controls['destination_revision']??0)!==$revision)throw new RuntimeException('The destination changed. Review the current trip.',409);
        if($pickup!==null){
            $pin=vp3_phone_trip_pickup_row_v1($pdo,$ref,'pending');
            if(!$pin||$pin['pickup_ref']!==$pickup||(int)$pin['expires_epoch']<=$now)throw new RuntimeException('This pickup pin expired or changed.',409);
        }else{
            $destination=vp3_phone_trip_destination_v1($pdo,$owner,$place);
            if(!$destination||$destination['accuracy']>50)throw new RuntimeException('Choose an available, accurate saved destination.',422);
        }
        $notice=null;
        if($dismiss){
            vp3_phone_sql_v1($pdo,"DELETE FROM vp3_phone_trip_pickups_v1 WHERE trip_ref=? AND state='pending'",[$ref]);
        }elseif($pickup!==null||($trip['destination_place_id']??null)!==$place||!empty($controls['pickup_active'])){
            if(!$controls)vp3_phone_sql_v1($pdo,'INSERT INTO vp3_phone_trip_controls_v1(trip_ref) VALUES(?)',[$ref]);
            vp3_phone_sql_v1($pdo,"DELETE FROM vp3_phone_trip_pickups_v1 WHERE trip_ref=? AND state='accepted'",[$ref]);
            if($pickup!==null)vp3_phone_sql_v1($pdo,"UPDATE vp3_phone_trip_pickups_v1 SET state='accepted' WHERE trip_ref=? AND pickup_ref=?",[$ref,$pickup]);
            vp3_phone_sql_v1($pdo,"DELETE FROM vp3_phone_trip_pickups_v1 WHERE trip_ref=? AND state='pending'",[$ref]);
            $eventRef=bin2hex(random_bytes(16));$expires=min($now+600,(int)$share['ends_epoch']?:PHP_INT_MAX);
            vp3_phone_sql_v1($pdo,'UPDATE vp3_phone_trip_controls_v1 SET destination_revision=?,changed_ref=?,changed_epoch=?,changed_expires=?,pickup_active=? WHERE trip_ref=?',
                [$revision+1,$eventRef,$now,$expires,$pickup!==null?1:0,$ref]);
            vp3_phone_sql_v1($pdo,"UPDATE vp3_phone_owner_trips_v1 SET destination_place_id=?,state='on_my_way',updated_epoch=?,revision=revision+1 WHERE trip_ref=?",[$place,$now,$ref]);
            vp3_phone_sql_v1($pdo,"DELETE FROM vp3_phone_owner_trip_events_v1 WHERE trip_ref=? AND state='nearby'",[$ref]);
            vp3_phone_owner_arrival_clear_v1($pdo,$d,true,$trip['share_ref']);
            vp3_phone_trip_route_clear_v1($pdo,$ref,true);
            vp3_phone_trip_guest_clear_v1($pdo,$ref);
            vp3_phone_trip_stop_clear_v1($pdo,$ref);
            vp3_phone_drive_clear_v1($pdo,$ref);
            if(schema_metadata_table_exists($pdo,'agent_trip_list_offers_v1')){
                require_once __DIR__.'/trip-list-suggestions-v1.php';
                vp3_trip_list_destination_v1($pdo,$d,array_replace($trip,['destination_place_id'=>$place]),$now);
            }
            $notice=vp3_phone_push_event_enqueue_v1($pdo,$d,['type'=>'owner_trip_dest','id'=>$eventRef,'revision'=>$revision+1,'expires_epoch'=>$expires],$now);
        }
        vp3_phone_trip_control_record_v1($pdo,$d,$hash,$signature,$now);
        return ['owner_location'=>vp3_phone_owner_location_view_v1($pdo,$d,$now),'duplicate'=>false,'notification'=>$notice];
    });
}

function vp3_phone_trip_pickup_holder_v1(PDO $pdo,array $d,string $action,array $input,int $now):array
{
    $ref=$input['trip_ref']??null;$pickup=$input['pickup_ref']??null;
    $withdraw=$action==='trip_pickup_withdraw';
    if(!vp3_phone_trip_controls_ref_v1($ref)||!vp3_phone_trip_controls_ref_v1($pickup)||count($input)!==($withdraw?2:6))
        throw new RuntimeException('Choose a pickup pin for the current trip.',422);
    $point=[];
    if(!$withdraw){
        if(!is_int($input['destination_revision']??null)||$input['destination_revision']<0)throw new RuntimeException('Choose the current destination.',422);
        foreach(['latitude'=>[-90,90],'longitude'=>[-180,180],'accuracy'=>[0,50]] as $key=>$range)$point[$key]=vp3_phone_number_v1($input[$key]??null,...$range);
    }
    [,,$controls]=vp3_phone_trip_controls_active_v1($pdo,$d,$ref,$now);
    $hash=hash('sha256','trip-pickup/'.$ref.'/'.$d['token_hash'].'/'.$pickup);
    $signature=hash('sha256',json_encode([$point,$input['destination_revision']??null],JSON_THROW_ON_ERROR));
    if($withdraw){
        vp3_phone_sql_v1($pdo,"DELETE FROM vp3_phone_trip_pickups_v1 WHERE trip_ref=? AND state='pending' AND pickup_ref=?",[$ref,$pickup]);
    }elseif(!vp3_phone_trip_control_receipt_v1($pdo,(int)$d['owner_user_id'],$hash,$signature)){
        if((int)($controls['destination_revision']??0)!==$input['destination_revision'])throw new RuntimeException('The destination changed. Review the current trip.',409);
        vp3_phone_sql_v1($pdo,"DELETE FROM vp3_phone_trip_pickups_v1 WHERE trip_ref=? AND state='pending'",[$ref]);
        vp3_phone_sql_v1($pdo,"INSERT INTO vp3_phone_trip_pickups_v1(trip_ref,state,pickup_ref,latitude,longitude,accuracy,created_epoch,expires_epoch) VALUES(?,'pending',?,?,?,?,?,?)",
            [$ref,$pickup,$point['latitude'],$point['longitude'],$point['accuracy'],$now,$now+300]);
        vp3_phone_trip_control_record_v1($pdo,$d,$hash,$signature,$now);
    }
    $view=vp3_phone_owner_location_view_v1($pdo,$d,$now);
    return ['owner_location'=>$view];
}

function vp3_phone_trip_destination_source_v1(PDO $pdo,array $d,array $source,int $now):bool
{
    if(!vp3_phone_trip_controls_ready_v1($pdo)||!vp3_phone_owner_trip_ready_v1($pdo)||!vp3_phone_owner_location_ready_v1($pdo))return false;
    $trip=vp3_phone_owner_trip_row_v1($pdo,$d);
    if(!$trip||!in_array($trip['state'],['on_my_way','nearby'],true)||!hash_equals($d['token_hash'],$trip['credential_hash']))return false;
    $controls=vp3_phone_trip_controls_row_v1($pdo,$trip['trip_ref']);
    if(!$controls||$controls['changed_ref']!==($source['id']??null)||(int)$controls['destination_revision']!==($source['revision']??null)
        ||(int)$controls['changed_expires']!==($source['expires_epoch']??null)||(int)$controls['changed_expires']<=$now)return false;
    $share=vp3_phone_owner_location_row_v1($pdo,$d);
    return vp3_phone_owner_trip_current_share_v1($share,$d,$now,true)&&$trip['share_ref']===$share['share_ref']
        &&isset(vp3_phone_trip_target_v1($pdo,$d,$trip,$controls)['latitude']);
}

function vp3_phone_trip_schedule_auto_end_v1(PDO $pdo,array $d,array $trip,int $now):void
{
    $controls=vp3_phone_trip_controls_row_v1($pdo,$trip['trip_ref']);
    $minutes=(int)($controls['auto_end_minutes']??0);
    if($minutes===0)return;
    $share=vp3_phone_owner_location_row_v1($pdo,$d);
    if(!$share||$trip['share_ref']!==$share['share_ref'])return;
    $end=$now+$minutes*60;
    if((int)$share['ends_epoch']>0&&(int)$share['ends_epoch']<=$end)return;
    vp3_phone_sql_v1($pdo,'UPDATE vp3_phone_trip_controls_v1 SET auto_end_epoch=? WHERE trip_ref=?',[$end,$trip['trip_ref']]);
    vp3_phone_sql_v1($pdo,'UPDATE vp3_phone_owner_locations_v1 SET ends_epoch=?,expires_epoch=CASE WHEN expires_epoch>? THEN ? ELSE expires_epoch END WHERE owner_user_id=? AND device_id=? AND share_ref=?',
        [$end,$end,$end,(int)$d['owner_user_id'],$d['id'],$trip['share_ref']]);
}

function vp3_phone_trip_lease_reason_v1(PDO $pdo,array $d,array $share,int $now,string $fallback):string
{
    if((int)$share['ends_epoch']===0||(int)$share['ends_epoch']>$now)return $fallback;
    if(vp3_phone_owner_trip_ready_v1($pdo)){
        $trip=vp3_phone_owner_trip_row_v1($pdo,$d);
        if($trip&&$trip['share_ref']===$share['share_ref']&&(int)(vp3_phone_trip_controls_row_v1($pdo,$trip['trip_ref'])['auto_end_epoch']??0)===(int)$share['ends_epoch'])
            return 'arrival_auto_end';
    }
    return 'duration_ended';
}

function vp3_phone_trip_shortcuts_v1(PDO $pdo,int $owner):array
{
    if(!schema_metadata_table_exists($pdo,'vp3_phone_trip_shortcuts_v1'))return [];
    $q=vp3_phone_sql_v1($pdo,"SELECT s.shortcut_ref,s.device_id,s.place_id,s.duration_minutes,p.name FROM vp3_phone_trip_shortcuts_v1 s
        JOIN vp3_phone_places_v1 p ON p.owner_user_id=s.owner_user_id AND p.id=s.place_id
        JOIN vp3_phone_devices_v1 d ON d.owner_user_id=s.owner_user_id AND d.id=s.device_id
        WHERE s.owner_user_id=? AND d.device_status='approved' AND d.expires_at>? AND p.accuracy<=50 ORDER BY s.created_epoch DESC,s.shortcut_ref",[$owner,time()]);
    return array_map(static function(array $s):array{$s['duration_minutes']=(int)$s['duration_minutes'];return $s;},$q->fetchAll(PDO::FETCH_ASSOC));
}

function vp3_phone_trip_shortcut_validate_v1(PDO $pdo,array $d,string $ref,string $place,int $duration):void
{
    if(!schema_metadata_table_exists($pdo,'vp3_phone_trip_shortcuts_v1'))throw new RuntimeException('Run Database Upgrade to use trip shortcuts.',503);
    $q=vp3_phone_sql_v1($pdo,'SELECT 1 FROM vp3_phone_trip_shortcuts_v1 WHERE owner_user_id=? AND device_id=? AND shortcut_ref=? AND place_id=? AND duration_minutes=?',
        [(int)$d['owner_user_id'],$d['id'],$ref,$place,$duration]);
    $exists=$q->fetchColumn();$q->closeCursor();
    if(!$exists)throw new RuntimeException('The trip shortcut changed or was removed.',409);
}

function vp3_phone_trip_shortcut_owner_v1(PDO $pdo,int $owner,string $action,array $input):array
{
    if($owner<1||function_exists('vp3_participant_scope_v1')&&vp3_participant_scope_v1()!==null)throw new RuntimeException('Account owner access required.',403);
    if(!schema_metadata_table_exists($pdo,'vp3_phone_trip_shortcuts_v1'))throw new RuntimeException('Run Database Upgrade to use trip shortcuts.',503);
    $remove=$action==='owner_trip_remove_shortcut';
    $ref=$input['shortcut_ref']??null;$device=$input['device_id']??null;$place=$input['destination_place_id']??null;$duration=$input['duration_minutes']??null;
    unset($input['request_id']);
    if($remove?(count($input)!==1||!vp3_phone_trip_controls_ref_v1($ref)):(count($input)!==3||!vp3_phone_trip_controls_ref_v1($device)||!vp3_phone_trip_controls_ref_v1($place)||!in_array($duration,[0,15,30,60],true)))
        throw new RuntimeException('Choose a phone, saved destination and sharing duration.',422);
    return vp3_phone_transaction_v1($pdo,static function()use($pdo,$owner,$remove,$ref,$device,$place,$duration):array{
        vp3_phone_account_v1($pdo,$owner,true);
        if($remove){
            vp3_phone_sql_v1($pdo,'DELETE FROM vp3_phone_trip_shortcuts_v1 WHERE owner_user_id=? AND shortcut_ref=?',[$owner,$ref]);
        }else{
            $d=vp3_phone_row_v1($pdo,$owner,$device);$now=time();
            if($d['device_status']!=='approved'||(int)$d['expires_at']<=$now)throw new RuntimeException('This phone is unavailable.',403);
            $target=vp3_phone_trip_destination_v1($pdo,$owner,$place);
            if(!$target||$target['accuracy']>50)throw new RuntimeException('Choose an available saved destination.',422);
            $ref=substr(hash('sha256',"trip-shortcut-v1/$owner/$device/$place/$duration"),0,32);
            $query=vp3_phone_sql_v1($pdo,'SELECT 1 FROM vp3_phone_trip_shortcuts_v1 WHERE owner_user_id=? AND shortcut_ref=?',[$owner,$ref]);
            $exists=$query->fetchColumn();$query->closeCursor();
            if(!$exists)vp3_phone_sql_v1($pdo,'INSERT INTO vp3_phone_trip_shortcuts_v1(owner_user_id,device_id,place_id,duration_minutes,shortcut_ref,created_epoch) VALUES(?,?,?,?,?,?)',
                [$owner,$device,$place,$duration,$ref,$now]);
        }
        return ['trip_shortcuts'=>vp3_phone_trip_shortcuts_v1($pdo,$owner)];
    });
}
