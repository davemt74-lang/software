<?php
declare(strict_types=1);
define('STONEFELLOW_ROOT',sys_get_temp_dir().'/vp3-creative-images-'.bin2hex(random_bytes(8)));
require __DIR__.'/fixtures/initiative-scope-ready-v1.php';
require_once dirname(__DIR__).'/includes/participant-creative-images-v1.php';
require_once dirname(__DIR__).'/includes/agent-initiative-media-image-schedule-v1.php';
require_once dirname(__DIR__).'/includes/studio-participants.php';
register_shutdown_function(static function(){
    if(!is_dir(STONEFELLOW_ROOT))return;
    foreach(new RecursiveIteratorIterator(new RecursiveDirectoryIterator(STONEFELLOW_ROOT,FilesystemIterator::SKIP_DOTS),RecursiveIteratorIterator::CHILD_FIRST) as $file){
        $file->isDir()?rmdir($file->getPathname()):unlink($file->getPathname());
    }
    rmdir(STONEFELLOW_ROOT);
});
$visual=str_repeat('c',32);
$pdo->exec("CREATE TABLE studio_participants(id INTEGER PRIMARY KEY,owner_user_id INTEGER,is_active INTEGER,local_visual_consent INTEGER,local_visual_consent_revision TEXT,local_voice_consent INTEGER,local_voice_consent_revision TEXT);
    INSERT INTO studio_participants VALUES(21,1,1,1,'$visual',1,'voice'),(22,1,1,0,'',1,'voice'),(23,2,1,1,'$visual',1,'voice')");
vp3_participant_creative_install($pdo);
vp3_participant_creative_install($pdo);
$policy=vp3_initiative_policy_v1($one,17);
$photo='data:image/jpeg;base64,'.base64_encode(file_get_contents(__DIR__.'/fixtures/eyes-creative-portrait.jpg'));
$input=['allow'=>true,'participant_agrees'=>true,'style'=>'relevant','photo'=>$photo,'agent_id'=>17,'conversation_id'=>170,'visual_revision'=>$visual,'revision'=>''];
function creative_denied(callable $operation,string $label): void {
    try{$operation();}catch(InvalidArgumentException|DomainException|RuntimeException $error){scope_check(true,$label);return;}
    throw new RuntimeException('Expected rejection: '.$label);
}
$grant=static fn(array $changes=[])=>vp3_participant_creative_save($pdo,$one,21,array_replace($input,$changes));
$state=static fn()=>vp3_participant_creative_state($pdo,$one,21);
$withdraw=static fn()=>vp3_participant_creative_save($pdo,$one,21,['allow'=>false,'revision'=>$state()['revision']]);
scope_check(!$state()['enabled']&&!$state()['photo_hash'],'recognition and voice consent alone leave creative use off');
creative_denied(fn()=>$grant(['participant_agrees'=>false]),'sharing the selected portrait requires affirmative permission');
creative_denied(fn()=>$grant(['photo'=>'data:image/jpeg;base64,not-a-photo']),'a reference must be a complete 160-pixel JPEG');
creative_denied(fn()=>$grant(['visual_revision'=>'stale']),'a stale recognition enrollment cannot authorize the picture');
creative_denied(fn()=>$grant(['conversation_id'=>190]),'a portrait cannot target another owner’s Chat');
creative_denied(fn()=>vp3_participant_creative_save($pdo,$two,21,$input),'a different owner cannot authorize this participant');
creative_denied(fn()=>vp3_participant_creative_save($pdo,$one,22,$input),'voice-only enrollment cannot authorize a portrait');
$permission=$grant();
scope_check($permission['enabled']&&$permission['style']==='relevant'&&$permission['conversation_id']===170
    &&!str_contains(json_encode($permission),'base64'),'the grant pins one selected photo and returns metadata only');
creative_denied(fn()=>$grant(),'an out-of-date tab cannot replace permission');
$now=new DateTimeImmutable('now',new DateTimeZone('UTC'));
$tick=static fn()=>vp3_initiative_schedule_media_images_v1($pdo,$one,$policy,$now);
$pdo->exec("INSERT INTO chat_messages(conversation_id,user_id,role,message,created_at) VALUES(170,1,'user','An old film project','2000-01-01 00:00:00')");
scope_check(vp3_participant_creative_schedule($pdo,$one,$policy,$now)==='no_opportunity','Relevant waits for current activity and ignores old Chat topics');
// The scheduler takes a snapshot. SQLite's default clock can move into the
// next second between that snapshot and these inserts on a busy runner.
$at=$now->format('Y-m-d H:i:s');
$pdo->prepare("INSERT INTO chat_messages(conversation_id,user_id,role,message,created_at) VALUES
    (171,1,'user','Pizza in another conversation',?),(170,1,'user','Plan a film shoot with PRIVATE-NOTE-4192',?)")
    ->execute([$at,$at]);
$mid=(int)$pdo->lastInsertId();
scope_check(vp3_participant_creative_inspiration($pdo,$one,$policy,now:$now->modify('-1 second'))===null,
    'a tick before the message cannot use a future idea');
scope_check((vp3_participant_creative_inspiration($pdo,$one,$policy,now:$now)['ref']??null)===(string)$mid,
    'the scheduled second includes the exact authorized Chat message');
$jobs=static fn()=>$pdo->query('SELECT * FROM agent_image_generations_v1 ORDER BY run_id DESC')->fetchAll();
$counters=static fn()=>[(int)$pdo->query('SELECT COUNT(*) FROM user_media_assets')->fetchColumn(),
    (int)$pdo->query("SELECT COUNT(*) FROM chat_messages WHERE role='assistant' AND context_json LIKE '%canvas_media%'")->fetchColumn()];
$question=['source'=>'agent_initiative','initiative_output'=>['type'=>'initiative_coordination','state'=>'needs_owner',
    'question'=>'Which location?','situation_id'=>hash('sha256','shoot location')],'initiative_work'=>['followthrough'=>['state'=>'open']]];
$pdo->prepare("INSERT INTO chat_messages(conversation_id,user_id,role,message,context_json,created_at) VALUES(170,NULL,'assistant','Which location?',?,?)")
    ->execute([json_encode($question,JSON_THROW_ON_ERROR),$at]);
scope_check(vp3_participant_creative_schedule($pdo,$one,$policy,$now)==='no_opportunity'&&$counters()===[0,0],
    'an unanswered specialist question pauses a new portrait before any image is queued or purchased');
$pdo->prepare("INSERT INTO chat_messages(conversation_id,user_id,role,message,created_at) VALUES(170,1,'user','Confirmed',?)")
    ->execute([$at]);
scope_check($tick()==='queued'&&count($jobs())===1,'a scheduled tick queues a portrait in the permitted Chat');
$row=$jobs()[0];$config=json_decode($row['config_json'],true,32,JSON_THROW_ON_ERROR);
scope_check($row['user_message_id']===null&&$config['creative']['inspiration']['family']==='chat'
    &&!str_contains($row['config_json'],'PRIVATE-NOTE')&&!str_contains($row['config_json'],'base64')
    &&!str_contains($row['config_json'],'Pizza'),'only the theme and opaque references are stored on the queued job');
scope_check(vp3_participant_creative_schedule($pdo,$one,$policy,$now)==='no_opportunity'&&count($jobs())===1,'a second tick cannot spend twice inside the rolling 24-hour limit');
$providerCalls=0;
$transport=static function(string $url,array $body)use(&$providerCalls,$photo):array{
    ++$providerCalls;
    scope_check(str_ends_with($url,'/images/edits')&&$body['images']===[['image_url'=>$photo]]&&$body['n']===1
        &&str_contains($body['prompt'],'film set')&&!str_contains($body['prompt'],'PRIVATE-NOTE'),'the image provider receives the approved pixels and a bounded visual theme');
    return image_fixture_response_v1();
};
$run=vp3_image_execute_v1($pdo,$one,scope_claim($one,(int)$row['run_id']),$transport);
if(empty($run['ok']))throw new RuntimeException('Creative image worker failed: '.json_encode($run));
scope_check($providerCalls===1&&$counters()===[1,1],'one real image worker transaction stores one private image and posts one Chat card');
$msg=$pdo->query("SELECT * FROM chat_messages WHERE role='assistant' AND context_json LIKE '%canvas_media%'")->fetch();
$asset=(int)$pdo->query('SELECT id FROM user_media_assets WHERE user_id=1')->fetchColumn();
require_once dirname(__DIR__).'/includes/production-cut-inputs-v5.php';
$portraitPlan=['clips'=>[['input'=>'asset:'.$asset]]];
vp3_cut_check_artwork_v5($pdo,1,$portraitPlan);
scope_check($counters()===[1,1],'a private portrait can be reviewed without generating another asset');
scope_check((int)$msg['conversation_id']===170&&json_decode($msg['context_json'],true)['canvas_media']['asset_ids']===[$asset]
    &&str_contains($msg['message'],'our Chat'),'the finished image is linked in the chosen conversation and credits its inspiration');
require_once dirname(__DIR__).'/includes/cognitive-runtime-v500.php';
require_once dirname(__DIR__).'/includes/agent-connection-gmail-inbox-chat-delivery-v1.php';
require_once dirname(__DIR__).'/includes/agent-chat-runtime-v2160.php';
$history=vp3_agent_chat_history_content_v2160($pdo,$one,17,170,[$msg]);
scope_check(json_decode($history[0]['context_json'],true)['canvas_media']['asset_ids']===[$asset],
    'the normal Chat history and live update reader returns the linked image');
$pdo->exec('DELETE FROM vp3_participant_creative_photos_v1');$grant();
scope_check(vp3_participant_creative_schedule($pdo,$one,$policy,$now)==='no_opportunity','recreating a grant cannot reset the account-wide daily limit');
$attempt=static function()use($pdo,$tick,$jobs,$one){
    $pdo->exec("UPDATE vp3_participant_creative_photos_v1 SET last_queued_at=0;
        UPDATE agent_image_generations_v1 SET created_at='2000-01-01 00:00:00'");
    if($tick()!=='queued')throw new RuntimeException('New day did not queue a portrait');
    return scope_claim($one,(int)$jobs()[0]['run_id']);
};
$claim=$attempt();$withdraw();
$held=false;
try{vp3_cut_check_artwork_v5($pdo,1,$portraitPlan);}catch(RuntimeException $e){$held=$e->getCode()===409;}
vp3_cut_check_artwork_v5($pdo,1,['clips'=>[['input'=>'asset:99999']],'inputs'=>['asset:'.$asset=>[]]]);
scope_check($held&&$counters()===[1,1]&&$providerCalls===1,'a withdrawn portrait blocks the old cut without blocking a separate replacement or calling the provider');
$unexpected=static fn()=>throw new LogicException('Revoked reference reached provider');
$stopped=vp3_image_execute_v1($pdo,$one,$claim,$unexpected);
scope_check(empty($stopped['ok'])&&$counters()===[1,1]&&$pdo->query('SELECT photo IS NULL FROM vp3_participant_creative_photos_v1')->fetchColumn()==1,
    'withdrawal before dispatch erases the stored pixels and stops posting');
$grant(['revision'=>$state()['revision']]);
$claim=$attempt();
$stopped=vp3_image_execute_v1($pdo,$one,$claim,static function()use($withdraw){$withdraw();return image_fixture_response_v1();});
scope_check(empty($stopped['ok'])&&$counters()===[1,1],'withdrawal during a provider call suppresses the returned asset and Chat message');
$grant(['revision'=>$state()['revision']]);$claim=$attempt();
$pdo->prepare('UPDATE chat_messages SET message=? WHERE id=?')->execute(['A changed idea',$mid]);
$stopped=vp3_image_execute_v1($pdo,$one,$claim,$unexpected);
scope_check(empty($stopped['ok'])&&$counters()===[1,1],'changing the selected idea invalidates its queued portrait');
$grant(['revision'=>$state()['revision'],'style'=>'funny']);$claim=$attempt();
scope_command($one,17,170,'off');
$stopped=vp3_image_execute_v1($pdo,$one,$claim,$unexpected);
scope_check(empty($stopped['ok'])&&$counters()===[1,1],'turning off Initiative stops an approved portrait before dispatch');
studio_participants_set_local_consent($pdo,$one,21,'voice',false);
scope_check($state()['enabled'],'voice permission changes leave a separately approved creative photo usable');
studio_participants_set_local_consent($pdo,$one,21,'visual',false);
scope_check(!$state()['enabled']&&$pdo->query('SELECT photo IS NULL FROM vp3_participant_creative_photos_v1')->fetchColumn()==1,
    'visual withdrawal atomically erases the creative reference');
foreach(['funny','serious','relevant','surprise'] as $style){
    $plan=vp3_participant_creative_plan($style,'a film set',0);
    scope_check($plan['count']===1&&$plan['quality']==='low'&&str_contains($plan['prompt'],'a film set'),$style.' produces one bounded image plan');
}
echo "Participant creative image checks passed.\n";
