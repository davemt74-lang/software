<?php
declare(strict_types=1);

// Real policy, account, scope, workflow and receipt paths. No provider network.
if(PHP_SAPI!=='cli')exit(1);
$root=sys_get_temp_dir().'/vp3-wake-'.bin2hex(random_bytes(8));
define('STONEFELLOW_ROOT',$root);
require __DIR__.'/fixtures/initiative-scope-v1.php';
require_once dirname(__DIR__).'/includes/agent-runtime-v125.php';
require_once dirname(__DIR__).'/includes/agent-cognitive-loop-v310.php';
require_once dirname(__DIR__).'/includes/request-performance.php';
require_once dirname(__DIR__).'/includes/agent-initiative-wake-v1.php';
register_shutdown_function(static function()use($root):void{
    if(!is_dir($root))return;
    foreach(new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root,FilesystemIterator::SKIP_DOTS),RecursiveIteratorIterator::CHILD_FIRST) as $file){
        if($file->isDir()&&!$file->isLink())rmdir($file->getPathname());else unlink($file->getPathname());
    }
    rmdir($root);
});

scope_check(scope_control($one,17,170,'on','')['ok'],'enable private Chat');
$revision=vp3_initiative_policy_v1($one,17)['revision'];
$path=vp3_initiative_wake_path_v1(1,17,170);
$key=basename($path);
$submit=static fn(bool $private)=>vp3_initiative_wake_request_v1($pdo,$one,17,170,$revision,$private);
$state=static fn()=>vp3_initiative_wake_status_v1(1,17,170,$revision)['state'];
scope_check($state()==='idle'&&!is_dir($root),'reading status cannot create work');
scope_check($submit(true)['dispatch']==='scheduled_worker'&&$state()==='queued','no launcher leaves a scheduled wake');
$hint=vp3_initiative_wake_read_v1($path.'.pending');
scope_check(($submit(false)['reason']??null)==='queued'&&$hint['private']===true&&vp3_initiative_wake_read_v1($path.'.pending')===$hint,
    'duplicate active tabs cannot change private work to public delivery');
scope_check((fileperms($path.'.pending')&0777)===0600
    &&!array_diff(array_keys($hint),['owner','agent','cid','revision','private','queued','attempt']),'private file with only routing and timing metadata');
scope_check(vp3_initiative_wake_consume_v1($pdo,'../bad')==='invalid','malformed selector refused');
$guard=request_performance_tick_guard_v1(1,17,170,false);
scope_check($submit(true)['reason']==='already_running'&&vp3_initiative_wake_consume_v1($pdo,$key)==='busy','concurrent pass returns immediately');
fclose($guard);
$stale=$hint;$stale['queued']=time()-400;
vp3_initiative_wake_write_v1($path.'.pending',$stale);
scope_check(vp3_initiative_wake_consume_v1($pdo,$key)==='expired'&&$state()==='idle','expired wake never advances a job');

$submit(true);
$GLOBALS['imageDenied']=true;
vp3_initiative_wake_drain_v1($pdo);
unset($GLOBALS['imageDenied']);
scope_check($state()==='revoked'&&empty($GLOBALS['scopeInference']),'permissions rechecked at execution');
unlink($path.'.status');
$scopeModel=static fn(string $prompt,string $protocol):string=>'{"jobs":[]}';
vp3_initiative_schedule_v1($pdo,$one,17);
$submit(true);
vp3_initiative_wake_drain_v1($pdo);
scope_check($state()==='completed'&&count($GLOBALS['scopeInference'])===1,'one scheduled pass runs OB1 after a missed launch');
$assessment=vp3_initiative_runtime_assessments_v1($pdo,1,17,vp3_initiative_policy_v1($one,17),time());
scope_check(($assessment['latest_assessment_run']['status']??'')==='completed'
    &&$assessment['latest_assessment_run']['run_id']===($assessment['last_assessment']['run_id']??null),
    'verified assessment matches the latest run and its durable receipt');
scope_check(!file_exists($path.'.pending')&&vp3_initiative_wake_consume_v1($pdo,$key)==='absent'
    &&$submit(true)['reason']==='already_running'&&count($GLOBALS['scopeInference'])===1,'one claim and no duplicate provider request');
scope_check(vp3_minute_status_v1(time())['state']==='never_seen','Chat work cannot claim scheduled-worker recovery');
scope_check(vp3_initiative_wake_status_v1(2,17,170,$revision)['state']==='idle'
    &&vp3_initiative_wake_status_v1(1,17,170,str_repeat('b',32))['state']==='idle','no cross-owner or cross-revision status');
unlink($path.'.status');
$submit(false);
scope_command($one,17,170,'off');
vp3_initiative_wake_drain_v1($pdo);
scope_check($state()==='off'&&count($GLOBALS['scopeInference'])===1,'turning Initiative off stops an already queued pass');
echo "CHAT_BACKGROUND_WAKE_V1=PASS ($checks cases)\n";
