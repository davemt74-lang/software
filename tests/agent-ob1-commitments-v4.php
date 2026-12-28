<?php
declare(strict_types=1);
define('VP3_COORDINATION_PIPELINE_FIXTURE',true);
require __DIR__.'/agent-coordination-pipeline-v1.php';
require_once dirname(__DIR__).'/includes/agent-coordination-schedule-v1.php';
require_once dirname(__DIR__).'/includes/agent-ob1-commitments-v4.php';
require_once dirname(__DIR__).'/includes/specialist-events-v1.php';
require_once dirname(__DIR__).'/includes/main-feed-v1.php';
$agentId=7;$chatId=11;
$pdo->exec("ALTER TABLE ai_execution_ledger ADD COLUMN homeserver_state VARCHAR(30) DEFAULT 'not_used'");
$pdo->exec("ALTER TABLE ai_execution_ledger ADD COLUMN fallback_used INTEGER DEFAULT 0");
$pdo->exec("INSERT INTO chat_messages(conversation_id,role,message,created_at)
    VALUES(11,'assistant','Here to review your work.','2000-01-01 00:00:00')");
vp3_task_lists_schema_v1($pdo);
reminder_schema_v1($pdo);
$enabled=vp3_initiative_chat_v1($pdo,$owner,$principal,['conversation_id'=>11],'on',null);
$binding=$enabled['initiative_policy'];
coordination_fixture_presence('away');
coordination_fixture_rule($pdo,$owner,'tasks','overdue','watch');
coordination_fixture_rule($pdo,$owner,'tasks','waiting_owner','watch');
coordination_fixture_prepare_office($pdo,$owner,'task:601',title:'Set up power for vendor launch rehearsal');
[$calendarRef,$originalStart]=coordination_fixture_calendar($pdo);
coordination_fixture_gmail_setup($pdo,$owner,$mysql);
$gmailRef=coordination_fixture_gmail_observe($pdo,$owner,1,'The vendor moved the launch rehearsal to a new venue.');
$taskRef='office:task:601';
$early=in_array('--early-departure',$argv??[],true);
$setup=$early?16:30;
$start=time()+2400;
$utc=static fn(int $at)=>gmdate('Y-m-d H:i:s',$at);
$pdo->prepare("UPDATE user_calendar_events SET description=?,start_at_utc=?,end_at_utc=?,timezone='America/Phoenix',recurrence='weekly'
    WHERE id=701")->execute(["Travel 20 minutes\nSetup $setup min",$utc($start),$utc($start+3600)]);
$calendarRef.='@'.gmdate('Ymd\THis\Z',$start);
$pdo->prepare("INSERT INTO user_calendar_events VALUES(703,1,'Independent venue hold','Retain this hold','Room two',?,?,
    'UTC',0,'none',1,'user','','active',NULL,CURRENT_TIMESTAMP)")->execute([$utc($start+7200),$utc($start+9000)]);
$pdo->exec('CREATE TABLE agent_event_inbox (id INTEGER PRIMARY KEY,owner_user_id INTEGER,source VARCHAR(80),
    event_type VARCHAR(120),external_event_id VARCHAR(190),verification_status VARCHAR(24),occurred_at DATETIME,payload_json TEXT)');
foreach([1=>'calendar.event_created',2=>'calendar.event_updated'] as $id=>$type){
    $at=$id===1?$start+86400:$start;
    $pdo->prepare("INSERT INTO agent_event_inbox VALUES (?,1,'calendar',?,?,'trusted',?,?)")->execute([
        $id,$type,'calendar:701:'.$type.':'.$id,$utc($start-2500+$id),json_encode(['domain_source'=>'calendar',
            'record_only'=>true,'object_refs'=>[['type'=>'calendar_event','id'=>'701','scope'=>'personal']],
            'start_at_utc'=>$utc($at),'end_at_utc'=>$utc($at+3600)],JSON_THROW_ON_ERROR)]);
}
vp3_specialist_events_install_v1($pdo);
vp3_specialist_events_install_v1($pdo);
$now=$start-2400;
$read=static fn()=>vp3_coordination_sources_v1($pdo,$owner,$binding,null,new DateTimeImmutable('@'.$now));
$items=$read()['items'];
$tested=$items[$calendarRef]??[];
$window=vp3_ob1_window_v4($tested,$now);
canvas_pipeline_check(($window['late']??null)===($early?0:10)&&str_contains($window['local'],'MST')
    &&isset($items['planning:calendar:event:703']),'travel plus setup uses the exact departure time for one occurrence with the independent hold intact');
$evaluate=static function(int $at,bool $deliver=true)use($pdo,$owner,$binding,$read){
    return vp3_initiative_followthrough_transaction_v1($pdo,static function()use($pdo,$owner,$binding,$read,$at,$deliver){
        vp3_initiative_owner_lock_v1($pdo,$owner);
        return vp3_ob1_review_commitments_v4($pdo,$owner,$binding,$read()['items'],$deliver,$at);
    });
};
$saved=static fn()=>$pdo->query("SELECT * FROM vp3_ob1_decisions_v4")->fetchAll(PDO::FETCH_ASSOC);
$goal=['binding'=>$binding,'primary'=>$taskRef,'sources'=>[$taskRef=>$items[$taskRef]['revision']],
    'tool'=>'brainstorm.explore','report'=>false];
vp3_initiative_enqueue_v1($pdo,$owner,'initiative.prepare',$goal,hash('sha256','background-brainstorm'),$occupied);
canvas_pipeline_claim($occupied);
$beforePlans=canvas_pipeline_runs('initiative.plan');
$head=end($beforePlans);
canvas_pipeline_check((bool)$head,'a separate executive review is available to claim');
canvas_pipeline_claim((int)$head['id']);
$pdo->exec("DELETE FROM agent_memory_items WHERE memory_type='initiative_sweep' AND subject='coordination-scan'");
if($early){
    canvas_pipeline_check(vp3_initiative_schedule_coordination_v1($pdo,$owner,$binding,false,$outcome,allowDelivery:false)
        &&$outcome!=='not_due'&&!$saved()&&vp3_coordination_scan_due_v1($owner,$binding,true),
        'A foreground scan cannot postpone the upcoming worker commitment check');
}
vp3_initiative_schedule_v1($pdo,$owner,7);
$received=vp3_role_rows_v3($pdo,vp3_role_scope_v3($owner,$binding),'report',time());
canvas_pipeline_check(count(array_filter($received,static fn($r)=>$r['role_id']==='tasks'&&$r['mind_epoch']>0&&!$r['ob1_epoch']))===1,
    'a new task report is acknowledged during a recent review before OB1 is available');
canvas_pipeline_check((int)$pdo->query("SELECT COUNT(*) FROM agent_workflow_runs WHERE id=$occupied AND status='executing'")->fetchColumn()===1,
    'the independent Brainstorm job still holds its own lease');
$decision=$saved();
canvas_pipeline_check(count($decision)===1&&$decision[0]['reason']==='private_rules'
    &&count(json_decode($decision[0]['sources_json'],true))===3,'OB1 combines three quiet sources without posting under a private rule');
$routes=array_map(static fn($item)=>['specialist'=>$item['specialist'],'action'=>'ask'],$items);
$joint=vp3_ob1_adjustments_v4($items,$routes,$now);
$reverse=vp3_ob1_adjustments_v4(array_reverse($items,true),array_reverse($routes,true),$now);
canvas_pipeline_check(count($joint)===1&&$reverse==$joint,'venue conclusion survives reversed arrival order');
foreach([$gmailRef,$calendarRef,$taskRef] as $ref){
    $solo=[$ref=>$items[$ref]];
    canvas_pipeline_check(!vp3_ob1_adjustments_v4($solo,$routes,$now)&&
        !vp3_ob1_adjustments_v4(array_diff_key($items,$solo),$routes,$now),
        'no solo or missing decisive input can certify the joint adjustment');
}
$copy=$items;$copy[$taskRef]['canonical_ref']=$gmailRef;
canvas_pipeline_check(vp3_ob1_adjustments_v4($copy,$routes,$now)===[],'a copied finding supplies no independent vote');
$copy=$items;$copy[$taskRef]['specialist']='gmail';
canvas_pipeline_check(!isset(vp3_coordination_scan_items_v1(['items'=>$copy])[$taskRef]),'an adapter cannot claim someone else’s source');
$copy=$items;$copy[$calendarRef]['start_at']=gmdate(DATE_ATOM,$start+86400);
canvas_pipeline_check(!vp3_ob1_adjustments_v4($copy,$routes,$now),'a different occurrence cannot substitute for the moved appointment');
canvas_pipeline_check(!vp3_ob1_preparation_v4('Travel 10-20 minutes, Setup 30 minutes')
    &&!vp3_ob1_preparation_v4('Travel -20 min, Setup 30 min')
    &&!vp3_ob1_preparation_v4('Travel 20 min, Setup 5 min, Setup 25 min'),'uncertain preparation times cannot become deadlines');
coordination_fixture_rule($pdo,$owner,'tasks','overdue','ask');
coordination_fixture_rule($pdo,$owner,'tasks','waiting_owner','ask');
coordination_fixture_rule($pdo,$owner,'planning','changed','report');
coordination_fixture_rule($pdo,$owner,'gmail','needs_attention','ask');
$alerts=static fn(bool $on)=>vp3_initiative_in_scope_v1($owner,7,
    static fn()=>vp3_opportunity_save_control($owner,$binding,'settings',['alerts'=>$on]));
$alerts(false);
canvas_pipeline_check(!$evaluate($now)&&$saved()[0]['reason']==='private_rules','the owner can silence executive suggestions independently of report access');
$alerts(true);
if($early){
    $lead=vp3_ob1_departure_lead_v9();
    $threshold=$window['depart']-$lead;
    $earlier=vp3_ob1_candidates_v4($pdo,$owner,$binding,$items,$threshold-1);
    $eligible=vp3_ob1_candidates_v4($pdo,$owner,$binding,$items,$threshold);
    canvas_pipeline_check($lead===900&&$earlier&&!reset($earlier)['urgent']&&$eligible&&reset($eligible)['urgent']
        &&$window['depart']-$now===240,'A warning can fit before departure, with the previous pass too early');
    canvas_pipeline_check(!vp3_ob1_candidates_v4($pdo,$owner,$binding,$items,$start),
        'The exact appointment start still expires the warning');
}
$handled=$evaluate($now);
$again=$evaluate($now);
$events=static fn()=>$pdo->query("SELECT * FROM vp3_specialist_events_v1 WHERE kind='ob1_adjustment' ORDER BY id")->fetchAll(PDO::FETCH_ASSOC);
canvas_pipeline_check(count($handled)===3&&$again===$handled&&count($events())===1,'one alert intent after the rules permit it, with all three revisions');
$pdo->exec('CREATE TABLE IF NOT EXISTS agent_main_feeds_v1(owner_user_id INTEGER PRIMARY KEY,conversation_id INTEGER UNIQUE)');
$pdo->exec('DELETE FROM agent_main_feeds_v1');
$pdo->exec('INSERT INTO agent_main_feeds_v1 VALUES(1,9999)');
$countChats=static fn()=>(int)$pdo->query('SELECT COUNT(*) FROM chat_conversations')->fetchColumn();
$before=$countChats();
$stats=vp3_specialist_events_drain_v1($pdo,5);
canvas_pipeline_check($stats['retry']===1&&$events()[0]['state']==='pending'&&$countChats()===$before,
    'missing private target stays pending without adding a chat or using another agent');
$pdo->exec('UPDATE agent_main_feeds_v1 SET conversation_id=11 WHERE owner_user_id=1');
$retry=static fn()=>$pdo->exec("UPDATE vp3_specialist_events_v1 SET next_epoch=0 WHERE kind='ob1_adjustment'");
require __DIR__.'/fixtures/owner-review-v6.php';
$retry();
$pdo->failGmailSource=true;
$stats=vp3_specialist_events_drain_v1($pdo,5);
$pdo->failGmailSource=false;
canvas_pipeline_check($stats['retry']===1&&$events()[0]['state']==='pending','a failed Gmail reread cannot confirm, withdraw or post the decision');
$retry();
if(in_array('--crash-boundaries',$argv??[],true)){
    require __DIR__.'/fixtures/ob1-crash-boundaries-v7.php';
    return;
}
$stats=vp3_specialist_events_drain_v1($pdo,5);
canvas_pipeline_check($stats['posted']===1&&array_sum(vp3_specialist_events_drain_v1($pdo,5))===0,
    'fresh native proofs post once to the verified Main Feed after recovery');
$post=coordination_fixture_message((int)$events()[0]['message_id']);
$ownerPostedV6($post);
$alert=static fn()=>vp3_ob1_advice_current_v4($pdo,$events()[0],$owner,true);
canvas_pipeline_check(str_contains($alert(),'MST')&&($early?str_contains($alert(),'Allow time for travel and setup'):str_contains($alert(),$saved()[0]['late_minutes'].' min late'))
    &&mb_strlen('OB1 · '.$alert())<=160,'The short alert fits the current local appointment and predicted setup delay.');
$view=static fn()=>vp3_specialist_event_history_v1($pdo,$owner,7,11,$post,json_decode($post['context_json'],true));
canvas_pipeline_check(str_contains($view(),'MST')&&str_contains($view(),'Tasks & Lists, Planning & Scheduling, Gmail')&&!str_contains(json_encode($saved()),'vendor'),
    'the protected suggestion cites all three specialists without retaining the underlying correspondence');
$postedAdvice=$view();
if($early)canvas_pipeline_check(str_contains($postedAdvice,'before you go')&&!str_contains($postedAdvice,'late.'),
    'An upcoming departure is never presented as a missed one');
coordination_fixture_gmail_observe($pdo,$owner,2,'Correction. The launch rehearsal is at its original venue.');
$evaluate($now+5);
$ownerWithdrawnV6();
canvas_pipeline_check($alert()===null,'A superseded decision cannot produce a detailed alert.');
canvas_pipeline_check($saved()[0]['disposition']==='withdrawn'&&str_contains($view(),'no longer current')
    &&count($events())===1,'the correction withdraws the conclusion in the original Chat without another announcement');
require_once dirname(__DIR__).'/includes/agent-coordination-chat-v1.php';
$archivedAdvice=vp3_ob1_archived_advice_v4($pdo,$events()[0],$owner);
canvas_pipeline_check($archivedAdvice===$postedAdvice
    &&vp3_ob1_archived_advice_v4($pdo,$events()[0],['id'=>2])===null
    &&vp3_ob1_archived_advice_v4($pdo,array_replace($events()[0],['message_id'=>(int)$post['id']+1]),$owner)===null,
    'OB1 reconstructs only the original private schedule advice for the posted decision');
$archivedPost=vp3_coordination_chat_history_v1($pdo,$owner,7,11,[$post],true)[0];
$archivedContext=json_decode($archivedPost['context_json'],true,32,JSON_THROW_ON_ERROR);
canvas_pipeline_check(str_contains($archivedPost['message'],$postedAdvice)
    &&($archivedContext['specialist_history_v1']??false)===true&&!isset($archivedContext['priority_adjustment'])
    &&!str_contains($archivedPost['message'],'vendor')&&$alert()===null,
    'The past schedule advice remains readable in Chat without a live alert or private source content');
// Advance only the disposable audit cleanup clock. No provider, delivery
// worker or live clock is involved in the historical Chat read.
$pdo->beginTransaction();
try{
    $later=$start+8*86400;
    vp3_ob1_review_commitments_v4($pdo,$owner,$binding,[],false,$later);
    vp3_owner_prune_v6($pdo,$later);
    $pastEvent=$events()[0];
    $savedContext=json_decode($post['context_json'],true,32,JSON_THROW_ON_ERROR);
    $copy=vp3_specialist_read_copy_v1($pastEvent,$savedContext);
    canvas_pipeline_check(!$saved()&&!vp3_owner_lookup_v6($pdo,vp3_owner_event_scope_v6($pastEvent),vp3_owner_event_id_v6($pastEvent))
        &&vp3_ob1_archived_advice_v4($pdo,$pastEvent,$owner)===null
        &&($copy['kind']??null)==='ob1_schedule_v1'&&!preg_match('/vendor|rehearsal|gmail:|office:|calendar:/i',json_encode($copy)),
        'The message retains only protected schedule facts after OB1 and owner decision cleanup');
    $afterCleanup=vp3_coordination_chat_history_v1($pdo,$owner,7,11,[$post],true)[0];
    canvas_pipeline_check($afterCleanup===$archivedPost&&!isset($archivedContext['specialist_copy_v1'])
        &&str_contains($view(),'no longer current')&&$alert()===null,
        'The original schedule wording survives eight days while model history and push still require current evidence');
    $pdo->exec("SAVEPOINT policy_change");
    $pdo->exec("UPDATE agent_memory_items SET metadata_json=json_set(metadata_json,'$.revision','".str_repeat('f',32)."') WHERE memory_type='initiative_policy' AND user_agent_id=7");
    canvas_pipeline_check(vp3_specialist_post_diagnostic_v1($pdo,$owner,7,11,$post)['display']==='retired'
        &&vp3_coordination_chat_history_v1($pdo,$owner,7,11,[$post],true)[0]===$archivedPost,
        'authorized OB1 advice remains historical after a settings change');
    $pdo->exec("ROLLBACK TO SAVEPOINT policy_change");
    $pdo->exec("RELEASE SAVEPOINT policy_change");
    $wrongGrant=$copy;
    $wrongGrant['role_revision']=str_repeat('0',64);
    $oldContext=array_replace($savedContext,['specialist_copy_v1'=>vp3_specialist_save_copy_v1($pastEvent,$wrongGrant)]);
    canvas_pipeline_check(vp3_ob1_saved_advice_v4($pdo,$pastEvent,$owner,$oldContext)===null
        &&vp3_ob1_saved_advice_v4($pdo,$pastEvent,['id'=>2],$savedContext)===null
        &&vp3_ob1_saved_advice_v4($pdo,array_replace($pastEvent,['id'=>(int)$pastEvent['id']+1]),$owner,$savedContext)===null,
        'A changed role grant, different owner or unrelated event cannot reopen an archived schedule');
    $damaged=array_replace($post,['context_json'=>json_encode(array_replace($savedContext,['specialist_copy_v1'=>'invalid']))]);
    $redacted=vp3_coordination_chat_history_v1($pdo,$owner,7,11,[$damaged],true)[0];
    canvas_pipeline_check(!str_contains($redacted['message'],$postedAdvice)&&!str_contains($redacted['context_json'],'specialist_copy_v1'),
        'A damaged historical copy fails closed and never appears in the browser response');
}finally{$pdo->rollBack();}
$pdo->exec('UPDATE agent_main_feeds_v1 SET conversation_id=9999 WHERE owner_user_id=1');
canvas_pipeline_check(vp3_ob1_archived_advice_v4($pdo,$events()[0],$owner)===null,
    'A changed Main Feed cannot receive archived schedule details from a different Chat');
$pdo->exec('UPDATE agent_main_feeds_v1 SET conversation_id=11 WHERE owner_user_id=1');
coordination_fixture_gmail_observe($pdo,$owner,3,'The launch rehearsal moved to a new venue.');
$evaluate($now+10);
canvas_pipeline_check(count($events())===2,'a later revision receives a separate pending decision');
coordination_fixture_gmail_observe($pdo,$owner,4,'Correction. The launch rehearsal was not moved.');
$stats=vp3_specialist_events_drain_v1($pdo,5);
canvas_pipeline_check($stats['superseded']===1&&$events()[1]['message_id']==0&&vp3_ob1_decision_v4($pdo,vp3_role_scope_v3($owner,$binding),$events()[1]['source_key'])['disposition']==='withdrawn',
    'a correction between the worker and delivery cancels the pending alert');
coordination_fixture_gmail_observe($pdo,$owner,5,'The launch rehearsal moved to a new venue.');
$evaluate($now+15);
canvas_pipeline_check(count($events())===3&&$events()[2]['state']==='pending','a changed source permits a new assessment');
$alerts(false);
$evaluate($now+16);
$stats=vp3_specialist_events_drain_v1($pdo,5);
$alerts(true);
canvas_pipeline_check($stats['superseded']===1&&!$evaluate($now+17)&&count($events())===3
    &&vp3_ob1_decision_v4($pdo,vp3_role_scope_v3($owner,$binding),$events()[2]['source_key'])['disposition']==='withdrawn',
    'muting before delivery retires the queued decision and restoring alerts cannot replay it');
$registry=vp3_coordination_source_registry_v1();
$nativeRoles=array_diff(array_column($registry,'specialist'),['casual']);
canvas_pipeline_check(count($registry)===14&&count(array_unique($nativeRoles))===13
    &&!array_diff($nativeRoles,array_keys(vp3_specialist_catalog_v1()))&&$registry['casual']['sweep']==='never',
    'each reader has an independent catalog identity, with Casual Check-in kept separate');
// Exercise the exact owner selection predicate against a current, otherwise idle policy.
$ownerDue=static function()use($pdo,$now){
    $values=[];
    $due=vp3_ob1_due_clause_v4($pdo,$now,gmdate('Y-m-d H:i:s',$now-30),$values);
    $q=$pdo->prepare("SELECT p.id FROM agent_memory_items p LEFT JOIN agent_memory_items s
        ON s.user_id=p.user_id AND s.user_agent_id=p.user_agent_id AND s.subject='last-review'
        WHERE p.user_id=1 AND p.user_agent_id=7 AND p.memory_type='initiative_policy'
        AND (0 $due)");
    $q->execute($values);
    return (bool)$q->fetchColumn();
};
$pdo->beginTransaction();
$pdo->exec("UPDATE vp3_role_journal_v3 SET ob1_epoch=observed_epoch WHERE kind='report'");
$pdo->exec("UPDATE vp3_ob1_decisions_v4 SET disposition='held',due_epoch=".($now+100));
canvas_pipeline_check(!$ownerDue(),'an idle owner does not require another executive assessment before the saved deadline');
$pdo->exec("UPDATE vp3_ob1_decisions_v4 SET due_epoch=".($now-1));
canvas_pipeline_check($ownerDue(),'the owner is due without a Chat request or another specialist deadline');
$pdo->exec("UPDATE vp3_ob1_decisions_v4 SET policy_revision='".str_repeat('0',32)."'");
canvas_pipeline_check(!$ownerDue(),'a superseded policy cannot schedule a private review');
$pdo->rollBack();
require_once dirname(__DIR__).'/includes/agent-cognitive-loop-v310.php';
$service=vp3_initiative_sweep_v1($pdo,5);
canvas_pipeline_check($service['failed']===0,'the autonomous server sweep accepts the new owner deadline predicate');
// Persist three receipts in a separate store and close the worker's connection.
$path=$fixtureRoot.'/receipt.sqlite';
$store=new PDO('sqlite:'.$path);
vp3_role_install_v3($store);
$readerScope=vp3_role_scope_v3($owner,$binding);
$inbox=[];$epochs=[];
foreach(['tasks','planning','gmail'] as $id){
    $k=hash('sha256','report-'.$id);
    $inbox[$k]=$id==='gmail'?['specialist'=>'email','latest_completed_scan'=>['important'=>1]]:['specialist'=>$id,'priority'=>'high'];
    $epochs[$id]=hash('sha256','active-'.$id);
    vp3_role_record_v3($store,$readerScope,$id,'report',$k,$epochs[$id],$k,'verified',1,$now,$now,$now+3600);
}
$batch=vp3_role_select_v3($store,$owner,$binding,$inbox,$epochs,'ob1');
canvas_pipeline_check(array_keys($batch)===[hash('sha256','report-gmail'),hash('sha256','report-tasks')],
    'a verified urgent scan and the oldest routine report share a turn, regardless of self-reported priority');
vp3_role_accept_v3($store,$readerScope,array_values($batch),'ob1',$now,123);
$store=null;
$store=new PDO('sqlite:'.$path);
$third=vp3_role_select_v3($store,$owner,$binding,$inbox,$epochs,'ob1');
canvas_pipeline_check(array_keys($third)===[hash('sha256','report-planning')]
    &&vp3_role_select_v3($store,$owner,$binding,['invalid'=>[]],$epochs,'ob1')===[],
    'the third exact result survives a database reconnect but a missing source cannot stand in for it');
vp3_role_accept_v3($store,$readerScope,array_values($third),'ob1',$now+1,124);
canvas_pipeline_check(!vp3_role_select_v3($store,$owner,$binding,$inbox,$epochs,'ob1'),
    'a second successful pass consumes the last exact receipt once');
$store=null;
unlink($path);
echo "OB1_COMMITMENTS_V4=PASS\n";
