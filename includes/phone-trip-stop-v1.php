<?php
declare(strict_types=1);

const VP3_PHONE_STOP_ACCURACY_V1 = 35;
const VP3_PHONE_STOP_RADIUS_V1 = 100;
const VP3_PHONE_STOP_DEPARTURE_RADIUS_V1 = 180;
const VP3_PHONE_STOP_DWELL_V1 = 20;
const VP3_PHONE_STOP_DEPARTURE_SECONDS_V1 = 8;
const VP3_PHONE_STOP_RESUME_WINDOW_V1 = 120;

function vp3_phone_trip_stop_install_v1(PDO $pdo,string $options):void
{
    $pdo->exec("CREATE TABLE IF NOT EXISTS vp3_phone_trip_stops_v1 (
        trip_ref CHAR(32) NOT NULL PRIMARY KEY, revision BIGINT NOT NULL DEFAULT 0,
        stop_json TEXT NULL, preview_ref CHAR(32) NULL, preview_json TEXT NULL,
        preview_retry BIGINT NOT NULL DEFAULT 0, progress_json TEXT NULL,
        FOREIGN KEY(trip_ref) REFERENCES vp3_phone_owner_trips_v1(trip_ref) ON DELETE CASCADE
    )".$options);
    if(!schema_metadata_column_exists($pdo,'vp3_phone_trip_stops_v1','progress_json')){
        try{$pdo->exec('ALTER TABLE vp3_phone_trip_stops_v1 ADD COLUMN progress_json TEXT NULL');}
        catch(PDOException $error){
            if(!schema_metadata_column_exists($pdo,'vp3_phone_trip_stops_v1','progress_json'))throw $error;
        }
    }
}

function vp3_phone_trip_stop_ready_v1(PDO $pdo):bool
{
    return schema_metadata_table_exists($pdo,'vp3_phone_trip_stops_v1');
}

function vp3_phone_trip_stop_row_v1(PDO $pdo,string $ref):?array
{
    if(!vp3_phone_trip_stop_ready_v1($pdo))return null;
    $q=vp3_phone_sql_v1($pdo,'SELECT * FROM vp3_phone_trip_stops_v1 WHERE trip_ref=?',[$ref]);
    $row=$q->fetch(PDO::FETCH_ASSOC);$q->closeCursor();
    return $row?:null;
}

function vp3_phone_trip_stop_active_v1(PDO $pdo,string $ref):?array
{
    return vp3_phone_trip_stop_coordinates_v1(vp3_phone_trip_stop_row_v1($pdo,$ref));
}

function vp3_phone_trip_stop_coordinates_v1(?array $row):?array
{
    return isset($row['stop_json'])?json_decode($row['stop_json'],true):null;
}

function vp3_phone_trip_stop_progress_v1(?array $row):array
{
    return isset($row['progress_json'])?json_decode($row['progress_json'],true)??[]:[];
}

function vp3_phone_trip_stop_resume_pending_v1(array $progress,int $now):bool
{
    return isset($progress['resume_epoch'])&&$progress['resume_epoch']+VP3_PHONE_STOP_RESUME_WINDOW_V1>$now;
}

function vp3_phone_trip_stop_progress_write_v1(PDO $pdo,string $ref,array $progress):void
{
    vp3_phone_sql_v1($pdo,'UPDATE vp3_phone_trip_stops_v1 SET progress_json=? WHERE trip_ref=?',
        [$progress?json_encode($progress,JSON_THROW_ON_ERROR):null,$ref]);
}

function vp3_phone_trip_stop_progress_pause_v1(PDO $pdo,string $ref):void
{
    $progress=vp3_phone_trip_stop_progress_v1(vp3_phone_trip_stop_row_v1($pdo,$ref));
    if(!isset($progress['anchor']))return;
    unset($progress['anchor'],$progress['samples']);
    vp3_phone_trip_stop_progress_write_v1($pdo,$ref,$progress);
}

/** Accept only consecutive owner GPS fixes on the active trip, under the owner lock. */
function vp3_phone_trip_stop_track_v1(PDO $pdo,array $d,array $previous,array $point,int $now):void
{
    $fix=(int)$point['fix_at'];
    if($fix<=(int)$previous['fix_at']||!vp3_phone_owner_trip_ready_v1($pdo))return;
    $trip=vp3_phone_owner_trip_row_v1($pdo,$d);
    if(!$trip||$trip['share_ref']!==$point['share_ref']||!hash_equals($trip['credential_hash'],$d['token_hash'])
        ||!in_array($trip['state'],['on_my_way','nearby'],true))return;
    $ref=$trip['trip_ref'];
    $row=vp3_phone_trip_stop_row_v1($pdo,$ref);
    if(!isset($row['stop_json'])||!array_key_exists('progress_json',$row))return;
    $stop=vp3_phone_trip_stop_coordinates_v1($row);
    $progress=vp3_phone_trip_stop_progress_v1($row);
    $before=$progress;
    $parked=!empty($progress['at_stop']);
    $accurate=vp3_phone_drive_point_current_v1($point,$d,$now)&&(float)$point['accuracy']<=VP3_PHONE_STOP_ACCURACY_V1;
    $distance=$accurate?vp3_phone_drive_distance_v1($stop,$point):0;
    $eligible=$accurate&&($parked?$distance-(float)$point['accuracy']>=VP3_PHONE_STOP_DEPARTURE_RADIUS_V1
        :$distance+(float)$point['accuracy']<=VP3_PHONE_STOP_RADIUS_V1);
    if(!$eligible){
        if(isset($progress['anchor']))vp3_phone_trip_stop_progress_write_v1($pdo,$ref,$parked?['at_stop'=>true]:[]);
        return;
    }

    $anchor=$fix-(int)$previous['fix_at']<=VP3_PHONE_OWNER_LOCATION_FRESH_V1?($progress['anchor']??null):null;
    $movement=$anchor?vp3_phone_drive_distance_v1($anchor,$point):0;
    $uncertainty=$anchor?(float)$anchor['accuracy']+(float)$point['accuracy']:0;
    if(!$anchor||(!$parked&&$movement>max(12,min(25,$uncertainty/2)))){
        $progress['anchor']=['latitude'=>(float)$point['latitude'],'longitude'=>(float)$point['longitude'],
            'accuracy'=>(float)$point['accuracy'],'fix_at'=>$fix];
        $progress['samples']=1;
    }else{
        $seconds=$fix-(int)$anchor['fix_at'];
        if($parked&&$seconds>=VP3_PHONE_STOP_DEPARTURE_SECONDS_V1&&$movement>max(25,$uncertainty)){
            vp3_phone_trip_stop_change_v1($pdo,$d,$trip,$point,$row,null,$now,['resume_epoch'=>$now]);
            return;
        }
        if(!$parked&&++$progress['samples']>=3&&$seconds>=VP3_PHONE_STOP_DWELL_V1){
            vp3_phone_trip_stop_progress_write_v1($pdo,$ref,['at_stop'=>true]);
            vp3_phone_trip_route_clear_v1($pdo,$ref,true,true);
            return;
        }
    }
    if($progress!==$before)vp3_phone_trip_stop_progress_write_v1($pdo,$ref,$progress);
}

function vp3_phone_trip_stop_change_v1(PDO $pdo,array $d,array $trip,array $share,array $row,?array $stop,int $now,array $progress=[]):void
{
    $ref=$trip['trip_ref'];
    vp3_phone_sql_v1($pdo,'UPDATE vp3_phone_trip_stops_v1 SET revision=revision+1,stop_json=?,preview_ref=NULL,preview_json=NULL WHERE trip_ref=?',
        [$stop?json_encode($stop,JSON_THROW_ON_ERROR):null,$ref]);
    if(array_key_exists('progress_json',$row))vp3_phone_trip_stop_progress_write_v1($pdo,$ref,$progress);
    vp3_phone_trip_route_clear_v1($pdo,$ref,true,true);
    vp3_phone_drive_clear_v1($pdo,$ref);
    vp3_phone_owner_arrival_clear_v1($pdo,$d,true,$share['share_ref']);
    if($stop&&$trip['state']==='nearby'){
        vp3_phone_sql_v1($pdo,"UPDATE vp3_phone_owner_trips_v1 SET state='on_my_way',updated_epoch=?,revision=revision+1 WHERE trip_ref=?",[$now,$ref]);
        vp3_phone_sql_v1($pdo,"DELETE FROM vp3_phone_owner_trip_events_v1 WHERE trip_ref=? AND state='nearby'",[$ref]);
    }
}

function vp3_phone_trip_stop_clear_v1(PDO $pdo,string $ref):void
{
    if(vp3_phone_trip_stop_ready_v1($pdo))
        vp3_phone_sql_v1($pdo,'DELETE FROM vp3_phone_trip_stops_v1 WHERE trip_ref=?',[$ref]);
}

function vp3_phone_trip_stop_view_v1(PDO $pdo,array $d,array $trip,array $point,int $now):?array
{
    if(!vp3_phone_trip_stop_ready_v1($pdo)||!in_array($trip['state'],['on_my_way','nearby'],true))return null;
    $row=vp3_phone_trip_stop_row_v1($pdo,$trip['trip_ref']);
    $stop=vp3_phone_trip_stop_coordinates_v1($row);
    $route=vp3_phone_trip_route_row_v1($pdo,$trip['trip_ref']);
    $base=vp3_phone_trip_route_base_v1();
    $canPlan=isset($trip['destination']['latitude'])&&empty($trip['destination']['pickup'])&&$base
        &&vp3_phone_trip_route_enabled_v1($route)&&hash_equals($route['provider_hash'],hash('sha256',$base));
    $live=vp3_phone_drive_point_current_v1($point,$d,$now);
    $atStop=$stop&&!empty(vp3_phone_trip_stop_progress_v1($row)['at_stop']);
    return ['revision'=>(int)($row['revision']??0),'can_plan'=>(bool)$canPlan,'live'=>$live,'stop'=>$stop,
        'at_stop'=>$atStop,
        'near_stop'=>$stop&&$live&&vp3_phone_drive_distance_v1($stop,$point)+(float)$point['accuracy']<=150];
}

/** Only canonical account places or a current On the Way result can enter a route. */
function vp3_phone_trip_stop_candidate_v1(PDO $pdo,array $d,array $trip,array $point,array $place,string $kind,string $id,int $now):array
{
    if($kind==='favorite'){
        $q=vp3_phone_sql_v1($pdo,'SELECT name,latitude,longitude,accuracy FROM vp3_phone_places_v1 WHERE owner_user_id=? AND id=? AND favorite=1',
            [(int)$d['owner_user_id'],$id]);
        $candidate=$q->fetch(PDO::FETCH_ASSOC);$q->closeCursor();
        if($candidate&&(float)$candidate['accuracy']<=50){
            return ['name'=>$candidate['name'],'latitude'=>(float)$candidate['latitude'],'longitude'=>(float)$candidate['longitude']];
        }
    }else{
        $drive=vp3_phone_drive_view_v1($pdo,$d,$trip+['destination'=>$place],$point,$now);
        foreach($drive['stops']??[] as $candidate){
            if($candidate['id']!==$id)continue;
            $position=vp3_phone_drive_point_v1($candidate['latitude'],$candidate['longitude']);
            if($position)return ['name'=>$candidate['name']]+$position;
        }
    }
    throw new RuntimeException('This stop is no longer available. Choose another stop.',409);
}

function vp3_phone_trip_stop_owner_v1(PDO $pdo,int $owner,string $action,array $input):array
{
    if($owner<1||function_exists('vp3_participant_scope_v1')&&vp3_participant_scope_v1()!==null)
        throw new RuntimeException('Account owner access required.',403);
    $id=$input['device_id']??null;$ref=$input['trip_ref']??null;
    $revision=$input['stop_revision']??null;$destination=$input['destination_revision']??null;
    $request=$input['request_id']??null;$preview=$input['preview_ref']??null;
    $kind=$input['source_kind']??null;$source=$input['source_id']??null;
    $compare=$action==='owner_trip_stop_preview';
    if(!vp3_phone_trip_controls_ref_v1($id)||!vp3_phone_trip_controls_ref_v1($ref)||!is_int($revision)||$revision<0
        ||!is_int($destination)||$destination<0||!is_string($request)||!preg_match('/^[A-Za-z0-9_.:-]{12,100}$/D',$request)
        ||($compare?(count($input)!==7||!is_string($source)
            ||!($kind==='favorite'&&vp3_phone_trip_controls_ref_v1($source)||$kind==='suggestion'&&preg_match('/^(node|way|relation):[1-9][0-9]{0,18}$/D',$source)))
            :(count($input)!==6||!array_key_exists('preview_ref',$input)||($preview!==null&&!vp3_phone_trip_controls_ref_v1($preview)))))
        throw new RuntimeException('Choose the active trip and stop.',422);
    if(!vp3_phone_trip_stop_ready_v1($pdo))throw new RuntimeException('Run Database Upgrade to add a trip stop.',503);
    $hash=hash('sha256',$request);
    $signature=hash('sha256',json_encode([$action,$id,$ref,$revision,$destination,$preview],JSON_THROW_ON_ERROR));
    $claim=vp3_phone_transaction_v1($pdo,static function()use($pdo,$owner,$id,$ref,$revision,$destination,$compare,$kind,$source,$preview,$hash,$signature):array{
        vp3_phone_account_v1($pdo,$owner,true);
        $d=vp3_phone_row_v1($pdo,$owner,$id);$now=time();
        [$trip,$share,$controls]=vp3_phone_trip_controls_active_v1($pdo,$d,$ref,$now);
        if(!$compare&&vp3_phone_trip_control_receipt_v1($pdo,$owner,$hash,$signature))
            return ['owner_location'=>vp3_phone_owner_location_view_v1($pdo,$d,$now),'duplicate'=>true];
        $row=vp3_phone_trip_stop_row_v1($pdo,$ref);
        if((int)($row['revision']??0)!==$revision||(int)($controls['destination_revision']??0)!==$destination)
            throw new RuntimeException('The trip changed. Review the current route.',409);
        $base=vp3_phone_trip_route_base_v1();
        $context=$base?vp3_phone_trip_route_context_v1($pdo,$d,$ref,$base,$now):null;
        if($compare){
            if(!$context)throw new RuntimeException('Share a route and wait for fresh GPS to preview the stop.',409);
            if(!empty($row['stop_json']))throw new RuntimeException('Finish or skip the current stop first.',409);
            if((int)($row['preview_retry']??0)>$now)throw new RuntimeException('Wait a moment before previewing another stop.',429);
            $stop=vp3_phone_trip_stop_candidate_v1($pdo,$d,$trip,$share,$context['place'],$kind,$source,$now);
            if(vp3_phone_drive_distance_v1($stop,$context['place'])<75)
                throw new RuntimeException('This stop is already at the final destination.',422);
            if(!$row)vp3_phone_sql_v1($pdo,'INSERT INTO vp3_phone_trip_stops_v1(trip_ref) VALUES(?)',[$ref]);
            $attempt=bin2hex(random_bytes(16));
            vp3_phone_sql_v1($pdo,'UPDATE vp3_phone_trip_stops_v1 SET preview_ref=?,preview_json=NULL,preview_retry=? WHERE trip_ref=?',[$attempt,$now+6,$ref]);
            return ['attempt'=>$attempt,'credential'=>$d['token_hash'],'base'=>$base,'context'=>$context,'stop'=>$stop,
                'destination_revision'=>$destination,'kind'=>$kind,'source'=>$source];
        }
        if($preview!==null){
            $review=isset($row['preview_json'])?json_decode($row['preview_json'],true):null;
            if(!$context||!$review||$row['preview_ref']!==$preview||!empty($row['stop_json'])||$review['expires_epoch']<=$now
                ||$review['destination_revision']!==$destination||$review['route_revision']!==(int)($context['route']['sharing_revision']??0)
                ||$review['publisher']!==($context['point']['publisher_ref']??'')
                ||!hash_equals($review['provider_hash'],$context['route']['provider_hash']))
                throw new RuntimeException('Preview the stop again before adding it.',409);
            $stop=$review['stop'];
            if($review['kind']==='favorite'){
                $saved=vp3_phone_trip_stop_candidate_v1($pdo,$d,$trip,$share,$context['place'],'favorite',$review['source'],$now);
                if($saved['name']!==$stop['name']||vp3_phone_drive_distance_v1($saved,$stop)>1)
                    throw new RuntimeException('This favorite changed. Preview it again.',409);
            }
        }else{
            if(empty($row['stop_json']))throw new RuntimeException('There is no stop on this trip.',409);
            $stop=null;
        }
        vp3_phone_trip_stop_change_v1($pdo,$d,$trip,$share,$row,$stop,$now);
        vp3_phone_trip_control_record_v1($pdo,$d,$hash,$signature,$now);
        return ['owner_location'=>vp3_phone_owner_location_view_v1($pdo,$d,$now),'duplicate'=>false];
    });
    if(!$compare)return $claim;
    return vp3_phone_trip_stop_preview_finish_v1($pdo,$owner,$id,$ref,$claim);
}

/** Provider requests complete outside the owner transaction. The preview is bound to that trip and provider. */
function vp3_phone_trip_stop_preview_finish_v1(PDO $pdo,int $owner,string $id,string $ref,array $claim):array
{
    $from=$claim['context']['point'];$to=$claim['context']['place'];$stop=$claim['stop'];
    $direct=vp3_phone_drive_route_v1($claim['base'],$from,$to,true);
    $via=$direct?vp3_phone_drive_route_v1($claim['base'],$from,$to,false,$stop):null;
    if(!$via||!vp3_phone_trip_route_path_matches_v1($via['path'],$from,$to,$stop))
        throw new RuntimeException('Could not calculate a route through this stop.',503);
    $stop['detour_seconds']=max(0,(int)ceil($via['seconds']-$direct['seconds']));
    return vp3_phone_transaction_v1($pdo,static function()use($pdo,$owner,$id,$ref,$claim,$stop,$via):array{
        vp3_phone_account_v1($pdo,$owner,true);
        $d=vp3_phone_row_v1($pdo,$owner,$id);$now=time();
        $row=vp3_phone_trip_stop_row_v1($pdo,$ref);
        $context=vp3_phone_trip_route_base_v1()===$claim['base']?vp3_phone_trip_route_context_v1($pdo,$d,$ref,$claim['base'],$now):null;
        $controls=vp3_phone_trip_controls_row_v1($pdo,$ref);
        $expected=$claim['context'];
        if(!$context||!hash_equals($d['token_hash'],$claim['credential'])||($row['preview_ref']??null)!==$claim['attempt']||$row['stop_json']!==null
            ||(int)($controls['destination_revision']??0)!==$claim['destination_revision']
            ||(int)($context['route']['sharing_revision']??0)!==(int)($expected['route']['sharing_revision']??0)
            ||($context['point']['publisher_ref']??'')!==($expected['point']['publisher_ref']??'')
            ||vp3_phone_drive_distance_v1($expected['point'],$context['point'])>300)
            throw new RuntimeException('The trip changed while calculating the detour. Preview it again.',409);
        $expires=min($now+60,(int)$context['point']['ends_epoch']?:PHP_INT_MAX);
        $review=['stop'=>$stop,'expires_epoch'=>$expires,'destination_revision'=>$claim['destination_revision'],
            'route_revision'=>(int)($context['route']['sharing_revision']??0),'provider_hash'=>$context['route']['provider_hash'],
            'publisher'=>$context['point']['publisher_ref']??'',
            'kind'=>$claim['kind'],'source'=>$claim['source']];
        vp3_phone_sql_v1($pdo,'UPDATE vp3_phone_trip_stops_v1 SET preview_json=? WHERE trip_ref=?',[json_encode($review,JSON_THROW_ON_ERROR),$ref]);
        return ['stop_preview'=>['ref'=>$claim['attempt'],'name'=>$stop['name'],'detour_seconds'=>$stop['detour_seconds'],
            'arrival_epoch'=>$now+(int)ceil($via['seconds']),'expires_epoch'=>$expires]];
    });
}
