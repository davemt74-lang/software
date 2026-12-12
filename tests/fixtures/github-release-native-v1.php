<?php
declare(strict_types=1);
require_once __DIR__.'/github-dependencies-native-v1.php';
require_once __DIR__.'/../../includes/github-release-proof-v1.php';
function r10_build():array
{
    if(isset($GLOBALS['r10Build']))return $GLOBALS['r10Build'];$shared=(string)getenv('VP3_CSG_HTTP_ROOT');if($shared!==''&&is_file($shared.'/release-metadata.json'))return $GLOBALS['r10Build']=json_decode(file_get_contents($shared.'/release-metadata.json'),true,64,JSON_THROW_ON_ERROR);$root=$shared!==''?$shared.'/release-package':sys_get_temp_dir().'/vp3-github-release-fixture-'.bin2hex(random_bytes(6));mkdir($root,0700,true);
    $process=proc_open(['python3',dirname(__DIR__).'/github-release-manifest-v1.py','--fixture',$root],[0=>['pipe','r'],1=>['pipe','w'],2=>['pipe','w']],$pipes,dirname(__DIR__,2));
    if(!is_resource($process))throw new RuntimeException('Cannot start the native package fixture.');fclose($pipes[0]);$output=stream_get_contents($pipes[1]);$errors=stream_get_contents($pipes[2]);fclose($pipes[1]);fclose($pipes[2]);$status=proc_close($process);if($status!==0)throw new RuntimeException('Package fixture failed: '.$errors);
    $data=json_decode($output,true,64,JSON_THROW_ON_ERROR);if($shared!==''){file_put_contents($shared.'/release-metadata.json',json_encode($data,JSON_THROW_ON_ERROR));return $GLOBALS['r10Build']=$data;}register_shutdown_function(static function()use($root):void{$items=new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root,FilesystemIterator::SKIP_DOTS),RecursiveIteratorIterator::CHILD_FIRST);foreach($items as $item){if($item->isDir()&&!$item->isLink())rmdir($item->getPathname());else unlink($item->getPathname());}rmdir($root);});return $GLOBALS['r10Build']=$data;
}
function r10_fixture():array
{
    $f=gd_fixture();$data=r10_build();$GLOBALS['r10Reads']=[];$GLOBALS['r10Mode']='normal';$GLOBALS['r10Hook']=null;
    $paths=array_merge($data['policy']['required_workflows'],[$data['policy']['packager_workflow']]);$runs=[];
    foreach($paths as $position=>$path){$id=$position===count($paths)-1?501:100+$position;$runs[$id]=['id'=>$id,'workflow_id'=>$id,'run_attempt'=>$id===501?2:1,'head_sha'=>$data['commit'],'repository'=>['id'=>7],'head_repository'=>['id'=>7],'head_branch'=>'main','event'=>'push',
        'path'=>$path,'created_at'=>'2026-01-01T00:00:00Z','status'=>'completed','conclusion'=>'success','check_suite_id'=>$id+8000];}
    $GLOBALS['r10Runs']=$runs;
    $members=[];foreach($f['ids'] as $position=>$id)$members[]=['watch_id'=>$id,'number'=>17+$position,'head'=>csg_pr(17+$position)['head']['sha']];
    return $f+['build'=>$data,'release_context'=>['repository'=>'fixture/private-repo','repository_id'=>7,'members'=>$members]];
}
function r10_get(string $path):array
{
    $GLOBALS['r10Reads'][]=$path;if(is_callable($GLOBALS['r10Hook']??null))($GLOBALS['r10Hook'])($path);
    $d=r10_build();$mode=$GLOBALS['r10Mode'];$base='/repos/fixture/private-repo';$runs=$GLOBALS['r10Runs'];
    if($path===$base)return ['id'=>7,'full_name'=>'fixture/private-repo','default_branch'=>'main'];
    if($path===$base.'/branches/main')return ['name'=>'main','commit'=>['sha'=>$mode==='branch_changed'&&count(array_filter($GLOBALS['r10Reads'],static fn($p)=>$p===$base.'/branches/main'))>1?str_repeat('b',40):$d['commit']]];
    if($path===$base.'/commits/'.$d['commit'])return ['sha'=>$d['commit'],'commit'=>['tree'=>['sha'=>$d['tree_sha']]],'files'=>[['filename'=>'chat.php']]];
    if($path===$base.'/contents/VP3_RELEASE_POLICY.json?ref='.$d['commit'])return ['path'=>'VP3_RELEASE_POLICY.json','type'=>'file','encoding'=>'base64','sha'=>$d['source_files']['VP3_RELEASE_POLICY.json'],'content'=>base64_encode($d['policy_content'])];
    if($path===$base.'/git/trees/'.$d['tree_sha'].'?recursive=1')return array_replace($d['tree'],['truncated'=>$mode==='truncated_tree']);
    if(preg_match('~/pulls/(17|18|19)$~',$path,$m)){$pr=csg_pr((int)$m[1]);$pr['state']='closed';$pr['merged']=$mode!=='unmerged';$pr['merge_commit_sha']=$d['commit'];if($mode==='pr_changed')$pr['head']['sha']=str_repeat('f',40);return $pr;}
    if($path===$base.'/compare/'.$d['commit'].'...'.$d['commit'].'?per_page=1')return ['base_commit'=>['sha'=>$d['commit']],'merge_base_commit'=>['sha'=>$mode==='not_included'?str_repeat('c',40):$d['commit']],'behind_by'=>0,'ahead_by'=>0,'status'=>'identical'];
    if($path===$base.'/commits/'.$d['commit'].'/check-runs?filter=latest&per_page=100&page=1'){
        $checks=[];foreach($runs as $run){$names=$run['path']==='.github/workflows/gmail-composer-v1.yml'?$d['policy']['required_checks']:['Fixture required '.$run['id']];foreach($names as $i=>$name)$checks[]=['id'=>$run['id']*10+$i,'head_sha'=>$mode==='check_wrong_head'?str_repeat('e',40):$d['commit'],'name'=>$name,'check_suite'=>['id'=>$mode==='check_wrong_suite'?1:$run['check_suite_id']],
            'status'=>$mode==='check_pending'?'in_progress':'completed','conclusion'=>$mode==='check_skip'?'skipped':($mode==='check_fail'?'failure':'success'),'details_url'=>'https://github.com/fixture/private-repo/actions/runs/'.$run['id'].'/job/'.($run['id']*10+$i)];}
        if($mode==='missing_browser')$checks=array_values(array_filter($checks,static fn($c)=>$c['name']!=='Source picker, Chat recovery and reference-photo journeys'));
        if($mode==='no_checks')$checks=[];return ['total_count'=>$mode==='short_checks'?count($checks)+1:count($checks),'check_runs'=>$checks];
    }
    if($path===$base.'/actions/runs?head_sha='.$d['commit'].'&per_page=100&page=1')return ['total_count'=>$mode==='empty_run_list'?0:count($runs),'workflow_runs'=>$mode==='empty_run_list'?[]:array_values($runs)];
    if(preg_match('~/actions/runs/(\d+)$~',$path,$m)){$run=$runs[(int)$m[1]]??throw new LogicException('Unknown run.');if($mode==='run_pending')$run['status']='in_progress';if($mode==='run_wrong_head')$run['head_sha']=str_repeat('e',40);if($mode==='run_wrong_repo')$run['repository']['id']=99;if($mode==='run_wrong_event')$run['event']='pull_request';if($mode==='missing_required_workflow')$run['path']='.github/workflows/unrequired.yml';return $run;}
    if($path===$base.'/commits/'.$d['commit'].'/status?per_page=100')return ['sha'=>$d['commit'],'total_count'=>$mode==='legacy_overflow'?101:($mode==='legacy_failure'?1:0),'statuses'=>$mode==='legacy_failure'?[['state'=>'failure','context'=>'Native release']]:[]];
    $artifact=['id'=>901,'name'=>$d['policy']['artifact_name'],'expired'=>false,'size_in_bytes'=>filesize($d['archive']),'digest'=>'sha256:'.$d['package_sha256'],
        'workflow_run'=>['id'=>501,'repository_id'=>7,'head_repository_id'=>7,'head_branch'=>'main','head_sha'=>$d['commit']]];
    if($path===$base.'/actions/runs/501/artifacts?per_page=100&page=1')return ['total_count'=>$mode==='duplicate_artifact'?2:1,'artifacts'=>$mode==='duplicate_artifact'?[$artifact,array_replace($artifact,['id'=>902])]:[$artifact]];
    if($path===$base.'/actions/artifacts/901'){
        if($mode==='artifact_expired')$artifact['expired']=true;if($mode==='artifact_foreign')$artifact['workflow_run']['head_repository_id']=99;if($mode==='artifact_wrong_head')$artifact['workflow_run']['head_sha']=str_repeat('a',40);if($mode==='artifact_wrong_id')$artifact['id']=902;if($mode==='artifact_no_digest')unset($artifact['digest']);return $artifact;
    }
    throw new LogicException('Unexpected release metadata path: '.$path);
}
function r10_service():array
{
    require_once __DIR__.'/../../includes/github-release-management-v1.php';$f=r10_fixture();vp3_github_releases_install_v1($f['pdo']);$policy=vp3_github_grant_v1($f['pdo'],$f['owner'])['policy'];$policy['code_read']=true;vp3_github_save_setting_v1($f['pdo'],vp3_github_policy_key_v1(1),$policy);$GLOBALS['r10Downloads']=0;$GLOBALS['r10DownloadHook']=null;return $f;
}
function r10_http(string $path,string $token,int $timeout):array
{
    if(db()->inTransaction())throw new LogicException('Provider reads cannot hold DB locks.');
    if($GLOBALS['r10Mode']==='rate'&&str_contains($path,'/actions/'))return ['status'=>429,'headers'=>['retry-after'=>'600'],'body'=>['message'=>'PRIVATE_PROVIDER_BODY']];
    return ['status'=>200,'headers'=>['x-ratelimit-remaining'=>'4000'],'body'=>r10_get($path)];
}
function r10_download(array $proof,string $token,string $target,callable $guard):void
{
    if(db()->inTransaction())throw new LogicException('Package streaming cannot hold DB locks.');$GLOBALS['r10Downloads']++;$guard();if(is_callable($GLOBALS['r10DownloadHook']??null))($GLOBALS['r10DownloadHook'])();$guard();copy(r10_build()['archive'],$target);$guard();
}
function r10_scope(array $f):array{return [$f['pdo'],$f['owner'],7,11,$f['group']['id']];}
function r10_review(array $f,?string $request=null):array
{
    $history=vp3_github_release_history_v1(...r10_scope($f));return vp3_github_release_review_v1(...array_merge(r10_scope($f),[$request??bin2hex(random_bytes(16)),$history['context_revision'],'r10_http']));
}
function r10_prepare(array $f,array $v):array{return vp3_github_release_prepare_v1(...array_merge(r10_scope($f),[$v['id'],$v['revision'],'r10_http','r10_download']));}
function r10_approve(array $f,array $v):array{return vp3_github_release_approve_v1(...array_merge(r10_scope($f),[$v['id'],$v['revision'],$v['review_revision'],'r10_http']));}
