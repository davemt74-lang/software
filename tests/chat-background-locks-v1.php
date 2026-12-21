<?php
declare(strict_types=1);
// Disposable loopback database only. Never touch the configured VP3 database.
if(PHP_SAPI!=='cli')exit(1);
$port=(int)getenv('VP3_TEST_MARIADB_PORT');
if($port<1||$port>65535){echo "SKIP set VP3_TEST_MARIADB_PORT to a disposable local MariaDB server\n";exit;}
require dirname(__DIR__).'/includes/request-performance.php';
require dirname(__DIR__).'/includes/phone-test-mode-v1.php';
$dsn='mysql:host=127.0.0.1;port='.$port;
$connect=static fn(string $suffix='')=>new PDO($dsn.$suffix,'root',getenv('VP3_TEST_MARIADB_PASSWORD')?:'',
    [PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
$admin=$connect();
$name='vp3_lock_fixture_'.bin2hex(random_bytes(8));
$admin->exec("CREATE DATABASE $name");
try{
    $a=$connect(';dbname='.$name);$b=$connect(';dbname='.$name);
    $a->exec('CREATE TABLE users(id INT UNSIGNED PRIMARY KEY) ENGINE=InnoDB');
    $a->exec('INSERT INTO users VALUES(1),(2)');
    vp3_phone_test_install_v1($a);
    $timeout=static fn()=>(int)$b->query('SELECT @@SESSION.innodb_lock_wait_timeout')->fetchColumn();
    $prior=$timeout();
    $input=['tab_id'=>str_repeat('c',32),'sequence'=>1,'closed'=>false];
    $tab=static fn(int $owner)=>request_performance_poll_transaction_v1($b,static fn()=>vp3_phone_test_tab_v1($b,$owner,$input,time()));
    $a->beginTransaction();
    $a->query('SELECT id FROM users WHERE id=1 FOR UPDATE')->fetchColumn();
    $start=microtime(true);
    try{$tab(1);throw new RuntimeException('Expected contention');}
    catch(PDOException $error){if((int)($error->errorInfo[1]??0)!==1205||!request_performance_poll_busy_v1($error))throw $error;}
    $elapsed=microtime(true)-$start;
    if($elapsed>3||$b->inTransaction()||$timeout()!==$prior)throw new RuntimeException('Poll failed to yield or clean up');
    $tab(2);
    if((int)$b->query('SELECT COUNT(*) FROM vp3_phone_test_tabs_v1')->fetchColumn()!==1)throw new RuntimeException('Unrelated account blocked');
    $a->rollBack();
    $tab(1);$tab(1);
    if((int)$b->query('SELECT COUNT(*) FROM vp3_phone_test_tabs_v1')->fetchColumn()!==2||$timeout()!==$prior)throw new RuntimeException('Lost or duplicated tab heartbeat');
    $a->beginTransaction();
    $a->query('SELECT id FROM users WHERE id=1 FOR UPDATE')->fetchColumn();
    $input['sequence']=2;
    request_performance_poll_transaction_v1($b,static fn()=>vp3_phone_test_tab_v1($b,1,$input,time()));
    $a->rollBack();
    if((int)$b->query('SELECT sequence_no FROM vp3_phone_test_tabs_v1 WHERE owner_user_id=1')->fetchColumn()!==2)
        throw new RuntimeException('Existing open tab did not renew while owner busy');
    printf("PASS row lock yielded in %.3fs, rolled back, retained unrelated user, restored timeout and recovered once\n",$elapsed);
}finally{
    if(isset($a)&&$a->inTransaction())$a->rollBack();
    if(isset($b)&&$b->inTransaction())$b->rollBack();
    $admin->exec("DROP DATABASE $name");
}
