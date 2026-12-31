<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli')exit(1);
require_once __DIR__.'/../includes/specialist-events-v1.php';
require_once __DIR__.'/../includes/agent-initiative-v1.php';
require_once __DIR__.'/../includes/agent-specialist-delivery-v5.php';
function db():PDO{return $GLOBALS['db'];}
function table_exists($name):bool{return schema_metadata_table_exists(db(),$name);}
function column_exists($table,$name):bool{return schema_metadata_column_exists(db(),$table,$name);}
function agent_brain_schema_ready():bool{return true;}
function agent_brain_normalize($value):string{return trim($value);}
function user_agent_principal_v236($user,$agent):array{return ["kind"=>"system","agent_id"=>0,"viewer_user_id"=>1];}
function has_permission($permission,$user,$reload=false):bool{return (int)$user['id']===1;}
function check(bool $ok,string $why):void{
    if(!$ok)throw new RuntimeException($why);
    $GLOBALS['checks']++;
}
$checks=0;$now=time();$open=in_array('--chat-open',$argv,true);
$db=new PDO('sqlite::memory:');
$db->exec("CREATE TABLE users(id INTEGER PRIMARY KEY,is_active INT);
    INSERT INTO users VALUES(1,1);
    CREATE TABLE chat_conversations(id INTEGER PRIMARY KEY,user_id INT,user_agent_id INT,updated_at TEXT,is_shared INT);
    INSERT INTO chat_conversations VALUES(17,1,NULL,NULL,0);
    CREATE TABLE chat_messages(id INTEGER PRIMARY KEY,conversation_id INT,user_id INT,role TEXT,message TEXT,context_json TEXT,created_at TEXT);
    CREATE TABLE agent_memory_items(id INTEGER PRIMARY KEY,user_id INT,user_agent_id INT,memory_type TEXT,subject TEXT,memory_hash TEXT,is_active INT,metadata_json TEXT);");
vp3_specialist_events_install_v1($db);
$user=['id'=>1,'is_active'=>1];
$policy=['owner_user_id'=>1,'agent_id'=>0,'conversation_id'=>17,'revision'=>str_repeat('a',32),'enabled'=>true];
$scope=vp3_role_scope_v3($user,$policy);
$db->prepare("INSERT INTO agent_memory_items VALUES (1,1,NULL,'initiative_policy','owner-opt-in',?,1,?)")
    ->execute([vp3_agent_memory_scope_hash_v410(0,agent_brain_v122_memory_hash('initiative_policy','owner-opt-in')),json_encode($policy)]);
check(vp3_initiative_policy_v1($user,0)===$policy,'Opt-in must be live');
$reports=vp3_delivery_report_v5('mission','cloud_mission',[1,0,17,'private mission'],['revision 1'],[
    'observed'=>'step_failed','verified_steps'=>1,'total_steps'=>3,'next_step'=>2,'next_check'=>'PRIVATE TEXT']);
$digest=array_key_first($reports);$item=$reports[$digest];
$prompt=vp3_engagement_prompt_v1($item,$now);
check(str_contains($prompt,'1 of 3')&&!str_contains($prompt,'PRIVATE'),'Only verified progress');
foreach(['worker_busy','lease_needs_recovery','evidence_gap','steps_receipted','next_step_pending'] as $state)
    check(vp3_engagement_prompt_v1(['observed'=>$state]+$item,$now)===null,'No activity prompt for '.$state);
foreach(['expired'=>['expires_epoch'=>$now],'revoked'=>['revoked'=>true],'bad revision'=>['source_revision'=>'x'],
    'partial'=>['partial'=>true],'wrong step'=>['next_step'=>3]] as $case=>$patch)
    check(vp3_engagement_prompt_v1($patch+$item,$now)===null,$case);
foreach(vp3_specialist_catalog_v1() as $role=>$entry)
    check(vp3_engagement_prompt_v1(['specialist'=>$role,'state'=>'ready','priority'=>'critical','question'=>'PRIVATE'],$now)===null,
        'No provider-only prompt for '.$role);
foreach([
    ['specialist'=>'commerce','business_review'=>true,'source_kind'=>'refund_request','verified_payment'=>true,'customer_decision'=>true,'request_state'=>'pending','request_epoch'=>$now-10],
    ['specialist'=>'hardware','connected_review'=>true,'source_kind'=>'prototype_lab','observed'=>'component_conflict','component_issues'=>['private']],
    ['specialist'=>'development','delivery_review'=>true,'source_kind'=>'private_revision','permission'=>'administrator_review_only','observed'=>'stage_needs_revalidation'],
    ['specialist'=>'production','private_review'=>true,'source_kind'=>'production_capture','capture_state'=>'type_mismatch'],
    ['specialist'=>'video','private_review'=>true,'source_kind'=>'production_capture','capture_state'=>'completed','affected_cuts'=>[['status'=>'range_changed']]],
] as $case){
    $text=vp3_engagement_prompt_v1($case+['state'=>'ready','source_revision'=>$digest,'case_ref'=>$digest,'subject'=>'PRIVATE'],$now);
    check($text!==null&&!str_contains($text,'PRIVATE'),'Action-specific prompt for '.$case['specialist']);
}
$commerce=['specialist'=>'commerce','business_review'=>true,'state'=>'ready','customer_decision'=>true,
    'source_revision'=>$digest,'case_key'=>$digest];
$refund=['source_kind'=>'refund_request','request_state'=>'pending','request_epoch'=>$now-600]+$commerce;
check(vp3_engagement_prompt_v1($refund,$now)===null,'No payment proof from refund metadata alone');
check(vp3_engagement_prompt_v1(['source_kind'=>'payment_review']+$commerce,$now)===null,'A payment-review flag stays private');
$overdue=['source_kind'=>'overdue_fulfillment','due_epoch'=>$now-600]+$commerce;
check(vp3_engagement_prompt_v1($overdue,$now)===null,'Short processing delay stays private');
check(vp3_engagement_prompt_v1($overdue,$now+3000)!==null,'Verified fulfillment overdue by an hour is material');
$epoch=vp3_role_epoch_v3($user,'mission',vp3_specialist_runtime_access_v1($db,$user,'mission',true));
$entry=vp3_role_record_v3($db,$scope,'mission','report',$digest,$epoch,$digest,'verified',1,$now,$now,$now+3600);
$review=fn()=>vp3_owner_reviewed_v6($db,$user,$policy,[$digest=>$entry],$reports,81,$now);
$review();
check(!$db->query('SELECT count(*) FROM vp3_specialist_events_v1')->fetchColumn(),'No unaccepted report');
vp3_role_accept_v3($db,$scope,[$entry],'ob1',$now,81);
$review();$review();
$events=$db->query('SELECT * FROM vp3_specialist_events_v1')->fetchAll(PDO::FETCH_ASSOC);
check(count($events)===1&&$events[0]['kind']==='review_finding','One event per accepted decision');
$event=$events[0];
$row=vp3_owner_lookup_v6($db,$scope,vp3_owner_event_id_v6($event));
check(!vp3_owner_interruption_v6($event)&&$row['importance']==='normal','No elevated alert');
check(vp3_engagement_receipt_v1($db,$scope,$row,$now)===$digest,'Exact journal binding');
check(vp3_engagement_receipt_v1($db,[2,0,17,$scope[3]],$row,$now)===null,'Other owner');
foreach(['declined','dismissed','accepted','corrected','performed'] as $choice)
    check(vp3_engagement_hold_v1($db,$scope,['response'=>$choice]+$row,$user,$now)===$choice,$choice);
check(vp3_engagement_hold_v1($db,$scope,['owner_priority'=>'low']+$row,$user,$now)==='owner_priority','Owner low priority');
check(vp3_engagement_hold_v1($db,$scope,['snooze_until'=>$now+10]+$row,$user,$now)==='deferred','Snooze');
$minute=(int)gmdate('H')*60+(int)gmdate('i');
$db->prepare("INSERT INTO vp3_owner_quiet_v6 VALUES(?,?,?,?,?,?,'UTC',1)")->execute([...$scope,$minute,($minute+30)%1440]);
$drain=fn()=>vp3_specialist_events_drain_v1($db,3,true);
$drain();
$summary=fn()=>vp3_engagement_summary_v1($db,$scope,time());
check(($summary()['reasons']['quiet']??0)===1,'Quiet hours postpone the worker');
$db->exec('DELETE FROM vp3_owner_quiet_v6; UPDATE vp3_specialist_events_v1 SET next_epoch=0');
check($drain()['superseded']===1,'Missing native evidence cancels delivery');
check(!$db->query('SELECT COUNT(*) FROM chat_messages')->fetchColumn(),'No message on stale source');
check($summary()['rows'][0]['reason']==='source_changed'&&$summary()['rows'][0]['run_id']===81,'Safe diagnostics');
check(!str_contains(json_encode($summary()),'PRIVATE'),'No private details in diagnostics');
check(vp3_engagement_summary_v1($db,[1,0,18,$scope[3]],$now)['reviewed']===0,'Scoped diagnostics');
// Exercise the Chat writer with the validated constant copy in a rollback-only transaction.
$db->beginTransaction();
$mid=vp3_specialist_event_chat_v1($db,$event,$prompt);
$post=$db->query('SELECT * FROM chat_messages')->fetch(PDO::FETCH_ASSOC);
$context=json_decode($post['context_json'],true);
check($post['message']===$prompt&&$context['skip_brain_archive']===true&&$context['owner_decision_id']===$row['decision_id'],'Bound Chat receipt');
check(vp3_engagement_history_v1($db,$event,$user,$post,true)===$prompt,'Owner can review copy');
check(vp3_engagement_hold_v1($db,$scope,$row,$user,$now)==='question_spacing','Recent assistant message holds next finding');

check(vp3_role_event_v3($db,$event,$mid)===$mid&&vp3_role_event_v3($db,$event)===$mid,'Single delivery receipt');
$db->rollBack();
// Build a native Mission awaiting assignment review, then run the real scoped worker.
require_once __DIR__.'/../includes/agent-specialist-review-v2.php';
require_once __DIR__.'/../includes/initiative-work-mission-v1.php';
$db->exec("CREATE TABLE agent_cloud_missions_v1(mission_id TEXT,owner_user_id INT,agent_id INT,run_id INT,revision INT,config_json TEXT,created_at TEXT);
    CREATE TABLE agent_workflow_events(id INT);
    CREATE TABLE agent_workflow_runs(id INT,owner_user_id INT,agent_id INT,source_kind TEXT,source_key TEXT,execution_target TEXT,status TEXT,goal TEXT,approval_status TEXT,workflow_type TEXT,dedupe_key TEXT,requires_approval INT);
    CREATE TABLE agent_workflow_actions(id INT,run_id INT,owner_user_id INT,sequence_no INT,action_key TEXT,execution_target TEXT,status TEXT,attempt_count INT,requires_approval INT);
    INSERT INTO agent_workflow_runs VALUES(15,1,NULL,'cloud_mission','test-mission','cloud','approval_pending','CONFIDENTIAL','pending','cloud_mission','stable',1);
    INSERT INTO agent_workflow_actions VALUES(33,15,1,1,'test-task','cloud','approval_pending',0,1)");
$stamp=vp3_specialist_runtime_stamp_v1(vp3_specialist_runtime_access_v1($db,$user,'mission',true));
$config=['thread_id'=>17,'assignments'=>[['task_id'=>'test-task','tools'=>[],'actions'=>[]]],'_specialist_management'=>$stamp];
$db->prepare("INSERT INTO agent_cloud_missions_v1 VALUES ('test-mission',1,0,15,1,?,CURRENT_TIMESTAMP)")->execute([json_encode($config)]);
[$coverage,$native]=vp3_delivery_page_v5($db,$user,$policy,'mission',0,$stamp);
check(count($native)===1,'One authorized native mission');
$key=array_key_first($native);
$review=vp3_review_initial_v2($stamp,$now);
$review['role_epoch']=$epoch;
$review['coverage']=$coverage;
$review['source_pages']=[['offset'=>0,'keys'=>[$key]]];
$record=['contract'=>'vp3.specialist-review.v2','owner'=>1,'agent'=>0,'role'=>'mission','binding_revision'=>$scope[3],'progress'=>$review];
$db->prepare("INSERT INTO agent_memory_items VALUES(2,1,NULL,'initiative_sweep','specialist-review-v2:mission','review',1,?)")
    ->execute([json_encode($record,JSON_THROW_ON_ERROR)]);
$ref=vp3_role_record_v3($db,$scope,'mission','report',$key,$epoch,$key,'verified',1,$now,$now,$now+3600);
vp3_role_accept_v3($db,$scope,[$ref],'ob1',$now,82);
vp3_owner_reviewed_v6($db,$user,$policy,[$key=>$ref],$native,82,$now);
// Mimic the preceding build's ordinary private disposition with six hours left.
$db->exec("DELETE FROM vp3_specialist_events_v1 WHERE state='pending';
    UPDATE vp3_report_attention_v8 SET disposition='private',eligible_epoch=0,basis='review_proof',due_epoch=reviewed_epoch+21600
    WHERE disposition='pending'");
vp3_attention_revisit_v8($db,$scope,[$key=>$ref],$native,$now);
check(($summary()['reasons']['review_finding']??0)===1,'Reconsider live past decisions on upgrade');
$db->exec("CREATE TABLE agent_activity_state(user_id INT,surface TEXT,context_key TEXT,activity_state TEXT,last_heartbeat_at TEXT,details_json TEXT);
    CREATE TABLE agent_activity_events(id INT)");
$activity=['conversation_id'=>17,'visible'=>true,'chat_focused'=>true,'chat_busy'=>true,'chat_busy_reason'=>'typed_draft'];
$db->prepare("INSERT INTO agent_activity_state VALUES(1,'chat','chat:17','working',CURRENT_TIMESTAMP,?)")
    ->execute([json_encode($activity)]);
$drain();
check(($summary()['reasons']['composing']??0)===1,'Live composer holds new question');
if(in_array('--reliability',$argv,true)){
    $held=array_values(array_filter($summary()['rows'],fn($r)=>$r['reason']==='composing'))[0];
    $due=(int)$db->query("SELECT next_epoch FROM vp3_specialist_events_v1 WHERE state='pending'")->fetchColumn();
    check($due>time()&&$held['next_check_at']===$due&&$held['next_eligible_at']===$due
        &&$held['review_age_seconds']>=0&&$held['decision_age_seconds']>=0,'DDD exposes scheduled check, age and hold');
    $draft=['visible'=>false,'chat_focused'=>false,'chat_busy_reason'=>'restored_draft']+$activity;
    $pending=$db->query("SELECT * FROM vp3_specialist_events_v1 WHERE state='pending'")->fetch(PDO::FETCH_ASSOC);
    foreach([0,60,90,91] as $age){
        $db->beginTransaction();
        $db->prepare("UPDATE agent_activity_state SET details_json=?,activity_state='idle',last_heartbeat_at=datetime('now',?)")
            ->execute([json_encode($draft),"-{$age} seconds"]);
        [$reason,$postId]=vp3_engagement_delivery_v1($db,$pending,$user,time());
        check($reason==='posted'&&$postId>0,"A hidden restored draft cannot renew the hold at $age s");
        $db->rollBack();
    }
    foreach(['voice_preview','voice_turn','voice_playback','chat_request'] as $busy){
        $db->prepare("UPDATE agent_activity_state SET details_json=?,last_heartbeat_at=CURRENT_TIMESTAMP")
            ->execute([json_encode(['chat_busy_reason'=>$busy]+$draft)]);
        check(vp3_attention_busy_v8($db,$user,17,true),"Protect an unfinished $busy even while hidden");
    }
    $db->prepare("UPDATE agent_activity_state SET details_json=?")->execute([json_encode($draft)]);
    check(vp3_attention_busy_v8($db,$user,17,false),'Other delivery paths preserve existing timing');
    if(!$open)$db->exec('DELETE FROM agent_activity_state');
}elseif($open){
    $activity['chat_busy']=false;
    unset($activity['chat_busy_reason']);
    $db->prepare("UPDATE agent_activity_state SET details_json=?")->execute([json_encode($activity)]);
}else $db->exec('DELETE FROM agent_activity_state');
$db->exec('UPDATE vp3_specialist_events_v1 SET next_epoch=0');
$pending=$db->query("SELECT * FROM vp3_specialist_events_v1 WHERE state='pending'")->fetch(PDO::FETCH_ASSOC);
foreach([
    'Changed assignment'=>"UPDATE vp3_role_journal_v3 SET status='withdrawn' WHERE run_id=82",
    'Disabled initiative'=>"UPDATE agent_memory_items SET is_active=0 WHERE id=1",
    'Changed grant'=>"UPDATE vp3_owner_decisions_v6 SET authority='".str_repeat('c',64)."' WHERE run_id=82",
    'Shared destination'=>"UPDATE chat_conversations SET is_shared=1",
    'Revision mismatch'=>"UPDATE agent_cloud_missions_v1 SET revision=revision+1"
] as $case=>$change){
    $db->beginTransaction();
    $db->exec($change);
    [$reason,$blocked]=vp3_engagement_delivery_v1($db,$pending,$user,time());
    check(!$blocked&&in_array($reason,['destination_changed','source_changed'],true),$case);
    $db->rollBack();
}
check($drain()['posted']===1,'Verified native finding reaches Chat');
check($drain()['posted']===0,'No second post on repeated worker run');
check($summary()['posted']===1&&$summary()['last_post_epoch']>0,'Count verified post in diagnostics');
$saved=$db->query('SELECT * FROM chat_messages')->fetch(PDO::FETCH_ASSOC);
require_once __DIR__.'/../includes/main-feed-push-worker-v1.php';
foreach([true,false] as $preview){
    check(vp3_main_push_caption_v1($db,$user,['agent_id'=>0,'conversation_id'=>17],$saved,time(),$preview)===null,
        'New private message excluded from push cursor');
}
$ctx=json_decode($saved['context_json'],true);
$visible=vp3_specialist_event_history_v1($db,$user,0,17,$saved,$ctx,$image,true);
check(str_starts_with($visible,'Missions · ')&&str_contains($visible,'assignments')&&!str_contains($visible,'CONFIDENTIAL'),'Scoped Chat display only');
check(vp3_specialist_event_history_v1($db,$user,0,17,$saved,$ctx)===$visible,'Live question supports reply context');
$db->exec('UPDATE agent_cloud_missions_v1 SET revision=revision+1');
check(vp3_specialist_event_history_v1($db,$user,0,17,$saved,$ctx)==='Specialist update is no longer available.','Withhold expired review from model and voice');
// A new native revision with the same owner decision must not repeat a prompt.
[$coverage,$updated]=vp3_delivery_page_v5($db,$user,$policy,'mission',0,$stamp);
$current=array_key_first($updated);
$record['progress']['source_pages'][0]['keys']=[$current];
$db->prepare("UPDATE agent_memory_items SET metadata_json=? WHERE id=2")->execute([json_encode($record)]);
$next=vp3_role_record_v3($db,$scope,'mission','report',$current,$epoch,$current,'verified',1,$now,$now,$now+3600);
vp3_role_accept_v3($db,$scope,[$next],'ob1',$now,83);
vp3_owner_reviewed_v6($db,$user,$policy,[$current=>$next],$updated,83,$now);
$drain();
check(($summary()['reasons']['question_spacing']??0)===1,'Recent Chat message protects the conversation');
$db->exec("UPDATE chat_messages SET created_at=datetime('now','-6 minutes'); UPDATE vp3_specialist_events_v1 SET next_epoch=0");
check($drain()['superseded']===1&&($summary()['reasons']['unchanged']??0)===1,'No duplicate question from another revision');
check((int)$db->query('SELECT COUNT(*) FROM chat_messages')->fetchColumn()===1,'Still only one prompt');
$db->exec("UPDATE chat_messages SET context_json='{}'");
check($summary()['posted']===0&&$summary()['last_post_epoch']===0,'No posted count without decision receipt');
check(!in_array('posted',array_column($summary()['rows'],'status'),true),'No posted status without receipt');
// An amount in a pending request is not a payment receipt. Check the native
// reader under an existing transaction, then sever individual proof links.
require_once __DIR__.'/../includes/agent-specialist-business-v5.php';
$db->exec("CREATE TABLE agent_commerce_orders_v800(
    id INTEGER PRIMARY KEY,owner_user_id INT,workspace_owner_user_id INT,order_status TEXT,fulfillment_type TEXT,
    metadata_json TEXT,terms_snapshot_json TEXT,amount_paid_cents INT,amount_refunded_cents INT,amount_due_cents INT,
    total_cents INT,payment_status TEXT,currency TEXT,connection_id INT,cancelled_at TEXT,refunded_at TEXT);
    CREATE TABLE agent_commerce_order_items_v800(id INT,order_id INT,product_id INT,fulfillment_status TEXT,terms_snapshot_json TEXT);
    CREATE TABLE profile_conversation_checkouts_pa5(id INT,order_id INT,review_id TEXT,conversation_id INT,owner_user_id INT,product_id INT,connection_id INT);
    CREATE TABLE agent_commerce_payments_v800(order_id INT,amount_cents INT,status TEXT,provider TEXT,currency TEXT,external_payment_id TEXT,checkout_attempt_id INT);
    CREATE TABLE agent_commerce_checkout_attempts_v800(id INT,order_id INT,connection_id INT,status TEXT,provider TEXT,currency TEXT,external_payment_id TEXT,amount_cents INT)");
$metadata=['source'=>'profile_commerce_v900','profile_checkout_review_id'=>str_repeat('a',32),'profile_conversation_id'=>5,
    'customer_refund_request'=>['request_id'=>str_repeat('c',32),'status'=>'pending','requested_at'=>gmdate('c',$now-600),
        'requested_amount_cents'=>1000,'reason'=>'PRIVATE']];
$db->prepare("INSERT INTO agent_commerce_orders_v800 VALUES (1,1,NULL,'processing','shipping',?,NULL,1000,0,0,1000,'paid','USD',3,NULL,NULL)")
    ->execute([json_encode($metadata)]);
$commerceStamp=vp3_specialist_runtime_stamp_v1(vp3_specialist_runtime_access_v1($db,$user,'commerce',true));
$readRefund=static function()use($db,$user,$policy,$commerceStamp):array{
    [, $rows]=vp3_business_page_v5($db,$user,$policy,'commerce',0,$commerceStamp);
    return array_column($rows,null,'source_kind')['refund_request'];
};
$unconfirmed=$readRefund();
check($unconfirmed['customer_decision']&&vp3_engagement_prompt_v1($unconfirmed,$now)===null,'Unlinked request remains a private owner decision');
$db->exec("INSERT INTO agent_commerce_order_items_v800 VALUES(7,1,12,'processing',NULL);
    INSERT INTO agent_commerce_payments_v800 VALUES(1,1000,'completed','shop','USD','abc',1);
    INSERT INTO agent_commerce_checkout_attempts_v800 VALUES(1,1,3,'completed','shop','USD','abc',1000)");
check($unconfirmed===$readRefund(),'Missing checkout lineage cannot authorize Chat');
$db->prepare('INSERT INTO profile_conversation_checkouts_pa5 VALUES(1,1,?,5,1,12,3)')->execute([str_repeat('a',32)]);
$db->beginTransaction();
$confirmed=$readRefund();
check(($confirmed['verified_payment']??false)&&vp3_engagement_prompt_v1($confirmed,$now)!==null,'Matched payment confirms a current refund request');
check($db->inTransaction(),'Keep caller transaction open');
$db->exec("UPDATE agent_commerce_checkout_attempts_v800 SET external_payment_id='different'");
check($unconfirmed===$readRefund(),'A changed payment removes permission and invalidates the old report digest');
$db->rollBack();
check($confirmed===$readRefund()&&!$db->inTransaction(),'Autonomous verification does not leave a transaction open');
echo "Passed $checks engagement checks (".($open?'Chat open':'no heartbeat').").\n";
