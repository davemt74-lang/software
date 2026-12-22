<?php
declare(strict_types=1);
require_once dirname(__DIR__,2).'/includes/production-video-review-chat-v1.php';
$reviewInboxStart=$video_export_cases;
$reviewStory=str_repeat('6',32);$reviewOther=str_repeat('7',32);
vp3_desk_q_v1($pdo,"INSERT INTO vp3_productions_v1 VALUES(?,2,'Second review production','',NULL,'active',1,1,1)",[$reviewOther]);
vp3_desk_q_v1($pdo,"INSERT INTO vp3_production_members_v1 VALUES (?,1,'contributor',1,1)",[$reviewOther]);
$callReview=static fn(int $actor,string $action,array $fields=[])=>vp3_desk_call_v1($pdo,$actor,$action,$fields,static fn()=>true);
$reviewQueue=static fn(int $actor,string $filter='pending',string $after='')=>$callReview($actor,'video_review_queue',['filter'=>$filter,'after'=>$after]);
$queueItem=static fn(int $actor,string $id,string $filter='pending')=>array_column($reviewQueue($actor,$filter)['items'],null,'id')[$id]??null;
$callProduction(2,'story_create',['id'=>$reviewStory,'title'=>'Review Inbox journey','note'=>'','shared'=>true,'folder_id'=>null]);
// Newer shared, team, and artist conversations are never owner-review destinations.
$pdo->exec("INSERT INTO chat_conversations(id,user_id,title,is_shared,updated_at,artist_workspace_id,team_workspace_id) VALUES
    (12,2,'Shared owner Chat',1,'2026-12-31',NULL,NULL),(13,2,'Artist Chat',0,'2026-12-31',8,NULL),(14,2,'Team Chat',0,'2026-12-31',NULL,9)");
$beforeWork=(int)$pdo->query('SELECT COUNT(*) FROM vp3_desk_video_review_work_v1')->fetchColumn();
$reviewDraft=$callProduction(1,'video_attach',$first+['shared'=>false,'story_id'=>$reviewStory])['id'];
video_export_check(!$queueItem(2,$reviewDraft)&&!vp3_desk_video_review_work_row_v1($pdo,$reviewDraft)
    &&(int)$pdo->query('SELECT COUNT(*) FROM vp3_desk_video_review_work_v1')->fetchColumn()===$beforeWork,
    'private drafts create neither owner review tasks nor queue rows');
$submitReview=['id'=>$reviewDraft,'expected_revision'=>$card(1,$reviewDraft)['revision'],'operation_id'=>bin2hex(random_bytes(16))];
$callProduction(1,'video_submit',$submitReview);
$initialReview=$queueItem(2,$reviewDraft);$reviewTask=$initialReview['review_work']['task_id'];
$reviewWork=static fn()=>$queueItem(2,$reviewDraft)['review_work'];
$noticeReview=static fn(string $kind)=>(int)vp3_desk_q_v1($pdo,'SELECT COUNT(*) FROM notifications WHERE type=? AND target_url=?',
    ['production_video_review_'.$kind,url('/production-desk.php?production='.$production.'&source='.$reviewDraft)])->fetchColumn();
$signalReview=static fn()=>(int)vp3_desk_q_v1($pdo,'SELECT COUNT(*) FROM vp3_desk_video_review_signals_v1 WHERE delivery_node_id=?',[$reviewDraft])->fetchColumn();
video_export_check($callProduction(1,'video_submit',$submitReview)['replayed']&&$signalReview()===1&&$noticeReview('requested')===1
    &&$reviewTask&&$reviewWork()['priority']===5&&$reviewWork()['can_schedule'],'sharing and retry create exactly one owner task, notification and signal');
video_export_check($initialReview['story']['id']===$reviewStory&&$initialReview['preview_url']===$card(2,$reviewDraft)['source']['preview_url']
    &&$queueItem(1,$reviewDraft)===null&&$queueItem(3,$reviewDraft)===null
    &&in_array($reviewTask,array_column($queue(2,'mine'),'id'),true)&&!in_array($reviewTask,array_column($queue(1,'mine'),'id'),true),
    'the owner inbox and My Production Tasks use the exact shared version; another account cannot read the review queue');
video_export_reject(fn()=>$card(1,$reviewTask),404,'owner review deadlines are private from contributors');
video_export_reject(fn()=>$callProduction(2,'task_status',['id'=>$reviewTask,'expected_revision'=>$card(2,$reviewTask)['revision'],'completed'=>true]),409,
    'generic task completion cannot approve a video');
$reviewSettings=static function(array $extra=[],int $actor=2) use($callProduction,$queueItem,$reviewDraft):array {
    $i=$queueItem(2,$reviewDraft);
    return $callProduction($actor,'video_review_settings',array_replace(['id'=>$reviewDraft,'expected_revision'=>$i['revision'],
        'expected_task_revision'=>$i['review_work']['task_revision'],'priority'=>5,'due_local'=>'','reminder_local'=>'','repeat_days'=>0,'timezone'=>'America/Phoenix'],$extra));
};
video_export_reject(fn()=>$reviewSettings([],1),403,'contributors cannot set the owner review deadline');
video_export_reject(fn()=>$reviewSettings(['priority'=>0]),422,'priority lower bound is enforced');
video_export_reject(fn()=>$reviewSettings(['priority'=>11]),422,'priority upper bound is enforced');
video_export_reject(fn()=>$reviewSettings(['repeat_days'=>1]),422,'recurring reminders require a real reminder time');
$dueReview=$formatLocal(time()+7*86400);$reminderReview=$formatLocal(time()+240);
$reviewSettings(['priority'=>10,'due_local'=>$dueReview,'reminder_local'=>$reminderReview,'repeat_days'=>2]);
$scheduledReview=$reviewWork();
video_export_check($scheduledReview['priority']===10&&$scheduledReview['due_epoch']>time()+6*86400&&$scheduledReview['repeat_days']===2,
    'urgent review, deadline, local reminder and recurrence are saved on the native task');
$remindReview=static fn(int $days,array $extra=[])=>$callProduction(2,'video_review_remind',array_replace(['id'=>$reviewDraft,
    'expected_revision'=>$queueItem(2,$reviewDraft)['revision'],'expected_task_revision'=>$reviewWork()['task_revision'],'timezone'=>'America/Phoenix','days'=>$days],$extra));
video_export_reject(fn()=>$remindReview(0),422,'remind-in rejects zero days');
video_export_reject(fn()=>$remindReview(31),422,'remind-in rejects more than thirty days');
video_export_reject(fn()=>$remindReview(1,['expected_task_revision'=>$scheduledReview['task_revision']-1]),409,'stale task revisions cannot overwrite current schedules');
$remindReview(30);
video_export_check($reviewWork()['reminder_epoch']>=time()+30*86400-60&&$reviewWork()['due_epoch']===$scheduledReview['due_epoch']
    &&$reviewWork()['priority']===10&&$reviewWork()['repeat_days']===2,'thirty-day snooze preserves deadline, urgency and recurrence');
$reviewSettings(['priority'=>10,'due_local'=>$dueReview,'reminder_local'=>$reminderReview,'repeat_days'=>2]);
$reviewAt=$reviewWork()['reminder_epoch'];
video_export_check(vp3_desk_task_reminders_v1($pdo,2,$reviewAt+1,20)===1&&vp3_desk_task_reminders_v1($pdo,2,$reviewAt+1,20)===0
    &&$reviewWork()['reminder_epoch']===$reviewAt+2*86400&&$noticeReview('reminder')===1&&$signalReview()===2,
    'the existing clock delivers one recurring owner review and advances its local schedule');
if ($mysql) {
    $command=['root'=>STONEFELLOW_ROOT];
    video_export_compete($dsn,'--review-deliver',[$command,$command]);
} else vp3_desk_video_review_chat_flush_v1($pdo,2,0,10);
for ($i=0;$i<5;$i++) vp3_desk_video_review_chat_flush_v1($pdo,2,0,10);
$reviewSignals=vp3_desk_q_v1($pdo,'SELECT t.* FROM vp3_desk_video_review_signals_v1 a JOIN vp3_phone_chat_turns_v1 t ON t.assistant_message_id=a.message_id WHERE a.delivery_node_id=? ORDER BY t.assistant_message_id',[$reviewDraft])->fetchAll(PDO::FETCH_ASSOC);
video_export_check(count($reviewSignals)===2&&array_unique(array_map('intval',array_column($reviewSignals,'conversation_id')))===[10]
    &&vp3_desk_video_review_chat_updates_v1($pdo,$other,0,12,false)===[]
    &&vp3_desk_video_review_chat_updates_v1($pdo,$owner,0,8,false)===[],
    'request and reminder each reach only the owning system Agent’s private Chat');
$reviewReceipt=$reviewSignals[0];$hydrated=vp3_desk_video_review_chat_result_v1($pdo,$other,$reviewReceipt);
video_export_check($hydrated['state']==='pending'&&str_contains($hydrated['speech'],'Priority 10/10')
    &&array_column($hydrated['actions'],'type')===['open_url','open_url','production_video_review']
    &&$hydrated['actions'][2]['id']===$reviewDraft&&!str_contains($reviewReceipt['answer'],'Interview team'),
    'live Chat action carries the exact review capability while raw receipts remain content-free');
$claimedReview=vp3_desk_video_review_chat_updates_v1($pdo,$other,0,10,true);
video_export_check(count(array_filter($claimedReview,static fn($x)=>in_array($x['message_id'],array_column($reviewSignals,'assistant_message_id'))))===2
    &&vp3_desk_video_review_chat_updates_v1($pdo,$other,0,10,true)===[],
    'Top of Mind claims each review signal once');
$pdo->exec('UPDATE chat_conversations SET is_shared=1 WHERE id=10');
video_export_check(vp3_desk_video_review_chat_result_v1($pdo,$other,$reviewReceipt)['actions']===[]
    &&vp3_desk_video_review_chat_result_v1($pdo,$other,$reviewReceipt)['state']==='unavailable','a newly shared Chat cannot reveal private review instructions or actions');
$pdo->exec('UPDATE chat_conversations SET is_shared=0 WHERE id=10');
// A second production demonstrates the unified queue, priority sort and isolation.
$otherReview=$callProduction(1,'video_attach',$second+['shared'=>true,'story_id'=>null,'production_id'=>$reviewOther])['id'];
$allReview=$reviewQueue(2)['items'];
video_export_check($allReview[0]['id']===$reviewDraft&&in_array($otherReview,array_column($allReview,'id'),true)
    &&$queueItem(2,$otherReview)['production_id']===$reviewOther,'review queue sorts urgency first across owned productions');
$archReview=$callProduction(2,'node_delete',['id'=>$reviewTask,'expected_revision'=>$reviewWork()['task_revision']]);
video_export_check($reviewWork()['task_archived']&&!$reviewWork()['can_schedule']&&$reviewWork()['reminder_epoch']===0
    &&$reviewWork()['repeat_days']===0&&!in_array($reviewTask,array_column($queue(2,'mine'),'id'),true),
    'archiving the native task cancels its schedule without withdrawing the video');
$callProduction(2,'node_restore',['id'=>$reviewTask,'expected_revision'=>$archReview['revision']]);
video_export_check($reviewWork()['can_schedule']&&!$reviewWork()['task_archived'],'restoring review work never silently revives old reminders');
$revResult=$callProduction(2,'video_review',$review($card(2,$reviewDraft),'request_revisions','Use the alternate ending.'));
video_export_check($revResult['review_task_id']===$reviewTask&&$revResult['revision_task_id']
    &&$queueItem(2,$reviewDraft)===null&&$queueItem(2,$reviewDraft,'revisions')['review_work']['completed']
    &&!$card(1,$revResult['revision_task_id'])['source']['task']['completed']&&!$queueItem(2,$otherReview)['review_work']['completed'],
    'request revisions completes only the exact owner review and opens contributor follow-through');
video_export_check(!in_array('production_video_review',array_column(vp3_desk_video_review_chat_result_v1($pdo,$other,$reviewReceipt)['actions'],'type'),true),
    'a decided review no longer exposes stale one-click controls');
$releaseFields=static fn(string $id,array $extra=[])=>array_replace(['id'=>$id,'expected_revision'=>$card(2,$id)['revision'],
    'preview'=>true,'version'=>true,'destination'=>true,'destination_note'=>'Client handoff folder'],$extra);
video_export_reject(fn()=>$callProduction(2,'video_release_checklist',$releaseFields($reviewDraft)),409,
    'a nonapproved cut cannot be marked ready for delivery');
$reviewReplacement=$callProduction(1,'video_attach',$second+['shared'=>true,'story_id'=>$reviewStory])['id'];
video_export_check($queueItem(2,$reviewReplacement)&&$queueItem(2,$reviewDraft,'revisions')===null,
    'a shared replacement leaves the old revision queue and enters exact review');
$approvalReview=$callProduction(2,'video_review',$review($card(2,$reviewReplacement),'approve'));
video_export_check($approvalReview['review_task_id']&&$card(1,$revResult['revision_task_id'])['source']['task']['completed']
    &&$queueItem(2,$reviewReplacement,'ready')['review_work']['completed']
    &&!$queueItem(2,$reviewReplacement,'ready')['review_work']['checklist']['ready'],
    'approval closes both exact reviewer work and linked contributor follow-through; delivery starts unchecked');
video_export_reject(fn()=>$callProduction(1,'video_release_checklist',$releaseFields($reviewReplacement)),403,'contributors cannot change owner delivery checklist');
video_export_reject(fn()=>$callProduction(2,'video_release_checklist',$releaseFields($reviewReplacement,['destination_note'=>''])),422,'confirming a destination requires a recorded destination');
$partialCheck=$callProduction(2,'video_release_checklist',$releaseFields($reviewReplacement,['version'=>false]));
video_export_check(!$partialCheck['ready']&&!$queueItem(2,$reviewReplacement,'ready')['review_work']['checklist']['ready'],'incomplete delivery checklist cannot claim readiness');
$checkInput=$releaseFields($reviewReplacement)+['operation_id'=>bin2hex(random_bytes(16))];
$readyReview=$callProduction(2,'video_release_checklist',$checkInput);
video_export_check($readyReview['ready']&&$callProduction(2,'video_release_checklist',$checkInput)['replayed']
    &&$queueItem(2,$reviewReplacement,'ready')['review_work']['checklist']['destination_note']==='Client handoff folder',
    'delivery readiness is explicit, version-specific, persisted and replay-safe');
$approvedDelivery=vp3_desk_video_row_v1($pdo,$reviewReplacement);
$receiptPlan=vp3_desk_q_v1($pdo,'SELECT plan_json FROM vp3_video_exports_v1 WHERE id=?',[$approvedDelivery['export_id']])->fetchColumn();
$setPlan=static fn($data)=>vp3_desk_q_v1($pdo,'UPDATE vp3_video_exports_v1 SET plan_json=? WHERE id=?',[$data,$approvedDelivery['export_id']]);
$setPlan('{}');
$heldChecklist=$queueItem(2,$reviewReplacement,'ready')['review_work']['checklist'];
video_export_check(!$heldChecklist['ready']&&!$heldChecklist['can_edit']&&$heldChecklist['input_warning']!=='',
    'an unverifiable export withdraws readiness without erasing its historical approval');
video_export_reject(fn()=>$callProduction(2,'video_release_checklist',$checkInput),409,'a replay cannot restore stale delivery clearance');
video_export_reject(fn()=>$callProduction(2,'video_release_checklist',$releaseFields($reviewReplacement)),409,'a new checklist cannot override missing proof');
video_export_reject(fn()=>$callProduction(2,'video_record_delivery',['id'=>$reviewReplacement,'expected_revision'=>$card(2,$reviewReplacement)['revision'],
    'destination'=>'Client portal','receipt_url'=>'','delivered_epoch'=>time()-60,'confirmed'=>true]),409,'a delivery cannot be added for an unverifiable export');
$setPlan($receiptPlan);
video_export_check($queueItem(2,$reviewReplacement,'ready')['review_work']['checklist']['ready'],'restoring the exact export restores the saved checklist');
require __DIR__.'/production-delivery-receipt-cases-v1.php';
$otherWork=$queueItem(2,$otherReview)['review_work'];
// A second pending cut in the original production exercises withdrawal and final membership loss.
$reviewRevoke=$callProduction(1,'video_attach',$second+['shared'=>true,'story_id'=>$revocationStory])['id'];
$revokeView=$queueItem(2,$reviewRevoke);
$callProduction(2,'video_review_remind',['id'=>$reviewRevoke,'expected_revision'=>$revokeView['revision'],'expected_task_revision'=>$revokeView['review_work']['task_revision'],'days'=>1,'timezone'=>'America/Phoenix']);
vp3_desk_video_review_chat_flush_v1($pdo,2,0,10);
$reviewRevokeReceipt=vp3_desk_q_v1($pdo,'SELECT t.* FROM vp3_desk_video_review_signals_v1 a JOIN vp3_phone_chat_turns_v1 t ON t.assistant_message_id=a.message_id WHERE a.delivery_node_id=?',[$reviewRevoke])->fetch(PDO::FETCH_ASSOC);
$reviewRevokeTask=$revokeView['review_work']['task_id'];
// Model saves made before this upgrade: the read path never creates tasks.
// Existing pending deliveries are still reviewable and get a task only on an explicit save.
$legacyStory=bin2hex(random_bytes(16));
$callProduction(2,'story_create',['id'=>$legacyStory,'title'=>'Earlier shared cut','note'=>'','shared'=>true,'folder_id'=>null,'production_id'=>$reviewOther]);
$legacyCut=$callProduction(1,'video_attach',$first+['shared'=>false,'story_id'=>$legacyStory,'production_id'=>$reviewOther])['id'];
vp3_desk_q_v1($pdo,'UPDATE vp3_desk_nodes_v1 SET shared=1 WHERE id=?',[$legacyCut]);
$legacyItem=$queueItem(2,$legacyCut);
video_export_check($legacyItem&&$legacyItem['review_work']['task_id']===null&&$legacyItem['review_work']['can_schedule']
    &&!vp3_desk_video_review_work_row_v1($pdo,$legacyCut),'pre-upgrade shared cuts appear without backfilling tasks on reads');
$legacySave=['production_id'=>$reviewOther,'id'=>$legacyCut,'expected_revision'=>$legacyItem['revision'],'expected_task_revision'=>0,
    'priority'=>7,'due_local'=>'','reminder_local'=>'','repeat_days'=>0,'timezone'=>'America/Phoenix','operation_id'=>bin2hex(random_bytes(16))];
$legacyMade=$callProduction(2,'video_review_settings',$legacySave);
video_export_check($legacyMade['task_id']&&$callProduction(2,'video_review_settings',$legacySave)['replayed']
    &&$queueItem(2,$legacyCut)['review_work']['priority']===7,'saving legacy review settings explicitly creates its one native task');

$legacyNode=$callProduction(1,'node_read',['production_id'=>$reviewOther,'id'=>$legacyCut])['node'];
$callProduction(1,'node_edit',['production_id'=>$reviewOther,'id'=>$legacyCut,'expected_revision'=>$legacyNode['revision'],
    'title'=>$legacyNode['title'],'note'=>$legacyNode['note'],'shared'=>false]);
video_export_reject(fn()=>$callProduction(2,'video_review_settings',$legacySave),404,'a lost settings response never revives a withdrawn source');
// Tied deadlines and priorities exercise keyset pagination in both native databases.
for ($i=0;$i<27;$i++) {
    $storyId=bin2hex(random_bytes(16));
    $callProduction(2,'story_create',['production_id'=>$reviewOther,'id'=>$storyId,'title'=>'Saved review '.$i,'note'=>'','shared'=>true,'folder_id'=>null]);
    $id=$callProduction(1,'video_attach',$first+['production_id'=>$reviewOther,'story_id'=>$storyId,'shared'=>false])['id'];
    vp3_desk_q_v1($pdo,'UPDATE vp3_desk_nodes_v1 SET shared=1 WHERE id=?',[$id]);
}
$page1=$reviewQueue(2);$page2=$reviewQueue(2,'pending',$page1['next']);
$allIds=array_merge(array_column($page1['items'],'id'),array_column($page2['items'],'id'));
video_export_check(count($page1['items'])===25&&$page1['next']!==''&&count($allIds)===count(array_unique($allIds))&&count($allIds)>=29
    &&$page2['next']===''&&$reviewQueue(3)['items']===[],'cross-production pagination is bounded, stable on ties and confined to the owner');
video_export_reject(fn()=>$reviewQueue(2,'pending','not-a-cursor'),422,'invalid review pagination cursors are rejected');
$reviewInboxChecks=$video_export_cases-$reviewInboxStart;
