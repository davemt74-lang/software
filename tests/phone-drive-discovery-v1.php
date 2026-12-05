<?php
declare(strict_types=1);

require_once __DIR__.'/phone-push-delivery-fixture-v1.php';

function campaigns_rewards_campaign_by_slug_v100(PDO $pdo,string $slug,bool $public):?array
{
    if(!$public)throw new RuntimeException('Only published campaign details may be read.');
    return ['id'=>1,'visibility'=>'public','location_id'=>1];
}

function campaigns_rewards_rewards_v100(PDO $pdo,int $campaign,bool $public):array
{
    if(!$public)throw new RuntimeException('Private product lookup.');
    return [['name'=>'Draft offer','status'=>'inactive'],['name'=>'One taco voucher','status'=>'active','internal_cost'=>1]];
}

function campaigns_rewards_campaign_url_v100(string $slug):string{return '/campaign/'.$slug;}

$dsn=(string)getenv('VP3_TEST_MYSQL_DSN');
if($dsn!==''){
    $dsn=preg_replace('/;dbname=[^;]*/','',$dsn);
    $server=ppd_connect($dsn);
    $database='vp3_drive_'.bin2hex(random_bytes(6));
    $server->exec('CREATE DATABASE '.$database);
    register_shutdown_function(static fn()=>$server->exec('DROP DATABASE IF EXISTS '.$database));
    $dsn.=';dbname='.$database;
}
$GLOBALS['ppd_db']=$pdo=ppd_connect($dsn?:'sqlite::memory:');
ppd_schema($pdo);
vp3_phone_owner_location_install_v1($pdo);
ppd_check(vp3_phone_drive_schema_v1($pdo),'On the Way migration is repeatable');
$pdo->exec('ALTER TABLE vp3_phone_drive_discovery_v1 DROP COLUMN search_json');
unset(schema_metadata_state($pdo)->columns['vp3_phone_drive_discovery_v1']['search_json']);
vp3_phone_drive_install_v1($pdo,$dsn?' ENGINE=InnoDB':'');
ppd_check(schema_metadata_column_exists($pdo,'vp3_phone_drive_discovery_v1','search_json'),'existing discovery storage upgrades to optional route search settings');

$origin=['latitude'=>33.45,'longitude'=>-112.16];
$destination=['latitude'=>33.46,'longitude'=>-111.985];
$corner=['latitude'=>33.46,'longitude'=>-112.10];
$path=[$origin,$corner,$destination];
$laterPoint=['latitude'=>33.46,'longitude'=>-112.03];
ppd_check(vp3_phone_trip_route_path_matches_v1($path,$origin,$destination,[$corner,$laterPoint])
    &&!vp3_phone_trip_route_path_matches_v1($path,$origin,$destination,[$laterPoint,$corner]),
    'an itinerary requires the provider path to reach its waypoints in order');
$window=vp3_phone_drive_window_v1(['path'=>$path,'seconds'=>960]);
ppd_check(count($window)>10&&count($window)<=26&&$window[0]['seconds']===VP3_DRIVE_MIN_LEAD_V1
    &&abs(end($window)['longitude']-$destination['longitude'])<0.0000001,'the search window samples the future road from the decision lead to the destination');
ppd_check(vp3_phone_drive_window_v1(['path'=>$path,'seconds'=>175])===[],'a destination reached before the lead time has no discovery window');
ppd_check(abs(vp3_phone_drive_bearing_v1(['latitude'=>0.0,'longitude'=>179.9],['latitude'=>0.0,'longitude'=>-179.9])-90.0)<0.01
    &&vp3_phone_drive_bearing_gap_v1(359,1)===2.0,'heading crosses north and the date line correctly');
$east=vp3_phone_drive_advance_v1($origin,90,5000);
$past=vp3_phone_drive_advance_v1($origin,270,5000);
$poi=static fn(int $id,string $name,array $point,array $extra=[])=>['type'=>'node','id'=>$id,'lat'=>$point['latitude'],'lon'=>$point['longitude'],
    'tags'=>['name'=>$name,'amenity'=>'restaurant']+$extra];
$elements=[
    $poi(1,'Public Tacos',$east,['opening_hours'=>'24/7','phone'=>'+1 (602) 555-0137','addr:street'=>'Center Street','addr:housenumber'=>'10','addr:city'=>'Phoenix','addr:postcode'=>'85001']),
    $poi(2,'Public Tacos',vp3_phone_drive_advance_v1($east,45,15)),
    $poi(3,'Passed it',$past),$poi(4,'Private Kitchen',$east,['access'=>'private']),
    $poi(5,'Too soon',$origin),
];
$candidates=vp3_phone_drive_candidates_v1($elements,[$east+['seconds'=>420],$past+['seconds'=>420]],$origin,90);
ppd_check(count($candidates)===1&&$candidates[0]['id']==='node:1'&&$candidates[0]['hours']==='24 hours'&&$candidates[0]['phone']==='+16025550137',
    'direction filters behind, private, near and duplicate map results');
ppd_check(vp3_phone_drive_point_v1('33.45',-112.12)===null&&vp3_phone_drive_point_v1(INF,0)===null,'invalid provider coordinates are unusable');
$stops=[$candidates[0],array_replace($candidates[0],['id'=>'node:2']),array_replace($candidates[0],['id'=>'node:3'])];
$matrix=[[0,420,120,500,900],[0,0,0,0,600],[0,0,0,0,950],[0,0,0,0,900]];
$ranked=vp3_phone_drive_rank_v1($stops,$matrix,true);
ppd_check(count($ranked)===1&&$ranked[0]['id']==='node:1'&&$ranked[0]['detour_seconds']===120,
    'road times reject a late decision and a large detour');
ppd_check(vp3_phone_drive_rank_v1($stops,[],true)===[]&&vp3_phone_drive_rank_v1($stops,$matrix,false)[0]['detour_seconds']===null,
    'unavailable roads give no speculative times and destinationless suggestions omit detours');
$search=vp3_phone_drive_search_settings_v1(['category'=>'coffee','min_minutes'=>10,'max_minutes'=>20,'detour_minutes'=>5]);
foreach([['category'=>'restaurant|fuel'],['min_minutes'=>0],['max_minutes'=>31],['detour_minutes'=>11],['min_minutes'=>'10']] as $invalid){
    ppd_reject(422,fn()=>vp3_phone_drive_search_settings_v1(array_replace($search,$invalid)),'custom search rejects an invalid filter');
}
$bounded=vp3_phone_drive_window_v1(['path'=>$path,'seconds'=>960],600,1200);
ppd_check($bounded[0]['seconds']===600&&end($bounded)['seconds']===960,'a custom search starts at its minimum lead and ends at the destination');
$boundedPoi=static fn(int $id,array $tags):array=>array_replace($poi($id,'',$east),['tags'=>$tags]);
$facilities=[$boundedPoi(21,['amenity'=>'cafe','brand'=>'Route Coffee']),$boundedPoi(22,['amenity'=>'fuel']),
    $boundedPoi(23,['amenity'=>'toilets']),$boundedPoi(24,['amenity'=>'toilets','access'=>'customers','name'=>'Customers only']),
    $boundedPoi(25,['amenity'=>'toilets','access'=>'private','name'=>'Private restroom'])];
foreach(['coffee'=>'Route Coffee','fuel'=>'Fuel station','restroom'=>'Restroom'] as $kind=>$name){
    $found=vp3_phone_drive_candidates_v1($facilities,[$east+['seconds'=>620]],$origin,90,$kind);
    ppd_check(count($found)===1&&$found[0]['name']===$name,'category matching includes unnamed places and excludes restricted restrooms');
}
$boundedMatrix=[[0,700,599,1201,920],[0,0,0,0,400],[0,0,0,0,325],[0,0,0,0,0]];
$eligible=vp3_phone_drive_rank_v1($stops,$boundedMatrix,true,$search);
ppd_check(count($eligible)===1&&$eligible[0]['arrival_seconds']===1100&&$eligible[0]['detour_seconds']===180
    &&vp3_phone_drive_rank_v1($stops,$boundedMatrix,true,array_replace($search,['detour_minutes'=>2]))===[],
    'actual road travel time enforces both window edges and the detour cap, and supplies the revised ETA');

$phoneCases=[
    [['contact:phone'=>'00 44 20 7946 0921'], '+442079460921'],
    [['phone'=>'(602) 555-0137','addr:country'=>'US'], '+16025550137'],
    [['phone'=>'+1 602 555 0137','contact:phone'=>'+16025550137'], '+16025550137'],
    [['phone'=>'6025550137'], null],
    [['phone'=>'+16025550137','contact:phone'=>'+16025550138'], null],
    [['phone'=>'+16025550137; +16025550138'], null],
    [['phone'=>'+16025550137 ext 2'], null],
    [['phone'=>'tel:+16025550137'], null],
    [['phone'=>"+16025550137\n"], null],
    [['phone'=>['+16025550137']], null],
];
foreach($phoneCases as [$tags,$expected]){
    if(vp3_phone_drive_listing_phone_v1($tags)!==$expected)throw new RuntimeException('Unexpected listing number: '.json_encode($tags));
}
ppd_check(true,'only one unambiguous listing number survives dialer normalization');

$pdo->exec('CREATE TABLE merchant_locations(id INTEGER,merchant_id INTEGER,name VARCHAR(80),address1 VARCHAR(100),city VARCHAR(80),postal_code VARCHAR(20),location_type VARCHAR(20),is_active INTEGER)');
$pdo->exec('CREATE TABLE merchant_accounts(id INTEGER,name VARCHAR(80),business_name VARCHAR(80),status VARCHAR(20),sandbox_mode INTEGER)');
$mysql=$pdo->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql';
if($mysql)$pdo->exec('SET NAMES utf8mb4 COLLATE utf8mb4_general_ci');
$bindingCollation=$mysql?' CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci':'';
$pdo->exec('CREATE TABLE campaigns_rewards_object_bindings(merchant_id INTEGER,subject_id INTEGER,subject_type VARCHAR(20),purpose VARCHAR(20),target_id VARCHAR(32)'.$bindingCollation.')');
$pdo->exec('CREATE TABLE campaigns(id INTEGER,merchant_id INTEGER,slug VARCHAR(60),status VARCHAR(20),environment VARCHAR(20))');
$pdo->exec('CREATE TABLE campaign_landing_pages(campaign_id INTEGER,is_published INTEGER,visibility VARCHAR(20))');
$pdo->exec("INSERT INTO merchant_locations VALUES (1,1,'Public Tacos','10 Center Street','Phoenix','85001','restaurant',1)");
$pdo->exec("INSERT INTO merchant_accounts VALUES (1,'Public Tacos','Public Tacos LLC','active',0)");
$pdo->exec("INSERT INTO campaigns_rewards_object_bindings VALUES (1,1,'campaign','location','1')");
$pdo->exec("INSERT INTO campaigns VALUES (1,1,'dinner-deal','active','production')");
$pdo->exec("INSERT INTO campaign_landing_pages VALUES (1,1,'public')");
$offer=vp3_phone_drive_public_offer_v1($pdo,$candidates[0]);
ppd_check($offer===['title'=>'One taco voucher','url'=>'/campaign/dinner-deal'],'matched public restaurant exposes only the published product and campaign link');
ppd_check(vp3_phone_drive_public_offer_v1($pdo,array_replace($candidates[0],['postcode'=>'85002']))===null,
    'a conflicting postal code cannot identify another location');
ppd_check(vp3_phone_drive_public_offer_v1($pdo,array_replace($candidates[0],['name'=>'Different Restaurant']))===null,
    'a shared address alone does not identify a merchant');
$pdo->exec("UPDATE campaigns_rewards_object_bindings SET target_id='01'");
ppd_check(vp3_phone_drive_public_offer_v1($pdo,$candidates[0])===null,'only the exact canonical merchant location binding can expose an offer');
$pdo->exec("UPDATE campaigns_rewards_object_bindings SET target_id='1'");
$pdo->exec("UPDATE campaign_landing_pages SET visibility='private'");
ppd_check(vp3_phone_drive_public_offer_v1($pdo,$candidates[0])===null,'private offers stay out of public results');
$pdo->exec("UPDATE campaign_landing_pages SET visibility='public'");
$pdo->exec('UPDATE merchant_accounts SET sandbox_mode=1');
ppd_check(vp3_phone_drive_public_offer_v1($pdo,$candidates[0])===null,'sandbox offers stay out of production discovery');
echo 'PHONE_DRIVE_DISCOVERY_V1=PASS ('.$pdo->getAttribute(PDO::ATTR_DRIVER_NAME).")\n";
