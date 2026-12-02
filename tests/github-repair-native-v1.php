<?php
declare(strict_types=1);
require __DIR__.'/fixtures/chat-sources-github-native-v1.php';
require __DIR__.'/../includes/agent-github-repairs-v1.php';
require __DIR__.'/../includes/agent-github-repair-publication-v1.php';

function gr_http(string $path,string $token,int $timeout):array
{
    if(isset($GLOBALS['grPublishedPr'])){
        $pr=$GLOBALS['grPublishedPr'];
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

$f=gr_fixture();$pdo=$f['pdo'];$scope=$f['scope'];$watch=$f['watch'];$before=count($GLOBALS['csgHttpReads']);
$review=vp3_github_repair_review_v1($pdo,$scope,$watch['id']);
csg_check($review['ready']&&$review['evidence']['failed_jobs'][0]['job_id']===201&&count($GLOBALS['csgHttpReads'])===$before,'repair review is a useful structured local read with no provider or model dispatch');
csg_reject(fn()=>vp3_github_repair_review_v1($pdo,csg_scope(7,12),$watch['id']),'repair assignment cannot move a watch to an unrelated private Chat');
$assigned=vp3_github_repair_assign_v1($pdo,$scope,$watch['id'],$review['review_revision'],'gr_http');$id=$assigned['id'];
$row=vp3_dev_row_v1($pdo,1,$id);$saved=vp3_github_repair_row_v1($pdo,1,$id);
csg_check($assigned['state']==='queued'&&$row['base_sha']===$review['evidence']['head_sha']&&$row['base_sha']!==vp3_dev_base_sha_v1(),'reviewed assignment uses the existing durable queue pinned to the failed PR rather than the deployed base');
csg_check(!str_contains($saved['evidence_enc'],'src/app.php')&&!str_contains(json_encode($assigned),'PRIVATE_RAW_LOG')&&!str_contains(json_encode($assigned),'PRIVATE_ANNOTATION'),'assignment evidence is encrypted at rest and excludes raw log or annotation text');
$again=vp3_github_repair_assign_v1($pdo,$scope,$watch['id'],$review['review_revision'],'gr_http');
csg_check($again['id']===$id&&(int)$pdo->query('SELECT COUNT(*) FROM agent_development_revisions_v1')->fetchColumn()===1,'identical reviewed assignment cannot create a duplicate native coding job');
$job=vp3_dev_claim_v1($pdo,'gr_http');
csg_check($job['id']===$id&&$job['github_assignment']['head_sha']===$row['base_sha']&&$job['github_assignment']['authority']['publish']===false,'native runner receives the full bounded assignment without publication authority');
csg_check(vp3_github_repair_public_v1($pdo,$scope,$id)['state']==='investigating'&&vp3_dev_claim_v1($pdo,'gr_http')===null,'one durable lease owns the investigation and duplicate runner claims do not start work');
vp3_dev_progress_v1($pdo,$id,$job['lease'],'working');vp3_dev_progress_v1($pdo,$id,$job['lease'],'testing');
csg_check(vp3_github_repair_public_v1($pdo,$scope,$id)['state']==='testing','native runner progress reaches the exact original assignment');
csg_reject(fn()=>vp3_dev_progress_v1($pdo,$id,$job['lease'],'working'),'late older progress cannot replace testing');
$head=str_repeat('e',40);$digest=str_repeat('f',64);
$result=['head_sha'=>$head,'artifact_sha'=>$digest,'preview_url'=>vp3_dev_preview_origin_v1().'/revisions/'.$head.'/',
    'summary'=>'Fixture repair verified.','checks'=>['Recorded failing job reproduced with fixture data.','Regression passed.'],'bundle_sha'=>str_repeat('8',64)];
vp3_dev_finish_v1($pdo,$id,$job['lease'],$result,'gr_http');
$candidate=vp3_github_repair_public_v1($pdo,$scope,$id);
csg_check($candidate['state']==='awaiting_approval'&&vp3_dev_stage_current_v1($candidate['native_revision'])&&!$candidate['publication_approved'],'verified native candidate returns to the originating assignment for review without publication');
vp3_dev_approve_v1($pdo,$f['owner'],$id,$head,$digest,'gr_http');
csg_check(vp3_github_repair_public_v1($pdo,$scope,$id)['state']==='approved'&&!vp3_github_repair_public_v1($pdo,$scope,$id)['merge_authorized'],'the existing exact candidate approval remains separate from merge authority');
csg_check(vp3_github_repair_publication_claim_v1($pdo,'gr_http')===null,'ordinary stage approval cannot create a publication lease');
putenv('VP3_AGENT_DEVELOPMENT_GITHUB_PUBLICATION=1');
$publication=vp3_github_repair_publication_review_v1($pdo,$scope,$id);
csg_check($publication['ready']&&!$publication['assignment']['publication_approved'],'publication requires a separate exact-candidate review even when the native stage is approved');
csg_reject(fn()=>vp3_github_repair_publication_approve_v1($pdo,$scope,$id,str_repeat('0',64),'gr_http'),'a stale publication review cannot authorize a writer');
vp3_github_repair_publication_approve_v1($pdo,$scope,$id,$publication['review_revision'],'gr_http');
$publish=vp3_github_repair_publication_claim_v1($pdo,'gr_http');
csg_check($publish['id']===$id&&$publish['head_sha']===$head&&$publish['bundle_sha']===str_repeat('8',64)
    &&$publish['github_account_id']===1234&&$publish['base_sha']===$row['base_sha'],'publication reuses the native queue lease and pins the exact GitHub account source candidate artifact and retained bundle');
csg_check(vp3_github_repair_publication_claim_v1($pdo,'gr_http')===null,'a second publisher cannot claim an in-flight approved candidate');
vp3_github_repair_publication_current_v1($pdo,$id,$publish['lease'],'gr_http');
$GLOBALS['grPublishedPr']=['number'=>99,'head'=>['sha'=>$head,'ref'=>'vp3-repair/'.$id,'repo'=>['id'=>7]],
    'base'=>['ref'=>'feature/17','repo'=>['id'=>7]],'user'=>['id'=>1234],'state'=>'open','merged'=>false];
csg_reject(fn()=>vp3_github_repair_publication_finish_v1($pdo,$id,$publish['lease'],98,'gr_http'),'an unrelated PR cannot satisfy the publication receipt');
vp3_github_repair_publication_uncertain_v1($pdo,$id,$publish['lease']);
csg_check(vp3_github_repair_public_v1($pdo,$scope,$id)['state']==='uncertain'&&vp3_github_repair_publication_claim_v1($pdo,'gr_http')===null,'an uncertain publication never automatically redispatches a writer');
$recovered=vp3_github_repair_publication_recover_v1($pdo,$scope,$id,'gr_http');
csg_check($recovered['confirmed']&&$recovered['assignment']['state']==='published'&&$recovered['assignment']['repair_number']===99
    &&vp3_dev_row_v1($pdo,1,$id)['status']==='published','read-only recovery verifies the actual PR account branch and exact commit and returns the receipt to the original assignment');
csg_check((int)$pdo->query('SELECT COUNT(*) FROM agent_development_revisions_v1')->fetchColumn()===1&&$GLOBALS['csgDispatches']===0,'publication recovery creates no second coding job or inference');
putenv('VP3_AGENT_DEVELOPMENT_GITHUB_PUBLICATION');

$f=gr_fixture();$scope=$f['scope'];$review=vp3_github_repair_review_v1($pdo,$scope,$f['watch']['id']);
$assigned=vp3_github_repair_assign_v1($pdo,$scope,$f['watch']['id'],$review['review_revision'],'gr_http');$id=$assigned['id'];
$GLOBALS['csgHeads'][17]=str_repeat('9',40);
csg_check(vp3_dev_claim_v1($pdo,'gr_http')===null&&vp3_dev_row_v1($pdo,1,$id)['status']==='cancelled'
    &&vp3_github_repair_row_v1($pdo,1,$id)['state']==='superseded','a changed source head cancels the queued obsolete repair before a coding lease exists');

echo 'GITHUB_REPAIR_NATIVE_V1=PASS '.($GLOBALS['csgChecks']??0).' checks; '.$pdo->getAttribute(PDO::ATTR_DRIVER_NAME).PHP_EOL;
