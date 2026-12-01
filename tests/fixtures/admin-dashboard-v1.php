<?php
declare(strict_types=1);
require_once dirname(__DIR__,2).'/includes/admin-platform-records-v1.php';

function db():PDO{return $GLOBALS['dashboardDb'];}
function current_user():?array{$q=db()->prepare('SELECT * FROM users WHERE id=?');$q->execute([(int)($_SERVER['HTTP_X_USER']??1)]);return $q->fetch(PDO::FETCH_ASSOC)?:null;}
function has_permission(string $p,?array $u=null,bool $fresh=false):bool{
    $u??=current_user();if(!$u)return false;
    if(isset($GLOBALS['dashboardDenied'][$p]))return false;
    return ($u['role']??'')==='admin'||$p==='admin.access'&&($u['role']??'')==='manager';
}
function user_has_role(string $role,?array $u=null,bool $fresh=false):bool{return ($u['role']??'')===$role;}
function table_exists(string $table):bool{return schema_metadata_table_exists(db(),$table);}
function column_exists(string $table,string $column):bool{return schema_metadata_column_exists(db(),$table,$column);}
function url(string $p=''):string{return $p;}
function e(mixed $v):string{return htmlspecialchars((string)$v,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');}
function setting(string $key,mixed $default=''):mixed{return $default;}
if(!defined('VP3_DASHBOARD_REAL_PARTICIPANT_FIXTURE')){
    function vp3_participant_scope_v1():?array{return $GLOBALS['dashboardParticipant']??null;}
}

function dashboard_fixture_connect(string $dsn='sqlite::memory:'):PDO
{
    return new PDO($dsn,(string)(getenv('VP3_TEST_MYSQL_USER')?:''),(string)getenv('VP3_TEST_MYSQL_PASS'),[
        PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC,PDO::ATTR_EMULATE_PREPARES=>false]);
}

function dashboard_fixture_seed(PDO $pdo):void
{
    $GLOBALS['dashboardDb']=$pdo;
    $GLOBALS['config']=['ai_cost_rates'=>['openai:priced'=>['input_per_million_usd'=>2,'output_per_million_usd'=>8]]];
    $tables=[
        'users'=>"id INTEGER PRIMARY KEY,display_name VARCHAR(190),email VARCHAR(190),password_hash VARCHAR(190),role VARCHAR(30),is_active INTEGER,created_at DATETIME,last_login_at DATETIME",
        'merchant_accounts'=>"id INTEGER PRIMARY KEY,name VARCHAR(190),owner_user_id INTEGER,status VARCHAR(30),sandbox_mode INTEGER,created_at DATETIME,settings_json TEXT",
        'merchant_locations'=>"id INTEGER PRIMARY KEY,merchant_id INTEGER,name VARCHAR(190),is_active INTEGER,created_at DATETIME",
        'agent_commerce_products_v800'=>"id INTEGER PRIMARY KEY,owner_user_id INTEGER,title VARCHAR(190),is_active INTEGER,created_at DATETIME",
        'agent_commerce_orders_v800'=>"id INTEGER PRIMARY KEY,owner_user_id INTEGER,order_number VARCHAR(40),payment_status VARCHAR(30),currency VARCHAR(3),total_cents BIGINT,created_at DATETIME,payer_email VARCHAR(190),terms_snapshot_json TEXT",
        'agent_commerce_payments_v800'=>"id INTEGER PRIMARY KEY,order_id INTEGER,status VARCHAR(30),currency VARCHAR(3),amount_cents BIGINT,received_at DATETIME,created_at DATETIME",
        'agent_commerce_refunds_v800'=>"id INTEGER PRIMARY KEY,order_id INTEGER,status VARCHAR(30),amount_cents BIGINT,completed_at DATETIME",
        'campaigns'=>"id INTEGER PRIMARY KEY,merchant_id INTEGER,owner_user_id INTEGER,name VARCHAR(190),status VARCHAR(30),environment VARCHAR(20),created_at DATETIME",
        'campaign_deliveries'=>"id INTEGER PRIMARY KEY,campaign_id INTEGER,contact_id INTEGER,status VARCHAR(30),sent_at DATETIME,delivered_at DATETIME,viewed_at DATETIME,failed_at DATETIME,created_at DATETIME,metadata_json TEXT",
        'reward_products'=>"id INTEGER PRIMARY KEY,merchant_id INTEGER,name VARCHAR(190),is_active INTEGER,created_at DATETIME",
        'reward_issuances'=>"id INTEGER PRIMARY KEY,merchant_id INTEGER,reward_product_id INTEGER,environment VARCHAR(20),status VARCHAR(30),quantity INTEGER,remaining_quantity INTEGER,issued_at DATETIME,sent_at DATETIME,viewed_at DATETIME,expires_at DATETIME,credential_hash VARCHAR(190)",
        'reward_claims'=>"id INTEGER PRIMARY KEY,reward_issuance_id INTEGER,merchant_id INTEGER,environment VARCHAR(20),status VARCHAR(30),quantity INTEGER,claimed_at DATETIME",
        'ai_execution_ledger'=>"id INTEGER PRIMARY KEY,user_id INTEGER,agent_id INTEGER,conversation_id INTEGER,cloud_ledger_id INTEGER,source VARCHAR(40),provider VARCHAR(80),model VARCHAR(160),input_tokens BIGINT,output_tokens BIGINT,total_tokens BIGINT,cloud_tokens_charged BIGINT,estimated_cost_micros BIGINT,cost_currency VARCHAR(3),cost_rate_source VARCHAR(80),homeserver_state VARCHAR(30),fallback_used INTEGER,failure_class VARCHAR(40),latency_ms INTEGER,run_id INTEGER,created_at DATETIME,service_status VARCHAR(30),usage_known INTEGER,usage_split_known INTEGER,service_key VARCHAR(80),service_stage VARCHAR(80),credential_source VARCHAR(80),provider_request_id VARCHAR(190),is_background INTEGER,service_attempt_key VARCHAR(190),specialist_key VARCHAR(80),trace_id VARCHAR(190)",
        'ai_usage_ledger'=>"id INTEGER PRIMARY KEY,user_id INTEGER,request_key VARCHAR(190),scope VARCHAR(80),provider VARCHAR(80),model VARCHAR(160),input_tokens BIGINT,output_tokens BIGINT,total_tokens BIGINT,package_tokens_used BIGINT,credit_tokens_used BIGINT,created_at DATETIME",
        'user_subscriptions'=>"id INTEGER PRIMARY KEY,user_id INTEGER,status VARCHAR(30),billing_required INTEGER,starts_at DATETIME,ends_at DATETIME,created_at DATETIME",
        'billing_subscriptions'=>"id INTEGER PRIMARY KEY,user_id INTEGER,user_subscription_id INTEGER,provider VARCHAR(30),provider_price_id VARCHAR(190),status VARCHAR(30),cancel_at_period_end INTEGER,created_at DATETIME,metadata_json TEXT",
        'package_billing_prices'=>"id INTEGER PRIMARY KEY,provider VARCHAR(30),provider_price_id VARCHAR(190),billing_interval VARCHAR(30),unit_amount_cents BIGINT,currency VARCHAR(3)",
        'agent_workflow_runs'=>"id INTEGER PRIMARY KEY,owner_user_id INTEGER,status VARCHAR(30),created_at DATETIME,updated_at DATETIME,lease_expires_at DATETIME,goal TEXT",
        'vp3_phone_push_outbox_v1'=>"id INTEGER PRIMARY KEY,state VARCHAR(30),created_epoch BIGINT,provider_accepted_epoch BIGINT,client_observed_epoch BIGINT,opened_epoch BIGINT",
        'artist_workspaces_v181'=>"id INTEGER PRIMARY KEY,workspace_name VARCHAR(190)",
        'artist_catalog_tracks_v181'=>"id INTEGER PRIMARY KEY,workspace_id INTEGER,source_track_id INTEGER,title VARCHAR(190)",
        'music_recordings_v1'=>"recording_id VARCHAR(40) PRIMARY KEY,workspace_id INTEGER,catalog_track_id INTEGER,source_track_id INTEGER",
        'tracks'=>"id INTEGER PRIMARY KEY,workspace_id INTEGER",
        'track_play_sessions'=>"id INTEGER PRIMARY KEY,track_id INTEGER,started_at DATETIME,listened_seconds INTEGER",
        'music_listening_sessions_v1'=>"session_id INTEGER PRIMARY KEY,workspace_id INTEGER,catalog_track_id INTEGER,recording_id VARCHAR(40),created_ms BIGINT,accepted_played_ms BIGINT,duration_ms BIGINT,last_seq INTEGER,state VARCHAR(30),expires_ms BIGINT,clipped INTEGER,muted_seen INTEGER,loop_seen INTEGER,listen_class VARCHAR(60),metric_version VARCHAR(80)",
    ];
    foreach($tables as $table=>$cols)$pdo->exec('CREATE TABLE '.$table.'('.$cols.')');
    // Explicit fixture setup only; production dashboard readers never migrate.
    vp3_ai_service_usage_ensure_schema_v1($pdo);
    $insert=static function(string $table,array $rows)use($pdo):void{foreach($rows as $row){$keys=array_keys($row);$q=$pdo->prepare('INSERT INTO '.$table.'('.implode(',',$keys).') VALUES('.implode(',',array_fill(0,count($keys),'?')).')');$q->execute(array_values($row));}};
    $old='2026-11-01 12:00:00';$today='2026-11-30 08:00:00';$previous='2026-11-29 08:00:00';$future='2026-12-01 08:00:00';
    $insert('users',[
        ['id'=>1,'display_name'=>'David Admin','role'=>'admin','is_active'=>1,'email'=>'PRIVATE-EMAIL','password_hash'=>'PRIVATE-PASSWORD','created_at'=>$old,'last_login_at'=>$today],
        ['id'=>2,'display_name'=>'Heavy User','role'=>'member','is_active'=>1,'created_at'=>$today,'last_login_at'=>$today],
        ['id'=>3,'display_name'=>'Costly User','role'=>'member','is_active'=>0,'created_at'=>$old,'last_login_at'=>$old],
        ['id'=>4,'display_name'=>'Delegated Manager','role'=>'manager','is_active'=>1,'created_at'=>'2026-11-30 07:00:00','last_login_at'=>$previous],
        ['id'=>5,'display_name'=>'Future Account','role'=>'member','is_active'=>1,'created_at'=>$future,'last_login_at'=>$future],
    ]);
    foreach([[1,'North Merchant','active',0,$old],[2,'Closed Merchant','closed',0,$today],[3,'Sandbox Merchant','active',1,$today],[4,'Future Merchant','active',0,$future]] as [$id,$name,$status,$sandbox,$at])
        $insert('merchant_accounts',[['id'=>$id,'name'=>$name,'owner_user_id'=>2,'status'=>$status,'sandbox_mode'=>$sandbox,'created_at'=>$at,'settings_json'=>'PRIVATE-MERCHANT']]);
    foreach([[1,1,1,$old],[2,2,0,$today],[3,3,1,$today],[4,4,1,$future]] as [$id,$merchant,$active,$at])$insert('merchant_locations',[['id'=>$id,'merchant_id'=>$merchant,'name'=>'Location '.$id,'is_active'=>$active,'created_at'=>$at]]);
    foreach([[1,1,$old],[2,0,$today],[3,1,$future]] as [$id,$active,$at])$insert('agent_commerce_products_v800',[['id'=>$id,'owner_user_id'=>2,'title'=>'Product '.$id,'is_active'=>$active,'created_at'=>$at]]);
    foreach([[1,'usd',10000,$today,'paid'],[2,'eur',3000,$today,'paid'],[3,'usd',2000,$old,'paid'],[4,'usd',999999,$today,'awaiting_payment']] as [$id,$currency,$amount,$at,$status])$insert('agent_commerce_orders_v800',[['id'=>$id,'owner_user_id'=>2,'order_number'=>'ORDER-'.$id,'payment_status'=>$status,'currency'=>$currency,'total_cents'=>$amount,'created_at'=>$at,'payer_email'=>'PRIVATE-PAYER','terms_snapshot_json'=>'PRIVATE-TERMS']]);
    foreach([[1,1,6000,'usd','completed',$today],[2,1,4000,'usd','completed',$today],[3,2,3000,'eur','completed',$today],[4,4,999999,'usd','pending',$today],[5,3,2000,'usd','completed',$previous],[6,1,10000,'usd','completed',$future]] as [$id,$order,$amount,$currency,$status,$at])$insert('agent_commerce_payments_v800',[['id'=>$id,'order_id'=>$order,'amount_cents'=>$amount,'currency'=>$currency,'status'=>$status,'received_at'=>$at,'created_at'=>$at]]);
    foreach([[1,1,1000,'completed',$today],[2,3,500,'completed',$today],[3,1,9000,'pending',null],[4,3,300,'completed',$previous]] as [$id,$order,$amount,$status,$at])$insert('agent_commerce_refunds_v800',[['id'=>$id,'order_id'=>$order,'amount_cents'=>$amount,'status'=>$status,'completed_at'=>$at]]);
    foreach([[1,1,'active','production',$old],[2,2,'draft','production',$today],[3,3,'active','production',$today],[4,1,'active','sandbox',$today],[5,1,'completed','production',$old]] as [$id,$merchant,$status,$env,$at])$insert('campaigns',[['id'=>$id,'merchant_id'=>$merchant,'owner_user_id'=>2,'name'=>'Campaign '.$id,'status'=>$status,'environment'=>$env,'created_at'=>$at]]);
    foreach([[1,1,'delivered',$today,$today,$today,null],[2,2,'failed',$today,null,null,$today],[3,3,'delivered',$today,$today,$today,null],[4,4,'delivered',$today,$today,$today,null],[5,1,'delivered',$previous,$today,$today,null],[6,1,'failed',null,null,null,$today]] as [$id,$campaign,$status,$sent,$delivered,$viewed,$failed])$insert('campaign_deliveries',[['id'=>$id,'campaign_id'=>$campaign,'contact_id'=>$id,'status'=>$status,'sent_at'=>$sent,'delivered_at'=>$delivered,'viewed_at'=>$viewed,'failed_at'=>$failed,'created_at'=>$sent??$today,'metadata_json'=>'PRIVATE-RECIPIENT']]);
    foreach([[1,1,1],[2,2,0],[3,3,1]] as [$id,$merchant,$active])$insert('reward_products',[['id'=>$id,'merchant_id'=>$merchant,'name'=>'Reward '.$id,'is_active'=>$active,'created_at'=>$old]]);
    foreach([[1,1,'production','sent',3,3,$today,$today,null],[2,1,'production','claimed',2,0,$today,null,null],[3,2,'production','issued',1,1,$old,null,'2026-11-30 07:00:00'],[4,3,'production','sent',100,100,$today,$today,null],[5,1,'production','issued',1,1,$old,null,$future]] as [$id,$merchant,$env,$status,$quantity,$remaining,$issued,$sent,$expires])$insert('reward_issuances',[['id'=>$id,'merchant_id'=>$merchant,'reward_product_id'=>$merchant,'environment'=>$env,'status'=>$status,'quantity'=>$quantity,'remaining_quantity'=>$remaining,'issued_at'=>$issued,'sent_at'=>$sent,'expires_at'=>$expires,'credential_hash'=>'PRIVATE-REWARD-CREDENTIAL']]);
    foreach([[1,2,1,'claimed',2],[2,1,1,'reversed',1],[3,4,3,'claimed',100],[4,1,2,'claimed',99]] as [$id,$issuance,$merchant,$status,$quantity])$insert('reward_claims',[['id'=>$id,'reward_issuance_id'=>$issuance,'merchant_id'=>$merchant,'environment'=>'production','status'=>$status,'quantity'=>$quantity,'claimed_at'=>$today]]);
    $base=['agent_id'=>null,'conversation_id'=>null,'cloud_ledger_id'=>null,'source'=>'vp3_cloud','provider'=>'openai','model'=>'priced','input_tokens'=>0,'output_tokens'=>0,'total_tokens'=>0,'cloud_tokens_charged'=>0,'estimated_cost_micros'=>0,'cost_currency'=>'USD','cost_rate_source'=>'fixture','homeserver_state'=>'not_used','fallback_used'=>0,'failure_class'=>'none','latency_ms'=>1,'run_id'=>null,'created_at'=>$today,'service_status'=>'completed','usage_known'=>1,'usage_split_known'=>1,'service_key'=>'chat','service_stage'=>'typed','credential_source'=>'system','provider_request_id'=>'PRIVATE-PROVIDER-ID','is_background'=>0,'service_attempt_key'=>null,'specialist_key'=>'gmail','trace_id'=>'PRIVATE-TRACE'];
    foreach([
        ['id'=>1,'user_id'=>2,'cloud_ledger_id'=>1,'input_tokens'=>10000,'output_tokens'=>2000,'total_tokens'=>12000,'cloud_tokens_charged'=>12000,'estimated_cost_micros'=>12000],
        ['id'=>2,'user_id'=>2,'source'=>'user_provider','model'=>'unpriced','input_tokens'=>6000,'total_tokens'=>6000,'estimated_cost_micros'=>null,'credential_source'=>'personal'],
        ['id'=>3,'user_id'=>3,'cloud_ledger_id'=>2,'input_tokens'=>800,'total_tokens'=>800,'cloud_tokens_charged'=>800,'estimated_cost_micros'=>120000],
        ['id'=>4,'user_id'=>2,'usage_known'=>0,'usage_split_known'=>0,'estimated_cost_micros'=>null,'service_status'=>'unknown'],
        ['id'=>5,'user_id'=>2,'source'=>'vp3_tool','provider'=>'local','model'=>'local','input_tokens'=>200,'total_tokens'=>200,'specialist_key'=>'tasks'],
        ['id'=>6,'user_id'=>2,'cloud_ledger_id'=>3,'input_tokens'=>1000,'total_tokens'=>1000,'estimated_cost_micros'=>1000,'created_at'=>$previous],
        ['id'=>7,'user_id'=>3,'input_tokens'=>999999,'total_tokens'=>999999,'estimated_cost_micros'=>999999,'created_at'=>$future],
        ['id'=>8,'user_id'=>2,'service_status'=>'legacy'],
        ['id'=>9,'user_id'=>2,'input_tokens'=>1000,'total_tokens'=>1000,'estimated_cost_micros'=>2000,'service_attempt_key'=>'attempt-proj'],
    ] as $row)$insert('ai_execution_ledger',[array_replace($base,$row)]);
    foreach([[1,2,'one',12000,10000,2000,$today],[2,3,'two',800,800,0,$today],[3,2,'three',1000,1000,0,$previous],[4,2,'unlinked',500,400,100,$today],[5,2,'service:attempt-proj',1000,1000,0,$today]] as [$id,$user,$request,$tokens,$in,$out,$at])$insert('ai_usage_ledger',[['id'=>$id,'user_id'=>$user,'request_key'=>$request,'scope'=>'chat','provider'=>'openai','model'=>'priced','input_tokens'=>$in,'output_tokens'=>$out,'total_tokens'=>$tokens,'package_tokens_used'=>$tokens,'credit_tokens_used'=>0,'created_at'=>$at]]);
    foreach([[1,2,'active',1],[2,3,'active',1],[3,4,'trialing',0],[4,1,'complimentary',0]] as [$id,$user,$status,$required])$insert('user_subscriptions',[['id'=>$id,'user_id'=>$user,'status'=>$status,'billing_required'=>$required,'starts_at'=>$old,'ends_at'=>null,'created_at'=>$old]]);
    $insert('package_billing_prices',[
        ['id'=>1,'provider'=>'stripe','provider_price_id'=>'annual-usd','billing_interval'=>'annual','unit_amount_cents'=>12000,'currency'=>'usd'],
        ['id'=>2,'provider'=>'stripe','provider_price_id'=>'monthly-eur','billing_interval'=>'monthly','unit_amount_cents'=>900,'currency'=>'eur'],
    ]);
    foreach([[1,2,1,'annual-usd','active',1,'{"livemode":true}'],[2,3,2,'monthly-eur','active',0,'{"livemode":true}'],[3,4,3,'annual-usd','active',0,'{"livemode":true}'],[4,2,1,'annual-usd','past_due',0,'{"livemode":true}'],[5,2,1,'annual-usd','active',0,'{"livemode":false}'],[6,2,1,'annual-usd','active',0,'{}'],[7,2,1,'missing-price','active',0,'{"livemode":true}']] as [$id,$user,$sub,$price,$status,$cancel,$metadata])$insert('billing_subscriptions',[['id'=>$id,'user_id'=>$user,'user_subscription_id'=>$sub,'provider'=>'stripe','provider_price_id'=>$price,'status'=>$status,'cancel_at_period_end'=>$cancel,'created_at'=>$old,'metadata_json'=>$metadata]]);
    foreach([[1,'failed',null,$old],[2,'queued',null,$today],[3,'executing',$previous,$old],[4,'executing',$future,$today],[5,'completed',null,$old],[6,'failed',null,$future]] as [$id,$status,$lease,$at])$insert('agent_workflow_runs',[['id'=>$id,'owner_user_id'=>2,'status'=>$status,'created_at'=>$at,'updated_at'=>$today,'lease_expires_at'=>$lease,'goal'=>'PRIVATE-JOB-PAYLOAD']]);
    $epoch=static fn(string $s):int=>(new DateTimeImmutable($s,new DateTimeZone('UTC')))->getTimestamp();
    foreach([[1,'accepted',$today,$today,$today,$today],[2,'failed',$today,null,null,null],[3,'accepted',$previous,$today,$today,$today],[4,'failed',$future,null,null,null]] as [$id,$status,$at,$accepted,$display,$opened])$insert('vp3_phone_push_outbox_v1',[['id'=>$id,'state'=>$status,'created_epoch'=>$epoch($at),'provider_accepted_epoch'=>$accepted?$epoch($accepted):0,'client_observed_epoch'=>$display?$epoch($display):0,'opened_epoch'=>$opened?$epoch($opened):0]]);
    $insert('artist_workspaces_v181',[['id'=>1,'workspace_name'=>'Main artist']]);$insert('artist_catalog_tracks_v181',[['id'=>1,'workspace_id'=>1,'source_track_id'=>1,'title'=>'Measured song']]);
    $insert('music_recordings_v1',[['recording_id'=>'recording-1','workspace_id'=>1,'catalog_track_id'=>1,'source_track_id'=>1]]);$insert('tracks',[['id'=>1,'workspace_id'=>1]]);
    $insert('track_play_sessions',[['id'=>1,'track_id'=>1,'started_at'=>$today,'listened_seconds'=>20]]);
    $insert('music_listening_sessions_v1',[['session_id'=>1,'workspace_id'=>1,'catalog_track_id'=>1,'recording_id'=>'recording-1','created_ms'=>$epoch($today)*1000,'accepted_played_ms'=>20000,'duration_ms'=>25000,'last_seq'=>2,'state'=>'ended','expires_ms'=>$epoch($future)*1000,'clipped'=>0,'muted_seen'=>0,'loop_seen'=>0,'listen_class'=>'audience','metric_version'=>MUSIC_LISTENING_V1_METRIC]]);
}

function dashboard_fixture_clock():DateTimeImmutable{return new DateTimeImmutable('2026-11-30 20:00:00',new DateTimeZone('UTC'));}
function dashboard_fixture_context():array{return ['clock'=>dashboard_fixture_clock(),'worker_reader'=>static fn(int $clock):array=>['state'=>'fresh','last_success_at'=>'2026-11-30T19:59:00+00:00']];}

/** Browser tests exercise the unmodified controller's real clock on any CI day. */
function dashboard_fixture_rebase_browser(PDO $pdo):void
{
    $midnight=(new DateTimeImmutable('now',new DateTimeZone('America/Phoenix')))->setTime(0,0)->setTimezone(new DateTimeZone('UTC'));
    $dates=['2026-11-01 12:00:00'=>$midnight->modify('-29 days'),'2026-11-30 07:00:00'=>$midnight,
        '2026-11-30 08:00:00'=>$midnight,'2026-11-29 08:00:00'=>$midnight->modify('-1 day'),'2026-12-01 08:00:00'=>$midnight->modify('+1 day')];
    $tables=$pdo->query("SELECT name FROM sqlite_master WHERE type='table'")->fetchAll(PDO::FETCH_COLUMN);
    foreach($tables as $table)foreach($pdo->query('PRAGMA table_info('.$table.')')->fetchAll(PDO::FETCH_ASSOC) as $column){
        $name=$column['name'];$date=strtoupper($column['type'])==='DATETIME';$epoch=str_ends_with($name,'_epoch');$ms=in_array($name,['created_ms','expires_ms'],true);
        if(!$date&&!$epoch&&!$ms)continue;$cases=[];$args=[];
        foreach($dates as $old=>$new){$cases[]='WHEN ? THEN ?';$oldEpoch=(new DateTimeImmutable($old,new DateTimeZone('UTC')))->getTimestamp();
            $args[]=$date?$old:$oldEpoch*($ms?1000:1);$args[]=$date?$new->format('Y-m-d H:i:s'):$new->getTimestamp()*($ms?1000:1);}
        $pdo->prepare('UPDATE '.$table.' SET '.$name.'=CASE '.$name.' '.implode(' ',$cases).' ELSE '.$name.' END')->execute($args);
    }
}
