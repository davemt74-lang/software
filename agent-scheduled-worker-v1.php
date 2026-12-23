<?php
declare(strict_types=1);

// Without an Admin setting, the CLI interval only labels the health receipt.
// The Cloud timer and the existing host job share this single-pass entry.
// Delegate the lock, permissions, checkpoints and queue to the existing runner.
if(PHP_SAPI!=='cli'){
    http_response_code(404);
    exit;
}
$options=isset($argv)&&is_array($argv)?array_slice($argv,1):[];
$expected=match($options){
    [],['--interval=5']=>300,
    ['--interval=15']=>900,
    default=>null,
};
if($expected===null){
    fwrite(STDERR,"Use the default five-minute interval or --interval=15. No other options are accepted.\n");
    exit(2);
}
define('VP3_SCHEDULE_DEFAULT_V1',$expected);
$argv=[__FILE__,'--executor=minute'];
$argc=count($argv);
require __DIR__.'/agent-worker-v1910.php';
