<?php
declare(strict_types=1);
// Minimal private database. Another connection holds the same row lock as
// specialist scheduling while an authenticated Chat read passes through boot.
require_once __DIR__.'/../includes/subscriptions.php';
require_once __DIR__.'/../includes/artist-workspaces-v104.php';
function db():PDO {return $GLOBALS['reader'];}
function current_user():array {return ['id'=>1,'role'=>'admin'];}
function setting(string $key, string $default=''):string {return VP3_CONTEXTUAL_TEAM_MIGRATION;}
function table_exists(string $name):bool {
    $s=db()->prepare('SELECT 1 FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=?');
    $s->execute([$name]);return (bool)$s->fetchColumn();
}
function column_exists(string $table,string $name):bool {
    $s=db()->prepare('SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=? AND COLUMN_NAME=?');
    $s->execute([$table,$name]);return (bool)$s->fetchColumn();
}
$dsn=getenv('VP3_TEST_MYSQL_DSN');
if(!$dsn)throw new RuntimeException('VP3_TEST_MYSQL_DSN required');
$connect=static fn()=>new PDO($dsn,getenv('VP3_TEST_MYSQL_USER')?:'root',getenv('VP3_TEST_MYSQL_PASS')?:'',
    [PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC]);
$reader=$connect();$worker=$connect();$name='vp3_ddd_'.bin2hex(random_bytes(6));
$reader->exec('CREATE DATABASE '.$name);
try{
    $worker->exec('USE '.$name);$reader->exec('USE '.$name);
    $reader->exec("SET time_zone='+00:00'");
    $reader->exec('SET SESSION innodb_lock_wait_timeout=1');
    $reader->exec("CREATE TABLE users(id INT UNSIGNED NOT NULL PRIMARY KEY,role VARCHAR(32)) ENGINE=InnoDB");
    $reader->exec("INSERT INTO users VALUES(1,'admin')");
    $reader->exec("CREATE TABLE artist_team_members(id INT PRIMARY KEY)");
    $reader->exec("CREATE TABLE user_account_types(user_id INT,role VARCHAR(32),PRIMARY KEY(user_id,role)) ENGINE=InnoDB");
    $reader->exec("INSERT INTO user_account_types VALUES(1,'admin')");
    subscription_ensure_schema($reader);
    subscription_lifecycle_ensure_schema($reader);
    $reader->exec("INSERT INTO subscription_packages(slug,name,ai_tokens_monthly,monthly_price_cents) VALUES ('ddd-fixture','DDD',1000,1000)");
    $package=(int)$reader->lastInsertId();
    $reader->exec("INSERT INTO user_subscriptions(user_id,package_id,status,assignment_source,billing_required,starts_at,current_period_start,current_period_end)
        VALUES(1,$package,'complimentary','complimentary',0,NOW()-INTERVAL 2 MONTH,NOW(),NOW()+INTERVAL 1 MONTH)");
    subscription_lifecycle_boot();
    $worker->beginTransaction();
    $worker->query('SELECT id FROM users WHERE id=1 FOR UPDATE')->fetchColumn();
    $waits=[];
    foreach(['subscription_lifecycle_boot','artist_workspace_v104_boot_contextual_roles'] as $boot){
        $start=hrtime(true);
        $boot();
        $ms=round((hrtime(true)-$start)/1e6,2);
        echo "$boot with owner lock held: $ms ms\n";
        if($ms>=900||$reader->inTransaction())$waits[]=$boot;
    }
    $worker->rollBack();
    if($waits)throw new RuntimeException('Unnecessary owner lock: '.implode(', ',$waits));
    // Real changes still use the authoritative locking path.
    $reader->exec("UPDATE user_subscriptions SET current_period_end=NOW()-INTERVAL 1 DAY");
    subscription_lifecycle_boot();
    if((int)$reader->query('SELECT COUNT(*) FROM user_subscriptions WHERE current_period_end>NOW()')->fetchColumn()!==1)
        throw new RuntimeException('Renewal missed');
    foreach(["INSERT INTO user_account_types VALUES(1,'producer')","UPDATE users SET role='manager' WHERE id=1"] as $legacy){
        $reader->exec($legacy);
        artist_workspace_v104_boot_contextual_roles();
        if($reader->query("SELECT role FROM users WHERE role IN ('manager','producer')")->fetchColumn()
            ||$reader->query("SELECT role FROM user_account_types WHERE role IN ('manager','producer')")->fetchColumn())
            throw new RuntimeException('Legacy role survived');
    }
    echo "PASS isolated owner lock, renewal and contextual role cleanup\n";
}finally{
    if($worker->inTransaction())$worker->rollBack();
    if($reader->inTransaction())$reader->rollBack();
    $reader->exec('DROP DATABASE '.$name);
}
