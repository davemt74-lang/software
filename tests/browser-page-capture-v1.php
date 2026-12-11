<?php
declare(strict_types=1);
// Production SQL, encrypted receipts, native private scope and real native effects.
// Physical model transport and extension device grants are controlled fixture boundaries.
$browserGrant=true;
function vp3_extension_session_has_capability_v2001(array $session,string $cap): bool {return $GLOBALS['browserGrant']&&in_array($cap,$session['capabilities'],true);}
define('VP3_CURIOSITY_ANALYSIS_FIXTURE',true);
require __DIR__.'/agent-curiosity-analysis-v1.php';
function cc_check(bool $ok,string $message):void{canvas_pipeline_check($ok,$message);}
function cc_reject(callable $fn,string $message):void{try{$fn();}catch(RuntimeException|DomainException|InvalidArgumentException $error){if($error instanceof PDOException)throw $error;cc_check(true,$message);return;}throw new RuntimeException('Expected rejection: '.$message);}
require_once dirname(__DIR__).'/includes/browser-page-capture-v1.php';
require_once dirname(__DIR__).'/includes/user-calendar-v1300.php';
require_once dirname(__DIR__).'/includes/agent-reminders-v1.php';
require_once dirname(__DIR__).'/includes/agent-task-lists-v1.php';
$pageStart=$checks;$browserGrant=true;$agent=null;$chat=14;
$mysql=$pdo->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql';
if(!column_exists('chat_conversations','artist_workspace_id'))$pdo->exec('ALTER TABLE chat_conversations ADD COLUMN artist_workspace_id INT NULL');
if($mysql)$pdo->exec('ALTER TABLE chat_conversations MODIFY id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT');
$pdo->exec("INSERT INTO chat_conversations(id,user_id,user_agent_id,title) VALUES(14,1,NULL,'System browser Chat'),(15,1,NULL,'Other system Chat')");
$auto=$mysql?'BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY':'INTEGER PRIMARY KEY AUTOINCREMENT';
$pdo->exec("CREATE TABLE user_calendar_events(id $auto,owner_user_id INT,created_by_user_id INT,created_by_agent_id INT,title VARCHAR(190),description TEXT,location VARCHAR(500),start_at_utc DATETIME,end_at_utc DATETIME,timezone VARCHAR(80),all_day INT,source VARCHAR(32),source_reference VARCHAR(190),status VARCHAR(24),cancelled_at DATETIME,created_at DATETIME DEFAULT CURRENT_TIMESTAMP,updated_at DATETIME DEFAULT CURRENT_TIMESTAMP)");
vp3_task_lists_schema_v1($pdo);
reminder_schema_v1($pdo);
$pdo->exec("CREATE TABLE IF NOT EXISTS artist_transcript_folders_v177(id INT PRIMARY KEY,created_by_user_id INT,folder_name VARCHAR(100),sort_order INT DEFAULT 0,created_at DATETIME DEFAULT CURRENT_TIMESTAMP,updated_at DATETIME DEFAULT CURRENT_TIMESTAMP)");
$pdo->exec("INSERT INTO artist_transcript_folders_v177(id,created_by_user_id,folder_name) VALUES(1,1,'Browser research'),(2,2,'Other owner')");
$pdo->exec("CREATE TABLE IF NOT EXISTS knowledge_items(id $auto,track_id INT NULL,folder_id INT NULL,title VARCHAR(190),description TEXT,file_name VARCHAR(190),file_path TEXT,file_type VARCHAR(50),mime_type VARCHAR(50),file_size INT,content_text MEDIUMTEXT,visibility VARCHAR(20),is_published INT,created_by_user_id INT,knowledge_scope VARCHAR(20),created_at DATETIME DEFAULT CURRENT_TIMESTAMP,updated_at DATETIME DEFAULT CURRENT_TIMESTAMP)");
$pdo->exec("CREATE TABLE IF NOT EXISTS knowledge_chunks(id $auto,knowledge_id BIGINT,chunk_index INT,chunk_text TEXT)");

foreach(['track_id'=>'INT NULL','folder_id'=>'INT NULL','description'=>'TEXT','file_name'=>'VARCHAR(190)','file_path'=>'TEXT','file_type'=>'VARCHAR(50)','mime_type'=>'VARCHAR(50)','file_size'=>'INT','visibility'=>'VARCHAR(20)','is_published'=>'INT','created_by_user_id'=>'INT','knowledge_scope'=>'VARCHAR(20)'] as $column=>$type)if(!column_exists('knowledge_items',$column))$pdo->exec('ALTER TABLE knowledge_items ADD COLUMN '.$column.' '.$type);
if($mysql){$pdo->exec('ALTER TABLE knowledge_items MODIFY id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT');$pdo->exec('ALTER TABLE knowledge_chunks MODIFY id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT');}
$captureResult=['coverage'=>'partial','summary'=>'A camera workshop needs a reviewed preparation plan.','extracted_text'=>'Workshop December 12 at 10:00.','product_query'=>'Example Camera','dates'=>[]];

$session=['user_id'=>1,'device_id'=>'selected-page-fixture','capabilities'=>['agent.message','knowledge.write','task.propose','team.share.create']];
$live=static fn():bool=>$GLOBALS['browserGrant'];browser_page_capture_install_v1($pdo);
$input=['conversation_id'=>$chat,'request_id'=>str_repeat('a',32),'source'=>['url'=>'https://example.test/workshop?private=SOURCE_TOKEN','title'=>'Camera workshop','text'=>'Workshop December 12 at 10:00.','mode'=>'text','image'=>'','captured_at'=>'2026-11-28T18:00:00Z']];
$prepared=browser_page_prepare_v1($pdo,$owner,$session,$agent,$input,$live);
cc_check($prepared['state']==='prepared'&&$prepared['conversation_id']===$chat&&$prepared['source']['historical']===true,'A selection uses the exact private system Agent and Chat and is labelled historical');
$id=$prepared['id'];$count=(int)$pdo->query('SELECT COUNT(*) FROM browser_page_captures_v1')->fetchColumn();
cc_check(browser_page_prepare_v1($pdo,$owner,$session,$agent,$input,$live)['id']===$id&&(int)$pdo->query('SELECT COUNT(*) FROM browser_page_captures_v1')->fetchColumn()===$count,'A lost prepare reply restores one selection');
cc_reject(fn()=>browser_page_prepare_v1($pdo,$owner,$session,$agent,array_replace_recursive($input,['source'=>['text'=>'Changed selection']]),$live),'A reused request identity cannot claim different text');
cc_reject(fn()=>browser_page_prepare_v1($pdo,$owner,$session,$agent,array_replace_recursive($input,['request_id'=>str_repeat('b',32),'source'=>['url'=>'javascript:alert(1)']]),$live),'Page actions cannot accept script URLs');
cc_reject(fn()=>browser_page_prepare_v1($pdo,$owner,$session,$agent,array_replace_recursive($input,['request_id'=>str_repeat('b',32),'source'=>['url'=>'https://user:password@example.test/']]),$live),'Page sources cannot contain URL credentials');
cc_reject(fn()=>browser_page_row_v1($pdo,$owner,array_replace($session,['device_id'=>'different-device']),$agent,$id,$live),'Another paired browser cannot inherit the receipt');
cc_reject(fn()=>browser_page_row_v1($pdo,['id'=>2,'is_active'=>1],array_replace($session,['user_id'=>2]),$agent,$id,$live),'Another owner cannot inspect the receipt');
cc_reject(fn()=>browser_page_row_v1($pdo,$owner,$session,['id'=>7,'is_active'=>1],$id,$live),'Another Agent cannot inspect the receipt');
$beforeChats=(int)$pdo->query('SELECT COUNT(*) FROM chat_conversations')->fetchColumn();$new=array_replace($input,['conversation_id'=>0,'request_id'=>str_repeat('c',32)]);
$fresh=browser_page_prepare_v1($pdo,$owner,$session,$agent,$new,$live);$again=browser_page_prepare_v1($pdo,$owner,$session,$agent,$new,$live);
cc_check($fresh['conversation_id']===$chat&&$fresh['conversation_id']===$again['conversation_id']&&(int)$pdo->query('SELECT COUNT(*) FROM chat_conversations')->fetchColumn()===$beforeChats,'An unaddressed capture and its retry use the first private Chat without opening another');
$calls=0;$model=static function($prompt,$service,$control,$images)use(&$calls,$captureResult):array{
    ++$calls;cc_check($service['service']==='conversation'&&$service['background']===false&&$service['stage']===BROWSER_PAGE_CAPTURE_V1,'Page analysis uses the foreground Conversation service');
    cc_check(!str_contains($prompt,'SOURCE_TOKEN')&&str_contains($prompt,'example.test')&&$control['browser_page_capture']===true,'Only the selected area and source domain enter the model, without the private page URL');
    ($control['before_browser_capture_dispatch'])();return ['ok'=>true,'answer'=>json_encode($captureResult,JSON_THROW_ON_ERROR)];
};
$ready=browser_page_analyze_v1($pdo,$owner,$session,$agent,$id,['timezone'=>'America/Phoenix'],$live,$model);
cc_check($ready['state']==='ready'&&$ready['result']['coverage']==='partial'&&$calls===1,'One claimed selected-text interpretation is saved with coverage');
cc_check(browser_page_analyze_v1($pdo,$owner,$session,$agent,$id,[],$live,$model)['state']==='ready'&&$calls===1,'Analysis retry and status recovery reuse the paid result');
$stored=$pdo->query("SELECT * FROM browser_page_captures_v1 WHERE id='$id'")->fetch(PDO::FETCH_ASSOC);
cc_check(!str_contains(json_encode($stored),'SOURCE_TOKEN')&&!str_contains(json_encode($stored),'Camera workshop'),'Persisted source and model results are encrypted');
$photo='data:image/jpeg;base64,'.trim(file_get_contents(__DIR__.'/fixtures/tv-frame.b64'));
$picture=browser_page_prepare_v1($pdo,$owner,$session,$agent,array_replace_recursive($input,['request_id'=>str_repeat('d',32),'source'=>['mode'=>'photo','image'=>$photo]]),$live);
cc_reject(fn()=>browser_page_analyze_v1($pdo,$owner,$session,$agent,$picture['id'],['image'=>'data:image/jpeg;base64,AA=='],$live,$model),'A substituted or invalid photo cannot enter the saved request');
$photoCalls=0;$photoModel=static function($prompt,$service,$control,$images)use(&$photoCalls,$photo,$captureResult):array{++$photoCalls;cc_check($images===[$photo],'Photo analysis receives only its exact bounded JPEG');($control['before_browser_capture_dispatch'])();return ['ok'=>true,'answer'=>json_encode($captureResult,JSON_THROW_ON_ERROR)];};
$photoReady=browser_page_analyze_v1($pdo,$owner,$session,$agent,$picture['id'],['image'=>$photo],$live,$photoModel);
cc_check($photoReady['state']==='ready'&&$photoCalls===1&&!str_contains(json_encode($pdo->query("SELECT * FROM browser_page_captures_v1 WHERE id='{$picture['id']}'")->fetch()),$photo),'Screenshot pixels are not stored in analysis receipts');
$bad=browser_page_prepare_v1($pdo,$owner,$session,$agent,array_replace($input,['request_id'=>str_repeat('e',32)]),$live);$badCalls=0;
$badModel=static function($prompt,$service,$control)use(&$badCalls):array{++$badCalls;($control['before_browser_capture_dispatch'])();return ['ok'=>true,'answer'=>'received malformed analysis'];};
cc_reject(fn()=>browser_page_analyze_v1($pdo,$owner,$session,$agent,$bad['id'],[],$live,$badModel),'Malformed paid responses fail validation');
$badRow=browser_page_public_v1(browser_page_row_v1($pdo,$owner,$session,$agent,$bad['id'],$live));
cc_check($badRow['state']==='failed'&&$badRow['received_answer']==='received malformed analysis','The received answer is retained before validation');
browser_page_analyze_v1($pdo,$owner,$session,$agent,$bad['id'],[],$live,$badModel);cc_check($badCalls===1,'A failed received attempt is never silently redispatched');
$late=browser_page_prepare_v1($pdo,$owner,$session,$agent,array_replace($input,['request_id'=>str_repeat('f',32)]),$live);
$lateModel=static function($prompt,$service,$control)use($captureResult):array{($control['before_browser_capture_dispatch'])();$GLOBALS['browserGrant']=false;return ['ok'=>true,'answer'=>json_encode($captureResult,JSON_THROW_ON_ERROR)];};
cc_reject(fn()=>browser_page_analyze_v1($pdo,$owner,$session,$agent,$late['id'],[],$live,$lateModel),'Revocation during inference fences the received result');
cc_reject(fn()=>browser_page_row_v1($pdo,$owner,$session,$agent,$id,$live),'Revoked browser access also withdraws old results');$browserGrant=true;
$lateRow=browser_page_public_v1(browser_page_row_v1($pdo,$owner,$session,$agent,$late['id'],$live));cc_check($lateRow['state']==='failed'&&$lateRow['received_answer']!==''&&$lateRow['result']===null,'Late private results retain accounting evidence without committing stale analysis');
$calendarFields=['title'=>'Workshop from browser','date'=>'2027-12-12','start_time'=>'10:00','end_date'=>'2027-12-12','end_time'=>'11:00','timezone'=>'America/Phoenix','location'=>''];
$calendar=browser_page_save_v1($pdo,$owner,$session,$agent,$id,'calendar',$calendarFields,$live);$replay=browser_page_save_v1($pdo,$owner,$session,$agent,$id,'calendar',array_reverse($calendarFields,true),$live);
cc_check($calendar['id']>0&&$calendar['id']===$replay['id']&&$replay['replayed'],'A reviewed calendar save and reordered retry create one canonical event');
$q=$pdo->prepare('SELECT description FROM user_calendar_events WHERE id=? AND owner_user_id=1');$q->execute([$calendar['id']]);cc_check(str_contains((string)$q->fetchColumn(),'Workshop December 12'),'The real calendar event retains source provenance');
cc_reject(fn()=>browser_page_save_v1($pdo,$owner,$session,$agent,$id,'calendar',array_replace($calendarFields,['timezone'=>'not-a-zone']),$live),'Calendar validation uses the native timezone/range kernel');
$reminder=browser_page_save_v1($pdo,$owner,$session,$agent,$id,'reminder',['title'=>'Browser workshop reminder','start_local'=>'2027-12-12T09:30','timezone'=>'America/Phoenix'],$live);
cc_check($reminder['id']>0&&(int)$pdo->query('SELECT COUNT(*) FROM agent_reminders_v1 WHERE id='.(int)$reminder['id'].' AND owner_user_id=1')->fetchColumn()===1,'Reminder saving uses the canonical reminder kernel');
$task=browser_page_save_v1($pdo,$owner,$session,$agent,$id,'task',['title'=>'Browser workshop preparation','notes'=>'Review the equipment.'],$live);
cc_check($task['id']>0&&(int)$pdo->query('SELECT COUNT(*) FROM agent_memory_items WHERE id='.(int)$task['id'].' AND user_id=1')->fetchColumn()===1,'Task saving uses the scoped canonical Brain task');
cc_reject(fn()=>browser_page_save_v1($pdo,$owner,array_replace($session,['capabilities'=>['agent.message']]),$agent,$id,'task',['title'=>'Forbidden','notes'=>''],$live),'A browser without task permission cannot save a task');
cc_reject(fn()=>browser_page_save_v1($pdo,$owner,array_replace($session,['capabilities'=>['agent.message']]),$agent,$id,'knowledge',['title'=>'Forbidden','notes'=>'No','folder_id'=>0],$live),'A browser without Knowledge permission cannot save Knowledge');
$knowledge=browser_page_save_v1($pdo,$owner,$session,$agent,$id,'knowledge',['title'=>'Workshop note','notes'=>'Keep this source for research.','folder_id'=>1],$live);
$q=$pdo->prepare('SELECT * FROM knowledge_items WHERE id=?');$q->execute([$knowledge['id']]);$note=$q->fetch(PDO::FETCH_ASSOC);cc_check((int)$note['created_by_user_id']===1&&(int)$note['folder_id']===1&&$note['visibility']==='private'&&str_contains($note['content_text'],'example.test'),'Knowledge saves use the real owner folder and native private indexing');
cc_reject(fn()=>browser_page_save_v1($pdo,$owner,$session,$agent,$id,'knowledge',['title'=>'Other folder','notes'=>'No','folder_id'=>2],$live),'Foreign Knowledge folders are rejected by the canonical kernel');
$state=browser_page_public_v1(browser_page_row_v1($pdo,$owner,$session,$agent,$id,$live));cc_check(count($state['saved_actions'])===4,'Saved action references retain native IDs rather than new task or calendar stores');
$browserGrant=false;cc_reject(fn()=>browser_page_save_v1($pdo,$owner,$session,$agent,$id,'calendar',$calendarFields,$live),'Even replayed saves require live browser authority');$browserGrant=true;

$expiry=browser_page_prepare_v1($pdo,$owner,$session,$agent,array_replace($input,['request_id'=>str_repeat('1',32)]),$live);
$pdo->prepare("UPDATE browser_page_captures_v1 SET state='dispatching',lease_epoch=? WHERE id=?")->execute([time()-1,$expiry['id']]);
$expired=browser_page_status_v1($pdo,$owner,$session,$agent,$expiry['id'],$live);cc_check($expired['state']==='failed'&&$expired['reason']==='interrupted','Status recovery expires an unknown old dispatch without another physical attempt');
$beforeCalls=$calls;browser_page_analyze_v1($pdo,$owner,$session,$agent,$expiry['id'],[],$live,$model);cc_check($calls===$beforeCalls,'Expired attempts remain inspectable without another dispatch');
$lateExpiry=browser_page_prepare_v1($pdo,$owner,$session,$agent,array_replace($input,['request_id'=>str_repeat('2',32)]),$live);
$expiredModel=static function($prompt,$service,$control)use($pdo,$lateExpiry,$owner,$session,$agent,$live,$captureResult):array{($control['before_browser_capture_dispatch'])();$pdo->prepare('UPDATE browser_page_captures_v1 SET lease_epoch=? WHERE id=?')->execute([time()-1,$lateExpiry['id']]);browser_page_status_v1($pdo,$owner,$session,$agent,$lateExpiry['id'],$live);return ['ok'=>true,'answer'=>json_encode($captureResult,JSON_THROW_ON_ERROR)];};
$recovered=browser_page_analyze_v1($pdo,$owner,$session,$agent,$lateExpiry['id'],[],$live,$expiredModel);cc_check($recovered['state']==='ready','The already-claimed physical response can finish after lease expiry');
$rollbackFields=array_replace($calendarFields,['title'=>'Atomic rollback event']);$guard=static function()use($pdo):bool{return (int)$pdo->query("SELECT COUNT(*) FROM user_calendar_events WHERE title='Atomic rollback event'")->fetchColumn()===0;};
cc_reject(fn()=>browser_page_save_v1($pdo,$owner,$session,$agent,$id,'calendar',$rollbackFields,$guard),'A final authority change rolls the canonical effect back');
cc_check((int)$pdo->query("SELECT COUNT(*) FROM user_calendar_events WHERE title='Atomic rollback event'")->fetchColumn()===0,'An uncommitted calendar effect is never reported as saved');
if($mysql){
    cc_check(function_exists('pcntl_fork')&&function_exists('pcntl_exec'),'Native parallel save acceptance has process isolation available');
    $raceFields=array_replace($calendarFields,['title'=>'Concurrent selected page save']);$file=tempnam(sys_get_temp_dir(),'orb-native-race-');unlink($file);$database=(string)$pdo->query('SELECT DATABASE()')->fetchColumn();$raceDsn=preg_replace('/;?dbname=[^;]*/','',(string)getenv('VP3_TEST_MYSQL_DSN')).';dbname='.$database;
    $pid=pcntl_fork();if($pid===-1)throw new RuntimeException('Could not fork the native race fixture');
    if($pid===0){
        try{$GLOBALS['pdo']=new PDO($raceDsn,getenv('VP3_TEST_MYSQL_USER')?:null,getenv('VP3_TEST_MYSQL_PASS')?:null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);$child=browser_page_save_v1($GLOBALS['pdo'],$owner,$session,$agent,$id,'calendar',$raceFields,$live);file_put_contents($file,json_encode($child,JSON_THROW_ON_ERROR));}
        catch(Throwable $e){file_put_contents($file,json_encode(['error'=>get_class($e).': '.$e->getMessage()]));}
        pcntl_exec('/bin/true');posix_kill(getmypid(),9);
    }
    $parent=browser_page_save_v1($pdo,$owner,$session,$agent,$id,'calendar',$raceFields,$live);pcntl_waitpid($pid,$status);$child=json_decode((string)file_get_contents($file),true,32,JSON_THROW_ON_ERROR);unlink($file);
    cc_check(!isset($child['error'])&&$parent['id']===$child['id']&&(int)$pdo->query("SELECT COUNT(*) FROM user_calendar_events WHERE title='Concurrent selected page save'")->fetchColumn()===1,'Competing native MySQL saves serialize to one canonical event and receipt');
}
echo 'BROWSER_PAGE_CAPTURE=PASS ('.($checks-$pageStart).' checks, '.($mysql?'mysql':'sqlite').')'.PHP_EOL;
