<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli')exit(1);
// Reuse the native Mission and delivered Chat receipt from the engagement suite.
require __DIR__.'/ob1-engagement-regression-v1.php';
require_once __DIR__.'/../includes/agent-owner-experience-v6.php';
require_once __DIR__.'/../includes/agent-initiative-engagement-memory-v1.php';
$start=$checks;
$decision=fn(int $run)=>$db->query("SELECT * FROM vp3_owner_decisions_v6 WHERE run_id=$run")->fetch(PDO::FETCH_ASSOC);
$act=function(int $run,string $action)use($db,$decision,$user,$policy):int{
    $row=$decision($run);
    return vp3_owner_change_v6($db,$user,['version'=>(int)$row['version_no'],'decision_id'=>$row['decision_id'],'action'=>$action]+$policy);
};
$question=(int)$saved['id'];
$db->exec("UPDATE agent_cloud_missions_v1 SET revision=revision-1");
$record['progress']['source_pages'][0]['keys']=[$key];
$db->prepare("UPDATE agent_memory_items SET metadata_json=? WHERE id=2")->execute([json_encode($record)]);
$db->prepare('UPDATE chat_messages SET context_json=?,created_at=CURRENT_TIMESTAMP WHERE id=?')->execute([$saved['context_json'],$question]);
$principal=vp3_initiative_principal_v1($db,$user,0);
$save=function(string $text)use($db):int{
    $db->prepare("INSERT INTO chat_messages(conversation_id,user_id,role,message,created_at) VALUES(17,1,'user',?,CURRENT_TIMESTAMP)")->execute([$text]);
    return (int)$db->lastInsertId();
};
$answer=fn(int $id,string $query)=>vp3_initiative_followthrough_reply_v1($db,$user,$principal,17,$id,null,$query,null,null,true);
$memory=fn(?array $refs=null)=>vp3_initiative_engagement_memory_v1($db,$user,$policy,$refs)['items'];
$ctxAt=fn(int $id)=>json_decode((string)$db->query("SELECT context_json FROM chat_messages WHERE id=$id")->fetchColumn(),true);
$said="Regarding question #$question — Narrow the Mission scope first.";
$id=$save('yes');
check(!empty($answer($id,'yes')['clarification_required'])&&!isset($ctxAt($question)['finding_answer_v2'])&&!$memory(),'Bare consent is never inferred');
$db->exec("DELETE FROM chat_messages WHERE id=$id");
foreach(["Regarding question #$question — Yes","Regarding question #$question — My answer is go ahead"] as $affirm){
    $id=$save($affirm);
    check(!empty($answer($id,$affirm)['clarification_required'])&&!$memory(),'Ambiguous assent must not be remembered as a decision');
    $db->exec("DELETE FROM chat_messages WHERE id=$id");
}
$direct='My answer is to limit the assignments.';
$id=$save($direct);
check(!empty($answer($id,$direct)['handled'])&&($memory()[0]['owner_reply']??null)===$direct,'Adjacent directed response');
$id=$save($said);
try{
    vp3_initiative_followthrough_reply_v1($db,$user,['viewer_user_id'=>2]+$principal,17,$id,null,$said);
    throw new RuntimeException('Other viewer selected this owner turn');
}catch(RuntimeException $e){check($e->getCode()===403&&!isset($ctxAt($id)['finding_reply_v2']),'Wrong viewer cannot link the turn');}
$out=$answer($id,$said);
check(!empty($out['advisory_context']['no_action'])&&!isset($out['initiative_followthrough'])&&$decision(82)['response']==='suggested','No action or acceptance from a reply');
check(($ctxAt($question)['finding_answer_v2']['message_id']??0)===$id&&($ctxAt($id)['finding_reply_v2']['question_id']??0)===$question
    &&!str_contains(json_encode($ctxAt($question)),'Narrow'),'Two-way linkage without duplicating owner text');
check($answer($id,$said)===$out&&count($memory())===1,'Retry is idempotent');
check(($memory([$ref=>true])[0]['owner_reply']??null)==='Narrow the Mission scope first.'&&!$memory(['unrelated'=>true]),'Memory only for matching evidence');
$guarded=[
    'Updated answer'=>"UPDATE chat_messages SET message='fabrication' WHERE id=$id",
    'Removed reverse link'=>"UPDATE chat_messages SET context_json='{}' WHERE id=$id",
    'Different author'=>"UPDATE chat_messages SET user_id=2 WHERE id=$id",
    'Different destination'=>"UPDATE chat_conversations SET is_shared=1",
    'Revoked policy'=>"UPDATE agent_memory_items SET is_active=0 WHERE id=1",
    'Stale native data'=>"UPDATE agent_cloud_missions_v1 SET revision=revision+1",
    'Changed agent'=>"UPDATE chat_conversations SET user_agent_id=4",
    'Changed role authority'=>"UPDATE vp3_owner_decisions_v6 SET authority='retired' WHERE run_id=82",
    'Changed assistant text'=>"UPDATE chat_messages SET message='substituted' WHERE id=$question",
    'Detached event'=>"UPDATE vp3_specialist_events_v1 SET message_id=0 WHERE message_id=$question",
    'Unverified review'=>"UPDATE vp3_role_journal_v3 SET status='withdrawn' WHERE run_id=82",
];
foreach($guarded as $label=>$sql){
    $db->beginTransaction();$db->exec($sql);
    check(!$memory(),$label.' must not reach owner memory');
    $db->rollBack();
}
$id=$save($said);$db->exec("UPDATE agent_cloud_missions_v1 SET revision=revision+1");
try{$answer($id,$said);throw new RuntimeException('Stale response linked');}
catch(RuntimeException $e){check($e->getCode()===409&&!isset($ctxAt($id)['finding_reply_v2']),'Reject changed source before linking');}
echo 'Verified '.($checks-$start)." finding response checks.\n";
$start=$checks;
// Decisions 82 and 83 share one exact private subject, decision 81 does not.
$preference=fn(int $run=83)=>vp3_owner_preference_v6($db,$scope,$decision($run),time());
$act(82,'decline');
check($preference()==='prior_decline','New revision inherits decline');
check($preference(81)==='','Different topic is independent');
$act(83,'seen');check($preference()==='prior_decline','Mark seen preserves inherited decline');
$act(83,'seen');check($preference()==='prior_decline','Repeated seen cannot clear it');
$db->prepare('UPDATE vp3_owner_decisions_v6 SET topic=? WHERE run_id=81')->execute([$decision(82)['topic']]);
check($preference(81)==='prior_decline','Seen-only sibling cannot mask decline');
$db->beginTransaction();$db->exec("UPDATE vp3_owner_decisions_v6 SET authority='retired' WHERE run_id=82");
check($preference()==='','Different grant excluded');$db->rollBack();
$db->beginTransaction();$db->exec("UPDATE vp3_owner_decisions_v6 SET expiry_epoch=0 WHERE run_id=82");
check($preference()==='','Expired choices excluded');$db->rollBack();
$db->beginTransaction();$db->exec("UPDATE vp3_owner_decisions_v6 SET policy_revision='prior' WHERE run_id=82");
check($preference()==='','Different policy excluded');$db->rollBack();
$act(82,'restore');$act(82,'unhelpful');
check($preference()==='prior_decline','Inherited unhelpful outcome also respected');
$act(83,'restore');check($preference()==='','Explicit restore overrides inherited preference');
$db->prepare("UPDATE vp3_owner_feedback_v6 SET observed_epoch=? WHERE decision_id=? AND action_name<>'seen'")->execute([time()-60,$decision(82)['decision_id']]);
$act(82,'seen');check($preference(81)==='','Re-reading the older negative choice cannot eclipse a more recent reset');
$act(83,'seen');check($preference()==='','Seen preserves explicit restore');
$act(83,'forget');$act(83,'seen');check($preference()==='','Forget does not reconstruct deleted feedback');
echo 'Verified '.($checks-$start)." inherited preference checks.\n";
$start=$checks;
// Re-open the same synthetic event before each independent worker scenario.
$act(82,'restore');
$cid=$decision(83)['decision_id'];
$eventId=(int)$db->query("SELECT id FROM vp3_specialist_events_v1 WHERE source_key='$next'")->fetchColumn();
$case=function(string $choice,string $outcome='unknown',int $snooze=0)use($db,$cid,$eventId,$drain):array{
    $db->prepare("UPDATE vp3_owner_decisions_v6 SET response=?,outcome=?,snooze_until=? WHERE decision_id=?")->execute([$choice,$outcome,$snooze,$cid]);
    $db->prepare("UPDATE vp3_report_attention_v8 SET disposition='pending',eligible_epoch=?,basis='review_finding' WHERE decision_id=?")->execute([time()-1,$cid]);
    $db->exec("UPDATE vp3_specialist_events_v1 SET state='pending',next_epoch=0 WHERE id=$eventId");
    $stats=$drain();
    $status=$db->query("SELECT state,message_id,attempts,next_epoch FROM vp3_specialist_events_v1 WHERE id=$eventId")->fetch(PDO::FETCH_ASSOC);
    $attention=$db->query("SELECT disposition,basis,due_epoch FROM vp3_report_attention_v8 WHERE decision_id='$cid'")->fetch(PDO::FETCH_ASSOC);
    return $status+$attention+['stats'=>$stats];
};
$n=$db->query("SELECT COUNT(*) FROM chat_messages")->fetchColumn();
foreach(['declined','dismissed','accepted','corrected','performed','unhelpful'] as $reason){
    $result=$reason==='unhelpful'?$case('suggested','unhelpful'):$case($reason);
    check($result['state']==='superseded'&&$result['disposition']==='superseded'&&$result['basis']===$reason
        &&!$result['message_id']&&!$result['next_epoch']&&!$result['due_epoch']&&!$result['stats']['retry'],'Close settled choice '.$reason);
}
$drain();
check((int)$db->query("SELECT attempts FROM vp3_specialist_events_v1 WHERE id=$eventId")->fetchColumn()===(int)$result['attempts'],'Settled choices are not retried');
check($db->query("SELECT COUNT(*) FROM chat_messages")->fetchColumn()===$n,'No post from settled choices');
$result=$case('deferred','unknown',time()+300);
check($result['state']==='pending'&&$result['basis']==='deferred'&&$result['next_epoch']>time(),'Snooze is reversible');
$result=$case('suggested');
check($result['state']==='pending'&&$result['basis']==='question_spacing'&&$result['next_epoch']>time(),'Temporary spacing is reversible');
echo 'Verified '.($checks-$start)." settled question checks.\n";
