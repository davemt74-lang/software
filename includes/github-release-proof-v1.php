<?php
declare(strict_types=1);
require_once __DIR__.'/github-release-package-v1.php';

/** Complete, bounded discovery: a short page with an unmet total is an error, never zero passing checks. */
function vp3_github_release_pages_v1(callable $get,string $path,string $field):array
{
    $all=[];$total=null;$seen=[];
    for($page=1;$page<=5;$page++){
        $data=$get($path.(str_contains($path,'?')?'&':'?').'per_page=100&page='.$page);$rows=$data[$field]??null;
        if(!is_array($rows)||!array_is_list($rows)||!is_int($data['total_count']??null)||$data['total_count']<0||$total!==null&&$data['total_count']!==$total)throw new DomainException('Release evidence discovery is incomplete or changed during pagination.',409);
        $total=$data['total_count'];foreach($rows as $row){if(!is_array($row)||!is_int($row['id']??null)||$row['id']<1||isset($seen[$row['id']]))throw new DomainException('Release discovery contains duplicate or unknown records.',409);$seen[$row['id']]=true;}$all=array_merge($all,$rows);
        if(count($all)===$total)return $all;
        if(count($all)>$total||count($rows)<100)throw new DomainException('Release evidence discovery is incomplete.',409);
    }
    throw new DomainException('Release evidence exceeds the complete-discovery budget.',409);
}
/** The dedicated workspace workflow replaced the old combined gate. Keep the original
 * requirements for older policies. A shared or incomplete change set needs both runs. */
function vp3_github_release_required_runs_v1(array $policy,array $commit): array
{
    $required=$policy['required_workflows'];
    $peer='.github/workflows/homeserver-runtime-journey.yml';
    if($policy['product']!=='cloud'||!in_array('.github/workflows/cloud-workspace.yml',$required,true)
        ||in_array($peer,$required,true))return $required;
    $both=[...$required,$peer];
    $files=$commit['files']??null;
    if(!is_array($files)||!array_is_list($files)||!$files||count($files)>=300)return $both;
    foreach($files as $file){
        if(!is_array($file)||!is_string($file['filename']??null)||$file['filename']===''
            ||(($file['status']??'')==='renamed'&&empty($file['previous_filename'])))return $both;
        foreach([$file['filename'],$file['previous_filename']??''] as $path){
            if(!is_string($path)||$path==='VP3_LINKED_RELEASE.json'
                ||preg_match('~(?:^|/)(?:homeserver|transfer|connection_lifecycle|agent-initiative-homeserver|workspace-sync)~D',$path))return $both;
        }
    }
    return $required;
}

function vp3_github_release_sha_v1(mixed $sha):string
{if(!is_string($sha)||!preg_match('/\A[a-f0-9]{40}\z/D',$sha))throw new DomainException('Choose an exact Git commit.',422);return $sha;}
function vp3_github_release_run_v1(array $run,int $id,int $repository,string $branch,string $head):array
{
    if(($run['id']??null)!==$id||($run['head_sha']??null)!==$head||($run['repository']['id']??null)!==$repository||($run['head_repository']['id']??null)!==$repository||($run['head_branch']??null)!==$branch
        ||!in_array($run['event']??null,['push','workflow_dispatch'],true)||!is_int($run['workflow_id']??null)||$run['workflow_id']<1||!is_int($run['run_attempt']??null)||$run['run_attempt']<1
        ||!is_int($run['check_suite_id']??null)||$run['check_suite_id']<1||!is_string($run['path']??null)||!preg_match('~\A\.github/workflows/[A-Za-z0-9_.-]+\.ya?ml\z~D',$run['path'])||!is_string($run['created_at']??null)||!preg_match('/\A[0-9]{4}-[0-9]{2}-[0-9]{2}T[0-9]{2}:[0-9]{2}:[0-9]{2}Z\z/D',$run['created_at'])||strtotime($run['created_at'])===false)throw new DomainException('A workflow run does not belong to the reviewed default-branch revision.',409);
    return ['check_suite_id'=>$run['check_suite_id'],'id'=>$id,'workflow_id'=>$run['workflow_id'],'path'=>$run['path'],'event'=>$run['event'],'attempt'=>$run['run_attempt'],'created_at'=>$run['created_at'],'status'=>$run['status']??'unknown','conclusion'=>$run['conclusion']??null];
}
/** Read merged source, policy, PR ancestry, complete CI and exact producer artifact. No writes or deployment authority. */
function vp3_github_release_inspect_v1(array $context,callable $transport):array
{
    $calls=0;$get=static function(string $path)use($transport,&$calls):array{if(++$calls>80)throw new DomainException('Release inspection exceeded its read budget.',409);return $transport($path);};
    $repository=$context['repository'];$id=$context['repository_id'];$prefix='/repos/'.$repository;
    $repo=$get($prefix);if(($repo['id']??null)!==$id||!is_string($repo['default_branch']??null)||!preg_match('~\A[A-Za-z0-9][A-Za-z0-9_./-]{0,149}\z~D',$repo['default_branch'])||str_contains($repo['default_branch'],'..'))throw new DomainException('The repository identity or default branch could not be verified.',409);
    $branch=$repo['default_branch'];$branchPath=$prefix.'/branches/'.rawurlencode($branch);$before=$get($branchPath);$head=vp3_github_release_sha_v1($before['commit']['sha']??null);
    if(($before['name']??null)!==$branch)throw new DomainException('GitHub returned a different branch.',409);
    $commit=$get($prefix.'/commits/'.$head);if(($commit['sha']??null)!==$head)throw new DomainException('The release commit identity changed.',409);$treeSha=vp3_github_release_sha_v1($commit['commit']['tree']['sha']??null);
    $file=$get($prefix.'/contents/VP3_RELEASE_POLICY.json?ref='.$head);
    if(($file['path']??null)!=='VP3_RELEASE_POLICY.json'||($file['type']??null)!=='file'||($file['encoding']??null)!=='base64'||!is_string($file['content']??null)||strlen($file['content'])>50000)throw new DomainException('A bounded committed release policy is required.',409);
    $raw=base64_decode(str_replace(["\n","\r"],'',$file['content']),true);if(!is_string($raw)||strlen($raw)>32000||($file['sha']??null)!==sha1('blob '.strlen($raw)."\0".$raw))throw new DomainException('Release policy bytes do not match the committed blob.',409);
    $policy=vp3_github_release_policy_v1(json_decode($raw,true,16,JSON_THROW_ON_ERROR));if($policy['branch']!==$branch)throw new DomainException('The release policy does not select the repository default branch.',409);
    $required=vp3_github_release_required_runs_v1($policy,$commit);
    $sourceFiles=vp3_github_release_tree_v1($get($prefix.'/git/trees/'.$treeSha.'?recursive=1'),$treeSha);
    if(($sourceFiles['VP3_RELEASE_POLICY.json']??null)!==$file['sha']||array_diff(array_merge($required,[$policy['packager_workflow']],$policy['upgrade_notes']),array_keys($sourceFiles)))throw new DomainException('Release policy references are missing from the exact committed source.',409);
    $prs=[];
    if(!$context['members']||count($context['members'])>10)throw new DomainException('Choose a bounded original PR watch group.',422);
    foreach($context['members'] as $member){
        $number=$member['number'];$pr=$get($prefix.'/pulls/'.$number);
        if(($pr['number']??null)!==$number||($pr['base']['repo']['id']??null)!==$id||($pr['base']['ref']??null)!==$branch||($pr['head']['sha']??null)!==$member['head']||($pr['merged']??null)!==true||($pr['state']??null)!=='closed')throw new DomainException('Every selected PR must have its exact watched head merged into the default branch.',409);
        $merge=vp3_github_release_sha_v1($pr['merge_commit_sha']??null);$comparison=$get($prefix.'/compare/'.$merge.'...'.$head.'?per_page=1');
        if(($comparison['base_commit']['sha']??null)!==$merge||($comparison['merge_base_commit']['sha']??null)!==$merge||!in_array($comparison['status']??null,['ahead','identical'],true)||($comparison['behind_by']??null)!==0||$comparison['status']==='identical'&&$merge!==$head)throw new DomainException('The release commit does not prove inclusion of every required merged PR.',409);
        $prs[]=['number'=>$number,'title'=>vp3_dev_pr_text_v1($pr['title']??'',180),'head'=>$member['head'],'merge_commit'=>$merge,'watch_id'=>$member['watch_id']];
    }
    $checks=vp3_github_release_pages_v1($get,$prefix.'/commits/'.$head.'/check-runs?filter=latest','check_runs');
    $listed=vp3_github_release_pages_v1($get,$prefix.'/actions/runs?head_sha='.$head,'workflow_runs');$ids=[];
    foreach($listed as $run){if(!is_int($run['id']??null)||$run['id']<1||($run['head_sha']??null)!==$head)throw new DomainException('Workflow discovery includes an unknown run or a different revision.',409);$ids[$run['id']]=true;}
    foreach($checks as $check){
        if(!is_int($check['id']??null)||$check['id']<1||($check['head_sha']??null)!==$head||!is_string($check['name']??null))throw new DomainException('Current check discovery is incomplete or belongs to another head.',409);
        if(preg_match('~\Ahttps://github\.com/'.preg_quote($repository,'~').'/actions/runs/([1-9][0-9]{0,15})(?:/job/[1-9][0-9]{0,15})?\z~D',$check['details_url']??'',$match))$ids[(int)$match[1]]=true;
    }
    if(!$checks||!$ids||count($ids)>32)throw new DomainException('Complete current-head checks and workflow runs are required for release review.',409);
    $runs=[];$latest=[];
    foreach(array_keys($ids) as $runId){$row=vp3_github_release_run_v1($get($prefix.'/actions/runs/'.$runId),$runId,$id,$branch,$head);$runs[$runId]=$row;$key=$row['workflow_id'].':'.$row['event'];if(!isset($latest[$key])||[$row['created_at'],$row['id']]>[$latest[$key]['created_at'],$latest[$key]['id']])$latest[$key]=$row;}
    $currentIds=array_fill_keys(array_column($latest,'id'),true);$paths=[];$checkRows=[];$named=[];
    foreach($latest as $run){if($run['status']!=='completed'||$run['conclusion']!=='success')throw new DomainException('A current applicable workflow has not succeeded. Release approval remains blocked.',409);$paths[$run['path']]=true;}
    if(array_diff($required,array_keys($paths)))throw new DomainException('A required release workflow is absent on this exact commit.',409);
    foreach($checks as $check){
        $runId=null;if(preg_match('~\Ahttps://github\.com/'.preg_quote($repository,'~').'/actions/runs/([1-9][0-9]{0,15})(?:/job/[1-9][0-9]{0,15})?\z~D',$check['details_url']??'',$match))$runId=(int)$match[1];
        if($runId!==null&&!isset($currentIds[$runId]))continue;
        if($runId!==null&&($check['check_suite']['id']??null)!==$runs[$runId]['check_suite_id'])throw new DomainException('A check does not belong to its claimed workflow suite.',409);
        if(($check['status']??null)!=='completed'||($check['conclusion']??null)!=='success')throw new DomainException('A current check is missing, unfinished, skipped or unsuccessful.',409);
        $name=vp3_dev_pr_text_v1($check['name'],180);if($runId!==null)$named[$check['name']]=true;$checkRows[]=['id'=>$check['id'],'name'=>$name,'run_id'=>$runId];
    }
    if(array_diff($policy['required_checks'],array_keys($named)))throw new DomainException('A configured native, database or browser release check is absent.',409);
    $legacy=$get($prefix.'/commits/'.$head.'/status?per_page=100');
    if(($legacy['sha']??null)!==$head||!is_int($legacy['total_count']??null)||!is_array($legacy['statuses']??null)||!array_is_list($legacy['statuses'])||$legacy['total_count']!==count($legacy['statuses'])||$legacy['total_count']>100)throw new DomainException('Complete legacy commit statuses could not be verified.',409);
    foreach($legacy['statuses'] as $status)if(($status['state']??null)!=='success')throw new DomainException('A legacy release status is unfinished or unsuccessful.',409);
    $producers=array_values(array_filter($latest,static fn($run)=>$run['path']===$policy['packager_workflow']));if(count($producers)!==1)throw new DomainException('One unambiguous successful official package producer is required.',409);
    $producer=$producers[0];$artifacts=vp3_github_release_pages_v1($get,$prefix.'/actions/runs/'.$producer['id'].'/artifacts','artifacts');$matches=array_values(array_filter($artifacts,static fn($row)=>($row['name']??null)===$policy['artifact_name']));
    if(count($matches)!==1)throw new DomainException('The complete official package artifact is missing or ambiguous.',409);
    $artifact=$matches[0];if(!is_int($artifact['id']??null)||$artifact['id']<1)throw new DomainException('The package artifact identity is invalid.',409);
    $artifactId=$artifact['id'];$artifact=$get($prefix.'/actions/artifacts/'.$artifactId);$origin=$artifact['workflow_run']??[];
    if(($artifact['id']??null)!==$artifactId||($artifact['name']??null)!==$policy['artifact_name']||($artifact['expired']??null)!==false||($origin['id']??null)!==$producer['id']||($origin['repository_id']??null)!==$id||($origin['head_repository_id']??null)!==$id||($origin['head_branch']??null)!==$branch||($origin['head_sha']??null)!==$head
        ||!is_int($artifact['size_in_bytes']??null)||$artifact['size_in_bytes']<1||$artifact['size_in_bytes']>VP3_GITHUB_RELEASE_ZIP_MAX_V1||!preg_match('/\Asha256:([a-f0-9]{64})\z/D',$artifact['digest']??'',$digest))throw new DomainException('The artifact is expired, unverified or belongs to another producer/source.',409);
    $after=$get($branchPath);if(($after['name']??null)!==$branch||($after['commit']['sha']??null)!==$head)throw new DomainException('The default branch advanced during release review. Review its new exact source.',409);
    $orderedRuns=array_values($latest);usort($orderedRuns,static fn($a,$b)=>[$a['workflow_id'],$a['event'],$a['id']]<=>[$b['workflow_id'],$b['event'],$b['id']]);usort($checkRows,static fn($a,$b)=>$a['id']<=>$b['id']);
    return ['contract'=>'vp3.github.release-proof.v1','repository'=>$repository,'repository_id'=>$id,'branch'=>$branch,'commit'=>$head,'tree_sha'=>$treeSha,'policy'=>$policy,'policy_blob_sha1'=>$file['sha'],
        'prs'=>$prs,'runs'=>$orderedRuns,'checks'=>$checkRows,'legacy_status_count'=>count($legacy['statuses']),'producer'=>$producer,'artifact_id'=>$artifact['id'],'package_sha256'=>$digest[1],
        'artifact_bytes'=>$artifact['size_in_bytes'],'source_files'=>$sourceFiles,'observed_epoch'=>time(),'read_count'=>$calls,'branch_rules_certified'=>false,'merge_authorized'=>false,'deployment_authorized'=>false];
}
function vp3_github_release_fingerprint_v1(array $proof):string
{
    unset($proof['observed_epoch'],$proof['read_count']);return hash('sha256',json_encode($proof,JSON_THROW_ON_ERROR|JSON_UNESCAPED_SLASHES));
}
