<?php
declare(strict_types=1);
require_once dirname(__DIR__).'/includes/phone-tracking-chat-v1.php';
require_once dirname(__DIR__).'/includes/ai-settings.php';
function has_permission(string $permission,array $user): bool{return !empty($user['is_active']);}
function url(string $path): string{return '/vp3'.$path;}
function review_connect(string $dsn): PDO{
    $p=new PDO($dsn,getenv('VP3_TEST_MYSQL_USER')?:'root',(string)getenv('VP3_TEST_MYSQL_PASS'),[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC,PDO::ATTR_EMULATE_PREPARES=>false]);
    if($p->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql'){$p->exec('SET SESSION TRANSACTION ISOLATION LEVEL REPEATABLE READ');$p->exec('SET SESSION innodb_lock_wait_timeout=10');}else $p->exec('PRAGMA foreign_keys=ON');return $p;
}
function review_ok(bool $ok,string $label): void{if(!$ok)throw new LogicException($label);echo 'PASS '.$label.PHP_EOL;}
function review_reject(callable $run,int $code,string $label): void{
    try{$run();}catch(RuntimeException $e){if($e->getCode()===$code){review_ok(true,$label);return;}throw $e;}throw new LogicException($label.' accepted');
}
if(($argv[1]??'')==='--worker'){
    $input=json_decode((string)fgets(STDIN),true,512,JSON_THROW_ON_ERROR);define('STONEFELLOW_ROOT',$input['root']);$pdo=review_connect($input['dsn']);
    echo "READY\n";fflush(STDOUT);if(trim((string)fgets(STDIN))!=='GO')exit(2);
    try{$result=match($input['kind']){
        'upload'=>vp3_phone_media_chunk_v1($pdo,$input['token'],$input['fields'],base64_decode($input['bytes'],true)),
        'rough-cut'=>vp3_video_rough_cut_save_v1($pdo,1,$input['project_id'],$input['fields'],static fn(bool $lock)=>vp3_phone_account_v1($pdo,1,$lock)),
        default=>vp3_phone_media_review_owner_v1($pdo,1,$input['action'],$input['fields'],static fn()=>true),
    };
        echo json_encode(['ok'=>true,'result'=>$result],JSON_THROW_ON_ERROR).PHP_EOL;
    }catch(Throwable $e){echo json_encode(['ok'=>false,'code'=>$e->getCode(),'error'=>$e->getMessage()],JSON_THROW_ON_ERROR).PHP_EOL;}exit;
}
$mysql=($argv[1]??'')==='--mysql';$dsn='sqlite::memory:';
if($mysql){
    $serverDsn=(string)getenv('VP3_TEST_MYSQL_DSN');if(!str_starts_with($serverDsn,'mysql:'))throw new RuntimeException('VP3_TEST_MYSQL_DSN is required for this gate.');
    $server=review_connect($serverDsn);$database='vp3_media_review_'.bin2hex(random_bytes(6));$server->exec('CREATE DATABASE `'.$database.'` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');
    register_shutdown_function(static fn()=>$server->exec('DROP DATABASE IF EXISTS `'.$database.'`'));
    $dsn=rtrim((string)preg_replace('/;dbname=[^;]+/','',$serverDsn),';').';dbname='.$database;
}
define('STONEFELLOW_ROOT',sys_get_temp_dir().'/vp3-review-'.bin2hex(random_bytes(6)));
register_shutdown_function(static function(){if(!is_dir(STONEFELLOW_ROOT))return;foreach(new RecursiveIteratorIterator(new RecursiveDirectoryIterator(STONEFELLOW_ROOT,FilesystemIterator::SKIP_DOTS),RecursiveIteratorIterator::CHILD_FIRST) as $file){if($file->isDir())rmdir($file->getPathname());else unlink($file->getPathname());}rmdir(STONEFELLOW_ROOT);});
$pdo=review_connect($dsn);$engine=$mysql?' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci':'';$auto=$mysql?'BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY':'INTEGER PRIMARY KEY';
$pdo->exec('CREATE TABLE users(id INT UNSIGNED PRIMARY KEY,display_name VARCHAR(80),is_active INT)'.$engine);
$pdo->exec("INSERT INTO users VALUES(1,'Owner',1),(2,'Other owner',1)");
$pdo->exec('CREATE TABLE chat_conversations(id BIGINT UNSIGNED PRIMARY KEY,user_id INT UNSIGNED,user_agent_id INT UNSIGNED NULL,updated_at DATETIME NULL)'.$engine);
$pdo->exec('INSERT INTO chat_conversations VALUES(8,1,NULL,NULL),(9,2,NULL,NULL),(10,1,NULL,NULL)');
$pdo->exec("CREATE TABLE chat_messages(id $auto,user_id INT UNSIGNED,conversation_id BIGINT UNSIGNED,role VARCHAR(20),message TEXT,context_json TEXT)".$engine);
$pdo->exec("CREATE TABLE user_media_assets(id $auto,user_id INT UNSIGNED,media_type VARCHAR(20),title VARCHAR(190),mime_type VARCHAR(80),file_path VARCHAR(255),file_size BIGINT,duration_seconds DOUBLE,source VARCHAR(50),metadata_json TEXT,created_at DATETIME,updated_at DATETIME)".$engine);
$pdo->exec("CREATE TABLE video_editor_projects(id $auto,user_id INT UNSIGNED,title VARCHAR(190),settings_json TEXT,timeline_json TEXT,created_at DATETIME,updated_at DATETIME)".$engine);
vp3_phone_schema_v1($pdo);vp3_phone_chat_schema_v1($pdo);vp3_phone_schema_v1($pdo);
review_ok(vp3_phone_media_review_ready_v1($pdo),'explicit upgrade is idempotent and creates all review tables');
$pair=static function(int $owner,int $cid)use($pdo):array{
    $invite=vp3_phone_owner_v1($pdo,$owner,'invite',['request_id'=>bin2hex(random_bytes(16))]);$p=vp3_phone_device_v1($pdo,'','claim',['invite'=>$invite['invite'],'name'=>'Review phone']);
    vp3_phone_owner_v1($pdo,$owner,'approve',['device_id'=>$p['device']['id'],'generation'=>$p['device']['generation'],'request_id'=>bin2hex(random_bytes(16)),'allow_location'=>false]);
    vp3_paired_phone_bind_v1($pdo,$p['device']['id'],$owner,0,$cid);$p['device']=vp3_phone_device_v1($pdo,$p['token'],'status',[])['device'];
    vp3_phone_editor_owner_v1($pdo,$owner,['device_id'=>$p['device']['id'],'generation'=>$p['device']['generation'],'expected_revision'=>0,'enabled'=>true]);return $p;
};
$phone=$pair(1,8);$other=$pair(1,10);$foreign=$pair(2,9);$binding=['device_id'=>$phone['device']['id'],'generation'=>$phone['device']['generation']];
$key=ai_master_key(true);$admin=['id'=>1,'is_active'=>1];$now=time();
vp3_phone_push_configure_v1($pdo,$admin,true,$now,$key);
vp3_phone_push_delivery_configure_v1($pdo,$admin,['enabled'=>true,'revision'=>1,'subject'=>'mailto:fixture@example.test'],$now,$key);
$subscription=['endpoint'=>'https://web.push.apple.com/push_'.bin2hex(random_bytes(16)),'expirationTime'=>null,
    'keys'=>['p256dh'=>vp3_phone_push_keypair_v1()['public_key'],'auth'=>vp3_phone_push_b64_v1(random_bytes(16))]];
vp3_phone_transaction_v1($pdo,static function()use($pdo,$phone,$subscription,$now,$key):array{
    vp3_phone_account_v1($pdo,1,true);$d=vp3_phone_row_v1($pdo,1,$phone['device']['id']);
    return vp3_phone_push_holder_v1($pdo,$d,'push_register',['device_id'=>$d['id'],'subscription_revision'=>0,'confirmed'=>true,
        'key_id'=>hash('sha256',vp3_phone_push_config_v1($pdo)['public_key']),'subscription'=>$subscription],$now,$key);
});
$project=vp3_video_project_write_v1($pdo,1,0,'Original project',['fps'=>30],[],'');$projectId=$project['project_id'];
$elsewhere=vp3_video_project_write_v1($pdo,1,0,'Later destination',[],[],'');
vp3_phone_project_owner_v1($pdo,1,$binding+['expected_revision'=>0,'project_id'=>$projectId,'auto_add'=>true]);
$png=base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+jlcQAAAAASUVORK5CYII=');
$fields=static fn(string $bytes):array=>$binding+['submission_id'=>bin2hex(random_bytes(16)),'editor_revision'=>1,'route_revision'=>1,'index'=>0,'total_bytes'=>strlen($bytes),'mime_type'=>'image/png','title'=>'Original take','duration_seconds'=>0];
$first=$fields($png);vp3_phone_media_chunk_v1($pdo,$phone['token'],$first,$png);
$asset=(int)$pdo->lastInsertId();$asset=(int)vp3_phone_sql_v1($pdo,'SELECT asset_id FROM vp3_phone_media_submissions_v1 WHERE id=?',[$first['submission_id']])->fetchColumn();
$context=static function(int $id)use($pdo):array{$s=vp3_phone_media_review_source_v1($pdo,1,$id);return ['asset_id'=>$id,'agent_id'=>(int)$s['agent_id'],'conversation_id'=>(int)$s['conversation_id'],'message_id'=>(int)$s['receipt_id']];};
$ctx=$context($asset);$call=static fn(string $action,array $input):array=>vp3_phone_media_review_owner_v1($pdo,1,'media_review_'.$action,$input,static fn()=>true);
$op=static fn(array $c,int $revision,array $extra=[]):array=>$c+['operation_id'=>bin2hex(random_bytes(16)),'expected_revision'=>$revision]+$extra;
$view=$call('get',$ctx)['review'];review_ok($view['state']==='received'&&$view['revision']===0,'a native submission starts Received without changing its receipt');
$chatCount=(int)$pdo->query('SELECT COUNT(*) FROM chat_conversations')->fetchColumn();
vp3_phone_sql_v1($pdo,'DELETE FROM vp3_paired_phone_threads_v1 WHERE owner_user_id=1 AND device_id=?',[$binding['device_id']]);
review_ok(vp3_phone_media_review_holder_v1($pdo,$phone['token'],'media_review_list',$binding)['reviews']===[]
    &&(int)$pdo->query('SELECT COUNT(*) FROM chat_conversations')->fetchColumn()===$chatCount
    &&vp3_phone_media_review_thread_v1($pdo,vp3_phone_row_v1($pdo,1,$binding['device_id']))===null,'holder review reads cannot create a Chat or invent a legacy binding');
review_reject(fn()=>vp3_phone_media_review_owner_v1($pdo,2,'media_review_get',$ctx,static fn()=>true),404,'another owner cannot read a review');
review_reject(fn()=>$call('get',array_replace($ctx,['message_id'=>$ctx['message_id']+1])),403,'a forged receipt cannot authorize review');
review_reject(fn()=>$call('get',$ctx+['owner_user_id'=>2]),422,'caller-supplied ownership is rejected');
review_reject(fn()=>vp3_phone_media_review_owner_v1($pdo,1,'media_review_get',$ctx,static function(){throw new RuntimeException('No owner session',403);}),403,'native owner authority is rechecked inside the transaction');
$marked=$call('mark',$op($ctx,0))['review'];review_ok($marked['state']==='reviewed'&&$marked['revision']===1,'Mark reviewed changes only shared review state');
review_ok((int)$pdo->query("SELECT COUNT(*) FROM vp3_phone_push_outbox_v1 WHERE source_type='media_review'")->fetchColumn()===0,'an unavailable phone source cannot block owner review or queue an invalid alert');
$requestInput=$op($ctx,1,['instructions'=>'Please retake <script>safe text</script> in better light.']);
if($mysql)$pdo->exec("CREATE TRIGGER review_queue_fail BEFORE INSERT ON vp3_phone_push_outbox_v1 FOR EACH ROW BEGIN IF NEW.source_type='media_review' THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='fixture queue failure'; END IF; END");
else $pdo->exec("CREATE TRIGGER review_queue_fail BEFORE INSERT ON vp3_phone_push_outbox_v1 WHEN NEW.source_type='media_review' BEGIN SELECT RAISE(ABORT,'fixture queue failure'); END");
$queueRejected=false;try{$call('retake',$requestInput);}catch(PDOException){$queueRejected=true;}finally{$pdo->exec('DROP TRIGGER review_queue_fail');}
review_ok($queueRejected&&$call('get',$ctx)['review']['revision']===1
    &&(int)$pdo->query('SELECT COUNT(*) FROM vp3_phone_media_retakes_v1')->fetchColumn()===0
    &&vp3_phone_media_review_thread_v1($pdo,vp3_phone_row_v1($pdo,1,$binding['device_id']))===null,
    'an enabled outbox write failure rolls back the decision, request and explicit binding together');
$requested=$call('retake',$requestInput)['review'];$ref=$requested['retake']['request_ref'];$reviewRef=$requested['review_ref'];
review_ok($requested['state']==='retake_requested'&&$requested['retake']['instructions']===$requestInput['instructions'],'retake saves exact owner instructions');
review_ok((int)vp3_phone_media_review_thread_v1($pdo,vp3_phone_row_v1($pdo,1,$binding['device_id']))['conversation_id']===8,'explicit owner retake binds a legacy phone to the existing original private Chat');
review_ok((int)$pdo->query("SELECT COUNT(*) FROM vp3_phone_push_outbox_v1 WHERE source_type='media_review'")->fetchColumn()===1,'an enabled subscription atomically receives one native retake notification event');
review_ok($call('retake',$requestInput)['replayed']===true&&(int)$pdo->query('SELECT COUNT(*) FROM vp3_phone_media_retakes_v1')->fetchColumn()===1,'lost-response owner retries retain one request');
review_ok((int)$pdo->query("SELECT COUNT(*) FROM vp3_phone_push_outbox_v1 WHERE source_type='media_review'")->fetchColumn()===1,'replaying a decision does not enqueue another alert');
review_reject(fn()=>$call('retake',array_replace($requestInput,['instructions'=>'changed'])),409,'an operation nonce cannot change its meaning');
review_reject(fn()=>$call('approve',$op($ctx,1)),409,'a stale tab cannot overwrite a newer review');
review_reject(fn()=>$call('approve',$op($ctx,2)),409,'approval cannot silently cancel a pending retake');
$holder=vp3_phone_media_review_holder_v1($pdo,$phone['token'],'media_review_read',$binding+['review_ref'=>$reviewRef])['review'];
review_ok($holder['state']==='retake_requested'&&!isset($holder['asset_id'],$holder['media_url'],$holder['agent_id']),'holder receives its own status and instructions without owner asset addresses');
review_reject(fn()=>vp3_phone_media_review_holder_v1($pdo,$other['token'],'media_review_read',['device_id'=>$other['device']['id'],'generation'=>$other['device']['generation'],'review_ref'=>$reviewRef]),404,'another paired phone cannot open the file or instructions');
review_reject(fn()=>vp3_phone_media_review_holder_v1($pdo,$foreign['token'],'media_review_read',['device_id'=>$foreign['device']['id'],'generation'=>$foreign['device']['generation'],'review_ref'=>$reviewRef]),404,'a foreign owner phone cannot open the review');
$device=vp3_phone_row_v1($pdo,1,$binding['device_id']);$source=['type'=>'media_review','id'=>$reviewRef,'revision'=>2,'expires_epoch'=>time()+600];
review_ok(vp3_phone_push_source_target_v1($pdo,$device,$source,time())===['tab'=>'editor','media_review_ref'=>$reviewRef],'PWA source resolves to one current Editor review');
review_ok(vp3_phone_push_source_target_v1($pdo,$device,array_replace($source,['revision'=>1]),time())===null,'stale notification revisions fail closed');
$padded=$png.str_repeat("\0",VP3_PHONE_RECORD_CHUNK_V1);$retake=$fields($padded)+['retake_request_ref'=>$ref];$retake['title']='New take';
$resume=static function(array $input):array{unset($input['index']);return $input;};
review_ok(vp3_phone_media_status_v1($pdo,$phone['token'],$resume($retake))['next_index']===0&&(int)$pdo->query('SELECT COUNT(*) FROM vp3_phone_media_retake_uploads_v1')->fetchColumn()===0,'retake status read never reserves an upload');
vp3_phone_media_chunk_v1($pdo,$phone['token'],$retake,substr($padded,0,VP3_PHONE_RECORD_CHUNK_V1));
$discard=$binding+['submission_id'=>$retake['submission_id']];vp3_phone_media_discard_v1($pdo,$phone['token'],$discard);
review_reject(fn()=>vp3_phone_media_chunk_v1($pdo,$phone['token'],$retake,substr($padded,0,VP3_PHONE_RECORD_CHUNK_V1)),409,'discard tombstones stop delayed chunks from reclaiming a request');
$cancel=$call('cancel',$op($ctx,2))['review'];review_ok($cancel['state']==='reviewed'&&$cancel['retake']['state']==='cancelled','owner can cancel a pending retake without deleting the file');
review_reject(fn()=>vp3_phone_media_status_v1($pdo,$phone['token'],$resume($retake)),409,'cancelled requests cannot resume or publish');
$requested=$call('retake',$op($ctx,3,['instructions'=>'New request in the same second']))['review'];$ref=$requested['retake']['request_ref'];
review_ok($ref!==$retake['retake_request_ref']&&$requested['retake']['instructions']==='New request in the same second','request order uses revisions, including cancel and reissue within one second');
vp3_phone_project_owner_v1($pdo,1,$binding+['expected_revision'=>1,'project_id'=>$elsewhere['project_id'],'auto_add'=>true]);
$retake=$fields($padded)+['retake_request_ref'=>$ref];$retake['title']='Approved replacement';
vp3_phone_media_chunk_v1($pdo,$phone['token'],$retake,substr($padded,0,VP3_PHONE_RECORD_CHUNK_V1));
$progress=vp3_phone_media_status_v1($pdo,$phone['token'],$resume($retake));review_ok($progress['next_index']===1&&!$progress['destination_changed'],'retake recovery proves accepted bytes and keeps the original destination');
$last=array_replace($retake,['index'=>1]);$bytes=substr($padded,VP3_PHONE_RECORD_CHUNK_V1);
$result=vp3_phone_media_chunk_v1($pdo,$phone['token'],$last,$bytes);$replay=vp3_phone_media_chunk_v1($pdo,$phone['token'],$last,$bytes);
review_ok($result===$replay&&$result['routing']['state']==='project_media'&&$result['routing']['project_id']===$projectId,'retake replay creates one project-media receipt in the original project');
review_ok($result['routing']['managed']===true,'retakes are managed deliveries so an open editor cannot auto-add them');
$child=(int)vp3_phone_sql_v1($pdo,'SELECT asset_id FROM vp3_phone_media_submissions_v1 WHERE id=?',[$retake['submission_id']])->fetchColumn();$childCtx=$context($child);
review_ok((int)$pdo->query('SELECT COUNT(*) FROM user_media_assets')->fetchColumn()===2&&(int)$pdo->query('SELECT COUNT(*) FROM chat_messages')->fetchColumn()===2,'a retake adds exactly one asset and one native Chat update');
$currentProject=static fn()=>vp3_video_project_snapshot_v1(vp3_video_project_row_v1($pdo,1,$projectId));
$unchanged=$currentProject();review_ok(count($unchanged['timeline'])===1&&(int)$unchanged['timeline'][0]['source_id']===$asset,'retake arrival never appends or replaces a timeline clip');
review_ok($call('get',$ctx)['review']['state']==='new_take_received'&&count($call('get',$childCtx)['review']['versions'])===2,'parent and child retain shared take history and new-arrival status');
review_ok(vp3_phone_push_source_target_v1($pdo,$device,$source,time())===null,'arrival supersedes the old retake notification');
$childView=$call('approve',$op($childCtx,0))['review'];review_ok($childView['state']==='approved'&&$currentProject()===$unchanged,'approval is independent of timeline replacement');
$preview=$call('replace_preview',$op($childCtx,1))['preview'];
review_ok($preview['project_id']===$projectId&&$preview['duration']===5.0&&$preview['trim_reset']===true,'replacement preview names the exact project, duration and trim reset');
$edited=vp3_video_project_write_v1($pdo,1,$projectId,'A concurrent title edit',$unchanged['settings'],$unchanged['timeline'],$unchanged['revision']);
review_reject(fn()=>$call('replace',$op($childCtx,1,['preview_digest'=>$preview['digest'],'project_revision'=>$preview['project_revision']])),409,'a stale replacement preview cannot overwrite a concurrent editor save');
$preview=$call('replace_preview',$op($childCtx,1))['preview'];$commit=$op($childCtx,1,['preview_digest'=>$preview['digest'],'project_revision'=>$preview['project_revision']]);
$replaced=$call('replace',$commit)['review'];$saved=$currentProject();
review_ok((int)vp3_phone_sql_v1($pdo,"SELECT COUNT(*) FROM vp3_phone_push_outbox_v1 WHERE source_type='media_review' AND source_id=? AND source_revision=?",[$replaced['review_ref'],$replaced['revision']])->fetchColumn()===1,
    'quick approval and replacement retain a current queued approval update for the phone');
review_ok((int)$saved['timeline'][0]['source_id']===$child&&$saved['title']==='A concurrent title edit'&&$saved['timeline'][0]['id']===$unchanged['timeline'][0]['id'],'explicit replacement preserves clip identity, position, project and other owner edits');
review_ok($call('replace',$commit)['replayed']===true&&$currentProject()===$saved,'lost-response replacement replay cannot write the timeline twice');
review_ok(media_studio_asset_payload(vp3_phone_media_review_source_v1($pdo,1,$child)['asset'])['phone_project_routing_v1']['state']==='timeline_added'
    &&media_studio_asset_payload(vp3_phone_media_review_source_v1($pdo,1,$asset)['asset'])['phone_project_routing_v1']['state']==='project_media','library routing receipts match the actual timeline after replacement');
review_ok(media_studio_asset_payload(vp3_phone_media_review_source_v1($pdo,1,$asset)['asset'])['available']&&media_studio_asset_payload(vp3_phone_media_review_source_v1($pdo,1,$child)['asset'])['available'],'both original and replacement media remain available');
review_reject(fn()=>vp3_video_project_write_v1($pdo,1,$projectId,'Stale save',[],$unchanged['timeline'],$unchanged['revision']),409,'an already-open editor cannot erase an explicit replacement');
review_reject(fn()=>$call('replace_preview',$op($childCtx,2)),409,'an already-replaced clip is not replaced again');
vp3_phone_sql_v1($pdo,'UPDATE vp3_paired_phone_threads_v1 SET conversation_id=10 WHERE owner_user_id=1 AND device_id=?',[$binding['device_id']]);
review_reject(fn()=>vp3_phone_media_review_holder_v1($pdo,$phone['token'],'media_review_file',$binding+['review_ref'=>$reviewRef]),404,'moving the native Chat invalidates the old holder file preview');
vp3_phone_sql_v1($pdo,'UPDATE vp3_paired_phone_threads_v1 SET conversation_id=8 WHERE owner_user_id=1 AND device_id=?',[$binding['device_id']]);
$extra=$fields($png);$extra['route_revision']=2;vp3_phone_media_chunk_v1($pdo,$phone['token'],$extra,$png);
$extraId=(int)vp3_phone_sql_v1($pdo,'SELECT asset_id FROM vp3_phone_media_submissions_v1 WHERE id=?',[$extra['submission_id']])->fetchColumn();$extraCtx=$context($extraId);
$expiring=$call('retake',$op($extraCtx,0,['instructions'=>'Time limited retake']))['review'];
vp3_phone_sql_v1($pdo,'UPDATE vp3_phone_media_retakes_v1 SET expires_epoch=? WHERE request_ref=?',[time()-1,$expiring['retake']['request_ref']]);
review_ok($call('get',$extraCtx)['review']['state']==='retake_expired','expired requests show a distinct shared status');
$expired=$fields($png)+['retake_request_ref'=>$expiring['retake']['request_ref']];
review_reject(fn()=>vp3_phone_media_chunk_v1($pdo,$phone['token'],$expired,$png),409,'expired requests cannot publish media');
$approvedExpired=$call('approve',$op($extraCtx,1))['review'];
review_ok($approvedExpired['state']==='approved'&&$approvedExpired['retake']['state']==='cancelled','approving an expired original closes the old request explicitly');
$extra=$fields($png);$extra['route_revision']=2;vp3_phone_media_chunk_v1($pdo,$phone['token'],$extra,$png);
$extraId=(int)vp3_phone_sql_v1($pdo,'SELECT asset_id FROM vp3_phone_media_submissions_v1 WHERE id=?',[$extra['submission_id']])->fetchColumn();$extraCtx=$context($extraId);
$pending=$call('retake',$op($extraCtx,0,['instructions'=>'Cancel during an upload']))['review'];
$interrupted=$fields($padded)+['retake_request_ref'=>$pending['retake']['request_ref']];vp3_phone_media_chunk_v1($pdo,$phone['token'],$interrupted,substr($padded,0,VP3_PHONE_RECORD_CHUNK_V1));
$beforeCount=(int)$pdo->query('SELECT COUNT(*) FROM user_media_assets')->fetchColumn();$call('cancel',$op($extraCtx,1));
review_reject(fn()=>vp3_phone_media_chunk_v1($pdo,$phone['token'],array_replace($interrupted,['index'=>1]),$bytes),409,'cancelling an in-flight retake fences its final chunk');
review_ok((int)$pdo->query('SELECT COUNT(*) FROM user_media_assets')->fetchColumn()===$beforeCount,'a cancelled upload never leaves a published child asset');
$pending=$call('retake',$op($extraCtx,2,['instructions'=>'Permission-bound retake']))['review'];
vp3_phone_editor_owner_v1($pdo,1,$binding+['expected_revision'=>1,'enabled'=>false]);
review_reject(fn()=>vp3_phone_media_review_holder_v1($pdo,$phone['token'],'media_review_list',$binding),403,'revoking Editor permission removes holder review and file access');
vp3_phone_editor_owner_v1($pdo,1,$binding+['expected_revision'=>2,'enabled'=>true]);
review_ok($call('get',$extraCtx)['review']['retake']['state']==='permission_changed','re-enabling Editor does not revive an earlier retake permission');
review_ok(vp3_phone_push_source_target_v1($pdo,$device,['type'=>'media_review','id'=>$pending['review_ref'],'revision'=>3,'expires_epoch'=>time()+600],time())===null,'a changed Editor permission cancels queued retake delivery');
vp3_phone_editor_owner_v1($pdo,1,$binding+['expected_revision'=>3,'enabled'=>false]);
$queueCount=(int)$pdo->query("SELECT COUNT(*) FROM vp3_phone_push_outbox_v1 WHERE source_type='media_review'")->fetchColumn();
$call('cancel',$op($extraCtx,3));$offlineApproval=$call('approve',$op($extraCtx,4))['review'];
review_ok($offlineApproval['state']==='approved'&&(int)$pdo->query("SELECT COUNT(*) FROM vp3_phone_push_outbox_v1 WHERE source_type='media_review'")->fetchColumn()===$queueCount,
    'owner approval still saves when Editor permission blocks notification disclosure');
vp3_phone_sql_v1($pdo,'UPDATE vp3_phone_devices_v1 SET token_hash=? WHERE owner_user_id=1 AND id=?',[hash('sha256','rotated'),$binding['device_id']]);
review_ok(vp3_phone_push_source_target_v1($pdo,vp3_phone_row_v1($pdo,1,$binding['device_id']),['type'=>'media_review','id'=>$childView['review_ref'],'revision'=>1,'expires_epoch'=>time()+600],time())===null,'credential rotation invalidates queued review sources');

$cutPhone = $pair(1,8);
$cutBinding = ['device_id'=>$cutPhone['device']['id'],'generation'=>$cutPhone['device']['generation']];
$cutSource = vp3_video_project_write_v1($pdo,1,0,'Interview',['width'=>1280,'height'=>720,'fps'=>24],[],'');
$cutProject = $cutSource['project_id'];
vp3_phone_project_owner_v1($pdo,1,$cutBinding+['expected_revision'=>0,'project_id'=>$cutProject,'auto_add'=>true]);
$webm = file_get_contents(__DIR__.'/fixtures/phone-camera-recording-vp8.webm');
$cutAssets = [];
foreach (['Opening','Answer','Closing','Unreviewed'] as $title) {
    $take = array_replace($fields($webm),$cutBinding,['mime_type'=>'video/webm','title'=>$title,'duration_seconds'=>1.0]);
    vp3_phone_media_chunk_v1($pdo,$cutPhone['token'],$take,$webm);
    $takeId = (int)vp3_phone_sql_v1($pdo,'SELECT asset_id FROM vp3_phone_media_submissions_v1 WHERE id=?',[$take['submission_id']])->fetchColumn();
    $cutAssets[] = $takeId;
    if ($title !== 'Unreviewed') $call('approve',$op($context($takeId),0));
}
$cutOriginal = vp3_video_project_snapshot_v1(vp3_video_project_row_v1($pdo,1,$cutProject));
$cutTimeline = $cutOriginal['timeline'];
$cutTimeline[1] = array_replace($cutTimeline[1],['start'=>0,'duration'=>0.6,'trim_start'=>0.2,'trim_end'=>0.8]);
$cutTimeline[0]['start'] = 1;
$cutOriginal = vp3_video_project_write_v1($pdo,1,$cutProject,$cutOriginal['title'],$cutOriginal['settings'],$cutTimeline,$cutOriginal['revision']);
$cutPreview = vp3_video_rough_cut_preview_v1($pdo,1,$cutProject);
review_ok(array_column($cutPreview['takes'],'asset_id')===[$cutAssets[1],$cutAssets[0],$cutAssets[2]],
    'rough cut takes use the saved order and exclude unapproved media');
review_ok($cutPreview['takes'][0]['in_ms']===200&&$cutPreview['takes'][0]['out_ms']===800,
    'rough cut suggestions inherit valid in and out points');
review_ok(vp3_video_rough_cut_projects_v1($pdo,2,0)['projects']===[],'project selection stays private to its owner');
review_reject(fn()=>vp3_video_rough_cut_preview_v1($pdo,2,$cutProject),404,'another owner cannot preview approved takes');

$makeCut = static fn(array $takes):array=>[
    'operation_id'=>bin2hex(random_bytes(16)),'project_revision'=>$cutOriginal['revision'],
    'takes'=>array_map(static fn(array $take):array=>array_intersect_key($take,array_flip([
        'asset_id','review_revision','duration_ms','in_ms','out_ms',
    ])),$takes),
];
$cutInput = $makeCut($cutPreview['takes']);
$cutAuthority = static fn(bool $lock)=>vp3_phone_account_v1($pdo,1,$lock);
$saveCut = static fn(array $input)=>vp3_video_rough_cut_save_v1($pdo,1,$cutProject,$input,$cutAuthority);
$duplicates = array_replace($cutInput,['takes'=>[$cutInput['takes'][0],$cutInput['takes'][0]]]);
review_reject(fn()=>$saveCut($duplicates),422,'rough cut rejects repeated take IDs');
$overflow = $cutInput;
$overflow['takes'][0]['out_ms'] = $overflow['takes'][0]['duration_ms'] = 1200;
review_reject(fn()=>$saveCut($overflow),422,'rough cut bounds out points to stored durations');
review_reject(fn()=>$saveCut(array_replace($cutInput,['project_revision'=>str_repeat('0',64)])),409,
    'rough cut rejects a stale source timeline');
$unapproved = $cutInput;
$unapproved['takes'][0]['asset_id'] = $cutAssets[3];
review_reject(fn()=>$saveCut($unapproved),409,'a substituted unapproved take cannot enter a draft');
vp3_phone_sql_v1($pdo,'UPDATE vp3_phone_media_reviews_v1 SET revision=revision+1 WHERE asset_id=?',[$cutAssets[0]]);
review_reject(fn()=>$saveCut($cutInput),409,'draft saves recheck approval revisions');
vp3_phone_sql_v1($pdo,'UPDATE vp3_phone_media_reviews_v1 SET revision=revision-1 WHERE asset_id=?',[$cutAssets[0]]);
$receiptId = (int)$context($cutAssets[0])['message_id'];
vp3_phone_sql_v1($pdo,"UPDATE chat_messages SET role='user' WHERE id=?",[$receiptId]);
review_reject(fn()=>$saveCut($cutInput),409,'draft saves fence a take whose native approval source disappeared');
vp3_phone_sql_v1($pdo,"UPDATE chat_messages SET role='assistant' WHERE id=?",[$receiptId]);
if (!$mysql) {
    $beforeDraft = (int)$pdo->query('SELECT COUNT(*) FROM video_editor_projects')->fetchColumn();
    $pdo->exec("CREATE TRIGGER fail_rough_cut_receipt BEFORE INSERT ON vp3_video_rough_cut_saves_v1 BEGIN SELECT RAISE(ABORT,'fixture write failure'); END");
    try {$saveCut($cutInput);throw new LogicException('The rough cut should have rolled back.');}
    catch (PDOException $error) {review_ok(str_contains($error->getMessage(),'fixture write failure'),'draft receipt write failure reaches the caller');}
    $pdo->exec('DROP TRIGGER fail_rough_cut_receipt');
    review_ok((int)$pdo->query('SELECT COUNT(*) FROM video_editor_projects')->fetchColumn()===$beforeDraft,
        'a failed receipt rolls back its new draft');
}
$chatCount = (int)$pdo->query('SELECT COUNT(*) FROM chat_messages')->fetchColumn();
$cutSaved = $saveCut($cutInput);
$cutDraft = $cutSaved['draft']['id'];
$cutSnapshot = vp3_video_project_snapshot_v1(vp3_video_project_row_v1($pdo,1,$cutDraft));
review_ok($cutDraft!==$cutProject&&array_column($cutSnapshot['timeline'],'source_id')===[$cutAssets[1],$cutAssets[0],$cutAssets[2]]
    &&array_map('floatval',array_column($cutSnapshot['timeline'],'start'))===[0.0,0.6,1.6]
    &&$cutSnapshot['settings']['fps']===24,'draft is a normal saved project with contiguous trimmed clips and inherited format');
review_ok(vp3_video_project_snapshot_v1(vp3_video_project_row_v1($pdo,1,$cutProject))===$cutOriginal
    &&(int)$pdo->query('SELECT COUNT(*) FROM chat_messages')->fetchColumn()===$chatCount,
    'rough cut saves never edit the source timeline or send Chat messages');
review_ok($saveCut($cutInput)===array_replace($cutSaved,['replayed'=>true]),'lost-response rough cut retries return the existing draft');
$retimed = $cutInput;
$retimed['takes'][0]['in_ms'] += 50;
review_reject(fn()=>$saveCut($retimed),409,'reusing the save operation with altered trims is rejected');
if (!$mysql) {
    vp3_phone_sql_v1($pdo,'DELETE FROM video_editor_projects WHERE user_id=? AND id=?',[1,$cutDraft]);
    review_reject(fn()=>$saveCut($cutInput),409,'retrying a deleted draft cannot recreate it');
}

if($mysql){
    $race=static function(array $operations)use($dsn):array{
        $workers=[];try{foreach($operations as $operation){$pipes=[];$p=proc_open([PHP_BINARY,__FILE__,'--worker'],[0=>['pipe','r'],1=>['pipe','w'],2=>['pipe','w']],$pipes);if(!is_resource($p))throw new RuntimeException('Cannot start review writer.');$workers[]=[$p,$pipes];stream_set_timeout($pipes[1],20);fwrite($pipes[0],json_encode(['dsn'=>$dsn,'root'=>STONEFELLOW_ROOT]+$operation,JSON_THROW_ON_ERROR)."\n");fflush($pipes[0]);if(trim((string)fgets($pipes[1]))!=='READY')throw new RuntimeException('Writer did not reach barrier.');}
            foreach($workers as [$p,$pipes]){fwrite($pipes[0],"GO\n");fflush($pipes[0]);fclose($pipes[0]);}$answers=[];
            foreach($workers as [$p,$pipes]){$line=(string)fgets($pipes[1]);$err=stream_get_contents($pipes[2]);fclose($pipes[1]);fclose($pipes[2]);if(proc_close($p)!==0||$err!=='')throw new RuntimeException('Concurrent writer failed: '.$err);$answers[]=json_decode($line,true,512,JSON_THROW_ON_ERROR);}return $answers;
        }finally{foreach($workers as [$p,$pipes]){if(is_resource($p))proc_terminate($p);foreach($pipes as $pipe)if(is_resource($pipe))fclose($pipe);}}
    };
    $cutWorker = ['kind'=>'rough-cut','project_id'=>$cutProject,'fields'=>$makeCut($cutPreview['takes'])];
    $cutRace = $race([$cutWorker,$cutWorker]);
    review_ok($cutRace[0]['ok']&&$cutRace[1]['ok']&&$cutRace[0]['result']['draft']===$cutRace[1]['result']['draft']
        &&$cutRace[0]['result']['replayed']!==$cutRace[1]['result']['replayed'],
        'native MySQL competing identical rough cut saves commit one draft and replay once');
    $p=$pair(1,8);$b=['device_id'=>$p['device']['id'],'generation'=>$p['device']['generation']];$f=array_replace($fields($png),$b,['submission_id'=>bin2hex(random_bytes(16)),'route_revision'=>0]);vp3_phone_media_chunk_v1($pdo,$p['token'],$f,$png);
    $a=(int)vp3_phone_sql_v1($pdo,'SELECT asset_id FROM vp3_phone_media_submissions_v1 WHERE id=?',[$f['submission_id']])->fetchColumn();$c=$context($a);
    $one=['kind'=>'review','action'=>'media_review_retake','fields'=>$op($c,0,['instructions'=>'Concurrent request'])];
    $answers=$race([$one,$one]);review_ok($answers[0]['ok']&&$answers[1]['ok']&&(int)vp3_phone_sql_v1($pdo,'SELECT COUNT(*) FROM vp3_phone_media_retakes_v1 WHERE asset_id=?',[$a])->fetchColumn()===1,'MySQL concurrent identical requests commit once and replay once');
    $r=$call('get',$c)['review'];$ref=$r['retake']['request_ref'];$f=array_replace($f,['submission_id'=>bin2hex(random_bytes(16)),'retake_request_ref'=>$ref]);
    $upload=['kind'=>'upload','token'=>$p['token'],'fields'=>$f,'bytes'=>base64_encode($png)];$answers=$race([$upload,$upload]);
    review_ok($answers[0]['ok']&&$answers[1]['ok']&&(int)vp3_phone_sql_v1($pdo,'SELECT COUNT(*) FROM vp3_phone_media_reviews_v1 WHERE parent_asset_id=?',[$a])->fetchColumn()===1,'MySQL simultaneous retake finalization retains one child, asset and receipt');
    $f=array_replace($f,['submission_id'=>bin2hex(random_bytes(16))]);unset($f['retake_request_ref']);vp3_phone_media_chunk_v1($pdo,$p['token'],$f,$png);
    $a=(int)vp3_phone_sql_v1($pdo,'SELECT asset_id FROM vp3_phone_media_submissions_v1 WHERE id=?',[$f['submission_id']])->fetchColumn();$c=$context($a);
    $answers=$race([['kind'=>'review','action'=>'media_review_approve','fields'=>$op($c,0)],['kind'=>'review','action'=>'media_review_retake','fields'=>$op($c,0,['instructions'=>'Competing request'])]]);
    review_ok(count(array_filter($answers,static fn($r)=>$r['ok']))===1&&count(array_filter($answers,static fn($r)=>!$r['ok']&&$r['code']===409))===1,'MySQL competing approve and retake decisions produce one winner and one revision conflict');
}
echo 'PHONE_MEDIA_REVIEW_'.($mysql?'MYSQL_':'').'V1=PASS'.PHP_EOL;
