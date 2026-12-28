<?php
declare(strict_types=1);

// One local clock per installation. No application bootstrap, session, persistent
// PDO handle or provider call in the clock. Each due pass starts fresh PHP code.
if(PHP_SAPI!=='cli'){http_response_code(404);exit;}
if(($argv??[])&&array_slice($argv,1)===['--pass']){
    define('VP3_TIMER_PASS_V1',true);
    $argv=[__DIR__.'/agent-scheduled-worker-v1.php'];
    require __DIR__.'/agent-scheduled-worker-v1.php';
    exit;
}
require_once __DIR__.'/includes/agent-worker-timer-v1.php';

function vp3_timer_run_v1(string $by):int
{
    $dir=__DIR__.'/private/runtime-v125/workers';
    $path=$dir.'/cloud-timer-v1.lock';
    $pulse=$dir.'/cloud-timer-v1.json';
    $pref=vp3_worker_interval_read_v1($dir);
    if(!$pref||!($pref['timer']??true))return 0;
    if(!function_exists('proc_open')||!function_exists('proc_close')||!function_exists('proc_get_status')
        ||is_link($path)||is_link($pulse)||!($lock=@fopen($path,'c+e')))return 2;
    // Close-on-exec prevents a long provider request inheriting the timer lease.
    if(!flock($lock,LOCK_EX|LOCK_NB)){fclose($lock);return 0;}
    @chmod($path,0600);
    if(function_exists('posix_setsid'))@posix_setsid();
    $quit=false;
    if(function_exists('pcntl_async_signals')&&function_exists('pcntl_signal')){
        pcntl_async_signals(true);
        $stop=static function()use(&$quit):void{$quit=true;};
        pcntl_signal(SIGTERM,$stop);
        pcntl_signal(SIGINT,$stop);
    }
    $io=[['file','/dev/null','r'],['file','/dev/null','a'],['file','/dev/null','a']];
    $lastBeat=0;$attempt=0;$children=[];$state='running';
    // This child has no access to the main worker's slots or interval claim.
    // A slow planner must not suppress local observations, or vice versa.
    $loopWorker=__DIR__.'/agent-loop-worker-v1.php';
    $loopChild=null;$loopNext=0;$loopStarted=0;
    $since=time();
    $version=hash_file('sha256',__FILE__);
    try{
        while(!$quit){
            clearstatcache();
            $now=time();
            foreach($children as $i=>$child){
                $result=proc_get_status($child);
                if(!$result['running']){
                    if($result['exitcode']!==0){$state='failed';$lastBeat=0;}
                    proc_close($child);
                    unset($children[$i]);
                }
            }
            $row=vp3_worker_interval_read_v1($dir);
            if(!$row||!($row['timer']??true))break;
            // Bound retries even when a child fails before writing its claim.
            $next=max($attempt+60,$row['started']+$row['seconds']);
            if($now>=$next&&vp3_worker_due_v1($row,$now)){
                // An earlier worker can still be sending alerts. Bound the tail
                // and let the existing short lock and durable job claims arbitrate.
                if(count($children)>=2){
                    if($state!=='limited')$lastBeat=0;
                    $state='limited';
                }
                else{
                    $attempt=$now;
                    $child=@proc_open([PHP_BINARY,'-d','register_argc_argv=1',__FILE__,'--pass'],$io,$pipes,__DIR__);
                    if(is_resource($child)){$children[]=$child;$state='running';}
                    else $state='failed';
                    $lastBeat=0;
                }
            }
            if(is_resource($loopChild)){
                $result=proc_get_status($loopChild);
                if(!$result['running']){
                    if($result['exitcode']!==0)error_log('Agent loop child exited before completion.');
                    proc_close($loopChild);
                    $loopChild=null;
                }elseif(function_exists('proc_terminate')&&hrtime(true)-$loopStarted>=8000000000){
                    // Only the local loop has a watchdog. Provider calls run separately.
                    @proc_terminate($loopChild,hrtime(true)-$loopStarted>=12000000000?9:15);
                }
            }
            if(!$loopChild&&($now>=$loopNext||$loopNext>$now+10)){
                $loopNext=$now+10;
                if(is_file($loopWorker)&&!is_link($loopWorker)){
                    $loopStarted=hrtime(true);
                    try{
                        $loopChild=@proc_open([PHP_BINARY,'-d','register_argc_argv=1',$loopWorker,'--timer'],$io,$pipes,__DIR__);
                    }catch(Throwable){$loopChild=null;}
                    if(!is_resource($loopChild))error_log('Agent loop launch unavailable.');
                }
            }
            if($now-$lastBeat>=10||$lastBeat>$now){
                $tmp=$pulse.'.'.bin2hex(random_bytes(6)).'.tmp';
                $data=json_encode(['at'=>$now,'since'=>$since,'by'=>$by,'state'=>$state],JSON_THROW_ON_ERROR);
                if(@file_put_contents($tmp,$data)!==strlen($data)||!@chmod($tmp,0600)||!@rename($tmp,$pulse)){
                    @unlink($tmp);return 3;
                }
                $lastBeat=$now;
                if(@hash_file('sha256',__FILE__)!==$version)break;
            }
            // Wake at the requested second, with short sleeps for configuration edits.
            $delay=$next>$now?$next-microtime(true):2;
            if($loopNext>$now)$delay=min($delay,$loopNext-microtime(true));
            usleep(max(10000,min(2000000,(int)($delay*1000000))));
        }
    }finally{
        fclose($lock);
    }
    // Already admitted work retains its own leases and can finish safely.
    return 0;
}
$options=isset($argv)?array_slice($argv,1):[];
$by=match($options){
    []=>'service',['--from=admin']=>'admin',['--from=chat']=>'chat',['--from=cron']=>'cron',default=>null,
};
if($by===null)exit(2);
exit(vp3_timer_run_v1($by));
