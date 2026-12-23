<?php
declare(strict_types=1);

require_once __DIR__.'/agent-worker-interval-v1.php';
// During an in-place upgrade the short cron and Chat must remain usable even
// before the new optional timer file has arrived.
if(function_exists('vp3_worker_due_v1')&&is_file(__DIR__.'/agent-worker-timer-v1.php'))
    require_once __DIR__.'/agent-worker-timer-v1.php';

/** Observations only. These timestamps never authorize a durable job claim. */
function agent_worker_health_path_v1(?string $directory=null): string
{
    if($directory===null){
        // A status read must not provision or chmod runtime storage. The CLI
        // observer below is the only writer and creates the canonical directory.
        if(!function_exists('agent_runtime_v125_root'))return '';
        $directory=agent_runtime_v125_root().'/workers';
    }
    return $directory!==''?rtrim($directory,'/').'/initiative-runner-health-v1.json':'';
}

function agent_worker_health_empty_v1(string $state='never_seen'): array
{
    return ['state'=>$state,'observation_scope'=>'server','last_attempt_at'=>'','last_success_at'=>''];
}

function agent_worker_health_decode_v1(string $raw,int $clock): array
{
    $out=agent_worker_health_empty_v1('unknown');
    if(strlen($raw)>4096)return $out;
    $data=json_decode($raw,true);
    if(!is_array($data)||($data['source']??'')!=='initiative_cli_sweep'
        ||!in_array($data['outcome']??null,['success','failed'],true))return $out;
    foreach(['last_attempt_at','last_success_at'] as $key){
        if($key==='last_success_at'&&($data[$key]??null)==='')continue;
        $at=is_string($data[$key]??null)?strtotime($data[$key]):false;
        if($at===false||$at<1||$at>$clock)return agent_worker_health_empty_v1('unknown');
        $out[$key]=gmdate(DATE_ATOM,$at);
    }
    $success=$out['last_success_at']!==''?(strtotime($out['last_success_at'])?:0):0;
    $attempt=$out['last_attempt_at']!==''?(strtotime($out['last_attempt_at'])?:0):0;
    if($success>$attempt||($data['outcome']==='success'&&$success<1))return agent_worker_health_empty_v1('unknown');
    $out['state']=$success>0?($clock-$success<=300?'fresh':'stale'):'never_seen';
    if($data['outcome']==='failed'&&$clock-$attempt<=300)$out['state']='failed';
    if($data['outcome']==='success'&&in_array($data['service_result']??null,['partial','no_candidates','completed'],true))
        $out['service_result']=$data['service_result'];
    return $out;
}

function agent_worker_health_read_v1(?string $directory=null,?int $now=null): array
{
    try{
        $path=agent_worker_health_path_v1($directory);
        if($path==='')return agent_worker_health_empty_v1('unknown');
        if(is_link($path))return agent_worker_health_empty_v1('unknown');
        if(!is_file($path))return agent_worker_health_empty_v1(file_exists($path)?'unknown':'never_seen');
        $file=@fopen($path,'r');
        if(!$file)return agent_worker_health_empty_v1('unknown');
        try{
            // Observation is optional: never stall a Chat request behind a
            // writer, and never mistake a failed read for an account failure.
            if(!flock($file,LOCK_SH|LOCK_NB))return agent_worker_health_empty_v1('unknown');
            $raw=stream_get_contents($file,4097);
            flock($file,LOCK_UN);
        }finally{fclose($file);}
        $clock=$now??time();
        $health=is_string($raw)?agent_worker_health_decode_v1($raw,$clock):agent_worker_health_empty_v1('unknown');
        // Only extend freshness for an observed, completed shared-host pass.
        // A later failed sweep must never be hidden by a prior good receipt.
        if($health['state']==='stale'&&$health['last_success_at']!==''&&$health['last_attempt_at']===$health['last_success_at']){
            $scheduled=vp3_minute_status_v1($clock,dirname($path));
            if(in_array($scheduled['expected_seconds']??0,[300,900],true)&&$scheduled['state']==='completed'
                &&empty($scheduled['completion_overdue'])&&$clock-strtotime($health['last_success_at'])<=$scheduled['expected_seconds']+90
                &&strtotime($health['last_success_at'])>=strtotime($scheduled['last_success']??''))$health['state']='fresh';
        }
        return $health;
    }catch(Throwable $e){return agent_worker_health_empty_v1('unknown');}
}

/** Called only after a real CLI sweep attempt, never by a browser read/pump. */
function agent_worker_health_observe_v1(bool $success,?string $directory=null,?int $now=null,?array $service=null): bool
{
    try{
        if($directory===null){
            if(!function_exists('agent_runtime_v125_dir'))return false;
            $directory=agent_runtime_v125_dir('workers');
        }
        $path=agent_worker_health_path_v1($directory);
        if($path===''||is_link($path))return false;
        $file=@fopen($path,'c+');
        if(!$file)return false;
        try{
            if(!flock($file,LOCK_EX|LOCK_NB))return false;
            @chmod($path,0600);
            $clock=$now??time();$raw=stream_get_contents($file,4097);
            $old=is_string($raw)?agent_worker_health_decode_v1($raw,$clock):agent_worker_health_empty_v1('unknown');
            $at=gmdate(DATE_ATOM,$clock);
            $data=['source'=>'initiative_cli_sweep','last_attempt_at'=>$at,
                'last_success_at'=>$success?$at:$old['last_success_at'],'outcome'=>$success?'success':'failed'];
            if($success&&$service!==null){
                // The CLI reached the end of its pass. Do not infer coverage from its heartbeat.
                $data['service_result']=!empty($service['failed'])?'partial':
                    (empty($service['visited'])?'no_candidates':'completed');
            }
            $json=json_encode($data,JSON_THROW_ON_ERROR|JSON_UNESCAPED_SLASHES);
            rewind($file);
            if(!ftruncate($file,0))return false;
            $written=fwrite($file,$json)===strlen($json)&&fflush($file);
            flock($file,LOCK_UN);
            return $written;
        }finally{fclose($file);}
    }catch(Throwable $e){return false;}
}

// A separate checkpoint survives an interrupted bootstrap or database wait.
// Neither the normal worker nor the optional phone backup writes this file.
// Independent of bootstrap and SQL. A different executor must never count
// as a minute pass. Only store fixed labels, time and runtime capabilities.
function vp3_runner_entry_v1(string $dir,string $mode):bool
{
    if(PHP_SAPI!=='cli'||!in_array($mode,VP3_RUNNER_MODES_V1,true))return false;
    try{
        if(is_link($dir)||(!is_dir($dir)&&!@mkdir($dir,0700,true)&&!is_dir($dir)))return false;
        $path=$dir.'/runner-entry-v1.json';
        if(is_link($path)||!($file=@fopen($path,'c+')))return false;
        try{
            if(!flock($file,LOCK_EX|LOCK_NB))return false;
            $data=json_encode(['at'=>time(),'mode'=>$mode,'php'=>PHP_MAJOR_VERSION.'.'.PHP_MINOR_VERSION,
                'mysql'=>extension_loaded('pdo_mysql'),'mb'=>extension_loaded('mbstring')],JSON_THROW_ON_ERROR);
            return ftruncate($file,0)&&rewind($file)&&fwrite($file,$data)===strlen($data)&&fflush($file);
        }finally{fclose($file);}
    }catch(Throwable){return false;}
}
const VP3_RUNNER_MODES_V1=['all','profile','cloud','homeserver','minute','missing_arguments','invalid_executor'];
function vp3_runner_readiness_v1(string $dir,int $now):array
{
    $out=['storage'=>'unreadable','entry'=>'unreadable'];
    try{
        if(is_link($dir))return $out;
        $out['storage']=!is_dir($dir)?'missing':(is_writable($dir)?'writable':'read_only');
        $path=$dir.'/runner-entry-v1.json';
        if(is_link($path))return $out;
        if(!is_file($path)){
            if(!is_dir($dir)||is_readable($dir))$out['entry']='unrecorded';
            return $out;
        }
        if(!($file=@fopen($path,'r')))return $out;
        try{
            if(!flock($file,LOCK_SH|LOCK_NB))return $out;
            $row=json_decode((string)stream_get_contents($file,257),true);
        }finally{fclose($file);}
        if(!is_int($row['at']??null)||$row['at']<=0||$row['at']>$now||!in_array($row['mode']??null,VP3_RUNNER_MODES_V1,true)
            ||!is_string($row['php']??null)||!preg_match('/\A[0-9]{1,2}\.[0-9]{1,2}\z/D',$row['php'])
            ||!is_bool($row['mysql']??null)||!is_bool($row['mb']??null))return $out;
        $out['entry']=$row['mode'];
        return $out+['at'=>gmdate(DATE_ATOM,$row['at']),'php'=>$row['php'],'mysql'=>$row['mysql'],'mb'=>$row['mb']];
    }catch(Throwable){return $out;}
}

const VP3_MINUTE_STAGES_V1=[
    'bootstrap'=>'Starting Cloud', 'database'=>'Connecting to the database',
    'delivery'=>'Checking alerts', 'lock'=>'Acquiring the worker lock',
    'sweep'=>'Running scheduled checks', 'result'=>'Recording the result',
    'invalid_loop'=>'Remove --loop from the existing minute command'
];

function vp3_minute_checkpoint_v1(string $directory,float $started,string $stage): bool
{
    if(PHP_SAPI!=='cli'||!isset(VP3_MINUTE_STAGES_V1[$stage]))return false;
    try{
        if(!is_dir($directory)&&!@mkdir($directory,0700,true)&&!is_dir($directory))return false;
        $path=$directory.'/minute-launch-v1.json';
        if(is_link($path)||!($file=@fopen($path,'c+')))return false;
        try{
            if(!flock($file,LOCK_EX|LOCK_NB))return false;
            @chmod($path,0600);
            $last=json_decode((string)stream_get_contents($file,256),true);
            $at=(int)round($started*1000000);
            // An older run finishing after the next invocation must not hide it.
            if(is_int($last['at_us']??null)&&$last['at_us']>$at&&$last['at_us']<=microtime(true)*1000000)return true;
            $record=json_encode(['at_us'=>$at,'stage'=>$stage,
                'source'=>match(defined('VP3_SCHEDULE_SECONDS_V1')?VP3_SCHEDULE_SECONDS_V1:60){
                    900=>'quarter_hour',300=>'five_minutes',default=>'arguments',
                }],JSON_THROW_ON_ERROR);
            return rewind($file)&&ftruncate($file,0)&&fwrite($file,$record)===strlen($record)&&fflush($file);
        }finally{fclose($file);}
    }catch(Throwable){return false;}
}

function vp3_minute_launch_v1(int $now,string $directory): array
{
    $unknown=['stage'=>'unreadable'];
    try{
        $path=$directory.'/minute-launch-v1.json';
        if(is_link($path))return $unknown;
        if(!is_file($path))return ['stage'=>'unrecorded'];
        if(!($file=@fopen($path,'r')))return $unknown;
        try{
            if(!flock($file,LOCK_SH|LOCK_NB))return $unknown;
            $row=json_decode((string)stream_get_contents($file,256),true);
        }finally{fclose($file);}
        if(!is_int($row['at_us']??null)||!is_string($row['stage']??null)||!isset(VP3_MINUTE_STAGES_V1[$row['stage']]))return $unknown;
        $at=intdiv($row['at_us'],1000000);
        if($at<=0||$at>$now)return $unknown;
        $out=['stage'=>$row['stage'],'at'=>gmdate(DATE_ATOM,$at),'age'=>$now-$at];
        if(in_array($row['source']??null,['five_minutes','quarter_hour','arguments'],true))$out['source']=$row['source'];
        return $out;
    }catch(Throwable){return $unknown;}
}

/** The minute runner has its own evidence. Event wakes and web polls cannot
 * mask a missed scheduled run. Busy is a check-in, never a successful sweep. */
function vp3_minute_observe_v1(string $outcome,float $started,?string $directory=null,bool $recovery=false,?int $expectedSeconds=null,bool $dispatchDeferred=false,bool $background=false):void
{
    $period=$recovery?60:($expectedSeconds??(defined('VP3_SCHEDULE_SECONDS_V1')?VP3_SCHEDULE_SECONDS_V1:60));
    if(!in_array($period,[60,300,900],true))return;
    if(PHP_SAPI!=='cli'||!in_array($outcome,['completed','busy','limited','failed'],true))return;
    try{
        $directory??=agent_runtime_v125_dir('workers');
        $path=$directory.($recovery?'/minute-recovery-v1.json':'/minute-v1.json');
        if(is_link($path)||!($file=@fopen($path,'c+')))return;
        try{
            if(!flock($file,LOCK_EX|LOCK_NB))return;
            @chmod($path,0600);
            $old=json_decode((string)stream_get_contents($file,1024),true);
            $at=(int)$started;
            // Never combine receipts across schedules, even when a previous
            // worker finishes after an administrator has switched commands.
            $revision=!$recovery&&defined('VP3_SCHEDULE_REVISION_V1')?VP3_SCHEDULE_REVISION_V1:'';
            if(($old['expected_seconds']??60)!==$period||($old['revision']??'')!==$revision){
                if(($old['at']??0)>$at&&($old['at']??0)<=time())return;
                $old=[];
            }
            $last=(int)($old['success']??0);
            $previous=(int)($old['previous_success']??0);
            if((int)($old['at']??0)>$at&&(int)$old['at']<=time()){
                // A slow pass can finish after the next cron has seen a
                // busy lock. Preserve the latest attempt and proven success.
                if($outcome!=='completed'||$at<=$last||!in_array($old['outcome']??null,['busy','limited','failed'],true))return;
                $record=['at'=>$old['at'],'outcome'=>$old['outcome'],'duration_ms'=>$old['duration_ms']??0,
                    'previous_success'=>$last,'success'=>$at];
            }else $record=['at'=>$at,'outcome'=>$outcome,'duration_ms'=>max(0,(int)round((microtime(true)-$started)*1000)),
                'previous_success'=>$outcome==='completed'&&$last>0&&$last<$at?$last:$previous,
                'success'=>$outcome==='completed'?$at:$last];
            if($record['at']===$at?$dispatchDeferred:!empty($old['dispatch_deferred']))$record['dispatch_deferred']=true;
            if($background&&$record['at']===$at){
                $record['background']='running';
                $record['started_us']=(int)round($started*1000000);
            }elseif($record['at']!==$at&&isset($old['background'],$old['started_us'])){
                $record['background']=$old['background'];
                $record['started_us']=$old['started_us'];
            }
            if(!$recovery&&$revision!==''){
                $record['source']=$record['at']===$at?(defined('VP3_TIMER_PASS_V1')&&VP3_TIMER_PASS_V1?'timer':'cron'):($old['source']??'cron');
            }
            if($outcome==='completed'&&$record['at']===$at&&isset($record['source'])){
                $record['success_source']=$record['source'];
                if(isset($old['success_source']))$record['prior_source']=$old['success_source'];
            }elseif($record['success']===$last&&isset($old['success_source'])){
                $record['success_source']=$old['success_source'];
            }
            $record['expected_seconds']=$period;
            if($revision!=='')$record['revision']=$revision;
            rewind($file);
            if(ftruncate($file,0))fwrite($file,json_encode($record,JSON_THROW_ON_ERROR));
        }finally{fclose($file);}
    }catch(Throwable){}
}

// A provider finishing late must not replace a more recent sweep's
// timing, success evidence or dispatch outcome, even in the same second.
function vp3_minute_background_v1(float $started,string $outcome,bool $deferred=false,?string $directory=null,bool $initiativeDeferred=false):void
{
    if(PHP_SAPI!=='cli'||!in_array($outcome,['completed','failed','limited'],true))return;
    try{
        $path=($directory??agent_runtime_v125_dir('workers')).'/minute-v1.json';
        if(is_link($path)||!($file=@fopen($path,'r+')))return;
        try{
            if(!flock($file,LOCK_EX|LOCK_NB))return;
            $record=json_decode((string)stream_get_contents($file,1024),true);
            if(($record['started_us']??null)!==(int)round($started*1000000)||($record['background']??'')!=='running')return;
            $record['background']=$outcome;
            if($deferred)$record['dispatch_deferred']=true;
            if($initiativeDeferred)$record['initiative_deferred']=true;
            $data=json_encode($record,JSON_THROW_ON_ERROR);
            if(rewind($file)&&ftruncate($file,0))fwrite($file,$data);
        }finally{fclose($file);}
    }catch(Throwable){}
}

function vp3_minute_pending_v1(array $status,int $now,string $directory,bool $recovery,mixed $revision=null):array
{
    if($recovery){unset($status['timer_pair'],$status['pass_source']);return $status;}
    $configured=vp3_worker_interval_read_v1($directory);
    if($configured===null){
        $status['interval_error']=true;
        $status['cadence_verified']=false;
    }elseif($configured){
        $status['configured_seconds']=$configured['seconds'];
        $status['timer']=!($configured['timer']??true)?['state'=>'disabled']:
            (function_exists('vp3_timer_status_v1')?vp3_timer_status_v1($directory,$now):['state'=>'unavailable']);
        if($configured['started']&&$configured['started']<=$now){
            $status['last_slot_age']=$now-$configured['started'];
            $status['last_slot_source']=$configured['via']??'cron';
        }
        $status['setting_applied']=$revision===$configured['revision']&&($status['expected_seconds']??0)===$configured['seconds'];
        if(!$status['setting_applied'])$status['cadence_verified']=false;
        if($configured['seen']>0&&$configured['seen']<=$now){
            $status['host_age']=$now-$configured['seen'];
            if($configured['gap']>0)$status['host_interval']=$configured['gap'];
        }
        $elapsed=$status['host_age']??($now-($configured['saved']??$now));
        // Cron can legitimately check every 15 minutes while the clock serves every minute.
        $status['host_overdue']=!in_array($status['timer']['state'],['running','limited'],true)
            &&($elapsed>$configured['seconds']+90||$configured['gap']>$configured['seconds']+30);

    }
    $launch=vp3_minute_launch_v1($now,$directory);
    if(isset($launch['age'])&&$launch['age']<($status['age']??PHP_INT_MAX)){
        $status['pending_seconds']=$launch['age'];
        if($launch['age']>=90){
            $status['completion_overdue']=true;
            $status['cadence_verified']=false;
        }
    }
    if($configured){
        $status['timer_verified']=$status['timer']['state']==='running'&&!empty($status['cadence_verified'])
            &&!empty($status['timer_pair'])&&($status['timer']['uptime']??0)>=$status['age']+$status['interval_seconds'];
    }
    unset($status['timer_pair']);
    return $status;
}

function vp3_minute_status_v1(int $now,?string $directory=null,bool $recovery=false):array
{
    $none=['state'=>'unknown'];
    try{
        if($directory===null){
            if(!function_exists('agent_runtime_v125_root'))return $none;
            $directory=agent_runtime_v125_root().'/workers';
        }
        $path=$directory.($recovery?'/minute-recovery-v1.json':'/minute-v1.json');
        if(is_link($path))return $none;
        if(!is_file($path))return vp3_minute_pending_v1(['state'=>'never_seen'],$now,$directory,$recovery);
        $file=@fopen($path,'r');
        if(!$file)return $none;
        try{
            if(!flock($file,LOCK_SH|LOCK_NB))return $none;
            $row=json_decode((string)stream_get_contents($file,1025),true);
        }finally{fclose($file);}
        if(!in_array($row['outcome']??null,['completed','limited','failed','busy'],true))return $none;
        foreach(['at','success','duration_ms'] as $key)if(!is_int($row[$key]??null)||$row[$key]<0)return $none;
        if(!$row['at']||$row['at']>$now||$row['success']>$row['at'])return $none;
        $previous=$row['previous_success']??0;
        $gap=is_int($previous)&&$previous>0&&$previous<$row['success']?$row['success']-$previous:null;
        $period=$row['expected_seconds']??60;
        if(!in_array($period,[60,300,900],true)||($recovery&&$period!==60))return $none;
        $expires=$period+90;
        $regular=$gap!==null&&($period===60?($gap>=40&&$gap<=90):abs($gap-$period)<=min(60,$period/10));
        return vp3_minute_pending_v1(['pass_source'=>in_array($row['source']??null,['timer','cron'],true)?$row['source']:null,
            'timer_pair'=>($row['success_source']??null)==='timer'&&($row['prior_source']??null)==='timer',
            'state'=>$now-$row['at']>$expires?'overdue':$row['outcome'],'age'=>$now-$row['at'],
            'expected_seconds'=>$period,
            'background'=>in_array($row['background']??null,['running','completed','failed','limited'],true)?$row['background']:null,
            'initiative_deferred'=>($row['initiative_deferred']??false)===true,
            'interval_seconds'=>$gap,'dispatch_deferred'=>($row['dispatch_deferred']??false)===true,
            'cadence_verified'=>!$recovery&&$row['outcome']==='completed'&&$regular&&$now-$row['success']<=$expires,
            'duration_ms'=>$row['duration_ms'],'last_success'=>$row['success']?gmdate(DATE_ATOM,$row['success']):null],$now,$directory,$recovery,$row['revision']??null);
    }catch(Throwable){return $none;}
}

/** Only an opted-in CLI cron may cover a missed run. The caller must hold the
 * shared runner lock for the recheck and local sweep. Delivery has its own claims. */
function vp3_minute_backup_v1(callable $sweep,?string $directory=null):string
{
    if(PHP_SAPI!=='cli')return 'off';
    $started=microtime(true);
    $now=(int)$started;
    $state=vp3_minute_status_v1($now,$directory);
    if(!in_array($state['state'],['never_seen','overdue','failed'],true))return 'skipped';
    $backup=vp3_minute_status_v1($now,$directory,true);
    if($backup['state']==='unknown'||($backup['age']??60)<60)return 'cooldown';
    if(!empty($state['configured_seconds'])){
        $dir=$directory??agent_runtime_v125_dir('workers');
        if(empty(vp3_worker_interval_tick_v1($dir,$now,'recovery')['due']))return 'skipped';
    }
    try{
        $cycle=$sweep();
        $limited=($cycle['failed']??1)>0 || !empty($cycle['initiative_deferred']) || array_intersect(
            [$cycle['inbox_alerts']??null,$cycle['completion_alerts']??null],['unavailable','transport_unavailable']);
        $outcome=$limited?'limited':'completed';
    }catch(Throwable){$outcome='failed';}
    vp3_minute_observe_v1($outcome,$started,$directory,true);
    return $outcome;
}
