<?php
declare(strict_types=1);
if(realpath($_SERVER['SCRIPT_FILENAME']??'')===__FILE__){
    // The shopper fixture exercises reopening the same PHP session after vision.
    ini_set('session.use_cookies','0');
    session_cache_limiter('');
}
require __DIR__.'/agent-try-on-v1.php';
require_once dirname(__DIR__).'/includes/agent-commerce-v800-part2.php';
vp3_ad_install($pdo);vp3_ad_install($pdo);
$pdo->exec('INSERT INTO vp3_ad_wallets(brand,balance) VALUES(2,10000),(1,10000)');
$pdo->exec("CREATE TABLE agent_commerce_products_v800(id INTEGER PRIMARY KEY,owner_user_id INTEGER,is_active INTEGER,title VARCHAR(190),description VARCHAR(1000));
INSERT INTO agent_commerce_products_v800 VALUES(91,2,1,'Cafe porcelain cup','Brown espresso cup and saucer'),(92,1,1,'Other owner','Private product')");
$photo=file_get_contents(__DIR__.'/fixtures/advertising-espresso.jpg');
$design=$jpeg; // Different files for the shopping photograph and supplied ad creative.
$make=static fn($name)=>['id'=>bin2hex(random_bytes(16)),'revision'=>0,'brand'=>$name,'source'=>'external','product'=>'Espresso cup and saucer',
    'product_url'=>'https://shop.example/products/cup','affiliate_url'=>'https://affiliate.example/cup?ref=vp3&sub=espresso%2Bcup',
    'category'=>'cup','keywords'=>'espresso, coffee, mug, saucer, porcelain','likeness_instructions'=>'Warm window light and a wooden cafe table.',
    'ppr'=>'0.27','ppc'=>'0.45','status'=>'active'];
// For the independent model run, publish a competing campaign for
// each of the fixture's plausible product classes before asking which ones match.
if(getenv('VP3_AD_PHOTO_MODEL_RUN')){
    $observedPhoto=json_decode(getenv('VP3_AD_PHOTO_OBSERVATION'),true,8,JSON_THROW_ON_ERROR);
    foreach(['cup','espresso','coffee mug'] as $keyword){
        $probe=array_replace($make('Photo probe'),['category'=>$keyword,'product'=>'Cafe '.$keyword]);
        vp3_ad_save($pdo,2,$probe,$design);
    }
    $actual=vp3_ad_rank($pdo,['analysis'=>'complete','advertising_keywords'=>$observedPhoto['keywords']]);
    expectTry(!empty($actual['winner'])&&in_array(substr($actual['campaign']['product'],5),$observedPhoto['keywords'],true),'independent visual inference selects a published ad from actual predicted terms');
    echo 'Photograph matched campaign: '.$actual['campaign']['product'].PHP_EOL;
    $pdo->exec("DELETE FROM vp3_ad_campaigns_v1");
}
$ext=$make('Cafe Studio');vp3_ad_save($pdo,2,$ext,$design);$key='ad-'.$ext['id'].'-1';
$native=array_replace($make('Catalog Studio'),['source'=>'vp3','product_id'=>91,'keywords'=>'steel, matte','ppr'=>'0.01']);
vp3_ad_save($pdo,2,$native,$design);$nkey='ad-'.$native['id'].'-1';
expectTry(vp3_ad_live($pdo,$nkey)['product']==='Cafe porcelain cup'&&vp3_ad_live($pdo,$nkey)['description']==='Brown espresso cup and saucer','catalog imports canonical active VP3 product title and description');
denyTry(fn()=>vp3_ad_save($pdo,2,array_replace($native,['product_id'=>92]),$design),'a brand cannot use another owner’s private catalog product');
$rev=array_replace($ext,['revision'=>1,'status'=>'paused']);
denyTry(fn()=>vp3_ad_save($pdo,1,$rev,null),'another owner cannot edit the campaign');
denyTry(fn()=>vp3_ad_save($pdo,2,array_replace($ext,['affiliate_url'=>'javascript:alert(1)']),$design),'affiliate destination accepts only web links');
denyTry(fn()=>vp3_ad_save($pdo,2,array_replace($ext,['ppc'=>'-0.12']),$design),'negative click bids rejected');
denyTry(fn()=>vp3_ad_save($pdo,2,array_replace($ext,['ppr'=>'0.234']),$design),'bids require exact cents');
denyTry(fn()=>vp3_ad_save($pdo,2,$make('Invalid'),'non-image'),'invalid campaign artwork rejected');
$draft=array_replace($make('Draft Studio'),['status'=>'draft','ppr'=>'999.99']);vp3_ad_save($pdo,2,$draft,$design);
expectTry(vp3_ad_live($pdo,'ad-'.$draft['id'].'-1')===null,'draft artwork is excluded from live inventory');
$dir=media_studio_ensure_user_root(1);file_put_contents($dir.'/shopping.jpg',$photo);
$pdo->prepare("INSERT INTO user_media_assets(user_id,media_type,title,mime_type,file_path,file_size,duration_seconds,source,metadata_json,created_at,updated_at) VALUES(1,'photo','Shopping','image/jpeg',?,?,0,'upload','{}',UTC_TIMESTAMP(),UTC_TIMESTAMP())")->execute(['private/user-media/1/shopping.jpg',strlen($photo)]);
$aid=(int)$pdo->lastInsertId();$product=['kind'=>'media','id'=>$aid,'revision'=>vp3_image_reference_source_v1($pdo,$user,$aid)['revision']];
// A real photograph by Rachel Michetti, Pikolo Espresso Bar (CC0), from scikit-image v0.21.0.
// The CI image-classification job supplies observations from the pinned pretrained model.
$observed='{"description":"An espresso cup sits on a saucer with a spoon.","keywords":["cup","espresso","saucer"]}';
$model=static function($image)use($photo,$observed){
    expectTry($image==='data:image/jpeg;base64,'.base64_encode($photo),'the original real shopping photograph reaches visual analysis');
    return ['ok'=>true,'answer'=>$observed];
};
$preview=$analyze($product,$model);
expectTry($preview['winner']===$key&&$preview['campaign']['affiliate_url']===$ext['affiliate_url'],'real shopping photo selects the external brand and its complete affiliate URL');
expectTry(count($preview['eligible'])===2&&in_array('cup',$preview['eligible'][0]['hits'],true),'winning and competing campaigns expose their matching terms');
$raw=$_SESSION['vp3_try_on_photo_matches'][vp3_try_on_photo_key($user,7,11,vp3_try_on_reference($pdo,$user,7,11,$product,false))]['match'];
$pausedDraft=$pdo->query("SELECT * FROM vp3_ad_campaigns_v1 WHERE status='draft'")->fetch(PDO::FETCH_ASSOC);
expectTry(vp3_ad_rank($pdo,$raw,$pausedDraft)['winner']==='ad-'.$draft['id'].'-1','brand can preview a saved draft without publishing');
$input['product']=$product;$input['portrait']=$choices[1];$input['details']='';
$campaignJob=static fn($personal)=>$run(array_replace($input,['request'=>bin2hex(random_bytes(16)),'test_ad'=>['scenario'=>'photo','likeness'=>$personal]]));
$beforeCards=count($cards());$j=$campaignJob(false);$tick($j,$render);$result($j);$result($j);
$list=$cards();$content=json_decode(end($list)['context_json'],true);
expectTry(count($list)===$beforeCards+1&&$content['canvas_media']['asset_ids']===[$content['creative_asset']]&&ad_visit($pdo,1,basename(explode('?p=',$content['actions'][0]['url'])[1]),true)===$ext['affiliate_url'],'one brand artwork and affiliate link are delivered once across retries');
$grant=$call('try_on_portraits')['likeness'];
$call('try_on_likeness',['owner_confirmed'=>true,'enabled'=>true,'version'=>$grant['version'],'portrait'=>$choices[1]]);
$j=$campaignJob(true);$tick($j,$render);$child=$result($j)['generation'];
$personal=$tick($child,static function($url,$body)use($photos,$design,$render){
    expectTry($body['images'][0]['image_url']==='data:image/png;base64,'.$photos[1]['b64_json']&&$body['images'][1]['image_url']==='data:image/jpeg;base64,'.base64_encode($design),'personalized worker receives approved shopper portrait and winning advertiser artwork');
    expectTry(str_contains($body['prompt'],'Warm window light')&&str_contains($body['prompt'],'holding or using'),'campaign likeness directions support products beyond clothing');
    return $render();
});
$list=$cards();$content=json_decode(end($list)['context_json'],true);
expectTry($personal['status']==='completed'&&$content['canvas_media']['asset_ids']===[$personal['asset']['id']]&&ad_visit($pdo,1,basename(explode('?p=',$content['actions'][0]['url'])[1]),true)===$ext['affiliate_url'],'personalized card contains exactly one render and the advertiser affiliate URL');
$j=$campaignJob(true);$tick($j,$render);$child=$result($j)['generation'];$count=count($cards());
vp3_ad_save($pdo,2,$rev,null);
expectTry(vp3_ad_live($pdo,$key)===null,'paused or superseded artwork cannot be fetched by a shopper');
$dispatched=false;$out=$tick($child,static function()use(&$dispatched,$render){$dispatched=true;return $render();});
expectTry(!$dispatched&&$out['status']==='failed'&&count($cards())===$count,'pausing before dispatch suppresses the stale personalized placement');
denyTry(fn()=>vp3_ad_save($pdo,2,$rev,null),'concurrent stale revision cannot overwrite a campaign');
expectTry($analyze($product,$model)['winner']===$nkey,'cached photo keywords rerank against current campaigns after pause');
$pdo->exec('UPDATE agent_commerce_products_v800 SET is_active=0 WHERE id=91');
expectTry(vp3_ad_live($pdo,$nkey)===null,'deactivated VP3 products withdraw their live ads');
$tie=$make('Bid Studio');vp3_ad_save($pdo,2,$tie,$design);
vp3_ad_save($pdo,2,array_replace($ext,['revision'=>2,'ppr'=>'0.28','ppc'=>'0.01']),null);
expectTry(vp3_ad_rank($pdo,$raw)['winner']==='ad-'.$ext['id'].'-3','equal relevance takes higher render bid');
vp3_ad_save($pdo,2,array_replace($tie,['revision'=>1,'ppr'=>'0.28','ppc'=>'0.02']),null);
expectTry(vp3_ad_rank($pdo,$raw)['winner']==='ad-'.$tie['id'].'-2','equal relevance and PPR take higher click bid');
$unrelated=vp3_ad_rank($pdo,['analysis'=>'complete','advertising_keywords'=>['shoe','brown'],'winner'=>null,'eligible'=>[]]);
expectTry($unrelated['winner']===null,'an unrelated product cannot win on color alone');

// Exercise both private card choices against the actual portrait grants and media store.
require_once dirname(__DIR__).'/includes/try-on-campaign-test.php';
$trial=array_replace($make('Private apparel'),['category'=>'shirt','product'=>'Shirt','keywords'=>'shirt, gray','status'=>'draft']);
vp3_ad_save($pdo,1,$trial,$design);
$trialKey='ad-'.$trial['id'].'-1';
$campaign=ad_test_campaign($pdo,1,$trialKey);
$trialMatch=vp3_ad_rank($pdo,['analysis'=>'complete','advertising_keywords'=>['shirt','gray'],'description'=>'A gray shirt.','eligible'=>[],'winner'=>null],$campaign);
expectTry($trialMatch['winner']===$trialKey,'owner can rehearse draft without publishing it');
denyTry(fn()=>ad_test_campaign($pdo,2,$trialKey),'another brand cannot open draft test');
denyTry(fn()=>ad_test_campaign($pdo,1,'ad-'.$trial['id'].'-2'),'unknown revision rejected');
$pref=$call('try_on_portraits')['likeness'];
$begin=static fn()=>ad_test_begin($pdo,1,$campaign,$trialMatch,ad_id(),11,7,$choices[1]);
$privateCard=static fn($test,$version)=>$call('try_on_campaign_card',['campaign'=>$trialKey,'test'=>$test['id'],'render'=>$choices[0],'portrait'=>$choices[1],'permission'=>$version]);
$test=$begin();$trialJobs=$jobs();
$card=$privateCard($test,$pref['version']);
$metadata=json_decode(ad_row($pdo,'SELECT context_json FROM chat_messages WHERE id=?',[$card['message']])['context_json'],true);
expectTry($metadata['personalized']&&$metadata['canvas_media']['asset_ids']===[$choices[0]['id']]&&$privateCard($test,$pref['version'])['message']===$card['message'],'authorized private composite is the only image, retry returns original message');
$test=$begin();
$disabled=$call('try_on_likeness',['enabled'=>false,'version'=>$pref['version']])['likeness'];
$renewed=$call('try_on_likeness',['owner_confirmed'=>true,'enabled'=>true,'version'=>$disabled['version'],'portrait'=>$choices[1]])['likeness'];
$card=$privateCard($test,$renewed['version']);
expectTry(!$card['personalized']&&$jobs()===$trialJobs,'revocation and regrant fall back to brand image without a provider job');
$lost=ad_test_begin($pdo,1,$campaign,array_replace($trialMatch,['winner'=>null]),ad_id(),11,7);
denyTry(fn()=>ad_test_consider($pdo,1,$lost['id']),'unmatched test cannot enter Considering');
expectTry(ad_test_observe(base64_encode(str_repeat(chr(0),196)),'blue')['analysis']==='unavailable','blank input cannot select an ad');

$photoBytes=file_get_contents(__DIR__.'/fixtures/advertising-shirt.jpg');
$png=base64_decode($photos[0]['b64_json']);
$sourceAsset=vp3_sample_ads_asset($pdo,1,$trialKey,json_decode($campaign['brief'],true)+$campaign);
$evidence=['sha256'=>hash('sha256',$photoBytes),'pixels'=>base64_encode(str_repeat(chr(65),196)),'color'=>'gray','source_asset'=>$sourceAsset];
$artTest=ad_test_begin($pdo,1,$campaign,$trialMatch,ad_id(),11,7,null,$evidence);
$artId=$artTest['id'];
denyTry(fn()=>ad_art_capture($pdo,2,$artId,$photoBytes),'foreign brand cannot capture photo into a draft');
denyTry(fn()=>ad_art_capture($pdo,1,$artId,$design),'substituting a different photograph is rejected');
ad_art_capture($pdo,1,$artId,$photoBytes);ad_art_capture($pdo,1,$artId,$photoBytes);
$draft=ad_row($pdo,'SELECT * FROM vp3_ad_art_drafts WHERE test_id=?',[$artId]);
expectTry($draft['photo']===$photoBytes&&$draft['original']===$design&&!$draft['version'],'reopened draft retains its exact input and original artwork');
$creativeId=ad_id();
$pdo->exec("CREATE TABLE agent_commerce_promotions_v1(id TEXT PRIMARY KEY,owner_user_id INT,agent_id INT,conversation_id INT,source_asset_id INT,source_sha256 TEXT,status TEXT,asset_id INT,asset_sha256 TEXT)");
$file=media_studio_ensure_user_root(1).'/saved-marketing.png';file_put_contents($file,$png);
ad_query($pdo,"INSERT INTO user_media_assets(user_id,media_type,title,mime_type,file_path,file_size,source,metadata_json) VALUES(1,'photo','Saved design','image/png','private/user-media/1/saved-marketing.png',?,'promotion_design',?)",[strlen($png),json_encode(['creative_id'=>$creativeId])]);
$asset=(int)$pdo->lastInsertId();
ad_query($pdo,"INSERT INTO agent_commerce_promotions_v1 VALUES(?,1,7,11,?,?,'saved',?,?)",[$creativeId,$sourceAsset,hash('sha256',$design),$asset,hash('sha256',$png)]);
$fields=['creative'=>$creativeId,'category'=>'shirt','keywords'=>'gray'];
$pdo->exec('UPDATE agent_commerce_promotions_v1 SET conversation_id=12');
denyTry(fn()=>ad_art_update($pdo,$user,$artId,0,'save',$fields),'saved creative from another Chat cannot be returned');
$pdo->exec('UPDATE agent_commerce_promotions_v1 SET conversation_id=11');
file_put_contents($file,$photoBytes);
denyTry(fn()=>ad_art_update($pdo,$user,$artId,0,'save',$fields),'changed Marketing asset rejected');
file_put_contents($file,$png);
ad_art_update($pdo,$user,$artId,0,'save',$fields);
expectTry(ad_row($pdo,'SELECT artwork FROM vp3_ad_art_drafts WHERE test_id=?',[$artId])['artwork']===$png,'Marketing Canvas returns the exact saved design bytes');
ad_art_update($pdo,$user,$artId,1,'retest',[]);
ad_moderate($pdo,9,$campaign['id'],1,true,'Under review');
denyTry(fn()=>ad_art_update($pdo,$user,$artId,1,'publish',['confirm'=>'publish']),'moderation or a superseded base prevents publication');
expectTry($jobs()===$trialJobs,'retest and design handoff create zero provider jobs');


// The observation can outlive the quote while the user's try-on is being prepared.
$preferred=array_replace($raw,['observed_brand'=>'Cafe Studio']);
$primary=vp3_ad_rank($pdo,$preferred,null,false,1);$primary['ad_scope']=vp3_ad_shopper_scope($pdo,$user,7,11);
expectTry($primary['winner']==='ad-'.$ext['id'].'-3','visible product brand has first opportunity before bid tie-breaks');
ad_budget_save($pdo,2,$ext['id'],['daily_cap'=>'0.00','lifetime_cap'=>'','budget_version'=>'0']);
$runner='ad-'.$tie['id'].'-2';
expectTry(vp3_ad_rank($pdo,$preferred,null,false,1)['winner']===$runner,'over-budget brand yields to a matching funded campaign');
$synthetic=['owner_user_id'=>1,'agent_id'=>7,'conversation_id'=>11,'generation_id'=>ad_id()];
$beforeCards=count($cards());$late=vp3_sample_ads_card($pdo,$synthetic,$primary,false,123456);
$list=$cards();$meta=json_decode(end($list)['context_json'],true);
expectTry($late['winner']===$runner&&count($list)===$beforeCards+1&&!$meta['personalized']
    &&$meta['canvas_media']['asset_ids']===[$meta['creative_asset']],'a late budget loss emits one fallback card with the correct brand artwork');
expectTry(vp3_sample_ads_card($pdo,$synthetic,$primary)['message']===$late['message'],'retry returns the original fallback card');
ad_budget_save($pdo,2,$tie['id'],['daily_cap'=>'','lifetime_cap'=>'','budget_paused'=>1,'budget_version'=>0]);
$synthetic['generation_id']=ad_id();
expectTry(vp3_sample_ads_card($pdo,$synthetic,$primary)['winner']===null&&count($cards())===$beforeCards+1,'exhausted inventory leaves the try-on intact without a billable ad');

// Keep the real specialist settings fixture out of suites that borrow the baseline database.
if(realpath($_SERVER['SCRIPT_FILENAME']??'')===__FILE__)require __DIR__.'/fixtures/advertising-shopper.php';
