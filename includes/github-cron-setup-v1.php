<?php
declare(strict_types=1);

/** Build instructions only. Opening Admin must never start or install a worker. */
function vp3_github_cron_command_v1(string $phpBinary,string $appRoot):string
{
    foreach([$phpBinary,$appRoot] as $path){
        if(!str_starts_with($path,'/')||preg_match('/[\x00-\x1f\x7f%\\\\]/',$path)){
            throw new InvalidArgumentException('A supported absolute server path is required for cron setup.');
        }
    }
    $quote=static fn(string $value):string=>preg_match('~\A[A-Za-z0-9_/.:-]+\z~D',$value)?$value:"'".str_replace("'","'\\''",$value)."'";
    return $quote($phpBinary).' '.$quote(rtrim($appRoot,'/').'/github-watch-worker.php').' --once';
}

/** Prefer version-specific CLI executables, never the web server's php-fpm/CGI binary. */
function vp3_github_cron_php_v1(string $phpVersion,string $phpBindir,?callable $available=null):array
{
    if(!preg_match('/\A(\d+)\.(\d+)\./',$phpVersion,$version))throw new InvalidArgumentException('PHP version is unavailable.');
    $short=$version[1].$version[2];$dotted=$version[1].'.'.$version[2];
    $cpanel='/opt/cpanel/ea-php'.$short.'/root/usr/bin/php';
    $candidates=[$cpanel,'/opt/alt/php'.$short.'/usr/bin/php','/opt/cloudlinux/alt-php'.$short.'/root/usr/bin/php',
        '/usr/bin/php'.$dotted,'/usr/local/bin/php'.$dotted,rtrim($phpBindir,'/').'/php'];
    $available??=static fn(string $path):bool=>@is_file($path)&&@is_executable($path);
    foreach(array_unique($candidates) as $path){
        if(str_starts_with($path,'/')&&$available($path))return ['path'=>$path,'detected'=>true];
    }
    // Shared hosts can hide system binaries from the web PHP filesystem view.
    // Keep the standard cPanel command usable, but do not claim it was verified.
    return ['path'=>$cpanel,'detected'=>false];
}

function vp3_github_cron_setup_v1(string $appRoot):array
{
    $root=realpath($appRoot)?:$appRoot;
    $php=vp3_github_cron_php_v1(PHP_VERSION,PHP_BINDIR);
    return ['command'=>vp3_github_cron_command_v1($php['path'],$root),'php_version'=>PHP_VERSION,
        'php_binary'=>$php['path'],'binary_detected'=>$php['detected'],'app_root'=>$root,
        'worker_present'=>is_file($root.'/github-watch-worker.php')];
}
