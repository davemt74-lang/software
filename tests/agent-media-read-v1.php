<?php
declare(strict_types=1);
require dirname(__DIR__).'/includes/agent-capability-chat-v1.php';
require dirname(__DIR__).'/includes/knowledge-retrieval-v162.php';
require dirname(__DIR__).'/includes/agent-chat-boundary-v380.php';
require dirname(__DIR__).'/includes/user-agent-system-v236.php';
require dirname(__DIR__).'/includes/system-apps-v300.php';
require dirname(__DIR__).'/includes/tv-watching-v1.php';
require __DIR__.'/fixtures/media-agent-schema-v1.php';
$pdo=new PDO('sqlite::memory:');$pdo->setAttribute(PDO::ATTR_ERRMODE,PDO::ERRMODE_EXCEPTION);$pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE,PDO::FETCH_ASSOC);$checks=0;$media_calls=[];$media_mode='success';$permissions=['account.access'=>true,'chat.access'=>true];
function db(){return $GLOBALS['pdo'];}function has_permission($key,$u){return $GLOBALS['permissions'][$key]??false;}function personal_capability_has_v242(...$a){return false;}function table_exists($t){$q=db()->prepare("SELECT 1 FROM sqlite_master WHERE type='table' AND name=?");$q->execute([$t]);return(bool)$q->fetchColumn();}function column_exists($t,$c){return false;}function url($p){return $p;}function homeserver_vp3_remote_operation_for_user($u,$o,$p){return media_fixture_remote_v1($u,$o,$p);}function check($ok,$why){if(!$ok)throw new RuntimeException($why);$GLOBALS['checks']++;echo "PASS $why\n";}
$pdo->exec('CREATE TABLE users(id INTEGER PRIMARY KEY,is_active INTEGER);INSERT INTO users VALUES(1,1),(2,1);CREATE TABLE chat_conversations(id INTEGER PRIMARY KEY,user_id INTEGER,user_agent_id INTEGER);INSERT INTO chat_conversations VALUES(1,1,7),(2,2,9);CREATE TABLE user_agents(id INTEGER PRIMARY KEY,owner_user_id INTEGER,is_active INTEGER);INSERT INTO user_agents VALUES(7,1,1),(8,1,1),(9,2,1)');media_agent_fixture_v1($pdo);
$user=['id'=>1,'is_active'=>1];$principal=['kind'=>'user_agent','owner_user_id'=>1,'agent_id'=>7];
function readMedia($cap,$extra=[]){$p=['operation'=>'media_read','ids'=>[$cap]]+$extra;return vp3_capability_chat_v1(db(),$GLOBALS['user'],$GLOBALS['principal'],'Explicit record request',['conversation_id'=>1],'off',[],fn($prompt)=>['ok'=>true,'answer'=>json_encode($p)]);}
$before=$pdo->query('SELECT GROUP_CONCAT(body_json) FROM tv_watching_records_v1')->fetchColumn();$r=readMedia('tv.history.read');check(str_contains($r['answer'],'Fixture Cheers')&&!str_contains($r['answer'],'SECRET')&&str_contains($r['answer'],'personal viewing unconfirmed')&&$r['tool_receipt']['count']===1,'camera-off TV recall uses actual owner records without claiming personal viewing');
check($before===$pdo->query('SELECT GROUP_CONCAT(body_json) FROM tv_watching_records_v1')->fetchColumn()&&!tv_settings_v1($pdo,1)['enabled']&&count($media_calls)===0,'TV reads leave capture/settings/history unchanged and call no remote service');
$r=readMedia('tv.history.read',['query'=>'notfound']);check($r['tool_receipt']['status']==='no_matches','successful TV no-match read has an empty receipt');
// A recent observation can overlap yesterday during the first local minute.
// Keep the actual Chat read, but give its no-match assertion a known old record.
$tvSnapshot=static fn(PDO $db):array=>[
    $db->query('SELECT * FROM tv_watching_records_v1 ORDER BY owner_user_id,record_key')->fetchAll(PDO::FETCH_ASSOC),
    $db->query('SELECT * FROM tv_watching_state_v1 ORDER BY owner_user_id')->fetchAll(PDO::FETCH_ASSOC),
];
// The real Chat router releases the session around planning and refuses
// an active transaction. Clean up only the extra row in this in-memory DB.
$originalTv=$tvSnapshot($pdo);
try{
    $historical=tv_row_v1($pdo,1,'session:fixture')['data'];
    tv_put_v1($pdo,1,'session:date-control','session',[...$historical,'title'=>'Fixture historical date control',
        'first_seen'=>'2000-01-01T12:00:00Z','last_seen'=>'2000-01-01T12:01:00Z'],0);
    $dateBefore=$tvSnapshot($pdo);$dateRemoteCalls=count($media_calls);
    $r=readMedia('tv.history.read',['query'=>'Fixture historical date control']);
    check($r['tool_receipt']['status']==='read_complete'&&$r['tool_receipt']['count']===1,'the dated TV control is a real readable owner record');
    $r=readMedia('tv.history.read',['period'=>'yesterday','query'=>'Fixture historical date control']);
    check($r['tool_receipt']['status']==='no_matches'&&str_contains($r['answer'],'America/Phoenix'),'TV date filtering uses the saved account timezone');
    check($dateBefore===$tvSnapshot($pdo)&&count($media_calls)===$dateRemoteCalls,'date-filtered Chat reads leave records/settings unchanged and call no remote service');
}finally{
    $pdo->exec("DELETE FROM tv_watching_records_v1 WHERE owner_user_id=1 AND record_key='session:date-control'");
}
check($tvSnapshot($pdo)===$originalTv,'The date control leaves the original fixture intact');

// The real saved timezone, filter and SQL overlap reader at fixed instants.
// The crossing case reproduces the original 07:00:10 UTC failure condition.
foreach([
    ['before midnight','2026-11-29T06:59:50Z','2026-11-28T07:00:00Z','2026-11-27T07:00:00Z','2026-11-28T06:59:59Z',false],
    ['at midnight','2026-11-29T07:00:00Z','2026-11-29T07:00:00Z','2026-11-28T07:00:00Z','2026-11-29T06:59:59Z',true],
    ['crossing midnight','2026-11-29T07:00:10Z','2026-11-29T07:00:00Z','2026-11-28T07:00:00Z','2026-11-29T06:59:59Z',true],
    ['wholly after midnight','2026-11-29T07:01:00Z','2026-11-29T07:00:00Z','2026-11-28T07:00:00Z','2026-11-29T06:59:59Z',false],
] as [$label,$instant,$todayAfter,$yesterdayAfter,$yesterdayBefore,$overlapsYesterday]){
    $boundaryPdo=new PDO('sqlite::memory:');$boundaryPdo->setAttribute(PDO::ATTR_ERRMODE,PDO::ERRMODE_EXCEPTION);
    $boundaryPdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE,PDO::FETCH_ASSOC);media_agent_fixture_v1($boundaryPdo);
    $boundaryNow=new DateTimeImmutable($instant);
    foreach([1=>'session:fixture',2=>'session:foreign'] as $owner=>$key){
        $record=tv_row_v1($boundaryPdo,$owner,$key);
        tv_put_v1($boundaryPdo,$owner,$key,'session',[...$record['data'],
            'first_seen'=>$boundaryNow->modify('-60 seconds')->format('Y-m-d\TH:i:s\Z'),
            'last_seen'=>$instant],$record['revision']);
    }
    $boundaryBefore=$tvSnapshot($boundaryPdo);$zone=tv_settings_v1($boundaryPdo,1)['timezone'];
    $today=tv_time_filters_v1('today',$zone,$boundaryNow);$yesterday=tv_time_filters_v1('yesterday',$zone,$boundaryNow);
    check($zone==='America/Phoenix'&&$today===['after'=>$todayAfter,'before'=>$instant]
        &&$yesterday===['after'=>$yesterdayAfter,'before'=>$yesterdayBefore],$label.': saved local dates resolve to exact UTC windows');
    $todayRows=tv_history_v1($boundaryPdo,1,$today)['items'];$yesterdayRows=tv_history_v1($boundaryPdo,1,$yesterday)['items'];
    check(array_column($todayRows,'id')===['session:fixture']
        &&array_column($yesterdayRows,'id')===($overlapsYesterday?['session:fixture']:[]),$label.': interval overlap retains exactly the appropriate owner observation');
    check(!str_contains(json_encode([$todayRows,$yesterdayRows],JSON_THROW_ON_ERROR),'SECRET')
        &&$todayRows[0]['personal_viewing_confirmed']===false,$label.': date reads preserve owner scope and unconfirmed-viewing evidence');
    $utcYesterday=tv_time_filters_v1('yesterday','UTC',$boundaryNow);
    check($utcYesterday!==$yesterday&&tv_history_v1($boundaryPdo,1,$utcYesterday)['items']===[],
        $label.': the wrong UTC zone has a distinct window and excludes this observation');
    check($boundaryBefore===$tvSnapshot($boundaryPdo),$label.': fixed-clock filters and history reads have no database effects');
}
$r=readMedia('tv.preferences.read');check(str_contains($r['answer'],'you confirmed this preference')&&!str_contains($r['answer'],'confirmed viewing sessions'),'explicit preference is not inferred from an unconfirmed screen observation');
$wrongPlan=fn()=>['ok'=>true,'answer'=>'{"operation":"media_read","ids":["tv.history.read"],"query":"Willow"}'];
foreach(["I'm watching the movie Willow","I’m watching Willow. Have you seen it?","What movie am I watching?"] as $message){
    $r=vp3_capability_chat_v1($pdo,$user,$principal,$message,['conversation_id'=>1],'off',[],$wrongPlan);
    check(!$r['handled']&&!isset($r['tool_receipt']),'a model TV history plan cannot take over current conversation: '.$message);
}
$r=vp3_capability_chat_v1($pdo,$user,$principal,"I'm watching Willow. What was I watching last night?",['conversation_id'=>1],'off',[],$wrongPlan);
check(($r['tool_receipt']['capability']??'')==='tv.history.read','an explicit history question can follow a viewing declaration');
$r=vp3_capability_chat_v1($pdo,$user,$principal,'What is playing on my TV right now?',['conversation_id'=>1],'off',[],$wrongPlan);
check(($r['tool_receipt']['capability']??'')==='tv.capture.manage'&&str_contains($r['answer'],'Identify TV now')&&!$r['tool_receipt']['changes_applied']&&!tv_settings_v1($pdo,1)['enabled'],'an explicitly current TV question uses Eyes guidance despite a mistaken history plan');
$r=vp3_capability_chat_v1($pdo,$user,$principal,'Enable TV watching',['conversation_id'=>1],'off',[],$wrongPlan);
check(($r['tool_receipt']['capability']??'')==='tv.capture.manage'&&!$r['tool_receipt']['changes_applied']&&!tv_settings_v1($pdo,1)['enabled'],'a mistaken history plan cannot replace the capture controls');
$r=vp3_capability_chat_v1($pdo,$user,$principal,'Enable TV watching',['conversation_id'=>1],'off',[],fn()=>['ok'=>true,'answer'=>'{"operation":"inspect","ids":["tv.capture.manage"]}']);check(str_contains($r['answer'],'existing Eyes panel')&&!tv_settings_v1($pdo,1)['enabled']&&!$r['tool_receipt']['changes_applied'],'capture inspection explains the existing approval surface without starting capture');
$saved=tv_row_v1($pdo,1,'session:fixture')['data'];$pdo->exec("UPDATE tv_watching_records_v1 SET body_json='invalid-json' WHERE owner_user_id=1 AND record_key='session:fixture'");$r=readMedia('tv.history.read');check($r['tool_receipt']['status']==='failed'&&!str_contains($r['answer'],'Syntax error'),'malformed stored TV evidence cannot become empty history or leak a parser error');$q=$pdo->prepare("UPDATE tv_watching_records_v1 SET body_json=? WHERE owner_user_id=1 AND record_key='session:fixture'");$q->execute([json_encode($saved)]);
$count=count($media_calls);$r=vp3_capability_chat_v1($pdo,$user,$principal,'Can you read my local library?',['conversation_id'=>1],'off',[],fn()=>['ok'=>true,'answer'=>'{"operation":"inspect","ids":["music.library.read"]}']);check(count($media_calls)===$count&&str_contains($r['answer'],'not been checked')&&!str_contains($r['answer'],'Fixture local song'),'library discovery performs no remote or record read');
foreach(['media.library.read','music.library.read'] as $cap){
 $r=readMedia($cap,['view'=>'status']);check($r['tool_receipt']['status']==='read_complete'&&!$r['tool_receipt']['changes_applied'],'canonical '.$cap.' status has a read-only receipt');
 foreach(['malformed','negative','zero'] as $mode){$media_mode=$mode;$r=readMedia($cap,['view'=>'status']);check($r['tool_receipt']['status']===($mode==='zero'?'read_complete':'failed')&&($mode!=='zero'||$r['tool_receipt']['count']===0),$cap.' status distinguishes '.$mode.' counts');}$media_mode='success';
 $r=readMedia($cap,['view'=>'search','query'=>'fixture']);check(str_contains($r['answer'],'Fixture local')&&str_contains($r['answer'],'Playback has not been started')&&$r['tool_receipt']['status']==='read_complete','canonical '.$cap.' search cannot claim playback');
 foreach(['empty','malformed','offline','denied'] as $mode){$media_mode=$mode;$r=readMedia($cap,['view'=>'search']);check($r['tool_receipt']['status']===($mode==='empty'?'no_matches':($mode==='denied'?'blocked':'failed'))&&!str_contains($r['answer'],'SECRET'),$cap.' distinguishes '.$mode.' without raw service details');}$media_mode='success';
}
foreach(['identity','action'] as $mode){$media_mode=$mode;$r=readMedia('music.library.read',['view'=>'search']);check($r['tool_receipt']['status']==='failed','Music read rejects mismatched '.$mode.' in the real app-control receipt');}$media_mode='success';
foreach(['account.access','chat.access'] as $permission){$permissions[$permission]=false;$count=count($media_calls);try{$r=readMedia('media.library.read',['view'=>'search']);$blocked=empty($r['handled'])||($r['tool_receipt']['status']??'')==='blocked';}catch(Throwable $e){$blocked=$e->getCode()===403;}check($blocked&&count($media_calls)===$count,$permission.' revocation prevents a remote read');$permissions[$permission]=true;}
foreach(['revoke','swap'] as $mode){$media_mode=$mode;$r=readMedia('music.library.read',['view'=>'search']);check($r['tool_receipt']['status']==='blocked'&&!str_contains($r['answer'],'Fixture local song'),'late '.$mode.' rejects returned remote records');$pdo->exec('UPDATE users SET is_active=1 WHERE id=1;UPDATE chat_conversations SET user_agent_id=7 WHERE id=1');}$media_mode='success';
$count=count($media_calls);check(!vp3_music_server_agent_query_v300('Talk about music',$user,1)['handled']&&!vp3_media_server_agent_query_v270('What movies do you enjoy?',$user,1)['handled']&&count($media_calls)===$count,'ordinary music/movie discussion never probes local libraries');
$r=vp3_music_server_agent_query_v300('Play music server song fixture',$user,1,'media_fixture_remote_v1');check($r['tool_receipt']['status']==='read_complete'&&!$r['tool_receipt']['changes_applied']&&str_contains($r['answer'],'Playback has not been started'),'legacy music entry point uses the same authorized read with no false playback success');
$media_mode='offline';$r=vp3_media_server_agent_query_v270('Search media server videos',$user,1,'media_fixture_remote_v1');check($r['handled']&&$r['tool_receipt']['status']==='failed','legacy media entry point cannot swallow a remote failure');$media_mode='success';
$s=vp3_capability_snapshot_v1($pdo,$user,$principal,['conversation_id'=>1]);foreach([
 ['operation'=>'media_read','ids'=>['tv.preferences.read'],'query'=>'ignored'],['operation'=>'media_read','ids'=>['tv.capture.manage']],['operation'=>'media_read','ids'=>['music.library.read'],'view'=>'play'],['operation'=>'media_read','ids'=>['media.library.read'],'media_type'=>'filesystem'],['operation'=>'media_read','ids'=>['tv.history.read'],'period'=>'tomorrow'],['operation'=>'media_read','ids'=>['media.library.read'],'confirmed'=>true],['operation'=>'media_read','ids'=>['media.library.read'],'view'=>'status','query'=>'discarded']
] as $p){$rejected=false;try{vp3_capability_plan_v1(json_encode($p),$s);}catch(InvalidArgumentException $e){$rejected=true;}check($rejected,'strict read plan rejects incompatible fields/operations: '.json_encode($p));}
$count=count($media_calls);$r=vp3_capability_chat_v1($pdo,$user,['kind'=>'profile_agent','owner_user_id'=>1],'Read TV history',['conversation_id'=>1],'off',[],fn()=>throw new RuntimeException('must not infer'));check(!$r['handled']&&count($media_calls)===$count,'Profile visitors cannot enter owner media tools');
$pdo->exec('ALTER TABLE tv_watching_records_v1 RENAME TO unavailable_tv_records');$r=readMedia('tv.history.read');check($r['tool_receipt']['reason']==='upgrade_required','missing TV storage is an upgrade blocker rather than empty history');
echo "AGENT_MEDIA_READ=PASS ($checks cases; actual SQLite TV, app-control validation and live Agent/conversation authority)\n";
