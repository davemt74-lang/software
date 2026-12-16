<?php
declare(strict_types=1);

require_once __DIR__.'/github-cron-setup-v1.php';
require_once __DIR__.'/participant-updates-v1.php';
require_once __DIR__.'/phone-tracking-v1.php';

/** A command for the current installation. A detected binary still needs a real CLI preflight. */
function vp3_phone_push_cron_v1():array
{
    $php=vp3_github_cron_php_v1(PHP_VERSION_ID>=80200?PHP_VERSION:'8.2.0',PHP_VERSION_ID>=80200?PHP_BINDIR:'/opt/cpanel/ea-php82/root/usr/bin');
    if(!$php['detected']){
        foreach(['8.5','8.4','8.3','8.2'] as $version){
            $candidate=vp3_github_cron_php_v1($version.'.0','/opt/cpanel/ea-php'.str_replace('.','',$version).'/root/usr/bin');
            if($candidate['detected']){$php=$candidate;break;}
        }
    }
    $worker=STONEFELLOW_ROOT.'/phone-push-worker-v1.php';
    $quote=static fn(string $p):string=>"'".str_replace("'","'\\''",$p)."'";
    return $php+['worker'=>$worker,'command'=>$quote($php['path']).' '.$quote($worker),
        'can_run'=>$php['detected']&&is_file($worker)&&function_exists('proc_open')&&function_exists('proc_close')];
}

/** Explicit admin recovery also checks the real worker heartbeat before reporting success. */
function vp3_phone_push_recover_v1(PDO $pdo,array $admin):void
{
    if(!user_has_role('admin',$admin)||!has_permission('users.manage',$admin)||vp3_participant_scope_v1()!==null)
        throw new RuntimeException('Only an administrator can run the notification worker.',403);
    $cron=vp3_phone_push_cron_v1();
    $before=vp3_phone_push_delivery_status_v1($pdo,time());
    if(!$cron['can_run']||$before['state']!=='worker_unavailable')
        throw new RuntimeException('Refresh Phone settings and check the notification cron command.',409);
    vp3_phone_push_run_recovery_v1();
    $after=vp3_phone_push_delivery_status_v1($pdo,time());
    if(!$after['ready']||$after['worker']['last_observed_epoch']<=$before['worker']['last_observed_epoch'])
        throw new RuntimeException('No healthy worker run confirmed. Check the CLI version, extensions and cron command.');
}

/** Never accept a command, path, user id or provider parameters from the client. */
function vp3_phone_push_run_recovery_v1():void
{
    $cron=vp3_phone_push_cron_v1();
    if(!$cron['can_run'])throw new RuntimeException('A PHP CLI worker is required.');
    $process=@proc_open([$cron['path'],$cron['worker'],'--recover'],[['file','/dev/null','r'],['file','/dev/null','a'],['file','/dev/null','a']],$pipes,STONEFELLOW_ROOT);
    if(!is_resource($process))throw new RuntimeException('This host could not start PHP CLI. Use the cron command in Phone settings.');
    proc_close($process);
}

function vp3_phone_push_wake_due_v1(array $device,int $now):bool
{
    $push=$device['push']??[];$delivery=$push['delivery']??[];$worker=$delivery['worker']??[];
    if(($device['status']??'')!=='approved'||($push['state']??'')!=='registered'
        ||empty($push['default_enabled'])||empty($delivery['enabled']))return false;
    return ($delivery['state']??'')==='worker_unavailable'
        ||(($delivery['state']??'')==='ready'&&($worker['code']??'')==='temporary_run'
            &&(int)($worker['last_observed_epoch']??0)<=$now-60);
}

/** Only on hosts that can release the request first. This can cover an open
 * Phone app, never promise a recurring schedule or install a cron implicitly. */
function vp3_phone_push_after_status_v1(array $device,int $now):void
{
    if(!vp3_phone_push_wake_due_v1($device,$now))return;
    if(function_exists('fastcgi_finish_request'))$finish='fastcgi_finish_request';
    elseif(function_exists('litespeed_finish_request'))$finish='litespeed_finish_request';
    else return;
    if(!vp3_phone_push_cron_v1()['can_run']||$finish()===false)return;
    $dir=STONEFELLOW_ROOT.'/private/phone-push-v1';
    if(!is_dir($dir)&&!@mkdir($dir,0700,true)&&!is_dir($dir))return;
    $gate=@fopen($dir.'/recovery.lock','c+');
    if(!$gate)return;
    try{
        if(!flock($gate,LOCK_EX|LOCK_NB))return;
        if((int)fgets($gate)>$now-60)return;
        rewind($gate);
        if(!ftruncate($gate,0)||!fwrite($gate,(string)$now)||!fflush($gate))return;
        // One attempt per installation per minute, even if CLI startup fails.
        // The CLI rechecks delivery, freshness, queue leases and source access.
        vp3_phone_push_run_recovery_v1();
    }finally{fclose($gate);}
}
