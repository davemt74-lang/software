<?php
declare(strict_types=1);
require_once dirname(__DIR__,2).'/includes/phone-push-cloud-v1.php';
require_once dirname(__DIR__,2).'/includes/main-feed-alert-health-v3.php';
require_once dirname(__DIR__,2).'/includes/phone-agent-device-grants-v1.php';
// The first private Chat predates the owner's only named agent.
$pdo->exec("ALTER TABLE user_agents ADD COLUMN is_default INT DEFAULT 0, ADD COLUMN agent_role VARCHAR(30) DEFAULT 'personal';
    UPDATE user_agents SET is_active=0 WHERE id=8;
    UPDATE user_agents SET display_name='Longfellow', is_default=1 WHERE id=7;
    UPDATE agent_main_feeds_v1 SET conversation_id=14 WHERE owner_user_id=1");
$feed=vp3_saved_main_feed_v1($pdo,1);
pas_check($feed===['agent_id'=>0,'conversation_id'=>14]&&$registerMain($mainSub)['subscribed'],'Original Chat remains pinned with one named agent.');
$inst=$pdo->query('SELECT * FROM vp3_main_push_v1 WHERE owner_user_id=1')->fetch();
$health=static fn()=>vp3_main_alert_health_v3($pdo,1,$feed,$inst['owner_hash'],$inst['key_id'],$inst['installation'],time());
$grant=static fn(int $id,int $revision,bool $confirmed=true)=>vp3_phone_agent_device_owner_action_v1($pdo,$owner,[
    'device_id'=>$deviceId,'generation'=>(int)$device['generation'],'expected_revision'=>$revision,
    'agent_id'=>$id,'enabled'=>true,'confirmed'=>$confirmed,'notifications_enabled'=>true])['agent_access'];
$initial=vp3_phone_agent_device_owner_view_v1($pdo,$device);
$named=$grant(7,$initial['revision']);
$before=$health();
$phone=$before['devices'][1];
pas_check($phone['agent']==='Longfellow'&&$before['agent']===$phone['agent']&&$before['feed_scope']==='original'
    &&$phone['agent_scope']==='named'&&$phone['reason']==='wrong_agent'&&$before['authorized']===0
    &&$named['main_feed_agent']===0&&$named['agent_id']===7,'Identical display names never confer permission to the original Chat.');
pas_check(vp3_main_push_identity_v1($pdo,$inst)[2]==='Longfellow','The worker title matches the owner Chat.');
$post=static function(int $chat,int $when)use($pdo):string{
    $pdo->beginTransaction();
    $pdo->prepare("INSERT INTO chat_messages(conversation_id,role,message,context_json,created_at) VALUES(?,'assistant',?,?,?)")
        ->execute([$chat,'A verified learning activity',json_encode(['source'=>'agent_curiosity_activity']),gmdate('Y-m-d H:i:s',$when)]);
    $id=$pdo->lastInsertId();
    vp3_owner_alert_event_v3($pdo,1,'agent_post',$id,$when);
    $pdo->commit();
    return $id;
};
if(str_starts_with($argv[1],'owner-pwa-')){
    require __DIR__.'/owner-pwa-v1.php';
    return;
}
$at=time();
$prior=$post(14,$at);
$reason=static fn($id)=>vp3_phone_sql_v1($pdo,"SELECT reason FROM vp3_alert_targets_v4 WHERE channel='phone' AND kind='agent_post' AND source_ref=?",[$id])->fetchColumn();
pas_check($reason($prior)==='no_inbox','Before approval the original Chat has no phone destination.');
pas_reject(422,fn()=>$grant(0,$named['revision'],false),'Switch requires explicit confirmation.');
pas_reject(403,fn()=>$grant(9,$named['revision']),'A foreign Inbox cannot be selected.');
$access=$grant(0,$named['revision']);
pas_reject(409,fn()=>$grant(7,$named['revision']),'A stale settings page cannot undo approval.');
$after=$health();
$scope=vp3_phone_agent_device_scope_v1($pdo,$token,$deviceId,false,$at);
pas_check($access['enabled']&&$after['authorized']===1&&$after['devices'][1]['reason']==='ready'
    &&$scope['agent']['id']===0&&$scope['agent']['name']==='Longfellow'&&(int)$scope['enrollment']['conversation_id']===14
    &&$pdo->query('SELECT installation FROM vp3_main_push_v1')->fetchColumn()===$inst['installation'],
    'Saving Inbox access preserves pairing, the owner subscription and the pinned Chat.');
if($argv[1]==='original-closed')unset($_SESSION);
// The delivery worker takes wall time at the final consent check. Cross the
// one-second consent boundary before creating the new posts.
$since=(int)$scope['enrollment']['notifications_since_epoch'];
pas_check($since<=time(),'The approval cutoff is not in the future.');
while(time()<=$since)usleep(20000);
$current=$post(14,time());
$other=$post(11,time());
pas_check($reason($current)==='waiting'&&$reason($other)==='no_inbox','The new approval only targets the original Chat.');
$wires=[];
$sender=static function(array $wire)use(&$wires,$mainSub,$subscription):array{
    $wires[]=$wire['endpoint']===$mainSub['endpoint']?'main':($wire['endpoint']===$subscription['endpoint']?'phone':'unexpected');
    return vp3_phone_push_transport_result_v1('accepted','provider_accepted',201,0,true);
};
for($i=0;$i<3;$i++)vp3_cloud_push_catch_up_v4($pdo,time(),$sender);
$posted=static fn()=>$pdo->query("SELECT i.source_id FROM vp3_phone_push_outbox_v1 o JOIN vp3_phone_agent_items_v1 i ON i.item_ref=o.source_id WHERE i.source_kind='agent_result'")->fetchAll(PDO::FETCH_COLUMN);
$main=$pdo->query("SELECT message_id FROM vp3_main_receipts_v2 WHERE outcome='accepted' AND message_id>0")->fetchAll(PDO::FETCH_COLUMN);
pas_check(in_array($current,$main)&&!in_array($other,$main)&&in_array('main',$wires,true),'The browser receives original Main Feed activity.');
pas_check($posted()===[$current]&&count(array_keys($wires,'phone',true))===1&&$reason($prior)==='no_inbox',
    'Exactly one encrypted phone dispatch, no pre-approval backlog or duplicate after retries.');
$arrival=['message_id'=>'original_mail','from'=>'delivery@example.test','subject'=>'Delivery confirmed',
    'category'=>'new','important'=>false,'reply'=>false];
agent_commerce_atomic_pa2($pdo,static function()use($pdo,$policy,$arrival,$mailbox,$feed):void{
    $report=['at'=>gmdate('Y-m-d H:i:s'),'total'=>1,'arrival_list'=>true,
        'items'=>[agent_connection_gmail_inbox_saved_item_v1($arrival)]];
    agent_connection_gmail_inbox_batch_save_v1($pdo,$policy,json_encode($report,JSON_THROW_ON_ERROR));
    $destination=agent_connection_gmail_inbox_arrival_destination_v1($pdo,$mailbox);
    pas_check($destination===$feed,'Gmail resolves the same pinned Chat.');
    agent_connection_gmail_inbox_update_post_v1($pdo,$mailbox,$destination['agent_id'],$destination['conversation_id']);
});
$mailId=(int)$pdo->query("SELECT MAX(id) FROM chat_messages WHERE conversation_id=14 AND context_json LIKE '%phone_arrival_v1%'")->fetchColumn();
pas_check($mailId>(int)$current,'New Gmail posts in the original Chat.');
$wires=[];
for($i=0;$i<2;$i++){
    vp3_phone_gmail_alerts_v1($pdo,1,0,[$mailId],time());
    vp3_cloud_push_catch_up_v4($pdo,time(),$sender);
}
sort($wires);
pas_check($wires===['main','phone'],'The same Gmail arrival dispatches once per approved destination.');
echo "PASS $argv[1] with provider transport simulated\n";
