<?php
declare(strict_types=1);
// SQLite only. The capture tables are deliberately empty and no transport runs.
require_once __DIR__.'/phone-push-delivery-fixture-v1.php';
require_once dirname(__DIR__).'/includes/main-feed-push-worker-v1.php';
require_once dirname(__DIR__).'/includes/notifications.php';
require_once dirname(__DIR__).'/includes/phone-agent-workspace-sources-v1.php';

$GLOBALS['ppd_db']=$db=ppd_connect('sqlite::memory:');
$db->exec("CREATE TABLE chat_conversations(id INTEGER PRIMARY KEY,user_id INTEGER,user_agent_id INTEGER);
    INSERT INTO chat_conversations VALUES(1,7,9);
    CREATE TABLE chat_messages(id INTEGER PRIMARY KEY,conversation_id INTEGER,context_json TEXT,
        role TEXT,user_id INTEGER,message TEXT,created_at TEXT);
    CREATE TABLE notifications(id INTEGER PRIMARY KEY,user_id INTEGER,type TEXT,source_type TEXT,
        title TEXT,body TEXT,target_url TEXT,source_id INTEGER,is_read INTEGER DEFAULT 0,created_at TEXT,read_at TEXT);
    CREATE TABLE vp3_main_push_v1(installation TEXT,owner_user_id INTEGER,last_result TEXT);
    INSERT INTO vp3_main_push_v1 VALUES('owner_fixture',7,'active');
    CREATE TABLE vp3_main_pending_v2(installation TEXT,kind TEXT,source_ref TEXT,created_epoch INTEGER,
        UNIQUE(installation,kind,source_ref));
    CREATE TABLE vp3_alert_targets_v4(owner_user_id INTEGER,channel TEXT,destination TEXT,grant_ref TEXT,
        kind TEXT,source_ref TEXT,created_epoch INTEGER,checked_epoch INTEGER,next_epoch INTEGER,reason TEXT)");
$now=time();
$feed=['agent_id'=>9,'conversation_id'=>1];
$user=['id'=>7];
$scope=['agent_id'=>9,'user'=>$user];
$device=['device_status'=>'approved','expires_at'=>$now+500];
$private=['title'=>'SYNTHETIC_PORTRAIT','body'=>'SYNTHETIC_ALBUM'];
$incident=['incident'=>str_repeat('a',32),'state'=>'attention','revision'=>1,'delivery'=>str_repeat('b',32)];
$public=['title'=>'Agent','body'=>'Your morning briefing is ready.'];
$base=['source'=>'agent_initiative_morning_brief'];
$post=['id'=>1,'user_id'=>null,'role'=>'assistant','context_json'=>json_encode($base)];
$db->prepare("INSERT INTO chat_messages VALUES(1,1,?,'assistant',NULL,?,NULL)")
   ->execute([$post['context_json'],$private['body']]);
ppd_check(vp3_main_push_caption_v1($db,$user,$feed,$post,$now)===$public['body']
    &&vp3_cloud_alert_reference_r7($db,7,'agent_post','1')
    &&!vp3_cloud_alert_reference_r7($db,8,'agent_post','1'),'ordinary owner and account mismatch');
ppd_check(vp3_cloud_wire_caption_r7(['activity_preview'=>$public])===$public
    &&vp3_cloud_alert_fields_r7(['source'=>'private_phone_tracking','chat_storage'=>'cloud'])
    &&vp3_cloud_alert_notice_r7(['type'=>'homeserver_connection_update','target_url'=>'/settings-homeserver.php']),
    'ordinary cloud caption and existing phone activity preserved');
ppd_check(vp3_main_queue_v2($db,7,'agent_post','1',$now)
    &&$db->query('SELECT source_ref FROM vp3_main_pending_v2')->fetchColumn()==='1','ordinary owner queues normally');
$db->exec('DELETE FROM vp3_main_pending_v2');
foreach([['chat_storage'=>'home'],['private_home'=>true],['origin'=>'private-r7'],
    ['home_storage'=>null],['storage_destination'=>'local'],['protected_media'=>$private],
    ['reaction_cue'=>'SYNTHETIC_CUE'],['scope'=>'homeserver_incident'],['items'=>[$incident]],
    ['source_kind'=>'private.incidents'],['operation'=>'alerts.ack'],['target_url'=>'/chat.php?chat_storage=home']] as $mark){
    $ctx=$base+['nested'=>[$mark]];
    $post['context_json']=json_encode($ctx);
    $db->prepare('UPDATE chat_messages SET context_json=?')->execute([$post['context_json']]);
    vp3_owner_alert_event_v3($db,7,'agent_post','1',$now);
    $source=['type'=>'test','id'=>str_repeat('c',32),'revision'=>1,'expires_epoch'=>$now+5]+$mark;
    ppd_check(!vp3_main_queue_v2($db,7,'agent_post','1',$now)
        &&vp3_owner_post_v3($db,7,9,1)===null
        &&vp3_main_push_caption_v1($db,$user,$feed,$post,$now,true)===null
        &&vp3_main_specialist_caption_v2($db,$user,$feed,$post,$ctx,$now,true)===null
        &&vp3_phone_agent_source_result_v1($db,$scope,'1',$now,true)===null
        &&vp3_phone_push_source_target_v1($db,$device,$source,$now,true)===null
        &&vp3_cloud_wire_caption_r7(['activity_preview'=>$private]+$mark)===null,
        'quarantine before queue, caption, replay and phone open · '.array_key_first($mark));
}
foreach(['private','unavailable','access','locked','denied'] as $reason){
    ppd_check(vp3_cloud_wire_caption_r7(['preview_result'=>$reason,'activity_preview'=>$private])===null,
        'denial overrides bundled text · '.$reason);
}
ppd_check(vp3_cloud_wire_caption_r7(['activity_preview'=>$private+['url'=>'/private-r7']])===null,
    'unexpected fields cannot travel to older workers');
vp3_owner_alert_event_v3($db,7,'homeserver_incident','1',$now);
$refused=false;
try{
    vp3_phone_push_delivery_source_v1(['type'=>'owner_feed','id'=>'homeserver_incident:1',
        'grant_id'=>str_repeat('c',32),'revision'=>1,'expires_epoch'=>$now+60],$now);
}catch(RuntimeException $error){$refused=$error->getCode()===422;}
ppd_check($refused,'no incident in the phone owner outbox, including with a syntactically valid grant');
ppd_check(!$db->query('SELECT 1 FROM vp3_main_pending_v2')->fetchColumn()
    &&!$db->query('SELECT 1 FROM vp3_alert_targets_v4')->fetchColumn(),'no alternate Cloud target');
$db->exec("CREATE TABLE agent_proactive_events(id INTEGER PRIMARY KEY,user_id INTEGER,event_type TEXT,
    source_kind TEXT,title TEXT,suggestion_hash TEXT,context_json TEXT);
    INSERT INTO agent_proactive_events VALUES(1,7,'shown','objective_proposal','Fixture','fixture','{}')");
ppd_check(vp3_owner_listening_alert_v3($db,$user,9,'opportunity','1',true)!==null,'ordinary suggestion remains eligible');
$db->prepare('UPDATE agent_proactive_events SET context_json=?')->execute([json_encode(['items'=>[$incident]])]);
ppd_check(!vp3_main_queue_v2($db,7,'opportunity','1',$now)
    &&vp3_owner_listening_alert_v3($db,$user,9,'opportunity','1',true)===null,'private suggestion withheld on capture and replay');
foreach([['home_private',''],['','/chat.php?chat_storage=home'],['','/chat.php?x=y&storage_destination=%68ome'],
    ['AGENT_ACTIVITY_PRIVATE_HOME',''],['private.incidents',''],['','/chat.php?chat_storage[]=home'],
    ['','/return.php?to=%252Fchat.php%253Fhome_storage%253Dlocal'],
    ['agent_activity_home_private',''],['reaction_cue',''],['private-r7','/profile.php'],['','/private-r7/view']] as [$source,$url]){
    notification_create_locked(7,'github_update',$private['title'],$private['body'],$url,$source,1);
}
ppd_check(!$db->query('SELECT 1 FROM notifications')->fetchColumn(),'protected history writes refused');
$db->exec("INSERT INTO notifications(user_id,type,source_type,target_url) VALUES
    (7,'github_update','private_home',''),(7,'github_update','','/chat.php?chat_storage=home'),
    (7,'github_update','github_tracking_v1','/chat.php?chat_storage=cloud')");
$history=vp3_cloud_alert_rows_r7($db->query('SELECT * FROM notifications')->fetchAll());
ppd_check(array_column($history,'id')===[3],'historical alerts filtered at presentation and open');
ppd_check(notification_unread_count($user)===1 && array_column(notification_recent($user),'id')===[3],
    'bell and unread badge exclude the same historical notices');
$pending=['kind'=>'github_update','created_epoch'=>$now];
foreach([1,2,3] as $ref){
    ppd_check(vp3_main_queue_v2($db,7,'github_update',(string)$ref,$now)===($ref===3),'replayed notice eligibility '.$ref);
    $read=vp3_main_native_v2($db,['owner_user_id'=>7],$pending+['source_ref'=>(string)$ref],$now);
    ppd_check(($read!==null)===($ref===3),'delayed worker rechecks authoritative notice '.$ref);
}
notification_create_locked(7,'github_update','Ordinary title','Checks passed.','/updates','github_tracking_v1',10);
notification_create_locked(7,'github_update','Ordinary title','Checks passed.','/updates','github_tracking_v1',10);
ppd_check(notification_unread_count($user)===2&&(int)$db->query('SELECT COUNT(*) FROM vp3_main_pending_v2')->fetchColumn()===2,
    'ordinary notification retry does not duplicate its history or queue entry');
require_once dirname(__DIR__).'/includes/cognitive-runtime-v500.php';
require_once dirname(__DIR__).'/includes/extension-notifications-v2140.php';
require_once dirname(__DIR__).'/includes/cognitive-domain-integration-v2380.php';
require_once dirname(__DIR__).'/includes/agent-cognitive-loop-v310.php';
$db->exec("UPDATE notifications SET type='radar_agent_access_request',title='SYNTHETIC_PORTRAIT',
    body='SYNTHETIC_ALBUM',created_at='2026-01-01' WHERE id=1");
$legacy=$db->query('SELECT * FROM notifications WHERE id=1')->fetch();
ppd_check(!notification_requires_attention($legacy)
    &&vp3_cognitive_cards_notification_v520($db,$user,1)===null
    &&vp3_cognitive_cards_notification_v520($db,$user,3)!==null
    &&vp3_cognitive_domain_row_v2380($db,$user,['type'=>'notification','id'=>'1'])===null
    &&vp3_extension_notification_from_row_v2140($user,$legacy)===null
    &&agent_cognitive_loop_v310_notification_signals($db,$user,'2025-01-01')===[],
    'an older private notice cannot become a Chat signal, card or browser extension alert');
$digest=vp3_cognitive_presentation_digest_public_v510(['summary'=>'SYNTHETIC_ALBUM','items_json'=>json_encode([$legacy,$history[0]])]);
ppd_check(array_column($digest['items'],'id')===[3]&&!str_contains(json_encode($digest),'SYNTHETIC')
    &&!vp3_cognitive_presentation_voice_allowed_type_v510($legacy)
    &&vp3_cognitive_presentation_voice_text_v510($user,$legacy)==='',
    'saved digest replay and voice exclude hidden historical content');
echo "PASS R7 privacy and ordinary eligibility at Cloud and phone boundaries.\n";
