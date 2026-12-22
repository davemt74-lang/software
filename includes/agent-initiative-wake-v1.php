<?php
declare(strict_types=1);

/**
 * A wake requests one pass over existing durable jobs. It grants no access and
 * contains no prompts, session credentials, bearer tokens or model responses.
 * The worker rechecks current permissions, conversation and policy before use.
 */
function vp3_initiative_wake_path_v1(int $owner,int $agent,int $cid):string
{
    return agent_runtime_v125_root().'/chat-passes/'.hash('sha256',"$owner|$agent|$cid");
}

function vp3_initiative_wake_read_v1(string $file):array
{
    if(is_link($file)||!is_file($file))return [];
    $value=json_decode((string)@file_get_contents($file,false,null,0,1024),true,4);
    return is_array($value)?$value:[];
}

function vp3_initiative_wake_write_v1(string $file,array $data):void
{
    $tmp=$file.'.'.bin2hex(random_bytes(8));
    $handle=@fopen($tmp,'xb');
    if(!$handle)throw new RuntimeException('Cannot stage background check.',503);
    try{
        $json=json_encode($data,JSON_THROW_ON_ERROR);
        if(!@chmod($tmp,0600)||fwrite($handle,$json)!==strlen($json)||!fflush($handle)
            ||!@rename($tmp,$file))throw new RuntimeException('Cannot save background check.',503);
    }finally{
        fclose($handle);
        if(is_file($tmp))@unlink($tmp);
    }
}

/** Return immediately even on hosts without fastcgi_finish_request. Only
 * installation-owned binaries, a fixed script and an opaque digest are used. */
function vp3_initiative_wake_launch_v1(string $key):bool
{
    if(PHP_SAPI==='cli'||!preg_match('/\A[a-f0-9]{64}\z/D',$key)||!function_exists('proc_open')||!function_exists('proc_close')
        ||!@is_executable('/bin/sh')||!is_file(STONEFELLOW_ROOT.'/agent-initiative-worker-v1.php'))return false;
    require_once __DIR__.'/github-cron-setup-v1.php';
    $php=vp3_github_cron_php_v1(PHP_VERSION,PHP_BINDIR);
    if(!$php['detected'])return false;
    // Use literal shell source. Pass each argument separately, close all HTTP
    // descriptors and wait only for the launcher. Cron can collect a missed wake.
    $command=['/bin/sh','-c','"$1" "$2" "$3" </dev/null >/dev/null 2>&1 &',
        'vp3-initiative',$php['path'],STONEFELLOW_ROOT.'/agent-initiative-worker-v1.php',$key];
    $io=[['file','/dev/null','r'],['file','/dev/null','a'],['file','/dev/null','a']];
    $process=@proc_open($command,$io,$pipes,STONEFELLOW_ROOT);
    return is_resource($process)&&proc_close($process)===0;
}

function vp3_initiative_wake_request_v1(PDO $pdo,array $user,int $agent,int $cid,string $revision,bool $privateOnly):array
{
    $context=vp3_initiative_in_scope_v1($user,$agent,
        static fn()=>vp3_initiative_runtime_context_v1($pdo,$user,$agent,$cid));
    $policy=$context['policy'];
    if(empty($policy['enabled']))return ['ok'=>true,'reason'=>'off'];
    if(($policy['conversation_id']??null)!==$cid||($policy['revision']??null)!==$revision)
        throw new RuntimeException('Initiative settings changed.',409);
    $owner=(int)$context['user']['id'];
    $path=vp3_initiative_wake_path_v1($owner,$agent,$cid);
    // One lock across tabs and delivery modes. Never upgrade a private request.
    $guard=request_performance_tick_guard_v1($owner,$agent,$cid,false);
    if($guard===false)return ['ok'=>true,'reason'=>'already_running'];
    if(!$guard)throw new RuntimeException('Worker storage unavailable.',503);
    try{
        $dir=dirname($path);
        $deny=$dir.'/.htaccess';
        if(is_link($deny)||(!is_file($deny)&&!@file_put_contents($deny,"Require all denied\n",LOCK_EX))
            ||!@filesize($deny))throw new RuntimeException('Worker storage unavailable.',503);
        $now=time();
        $old=vp3_initiative_wake_read_v1($path.'.pending');
        $last=vp3_initiative_wake_read_v1($path.'.status');
        $same=($old['revision']??null)===$revision;
        if($same&&($old['attempt']??0)>$now-15)return ['ok'=>true,'reason'=>'queued'];
        // A completed step may have queued another approved action. Keep
        // the normal cooldown after a failure, idle check or unavailable route.
        $cooldown=($last['state']??null)==='completed'?5:10;
        if(($last['revision']??null)===$revision&&($last['finished']??0)>$now-$cooldown)
            return ['ok'=>true,'reason'=>'already_running']+vp3_initiative_wake_delivery_v1($last,$privateOnly);
        $queued=$same&&($old['queued']??0)>$now-300?$old['queued']:$now;
        $private=$privateOnly||($same&&$queued!==$now&&!empty($old['private']));
        vp3_initiative_wake_write_v1($path.'.pending',compact('owner','agent','cid','revision','private','queued')+['attempt'=>$now]);
        $delivery=($last['revision']??null)===$revision?vp3_initiative_wake_delivery_v1($last,$privateOnly):[];
    }finally{fclose($guard);}
    try{$launched=vp3_initiative_wake_launch_v1(basename($path));}
    catch(Throwable){$launched=false;}
    return ['ok'=>true,'reason'=>'queued','dispatch'=>$launched?'requested':'scheduled_worker']+$delivery;
}

function vp3_initiative_wake_delivery_v1(array $last,bool $privateOnly):array
{
    if($privateOnly||empty($last['sync'])||($last['finished']??0)<time()-120)return [];
    return ['sync_at'=>$last['finished']];
}

/** Only the CLI consumer can advance work. A crashed pass releases flock and
 * durable job leases govern any subsequent claims. Never replay a model call. */
function vp3_initiative_wake_consume_v1(PDO $pdo,string $key):string
{
    if(PHP_SAPI!=='cli'||!preg_match('/\A[a-f0-9]{64}\z/D',$key))return 'invalid';
    $path=agent_runtime_v125_root().'/chat-passes/'.$key;
    if(is_link(dirname($path)))return 'invalid';
    $hint=vp3_initiative_wake_read_v1($path.'.pending');
    if(!$hint)return 'absent';
    $owner=$hint['owner']??null;$agent=$hint['agent']??null;$cid=$hint['cid']??null;
    if(!is_int($owner)||$owner<1||!is_int($agent)||$agent<0||!is_int($cid)||$cid<1
        ||vp3_initiative_wake_path_v1($owner,$agent,$cid)!==$path)return 'invalid';
    $lock=request_performance_tick_guard_v1($owner,$agent,$cid,false);
    if(!$lock)return 'busy';
    try{
        if(vp3_initiative_wake_read_v1($path.'.pending')!==$hint)return 'changed';
        $revision=$hint['revision']??'';
        if(!is_string($revision)||!preg_match('/\A[a-f0-9]{32}\z/D',$revision)||!is_bool($hint['private']??null)
            ||!is_int($hint['queued']??null)||$hint['queued']<time()-300||$hint['queued']>time()){
            @unlink($path.'.pending');return 'expired';
        }
        $started=time();
        vp3_initiative_wake_write_v1($path.'.status',compact('revision','started')+['state'=>'running']);
        if(!@unlink($path.'.pending'))throw new RuntimeException('Cannot claim work.');
        $state='failed';$sync=false;
        try{
            $user=agent_cognitive_loop_v310_user($owner);
            if(!$user||!has_permission('chat.access',$user))return $state='revoked';
            $result=vp3_initiative_pump_v1($pdo,$user,$agent,$cid,$revision,allowDelivery:!$hint['private']);
            $state=vp3_initiative_tick_reason_v1($result['reason']??null);
            $sync=!$hint['private']&&($result['ok']??false)===true&&in_array($result['step']??null,['preparation','saved_delivery'],true);
            return $state;
        }catch(Throwable $error){
            if(in_array($error->getCode(),[403,404,409],true))return $state='revoked';
            if(class_exists('Vp3CloudProcessV1',false)){
                Vp3CloudProcessV1::issue('failed');
                Vp3CloudProcessV1::faultLocation('initiative',$error);
            }
            return $state;
        }finally{
            vp3_initiative_wake_write_v1($path.'.status',compact('revision','started','state','sync')+['finished'=>time()]);
        }
    }finally{fclose($lock);}
}

/** Drain one oldest pending hint per normal Cloud pass when local launch is unavailable. */
function vp3_initiative_wake_drain_v1(PDO $pdo):void
{
    $directory=agent_runtime_v125_root().'/chat-passes';
    if(PHP_SAPI!=='cli'||!is_dir($directory)||is_link($directory))return;
    $pending=[];
    foreach(new DirectoryIterator($directory) as $entry){
        if(!$entry->isLink()&&preg_match('/\A([a-f0-9]{64})\.pending\z/D',$entry->getFilename(),$match)){
            // Repeated fast-launch attempts must not move an older tab to the
            // back of the scheduler's queue. Files may be claimed during a scan.
            $hint=vp3_initiative_wake_read_v1($entry->getPathname());
            if(is_int($hint['queued']??null))$pending[$match[1]]=$hint['queued'];
        }
    }
    asort($pending);
    foreach($pending as $key=>$at){
        if(!in_array(vp3_initiative_wake_consume_v1($pdo,$key),['absent','busy','changed','invalid','expired'],true))break;
    }
}

function vp3_initiative_wake_status_v1(int $owner,int $agent,int $cid,string $revision):array
{
    $path=vp3_initiative_wake_path_v1($owner,$agent,$cid);
    $pending=vp3_initiative_wake_read_v1($path.'.pending');
    $last=vp3_initiative_wake_read_v1($path.'.status');
    $state='idle';$at=0;
    if(($pending['revision']??null)===$revision){
        $at=(int)($pending['queued']??0);$state=time()-$at>90?'delayed':'queued';
    }elseif(($last['revision']??null)===$revision){
        $at=(int)($last['finished']??$last['started']??0);
        $state=($last['state']??'')==='running'?(time()-$at>180?'overdue':'running')
            :vp3_initiative_tick_reason_v1($last['state']??null);
        if(in_array($last['state']??null,['failed','revoked'],true))$state=$last['state'];
    }
    return ['state'=>$state,'at'=>$at>0?gmdate(DATE_ATOM,$at):''];
}
