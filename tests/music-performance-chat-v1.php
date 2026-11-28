<?php
declare(strict_types=1);

if(!isset($GLOBALS['musicPerformanceNativeDatabase']))require __DIR__.'/fixtures/initiative-scope-v1.php';
require_once __DIR__.'/fixtures/music-performance-v1.php';
if(!function_exists('music_workspace_enabled_v320')){function music_workspace_enabled_v320(?array $user=null): bool{return !empty($user['is_active'])&&empty($GLOBALS['performancePluginDisabled']);}}
if(!function_exists('user_has_role')){function user_has_role(string $role,?array $user=null): bool{return ($user['role']??'member')===$role;}}
$GLOBALS['config']=['site'=>['base_url'=>'https://vp3.example.test','base_path'=>'']];
$performanceChatChecks=0;
function performance_chat_check(bool $ok,string $label): void{if(!$ok)throw new RuntimeException('FAIL '.$label);++$GLOBALS['performanceChatChecks'];echo 'PASS '.$label.PHP_EOL;}
function performance_chat_denied(callable $call,array $codes,string $label): void
{
    try{$call();}catch(RuntimeException|InvalidArgumentException $error){performance_chat_check(in_array((int)$error->getCode(),$codes,true),$label.' ('.$error->getCode().')');return;}
    throw new RuntimeException('FAIL '.$label.' accepted the request');
}
function performance_chat_turn(PDO $pdo,int $cid,string $query,int $owner=1): int
{
    $pdo->prepare("INSERT INTO chat_messages(conversation_id,user_id,role,message,context_json) VALUES(?,?,'user',?,?)")
        ->execute([$cid,$owner,$query,'{"skip_brain_archive":true}']);return (int)$pdo->lastInsertId();
}
function performance_chat_persist(PDO $pdo,int &$calls): Closure
{
    return static function(array $tool,array $marker)use($pdo,&$calls):int{
        ++$calls;
        $context=['skip_brain_archive'=>true,'music_performance_v1'=>$marker,'tool_receipt'=>$tool['tool_receipt'],
            'chat_user_message_id'=>$tool['music_performance_user_message_id']];
        // Canonical assistant ownership follows its owned Chat; user_id is NULL.
        $pdo->prepare("INSERT INTO chat_messages(conversation_id,user_id,role,message,context_json) VALUES(?,NULL,'assistant',?,?)")
            ->execute([$marker['conversation_id'],'Open this saved performance report to review its current availability.',vp3_music_performance_encode_v1($context)]);
        return (int)$pdo->lastInsertId();
    };
}
function performance_chat_row(PDO $pdo,int $id): array
{
    $q=$pdo->prepare('SELECT * FROM chat_messages WHERE id=?');$q->execute([$id]);return $q->fetch(PDO::FETCH_ASSOC);
}

$seed=music_performance_fixture_v1($pdo);$user=$seed['user'];$now=$seed['now_ms'];
$principal=vp3_agent_chat_principal_v380($user,vp3_agent_chat_resolve_agent_v380($pdo,$user,17));
$plan=['operation'=>'music_performance_read','ids'=>['music.performance.read'],'workspace_id'=>330,'view'=>'dated','period'=>'30d','timezone'=>'UTC','channel'=>'all','traffic'=>'audience'];
$query='How is my music performing in workspace 330 over the last 30 days?';
$mid=performance_chat_turn($pdo,170,$query);$requestId=music_song_metadata_v1_uuid();
$context=['conversation_id'=>170,'requested_conversation_id'=>170,'user_message_id'=>$mid,'request_id'=>$requestId,'query'=>$query,'now_ms'=>$now];
performance_chat_check(vp3_music_performance_request_v1($query),'artist performance has a direct routing hint');
foreach(['What songs did I listen to yesterday?','Show my listening history','Explain how to build an artist performance dashboard','Imagine our artist performance next year'] as $other)
    performance_chat_check(!vp3_music_performance_request_v1($other),'routing hint separates personal history or discussion: '.$other);
performance_chat_check(vp3_music_performance_plan_v1($plan,$query)===$plan,'model plan retains exact supported selectors');
performance_chat_denied(static fn()=>vp3_music_performance_plan_v1($plan+['scope'=>'platform'],$query),[422],'plan rejects platform and unknown selectors');
performance_chat_denied(static fn()=>vp3_music_performance_plan_v1(array_replace($plan,['view'=>'totals']),$query),[0],'totals plan refuses discarded dated selectors');
$named=$plan;unset($named['workspace_id']);$named['workspace']='Invented studio';
performance_chat_denied(static fn()=>vp3_music_performance_plan_v1($named,$query),[0],'model cannot invent a literal workspace name');
$tool=vp3_music_performance_chat_execute_v1($pdo,$user,$principal,$plan,$context);$p=$tool['music_performance_v1'];$marker=$tool['music_performance_snapshot_v1'];
performance_chat_check($tool['tool_receipt']['capability']==='music.performance.read'&&$tool['tool_receipt']['operation']==='read'&&$tool['tool_receipt']['status']==='read_complete','only canonical read execution issues performance receipt');
performance_chat_check($p['summary']['qualified_plays']===3&&$tool['music_performance_user_message_id']===$mid,'report records its original saved user turn');
performance_chat_check(str_contains($tool['answer'],".\n")&&!str_contains($tool['answer'],'\\n'),'Chat explanation uses actual line breaks');
performance_chat_check(count($marker)===6&&!isset($marker['summary'])&&!isset($marker['token']),'persistable marker contains no metrics or acknowledgment proof');
performance_chat_denied(static fn()=>vp3_music_performance_read_v1($pdo,$user,17,170,$p['reference'],$p['result_hash']),[409],'unbound Chat evidence is not publicly readable as a completed reply');
$proof=$tool['music_performance_review_v1'];
performance_chat_denied(static fn()=>vp3_music_performance_review_v1($pdo,$user,17,170,$p['reference'],$p['result_hash'],$proof['token'],$proof['generation']),[409],'unbound result cannot be marked displayed');
$retry=vp3_music_performance_chat_replay_v1($pdo,$user,17,$requestId,170,$query);
performance_chat_check($retry['state']==='unbound'&&$retry['user_message_id']===$mid&&$retry['tool_result']['music_performance_snapshot_v1']===$marker,'interrupted response recovers immutable unbound evidence');
$pdo->exec('UPDATE music_listening_sessions_v1 SET accepted_played_ms=0 WHERE session_id=3301');
$retry=vp3_music_performance_chat_replay_v1($pdo,$user,17,$requestId,170,$query);
performance_chat_check($retry['tool_result']['music_performance_v1']['summary']===$p['summary'],'recovery keeps original metrics after ledger changes');

$calls=0;$persist=performance_chat_persist($pdo,$calls);
$wrong=$tool;$wrong['music_performance_snapshot_v1']['conversation_id']=171;
performance_chat_denied(static fn()=>vp3_music_performance_chat_bind_reply_v1($pdo,$user,$principal,170,$wrong,$persist),[409],'binding rejects a marker relabeled for another Chat');
performance_chat_check($calls===0,'invalid marker cannot call assistant persistence');
$before=(int)$pdo->query("SELECT COUNT(*) FROM chat_messages WHERE role='assistant'")->fetchColumn();
$interrupted=static function(array $tool,array $marker)use($persist):int{$persist($tool,$marker);throw new RuntimeException('Injected interruption after insert.',500);};
performance_chat_denied(static fn()=>vp3_music_performance_chat_bind_reply_v1($pdo,$user,$principal,170,$tool,$interrupted),[500],'interruption rolls back the shared binding transaction');
performance_chat_check((int)$pdo->query("SELECT COUNT(*) FROM chat_messages WHERE role='assistant'")->fetchColumn()===$before&&!$pdo->inTransaction(),'rolled-back reply leaves no orphan assistant');
performance_chat_check(vp3_music_performance_chat_replay_v1($pdo,$user,17,$requestId,170,$query)['state']==='unbound','interrupted snapshot remains recoverable');
$calls=0;$bound=vp3_music_performance_chat_replay_v1($pdo,$user,17,$requestId,170,$query,$persist);$assistant=$bound['assistant_message_id'];
performance_chat_check($bound['state']==='complete'&&$bound['conversation_id']===170&&$bound['user_message_id']===$mid&&$calls===1,'recovery creates one assistant bound to the original Chat and user turn');
$saved=performance_chat_row($pdo,$assistant);$savedContext=json_decode($saved['context_json'],true,32,JSON_THROW_ON_ERROR);
performance_chat_check($saved['user_id']===null&&$savedContext['skip_brain_archive']===true&&$savedContext['chat_user_message_id']===$mid,'binding accepts the canonical NULL assistant owner and exact original user turn');
performance_chat_check(count($savedContext)===4&&!str_contains($saved['context_json'],'qualified_plays')&&!str_contains($saved['context_json'],$proof['token'])&&!str_contains($saved['message'],'qualified listens'),'saved Chat body and context omit private metrics and proof');
$complete=vp3_music_performance_chat_replay_v1($pdo,$user,17,$requestId,170,$query,$persist);
performance_chat_check($complete['assistant_message_id']===$assistant&&$calls===1&&$complete['tool_result']['replayed'],'completed retry returns the same assistant without persisting again');
performance_chat_check($complete['tool_result']['music_performance_v1']['summary']===$p['summary']&&$complete['tool_result']['music_performance_review_v1']===$proof,'complete retry preserves evidence and original live proof');
$changedPlan=array_replace($plan,['period'=>'7d']);$same=vp3_music_performance_chat_execute_v1($pdo,$user,$principal,$changedPlan,$context);
performance_chat_check($same['replayed']&&$same['music_performance_v1']['selectors']===$p['selectors'],'classified retry cannot change its frozen original report period');
performance_chat_denied(static fn()=>vp3_music_performance_chat_replay_v1($pdo,$user,17,$requestId,171,$query),[409],'request UUID cannot move to another originally requested Chat');
performance_chat_denied(static fn()=>vp3_music_performance_chat_replay_v1($pdo,$user,18,$requestId,170,$query),[409],'request UUID cannot move to another Agent');
performance_chat_denied(static fn()=>vp3_music_performance_chat_replay_v1($pdo,$user,17,$requestId,170,$query.' Different question'),[409],'request UUID cannot bind a later or changed query');
performance_chat_denied(static fn()=>vp3_music_performance_chat_bind_reply_v1($pdo,$user,$principal,180,$tool,$persist),[403],'binding also validates the current caller Chat authority');
performance_chat_denied(static fn()=>vp3_music_performance_replay_proof_v1($pdo,$user,17,170,$p['reference'],$p['result_hash'],$bound['request_key'],170,$mid+1),[409],'original proof requires exact original user message');
$projected=vp3_music_performance_chat_project_v1($pdo,$user,17,170,$marker,$assistant);
performance_chat_check(!isset($projected['music_performance_review_v1'])&&$projected['music_performance_v1']['origin']['message_id']===$assistant,'reopened reply projects current access without minting display proof');
performance_chat_denied(static fn()=>vp3_music_performance_chat_project_v1($pdo,$user,17,170,$marker,$assistant+1),[409],'history cannot attach the report to a different saved message');
$history=vp3_music_performance_chat_history_v1($pdo,$user,17,170,[$saved]);$historyContext=json_decode($history[0]['context_json'],true);
performance_chat_check(str_contains($history[0]['message'],'3 qualified listens')&&isset($historyContext['music_performance_v1'])&&!isset($historyContext['music_performance_review_v1']),'authorized history rehydrates deterministic observations without review proof');
$pdo->prepare('UPDATE chat_messages SET message=? WHERE id=?')->execute(['Changed canonical user request',$mid]);
performance_chat_denied(static fn()=>vp3_music_performance_chat_replay_v1($pdo,$user,17,$requestId,170,$query),[409],'deleted or changed original user evidence blocks replay');
$pdo->prepare('UPDATE chat_messages SET message=? WHERE id=?')->execute([$query,$mid]);
$badContext=$savedContext;$badContext['chat_user_message_id']=$mid+1;
$pdo->prepare('UPDATE chat_messages SET context_json=? WHERE id=?')->execute([vp3_music_performance_encode_v1($badContext),$assistant]);
performance_chat_denied(static fn()=>vp3_music_performance_chat_replay_v1($pdo,$user,17,$requestId,170,$query),[409],'a substituted original-turn binding blocks replay');
$pdo->prepare('UPDATE chat_messages SET context_json=? WHERE id=?')->execute([$saved['context_json'],$assistant]);
$pdo->exec('UPDATE artist_workspaces_v181 SET artist_user_id=2 WHERE id=330');
$unavailable=vp3_music_performance_chat_history_v1($pdo,$user,17,170,[$saved]);$unavailableContext=json_decode($unavailable[0]['context_json'],true);
performance_chat_check(!isset($unavailableContext['music_performance_v1'],$unavailableContext['tool_receipt'])&&!str_contains($unavailable[0]['message'],'qualified listens')&&$unavailableContext['actions']===[],'revoked workspace clears saved metrics, marker, receipt and actions');
$pdo->exec('UPDATE artist_workspaces_v181 SET artist_user_id=1 WHERE id=330');

// A pair of Chat-0 callers may already have allocated different private Chats.
$zeroQuery='Report qualified listens for workspace 330 over the last 30 days.';$zeroId=music_song_metadata_v1_uuid();
$zeroMid=performance_chat_turn($pdo,170,$zeroQuery);$zeroContext=array_replace($context,['query'=>$zeroQuery,'request_id'=>$zeroId,'requested_conversation_id'=>0,'user_message_id'=>$zeroMid]);
$zero=vp3_music_performance_chat_execute_v1($pdo,$user,$principal,$plan,$zeroContext);
$twinMid=performance_chat_turn($pdo,171,$zeroQuery);
$twin=vp3_music_performance_chat_execute_v1($pdo,$user,$principal,$plan,array_replace($zeroContext,['conversation_id'=>171,'user_message_id'=>$twinMid]));
performance_chat_check($twin['replayed']&&$twin['music_performance_snapshot_v1']===$zero['music_performance_snapshot_v1']&&$twin['music_performance_user_message_id']===$zeroMid,'racing original Chat 0 adopts immutable winning Chat and user turn');
$zeroBound=vp3_music_performance_chat_bind_reply_v1($pdo,$user,$principal,171,$twin,$persist);
performance_chat_check($zeroBound['conversation_id']===170&&$zeroBound['user_message_id']===$zeroMid&&(int)performance_chat_row($pdo,$zeroBound['assistant_message_id'])['conversation_id']===170,'Chat 0 losing caller persists only in the original winning Chat');
performance_chat_denied(static fn()=>vp3_music_performance_chat_replay_v1($pdo,$user,17,$zeroId,170,$zeroQuery),[409],'original Chat 0 cannot be replaced by its allocated positive Chat on retry');
$pdo->exec('UPDATE chat_conversations SET user_agent_id=18 WHERE id=171');
performance_chat_denied(static fn()=>vp3_music_performance_chat_execute_v1($pdo,$user,$principal,$plan,array_replace($zeroContext,['conversation_id'=>171,'user_message_id'=>$twinMid])),[403],'Chat 0 adoption does not bypass current caller scope');
$pdo->exec('UPDATE chat_conversations SET user_agent_id=17 WHERE id=171');

// Model-selected IDs never bypass exact-workspace clarification.
$pdo->exec("INSERT INTO artist_workspaces_v181(id,artist_user_id,workspace_name) VALUES(340,1,'Other studio'),(350,2,'Foreign studio')");
$ambiguous='How is my music performing?';$ambiguousMid=performance_chat_turn($pdo,170,$ambiguous);
$ambiguousContext=array_replace($context,['query'=>$ambiguous,'request_id'=>music_song_metadata_v1_uuid(),'user_message_id'=>$ambiguousMid]);
$snapshots=(int)$pdo->query('SELECT COUNT(*) FROM music_performance_snapshots_v1')->fetchColumn();
foreach([340,350] as $inventedId){
    $clarify=vp3_music_performance_chat_execute_v1($pdo,$user,$principal,array_replace($plan,['workspace_id'=>$inventedId]),$ambiguousContext);
    performance_chat_check($clarify['tool_receipt']['status']==='clarification_required'&&!isset($clarify['music_performance_snapshot_v1'])&&!str_contains($clarify['answer'],'Foreign studio'),'ungrounded model workspace '.$inventedId.' cannot resolve an ambiguous request');
}
performance_chat_check((int)$pdo->query('SELECT COUNT(*) FROM music_performance_snapshots_v1')->fetchColumn()===$snapshots,'clarification does not aggregate or persist a report');
$foreignQuery='Report music performance for workspace 350.';$foreignMid=performance_chat_turn($pdo,170,$foreignQuery);
performance_chat_denied(static fn()=>vp3_music_performance_chat_execute_v1($pdo,$user,$principal,array_replace($plan,['workspace_id'=>350]),array_replace($context,['query'=>$foreignQuery,'user_message_id'=>$foreignMid,'request_id'=>music_song_metadata_v1_uuid()])),[403],'unavailable explicit workspace never falls back to another authorized workspace');
$named=$plan;unset($named['workspace_id']);$named['workspace']='Performance Studio';
$nameQuery='Show music performance for Performance Studio.';$nameMid=performance_chat_turn($pdo,170,$nameQuery);
$namedTool=vp3_music_performance_chat_execute_v1($pdo,$user,$principal,$named,array_replace($context,['query'=>$nameQuery,'user_message_id'=>$nameMid,'request_id'=>music_song_metadata_v1_uuid()]));
performance_chat_check($namedTool['music_performance_v1']['workspace']['id']===330,'exact literal workspace name resolves among several authorized workspaces');
$filterPlan=$plan;$filterPlan['recording_id']=$seed['recording_id'];
$clarify=vp3_music_performance_chat_execute_v1($pdo,$user,$principal,$filterPlan,$ambiguousContext);
performance_chat_check($clarify['tool_receipt']['status']==='clarification_required'&&!isset($clarify['music_performance_v1']),'model cannot invent a private recording filter');
$pdo->exec('DELETE FROM artist_workspaces_v181 WHERE id IN (340,350)');
$single=vp3_music_performance_chat_execute_v1($pdo,$user,$principal,array_replace($plan,['workspace_id'=>999]),$ambiguousContext);
performance_chat_check($single['music_performance_v1']['workspace']['id']===330,'ungrounded model ID yields the sole currently authorized workspace');

// Deliberately deleted delivered replies are not silently resurrected.
$pdo->prepare('DELETE FROM chat_messages WHERE id=?')->execute([$assistant]);$callsBefore=$calls;
performance_chat_denied(static fn()=>vp3_music_performance_chat_replay_v1($pdo,$user,17,$requestId,170,$query,$persist),[409],'deleted bound reply cannot be recreated by retry');
performance_chat_check($calls===$callsBefore,'deletion failure does not call persistence');
$pdo->exec('ALTER TABLE music_performance_snapshots_v1 RENAME TO music_performance_snapshots_uninstalled_v1');
performance_chat_check(!vp3_music_performance_ready_v1($pdo)&&vp3_music_performance_latest_reviewed_v1($pdo,$user,17,170)===null,'unupgraded Last report remains empty without writes or errors');
performance_chat_check(vp3_music_performance_chat_replay_v1($pdo,$user,17,music_song_metadata_v1_uuid(),170,$query)===null,'missing performance schema cannot invent a recovered response');
performance_chat_denied(static fn()=>vp3_music_performance_chat_execute_v1($pdo,$user,$principal,$plan,$context),[503],'classified execution surfaces explicit database upgrade requirement');
$pdo->exec('ALTER TABLE music_performance_snapshots_uninstalled_v1 RENAME TO music_performance_snapshots_v1');
echo 'MUSIC_PERFORMANCE_CHAT_V1=PASS '.$performanceChatChecks.' checks'.PHP_EOL;
