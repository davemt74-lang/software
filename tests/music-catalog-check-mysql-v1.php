<?php
declare(strict_types=1);

/** Native MySQL only. New check-table inserts, binding/recovery and current
 * source authority run on actual independent connections and InnoDB locks. */
$catalogCheckDsn=getenv('MUSIC_TEST_MYSQL_DSN')?:'';
if(!str_starts_with($catalogCheckDsn,'mysql:')||!in_array('mysql',PDO::getAvailableDrivers(),true))throw new RuntimeException('Native MUSIC_TEST_MYSQL_DSN and PDO MySQL are required; no native evidence was produced.');
define('MUSIC_PERFORMANCE_TEST_LIBRARY_ONLY',true);
require_once __DIR__.'/music-performance-v1.php';
require_once dirname(__DIR__).'/includes/music-catalog-review-v1.php';
require_once dirname(__DIR__).'/includes/music-catalog-review-chat-v1.php';
require_once dirname(__DIR__).'/includes/user-agent-system-v236.php';
require_once dirname(__DIR__).'/includes/agent-chat-boundary-v380.php';

class MusicCatalogCheckNativeStatement extends PDOStatement
{
    protected function __construct(){}
    public function execute(?array $params=null): bool
    {
        if(in_array('vp3_music_catalog_review_list_v1',array_column(debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS),'function'),true))
            $GLOBALS['catalogCheckNativeScanSql']=($GLOBALS['catalogCheckNativeScanSql']??0)+1;
        $job=$GLOBALS['catalogCheckNativeJob']??null;
        $locking=is_array($job)&&str_ends_with($this->queryString,' FOR UPDATE')&&(
            ($job['lock']??'')==='user'&&$this->queryString==='SELECT id FROM users WHERE id=? FOR UPDATE'
            ||($job['lock']??'')==='result'&&$this->queryString==='SELECT * FROM music_catalog_review_results_v1 WHERE id=? FOR UPDATE');
        if($locking)file_put_contents($job['directory'].'/'.$job['name'].'.attempt','1');
        $ok=parent::execute($params);
        if($locking&&!empty($job['hold'])){
            file_put_contents($job['directory'].'/'.$job['name'].'.held','1');
            catalog_check_native_wait(static fn():bool=>is_file($job['directory'].'/'.$job['name'].'.release'),'held native row release');
        }
        return $ok;
    }
}
function catalog_check_native_connection(): PDO
{
    $pdo=new PDO((string)getenv('MUSIC_TEST_MYSQL_DSN'),getenv('MUSIC_TEST_MYSQL_USER')?:'',getenv('MUSIC_TEST_MYSQL_PASSWORD')?:'',[
        PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC,PDO::ATTR_EMULATE_PREPARES=>false]);
    if(!preg_match('/^vp3_music_test[a-zA-Z0-9_]*$/D',(string)$pdo->query('SELECT DATABASE()')->fetchColumn()))throw new RuntimeException('Use an isolated vp3_music_test database.');
    $pdo->exec("SET SESSION time_zone='+00:00'");$pdo->exec('SET SESSION innodb_lock_wait_timeout=12');
    $pdo->setAttribute(PDO::ATTR_STATEMENT_CLASS,[MusicCatalogCheckNativeStatement::class]);return $pdo;
}
function catalog_check_native_assert(bool $value,string $label): void
{if(!$value)throw new RuntimeException($label);$GLOBALS['catalogCheckNativeChecks']=($GLOBALS['catalogCheckNativeChecks']??0)+1;}
function catalog_check_native_wait(callable $test,string $label): void
{$until=microtime(true)+12;do{if($test())return;usleep(20000);}while(microtime(true)<$until);throw new RuntimeException('Timed out waiting for '.$label.'.');}
function catalog_check_native_reset(PDO $pdo): void
{
    if(!preg_match('/^vp3_music_test[a-zA-Z0-9_]*$/D',(string)$pdo->query('SELECT DATABASE()')->fetchColumn()))throw new RuntimeException('Isolated native database required.');
    if($pdo->inTransaction())$pdo->rollBack();$pdo->exec('SET FOREIGN_KEY_CHECKS=0');
    try{foreach($pdo->query('SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE()')->fetchAll(PDO::FETCH_COLUMN) as $table){
        if(!preg_match('/^[a-zA-Z0-9_]+$/D',$table))throw new RuntimeException('Unexpected native fixture table.');$pdo->exec('DROP TABLE `'.$table.'`');
    }}finally{$pdo->exec('SET FOREIGN_KEY_CHECKS=1');}
}
function catalog_check_native_persist(PDO $pdo,array $tool,int $cid,int $mid): int
{
    $GLOBALS['catalogCheckNativeCallbacks']=($GLOBALS['catalogCheckNativeCallbacks']??0)+1;
    $context=['music_catalog_check_v1'=>$tool['music_catalog_check_v1'],'music_catalog_check_private_v1'=>true,
        'chat_user_message_id'=>$mid,'skip_brain_archive'=>true];
    $pdo->prepare("INSERT INTO chat_messages(conversation_id,user_id,role,message,context_json) VALUES(?,NULL,'assistant',?,?)")
        ->execute([$cid,'A private Music Workspace catalog check is available in this Chat.',json_encode($context,JSON_THROW_ON_ERROR)]);
    return (int)$pdo->lastInsertId();
}
function catalog_check_native_unbound(PDO $pdo,array $user,string $query): array
{
    $pdo->prepare("INSERT INTO chat_messages(conversation_id,user_id,role,message,context_json) VALUES(14,1,'user',?,'{}')")->execute([$query]);$mid=(int)$pdo->lastInsertId();$key=music_song_metadata_v1_uuid();
    $result=vp3_music_catalog_check_check_v1($pdo,$user,7,14,['workspace_id'=>330,'filters'=>[]],
        ['kind'=>'chat','request_id'=>$key,'requested_conversation_id'=>0,'chat_user_message_id'=>$mid,'query_hash'=>hash('sha256',$query)]);
    return ['key'=>$key,'mid'=>$mid,'query'=>$query,'result'=>$result,'tool'=>vp3_music_catalog_check_chat_tool_v1($result['check'])];
}
function catalog_check_native_spawn(array $job,string $name,string $directory): mixed
{
    $job+=['name'=>$name,'directory'=>$directory,'root'=>STONEFELLOW_ROOT];file_put_contents($directory.'/'.$name.'.job',json_encode($job,JSON_THROW_ON_ERROR));
    $process=proc_open([getenv('VP3_PHP_BINARY')?:PHP_BINARY,__FILE__,'--worker',$directory.'/'.$name.'.job'],
        [0=>['file','/dev/null','r'],1=>['file',$directory.'/'.$name.'.out','w'],2=>['file',$directory.'/'.$name.'.err','w']],$pipes);
    if(!is_resource($process))throw new RuntimeException('Could not launch an independent native check worker.');return $process;
}
function catalog_check_native_result(string $directory,string $name,bool $success=true): array
{
    catalog_check_native_wait(static fn():bool=>is_file($directory.'/'.$name.'.result'),$name.' completion');
    $result=json_decode(file_get_contents($directory.'/'.$name.'.result'),true,64,JSON_THROW_ON_ERROR);
    catalog_check_native_assert(($result['ok']??false)===$success,$name.' outcome: '.json_encode($result,JSON_THROW_ON_ERROR));return $result;
}
function catalog_check_native_contended(PDO $observer,string $directory,string $name): void
{
    catalog_check_native_wait(static fn():bool=>is_file($directory.'/'.$name.'.attempt'),$name.' locking statement');
    $id=(int)file_get_contents($directory.'/'.$name.'.connection');
    catalog_check_native_wait(static function()use($observer,$id):bool{
        $q=$observer->prepare("SELECT COUNT(*) FROM information_schema.INNODB_TRX WHERE trx_mysql_thread_id=? AND trx_state='LOCK WAIT'");$q->execute([$id]);if((int)$q->fetchColumn()===1)return true;
        $status=$observer->query('SHOW ENGINE INNODB STATUS')->fetch(PDO::FETCH_ASSOC);
        foreach(preg_split('/(?=---TRANSACTION )/',(string)($status['Status']??''))?:[] as $transaction)
            if(str_contains($transaction,'LOCK WAIT')&&preg_match('/(?:MySQL|MariaDB) thread id\s+'.$id.',/',$transaction))return true;
        return false;
    },$name.' actual InnoDB lock wait');
}

if(($argv[1]??'')==='--worker'){
    $job=json_decode((string)file_get_contents($argv[2]),true,64,JSON_THROW_ON_ERROR);define('STONEFELLOW_ROOT',$job['root']);
    try{
        $pdo=catalog_check_native_connection();$GLOBALS['musicPerformanceTestPdo']=$pdo;$GLOBALS['catalogCheckNativeJob']=$job;
        $GLOBALS['catalogCheckNativeScanSql']=0;$GLOBALS['catalogCheckNativeCallbacks']=0;
        $connection=(int)$pdo->query('SELECT CONNECTION_ID()')->fetchColumn();file_put_contents($job['directory'].'/'.$job['name'].'.connection',(string)$connection);
        $user=['id'=>1];$principal=vp3_agent_chat_principal_v380($user,vp3_agent_chat_resolve_agent_v380($pdo,$user,7));
        $value=match($job['action']){
            'check'=>vp3_music_catalog_check_check_v1($pdo,$user,7,14,$job['request'],$job['context']),
            'bind'=>vp3_music_catalog_check_chat_bind_reply_v1($pdo,$user,$principal,14,$job['tool'],'catalog_check_native_persist'),
            'recover'=>vp3_music_catalog_check_chat_replay_v1($pdo,$user,7,$job['key'],0,$job['query'],'catalog_check_native_persist'),
            default=>throw new RuntimeException('Unknown native catalog-check worker.')};
        $result=['ok'=>true,'connection_id'=>$connection,'result'=>$value,'scan_sql'=>$GLOBALS['catalogCheckNativeScanSql'],'callbacks'=>$GLOBALS['catalogCheckNativeCallbacks']];
    }catch(Throwable $error){$result=['ok'=>false,'code'=>(int)$error->getCode(),'error'=>get_class($error).': '.$error->getMessage()];}
    $target=$job['directory'].'/'.$job['name'].'.result';file_put_contents($target.'.tmp',json_encode($result,JSON_THROW_ON_ERROR));rename($target.'.tmp',$target);exit(0);
}

$pdo=catalog_check_native_connection();$GLOBALS['musicPerformanceTestPdo']=$pdo;
if((int)$pdo->query('SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE()')->fetchColumn()!==0)throw new RuntimeException('Use an empty disposable native database.');
$root=sys_get_temp_dir().'/vp3-catalog-check-native-'.bin2hex(random_bytes(8));mkdir($root,0700);define('STONEFELLOW_ROOT',$root);
$processes=[];
try{
    $fixture=music_performance_test_boot_v1($pdo);$user=$fixture['user'];$principal=$fixture['principal'];
    $pdo->setAttribute(PDO::ATTR_STATEMENT_CLASS,[MusicCatalogCheckNativeStatement::class]);
    vp3_music_catalog_review_schema_v1($pdo);vp3_music_catalog_check_schema_v1($pdo);vp3_music_catalog_check_schema_v1($pdo);
    catalog_check_native_assert(vp3_music_catalog_check_ready_v1($pdo)&&!$pdo->getAttribute(PDO::ATTR_EMULATE_PREPARES),'Actual native schema is installed idempotently with native prepares.');
    $key=music_song_metadata_v1_uuid();$request=['workspace_id'=>330,'filters'=>[]];
    $context=['kind'=>'api','request_id'=>$key,'requested_conversation_id'=>14,'chat_user_message_id'=>0];
    $job=['action'=>'check','request'=>$request,'context'=>$context,'lock'=>'user'];
    $processes[]=catalog_check_native_spawn($job+['hold'=>true],'check-first',$root);
    catalog_check_native_wait(static fn():bool=>is_file($root.'/check-first.held'),'first insert transaction row lock');
    $processes[]=catalog_check_native_spawn($job,'check-retry',$root);catalog_check_native_contended($pdo,$root,'check-retry');
    file_put_contents($root.'/check-first.release','1');$first=catalog_check_native_result($root,'check-first');$retry=catalog_check_native_result($root,'check-retry');
    catalog_check_native_assert($first['connection_id']!==$retry['connection_id'],'Competing check inserts use genuinely distinct connections.');
    catalog_check_native_assert(!$first['result']['replayed']&&$retry['result']['replayed'],'The overlapping same-key check has one creator and one exact replay.');
    catalog_check_native_assert($first['result']['check']['reference']===$retry['result']['check']['reference']&&$first['result']['check']['result_hash']===$retry['result']['check']['result_hash'],'Same-key competition preserves one exact immutable reference/hash.');
    catalog_check_native_assert((int)$pdo->query('SELECT COUNT(*) FROM music_catalog_review_results_v1')->fetchColumn()===1,'The same-key native race inserts only one saved check.');
    foreach($processes as $process)proc_close($process);$processes=[];

    $unbound=catalog_check_native_unbound($pdo,$user,'Check catalog metadata for workspace 330');
    $before=vp3_music_catalog_check_row_v1($pdo,$unbound['result']['check']['reference']);$messages=(int)$pdo->query('SELECT COUNT(*) FROM chat_messages')->fetchColumn();
    $processes[]=catalog_check_native_spawn(['action'=>'bind','tool'=>$unbound['tool'],'lock'=>'result','hold'=>true],'normal-bind',$root);
    catalog_check_native_wait(static fn():bool=>is_file($root.'/normal-bind.held'),'normal binder row lock');
    $processes[]=catalog_check_native_spawn(['action'=>'recover','key'=>$unbound['key'],'query'=>$unbound['query'],'lock'=>'result'],'crash-recovery',$root);
    catalog_check_native_contended($pdo,$root,'crash-recovery');file_put_contents($root.'/normal-bind.release','1');
    $bound=catalog_check_native_result($root,'normal-bind');$recovered=catalog_check_native_result($root,'crash-recovery');
    catalog_check_native_assert($bound['connection_id']!==$recovered['connection_id'],'Normal completion and pre-bind crash recovery overlap on separate connections.');
    catalog_check_native_assert($bound['callbacks']+$recovered['callbacks']===1,'The real saved-check row lock permits exactly one assistant INSERT callback.');
    catalog_check_native_assert($bound['result']['assistant_message_id']===$recovered['result']['assistant_message_id']&&$bound['result']['user_message_id']===$unbound['mid']&&$recovered['result']['user_message_id']===$unbound['mid'],'Both paths return the same original user and assistant identities.');
    catalog_check_native_assert($bound['scan_sql']+$recovered['scan_sql']===0,'Concurrent binding and recovery perform zero full catalog scan SQL.');
    $after=vp3_music_catalog_check_row_v1($pdo,$unbound['result']['check']['reference']);$after['assistant_message_id']=null;
    catalog_check_native_assert($after===$before&&(int)$pdo->query('SELECT COUNT(*) FROM chat_messages')->fetchColumn()===$messages+1,'Binding preserves the immutable stored request, CID0, bounded references, coverage and result hash.');
    foreach($processes as $process)proc_close($process);$processes=[];

    $interrupted=catalog_check_native_unbound($pdo,$user,'Check catalog metadata for workspace 330 after interrupted binding');
    $stored=vp3_music_catalog_check_row_v1($pdo,$interrupted['result']['check']['reference']);$messages=(int)$pdo->query('SELECT COUNT(*) FROM chat_messages')->fetchColumn();
    $pdo->exec("CREATE TRIGGER fixture_catalog_check_bind BEFORE UPDATE ON music_catalog_review_results_v1 FOR EACH ROW BEGIN IF NEW.assistant_message_id IS NOT NULL AND OLD.assistant_message_id IS NULL THEN SET @catalog_check_inserted_assistant=(SELECT COUNT(*) FROM chat_messages); SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Controlled catalog check binding interruption'; END IF; END");
    $failed=false;try{vp3_music_catalog_check_chat_bind_reply_v1($pdo,$user,$principal,14,$interrupted['tool'],'catalog_check_native_persist');}catch(PDOException){$failed=true;}
    catalog_check_native_assert($failed&&(int)$pdo->query('SELECT @catalog_check_inserted_assistant')->fetchColumn()===$messages+1,'An actual native trigger aborts after the assistant INSERT and before the binding UPDATE.');
    catalog_check_native_assert((int)$pdo->query('SELECT COUNT(*) FROM chat_messages')->fetchColumn()===$messages&&vp3_music_catalog_check_row_v1($pdo,$interrupted['result']['check']['reference'])===$stored,'The interrupted native transaction rolls the assistant back and leaves the committed check unbound.');
    $pdo->exec('DROP TRIGGER fixture_catalog_check_bind');$scan=$GLOBALS['catalogCheckNativeScanSql']??0;
    $complete=vp3_music_catalog_check_chat_replay_v1($pdo,$user,7,$interrupted['key'],0,$interrupted['query'],'catalog_check_native_persist');
    $again=vp3_music_catalog_check_chat_replay_v1($pdo,$user,7,$interrupted['key'],0,$interrupted['query'],'catalog_check_native_persist');
    catalog_check_native_assert($complete['assistant_message_id']===$again['assistant_message_id']&&($GLOBALS['catalogCheckNativeScanSql']??0)===$scan,'Exact native crash retry binds once without a second scan.');
    $pdo->prepare('DELETE FROM chat_messages WHERE id=?')->execute([$complete['assistant_message_id']]);$messages=(int)$pdo->query('SELECT COUNT(*) FROM chat_messages')->fetchColumn();
    $denied=false;try{vp3_music_catalog_check_chat_replay_v1($pdo,$user,7,$interrupted['key'],0,$interrupted['query'],'catalog_check_native_persist');}catch(Throwable $error){$denied=$error->getCode()===404;}
    catalog_check_native_assert($denied&&(int)$pdo->query('SELECT COUNT(*) FROM chat_messages')->fetchColumn()===$messages,'A deleted bound message denies native replay and cannot be recreated.');

    $writer=catalog_check_native_connection();catalog_check_native_assert((int)$writer->query('SELECT CONNECTION_ID()')->fetchColumn()!==(int)$pdo->query('SELECT CONNECTION_ID()')->fetchColumn(),'Source/authority changes use a separate native connection.');
    $saved=$first['result']['check'];$writer->exec("UPDATE artist_catalog_tracks_v181 SET title='Changed after native check' WHERE id=3301");
    $current=vp3_music_catalog_check_read_v1($pdo,$user,7,14,$saved['reference'],$saved['result_hash']);$row=array_values(array_filter($current['items'],static fn(array $row):bool=>$row['catalog_track_id']===3301))[0];
    catalog_check_native_assert($row['state']==='stale'&&$row['title']==='Catalog item changed'&&$row['findings']===[]&&$row['actions']===[],'Native retained reads redact changed source details without rescanning.');
    $writer->exec('UPDATE artist_catalog_tracks_v181 SET workspace_id=331 WHERE id=3301');
    $current=vp3_music_catalog_check_read_v1($pdo,$user,7,14,$saved['reference'],$saved['result_hash']);$row=array_values(array_filter($current['items'],static fn(array $row):bool=>$row['catalog_track_id']===3301))[0];
    catalog_check_native_assert($row['state']==='unavailable'&&$row['findings']===[]&&$row['actions']===[],'A source moved to a different workspace becomes unavailable under native retained reads.');
    $writer->exec("UPDATE artist_catalog_tracks_v181 SET workspace_id=330,title='Two short listens' WHERE id=3301");
    $revoked=catalog_check_native_unbound($pdo,$user,'Check catalog metadata for workspace 330 before access changes');
    $messages=(int)$pdo->query('SELECT COUNT(*) FROM chat_messages')->fetchColumn();$denied=false;
    try{vp3_music_catalog_check_chat_bind_reply_v1($pdo,$user,$principal,14,$revoked['tool'],static function(PDO $connection,array $tool,int $cid,int $mid)use($writer):int{
        $id=catalog_check_native_persist($connection,$tool,$cid,$mid);$writer->exec('UPDATE artist_workspaces_v181 SET artist_user_id=2 WHERE id=330');return $id;
    });}catch(Throwable $error){$denied=$error->getCode()===403;}
    catalog_check_native_assert($denied&&(int)$pdo->query('SELECT COUNT(*) FROM chat_messages')->fetchColumn()===$messages,'READ COMMITTED binding sees a separate post-INSERT authority revocation and rolls back the assistant.');
    catalog_check_native_assert(vp3_music_catalog_check_row_v1($pdo,$revoked['result']['check']['reference'])['assistant_message_id']===null,'Late authority denial leaves the durable check explicitly unbound.');
    $writer->exec('UPDATE artist_workspaces_v181 SET artist_user_id=1 WHERE id=330');
    echo 'MUSIC_CATALOG_CHECK_MYSQL_V1=PASS '.$GLOBALS['catalogCheckNativeChecks'].' native schema/independent lock/recovery/source/authority checks; zero skips'.PHP_EOL;
}finally{
    foreach($processes as $process){$status=proc_get_status($process);if($status['running'])proc_terminate($process);proc_close($process);}
    if($pdo->inTransaction())$pdo->rollBack();catalog_check_native_reset($pdo);foreach(glob($root.'/*')?:[] as $file)if(is_file($file))unlink($file);rmdir($root);
}
