<?php
declare(strict_types=1);
require_once __DIR__.'/agent-connection-github-v1.php';
require_once __DIR__.'/agent-github-investigation-v1.php';
require_once __DIR__.'/agent-github-inventory-v7.php';

function vp3_github_cache_key_v1(int $owner,int $repo,int $number):string{return 'agent_github_cache_v1.'.$owner.'.'.$repo.'.'.$number;}
function vp3_github_events_v1(PDO $pdo,array $actor):array
{
    $ctx=vp3_github_grant_v1($pdo,$actor);$owner=(int)$ctx['user']['id'];$prefix='agent_github_event_v1.'.$owner.'.';
    $q=$pdo->prepare("SELECT setting_value FROM settings WHERE setting_key LIKE ? ESCAPE '!' LIMIT 200");$q->execute([str_replace(['!','_','%'],['!!','!_','!%'],$prefix).'%']);$events=[];
    foreach($q->fetchAll(PDO::FETCH_COLUMN) as $raw){$e=json_decode($raw,true);if(is_array($e)&&hash_equals($e['stamp']??'',$ctx['stamp'])&&in_array($e['repository_id']??0,array_column($ctx['policy']['repositories'],'id'),true)){unset($e['stamp']);$events[]=$e;}}
    usort($events,static fn($a,$b)=>$b['epoch']<=>$a['epoch']);return array_slice($events,0,50);
}
function vp3_github_milestone_v1(PDO $pdo,array $actor,int $repository,array $record,?string $watchId=null):void
{
    $ctx=vp3_github_grant_v1($pdo,$actor);if(!$ctx['policy']['updates'])return;$owner=(int)$ctx['user']['id'];
    if(!in_array($repository,array_column($ctx['policy']['repositories'],'id'),true))throw new Vp3DevelopmentGitHubErrorV1('Repository access changed.',403);
    $baseline='agent_github_baseline_v1.'.$owner.'.'.$repository.'.'.$record['number'];
    section12_owner_transaction($pdo,$owner,static function()use($pdo,$actor,$ctx,$owner,$repository,$record,$baseline,$watchId):void{
        $now=vp3_github_grant_v1($pdo,$actor,$ctx['policy']['revision']);if(!hash_equals($now['stamp'],$ctx['stamp']))throw new Vp3DevelopmentGitHubErrorV1('GitHub permissions changed.',409);
        $old=vp3_github_setting_v1($pdo,$baseline);$identity=hash('sha256',$ctx['stamp'].'|'.$record['head'].'|'.$record['state']);
        vp3_github_save_setting_v1($pdo,$baseline,['identity'=>$identity,'stamp'=>$ctx['stamp'],'epoch'=>time()]);
        if(!$old||!hash_equals($old['stamp']??'',$ctx['stamp'])||($old['identity']??'')===$identity||!in_array($record['state'],['passed','failure','merged','conflict','changes_requested'],true))return;
        $eventKey='agent_github_event_v1.'.$owner.'.'.hash('sha256',$repository.'|'.$record['number'].'|'.$identity);
        if(vp3_github_setting_v1($pdo,$eventKey))return;
        $labels=['passed'=>'Checks passed','failure'=>'Checks need attention','merged'=>'Merged','conflict'=>'Merge conflict','changes_requested'=>'Review changes requested'];
        $event=['id'=>substr(hash('sha256',$eventKey),0,32),'repository_id'=>$repository,'repository'=>$record['repository'],'number'=>$record['number'],'head'=>$record['head'],
            'state'=>$record['state'],'label'=>$labels[$record['state']],'title'=>$record['title'],'url'=>$record['url'],'epoch'=>time(),'stamp'=>$ctx['stamp'],'chat_message'=>null];
        if($watchId!==null)$event['watch_id']=$watchId;
        // Generic notifications reveal no private repository names or content outside the authorized workspace.
        if(function_exists('create_notification'))create_notification($owner,'github_update','GitHub update',$event['label'].'. Open your private GitHub workspace for details.',url('/github-workspace.php'),'github_tracking_v1');
        if($ctx['policy']['agent_read']&&has_permission('chat.access',$ctx['user'],true)){
            try{$event['chat_message']=vp3_github_chat_milestone_v1($pdo,$ctx['user'],$event);}catch(Throwable $e){if($e instanceof PDOException)throw $e;$event['chat_message']=null;}
        }
        vp3_github_save_setting_v1($pdo,$eventKey,$event);
        // A bounded account feed retains at most 100 milestone records.
        $prefix='agent_github_event_v1.'.$owner.'.';$q=$pdo->prepare("SELECT setting_key,setting_value FROM settings WHERE setting_key LIKE ? ESCAPE '!'");$q->execute([str_replace(['!','_','%'],['!!','!_','!%'],$prefix).'%']);$rows=$q->fetchAll(PDO::FETCH_ASSOC);
        usort($rows,static fn($a,$b)=>(json_decode($b['setting_value'],true)['epoch']??0)<=>(json_decode($a['setting_value'],true)['epoch']??0));
        $drop=$pdo->prepare('DELETE FROM settings WHERE setting_key=?');foreach(array_slice($rows,100) as $row)$drop->execute([$row['setting_key']]);
    });
}
function vp3_github_chat_milestone_v1(PDO $pdo,array $actor,array $event):?int
{
    require_once __DIR__.'/chat-github-watches-schema-v1.php';
    if(vp3_chat_github_watches_ready_v1($pdo)){
        require_once __DIR__.'/chat-github-watches-v1.php';
        if(vp3_chat_github_watch_bound_v1($pdo,(int)$actor['id'],isset($event['watch_id'])?(string)$event['watch_id']:null,(int)$event['repository_id'],(int)$event['number']))return null;
    }
    require_once __DIR__.'/agent-specialist-management-v1.php';$access=vp3_specialist_management_access_v1($pdo,$actor,'github',true);if(($access['allowed']??false)!==true)return null;
    $owner=(int)$actor['id'];$agent=null;
    if(user_has_role('admin',$actor,true)){
        require_once __DIR__.'/admin-agent-v1.php';$agent=vp3_admin_agent_find_v1($pdo,$actor);
    }else{
        $q=$pdo->prepare("SELECT * FROM user_agents WHERE owner_user_id=? AND is_default=1 AND is_active=1 AND retired_at IS NULL AND is_profile_agent=0 AND agent_role<>'platform_admin' LIMIT 1");$q->execute([$owner]);$agent=$q->fetch(PDO::FETCH_ASSOC)?:null;
    }
    if(user_has_role('admin',$actor,true)&&!$agent)return null;
    if($agent&&!empty($agent['is_profile_agent']))return null;
    $q=$pdo->prepare('SELECT id FROM chat_conversations WHERE user_id=? AND '.($agent?'user_agent_id=?':'user_agent_id IS NULL').' ORDER BY updated_at DESC,id DESC LIMIT 1');$q->execute($agent?[$owner,(int)$agent['id']]:[$owner]);$cid=$q->fetchColumn();if(!$cid)return null;
    // No personal Admin fallback, new conversation, model request or inference is created by polling.
    $body='GitHub: '.$event['label'].'. Open your private GitHub workspace to review the current PR details. '.url('/github-workspace.php');
    $context=json_encode(['skip_brain_archive'=>true,'github_milestone_v1'=>['event_id'=>$event['id'],'repository_id'=>$event['repository_id'],'head'=>$event['head']]],JSON_THROW_ON_ERROR);
    $q=$pdo->prepare("INSERT INTO chat_messages(conversation_id,user_id,role,message,context_json) VALUES(?,NULL,'assistant',?,?)");$q->execute([(int)$cid,$body,$context]);$mid=(int)$pdo->lastInsertId();$pdo->prepare('UPDATE chat_conversations SET updated_at=CURRENT_TIMESTAMP WHERE id=? AND user_id=?')->execute([(int)$cid,$owner]);return $mid;
}
/** Fetch current-head evidence without publishing a cache, milestone or notification. */
function vp3_github_fetch_pr_v1(array $ctx,int $number):array
{
    if($number<1||$number>2147483647)throw new Vp3DevelopmentGitHubErrorV1('Choose a pull request.',422);
    $client=$ctx['client'];$repo=$ctx['repository']['full_name'];$prefix='/repos/'.$repo;
    $identity=static function(array $pr)use($ctx,$repo,$number):array{
        if(($pr['number']??null)!==$number||isset($pr['base']['repo']['id'])&&$pr['base']['repo']['id']!==$ctx['repository']['id']
            ||isset($pr['base']['repo']['full_name'])&&$pr['base']['repo']['full_name']!==$repo
            ||isset($pr['html_url'])&&$pr['html_url']!=='https://github.com/'.$repo.'/pull/'.$number)
            throw new Vp3DevelopmentGitHubErrorV1('GitHub returned a different pull request or repository during verification.',503);
        return vp3_dev_pr_summary_v1($pr,$repo);
    };
    $before=$identity($client->get($prefix.'/pulls/'.$number))+['repository'=>$repo];$head=$before['head'];
    $checks=$client->pages($prefix.'/commits/'.$head.'/check-runs?filter=latest','check_runs');$runs=$client->pages($prefix.'/actions/runs?head_sha='.$head,'workflow_runs');$reviews=$client->pages($prefix.'/pulls/'.$number.'/reviews');$legacy=$client->get($prefix.'/commits/'.$head.'/status?per_page=100');
    if(($legacy['total_count']??0)>100||isset($legacy['sha'])&&$legacy['sha']!==$head)throw new Vp3DevelopmentGitHubErrorV1('The complete current status could not be verified.',503);
    $after=$identity($client->get($prefix.'/pulls/'.$number));
    if($after['head']!==$head||$after['base_sha']!==$before['base_sha'])throw new Vp3DevelopmentGitHubErrorV1('The PR changed during this read. Refresh its new head.',409);
    $record=vp3_dev_pr_rows_v1(array_replace($before,$after),$checks,$runs,$reviews,$legacy['statuses']??[]);
    return $record;
}
function vp3_github_read_pr_v1(PDO $pdo,array $actor,int $repository,int $number,?callable $http=null):array
{
    if($number<1||$number>2147483647)throw new Vp3DevelopmentGitHubErrorV1('Choose a pull request.',422);
    $ctx=vp3_github_repo_access_v1($pdo,$actor,$repository,false,$http);$owner=(int)$ctx['user']['id'];$key=vp3_github_cache_key_v1($owner,$repository,$number);$saved=vp3_github_setting_v1($pdo,$key);
    if(hash_equals($saved['stamp']??'',$ctx['stamp'])&&($saved['record']['observed_epoch']??0)>time()-90)return $saved['record'];
    $record=vp3_github_fetch_pr_v1($ctx,$number);
    section12_owner_transaction($pdo,$owner,static function()use($pdo,$actor,$ctx,$owner,$key,$record):void{
        $now=vp3_github_grant_v1($pdo,$actor,$ctx['policy']['revision']);if(!hash_equals($ctx['stamp'],$now['stamp']))throw new Vp3DevelopmentGitHubErrorV1('GitHub access changed.',409);
        vp3_github_save_setting_v1($pdo,$key,['stamp'=>$ctx['stamp'],'record'=>$record]);
    });vp3_github_milestone_v1($pdo,$actor,$repository,$record);return $record;
}
function vp3_github_discover_v1(PDO $pdo,array $actor,int $repository,int $page=1,?callable $http=null):array
{
    if($page<1||$page>100)throw new Vp3DevelopmentGitHubErrorV1('Choose a PR page.',422);
    $grant=vp3_github_grant_v1($pdo,$actor);
    if(!in_array($repository,array_column($grant['policy']['repositories'],'id'),true))
        throw new Vp3DevelopmentGitHubErrorV1('This repository is not enabled in Connections.',403);
    $request=vp3_github_inventory_begin_v7($pdo,$grant,$repository);
    $ctx=vp3_github_repo_access_v1($pdo,$actor,$repository,false,$http);
    if($ctx['stamp']!==$grant['stamp'])throw new Vp3DevelopmentGitHubErrorV1('GitHub permissions changed.',409);
    return vp3_github_inventory_page_v7($pdo,$ctx,$request,$page);
}
function vp3_github_inventory_page_v7(PDO $pdo,array $ctx,array $request,int $page):array
{
    $name=$ctx['repository']['full_name'];
    $list=$ctx['client']->get('/repos/'.$name.'/pulls?state=open&sort=updated&direction=desc&per_page=10&page='.$page);
    if(!array_is_list($list))throw new Vp3DevelopmentGitHubErrorV1('The PR list was incomplete.',503);
    $rows=array_map(static fn($p)=>vp3_dev_pr_summary_v1($p,$name),$list);
    $current=vp3_github_grant_v1($pdo,$ctx['user'],$ctx['policy']['revision']);
    if($current['stamp']!==$ctx['stamp'])throw new Vp3DevelopmentGitHubErrorV1('GitHub permissions changed.',409);
    vp3_github_inventory_finish_v7($pdo,$ctx,$request,$page,$list,$rows);
    return ['items'=>$rows,'next_page'=>count($rows)===10?$page+1:null];
}
/**
 * The small discovery sample cannot answer whether a named observation still
 * exists. A targeted reread can search ten ordered pages, releasing each batch
 * before loading another. An exhausted bound still means limited coverage.
 */
function vp3_github_cache_rows_v7(PDO $pdo,int $owner,bool $targeted):Generator
{
    $prefix='agent_github_cache_v1.'.$owner.'.';
    $like=str_replace(['!','_','%'],['!!','!_','!%'],$prefix).'%';
    $q=$pdo->prepare("SELECT setting_key,setting_value FROM settings
        WHERE setting_key LIKE ? ESCAPE '!' AND setting_key>? ORDER BY setting_key LIMIT 100");
    $after=$prefix;
    for($page=0;$page<($targeted?10:1);++$page){
        $q->execute([$like,$after]);
        $batch=$q->fetchAll(PDO::FETCH_KEY_PAIR);$q->closeCursor();
        foreach($batch as $key=>$value){
            $after=$key;
            yield $key=>json_decode((string)$value,true);
        }
        if(count($batch)<100)break;
        unset($batch);
    }
}

/** Native specialist discovery only reads recent, permitted observations; it never polls GitHub or starts work. */
function vp3_coordination_github_sources_v1(PDO $pdo,array $scope,?array $refs,DateTimeImmutable $now):array
{
    require_once __DIR__.'/agent-specialist-management-v1.php';$actor=$scope['user'];
    try{$ctx=vp3_github_grant_v1($pdo,$actor);$access=vp3_specialist_management_access_v1($pdo,$actor,'github',true);if(($access['allowed']??false)!==true)return ['items'=>[],'coverage'=>'unconfigured'];}catch(Vp3DevelopmentGitHubErrorV1){return ['items'=>[],'coverage'=>'unconfigured'];}
    if(!$ctx['policy']['agent_read'])return ['items'=>[],'coverage'=>'unconfigured'];
    $owner=(int)$actor['id'];$items=[];
    $repositories=array_column($ctx['policy']['repositories'],'id','full_name');
    $seen=[];$inspected=0;$complete=true;
    foreach(vp3_github_cache_rows_v7($pdo,$owner,$refs!==null) as $key=>$saved){
        ++$inspected;
        $r=$saved['record']??null;
        if(!is_array($r)||($saved['stamp']??null)!==$ctx['stamp']||!is_int($r['observed_epoch']??null)
            ||$r['observed_epoch']<$now->getTimestamp()-300||$r['observed_epoch']>$now->getTimestamp()
            ||!is_string($r['repository']??null)||!isset($repositories[$r['repository']])
            ||!is_int($r['number']??null)||$r['number']<1||!is_string($r['head']??null)
            ||!preg_match('/^[a-f0-9]{40}$/D',$r['head'])
            ||$key!==vp3_github_cache_key_v1($owner,(int)$repositories[$r['repository']],$r['number'])||!is_string($r['state']??null)||!is_string($r['title']??null)
            ||!is_int($r['counts']['success']??null)||!is_int($r['counts']['failure']??null)
            ||!is_array($r['checks']??null)||!is_array($r['workflows']??null)){$complete=false;continue;}
        if(!is_string($r['base_sha']??null)||!preg_match('/^[a-f0-9]{40}$/D',$r['base_sha']))$complete=false;
        else $seen[$repositories[$r['repository']]][$r['number']]=[$r['head'],$r['base_sha']];
        $ref=hash('sha256',$r['repository'].'|'.$r['number'].'|'.$r['head']);if($refs!==null&&!in_array($ref,$refs,true))continue;
        $summary='PR #'.$r['number'].' in '.$r['repository'].': '.$r['state'].'. '.$r['counts']['success'].' checks passed; '.$r['counts']['failure'].' failed. Observed head '.$r['head'].'.';
        $investigation=$saved['investigation']??null;$nextStep='Review the current GitHub evidence. Coding changes use the existing reviewed coding workflow.';
        if(is_array($investigation)&&($investigation['head']??'')===$r['head']&&vp3_github_investigation_allowed_v1($pdo,$ctx)){
            $summary.=' Investigation: '.$investigation['summary'].' ('.$investigation['coverage'].').';$nextStep=$investigation['next_step'];
        }else $investigation=null;
        $material=[$ctx['stamp'],$r['repository'],$r['number'],$r['head'],$r['state'],$r['counts'],$r['checks'],$r['workflows']];if($investigation!==null)$material[]=$investigation;
        $items['github:'.$ref]=['specialist'=>'github','ref'=>'github:'.$ref,'revision'=>hash('sha256',json_encode($material,JSON_THROW_ON_ERROR)),'title'=>vp3_dev_pr_text_v1($r['title'],160),'summary'=>$summary,
            'trigger'=>'progress','status'=>$r['state'],'priority'=>in_array($r['state'],['failure','conflict','changes_requested'],true)?'high':'normal','next_step'=>$nextStep,'question'=>'','url'=>url('/github-workspace.php'),'presentation_owner'=>'coordination'];
        if($refs!==null&&count($items)===count($refs))break;
    }
    require_once __DIR__.'/agent-github-repair-tracking-v1.php';
    $items=vp3_coordination_github_repairs_v1($pdo,$scope,$refs)+$items;
    require_once __DIR__.'/chat-github-dependencies-schema-v1.php';
    if(isset($scope['agent_id'],$scope['conversation_id'])&&vp3_github_dependencies_ready_v1($pdo)){
        require_once __DIR__.'/chat-github-dependencies-v1.php';
        $items=vp3_coordination_github_dependencies_v1($pdo,$scope,$refs)+$items;
    }
    try{
        $current=vp3_github_grant_v1($pdo,$actor);
        if($current['stamp']!==$ctx['stamp']||empty($current['policy']['agent_read'])
            ||empty(vp3_specialist_management_access_v1($pdo,$actor,'github',true)['allowed']))
            return ['items'=>[],'coverage'=>'unconfigured'];
    }catch(Vp3DevelopmentGitHubErrorV1){return ['items'=>[],'coverage'=>'unconfigured'];}
    $exact=$refs!==null&&count($items)===count($refs)&&count($items)<=8;
    if($exact)foreach($refs as $ref)if(!is_string($ref)||!isset($items['github:'.$ref]))$exact=false;
    $inventory=$refs===null&&$complete&&$inspected<100
        &&vp3_github_inventory_complete_v7($pdo,$scope,$current,$now->getTimestamp(),$seen,count($items));
    return ['items'=>array_slice($items,0,8,true),'coverage'=>($exact||$inventory)?'ready':'limited'];
}
