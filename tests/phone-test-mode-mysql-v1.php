<?php
declare(strict_types=1);
// Run the same native one-shot/lease/signature journey in a disposable MySQL database.
$dsn=getenv('VP3_TEST_MYSQL_DSN');if(!$dsn||!str_starts_with($dsn,'mysql:'))throw new RuntimeException('An isolated MySQL server is required.');
$server=new PDO(preg_replace('/;?dbname=[^;]*/i','',$dsn),getenv('VP3_TEST_MYSQL_USER')?:'root',getenv('VP3_TEST_MYSQL_PASS')?:'',[
    PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_EMULATE_PREPARES=>false]);
$database='vp3_phone_test_'.bin2hex(random_bytes(6));$server->exec('CREATE DATABASE '.$database.' CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');
register_shutdown_function(static function()use($server,$database):void{$server->exec('DROP DATABASE '.$database);});
putenv('VP3_PHONE_MYSQL_DSN='.$dsn.';dbname='.$database);putenv('VP3_PHONE_MYSQL_USER='.(getenv('VP3_TEST_MYSQL_USER')?:'root'));putenv('VP3_PHONE_MYSQL_PASSWORD='.(getenv('VP3_TEST_MYSQL_PASS')?:''));
$argv=[__FILE__,'test-mode'];require __DIR__.'/phone-browser-workspace-v1.php';
