<?php
declare(strict_types=1);

// Dedicated one-pass entry for schedulers that omit command-line arguments.
// Delegate the lock, permissions, checkpoints and queue to the existing runner.
if(PHP_SAPI!=='cli'){
    http_response_code(404);
    exit;
}
if(isset($argv)&&count($argv)>1){
    fwrite(STDERR,"This is a single minute pass. Supply no arguments.\n");
    exit(2);
}
define('VP3_FIXED_MINUTE_ENTRY_V1',true);
$argv=[__FILE__,'--executor=minute'];
$argc=count($argv);
require __DIR__.'/agent-worker-v1910.php';
