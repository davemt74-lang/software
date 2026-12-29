<?php
declare(strict_types=1);

if (PHP_SAPI!=='cli') exit;
require __DIR__.'/fixtures/commerce-recovery-pa2.php';
require_once dirname(__DIR__).'/includes/profile-commerce-delivery-file-v1130.php';

$fixture=commerce_fixture_config_pa2();
$pdo=commerce_fixture_connect_pa2($fixture);
register_shutdown_function(static fn()=>commerce_fixture_cleanup_pa2($fixture));
commerce_fixture_schema_pa2($pdo);
$checks=0;
$check=static function(bool $ok,string $label) use (&$checks): void {
    if (!$ok) throw new RuntimeException('FAIL '.$label);
    ++$checks;
};
$reject=static function(callable $action,string $label) use ($check): void {
    try {
        $action();
    } catch (RuntimeException $e) {
        $check($e->getCode()===409&&str_contains($e->getMessage(),'.vp3'),$label);
        return;
    }
    throw new RuntimeException('Unexpected acceptance: '.$label);
};

$normal=['id'=>11,'owner_user_id'=>1,'is_active'=>1,'price_cents'=>1500,'payment_mode'=>'full',
    'currency'=>'usd','product_type'=>'digital','fulfillment_type'=>'digital','provider_mode'=>'guest_choice',
    'title'=>'An earlier VP3 recording','metadata_json'=>'{"profile_visibility":"public"}'];
$check(profile_commerce_checkout_product_eligible_v900($normal),'ordinary raw download unchanged');
$typed=['product_type'=>'vp3_edition'];
foreach ([$typed,['item_type'=>' VP3-Edition '],['fulfillment_type'=>'.vp3'],['vp3_edition_id'=>null],
          ['terms_snapshot_json'=>'{"fulfillment_ref_type":"vp3_edition"}'],
          ['metadata'=>['vp3_unit_id'=>'example']],['metadata_json'=>'{"type":"vp3_album","profile_visibility":"public"}']] as $marker) {
    $check(!profile_commerce_checkout_product_eligible_v900($marker+$normal),'visibility and eligibility');
    $reject(fn()=>profile_commerce_save_generic_product_v900($pdo,1,$marker+$normal),'generic save lost marker');
    $reject(fn()=>agent_commerce_upsert_bound_product_v800($pdo,1,null,'example','fixture',11,$marker+$normal),'bound product save');
    $reject(fn()=>agent_commerce_create_order_v800($pdo,$marker+$normal,[]),'checkout from protected product');
    $reject(fn()=>agent_commerce_create_order_v800($pdo,$normal,$marker),'checkout from protected line');
}
$reject(fn()=>agent_commerce_upsert_bound_product_v800($pdo,1,null,'example','vp3_edition',11,$normal),'binding alone');
$check((int)$pdo->query('SELECT count(*) FROM agent_commerce_orders_v800')->fetchColumn()===0,'no order written');

$plain=['product_type_snapshot'=>'digital','fulfillment_type'=>'digital'];
$protected=['product_type_snapshot'=>'vp3_edition']+$plain;
$paid=['fulfillment_type'=>'digital','payment_status'=>'paid','order_status'=>'paid','items'=>[$plain],
    'metadata_json'=>json_encode(['source'=>'profile_commerce_v900','customer_delivery'=>['message'=>'Original message'],
        'customer_delivery_file'=>['file_id'=>str_repeat('f',48),'extension'=>'mp3','mime'=>'audio/mpeg',
            'original_name'=>'old.mp3','bytes'=>1024,'sha256'=>str_repeat('c',64)]],JSON_THROW_ON_ERROR)];
foreach (['paid','partially_refunded'] as $state) {
    $raw=['payment_status'=>$state]+$paid;
    $before=serialize($raw);
    $check(profile_commerce_delivery_file_for_customer_v1130($raw)['original_name']==='old.mp3','preserve MP3');
    $check(profile_commerce_delivery_for_customer_v1120($raw)['message']==='Original message','legacy delivery');
    $check(serialize($raw)===$before,'do not rewrite receipts');
    $ambiguous=['items'=>[$plain,$protected]]+$raw;
    $check(profile_commerce_delivery_file_for_customer_v1130($ambiguous)===null,'hold ambiguous order-wide file');
    $check(profile_commerce_delivery_for_customer_v1120($ambiguous)===null,'hold ambiguous delivery');
    $check(!profile_commerce_delivery_eligible_v1120($ambiguous),'manual fulfillment denied');
}

// The provider checkout reloads the committed item inside its transaction.
// A stale client or a preexisting payment attempt cannot remove that marker.
$sample=commerce_fixture_order_pa2($pdo,[],[],['product_type_snapshot'=>'vp3_edition']);
$before=commerce_fixture_rows_pa2($pdo,'agent_commerce_orders_v800');
$attempts=commerce_fixture_rows_pa2($pdo,'agent_commerce_checkout_attempts_v800');
$reject(fn()=>agent_commerce_create_checkout_v800($pdo,['id'=>$sample['id']],$sample['connection_id'],
    'https://fixture.example.test/ok','https://fixture.example.test/cancel'),'stored protected item');
$check($before===commerce_fixture_rows_pa2($pdo,'agent_commerce_orders_v800')
    &&$attempts===commerce_fixture_rows_pa2($pdo,'agent_commerce_checkout_attempts_v800'),'no order or attempt mutation');
$check(!$GLOBALS['pa2_http_calls'],'no provider transport');
// A payment already taken outside this checkout remains a financial fact.
// Record it once, even on a webhook retry, and hold all automatic delivery.
$GLOBALS['pa2_http']=commerce_fixture_stripe_transport_pa2([$sample]);
$proof=agent_commerce_read_attempt_pa2($pdo,agent_commerce_order_v800($pdo,$sample['id']),
    agent_commerce_checkout_attempt_v800($pdo,$sample['attempt_id']));
for ($i=0;$i<2;$i++) {
    $receipt=agent_commerce_mark_paid_v800($pdo,$sample['id'],$sample['provider'],$sample['session'],
        $sample['payment'],5000,'usd',$proof);
    $check($receipt['payment_status']==='paid'&&$receipt['order_status']==='payment_review','payment held for review');
    $check(json_decode($receipt['metadata_json'],true)['payment_recovery']['reason']==='protected_edition','review reason');
    $check(count(commerce_fixture_rows_pa2($pdo,'agent_commerce_payments_v800'))===1,'one verified receipt');
    $check(agent_commerce_order_items_v800($pdo,$sample['id'])[0]['fulfillment_status']==='review_required','item held');
    $jobs=commerce_fixture_rows_pa2($pdo,'agent_commerce_fulfillment_jobs_pa2');
    $check($jobs&&!array_diff(array_column($jobs,'status'),['review_required']),'no automatic fulfillment');
}
echo "MUSIC_EDITION_COMMERCE_V1=PASS $checks checks\n";
