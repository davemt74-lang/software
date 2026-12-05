<?php
declare(strict_types=1);

require_once __DIR__.'/phone-drive-places-v1.php';
require_once __DIR__.'/phone-trip-eta-alerts-v1.php';

const VP3_PHONE_ROUTE_REFRESH_V1 = 30;
const VP3_PHONE_ROUTE_FRESH_V1 = 90;
const VP3_PHONE_ROUTE_DETOUR_FIXES_V1 = 3;

function vp3_phone_trip_route_install_v1(PDO $pdo,string $options):void
{
    $pdo->exec("CREATE TABLE IF NOT EXISTS vp3_phone_trip_routes_v1 (
        trip_ref CHAR(32) NOT NULL PRIMARY KEY, provider_hash CHAR(64) NOT NULL,
        attempt_ref CHAR(32) NULL, retry_epoch BIGINT NOT NULL DEFAULT 0,
        checked_epoch BIGINT NOT NULL DEFAULT 0, arrival_epoch BIGINT NOT NULL DEFAULT 0,
        path_json MEDIUMTEXT NULL, off_route_fixes INT NOT NULL DEFAULT 0,
        sharing_enabled SMALLINT NOT NULL DEFAULT 1, sharing_revision BIGINT NOT NULL DEFAULT 0,
        eta_alert_enabled SMALLINT NOT NULL DEFAULT 0, eta_alert_baseline BIGINT NOT NULL DEFAULT 0,
        eta_alert_candidate SMALLINT NOT NULL DEFAULT 0, eta_alert_last_epoch BIGINT NOT NULL DEFAULT 0, eta_alert_ref CHAR(32) NULL,
        FOREIGN KEY(trip_ref) REFERENCES vp3_phone_owner_trips_v1(trip_ref) ON DELETE CASCADE
    )".$options);
    foreach(['path_json'=>'MEDIUMTEXT NULL','off_route_fixes'=>'INT NOT NULL DEFAULT 0',
             'sharing_enabled'=>'SMALLINT NOT NULL DEFAULT 1','sharing_revision'=>'BIGINT NOT NULL DEFAULT 0',
             'eta_alert_enabled'=>'SMALLINT NOT NULL DEFAULT 0','eta_alert_baseline'=>'BIGINT NOT NULL DEFAULT 0',
             'eta_alert_candidate'=>'SMALLINT NOT NULL DEFAULT 0','eta_alert_last_epoch'=>'BIGINT NOT NULL DEFAULT 0',
             'eta_alert_ref'=>'CHAR(32) NULL'] as $column=>$definition){
        if(schema_metadata_column_exists($pdo,'vp3_phone_trip_routes_v1',$column))continue;
        try{$pdo->exec("ALTER TABLE vp3_phone_trip_routes_v1 ADD COLUMN $column $definition");}
        catch(PDOException $error){
            if(!schema_metadata_column_exists($pdo,'vp3_phone_trip_routes_v1',$column))throw $error;
        }
    }
}

function vp3_phone_trip_route_base_v1():?string
{
    if(!function_exists('curl_init'))return null;
    $env=getenv('VP3_PHONE_ROUTE_OSRM_URL');
    $base=trim((string)($env!==false?$env:(function_exists('site_config')?site_config('phone_route_osrm_url',''):'')));
    if(!preg_match('~^https?://(?:[A-Za-z0-9.-]+|\[::1\])(?::[0-9]{1,5})?(?:/[A-Za-z0-9_./-]*)?$~D',$base))return null;
    $parts=parse_url($base);
    if(!$parts||($parts['scheme']!=='https'&&!in_array($parts['host'],['127.0.0.1','[::1]'],true)))return null;
    return rtrim($base,'/');
}

function vp3_phone_trip_route_ready_v1(PDO $pdo):bool
{
    return vp3_phone_trip_route_base_v1()!==null&&schema_metadata_table_exists($pdo,'vp3_phone_trip_routes_v1');
}

function vp3_phone_trip_route_controls_ready_v1(PDO $pdo):bool
{
    return schema_metadata_column_exists($pdo,'vp3_phone_trip_routes_v1','sharing_enabled')
        &&schema_metadata_column_exists($pdo,'vp3_phone_trip_routes_v1','sharing_revision');
}

function vp3_phone_trip_route_enabled_v1(?array $route):bool
{
    return $route!==null&&(int)($route['sharing_enabled']??1)===1;
}

function vp3_phone_trip_route_clear_v1(PDO $pdo,string $tripRef,bool $pause=false,bool $keepEtaBaseline=false):void
{
    if(!schema_metadata_table_exists($pdo,'vp3_phone_trip_routes_v1'))return;
    $sql=$pause?'UPDATE vp3_phone_trip_routes_v1 SET attempt_ref=NULL,checked_epoch=0,arrival_epoch=0':'DELETE FROM vp3_phone_trip_routes_v1';
    if($pause&&schema_metadata_column_exists($pdo,'vp3_phone_trip_routes_v1','path_json'))$sql.=',path_json=NULL';
    if($pause&&schema_metadata_column_exists($pdo,'vp3_phone_trip_routes_v1','off_route_fixes'))$sql.=',off_route_fixes=0';
    if($pause&&vp3_phone_trip_eta_alert_ready_v1($pdo)){
        $sql.=',eta_alert_candidate=0,eta_alert_ref=NULL';
        if(!$keepEtaBaseline)$sql.=',eta_alert_baseline=0';
    }
    vp3_phone_sql_v1($pdo,$sql.' WHERE trip_ref=?',[$tripRef]);
}

function vp3_phone_trip_route_row_v1(PDO $pdo,string $tripRef):?array
{
    if(!schema_metadata_table_exists($pdo,'vp3_phone_trip_routes_v1'))return null;
    $query=vp3_phone_sql_v1($pdo,'SELECT * FROM vp3_phone_trip_routes_v1 WHERE trip_ref=?',[$tripRef]);
    $row=$query->fetch(PDO::FETCH_ASSOC);
    $query->closeCursor();
    return $row?:null;
}

function vp3_phone_trip_route_inputs_v1(array $d,array $point,array $place,int $now):bool
{
    return (int)$point['updated_epoch']>=$now-VP3_PHONE_OWNER_LOCATION_FRESH_V1
        &&vp3_phone_owner_arrival_inputs_v1($d,$point,$now,$place);
}

/** Project the last accurate fix onto the nearest road segment for the remaining route. */
function vp3_phone_trip_route_match_v1(array $path,array $point):array
{
    $longitudeDelta=static fn(float $a,float $b):float=>fmod($a-$b+540,360)-180;
    $longitudeScale=111195*cos(deg2rad((float)$point['latitude']));
    $nearest=['metres'=>INF,'segment'=>0,'point'=>$path[0]];
    for($i=1;$i<count($path);$i++){
        [$lat,$lon]=$path[$i-1];
        [$nextLat,$nextLon]=$path[$i];
        $x=$longitudeDelta($lon,(float)$point['longitude'])*$longitudeScale;
        $y=($lat-(float)$point['latitude'])*111195;
        $dlon=$longitudeDelta($nextLon,$lon);
        $dx=$dlon*$longitudeScale;
        $dy=($nextLat-$lat)*111195;
        $lengthSquared=$dx*$dx+$dy*$dy;
        $fraction=$lengthSquared>0?max(0,min(1,-($x*$dx+$y*$dy)/$lengthSquared)):0;
        $metres=hypot($x+$dx*$fraction,$y+$dy*$fraction);
        if($metres<$nearest['metres']){
            $projectedLon=fmod($lon+$dlon*$fraction+540,360)-180;
            $nearest=['metres'=>$metres,'segment'=>$i,'point'=>[round($lat+($nextLat-$lat)*$fraction,5),round($projectedLon,5)]];
        }
    }
    return $nearest;
}

function vp3_phone_trip_route_path_v1(array $route):array
{
    $path=isset($route['path_json'])?json_decode($route['path_json'],true):null;
    return is_array($path)&&count($path)>=2?$path:[];
}

function vp3_phone_trip_route_path_matches_v1(array $path,array $from,array $to,?array $via=null):bool
{
    if(!$path||vp3_phone_drive_distance_v1($path[0],$from)>175||vp3_phone_drive_distance_v1($path[count($path)-1],$to)>175)return false;
    if(!$via)return true;
    $positions=array_map(static fn(array $p):array=>[$p['latitude'],$p['longitude']],$path);
    if(!array_is_list($via))return vp3_phone_trip_route_match_v1($positions,$via)['metres']<=175;
    $index=0;
    foreach($via as $stop){
        // Keep the next search on the remaining line, starting at the projected stop.
        $found=false;
        for(;$index<count($positions)-1;$index++){
            $hit=vp3_phone_trip_route_match_v1([$positions[$index],$positions[$index+1]],$stop);
            if($hit['metres']>175)continue;
            $positions[$index]=$hit['point'];$found=true;break;
        }
        if(!$found)return false;
    }
    return true;
}

/** Only distinct, accurate owner fixes count toward a detour. The normal provider throttle still applies. */
function vp3_phone_trip_route_track_v1(PDO $pdo,array $d,array $previous,array $point,int $now):void
{
    if((int)$point['fix_at']<=(int)$previous['fix_at']||!vp3_phone_owner_trip_ready_v1($pdo))return;
    $trip=vp3_phone_owner_trip_row_v1($pdo,$d);
    if(!$trip||$trip['share_ref']!==$point['share_ref']||!hash_equals($trip['credential_hash'],$d['token_hash'])
        ||!in_array($trip['state'],['on_my_way','nearby'],true))return;
    $route=vp3_phone_trip_route_row_v1($pdo,$trip['trip_ref']);
    if($route&&(int)$point['fix_at']-(int)$previous['fix_at']>VP3_PHONE_OWNER_LOCATION_FRESH_V1){
        vp3_phone_trip_route_clear_v1($pdo,$trip['trip_ref'],true,true);
        return;
    }
    if(!isset($route['off_route_fixes'])||!($path=vp3_phone_trip_route_path_v1($route)))return;
    $previousCount=(int)$route['off_route_fixes'];
    $accurate=(float)$point['accuracy']<=50&&(int)$point['fix_at']>$now-VP3_PHONE_OWNER_LOCATION_FRESH_V1;
    $offRoute=$accurate&&vp3_phone_trip_route_match_v1($path,$point)['metres']>100+(float)$point['accuracy'];
    $consecutive=(int)$point['fix_at']-(int)$previous['fix_at']<=VP3_PHONE_OWNER_LOCATION_FRESH_V1?$previousCount:0;
    $count=$offRoute?$consecutive+1:0;
    if($count>=VP3_PHONE_ROUTE_DETOUR_FIXES_V1){
        vp3_phone_sql_v1($pdo,'UPDATE vp3_phone_trip_routes_v1 SET off_route_fixes=?,path_json=NULL,attempt_ref=NULL,checked_epoch=0,arrival_epoch=0 WHERE trip_ref=?',
            [$count,$trip['trip_ref']]);
    }elseif($count!==$previousCount){
        vp3_phone_sql_v1($pdo,'UPDATE vp3_phone_trip_routes_v1 SET off_route_fixes=? WHERE trip_ref=?',[$count,$trip['trip_ref']]);
    }
}

function vp3_phone_trip_route_view_v1(PDO $pdo,array $d,array $trip,array $point,int $now):array
{
    if($trip['share_ref']!==$point['share_ref']||!in_array($trip['state'],['on_my_way','nearby'],true))return [];
    $place=$trip['destination']??[];
    $route=vp3_phone_trip_route_row_v1($pdo,$trip['trip_ref']);
    $base=vp3_phone_trip_route_base_v1();
    $saved=isset($place['latitude'])&&empty($place['pickup']);
    $enabled=vp3_phone_trip_route_enabled_v1($route);
    $stopProgress=$enabled?vp3_phone_trip_stop_progress_v1(vp3_phone_trip_stop_row_v1($pdo,$trip['trip_ref'])):[];
    $atStop=!empty($stopProgress['at_stop']);
    $canRefresh=$saved&&$enabled&&$base!==null&&hash_equals($route['provider_hash'],hash('sha256',$base))
        &&!$atStop&&vp3_phone_trip_route_inputs_v1($d,$point,$place,$now);
    $view=[];
    if(vp3_phone_trip_route_controls_ready_v1($pdo)){
        $view['route_sharing']=['enabled'=>$enabled,'revision'=>(int)($route['sharing_revision']??0),
            'can_enable'=>$saved&&(float)$place['accuracy']<=50&&$base!==null];
    }
    if($enabled&&isset($view['route_sharing'])&&vp3_phone_trip_eta_alert_ready_v1($pdo)){
        $configured=$saved&&$base!==null&&hash_equals($route['provider_hash'],hash('sha256',$base));
        $view['route_sharing']['eta_alerts']=['enabled'=>!empty($route['eta_alert_enabled']),'can_enable'=>$configured];
        if(!empty($route['eta_alert_enabled'])&&$canRefresh)
            $view['route_sharing']['eta_alerts']['refresh_epoch']=(int)$route['retry_epoch'];
    }
    if($saved&&$enabled){
        $view['route_eta']=$atStop?['status'=>'at_stop']:vp3_phone_trip_route_estimate_view_v1($d,$point,$place,$route,$base,$now);
        if($canRefresh&&vp3_phone_trip_stop_resume_pending_v1($stopProgress,$now))
            $view['route_eta']['departure_refresh_epoch']=(int)$route['retry_epoch'];
        if($canRefresh&&vp3_phone_trip_guest_row_v1($pdo,$trip['trip_ref'],$now))
            $view['route_eta']['guest_refresh_epoch']=(int)$route['retry_epoch'];
    }
    return $view;
}

function vp3_phone_trip_route_estimate_view_v1(array $d,array $point,array $place,array $route,?string $base,int $now):array
{
    if(!$base||!hash_equals($route['provider_hash'],hash('sha256',$base)))return ['status'=>'unavailable'];
    if(!vp3_phone_trip_route_inputs_v1($d,$point,$place,$now))return ['status'=>'waiting_location'];
    $retry=(int)$route['retry_epoch'];
    $arrival=(int)$route['arrival_epoch'];
    $valid=(int)$route['checked_epoch']+VP3_PHONE_ROUTE_FRESH_V1;
    if($arrival>$now&&$valid>$now){
        $view=['status'=>'estimated','arrival_epoch'=>$arrival,'valid_until'=>min($valid,$arrival),'retry_epoch'=>$retry];
        if($path=vp3_phone_trip_route_path_v1($route)){
            $match=vp3_phone_trip_route_match_v1($path,$point);
            $view['path']=$match['metres']<=100+(float)$point['accuracy']
                ?array_merge([$match['point']],array_slice($path,$match['segment'])):$path;
        }
        return $view;
    }
    if((int)($route['off_route_fixes']??0)>=VP3_PHONE_ROUTE_DETOUR_FIXES_V1)return ['status'=>'rerouting','retry_epoch'=>$retry];
    return ['status'=>$retry>$now&&$route['attempt_ref']===null?'unavailable':'updating','retry_epoch'=>$retry];
}

/** Canonical inputs are read under the same owner lock as GPS and trip writes. */
function vp3_phone_trip_route_context_v1(PDO $pdo,array $d,string $tripRef,string $base,int $now,bool $planWhileParked=false):?array
{
    if(!vp3_phone_owner_trip_ready_v1($pdo)||!vp3_phone_owner_location_ready_v1($pdo))return null;
    $trip=vp3_phone_owner_trip_row_v1($pdo,$d);
    if(!$trip||$trip['trip_ref']!==$tripRef||!hash_equals($trip['credential_hash'],$d['token_hash'])
        ||empty($trip['destination_place_id'])||!in_array($trip['state'],['on_my_way','nearby'],true))return null;
    $route=vp3_phone_trip_route_row_v1($pdo,$tripRef);
    if(!vp3_phone_trip_route_enabled_v1($route)||!hash_equals($route['provider_hash'],hash('sha256',$base)))return null;
    $point=vp3_phone_owner_location_row_v1($pdo,$d);
    $place=vp3_phone_trip_destination_v1($pdo,(int)$d['owner_user_id'],$trip['destination_place_id']);
    if(!$point||$point['share_ref']!==$trip['share_ref']||!$place||!vp3_phone_trip_route_inputs_v1($d,$point,$place,$now))return null;
    $stopRow=vp3_phone_trip_stop_row_v1($pdo,$tripRef);
    $progress=vp3_phone_trip_stop_progress_v1($stopRow);
    if(!$planWhileParked&&!empty($progress['at_stop']))return null;
    return ['route'=>$route,'point'=>$point,'place'=>$place,'trip'=>$trip,
        'stop'=>vp3_phone_trip_stop_coordinates_v1($stopRow),'stops'=>vp3_phone_trip_stop_itinerary_v1($stopRow),'stop_progress'=>$progress];
}

/** Revisions fence stale tabs. Exact retries preserve the result without reapplying consent. */
function vp3_phone_trip_route_owner_v1(PDO $pdo,int $owner,array $input,bool $etaAlerts=false):array
{
    if($owner<1||function_exists('vp3_participant_scope_v1')&&vp3_participant_scope_v1()!==null)
        throw new RuntimeException('Account owner access required.',403);
    $device=$input['device_id']??null;
    $ref=$input['trip_ref']??null;
    $enabled=$input['enabled']??null;
    $destinationRevision=$input['destination_revision']??null;
    $revision=$input['route_revision']??null;
    $request=$input['request_id']??null;
    if(count($input)!==6||!vp3_phone_trip_controls_ref_v1($device)||!vp3_phone_trip_controls_ref_v1($ref)
        ||!is_bool($enabled)||!is_int($revision)||$revision<0||!is_int($destinationRevision)||$destinationRevision<0
        ||!is_string($request)||!preg_match('/^[A-Za-z0-9_.:-]{12,100}$/D',$request))
        throw new RuntimeException('Choose a route sharing setting for the active trip.',422);
    $hash=hash('sha256',$request);
    $signature=hash('sha256',json_encode([$etaAlerts?'eta_alerts':'route_sharing',$device,$ref,$enabled,$revision,$destinationRevision],JSON_THROW_ON_ERROR));
    return vp3_phone_transaction_v1($pdo,static function()use($pdo,$owner,$device,$ref,$enabled,$revision,$destinationRevision,$hash,$signature,$etaAlerts):array{
        vp3_phone_account_v1($pdo,$owner,true);
        $d=vp3_phone_row_v1($pdo,$owner,$device);
        $now=time();
        [$trip,,$controls]=vp3_phone_trip_controls_active_v1($pdo,$d,$ref,$now);
        if(!vp3_phone_trip_route_controls_ready_v1($pdo))throw new RuntimeException('Run Database Upgrade to manage live route sharing.',503);
        if(vp3_phone_trip_control_receipt_v1($pdo,$owner,$hash,$signature))
            return ['owner_location'=>vp3_phone_owner_location_view_v1($pdo,$d,$now),'duplicate'=>true];
        $route=vp3_phone_trip_route_row_v1($pdo,$ref);
        if((int)($route['sharing_revision']??0)!==$revision||(int)($controls['destination_revision']??0)!==$destinationRevision)
            throw new RuntimeException('The trip route changed. Review the current settings.',409);
        if($etaAlerts){
            if(!vp3_phone_trip_eta_alert_ready_v1($pdo))throw new RuntimeException('Run Database Upgrade to use ETA change alerts.',503);
            if(!vp3_phone_trip_route_enabled_v1($route))throw new RuntimeException('Share a route before enabling ETA change alerts.',409);
            if($enabled){
                $place=vp3_phone_trip_target_v1($pdo,$d,$trip,$controls);
                $base=vp3_phone_trip_route_base_v1();
                if(!isset($place['latitude'])||!empty($place['pickup'])||(float)$place['accuracy']>50)
                    throw new RuntimeException('Choose an accurate saved destination to send ETA alerts.',422);
                if(!$base||!hash_equals($route['provider_hash'],hash('sha256',$base)))
                    throw new RuntimeException('The driving route service is unavailable.',503);
            }
            if($enabled!==!empty($route['eta_alert_enabled'])){
                vp3_phone_sql_v1($pdo,'UPDATE vp3_phone_trip_routes_v1 SET eta_alert_enabled=?,sharing_revision=?,eta_alert_baseline=0,eta_alert_candidate=0,eta_alert_ref=NULL WHERE trip_ref=?',
                    [$enabled?1:0,$revision+1,$ref]);
            }
        }elseif($enabled!==vp3_phone_trip_route_enabled_v1($route)){
            if($enabled){
                $place=vp3_phone_trip_target_v1($pdo,$d,$trip,$controls);
                if(!isset($place['latitude'])||!empty($place['pickup'])||(float)$place['accuracy']>50)
                    throw new RuntimeException('Choose an accurate saved destination to share its route.',422);
                $base=vp3_phone_trip_route_base_v1();
                if($base===null)throw new RuntimeException('The driving route service is unavailable.',503);
                $provider=hash('sha256',$base);
                if($route){
                    vp3_phone_sql_v1($pdo,'UPDATE vp3_phone_trip_routes_v1 SET sharing_enabled=1,sharing_revision=?,provider_hash=? WHERE trip_ref=?',
                        [$revision+1,$provider,$ref]);
                }else{
                    vp3_phone_sql_v1($pdo,'INSERT INTO vp3_phone_trip_routes_v1(trip_ref,provider_hash,sharing_revision) VALUES(?,?,?)',
                        [$ref,$provider,$revision+1]);
                }
            }else{
                vp3_phone_trip_guest_clear_v1($pdo,$ref);
                vp3_phone_trip_route_clear_v1($pdo,$ref,true);
                if(vp3_phone_trip_stop_active_v1($pdo,$ref))vp3_phone_drive_clear_v1($pdo,$ref);
                vp3_phone_trip_stop_clear_v1($pdo,$ref);
                $alerts=vp3_phone_trip_eta_alert_ready_v1($pdo)?',eta_alert_enabled=0':'';
                vp3_phone_sql_v1($pdo,'UPDATE vp3_phone_trip_routes_v1 SET sharing_enabled=0,sharing_revision=?'.$alerts.' WHERE trip_ref=?',[$revision+1,$ref]);
            }
        }
        vp3_phone_trip_control_record_v1($pdo,$d,$hash,$signature,$now);
        return ['owner_location'=>vp3_phone_owner_location_view_v1($pdo,$d,$now),'duplicate'=>false];
    });
}

/** An active owner GPS publisher can refresh an explicitly opted-in route without a recipient browser. */
function vp3_phone_trip_route_owner_refresh_v1(PDO $pdo,int $owner,array $input):array
{
    if($owner<1||function_exists('vp3_participant_scope_v1')&&vp3_participant_scope_v1()!==null)
        throw new RuntimeException('Account owner access required.',403);
    $id=$input['device_id']??null;
    $tripRef=$input['trip_ref']??null;
    $shareRef=$input['share_ref']??null;
    $publisher=$input['publisher_ref']??null;
    if(count($input)!==4||!vp3_phone_trip_controls_ref_v1($id)||!vp3_phone_trip_controls_ref_v1($tripRef)
        ||!vp3_phone_trip_controls_ref_v1($shareRef)||($publisher!==''&&!vp3_phone_trip_controls_ref_v1($publisher)))
        throw new RuntimeException('Choose the active trip.',422);
    $result=vp3_phone_transaction_v1($pdo,static function()use($pdo,$owner,$id,$tripRef,$shareRef,$publisher):array{
        vp3_phone_account_v1($pdo,$owner,true);
        $d=vp3_phone_row_v1($pdo,$owner,$id);
        $now=time();
        $base=vp3_phone_trip_route_base_v1();
        $context=$base?vp3_phone_trip_route_context_v1($pdo,$d,$tripRef,$base,$now):null;
        if(!$context||$context['point']['share_ref']!==$shareRef||($context['point']['publisher_ref']??'')!==$publisher)return [];
        $alerts=!empty($context['route']['eta_alert_enabled'])&&vp3_phone_trip_eta_alert_ready_v1($pdo);
        if(!$context['stop']&&!$alerts&&!vp3_phone_trip_stop_resume_pending_v1($context['stop_progress'],$now)
            &&!vp3_phone_trip_guest_row_v1($pdo,$tripRef,$now))return [];
        $claim=vp3_phone_trip_route_lease_v1($pdo,$d,$context,$base,$now);
        return $claim?['claim'=>$claim,'credential_hash'=>$d['token_hash']]:[];
    });
    if(!$result)return ['refreshed'=>false];
    vp3_phone_trip_route_fetch_v1($pdo,$result['claim'],$result['credential_hash']);
    return ['refreshed'=>true];
}

function vp3_phone_trip_route_claim_v1(PDO $pdo,array $d,array $input,int $now):?array
{
    $tripRef=$input['trip_ref']??null;
    if(count($input)!==1||!is_string($tripRef)||!preg_match('/^[a-f0-9]{32}$/D',$tripRef))throw new RuntimeException('Choose the active trip.',422);
    $base=vp3_phone_trip_route_base_v1();
    $context=$base?vp3_phone_trip_route_context_v1($pdo,$d,$tripRef,$base,$now):null;
    return $context?vp3_phone_trip_route_lease_v1($pdo,$d,$context,$base,$now):null;
}

function vp3_phone_trip_route_lease_v1(PDO $pdo,array $d,array $context,string $base,int $now):?array
{
    if((int)$context['route']['retry_epoch']>$now)return null;
    $tripRef=$context['trip']['trip_ref'];
    $attempt=bin2hex(random_bytes(16));
    vp3_phone_sql_v1($pdo,'UPDATE vp3_phone_trip_routes_v1 SET attempt_ref=?,retry_epoch=? WHERE trip_ref=?',[$attempt,$now+VP3_PHONE_ROUTE_REFRESH_V1,$tripRef]);
    return ['trip_ref'=>$tripRef,'attempt_ref'=>$attempt,'base'=>$base,'owner'=>(int)$d['owner_user_id'],'device_id'=>$d['id'],
        'point'=>$context['point'],'place'=>$context['place'],'stop'=>$context['stop'],'stops'=>$context['stops']];
}

function vp3_phone_trip_route_fetch_v1(PDO $pdo,array $claim,string $credentialHash):void
{
    $stops=$claim['stops']??$claim['stop'];
    $estimate=vp3_phone_drive_route_v1($claim['base'],$claim['point'],$claim['place'],!$stops,$stops);
    vp3_phone_trip_route_finish_v1($pdo,$claim,$credentialHash,$estimate);
}

/** The network call holds no database transaction. Revalidate before saving it. */
function vp3_phone_trip_route_finish_v1(PDO $pdo,array $claim,string $credentialHash,?array $estimate,?int $clock=null):void
{
    vp3_phone_transaction_v1($pdo,static function()use($pdo,$claim,$credentialHash,$estimate,$clock):array{
        if(vp3_phone_authorized_owner_v1($pdo,$claim['owner'],true)===null)return [];
        $d=vp3_phone_row_v1($pdo,$claim['owner'],$claim['device_id']);
        $now=$clock??time();
        if(!hash_equals($d['token_hash'],$credentialHash)||vp3_phone_trip_route_base_v1()!==$claim['base'])return [];
        $context=vp3_phone_trip_route_context_v1($pdo,$d,$claim['trip_ref'],$claim['base'],$now);
        if(($context['route']['attempt_ref']??null)!==$claim['attempt_ref'])return [];
        $route=$context['route'];
        $moved=vp3_phone_owner_arrival_distance_v1((float)$claim['point']['latitude'],(float)$claim['point']['longitude'],
            (float)$context['point']['latitude'],(float)$context['point']['longitude']);
        $path=$estimate['path']??[];
        $matchesEndpoints=vp3_phone_trip_route_path_matches_v1($path,$claim['point'],$claim['place'],$claim['stops']??$claim['stop']??null);
        $accepted=$estimate!==null&&$moved<=150&&(!$claim['stop']||$matchesEndpoints);
        $sql='UPDATE vp3_phone_trip_routes_v1 SET attempt_ref=NULL';
        $values=[];
        if($accepted){
            $sql.=',checked_epoch=?,arrival_epoch=?';
            $arrival=$now+max(1,(int)ceil($estimate['seconds']));
            $values=[$now,$arrival];
            if(array_key_exists('path_json',$route)){
                $sql.=',path_json=?';
                $values[]=$matchesEndpoints
                    ?json_encode(array_map(static fn(array $p):array=>[round($p['latitude'],5),round($p['longitude'],5)],$path),JSON_THROW_ON_ERROR):null;
            }
            if(isset($route['off_route_fixes']))$sql.=',off_route_fixes=0';
        }elseif(!empty($route['eta_alert_candidate']))$sql.=',eta_alert_candidate=0';
        $values[]=$claim['trip_ref'];
        vp3_phone_sql_v1($pdo,$sql.' WHERE trip_ref=?',$values);
        if($accepted){
            if(isset($context['stop_progress']['resume_epoch']))vp3_phone_trip_stop_progress_write_v1($pdo,$claim['trip_ref'],[]);
            vp3_phone_trip_eta_alert_observe_v1($pdo,$d,$context,$arrival,$now);
        }
        return [];
    });
}
