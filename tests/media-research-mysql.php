<?php
declare(strict_types=1);

// Explicit disposable native MySQL. Never log database credentials or arguments.
ini_set('zend.exception_ignore_args','1');
set_exception_handler(static function(Throwable $error): void{
    $state=$error instanceof PDOException?(string)($error->errorInfo[0]??''):'';
    fwrite(STDERR,json_encode(['fixture_failure'=>true,'error_class'=>get_class($error),
        'public_code'=>is_int($error->getCode())?$error->getCode():0,
        'sql_state'=>preg_match('/\A[A-Z0-9]{5}\z/D',$state)?$state:'',
        'driver_code'=>$error instanceof PDOException?(int)($error->errorInfo[1]??0):0,
        'file'=>basename($error->getFile()),'line'=>$error->getLine()],JSON_THROW_ON_ERROR).PHP_EOL);exit(1);
});
$dsn=(string)(getenv('MEDIA_RESEARCH_MYSQL_DSN')?:getenv('VP3_MYSQL_TEST_DSN'));
if(!str_starts_with($dsn,'mysql:'))throw new RuntimeException('An explicit disposable MySQL research fixture DSN is required.');
$databaseUser=(string)(getenv('MEDIA_RESEARCH_MYSQL_USER')?:getenv('VP3_MYSQL_TEST_USER')?:'root');
$password=(string)(getenv('MEDIA_RESEARCH_MYSQL_PASSWORD')?:getenv('VP3_MYSQL_TEST_PASSWORD'));
$options=[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC,PDO::ATTR_EMULATE_PREPARES=>false];
$database='media_research_'.bin2hex(random_bytes(6));
$admin=new PDO($dsn,$databaseUser,$password,$options);
$parts=array_values(array_filter(explode(';',substr($dsn,6)),static fn(string $part):bool=>preg_match('/\A\s*dbname\s*=/i',$part)!==1));
$fixtureDsn='mysql:'.implode(';',$parts).';dbname='.$database;
$created=false;
register_shutdown_function(static function()use($admin,$database,&$created):void{if($created)$admin->exec('DROP DATABASE `'.$database.'`');});

// The same controlled host availability used by the SQLite scope fixture.
function agent_brain_schema_ready():bool{return true;}
function agent_brain_normalize(string $text):string{return strtolower(trim($text));}
function agent_brain_sentences(string $text):array{return [$text];}
function user_calendar_default_timezone_v1300(PDO $pdo,array $user):string{return 'UTC';}
function calendar_schedule_awareness_snapshot_v1330(PDO $pdo,array $user,DateTimeImmutable $now,int $days,bool $includeHomeServer=true):array
{
    if($includeHomeServer)throw new LogicException('The native fixture cannot probe a paired calendar.');
    return ['available'=>true,'timezone'=>'UTC','upcoming'=>[],'current'=>null,'conflicts'=>[],'next'=>null,'starts_soon'=>false];
}
function vp3_agent_runtime_plan_v420(PDO $pdo,array $user,int $agentId,string $surface='chat'):array
{
    return ['route'=>'vp3_cloud','blocked'=>false,'cloud'=>['ready'=>true],'effective_preference'=>'vp3_cloud',
        'home'=>['supported'=>false],'try_homeserver'=>false];
}
function ai_generate_chat_response(...$arguments):array{throw new LogicException('No native research fixture may contact a live model.');}

$admin->exec('CREATE DATABASE `'.$database.'`');$created=true;
putenv('VP3_IMAGE_TEST_DSN='.$fixtureDsn);putenv('VP3_IMAGE_TEST_USER='.$databaseUser);putenv('VP3_IMAGE_TEST_PASSWORD='.$password);
require __DIR__.'/fixtures/image-generation-v1.php';
$pdo->setAttribute(PDO::ATTR_EMULATE_PREPARES,false);
require_once dirname(__DIR__).'/includes/agent-memory-scope-v410.php';
require_once dirname(__DIR__).'/includes/agent-brain-v122.php';
require_once dirname(__DIR__).'/includes/agent-activity-v94.php';
require_once dirname(__DIR__).'/includes/agent-initiative-runtime-v1.php';
require_once dirname(__DIR__).'/includes/agent-reminders-v1.php';
$GLOBALS['initiativeBrainAccess']=true;$GLOBALS['mediaResearchNativeDatabase']=true;
date_default_timezone_set('UTC');
$pdo->exec("ALTER TABLE chat_conversations ADD COLUMN updated_at DATETIME;
    ALTER TABLE chat_conversations ADD COLUMN title VARCHAR(190);
    ALTER TABLE chat_messages MODIFY id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT;
    INSERT INTO user_agents VALUES(17,1,1,'Owner one Agent A'),(18,1,1,'Owner one Agent B'),(19,2,1,'Owner two Agent');
    INSERT INTO chat_conversations(id,user_id,user_agent_id,title) VALUES
      (170,1,17,'Research origin'),(171,1,17,'Another private Chat'),(180,1,18,'Sibling Agent'),(190,2,19,'Foreign owner');
    CREATE TABLE agent_memory_items(id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,user_id INT UNSIGNED,user_agent_id INT UNSIGNED NULL,
      memory_type VARCHAR(40),subject VARCHAR(190),memory_text TEXT,memory_hash CHAR(64),memory_scope_version SMALLINT,
      source_archive_id BIGINT NULL,confidence DOUBLE,occurrence_count INT,first_seen_at DATETIME,last_seen_at DATETIME,is_active TINYINT,metadata_json TEXT,
      UNIQUE KEY owner_memory(user_id,memory_hash),KEY idx_agent_memory_agent_type_v410(user_id,user_agent_id,memory_type),
      KEY idx_agent_memory_agent_occurrence_v410(user_id,user_agent_id,last_seen_at)) ENGINE=InnoDB;
    CREATE TABLE agent_chat_archive(id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,user_id INT UNSIGNED,user_agent_id INT UNSIGNED NULL,created_at DATETIME,
      KEY idx_agent_archive_agent_created_v410(user_id,user_agent_id,created_at)) ENGINE=InnoDB;
    CREATE TABLE user_data_policies(owner_user_id INT UNSIGNED,resource_type VARCHAR(40),resource_id VARCHAR(190),audience_scope VARCHAR(40),
      owner_agents_allowed TINYINT,profile_agent_allowed TINYINT,stonefellow_shared TINYINT) ENGINE=InnoDB;
    CREATE TABLE user_agent_data_rules(agent_id INT UNSIGNED,resource_type VARCHAR(40),resource_id VARCHAR(190),access_mode VARCHAR(40)) ENGINE=InnoDB;
    CREATE TABLE agent_activity_state(user_id INT UNSIGNED PRIMARY KEY,surface VARCHAR(30),context_key VARCHAR(80),task_title VARCHAR(190),
      activity_state VARCHAR(30),last_heartbeat_at DATETIME,idle_since_at DATETIME,details_json TEXT) ENGINE=InnoDB;
    CREATE TABLE agent_activity_events(id INT PRIMARY KEY) ENGINE=InnoDB;");
if($pdo->getAttribute(PDO::ATTR_DRIVER_NAME)!=='mysql'||$pdo->getAttribute(PDO::ATTR_EMULATE_PREPARES))throw new RuntimeException('Native prepared statements are required.');
echo 'Native MySQL '. $pdo->query('SELECT VERSION()')->fetchColumn().' with emulated prepares disabled'.PHP_EOL;
require __DIR__.(!empty($GLOBALS['mediaResearchMysqlReminderSuite'])?'/media-research-reminders-v1.php':'/media-research-v1.php');
echo (!empty($GLOBALS['mediaResearchMysqlReminderSuite'])?'MEDIA_RESEARCH_REMINDERS_MYSQL':'MEDIA_RESEARCH_MYSQL').'=PASS (native prepared statements; zero skipped cases)'.PHP_EOL;
