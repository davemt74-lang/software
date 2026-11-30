<?php
declare(strict_types=1);

/** Only the explicitly authorized disposable native fixture may be reset. */
$discoveryDsn=getenv('MUSIC_TEST_MYSQL_DSN')?:'';
if($discoveryDsn===''){echo "MUSIC_DISCOVERY_MYSQL_V1=SKIP MUSIC_TEST_MYSQL_DSN is unset; native behavior was not verified.\n";exit(0);}
if(getenv('MUSIC_DISCOVERY_RESET_TEST_DB')!=='1')throw new RuntimeException('Set MUSIC_DISCOVERY_RESET_TEST_DB=1 to authorize resetting exactly vp3_music_test.');
if(!str_starts_with($discoveryDsn,'mysql:')||!in_array('mysql',PDO::getAvailableDrivers(),true))throw new RuntimeException('Native MySQL PDO is required.');
set_error_handler(static function(int $severity,string $message,string $file,int $line):bool{if(error_reporting()&$severity)throw new ErrorException($message,0,$severity,$file,$line);return false;});
define('MUSIC_DISCOVERY_TEST_LIBRARY_ONLY',true);
require __DIR__.'/music-discovery-v1.php';

function music_discovery_native_connection_v1(): PDO
{
    $pdo=new MusicDiscoveryTestPDO(getenv('MUSIC_TEST_MYSQL_DSN'),getenv('MUSIC_TEST_MYSQL_USER')?:'',getenv('MUSIC_TEST_MYSQL_PASSWORD')?:'',[
        PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC,PDO::ATTR_EMULATE_PREPARES=>false,
    ]);
    if($pdo->query('SELECT DATABASE()')->fetchColumn()!=='vp3_music_test')throw new RuntimeException('The discovery native fixture requires exactly vp3_music_test.');
    $pdo->exec("SET SESSION time_zone='+00:00'");return $pdo;
}

$pdo=music_discovery_native_connection_v1();$pdo->exec('SET FOREIGN_KEY_CHECKS=0');
try{
    foreach($pdo->query('SELECT TABLE_NAME,TABLE_TYPE FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE()')->fetchAll() as $row){
        if(!preg_match('/\A[a-zA-Z0-9_]+\z/D',$row['TABLE_NAME']))throw new RuntimeException('Invalid native fixture table name.');
        $pdo->exec('DROP '.($row['TABLE_TYPE']==='VIEW'?'VIEW':'TABLE').' `'.$row['TABLE_NAME'].'`');
    }
}finally{$pdo->exec('SET FOREIGN_KEY_CHECKS=1');}
$portable=music_discovery_suite_v1($pdo);$other=music_discovery_native_connection_v1();$user=current_user();
music_discovery_check_v1((int)$pdo->query('SELECT CONNECTION_ID()')->fetchColumn()!==(int)$other->query('SELECT CONNECTION_ID()')->fetchColumn(),'native revocation uses an independent actual database connection');
music_discovery_check_v1(in_array($pdo->getAttribute(PDO::ATTR_EMULATE_PREPARES),[false,0],true)&&in_array($other->getAttribute(PDO::ATTR_EMULATE_PREPARES),[false,0],true),'both native connections use actual prepared statements');
$q=$pdo->prepare('SELECT result_id,revision FROM music_chat_results_v1 WHERE owner_user_id=11 AND conversation_id=42 AND request_key=?');$q->execute([hash('sha256','discovery-result')]);$row=$q->fetch();
if(!$row)throw new RuntimeException('Original native discovery result fixture is unavailable.');
$selection=['kind'=>'result','result_id'=>$row['result_id'],'revision'=>$row['revision'],'index'=>0];
$action=static fn(string $kind,array $extra=[]):array=>vp3_music_discovery_action_v1($pdo,$user,7,42,$kind,['selection'=>$selection]+$extra);
$before=music_discovery_digest_v1($pdo);
$duringAlbums=static function(callable $change)use($other):void{
    $GLOBALS['musicDiscoveryReadObserver']=static function(PDO $connection,string $sql)use($other,$change):void{
        if(str_contains($sql,'SELECT id FROM artist_catalog_albums_v181 WHERE workspace_id=')){
            $GLOBALS['musicDiscoveryReadObserver']=null;$change($other);
        }
    };
};
try{
    $duringAlbums(static fn(PDO $connection)=>$connection->exec('UPDATE chat_conversations SET user_id=22 WHERE id=42'));
    music_discovery_error_v1(fn()=>$action('read'),403,'independent connection revoking current Chat during page assembly blocks the complete response');$other->exec('UPDATE chat_conversations SET user_id=11 WHERE id=42');
    $duringAlbums(static fn(PDO $connection)=>$connection->exec("UPDATE music_recordings_v1 SET archived_at='2026-11-01 00:00:00' WHERE catalog_track_id=141"));
    music_discovery_error_v1(fn()=>$action('read'),409,'independent canonical origin archive cannot leave a stale artist destination');$other->exec('UPDATE music_recordings_v1 SET archived_at=NULL WHERE catalog_track_id=141');
    $GLOBALS['musicDiscoveryReadObserver']=static function(PDO $connection,string $sql)use($other):void{
        if(str_contains($sql,'SELECT id FROM artist_catalog_tracks_v181 WHERE workspace_id=')){
            $GLOBALS['musicDiscoveryReadObserver']=null;$other->exec('UPDATE artist_catalog_albums_v181 SET is_published=0 WHERE id=2');
        }
    };
    music_discovery_error_v1(fn()=>$action('read'),409,'independent withdrawal of an earlier album during recording assembly fails the whole composed page');$other->exec('UPDATE artist_catalog_albums_v181 SET is_published=1 WHERE id=2');
    $ordered=$action('read',['view'=>'album','album_id'=>65]);$cursor=$ordered['recordings']['next_after'];$number=$ordered['recordings']['items'][24]['track_number'];
    $GLOBALS['musicDiscoveryReadObserver']=static function(PDO $connection,string $sql)use($other,$cursor):void{
        if(str_contains($sql,'SELECT id FROM artist_catalog_tracks_v181 WHERE workspace_id=? AND album_id=? AND (')){
            $GLOBALS['musicDiscoveryReadObserver']=null;$other->exec('UPDATE artist_catalog_tracks_v181 SET track_number=99 WHERE id='.$cursor);
        }
    };
    music_discovery_error_v1(fn()=>$action('read',['view'=>'album','album_id'=>65,'tracks_after'=>$cursor]),409,'independent album reordering during continuation cannot return an unchecked ordering tuple');
    $other->prepare('UPDATE artist_catalog_tracks_v181 SET track_number=? WHERE id=?')->execute([$number,$cursor]);
    $duringAlbums(static fn(PDO $connection)=>$connection->exec('UPDATE users SET is_active=0 WHERE id=11'));
    music_discovery_error_v1(fn()=>vp3_music_discovery_profile_page_v1($pdo,['user_id'=>11,'username'=>'dawn-ensemble'],$user,['track_id'=>402]),409,'public profile rechecks live viewing account after an independent account revocation');$other->exec('UPDATE users SET is_active=1 WHERE id=11');
    $segment=$action('research');$grant=vp3_native_music_research_grant_v1($pdo,11);$researched=false;
    $GLOBALS['musicDiscoveryReadObserver']=static function(PDO $connection,string $sql)use($other,&$researched):void{
        if(str_contains($sql,"SELECT * FROM (SELECT 'initiative' AS source_kind"))$researched=true;
        if($researched&&str_contains($sql,'SELECT * FROM artist_catalog_tracks_v181 WHERE source_track_id=')){
            $GLOBALS['musicDiscoveryReadObserver']=null;$other->exec("DELETE FROM settings WHERE setting_key='native_music_research_owner_11'");
        }
    };
    music_discovery_error_v1(fn()=>$action('research',['cursor'=>$segment['next_cursor']]),403,'independent native grant revocation after research assembly blocks all retained projections');
    $other->prepare('INSERT INTO settings(setting_key,setting_value) VALUES(?,?)')->execute(['native_music_research_owner_11',$grant]);
    $researchPage=$action('research',['cursor'=>$segment['next_cursor']]);$finding=$researchPage['items'][0];$artistLookups=0;
    $GLOBALS['musicDiscoveryReadObserver']=static function(PDO $connection,string $sql)use($other,&$artistLookups):void{
        if(str_contains($sql,'SELECT w.id AS workspace_id,w.artist_user_id,u.display_name,p.username')&&++$artistLookups===2){
            $GLOBALS['musicDiscoveryReadObserver']=null;$other->exec("UPDATE user_profiles SET username='renamed-dawn' WHERE user_id=11");
        }
    };
    music_discovery_error_v1(fn()=>vp3_media_research_followup_v1($pdo,$user,7,42,$finding['reference'],$finding['result_hash'],'artist'),409,'independent native profile change during research follow-up cannot disclose a stale destination');
    $GLOBALS['musicDiscoveryReadObserver']=null;$other->exec("UPDATE user_profiles SET username='dawn-ensemble' WHERE user_id=11");
    music_discovery_check_v1(!$pdo->inTransaction()&&!$other->inTransaction(),'read-only discovery leaves no transaction or lock behind');
    music_discovery_check_v1(music_discovery_digest_v1($pdo)===$before,'native browse and race rechecks produce no catalog cache history research or playback effects');
    echo 'MUSIC_DISCOVERY_MYSQL_V1=PASS '.$portable.' portable + '.($GLOBALS['musicDiscoveryChecks']-$portable).' native checks on '.$pdo->query('SELECT VERSION()')->fetchColumn().PHP_EOL;
}finally{$GLOBALS['musicDiscoveryReadObserver']=null;}
