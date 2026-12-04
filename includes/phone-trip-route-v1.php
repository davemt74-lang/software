<?php
declare(strict_types=1);

require_once __DIR__.'/phone-drive-places-v1.php';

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
        FOREIGN KEY(trip_ref) REFERENCES vp3_phone_owner_trips_v1(trip_ref) ON DELETE CASCADE
    )".$options);
    foreach(['path_json'=>'MEDIUMTEXT NULL','off_route_fixes'=>'INT NOT NULL DEFAULT 0'] as $column=>$definition){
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

function vp3_phone_trip_route_clear_v1(PDO $pdo,string $tripRef,bool $pause=false):void
{
    if(!schema_metadata_table_exists($pdo,'vp3_phone_trip_routes_v1'))return;
    $sql=$pause?'UPDATE vp3_phone_trip_routes_v1 SET attempt_ref=NULL,checked_epoch=0,arrival_epoch=0':'DELETE FROM vp3_phone_trip_routes_v1';
    if($pause&&schema_metadata_column_exists($pdo,'vp3_phone_trip_routes_v1','path_json'))$sql.=',path_json=NULL';
    if($pause&&schema_metadata_column_exists($pdo,'vp3_phone_trip_routes_v1','off_route_fixes'))$sql.=',off_route_fixes=0';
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

/** Only distinct, accurate owner fixes count toward a detour. The normal provider throttle still applies. */
function vp3_phone_trip_route_track_v1(PDO $pdo,array $d,array $previous,array $point,int $now):void
{
    if((int)$point['fix_at']<=(int)$previous['fix_at']||!vp3_phone_owner_trip_ready_v1($pdo))return;
    $trip=vp3_phone_owner_trip_row_v1($pdo,$d);
    if(!$trip||$trip['share_ref']!==$point['share_ref']||!hash_equals($trip['credential_hash'],$d['token_hash'])
        ||!in_array($trip['state'],['on_my_way','nearby'],true))return;
    $route=vp3_phone_trip_route_row_v1($pdo,$trip['trip_ref']);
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

function vp3_phone_trip_route_view_v1(PDO $pdo,array $d,array $trip,array $point,int $now):?array
{
    $place=$trip['destination']??null;
    if(!isset($place['latitude'])||!empty($place['pickup'])||$trip['share_ref']!==$point['share_ref']||!in_array($trip['state'],['on_my_way','nearby'],true))return null;
    $route=vp3_phone_trip_route_row_v1($pdo,$trip['trip_ref']);
    if(!$route)return null;
    $base=vp3_phone_trip_route_base_v1();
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
function vp3_phone_trip_route_context_v1(PDO $pdo,array $d,string $tripRef,string $base,int $now):?array
{
    if(!vp3_phone_owner_trip_ready_v1($pdo)||!vp3_phone_owner_location_ready_v1($pdo))return null;
    $trip=vp3_phone_owner_trip_row_v1($pdo,$d);
    if(!$trip||$trip['trip_ref']!==$tripRef||!hash_equals($trip['credential_hash'],$d['token_hash'])
        ||empty($trip['destination_place_id'])||!in_array($trip['state'],['on_my_way','nearby'],true))return null;
    $route=vp3_phone_trip_route_row_v1($pdo,$tripRef);
    if(!$route||!hash_equals($route['provider_hash'],hash('sha256',$base)))return null;
    $point=vp3_phone_owner_location_row_v1($pdo,$d);
    $place=vp3_phone_trip_destination_v1($pdo,(int)$d['owner_user_id'],$trip['destination_place_id']);
    if(!$point||$point['share_ref']!==$trip['share_ref']||!$place||!vp3_phone_trip_route_inputs_v1($d,$point,$place,$now))return null;
    return ['route'=>$route,'point'=>$point,'place'=>$place];
}

function vp3_phone_trip_route_claim_v1(PDO $pdo,array $d,array $input,int $now):?array
{
    $tripRef=$input['trip_ref']??null;
    if(count($input)!==1||!is_string($tripRef)||!preg_match('/^[a-f0-9]{32}$/D',$tripRef))throw new RuntimeException('Choose the active trip.',422);
    $base=vp3_phone_trip_route_base_v1();
    $context=$base?vp3_phone_trip_route_context_v1($pdo,$d,$tripRef,$base,$now):null;
    if(!$context||(int)$context['route']['retry_epoch']>$now)return null;
    $attempt=bin2hex(random_bytes(16));
    vp3_phone_sql_v1($pdo,'UPDATE vp3_phone_trip_routes_v1 SET attempt_ref=?,retry_epoch=? WHERE trip_ref=?',[$attempt,$now+VP3_PHONE_ROUTE_REFRESH_V1,$tripRef]);
    return ['trip_ref'=>$tripRef,'attempt_ref'=>$attempt,'base'=>$base,'owner'=>(int)$d['owner_user_id'],'device_id'=>$d['id'],
        'point'=>$context['point'],'place'=>$context['place']];
}

/** The network call holds no database transaction. Revalidate before saving it. */
function vp3_phone_trip_route_finish_v1(PDO $pdo,array $claim,string $credentialHash,?array $estimate):void
{
    vp3_phone_transaction_v1($pdo,static function()use($pdo,$claim,$credentialHash,$estimate):array{
        if(vp3_phone_authorized_owner_v1($pdo,$claim['owner'],true)===null)return [];
        $d=vp3_phone_row_v1($pdo,$claim['owner'],$claim['device_id']);
        $now=time();
        if(!hash_equals($d['token_hash'],$credentialHash)||vp3_phone_trip_route_base_v1()!==$claim['base'])return [];
        $context=vp3_phone_trip_route_context_v1($pdo,$d,$claim['trip_ref'],$claim['base'],$now);
        if(($context['route']['attempt_ref']??null)!==$claim['attempt_ref'])return [];
        $route=$context['route'];
        $moved=vp3_phone_owner_arrival_distance_v1((float)$claim['point']['latitude'],(float)$claim['point']['longitude'],
            (float)$context['point']['latitude'],(float)$context['point']['longitude']);
        $accepted=$estimate!==null&&$moved<=150;
        $sql='UPDATE vp3_phone_trip_routes_v1 SET attempt_ref=NULL';
        $values=[];
        if($accepted){
            $sql.=',checked_epoch=?,arrival_epoch=?';
            $values=[$now,$now+max(1,(int)ceil($estimate['seconds']))];
            if(array_key_exists('path_json',$route)){
                $path=$estimate['path'];
                $matchesEndpoints=$path&&vp3_phone_drive_distance_v1($path[0],$claim['point'])<=175
                    &&vp3_phone_drive_distance_v1($path[count($path)-1],$claim['place'])<=175;
                $sql.=',path_json=?';
                $values[]=$matchesEndpoints
                    ?json_encode(array_map(static fn(array $p):array=>[round($p['latitude'],5),round($p['longitude'],5)],$path),JSON_THROW_ON_ERROR):null;
            }
            if(isset($route['off_route_fixes']))$sql.=',off_route_fixes=0';
        }
        $values[]=$claim['trip_ref'];
        vp3_phone_sql_v1($pdo,$sql.' WHERE trip_ref=?',$values);
        return [];
    });
}
