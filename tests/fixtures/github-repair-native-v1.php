<?php
declare(strict_types=1);
require_once __DIR__.'/chat-sources-github-native-v1.php';
require_once __DIR__.'/../../includes/agent-github-repairs-v1.php';
require_once __DIR__.'/../../includes/agent-github-repair-publication-v1.php';

function gr_http(string $path,string $token,int $timeout):array
{
    if(str_contains($path,'/pulls?')&&str_contains($path,'head=')&&!isset($GLOBALS['grPublishedPr']))return ['status'=>200,'headers'=>[],'body'=>[]];
    if(isset($GLOBALS['grPublishedPr'])){
        $pr=array_replace_recursive(csg_pr((int)$GLOBALS['grPublishedPr']['number']),$GLOBALS['grPublishedPr']);
        $pr['html_url']='https://github.com/davemt74-lang/software/pull/'.$pr['number'];
        if($path==='/repos/davemt74-lang/software/pulls/'.$pr['number'])return ['status'=>200,'headers'=>[],'body'=>$pr];
        if(str_contains($path,'/pulls?')&&str_contains($path,'head='))return ['status'=>200,'headers'=>[],'body'=>[$pr]];
    }
    static $head='';
    if(preg_match('~/pulls/([0-9]+)$~',$path,$match))$head=csg_pr((int)$match[1])['head']['sha'];
    $base='/repos/davemt74-lang/software';
    $body=match($path){
        $base.'/actions/runs/102/attempts/1'=>['id'=>102,'head_sha'=>$head,'run_attempt'=>1,'repository'=>['id'=>7],'status'=>'completed','conclusion'=>'failure'],
        $base.'/actions/runs/102/attempts/1/jobs?per_page=100&page=1'=>['total_count'=>1,'jobs'=>[['id'=>201,'run_id'=>102,'head_sha'=>$head,'run_attempt'=>1,'status'=>'completed','conclusion'=>'failure','check_run_url'=>'https://api.github.com'.$base.'/check-runs/301']]],
        $base.'/actions/jobs/201/logs'=>vp3_github_investigation_log_sample_v1('##[error] SyntaxError: PRIVATE_RAW_LOG',false),
        $base.'/check-runs/301'=>['id'=>301,'head_sha'=>$head,'output'=>['annotations_count'=>1]],
        $base.'/check-runs/301/annotations?per_page=30&page=1'=>[['annotation_level'=>'failure','message'=>'syntax error PRIVATE_ANNOTATION','path'=>'src/app.php']],
        $base.'/pulls/17/files?per_page=100&page=1'=>[['filename'=>'src/app.php']],
        default=>null,
    };
    if($body!==null)return ['status'=>200,'headers'=>['x-ratelimit-remaining'=>'4990'],'body'=>$body];
    $response=csg_http(str_replace($base,'/repos/fixture/private-repo',$path),$token,$timeout);
    $response['body']=json_decode(str_replace('fixture/private-repo','davemt74-lang/software',json_encode($response['body'],JSON_THROW_ON_ERROR|JSON_UNESCAPED_SLASHES)),true,32,JSON_THROW_ON_ERROR);
    return $response;
}

function gr_fixture():array
{
    unset($GLOBALS['grPublishedPr']);
    $f=csg_fixture(true);$pdo=$f['pdo'];vp3_dev_install_v1($pdo);vp3_github_repairs_install_v1($pdo);csg_load_groups();
    $pdo->exec("UPDATE users SET role='admin' WHERE id=1");$owner=csg_user();$scope=csg_scope();
    $grant=vp3_github_policy_save_v1($pdo,$owner,['revision'=>$f['github_revision'],'repositories'=>[7],'updates'=>true,'agent_read'=>true,'code_read'=>true,'investigation_read'=>true],'gr_http');
    putenv('VP3_AGENT_DEVELOPMENT_BASE_SHA='.str_repeat('d',40));putenv('VP3_AGENT_DEVELOPMENT_RUNNER_TOKEN='.str_repeat('t',48));putenv('VP3_AGENT_DEVELOPMENT_PREVIEW_ORIGIN=https://isolated-stage.example.net');
    vp3_dev_set_mode_v1($pdo,$owner,'code_stage',0);
    $list=vp3_chat_sources_github_list_v1($pdo,$scope,7,'',null,'gr_http');
    $source=vp3_chat_sources_review_v1($pdo,$scope,[['ref'=>$list['items'][0]['ref'],'review_ids'=>[]]],'gr_http');
    $input=csg_watch_input($source,$scope);$created=vp3_chat_github_watch_create_v1($pdo,$scope,$input,'gr_http');
    $watch=$created['group']['members'][0]['watch'];$GLOBALS['csgPrStates'][17]='failure';
    vp3_github_watch_tick_v1($pdo,null,'gr_http');
    return ['pdo'=>$pdo,'scope'=>$scope,'owner'=>$owner,'grant'=>$grant,'watch'=>$watch,'group'=>$created['group']];
}

