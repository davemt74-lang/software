<?php
declare(strict_types=1);
require_once dirname(__DIR__,2).'/includes/hardware-tracky-v1.php';

function vp3_plugin_effective_enabled_v360(PDO $pdo,array $user,string $key):bool
{
    return $key==='tracky'&&($_COOKIE['hardware_owned_tracky_disabled']??'')!=='1';
}
function fixture_owned_provider(string $method,string $path,array $params=[],string $key=''):array
{
    if($method==='GET'&&str_starts_with($path,'payment_intents/')){
        $state=json_decode((string)file_get_contents($GLOBALS['dbPath'].'.provider.json'),true,32,JSON_THROW_ON_ERROR);
        foreach($state['sessions'] as $session)if($session['payment_intent']===substr($path,strlen('payment_intents/'))){
            $id=$session['payment_intent'];$total=$session['amount_total'];
            return ['id'=>$id,'object'=>'payment_intent','status'=>'succeeded','amount'=>$total,'amount_received'=>$total,'currency'=>$session['currency'],'livemode'=>$session['livemode'],'metadata'=>$session['metadata'],
                'latest_charge'=>['id'=>'ch_'.substr(hash('sha256',$id),0,24),'object'=>'charge','payment_intent'=>$id,'amount'=>$total,'currency'=>$session['currency'],'livemode'=>$session['livemode'],'paid'=>true,'captured'=>true,'amount_refunded'=>0,'disputed'=>false,'metadata'=>$session['metadata']]];
        }
        throw new RuntimeException('Fixture payment intent missing.');
    }
    return billing_stripe_request($method,$path,$params,$key);
}
function fixture_owned_event(PDO $pdo,int $id,string $device,string $summary,string $privacy='system_health'):void
{
    $event=['event_id'=>'owned-browser-event-'.str_pad((string)$id,4,'0',STR_PAD_LEFT),'event_type'=>'sensor.state_changed','severity'=>'informational','confidence'=>0.9,'privacy_class'=>$privacy,
        'occurred_at'=>gmdate('Y-m-d\TH:i:s\Z',time()-2),'summary'=>$summary,'subject'=>['entity_id'=>$device,'type'=>'device']];
    $pdo->prepare('INSERT INTO tracky_cloud_events VALUES(?,?,?,?,?,?,?,?,?,?,?)')->execute([$id,2,'hs-fixture-two',$event['event_id'],$event['event_type'],$event['severity'],0.9,$privacy,gmdate('Y-m-d H:i:s',time()-2),gmdate('Y-m-d H:i:s',time()-1),json_encode($event,JSON_THROW_ON_ERROR)]);
}
function fixture_owned_initialize(PDO $pdo):void
{
    if(is_file($GLOBALS['dbPath'].'.owned-seeded'))return;
    vp3_hardware_owned_install_v1($pdo);
    $buyer=fixture_store_user(2);$catalog=vp3_hardware_store_catalog_v1($pdo,true);
    $kit=array_values(array_filter($catalog,static fn(array $p):bool=>($p['kit_id']??null)==='audio-starter-v1'))[0];
    // Auto-created builds must use the canonical physical contents, even if the
    // generic Store fixture evolves to exercise an edited commercial kit.
    $seed=vp3_hardware_store_seed_data_v2();$canonical=array_values(array_filter($seed['kits'],static fn(array $p):bool=>$p['kit_id']==='audio-starter-v1'))[0];
    $product=array_intersect_key($kit,array_flip(['id','sku','kind','kit_id','title','description','status','availability','price_cents','stock_on_hand','bom','lead_time','ready','hardware_revision','image_url']));
    $product['kit_items']=$canonical['kit_items'];
    vp3_hardware_store_request_v1($pdo,fixture_store_user(1),['owner_id'=>1,'action'=>'product_save','expected_revision'=>$kit['revision'],'product'=>$product]);
    $call=static fn(string $action,array $args=[]):array=>vp3_hardware_store_request_v1($pdo,$buyer,['owner_id'=>2,'action'=>$action]+$args);
    $items=[['product_id'=>$kit['id'],'quantity'=>2],['product_id'=>'c1000000-0000-4000-8000-000000000001','quantity'=>3]];
    if(defined('VP3_HARDWARE_DEVICE_BROWSER_FIXTURE')){
        $screen=array_values(array_filter($catalog,static fn(array $p):bool=>($p['kit_id']??null)==='screen-camera-starter-v1'))[0];
        $items[]=['product_id'=>$screen['id'],'quantity'=>1];
    }
    $cart=$call('cart_set',['expected_revision'=>vp3_hardware_store_cart_v1($pdo,2)['revision'],'items'=>$items])['cart'];
    $shipping=['name'=>'Fixture Buyer','line1'=>'120 Test Lane','line2'=>'','city'=>'Phoenix','region'=>'AZ','postal_code'=>'85020','country'=>'US'];
    $review=$call('cart_review',['shipping'=>$shipping,'email'=>'buyer@example.test'])['review'];
    if(!$review['can_checkout'])throw new RuntimeException('Owned browser purchase is not eligible.');
    $prepared=vp3_hardware_store_prepare_order_v1($pdo,$buyer,['cart_revision'=>$cart['revision'],'review_hash'=>$review['hash'],'shipping'=>$shipping,'email'=>'buyer@example.test','request_id'=>'d5000000-0000-4000-8000-000000000001','terms_accepted'=>true]);
    $order=$prepared['order']??$prepared;
    vp3_hardware_store_checkout_v1($pdo,$buyer,$order['id'],(int)$order['revision'],'fixture_owned_provider');
    $file=$GLOBALS['dbPath'].'.provider.json';$state=json_decode((string)file_get_contents($file),true,32,JSON_THROW_ON_ERROR);
    $sessionId=vp3_hardware_store_payment_row_v1($pdo,$order['id'])['session_id'];$state['sessions'][$sessionId]['status']='complete';$state['sessions'][$sessionId]['payment_status']='paid';$state['sessions'][$sessionId]['payment_intent']='pi_owned_browser_fixture';
    file_put_contents($file,json_encode($state,JSON_THROW_ON_ERROR));
    $pending=vp3_hardware_store_order_row_v1($pdo,$order['id']);vp3_hardware_store_checkout_v1($pdo,$buyer,$order['id'],(int)$pending['revision'],'fixture_owned_provider');
    if(vp3_hardware_store_order_row_v1($pdo,$order['id'])['payment_status']!=='paid')throw new RuntimeException('Fixture provider payment was not verified.');
    require_once __DIR__.'/hardware-tracky-data-v1.php';
    vp3_hardware_tracky_fixture_install_v1($pdo);
    vp3_hardware_tracky_fixture_seed_v1($pdo,2,'hs-fixture-two','fixture-native-controller');
    vp3_hardware_tracky_fixture_seed_v1($pdo,3,'hs-fixture-three','private-other-controller');
    $pdo->exec("UPDATE tracky_cloud_sites SET label='Office HomeServer' WHERE user_id=2");
    $pdo->exec("UPDATE tracky_cloud_sites SET label='Private other HomeServer' WHERE user_id=3");
    fixture_owned_event($pdo,1,'fixture-native-controller','Office controller reported ready.');
    fixture_owned_event($pdo,2,'unrelated-controller','Unrelated controller reported a temperature change.');
    fixture_owned_event($pdo,3,'fixture-native-controller','Private local diagnostic must not appear.','local_only');
    fixture_owned_event($pdo,4,'fixture-native-controller','Literal activity <img src=x onerror=alert(1)>');
    file_put_contents($GLOBALS['dbPath'].'.owned-seeded','verified fixture purchase');
}
function fixture_owned_control(PDO $pdo):void
{
    header('Content-Type: application/json');header('Cache-Control: no-store');
    $input=json_decode((string)file_get_contents('php://input'),true);
    if($_SERVER['REQUEST_METHOD']!=='POST'||(int)($_COOKIE['hardware_store_owner']??0)!==2||($input['csrf_token']??'')!=='fixture-store-token-2'){http_response_code(403);echo json_encode(['ok'=>false]);return;}
    switch($input['action']??''){
        case 'revoke':$pdo->exec("UPDATE homeserver_https_sessions SET status='revoked' WHERE user_id=2");break;
        case 'restore':$pdo->exec("UPDATE homeserver_https_sessions SET status='active' WHERE user_id=2");break;
        case 'stale':$pdo->prepare('UPDATE tracky_cloud_sites SET last_seen_at=? WHERE user_id=2')->execute([gmdate('Y-m-d H:i:s',time()-3600)]);break;
        case 'event':fixture_owned_event($pdo,5,'fixture-native-controller','New HomeServer event after refresh.');break;
        default:http_response_code(422);echo json_encode(['ok'=>false]);return;
    }
    echo json_encode(['ok'=>true]);
}
