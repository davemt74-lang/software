<?php
declare(strict_types=1);
require_once __DIR__.'/github-dependencies-native-v1.php';
require_once __DIR__.'/../../includes/github-ci-insights-v1.php';
function ci_fixture():array
{
    $f=gd_fixture();vp3_github_ci_install_v1($f['pdo']);$GLOBALS['ciReads']=[];$GLOBALS['ciHook']=null;$GLOBALS['ciMode']='normal';$GLOBALS['ciPrReads']=0;
    $row=vp3_github_watch_row_v1($f['pdo'],1,$f['ids'][0]);$record=json_decode(ai_decrypt_secret($row['record_enc']),true);$record['workflows'][0]['attempt']=2;
    $f['pdo']->prepare('UPDATE agent_github_watches_v1 SET record_enc=?,evidence_revision=? WHERE id=?')->execute([ai_encrypt_secret(json_encode($record)),hash('sha256',json_encode($record)),$row['id']]);
    return $f;
}
function ci_meta(int $id,int $attempt=1):array
{
    $head=$id===101?str_repeat('d',40):csg_pr(17)['head']['sha'];$epoch=time()-3600+($id-100)*600+($attempt-1)*600;
    return ['id'=>$id,'run_attempt'=>$attempt,'workflow_id'=>3,'name'=>'Private CI <img onerror=alert(1)>','head_sha'=>$head,'event'=>($GLOBALS['ciMode']??'')==='push'?'push':'pull_request','head_branch'=>'feature/17',
        'repository'=>['id'=>7],'head_repository'=>['id'=>77],'pull_requests'=>[['number'=>17,'base'=>['repo'=>['id'=>7]]]],'created_at'=>gmdate('Y-m-d\TH:i:s\Z',$epoch),'run_started_at'=>gmdate('Y-m-d\TH:i:s\Z',$epoch+120),
        'status'=>'completed','conclusion'=>$attempt===2||$id===100?'success':'failure'];
}
function ci_jobs(int $id,int $attempt):array
{
    $meta=ci_meta($id,$attempt);$start=vp3_github_ci_epoch_v1($meta['run_started_at']);$job=['id'=>$id*100+$attempt,'run_id'=>$id,'run_attempt'=>$attempt,'head_sha'=>$meta['head_sha'],'name'=>'Native MySQL/browser <script>PRIVATE</script>',
        'status'=>'completed','conclusion'=>$meta['conclusion'],'created_at'=>$meta['created_at'],'started_at'=>$meta['run_started_at'],'completed_at'=>gmdate('Y-m-d\TH:i:s\Z',$start+600),'labels'=>['ubuntu-latest'],
        'runner_name'=>'PRIVATE_RUNNER_NAME','runner_group_name'=>'PRIVATE_GROUP','steps'=>[['name'=>'Install dependencies','status'=>'completed','conclusion'=>'success','started_at'=>$meta['run_started_at'],'completed_at'=>gmdate('Y-m-d\TH:i:s\Z',$start+180)],['name'=>'Native MySQL acceptance','conclusion'=>$meta['conclusion']]]];
    return ['total_count'=>1,'jobs'=>[$job]];
}
function ci_http(string $path,string $token,int $timeout):array
{
    if(db()->inTransaction())throw new LogicException('CI provider reads must release database locks.');$GLOBALS['ciReads'][]=$path;
    if(is_callable($GLOBALS['ciHook']??null))($GLOBALS['ciHook'])($path);
    if($GLOBALS['ciMode']==='rate'&&str_contains($path,'actions/runs'))return ['status'=>429,'headers'=>['retry-after'=>'600'],'body'=>['message'=>'PRIVATE_PROVIDER_BODY']];
    if($GLOBALS['ciMode']==='unauthorized'&&str_contains($path,'actions/runs'))return ['status'=>401,'headers'=>[],'body'=>['message'=>'PRIVATE_PROVIDER_BODY']];
    if($GLOBALS['ciMode']==='forbidden'&&str_contains($path,'actions/runs'))return ['status'=>403,'headers'=>[],'body'=>['message'=>'PRIVATE_PROVIDER_BODY']];
    $prefix='/repos/fixture/private-repo';
    if($path===$prefix.'/pulls/17'){$body=csg_pr(17);$body['head']['repo']=['id'=>77];$GLOBALS['ciPrReads']++;if($GLOBALS['ciMode']==='drift'&&$GLOBALS['ciPrReads']>1)$body['head']['sha']=str_repeat('c',40);}
    elseif($path===$prefix.'/actions/runs?per_page=30&page=1'||$path===$prefix.'/actions/workflows/3/runs?per_page=10&page=1'){$body=['total_count'=>3,'workflow_runs'=>[ci_meta(102,2),ci_meta(101),ci_meta(100)]];if($GLOBALS['ciMode']==='history_missing')$body=['total_count'=>0,'workflow_runs'=>[]];}
    elseif(preg_match('~/actions/runs/(10[012])(?:/attempts/([12]))?(/jobs\?per_page=100&page=1)?$~',$path,$m)){$id=(int)$m[1];$attempt=isset($m[2])&&$m[2]!==''?(int)$m[2]:($id===102?2:1);$body=isset($m[3])?ci_jobs($id,$attempt):ci_meta($id,$attempt);
        if($GLOBALS['ciMode']==='foreign'&&$id===101){$body['repository']['id']=99;}
        if($GLOBALS['ciMode']==='partial_jobs'&&isset($body['jobs']))$body['total_count']=101;
        if($GLOBALS['ciMode']==='bad_times'&&isset($body['jobs'])){$body['jobs'][0]['started_at']='invalid';$body['jobs'][0]['created_at']=null;}
    }else return csg_http($path,$token,$timeout);
    return ['status'=>200,'headers'=>['x-ratelimit-remaining'=>'4000'],'body'=>$body];
}
function ci_analyze(array $f,?string $rate=null,?callable $http=null):array
{
    $ctx=vp3_github_ci_source_v1($f['pdo'],$f['owner'],$f['ids'][0]);
    return vp3_github_ci_analyze_v1($f['pdo'],$f['owner'],$f['ids'][0],$ctx['watch']['revision'],$ctx['record']['head'],$ctx['record']['base_sha'],$rate,$http??'ci_http');
}
