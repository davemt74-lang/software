<?php
declare(strict_types=1);
require_once __DIR__.'/ddd-leadership-v14.php';

/** Run-local proof. DDD must never start a worker, change access or transmit
 * user material. Only short opaque identifiers and aggregate counts leave here. */
function vp3_ddd_build_v13():?string
{
    static $v;
    if(isset($v))return $v;
    $path=dirname(__DIR__).'/VP3_RELEASE.json';
    // The full release metadata includes many feature sections and can
    // exceed 8 KiB. Parse a complete, bounded marker and fail closed on damage.
    if(!is_file($path))return null;
    return $v=vp3_ddd_release_id_v13((string)@file_get_contents($path,false,null,0,262145));
}

function vp3_ddd_release_id_v13(string $raw):?string
{
    if(strlen($raw)>262144)return null;
    $marker=json_decode($raw,true,32);
    $id=$marker['github_source_commit']??$marker['commit']??'';
    if(!is_string($id)||!preg_match('/^[0-9a-f]{40}$/D',$id))return null;
    return substr($id,0,12);
}

function vp3_ddd_expected_v13(PDO $db,array $live,array $policy,int $now):array
{
    // Read independently of committed cycles. Keep unavailable roles in the roster.
    try{
        [$fresh,$scope,$grants,$epochs]=vp3_loop_scope_v1($db,$live,$policy,$off);
        $prior=vp3_loop_load_v1($db,$scope,$epochs);
        $rows=vp3_loop_observations_v1($db,$scope,$grants,$epochs);
        $jobs=vp3_specialist_task_activity_v1($db,$scope[0],$scope[1],$grants,$policy,true);
        if(isset($rows['connected-sites'])){
            $sites=vp3_site_loop_views_v1($db,$fresh,$scope);
            vp3_site_case_routes_v1($rows,$sites);
        }
        return vp3_ddd_roster_v14($rows,vp3_loop_targets_v1($prior,$rows,$epochs,$jobs,$now),$off);
    }catch(Throwable){return [];}
}

function vp3_ddd_site_versions_v13(PDO $db,int $owner):array
{
    try{
        if(!schema_metadata_table_exists($db,'music_provider_ops_receipts_v2'))return [];
        $stmt=$db->prepare("SELECT scopes, snapshot FROM music_provider_ops_v1 WHERE owner_id=? AND access_state='active' ORDER BY site_id,grant_id LIMIT 65");
        $stmt->execute([$owner]);$out=[];
        foreach($stmt as $row){
            if(count($out)>=64)return ['incomplete'];
            if(!in_array('health',explode(',',$row['scopes']),true)){$out[]='unknown';continue;}
            $v=json_decode((string)($row['snapshot']??''),true,12)['metrics']['build']??null;
            $out[]=is_int($v)&&$v>0&&$v<=281474976710655?sprintf('%012x',$v):'unknown';
        }
        return $out;
    }catch(Throwable){return ['unknown'];}
}

/** A process can serve multiple jobs. Its jobs are not distinct worker passes. */
function vp3_ddd_attempt_v13(array $claim,array $result,float $began,float $claimed,?string $role,array $run=[]):array
{
    static $process;
    $process??=bin2hex(random_bytes(8));
    $receipt=$result['receipt']??null;
    $goal=json_decode((string)($run['goal']??''),true);
    $cause=!is_array($goal)?'unknown':(isset($goal['owner_canvas_start'])||isset($goal['owner_continuation'])
        ||isset($goal['followup'])||isset($goal['followthrough'])?'requested':
        (($run['action_capability_key']??$run['capability_key']??'')==='initiative.plan'?'routine':'background'));
    $created=$run['created_epoch']??(!empty($run['created_at'])?strtotime($run['created_at'].' UTC'):0);
    $trace=method_exists('Vp3CloudProcessV1','jobEvidence');
    return ['trace'=>$trace?Vp3CloudProcessV1::requestId():'',
        'diagnostic'=>$trace?Vp3CloudProcessV1::jobEvidence($claimed,(int)($claim['run_id']??0)):[],
        'receipt_ref'=>(int)($receipt['receipt_id']??0),'pass'=>$process,'cause'=>$cause,'created'=>(int)$created,'job'=>(int)($claim['run_id']??0),
        'attempt'=>(int)($claim['action']['attempt_count']??0),
        'role'=>$role,'claimed'=>$claimed,'began'=>$began,'committed'=>!empty($result['ok'])
            &&!empty($receipt['receipt_id'])&&empty($receipt['duplicate'])
            &&($receipt['run']['status']??null)==='completed'];
}

function vp3_ddd_attempt_record_v13(array &$r,int $now,array $d,string $origin):void
{
    $job=$d['job']??0;$attempt=$d['attempt']??0;$start=$d['began']??0;$claim=$d['claimed']??0;
    if(!in_array($origin,['timer','cron','cloud','foreground','wake','continuation'],true)
        ||!is_int($job)||$job<1||!is_int($attempt)||$attempt<1||!is_numeric($start)
        ||!is_numeric($claim)||$claim<=0||$start<$claim||$start>=$now+1
        ||!preg_match('/^[a-f0-9]{16}$/D',$d['pass']??'')){
        $r['proof_gap']=true;return;
    }
    $proof=&$r['proof'];$proof??=[];
    $id=substr(hash('sha256',$r['id'].'|'.$job),0,16);
    $key=$id.'.'.$attempt;
    if(isset($proof['attempts'][$key]))return;
    if(count($proof['attempts']??[])>=384){$r['proof_gap']=true;return;}
    $role=$d['role']??'';
    if(!is_string($role)||($role!=='ob1'&&(!function_exists('vp3_specialist_catalog_v1')||!isset(vp3_specialist_catalog_v1()[$role]))))$role='unknown';
    $created=max(0,(int)($d['created']??0));
    $cause=in_array($d['cause']??'',['routine','background','requested'],true)?$d['cause']:'unknown';
    $unique=!empty($d['committed'])&&!empty($d['ok'])&&!isset($proof['commits'][$id]);
    // Small, scope-bound trace. Counts above remain complete when the detail
    // ring rotates. No global pass ID, internal receipt key or raw SQL escapes.
    $facts=[];
    foreach(['db.commit','db.rollback','db.owner_lock','db.owner_hold','db.job_claim','db.job_save','db.receipt',
        'job.claim','job.claimed','job.stale','job.conflict','job.busy','job.deadlock','job.rollback','job.retry',
        'job.timeout','job.committed','job.ambiguous','job.reconciled','job.duplicate','job.failed','job.save_failed',
        'job.provider_rejected','job.source_changed','truncated'] as $name){
        $n=$d['diagnostic'][$name]??null;
        if(is_int($n)&&$n>=0&&$n<=86400000000)$facts[$name]=$n;
    }
    $trace=$d['trace']??'';
    $receipt=$d['receipt_ref']??null;
    $proof['detail'][$key]=[
        'trace'=>is_string($trace)&&preg_match('/^[a-f0-9]{16}$/D',$trace)?vp3_ddd_key_v14($r,'process',$trace):null,
        'receipt'=>is_int($receipt)&&$receipt>0?vp3_ddd_key_v14($r,'receipt',(string)$receipt):null,
        'facts'=>$facts];
    if(count($proof['detail'])>32)array_shift($proof['detail']);
    $proof['attempts'][$key]=[$d['pass'],$origin,$role,(int)floor($claim*1000),(int)floor($start*1000),
        $now,!empty($d['committed']),$created<=$claim?$created:0,$cause,$unique?$id:null,
        min($claim,$start)>$r['start']+VP3_DDD_WAKE_V10-VP3_DDD_QUIET_V10];
    if(empty($d['committed'])||empty($d['ok'])||$claim<$r['start']||$start<$r['start']||$now>=$r['end']
        ||isset($proof['commits'][$id]))return;
    $proof['commits'][$id]=true;
    if($origin==='foreground')return;
    if($r['mode']==='closed'&&($start<=$r['last_chat']+VP3_DDD_WAKE_V10||$claim<=$r['last_chat']+VP3_DDD_WAKE_V10))return;
    $proof['passes'][$d['pass']]=true;
    $proof['independent']=1+($proof['independent']??0);
}

function vp3_ddd_proof_summary_v13(array $r):array
{
    $p=$r['proof']??[];
    $due=$observed=$unknown=0;
    $rows=[];$execution=[];$timeline=[];
    foreach($p['attempts']??[] as $key=>$a){
        [$pass,$origin,$id,$claim,$start,$end,$committed]=$a;
        if(isset($p['detail'][$key])){
            [$job,$attempt]=explode('.',$key,2);
            $timeline[]=$p['detail'][$key]+['job'=>$job,'attempt'=>(int)$attempt,'role'=>$id,'origin'=>$origin,
                'cause'=>$a[8],'claimed_ms'=>$claim,'began_ms'=>$start,'ended'=>$end,'committed'=>$committed,
                'distinct'=>isset($a[9]),'matched'=>!empty($a[10])&&$origin!=='foreground'&&$end<$r['end']];
        }
        $x=&$execution[$id];
        $x??=['worker'=>0,'foreground'=>0,'uncommitted'=>0,'max_claim_to_start_ms'=>0];
        ++$x[$origin==='foreground'?'foreground':'worker'];
        if(!$committed)++$x['uncommitted'];
        $x['max_claim_to_start_ms']=max($x['max_claim_to_start_ms'],$start-$claim);
        unset($x);
    }
    foreach($r['expected']??[] as $role=>$entry){
        $status=$entry['state'];$seen=$r['service'][$role]??[];
        if($status==='due'){
            ++$due;
            if(($seen['changed']??0)+($seen['same']??0)+($seen['baseline']??0)>0){++$observed;$status='observed';}
            elseif($seen)$status='partial';
            else $status='unconfirmed';
        }
        if(in_array($status,['unknown','unconfirmed'],true))++$unknown;
        $rows[$role]=$status;
    }
    return ['due_at_start'=>$due,'observed'=>$observed,'unknown'=>$unknown,'roles'=>$rows,'by_role'=>$execution,
        'timeline'=>$timeline,'attempts'=>count($p['attempts']??[]),'commits'=>count($p['commits']??[]),
        'independent'=>$p['independent']??0,'passes'=>count($p['passes']??[]),
        'repeated'=>count($p['passes']??[])>=2&&empty($r['proof_gap'])&&empty($r['settings_changed'])];
}
