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
$pdo->exec("UPDATE track_stems SET updated_at='changed' WHERE id=111");
inspection_denied(fn()=>$send($read),409);
$pdo->exec("UPDATE track_stems SET updated_at='now',workspace_id=20 WHERE id=111");
inspection_denied(fn()=>$send($read),403);
$pdo->exec("UPDATE track_stems SET workspace_id=10 WHERE id=111");
foreach([3=>'origin_signal',4=>'provenance',5=>'preview',6=>'feedback',7=>'report'] as $phase=>$kind){
    $stmt=$pdo->prepare('INSERT INTO stem_inspection_events (event_id,run_id,source_key,phase,kind,marker_no,schema_version,actor_user_id,created_at,evidence_json) VALUES (?,?,?,?,?,0,1,1,?,?)');
    $stmt->execute([hash('sha256',$kind),$id,'stem-111',$phase,$kind,time(),'{}']);
}
inspection_check((int)$pdo->query('SELECT COUNT(*) FROM stem_inspection_events')->fetchColumn()===5,'five future phase contracts');
try{$stmt->execute([hash('sha256','invalid'),$id,'stem-111',3,'report',time(),'{}']);throw new RuntimeException('invalid phase accepted');}
catch(PDOException){}
$send($remove);
inspection_denied(fn()=>$send($read),404);
foreach(['sources','markers','events'] as $table){
    inspection_check(!(int)stem_soundbase_query($pdo,"SELECT COUNT(*) FROM stem_inspection_{$table} WHERE run_id=?",[$id])->fetchColumn(),'cascade '.$table);
}
inspection_check(!(int)$pdo->query('SELECT COUNT(*) FROM stem_listening_reviews')->fetchColumn(),'inspection never creates a listening receipt');
echo "STEM_INSPECTION_STORAGE=PASS artist scope, stale revisions, master-only projects, idempotent upgrades, numeric data, deletion and all seven phases\n";
