<?php
declare(strict_types=1);

const VP3_PHONE_ROUTE_REFRESH_V1 = 30;
const VP3_PHONE_ROUTE_FRESH_V1 = 90;

function vp3_phone_trip_route_install_v1(PDO $pdo,string $options):void
{
    $pdo->exec("CREATE TABLE IF NOT EXISTS vp3_phone_trip_routes_v1 (
        trip_ref CHAR(32) NOT NULL PRIMARY KEY, provider_hash CHAR(64) NOT NULL,
        attempt_ref CHAR(32) NULL, retry_epoch BIGINT NOT NULL DEFAULT 0,
        checked_epoch BIGINT NOT NULL DEFAULT 0, arrival_epoch BIGINT NOT NULL DEFAULT 0,
        FOREIGN KEY(trip_ref) REFERENCES vp3_phone_owner_trips_v1(trip_ref) ON DELETE CASCADE
    )".$options);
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
    if($arrival>$now&&$valid>$now)return ['status'=>'estimated','arrival_epoch'=>$arrival,'valid_until'=>min($valid,$arrival),'retry_epoch'=>$retry];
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

function vp3_phone_trip_route_request_v1(string $base,array $point,array $place):?int
{
    // OSRM uses longitude,latitude. Request one driving estimate without geometry.
    $coordinate=static fn(array $p):string=>sprintf('%.5F,%.5F',(float)$p['longitude'],(float)$p['latitude']);
    $url=$base.'/route/v1/driving/'.$coordinate($point).';'.$coordinate($place).'?overview=false&steps=false&radiuses=150;150';
    $handle=curl_init($url);
    if($handle===false)return null;
    $body='';
    try{
        curl_setopt_array($handle,[CURLOPT_PROTOCOLS=>CURLPROTO_HTTPS|CURLPROTO_HTTP,CURLOPT_FOLLOWLOCATION=>false,
            CURLOPT_CONNECTTIMEOUT_MS=>1000,CURLOPT_TIMEOUT_MS=>2500,CURLOPT_PROXY=>'',
            CURLOPT_HTTPHEADER=>['Accept: application/json'],CURLOPT_WRITEFUNCTION=>static function($handle,string $chunk)use(&$body):int{
                if(strlen($body)+strlen($chunk)>65536)return 0;
                $body.=$chunk;
                return strlen($chunk);
            }]);
        if(curl_exec($handle)!==true||(int)curl_getinfo($handle,CURLINFO_HTTP_CODE)!==200)return null;
    }finally{curl_close($handle);}
    $data=json_decode($body,true);
    $duration=$data['routes'][0]['duration']??null;
    if(($data['code']??null)!=='Ok'||(!is_int($duration)&&!is_float($duration))||$duration<0||$duration>7*86400)return null;
    return max(1,(int)ceil($duration));
}

/** The network call holds no database transaction. Revalidate before saving it. */
function vp3_phone_trip_route_finish_v1(PDO $pdo,array $claim,string $credentialHash,?int $duration):void
{
    vp3_phone_transaction_v1($pdo,static function()use($pdo,$claim,$credentialHash,$duration):array{
        if(vp3_phone_authorized_owner_v1($pdo,$claim['owner'],true)===null)return [];
        $d=vp3_phone_row_v1($pdo,$claim['owner'],$claim['device_id']);
        $now=time();
        if(!hash_equals($d['token_hash'],$credentialHash)||vp3_phone_trip_route_base_v1()!==$claim['base'])return [];
        $context=vp3_phone_trip_route_context_v1($pdo,$d,$claim['trip_ref'],$claim['base'],$now);
        if(($context['route']['attempt_ref']??null)!==$claim['attempt_ref'])return [];
        $route=$context['route'];
        $moved=vp3_phone_owner_arrival_distance_v1((float)$claim['point']['latitude'],(float)$claim['point']['longitude'],
            (float)$context['point']['latitude'],(float)$context['point']['longitude']);
        if($duration!==null&&$moved<=150){$route['checked_epoch']=$now;$route['arrival_epoch']=$now+$duration;}
        vp3_phone_sql_v1($pdo,'UPDATE vp3_phone_trip_routes_v1 SET attempt_ref=NULL,checked_epoch=?,arrival_epoch=? WHERE trip_ref=?',
            [$route['checked_epoch'],$route['arrival_epoch'],$claim['trip_ref']]);
        return [];
    });
}
