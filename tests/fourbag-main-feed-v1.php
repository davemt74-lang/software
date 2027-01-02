<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli')exit;
require_once __DIR__.'/../includes/fourbag-main-feed-v1.php';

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
    $row=vp3_fb33_row($db,7);
    echo "READY\n";fflush(STDOUT);
    if(trim(fgets(STDIN))!=='GO')exit(2);
    echo json_encode(vp3_fourbag_feed_sync_v1($db,$user,$row),JSON_THROW_ON_ERROR);
    exit;
}
function concurrentFeed(string $dsn):array
{
    $workers=[];
    for($i=0;$i<4;$i++){
        $proc=proc_open([PHP_BINARY,__FILE__,'--worker'],[['pipe','r'],['pipe','w'],['pipe','w']],$pipes);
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
    $file=tempnam(sys_get_temp_dir(),'vp3fb');
    $dsn='sqlite:'.$file;
}
try{
    $db=openFeed($dsn);
    $auto=$mysql?'BIGINT PRIMARY KEY AUTO_INCREMENT':'INTEGER PRIMARY KEY AUTOINCREMENT';
    foreach([
        'users(id INT PRIMARY KEY,is_active INT)',
        'user_agents(id INT PRIMARY KEY,owner_user_id INT,is_active INT,is_default INT,agent_role VARCHAR(32),is_profile_agent INT,display_name VARCHAR(60))',
        'chat_conversations(id BIGINT PRIMARY KEY,user_id INT,user_agent_id INT,artist_workspace_id INT,team_workspace_id INT,is_shared INT,updated_at DATETIME)',
        "chat_messages(id $auto,conversation_id BIGINT,user_id INT,role VARCHAR(32),message TEXT,context_json TEXT,created_at DATETIME)",
        'agent_main_feeds_v1(owner_user_id INT PRIMARY KEY,conversation_id BIGINT UNIQUE)',
        'settings(setting_key VARCHAR(120) PRIMARY KEY,setting_value TEXT)'
    ] as $table)$db->exec('CREATE TABLE '.$table.($mysql?' ENGINE=InnoDB':''));
    vp3_fb33_install($db);
    $db->exec("INSERT INTO users VALUES(7,1),(8,1)");
    $db->exec("INSERT INTO user_agents VALUES(10,7,1,1,'assistant',0,'Private'),(11,7,1,0,'profile',1,'Public')");
    $db->exec("INSERT INTO chat_conversations VALUES (1,8,NULL,NULL,NULL,0,NULL),(2,7,10,NULL,NULL,1,NULL),
        (3,7,10,12,NULL,0,NULL),(4,7,10,NULL,15,0,NULL),(5,7,11,NULL,NULL,0,NULL)");
    $db->exec("INSERT INTO vp3_fourbag_v33 VALUES (7,'0123456789abcdef01234567','private-token','linked',1)");
    $row=vp3_fb33_row($db,7);
    $sync=static fn()=>vp3_fourbag_feed_sync_v1($db,$user,$row);
    $count=static fn()=>(int)$db->query('SELECT COUNT(*) FROM chat_messages')->fetchColumn();
    checkFeed($sync()===null&&$count()===0,'Never post into shared, profile, team, artist or foreign Chat');
    $db->exec('INSERT INTO chat_conversations VALUES(6,7,10,NULL,NULL,0,NULL),(7,7,10,NULL,NULL,0,NULL)');
    $db->beginTransaction();checkFeed($sync()===null&&$db->inTransaction(),'Caller owns transaction');$db->rollBack();
    $participant=['id'=>7];checkFeed($sync()===null,'No participant');$participant=null;
    $denyChat=true;checkFeed($sync()===null,'No Chat permission');$denyChat=false;
    checkFeed(vp3_fourbag_feed_sync_v1($db,['id'=>8,'is_active'=>1],$row)===null,'No foreign owner');
    $db->exec('UPDATE users SET is_active=0 WHERE id=7');
    checkFeed($sync()===null&&$count()===0,'No inactive owner');$db->exec('UPDATE users SET is_active=1 WHERE id=7');
    if($mysql){
        $lock=openFeed($dsn);$lock->beginTransaction();
        $lock->exec('UPDATE users SET is_active=1 WHERE id=7');
        $before=$db->query('SELECT @@SESSION.innodb_lock_wait_timeout')->fetchColumn();
        checkFeed($sync()===null&&!$db->inTransaction()&&$count()===0,'Defer on busy owner');
        checkFeed($before===$db->query('SELECT @@SESSION.innodb_lock_wait_timeout')->fetchColumn(),'Restore timeout');
        $lock->rollBack();
    }
    $tabs=concurrentFeed($dsn);
    checkFeed($count()===1&&count(array_filter(array_column($tabs,'created')))===1,'Only one tab creates');
    $id=(int)$db->query('SELECT id FROM chat_messages')->fetchColumn();
    $expected=['agent_id'=>10,'conversation_id'=>6,'message_id'=>$id,'created'=>false];
    foreach($tabs as $tab)checkFeed($tab!==null&&array_replace($tab,['created'=>false])===$expected,'All tabs hydrate same saved marker');
    checkFeed($sync()===$expected&&$count()===1,'Refresh existing marker');
    $m=$db->query('SELECT * FROM chat_messages')->fetch(PDO::FETCH_ASSOC);
    checkFeed($m['user_id']===null&&$m['role']==='assistant'&&$m['message']==='Fourbag player connection.'
        &&json_decode($m['context_json'],true)===['source'=>'fourbag_connection_v1'],'Only neutral content');
    $saved=$db->query('SELECT setting_value FROM settings')->fetchColumn();
    checkFeed(!str_contains($saved,'private-token')&&!str_contains($saved,$row['link_ref']),'No secrets');
    $db->exec("UPDATE vp3_fourbag_v33 SET link_state='paused'");
    checkFeed($sync()===null&&vp3_fourbag_feed_sync_v1($db,$user,vp3_fb33_row($db,7))===null,'Pause rejects stale and current links');
    $db->exec("UPDATE vp3_fourbag_v33 SET link_state='linked'");
    checkFeed($sync()===$expected,'Resume same card');
    $db->exec('UPDATE chat_conversations SET is_shared=1 WHERE id=6');
    checkFeed($sync()===null&&$count()===1,'Sharing disables feed without retargeting');
    $db->exec('UPDATE chat_conversations SET is_shared=0 WHERE id=6');
    $db->exec("UPDATE chat_messages SET message='Changed'");
    checkFeed($sync()===null&&$count()===1,'Edited marker cannot be rebound');
    $db->exec('DELETE FROM chat_messages');
    checkFeed($sync()===null&&$count()===0,'Deleted marker stays deleted');
    $db->exec('DELETE FROM vp3_fourbag_v33');
    checkFeed($sync()===null,'Unlink rejects stale link');
    $db->exec("INSERT INTO vp3_fourbag_v33 VALUES (7,'fedcba9876543210fedcba98','new-token','linked',2)");
    $new=vp3_fb33_row($db,7);
    $next=vp3_fourbag_feed_sync_v1($db,$user,$new);
    checkFeed($next['created']&&$next['message_id']!==$id&&$sync()===null&&$count()===1,'Fresh link gets fresh marker');
    checkFeed((int)$db->query('SELECT COUNT(*) FROM settings')->fetchColumn()===1,'Only one receipt');
    echo ($mysql?$db->query('SELECT VERSION()')->fetchColumn():'SQLite')." PASS Fourbag Main Feed, 4 simultaneous workers, owner isolation, stale links, deletion and relink\n";
}finally{
    if($mysql)$admin->exec('DROP DATABASE '.$name);
    else unlink($file);
}
