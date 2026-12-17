<?php
declare(strict_types=1);

// Reuse the real canonical queue/claimant/source fixture. The assertions below
// exercise the new read projection, not a second workflow implementation.
require __DIR__.'/agent-initiative-runtime-v1.php';
require_once dirname(__DIR__).'/includes/agent-top-of-mind-v1.php';
$issues=[];
$bad=vp3_work_projection_v1('planning',static fn()=>throw new Error('sensitive context'),$issues);
$good=vp3_work_projection_v1('tasks',static fn()=>['id'=>'tasks'],$issues);
if($bad!==null||$issues!==['planning'=>'code_error']||$good!==['id'=>'tasks'])throw new Exception('Projection isolation failed');
try{
    vp3_work_projection_v1('tasks',static fn()=>throw new RuntimeException('denied',403),$issues);
    throw new Exception('Scope change was swallowed');
}catch(RuntimeException $error){if($error->getCode()!==403)throw $error;}

require_once dirname(__DIR__).'/includes/user-calendar-v1300.php';
require_once dirname(__DIR__).'/includes/agent-scheduling-v430.php';
$feedChecks=0;
function feed_check(bool $ok,string $label):void{if(!$ok)throw new RuntimeException($label);++$GLOBALS['feedChecks'];echo 'PASS '.$label.PHP_EOL;}
function feed_item(array $state,int $id):?array{foreach($state['items'] as $item)if($item['run_id']===$id)return $item;return null;}
function feed_denied(callable $read):bool{try{$read();}catch(RuntimeException $error){return $error->getCode()===403;}return false;}

$GLOBALS['runtimeCalendarTitle']='Verified launch follow-through';
$GLOBALS['runtimeCalendarStart']=gmdate('Y-m-d H:i:s',time()+600);
$user=['id'=>1,'is_active'=>1];$policy=runtime_enable($user,0,42);
$beforeScope=$GLOBALS['VP3_AGENT_MEMORY_SCOPE_V410']??null;
$coverage=[];$evidence=vp3_initiative_evidence_v1($pdo,$user,new DateTimeImmutable('now',new DateTimeZone('UTC')),false,[],$coverage,null,0);
$calendar=array_filter($evidence,static fn(array $row):bool=>$row['kind']==='calendar');$ref=array_key_first($calendar);$source=$calendar[$ref];
$goal=['binding'=>$policy,'sources'=>[$ref=>$source['revision']],'canonical_sources'=>[$ref=>$source['canonical_source_revision']??$source['revision']],
    'tool'=>'work.prepare_private','primary'=>$ref,'focus'=>'Review verified launch details','report'=>true];
vp3_initiative_enqueue_v1($pdo,$user,'initiative.prepare',$goal,hash('sha256','feed-canonical-work'));
$runId=(int)$pdo->lastInsertId();
// SQLite lastInsertId now refers to the queued event, so find the actual run.
$q=$pdo->prepare('SELECT id FROM agent_workflow_runs WHERE owner_user_id=1 AND dedupe_key=?');
$q->execute([hash('sha256','initiative.prepare|'.hash('sha256','feed-canonical-work'))]);$runId=(int)$q->fetchColumn();
$before=(int)$pdo->query('SELECT total_changes()')->fetchColumn();$pdo->exec('PRAGMA query_only=ON');
$queued=vp3_top_of_mind_v1($pdo,$user,0,42);
feed_check(feed_item($queued,$runId)['state']==='queued'&&feed_item($queued,$runId)['step']==='',
    'a status read shows actual queued work without inventing execution or progress');
feed_check((int)$pdo->query('SELECT total_changes()')->fetchColumn()===$before&&($GLOBALS['VP3_AGENT_MEMORY_SCOPE_V410']??null)===$beforeScope,
    'the complete source-backed projection passes SQLite query-only mode and restores incoming Agent scope');
$pdo->exec('PRAGMA query_only=OFF');
$claim=agent_job_claim_run_v1900($pdo,$user,$runId,'cloud',agent_worker_cloud_worker_id_v1910(1),180);
feed_check(is_array($claim),'the existing canonical claimant starts the exact queued job');
agent_job_heartbeat_v1900($pdo,$user,$runId,(int)$claim['action']['id'],(string)$claim['lease_token'],35,'Preparing the launch analysis',240);
$workFeed=vp3_top_of_mind_v1($pdo,$user,0,42);
$working=feed_item($workFeed,$runId);
feed_check($working['state']==='working'&&$working['progress']===35&&$working['step']==='Preparing the launch analysis',
    'a valid real worker lease exposes its reported objective, step and progress');
feed_check($workFeed['coordination']['phase']==='acting'&&!empty($workFeed['coordination']['lease_expires_at']),
    'the main coordinator acts while a delegated action holds the verified work lease');
$pdo->prepare("UPDATE agent_workflow_runs SET lease_expires_at='2000-01-01 00:00:00' WHERE id=?")->execute([$runId]);
$interrupted=feed_item(vp3_top_of_mind_v1($pdo,$user,0,42),$runId);
feed_check($interrupted['state']==='interrupted'&&$interrupted['progress']===null&&$interrupted['step']==='',
    'an expired lease cannot remain visually working or retain claimed current progress');
$pdo->prepare('UPDATE agent_workflow_runs SET lease_expires_at=? WHERE id=?')->execute([gmdate('Y-m-d H:i:s',time()+240),$runId]);
$modelCalls=0;
$executed=vp3_initiative_execute_v1($pdo,$user,$claim,static function(string $prompt,string $protocol)use(&$modelCalls):string{
    ++$modelCalls;return json_encode(['draft'=>'Verified private launch analysis.'],JSON_THROW_ON_ERROR);
});
feed_check($executed['ok']===true&&$modelCalls===1,'the existing worker performs the actual private preparation and commits a canonical receipt');
$done=feed_item(vp3_top_of_mind_v1($pdo,$user,0,42),$runId);
feed_check(in_array($done['state'],['completed','ready_to_report'],true),'a completed canonical receipt distinguishes prepared work from queued work');
$before=(int)$pdo->query('SELECT total_changes()')->fetchColumn();$pdo->exec('PRAGMA query_only=ON');
vp3_top_of_mind_v1($pdo,$user,0,42);vp3_top_of_mind_v1($pdo,$user,0,42);
feed_check($modelCalls===1&&(int)$pdo->query('SELECT total_changes()')->fetchColumn()===$before,'repeated live reads perform no inference or record mutation');
$pdo->exec('PRAGMA query_only=OFF');
$GLOBALS['initiativeBrainAccess']=false;
feed_check(feed_item(vp3_top_of_mind_v1($pdo,$user,0,42),$runId)!==null,'the core feed remains available without the optional Brain UI entitlement when its source is independently permitted');
$GLOBALS['initiativeBrainAccess']=true;
feed_check(feed_denied(fn()=>vp3_top_of_mind_v1($pdo,['id'=>2,'is_active'=>1],0,42)),'another account cannot read the exact Chat work');
feed_check(feed_denied(fn()=>vp3_top_of_mind_v1($pdo,$user,7,42)),'another Agent cannot borrow the System conversation');
$GLOBALS['VP3_PARTICIPANT_RESOURCE_SCOPE_V1']=['owner'=>1,'agent'=>0,'participant'=>2,'revision'=>1];
feed_check(feed_denied(fn()=>vp3_top_of_mind_v1($pdo,$user,0,42)),'participant scope cannot read owner work');
unset($GLOBALS['VP3_PARTICIPANT_RESOURCE_SCOPE_V1']);
$GLOBALS['runtimeCalendarTitle']='Changed current source';
$changed=vp3_top_of_mind_v1($pdo,$user,0,42);
feed_check(feed_item($changed,$runId)===null&&!str_contains(json_encode($changed),'Review verified launch details'),
    'a changed source removes its old private objective and result from the live feed');
reminder_schema_v1($pdo);$refs=[];$at=gmdate('Y-m-d H:i:s',time()-60);$stamp=gmdate('Y-m-d H:i:s');
for($i=9001;$i<=9006;$i++){
    $pdo->prepare("INSERT INTO agent_reminders_v1(id,owner_user_id,title,timezone,start_local,recurrence,delivery,next_at,status,conversation_id,created_at,updated_at) VALUES(?,1,?,'UTC',?,'none','chat',?,'active',42,?,?)")
        ->execute([$i,'Owner reminder '.$i,$at,$at,$stamp,$stamp]);$refs[]='reminder:'.$i;
}
$coverage=[];$many=vp3_initiative_evidence_v1($pdo,$user,new DateTimeImmutable('now',new DateTimeZone('UTC')),false,[],$coverage,$refs,0);
feed_check(count($many)===6,'six distinct real reminders are verified through the canonical source reader');
$planGoal=['binding'=>$policy,'sources'=>array_column($many,'revision','ref'),'canonical_sources'=>array_column($many,'revision','ref')];
vp3_initiative_enqueue_v1($pdo,$user,'initiative.plan',$planGoal,hash('sha256','feed-many-source-plan'));
$q->execute([hash('sha256','initiative.plan|'.hash('sha256','feed-many-source-plan'))]);$planRun=(int)$q->fetchColumn();
$planClaim=agent_job_claim_run_v1900($pdo,$user,$planRun,'cloud',agent_worker_cloud_worker_id_v1910(1),180);
$assessmentFeed=vp3_top_of_mind_v1($pdo,$user,0,42);
$assessment=feed_item($assessmentFeed,$planRun);
feed_check($assessment['state']==='working'&&$assessment['kind']==='assessment'&&$assessment['sources']===[]
    &&$assessment['objective']==='Assess useful next steps','a real assessment with more than five sources remains visible using generic work status without disclosing unchecked source titles');
feed_check($assessmentFeed['coordination']['phase']==='analyzing'&&$assessment['progress']===null,
    'a claimed assessment begins with analysis and no fabricated completion percentage');
$assessed=vp3_initiative_execute_v1($pdo,$user,$planClaim,static function()use($pdo,$user):string{
    $work=vp3_top_of_mind_work_v1($pdo,$user,0,42,true);
    feed_check($work['coordination']['phase']==='coordinating'&&!empty($work['coordination']['lease_expires_at']),
        'the LLM assessment runs during the verified OB1 coordination phase');
    return '{"jobs":[]}';
});
$assessmentDone=feed_item(vp3_top_of_mind_v1($pdo,$user,0,42),$planRun);
feed_check($assessed['ok']&&$assessmentDone['state']==='assessed'&&$assessmentDone['result_url']==='',
    'a verified completed assessment never masquerades as completed private preparation or an artifact');
$assessmentAttempts=[];
for($i=0;$i<3;$i++){
    $hash=hash('sha256','feed-repeat-assessment-'.$i);
    vp3_initiative_enqueue_v1($pdo,$user,'initiative.plan',$planGoal,$hash);
    $q->execute([hash('sha256','initiative.plan|'.$hash)]);$assessmentAttempts[]=(int)$q->fetchColumn();
}
$pdo->prepare("UPDATE agent_workflow_runs SET status='failed',last_error_class='initiative_unconfirmed' WHERE id=?")->execute([$assessmentAttempts[0]]);
$pdo->prepare("UPDATE agent_workflow_runs SET status='failed',last_error_class='assessment_sources_changed' WHERE id=?")->execute([$assessmentAttempts[1]]);
$assessments=static fn():array=>array_values(array_filter(vp3_top_of_mind_v1($pdo,$user,0,42)['items'],static fn(array $item):bool=>$item['kind']==='assessment'));
$current=$assessments();
feed_check(count($current)===1&&$current[0]['run_id']===$assessmentAttempts[2]&&$current[0]['state']==='queued',
    'one current assessment represents repeated attempts while preparations keep their own rows');
$pdo->prepare("UPDATE agent_workflow_runs SET status='failed',last_error_class='assessment_sources_changed' WHERE id=?")->execute([$assessmentAttempts[2]]);
$current=$assessments();
feed_check(count($current)===1&&$current[0]['state']==='superseded',
    'a replaced assessment shows a source refresh, while older repair rows are omitted');
$liveRef=array_key_first($many);
$olderGoal=['binding'=>$policy,'sources'=>[$liveRef=>$many[$liveRef]['revision']],
    'canonical_sources'=>[$liveRef=>$many[$liveRef]['revision']],'tool'=>'work.prepare_private','primary'=>$liveRef,
    'focus'=>'Older executing work remains visible','report'=>true];
vp3_initiative_enqueue_v1($pdo,$user,'initiative.prepare',$olderGoal,hash('sha256','feed-older-active'));
$q->execute([hash('sha256','initiative.prepare|'.hash('sha256','feed-older-active'))]);$olderId=(int)$q->fetchColumn();
$olderClaim=agent_job_claim_run_v1900($pdo,$user,$olderId,'cloud',agent_worker_cloud_worker_id_v1910(1),180);
for($i=0;$i<6;$i++)vp3_initiative_enqueue_v1($pdo,$user,'initiative.prepare',array_replace($olderGoal,['focus'=>'New queued work '.$i]),hash('sha256','feed-newer-queued-'.$i));
$prioritized=vp3_top_of_mind_v1($pdo,$user,0,42);
feed_check($prioritized['items'][0]['run_id']===$olderId&&$prioritized['items'][0]['state']==='working'&&count($prioritized['items'])<=6,
    'an older actual executing job stays first and visible even with six newer queued jobs');
for($i=0;$i<26;$i++)vp3_initiative_enqueue_v1($pdo,$user,'initiative.prepare',array_replace($olderGoal,['focus'=>'Older backlog '.$i,'report'=>false]),hash('sha256','feed-backlog-old-'.$i));
vp3_initiative_enqueue_v1($pdo,$user,'initiative.prepare',array_replace($olderGoal,['focus'=>'Middle active work survives both history windows','report'=>false]),hash('sha256','feed-backlog-middle'));
$q->execute([hash('sha256','initiative.prepare|'.hash('sha256','feed-backlog-middle'))]);$middleId=(int)$q->fetchColumn();
$middleClaim=agent_job_claim_run_v1900($pdo,$user,$middleId,'cloud',agent_worker_cloud_worker_id_v1910(1),180);
$backlogCalls=0;
for($i=0;$i<26;$i++){
    $hash=hash('sha256','feed-backlog-new-'.$i);
    vp3_initiative_enqueue_v1($pdo,$user,'initiative.prepare',array_replace($olderGoal,['focus'=>'Completed private backlog '.$i,'report'=>false]),$hash);
    $q->execute([hash('sha256','initiative.prepare|'.$hash)]);$newId=(int)$q->fetchColumn();
    $newClaim=agent_job_claim_run_v1900($pdo,$user,$newId,'cloud',agent_worker_cloud_worker_id_v1910(1),180);
    $outcome=vp3_initiative_execute_v1($pdo,$user,$newClaim,static function()use(&$backlogCalls):string{++$backlogCalls;return '{"draft":"Verified private backlog preparation."}';});
    if(!$outcome['ok'])throw new RuntimeException('Canonical backlog preparation failed.');
}
$oldWindow=array_column(vp3_initiative_runtime_runs_v1($pdo,1,0,$policy,true),'id');
$recentWindow=array_column(vp3_initiative_runtime_runs_v1($pdo,1,0,$policy),'id');
$backlog=vp3_top_of_mind_v1($pdo,$user,0,42);
feed_check($backlogCalls===26&&!in_array($middleId,$oldWindow)&&!in_array($middleId,$recentWindow)
    &&$backlog['items'][0]['run_id']===$middleId&&$backlog['items'][0]['state']==='working',
    'an executing job hidden from both bounded oldest-pending and newest-history windows remains visible through the canonical executing-only selector');

$pdo->exec('CREATE TABLE IF NOT EXISTS settings (setting_key VARCHAR(190) PRIMARY KEY,setting_value TEXT);
    INSERT INTO chat_conversations VALUES(46,1,NULL,NULL);
    ALTER TABLE chat_conversations ADD COLUMN title TEXT');
agent_connection_youtube_results_schema_v1($pdo);
agent_connection_youtube_consent_schema_v1($pdo);
vp3_youtube_playback_install_v1($pdo);
agent_connection_youtube_set_consent_v1($pdo,1,true);
vp3_youtube_history_change_v1($pdo,1,'enable_history');
$capture=vp3_youtube_capture_key_v1($pdo,1);
$mediaSeed=static function(int $conversation,string $title,string $video,string $query,array $extra=[])use($pdo):int {
    $pdo->prepare("INSERT INTO chat_messages(conversation_id,role,message) VALUES(?,'assistant','YouTube search')")->execute([$conversation]);
    $id=(int)$pdo->lastInsertId();
    agent_connection_youtube_results_save_v1($pdo,1,$conversation,$id,['query'=>$query,'expires_at'=>time()+60,
        'videos'=>[['video_id'=>$video,'title'=>$title,'channel_title'=>'Test channel','made_for_kids'=>false]]]+$extra);
    return $id;
};
$localMedia=$mediaSeed(42,'Recent eligible YouTube playback','local000001','Quiet session music',['suggestion_kind'=>'playlist']);
$otherMedia=$mediaSeed(46,'Other private conversation playback','other000001','Other private search');
$beforePlay=vp3_top_of_mind_v1($pdo,$user,0,42);
feed_check($beforePlay['music']===null&&($beforePlay['youtube_search']['message_id']??0)===$otherMedia
    &&$beforePlay['youtube_search']['conversation_id']===46&&$beforePlay['youtube_search']['result_count']===1
    &&!str_contains(json_encode($beforePlay['youtube_search']),'other000001'),
    'the same Agent’s latest returned result is available across Chats, separately from verified playback');
$otherChat=vp3_top_of_mind_v1($pdo,$user,0,46);
feed_check($otherChat['state']==='linked_elsewhere'&&$otherChat['items']===[]&&($otherChat['youtube_search']['message_id']??0)===$otherMedia,
    'a manually opened Chat sees the shared search context without inheriting another Chat’s work');
$localPlay='10000000-0000-4000-8000-000000000001';$otherPlay='10000000-0000-4000-8000-000000000002';
feed_check(vp3_youtube_history_record_v1($pdo,1,$localMedia,'local000001',$localPlay,$capture)
    &&vp3_youtube_history_record_v1($pdo,1,$otherMedia,'other000001',$otherPlay,$capture),
    'the real capture path creates one approved play in each exact saved Chat');
$before=(int)$pdo->query('SELECT total_changes()')->fetchColumn();$pdo->exec('PRAGMA query_only=ON');
$music=vp3_top_of_mind_v1($pdo,$user,0,42)['music'];
feed_check($music['title']==='Other private conversation playback'&&$music['channel_title']==='Test channel'
    &&str_contains($music['chat_url'],'agent=system&conversation_id=46&message_id='.$otherMedia)&&!str_contains(json_encode($music),$capture)
    &&!str_contains(json_encode($music),$otherPlay)&&(int)$pdo->query('SELECT total_changes()')->fetchColumn()===$before,
    'the read-only playback card links the exact source Chat and releases no capture or playback identifiers');
$pdo->exec('PRAGMA query_only=OFF');
$coverage=[];
$context=vp3_initiative_evidence_v1($pdo,$user,new DateTimeImmutable('now',new DateTimeZone('UTC')),false,[],$coverage,null,0);
feed_check(!str_contains(json_encode($context),'Recent eligible YouTube playback'),
    'this playback card does not expose YouTube titles to planning or configured AI');
vp3_youtube_history_change_v1($pdo,1,'pause_history');
$capturePaused=vp3_top_of_mind_v1($pdo,$user,0,42);
feed_check($capturePaused['music']['message_id']===$otherMedia&&$capturePaused['youtube_search']['message_id']===$otherMedia,
    'pausing playback capture preserves existing history in both media projections');
vp3_youtube_history_change_v1($pdo,1,'enable_history');
$pdo->prepare('UPDATE agent_connection_youtube_results_v1 SET expires_at=? WHERE message_id IN (?,?)')->execute([time()-1,$localMedia,$otherMedia]);
$expired=vp3_top_of_mind_v1($pdo,$user,0,42);
feed_check($expired['music']===null&&$expired['youtube_search']===null,'expired media data is omitted even when a playback record survives cleanup');
$olderSearch=$mediaSeed(42,'Older provider title','older000001','Yesterday’s unrelated query');
$pdo->prepare('UPDATE chat_messages SET created_at=? WHERE id=?')->execute([gmdate('Y-m-d H:i:s',time()-86401),$olderSearch]);
feed_check(vp3_top_of_mind_v1($pdo,$user,0,42)['youtube_search']['message_id']===$olderSearch,
    'Top of Mind can recall the same Agent’s result beyond 24 hours while its cache is still valid');
$mediaSeed(42,'Provider repair clip','repair00001','Acoustic guitar bridge repair');
$mediaSeed(46,'Provider replacement clip','repair00002','Acoustic guitar bridge replacement');
$topicSource=$mediaSeed(42,'Provider oven tutorial title','topic000001','Wood-fired oven heat management');
$artistSource=$mediaSeed(42,'A public provider title','artist00001','Music artists similar to The Test Artist',
    ['suggestion_kind'=>'similar','taste_topic'=>'The Test Artist']);
$observation=vp3_top_of_mind_v1($pdo,$user,0,42);
feed_check($observation['artist_research']===null&&$observation['topic_research']===null
    &&$observation['youtube_search']['message_id']===$artistSource,
    'a search remains an observed result with its exact source and never becomes a research prompt');
vp3_youtube_research_save_v1($pdo,1,'topic',true);
$interestEvidence=vp3_initiative_evidence_v1($pdo,$user,new DateTimeImmutable('now',new DateTimeZone('UTC')),false,[],$coverage,null,0);
$interestRows=array_filter($interestEvidence,static fn(array $row):bool=>$row['kind']==='topic_interest');
$interestRef=array_key_first($interestRows);$interestSource=$interestRows[$interestRef]??[];
feed_check(count($interestRows)===1&&($interestSource['interest']['related_search_count']??0)===2,
    'the exact Agent’s related searches across Chats yield one verified research source');
$interestGoal=['binding'=>$policy,'sources'=>[$interestRef=>$interestSource['revision']],
    'canonical_sources'=>[$interestRef=>$interestSource['revision']],'tool'=>'topic.research','primary'=>$interestRef,
    'focus'=>'Find verified bridge repair methods','report'=>true];
vp3_initiative_enqueue_v1($pdo,$user,'initiative.prepare',$interestGoal,hash('sha256','feed-verified-interest'));
$q->execute([hash('sha256','initiative.prepare|'.hash('sha256','feed-verified-interest'))]);$interestRun=(int)$q->fetchColumn();
$interestItem=feed_item(vp3_top_of_mind_v1($pdo,$user,0,42),$interestRun);
feed_check(($interestItem['youtube_interest']??null)===['search_count'=>2,'related_search_count'=>2]
    &&!str_contains(json_encode($interestItem),'Provider repair clip'),
    'work explains its current source through verified activity facts without exposing provider text or raw evidence');
vp3_youtube_research_save_v1($pdo,1,'topic',false);
feed_check(feed_item(vp3_top_of_mind_v1($pdo,$user,0,42),$interestRun)===null,
    'revoking research permission withdraws the thought and its evidence from the live feed');
$marker=['artist'=>'The Test Artist','mode'=>'read','status'=>'read_complete','checked_at'=>gmdate(DATE_ATOM)];
$receipt=vp3_tool_receipt_v1('artist.research','search','read_complete');
$pdo->prepare("INSERT INTO chat_messages(conversation_id,role,message,context_json) VALUES(42,'assistant','Research',?)")
    ->execute([json_encode(['artist_research_v1'=>$marker,'tool_receipt'=>$receipt],JSON_THROW_ON_ERROR)]);
$reportId=(int)$pdo->lastInsertId();
$artist=vp3_top_of_mind_v1($pdo,$user,0,42)['artist_research'];
feed_check($artist['artist']==='The Test Artist'&&$artist['status']==='ready'&&$artist['message_id']===$reportId,
    'verified artist research links to its exact saved report');
$topic=vp3_top_of_mind_v1($pdo,$user,0,42)['topic_research'];
feed_check($topic===null,'a one-off topic search has no research result even when another report is present');
$marker=['topic'=>'Wood-fired oven heat management','mode'=>'direct','status'=>'read_complete','checked_at'=>gmdate(DATE_ATOM)];
$receipt=vp3_tool_receipt_v1('topic.research','search','read_complete');
$pdo->prepare("INSERT INTO chat_messages(conversation_id,role,message,context_json) VALUES(42,'assistant','Research',?)")
    ->execute([json_encode(['topic_research_v1'=>$marker,'tool_receipt'=>$receipt],JSON_THROW_ON_ERROR)]);
$topicReport=(int)$pdo->lastInsertId();
$topic=vp3_top_of_mind_v1($pdo,$user,0,42)['topic_research'];
feed_check($topic['topic']==='Wood-fired oven heat management'&&$topic['status']==='ready'&&$topic['message_id']===$topicReport
    &&$topic['message_id']!==$topicSource,
    'a different recent search leaves the exact verified topic report available');
vp3_initiative_chat_v1($pdo,$user,vp3_agent_chat_principal_v380($user,null),['conversation_id'=>42],'off',null);
$paused=vp3_top_of_mind_v1($pdo,$user,0,42);
feed_check($paused['state']==='paused'&&$paused['items']===[]&&$paused['youtube_search']['message_id']===$artistSource,
    'an explicit Pause stops work projection while manual source context remains available');
agent_connection_youtube_set_consent_v1($pdo,1,false);
feed_check(vp3_top_of_mind_v1($pdo,$user,0,42)['youtube_search']===null,'revoking YouTube consent immediately hides its cached Top of Mind search');
feed_check(count($queued['items'])<=6&&!str_contains(json_encode($queued),'lease_token')&&!str_contains(json_encode($queued),'initiative_draft'),
    'bounded feed output excludes leases, raw prompts, model drafts and hidden reasoning');
$originalTimezone=date_default_timezone_get();
try{
    date_default_timezone_set('America/Phoenix');$now=time();
    $leaseRun=['status'=>'executing','current_action_id'=>5,'lease_expires_at'=>gmdate('Y-m-d H:i:s',$now-5)];
    $leaseAction=['id'=>5,'status'=>'executing'];
    feed_check(vp3_top_of_mind_state_v1($leaseRun,$leaseAction,null,[],$now)==='interrupted',
        'a UTC lease remains expired when the PHP host uses the owner Phoenix timezone');
    $leaseRun['lease_expires_at']=gmdate('Y-m-d H:i:s',$now+30);
    feed_check(vp3_top_of_mind_state_v1($leaseRun,$leaseAction,null,[],$now)==='working'
        &&vp3_top_of_mind_lease_time_v1('2026-02-31 10:00:00')===0,
        'UTC lease parsing accepts actual future work and rejects malformed calendar timestamps');
}finally{date_default_timezone_set($originalTimezone);}
$emptyAction=['status'=>'completed','result_json'=>'{}'];$emptyReceipt=['status'=>'completed','result_json'=>'{}'];
feed_check(vp3_top_of_mind_state_v1(['status'=>'completed','capability_key'=>'initiative.prepare'],$emptyAction,$emptyReceipt,[],time())==='unverified',
    'matching empty completion rows cannot masquerade as a verified private preparation');
feed_check(vp3_top_of_mind_state_v1(['status'=>'completed','capability_key'=>'initiative.plan'],$emptyAction,$emptyReceipt,[],time())==='unverified',
    'a completed assessment requires a recognized canonical assessment effect');
echo 'AGENT_TOP_OF_MIND_V1=PASS ('.$feedChecks.' cases)'.PHP_EOL;
