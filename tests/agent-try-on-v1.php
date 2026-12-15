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
require_once dirname(__DIR__).'/includes/agent-image-concept-actions.php';
require_once dirname(__DIR__).'/includes/participant-updates-v1.php';
vp3_participant_updates_schema_v1($pdo);
$pdo->exec("INSERT INTO agent_participant_settings_v1(owner_user_id,self_participant_id) VALUES(1,3)");
$refs=vp3_image_concept_portrait_refs($pdo,$user,7,11,'Feature the main user at a concert');
expectTry(count($refs)===2&&$refs[0]['id']===3&&$refs[1]['id']===$choices[0]['id'],'a main-user portrait includes the matching recent try-on item');
expectTry(vp3_image_concept_portrait_refs($pdo,$user,7,11,'Illustrate the song “Feature the main user”')===[],'a quoted title does not attach the owner portrait');
$pixels=vp3_image_concept_reference_images($pdo,$user,['agent_id'=>7,'conversation_id'=>11],['references'=>$refs],false,true);
expectTry($pixels[0]==='data:image/jpeg;base64,'.base64_encode($jpeg)&&$pixels[1]==='data:image/png;base64,'.$photos[0]['b64_json'],'the image worker resolves the exact two references');
$pdo->exec('UPDATE agent_participant_settings_v1 SET self_participant_id=0');
denyTry(fn()=>vp3_image_concept_reference_images($pdo,$user,['agent_id'=>7,'conversation_id'=>11],['references'=>$refs],false,true),'changing the main user withdraws both references');
$input['request']=bin2hex(random_bytes(16));$job=$run($input);$pdo->exec('UPDATE studio_participants SET local_visual_consent=0');
expectTry($tick($job,$transport)['status']==='failed'&&$count===1,'revocation before dispatch blocks the provider');
$pdo->exec('UPDATE studio_participants SET local_visual_consent=1');$input['request']=bin2hex(random_bytes(16));$job=$run($input);
$out=$tick($job,static function($url,$body,$key)use($pdo,$transport){$answer=$transport($url,$body,$key);$pdo->exec('UPDATE studio_participants SET local_visual_consent=0');return $answer;});
expectTry($out['status']==='failed'&&count($out['assets'])===0,'revocation during generation suppresses publication');
$input['portrait']=$choices[1];$input['request']=bin2hex(random_bytes(16));$job=$run($input);
$out=$tick($job,static fn()=>image_fixture_response_v1());expectTry($out['status']==='completed','uploaded portrait works independently of participant grants');
$preview=static fn($scenario,$details='')=>$call('try_on_ad_preview',['scenario'=>$scenario,'details'=>$details])['match'];
$jobs=static fn()=>(int)$pdo->query('SELECT COUNT(*) FROM agent_image_generations_v1')->fetchColumn();
$before=$jobs();
expectTry($preview('brand')['brand_evidence']==='simulated_catalog_link'&&$preview('brand')['winner']==='northline','a simulated catalog link reserves the matching campaign');
expectTry($preview('competing')['winner']==='mesa','equal shirt matches use the simulated bid');
expectTry($preview('details','Northline navy striped shirt')['brand_evidence']==='none'&&$preview('details','Northline navy striped shirt')['eligible'][0]['priority']===false,'brand text cannot grant catalog priority');
expectTry($preview('details','navy striped shirt')['winner']==='northline','extra relevant terms outrank the larger bid');
expectTry($preview('eyewear')['winner']==='sol'&&$preview('none')['winner']===null&&$preview('details','amber')['winner']===null&&$jobs()===$before,'match previews need no render and filter by category');
$shirt=$preview('striped');
expectTry($shirt['winner']==='northline'&&$shirt['brand_evidence']==='none','an unbranded striped shirt matches Northline on its campaign keywords');
foreach(vp3_sample_ads_catalog() as $ad){
    expectTry(is_file(dirname(__DIR__).parse_url($ad['affiliate_url'],PHP_URL_PATH))&&str_contains($ad['affiliate_url'],'ref=vp3-demo&campaign='),'sample affiliate link includes a referral ID and a destination page for '.$ad['brand']);
}
$sample=static fn($scenario,$likeness)=>$run(array_replace($input,['request'=>bin2hex(random_bytes(16)),'test_ad'=>compact('scenario','likeness')]));
$result=static fn($job)=>$call('try_on_ad_result',['parent'=>$job['id']]);
$cards=static fn()=>$pdo->query("SELECT id,context_json FROM chat_messages WHERE conversation_id=11 AND context_json LIKE '%try_on_sample_ad%' ORDER BY id")->fetchAll();
$render=static fn()=>image_fixture_response_v1();
$job=$sample('none',true);$tick($job,$render);
expectTry($result($job)['match']['winner']===null&&$cards()===[]&&$jobs()===$before+1,'unmatched try-on creates no sponsored card or second job');
$job=$sample('brand',false);$tick($job,$render);
expectTry(count($cards())===1&&!isset($result($job)['generation'])&&count($cards())===1&&$jobs()===$before+2,'static placement is posted automatically once without a likeness render');
denyTry(fn()=>vp3_try_on_action($pdo,$user,$principal,['conversation_id'=>12],['action'=>'try_on_ad_result','parent'=>$job['id']]),'only the original Chat can reconcile its ad');
$advertising=$call('try_on_sponsored',['enabled'=>true,'version'=>''])['sponsored'];
expectTry($advertising['enabled']&&$advertising['version']!=='','shopper explicitly enables sponsored matching');
$permission=$call('try_on_likeness',['owner_confirmed'=>true,'enabled'=>true,'version'=>'','portrait'=>$choices[1]])['likeness'];
expectTry($call('try_on_portraits')['likeness']===$permission,'reopening Try This On restores saved likeness permission');
expectTry(!vp3_ad_likeness_matches($permission,$choices[0]),'likeness permission is limited to the selected portrait');
denyTry(fn()=>$call('try_on_likeness',['enabled'=>false,'version'=>'']),'stale settings cannot overwrite a newer decision');
$brand=json_decode($cards()[0]['context_json'],true);
expectTry($brand['canvas_media']['asset_ids']===[$brand['creative_asset']],'a brand-only sponsored card contains exactly its supplied image');
$job=$sample('competing',true);$tick($job,$render);
$child=$result($job)['generation'];
expectTry(count($cards())===1,'personalized placement waits for the selected image before publishing');
expectTry($result($job)['generation']['id']===$child['id']&&$jobs()===$before+4,'separate likeness opt-in queues one idempotent ad render');
$sent=false;
$out=$tick($child,static function($url,$body)use(&$sent,$photos){
    $sent=true;
    expectTry($body['images'][0]['image_url']==='data:image/png;base64,'.$photos[1]['b64_json'],'ad uses approved portrait');
    expectTry($body['images'][1]['image_url']==='data:image/jpeg;base64,'.base64_encode(file_get_contents(dirname(__DIR__).'/assets/try-on-samples/mesa.jpg')),'ad uses the winning campaign product image');
    return image_fixture_response_v1();
});
$updated=$cards()[1];$meta=json_decode($updated['context_json'],true);
expectTry($sent&&$out['status']==='completed'&&$meta['canvas_media']['asset_ids']===[$out['asset']['id']]&&count($cards())===2,'the personalized card publishes only the rendered image');

expectTry($meta['actions'][0]['url']===vp3_sample_ads_catalog()['mesa']['affiliate_url']&&str_contains($meta['actions'][0]['label'],'Mesa Field'),'personalization preserves the winning campaign’s complete affiliate URL on the feed card');
$requests=0;
$look=static function($photo)use(&$requests,$photos){
    ++$requests;
    expectTry($photo==='data:image/png;base64,'.$photos[0]['b64_json'],'only selected product pixels reach visual keyword extraction');
    return ['ok'=>true,'answer'=>'{"description":"A navy shirt with thin white stripes and long sleeves.","keywords":["shirt","striped","navy","long sleeves"]}'];
};
$analyze=static fn($product,$model)=>vp3_try_on_action($pdo,$user,$principal,$ctx,['action'=>'try_on_ad_preview','scenario'=>'photo','product'=>$product],$model)['match'];
$visual=$analyze($choices[0],$look);
expectTry($visual['winner']===null&&$visual['analysis']==='complete','no live inventory never falls back to a demonstration shirt');
expectTry($visual['description']==='A navy shirt with thin white stripes and long sleeves.'&&$visual['advertising_keywords']===['shirt','striped','navy','long sleeves'],'preview preserves the observation and the selected advertising phrases');
$again=$analyze($choices[0],$look);
expectTry($again===$visual&&$requests===1,'preview and generation can reuse exact product analysis');
$photoInput=array_replace($input,['details'=>'','request'=>bin2hex(random_bytes(16)),'test_ad'=>['scenario'=>'photo','likeness'=>false]]);
$job=$run($photoInput);$tick($job,$render);
expectTry($result($job)['match']['description']===$visual['description']&&$requests===1,'one analysis supplies both the preview and the saved placement');
expectTry(!isset($result($job)['generation'])&&$result($job)['match']['winner']===null,'no live match means no second image job or sample ad');
$_SESSION['vp3_try_on_photo_matches']=[];
expectTry($run($photoInput)['id']===$job['id'],'generation replay retains its frozen match when the session cache expires');
$unclear=$analyze($choices[0],static fn()=>['ok'=>true,'answer'=>'{"description":"The product is too blurry to identify.","keywords":[]}']);
expectTry($unclear['analysis']==='complete'&&$unclear['winner']===null,'unclear product returns no ad');
$_SESSION['vp3_try_on_photo_matches']=[];
$missing=$analyze($choices[0],static fn()=>['ok'=>true,'answer'=>'{"keywords":["shirt"]}']);
expectTry($missing['analysis']==='unavailable'&&$missing['winner']===null,'keywords alone cannot place an ad without an observation');
$_SESSION['vp3_try_on_photo_matches']=[];
$failed=$analyze($choices[0],static fn()=>['ok'=>false]);
expectTry($failed['analysis']==='unavailable'&&$failed['winner']===null,'unavailable vision cannot invent a match');
$job=$run(array_replace($photoInput,['request'=>bin2hex(random_bytes(16))]));
expectTry($tick($job,$render)['status']==='completed'&&$result($job)['match']['analysis']==='unavailable','try-on succeeds independently of product analysis failure');

$pending=$sample('competing',true);$tick($pending,$render);
$pendingAd=$result($pending)['generation'];
$off=$call('try_on_likeness',['enabled'=>false,'version'=>$permission['version']])['likeness'];
$called=false;
$blocked=$tick($pendingAd,static function()use(&$called,$render){$called=true;return $render();});
$allCards=$cards();$last=json_decode(end($allCards)['context_json'],true);
expectTry(!$called&&$blocked['status']==='failed'&&$last['canvas_media']['asset_ids']===[$last['creative_asset']],'turning likeness off before dispatch leaves one brand image');
$manual=$sample('competing',true);$tick($manual,$render);
expectTry(!isset($result($manual)['generation'])&&!$off['portrait'],'a client flag alone cannot generate a personalized ad');
$back=$call('try_on_likeness',['owner_confirmed'=>true,'enabled'=>true,'version'=>$off['version'],'portrait'=>$choices[1]])['likeness'];
$mid=$sample('competing',true);$tick($mid,$render);$ad=$result($mid)['generation'];
$priorCount=count($cards());
$late=$tick($ad,static function()use($call,$back,$render){
    $call('try_on_likeness',['enabled'=>false,'version'=>$back['version']]);
    return $render();
});
$result($mid);$result($mid);$allCards=$cards();$one=json_decode(end($allCards)['context_json'],true);
expectTry($late['status']==='failed'&&count($allCards)===$priorCount+1&&$one['canvas_media']['asset_ids']===[$one['creative_asset']],'revocation during rendering publishes only one brand image even after replay');
expectTry($one['actions'][0]['url']===vp3_sample_ads_catalog()['mesa']['affiliate_url'],'fallback keeps the winning affiliate URL');

$info=$call('try_on_sample_info');
expectTry($info['recent_photos']!==[]&&vp3_sample_ppr_recent_photos($pdo,$user,8,12)===[],'the Agent test offers only current Chat try-on photos');
expectTry(vp3_sample_ppr_match(['analysis'=>'complete','advertising_keywords'=>['navy']])['winner']==='northline','one observed sample keyword qualifies');
expectTry(vp3_sample_ppr_match(['analysis'=>'complete','advertising_keywords'=>['ceramic']])['winner']===null,'an unrelated upload creates no sample ad');
$observe=static function($details,$fields=[])use($pdo,$user,$principal,$ctx,$choices){
    return vp3_try_on_action($pdo,$user,$principal,$ctx,['action'=>'try_on_product_interest','product'=>$choices[1],'samples_only'=>true]+$fields,
        static fn()=>['ok'=>true,'answer'=>json_encode(['description'=>'A fashion product.','keywords'=>[$details]])]);
};
$_SESSION['vp3_try_on_photo_matches']=[];
$object=$observe('ceramic');
expectTry(!$object['match']['winner']&&!isset($object['generation']),'uploading an unmatched product does not queue an image');
$pref=$call('try_on_portraits')['likeness'];
$call('try_on_likeness',['owner_confirmed'=>true,'enabled'=>true,'version'=>$pref['version'],'portrait'=>$choices[0]]);
foreach(['navy'=>['northline',35],'eyewear'=>['sol',50]] as $term=>[$key,$price]){
    $_SESSION['vp3_try_on_photo_matches']=[];$outfit=$key==='sol';
    $before=count($cards());$requests=0;
    $decision=$observe($term,['own_outfit'=>$outfit,'owner_confirmed'=>$outfit]);
    expectTry($decision['match']['winner']===$key,'Agent selects the sample from the uploaded photo');
    $job=$decision['generation'];
    $out=$tick($job,static function($url,$body)use(&$requests,$key,$photos,$outfit){
        $requests++;
        expectTry($body['images'][0]['image_url']==='data:image/png;base64,'.$photos[$outfit?1:0]['b64_json'],'saved likeness or the selected outfit is reference one');
        expectTry($body['images'][1]['image_url']==='data:image/jpeg;base64,'.base64_encode(file_get_contents(dirname(__DIR__).'/assets/try-on-samples/'.$key.'.jpg')),'matching campaign product is reference two');
        return image_fixture_response_v1();
    });
    expectTry($out['status']==='completed'&&$requests===1&&$observe($term,['own_outfit'=>$outfit,'owner_confirmed'=>$outfit])['generation']['id']===$job['id'],'the Agent renders once for repeated activity');
    $all=$cards();$card=end($all);$meta=json_decode($card['context_json'],true);
    expectTry(count($all)===$before+1&&$meta['campaign']===$key&&$meta['simulated_ppr_cents']===$price
        &&$meta['match_terms']&&$meta['canvas_media']['asset_ids']===[$out['asset']['id']]&&$meta['personalized'],'one sponsored Chat image and simulated PPR receipt');
}
denyTry(fn()=>$observe('navy',['campaign'=>'sol']),'the client cannot choose the winning campaign');
