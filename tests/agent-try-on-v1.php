<?php
declare(strict_types=1);
define('STONEFELLOW_ROOT',sys_get_temp_dir().'/vp3-try-on-'.bin2hex(random_bytes(6)));
require __DIR__.'/fixtures/image-generation-v1.php';
require_once dirname(__DIR__).'/includes/participant-chat-v1.php';
require_once dirname(__DIR__).'/includes/agent-try-on-v1.php';
function vp3_agent_runtime_plan_v420(PDO $db,array $user,int $aid,string $surface):array{
    return ['route'=>'vp3_cloud','cloud'=>['ready'=>true],'blocked'=>false];
}
function expectTry(bool $ok,string $label):void{if(!$ok)throw new LogicException($label);echo "PASS $label\n";}
function denyTry(callable $f,string $label):void{try{$f();}catch(DomainException|InvalidArgumentException $e){expectTry(true,$label);return;}throw new LogicException($label);}
$user=['id'=>1,'is_active'=>1];$principal=['kind'=>'user_agent','owner_user_id'=>1,'agent_id'=>7];$ctx=['conversation_id'=>11];
$pdo->exec("ALTER TABLE chat_conversations ADD COLUMN updated_at DATETIME; CREATE TABLE studio_participants(id BIGINT UNSIGNED PRIMARY KEY,owner_user_id INT,is_active INT,local_visual_consent INT,local_visual_consent_revision VARCHAR(32),display_name VARCHAR(80));INSERT INTO studio_participants VALUES(3,1,1,1,'abc','David')");
vp3_participant_creative_install($pdo);
$jpeg=file_get_contents(__DIR__.'/fixtures/eyes-creative-portrait.jpg');
$pdo->prepare("INSERT INTO vp3_participant_creative_photos_v1(owner_user_id,participant_id,agent_id,conversation_id,revision,visual_revision,style,photo,photo_hash) VALUES(1,3,7,11,'saved','abc','serious',?,?)")->execute([$jpeg,hash('sha256',$jpeg)]);
$portrait=['kind'=>'portrait','id'=>3,'revision'=>'saved'];
$call=static fn($a,$fields=[])=>vp3_try_on_action($pdo,$user,$principal,$ctx,['action'=>$a]+$fields);
expectTry(count($call('try_on_portraits')['portraits'])===1&&vp3_try_on_portraits($pdo,1,8,12)===[],'only approved portraits in this Agent and Chat are listed');
expectTry($call('try_on_portrait',['portrait'=>$portrait])['image']==='data:image/jpeg;base64,'.base64_encode($jpeg),'review thumbnail matches the approved bytes');
$photos=image_fixture_response_v1('1024x1024',2)['data'];$choices=[];
foreach($photos as $i=>$photo){
    $file=media_studio_ensure_user_root(1).'/reference-'.$i.'.png';$bytes=base64_decode($photo['b64_json']);file_put_contents($file,$bytes);
    $pdo->prepare("INSERT INTO user_media_assets(user_id,media_type,title,mime_type,file_path,file_size,duration_seconds,source,metadata_json,created_at,updated_at) VALUES(1,'photo','Reference','image/png',?,?,0,'upload','{}',UTC_TIMESTAMP(),UTC_TIMESTAMP())")->execute(['private/user-media/1/'.basename($file),strlen($bytes)]);
    $id=(int)$pdo->lastInsertId();$choices[]=['kind'=>'media','id'=>$id,'revision'=>vp3_image_reference_source_v1($pdo,$user,$id)['revision']];
}
$input=['confirmed'=>true,'request'=>bin2hex(random_bytes(16)),'portrait'=>$portrait,'product'=>$choices[0],'details'=>'Amber lenses, green frame'];
$run=static fn($args)=>$call('try_on_generate',$args)['generation'];
denyTry(fn()=>$run(array_replace($input,['confirmed'=>false])),'no queue before review');
denyTry(fn()=>$run(array_replace($input,['product'=>$portrait])),'a participant grant cannot become the product');
denyTry(fn()=>$run(array_replace($input,['portrait'=>$choices[0]])),'identical inputs rejected');
$job=$run($input);
expectTry($run($input)['id']===$job['id'],'repeated generate uses one job');
$count=0;$transport=static function($url,$body,$key)use(&$count,$jpeg,$photos){
    ++$count;expectTry(str_ends_with($url,'/images/edits')&&count($body['images'])===2,'two images reach provider edit transport');
    expectTry($body['images'][0]['image_url']==='data:image/jpeg;base64,'.base64_encode($jpeg)
        &&$body['images'][1]['image_url']==='data:image/png;base64,'.$photos[0]['b64_json'],'portrait first and exact reviewed product second');
    expectTry(str_contains($body['prompt'],'Amber lenses, green frame'),'reviewed variant reaches provider');
    return image_fixture_response_v1();
};
$tick=static fn($job,$fn)=>vp3_image_tick_v1($pdo,$user,vp3_image_row_v1($pdo,$user,$job['id']),$fn);
$out=$tick($job,$transport);expectTry($out['status']==='completed'&&$out['asset']['available'],'generated image saved');
$tick($job,$transport);$cards=$pdo->query("SELECT context_json FROM chat_messages WHERE role='assistant' AND conversation_id=11")->fetchAll(PDO::FETCH_COLUMN);
expectTry(count($cards)===1&&json_decode($cards[0],true)['canvas_media']['asset_ids']===[$out['asset']['id']]&&$count===1,'one private Chat image on replay');
$input['request']=bin2hex(random_bytes(16));$job=$run($input);$pdo->exec('UPDATE studio_participants SET local_visual_consent=0');
expectTry($tick($job,$transport)['status']==='failed'&&$count===1,'revocation before dispatch blocks the provider');
$pdo->exec('UPDATE studio_participants SET local_visual_consent=1');$input['request']=bin2hex(random_bytes(16));$job=$run($input);
$out=$tick($job,static function($url,$body,$key)use($pdo,$transport){$answer=$transport($url,$body,$key);$pdo->exec('UPDATE studio_participants SET local_visual_consent=0');return $answer;});
expectTry($out['status']==='failed'&&count($out['assets'])===0,'revocation during generation suppresses publication');
$input['portrait']=$choices[1];$input['request']=bin2hex(random_bytes(16));$job=$run($input);
$out=$tick($job,static fn()=>image_fixture_response_v1());expectTry($out['status']==='completed','uploaded portrait works independently of participant grants');
