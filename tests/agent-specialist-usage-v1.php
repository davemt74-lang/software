<?php
declare(strict_types=1);

require_once __DIR__.'/../includes/agent-specialist-usage-v1.php';
require_once __DIR__.'/../includes/ai-direct-account-v1.php';

function db(): PDO{return $GLOBALS['usageDb'];}
function table_exists(string $table): bool
{
    $pdo=db();$query=$pdo->prepare($pdo->getAttribute(PDO::ATTR_DRIVER_NAME)==='sqlite'
        ?"SELECT name FROM sqlite_master WHERE type='table' AND name=?"
        :'SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=?');
    $query->execute([$table]);return (bool)$query->fetchColumn();
}
function column_exists(string $table,string $column): bool
{
    $pdo=db();
    if($pdo->getAttribute(PDO::ATTR_DRIVER_NAME)==='sqlite')return in_array($column,array_column($pdo->query('PRAGMA table_info('.$table.')')->fetchAll(PDO::FETCH_ASSOC),'name'),true);
    $query=$pdo->prepare('SELECT COLUMN_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=? AND COLUMN_NAME=?');
    $query->execute([$table,$column]);return (bool)$query->fetchColumn();
}
function agent_runtime_v125_trace_id(): string{return 'private-shared-trace-canary';}
function usage_check(bool $condition,string $message): void
{
    if(!$condition)throw new RuntimeException($message);
    $GLOBALS['usageChecks']++;
}
function usage_index(array $rows): array{return array_column($rows,null,'key');}
function usage_snapshot(PDO $pdo): string
{
    $tables=$pdo->getAttribute(PDO::ATTR_DRIVER_NAME)==='sqlite'
        ?$pdo->query("SELECT name FROM sqlite_master WHERE type='table' ORDER BY name")->fetchAll(PDO::FETCH_COLUMN)
        :$pdo->query('SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() ORDER BY TABLE_NAME')->fetchAll(PDO::FETCH_COLUMN);
    $data=[];
    foreach($tables as $table){
        $rows=array_map(static fn(array $row):string=>json_encode($row,JSON_THROW_ON_ERROR),$pdo->query('SELECT * FROM '.$table)->fetchAll(PDO::FETCH_ASSOC));
        sort($rows,SORT_STRING);$data[$table]=$rows;
    }
    return hash('sha256',json_encode($data,JSON_THROW_ON_ERROR));
}

$GLOBALS['usageChecks']=0;$mysql=($argv[1]??'')==='mysql';$database='vp3_specialist_usage_'.bin2hex(random_bytes(6));
$pdo=$GLOBALS['usageDb']=new PDO($mysql?(getenv('VP3_TEST_MYSQL_DSN')?:throw new RuntimeException('MySQL DSN required.')):'sqlite::memory:',
    $mysql?(getenv('VP3_TEST_MYSQL_USER')?:'root'):null,$mysql?(getenv('VP3_TEST_MYSQL_PASS')?:''):null,
    [PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC,PDO::ATTR_EMULATE_PREPARES=>false]);
if($mysql){$pdo->exec('CREATE DATABASE '.$database);$pdo->exec('USE '.$database);$pdo->exec("SET time_zone='+09:00'");}
$originalTimezone=date_default_timezone_get();date_default_timezone_set('Pacific/Honolulu');
$now=new DateTimeImmutable('2026-11-29 12:00:00',new DateTimeZone('UTC'));
$read=static function(array $options=[],int $owner=1,array $extra=[])use($pdo,$now,$mysql):array{
    if(!$mysql)$pdo->exec('PRAGMA query_only=ON');
    try{return vp3_specialist_usage_report_v1($pdo,['id'=>$owner]+$extra,$options,$now);}
    finally{if(!$mysql)$pdo->exec('PRAGMA query_only=OFF');}
};
try{
    $missing=$read(['period'=>'month']);
    usage_check(!$missing['available']&&$missing['period']['status']==='usage_unavailable','Missing ledgers must be explicitly unavailable.');
    usage_check($missing['summary']['executions']===null&&$missing['summary']['cloud_tokens']===null,'Missing storage must not invent zero activity.');
    usage_check($missing['balance']['available']===null&&!$missing['balance']['unlimited'],'Missing balance storage is not free or Unlimited.');

    $config=['ai_cost_rates'=>['openai:priced'=>['input_per_million_usd'=>2,'output_per_million_usd'=>8]]];
    $auto=$mysql?'BIGINT NOT NULL AUTO_INCREMENT PRIMARY KEY':'INTEGER PRIMARY KEY AUTOINCREMENT';
    $pdo->exec('CREATE TABLE users(id INTEGER PRIMARY KEY,role VARCHAR(20),is_active INTEGER)');
    for($i=1;$i<=8;$i++)$pdo->prepare("INSERT INTO users VALUES(?,'user',1)")->execute([$i]);
    if($mysql)ai_usage_accounting_v032_ensure_schema($pdo);
    else{
        $pdo->exec("CREATE TABLE ai_execution_ledger(id INTEGER PRIMARY KEY AUTOINCREMENT,user_id INTEGER,agent_id INTEGER,conversation_id INTEGER,
            cloud_ledger_id INTEGER UNIQUE,trace_id TEXT,source TEXT,provider TEXT,model TEXT,input_tokens INTEGER DEFAULT 0,
            output_tokens INTEGER DEFAULT 0,total_tokens INTEGER DEFAULT 0,cloud_tokens_charged INTEGER DEFAULT 0,
            estimated_cost_micros INTEGER,cost_rate_source TEXT,cost_currency TEXT,homeserver_state TEXT,fallback_used INTEGER,
            failure_class TEXT,latency_ms INTEGER,run_id INTEGER,created_at TEXT DEFAULT CURRENT_TIMESTAMP)");
        vp3_ai_service_usage_ensure_schema_v1($pdo);
    }
    $pdo->exec("CREATE TABLE ai_usage_ledger(id $auto,user_id INTEGER,subscription_id BIGINT,scope VARCHAR(60),provider VARCHAR(40),model VARCHAR(120),
        input_tokens BIGINT,output_tokens BIGINT,total_tokens BIGINT,package_tokens_used BIGINT,credit_tokens_used BIGINT,
        request_key VARCHAR(160) UNIQUE,trace_id VARCHAR(120),created_at DATETIME)");
    $pdo->exec('CREATE TABLE subscription_packages(id INTEGER PRIMARY KEY,slug VARCHAR(80),name VARCHAR(120),description TEXT,
        ai_tokens_monthly BIGINT,trial_tokens BIGINT,trial_days INTEGER,is_trial INTEGER,is_public INTEGER)');
    $pdo->exec('CREATE TABLE package_entitlements(package_id INTEGER,capability_key VARCHAR(120),is_enabled INTEGER,limit_value BIGINT,metadata_json TEXT)');
    $pdo->exec("CREATE TABLE user_subscriptions(id $auto,user_id INTEGER,package_id INTEGER,status VARCHAR(30),assignment_source VARCHAR(40),
        starts_at DATETIME,ends_at DATETIME,current_period_start DATETIME,current_period_end DATETIME,ai_token_override BIGINT,
        period_sequence INTEGER DEFAULT 0,package_snapshot_json TEXT,metadata_json TEXT,updated_at DATETIME)");
    $pdo->exec("CREATE TABLE ai_token_credits(id $auto,user_id INTEGER,remaining_amount BIGINT,expires_at DATETIME)");
    $pdo->exec("CREATE TABLE ai_token_reservations(id $auto,user_id INTEGER,subscription_id BIGINT,reserved_tokens BIGINT,expires_at DATETIME)");
    $pdo->exec("CREATE TABLE subscription_audit_log(id $auto,user_id INTEGER,action VARCHAR(80))");
    $pdo->exec("INSERT INTO subscription_packages VALUES(1,'starter','Starter','Package',1000,0,0,0,1)");
    $insert=static function(string $table,array $row)use($pdo):int{
        $pdo->prepare('INSERT INTO '.$table.'('.implode(',',array_keys($row)).') VALUES('.implode(',',array_fill(0,count($row),'?')).')')->execute(array_values($row));
        return (int)$pdo->lastInsertId();
    };
    $subscription=static fn(int $owner,array $changes=[]):int=>$insert('user_subscriptions',array_replace([
        'user_id'=>$owner,'package_id'=>1,'status'=>'active','assignment_source'=>'stripe','starts_at'=>'2026-10-20 12:00:00',
        'ends_at'=>null,'current_period_start'=>'2026-11-20 12:00:00','current_period_end'=>'2026-12-20 12:00:00',
        'ai_token_override'=>null,'period_sequence'=>2,'package_snapshot_json'=>'private-package-snapshot-canary',
        'metadata_json'=>'private-admin-metadata-canary','updated_at'=>'2026-11-20 12:00:00'],$changes));
    $sub=$subscription(1);
    $receipt=static fn(array $changes=[]):int=>$insert('ai_execution_ledger',array_replace([
        'user_id'=>1,'source'=>'vp3_cloud','specialist_key'=>'tasks','provider'=>'openai','model'=>'priced','input_tokens'=>100,
        'output_tokens'=>25,'total_tokens'=>125,'usage_known'=>1,'usage_split_known'=>1,'service_status'=>'completed',
        'service_key'=>'fixture','credential_source'=>'system','cloud_tokens_charged'=>0,'estimated_cost_micros'=>400,
        'cost_rate_source'=>'config:openai:priced','cost_currency'=>'USD','created_at'=>'2026-11-29 10:00:00',
        'provider_request_id'=>'private-provider-request-canary','trace_id'=>'private-shared-trace-canary',
        'specialist_soul_revision'=>str_repeat('a',64),'specialist_soul_version'=>92,'is_background'=>0],$changes));
    $debit=static fn(array $changes=[]):int=>$insert('ai_usage_ledger',array_replace([
        'user_id'=>1,'subscription_id'=>$sub,'scope'=>'chat','provider'=>'openai','model'=>'priced','input_tokens'=>100,'output_tokens'=>25,
        'total_tokens'=>125,'package_tokens_used'=>100,'credit_tokens_used'=>25,'request_key'=>'native:'.bin2hex(random_bytes(8)),
        'trace_id'=>'private-shared-trace-canary','created_at'=>'2026-11-29 10:01:00'],$changes));

    $empty=$read();
    usage_check($empty['available']&&$empty['summary']['executions']===0&&$empty['summary']['known_cost_micros']===0,'Installed empty ledgers report confirmed zero.');
    usage_check(count($empty['by_specialist'])===count(vp3_specialist_catalog_v1())+1,'Every canonical specialist and Unattributed has a period row.');
    usage_check($empty['period']['start']==='2026-11-20 12:00:00'&&$empty['period']['end']==='2026-12-20 12:00:00','Subscription window uses the persisted billing anchor.');
    usage_check($empty['period']['as_of']==='2026-11-29 12:00:00'&&$empty['period']['timezone']==='UTC','The report uses one explicit UTC clock despite PHP/SQL timezone settings.');
    usage_check($empty['balance']['package_allowance']===1000&&$empty['balance']['package']['name']==='Starter','The report composes the canonical read-only balance.');
    usage_check(!isset($empty['balance']['subscription']),'Raw subscription and payment metadata must not leave the projection.');

    $native=$debit();$task=$receipt(['cloud_ledger_id'=>$native,'cloud_tokens_charged'=>9999]);
    $state=$read();$summary=$state['summary'];$specialists=usage_index($state['by_specialist']);
    usage_check($summary['executions']===1&&$summary['model_tokens']===125&&$summary['known_cost_micros']===400,'Stored execution tokens and stored cost are distinct observed facts.');
    usage_check($summary['cloud_tokens']===125&&$summary['package_tokens']===100&&$summary['credit_tokens']===25,'Actual debit components override a stale execution charge snapshot.');
    usage_check($summary['legacy_debit_entries']===0&&$summary['debit_entries']===1,'A linked charge is one debit, never a second execution.');
    usage_check($specialists['tasks']['summary']['cloud_tokens']===125&&$specialists['tasks']['label']==='Tasks & Lists','Only persisted canonical identity attributes the debit.');
    usage_check($state['recent'][0]['cloud_tokens']===125,'Recent receipt uses the exact canonical debit, not its stale snapshot.');

    $receipt(['specialist_key'=>'gmail','source'=>'user_provider','credential_source'=>'own_key','input_tokens'=>200,'output_tokens'=>100,'total_tokens'=>300,'estimated_cost_micros'=>1200]);
    $receipt(['specialist_key'=>'research','source'=>'homeserver_local','provider'=>'local','model'=>'local-model','input_tokens'=>100,'output_tokens'=>100,'total_tokens'=>200,'estimated_cost_micros'=>0,'cost_rate_source'=>'local_zero']);
    $receipt(['specialist_key'=>'location','source'=>'vp3_retrieval','provider'=>'','model'=>'','input_tokens'=>0,'output_tokens'=>0,'total_tokens'=>0,'estimated_cost_micros'=>0,'cost_rate_source'=>'local_zero']);
    $receipt(['specialist_key'=>'canvas','source'=>'vp3_tool','provider'=>'','model'=>'','input_tokens'=>0,'output_tokens'=>0,'total_tokens'=>0,'estimated_cost_micros'=>0,'cost_rate_source'=>'local_zero']);
    $state=$read();$funds=usage_index($state['by_funding']);
    usage_check($state['summary']['executions']===5&&$state['summary']['provider_executions']===2&&$state['summary']['local_executions']===3,'Funding distinguishes provider receipts from local inference/tools/retrieval.');
    usage_check($state['summary']['known_cost_requests']===2,'Local zero-cost receipts do not inflate provider price coverage.');
    usage_check($funds['user_provider']['summary']['known_cost_micros']===1200&&$funds['user_provider']['summary']['cloud_tokens']===0,'Own-key estimated spend never consumes VP3 debit totals.');
    usage_check($funds['homeserver_local']['summary']['model_tokens']===200&&$funds['homeserver_local']['summary']['known_cost_micros']===0,'Local usage is visible without inventing external API cost.');

    $receipt(['specialist_key'=>'coding','input_tokens'=>0,'output_tokens'=>0,'total_tokens'=>0,'usage_known'=>0,'usage_split_known'=>0,'service_status'=>'unknown','estimated_cost_micros'=>null,'cost_rate_source'=>'unknown_usage']);
    $receipt(['specialist_key'=>'gmail','input_tokens'=>0,'output_tokens'=>0,'total_tokens'=>0,'usage_known'=>0,'usage_split_known'=>0,'service_status'=>'pending','estimated_cost_micros'=>null,'cost_rate_source'=>'unknown_usage']);
    $receipt(['specialist_key'=>'planning','input_tokens'=>0,'output_tokens'=>0,'total_tokens'=>50,'usage_split_known'=>0,'estimated_cost_micros'=>null,'cost_rate_source'=>'unknown_usage']);
    $receipt(['specialist_key'=>'coding','input_tokens'=>8,'output_tokens'=>2,'total_tokens'=>10,'model'=>'unpriced','estimated_cost_micros'=>null,'cost_rate_source'=>'unconfigured']);
    $state=$read(['per_page'=>50]);$summary=$state['summary'];
    usage_check($summary['unknown_cost_requests']===4&&$summary['unknown_usage_requests']===2&&$summary['pending_requests']===1,'Unknown price, missing usage, and pending receipts have explicit counters.');
    usage_check($summary['unknown_split_requests']===1&&$summary['model_tokens']===685,'A known total with an unknown split remains a known token subtotal.');
    usage_check($summary['known_cost_micros']===1600,'Unknown cost is never converted into a complete zero-dollar estimate.');
    $statuses=array_count_values(array_column($state['recent'],'cost_status'));
    usage_check(($statuses['pending']??0)===1&&($statuses['usage_unreported']??0)===2&&($statuses['unpriced']??0)===1,'Recent rows preserve unknown/pending/unconfigured distinctions.');
    $receipt(['specialist_key'=>'canvas','input_tokens'=>0,'output_tokens'=>0,'total_tokens'=>0,'service_status'=>'rejected','estimated_cost_micros'=>0,'cost_rate_source'=>'provider_rejected']);
    $receipt(['specialist_key'=>'marketing','input_tokens'=>0,'output_tokens'=>0,'total_tokens'=>0,'estimated_cost_micros'=>0]);
    $receipt(['specialist_key'=>'operator','input_tokens'=>10,'output_tokens'=>10,'total_tokens'=>20,'estimated_cost_micros'=>999999,'cost_currency'=>'EUR']);
    $state=$read(['per_page'=>50]);
    usage_check($state['summary']['rejected_requests']===1&&$state['summary']['unknown_usage_requests']===2,'Confirmed rejection and explicit known zero are not missing usage.');
    usage_check($state['summary']['known_cost_micros']===1600&&$state['summary']['unsupported_currency_requests']===1,'An unsupported currency is not added to a USD subtotal.');
    $eur=array_values(array_filter($state['recent'],static fn(array $row):bool=>$row['specialist_id']==='operator'))[0];
    usage_check($eur['cost_micros']===null&&$eur['cost_currency']==='EUR'&&$eur['cost_status']==='unpriced','Recent currency provenance survives without relabeling EUR as USD.');

    $foreign=$debit(['user_id'=>2,'subscription_id'=>null,'package_tokens_used'=>9999,'credit_tokens_used'=>9999]);
    $receipt(['specialist_key'=>'coding','cloud_ledger_id'=>$foreign,'cloud_tokens_charged'=>19998]);
    $receipt(['user_id'=>2,'specialist_key'=>'tasks','estimated_cost_micros'=>99999999]);
    $receipt(['specialist_key'=>'','agent_id'=>7,'run_id'=>314,'service_stage'=>'tasks','service_key'=>'conversation']);
    $receipt(['specialist_key'=>'email','service_stage'=>'gmail']);
    $state=$read();$unattributed=usage_index($state['by_specialist'])['unattributed']['summary'];
    usage_check($state['summary']['cloud_tokens']===125,'A foreign-owner ledger ID never attributes or imports another account debit.');
    usage_check($unattributed['executions']===2,'Missing/unknown persisted identity stays Unattributed despite agent, scope, alias, or run hints.');
    usage_check($state['summary']['known_cost_micros']<99999999,'Other owners never enter usage or cost totals.');

    // Exercise the real observer and exact linkage path around direct settlement.
    $before=$read();
    $attempt=vp3_ai_direct_observe_v1($pdo,['id'=>1],['funding'=>'system','provider'=>'openai','model'=>'priced'],
        'transcription','direct:fixture:attempt:1',['ok'=>true,'data'=>['usage'=>['input_tokens'=>7,'output_tokens'=>3]]],microtime(true),'',
        ['specialist_key'=>'transcripts','specialist_soul_revision'=>str_repeat('b',64),'specialist_soul_version'=>3]);
    usage_check(strlen($attempt)===64,'The real direct observer persists a physical attempt.');
    $pdo->prepare("UPDATE ai_execution_ledger SET created_at='2026-11-29 10:05:00' WHERE service_attempt_key=?")->execute([$attempt]);
    $debit(['request_key'=>'direct:fixture','input_tokens'=>7,'output_tokens'=>3,'total_tokens'=>10,'package_tokens_used'=>5,'credit_tokens_used'=>5]);
    $gap=$read(['per_page'=>50]);
    usage_check($gap['summary']['executions']===$before['summary']['executions']+1&&$gap['summary']['model_tokens']===$before['summary']['model_tokens']+10,'An unlinked direct debit is not a second provider execution/token count.');
    usage_check($gap['summary']['known_cost_micros']===$before['summary']['known_cost_micros']+38,'Direct settlement does not double-count its execution cost estimate.');
    usage_check($gap['summary']['legacy_debit_entries']===1&&$gap['summary']['cloud_tokens']===$before['summary']['cloud_tokens']+10,'The gap preserves the real debit exactly once and distinguishes a debit-only entry.');
    usage_check(usage_index($gap['by_specialist'])['unattributed']['summary']['cloud_tokens']===10,'A shared trace cannot guess the direct debit owner specialist.');
    ai_usage_accounting_v032_link_observation($pdo,['id'=>1],$attempt,'direct:fixture');
    $linked=$read();
    usage_check($linked['summary']['executions']===$gap['summary']['executions']&&$linked['summary']['known_cost_micros']===$gap['summary']['known_cost_micros'],'Linking changes attribution, never the recorded execution count or estimate.');
    usage_check($linked['summary']['cloud_tokens']===$gap['summary']['cloud_tokens']&&$linked['summary']['legacy_debit_entries']===0,'Exact linkage closes the historical gap without another debit.');
    usage_check(usage_index($linked['by_specialist'])['transcripts']['summary']['cloud_tokens']===10,'The exact saved owner link now attributes the debit to Transcriptions.');

    $retry=vp3_ai_direct_observe_v1($pdo,['id'=>1],['funding'=>'system','provider'=>'openai','model'=>'priced'],
        'transcription','direct:fixture:attempt:2',['ok'=>true,'data'=>['usage'=>['input_tokens'=>7,'output_tokens'=>3]]],microtime(true),'',
        ['specialist_key'=>'transcripts','specialist_soul_revision'=>str_repeat('b',64),'specialist_soul_version'=>3]);
    $pdo->prepare("UPDATE ai_execution_ledger SET created_at='2026-11-29 10:06:00' WHERE service_attempt_key=?")->execute([$retry]);
    $retried=$read();
    usage_check($retried['summary']['executions']===$linked['summary']['executions']+1&&$retried['summary']['known_cost_micros']===$linked['summary']['known_cost_micros']+38,'Distinct physical retry receipts remain separate observations of usage/cost.');
    usage_check($retried['summary']['cloud_tokens']===$linked['summary']['cloud_tokens'],'A retry observation never invents another native token debit.');

    $service=str_repeat('c',64);$debit(['request_key'=>'service:'.$service,'package_tokens_used'=>20,'credit_tokens_used'=>10]);
    $receipt(['specialist_key'=>'curiosity','service_attempt_key'=>$service]);
    $state=$read();
    usage_check(usage_index($state['by_specialist'])['curiosity']['summary']['cloud_tokens']===30,'Exact canonical service-attempt settlement works before cloud_ledger_id attaches.');
    $case=str_repeat('d',64);$debit(['request_key'=>'SERVICE:'.$case,'package_tokens_used'=>7,'credit_tokens_used'=>3]);
    $receipt(['specialist_key'=>'eyes','service_attempt_key'=>$case]);
    $state=$read();
    usage_check(usage_index($state['by_specialist'])['eyes']['summary']['cloud_tokens']===0,'Native case-insensitive database collation must not broaden exact request-key matches.');
    usage_check($state['reconciliation']['unmatched_debit_entries']===1,'Case-mismatched debit remains visible and explicitly unmatched.');
    $ambiguousKey=str_repeat('e',64);$ambiguous=$debit(['request_key'=>'service:'.$ambiguousKey,'package_tokens_used'=>60,'credit_tokens_used'=>20]);
    $receipt(['specialist_key'=>'tasks','cloud_ledger_id'=>$ambiguous]);$receipt(['specialist_key'=>'gmail','service_attempt_key'=>$ambiguousKey]);
    $state=$read();
    usage_check($state['reconciliation']['ambiguous_debit_entries']===1&&$state['reconciliation']['status']==='ambiguous_links','Contradictory exact receipt candidates are detected rather than assigned arbitrarily.');
    usage_check(usage_index($state['by_specialist'])['unattributed']['summary']['cloud_tokens']===90,'Ambiguous debit contributes once to Unattributed, alongside unmatched debit.');
    $nativeTotal=(int)$pdo->query('SELECT SUM(package_tokens_used+credit_tokens_used) FROM ai_usage_ledger WHERE user_id=1')->fetchColumn();
    usage_check($state['summary']['cloud_tokens']===$nativeTotal,'All owner debit components reconcile even when receipt links are ambiguous.');

    $legacy=$debit(['input_tokens'=>70,'output_tokens'=>20,'total_tokens'=>90,'package_tokens_used'=>40,'credit_tokens_used'=>50]);
    $tool=$receipt(['source'=>'vp3_tool','specialist_key'=>'canvas','cloud_ledger_id'=>$legacy,'cloud_tokens_charged'=>50000,
        'input_tokens'=>0,'output_tokens'=>0,'total_tokens'=>0,'estimated_cost_micros'=>0,'cost_rate_source'=>'local_zero']);
    $state=$read(['per_page'=>50]);$oldCost=$state['summary']['known_cost_micros'];$oldLegacyCost=$state['summary']['legacy_debit_known_cost_micros'];
    usage_check($state['summary']['legacy_debit_entries']===2,'Historical local/tool links cannot hide actual provider debits.');
    usage_check($state['summary']['cloud_tokens']===$nativeTotal+90,'A local tool cannot double-count a copied stale charge snapshot.');
    $config['ai_cost_rates']['openai:priced']=['input_per_million_usd'=>4,'output_per_million_usd'=>16];
    $repriced=$read();
    usage_check($repriced['summary']['known_cost_micros']===$oldCost,'Changing configured rates cannot rewrite stored execution estimates.');
    usage_check($repriced['summary']['legacy_debit_known_cost_micros']===$oldLegacyCost*2,'Legacy debit estimates explicitly retain the canonical current-configured-rate basis.');

    $selected=$read(['specialist'=>'gmail']);$all=$read();
    usage_check($selected['summary']===usage_index($all['by_specialist'])['gmail']['summary'],'Selected summary is exactly that specialist whole-period row.');
    usage_check(usage_index($selected['by_specialist'])['tasks']['summary']===usage_index($all['by_specialist'])['tasks']['summary'],'Selecting detail does not truncate the catalog period summaries.');
    usage_check(array_diff(array_column($selected['recent'],'specialist_id'),['gmail'])===[],'Recent detail is filtered by the persisted specialist only.');
    foreach(['executions','model_tokens','cloud_tokens','known_cost_micros','legacy_debit_entries'] as $metric){
        $specialistSum=array_sum(array_column(array_column($all['by_specialist'],'summary'),$metric));
        $fundingSum=array_sum(array_column(array_column($all['by_funding'],'summary'),$metric));
        usage_check($all['summary'][$metric]===$specialistSum&&$specialistSum===$fundingSum,'Summary conserves '.$metric.' across specialist and funding groups.');
    }
    $json=json_encode($all,JSON_THROW_ON_ERROR);
    foreach(['private-provider-request-canary','private-shared-trace-canary','private-package-snapshot-canary','private-admin-metadata-canary',str_repeat('a',64),'specialist_soul_revision','provider_request_id','service_attempt_key'] as $secret){
        usage_check(!str_contains($json,$secret),'Private receipt/subscription field must not escape: '.$secret);
    }

    $subscription(3,['current_period_start'=>'2026-11-15 00:00:00','current_period_end'=>'2026-12-15 00:00:00']);
    foreach(['2026-10-30 23:59:59','2026-11-01 00:00:00','2026-11-15 00:00:00','2026-11-20 11:00:00','2026-11-29 12:00:00','2026-11-29 12:00:01','2026-12-15 00:00:00'] as $time){
        $receipt(['user_id'=>3,'created_at'=>$time]);
    }
    usage_check($read([],3)['summary']['executions']===3,'Subscription view includes its exact start and as-of, but excludes prior and future records.');
    usage_check($read(['period'=>'today'],3)['summary']['executions']===1,'Today is evaluated in UTC, not the server or PHP timezone.');
    usage_check($read(['period'=>'month'],3)['summary']['executions']===4,'Calendar month is an explicit alternative to the billing window.');
    usage_check($read(['period'=>'all'],3)['summary']['executions']===5,'All activity still excludes future-dated rows.');
    $bad=$read(['period'=>'unrecognized'],3);
    usage_check(!$bad['available']&&$bad['period']['status']==='unsupported_period'&&$bad['period']['kind']===null,'An unknown period cannot silently turn into calendar month.');

    for($i=0;$i<31;$i++)$receipt(['user_id'=>4,'created_at'=>'2026-11-29 10:00:00']);
    $without=$read([],4);$month=$read(['period'=>'month'],4);
    usage_check(!$without['available']&&$without['period']['status']==='no_subscription','No active subscription means no current subscription window.');
    usage_check($month['available']&&$month['summary']['executions']===31&&$month['balance']['remaining']===0,'No-subscription history remains readable in an explicitly selected calendar view.');
    $seen=[];
    for($page=1;$page<=4;$page++){
        $state=$read(['period'=>'month','page'=>$page,'per_page'=>10],4);
        $keys=array_column($state['recent'],'row_key');
        usage_check(count($keys)<=10&&!array_intersect($seen,$keys),'Equal-timestamp pagination remains bounded and disjoint on page '.$page.'.');
        $seen=[...$seen,...$keys];
    }
    usage_check(count($seen)===31,'Pagination visits every receipt exactly once.');
    $clamped=$read(['period'=>'month','page'=>999999,'per_page'=>9999],4);
    usage_check($clamped['pagination']['per_page']===50&&$clamped['pagination']['page']===1&&count($clamped['recent'])===31,'Pagination clamps size and out-of-range pages.');

    $receipt(['user_id'=>5]);$admin=$read(['period'=>'month'],5,['role'=>'admin']);
    usage_check($admin['balance']['unlimited']&&$admin['balance']['available']===null&&$admin['balance']['package_remaining']===null,'Unlimited capacity never serializes PHP_INT_MAX as a usable JavaScript number.');
    usage_check($admin['summary']['known_cost_micros']===400,'Unlimited quota does not erase actual observed provider cost.');
    $due=$subscription(6,['assignment_source'=>'admin_assigned','current_period_start'=>'2026-10-20 12:00:00','current_period_end'=>'2026-11-20 12:00:00']);
    $receipt(['user_id'=>6]);$before=usage_snapshot($pdo);
    $renewal=$read([],6);$history=$read(['period'=>'month'],6);
    usage_check(!$renewal['available']&&$renewal['period']['status']==='renewal_due'&&$renewal['balance']['period_refresh_due'],'Overdue local period reports renewal pending without fabricating a new billing window.');
    usage_check($history['available']&&$history['summary']['executions']===1,'An overdue local period does not hide explicit calendar history.');
    usage_check(usage_snapshot($pdo)===$before,'Report reads cannot renew a period, clean reservations, alter receipts, or write another debit.');
    usage_check(!$pdo->inTransaction(),'An owned report snapshot is released before the controller revalidates authorization.');
    $pdo->beginTransaction();$inside=$read(['period'=>'month']);
    usage_check($pdo->inTransaction()&&$inside['available'],'A caller-owned transaction is never committed or replaced.');$pdo->rollBack();

    $GLOBALS['usageDb']=new PDO('sqlite::memory:');
    try{$explicitConnection=$read(['period'=>'month']);}
    finally{$GLOBALS['usageDb']=$pdo;}
    usage_check($explicitConnection['summary']===$inside['summary'],'Schema and ledger reads use the supplied PDO even when global db() points elsewhere.');
    $receipt(['user_id'=>7,'specialist_key'=>'TASKS','source'=>'VP3_CLOUD']);
    $unknownSource=$read(['period'=>'month'],7);
    usage_check(usage_index($unknownSource['by_specialist'])['unattributed']['summary']['executions']===1,'Noncanonical case variants cannot silently acquire a specialist identity.');
    usage_check(usage_index($unknownSource['by_funding'])['unknown']['summary']['executions']===1&&$unknownSource['summary']['provider_executions']===0,'Unknown funding is explicit under native case-insensitive collations.');

    $lateSub=$subscription(8);$lateDebit=$debit(['user_id'=>8,'subscription_id'=>$lateSub]);
    $receipt(['user_id'=>8,'cloud_ledger_id'=>$lateDebit,'created_at'=>'2026-11-14 12:00:00']);
    $late=$read([],8);
    usage_check($late['summary']['executions']===0&&$late['summary']['cloud_tokens']===125&&$late['recent']===[],'A later settlement stays in the debit period without fabricating an execution in that period.');
    usage_check($late['reconciliation']['receipt_outside_period_debit_entries']===1&&$late['reconciliation']['receipt_outside_period_cloud_tokens']===125,'The report explains charges whose exact execution receipt is outside the chosen period.');
    $lateMonth=$read(['period'=>'month'],8);
    usage_check($lateMonth['summary']['executions']===1&&$lateMonth['reconciliation']['receipt_outside_period_debit_entries']===0,'A wider explicit window includes the original execution without duplicating its settlement.');

    $pdo->exec('ALTER TABLE ai_execution_ledger DROP COLUMN cost_currency');
    $currencyMissing=$read(['period'=>'month']);
    usage_check($currencyMissing['available']&&$currencyMissing['summary']['known_cost_micros']===0,'Missing currency provenance cannot turn stored amounts into assumed USD.');
    usage_check($currencyMissing['summary']['unknown_cost_requests']===$currencyMissing['summary']['executions'],'Every execution estimate remains unknown when its currency column is unavailable.');

    // A legacy schema can still report usage; missing attribution stays explicit.
    $pdo->exec('ALTER TABLE ai_execution_ledger DROP COLUMN specialist_key');
    $legacySchema=$read(['period'=>'month']);$rows=usage_index($legacySchema['by_specialist']);
    usage_check($legacySchema['available']&&$legacySchema['attribution_status']==='unavailable','Missing attribution columns do not invent specialist identity.');
    usage_check($rows['unattributed']['summary']['executions']===$legacySchema['summary']['executions']&&$rows['tasks']['summary']['executions']===0,'Unattributed holds all receipts when the immutable identity column is unavailable.');
    $pdo->exec('ALTER TABLE ai_execution_ledger DROP COLUMN provider_request_id');
    $partial=$read(['period'=>'month']);
    usage_check(!$partial['available']&&$partial['period']['status']==='usage_unavailable','Partially missing service metadata must not reinterpret pending/unknown observations as complete legacy usage.');
    foreach(array_keys(vp3_ai_service_usage_columns_v1()) as $column){
        if($column==='provider_request_id')continue;
        if($column==='service_attempt_key'){
            if($mysql)$pdo->exec('ALTER TABLE ai_execution_ledger DROP INDEX uq_ai_execution_service_attempt');
            else $pdo->exec('DROP INDEX uq_ai_execution_service_attempt');
        }
        if(in_array($column,['service_key','service_job_key'],true)){
            $indexes=$column==='service_key'?['idx_ai_execution_service_budget','idx_ai_execution_service_job']:[];
            foreach($indexes as $index)$pdo->exec($mysql?'ALTER TABLE ai_execution_ledger DROP INDEX '.$index:'DROP INDEX '.$index);
        }
        $pdo->exec('ALTER TABLE ai_execution_ledger DROP COLUMN '.$column);
    }
    $oldSchema=$read(['period'=>'month']);
    usage_check($oldSchema['available']&&$oldSchema['attribution_status']==='unavailable','A wholly pre-service ledger remains readable with conservative legacy semantics.');
    usage_check($oldSchema['summary']['unknown_usage_requests']>0,'Legacy default-zero provider rows remain unknown, not proven free work.');
    $pdo->exec('DROP TABLE ai_usage_ledger');$lost=$read(['period'=>'month']);
    usage_check(!$lost['available']&&$lost['summary']['cloud_tokens']===null,'A missing canonical debit ledger cannot be replaced by execution charge snapshots.');
    echo 'Specialist usage '.($mysql?'MySQL':'SQLite').': '.$GLOBALS['usageChecks']." checks passed.\n";
}finally{
    if($pdo->inTransaction())$pdo->rollBack();
    date_default_timezone_set($originalTimezone);
    if($mysql)$pdo->exec('DROP DATABASE '.$database);
}
