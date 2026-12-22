<?php
declare(strict_types=1);
require_once __DIR__.'/section12-data.php';

// Bind to the owner, selected repository and current connection grant. Only a
// digest of open PR identities is retained here, never titles, tokens or code.
function vp3_github_inventory_key_v7(int $owner,int $repository):string
{
    return 'agent_github_inventory_v7.'.$owner.'.'.$repository;
}

function vp3_github_inventory_digest_v7(array $rows):string
{
    ksort($rows,SORT_NUMERIC);
    return hash('sha256',json_encode($rows,JSON_THROW_ON_ERROR));
}

// Invalidate the previous proof before a refresh. An overlapping, failed or
// abandoned request cannot restore older coverage. Network I/O holds no lock.
function vp3_github_inventory_begin_v7(PDO $pdo,array $ctx,int $repository,?array $watch=null):array
{
    if(empty($ctx['policy']['agent_read']))return [];
    $owner=(int)$ctx['user']['id'];
    $key=vp3_github_inventory_key_v7($owner,$repository);
    return section12_owner_transaction($pdo,$owner,static function()use($pdo,$key,$ctx,$watch){
        $current=vp3_github_grant_v1($pdo,$ctx['user']);
        if($current['stamp']!==$ctx['stamp'])throw new Vp3DevelopmentGitHubErrorV1('GitHub permissions changed.',409);
        try{$prior=vp3_github_setting_v1($pdo,$key);}catch(JsonException){$prior=[];}
        if($watch!==null){
            if(!vp3_github_inventory_watch_allowed_v7($pdo,$current,$watch))return [];
            if(($prior['attempt']??0)>time()-110)return [];
        }
        $pending=['pending'=>bin2hex(random_bytes(16)),'attempt'=>time()];
        vp3_github_save_setting_v1($pdo,$key,$pending);
        return [$key,$pending,$prior,time(),$watch];
    });
}

// The coordinator can project eight items total. A ten-row page (even one
// followed by an empty page) cannot fit. No later page can prove a full scan.
function vp3_github_inventory_finish_v7(PDO $pdo,array $ctx,array $request,int $page,array $raw,array $rows):void
{
    if(!$request||$page!==1||count($rows)>8)return;
    [$key,$pending,$prior,$started,$watch]=$request;
    $repo=$ctx['repository'];$identities=[];
    foreach($rows as $index=>$row){
        $base=$raw[$index]['base']['repo']??[];
        if(($raw[$index]['state']??null)!=='open'||$row['closed']||$row['merged']
            ||($base['id']??null)!==$repo['id']||($base['full_name']??null)!==$repo['full_name']
            ||!preg_match('/^[a-f0-9]{40}$/D',$row['base_sha'])||isset($identities[$row['number']]))return;
        $identities[$row['number']]=[$row['head'],$row['base_sha']];
    }
    $proof=['stamp'=>$ctx['stamp'],'repo'=>$repo['id'],'name'=>$repo['full_name'],
        'digest'=>vp3_github_inventory_digest_v7($identities),'count'=>count($identities)];
    $previous=$prior['at']??null;
    $twice=is_int($previous)&&$previous>=$started-300&&$previous<=$started
        &&array_intersect_key($prior,$proof)===$proof;
    $saved=$proof+['attempt'=>$started,'at'=>$started,'since'=>$twice?$previous:null];
    section12_owner_transaction($pdo,(int)$ctx['user']['id'],static function()use($pdo,$key,$ctx,$pending,$saved,$watch){
        $current=vp3_github_grant_v1($pdo,$ctx['user']);
        if($current['stamp']!==$ctx['stamp']||empty($current['policy']['agent_read']))
            throw new Vp3DevelopmentGitHubErrorV1('GitHub permissions changed.',409);
        if($watch!==null&&!vp3_github_inventory_watch_allowed_v7($pdo,$current,$watch))return;
        if(vp3_github_setting_v1($pdo,$key)===$pending)vp3_github_save_setting_v1($pdo,$key,$saved);
    });
}

/** Every configured repository, exact cached head/base, repair and dependency
 * must fit and resolve. This verifies the authorized open-PR workset only. */
function vp3_github_inventory_complete_v7(PDO $pdo,array $scope,array $ctx,int $now,array $seen,int $projected):bool
{
    if(!isset($scope['agent_id'],$scope['conversation_id'])||!$ctx['policy']['repositories']||$projected>8
        ||!vp3_github_repairs_ready_v1($pdo)||!vp3_github_dependencies_ready_v1($pdo))return false;
    $owner=(int)$ctx['user']['id'];$total=0;
    foreach($ctx['policy']['repositories'] as $repo){
        $id=$repo['id'];$rows=$seen[$id]??[];
        try{$proof=vp3_github_setting_v1($pdo,vp3_github_inventory_key_v7($owner,$id));}
        catch(JsonException){return false;}
        if(($proof['stamp']??null)!==$ctx['stamp']||($proof['repo']??null)!==$id||($proof['name']??null)!==$repo['full_name']
            ||!is_int($proof['at']??null)||!is_int($proof['since']??null)||$proof['since']<$now-300
            ||$proof['at']<$proof['since']||$proof['at']>$now||($proof['count']??null)!==count($rows)
            ||($proof['digest']??null)!==vp3_github_inventory_digest_v7($rows))return false;
        $total+=count($rows);
    }
    foreach(['agent_github_repairs_v1'=>8,'chat_github_dependencies_v1'=>6] as $table=>$limit){
        $q=$pdo->prepare("SELECT COUNT(*) FROM $table WHERE owner_user_id=? AND agent_id=? AND conversation_id=?");
        $q->execute([$owner,(int)$scope['agent_id'],(int)$scope['conversation_id']]);
        $n=(int)$q->fetchColumn();
        if($n>$limit)return false;
        $total+=$n;
    }
    return $total===$projected;
}

function vp3_github_inventory_watch_allowed_v7(PDO $pdo,array $current,array $watch):bool
{
    $owner=(int)$current['user']['id'];
    $row=vp3_github_watch_row_v1($pdo,$owner,$watch['id']);
    if(!$row||$row['status']!=='active'||$row['revision']!==$watch['revision']||$row['reason']!==''
        ||(int)$row['repository_id']!==(int)$watch['repository_id']||!vp3_github_watch_current_v1($row,$current)
        ||(int)$row['last_success_epoch']<time()-300||(int)$row['last_success_epoch']>time()
        ||vp3_github_watch_backoff_v1($pdo,$owner,$current['stamp'])>time())return false;
    require_once __DIR__.'/agent-specialist-runtime-v1.php';
    $access=vp3_specialist_runtime_access_v1($pdo,$current['user'],'github',true);
    return !empty($access['ready'])&&!empty($access['allowed'])&&$access['activity_mode']==='proactive';
}

// Reuse the existing worker's authorized client and deadline, once per
// repository per watch interval. A list failure never erases a saved PR.
function vp3_github_watch_inventory_v7(PDO $pdo,array $ctx,array $watch):bool
{
    if($pdo->inTransaction()||empty($ctx['policy']['agent_read'])||empty($ctx['policy']['updates'])
        ||(int)$watch['repository_id']!==$ctx['repository']['id']||($ctx['client']->rate['remaining']??2)<2)return false;
    $request=vp3_github_inventory_begin_v7($pdo,$ctx,$ctx['repository']['id'],$watch);
    if(!$request)return false;
    try{
        vp3_github_inventory_page_v7($pdo,$ctx,$request,1);
        return true;
    }catch(Vp3DevelopmentGitHubErrorV1 $e){
        if($e->getCode()===429){
            $owner=(int)$ctx['user']['id'];$now=time();
            section12_owner_transaction($pdo,$owner,static function()use($pdo,$owner,$watch,$ctx,$now,$e){
                if(vp3_github_grant_v1($pdo,$ctx['user'])['stamp']===$ctx['stamp'])
                    vp3_github_watch_rate_pause_v1($pdo,$owner,$watch['id'],$ctx['stamp'],$now+max(60,$e->retryAfter),$now);
            });
        }
        return false;
    }
}
