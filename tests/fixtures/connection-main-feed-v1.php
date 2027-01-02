<?php
declare(strict_types=1);

// Four concurrent PHP sessions, with a private disposable SQLite or MySQL database.
if(PHP_SAPI!=='cli'||!isset($feedRead,$feedSync))exit;

function has_permission(string $cap,array $user,bool $fresh=false):bool
{
    return in_array($cap,['chat.access','account.access'],true)&&empty($GLOBALS['denyChat']);
}
function vp3_participant_scope_v1():?array{return $GLOBALS['participant']??null;}
function checkFeed(bool $ok,string $why):void{if(!$ok)throw new RuntimeException($why);}
function openFeed(string $dsn):PDO
{
    $db=new PDO($dsn,getenv('VP3_TEST_MYSQL_USER')?:null,getenv('VP3_TEST_MYSQL_PASS')?:null,
        [PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_EMULATE_PREPARES=>false]);
    if(str_starts_with($dsn,'sqlite:'))$db->exec('PRAGMA busy_timeout=5000');
    return $db;
}
$user=['id'=>7,'is_active'=>1];
if(($argv[1]??'')==='--worker'){
    $db=openFeed(trim(fgets(STDIN)));
    $row=$feedRead($db,7);
    echo "READY\n";fflush(STDOUT);
    if(trim(fgets(STDIN))!=='GO')exit(2);
    echo json_encode($feedSync($db,$user,$row),JSON_THROW_ON_ERROR);
    exit;
}
function concurrentFeed(string $dsn):array
{
    $workers=[];
    for($i=0;$i<4;$i++){
        $proc=proc_open([PHP_BINARY,$_SERVER['SCRIPT_FILENAME'],'--worker'],[['pipe','r'],['pipe','w'],['pipe','w']],$pipes);
        fwrite($pipes[0],$dsn."\n");
        $workers[]=[$proc,$pipes];
    }
    foreach($workers as [$proc,$pipes]){
        if(fgets($pipes[1])!=="READY\n")throw new RuntimeException('Worker startup failed '.stream_get_contents($pipes[2]));
    }
    foreach($workers as [$proc,$pipes]){fwrite($pipes[0],"GO\n");fclose($pipes[0]);}
    $results=[];
    foreach($workers as [$proc,$pipes]){
        $out=stream_get_contents($pipes[1]);
        $err=stream_get_contents($pipes[2]);
        fclose($pipes[1]);fclose($pipes[2]);
        checkFeed(proc_close($proc)===0&&$err==='','Worker failed '.$err);
        $results[]=json_decode($out,true,4,JSON_THROW_ON_ERROR);
    }
    return $results;
}

$mysql=getenv('VP3_TEST_MYSQL_DSN');
if($mysql){
    $admin=openFeed($mysql);
    $name='vp3_feed_'.bin2hex(random_bytes(6));
    $admin->exec('CREATE DATABASE '.$name);
    $dsn=$mysql.';dbname='.$name;
}else{
    $file=tempnam(sys_get_temp_dir(),'vp3feed');
    $dsn='sqlite:'.$file;
}
function installFeed(PDO $db):void
{
    $mysql=$db->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql';
    $auto=$mysql?'BIGINT PRIMARY KEY AUTO_INCREMENT':'INTEGER PRIMARY KEY AUTOINCREMENT';
    foreach([
        'users(id INT PRIMARY KEY,is_active INT)',
        'user_agents(id INT PRIMARY KEY,owner_user_id INT,is_active INT,is_default INT,agent_role VARCHAR(32),is_profile_agent INT,display_name VARCHAR(60))',
        'chat_conversations(id BIGINT PRIMARY KEY,user_id INT,user_agent_id INT,artist_workspace_id INT,team_workspace_id INT,is_shared INT,updated_at DATETIME)',
        "chat_messages(id $auto,conversation_id BIGINT,user_id INT,role VARCHAR(32),message TEXT,context_json TEXT,created_at DATETIME)",
        'agent_main_feeds_v1(owner_user_id INT PRIMARY KEY,conversation_id BIGINT UNIQUE)',
        'settings(setting_key VARCHAR(120) PRIMARY KEY,setting_value TEXT)'
    ] as $table)$db->exec('CREATE TABLE '.$table.($mysql?' ENGINE=InnoDB':''));
    $db->exec("INSERT INTO users VALUES(7,1),(8,1)");
    $db->exec("INSERT INTO user_agents VALUES(10,7,1,1,'assistant',0,'Private'),(11,7,1,0,'profile',1,'Public')");
    $db->exec("INSERT INTO chat_conversations VALUES (1,8,NULL,NULL,NULL,0,NULL),(2,7,10,NULL,NULL,1,NULL),
        (3,7,10,12,NULL,0,NULL),(4,7,10,NULL,15,0,NULL),(5,7,11,NULL,NULL,0,NULL)");
}
