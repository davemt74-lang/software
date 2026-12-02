<?php
declare(strict_types=1);
require __DIR__.'/fixtures/github-retry-native-v1.php';

$f=rr_fixture();$pdo=$f['pdo'];$review=rr_review($f);
csg_check($review['ready']&&$review['proof']['failed_jobs'][0]['id']===201&&(int)$pdo->query('SELECT COUNT(*) FROM agent_github_retries_v1')->fetchColumn()===0&&$GLOBALS['rrWrites']===0,'review verifies exact run and jobs but creates no action receipt or external writer');
$frozen=$pdo->query('SELECT context_json FROM chat_messages')->fetchColumn();
$retry=rr_approve($f,$review);$id=$retry['id'];
csg_check($retry['state']==='submitted'&&$retry['accepted']&&$GLOBALS['rrWrites']===1,'one exact approved retry dispatches the fixed failed-jobs endpoint once');
csg_check(rr_approve($f,$review)['id']===$id&&$GLOBALS['rrWrites']===1,'replaying approval recovers the original receipt without another provider write');
$raw=vp3_github_retry_row_v1($pdo,1,$id);
csg_check(!str_contains($raw['proof_enc'],'Workflow')&&!str_contains(json_encode($retry),'ghu_')&&!str_contains(json_encode($retry),'PRIVATE_TRANSPORT_RESPONSE'),'retained proof is encrypted and public retry receipts exclude credentials and provider bodies');
rr_observe($f,2,'running');$public=vp3_github_retry_public_v1($pdo,$f['scope'],$id);
csg_check($public['state']==='running'&&$public['observed_attempt']===2,'ordinary verified watch observations follow the exact later attempt in the original receipt');
rr_observe($f,2,'success');
csg_check(vp3_github_retry_public_v1($pdo,$f['scope'],$id)['state']==='passed'&&$GLOBALS['rrWrites']===1,'a passing later run resolves the retry without further writes');
csg_check($frozen===$pdo->query('SELECT context_json FROM chat_messages')->fetchColumn()&&(int)$pdo->query('SELECT COUNT(*) FROM chat_messages')->fetchColumn()===1&&$GLOBALS['csgDispatches']===0,'retry controls preserve one original Chat message, frozen model context and zero inference');
csg_reject(fn()=>vp3_github_retry_public_v1($pdo,csg_scope(7,12),$id),'retry details cannot be read from another Chat');
$f=rr_fixture();$retry=rr_approve($f,rr_review($f));rr_observe($f,2,'cancelled');
csg_check(vp3_github_retry_public_v1($pdo,$f['scope'],$retry['id'])['state']==='cancelled','a canceled later attempt is reported distinctly from a failed or passing retry');

$f=rr_fixture();$review=rr_review($f);$GLOBALS['rrLost']=true;$retry=rr_approve($f,$review);$id=$retry['id'];
csg_check($retry['state']==='uncertain'&&!$retry['accepted']&&$GLOBALS['rrWrites']===1,'a lost response is durably uncertain rather than pretending the retry failed');
rr_approve($f,$review);vp3_github_retry_public_v1($pdo,$f['scope'],$id);rr_observe($f,1,'failure');
csg_check($GLOBALS['rrWrites']===1&&vp3_github_retry_public_v1($pdo,$f['scope'],$id)['state']==='uncertain','duplicate submission, reads and unchanged worker observations never redispatch an uncertain writer');
rr_observe($f,2,'failure');$public=vp3_github_retry_public_v1($pdo,$f['scope'],$id);
csg_check($public['state']==='failed'&&$public['reason']==='initiator_unverified'&&!$public['accepted'],'recovery observes a later attempt without claiming who initiated it');
$GLOBALS['rrLost']=false;$newReview=rr_review($f);$second=rr_approve($f,$newReview);
csg_check($second['id']!==$id&&$second['proof']['source_attempt']===2&&$GLOBALS['rrWrites']===2,'another failed attempt requires a new exact-source review and explicit approval');

foreach(['rrPush'=>false,'rrActions'=>'read','rrRun'=>['event'=>'pull_request_target'],'rrStatus'=>429,'rrJobs'=>['total_count'=>101,'jobs'=>[]]] as $key=>$value){
    $f=rr_fixture();$GLOBALS[$key]=$value;csg_reject(fn()=>rr_review($f),'review rejects missing permission, privileged trigger, rate limit or incomplete jobs: '.$key);
    csg_check($GLOBALS['rrWrites']===0&&(int)$pdo->query('SELECT COUNT(*) FROM agent_github_retries_v1')->fetchColumn()===0,'invalid review has no action receipt or side effect: '.$key);
}
$f=rr_fixture();$review=rr_review($f);$GLOBALS['csgHeads'][17]=str_repeat('9',40);
csg_reject(fn()=>rr_approve($f,$review),'changed PR head invalidates approved evidence before any receipt dispatch');
csg_check($GLOBALS['rrWrites']===0,'stale-head rejection performs no writer');
$f=rr_fixture();$review=rr_review($f);$GLOBALS['rrAttempt']=2;
csg_reject(fn()=>rr_approve($f,$review),'an intervening manual retry invalidates the source attempt');
$f=rr_fixture();$review=rr_review($f);$review['review_epoch']=time()-121;
csg_reject(fn()=>rr_approve($f,$review),'expired review cannot authorize a later retry');
$f=rr_fixture();$review=rr_review($f);$review['review_revision']=str_repeat('0',64);
csg_reject(fn()=>rr_approve($f,$review),'forged review cannot authorize a writer');
$f=rr_fixture();$review=rr_review($f);$reads=0;
$GLOBALS['rrHook']=static function($path)use(&$reads):void{if(str_ends_with($path,'/actions/runs/102')&&++$reads===2)$GLOBALS['rrAttempt']=2;};
$retry=rr_approve($f,$review);
csg_check($retry['state']==='superseded'&&$GLOBALS['rrWrites']===0,'a manual attempt change after receipt reservation is fenced immediately before dispatch');
$f=rr_fixture();$review=rr_review($f);$reads=0;
$GLOBALS['rrHook']=static function($path)use(&$reads):void{if(str_ends_with($path,'/actions/runs/102')&&++$reads===2)$GLOBALS['rrRun']=['conclusion'=>'success'];};
$retry=rr_approve($f,$review);
csg_check($retry['state']==='superseded'&&$GLOBALS['rrWrites']===0,'the final dispatch read must still verify a failed conclusion on the approved attempt');
$f=rr_fixture();$grant=vp3_github_grant_v1($pdo,$f['owner']);$policy=$grant['policy'];$policy['workflow_retry']=false;vp3_github_save_setting_v1($pdo,vp3_github_policy_key_v1(1),$policy);
csg_reject(fn()=>rr_review($f),'read and investigation permission alone cannot authorize reviewed retries');
$f=rr_fixture();$review=rr_review($f);$GLOBALS['rrRun']=['repository'=>['id'=>8]];
csg_reject(fn()=>rr_approve($f,$review),'a different repository run cannot satisfy the reviewed source');
$f=rr_fixture();$review=rr_review($f);$checks=0;
$current=static function()use(&$checks):void{if(++$checks>=4)throw new DomainException('Browser authority changed.',403);};
csg_reject(fn()=>rr_approve($f,$review,$current),'changed browser authority cannot authorize a late writer');
csg_check($GLOBALS['rrWrites']===0,'browser revocation is observed before external dispatch');
$f=rr_fixture();$review=rr_review($f);$GLOBALS['rrPostStatus']=429;$retry=rr_approve($f,$review);
$grant=vp3_github_grant_v1($pdo,$f['owner']);
csg_check($retry['state']==='rejected'&&vp3_github_watch_backoff_v1($pdo,1,$grant['stamp'])>=time()+290,'a rejected rate-limited POST pauses the shared credential budget');
rr_approve($f,$review);csg_check($GLOBALS['rrWrites']===1,'rejected POST remains a terminal original receipt on duplicate approval');
$policy=$grant['policy'];$policy['workflow_retry']=false;vp3_github_save_setting_v1($pdo,vp3_github_policy_key_v1(1),$policy);
csg_check(!vp3_github_retry_public_v1($pdo,$f['scope'],$retry['id'])['available'],'retry details withdraw after retry permission is revoked');
vp3_github_retries_install_v1($pdo);
csg_check((int)$pdo->query('SELECT COUNT(*) FROM agent_github_retries_v1')->fetchColumn()===1,'repeated explicit migration preserves existing action receipts');
try{vp3_github_retry_post_v1('/repos/davemt74-lang/software/pulls/17/merge','unused',1000);throw new RuntimeException('Unsafe retry endpoint accepted.');}
catch(LogicException){csg_check(true,'fixed write transport rejects non-retry endpoints before any network access');}
echo 'GITHUB_RETRY_NATIVE_V1=PASS '.($GLOBALS['csgChecks']??0).' checks; '.$pdo->getAttribute(PDO::ATTR_DRIVER_NAME).PHP_EOL;
