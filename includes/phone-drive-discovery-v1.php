<?php
declare(strict_types=1);

require_once __DIR__.'/phone-drive-places-v1.php';

const VP3_DRIVE_RETRY_V1=90;
const VP3_DRIVE_RESULT_LIFE_V1=145;

function vp3_phone_drive_install_v1(PDO $pdo,string $options):void
{
    $pdo->exec("CREATE TABLE IF NOT EXISTS vp3_phone_drive_discovery_v1 (
        trip_ref CHAR(32) NOT NULL PRIMARY KEY, enabled SMALLINT NOT NULL DEFAULT 1,
        attempt_ref CHAR(32) NULL, retry_epoch BIGINT NOT NULL DEFAULT 0, checked_epoch BIGINT NOT NULL DEFAULT 0,
        notified SMALLINT NOT NULL DEFAULT 0, target_hash CHAR(64) NULL, scan_lat DOUBLE NULL, scan_lon DOUBLE NULL, scan_bearing DOUBLE NULL,
        bearing DOUBLE NULL, speed DOUBLE NULL, motion_epoch BIGINT NOT NULL DEFAULT 0,
        result_json TEXT NULL, route_json TEXT NULL,
        FOREIGN KEY(trip_ref) REFERENCES vp3_phone_owner_trips_v1(trip_ref) ON DELETE CASCADE
    )".$options);
}

function vp3_phone_drive_schema_v1(PDO $pdo):bool
{
    return schema_metadata_table_exists($pdo,'vp3_phone_drive_discovery_v1');
}

function vp3_phone_drive_ready_v1(PDO $pdo):bool
{
    return vp3_phone_drive_schema_v1($pdo)&&vp3_phone_drive_overpass_v1()!==null&&vp3_phone_trip_route_base_v1()!==null;
}

function vp3_phone_drive_row_v1(PDO $pdo,string $tripRef):?array
{
    $q=vp3_phone_sql_v1($pdo,'SELECT * FROM vp3_phone_drive_discovery_v1 WHERE trip_ref=?',[$tripRef]);
    $row=$q->fetch(PDO::FETCH_ASSOC);$q->closeCursor();
    return $row?:null;
}

/** Cancel in-flight work and discard temporary road and movement data. */
function vp3_phone_drive_clear_v1(PDO $pdo,string $tripRef,bool $delete=false):void
{
    if(!vp3_phone_drive_schema_v1($pdo))return;
    $sql=$delete?'DELETE FROM vp3_phone_drive_discovery_v1':
        'UPDATE vp3_phone_drive_discovery_v1 SET attempt_ref=NULL,retry_epoch=0,checked_epoch=0,target_hash=NULL,scan_lat=NULL,scan_lon=NULL,scan_bearing=NULL,
         bearing=NULL,speed=NULL,motion_epoch=0,result_json=NULL,route_json=NULL';
    vp3_phone_sql_v1($pdo,$sql.' WHERE trip_ref=?',[$tripRef]);
}

function vp3_phone_drive_point_current_v1(?array $point,array $d,int $now):bool
{
    return vp3_phone_owner_trip_current_share_v1($point,$d,$now)
        &&(int)$point['updated_epoch']>=$now-VP3_PHONE_OWNER_LOCATION_FRESH_V1
        &&(int)$point['fix_at']>=$now-VP3_PHONE_OWNER_LOCATION_FRESH_V1&&$point['accuracy']<=50;
}

function vp3_phone_drive_target_hash_v1(?array $target):string
{
    return hash('sha256',json_encode(isset($target['latitude'])?[(float)$target['latitude'],(float)$target['longitude']]:[]));
}

function vp3_phone_drive_view_v1(PDO $pdo,array $d,array $trip,array $point,int $now):?array
{
    if(!vp3_phone_drive_schema_v1($pdo)||!in_array($trip['state'],['on_my_way','nearby'],true)||$trip['share_ref']!==$point['share_ref'])return null;
    $scan=vp3_phone_drive_row_v1($pdo,$trip['trip_ref']);
    if(!$scan||!(int)$scan['enabled'])return null;
    if(vp3_phone_trip_stop_active_v1($pdo,$trip['trip_ref']))return ['state'=>'stop_planned'];
    $out=['state'=>'waiting_location','retry_epoch'=>(int)$scan['retry_epoch']];
    if(!vp3_phone_drive_ready_v1($pdo))return array_replace($out,['state'=>'unavailable']);
    if(!vp3_phone_drive_point_current_v1($point,$d,$now))return $out;
    $hasDestination=isset($trip['destination']['latitude']);
    $hasMotion=(int)$scan['motion_epoch']>=$now-20&&$scan['bearing']!==null;
    if(!$hasDestination&&!$hasMotion)return array_replace($out,['state'=>'waiting_direction']);
    $age=$now-(int)$scan['checked_epoch'];
    $changedDirection=$scan['scan_bearing']!==null&&(!$hasMotion||vp3_phone_drive_bearing_gap_v1((float)$scan['bearing'],(float)$scan['scan_bearing'])>40);
    $targetHash=vp3_phone_drive_target_hash_v1($trip['destination']??null);
    $valid=$age>=0&&$age<VP3_DRIVE_RESULT_LIFE_V1&&!$changedDirection&&$scan['target_hash']===$targetHash;
    $out['state']=$scan['attempt_ref']!==null?'searching':($scan['retry_epoch']>$now?'unavailable':'ready');
    if(!$valid)return $out;
    $out['mode']=$scan['scan_bearing']===null?'route':'direction';
    if($scan['route_json'])$out['path']=json_decode($scan['route_json'],true)?:[];
    if($scan['result_json']===null)return $out;
    $stops=[];
    foreach(json_decode($scan['result_json'],true)?:[] as $place){
        $eta=$place['eta_seconds']-$age;
        if($eta<150)continue;
        $stops[]=array_replace($place,['eta_seconds'=>$eta]);
    }
    return array_replace($out,['state'=>$stops?'found':'empty','count'=>count($stops),'stops'=>array_slice($stops,0,3)]);
}

function vp3_phone_drive_track_v1(PDO $pdo,array $d,array $previous,array $point,int $now):void
{
    if(!vp3_phone_drive_schema_v1($pdo)||$previous['share_ref']!==$point['share_ref']||!vp3_phone_drive_point_current_v1($point,$d,$now)
        ||$previous['latitude']===null||$previous['accuracy']>50)return;
    $elapsed=(int)$point['fix_at']-(int)$previous['fix_at'];
    if($elapsed<3||$elapsed>25)return;
    $trip=vp3_phone_owner_trip_row_v1($pdo,$d);
    if(!$trip||$trip['share_ref']!==$point['share_ref']||!in_array($trip['state'],['on_my_way','nearby'],true))return;
    $scan=vp3_phone_drive_row_v1($pdo,$trip['trip_ref']);
    if(!$scan||!(int)$scan['enabled'])return;
    $old=['latitude'=>(float)$previous['latitude'],'longitude'=>(float)$previous['longitude']];
    $new=['latitude'=>(float)$point['latitude'],'longitude'=>(float)$point['longitude']];
    $moved=vp3_phone_drive_distance_v1($old,$new);$speed=$moved/$elapsed;
    if($moved<=max(22,(float)$previous['accuracy']+(float)$point['accuracy'])||$speed<3||$speed>60)return;
    $bearing=vp3_phone_drive_bearing_v1($old,$new);
    vp3_phone_sql_v1($pdo,'UPDATE vp3_phone_drive_discovery_v1 SET bearing=?,speed=?,motion_epoch=? WHERE trip_ref=?',
        [$bearing,min($speed,32),$now,$trip['trip_ref']]);
}

function vp3_phone_drive_owner_v1(PDO $pdo,int $owner,string $action,array $input):array
{
    if($owner<1||function_exists('vp3_participant_scope_v1')&&vp3_participant_scope_v1()!==null)
        throw new RuntimeException('Account owner access required.',403);
    unset($input['request_id']);
    $id=$input['device_id']??null;$ref=$input['trip_ref']??null;$set=$action==='drive_discovery_set';
    if(count($input)!==($set?3:2)||!vp3_phone_trip_controls_ref_v1($id)||!vp3_phone_trip_controls_ref_v1($ref)
        ||$set&&!is_bool($input['enabled']??null))throw new RuntimeException('Choose the active trip.',422);
    $claim=vp3_phone_transaction_v1($pdo,static function()use($pdo,$owner,$id,$ref,$input,$set):array{
        vp3_phone_account_v1($pdo,$owner,true);
        $d=vp3_phone_row_v1($pdo,$owner,$id);$now=time();
        if($d['device_status']!=='approved'||(int)$d['expires_at']<=$now)throw new RuntimeException('Phone connection unavailable.',403);
        if(!vp3_phone_drive_schema_v1($pdo)||!vp3_phone_owner_trip_ready_v1($pdo)||!vp3_phone_owner_location_ready_v1($pdo))
            throw new RuntimeException('Run Database Upgrade to use On the Way.',503);
        $trip=vp3_phone_owner_trip_row_v1($pdo,$d);
        if(!$trip||$trip['trip_ref']!==$ref||!hash_equals($d['token_hash'],$trip['credential_hash'])
            ||!in_array($trip['state'],['on_my_way','nearby'],true))throw new RuntimeException('This trip changed.',409);
        $point=vp3_phone_owner_location_row_v1($pdo,$d);
        if(!$point||$point['share_ref']!==$trip['share_ref']||!vp3_phone_owner_trip_current_share_v1($point,$d,$now,true))
            throw new RuntimeException('This trip changed.',409);
        $scan=vp3_phone_drive_row_v1($pdo,$ref);
        if($set){
            $enabled=$input['enabled'];
            if($enabled&&!vp3_phone_drive_ready_v1($pdo))throw new RuntimeException('On the Way needs a routing and map places provider.',503);
            if(!$enabled&&$scan)vp3_phone_drive_clear_v1($pdo,$ref);
            if($scan)vp3_phone_sql_v1($pdo,'UPDATE vp3_phone_drive_discovery_v1 SET enabled=? WHERE trip_ref=?',[(int)$enabled,$ref]);
            elseif($enabled)vp3_phone_sql_v1($pdo,'INSERT INTO vp3_phone_drive_discovery_v1(trip_ref) VALUES(?)',[$ref]);
            return ['owner_location'=>vp3_phone_owner_location_view_v1($pdo,$d,$now)];
        }
        $routing=vp3_phone_trip_route_base_v1();$places=vp3_phone_drive_overpass_v1();
        if(!$routing||!$places||!$scan||!(int)$scan['enabled']||(int)$scan['retry_epoch']>$now
            ||!vp3_phone_drive_point_current_v1($point,$d,$now)||vp3_phone_trip_stop_active_v1($pdo,$ref))return [];
        $controls=vp3_phone_trip_controls_row_v1($pdo,$ref);
        $destination=vp3_phone_trip_target_v1($pdo,$d,$trip,$controls);
        $destination=isset($destination['latitude'])?$destination:null;
        $heading=$scan['bearing']!==null&&(int)$scan['motion_epoch']>=$now-20?(float)$scan['bearing']:null;
        if(!$destination&&$heading===null)return [];
        $origin=['latitude'=>(float)$point['latitude'],'longitude'=>(float)$point['longitude']];
        if($scan['result_json']!==null&&$scan['target_hash']===vp3_phone_drive_target_hash_v1($destination)
            &&$scan['scan_lat']!==null&&(int)$scan['checked_epoch']>$now-600
            &&vp3_phone_drive_distance_v1($origin,['latitude'=>(float)$scan['scan_lat'],'longitude'=>(float)$scan['scan_lon']])<150)return [];
        $attempt=bin2hex(random_bytes(16));
        vp3_phone_sql_v1($pdo,'UPDATE vp3_phone_drive_discovery_v1 SET attempt_ref=?,retry_epoch=? WHERE trip_ref=?',[$attempt,$now+VP3_DRIVE_RETRY_V1,$ref]);
        return ['attempt'=>$attempt,'credential'=>$d['token_hash'],'ref'=>$ref,'share'=>$trip['share_ref'],'publisher'=>$point['publisher_ref']??'',
            'routing'=>$routing,'places'=>$places,'origin'=>$origin,'destination'=>$destination,'bearing'=>$heading,
            'speed'=>(float)$scan['speed'],'revision'=>(int)($controls['destination_revision']??0)];
    });
    if(!isset($claim['attempt']))return $claim?:['refreshed'=>false];
    $result=vp3_phone_drive_search_v1($claim);
    $notification=vp3_phone_transaction_v1($pdo,static function()use($pdo,$owner,$id,$ref,$claim,$result):array{
        if(vp3_phone_authorized_owner_v1($pdo,$owner,true)===null)return [];
        $d=vp3_phone_row_v1($pdo,$owner,$id);$now=time();
        if($d['device_status']!=='approved'||(int)$d['expires_at']<=$now||!hash_equals($claim['credential'],$d['token_hash']))return [];
        $scan=vp3_phone_drive_row_v1($pdo,$ref);
        if(!$scan||!(int)$scan['enabled']||$scan['attempt_ref']!==$claim['attempt'])return [];
        $trip=vp3_phone_owner_trip_row_v1($pdo,$d);$point=vp3_phone_owner_location_row_v1($pdo,$d);
        $controls=vp3_phone_trip_controls_row_v1($pdo,$ref);
        $target=$trip?vp3_phone_trip_target_v1($pdo,$d,$trip,$controls):null;
        $target=isset($target['latitude'])?$target:null;
        $valid=$trip&&$trip['trip_ref']===$ref&&in_array($trip['state'],['on_my_way','nearby'],true)&&$point&&$point['share_ref']===$claim['share']
            &&($point['publisher_ref']??'')===$claim['publisher']&&vp3_phone_drive_point_current_v1($point,$d,$now)
            &&$target===$claim['destination']&&(int)($controls['destination_revision']??0)===$claim['revision']
            &&vp3_phone_trip_route_base_v1()===$claim['routing']&&vp3_phone_drive_overpass_v1()===$claim['places']
            &&vp3_phone_drive_distance_v1($claim['origin'],['latitude'=>(float)$point['latitude'],'longitude'=>(float)$point['longitude']])<=350
            &&($result['bearing']===null||$scan['bearing']!==null&&vp3_phone_drive_bearing_gap_v1((float)$scan['bearing'],$result['bearing'])<=40);
        if(!$valid){
            vp3_phone_sql_v1($pdo,'UPDATE vp3_phone_drive_discovery_v1 SET attempt_ref=NULL WHERE trip_ref=?',[$ref]);
            return [];
        }
        $stops=$result['stops'];
        if($stops!==null){
            $stops=vp3_location_memory_rank_v1($stops,vp3_location_memory_hints_v1($pdo,$owner));
            foreach($stops as $i=>&$place){
                if($i<3&&($offer=vp3_phone_drive_public_offer_v1($pdo,$place)))$place['offer']=$offer;
                unset($place['address'],$place['postcode'],$place['city']);
            }
            unset($place);
        }
        $notify=$stops&&!(int)$scan['notified'];
        vp3_phone_sql_v1($pdo,'UPDATE vp3_phone_drive_discovery_v1 SET attempt_ref=NULL,checked_epoch=?,target_hash=?,scan_lat=?,scan_lon=?,scan_bearing=?,
            notified=?,result_json=?,route_json=? WHERE trip_ref=?',
            [$now,vp3_phone_drive_target_hash_v1($target),$claim['origin']['latitude'],$claim['origin']['longitude'],$result['bearing'],(int)($notify||$scan['notified']),
                $stops===null?null:json_encode($stops,JSON_THROW_ON_ERROR),$result['path']?json_encode($result['path'],JSON_THROW_ON_ERROR):null,$ref]);
        return ['sent'=>true,'notify'=>$notify,'count'=>count($stops??[])];
    });
    if(!empty($notification['notify'])&&function_exists('create_notification')){
        $count=$notification['count'];
        create_notification($owner,'phone_drive_discovery','Find dinner on the way?',
            $count===1?'VP3 found one place to eat ahead.':"VP3 found {$count} places to eat ahead.",
            url('/phone-tracking.php?profile=trip&device_id='.$id.'#phone-drive-discovery'),'phone_drive_discovery');
    }
    return ['refreshed'=>!empty($notification['sent'])];
}

function vp3_phone_drive_search_v1(array $claim):array
{
    $destination=$claim['destination'];$path=[];$heading=null;$section=[];
    $route=$destination?vp3_phone_drive_route_v1($claim['routing'],$claim['origin'],$destination):null;
    if($route){
        $section=vp3_phone_drive_window_v1($route);
        $stride=max(1,(int)ceil(count($route['path'])/240));
        foreach($route['path'] as $i=>$point){
            if($i%$stride===0||$i===count($route['path'])-1)$path[]=[$point['latitude'],$point['longitude']];
        }
    }elseif($claim['bearing']!==null){
        $heading=$claim['bearing'];
        for($seconds=VP3_DRIVE_MIN_LEAD_V1;$seconds<=VP3_DRIVE_MAX_LEAD_V1;$seconds+=45){
            $section[]=vp3_phone_drive_advance_v1($claim['origin'],$heading,$claim['speed']*$seconds)+['seconds'=>$seconds];
        }
    }
    $out=['path'=>$path,'bearing'=>$heading,'stops'=>null];
    if(!$section)return array_replace($out,['stops'=>$route?[]:null]);
    $elements=vp3_phone_drive_map_places_v1($claim['places'],$section);
    if($elements===null)return $out;
    $candidates=vp3_phone_drive_candidates_v1($elements,$section,$claim['origin'],$heading);
    $matrix=vp3_phone_drive_matrix_v1($claim['routing'],$claim['origin'],$route?$destination:null,$candidates);
    if($matrix===null)return $out;
    $out['stops']=array_map(static function(array $place):array{
        unset($place['distance'],$place['lead']);
        return $place;
    },vp3_phone_drive_rank_v1($candidates,$matrix,$route!==null));
    return $out;
}
