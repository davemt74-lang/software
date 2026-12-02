<?php
declare(strict_types=1);
require_once dirname(__DIR__).'/includes/github-cron-setup-v1.php';
$checks=0;
function cron_check(bool $value,string $label):void{global $checks;if(!$value)throw new RuntimeException($label);$checks++;}
$binary='/opt/cpanel/ea-php82/root/usr/bin/php';
$runtime=vp3_github_cron_php_v1('8.2.36','/usr/sbin',static fn($path)=>$path===$binary);
cron_check($runtime===['path'=>$binary,'detected'=>true],'cPanel PHP 8.2.36 selects the versioned CLI executable');
cron_check(vp3_github_cron_command_v1($runtime['path'],'/home1/account/public_html/')===$binary.' /home1/account/public_html/github-watch-worker.php --once','Directly pasteable command preserves the actual home and installation path');
$runtime=vp3_github_cron_php_v1('8.4.27','/usr/sbin',static fn($path)=>$path==='/usr/bin/php8.4');
cron_check($runtime['path']==='/usr/bin/php8.4','Changed PHP version selects the matching CLI');
$runtime=vp3_github_cron_php_v1('8.2.36','/opt/php/bin',static fn($path)=>$path==='/opt/php/bin/php');
cron_check($runtime['path']==='/opt/php/bin/php','Compiled PHP binary directory supports other hosts');
$runtime=vp3_github_cron_php_v1('8.2.36','/usr/sbin',static fn()=>false);
cron_check($runtime===['path'=>$binary,'detected'=>false],'Restricted filesystem reports an inferred path without claiming it was detected');
foreach([['php','/var/www'],[$binary,'relative/path'],[$binary,"/var/www\nwhoami"],[$binary,'/var/www/percent%path'],['/usr/bin/php' . "\0",'/var/www']] as [$php,$root]){
    try{vp3_github_cron_command_v1($php,$root);throw new RuntimeException('Unsupported path was accepted');}
    catch(InvalidArgumentException){$checks++;}
}
$temporary=sys_get_temp_dir().'/vp3-cron-'.bin2hex(random_bytes(6));mkdir($temporary);
$fake=$temporary.'/CLI with space';$pipes=[];
try{
    file_put_contents($fake,"#!/bin/sh\nprintf '%s\\n' \"\$@\"\n");chmod($fake,0700);
    $root=$temporary.'/Owner\'s $(touch INJECTED) ; test';
    $process=proc_open(['/bin/sh','-c',vp3_github_cron_command_v1($fake,$root)],[1=>['pipe','w'],2=>['pipe','w']],$pipes,$temporary);
    if(!is_resource($process))throw new RuntimeException('Shell verification could not start');
    $output=stream_get_contents($pipes[1]);$error=stream_get_contents($pipes[2]);foreach($pipes as $pipe)fclose($pipe);
    cron_check(proc_close($process)===0&&$error==='','Command executes with an absolute CLI path containing spaces');
    cron_check($output===$root."/github-watch-worker.php\n--once\n"&&!file_exists($temporary.'/INJECTED'),'Shell treats installation quotes and metacharacters as one literal argument');
    $setup=vp3_github_cron_setup_v1(dirname(__DIR__));
    cron_check($setup['worker_present']&&$setup['app_root']===realpath(dirname(__DIR__))&&$setup['php_version']===PHP_VERSION,'Setup uses this installation and running PHP version');
}finally{@unlink($fake);@rmdir($temporary);}
echo 'GITHUB_CRON_SETUP_V1=PASS ('.$checks." cases)\n";
