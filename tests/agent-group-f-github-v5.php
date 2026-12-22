<?php
declare(strict_types=1);

require __DIR__.'/fixtures/agent-development-github-v1.php';
require_once dirname(__DIR__).'/includes/agent-github-watches-v1.php';
require_once dirname(__DIR__).'/includes/agent-specialist-delivery-v5.php';

$pdo=pr_fixture_connect();pr_fixture_seed($pdo);vp3_github_watches_install_v1($pdo);
$user=['id'=>3];$scope=['user'=>$user,'agent_id'=>0,'conversation_id'=>11];
$repo=1357596172;$now=time();$cases=0;$requests=0;
function github_review_check(bool $ok,string $why):void
{
    if(!$ok)throw new RuntimeException($why);
    ++$GLOBALS['cases'];echo "PASS $why\n";
}
$state=pr_fixture_github_grant($pdo,$user);
$policy=['revision'=>$state['revision'],'repositories'=>[$repo],'updates'=>true,'agent_read'=>true,'code_read'=>false];
$state=vp3_github_policy_save_v1($pdo,$user,$policy,'vp3_dev_pr_http_v1');
$watch=vp3_github_watch_create_v1($pdo,$user,$repo,1008,'vp3_dev_pr_http_v1',$now,$state['revision']);
$read=static function()use($pdo,$scope){return vp3_delivery_github_v5($pdo,$scope,0)[1];};
$one=static function()use($read){
    $rows=$read();
    if(count($rows)!==1)throw new RuntimeException('Expected exactly one current watch.');
    return reset($rows);
};
github_review_check($one()['observed']==='awaiting_first_observation','a watch with no observation cannot stand in for a tested revision');
$observe=static function(string $result,string $head='a',string $base='b',bool $missing=false)use($pdo,$watch,$one,&$requests){
    $pdo->prepare('UPDATE agent_github_watches_v1 SET next_due_epoch=0 WHERE id=?')->execute([$watch['id']]);
    $transport=static function(string $path,string $token,int $timeout)use($result,$head,$base,$missing,&$requests){
        ++$requests;$response=vp3_dev_pr_http_v1($path,$token,$timeout);
        $body=&$response['body'];
        if(isset($body['head'])){
            $body['head']['sha']=str_repeat($head,40);$body['base']['sha']=str_repeat($base,40);
            $body['title']='PRIVATE REVIEW TITLE';
        }
        if($result!=='running'){
            if(isset($body['check_runs']))foreach($body['check_runs'] as $idx=>&$job){
                $job['status']='completed';$job['conclusion']=$idx===0?$result:'success';
                if($missing&&$idx===0)$job['name']='A different job';
            }
            if(isset($body['workflow_runs']))foreach($body['workflow_runs'] as &$workflow){
                $workflow['status']='completed';$workflow['conclusion']='success';
            }
        }
        return $response;
    };
    $tick=vp3_github_watch_tick_v1($pdo,time(),$transport);
    if($tick['updated']!==1)throw new RuntimeException('Watch fixture did not publish an observation.');
    return $one();
};
$first=$observe('failure');$again=$observe('failure');$reads=$requests;
github_review_check($first===$again&&$first['failed_checks']===1&&$first['observed']==='failure'
    &&$one()===$first&&$reads===$requests&&!str_contains(json_encode($first),'PRIVATE REVIEW TITLE'),
    'one failed check on a watched revision is stable across worker and review retries without exposing repository content');
$changed=$observe('success','c');
github_review_check($changed['comparison']==='different_revision_unresolved'&&$changed['case_ref']!==$first['case_ref'],
    'green checks on another head do not settle the old failure');
$sample=['route'=>'chat.php','method'=>'GET','trace'=>'0123456789abcdef','at'=>time(),'ms'=>122701,'session'=>75000,'setup'=>122584];
$timings=vp3_delivery_timings_v5([$sample,$sample,array_replace($sample,['ms'=>390,'trace'=>'aaaaaaaaaaaaaaaa'])]);
$timing=reset($timings);
github_review_check(count($timings)===1&&!$timing['repeated']&&$timing['phases']===['to_session_ms'=>75000,
    'after_session_to_startup_ms'=>47584,'after_startup_ms'=>117]&&$timing['queue_ms']===null&&$timing['deployed_revision']===null
    &&!str_contains(json_encode($timing),$sample['trace']),'the same trace is counted once and cumulative startup is separated from page work');
$diagnosis=vp3_delivery_verification_v5([$changed,$timing]);
github_review_check($changed['original_head']===$first['head']&&!$diagnosis['release_authorized']
    &&$diagnosis['deployed_outcome']==='unverified'&&in_array('verify_original_head_base_and_jobs',$diagnosis['open_verification'],true)
    &&in_array('measure_browser_queue_separately',$diagnosis['open_verification'],true)
    &&$diagnosis['observed']===['passed','measured_server_delay'],
    'OB1 keeps verification open with a green result on a different head, no screenshot and a separate server delay');
$incomplete=vp3_delivery_timings_v5([array_replace($sample,['setup'=>0])]);
github_review_check(!reset($incomplete)['phases']&&!vp3_delivery_timings_v5([array_replace($sample,['method'=>'POST'])]),
    'no invented startup breakdown without the required stages or the matching type of request');
github_review_check($observe('success','a','d')['comparison']==='different_revision_unresolved','a new base is a different test');
github_review_check($observe('success','a','b',true)['comparison']==='same_revision_unresolved','a replacement job cannot verify the failed check');
$fixed=$observe('success');
github_review_check($fixed['comparison']==='same_checks_passed'&&!isset($fixed['merge'])&&!isset($fixed['tool']),
    'matching tests on the original head and base prove recovery without granting a merge');
github_review_check($observe('success','c')['comparison']==='no_comparison','moving on after confirmed recovery does not reopen the old fault');
$running=$observe('running');
$key=vp3_github_cache_key_v1(3,$repo,1008);
$cache=vp3_github_setting_v1($pdo,$key);
$cache['comparison']['since']=time()-901;
vp3_github_save_setting_v1($pdo,$key,$cache);
github_review_check(!$running['unchanged_pending_15m']&&$one()['unchanged_pending_15m'],'unchanged pending checks cross a review threshold without becoming a failed check');
$pdo->exec('UPDATE agent_github_watches_v1 SET last_success_epoch=last_success_epoch-400');
github_review_check($one()['observed']==='snapshot_unavailable'&&!isset($one()['head']),'stale watch evidence is replaced with a health observation');
$observe('failure');
$policy['revision']=$state['revision'];$policy['agent_read']=false;
vp3_github_policy_save_v1($pdo,$user,$policy,'vp3_dev_pr_http_v1');
github_review_check(!$read(),'revoked Agent access withdraws the current finding despite a saved observation');
echo "GROUP_F_GITHUB_V5=PASS ($cases cases)\n";
