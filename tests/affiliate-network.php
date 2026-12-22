<?php
declare(strict_types=1);
require dirname(__DIR__).'/includes/affiliate-reporting.php';
require_once dirname(__DIR__).'/includes/ad-payouts.php';
function url(string $s):string{return $s;}
function table_exists(string $name):bool{global $db;return (bool)ad_row($db,"SELECT name FROM sqlite_master WHERE type='table' AND name=?",[$name]);}
function check(bool $ok,string $label):void{if(!$ok)throw new LogicException($label);echo "PASS $label\n";}
function rejects(callable $f,string $label):void{try{$f();}catch(DomainException|InvalidArgumentException|UnexpectedValueException){check(true,$label);return;}throw new LogicException($label);}
$db=new PDO('sqlite:'.(getenv('VP3_AFF_TEST_DB')?:':memory:'),null,null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC]);
$secret=str_repeat('b',64);
$woo=['id'=>str_repeat('a',32),'shop'=>'','active'=>1,'platform'=>'woocommerce'];
if(($argv[1]??'')==='--woo-receive'){
    $report=json_decode(stream_get_contents(STDIN),true,32,JSON_THROW_ON_ERROR);
    aff_receive($db,$woo,$report['headers'],$report['body'],$secret);exit;
}
if(($argv[1]??'')==='--woo-balance'){
    $o=$db->query('SELECT commission FROM vp3_aff_orders')->fetch();
    check($o && (int)$o['commission']===(int)$argv[2],'WooCommerce commission is '.$argv[2].' cents');exit;
}
if(($argv[1]??'')==='--woo-verify'){
    $o=$db->query('SELECT * FROM vp3_aff_orders')->fetch();
    check((int)$o['eligible']===10000&&(int)$o['returned']===10000&&(int)$o['commission']===0,'real WooCommerce sends a paid order, partial refund and full refund to VP3');
    check((int)$db->query("SELECT COUNT(*) FROM vp3_ad_events WHERE kind='purchase'")->fetchColumn()===1,'Woo retries retain one purchase');exit;
}
vp3_ad_install($db);
$db->exec('INSERT INTO vp3_ad_wallets(brand,balance) VALUES(2,10000)');
$db->exec("CREATE TABLE users(id INT PRIMARY KEY,is_active INT);
    CREATE TABLE agent_commerce_products_v800(id INT,owner_user_id INT,payment_mode TEXT,price_cents INT,is_active INT);
    CREATE TABLE agent_commerce_order_items_v800(order_id INT,product_id INT,total_cents INT);
    CREATE TABLE agent_commerce_orders_v800(id INT,order_number TEXT,owner_user_id INT,metadata_json TEXT,payment_status TEXT,order_status TEXT,amount_due_cents INT,amount_paid_cents INT,amount_refunded_cents INT);
    CREATE TABLE chat_conversations(id INTEGER PRIMARY KEY,user_id INT,updated_at TEXT);
    CREATE TABLE chat_messages(id INTEGER PRIMARY KEY,conversation_id INT,user_id INT,role TEXT,message TEXT,context_json TEXT,created_at TEXT);
    INSERT INTO users VALUES(1,1),(2,1),(3,1);
    INSERT INTO agent_commerce_products_v800 VALUES(19,2,'full',10000,1);");
function linkFor(string $store,string $item,bool $public=false):string{
    global $db;
    $id=ad_id();ad_query($db,'INSERT INTO vp3_ad_deals VALUES(?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)',[ad_id(),$id,2,3,7,'Intro',0,4,2000,3500,2,'accepted',1,'',time()]);
    $brief=['brand'=>'Test brand','product'=>'Shirt','affiliate_mode'=>'vp3',
        'affiliate_url'=>'https://shop.example/shirt?style=a','affiliate_subid'=>'vp3_click','store'=>$store,'store_item'=>$item,'commission_bp'=>1000];
    // Delivery locks and validates the stored revision, including for public affiliate links.
    ad_query($db,"INSERT INTO vp3_ad_campaigns_v1
        (id,owner_user_id,revision,status,category,product_id,brief,ppr,ppc,mime,artwork,updated_at)
        VALUES(?,2,1,'active','shirt',?,?,25,10,'image/jpeg',?,CURRENT_TIMESTAMP)",
        [$id,$store==='native'?19:null,json_encode($brief,JSON_THROW_ON_ERROR),file_get_contents(__DIR__.'/fixtures/advertising-shirt.jpg')]);
    $campaign=vp3_ad_live($db,'ad-'.$id.'-1')??throw new LogicException('Affiliate campaign is not live');
    $p=ad_tx($db,fn()=>ad_record_delivery($db,$campaign,['generation_id'=>ad_id(),'owner_user_id'=>1],[],false,$public));
    $destination=ad_visit($db,1,$p['id'],true);
    if($destination!=='https://shop.example/shirt?style=a&vp3_click='.$p['id'])throw new LogicException('Wrong store destination');
    return $p['id'];
}
if(($argv[1]??'')==='--woo-setup'){echo linkFor($woo['id'],aff_id($argv[2]));exit;}
$sku='53';$click=linkFor($woo['id'],$sku,true);
$send=static function(int $refund,string $target='')use($db,$woo,$click,$secret,$sku){
    $body=json_encode(['status'=>'paid','click'=>$target?:$click,'order'=>'order-A','currency'=>'USD','lines'=>[
        ['product'=>$sku,'eligible'=>10000,'refunded'=>$refund],['product'=>'54','eligible'=>2500,'refunded'=>0]]]);
    $time=(string)time();$h=['timestamp'=>$time,'signature'=>hash_hmac('sha256',$woo['id'].'.'.$time.'.'.$body,$secret)];
    aff_receive($db,$woo,$h,$body,$secret);return [$h,$body];
};
[$h,$body]=$send(0);$send(0);
$o=$db->query('SELECT * FROM vp3_aff_orders')->fetch();
check((int)$o['commission']===1000&&(int)$o['eligible']===10000&&(int)$o['funded']===0,'direct signed report ignores unrelated items and accrues once without funding');
check(!(int)$db->query("SELECT COUNT(*) FROM vp3_ad_events WHERE kind='render'")->fetchColumn(),'shareable link creates no synthetic ad impression');
rejects(fn()=>aff_receive($db,$woo,$h,$body.' ',$secret),'tampered report denied');
rejects(fn()=>aff_receive($db,$woo,['timestamp'=>'1000000000']+$h,$body,$secret),'expired signature denied');
rejects(fn()=>aff_report($db,'other',$click,'a','USD',[]),'other store cannot use click');
$send(2500);$send(0);
$o=ad_row($db,'SELECT * FROM vp3_aff_orders WHERE id=?',[$o['id']]);
check((int)$o['commission']===750,'out-of-order paid report does not undo a partial refund');
aff_settle($db,9,$o['id'],'merchant-receipt',750);aff_settle($db,9,$o['id'],'merchant-receipt',750);
check(ad_balance($db,3)===263,'35 percent artist share paid once only after merchant funds received');
$send(10000);$send(10000);
check(ad_balance($db,3)===0&&ad_inbox_offers($db,1)[0]['refunded'],'full refund reverses funded commission exactly and marks Inbox refunded');
$shop=['id'=>ad_id(),'active'=>1,'shop'=>'studio.myshopify.com','platform'=>'shopify'];$s=linkFor($shop['id'],$sku);
$order=['id'=>101,'financial_status'=>'paid','currency'=>'USD','test'=>false,'note_attributes'=>[['name'=>'vp3_click','value'=>$s]],
    'line_items'=>[['id'=>120,'product_id'=>53,'quantity'=>2,'price'=>'60.00','discount_allocations'=>[['amount'=>'20.00']]]],'refunds'=>[]];
$shopSend=static function(array $event)use($db,$shop,$secret){
    $raw=json_encode($event);$headers=['shop'=>$shop['shop'],'topic'=>'orders/updated','shopify_hmac'=>base64_encode(hash_hmac('sha256',$raw,$secret,true))];
    aff_receive($db,$shop,$headers,$raw,$secret);return [$headers,$raw];
};
[$sh,$raw]=$shopSend($order);
rejects(fn()=>aff_receive($db,$shop,['shop'=>'another.myshopify.com']+$sh,$raw,$secret),'wrong Shopify store rejected');
rejects(fn()=>aff_receive($db,$shop,['topic'=>'app/uninstalled']+$sh,$raw,$secret),'order cannot impersonate an uninstall');
$order['financial_status']='partially_refunded';$order['refunds']=[['transactions'=>[['kind'=>'refund','status'=>'success','amount'=>'30.00','currency'=>'USD']],'refund_line_items'=>[['line_item_id'=>120,'subtotal'=>'30.00']]]];
$shopSend($order);$shopSend($order);
check((int)ad_row($db,'SELECT commission FROM vp3_aff_orders WHERE placement=?',[$s])['commission']===700,'signed Shopify discounted paid order and partial refund reconcile');
$order['financial_status']='refunded';$shopSend($order);
check((int)ad_row($db,'SELECT commission FROM vp3_aff_orders WHERE placement=?',[$s])['commission']===0,'Shopify full refund clears remaining commission');
$n=linkFor('native','19');$native=['id'=>9,'order_number'=>'VP3-9','owner_user_id'=>2,'metadata_json'=>json_encode(['ad_placement'=>$n]),'payment_status'=>'paid','order_status'=>'completed','amount_due_cents'=>0,'amount_paid_cents'=>10000,'amount_refunded_cents'=>0,'currency'=>'usd'];
$db->exec('INSERT INTO agent_commerce_order_items_v800 VALUES(9,19,10000)');
aff_native_order($db,$native);$native['payment_status']='partially_refunded';$native['amount_refunded_cents']=2500;aff_native_order($db,$native);
check((int)ad_row($db,'SELECT commission FROM vp3_aff_orders WHERE placement=?',[$n])['commission']===750,'native Commerce paid order and confirmed refund use the same rates');
$native['amount_refunded_cents']=10000;$native['payment_status']='refunded';aff_native_order($db,$native);
check((int)ad_row($db,'SELECT commission FROM vp3_aff_orders WHERE placement=?',[$n])['commission']===0,'native full refund closes commission');

require_once dirname(__DIR__).'/includes/affiliate-shopify-install.php';
$domain='hosted.myshopify.com';
$state=['brand'=>2,'until'=>time()+90,'nonce'=>'nonce','shop'=>$domain];
$query=['code'=>'code','shop'=>$domain,'state'=>'nonce'];
$query['hmac']=hash_hmac('sha256',http_build_query($query,'','&',PHP_QUERY_RFC3986),$secret);
check(aff_shopify_callback_valid($query,$state,2,$secret)&&!aff_shopify_callback_valid($query,$state,3,$secret)&&!aff_shopify_callback_valid(['state'=>'changed']+$query,$state,2,$secret),'Shopify install verifies the callback signature, shop, actor and nonce');
$subscriptions=[];
$http=static function($method,$url,$headers,$body)use($domain,&$subscriptions){
    if(str_ends_with($url,'/access_token'))return ['json'=>['access_token'=>'temporary-token','expires_in'=>3600,'scope'=>'read_orders']];
    if(!str_ends_with($url,'/2026-10/graphql.json')||!in_array('X-Shopify-Access-Token: temporary-token',$headers,true))throw new LogicException('Unexpected API target or token');
    $vars=(array)$body['variables'];$q=$body['query'];
    if(str_contains($q,'myshopifyDomain'))$data=['shop'=>['myshopifyDomain'=>$domain,'primaryDomain'=>['host'=>'merchant.example']]];
    elseif(isset($vars['topic'])){
        $subscriptions[$vars['input']['uri']][]=['topic'=>$vars['topic']];$data=['webhookSubscriptionCreate'=>['webhookSubscription'=>['id'=>'sub'],'userErrors'=>[]]];
    }else $data=['webhookSubscriptions'=>['nodes'=>$subscriptions[$vars['uri']]??[]]];
    return ['json'=>['data'=>$data]];
};
$connect=static fn(int $brand)=>aff_shopify_install($db,$brand,$domain,'code','app-client',$secret,'https://vp3.example/affiliate-report.php',$http);
$connect(2);$connect(2);
$installed=ad_row($db,'SELECT * FROM vp3_aff_stores WHERE shop=?',[$domain]);
$callback=array_key_first($subscriptions);
check($installed['active']&&$installed['host']==='merchant.example'&&count($subscriptions[$callback])===3&&!str_contains(json_encode($installed),'temporary-token'),'hosted Shopify verifies ownership, registers three subscriptions once and discards OAuth credentials');
rejects(fn()=>$connect(3),'another VP3 brand cannot claim an installed Shopify store');
$pay=linkFor($installed['id'],'53');$order['note_attributes'][0]['value']=$pay;$order['refunds']=[];$order['financial_status']='paid';
$deliver=static function($topic,$payload)use($db,$installed,$secret){
    $raw=json_encode($payload);aff_receive($db,$installed,['topic'=>$topic,'shop'=>$installed['shop'],'shopify_hmac'=>base64_encode(hash_hmac('sha256',$raw,$secret,true))],$raw,$secret);
};
$deliver('orders/paid',$order);
check((int)ad_row($db,'SELECT commission FROM vp3_aff_orders WHERE placement=?',[$pay])['commission']===1000,'hosted Shopify signed paid order posts commission');
$order['financial_status']='refunded';$deliver('orders/updated',$order);
check((int)ad_row($db,'SELECT commission FROM vp3_aff_orders WHERE placement=?',[$pay])['commission']===0,'hosted Shopify signed refund reverses commission');
$deliver('app/uninstalled',['myshopify_domain'=>$domain]);$connect(2);
check(count($subscriptions)===2,'Shopify reinstall rotates the private webhook address');

$woo['host']='shop.example';
$sign=static function(array $report,bool $tamper=false)use($db,$woo,$secret){
    $raw=json_encode($report,JSON_THROW_ON_ERROR);$time=(string)time();
    $headers=['timestamp'=>$time,'signature'=>hash_hmac('sha256',$woo['id'].'.'.$time.'.'.$raw,$secret)];
    return ad_tx($db,fn()=>aff_receive($db,$woo,$headers,$raw,$tamper?'incorrect':$secret));
};
$probe=['type'=>'connection_test','host'=>$woo['host'],'probe'=>ad_id()];
$countOrders=(int)$db->query('SELECT COUNT(*) FROM vp3_aff_orders')->fetchColumn();
rejects(fn()=>$sign($probe,true),'unsigned probes cannot update connection health');
rejects(fn()=>$sign(['host'=>'elsewhere.example']+$probe),'a different storefront cannot confirm the connection');
check($sign($probe)===$probe['probe']&&$sign($probe)===$probe['probe'],'test receipt echoed and safe to replay');
check((int)$db->query('SELECT COUNT(*) FROM vp3_aff_probes')->fetchColumn()===1&&(int)$db->query('SELECT COUNT(*) FROM vp3_aff_orders')->fetchColumn()===$countOrders,'connection tests record one status and no order');
$r=['status'=>'paid','currency'=>'USD','order'=>'debug-1','lines'=>[['product'=>'other','eligible'=>500,'refunded'=>0]]];
check($sign($r)==='missing_click'&&$sign(['click'=>str_repeat('c',32)]+$r)==='unmatched_click','authenticated unmatched orders have actionable reasons');
$sign(['click'=>$click]+$r);$sign(['click'=>$click]+$r);
check((int)$db->query('SELECT COUNT(*) FROM vp3_aff_issues')->fetchColumn()===3,'unmatched products and missing clicks are deduplicated');
$t=aff_trace($db,2,$woo['id'],$click);
check(count($t['orders'])===1&&(int)$t['orders'][0]['commission']===0&&count(array_filter($t['steps'],fn($s)=>str_contains($s['label'],'refund · Order')))===2,'purchase trace retains each refund and final commission');
check(aff_trace_matches($db,2,$woo['id'],'order-A')[0]['placement']===$click&&aff_trace_matches($db,3,$woo['id'],'order-A')===[]&&aff_trace($db,2,'other',$click)===[],'trace lookup isolates brand and store');
$db->exec('DELETE FROM vp3_aff_order_steps');
check(aff_trace($db,2,$woo['id'],$click)['orders'][0]['order_ref']==='order-A','orders predating the trace keep their known totals');
