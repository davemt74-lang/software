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
if(($argv[1]??'')==='--budget-render'){
    $ready=false;
    try{
        $result=ad_placement_tx($db,static function()use($db,$argv,&$ready){
            $live=vp3_ad_live($db,'ad-'.$argv[2].'-1');
            if(!$ready){echo "ready\n";flush();fgets(STDIN);$ready=true;}
            return ad_record_delivery($db,$live,['owner_user_id'=>18,'generation_id'=>ad_id()],[],false);
        });
        echo $result['id'];
    }catch(AdRenderBudgetUnavailable){echo 'capped';}
    exit;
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
$db->exec('INSERT INTO vp3_ad_wallets(brand,balance) VALUES(17,10000)');
$photo = file_get_contents(__DIR__.'/fixtures/advertising-espresso.jpg');
$campaign = [
    'id'=>bin2hex(random_bytes(16)), 'revision'=>0, 'source'=>'external', 'brand'=>'Coffee Studio',
    'product'=>'Stoneware espresso cup', 'product_url'=>'https://store.example/cup',
    'affiliate_url'=>'https://affiliate.example/shop?ref=vp3&product=cup', 'category'=>'cup',
    'keywords'=>'espresso, brown', 'status'=>'active', 'ppr'=>'0.35', 'ppc'=>'0.15',
];
vp3_ad_save($db,17,$campaign,$photo);
$key = 'ad-'.$campaign['id'].'-1';
$input=['revision'=>'1','sku'=>'BLUE-S','color_label'=>'Blue','size_label'=>'Small','regular'=>'90','stock'=>'0','availability'=>'listed'];
$variant=vp3_option_save($db,17,$campaign['id'],$input,$photo);
$watch=ad_id();
ad_query($db,'INSERT INTO vp3_shopping_watches(watch_ref,shopper,agent_id,conversation_id,message_id,asset_id,variant_id,target_cents,active,version)
    VALUES(?,18,7,11,444,0,?,7500,1,?)',[$watch,$variant,ad_id()]);
vp3_option_save($db,17,$campaign['id'],['option_id'=>$variant,'option_version'=>'1','stock'=>'1','promo'=>'74.99']+$input);
$ready=ad_row($db,'SELECT alert_epoch,alert_revision FROM vp3_shopping_watches WHERE watch_ref=?',[$watch]);
verify($ready['alert_epoch']>0&&(int)$ready['alert_revision']===2&&vp3_option_history($db,$variant)[0]['price']===7499,
    'MySQL atomically records variant price, stock and a qualifying alert');
$ranked = vp3_ad_rank($db,['analysis'=>'complete','advertising_keywords'=>['brown espresso cup']]);
verify($ranked['winner']===$key && $ranked['campaign']['affiliate_url']===$campaign['affiliate_url'], 'MySQL matches product keywords and preserves affiliate parameters');
$db->beginTransaction();
$row = vp3_ad_live($db,$key,true,true);
verify($row['artwork']===$photo && $row['mime']==='image/jpeg', 'MySQL returns exact versioned artwork under row lock');
$db->commit();
// The shopper chose this revision while stock was available. Drop the last option
// on a different connection before the original delivery commits.
$inventoryDb=new PDO(getenv('AD_TEST_DSN'),'root',getenv('AD_TEST_PASSWORD'),[
    PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_EMULATE_PREPARES=>false]);
vp3_option_save($inventoryDb,17,$campaign['id'],['option_id'=>$variant,'option_version'=>'2','stock'=>'0','promo'=>'74.99']+$input);
$unavailable=vp3_ad_rank($db,['analysis'=>'complete','advertising_keywords'=>['brown espresso cup']]);
verify(empty($unavailable['winner'])&&in_array('stock',ad_owner_delivery_status($db,17,time())[$campaign['id']]['blockers'],true),
    'Sold-out inventory is excluded from live ranking and explained in the owner view');
$stockBlocked=false;
try{
    ad_placement_tx($db,fn()=>ad_record_delivery($db,$row,['owner_user_id'=>18,'generation_id'=>ad_id()],[],false));
}catch(AdRenderBudgetUnavailable $error){$stockBlocked=true;}
verify($stockBlocked&&(int)$db->query('SELECT COUNT(*) FROM vp3_ad_placements')->fetchColumn()===0
    &&(int)$db->query('SELECT COUNT(*) FROM vp3_ad_wallet_entries')->fetchColumn()===0
    &&(int)$db->query('SELECT balance FROM vp3_ad_wallets WHERE brand=17')->fetchColumn()===10000,
    'A competing stock change leaves the original placement and wallet untouched');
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
ad_query($db,'UPDATE vp3_ad_offers SET message_id=42 WHERE placement=?',[$query['p']]);
$recent=ad_tx($db,fn()=>vp3_ad_recent_campaigns($db,18,'new-product',time(),$campaign['id']));
verify(isset($recent[$campaign['id']])&&!vp3_ad_recent_campaigns($db,18,$row['generation_id'],time())
    &&!vp3_ad_recent_campaigns($db,19,'new-product',time()),'MySQL locks the recent campaign and preserves same-product retries and shopper isolation');
ad_query($db,'UPDATE vp3_ad_offers SET message_id=NULL WHERE placement=?',[$query['p']]);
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
    if(proc_close($proc)!==0)throw new RuntimeException($out." ".$err);
}
sort($out);
verify($out===['insufficient','paid']&&ad_balance($db,19)===0,'independent MySQL administrators cannot pay the same artist balance twice');


ad_remove_considering($db,18,$query['p']);
verify(!ad_inbox_offers($db,18,'considering')&&ad_save_offer($db,18,$query['p'])==='In Considering',
    'MySQL re-saving an archived offer restores the bookmark');
foreach([1,2] as $asset){
    ad_query($db,"INSERT INTO vp3_try_on_looks(owner_user_id,asset_id,generation_id,agent_id,conversation_id,placement,finished_at,notes,version)
        VALUES(18,?,?,7,11,?,?,'private',?)",[$asset,ad_id(),$query['p'],time(),ad_id()]);
}
ad_confirm_external_purchase($db,17,$query['p'],'merchant-order-229');
$report=ad_revision_performance($db,17,$campaign['id'],5);
verify($report['fittings']===2 && $report['tried']===1 && $report['tried_saved']===1 && $report['tried_purchased']===1
    && $report['fitting_rate']==100 && ad_revision_performance($db,17,$campaign['id'],3)['fittings']===0,
    'MySQL counts each tried placement once per published revision');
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


$limited=array_replace($campaign,['id'=>ad_id(),'revision'=>0,'ppr'=>'0.25','ppc'=>'0.10',
    'budget_version'=>'0','daily_cap'=>'0.30','lifetime_cap'=>'0.30']);
vp3_ad_save($db,17,$limited,$photo);$id=$limited['id'];
$workers=[];
for($i=0;$i<2;$i++){
    $proc=proc_open([PHP_BINARY,__FILE__,'--budget-render',$id],[0=>['pipe','r'],1=>['pipe','w'],2=>['pipe','w']],$pipes);
    if(!is_resource($proc)||trim(fgets($pipes[1]))!=='ready')throw new RuntimeException('Budget worker did not start');
    $workers[]=[$proc,$pipes];
}
foreach($workers as [$proc,$pipes]){fwrite($pipes[0],"go\n");fclose($pipes[0]);}
$out=[];
foreach($workers as [$proc,$pipes]){
    $out[]=stream_get_contents($pipes[1]);$err=stream_get_contents($pipes[2]);fclose($pipes[1]);fclose($pipes[2]);
    if(proc_close($proc)!==0)throw new RuntimeException(end($out)." ".$err);
}
$tokens=array_values(array_filter($out,static fn($value)=>preg_match('/^[a-f0-9]{32}$/D',$value)));
verify(count($tokens)===1&&in_array('capped',$out,true)&&
    (int)ad_query($db,'SELECT COUNT(*) FROM vp3_ad_placements WHERE campaign=?',[$id])->fetchColumn()===1,
    'Two independent try-ons with stale snapshots race for $0.30: exactly one $0.25 placement commits');
$token=$tokens[0];
vp3_ad_save($db,17,array_replace($limited,['revision'=>1]),null);
verify(ad_visit($db,18,$token,true)===$limited['affiliate_url'],'the old affiliate destination still works');
ad_visit($db,18,$token,true);
ad_confirm_external_purchase($db,17,$token,'budget-order');
$m=ad_revision_performance($db,17,$id,1);$b=ad_budget_read($db,$id);
verify($m['spend']===25&&$m['clicks']===1&&$m['orders']===1&&
    ad_revision_performance($db,17,$id,2)['orders']===0&&(int)$b['spent']===25&&(int)$b['day_spent']===25,
    'Revision 2 keeps both limits. Revision 1 receives the free click and order without another debit');
ad_budget_save($db,17,$id,['daily_cap'=>'0.30','lifetime_cap'=>'','budget_version'=>1]);
try{ad_budget_save($db,18,$id,['daily_cap'=>'','lifetime_cap'=>'','budget_version'=>2]);throw new RuntimeException('Foreign edit accepted');}
catch(DomainException $e){verify($e->getCode()===404,'foreign brand cannot edit caps');}
try{ad_budget_save($db,17,$id,['daily_cap'=>'','lifetime_cap'=>'','budget_version'=>1]);throw new RuntimeException('Stale edit accepted');}
catch(DomainException $e){verify($e->getCode()===409,'stale budget settings cannot overwrite edits');}
$day=ad_utc_day(time());
ad_query($db,'UPDATE vp3_ad_budgets SET day_start=? WHERE campaign=?',[$day-86400,$id]);
$live=vp3_ad_live($db,'ad-'.$id.'-2');
ad_tx($db,fn()=>ad_record_delivery($db,$live,['owner_user_id'=>18,'generation_id'=>ad_id()],[],false));
$b=ad_budget_read($db,$id);
verify((int)$b['day_start']===$day&&(int)$b['day_spent']===25&&(int)$b['spent']===50,
    'First render of a new UTC day resets only daily spend');
ad_budget_install($db);
verify((int)ad_budget_read($db,$id)['spent']===50,'repeat upgrade preserves the budget');
ad_query($db,'DELETE FROM vp3_ad_budgets WHERE campaign=?',[$id]);ad_budget_install($db);
verify((int)ad_budget_read($db,$id)['spent']===50,'upgrading an older campaign imports its full posted spend');


$brand=27;
$db->exec("INSERT INTO users VALUES(27,1)");
$one=array_replace($limited,['id'=>ad_id(),'daily_cap'=>'','lifetime_cap'=>'']);
$two=array_replace($one,['id'=>ad_id()]);
foreach([$one,$two] as $creative)vp3_ad_save($db,$brand,$creative,$photo);
ad_query($db,'UPDATE vp3_ad_wallets SET balance=30,after_deposit=30 WHERE brand=?',[$brand]);
$workers=[];
foreach([$one,$two] as $creative){
    $proc=proc_open([PHP_BINARY,__FILE__,'--budget-render',$creative['id']],[0=>['pipe','r'],1=>['pipe','w'],2=>['pipe','w']],$pipes);
    if(!is_resource($proc)||trim(fgets($pipes[1]))!=='ready')throw new RuntimeException('Shared-funds worker did not start');
    $workers[]=[$proc,$pipes];
}
foreach($workers as [$proc,$pipes]){fwrite($pipes[0],"go\n");fclose($pipes[0]);}
$tokens=[];
foreach($workers as [$proc,$pipes]){
    $out=stream_get_contents($pipes[1]);$err=stream_get_contents($pipes[2]);fclose($pipes[1]);fclose($pipes[2]);
    if(proc_close($proc)!==0)throw new RuntimeException($out." ".$err);
    if($out!=='capped')$tokens[]=$out;
}
verify(count($tokens)===1 && (int)ad_row($db,'SELECT balance FROM vp3_ad_wallets WHERE brand=?',[$brand])['balance']===5
    && count(ad_funds_history($db,$brand))===1,'Two campaigns compete for $0.30 and only one $0.25 render debits the shared brand balance');
verify(ad_visit($db,18,$tokens[0],true)===$one['affiliate_url'] && count(ad_funds_history($db,$brand))===1,
    'Existing affiliate link works when PPC exceeds available funds');

require __DIR__.'/ad-prepaid.php';
// Campaign A has exhausted today's cap. Both campaigns need $0.25 and share $0.05.
$todaySpent=(int)ad_budget_read($db,$one['id'])['day_spent'];
ad_budget_save($db,$brand,$one['id'],['budget_version'=>1,'daily_cap'=>number_format($todaySpent/100,2,'.',''),'lifetime_cap'=>'']);
$status=static fn()=>ad_owner_delivery_status($db,$brand,time());
$before=$status();
verify($before[$one['id']]['blockers']===['funds','daily'] && $before[$two['id']]['blockers']===['funds'],
    'Before top-up A shows funds and daily cap together, B shows only funds');
verify(count(ad_owner_delivery_status($db,18,time()))===0,'another owner cannot read either status');
$recovery=ad_id();ad_query($db,'INSERT INTO vp3_ad_deposits(id,brand,amount,live,created_at) VALUES(?,27,100,1,?)',[$recovery,time()]);
$paid=array_replace($object,['amount_total'=>100,'id'=>'cs_recovery','payment_intent'=>'pi_recovery','client_reference_id'=>$recovery,
    'metadata'=>['vp3_kind'=>'advertising_funds','vp3_deposit'=>$recovery,'vp3_brand'=>'27']]);
$send('checkout.session.completed',$paid);$send('checkout.session.completed',$paid);
$after=$status();
verify($after[$one['id']]['blockers']===['daily'] && $after[$two['id']]['blockers']===[] &&
    (int)$after[$two['id']]['balance']===105 && count(ad_funds_history($db,$brand))===2,
    'Replayed signed top-up leaves $1.05, A still capped, B ready; reads create no charges');
$funded=ad_row($db,'SELECT * FROM vp3_ad_recoveries WHERE deposit=?',[$recovery]);
$snapshot=array_column(json_decode($funded['snapshot'],true),null,'id');
verify((int)$funded['balance']===105 && $funded['placement']===null && $snapshot[$one['id']]['blockers']===['daily']
    && $snapshot[$two['id']]['blockers']===[],'a single live deposit captures both campaign outcomes before any Chat is open');
verify(!ad_row($db,'SELECT deposit FROM vp3_ad_recoveries WHERE deposit=?',[$test]),'test mode never creates a recovery card');
$match=vp3_ad_rank($db,['analysis'=>'complete','advertising_keywords'=>['cup']],null,false,18,true);
$eligible=array_column($match['eligible'],'id');
verify(!in_array('ad-'.$one['id'].'-1',$eligible,true) && in_array('ad-'.$two['id'].'-1',$eligible,true),
    'Live shopper ranking agrees with both delivery statuses after funding');
try {
    $blocked=vp3_ad_live($db,'ad-'.$one['id'].'-1');
    ad_placement_tx($db,fn()=>ad_record_delivery($db,$blocked,['owner_user_id'=>18,'generation_id'=>ad_id()],[],false));
    throw new RuntimeException('Daily-capped campaign delivered after top-up');
} catch (AdRenderBudgetUnavailable) {}
$live=vp3_ad_live($db,'ad-'.$two['id'].'-1');
ad_placement_tx($db,fn()=>ad_record_delivery($db,$live,['owner_user_id'=>18,'generation_id'=>ad_id()],[],false));
verify((int)ad_row($db,'SELECT balance FROM vp3_ad_wallets WHERE brand=27')['balance']===80,
    'After top-up only campaign B delivers; its $0.25 render leaves $0.80');

$ppcOnly=array_replace($one,['id'=>ad_id(),'ppr'=>'0.00','ppc'=>'0.90','category'=>'jacket','keywords'=>'jacket']);
vp3_ad_save($db,27,$ppcOnly,$photo);
$live=vp3_ad_live($db,'ad-'.$ppcOnly['id'].'-1');
$observation=['analysis'=>'complete','advertising_keywords'=>['jacket'],'winner'=>null,'eligible'=>[]];
verify(vp3_ad_rank($db,$observation)['winner']===null,'an unfunded PPC-only campaign cannot publish free ad inventory');
try{
    ad_placement_tx($db,fn()=>ad_record_delivery($db,$live,['owner_user_id'=>18,'generation_id'=>ad_id()],[],false));
    throw new RuntimeException('Unaffordable PPC-only placement accepted');
}catch(AdRenderBudgetUnavailable){}
ad_query($db,'UPDATE vp3_ad_wallets SET balance=100 WHERE brand=27');
$placement=ad_placement_tx($db,fn()=>ad_record_delivery($db,$live,['owner_user_id'=>18,'generation_id'=>ad_id()],[],false));
verify((int)ad_row($db,'SELECT balance FROM vp3_ad_wallets WHERE brand=27')['balance']===100,'eligible PPC-only render is free');
ad_visit($db,18,$placement['id'],true);
verify((int)ad_row($db,'SELECT balance FROM vp3_ad_wallets WHERE brand=27')['balance']===10,'PPC-only campaign debits once on the actual click');

$first=ad_row($db,'SELECT * FROM vp3_ad_recoveries WHERE deposit=?',[$recovery]);
verify($first['placement']!==$placement['id'] && (int)$first['delivery_balance']===80 && (int)$first['charge']===25,
    'first delivery proof survives subsequent clicks and renders while Chat is closed');
$history=ad_campaign_deliveries($db,$brand,$ppcOnly['id']);
verify(count($history['rows'])===1 && (int)$history['rows'][0]['gross']===0 && (int)$history['rows'][0]['clicks']===1
    && ad_render_details($db,$brand,$history['rows'][0]['id'])['click_spend']===90,'delivery history includes the free render and attributes the paid click to it');
$ppcStatus=$status()[$ppcOnly['id']];
verify($ppcStatus['cost']===90 && $ppcStatus['blockers']===['funds'],'PPC-only status uses the click bid');
ad_query($db,"UPDATE vp3_ad_campaigns_v1 SET status='paused',product_id=987 WHERE id=?",[$one['id']]);
ad_query($db,'UPDATE vp3_ad_budgets SET lifetime_cap=0,paused=1 WHERE campaign=?',[$one['id']]);
ad_moderate($db,17,$one['id'],1,true,'Verify offer terms');
ad_query($db,'UPDATE users SET is_active=0 WHERE id=?',[$brand]);
$stacked=$status()[$one['id']];
verify($stacked['blockers']===['account','paused','hold','product','funds','budget_pause','daily','lifetime'] &&
    $stacked['hold_reason']==='Verify offer terms','all eight simultaneous blockers and the moderation reason survive');
ad_query($db,'UPDATE users SET is_active=1 WHERE id=?',[$brand]);
ad_query($db,"UPDATE vp3_ad_campaigns_v1 SET status='draft',product_id=NULL,ppr=0,ppc=0 WHERE id=?",[$one['id']]);
verify($status()[$one['id']]['blockers']===['draft','hold','budget_pause'],'zero bids ignore monetary blockers while publication, moderation and pause still apply');
ad_query($db,'UPDATE vp3_ad_budgets SET daily_cap=25,day_start=?,day_spent=25 WHERE campaign=?',[ad_utc_day(time()),$two['id']]);
$nextDay=ad_owner_delivery_status($db,$brand,ad_utc_day(time())+86400);
verify(in_array('daily',$status()[$two['id']]['blockers'],true) && $nextDay[$two['id']]['blockers']===['funds'],
    'UTC reset clears only daily spend without modifying stored counters');
