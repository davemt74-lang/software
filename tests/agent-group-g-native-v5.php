<?php
declare(strict_types=1);

define('VP3_GITHUB_NATIVE_PHONE_FIXTURE_V1',true);
require __DIR__.'/fixtures/agent-development-github-v1.php';
require __DIR__.'/fixtures/connected-sources-v5.php';

function connected_expect_v5(bool $ok,string $label):void
{
    if(!$ok)throw new RuntimeException($label);
    echo "PASS $label\n";
}

$pdo=pr_fixture_connect();
pr_fixture_seed($pdo);
$pdo->exec('ALTER TABLE chat_conversations ADD user_agent_id INT UNSIGNED');
$pdo->exec('INSERT INTO chat_conversations VALUES(170,1,17),(180,1,18)');
connected_setup_v5($pdo);
$user=current_user();
$scope=['user'=>$user,'agent_id'=>17,'conversation_id'=>170,
    'principal'=>['kind'=>'user_agent','owner_user_id'=>1,'viewer_user_id'=>1,'agent_id'=>17]];
$first=connected_property_v5($pdo,1);
$second=connected_property_v5($pdo,2,true);
connected_property_v5($pdo,3,false,'unavailable');
connected_design_v5($pdo,$user,false);
connected_arrival_v5($pdo,true);
connected_reference_v5($pdo);
$read=static function(array $scope)use($pdo):array{
    $reports=vp3_connected_site_page_v5($pdo,$scope,0)[1]+vp3_connected_lab_page_v5($pdo,$scope,0)[1]
        +vp3_connected_location_page_v5($pdo,$scope,0)[1]+vp3_connected_eyes_page_v5($pdo,$scope,0)[1];
    return array_column($reports,null,'observed');
};
$all=$read($scope);
connected_expect_v5(isset($all['open_ticket_exception'],$all['closed_day_sales_only'],$all['feed_stale']),
    'separate ticket, sales and stale observations survive the native database round trip');
connected_expect_v5(($all['simulation_only']['physical_measurement']??null)==='unknown','a passing simulation does not verify a physical unit');
connected_expect_v5(isset($all['saved_option_only'],$all['recent_authorized_zone_entry'],$all['authorized_reference_only']),
    'an arrival, a saved trip and a consented reference keep their own lifetimes');
connected_expect_v5(!preg_match('/PRIVATE|34\.67893|111\.78554|9432\.10/',json_encode($all,JSON_THROW_ON_ERROR)),
    'summaries exclude private site, project, location and reference data');
$other=$scope;
$other['agent_id']=$other['principal']['agent_id']=18;
$other['conversation_id']=180;
$view=$read($other);
connected_expect_v5(!isset($view['recent_authorized_zone_entry'])&&!isset($view['authorized_reference_only']),
    'another Chat cannot use the live arrival or reference');
$pdo->exec("UPDATE vp3_phone_devices_v1 SET allow_location=0");
$pdo->exec("UPDATE studio_participants SET local_visual_consent_revision='aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa'");
$pdo->prepare("UPDATE vp3_gelato_connections_v1 SET token_ciphertext='rotated' WHERE id=?")->execute([$first]);
$view=$read($scope);
connected_expect_v5(!isset($view['open_ticket_exception'])&&!isset($view['recent_authorized_zone_entry'])
    &&!isset($view['authorized_reference_only'])&&isset($view['closed_day_sales_only'],$view['saved_option_only'],$view['simulation_only']),
    'authorization changes immediately invalidate affected reports and preserve unrelated work');
echo 'GROUP_G_NATIVE_V5='.$pdo->getAttribute(PDO::ATTR_DRIVER_NAME)." PASS\n";
