<?php
declare(strict_types=1);

// This router runs only against the disposable SQLite database selected by the
// browser test. All Stripe traffic terminates in the local provider fixture.
$root=dirname(__DIR__,2);
$dbPath=(string)getenv('VP3_HARDWARE_STORE_TEST_DB');
if($dbPath===''){http_response_code(500);exit('Missing isolated store fixture database.');}
$config=['site'=>['base_url'=>'https://vp3.example.test'],'billing'=>['provider'=>'stripe','currency'=>'usd','stripe'=>['secret_key'=>'sk_test_vp3_hardware_fixture']],
    'hardware_store'=>['stripe_webhook_secret'=>'whsec_vp3_hardware_fixture']];
function setting(string $key,mixed $default=null):mixed{return str_starts_with($key,'vp3_hardware_')&&($_COOKIE['hardware_store_disabled']??'')==='1'?'0':$default;}
function has_permission(string $key,?array $user=null,bool $currentRead=false):bool{return in_array($key,['account.access','chat.access'],true)||($key==='admin.access'&&($user['role']??'')==='admin');}
function subscription_is_internal_admin(array $user):bool{return ($user['role']??'')==='admin';}
function user_has_role(string $role,?array $user=null):bool{return ($user['role']??'')===$role;}
function vp3_participant_scope_v1():?array{return null;}
function e(mixed $value):string{return htmlspecialchars((string)$value,ENT_QUOTES,'UTF-8');}
function url(string $path):string{return $path;}
function csrf_token():string{return 'fixture-store-token-'.(int)($_COOKIE['hardware_store_owner']??2);}
function site_config(string $key,mixed $default=null):mixed{return $GLOBALS['config']['site'][$key]??$default;}
function billing_stripe_secret_key():string{return (string)$GLOBALS['config']['billing']['stripe']['secret_key'];}
function billing_stripe_configured():bool{return true;}
function billing_absolute_url(string $path):string{return 'https://vp3.example.test'.$path;}
function billing_public_origin():string{return 'https://vp3.example.test';}
function billing_stripe_request(string $method,string $path,array $params=[],string $idempotencyKey=''):array
{
    $file=$GLOBALS['dbPath'].'.provider.json';
    $state=is_file($file)?json_decode((string)file_get_contents($file),true,32,JSON_THROW_ON_ERROR):['sessions'=>[],'keys'=>[],'calls'=>[]];
    $state['calls'][]=['method'=>$method,'path'=>$path,'key'=>$idempotencyKey,'params'=>$params];
    $path=ltrim($path,'/');
    if($method==='POST'&&$path==='checkout/sessions'){
        if(isset($state['keys'][$idempotencyKey]))$id=$state['keys'][$idempotencyKey];
        else{
            $id='cs_test_'.substr(hash('sha256',$idempotencyKey),0,28);$subtotal=0;$items=[];
            foreach($params['line_items']??[] as $i=>$item){
                $price=$item['price_data'];$quantity=(int)$item['quantity'];$amount=(int)$price['unit_amount']*$quantity;$subtotal+=$amount;
                $items[]=['id'=>'li_fixture_'.$i,'object'=>'item','quantity'=>$quantity,'currency'=>$price['currency'],'description'=>$price['product_data']['name'],
                    'amount_subtotal'=>$amount,'amount_total'=>$amount,'amount_tax'=>0,'amount_discount'=>0,
                    'price'=>['id'=>'price_fixture_'.$i,'currency'=>$price['currency'],'unit_amount'=>$price['unit_amount'],'product'=>['id'=>'prod_fixture_'.$i]+$price['product_data']]];
            }
            $shipping=(int)($params['shipping_options'][0]['shipping_rate_data']['fixed_amount']['amount']??0);
            $state['sessions'][$id]=['id'=>$id,'object'=>'checkout.session','url'=>'https://checkout.stripe.com/c/pay/'.$id,'mode'=>'payment','status'=>'open','payment_status'=>'unpaid','livemode'=>false,
                'currency'=>$items[0]['currency']??'usd','metadata'=>$params['metadata']??[],'client_reference_id'=>$params['client_reference_id']??'',
                'amount_subtotal'=>$subtotal,'amount_total'=>$subtotal+$shipping,'total_details'=>['amount_shipping'=>$shipping,'amount_tax'=>0,'amount_discount'=>0],
                'shipping_cost'=>['amount_subtotal'=>$shipping,'amount_total'=>$shipping,'amount_tax'=>0,'shipping_rate'=>'shr_fixture'],
                'shipping_details'=>['name'=>'Fixture Buyer','address'=>['line1'=>'120 Test Lane','line2'=>'','city'=>'Phoenix','state'=>'AZ','postal_code'=>'85020','country'=>'US']],
                'customer_details'=>['email'=>$params['customer_email']??'buyer@example.test'],
                'automatic_tax'=>['enabled'=>($params['automatic_tax']['enabled']??false)===true,'status'=>($params['automatic_tax']['enabled']??false)?'complete':null],
                'expires_at'=>$params['expires_at']??time()+1800,'payment_intent'=>null,'_items'=>$items];
            $state['keys'][$idempotencyKey]=$id;
        }
        $result=$state['sessions'][$id];
    }elseif($method==='GET'&&preg_match('#^checkout/sessions/(cs_test_[a-f0-9]+)(/line_items)?$#',$path,$matches)){
        $result=$state['sessions'][$matches[1]]??throw new RuntimeException('Unknown fixture session.');
        if(!empty($matches[2]))$result=['object'=>'list','data'=>$result['_items'],'has_more'=>false];
    }else throw new RuntimeException('Unexpected fixture provider request: '.$method.' '.$path);
    file_put_contents($file,json_encode($state,JSON_THROW_ON_ERROR));unset($result['_items']);return $result;
}

require_once $root.'/includes/hardware-builds-v1.php';
require_once $root.'/includes/hardware-builds-chat-v1.php';
require_once $root.'/includes/hardware-store-v1.php';
require_once $root.'/includes/hardware-store-payments-v1.php';
require_once $root.'/includes/hardware-store-chat-v1.php';
if(defined('VP3_HARDWARE_OWNED_BROWSER_FIXTURE')){
    require_once $root.'/includes/hardware-owned-v1.php';
    require_once $root.'/includes/hardware-owned-chat-v1.php';
    require_once __DIR__.'/hardware-owned-data-v1.php';
}
$pdo=new PDO('sqlite:'.$dbPath,null,null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
$pdo->exec('PRAGMA foreign_keys=ON');
function db():PDO{return $GLOBALS['pdo'];}
function fixture_store_user(int $id):?array
{
    $q=db()->prepare('SELECT * FROM users WHERE id=?');$q->execute([$id]);$row=$q->fetch(PDO::FETCH_ASSOC);return $row?:null;
}
if(!vp3_hardware_store_ready_v1($pdo)){
    $pdo->exec('CREATE TABLE IF NOT EXISTS users(id INT UNSIGNED PRIMARY KEY,is_active SMALLINT NOT NULL,role VARCHAR(20),email VARCHAR(255),display_name VARCHAR(100))');
    $pdo->exec("INSERT OR IGNORE INTO users VALUES(1,1,'admin','admin@example.test','Store Admin'),(2,1,'user','buyer@example.test','Fixture Buyer'),(3,1,'user','other@example.test','Other Buyer')");
    vp3_hardware_builds_install_v1($pdo);vp3_hardware_store_install_v1($pdo);vp3_hardware_store_payment_install_v1($pdo);
    $admin=fixture_store_user(1);$settings=vp3_hardware_store_settings_v1($pdo);
    vp3_hardware_store_request_v1($pdo,$admin,['owner_id'=>1,'action'=>'settings_save','expected_revision'=>$settings['revision'],'settings'=>[
        'checkout_enabled'=>true,'currency'=>'usd','allowed_countries'=>['US'],'shipping_cents'=>700,'tax_mode'=>'no_tax','terms'=>'Fixture terms: one test shipment; no real sale.']]);
    // The production installer keeps researched records private. Publish its
    // components only in this disposable fixture, before any kit may refer to
    // them publicly. Supplier prices never become owned stock or retail prices.
    foreach(vp3_hardware_store_catalog_v1($pdo,true) as $component){
        if($component['kind']==='kit')continue;
        $input=array_intersect_key($component,array_flip(['id','sku','kind','kit_id','title','description','status','availability','price_cents','stock_on_hand','bom','lead_time','ready','hardware_revision','image_url']));
        $input=array_replace($input,['status'=>'published','availability'=>'quote','price_cents'=>null,'stock_on_hand'=>null,'ready'=>false]);
        vp3_hardware_store_request_v1($pdo,$admin,['owner_id'=>1,'action'=>'product_save','expected_revision'=>$component['revision'],'product'=>$input]);
    }
    $products=[
        ['id'=>'c1000000-0000-4000-8000-000000000001','sku'=>'VP3-FIXTURE-CONTROL','kind'=>'accessory','kit_id'=>null,'title'=>'VP3 Control Module','description'=>'A stocked test component.','status'=>'published','availability'=>'in_stock','price_cents'=>4995,'stock_on_hand'=>8,'bom'=>[],'lead_time'=>'Ships after review','ready'=>true,
            'hardware_revision'=>'FIXTURE-1','details'=>['manufacturer'=>'Fixture Instruments','mpn'=>'FIX-CONTROL-01','hardware_catalog_ref'=>'fixture-control-module',
                'specs'=>[['name'=>'Supply voltage','value'=>'5 V DC'],['name'=>'Literal specification','value'=>'<img src=x onerror=alert(1)>']],
                'sources'=>[['label'=>'Fixture technical reference','url'=>'https://docs.example.test/control-module']],
                'supplier_offers'=>[['supplier'=>'Fixture procurement private','sku'=>'SUP-CONTROL-01','url'=>'https://supplier.example.test/private-control',
                    'currency'=>'usd','unit_price_cents'=>1299,'availability'=>'in_stock','stock_quantity'=>999,'checked_at'=>'2026-12-01','notes'=>'Private purchasing reference; not retail inventory.','evidence'=>'page']],
                'notes'=>'Documented test component; no live procurement.']],
        ['id'=>'c1000000-0000-4000-8000-000000000002','sku'=>'VP3-FIXTURE-DESK','kind'=>'manufactured','kit_id'=>null,'title'=>'VP3 Future Desk','description'=>'Manufactured product quote fixture.','status'=>'published','availability'=>'quote','price_cents'=>null,'stock_on_hand'=>null,'bom'=>[],'lead_time'=>'Quoted individually','ready'=>false],
        ['id'=>'c1000000-0000-4000-8000-000000000003','sku'=>'VP3-FIXTURE-PRIVATE','kind'=>'accessory','kit_id'=>null,'title'=>'Private Draft <img src=x onerror=alert(1)>','description'=>'Must stay private.','status'=>'draft','availability'=>'quote','price_cents'=>null,'stock_on_hand'=>null,'bom'=>[],'lead_time'=>'','ready'=>false],
    ];
    foreach($products as $product)vp3_hardware_store_request_v1($pdo,$admin,['owner_id'=>1,'action'=>'product_save','expected_revision'=>0,'product'=>$product]);
    // Publish the installer's canonical kit records only in this disposable
    // fixture. Production installation still leaves both kits as unpriced drafts.
    foreach(vp3_hardware_store_catalog_v1($pdo,true) as $product){
        if($product['kind']!=='kit')continue;
        $audio=$product['kit_id']==='audio-starter-v1';
        $input=array_intersect_key($product,array_flip(['id','sku','kind','kit_id','title','description','status','availability','price_cents','stock_on_hand','bom','lead_time','ready','hardware_revision','image_url']));
        $input=array_replace($input,['sku'=>$audio?'VP3-FIXTURE-KIT-AUDIO':'VP3-FIXTURE-KIT-SCREEN',
            'description'=>'Test listing only. Standard kit contents with no installation service.',
            'status'=>'published','availability'=>'in_stock','price_cents'=>$audio?14900:24900,
            'stock_on_hand'=>$audio?12:6,'lead_time'=>'Test shipment after review','ready'=>true]);
        vp3_hardware_store_request_v1($pdo,$admin,['owner_id'=>1,'action'=>'product_save','expected_revision'=>$product['revision'],'product'=>$input]);
    }
}
$path=parse_url($_SERVER['REQUEST_URI'],PHP_URL_PATH);
if($path==='/shop.php'){
    require_once $root.'/includes/hardware-storefront-v6.php';
    vp3_shop_page_v6($pdo,fixture_store_user((int)($_COOKIE['hardware_store_owner']??0)));return true;
}

if(defined('VP3_HARDWARE_OWNED_BROWSER_FIXTURE')){
    fixture_owned_initialize($pdo);
    if($path==='/fixture/hardware-owned-control'){fixture_owned_control($pdo);return;}
}
if(defined('VP3_HARDWARE_DEVICE_BROWSER_FIXTURE')){
    require_once $root.'/includes/hardware-device-http-v1.php';
    vp3_device_install_v1($pdo);
    $pdo->exec('CREATE TABLE IF NOT EXISTS chat_conversations(id INTEGER PRIMARY KEY,user_id INTEGER,user_agent_id INTEGER NULL,team_workspace_id INTEGER NULL,is_shared INTEGER DEFAULT 0)');
    $pdo->exec('INSERT OR IGNORE INTO chat_conversations(id,user_id) VALUES(42,2),(43,3)');
    $pdo->exec('CREATE TABLE IF NOT EXISTS chat_messages(id INTEGER PRIMARY KEY AUTOINCREMENT,conversation_id INTEGER,user_id INTEGER NULL,role TEXT,message TEXT,context_json TEXT)');
    if($path==='/fixture/device-control'){
        header('Content-Type: application/json');$owner=(int)($_COOKIE['hardware_store_owner']??2);
        $input=json_decode((string)file_get_contents('php://input'),true)?:[];
        if(($input['action']??'')==='stale')$pdo->prepare('UPDATE vp3_connected_devices_v1 SET last_seen_at=?,report_at=? WHERE id=? AND owner_user_id=?')->execute([time()-100,time()-100,$input['id']??'',$owner]);
        if(($input['action']??'')==='report_stale')$pdo->prepare('UPDATE vp3_connected_devices_v1 SET report_at=? WHERE id=? AND owner_user_id=?')->execute([time()-100,$input['id']??'',$owner]);
        $q=$pdo->prepare('SELECT m.* FROM chat_messages m JOIN chat_conversations c ON c.id=m.conversation_id WHERE c.user_id=? ORDER BY m.id');$q->execute([$owner]);
        echo json_encode(['messages'=>$q->fetchAll(PDO::FETCH_ASSOC)]);return;
    }
}
// Optional Builder diagnostics also run in the plain Store fixture. Keep their
// unavailable-schema response inside this disposable service, not app bootstrap.
if(in_array($path,['/api/hardware-owned-devices-v1.php','/api/device-link-v1.php'],true)){
    require_once $root.'/includes/hardware-device-http-v1.php';header('Content-Type: application/json');header('Cache-Control: private, no-store');
    try{
        $owner=(int)($_COOKIE['hardware_store_owner']??2);$actor=fixture_store_user($owner);
        $auth=(string)($_SERVER['HTTP_AUTHORIZATION']??'');$credential=str_starts_with($auth,'Bearer ')?substr($auth,7):'';
        $plane=$path==='/api/device-link-v1.php'?'device':'owner';
        $bound=($_SERVER['HTTP_X_VP3_WORKING_ATTENTION']??'')==='fixture-store-binding-'.$owner;
        $result=vp3_device_http_v1($pdo,$plane,$_SERVER['REQUEST_METHOD'],(string)file_get_contents('php://input'),$actor,'fixture-store-token-'.$owner,$bound,true,$credential,(string)($_SERVER['HTTP_X_VP3_DEVICE_SESSION']??''),'127.0.0.1');
        echo json_encode(['ok'=>true]+$result,JSON_THROW_ON_ERROR);
    }catch(Throwable $error){$failure=vp3_device_error_v1($error);http_response_code($failure['status']);echo json_encode($failure['body']);}
    return;
}
if($path==='/api/hardware-store-v1.php'||$path==='/api/hardware-builds-v1.php'||(defined('VP3_HARDWARE_OWNED_BROWSER_FIXTURE')&&$path==='/api/hardware-owned-v1.php')){
    header('Content-Type: application/json');header('Cache-Control: no-store');
    try{
        $owner=(int)($_COOKIE['hardware_store_owner']??2);$user=fixture_store_user($owner);
        $bound=!isset($_SERVER['HTTP_X_VP3_WORKING_ATTENTION'])||$_SERVER['HTTP_X_VP3_WORKING_ATTENTION']==='fixture-store-binding-'.$owner;
        $handler=match($path){'/api/hardware-store-v1.php'=>'vp3_hardware_store_http_request_v1','/api/hardware-owned-v1.php'=>'vp3_hardware_owned_http_request_v1',default=>'vp3_hardware_http_request_v1'};
        $result=$handler($pdo,$user,$_SERVER['REQUEST_METHOD'],(string)file_get_contents('php://input'),'fixture-store-token-'.$owner,$bound);
        echo json_encode(['ok'=>true]+$result,JSON_THROW_ON_ERROR);
    }catch(Throwable $error){$status=$error instanceof InvalidArgumentException||$error instanceof JsonException?422:($error->getCode()?:503);http_response_code($status);echo json_encode(['ok'=>false,'error'=>$error->getMessage()]);}
    return;
}
if($path==='/fixture/chat-api'){
    if(defined('VP3_HARDWARE_DEVICE_BROWSER_FIXTURE')){
        $owner=(int)($_COOKIE['hardware_store_owner']??2);$input=json_decode((string)file_get_contents('php://input'),true)?:[];
        $conversation=$owner===2?42:43;
        $q=$pdo->prepare('SELECT m.* FROM chat_messages m JOIN chat_conversations c ON c.id=m.conversation_id WHERE c.user_id=? AND m.conversation_id=? AND m.id>? ORDER BY m.id');
        $q->execute([$owner,$conversation,(int)($input['after_id']??0)]);
        header('Content-Type: application/json');echo json_encode(['ok'=>true,'conversation_id'=>$conversation,'agent_id'=>0,'conversations'=>[],'updates'=>[],'messages'=>$q->fetchAll(PDO::FETCH_ASSOC),'settings'=>[],'answer'=>'Hardware conversation is ready.']);return;
    }
    header('Content-Type: application/json');echo json_encode(['ok'=>true,'conversation_id'=>42,'agent_id'=>0,'conversations'=>[],'updates'=>[],'messages'=>[],'settings'=>[],'answer'=>'Hardware conversation is ready.']);return;
}
if($path!=='/fixture/hardware-store'&&!(defined('VP3_HARDWARE_OWNED_BROWSER_FIXTURE')&&$path==='/fixture/hardware-owned'))return false;
$owner=isset($_GET['owner'])?(int)$_GET['owner']:(int)($_COOKIE['hardware_store_owner']??2);
setcookie('hardware_store_owner',(string)$owner,['path'=>'/']);$_COOKIE['hardware_store_owner']=(string)$owner;
$disabled=($_GET['disabled']??'')==='1';setcookie('hardware_store_disabled',$disabled?'1':'0',['path'=>'/']);$_COOKIE['hardware_store_disabled']=$disabled?'1':'0';
$user=fixture_store_user($owner)??['id'=>0,'role'=>'user','is_active'=>0];
?><!doctype html>
<html><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>VP3 Store journey</title>
<link rel="stylesheet" href="/chat.css"><link rel="stylesheet" href="/agent-orb.css"><link rel="stylesheet" href="/agent-orb-particles.css"><style>body{margin:0}.chat-sidebar a{display:block;margin:12px}.chat-app{grid-template-columns:180px minmax(0,1fr)}@media(max-width:820px){.chat-app{grid-template-columns:minmax(0,1fr)}.chat-sidebar{display:none}}</style>
</head><body><div class="chat-app"><aside class="chat-sidebar"><button id="newChatButton">New Chat</button><div id="chatHistory"></div><a href="/chat.php?hardware_builds=1" data-hardware-builds-open>Hardware Builds</a><a href="/chat.php?hardware_store=1" data-hardware-store-open>VP3 Store</a></aside>
<main class="chat-main"><header class="chat-topbar"><strong>VP3</strong></header><section class="chat-thread" id="chatThread"><div id="chatWelcome" hidden></div></section>
<div class="chat-composer-shell" id="chatComposerShell"><form class="chat-composer" id="chatForm"><textarea id="chatInput" rows="1" maxlength="6000" placeholder="Message your VP3 Agent…" aria-label="Chat message"></textarea><button class="chat-voice-button" id="chatVoiceButton" type="button" aria-label="Start voice conversation" aria-pressed="false">◉</button><button id="sendChatButton" type="submit" aria-label="Send message">↑</button></form></div></main></div>
<script>window.STONEFELLOW_CHAT={userId:<?= $owner ?>,agentId:0,endpoint:'/fixture/chat-api',csrf:'fixture-store-token-<?= $owner ?>',initialView:'chat',initialConversationId:42,workingAttentionBinding:'fixture-store-binding-<?= $owner ?>'};</script>
<?= vp3_hardware_chat_runtime_v1($user,0,'fixture-store-binding-'.$owner) ?>
<?= vp3_hardware_store_chat_runtime_v1($user,0,'fixture-store-binding-'.$owner) ?>
<?php if(defined('VP3_HARDWARE_OWNED_BROWSER_FIXTURE'))echo vp3_hardware_owned_chat_runtime_v1($user,0,'fixture-store-binding-'.$owner); ?>
<script>window.VP3_ORB_CONFIG={ownerKey:'<?= $owner ?>',agentId:0,chatUrl:'/chat.php',chatEndpoint:'/fixture/chat-api',csrf:'fixture-store-token-<?= $owner ?>'};window.STONEFELLOW_NOTIFICATION_CENTER={open(){},refresh(){},cancelSpeech(){}};window.StonefellowPremiumVoiceV122={};</script>
<script src="/chat.js"></script><script src="/agent-eyes-core.js"></script><script src="/agent-orb-adapter.js"></script><script src="/agent-orb.js"></script><script src="/agent-orb-particles.js"></script>
</body></html>
