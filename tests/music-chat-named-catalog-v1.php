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
$pdo->exec('UPDATE artist_catalog_tracks_v181 SET is_published=0 WHERE id=73');
$withdrawn=$request('catalog-after-withdrawal');
if($withdrawn['music_chat_v1']['items']!==[])throw new RuntimeException('A withdrawn recording must be unavailable.');
echo "PASS named playback outside the newest catalog page and after withdrawal\n";
