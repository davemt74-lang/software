<?php
declare(strict_types=1);
require_once __DIR__.'/phone-owner-arrival-v1.php';
require_once __DIR__.'/phone-owner-trip-v1.php';
require_once __DIR__.'/phone-owner-trip-delay-v1.php';

/** Owner-to-phone sharing is independent of the phone holder's GPS permission. */
const VP3_PHONE_OWNER_LOCATION_LEASE_V1 = 300;
const VP3_PHONE_OWNER_LOCATION_FRESH_V1 = 20;

function vp3_phone_owner_location_install_v1(PDO $pdo,string $options=''):void
{
    if(vp3_phone_transaction_active_v1($pdo))throw new LogicException('Install owner location sharing outside transactions.');
    if($options===''&&$pdo->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql')$options=' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci';
    $pdo->exec("CREATE TABLE IF NOT EXISTS vp3_phone_owner_locations_v1 (
        owner_user_id INT UNSIGNED NOT NULL,device_id CHAR(32) NOT NULL,
        share_ref CHAR(32) NOT NULL,credential_hash CHAR(64) NOT NULL,
        state VARCHAR(12) NOT NULL,latitude DOUBLE NULL,longitude DOUBLE NULL,accuracy DOUBLE NULL,
        fix_at BIGINT NULL,shared_epoch BIGINT NOT NULL,updated_epoch BIGINT NOT NULL,expires_epoch BIGINT NOT NULL,
        ends_epoch BIGINT NOT NULL DEFAULT 0,publisher_ref CHAR(32) NOT NULL DEFAULT '',
        PRIMARY KEY(owner_user_id,device_id),UNIQUE(share_ref),
        FOREIGN KEY(owner_user_id,device_id) REFERENCES vp3_phone_devices_v1(owner_user_id,id) ON DELETE CASCADE
    )".$options);
    foreach (['ends_epoch'=>'BIGINT NOT NULL DEFAULT 0','publisher_ref'=>"CHAR(32) NOT NULL DEFAULT ''"] as $column=>$definition) {
        if (schema_metadata_column_exists($pdo,'vp3_phone_owner_locations_v1',$column)) continue;
        try{$pdo->exec("ALTER TABLE vp3_phone_owner_locations_v1 ADD COLUMN $column $definition");}
        catch(PDOException $error){
            $native=(int)($error->errorInfo[1]??0);
            $duplicate=$native===1060||($native===1&&str_contains(strtolower($error->getMessage()),'duplicate column name:'));
            if(!$duplicate||!schema_metadata_column_exists($pdo,'vp3_phone_owner_locations_v1',$column))throw $error;
        }
    }
    vp3_phone_owner_arrival_install_v1($pdo,$options);
    vp3_phone_trip_delay_install_v1($pdo,$options);
    vp3_phone_owner_trip_install_v1($pdo,$options);
    vp3_phone_owner_trip_ack_install_v1($pdo);
}

function vp3_phone_owner_location_recovery_ready_v1(PDO $pdo): bool
{
    return schema_metadata_column_exists($pdo,'vp3_phone_owner_locations_v1','publisher_ref');
}

function vp3_phone_owner_location_ready_v1(PDO $pdo):bool
{
    try{$pdo->query('SELECT owner_user_id,device_id,share_ref,credential_hash,state,latitude,longitude,accuracy,fix_at,shared_epoch,updated_epoch,expires_epoch,ends_epoch FROM vp3_phone_owner_locations_v1 WHERE 1=0');return true;}
    catch(PDOException){return false;}
}

function vp3_phone_owner_location_row_v1(PDO $pdo,array $d):?array
{
    $q=vp3_phone_sql_v1($pdo,'SELECT * FROM vp3_phone_owner_locations_v1 WHERE owner_user_id=? AND device_id=?',[(int)$d['owner_user_id'],$d['id']]);
    $row=$q->fetch(PDO::FETCH_ASSOC);$q->closeCursor();return $row?:null;
}

function vp3_phone_owner_location_view_v1(PDO $pdo,array $d,int $now):array
{
    $out=['ready'=>vp3_phone_owner_location_ready_v1($pdo),'point'=>null,'fresh_seconds'=>VP3_PHONE_OWNER_LOCATION_FRESH_V1,'server_epoch'=>$now,'notification'=>null,'arrival'=>null,'trip'=>['ready'=>vp3_phone_owner_trip_ready_v1($pdo),'current'=>null]];
    if(!$out['ready']||$d['device_status']!=='approved'||(int)$d['expires_at']<=$now
        ||function_exists('vp3_participant_scope_v1')&&vp3_participant_scope_v1()!==null)return $out;
    $r=vp3_phone_owner_location_row_v1($pdo,$d);
    $ended=$r&&((int)$r['expires_epoch']<=$now||((int)$r['ends_epoch']>0&&(int)$r['ends_epoch']<=$now));
    if($r&&in_array($r['state'],['active','paused'],true)&&$ended){
        vp3_phone_transaction_v1($pdo,static function()use($pdo,$d,$now,$r):array{
            vp3_phone_account_v1($pdo,(int)$d['owner_user_id'],true);$current=vp3_phone_row_v1($pdo,(int)$d['owner_user_id'],$d['id']);$o=vp3_phone_owner_location_row_v1($pdo,$current);
            if($o&&$o['share_ref']===$r['share_ref']&&in_array($o['state'],['active','paused'],true)
                &&((int)$o['expires_epoch']<=$now||((int)$o['ends_epoch']>0&&(int)$o['ends_epoch']<=$now))){
                vp3_phone_sql_v1($pdo,"UPDATE vp3_phone_owner_locations_v1 SET state='expired',latitude=NULL,longitude=NULL,accuracy=NULL,fix_at=NULL WHERE owner_user_id=? AND device_id=? AND share_ref=?",[(int)$d['owner_user_id'],$d['id'],$o['share_ref']]);
                vp3_phone_owner_arrival_clear_v1($pdo,$current,false,$o['share_ref']);
                vp3_phone_owner_trip_end_v1($pdo,$current,$o['share_ref'],$now,vp3_phone_trip_lease_reason_v1($pdo,$current,$o,$now,'updates_expired'));
            }
            return [];
        });
    }
    $out['arrival']=vp3_phone_owner_arrival_view_v1($pdo,$d,$now);
    $out['trip']=vp3_phone_owner_trip_view_v1($pdo,$d,$now);
    $out['trip']['recovery_ready']=vp3_phone_owner_location_recovery_ready_v1($pdo);
    $out['trip']['delay_ready']=schema_metadata_table_exists($pdo,'vp3_phone_trip_delays_v1');
    if($out['trip']['delay_ready']&&$out['trip']['current']&&($delay=vp3_phone_trip_delay_latest_v1($pdo,$d,$out['trip']['current']['trip_ref'])))
        $out['trip']['current']['delay']=vp3_phone_trip_delay_view_v1($pdo,$d,$delay);
    $out['trip']['controls_ready']=vp3_phone_trip_controls_ready_v1($pdo);
    $out['trip']['here_ready']=schema_metadata_table_exists($pdo,'vp3_phone_trip_here_v1');
    $out['trip']['history_ready']=$out['trip']['ready']&&vp3_phone_trip_history_ready_v1($pdo);
    $out['trip']['drive_ready']=$out['trip']['ready']&&vp3_phone_drive_ready_v1($pdo);
    $out['pickup_request_ready']=$out['trip']['ready']&&vp3_phone_pickup_request_ready_v1($pdo);
    if($out['pickup_request_ready'])$out['pickup_request']=vp3_phone_pickup_request_view_v1($pdo,$d,$now);
    if(!$r||!in_array($r['state'],['active','paused'],true)||!hash_equals($d['token_hash'],$r['credential_hash'])||$ended)return $out;
    $out['point']=['share_ref'=>$r['share_ref'],'latitude'=>(float)$r['latitude'],'longitude'=>(float)$r['longitude'],
        'accuracy'=>(float)$r['accuracy'],'fix_at'=>(int)$r['fix_at'],'shared_epoch'=>(int)$r['shared_epoch'],
        'updated_epoch'=>(int)$r['updated_epoch'],'expires_epoch'=>(int)$r['expires_epoch'],'ends_epoch'=>(int)$r['ends_epoch']];
    $out['point']['paused']=$r['state']==='paused';
    $out['point']['publisher_changed']=!empty($r['publisher_ref']);
    $trip=$out['trip']['current'];
    if($trip){
        $route=vp3_phone_trip_route_view_v1($pdo,$d,$trip,$r,$now);
        $out['trip']['current']+=$route;
        if(($stop=vp3_phone_trip_stop_view_v1($pdo,$d,$trip,$r,$now))!==null)$out['trip']['current']['stop_plan']=$stop;
        if(($drive=vp3_phone_drive_view_v1($pdo,$d,$trip,$r,$now))!==null){
            $sharing=$route['route_sharing']??null;
            if($sharing&&!$sharing['enabled']&&$sharing['revision']>0)unset($drive['path']);
            $out['trip']['current']['drive']=$drive;
        }
    }
    if(vp3_phone_push_delivery_ready_v1($pdo)){
        $q=vp3_phone_sql_v1($pdo,"SELECT * FROM vp3_phone_push_outbox_v1 WHERE owner_user_id=? AND device_id=? AND source_type='owner_location' AND source_id=? AND credential_hash=? ORDER BY created_epoch DESC LIMIT 1",[(int)$d['owner_user_id'],$d['id'],$r['share_ref'],$d['token_hash']]);
        $event=$q->fetch(PDO::FETCH_ASSOC);$q->closeCursor();
        if($event)$out['notification']=vp3_phone_push_delivery_public_v1($event);
    }
    if(($out['trip']['current']['share_ref']??null)===$r['share_ref'])$out['notification']=$out['trip']['current']['notification'];
    return $out;
}

function vp3_phone_owner_location_clear_v1(PDO $pdo,array $d):void
{
    if(schema_metadata_table_exists($pdo,'vp3_phone_trip_delays_v1'))vp3_phone_sql_v1($pdo,'DELETE FROM vp3_phone_trip_delays_v1 WHERE owner_user_id=? AND device_id=?',[(int)$d['owner_user_id'],$d['id']]);
    vp3_phone_pickup_request_clear_v1($pdo,$d);
    vp3_phone_trip_history_clear_v1($pdo,$d);
    vp3_phone_owner_arrival_clear_v1($pdo,$d,true);
    vp3_phone_owner_trip_clear_v1($pdo,$d);
    if(vp3_phone_owner_location_ready_v1($pdo))vp3_phone_sql_v1($pdo,'DELETE FROM vp3_phone_owner_locations_v1 WHERE owner_user_id=? AND device_id=?',[(int)$d['owner_user_id'],$d['id']]);
}

/** Authenticated account route only; a paired-device cookie cannot call this writer. */
function vp3_phone_owner_location_action_v1(PDO $pdo,int $owner,string $action,array $input):array
{
    if($owner<1)throw new RuntimeException('Sign in to share your location.',401);
    if(function_exists('vp3_participant_scope_v1')&&vp3_participant_scope_v1()!==null)throw new RuntimeException('Account owner access required.',403);
    if(!in_array($action,['push_location','owner_trip_start','owner_trip_end','owner_trip_pause','owner_trip_resume','owner_location_fix','owner_location_stop'],true))throw new RuntimeException('Unknown location action.',422);
    $start=in_array($action,['push_location','owner_trip_start'],true);$stop=in_array($action,['owner_location_stop','owner_trip_end'],true);
    $pause=$action==='owner_trip_pause';$resume=$action==='owner_trip_resume';
    $fields=['device_id','request_id','generation','share_ref'];
    if($start)$fields[]='duration_minutes';
    if($action==='owner_trip_start')$fields=array_merge($fields,['destination_place_id','route_eta','auto_end_minutes','shortcut_ref','pickup_request_ref']);
    if(!$stop&&!$pause)$fields=array_merge($fields,['latitude','longitude','accuracy','fix_at']);
    if($pause||$resume||$action==='owner_location_fix')$fields[]='publisher_ref';
    if(array_diff(array_keys($input),$fields)||!is_string($input['device_id']??null)||preg_match('/^[a-f0-9]{32}$/D',$input['device_id'])!==1
        ||!is_string($input['request_id']??null)||preg_match('/^[A-Za-z0-9_.:-]{12,100}$/D',$input['request_id'])!==1)
        throw new RuntimeException('Choose a connected phone.',422);
    if(!$start&&(!is_string($input['share_ref']??null)||preg_match('/^[a-f0-9]{32}$/D',$input['share_ref'])!==1))throw new RuntimeException('Location sharing changed.',409);
    if(!vp3_phone_owner_location_ready_v1($pdo))throw new RuntimeException('Run Database Upgrade to enable owner location sharing.',503);
    if(in_array($action,['owner_trip_start','owner_trip_end'],true)&&!vp3_phone_owner_trip_ready_v1($pdo))throw new RuntimeException('Run Database Upgrade to enable trip controls.',503);
    if(($pause||$resume)&&!vp3_phone_owner_location_recovery_ready_v1($pdo))throw new RuntimeException('Run Database Upgrade to enable trip recovery.',503);
    $destination=$input['destination_place_id']??null;
    $pickupRef=$input['pickup_request_ref']??null;
    if($pickupRef!==null&&(!vp3_phone_trip_controls_ref_v1($pickupRef)||$destination!==null))throw new RuntimeException('Choose the pickup request as the trip destination.',422);
    $shortcut=$input['shortcut_ref']??null;
    if($shortcut!==null&&(!vp3_phone_trip_controls_ref_v1($shortcut)||$destination===null))throw new RuntimeException('Choose an available trip shortcut.',422);
    $autoEnd=array_key_exists('auto_end_minutes',$input)?$input['auto_end_minutes']:0;
    if(!in_array($autoEnd,VP3_PHONE_TRIP_AUTO_END_V1,true))throw new RuntimeException('Choose when to end after arrival.',422);
    if($autoEnd>0&&!vp3_phone_trip_controls_ready_v1($pdo))throw new RuntimeException('Run Database Upgrade to end sharing after arrival.',503);
    $routeEta=$input['route_eta']??false;
    if((array_key_exists('route_eta',$input)&&!is_bool($input['route_eta']))||($routeEta&&$destination===null))
        throw new RuntimeException('Choose a saved destination for a driving ETA.',422);
    if($destination!==null){
        if(!is_string($destination)||!preg_match('/^[a-f0-9]{32}$/D',$destination))throw new RuntimeException('Choose a saved destination.',422);
        if(!schema_metadata_column_exists($pdo,'vp3_phone_owner_trips_v1','destination_place_id'))throw new RuntimeException('Run Database Upgrade to use saved destinations.',503);
    }
    $publisher=$input['publisher_ref']??'';
    if(!is_string($publisher)||($publisher!==''&&preg_match('/^[a-f0-9]{32}$/D',$publisher)!==1)||($resume&&$publisher===''))
        throw new RuntimeException('Location sharing changed. Refresh before resuming.',422);
    if(!$stop&&!$pause){
        foreach(['latitude'=>[-90,90],'longitude'=>[-180,180],'accuracy'=>[0,40075000]] as $key=>$range)vp3_phone_number_v1($input[$key]??null,...$range);
        if(!is_int($input['fix_at']??null))throw new RuntimeException('Wait for a fresh location.',422);
    }
    $duration=array_key_exists('duration_minutes',$input)?$input['duration_minutes']:0;
    if(array_key_exists('duration_minutes',$input)&&(!is_int($duration)||!in_array($duration,[0,15,30,60],true)))throw new RuntimeException('Choose a sharing duration: 15, 30 or 60 minutes, or until stopped.',422);
    $hash=hash('sha256',$input['request_id']);
    $signatureFields=[$action,$input['device_id'],$input['generation']??null,$input['share_ref']??null,$input['latitude']??null,$input['longitude']??null,$input['accuracy']??null,$input['fix_at']??null];
    // Preserve receipts created by clients which predate duration controls.
    if(array_key_exists('duration_minutes',$input))$signatureFields[]=$duration;
    if($destination!==null)$signatureFields[]=['destination'=>$destination];
    if($routeEta)$signatureFields[]=['route_eta'=>true];
    if($autoEnd>0)$signatureFields[]=['auto_end_minutes'=>$autoEnd];
    if($shortcut!==null)$signatureFields[]=['shortcut_ref'=>$shortcut];
    if($pickupRef!==null)$signatureFields[]=['pickup_request_ref'=>$pickupRef];
    $signature=hash('sha256',json_encode($signatureFields,JSON_THROW_ON_ERROR));
    return vp3_phone_transaction_v1($pdo,static function()use($pdo,$owner,$action,$input,$hash,$signature,$duration,$destination,$routeEta,$autoEnd,$shortcut,$pickupRef,$start,$stop,$pause,$resume,$publisher):array{
        vp3_phone_account_v1($pdo,$owner,true);$now=time();$d=vp3_phone_row_v1($pdo,$owner,$input['device_id']);
        $routeBase=null;$pickup=null;
        if($d['device_status']!=='approved'||(int)$d['expires_at']<=$now)throw new RuntimeException('This phone is unavailable.',403);
        $r=vp3_phone_owner_location_row_v1($pdo,$d);
        if($start){
            $q=vp3_phone_sql_v1($pdo,'SELECT signature FROM vp3_phone_requests_v1 WHERE owner_user_id=? AND request_hash=?',[$owner,$hash]);$receipt=$q->fetchColumn();$q->closeCursor();
            if($receipt){
                if(!hash_equals($receipt,$signature))throw new RuntimeException('Operation identifier has already been used.',409);
                return ['owner_location'=>vp3_phone_owner_location_view_v1($pdo,$d,$now),'duplicate'=>true];
            }
            if(($input['generation']??null)!==(int)$d['generation'])throw new RuntimeException('The phone changed. Refresh before sharing.',409);
            if($pickupRef!==null)$pickup=vp3_phone_pickup_request_for_start_v1($pdo,$d,$pickupRef,$r,$now);
            if($shortcut!==null){
                vp3_phone_trip_shortcut_validate_v1($pdo,$d,$shortcut,$destination,$duration);
                $running=vp3_phone_owner_trip_row_v1($pdo,$d);
                if($running&&$running['state']!=='ended'&&vp3_phone_owner_trip_current_share_v1($r,$d,$now,true)&&$running['share_ref']===$r['share_ref'])
                    throw new RuntimeException('End the current trip before starting a shortcut.',409);
            }
            if($destination!==null){
                $place=vp3_phone_trip_destination_v1($pdo,$owner,$destination);
                if(!$place)throw new RuntimeException('Saved destination unavailable.',404);
                if($place['accuracy']>50)throw new RuntimeException('Save a more accurate location for this destination.',422);
            }
            if($routeEta){
                $routeBase=vp3_phone_trip_route_base_v1();
                if(!$routeBase||!schema_metadata_table_exists($pdo,'vp3_phone_trip_routes_v1'))throw new RuntimeException('Driving ETA is unavailable. Clear the option to start this trip.',503);
            }
        }elseif(!$r||!hash_equals($r['share_ref'],$input['share_ref'])||!hash_equals($d['token_hash'],$r['credential_hash']))throw new RuntimeException('Location sharing changed.',409);
        if($pause||$resume||$action==='owner_location_fix'){
            $leaseExpired=(int)$r['expires_epoch']<=$now||((int)$r['ends_epoch']>0&&(int)$r['ends_epoch']<=$now);
            if($leaseExpired||!in_array($r['state'],['active','paused'],true))
                throw new RuntimeException('Location sharing ended. Start a new trip to share again.',409);
            if(!$resume&&!hash_equals((string)($r['publisher_ref']??''),$publisher))
                throw new RuntimeException('Location updates moved to another session.',409);
            if($pause||$resume){
                $trip=vp3_phone_owner_trip_ready_v1($pdo)?vp3_phone_owner_trip_row_v1($pdo,$d):null;
                if(!$trip||$trip['share_ref']!==$r['share_ref']||$trip['state']==='ended'||!hash_equals($d['token_hash'],$trip['credential_hash']))
                    throw new RuntimeException('This trip has ended or changed.',409);
            }
            if($pause){
                vp3_phone_sql_v1($pdo,"UPDATE vp3_phone_owner_locations_v1 SET state='paused' WHERE owner_user_id=? AND device_id=?",[$owner,$d['id']]);
                vp3_phone_trip_stop_progress_pause_v1($pdo,$trip['trip_ref']);
                vp3_phone_trip_route_clear_v1($pdo,$trip['trip_ref'],true);
                vp3_phone_drive_clear_v1($pdo,$trip['trip_ref']);
                vp3_phone_owner_arrival_clear_v1($pdo,$d,false,$r['share_ref']);
                return ['owner_location'=>vp3_phone_owner_location_view_v1($pdo,$d,$now),'duplicate'=>$r['state']==='paused'];
            }
            if(!$resume&&$r['state']==='paused')throw new RuntimeException('Resume the trip before sending more updates.',409);
        }
        if($stop){
            if($action==='owner_trip_end'){$t=vp3_phone_owner_trip_row_v1($pdo,$d);if(!$t||$t['share_ref']!==$r['share_ref'])throw new RuntimeException('This trip changed. Refresh before ending it.',409);}
            vp3_phone_owner_trip_end_v1($pdo,$d,$r['share_ref'],$now,$action==='owner_trip_end'?'completed':vp3_phone_trip_lease_reason_v1($pdo,$d,$r,$now,'sharing_stopped'));
            vp3_phone_owner_arrival_clear_v1($pdo,$d);
            vp3_phone_sql_v1($pdo,"UPDATE vp3_phone_owner_locations_v1 SET state='stopped',latitude=NULL,longitude=NULL,accuracy=NULL,fix_at=NULL,updated_epoch=?,expires_epoch=? WHERE owner_user_id=? AND device_id=?",[$now,$now,$owner,$d['id']]);
        }else{
            if($input['fix_at']<=$now-60||$input['fix_at']>$now+5)throw new RuntimeException('Wait for a fresh location.',422);
            if($resume){
                if(hash_equals((string)$r['publisher_ref'],$publisher)){
                    if($r['state']==='paused')throw new RuntimeException('Select Resume trip again to get a new reading.',409);
                    return ['owner_location'=>vp3_phone_owner_location_view_v1($pdo,$d,$now),'duplicate'=>true];
                }
                if($input['fix_at']<=$now-VP3_PHONE_OWNER_LOCATION_FRESH_V1||$input['fix_at']<(int)$r['fix_at'])
                    throw new RuntimeException('Wait for a fresh GPS reading before resuming.',422);
                if(!empty($r['publisher_ref'])&&$input['fix_at']===(int)$r['fix_at'])
                    throw new RuntimeException('Wait for a newer GPS reading before resuming.',409);
                $lease=(int)$r['ends_epoch']>0?min($now+VP3_PHONE_OWNER_LOCATION_LEASE_V1,(int)$r['ends_epoch']):$now+VP3_PHONE_OWNER_LOCATION_LEASE_V1;
                vp3_phone_owner_arrival_clear_v1($pdo,$d,false,$r['share_ref']);
                vp3_phone_trip_stop_progress_pause_v1($pdo,$trip['trip_ref']);
                vp3_phone_sql_v1($pdo,"UPDATE vp3_phone_owner_locations_v1 SET state='active',publisher_ref=?,latitude=?,longitude=?,accuracy=?,fix_at=?,updated_epoch=?,expires_epoch=? WHERE owner_user_id=? AND device_id=?",
                    [$publisher,$input['latitude'],$input['longitude'],$input['accuracy'],$input['fix_at'],$now,$lease,$owner,$d['id']]);
                // Establish a new baseline without emitting a status or arrival on resume.
                vp3_phone_owner_arrival_observe_v1($pdo,$d,vp3_phone_owner_location_row_v1($pdo,$d),$now);
                return ['owner_location'=>vp3_phone_owner_location_view_v1($pdo,$d,$now),'duplicate'=>false];
            }
            if($start){
                if($r)vp3_phone_owner_trip_end_v1($pdo,$d,$r['share_ref'],$now,'replaced');
                vp3_phone_owner_arrival_clear_v1($pdo,$d);
                $share=bin2hex(random_bytes(16));
                if($r)vp3_phone_sql_v1($pdo,'DELETE FROM vp3_phone_owner_locations_v1 WHERE owner_user_id=? AND device_id=?',[$owner,$d['id']]);
                $end=$duration>0?$now+$duration*60:0;$lease=$end?min($now+VP3_PHONE_OWNER_LOCATION_LEASE_V1,$end):$now+VP3_PHONE_OWNER_LOCATION_LEASE_V1;
                vp3_phone_sql_v1($pdo,"INSERT INTO vp3_phone_owner_locations_v1(owner_user_id,device_id,share_ref,credential_hash,state,latitude,longitude,accuracy,fix_at,shared_epoch,updated_epoch,expires_epoch,ends_epoch) VALUES(?,?,?,?,'active',?,?,?,?,?,?,?,?)",[$owner,$d['id'],$share,$d['token_hash'],$input['latitude'],$input['longitude'],$input['accuracy'],$input['fix_at'],$now,$now,$lease,$end]);
                vp3_phone_sql_v1($pdo,'INSERT INTO vp3_phone_requests_v1(owner_user_id,request_hash,signature,device_id,expires_at,created_at) VALUES(?,?,?,?,?,?)',[$owner,$hash,$signature,$d['id'],$now+86400,$now]);
                // Only starting a share alerts the phone. GPS updates reuse that share.
                if($action==='owner_trip_start')vp3_phone_owner_trip_start_v1($pdo,$d,vp3_phone_owner_location_row_v1($pdo,$d),$now,$destination,$routeBase,$autoEnd,$pickup);
                else vp3_phone_push_event_enqueue_v1($pdo,$d,['type'=>'owner_location','id'=>$share,'revision'=>1,'expires_epoch'=>$end?min($now+3600,$end):$now+3600],$now);
            }elseif($input['fix_at']>=(int)$r['fix_at']){
                $lease=(int)$r['ends_epoch']>0?min($now+VP3_PHONE_OWNER_LOCATION_LEASE_V1,(int)$r['ends_epoch']):$now+VP3_PHONE_OWNER_LOCATION_LEASE_V1;
                vp3_phone_sql_v1($pdo,'UPDATE vp3_phone_owner_locations_v1 SET latitude=?,longitude=?,accuracy=?,fix_at=?,updated_epoch=?,expires_epoch=? WHERE owner_user_id=? AND device_id=?',[$input['latitude'],$input['longitude'],$input['accuracy'],$input['fix_at'],$now,$lease,$owner,$d['id']]);
            }
            $current=vp3_phone_owner_location_row_v1($pdo,$d);
            if(!$start&&$r&&$current)vp3_phone_trip_stop_track_v1($pdo,$d,$r,$current,$now);
            require_once __DIR__.'/task-place-lists-v1.php';
            vp3_place_lists_observe_v1($pdo,$d,$current,$now);
            if(schema_metadata_table_exists($pdo,'agent_trip_list_offers_v1')){
                require_once __DIR__.'/trip-list-suggestions-v1.php';
                vp3_trip_list_observe_v1($pdo,$d,$current,$start?null:$r,$now,$start);
            }
            vp3_place_reminder_observe_v1($pdo,$d,$current,$now);
            vp3_phone_owner_arrival_observe_v1($pdo,$d,$current,$now);
            if(!$start){
                if($r&&$current){
                    vp3_phone_drive_track_v1($pdo,$d,$r,$current,$now);
                    vp3_phone_trip_route_track_v1($pdo,$d,$r,$current,$now);
                }
                vp3_phone_owner_trip_observe_v1($pdo,$d,$current,$now);
            }
        }
        return ['owner_location'=>vp3_phone_owner_location_view_v1($pdo,$d,$now),'duplicate'=>false];
    });
}
