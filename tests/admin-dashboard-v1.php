<?php
declare(strict_types=1);
require_once __DIR__.'/fixtures/admin-dashboard-v1.php';
require_once dirname(__DIR__).'/includes/admin-dashboard-ui-v1.php';

$checks=0;
function dashboard_check(bool $ok,string $label):void{global $checks;if(!$ok)throw new RuntimeException($label);$checks++;}
function dashboard_reject(callable $fn,int $code,string $label):void{try{$fn();}catch(Throwable $error){dashboard_check((int)$error->getCode()===$code,$label.': unexpected error '.$error->getMessage());return;}throw new RuntimeException($label.': accepted');}
function dashboard_digest(PDO $pdo):string{
    $tables=$pdo->getAttribute(PDO::ATTR_DRIVER_NAME)==='sqlite'?$pdo->query("SELECT name FROM sqlite_master WHERE type='table' ORDER BY name")->fetchAll(PDO::FETCH_COLUMN):$pdo->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN);
    $rows=[];foreach($tables as $table)$rows[$table]=$pdo->query('SELECT * FROM '.$table.' ORDER BY 1')->fetchAll(PDO::FETCH_ASSOC);
    return hash('sha256',json_encode($rows,JSON_THROW_ON_ERROR));
}
$dsn=getenv('VP3_TEST_MYSQL_DSN')?:'sqlite::memory:';$database=null;$control=null;
if(str_starts_with($dsn,'mysql:')){
    $control=dashboard_fixture_connect($dsn);$database='vp3_dashboard_'.bin2hex(random_bytes(5));
    $control->exec('CREATE DATABASE '.$database.' CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');
    $dsn=preg_replace('/;dbname=[^;]*/','',$dsn).';dbname='.$database;
}
try{
    $pdo=dashboard_fixture_connect($dsn);dashboard_fixture_seed($pdo);$ctx=dashboard_fixture_context();$owner=current_user();
    $input=['period'=>'today','timezone'=>'America/Phoenix'];$before=dashboard_digest($pdo);
    if(!$database)$pdo->exec('PRAGMA query_only=ON');
    $r=vp3_dashboard_report_v1($pdo,$owner,$input,$ctx);$g=$r['groups'];
    dashboard_check(array_unique(array_column($g,'state'))===['ready'],'All seeded report sections are available');
    dashboard_check($r['options']['start']==='2026-11-30 07:00:00'&&$r['options']['previous_start']==='2026-11-29 07:00:00','Phoenix midnight and comparable prior period use UTC bounds');
    dashboard_check($g['users']['current']===['total'=>4,'active'=>3],'Current accounts exclude future-dated records');
    dashboard_check($g['users']['created']['current']['new_users']===2&&$g['users']['logins']['signed_in']===2,'Inclusive midnight and recorded logins have distinct counts');
    dashboard_check(array_sum(array_column($g['users']['trend'],'count'))===2,'Daily chart reconciles with new account count');
    dashboard_check($g['merchants']['current']===['total'=>2,'active'=>1]&&$g['merchants']['locations']===['total'=>2,'active'=>1],'Sandbox merchants and their locations are excluded');
    dashboard_check($g['products']['current']===['total'=>2,'active'=>1],'Active commerce inventory is separate from reward definitions');
    $money=array_column($g['sales']['money']['current'],null,'currency');
    dashboard_check(array_keys($money)===['EUR','USD'],'Currencies remain separate and normalize case');
    dashboard_check($money['USD']['gross_cents']===10000&&$money['USD']['paid_orders']===1,'Installments count one paid order and ignore pending payments');
    dashboard_check($money['USD']['refund_cents']===1500&&$money['USD']['net_cents']===8500,'Refunds of older orders count in the refund period');
    dashboard_check($money['USD']['average_collected_cents']==10000&&$money['EUR']['net_cents']===3000,'Average collected uses distinct paid orders');
    dashboard_check($g['sales']['orders']['current']['placed']===3&&str_contains($g['sales']['coverage'],'test/live'),'Order count is independent of collection and exposes unclassified test mode');
    dashboard_check($g['campaigns']['current']===['total'=>3,'draft'=>1,'active'=>1,'completed'=>1],'Production campaign status inventory excludes sandbox');
    dashboard_check($g['campaigns']['deliveries']['current']===['sent'=>2,'recipients'=>2]&&$g['campaigns']['cohort']['current']===['delivered'=>1,'viewed'=>1],'Delivery and view reports follow the sent cohort');
    dashboard_check($g['campaigns']['failures']['current']['failed']===2,'Never-sent failures are still visible by failure time');
    dashboard_check($g['rewards']['issued']['current']===['issued'=>2,'units'=>5]&&$g['rewards']['sent']['current']['sent']===1,'Reward issuances, units and sends remain distinct');
    dashboard_check($g['rewards']['claimed']['current']===['redemptions'=>1,'redeemed_rewards'=>1,'redeemed_units'=>2],'Reversed, sandbox and mismatched claims do not inflate redemptions');
    dashboard_check($g['rewards']['current']===['total'=>4,'expired'=>1,'outstanding_units'=>4],'Outstanding units exclude expired retained quantities');
    $ai=$g['ai'];
    dashboard_check($ai['activity']['current']['entries']===8&&$ai['activity']['current']['model_tokens']===20500,'Canonical projection deduplicates both explicit and in-progress service links');
    dashboard_check($ai['debits']['current']['charged_tokens']===14300&&$ai['activity']['current']['known_cost_micros']===134000,'Actual token debits and known execution cost use independent sources');
    dashboard_check($ai['activity']['current']['unknown_cost_requests']===3&&$ai['activity']['current']['unknown_usage_requests']===2&&$ai['activity']['current']['historical_debits']===1,'Unknown estimates, omitted legacy usage and historical debits stay explicit');
    dashboard_check($ai['leaders'][0]['user_id']===3&&$ai['leaders'][1]['token_spike']&&$ai['leaders'][1]['previous']['model_tokens']===1000,'Cost ranking differs from tokens and flags a measured rise');
    dashboard_check($ai['leaders'][0]['balance']['status']==='unavailable','Missing balance schema does not fabricate zero remaining tokens');
    dashboard_check(array_sum(array_column($ai['funding'],'model_tokens'))===20500&&array_sum(array_column($ai['specialists'],'model_tokens'))===20500,'Funding and specialist breakdowns reconcile including unattributed history');
    $byTokens=vp3_dashboard_report_v1($pdo,$owner,$input+['rank'=>'tokens'],$ctx);
    dashboard_check($byTokens['groups']['ai']['leaders'][0]['user_id']===2,'Token ranking finds the high-token account');
    dashboard_check($g['subscriptions']['current']['accounts']===4&&$g['subscriptions']['paid']['paid_accounts']===2,'Complimentary and trial accounts remain separate from production paid accounts');
    dashboard_check($g['subscriptions']['paid']['unpriced_contracts']===1&&$g['subscriptions']['attention']['payment_attention']===1,'Missing immutable prices and past-due production payments need attention');
    $mrr=array_column($g['subscriptions']['runRate'],'mrr_cents','currency');
    dashboard_check($mrr===['EUR'=>900,'USD'=>1000],'MRR normalizes annual prices and never combines currencies');
    dashboard_check($g['operations']['jobs']['current']['failed']===1&&$g['operations']['jobs']['current']['expired_leases']===1,'Current job failures and expired executing leases are distinct');
    dashboard_check($g['operations']['push']['cohort']===['queued_events'=>2,'failed'=>1,'provider_accepted'=>1,'device_reported'=>1,'opened'=>1],'Phone receipt observations use the selected enqueue cohort');
    dashboard_check($g['operations']['worker']['state']==='fresh','Worker status uses a read-only observation');
    dashboard_check($g['music']['report']['summary']['qualified_plays']===1&&$g['music']['report']['summary']['listening_ms']===20000,'Music reads retained canonical audience totals');
    dashboard_check($g['music']['report']['channels']['provider']===null,'Missing music channel is unavailable, not zero');
    foreach(['week','7d','30d','all'] as $period){$all=vp3_dashboard_report_v1($pdo,$owner,['period'=>$period,'timezone'=>'America/Phoenix'],$ctx);dashboard_check($all['groups']['users']['state']==='ready','Supported report period '.$period);}
    dashboard_check($all['groups']['ai']['activity']['previous']===null&&!$all['groups']['ai']['leaders'][0]['token_spike'],'All time has no invented comparison or spike');
    $dst=vp3_dashboard_options_v1(['period'=>'today','timezone'=>'America/New_York'],new DateTimeImmutable('2026-11-01 20:00:00 UTC'));
    dashboard_check($dst['start']==='2026-11-01 04:00:00'&&$dst['previous_end']==='2026-10-31 19:00:00','DST comparisons retain the same local time of day');
    foreach([['period'=>'quarter'],['timezone'=>'Mars'],['rank'=>[]],['period'=>[]]] as $bad)dashboard_reject(fn()=>vp3_dashboard_options_v1($bad),422,'Unsupported filters reject safely');
    foreach(array_keys(vp3_dashboard_record_catalog_v1()) as $kind){$detail=vp3_dashboard_records_v1($pdo,$owner,$input+['kind'=>$kind],$ctx);dashboard_check(count($detail['rows'])<=25&&!str_contains(json_encode($detail),'PRIVATE-'),'Safe record projection '.$kind);}
    $details=vp3_dashboard_records_v1($pdo,$owner,$input+['kind'=>'payments'],$ctx);
    dashboard_check($details['total']===3&&array_sum(array_column($details['rows'],'amount_cents'))===13000,'Payment drilldown reconciles with all currency totals');
    dashboard_check(vp3_dashboard_records_v1($pdo,$owner,$input+['kind'=>'delivery_failures'],$ctx)['total']===2,'Failure drilldown includes unsent failures');
    $usage=vp3_dashboard_records_v1($pdo,$owner,$input+['kind'=>'usage','account'=>'2'],$ctx);
    dashboard_check($usage['total']===7&&array_sum(array_column($usage['rows'],'model_tokens'))===19700,'Account usage drilldown preserves exact selected dates and account');
    $exact=vp3_dashboard_records_v1($pdo,$owner,$input+['kind'=>'usage','record'=>'4','origin'=>'subscription'],$ctx);
    dashboard_check($exact['total']===1&&$exact['rows'][0]['origin']==='subscription','Overlapping execution/debit IDs require exact origin');
    dashboard_reject(fn()=>vp3_dashboard_records_v1($pdo,$owner,$input+['kind'=>'usage','record'=>'4'],$ctx),422,'Ambiguous usage IDs reject');
    foreach([['kind'=>'payments;DELETE'],['kind'=>'users','status'=>"active' OR 1=1"],['kind'=>'users','page'=>[]],['kind'=>'usage','account'=>'-1']] as $bad)dashboard_reject(fn()=>vp3_dashboard_records_v1($pdo,$owner,$bad,$ctx),422,'Malformed drilldown rejects');
    $delegated=vp3_dashboard_report_v1($pdo,['id'=>4],$input,$ctx);
    dashboard_check(array_unique(array_column($delegated['groups'],'state'))===['restricted'],'Delegated admin navigation grants no platform-wide data');
    dashboard_reject(fn()=>vp3_dashboard_records_v1($pdo,['id'=>4],['kind'=>'users'],$ctx),403,'Delegated admin cannot bypass drilldown permission');
    dashboard_reject(fn()=>vp3_dashboard_report_v1($pdo,['id'=>3,'role'=>'admin'],$input,$ctx),403,'Cached fake role cannot restore an inactive account');
    $GLOBALS['dashboardParticipant']=['id'=>1];dashboard_reject(fn()=>vp3_dashboard_report_v1($pdo,$owner,$input,$ctx),403,'Participant context cannot inherit admin data');unset($GLOBALS['dashboardParticipant']);
    $revoked=vp3_dashboard_report_v1($pdo,$owner,$input,array_merge($ctx,['before_release'=>static function(){ $GLOBALS['dashboardDenied']['ai.manage']=true; }]));
    dashboard_check($revoked['groups']['ai']['state']==='restricted'&&!isset($revoked['groups']['ai']['leaders']),'Permission revoked while reading removes private totals');unset($GLOBALS['dashboardDenied']);
    dashboard_reject(fn()=>vp3_dashboard_records_v1($pdo,$owner,['kind'=>'users'],array_merge($ctx,['before_release'=>static function(){ $GLOBALS['dashboardDenied']['users.manage']=true; }])),403,'Drilldown rechecks authority before release');unset($GLOBALS['dashboardDenied']);
    $pdo->beginTransaction();dashboard_reject(fn()=>vp3_dashboard_report_v1($pdo,$owner,$input,$ctx),409,'Caller transactions are never committed by report');$pdo->rollBack();
    dashboard_check(dashboard_digest($pdo)===$before,'Repeated dashboard and record reads leave every source unchanged');
    dashboard_check(!str_contains(json_encode($r),'PRIVATE-'),'Aggregate report excludes private fields and credential canaries');
    dashboard_check(vp3_dashboard_money_v1(-8500,'USD')==='USD −85.00'&&vp3_dashboard_cost_v1(1)==='< USD 0.0001','Money formatting preserves signed cents and tiny known costs');
    ob_start();$dashboard=$r;require dirname(__DIR__).'/admin/_dashboard-v1.php';$html=ob_get_clean();
    dashboard_check(str_contains($html,'Heavy User')&&str_contains($html,'Campaign delivery')&&str_contains($html,'Usage rise')&&!str_contains($html,'PRIVATE-'),'Actual dashboard template renders checked sections and attention records');
    if(!$database)$pdo->exec('PRAGMA query_only=OFF');
    $pdo->exec("UPDATE reward_issuances SET expires_at='2026-11-30 20:00:00' WHERE id=5");
    $boundary=vp3_dashboard_report_v1($pdo,$owner,$input,$ctx);
    dashboard_check($boundary['groups']['rewards']['current']['expired']===2&&$boundary['groups']['rewards']['current']['outstanding_units']===3,'Reward expiration is exclusive at the exact snapshot boundary');
    $pdo->exec("INSERT INTO billing_subscriptions VALUES(99,2,1,'stripe','annual-usd','active',0,'2026-11-01 12:00:00','{\"livemode\":\"true\"}')");
    $mode=vp3_dashboard_report_v1($pdo,$owner,$input,$ctx);
    dashboard_check($mode['groups']['subscriptions']['paid']['contracts']===3,'String true cannot masquerade as production billing evidence');
    for($id=10;$id<40;$id++)$pdo->exec("INSERT INTO users(id,display_name,role,is_active,created_at) VALUES($id,'Paged $id','member',1,'2026-11-30 09:00:00')");
    $first=vp3_dashboard_records_v1($pdo,$owner,$input+['kind'=>'users'],$ctx);$second=vp3_dashboard_records_v1($pdo,$owner,$input+['kind'=>'users','page'=>'2'],$ctx);
    dashboard_check($first['total']===32&&count($first['rows'])===25&&count($second['rows'])===7&&!array_intersect(array_column($first['rows'],'id'),array_column($second['rows'],'id')),'Stable 25-record pages have no duplication at tied timestamps');
    $pdo->exec('DROP TABLE agent_commerce_refunds_v800');
    $missing=vp3_dashboard_report_v1($pdo,$owner,$input,$ctx);
    dashboard_check($missing['groups']['sales']['state']==='unavailable'&&!isset($missing['groups']['sales']['money'])&&$missing['groups']['ai']['state']==='ready','Missing sales source does not become zero or hide other sections');
    dashboard_reject(fn()=>vp3_dashboard_number_v1('9007199254740992'),0,'Overflow rejects instead of rounding');
    echo 'ADMIN_DASHBOARD_V1=PASS ('.$checks.' checks; '.($database?'native MySQL':'SQLite read-only').")\n";
}finally{if($control&&$database)$control->exec('DROP DATABASE '.$database);}
