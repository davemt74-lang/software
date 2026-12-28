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
    public static bool $release=false;
    protected function __construct(){}
    public function execute(?array $params=null):bool
    {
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
}finally{
    foreach([$writer,$worker] as $connection)if($connection->inTransaction())$connection->rollBack();
    $writer->exec("DROP DATABASE `$name`");
}
