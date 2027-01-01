<?php
declare(strict_types=1);

// Device requests authenticate an approved holder or a HomeServer session,
// never an ambient web login. Do not open the account session, run workers,
// or serialize diagnostic heartbeats behind Chat and other phone activity.
define('STONEFELLOW_ROOT',dirname(__DIR__));
$configFile=STONEFELLOW_ROOT.'/config.php';
$config=is_file($configFile) ? require $configFile : ['db'=>['dsn'=>''],'site'=>[]];
require_once __DIR__.'/functions.php';
require_once __DIR__.'/db.php';
require_once __DIR__.'/permissions.php';
require_once __DIR__.'/auth.php';
require_once __DIR__.'/subscriptions.php';
require_once __DIR__.'/homeserver-https-relay-v1300.php';
require_once __DIR__.'/phone-diagnostics-r7.php';
