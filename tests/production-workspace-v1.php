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
    try{$result=match($input['kind']){'upload'=>vp3_phone_media_chunk_v1($pdo,$input['token'],$input['fields'],base64_decode($input['bytes'],true)),'holder'=>vp3_production_holder_v1($pdo,$input['token'],$input['action'],$input['fields']),default=>vp3_production_owner_v1($pdo,1,$input['action'],$input['fields'],static fn()=>true)};
        echo json_encode(['ok'=>true,'result'=>$result],JSON_THROW_ON_ERROR).PHP_EOL;
    }catch(Throwable $e){echo json_encode(['ok'=>false,'code'=>$e->getCode(),'error'=>$e->getMessage()],JSON_THROW_ON_ERROR).PHP_EOL;}exit;
}
$mysql=($argv[1]??'')==='--mysql';$dsn='sqlite::memory:';
if($mysql){
    $serverDsn=(string)getenv('VP3_TEST_MYSQL_DSN');if(!str_starts_with($serverDsn,'mysql:'))throw new RuntimeException('VP3_TEST_MYSQL_DSN is required for this gate.');
    $server=review_connect($serverDsn);$database='vp3_production_'.bin2hex(random_bytes(6));$server->exec('CREATE DATABASE `'.$database.'` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');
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
$id=static fn():string=>bin2hex(random_bytes(16));
$ownerCall=static fn(string $action,array $f):array=>vp3_production_owner_v1($pdo,1,$action,$f,static fn()=>true);
$op=static fn(string $ref,int $rev,array $f=[]):array=>['id'=>$ref,'expected_revision'=>$rev,'operation_id'=>bin2hex(random_bytes(16))]+$f;
$project=vp3_video_project_write_v1($pdo,1,0,'Production editor',[],[],'');$storyProject=vp3_video_project_write_v1($pdo,1,0,'Story editor',[],[],'');$elsewhere=vp3_video_project_write_v1($pdo,1,0,'Other destination',[],[],'');
$pid=$id();$create=$op($pid,0,['title'=>'Launch <script>safe text</script>','brief'=>'Main production brief','project_id'=>$project['project_id']]);
$ownerCall('production_save',$create);review_ok($ownerCall('production_save',$create)['replayed']&&(int)$pdo->query('SELECT COUNT(*) FROM vp3_productions_v1')->fetchColumn()===1,'lost create response replays one production');
review_reject(fn()=>$ownerCall('production_save',array_replace($create,['title'=>'Changed'])),409,'one operation cannot change its meaning');
review_reject(fn()=>vp3_production_owner_v1($pdo,2,'detail',['id'=>$pid],static fn()=>true),404,'other owner cannot read production');
review_reject(fn()=>vp3_production_owner_v1($pdo,1,'detail',['id'=>$pid],static function(){throw new RuntimeException('Denied',403);}),403,'production owner authority is rechecked inside account lock');
review_reject(fn()=>$ownerCall('production_save',$create+['owner_user_id'=>2]),422,'caller ownership fields cannot change production scope');
review_reject(fn()=>$ownerCall('production_save',$op($pid,0,['title'=>'Stale','brief'=>'','project_id'=>0])),409,'stale owner changes cannot overwrite current production');
$sid=$id();$ownerCall('story_save',$op($sid,0,['production_id'=>$pid,'title'=>'Interview story','brief'=>'Only the owner sees this full story brief','project_id'=>$storyProject['project_id']]));
$otherPid=$id();$ownerCall('production_save',$op($otherPid,0,['title'=>'Other production','brief'=>'','project_id'=>0]));
review_reject(fn()=>$ownerCall('task_save',$op($id(),0,['production_id'=>$otherPid,'story_id'=>$sid,'title'=>'Wrong story','instructions'=>'test','media_type'=>'photo','due_epoch'=>0])),422,'a task cannot cross its production/story boundary');
$taskCreate=static function(string $title='Capture photo',?string $story=null,int $due=0)use($ownerCall,$op,$id,$pid):string{$tid=$id();$ownerCall('task_save',$op($tid,0,['production_id'=>$pid,'story_id'=>$story,'title'=>$title,'instructions'=>'Capture a clear photo. <b>literal</b>','media_type'=>'photo','due_epoch'=>$due]));return $tid;};
$tid=$taskCreate('Story photo',$sid,time()-600);$view=$ownerCall('detail',['id'=>$pid]);review_ok($view['progress']['percent']===0&&$view['stories'][0]['progress']['total']===1,'empty or unapproved work never reports completion');
$assign=$op($tid,1,['device_id'=>$binding['device_id']]);$ownerCall('task_assign',$assign);
review_ok($ownerCall('task_assign',$assign)['replayed']&&(int)$pdo->query("SELECT COUNT(*) FROM vp3_phone_push_outbox_v1 WHERE source_type='capture_task'")->fetchColumn()===1,'assignment creates one enabled PWA event despite owner retry');
$t=vp3_production_row_v1($pdo,1,'task',$tid);review_ok((int)$t['project_id']===$storyProject['project_id'],'story project is pinned when task is assigned');
$source=['type'=>'capture_task','id'=>$tid,'revision'=>2,'expires_epoch'=>time()+600];$d=vp3_phone_row_v1($pdo,1,$binding['device_id']);
review_ok(vp3_phone_push_source_target_v1($pdo,$d,$source,time())===['tab'=>'editor','assignment_ref'=>$tid],'PWA opens the exact authorized assignment in Editor');
$holderCall=static fn(string $action,array $f):array=>vp3_production_holder_v1($pdo,$phone['token'],$action,$binding+$f);
$task=$holderCall('production_tasks',[])['tasks'][0];
review_ok($task['id']===$tid&&!isset($task['owner_user_id'],$task['project_id'],$task['device_id'],$task['credential_hash'],$task['brief'],$task['production_id']),'holder sees only its assigned task and context, without owner project catalog or secrets');
review_ok(vp3_production_holder_v1($pdo,$other['token'],'production_tasks',['device_id'=>$other['device']['id'],'generation'=>$other['device']['generation']])['tasks']===[],'another paired phone sees no assignment');
review_reject(fn()=>vp3_production_holder_v1($pdo,$other['token'],'production_task_read',['device_id'=>$other['device']['id'],'generation'=>$other['device']['generation'],'task_id'=>$tid]),409,'guessing a task reference grants no other phone access');
$png=base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+jlcQAAAAASUVORK5CYII=');
$fields=static fn(string $ref,int $version,string $bytes):array=>$binding+['submission_id'=>bin2hex(random_bytes(16)),'editor_revision'=>1,'route_revision'=>0,'assignment_ref'=>$ref,'assignment_revision'=>$version,'index'=>0,'total_bytes'=>strlen($bytes),'mime_type'=>'image/png','title'=>'Assigned take','duration_seconds'=>0];
$first=$fields($tid,1,$png);review_reject(fn()=>vp3_phone_media_chunk_v1($pdo,$phone['token'],$first,$png),409,'assignment must be explicitly accepted before upload');
$accept=['task_id'=>$tid,'operation_id'=>$id(),'expected_revision'=>2,'note'=>''];$holderCall('production_accept',$accept);review_ok($holderCall('production_accept',$accept)['replayed'],'lost holder acceptance response replays without another event');
review_ok(vp3_phone_push_source_target_v1($pdo,$d,$source,time())===null,'outdated notification revision no longer dispatches');
$question=['task_id'=>$tid,'operation_id'=>$id(),'expected_revision'=>3,'note'=>'Which angle?'];$holderCall('production_question',$question);$holderCall('production_question',$question);
review_ok((int)$pdo->query("SELECT COUNT(*) FROM vp3_production_events_v1 WHERE label='question'")->fetchColumn()===1,'phone question saves one native private Chat update');
$reply=$op($tid,4,['note'=>'Use the left side.']);$ownerCall('task_reply',$reply);$ownerCall('task_reply',$reply);review_ok($holderCall('production_task_read',['task_id'=>$tid])['task']['owner_reply']==='Use the left side.'&&(int)$pdo->query("SELECT COUNT(*) FROM vp3_production_events_v1 WHERE label='owner_reply'")->fetchColumn()===1,'owner reply reaches only the same assignment and is idempotent');
$ownerCall('production_save',$op($pid,1,['title'=>'Updated production','brief'=>'','project_id'=>$elsewhere['project_id']]));
vp3_phone_project_owner_v1($pdo,1,$binding+['expected_revision'=>0,'project_id'=>$elsewhere['project_id'],'auto_add'=>true]);
$resume=$first;unset($resume['index']);$count=(int)$pdo->query('SELECT COUNT(*) FROM vp3_production_uploads_v1')->fetchColumn();vp3_phone_media_status_v1($pdo,$phone['token'],$resume);
review_ok((int)$pdo->query('SELECT COUNT(*) FROM vp3_production_uploads_v1')->fetchColumn()===$count,'recovery status read never reserves an assignment upload');
$result=vp3_phone_media_chunk_v1($pdo,$phone['token'],$first,$png);$replay=vp3_phone_media_chunk_v1($pdo,$phone['token'],$first,$png);
$submittedTake=vp3_phone_assignment_submission_v1($pdo,['kind'=>'editor','source_ref'=>'submission:'.$first['submission_id'],'owner_user_id'=>1,'device_id'=>$d['id']]);
review_ok($submittedTake && (int)$submittedTake['message_id']===(int)vp3_phone_sql_v1($pdo,'SELECT receipt_id FROM vp3_phone_media_submissions_v1 WHERE id=?',[$first['submission_id']])->fetchColumn() && $submittedTake['media_type']==='photo','assignment alert resolves its own submitted photo receipt');
review_ok($result===$replay&&$result['routing']['project_id']===$storyProject['project_id']&&$result['routing']['state']==='project_media'&&$result['routing']['managed'],'assignment stays in original story project despite general route/production changes');
review_ok(count(vp3_video_project_snapshot_v1(vp3_video_project_row_v1($pdo,1,$storyProject['project_id']))['timeline'])===0,'submitted assignment never edits a timeline automatically');
$task=vp3_production_task_view_v1($pdo,1,vp3_production_row_v1($pdo,1,'task',$tid));$asset=$task['review']['asset_id'];
review_ok($task['state']==='submitted'&&$ownerCall('detail',['id'=>$pid])['progress']['completed']===0,'received media is Submitted, not Completed');
review_ok((int)$pdo->query('SELECT COUNT(*) FROM user_media_assets')->fetchColumn()===1&&(int)$pdo->query("SELECT COUNT(*) FROM vp3_production_events_v1 WHERE label='submitted'")->fetchColumn()===1,'lost final upload response cannot duplicate asset or progress event');
$reviewFields=static fn(array $r,int $revision,array $extra=[]):array=>array_intersect_key($r,array_fill_keys(['asset_id','agent_id','conversation_id','message_id'],true))+['operation_id'=>bin2hex(random_bytes(16)),'expected_revision'=>$revision]+$extra;
$review=static fn(string $action,array $f):array=>vp3_phone_media_review_owner_v1($pdo,1,'media_review_'.$action,$f,static fn()=>true)['review'];
$parent=$review('retake',$reviewFields($task['review'],0,['instructions'=>'Try a closer angle.']));
review_ok($ownerCall('detail',['id'=>$pid])['tasks'][0]['state']==='retake_requested','progress reads canonical review decisions without a second status writer');
$retake=$fields($tid,1,$png);unset($retake['assignment_ref'],$retake['assignment_revision']);$retake['retake_request_ref']=$parent['retake']['request_ref'];$retake['title']='Second assigned take';vp3_phone_media_chunk_v1($pdo,$phone['token'],$retake,$png);
$task=vp3_production_task_view_v1($pdo,1,vp3_production_row_v1($pdo,1,'task',$tid));review_ok($task['state']==='submitted'&&$task['review']['asset_id']!==$asset,'a linked retake advances the same task and preserves the first take');
$review('approve',$reviewFields($task['review'],0));$detail=$ownerCall('detail',['id'=>$pid]);review_ok($detail['progress']['completed']===1&&$detail['progress']['percent']===100&&$detail['stories'][0]['progress']['completed']===1,'only native approval completes both task and story progress');
$pending=vp3_production_announcements_v1($pdo,1,0,8,false);$updates=vp3_phone_transaction_v1($pdo,static fn()=>vp3_production_announcements_v1($pdo,1,0,8,true));review_ok(count($updates)===count($pending)&&count($updates)>=3&&vp3_production_announcements_v1($pdo,1,0,8,false)===[]&&$updates[0]['coordinator']==='top_of_mind','assignment responses are high-priority native Chat announcements claimed once');
$cancelId=$taskCreate('Cancel during upload');$ownerCall('task_assign',$op($cancelId,1,['device_id'=>$binding['device_id']]));$holderCall('production_accept',['task_id'=>$cancelId,'operation_id'=>$id(),'expected_revision'=>2,'note'=>'']);
$padded=$png.str_repeat("\0",VP3_PHONE_RECORD_CHUNK_V1);$partial=$fields($cancelId,1,$padded);vp3_phone_media_chunk_v1($pdo,$phone['token'],$partial,substr($padded,0,VP3_PHONE_RECORD_CHUNK_V1));
$ownerCall('task_cancel',$op($cancelId,3));review_reject(fn()=>vp3_phone_media_chunk_v1($pdo,$phone['token'],array_replace($partial,['index'=>1]),substr($padded,VP3_PHONE_RECORD_CHUNK_V1)),409,'owner cancellation fences an in-flight final chunk');
review_ok((int)$pdo->query('SELECT COUNT(*) FROM user_media_assets')->fetchColumn()===2&&(int)$pdo->query('SELECT COUNT(*) FROM vp3_phone_media_chunks_v1')->fetchColumn()===0,'cancellation retains accepted media and clears pending bytes');
$discardId=$taskCreate('Discard and retry');$ownerCall('task_assign',$op($discardId,1,['device_id'=>$binding['device_id']]));$holderCall('production_accept',['task_id'=>$discardId,'operation_id'=>$id(),'expected_revision'=>2,'note'=>'']);$discard=$fields($discardId,1,$padded);vp3_phone_media_chunk_v1($pdo,$phone['token'],$discard,substr($padded,0,VP3_PHONE_RECORD_CHUNK_V1));vp3_phone_media_discard_v1($pdo,$phone['token'],$binding+['submission_id'=>$discard['submission_id']]);
review_reject(fn()=>vp3_phone_media_chunk_v1($pdo,$phone['token'],$discard,substr($padded,0,VP3_PHONE_RECORD_CHUNK_V1)),409,'discard tombstone prevents delayed chunks reclaiming the assignment');
 $stripped=$discard;unset($stripped['assignment_ref'],$stripped['assignment_revision']);
review_reject(fn()=>vp3_phone_media_chunk_v1($pdo,$phone['token'],$stripped,substr($padded,0,VP3_PHONE_RECORD_CHUNK_V1)),409,'discarded task identity cannot be relabelled as an ordinary upload');
$retry=$fields($discardId,1,$png);vp3_phone_media_chunk_v1($pdo,$phone['token'],$retry,$png);review_ok(vp3_production_row_v1($pdo,1,'task',$discardId)['root_asset_id']!==null,'a fresh explicit upload may answer a discarded assignment');
$cancelRetake=vp3_production_task_view_v1($pdo,1,vp3_production_row_v1($pdo,1,'task',$discardId));$requestedRetake=$review('retake',$reviewFields($cancelRetake['review'],0,['instructions'=>'Try again']));
$childPartial=$fields($discardId,1,$padded);unset($childPartial['assignment_ref'],$childPartial['assignment_revision']);$childPartial['retake_request_ref']=$requestedRetake['retake']['request_ref'];vp3_phone_media_chunk_v1($pdo,$phone['token'],$childPartial,substr($padded,0,VP3_PHONE_RECORD_CHUNK_V1));
$ownerCall('task_cancel',$op($discardId,4));review_reject(fn()=>vp3_phone_media_chunk_v1($pdo,$phone['token'],array_replace($childPartial,['index'=>1]),substr($padded,VP3_PHONE_RECORD_CHUNK_V1)),409,'task cancellation also fences a linked retake final chunk');
$withoutRetake=$childPartial;unset($withoutRetake['retake_request_ref']);review_reject(fn()=>vp3_phone_media_chunk_v1($pdo,$phone['token'],$withoutRetake,substr($padded,0,VP3_PHONE_RECORD_CHUNK_V1)),409,'cancelled retake identity cannot be relabelled as an ordinary upload');
review_ok(vp3_phone_media_review_row_v1($pdo,1,$cancelRetake['review']['asset_id'])['state']==='reviewed','cancelling a task closes pending retakes without stranding the original review');
$rollbackId=$taskCreate('Atomic queue failure');$rollbackInput=$op($rollbackId,1,['device_id'=>$binding['device_id']]);
if($mysql)$pdo->exec("CREATE TRIGGER production_queue_fail BEFORE INSERT ON vp3_phone_push_outbox_v1 FOR EACH ROW BEGIN IF NEW.source_type='capture_task' THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='fixture queue failure'; END IF; END");
else $pdo->exec("CREATE TRIGGER production_queue_fail BEFORE INSERT ON vp3_phone_push_outbox_v1 WHEN NEW.source_type='capture_task' BEGIN SELECT RAISE(ABORT,'fixture queue failure'); END");
$rejected=false;try{$ownerCall('task_assign',$rollbackInput);}catch(PDOException){$rejected=true;}finally{$pdo->exec('DROP TRIGGER production_queue_fail');}
review_ok($rejected&&vp3_production_row_v1($pdo,1,'task',$rollbackId)['state']==='draft'&&(int)vp3_phone_sql_v1($pdo,'SELECT COUNT(*) FROM vp3_production_events_v1 WHERE task_id=?',[$rollbackId])->fetchColumn()===0,'enabled queue failure rolls back assignment, Chat event and operation atomically');
$declinedId=$taskCreate('Decline and reassign');$ownerCall('task_assign',$op($declinedId,1,['device_id'=>$binding['device_id']]));$holderCall('production_decline',['task_id'=>$declinedId,'operation_id'=>$id(),'expected_revision'=>2,'note'=>'Unavailable today']);$ownerCall('task_assign',$op($declinedId,3,['device_id'=>$binding['device_id']]));$holderCall('production_accept',['task_id'=>$declinedId,'operation_id'=>$id(),'expected_revision'=>4,'note'=>'']);
review_reject(fn()=>vp3_phone_media_chunk_v1($pdo,$phone['token'],$fields($declinedId,1,$png),$png),409,'old selection cannot answer a newly reassigned version of the same task');
$revokeId=$taskCreate('Revoke access');$ownerCall('task_assign',$op($revokeId,1,['device_id'=>$binding['device_id']]));$holderCall('production_accept',['task_id'=>$revokeId,'operation_id'=>$id(),'expected_revision'=>2,'note'=>'']);
vp3_phone_editor_owner_v1($pdo,1,$binding+['expected_revision'=>1,'enabled'=>false]);vp3_phone_editor_owner_v1($pdo,1,$binding+['expected_revision'=>2,'enabled'=>true]);
review_reject(fn()=>vp3_phone_media_chunk_v1($pdo,$phone['token'],array_replace($fields($revokeId,1,$png),['editor_revision'=>3]),$png),409,'re-enabling Editor never revives an earlier assignment grant');
review_ok($holderCall('production_tasks',[])['tasks']===[],'holder reads do not disclose assignments from a superseded Editor grant');
$ownerCall('production_archive',$op($pid,2));$archived=$ownerCall('detail',['id'=>$pid]);review_ok($archived['production']['state']==='archived'&&$archived['progress']['completed']===1&&$archived['progress']['required']===1,'archive cancels unfinished work while preserving approved progress');
$ownerCall('production_restore',$op($pid,3));review_ok(vp3_production_row_v1($pdo,1,'task',$declinedId)['state']==='cancelled','restore never revives cancelled tasks or their saved upload authority');
review_ok(count($ownerCall('detail',['id'=>$pid])['recent_activity'])>8,'durable task activity survives cancellation and archive');
review_ok((int)$pdo->query('SELECT COUNT(*) FROM user_media_assets')->fetchColumn()===3,'history and archive never delete accepted original or retake media');
$seen=[];for($i=0;$i<33;$i++){$pageTask=$taskCreate('Page task '.$i);$ownerCall('task_assign',$op($pageTask,1,['device_id'=>$binding['device_id']]));}
$cursor='';do{$page=$holderCall('production_tasks',$cursor!==''?['before'=>$cursor]:[]);foreach($page['tasks'] as $item){if(isset($seen[$item['id']]))throw new LogicException('Duplicate paginated assignment');$seen[$item['id']]=true;}$cursor=$page['next'];}while($cursor!=='');
review_ok(count($seen)===33,'holder pagination reads every current assignment once, beyond the first 30');
$pastGrantPage=$holderCall('production_tasks',['before'=>$revokeId]);review_ok(is_array($pastGrantPage['tasks'])&&!in_array($revokeId,array_column($pastGrantPage['tasks'],'id'),true),'an older hidden grant can anchor its own phone page cursor without disclosing old task content');
$missingProject=$taskCreate('Missing pinned project');$ownerCall('task_assign',$op($missingProject,1,['device_id'=>$binding['device_id']]));$holderCall('production_accept',['task_id'=>$missingProject,'operation_id'=>$id(),'expected_revision'=>2,'note'=>'']);vp3_phone_sql_v1($pdo,'DELETE FROM video_editor_projects WHERE id=?',[$elsewhere['project_id']]);$missingFields=$fields($missingProject,1,$png);$missingFields['editor_revision']=3;$missing=vp3_phone_media_chunk_v1($pdo,$phone['token'],$missingFields,$png);
review_ok($missing['routing']['state']==='needs_review'&&$missing['routing']['reason']==='project_unavailable','deleted assigned project retains media for owner review without silently retargeting');
$missingView=vp3_production_task_view_v1($pdo,1,vp3_production_row_v1($pdo,1,'task',$missingProject));review_ok($missingView['project_unavailable']&&$missingView['project_id']===0,'owner task status flags deleted project placement without a stale editor link');
$ownerCall('production_save',$op($pid,4,['title'=>'Restored production','brief'=>'','project_id'=>0]));
if($mysql){
    $raceTask=$taskCreate('Concurrent assignment');$raceFields=$op($raceTask,1,['device_id'=>$binding['device_id']]);
    $race=static function(array $jobs)use($dsn){$workers=[];foreach($jobs as $job){$p=proc_open([PHP_BINARY,__FILE__,'--worker'],[['pipe','r'],['pipe','w'],['pipe','w']],$pipes);fwrite($pipes[0],json_encode(['root'=>STONEFELLOW_ROOT,'dsn'=>$dsn]+$job,JSON_THROW_ON_ERROR)."\n");fflush($pipes[0]);if(trim((string)fgets($pipes[1]))!=='READY')throw new LogicException('worker not ready');$workers[]=[$p,$pipes];}foreach($workers as [, $pipes]){fwrite($pipes[0],"GO\n");fclose($pipes[0]);}$out=[];foreach($workers as [$p,$pipes]){$line=trim(stream_get_contents($pipes[1]));$err=stream_get_contents($pipes[2]);fclose($pipes[1]);fclose($pipes[2]);if(proc_close($p)!==0||$err!=='')throw new LogicException($err);$out[]=json_decode($line,true,512,JSON_THROW_ON_ERROR);}return $out;};
    $jobs=[['kind'=>'owner','action'=>'task_assign','fields'=>$raceFields],['kind'=>'owner','action'=>'task_assign','fields'=>$raceFields]];$out=$race($jobs);review_ok($out[0]['ok']&&$out[1]['ok']&&($out[0]['result']['replayed']!==$out[1]['result']['replayed']),'native MySQL concurrent identical assignments yield one write and one replay');
    $raceAccepted=['device_id'=>$binding['device_id'],'generation'=>$binding['generation'],'task_id'=>$raceTask,'operation_id'=>$id(),'expected_revision'=>2,'note'=>''];$out=$race([['kind'=>'holder','token'=>$phone['token'],'action'=>'production_accept','fields'=>$raceAccepted],['kind'=>'holder','token'=>$phone['token'],'action'=>'production_accept','fields'=>$raceAccepted]]);review_ok($out[0]['ok']&&$out[1]['ok'],'native MySQL concurrent holder retries preserve one accepted task');
    $raceBytes=$fields($raceTask,1,$padded);$raceBytes['editor_revision']=3;vp3_phone_media_chunk_v1($pdo,$phone['token'],$raceBytes,substr($padded,0,VP3_PHONE_RECORD_CHUNK_V1));
    $out=$race([['kind'=>'upload','token'=>$phone['token'],'fields'=>array_replace($raceBytes,['index'=>1]),'bytes'=>base64_encode(substr($padded,VP3_PHONE_RECORD_CHUNK_V1))],['kind'=>'owner','action'=>'task_cancel','fields'=>$op($raceTask,3)]]);
    review_ok(count(array_filter($out,static fn($x)=>$x['ok']))===1&&count(array_filter($out,static fn($x)=>!$x['ok']&&$x['code']===409))===1,'native MySQL cancellation/final-publication race has one winner and one conflict');

}
require __DIR__.'/fixtures/production-shot-assignment-cases-v1.php';
require __DIR__.'/fixtures/production-story-shots-cases-v1.php';
echo 'PRODUCTION_WORKSPACE_'.($mysql?'MYSQL_':'').'V1=PASS'.PHP_EOL;
