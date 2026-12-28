<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli')exit;
define('MUSIC_PROVIDER_PLAYBACK_TEST_LIBRARY_ONLY',true);
require __DIR__.'/music-provider-playback-v1.php';
$pdo=db();$clock=1800000000000;
music_listening_test_seed();music_song_metadata_v1_install($pdo);music_provider_v1_install($pdo);
$records=$pdo->query('SELECT catalog_track_id,recording_id FROM music_recordings_v1')->fetchAll(PDO::FETCH_KEY_PAIR);
$site=provider_playback_test_site($clock,[$records[10]]);
$raw=music_provider_v1_site($pdo,$site['site_id']);
$begin=provider_playback_test_begin($site,$records[10]);$play=provider_playback_test_call($begin,$clock);
$api=static fn(array $in)=>music_provider_v1_backend_action($pdo,$raw,$in+['protocol'=>MUSIC_PROVIDER_V1_PROTOCOL,'site_id'=>$site['site_id']],['now_ms'=>$clock+100]);
$patch=static fn(int $rev,array $add,array $remove)=>['action'=>'selection.patch','request_id'=>music_song_metadata_v1_uuid(),'expected_selection_revision'=>$rev,'add_ids'=>$add,'remove_ids'=>$remove];
$add=$patch(1,[$records[11]],[]);
$two=$api($add);
provider_playback_test_equal(count($two['recording_ids']),2,'Two selected');
provider_playback_test_equal($api($add),$two,'Patch retry');
provider_playback_test_reject(fn()=>$api($patch(1,[],[$records[11]])),409,'Stale write');
provider_playback_test_reject(fn()=>$api($patch(2,[$records[20]],[])),404,'Other workspace');
provider_playback_test_reject(fn()=>$api($patch(2,array_map(static fn()=>music_song_metadata_v1_uuid(),range(1,499)),[])),409,'No displacement','selection_full');
$api($patch(2,[],[$records[11]]));
$range=music_provider_v1_media($pdo,provider_playback_test_ticket($play),['now_ms'=>$clock+500,'range'=>'bytes=0-15']);
provider_playback_test_equal($range['range']['status'],206,'Earlier media after unrelated change');
fclose($range['handle']);
$renew=['protocol'=>MUSIC_PROVIDER_V1_PROTOCOL,'action'=>'playback.renew','site_id'=>$site['site_id'],'session_id'=>$play['session_id'],'request_id'=>music_song_metadata_v1_uuid()];
$renewed=provider_playback_test_call($renew,$clock+1000,$begin);
provider_playback_test_equal($renewed['play_id'],$play['play_id'],'same play after renewal');
$api($patch(3,[],[$records[10]]));$api($patch(4,[$records[10]],[]));
provider_playback_test_reject(fn()=>provider_playback_test_call($renew,$clock+2000,$begin),404,'Revoked same-play retry');
echo "PASS incremental selection, retries, capacity, range, renewal, and revocation\n";
$report=['action'=>'listening.report','from_ms'=>$clock,'until_ms'=>$clock+1000];
provider_playback_test_equal($api($report)['rows'],[],'Pending grant counted as play');
$row=provider_playback_test_session($play['session_id']);
$insert=$pdo->prepare('INSERT INTO music_provider_sessions_v1 ('.implode(',',array_keys($row)).') VALUES('.implode(',',array_fill(0,count($row),'?')).')');
$pdo->beginTransaction();
for($i=0;$i<25002;$i++){
    $row['play_id']=sprintf('%08x-0000-4000-8000-000000000000',$i);
    $row['session_id']=music_song_metadata_v1_uuid();
    $row['started_ms']=$clock;$row['accepted_played_ms']=[9900,10000,15999,16000][$i]??500;
    $row['duration_ms']=$i<4?20000:null;
    if($i===25001)$row['listen_class']='staging_test';
    $insert->execute(array_values($row));
}
$pdo->commit();
$cursor=null;$pages=0;$n=0;
do{
    $reply=$api($report+['cursor'=>$cursor]);$pages++;
    foreach($reply['rows'] as $r){
        provider_playback_test_equal(hexdec(substr($r['play_id'],0,8)),$n,'Missing or duplicate play');
        provider_playback_test_equal($r['qualified'],in_array($n,[1,2,3],true),'10 seconds');
        provider_playback_test_equal($r['completed'],$n>=4?null:($n===3),'80 percent, known duration');
        if(isset($r['session_id'])||isset($r['playback_key']))throw new RuntimeException('Credential leak');
        $n++;
    }
    $cursor=$reply['next_cursor'];
}while($cursor!==null);
provider_playback_test_equal([$n,$pages],[25001,51],'Same timestamp and test exclusion');
echo "PASS 25,001 sessions in 51 pages, same timestamp, 10 seconds and 80% boundaries\n";
