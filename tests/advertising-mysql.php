<?php
declare(strict_types=1);

require dirname(__DIR__).'/includes/advertising-campaigns-v1.php';

$db = new PDO(getenv('AD_TEST_DSN'), 'root', getenv('AD_TEST_PASSWORD'), [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_EMULATE_PREPARES => false,
]);
function table_exists(string $name): bool
{
    global $db;
    $query = $db->prepare('SELECT 1 FROM information_schema.tables WHERE table_schema=DATABASE() AND table_name=?');
    $query->execute([$name]);
    return (bool)$query->fetchColumn();
}
function url(string $path): string {return $path;}
function verify(bool $result, string $label): void
{
    if (!$result) throw new RuntimeException($label);
    echo "PASS $label\n";
}
if (($argv[1]??'')==='--save-offer') {
    echo "ready\n"; flush(); fgets(STDIN);
    ad_save_offer($db,18,$argv[2]);
    exit;
}
if(($argv[1]??'')==='--competing-payout'){
    require_once dirname(__DIR__).'/includes/ad-payouts.php';
    echo "ready\n";flush();fgets(STDIN);
    try{ad_reserve($db,17,19,ad_id(),'manual',700,$argv[2]);echo 'paid';}
    catch(DomainException $e){if($e->getMessage()!=='Amount exceeds cleared artist earnings.')throw $e;echo 'insufficient';}
    exit;
}
$db->exec('CREATE TABLE users(id INT PRIMARY KEY,is_active TINYINT NOT NULL)');
$db->exec('CREATE TABLE agent_commerce_products_v800(id BIGINT PRIMARY KEY,owner_user_id INT,is_active TINYINT)');
$db->exec('INSERT INTO users VALUES(17,1)');
vp3_ad_install($db);
vp3_ad_install($db);
$photo = file_get_contents(__DIR__.'/fixtures/advertising-espresso.jpg');
$campaign = [
    'id'=>bin2hex(random_bytes(16)), 'revision'=>0, 'source'=>'external', 'brand'=>'Coffee Studio',
    'product'=>'Stoneware espresso cup', 'product_url'=>'https://store.example/cup',
    'affiliate_url'=>'https://affiliate.example/shop?ref=vp3&product=cup', 'category'=>'cup',
    'keywords'=>'espresso, brown', 'status'=>'active', 'ppr'=>'0.35', 'ppc'=>'0.15',
];
vp3_ad_save($db,17,$campaign,$photo);
$key = 'ad-'.$campaign['id'].'-1';
$ranked = vp3_ad_rank($db,['analysis'=>'complete','advertising_keywords'=>['brown espresso cup']]);
verify($ranked['winner']===$key && $ranked['campaign']['affiliate_url']===$campaign['affiliate_url'], 'MySQL matches product keywords and preserves affiliate parameters');
$db->beginTransaction();
$row = vp3_ad_live($db,$key,true,true);
verify($row['artwork']===$photo && $row['mime']==='image/jpeg', 'MySQL returns exact versioned artwork under row lock');
$db->commit();
$campaign['status']='paused';
$campaign['revision']=1;
vp3_ad_save($db,17,$campaign,null);
verify(vp3_ad_live($db,$key)===null,'MySQL retires the old image revision on pause');
try {
    vp3_ad_save($db,17,$campaign,null);
    throw new RuntimeException('Stale update unexpectedly succeeded');
} catch (DomainException $e) {
    verify($e->getCode()===409,'MySQL rejects stale campaign edits');
}

require_once dirname(__DIR__).'/includes/ad-payouts.php';
$db->exec("INSERT INTO users VALUES(18,1),(19,1)");
$campaign['revision']=2;$campaign['status']='active';vp3_ad_save($db,17,$campaign,null);
ad_moderate($db,17,$campaign['id'],3,true,'Review image');
verify(vp3_ad_live($db,'ad-'.$campaign['id'].'-4')===null,'MySQL platform hold overrides published state');
ad_moderate($db,17,$campaign['id'],4,false,'Reviewed');
$live=vp3_ad_live($db,'ad-'.$campaign['id'].'-5');
$row=['owner_user_id'=>18,'generation_id'=>ad_id()];
$placement=ad_tx($db,fn()=>ad_record_delivery($db,$live,$row,['advertising_keywords'=>['cup']],false));
parse_str(parse_url($placement['url'],PHP_URL_QUERY),$query);
ad_visit($db,18,$query['p'],true);ad_visit($db,18,$query['p'],true);
verify((int)$db->query('SELECT COUNT(*) FROM vp3_ad_events')->fetchColumn()===2,'MySQL repeat click has a single billable receipt');
$saving=[];
for ($i=0;$i<2;$i++) {
    $process=proc_open([PHP_BINARY,__FILE__,'--save-offer',$query['p']],[0=>['pipe','r'],1=>['pipe','w'],2=>['pipe','w']],$pipes);
    if (!is_resource($process)||trim(fgets($pipes[1]))!=='ready') throw new RuntimeException('Save worker did not start');
    $saving[]=[$process,$pipes];
}
foreach ($saving as [$process,$pipes]) {fwrite($pipes[0],"go\n");fclose($pipes[0]);}
foreach ($saving as [$process,$pipes]) {
    $error=stream_get_contents($pipes[2]);fclose($pipes[1]);fclose($pipes[2]);
    if (proc_close($process)!==0) throw new RuntimeException($error);
}
verify(count(ad_inbox_offers($db,18,'considering'))===1 && (int)ad_query($db,"SELECT COUNT(*) FROM vp3_ad_events WHERE kind='save' AND gross=0 AND share=0")->fetchColumn()===1,'concurrent shoppers saving the same placement create one free Inbox receipt');
ad_query($db,'UPDATE vp3_ad_placements SET artist=19,affiliate_bp=3500 WHERE id=?',[$query['p']]);
ad_conversion($db,17,$query['p'],'merchant-order-229',1000,false);
ad_conversion($db,17,$query['p'],'merchant-order-229',222,true,'refund-1');
verify(ad_balance($db,19)===272,'MySQL partial refund uses cumulative cent rounding');
$request=ad_id();
ad_reserve($db,17,19,$request,'manual',272,'external-229');ad_reserve($db,17,19,$request,'manual',272,'external-229');
verify(ad_balance($db,19)===0&&(int)$db->query('SELECT COUNT(*) FROM vp3_ad_payouts')->fetchColumn()===1,'MySQL retains one settled payment and exact residual balance');

ad_conversion($db,17,$query['p'],'second-settlement',2000,false);
$workers=[];
foreach(['payment-A','payment-B'] as $ref){
    $proc=proc_open([PHP_BINARY,__FILE__,'--competing-payout',$ref],[0=>['pipe','r'],1=>['pipe','w'],2=>['pipe','w']],$pipes);
    if(!is_resource($proc)||trim(fgets($pipes[1]))!=='ready')throw new RuntimeException('Payment worker did not start');
    $workers[]=[$proc,$pipes];
}
foreach($workers as [$proc,$pipes]){fwrite($pipes[0],"go\n");fclose($pipes[0]);}
$out=[];
foreach($workers as [$proc,$pipes]){
    $out[]=stream_get_contents($pipes[1]);$err=stream_get_contents($pipes[2]);fclose($pipes[1]);fclose($pipes[2]);
    if(proc_close($proc)!==0)throw new RuntimeException($err);
}
sort($out);
verify($out===['insufficient','paid']&&ad_balance($db,19)===0,'independent MySQL administrators cannot pay the same artist balance twice');


ad_confirm_external_purchase($db,17,$query['p'],'merchant-order-229');
$report=ad_revision_performance($db,17,$campaign['id'],5);
verify($report['orders']===2 && $report['commission']===2778 && $report['spend']===50 &&
    $report['saves']===1 && $report['renders']===1 && $report['clicks']===1,
    'Revision reporting counts paid and settled evidence once per order, nets outside commission reversals, and preserves cent spend');
verify(ad_performance_revisions($db,17,$campaign['id'])===[5,3,1],
    'Publication history includes live versions, excluding paused and held versions');
ad_query($db,'DELETE FROM vp3_ad_published_revisions WHERE campaign=?',[$campaign['id']]);
$campaign['revision']=5;vp3_ad_save($db,17,$campaign,null);
ad_performance_install($db);ad_performance_install($db);
verify(ad_performance_revisions($db,17,$campaign['id'])===[6,5] &&
    ad_revision_performance($db,17,$campaign['id'],5)['orders']===2 &&
    ad_revision_performance($db,17,$campaign['id'],6)['orders']===0,
    'Legacy placements keep their revision without historical pixels, and repeated upgrades keep a single baseline');
