<?php
declare(strict_types=1);

if(PHP_SAPI!=='cli')exit(64);
require_once dirname(__DIR__).'/includes/stoneward-operations-v1.php';
require_once dirname(__DIR__).'/includes/music-provider-catalog-sync-v1.php';
$db=new PDO('sqlite::memory:');
$db->setAttribute(PDO::ATTR_ERRMODE,PDO::ERRMODE_EXCEPTION);
sw_ops_install($db);
function evidence_check(bool $ok,string $label):void {
    if(!$ok)throw new RuntimeException($label);
    echo "PASS $label\n";
}
$now=time();
$row=['site_id'=>'site','workspace_id'=>12,'site_revision'=>7,'grant_id'=>'grant','approved'=>$now-200000,
    'scopes'=>'health,store,music,vinyl,audience','access_state'=>'active','seq'=>5,'last_seen'=>$now,'verified_to'=>$now];
$ref=hash('sha256','one');$source=hash('sha256','stoneward-release:id:stable-1');
$g=['ref'=>$ref,'album_source'=>$source,'open'=>20,'blocked'=>0,'paid'=>1,'label'=>'Public sender label'];
$packet=['ops_version'=>2,'run_source'=>'worker','releases'=>[$g]];
$scopes=sw_ops_scopes($row['scopes']);
foreach([[['vinyl'],$packet],[$scopes,['releases'=>[$g,['ref'=>hash('sha256','two')]+$g]]+$packet]] as [$allow,$bad]){
    try{sw_ops_v2_fields($bad,$allow);throw new RuntimeException('Ineligible album accepted');}
    catch(MusicProviderV1Exception $e){evidence_check($e->httpStatus===422,'Rejected missing scope or ambiguous album');}
}
$snap=sw_ops_v2_fields($packet,$scopes)+['metrics'=>['vinyl_threshold'=>20]];
$cases=sw_ops_cases($row,$snap,[]);
$first=reset($cases);$key=$first['key'];
$snap['releases'][0]['blocked']=1;
$cases=sw_ops_cases($row,$snap,$cases);
evidence_check(count($cases)===2&&$cases[$key]['state']==='open'&&$cases[$key]['hold_question'],'Paid hold preserves demand and defers promotion');
$snap['releases'][0]['open']=21;
$next=sw_ops_cases($row,$snap,$cases);
evidence_check($next[$key]['revision']!==$cases[$key]['revision']&&$next[$key]['episode']===$first['episode'],'Count update preserves decision episode');
$held=sw_ops_cases($row,['incomplete'=>['vinyl'],'releases'=>[]]+$snap,$next);
evidence_check(count(array_filter(array_column($held,'uncertain')))===2,'Incomplete coverage holds both cases');
$cleared=sw_ops_cases($row,['releases'=>[['open'=>21]+$g]]+$snap,$held);
evidence_check(!$cleared[$key]['hold_question']&&count(array_filter($cleared,fn($c)=>$c['state']==='resolved'))===1,'Only the fulfillment hold clears');
$reopen=sw_ops_cases($row,$snap,sw_ops_cases($row,['releases'=>[]]+$snap,$cleared));
evidence_check($reopen[$key]['episode']!==$first['episode'],'A new threshold crossing starts a distinct episode');
$db->exec("CREATE TABLE artist_catalog_albums_v181(id INT,workspace_id INT,source_album_id INT,title TEXT,is_published INT,visibility TEXT);
    CREATE TABLE music_provider_catalog_map_v1(site_id TEXT,workspace_id INT,kind TEXT,source_key TEXT,catalog_id INT,native_revision TEXT);
    CREATE TABLE music_provider_publish_grants_v1(site_id TEXT,site_revision INT,enabled INT);
    CREATE TABLE albums(id INT,workspace_id INT,is_published INT,visibility TEXT);
    INSERT INTO artist_catalog_albums_v181 VALUES(4,12,44,'Verified public release',1,'public'),(5,12,45,'Verified public release',1,'public');
    INSERT INTO albums VALUES(44,12,1,'public'),(45,12,1,'public');
    INSERT INTO music_provider_publish_grants_v1 VALUES('site',7,1)");
$album=$db->query("SELECT * FROM artist_catalog_albums_v181 WHERE id=4")->fetch(PDO::FETCH_ASSOC);
$db->prepare("INSERT INTO music_provider_catalog_map_v1 VALUES('site',12,'album',?,4,?)")
    ->execute([$source,music_publish_native_stamp($album)]);
$ctl=['cases'=>$next];
$bound=sw_ops_current_cases($db,$row,$snap,$ctl,$now);
evidence_check(str_contains($bound[$key]['summary'],'Verified public release')&&str_contains($bound[$key]['summary'],'#4')
    &&!str_contains($bound[$key]['summary'],'Public sender label'),'Same-title releases resolved by workspace, site and album key');
$legacy=$snap;unset($legacy['releases'][0]['album_source']);
$legacyCases=sw_ops_current_cases($db,$row,$legacy,$ctl,$now);
evidence_check($legacyCases[$key]['state']==='open'&&!str_contains($legacyCases[$key]['summary'],'Verified public release')
    &&!str_contains($legacyCases[$key]['summary'],'Public sender label'),'Legacy releases retain decisions without inferring album membership by title');
evidence_check(!sw_ops_verified_albums($db,['site_id'=>'another']+$row,$snap)
    &&!sw_ops_verified_albums($db,['site_revision'=>8]+$row,$snap)
    &&!sw_ops_verified_albums($db,$row,['incomplete'=>['music']]+$snap),'A site, permission or partial catalog mismatch removes attribution');
$published=sw_ops_album_stamp($db,['snapshot'=>json_encode($snap)]+$row);
evidence_check($published!==''&&!sw_ops_verified_albums($db,['workspace_id'=>9]+$row,$snap)
    &&!sw_ops_verified_albums($db,['scopes'=>'vinyl']+$row,$snap),'Workspace mismatch and music withdrawal remove album access');
evidence_check(sw_ops_current_cases($db,['access_state'=>'revoked']+$row,$snap,$ctl,$now)===[]
    &&sw_ops_album_stamp($db,['access_state'=>'revoked','snapshot'=>json_encode($snap)]+$row)==='','Site disconnection strips album mapping and case context');
$db->exec("UPDATE artist_catalog_albums_v181 SET title='New name' WHERE id=4");
evidence_check(!sw_ops_verified_albums($db,$row,$snap),'Unconfirmed catalog edit held for reconciliation');
$album['title']='New name';
$db->prepare("UPDATE music_provider_catalog_map_v1 SET native_revision=?")->execute([music_publish_native_stamp($album)]);
evidence_check(sw_ops_verified_albums($db,$row,$snap)[$ref]['title']==='New name','A synchronized rename remains mapped');
$db->exec('UPDATE albums SET is_published=0 WHERE id=44');
evidence_check(sw_ops_album_stamp($db,['snapshot'=>json_encode($snap)]+$row)==='','Hidden player album invalidates card');
$db->exec('UPDATE albums SET is_published=1;UPDATE music_provider_publish_grants_v1 SET enabled=0');
evidence_check(!sw_ops_verified_albums($db,$row,$snap),'Revoked catalog mapping is absent at read time');
$play=static fn($m,$prior=[])=>sw_ops_cases($row,['metrics'=>$m],$prior);
$bad=$play(['stream_attempts'=>8,'stream_failures'=>3]);
foreach([[8,0,0],[8,1,100],[8,8,0],[4,4,100]] as [$n,$ok,$ms]){
    $unknown=$play(['stream_attempts'=>$n,'stream_starts'=>$ok,'stream_p95_ms'=>$ms],$bad);
    evidence_check(!empty(reset($unknown)['uncertain'])&&reset($unknown)['state']==='open','No false recovery with sparse or missing outcomes');
}
$healthy=$play(['stream_attempts'=>8,'stream_starts'=>8,'stream_p95_ms'=>150],$unknown);
evidence_check(reset($healthy)['state']==='resolved','Verified healthy starts establish recovery');
$outage=$play(['stream_attempts'=>8,'stream_failures'=>3,'stream_progress'=>17]);
$sample=['stream_attempts'=>8,'stream_starts'=>8,'stream_p95_ms'=>150];
$same=$play(['stream_progress'=>17]+$sample,$outage);
$late=$play(['stream_progress'=>18]+$sample,$same);
evidence_check(!empty(reset($same)['uncertain'])&&reset($late)['state']==='resolved','Aging out failures is insufficient until a fresh start is confirmed');
$miss=['last_seen'=>null,'verified_to'=>null]+$row;
evidence_check(sw_ops_status($miss,[],$now)==='stale'&&sw_ops_status(['approved'=>$now]+$miss,[],$now)==='awaiting'
    &&sw_ops_status(['access_state'=>'pending']+$miss,[],$now)==='pending','First snapshot grace starts at approval');
$control=[];$manual=['metrics'=>['worker_at'=>$now],'run_source'=>'manual','pending'=>0];
sw_ops_record($db,$row,['seq'=>10,'events'=>[],'through'=>$now],$manual,$control,$now,0);
evidence_check(!empty($control['cases'])&&$control['last_manual']===$now&&empty($control['last_worker']),'Manual success after scheduled failure leaves delivery overdue');
$worker=['run_source'=>'worker']+$manual;
sw_ops_record($db,$row,['seq'=>11,'events'=>[],'through'=>$now],$worker,$control,$now,0);
evidence_check($control['last_worker']===$now&&reset($control['cases'])['state']==='resolved','Confirmed scheduled receipt restores worker health');
$insert=$db->prepare("INSERT INTO music_provider_ops_events_v1 VALUES('site','grant',?,?,?,?,?)");
foreach([['refund','USD',400,0],['purchase','USD',1200,0],['purchase','CAD',1100,-86400],
    ['signup','',0,0],['paid_activation','',0,0],['canceled','',0,0],['resumed','',0,0]] as $i=>[$type,$currency,$amount,$delay])
    $insert->execute([$i,$now+$delay,$now,$type,json_encode(compact('type','currency','amount'))]);
$scan=static function(int $start)use($db,$scopes,$now,$row){
    $s=[];$coverage=array_fill_keys($scopes,['from'=>$start,'through'=>$now+1]);
    sw_ops_business($db,['site','grant'],$scopes,$s,$coverage,$now+1);
    return array_column(sw_ops_cases($row,$s,[]),null,'kind');
};
$noStore=['incomplete'=>['store']];$noAudience=['incomplete'=>['audience']];
sw_ops_business($db,['site','grant'],$scopes,$noStore,[],$now+1);
sw_ops_business($db,['site','grant'],$scopes,$noAudience,[],$now+1);
evidence_check(isset($noStore['membership'],$noAudience['finance'])&&!isset($noStore['finance'])&&!isset($noAudience['membership']),
    'Incomplete dataset is excluded without hiding an independently covered one');
$a=$scan(1);
evidence_check(str_contains($a['purchases']['summary'],'USD 12.00')&&str_contains($a['purchases']['summary'],'CAD 0.00 (previous 11.00)')
    &&str_contains($a['membership']['summary'],'cancellations')&&isset($a['audience']),'Sales stay separated by currency and membership events stay distinct');
evidence_check(!str_contains($scan($now-500)['purchases']['summary'],'previous'),'No prior comparison when coverage is missing');
$db->exec("DELETE FROM music_provider_ops_events_v1 WHERE event_type='refund'");
$insert->execute([10,$now,$now,'refund',json_encode(['type'=>'refund','currency'=>'EUR','amount'=>4500])]);
$b=$scan(1);
evidence_check($a['commerce_review']['revision']!==$b['commerce_review']['revision']
    &&str_contains($b['commerce_review']['summary'],'EUR 45.00'),'Same-count refund adjustment changes the evidence revision');
echo "STONEWARD_DECISION_EVIDENCE_V1=PASS\n";
