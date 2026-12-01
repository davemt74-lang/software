<?php
declare(strict_types=1);
require __DIR__.'/fixtures/agent-development-github-v1.php';
$pdo=pr_fixture_connect();pr_fixture_seed($pdo);$actor=current_user();$checks=0;
function pr_check(bool $ok,string $why):void{if(!$ok)throw new RuntimeException($why);$GLOBALS['checks']++;}
function pr_reject(callable $work,int $status,string $why):void{try{$work();}catch(DomainException $e){pr_check((int)$e->getCode()===$status,$why.' status '.$e->getCode());return;}throw new RuntimeException($why.' was accepted');}
$http='vp3_dev_pr_http_v1';$token='ghu_'.str_repeat('T',36);$github=pr_fixture_github_grant($pdo,$actor);
$config=vp3_dev_pr_save_v1($pdo,$actor,['action'=>'save','revision'=>'','repository'=>'davemt74-lang/software','watched'=>[1008,1011]],$http);$revision=$config['revision'];
pr_check($config['configured']&&$config['login']==='fixture-admin','Authenticated GitHub account and repository are verified');
$raw=$pdo->query('SELECT setting_value FROM settings')->fetchAll(PDO::FETCH_COLUMN);
pr_check(!str_contains(implode('',$raw),$token),'Saved connection uses actual native encryption');
pr_check(ai_saved_encrypted_credentials_exist(),'Missing-key recovery detects the encrypted tracker credential');
pr_check(!str_contains(json_encode($config),$token)&&!isset($config['secret']),'Public connection omits credentials');
pr_check(vp3_dev_pr_state_v1($pdo,$actor)['development']['mode']==='outline','Tracker reads the existing native Development control');
pr_check(vp3_dev_pr_state_v1($pdo,['id'=>2])['config']['configured']===false,'Another administrator cannot see this connection');
pr_reject(fn()=>vp3_dev_pr_authorize_v1($pdo,['id'=>3,'role'=>'admin']),403,'Persisted role defeats a forged administrator');
$_SERVER['HTTP_X_TEST_PARTICIPANT']='1';pr_reject(fn()=>vp3_dev_pr_authorize_v1($pdo,$actor),403,'Participant view cannot read private development');unset($_SERVER['HTTP_X_TEST_PARTICIPANT']);
$pdo->exec('UPDATE users SET is_active=0 WHERE id=1');pr_reject(fn()=>vp3_dev_pr_authorize_v1($pdo,$actor),403,'Inactive administrator is rejected');$pdo->exec('UPDATE users SET is_active=1 WHERE id=1');
foreach(['https://github.com/a/b','a/../b','a/.','a/..','a/b?token=x','a/b%2fsecret','a/b#x','a/b\n'] as $bad)pr_reject(fn()=>vp3_dev_pr_repository_v1($bad),422,'Repository cannot control an outbound URL');
$before=count($GLOBALS['pr_fixture_reads']);pr_reject(fn()=>vp3_dev_pr_save_v1($pdo,$actor,['action'=>'save','revision'=>'stale','repository'=>'davemt74-lang/software',]),409,'Moved connection refuses a stale save');pr_check(count($GLOBALS['pr_fixture_reads'])===$before,'Stale settings do not send credentials upstream');

$r=vp3_dev_pr_refresh_v1($pdo,$actor,$revision,1008,$http);
pr_check($r['counts']['success']===4&&$r['counts']['running']===1&&$r['progress']===80&&$r['state']==='running','Actual job completion is distinct from readiness');
pr_check($r['head']===pr_fixture_pr(1008)['head']['sha'],'Observations bind to the exact fetched head');
pr_check(!str_contains(json_encode($r),$token),'PR projection cannot contain the token');
$n=count($GLOBALS['pr_fixture_reads']);$again=vp3_dev_pr_refresh_v1($pdo,$actor,$revision,1008,$http);
pr_check($again['cached']&&count($GLOBALS['pr_fixture_reads'])===$n,'Short repeat polls reuse the original observation timestamp');
$state=vp3_dev_pr_state_v1($pdo,$actor);pr_check(count($state['records'])===1,'Current owner can read their cached observation');
pr_check(vp3_dev_pr_state_v1($pdo,['id'=>2])['records']===[],'Cached PR data cannot cross administrators');
$nativeBefore=(int)$pdo->query('SELECT COUNT(*) FROM agent_development_revisions_v1')->fetchColumn();
$draft=vp3_dev_pr_draft_v1($pdo,$actor,$revision,1008,$r['head'],$http);
pr_check($draft['epoch']===1&&$draft['mode']==='outline'&&str_contains($draft['draft'],$r['head']),'Investigation draft carries source head and native reviewed epoch');
pr_check(str_contains($draft['draft'],'configured deployed base')&&str_contains($draft['draft'],'Do not merge'),'Native investigation does not invent branch repair or release authority');
pr_check((int)$pdo->query('SELECT COUNT(*) FROM agent_development_revisions_v1')->fetchColumn()===$nativeBefore,'Viewing and drafting create no model job or revision');
$pdo->exec("UPDATE agent_development_controls_v1 SET mode='off' WHERE owner_user_id=1");pr_reject(fn()=>vp3_dev_pr_draft_v1($pdo,$actor,$revision,1008,$r['head'],$http),409,'Tracker cannot bypass the specialist Off mode');$pdo->exec("UPDATE agent_development_controls_v1 SET mode='outline' WHERE owner_user_id=1");

$pr=vp3_dev_pr_summary_v1(pr_fixture_pr(1008),'davemt74-lang/software')+['repository'=>'davemt74-lang/software'];$head=$pr['head'];
$check=['id'=>1,'name'=>'Unit','head_sha'=>$head,'check_suite'=>['id'=>7],'status'=>'completed','conclusion'=>'success'];
$run=['id'=>10,'workflow_id'=>3,'event'=>'pull_request','check_suite_id'=>7,'head_sha'=>$head,'name'=>'Runtime','run_attempt'=>1,'status'=>'completed','conclusion'=>'success'];
$project=static fn(array $c,array $w,array $reviews=[],array $legacy=[],array $p=[])=>vp3_dev_pr_rows_v1(array_replace($pr,$p),$c,$w,$reviews,$legacy);
pr_check($project([$check],[$run])['state']==='passed','Successful current checks and workflows are observed as passed');
pr_check($project([],[])['state']==='unverified','Missing checks never establish success');
pr_check($project([$check],[])['state']==='unverified','Checks alone do not invent a completed workflow');
pr_check($project([array_replace($check,['conclusion'=>'skipped'])],[array_replace($run,['conclusion'=>'skipped'])])['state']==='unverified','Skipped-only work is not certified as tested');
foreach(['failure','cancelled','timed_out','action_required','startup_failure'] as $conclusion){$p=$project([array_replace($check,['conclusion'=>$conclusion])],[$run]);pr_check($p['state']==='failure'&&$p['progress']===100,'Finished failure is not release readiness: '.$conclusion);}
foreach(['queued','in_progress'] as $pending){$p=$project([$check], [array_replace($run,['status'=>$pending,'conclusion'=>null])]);pr_check($p['state']==='running','Pending workflow blocks completed check readiness');}
pr_check($project([$check,array_replace($check,['id'=>2,'status'=>'queued','conclusion'=>null])],[$run])['progress']===50,'Progress measures completed discovered checks');
pr_check($project([$check],[$run],[],[],['draft'=>true])['state']==='draft','Draft status remains visible with passing checks');
pr_check($project([$check],[$run],[],[],['mergeable'=>false])['state']==='conflict','Current merge conflict is explicit');
pr_check($project([$check],[$run],[],[],['merged'=>true,'closed'=>true])['state']==='merged','Watched merged PRs stay distinguishable');
pr_check($project([$check],[$run],[],[],['closed'=>true])['state']==='closed','Closed unmerged PR is not labeled merged');
$reviews=[['id'=>1,'state'=>'CHANGES_REQUESTED','user'=>['login'=>'reviewer']],['id'=>2,'state'=>'COMMENTED','user'=>['login'=>'reviewer']]];
pr_check($project([$check],[$run],$reviews)['state']==='changes_requested','Commenting does not dismiss requested changes');
$reviews[]=['id'=>3,'state'=>'APPROVED','user'=>['login'=>'reviewer']];pr_check($project([$check],[$run],array_reverse($reviews))['state']==='passed','Latest actionable review wins regardless of input ordering');
$oldRun=array_replace($run,['id'=>8,'check_suite_id'=>6,'conclusion'=>'cancelled']);$oldCheck=array_replace($check,['id'=>0,'check_suite'=>['id'=>6],'conclusion'=>'cancelled']);
pr_check($project([$oldCheck,$check],[$oldRun,$run])['counts']['cancelled']===0,'Superseded workflow suite cannot retain an old cancellation');
$retry=array_replace($run,['run_attempt'=>2,'status'=>'in_progress','conclusion'=>null]);pr_check($project([$check],[$run,$retry])['workflows'][0]['attempt']===2,'Latest workflow attempt is shown');
pr_check($project([$check],[$run],[],[['context'=>'External','state'=>'failure','created_at'=>'2026-01-01']])['state']==='failure','Legacy commit statuses can block checks');
pr_check($project([$check],[$run],[],[['context'=>'External','state'=>'failure','created_at'=>'2026-01-01'],['context'=>'External','state'=>'success','created_at'=>'2026-01-02']])['state']==='passed','Newest status for the same context supersedes its prior result');
pr_reject(fn()=>$project([array_replace($check,['head_sha'=>str_repeat('f',40)])],[$run]),503,'Foreign-head check data is rejected');

$calls=0;$paged=new Vp3DevelopmentGitHubClientV1($token,static function($path)use(&$calls,$check):array{$calls++;$rows=$calls===1?array_fill(0,100,$check):[$check];return ['status'=>200,'body'=>['total_count'=>101,'check_runs'=>$rows]];});
pr_check(count($paged->pages('/repos/a/b/commits/'.str_repeat('a',40).'/check-runs','check_runs'))===101&&$calls===2,'Pagination includes check 101');
$incomplete=new Vp3DevelopmentGitHubClientV1($token,static fn()=>['status'=>200,'body'=>['total_count'=>101,'check_runs'=>[$check]]]);pr_reject(fn()=>$incomplete->pages('/repos/a/b/checks','check_runs'),503,'Incomplete pagination cannot yield green');
$limited=new Vp3DevelopmentGitHubClientV1($token,static fn()=>['status'=>403,'headers'=>['retry-after'=>'120'],'body'=>['message'=>'SECRET']]);
try{$limited->get('/user');throw new RuntimeException('Rate limit accepted');}catch(Vp3DevelopmentGitHubErrorV1 $e){pr_check($e->getCode()===429&&$e->retryAfter>=120&&!str_contains($e->getMessage(),'SECRET'),'Rate-limit response has bounded safe backoff');}

$cache=vp3_dev_pr_stored_v1($pdo,1,'cache.1008');$cache['record']['observed_epoch']=time()-100;$cache['claim']='expired';$cache['until']=time()-10;vp3_dev_pr_store_v1($pdo,1,'cache.1008',$cache);
pr_check(vp3_dev_pr_refresh_v1($pdo,$actor,$revision,1008,$http)['head']===$head,'Expired refresh lease can be reclaimed');
$cache=vp3_dev_pr_stored_v1($pdo,1,'cache.1008');$cache['record']['observed_epoch']=time()-100;vp3_dev_pr_store_v1($pdo,1,'cache.1008',$cache);
$reads=0;$moving=static function($path,$token,$timeout)use(&$reads,$http){$r=$http($path,$token,$timeout);if(preg_match('~/pulls/1008$~',$path)&&++$reads===2)$r['body']['head']['sha']=str_repeat('f',40);return $r;};
pr_reject(fn()=>vp3_dev_pr_refresh_v1($pdo,$actor,$revision,1008,$moving),409,'A head move during the read withdraws mixed status');
pr_check(empty(vp3_dev_pr_stored_v1($pdo,1,'cache.1008')['record']),'Changed-head error clears old check evidence');
$r=vp3_dev_pr_refresh_v1($pdo,$actor,$revision,1008,$http);$cache=vp3_dev_pr_stored_v1($pdo,1,'cache.1008');$cache['record']['observed_epoch']=time()-100;vp3_dev_pr_store_v1($pdo,1,'cache.1008',$cache);
$outage=static fn()=>['status'=>503,'body'=>['message'=>'SQL-SECRET']];pr_reject(fn()=>vp3_dev_pr_refresh_v1($pdo,$actor,$revision,1008,$outage),503,'Upstream outage remains unavailable');
pr_check(vp3_dev_pr_state_v1($pdo,$actor)['records'][0]['stale']===true,'An outage labels the retained observation stale');
$r=vp3_dev_pr_refresh_v1($pdo,$actor,$revision,1008,$http);$cache=vp3_dev_pr_stored_v1($pdo,1,'cache.1008');$cache['record']['observed_epoch']=time()-100;vp3_dev_pr_store_v1($pdo,1,'cache.1008',$cache);
$revoking=static function($path,$token,$timeout)use($pdo,$http){$r=$http($path,$token,$timeout);if(str_contains($path,'/status'))$pdo->exec("UPDATE users SET role='member' WHERE id=1");return $r;};
pr_reject(fn()=>vp3_dev_pr_refresh_v1($pdo,$actor,$revision,1008,$revoking),403,'Lost admin role prevents publishing an in-flight result');$pdo->exec("UPDATE users SET role='admin' WHERE id=1");
$pdo->prepare('DELETE FROM settings WHERE setting_key=?')->execute([vp3_dev_pr_key_v1(1,'cache.1008')]);
$r=vp3_dev_pr_refresh_v1($pdo,$actor,$revision,1008,$http);
$moved=static function($path,$token,$timeout)use($http):array{$r=$http($path,$token,$timeout);if(str_ends_with($path,'/pulls/1008'))$r['body']['head']['sha']=str_repeat('e',40);return $r;};
pr_reject(fn()=>vp3_dev_pr_draft_v1($pdo,$actor,$revision,1008,$head,$moved),409,'Investigation drafting rechecks the current PR head');
pr_check($pdo->query('SELECT COUNT(*) FROM agent_development_revisions_v1')->fetchColumn()===$nativeBefore,'All status tests left the native queue untouched');
$list=vp3_dev_pr_discover_v1($pdo,$actor,$revision,1,true,$http);pr_check(count($list['items'])===5&&$list['next_page']===null,'Discovery uses the verified GitHub login');
$before=count($GLOBALS['pr_fixture_reads']);vp3_dev_pr_discover_v1($pdo,$actor,$revision,1,true,$http);pr_check(count($GLOBALS['pr_fixture_reads'])===$before,'Repeated discovery uses the bounded cache');
$pdo->prepare('DELETE FROM settings WHERE setting_key=?')->execute([vp3_dev_pr_key_v1(1,'cache.1008')]);
pr_reject(fn()=>vp3_dev_pr_refresh_v1($pdo,$actor,$revision,1008,static fn()=>['status'=>429,'headers'=>['retry-after'=>'120'],'body'=>[]]),429,'Rate limit persists a server-side cooldown');
$before=count($GLOBALS['pr_fixture_reads']);pr_reject(fn()=>vp3_dev_pr_refresh_v1($pdo,$actor,$revision,1008,$http),429,'Another poll cannot ignore the cooldown');pr_check(count($GLOBALS['pr_fixture_reads'])===$before,'Cooldown issues no provider request');
vp3_dev_pr_store_v1($pdo,2,'cache.77',['record'=>['number'=>77,'head'=>str_repeat('c',40)]]);
$disconnected=vp3_dev_pr_save_v1($pdo,$actor,['action'=>'disconnect','revision'=>$revision],$http);
pr_check(!$disconnected['configured']&&vp3_dev_pr_state_v1($pdo,$actor)['records']===[],'Disconnect purges this administrator’s private observations');
pr_check(count(vp3_dev_pr_state_v1($pdo,['id'=>2])['records'])===1,'Disconnect preserves another administrator’s data');
pr_check(ai_saved_encrypted_credentials_exist(),'Clearing the tracker preserves the native encrypted GitHub connection');
vp3_github_disconnect_v1($pdo,$actor,vp3_github_state_v1($pdo,$actor)['disconnect_revision']);pr_check(!vp3_github_state_v1($pdo,$actor)['connected'],'Native disconnect withdraws repository authority');
echo 'AGENT_DEVELOPMENT_GITHUB_V1=PASS ('.$checks.' cases; '.$pdo->getAttribute(PDO::ATTR_DRIVER_NAME).")\n";
