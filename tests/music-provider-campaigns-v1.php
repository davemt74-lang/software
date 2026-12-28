<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli')exit;
$worker=($argv[1]??'')==='worker';
$dbfile=$worker?$argv[2]:tempnam(sys_get_temp_dir(),'film');
putenv('MUSIC_LISTENING_TEST_DB='.$dbfile);
if(!$worker)register_shutdown_function(static fn()=>@unlink($dbfile));
define('MUSIC_PROVIDER_PLAYBACK_TEST_LIBRARY_ONLY',true);
require __DIR__.'/music-provider-playback-v1.php';
$db=db();$db->exec('PRAGMA busy_timeout=5000');
function film_check(bool $ok,string $label): void{if(!$ok)throw new RuntimeException($label);echo "PASS $label\n";}
if($worker){
    [$secret,$args]=json_decode(stream_get_contents(STDIN),true);
    try{music_provider_campaign_action($db,$secret,$args);echo 'held';}
    catch(MusicProviderV1Exception $e){echo $e->publicCode;}
    exit;
}
music_listening_test_seed();music_song_metadata_v1_install($db);music_listening_v1_install($db);music_provider_v1_install($db);
$token='vmp1_'.bin2hex(random_bytes(32));$origin='https://artist.example.com';
$create=provider_playback_test_owner('site.create',['request_id'=>music_song_metadata_v1_uuid(),'origin'=>$origin,
    'label'=>'Sponsor test','environment'=>'production','credential'=>$token],music_provider_v1_now())['site'];
$site=provider_playback_test_owner('site.verify',['site_id'=>$create['site_id'],'request_id'=>music_song_metadata_v1_uuid(),'expected_revision'=>1],
    music_provider_v1_now(),11,['verify_request'=>static fn()=> $create['verification']['response']])['site'];
$grant=['site'=>$site['site_id'],'origin'=>$origin,'workspace'=>1,'environment'=>'production','approved'=>true,'funding'=>'fixture-only',
    'expires'=>time()+7200,'partner'=>bin2hex(random_bytes(16)),'revision'=>bin2hex(random_bytes(16)),'price'=>95,'quote'=>120,'cap'=>120];
$id=music_film_grant($db,$grant);
try{music_film_grant($db,$grant);throw new RuntimeException('Duplicate allocation');}catch(PDOException){}
$body=['site_id'=>$site['site_id'],'origin'=>$origin,'installation_id'=>music_provider_v1_installation($db)['installation_id'],
    'grant'=>$id,'partner'=>$grant['partner'],'revision'=>$grant['revision']];
$call=fn(string $action,array $extra=[])=>music_provider_campaign_action($db,$token,['action'=>'campaign.'.$action]+$extra+$body);
$job=['opportunity'=>bin2hex(random_bytes(16))];
provider_playback_test_reject(fn()=>$call('hold',['revision'=>bin2hex(random_bytes(16))]+$job),403,'creative mismatch');
provider_playback_test_reject(fn()=>$call('hold',['origin'=>'https://other.example.com']+$job),401,'other site');
provider_playback_test_reject(fn()=>$call('hold',['price'=>0]+$job),422,'client price');
provider_playback_test_reject(fn()=>$call('hold',['listener'=>'test']+$job),422,'private payload');
$hold=$call('hold',$job);
film_check($hold===$call('hold',$job)&&$call('status')['funding']['remaining']===0,'one hold for identical requests');
$res=$job+['outcome'=>'rejected','credits'=>0,'tokens'=>88];
$call('resolve',$res);$call('resolve',$res);
film_check($call('status')['funding']['remaining']===120,'known rejection frees quote once');
$procs=[];
for($i=0;$i<2;$i++){
    $proc=proc_open([PHP_BINARY,__FILE__,'worker',$dbfile],[['pipe','r'],['pipe','w'],STDERR],$pipes);
    $procs[]=[$proc,$pipes,bin2hex(random_bytes(16))];
}
foreach($procs as [,$pipes,$j]){
    fwrite($pipes[0],json_encode([$token,['action'=>'campaign.hold','opportunity'=>$j]+$body]));fclose($pipes[0]);
}
$won=[];$lost=0;
foreach($procs as [$proc,$pipes,$j]){
    $r=stream_get_contents($pipes[1]);fclose($pipes[1]);
    if(proc_close($proc)!==0)throw new RuntimeException('worker failed');
    if($r==='held')$won[]=$j;
    elseif($r==='placement_unavailable')$lost++;
}
film_check(count($won)===1&&$lost===1,'concurrent last-slot race');
$db->exec('UPDATE music_film_grants_v1 SET active=0');
$done=['opportunity'=>$won[0],'credits'=>27,'tokens'=>850,'outcome'=>'ready'];
provider_playback_test_reject(fn()=>$call('hold',['opportunity'=>$won[0]]),409,'pause');
$call('resolve',$done);$call('resolve',$done);
provider_playback_test_reject(fn()=>$call('resolve',['outcome'=>'rejected']+$done),409,'reverse receipt');
$f=$call('status')['funding'];
film_check($f['held']===0&&$f['remaining']===25&&$f['charged']===95,'settlement after pause keeps original price');
$body['grant']=music_film_grant($db,['funding'=>'fixture-2']+$grant);
$job=['opportunity'=>bin2hex(random_bytes(16))];
music_provider_campaign_action($db,$token,['action'=>'campaign.hold']+$job+$body);
music_provider_campaign_action($db,$token,['action'=>'campaign.resolve','credits'=>27,'tokens'=>850,'outcome'=>'review']+$job+$body);
$held=music_provider_campaign_action($db,$token,['action'=>'campaign.status']+$body)['funding'];
film_check($held['held']===120&&$held['charged']===0,'ambiguous acceptance stays held');
$db->exec('UPDATE music_provider_sites_v1 SET revision=revision+1');
provider_playback_test_reject(fn()=>$call('status'),403,'rotated site');
echo "PASS placement isolation and immutable receipts\n";
