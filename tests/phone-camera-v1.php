<?php
declare(strict_types=1);

require_once dirname(__DIR__).'/includes/phone-tracking-v1.php';
require_once dirname(__DIR__).'/includes/phone-camera-http-v1.php';

function has_permission(string $key,array $user): bool { return true; }
function check_camera(bool $value,string $description): void {
    if (!$value) throw new RuntimeException($description);
    echo "ok - $description\n";
}
function reject_camera(callable $call,int $status): void {
    try { $call(); } catch (RuntimeException $error) {
        if ($error->getCode()===$status) return;
        throw $error;
    }
    throw new RuntimeException('Expected rejection: '.$status);
}

$db=new PDO('sqlite::memory:',null,null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
$db->exec('PRAGMA foreign_keys=ON');
$db->exec("CREATE TABLE users(id INTEGER PRIMARY KEY,display_name TEXT,is_active INTEGER);
    INSERT INTO users VALUES (1,'Owner',1),(2,'Another owner',1);
    CREATE TABLE chat_conversations(id INTEGER PRIMARY KEY,user_id INTEGER,user_agent_id INTEGER);
    INSERT INTO chat_conversations VALUES (8,1,NULL),(9,2,NULL);");
vp3_phone_schema_v1($db);
$invite=vp3_phone_owner_v1($db,1,'invite',['request_id'=>bin2hex(random_bytes(16))]);
$phone=vp3_phone_device_v1($db,'','claim',['invite'=>$invite['invite'],'name'=>'Studio iPhone']);
$device=['device_id'=>$phone['device']['id']];
vp3_phone_owner_v1($db,1,'approve',$device+['request_id'=>bin2hex(random_bytes(16)),
    'generation'=>$phone['device']['generation'],'allow_location'=>false]);
$owner=fn($action,$input)=>vp3_phone_camera_owner_v1($db,1,0,8,$action,$input)['camera'];
$holder=fn($action,$input)=>vp3_phone_camera_holder_v1($db,$phone['token'],$action,$input)['camera'];
$camera=$owner('request',$device);
$session=['session_id'=>$camera['session_id']];
$pending=$holder('status',[]);
check_camera($pending['owner_user_id']===1 && $pending['agent_id']===0 && $pending['conversation_id']===8
    && !isset($pending['answer_sdp']),'the selected handset can bind its announcement to the exact private Chat');
$offer="v=0\r\nm=video 9 UDP/TLS/RTP/SAVPF 96\r\na=sendonly\r\n";
$answer=str_replace('sendonly','recvonly',$offer);
reject_camera(fn()=>$holder('offer',$session+['sdp'=>$offer]),409);
// The device expires in one hour, well before the four-hour maximum preview.
$deviceExpiry=time()+3600;
vp3_phone_sql_v1($db,'UPDATE vp3_phone_devices_v1 SET expires_at=? WHERE id=?',[$deviceExpiry,$device['device_id']]);
$grant=$holder('start',$session);
reject_camera(fn()=>$holder('start',$session),409);
reject_camera(fn()=>$holder('stop',$session+['requested_only'=>true]),409);
$oldPulse=time()-10;
vp3_phone_sql_v1($db,'UPDATE vp3_phone_camera_sessions_v1 SET holder_seen=? WHERE id=?',[$oldPulse,$session['session_id']]);
$holder('status',$session);
check_camera((int)$db->query('SELECT holder_seen FROM vp3_phone_camera_sessions_v1')->fetchColumn()===$oldPulse,
    'another phone tab cannot keep the source alive by reading its status');
$holder('status',$session+['heartbeat'=>true]);
check_camera((int)$db->query('SELECT holder_seen FROM vp3_phone_camera_sessions_v1')->fetchColumn()>$oldPulse,
    'the tab sending video can renew its exact active session');
$withMic=$offer."m=audio 9 UDP/TLS/RTP/SAVPF 111\r\na=sendonly\r\n";
$listen=str_replace('sendonly','recvonly',$withMic);
$source=['source_key'=>str_repeat('c',32)];
$audioSource=$source+['audio_enabled'=>true];
reject_camera(fn()=>vp3_camera_exchange_update_v1([],'offer',$source+['sdp'=>$withMic]),422);
reject_camera(fn()=>vp3_camera_exchange_update_v1([],'offer',$audioSource+['sdp'=>$offer]),422);
reject_camera(fn()=>vp3_camera_exchange_update_v1([],'offer',$audioSource+['sdp'=>str_replace('a=sendonly','a=sendrecv',$withMic)]),422);
reject_camera(fn()=>vp3_camera_exchange_update_v1([],'offer',$audioSource+['sdp'=>$withMic."m=audio 9 UDP/TLS/RTP/SAVPF 111\r\na=sendonly\r\n"]),422);
$audioPair=vp3_camera_exchange_update_v1([],'offer',$audioSource+['sdp'=>$withMic]);
$viewKey=['receiver_key'=>str_repeat('b',32),'offer_id'=>vp3_camera_exchange_v1($audioPair)['ref']];
reject_camera(fn()=>vp3_camera_exchange_update_v1($audioPair,'answer',$viewKey+['sdp'=>$answer]),422);
reject_camera(fn()=>vp3_camera_exchange_update_v1($audioPair,'answer',$viewKey+['sdp'=>$withMic]),422);
$accepted=vp3_camera_exchange_update_v1($audioPair,'answer',$viewKey+['sdp'=>$listen]);
check_camera($accepted['answer_sdp']===$listen,'opted-in microphone allows exactly one send-only video and audio pair with a matching receive-only answer');
reject_camera(fn()=>$holder('offer',$session+['sdp'=>$offer."m=audio 9 UDP/TLS/RTP/SAVPF 111\r\n"]),422);
reject_camera(fn()=>$holder('offer',$session+['sdp'=>$answer]),422);
$holder('offer',$session+['sdp'=>$offer]);
reject_camera(fn()=>$holder('offer',$session+['sdp'=>str_replace('SAVPF 96','SAVPF 98',$offer)]),409);
$owner('answer',$session+['sdp'=>$answer]);
check_camera($holder('status',$session)['answer_sdp']===$answer && $owner('status',$session)['offer_sdp']===$offer,
    'consent permits one immutable, video-only offer and receive-only answer');
$clock=time()-VP3_PHONE_CAMERA_LEASE_SECONDS_V1-1;
vp3_phone_sql_v1($db,'UPDATE vp3_phone_camera_sessions_v1 SET owner_seen=? WHERE id=?',[$clock,$session['session_id']]);
check_camera($holder('status',$session)['state']==='stopped'
    && $db->query('SELECT offer_sdp IS NULL AND answer_sdp IS NULL FROM vp3_phone_camera_sessions_v1')->fetchColumn()==1,
    'loss of the viewing editor expires the lease and erases both peer descriptions');
$fresh=$owner('request',$device);
$holder('stop',$session);
check_camera($fresh['session_id']!==$session['session_id'] && $holder('status',[])['session_id']===$fresh['session_id'],
    'late requests for the previous session cannot stop a fresh request');
$GLOBALS['config']['phone_camera']=['ice_urls'=>['stun:relay.example:3478','turns:relay.example:5349?transport=tcp','https://invalid.example'],
    'turn_shared_secret'=>'server-side-test-secret'];
$servers=vp3_phone_camera_ice_v1($grant);
check_camera(vp3_phone_camera_ice_v1($pending)===[] && count($servers)===2
    && $servers[1]['credential']===base64_encode(hash_hmac('sha1',$servers[1]['username'],'server-side-test-secret',true))
    && !str_contains(json_encode($servers),'server-side-test-secret'),'only an accepted camera grant yields temporary relay credentials');
check_camera((int)explode(':',$servers[1]['username'])[0]===$deviceExpiry && $deviceExpiry>$grant['expires_at'],
    'the relay can refresh after negotiation but never beyond pairing or preview expiry');

$holder('stop',['session_id'=>$fresh['session_id']]);
require_once dirname(__DIR__).'/includes/paired-phone-agent-v1.php';
$db->exec('CREATE TABLE chat_messages(id INTEGER PRIMARY KEY)');
vp3_paired_phone_schema_v1($db,'');
vp3_paired_phone_bind_v1($db,$device['device_id'],1,0,8);
reject_camera(fn()=>$holder('prepare',['device_id'=>str_repeat('0',32)]),403);
reject_camera(fn()=>$holder('prepare',$device+['conversation_id'=>9]),422);
$self=$holder('prepare',$device);
check_camera($self['owner_user_id']===1 && $self['conversation_id']===8 && $self['state']==='requested'
    && $self['session_id']===$holder('prepare',$device)['session_id'],
    'the paired phone can prepare its own private preview with an idempotent retry');
$selfSession=['session_id'=>$self['session_id']];
check_camera($holder('start',$selfSession)['state']==='sharing' && $owner('status',$selfSession)['state']==='sharing',
    'explicit holder sharing is reachable in the linked private editor');
$holder('stop',$selfSession);

$cam=$owner('request',$device);
$id=['session_id'=>$cam['session_id']];
$popup=$id+$device+['viewer_id'=>bin2hex(random_bytes(16))];
$otherPopup=array_replace($popup,['viewer_id'=>bin2hex(random_bytes(16))]);
$inventory=fn()=>vp3_phone_camera_map_devices_v1($db,1,vp3_phone_owner_v1($db,1,'state',[])['devices'])[0]['live_camera'];
$beat=$id+['heartbeat'=>true,'map_source_live'=>true];
check_camera($inventory()===null && $owner('map_open',$popup)===null,'a requested camera alone cannot pulse or start a map preview');
$holder('start',$id);
$waiting=vp3_phone_camera_owner_v1($db,1,0,8,'chat_open',$otherPopup);
check_camera($waiting===['camera'=>null,'camera_starting'=>true], 'Chat can wait for the first frame after an explicit holder grant');
$holder('offer',$id+['sdp'=>$offer]);
check_camera($inventory()===null,'GPS and a camera grant do not advertise moving frames');
$holder('status',['heartbeat'=>true,'map_source_live'=>true]);
check_camera($inventory()===null,'an idle holder tab cannot claim capture progress without the exact source session');
$holder('status',$beat);
$marker=$inventory();
check_camera($marker['session_id']===$cam['session_id'] && $marker['conversation_id']===8 && $marker['agent_id']===0
    && $marker['expires_at']>time() && count($marker)===4,'fresh capture advertises only the scoped private marker reference before an editor opens');
$db->exec("INSERT INTO chat_conversations VALUES (12,1,NULL)");
reject_camera(fn()=>vp3_phone_camera_owner_v1($db,1,0,12,'map_open',$popup),404);
reject_camera(fn()=>vp3_phone_camera_owner_v1($db,2,0,9,'map_open',$popup),404);
reject_camera(fn()=>$owner('map_open',array_replace($popup,['device_id'=>bin2hex(random_bytes(16))])),404);
check_camera(vp3_phone_camera_map_devices_v1($db,2,[$device+['id'=>$device['device_id']]])[0]['live_camera']===null,
    'marker lookup and popup signaling are owner, conversation and device scoped');
$opened=$owner('map_open',$popup);
check_camera($opened['viewer_id']===$popup['viewer_id'] && !isset($opened['offer_sdp']) && !isset($opened['answer_sdp'])
    && $owner('map_open',$popup)['viewer_id']===$opened['viewer_id'],'map opens idempotently without consuming the editor offer');
reject_camera(fn()=>$owner('map_open',$otherPopup),409);
check_camera(!isset($holder('status',$id)['map_viewer']) && $holder('status',$beat)['map_viewer']===['viewer_id'=>$popup['viewer_id']],
    'only the capturing heartbeat learns about the separate map peer');
$otherOffer=str_replace('SAVPF 96','SAVPF 97',$offer);
$otherAnswer=str_replace('sendonly','recvonly',$otherOffer);
reject_camera(fn()=>$owner('map_answer',$popup+['sdp'=>$otherAnswer]),409);
reject_camera(fn()=>$holder('map_offer',$otherPopup+['sdp'=>$otherOffer]),409);
reject_camera(fn()=>$holder('map_offer',$popup+['sdp'=>$otherAnswer]),422);
$holder('map_offer',$popup+['sdp'=>$otherOffer]);
check_camera($owner('map_status',$popup)['offer_sdp']===$otherOffer && $owner('status',$id)['offer_sdp']===$offer,
    'the map and private editor receive independent video-only signaling');
$owner('answer',$id+['sdp'=>$answer]);
$owner('map_answer',$popup+['sdp'=>$otherAnswer]);
$info=$holder('status',$beat);
check_camera($info['map_viewer']['answer_sdp']===$otherAnswer && $info['answer_sdp']===$answer,
    'the same consented track can serve both scoped receivers without replacing their answers');
$chatViewer=$otherPopup;
$chatOffer=str_replace('SAVPF 96','SAVPF 98',$offer);
$chatAnswer=str_replace('sendonly','recvonly',$chatOffer);
check_camera($owner('chat_open',$chatViewer)['viewer_id']===$chatViewer['viewer_id']
    && $owner('chat_status',$popup)===null && $owner('map_status',$chatViewer)===null,
    'the originating Chat can open a third peer without consuming another surface’s slot');
reject_camera(fn()=>$owner('chat_open',$popup),409);
reject_camera(fn()=>$holder('chat_offer',$popup+['sdp'=>$chatOffer]),409);
$holder('chat_offer',$chatViewer+['sdp'=>$chatOffer]);
$owner('chat_answer',$chatViewer+['sdp'=>$chatAnswer]);
$all=$holder('status',$beat);
check_camera($all['answer_sdp']===$answer && $all['map_viewer']['answer_sdp']===$otherAnswer && $all['chat_viewer']['answer_sdp']===$chatAnswer,
    'Editor, Map and Chat keep distinct answers while consuming the same accepted source');
$owner('chat_close',$chatViewer);
check_camera($owner('chat_status',$chatViewer)===null && $owner('map_status',$popup)['offer_sdp']===$otherOffer
    && $owner('status',$id)['offer_sdp']===$offer, 'hiding the inline stream releases only the Chat viewer');
$chatReplacement=array_replace($chatViewer,['viewer_id'=>bin2hex(random_bytes(16))]);
$owner('chat_open',$chatReplacement);
reject_camera(fn()=>$owner('map_answer',$popup+['sdp'=>$answer]),409);
$owner('map_close',$popup);
check_camera($owner('map_status',$popup)===null && $owner('map_open',$popup)===null && $inventory()!==null
    && $owner('status',$id)['state']==='answered','closing only releases the map, and delayed reuse of a closed viewer is fenced');
check_camera($owner('map_open',$otherPopup)['viewer_id']===$otherPopup['viewer_id'],'a fresh popup can reopen the live source');
$owner('map_close',$popup);
check_camera($owner('map_status',$otherPopup)['viewer_id']===$otherPopup['viewer_id'],'a late close cannot release the replacement viewer');
vp3_phone_sql_v1($db,'UPDATE vp3_phone_camera_map_v1 SET source_seen=? WHERE session_id=?',[time()-VP3_PHONE_CAMERA_FRAME_LEASE_V1,$id['session_id']]);
check_camera($inventory()===null && $owner('map_status',$otherPopup)===null && $owner('chat_status',$chatReplacement)===null,'stale capture removes both private surface viewers even while the primary connection is healthy');
$holder('status',$beat);
$holder('status',array_replace($beat,['map_source_live'=>false]));
check_camera($inventory()===null,'a muted or stopped camera track immediately withdraws its map feed');
$holder('status',$beat);
$owner('stop',$id);
check_camera(!$db->query('SELECT COUNT(*) FROM vp3_phone_camera_map_v1')->fetchColumn() && !$db->query('SELECT COUNT(*) FROM vp3_phone_camera_viewers_v1')->fetchColumn() && $inventory()===null,
    'ending the parent camera wipes Map and Chat signaling and the private live marker');

// Modern peers can recover independently under the original grant. No page
// can replay a prior answer or take over another page's signaling slot.
$cam=$owner('request',$device);
$id=['session_id'=>$cam['session_id']];
$beat=$id+['heartbeat'=>true,'map_source_live'=>true];
$source=['source_key'=>bin2hex(random_bytes(16))];
$holder('start',$id);
$ids=[];
foreach (['editor','map','chat'] as $surface) {
    $prefix=$surface==='editor'?'':$surface.'_';
    $slot=$id;
    if ($prefix!=='') {
        $holder('status',$beat);
        $slot+=$device+['viewer_id'=>bin2hex(random_bytes(16))];
        $owner($prefix.'open',$slot);
    }
    $asSource=fn($fields)=>$holder($prefix.'offer',$slot+$fields);
    $read=fn($fields=[])=>$owner($prefix.'status',$slot+$fields);
    $asReceiver=fn($fields)=>$owner($prefix.'answer',$slot+$fields);
    $receiver=['receiver_key'=>bin2hex(random_bytes(16))];
    $asSource($source+['sdp'=>$offer]);
    $first=$read();
    $ref=$first['offer_id'];
    check_camera(strlen($ref)===64 && $first['offer_sdp']===$offer && !$first['recoverable'],
        "$surface receives only the clean video description");
    $replace=$source+['sdp'=>$otherOffer,'replace_offer'=>$ref];
    reject_camera(fn()=>$asSource($replace),409);
    $reply=$receiver+['sdp'=>$answer,'offer_id'=>$ref];
    $accepted=$asReceiver($reply);
    $asReceiver($reply);
    check_camera($accepted['recoverable'] && $accepted['session_id']===$id['session_id'],"$surface binds its page once");
    reject_camera(fn()=>$read(['refresh_offer'=>$ref,'receiver_key'=>bin2hex(random_bytes(16))]),409);
    $read($receiver+['refresh_offer'=>$ref]);
    $status=$holder('status',$beat);
    $view=$prefix===''?$status:$status[$prefix.'viewer'];
    check_camera($view['refresh_requested'] && $view['answer_sdp']===$answer,"$surface asks the original holder to refresh");
    reject_camera(fn()=>$asSource(['source_key'=>bin2hex(random_bytes(16))]+$replace),409);
    reject_camera(fn()=>$asSource(['replace_offer'=>str_repeat('0',64)]+$replace),409);
    $asSource($replace);
    $next=$read();
    $asSource($replace);
    $ids[$surface]=$next['offer_id'];
    check_camera($next['awaiting_answer'] && $next['offer_id']!==$ref && $read()['offer_id']===$next['offer_id']
        && $next['offer_sdp']===$otherOffer,"$surface advances exactly once after an interrupted acknowledgement");
    reject_camera(fn()=>$asReceiver($reply),409);
    reject_camera(fn()=>$asReceiver(['sdp'=>$otherAnswer]),409);
    $approved=['offer_id'=>$next['offer_id'],'sdp'=>$otherAnswer];
    reject_camera(fn()=>$asReceiver($approved+['receiver_key'=>bin2hex(random_bytes(16))]),409);
    $asReceiver($approved+$receiver);
    $status=$holder('status',$beat);
    $view=$prefix===''?$status:$status[$prefix.'viewer'];
    check_camera(!isset($view['refresh_requested']) && $view['answer_sdp']===$otherAnswer
        && $view['offer_id']===$next['offer_id'] && $status['session_id']===$id['session_id'],
        "$surface restores only the approved new answer on the original grant");
}
check_camera($status['offer_id']===$ids['editor'] && $status['map_viewer']['offer_id']===$ids['map']
    && $status['chat_viewer']['offer_id']===$ids['chat'],'the three receivers remain independently bound');
$holder('stop',$id);
check_camera(!$db->query('SELECT COUNT(*) FROM vp3_phone_camera_viewers_v1')->fetchColumn()
    && !$db->query('SELECT COUNT(*) FROM vp3_phone_camera_sessions_v1 WHERE offer_sdp IS NOT NULL OR answer_sdp IS NOT NULL')->fetchColumn(),
    'Stop erases all negotiation data including page bindings');
