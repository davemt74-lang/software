<?php
declare(strict_types=1);
require_once __DIR__.'/chat-github-dependencies-schema-v1.php';
require_once __DIR__.'/chat-github-watches-v1.php';

/** Edges express reviewed PR merge order, never inferred code compatibility. */
function vp3_github_dependencies_edges_v1(array $ids,array $edges):array
{
    if(!array_is_list($edges)||count($edges)>20||count($ids)>10)throw new DomainException('Choose up to 20 dependency links within this saved PR group.',422);
    $seen=[];$before=array_fill_keys($ids,[]);
    foreach($edges as $edge){
        if(!is_array($edge)||array_is_list($edge)||count($edge)!==2||array_diff(array_keys($edge),['dependent','requires'])
            ||!is_string($edge['dependent']??null)||!is_string($edge['requires']??null)||!in_array($edge['dependent'],$ids,true)||!in_array($edge['requires'],$ids,true)
            ||$edge['dependent']===$edge['requires'])throw new DomainException('Each dependency must name two different PRs in this original group.',422);
        $key=$edge['dependent'].':'.$edge['requires'];if(isset($seen[$key]))throw new DomainException('Each PR dependency must be unique.',422);
        $seen[$key]=true;$before[$edge['dependent']][]=$edge['requires'];
    }
    $visited=[];$active=[];$visit=static function(string $id)use(&$visit,&$visited,&$active,$before):void{
        if(isset($active[$id]))throw new DomainException('These dependencies form a cycle. Remove a link before saving.',422);
        if(isset($visited[$id]))return;$active[$id]=true;
        foreach($before[$id] as $required)$visit($required);unset($active[$id]);$visited[$id]=true;
    };foreach($ids as $id)$visit($id);
    $out=[];foreach($edges as $edge)$out[]=['dependent'=>$edge['dependent'],'requires'=>$edge['requires']];
    usort($out,static fn($a,$b)=>[$a['dependent'],$a['requires']]<=>[$b['dependent'],$b['requires']]);return $out;
}
function vp3_github_dependencies_row_v1(PDO $pdo,int $owner,string $group):?array
{
    if(!vp3_github_dependencies_ready_v1($pdo))return null;
    $q=$pdo->prepare('SELECT * FROM chat_github_dependencies_v1 WHERE owner_user_id=? AND group_id=?');$q->execute([$owner,$group]);$row=$q->fetch(PDO::FETCH_ASSOC);$q->closeCursor();return $row?:null;
}
/** Project already-authorized members with no provider calls or writes. */
function vp3_github_dependencies_project_v1(PDO $pdo,array $scope,string $group,array $members,?array $ctx,int $now):array
{
    if(!vp3_github_dependencies_ready_v1($pdo))return ['available'=>false,'reason'=>'upgrade_required'];
    $row=vp3_github_dependencies_row_v1($pdo,(int)$scope['user']['id'],$group);$plan=null;$renew=false;
    if(!$ctx||empty($ctx['policy']['updates'])||empty($ctx['policy']['agent_read'])||!$members)return ['available'=>false,'reason'=>'access_changed'];
    foreach($members as $member)if(empty($member['watch']['access_current']))return ['available'=>false,'reason'=>'access_changed'];
    if($row){
        if((int)$row['agent_id']!==(int)$scope['agent_id']||(int)$row['conversation_id']!==(int)$scope['conversation_id'])return ['available'=>false,'reason'=>'access_changed'];
        $renew=!hash_equals($row['grant_stamp'],$ctx['stamp']);
        if(!$renew)try{
            $plan=json_decode(ai_decrypt_secret($row['plan_enc']),true,16,JSON_THROW_ON_ERROR);
            if(!is_array($plan)||!is_array($plan['edges']??null)||!is_array($plan['heads']??null)||count($plan['heads'])!==count($members))return ['available'=>false,'reason'=>'plan_unavailable'];
            foreach($members as $member)if(!is_string($plan['heads'][$member['watch_id']]??null)||!preg_match('/\A[a-f0-9]{40}\z/D',$plan['heads'][$member['watch_id']]))return ['available'=>false,'reason'=>'plan_unavailable'];
        }catch(Throwable){return ['available'=>false,'reason'=>'plan_unavailable'];}
    }
    $ids=array_column($members,'watch_id');
    try{$edges=vp3_github_dependencies_edges_v1($ids,$plan['edges']??[]);}catch(DomainException){return ['available'=>false,'reason'=>'plan_unavailable'];}
    $before=array_fill_keys($ids,[]);$linked=[];
    foreach($edges as $edge){$before[$edge['dependent']][]=$edge['requires'];$linked[$edge['dependent']]=true;$linked[$edge['requires']]=true;}
    $nodes=[];
    foreach($members as $member){
        $id=$member['watch_id'];$watch=$member['watch'];$record=$watch['record']??null;$status='unverified';$reason='fresh_source_required';
        $fresh=is_array($record)&&(int)$watch['last_success_epoch']>=$now-300&&$watch['status']==='active'&&($watch['health']['state']??'')==='healthy';
        if($fresh){
            if($renew){$status='review_changed';$reason='plan_access_changed';}
            elseif(isset($linked[$id])&&($plan['heads'][$id]??'')!==($record['head']??'')){$status='review_changed';$reason='head_changed';}
            elseif(!empty($record['merged'])){$status='merged';$reason='merge_observed';}
            elseif(!empty($record['closed'])){$status='closed';$reason='closed_without_merge';}
            elseif(($record['mergeable']??null)===false||($record['merge_state']??'')==='dirty'){$status='conflict';$reason='github_reports_conflict';}
            elseif(!empty($record['draft'])){$status='draft';$reason='draft_pr';}
            elseif(!empty($record['changes_requested'])){$status='changes_requested';$reason='review_changes_requested';}
            elseif(($record['state']??'')==='failure'){$status='failure';$reason='checks_failed';}
            elseif(in_array($record['state']??'',['running','queued'],true)){$status='pending';$reason='checks_pending';}
            elseif(($record['mergeable']??null)!==true||($record['merge_state']??'')!=='clean'){$status='unverified';$reason='conflict_status_unverified';}
            elseif(($record['state']??'')==='passed'&&empty($record['checks_omitted'])){$status='observed_clear';$reason='observed_checks_clear';}
        }
        $nodes[$id]=['watch_id'=>$id,'label'=>$member['source_label'],'title'=>$record['title']??'Private PR','repository'=>$record['repository']??'',
            'repository_id'=>(int)($watch['repository_id']??0),'number'=>$record['number']??0,'head'=>$record['head']??'','base_sha'=>$record['base_sha']??'','status'=>$status,'reason'=>$reason,'requires'=>$before[$id],
            'head_branch'=>$record['branch']??'','base_branch'=>$record['base']??'','last_checked_epoch'=>(int)$watch['last_success_epoch']];
    }
    $order=[];$visit=static function(string $id)use(&$visit,&$order,$before):void{if(isset($order[$id]))return;foreach($before[$id] as $required)$visit($required);$order[$id]=true;};foreach($ids as $id)$visit($id);
    foreach(array_keys($order) as $id){$node=$nodes[$id];$node['merge_observed']=$node['status']==='merged';
        $node['blocking_dependencies']=array_values(array_filter($node['requires'],static fn($id)=>$nodes[$id]['status']!=='merged'));
        if($node['status']==='observed_clear'&&$node['blocking_dependencies']){$node['status']='waiting_dependencies';$node['reason']='dependency_not_merged';}
        elseif($node['status']==='merged'&&$node['blocking_dependencies']){$node['status']='merged_dependencies_unverified';$node['reason']='required_merges_unverified';}
        $nodes[$id]=$node;
    }
    $suggestions=[];foreach($nodes as $dependent)foreach($nodes as $required){
        if($dependent['watch_id']===$required['watch_id']||$dependent['repository_id']<1||$dependent['repository_id']!==$required['repository_id']||$dependent['base_branch']===''||$dependent['base_branch']!==$required['head_branch']||$dependent['base_sha']!==$required['head'])continue;
        $suggestions[]=['dependent'=>$dependent['watch_id'],'requires'=>$required['watch_id']];
    }
    return ['available'=>true,'saved'=>$row!==null,'reason'=>$renew?'plan_access_changed':'ready','revision'=>$row['revision']??str_repeat('0',32),'edges'=>$edges,'nodes'=>array_values($nodes),
        'order'=>array_keys($order),'suggestions'=>array_slice($suggestions,0,20),'merge_authorized'=>false,
        'meaning'=>'Reviewed merge order for this saved PR selection. A merged dependency does not prove code integration or compatibility. Current check observations do not establish branch-rule approval or authorize merging.'];
}
function vp3_github_dependencies_review_v1(PDO $pdo,array $scope,string $groupId,array $edges):array
{
    if(!vp3_github_dependencies_ready_v1($pdo))throw new DomainException('Run Database Upgrade to enable PR dependency plans.',503);
    $scope=vp3_chat_github_watch_scope_v1($pdo,$scope);$ctx=vp3_chat_sources_github_grant_v1($pdo,$scope,true,$pdo->inTransaction());
    $group=vp3_chat_github_watch_group_v1($pdo,$scope,$groupId);
    $q=$pdo->prepare('SELECT context_json FROM chat_messages WHERE id=? AND conversation_id=? AND user_id IS NULL AND role=\'assistant\'');$q->execute([$group['message_id'],$scope['conversation_id']]);$context=$q->fetchColumn();$q->closeCursor();
    if($context===false||(json_decode((string)$context,true)['chat_github_watch_group_id']??null)!==$groupId)throw new DomainException('Open the original saved Chat watch card before reviewing dependencies.',403);
    if(empty($group['dependencies']['available']))throw new DomainException('Current access to every PR in this dependency group is required.',403);
    $normalized=vp3_github_dependencies_edges_v1(array_column($group['members'],'watch_id'),$edges);$heads=[];$proof=[];
    foreach($group['members'] as $member){$watch=$member['watch'];$record=$watch['record']??null;
        if(!is_array($record)||!preg_match('/\A[a-f0-9]{40}\z/D',$record['head']??'')||$watch['status']!=='active'||(int)$watch['last_success_epoch']<time()-300||($watch['health']['state']??'')!=='healthy')throw new DomainException('Wait for fresh active observations for every PR before reviewing this plan.',409);
        $heads[$member['watch_id']]=$record['head'];$proof[]=[$member['watch_id'],$watch['revision'],$record['head'],$record['base_sha']];
    }
    $existing=vp3_github_dependencies_row_v1($pdo,(int)$scope['user']['id'],$groupId);$planRevision=$existing['revision']??str_repeat('0',32);
    $revision=hash_hmac('sha256',json_encode([$groupId,$scope['agent_id'],$scope['conversation_id'],$ctx['stamp'],$planRevision,$proof,$normalized],JSON_THROW_ON_ERROR),$ctx['row']['authorization_key']);
    return ['ready'=>true,'group_id'=>$groupId,'plan_revision'=>$planRevision,'review_revision'=>$revision,'edges'=>$normalized,'heads'=>$heads,
        'nodes'=>$group['dependencies']['nodes'],'suggestions'=>$group['dependencies']['suggestions'],'meaning'=>$group['dependencies']['meaning']];
}
function vp3_github_dependencies_save_v1(PDO $pdo,array $scope,string $groupId,array $edges,string $planRevision,string $reviewRevision,?callable $currentAuthority=null):array
{
    vp3_chat_github_watch_current_v1($currentAuthority);
    return vp3_chat_github_watch_browser_atomic_v1($pdo,(int)$scope['user']['id'],static function()use($pdo,$scope,$groupId,$edges,$planRevision,$reviewRevision,$currentAuthority):array{
        vp3_chat_github_watch_current_v1($currentAuthority);$review=vp3_github_dependencies_review_v1($pdo,$scope,$groupId,$edges);
        $old=vp3_github_dependencies_row_v1($pdo,(int)$scope['user']['id'],$groupId);
        if($old&&hash_equals($old['review_revision'],$reviewRevision)){
            $previous=json_decode(ai_decrypt_secret($old['plan_enc']),true,16,JSON_THROW_ON_ERROR);
            if(($previous['edges']??null)!==$review['edges'])throw new DomainException('The dependency edges differ from the original reviewed request.',409);
            return vp3_chat_github_watch_group_v1($pdo,$scope,$groupId);
        }
        if(!hash_equals($review['review_revision'],$reviewRevision)||!hash_equals($review['plan_revision'],$planRevision))throw new DomainException('The reviewed PR sources or saved plan changed. Review again before saving.',409);
        $ctx=vp3_chat_sources_github_grant_v1($pdo,$scope,true,true);$now=time();$revision=bin2hex(random_bytes(16));
        $cipher=ai_encrypt_secret(json_encode(['edges'=>$review['edges'],'heads'=>$review['heads']],JSON_THROW_ON_ERROR));
        if($old)$pdo->prepare('UPDATE chat_github_dependencies_v1 SET grant_stamp=?,revision=?,review_revision=?,plan_enc=?,updated_epoch=? WHERE owner_user_id=? AND group_id=? AND revision=?')
            ->execute([$ctx['stamp'],$revision,$reviewRevision,$cipher,$now,$scope['user']['id'],$groupId,$old['revision']]);
        else $pdo->prepare('INSERT INTO chat_github_dependencies_v1(group_id,owner_user_id,agent_id,conversation_id,grant_stamp,revision,review_revision,plan_enc,created_epoch,updated_epoch) VALUES(?,?,?,?,?,?,?,?,?,?)')
            ->execute([$groupId,$scope['user']['id'],$scope['agent_id'],$scope['conversation_id'],$ctx['stamp'],$revision,$reviewRevision,$cipher,$now,$now]);
        foreach($review['nodes'] as $node)vp3_github_watch_card_change_v1($pdo,(int)$scope['user']['id'],$node['watch_id'],$now);
        vp3_chat_github_watch_current_v1($currentAuthority);return vp3_chat_github_watch_group_v1($pdo,$scope,$groupId);
    },$currentAuthority);
}
/** Existing OB1/Top of Mind coordination sees only the originating private Chat. */
function vp3_coordination_github_dependencies_v1(PDO $pdo,array $scope,?array $refs):array
{
    if(!vp3_github_dependencies_ready_v1($pdo)||!isset($scope['agent_id'],$scope['conversation_id']))return [];
    $q=$pdo->prepare("SELECT p.group_id,m.context_json FROM chat_github_dependencies_v1 p INNER JOIN chat_github_watch_groups_v1 g ON g.id=p.group_id AND g.owner_user_id=p.owner_user_id
        INNER JOIN chat_messages m ON m.id=g.message_id AND m.conversation_id=g.conversation_id AND m.user_id IS NULL AND m.role='assistant'
        WHERE p.owner_user_id=? AND p.agent_id=? AND p.conversation_id=? ORDER BY p.updated_epoch DESC,p.group_id LIMIT 6");
    $q->execute([(int)$scope['user']['id'],(int)$scope['agent_id'],(int)$scope['conversation_id']]);$rows=$q->fetchAll(PDO::FETCH_ASSOC);$q->closeCursor();$items=[];
    foreach($rows as $row){
        $ref=hash('sha256','dependencies|'.$row['group_id']);$context=json_decode((string)$row['context_json'],true);
        if(($context['chat_github_watch_group_id']??null)!==$row['group_id']||$refs!==null&&!in_array($ref,$refs,true))continue;
        try{$graph=vp3_chat_github_watch_group_v1($pdo,$scope,$row['group_id'])['dependencies'];}catch(DomainException|Vp3DevelopmentGitHubErrorV1){continue;}
        if(empty($graph['available'])||empty($graph['saved']))continue;$details=[];$high=false;$stable=$graph;
        foreach($graph['nodes'] as $index=>$node){
            $details[]=$node['label'].' PR #'.$node['number'].': '.str_replace('_',' ',$node['status']);
            if(in_array($node['status'],['conflict','failure','review_changed','merged_dependencies_unverified','closed'],true))$high=true;
            unset($stable['nodes'][$index]['last_checked_epoch']);
        }
        $items['github:'.$ref]=['specialist'=>'github','ref'=>'github:'.$ref,'revision'=>hash('sha256',json_encode($stable,JSON_THROW_ON_ERROR)),
            'title'=>'Reviewed PR dependencies','summary'=>implode('; ',$details).'. These are selected merge-order observations, not merge authorization or code-integration proof.',
            'trigger'=>'progress','status'=>$high?'needs_review':'progress','priority'=>$high?'high':'normal','next_step'=>'Review the dependency plan and current conflict evidence in the original Chat watch card.',
            'question'=>'','url'=>url('/chat.php?agent='.$scope['agent_id'].'&conversation_id='.$scope['conversation_id']),'presentation_owner'=>'coordination'];
    }
    return $items;
}
