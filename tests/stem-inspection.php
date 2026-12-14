<?php
declare(strict_types=1);
require_once __DIR__.'/../includes/stem-inspection.php';
function can_manage_track_production(array $track,array $user): bool{return true;}
function inspection_check(bool $ok,string $reason): void{if(!$ok)throw new RuntimeException($reason);}
function inspection_denied(callable $op,int $code): void{
    try{$op();}
    catch(DomainException $e){inspection_check($e->getCode()===$code,$e->getMessage());return;}
    throw new RuntimeException('Missing inspection guard '.$code);
}
$pdo=new PDO('sqlite::memory:',null,null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC]);
$pdo->exec("PRAGMA foreign_keys=ON;
    CREATE TABLE users (id INT UNSIGNED PRIMARY KEY, is_active INTEGER);
    INSERT INTO users VALUES(1,1),(2,1),(3,1),(9,1);
    CREATE TABLE artist_workspaces_v181(id INTEGER PRIMARY KEY,artist_user_id INTEGER);
    INSERT INTO artist_workspaces_v181 VALUES(10,1),(20,2);
    CREATE TABLE tracks(id INTEGER PRIMARY KEY,workspace_id INTEGER,owner_user_id INTEGER,producer_user_id INTEGER,audio_path TEXT,updated_at TEXT);
    INSERT INTO tracks VALUES(11,10,1,3,'Private song','a'),(12,10,1,3,'Other master','b'),(22,20,2,1,'Other artist','c');
    CREATE TABLE track_projects(id INTEGER PRIMARY KEY,track_id INTEGER,workspace_id INTEGER);
    INSERT INTO track_projects VALUES(101,11,10),(102,22,20);
    CREATE TABLE track_stems(id INTEGER PRIMARY KEY,track_id INTEGER,workspace_id INTEGER,project_id INTEGER,
        file_path TEXT,updated_at TEXT,rpp_fx_summary TEXT,is_active INTEGER);
    INSERT INTO track_stems VALUES(111,11,10,101,'Secret filename','now','',1),(222,22,20,102,'Foreign filename','now','',1)");
inspection_check(!stem_inspection_ready($pdo),'uninstalled');
stem_soundbase_install($pdo);stem_soundbase_install($pdo);
inspection_check(stem_soundbase_ready($pdo)&&stem_inspection_ready($pdo),'repeat upgrade');
$owner=['id'=>1];
$send=static fn(array $in,int $uid=1,int $track=11)=>stem_inspection_handle($pdo,['id'=>$uid],$track,$in);
$context=stem_inspection_context($pdo,$owner,11);
$sample=['key'=>'master','fingerprint'=>str_repeat('b',64),'duration'=>222002,'channels'=>2,'peakAt'=>220400,
    'peak'=>0,'lufs'=>-17.2,'fullScale'=>120,'rightPct'=>50,'correlation'=>-.96,'crest'=>13,'quietMs'=>25,'quietPct'=>2.5,
    'omitted'=>0,'bands'=>[10,20,35,25,10],'wave'=>array_fill(0,96,28),'events'=>[['code'=>'clip','from'=>220400,'to'=>220430,'value'=>120]]];
$stem=array_replace($sample,['key'=>'stem-111','fingerprint'=>str_repeat('e',64)]);
$save=['action'=>'save','revision'=>$context['revision'],'version'=>1,'skipped'=>0,'sources'=>[$sample,$stem]];
inspection_denied(fn()=>$send(array_replace($save,['revision'=>'old'])),409);
foreach([['key'=>'stem-222'],['wave'=>[2]],['fingerprint'=>'no'],['duration'=>42],['peak'=>INF],['events'=>[['code'=>'ai_generated','from'=>2,'to'=>8,'value'=>1]]]] as $change){
    inspection_denied(fn()=>$send(array_replace($save,['sources'=>[array_replace($sample,$change)]])),422);
}
inspection_denied(fn()=>$send(array_replace($save,['sources'=>[$sample,$sample]])),422);
$save['sources'][0]['audio']='Never store this';$save['sources'][0]['events'][0]['note']='Private text';
$id=$send($save)['id'];
inspection_check($send($save)['id']===$id&&count($send(['action'=>'list'])['runs'])===1,'idempotent save');
$read=['action'=>'read','id'=>$id];$remove=['action'=>'remove','id'=>$id];
foreach([2,3,9] as $other){
    foreach([$read,$remove,$save,['action'=>'list']] as $action)inspection_denied(fn()=>$send($action,$other),403);
}
inspection_denied(fn()=>$send($read,2,22),404);
inspection_denied(fn()=>$send($remove,1,12),404);
inspection_denied(fn()=>$send(['action'=>'feedback','id'=>$id]),422);
$restored=$send($read);
inspection_check($restored['sources']==[$sample,$stem],'preserve markers while discarding unrecognized fields');
inspection_check(!str_contains(json_encode($restored),'Private')&&!str_contains(json_encode($restored),'Secret'),'no paths or labels');
$solo=array_replace($save,['sources'=>[$sample],'revision'=>stem_inspection_context($pdo,$owner,12)['revision']]);
inspection_check($send($solo,1,12)['id']!==$id,'master without stems');
$oldExport=$send(['action'=>'prepare_report','scope'=>'inspection','id'=>$id]);
$oldBody=json_decode($oldExport['document'],true,16,JSON_THROW_ON_ERROR);
inspection_check($oldBody['sources'][0]['screening']===null&&$oldBody['sources'][0]['markers'][0]['code']==='clip','technical report without opt-in screening');
$pdo->exec("UPDATE track_stems SET updated_at='changed' WHERE id=111");
inspection_denied(fn()=>$send($read),409);
$pdo->exec("UPDATE track_stems SET updated_at='now',workspace_id=20 WHERE id=111");
inspection_denied(fn()=>$send($read),403);
$pdo->exec("UPDATE track_stems SET workspace_id=10 WHERE id=111");
foreach([3=>'origin_signal',4=>'provenance',5=>'preview',6=>'feedback',7=>'report'] as $phase=>$kind){
    $stmt=$pdo->prepare('INSERT INTO stem_inspection_events (event_id,run_id,source_key,phase,kind,marker_no,schema_version,actor_user_id,created_at,evidence_json) VALUES (?,?,?,?,?,0,1,1,?,?)');
    $stmt->execute([hash('sha256',$kind),$id,'stem-111',$phase,$kind,time(),'{}']);
}
inspection_check((int)$pdo->query("SELECT COUNT(*) FROM stem_inspection_events WHERE run_id='$id' AND marker_no=0")->fetchColumn()===5,'five phase contracts');
inspection_check((int)$pdo->query("SELECT COUNT(*) FROM stem_inspection_events WHERE run_id='$id' AND phase=4 AND marker_no IS NULL AND parent_event IS NULL")->fetchColumn()===2,'v1 private provenance');
try{$stmt->execute([hash('sha256','invalid'),$id,'stem-111',3,'report',time(),'{}']);throw new RuntimeException('invalid phase accepted');}
catch(PDOException){}
$send($remove);
inspection_denied(fn()=>$send($read),404);
foreach(['sources','markers','events'] as $table){
    inspection_check(!(int)stem_soundbase_query($pdo,"SELECT COUNT(*) FROM stem_inspection_{$table} WHERE run_id=?",[$id])->fetchColumn(),'cascade '.$table);
}
inspection_check(!(int)$pdo->query('SELECT COUNT(*) FROM stem_listening_reviews')->fetchColumn(),'inspection never creates a listening receipt');
echo "STEM_INSPECTION_STORAGE=PASS artist scope, stale revisions, master-only projects, idempotent upgrades, numeric data, deletion and all seven phases\n";
// Phase 3 is an opt-in extension to a private report. No endpoint accepts a verdict.
$origin=['model'=>'vp3-fp1','score'=>990,'reason'=>'ok','sections'=>[
    ['from'=>0,'to'=>15000,'score'=>975,'reason'=>'ok'],
    ['from'=>15000,'to'=>30000,'score'=>null,'reason'=>'sparse']
]];
$tagged=array_replace($sample,['origin'=>$origin,'duration'=>30000,'peakAt'=>1000,
    'events'=>[['code'=>'peak','from'=>1000,'to'=>1001,'value'=>-2.0]]]);
$short=array_replace($tagged,['key'=>'stem-111','duration'=>9000,
    'origin'=>['model'=>'vp3-fp1','score'=>null,'reason'=>'short','sections'=>[]]]);
$v2=array_replace($save,['version'=>2,'sources'=>[$tagged,$short]]);
inspection_denied(fn()=>$send(array_replace($v2,['version'=>1])),422);
inspection_denied(fn()=>$send(array_replace($save,['version'=>2])),422);
foreach([['model'=>'future'],['score'=>1001],['score'=>true],['score'=>-1],['score'=>null],['score'=>9.1],
    ['score'=>'12'],['reason'=>'ai_generated'],['reason'=>'short','score'=>null,'sections'=>[]],['sections'=>[]],
    ['sections'=>[array_replace($origin['sections'][0],['from'=>1]),$origin['sections'][1]]],
    ['sections'=>[$origin['sections'][0],array_replace($origin['sections'][1],['to'=>30001])]],
    ['sections'=>[$origin['sections'][0],array_replace($origin['sections'][1],['score'=>522])]]] as $bad){
    $altered=$v2;
    $altered['sources'][0]['origin']=array_replace($origin,$bad);
    inspection_denied(fn()=>$send($altered),422);
}
$contaminated=$v2;
$contaminated['sources'][0]['origin']+=['audio'=>'Private','artist'=>'Private','phase'=>6,'asset_id'=>'Privileged'];
$contaminated['sources'][0]['origin']['sections'][0]['note']='Ignored';
$contaminated['events']=[['phase'=>4,'kind'=>'provenance']];
$oid=$send($contaminated)['id'];
inspection_check($send($v2)['id']===$oid,'idempotent after filtering extra fields');
$get=['action'=>'read','id'=>$oid];
$roundtrip=$send($get)['sources'];
inspection_check($roundtrip==[$tagged,$short]&&array_column($roundtrip,'origin')===[$origin,$short['origin']],'private origin history round trip');
inspection_check((int)$pdo->query("SELECT COUNT(*) FROM stem_inspection_events WHERE phase=3 AND kind='origin_signal'
    AND actor_user_id=1 AND asset_id IS NULL AND run_id='$oid'")->fetchColumn()===2,'one evidence record per source');
inspection_check((int)$pdo->query("SELECT finding_count FROM stem_inspection_runs WHERE run_id='$oid'")->fetchColumn()===3,'includes one review passage');
foreach([2,3,9] as $other){
    inspection_denied(fn()=>$send($get,$other),403);
    inspection_denied(fn()=>$send($v2,$other),403);
    inspection_denied(fn()=>$send(['action'=>'remove','id'=>$oid],$other),403);
}
$pdo->exec("UPDATE tracks SET updated_at='different' WHERE id=11");
inspection_denied(fn()=>$send($get),409);
$pdo->exec("UPDATE tracks SET updated_at='a' WHERE id=11");
$pdo->exec("DELETE FROM stem_inspection_events WHERE run_id='$oid' AND source_key='master'");
inspection_denied(fn()=>$send($get),409);
$send(['action'=>'remove','id'=>$oid]);
inspection_check((int)$pdo->query("SELECT COUNT(*) FROM stem_inspection_events WHERE run_id='$oid'")->fetchColumn()===0,'private evidence deleted');
inspection_check((int)$pdo->query('SELECT COUNT(*) FROM stem_inspection_events')->fetchColumn()===1,'unrelated song evidence retained');
inspection_check((int)$pdo->query('SELECT COUNT(*) FROM stem_listening_reviews')->fetchColumn()===0,'no external listening receipt');
echo "STEM_ORIGIN_STORAGE=PASS private actor, bounds, window partition, consent isolation, deduplication, stale and missing evidence\n";

// Phase 4 uses the installed inspection tables and existing private Studio ledgers.
$history=['action'=>'history','revision'=>$context['revision']];
inspection_check(in_array('credits',$send($history)['gaps'],true),'legacy tables reported as missing');
foreach([2,3,9] as $other)inspection_denied(fn()=>$send($history,$other),403);
inspection_denied(fn()=>$send(['action'=>'history']),409);
inspection_denied(fn()=>$send(['action'=>'provenance','actor_user_id'=>1]),422);
$pdo->exec("ALTER TABLE tracks ADD COLUMN created_at DATETIME;
    ALTER TABLE track_projects ADD COLUMN created_at DATETIME;
    ALTER TABLE track_projects ADD COLUMN imported_at DATETIME;
    ALTER TABLE track_projects ADD COLUMN rpp_file_name TEXT;
    ALTER TABLE track_projects ADD COLUMN source_zip_name TEXT;
    ALTER TABLE track_stems ADD COLUMN stem_role TEXT;
    ALTER TABLE track_stems ADD COLUMN rpp_track_guid TEXT;
    ALTER TABLE track_stems ADD COLUMN created_at DATETIME;
    UPDATE tracks SET created_at='2026-01-01 10:00:00';
    UPDATE track_projects SET rpp_file_name='Secret.rpp',imported_at='2026-01-01 11:00:00';
    UPDATE track_stems SET stem_role='Vocal',rpp_track_guid='Secret',created_at='2026-01-02 10:00:00',
        updated_at='2026-01-03 12:00:00',rpp_fx_summary='Recorded input: Secret · Recorded tempo: 98 BPM' WHERE id=111;
    INSERT INTO track_stems(id,track_id,workspace_id,project_id,file_path,updated_at,rpp_fx_summary,is_active,rpp_track_guid) VALUES
        (112,11,10,101,'Secret','2026-01-04 10:00:00','Recorded input: Secret · Recorded tempo: 98 BPM · Take of stem: 111',1,''),
        (113,11,10,101,'Secret','2026-01-04 10:00:00','Take of stem: 222',1,''),
        (114,11,10,101,'Secret','2026-01-04 10:00:00','Take of stem: 111 · V213 take archive: Secret',1,''),
        (115,11,10,101,'Secret','2026-01-04 10:00:00','Empty recording track',1,''),
        (116,11,10,101,'Secret','2026-01-04 10:00:00','',1,'Secret');
    CREATE TABLE track_credits(id INTEGER,track_id INTEGER,workspace_id INTEGER,display_name TEXT,contribution_role TEXT,created_at DATETIME);
    INSERT INTO track_credits VALUES(1,11,10,'Casey','Guitar','2026-01-02 11:00:00'),(2,11,20,'Secret','Other',NULL),(3,12,10,'Secret','Other',NULL);
    CREATE TABLE stem_mix_saves(id INTEGER,user_id INTEGER,track_id INTEGER,mix_json TEXT,created_at DATETIME,updated_at DATETIME);
    INSERT INTO stem_mix_saves VALUES(8,1,11,'Secret',NULL,'2026-01-02 11:30:00'),(9,2,11,'Secret',NULL,NULL);
    CREATE TABLE agent_edit_events(id INTEGER,user_id INTEGER,project_id INTEGER,editor_kind TEXT,source_kind TEXT,
        playhead_seconds DECIMAL(12,4),changes_json TEXT,request_text TEXT,created_at DATETIME)");
$edit=$pdo->prepare("INSERT INTO agent_edit_events VALUES(?,?,?,?,?,1.23,?,'Secret','2026-01-02 11:15:00')");
foreach([[1,1,11,'stem','agent','stems.111.pan'],[2,1,11,'stem','manual','masterVolume'],[3,1,11,'stem','manual','playhead'],
    [4,1,11,'stem','manual','stems.222.volume'],[5,2,11,'stem','manual','stems.111.pan'],[6,1,12,'stem','manual','plugins'],
    [7,1,11,'video','manual','plugins']] as $e){
    $field=array_pop($e);
    $edit->execute([...$e,json_encode([['path'=>$field,'after'=>'Secret']])]);
}
inspection_denied(fn()=>$send($history),409);
$ctx=stem_inspection_context($pdo,$owner,11);
$history['revision']=$ctx['revision'];
$review=$pdo->prepare("INSERT INTO stem_listening_reviews(id,request_id,user_id,track_id,media_revision,consent_version,input_sha256,
    from_ms,frames,variant,model,state,created_at,sent_at,family,concern,recipe,assessment)
    VALUES(?,?,?,?,?,1,?,5200,96000,'A','Secret',?,1780000000,?,'vocal','dynamics','neutral','Secret')");
foreach([[1,1,11,'completed'],[2,1,11,'not_sent'],[3,2,11,'completed'],[4,1,12,'completed'],[5,1,11,'sending']] as [$n,$u,$t,$state]){
    $review->execute([$n,str_repeat((string)$n,32),$u,$t,$n===1?$ctx['listening_revision']:str_repeat('d',64),str_repeat('c',64),
        $state,$n===2?null:1780000001]);
}
$pdo->exec("INSERT INTO stem_soundbase_assets(asset_id,review_id,recipe,learned_from,output_sha256,created_at,removed_at,content)
    VALUES('aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa',1,'soften',4,'Secret',1780000002,1780000003,'Secret')");
$take=array_replace($short,['key'=>'stem-112']);
$full=array_replace($v2,['revision'=>$ctx['revision'],'sources'=>[$tagged,$short,$take],
    'provenance'=>['kind'=>'Secret','edits'=>9000],'parent_event'=>'Secret']);
$run=$send($full)['id'];
inspection_check($run===$send($full)['id'],'repeat snapshot');
inspection_check((int)$pdo->query("SELECT COUNT(*) FROM stem_inspection_events p JOIN stem_inspection_events o
    ON p.parent_event=o.event_id AND p.source_key=o.source_key AND p.run_id=o.run_id AND p.actor_user_id=o.actor_user_id
    WHERE p.run_id='$run' AND p.phase=4 AND p.kind='provenance' AND o.phase=3 AND p.actor_user_id=1")->fetchColumn()===3,'typed source to origin links');
$feed=$send($history);
inspection_check(!$feed['gaps']&&!$feed['before']&&!str_contains(json_encode($feed),'Secret'),'complete redacted history');
$items=$feed['items'];$dates=array_column($items,'at');$sorted=$dates;rsort($sorted);
inspection_check($dates===$sorted,'newest first');
$ofKind=static fn(string $kind)=>array_values(array_filter($items,static fn($i)=>$i['kind']===$kind));
$byKey=array_column(array_filter($items,static fn($i)=>$i['group']==='sources'),null,'key');
inspection_check($byKey['stem-111']['kind']==='recording'&&$byKey['stem-112']['parent']==='stem-111'&&
    $byKey['stem-113']['parent']===null&&$byKey['stem-114']['kind']==='pending'&&!isset($byKey['stem-115'])&&
    $byKey['stem-116']['kind']==='reaper'&&count($ofKind('project_reaper'))===1,'recordings, committed and provisional takes, foreign link and REAPER');
inspection_check(count($ofKind('manual'))===1&&count($ofKind('agent'))===1&&$ofKind('agent')[0]['keys']===['stem-111']&&
    $ofKind('agent')[0]['controls']===['Pan']&&$ofKind('agent')[0]['position']===1230,'private edits and safe paths');
inspection_check(count($ofKind('credit'))===1&&$ofKind('credit')[0]['name']==='Casey'&&count($ofKind('saved_mix'))===1,'scoped credits and mixes');
$receipts=array_column($ofKind('review'),null,'review');
inspection_check(count($receipts)===3&&$receipts[1]['current']&&$receipts[1]['to']===7200&&$receipts[1]['recipe']==='neutral'
    &&!$receipts[2]['current']&&!isset($receipts[2]['family'])&&$receipts[2]['state']==='not_sent'&&$receipts[5]['state']==='unconfirmed',
    'listening receipts, no artificial success');
inspection_check($ofKind('reference')[0]['applied']==='soften'&&$ofKind('reference')[0]['preference']&&$ofKind('removed')[0]['review']===1,
    'derived output history retained after removal');
$reports=array_column($ofKind('report'),null,'key');
inspection_check($reports['master']['snapshot']['marked']===1&&$reports['stem-112']['snapshot']['source']['parent']==='stem-111'
    &&$reports['master']['snapshot']['project']===['credits'=>1,'edits'=>4,'mixes'=>1,'reviews'=>1],'source and project snapshot');
require_once __DIR__.'/../includes/stem-soundbase-report.php';
function user_has_role(string $name,array $u):bool{return $name==='admin'&&$u['id']===9;}
$totals=static fn()=>stem_correction_totals($pdo,['id'=>9]);
inspection_denied(fn()=>stem_correction_totals($pdo,$owner),403);
$target=['action'=>'correction_proposal','id'=>$run,'key'=>'stem-111','marker'=>0,'fingerprint'=>$short['fingerprint']];
$hint=$send($target);
inspection_check($hint['count']===0&&$hint['amount']===10,'initial suggestion');
foreach([2,3,9] as $uid)inspection_denied(fn()=>$send($target,$uid),403);
inspection_denied(fn()=>$send($target,1,12),404);
inspection_denied(fn()=>$send(array_replace($target,['fingerprint'=>str_repeat('a',64)])),409);
inspection_denied(fn()=>$send(array_replace($target,['marker'=>1])),404);
$reading=['peak'=>-1.5,'rms'=>-11.6,'full'=>0,'right'=>48,'audio'=>'Secret'];
$review=array_replace($target,['action'=>'correction_review','stamp'=>$hint['stamp'],'choice'=>'adjust','scope'=>'history',
    'mode'=>'solo','nonce'=>str_repeat('1',32),'amount'=>50,'from'=>0,'to'=>2600,'before'=>$reading,'after'=>$reading,
    'parent_event'=>'Secret','audio'=>'Secret']);
foreach([['stamp'=>'bad'],['scope'=>'public'],['choice'=>'accept'],['amount'=>99],['mode'=>'master'],['to'=>8001],
    ['wav'=>'fake'],['after'=>array_replace($reading,['full'=>-1])]] as $change)
    inspection_denied(fn()=>$send(array_replace($review,$change)),isset($change['stamp'])?409:422);
$first=$send($review);
inspection_check($send($review)===$first&&$send($target)===$hint&&$totals()['adjust']===0,'history only and deduplicated retry');
inspection_denied(fn()=>$send(array_replace($review,['amount'=>47])),409);
$review['nonce']=str_repeat('2',32);$review['scope']='song';
$adjusted=$send($review);
inspection_check($send($target)['amount']===30&&$send($target)['count']===1&&$totals()['adjust']===0,'song preference stays private');
$alter=static fn(string $action)=>['action'=>'correction_'.$action]+$adjusted;
inspection_denied(fn()=>$send($alter('undo'),3),403);
inspection_denied(fn()=>$send($alter('undo'),1,12),404);
$send($alter('undo'));inspection_check($send($target)===$hint,'undo excludes');
$send($alter('redo'));inspection_check($send($target)['amount']===30,'redo restores');
$review['nonce']=str_repeat('3',32);$review['scope']='workspace';
inspection_denied(fn()=>$send($review),409);
$review['stamp']=$send($target)['stamp'];$review['choice']='reject';$review['amount']=12;
$last=$send($review);
inspection_check($send($target)['amount']<30&&$totals()['reject']===1&&$totals()['adapted']===1,'reject softens the next choice');
$send(['action'=>'correction_forget']+$last);$send($alter('forget'));$send($alter('redo'));
inspection_check($send($target)===$hint&&$totals()['reject']===0,'forget is permanent');
$decisions=$send(['action'=>'corrections']);
inspection_check(count($decisions['choices'])===3&&!str_contains(json_encode($decisions),'Secret'),'redacted personal history');
inspection_check((int)$pdo->query("SELECT COUNT(*) FROM stem_inspection_events f JOIN stem_inspection_events p ON f.parent_event=p.event_id
    JOIN stem_inspection_events s ON p.parent_event=s.event_id WHERE f.phase=6 AND p.phase=5 AND s.phase=4 AND f.run_id='$run'
    AND f.marker_no=p.marker_no AND f.source_key=p.source_key AND f.actor_user_id=1 AND p.actor_user_id=1")->fetchColumn()===3,'exact decision lineage');
$masterTarget=array_replace($target,['key'=>'master','fingerprint'=>$tagged['fingerprint']]);
$masterReview=array_replace($review,$masterTarget,['action'=>'correction_review','choice'=>'accept','mode'=>'master',
    'amount'=>10,'stamp'=>$send($masterTarget)['stamp'],'nonce'=>str_repeat('4',32)]);
inspection_denied(fn()=>$send($masterReview),422);
$otherReport=$send(array_replace($solo,['revision'=>stem_inspection_context($pdo,$owner,12)['revision']]),1,12)['id'];
$otherTarget=array_replace($masterTarget,['id'=>$otherReport,'fingerprint'=>$sample['fingerprint']]);
inspection_check($send($otherTarget,1,12)['count']===0,'matching requires the same kind of issue');
$send($masterReview+['wav'=>str_repeat('d',64)]);
inspection_check($send($otherTarget,1,12)['count']===0,'peak decisions do not affect clipping');
$otherPeak=$send(array_replace($solo,['revision'=>stem_inspection_context($pdo,$owner,12)['revision'],
    'sources'=>[array_replace($sample,['events'=>$tagged['events']])]]),1,12)['id'];
$otherTarget['id']=$otherPeak;
inspection_check($send($otherTarget,1,12)['count']===1,'workspace feedback follows the same artist to another song');
inspection_check($totals()['copies']===1&&$totals()['accept']===1,'master fingerprint and aggregate');
require __DIR__.'/stem-inspection-report.php';
require __DIR__.'/stem-learning.php';
echo "STEM_CORRECTION_LEARNING=PASS owner, lineage, scopes, weighting, undo, redo, forgetting and admin totals\n";
$pdo->exec("UPDATE tracks SET updated_at='changed' WHERE id=11");
inspection_denied(fn()=>$send($makeReport),409);
inspection_check($send($verifyReport)['matched']&&!$send($verifyReport)['current'],'older copy verified only as a past revision');
inspection_denied(fn()=>$send($target),409);
inspection_denied(fn()=>$send($history),409);
$history['revision']=stem_inspection_context($pdo,$owner,11)['revision'];
$old=array_filter($send($history)['items'],static fn($r)=>$r['kind']==='report'&&!$r['current']);
inspection_check(count($old)===3,'older versions retained with stale labels');
$pdo->exec("DELETE FROM stem_inspection_events WHERE run_id='$run' AND phase=4");
$old=array_filter($send($history)['items'],static fn($r)=>$r['kind']==='report'&&$r['snapshot']===null);
inspection_check(count($old)===3,'no backdated snapshots for older reports');
$send(['action'=>'remove','id'=>$run]);
inspection_denied(fn()=>$send($verifyReport),404);
inspection_check(!$send(['action'=>'corrections'])['choices']&&$totals()['copies']===0,'report removal clears decisions');
inspection_check(!$pdo->query("SELECT COUNT(*) FROM stem_inspection_events WHERE run_id='$run'")->fetchColumn(),'origin and production cascade');
inspection_check((int)$pdo->query("SELECT COUNT(*) FROM stem_listening_reviews")->fetchColumn()===5
    &&!(int)$pdo->query('SELECT COUNT(*) FROM stem_listening_consent')->fetchColumn(),'history never grants consent or edits receipts');
echo "STEM_PRODUCTION_HISTORY=PASS actor and track scope, takes, edit paths, credits, Astra receipt states, references, typed snapshots, legacy and changed sources\n";

foreach(range(8,209) as $n)$edit->execute([$n,1,11,'stem','manual','[{"path":"masterVolume"}]']);
$page1=$send($history);
inspection_check($page1['before']===['edits'=>10],'independent history cursors');
$page2=$send($history+['before'=>$page1['before']]);
inspection_check(!$page2['before']&&count($page2['items'])===4,'no repeated song, review or report rows on next page');
inspection_denied(fn()=>$send($history+['before'=>['credits'=>-1]]),422);
inspection_denied(fn()=>$send($history+['before'=>['other'=>12]]),422);
inspection_denied(fn()=>$send($history+['before'=>$page1['before']],2),403);
echo "STEM_PRODUCTION_HISTORY_PAGES=PASS bounded queries, older records and owner checks\n";
require __DIR__.'/stem-adaptive.php';
