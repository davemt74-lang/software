<?php
declare(strict_types=1);
$GLOBALS['device_enabled']=true;$GLOBALS['device_allowed']=true;$GLOBALS['device_participant']=null;
function setting(string $key,mixed $default=null):mixed{return $key==='vp3_hardware_builds_enabled_v1'?($GLOBALS['device_enabled']?'1':'0'):$default;}
function has_permission(string $key,?array $user=null,bool $fresh=false):bool{return $GLOBALS['device_allowed']&&in_array($key,['account.access','chat.access'],true);}
function vp3_participant_scope_v1():?array{return $GLOBALS['device_participant'];}
require_once dirname(__DIR__).'/includes/hardware-device-http-v1.php';
require_once __DIR__.'/fixtures/hardware-device-data-v1.php';
$checks=0;$now=time();
function dc(bool $value,string $label):void{if(!$value)throw new RuntimeException($label);$GLOBALS['checks']++;}
function dr(string $reason,callable $work,string $label):void{
    try{$work();}catch(Throwable $error){dc($error instanceof Vp3DeviceExceptionV1&&$error->reason===$reason,$label.' ('.get_class($error).': '.$error->getMessage().')');return;}
    throw new RuntimeException($label.' was accepted');
}
$dsn=getenv('VP3_TEST_MYSQL_DSN')?:'';
$pdo=new PDO($dsn?:'sqlite::memory:',getenv('VP3_TEST_MYSQL_USER')?:null,getenv('VP3_TEST_MYSQL_PASS')?:null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
if($dsn){$pdo->setAttribute(PDO::ATTR_EMULATE_PREPARES,false);$database='device_'.bin2hex(random_bytes(6));$pdo->exec('CREATE DATABASE '.$database.' CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');register_shutdown_function(static fn()=>$pdo->exec('DROP DATABASE '.$database));$pdo->exec('USE '.$database);}
else $pdo->exec('PRAGMA foreign_keys=ON');
fixture_device_storage_v1($pdo);dc(!vp3_device_ready_v1($pdo),'Missing schema is detected without writes');
vp3_device_install_v1($pdo);vp3_device_install_v1($pdo);dc(vp3_device_ready_v1($pdo),'Repeated additive install succeeds');
$service=new Vp3DeviceServiceV1($pdo,static fn():int=>$GLOBALS['now']);
function dev(string $action,array $data=[],array $grant=[]):array{
 return $GLOBALS['service']->device(json_decode(json_encode(['protocol'=>'vp3.device.v1','action'=>$action]+$data),false,24,JSON_THROW_ON_ERROR),$grant['credential']??'',$grant['session_token']??'','127.0.0.1');
}
function own(string $action,array $data=[],int $owner=1):array{
 return $GLOBALS['service']->owner(['id'=>$owner],json_decode(json_encode(['action'=>$action,'owner_id'=>$owner]+$data),false,24,JSON_THROW_ON_ERROR));
}
function pairDevice(string $profile='audio-starter-v1',string $kind='simulated',?string $unit=null,int $owner=1):array{
 $verifier=bin2hex(random_bytes(32));$start=dev('pair_start',['verifier'=>$verifier,'profile'=>$profile,'kind'=>$kind]);
 $review=own('pair_review',['code'=>$start['code']],$owner)['pairing'];
 $approved=own('pair_approve',['code'=>$start['code'],'pairing_id'=>$review['id'],'profile'=>$review['profile'],'kind'=>$review['kind'],'name'=>'Office kit','unit_id'=>$unit],$owner)['device'];
 $request=vp3_hardware_store_uuid_v1();$exchange=['pairing_id'=>$start['pairing_id'],'verifier'=>$verifier,'request_id'=>$request];
 $grant=dev('pair_exchange',$exchange);$GLOBALS['last_pair']=[$start,$exchange];
 return $grant+['kind'=>$kind,'profile'=>$profile];
}
function openDevice(array $grant,?string $request=null):array{
 return dev('open',['device_id'=>$grant['device_id'],'installation_id'=>$grant['installation_id'],'boot_id'=>vp3_hardware_store_uuid_v1(),'request_id'=>$request??vp3_hardware_store_uuid_v1(),'policy_revision'=>$grant['policy_revision']],$grant)+$grant;
}
function envelope(array $grant,int $sequence,string $type='device.heartbeat',mixed $payload=null):array{
 return ['protocol'=>'vp3.device.v1','message_id'=>vp3_hardware_store_uuid_v1(),'device_id'=>$grant['device_id'],'installation_id'=>$grant['installation_id'],'session_id'=>$grant['session_id'],'message_type'=>$type,'sequence'=>$sequence,'timestamp'=>gmdate('Y-m-d\TH:i:s\Z',$GLOBALS['now']),'policy_revision'=>$grant['policy_revision'],'payload'=>$payload??new stdClass];
}
function sendEvent(array $grant,array $message):array{return dev('event',['message'=>$message],$grant);}
foreach(['{"a":1,"a":2}','{"payload":{"x":true,"x":false}}','{"a":1,"\u0061":2}'] as $raw)dr('INVALID_MESSAGE',fn()=>vp3_device_json_v1($raw),'Decoded duplicate JSON keys rejected');
foreach(['{"x":NaN}','{"x":Infinity}','{"x":"'.chr(255).'"}'] as $raw){try{vp3_device_json_v1($raw);throw new RuntimeException('Malformed JSON accepted');}catch(JsonException){$checks++;}}
dr('RESOURCE_LIMIT',fn()=>vp3_device_json_v1(str_repeat(' ',16385)),'Oversized control rejected');
dr('HTTPS_REQUIRED',fn()=>vp3_device_http_v1($pdo,'device','POST','{}',null,'',true,false),'HTTPS required');
dc(!vp3_device_transport_secure_v1(['HTTP_X_FORWARDED_PROTO'=>'https']),'Untrusted forwarded TLS cannot authorize secrets');
dr('AUTHENTICATION_REQUIRED',fn()=>vp3_device_http_v1($pdo,'owner','POST','{}'),'Owner session required');
dr('SESSION_CHANGED',fn()=>vp3_device_http_v1($pdo,'owner','POST','{}',['id'=>1],'test-csrf'),'Owner CSRF required');
dr('PERMISSION_DENIED',fn()=>vp3_device_http_v1($pdo,'owner','POST','{}',['id'=>1],'test-csrf',false),'Page owner binding required');
$a=pairDevice();$b=pairDevice('screen-camera-starter-v1');
dc($a['device_id']!==$b['device_id']&&$a['installation_id']!==$b['installation_id'],'Distinct devices and installations');
[$start,$exchange]=$GLOBALS['last_pair'];dc(dev('pair_exchange',$exchange)['credential']===$b['credential'],'Lost exchange response can recover only its exact credential receipt');
dr('REPLAY_REJECTED',fn()=>dev('pair_exchange',array_replace($exchange,['request_id'=>vp3_hardware_store_uuid_v1()])),'Consumed code cannot be exchanged with another request');
$a=openDevice($a);$b=openDevice($b);
$list=own('list')['devices'];dc(count($list)===2&&count(array_filter($list,fn($d)=>$d['state']==='connected'&&$d['kind']==='simulated'))===2,'Two genuine backend sessions visible and explicitly simulated');
$message=envelope($a,1);$receipt=sendEvent($a,$message);$duplicate=sendEvent($a,$message);
dc($receipt['event_id']===$duplicate['event_id']&&$duplicate['duplicate']===true,'Exact event retry preserves its original receipt');
dr('REPLAY_REJECTED',fn()=>sendEvent($a,array_replace($message,['timestamp'=>gmdate('Y-m-d\TH:i:s\Z',$now+1)])),'Changed payload cannot reuse message ID');
dr('REPLAY_REJECTED',fn()=>sendEvent($a,envelope($a,1)),'New message cannot replay an old sequence');
dr('PERMISSION_DENIED',fn()=>sendEvent($b,array_replace(envelope($b,1),['installation_id'=>$a['installation_id']])),'Another installation cannot claim event authority');
dr('SESSION_EXPIRED',fn()=>sendEvent($b,array_replace(envelope($b,1),['device_id'=>$a['device_id']])),'Device body cannot replace authenticated source');
$components=(object)['controller'=>(object)['state'=>'ready','measurements'=>(object)['uptime_seconds'=>20,'free_heap_bytes'=>100000]],'microphone'=>(object)['state'=>'unknown'],'speaker'=>(object)['state'=>'error','error_code'=>'codec_unavailable']];
$report=(object)['firmware_version'=>'0.1.0','sdk_version'=>'simulator-1','components'=>$components];
sendEvent($a,envelope($a,2,'device.state.report',$report));
$view=array_values(array_filter(own('list')['devices'],fn($r)=>$r['id']===$a['device_id']))[0];
dc($view['components'][0]['id']==='controller'&&$view['components'][0]['state']==='ready'&&!$view['physical_verified'],'Stable component IDs preserve reported versus physical evidence');
dc($view['components'][0]['measurements']['free_heap_bytes']===100000,'Typed component measurements round trip');
$bad=clone $report;$bad->components=(object)['camera'=>(object)['state'=>'ready']];
dr('INVALID_MESSAGE',fn()=>sendEvent($a,envelope($a,3,'device.state.report',$bad)),'Unsupported component rejected');
$bad=clone $report;$bad->components=(object)['controller'=>(object)['state'=>true]];
dr('INVALID_MESSAGE',fn()=>sendEvent($a,envelope($a,3,'device.state.report',$bad)),'Component state cannot become a boolean claim');
$test=own('test',['id'=>$a['device_id'],'request_id'=>vp3_hardware_store_uuid_v1(),'agent_id'=>0,'conversation_id'=>101]);
$commands=dev('poll',['device_id'=>$a['device_id'],'session_id'=>$a['session_id'],'policy_revision'=>$a['policy_revision']],$a)['commands'];
dc(count($commands)===1&&$commands[0]['type']==='announcement.deliver','Actual owner announcement reaches correct authenticated device');
$cmd=$commands[0];$ack=envelope($a,3,'announcement.acknowledge',(object)['command_id'=>$cmd['id'],'nonce'=>$cmd['nonce'],'result'=>'received']);
sendEvent($a,$ack);sendEvent($a,$ack);
dc((int)$pdo->query('SELECT COUNT(*) FROM chat_messages')->fetchColumn()===1,'Acknowledgement writes exactly one canonical private Chat receipt');
dc(str_contains((string)$pdo->query('SELECT message FROM chat_messages')->fetchColumn(),'Simulated device'),'Chat receipt does not present simulated hardware as physical evidence');
dr('COMMAND_EXPIRED',fn()=>sendEvent($b,envelope($b,1,'announcement.acknowledge',(object)['command_id'=>$cmd['id'],'nonce'=>$cmd['nonce'],'result'=>'received'])),'Another device cannot acknowledge this command');
$rotation=['device_id'=>$a['device_id'],'session_id'=>$a['session_id'],'policy_revision'=>$a['policy_revision'],'request_id'=>'rotation-request-123456','verifier'=>bin2hex(random_bytes(32))];
$old=$a;$new=dev('rotate',$rotation,$a);
dc($new['credential']!==$a['credential']&&$new['credential_generation']===2,'Credential rotation changes generation');
dc(dev('rotate',$rotation,$a)['credential']===$new['credential'],'Uncertain rotation response recovers only the exact bounded receipt');
dr('REPLAY_REJECTED',fn()=>dev('rotate',array_replace($rotation,['verifier'=>bin2hex(random_bytes(32))]),$a),'An old bearer and request ID cannot recover the new credential without its separate rotation verifier');
dr('AUTHENTICATION_REQUIRED',fn()=>openDevice($old),'Rotated old credential cannot open a session');
$a=openDevice(array_replace($a,$new));
$row=array_values(array_filter(own('list')['devices'],fn($r)=>$r['id']===$a['device_id']))[0];
own('revoke',['id'=>$a['device_id'],'expected_revision'=>$row['revision']]);
dr('AUTHENTICATION_REQUIRED',fn()=>openDevice($a),'Revoked credential cannot reconnect');
sendEvent($b,envelope($b,1));dc(count(array_filter(own('list')['devices'],fn($d)=>$d['id']===$b['device_id']&&$d['state']==='connected'))===1,'Revoking one kit leaves another kit operating');
dc(own('list',[],2)['devices']===[],'Another account cannot read these connections');
dr('NOT_FOUND',fn()=>own('events',['id'=>$b['device_id']],2),'Cross-owner events rejected');
$now+=91;$view=array_values(array_filter(own('list')['devices'],fn($r)=>$r['id']===$b['device_id']))[0];
dc($view['state']==='offline'&&!$view['components'][0]['fresh'],'Expired contact cannot remain healthy');
$GLOBALS['device_enabled']=false;dr('PERMISSION_DENIED',fn()=>dev('poll',['device_id'=>$b['device_id'],'session_id'=>$b['session_id'],'policy_revision'=>$b['policy_revision']],$b),'Feature withdrawal rejects device access');$GLOBALS['device_enabled']=true;
$GLOBALS['device_allowed']=false;dr('PERMISSION_DENIED',fn()=>own('list'),'Owner permission withdrawal rejects reads');$GLOBALS['device_allowed']=true;
$GLOBALS['device_participant']=['id'=>99];dr('PERMISSION_DENIED',fn()=>own('list'),'Participant context cannot manage owner devices');$GLOBALS['device_participant']=null;
vp3_device_install_v1($pdo);dc(count(own('list')['devices'])===2,'Populated upgrade preserves installations and history');
$pdo->exec('ALTER TABLE vp3_connected_devices_v1 RENAME COLUMN rotation_fingerprint TO incomplete_rotation_fingerprint');
dc(!vp3_device_ready_v1($pdo),'A partially upgraded schema fails closed without DDL');
$pdo->exec('ALTER TABLE vp3_connected_devices_v1 RENAME COLUMN incomplete_rotation_fingerprint TO rotation_fingerprint');
$GLOBALS['device_enabled']=false;
dr('PERMISSION_DENIED',fn()=>dev('pair_start',['profile'=>'audio-starter-v1','kind'=>'simulated','verifier'=>bin2hex(random_bytes(32))]),'Disabled feature blocks anonymous pairing allocation');$GLOBALS['device_enabled']=true;
$now+=301;
$unit1='10000000-0000-4000-8000-000000000001';$unit2='10000000-0000-4000-8000-000000000002';
$sim=pairDevice('audio-starter-v1','simulated',$unit1);
dc($service->forUnit(['id'=>1],$unit1)['state']==='not_paired','A simulator associated with a purchased unit never marks physical hardware connected');
dr('PURCHASE_REQUIRED',fn()=>pairDevice('audio-starter-v1','physical'),'Physical enrollment requires an owned purchase');
dr('REVIEW_CHANGED',fn()=>pairDevice('screen-camera-starter-v1','physical',$unit1),'Purchased profile cannot be replaced by another device profile');
$p1=openDevice(pairDevice('audio-starter-v1','physical',$unit1));$p2=openDevice(pairDevice('audio-starter-v1','physical',$unit2));
dc($p1['device_id']!==$p2['device_id']&&$service->forUnit(['id'=>1],$unit1)['id']===$p1['device_id'],'Two identical purchased kits retain independent physical installation identities');
dr('ALREADY_PAIRED',fn()=>pairDevice('audio-starter-v1','physical',$unit1),'An active physical installation cannot be silently replaced');
$now+=301; // Start the next rate window; no wall-clock sleeps.
$request=['device_id'=>$p1['device_id'],'installation_id'=>$p1['installation_id'],'boot_id'=>vp3_hardware_store_uuid_v1(),'request_id'=>vp3_hardware_store_uuid_v1(),'policy_revision'=>$p1['policy_revision']];
$opened=dev('open',$request,$p1);$p1=array_replace($p1,$opened);sendEvent($p1,envelope($p1,1));
$again=dev('open',$request,$p1);
dc($again['session_id']===$p1['session_id']&&$again['next_sequence']===2,'Exact uncertain open retry preserves session and sequence fence');
dr('REPLAY_REJECTED',fn()=>dev('open',array_replace($request,['boot_id'=>vp3_hardware_store_uuid_v1()]),$p1),'Open retry cannot change its original boot identity');
$future=envelope($p1,2);$future['timestamp']=gmdate('Y-m-d\TH:i:s\Z',$now+119);sendEvent($p1,$future);
dc($service->forUnit(['id'=>1],$unit1)['last_contact']===gmdate('c',$now),'Future device clock is clamped to server receipt time');
dr('INVALID_MESSAGE',fn()=>sendEvent($p1,array_replace(envelope($p1,3),['timestamp'=>gmdate('Y-m-d\TH:i:s\Z',$now+121)])),'Excessive future clock cannot extend health');
$testRequest=vp3_hardware_store_uuid_v1();own('test',['id'=>$p1['device_id'],'request_id'=>$testRequest,'agent_id'=>0,'conversation_id'=>101]);
own('test',['id'=>$p1['device_id'],'request_id'=>$testRequest,'agent_id'=>0,'conversation_id'=>101]);
$oldCommand=dev('poll',['device_id'=>$p1['device_id'],'session_id'=>$p1['session_id'],'policy_revision'=>$p1['policy_revision']],$p1)['commands'][0];
dc((int)$pdo->query("SELECT COUNT(*) FROM vp3_device_commands_v1 WHERE device_id='".$p1['device_id']."'")->fetchColumn()===1,'Uncertain owner test retry queues exactly one command');
$now+=61;
dr('COMMAND_EXPIRED',fn()=>sendEvent($p1,envelope($p1,3,'announcement.acknowledge',(object)['command_id'=>$oldCommand['id'],'nonce'=>$oldCommand['nonce'],'result'=>'received'])),'Late acknowledgement cannot report a successful current test');
$row=$service->forUnit(['id'=>1],$unit1);$perms=$row['permissions'];$perms['device.state.report']=false;
$badPerms=$perms;$badPerms['device.state.report']='false';
dr('INVALID_MESSAGE',fn()=>own('permissions',['id'=>$p1['device_id'],'expected_revision'=>$row['revision'],'permissions'=>(object)$badPerms]),'Text permission false cannot become an authority grant');
$changed=own('permissions',['id'=>$p1['device_id'],'expected_revision'=>$row['revision'],'permissions'=>(object)$perms])['device'];
dr('SESSION_EXPIRED',fn()=>sendEvent($p1,envelope($p1,3)),'Permission withdrawal immediately invalidates the old session');
dr('POLICY_CHANGED',fn()=>openDevice($p1),'Reconnect must use the newly approved policy revision');
$policy=dev('policy',['device_id'=>$p1['device_id'],'installation_id'=>$p1['installation_id']],$p1);$p1=openDevice(array_replace($p1,$policy));
dr('PERMISSION_DENIED',fn()=>sendEvent($p1,envelope($p1,1)),'Disabled readiness reporting cannot refresh contact');
sendEvent($p1,envelope($p1,1,'device.session.close'));dc($service->forUnit(['id'=>1],$unit1)['state']==='offline','Graceful close remains available after report permission withdrawal');
$row=$service->forUnit(['id'=>1],$unit1);$perms['device.state.report']=true;own('permissions',['id'=>$p1['device_id'],'expected_revision'=>$row['revision'],'permissions'=>(object)$perms]);
$p1=openDevice(array_replace($p1,dev('policy',['device_id'=>$p1['device_id'],'installation_id'=>$p1['installation_id']],$p1)));
sendEvent($p1,envelope($p1,1,'device.state.report',$report));$now+=89;sendEvent($p1,envelope($p1,2));$now+=2;
$view=$service->forUnit(['id'=>1],$unit1);
dc($view['state']==='connected'&&!$view['components'][0]['fresh']&&$view['components'][0]['state']==='unknown','Fresh heartbeat cannot keep old component reports green');
own('test',['id'=>$p1['device_id'],'request_id'=>vp3_hardware_store_uuid_v1(),'agent_id'=>0,'conversation_id'=>101]);
$command=dev('poll',['device_id'=>$p1['device_id'],'session_id'=>$p1['session_id'],'policy_revision'=>$p1['policy_revision']],$p1)['commands'][0];
$pdo->exec('UPDATE chat_conversations SET is_shared=1 WHERE id=101');$before=(int)$pdo->query('SELECT COUNT(*) FROM chat_messages')->fetchColumn();
try{sendEvent($p1,envelope($p1,3,'announcement.acknowledge',(object)['command_id'=>$command['id'],'nonce'=>$command['nonce'],'result'=>'received']));throw new RuntimeException('Shared receipt accepted');}catch(Vp3PrivateOwnerChatExceptionV1){$checks++;}
dc((int)$pdo->query('SELECT COUNT(*) FROM chat_messages')->fetchColumn()===$before,'Private Chat withdrawal rolls back acknowledgement and message insertion');
$pdo->exec('UPDATE chat_conversations SET is_shared=0 WHERE id=101');
$oldSession=$p1;$p1=openDevice($p1);
dr('SESSION_EXPIRED',fn()=>sendEvent($oldSession,envelope($oldSession,3)),'Fresh session fences a late event from a superseded session');
dr('COMMAND_EXPIRED',fn()=>sendEvent($p1,envelope($p1,1,'announcement.acknowledge',(object)['command_id'=>$command['id'],'nonce'=>$command['nonce'],'result'=>'received'])),'Old queued command cannot cross a new session');
$serialized=json_encode(own('list'));dc(!str_contains($serialized,'vp3kit_')&&!str_contains($serialized,'vp3sess_')&&!str_contains($serialized,'credential_hash')&&!str_contains($serialized,'verifier'),'Owner diagnostics never expose credentials, session secrets or pairing proofs');
$pdo->exec('UPDATE users SET is_active=0 WHERE id=1');dr('PERMISSION_DENIED',fn()=>dev('policy',['device_id'=>$p1['device_id'],'installation_id'=>$p1['installation_id']],$p1),'Deactivated owner blocks even valid device credentials');$pdo->exec('UPDATE users SET is_active=1 WHERE id=1');
$now+=301;
for($i=0;$i<20;$i++)dr('PAIRING_UNAVAILABLE',fn()=>own('pair_review',['code'=>'AAAA-BBBB-CCCC']),'Failed pairing guesses consume the committed owner rate budget');
dr('RESOURCE_LIMIT',fn()=>own('pair_review',['code'=>'AAAA-BBBB-CCCC']),'Pairing code guess rate is bounded across failed transactions');
// Read-only USB bridge provenance remains a claim; no new authority or DDL.
$p1=openDevice($p1);$seq=1;
$authority=['device_id'=>$p1['device_id'],'installation_id'=>$p1['installation_id'],'session_id'=>$p1['session_id'],'policy_revision'=>$p1['policy_revision']];
dc(dev('report_authority',$authority,$p1)['permissions']['device.state.report']===true,'Read-only authority check binds reporting permission and current session');
$superseded=$p1;$p1=openDevice($p1);
dr('SESSION_EXPIRED',fn()=>dev('report_authority',$authority,$superseded),'A superseded local reader cannot inspect its port using credential policy alone');
$authority['session_id']=$p1['session_id'];$pdo->prepare('UPDATE vp3_connected_devices_v1 SET session_until=? WHERE id=?')->execute([$now-1,$p1['device_id']]);
dr('SESSION_EXPIRED',fn()=>dev('report_authority',$authority,$p1),'Expired gateway session blocks a read-only authority check');
$p1=openDevice($p1);
$usb=(object)['firmware_version'=>'0.1.0','sdk_version'=>'vp3-homeserver-usb-diagnostics-1','source'=>'usb_driver','board_link'=>'connected',
    'components'=>(object)['controller'=>(object)['state'=>'ready'],'microphone'=>(object)['state'=>'unknown'],'speaker'=>(object)['state'=>'error','error_code'=>'driver_unavailable'],'power'=>(object)['state'=>'unknown']]];
sendEvent($p1,envelope($p1,$seq++,'device.state.report',$usb));$view=$service->forUnit(['id'=>1],$unit1);
dc($view['report_source']==='usb_driver'&&$view['board_link']==='connected'&&!$view['physical_verified'],'USB driver provenance cannot become physical verification');
dc($service->forUnit(['id'=>1],$unit2)['id']!==$view['id'],'USB readings retain exact purchased-unit installation identity');
foreach([['source',true],['source','physical_verified'],['source','simulation'],['board_link',true],['board_link','online']] as [$key,$value]){
    $bad=clone $usb;$bad->$key=$value;
    dr('INVALID_MESSAGE',fn()=>sendEvent($p1,envelope($p1,$seq,'device.state.report',$bad)),'Malformed or mismatched USB provenance rejected');
}
$bad=clone $usb;$bad->board_link='disconnected';
dr('INVALID_MESSAGE',fn()=>sendEvent($p1,envelope($p1,$seq,'device.state.report',$bad)),'USB disconnection cannot retain ready components');
$down=clone $usb;$down->board_link='disconnected';$down->firmware_version='unavailable';$down->components=(object)['controller'=>(object)['state'=>'unavailable','error_code'=>'usb_disconnected'],'speaker'=>(object)['state'=>'unknown']];
sendEvent($p1,envelope($p1,$seq++,'device.state.report',$down));$view=$service->forUnit(['id'=>1],$unit1);
dc($view['state']==='connected'&&$view['board_link']==='disconnected'&&!array_filter($view['components'],fn($c)=>$c['state']==='ready'),'Gateway contact stays separate from disconnected board readiness');
sendEvent($p1,envelope($p1,$seq++,'device.state.report',$usb));$now+=89;sendEvent($p1,envelope($p1,$seq++));$now+=2;$view=$service->forUnit(['id'=>1],$unit1);
dc($view['state']==='connected'&&$view['report_source']===null&&$view['board_link']==='unverified','Heartbeat cannot extend USB report provenance or board-link freshness');
$sim=openDevice($sim);$bad=clone $usb;
dr('INVALID_MESSAGE',fn()=>sendEvent($sim,envelope($sim,1,'device.state.report',$bad)),'Simulated installation cannot claim physical USB provenance');
$bad->source='simulation';
dr('INVALID_MESSAGE',fn()=>sendEvent($sim,envelope($sim,1,'device.state.report',$bad)),'Simulator cannot claim a connected physical board link');
echo 'HARDWARE_DEVICE_V1=PASS checks='.$checks.' engine='.$pdo->getAttribute(PDO::ATTR_DRIVER_NAME).PHP_EOL;
