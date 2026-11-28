<?php
declare(strict_types=1);

/** Native MySQL only: shared acceptance plus independent-connection/process races. */
$dsn=getenv('MUSIC_TEST_MYSQL_DSN')?:'';
if($dsn===''){echo "MUSIC_PERFORMANCE_MYSQL_V1=SKIP MUSIC_TEST_MYSQL_DSN is unset; native MySQL was not verified.\n";exit(0);}
if(!str_starts_with($dsn,'mysql:')||!in_array('mysql',PDO::getAvailableDrivers(),true))throw new RuntimeException('Native PDO MySQL is required.');
define('MUSIC_PERFORMANCE_TEST_LIBRARY_ONLY',true);
require_once __DIR__.'/music-performance-v1.php';

class MusicPerformanceMysqlStatement extends MusicPerformanceTestStatement
{
    public function execute(?array $params=null): bool
    {
        $job=$GLOBALS['musicPerformanceMysqlJob']??null;
        $locking=is_array($job)&&!empty($job['contend'])&&str_starts_with($this->queryString,'SELECT * FROM music_performance_results_v1 WHERE id=?')
            &&str_ends_with($this->queryString,' FOR UPDATE');
        if($locking)file_put_contents($job['attempt'],(string)getmypid(),LOCK_EX);
        $ok=parent::execute($params);
        if($locking&&$job['action']==='review')music_performance_mysql_hold_v1();
        return $ok;
    }
}

function music_performance_mysql_hold_v1(): void
{
    $job=$GLOBALS['musicPerformanceMysqlJob']??null;
    if(!is_array($job)||empty($job['contend']))return;
    // The first worker holds the actual FOR UPDATE lock while both independent
    // workers have entered that locking statement. This forces overlap instead
    // of relying on process startup timing alone.
    $claim=@fopen($job['release'].'.holder','x');if($claim===false)return;fclose($claim);
    $deadline=microtime(true)+10;
    while(count(glob(dirname($job['release']).'/attempt-*')?:[])<2){
        if(microtime(true)>$deadline)throw new RuntimeException('The second native lock attempt did not arrive.');usleep(10000);
    }
    usleep(150000);$GLOBALS['musicPerformanceMysqlOverlapped']=true;
}

function music_performance_mysql_connection_v1(): PDO
{
    $pdo=new PDO((string)getenv('MUSIC_TEST_MYSQL_DSN'),getenv('MUSIC_TEST_MYSQL_USER')?:'',getenv('MUSIC_TEST_MYSQL_PASSWORD')?:'',[
        PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC,PDO::ATTR_EMULATE_PREPARES=>false,
    ]);
    $pdo->exec('SET SESSION innodb_lock_wait_timeout=5');
    $pdo->setAttribute(PDO::ATTR_STATEMENT_CLASS,[MusicPerformanceMysqlStatement::class]);
    return $pdo;
}

function music_performance_mysql_persist_v1(PDO $pdo,array $tool,int $cid,int $mid): int
{
    $GLOBALS['musicPerformanceMysqlCallbackCount']=($GLOBALS['musicPerformanceMysqlCallbackCount']??0)+1;
    $context=['music_performance_v1'=>$tool['music_performance_v1'],'music_performance_private_v1'=>true,
        'chat_user_message_id'=>$mid,'skip_brain_archive'=>true];
    $pdo->prepare("INSERT INTO chat_messages(conversation_id,user_id,role,message,context_json) VALUES (?,NULL,'assistant',?,?)")
        ->execute([$cid,'A private Music Workspace report is available in this Chat.',json_encode($context,JSON_THROW_ON_ERROR)]);
    music_performance_mysql_hold_v1();
    return (int)$pdo->lastInsertId();
}

// Each worker obtains a new native connection after process creation. The file
// barrier coordinates overlap; no PDO handle, SQL adapter or session lock is shared.
if(($argv[1]??null)==='--worker'){
    try{
        // A fresh worker has not run the parent fixture's scope/bootstrap.
        // Load its real Agent boundary here, keeping production imports lazy.
        require_once dirname(__DIR__).'/includes/user-agent-system-v236.php';
        require_once dirname(__DIR__).'/includes/agent-chat-boundary-v380.php';
        $job=json_decode((string)file_get_contents('php://stdin'),true,64,JSON_THROW_ON_ERROR);
        $pdo=music_performance_mysql_connection_v1();$GLOBALS['musicPerformanceTestPdo']=$pdo;$GLOBALS['musicPerformanceMysqlJob']=$job;
        $GLOBALS['musicPerformanceAggregateSql']=0;$GLOBALS['musicPerformanceMysqlCallbackCount']=0;
        $connectionId=(int)$pdo->query('SELECT CONNECTION_ID()')->fetchColumn();
        file_put_contents($job['ready'],(string)$connectionId,LOCK_EX);
        $until=microtime(true)+15;
        while(!is_file($job['release'])){if(microtime(true)>$until)throw new RuntimeException('Native worker barrier timed out.');usleep(10000);}
        $user=$job['user'];$principal=vp3_agent_chat_principal_v380($user,vp3_agent_chat_resolve_agent_v380($pdo,$user,$job['agent']));
        $result=match($job['action']){
            'report'=>vp3_music_performance_report_v1($pdo,$user,$job['agent'],$job['cid'],$job['request'],$job['context']),
            'normal_bind'=>vp3_music_performance_chat_bind_reply_v1($pdo,$user,$principal,$job['cid'],$job['tool'],'music_performance_mysql_persist_v1'),
            'recovery'=>vp3_music_performance_chat_replay_v1($pdo,$user,$job['agent'],$job['key'],$job['requested_cid'],$job['query'],'music_performance_mysql_persist_v1'),
            'review'=>vp3_music_performance_review_v1($pdo,$user,$job['agent'],$job['cid'],$job['proof']['reference'],
                $job['proof']['result_hash'],$job['proof']['token'],$job['proof']['generation']),
            default=>throw new RuntimeException('Unknown native worker operation.'),
        };
        echo json_encode(['ok'=>true,'connection_id'=>$connectionId,'result'=>$result,
            'callback_count'=>$GLOBALS['musicPerformanceMysqlCallbackCount'],'aggregate_sql'=>$GLOBALS['musicPerformanceAggregateSql'],
            'overlap_observed'=>!empty($GLOBALS['musicPerformanceMysqlOverlapped'])],JSON_THROW_ON_ERROR);
        exit(0);
    }catch(Throwable $error){
        echo json_encode(['ok'=>false,'error'=>get_class($error).': '.$error->getMessage(),'code'=>$error->getCode()],JSON_THROW_ON_ERROR);exit(1);
    }
}

function music_performance_mysql_workers_v1(array $jobs,string $root): array
{
    $directory=$root.'/race-'.bin2hex(random_bytes(6));mkdir($directory,0700,true);$workers=[];$release=$directory.'/release';
    try{
        foreach($jobs as $index=>$job){
            $pipes=[];$process=proc_open([getenv('VP3_PHP_BINARY')?:PHP_BINARY,__FILE__,'--worker'],
                [0=>['pipe','r'],1=>['pipe','w'],2=>['pipe','w']],$pipes);
            if(!is_resource($process))throw new RuntimeException('Could not create an independent native worker.');
            $ready=$directory.'/ready-'.$index;$job+=['ready'=>$ready,'release'=>$release,'attempt'=>$directory.'/attempt-'.$index];
            fwrite($pipes[0],json_encode($job,JSON_THROW_ON_ERROR));fclose($pipes[0]);
            stream_set_blocking($pipes[1],false);stream_set_blocking($pipes[2],false);
            $workers[]=['process'=>$process,'out'=>$pipes[1],'err'=>$pipes[2],'ready'=>$ready,'stdout'=>'','stderr'=>''];
        }
        $deadline=microtime(true)+15;
        while(count(array_filter($workers,static fn($worker)=>is_file($worker['ready'])))!==count($workers)){
            foreach($workers as $worker)if(!proc_get_status($worker['process'])['running']){
                throw new RuntimeException('Native worker failed before barrier: '.stream_get_contents($worker['out']).stream_get_contents($worker['err']));
            }
            if(microtime(true)>$deadline)throw new RuntimeException('Independent connections did not reach their shared barrier.');
            usleep(10000);
        }
        file_put_contents($release,'go',LOCK_EX);$results=[];
        foreach($workers as &$worker){
            $deadline=microtime(true)+20;
            do{
                $worker['stdout'].=stream_get_contents($worker['out']);$worker['stderr'].=stream_get_contents($worker['err']);
                $status=proc_get_status($worker['process']);
                if(!$status['running'])break;
                if(microtime(true)>$deadline)throw new RuntimeException('Native race did not finish within its bounded deadline.');
                usleep(10000);
            }while(true);
            $worker['stdout'].=stream_get_contents($worker['out']);$worker['stderr'].=stream_get_contents($worker['err']);
            $result=json_decode($worker['stdout'],true,64,JSON_THROW_ON_ERROR);
            if($status['exitcode']!==0||empty($result['ok']))throw new RuntimeException('Native worker failed: '.$worker['stdout'].' '.$worker['stderr']);
            $results[]=$result;
        }unset($worker);
        return $results;
    }finally{
        foreach($workers as $worker){if(is_resource($worker['process'])){if(proc_get_status($worker['process'])['running'])proc_terminate($worker['process']);proc_close($worker['process']);}
            foreach(['out','err'] as $pipe)if(is_resource($worker[$pipe]))fclose($worker[$pipe]);}
        foreach(glob($directory.'/*')?:[] as $file)unlink($file);rmdir($directory);
    }
}

function music_performance_mysql_unbound_v1(PDO $pdo,array $fixture,string $query): array
{
    $key=music_song_metadata_v1_uuid();
    $pdo->prepare("INSERT INTO chat_messages(conversation_id,user_id,role,message) VALUES (14,1,'user',?)")->execute([$query]);$mid=(int)$pdo->lastInsertId();
    $context=['kind'=>'chat','request_id'=>$key,'requested_conversation_id'=>0,'chat_user_message_id'=>$mid,'query_hash'=>hash('sha256',$query)];
    $result=vp3_music_performance_report_v1($pdo,$fixture['user'],7,14,['view'=>'dated','selectors'=>$fixture['selectors']],$context);
    return ['key'=>$key,'query'=>$query,'mid'=>$mid,'result'=>$result,
        'tool'=>vp3_music_performance_chat_tool_v1($result['performance'],'report',$result['music_performance_review_v1'])];
}

function music_performance_mysql_clear_v1(PDO $pdo): void
{
    $pdo->exec('SET FOREIGN_KEY_CHECKS=0');
    try{foreach($pdo->query('SELECT table_name FROM information_schema.tables WHERE table_schema=DATABASE()')->fetchAll(PDO::FETCH_COLUMN) as $table){
        if(!preg_match('/^[a-zA-Z0-9_]+$/D',$table))throw new RuntimeException('Unexpected native fixture table.');$pdo->exec('DROP TABLE `'.$table.'`');
    }}finally{$pdo->exec('SET FOREIGN_KEY_CHECKS=1');}
}

$pdo=music_performance_mysql_connection_v1();$database=(string)$pdo->query('SELECT DATABASE()')->fetchColumn();
if(!preg_match('/^vp3_music_test[a-zA-Z0-9_]*$/D',$database))throw new RuntimeException('Use an isolated vp3_music_test database.');
if((int)$pdo->query('SELECT COUNT(*) FROM information_schema.tables WHERE table_schema=DATABASE()')->fetchColumn()!==0)throw new RuntimeException('Use an empty disposable database.');
$root=sys_get_temp_dir().'/vp3-performance-mysql-'.bin2hex(random_bytes(8));mkdir($root,0700,true);
if(!defined('STONEFELLOW_ROOT'))define('STONEFELLOW_ROOT',$root);
$other=null;$nativeChecks=0;
try{
    $baseline=music_performance_test_suite_v1($pdo);
    music_performance_mysql_clear_v1($pdo);$pdo=music_performance_mysql_connection_v1();
    require_once __DIR__.'/music-performance-chat-v1.php';
    $chatBaseline=music_performance_chat_test_suite_v1($pdo);$fixture=$chatBaseline['fixture'];$user=$fixture['user'];
    $other=music_performance_mysql_connection_v1();
    $parentId=(int)$pdo->query('SELECT CONNECTION_ID()')->fetchColumn();$otherId=(int)$other->query('SELECT CONNECTION_ID()')->fetchColumn();
    $assert=static function(bool $ok,string $message)use(&$nativeChecks):void{music_performance_test_check_v1($ok,$message);$nativeChecks++;};
    $assert($parentId!==$otherId,'source writer and service reader are truly independent native MySQL connections');
    $assert(in_array($pdo->getAttribute(PDO::ATTR_EMULATE_PREPARES),[false,0],true),'PDO uses actual native prepared statements');

    $manager=$pdo->query('SELECT * FROM users WHERE id=3')->fetch(PDO::FETCH_ASSOC);
    $managed=vp3_music_performance_report_v1($pdo,$manager,10,19,['view'=>'dated','selectors'=>$fixture['selectors']],music_performance_test_context_v1(null,19));
    $assert($managed['performance']['owner_user_id']===3&&$managed['performance']['workspace']['id']===330,'current workspace manager can create a private report in their own Agent Chat');
    $other->exec("DELETE FROM artist_team_members WHERE artist_user_id=1 AND member_user_id=3 AND team_role='manager'");
    music_performance_test_denied_v1(fn()=>vp3_music_performance_read_v1($pdo,$manager,10,19,$managed['performance']['reference'],$managed['performance']['result_hash']),[403],
        'independently revoked manager membership removes report access');$nativeChecks++;
    $other->exec("INSERT INTO artist_team_members(artist_user_id,member_user_id,team_role) VALUES(1,3,'manager')");

    // A provider commit after the native source was read cannot mix cohorts.
    $before=music_performance_test_report_v1($pdo,$fixture);$changed=false;
    $GLOBALS['musicPerformanceAfterStatement']=static function(string $sql,array $params)use(&$changed,$other):void{
        if(!$changed&&str_contains($sql,'FROM music_listening_sessions_v1 s')&&in_array('music_analytics_v1_report',array_column(debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS),'function'),true)){
            $changed=true;$other->exec('UPDATE music_provider_sessions_v1 SET accepted_played_ms=accepted_played_ms+1000 WHERE workspace_id=330');
        }
    };
    $consistent=music_performance_test_report_v1($pdo,$fixture);unset($GLOBALS['musicPerformanceAfterStatement']);
    $assert($changed,'an independent provider write committed between the real source queries');
    $assert($consistent['performance']['summary']===$before['performance']['summary'],'stored report preserves a single canonical source snapshot');
    $fresh=music_performance_test_report_v1($pdo,$fixture);
    $assert($fresh['performance']['summary']['listening_ms']===$before['performance']['summary']['listening_ms']+1000,'the next explicit report sees the committed provider write');

    $reportCount=(int)$pdo->query('SELECT COUNT(*) FROM music_performance_results_v1')->fetchColumn();$changed=false;
    $GLOBALS['musicPerformanceAfterStatement']=static function(string $sql,array $params)use(&$changed,$other):void{
        if(!$changed&&$sql==='SELECT id FROM users WHERE id=? FOR UPDATE'){
            $changed=true;$other->exec('UPDATE artist_workspaces_v181 SET artist_user_id=2 WHERE id=330');
        }
    };
    try{music_performance_test_denied_v1(fn()=>music_performance_test_report_v1($pdo,$fixture),[403],
        'authority revoked after aggregation and before snapshot insert prevents publication');$nativeChecks++;}
    finally{unset($GLOBALS['musicPerformanceAfterStatement']);$other->exec('UPDATE artist_workspaces_v181 SET artist_user_id=1 WHERE id=330');}
    $assert($changed&&(int)$pdo->query('SELECT COUNT(*) FROM music_performance_results_v1')->fetchColumn()===$reportCount,
        'the final report authority boundary inserts no snapshot after independent revocation');

    $key=music_song_metadata_v1_uuid();$job=['action'=>'report','user'=>$user,'agent'=>7,'cid'=>14,
        'request'=>['view'=>'dated','selectors'=>$fixture['selectors']],'context'=>music_performance_test_context_v1($key)];
    $count=(int)$pdo->query('SELECT COUNT(*) FROM music_performance_results_v1')->fetchColumn();
    $parallel=music_performance_mysql_workers_v1([$job,$job],$root);
    $assert($parallel[0]['connection_id']!==$parallel[1]['connection_id'],'simultaneous reports use two separate worker connections');
    $assert($parallel[0]['result']['performance']===$parallel[1]['result']['performance'],'same-key simultaneous reports converge on one immutable result');
    $assert($parallel[0]['result']['music_performance_review_v1']===$parallel[1]['result']['music_performance_review_v1'],'same-key race cannot mint a second proof generation');
    $assert((int)$pdo->query('SELECT COUNT(*) FROM music_performance_results_v1')->fetchColumn()===$count+1,'same-key race inserts exactly one canonical snapshot');
    $flags=array_column(array_column($parallel,'result'),'replayed');sort($flags);
    $assert($flags===[false,true],'one report creates the snapshot and the other replays its committed identity');

    $unbound=music_performance_mysql_unbound_v1($pdo,$fixture,'Show listening performance for workspace 330 for the last 30 days');
    $count=(int)$pdo->query("SELECT COUNT(*) FROM chat_messages WHERE role='assistant'")->fetchColumn();
    $common=['user'=>$user,'agent'=>7,'cid'=>14];
    $bound=music_performance_mysql_workers_v1([
        $common+['action'=>'normal_bind','tool'=>$unbound['tool'],'contend'=>true],
        $common+['action'=>'recovery','key'=>$unbound['key'],'requested_cid'=>0,'query'=>$unbound['query'],'contend'=>true],
    ],$root);
    $assert($bound[0]['connection_id']!==$bound[1]['connection_id'],'normal completion and crash recovery overlap on independent workers');
    $assert(count(array_filter(array_column($bound,'overlap_observed')))===1,'one binder held its real row lock while the second worker attempted the same lock');
    $assert(array_sum(array_column($bound,'callback_count'))===1,'the row lock permits exactly one assistant persistence callback');
    $assert($bound[0]['result']['assistant_message_id']===$bound[1]['result']['assistant_message_id'],'normal and recovery paths return the same assistant message');
    $assert($bound[0]['result']['user_message_id']===$unbound['mid']&&$bound[1]['result']['user_message_id']===$unbound['mid'],'both paths retain the original saved user turn');
    $assert((int)$pdo->query("SELECT COUNT(*) FROM chat_messages WHERE role='assistant'")->fetchColumn()===$count+1,'the race persists one opaque assistant row');
    $assert(array_sum(array_column($bound,'aggregate_sql'))===0,'binding and crash recovery perform zero canonical aggregate SQL');
    foreach($bound as $worker)$assert($worker['result']['tool_result']['music_performance_review_v1']===$unbound['result']['music_performance_review_v1'],
        'each binder returns the original proof token, expiry and exact generation');

    $proof=$unbound['result']['music_performance_review_v1'];$reviews=music_performance_mysql_workers_v1([
        $common+['action'=>'review','proof'=>$proof,'contend'=>true],$common+['action'=>'review','proof'=>$proof,'contend'=>true],
    ],$root);
    $flags=array_column(array_column($reviews,'result'),'replayed');sort($flags);
    $assert($flags===[false,true],'concurrent rendered acknowledgements consume one proof and replay the other');
    $assert(count(array_filter(array_column($reviews,'overlap_observed')))===1,'two rendered acknowledgements overlapped on the actual review row lock');
    $assert($reviews[0]['result']['reviewed_at']===$reviews[1]['result']['reviewed_at'],'both acknowledgements report the same committed review time');
    $assert(array_sum(array_column($reviews,'aggregate_sql'))===0,'review races never rerun an aggregate');

    // A real MySQL trigger fails the bind after the callback INSERT, testing
    // InnoDB rollback rather than an in-memory pretend persistence failure.
    $interrupted=music_performance_mysql_unbound_v1($pdo,$fixture,'Show listening performance for workspace 330 after recovery');
    $beforeRow=vp3_music_performance_row_v1($pdo,$interrupted['result']['performance']['reference']);
    $count=(int)$pdo->query('SELECT COUNT(*) FROM chat_messages')->fetchColumn();$failed=false;
    $pdo->exec("CREATE TRIGGER fixture_performance_bind_failure BEFORE UPDATE ON music_performance_results_v1 FOR EACH ROW BEGIN IF NEW.assistant_message_id IS NOT NULL AND OLD.assistant_message_id IS NULL THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Controlled post-assistant bind interruption'; END IF; END");
    try{vp3_music_performance_chat_bind_reply_v1($pdo,$user,$fixture['principal'],14,$interrupted['tool'],'music_performance_mysql_persist_v1');}
    catch(PDOException $error){$failed=str_contains($error->getMessage(),'Controlled post-assistant bind interruption');}
    finally{$pdo->exec('DROP TRIGGER fixture_performance_bind_failure');}
    $assert($failed,'a real InnoDB bind UPDATE failed after assistant INSERT');
    $assert(!$pdo->inTransaction()&&(int)$pdo->query('SELECT COUNT(*) FROM chat_messages')->fetchColumn()===$count,'failed binding rolls back its assistant and closes the transaction');
    $assert(vp3_music_performance_row_v1($pdo,['kind'=>'snapshot','id'=>$beforeRow['id']])===$beforeRow,'failed binding leaves the entire committed snapshot unchanged');
    $other->exec('UPDATE music_listening_sessions_v1 SET accepted_played_ms=accepted_played_ms+1000 WHERE session_id=33003');
    $recovery=music_performance_mysql_workers_v1([$common+['action'=>'recovery','key'=>$interrupted['key'],'requested_cid'=>0,'query'=>$interrupted['query']]],$root)[0];
    $assert($recovery['callback_count']===1&&$recovery['aggregate_sql']===0,'fresh-process recovery binds once without querying changed listening');
    $assert($recovery['result']['tool_result']['music_performance_v1']['result_hash']===$beforeRow['result_hash'],'fresh-process recovery returns the exact pre-interruption result hash');
    $assert($recovery['result']['tool_result']['music_performance_review_v1']===$interrupted['result']['music_performance_review_v1'],'fresh-process recovery does not renew original review proof');

    // Commit authority loss from another connection inside the persistence
    // callback; the final check must observe it and roll back the new assistant.
    $revocable=music_performance_mysql_unbound_v1($pdo,$fixture,'Show listening performance for workspace 330 before authority changes');
    $count=(int)$pdo->query('SELECT COUNT(*) FROM chat_messages')->fetchColumn();
    music_performance_test_denied_v1(fn()=>vp3_music_performance_chat_bind_reply_v1($pdo,$user,$fixture['principal'],14,$revocable['tool'],
        static function(PDO $db,array $tool,int $cid,int $mid)use($other):int{
            $id=music_performance_mysql_persist_v1($db,$tool,$cid,$mid);$other->exec('UPDATE artist_workspaces_v181 SET artist_user_id=2 WHERE id=330');return $id;
        }),[403],'independently committed workspace revocation rejects the final bind');$nativeChecks++;
    $assert((int)$pdo->query('SELECT COUNT(*) FROM chat_messages')->fetchColumn()===$count&&!$pdo->inTransaction(),'revoked bind rolls back the newly inserted assistant');
    $other->exec('UPDATE artist_workspaces_v181 SET artist_user_id=1 WHERE id=330');

    $reviewable=music_performance_test_report_v1($pdo,$fixture);$rp=$reviewable['music_performance_review_v1'];$changed=false;
    $GLOBALS['musicPerformanceAfterStatement']=static function(string $sql,array $params)use(&$changed,$other):void{
        if(!$changed&&str_starts_with($sql,'UPDATE music_performance_results_v1 SET reviewed_ms=')){
            $changed=true;$other->exec('UPDATE artist_workspaces_v181 SET artist_user_id=2 WHERE id=330');
        }
    };
    try{music_performance_test_denied_v1(fn()=>vp3_music_performance_review_v1($pdo,$user,7,14,$rp['reference'],$rp['result_hash'],$rp['token'],$rp['generation']),[403],
        'independent authority loss after review UPDATE rejects the final acknowledgement');$nativeChecks++;}
    finally{unset($GLOBALS['musicPerformanceAfterStatement']);}
    $assert($changed&&vp3_music_performance_row_v1($pdo,$rp['reference'])['reviewed_ms']===null,'revoked acknowledgement rolls back compare-once review state');
    $assert(vp3_music_performance_latest_reviewed_v1($pdo,$user,7,14)===null,'current authority loss clears Last report under native MySQL');
    $other->exec('UPDATE artist_workspaces_v181 SET artist_user_id=1 WHERE id=330');
    $assert(!vp3_music_performance_review_v1($pdo,$user,7,14,$rp['reference'],$rp['result_hash'],$rp['token'],$rp['generation'])['replayed'],
        'rolled-back acknowledgement remains unconsumed when authority is restored');

    $beforeIsolation=(string)$pdo->query('SELECT @@session.transaction_isolation')->fetchColumn();
    music_performance_test_report_v1($pdo,$fixture);
    $assert((string)$pdo->query('SELECT @@session.transaction_isolation')->fetchColumn()===$beforeIsolation,'service transaction isolation does not change the caller session default');
    echo 'MUSIC_PERFORMANCE_MYSQL_V1=PASS '.json_encode(['php'=>PHP_VERSION,'mysql'=>$pdo->query('SELECT VERSION()')->fetchColumn(),
        'service_checks'=>$baseline['checks'],'chat_checks'=>$chatBaseline['checks'],'native_checks'=>$nativeChecks,'total_checks'=>$baseline['checks']+$chatBaseline['checks']+$nativeChecks,
        'independent_connections'=>true,'native_prepares'=>true,'required_skips'=>0],JSON_THROW_ON_ERROR)."\n";
}finally{
    unset($GLOBALS['musicPerformanceAfterStatement']);if($pdo->inTransaction())$pdo->rollBack();if($other?->inTransaction())$other->rollBack();
    music_performance_mysql_clear_v1($pdo);
    if(is_dir($root))rmdir($root);
}
