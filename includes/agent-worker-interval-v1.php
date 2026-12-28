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
    if(array_key_exists('timer',$row)&&!is_bool($row['timer']))return null;
    if(array_key_exists('via',$row)&&!in_array($row['via'],['timer','cron','recovery'],true))return null;
    if(array_key_exists('calls',$row)&&(!is_int($row['calls'])||$row['calls']<0))return null;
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

function vp3_worker_interval_save_v1(string $directory,mixed $minutes,mixed $revision,bool $timer=true): array
{
    if(!in_array($minutes,['1','5','15'],true))throw new DomainException('Choose 1, 5 or 15 minutes.');
    return vp3_worker_interval_update_v1($directory,static function(?array $old)use($minutes,$revision,$timer){
        if(($old['revision']??'')!==$revision)
            throw new DomainException('The worker interval changed in another tab. Refresh and try again.');
        $seconds=(int)$minutes*60;
        if(($old['seconds']??0)===$seconds&&($old['timer']??true)===$timer)return [$old,$old];
        $row=['seconds'=>$seconds,'revision'=>bin2hex(random_bytes(8)),'saved'=>time(),'seen'=>0,'gap'=>0,'started'=>0,'timer'=>$timer];
        // Changing the setting cannot reopen a pass started a few seconds ago.
        if($old&&$old['started']>0&&$row['saved']-$old['started']>=0&&$row['saved']-$old['started']<60){
            $row['started']=$old['started'];
            $row['via']=$old['via']??'cron';
        }
        if(!empty($old['calls']))$row['calls']=$old['calls'];
        return [$row,$row];
    });
}


/** Keep a small allowance for host launch jitter without allowing two cron
 * commands a few seconds apart to consume consecutive calendar minutes. */
function vp3_worker_cron_due_v1(int $last,int $now,int $seconds):bool
{
    return !$last||($now-$last>=$seconds-3&&intdiv($now,60)-intdiv($last,60)>=intdiv($seconds,60));
}

function vp3_worker_due_v1(array $row,int $now,string $source='timer'):bool
{
    if(!$row['started'])return true;
    if($source==='cron'&&($row['via']??'cron')==='cron')
        return vp3_worker_cron_due_v1($row['started'],$now,$row['seconds']);
    return $now-$row['started']>=$row['seconds'];
}

/** One durable slot for the independent timer, the host job and optional phone recovery.
 * Only actual host launches update the host cadence. Explicit call authorization stays
 * tied to the original operator command, even when the timer won the other work. */
function vp3_worker_interval_tick_v1(string $directory,int $now,string $source='cron',bool $calls=false): array
{
    if(PHP_SAPI!=='cli'||!in_array($source,['cron','timer','recovery'],true))throw new LogicException('CLI only.');
    $path=$directory.'/worker-interval-v1.json';
    if(!file_exists($path)&&!is_link($path)&&!is_link($directory)
        &&(!is_dir($directory)||is_readable($directory)))return $source==='cron'?[]:['due'=>false];
    return vp3_worker_interval_update_v1($directory,static function(?array $row)use($now,$source,$calls){
        if(!$row)throw new RuntimeException('Worker interval unavailable.');
        if($source==='timer'&&!($row['timer']??true))return [$row,['due'=>false]];
        // A competing launcher may have crossed a second boundary while we waited.
        if(max($row['seen'],$row['started'])>$now+3)throw new RuntimeException('Check the server clock.');
        if($source==='cron'&&intdiv($now,60)>intdiv($row['seen'],60)){
            $row['gap']=$row['seen']?$now-$row['seen']:0;
            $row['seen']=$now;
        }
        $dispatch=$calls&&$source==='cron'&&vp3_worker_cron_due_v1($row['calls']??0,$now,$row['seconds']);
        if($dispatch)$row['calls']=$now;
        $due=vp3_worker_due_v1($row,$now,$source);
        if($due){
            $previous=[$row['started'],$row['via']??'cron'];
            $row['started']=$now;
            $row['via']=$source;
        }
        return [$row,['due'=>$due,'seconds'=>$row['seconds'],'revision'=>$row['revision'],
            'timer'=>$row['timer']??true,'dispatch'=>$dispatch,
            'reservation'=>$due?[$now,$source,...$previous]:null]];
    });
}

/** A contended short lock did no work. Give back only this exact reservation.
 * Never roll back host observations, separate call authority or a newer pass. */
function vp3_worker_release_busy_v9(string $directory,array $ticket):bool
{
    if(PHP_SAPI!=='cli'||empty($ticket['reservation']))return false;
    return (bool)vp3_worker_interval_update_v1($directory,static function(?array $row)use($ticket):array{
        [$now,$source,$previous,$via]=$ticket['reservation'];
        if(!$row||$row['revision']!==$ticket['revision']||$row['started']!==$now||($row['via']??'cron')!==$source)
            return [$row,['restored'=>false]];
        $row['started']=$previous;
        $row['via']=$via;
        return [$row,['restored'=>true]];
    })['restored'];
}
