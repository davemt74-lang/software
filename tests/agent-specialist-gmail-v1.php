<?php
declare(strict_types=1);

require_once dirname(__DIR__).'/includes/agent-email-composer-v1.php';
require_once dirname(__DIR__).'/includes/agent-capability-chat-v1.php';
require_once dirname(__DIR__).'/includes/agent-chat-boundary-v380.php';
require_once dirname(__DIR__).'/includes/knowledge-retrieval-v162.php';
require_once dirname(__DIR__).'/includes/participant-updates-v1.php';
require_once dirname(__DIR__).'/includes/agent-tool-json-v1.php';
require_once dirname(__DIR__).'/includes/subscription-entitlements-v340.php';

function db():PDO{return $GLOBALS['pdo'];}
function setting(string $key,mixed $fallback=''):mixed{return $fallback;}
function url(string $path):string{return $path;}
function has_permission(string $key,array $user):bool{return !empty($user['is_active']);}
function table_exists(string $name):bool{$q=db()->prepare('SELECT 1 FROM information_schema.tables WHERE table_schema=DATABASE() AND table_name=?');$q->execute([$name]);return(bool)$q->fetchColumn();}
function subscription_schema_ready(?PDO $pdo=null):bool{return table_exists('subscription_packages');}
function subscription_is_internal_admin(?array $user=null):bool{return false;}
function subscription_current_for_user_id(int $owner,?PDO $pdo=null,bool $lock=false):?array{
    $q=($pdo??db())->prepare("SELECT s.*,p.name package_name FROM user_subscriptions s JOIN subscription_packages p ON p.id=s.package_id WHERE user_id=? AND status='active' AND starts_at<=CURRENT_TIMESTAMP AND (ends_at IS NULL OR ends_at>CURRENT_TIMESTAMP) ORDER BY s.id DESC LIMIT 1".($lock?' FOR UPDATE':''));$q->execute([$owner]);return $q->fetch()?:null;
}
function subscription_current(?array $user=null):?array{return $user?subscription_current_for_user_id((int)$user['id']):null;}
function subscription_entitlement_row(int $package,string $key):?array{$q=db()->prepare('SELECT is_enabled,limit_value,metadata_json FROM package_entitlements WHERE package_id=? AND capability_key=?');$q->execute([$package,$key]);return $q->fetch()?:null;}
function sg_check(bool $ok,string $label):void{if(!$ok)throw new RuntimeException($label);$GLOBALS['checks']=($GLOBALS['checks']??0)+1;echo 'PASS '.$label.PHP_EOL;}
function sg_edit(bool $enabled):void{$state=vp3_specialist_management_state_v1(db(),$GLOBALS['owner']);vp3_specialist_management_update_v1(db(),$GLOBALS['owner'],'gmail',$state['revision'],['enabled'=>$enabled,'activity_mode'=>'proactive']);}
function sg_reject(callable $work,string $label):void{try{$work();}catch(Vp3SpecialistUnavailableV1){sg_check(true,$label);return;}throw new RuntimeException('Expected specialist denial: '.$label);}

$dsn=(string)getenv('VP3_TEST_MYSQL_DSN');if(!str_starts_with($dsn,'mysql:'))throw new RuntimeException('Native MySQL is required.');
$login=getenv('VP3_TEST_MYSQL_USER')?:'root';$password=(string)getenv('VP3_TEST_MYSQL_PASS');
$options=[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC,PDO::ATTR_EMULATE_PREPARES=>false];
$server=new PDO($dsn,$login,$password,$options);$database='vp3_specialist_gmail_'.bin2hex(random_bytes(6));
$server->exec('CREATE DATABASE `'.$database.'` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');
$fixture=sys_get_temp_dir().'/vp3-specialist-gmail-'.bin2hex(random_bytes(8));mkdir($fixture,0700,true);define('STONEFELLOW_ROOT',$fixture);
$config=['connections'=>['gmail'=>['client_id'=>'specialist-gmail-fixture','client_secret'=>str_repeat('x',24),'redirect_uri'=>'https://fixture.example.test/connection-oauth.php']]];
try{
    $pdo=new PDO(preg_replace('/;dbname=[^;]+/','',$dsn).';dbname='.$database,$login,$password,$options);
    $pdo->exec("CREATE TABLE users(id INT UNSIGNED PRIMARY KEY,is_active INT NOT NULL);INSERT INTO users VALUES(1,1);
        CREATE TABLE settings(setting_key VARCHAR(190) PRIMARY KEY,setting_value TEXT NOT NULL);
        CREATE TABLE chat_conversations(id BIGINT UNSIGNED PRIMARY KEY,user_id INT UNSIGNED,user_agent_id BIGINT UNSIGNED NULL,title VARCHAR(190) NOT NULL DEFAULT '',updated_at DATETIME DEFAULT CURRENT_TIMESTAMP);
        INSERT INTO chat_conversations(id,user_id) VALUES(11,1);
        CREATE TABLE chat_messages(id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,conversation_id BIGINT UNSIGNED,user_id INT UNSIGNED NULL,role VARCHAR(20),message TEXT,context_json TEXT,created_at DATETIME DEFAULT CURRENT_TIMESTAMP);
        CREATE TABLE subscription_packages(id INT PRIMARY KEY,name VARCHAR(100));INSERT INTO subscription_packages VALUES(1,'Gmail fixture');
        CREATE TABLE package_entitlements(package_id INT,capability_key VARCHAR(190),is_enabled INT,limit_value INT NULL,metadata_json TEXT NULL,PRIMARY KEY(package_id,capability_key));
        INSERT INTO package_entitlements VALUES(1,'main_ai.access',1,NULL,NULL),(1,'specialists.extra_slots',1,5,NULL),(1,'specialist.gmail.access',1,NULL,NULL);
        CREATE TABLE user_subscriptions(id INT PRIMARY KEY,user_id INT,package_id INT,status VARCHAR(30),starts_at DATETIME,ends_at DATETIME NULL);
        INSERT INTO user_subscriptions VALUES(1,1,1,'active','2020-01-01',NULL);
        CREATE TABLE user_entitlement_grants(id INT PRIMARY KEY,user_id INT,capability_key VARCHAR(190),is_enabled INT,limit_value INT NULL,status VARCHAR(30),starts_at DATETIME,ends_at DATETIME NULL)");
    agent_connections_install_v1($pdo);vp3_specialist_management_ensure_schema_v1($pdo);
    $grant=str_repeat('a',64);$pdo->prepare("INSERT INTO agent_connections_v1(id,owner_user_id,provider,external_account_id,account_email,status,read_enabled,send_enabled,followups_enabled,authorization_key,client_fingerprint,access_token_enc,refresh_token_enc,access_expires_at) VALUES(7,1,'gmail','fixture-mailbox','owner@example.test','connected',1,1,1,?,?,?,'',?)")
        ->execute([$grant,agent_connections_client_fingerprint_v1(),ai_encrypt_secret('fixture-token'),time()+3600]);
    $owner=['id'=>1,'is_active'=>1];$principal=['kind'=>'system','agent_id'=>0];$key='private-gmail-fixture';$calls=0;
    $act=static fn(array $input,?callable $model=null):array=>agent_connection_email_chat_action_v1($pdo,$owner,$principal,11,$input,$key,static fn()=>throw new RuntimeException('No live Gmail request is permitted.'),$model);
    $draft=$act(['action'=>'compose_create','request_id'=>str_repeat('c',32),'to'=>'recipient@example.test','subject'=>'Saved subject','body'=>'Preserve this private draft.']);
    sg_edit(false);
    sg_reject(fn()=>$act(['action'=>'compose_generate','draft_id'=>$draft['id'],'review_token'=>$draft['review_token'],'instruction'=>'Write a concise note.']),
        'disabled Gmail rejects the actual composer writing admission');
    sg_check((int)$pdo->query('SELECT COUNT(*) FROM agent_specialist_management_jobs_v1')->fetchColumn()===0,'a denied writing request leaves no admitted specialist job');
    sg_edit(true);
    $queued=$act(['action'=>'compose_generate','draft_id'=>$draft['id'],'review_token'=>$draft['review_token'],'instruction'=>'Write a concise note.']);
    $old=agent_connection_email_chat_payload_v1(agent_connection_email_chat_draft_v1($pdo,1,0,11,$draft['id']))['write']['attempt'];
    sg_check((int)$pdo->query("SELECT COUNT(*) FROM agent_specialist_management_jobs_v1 WHERE source_kind='gmail-write'")->fetchColumn()===1,
        'the actual saved write request admits its immutable attempt identity');
    sg_edit(false);sg_edit(true);
    $failed=$act(['action'=>'advance_write','draft_id'=>$draft['id']],static function()use(&$calls):array{$calls++;return ['ok'=>true,'answer'=>'{}'];});
    sg_check($calls===0&&$failed['status']==='write_failed'&&$failed['body']===$draft['body'],
        'disable and re-enable stop the actual old writer before model dispatch while preserving its editable draft');
    $soul=agent_brain_soul_profile_v1($owner,'email');agent_brain_soul_update_v1($owner,'email',$soul['revision'],'save',"Keep the owner’s original violet writing style.\n");
    $retry=$act(['action'=>'retry_write','draft_id'=>$draft['id'],'review_token'=>$failed['review_token']]);
    $new=agent_connection_email_chat_payload_v1(agent_connection_email_chat_draft_v1($pdo,1,0,11,$draft['id']))['write']['attempt'];
    sg_check($new!==$old,'an explicit retry receives a fresh native attempt after re-enabling');
    $receipt=null;
    $model=static function(string $json,array $service,array $control)use(&$calls,&$receipt,$owner):array{
        $calls++;$data=json_decode($json,true,8,JSON_THROW_ON_ERROR);$runtime=$control['_specialist_runtime'];$receipt=$runtime->receipt();
        sg_check($runtime instanceof Vp3SpecialistRuntimeV1&&$runtime->specialist()==='gmail'
            &&$data['email_soul']===$runtime->soulProfile()['content'],'native writer and structured email prompt use the exact same sealed Gmail Soul');
        sg_check($control['before_gmail_reply_dispatch'](),'the managed writer retains the native one-use source and lease callback');
        $soul=agent_brain_soul_profile_v1($owner,'email');agent_brain_soul_update_v1($owner,'email',$soul['revision'],'save',"Use the next green writing style.\n");
        sg_check(str_contains($runtime->instructions(),'original violet')&&!str_contains($runtime->instructions(),'next green'),
            'a mid-inference Soul edit does not replace the executing writer snapshot');
        return ['ok'=>true,'answer'=>'{"subject":"Prepared subject","body":"A prepared private reply."}'];
    };
    $ready=$act(['action'=>'advance_write','draft_id'=>$draft['id']],$model);
    $payload=agent_connection_email_chat_payload_v1(agent_connection_email_chat_draft_v1($pdo,1,0,11,$draft['id']));
    sg_check($ready['status']==='prepared'&&$calls===1&&$payload['soul_version']===$receipt['specialist_soul_version']
        &&$payload['soul_revision']===$receipt['specialist_soul_revision'],'actual saved draft attributes exactly the Soul version used by its successful provider call');
    $queued=$act(['action'=>'compose_generate','draft_id'=>$draft['id'],'review_token'=>$ready['review_token'],'instruction'=>'Try another version.']);
    $failed=$act(['action'=>'advance_write','draft_id'=>$draft['id']],static function(string $json,array $service,array $control):array{
        $control['before_gmail_reply_dispatch']();sg_edit(false);return ['ok'=>true,'answer'=>'{"subject":"Late result","body":"This must not replace the saved draft."}'];
    });
    sg_check($failed['status']==='write_failed'&&$failed['body']===$ready['body'],'revocation during the actual writer discards its late result before draft commit');
    sg_edit(true);require_once dirname(__DIR__).'/includes/agent-email-followthrough-v1.php';
    $followthrough=['id'=>str_repeat('f',32),'source_revision'=>1];agent_email_followthrough_specialist_admit_v1($pdo,$owner,$followthrough);
    sg_edit(false);sg_edit(true);
    sg_reject(fn()=>vp3_specialist_native_job_v1($pdo,$owner,'gmail',true,'gmail-followthrough',$followthrough['id'].':1'),
        'an old automatic followthrough preparation stays fenced after re-enabling');
    $followthrough['source_revision']=2;agent_email_followthrough_specialist_admit_v1($pdo,$owner,$followthrough);
    sg_check(vp3_specialist_native_job_v1($pdo,$owner,'gmail',true,'gmail-followthrough',$followthrough['id'].':2')->specialist()==='gmail',
        'a new explicit deadline revision admits a fresh followthrough preparation');
    echo 'SPECIALIST_GMAIL_V1=PASS ('.$GLOBALS['checks'].' assertions, mysql)'.PHP_EOL;
}finally{
    $server->exec('DROP DATABASE IF EXISTS `'.$database.'`');
    $files=new RecursiveIteratorIterator(new RecursiveDirectoryIterator($fixture,FilesystemIterator::SKIP_DOTS),RecursiveIteratorIterator::CHILD_FIRST);
    foreach($files as $file){if($file->isDir()&&!$file->isLink())rmdir($file->getPathname());else unlink($file->getPathname());}rmdir($fixture);
}
