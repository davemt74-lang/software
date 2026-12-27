<?php
declare(strict_types=1);

// Extend a disposable owner, real native Mission reader, accepted OB1
// journal entries, outbox, private Chat writer and policy checks.
if(PHP_SAPI!=='cli')exit(64);
require __DIR__.'/ob1-engagement-regression-v1.php';
$start=$checks;
$add=static function(int $i)use($db,$config):void{
    $run=100+$i;
    $id=sprintf('mission-%04d',$i);
    $db->prepare("INSERT INTO agent_workflow_runs VALUES(?,1,NULL,'cloud_mission',?,'cloud','approval_pending','PRIVATE','pending','cloud_mission',?,1)")
        ->execute([$run,$id,$id]);
    $db->prepare("INSERT INTO agent_workflow_actions VALUES(?,?,1,1,'test-task','cloud','approval_pending',0,1)")
        ->execute([$run+500,$run]);
    $db->prepare("INSERT INTO agent_cloud_missions_v1 VALUES (?,1,0,?,1,?,?)")
        ->execute([$id,$run,json_encode($config,JSON_THROW_ON_ERROR),gmdate('Y-m-d H:i:s',time()+$i)]);
};
$source=static fn(int $offset)=>vp3_delivery_page_v5($db,$user,$policy,'mission',$offset,$stamp)[1];
$setPages=static function(array $offsets)use($db,$record,$source):void{
    $record['progress']['coverage']='limited';
    $record['progress']['source_pages']=array_map(static fn($at)=>['offset'=>$at,'keys'=>array_keys($source($at))],$offsets);
    $db->prepare('UPDATE agent_memory_items SET metadata_json=? WHERE id=2')->execute([json_encode($record,JSON_THROW_ON_ERROR)]);
};
$accept=static function(array $native,int $run)use($db,$user,$policy,$scope,$epoch,$now):array{
    $key=array_key_first($native);
    $id=vp3_role_record_v3($db,$scope,'mission','report',$key,$epoch,$key,'verified',1,$now,$now,$now+3600);
    vp3_role_accept_v3($db,$scope,[$id],'ob1',$now,$run);
    vp3_owner_reviewed_v6($db,$user,$policy,[$key=>$id],$native,$run,$now);
    $q=$db->prepare('SELECT * FROM vp3_specialist_events_v1 WHERE source_key=?');
    $q->execute([$id]);return $q->fetch(PDO::FETCH_ASSOC);
};
$release=static function()use($db):void{
    $db->exec("UPDATE chat_messages SET created_at=datetime('now','-6 minutes');
        UPDATE vp3_specialist_events_v1 SET next_epoch=0 WHERE state='pending'");
};
$add(1);
$setPages([0]);
$native=$source(0);
$first=$accept($native,1001);
$decision=vp3_owner_event_id_v6($first);
check($first['state']==='pending','Receipt can wait before rotation');
$db->prepare("UPDATE vp3_owner_decisions_v6 SET snooze_until=? WHERE decision_id=?")->execute([time()+600,$decision]);
check(!$drain()['posted'],'Owner deferral still applies');
for($i=2;$i<=19;++$i)$add($i);
$setPages([0,4]);
check(!isset($source(0)[array_key_first($native)])&&!isset($source(4)[array_key_first($native)]),'Original Mission moved off both retained pages');
$db->exec('UPDATE vp3_owner_decisions_v6 SET snooze_until=0');
$release();
$pass=$drain();
check(!array_sum($pass)&&($summary()['reasons']['awaiting_evidence']??0)===1,'Three-page budget defers instead of retiring the question');
$cursor=$db->query("SELECT * FROM vp3_role_journal_v3 WHERE kind='report_seek' AND item_count=12")->fetch(PDO::FETCH_ASSOC);
check($cursor&&$cursor['expiry_epoch']===$now+3600&&!str_contains(json_encode($cursor),'mission-'),'Bounded digest-only cursor preserves original expiry');
$release();
$db->beginTransaction();
$db->exec("UPDATE agent_cloud_missions_v1 SET revision=2 WHERE mission_id='mission-0001'");
check(vp3_engagement_delivery_v1($db,$first,$user,time())===['source_changed',0],'Revision change on displaced page still cancels');
$db->rollBack();
check($drain()['posted']===1,'Unchanged evidence located outside both retained pages');
check($drain()['posted']===0&&$summary()['posted']===1,'Replay leaves one exact receipt');
$post=$db->query('SELECT * FROM chat_messages ORDER BY id DESC LIMIT 1')->fetch(PDO::FETCH_ASSOC);
$context=json_decode($post['context_json'],true,16,JSON_THROW_ON_ERROR);
check(vp3_specialist_event_history_v1($db,$user,0,17,$post,$context)===$post['message'],'Exact revalidation also works for authorized reply context');
check(vp3_main_push_caption_v1($db,$user,['agent_id'=>0,'conversation_id'=>17],$post,time(),false)===null,'Private review finding still excluded from push');
$release();
$current=$source(0);
$batch=[];
foreach(array_slice($current,0,3,true) as $key=>$item){
    $event=$accept([$key=>$item],1100+count($batch));
    $batch[]=vp3_owner_event_id_v6($event);
}
$db->prepare('UPDATE vp3_owner_decisions_v6 SET snooze_until=? WHERE decision_id IN (?,?)')
    ->execute([time()+600,$batch[0],$batch[1]]);
$single=vp3_specialist_events_drain_v1($db,1,true);
check($single['posted']===1&&vp3_owner_lookup_v6($db,$scope,$batch[2])['message_id']>0,'Held questions cannot consume the sole posting slot');
check($db->query("SELECT COUNT(*) FROM vp3_specialist_events_v1 WHERE state='pending' AND attempts=0 AND next_epoch>0")->fetchColumn()===2,
    'Both owner holds stay pending without consuming a retry');
check(!array_sum(vp3_specialist_events_drain_v1($db,1,true)),'No double delivery');
$db->exec('UPDATE agent_cloud_missions_v1 SET revision=revision+1');
check(vp3_specialist_event_history_v1($db,$user,0,17,$post,$context)==='Specialist update is no longer available.',
    'Changed evidence cannot support model history');
check((bool)$db->query('SELECT COUNT(*) FROM agent_activity_state')->fetchColumn()===$open,'Worker did not create a browser heartbeat');
// The server's own deadline table supplies urgency. No provider wording
// can promote a finding. This transaction exercises selection only.
$db->beginTransaction();
$deadlineIds=[];
foreach([1800,90,600] as $age){
    $source=hash('sha256','deadline:'.$age);
    vp3_specialist_event_record_v1($db,1,'production','report_decision',$source,$source,
        ['agent'=>0,'chat'=>17,'revision'=>$scope[3]]);
    $deadlineIds[$age]=(int)$db->lastInsertId();
    $id=vp3_owner_key_v6($scope,'production','report',$source);
    $db->prepare("INSERT INTO vp3_report_attention_v8 VALUES (?,'pending','capture_deadline',?,?,0,?,0)")
        ->execute([$id,time(),time(),time()+$age]);
}
check(array_map('intval',vp3_specialist_event_order_v9($db,true,time()))===
    [$deadlineIds[90],$deadlineIds[600],$deadlineIds[1800]],'Nearest verified deadline outranks insert order');
$db->rollBack();
$db->beginTransaction();
$regular=[];
foreach([1,1,2] as $index=>$owner){
    $source=hash('sha256','owner:'.$index);
    vp3_specialist_event_record_v1($db,$owner,'mission','review_finding',$source,$source,
        ['agent'=>0,'chat'=>17,'revision'=>$scope[3]]);
    $regular[]=(int)$db->lastInsertId();
}
check(array_map('intval',vp3_specialist_event_order_v9($db,true,time()))===
    [$regular[0],$regular[2],$regular[1]],'Each owner receives a turn before the first owner repeats');
$db->rollBack();
echo 'FINDING_PROOF_V9=PASS '.($open?'open':'closed').' checks='.($checks-$start)."\n";
