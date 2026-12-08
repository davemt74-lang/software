<?php
declare(strict_types=1);

require dirname(__DIR__).'/includes/ad-topups.php';
require_once dirname(__DIR__).'/includes/ad-budget-alerts.php';
require_once dirname(__DIR__).'/includes/agent-coordination-chat-v1.php';

$db = new PDO('sqlite::memory:',null,null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC]);
function table_exists(string $name):bool {
    global $db;
    return (bool)ad_row($db,'SELECT name FROM sqlite_master WHERE type=? AND name=?',['table',$name]);
}
function has_permission(string $perm,array $user,bool $current=false):bool {return (bool)$user['is_active'];}
function url(string $path):string {return $path;}
function site_config(string $key,string $default=''):string {return $default;}
function checkReceipt(bool $ok,string $msg):void {if(!$ok)throw new RuntimeException($msg);}
$db->exec("CREATE TABLE users(id INTEGER PRIMARY KEY,is_active INT);INSERT INTO users VALUES(1,1),(2,1);
    CREATE TABLE agent_commerce_products_v800(id INTEGER PRIMARY KEY,owner_user_id INT,is_active INT);
    CREATE TABLE user_agents(id INTEGER PRIMARY KEY,owner_user_id INT,is_active INT);INSERT INTO user_agents VALUES(17,1,1);
    CREATE TABLE chat_conversations(id INTEGER PRIMARY KEY,user_id INT,user_agent_id INT,updated_at TEXT,is_shared INT);
    INSERT INTO chat_conversations VALUES(42,1,17,'',0),(43,1,17,'',0);
    CREATE TABLE chat_messages(id INTEGER PRIMARY KEY,conversation_id INT,user_id INT,role TEXT,message TEXT,context_json TEXT,created_at TEXT);
    INSERT INTO chat_messages(id,conversation_id,role) VALUES(1,42,'assistant')");
vp3_ad_install($db);
$owner=['id'=>1,'is_active'=>1];
$photo=file_get_contents(__DIR__.'/fixtures/advertising-shirt.jpg');
$sample=['revision'=>0,'source'=>'external','brand'=>'Studio','product_url'=>'https://example.com/item',
    'affiliate_url'=>'https://example.com/shop','category'=>'shirt','status'=>'active','ppr'=>'0.25','ppc'=>'0.10'];
$a=vp3_ad_save($db,1,['id'=>ad_id(),'product'=>'Campaign A','daily_cap'=>'0.25','lifetime_cap'=>'','budget_version'=>0]+$sample,$photo);
$b=vp3_ad_save($db,1,['id'=>ad_id(),'product'=>'Campaign B','keywords'=>'navy, striped']+$sample,$photo);
ad_query($db,'UPDATE vp3_ad_budgets SET day_start=?,day_spent=25,spent=25 WHERE campaign=?',[ad_utc_day(time()),$a]);
ad_query($db,'UPDATE vp3_ad_wallets SET balance=5 WHERE brand=1');
$deposit=ad_id();
ad_query($db,'INSERT INTO vp3_ad_deposits(id,brand,amount,live,created_at) VALUES(?,1,100,1,?)',[$deposit,time()]);
$object=['metadata'=>['vp3_kind'=>'advertising_funds','vp3_brand'=>'1','vp3_deposit'=>$deposit],'client_reference_id'=>$deposit,
    'payment_intent'=>'pi_recovery','id'=>'cs_recovery','currency'=>'usd','amount_total'=>100,'mode'=>'payment','payment_status'=>'paid','livemode'=>true];
$event=['type'=>'checkout.session.completed','livemode'=>true,'data'=>['object'=>$object]];
$secret='whsec_recovery_fixture';putenv('STRIPE_WEBHOOK_SECRET='.$secret);
$raw=json_encode($event);$time=time();$sig='t='.$time.',v1='.hash_hmac('sha256',$time.'.'.$raw,$secret);
checkReceipt(billing_stripe_verify_webhook($raw,$sig),'fixture confirmation signature');
ad_topup_event($db,$event);ad_topup_event($db,$event);
checkReceipt(ad_recovery_announce($db,$owner,17,42,$time)===1 && ad_recovery_announce($db,$owner,17,43,$time)===0,'one private message per confirmed top-up across Chats');
$row=ad_row($db,"SELECT * FROM chat_messages WHERE context_json LIKE '%advertising_recovery%'");
$read=static fn()=>vp3_coordination_chat_history_v1($db,$owner,17,42,[$row])[0];
$card=static fn($message)=>json_decode($message['context_json'],true)['ad_recovery_card'];
$before=$read();$initial=$card($before);
$byId=array_column($initial['campaigns'],null,'id');
checkReceipt($initial['balance']==='Balance after top-up: $1.05' && $byId[$a]['actions'][0]['anchor']==='daily_cap'
    && $byId[$b]['status']==='Ready for a matching try-on' && $initial['delivery']===null,'funded summary and owner actions');
$live=vp3_ad_live($db,'ad-'.$b.'-1');
$deliver=static fn($shopper,$public=false,$prepare=false)=>ad_tx($db,fn()=>ad_record_delivery($db,$live,
    ['owner_user_id'=>$shopper,'generation_id'=>ad_id()],['advertising_keywords'=>['navy striped shirts','private-observation']],true,$public,$prepare));
$deliver(1);$deliver(2,true);$deliver(2,false,true);
checkReceipt($card($read())['delivery']===null,'owner, public affiliate and preflight activity cannot confirm shopper delivery');
$db->beginTransaction();$deliver(2);$db->rollBack();
checkReceipt($card($read())['delivery']===null,'rolled back placement leaves the recovery waiting');
$originalDelivery=$deliver(2);
$after=$read();
checkReceipt($card($after)['delivery']==='First ad delivered after funding · Campaign B · $0.25 charged · Balance after delivery: $0.80','first actual charge and resulting balance');
$deliver(2);ad_topup_event($db,$event);
checkReceipt($read()===$after && ad_recovery_announce($db,$owner,17,42,$time)===0,'later render and replay preserve original card and first receipt');
ad_budget_save($db,1,$a,['budget_version'=>1,'daily_cap'=>'','lifetime_cap'=>'']);
$cleared=$read();$updated=array_column($card($cleared)['campaigns'],null,'id')[$a];
checkReceipt($updated['at_funding']==='Daily limit'&&$updated['actions']===[],'resolved blocker clears while preserving funding history');
$wrong=vp3_coordination_chat_history_v1($db,['id'=>2,'is_active'=>1],17,42,[$row])[0];
checkReceipt($wrong['context_json']==='{}'&&vp3_coordination_chat_history_v1($db,$owner,17,43,[$row])[0]['context_json']==='{}','foreign account and conversation denied');
ad_query($db,'UPDATE chat_conversations SET is_shared=1 WHERE id=42');
$hidden=$read();
checkReceipt($hidden['context_json']==='{}'&&!str_contains($hidden['message'],'$'),'shared conversation removes the financial projection');
try {
    ad_recovery_delivery_details($db,$owner,$deposit);
    throw new RuntimeException('shared conversation reopened receipt');
} catch (Vp3PrivateOwnerChatExceptionV1) {}
try {
    ad_recovery_delivery_details($db,['id'=>2,'is_active'=>1],$deposit);
    throw new RuntimeException('foreign account reopened receipt');
} catch (DomainException $error) { checkReceipt($error->getCode()===404,'foreign delivery is undiscoverable'); }
ad_query($db,'UPDATE chat_conversations SET is_shared=0 WHERE id=42');
$details=static fn()=>ad_tx($db,fn()=>ad_recovery_delivery_details($db,$owner,$deposit));
$first=$details();
checkReceipt($first['personalized']&&$first['revision']===1&&$first['charge']===25&&$first['clicks']===0
    && $first['keywords']===['shirt','navy','striped']&&!str_contains(json_encode($first),'private-observation'),
    'only original brand keyword matches are disclosed');
vp3_ad_save($db,1,['id'=>$b,'revision'=>1,'product'=>'Different creative','keywords'=>'red','ppr'=>'0.70']+$sample,
    file_get_contents(__DIR__.'/fixtures/advertising-espresso.jpg'));
ad_save_offer($db,2,$originalDelivery['id']);
ad_visit($db,2,$originalDelivery['id'],true);
ad_confirm_external_purchase($db,1,$originalDelivery['id'],'test-order');
ad_confirm_external_purchase($db,1,$originalDelivery['id'],'test-order');
ad_conversion($db,1,$originalDelivery['id'],'test-order',100,false);
$updated=$details();
checkReceipt($updated['revision']===1&&$updated['archived']&&$updated['product']==='Campaign B'&&$updated['charge']===25
    && $updated['saves']===1&&$updated['clicks']===1&&$updated['click_spend']===10&&$updated['orders']===1,
    'old offer click, save and deduplicated order follow exact personalized placement after republish');
$fresh=vp3_ad_live($db,'ad-'.$b.'-2');
ad_query($db,'UPDATE vp3_ad_wallets SET balance=1000 WHERE brand=1');
$other=ad_tx($db,fn()=>ad_record_delivery($db,$fresh,['owner_user_id'=>2,'generation_id'=>ad_id()],[],false));
$history=ad_campaign_deliveries($db,1,$b);
$renderId=static fn($placement)=>hash('sha256',json_encode([$b,'render',$placement]));
$byRender=array_column($history['rows'],null,'id');
$old=$byRender[$renderId($originalDelivery['id'])];$new=$byRender[$renderId($other['id'])];
checkReceipt(count($byRender)===4&&(int)$old['gross']===25&&(int)$old['orders']===1&&$old['considered_at']!==null
    && (int)$new['gross']===70&&(int)$new['orders']===0&&$new['considered_at']===null,'history separates original purchase and both render charges');
checkReceipt($card($after)['delivery_campaign']===$b&&ad_render_details($db,1,$new['id'])['revision']===2,'history links resolve the delivered campaign and exact revision');
try{ad_render_details($db,2,$old['id']);throw new RuntimeException('foreign render readable');}catch(DomainException $e){checkReceipt($e->getCode()===404,'foreign render denied');}
ad_visit($db,2,$other['id'],true);
ad_confirm_external_purchase($db,1,$other['id'],'unrelated-order');
checkReceipt($details()===$updated,'other placements cannot contribute outcomes');
ad_query($db,'DELETE FROM vp3_ad_published_revisions WHERE campaign=? AND revision=1',[$b]);
checkReceipt(!$details()['archived']&&$details()['keywords']===[]&&$details()['orders']===1,'missing historical artwork never falls back to current creative');
// Affiliate visits alone are not ad deliveries. Equal timestamps must paginate without losses or duplicates.
ad_tx($db,fn()=>ad_record_delivery($db,$fresh,['owner_user_id'=>2,'generation_id'=>ad_id()],[],false,true));
checkReceipt(count(ad_campaign_deliveries($db,1,$b)['rows'])===4,'public link excluded');
ad_query($db,'UPDATE vp3_ad_wallets SET balance=10000 WHERE brand=1');
for($i=0;$i<26;$i++)ad_tx($db,fn()=>ad_record_delivery($db,$fresh,['owner_user_id'=>2,'generation_id'=>ad_id()],[],false));
ad_query($db,"UPDATE vp3_ad_events SET created_at=? WHERE campaign=? AND kind='render'",[$time,$b]);
$firstPage=ad_campaign_deliveries($db,1,$b);$nextPage=ad_campaign_deliveries($db,1,$b,$firstPage['next']);
checkReceipt(count($firstPage['rows'])===25&&count($nextPage['rows'])===5&&$nextPage['next']===null
    && count(array_unique(array_column(array_merge($firstPage['rows'],$nextPage['rows']),'id')))===30,'stable pagination across same-second renders');
echo json_encode(compact('before','after','cleared','hidden'),JSON_THROW_ON_ERROR);
