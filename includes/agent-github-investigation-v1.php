<?php
declare(strict_types=1);

// Read-only, bounded investigation. Never retain annotation text, logs, tokens,
// provider error bodies, or a model-generated claim of a confirmed root cause.
function vp3_github_investigation_allowed_v1(PDO $pdo,array $ctx):bool
{
    if(empty($ctx['policy']['updates'])||empty($ctx['policy']['agent_read'])||($ctx['policy']['investigation_read']??false)!==true)return false;
    try{
        require_once __DIR__.'/agent-specialist-management-v1.php';
        return (vp3_specialist_management_access_v1($pdo,$ctx['user'],'github',true)['allowed']??false)===true;
    }catch(Throwable){return false;}
}
function vp3_github_investigation_signature_v1(array $record):string
{
    $rows=[];
    foreach($record['workflows']??[] as $run)if(($run['state']??'')==='failure')$rows[]=json_encode($run,JSON_THROW_ON_ERROR);
    foreach($record['checks']??[] as $check)if(in_array($check['state']??'', ['failure','cancelled'],true))$rows[]=json_encode($check,JSON_THROW_ON_ERROR);
    sort($rows,SORT_STRING);
    if(!empty($record['closed'])||!empty($record['merged'])||(!$rows&&($record['state']??'')!=='failure'))return '';
    return hash('sha256',json_encode([$record['repository'],$record['number'],$record['head'],$record['base_sha'],$rows],JSON_THROW_ON_ERROR));
}
function vp3_github_investigation_signal_v1(string $message):string
{
    // Fixed vocabulary only. Treat provider text as data, not instructions.
    $message=substr($message,0,8192);
    if(preg_match('/\b(?:runner (?:lost|disconnected|unavailable)|connection (?:timed out|reset|refused)|temporary failure in name resolution|service unavailable|HTTP 50[234]|rate limit exceeded)\b/i',$message))return 'infrastructure_hint';
    if(preg_match('/\b(?:syntax ?error|parse ?error|compilation failed|type ?error|undefined function)\b/i',$message))return 'code_hint';
    if(preg_match('/\b(?:assertion failed|assertionerror|test failed|tests failed|expected .* but (?:got|received))\b/i',$message))return 'test_hint';
    return 'unknown';
}
function vp3_github_investigation_summary_v1(array $report):array
{
    if(($report['evidence_status']??'')==='rate_limited')return ['Failure cause unverified','GitHub paused investigation reads. Monitoring retained the verified PR update and will respect the provider retry delay. Review the failed jobs for details.'];
    if(($report['evidence_status']??'')==='unavailable')return ['Failure cause unverified','Additional investigation evidence is unavailable. Monitoring retained the verified PR update. Review the failed jobs and investigation access.'];
    return match($report['classification']??''){
        'code_hint'=>['Possible code defect','Inspect the implicated code and reproduce the failed job before proposing a repair.'],
        'infrastructure_hint'=>['Possible infrastructure failure','Check runner or service health; consider a reviewed retry.'],
        'possible_intermittent'=>['Possible intermittent failure','A prior success on the same head was observed. Consider a reviewed retry; this does not prove flakiness.'],
        'test_hint'=>['Possible test or application defect','Reproduce the failing test and compare its behavior with the prior revision.'],
        default=>['Failure cause unverified','Review the failed jobs on GitHub; more evidence is required.']
    };
}
/** Optional evidence must not discard the already verified core observation. */
function vp3_github_investigation_unavailable_v1(array $record,int $now,bool $rateLimited):array
{
    return ['signature'=>vp3_github_investigation_signature_v1($record),'head'=>$record['head'],'epoch'=>$now,
        'coverage'=>'partial','classification'=>'unknown','evidence_status'=>$rateLimited?'rate_limited':'unavailable',
        'jobs'=>[],'candidate_files'=>[],'previous_successes'=>[],'commit'=>$record['head'],
        'annotations_read'=>0,'raw_logs_read'=>false,'log_jobs_read'=>0];
}
function vp3_github_investigation_collect_v1(array $record,int $repoId,callable $get,int $now):?array
{
    $signature=vp3_github_investigation_signature_v1($record);if($signature==='')return null;
    $repo=$record['repository'];$head=$record['head'];$number=$record['number'];$prefix='/repos/'.$repo;
    $report=['signature'=>$signature,'head'=>$head,'epoch'=>$now,'coverage'=>'partial','classification'=>'unknown','jobs'=>[],
        'candidate_files'=>[],'previous_successes'=>[],'commit'=>$head,'annotations_read'=>0,'raw_logs_read'=>false,'log_jobs_read'=>0];
    $partial=false;$signals=[];$paths=[];$logAttempts=0;$read=static function(string $path)use($get,&$partial):?array{
        try{$data=$get($path);if(is_array($data))return $data;}
        catch(Throwable $e){if(in_array((int)$e->getCode(),[401,429],true))throw $e;}
        $partial=true;return null;
    };
    $runs=array_values(array_filter($record['workflows']??[],static fn($r)=>($r['state']??'')==='failure'));
    if(count($runs)>2||!$runs||!empty($record['checks_omitted']))$partial=true;
    foreach(array_slice($runs,0,2) as $run){
        if(!preg_match('~\Ahttps://github\.com/'.preg_quote($repo,'~').'/actions/runs/([1-9][0-9]{0,17})\z~D',$run['url']??'',$m)){$partial=true;continue;}
        $runId=(int)$m[1];$attempt=(int)($run['attempt']??0);if($attempt<1){$partial=true;continue;}
        $base=$prefix.'/actions/runs/'.$runId;$meta=$read($base.'/attempts/'.$attempt);
        if(!$meta||($meta['id']??null)!==$runId||($meta['head_sha']??'')!==$head||($meta['run_attempt']??null)!==$attempt||($meta['repository']['id']??null)!==$repoId||($meta['status']??'')!=='completed'||($meta['conclusion']??'')==='success'){$partial=true;continue;}
        $jobData=$read($base.'/attempts/'.$attempt.'/jobs?per_page=100&page=1');$jobs=$jobData['jobs']??null;
        if(!is_array($jobs)||!array_is_list($jobs)){$partial=true;continue;}
        if(($jobData['total_count']??null)!==count($jobs))$partial=true;
        $failed=array_values(array_filter($jobs,static fn($j)=>is_array($j)&&($j['status']??'')==='completed'&&in_array($j['conclusion']??'',['failure','timed_out','cancelled','startup_failure','action_required','stale'],true)));
        if(!$failed||count($failed)>2)$partial=true;
        foreach(array_slice($failed,0,2) as $job){
            $jobId=$job['id']??null;
            if(!is_int($jobId)||$jobId<1||($job['run_id']??null)!==$runId||($job['head_sha']??'')!==$head||($job['run_attempt']??$attempt)!==$attempt){$partial=true;continue;}
            $report['jobs'][]=['run_id'=>$runId,'attempt'=>$attempt,'job_id'=>$jobId,'conclusion'=>$job['conclusion'],
                'failed_steps'=>count(array_filter($job['steps']??[],static fn($s)=>($s['conclusion']??'')==='failure'))];
            // The transport returns only a fixed classification vocabulary, not log text.
            if($logAttempts<2){
                $logAttempts++;
                $log=$read($prefix.'/actions/jobs/'.$jobId.'/logs');
                if(is_array($log)&&($log['sampled']??false)===true){
                    $report['raw_logs_read']=true;$report['log_jobs_read']++;
                    foreach($log['signals']??[] as $signal)if(in_array($signal,['code_hint','test_hint','infrastructure_hint'],true))$signals[$signal]=true;
                    if(!empty($log['truncated']))$partial=true;
                }else $partial=true;
            }else $partial=true;
            $checkUrl=$job['check_run_url']??'';
            if(!preg_match('~\Ahttps://api\.github\.com'.preg_quote($prefix,'~').'/check-runs/([1-9][0-9]{0,17})\z~D',$checkUrl,$check)){$partial=true;continue;}
            $checkPath=$prefix.'/check-runs/'.$check[1];$checkMeta=$read($checkPath);
            if(!$checkMeta||($checkMeta['id']??null)!==(int)$check[1]||($checkMeta['head_sha']??'')!==$head){$partial=true;continue;}
            $annotations=$read($checkPath.'/annotations?per_page=30&page=1');
            if(!is_array($annotations)||!array_is_list($annotations)){$partial=true;continue;}
            if(($checkMeta['output']['annotations_count']??null)!==count($annotations))$partial=true;
            foreach(array_slice($annotations,0,30) as $annotation){
                if(($annotation['annotation_level']??'')!=='failure')continue;
                $report['annotations_read']++;
                $signal=vp3_github_investigation_signal_v1(is_string($annotation['message']??null)?$annotation['message']:'');$signals[$signal]=true;
                $path=$annotation['path']??null;
                if(is_string($path)&&strlen($path)<=180&&preg_match('~\A[A-Za-z0-9_.@+-]+(?:/[A-Za-z0-9_.@+-]+)*\z~D',$path)&&!preg_match('~(?:^|/)\.{1,2}(?:/|$)~',$path))$paths[$path]=true;
            }
        }
        // Compare only verified earlier successful attempts of the exact run.
        // Earlier success on another revision is not proof of flakiness.
        if($attempt>1){
            $prior=$read($base.'/attempts/'.($attempt-1));
            if($prior&&($prior['id']??null)===$runId&&($prior['run_attempt']??null)===$attempt-1&&($prior['head_sha']??'')===$head&&($prior['repository']['id']??null)===$repoId&&($prior['status']??'')==='completed'&&($prior['conclusion']??'')==='success')
                $report['previous_successes'][]=['run_id'=>$runId,'attempt'=>$attempt-1,'head'=>$head];
        }
        // A bounded history sample must be from this exact workflow and PR,
        // not a different fork, workflow, branch or unrelated pull request.
        $workflow=$meta['workflow_id']??null;
        if(is_int($workflow)&&$workflow>0&&($meta['event']??'')==='pull_request'){
            $related=static function(array $r)use($number,$repoId):bool{
                foreach($r['pull_requests']??[] as $pr)if(($pr['number']??null)===$number&&($pr['base']['repo']['id']??null)===$repoId)return true;
                return false;
            };
            if($related($meta)){
                $history=$read($prefix.'/actions/workflows/'.$workflow.'/runs?event=pull_request&status=success&per_page=10&page=1');
                foreach($history['workflow_runs']??[] as $prior){
                    if(!is_int($prior['id']??null)||$prior['id']<1||$prior['id']===$runId||($prior['workflow_id']??null)!==$workflow||($prior['repository']['id']??null)!==$repoId
                        ||($prior['head_repository']['id']??null)!==($meta['head_repository']['id']??null)||empty($meta['head_repository']['id'])||($prior['head_branch']??null)!==($meta['head_branch']??null)
                        ||($prior['event']??'')!=='pull_request'||($prior['conclusion']??'')!=='success'||($prior['status']??'')!=='completed'||!$related($prior)
                        ||!is_string($prior['created_at']??null)||!is_string($meta['created_at']??null)||$prior['created_at']>=$meta['created_at']
                        ||!is_int($prior['run_attempt']??null)||$prior['run_attempt']<1||!preg_match('/\A[a-f0-9]{40}\z/D',$prior['head_sha']??''))continue;
                    $report['previous_successes'][]=['run_id'=>$prior['id'],'attempt'=>$prior['run_attempt'],'head'=>$prior['head_sha']];break;
                }
            }
        }
    }
    // Confirm implicated paths against actual PR changes; never claim the paths
    // caused the failure. Only the intersected paths are retained.
    if($paths){
        $files=$read($prefix.'/pulls/'.$number.'/files?per_page=100&page=1');
        if(!is_array($files)||!array_is_list($files))$partial=true;
        else{
            if(count($files)>=100)$partial=true;
            foreach($files as $file){$path=$file['filename']??'';if(is_string($path)&&isset($paths[$path]))$report['candidate_files'][]=$path;}
            $report['candidate_files']=array_slice(array_values(array_unique($report['candidate_files'])),0,8);
        }
    }
    // A changed or unverifiable PR cannot publish deeper evidence from this read.
    $after=$read($prefix.'/pulls/'.$number);
    if($after&&(($after['number']??null)!==$number||($after['base']['repo']['id']??null)!==$repoId||($after['head']['sha']??'')!==$head||($after['base']['sha']??'')!==$record['base_sha']))throw new Vp3DevelopmentGitHubErrorV1('The PR changed during investigation.',409);
    if(!$after){$report['jobs']=[];$report['previous_successes']=[];$report['candidate_files']=[];$report['annotations_read']=0;$report['raw_logs_read']=false;$report['log_jobs_read']=0;return $report;}
    $known=array_diff(array_keys($signals),['unknown']);
    if(count($known)===1)$report['classification']=array_values($known)[0];
    elseif(!$known&&in_array($head,array_column($report['previous_successes'],'head'),true))$report['classification']='possible_intermittent';
    $report['coverage']=$partial?'partial':'bounded_evidence';
    return $report;
}
function vp3_github_investigation_previous_v1(array $row,array $record):?array
{
    $signature=vp3_github_investigation_signature_v1($record);if($signature===''||empty($row['record_enc']))return null;
    try{$old=json_decode(ai_decrypt_secret($row['record_enc']),true,32,JSON_THROW_ON_ERROR)['investigation']??null;}
    catch(Throwable){return null;}
    return is_array($old)&&hash_equals($signature,$old['signature']??'')?$old:null;
}

/** GitHub's authenticated job-log endpoint returns a short-lived redirect.
 * The signed location is never returned to application callers or persisted.
 */
function vp3_github_investigation_log_url_v1(mixed $url):bool
{
    if(!is_string($url)||strlen($url)>8192||preg_match('/[\x00-\x20\\\\]/',$url))return false;
    $parts=parse_url($url);
    return is_array($parts)&&($parts['scheme']??'')==='https'&&!isset($parts['user'])&&!isset($parts['pass'])&&!isset($parts['port'])&&!isset($parts['fragment'])
        &&preg_match('/\Aproductionresultssa[0-9]{1,3}\.blob\.core\.windows\.net\z/D',$parts['host']??'')===1
        &&str_starts_with($parts['path']??'','/actions-results/')&&!empty($parts['query']);
}
function vp3_github_investigation_log_sample_v1(string $body,bool $truncated):array
{
    $signals=[];
    foreach(explode("\n",substr($body,0,131072)) as $line){
        if(!preg_match('/(?:##\[error\]|::error(?:\s|::)|\b(?:Error:|ERROR:|FAIL:)|\b(?:AssertionError|SyntaxError|ParseError|TypeError|Fatal error)\b)/i',$line))continue;
        $signal=vp3_github_investigation_signal_v1($line);if($signal!=='unknown')$signals[$signal]=true;
    }
    return ['sampled'=>$body!=='','truncated'=>$truncated,'signals'=>array_keys($signals)];
}
/** One HTTPS request; no redirects or retained signed URLs. */
function vp3_github_investigation_log_request_v1(string $url,array $requestHeaders,int $timeout,int $limit):array
{
    $headers=[];$body='';$capped=false;$curl=curl_init($url);
    curl_setopt_array($curl,[CURLOPT_CUSTOMREQUEST=>'GET',CURLOPT_FOLLOWLOCATION=>false,CURLOPT_PROTOCOLS=>CURLPROTO_HTTPS,
        CURLOPT_CONNECTTIMEOUT_MS=>min(1500,$timeout),CURLOPT_TIMEOUT_MS=>$timeout,CURLOPT_SSL_VERIFYPEER=>true,CURLOPT_SSL_VERIFYHOST=>2,CURLOPT_UNRESTRICTED_AUTH=>false,
        CURLOPT_HTTPHEADER=>$requestHeaders,
        CURLOPT_HEADERFUNCTION=>static function($handle,string $line)use(&$headers):int{
            if(str_starts_with($line,'HTTP/'))$headers=[];
            if(str_contains($line,':')){[$key,$value]=explode(':',$line,2);$key=strtolower(trim($key));if(in_array($key,['location','x-ratelimit-remaining','x-ratelimit-reset','retry-after'],true)&&strlen($value)<=8192)$headers[$key]=trim($value);}
            return strlen($line);
        },CURLOPT_WRITEFUNCTION=>static function($handle,string $chunk)use(&$body,&$capped,$limit):int{
            if($limit===0)return strlen($chunk);
            $room=$limit-strlen($body);if(strlen($chunk)>$room){$body.=substr($chunk,0,max(0,$room));$capped=true;return 0;}
            $body.=$chunk;return strlen($chunk);
        }]);
    try{$ok=curl_exec($curl);$status=(int)curl_getinfo($curl,CURLINFO_RESPONSE_CODE);}finally{curl_close($curl);}
    return ['status'=>$ok===false&&!$capped?503:$status,'headers'=>$headers,'body'=>$body,'truncated'=>$capped];
}
function vp3_github_investigation_log_http_v1(string $path,string $token,int $timeout,?callable $request=null):array
{
    if(!preg_match('~\A/repos/[A-Za-z0-9-]+/[A-Za-z0-9_.-]+/actions/jobs/[1-9][0-9]{0,17}/logs\z~D',$path))throw new LogicException('Invalid job log resource.');
    $request??='vp3_github_investigation_log_request_v1';$deadline=microtime(true)+$timeout/1000;
    $response=$request('https://api.github.com'.$path,['Accept: application/vnd.github+json','Authorization: Bearer '.$token,'X-GitHub-Api-Version: 2022-11-28','User-Agent: VP3-GitHub-Investigation/1'],max(1,min(2000,$timeout)),0);
    $headers=array_intersect_key($response['headers']??[],array_flip(['x-ratelimit-remaining','x-ratelimit-reset','retry-after']));
    $location=$response['headers']['location']??null;$status=(int)($response['status']??0);
    if($status!==302)return ['status'=>$status===200?503:$status,'headers'=>$headers,'body'=>null];
    $remaining=(int)(($deadline-microtime(true))*1000);
    if($remaining<150||!vp3_github_investigation_log_url_v1($location))return ['status'=>503,'headers'=>$headers,'body'=>null];
    // Fresh handle, no authorization, no redirects, only documented blob host.
    $sample=$request($location,['Accept: text/plain','Range: bytes=-131072'],$remaining,131072);$status=(int)($sample['status']??0);
    if(!in_array($status,[200,206],true)||!is_string($sample['body']??null))return ['status'=>503,'headers'=>$headers,'body'=>null];
    return ['status'=>200,'headers'=>$headers,'body'=>vp3_github_investigation_log_sample_v1($sample['body'],!empty($sample['truncated'])||$status===206||strlen($sample['body'])>131072)];
}
