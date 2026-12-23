<?php
declare(strict_types=1);

// Loaded by the worker health suite. Only the short worker is a local double.
// The clock, process launcher, settings, receipts and file locks are production code.
if(PHP_SAPI!=='cli'||!function_exists('observer_check'))exit(64);

(function(string $root):void {
    $dir=$root.'/private/runtime-v125/workers';
    $time=intdiv(time(),60)*60-7200;
    observer_check(!vp3_worker_interval_tick_v1($dir,$time,'timer')['due']&&!is_dir($dir),
        'timer does nothing before the first saved interval');
    $saved=vp3_worker_interval_save_v1($dir,'1','');
    vp3_worker_interval_update_v1($dir,static function($row){
        unset($row['timer']); // An existing Admin interval, saved before this release.
        return [$row,[]];
    });
    $edge=$root.'/off-minute';
    vp3_worker_interval_save_v1($edge,'1','');
    observer_check(vp3_worker_interval_tick_v1($edge,$time+45,'timer')['due']
        &&!vp3_worker_interval_tick_v1($edge,$time+60,'timer')['due']
        &&!vp3_worker_interval_tick_v1($edge,$time+60,'cron')['due']
        &&!vp3_worker_interval_tick_v1($edge,$time+104,'timer')['due']
        &&vp3_worker_interval_tick_v1($edge,$time+105,'timer')['due'],
        'a start at 45 seconds past the minute waits 60 seconds before the next pass');
    observer_check(vp3_worker_interval_tick_v1($edge,$time+170,'cron')['due']
        &&!vp3_worker_interval_tick_v1($edge,$time+180,'timer')['due']
        &&vp3_worker_interval_tick_v1($edge,$time+230,'timer')['due'],
        'the clock also waits a full minute after a late backup');
    $near=vp3_worker_interval_read_v1($edge);
    vp3_worker_interval_tick_v1($edge,time()-20,'timer');
    $changed=vp3_worker_interval_save_v1($edge,'5',$near['revision']);
    observer_check($changed['started']>0&&!vp3_worker_interval_tick_v1($edge,time(),'timer')['due'],
        'an interval edit twenty seconds after a pass keeps the last start');
    foreach(['1','5','15'] as $minutes){
        $backups=$root.'/boundaries-'.$minutes;
        $period=vp3_worker_interval_save_v1($backups,$minutes,'')['seconds'];
        $late=$time+57;
        $first=vp3_worker_interval_tick_v1($backups,$late,'cron',true);
        // Two CLI commands just five seconds apart can span a wall-clock minute.
        $repeat=vp3_worker_interval_tick_v1($backups,$late+$period-55,'cron',true);
        $phone=vp3_worker_interval_tick_v1($backups,$late+$period-54,'recovery');
        $resumed=vp3_worker_interval_tick_v1($backups,$late+$period,'cron',true);
        observer_check($first['due']&&$first['dispatch']&&!$repeat['due']&&!$repeat['dispatch']
            &&!$phone['due']&&$resumed['due']&&$resumed['dispatch'],
            "a wall-clock boundary cannot shorten the $minutes minute backup interval by 55 seconds");
    }
    $starts=[];
    for($slot=0;$slot<=30;$slot++){
        $now=$time+$slot*60;
        if($slot===15){
            $backup=vp3_worker_interval_tick_v1($dir,$now,'cron');
            observer_check($backup['due'],'one missed minute is covered on the next cron invocation');
            $starts[]='cron';
        }
        $clock=vp3_worker_interval_tick_v1($dir,$now,'timer',true);
        if($clock['dispatch'])throw new RuntimeException('Automatic timer authorized a call');
        if($clock['due'])$starts[]='timer';
        if($slot%15===0){
            $click=vp3_worker_interval_tick_v1($dir,$now,'cron',true);
            $duplicate=vp3_worker_interval_tick_v1($dir,$now,'cron',true);
            observer_check(!$click['due']&&$click['dispatch']&&!$duplicate['dispatch'],
                'an explicit Operator launch can dispatch once even when the short pass was taken');
        }
        if(vp3_worker_interval_tick_v1($dir,$now,'recovery')['due'])throw new RuntimeException('Duplicate backup');
    }
    $status=vp3_minute_status_v1($now,$dir);
    observer_check(array_count_values($starts)===['timer'=>30,'cron'=>1]&&$status['host_interval']===900
        &&$status['state']==='never_seen'&&!$status['timer_verified'],
        'a saved one-minute interval accepts 31 unique slots across two 15-minute cron gaps without inventing receipts');
    $now+=540;
    observer_check(vp3_worker_interval_tick_v1($dir,$now,'timer')['due']
        &&!vp3_worker_interval_tick_v1($dir,$now+1,'cron')['due'],'a restart skips the backlog and cannot duplicate a slot');
    foreach(['5','15'] as $minutes){
        $saved=vp3_worker_interval_save_v1($dir,$minutes,$saved['revision']);
        $now+=900;
        observer_check(vp3_worker_interval_tick_v1($dir,$now,'timer')['due']
            &&!vp3_worker_interval_tick_v1($dir,$now+$saved['seconds']-1,'timer')['due']
            &&vp3_worker_interval_tick_v1($dir,$now+$saved['seconds'],'timer')['due'],
            "the clock respects the $minutes minute interval");
    }

    // A partial upload must still admit cron without loading missing timer code.
    $partial=$root.'/partial';
    mkdir($partial.'/includes',0700,true);
    foreach(['agent-worker-v1910.php','agent-scheduled-worker-v1.php',
        'includes/agent-worker-interval-v1.php','includes/agent-worker-health-v1.php'] as $file){
        copy(dirname(__DIR__,2).'/'.$file,$partial.'/'.$file);
    }
    $files=$partial.'/private/runtime-v125/workers';
    vp3_worker_interval_save_v1($files,'1','');
    file_put_contents($partial.'/includes/bootstrap.php', <<<'BOOT'
<?php
$status=vp3_minute_status_v1(time(),dirname(__DIR__).'/private/runtime-v125/workers');
exit($status['timer']['state']==='unavailable'&&!$status['timer_verified']?0:1);
BOOT
    );
    $p=proc_open([PHP_BINARY,$partial.'/agent-scheduled-worker-v1.php'],
        [['file','/dev/null','r'],['file',$partial.'/output','w'],['file',$partial.'/errors','w']],$pipes,$partial);
    observer_check(is_resource($p)&&proc_close($p)===0&&file_get_contents($partial.'/errors')===''
        &&file_get_contents($partial.'/output')===''&&vp3_worker_interval_read_v1($files)['via']==='cron',
        'cron can claim its interval and reach bootstrap if the optional timer is missing');

    // Run a real clock and fresh CLI child without booting a database or touching the network.
    $saved=vp3_worker_interval_save_v1($dir,'5',$saved['revision']);
    $script=$root.'/agent-cloud-timer-v1.php';
    copy(dirname(__DIR__,2).'/agent-cloud-timer-v1.php',$script);
    symlink(dirname(__DIR__,2).'/includes',$root.'/includes');
    file_put_contents($root.'/agent-scheduled-worker-v1.php', <<<'WORKER'
<?php
require_once __DIR__.'/includes/agent-worker-health-v1.php';
$dir=__DIR__.'/private/runtime-v125/workers';
if(!defined('VP3_TIMER_PASS_V1')||count($argv)!==1)exit(2);
$claim=vp3_worker_interval_tick_v1($dir,time(),'timer');
if(!$claim['due'])exit;
define('VP3_SCHEDULE_REVISION_V1',$claim['revision']);
vp3_minute_observe_v1('completed',microtime(true),$dir,false,$claim['seconds']);
file_put_contents(__DIR__.'/passes',"pass\n",FILE_APPEND|LOCK_EX);
WORKER
    );
    $launch=static function()use($script,$root){
        $p=proc_open([PHP_BINARY,'-d','register_argc_argv=1',$script],
            [['file','/dev/null','r'],['file','/dev/null','a'],['file','/dev/null','a']],$pipes,$root);
        if(!is_resource($p))throw new RuntimeException('Clock unavailable');
        return $p;
    };
    $wait=static function(callable $complete):bool{
        $until=microtime(true)+7;
        do{
            clearstatcache();
            if($complete())return true;
            usleep(50000);
        }while(microtime(true)<$until);
        return false;
    };
    $child=$second=null;
    try{
        $child=$launch();
        observer_check($wait(static fn()=>is_file($root.'/passes')&&vp3_timer_status_v1($dir,time())['state']==='running'),
            'the production clock starts a fresh CLI pass without Chat or cron');
        $second=$launch();
        observer_check($wait(static fn()=>!proc_get_status($second)['running'])&&proc_get_status($child)['running']
            &&file_get_contents($root.'/passes')==="pass\n",'a second clock exits without duplicating the pass');
        $status=vp3_minute_status_v1(time(),$dir);
        observer_check($status['pass_source']==='timer'&&$status['setting_applied']&&!$status['timer_verified'],
            'one completed short pass is insufficient to verify timing');
        observer_check(vp3_timer_status_v1($dir,time()+30)['state']==='stalled','an old signal cannot prove a healthy timer');
        proc_terminate($child);
        observer_check($wait(static fn()=>!proc_get_status($child)['running'])
            &&vp3_timer_status_v1($dir,time())['state']==='stopped','a dead clock loses its lease even with a fresh signal');
        proc_close($child);
        $child=$launch();
        observer_check($wait(static fn()=>vp3_timer_status_v1($dir,time())['state']==='running'),
            'a replacement timer takes the released lock');
        vp3_worker_interval_save_v1($dir,'5',$saved['revision'],false);
        observer_check($wait(static fn()=>!proc_get_status($child)['running'])
            &&vp3_minute_status_v1(time(),$dir)['timer']['state']==='disabled'
            &&!vp3_worker_interval_tick_v1($dir,time()+900,'timer')['due']
            &&vp3_worker_interval_tick_v1($dir,time()+900,'cron')['due'],
            'disabling the timer stops the live process and preserves cron');
    }finally{
        foreach([$child,$second] as $p)if(is_resource($p)){
            if(proc_get_status($p)['running'])proc_terminate($p);
            proc_close($p);
        }
    }
})($healthRoot.'/timer');
