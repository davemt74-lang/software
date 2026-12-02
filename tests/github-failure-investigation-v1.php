<?php
declare(strict_types=1);
require __DIR__.'/../includes/agent-github-investigation-v1.php';
final class Vp3DevelopmentGitHubErrorV1 extends DomainException {}
$count=0;
function check(bool $ok,string $label):void{global $count;if(!$ok)throw new RuntimeException($label);$count++;}
$head=str_repeat('a',40);$base=str_repeat('b',40);$repo='owner/repo';$prefix='/repos/'.$repo;$run=$prefix.'/actions/runs/101';$repoId=55;
$record=['head'=>$head,'base_sha'=>$base,'repository'=>$repo,'number'=>9,'state'=>'failure','workflows'=>[['name'=>'CI','state'=>'failure','url'=>'https://github.com/'.$repo.'/actions/runs/101','attempt'=>2]],'checks'=>[]];
$meta=['id'=>101,'head_sha'=>$head,'run_attempt'=>2,'repository'=>['id'=>$repoId],'status'=>'completed','conclusion'=>'failure'];
$job=['id'=>201,'run_id'=>101,'run_attempt'=>2,'head_sha'=>$head,'status'=>'completed','conclusion'=>'failure','steps'=>[['conclusion'=>'failure']],'check_run_url'=>'https://api.github.com'.$prefix.'/check-runs/301'];
$after=['number'=>9,'base'=>['sha'=>$base,'repo'=>['id'=>$repoId]],'head'=>['sha'=>$head]];
$responses=[
 $run.'/attempts/2'=>$meta,
 $run.'/attempts/2/jobs?per_page=100&page=1'=>['jobs'=>[$job],'total_count'=>1],
 $prefix.'/actions/jobs/201/logs'=>vp3_github_investigation_log_sample_v1('##[error] SyntaxError: ghu_PRIVATE_NOT_FOR_STORAGE',false),
 $prefix.'/check-runs/301'=>['id'=>301,'head_sha'=>$head,'output'=>['annotations_count'=>2]],
 $prefix.'/check-runs/301/annotations?per_page=30&page=1'=>[['annotation_level'=>'failure','message'=>'syntax error ghu_PRIVATE_NOT_FOR_STORAGE','path'=>'src/app.php'],['annotation_level'=>'failure','message'=>'unverified','path'=>'../secret.txt']],
 $run.'/attempts/1'=>array_replace($meta,['run_attempt'=>1,'conclusion'=>'success']),
 $prefix.'/pulls/9/files?per_page=100&page=1'=>[['filename'=>'src/app.php'],['filename'=>'src/other.php']],
 $prefix.'/pulls/9'=>$after,
];
$collect=static fn(array $r,array $map)=>vp3_github_investigation_collect_v1($r,55,static fn($path)=>$map[$path]??throw new RuntimeException('Missing fixture'),100);
$result=$collect($record,$responses);
check($result['classification']==='code_hint','syntax classification');
check($result['coverage']==='bounded_evidence','bounded coverage');
check($result['raw_logs_read']&&$result['log_jobs_read']===1,'sampled logs');
check($result['jobs'][0]['job_id']===201&&$result['jobs'][0]['failed_steps']===1,'verified job');
check($result['candidate_files']===['src/app.php'],'intersected candidate paths');
check($result['previous_successes'][0]['head']===$head,'prior attempt same head');
check(!str_contains(json_encode($result),'PRIVATE_NOT_FOR_STORAGE'),'raw secret not retained');
check(!str_contains(json_encode($result),'../secret.txt'),'invalid path excluded');
check($result['commit']===$head,'exact commit');
check(str_contains(vp3_github_investigation_summary_v1($result)[0],'Possible'),'provisional language');
$unknown=$responses;$unknown[$prefix.'/actions/jobs/201/logs']=['sampled'=>true,'signals'=>[],'truncated'=>false];$unknown[$prefix.'/check-runs/301/annotations?per_page=30&page=1']=[];$unknown[$prefix.'/check-runs/301']['output']['annotations_count']=0;
check($collect($record,$unknown)['classification']==='possible_intermittent','same head prior success is only a hint');
$unknown[$run.'/attempts/1']['head_sha']=$base;check($collect($record,$unknown)['classification']==='unknown','different revision not flaky');
$unavailable=$responses;unset($unavailable[$prefix.'/actions/jobs/201/logs']);$partial=$collect($record,$unavailable);
check(!$partial['raw_logs_read']&&$partial['coverage']==='partial','missing log is partial');
$stale=$responses;$stale[$prefix.'/pulls/9']['head']['sha']=$base;
try{$collect($record,$stale);throw new RuntimeException('Expected stale rejection');}catch(Vp3DevelopmentGitHubErrorV1 $e){check($e->getCode()===409,'head fence');}
$missing=$responses;unset($missing[$prefix.'/pulls/9']);$unverified=$collect($record,$missing);
check(!$unverified['jobs']&&!$unverified['candidate_files']&&!$unverified['raw_logs_read'],'unverified final read clears details');
$wrong=$responses;$wrong[$run.'/attempts/2/jobs?per_page=100&page=1']['jobs'][0]['head_sha']=$base;
check(!$collect($record,$wrong)['jobs'],'wrong job head excluded');
$wrong=$responses;$wrong[$run.'/attempts/2']['repository']['id']=56;check(!$collect($record,$wrong)['jobs'],'wrong repository excluded');
$wrong=$responses;$wrong[$prefix.'/check-runs/301']['head_sha']=$base;check(!$collect($record,$wrong)['candidate_files'],'wrong check head excluded');
$passed=$record;$passed['state']='passed';$passed['workflows'][0]['state']='passed';check($collect($passed,[])===null,'passed checks clear report');
check($collect($record+['merged'=>true],[])===null,'merged clears report');
try{vp3_github_investigation_collect_v1($record,$repoId,static fn()=>throw new RuntimeException('rate',429),100);throw new RuntimeException('Expected backoff');}catch(RuntimeException $e){check($e->getCode()===429,'rate limit propagated');}
$sample=vp3_github_investigation_log_sample_v1("echo 'syntax error'\n##[error] connection timed out\n##[error] AssertionError\n",true);
check($sample['signals']===['infrastructure_hint','test_hint']&&$sample['truncated'],'bounded log classification');
check(vp3_github_investigation_log_sample_v1('echo "syntax error"',false)['signals']===[],'plain commands not evidence');
check(vp3_github_investigation_log_url_v1('https://productionresultssa12.blob.core.windows.net/actions-results/log?sig=x'),'known signed host');
foreach(['http://productionresultssa12.blob.core.windows.net/actions-results/log?sig=x','https://productionresultssa12.blob.core.windows.net.evil.test/actions-results/log?sig=x','https://user@productionresultssa12.blob.core.windows.net/actions-results/log?sig=x','https://productionresultssa12.blob.core.windows.net:444/actions-results/log?sig=x','https://127.0.0.1/actions-results/log?sig=x','https://productionresultssa12.blob.core.windows.net/actions-results/log','https://productionresultssa12.blob.core.windows.net/other/log?sig=x','https://productionresultssa12.blob.core.windows.net/actions-results/log?sig=x#fragment','https://productionresultssa12.blob.core.windows.net\\@evil.test/actions-results/log?sig=x'] as $url)check(!vp3_github_investigation_log_url_v1($url),'redirect rejected');
$requests=[];$signed='https://productionresultssa12.blob.core.windows.net/actions-results/log?sig=PRIVATE_SIGNED_URL';
$fake=static function($url,$headers,$timeout,$limit)use(&$requests,$signed){
    $requests[]=[$url,$headers,$timeout,$limit];
    return count($requests)===1?['status'=>302,'headers'=>['location'=>$signed,'x-ratelimit-remaining'=>'99'],'body'=>'']:['status'=>206,'headers'=>[],'body'=>'##[error] SyntaxError: PRIVATE_LOG','truncated'=>false];
};
$log=vp3_github_investigation_log_http_v1('/repos/owner/repo/actions/jobs/201/logs','PRIVATE_TOKEN',4500,$fake);
check(count($requests)===2&&str_starts_with($requests[0][0],'https://api.github.com/'),'one authenticated API request');
check(in_array('Authorization: Bearer PRIVATE_TOKEN',$requests[0][1],true)&&!str_contains(json_encode($requests[1][1]),'PRIVATE_TOKEN'),'credential not forwarded');
check($requests[1][3]===131072&&in_array('Range: bytes=-131072',$requests[1][1],true),'bounded log sample');
check($log['body']['signals']===['code_hint']&&$log['body']['truncated'],'fixed signals only');
check(!str_contains(json_encode($log),'PRIVATE_'),'no signed URL, token or log text escapes');
$requests=0;$bad=static function()use(&$requests){$requests++;return ['status'=>302,'headers'=>['location'=>'https://evil.test/private'],'body'=>''];};
check(vp3_github_investigation_log_http_v1('/repos/owner/repo/actions/jobs/201/logs','token',4500,$bad)['status']===503&&$requests===1,'unknown redirect not followed');
$requests=0;$again=static function()use(&$requests,$signed){$requests++;return ['status'=>302,'headers'=>['location'=>$signed],'body'=>''];};
check(vp3_github_investigation_log_http_v1('/repos/owner/repo/actions/jobs/201/logs','token',4500,$again)['status']===503&&$requests===2,'no redirect chains');
class InvestigationNoDb extends PDO{public function __construct(){}}
$pdo=new InvestigationNoDb();
check(!vp3_github_investigation_allowed_v1($pdo,['policy'=>['updates'=>true,'agent_read'=>true,'code_read'=>true]]),'legacy permissions do not opt in');
check(!vp3_github_investigation_allowed_v1($pdo,['policy'=>['updates'=>false,'agent_read'=>true,'investigation_read'=>true]]),'updates required');
check(!vp3_github_investigation_allowed_v1($pdo,['policy'=>['updates'=>true,'agent_read'=>false,'investigation_read'=>true]]),'Agent reading required');
echo "GitHub failure investigation: $count checks passed\n";
