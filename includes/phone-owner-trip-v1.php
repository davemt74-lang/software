<?php
declare(strict_types=1);
require_once __DIR__.'/phone-trip-route-v1.php';
require_once __DIR__.'/phone-trip-stop-v1.php';
require_once __DIR__.'/phone-trip-controls-v1.php';
require_once __DIR__.'/phone-trip-meetup-v1.php';
require_once __DIR__.'/phone-trip-history-v1.php';
require_once __DIR__.'/phone-trip-stop-history-v1.php';
require_once __DIR__.'/phone-trip-guest-v1.php';
require_once __DIR__.'/phone-drive-discovery-v1.php';
require_once __DIR__.'/phone-location-memory-v1.php';

/** Trip receipts contain status and identity only. GPS remains in the existing share. */
function vp3_phone_owner_trip_install_v1(PDO $pdo,string $options):void
{
    if(vp3_phone_transaction_active_v1($pdo))throw new LogicException('Install trips outside transactions.');
    $pdo->exec("CREATE TABLE IF NOT EXISTS vp3_phone_owner_trips_v1 (
        owner_user_id INT UNSIGNED NOT NULL,device_id CHAR(32) NOT NULL,trip_ref CHAR(32) NOT NULL,
        share_ref CHAR(32) NOT NULL,credential_hash CHAR(64) NOT NULL,state VARCHAR(12) NOT NULL,
        revision BIGINT NOT NULL,started_epoch BIGINT NOT NULL,updated_epoch BIGINT NOT NULL,
        ended_epoch BIGINT NOT NULL DEFAULT 0,ended_reason VARCHAR(24) NOT NULL DEFAULT '',
        destination_place_id CHAR(32) NULL,
        PRIMARY KEY(owner_user_id,device_id),UNIQUE(trip_ref),
        FOREIGN KEY(owner_user_id,device_id) REFERENCES vp3_phone_devices_v1(owner_user_id,id) ON DELETE CASCADE
    )".$options);
    if (!schema_metadata_column_exists($pdo,'vp3_phone_owner_trips_v1','destination_place_id')) {
        try {
            $pdo->exec('ALTER TABLE vp3_phone_owner_trips_v1 ADD COLUMN destination_place_id CHAR(32) NULL');
        } catch (PDOException $error) {
            if (!schema_metadata_column_exists($pdo,'vp3_phone_owner_trips_v1','destination_place_id')) throw $error;
        }
    }
    $pdo->exec("CREATE TABLE IF NOT EXISTS vp3_phone_owner_trip_events_v1 (
        event_ref CHAR(32) NOT NULL PRIMARY KEY,owner_user_id INT UNSIGNED NOT NULL,device_id CHAR(32) NOT NULL,
        trip_ref CHAR(32) NOT NULL,share_ref CHAR(32) NOT NULL,credential_hash CHAR(64) NOT NULL,
        state VARCHAR(12) NOT NULL,revision BIGINT NOT NULL,generation BIGINT NOT NULL,
        arrival_ref CHAR(32) NULL,created_epoch BIGINT NOT NULL,expires_epoch BIGINT NOT NULL,
        UNIQUE(trip_ref,state),
        FOREIGN KEY(owner_user_id,device_id) REFERENCES vp3_phone_devices_v1(owner_user_id,id) ON DELETE CASCADE
    )".$options);
    vp3_phone_trip_route_install_v1($pdo,$options);
    vp3_phone_trip_stop_install_v1($pdo,$options);
    vp3_phone_trip_eta_alert_install_v1($pdo,$options);
    vp3_phone_trip_controls_install_v1($pdo,$options);
    vp3_phone_trip_meetup_install_v1($pdo,$options);
    vp3_phone_trip_history_install_v1($pdo,$options);
    vp3_phone_trip_stop_history_install_v1($pdo,$options);
    vp3_phone_trip_guest_install_v1($pdo,$options);
    vp3_phone_drive_install_v1($pdo,$options);
    vp3_location_memory_install_v1($pdo,$options);
}

function vp3_phone_owner_trip_ready_v1(PDO $pdo):bool
{
    try{
        $pdo->query('SELECT owner_user_id,device_id,trip_ref,share_ref,credential_hash,state,revision,started_epoch,updated_epoch,ended_epoch,ended_reason FROM vp3_phone_owner_trips_v1 WHERE 1=0');
        $pdo->query('SELECT event_ref,owner_user_id,device_id,trip_ref,share_ref,credential_hash,state,revision,generation,arrival_ref,created_epoch,expires_epoch FROM vp3_phone_owner_trip_events_v1 WHERE 1=0');return true;
    }catch(PDOException){return false;}
}

function vp3_phone_owner_trip_row_v1(PDO $pdo,array $d):?array
{
    $q=vp3_phone_sql_v1($pdo,'SELECT * FROM vp3_phone_owner_trips_v1 WHERE owner_user_id=? AND device_id=?',[(int)$d['owner_user_id'],$d['id']]);$r=$q->fetch(PDO::FETCH_ASSOC);$q->closeCursor();return $r?:null;
}

function vp3_phone_owner_trip_event_row_v1(PDO $pdo,array $d,string $ref):?array
{
    if(!vp3_phone_owner_trip_ready_v1($pdo))return null;
    $q=vp3_phone_sql_v1($pdo,'SELECT * FROM vp3_phone_owner_trip_events_v1 WHERE owner_user_id=? AND device_id=? AND event_ref=? AND credential_hash=?',[(int)$d['owner_user_id'],$d['id'],$ref,$d['token_hash']]);$r=$q->fetch(PDO::FETCH_ASSOC);$q->closeCursor();return $r?:null;
}

function vp3_phone_owner_trip_current_share_v1(?array $o,array $d,int $now,bool $allowPaused=false):bool
{
    return $o&&($o['state']==='active'||($allowPaused&&$o['state']==='paused'))
        &&hash_equals($d['token_hash'],$o['credential_hash'])&&(int)$o['expires_epoch']>$now
        &&((int)$o['ends_epoch']===0||(int)$o['ends_epoch']>$now);
}

function vp3_phone_trip_destination_v1(PDO $pdo,int $owner,string $placeId): ?array
{
    if (!vp3_phone_places_ready_v1($pdo)) return null;
    $row=vp3_phone_sql_v1($pdo,'SELECT name,latitude,longitude,accuracy FROM vp3_phone_places_v1 WHERE owner_user_id=? AND id=?',[$owner,$placeId]);
    $place=$row->fetch(PDO::FETCH_ASSOC);
    $row->closeCursor();
    return $place?['name'=>$place['name'],'latitude'=>(float)$place['latitude'],'longitude'=>(float)$place['longitude'],'accuracy'=>(float)$place['accuracy']]:null;
}

function vp3_phone_owner_trip_near_v1(PDO $pdo,array $d,array $o,array $trip,int $now):bool
{
    $target=vp3_phone_trip_target_v1($pdo,$d,$trip,vp3_phone_trip_controls_row_v1($pdo,$trip['trip_ref']));
    if($target!==null){
        return isset($target['latitude'])&&vp3_phone_owner_arrival_inputs_v1($d,$o,$now,$target)
            &&vp3_phone_owner_arrival_distance_v1($target['latitude'],$target['longitude'],(float)$o['latitude'],(float)$o['longitude'])+$target['accuracy']+(float)$o['accuracy']<=300;
    }
    return vp3_phone_owner_arrival_inputs_v1($d,$o,$now)
        &&vp3_phone_owner_arrival_distance_v1((float)$d['latitude'],(float)$d['longitude'],(float)$o['latitude'],(float)$o['longitude'])+(float)$d['accuracy']+(float)$o['accuracy']<=300;
}

/** The source and queue share the account/device transaction, including rollback. */
function vp3_phone_owner_trip_record_v1(PDO $pdo,array $d,array $t,int $now,?string $arrival=null):void
{
    if(!vp3_phone_transaction_active_v1($pdo))throw new LogicException('Trip status changes require the device transaction.');
    $ref=bin2hex(random_bytes(16));$expiry=$now+($t['state']==='nearby'?120:600);
    vp3_phone_sql_v1($pdo,'INSERT INTO vp3_phone_owner_trip_events_v1(event_ref,owner_user_id,device_id,trip_ref,share_ref,credential_hash,state,revision,generation,arrival_ref,created_epoch,expires_epoch) VALUES(?,?,?,?,?,?,?,?,?,?,?,?)',
        [$ref,(int)$d['owner_user_id'],$d['id'],$t['trip_ref'],$t['share_ref'],$d['token_hash'],$t['state'],(int)$t['revision'],(int)$d['generation'],$arrival,$now,$expiry]);
    vp3_phone_push_event_enqueue_v1($pdo,$d,['type'=>'owner_trip','id'=>$ref,'revision'=>(int)$t['revision'],'expires_epoch'=>$expiry],$now);
}

function vp3_phone_owner_trip_transition_v1(PDO $pdo,array $d,array $t,string $state,int $now,string $reason='',?string $arrival=null):bool
{
    if(!vp3_phone_transaction_active_v1($pdo))throw new LogicException('Trip status changes require the device transaction.');
    if($t['state']==='ended'||$t['state']===$state||!hash_equals($t['credential_hash'],$d['token_hash']))return false;
    $allowed=['on_my_way'=>['nearby','arrived','ended'],'nearby'=>['arrived','ended'],'arrived'=>['ended']];
    if(!in_array($state,$allowed[$t['state']]??[],true))return false;
    $t['revision']=(int)$t['revision']+1;$t['state']=$state;
    vp3_phone_sql_v1($pdo,'UPDATE vp3_phone_owner_trips_v1 SET state=?,revision=?,updated_epoch=?,ended_epoch=?,ended_reason=? WHERE owner_user_id=? AND device_id=? AND trip_ref=?',
        [$state,$t['revision'],$now,$state==='ended'?$now:0,$reason,(int)$d['owner_user_id'],$d['id'],$t['trip_ref']]);
    if(in_array($state,['arrived','ended'],true)){
        vp3_phone_trip_guest_clear_v1($pdo,$t['trip_ref']);
        vp3_phone_trip_route_clear_v1($pdo,$t['trip_ref']);
        vp3_phone_trip_stop_clear_v1($pdo,$t['trip_ref']);
        vp3_phone_drive_clear_v1($pdo,$t['trip_ref'],true);
    }
    if($state==='ended'&&schema_metadata_table_exists($pdo,'agent_trip_list_dwell_v1'))
        vp3_phone_sql_v1($pdo,'DELETE FROM agent_trip_list_dwell_v1 WHERE device_id=? AND trip_ref=?',[$d['id'],$t['trip_ref']]);
    if($state==='arrived')vp3_phone_trip_schedule_auto_end_v1($pdo,$d,$t,$now);
    if(in_array($state,['arrived','ended'],true)&&schema_metadata_table_exists($pdo,'vp3_phone_trip_pickups_v1')){
        vp3_phone_sql_v1($pdo,'DELETE FROM vp3_phone_trip_pickups_v1 WHERE trip_ref=?'.($state==='arrived'?" AND state='pending'":''),[$t['trip_ref']]);
    }
    vp3_phone_owner_trip_record_v1($pdo,$d,$t,$now,$arrival);
    if($state==='ended')vp3_phone_trip_history_record_v1($pdo,$d,array_replace($t,['ended_epoch'=>$now,'ended_reason'=>$reason]),$now);
    return true;
}

function vp3_phone_owner_trip_end_v1(PDO $pdo,array $d,string $share,int $now,string $reason):void
{
    if(!vp3_phone_owner_trip_ready_v1($pdo))return;
    $t=vp3_phone_owner_trip_row_v1($pdo,$d);
    if($t&&$t['share_ref']===$share)vp3_phone_owner_trip_transition_v1($pdo,$d,$t,'ended',$now,$reason);
}

function vp3_phone_owner_trip_start_v1(PDO $pdo,array $d,array $o,int $now,?string $destination=null,?string $routeBase=null,int $autoEnd=0,?array $pickup=null):void
{
    if(!vp3_phone_transaction_active_v1($pdo))throw new LogicException('Starting trips requires the device transaction.');
    $previous=vp3_phone_owner_trip_row_v1($pdo,$d);
    if($previous)vp3_phone_trip_history_record_v1($pdo,$d,$previous,$now);
    vp3_phone_sql_v1($pdo,'DELETE FROM vp3_phone_owner_trip_events_v1 WHERE owner_user_id=? AND device_id=? AND created_epoch<?',[(int)$d['owner_user_id'],$d['id'],$now-30*86400]);
    vp3_phone_sql_v1($pdo,'DELETE FROM vp3_phone_owner_trips_v1 WHERE owner_user_id=? AND device_id=?',[(int)$d['owner_user_id'],$d['id']]);
    $t=['trip_ref'=>bin2hex(random_bytes(16)),'share_ref'=>$o['share_ref'],'state'=>'on_my_way','revision'=>1];
    vp3_phone_sql_v1($pdo,"INSERT INTO vp3_phone_owner_trips_v1(owner_user_id,device_id,trip_ref,share_ref,credential_hash,state,revision,started_epoch,updated_epoch) VALUES(?,?,?,?,?,'on_my_way',1,?,?)",[(int)$d['owner_user_id'],$d['id'],$t['trip_ref'],$o['share_ref'],$d['token_hash'],$now,$now]);
    if ($destination!==null) {
        vp3_phone_sql_v1($pdo,'UPDATE vp3_phone_owner_trips_v1 SET destination_place_id=? WHERE owner_user_id=? AND device_id=?',[$destination,(int)$d['owner_user_id'],$d['id']]);
        if($routeBase!==null)vp3_phone_sql_v1($pdo,'INSERT INTO vp3_phone_trip_routes_v1(trip_ref,provider_hash) VALUES(?,?)',[$t['trip_ref'],hash('sha256',$routeBase)]);
    }
    if($autoEnd>0||$pickup)vp3_phone_sql_v1($pdo,'INSERT INTO vp3_phone_trip_controls_v1(trip_ref,auto_end_minutes,pickup_active) VALUES(?,?,?)',[$t['trip_ref'],$autoEnd,$pickup?1:0]);
    if($pickup)vp3_phone_sql_v1($pdo,"INSERT INTO vp3_phone_trip_pickups_v1(trip_ref,state,pickup_ref,latitude,longitude,accuracy,created_epoch,expires_epoch) VALUES(?,'accepted',?,?,?,?,?,?)",
        [$t['trip_ref'],$pickup['pickup_ref'],$pickup['latitude'],$pickup['longitude'],$pickup['accuracy'],$pickup['created_epoch'],$pickup['expires_epoch']]);
    vp3_phone_pickup_request_clear_v1($pdo,$d);
    vp3_phone_owner_trip_record_v1($pdo,$d,$t,$now);
}

/** Only accepted owner readings advance proximity; ordinary polls never do. */
function vp3_phone_owner_trip_observe_v1(PDO $pdo,array $d,array $o,int $now):void
{
    if(!vp3_phone_owner_trip_ready_v1($pdo))return;
    $t=vp3_phone_owner_trip_row_v1($pdo,$d);
    if($t&&$t['share_ref']===$o['share_ref']&&$t['state']==='on_my_way'&&!vp3_phone_trip_stop_active_v1($pdo,$t['trip_ref'])
        &&vp3_phone_owner_trip_near_v1($pdo,$d,$o,$t,$now))vp3_phone_owner_trip_transition_v1($pdo,$d,$t,'nearby',$now);
}

/** Reuse the existing confirmed arrival; a trip must never send two arrival alerts. */
function vp3_phone_owner_trip_arrived_v1(PDO $pdo,array $d,array $o,string $arrival,int $now):bool
{
    if(!vp3_phone_owner_trip_ready_v1($pdo))return false;
    $t=vp3_phone_owner_trip_row_v1($pdo,$d);
    if(!$t||$t['share_ref']!==$o['share_ref']||!hash_equals($t['credential_hash'],$d['token_hash'])||$t['state']==='ended')return false;
    if($t['state']!=='arrived')vp3_phone_owner_trip_transition_v1($pdo,$d,$t,'arrived',$now,'',$arrival);
    return true;
}

function vp3_phone_owner_trip_source_v1(PDO $pdo,array $d,array $source,int $now):bool
{
    if($d['device_status']!=='approved'||(int)$d['expires_at']<=$now||!is_string($source['id']??null)||preg_match('/^[a-f0-9]{32}$/D',$source['id'])!==1||!is_int($source['revision']??null)||!is_int($source['expires_epoch']??null)||$source['expires_epoch']<=$now)return false;
    $e=vp3_phone_owner_trip_event_row_v1($pdo,$d,$source['id']);
    if(!$e||(int)$e['revision']!==$source['revision']||(int)$e['expires_epoch']!==$source['expires_epoch'])return false;
    $t=vp3_phone_owner_trip_row_v1($pdo,$d);
    if(!$t||$t['trip_ref']!==$e['trip_ref']||!hash_equals($t['credential_hash'],$d['token_hash']))return false;
    $destination=$t['destination_place_id']??null;
    $fixed=$destination!==null||!empty(vp3_phone_trip_controls_row_v1($pdo,$t['trip_ref'])['pickup_active']);
    if($e['state']==='arrived'){
        if($destination!==null&&!vp3_phone_trip_destination_v1($pdo,(int)$d['owner_user_id'],$destination))return false;
        return in_array($t['state'],['arrived','ended'],true)&&vp3_phone_owner_arrival_source_v1($pdo,$d,
            ['id'=>$e['arrival_ref'],'revision'=>1,'expires_epoch'=>(int)$e['expires_epoch']],$now,$fixed?$t['share_ref']:null);
    }
    if($e['state']==='ended')return $t['state']==='ended';
    if($e['state']!==$t['state'])return false;
    $o=vp3_phone_owner_location_row_v1($pdo,$d);
    // On my way records the owner's intent, which remains current during a paused share.
    if(!vp3_phone_owner_trip_current_share_v1($o,$d,$now,$e['state']==='on_my_way')||$o['share_ref']!==$t['share_ref'])return false;
    return $e['state']==='on_my_way'||$e['state']==='nearby'
        &&($fixed||(int)$e['generation']===(int)$d['generation'])
        &&vp3_phone_owner_trip_near_v1($pdo,$d,$o,$t,$now);
}

function vp3_phone_owner_trip_view_v1(PDO $pdo,array $d,int $now):array
{
    $out=['ready'=>vp3_phone_owner_trip_ready_v1($pdo),'current'=>null];
    if(!$out['ready']||$d['device_status']!=='approved'||(int)$d['expires_at']<=$now)return $out;
    $t=vp3_phone_owner_trip_row_v1($pdo,$d);
    if(!$t||!hash_equals($t['credential_hash'],$d['token_hash'])||($t['state']==='ended'&&(int)$t['ended_epoch']<=$now-30*86400))return $out;
    $events=vp3_phone_sql_v1($pdo,'SELECT * FROM vp3_phone_owner_trip_events_v1 WHERE trip_ref=? AND owner_user_id=? AND device_id=? ORDER BY revision',[$t['trip_ref'],(int)$d['owner_user_id'],$d['id']])->fetchAll(PDO::FETCH_ASSOC);
    $notices=[];
    if($events&&vp3_phone_push_delivery_ready_v1($pdo)){
        $ids=array_column($events,'event_ref');$marks=implode(',',array_fill(0,count($ids),'?'));
        foreach(vp3_phone_sql_v1($pdo,"SELECT * FROM vp3_phone_push_outbox_v1 WHERE owner_user_id=? AND device_id=? AND credential_hash=? AND source_type='owner_trip' AND source_id IN ($marks)",[(int)$d['owner_user_id'],$d['id'],$d['token_hash'],...$ids])->fetchAll(PDO::FETCH_ASSOC) as $e)$notices[$e['source_id']]=vp3_phone_push_delivery_public_v1($e);
    }
    $timeline=[];foreach($events as $e)$timeline[]=['state'=>$e['state'],'epoch'=>(int)$e['created_epoch'],'notification'=>$notices[$e['event_ref']]??null];
    $out['current']=['trip_ref'=>$t['trip_ref'],'share_ref'=>$t['share_ref'],'state'=>$t['state'],'started_epoch'=>(int)$t['started_epoch'],'updated_epoch'=>(int)$t['updated_epoch'],'ended_epoch'=>(int)$t['ended_epoch'],'ended_reason'=>$t['ended_reason'],'timeline'=>$timeline,'notification'=>$timeline?end($timeline)['notification']:null];
    $controls=vp3_phone_trip_controls_row_v1($pdo,$t['trip_ref']);
    $destination=vp3_phone_trip_target_v1($pdo,$d,$t,$controls);
    if($destination!==null)$out['current']['destination']=$t['state']==='ended'&&isset($destination['name'])?['name'=>$destination['name']]:$destination;
    if(vp3_phone_trip_controls_ready_v1($pdo))$out['current']['plan']=vp3_phone_trip_plan_view_v1($pdo,$t,$controls,$now);
    if(array_key_exists('acknowledged_epoch',$t))$out['current']['acknowledged_epoch']=$t['acknowledged_epoch']===null?null:(int)$t['acknowledged_epoch'];
    $here=vp3_phone_trip_here_row_v1($pdo,$t['trip_ref'],(int)($controls['destination_revision']??0));
    if($here){
        $out['current']['here_epoch']=(int)$here['created_epoch'];
        if(array_key_exists('coming_out_epoch',$here)){
            $out['current']['here_ref']=$here['event_ref'];
            $out['current']['coming_out_epoch']=(int)$here['coming_out_epoch'];
        }
    }
    return $out;
}

function vp3_phone_owner_trip_clear_v1(PDO $pdo,array $d):void
{
    if(!vp3_phone_owner_trip_ready_v1($pdo))return;
    vp3_phone_sql_v1($pdo,'DELETE FROM vp3_phone_owner_trip_events_v1 WHERE owner_user_id=? AND device_id=?',[(int)$d['owner_user_id'],$d['id']]);
    vp3_phone_sql_v1($pdo,'DELETE FROM vp3_phone_owner_trips_v1 WHERE owner_user_id=? AND device_id=?',[(int)$d['owner_user_id'],$d['id']]);
}

function vp3_phone_owner_trip_ack_install_v1(PDO $pdo):void
{
    if(schema_metadata_column_exists($pdo,'vp3_phone_owner_trips_v1','acknowledged_epoch'))return;
    try{
        $pdo->exec('ALTER TABLE vp3_phone_owner_trips_v1 ADD COLUMN acknowledged_epoch BIGINT NULL');
    }catch(PDOException $error){
        if(!schema_metadata_column_exists($pdo,'vp3_phone_owner_trips_v1','acknowledged_epoch'))throw $error;
    }
}

/** A holder confirms receipt independently of GPS and push-delivery status. */
function vp3_phone_owner_trip_acknowledge_v1(PDO $pdo,array $d,array $input,int $now):array
{
    if(!vp3_phone_transaction_active_v1($pdo))throw new LogicException('Acknowledging trips requires the device transaction.');
    if($d['device_status']!=='approved'||(int)$d['expires_at']<=$now)throw new RuntimeException('Phone connection unavailable.',403);
    $ref=$input['trip_ref']??null;
    if(count($input)!==1||!is_string($ref)||!preg_match('/^[a-f0-9]{32}$/D',$ref))throw new RuntimeException('Choose the current trip.',422);
    if(!vp3_phone_owner_trip_ready_v1($pdo)||!schema_metadata_column_exists($pdo,'vp3_phone_owner_trips_v1','acknowledged_epoch'))
        throw new RuntimeException('Run Database Upgrade to enable trip acknowledgments.',503);
    $trip=vp3_phone_owner_trip_row_v1($pdo,$d);
    if(!$trip||$trip['trip_ref']!==$ref||!hash_equals($trip['credential_hash'],$d['token_hash']))
        throw new RuntimeException('This trip ended or changed.',409);
    if($trip['acknowledged_epoch']!==null)return ['trip_ref'=>$ref,'acknowledged_epoch'=>(int)$trip['acknowledged_epoch']];
    $share=vp3_phone_owner_location_row_v1($pdo,$d);
    if($trip['state']==='ended'||!vp3_phone_owner_trip_current_share_v1($share,$d,$now,true)||$share['share_ref']!==$trip['share_ref'])
        throw new RuntimeException('This trip ended or changed.',409);
    vp3_phone_sql_v1($pdo,'UPDATE vp3_phone_owner_trips_v1 SET acknowledged_epoch=? WHERE owner_user_id=? AND device_id=? AND trip_ref=?',
        [$now,(int)$d['owner_user_id'],$d['id'],$ref]);
    return ['trip_ref'=>$ref,'acknowledged_epoch'=>$now];
}
