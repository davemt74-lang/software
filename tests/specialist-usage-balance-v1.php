<?php
declare(strict_types=1);

require_once __DIR__.'/../includes/subscription-schema.php';
require_once __DIR__.'/../includes/subscription-entitlements-v340.php';
require_once __DIR__.'/../includes/subscription-access.php';
require_once __DIR__.'/../includes/subscription-quota.php';

function db(): PDO { return $GLOBALS['balanceDb']; }
function table_exists(string $table): bool
{
    $pdo=db();
    $query=$pdo->prepare($pdo->getAttribute(PDO::ATTR_DRIVER_NAME)==='sqlite'
        ?"SELECT name FROM sqlite_master WHERE type='table' AND name=?"
        :'SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=?');
    $query->execute([$table]);
    return (bool)$query->fetchColumn();
}
function balance_check(bool $condition,string $message): void
{
    if(!$condition)throw new RuntimeException($message);
    $GLOBALS['balanceChecks']++;
}
function balance_snapshot(PDO $pdo): string
{
    $tables=['subscription_packages','package_entitlements','user_subscriptions','user_entitlement_grants',
        'ai_usage_ledger','ai_token_credits','ai_token_reservations','subscription_audit_log','ai_execution_ledger'];
    $rows=[];
    foreach($tables as $table){
        if(!table_exists($table))continue;
        $data=$pdo->query('SELECT * FROM '.$table)->fetchAll(PDO::FETCH_ASSOC);
        $encoded=array_map(static fn(array $row):string=>json_encode($row,JSON_THROW_ON_ERROR),$data);
        sort($encoded,SORT_STRING);
        $rows[$table]=$encoded;
    }
    return hash('sha256',json_encode($rows,JSON_THROW_ON_ERROR));
}
function balance_readonly(PDO $pdo,bool $enabled): void
{
    if($pdo->getAttribute(PDO::ATTR_DRIVER_NAME)==='sqlite'){
        $pdo->exec('PRAGMA query_only='.($enabled?'ON':'OFF'));
    }elseif($enabled){
        $pdo->exec('START TRANSACTION READ ONLY');
    }else{
        $pdo->commit();
    }
}

$GLOBALS['balanceChecks']=0;
$mysql=($argv[1]??'')==='mysql';
$database='vp3_balance_'.bin2hex(random_bytes(6));
$pdo=$GLOBALS['balanceDb']=new PDO(
    $mysql?(getenv('VP3_TEST_MYSQL_DSN')?:throw new RuntimeException('VP3_TEST_MYSQL_DSN is required.')):'sqlite::memory:',
    $mysql?(getenv('VP3_TEST_MYSQL_USER')?:'root'):null,
    $mysql?(getenv('VP3_TEST_MYSQL_PASS')?:''):null,
    [PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC,PDO::ATTR_EMULATE_PREPARES=>false]
);
if($mysql){
    $pdo->exec('CREATE DATABASE '.$database);
    $pdo->exec('USE '.$database);
    $pdo->exec("SET time_zone='+00:00'");
}else{
    $pdo->sqliteCreateFunction('NOW',static fn():string=>gmdate('Y-m-d H:i:s'));
}
$originalTimezone=date_default_timezone_get();
date_default_timezone_set('America/Phoenix');
$now=new DateTimeImmutable('now',new DateTimeZone('UTC'));
$stamp=static fn(DateTimeImmutable $date):string=>$date->format('Y-m-d H:i:s');
$at=$stamp($now);
$start=$stamp($now->modify('-20 days'));
$end=$stamp($now->modify('+10 days'));
$past=$stamp($now->modify('-1 hour'));
$future=$stamp($now->modify('+1 hour'));
$read=static fn(int $owner,array $extra=[]):array=>subscription_ai_balance_readonly_v1($pdo,['id'=>$owner]+$extra,$now);

try{
    $missing=$read(1);
    $adminMissing=$read(9,['role'=>'admin']);
    balance_check($missing['status']==='unavailable'&&!$missing['schema_ready']&&!$missing['unlimited'],
        'Missing storage must be unavailable, never the native compatibility Unlimited fallback.');
    balance_check($adminMissing['status']==='unavailable'&&!$adminMissing['unlimited'],
        'Missing billing storage must remain unavailable for an internal administrator.');

    $auto=$mysql?'BIGINT NOT NULL AUTO_INCREMENT PRIMARY KEY':'INTEGER PRIMARY KEY AUTOINCREMENT';
    $pdo->exec("CREATE TABLE subscription_packages(id INTEGER PRIMARY KEY,slug VARCHAR(80),name VARCHAR(120),
        description TEXT,ai_tokens_monthly BIGINT,trial_tokens BIGINT,trial_days INTEGER,is_trial INTEGER,is_public INTEGER)");
    $pdo->exec("CREATE TABLE package_entitlements(package_id INTEGER,capability_key VARCHAR(120),
        is_enabled INTEGER,limit_value BIGINT,metadata_json TEXT,PRIMARY KEY(package_id,capability_key))");
    $pdo->exec("CREATE TABLE user_subscriptions(id $auto,user_id INTEGER,package_id INTEGER,status VARCHAR(30),
        assignment_source VARCHAR(40),starts_at DATETIME,ends_at DATETIME,current_period_start DATETIME,
        current_period_end DATETIME,ai_token_override BIGINT,period_sequence INTEGER DEFAULT 0,
        package_snapshot_json TEXT,updated_at DATETIME)");
    $pdo->exec("CREATE TABLE user_entitlement_grants(id $auto,user_id INTEGER,capability_key VARCHAR(120),
        is_enabled INTEGER,limit_value BIGINT,status VARCHAR(30),starts_at DATETIME,ends_at DATETIME)");
    $pdo->exec("CREATE TABLE ai_usage_ledger(id $auto,user_id INTEGER,subscription_id BIGINT,
        package_tokens_used BIGINT,credit_tokens_used BIGINT,total_tokens BIGINT,created_at DATETIME)");
    $pdo->exec("CREATE TABLE ai_token_credits(id $auto,user_id INTEGER,remaining_amount BIGINT,expires_at DATETIME)");
    $pdo->exec("CREATE TABLE ai_token_reservations(id $auto,user_id INTEGER,subscription_id BIGINT,
        reserved_tokens BIGINT,expires_at DATETIME)");
    $pdo->exec("CREATE TABLE subscription_audit_log(id $auto,user_id INTEGER,action VARCHAR(80))");
    $pdo->exec("CREATE TABLE ai_execution_ledger(id $auto,user_id INTEGER,source VARCHAR(30),total_tokens BIGINT)");
    $pdo->exec("INSERT INTO subscription_packages VALUES
        (1,'finite','Finite package','Current allowance',1000,0,0,0,1),
        (2,'trial','Trial package','Fixed trial',9000,250,14,1,1),
        (3,'unlimited','Unlimited package','Boolean entitlement',1000,0,0,0,1)");
    $pdo->exec("INSERT INTO package_entitlements VALUES
        (1,'main_ai.access',1,NULL,NULL),(2,'main_ai.access',1,NULL,NULL),
        (3,'ai.unlimited',1,0,NULL)");
    $subscription=static function(int $owner,array $changes=[])use($pdo,$start,$end):int{
        $row=array_replace(['user_id'=>$owner,'package_id'=>1,'status'=>'active','assignment_source'=>'stripe',
            'starts_at'=>$start,'ends_at'=>null,'current_period_start'=>$start,'current_period_end'=>$end,
            'ai_token_override'=>null,'period_sequence'=>7,'package_snapshot_json'=>null,'updated_at'=>$start],$changes);
        $query=$pdo->prepare('INSERT INTO user_subscriptions('.implode(',',array_keys($row)).') VALUES('
            .implode(',',array_fill(0,count($row),'?')).')');
        $query->execute(array_values($row));
        return (int)$pdo->lastInsertId();
    };
    $debit=static function(int $owner,int $sub,int $tokens,string $time,int $credits=0)use($pdo):void{
        $pdo->prepare('INSERT INTO ai_usage_ledger(user_id,subscription_id,package_tokens_used,credit_tokens_used,total_tokens,created_at) VALUES(?,?,?,?,?,?)')
            ->execute([$owner,$sub,$tokens,$credits,$tokens+$credits,$time]);
    };
    $credit=static function(int $owner,int $amount,?string $expiry)use($pdo):void{
        $pdo->prepare('INSERT INTO ai_token_credits(user_id,remaining_amount,expires_at) VALUES(?,?,?)')->execute([$owner,$amount,$expiry]);
    };
    $reserve=static function(int $owner,int $sub,int $amount,string $expiry)use($pdo):void{
        $pdo->prepare('INSERT INTO ai_token_reservations(user_id,subscription_id,reserved_tokens,expires_at) VALUES(?,?,?,?)')
            ->execute([$owner,$sub,$amount,$expiry]);
    };
    $grant=static function(int $owner,array $changes=[])use($pdo,$start):void{
        $row=array_replace(['user_id'=>$owner,'capability_key'=>'ai.unlimited','is_enabled'=>1,'limit_value'=>null,
            'status'=>'active','starts_at'=>$start,'ends_at'=>null],$changes);
        $pdo->prepare('INSERT INTO user_entitlement_grants('.implode(',',array_keys($row)).') VALUES('
            .implode(',',array_fill(0,count($row),'?')).')')->execute(array_values($row));
    };

    $old=$subscription(1,['status'=>'replaced']);
    $current=$subscription(1);
    $debit(1,$current,100,$start,70);
    $debit(1,$current,200,$past,30);
    $debit(1,$current,900,$stamp($now->modify('-20 days -1 second')));
    $debit(1,$current,900,$end);
    $debit(1,$old,800,$past);
    $debit(2,$current,800,$past);
    $credit(1,100,null);$credit(1,50,$future);$credit(1,20,$at);$credit(1,30,$past);$credit(1,0,null);
    $reserve(1,$current,40,$future);$reserve(1,$old,10,$future);$reserve(1,$current,900,$at);$reserve(1,$current,800,$past);
    $pdo->exec("INSERT INTO ai_execution_ledger(user_id,source,total_tokens) VALUES
        (1,'user_provider',900000),(1,'homeserver_local',800000),(1,'vp3_cloud',700000)");

    $zero=$subscription(2,['ai_token_override'=>0]);$credit(2,110,null);$reserve(2,$zero,120,$future);
    $subscription(3,['package_id'=>2,'status'=>'trialing','assignment_source'=>'self_service']);
    $subscription(4,['package_id'=>2,'status'=>'trialing','assignment_source'=>'self_service','ai_token_override'=>75]);
    $expired=$subscription(5,['current_period_end'=>$past]);$debit(5,$expired,80,$start);
    $credit(5,70,null);$reserve(5,$expired,10,$future);
    $subscription(6,['current_period_end'=>null]);$credit(6,60,null);
    $due=$subscription(7,['assignment_source'=>'complimentary','status'=>'complimentary','current_period_end'=>$past]);
    $debit(7,$due,1000,$start);$credit(7,30,null);
    $credit(8,900,null);$grant(8);$grant(8,['capability_key'=>'main_ai.access']);
    $adminSub=$subscription(10,['assignment_source'=>'admin_assigned','current_period_end'=>$past]);
    $subscription(11,['package_id'=>3]);
    $subscription(12);$grant(12);
    $subscription(13);
    $grant(13,['ends_at'=>$at]);$grant(13,['starts_at'=>$future]);$grant(13,['is_enabled'=>0]);
    $grant(13,['status'=>'revoked']);$grant(13,['capability_key'=>'main_ai.access']);
    $subscription(14);$grant(14,['limit_value'=>0]);
    $subscription(15,['starts_at'=>$future]);
    $subscription(16,['ends_at'=>$at]);
    $subscription(17,['status'=>'cancelled']);
    $subscription(18,['status'=>'past_due']);
    $subscription(19,['package_id'=>2,'status'=>'trialing','assignment_source'=>'self_service','current_period_end'=>$past]);
    $subscription(20,['assignment_source'=>'admin_assigned','current_period_start'=>null,'current_period_end'=>null,'ends_at'=>$end]);
    $subscription(21,['assignment_source'=>'admin_assigned','current_period_start'=>null,'current_period_end'=>null]);
    $subscription(22,['current_period_start'=>$future]);$credit(22,20,null);$grant(22);
    $subscription(23,['package_id'=>3,'current_period_end'=>$past]);$credit(23,25,null);
    $pdo->exec("INSERT INTO subscription_audit_log(user_id,action) VALUES(7,'fixture')");
    $before=balance_snapshot($pdo);

    // Any attempted DDL, renewal, cleanup, or debit fails at the database level.
    balance_readonly($pdo,true);
    $state=$read(1);
    balance_check($state['schema_ready']&&$state['status']==='available'&&!$state['period_refresh_due'],
        'An open finite subscription must report an available stored balance.');
    balance_check($state['used']===300&&$state['package_allowance']===1000&&$state['package_remaining']===700,
        'Package usage includes the start, excludes the end, and ignores old subscriptions, other owners and execution observations.');
    balance_check($state['credits_remaining']===150&&$state['reserved']===50,
        'Credits and reservations are owner-wide current amounts and exclude exact-expiry and expired rows.');
    balance_check($state['available']===850&&$state['remaining']===800,
        'Reservations reduce spendable balance after included allowance and credits are combined.');
    balance_check((int)$state['subscription']['id']===$current&&$state['period']===['start'=>$start,'end'=>$end],
        'The report must return the actual current subscription and its persisted period.');
    balance_check($state['as_of']===$at,
        'The report clock must be normalized to UTC independently of the PHP default timezone.');
    $zeroState=$read(2);
    balance_check($zeroState['package_allowance']===0&&$zeroState['available']===110&&$zeroState['remaining']===0,
        'A zero override is literal zero; excess reservations cannot make remaining capacity negative.');
    balance_check($read(3)['package_allowance']===250&&$read(4)['package_allowance']===75,
        'Trial allowance replaces monthly allowance, and an explicit override replaces trial allowance.');
    $closed=$read(5);
    balance_check($closed['status']==='period_closed'&&!$closed['period_refresh_due']&&$closed['package_allowance']===0
        &&$closed['used']===80&&$closed['remaining']===60,
        'An expired Stripe period stays closed while its unexpired credits remain usable.');
    $missingEnd=$read(6);
    balance_check($missingEnd['status']==='period_closed'&&$missingEnd['period']['end']===null&&$missingEnd['remaining']===60,
        'A Stripe period without a verified end must not become open or acquire an invented end.');
    $renewal=$read(7);
    balance_check($renewal['status']==='renewal_due'&&$renewal['period_refresh_due']&&$renewal['period']['end']===$past
        &&(int)$renewal['subscription']['period_sequence']===7&&$renewal['package_allowance']===0&&$renewal['remaining']===30,
        'Overdue local periods must retain their stored boundaries and sequence without replenishing on a read.');
    $none=$read(8);
    balance_check($none['status']==='no_subscription'&&$none['remaining']===0&&$none['credits_remaining']===0
        &&!$none['unlimited']&&$none['subscription']===null&&$none['period']===['start'=>null,'end'=>null],
        'Without a current subscription, native usable quota is zero even with stored credits or product grants.');
    $admin=$read(9,['role'=>'admin']);
    balance_check($admin['status']==='unlimited'&&$admin['unlimited']&&$admin['remaining']===PHP_INT_MAX&&$admin['subscription']===null,
        'An internal administrator has explicit unlimited capacity even without an assigned subscription.');
    $adminStored=$read(10,['role'=>'admin']);
    balance_check($adminStored['unlimited']&&(int)$adminStored['subscription']['id']===$adminSub
        &&$adminStored['period']['end']===$past&&$adminStored['period_refresh_due'],
        'Admin capacity may be unlimited while its actual stored subscription still needs renewal maintenance.');
    balance_check($read(11)['unlimited']&&$read(12)['unlimited']&&$read(14)['unlimited'],
        'Enabled base or active grant ai.unlimited is boolean, including an explicit zero numeric limit.');
    balance_check(!$read(13)['unlimited']&&$read(13)['package_allowance']===1000,
        'Expired, future, disabled, revoked and unrelated grants must not grant unlimited capacity.');
    foreach([15,16,17,18] as $owner){
        balance_check($read($owner)['status']==='no_subscription',
            'Future, end-boundary, cancelled and past-due subscriptions are not current: owner '.$owner);
    }
    balance_check($read(19)['status']==='period_closed'&&!$read(19)['period_refresh_due'],
        'Trials must never enter the local recurring renewal path.');
    balance_check($read(20)['period']===['start'=>$start,'end'=>$end]&&$read(20)['package_allowance']===1000,
        'Null period bounds use the canonical starts_at/ends_at fallback.');
    balance_check($read(21)['period']===['start'=>$start,'end'=>null]&&$read(21)['package_allowance']===1000&&!$read(21)['unlimited'],
        'An unbounded stored local period does not imply unlimited tokens or a fabricated monthly boundary.');
    balance_check($read(22)['status']==='period_closed'&&$read(22)['remaining']===20&&!$read(22)['unlimited'],
        'A future paid period remains closed even with an ai.unlimited grant; stored credits retain native semantics.');
    balance_check($read(23)['status']==='period_closed'&&$read(23)['remaining']===25&&!$read(23)['unlimited'],
        'A closed Stripe period must not inherit the package unlimited entitlement.');
    balance_check($read(0)['status']==='no_subscription'&&$read(0)['remaining']===0,
        'An invalid owner has no usable subscription balance.');

    // Native admission reads are safe to compare only for fixtures which do not
    // trigger local renewal. Keep their existing implementation unchanged.
    $nativeKeys=['available','remaining','used','package_allowance','package_remaining','credits_remaining','reserved','unlimited'];
    foreach([1,2,3,4,5,6,8,9,11,12,13,14,15,16,17,18,19,20,21,22,23] as $owner){
        $user=['id'=>$owner]+($owner===9?['role'=>'admin']:[]);
        $native=subscription_ai_balance($user,$pdo,false);
        $projection=subscription_ai_balance_readonly_v1($pdo,$user,$now);
        $keys=array_flip($nativeKeys);
        balance_check(array_intersect_key($projection,$keys)===array_intersect_key($native,$keys),
            'Read-only capacity must reconcile to the canonical non-renewing balance for owner '.$owner);
    }
    balance_check(balance_snapshot($pdo)===$before,
        'Every reporting and parity read must preserve subscriptions, grants, credits, reservations, both ledgers and audit rows.');
    balance_readonly($pdo,false);

    // The injected instant is UTC; neither SQL connection time nor PHP display
    // timezone may shift a subscription/credit/grant expiry boundary.
    if($mysql)$pdo->exec("SET time_zone='+09:00'");
    balance_readonly($pdo,true);
    $zoned=subscription_ai_balance_readonly_v1($pdo,['id'=>1],$now->setTimezone(new DateTimeZone('Pacific/Auckland')));
    balance_check($zoned===$state&&$read(13)['unlimited']===false&&$read(16)['status']==='no_subscription',
        'UTC boundaries must remain identical with non-UTC PHP, input and database timezones.');
    balance_check(balance_snapshot($pdo)===$before,'Timezone projection must remain read-only.');
    balance_readonly($pdo,false);
    if($mysql)$pdo->exec("SET time_zone='+00:00'");

    $pdo->exec('ALTER TABLE user_entitlement_grants RENAME TO saved_entitlement_grants');
    balance_readonly($pdo,true);
    balance_check(!$read(12)['unlimited']&&$read(11)['unlimited']&&$read(12)['schema_ready'],
        'An absent optional grants table must not be created; base entitlements still apply.');
    balance_check(!table_exists('user_entitlement_grants'),'A report must not install grant storage.');
    balance_readonly($pdo,false);
    $pdo->exec('ALTER TABLE saved_entitlement_grants RENAME TO user_entitlement_grants');

    $pdo->exec('ALTER TABLE ai_token_reservations RENAME TO saved_token_reservations');
    balance_readonly($pdo,true);
    balance_check($read(1)['status']==='unavailable'&&$read(9,['role'=>'admin'])['status']==='unavailable',
        'Partial billing schema must not yield a fabricated zero balance or explicit unlimited state.');
    balance_check(!table_exists('ai_token_reservations'),'Reporting must not repair missing quota storage.');
    balance_readonly($pdo,false);
    $pdo->exec('ALTER TABLE saved_token_reservations RENAME TO ai_token_reservations');

    echo 'Specialist usage balance '.($mysql?'MySQL':'SQLite').': '.$GLOBALS['balanceChecks']
        ." read-only, native reconciliation, UTC and period boundary checks passed.\n";
}finally{
    date_default_timezone_set($originalTimezone);
    if($mysql){
        if($pdo->inTransaction())$pdo->rollBack();
        $pdo->exec('DROP DATABASE '.$database);
    }else{
        $pdo->exec('PRAGMA query_only=OFF');
    }
}
