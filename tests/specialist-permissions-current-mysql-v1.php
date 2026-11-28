<?php
declare(strict_types=1);

// Real native permission helpers, two independent MySQL connections and an
// established REPEATABLE READ snapshot. Never connects to an application DB.
$dsn=getenv('VP3_TEST_MYSQL_DSN');
if(!$dsn)throw new RuntimeException('VP3_TEST_MYSQL_DSN is required.');
$user=getenv('VP3_TEST_MYSQL_USER')?:'root';$password=getenv('VP3_TEST_MYSQL_PASS')?:'';
$dsn=preg_replace('/;dbname=[^;]*/','',$dsn);
$database='sm1_permissions_'.bin2hex(random_bytes(6));
$options=[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC];
$server=new PDO($dsn,$user,$password,$options);
$server->exec('CREATE DATABASE `'.$database.'`');
$pdo=$GLOBALS['pdo']=new PDO($dsn.';dbname='.$database,$user,$password,$options);
$writer=new PDO($dsn.';dbname='.$database,$user,$password,$options);
function db():PDO{return $GLOBALS['pdo'];}
function setting(string $key,mixed $default=''):mixed{return $key==='personal_capabilities_seed_v242'?'1':$default;}
require dirname(__DIR__).'/includes/permissions.php';
require dirname(__DIR__).'/includes/personal-capabilities-v242.php';
$checks=0;
function current_check(bool $ok,string $label):void{if(!$ok)throw new RuntimeException('FAIL '.$label);$GLOBALS['checks']++;}
try{
    $pdo->exec('CREATE TABLE users(id INT PRIMARY KEY,role VARCHAR(40),is_active INT) ENGINE=InnoDB');
    $pdo->exec('CREATE TABLE user_account_types(user_id INT,role VARCHAR(40),assigned_explicitly_at DATETIME NULL,PRIMARY KEY(user_id,role)) ENGINE=InnoDB');
    $pdo->exec('CREATE TABLE permissions(permission_key VARCHAR(100) PRIMARY KEY) ENGINE=InnoDB');
    $pdo->exec('CREATE TABLE role_permissions(role VARCHAR(40),permission_key VARCHAR(100),PRIMARY KEY(role,permission_key)) ENGINE=InnoDB');
    $pdo->exec("INSERT INTO users VALUES(1,'fan',1)");
    $pdo->exec("INSERT INTO role_permissions VALUES('fan','account.access'),('fan','chat.access'),('fan','profile_agent.access')");
    $owner=['id'=>1,'role'=>'admin','is_active'=>1,'roles'=>['admin']];
    current_check(has_permission('chat.access',$owner,true),'native current check grants actual stored fan permission');
    current_check(!user_has_role('admin',$owner,true),'copied role list never supplies administrator authority');
    $pdo->exec('SET SESSION TRANSACTION ISOLATION LEVEL REPEATABLE READ');
    $pdo->beginTransaction();
    current_check(has_permission('chat.access',$owner),'seed ordinary permission snapshot');
    $writer->exec("DELETE FROM role_permissions WHERE role='fan' AND permission_key='chat.access'");
    current_check(has_permission('chat.access',$owner),'fixture proves ordinary read still sees the old grant');
    current_check(!has_permission('chat.access',$owner,true),'current permission check sees committed revocation inside old snapshot');
    $pdo->rollBack();
    $writer->exec("INSERT INTO user_account_types VALUES(1,'admin',NOW())");
    $pdo->beginTransaction();
    current_check(user_has_role('admin',$owner),'seed additional role snapshot');
    $writer->exec("DELETE FROM user_account_types WHERE user_id=1 AND role='admin'");
    current_check(user_has_role('admin',$owner),'ordinary role lookup demonstrates old snapshot');
    current_check(!user_has_role('admin',$owner,true),'current role lookup observes removed secondary administrator role');
    $pdo->rollBack();
    $writer->exec("UPDATE users SET role='admin' WHERE id=1");
    $pdo->beginTransaction();current_check(user_has_role('admin',$owner),'seed primary administrator snapshot');
    $writer->exec("UPDATE users SET role='fan' WHERE id=1");
    current_check(!has_permission('users.manage',$owner,true),'fresh permission path observes demoted primary administrator');
    $pdo->rollBack();
    $pdo->beginTransaction();current_check(personal_capability_has_v242('profile_agent.access',$owner),'seed personal Profile capability');
    $writer->exec("DELETE FROM role_permissions WHERE role='fan' AND permission_key='profile_agent.access'");
    current_check(!personal_capability_has_v242('profile_agent.access',$owner,true),'Profile current check observes revoked permission without default fallback');
    $pdo->rollBack();
    $pdo->beginTransaction();current_check(has_permission('account.access',$owner),'seed active account snapshot');
    $writer->exec('UPDATE users SET is_active=0 WHERE id=1');
    current_check(!has_permission('account.access',$owner,true),'current check observes suspension despite copied active principal');
    $pdo->rollBack();
    echo 'PASS native current permissions: '.$checks.' MySQL snapshot and revocation checks'.PHP_EOL;
}finally{
    if($pdo->inTransaction())$pdo->rollBack();$pdo=null;$writer=null;unset($GLOBALS['pdo']);
    $server->exec('DROP DATABASE `'.$database.'`');
}
