<?php
declare(strict_types=1);

define('STONEFELLOW_ROOT',sys_get_temp_dir().'/vp3-marketing-'.bin2hex(random_bytes(9)));
require_once __DIR__.'/fixtures/profile-promotion-capture-v1.php';
require_once __DIR__.'/fixtures/profile-commerce-followthrough-data-v1.php';
require_once dirname(__DIR__).'/includes/agent-specialist-business-v5.php';
pcap_fixture_init_v1();
$pdo=db();
$fixture=profile_commerce_followthrough_fixture_v1($pdo);
$scope=$fixture['scope'];
$now=new DateTimeImmutable('2026-11-18T12:00:00Z');
function business_marketing_check(bool $ok,string $label):void
{
    if(!$ok)throw new RuntimeException('FAIL '.$label);
    echo 'PASS '.$label.PHP_EOL;
}
$pdo->exec("UPDATE agent_commerce_products_v800 SET description='DO NOT COPY',payment_mode='full',provider_mode='guest_choice',
        price_cents=1200,currency='usd',fulfillment_type='digital',metadata_json='{\"profile_visibility\":\"public\"}';");
$pdo->prepare('UPDATE agent_commerce_promotions_v1 SET status=? WHERE id=?')->execute(['paused',$fixture['ids']['current_creative']]);
$pdo->prepare('UPDATE agent_commerce_promotions_v1 SET status=? WHERE id=?')->execute(['published',$fixture['ids']['original_creative']]);
$read=static fn()=>vp3_business_marketing_v5($pdo,$scope,[],0,$now)[1];
$initial=$read();
business_marketing_check(count($initial)===1,'only the active publication with native metrics contributes a recommendation');
$report=reset($initial);
$metrics=$report['metrics'];
business_marketing_check($report['period_days']===7&&isset($metrics['recorded_cta_clicks']['current'])
    &&array_key_exists('previous',$metrics['verified_paid_orders'])&&!str_contains(json_encode($initial),'DO NOT COPY'),
    'two completed seven-day periods distinguish clicks from independently verified payments');
$pdo->exec('UPDATE agent_commerce_products_v800 SET price_cents=1340');
business_marketing_check(count($read())===1&&!array_intersect_key($initial,$read()),'price change invalidates old recommendation');
$pdo->exec("UPDATE agent_commerce_products_v800 SET metadata_json='{\"profile_visibility\":\"public\",\"available_units\":0}'");
business_marketing_check(!$read(),'known stock loss suppresses the offer');
$pdo->exec("UPDATE agent_commerce_products_v800 SET metadata_json='{\"profile_visibility\":\"public\"}'");
$pdo->exec("UPDATE agent_commerce_promotions_v1 SET status='paused'");
business_marketing_check(!$read(),'a paused publication supplies no recommendation');
echo "GROUP_E_MARKETING_V5=PASS\n";
