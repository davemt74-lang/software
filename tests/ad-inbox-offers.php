<?php
declare(strict_types=1);
// Run in the retained product-photo journey with its actual shopper and chat.
$pdo->exec("CREATE TABLE merchant_accounts(id INTEGER PRIMARY KEY, owner_user_id INT, status TEXT);
    CREATE TABLE campaigns(id INTEGER PRIMARY KEY, merchant_id INT, campaign_type_id INT, name TEXT, slug TEXT, status TEXT, environment TEXT, starts_at TEXT, ends_at TEXT);
    CREATE TABLE campaign_types(id INTEGER PRIMARY KEY,is_active INT);
    CREATE TABLE campaign_landing_pages(campaign_id INT,visibility TEXT,is_published INT);
    CREATE TABLE campaign_reward_sets(id INTEGER PRIMARY KEY,campaign_id INT);
    CREATE TABLE campaign_reward_set_items(reward_set_id INT,reward_product_id INT);
    CREATE TABLE reward_products(id INTEGER PRIMARY KEY,merchant_id INT,name TEXT,is_active INT);
    INSERT INTO campaign_types VALUES(1,1);
    INSERT INTO merchant_accounts VALUES(40,2,'active'),(41,3,'active');
    INSERT INTO campaigns VALUES(50,40,1,'Store launch','store-launch','active','production',NULL,NULL),
        (51,41,1,'Other store','other','active','production',NULL,NULL),(52,40,1,'Draft','draft','draft','production',NULL,NULL);
    INSERT INTO campaign_landing_pages VALUES(50,'profile_public',1),(51,'profile_public',1),(52,'profile_public',1);
    INSERT INTO campaign_reward_sets VALUES(61,50);
    INSERT INTO campaign_reward_set_items VALUES(61,70),(61,71);
    INSERT INTO reward_products VALUES(70,40,'Free sample',1),(71,41,'Wrong merchant reward',1)");
$choicesForBrand = ad_offer_choices($pdo,2);
expectTry(array_keys($choicesForBrand) === ['campaign-50','campaign-50-reward-70'], 'editor lists only the brand’s published promotion and its eligible reward');
$shirtCampaign = array_replace($make('Clothing Studio'), ['product'=>'Shirt','category'=>'shirt','keywords'=>'shirt, clothing',
    'affiliate_url'=>'https://affiliate.example/shirt?ref=artist','affiliate_subid'=>'clickid','attachment_key'=>'campaign-50-reward-70','ppc'=>'0.75']);
denyTry(fn()=>vp3_ad_save($pdo,2,array_replace($shirtCampaign,['attachment_key'=>'campaign-51']),$design),'forged attachment cannot publish another brand’s promotion');
vp3_ad_save($pdo,2,$shirtCampaign,$design);
$shirt=file_get_contents(__DIR__.'/fixtures/advertising-shirt.jpg');
file_put_contents($dir.'/shirt.jpg',$shirt);
$pdo->prepare("INSERT INTO user_media_assets(user_id,media_type,title,mime_type,file_path,file_size,duration_seconds,source,metadata_json,created_at,updated_at) VALUES(1,'photo','Shirt','image/jpeg',?,?,0,'upload','{}',UTC_TIMESTAMP(),UTC_TIMESTAMP())")->execute(['private/user-media/1/shirt.jpg',strlen($shirt)]);
$id=(int)$pdo->lastInsertId();
$reference=['kind'=>'media','id'=>$id,'revision'=>vp3_image_reference_source_v1($pdo,$user,$id)['revision']];
$analysis=$analyze($reference,static function($image)use($shirt){
    expectTry($image==='data:image/jpeg;base64,'.base64_encode($shirt),'actual Fashion-MNIST shirt reaches the photo analyzer');
    return ['ok'=>true,'answer'=>'{"description":"A catalog photograph of a shirt.","keywords":["shirt","clothing"]}'];
});
expectTry($analysis['winner']==='ad-'.$shirtCampaign['id'].'-1','product observation selects the shirt offer');
$job=$run(array_replace($input,['product'=>$reference,'request'=>ad_id(),'test_ad'=>['scenario'=>'photo','likeness'=>false]]));
$tick($job,$render);$result($job);$result($job);
$list=$cards();$card=end($list);$context=json_decode($card['context_json'],true);
$action=end($context['actions']);$placement=$action['offer_id'];
expectTry($action['label']==='Save offer to Inbox' && count($context['canvas_media']['asset_ids'])===1,'delivered shirt card has one image and a save action');
denyTry(fn()=>ad_save_offer($pdo,2,$placement),'another shopper cannot save this ad');
ad_save_offer($pdo,1,$placement);ad_save_offer($pdo,1,$placement);
$offer=ad_inbox_offers($pdo,1);
expectTry(count($offer)===1 && $offer[0]['product']==='Shirt' && $offer[0]['attachment']==='Free sample · Store launch' && ad_inbox_offers($pdo,2)===[],'one private Inbox offer survives retries with the original title and reward');
$events=ad_query($pdo,'SELECT kind,gross,share FROM vp3_ad_events WHERE placement=? ORDER BY kind',[$placement])->fetchAll();
expectTry(array_column($events,'kind')===['render','save'] && (int)$events[1]['gross']===0 && (int)$events[1]['share']===0,'opening Inbox leaves one render, one free save and zero clicks or commissions');
$stored=json_decode(ad_row($pdo,'SELECT context_json FROM chat_messages WHERE id=?',[$card['id']])['context_json'],true);
expectTry(end($stored['actions'])['label']==='Saved','reopening Chat retains the Saved state');
parse_str(parse_url($offer[0]['shop_url'],PHP_URL_QUERY),$query);
expectTry($query['p']===$placement && ad_visit($pdo,1,$placement,true)===('https://affiliate.example/shirt?ref=artist&clickid='.$placement),'shopping from Inbox uses the immutable affiliate click ID');
ad_visit($pdo,1,$placement,true);
expectTry((int)ad_query($pdo,"SELECT COUNT(*) FROM vp3_ad_events WHERE placement=? AND kind='click' AND gross=75",[$placement])->fetchColumn()===1,'first shop click is recorded once at the original bid');
ad_moderate($pdo,22,$shirtCampaign['id'],1,true,'Review inventory');
expectTry(ad_inbox_offers($pdo,1)[0]['shop_url']===null,'admin hold disables shopping from a previously saved offer');
denyTry(fn()=>ad_inbox_promotion($pdo,1,$placement),'held placement cannot open reward link');
ad_moderate($pdo,22,$shirtCampaign['id'],2,false,'Inventory verified');
$pdo->exec("UPDATE campaigns SET status='paused' WHERE id=50");
denyTry(fn()=>ad_inbox_promotion($pdo,1,$placement),'withdrawn promotion no longer opens from Inbox');
