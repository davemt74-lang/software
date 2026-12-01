<?php
declare(strict_types=1);
define('VP3_DASHBOARD_REAL_PARTICIPANT_FIXTURE',true);
require_once dirname(__DIR__).'/includes/admin-agent-report-v1.php';
$adminReportBoundaryLazy=!function_exists('vp3_agent_chat_agent_id_v380')&&!function_exists('chat_execution_v019_tool')&&!function_exists('vp3_tool_receipt_v1');
require_once __DIR__.'/fixtures/admin-agent-report-v1.php';
require_once dirname(__DIR__).'/includes/cognitive-runtime-v500.php';
require_once dirname(__DIR__).'/includes/agent-chat-runtime-v2160.php';

$checks=0;
function report_check(bool $ok,string $label):void{global $checks;if(!$ok)throw new RuntimeException($label);$checks++;}
function report_reject(callable $fn,int $code,string $label):void{try{$fn();}catch(Throwable $error){report_check((int)$error->getCode()===$code,$label.': '.$error->getMessage());return;}throw new RuntimeException($label.': accepted');}
function report_source_digest(PDO $pdo):string{
    $tables=$pdo->getAttribute(PDO::ATTR_DRIVER_NAME)==='sqlite'?$pdo->query("SELECT name FROM sqlite_master WHERE type='table' ORDER BY name")->fetchAll(PDO::FETCH_COLUMN):$pdo->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN);
    $data=[];foreach($tables as $table)if(!in_array($table,['chat_messages','chat_conversations','sqlite_sequence'],true))$data[$table]=$pdo->query('SELECT * FROM '.$table.' ORDER BY 1')->fetchAll(PDO::FETCH_ASSOC);
    return hash('sha256',json_encode($data,JSON_THROW_ON_ERROR));
}
report_check($adminReportBoundaryLazy,'Discovery-only imports leave canonical Chat helpers unloaded');
$dsn=getenv('VP3_TEST_MYSQL_DSN')?:'sqlite::memory:';$control=null;$database=null;
if(str_starts_with($dsn,'mysql:')){$control=dashboard_fixture_connect($dsn);$database='vp3_admin_report_'.bin2hex(random_bytes(5));$control->exec('CREATE DATABASE '.$database.' CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');$dsn=preg_replace('/;dbname=[^;]*/','',$dsn).';dbname='.$database;}
try{
    $pdo=dashboard_fixture_connect($dsn);admin_report_fixture_seed($pdo);$user=current_user();$principal=admin_report_fixture_principal();$ctx=dashboard_fixture_context();
    $before=report_source_digest($pdo);$message='Explain this Admin dashboard for today in America/Phoenix, with AI accounts ranked by estimated cost.';
    $send=static fn(string $q,array $extra=[]):array=>vp3_admin_report_send_v1($pdo,$user,$principal,array_replace(['message'=>$q,'conversation_id'=>71],$extra),null,$ctx);
    foreach(['Explain this dashboard','Who used the most tokens?','Which campaigns failed?','Show rewards sent','Review phone notifications','What changed in our sales?'] as $q)report_check(vp3_admin_report_request_v1($q),'Reporting request recognized: '.$q);
    foreach(['Build a new dashboard','Explain how to design analytics','Brainstorm campaign features','Play this song','Send an email','Hello'] as $q)report_check(!vp3_admin_report_request_v1($q),'Unrelated/build request does not execute: '.$q);
    report_check(vp3_admin_report_route_v1($pdo,$user,$principal,['message'=>$message]),'Reserved named Admin route is recognized');
    report_check(!vp3_admin_report_route_v1($pdo,$user,array_replace($principal,['agent_id'=>12]),['message'=>$message]),'Personal Agent does not gain platform reporting');
    report_check(!vp3_admin_report_route_v1($pdo,$user,array_replace($principal,['agent_id'=>13]),['message'=>$message]),'Another administrator principal cannot be adopted');
    report_check(!vp3_admin_report_route_v1($pdo,$user,array_replace($principal,['kind'=>'profile']),['message'=>$message]),'Profile Agent cannot request internal totals');
    report_check(!vp3_admin_report_route_v1($pdo,$user,$principal,['message'=>$message,'ephemeral_protocol'=>'working']),'Ambient protocol does not aggregate reports');
    report_check(!vp3_admin_report_route_v1($pdo,$user,$principal,['message'=>$message,'gmail_capture_v1'=>[]]),'An explicit Gmail capture keeps its own governed source route');
    report_check(!vp3_admin_report_request_v1('Email the campaign report')&&!vp3_admin_report_request_v1('Refund these sales')&&!vp3_admin_report_request_v1('Build a campaign analytics dashboard'),'Reporting does not swallow explicit business actions or development requests');
    foreach(['today'=>'today','the last 7 calendar days'=>'7d','the last 30 calendar days'=>'30d','all recorded time'=>'all'] as $phrase=>$period){$plan=vp3_admin_report_plan_v1('Explain this dashboard for '.$phrase.' in America/Phoenix','UTC',dashboard_fixture_clock());report_check($plan['options']['period']===$period&&$plan['options']['timezone']==='America/Phoenix','Explicit report period '.$period);}
    $plan=vp3_admin_report_plan_v1('Who used the most model tokens today in America/Phoenix?','UTC',dashboard_fixture_clock());
    report_check($plan['view']==='ai'&&$plan['options']['rank']==='tokens','High-token question preserves ranking');
    $week=vp3_admin_report_plan_v1('Summarize what changed this week in America/Phoenix','UTC',new DateTimeImmutable('2026-12-02 20:00:00 UTC'));
    report_check($week['options']['period']==='week'&&$week['options']['start']==='2026-11-30 07:00:00'&&$week['options']['previous_start']==='2026-11-23 07:00:00'&&$week['options']['previous_end']==='2026-11-25 20:00:00','This week uses Monday-to-date and the matching prior week');
    $anchor=vp3_admin_report_plan_v1($message.' As of 2026-11-30T19:00:00Z.','UTC',dashboard_fixture_clock());
    report_check($anchor['options']['as_of']==='2026-11-30 19:00:00'&&$anchor['options']['timezone']==='America/Phoenix','Explicit cutoff and reporting timezone remain independent');
    foreach(['Show sales this month','Show sales for the last 14 days','Show sales today and all time','Show sales in Mars/Phobos','Show churn','Read account #2 usage','Show sales since 2026-01-01','Show sales as of 2099-01-01T00:00:00Z'] as $q)report_reject(fn()=>vp3_admin_report_plan_v1($q,'UTC',dashboard_fixture_clock()),422,'Unsupported selector asks for clarification');
    $all=$send($message,['idempotency_key'=>'admin-report-test-0001']);
    report_check($all['ok']&&$all['tool_receipt']['capability']==='admin.dashboard.read'&&$all['tool_receipt']['status']==='read_complete','A verified report has a canonical read receipt');
    report_check($all['execution']['source']==='vp3_tool','No model inference or provider route is needed for exact report facts');
    report_check(str_contains($all['answer'],'USD 100.00 collected')&&str_contains($all['answer'],'EUR 30.00 collected')&&str_contains($all['answer'],'USD 85.00 net'),'Sales keep exact currency collections and refund movement');
    report_check(str_contains($all['answer'],'3 production campaigns')&&str_contains($all['answer'],'2 issuance records (5 units)')&&str_contains($all['answer'],'1 sent rewards'),'Campaigns and rewards reconcile to the dashboard');
    report_check(str_contains($all['answer'],'20,500 reported model tokens')&&str_contains($all['answer'],'14,300 VP3 tokens charged')&&str_contains($all['answer'],'USD 0.1340'),'Model tokens, actual debits and cost estimates remain separate');
    report_check(str_contains($all['answer'],'User-supplied provider keys'),'Platform funding labels distinguish users’ keys from the administrator’s keys');
    report_check(str_contains($all['answer'],'unpriced')&&str_contains($all['answer'],'balance unavailable')&&str_contains($all['answer'],'not collected revenue'),'Incomplete cost and balance coverage is explicit');
    report_check(str_contains($all['answer'],'1 qualified listens')&&str_contains($all['answer'],'20 s')&&str_contains($all['answer'],'measurements unavailable'),'Retained music and missing channel coverage are explicit');
    report_check(str_contains($all['answer'],'1 provider acceptances; 1 device display reports; 1 authenticated opens'),'Phone acceptance, display and opening remain distinct');
    report_check(vp3_admin_report_capable_v1($pdo,$user,$principal,71)&&!vp3_admin_report_capable_v1($pdo,$user,array_replace($principal,['agent_id'=>12]),72),'Discovery advertises reporting only for the live separate Admin principal');
    report_check(!str_contains(json_encode($all),'PRIVATE-')&&!isset($all['parts']),'Response excludes private source canaries and raw payload');
    $sources=array_column($all['sources'],null,'title');$source=$sources['Payments'];parse_str((string)parse_url($source['url'],PHP_URL_QUERY),$filters);
    report_check($filters['period']==='today'&&$filters['timezone']==='America/Phoenix'&&$filters['as_of']==='2026-11-30T20:00:00Z','Source links freeze the report activity cutoff');
    $detail=vp3_dashboard_records_v1($pdo,$user,$filters,['clock'=>new DateTimeImmutable('2026-12-02 UTC')]);report_check($detail['total']===3,'Opening a saved report later preserves its payment cohort');
    $q=$pdo->prepare('SELECT id,role,message,context_json,conversation_id FROM chat_messages WHERE id=?');$q->execute([$all['assistant_message_id']]);$row=$q->fetch(PDO::FETCH_ASSOC);$q->closeCursor();
    report_check($row['message']===VP3_ADMIN_REPORT_STORED_V1&&!str_contains($row['message'],'Heavy User'),'Saved prose contains a neutral receipt');
    $data=json_decode($row['context_json'],true);report_check($data['skip_brain_archive']===true&&$data['admin_report_v1']['assistant_message_id']===$all['assistant_message_id'],'Saved evidence is bound to its exact assistant message and excluded from Brain archival');
    $model=vp3_admin_report_history_v1($pdo,$user,11,71,[$row],true);report_check($model[0]['message']===VP3_ADMIN_REPORT_STORED_V1&&!str_contains(json_encode($model),'Heavy User')&&!str_contains(json_encode($model),'parts'),'General model history never receives platform evidence');
    $history=vp3_admin_report_history_v1($pdo,$user,11,71,[$row]);report_check(str_contains($history[0]['message'],'USD 100.00 collected')&&!str_contains($history[0]['context_json'],'"parts"'),'Current authorized Chat history projects evidence without releasing its raw snapshot');
    $count=(int)$pdo->query('SELECT COUNT(*) FROM chat_messages')->fetchColumn();$retry=$send($message,['idempotency_key'=>'admin-report-test-0001']);
    report_check($retry['replayed']&&$retry['assistant_message_id']===$all['assistant_message_id']&&(int)$pdo->query('SELECT COUNT(*) FROM chat_messages')->fetchColumn()===$count,'Retry does not duplicate user or assistant messages');
    report_reject(fn()=>$send('Show rewards today',['idempotency_key'=>'admin-report-test-0001']),409,'A retry identity cannot change its question');
    $new=$send('Show sales today in America/Phoenix',['conversation_id'=>0,'idempotency_key'=>'admin-report-new-chat']);$again=$send('Show sales today in America/Phoenix',['conversation_id'=>0,'idempotency_key'=>'admin-report-new-chat']);
    report_check($new['conversation_id']>73&&$new['conversation_id']===$again['conversation_id']&&$again['replayed'],'First-turn retry reuses the exact newly created Admin conversation');
    $afterStart=$send('Show sales today in America/Phoenix',['conversation_id'=>$new['conversation_id'],'idempotency_key'=>'admin-report-new-chat']);report_check($afterStart['assistant_message_id']===$new['assistant_message_id']&&$afterStart['replayed'],'A retry after the first start frame may carry the newly assigned conversation ID');
    $sentAfter=(new DateTimeImmutable('now',new DateTimeZone('UTC')))->format('Y-m-d H:i:s');$historic=$send('Show sales today in America/Phoenix. As of 2026-11-01T20:00:00Z.');$updated=$pdo->query('SELECT updated_at FROM chat_conversations WHERE id=71')->fetchColumn();report_check($updated>=$sentAfter&&str_contains($historic['answer'],'2026-11-01 20:00:00'),'A historical activity cutoff does not backdate Chat recency');
    $tokens=$send('Who used the most tokens today in America/Phoenix?');
    report_check(strpos($tokens['answer'],'Heavy User')<strpos($tokens['answer'],'Costly User')&&!str_contains($tokens['answer'],'Commerce and sales'),'AI-only question uses token ranking and only the requested report');
    foreach(['Show business growth','Show sales','Show campaigns','Show rewards','Show subscriptions','Review phone notifications','Show music listening','Show attention needed'] as $query){$response=$send($query.' today in America/Phoenix');report_check($response['tool_receipt']['status']==='read_complete','Report view: '.$query);}
    $why=$send('Why did sales fall today in America/Phoenix?');report_check(str_contains($why['answer'],'do not establish why'),'A comparison does not invent a cause');
    $clarify=$send('Show churn this week');report_check($clarify['tool_receipt']['status']==='clarification_required'&&!str_contains($clarify['answer'],'20,500'),'Unsupported requests clarify without substituting another metric');
    foreach(['ai.manage'=>'Heavy User','users.manage'=>'USD 100.00 collected','listening.view'=>'Main artist'] as $permission=>$secret){$GLOBALS['dashboardDenied'][$permission]=true;$projected=vp3_admin_report_history_v1($pdo,$user,11,71,[$row]);report_check(!str_contains(json_encode($projected),$secret)&&str_contains($projected[0]['message'],'current permissions'),'Saved section disappears after revocation: '.$permission);unset($GLOBALS['dashboardDenied']);}
    foreach(['admin.access','chat.access','account.access'] as $permission){$GLOBALS['dashboardDenied'][$permission]=true;report_reject(fn()=>$send($message),403,'Current access fence: '.$permission);$hidden=vp3_admin_report_history_v1($pdo,$user,11,71,[$row]);report_check(!str_contains(json_encode($hidden),'Heavy User'),'Revocation strips raw historical payload');unset($GLOBALS['dashboardDenied']);}
    report_reject(fn()=>vp3_admin_report_send_v1($pdo,$user,array_replace($principal,['agent_id'=>12]),['message'=>$message,'conversation_id'=>72],null,$ctx),403,'Personal Agent cannot invoke the report service directly');
    report_reject(fn()=>$send($message,['conversation_id'=>72]),403,'Admin tool cannot adopt a personal Chat');
    report_reject(fn()=>$send($message,['conversation_id'=>73]),403,'Admin tool cannot adopt another owner Chat');
    report_reject(fn()=>vp3_admin_report_send_v1($pdo,['id'=>4,'role'=>'admin'],['kind'=>'user_agent','owner_user_id'=>4,'agent_id'=>13],['message'=>$message],null,$ctx),403,'Forged cached role cannot promote a delegated manager');
    $GLOBALS['VP3_PARTICIPANT_RESOURCE_SCOPE_V1']=['owner'=>1];report_reject(fn()=>$send($message),403,'Participant scope cannot inherit Admin evidence');unset($GLOBALS['VP3_PARTICIPANT_RESOURCE_SCOPE_V1']);
    $pdo->exec('UPDATE user_agents SET is_active=0 WHERE id=11');report_reject(fn()=>$send($message),403,'Retired Admin identity fails closed');$pdo->exec('UPDATE user_agents SET is_active=1 WHERE id=11');
    $forged=$row;$forged['id']=(int)$row['id']+999;report_reject(fn()=>vp3_admin_report_project_v1($pdo,$user,$principal,71,$forged),403,'Evidence cannot be copied to another assistant message');
    report_reject(fn()=>vp3_admin_report_project_v1($pdo,$user,$principal,72,$row),403,'Evidence cannot cross Agent namespaces');
    $fabricated=$row;$fake=json_decode($fabricated['context_json'],true);$fake['admin_report_v1']['parts'][0]['lines']=['Fabricated total 999999'];$fabricated['context_json']=json_encode($fake);report_reject(fn()=>vp3_admin_report_project_v1($pdo,$user,$principal,71,$fabricated),403,'Caller-supplied report evidence must match its persisted assistant row');
    $calls=0;$changed=vp3_admin_report_send_v1($pdo,$user,$principal,['message'=>$message,'conversation_id'=>71],static function()use(&$calls){if(++$calls===3)$GLOBALS['dashboardDenied']['ai.manage']=true;},$ctx);
    report_check(!str_contains(json_encode($changed),'Heavy User'),'Revocation between read and response strips AI evidence');unset($GLOBALS['dashboardDenied']);
    $pdo->beginTransaction();report_reject(fn()=>$send($message),409,'Report does not commit a caller transaction');$pdo->rollBack();
    report_check(report_source_digest($pdo)===$before,'Report turns mutate only canonical Chat records, not business, AI, agent or music sources');
    $canonical=vp3_agent_chat_send_v2160($pdo,$user,['id'=>11],$principal,['message'=>'Show sales today in America/Phoenix','conversation_id'=>71],true,allowConnectedSites:true);
    report_check($canonical['tool_receipt']['capability']==='admin.dashboard.read'&&$canonical['execution']['source']==='vp3_tool','Actual canonical typed/voice executor routes reports before ordinary inference');
    $pdo->exec("INSERT INTO agent_commerce_payments_v800(id,order_id,status,currency,amount_cents,received_at) VALUES(90,1,'completed','usd',900,'2026-11-30 21:00:00')");
    $old=$send($message,['idempotency_key'=>'admin-report-test-0001']);report_check(str_contains($old['answer'],'USD 100.00 collected')&&!str_contains($old['answer'],'USD 109.00'),'Retry preserves the original snapshot rather than silently refreshing');
    $later=vp3_admin_report_send_v1($pdo,$user,$principal,['message'=>$message,'conversation_id'=>71],null,array_replace($ctx,['clock'=>new DateTimeImmutable('2026-11-30 22:00:00 UTC')]));
    report_check(str_contains($later['answer'],'USD 109.00 collected'),'An explicit new report refreshes its evidence');
    $pdo->exec('DROP TABLE agent_commerce_refunds_v800');$missing=$send('Show sales today in America/Phoenix');
    report_check($missing['tool_receipt']['status']==='failed'&&str_contains($missing['answer'],'data source is unavailable')&&!str_contains($missing['answer'],'USD 0.00 collected'),'Missing sales source never becomes a zero-dollar sale');
    echo 'ADMIN_AGENT_REPORT_V1=PASS ('.$checks.' checks; '.($database?'native MySQL':'SQLite').")\n";
}finally{if($control&&$database)$control->exec('DROP DATABASE '.$database);}
