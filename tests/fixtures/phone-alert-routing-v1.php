<?php
declare(strict_types=1);
$makeRecent=static function(int $at)use($pdo):string{
    $draft=pas_draft();$data=$draft['payload'];$data['composer']['saved_at']=$at;
    $pdo->prepare('UPDATE agent_connection_email_drafts_v1 SET message_enc=? WHERE id=?')->execute([ai_encrypt_secret(json_encode($data)),$draft['id']]);
    return $draft['id'];
};
$draftIds=[];for($i=0;$i<5;$i++)$draftIds[]=$makeRecent($clock+25);
$sweep=vp3_phone_agent_workspace_sweep_v1($pdo,$clock+26,1);
if($sweep['unavailable'])vp3_phone_agent_workspace_worker_enrollment_v1($pdo,vp3_phone_agent_workspace_enrollment_v1($pdo,1,$deviceId),$clock+26);
$group=$pdo->query("SELECT * FROM vp3_phone_push_outbox_v1 WHERE source_type='draft_bundle'")->fetch(PDO::FETCH_ASSOC);
pas_check($group && (int)$pdo->query("SELECT COUNT(*) FROM vp3_phone_push_outbox_v1 WHERE last_code='draft_grouped'")->fetchColumn()===5,'five new drafts in a sweep share one provider alert');
$source=vp3_phone_push_delivery_event_source_v1($group);
$run=vp3_phone_push_delivery_run_v1($pdo,12,'vp3_phone_push_source_current_v1',static fn()=>['state'=>'accepted','code'=>'provider_accepted','http_status'=>201,'retry_after'=>0,'dispatched'=>true],$clock+27,null,static fn()=>$clock+27);
pas_check($run['attempted']===2,'one original alert and one five-draft group reached fixture transport');
$_SESSION=$session;
$resolved=vp3_phone_push_delivery_holder_v1($pdo,$device,'push_resolve',['device_id'=>$deviceId,'event_ref'=>$group['event_ref']],$clock+28);
$scope=vp3_phone_agent_workspace_scope_v1($pdo,$owner,$token,$deviceId,false,$clock+28);
$ids=[];foreach($resolved['target']['item_refs'] as $ref)$ids[]=vp3_phone_agent_workspace_item_v1($pdo,$scope,$ref)['source']['target']['draft_id'];
sort($ids);sort($draftIds);
pas_check($ids===$draftIds,'group tap resolves only those five exact drafts');
pas_check(vp3_phone_push_source_target_v1($pdo,$device,array_replace($source,['grant_id'=>str_repeat('0',32)]),$clock+28,true)===null,'group cannot survive a changed enrollment grant');
$route=static function($category,$route,$prior,$now)use($pdo,$device,$deviceId){
    return vp3_phone_transaction_v1($pdo,static fn()=>vp3_phone_alert_route_save_v1($pdo,$device,['device_id'=>$deviceId,'category'=>$category,'route'=>$route,'expected_route'=>$prior],$now));
};
$route('draft','brief','now',$clock+29);
$briefId=$makeRecent($clock+30);
vp3_phone_agent_workspace_sweep_v1($pdo,$clock+31,1);
$liveUser=vp3_phone_agent_workspace_user_v1($pdo,1);
pas_check(vp3_phone_alert_brief_v1($pdo,$liveUser,7,11,$clock+32)===['Email drafts'=>1],'daily briefing includes only new private drafts since routing changed');
pas_check(!vp3_phone_alert_brief_v1($pdo,$liveUser,7,12,$clock+32),'another private conversation receives no draft digest');
$route('draft','chat','brief',$clock+33);
pas_check(!vp3_phone_alert_brief_v1($pdo,$liveUser,7,11,$clock+34),'chat-only removes drafts from the phone digest');
pas_check((int)$pdo->query("SELECT COUNT(*) FROM vp3_phone_push_outbox_v1 WHERE state='queued'")->fetchColumn()===0,'digest and chat-only routes do not create new pushes');
echo "PHONE_ALERT_ROUTING_GROUPS=PASS\n";
