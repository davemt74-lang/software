<?php
declare(strict_types=1);
$musicPerformanceRunChat=!defined('MUSIC_PERFORMANCE_TEST_LIBRARY_ONLY');
if($musicPerformanceRunChat)define('MUSIC_PERFORMANCE_TEST_LIBRARY_ONLY',true);
require_once __DIR__.'/music-performance-v1.php';

function music_performance_chat_test_plan_v1(array $change=[]): array
{return array_replace(['operation'=>'music_performance_read','ids'=>['music.performance.read'],'workspace_id'=>330,'view'=>'dated','period'=>'30d'],$change);}
function music_performance_chat_test_turn_v1(PDO $pdo,string $query,int $cid=14,int $requestedCid=14,?string $key=null): array
{
    $pdo->prepare("INSERT INTO chat_messages(conversation_id,user_id,role,message) VALUES(?,1,'user',?)")->execute([$cid,$query]);
    return ['kind'=>'chat','request_id'=>$key??music_song_metadata_v1_uuid(),'requested_conversation_id'=>$requestedCid,
        'chat_user_message_id'=>(int)$pdo->lastInsertId(),'conversation_id'=>$cid,'query'=>trim($query),'query_hash'=>hash('sha256',trim($query))];
}
function music_performance_chat_test_persist_v1(PDO $pdo,array $tool,int $cid,int $mid): int
{
    if(isset($tool['music_performance_review_v1']))throw new RuntimeException('A transient proof reached persistence.');
    $GLOBALS['musicPerformanceBindCalls']=($GLOBALS['musicPerformanceBindCalls']??0)+1;
    $marker=vp3_music_performance_chat_reference_v1($tool);
    $context=['music_performance_v1'=>$marker,'music_performance_private_v1'=>true,'skip_brain_archive'=>true,'chat_user_message_id'=>$mid,'sources'=>[],'actions'=>[]];
    $pdo->prepare("INSERT INTO chat_messages(conversation_id,user_id,role,message,context_json) VALUES(?,NULL,'assistant',?,?)")
        ->execute([$cid,'A private Music Workspace report is available in this Chat.',json_encode($context,JSON_THROW_ON_ERROR)]);
    return (int)$pdo->lastInsertId();
}
function music_performance_chat_test_suite_v1(?PDO $connection=null): array
{
    $pdo=$connection??new PDO('sqlite::memory:');$f=music_performance_test_boot_v1($pdo);$u=$f['user'];$principal=$f['principal'];$GLOBALS['musicPerformanceChecks']=0;$GLOBALS['musicPerformanceBindCalls']=0;
    foreach(['Show listening performance for workspace 330 for the last 30 days','Show all-time listening totals for workspace 330','Could you check Music Workspace performance?'] as $query)
        music_performance_test_check_v1(vp3_music_performance_request_v1($query),'explicit workspace performance uses shared transport routing');
    foreach(['Show my listening history','How do I build workspace performance analytics?','Imagine a workspace performance tutorial','What songs did I play yesterday?','Explain artist analytics','Play music from workspace 330'] as $query)
        music_performance_test_check_v1(!vp3_music_performance_request_v1($query),'routing leaves personal history and general conversation unchanged');
    $base=music_performance_chat_test_plan_v1();$normalized=vp3_music_performance_plan_v1($base,'How are my songs doing?');
    music_performance_test_check_v1($normalized['workspace_id']===330&&$normalized['traffic']==='audience'&&$normalized['recording_id']==='','valid model-classified request works outside deterministic routing hint');
    foreach([
        ['offset'=>1],['limit'=>20],['scope'=>'platform'],['ids'=>['music.library.read']],['workspace'=>'Performance Studio'],['timezone'=>'Invalid/Zone'],
        ['period'=>'custom'],['start_date'=>'2026-01-01'],['channel'=>'legacy'],['channel'=>'native','site_id'=>$f['site_id']],
        ['view'=>'totals'],['workspace_id'=>0],['workspace_id'=>'330'],
    ] as $change){
        music_performance_test_denied_v1(fn()=>vp3_music_performance_plan_v1(array_replace($base,$change),'Report'),[0,422],'strict model plan rejects unsupported or conflicting selectors');
    }
    $query='Show listening performance for workspace 330 for the last 30 days';$context=music_performance_chat_test_turn_v1($pdo,$query,14,0);
    $tool=vp3_music_performance_chat_execute_v1($pdo,$u,$principal,$base,$context);$marker=$tool['music_performance_v1'];$proof=$tool['music_performance_review_v1'];
    music_performance_test_check_v1($tool['tool_receipt']['capability']==='music.performance.read'&&$tool['tool_receipt']['operation']==='report'&&$tool['tool_receipt']['status']==='read_complete','successful live Chat uses exact registered report receipt');
    music_performance_test_check_v1(array_keys($marker)===['protocol','owner_user_id','agent_id','conversation_id','reference','result_hash']&&!isset($marker['origin'],$marker['summary']),'persistable Chat marker contains only scope and opaque snapshot reference');
    $row=vp3_music_performance_row_v1($pdo,$marker['reference']);$saved=json_decode($row['result_json'],true);
    music_performance_test_check_v1((int)$row['requested_conversation_id']===0&&(int)$row['user_message_id']===$context['chat_user_message_id']&&$row['assistant_message_id']===null,'created snapshot freezes literal requested zero and original user turn before binding');
    music_performance_test_check_v1($saved['data']['selectors']['period']==='custom'&&$saved['data']['selectors']['timezone']==='UTC','relative period resolves once to absolute dates in canonical user-default zone');
    $before=$GLOBALS['musicPerformanceAggregateSql'];$replay=vp3_music_performance_chat_replay_v1($pdo,$u,7,$context['request_id'],0,$query);
    music_performance_test_check_v1($replay['state']==='unbound'&&$replay['conversation_id']===14&&$replay['assistant_message_id']===null,'snapshot-before-bind interruption is distinct from an absent request');
    music_performance_test_check_v1($replay['tool_result']['music_performance_review_v1']===$proof&&$GLOBALS['musicPerformanceAggregateSql']===$before,'unbound replay retains original proof with no new aggregation');
    $bound=vp3_music_performance_chat_replay_v1($pdo,$u,7,$context['request_id'],0,$query,'music_performance_chat_test_persist_v1');
    music_performance_test_check_v1($bound['state']==='bound'&&$bound['assistant_message_id']>0&&$GLOBALS['musicPerformanceBindCalls']===1,'recovery inserts and binds exactly one canonical assistant reply');
    $again=vp3_music_performance_chat_bind_reply_v1($pdo,$u,$principal,14,$tool,'music_performance_chat_test_persist_v1');
    music_performance_test_check_v1($again['assistant_message_id']===$bound['assistant_message_id']&&$again['user_message_id']===$context['chat_user_message_id']&&$GLOBALS['musicPerformanceBindCalls']===1,'normal delivery racing recovered binding returns the original IDs without callback');
    $message=$pdo->query('SELECT * FROM chat_messages WHERE id='.(int)$bound['assistant_message_id'])->fetch();$stored=json_decode($message['context_json'],true);
    music_performance_test_check_v1($stored['music_performance_v1']===$marker&&$message['message']==='A private Music Workspace report is available in this Chat.'&&!str_contains($message['context_json'],'qualified_plays')&&!str_contains($message['context_json'],$proof['token']),'Chat storage retains generic text and opaque marker without figures or proof');
    $view=vp3_music_performance_chat_project_v1($pdo,$u,7,14,$marker);
    music_performance_test_check_v1($view['music_performance_v1']===$marker&&$view['tool_receipt']['operation']==='read'&&!isset($view['music_performance_review_v1']),'history projection revalidates the snapshot and never issues a review proof');
    music_performance_test_check_v1($GLOBALS['musicPerformanceAggregateSql']===$before,'binding, recovery and history projection do not rerun aggregates');
    $newContext=music_performance_chat_test_turn_v1($pdo,$query,15,0,$context['request_id']);$newContext['now_ms']=$f['now_ms']+31*86400000;
    $retry=vp3_music_performance_chat_execute_v1($pdo,$u,$principal,['unusable'=>'new model plan must not run'],$newContext);
    music_performance_test_check_v1($retry['music_performance_v1']===$marker&&$retry['music_performance_review_v1']===$proof&&$retry['replayed'],'exact retry ignores regenerated user MID, transient Chat, changed relative clock and new plan');
    music_performance_test_check_v1(vp3_music_performance_replay_proof_v1($pdo,$u,7,14,$marker['reference'],$marker['result_hash'],$context['request_id'],0,$context['chat_user_message_id'])===$proof,'voice retry can recover exact original unexpired proof from saved request binding');
    foreach([[7,14,$query],[7,0,$query.' changed'],[8,0,$query]] as [$agent,$requested,$text])
        music_performance_test_denied_v1(fn()=>vp3_music_performance_chat_replay_v1($pdo,$u,$agent,$context['request_id'],$requested,$text),[403,409],'frozen retry rejects changed original Chat, query or Agent');
    music_performance_test_denied_v1(fn()=>vp3_music_performance_replay_proof_v1($pdo,$u,7,14,$marker['reference'],$marker['result_hash'],$context['request_id'],0,$newContext['chat_user_message_id']),[409],'proof recovery rejects a regenerated user MID as original provenance');
    $api=music_performance_test_report_v1($pdo,$f);$apiRow=vp3_music_performance_row_v1($pdo,$api['performance']['reference']);
    music_performance_test_denied_v1(fn()=>vp3_music_performance_chat_replay_v1($pdo,$u,7,$apiRow['request_key'],14,$query),[409],'API request identity cannot be reused as Chat');
    $pdo->prepare('DELETE FROM chat_messages WHERE id=?')->execute([$bound['assistant_message_id']]);
    music_performance_test_denied_v1(fn()=>vp3_music_performance_chat_replay_v1($pdo,$u,7,$context['request_id'],0,$query,'music_performance_chat_test_persist_v1'),[404],'deleted bound assistant is not recreated as a crash recovery');
    music_performance_test_check_v1($GLOBALS['musicPerformanceBindCalls']===1,'deleted-message denial performs no assistant insertion');
    $blocked=vp3_music_performance_chat_project_v1($pdo,$u,7,14,$marker);
    music_performance_test_check_v1($blocked['music_performance_v1']===null&&$blocked['actions']===[]&&$blocked['sources']===[]&&!str_contains($blocked['answer'],'qualified plays'),'unavailable history clears all retained private figures and links');
    $retryContext=music_performance_chat_test_turn_v1($pdo,$query);$retryTool=vp3_music_performance_chat_execute_v1($pdo,$u,$principal,$base,$retryContext);
    $count=(int)$pdo->query("SELECT COUNT(*) FROM chat_messages WHERE role='assistant'")->fetchColumn();
    music_performance_test_denied_v1(fn()=>vp3_music_performance_chat_bind_reply_v1($pdo,$u,$principal,14,$retryTool,static function(PDO $connection,array $canonical,int $cid,int $mid):int{
        music_performance_chat_test_persist_v1($connection,$canonical,$cid,$mid);throw new RuntimeException('Injected post-insert failure.',409);
    }),[409],'post-insert crash fails atomically');
    music_performance_test_check_v1((int)$pdo->query("SELECT COUNT(*) FROM chat_messages WHERE role='assistant'")->fetchColumn()===$count&&vp3_music_performance_row_v1($pdo,$retryTool['music_performance_v1']['reference'])['assistant_message_id']===null,'failed callback rolls back assistant insertion and binding together');
    $recovered=vp3_music_performance_chat_replay_v1($pdo,$u,7,$retryContext['request_id'],14,$query,'music_performance_chat_test_persist_v1');
    music_performance_test_check_v1($recovered['state']==='bound'&&$recovered['assistant_message_id']>0,'exact retry recovers the committed snapshot after callback rollback');
    $badContext=music_performance_chat_test_turn_v1($pdo,$query);$badTool=vp3_music_performance_chat_execute_v1($pdo,$u,$principal,$base,$badContext);
    music_performance_test_denied_v1(fn()=>vp3_music_performance_chat_bind_reply_v1($pdo,$u,$principal,14,$badTool,static function(PDO $connection,array $canonical,int $cid,int $mid):int{
        $id=music_performance_chat_test_persist_v1($connection,$canonical,$cid,$mid);$connection->prepare('UPDATE chat_messages SET context_json=? WHERE id=?')->execute(['{}',$id]);return $id;
    }),[409],'binder verifies the exact opaque marker returned by callback');
    music_performance_test_check_v1(vp3_music_performance_row_v1($pdo,$badTool['music_performance_v1']['reference'])['assistant_message_id']===null,'invalid callback marker cannot bind the snapshot');
    $revokedContext=music_performance_chat_test_turn_v1($pdo,$query);$revokedTool=vp3_music_performance_chat_execute_v1($pdo,$u,$principal,$base,$revokedContext);
    music_performance_test_denied_v1(fn()=>vp3_music_performance_chat_bind_reply_v1($pdo,$u,$principal,14,$revokedTool,static function(PDO $connection,array $canonical,int $cid,int $mid):int{
        $id=music_performance_chat_test_persist_v1($connection,$canonical,$cid,$mid);$connection->exec('UPDATE chat_conversations SET user_agent_id=8 WHERE id=14');return $id;
    }),[403],'source authority is rechecked after callback before binding commit');
    music_performance_test_check_v1((int)$pdo->query('SELECT user_agent_id FROM chat_conversations WHERE id=14')->fetchColumn()===7,'failed authority check rolls back callback changes and message');
    $missingPlan=$base;unset($missingPlan['workspace_id']);$clarifyContext=music_performance_chat_test_turn_v1($pdo,'Show workspace performance');$beforeRows=(int)$pdo->query('SELECT COUNT(*) FROM music_performance_results_v1')->fetchColumn();
    $clarify=vp3_music_performance_chat_execute_v1($pdo,$u,$principal,$missingPlan,$clarifyContext);
    music_performance_test_check_v1($clarify['tool_receipt']['status']==='clarification_required'&&$clarify['music_performance_v1']===null&&(int)$pdo->query('SELECT COUNT(*) FROM music_performance_results_v1')->fetchColumn()===$beforeRows,'missing workspace asks for exact scope without selecting ambient workspace or creating a report');
    $namePlan=$missingPlan+['workspace'=>'Performance Studio'];$named=vp3_music_performance_chat_execute_v1($pdo,$u,$principal,$namePlan,$clarifyContext);
    music_performance_test_check_v1(is_array($named['music_performance_v1']),'an exact authorized unique workspace name resolves canonically');
    $pdo->exec("INSERT INTO artist_workspaces_v181(id,artist_user_id,workspace_name) VALUES(332,1,'Performance Studio')");
    $ambiguousContext=music_performance_chat_test_turn_v1($pdo,'Show Performance Studio listening performance');$ambiguous=vp3_music_performance_chat_execute_v1($pdo,$u,$principal,$namePlan,$ambiguousContext);
    music_performance_test_check_v1($ambiguous['tool_receipt']['status']==='clarification_required'&&$ambiguous['music_performance_v1']===null,'ambiguous exact workspace names never silently choose a result');
    music_performance_test_denied_v1(fn()=>vp3_music_performance_chat_execute_v1($pdo,$u,array_replace($principal,['kind'=>'profile_agent']),$base,music_performance_chat_test_turn_v1($pdo,$query)),[403],'profile Agent cannot impersonate the owner private Chat principal');
    $pdo->exec('CREATE TABLE agent_scheduling_schedules(id INTEGER PRIMARY KEY,owner_user_id INTEGER,agent_id INTEGER,timezone VARCHAR(80),is_default INTEGER,is_active INTEGER)');
    $pdo->exec('CREATE TABLE agent_scheduling_event_types(id INTEGER,minimum_notice_minutes INTEGER)');
    $pdo->exec('CREATE TABLE agent_scheduling_availability(id INTEGER)');$pdo->exec('CREATE TABLE agent_scheduling_overrides(id INTEGER)');
    $pdo->exec('CREATE TABLE agent_scheduling_bookings(id INTEGER,start_at_utc DATETIME,public_token VARCHAR(80),buffer_before_minutes INTEGER,buffer_after_minutes INTEGER)');
    $pdo->exec("INSERT INTO agent_scheduling_schedules VALUES(1,1,7,'America/Phoenix',1,1),(2,2,9,'Asia/Tokyo',1,1)");
    $oldZone=date_default_timezone_get();date_default_timezone_set('Pacific/Honolulu');
    try{$zoned=vp3_music_performance_chat_execute_v1($pdo,$u,$principal,$base,music_performance_chat_test_turn_v1($pdo,$query));}finally{date_default_timezone_set($oldZone);}
    $zonedRow=vp3_music_performance_row_v1($pdo,$zoned['music_performance_v1']['reference']);$zonedData=json_decode($zonedRow['result_json'],true)['data'];
    music_performance_test_check_v1($zonedData['selectors']['timezone']==='America/Phoenix'&&str_contains($zoned['answer'],'America/Phoenix'),'conversational relative dates use canonical current user preference, independent of host timezone');
    $totalPlan=['operation'=>'music_performance_read','ids'=>['music.performance.read'],'workspace_id'=>330,'view'=>'totals'];$totalContext=music_performance_chat_test_turn_v1($pdo,'Show all-time listening totals for workspace 330');
    $totalTool=vp3_music_performance_chat_execute_v1($pdo,$u,$principal,$totalPlan,$totalContext);
    music_performance_test_check_v1(str_contains($totalTool['answer'],'all retained measured history')&&str_contains($totalTool['answer'],'qualified plays')&&!str_contains($totalTool['answer'],'unique people'),'all-time wording names retained measurement and actual ranking without unsupported claims');
    $pdo->prepare('UPDATE music_performance_results_v1 SET review_expires_ms=1 WHERE id=?')->execute([$totalTool['music_performance_v1']['reference']['id']]);
    $expired=vp3_music_performance_chat_replay_v1($pdo,$u,7,$totalContext['request_id'],14,$totalContext['query']);
    music_performance_test_check_v1(!isset($expired['tool_result']['music_performance_review_v1']),'expired Chat retry returns saved authorized report without renewing acknowledgment');
    music_performance_test_check_v1(vp3_music_performance_chat_replay_v1($pdo,$u,7,music_song_metadata_v1_uuid(),0,'ordinary turn')===null,'unseen candidate UUID leaves ordinary Chat untouched');
    $pdo->exec('DROP TABLE music_performance_results_v1');
    music_performance_test_check_v1(vp3_music_performance_chat_replay_v1($pdo,$u,7,music_song_metadata_v1_uuid(),0,'ordinary turn')===null,'missing performance schema safely leaves early ordinary Chat replay absent');
    music_performance_test_denied_v1(fn()=>vp3_music_performance_chat_execute_v1($pdo,$u,$principal,$base,music_performance_chat_test_turn_v1($pdo,$query)),[503],'actual classified performance request reports upgrade required');
    vp3_music_performance_schema_v1($pdo);
    $count=$GLOBALS['musicPerformanceChecks'];echo "Music performance Chat: $count checks passed\n";return ['checks'=>$count,'fixture'=>$f,'pdo'=>$pdo];
}
if($musicPerformanceRunChat)music_performance_chat_test_suite_v1($GLOBALS['musicPerformanceTestPdo']??null);
