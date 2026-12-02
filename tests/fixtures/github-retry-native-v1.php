<?php
declare(strict_types=1);
require_once __DIR__.'/github-repair-native-v1.php';
require_once __DIR__.'/../../includes/agent-github-retries-v1.php';

function rr_http(string $path,string $token,int $timeout):array
{
    if(db()->inTransaction())throw new LogicException('Retry provider reads must remain outside database locks.');
    if(is_callable($GLOBALS['rrHook']??null))($GLOBALS['rrHook'])($path);
    $head=csg_pr(17)['head']['sha'];$attempt=$GLOBALS['rrAttempt']??1;$prefix='/repos/davemt74-lang/software';
    if($path===$prefix)$body=['id'=>7,'full_name'=>'davemt74-lang/software','permissions'=>['push'=>$GLOBALS['rrPush']??true]];
    elseif(str_starts_with($path,'/user/installations?'))$body=['total_count'=>1,'installations'=>[['id'=>5,'permissions'=>['actions'=>$GLOBALS['rrActions']??'write']]]];
    elseif($path===$prefix.'/actions/runs/102')$body=array_replace_recursive(['id'=>102,'workflow_id'=>3,'name'=>'Workflow <img src=x onerror=alert(1)>','run_attempt'=>$attempt,'repository'=>['id'=>7],
        'head_sha'=>$head,'event'=>'pull_request','status'=>'completed','conclusion'=>'failure','pull_requests'=>[['number'=>17,'head'=>['sha'=>$head],'base'=>['sha'=>str_repeat('b',40)]]]],$GLOBALS['rrRun']??[]);
    elseif(preg_match('~/actions/runs/102/attempts/([0-9]+)/jobs\?~',$path,$m))$body=$GLOBALS['rrJobs']??['total_count'=>1,'jobs'=>[['id'=>200+(int)$m[1],'run_id'=>102,'head_sha'=>$head,'run_attempt'=>(int)$m[1],'status'=>'completed','conclusion'=>'failure']]];
    else {
        $response=gr_http($path,$token,$timeout);
        if(str_contains($path,'/actions/runs?'))foreach($response['body']['workflow_runs'] as &$run)$run['run_attempt']=$attempt;
        return $response;
    }
    $GLOBALS['csgHttpReads'][]=['path'=>$path,'timeout'=>$timeout];
    if(($GLOBALS['rrStatus']??200)!==200)return ['status'=>$GLOBALS['rrStatus'],'headers'=>['retry-after'=>'300'],'body'=>['message'=>'PRIVATE_PROVIDER_ERROR']];
    return ['status'=>200,'headers'=>[],'body'=>$body];
}
function rr_post(string $path,string $token,int $timeout):array
{
    if(db()->inTransaction()||!str_starts_with($token,'ghu_')||$path!=='/repos/davemt74-lang/software/actions/runs/102/rerun-failed-jobs'||$timeout>4500)throw new LogicException('Invalid retry dispatch boundary.');
    $GLOBALS['rrWrites']++;
    if($GLOBALS['rrLost']??false)throw new RuntimeException('PRIVATE_TRANSPORT_RESPONSE');
    return ['status'=>$GLOBALS['rrPostStatus']??201,'headers'=>['retry-after'=>'300']];
}
function rr_fixture():array
{
    foreach(['rrHook','rrRun','rrJobs','rrStatus','rrLost','rrPostStatus','rrPush','rrActions'] as $key)unset($GLOBALS[$key]);$GLOBALS['rrWrites']=0;$GLOBALS['rrAttempt']=1;
    $f=gr_fixture();$pdo=$f['pdo'];vp3_github_retries_install_v1($pdo);$pdo->exec('DELETE FROM agent_github_retries_v1');
    $grant=vp3_github_grant_v1($pdo,$f['owner']);$policy=$grant['policy'];$policy['workflow_retry']=true;
    vp3_github_save_setting_v1($pdo,vp3_github_policy_key_v1(1),$policy);
    return $f;
}
function rr_review(array $f):array{return vp3_github_retry_review_v1($f['pdo'],$f['scope'],$f['watch']['id'],102,'rr_http');}
function rr_approve(array $f,array $review,?callable $current=null):array
{return vp3_github_retry_approve_v1($f['pdo'],$f['scope'],$f['watch']['id'],102,$review['review_epoch'],$review['review_revision'],'rr_http','rr_post',$current);}
function rr_observe(array $f,int $attempt,string $state='running'):void
{
    $GLOBALS['rrAttempt']=$attempt;$pdo=$f['pdo'];$watch=vp3_github_watch_row_v1($pdo,1,$f['watch']['id']);$grant=vp3_github_grant_v1($pdo,$f['owner']);
    $record=vp3_github_watch_public_v1($pdo,$watch,$grant,time())['record'];$record['workflows'][0]['attempt']=$attempt;$record['workflows'][0]['state']=$state;
    $record['workflows'][0]['conclusion']=in_array($state,['running','queued'],true)?null:$state;
    section12_owner_transaction($pdo,1,static function()use($pdo,$f,$record):void{
        $pdo->prepare('UPDATE agent_github_watches_v1 SET record_enc=?,last_success_epoch=? WHERE id=?')->execute([ai_encrypt_secret(json_encode($record,JSON_THROW_ON_ERROR)),time(),$f['watch']['id']]);
        vp3_github_retry_observe_v1($pdo,1,$f['watch']['id'],$record);
    });
}
