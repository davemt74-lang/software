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

/** Only an explicit admin POST can start the fixed, lock-protected CLI. No web heartbeat. */
function vp3_phone_push_recover_v1(PDO $pdo,array $admin):void
{
    if(!user_has_role('admin',$admin)||!has_permission('users.manage',$admin)||vp3_participant_scope_v1()!==null)
        throw new RuntimeException('Only an administrator can run the notification worker.',403);
    $cron=vp3_phone_push_cron_v1();
    $before=vp3_phone_push_delivery_status_v1($pdo,time());
    if(!$cron['can_run']||$before['state']!=='worker_unavailable')
        throw new RuntimeException('Refresh Phone settings and check the notification cron command.',409);
    $process=@proc_open([$cron['path'],$cron['worker'],'--recover'],[['file','/dev/null','r'],['file','/dev/null','a'],['file','/dev/null','a']],$pipes,STONEFELLOW_ROOT);
    if(!is_resource($process))throw new RuntimeException('This host could not start PHP CLI. Use the cron command in Phone settings.');
    proc_close($process);
    $after=vp3_phone_push_delivery_status_v1($pdo,time());
    if(!$after['ready']||$after['worker']['last_observed_epoch']<=$before['worker']['last_observed_epoch'])
        throw new RuntimeException('No healthy worker run confirmed. Check the CLI version, extensions and cron command.');
}
