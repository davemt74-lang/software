<?php
declare(strict_types=1);
require_once __DIR__.'/agent-worker-interval-v1.php';

/** Read-only. A launch request or a stale file is never proof of a running clock. */
function vp3_timer_status_v1(string $dir,int $now):array
{
    $status=['state'=>'stopped'];
    $pulse=$dir.'/cloud-timer-v1.json';
    $lock=$dir.'/cloud-timer-v1.lock';
    $request=$dir.'/cloud-timer-start-v1.lock';
    if(is_link($dir)||is_link($pulse)||is_link($lock)||is_link($request))return ['state'=>'unavailable'];
    if(is_file($request)){
        $time=(int)@file_get_contents($request,false,null,0,20);
        if($time>0&&$time<=$now){
            $status['request_age']=$now-$time;
            if($now-$time<8)$status['state']='starting';
        }
    }
    if(!is_file($pulse)||!is_file($lock))return $status;
    $report=json_decode((string)@file_get_contents($pulse,false,null,0,512),true);
    if(!is_int($report['at']??null)||$report['at']<1||$report['at']>$now+2
        ||!in_array($report['by']??null,['admin','chat','cron','service'],true))return $status;
    $status['age']=max(0,$now-$report['at']);
    $status['by']=$report['by'];
    if(is_int($report['since']??null)&&$report['since']>0&&$report['since']<=$now)
        $status['uptime']=$now-$report['since'];
    $file=@fopen($lock,'r');
    if(!$file)return ['state'=>'unavailable'];
    try{
        if(flock($file,LOCK_SH|LOCK_NB,$blocked))return $status;
        if(!$blocked)return ['state'=>'unavailable'];
        $status['state']=$status['age']>20?'stalled':match($report['state']??null){
            'running','limited','failed'=>$report['state'],default=>'unavailable',
        };
        return $status;
    }finally{fclose($file);}
}

/** A lightweight launcher. No database, customer data, shell input or HTTP worker URL.
 * The fixed child detaches before the caller returns. The CLI owns the singleton lock. */
function vp3_timer_ensure_v1(string $root,string $origin):void
{
    if(!in_array($origin,['admin','chat','cron'],true))return;
    $dir=$root.'/private/runtime-v125/workers';
    $worker=$root.'/agent-cloud-timer-v1.php';
    $request=$dir.'/cloud-timer-start-v1.lock';
    if(!is_file($worker)||is_link($worker)||is_link($request)||is_link($dir))return;
    $pref=vp3_worker_interval_read_v1($dir);
    if(!$pref||!($pref['timer']??true))return;
    $now=time();
    $info=vp3_timer_status_v1($dir,$now);
    if(in_array($info['state'],['running','limited','stalled','starting','failed'],true))return;
    if(!($lock=@fopen($request,'c+e')))return;
    try{
        if(!flock($lock,LOCK_EX|LOCK_NB))return;
        $last=(int)fgets($lock,24);
        // A failing web host cannot turn browser heartbeats into a process storm.
        if($last<=$now&&$now-$last<($origin==='chat'?60:8))return;
        @chmod($request,0600);
        if(!rewind($lock)||!ftruncate($lock,0)||!fwrite($lock,(string)$now)||!fflush($lock))return;
        if(!function_exists('proc_open')||!function_exists('proc_close')||!is_executable('/bin/sh'))return;
        $php=PHP_BINARY;
        if(!in_array(PHP_SAPI,['cli','cli-server'],true)){
            require_once __DIR__.'/github-cron-setup-v1.php';
            $cli=vp3_github_cron_php_v1(PHP_VERSION,PHP_BINDIR);
            if(!$cli['detected'])return;
            $php=$cli['path'];
        }
        $io=[['file','/dev/null','r'],['file','/dev/null','a'],['file','/dev/null','a']];
        // Keep deployment configuration but never carry web request metadata
        // (especially cookies or authorization headers) into a long-lived CLI.
        $env=getenv(null,true);
        foreach(array_keys($env) as $key){
            if(preg_match('/^(?:HTTP_|REDIRECT_|REQUEST_|SCRIPT_|SERVER_|REMOTE_|CONTENT_|PATH_INFO|QUERY_STRING|PHP_AUTH_|AUTH_TYPE|FCGI_|GATEWAY_INTERFACE|DOCUMENT_ROOT)/i',$key))
                unset($env[$key]);
        }
        // Positional arguments only. No executable path is interpolated into shell code.
        $start=@proc_open(['/bin/sh','-c','"$1" -d register_argc_argv=1 "$2" "$3" </dev/null >/dev/null 2>&1 &',
            'vp3-clock',$php,$worker,'--from='.$origin],$io,$pipes,$root,$env);
        if(is_resource($start))proc_close($start);
    }finally{fclose($lock);}
}

/** Trusted Admin save or an already accepted private Chat heartbeat only.
 * Do not hold the PHP session, block Chat on a worker, or add a browser poll. */
function vp3_timer_request_v1(string $origin):void
{
    static $registered=false;
    if($registered||PHP_SAPI==='cli'||!defined('STONEFELLOW_ROOT'))return;
    $registered=true;
    register_shutdown_function(static function()use($origin):void{
        try{
            if(session_status()===PHP_SESSION_ACTIVE)session_write_close();
            vp3_timer_ensure_v1(STONEFELLOW_ROOT,$origin);
        }catch(Throwable){error_log('Cloud timer startup unavailable. Check Background delivery.');}
    });
}

/** Cron normally arrives exactly on the minute. Give a healthy clock a short
 * head start, then contend for the same slot if the child never claimed it. */
function vp3_timer_prefer_primary_v1(string $dir):void
{
    $now=time();
    $setting=vp3_worker_interval_read_v1($dir);
    if(!$setting||!($setting['timer']??true)||!vp3_worker_due_v1($setting,$now)
        ||vp3_timer_status_v1($dir,$now)['state']!=='running')return;
    for($i=0;$i<20;$i++){
        usleep(100000);
        $row=vp3_worker_interval_read_v1($dir);
        if(!$row||!vp3_worker_due_v1($row,time()))return;
    }
}
