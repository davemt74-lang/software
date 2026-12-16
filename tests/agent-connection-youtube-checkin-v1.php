<?php
declare(strict_types=1);

require_once dirname(__DIR__).'/includes/agent-connection-youtube-checkin-v1.php';
function db(): PDO { return $GLOBALS['pdo']; }
function table_exists(string $table): bool {
    try {return db()->query("SELECT 1 FROM $table WHERE 1=0")!==false;}catch(PDOException){return false;}
}
function has_permission(string $permission,array $user): bool {return !empty($user['is_active']);}
function personal_capability_has_v242(): bool {return true;}
function agent_brain_schema_ready(): bool {return true;}
function agent_brain_normalize(string $text): string {return $text;}
function setting(string $key,$default=null){return $default;}
function url(string $path): string {return $path;}
function expect_card(bool $pass,string $label): void {
    if(!$pass)throw new RuntimeException($label);
    echo 'PASS '.$label.PHP_EOL;
}
function denied_card(callable $read,string $label): void {
    try{$read();}catch(RuntimeException $error){
        if(in_array($error->getCode(),[403,409],true)){expect_card(true,$label);return;}
        throw $error;
    }
    throw new RuntimeException($label);
}
putenv('VP3_YOUTUBE_API_KEY=fixture-youtube-server-key-1234567890');
$pdo=new PDO('sqlite::memory:',null,null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
$pdo->exec('PRAGMA foreign_keys=ON');
$pdo->exec('CREATE TABLE settings(setting_key TEXT PRIMARY KEY,setting_value TEXT)');
$pdo->exec('CREATE TABLE users(id INTEGER PRIMARY KEY,is_active INTEGER)');
$pdo->exec('INSERT INTO users VALUES(1,1),(2,1)');
$pdo->exec('CREATE TABLE agent_memory_items(user_id INTEGER,user_agent_id INTEGER,memory_hash TEXT,metadata_json TEXT,is_active INTEGER)');
$pdo->exec('CREATE TABLE agent_chat_archive(id INTEGER PRIMARY KEY,user_id INTEGER,user_agent_id INTEGER,source_message_id INTEGER,conversation_id INTEGER,role TEXT,message_text TEXT,created_at TEXT)');
$pdo->exec('CREATE TABLE chat_conversations(id INTEGER PRIMARY KEY,user_id INTEGER,user_agent_id INTEGER,title TEXT)');
$pdo->exec("INSERT INTO chat_conversations VALUES(11,1,NULL,'Main'),(12,1,NULL,'Private'),(21,2,NULL,'Other')");
$pdo->exec('CREATE TABLE chat_messages(id INTEGER PRIMARY KEY,conversation_id INTEGER,user_id INTEGER,role TEXT,message TEXT,context_json TEXT,created_at DATETIME DEFAULT CURRENT_TIMESTAMP)');
agent_connection_youtube_results_schema_v1($pdo);
agent_connection_youtube_consent_schema_v1($pdo);
vp3_youtube_playback_install_v1($pdo);
vp3_youtube_picks_install_v1($pdo);
require_once dirname(__DIR__).'/includes/music-preferences-v1.php';
vp3_music_preferences_schema_v1($pdo);
agent_connection_youtube_set_consent_v1($pdo,1,true);
agent_connection_youtube_set_consent_v1($pdo,2,true);
$pdo->exec('UPDATE agent_connection_youtube_consent_v1 SET accepted_at=accepted_at-300');
$owner=['id'=>1,'is_active'=>1];
$insert=$pdo->prepare('INSERT INTO chat_messages(id,conversation_id,user_id,role,message,context_json) VALUES(?,?,?,?,?,?)');
$context=['source'=>'agent_initiative','initiative_output'=>['type'=>'initiative_coordination','state'=>'needs_owner',
    'evidence_revisions'=>['casual:youtube'=>str_repeat('a',64)]],'initiative_followthrough_state'=>['state'=>'open']];
$insert->execute([100,11,null,'assistant','Want to watch something on YouTube?',json_encode($context)]);
$insert->execute([300,12,1,'user','Search YouTube for live gigs','{}']);
$insert->execute([301,12,null,'assistant','Search results',json_encode(['youtube_search_results_v1'=>true,'chat_user_message_id'=>300])]);
$videos=[];
foreach(['Live gig','Backstage','Concert piano','Classical music','For children'] as $i=>$title)
    $videos[]=['video_id'=>'abcdefghij'.$i,'title'=>$title,'channel_title'=>$i<2?'Gig channel':'Other channel','made_for_kids'=>$i===4];
agent_connection_youtube_results_save_v1($pdo,1,12,301,['query'=>'live gigs','videos'=>$videos,'expires_at'=>time()+3600]);
$card=fn()=>vp3_youtube_checkin_v1($pdo,$owner,0,11,100);
$save=fn($topic,$revision)=>vp3_youtube_checkin_save_v1($pdo,$owner,0,11,100,$topic,$revision);
$empty=$card();
expect_card(!$empty['recording']&&!$empty['recent']&&!$empty['resume']&&!$empty['suggestions'],'A search alone is not a play');
$save('piano',$empty['revision']);
expect_card($card()['interest']==='piano'&&!$card()['recording']&&vp3_youtube_checkin_interest_v1($pdo,2)==='','An explicit interest is private and never opts in to recording');
denied_card(fn()=>$save('stale',$empty['revision']),'Older writes do not replace newer interests');
denied_card(fn()=>vp3_youtube_checkin_v1($pdo,['id'=>2,'is_active'=>1],0,11,100),'Another owner cannot read this post');
denied_card(fn()=>vp3_youtube_checkin_v1($pdo,$owner,0,12,301),'A search result is not a check-in');
$GLOBALS['VP3_PARTICIPANT_RESOURCE_SCOPE_V1']=['participant_id'=>8];
denied_card($card,'Participant access cannot reveal the owner shelf');
unset($GLOBALS['VP3_PARTICIPANT_RESOURCE_SCOPE_V1']);
vp3_youtube_history_change_v1($pdo,1,'enable_history');
$key=vp3_youtube_capture_key_v1($pdo,1);
$play='aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa';
$second='bbbbbbbb-bbbb-4bbb-8bbb-bbbbbbbbbbbb';
expect_card(vp3_youtube_history_record_v1($pdo,1,301,'abcdefghij0',$play,$key),'Confirmed private playback in another conversation');
$recent=$card();
expect_card(array_column($recent['recent'],'title')===['Live gig']&&!$recent['resume'],'Recent plays have no invented progress');
expect_card(array_column($recent['suggestions'],'title')===['Concert piano','Backstage','Classical music']
    &&str_contains($recent['suggestions'][0]['reason'],'Live gig'),'Unseen choices use the learned topic and actual viewing source');
$pdo->exec('CREATE TABLE music_history_hidden_v1(owner_id INTEGER,entry_ref TEXT)');
$pdo->prepare('INSERT INTO music_history_hidden_v1 VALUES(1,?)')->execute([vp3_music_history_reference_v1(1,'y',$play)]);
expect_card(!$card()['recent']&&!$card()['suggestions'],'Hidden playback cannot seed recommendations');
$pdo->exec('DELETE FROM music_history_hidden_v1');
$pdo->prepare("INSERT INTO music_preferences_v1 SELECT ?,1,'youtube',?,NULL,'dislike',1,'{}',accepted_at,0,0 FROM agent_connection_youtube_consent_v1 WHERE owner_user_id=1")
    ->execute([str_repeat('c',32),hash('sha256','abcdefghij2')]);
expect_card(!in_array('Concert piano',array_column($card()['suggestions'],'title'),true),'Explicit dislikes override the learned topic');
$pdo->exec('DELETE FROM music_preferences_v1');
$save('',$recent['revision']);
expect_card($card()['interest']===''&&$card()['suggestions'][0]['title']==='Backstage','Forget removes the topic from ranking');
expect_card(vp3_youtube_position_record_v1($pdo,1,301,'abcdefghij0',$play,$key,91000,1)
    &&vp3_youtube_history_record_v1($pdo,1,301,'abcdefghij1',$second,$key),'Save position and start another video');
$both=$card();
expect_card($both['resume'][0]['resume_ms']===91000&&$both['recent'][0]['title']==='Backstage'
    &&count($both['suggestions'])===2,'Continue, recent and unseen suggestions do not duplicate');
vp3_youtube_position_record_v1($pdo,1,301,'abcdefghij0',$play,$key,0,2);
expect_card(!$card()['resume']&&count($card()['recent'])===2,'Completion clears resume');
vp3_youtube_history_change_v1($pdo,1,'pause_history');
expect_card(!$card()['recent']&&!$card()['suggestions'],'Paused capture suppresses proactive history');
vp3_youtube_history_change_v1($pdo,1,'enable_history');
vp3_youtube_picks_save_v1($pdo,1,'',false);
denied_card($card,'YouTube suggestion opt-out is honored');
vp3_youtube_picks_save_v1($pdo,1,'',true);
$pdo->exec('UPDATE agent_connection_youtube_results_v1 SET expires_at=1');
expect_card(!$card()['recent']&&!$card()['suggestions'],'Expired titles are not recycled');
$save('concerts',$card()['revision']);
$context['initiative_followthrough_state']['state']='declined';
$pdo->prepare('UPDATE chat_messages SET context_json=? WHERE id=100')->execute([json_encode($context)]);
denied_card($card,'A declined invitation cannot resurface history');
agent_connection_youtube_set_consent_v1($pdo,1,false);
expect_card(vp3_youtube_checkin_interest_v1($pdo,1)==='','Revoking the connection removes the interest');
echo "YOUTUBE_CHECKIN_V1=PASS\n";
