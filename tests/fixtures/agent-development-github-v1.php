<?php
declare(strict_types=1);
if(!defined('STONEFELLOW_ROOT'))define('STONEFELLOW_ROOT',getenv('VP3_PR_FIXTURE_ROOT')?:sys_get_temp_dir().'/vp3-pr-fixture-'.getmypid());
if(!is_dir(STONEFELLOW_ROOT))mkdir(STONEFELLOW_ROOT,0700,true);
require_once dirname(__DIR__,2).'/includes/ai-settings.php';
require_once dirname(__DIR__,2).'/includes/agent-development-github-v1.php';
function db():PDO{return $GLOBALS['pr_fixture_pdo'];}
function current_user():?array{$id=(int)($_SERVER['HTTP_X_TEST_USER']??1);if(!$id)return null;$q=db()->prepare('SELECT * FROM users WHERE id=?');$q->execute([$id]);return $q->fetch(PDO::FETCH_ASSOC)?:null;}
function user_has_role(string $role,?array $u=null,bool $fresh=false):bool{$u??=current_user();$q=db()->prepare('SELECT role FROM users WHERE id=?');$q->execute([(int)($u['id']??0)]);return $q->fetchColumn()===$role;}
function has_permission(string $p,?array $u=null,bool $fresh=false):bool{return (user_has_role('admin',$u)||in_array($p,['account.access','chat.access'],true))&&($_SERVER['HTTP_X_TEST_DENY']??'')!==$p;}
function vp3_participant_scope_v1():?array{return ($_SERVER['HTTP_X_TEST_PARTICIPANT']??'')==='1'?['id'=>7]:null;}
function setting(string $key,mixed $default=''):mixed{$q=db()->prepare('SELECT setting_value FROM settings WHERE setting_key=?');$q->execute([$key]);$v=$q->fetchColumn();return $v===false?$default:$v;}
function csrf_token():string{return 'pr-fixture-csrf-'.(current_user()['id']??0);}
function site_config(string $key,mixed $default=null):mixed{return $key==='base_url'?($GLOBALS['pr_fixture_base_url']??'https://fixture.example.test'):$default;}
function url(string $path):string{return ($GLOBALS['pr_fixture_base_path']??'').$path;}
function e(mixed $v):string{return htmlspecialchars((string)$v,ENT_QUOTES,'UTF-8');}
function require_login():void{if(!current_user())throw new RuntimeException('Sign in');}
function user_role_labels(array $u):array{return ['Platform admin'];}
function flash(string $key,mixed $value=null):mixed{return null;}
function notification_unread_count(array $u):int{return 0;}
function notification_recent(array $u,int $n):array{return [];}
function user_avatar_url(array $u):string{return '';}
function user_initials(array $u):string{return 'DE';}
function permission_v105_has(string $p):bool{return false;}
function csrf_field():string{return '<input type="hidden" name="csrf_token" value="'.e(csrf_token()).'">';}
function verify_csrf():bool{return is_string($_POST['csrf_token']??null)&&hash_equals(csrf_token(),$_POST['csrf_token']);}
function redirect(string $path):never{header('Location: '.$path);exit;}
function member_agent_voice_enabled(array $u):bool{return false;}
if(!defined('VP3_GITHUB_NATIVE_PHONE_FIXTURE_V1')){function vp3_phone_workspace_available_v1($pdo,$u):bool{return false;}}
function vp3_catch_up_page_binding_v1($u):string{return 'pr-fixture-owner-'.($u['id']??0);}
function chat_settings_agent_orb_shape_v237($p,$u):string{return 'orbit';}
function chat_settings_agent_orb_shape_schema_ready_v237($p):bool{return false;}

function pr_fixture_connect():PDO
{
    $dsn=getenv('VP3_TEST_MYSQL_DSN')?:'sqlite:'.(getenv('VP3_PR_FIXTURE_DB')?:':memory:');
    if(str_starts_with($dsn,'mysql:')){
        $server=new PDO($dsn,getenv('VP3_TEST_MYSQL_USER')?:'root',getenv('VP3_TEST_MYSQL_PASS')?:'', [PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
        $name='vp3_pr_tracker_'.bin2hex(random_bytes(5));$server->exec('CREATE DATABASE '.$name.' CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');
        register_shutdown_function(static fn()=>$server->exec('DROP DATABASE IF EXISTS '.$name));
        $dsn=preg_replace('/;dbname=[^;]*/','',$dsn).';dbname='.$name;
    }
    $pdo=new PDO($dsn,getenv('VP3_TEST_MYSQL_USER')?:null,getenv('VP3_TEST_MYSQL_PASS')?:null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC]);
    $GLOBALS['pr_fixture_pdo']=$pdo;return $pdo;
}
function pr_fixture_seed(PDO $pdo):void
{
    $engine=$pdo->getAttribute(PDO::ATTR_DRIVER_NAME)==='sqlite'?'':' ENGINE=InnoDB';
    $pdo->exec('CREATE TABLE users(id INT UNSIGNED PRIMARY KEY,role VARCHAR(30),is_active INT,display_name VARCHAR(80),email VARCHAR(100))'.$engine);
    $pdo->exec("INSERT INTO users VALUES(1,'admin',1,'Fixture Admin','fixture@example.test'),(2,'admin',1,'Other Admin','other@example.test'),(3,'member',1,'Member','member@example.test')");
    $pdo->exec('CREATE TABLE settings(setting_key VARCHAR(190) PRIMARY KEY,setting_value TEXT NOT NULL)'.$engine);
    $primary=$pdo->getAttribute(PDO::ATTR_DRIVER_NAME)==='sqlite'?'INTEGER PRIMARY KEY AUTOINCREMENT':'BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY';
    $pdo->exec("CREATE TABLE agent_connections_v1(id $primary,owner_user_id INT UNSIGNED NOT NULL,provider VARCHAR(32) NOT NULL,external_account_id VARCHAR(100),account_email VARCHAR(255),status VARCHAR(30),read_enabled INT,send_enabled INT,followups_enabled INT,authorization_key VARCHAR(64),client_fingerprint VARCHAR(64),access_token_enc TEXT,refresh_token_enc TEXT,access_expires_at BIGINT,created_at DATETIME DEFAULT CURRENT_TIMESTAMP,updated_at DATETIME DEFAULT CURRENT_TIMESTAMP,UNIQUE(owner_user_id,provider))".$engine);
    $pdo->exec('CREATE TABLE chat_conversations(id BIGINT UNSIGNED PRIMARY KEY,user_id INT UNSIGNED)'.$engine);
    $pdo->exec('CREATE TABLE user_account_types(user_id INT UNSIGNED,role VARCHAR(30),assigned_explicitly_at DATETIME NULL,PRIMARY KEY(user_id,role))'.$engine);
    require_once dirname(__DIR__,2).'/includes/agent-development-v1.php';vp3_dev_install_v1($pdo);
    $pdo->exec("INSERT INTO agent_development_controls_v1 VALUES(1,'outline',1,1)");
}
function pr_fixture_pr(int $number):array
{
    $head=str_pad(dechex($number),40,'a',STR_PAD_LEFT);
    return ['number'=>$number,'title'=>[1008=>'Recover Chat loading and phone replies',1011=>'Admin dashboard and verified reports',1012=>'Agent Eyes startup recovery',1014=>'Gesture controls',1015=>'Hardware Builds canvas'][$number]??'Fixture pull request',
        'head'=>['sha'=>$head,'ref'=>'feature/'.$number],'base'=>['sha'=>str_repeat('b',40),'ref'=>'main'],
        'user'=>['login'=>'fixture-admin'],'state'=>'open','draft'=>false,'merged'=>false,'mergeable'=>true,'mergeable_state'=>'clean'];
}
function vp3_dev_pr_http_v1(string $path,string $token,int $timeout):array
{
    $GLOBALS['pr_fixture_reads'][]=$path;$scenario=$_SERVER['HTTP_X_TEST_SCENARIO']??'';
    if($scenario==='rate')return ['status'=>403,'headers'=>['x-ratelimit-remaining'=>'0','x-ratelimit-reset'=>(string)(time()+120)],'body'=>['message'=>'SECRET PROVIDER BODY']];
    if($scenario==='outage')return ['status'=>503,'headers'=>[],'body'=>['message'=>'SECRET PROVIDER BODY']];
    $body=[];
    if($path==='/user')$body=['id'=>1234,'login'=>'fixture-admin'];
    elseif($path==='/repos/davemt74-lang/software')$body=['id'=>1357596172,'full_name'=>'davemt74-lang/software'];
    elseif(str_starts_with($path,'/user/installations?'))$body=['total_count'=>1,'installations'=>[['id'=>5]]];
    elseif(str_starts_with($path,'/user/installations/5/repositories?'))$body=['total_count'=>1,'repositories'=>[['id'=>1357596172,'full_name'=>'davemt74-lang/software','private'=>true,'default_branch'=>'main']]];
    elseif(preg_match('~/branches/(.+)$~',$path,$branch))$body=['name'=>rawurldecode($branch[1]),'commit'=>['sha'=>str_repeat('a',40)]];
    elseif(preg_match('~/pulls\?~',$path))$body=array_map('pr_fixture_pr',[1008,1011,1012,1014,1015]);
    elseif(preg_match('~/pulls/(\d+)$~',$path,$m))$body=pr_fixture_pr((int)$m[1]);
    elseif(str_contains($path,'/check-runs')){
        $head=explode('/',explode('/commits/',$path)[1])[0];$checks=[];
        foreach(['Build','Database','Browser','Security','Package'] as $i=>$name)$checks[]=['id'=>100+$i,'name'=>$name,'head_sha'=>$head,'check_suite'=>['id'=>7],
            'status'=>$i===4?'in_progress':'completed','conclusion'=>$i===4?null:'success'];
        $body=['total_count'=>5,'check_runs'=>$checks];
    }elseif(str_contains($path,'/actions/runs')){
        parse_str(parse_url($path,PHP_URL_QUERY),$query);$body=['total_count'=>1,'workflow_runs'=>[['id'=>44,'workflow_id'=>3,'check_suite_id'=>7,'head_sha'=>$query['head_sha'],'event'=>'pull_request','name'=>'Runtime Journey','status'=>'in_progress','conclusion'=>null,'run_attempt'=>2]]];
    }elseif(str_contains($path,'/reviews'))$body=[];
    elseif(str_contains($path,'/status'))$body=['statuses'=>[],'total_count'=>0];
    else throw new RuntimeException('Unregistered fixture GitHub GET '.$path);
    return ['status'=>200,'headers'=>['x-ratelimit-remaining'=>'4990'],'body'=>$body];
}

function pr_fixture_github_grant(PDO $pdo,array $actor):array
{
    require_once dirname(__DIR__,2).'/includes/agent-connection-github-v1.php';
    if(!vp3_github_app_v1())vp3_github_app_save_v1($pdo,['id'=>1],['client_id'=>'Iv1.fixture123456789','client_secret'=>str_repeat('c',40),'slug'=>'vp3-fixture'],hash('sha256',''));
    $pending=vp3_github_begin_v1($pdo,$actor)['pending'];$token='ghu_'.str_repeat('T',36);
    vp3_github_store_grant_v1($pdo,$actor,['access'=>$token,'expires'=>time()+3600,'refresh'=>[]],['id'=>1234+(int)$actor['id'],'login'=>'fixture-admin'],$pending);
    $state=vp3_github_state_v1($pdo,$actor);
    return vp3_github_policy_save_v1($pdo,$actor,['revision'=>$state['revision'],'repositories'=>[1357596172],'updates'=>false,'agent_read'=>false,'code_read'=>false],'vp3_dev_pr_http_v1');
}
