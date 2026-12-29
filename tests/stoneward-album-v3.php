<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli')exit(64);
require __DIR__.'/stoneward-album-evidence-v1.php';

foreach([[4,18,false],[8,16,false],[5,15,true],[8,18,true]] as [$a,$b,$expected])
    album_check(sw_album_qualifies_v3(['prior'=>$a,'current'=>$b])===$expected,"Comparison $a to $b");
$db->exec('DELETE FROM music_provider_sessions_v1');
foreach([[3,9],[2,5],[1,4],[2,0]] as $i=>[$a,$b]){
    $id=$i+10;$native=$i+100;$record=$i?'selected'.$i:'selected';
    if($i)$db->exec("INSERT INTO tracks VALUES($native,12,1,'public');
        INSERT INTO artist_catalog_tracks_v181 VALUES($id,12,$native,4,1,'public');
        INSERT INTO music_provider_selections_v1 VALUES('site','$record',1000);
        INSERT INTO music_recordings_v1 VALUES('$record',12,$id,NULL,'asset',5)");
    foreach([$start=>$a,$mid=>$b] as $at=>$count)
        for($n=0;$n<$count;$n++)$play($at+$n,[3=>$id,4=>$record]);
}
foreach([[0=>'other'],[10=>9999],[12=>1],[13=>1],[14=>1],[15=>'revoked']] as $change)$play($mid,$change);
$play($until);
$scan=sw_album_scan_v3($db,$row,$until,[]);
$t=$scan['items'][0];
album_check($t['tracks']===[[10,3,9],[11,2,5],[12,1,4],[13,2,0]]&&$t['gains']===12&&$t['losses']===2,'Four-track positive and negative contributions reconcile');
album_check(sw_album_scan_v3($db,$row,$until,$scan)===$scan,'Restart at identical cutoff is idempotent');
$snap=['metrics'=>[],'run_source'=>'worker','pending'=>0,'incomplete'=>[]];
$ctl=[];$body=['through'=>$now,'events'=>[],'seq'=>72];
sw_ops_record($db,$row,$body,$snap,$ctl,$now,0);
$db->beginTransaction();
$db->exec("UPDATE music_provider_sessions_v1 SET state='revoked' WHERE rowid=(SELECT min(rowid) FROM music_provider_sessions_v1 WHERE created_ms>=".($mid*1000).")");
album_check(!sw_ops_current_cases($db,$row,$snap,$ctl,$now),'Same-cutoff correction withheld before delivery');
$body['seq']++;
sw_ops_record($db,$row,$body,$snap,$ctl,$now,0);
album_check(!$ctl['trend']['items']&&reset($ctl['cases'])['state']==='resolved','8 to 17 explicitly retires this trend');
$db->rollBack();

$db->beginTransaction();
for($i=0;$i<128;$i++){
    $key=sprintf('%064x',$i+1);
    $db->prepare("INSERT INTO music_provider_catalog_map_v1 VALUES('site',12,'album',?,?,'missing')")->execute([$key,1000+$i]);
}
$page=sw_album_scan_v3($db,$row,$until,[]);
album_check($page['examined']===128&&$page['deferred']===1&&!$page['complete'],'First 128 reviewed, last source unknown');
$page=sw_album_scan_v3($db,$row,$until,json_decode(json_encode($page),true));
album_check($page['complete']&&$page['examined']===129&&$page['items']===[$t],'Persisted cursor resumes at position 129');
$db->rollBack();
$db->beginTransaction();
for($i=0;$i<17;$i++){
    $key=sprintf('%064x',$i+1);$aid=1000+$i;$tid=2000+$i;
    $db->exec("INSERT INTO artist_catalog_albums_v181 VALUES($aid,12,44,'Public $aid',1,'public','2020-01-01','2020-01-01');
        INSERT INTO artist_catalog_tracks_v181 VALUES($tid,12,100,$aid,1,'public');
        INSERT INTO music_provider_selections_v1 VALUES('site','selected$tid',1000);
        INSERT INTO music_recordings_v1 VALUES('selected$tid',12,$tid,NULL,'asset',5)");
    $album=$db->query("SELECT * FROM artist_catalog_albums_v181 WHERE id=$aid")->fetch(PDO::FETCH_ASSOC);
    $db->prepare("INSERT INTO music_provider_catalog_map_v1 VALUES('site',12,'album',?,?,?)")
        ->execute([$key,$aid,$i?music_publish_native_stamp($album):'invalid']);
    foreach([$start=>5,$mid=>15] as $at=>$count)
        for($n=0;$n<$count;$n++)$play($at+$n,[3=>$tid,4=>"selected$tid"]);
}
$page=sw_album_scan_v3($db,$row,$until,[]);
album_check($page['verified']===16&&$page['rejected']===1&&$page['deferred']===1&&end($page['items'])['source']===$key,
    'Rejected binding frees an admission slot for the seventeenth source');
album_check(count(sw_album_scan_v3($db,$row,$until,$page)['items'])===17,'Later source retained alongside earlier valid releases');
$db->rollBack();
$granted=['scopes'=>'audience,music,store,vinyl']+$row;
$cover=['audience'=>['from'=>$start,'through'=>$until],'store'=>['from'=>$start,'through'=>$until]];
$insert=$db->prepare("INSERT INTO music_provider_ops_events_v1 VALUES('site','grant',?,?,?,'signup','{}')");
for($n=0;$n<=12;$n++)$insert->execute([hash('sha256','id'.$n),$n===12?$until:$start+$n,$now]);
$facts=sw_album_business_v3($db,$granted,$snap,$cover,$until);
album_check($facts['audience']['prior']['signup']===12&&!$facts['audience']['recent']['signup'],'Complete 12 to zero excludes event at exclusive end');
album_check(!isset(sw_album_business_v3($db,$granted,['incomplete'=>['audience']]+$snap,$cover,$until)['audience'])
    &&!isset(sw_album_business_v3($db,$granted,$snap,[],$until)['audience']),'Incomplete and missing periods remain unknown');
$group=['ref'=>$ref,'label'=>'Public release','album_source'=>$source,'open'=>2,'paid'=>3,'blocked'=>0];
$sale=['source'=>$source,'currency'=>'USD','gross'=>3,'net'=>0,'basis'=>hash('sha256','line')];
$v=['version'=>1,'until'=>$until,'sales'=>[$sale]];
$wire=['through'=>$now,'releases'=>[$group],'album_v3'=>$v]+$snap;
$scopes=explode(',',$granted['scopes']);
sw_album_validate_v3($wire,$scopes);
foreach([['version'=>2],['customer'=>'x'],['sales'=>[['gross'=>1]+$sale]],['sales'=>[['net'=>4]+$sale]]] as $change){
    try{sw_album_validate_v3(['album_v3'=>$change+$v]+$wire,$scopes);throw new RuntimeException('Invalid extension');}
    catch(MusicProviderV1Exception $e){album_check($e->httpStatus===422,'Invalid extension rejected');}
}
try{sw_album_validate_v3($wire,['music','vinyl']);throw new RuntimeException('Unscoped sales');}
catch(MusicProviderV1Exception $e){album_check($e->httpStatus===422,'Store scope required');}
$wire['album_business']=$facts;
$first=sw_album_insight_v3($granted,$wire,$t);
$wire['album_business']['audience']['recent']['signup']++;
$second=sw_album_insight_v3($granted,$wire,$t);
album_check(array_keys(array_diff_assoc($first['evidence'],$second['evidence']))===['marketing']
    &&$first['terms']===$second['terms'],'Late signup refreshes only Marketing, one question for unchanged terms');
$wire['album_v3']['sales'][0]['net']=null;
$third=sw_album_insight_v3($granted,$wire,$t);
album_check(array_keys(array_diff_assoc($second['evidence'],$third['evidence']))===['commerce']
    &&str_contains($third['notes'],'unknown'),'Partial refund leaves retained quantity unknown');
$revoked=sw_album_insight_v3($vinyl,$wire,$t);
album_check(array_keys($revoked['claims'])===['vinyl']&&$revoked['terms']!==$third['terms'],'Store revocation leaves scoped pressing demand');
$wire['releases'][0]['blocked']=1;$wire['playback_hold']=true;
album_check(sw_album_insight_v3($granted,$wire,$t)['hold']==='paid pressing and playback','Both operational risks precede campaign expansion');
echo "STONEWARD_ALBUM_V3=PASS\n";
