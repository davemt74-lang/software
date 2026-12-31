<?php
declare(strict_types=1);
// php tests/vp3-worker-host.php /path/to/checkout
if (PHP_SAPI!=='cli') exit(1);
require_once $argv[1].'/includes/vp3-builder-core.php';
function checkStage(bool $ok): void {
    if (!$ok) throw new RuntimeException('Unexpected worker readiness at '.debug_backtrace()[0]['line']);
}
$test=vp3b_dir(sys_get_temp_dir().'/vp3-worker-'.vp3b_id());
$worker=dirname(__DIR__).'/tools/vp3m/build-edition.mjs';
$probe=fn()=>vp3b_preflight($worker,'builder',$test);
$original=getenv('PATH');
$node=trim((string)shell_exec('command -v node'));
try {
    putenv('VP3_BUILDER_NODE='.$node);
    putenv('VP3_WORKER_TIMEOUT_SECONDS=10');
    checkStage(($probe()['role']??null)==='builder');
    checkStage(vp3b_preflight($worker,'dispatch',$test)===null);
    putenv('PATH='.$test);
    checkStage($probe()===null); // No FFmpeg.
    putenv('PATH='.$original);
    putenv('VP3_WORKER_TIMEOUT_SECONDS=4');
    checkStage($probe()===null);
    putenv('VP3_WORKER_TIMEOUT_SECONDS=5');
    $stub=$test.'/stub.mjs';
    file_put_contents($stub,"console.log(JSON.stringify({protocol:1,role:'builder'}))");
    checkStage(vp3b_preflight($stub,'builder',$test)===null);
    file_put_contents($stub,"setTimeout(()=>{},60000)");
    $start=hrtime(true);
    checkStage(vp3b_preflight($stub,'builder',$test)===null);
    $seconds=(hrtime(true)-$start)/1e9;
    checkStage($seconds>=4.9 && $seconds<10);
    checkStage(($probe()['protocol']??0)===1);
    checkStage(count(scandir($test.'/jobs'))===2);
    echo 'PASS ',basename(realpath($argv[1])),' Node and FFmpeg round trip, wrong entry, missing codec, bounded timeout, clean retry',PHP_EOL;
} finally {
    putenv('PATH='.$original);
    vp3b_remove($test);
}
