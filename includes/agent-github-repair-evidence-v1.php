<?php
declare(strict_types=1);

require_once __DIR__.'/agent-github-investigation-v1.php';

/** Only structured, bounded evidence crosses from GitHub into the native queue. */
function vp3_github_repair_evidence_v1(array $record,array $report,array $origin):array
{
    $sha=static fn(mixed $value):bool=>is_string($value)&&preg_match('/\A[a-f0-9]{40}\z/D',$value)===1;
    $positive=static fn(mixed $value):bool=>is_int($value)&&$value>0&&$value<=9007199254740991;
    if(!is_string($record['repository']??null)||!preg_match('~\A[A-Za-z0-9-]+/[A-Za-z0-9_.-]+\z~D',$record['repository'])
        ||!$positive($record['number']??null)||!$sha($record['head']??null)||!$sha($record['base_sha']??null)
        ||($record['state']??'')!=='failure'||!empty($record['closed'])||!empty($record['merged'])
        ||!hash_equals(vp3_github_investigation_signature_v1($record),(string)($report['signature']??''))
        ||($report['head']??null)!==$record['head']||($report['commit']??null)!==$record['head'])
        throw new DomainException('Review the current failed PR and investigation before assigning a repair.',409);
    foreach(['owner_user_id','conversation_id','repository_id'] as $key)if(!$positive($origin[$key]??null))throw new DomainException('Choose the original private GitHub watch.',422);
    if(!is_int($origin['agent_id']??null)||$origin['agent_id']<0||$origin['agent_id']>9007199254740991
        ||!is_string($origin['watch_id']??null)||preg_match('/\A[a-f0-9]{32}\z/D',$origin['watch_id'])!==1)
        throw new DomainException('Choose the original private GitHub watch.',422);
    $jobs=[];$prior=[];$files=[];
    foreach(array_slice(is_array($report['jobs']??null)?$report['jobs']:[],0,4) as $job){
        if(!is_array($job)||!$positive($job['run_id']??null)||!$positive($job['job_id']??null)||!$positive($job['attempt']??null))continue;
        $jobs[]=['run_id'=>$job['run_id'],'attempt'=>$job['attempt'],'job_id'=>$job['job_id'],
            'url'=>'https://github.com/'.$record['repository'].'/actions/runs/'.$job['run_id'].'/job/'.$job['job_id']];
    }
    foreach(array_slice(is_array($report['previous_successes']??null)?$report['previous_successes']:[],0,2) as $success){
        if(!is_array($success)||!$positive($success['run_id']??null)||!$positive($success['attempt']??null)||!$sha($success['head']??null))continue;
        $prior[]=['run_id'=>$success['run_id'],'attempt'=>$success['attempt'],'head'=>$success['head'],
            'same_head'=>$success['head']===$record['head']];
    }
    foreach(array_slice(is_array($report['candidate_files']??null)?$report['candidate_files']:[],0,8) as $file){
        if(is_string($file)&&strlen($file)<=180&&preg_match('~\A[A-Za-z0-9_.@+-]+(?:/[A-Za-z0-9_.@+-]+)*\z~D',$file)
            &&!preg_match('~(?:^|/)\.{1,2}(?:/|$)~',$file))$files[]=$file;
    }
    $classification=in_array($report['classification']??null,['code_hint','test_hint','infrastructure_hint','possible_intermittent'],true)?$report['classification']:'unknown';
    [$finding,$approach]=vp3_github_investigation_summary_v1(['classification'=>$classification]);
    $missing=[];
    if(($report['coverage']??'')!=='bounded_evidence')$missing[]='The investigation has partial coverage.';
    if(!$jobs)$missing[]='Exact failed-job evidence is unavailable.';
    if(empty($report['raw_logs_read']))$missing[]='No job-log sample was available.';
    if(!$prior)$missing[]='No verified prior successful run was available.';
    if(!$files)$missing[]='No implicated path was verified against the changed PR files.';
    $workflows=[];
    foreach(array_slice(is_array($record['workflows']??null)?$record['workflows']:[],0,20) as $workflow){
        if(($workflow['state']??'')!=='failure'||!is_string($workflow['name']??null)||!is_string($workflow['url']??null)
            ||!preg_match('~\Ahttps://github\.com/'.preg_quote($record['repository'],'~').'/actions/runs/[1-9][0-9]{0,17}\z~D',$workflow['url']))continue;
        $workflows[]=['name'=>mb_substr(preg_replace('/[\x00-\x1f\x7f]/u',' ',$workflow['name'])??'',0,100),
            'url'=>$workflow['url'],'attempt'=>is_int($workflow['attempt']??null)?$workflow['attempt']:0];
    }
    return ['protocol'=>'vp3.github-repair-assignment.v1','repository'=>$record['repository'],'repository_id'=>$origin['repository_id'],
        'pr_number'=>$record['number'],'pr_url'=>'https://github.com/'.$record['repository'].'/pull/'.$record['number'],
        'head_sha'=>$record['head'],'base_sha'=>$record['base_sha'],'source_branch'=>is_string($record['branch']??null)?$record['branch']:'','workflows'=>$workflows,'failed_jobs'=>$jobs,
        'investigation_signature'=>$report['signature'],'finding'=>$finding,'classification'=>$classification,
        'candidate_files'=>array_values(array_unique($files)),'previous_successes'=>$prior,'recommended_approach'=>$approach,
        'confidence'=>'provisional','missing_evidence'=>$missing,
        'acceptance_tests'=>['Inspect the source at the exact assigned head and reproduce the recorded failing job when possible.',
            'Record unavailable dependencies or missing evidence; do not claim an unreproduced cause is confirmed.',
            'Test the proposed repair and the affected regression, including relevant permission and concurrency boundaries.',
            'Preserve concurrent work, return the exact tested commit and check results, and stage a private reviewable candidate.'],
        'origin'=>array_intersect_key($origin,array_flip(['owner_user_id','agent_id','conversation_id','watch_id'])),
        'authority'=>['investigate'=>true,'prepare_candidate'=>true,'publish'=>false,'merge'=>false,'deploy'=>false],
        'source_is_untrusted'=>true];
}

function vp3_github_repair_evidence_revision_v1(array $evidence):string
{
    return hash('sha256',json_encode($evidence,JSON_THROW_ON_ERROR|JSON_UNESCAPED_SLASHES));
}
