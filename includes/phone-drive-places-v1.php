<?php
declare(strict_types=1);

require_once __DIR__.'/phone-caller-contacts-v1.php';

const VP3_DRIVE_MIN_LEAD_V1=270;
const VP3_DRIVE_MAX_LEAD_V1=1080;
const VP3_DRIVE_CORRIDOR_METRES_V1=650;
const VP3_DRIVE_MAX_DETOUR_V1=300;
const VP3_DRIVE_AMENITIES_V1=[
    'dinner'=>['restaurant','fast_food'], 'coffee'=>['cafe'], 'fuel'=>['fuel'], 'restroom'=>['toilets'],
];

function vp3_phone_drive_overpass_v1():?string
{
    $env=getenv('VP3_PHONE_DRIVE_OVERPASS_URL');
    $url=trim((string)($env!==false?$env:(function_exists('site_config')?site_config('phone_drive_overpass_url',''):'')));
    if(!preg_match('~^https?://(?:[A-Za-z0-9.-]+|\[::1\])(?::[0-9]{1,5})?/[A-Za-z0-9_./-]+$~D',$url))return null;
    $parts=parse_url($url);
    return $parts&&($parts['scheme']==='https'||in_array($parts['host'],['127.0.0.1','[::1]'],true))?$url:null;
}

function vp3_phone_drive_json_v1(string $url,?string $form,int $milliseconds):?array
{
    $curl=curl_init($url);
    if($curl===false)return null;
    $body='';
    try{
        $options=[CURLOPT_PROTOCOLS=>CURLPROTO_HTTPS|CURLPROTO_HTTP,CURLOPT_FOLLOWLOCATION=>false,CURLOPT_PROXY=>'',
            CURLOPT_CONNECTTIMEOUT_MS=>900,CURLOPT_TIMEOUT_MS=>$milliseconds,CURLOPT_USERAGENT=>'VP3 Drive Discovery/1.0',
            CURLOPT_HTTPHEADER=>['Accept: application/json'],CURLOPT_WRITEFUNCTION=>static function($curl,string $chunk)use(&$body):int{
                if(strlen($body)+strlen($chunk)>262144)return 0;
                $body.=$chunk;
                return strlen($chunk);
            }];
        if($form!==null)$options+=[CURLOPT_POST=>true,CURLOPT_POSTFIELDS=>$form];
        if(!curl_setopt_array($curl,$options)||curl_exec($curl)!==true||(int)curl_getinfo($curl,CURLINFO_HTTP_CODE)!==200)return null;
    }finally{curl_close($curl);}
    $data=json_decode($body,true,32);
    return is_array($data)?$data:null;
}

function vp3_phone_drive_point_v1(mixed $lat,mixed $lon):?array
{
    if((!is_int($lat)&&!is_float($lat))||(!is_int($lon)&&!is_float($lon))||!is_finite((float)$lat)||!is_finite((float)$lon)
        ||abs($lat)>90||abs($lon)>180)return null;
    return ['latitude'=>(float)$lat,'longitude'=>(float)$lon];
}

function vp3_phone_drive_distance_v1(array $a,array $b):float
{
    return vp3_phone_owner_arrival_distance_v1($a['latitude'],$a['longitude'],$b['latitude'],$b['longitude']);
}

function vp3_phone_drive_coord_v1(array $point):string
{
    return sprintf('%.5F,%.5F',$point['longitude'],$point['latitude']);
}

function vp3_phone_drive_route_v1(string $base,array $origin,array $destination,bool $allowEstimateOnly=false,?array $via=null):?array
{
    $points=[$origin,...($via?(array_is_list($via)?$via:[$via]):[]),$destination];
    $url=$base.'/route/v1/driving/'.implode(';',array_map('vp3_phone_drive_coord_v1',$points))
        .'?overview=simplified&geometries=geojson&steps=false&radiuses='.implode(';',array_fill(0,count($points),'150'));
    $data=vp3_phone_drive_json_v1($url,null,2500);
    $route=$data['routes'][0]??null;
    if(($data['code']??null)!=='Ok'||!is_array($route)||!is_numeric($route['duration']??null)
        ||$route['duration']<0||$route['duration']>7*86400||(!$allowEstimateOnly&&$route['duration']<=0))return null;
    $estimate=$allowEstimateOnly?['seconds'=>(float)$route['duration'],'path'=>[]]:null;
    if(($route['geometry']['type']??null)!=='LineString')return $estimate;
    $path=[];
    $coordinates=$route['geometry']['coordinates']??null;
    if(!is_array($coordinates)||count($coordinates)<2||count($coordinates)>4096)return $estimate;
    foreach($coordinates as $coordinate){
        $point=is_array($coordinate)?vp3_phone_drive_point_v1($coordinate[1]??null,$coordinate[0]??null):null;
        if(!$point)return $estimate;
        $path[]=$point;
    }
    return ['seconds'=>(float)$route['duration'],'path'=>$path];
}

function vp3_phone_drive_advance_v1(array $point,float $bearing,float $metres):array
{
    $arc=$metres/6371000;
    $lat=deg2rad($point['latitude']);$lon=deg2rad($point['longitude']);$heading=deg2rad($bearing);
    $next=asin(sin($lat)*cos($arc)+cos($lat)*sin($arc)*cos($heading));
    $east=$lon+atan2(sin($heading)*sin($arc)*cos($lat),cos($arc)-sin($lat)*sin($next));
    return ['latitude'=>rad2deg($next),'longitude'=>fmod(rad2deg($east)+540,360)-180];
}

function vp3_phone_drive_bearing_v1(array $from,array $to):float
{
    $a=deg2rad($from['latitude']);$b=deg2rad($to['latitude']);$delta=deg2rad($to['longitude']-$from['longitude']);
    return fmod(rad2deg(atan2(sin($delta)*cos($b),cos($a)*sin($b)-sin($a)*cos($b)*cos($delta)))+360,360);
}

function vp3_phone_drive_bearing_gap_v1(float $a,float $b):float
{
    return abs(fmod($a-$b+540,360)-180);
}

function vp3_phone_drive_lerp_v1(array $a,array $b,float $fraction):array
{
    $delta=fmod($b['longitude']-$a['longitude']+540,360)-180;
    return ['latitude'=>$a['latitude']+($b['latitude']-$a['latitude'])*$fraction,
        'longitude'=>fmod($a['longitude']+$delta*$fraction+540,360)-180];
}

/** Sample the upcoming road section, with an estimated time at each sample. */
function vp3_phone_drive_window_v1(array $route,int $start=VP3_DRIVE_MIN_LEAD_V1,int $end=VP3_DRIVE_MAX_LEAD_V1):array
{
    $path=$route['path'];$distances=[0.0];
    for($i=1;$i<count($path);$i++)$distances[]=$distances[$i-1]+vp3_phone_drive_distance_v1($path[$i-1],$path[$i]);
    $total=end($distances);
    $finish=min((float)$end,$route['seconds']);
    if($total<=0||$finish<$start)return [];
    $interval=max(12,($finish-$start)/24);
    $section=[];$segment=1;
    for($time=$start;$time<=$finish;$time=min($time+$interval,$finish)){
        $distance=$time*$total/$route['seconds'];
        while($segment<count($distances)-1&&$distances[$segment]<$distance)$segment++;
        $length=$distances[$segment]-$distances[$segment-1];
        $fraction=$length>0?($distance-$distances[$segment-1])/$length:0;
        $section[]=vp3_phone_drive_lerp_v1($path[$segment-1],$path[$segment],$fraction)+['seconds'=>(int)$time];
        if($time>=$finish)break;
    }
    return $section;
}

function vp3_phone_drive_map_places_v1(string $endpoint,array $section,string $category='dinner'):?array
{
    if(!$section)return [];
    $coordinates=implode(',',array_map(static fn(array $p):string=>sprintf('%.4F,%.4F',$p['latitude'],$p['longitude']),$section));
    $amenities=implode('|',VP3_DRIVE_AMENITIES_V1[$category]);
    $query='[out:json][timeout:4];nwr["amenity"~"^('.$amenities.')$"]'.($category==='dinner'?'["name"]':'').'(around:'
        .VP3_DRIVE_CORRIDOR_METRES_V1.','.$coordinates.');out center 100;';
    $data=vp3_phone_drive_json_v1($endpoint,http_build_query(['data'=>$query]),4300);
    return is_array($data['elements']??null)&&!isset($data['remark'])?array_slice($data['elements'],0,100):null;
}

function vp3_phone_drive_text_v1(mixed $value,int $limit):string
{
    return is_string($value)?mb_substr(trim(preg_replace('/[\x00-\x1f\x7f]/u',' ',$value)??''),0,$limit):'';
}

/** Use only a single callable number from this exact public listing. */
function vp3_phone_drive_listing_phone_v1(array $tags):?string
{
    $country=$tags['addr:country']??null;
    $nanp=is_string($country)&&in_array(strtoupper(trim($country)),['US','CA'],true);
    $numbers=[];
    foreach(['phone','contact:phone'] as $key){
        $value=$tags[$key]??null;
        if(!is_string($value))continue;
        $raw=trim($value,' ');
        if(!preg_match('/^\+?[0-9(). -]{1,60}$/D',$raw))continue;
        $number=vp3_phone_caller_contacts_e164_v1($raw);
        if($number===''&&$nanp&&!str_starts_with($raw,'+')){
            $digits=vp3_phone_caller_contacts_digits_v1($raw);
            if(preg_match('/^[2-9][0-9]{2}[2-9][0-9]{6}$/D',$digits))$number='+1'.$digits;
        }
        if($number!=='')$numbers[$number]=true;
    }
    return count($numbers)===1?array_key_first($numbers):null;
}

function vp3_phone_drive_candidates_v1(array $elements,array $section,array $origin,?float $heading,string $category='dinner'):array
{
    $candidates=[];
    foreach($elements as $element){
        if(!is_array($element))continue;
        $point=vp3_phone_drive_point_v1($element['lat']??$element['center']['lat']??null,$element['lon']??$element['center']['lon']??null);
        $tags=$element['tags']??null;
        if(!is_array($tags))continue;
        $name=vp3_phone_drive_text_v1($tags['name']??null,100);
        if($name===''){
            $name=match($category){
                'coffee'=>vp3_phone_drive_text_v1($tags['brand']??null,100)?:'Coffee shop',
                'fuel'=>vp3_phone_drive_text_v1($tags['brand']??null,100)?:'Fuel station',
                'restroom'=>'Restroom',default=>'',
            };
        }
        $type=$element['type']??null;$id=$element['id']??null;
        if(!$point||$name===''||!in_array($type,['node','way','relation'],true)||!is_int($id)||$id<1)continue;
        if(!in_array($tags['amenity']??null,VP3_DRIVE_AMENITIES_V1[$category],true)
            ||in_array($tags['access']??'',['private','no','permit'],true)
            ||$category==='restroom'&&($tags['access']??'')==='customers')continue;
        if($heading!==null&&vp3_phone_drive_bearing_gap_v1(vp3_phone_drive_bearing_v1($origin,$point),$heading)>35)continue;
        $nearby=INF;$lead=0;
        foreach($section as $sample){
            $distance=vp3_phone_drive_distance_v1($point,$sample);
            if($distance<$nearby){$nearby=$distance;$lead=$sample['seconds'];}
        }
        if($nearby>VP3_DRIVE_CORRIDOR_METRES_V1||vp3_phone_drive_distance_v1($origin,$point)<400)continue;
        foreach($candidates as $prior){
            if(mb_strtolower($name)===mb_strtolower($prior['name'])&&vp3_phone_drive_distance_v1($point,$prior)<100)continue 2;
        }
        $phone=vp3_phone_drive_listing_phone_v1($tags);
        $candidates[]=$point+($phone!==null?['phone'=>$phone]:[])+['id'=>$type.':'.$id,'name'=>$name,'lead'=>$lead,'distance'=>$nearby,
            'hours'=>($tags['opening_hours']??null)==='24/7'?'24 hours':'',
            'cuisines'=>vp3_location_memory_cuisines_v1($tags['cuisine']??null),
            'city'=>vp3_phone_drive_text_v1($tags['addr:city']??null,100),
            'postcode'=>vp3_phone_drive_text_v1($tags['addr:postcode']??null,20),
            'address'=>trim(vp3_phone_drive_text_v1($tags['addr:housenumber']??null,20).' '.vp3_phone_drive_text_v1($tags['addr:street']??null,120))];
    }
    usort($candidates,static fn(array $a,array $b):int=>($a['distance']<=>$b['distance'])?:($a['lead']<=>$b['lead'])?:strcmp($a['id'],$b['id']));
    return array_slice($candidates,0,20);
}

function vp3_phone_drive_matrix_v1(string $base,array $origin,?array $destination,array $candidates):?array
{
    if(!$candidates)return [];
    $points=[$origin,...$candidates];
    if($destination)$points[]=$destination;
    $url=$base.'/table/v1/driving/'.implode(';',array_map('vp3_phone_drive_coord_v1',$points)).'?annotations=duration';
    $data=vp3_phone_drive_json_v1($url,null,2500);
    if(($data['code']??null)!=='Ok'||!is_array($data['durations']??null))return null;
    return $data['durations'];
}

/** Compare the actual road-time via each place with the direct drive. */
function vp3_phone_drive_rank_v1(array $candidates,array $matrix,bool $routed,?array $search=null):array
{
    $ranked=[];$end=count($candidates)+1;
    $direct=$matrix[0][$end]??null;
    $min=$search?$search['min_minutes']*60:VP3_DRIVE_MIN_LEAD_V1;
    $max=$search?$search['max_minutes']*60:VP3_DRIVE_MAX_LEAD_V1+VP3_DRIVE_MAX_DETOUR_V1;
    $detour=$search?$search['detour_minutes']*60:VP3_DRIVE_MAX_DETOUR_V1;
    foreach($candidates as $i=>$place){
        $row=$i+1;$there=$matrix[0][$row]??null;$rest=$matrix[$row][$end]??null;
        if(!is_numeric($there)||$there<$min||$there>$max)continue;
        if($routed&&(!is_numeric($direct)||!is_numeric($rest)||$rest<0||$direct<0||$there+$rest-$direct>$detour))continue;
        $ranked[]=$place+['eta_seconds'=>(int)ceil($there),'detour_seconds'=>$routed?(int)max(0,ceil($there+$rest-$direct)):null]
            +($routed?['arrival_seconds'=>(int)ceil($there+$rest)]:[]);
    }
    usort($ranked,static fn(array $a,array $b):int=>($a['detour_seconds']<=>$b['detour_seconds'])?:($a['eta_seconds']<=>$b['eta_seconds'])?:strcmp($a['id'],$b['id']));
    return $ranked;
}

function vp3_phone_drive_public_offer_v1(PDO $pdo,array $place):?array
{
    // Match a complete street address and locality before inspecting a published campaign.
    if(empty($place['address'])||empty($place['city'])&&empty($place['postcode'])
        ||!function_exists('campaigns_rewards_campaign_by_slug_v100')||!function_exists('campaigns_rewards_rewards_v100')
        ||!schema_metadata_table_exists($pdo,'campaigns_rewards_object_bindings'))return null;
    // Location bindings contain canonical decimal IDs. Compare their bytes so a
    // MySQL connection collation cannot differ from the binding column collation.
    $bytes=$pdo->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql'?'BINARY':'BLOB';
    $sql="SELECT DISTINCT c.slug,ml.id location_id,ml.name location_name,m.name merchant_name,m.business_name
        FROM merchant_locations ml JOIN merchant_accounts m ON m.id=ml.merchant_id
        JOIN campaigns_rewards_object_bindings b ON b.merchant_id=m.id AND b.subject_type='campaign' AND b.purpose='location'
            AND CAST(b.target_id AS {$bytes})=CAST(ml.id AS {$bytes})
        JOIN campaigns c ON c.id=b.subject_id AND c.merchant_id=m.id
        JOIN campaign_landing_pages lp ON lp.campaign_id=c.id
        WHERE ml.is_active=1 AND ml.location_type IN ('store','restaurant') AND m.status='active' AND m.sandbox_mode=0 AND c.status='active'
            AND c.environment='production' AND lp.is_published=1 AND lp.visibility='public'
            AND ml.address1=? AND (?='' OR LOWER(ml.city)=LOWER(?)) AND (?='' OR ml.postal_code=?)
        ORDER BY c.slug LIMIT 21";
    $matches=vp3_phone_sql_v1($pdo,$sql,[$place['address'],$place['city'],$place['city'],$place['postcode'],$place['postcode']])->fetchAll(PDO::FETCH_ASSOC);
    if(count($matches)>20)return null;
    $normalize=static fn(string $name):string=>preg_replace('/[^\p{L}\p{N}]/u','',mb_strtolower($name))??'';
    $name=$normalize($place['name']);$found=[];
    if($name==='')return null;
    foreach($matches as $match){
        if(!in_array($name,array_map($normalize,[$match['location_name'],$match['merchant_name'],$match['business_name']]),true))continue;
        $found[(int)$match['location_id']][]=$match['slug'];
    }
    if(count($found)!==1)return null;
    $locationId=(int)array_key_first($found);
    foreach($found[$locationId] as $slug){
        $campaign=campaigns_rewards_campaign_by_slug_v100($pdo,$slug,true);
        if(!$campaign||($campaign['visibility']??null)!=='public'||(int)($campaign['location_id']??0)!==$locationId)continue;
        foreach(campaigns_rewards_rewards_v100($pdo,(int)$campaign['id'],true) as $reward){
            if(($reward['status']??'')!=='active')continue;
            $title=vp3_phone_drive_text_v1($reward['name']??null,100);
            if($title!=='')return ['title'=>$title,'url'=>campaigns_rewards_campaign_url_v100($slug)];
        }
    }
    return null;
}
