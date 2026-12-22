<?php
declare(strict_types=1);

// The caller has a delivered Gmail Ask in an opted-in private Chat and a matching receipt.
vp3_specialist_events_install_v1($pdo);
$eventBinding=['agent'=>$agentId,'chat'=>$warmChat,'revision'=>$warmBinding['revision']];
foreach([1,2] as $_)vp3_specialist_event_record_v1($pdo,1,'gmail','test','test','fixture-duplicate',$eventBinding);
$firstDrain=vp3_specialist_events_drain_v1($pdo,10);
$secondDrain=vp3_specialist_events_drain_v1($pdo,10);
$testReceipt=$pdo->query("SELECT * FROM vp3_specialist_events_v1 WHERE kind='test'")->fetch(PDO::FETCH_ASSOC);
canvas_pipeline_check($firstDrain['posted']===1&&$secondDrain['posted']===0&&$testReceipt['attempts']==1
    &&(int)$testReceipt['chat_id']===$warmChat&&$testReceipt['message_id']>0,
    'a specialist test survives closed Chat and only one queue record, claim and exact Chat post are produced on retry');
vp3_specialist_event_record_v1($pdo,1,'gmail','test','test','fixture-duplicate',array_reverse($eventBinding,true));
$beforeCount=(int)$pdo->query('SELECT COUNT(*) FROM chat_messages')->fetchColumn();
$pdo->exec("UPDATE vp3_specialist_events_v1 SET state='pending',message_id=0 WHERE id=".(int)$testReceipt['id']);
$recovered=vp3_specialist_events_drain_v1($pdo,10);
canvas_pipeline_check($recovered['recovered']===1&&(int)$pdo->query('SELECT COUNT(*) FROM chat_messages')->fetchColumn()===$beforeCount
    &&(int)$pdo->query("SELECT message_id FROM vp3_specialist_events_v1 WHERE kind='test'")->fetchColumn()===(int)$testReceipt['message_id'],
    'reordered duplicate and worker restart recover one original interruption from the native receipt');
$pdo->prepare('DELETE FROM chat_messages WHERE id=?')->execute([$testReceipt['message_id']]);
$obsolete=$eventBinding;$obsolete['revision']=str_repeat('f',32);
vp3_specialist_event_record_v1($pdo,1,'gmail','test','test','fixture-revoked',$obsolete);
canvas_pipeline_check(vp3_specialist_events_drain_v1($pdo,10)['superseded']===1,'worker suppresses a queued test when the destination policy was superseded');
$trace=$reported[0]['timeline'];
canvas_pipeline_check(isset($trace['Received by Gmail'],$trace['Observed by inbox review'],$trace['Analysis saved'],$trace['Last scan of this version'],$trace['Posted in Chat']),
    'Gmail trace connects source receipt, observation, analysis, routing and exact delivery');
canvas_pipeline_check($reported[0]['proposed_action']==='ask'&&$reported[0]['trigger']==='needs_attention',
    'rule preview uses the real trigger and current proposed action without changing routing');
$end=time()-1;$finding=$reported[0];
$pdo->prepare('INSERT INTO vp3_finding_deferrals_v1(owner_id,agent_id,chat_id,policy_revision,source_hash,revision,until_epoch) VALUES(?,?,?,?,?,?,?)')
    ->execute([1,$agentId,$warmChat,$warmBinding['revision'],$finding['source_hash'],$finding['revision'],0]);
canvas_pipeline_check(isset(vp3_finding_holds_v1($pdo,$owner,$warmBinding)[$finding['source_hash']])
    &&vp3_finding_holds_v1($pdo,$owner,array_replace($warmBinding,['conversation_id'=>$warmChat+1]))===[],
    'deferral is bound to the owner, Agent, Chat, policy and source version');
$pdo->prepare('UPDATE vp3_finding_deferrals_v1 SET until_epoch=?')->execute([$end]);
vp3_specialist_event_record_v1($pdo,1,'gmail','finding_due',$finding['token'].'/'.$end,'fixture-due',$eventBinding,0,$end);
$due=vp3_specialist_events_drain_v1($pdo,10);
canvas_pipeline_check($due['posted']===1&&vp3_finding_holds_v1($pdo,$owner,$warmBinding)===[],'an elapsed deferral resurfaces its live finding exactly once');
$pdo->exec("DELETE FROM chat_messages WHERE id IN (SELECT message_id FROM vp3_specialist_events_v1 WHERE kind='finding_due')");
$pdo->exec('DELETE FROM vp3_finding_deferrals_v1');
$items=['gmail:root'=>['ref'=>'gmail:root','specialist'=>'gmail','title'=>'Rehearsal venue','summary'=>'Rehearsal venue booking','question'=>'Confirm the rehearsal venue?','next_step'=>''],
    'office:task:1'=>['ref'=>'office:task:1','specialist'=>'tasks','title'=>'Rehearsal venue','summary'=>'Confirm rehearsal venue','revision'=>str_repeat('a',64),'question'=>'Confirm the rehearsal venue?','next_step'=>''],
    'office:task:2'=>['ref'=>'office:task:2','specialist'=>'tasks','title'=>'Invoice tax','summary'=>'Review tax rate','revision'=>str_repeat('b',64),'question'=>'Confirm the rehearsal venue?','next_step'=>'']];
$routes=[];foreach($items as $ref=>$item)$routes[$ref]=['specialist'=>$item['specialist'],'action'=>'ask','trigger'=>'needs_attention'];
canvas_pipeline_check(array_keys(vp3_coordination_shared_decisions_v1($items,$routes)['gmail:root'])===['office:task:1'],
    'one shared owner decision requires both the matching question and corroborating specialist evidence');
