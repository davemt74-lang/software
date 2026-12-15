<?php
declare(strict_types=1);
require_once __DIR__.'/fixtures/music-chat-library-v1.php';
require_once __DIR__.'/fixtures/music-discovery-v1.php';
require_once dirname(__DIR__).'/includes/music-chat-v1.php';
function valid_visibility(string $value): bool { return in_array($value,['public','members'],true); }

$pdo=new PDO('sqlite::memory:');
music_chat_fixture_bootstrap_v1($pdo);
music_chat_fixture_schema_v1($pdo);
music_chat_fixture_seed_v1($pdo);
$pdo->exec('CREATE TABLE user_data_policies(id INTEGER PRIMARY KEY,owner_user_id INTEGER,resource_type TEXT,resource_id TEXT,audience_scope TEXT,owner_agents_allowed INTEGER,profile_agent_allowed INTEGER,stonefellow_shared INTEGER)');
$pdo->exec('CREATE TABLE user_agent_data_rules(agent_id INTEGER,resource_type TEXT,resource_id TEXT,access_mode TEXT)');
music_discovery_fixture_v1($pdo);
$pdo->exec("INSERT INTO artist_catalog_tracks_v181(id,workspace_id,title,audio_path,is_published,visibility,updated_at)
    VALUES(73,14,'Earth Girl','native.wav',1,'public','2000-01-01 00:00:00')");
$user=current_user();
if(in_array(73,array_column(artist_workspace_v181_public_records('tracks',$user),'id')))throw new RuntimeException('Fixture must exceed discovery window.');
[$user,$principal]=vp3_media_playback_user_v1($pdo,$user,7,42);
$request=static fn(string $key):array=>vp3_music_chat_execute_v1($pdo,$user,$principal,42,102,'play earth girl',['music_request_id'=>$key]);
$found=vp3_music_chat_bind_reply_v1($pdo,$user,$principal,42,music_chat_fixture_message_v1($pdo,42,'assistant'),$request('catalog-before-withdrawal'));
if(array_column($found['music_chat_v1']['items'],'source_id')!==['1000000073'] || empty($found['music_chat_v1']['autoplay'])){
    throw new RuntimeException('The verified older recording must be playable by its canonical ID.');
}
require_once dirname(__DIR__).'/includes/agent-discovery-workflows-v1.php';
$variant=static function(string $name,string $key)use($pdo,$user,$principal):array{
    $probe=new VP3WorkflowProbeV1($name,true);
    $result=vp3_music_chat_execute_v1($pdo,$user,$principal,42,102,'play earthgirl',['music_request_id'=>$key],null,null,$probe);
    $result=vp3_music_chat_bind_reply_v1($pdo,$user,$principal,42,music_chat_fixture_message_v1($pdo,42,'assistant'),$result);
    return [$result['music_chat_v1'],$probe->jsonSerialize()];
};
[$usual,$facts]=$variant('normal','catalog-variant-before-approval');
if($usual['items']||$facts['facts']!==[0,1,0,1])throw new RuntimeException('Replay must only observe a title variant.');
[$compact]=$variant('compact','catalog-variant-approved');
if(array_column($compact['items'],'source_id')!==['1000000073']||empty($compact['autoplay']))throw new RuntimeException('An approved lookup must retain player access and canonical identity.');
$pdo->exec("INSERT INTO artist_catalog_tracks_v181(id,workspace_id,title,audio_path,is_published,visibility,updated_at)
    VALUES(74,14,'Earth Girl','native.wav',1,'public','2000-01-01 00:00:00')");
[$duplicate]=$variant('compact','catalog-variant-two-matches');
if($duplicate['items'])throw new RuntimeException('Multiple candidates may not auto-play.');
$pdo->exec('DELETE FROM artist_catalog_tracks_v181 WHERE id=74');
echo "PASS exact-first workflow, approved title fallback, ambiguity and catalog identity\n";
$pdo->exec('UPDATE artist_catalog_tracks_v181 SET is_published=0 WHERE id=73');
$withdrawn=$request('catalog-after-withdrawal');
[$gone]=$variant("compact","catalog-variant-withdrawn");if($gone["items"])throw new RuntimeException("A withdrawn variant returned.");
if($withdrawn['music_chat_v1']['items']!==[])throw new RuntimeException('A withdrawn recording must be unavailable.');
echo "PASS named playback outside the newest catalog page and after withdrawal\n";
