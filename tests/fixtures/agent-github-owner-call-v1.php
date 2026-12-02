<?php
declare(strict_types=1);

// Independent native lifecycle fixture. Only provider edges are doubled; watch,
// escalation, subscription, Operator, Calendar, recording and signatures stay real.
// No Phone Tracking, email-call enrollment or CRM schema is installed here.
if(PHP_SAPI!=='cli')throw new RuntimeException('CLI fixture only.');
ini_set('session.use_cookies','0');ini_set('session.cache_limiter','');
if(!defined('STONEFELLOW_ROOT'))define('STONEFELLOW_ROOT',sys_get_temp_dir().'/vp3-github-owner-call-'.bin2hex(random_bytes(6)));
if(!is_dir(STONEFELLOW_ROOT.'/private'))mkdir(STONEFELLOW_ROOT.'/private',0700,true);
if(!is_file(STONEFELLOW_ROOT.'/private/ai-key.php'))file_put_contents(STONEFELLOW_ROOT.'/private/ai-key.php','<?php return '.var_export(base64_encode(random_bytes(32)),true).';');
session_save_path(STONEFELLOW_ROOT.'/private');

function db():PDO{return $GLOBALS['gocPdo'];}
function current_user():?array
{
    $id=(int)($_SESSION['user_id']??0);return $id>0?(goc_user($id)?:null):null;
}
function user_has_role(string $role,?array $user=null,bool $fresh=false):bool
{
    $user??=current_user();if($fresh)$user=goc_user((int)($user['id']??0),true);
    return ($user['role']??'')===$role;
}
function has_permission(string $permission,?array $user=null,bool $fresh=false):bool
{
    $user??=current_user();if($fresh)$user=goc_user((int)($user['id']??0),true);
    if(!$user||empty($user['is_active'])||in_array($permission,$GLOBALS['gocDenied']??[],true))return false;
    return match($permission){
        'admin.access','users.manage','settings.manage'=>($user['role']??'')==='admin',
        'account.access'=>!empty($user['account_access']),
        'chat.access'=>!empty($user['chat_access']),
        'artist_listening.access'=>!empty($user['transcript_access']),
        default=>false,
    };
}
function vp3_participant_scope_v1():?array{return $GLOBALS['gocParticipant']??null;}
function setting(string $key,mixed $fallback=''):mixed
{
    $q=db()->prepare('SELECT setting_value FROM settings WHERE setting_key=?');$q->execute([$key]);$value=$q->fetchColumn();$q->closeCursor();
    return $value===false?$fallback:$value;
}
function save_setting(string $key,string $value):void
{
    $tail=db()->getAttribute(PDO::ATTR_DRIVER_NAME)==='sqlite'?'ON CONFLICT(setting_key) DO UPDATE SET setting_value=excluded.setting_value':'ON DUPLICATE KEY UPDATE setting_value=VALUES(setting_value)';
    db()->prepare('INSERT INTO settings(setting_key,setting_value) VALUES(?,?) '.$tail)->execute([$key,$value]);
}
function site_config(string $key,mixed $fallback=null):mixed{return $key==='base_url'?'https://cloud.example':$fallback;}
function url(string $path=''):string{return 'https://cloud.example/'.ltrim($path,'/');}
function csrf_token():string{return 'github-owner-call-fixture-csrf';}
function table_exists(string $table):bool
{
    $mysql=db()->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql';
    $q=db()->prepare($mysql?'SELECT 1 FROM information_schema.tables WHERE table_schema=DATABASE() AND table_name=?':"SELECT 1 FROM sqlite_master WHERE type='table' AND name=?");
    $q->execute([$table]);$found=$q->fetchColumn()!==false;$q->closeCursor();return $found;
}
function column_exists(string $table,string $column):bool
{
    if(preg_match('/\A[a-zA-Z0-9_]+\z/D',$table)!==1)throw new LogicException('Invalid fixture table.');
    if(db()->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql'){
        $q=db()->prepare('SELECT 1 FROM information_schema.columns WHERE table_schema=DATABASE() AND table_name=? AND column_name=?');
        $q->execute([$table,$column]);$found=$q->fetchColumn()!==false;$q->closeCursor();return $found;
    }
    return in_array($column,array_column(db()->query('PRAGMA table_info('.$table.')')->fetchAll(PDO::FETCH_ASSOC),'name'),true);
}
// Any implicit GitHub read is still deterministic. OAuth refresh must be explicitly
// supplied by a test; an accidental default can never make a network request.
function vp3_dev_pr_http_v1(string $path,string $token,int $timeout):array{return goc_github_http($path,$token,$timeout);}
function vp3_github_post_http_v1(string $url,array $body):array{throw new LogicException('Unexpected OAuth transport in owner-call fixture.');}

require_once dirname(__DIR__,2).'/includes/ai-settings.php';
require_once dirname(__DIR__,2).'/includes/subscription-schema.php';
require_once dirname(__DIR__,2).'/includes/subscription-entitlements-v340.php';
require_once dirname(__DIR__,2).'/includes/subscription-access.php';
require_once dirname(__DIR__,2).'/includes/agent-github-watches-v1.php';
require_once dirname(__DIR__,2).'/includes/phone-browser-v1.php';
require_once dirname(__DIR__,2).'/includes/phone-recording-pipeline-v1.php';
require_once dirname(__DIR__,2).'/includes/phone-voice-v130.php';
require_once dirname(__DIR__,2).'/includes/phone-voice-conversation-v140.php';
require_once dirname(__DIR__,2).'/includes/user-calendar-v1300.php';
require_once dirname(__DIR__,2).'/includes/agent-scheduling-v430.php';
require_once dirname(__DIR__,2).'/includes/agent-operator-dispatch-worker-v1.php';
require_once dirname(__DIR__,2).'/includes/agent-operator-answer-v1.php';
require_once dirname(__DIR__,2).'/includes/agent-operator-outcome-chat-v1.php';
require_once dirname(__DIR__,2).'/includes/agent-operator-history-v1.php';
require_once __DIR__.'/phone-call-window-v1.php';

/** Deterministic interleaving after a real committed native reservation. */
final class GocPDO extends PDO
{
    public ?Closure $afterCommit=null;
    private bool $runningAfterCommit=false;
    public function commit():bool
    {
        $result=parent::commit();$hook=$this->afterCommit;
        if($hook!==null&&!$this->runningAfterCommit){
            $this->runningAfterCommit=true;
            try{$hook($this);}finally{$this->runningAfterCommit=false;}
        }
        return $result;
    }
}

function goc_user(int $id=1,bool $currentRead=false):array
{
    $pdo=db();$lock=$currentRead&&$pdo->inTransaction()&&$pdo->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql'?' FOR UPDATE':'';
    $q=$pdo->prepare('SELECT * FROM users WHERE id=?'.$lock);$q->execute([$id]);$row=$q->fetch(PDO::FETCH_ASSOC);$q->closeCursor();return $row?:[];
}
function goc_check(bool $ok,string $label):void
{
    if(!$ok)throw new RuntimeException($label);
    $GLOBALS['gocChecks']=($GLOBALS['gocChecks']??0)+1;
}
function goc_reject(callable $operation,string $label,?int $status=null):void
{
    try{$operation();}catch(Throwable $error){
        if($error instanceof PDOException||$error instanceof LogicException&&!($error instanceof Vp3DevelopmentGitHubErrorV1))throw $error;
        goc_check($status===null||$error->getCode()===$status,$label.' ('.$error->getCode().')');return;
    }
    throw new RuntimeException($label.' was accepted');
}
function goc_session(?int $owner):void
{
    if(session_status()!==PHP_SESSION_ACTIVE)session_start();
    $_SESSION=$owner===null?[]:['user_id'=>$owner,'auth_password_fingerprint'=>hash('sha256',$owner.':'.goc_user($owner)['password_hash'])];
}
function goc_ddl(PDO $pdo,string $sql):void
{
    if($pdo->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql')$sql=str_replace('INTEGER PRIMARY KEY AUTOINCREMENT','BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY',$sql);
    $pdo->exec($sql);
}

function goc_connect():PDO
{
    if(isset($GLOBALS['gocPdo']))return $GLOBALS['gocPdo'];
    $dsn=(string)(getenv('VP3_TEST_MYSQL_DSN')?:'sqlite::memory:');
    $options=[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC,PDO::ATTR_EMULATE_PREPARES=>false];
    if(str_starts_with($dsn,'mysql:')){
        $login=getenv('VP3_TEST_MYSQL_USER')?:'root';$password=(string)getenv('VP3_TEST_MYSQL_PASS');
        $server=new PDO($dsn,$login,$password,$options);$database='vp3_github_calls_'.bin2hex(random_bytes(5));
        $server->exec('CREATE DATABASE `'.$database.'` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');
        $dsn=preg_replace('/;dbname=[^;]*/','',$dsn).';dbname='.$database;
        $pdo=new GocPDO($dsn,$login,$password,$options);
        $GLOBALS['gocNative']=['server'=>$server,'database'=>$database,'dsn'=>$dsn,'user'=>$login,'password'=>$password];
    }else{
        if($dsn!=='sqlite::memory:')throw new LogicException('Only disposable fixture databases are supported.');
        $pdo=new GocPDO($dsn,null,null,$options);
        foreach(['NOW','UTC_TIMESTAMP'] as $name)$pdo->sqliteCreateFunction($name,static fn():string=>gmdate('Y-m-d H:i:s'));
    }
    $GLOBALS['gocPdo']=$pdo;
    register_shutdown_function(static function():void{
        if(session_status()===PHP_SESSION_ACTIVE)session_write_close();
        if(isset($GLOBALS['gocNative']))$GLOBALS['gocNative']['server']->exec('DROP DATABASE IF EXISTS `'.$GLOBALS['gocNative']['database'].'`');
        if(is_dir(STONEFELLOW_ROOT)){
            $files=new RecursiveIteratorIterator(new RecursiveDirectoryIterator(STONEFELLOW_ROOT,FilesystemIterator::SKIP_DOTS),RecursiveIteratorIterator::CHILD_FIRST);
            foreach($files as $file){if($file->isDir())rmdir($file->getPathname());else unlink($file->getPathname());}rmdir(STONEFELLOW_ROOT);
        }
    });
    goc_schema($pdo);return $pdo;
}

function goc_schema(PDO $pdo):void
{
    goc_ddl($pdo,"CREATE TABLE users(id INT UNSIGNED PRIMARY KEY,is_active INTEGER NOT NULL,password_hash VARCHAR(255) NOT NULL,role VARCHAR(20) NOT NULL,
        display_name VARCHAR(100),email VARCHAR(190),account_access INTEGER DEFAULT 1,chat_access INTEGER DEFAULT 1,transcript_access INTEGER DEFAULT 1)");
    goc_ddl($pdo,'CREATE TABLE settings(setting_key VARCHAR(190) PRIMARY KEY,setting_value TEXT NOT NULL)');
    goc_ddl($pdo,"CREATE TABLE user_agents(id BIGINT UNSIGNED PRIMARY KEY,owner_user_id INT UNSIGNED,agent_key VARCHAR(100),display_name VARCHAR(100),
        agent_role VARCHAR(32) DEFAULT 'personal',is_active INTEGER DEFAULT 1,is_default INTEGER DEFAULT 0,is_profile_agent INTEGER DEFAULT 0,
        retired_at DATETIME NULL,engine_key VARCHAR(40) DEFAULT 'stonefellow',instructions TEXT,voice_enabled INTEGER DEFAULT 1)");
    goc_ddl($pdo,"CREATE TABLE chat_conversations(id INTEGER PRIMARY KEY AUTOINCREMENT,user_id INT UNSIGNED,user_agent_id BIGINT UNSIGNED NULL,
        title VARCHAR(190) DEFAULT '',created_at DATETIME DEFAULT CURRENT_TIMESTAMP,updated_at DATETIME DEFAULT CURRENT_TIMESTAMP)");
    goc_ddl($pdo,'CREATE TABLE chat_messages(id INTEGER PRIMARY KEY AUTOINCREMENT,conversation_id BIGINT UNSIGNED,user_id INT UNSIGNED NULL,role VARCHAR(20),message TEXT,context_json TEXT,created_at DATETIME DEFAULT CURRENT_TIMESTAMP)');
    goc_ddl($pdo,'CREATE TABLE user_data_policies(owner_user_id INT,resource_type VARCHAR(40),resource_id VARCHAR(100),audience_scope VARCHAR(30),owner_agents_allowed SMALLINT,profile_agent_allowed SMALLINT,stonefellow_shared SMALLINT)');
    goc_ddl($pdo,'CREATE TABLE user_agent_data_rules(agent_id BIGINT,resource_type VARCHAR(40),resource_id VARCHAR(100),access_mode VARCHAR(20))');
    foreach(['user_agent_preferences','user_relationships','user_data_policy_audit'] as $table)goc_ddl($pdo,'CREATE TABLE '.$table.'(id INTEGER PRIMARY KEY)');
    goc_ddl($pdo,'CREATE TABLE user_account_types(user_id INT UNSIGNED,role VARCHAR(30),assigned_explicitly_at DATETIME NULL,PRIMARY KEY(user_id,role))');
    goc_ddl($pdo,'CREATE TABLE subscription_packages(id INTEGER PRIMARY KEY,slug VARCHAR(100),name VARCHAR(100),description TEXT,ai_tokens_monthly INTEGER,trial_tokens INTEGER,trial_days INTEGER,is_trial INTEGER,is_public INTEGER,is_active INTEGER)');
    goc_ddl($pdo,'CREATE TABLE package_entitlements(package_id INTEGER,capability_key VARCHAR(100),is_enabled INTEGER,limit_value INTEGER NULL,metadata_json TEXT NULL,PRIMARY KEY(package_id,capability_key))');
    goc_ddl($pdo,'CREATE TABLE user_subscriptions(id INTEGER PRIMARY KEY AUTOINCREMENT,user_id INTEGER,package_id INTEGER,status VARCHAR(30),starts_at DATETIME,ends_at DATETIME NULL)');
    goc_ddl($pdo,'CREATE TABLE user_entitlement_grants(id INTEGER PRIMARY KEY AUTOINCREMENT,user_id INTEGER,capability_key VARCHAR(100),is_enabled INTEGER,limit_value INTEGER NULL,status VARCHAR(30),starts_at DATETIME,ends_at DATETIME NULL)');
    foreach(['ai_token_credits','ai_usage_ledger','ai_token_reservations','subscription_audit_log'] as $table)goc_ddl($pdo,'CREATE TABLE '.$table.'(id INTEGER PRIMARY KEY)');
    goc_ddl($pdo,"CREATE TABLE agent_connections_v1(id INTEGER PRIMARY KEY AUTOINCREMENT,owner_user_id INT UNSIGNED NOT NULL,provider VARCHAR(32) NOT NULL,
        external_account_id VARCHAR(190) DEFAULT '',account_email VARCHAR(255) DEFAULT '',status VARCHAR(30),read_enabled INTEGER,send_enabled INTEGER,
        followups_enabled INTEGER,authorization_key VARCHAR(64),client_fingerprint VARCHAR(64),access_token_enc TEXT,refresh_token_enc TEXT,
        access_expires_at BIGINT,created_at DATETIME DEFAULT CURRENT_TIMESTAMP,updated_at DATETIME DEFAULT CURRENT_TIMESTAMP,UNIQUE(owner_user_id,provider))");
    // Existing Calendar/cloud-line/voice installers are MySQL-only. Retain the
    // production schemas on native SQL and their exercised columns on SQLite.
    if($pdo->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql'){
        user_calendar_ensure_schema_v1300($pdo);vp3_phone_ensure_schema_v100($pdo);vp3_phone_sms_ensure_schema_v110($pdo);
        vp3_phone_voice_ensure_schema_v130($pdo);vp3_phone_voice_ensure_v140($pdo);
    }else{
        goc_ddl($pdo,"CREATE TABLE user_calendar_events(id INTEGER PRIMARY KEY AUTOINCREMENT,owner_user_id INTEGER NOT NULL,created_by_user_id INTEGER,created_by_agent_id INTEGER,
            title VARCHAR(190) NOT NULL,description TEXT,location VARCHAR(500) DEFAULT '',start_at_utc DATETIME NOT NULL,end_at_utc DATETIME NOT NULL,
            timezone VARCHAR(80) DEFAULT 'UTC',all_day INTEGER DEFAULT 0,recurrence VARCHAR(16) DEFAULT 'none',agent_notifications INTEGER DEFAULT 0,
            source VARCHAR(32) DEFAULT 'user',source_reference VARCHAR(190) DEFAULT '',status VARCHAR(24) DEFAULT 'active',cancelled_at DATETIME,
            created_at DATETIME DEFAULT CURRENT_TIMESTAMP,updated_at DATETIME DEFAULT CURRENT_TIMESTAMP)");
        goc_ddl($pdo,'CREATE TABLE phone_cloud_numbers_v100(id INTEGER PRIMARY KEY,provider VARCHAR(24),provider_sid VARCHAR(40),phone_e164 VARCHAR(20),owner_user_id INTEGER,agent_id INTEGER,status VARCHAR(24),voice_enabled INTEGER,sms_enabled INTEGER DEFAULT 0)');
        goc_ddl($pdo,'CREATE TABLE phone_cloud_requests_v100(id INTEGER PRIMARY KEY,owner_user_id INTEGER,agent_id INTEGER,phone_e164 VARCHAR(20),status VARCHAR(24))');
        goc_ddl($pdo,'CREATE TABLE phone_sms_threads_v110(id INTEGER PRIMARY KEY,phone_number_id INTEGER,owner_user_id INTEGER,agent_id INTEGER,contact_e164 VARCHAR(20),UNIQUE(phone_number_id,owner_user_id,agent_id,contact_e164))');
        goc_ddl($pdo,'CREATE TABLE phone_sms_assignment_migrations_v111(id INTEGER PRIMARY KEY)');
        goc_ddl($pdo,'CREATE TABLE phone_sms_messages_v110(id INTEGER PRIMARY KEY)');
        goc_ddl($pdo,'CREATE TABLE phone_sms_contacts_v110(phone_number_id INTEGER,contact_e164 VARCHAR(20),carrier_opted_out INTEGER DEFAULT 0,PRIMARY KEY(phone_number_id,contact_e164))');
        goc_ddl($pdo,"CREATE TABLE phone_voice_calls_v130(id INTEGER PRIMARY KEY AUTOINCREMENT,provider VARCHAR(24),provider_call_sid VARCHAR(40),owner_user_id INTEGER,phone_number_id INTEGER,agent_id INTEGER,caller_e164 VARCHAR(20),called_e164 VARCHAR(20),state VARCHAR(24),created_at DATETIME DEFAULT CURRENT_TIMESTAMP,updated_at DATETIME DEFAULT CURRENT_TIMESTAMP,UNIQUE(provider,provider_call_sid))");
        goc_ddl($pdo,'CREATE TABLE phone_voice_recordings_v130(id INTEGER PRIMARY KEY AUTOINCREMENT,call_id INTEGER,owner_user_id INTEGER,provider VARCHAR(24),provider_recording_sid VARCHAR(40),recording_status VARCHAR(24),duration_seconds INTEGER DEFAULT 0,created_at DATETIME DEFAULT CURRENT_TIMESTAMP,UNIQUE(provider,provider_recording_sid))');
        goc_ddl($pdo,'CREATE TABLE phone_voice_turns_v140(id INTEGER PRIMARY KEY AUTOINCREMENT,call_sid VARCHAR(40),step_number INTEGER,owner_user_id INTEGER,agent_id INTEGER,speech_hash VARCHAR(64),speech_text TEXT,response_text TEXT,state VARCHAR(16),created_at DATETIME DEFAULT CURRENT_TIMESTAMP,UNIQUE(call_sid,step_number))');
    }
    vp3_phone_workspace_ensure_schema_v1($pdo);VP3OperatorOwnerPhoneV1::install($pdo);
    vp3_operator_admission_install_v1($pdo);vp3_operator_auto_call_ensure_schema_v1($pdo);vp3_phone_recording_ensure_schema_v1($pdo);
    vp3_github_watches_install_v1($pdo);
}

/** Reset only this process's newly-created disposable database; preserve no scenario state. */
function goc_fixture(string $state='failure'):array
{
    $pdo=goc_connect();if($pdo->inTransaction())throw new LogicException('Fixture reset inside a transaction.');
    $pdo->afterCommit=null;
    $mysql=$pdo->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql';
    $tables=$mysql?$pdo->query('SELECT table_name FROM information_schema.tables WHERE table_schema=DATABASE()')->fetchAll(PDO::FETCH_COLUMN)
        :$pdo->query("SELECT name FROM sqlite_master WHERE type='table' AND name<>'sqlite_sequence'")->fetchAll(PDO::FETCH_COLUMN);
    if($mysql)$pdo->exec('SET FOREIGN_KEY_CHECKS=0');
    try{foreach($tables as $table){if(preg_match('/\A[a-z0-9_]+\z/D',$table)!==1)throw new LogicException('Unexpected fixture table.');$pdo->exec('DELETE FROM '.$table);}}
    finally{if($mysql)$pdo->exec('SET FOREIGN_KEY_CHECKS=1');}
    $GLOBALS['gocDenied']=[];$GLOBALS['gocParticipant']=null;$GLOBALS['gocHttpHook']=null;$GLOBALS['gocHttpReads']=[];$GLOBALS['gocCarrierCalls']=0;$GLOBALS['gocRecordingCalls']=0;
    $GLOBALS['gocSourceState']=$state;$GLOBALS['gocHead']=str_repeat('a',40);$GLOBALS['gocProviderStatus']=200;
    $now=time();$window=vp3_phone_fixture_call_window_v1($now);
    $pdo->exec("INSERT INTO users(id,is_active,password_hash,role,display_name,email) VALUES(1,1,'fixture-owner-password','member','Owner','owner@example.test'),(2,1,'fixture-admin-password','admin','Admin','admin@example.test'),(3,1,'fixture-other-password','member','Other owner','other@example.test')");
    $pdo->exec("INSERT INTO user_agents(id,owner_user_id,agent_key,display_name,agent_role,is_default,is_profile_agent) VALUES(7,1,'personal-main','Private Agent','personal',1,0),(8,1,'other-private','Other private Agent','personal',0,0),(9,3,'foreign','Foreign Agent','personal',1,0),(10,1,'profile','Public Profile','profile',0,1)");
    $pdo->exec("INSERT INTO chat_conversations(id,user_id,user_agent_id,title) VALUES(11,1,7,'Exact private Chat'),(12,1,8,'Other Agent Chat'),(13,1,NULL,'Main private Chat'),(14,1,10,'Profile Chat'),(21,3,9,'Other owner Chat')");
    $pdo->exec("INSERT INTO subscription_packages VALUES(1,'fixture','Fixture','Native test',10000,0,0,0,1,1)");
    foreach(['main_ai.access','phone.numbers','phone.voice','phone.sms','transcription.access'] as $key)$pdo->prepare('INSERT INTO package_entitlements VALUES(?,?,1,?,NULL)')->execute([1,$key,$key==='phone.numbers'?3:null]);
    foreach([1,2,3] as $owner)$pdo->prepare("INSERT INTO user_subscriptions(user_id,package_id,status,starts_at) VALUES(?,1,'active',?)")->execute([$owner,gmdate('Y-m-d H:i:s',$now-86400)]);
    $pdo->exec('INSERT INTO phone_sms_assignment_migrations_v111(id) VALUES(1)');
    $pdo->exec('INSERT INTO agent_github_watch_worker_v1(id) VALUES(1)');
    foreach(['phone_twilio_account_sid'=>'AC'.str_repeat('a',32),'phone_twilio_auth_token'=>ai_encrypt_secret('github-call-fixture-auth'),
        'phone_browser_api_key_sid_v1'=>'SK'.str_repeat('c',32),'phone_browser_twiml_app_sid_v1'=>'AP'.str_repeat('d',32),
        'phone_browser_api_key_secret_v1'=>ai_encrypt_secret('github-call-fixture-browser-secret'),
        'phone_voice_webhook_url_v130'=>'https://cloud.example/api/phone-voice-inbound-v130.php',
        'phone_voice_status_url_v130'=>'https://cloud.example/api/phone-voice-status-v130.php'] as $key=>$value)save_setting($key,$value);
    $pdo->exec("INSERT INTO phone_cloud_numbers_v100(id,provider,provider_sid,phone_e164,owner_user_id,agent_id,status,voice_enabled,sms_enabled) VALUES(1,'twilio','PN".str_repeat('b',32)."','+16025550101',1,7,'active',1,1)");
    goc_session(1);$owner=goc_user();
    VP3OperatorOwnerPhoneV1::saveNumber($pdo,$owner,['phone_e164'=>'+16025550100','expected_revision'=>'0'],$now-7200);
    // The independent GitHub consent must work while the Chat Canvas checkbox is off.
    VP3OperatorOwnerPhoneV1::savePreferences($pdo,$owner,['expected_revision'=>'1','update_scope'=>'important','max_calls_per_day'=>'1',
        'min_gap_minutes'=>'240','max_duration_seconds'=>'180']+$window,$now-7100);
    vp3_phone_browser_number_policy_set_v1($pdo,1,true,true);
    vp3_phone_recording_save_policy_v1($pdo,$owner,7,['enabled'=>true,'retain_audio'=>true,'transcribe'=>true,'analyze'=>false]);
    $app=['client_id'=>'Iv1.fixture123456789','client_secret'=>str_repeat('c',40),'slug'=>'github-calls-fixture'];
    save_setting('connections_github_app_v1',ai_encrypt_secret(json_encode($app,JSON_THROW_ON_ERROR)));
    vp3_github_store_grant_v1($pdo,$owner,['access'=>'ghu_'.str_repeat('X',36),'expires'=>$now+3600,'refresh'=>[]],
        ['id'=>1234,'login'=>'fixture-owner'],['fingerprint'=>vp3_github_fingerprint_v1($app),'existing_grant'=>'']);
    $grant=vp3_github_state_v1($pdo,$owner);
    $grant=vp3_github_policy_save_v1($pdo,$owner,['revision'=>$grant['revision'],'repositories'=>[7],'updates'=>true,'agent_read'=>true,'code_read'=>false],'goc_github_http');
    goc_session(null);
    return ['pdo'=>$pdo,'owner'=>$owner,'now'=>$now,'window'=>$window,'github_revision'=>$grant['revision'],
        'selection'=>['selected_agent_id'=>7,'conversation_id'=>11,'number_id'=>1]];
}

function goc_github_http(string $path,string $token,int $timeout):array
{
    if($timeout<=0||!str_starts_with($token,'ghu_'))throw new LogicException('Invalid fixture GitHub request.');
    if(db()->inTransaction())throw new LogicException('GitHub provider read entered a database transaction.');
    $GLOBALS['gocHttpReads'][]=$path;
    if(is_callable($GLOBALS['gocHttpHook']??null))($GLOBALS['gocHttpHook'])($path);
    $status=(int)($GLOBALS['gocProviderStatus']??200);
    if($status!==200)return ['status'=>$status,'headers'=>$status===429?['retry-after'=>'300']:[],'body'=>['message'=>'PRIVATE_PROVIDER_ERROR_SENTINEL']];
    $state=$GLOBALS['gocSourceState']??'failure';$head=$GLOBALS['gocHead']??str_repeat('a',40);$body=[];
    if(str_starts_with($path,'/user/installations?'))$body=['total_count'=>1,'installations'=>[['id'=>5]]];
    elseif(str_starts_with($path,'/user/installations/5/repositories?'))$body=['total_count'=>1,'repositories'=>[['id'=>7,'full_name'=>'fixture/private-repo','private'=>true,'default_branch'=>'main']]];
    elseif($path==='/repos/fixture/private-repo')$body=['id'=>7,'full_name'=>'fixture/private-repo'];
    elseif(preg_match('~/pulls/(\d+)$~',$path,$match))$body=['number'=>(int)$match[1],'title'=>'PRIVATE_PR_TITLE_SENTINEL','head'=>['sha'=>$head,'ref'=>'feature/test'],
        'base'=>['sha'=>str_repeat('b',40),'ref'=>'main'],'user'=>['login'=>'fixture-owner'],'state'=>$state==='merged'?'closed':'open','draft'=>false,
        'merged'=>$state==='merged','mergeable'=>$state!=='conflict','mergeable_state'=>$state==='conflict'?'dirty':'clean'];
    elseif(str_contains($path,'/check-runs'))$body=['total_count'=>1,'check_runs'=>[['id'=>101,'name'=>'PRIVATE_CHECK_NAME_SENTINEL','head_sha'=>$head,'check_suite'=>['id'=>17],
        'status'=>$state==='running'?'in_progress':'completed','conclusion'=>$state==='running'?null:($state==='failure'?'failure':'success')]]];
    elseif(str_contains($path,'/actions/runs'))$body=['total_count'=>1,'workflow_runs'=>[['id'=>102,'workflow_id'=>3,'check_suite_id'=>17,'head_sha'=>$head,
        'event'=>'pull_request','name'=>'PRIVATE_WORKFLOW_SENTINEL','status'=>$state==='running'?'in_progress':'completed','conclusion'=>$state==='running'?null:($state==='failure'?'failure':'success'),'run_attempt'=>1]]];
    elseif(str_contains($path,'/reviews'))$body=$state==='changes_requested'?[['id'=>103,'user'=>['login'=>'reviewer'],'state'=>'CHANGES_REQUESTED','commit_id'=>$head,'submitted_at'=>gmdate(DATE_ATOM)]]:[];
    elseif(str_contains($path,'/status'))$body=['sha'=>$head,'statuses'=>[],'total_count'=>0];
    else throw new LogicException('Unexpected fixture GitHub path: '.$path);
    return ['status'=>200,'headers'=>['x-ratelimit-remaining'=>'4990'],'body'=>$body];
}

/** Add an independently entitled owner for whole-worker budget qualification. */
function goc_add_owner(array $base,int $owner):array
{
    if($owner<4||$owner>99)throw new LogicException('Choose a fixture-only additional owner.');
    $pdo=$base['pdo'];$now=$base['now'];$agent=100+$owner;$chat=200+$owner;
    $destination='+'.(16025551000+$owner*2);$line='+'.(16025551001+$owner*2);
    $pdo->prepare("INSERT INTO users(id,is_active,password_hash,role,display_name,email) VALUES(?,1,'fixture-extra-password','member','Additional owner',?)")
        ->execute([$owner,'owner'.$owner.'@example.test']);
    $pdo->prepare("INSERT INTO user_agents(id,owner_user_id,agent_key,display_name,agent_role,is_default,is_profile_agent) VALUES(?,?,'personal-main','Private Agent','personal',1,0)")->execute([$agent,$owner]);
    $pdo->prepare("INSERT INTO chat_conversations(id,user_id,user_agent_id,title) VALUES(?,?,?,'Exact additional private Chat')")->execute([$chat,$owner,$agent]);
    $pdo->prepare("INSERT INTO user_subscriptions(user_id,package_id,status,starts_at) VALUES(?,1,'active',?)")->execute([$owner,gmdate('Y-m-d H:i:s',$now-86400)]);
    $pdo->prepare("INSERT INTO phone_cloud_numbers_v100(id,provider,provider_sid,phone_e164,owner_user_id,agent_id,status,voice_enabled,sms_enabled) VALUES(?,'twilio',?,?,?,?,'active',1,1)")
        ->execute([$owner,'PN'.str_pad(dechex($owner),32,'0',STR_PAD_LEFT),$line,$owner,$agent]);
    goc_session($owner);$user=goc_user($owner);
    VP3OperatorOwnerPhoneV1::saveNumber($pdo,$user,['phone_e164'=>$destination,'expected_revision'=>'0'],$now-7200);
    VP3OperatorOwnerPhoneV1::savePreferences($pdo,$user,['expected_revision'=>'1','update_scope'=>'important','max_calls_per_day'=>'1',
        'min_gap_minutes'=>'240','max_duration_seconds'=>'180']+$base['window'],$now-7100);
    vp3_phone_browser_number_policy_set_v1($pdo,$owner,true,true);
    vp3_phone_recording_save_policy_v1($pdo,$user,$agent,['enabled'=>true,'retain_audio'=>true,'transcribe'=>true,'analyze'=>false]);
    $app=vp3_github_app_v1();
    vp3_github_store_grant_v1($pdo,$user,['access'=>'ghu_'.str_repeat('X',36),'expires'=>$now+3600,'refresh'=>[]],
        ['id'=>1234+$owner,'login'=>'fixture-owner-'.$owner],['fingerprint'=>vp3_github_fingerprint_v1($app),'existing_grant'=>'']);
    $grant=vp3_github_state_v1($pdo,$user);
    $grant=vp3_github_policy_save_v1($pdo,$user,['revision'=>$grant['revision'],'repositories'=>[7],'updates'=>true,'agent_read'=>true,'code_read'=>false],'goc_github_http');
    goc_session(null);
    return ['pdo'=>$pdo,'owner'=>$user,'now'=>$now,'window'=>$base['window'],'github_revision'=>$grant['revision'],
        'selection'=>['selected_agent_id'=>$agent,'conversation_id'=>$chat,'number_id'=>$owner]];
}

function goc_load_adapter():void
{
    require_once dirname(__DIR__,2).'/includes/agent-github-escalations-v1.php';
    require_once dirname(__DIR__,2).'/includes/agent-operator-owner-github-v1.php';
    if(!vp3_github_escalations_ready_v1(db()))vp3_github_escalations_install_v1(db());
}
function goc_watch(array $fixture,int $number=17):array
{
    return vp3_github_watch_create_v1($fixture['pdo'],$fixture['owner'],7,$number,'goc_github_http',$fixture['now'],$fixture['github_revision']);
}
function goc_enroll(array $fixture,array $changes=[],int $number=17):array
{
    goc_load_adapter();$watch=goc_watch($fixture,$number);
    $binding=vp3_operator_owner_github_binding_v1($fixture['pdo'],$fixture['owner'],$fixture['selection'],$fixture['now']);
    if(empty($binding['ready']))throw new RuntimeException('Fixture GitHub route: '.($binding['reason']??'missing'));
    $input=['watch_id'=>$watch['id'],'watch_revision'=>$watch['revision'],'github_revision'=>$fixture['github_revision'],'expected_revision'=>'',
        'enabled'=>true,'importance'=>'high','min_priority'=>80,
        'triggers'=>['failure'=>true,'conflict'=>true,'changes_requested'=>true,'checks_passed'=>false,'merged'=>false],
        'binding_revision'=>$binding['binding_revision']]+$fixture['selection'];
    $saved=vp3_github_escalation_policy_save_v1($fixture['pdo'],$fixture['owner'],array_replace($input,$changes),$fixture['now']);
    return ['watch'=>$watch,'input'=>array_replace($input,$changes),'saved'=>$saved,'binding'=>$binding];
}
function goc_observe(array $fixture,int $offset=0):array
{
    $result=vp3_github_watch_tick_v1($fixture['pdo'],$fixture['now']+$offset,'goc_github_http');
    if($result['updated']<1)throw new RuntimeException('Fixture source did not publish: '.json_encode($result,JSON_THROW_ON_ERROR));
    $q=$fixture['pdo']->prepare('SELECT * FROM agent_github_incidents_v1 WHERE owner_user_id=? ORDER BY created_epoch,id');$q->execute([(int)$fixture['owner']['id']]);
    return $q->fetchAll(PDO::FETCH_ASSOC);
}
function goc_prepare(array $fixture,array $incident,int $offset=0):array
{
    $source=vp3_github_escalation_source_v1($fixture['pdo'],(int)$fixture['owner']['id'],$incident['id'],$fixture['now']+$offset);
    $prepared=vp3_operator_owner_github_prepare_v1($fixture['pdo'],$source,$fixture['now']+$offset);
    if(($prepared['state']??'')!=='prepared')throw new RuntimeException('Fixture native preparation: '.json_encode($prepared,JSON_THROW_ON_ERROR));
    return goc_request($prepared['request_id'],(int)$fixture['owner']['id']);
}
function goc_request(string $id,int $owner=1):array
{
    $q=db()->prepare('SELECT * FROM phone_agent_github_call_requests_v1 WHERE owner_user_id=? AND id=?');$q->execute([$owner,$id]);
    $row=$q->fetch(PDO::FETCH_ASSOC);$q->closeCursor();return $row?:throw new RuntimeException('Missing native GitHub request.');
}
function goc_occurrence(array $request):array
{
    $q=db()->prepare('SELECT * FROM phone_operator_occurrences_v1 WHERE owner_user_id=? AND event_id=? AND start_epoch=?');
    $q->execute([(int)$request['owner_user_id'],(int)$request['event_id'],(int)$request['start_epoch']]);$row=$q->fetch(PDO::FETCH_ASSOC);$q->closeCursor();return $row?:throw new RuntimeException('Missing native occurrence.');
}
/** Prepare through the real policy, watch, incident and native request boundaries. */
function goc_scenario(string $state='failure',array $policy=[]):array
{
    $f=goc_fixture($state);$enrolled=goc_enroll($f,$policy);$incidents=goc_observe($f);
    if(count($incidents)!==1)throw new RuntimeException('Expected one independent fixture incident.');
    return $f+['enrolled'=>$enrolled,'incident'=>$incidents[0],'request'=>goc_prepare($f,$incidents[0])];
}
function goc_dispatch(array $f,?callable $carrier=null,?int $at=null,?callable $http=null):string
{
    $r=$f['request'];return vp3_operator_carrier_attempt_v1($f['pdo'],(int)$r['owner_user_id'],(int)$r['event_id'],(int)$r['start_epoch'],
        $carrier??'goc_accept',$at??$f['now'],$http??'goc_github_http');
}
function goc_accept(array $plan,?string $sid=null):array
{
    if(db()->inTransaction())throw new LogicException('Carrier transport entered a database transaction.');
    ++$GLOBALS['gocCarrierCalls'];$GLOBALS['gocLastPlan']=$plan;$sid??='CA'.bin2hex(random_bytes(16));
    return vp3_operator_submit_scheduled_v1($plan,static function(string $method,string $path,array $fields)use($plan,$sid):array{
        if($method!=='POST'||!str_ends_with($path,'/Calls.json')||count($fields)!==7
            ||str_contains(json_encode($fields,JSON_THROW_ON_ERROR),'PRIVATE_'))throw new LogicException('Unexpected or private carrier payload.');
        return ['sid'=>$sid,'account_sid'=>$plan['account_sid'],'from'=>$fields['From'],'to'=>$fields['To']];
    });
}
function goc_callback(array $form,string $event,int|callable $clock,array $values=[],?callable $generator=null,?callable $recording=null):string
{
    $payload=array_replace($form,$values);$url=vp3_phone_browser_callback_v1('operator_answer',['event'=>$event]);
    $signature=vp3_phone_sms_twilio_signature_v110($url,$payload,'github-call-fixture-auth');
    $unexpected=false;
    $recording??=static function()use(&$unexpected):never{$unexpected=true;throw new LogicException('Unexpected fixture recording transport.');};
    $result=vp3_operator_answer_v1(db(),$event,$payload,$signature,$clock,$generator,$recording);
    if($unexpected)throw new LogicException('The callback unexpectedly attempted recording provider I/O.');
    return $result;
}
function goc_form(array $plan,string $sid):array
{
    return ['AccountSid'=>$plan['account_sid'],'CallSid'=>$sid,'From'=>$plan['fields']['From'],'To'=>$plan['fields']['To']];
}
function goc_active(array $f,int $delay=0):array
{
    $sid='CA'.bin2hex(random_bytes(16));$at=$f['now']+$delay;
    $result=goc_dispatch($f,static fn(array $plan):array=>goc_accept($plan,$sid),$at);
    if($result!=='submitted')throw new RuntimeException('Fixture call did not submit: '.$result);
    $plan=$GLOBALS['gocLastPlan'];$form=goc_form($plan,$sid);
    $prompt=goc_callback($form,'answer',$at+1);
    if(!str_contains($prompt,'recorded and transcribed')||!str_contains($prompt,'event=confirm'))throw new RuntimeException('Missing recording disclosure.');
    $gather=goc_callback($form,'confirm',$at+2,['Digits'=>'1'],null,goc_recording($form));
    if(!str_contains($gather,'event=turn1'))throw new RuntimeException('Fixture native recording or answer gate failed.');
    return ['sid'=>$sid,'plan'=>$plan,'form'=>$form,'at'=>$at,'request'=>goc_request($f['request']['id']),'gather'=>$gather];
}
function goc_recorded(array $f):array
{
    $active=goc_active($f);$recording=$GLOBALS['gocLastRecording'];
    goc_callback($active['form'],'recording',$f['now']+10,['RecordingSid'=>$recording,'RecordingStatus'=>'completed','RecordingDuration'=>'8',
        'RecordingSource'=>'StartCallRecordingAPI','RecordingChannels'=>'2','RecordingTrack'=>'both']);
    $q=$f['pdo']->prepare('SELECT * FROM phone_recording_jobs_v1 WHERE provider_recording_sid=?');$q->execute([$recording]);$job=$q->fetch(PDO::FETCH_ASSOC);$q->closeCursor();
    if(!$job)throw new RuntimeException('Fixture recording did not retain its signed job.');
    return ['active'=>$active,'job'=>$job,'call'=>vp3_phone_recording_call_v1($f['pdo'],$job)];
}
function goc_recording(array $form,?string $recordingSid=null):Closure
{
    $recordingSid??='RE'.bin2hex(random_bytes(16));
    return static function(string $method,string $path,array $fields)use($form,$recordingSid):array{
        if(db()->inTransaction())throw new LogicException('Recording transport entered a database transaction.');
        if($method!=='POST'||!str_ends_with($path,'/Calls/'.$form['CallSid'].'/Recordings.json')
            ||($fields['RecordingChannels']??null)!=='dual'||($fields['PlayBeep']??null)!=='true')throw new LogicException('Unexpected recording transport.');
        ++$GLOBALS['gocRecordingCalls'];$GLOBALS['gocLastRecording']=$recordingSid;
        return ['sid'=>$recordingSid,'account_sid'=>$form['AccountSid'],'call_sid'=>$form['CallSid'],'source'=>'StartCallRecordingAPI','status'=>'in-progress','channels'=>2];
    };
}
