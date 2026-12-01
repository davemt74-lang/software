<?php
declare(strict_types=1);
$dsn=(string)getenv('VP3_TEST_MYSQL_DSN');
if(!str_starts_with($dsn,'mysql:'))throw new RuntimeException('An isolated native MySQL test server is required.');
$dsn=preg_replace('/;dbname=[^;]*/','',$dsn);
$user=(string)(getenv('VP3_TEST_MYSQL_USER')?:'root');$password=(string)getenv('VP3_TEST_MYSQL_PASS');
$server=new PDO($dsn,$user,$password,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
$database='vp3_phone_test_image_'.bin2hex(random_bytes(6));$server->exec('CREATE DATABASE '.$database.' CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');
register_shutdown_function(static function()use($server,$database):void{$server->exec('DROP DATABASE '.$database);});
putenv('VP3_IMAGE_TEST_DSN='.$dsn.';dbname='.$database);putenv('VP3_IMAGE_TEST_USER='.$user);putenv('VP3_IMAGE_TEST_PASSWORD='.$password);
require __DIR__.'/phone-test-mode-image-v1.php';
