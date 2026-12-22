<?php
declare(strict_types=1);

// Shared-host schedule: one bounded pass every 15 minutes, no CLI options.
// Delegate the lock, permissions, checkpoints and queue to the existing runner.
if(PHP_SAPI!=='cli'){
    http_response_code(404);
    exit;
}
if(isset($argv)&&count($argv)>1){
    fwrite(STDERR,"This is a single scheduled pass. Supply no arguments.\n");
    exit(2);
}
define('VP3_QUARTER_HOUR_WORKER_V1',true);
$argv=[__FILE__,'--executor=minute'];
$argc=count($argv);
require __DIR__.'/agent-worker-v1910.php';
