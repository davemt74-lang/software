<?php
declare(strict_types=1);

// The delivery under test is a private SQLite Chat insert. Only disposable child
// processes are stopped. Never contact a provider, touch a configured DB or signal a parent.
if($mysql||!str_starts_with($dsn,'sqlite:')||!function_exists('pcntl_fork')||!function_exists('posix_kill'))
    throw new LogicException('Local SQLite, fork and POSIX signals required');
$countPosts=static fn()=>(int)$pdo->query("SELECT COUNT(*) FROM chat_messages WHERE conversation_id=11")->fetchColumn();
$before=$countPosts();
$spawn=static function(string $mode)use($dsn):int{
    $pid=pcntl_fork();
    if($pid<0)throw new RuntimeException('Could not create a test consumer');
    if($pid>0)return $pid;
    // No inherited handle is used for delivery. Skip the parent fixture cleanup on child exit.
    $exit=static function(int $signal):never{
        posix_kill(getmypid(),$signal);
        throw new RuntimeException('Unable to stop local test consumer');
    };
    try{
        $db=$GLOBALS['pdo']=new InitiativeCanvasPipelinePDO($dsn,null,null,
            [PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC]);
        $db->setAttribute(PDO::ATTR_STATEMENT_CLASS,[InitiativeCanvasPipelineStatement::class,[$db]]);
        $db->exec('PRAGMA busy_timeout=5000');
        foreach(['NOW','UTC_TIMESTAMP'] as $clock)$db->sqliteCreateFunction($clock,static fn()=>gmdate('Y-m-d H:i:s'));
        $db->sqliteCreateFunction('DATABASE',static fn()=>'main');
        $db->sqliteCreateFunction('IF',static fn($c,$yes,$no)=>$c?$yes:$no);
        $db->exec("ATTACH DATABASE ':memory:' AS information_schema;
            CREATE TABLE information_schema.statistics AS SELECT 'main' AS table_schema,tbl_name AS table_name,name AS index_name
            FROM main.sqlite_master WHERE type='index'");
        if($mode==='before'){
            $db->sqliteCreateFunction('interrupt_insert',static fn()=>$exit(SIGKILL));
            $db->exec("CREATE TEMP TRIGGER stop_before BEFORE INSERT ON chat_messages
                WHEN NEW.conversation_id=11 BEGIN SELECT interrupt_insert(); END");
        }
        $stats=vp3_specialist_events_drain_v1($db,5);
        if($mode==='after'&&$stats['posted']===1&&!$db->inTransaction())$exit(SIGKILL);
        if($mode==='replay'&&array_sum($stats)===0)$exit(SIGTERM);
        $exit(SIGUSR1);
    }catch(Throwable $e){
        fwrite(STDERR,'Consumer failed in '.basename($e->getFile()).':'.$e->getLine().PHP_EOL);
        $exit(SIGUSR1);
    }
};
$join=static function(int $pid,int $signal):void{
    if(pcntl_waitpid($pid,$status)!==$pid||!pcntl_wifsignaled($status)||pcntl_wtermsig($status)!==$signal)
        throw new RuntimeException('Wrong worker termination boundary');
};
$start=hrtime(true);
$join($spawn('before'),SIGKILL);
canvas_pipeline_check($countPosts()===$before&&$events()[0]['state']==='pending','crash before the insert keeps the effect pending');
$join($spawn('after'),SIGKILL);
$receipt=(int)$events()[0]['message_id'];
canvas_pipeline_check($receipt>0&&$countPosts()===$before+1,'committed effect survives a lost worker reply');
$both=[$spawn('replay'),$spawn('replay')];
foreach($both as $pid)$join($pid,SIGTERM);
$ms=(hrtime(true)-$start)/1e6;
canvas_pipeline_check($countPosts()===$before+1&&(int)$events()[0]['message_id']===$receipt
    &&$ms<30000,'two restarted consumers preserve exactly one original Chat receipt');
echo 'RECOVERY7 '.json_encode(['ms'=>round($ms,2),'consumers'=>2,'effects'=>1,'receipt'=>$receipt]).PHP_EOL;
