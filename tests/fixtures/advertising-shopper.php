<?php
declare(strict_types=1);

// Extend the live campaign fixture with real account permissions and a stubbed provider.
require_once dirname(__DIR__,2).'/includes/subscription-entitlements-v340.php';

function subscription_schema_ready(?PDO $pdo=null):bool{return table_exists('subscription_packages');}
function subscription_is_internal_admin(?array $user=null):bool{return ($user['role']??'')==='admin';}
function subscription_current_for_user_id(int $owner,?PDO $pdo=null,bool $lock=false):?array{
    $q=($pdo??db())->prepare("SELECT s.*,p.name package_name FROM user_subscriptions s JOIN subscription_packages p ON p.id=s.package_id WHERE user_id=? AND status='active' AND starts_at<=CURRENT_TIMESTAMP AND (ends_at IS NULL OR ends_at>CURRENT_TIMESTAMP) ORDER BY s.id DESC LIMIT 1");$q->execute([$owner]);return $q->fetch()?:null;
}
function subscription_current(?array $user=null):?array{return $user?subscription_current_for_user_id((int)$user['id']):null;}
function subscription_entitlement_row(int $package,string $key):?array{$q=db()->prepare('SELECT is_enabled,limit_value,metadata_json FROM package_entitlements WHERE package_id=? AND capability_key=?');$q->execute([$package,$key]);return $q->fetch()?:null;}

$user=['id'=>1,'is_active'=>1];$GLOBALS['initiativeScreenAccess']=true;
$pdo->exec('CREATE TABLE settings(setting_key TEXT PRIMARY KEY,setting_value TEXT)');
$pdo->exec('CREATE TABLE subscription_packages(id INTEGER PRIMARY KEY,name TEXT)');
$pdo->exec("INSERT INTO subscription_packages VALUES(1,'Native worker fixture')");
$pdo->exec('CREATE TABLE package_entitlements(package_id INTEGER,capability_key TEXT,is_enabled INTEGER,limit_value INTEGER,metadata_json TEXT,PRIMARY KEY(package_id,capability_key))');
$pdo->exec('CREATE TABLE user_subscriptions(id INTEGER PRIMARY KEY,user_id INTEGER,package_id INTEGER,status TEXT,starts_at TEXT,ends_at TEXT)');
$pdo->exec("INSERT INTO user_subscriptions VALUES(1,1,1,'active','2020-01-01',NULL)");
$pdo->exec('CREATE TABLE user_entitlement_grants(id INTEGER PRIMARY KEY,user_id INTEGER,capability_key TEXT,is_enabled INTEGER,limit_value INTEGER,status TEXT,starts_at TEXT,ends_at TEXT)');
$keys=['main_ai.access'=>true,'specialists.extra_slots'=>true,'profile_agent.access'=>true,'transcription.access'=>true];
foreach(vp3_specialist_catalog_v1() as $definition)if($definition['capability_key']!==null)$keys[$definition['capability_key']]=true;
foreach(array_keys($keys) as $key)$pdo->prepare('INSERT INTO package_entitlements VALUES(1,?,1,?,NULL)')->execute([$key,$key==='specialists.extra_slots'?30:null]);
vp3_specialist_management_ensure_schema_v1($pdo);
require_once dirname(__DIR__,2).'/includes/phone-transactions-v1.php';
$edit=static function($id,$enabled)use($user,$pdo){
    $state=vp3_specialist_management_state_v1($pdo,$user);
    vp3_specialist_management_update_v1($pdo,$user,$id,$state['revision'],['enabled'=>$enabled]);
};
$edit('image-generator',true);$edit('advertising',true);
$brand=$make('Shopper test');vp3_ad_save($pdo,2,$brand,$design);
$balance=static fn()=>(int)$pdo->query('SELECT balance FROM vp3_ad_wallets WHERE brand=2')->fetchColumn();
$newProduct=static function()use($pdo,$user,$photo){
    // Distinct JPEG comment bytes model separate shopper uploads with the same classification.
    $name=ad_id().'.jpg';
    $bytes=substr($photo,0,2)."\xff\xfe\x00\x22".ad_id().substr($photo,2);
    file_put_contents(media_studio_ensure_user_root(1).'/'.$name,$bytes);
    ad_query($pdo,"INSERT INTO user_media_assets(user_id,media_type,title,mime_type,file_path,file_size,source,metadata_json)
        VALUES(1,'photo','New product','image/jpeg',?,?,'upload','{}')",['private/user-media/1/'.$name,strlen($bytes)]);
    $id=(int)$pdo->lastInsertId();
    return ['kind'=>'media','id'=>$id,'revision'=>vp3_image_reference_source_v1($pdo,$user,$id)['revision']];
};
$save=static function($photo=null,$confirmed=true)use($call){
    $grant=$call('try_on_portraits')['likeness'];
    return $call('try_on_likeness',['owner_confirmed'=>$confirmed,'enabled'=>$photo!==null,'portrait'=>$photo,'version'=>$grant['version']])['likeness'];
};
$observeLive=static function($photo,$grant=null,$extra=[],?Closure $analysis=null)use($pdo,$user,$principal,$ctx,$call,$observed){
    $scope=$call('try_on_portraits')['sponsored'];
    return vp3_try_on_action($pdo,$user,$principal,$ctx,$extra+['action'=>'try_on_product_interest','product'=>$photo,'sponsored_version'=>$scope['version'],
        'portrait'=>$grant['portrait']??[],'permission'=>$grant['version']??''],$analysis??static fn()=>['ok'=>true,'answer'=>$observed]);
};
$lastCard=static function()use($cards){$list=$cards();$last=end($list);return [(int)$last['id'],json_decode($last['context_json'],true)];};
$phone=static fn($mid,$operation)=>vp3_phone_transaction_v1($pdo,fn()=>vp3_ad_offer_action($pdo,1,11,$mid,$operation));
$state=$call('try_on_portraits')['sponsored'];
expectTry($state['available']&&$state['enabled'],'shopper sees live advertising permission and own saved preference');
$old=$state['version'];
$off=$call('try_on_sponsored',['enabled'=>false,'version'=>$old])['sponsored'];
denyTry(fn()=>$observeLive($product),'shopper opt-out blocks product observation');
denyTry(fn()=>$call('try_on_sponsored',['enabled'=>true,'version'=>$old]),'stale tabs cannot turn matching back on');
$call('try_on_sponsored',['enabled'=>true,'version'=>$off['version']]);
denyTry(fn()=>$observeLive($product,null,['sponsored_version'=>$old]),'queued uploads cannot cross a change of mind');
$pdo->exec("UPDATE studio_participants SET local_visual_consent=1,display_name='Guest' WHERE id=3");
$guest=['kind'=>'portrait','id'=>3,'revision'=>'saved'];
expectTry(!empty($call('try_on_portrait',['portrait'=>$guest])['image']),'guest creative access still works for private fitting');
denyTry(fn()=>$save($guest),'guest approval does not authorize advertising');
denyTry(fn()=>$save($choices[1],false),'media portraits require explicit self confirmation');
$pdo->exec('UPDATE agent_participant_settings_v1 SET self_participant_id=3');
expectTry($save($guest)['portrait']===$guest,'owner can approve their own Agent Eyes portrait');
$pdo->exec('UPDATE agent_participant_settings_v1 SET self_participant_id=0');
expectTry(!$call('try_on_portraits')['likeness']['portrait'],'removing the self designation blocks reuse of the portrait');
$grant=$save($choices[1]);
$start=count($cards());$baseline=$balance();
$umbrella=$observeLive($newProduct(),$grant,[],static fn()=>['ok'=>true,'answer'=>'{"description":"A navy umbrella.","keywords":["navy","umbrella"]}']);
expectTry(!$umbrella['match']['winner']&&empty($umbrella['generation'])&&count($cards())===$start,'navy umbrella never selects the sample shirt during live matching');
$source=$newProduct();
$live=$observeLive($source,$grant);$job=$live['generation'];
expectTry($live['match']['winner']==='ad-'.$brand['id'].'-1'&&!isset($live['match']['ad_scope'])&&$balance()===$baseline,'upload alone queues the correct funded campaign without a render charge');
expectTry($observeLive($source,$grant)['generation']['id']===$job['id'],'duplicate uploads reuse the queued image request');
$out=$tick($job,static function($url,$body)use($photos,$design,$render){
    expectTry($body['images'][0]['image_url']==='data:image/png;base64,'.$photos[1]['b64_json']&&$body['images'][1]['image_url']==='data:image/jpeg;base64,'.base64_encode($design),'agent uses the exact approved likeness and the winning artwork');
    return $render();
});
[$mid,$meta]=$lastCard();
expectTry($out['status']==='completed'&&$meta['personalized']&&$balance()===$baseline-27&&count($cards())===$start+1,'one automatic ad reaches private Chat and debits exactly 27 cents');
expectTry(!empty($observeLive($source,$grant)['existing'])&&$balance()===$baseline-27&&count($cards())===$start+1,'a repeat of the same product does not bill or deliver twice');
expectTry(!vp3_ad_message_offer($pdo,2,11,$mid)&&!vp3_ad_message_offer($pdo,1,12,$mid),'other owners and Chats cannot resolve a private offer');
expectTry($phone($mid,'try')['message']===$mid&&$call('try_on_offer',['message'=>$mid])['product_asset']===$meta['creative_asset'],'Try It On hands the brand asset to the correct private Chat');
require_once dirname(__DIR__,2).'/includes/phone-agent-workspace-sources-v1.php';
require_once dirname(__DIR__,2).'/includes/phone-agent-workspace-v1.php';
$readCard=static fn()=>vp3_phone_ad_card_v1($pdo,$user,7,(string)$mid,time())['item'];
$beforeSave=$readCard();
expectTry($phone($mid,'save')['offer']['saved']==='In Considering'&&$phone($mid,'save')['offer']['saved']==='In Considering'&&$balance()===$baseline-27,'saving a paid product is idempotent and never records a click');
$afterSave=$readCard();
$oldMeta=$meta;unset($oldMeta['match_terms'],$oldMeta['brand_matched']);
$oldState=ad_tx($pdo,static function()use($pdo,$mid,$oldMeta){
    $card=ad_row($pdo,'SELECT context_json FROM chat_messages WHERE id=?',[$mid]);
    ad_query($pdo,'UPDATE chat_messages SET context_json=? WHERE id=?',[json_encode($oldMeta),$mid]);
    $details=vp3_ad_message_offer($pdo,1,11,$mid);
    ad_query($pdo,'UPDATE chat_messages SET context_json=? WHERE id=?',[$card['context_json'],$mid]);
    return $details;
});
expectTry(str_contains($oldState['why'],'espresso')&&!str_contains($oldState['why'],'bid'),'a legacy card can explain the recorded match without exposing bids');
$original=vp3_ad_message_offer($pdo,1,11,$mid);
$paid=ad_row($pdo,'SELECT * FROM vp3_ad_placements WHERE id=?',[$original['id']]);
expectTry(str_contains($original['why'],'espresso')&&str_contains($original['why'],'approved portrait')
    &&!str_contains($original['why'],'sits on')&&!str_contains($original['why'],'http'),'why this ad uses winning keywords and personalization without raw observations or links');
$pdo->exec('CREATE TABLE IF NOT EXISTS vp3_phone_agent_receipts_v1(owner_user_id INTEGER,device_id TEXT,grant_id TEXT,item_ref TEXT,source_revision TEXT,revision INTEGER,seen_epoch INTEGER,read_epoch INTEGER,acknowledged_epoch INTEGER,snoozed_until INTEGER)');
require __DIR__.'/advertising-looks.php';
require __DIR__.'/advertising-shopping.php';
$receiptKey=ad_id();
ad_query($pdo,'INSERT INTO vp3_phone_agent_receipts_v1(owner_user_id,device_id,grant_id,item_ref,source_revision,revision,seen_epoch,read_epoch,acknowledged_epoch) VALUES(?,?,?,?,?,2,100,101,102)',
    [1,'device','grant',$receiptKey,$beforeSave['source_revision']]);
$receipt=static fn($item)=>vp3_phone_agent_workspace_receipt_v1($pdo,['enrollment'=>['owner_user_id'=>1,'device_id'=>'device','grant_id'=>'grant']],['item_ref'=>$receiptKey]+$item);
ad_tx($pdo,static fn()=>ad_record_purchase($pdo,$paid,'fixture-purchase',1));
$afterPurchase=$readCard();
$funnel=ad_revision_performance($pdo,2,$brand['id'],1);
expectTry($funnel['tried_purchased']===1&&$funnel['fitting_rate']==100&&$funnel['orders']===1,
    'a verified checkout converts the tried offer once even with multiple previews');
denyTry(fn()=>ad_remove_considering($pdo,1,$original['id']),'a stale Considering removal cannot hide a purchased item');
expectTry($beforeSave['source_revision']===$afterSave['source_revision']&&$beforeSave['source_revision']===$afterPurchase['source_revision']
    &&(int)$receipt($afterPurchase)['read_epoch']===101&&(int)$receipt($afterPurchase)['acknowledged_epoch']===102
    &&$phone($mid,'save')['offer']['saved']==='In Inbox','Considering and checkout keep the read receipt and promote the offer to Inbox');
ad_query($pdo,"UPDATE chat_messages SET message=message || ' updated' WHERE id=?",[$mid]);
expectTry($receipt($readCard())['read_epoch']===null,'an actual message change still resets the phone receipt');
ad_query($pdo,'UPDATE chat_messages SET message=substr(message,1,length(message)-8) WHERE id=?',[$mid]);
$nextDay=static fn()=>ad_query($pdo,'UPDATE vp3_ad_placements SET created_at=created_at-86401 WHERE campaign=? AND shopper=1',[$brand['id']]);
$another=$newProduct();
$repeat=$observeLive($another,$grant);
expectTry(!$repeat['match']['winner']&&str_contains($repeat['match']['reason'],'24 hours')&&!isset($repeat['generation'])
    &&count($cards())===$start+1&&$balance()===$baseline-27,'a different photo cannot repeat the same campaign or debit within 24 hours');
$pdo->exec('INSERT INTO chat_conversations(id,user_id,user_agent_id) VALUES(81,1,7)');
$otherChat=vp3_try_on_action($pdo,$user,$principal,['conversation_id'=>81],['action'=>'try_on_product_interest','product'=>$source,
    'sponsored_version'=>$call('try_on_portraits')['sponsored']['version']],static fn()=>['ok'=>true,'answer'=>$observed]);
expectTry(!$otherChat['match']['winner']&&str_contains($otherChat['match']['reason'],'24 hours')
    &&$balance()===$baseline-27,'a new Chat cannot bypass the shopper-wide limit');
expectTry(!isset(vp3_ad_recent_campaigns($pdo,2,'different',time())[$brand['id']])
    &&isset(vp3_ad_recent_campaigns($pdo,1,'different',(int)$paid['created_at']+86399)[$brand['id']])
    &&!isset(vp3_ad_recent_campaigns($pdo,1,'different',(int)$paid['created_at']+86400)[$brand['id']]),'the rolling window is per shopper and expires exactly at 24 hours');
$staleMatch=['winner'=>'ad-'.$brand['id'].'-1','ad_scope'=>vp3_ad_shopper_scope($pdo,$user,7,81),'interest'=>$another,'advertising_keywords'=>['cup']];
$staleMatch['interest']=vp3_try_on_reference($pdo,$user,7,81,$another,false);
unset($staleMatch['interest']['bytes']);
$race=vp3_sample_ads_card($pdo,['owner_user_id'=>1,'agent_id'=>7,'conversation_id'=>81,'generation_id'=>ad_id()],$staleMatch);
expectTry(!empty($race['limited'])&&!$race['message']&&$balance()===$baseline-27,'a previously ranked ad racing another Chat cannot post or debit a second time');
$alternative=$make('Alternative cup');vp3_ad_save($pdo,2,$alternative,$design);
$preferences=['styles'=>'Porcelain, coffee, coffee','brands'=>'Shopper test','categories'=>'cup','version'=>''];
$prefState=$call('try_on_preferences_save',$preferences);
$equal=['analysis'=>'complete','advertising_keywords'=>['espresso','cup']];
expectTry($prefState['preferences']['styles']===['porcelain','coffee']
    &&vp3_ad_rank($pdo,$equal,null,false,1)['winner']==='ad-'.$brand['id'].'-1'
    &&vp3_ad_shopper_setting($pdo,1)['enabled'],'preferences normalize and rank matching offers without changing permissions');
denyTry(fn()=>$call('try_on_preferences_save',$preferences),'preference conflicts preserve the newer settings');
expectTry(!vp3_ad_rank($pdo,['analysis'=>'complete','advertising_keywords'=>['umbrella']],null,false,1)['winner'],
    'preferences do not bypass category eligibility');
$eligible=vp3_ad_rank($pdo,['analysis'=>'complete','advertising_keywords'=>['espresso','cup']],null,false,1,false,'different');
expectTry($eligible['winner']==='ad-'.$alternative['id'].'-1','the next eligible brand can win without repeating yesterday’s placement');
expectTry(!$call('try_on_preferences_save',['brands'=>'','styles'=>'','categories'=>'','version'=>$prefState['version']])['preferences']['brands'],
    'clearing shopping preferences removes the saved brands');
ad_query($pdo,"UPDATE vp3_ad_campaigns_v1 SET status='paused' WHERE id=?",[$alternative['id']]);
$nextDay();
expectTry($phone($mid,'mute')['offer']['muted']&&!$observeLive($newProduct(),$grant)['match']['winner'],'Not Interested suppresses future matching');
denyTry(fn()=>$call('try_on_offer',['message'=>$mid]),'a muted offer cannot start a fitting');
expectTry(!$phone($mid,'undo')['offer']['muted'],'Undo restores campaign eligibility');
foreach(['before dispatch','during render','provider failure'] as $reason){
    $nextDay();
    $baseline=$balance();$start=count($cards());$source=$newProduct();
    $child=$observeLive($source,$grant)['generation'];$called=false;
    if($reason==='before dispatch')$save();
    $out=$tick($child,static function()use(&$called,$reason,$save,$render){
        $called=true;
        if($reason==='during render')$save();
        if($reason==='provider failure')throw new RuntimeException('provider_request_rejected');
        return $render();
    });
    [$mid,$meta]=$lastCard();
    expectTry($called===($reason!=='before dispatch')&&$out['status']!=='completed'&&count($cards())===$start+1
        &&!empty($meta['free_fallback'])&&!$meta['personalized']&&$meta['canvas_media']['asset_ids']===[$meta['creative_asset']]
        &&$balance()===$baseline,$reason.' leaves one approved brand image with zero advertiser render cost');
    $offer=vp3_ad_message_offer($pdo,1,11,$mid);
    if($reason==='before dispatch'){
        $aborted=false;
        try{
            vp3_phone_transaction_v1($pdo,static function()use($pdo,$offer,$baseline,$balance){
                ad_visit($pdo,1,$offer['id'],true);
                expectTry($balance()===$baseline-45,'a pending click is visible inside the phone transaction');
                throw new RuntimeException('simulate stale workspace',409);
            });
        }catch(RuntimeException $e){if($e->getCode()!==409)throw $e;$aborted=true;}
        expectTry($aborted&&!ad_tx_active($pdo)&&$balance()===$baseline
            &&!ad_row($pdo,"SELECT id FROM vp3_ad_events WHERE kind='click' AND placement=?",[$offer['id']]),
            'phone rollback removes both the pending click and wallet deduction');
    }
    $bill=ad_row($pdo,'SELECT ppr,ppc FROM vp3_ad_placements WHERE id=?',[$offer['id']]);
    expectTry((int)$bill['ppr']===0&&(int)$bill['ppc']===45&&$phone($mid,'shop')['destination']===$brand['affiliate_url']
        &&$phone($mid,'shop')['destination']===$brand['affiliate_url']&&$balance()===$baseline-45,$reason.' keeps exactly one normal click debit on repeat taps');
    $grant=$save($choices[1]);
}
$privateRequest=static fn($photo)=>['product'=>$photo,'portrait'=>$choices[1],'confirmed'=>true,'details'=>'','request'=>ad_id()];
foreach(['shopper','specialist'] as $switch){
    $nextDay();
    $baseline=$balance();$start=count($cards());$child=$observeLive($newProduct(),$grant)['generation'];
    $toggle=static function($on)use($switch,$edit,$call){
        if($switch==='specialist')$edit('advertising',$on);
        else $call('try_on_sponsored',['enabled'=>$on,'version'=>$call('try_on_portraits')['sponsored']['version']]);
    };
    $toggle(false);
    // Reproduce the real order: when matching is off the browser stops polling the old job.
    $private=$run($privateRequest($product)+['test_ad'=>['scenario'=>'photo','likeness'=>true]]);
    expectTry($tick($private,$render)['status']==='completed'&&count($cards())===$start,$switch.' Off permits a fitting before any stale ad worker runs');
    $sent=false;
    $out=$tick($child,static function()use(&$sent,$render){$sent=true;return $render();});
    expectTry(!$sent&&$out['status']!=='completed'&&$balance()===$baseline&&count($cards())===$start,$switch.' Off cancels queued ad work and prevents fallback delivery');
    if($switch==='shopper')expectTry($out['status']==='cancelled','shopper opt-out retires an unclaimed automatic ad');
    if($switch==='specialist'){
        $denied=false;
        try{$observeLive($newProduct(),$grant);}catch(Vp3SpecialistUnavailableV1){$denied=true;}
        expectTry($denied&&!$call('try_on_portraits')['sponsored']['available'],'Advertising Specialist Off denies observation at entry');
    }
    $toggle(true);
}

foreach(['ad first','preview first'] as $order){
    $nextDay();
    $source=$newProduct();$request=$privateRequest($source);$baseline=$balance();$start=count($cards());
    if($order==='preview first')$preview=$run($request);
    $ad=$observeLive($source,$grant)['generation'];
    if($order==='ad first')$preview=$run($request);
    expectTry($run($request)['id']===$preview['id']&&$observeLive($source,$grant)['generation']['id']===$ad['id'],
        $order.' retries reuse both jobs');
    try{$run($privateRequest($source));throw new LogicException('Accepted two previews');}
    catch(Vp3ImageActiveRequestExceptionV1 $e){
        expectTry($e->conflict['generation_id']===$preview['id'],$order.' a second fitting still conflicts with the correct preview');
    }
    expectTry($tick($preview,$render)['status']==='completed'&&$balance()===$baseline&&count($cards())===$start,
        $order.' the preview finishes before ad dispatch without an advertiser debit');
    expectTry($tick($ad,$render)['status']==='completed'&&$balance()===$baseline-27&&count($cards())===$start+1,
        $order.' one successful sponsored placement incurs exactly one render charge');
}

$history=$call('try_on_history')['previews'];
$shown=array_column($history,'id');
$allowed=$pdo->query("SELECT asset_id FROM agent_image_generations_v1 WHERE owner_user_id=1 AND agent_id=7 AND conversation_id=11 AND asset_id>0 AND JSON_EXTRACT(config_json,'$.mode')='try_on' AND JSON_EXTRACT(config_json,'$.ad_delivery') IS NULL AND JSON_EXTRACT(config_json,'$.sample_ppr') IS NULL")->fetchAll(PDO::FETCH_COLUMN);
expectTry(count($shown)>=2&&count($shown)<=12&&!array_diff($shown,$allowed)&&!in_array($meta['creative_asset'],$shown,true)
    &&array_keys($history[0])===['id','url','created_at'],'comparison only lists private fitting results and no reference bytes or advertising creatives');
expectTry(vp3_try_on_history($pdo,$user,7,81)===[],'other private Chat has separate comparison history');
try{vp3_try_on_history($pdo,$user,7,13);throw new LogicException('Cross-owner history');}
catch(Vp3PrivateOwnerChatExceptionV1 $error){expectTry($error->getCode()===403,'comparison rejects a foreign conversation');}
$nextDay();
$source=$newProduct();$baseline=$balance();$start=count($cards());
$ad=$observeLive($source,$grant)['generation'];
$out=$tick($ad,static function()use($call,$run,$source,$privateRequest,$tick,$render){
    $preview=$run($privateRequest($source));
    $call('try_on_sponsored',['enabled'=>false,'version'=>$call('try_on_portraits')['sponsored']['version']]);
    expectTry($tick($preview,$render)['status']==='completed','opt-out during ad rendering leaves a simultaneous private fitting intact');
    return $render();
});
expectTry($out['status']!=='completed'&&$balance()===$baseline&&count($cards())===$start,
    'a late ad after opt-out cannot post or bill');

$call('try_on_sponsored',['enabled'=>true,'version'=>$call('try_on_portraits')['sponsored']['version']]);
session_id('vp3-try-on-'.ad_id());session_start();
$_SESSION=['user_id'=>1,'csrf_token'=>ad_id()];
$sessionProbe=static function(bool $logout){
    return static function()use($logout){
        if(session_status()!==PHP_SESSION_NONE||!session_start())throw new LogicException('Analysis held the session lock');
        $_SESSION['parallel_update']='retained';
        if($logout)unset($_SESSION['user_id']);
        session_write_close();
        return ['ok'=>true,'answer'=>'{"description":"An umbrella.","keywords":["umbrella"]}'];
    };
};
$match=$observeLive($newProduct(),null,[],$sessionProbe(false))['match'];
expectTry($match['analysis']==='complete'&&$_SESSION['parallel_update']==='retained'&&!empty($_SESSION['vp3_try_on_photo_matches']),
    'analysis releases the session and merges the cache with concurrent changes');
denyTry(fn()=>$observeLive($newProduct(),null,[],$sessionProbe(true)),'a changed session cannot complete a stale product match');
if(session_status()!==PHP_SESSION_ACTIVE)session_start();
session_destroy();
