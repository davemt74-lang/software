<?php
declare(strict_types=1);

// Use an isolated schema with the same disposable MySQL service as connection_lifecycle.php.
if (PHP_SAPI !== 'cli') exit;
ini_set('zend.exception_ignore_args','1');
$dsn = getenv('VP3_CONNECTION_MYSQL_DSN');
if (!$dsn || !str_starts_with($dsn,'mysql:')) {
    throw new RuntimeException('Run with the disposable VP3_CONNECTION_MYSQL_DSN fixture.');
}
$pdo = new PDO($dsn,getenv('VP3_CONNECTION_MYSQL_USER') ?: 'root',(string)getenv('VP3_CONNECTION_MYSQL_PASSWORD'),[
    PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION, PDO::ATTR_EMULATE_PREPARES=>false,
    PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC,
]);
$database = 'hs_grant_test_' . bin2hex(random_bytes(8));
$pdo->exec("CREATE DATABASE $database");
register_shutdown_function(static fn() => $pdo->exec("DROP DATABASE $database"));
$pdo->exec("USE $database");
function db(): PDO { return $GLOBALS['pdo']; }
function table_exists(string $name): bool {
    $query = db()->prepare('SELECT 1 FROM INFORMATION_SCHEMA.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=?');
    $query->execute([$name]);
    return (bool)$query->fetchColumn();
}
function column_exists(string $name,string $column): bool {
    $query = db()->prepare('SELECT 1 FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=? AND COLUMN_NAME=?');
    $query->execute([$name,$column]);
    return (bool)$query->fetchColumn();
}
function check(bool $ok,string $message): void { if (!$ok) throw new LogicException($message); }
function denied(callable $action,string $message): void {
    try { $action(); } catch (RuntimeException|InvalidArgumentException $e) {
        check(str_contains($e->getMessage(),$message),'Unexpected refusal: '.$e->getMessage());
        return;
    }
    throw new LogicException('Expected refusal: '.$message);
}
function url(string $path): string {return $GLOBALS['origin'].$path;}
function homeserver_vp3_ensure_schema(PDO $pdo): void {}
function homeserver_vp3_encrypt(string $value): string {return 'fixture-opaque';}
function homeserver_vp3_decrypt(string $value,bool $readOnly=false): string {return $value;}
function homeserver_vp3_status(int $userId,bool $force): array {
    return ['transport'=>'custom_websocket','connected'=>true,'paired'=>true,'device_id'=>'fixture-a'];
}
function homeserver_vp3_remote_operation(string $relay,string $operation,array $payload,string $home): array {
    global $onDelivery,$sent,$kind,$auth;
    check(!db()->inTransaction(),'Network call retained an open database transaction');
    check($home==='home-a' && $relay==='relay-a','Wrong route');
    check($operation===($kind==='scheduling'?'vp3.connector.configure':'vp3.commerce.connector.configure'),'Wrong operation');
    $sent[]=$payload['token'];
    check($auth($payload['token'])===null,'Credential used before activation');
    $callback=$onDelivery;
    $onDelivery=null;
    $override=$callback ? $callback() : [];
    return ['payload'=>($override ?? []) + ['configured'=>true,'pairing_bound'=>true,'cloud_version'=>'v6.20',
        'contract_sha256'=>VP3_COMMERCE_AGENT_SHA256,'capabilities'=>array_reverse($payload['capabilities'])]];
}

const VP3_HOMESERVER_RELEASE_VERSION='2.2';
require_once __DIR__.'/../includes/homeserver-scheduling-connector-v620.php';
require_once __DIR__.'/../includes/homeserver-commerce-agent-v1000.php';
require_once __DIR__.'/../includes/agent-scheduling-v430.php';
require_once __DIR__.'/../includes/homeserver-https-relay-v1300.php';

$pdo->exec('CREATE TABLE users(id INT UNSIGNED PRIMARY KEY,is_active TINYINT DEFAULT 1) ENGINE=InnoDB');
$pdo->exec('CREATE TABLE user_agents(id BIGINT UNSIGNED PRIMARY KEY) ENGINE=InnoDB');
$pdo->exec('INSERT INTO users(id) VALUES(1),(2)');
$pdo->exec('CREATE TABLE homeserver_connections(user_id INT UNSIGNED PRIMARY KEY, device_id VARCHAR(100),status VARCHAR(20),
    relay_token_enc TEXT,homeserver_token_enc TEXT,installed_version VARCHAR(64),last_seen_at DATETIME,last_checked_at DATETIME,
    last_error TEXT,capabilities_json TEXT) ENGINE=InnoDB');
$pdo->exec("INSERT INTO homeserver_connections(user_id,device_id,status,relay_token_enc,homeserver_token_enc)
    VALUES(1,'fixture-a','paired','relay-a','home-a'),(2,'hs-bbbbbbbbbbbbbbbbbbbbbbbb','paired',NULL,'home-b')");
$connections=$pdo->query('SELECT * FROM homeserver_connections ORDER BY user_id')->fetchAll();
homeserver_https_v1300_ensure_schema($pdo);
$sessionSecret=bin2hex(random_bytes(32));
$pdo->prepare("INSERT INTO homeserver_https_sessions(user_id,device_id,status,session_token_hash,last_seen_at)
    VALUES(2,'hs-bbbbbbbbbbbbbbbbbbbbbbbb','active',?,UTC_TIMESTAMP())")->execute([hash('sha256',$sessionSecret)]);
for ($i=0;$i<2;$i++) {
    homeserver_scheduling_v620_ensure_schema($pdo);
    homeserver_commerce_agent_v1000_ensure_schema($pdo);
    check(homeserver_scheduling_v620_schema_ready() && homeserver_commerce_agent_v1000_schema_ready(),'Schema missing');
}
$onDelivery=null;
$origin='https://fixture.invalid';
foreach (['scheduling'=>'homeserver_scheduling_v620','commerce'=>'homeserver_commerce_agent_v1000'] as $kind=>$prefix) {
    $sent=[];
    $setup=$prefix.'_provision';
    $auth=$prefix.'_authenticate';
    $revoke=$prefix.'_revoke';
    $status=$prefix.($kind==='scheduling'?'_connector_status':'_status');
    $table=homeserver_grant_r7_table($kind);
    denied(fn()=>$setup(2),'does not support');
    check($status(2)['blocker']==='unsupported_transport' && !$sent,'Unsupported route was used');
    $origin='http://fixture.invalid';
    denied(fn()=>$setup(1),'requires HTTPS');
    check(!(int)$pdo->query("SELECT COUNT(*) FROM $table")->fetchColumn(),'Credential was minted without a valid route');
    $origin='https://fixture.invalid';
    $pdo->prepare("INSERT INTO $table(user_id,token_hash,token_enc,status,provisioned_at) VALUES(1,?,'fixture','active',NOW())")
        ->execute([hash('sha256','unbound')]);
    check($auth('unbound')===null,'Legacy unbound grant allowed');
    $history=[];
    $onDelivery=fn()=>$revoke(1);
    denied(fn()=>$setup(1),'did not complete');
    $history[]=$status(1)['grant_revision'];
    check($auth(end($sent))===null && $status(1)['blocker']==='revoked','Late success activated revoked token');
    foreach ([false,true] as $lateFailure) {
        $onDelivery=static function () use ($setup,$lateFailure) {
            $setup(1,true);
            if ($lateFailure) throw new RuntimeException('Delayed setup failure');
        };
        denied(fn()=>$setup(1,true),'did not complete');
        $history[]=$status(1)['grant_revision'];
        $active=end($sent);
        check($auth($active)===1 && $auth(prev($sent))===null,'Late response changed replacement token');
        check($setup(1)['grant_revision']===end($history),'Replayed setup changed current grant');
    }
    $pdo->exec("CREATE TRIGGER block_disable BEFORE UPDATE ON $table FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='simulated revoke failure'");
    denied(fn()=>$revoke(1),'simulated revoke failure');
    $history[]=$status(1)['grant_revision'];
    check($auth($active)===null && $status(1)['blocker']==='revocation_unconfirmed','Uncertain revoke did not deny requests');
    denied(fn()=>$setup(1,true),'access changed');
    $pdo->exec('DROP TRIGGER block_disable');
    $revoke(1);
    $history[]=$setup(1)['grant_revision'];
    $formerlyActive=end($sent);
    $pdo->exec("CREATE TRIGGER block_marker BEFORE UPDATE ON homeserver_connector_grants FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='simulated marker failure'");
    denied(fn()=>$revoke(1),'simulated marker failure');
    $pdo->exec('DROP TRIGGER block_marker');
    check($auth($formerlyActive)===null && $status(1)['blocker']==='revocation_unconfirmed','Fallback revocation failed');
    denied(fn()=>$setup(1,true),'access changed');
    $revoke(1);
    $history[]=$setup(1)['grant_revision'];
    $tokens[$kind]=end($sent);
    check($auth($active)===null && $auth($tokens[$kind])===1,'Failed revoke reconciliation');
    check($history===[2,4,6,7,9,11],'Unexpected revision history');
    check(!str_contains(json_encode($status(1)),substr(end($sent),0,12)),'Credential leaked in status');
    echo "PASS $kind unsupported route, late success and failure, failed revoke and reconciliation, revisions ".implode(',',$history)."\n";

    $pdo->exec('UPDATE users SET is_active=0 WHERE id=1');
    check($auth($tokens[$kind])===null && $status(1)['blocker']==='account_inactive','Inactive account retained reverse access');
    denied(fn()=>$setup(1,true),'access is disabled');
    $pdo->exec('UPDATE users SET is_active=1 WHERE id=1');
    $onDelivery=static function() use ($pdo) { $pdo->exec('UPDATE users SET is_active=0 WHERE id=1'); };
    denied(fn()=>$setup(1,true),'did not complete');
    $pdo->exec('UPDATE users SET is_active=1 WHERE id=1');
    check($auth(end($sent))===null && $auth($tokens[$kind])===null,'Setup completed after account deactivation');
    foreach ([['capabilities'=>['overview']],['pairing_bound'=>false],['cloud_version'=>'old','contract_sha256'=>'wrong']] as $override) {
        $onDelivery=static fn()=>$override;
        denied(fn()=>$setup(1,true),'did not complete');
        check(!$status(1)['configured'] && $auth(end($sent))===null,'Disabled or incompatible capabilities activated a token');
    }
    $onDelivery=static function() use ($pdo,$revoke) {
        $pdo->exec("CREATE TRIGGER block_marker BEFORE UPDATE ON homeserver_connector_grants FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='marker unavailable'");
        denied(fn()=>$revoke(1),'marker unavailable');
        $pdo->exec('DROP TRIGGER block_marker');
    };
    denied(fn()=>$setup(1,true),'did not complete');
    check($status(1)['blocker']==='revocation_unconfirmed' && $auth(end($sent))===null,'Late setup hid a failed revocation');
    denied(fn()=>$setup(1,true),'access changed');
    $revoke(1);
    $setup(1);
    $tokens[$kind]=end($sent);
    check($auth($tokens[$kind])===1,'Explicit setup after confirmed revocation failed');
    echo "PASS $kind inactive owner, disabled capability, incompatible contract and revocation during setup\n";
}
check($connections===$pdo->query('SELECT * FROM homeserver_connections ORDER BY user_id')->fetchAll(),'Connector modified a saved connection');
check(!(int)$pdo->query('SELECT COUNT(*) FROM homeserver_https_requests')->fetchColumn(),'Reverse credential entered relay queue');
check(homeserver_commerce_agent_v1000_authenticate($tokens['scheduling'])===null,'Scheduling token authorized commerce');

agent_scheduling_ensure_schema_v430($pdo);
$pdo->exec("INSERT INTO agent_scheduling_schedules(id,owner_user_id,slug) VALUES(1,1,'test')");
$pdo->exec("INSERT INTO agent_scheduling_event_types(id,schedule_id,slug,title) VALUES(1,1,'test','Fixture')");
$pdo->exec('INSERT INTO agent_scheduling_availability(schedule_id,weekday,start_minute,end_minute)
    VALUES(1,0,0,1440),(1,1,0,1440),(1,2,0,1440),(1,3,0,1440),(1,4,0,1440),(1,5,0,1440),(1,6,0,1440)');
$args=['event_type_id'=>1,'guest_name'=>'Fixture','guest_email'=>'fixture@example.invalid','start_at_utc'=>gmdate('Y-m-d 10:00:00',time()+172800)];
$book=static fn(array $input,string $key)=>homeserver_scheduling_v620_execute(1,'booking.create',$input,$key,$tokens['scheduling']);
$lookup=static fn(array $input,string $key)=>homeserver_scheduling_v620_execute(1,'receipt.lookup',
    ['operation'=>'booking.create','arguments'=>$input],$key,$tokens['scheduling']);
check($lookup($args,'missing')===['state'=>'review_required'],'Lookup created a booking or disclosed a stale result');
denied(fn()=>homeserver_scheduling_v620_execute(1,'receipt.lookup',['operation'=>'overview','arguments'=>[]],
    'missing',$tokens['scheduling']),'original arguments');
denied(fn()=>homeserver_scheduling_v620_execute(1,'receipt.lookup',['operation'=>'booking.create','arguments'=>$args,'extra'=>'x'],
    'missing',$tokens['scheduling']),'original arguments');
denied(fn()=>homeserver_scheduling_v620_execute(2,'receipt.lookup',['operation'=>'booking.create','arguments'=>$args],
    'missing',$tokens['scheduling']),'access changed');
check(!(int)$pdo->query('SELECT COUNT(*) FROM homeserver_scheduling_idempotency')->fetchColumn(),'Missing lookup reserved an action');
foreach([[1],true,1.25,'1xyz',0,'999999999999999999999'] as $badId){
    denied(fn()=>homeserver_scheduling_v620_execute(1,'booking.cancel',['booking_id'=>$badId],
        'wrong-booking',$tokens['scheduling']),'booking_id');
    denied(fn()=>$book(['event_type_id'=>$badId]+$args,'wrong-event'),'event_type_id');
    denied(fn()=>homeserver_scheduling_v620_execute(1,'team.booking.cancel',['booking_id'=>1,'pool_id'=>$badId],
        'wrong-pool',$tokens['scheduling']),'pool_id');
}
denied(fn()=>$book(['target_id'=>2]+$args,'two-events'),'event_type_id');
check(!(int)$pdo->query('SELECT COUNT(*) FROM homeserver_scheduling_idempotency')->fetchColumn(),'Invalid IDs reserved a booking');
echo "PASS malformed and conflicting booking, event and pool IDs rejected before reservation\n";
$receipt=$book($args,'first');
check($lookup($args,'first')===['state'=>'confirmed','receipt'=>$receipt],'Read-only lookup failed');
denied(fn()=>$lookup(['guest_name'=>'Changed']+$args,'first'),'different scheduling request');
check($book(array_reverse($args,true),'first')===$receipt,'Receipt was not replayed');
denied(fn()=>$book(['guest_name'=>'Different']+$args,'first'),'different scheduling request');
denied(fn()=>homeserver_scheduling_v620_execute(1,'booking.cancel',['booking_id'=>1],'FIRST',$tokens['scheduling']),'different scheduling request');
check((int)$pdo->query('SELECT COUNT(*) FROM agent_scheduling_bookings')->fetchColumn()===1,'Duplicate booking');
$stored=json_decode($pdo->query("SELECT response_json FROM homeserver_scheduling_idempotency WHERE idempotency_key='first'")->fetchColumn(),true);
check($stored['booking']===$receipt['booking'] && !isset($receipt['request_digest']),'Receipt shape changed or internal metadata exposed');
echo 'PASS replayed booking receipt '.(int)$receipt['booking']['booking_id']." exactly once\n";
$pdo->exec("CREATE TRIGGER lose_receipt BEFORE UPDATE ON homeserver_scheduling_idempotency FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='receipt failure'");
$originalArgs=$args;
$args['start_at_utc']=gmdate('Y-m-d 11:00:00',time()+172800);
denied(fn()=>$book($args,'second'),'receipt failure');
$pdo->exec('DROP TRIGGER lose_receipt');
check($lookup($args,'second')===['state'=>'review_required'],'Ambiguous receipt retried or returned success');
denied(fn()=>$book(['guest_name'=>'Changed']+$args,'second'),'different scheduling request');
denied(fn()=>$book($args,'second'),'original scheduling action');
check((int)$pdo->query('SELECT COUNT(*) FROM agent_scheduling_bookings')->fetchColumn()===2,'Lost receipt dispatched twice');
$pending=json_decode($pdo->query("SELECT response_json FROM homeserver_scheduling_idempotency WHERE idempotency_key='second'")->fetchColumn(),true);
check($pending['intent']['actor']===1&&$pending['intent']['expected_revision']>0&&
    $pending['intent']['operation']==='booking.create'&&isset($pending['intent']['fingerprint']),'Incomplete durable intent');
check(($pending['pending']??false)===true,'An older worker could retry an interrupted receipt');
$pdo->exec('ALTER TABLE homeserver_scheduling_idempotency ADD INDEX fallback_owner (user_id), DROP INDEX uq_hs_sched_idempotency');
check(!homeserver_scheduling_v620_schema_ready() && homeserver_commerce_agent_v1000_schema_ready(),'Missing uniqueness did not isolate scheduling');
check(homeserver_scheduling_v620_connector_status(1)['blocker']==='connector_upgrade_required' &&
    homeserver_commerce_agent_v1000_status(1)['configured'],'Disabled scheduling reported active access or blocked commerce');
denied(fn()=>homeserver_scheduling_v620_provision(1,true),'requires an upgrade');
denied(fn()=>$book($args,'unsafe'),'access changed');
$pdo->exec('ALTER TABLE homeserver_scheduling_idempotency ADD UNIQUE KEY uq_hs_sched_idempotency (user_id,operation,idempotency_key)');
check(homeserver_scheduling_v620_authenticate($tokens['scheduling'])===1,'Schema repair unexpectedly modified grant');
// A pre-upgrade request can hold its narrower lock before writing a receipt.
// A timed-out new request must release the owner lock and leave no new intent.
$priorWorker=new PDO($dsn,getenv('VP3_CONNECTION_MYSQL_USER') ?: 'root',(string)getenv('VP3_CONNECTION_MYSQL_PASSWORD'));
$legacyLock='vp3_hs_sched_'.substr(hash('sha256','1|booking.create|legacy-in-flight'),0,48);
$ownerLock='vp3_hs_sched_'.substr(hash('sha256','1'),0,48);
check((int)$priorWorker->query("SELECT GET_LOCK('$legacyLock',0)")->fetchColumn()===1,'Could not exercise concurrent legacy request');
denied(fn()=>$book($args,'legacy-in-flight'),'already in progress');
check((int)$priorWorker->query("SELECT IS_FREE_LOCK('$ownerLock')")->fetchColumn()===1,'Failed admission leaked owner lock');
$priorWorker->query("SELECT RELEASE_LOCK('$legacyLock')")->fetchColumn();
check(!(int)$pdo->query("SELECT COUNT(*) FROM homeserver_scheduling_idempotency WHERE idempotency_key='legacy-in-flight'")->fetchColumn(),
    'Competing request reserved an action before acquiring the legacy lock');
$kind='scheduling';
$auth='homeserver_scheduling_v620_authenticate';
homeserver_scheduling_v620_provision(1,true);
$replacement=end($sent);
denied(fn()=>$lookup($originalArgs,'first'),'access changed');
check(homeserver_scheduling_v620_execute(1,'receipt.lookup',['operation'=>'booking.create','arguments'=>$originalArgs],
    'first',$replacement)===['state'=>'review_required'],'Replacement grant retrieved an earlier receipt');
denied(fn()=>homeserver_scheduling_v620_execute(1,'booking.create',$originalArgs,'first',$replacement),'original scheduling action');
check((int)$pdo->query('SELECT COUNT(*) FROM agent_scheduling_bookings')->fetchColumn()===2,'Grant rotation replayed a booking');
echo "PASS earlier worker in flight, admission lock release and replacement grant receipt isolation\n";
// A reschedule creates a new booking ID. Only its originating booking may
// identify the original request, including when recovering a lost response.
$moves=0;
$move=static function(string $key,int $old,bool $lookup=false) use ($pdo,$replacement,&$moves) {
    return homeserver_intent_r7_run($pdo,1,'scheduling','booking.reschedule',$key,
        ['booking_id'=>42],$lookup,
        static function() use (&$moves,$old): array {
            ++$moves;
            return ['booking'=>['booking_id'=>43],'rescheduled_from_id'=>$old,'private'=>'hidden'];
        },static fn()=>homeserver_scheduling_v620_authenticate($replacement)===1);
};
$newBooking=['booking'=>['booking_id'=>43],'rescheduled_from_id'=>42];
check($move('moved',42)===$newBooking && $move('moved',42,true)===['state'=>'confirmed','receipt'=>$newBooking],
      'Reschedule lost predecessor, disclosed internal fields or repeated');
denied(fn()=>$move('wrong-origin',41),'original scheduling action');
check($move('wrong-origin',42,true)===['state'=>'review_required'] && $moves===2,'Wrong predecessor confirmed a move');
$pdo->beginTransaction();
denied(fn()=>$move('nested',42),'independent action receipt');
$pdo->rollBack();
check($moves===2,'Reservation within an outer transaction reached dispatch');
echo "PASS reschedule receipt binds the original ID, preserves the replacement and rejects nested transactions\n";

$applied=0;
$fulfill=static function(string $key,string $status,bool $interrupt=false) use ($pdo,&$applied,$tokens) {
    return homeserver_intent_r7_run($pdo,1,'commerce','vp3.commerce.fulfillment.update',$key,
        ['order_id'=>'10','status'=>$status],false,
        static function() use (&$applied,$interrupt): array {
            $applied++;
            if($interrupt)throw new RuntimeException('dropped response');
            return ['order'=>['order_id'=>'10']];
        },static fn()=>homeserver_commerce_agent_v1000_authenticate($tokens['commerce'])===1);
};
check($fulfill('ok','fulfilled')===$fulfill('ok','fulfilled')&&$applied===1,'Fulfillment repeated');
denied(fn()=>$fulfill('ok','processing'),'different commerce request');
denied(fn()=>$fulfill('interrupted','fulfilled',true),'dropped response');
denied(fn()=>$fulfill('interrupted','fulfilled'),'original commerce action');
check($applied===2,'Lost provider response triggered a second fulfillment');
echo "PASS actor, revision, payload binding, receipt lookup and interrupted fulfillment hold\n";
$pdo->exec("UPDATE homeserver_connections SET homeserver_token_enc='replacement' WHERE user_id=1");
check(homeserver_scheduling_v620_authenticate($replacement)===null
    && homeserver_commerce_agent_v1000_authenticate($tokens['commerce'])===null,'Old connection retained connector grants');
denied(fn()=>$book($args,'first'),'access changed');
echo "PASS lost receipt blocks duplicate dispatch, changed connection denies stale grants\n";

$session=homeserver_https_v1300_authenticate($sessionSecret,'hs-bbbbbbbbbbbbbbbbbbbbbbbb');
$id=homeserver_https_v1300_queue(2,'agent.chat',['message'=>'fixture']);
$delivery=homeserver_https_v1300_poll($session,[]);
check($delivery['requests'][0]['operation']==='agent.chat' && $delivery['requests'][0]['bearer_token']==='home-b','Saved Chat route unavailable');
homeserver_https_v1300_poll($session,['results'=>[['request_id'=>$id,'ok'=>true,'status'=>200,'payload'=>['reply'=>'fixture']]]]);
check(homeserver_https_v1300_wait($id)['reply']==='fixture','Chat response unavailable');
echo "PASS existing HTTPS session completes a synthetic agent.chat round trip\n";

// Replay the exact decision over a fresh DB handle. Alter the fixture's DB
// timestamps to cover the relay timeline without sleeping between transitions.
function decisionRequest(string $key): string {
    return homeserver_https_v1300_queue(2,'action.approve',['request_id'=>$key]);
}
function decisionResult(string $publicId,string $key): array {
    return ['request_id'=>$publicId,'ok'=>true,'status'=>200,'payload'=>['request'=>['id'=>$key,'status'=>'executed']]];
}
$last=$pdo->prepare('UPDATE homeserver_https_sessions SET last_seen_at=DATE_SUB(UTC_TIMESTAMP(),INTERVAL ? SECOND) WHERE user_id=2');
$age=$pdo->prepare('UPDATE homeserver_https_requests SET created_at=DATE_SUB(UTC_TIMESTAMP(),INTERVAL ? SECOND),
    expires_at=DATE_ADD(UTC_TIMESTAMP(),INTERVAL ? SECOND) WHERE public_id=?');
foreach ([24,28,120] as $second){
    $request="appointment-$second";
    $id=decisionRequest($request);
    foreach([[],['approval_deadline_r7'=>1]] as $old){
        check(!homeserver_https_v1300_poll($session,$old)['requests'],'Old worker accepted an expiring decision');
    }
    $batch=homeserver_https_v1300_poll($session,['approval_deadline_r7'=>true]);
    check(count($batch['requests'])===1&&$batch['requests'][0]['payload']===['request_id'=>$request],'Leaked approval metadata');
    $expires=$pdo->query('SELECT expires_at FROM homeserver_https_requests WHERE public_id='.$pdo->quote($id))->fetchColumn();
    check($batch['requests'][0]['expires_at']===strtotime($expires.' UTC'),'Decision expiry must preserve the queue deadline');
    check(!homeserver_https_v1300_poll($session,['approval_deadline_r7'=>true])['requests'],'Lost poll replayed a decision');
    $age->execute([$second,120-$second,$id]);
    $last->execute([$second]);
    $state=homeserver_decision_r7_receipt(2,$request);
    check($state['contact']==='stale'&&$state['state']===($second===120?'unknown':'waiting'),'Contact and expiry were conflated');
    check(homeserver_decision_r7_receipt(1,$request)['state']==='unverified','Foreign receipt was disclosed');
    $newPdo=new PDO($dsn,getenv('VP3_CONNECTION_MYSQL_USER') ?: 'root',(string)getenv('VP3_CONNECTION_MYSQL_PASSWORD'),[
        PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION, PDO::ATTR_EMULATE_PREPARES=>false,
        PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC,
    ]);
    $newPdo->exec("USE $database");
    $previous=$pdo;$pdo=$newPdo;
    $session=homeserver_https_v1300_authenticate($sessionSecret,'hs-bbbbbbbbbbbbbbbbbbbbbbbb');
    check(decisionRequest($request)===$id,'Restart allocated a second decision ID');
    denied(fn()=>homeserver_https_v1300_queue(2,'action.deny',['request_id'=>$request]),'existing decision');
    denied(fn()=>homeserver_https_v1300_queue(2,'action.approve',['request_id'=>$request,'text'=>'different']),'intent');
    $poll=homeserver_https_v1300_poll($session,['approval_deadline_r7'=>true,'results'=>[decisionResult($id,$request)]]);
    check(!$poll['requests'],'Reconnection repeated action');
    $state=homeserver_decision_r7_receipt(2,$request);
    check($state['contact']==='recent'&&$state['state']===($second===120?'unknown':'executed'),'Stale action reported success');
    if($second===120)denied(fn()=>homeserver_https_v1300_wait($id),'expired');
    else check(homeserver_https_v1300_wait($id)['request']['id']===$request,'Receipt ID mismatch');
    check((int)$pdo->query("SELECT COUNT(*) FROM homeserver_https_requests WHERE public_id=".$pdo->quote($id))->fetchColumn()===1,'Duplicate action');
    $pdo=$previous;
    echo "PASS $second seconds: lost poll, stale contact, reconnect and fresh database handle, one decision, ".$state['state']."\n";
}
$recover=static fn($actor,$request)=>['ok'=>true,'request'=>['id'=>$request,'status'=>'executed']];
check(homeserver_decision_r7_receipt(2,'appointment-120',$recover)['state']==='executed','Could not reconcile with fresh status');
check(homeserver_decision_r7_receipt(2,'appointment-120',static fn()=>['ok'=>true,'request'=>['id'=>'stale','status'=>'executed']])['state']==='unknown','Mismatched status confirmed');
$id=decisionRequest('early-reply');
$poll=homeserver_https_v1300_poll($session,['approval_deadline_r7'=>true,'results'=>[decisionResult($id,'early-reply')]]);
check(count($poll['requests'])===1&&homeserver_decision_r7_receipt(2,'early-reply')['state']==='waiting','Accepted before delivery');
homeserver_https_v1300_poll($session,['approval_deadline_r7'=>true,'results'=>[decisionResult($id,'wrong-id')]]);
denied(fn()=>homeserver_https_v1300_wait($id),'unconfirmed');
$id=decisionRequest('stale-authority');
$pdo->prepare('UPDATE homeserver_https_sessions SET session_token_hash=? WHERE user_id=2')->execute([hash('sha256',$sessionSecret.'-next')]);
$newSession=homeserver_https_v1300_session(2);
check(!homeserver_https_v1300_poll($newSession,['approval_deadline_r7'=>true])['requests'],'Delivered old decision to a replacement');
denied(fn()=>decisionRequest('stale-authority'),'existing decision');
check(homeserver_decision_r7_receipt(2,'appointment-24')['state']==='unverified','Replacement accessed previous result');
denied(fn()=>homeserver_https_v1300_wait(homeserver_decision_r7_id(2,'appointment-24')),'unconfirmed');
echo "PASS premature and mismatched receipts, restart with replaced authority and no prior action replay\n";

// A missing transient-context column never confers approval authority.
$pdo->exec('ALTER TABLE homeserver_https_requests DROP INDEX idx_homeserver_https_transient_expiry, DROP COLUMN transient_context');
$delivered=decisionRequest('approval-delivered');
check(count(homeserver_https_v1300_poll($newSession,['approval_deadline_r7'=>true])['requests'])===1,'Active legacy account could not dispatch its decision');
$queued=decisionRequest('approval-queued');
$ordinary=homeserver_https_v1300_queue(2,'agent.chat',['message'=>'ordinary']);
$pdo->exec('UPDATE users SET is_active=0 WHERE id=2');
$batch=homeserver_https_v1300_poll($newSession,['approval_deadline_r7'=>true,'results'=>[decisionResult($delivered,'approval-delivered')]]);
check(!isset($batch['requests'][0]['expires_at'])&&array_column($batch['requests'],'request_id')===[$ordinary],'Legacy account gate exposed a decision or altered ordinary delivery');
$pdo->exec('UPDATE users SET is_active=1 WHERE id=2');
denied(fn()=>homeserver_https_v1300_wait($queued),'expired');
denied(fn()=>homeserver_https_v1300_wait($delivered),'expired');
check(!homeserver_https_v1300_poll($newSession,['approval_deadline_r7'=>true])['requests'],'Restoring account activity repeated a prior decision');
echo "PASS missing transient migration, deactivated account, queued and delivered approvals expired, ordinary delivery unchanged\n";
