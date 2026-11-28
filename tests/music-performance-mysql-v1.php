<?php
declare(strict_types=1);

/** Native MySQL service acceptance and an actual two-connection binding race. */
$performanceMysqlDsn=getenv('MUSIC_TEST_MYSQL_DSN')?:'';
if($performanceMysqlDsn===''){echo "MUSIC_PERFORMANCE_MYSQL_V1=SKIP MUSIC_TEST_MYSQL_DSN is not configured; no native database behavior was verified.\n";exit(0);}
if(getenv('MUSIC_PERFORMANCE_RESET_TEST_DB')!=='1')throw new RuntimeException('Set MUSIC_PERFORMANCE_RESET_TEST_DB=1 to authorize resetting the isolated vp3_music_test database.');
if(!str_starts_with($performanceMysqlDsn,'mysql:')||!in_array('mysql',PDO::getAvailableDrivers(),true))throw new RuntimeException('Native MySQL PDO is required.');
set_error_handler(static function(int $severity,string $message,string $file,int $line):bool{
    if(error_reporting()&$severity)throw new ErrorException($message,0,$severity,$file,$line);return false;
});

class MusicPerformanceNativeStatement extends PDOStatement
{
    protected function __construct(){}
    public function execute(?array $params=null): bool
    {
        if(preg_match('/\bFROM\s+(?:music_listening_sessions_v1|music_provider_sessions_v1|track_play_sessions)\b/i',$this->queryString))
            $GLOBALS['musicPerformanceAggregateQueries']=($GLOBALS['musicPerformanceAggregateQueries']??0)+1;
        if(($observer=$GLOBALS['musicPerformanceNativeObserver']??null) instanceof Closure)$observer($this->queryString);
        return parent::execute($params);
    }
}

function music_performance_native_connection(): PDO
{
    $pdo=new PDO(getenv('MUSIC_TEST_MYSQL_DSN'),getenv('MUSIC_TEST_MYSQL_USER')?:'',getenv('MUSIC_TEST_MYSQL_PASSWORD')?:'',[
        PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC,PDO::ATTR_EMULATE_PREPARES=>false,
        PDO::ATTR_STATEMENT_CLASS=>[MusicPerformanceNativeStatement::class,[]],
    ]);
    if($pdo->query('SELECT DATABASE()')->fetchColumn()!=='vp3_music_test')throw new RuntimeException('Use exactly the isolated vp3_music_test database.');
    $pdo->exec("SET SESSION time_zone='+00:00'");$pdo->exec('SET SESSION innodb_lock_wait_timeout=12');return $pdo;
}

// Only host identity/entitlement helpers are adapters. Principal, workspace,
// analytics, snapshot, review and binder logic are the production functions.
function db(): PDO{return $GLOBALS['pdo'];}
function current_user(): ?array{return ['id'=>(int)($GLOBALS['musicPerformanceCurrentUser']??1),'is_active'=>1];}
function has_permission(string $key,?array $user=null): bool{return empty($GLOBALS['imageDenied'])&&$user!==null;}
function user_has_role(string $role,?array $user=null): bool{return ($user['role']??'member')===$role;}
function user_account_types_for_user_id(...$args): array{return ['member'];}
function music_workspace_enabled_v320(?array $user=null): bool{return !empty($user['is_active'])&&empty($GLOBALS['performancePluginDisabled']);}
function table_exists(string $table): bool{$q=db()->prepare('SELECT 1 FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=?');$q->execute([$table]);return (bool)$q->fetchColumn();}
function column_exists(string $table,string $column): bool{$q=db()->prepare('SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=? AND COLUMN_NAME=?');$q->execute([$table,$column]);return (bool)$q->fetchColumn();}
function setting(string $key,mixed $default=''): mixed{return $default;}
function url(string $path): string{return $path;}

require_once dirname(__DIR__).'/includes/user-agent-system-v236.php';
require_once dirname(__DIR__).'/includes/agent-chat-boundary-v380.php';
require_once __DIR__.'/fixtures/music-performance-v1.php';

function music_performance_native_reset(PDO $pdo): void
{
    if($pdo->query('SELECT DATABASE()')->fetchColumn()!=='vp3_music_test'||getenv('MUSIC_PERFORMANCE_RESET_TEST_DB')!=='1')throw new RuntimeException('Isolated test reset is not authorized.');
    if($pdo->inTransaction())$pdo->rollBack();
    $pdo->exec('SET FOREIGN_KEY_CHECKS=0');
    try{foreach($pdo->query('SELECT TABLE_NAME,TABLE_TYPE FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE()')->fetchAll() as $row){
        if(!preg_match('/\A[a-zA-Z0-9_]+\z/D',$row['TABLE_NAME']))throw new RuntimeException('Invalid fixture table name.');
        $pdo->exec('DROP '.($row['TABLE_TYPE']==='VIEW'?'VIEW':'TABLE').' `'.$row['TABLE_NAME'].'`');
    }}finally{$pdo->exec('SET FOREIGN_KEY_CHECKS=1');}
}

function music_performance_native_host(PDO $pdo): void
{
    $pdo->exec("CREATE TABLE users(id INT UNSIGNED PRIMARY KEY,role VARCHAR(32) NOT NULL,is_active INT NOT NULL) ENGINE=InnoDB");
    $pdo->exec("INSERT INTO users VALUES(1,'member',1),(2,'member',1)");
    user_agent_system_ensure_schema_v236($pdo);
    $pdo->exec("INSERT INTO user_agents(id,owner_user_id,agent_key,display_name) VALUES(17,1,'performance-a','Agent A'),(18,1,'performance-b','Agent B'),(19,2,'other-owner','Other owner')");
    $pdo->exec("CREATE TABLE chat_conversations(id BIGINT UNSIGNED PRIMARY KEY AUTO_INCREMENT,user_id INT UNSIGNED NOT NULL,user_agent_id BIGINT UNSIGNED NULL,title VARCHAR(190) NOT NULL,updated_at DATETIME NULL,
        FOREIGN KEY(user_id) REFERENCES users(id),FOREIGN KEY(user_agent_id) REFERENCES user_agents(id)) ENGINE=InnoDB");
    $pdo->exec("INSERT INTO chat_conversations(id,user_id,user_agent_id,title) VALUES(142,1,NULL,'System'),(143,2,NULL,'Other system'),(170,1,17,'Agent A'),(171,1,17,'Another Agent A Chat'),(180,1,18,'Agent B'),(190,2,19,'Other owner')");
    $pdo->exec("CREATE TABLE chat_messages(id BIGINT UNSIGNED PRIMARY KEY AUTO_INCREMENT,conversation_id BIGINT UNSIGNED NOT NULL,user_id INT UNSIGNED NULL,role VARCHAR(20) NOT NULL,message LONGTEXT NOT NULL,context_json LONGTEXT NULL,created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        FOREIGN KEY(conversation_id) REFERENCES chat_conversations(id),FOREIGN KEY(user_id) REFERENCES users(id)) ENGINE=InnoDB");
}

function music_performance_native_wait(callable $condition,string $label,int $seconds=10): void
{
    $deadline=microtime(true)+$seconds;
    do{if($condition())return;usleep(20000);}while(microtime(true)<$deadline);
    throw new RuntimeException('Timed out waiting for '.$label.'.');
}

function music_performance_native_write(string $file,array $value): void
{
    $temp=$file.'.'.getmypid().'.tmp';file_put_contents($temp,json_encode($value,JSON_THROW_ON_ERROR|JSON_PRESERVE_ZERO_FRACTION));rename($temp,$file);
}

function music_performance_native_check(bool $ok,string $label): void
{
    if(!$ok)throw new RuntimeException('FAIL '.$label);++$GLOBALS['musicPerformanceNativeChecks'];echo 'PASS '.$label.PHP_EOL;
}

function music_performance_native_persist(PDO $pdo,int &$calls,?callable $hold=null): Closure
{
    return static function(array $tool,array $marker)use($pdo,&$calls,$hold):int{
        ++$calls;if($hold)$hold();
        $context=['skip_brain_archive'=>true,'music_performance_v1'=>$marker,'tool_receipt'=>$tool['tool_receipt'],
            'chat_user_message_id'=>$tool['music_performance_user_message_id']];
        $pdo->prepare("INSERT INTO chat_messages(conversation_id,user_id,role,message,context_json) VALUES(?,NULL,'assistant',?,?)")
            ->execute([$marker['conversation_id'],'Open this saved performance report.',vp3_music_performance_encode_v1($context)]);
        return (int)$pdo->lastInsertId();
    };
}

/** Every child opens its own native connection; no inherited PDO socket. */
function music_performance_native_worker(string $mode,string $name,string $directory): never
{
    $resultFile=$directory.'/'.$name.'.json';
    try{
        $pdo=music_performance_native_connection();$GLOBALS['pdo']=$pdo;
        $manifest=json_decode(file_get_contents($directory.'/manifest.json'),true,32,JSON_THROW_ON_ERROR);
        $user=$pdo->query('SELECT * FROM users WHERE id=1')->fetch();$principal=vp3_agent_chat_principal_v380($user,vp3_agent_chat_resolve_agent_v380($pdo,$user,17));
        $GLOBALS['config']=['site'=>['base_url'=>'https://vp3.example.test','base_path'=>'']];
        $GLOBALS['musicPerformanceAggregateQueries']=0;$calls=0;
        file_put_contents($directory.'/'.$name.'.connection',(string)$pdo->query('SELECT CONNECTION_ID()')->fetchColumn());
        $GLOBALS['musicPerformanceNativeObserver']=static function(string $sql)use($mode,$name,$directory):void{
            if(!str_contains($sql,'SELECT id FROM users WHERE id=? AND is_active=1 FOR UPDATE'))return;
            file_put_contents($directory.'/'.$name.'.at-lock','1');
            if($mode==='report')music_performance_native_wait(static fn():bool=>is_file($directory.'/report-go'),'concurrent report arbitration');
        };
        if($mode==='report'){
            $scope=$manifest['callers'][$name];
            $tool=vp3_music_performance_chat_execute_v1($pdo,$user,$principal,$manifest['plan'],[
                'conversation_id'=>$scope['cid'],'user_message_id'=>$scope['mid'],'requested_conversation_id'=>0,
                'request_id'=>$manifest['request_id'],'query'=>$manifest['query'],'now_ms'=>$manifest['now_ms'],
            ]);
            $result=['ok'=>true,'tool'=>$tool,'aggregate_queries'=>$GLOBALS['musicPerformanceAggregateQueries']];
        }else{
            $hold=$mode==='bind'?static function()use($directory):void{
                file_put_contents($directory.'/binder-entered','1');
                music_performance_native_wait(static fn():bool=>is_file($directory.'/binder-release'),'binding release');
            }:null;
            $persist=music_performance_native_persist($pdo,$calls,$hold);
            $bound=$mode==='bind'
                ?vp3_music_performance_chat_bind_reply_v1($pdo,$user,$principal,(int)$manifest['tool']['music_performance_snapshot_v1']['conversation_id'],$manifest['tool'],$persist)
                :vp3_music_performance_chat_replay_v1($pdo,$user,17,$manifest['request_id'],0,$manifest['query'],$persist);
            $result=['ok'=>true,'bound'=>$bound,'callbacks'=>$calls,'aggregate_queries'=>$GLOBALS['musicPerformanceAggregateQueries']];
        }
        music_performance_native_write($resultFile,$result);exit(0);
    }catch(Throwable $error){music_performance_native_write($resultFile,['ok'=>false,'error'=>$error->getMessage(),'code'=>$error->getCode()]);exit(1);}
}

if(($argv[1]??'')==='worker'){
    if(!in_array($argv[2]??'',['report','bind','recover'],true)||!preg_match('/\A[a-z-]+\z/D',$argv[3]??'')||!is_dir($argv[4]??''))throw new RuntimeException('Invalid native race worker.');
    music_performance_native_worker($argv[2],$argv[3],$argv[4]);
}

function music_performance_native_spawn(string $mode,string $name,string $directory): mixed
{
    $process=proc_open([PHP_BINARY,__FILE__,'worker',$mode,$name,$directory],
        [0=>['file','/dev/null','r'],1=>['file',$directory.'/'.$name.'.log','w'],2=>['file',$directory.'/'.$name.'.err','w']],$pipes);
    if(!is_resource($process))throw new RuntimeException('Could not start independent native worker.');return $process;
}

function music_performance_native_result(string $directory,string $name): array
{
    music_performance_native_wait(static fn():bool=>is_file($directory.'/'.$name.'.json'),$name.' result');
    $result=json_decode(file_get_contents($directory.'/'.$name.'.json'),true,32,JSON_THROW_ON_ERROR);
    if(!$result['ok'])throw new RuntimeException($name.' failed: '.$result['error']);return $result;
}

$pdo=music_performance_native_connection();$GLOBALS['pdo']=$pdo;$GLOBALS['musicPerformanceNativeDatabase']=true;
$GLOBALS['musicPerformanceNativeChecks']=0;$processes=[];$directory=null;
try{
    music_performance_native_reset($pdo);music_performance_native_host($pdo);
    require __DIR__.'/music-performance-v1.php';
    music_performance_native_reset($pdo);music_performance_native_host($pdo);
    require __DIR__.'/music-performance-chat-v1.php';
    music_performance_native_reset($pdo);music_performance_native_host($pdo);
    $seed=music_performance_fixture_v1($pdo);$user=$seed['user'];
    $plan=['operation'=>'music_performance_read','ids'=>['music.performance.read'],'workspace_id'=>330,'view'=>'dated','period'=>'30d','timezone'=>'UTC','channel'=>'all','traffic'=>'audience'];
    $query='Report my music performance for workspace 330 over the last 30 days.';$requestId=music_song_metadata_v1_uuid();$callers=[];
    foreach(['report-a'=>170,'report-b'=>171] as $name=>$cid){
        $pdo->prepare("INSERT INTO chat_messages(conversation_id,user_id,role,message,context_json) VALUES(?,1,'user',?,'{\"skip_brain_archive\":true}')")->execute([$cid,$query]);
        $callers[$name]=['cid'=>$cid,'mid'=>(int)$pdo->lastInsertId()];
    }
    $directory=sys_get_temp_dir().'/music-performance-native-'.bin2hex(random_bytes(10));mkdir($directory,0700);
    $manifest=['plan'=>$plan,'query'=>$query,'request_id'=>$requestId,'now_ms'=>$seed['now_ms'],'callers'=>$callers];
    music_performance_native_write($directory.'/manifest.json',$manifest);
    foreach(['report-a','report-b'] as $name)$processes[]=music_performance_native_spawn('report',$name,$directory);
    music_performance_native_wait(static fn():bool=>is_file($directory.'/report-a.at-lock')&&is_file($directory.'/report-b.at-lock'),'both fresh reports after independent aggregation');
    file_put_contents($directory.'/report-go','1');
    $a=music_performance_native_result($directory,'report-a');$b=music_performance_native_result($directory,'report-b');
    music_performance_native_check($a['aggregate_queries']>0&&$b['aggregate_queries']>0,'both initially absent requests reach arbitration after real read-only aggregation');
    music_performance_native_check($a['tool']['music_performance_snapshot_v1']===$b['tool']['music_performance_snapshot_v1'],'concurrent original Chat 0 reports adopt one immutable winning snapshot');
    music_performance_native_check((int)$pdo->query('SELECT COUNT(*) FROM music_performance_snapshots_v1')->fetchColumn()===1,'native unique request and owner lock retain exactly one report');
    $manifest['tool']=$a['tool'];music_performance_native_write($directory.'/manifest.json',$manifest);
    $processes[]=music_performance_native_spawn('bind','binder',$directory);
    music_performance_native_wait(static fn():bool=>is_file($directory.'/binder-entered'),'normal binder inside its persistence transaction');
    $processes[]=music_performance_native_spawn('recover','recovery',$directory);
    music_performance_native_wait(static fn():bool=>is_file($directory.'/recovery.at-lock'),'recovery at the canonical owner lock');
    $connection=(int)file_get_contents($directory.'/recovery.connection');
    music_performance_native_wait(static function()use($pdo,$connection):bool{
        $q=$pdo->prepare("SELECT COUNT(*) FROM information_schema.INNODB_TRX WHERE trx_mysql_thread_id=? AND trx_state='LOCK WAIT'");$q->execute([$connection]);return (int)$q->fetchColumn()===1;
    },'native row-lock contention');
    music_performance_native_check(!is_file($directory.'/recovery.json'),'recovery really waits for the competing native transaction');
    file_put_contents($directory.'/binder-release','1');
    $normal=music_performance_native_result($directory,'binder');$recovery=music_performance_native_result($directory,'recovery');
    music_performance_native_check($normal['bound']['assistant_message_id']===$recovery['bound']['assistant_message_id']&&$normal['bound']['user_message_id']===$recovery['bound']['user_message_id']&&$normal['bound']['conversation_id']===$recovery['bound']['conversation_id'],'normal and interrupted-request recovery bind the same original reply and turn');
    music_performance_native_check($normal['callbacks']===1&&$recovery['callbacks']===0&&(int)$pdo->query("SELECT COUNT(*) FROM chat_messages WHERE role='assistant'")->fetchColumn()===1,'native race executes exactly one assistant persistence callback');
    music_performance_native_check($normal['aggregate_queries']===0&&$recovery['aggregate_queries']===0,'existing unbound recovery and binding perform no listening aggregation');
    $GLOBALS['musicPerformanceAggregateQueries']=0;
    $pdo->exec('UPDATE music_listening_sessions_v1 SET accepted_played_ms=0');
    $latest=vp3_music_performance_chat_replay_v1($pdo,$user,17,$requestId,0,$query,static function():int{throw new RuntimeException('A completed retry attempted persistence.');});
    music_performance_native_check($latest['tool_result']['music_performance_v1']['summary']===$manifest['tool']['music_performance_v1']['summary']&&$GLOBALS['musicPerformanceAggregateQueries']===0,'completed native retry reuses immutable metrics without aggregation or insertion');
    $performance=$latest['tool_result']['music_performance_v1'];$proof=$latest['tool_result']['music_performance_review_v1'];$cid=$latest['conversation_id'];
    vp3_music_performance_review_v1($pdo,$user,17,$cid,$performance['reference'],$performance['result_hash'],$proof['token'],$proof['generation']);
    $before=(int)$pdo->query('SELECT COUNT(*) FROM music_performance_snapshots_v1')->fetchColumn();$GLOBALS['musicPerformanceAggregateQueries']=0;
    for($index=0;$index<5;$index++)$reviewed=vp3_music_performance_latest_reviewed_v1($pdo,$user,17,$cid);
    music_performance_native_check($reviewed['reference']===$performance['reference']&&!isset($reviewed['music_performance_review_v1'])&&$GLOBALS['musicPerformanceAggregateQueries']===0&&(int)$pdo->query('SELECT COUNT(*) FROM music_performance_snapshots_v1')->fetchColumn()===$before,'repeated native Last report reads neither aggregate nor create snapshots or review proofs');
    foreach($processes as $process){$code=proc_close($process);if($code!==0)throw new RuntimeException('Native worker exited with status '.$code);}$processes=[];
    echo 'MUSIC_PERFORMANCE_MYSQL_V1=PASS service, Chat, native prepares, two-connection report arbitration and binding race; '.$GLOBALS['musicPerformanceNativeChecks'].' native checks'.PHP_EOL;
}finally{
    foreach($processes as $process){$status=proc_get_status($process);if($status['running'])proc_terminate($process);proc_close($process);}
    unset($GLOBALS['musicPerformanceNativeObserver']);
    if($pdo->inTransaction())$pdo->rollBack();music_performance_native_reset($pdo);
    if($directory!==null){foreach(glob($directory.'/*')?:[] as $file)unlink($file);rmdir($directory);}
}
