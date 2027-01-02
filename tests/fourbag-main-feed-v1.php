<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli')exit;
require_once __DIR__.'/../includes/fourbag-main-feed-v1.php';

$feedRead='vp3_fb33_row';
$feedSync='vp3_fourbag_feed_sync_v1';
require __DIR__.'/fixtures/connection-main-feed-v1.php';
try{
    $db=openFeed($dsn);
    installFeed($db);
    vp3_fb33_install($db);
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
