<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli')exit;
require_once __DIR__.'/../includes/fitness-main-feed-v1.php';
require_once __DIR__.'/../includes/fourbag-main-feed-v1.php';

$feedRead='vp3_fitness_grant_v2';
$feedSync='vp3_fitness_feed_sync_v1';
require __DIR__.'/fixtures/connection-main-feed-v1.php';
try{
    $db=openFeed($dsn);
    installFeed($db);
    if(!$mysql)$db->sqliteCreateFunction('NOW',static fn()=>gmdate('Y-m-d H:i:s'));
    $db->exec('CREATE TABLE user_connected_sites(id INT PRIMARY KEY,user_id INT,app_key VARCHAR(32),client_id VARCHAR(32),
        status VARCHAR(16),metadata_json TEXT)');
    $db->exec('CREATE TABLE user_connected_site_codes(id INT PRIMARY KEY,connection_id INT,code_hash CHAR(64),used_at DATETIME,expires_at DATETIME)');
    $db->exec("INSERT INTO user_connected_sites VALUES(41,7,'fitness','fitness','active',NULL)");
    $grant=static fn()=>vp3_fitness_grant_v2($db,7);
    $sync=static fn()=>vp3_fitness_feed_sync_v1($db,$user,$grant()??[]);
    $count=static fn()=>(int)$db->query('SELECT COUNT(*) FROM chat_messages')->fetchColumn();
    $legacy=$grant();
    checkFeed($sync()===null&&$count()===0,'No foreign, profile, team, artist or shared feed');
    $db->exec('INSERT INTO chat_conversations VALUES(6,7,10,NULL,NULL,0,NULL),(7,7,10,NULL,NULL,0,NULL)');
    $participant=['id'=>7];checkFeed($sync()===null,'No participant');$participant=null;
    $denyChat=true;checkFeed($sync()===null,'No Chat permission');$denyChat=false;
    checkFeed(vp3_fitness_feed_sync_v1($db,['id'=>8,'is_active'=>1],$legacy)===null,'No foreign grant');
    $db->exec('UPDATE users SET is_active=0 WHERE id=7');
    checkFeed($sync()===null&&$count()===0,'No inactive owner');
    $db->exec('UPDATE users SET is_active=1 WHERE id=7');
    $db->beginTransaction();
    checkFeed($sync()===null&&$db->inTransaction(),'Preserve caller transaction');
    $db->rollBack();
    if($mysql){
        $lock=openFeed($dsn);$lock->beginTransaction();
        $lock->exec('UPDATE user_connected_sites SET user_id=7 WHERE id=41');
        $before=$db->query('SELECT @@SESSION.innodb_lock_wait_timeout')->fetchColumn();
        checkFeed($sync()===null&&!$db->inTransaction()&&$count()===0,'Busy grant defers posting');
        checkFeed($before===$db->query('SELECT @@SESSION.innodb_lock_wait_timeout')->fetchColumn(),'Restore timeout');
        $lock->rollBack();
    }
    $tabs=concurrentFeed($dsn);
    checkFeed($count()===1&&count(array_filter(array_column($tabs,'created')))===1,'Exactly one legacy backfill');
    $first=$sync();
    checkFeed($first['conversation_id']===6&&$first['agent_id']===10&&!$first['created'],'Private Main Feed only');
    foreach($tabs as $tab)checkFeed($tab&&array_replace($tab,['created'=>false])===$first,'Identical card in every tab');

    $secret=random_bytes(32);
    $authorize=static function(bool $linked)use($db,$grant):string{
        $meta=$linked?json_decode((string)$grant()['metadata_json'],true)??[]:[];
        $meta['fitness_status']=$linked?'confirmed':'pending';
        $meta['fitness_proof']=$proof=bin2hex(random_bytes(32));
        $meta['fitness_enable']='';
        $db->prepare("UPDATE user_connected_sites SET status='active',metadata_json=? WHERE id=41")
            ->execute([json_encode($meta,JSON_THROW_ON_ERROR)]);
        $db->exec('DELETE FROM user_connected_site_codes');
        $db->prepare('INSERT INTO user_connected_site_codes VALUES(1,41,?,NULL,?)')
            ->execute([$proof,gmdate('Y-m-d H:i:s',time()+3600)]);
        return $proof;
    };
    $confirm=static function(string $proof,bool $consume=true)use($db,$secret):string{
        if($consume)$db->exec('UPDATE user_connected_site_codes SET used_at=NOW()');
        $body=json_encode(['op'=>'confirm','uid'=>7,'ts'=>time(),'proof'=>$proof],JSON_THROW_ON_ERROR);
        return vp3_fit_receive_v1($db,$secret,$body,hash_hmac('sha256',"VP3-Fitness/13\n".$body,$secret))['state'];
    };
    checkFeed($confirm($authorize(true))==='linked'&&$sync()===$first&&$count()===1,'Legacy repeat login keeps receipt');
    $db->exec("UPDATE user_connected_sites SET status='revoked',metadata_json=NULL");
    checkFeed(!$grant()&&vp3_fitness_feed_sync_v1($db,$user,$legacy)===null,'Reject stale grant after disconnect');
    $proof=$authorize(false);
    checkFeed($sync()===null&&$confirm($proof,false)==='disconnected'&&$count()===1,'Pending and unused code stay silent');
    checkFeed($confirm($proof)==='linked'&&$count()===2,'Verified relink posts while Chat is closed');
    $second=$sync();
    checkFeed($second['message_id']!==$first['message_id']&&!$second['created'],'New cycle has its own card on the same grant id');
    checkFeed(vp3_fitness_feed_sync_v1($db,$user,$legacy)===null,'Stale grant cannot rebind');
    checkFeed($confirm($proof)==='disconnected'&&$confirm($authorize(true))==='linked'&&$count()===2&&$sync()===$second,
        'Replay and real repeat login do not duplicate the post');
    foreach($db->query('SELECT * FROM chat_messages') as $m){
        checkFeed($m['role']==='assistant'&&$m['user_id']===null&&$m['message']==='VP3 Fitness connected.'
            &&json_decode($m['context_json'],true)===['source'=>'fitness_connection_v1'],'No health data or proofs in Chat');
    }
    $db->exec('UPDATE chat_conversations SET is_shared=1 WHERE id=6');
    checkFeed($sync()===null&&$count()===2,'Do not retarget shared feed');
    $db->exec('UPDATE chat_conversations SET is_shared=0 WHERE id=6');
    $db->exec("UPDATE chat_messages SET message='Edited'");
    checkFeed($sync()===null&&$count()===2,'Do not hydrate edited messages');
    $db->exec('DELETE FROM chat_messages');
    checkFeed($sync()===null&&$count()===0,'Deletion survives reload');

    // Fail the post-commit hook deliberately. A later private Chat safely catches up.
    $db->exec('ALTER TABLE settings RENAME TO unavailable_settings');
    checkFeed($confirm($authorize(false))==='linked'&&$grant()['linked']&&$count()===0,'Feed outage leaves confirmation intact');
    $db->exec('ALTER TABLE unavailable_settings RENAME TO settings');
    checkFeed($sync()['created']&&!$sync()['created']&&$count()===1,'One delayed announcement');
    vp3_fb33_install($db);
    $db->exec("INSERT INTO vp3_fourbag_v33 VALUES(7,'0123456789abcdef01234567','private-token','linked',1)");
    $other=vp3_fourbag_feed_sync_v1($db,$user,vp3_fb33_row($db,7));
    checkFeed($other['created']&&$sync()['message_id']!==$other['message_id']&&$count()===2,'Independent Fourbag and Fitness cards');
    echo ($mysql?$db->query('SELECT VERSION()')->fetchColumn():'SQLite')." PASS Fitness confirmation, closed Chat, four simultaneous tabs, recovery, reauthorization, privacy and relink\n";
}finally{
    if($mysql)$admin->exec('DROP DATABASE '.$name);
    else unlink($file);
}
