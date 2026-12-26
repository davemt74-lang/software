<?php
declare(strict_types=1);
// Use the real owner, private Chats, session, device, Web Push keys and
// grant from the disposable native-source fixture. Only provider HTTP is fake.
require_once dirname(__DIR__,2).'/includes/phone-push-cloud-v1.php';
require_once dirname(__DIR__,2).'/includes/agent-owner-channels-v8.php';
require_once dirname(__DIR__,2).'/includes/agent-owner-decisions-v6.php';
require_once dirname(__DIR__,2).'/includes/main-feed-alert-health-v3.php';
$pdo->exec("UPDATE user_agents SET display_name='Longfellow' WHERE id=7");
$inst=$pdo->query('SELECT * FROM vp3_main_push_v1')->fetch();
$savedFeed=vp3_saved_main_feed_v1($pdo,1);

$at=time();
$health=static fn()=>vp3_main_alert_health_v3($pdo,1,$savedFeed,$inst['owner_hash'],$inst['key_id'],$inst['installation'],$at);
$reason=static function()use($health){
    $r=$health();
    foreach($r['devices'] as $d)if($d['channel']==='phone')return $d['reason'];
    return 'absent';
};
pas_check($reason()==='ready','the subscribed phone has its own approval');
foreach(['enabled=0'=>'chat_only','selected_agent_id=8'=>'wrong_agent',"owner_fingerprint=REPEAT('a',64)"=>'renew_approval',
    'notifications_enabled=0'=>'inbox_off'] as $change=>$expected){
    $pdo->beginTransaction();
    $pdo->exec("UPDATE vp3_phone_agent_enrollments_v1 SET $change WHERE owner_user_id=1");
    pas_check($reason()===$expected,'explain '.$expected);
    $pdo->rollBack();
}
if($argv[1]==='alerts-closed')unset($_SESSION);


require_once dirname(__DIR__,2).'/includes/agent-memory-scope-v410.php';
require_once dirname(__DIR__,2).'/includes/agent-initiative-v1.php';
require_once dirname(__DIR__,2).'/includes/agent-learning-activity-v1.php';
if(!function_exists('agent_brain_v122_memory')){
    function agent_brain_v122_memory(array $u,string $a,string $b){return ['metadata'=>$GLOBALS['testApproval']];}
}
if(!function_exists('vp3_participant_scope_v1')){function vp3_participant_scope_v1(){return null;}}
$pdo->prepare('UPDATE vp3_phone_agent_enrollments_v1 SET notifications_since_epoch=? WHERE device_id=?')->execute([time()-5,$deviceId]);
function agent_brain_schema_ready():bool{return true;}
function agent_brain_normalize(string $s):string{return strtolower(trim($s));}
$pdo->exec("CREATE TABLE IF NOT EXISTS agent_memory_items(user_id INT, user_agent_id INT,memory_hash CHAR(40),is_active INT,metadata_json TEXT)");
$ids=[];
foreach([11,12] as $chatId){
    $policy=$GLOBALS['testApproval']=['agent_id'=>7,'conversation_id'=>$chatId,'enabled'=>true,'owner_user_id'=>1,'revision'=>str_repeat('b',32)];
    $pdo->exec("DELETE FROM agent_memory_items WHERE user_id=1 AND user_agent_id=7");
    $pdo->prepare("INSERT INTO agent_memory_items(user_id,user_agent_id,memory_hash,is_active,metadata_json) VALUES(1,7,?,1,?)")->execute([vp3_agent_memory_scope_hash_v410(7,agent_brain_v122_memory_hash('initiative_policy','owner-opt-in')),json_encode($policy)]);
    $trial=['expires'=>time()+60,'activity'=>['kind'=>'story','choices'=>['red','blue']]];
    $pdo->beginTransaction();
    if(!vp3_learning_post_v1($pdo,$owner,$policy,$trial))throw new RuntimeException('post was not saved');
    $pdo->commit();
    $ids[$chatId]=$trial['message_id'];

}
$insert=$pdo->prepare("INSERT INTO chat_messages(conversation_id,role,message,context_json,created_at) VALUES(?,'assistant',?,?,?)");
$add=static function(int $when,int $cid=12,string $src='agent_curiosity_activity',bool $trigger=true)use($pdo,$insert,$at){
    $pdo->beginTransaction();
    $insert->execute([$cid,'A verified learning activity',json_encode(['source'=>$src]),gmdate('Y-m-d H:i:s',$when)]);
    $mid=(string)$pdo->lastInsertId();
    if($trigger)vp3_owner_alert_event_v3($pdo,1,'agent_post',$mid,$at);
    $pdo->commit();
    return (int)$mid;
};
$mainIds=static fn()=>array_map('intval',$pdo->query("SELECT message_id FROM vp3_main_receipts_v2 WHERE outcome='accepted' AND message_id>0 ORDER BY message_id")->fetchAll(PDO::FETCH_COLUMN));
$phoneIds=static fn()=>array_map('intval',$pdo->query("SELECT i.source_id FROM vp3_phone_push_outbox_v1 o JOIN vp3_phone_agent_items_v1 i ON i.item_ref=o.source_id WHERE i.source_kind='agent_result' ORDER BY i.source_id")->fetchAll(PDO::FETCH_COLUMN));
$pending=static fn()=>(int)$pdo->query("SELECT COUNT(*) FROM vp3_main_pending_v2")->fetchColumn();
$sent=[];
$sender=static function(array $wire)use(&$sent,$mainSub,$subscription):array{
    $sent[]=$wire['endpoint']===$mainSub['endpoint']?'Main':($wire['endpoint']===$subscription['endpoint']?'Phone':'Unexpected');
    return vp3_phone_push_transport_result_v1('accepted','provider_accepted',201,0,true);
};
$sweep=static fn($second)=>vp3_phone_agent_workspace_sweep_v1($pdo,$second,3);

pas_check($pending()===2,'real Curiosity saves Main Feed and second private Chat references');
$pdo->beginTransaction();
$insert->execute([12,'Rolled back',json_encode(['source'=>'agent_curiosity_activity']),gmdate('Y-m-d H:i:s',$at)]);
vp3_owner_alert_event_v3($pdo,1,'agent_post',(string)$pdo->lastInsertId(),$at);
$pdo->rollBack();
pas_check($pending()===2,'rolling back a post also rolls back its alerts');
$at=time();
for($i=2;$i<45;$i++)$ids[]=$add($at);
$add($at,13);
$add($at,11,'ordinary_chat');
$targets=static fn()=>(int)$pdo->query("SELECT COUNT(*) FROM vp3_alert_targets_v4 WHERE channel='phone' AND next_epoch>0")->fetchColumn();
pas_check($targets()>=45,'authorization at source saved even without a browser wake');
$sweep($at);$sweep($at+1);
pas_check(!array_diff($ids,$phoneIds()),'the next phone page catches the old five without targeted wake processing');
for($i=0;$i<10&&vp3_cloud_alert_due_v1($pdo,time());$i++)vp3_cloud_push_catch_up_v4($pdo,time(),$sender);
$states=array_count_values($sent);
$accepted=$pdo->query("SELECT COUNT(*) FROM vp3_phone_push_outbox_v1 o JOIN vp3_phone_agent_items_v1 i
    ON i.item_ref=o.source_id WHERE i.source_kind='agent_result' AND o.state='accepted'")->fetchColumn();
pas_check(count($mainIds())===45&&!array_diff($ids,$mainIds()),'45 owner attempts accepted exactly once including secondary Chat');
pas_check((int)$accepted===45&&count($phoneIds())===45,'45 matching phone events accepted exactly once');
pas_check(!isset($states['Unexpected'])&&$states['Main']===45&&$states['Phone']>=45&&!$targets(),'independent destinations and full queue drain');
$sweep(time());vp3_cloud_push_catch_up_v4($pdo,time(),$sender);
pas_check($states===array_count_values($sent),'scheduled fallback cannot duplicate the burst');
$r=$health();$report=json_encode($r);
// History is ordered by attempt time. In a burst, the deliberately
// ineligible posts can be processed a second later than accepted posts.
$activity=$r['devices'][0]['activity']??[];
$acceptedHistory=array_filter($activity,static fn($event)=>($event['stage']??'')==='accepted');
$invalidHistory=array_filter($activity,static function(array $event):bool{
    if(isset($event['shown']))return true;
    return match($event['stage']??''){
        'accepted'=>($event['accepted']??0)<1,
        'skipped'=>isset($event['accepted']),
        default=>true,
    };
});
pas_check(count($r['devices'])>=2&&$acceptedHistory&&!$invalidHistory
    &&!str_contains($report,$deviceId)&&!str_contains($report,$inst['installation'])&&!str_contains($report,'https://')
    &&!str_contains($report,'learning activity'),'redacted route summaries separate acceptance from display');
$browserHistory=vp3_owner_browser_posts_v8($pdo,[1,7,12]);
pas_check($browserHistory&&!array_diff($browserHistory,$ids)&&!in_array($ids[11],$browserHistory,true),
    'secondary Chat lists only its own browser receipts');
$secondary=vp3_owner_channels_v6($pdo,[1,7,12,str_repeat('b',32)],[$ids[12]]);
pas_check(($secondary[$ids[12]]['main_push']??[])===['accepted'],'DDD finds a second private Chat receipt on the Main Feed installation');
pas_check(vp3_owner_push_state_v6('not_displayed',$at,$at,0)==='not_displayed','display failures never count as a display');
$new=$add(time());
vp3_alert_resume_v4($pdo,time());
pas_check(in_array($new,$phoneIds(),true),'a new post can take the targeted path without a workspace sweep');
$pdo->exec('UPDATE vp3_phone_agent_enrollments_v1 SET notifications_enabled=0');
vp3_cloud_push_catch_up_v4($pdo,time(),$sender);
pas_check(array_count_values($sent)['Phone']===$states['Phone']&&in_array($new,$mainIds(),true),'revoking phone approval cancels its pending send and leaves the owner route');
echo "PASS $argv[1] · 45 Main Feed + 45 Phone encrypted dispatches, rollback, no duplicate, access recheck\n";
