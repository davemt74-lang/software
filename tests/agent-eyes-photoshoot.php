<?php
declare(strict_types=1);
require_once dirname(__DIR__).'/includes/agent-eyes-photoshoot.php';

$dsn=getenv('VP3_PHOTOSHOOT_TEST_DSN');
$db=$dsn?new PDO($dsn,(string)getenv('VP3_MYSQL_TEST_USER'),(string)getenv('VP3_MYSQL_TEST_PASSWORD')):new PDO('sqlite::memory:');
$db->setAttribute(PDO::ATTR_ERRMODE,PDO::ERRMODE_EXCEPTION);
$autoId='INTEGER PRIMARY KEY';
if($dsn){
    $schema='vp3_photo_test_'.bin2hex(random_bytes(8));
    $db->exec("CREATE DATABASE $schema");$db->exec("USE $schema");
    register_shutdown_function(static fn()=>$db->exec("DROP DATABASE $schema"));
    $autoId='INTEGER PRIMARY KEY AUTO_INCREMENT';
}

$db->exec("CREATE TABLE chat_conversations(id INTEGER,user_id INTEGER,updated_at TEXT);
INSERT INTO chat_conversations VALUES(3,1,'');
CREATE TABLE chat_messages(id $autoId, conversation_id INTEGER,user_id INTEGER,role TEXT,message TEXT,context_json TEXT,created_at TEXT);
CREATE TABLE studio_participants(id BIGINT UNSIGNED PRIMARY KEY,owner_user_id INTEGER,is_active INTEGER,local_visual_consent INTEGER,local_visual_consent_revision TEXT,display_name VARCHAR(120))");
vp3_shoot_install($db);vp3_shoot_install($db);
$key=[1,2,3,'00000000-0000-4000-8000-000000000001'];
$ticket=fn()=>sprintf('10000000-0000-4000-8000-%012d',random_int(1,9999999));
$rev=0;$id=$ticket();$plan='capture';$analysis='say';$calls=[];$hook=null;$allow=true;$checks=0;
function check(bool $value,string $label):void{global $checks;if(!$value)throw new LogicException($label);++$checks;echo "PASS $label\n";}
function rejects(callable $f,string $label):void{try{$f();}catch(RuntimeException $e){check(true,$label);return;}throw new LogicException($label);}
$run=static function($action,$extra=[])use($db,&$key,&$rev,&$id,&$plan,&$analysis,&$calls,&$hook,&$allow){
    return vp3_shoot_action($db,$key,$extra+['action'=>$action,'revision'=>$rev,'ticket'=>$id],
        static function($r,$in,$planning,$guard)use(&$plan,&$analysis,&$calls,&$hook){
            $guard();$calls[]=$planning?'plan':'analyze';if($hook)$hook();
            $decision=$planning?$plan:$analysis;
            return vp3_shoot_decision(json_encode(['action'=>$decision,'message'=>'Lighting looks even.']),$planning);
        },static function($auto)use(&$allow){if(!$allow&&$auto)throw new RuntimeException('Initiative disabled',403);});
};
$settings=static function($mode,$subject='')use(&$rev,$run){$r=$run('settings',['mode'=>$mode,'subject'=>$subject,'minutes'=>15,'preference'=>'Mention lighting']);$rev=$r['revision'];};
$next=static function()use(&$id,$ticket,$db){$id=$ticket();$db->exec('UPDATE vp3_eyes_photoshoot SET next_at=0');};
check($run('state')['mode']==='off','first use is manual only');
check($run('plan')['action']==='skip'&&!$calls,'disabled mode uses no model');
$settings('ask');check($run('plan')['action']==='invitation','model capture choice becomes an invitation under Ask first');
check($calls===['plan'],'planning sends no photo to analysis');
rejects(fn()=>$run('analyze'),'cannot analyze before invite is accepted');
check($run('publish')['action']==='offered','invitation committed to private Chat');
rejects(fn()=>$run('publish'),'no duplicate invitation on replay');
check($run('approve')['action']==='ready','explicit yes admits one shot');
check($run('analyze')['action']==='reply','independent vision decision');
check($run('publish')['action']==='posted','the approved result reaches Chat');
rejects(fn()=>$run('analyze'),'one-shot ticket cannot analyze twice');
check((int)$db->query('SELECT count(*) FROM chat_messages')->fetchColumn()===2,'one question and one result persisted');
$id=$ticket();check($run('plan')['action']==='skip','second tab is subject to cooldown');
$settings('occasional','visit:test-person');$next();$analysis='quiet';
check($run('plan')['action']==='ready','occasional grant admits model-chosen capture');
check($run('analyze')['action']==='quiet','useful capture can result in silence');
rejects(fn()=>$run('publish'),'silence produces no Chat message');
$next();$plan='skip';$n=count($calls);check($run('plan')['action']==='quiet'&&count($calls)===$n+1,'skip completes without image analysis');
$next();$plan='ask';check($run('plan')['action']==='invitation','model can still ask in occasional mode');
$run('cancel');rejects(fn()=>$run('publish'),'cancelled invitation cannot publish');
$next();$allow=false;rejects(fn()=>$run('plan'),'revoked Initiative blocks automatic decisions');$allow=true;
$settings('off');$next();$analysis='say';check($run('manual')['action']==='ready','manual works with proactive photos off');
rejects(fn()=>$run('manual'),'duplicate browser submit cannot replace an active session');
$hook=fn()=>$run('cancel');rejects(fn()=>$run('analyze'),'cancel during provider inference blocks results');$hook=null;
$next();$run('manual');$run('analyze');$settings('off');rejects(fn()=>$run('publish'),'revocation after inference invalidates staged output');
$next();$run('manual');$old=$key;$key[2]=4;rejects(fn()=>$run('analyze'),'ticket cannot cross conversations');$key=$old;
$db->exec('UPDATE vp3_eyes_photoshoot SET expires=0');rejects(fn()=>$run('analyze'),'expired capture cannot send pixels');
$next();$plan='capture';$visual=str_repeat('a',32);$db->exec("INSERT INTO studio_participants VALUES(8,1,1,1,'$visual','David')");
$settings('occasional','profile:8:'.$visual);$run('plan');$db->exec('UPDATE studio_participants SET local_visual_consent=0');
rejects(fn()=>$run('analyze'),'revoked profile matching invalidates the durable person grant');
rejects(fn()=>vp3_shoot_decision('I might take a picture',true),'malformed reasoning fails closed');
rejects(fn()=>vp3_shoot_decision('{"action":"capture","message":""}',false),'stage-specific action validation');
rejects(fn()=>vp3_shoot_image('https://example.invalid/photo'),'only bounded inline JPEG input accepted');
echo "$checks camera state and permission checks passed\n";

/* Exercise the photographer's actual model packet, with controlled source and provider boundaries. */
function vp3_initiative_policy_v1($user,$agent){return ['enabled'=>true,'conversation_id'=>3];}
function vp3_initiative_access_v1($db,$user,$binding){return $user;}
function vp3_visual_chat_waiting_for_owner_v1(...$args){return false;}
function vp3_visual_finding($db,$user,$policy,$now,$refs=null){
    global $sourceRevision;
    return ['idea'=>['origin'=>'tasks','subject'=>'Lighting rehearsal','ref'=>'idea','revision'=>$sourceRevision]];
}
function ai_v100_with_service_context($context,$call){global $meter;$meter=$context;return $call();}
function ai_generate_chat_response($query,$history,$context,$user,$usage,$control,$images){
    global $packet,$sentImages,$service;
    $packet=json_decode($query,true,16,JSON_THROW_ON_ERROR);$sentImages=$images;$service=$usage;
    ($control['before_camera_dispatch'])();
    if(!empty($control['guided']))return ['ok'=>true,'answer'=>json_encode(['next'=>'finish','best_shot'=>count($images),'message'=>'Use shot '.count($images).' for the requested goal.'])];
    return ['ok'=>true,'answer'=>json_encode(['action'=>$images?'say':'ask','message'=>'Ready for the lighting check?'])];
}
$sourceRevision='source-a';$key=$old;$settings('ask');$next();$user=['id'=>1];
$access=static function($auto,$r=null)use($db,$user,$key){if($r)vp3_shoot_sources_current($db,$user,$key,$r);};
$model=static fn($r,$input,$planning,$guard)=>vp3_shoot_model($db,$user,$key,$r,$input,$planning,$guard);
$dispatch=static function($action,$args=[])use($model,$access,$db,$key,&$rev,&$id){
    return vp3_shoot_action($db,$key,$args+['action'=>$action,'revision'=>$rev,'ticket'=>$id],$model,$access);
};
check($dispatch('plan')['action']==='invitation'&&$sentImages===[],'actual pre-capture packet is image free');
check($packet['top_of_mind_and_specialists'][0]['finding']==='Lighting rehearsal'&&$meter['service']==='initiative'&&$meter['background'],'scoped findings and Initiative usage reach model');
$sourceRevision='source-b';rejects(fn()=>$dispatch('publish'),'changed source suppresses staged invitation');
$dispatch('cancel');$next();$dispatch('manual');
$jpeg='data:image/jpeg;base64,'.base64_encode(file_get_contents(__DIR__.'/fixtures/eyes-creative-portrait.jpg'));
check($dispatch('analyze',['image'=>$jpeg,'reference'=>$jpeg,'question'=>'Which lighting works?'])['action']==='reply','real JPEG and comparison reach analysis');
check($sentImages===[$jpeg,$jpeg]&&$packet['has_comparison']&&$packet['user_request']==='Which lighting works?'&&$meter['service']==='conversation'&&!$meter['background'],'foreground model gets ordered photos and original question');
$dispatch('publish');check(!str_contains(json_encode($db->query('SELECT * FROM vp3_eyes_photoshoot')->fetchAll()),'data:image'),'no pixels retained in service records');
$next();$dispatch('manual');
rejects(fn()=>$dispatch('analyze',['image'=>$jpeg,'reference'=>$jpeg,'baseline_subject'=>'profile:8:'.$visual]),'stored reference cannot be sent after profile consent is revoked');
$next();$dispatch('cancel');rejects(fn()=>$dispatch('manual'),'cancel arriving before start prevents a late shot');
$db->exec("UPDATE studio_participants SET local_visual_consent=1 WHERE id=8");
$subject='profile:8:'.$visual;
$select=['subject'=>$subject,'expected_look'=>'','image'=>$jpeg];
$saved=$dispatch('remember_account',$select)['looks'][0];
check(vp3_shoot_account_reference($db,[2,2,3,$key[3]],$subject)===null&&vp3_shoot_account_reference($db,[1,2,11,$key[3]],$subject)===null
    &&vp3_shoot_account_reference($db,[1,1,3,$key[3]],$subject)===null,'live account photo is isolated by owner, Agent and private Chat');
check(vp3_shoot_account_reference($db,$key,'profile:9:'.$visual)===null,'a different participant cannot be used as the comparison');
check($saved['saved']&&$saved['name']==='David'&&!isset($saved['photo']),'explicit account save returns metadata only');
$firstDevice=$key;$key[3]=$ticket();
$peer=static function($action,$args=[])use($db,&$key,$model,$access,&$id){
    return vp3_shoot_action($db,$key,$args+['action'=>$action,'revision'=>0,'ticket'=>$id],
        static fn($r,$in,$planning,$guard)=>vp3_shoot_model($db,['id'=>1],$key,$r,$in,$planning,$guard),$access);
};
check($peer('state')['mode']==='off'&&$peer('state')['looks'][0]['revision']===$saved['revision'],'second device sees account look and keeps its own camera permissions');
$id=$ticket();$peer('manual');$peer('analyze',['image'=>$jpeg,'account_subject'=>$subject]);
check($sentImages===[$jpeg,$jpeg]&&$packet['has_comparison'],'second device uses selected account reference without downloading it');
$temporaryKey=$key;$key=$firstDevice;
$dispatch('forget_account',['subject'=>$subject,'expected_look'=>$saved['revision']]);
rejects(fn()=>$dispatch('remember_account',$select),'stale save cannot resurrect a forgotten account look');
$key=$temporaryKey;rejects(fn()=>$peer('publish'),'forgetting on the first device blocks pending publication on the second');
check(!$peer('state')['looks'][0]['saved'],'forget applies across devices');
$id=$ticket();$peer('cancel');$key[2]=99;check(!$peer('state')['looks'],'other private Chat has no access to account look metadata');
$key=$firstDevice;
$next();$dispatch('manual');
$shoot=['guided'=>'coach','question'=>'Pick a profile photo','subject'=>$subject,'shots'=>[$jpeg]];
$coach=$dispatch('analyze',$shoot);
check($coach['action']==='guide'&&$coach['next']==='finish'&&$coach['best_shot']===1,'sidebar receives photo-grounded coaching');
rejects(fn()=>$dispatch('publish'),'coaching alone does not post to Chat');
check($packet['guided_shoot']['shot_numbers']===[1]&&!$packet['has_comparison'],'guided shots are numbered without any account baseline');
$next();$dispatch('manual');
$compare=array_replace($shoot,['guided'=>'compare','shots'=>[$jpeg,$jpeg,$jpeg]]);
check($dispatch('analyze',$compare)['best_shot']===3&&count($sentImages)===3,'three ordered shots compared in one inference');
rejects(fn()=>vp3_shoot_guided_images(array_replace($shoot,['shots'=>array_fill(0,4,$jpeg)])),'reject a fourth shot');
rejects(fn()=>vp3_shoot_guided_images(array_replace($shoot,['shots'=>['bad']])),'reject malformed guided pixels');
rejects(fn()=>vp3_shoot_guided_images(array_replace($shoot,['guided'=>'compare'])),'comparison requires two shots');
rejects(fn()=>vp3_shoot_guided_decision('{"next":"finish","best_shot":3,"message":"Great"}',2,'finish'),'recommended shot must exist');
$next();$dispatch('manual');$dispatch('analyze',array_replace($shoot,['guided'=>'finish']));
$result=$dispatch('publish');
check($result['action']==='posted'&&$result['message_id']>0,'finish delivers one addressable private result');
rejects(fn()=>$dispatch('publish'),'finish cannot post the result twice');
$vote=['message_id'=>$result['message_id'],'vote'=>'less'];
$dispatch('feedback',$vote);$dispatch('feedback',array_replace($vote,['vote'=>'useful']));
$dispatch('feedback',['message_id'=>$result['message_id'],'note'=>'Focus on lighting']);
$next();$dispatch('plan');
check($packet['photographer_feedback']===[['observation'=>'Use shot 1 for the requested goal.','rating'=>'useful','stated_preference'=>'Focus on lighting']],'updated vote and explicit preference reach later Top of Mind camera planning');
check(vp3_shoot_learned_feedback($db,[1,2,99,$key[3]])===[],'another private Chat has no photographer feedback');
rejects(fn()=>$dispatch('feedback',array_replace($vote,['message_id'=>1])),'invitations cannot be rated as observations');
$dispatch('cancel');$plan='offer_shoot';$next();
check($run('plan')['action']==='guided_invite','model can offer a guided shoot');
$run('publish');rejects(fn()=>$run('analyze',$shoot),'guided invitation awaits acceptance');
$run('approve');check($dispatch('analyze',$shoot)['action']==='guide'&&!$meter['background'],'accepted guided invitation becomes a foreground shoot');
echo "$checks total software checks passed on ".$db->getAttribute(PDO::ATTR_DRIVER_NAME)."\n";
