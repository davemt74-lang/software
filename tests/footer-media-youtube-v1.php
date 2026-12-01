<?php
declare(strict_types=1);
require_once dirname(__DIR__).'/includes/footer-media-youtube-v1.php';
function db():PDO{return $GLOBALS['pdo'];}
$dsn=(string)getenv('VP3_TEST_MYSQL_DSN');$options=[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC];
if($dsn==='')$pdo=new PDO('sqlite::memory:',null,null,$options);
else{
    $server=new PDO($dsn,getenv('VP3_TEST_MYSQL_USER')?:'root',(string)getenv('VP3_TEST_MYSQL_PASS'),$options);
    $name='vp3_footer_media_'.bin2hex(random_bytes(6));$server->exec('CREATE DATABASE '.$name.' CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');
    register_shutdown_function(static fn()=>$server->exec('DROP DATABASE IF EXISTS '.$name));
    $pdo=new PDO(preg_replace('/;dbname=[^;]*/','',$dsn).';dbname='.$name,getenv('VP3_TEST_MYSQL_USER')?:'root',(string)getenv('VP3_TEST_MYSQL_PASS'),$options);
}
$pdo->exec('CREATE TABLE settings(setting_key VARCHAR(128) PRIMARY KEY,setting_value TEXT);CREATE TABLE users(id INT UNSIGNED PRIMARY KEY);INSERT INTO users VALUES(1),(2);
 CREATE TABLE user_agents(id INTEGER PRIMARY KEY,owner_user_id INTEGER,is_active INTEGER);INSERT INTO user_agents VALUES(7,1,1),(8,2,1);
 CREATE TABLE chat_conversations(id INTEGER PRIMARY KEY,user_id INTEGER,user_agent_id INTEGER);INSERT INTO chat_conversations VALUES(41,1,7),(42,2,8);
 CREATE TABLE chat_messages(id BIGINT UNSIGNED PRIMARY KEY,conversation_id INTEGER,role VARCHAR(16));INSERT INTO chat_messages VALUES(501,41,\'assistant\'),(502,42,\'assistant\'),(503,41,\'user\')');
agent_connection_youtube_consent_schema_v1($pdo);agent_connection_youtube_results_schema_v1($pdo);vp3_youtube_playback_install_v1($pdo);
agent_connection_youtube_set_consent_v1($pdo,1,true,true);agent_connection_youtube_set_consent_v1($pdo,2,true,true);
$video=['video_id'=>'abcdefghijk','title'=>'Private workshop','made_for_kids'=>false];$other=['video_id'=>'zyxwvutsrqp','title'=>'Second workshop','made_for_kids'=>false];
foreach([501=>41,502=>42,503=>41] as $message=>$cid)agent_connection_youtube_results_save_v1($pdo,$cid===41?1:2,$cid,$message,['query'=>'Workshops','suggestion_kind'=>'playlist','expires_at'=>time()+600,'videos'=>[$video,$other]]);
$input=['message_id'=>'501','video_id'=>$video['video_id']];$checks=0;
function check_media(bool $ok,string $label):void{if(!$ok)throw new RuntimeException($label);$GLOBALS['checks']++;echo 'PASS '.$label.PHP_EOL;}
$read=static fn(array $extra=[],int $owner=1)=>vp3_footer_media_youtube_source_v1($pdo,['id'=>$owner],array_replace($input,$extra));
$fresh=$read();check_media($fresh['owner_user_id']===1&&$fresh['conversation_id']===41&&$fresh['agent_id']===7&&strlen($fresh['playback']['captureKey'])===32,'fresh native source retains exact private owner, Chat and Agent');
foreach([['message_id'=>'502'],['message_id'=>'503'],['message_id'=>'-1'],['video_id'=>'not-a-video'],['video_id'=>'00000000000'],['url'=>'https://outside.test'],['play_id'=>[]],['playlist_id'=>'bad']] as $bad)check_media($read($bad)===null,'reject changed, unowned or extended navigation hint');
check_media($read([],2)===null,'another account cannot reauthorize the saved reference');
$play='aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa';$key=$fresh['playback']['captureKey'];
check_media(vp3_youtube_history_record_v1($pdo,1,501,$video['video_id'],$play,$key),'real player start uses the existing history writer');
vp3_youtube_position_record_v1($pdo,1,501,$video['video_id'],$play,$key,27452,8);
$continued=$read(['play_id'=>$play]);check_media($continued['continuation']['recorded']&&$continued['continuation']['position_seq']===8&&$continued['continuation']['watch_seconds']===0,'navigation reads actual canonical receipt and sequence without inventing watched time');
check_media($read(['play_id'=>$play,'video_id'=>$other['video_id']])===null,'a canonical play identity cannot change videos');
vp3_youtube_history_change_v1($pdo,1,'remove_history',$play);$removed=$read(['play_id'=>$play]);
check_media(!$removed['continuation']['recorded']&&$removed['playback']['captureKey']==='','navigation never recreates a removed listen');
check_media((int)$pdo->query('SELECT COUNT(*) FROM vp3_youtube_playback_v1')->fetchColumn()===0,'source resolution is read only');
$playlist=vp3_youtube_playlist_save_v1($pdo,1,501);$playlistPlay='bbbbbbbb-bbbb-4bbb-8bbb-bbbbbbbbbbbb';$key=vp3_youtube_capture_key_v1($pdo,1);
vp3_youtube_playlist_play_v1($pdo,1,$playlist,$video['video_id'],$playlistPlay,$key,'record');
vp3_youtube_playlist_play_v1($pdo,1,$playlist,$video['video_id'],$playlistPlay,$key,'position_save',5000,4);
$saved=$read(['playlist_id'=>$playlist,'play_id'=>$playlistPlay]);check_media($saved['continuation']['recorded']&&$saved['continuation']['position_seq']===4,'saved playlist continuation reuses its actual native receipt');
$pdo->exec('DELETE FROM chat_messages WHERE id=501');check_media($read()===null&&$read(['playlist_id'=>$playlist])['playlist_id']===$playlist,'deleted Chat revokes a normal result while its separately saved private playlist remains usable');
$pdo->prepare('UPDATE vp3_youtube_saved_playlists_v1 SET cached_until=1 WHERE playlist_id=?')->execute([$playlist]);check_media($read(['playlist_id'=>$playlist])===null,'navigation never refreshes stale provider metadata automatically');
$pdo->exec("INSERT INTO chat_messages VALUES(501,41,'assistant');UPDATE user_agents SET is_active=0 WHERE id=7");check_media($read()===null,'retired or reassigned source Agent blocks restoration');
$pdo->exec('UPDATE user_agents SET is_active=1 WHERE id=7');agent_connection_youtube_set_consent_v1($pdo,1,false);check_media($read()===null,'withdrawn connection consent blocks restoration');
echo 'FOOTER_MEDIA_YOUTUBE=PASS ('.$checks.' checks, '.$pdo->getAttribute(PDO::ATTR_DRIVER_NAME).')'.PHP_EOL;
