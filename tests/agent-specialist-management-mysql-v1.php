<?php
declare(strict_types=1);

/** Real MySQL row-lock/concurrent-writer checks. The fixture owns a disposable database. */
function db(): PDO { return $GLOBALS['smMysqlPdo']; }
function table_exists(string $table): bool
{
    $q=db()->prepare('SELECT 1 FROM information_schema.tables WHERE table_schema=DATABASE() AND table_name=?');
    $q->execute([$table]); return $q->fetchColumn()!==false;
}
function has_permission(string $key, ?array $user=null): bool
{
    if (empty($user['is_active'])) return false;
    return match($key) {
        'account.access'=>'1'===(string)($user['can_account']??0),
        'chat.access'=>'1'===(string)($user['can_chat']??0),
        'profile_agent.access'=>'1'===(string)($user['can_profile']??0),
        'users.manage'=>($user['role']??'')==='admin', default=>true,
    };
}
if (in_array('--fitness',$argv,true)) putenv('VP3_FITNESS_CLIENT_SECRET='.bin2hex(random_bytes(32)));
require_once dirname(__DIR__).'/includes/subscription-schema.php';
require_once dirname(__DIR__).'/includes/subscription-entitlements-v340.php';
require_once dirname(__DIR__).'/includes/subscription-access.php';
require_once dirname(__DIR__).'/includes/agent-specialist-management-v1.php';

/** Pause actual first-save transactions after both owners read their absent witness. */
final class SmMysqlWitnessBarrierStatement extends PDOStatement
{
    protected function __construct() {}
    public function execute(?array $params = null): bool
    {
        $result = parent::execute($params);
        $owner = $GLOBALS['smMysqlWitnessBarrierOwner'] ?? 0;
        if ($owner > 0 && empty($GLOBALS['smMysqlWitnessBarrierReached']) && db()->inTransaction()
            && str_starts_with($this->queryString, 'SELECT setting_value FROM settings WHERE setting_key=?')
            && ($params[0] ?? null) === 'vp3_specialist_saved_v1_owner:'.$owner) {
            $GLOBALS['smMysqlWitnessBarrierReached'] = true;
            echo "WITNESS\n"; fflush(STDOUT);
            if (trim((string)fgets(STDIN)) !== 'WRITE') throw new RuntimeException('The witness race was not released.');
        }
        return $result;
    }
}

function sm_mysql_connect(string $dsn): PDO
{
    $pdo=new PDO($dsn,getenv('VP3_TEST_MYSQL_USER')?:'root',(string)getenv('VP3_TEST_MYSQL_PASS'),
        [PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC,PDO::ATTR_EMULATE_PREPARES=>false]);
    $pdo->exec("SET SESSION TRANSACTION ISOLATION LEVEL REPEATABLE READ");
    $pdo->exec("SET SESSION innodb_lock_wait_timeout=10");
    if (!empty($GLOBALS['smMysqlWitnessBarrierOwner'])) {
        $pdo->setAttribute(PDO::ATTR_STATEMENT_CLASS, [SmMysqlWitnessBarrierStatement::class, []]);
    }
    return $pdo;
}
function sm_mysql_check(bool $pass,string $label): void
{
    if (!$pass) throw new RuntimeException($label);
    $GLOBALS['smMysqlChecks']=($GLOBALS['smMysqlChecks']??0)+1;
    echo 'PASS '.$label.PHP_EOL;
}
function sm_mysql_edit(int $id,string $specialist,array $changes): array
{
    $state=vp3_specialist_management_state_v1(db(),['id'=>$id]);
    return vp3_specialist_management_update_v1(db(),['id'=>$id],$specialist,$state['revision'],$changes);
}

if (($argv[1]??'')==='--worker') {
    $input=json_decode((string)fgets(STDIN),true,8,JSON_THROW_ON_ERROR);
    $owner=(int)($input['owner']??2);
    $GLOBALS['smMysqlWitnessBarrierOwner']=!empty($input['witness_barrier'])?$owner:0;
    $GLOBALS['smMysqlPdo']=sm_mysql_connect($input['dsn']);
    echo "READY\n"; fflush(STDOUT);
    if (trim((string)fgets(STDIN))!=='GO') exit(2);
    try {
        $state=vp3_specialist_management_update_v1(db(),['id'=>$owner],$input['specialist'],$input['revision'],$input['changes']);
        echo json_encode(['ok'=>true,'used'=>$state['slots']['used']],JSON_THROW_ON_ERROR).PHP_EOL;
    } catch (Throwable $error) { echo json_encode(['ok'=>false,'code'=>(int)$error->getCode()],JSON_THROW_ON_ERROR).PHP_EOL; }
    exit(0);
}

$serverDsn=(string)getenv('VP3_TEST_MYSQL_DSN');
if ($serverDsn==='') { echo "SPECIALIST_MANAGEMENT_MYSQL_V1=SKIP (VP3_TEST_MYSQL_DSN is not set)\n"; exit(0); }
if (!str_starts_with($serverDsn,'mysql:')) throw new RuntimeException('This suite requires a MySQL DSN.');
$server=sm_mysql_connect($serverDsn);
$database='vp3_specialist_fixture_'.bin2hex(random_bytes(6));
$server->exec('CREATE DATABASE `'.$database.'` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');
register_shutdown_function(static fn()=>$server->exec('DROP DATABASE IF EXISTS `'.$database.'`'));
$dsn=rtrim((string)preg_replace('/;dbname=[^;]+/','',$serverDsn),';').';dbname='.$database;
$pdo=$GLOBALS['smMysqlPdo']=sm_mysql_connect($dsn);
$pdo->exec('CREATE TABLE settings(setting_key VARCHAR(190) PRIMARY KEY,setting_value LONGTEXT) ENGINE=InnoDB');
$pdo->exec('CREATE TABLE users(id INT UNSIGNED PRIMARY KEY,role VARCHAR(30),is_active INT,can_account INT,can_chat INT,can_profile INT) ENGINE=InnoDB');
$pdo->exec("INSERT INTO users VALUES(1,'admin',1,1,1,1)");
$pdo->exec('CREATE TABLE subscription_packages(id INT UNSIGNED PRIMARY KEY,slug VARCHAR(50),name VARCHAR(100),description TEXT,ai_tokens_monthly BIGINT,trial_tokens BIGINT,trial_days INT,is_trial INT,is_public INT,is_active INT) ENGINE=InnoDB');
$pdo->exec("INSERT INTO subscription_packages VALUES(1,'fixture','Fixture','Fixture',1000,0,0,0,1,1)");
$pdo->exec('CREATE TABLE package_entitlements(package_id INT UNSIGNED,capability_key VARCHAR(120),is_enabled INT,limit_value BIGINT NULL,metadata_json LONGTEXT NULL,PRIMARY KEY(package_id,capability_key)) ENGINE=InnoDB');
$pdo->exec('CREATE TABLE user_subscriptions(id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,user_id INT UNSIGNED,package_id INT UNSIGNED,status VARCHAR(30),starts_at DATETIME,ends_at DATETIME NULL,INDEX(user_id)) ENGINE=InnoDB');
$pdo->exec('CREATE TABLE user_entitlement_grants(id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,user_id INT UNSIGNED,capability_key VARCHAR(120),is_enabled INT,limit_value BIGINT NULL,status VARCHAR(30),starts_at DATETIME,ends_at DATETIME NULL,source_kind VARCHAR(40),source_ref VARCHAR(190),INDEX(user_id,capability_key)) ENGINE=InnoDB');
foreach (['ai_token_credits','ai_usage_ledger','ai_token_reservations','subscription_audit_log'] as $table) $pdo->exec('CREATE TABLE '.$table.'(id INT PRIMARY KEY) ENGINE=InnoDB');
foreach (['main_ai.access','profile_agent.access','specialist.gmail.access','specialist.coding.access'] as $key) {
    $pdo->prepare('INSERT INTO package_entitlements VALUES(1,?,1,NULL,NULL)')->execute([$key]);
}
$pdo->exec("INSERT INTO package_entitlements VALUES(1,'specialists.extra_slots',1,1,NULL)");
vp3_specialist_management_ensure_schema_v1($pdo);
$pdo->exec("INSERT INTO users VALUES(2,'member',1,1,1,1)");
$pdo->exec("INSERT INTO user_subscriptions(user_id,package_id,status,starts_at) VALUES(2,1,'active',DATE_SUB(NOW(),INTERVAL 1 HOUR))");
$state=vp3_specialist_management_state_v1($pdo,['id'=>2]);
sm_mysql_check($state['slots']['limit']===1&&$state['slots']['used']===0,'native MySQL starts a new owner with one empty optional slot');

if (in_array('--fitness',$argv,true)) {
    require __DIR__.'/fixtures/fitness-mysql-v1.php';
    echo "FITNESS_MYSQL_V1=PASS\n";
    exit(0);
}

/** Two independent PHP processes race the same optimistic revision and owner row lock. */
function sm_mysql_race(string $dsn,string $revision,array $operations,bool $witnessBarrier=false): array
{
    $workers=[];
    try {
        foreach ($operations as $operation) {
            $pipes=[]; $process=proc_open([PHP_BINARY,__FILE__,'--worker'],[0=>['pipe','r'],1=>['pipe','w'],2=>['pipe','w']],$pipes);
            if (!is_resource($process)) throw new RuntimeException('Could not start a concurrent writer.');
            fwrite($pipes[0],json_encode(['dsn'=>$dsn,'revision'=>$operation['revision']??$revision,'witness_barrier'=>$witnessBarrier]+$operation,JSON_THROW_ON_ERROR)."\n"); fflush($pipes[0]);
            stream_set_timeout($pipes[1],15);
            if (trim((string)fgets($pipes[1]))!=='READY') throw new RuntimeException('The concurrent writer did not reach the barrier.');
            $workers[]=[$process,$pipes];
        }
        foreach ($workers as [$process,$pipes]) { fwrite($pipes[0],"GO\n"); fflush($pipes[0]); if (!$witnessBarrier) fclose($pipes[0]); }
        if ($witnessBarrier) {
            foreach ($workers as [$process,$pipes]) {
                if (trim((string)fgets($pipes[1]))!=='WITNESS') throw new RuntimeException('Both first saves must reach the missing-witness barrier.');
            }
            foreach ($workers as [$process,$pipes]) { fwrite($pipes[0],"WRITE\n"); fflush($pipes[0]); fclose($pipes[0]); }
        }
        $answers=[];
        foreach ($workers as [$process,$pipes]) {
            $answer=(string)fgets($pipes[1]); $error=stream_get_contents($pipes[2]); fclose($pipes[1]); fclose($pipes[2]);
            if (proc_close($process)!==0||$error!=='') throw new RuntimeException('The concurrent writer failed: '.$error);
            $answers[]=json_decode($answer,true,8,JSON_THROW_ON_ERROR);
        }
        return $answers;
    } catch (Throwable $error) {
        foreach ($workers as [$process,$pipes]) { if (is_resource($process)) proc_terminate($process); foreach ($pipes as $pipe) if (is_resource($pipe)) fclose($pipe); }
        throw $error;
    }
}

$race=sm_mysql_race($dsn,$state['revision'],[
    ['specialist'=>'gmail','changes'=>['enabled'=>true]],['specialist'=>'coding','changes'=>['enabled'=>true]],
]);
sm_mysql_check(count(array_filter($race,static fn(array $r):bool=>$r['ok']))===1
    && count(array_filter($race,static fn(array $r):bool=>!$r['ok']&&$r['code']===409))===1,
    'two simultaneous final-slot activations produce exactly one success and one stale-revision conflict');
$state=vp3_specialist_management_state_v1($pdo,['id'=>2]);
$active=array_values(array_filter($state['specialists'],static fn(array $s):bool=>$s['kind']==='extra'&&$s['active']));
sm_mysql_check($state['slots']['used']===1&&count($active)===1,'the real row lock prevents over-allocation');
$winner=$active[0]['id']; $loser=$winner==='gmail'?'coding':'gmail';
$race=sm_mysql_race($dsn,$state['revision'],[
    ['specialist'=>$winner,'changes'=>['enabled'=>false]],['specialist'=>$loser,'changes'=>['enabled'=>true]],
]);
sm_mysql_check($race[0]['ok']&&!$race[1]['ok']&&$race[1]['code']===409,
    'concurrent disable and stale replacement cannot activate against an unreviewed revision');
sm_mysql_check(vp3_specialist_management_state_v1($pdo,['id'=>2])['slots']['used']===0,'the owner disable remains effective after the competing request');
sm_mysql_edit(2,'gmail',['enabled'=>true]);

// Different owner row locks must not create mutually blocking missing-row gaps.
$firstSaves=[];
foreach ([3,4] as $owner) {
    $pdo->prepare("INSERT INTO users VALUES(?,'member',1,1,1,1)")->execute([$owner]);
    $pdo->prepare("INSERT INTO user_subscriptions(user_id,package_id,status,starts_at) VALUES(?,1,'active',DATE_SUB(NOW(),INTERVAL 1 HOUR))")->execute([$owner]);
    $initial=vp3_specialist_management_state_v1($pdo,['id'=>$owner]);
    $firstSaves[]=['owner'=>$owner,'specialist'=>'tasks','revision'=>$initial['revision'],'changes'=>['display_name'=>'Owner '.$owner.' tasks']];
}
$firstSaveRace=sm_mysql_race($dsn,'',$firstSaves,true);
sm_mysql_check(count(array_filter($firstSaveRace,static fn(array $result):bool=>$result['ok']))===2,
    'simultaneous first saves for different owners succeed after both missing-witness reads');
$savedOwners=$pdo->query('SELECT owner_user_id FROM agent_specialist_management_v1 WHERE owner_user_id IN (3,4) ORDER BY owner_user_id')->fetchAll(PDO::FETCH_COLUMN);
$savedWitnesses=$pdo->query("SELECT setting_key FROM settings WHERE setting_key IN ('vp3_specialist_saved_v1_owner:3','vp3_specialist_saved_v1_owner:4')")->fetchAll(PDO::FETCH_COLUMN);
sm_mysql_check(count($savedOwners)===2&&count($savedWitnesses)===2
    &&vp3_specialist_management_access_v1($pdo,['id'=>3],'tasks')['display_name']==='Owner 3 tasks'
    &&vp3_specialist_management_access_v1($pdo,['id'=>4],'tasks')['display_name']==='Owner 4 tasks',
    'independent first saves persist both owner choices and their atomic save witnesses');

$other=sm_mysql_connect($dsn);
// An owned management save may choose its isolation, but must not change the
// connection default or an existing caller-owned native snapshot.
$pdo->exec("INSERT INTO settings(setting_key,setting_value) VALUES('sm1_fixture_native_snapshot','before')");
$pdo->beginTransaction();
try {
    $beforeSnapshot=$pdo->query("SELECT setting_value FROM settings WHERE setting_key='sm1_fixture_native_snapshot'")->fetchColumn();
    $other->exec("UPDATE settings SET setting_value='after' WHERE setting_key='sm1_fixture_native_snapshot'");
    vp3_specialist_management_access_v1($pdo,['id'=>2],'gmail');
    $afterSnapshot=$pdo->query("SELECT setting_value FROM settings WHERE setting_key='sm1_fixture_native_snapshot'")->fetchColumn();
    sm_mysql_check($pdo->inTransaction()&&$beforeSnapshot==='before'&&$afterSnapshot==='before',
        'management saves and native access preserve the caller-owned REPEATABLE READ snapshot');
} finally { if ($pdo->inTransaction()) $pdo->rollBack(); }
/** Establish a stale consistent snapshot, mutate elsewhere, then require a locking current decision. */
function sm_mysql_snapshot(PDO $pdo,PDO $other,callable $mutate,callable $assert,string $label): void
{
    $pdo->beginTransaction();
    try {
        $pdo->query('SELECT * FROM package_entitlements')->fetchAll();
        $pdo->query('SELECT * FROM users')->fetchAll();
        $pdo->query('SELECT * FROM user_entitlement_grants')->fetchAll();
        $pdo->query('SELECT * FROM user_subscriptions')->fetchAll();
        $pdo->query('SELECT * FROM agent_specialist_management_v1')->fetchAll();
        $pdo->query('SELECT * FROM agent_specialist_management_admin_v1')->fetchAll();
        $mutate($other);
        sm_mysql_check($assert($pdo) && $pdo->inTransaction(),$label);
    } finally { if ($pdo->inTransaction()) $pdo->rollBack(); }
}
sm_mysql_snapshot($pdo,$other,static fn(PDO $b)=>$b->exec("UPDATE package_entitlements SET is_enabled=0 WHERE capability_key='specialist.gmail.access'"),
    static function(PDO $a):bool {
        $decision=vp3_specialist_management_access_v1($a,['id'=>2],'gmail');
        return !$decision['allowed'] && $decision['reason']==='package_unavailable'
            && (empty($decision['policy_conflict']) || (!$decision['ready'] && $decision['entitlement_revision']===''));
    },
    'native transaction current reads reject eligibility revoked after its REPEATABLE READ snapshot');
$pdo->exec("UPDATE package_entitlements SET is_enabled=1 WHERE capability_key='specialist.gmail.access'");
sm_mysql_check(vp3_specialist_management_access_v1($pdo,['id'=>2],'gmail')['allowed'],
    'a fresh transaction can read the restored permission without reusing a stale denial');
sm_mysql_snapshot($pdo,$other,static fn(PDO $b)=>$b->exec("UPDATE package_entitlements SET limit_value=0 WHERE capability_key='specialists.extra_slots'"),
    static fn(PDO $a):bool=>!vp3_specialist_management_access_v1($a,['id'=>2],'gmail')['allowed'],
    'a current slot reduction overrides an older native transaction snapshot');
$pdo->exec("UPDATE package_entitlements SET limit_value=1 WHERE capability_key='specialists.extra_slots'");
sm_mysql_snapshot($pdo,$other,static fn(PDO $b)=>$b->exec("UPDATE user_subscriptions SET status='cancelled' WHERE user_id=2"),
    static fn(PDO $a):bool=>!vp3_specialist_management_access_v1($a,['id'=>2],'gmail')['allowed'],
    'subscription cancellation is current even inside a preexisting transaction');
$pdo->exec("UPDATE user_subscriptions SET status='active' WHERE user_id=2");
$pdo->exec("UPDATE package_entitlements SET is_enabled=0 WHERE capability_key='specialist.gmail.access'");
$pdo->exec("INSERT INTO user_entitlement_grants(user_id,capability_key,is_enabled,limit_value,status,starts_at,source_kind,source_ref) VALUES(2,'specialist.gmail.access',1,NULL,'active',DATE_SUB(NOW(),INTERVAL 1 HOUR),'fixture','eligibility')");
$grant=(int)$pdo->lastInsertId();
sm_mysql_check(vp3_specialist_management_access_v1($pdo,['id'=>2],'gmail')['allowed'],'native grant composition enables product eligibility over a disabled package row');
sm_mysql_snapshot($pdo,$other,static fn(PDO $b)=>$b->exec('UPDATE user_entitlement_grants SET status=\'revoked\' WHERE id='.$grant),
    static fn(PDO $a):bool=>!vp3_specialist_management_access_v1($a,['id'=>2],'gmail')['allowed'],
    'grant revocation is current rather than inherited from a REPEATABLE READ snapshot');
$pdo->exec("UPDATE package_entitlements SET is_enabled=1 WHERE capability_key='specialist.gmail.access'");
$before=vp3_specialist_management_access_v1($pdo,['id'=>2],'gmail')['entitlement_revision'];
sm_mysql_snapshot($pdo,$other,static fn(PDO $b)=>$b->exec("UPDATE package_entitlements SET metadata_json='{\"specialist_policy_revision\":\"new-policy\"}' WHERE capability_key='specialists.extra_slots'"),
    static fn(PDO $a):bool=>vp3_specialist_management_access_v1($a,['id'=>2],'gmail')['entitlement_revision']!==$before,
    'the current package policy epoch fences a native transaction with unchanged nominal capacity');

$pdo->exec("INSERT INTO user_entitlement_grants(user_id,capability_key,is_enabled,limit_value,status,starts_at) VALUES(2,'specialists.extra_slots',1,2,'active',DATE_SUB(NOW(),INTERVAL 1 HOUR)),(2,'permission.users.manage',1,NULL,'active',DATE_SUB(NOW(),INTERVAL 1 HOUR))");
sm_mysql_check(vp3_specialist_management_state_v1($pdo,['id'=>2])['slots']['limit']===3,'native active finite grants add to the package allowance');
sm_mysql_check(!vp3_specialist_management_effective_v1(vp3_specialist_management_policy_v1($pdo,['id'=>2]),'permission.users.manage')['enabled'],
    'product composition cannot manufacture a security permission');
sm_mysql_snapshot($pdo,$other,static fn(PDO $b)=>$b->exec('UPDATE users SET can_chat=0 WHERE id=2'),
    static function(PDO $a):bool { try { vp3_specialist_management_access_v1($a,['id'=>2],'gmail'); } catch (RuntimeException $e) { return $e->getCode()===403; } return false; },
    'current owner authority rejects a stale caller and transaction snapshot');
$pdo->exec('UPDATE users SET can_chat=1 WHERE id=2');
require __DIR__.'/fixtures/specialist-native-workflow-mysql-v1.php';
echo 'SPECIALIST_MANAGEMENT_MYSQL_V1=PASS checks='.$GLOBALS['smMysqlChecks'].PHP_EOL;
