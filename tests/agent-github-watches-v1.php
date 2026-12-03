<?php
declare(strict_types=1);
require __DIR__.'/fixtures/agent-development-github-v1.php';
require_once dirname(__DIR__).'/includes/agent-github-watches-v1.php';
$pdo=pr_fixture_connect();pr_fixture_seed($pdo);$checks=0;$now=time();$owner=['id'=>3];$repository=1357596172;
function gw_check(bool $ok,string $why):void{if(!$ok)throw new RuntimeException($why);$GLOBALS['checks']++;}
function gw_reject(callable $work,int $status,string $why):void{try{$work();}catch(DomainException $e){gw_check((int)$e->getCode()===$status,$why.' ('.$e->getCode().')');return;}throw new RuntimeException($why.' was accepted');}
function gw_enable(PDO $pdo,array $owner):array
{
    $state=pr_fixture_github_grant($pdo,$owner);
    return vp3_github_policy_save_v1($pdo,$owner,['revision'=>$state['revision'],'repositories'=>[1357596172],'updates'=>true,'agent_read'=>false,'code_read'=>false],'vp3_dev_pr_http_v1');
}
function gw_http(string $path,string $token,int $timeout):array
{
    $response=vp3_dev_pr_http_v1($path,$token,$timeout);$state=$GLOBALS['gw_source_state']??'running';
    if(in_array($state,['passed','failure'],true)){
        if(isset($response['body']['check_runs']))foreach($response['body']['check_runs'] as &$row){$row['status']='completed';$row['conclusion']=$state==='passed'?'success':'failure';}unset($row);
        if(isset($response['body']['workflow_runs']))foreach($response['body']['workflow_runs'] as &$row){$row['status']='completed';$row['conclusion']=$state==='passed'?'success':'failure';}unset($row);
    }
    if($state==='merged'&&preg_match('~/pulls/\d+$~',$path)){$response['body']['merged']=true;$response['body']['state']='closed';}
    return $response;
}
function gw_find(PDO $pdo,array $owner,string $id,int $now):array
{
    foreach(vp3_github_watches_state_v1($pdo,$owner,$now)['watches'] as $watch)if($watch['id']===$id)return $watch;throw new RuntimeException('Missing watch');
}
$initial=vp3_github_watches_state_v1($pdo,$owner,$now);
gw_check(!$initial['available']&&$initial['health']['state']==='unavailable','Missing upgrade is explicit and never installs from a read');
gw_reject(fn()=>vp3_github_watch_create_v1($pdo,$owner,$repository,1008,'gw_http',$now),503,'Creation requires Database Upgrade');
vp3_github_watches_install_v1($pdo);vp3_github_watches_install_v1($pdo);
gw_check(vp3_github_watches_ready_v1($pdo),'Upgrade can run twice safely');
$state=pr_fixture_github_grant($pdo,$owner);
gw_reject(fn()=>vp3_github_watch_create_v1($pdo,$owner,$repository,1008,'gw_http',$now),403,'Read connection alone does not grant background updates');
$state=vp3_github_policy_save_v1($pdo,$owner,['revision'=>$state['revision'],'repositories'=>[$repository],'updates'=>true,'agent_read'=>false,'code_read'=>false],'gw_http');
gw_reject(fn()=>vp3_github_watch_create_v1($pdo,$owner,99,1008,'gw_http',$now),403,'A watch requires the numeric selected repository');
gw_reject(fn()=>vp3_github_watch_create_v1($pdo,$owner,$repository,0,'gw_http',$now),422,'Invalid PR numbers are rejected');
gw_reject(fn()=>vp3_github_watch_create_v1($pdo,$owner,$repository,1008,'gw_http',$now,str_repeat('0',32)),409,'Stale connection revision is rejected before creation');
$watch=vp3_github_watch_create_v1($pdo,$owner,$repository,1008,'gw_http',$now,$state['revision']);
gw_check($watch['status']==='active'&&$watch['record']===null&&$watch['health']['state']==='unobserved','A saved watch waits for a real server heartbeat');
gw_check(preg_match('/\A[a-f0-9]{32}\z/',$watch['id'])===1&&$watch['repository']==='davemt74-lang/software','Watch identity is opaque and repository comes from the permitted policy');
$same=vp3_github_watch_create_v1($pdo,$owner,$repository,1008,'gw_http',$now,$state['revision']);
gw_check($same['id']===$watch['id']&&$same['revision']===$watch['revision'],'Repeated creation returns the same saved watch');
$other=gw_enable($pdo,['id'=>1]);gw_check(vp3_github_watches_state_v1($pdo,['id'=>1],$now)['watches']===[],'A second owner sees no private watches');
gw_reject(fn()=>vp3_github_watch_control_v1($pdo,['id'=>1],$watch['id'],$watch['revision'],'stop',$now),404,'A second owner cannot control this watch');
$preview=vp3_github_watch_preview_v1($pdo,$now);
gw_check($preview['due']===1&&$preview['read_only']&&$preview['health']['last_tick_epoch']===0,'Preview is read-only and does not imply a running worker');
$_SERVER['HTTP_X_TEST_PARTICIPANT']='1';gw_reject(fn()=>vp3_github_watches_state_v1($pdo,$owner,$now),403,'Connected participants cannot see private watches');unset($_SERVER['HTTP_X_TEST_PARTICIPANT']);
$tick=vp3_github_watch_tick_v1($pdo,$now,'gw_http');$observed=gw_find($pdo,$owner,$watch['id'],$now);
gw_check($tick['updated']===1&&$observed['record']['state']==='running','A server tick observes the PR without a browser session');
gw_check($observed['last_success_epoch']===$now&&$observed['next_due_epoch']===$now+120,'Successful work saves a durable reconciliation schedule');
gw_check($observed['health']['state']==='healthy','Recent worker heartbeat and source observation are healthy');
gw_check(vp3_github_events_v1($pdo,$owner)===[],'The first server observation establishes a quiet baseline');
$stored=vp3_github_watch_row_v1($pdo,3,$watch['id']);
gw_check(!str_contains($stored['record_enc'],'Recover Chat')&&str_contains(ai_decrypt_secret($stored['record_enc']),'Recover Chat'),'Durable private PR content is encrypted');
gw_check(!str_contains(json_encode(vp3_github_watches_state_v1($pdo,$owner,$now)),'ghu_'),'Public watch state exposes no provider credential');
gw_check(vp3_github_watch_tick_v1($pdo,$now+30,'gw_http')['claimed']===0,'An early cron tick does not repeat the source read');
gw_check(gw_find($pdo,$owner,$watch['id'],$now+211)['health']['state']==='delayed','A stopped cron expires health even when the saved PR previously passed');
$evidence=$stored['evidence_revision'];$ctx=vp3_github_repo_access_v1($pdo,$owner,$repository,false,'gw_http');$record=vp3_github_fetch_pr_v1($ctx,1008);$record['observed_at']='2099-01-01T00:00:00Z';$record['observed_epoch']++;
$claimed=vp3_github_watch_claim_v1($pdo,['id'=>$watch['id'],'owner_user_id'=>3],$now+120);
gw_check(vp3_github_watch_complete_v1($pdo,$claimed,$ctx,$record,$now+120),'A verified claim can commit its observation');
gw_check(vp3_github_watch_row_v1($pdo,3,$watch['id'])['evidence_revision']===$evidence,'Observation timestamps do not manufacture a new evidence revision');
$GLOBALS['gw_source_state']='passed';vp3_github_watch_tick_v1($pdo,$now+240,'gw_http');$events=vp3_github_events_v1($pdo,$owner);
gw_check(count($events)===1&&$events[0]['state']==='passed','A verified transition records the checks-passed milestone');
vp3_github_watch_tick_v1($pdo,$now+360,'gw_http');gw_check(count(vp3_github_events_v1($pdo,$owner))===1,'Unchanged reconciliation does not repeat the milestone');
gw_check($events[0]['chat_message']===null,'Missing Chat authorization is not represented as delivered');
$paused=vp3_github_watch_control_v1($pdo,$owner,$watch['id'],$watch['revision'],'pause',$now+365);
gw_check($paused['status']==='paused'&&$paused['revision']!==$watch['revision'],'Pause changes the owner control revision');
gw_reject(fn()=>vp3_github_watch_control_v1($pdo,$owner,$watch['id'],$watch['revision'],'resume',$now+365),409,'A stale control cannot overwrite pause');
gw_check(vp3_github_watch_tick_v1($pdo,$now+500,'gw_http')['claimed']===0,'Paused watches are excluded from server work');
gw_check(vp3_github_watch_create_v1($pdo,$owner,$repository,1008,'gw_http',$now+500)['status']==='paused','Retried creation does not resume a paused watch');
$active=vp3_github_watch_control_v1($pdo,$owner,$watch['id'],$paused['revision'],'resume',$now+501,$state['revision']);
gw_check($active['status']==='active'&&$active['next_due_epoch']===$now+501,'Explicit resume makes the watch due');
gw_reject(fn()=>vp3_github_watch_control_v1($pdo,$owner,$watch['id'],$active['revision'],'remove',$now+501),409,'An active watch cannot be silently forgotten');
$stopped=vp3_github_watch_control_v1($pdo,$owner,$watch['id'],$active['revision'],'stop',$now+502);
gw_check($stopped['status']==='stopped'&&$stopped['next_due_epoch']===0,'Stop removes the next scheduled check');
$removed=vp3_github_watch_control_v1($pdo,$owner,$watch['id'],$stopped['revision'],'remove',$now+503);
gw_check($removed['removed']&&vp3_github_watch_row_v1($pdo,3,$watch['id'])===null,'Stopped watch can be removed without changing GitHub or Chat history');
gw_check(count(vp3_github_events_v1($pdo,$owner))===1,'Removing the saved watch preserves prior milestone history');
$watch=vp3_github_watch_create_v1($pdo,$owner,$repository,1008,'gw_http',$now+510);
for($i=1;$i<50;$i++)vp3_github_watch_create_v1($pdo,$owner,$repository,2000+$i,'gw_http',$now+510);
gw_reject(fn()=>vp3_github_watch_create_v1($pdo,$owner,$repository,5000,'gw_http',$now+510),422,'An owner can save at most 50 watches');
$stopped=vp3_github_watch_control_v1($pdo,$owner,$watch['id'],$watch['revision'],'stop',$now+511);vp3_github_watch_control_v1($pdo,$owner,$watch['id'],$stopped['revision'],'remove',$now+512);
$replacement=vp3_github_watch_create_v1($pdo,$owner,$repository,5000,'gw_http',$now+513);
gw_check($replacement['status']==='active'&&count(vp3_github_watches_state_v1($pdo,$owner,$now+513)['watches'])===50,'Removing an old stopped watch frees capacity');
$policy=vp3_github_state_v1($pdo,$owner);$policy=vp3_github_policy_save_v1($pdo,$owner,['revision'=>$policy['revision'],'repositories'=>[$repository],'updates'=>true,'agent_read'=>false,'code_read'=>true],'gw_http');
$redacted=gw_find($pdo,$owner,$replacement['id'],$now+514);
gw_check(!$redacted['access_current']&&$redacted['record']===null&&$redacted['repository']===''&&$redacted['status']==='blocked','A changed grant immediately redacts old evidence before the worker runs');
gw_check(vp3_github_watch_wake_v1($pdo,5,$repository,null,$now+514)===0,'Webhook wake cannot revive watches under an obsolete grant');
vp3_github_watch_tick_v1($pdo,$now+514,'gw_http');$blocked=gw_find($pdo,$owner,$replacement['id'],$now+514);
gw_check($blocked['status']==='blocked','Worker suspends obsolete grants without fetching provider evidence');
$resumed=vp3_github_watch_control_v1($pdo,$owner,$replacement['id'],$blocked['revision'],'resume',$now+515,$policy['revision']);
gw_check($resumed['access_current']&&$resumed['status']==='active'&&$resumed['record']===null,'Explicit resume binds the current grant without inheriting old evidence');
$pdo->exec('UPDATE users SET is_active=0 WHERE id=3');$tick=vp3_github_watch_tick_v1($pdo,$now+516,'gw_http');
gw_check($tick['claimed']===0&&vp3_github_watch_row_v1($pdo,3,$replacement['id'])['status']==='blocked','Inactive owners do not create a repeated worker error loop');
$pdo->exec('UPDATE users SET is_active=1 WHERE id=3');
$disconnected=vp3_github_state_v1($pdo,$owner);vp3_github_disconnect_v1($pdo,$owner,$disconnected['disconnect_revision']);
$list=vp3_github_watches_state_v1($pdo,$owner,$now+517);gw_check(count($list['watches'])===50&&$list['watches'][0]['repository']==='','Owner can still manage redacted watches after disconnect');
$last=$list['watches'][0];$last=vp3_github_watch_control_v1($pdo,$owner,$last['id'],$last['revision'],'stop',$now+518);
gw_check($last['status']==='stopped','Disconnect does not prevent the owner from stopping a watch');
gw_check(!function_exists('vp3_github_release_context_v1'),'Legacy watch monitoring does not load an uninstalled optional release graph');
echo 'AGENT_GITHUB_WATCHES_V1=PASS ('.$checks.' cases; '.$pdo->getAttribute(PDO::ATTR_DRIVER_NAME).")\n";
