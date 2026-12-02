<?php
declare(strict_types=1);

/** Actions metadata only. Unknown times remain null; no logs, source or runner identities are retained. */
function vp3_github_ci_epoch_v1(mixed $value):?int
{
    if(!is_string($value)||!preg_match('/\A\d{4}-\d\d-\d\dT\d\d:\d\d:\d\d(?:\.\d{1,6})?(?:Z|[+-]\d\d:\d\d)\z/D',$value))return null;
    try{$time=(new DateTimeImmutable($value))->getTimestamp();$errors=DateTimeImmutable::getLastErrors();return (!$errors||(!$errors['warning_count']&&!$errors['error_count']))&&$time>0&&$time<=min(4102444800,time()+300)?$time:null;}catch(Throwable){return null;}
}
function vp3_github_ci_elapsed_v1(?int $start,?int $end):?int
{return $start!==null&&$end!==null&&$end>=$start&&$end-$start<=604800?$end-$start:null;}
function vp3_github_ci_related_v1(array $run,int $repository,int $number,int $headRepository,string $branch,string $currentHead=''):bool
{
    if(($run['repository']['id']??null)!==$repository||($run['head_repository']['id']??null)!==$headRepository||($run['head_branch']??null)!==$branch||!in_array($run['event']??'',['pull_request','push'],true))return false;
    if(($run['event']??'')==='push')return $currentHead!==''&&($run['head_sha']??null)===$currentHead;
    foreach($run['pull_requests']??[] as $pr)if(($pr['number']??null)===$number&&($pr['base']['repo']['id']??null)===$repository)return true;
    return false;
}
function vp3_github_ci_attempt_v1(array $meta,array $data):?array
{
    $id=$meta['id']??null;$attempt=$meta['run_attempt']??null;$workflow=$meta['workflow_id']??null;$head=$meta['head_sha']??null;
    if(!is_int($id)||$id<1||!is_int($attempt)||$attempt<1||!is_int($workflow)||$workflow<1||!is_string($head)||!preg_match('/\A[a-f0-9]{40}\z/D',$head))return null;
    $jobs=$data['jobs']??null;if(!is_array($jobs)||!array_is_list($jobs)||!is_int($data['total_count']??null)||$data['total_count']<count($jobs))return null;
    $partial=$data['total_count']!==count($jobs)||count($jobs)>30;$out=[];$seen=[];$complete=true;
    foreach(array_slice($jobs,0,30) as $job){
        if(!is_array($job)||!is_int($job['id']??null)||$job['id']<1||isset($seen[$job['id']])||($job['run_id']??null)!==$id||($job['run_attempt']??$attempt)!==$attempt||($job['head_sha']??null)!==$head){$partial=true;continue;}
        $seen[$job['id']]=true;$created=vp3_github_ci_epoch_v1($job['created_at']??null);$started=vp3_github_ci_epoch_v1($job['started_at']??null);$ended=vp3_github_ci_epoch_v1($job['completed_at']??null);
        $finished=($job['status']??'')==='completed';$complete=$complete&&$finished;$runtime=$finished?vp3_github_ci_elapsed_v1($started,$ended):null;
        $labels=array_values(array_filter($job['labels']??[],static fn($label)=>is_string($label)&&strlen($label)<80));sort($labels,SORT_STRING);$hint='unknown';
        foreach($labels as $label){if($label==='self-hosted'){$hint='self_hosted';break;}if(preg_match('/\Aubuntu(?:-|$)/i',$label))$hint='linux_label';elseif(preg_match('/\Awindows(?:-|$)/i',$label))$hint='windows_label';elseif(preg_match('/\Amacos(?:-|$)/i',$label))$hint='macos_label';}
        $setup=0;$failedSteps=[];$steps=[];
        foreach(array_slice(is_array($job['steps']??null)?$job['steps']:[],0,100) as $step){
            if(!is_array($step))continue;$name=vp3_dev_pr_text_v1($step['name']??'',100);
            $seconds=($step['status']??'')==='completed'?vp3_github_ci_elapsed_v1(vp3_github_ci_epoch_v1($step['started_at']??null),vp3_github_ci_epoch_v1($step['completed_at']??null)):null;
            if($seconds!==null)$steps[]=['name'=>$name,'seconds'=>$seconds];
            if(($step['conclusion']??'')==='failure'&&count($failedSteps)<3)$failedSteps[]=$name;
            if(preg_match('/\b(?:install|setup|set up|dependencies)\b/i',$name)&&($step['status']??'')==='completed')$setup+=vp3_github_ci_elapsed_v1(vp3_github_ci_epoch_v1($step['started_at']??null),vp3_github_ci_epoch_v1($step['completed_at']??null))??0;
        }
        usort($steps,static fn($a,$b)=>$b['seconds']<=>$a['seconds']);
        $out[]=['slow_steps'=>array_slice($steps,0,3),'id'=>$job['id'],'name'=>vp3_dev_pr_text_v1($job['name']??'',160),'state'=>$finished?(in_array($job['conclusion']??'', ['success','failure','cancelled','timed_out','skipped','neutral','action_required','stale','startup_failure'],true)?$job['conclusion']:'unknown'):'pending',
            'runtime_seconds'=>$runtime,'runner_signature'=>$labels?hash('sha256',json_encode($labels)):'','queue_seconds'=>vp3_github_ci_elapsed_v1($created,$started),'runner_hint'=>$hint,'setup_seconds'=>$runtime===null?null:min($runtime,$setup),'failed_steps'=>$failedSteps];
    }
    $created=vp3_github_ci_epoch_v1($meta['created_at']??null);$started=vp3_github_ci_epoch_v1($meta['run_started_at']??null);
    $starts=array_values(array_filter(array_map(static fn($j)=>vp3_github_ci_epoch_v1($j['started_at']??null),$jobs),static fn($n)=>$n!==null));
    $ends=array_values(array_filter(array_map(static fn($j)=>vp3_github_ci_epoch_v1($j['completed_at']??null),$jobs),static fn($n)=>$n!==null));
    return ['id'=>$id,'attempt'=>$attempt,'workflow_id'=>$workflow,'workflow'=>vp3_dev_pr_text_v1($meta['name']??'',160),'head'=>$head,'created_epoch'=>$created,
        'state'=>($meta['status']??'')==='completed'?(in_array($meta['conclusion']??'', ['success','failure','cancelled','timed_out','skipped','neutral','action_required','stale','startup_failure'],true)?$meta['conclusion']:'unknown'):'pending',
        'runtime_seconds'=>!$partial&&$complete&&$jobs&&$ends&&$starts?vp3_github_ci_elapsed_v1(min($starts),max($ends)):null,
        'start_delay_seconds'=>$attempt===1?vp3_github_ci_elapsed_v1($created,$started):null,'jobs'=>$out,'jobs_complete'=>!$partial&&count($out)===$data['total_count']];
}
/** A deliberately bounded sample is never an acceptance certificate or a whole-repository bill. */
function vp3_github_ci_collect_v1(array $record,int $repository,callable $get,int $now):array
{
    $repo=$record['repository'];$number=$record['number'];$prefix='/repos/'.$repo;$partial=[];$calls=0;
    $read=static function(string $path)use($get,&$calls):array{if(++$calls>24)throw new Vp3DevelopmentGitHubErrorV1('CI sample reached its request budget.',503);return $get($path);};
    $validate=static function(array $pr)use($record,$repository,$number):array{
        if(($pr['number']??null)!==$number||($pr['base']['repo']['id']??null)!==$repository||($pr['head']['sha']??null)!==$record['head']||($pr['base']['sha']??null)!==$record['base_sha']
            ||!is_int($pr['head']['repo']['id']??null)||!is_string($pr['head']['ref']??null))throw new Vp3DevelopmentGitHubErrorV1('The PR source changed. Refresh the watch before analyzing CI.',409);
        return $pr;
    };
    $before=$validate($read($prefix.'/pulls/'.$number));$headRepo=$before['head']['repo']['id'];$branch=$before['head']['ref'];$candidates=[];
    foreach($record['workflows']??[] as $run){
        if(!preg_match('~\Ahttps://github\.com/'.preg_quote($repo,'~').'/actions/runs/([1-9][0-9]{0,15})\z~D',$run['url']??'',$m)||!is_int($run['attempt']??null)||$run['attempt']<1)continue;
        if(count($candidates)>=4){$partial['current_runs_limited']=true;break;}$candidates[(int)$m[1]]=['id'=>(int)$m[1],'head'=>$record['head'],'attempt'=>$run['attempt']];
    }
    $metadata=[];$workflowIds=[];$excluded=[];
    foreach($candidates as $id=>$candidate){
        try{$meta=$read($prefix.'/actions/runs/'.$id);
            if(!vp3_github_ci_related_v1($meta,$repository,$number,$headRepo,$branch,$record['head'])||($meta['id']??null)!==$id||($meta['head_sha']??null)!==$candidate['head']||($meta['run_attempt']??null)!==$candidate['attempt']||!is_int($meta['workflow_id']??null)||$meta['workflow_id']<1)throw new RuntimeException('Changed current run.');
            $metadata[$id]=$meta;$workflowIds[$meta['workflow_id']]=true;
        }catch(Throwable $e){if(in_array((int)$e->getCode(),[401,403,404,429],true))throw $e;$partial['run_changed_or_unrelated']=true;$excluded[$id]=true;unset($candidates[$id]);}
    }
    if(count($workflowIds)>2)$partial['workflow_history_limited']=true;
    $historyPaths=[];foreach(array_slice(array_keys($workflowIds),0,2) as $workflow)$historyPaths[]=$prefix.'/actions/workflows/'.$workflow.'/runs?per_page=10&page=1';
    if(!$historyPaths)$historyPaths[]=$prefix.'/actions/runs?per_page=30&page=1';
    foreach($historyPaths as $historyPath)try{
        $history=$read($historyPath);$rows=$history['workflow_runs']??null;
        if(!is_array($rows)||!array_is_list($rows)||!is_int($history['total_count']??null))throw new RuntimeException('Unavailable history.');
        if(!$rows&&$candidates)$partial['history_discovery_empty']=true;
        if($history['total_count']!==count($rows))$partial['history_limited']=true;
        $rows=array_values(array_filter(array_slice($rows,0,30),'is_array'));
        // Prefer historical revisions over more executions of the same current head.
        usort($rows,static fn($a,$b)=>(int)(($a['head_sha']??null)===$record['head'])<=>(int)(($b['head_sha']??null)===$record['head']));
        foreach($rows as $run){if(!vp3_github_ci_related_v1($run,$repository,$number,$headRepo,$branch,$record['head'])||!is_int($run['id']??null)||$run['id']<1||isset($candidates[$run['id']])||isset($excluded[$run['id']]))continue;
            if(preg_match('~/workflows/([0-9]+)/runs\?~',$historyPath,$m)&&($run['workflow_id']??null)!==(int)$m[1]){$partial['run_changed_or_unrelated']=true;continue;}
            if(count($candidates)>=8){$partial['run_sample_limited']=true;break;}
            if(($run['event']??'')==='push')$partial['push_history_scoped']=true;
            $candidates[$run['id']]=['id'=>$run['id'],'head'=>$run['head_sha']??null,'attempt'=>$run['run_attempt']??null];}
    }catch(Throwable $e){if(in_array((int)$e->getCode(),[401,403,404,429],true))throw $e;$partial['history_unavailable']=true;}
    $attempts=[];$priorBudget=2;
    foreach($candidates as $candidate){
        if($calls+(isset($metadata[$candidate['id']])?1:2)+1>24){$partial['request_budget']=true;break;}
        try{
            $base=$prefix.'/actions/runs/'.$candidate['id'];$meta=$metadata[$candidate['id']]??$read($base);
            if(!vp3_github_ci_related_v1($meta,$repository,$number,$headRepo,$branch,$record['head'])||($meta['id']??null)!==$candidate['id']||($meta['head_sha']??null)!==$candidate['head']||($meta['run_attempt']??null)!==$candidate['attempt']){$partial['run_changed_or_unrelated']=true;continue;}
            $run=vp3_github_ci_attempt_v1($meta,$read($base.'/attempts/'.$meta['run_attempt'].'/jobs?per_page=100&page=1'));
            if(!$run){$partial['jobs_unavailable']=true;continue;}$attempts[]=$run;if(!$run['jobs_complete'])$partial['jobs_limited']=true;
            if($meta['run_attempt']>1&&$priorBudget>0&&$calls+3<=24){$priorBudget--;
                $prior=$read($base.'/attempts/'.($meta['run_attempt']-1));
                if(vp3_github_ci_related_v1($prior,$repository,$number,$headRepo,$branch,$record['head'])&&($prior['id']??null)===$meta['id']&&($prior['workflow_id']??null)===$meta['workflow_id']&&($prior['head_sha']??null)===$meta['head_sha']&&($prior['run_attempt']??null)===$meta['run_attempt']-1){
                    $old=vp3_github_ci_attempt_v1($prior,$read($base.'/attempts/'.$prior['run_attempt'].'/jobs?per_page=100&page=1'));if($old)$attempts[]=$old;else $partial['prior_jobs_unavailable']=true;
                }else $partial['prior_attempt_unverified']=true;
            }elseif($meta['run_attempt']>1)$partial['prior_attempts_limited']=true;
        }catch(Throwable $e){if(in_array((int)$e->getCode(),[401,403,404,429],true))throw $e;$partial['run_evidence_unavailable']=true;}
    }
    $validate($read($prefix.'/pulls/'.$number));
    if(!$attempts)$partial['no_verified_runs']=true;
    return ['version'=>1,'repository'=>$repo,'repository_id'=>$repository,'number'=>$number,'head'=>$record['head'],'base_sha'=>$record['base_sha'],'sampled_epoch'=>$now,
        'coverage'=>'bounded_sample','limits'=>array_keys($partial),'request_count'=>$calls,'attempts'=>$attempts,'metrics'=>vp3_github_ci_metrics_v1($attempts),
        'merge_authorized'=>false,'workflow_changes_authorized'=>false];
}
function vp3_github_ci_metrics_v1(array $attempts):array
{
    $stepRows=[];$runtime=0;$measured=0;$unknown=0;$queue=[];$slow=[];$failures=[];$runner=[];$workflows=[];$pairs=[];$duplicates=[];$seen=[];$recommendations=[];
    foreach($attempts as $run){
        $key=$run['id'].':'.$run['attempt'];if(isset($seen[$key]))continue;$seen[$key]=true;$pairs[$run['id']][$run['attempt']]=$run;
        $workflow=$run['workflow_id'];$workflows[$workflow]??=['id'=>$workflow,'name'=>$run['workflow'],'points'=>[]];
        $workflows[$workflow]['points'][]=['run_id'=>$run['id'],'attempt'=>$run['attempt'],'head'=>$run['head'],'epoch'=>$run['created_epoch'],'runtime_seconds'=>$run['runtime_seconds'],'state'=>$run['state']];
        if($run['attempt']===1)$duplicates[$workflow.':'.$run['head']][]=$run['id'];
        foreach($run['jobs'] as $job){
            $runner[$job['runner_hint']]??=['jobs'=>0,'measured_seconds'=>0,'unmeasured_jobs'=>0];$runner[$job['runner_hint']]['jobs']++;
            if($job['runtime_seconds']===null){$unknown++;$runner[$job['runner_hint']]['unmeasured_jobs']++;}else{$runtime+=$job['runtime_seconds'];$measured++;$runner[$job['runner_hint']]['measured_seconds']+=$job['runtime_seconds'];
                $slow[]=['workflow_id'=>$workflow,'workflow'=>$run['workflow'],'run_id'=>$run['id'],'attempt'=>$run['attempt'],'job_id'=>$job['id'],'name'=>$job['name'],'runtime_seconds'=>$job['runtime_seconds'],'setup_seconds'=>$job['setup_seconds']];}
            foreach($job['slow_steps'] as $step)$stepRows[]=$step+['workflow_id'=>$workflow,'workflow'=>$run['workflow'],'run_id'=>$run['id'],'attempt'=>$run['attempt'],'job_id'=>$job['id'],'job'=>$job['name']];
            if($job['queue_seconds']!==null)$queue[]=$job['queue_seconds'];
            if(in_array($job['state'],['failure','timed_out','startup_failure'],true)){$failure=$workflow.':'.$job['name'].':'.$job['runner_hint'];$failures[$failure]??=['workflow_id'=>$workflow,'job'=>$job['name'],'occurrences'=>[]];$failures[$failure]['occurrences'][]=['run_id'=>$run['id'],'attempt'=>$run['attempt'],'head'=>$run['head'],'job_id'=>$job['id'],'failed_steps'=>$job['failed_steps']];}
        }
    }
    usort($stepRows,static fn($a,$b)=>$b['seconds']<=>$a['seconds']);$stepRows=array_slice($stepRows,0,8);
    usort($slow,static fn($a,$b)=>$b['runtime_seconds']<=>$a['runtime_seconds']);$slow=array_slice($slow,0,8);$retries=['verified_pairs'=>0,'failed_then_passed'=>0,'failed_again'=>0,'inconclusive'=>0,'possible_intermittent_jobs'=>[]];
    foreach($pairs as $runs){ksort($runs,SORT_NUMERIC);foreach($runs as $attempt=>$after){$before=$runs[$attempt-1]??null;if(!$before||$before['head']!==$after['head']||$before['workflow_id']!==$after['workflow_id'])continue;
        $retries['verified_pairs']++;$failed=in_array($before['state'],['failure','timed_out','startup_failure'],true);
        if($failed&&$after['state']==='success')$retries['failed_then_passed']++;elseif($failed&&in_array($after['state'],['failure','timed_out','startup_failure'],true))$retries['failed_again']++;else $retries['inconclusive']++;
        if(!$before['jobs_complete']||!$after['jobs_complete'])continue;
        $old=[];$current=[];foreach($before['jobs'] as $job)$old[$job['name'].':'.$job['runner_signature']][]=$job;foreach($after['jobs'] as $job)$current[$job['name'].':'.$job['runner_signature']][]=$job;
        foreach($old as $key=>$jobs)if($jobs[0]['runner_signature']!==''&&count($jobs)===1&&count($current[$key]??[])===1&&in_array($jobs[0]['state'],['failure','timed_out'],true)&&$current[$key][0]['state']==='success')$retries['possible_intermittent_jobs'][]=['workflow_id'=>$after['workflow_id'],'run_id'=>$after['id'],'head'=>$after['head'],'before_attempt'=>$attempt-1,'after_attempt'=>$attempt,'job'=>$jobs[0]['name'],'before_job_id'=>$jobs[0]['id'],'after_job_id'=>$current[$key][0]['id']];
    }}
    $recurring=array_values(array_filter($failures,static fn($f)=>count($f['occurrences'])>=2));$repeated=[];foreach($duplicates as $runs)if(count(array_unique($runs))>1)$repeated[]=array_values(array_unique($runs));
    if($slow&&$slow[0]['runtime_seconds']>=300)$recommendations[]=['kind'=>'profile_slow_suite','message'=>'Profile the slowest sampled job and measure safe sharding or setup caching while retaining the complete acceptance suite.'];
    if($queue&&array_sum($queue)/count($queue)>=120)$recommendations[]=['kind'=>'review_queue','message'=>'Review runner capacity and job dependency waits. Job creation-to-start delay may include dependencies or approvals, not just runner shortage.'];
    foreach($slow as $job)if($job['setup_seconds']>=60&&$job['setup_seconds']>=.2*$job['runtime_seconds']){$recommendations[]=['kind'=>'review_setup_cache','message'=>'Review dependency setup caching with pinned inputs and invalidation checks; retain cold-cache acceptance.'];break;}
    if($recurring)$recommendations[]=['kind'=>'investigate_recurring_failure','message'=>'Investigate the repeatedly failing sampled jobs; retain security, database, integration and browser acceptance.'];
    if($retries['possible_intermittent_jobs'])$recommendations[]=['kind'=>'investigate_intermittent','message'=>'A named job changed from failure to success on a verified later attempt of the same run/head. Reproduce it; this does not prove a flaky test or authorize retry.'];
    if($repeated)$recommendations[]=['kind'=>'review_repeated_runs','message'=>'Review repeated same-workflow/same-head run triggers and superseded-run cancellation. Repetition alone does not prove redundant coverage; preserve final-head and release qualification.'];
    foreach($workflows as &$workflow)usort($workflow['points'],static fn($a,$b)=>[$a['epoch']??0,$a['run_id'],$a['attempt']]<=>[$b['epoch']??0,$b['run_id'],$b['attempt']]);unset($workflow);
    return ['measured_job_seconds'=>$runtime,'measured_jobs'=>$measured,'unmeasured_jobs'=>$unknown,'job_queue_mean_seconds'=>$queue?round(array_sum($queue)/count($queue),1):null,'job_queue_samples'=>count($queue),
        'slowest_steps'=>$stepRows,'slowest_jobs'=>$slow,'recurring_failures'=>array_slice($recurring,0,8),'retries'=>$retries,'runner_usage'=>$runner,'workflow_history'=>array_values($workflows),'repeated_run_candidates'=>$repeated,
        'coverage_verified'=>false,'recommendations'=>$recommendations,'billing_verified'=>false];
}
function vp3_github_ci_cost_v1(int $seconds,?string $rate):array
{
    if($rate!==null&&!preg_match('/\A(?:0|[1-9][0-9]{0,2})(?:\.[0-9]{1,6})?\z/D',$rate))throw new DomainException('Enter an optional USD rate per measured job minute, from 0 to 999.999999.',422);
    return ['currency'=>'USD','rate_per_job_minute'=>$rate,'amount'=>$rate===null?null:round($seconds/60*(float)$rate,4),'billing_verified'=>false,
        'meaning'=>'Illustrative estimate from measured job runtime and your flat rate. Excludes rounding, runner multipliers, included allowances, storage and unmeasured work; not a GitHub bill.'];
}
