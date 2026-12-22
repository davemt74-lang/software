<?php
declare(strict_types=1);

/**
 * The short CLI worker checks this private, installation-wide setting before
 * loading the application. A host invocation is never a completed worker pass.
 * A missing setting leaves existing CLI schedules alone.
 */
function vp3_worker_interval_read_v1(string $directory): ?array
{
    $path=$directory.'/worker-interval-v1.json';
    if(is_link($directory)||is_link($path))return null;
    if(!file_exists($path))return is_dir($directory)&&!is_readable($directory)?null:[];
    if(!is_file($path))return null;
    $raw=@file_get_contents($path,false,null,0,513);
    if(!is_string($raw)||strlen($raw)>512)return null;
    $row=json_decode($raw,true);
    if(!in_array($row['seconds']??0,[60,300,900],true)
        ||!is_string($row['revision']??null)||!preg_match('/\A[a-f0-9]{16}\z/D',$row['revision']))return null;
    foreach(['seen','gap','started'] as $key)if(!is_int($row[$key]??null)||$row[$key]<0)return null;
    if(isset($row['saved'])&&(!is_int($row['saved'])||$row['saved']<1))return null;
    return $row;
}

/** Serialize Admin saves and simultaneous cPanel invocations. Publish atomically
 * so that a crash leaves the last good setting intact for readers. */
function vp3_worker_interval_update_v1(string $directory,callable $change): array
{
    $lock=$directory.'/worker-interval-v1.lock';
    $path=$directory.'/worker-interval-v1.json';
    $error='Cannot update the worker interval. Check private worker storage and try again.';
    if(is_link($directory)||is_link($lock)||is_link($path)
        ||(!is_dir($directory)&&!@mkdir($directory,0700,true)&&!is_dir($directory))
        ||!($file=@fopen($lock,'c+')))throw new RuntimeException($error);
    try{
        if(!flock($file,LOCK_EX))throw new RuntimeException($error);
        $old=vp3_worker_interval_read_v1($directory);
        [$next,$result]=$change($old);
        if($next!==$old){
            $data=json_encode($next,JSON_THROW_ON_ERROR);
            $tmp=$path.'.'.bin2hex(random_bytes(8)).'.tmp';
            try{
                if(@file_put_contents($tmp,$data)!==strlen($data)||!@chmod($tmp,0600)||!@rename($tmp,$path))
                    throw new RuntimeException($error);
            }finally{if(is_file($tmp))@unlink($tmp);}
        }
        return $result;
    }finally{fclose($file);}
}

function vp3_worker_interval_save_v1(string $directory,mixed $minutes,mixed $revision): array
{
    if(!in_array($minutes,['1','5','15'],true))throw new DomainException('Choose 1, 5 or 15 minutes.');
    return vp3_worker_interval_update_v1($directory,static function(?array $old)use($minutes,$revision){
        if(($old['revision']??'')!==$revision)
            throw new DomainException('The worker interval changed in another tab. Refresh and try again.');
        $seconds=(int)$minutes*60;
        if(($old['seconds']??0)===$seconds)return [$old,$old];
        $row=['seconds'=>$seconds,'revision'=>bin2hex(random_bytes(8)),'saved'=>time(),'seen'=>0,'gap'=>0,'started'=>0];
        return [$row,$row];
    });
}

/** Use cron minute boundaries so launch jitter doesn't skip a whole minute.
 * No work is queued for missed slots. Resume with one pass at the next wake. */
function vp3_worker_interval_tick_v1(string $directory,int $now): array
{
    if(PHP_SAPI!=='cli')throw new LogicException('CLI only.');
    $path=$directory.'/worker-interval-v1.json';
    if(!file_exists($path)&&!is_link($path)&&!is_link($directory)
        &&(!is_dir($directory)||is_readable($directory)))return [];
    return vp3_worker_interval_update_v1($directory,static function(?array $row)use($now){
        if(!$row)throw new RuntimeException('Worker interval unavailable.');
        if($row['seen']>$now)throw new RuntimeException('Check the server clock.');
        $due=!$row['started']||intdiv($now,60)-intdiv($row['started'],60)>=intdiv($row['seconds'],60);
        if($row['seen']&&intdiv($now,60)===intdiv($row['seen'],60))return [$row,['due'=>false]];
        $row['gap']=$row['seen']?$now-$row['seen']:0;
        $row['seen']=$now;
        if($due)$row['started']=$now;
        return [$row,['due'=>$due,'seconds'=>$row['seconds'],'revision'=>$row['revision']]];
    });
}
