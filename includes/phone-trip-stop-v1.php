<?php
declare(strict_types=1);

const VP3_PHONE_STOP_ACCURACY_V1 = 35;
const VP3_PHONE_STOP_RADIUS_V1 = 100;
const VP3_PHONE_STOP_DEPARTURE_RADIUS_V1 = 180;
const VP3_PHONE_STOP_DWELL_V1 = 20;
const VP3_PHONE_STOP_DEPARTURE_SECONDS_V1 = 8;
const VP3_PHONE_STOP_RESUME_WINDOW_V1 = 120;
const VP3_PHONE_STOP_MAX_V1 = 3;

function vp3_phone_trip_stop_install_v1(PDO $pdo,string $options):void
{
    $pdo->exec("CREATE TABLE IF NOT EXISTS vp3_phone_trip_stops_v1 (
        trip_ref CHAR(32) NOT NULL PRIMARY KEY, revision BIGINT NOT NULL DEFAULT 0,
        stop_json TEXT NULL, preview_ref CHAR(32) NULL, preview_json TEXT NULL,
        preview_retry BIGINT NOT NULL DEFAULT 0, progress_json TEXT NULL,
        shared_favorite CHAR(32) NULL, suggestion_json TEXT NULL, suggestion_retry BIGINT NOT NULL DEFAULT 0, queue_json TEXT NULL,
        FOREIGN KEY(trip_ref) REFERENCES vp3_phone_owner_trips_v1(trip_ref) ON DELETE CASCADE
    )".$options);
    foreach(['progress_json'=>'TEXT NULL','shared_favorite'=>'CHAR(32) NULL','suggestion_json'=>'TEXT NULL',
        'suggestion_retry'=>'BIGINT NOT NULL DEFAULT 0','queue_json'=>'TEXT NULL'] as $column=>$definition){
        if(schema_metadata_column_exists($pdo,'vp3_phone_trip_stops_v1',$column))continue;
        try{$pdo->exec("ALTER TABLE vp3_phone_trip_stops_v1 ADD COLUMN $column $definition");}
        catch(PDOException $error){
            if(!schema_metadata_column_exists($pdo,'vp3_phone_trip_stops_v1',$column))throw $error;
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
    $stop=isset($row['stop_json'])?json_decode($row['stop_json'],true):null;
    if($stop)unset($stop['record_ref'],$stop['errand']);
    return $stop;
}

function vp3_phone_trip_stop_queue_v1(?array $row):array
{
    return isset($row['queue_json'])?json_decode($row['queue_json'],true)??[]:[];
}

function vp3_phone_trip_stop_itinerary_v1(?array $row):array
{
    $stop=vp3_phone_trip_stop_coordinates_v1($row);
    return $stop?[$stop,...array_map(static fn(array $queued):array=>array_diff_key($queued,['record_ref'=>true,'errand'=>true]),vp3_phone_trip_stop_queue_v1($row))]:[];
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
            vp3_phone_trip_stop_advance_v1($pdo,$d,$trip,$point,$row,$now,true);
            return;
        }
        if(!$parked&&++$progress['samples']>=3&&$seconds>=VP3_PHONE_STOP_DWELL_V1){
            $planned=json_decode($row['stop_json'],true);
            if(isset($planned['errand'])){
                require_once __DIR__.'/phone-route-errands-v1.php';
                vp3_route_errand_arrival_v1($pdo,$d,$trip,$planned,$now,$point);
            }
            vp3_phone_trip_stop_history_park_v1($pdo,json_decode($row['stop_json'],true)['record_ref']??null,min($now,(int)$anchor['fix_at']));
            vp3_phone_trip_stop_progress_write_v1($pdo,$ref,['at_stop'=>true]);
            vp3_phone_trip_route_clear_v1($pdo,$ref,true,true);
            return;
        }
    }
    if($progress!==$before)vp3_phone_trip_stop_progress_write_v1($pdo,$ref,$progress);
}

function vp3_phone_trip_stop_advance_v1(PDO $pdo,array $d,array $trip,array $share,array $row,int $now,bool $departed):void
{
    $stop=json_decode($row['stop_json'],true);
    vp3_phone_trip_stop_history_finish_v1($pdo,$stop['record_ref']??null,$now,$departed);
    $queue=vp3_phone_trip_stop_queue_v1($row);
    $next=array_shift($queue);
    if(array_key_exists('queue_json',$row))vp3_phone_sql_v1($pdo,'UPDATE vp3_phone_trip_stops_v1 SET queue_json=? WHERE trip_ref=?',
        [$queue?json_encode($queue,JSON_THROW_ON_ERROR):null,$trip['trip_ref']]);
    vp3_phone_trip_stop_change_v1($pdo,$d,$trip,$share,$row,$next,$now,$departed?['resume_epoch'=>$now]:[]);
}

function vp3_phone_trip_stop_change_v1(PDO $pdo,array $d,array $trip,array $share,array $row,?array $stop,int $now,array $progress=[]):void
{
    $ref=$trip['trip_ref'];
    vp3_phone_sql_v1($pdo,'UPDATE vp3_phone_trip_stops_v1 SET revision=revision+1,stop_json=?,preview_ref=NULL,preview_json=NULL WHERE trip_ref=?',
        [$stop?json_encode($stop,JSON_THROW_ON_ERROR):null,$ref]);
    if(array_key_exists('progress_json',$row))vp3_phone_trip_stop_progress_write_v1($pdo,$ref,$progress);
    if($stop&&array_key_exists('suggestion_json',$row))vp3_phone_sql_v1($pdo,'UPDATE vp3_phone_trip_stops_v1 SET suggestion_json=NULL WHERE trip_ref=?',[$ref]);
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
    vp3_phone_trip_stop_history_close_v1($pdo,$ref,time());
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
    $view=['revision'=>(int)($row['revision']??0),'can_plan'=>(bool)$canPlan,'live'=>$live,'stop'=>$stop,
        'at_stop'=>$atStop,
        'near_stop'=>$stop&&$live&&vp3_phone_drive_distance_v1($stop,$point)+(float)$point['accuracy']<=150];
    if(schema_metadata_column_exists($pdo,'vp3_phone_trip_stops_v1','queue_json')){
        $view['upcoming']=array_slice(vp3_phone_trip_stop_itinerary_v1($row),1);
        $view['can_append']=$canPlan&&$stop&&count($view['upcoming'])<VP3_PHONE_STOP_MAX_V1-1;
    }
    if($canPlan&&!$stop&&vp3_phone_trip_stop_suggestions_ready_v1($pdo)){
        $favorite=vp3_phone_trip_stop_favorite_v1($pdo,(int)$d['owner_user_id'],$row['shared_favorite']??null);
        $suggestion=vp3_phone_trip_stop_suggestion_v1($row,$now);
        $review=$suggestion['review']??null;
        $view['can_suggest']=$live&&!$suggestion;
        $view['shared_favorite']=$favorite?['id'=>$row['shared_favorite'],'name'=>$favorite['name']]:null;
        $favoriteCurrent=$suggestion&&$suggestion['kind']==='favorite'?vp3_phone_trip_stop_favorite_matches_v1($favorite,$suggestion['stop']):true;
        if($review&&$favoriteCurrent){
            $current=$review['expires_epoch']>$now&&$review['route_revision']===(int)($route['sharing_revision']??0)
                &&$review['publisher']===($point['publisher_ref']??'')&&vp3_phone_drive_distance_v1($review['origin'],$point)<=300;
            $view['suggestion']=['ref'=>$suggestion['ref'],'name'=>$suggestion['stop']['name'],'expires_epoch'=>$suggestion['expires_epoch'],
                'preview'=>$current?vp3_phone_trip_stop_preview_view_v1($review['ref'],$review):null];
        }
        if($review&&!$favoriteCurrent)$view['can_suggest']=$live;
    }
    return $view;
}

function vp3_phone_trip_stop_favorite_v1(PDO $pdo,int $owner,?string $id):?array
{
    if(!$id)return null;
    $q=vp3_phone_sql_v1($pdo,'SELECT name,latitude,longitude,accuracy FROM vp3_phone_places_v1 WHERE owner_user_id=? AND id=? AND favorite=1',[$owner,$id]);
    $favorite=$q->fetch(PDO::FETCH_ASSOC);$q->closeCursor();
    return $favorite&&(float)$favorite['accuracy']<=50
        ?['name'=>$favorite['name'],'latitude'=>(float)$favorite['latitude'],'longitude'=>(float)$favorite['longitude']]:null;
}

function vp3_phone_trip_stop_favorite_matches_v1(?array $favorite,array $stop):bool
{
    return $favorite&&$favorite['name']===$stop['name']&&vp3_phone_drive_distance_v1($favorite,$stop)<=1;
}

function vp3_phone_trip_stop_suggestions_ready_v1(PDO $pdo):bool
{
    return schema_metadata_column_exists($pdo,'vp3_phone_trip_stops_v1','shared_favorite')
        &&schema_metadata_column_exists($pdo,'vp3_phone_trip_stops_v1','suggestion_json')
        &&schema_metadata_column_exists($pdo,'vp3_phone_trip_stops_v1','suggestion_retry');
}

function vp3_phone_trip_stop_suggestion_v1(?array $row,int $now):?array
{
    $suggestion=isset($row['suggestion_json'])?json_decode($row['suggestion_json'],true):null;
    return ($suggestion['expires_epoch']??0)>$now?$suggestion:null;
}

function vp3_phone_trip_stop_suggestion_matches_v1(?array $suggestion,?array $favorite):bool
{
    return $suggestion&&($suggestion['kind']!=='favorite'||vp3_phone_trip_stop_favorite_matches_v1($favorite,$suggestion['stop']));
}

function vp3_phone_trip_stop_source_valid_v1(mixed $kind,mixed $id):bool
{
    return $kind==='favorite'?vp3_phone_trip_controls_ref_v1($id):$kind==='suggestion'&&is_string($id)
        &&preg_match('/^(node|way|relation):[1-9][0-9]{0,18}$/D',$id)===1;
}

function vp3_phone_trip_stop_suggest_claim_v1(PDO $pdo,array $d,array $input,int $now):?array
{
    $ref=$input['trip_ref']??null;$kind=$input['source_kind']??null;$source=$input['source_id']??null;
    $request=$input['request_id']??null;$destination=$input['destination_revision']??null;$revision=$input['stop_revision']??null;
    if(count($input)!==6||!vp3_phone_trip_controls_ref_v1($ref)||!is_string($request)||!preg_match('/^[A-Za-z0-9_.:-]{12,100}$/D',$request)
        ||!is_int($destination)||$destination<0||!is_int($revision)||$revision<0||!vp3_phone_trip_stop_source_valid_v1($kind,$source))
        throw new RuntimeException('Choose a stop from the current trip.',422);
    if(!vp3_phone_trip_stop_suggestions_ready_v1($pdo))throw new RuntimeException('Run Database Upgrade to suggest a stop.',503);
    [$trip,$share,$controls]=vp3_phone_trip_controls_active_v1($pdo,$d,$ref,$now);
    $owner=(int)$d['owner_user_id'];
    $hash=hash('sha256','trip-stop-suggestion/'.$ref.'/'.$d['token_hash'].'/'.$request);
    $signature=hash('sha256',json_encode([$kind,$source,$destination,$revision],JSON_THROW_ON_ERROR));
    if(vp3_phone_trip_control_receipt_v1($pdo,$owner,$hash,$signature))return null;
    $row=vp3_phone_trip_stop_row_v1($pdo,$ref);
    $base=vp3_phone_trip_route_base_v1();
    $context=$base?vp3_phone_trip_route_context_v1($pdo,$d,$ref,$base,$now):null;
    if(!$context||!empty($row['stop_json'])||$revision!==(int)($row['revision']??0)||$destination!==(int)($controls['destination_revision']??0))
        throw new RuntimeException('The route changed or location is paused. Review the current trip.',409);
    $favorite=vp3_phone_trip_stop_favorite_v1($pdo,$owner,$row['shared_favorite']??null);
    if(vp3_phone_trip_stop_suggestion_matches_v1(vp3_phone_trip_stop_suggestion_v1($row,$now),$favorite))
        throw new RuntimeException('A stop suggestion is already awaiting review.',409);
    if((int)($row['suggestion_retry']??0)>$now)throw new RuntimeException('Wait a moment before suggesting another stop.',429);
    if($kind==='favorite'&&(!$favorite||$row['shared_favorite']!==$source))throw new RuntimeException('This favorite is unavailable on the phone.',409);
    $stop=$kind==='favorite'?$favorite:vp3_phone_trip_stop_candidate_v1($pdo,$d,$trip,$share,$context['place'],$kind,$source,$now);
    if(vp3_phone_drive_distance_v1($stop,$context['place'])<75)throw new RuntimeException('This stop is already at the final destination.',422);
    if(!$row)vp3_phone_sql_v1($pdo,'INSERT INTO vp3_phone_trip_stops_v1(trip_ref) VALUES(?)',[$ref]);
    $suggestion=['ref'=>bin2hex(random_bytes(16)),'kind'=>$kind,'source'=>$source,'stop'=>$stop,'expires_epoch'=>$now+15];
    vp3_phone_sql_v1($pdo,'UPDATE vp3_phone_trip_stops_v1 SET suggestion_json=?,suggestion_retry=? WHERE trip_ref=?',
        [json_encode($suggestion,JSON_THROW_ON_ERROR),$now+30,$ref]);
    return ['owner'=>$owner,'device'=>$d['id'],'ref'=>$ref,'base'=>$base,'context'=>$context,'stop'=>$stop,'suggestion'=>$suggestion,
        'hash'=>$hash,'signature'=>$signature,'destination_revision'=>$destination,'stop_revision'=>$revision];
}

function vp3_phone_trip_stop_suggest_finish_v1(PDO $pdo,array $claim,string $credential):array
{
    $estimate=vp3_phone_trip_stop_estimate_v1($claim);
    $result=vp3_phone_transaction_v1($pdo,static function()use($pdo,$claim,$credential,$estimate):?array{
        $owner=$claim['owner'];$id=$claim['device'];$ref=$claim['ref'];$now=time();
        if(vp3_phone_authorized_owner_v1($pdo,$owner,true)===null)return null;
        $d=vp3_phone_row_v1($pdo,$owner,$id);
        if($d['device_status']!=='approved'||(int)$d['expires_at']<=$now||!hash_equals($d['token_hash'],$credential))return null;
        $row=vp3_phone_trip_stop_row_v1($pdo,$ref);
        $suggestion=vp3_phone_trip_stop_suggestion_v1($row,$now);
        if(($suggestion['ref']??null)!==$claim['suggestion']['ref'])return null;
        $context=vp3_phone_trip_stop_preview_context_v1($pdo,$d,$ref,$claim,$now);
        $favorite=vp3_phone_trip_stop_favorite_v1($pdo,$owner,$row['shared_favorite']??null);
        if(!$estimate||!empty($estimate['over_detour'])||!$context||!empty($row['stop_json'])||(int)$row['revision']!==$claim['stop_revision']
            ||!vp3_phone_trip_stop_suggestion_matches_v1($suggestion,$favorite)){
            vp3_phone_sql_v1($pdo,'UPDATE vp3_phone_trip_stops_v1 SET suggestion_json=NULL WHERE trip_ref=?',[$ref]);
            return !$estimate?['unavailable'=>true]:(!empty($estimate['over_detour'])?['over_detour'=>true]:null);
        }
        $suggestion['expires_epoch']=min($now+300,(int)$context['point']['ends_epoch']?:PHP_INT_MAX);
        $review=vp3_phone_trip_stop_build_review_v1($claim,$context,$estimate,$now,'proposed',$suggestion['ref']);
        $review['ref']=bin2hex(random_bytes(16));
        $suggestion['review']=$review;
        vp3_phone_sql_v1($pdo,'UPDATE vp3_phone_trip_stops_v1 SET suggestion_json=? WHERE trip_ref=?',[json_encode($suggestion,JSON_THROW_ON_ERROR),$ref]);
        vp3_phone_trip_control_record_v1($pdo,$d,$claim['hash'],$claim['signature'],$now);
        if(function_exists('notification_create_locked')){
            $detour=(int)ceil($estimate['stop']['detour_seconds']/60);$eta=(int)ceil($estimate['seconds']/60);
            notification_create_locked($owner,'phone_trip_stop_suggestion','Stop suggested by your connected phone',
                $estimate['stop']['name'].' · '.($detour?"+ $detour min detour":'Along the route')." · Estimated arrival in $eta min",
                url('/phone-tracking.php?profile=trip&device_id='.$id.'#phone-trip-stop'),'phone_trip_stop_suggestion');
        }
        return ['stop_suggestion'=>['ref'=>$suggestion['ref'],'expires_epoch'=>$suggestion['expires_epoch']]];
    });
    if($result===null)throw new RuntimeException('The trip changed while calculating the detour.',409);
    if(isset($result['unavailable']))throw new RuntimeException('Could not calculate the detour. Try again shortly.',503);
    if(isset($result['over_detour']))throw new RuntimeException('This stop now exceeds the selected detour limit.',422);
    return $result;
}

function vp3_phone_trip_stop_suggestion_owner_v1(PDO $pdo,int $owner,array $input):array
{
    if($owner<1||function_exists('vp3_participant_scope_v1')&&vp3_participant_scope_v1()!==null)
        throw new RuntimeException('Account owner access required.',403);
    $id=$input['device_id']??null;$ref=$input['trip_ref']??null;$choice=$input['choice']??null;
    $target=$input['target_ref']??null;$request=$input['request_id']??null;
    if(count($input)!==6||!vp3_phone_trip_controls_ref_v1($id)||!vp3_phone_trip_controls_ref_v1($ref)
        ||!in_array($choice,['share_favorite','remove_favorite','dismiss'],true)||!vp3_phone_trip_controls_ref_v1($target)
        ||!is_int($input['destination_revision']??null)||!is_string($request)||!preg_match('/^[A-Za-z0-9_.:-]{12,100}$/D',$request))
        throw new RuntimeException('Choose an action for the current stop suggestion.',422);
    if(!vp3_phone_trip_stop_suggestions_ready_v1($pdo))throw new RuntimeException('Run Database Upgrade to use stop suggestions.',503);
    $hash=hash('sha256',$request);
    $signature=hash('sha256',json_encode(['stop-suggestion-owner',$id,$ref,$choice,$target,$input['destination_revision']],JSON_THROW_ON_ERROR));
    return vp3_phone_transaction_v1($pdo,static function()use($pdo,$owner,$id,$ref,$choice,$target,$hash,$signature,$input):array{
        vp3_phone_account_v1($pdo,$owner,true);
        $d=vp3_phone_row_v1($pdo,$owner,$id);$now=time();
        [,,$controls]=vp3_phone_trip_controls_active_v1($pdo,$d,$ref,$now);
        if(vp3_phone_trip_control_receipt_v1($pdo,$owner,$hash,$signature))
            return ['owner_location'=>vp3_phone_owner_location_view_v1($pdo,$d,$now),'duplicate'=>true];
        if((int)($controls['destination_revision']??0)!==$input['destination_revision'])throw new RuntimeException('The trip destination changed.',409);
        $row=vp3_phone_trip_stop_row_v1($pdo,$ref);
        $suggestion=vp3_phone_trip_stop_suggestion_v1($row,$now);
        if($choice==='dismiss'){
            if(($suggestion['ref']??null)!==$target||empty($suggestion['review']))throw new RuntimeException('This suggestion is no longer pending.',409);
            vp3_phone_sql_v1($pdo,'UPDATE vp3_phone_trip_stops_v1 SET suggestion_json=NULL WHERE trip_ref=?',[$ref]);
        }else{
            if($choice==='share_favorite'){
                $base=vp3_phone_trip_route_base_v1();
                $context=$base?vp3_phone_trip_route_context_v1($pdo,$d,$ref,$base,$now):null;
                $favorite=vp3_phone_trip_stop_favorite_v1($pdo,$owner,$target);
                if(!$context||!empty($row['stop_json'])||!$favorite||vp3_phone_drive_distance_v1($favorite,$context['place'])<75)
                    throw new RuntimeException('Choose a favorite away from the final destination while sharing a live route.',409);
            }elseif(($row['shared_favorite']??null)!==$target){
                throw new RuntimeException('The shared favorite changed. Review the current trip.',409);
            }
            if(!$row)vp3_phone_sql_v1($pdo,'INSERT INTO vp3_phone_trip_stops_v1(trip_ref) VALUES(?)',[$ref]);
            if(($suggestion['kind']??null)==='favorite'&&($choice==='remove_favorite'||$suggestion['source']!==$target))$suggestion=null;
            vp3_phone_sql_v1($pdo,'UPDATE vp3_phone_trip_stops_v1 SET shared_favorite=?,suggestion_json=? WHERE trip_ref=?',
                [$choice==='share_favorite'?$target:null,$suggestion?json_encode($suggestion,JSON_THROW_ON_ERROR):null,$ref]);
        }
        vp3_phone_trip_control_record_v1($pdo,$d,$hash,$signature,$now);
        return ['owner_location'=>vp3_phone_owner_location_view_v1($pdo,$d,$now),'duplicate'=>false];
    });
}

/** Only canonical account places or a current On the Way result can enter a route. */
function vp3_phone_trip_stop_candidate_v1(PDO $pdo,array $d,array $trip,array $point,array $place,string $kind,string $id,int $now):array
{
    if($kind==='errand'){
        require_once __DIR__.'/phone-route-errands-v1.php';
        return vp3_route_errand_candidate_v1($pdo,$d,$trip['trip_ref'],$id,$now);
    }
    if($kind==='favorite'){
        $favorite=vp3_phone_trip_stop_favorite_v1($pdo,(int)$d['owner_user_id'],$id);
        if($favorite)return $favorite;
    }else{
        $drive=vp3_phone_drive_view_v1($pdo,$d,$trip+['destination'=>$place],$point,$now);
        foreach($drive['stops']??[] as $candidate){
            if($candidate['id']!==$id)continue;
            $position=vp3_phone_drive_point_v1($candidate['latitude'],$candidate['longitude']);
            if($position)return ['name'=>$candidate['name'],'history_category'=>$drive['search']['category']??'dinner']+$position
                +(isset($drive['search'])?['detour_limit'=>$drive['search']['detour_minutes']*60]:[]);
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
    $searchRef=$input['search_ref']??null;$boundSearch=array_key_exists('search_ref',$input);
    $queueIndex=$input['queue_index']??null;$removeQueued=array_key_exists('queue_index',$input);
    $compare=$action==='owner_trip_stop_preview';
    if(!vp3_phone_trip_controls_ref_v1($id)||!vp3_phone_trip_controls_ref_v1($ref)||!is_int($revision)||$revision<0
        ||!is_int($destination)||$destination<0||!is_string($request)||!preg_match('/^[A-Za-z0-9_.:-]{12,100}$/D',$request)
        ||($boundSearch&&(!$compare||$kind!=='suggestion'||!is_string($searchRef)||!preg_match('/^[a-f0-9]{64}$/D',$searchRef)))
        ||($removeQueued&&($compare||$preview!==null||!is_int($queueIndex)||$queueIndex<0||$queueIndex>=VP3_PHONE_STOP_MAX_V1-1))
        ||($compare?(count($input)!==($boundSearch?8:7)||!(in_array($kind,['proposed','errand'],true)?vp3_phone_trip_controls_ref_v1($source):vp3_phone_trip_stop_source_valid_v1($kind,$source)))
            :(count($input)!==($removeQueued?7:6)||!array_key_exists('preview_ref',$input)||($preview!==null&&!vp3_phone_trip_controls_ref_v1($preview)))))
        throw new RuntimeException('Choose the active trip and stop.',422);
    if(!vp3_phone_trip_stop_ready_v1($pdo))throw new RuntimeException('Run Database Upgrade to add a trip stop.',503);
    $hash=hash('sha256',$request);
    $signature=hash('sha256',json_encode($removeQueued?[$action,$id,$ref,$revision,$destination,$preview,$queueIndex]:[$action,$id,$ref,$revision,$destination,$preview],JSON_THROW_ON_ERROR));
    $claim=vp3_phone_transaction_v1($pdo,static function()use($pdo,$owner,$id,$ref,$revision,$destination,$compare,$kind,$source,$preview,$hash,$signature,$searchRef,$queueIndex):array{
        vp3_phone_account_v1($pdo,$owner,true);
        $d=vp3_phone_row_v1($pdo,$owner,$id);$now=time();
        [$trip,$share,$controls]=vp3_phone_trip_controls_active_v1($pdo,$d,$ref,$now);
        if(!$compare&&vp3_phone_trip_control_receipt_v1($pdo,$owner,$hash,$signature))
            return ['owner_location'=>vp3_phone_owner_location_view_v1($pdo,$d,$now),'duplicate'=>true];
        $row=vp3_phone_trip_stop_row_v1($pdo,$ref);
        if((int)($row['revision']??0)!==$revision||(int)($controls['destination_revision']??0)!==$destination)
            throw new RuntimeException('The trip changed. Review the current route.',409);
        $base=vp3_phone_trip_route_base_v1();
        $append=!empty($row['stop_json'])&&($compare?in_array($kind,['favorite','errand'],true):$preview!==null)&&array_key_exists('queue_json',$row);
        $context=$base?vp3_phone_trip_route_context_v1($pdo,$d,$ref,$base,$now,$append):null;
        $suggestion=vp3_phone_trip_stop_suggestion_v1($row,$now);
        if($compare){
            if(!$context)throw new RuntimeException('Share a route and wait for fresh GPS to preview the stop.',409);
            if(!empty($row['stop_json'])&&(!$append||count($context['stops'])>=VP3_PHONE_STOP_MAX_V1))
                throw new RuntimeException('Choose a favorite to add another stop, up to three stops at a time.',409);
            if($searchRef!==null&&$searchRef!==vp3_phone_drive_current_search_ref_v1($pdo,$ref))
                throw new RuntimeException('The route search changed. Review the new options.',409);
            if((int)($row['preview_retry']??0)>$now)throw new RuntimeException('Wait a moment before previewing another stop.',429);
            if($kind==='proposed'){
                $favorite=vp3_phone_trip_stop_favorite_v1($pdo,$owner,$row['shared_favorite']??null);
                if(($suggestion['ref']??null)!==$source||empty($suggestion['review'])||!vp3_phone_trip_stop_suggestion_matches_v1($suggestion,$favorite))
                    throw new RuntimeException('This suggestion is no longer pending.',409);
                $stop=$suggestion['stop'];
            }else{
                $stop=vp3_phone_trip_stop_candidate_v1($pdo,$d,$trip,$share,$context['place'],$kind,$source,$now);
            }
            if($searchRef!==null)$stop['detour_limit']??=VP3_DRIVE_MAX_DETOUR_V1;
            if(vp3_phone_drive_distance_v1($stop,$context['place'])<75)
                throw new RuntimeException('This stop is already at the final destination.',422);
            foreach($context['stops'] as $planned)if(vp3_phone_drive_distance_v1($stop,$planned)<75)
                throw new RuntimeException('This stop is already in the itinerary.',409);
            if(!$row)vp3_phone_sql_v1($pdo,'INSERT INTO vp3_phone_trip_stops_v1(trip_ref) VALUES(?)',[$ref]);
            $attempt=bin2hex(random_bytes(16));
            vp3_phone_sql_v1($pdo,'UPDATE vp3_phone_trip_stops_v1 SET preview_ref=?,preview_json=NULL,preview_retry=? WHERE trip_ref=?',[$attempt,$now+6,$ref]);
            return ['attempt'=>$attempt,'credential'=>$d['token_hash'],'base'=>$base,'context'=>$context,'stop'=>$stop,
                'destination_revision'=>$destination,'kind'=>$kind,'source'=>$source,'search_ref'=>$searchRef,'append'=>$append];
        }
        if($preview!==null){
            $review=($suggestion['review']['ref']??null)===$preview?$suggestion['review']
                :((($row['preview_ref']??null)===$preview&&isset($row['preview_json']))?json_decode($row['preview_json'],true):null);
            if(!$context||!$review||$append!==!empty($review['append'])||($append&&count($context['stops'])>=VP3_PHONE_STOP_MAX_V1)
                ||(!$append&&!empty($row['stop_json']))||$review['expires_epoch']<=$now
                ||$review['destination_revision']!==$destination||$review['route_revision']!==(int)($context['route']['sharing_revision']??0)
                ||$review['publisher']!==($context['point']['publisher_ref']??'')
                ||!hash_equals($review['provider_hash'],$context['route']['provider_hash']))
                throw new RuntimeException('Preview the stop again before adding it.',409);
            $stop=$review['stop'];
            if(isset($review['search_ref'])&&($review['search_ref']!==vp3_phone_drive_current_search_ref_v1($pdo,$ref)
                ||vp3_phone_drive_distance_v1($review['origin'],$context['point'])>300))
                throw new RuntimeException('The route search or location changed. Review the current stop.',409);
            if($review['kind']==='errand'){
                $live=vp3_phone_trip_stop_candidate_v1($pdo,$d,$trip,$share,$context['place'],'errand',$review['source'],$now);
                if(!vp3_phone_trip_stop_favorite_matches_v1($live,$stop)||$live['detour_limit']<$stop['detour_seconds']
                    ||vp3_phone_drive_distance_v1($review['origin'],$context['point'])>300)
                    throw new RuntimeException('The errand or route changed. Find errands again.',409);
            }
            if($review['kind']==='favorite'){
                $saved=vp3_phone_trip_stop_candidate_v1($pdo,$d,$trip,$share,$context['place'],'favorite',$review['source'],$now);
                if(!vp3_phone_trip_stop_favorite_matches_v1($saved,$stop))
                    throw new RuntimeException('This favorite changed. Preview it again.',409);
            }
            if($review['kind']==='proposed'){
                $favorite=vp3_phone_trip_stop_favorite_v1($pdo,$owner,$row['shared_favorite']??null);
                if(($suggestion['ref']??null)!==$review['source']||!vp3_phone_trip_stop_suggestion_matches_v1($suggestion,$favorite)
                    ||vp3_phone_drive_distance_v1($review['origin'],$context['point'])>300)
                    throw new RuntimeException('The suggestion or route changed. Review the current stop.',409);
            }
            $sourceRef=$review['kind']==='proposed'?($suggestion['source']??''):$review['source'];
            $stop=vp3_phone_trip_stop_history_add_v1($pdo,$d,$ref,$stop,$sourceRef,$now);
            if($append){
                $queue=vp3_phone_trip_stop_queue_v1($row);$queue[]=$stop;
                vp3_phone_sql_v1($pdo,'UPDATE vp3_phone_trip_stops_v1 SET revision=revision+1,queue_json=?,preview_ref=NULL,preview_json=NULL WHERE trip_ref=?',
                    [json_encode($queue,JSON_THROW_ON_ERROR),$ref]);
                vp3_phone_trip_route_clear_v1($pdo,$ref,true,true);
            }else vp3_phone_trip_stop_change_v1($pdo,$d,$trip,$share,$row,$stop,$now);
        }elseif($queueIndex!==null){
            $queue=vp3_phone_trip_stop_queue_v1($row);
            if(!isset($queue[$queueIndex]))throw new RuntimeException('Review the current list of stops.',409);
            vp3_phone_trip_stop_history_finish_v1($pdo,$queue[$queueIndex]['record_ref']??null,$now,false);
            array_splice($queue,$queueIndex,1);
            vp3_phone_sql_v1($pdo,'UPDATE vp3_phone_trip_stops_v1 SET revision=revision+1,queue_json=?,preview_ref=NULL,preview_json=NULL WHERE trip_ref=?',
                [$queue?json_encode($queue,JSON_THROW_ON_ERROR):null,$ref]);
            vp3_phone_trip_route_clear_v1($pdo,$ref,true,true);
        }else{
            if(empty($row['stop_json']))throw new RuntimeException('There is no stop on this trip.',409);
            vp3_phone_trip_stop_advance_v1($pdo,$d,$trip,$share,$row,$now,!empty(vp3_phone_trip_stop_progress_v1($row)['at_stop']));
        }
        vp3_phone_trip_control_record_v1($pdo,$d,$hash,$signature,$now);
        return ['owner_location'=>vp3_phone_owner_location_view_v1($pdo,$d,$now),'duplicate'=>false];
    });
    if(!$compare)return $claim;
    return vp3_phone_trip_stop_preview_finish_v1($pdo,$owner,$id,$ref,$claim);
}

/** Route comparisons run outside the transaction that authorizes and commits them. */
function vp3_phone_trip_stop_estimate_v1(array $claim):?array
{
    $from=$claim['context']['point'];$to=$claim['context']['place'];$stop=$claim['stop'];
    $direct=vp3_phone_drive_route_v1($claim['base'],$from,$to,true);
    $stops=!empty($claim['append'])?[...$claim['context']['stops'],$stop]:$stop;
    $via=$direct?vp3_phone_drive_route_v1($claim['base'],$from,$to,false,$stops):null;
    if(!$via||!vp3_phone_trip_route_path_matches_v1($via['path'],$from,$to,$stops))return null;
    $stop['detour_seconds']=max(0,(int)ceil($via['seconds']-$direct['seconds']));
    if(isset($stop['detour_limit'])&&$stop['detour_seconds']>$stop['detour_limit'])return ['over_detour'=>true];
    unset($stop['detour_limit']);
    return ['stop'=>$stop,'seconds'=>(int)ceil($via['seconds'])];
}

function vp3_phone_trip_stop_preview_context_v1(PDO $pdo,array $d,string $ref,array $claim,int $now):?array
{
    $context=vp3_phone_trip_route_base_v1()===$claim['base']?vp3_phone_trip_route_context_v1($pdo,$d,$ref,$claim['base'],$now,!empty($claim['append'])):null;
    $controls=vp3_phone_trip_controls_row_v1($pdo,$ref);
    $expected=$claim['context'];
    if(!$context||(int)($controls['destination_revision']??0)!==$claim['destination_revision']
        ||(int)($context['route']['sharing_revision']??0)!==(int)($expected['route']['sharing_revision']??0)
        ||($context['point']['publisher_ref']??'')!==($expected['point']['publisher_ref']??'')
        ||vp3_phone_drive_distance_v1($expected['point'],$context['point'])>300)return null;
    return $context;
}

function vp3_phone_trip_stop_build_review_v1(array $claim,array $context,array $estimate,int $now,string $kind,string $source):array
{
    return ['stop'=>$estimate['stop'],'expires_epoch'=>min($now+60,(int)$context['point']['ends_epoch']?:PHP_INT_MAX),
        'arrival_epoch'=>$now+$estimate['seconds'],'destination_revision'=>$claim['destination_revision'],
        'route_revision'=>(int)($context['route']['sharing_revision']??0),'provider_hash'=>$context['route']['provider_hash'],
        'publisher'=>$context['point']['publisher_ref']??'','kind'=>$kind,'source'=>$source,
        'origin'=>array_intersect_key($claim['context']['point'],['latitude'=>true,'longitude'=>true])];
}

function vp3_phone_trip_stop_preview_view_v1(string $ref,array $review):array
{
    return ['ref'=>$ref,'name'=>$review['stop']['name'],'detour_seconds'=>$review['stop']['detour_seconds'],
        'arrival_epoch'=>$review['arrival_epoch'],'expires_epoch'=>$review['expires_epoch']]
        +(isset($review['stop_count'])?['stop_count'=>$review['stop_count']]:[]);
}

function vp3_phone_trip_stop_preview_finish_v1(PDO $pdo,int $owner,string $id,string $ref,array $claim):array
{
    $estimate=vp3_phone_trip_stop_estimate_v1($claim);
    if(!$estimate)throw new RuntimeException('Could not calculate a route through this stop.',503);
    if(!empty($estimate['over_detour']))throw new RuntimeException('This stop now exceeds the selected detour limit.',422);
    return vp3_phone_transaction_v1($pdo,static function()use($pdo,$owner,$id,$ref,$claim,$estimate):array{
        vp3_phone_account_v1($pdo,$owner,true);
        $d=vp3_phone_row_v1($pdo,$owner,$id);$now=time();
        $row=vp3_phone_trip_stop_row_v1($pdo,$ref);
        $context=vp3_phone_trip_stop_preview_context_v1($pdo,$d,$ref,$claim,$now);
        if(!$context||!hash_equals($d['token_hash'],$claim['credential'])||($row['preview_ref']??null)!==$claim['attempt']
            ||!empty($claim['append'])!==($row['stop_json']!==null))
            throw new RuntimeException('The trip changed while calculating the detour. Preview it again.',409);
        $review=vp3_phone_trip_stop_build_review_v1($claim,$context,$estimate,$now,$claim['kind'],$claim['source']);
        if(!empty($claim['append'])){$review['append']=true;$review['stop_count']=count($context['stops'])+1;}
        if(isset($claim['search_ref'])){
            if($claim['search_ref']!==vp3_phone_drive_current_search_ref_v1($pdo,$ref))
                throw new RuntimeException('The route search changed. Review the new options.',409);
            $review['search_ref']=$claim['search_ref'];
        }
        if($claim['kind']==='proposed'){
            $suggestion=vp3_phone_trip_stop_suggestion_v1($row,$now);
            $favorite=vp3_phone_trip_stop_favorite_v1($pdo,$owner,$row['shared_favorite']??null);
            if(($suggestion['ref']??null)!==$claim['source']||!vp3_phone_trip_stop_suggestion_matches_v1($suggestion,$favorite))
                throw new RuntimeException('This suggestion is no longer pending.',409);
            $review['expires_epoch']=min($review['expires_epoch'],$suggestion['expires_epoch']);
            $review['ref']=$claim['attempt'];
            $suggestion['review']=$review;
            vp3_phone_sql_v1($pdo,'UPDATE vp3_phone_trip_stops_v1 SET suggestion_json=? WHERE trip_ref=?',[json_encode($suggestion,JSON_THROW_ON_ERROR),$ref]);
            return ['stop_preview'=>vp3_phone_trip_stop_preview_view_v1($review['ref'],$review)];
        }
        vp3_phone_sql_v1($pdo,'UPDATE vp3_phone_trip_stops_v1 SET preview_json=? WHERE trip_ref=?',[json_encode($review,JSON_THROW_ON_ERROR),$ref]);
        return ['stop_preview'=>vp3_phone_trip_stop_preview_view_v1($claim['attempt'],$review)];
    });
}
