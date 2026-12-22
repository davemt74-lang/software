<?php
declare(strict_types=1);
require_once dirname(__DIR__).'/includes/hardware-store-payments-v1.php';
require_once dirname(__DIR__).'/includes/ddd-connections-v1.php';
function url(string $path):string{return '/test'.$path;}
// Simulate sellable inventory using a dummy mode prefix. All payment traffic uses the local fixture.
$config=['site'=>['base_url'=>'https://vp3.example.test'],'billing'=>['stripe'=>['secret_key'=>'rk_live_mock_only']],
    'hardware_store'=>['stripe_webhook_secret'=>'whsec_hardware_unit']];
putenv('STRIPE_SECRET_KEY');putenv('VP3_HARDWARE_STRIPE_WEBHOOK_SECRET');
$sequence=1;
require __DIR__.'/fixtures/hardware-store-stripe-v4.php';

$dsn=getenv('VP3_TEST_MYSQL_DSN');
$pdo=$dsn?new PDO($dsn,getenv('VP3_TEST_MYSQL_USER'),getenv('VP3_TEST_MYSQL_PASS'),[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]):new PDO('sqlite::memory:',null,null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
$pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE,PDO::FETCH_ASSOC);
if($dsn){$pdo->setAttribute(PDO::ATTR_EMULATE_PREPARES,false);$database='hardware_store_'.bin2hex(random_bytes(6));$pdo->exec('CREATE DATABASE '.$database.' CHARACTER SET utf8mb4 COLLATE=utf8mb4_unicode_ci');register_shutdown_function(static fn()=>$pdo->exec('DROP DATABASE '.$database));$pdo->exec('USE '.$database);}else $pdo->exec('PRAGMA foreign_keys=ON');
$enabled=true;$participant=null;$checks=0;
function setting(string $key,mixed $default=null):mixed{if($key==='vp3_hardware_connected_enabled_v5')return $GLOBALS['productFlag']??$default;return $key==='vp3_hardware_store_enabled_v1'?($GLOBALS['enabled']?'1':'0'):$default;}
function has_permission(string $key,array $user):bool{return ($user['allow']??true)&&($key!=='admin.access'||($user['role']??'')==='admin');}
function subscription_is_internal_admin(?array $user=null):bool{return ($user['role']??'')==='admin';}
function vp3_participant_scope_v1():?array{return $GLOBALS['participant'];}
function hs_check(bool $ok,string $message):void{if(!$ok)throw new RuntimeException($message);$GLOBALS['checks']++;}
function hs_denied(int $code,callable $work,string $message):void{try{$work();}catch(Throwable $error){hs_check($error->getCode()===$code,$message.' ('.get_class($error).': '.$error->getMessage().')');return;}throw new RuntimeException($message.' was allowed.');}
function hs_id(int $n):string{return 'ab000000-0000-4000-8000-'.str_pad((string)$n,12,'0',STR_PAD_LEFT);}
function hs_call(array $user,string $action,array $data=[]):array{return vp3_hardware_store_request_v1($GLOBALS['pdo'],$user,['owner_id'=>(int)$user['id'],'action'=>$action]+$data);}
function hs_product(array $p,array $changes=[]):array{$keys=['id','sku','kind','kit_id','title','description','status','availability','price_cents','stock_on_hand','bom','lead_time','ready','hardware_revision','image_url','details','kit_items'];$input=array_intersect_key($p,array_flip($keys));return array_replace($input,$changes);}
function hs_draft():array{return ['name'=>'Audio bench build','configuration'=>['board'=>'lyrat','battery'=>'lipo','speaker'=>true,'lcd'=>false,'camera'=>false,'custom_name'=>'My device','custom_width_mm'=>null,'custom_depth_mm'=>null,'component_records'=>[],'custom_components'=>[]],'service_mode'=>'self_install','custom_sdk_request'=>'','homeserver_required'=>false,'homeserver_notes'=>''];}
$researchJson=file_get_contents(dirname(__DIR__).'/tools/research/hardware-store/catalog-v1.json');
$seedPhp=file_get_contents(dirname(__DIR__).'/includes/hardware-store-catalog-data-v1.php');
hs_check(preg_match("/<<<'VP3_HARDWARE_STORE_CATALOG_JSON_V1'\\n(.*?)\\nVP3_HARDWARE_STORE_CATALOG_JSON_V1,/s",$seedPhp,$embedded)===1&&rtrim($researchJson,"\n")===$embedded[1],'Generated protected seed preserves the editable research JSON exactly');
hs_check(vp3_hardware_store_seed_data_v2()===json_decode($researchJson,true,32,JSON_THROW_ON_ERROR),'Protected runtime seed and machine-readable research data stay synchronized');
$unguardedSeed=(static function():mixed{return require dirname(__DIR__).'/includes/hardware-store-catalog-data-v1.php';})();
hs_check($unguardedSeed===[]&&http_response_code()===404,'A direct include cannot read procurement seed data outside the internal loader scope');http_response_code(200);
hs_check(!is_file(dirname(__DIR__).'/assets/hardware-store/catalog-v1.json'),'Procurement seed is absent from the public assets path');
$pdo->exec('CREATE TABLE users(id INT UNSIGNED PRIMARY KEY,is_active SMALLINT NOT NULL,role VARCHAR(20) NOT NULL)');$pdo->exec("INSERT INTO users VALUES(1,1,'admin'),(2,1,'user'),(3,1,'user')");
$admin=['id'=>1,'is_active'=>1,'role'=>'admin'];$buyer=['id'=>2,'is_active'=>1,'role'=>'user'];$other=['id'=>3,'is_active'=>1,'role'=>'user'];
hs_check(!vp3_hardware_store_ready_v1($pdo),'Missing schema is unavailable');
hs_denied(503,fn()=>hs_call($buyer,'bootstrap'),'Reads do not install schema');
vp3_hardware_store_install_v1($pdo);vp3_hardware_store_install_v1($pdo);vp3_hardware_builds_install_v1($pdo);vp3_hardware_store_payment_install_v1($pdo);
hs_check(vp3_hardware_store_ready_v1($pdo),'Repeatable install succeeds');
hs_check((int)$pdo->query('SELECT COUNT(*) FROM users')->fetchColumn()===3,'Upgrade preserves users');
$boot=hs_call($buyer,'bootstrap');hs_check($boot['catalog']===[]&&$boot['cart']['revision']===0&&$boot['orders']===[],'Seeds remain private drafts with empty customer cart');
$adminBoot=hs_call($admin,'admin_bootstrap');hs_check(count(array_filter($adminBoot['catalog'],static fn(array $row):bool=>$row['kind']==='kit'))===2,'Two known hardware kits are seeded alongside any researched components');
foreach($adminBoot['catalog'] as $p)hs_check($p['price_cents']===null&&$p['stock_on_hand']===null&&!$p['ready']&&$p['availability']==='quote','Seed has no fabricated price, stock, or readiness');
hs_denied(403,fn()=>hs_call($buyer,'admin_bootstrap'),'Buyer cannot enter store administration');
hs_denied(403,fn()=>vp3_hardware_store_request_v1($pdo,$buyer,['owner_id'=>3,'action'=>'bootstrap']),'Caller owner ID is only an assertion');
hs_denied(0,fn()=>hs_call($buyer,'bootstrap',['price_cents'=>1]),'Unknown request fields rejected');
$raw=vp3_hardware_store_json_v1(['owner_id'=>2,'action'=>'bootstrap','csrf_token'=>'session']);
hs_check(vp3_hardware_store_http_request_v1($pdo,$buyer,'POST',$raw,'session')['orders']===[],'HTTP boundary accepts current authenticated scope');
hs_denied(405,fn()=>vp3_hardware_store_http_request_v1($pdo,$buyer,'GET',$raw,'session'),'Read action still requires POST');
hs_denied(419,fn()=>vp3_hardware_store_http_request_v1($pdo,$buyer,'POST',$raw,'new'),'CSRF mismatch rejected');
hs_denied(403,fn()=>vp3_hardware_store_http_request_v1($pdo,$buyer,'POST',$raw,'session',false),'Stale workspace binding rejected');
$participant=['owner_user_id'=>2];hs_denied(403,fn()=>hs_call($buyer,'bootstrap'),'Participant cannot access owner orders');$participant=null;
$pdo->exec('UPDATE users SET is_active=0 WHERE id=2');hs_denied(403,fn()=>hs_call($buyer,'bootstrap'),'Live deactivation overrides session');$pdo->exec('UPDATE users SET is_active=1 WHERE id=2');
$pdo->exec("UPDATE users SET role='user' WHERE id=1");hs_denied(403,fn()=>hs_call($admin,'admin_bootstrap'),'Live admin revocation overrides session');$pdo->exec("UPDATE users SET role='admin' WHERE id=1");
$enabled=false;hs_denied(403,fn()=>hs_call($buyer,'bootstrap'),'Store feature gate enforced');$enabled=true;
$p=array_values(array_filter($adminBoot['catalog'],static fn(array $row):bool=>$row['kit_id']==='audio-starter-v1'))[0];
hs_denied(0,fn()=>hs_call($admin,'product_save',['expected_revision'=>1,'product'=>hs_product($p,['status'=>'published','availability'=>'in_stock'])]),'Unpriced unapproved stock cannot be published');
$componentInput=['id'=>hs_id(600),'sku'=>'VP3-COMPONENT-PARENT','kind'=>'accessory','kit_id'=>'','title'=>'Fixture board','description'=>'Canonical fixture only.','status'=>'published','availability'=>'quote','price_cents'=>null,'stock_on_hand'=>null,'bom'=>[],'lead_time'=>'','ready'=>false,'hardware_revision'=>'Board A','image_url'=>'',
    'details'=>['manufacturer'=>'Fixture maker','mpn'=>'BOARD-A','hardware_catalog_ref'=>'fixture.board.a','specs'=>[['name'=>'Power','value'=>'5 V USB']],'sources'=>[['label'=>'Technical reference','url'=>'https://manufacturer.example.test/board']],
        'supplier_offers'=>[['supplier'=>'Private fixture supplier','sku'=>'SUPPLIER-SECRET','url'=>'https://supplier.example.test/board','currency'=>'usd','unit_price_cents'=>321,'availability'=>'in_stock','stock_quantity'=>987,'checked_at'=>'2026-12-01','notes'=>'Procurement notes.','evidence'=>'search_index']],'notes'=>'Confirm connector polarity.']];
$component=hs_call($admin,'product_save',['expected_revision'=>0,'product'=>$componentInput])['product'];
$included=hs_call($admin,'product_save',['expected_revision'=>0,'product'=>array_replace($componentInput,['id'=>hs_id(601),'sku'=>'VP3-COMPONENT-INCLUDED','title'=>'Fixture included display','hardware_revision'=>'Display B','details'=>['manufacturer'=>'Fixture maker','mpn'=>'DISPLAY-B','hardware_catalog_ref'=>'fixture.display.b','specs'=>[['name'=>'Resolution','value'=>'480 × 272']],'sources'=>[],'notes'=>'Included in the board package.']])])['product'];
$kitRefs=[['product_id'=>$component['id'],'quantity'=>1,'included_with_product_id'=>null],['product_id'=>$included['id'],'quantity'=>2,'included_with_product_id'=>$component['id']]];
hs_denied(0,fn()=>hs_call($admin,'product_save',['expected_revision'=>1,'product'=>hs_product($p,['status'=>'published','availability'=>'in_stock','price_cents'=>12500,'stock_on_hand'=>5,'ready'=>true,'kit_items'=>[]])]),'Named BOM alone cannot publish a new checkout-ready kit');
$p=hs_call($admin,'product_save',['expected_revision'=>1,'product'=>hs_product($p,['status'=>'published','availability'=>'in_stock','price_cents'=>12500,'stock_on_hand'=>5,'ready'=>true,'hardware_revision'=>'Board 1.2 / kit A','image_url'=>'https://images.example.test/kit.png','kit_items'=>$kitRefs,'bom'=>[]])])['product'];
hs_check($p['revision']===2&&$p['available_quantity']===5,'Admin publishes deliberately priced stock');
$oldSettings=$pdo->query('SELECT data_json FROM vp3_hardware_store_settings_v1 WHERE id=1')->fetchColumn();
$changeSettings=$pdo->prepare('UPDATE vp3_hardware_store_settings_v1 SET data_json=? WHERE id=1');
foreach([false,true] as $isPublic){
    $changeSettings->execute([json_encode(['public_shop'=>$isPublic]+json_decode($oldSettings,true))]);
    $offers=vp3_ddd_products_v1($pdo,$buyer);
    $destination='/test/'.($isPublic?'shop.php?item=':'chat.php?hardware_store=1&hardware_item=');
    hs_check(in_array($destination.$p['id'],array_column($offers,'url'),true),'DDD links to the product in the configured storefront');
    hs_check(!str_contains(json_encode($offers),'Private fixture supplier'),'DDD omits private product details');
}
$changeSettings->execute([$oldSettings]);
hs_check($p['inventory_policy']==='prepacked_kit'&&$p['kit_contents_ready']&&count($p['kit_contents'])===2,'A kit resolves canonical published products even when loose products need quotes');
hs_check($component['price_cents']===null&&$component['stock_on_hand']===null&&$component['details']['supplier_offers'][0]['unit_price_cents']===321,'Supplier research never supplies VP3 retail price or owned stock');
hs_check($p['hardware_revision']==='Board 1.2 / kit A'&&$p['image_url']==='https://images.example.test/kit.png','Optional hardware revision and photo are explicit catalog data');
hs_denied(0,fn()=>hs_call($admin,'product_save',['expected_revision'=>2,'product'=>hs_product($p,['image_url'=>'https://user:secret@images.example.test/kit.png'])]),'Credential-bearing image URL rejected');
hs_denied(0,fn()=>hs_call($admin,'product_save',['expected_revision'=>2,'product'=>hs_product($p,['image_url'=>'javascript:alert(1)'])]),'Non-HTTPS product image rejected');
hs_denied(409,fn()=>hs_call($admin,'product_save',['expected_revision'=>1,'product'=>hs_product($p)]),'Stale catalog write rejected');
hs_denied(0,fn()=>hs_call($admin,'product_save',['expected_revision'=>2,'product'=>hs_product($p,['price_cents'=>12.50])]),'Floating money rejected');
hs_denied(403,fn()=>hs_call($buyer,'product_save',['expected_revision'=>2,'product'=>hs_product($p)]),'Customer cannot edit catalog');
$published=hs_call($buyer,'bootstrap')['catalog'];hs_check(count($published)===3,'Only the deliberately published kit and component listings are shown');
hs_check(!str_contains(vp3_hardware_store_json_v1($published),'supplier_offers')&&!str_contains(vp3_hardware_store_json_v1($published),'SUPPLIER-SECRET'),'Shopper catalog excludes private supplier costs and research offers');
$s=['checkout_enabled'=>true,'currency'=>'usd','allowed_countries'=>['US'],'shipping_cents'=>900,'tax_mode'=>'no_tax','terms'=>'Hardware only. Shipping and return terms reviewed before purchase.'];
hs_denied(0,fn()=>hs_call($admin,'settings_save',['expected_revision'=>1,'settings'=>array_replace($s,['tax_mode'=>'unconfigured'])]),'Unconfigured taxes cannot enable checkout');
$settings=hs_call($admin,'settings_save',['expected_revision'=>1,'settings'=>$s])['settings'];hs_check($settings['revision']===2,'Settings are revisioned');
$cart=hs_call($buyer,'cart_set',['expected_revision'=>0,'items'=>[['product_id'=>$p['id'],'quantity'=>2]]])['cart'];
hs_check($cart['revision']===1&&$cart['items'][0]['product']['price_cents']===12500,'Server resolves cart item price');
$cartBefore=vp3_hardware_store_cart_row_v1($pdo,(int)$buyer['id']);
$summary=hs_call($buyer,'cart_summary');
hs_check($summary['owner_id']===(int)$buyer['id']&&$summary['cart']===$cart&&$summary['currency']==='usd','Menu cart uses the exact owner-scoped Store cart and canonical prices');
$summaryHttp=vp3_hardware_store_http_request_v1($pdo,$buyer,'POST',json_encode(['action'=>'cart_summary','owner_id'=>(int)$buyer['id'],'csrf_token'=>'session'],JSON_THROW_ON_ERROR),'session');
hs_check($summaryHttp===$summary,'The menu cart read uses the real authenticated and CSRF-protected Store HTTP boundary');
hs_check(array_keys($summary)===['owner_id','cart','currency']&&vp3_hardware_store_cart_row_v1($pdo,(int)$buyer['id'])===$cartBefore,'Reading a menu cart makes no mutation and exposes no orders, shipping or payment settings');
hs_check(hs_call($other,'cart_summary')['cart']['items']===[],'Another account cannot read the buyer cart');
hs_denied(403,fn()=>vp3_hardware_store_request_v1($pdo,$buyer,['action'=>'cart_summary','owner_id'=>(int)$other['id']]),'Menu cart rejects a forged or changed account');
hs_denied(0,fn()=>hs_call($buyer,'cart_summary',['items'=>[]]),'A menu cart read cannot be used to edit its contents');
hs_check(array_column($cart['items'][0]['product']['kit_contents'],'quantity_total')===[2,4],'Cart itemization multiplies canonical component quantities by kit quantity');
hs_denied(0,fn()=>hs_call($buyer,'cart_set',['expected_revision'=>1,'items'=>[['product_id'=>$p['id'],'quantity'=>1,'price_cents'=>1]]]),'Client pricing rejected');
hs_denied(409,fn()=>hs_call($buyer,'cart_set',['expected_revision'=>0,'items'=>[]]),'Stale cart overwrite rejected');
hs_check(hs_call($other,'bootstrap')['cart']['items']===[],'Cart is owner scoped');
$ship=['name'=>'Buyer Example','line1'=>'1 Test Street','line2'=>'','city'=>'Phoenix','region'=>'AZ','postal_code'=>'85001','country'=>'US'];$email='buyer@example.test';
$review=hs_call($buyer,'cart_review',['shipping'=>$ship,'email'=>$email])['review'];
hs_check($review['can_checkout']&&$review['subtotal_cents']===25000&&$review['shipping_cents']===900&&$review['total_cents']===25900,'Totals are exact integer amounts from server catalog');
hs_check($review['items'][0]['kit_contents'][1]['included_with_product_id']===$component['id']&&$review['items'][0]['kit_contents'][1]['quantity_total']===4,'Review preserves included-child identity without adding a second retail charge');
hs_check(!isset($review['items'][0]['order_line_id'])&&$review['hash']===hs_call($buyer,'cart_review',['shipping'=>$ship,'email'=>$email])['review']['hash'],'Review hashes are deterministic before order-line IDs are assigned');
$config['billing']['stripe']['secret_key']='';hs_check(!hs_call($buyer,'cart_review',['shipping'=>$ship,'email'=>$email])['review']['can_checkout'],'Missing provider disables checkout');$config['billing']['stripe']['secret_key']='rk_live_mock_only';
hs_check(!hs_call($buyer,'cart_review',['shipping'=>array_replace($ship,['country'=>'CA']),'email'=>$email])['review']['can_checkout'],'Unsupported shipping destination needs quote');
$input=['request_id'=>hs_id(100),'cart_revision'=>1,'review_hash'=>$review['hash'],'shipping'=>$ship,'email'=>$email,'terms_accepted'=>true];
$p=hs_call($admin,'product_save',['expected_revision'=>2,'product'=>hs_product($p,['price_cents'=>12600])])['product'];
hs_denied(409,fn()=>vp3_hardware_store_prepare_order_v1($pdo,$buyer,$input),'Changed price invalidates earlier review');
$review=hs_call($buyer,'cart_review',['shipping'=>$ship,'email'=>$email])['review'];$input['review_hash']=$review['hash'];
$order=vp3_hardware_store_prepare_order_v1($pdo,$buyer,$input);
hs_check($order['payment_status']==='unpaid'&&$order['fulfillment_status']==='awaiting_payment','Order creation makes no payment claim');
hs_check((int)vp3_hardware_store_product_row_v1($pdo,$p['id'])['stock_reserved']===2,'Order reserves actual stock atomically');
$firstSnapshot=json_decode($order['snapshot_json'],true,40,JSON_THROW_ON_ERROR);
hs_check($firstSnapshot['items'][0]['order_line_id']===vp3_hardware_store_order_line_id_v2($order['id'],0),'Order receives one deterministic identity for each immutable line');
hs_check($firstSnapshot['items'][0]['kit_contents'][0]['hardware_catalog_ref']==='fixture.board.a'&&$firstSnapshot['items'][0]['kit_contents'][0]['notes']==='Confirm connector polarity.','Purchase freezes canonical hardware identity and technical caveats');
hs_check(!str_contains($order['snapshot_json'],'supplier_offers')&&!str_contains($order['snapshot_json'],'SUPPLIER-SECRET'),'Purchase snapshots contain no procurement offers');
hs_check(vp3_hardware_store_product_row_v1($pdo,$component['id'])['stock_on_hand']===null&&(int)vp3_hardware_store_product_row_v1($pdo,$component['id'])['stock_reserved']===0,'Prepacked kit reservation never reserves shared loose components');
hs_check(vp3_hardware_store_prepare_order_v1($pdo,$buyer,$input)['id']===$order['id'],'Lost create response retries same order');
hs_check(vp3_hardware_store_prepare_order_v1($pdo,$buyer,array_replace($input,['request_id'=>hs_id(199)]))['id']===$order['id'],'New client request UUID after reload still resumes the identical active order');
hs_check((int)vp3_hardware_store_product_row_v1($pdo,$p['id'])['stock_reserved']===2,'Retry does not reserve twice');
hs_denied(409,fn()=>vp3_hardware_store_prepare_order_v1($pdo,$buyer,array_replace($input,['email'=>'changed@example.test'])),'Idempotency request cannot change buyer details');
hs_denied(404,fn()=>hs_call($other,'order_get',['id'=>$order['id']]),'Another buyer cannot open order');
hs_denied(409,fn()=>hs_call($admin,'order_update',['id'=>$order['id'],'expected_revision'=>1,'fulfillment_status'=>'processing','note'=>'','tracking_number'=>'','tracking_url'=>'']),'Unpaid order cannot enter fulfillment');
hs_denied(409,fn()=>hs_call($admin,'product_save',['expected_revision'=>$p['revision'],'product'=>hs_product($p)]),'Stock reservation invalidates a stale inventory editor');
$p=vp3_hardware_store_product_view_v1(vp3_hardware_store_product_row_v1($pdo,$p['id']),true,$pdo);
hs_denied(409,fn()=>hs_call($admin,'product_save',['expected_revision'=>$p['revision'],'product'=>hs_product($p,['stock_on_hand'=>1])]),'Admin cannot reduce stock below reservations');
$p=hs_call($admin,'product_save',['expected_revision'=>$p['revision'],'product'=>hs_product($p,['title'=>'Updated title','price_cents'=>13000])])['product'];
$view=hs_call($buyer,'order_get',['id'=>$order['id']])['order'];hs_check($view['snapshot']['items'][0]['unit_price_cents']===12600&&$view['snapshot']['items'][0]['title']!=='Updated title','Order configuration and prices remain frozen');
hs_check($view['snapshot']['items'][0]['hardware_revision']==='Board 1.2 / kit A'&&$view['snapshot']['items'][0]['image_url']==='https://images.example.test/kit.png','Manufacturing revision and image persist in the order snapshot');
$purchasedDraft=$view['snapshot']['items'][0]['purchased_builder_draft'];
hs_check($view['snapshot']['items'][0]['kit_id']==='audio-starter-v1'&&$purchasedDraft===null, 'An edited kit composition requires reviewed Builder linking instead of a contradictory default profile');
hs_check(vp3_hardware_store_purchased_builder_draft_v2(['kind'=>'manufactured'],null)===null&&vp3_hardware_store_purchased_builder_draft_v2(['kind'=>'kit','kit_id'=>'unknown-kit'],null)===null,'Products without a known Builder profile remain explicit unsupported configurations');
$standardParts=[];foreach ([['espressif.lyrat-mini.1_2',1],['adafruit.2011',1],['adafruit.3351',1],['same-sky.cbl-ua-mub-10bp',2],['phihong.psaa05a-050ql6-r',1]] as $index=>[$ref,$qty])$standardParts[]=['product_id'=>hs_id(900+$index),'hardware_catalog_ref'=>$ref,'quantity_per_kit'=>$qty,'included_with_product_id'=>null];
$standardRow=['kind'=>'kit','kit_id'=>'audio-starter-v1'];$standardDraft=vp3_hardware_store_purchased_builder_draft_v2($standardRow,null,$standardParts);
hs_check($standardDraft['configuration']['board']==='lyrat'&&$standardDraft['configuration']['battery']==='lipo','Canonical direct kit purchases freeze their actual standard Builder profile');
hs_check($standardDraft['configuration']['component_records']===[]&&$standardDraft['service_mode']==='self_install'&&!$standardDraft['homeserver_required'], 'A purchased planning profile invents no installation reports or HomeServer permission');
$mismatchParts=$standardParts;$mismatchParts[0]['hardware_catalog_ref']='espressif.s31-korvo-1.1_1';
hs_check(vp3_hardware_store_purchased_builder_draft_v2($standardRow,null,$mismatchParts)===null,'A substituted board cannot silently become the former board in Hardware Builder');
$mismatchParts=$standardParts;$mismatchParts[2]['quantity_per_kit']=2;
hs_check(vp3_hardware_store_purchased_builder_draft_v2($standardRow,null,$mismatchParts)===null,'Changed component quantities require a reviewed configuration');
$mismatchParts=$standardParts;$mismatchParts[2]['included_with_product_id']=$mismatchParts[0]['product_id'];
hs_check(vp3_hardware_store_purchased_builder_draft_v2($standardRow,null,$mismatchParts)===null,'Changed included component relationships require a reviewed configuration');
$frozenCustom=hs_draft();$frozenCustom['name']='Purchased custom configuration';$frozenCustom['homeserver_notes']='Existing native gateway requirement';
hs_check(vp3_hardware_store_purchased_builder_draft_v2($standardRow,['draft'=>$frozenCustom],$standardParts)===vp3_hardware_draft_v1($frozenCustom),'A matching saved build purchase freezes the exact validated customer configuration');
hs_check(vp3_hardware_store_purchased_builder_draft_v2($standardRow,['draft'=>$frozenCustom],$mismatchParts)===null,'An attached build cannot bypass changed physical component composition');
vp3_hardware_store_atomic_v1($pdo,function()use($pdo,$order):void{vp3_hardware_store_release_stock_v1($pdo,$order,'verified_expiration');vp3_hardware_store_release_stock_v1($pdo,$order,'duplicate');});
hs_check((int)vp3_hardware_store_product_row_v1($pdo,$p['id'])['stock_reserved']===0&&(int)vp3_hardware_store_product_row_v1($pdo,$p['id'])['stock_on_hand']===5,'Duplicate expiration releases once without consuming inventory');
$review=hs_call($buyer,'cart_review',['shipping'=>$ship,'email'=>$email])['review'];$input['request_id']=hs_id(101);$input['review_hash']=$review['hash'];$paid=vp3_hardware_store_prepare_order_v1($pdo,$buyer,$input);
vp3_hardware_store_atomic_v1($pdo,function()use($pdo,$paid):void{vp3_hardware_store_consume_stock_v1($pdo,$paid);vp3_hardware_store_consume_stock_v1($pdo,$paid);$pdo->prepare("UPDATE vp3_hardware_store_orders_v1 SET payment_status='paid',paid_at=? WHERE id=?")->execute([time(),$paid['id']]);});
hs_check((int)vp3_hardware_store_product_row_v1($pdo,$p['id'])['stock_on_hand']===3&&(int)vp3_hardware_store_product_row_v1($pdo,$p['id'])['stock_reserved']===0,'Verified payment consumes reserved quantity once');
hs_check(vp3_hardware_store_product_row_v1($pdo,$component['id'])['stock_on_hand']===null&&(int)vp3_hardware_store_product_row_v1($pdo,$included['id'])['stock_reserved']===0,'Paid prepacked kits consume no loose component inventory');
$processed=hs_call($admin,'order_update',['id'=>$paid['id'],'expected_revision'=>1,'fulfillment_status'=>'processing','note'=>'Picking contents.','tracking_number'=>'','tracking_url'=>''])['order'];
hs_denied(409,fn()=>hs_call($admin,'order_update',['id'=>$paid['id'],'expected_revision'=>1,'fulfillment_status'=>'ready','note'=>'','tracking_number'=>'','tracking_url'=>'']),'Stale fulfillment write rejected');
hs_denied(0,fn()=>hs_call($admin,'order_update',['id'=>$paid['id'],'expected_revision'=>2,'fulfillment_status'=>'shipped','note'=>'','tracking_number'=>'','tracking_url'=>'']),'Shipping needs actual tracking');
$shipped=hs_call($admin,'order_update',['id'=>$paid['id'],'expected_revision'=>2,'fulfillment_status'=>'shipped','note'=>'Packed and handed to carrier.','tracking_number'=>'TEST123','tracking_url'=>'https://carrier.example.test/TEST123'])['order'];hs_check($shipped['fulfillment_status']==='shipped'&&count($shipped['timeline'])>=4,'Paid fulfillment has customer-visible audit history');
foreach(['sequence_first','sequence_second','sequence_third'] as $event)vp3_hardware_store_event_v1($pdo,$paid['id'],1,$event);
$pdo->prepare('UPDATE vp3_hardware_store_events_v1 SET created_at=? WHERE order_id=?')->execute([time(),$paid['id']]);
$timeline=hs_call($buyer,'order_get',['id'=>$paid['id']])['order']['timeline'];
hs_check(array_column(array_slice($timeline,-3),'type')===['sequence_first','sequence_second','sequence_third'],'Events with the same timestamp preserve their actual insertion order');
$build=vp3_hardware_save_v1($pdo,$buyer,hs_id(200),0,hs_draft());
$preview=hs_call($buyer,'build_preview',['build_id'=>$build['id'],'build_revision'=>1]);hs_check($preview['build']['kit_id']==='audio-starter-v1'&&!$preview['build']['sdk_installation_available'],'Saved build reference retains honest SDK capability');
hs_denied(404,fn()=>hs_call($other,'build_preview',['build_id'=>$build['id'],'build_revision'=>1]),'Build preview is owner scoped');
$assisted=hs_draft();$assisted['service_mode']='assisted_install';$assistedBuild=vp3_hardware_save_v1($pdo,$buyer,hs_id(201),0,$assisted);
hs_check(hs_call($buyer,'build_preview',['build_id'=>$assistedBuild['id'],'build_revision'=>1])['requires_quote'],'Unreleased assisted SDK installation is review-only');
$custom=hs_draft();$custom['custom_sdk_request']='Need a temperature sensor driver.';$build=vp3_hardware_save_v1($pdo,$buyer,hs_id(200),1,$custom);
$preview=hs_call($buyer,'build_preview',['build_id'=>$build['id'],'build_revision'=>2]);hs_check($preview['requires_quote'],'Custom SDK requirement always requires a review quote');
$quoteInput=['request_id'=>hs_id(300),'build_id'=>$build['id'],'build_revision'=>2,'email'=>$email,'note'=>'Please review availability and wiring.'];
$quote=hs_call($buyer,'quote_request',$quoteInput)['order'];hs_check($quote['kind']==='quote'&&$quote['payment_status']==='unpaid'&&$quote['snapshot']['quote_only'],'Custom quote does not invent amount or paid state');
hs_check(hs_call($buyer,'quote_request',$quoteInput)['order']['id']===$quote['id'],'Repeated quote request is idempotent');
hs_denied(409,fn()=>hs_call($buyer,'quote_request',array_replace($quoteInput,['request_id'=>hs_id(301),'build_revision'=>1])),'Stale build revision cannot become a quote');
hs_denied(409,fn()=>hs_call($buyer,'cart_set',['expected_revision'=>1,'items'=>[['product_id'=>$p['id'],'quantity'=>1,'build_id'=>$build['id'],'build_revision'=>2]]]),'Custom SDK build cannot bypass quote flow');
$quote=hs_call($admin,'order_update',['id'=>$quote['id'],'expected_revision'=>1,'fulfillment_status'=>'reviewing','note'=>'Checking board and accessory availability.','tracking_number'=>'','tracking_url'=>''])['order'];
hs_check($quote['fulfillment_status']==='reviewing'&&$quote['payment_status']==='unpaid','Admin quote review stays separate from payment');
hs_denied(0,fn()=>hs_call($admin,'order_update',['id'=>$quote['id'],'expected_revision'=>2,'fulfillment_status'=>'quoted','note'=>'','tracking_number'=>'','tracking_url'=>'']),'Quote response needs actual review note');
$manufactured=['id'=>hs_id(400),'sku'=>'VP3-DEVICE-TEST','kind'=>'manufactured','kit_id'=>'','title'=>'Manufactured fixture device','description'=>'Test fixture product only.','status'=>'published','availability'=>'in_stock','price_cents'=>750,'stock_on_hand'=>10,'bom'=>[['name'=>'Assembled fixture device','quantity'=>1]],'lead_time'=>'','ready'=>true,'hardware_revision'=>'Rev B','image_url'=>''];
$manufactured=hs_call($admin,'product_save',['expected_revision'=>0,'product'=>$manufactured])['product'];
hs_check($manufactured['kind']==='manufactured'&&$manufactured['revision']===1&&$manufactured['kit_id']==='','New manufactured product uses the same real catalog model');
$cart=hs_call($other,'cart_set',['expected_revision'=>0,'items'=>[['product_id'=>$p['id'],'quantity'=>1],['product_id'=>$manufactured['id'],'quantity'=>2]]])['cart'];
$r=hs_call($other,'cart_review',['shipping'=>$ship,'email'=>'other@example.test'])['review'];
hs_check(count($r['items'])===2&&$r['subtotal_cents']===14500&&$r['total_cents']===15400,'Multi-SKU cart correctly combines independent server-priced line totals');
$multi=vp3_hardware_store_prepare_order_v1($pdo,$other,['request_id'=>hs_id(401),'cart_revision'=>$cart['revision'],'review_hash'=>$r['hash'],'shipping'=>$ship,'email'=>'other@example.test','terms_accepted'=>true]);
hs_check(count(json_decode($multi['snapshot_json'],true)['items'])===2&&(int)vp3_hardware_store_product_row_v1($pdo,$manufactured['id'])['stock_reserved']===2,'One order freezes and reserves multiple SKU lines');
$cart=hs_call($other,'cart_set',['expected_revision'=>$cart['revision'],'items'=>[['product_id'=>$manufactured['id'],'quantity'=>1]]])['cart'];
foreach([402,403] as $requestNumber){$r=hs_call($other,'cart_review',['shipping'=>$ship,'email'=>'other@example.test'])['review'];vp3_hardware_store_prepare_order_v1($pdo,$other,['request_id'=>hs_id($requestNumber),'cart_revision'=>$cart['revision'],'review_hash'=>$r['hash'],'shipping'=>$ship,'email'=>'other@example.test','terms_accepted'=>true]);}
$r=hs_call($other,'cart_review',['shipping'=>$ship,'email'=>'other@example.test'])['review'];
hs_denied(409,fn()=>vp3_hardware_store_prepare_order_v1($pdo,$other,['request_id'=>hs_id(404),'cart_revision'=>$cart['revision'],'review_hash'=>$r['hash'],'shipping'=>$ship,'email'=>'other@example.test','terms_accepted'=>true]),'Account cannot accumulate more than three active stock reservations');

// The main VP3 Store and each Builder kit button use these same catalog rows.
$screen=array_values(array_filter($adminBoot['catalog'],static fn(array $row):bool=>$row['kit_id']==='screen-camera-starter-v1'))[0];
$buyerCart=hs_call($buyer,'bootstrap')['cart'];
hs_denied(409,fn()=>hs_call($buyer,'cart_set',['expected_revision'=>$buyerCart['revision'],'items'=>[['product_id'=>$screen['id'],'quantity'=>1]]]),'Guessing a draft kit product ID cannot add it to a cart');
$screen=hs_call($admin,'product_save',['expected_revision'=>$screen['revision'],'product'=>hs_product($screen,['status'=>'published','availability'=>'in_stock','price_cents'=>19000,'stock_on_hand'=>4,'ready'=>true,'hardware_revision'=>'Screen kit revision A','kit_items'=>$kitRefs])])['product'];
$public=hs_call($buyer,'bootstrap')['catalog'];$publicIds=array_column($public,'id');$publicKitIds=array_column(array_filter($public,static fn(array $row):bool=>$row['kind']==='kit'),'kit_id');
hs_check(in_array('audio-starter-v1',$publicKitIds,true)&&in_array('screen-camera-starter-v1',$publicKitIds,true)&&in_array($manufactured['id'],$publicIds,true),'Both standard kit types and manufactured products share the main published catalog');
$directItems=[['product_id'=>$p['id'],'quantity'=>1],['product_id'=>$screen['id'],'quantity'=>1],['product_id'=>$manufactured['id'],'quantity'=>1]];
$buyerCart=hs_call($buyer,'cart_set',['expected_revision'=>$buyerCart['revision'],'items'=>$directItems])['cart'];
hs_check(count($buyerCart['items'])===3&&array_column($buyerCart['items'],'build')===[null,null,null],'Direct standard kit and manufactured-product shopping needs no saved build');
$directReview=hs_call($buyer,'cart_review',['shipping'=>$ship,'email'=>$email])['review'];
hs_check($directReview['can_checkout']&&$directReview['subtotal_cents']===32750&&$directReview['total_cents']===33650,'Direct kit entry uses the canonical catalog prices and shared checkout calculation');
$publicById=array_column($public,null,'id');
foreach($buyerCart['items'] as $item)hs_check($item['product']['sku']===$publicById[$item['product_id']]['sku']&&$item['product']['price_cents']===$publicById[$item['product_id']]['price_cents']&&$item['product']['available_quantity']===$publicById[$item['product_id']]['available_quantity'],'Each entrypoint resolves one canonical SKU, price, and inventory balance');
$screen=hs_call($admin,'product_save',['expected_revision'=>$screen['revision'],'product'=>hs_product($screen,['status'=>'archived'])])['product'];
hs_denied(409,fn()=>hs_call($buyer,'cart_set',['expected_revision'=>$buyerCart['revision'],'items'=>$directItems]),'An archived kit cannot be added through a direct product reference');
hs_denied(409,fn()=>hs_call($buyer,'cart_review',['shipping'=>$ship,'email'=>$email]),'Archiving a kit already in the cart blocks checkout review');
$screen=hs_call($admin,'product_save',['expected_revision'=>$screen['revision'],'product'=>hs_product($screen,['status'=>'published'])])['product'];
$variant=hs_call($admin,'product_save',['expected_revision'=>0,'product'=>hs_product($p,['id'=>hs_id(500),'sku'=>'VP3-KIT-AUDIO-REV-B','title'=>'Audio starter revision B','price_cents'=>13900,'stock_on_hand'=>2,'hardware_revision'=>'Kit B'])])['product'];
hs_check($variant['kit_id']===$p['kit_id']&&$variant['id']!==$p['id'],'Separate canonical SKU variants may link to the same builder kit preset');
hs_denied(409,fn()=>hs_call($admin,'product_save',['expected_revision'=>0,'product'=>hs_product($variant,['id'=>hs_id(501)])]),'Variant discovery never weakens canonical SKU uniqueness');
$standard=vp3_hardware_save_v1($pdo,$buyer,hs_id(202),0,hs_draft());
$choices=hs_call($buyer,'build_preview',['build_id'=>$standard['id'],'build_revision'=>1]);
hs_check($choices['matched_product']===null&&$choices['requires_product_choice']&&!$choices['requires_quote']&&count($choices['matched_products'])===2,'Server does not silently choose between published kit variants');
$buyerCart=hs_call($buyer,'cart_set',['expected_revision'=>$buyerCart['revision'],'items'=>[['product_id'=>$variant['id'],'quantity'=>1,'build_id'=>$standard['id'],'build_revision'=>1]]])['cart'];
$variantReview=hs_call($buyer,'cart_review',['shipping'=>$ship,'email'=>$email])['review'];
hs_check($buyerCart['items'][0]['product_id']===$variant['id']&&$variantReview['items'][0]['sku']==='VP3-KIT-AUDIO-REV-B'&&$variantReview['items'][0]['unit_price_cents']===13900,'An explicit variant selection keeps that SKU and price when a saved build is attached');
$customChoices=hs_call($buyer,'build_preview',['build_id'=>$build['id'],'build_revision'=>2]);
hs_check($customChoices['requires_quote']&&!$customChoices['requires_product_choice']&&$customChoices['matched_product']===null,'Multiple standard variants never make a custom SDK build directly payable');

// Canonical membership and source facts are validated independently of retail.
$badRefs=[
    [['product_id'=>$variant['id'],'quantity'=>1]],
    [['product_id'=>$component['id'],'quantity'=>1],['product_id'=>$component['id'],'quantity'=>2]],
    [['product_id'=>hs_id(999),'quantity'=>1]],
    [['product_id'=>$p['id'],'quantity'=>1]],
    [['product_id'=>$component['id'],'quantity'=>1,'included_with_product_id'=>$included['id']]],
    [['product_id'=>$component['id'],'quantity'=>1,'included_with_product_id'=>$included['id']],['product_id'=>$included['id'],'quantity'=>1,'included_with_product_id'=>$component['id']]],
];
foreach($badRefs as $refs)hs_denied(0,fn()=>hs_call($admin,'product_save',['expected_revision'=>$variant['revision'],'product'=>hs_product($variant,['kit_items'=>$refs])]),'Invalid self, duplicate, missing, nested-kit, missing-parent, or cyclic components cannot be saved');
hs_denied(0,fn()=>hs_call($admin,'product_save',['expected_revision'=>$component['revision'],'product'=>hs_product($component,['kit_items'=>$kitRefs])]),'Individual products cannot become recursive kits through metadata');
hs_denied(0,fn()=>hs_call($admin,'product_save',['expected_revision'=>$component['revision'],'product'=>hs_product($component,['details'=>['sources'=>[['label'=>'Unsafe','url'=>'https://user:password@maker.example.test/part']]]])]),'Credential-bearing technical source rejected');
hs_denied(0,fn()=>hs_call($admin,'product_save',['expected_revision'=>$component['revision'],'product'=>hs_product($component,['details'=>['unknown'=>'ignored']])]),'Unrecognized listing metadata is rejected');
$offer=$component['details']['supplier_offers'][0];
foreach([['unit_price_cents'=>1.5],['checked_at'=>'2026-02-30'],['evidence'=>'live_guarantee'],['stock_quantity'=>-1],['currency'=>'eur']] as $invalid){
    hs_denied(0,fn()=>hs_call($admin,'product_save',['expected_revision'=>$component['revision'],'product'=>hs_product($component,['details'=>['supplier_offers'=>[array_replace($offer,$invalid)]]])]),'Supplier research validates exact money, dates, evidence, stock, and currency');
}
$legacyEdit=hs_product($variant,['description'=>'Edited with an earlier administration client.']);unset($legacyEdit['details'],$legacyEdit['kit_items']);
$variant=hs_call($admin,'product_save',['expected_revision'=>$variant['revision'],'product'=>$legacyEdit])['product'];
hs_check($variant['kit_items']===$kitRefs,'An older edit form cannot silently erase canonical kit membership');
$componentEdit=hs_product($component,['description'=>'Technical listing edited independently.']);unset($componentEdit['details'],$componentEdit['kit_items']);
$component=hs_call($admin,'product_save',['expected_revision'=>$component['revision'],'product'=>$componentEdit])['product'];
hs_check($component['details']['supplier_offers'][0]['sku']==='SUPPLIER-SECRET','Omitting listing details preserves private supplier research');

$paidSnapshot=vp3_hardware_store_order_row_v1($pdo,$paid['id'])['snapshot_json'];
$before=hs_call($buyer,'cart_review',['shipping'=>$ship,'email'=>$email])['review'];
$beforeInput=['request_id'=>hs_id(700),'cart_revision'=>$buyerCart['revision'],'review_hash'=>$before['hash'],'shipping'=>$ship,'email'=>$email,'terms_accepted'=>true];
$changedDetails=$component['details'];$changedDetails['specs'][0]['value']='5 V USB, verify current revision';$changedDetails['notes']='New technical caveat after the earlier order.';
$component=hs_call($admin,'product_save',['expected_revision'=>$component['revision'],'product'=>hs_product($component,['hardware_revision'=>'Board C','details'=>$changedDetails])])['product'];
$after=hs_call($buyer,'cart_review',['shipping'=>$ship,'email'=>$email])['review'];
hs_check($before['items'][0]['product_revision']===$after['items'][0]['product_revision']&&$before['hash']!==$after['hash'],'A component edit invalidates review even when the kit SKU revision and retail price did not change');
hs_denied(409,fn()=>vp3_hardware_store_prepare_order_v1($pdo,$buyer,$beforeInput),'Stale canonical component identity cannot become a new purchase');
hs_check(vp3_hardware_store_order_row_v1($pdo,$paid['id'])['snapshot_json']===$paidSnapshot,'Already paid line identities, specs, and quantities never rewrite after catalog edits');
hs_check(json_decode($paidSnapshot,true)['items'][0]['kit_contents'][0]['hardware_revision']==='Board A','The paid order retains its actual earlier component hardware revision');

foreach(['draft','archived'] as $hiddenStatus){
    $included=hs_call($admin,'product_save',['expected_revision'=>$included['revision'],'product'=>hs_product($included,['status'=>$hiddenStatus])])['product'];
    $unavailable=hs_call($buyer,'kit_options')['options'];
    $views=array_column(hs_call($buyer,'bootstrap')['catalog'],null,'id');
    hs_check($views[$p['id']]['purchase']['action']==='unavailable','Product card blocks a hidden component');
    hs_check(hs_call($buyer,'bootstrap')['cart']['items'][0]['product']['purchase']['action']==='unavailable','Cart also blocks the hidden component');
    hs_check(!str_contains(json_encode($unavailable),$included['id']),'Builder status never reveals the hidden component');
    $hiddenReview=hs_call($buyer,'cart_review',['shipping'=>$ship,'email'=>$email])['review'];
    hs_check(!$hiddenReview['can_checkout']&&!in_array($included['id'],array_column($hiddenReview['items'][0]['kit_contents'],'product_id'),true),'Private or archived kit components block checkout and are not exposed in buyer itemization');
    hs_denied(0,fn()=>hs_call($admin,'product_save',['expected_revision'=>$variant['revision'],'product'=>hs_product($variant)]),'A kit with an unpublished component cannot be republished as in stock');
}
$included=hs_call($admin,'product_save',['expected_revision'=>$included['revision'],'product'=>hs_product($included,['status'=>'published'])])['product'];
hs_check(hs_call($buyer,'cart_review',['shipping'=>$ship,'email'=>$email])['review']['can_checkout'],'Restoring the canonical public component allows a fresh kit review');
$component=hs_call($admin,'product_save',['expected_revision'=>$component['revision'],'product'=>hs_product($component,['status'=>'draft'])])['product'];
$privateParent=hs_call($buyer,'cart_review',['shipping'=>$ship,'email'=>$email])['review'];
hs_check(!$privateParent['can_checkout']&&$privateParent['items'][0]['kit_contents']===[],'Included children do not reveal a private inclusion-parent reference');
$component=hs_call($admin,'product_save',['expected_revision'=>$component['revision'],'product'=>hs_product($component,['status'=>'published'])])['product'];
$missingRows=vp3_hardware_store_product_graph_v2($pdo,[$variant['id']]);unset($missingRows[$included['id']]);
hs_check(!vp3_hardware_store_kit_contents_v2($pdo,vp3_hardware_store_product_row_v1($pdo,$variant['id']),1,false,$missingRows)['ready'],'Missing canonical records fail closed instead of falling back to named BOM estimates');

$quoteCart=hs_call($buyer,'quote_request',['request_id'=>hs_id(701),'cart_revision'=>$buyerCart['revision'],'email'=>$email,'note'=>'Review this prepacked kit.'])['order'];
hs_check($quoteCart['snapshot']['items'][0]['kit_contents'][0]['hardware_revision']==='Board C'&&!str_contains(vp3_hardware_store_json_v1($quoteCart),'supplier_offers'),'Quote captures current public component identities without procurement offers');
$multiSnapshot=json_decode($multi['snapshot_json'],true);
hs_check(count(array_unique(array_column($multiSnapshot['items'],'order_line_id')))===2&&$multiSnapshot['items'][0]['order_line_id']!==$firstSnapshot['items'][0]['order_line_id'],'Line identities are unique within a multi-SKU order and across different orders');

// Imports are deliberately non-authoritative after an administrator has edited a product.
$seedAsset=['schema'=>'vp3.hardware-store.catalog.v1','components'=>[
    ['id'=>hs_id(800),'sku'=>'VP3-IMPORT-COMPONENT','title'=>'Imported component','description'=>'Reference only.','details'=>['manufacturer'=>'Import maker','supplier_offers'=>[$offer]]]
], 'kits'=>[
    ['id'=>hs_id(801),'sku'=>'VP3-IMPORT-KIT','kit_id'=>'','title'=>'Imported prepacked kit','kit_items'=>[['product_id'=>hs_id(800),'quantity'=>3,'included_with_product_id'=>null]]]
]];
vp3_hardware_store_seed_catalog_v2($pdo,$seedAsset);
$seed=vp3_hardware_store_product_view_v1(vp3_hardware_store_product_row_v1($pdo,hs_id(800)),true,$pdo);
$seedKit=vp3_hardware_store_product_view_v1(vp3_hardware_store_product_row_v1($pdo,hs_id(801)),true,$pdo);
hs_check($seed['status']==='draft'&&$seed['availability']==='quote'&&$seed['price_cents']===null&&$seed['stock_on_hand']===null&&!$seed['ready'],'Rich supplier imports remain private drafts with no retail or owned inventory');
hs_check($seedKit['kit_items'][0]['product_id']===$seed['id']&&!$seedKit['kit_contents_ready'],'New imported kit membership references the exact canonical component row');
$seed=hs_call($admin,'product_save',['expected_revision'=>$seed['revision'],'product'=>hs_product($seed,['title'=>'Administrator-owned title','details'=>['manufacturer'=>'Administrator correction'],'stock_on_hand'=>7,'price_cents'=>999])])['product'];
$savedSeed=vp3_hardware_store_product_row_v1($pdo,$seed['id']);
$seedAsset['components'][0]['title']='Changed upstream title';vp3_hardware_store_seed_catalog_v2($pdo,$seedAsset);vp3_hardware_store_install_v1($pdo);
hs_check(vp3_hardware_store_product_row_v1($pdo,$seed['id'])===$savedSeed,'Reinstall and changed research imports preserve all administrator-owned fields, revision, price, and stock');
hs_check(vp3_hardware_store_order_row_v1($pdo,$paid['id'])['snapshot_json']===$paidSnapshot,'Schema upgrades and seed imports preserve paid purchase snapshots exactly');
require __DIR__.'/hardware-store-cost-v2.php';
require __DIR__.'/hardware-builds-versions-v6.php';
require __DIR__.'/hardware-store-production-v3.php';
echo 'HARDWARE_STORE_V1=PASS checks='.$checks.PHP_EOL;
