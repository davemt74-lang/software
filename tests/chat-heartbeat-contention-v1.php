<?php
declare(strict_types=1);

// Exercise real InnoDB NOWAIT errors and the production observation writer
// against two connections to a disposable database.
require_once dirname(__DIR__).'/includes/agent-activity-v94.php';
$dsn=(string)getenv('VP3_TEST_MYSQL_DSN');
if($dsn===''){echo "CHAT_HEARTBEAT_CONTENTION=SKIP (VP3_TEST_MYSQL_DSN is not set)\n";exit;}
if(!str_starts_with($dsn,'mysql:'))throw new RuntimeException('Use a disposable MySQL server.');
$auth=[getenv('VP3_TEST_MYSQL_USER')?:'root',getenv('VP3_TEST_MYSQL_PASSWORD')?:getenv('VP3_TEST_MYSQL_PASS')?:'',
    [PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC,PDO::ATTR_EMULATE_PREPARES=>false]];
$writer=new PDO($dsn,...$auth);
$worker=new PDO($dsn,...$auth);
$name='vp3_heartbeat_'.bin2hex(random_bytes(6));
function db():PDO{return $GLOBALS['writer'];}
function table_exists(string $name):bool{return in_array($name,['agent_activity_state','agent_activity_events'],true);}
function verify_heartbeat(bool $condition,string $message):void{if(!$condition)throw new RuntimeException($message);}
final class HeartbeatProbe extends PDOStatement
{
    public static int $reads=0;
    public static int $coverageWrites=0;
    public static bool $refresh=false;
    public static bool $release=false;
    protected function __construct(){}
    public function execute(?array $params=null):bool
    {
        if(preg_match('/^(?:INSERT INTO|UPDATE) vp3_role_journal_v3 /',str_replace("\n"," ",$this->queryString)))
            ++self::$coverageWrites;
        if(self::$refresh&&$this->queryString==='SELECT id FROM users WHERE id=? FOR UPDATE'){
            self::$refresh=false;
            $GLOBALS['worker']->exec("UPDATE agent_activity_state SET details_json='{}' WHERE user_id=1");
        }
        if(!str_ends_with($this->queryString,' FOR UPDATE NOWAIT'))return parent::execute($params);
        self::$reads++;
        try{return parent::execute($params);}
        catch(PDOException $e){
            // End the other transaction at the first actual conflict. This
            // avoids scheduling a competing process against an arbitrary sleep.
            if(self::$release&&request_performance_poll_busy_v1($e))$GLOBALS['worker']->commit();
            throw $e;
        }
    }
}
$writer->exec("CREATE DATABASE `$name`");
try{
    foreach([$writer,$worker] as $connection)$connection->exec("USE `$name`");
    $writer->exec("CREATE TABLE users(id INT PRIMARY KEY) ENGINE=InnoDB");
    $writer->exec("INSERT INTO users VALUES (1)");
    $writer->exec("CREATE TABLE agent_activity_state(user_id INT PRIMARY KEY,surface TEXT,context_key TEXT,
        task_kind TEXT,task_title TEXT,activity_state TEXT,last_input_at DATETIME,last_task_at DATETIME,
        last_heartbeat_at DATETIME,idle_since_at DATETIME,details_json TEXT,updated_at DATETIME) ENGINE=InnoDB");
    $writer->exec("CREATE TABLE agent_activity_events(user_id INT,surface TEXT,context_key TEXT,task_kind TEXT,
        task_title TEXT,previous_state TEXT,activity_state TEXT,reason TEXT,details_json TEXT,created_at DATETIME) ENGINE=InnoDB");
    $writer->setAttribute(PDO::ATTR_STATEMENT_CLASS,[HeartbeatProbe::class]);
    $timeout=(int)$writer->query('SELECT @@SESSION.innodb_lock_wait_timeout')->fetchColumn();
    $beat=static fn(string $state)=>request_performance_poll_transaction_v1($writer,
        static fn()=>agent_activity_v94_record(['id'=>1],'chat',$state,['conversation_id'=>8]));
    $worker->beginTransaction();
    $worker->query('SELECT id FROM users WHERE id=1 FOR UPDATE')->fetch();
    HeartbeatProbe::$release=true;
    verify_heartbeat($beat('working')['state']==='working'&&HeartbeatProbe::$reads===2,'transient lock did not recover once');
    $worker->beginTransaction();
    $worker->query('SELECT id FROM users WHERE id=1 FOR UPDATE')->fetch();
    HeartbeatProbe::$reads=0;
    HeartbeatProbe::$release=false;
    $start=hrtime(true);
    try{$beat('paused');throw new RuntimeException('long lock was not reported');}
    catch(PDOException $e){if(!request_performance_poll_busy_v1($e))throw $e;}
    $ms=(hrtime(true)-$start)/1e6;
    verify_heartbeat($ms<500&&HeartbeatProbe::$reads<=3&&!$writer->inTransaction(),'persistent conflict did not yield');
    $worker->rollBack();
    verify_heartbeat((int)$writer->query('SELECT @@SESSION.innodb_lock_wait_timeout')->fetchColumn()===$timeout,'timeout changed');
    verify_heartbeat((int)$worker->query('SELECT COUNT(*) FROM agent_activity_events')->fetchColumn()===1
        &&$worker->query('SELECT activity_state FROM agent_activity_state')->fetchColumn()==='working','lost or duplicated event');
    echo 'CHAT_HEARTBEAT_CONTENTION=PASS (one saved transition, persistent lock yielded after '.round($ms)." ms)\n";

    require_once dirname(__DIR__).'/includes/agent-live-context-v1.php';
    require_once dirname(__DIR__).'/includes/agent-initiative-followthrough-v1.php';
    // Exercise diagnostics in a disposable copy. No writes into the installed process logs.
    $root=sys_get_temp_dir().'/'.$name;
    $dir=$root.'/private/runtime-v125/processes';
    mkdir($root.'/includes',0700,true);
    mkdir($dir,0700,true);
    copy(dirname(__DIR__).'/includes/cloud-process-debug-v1.php',$root.'/includes/cloud-process-debug-v1.php');
    $_SERVER['SCRIPT_FILENAME']=$root.'/heartbeat-worker.php';
    touch($_SERVER['SCRIPT_FILENAME']);
    putenv('VP3_PROCESS_DEBUG=on');
    require $root.'/includes/cloud-process-debug-v1.php';
    Vp3CloudProcessV1::begin();
    verify_heartbeat(Vp3CloudProcessV1::ownerHold(1,'PRIVATE_LABEL')===null,'arbitrary owner source accepted');
    $conflict=static function()use($beat){
        try{$beat('paused');throw new RuntimeException('worker did not serialize presence');}
        catch(PDOException $e){if(!request_performance_poll_busy_v1($e))throw $e;}
    };
    vp3_initiative_followthrough_transaction_v1($worker,static function()use($writer,$conflict){
        // A sweep without an ephemeral packet needs no lock, even when a review holds the row.
        $writer->exec('SET SESSION innodb_lock_wait_timeout=1');
        verify_heartbeat(!vp3_live_context_expire_v1($writer,['id'=>1])&&!$writer->inTransaction(),'empty sweep took the lock');
        $conflict();
    },['id'=>1],'review');
    verify_heartbeat(!glob($dir.'/hold-*'),'released worker left a marker');
    Vp3CloudProcessV1::finish();
    $trace=Vp3CloudProcessV1::recent()[0];
    verify_heartbeat(($trace['decisions']['overlap.review']??null)===1&&($trace['decisions']['owner.review']??null)===1
        &&is_int($trace['owner_wait_ms']??null)&&is_int($trace['owner_hold_ms']??null)&&!isset($trace['marks']['owner_locked'])
        &&str_contains(implode(' ',$trace['stages']),'db.owner_hold')
        &&str_contains(implode(' ',$trace['stages']),'db.owner_lock'),'local review source, wait or hold missing');
    Vp3CloudProcessV1::begin();
    $id=Vp3CloudProcessV1::requestId();
    $worker->exec('INSERT INTO users VALUES (2)');
    $worker->beginTransaction();
    $worker->query('SELECT id FROM users WHERE id IN (1,2) FOR UPDATE')->fetchAll();
    $other=Vp3CloudProcessV1::ownerHold(2,'office');
    try{$conflict();}finally{$other();$worker->rollBack();}
    Vp3CloudProcessV1::finish();
    $trace=array_column(Vp3CloudProcessV1::recent(),null,'trace')[$id];
    verify_heartbeat(!str_contains(implode(' ',$trace['stages']),'overlap.')
        &&!str_contains(file_get_contents($dir.'/jobs.jsonl'),'PRIVATE_LABEL'),'unrelated holder or arbitrary label leaked');
    // A concurrent heartbeat can invalidate an optimistic scrub. Only a
    // fresh read inside the owner transaction can authorize a replacement.
    $writer->exec("UPDATE agent_activity_state SET details_json='invalid' WHERE user_id=1");
    HeartbeatProbe::$refresh=true;
    verify_heartbeat(!vp3_live_context_expire_v1($writer,['id'=>1])&&!HeartbeatProbe::$refresh,'cleanup failed to recheck');
    $context=['activity_tab'=>str_repeat('a',32),'activity_sequence'=>1,'activity_observed_at'=>(int)floor(microtime(true)*1000),
        'conversation_id'=>8,'visible'=>true,'focused'=>true];
    agent_activity_v94_record(['id'=>1],'chat','working',$context,saved:$saved);
    verify_heartbeat($saved,'fresh observation commit missing');
    agent_activity_v94_record(['id'=>1],'chat','working',$context,saved:$saved);
    verify_heartbeat(!$saved,'replay claimed a save');
    $context['activity_tab']=str_repeat('b',32);
    $context['activity_observed_at']++;
    $context['focused']=false;
    agent_activity_v94_record(['id'=>1],'chat','idle',$context,saved:$saved);
    verify_heartbeat(!$saved&&(int)$worker->query('SELECT COUNT(*) FROM agent_activity_events')->fetchColumn()===1,
        'background tab claimed or duplicated a transition');
    echo "PASS local review overlap, unrelated holder redaction, no-op sweep, cleanup race, replay and background fencing\n";

    vp3_role_install_v3($writer);
    $scope=[1,7,8,str_repeat('c',32)];$otherScope=[1,7,9,str_repeat('c',32)];
    $samples=[];$now=time();
    for($i=1;$i<=28;$i++)$samples['reader-'.$i]=['complete',hash('sha256',(string)$i)];
    $writer->beginTransaction();
    vp3_initiative_owner_lock_v1($writer,['id'=>1]);
    vp3_role_coverage_batch_v3($writer,$otherScope,$samples,$now);
    HeartbeatProbe::$coverageWrites=0;
    vp3_role_coverage_batch_v3($writer,$scope,$samples,$now);
    verify_heartbeat(HeartbeatProbe::$coverageWrites===2,'coverage wrote per specialist');
    $next=$samples;$next['reader-1'][0]='limited';
    vp3_role_coverage_batch_v3($writer,$scope,$next,$now+1);
    vp3_role_coverage_batch_v3($writer,$scope,$samples,$now);
    $writer->commit();
    $current=vp3_role_rows_v3($writer,$scope,'coverage',$now+2);
    $untouched=vp3_role_rows_v3($writer,$otherScope,'coverage',$now+2);
    verify_heartbeat(count($current)===28&&count($untouched)===28
        &&$current[0]['status']==='limited'&&$untouched[0]['status']==='complete'
        &&(int)$writer->query('SELECT COUNT(*) FROM vp3_role_journal_v3')->fetchColumn()===84,
        'coverage lost a receipt, crossed scope or replayed a stale status');
    echo "PASS 28 role receipts in two statements with scoped history and replay preservation\n";
}finally{
    foreach([$writer,$worker] as $connection)if($connection->inTransaction())$connection->rollBack();
    $writer->exec("DROP DATABASE `$name`");
    if(isset($root)){
        foreach(glob($dir.'/*') as $file)unlink($file);
        foreach([$dir.'/.htaccess',$root.'/heartbeat-worker.php',$root.'/includes/cloud-process-debug-v1.php'] as $file)
            if(is_file($file))unlink($file);
        foreach([$dir,dirname($dir),dirname($dir,2),$root.'/includes',$root] as $folder)if(is_dir($folder))rmdir($folder);
    }
}
