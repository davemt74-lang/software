<?php
declare(strict_types=1);
require_once __DIR__.'/agent-github-watches-v1.php';
require_once __DIR__.'/chat-github-dependencies-v1.php';

/** Signed-in owner projection only. Admin roles never substitute for this owner. */
function vp3_github_dashboard_owner_v1(PDO $pdo,array $actor):array
{
    $signed=current_user();
    if(!$signed||(int)$signed['id']!==(int)($actor['id']??0))throw new Vp3DevelopmentGitHubErrorV1('Open your own GitHub dashboard.',403);
    return vp3_github_user_v1($pdo,$actor);
}
function vp3_github_dashboard_grant_v1(PDO $pdo,array $actor):?array
{
    try{return vp3_github_grant_v1($pdo,$actor);}catch(Vp3DevelopmentGitHubErrorV1 $e){if(in_array($e->getCode(),[409,503],true))return null;throw $e;}
}
function vp3_github_dashboard_stamp_v1(?array $grant):string
{return $grant?hash('sha256',$grant['stamp'].json_encode($grant['policy'],JSON_THROW_ON_ERROR)):'';}
function vp3_github_dashboard_watch_stamp_v1(array $row):array
{return array_map(static fn($key)=>(string)($row[$key]??''),['id','revision','status','grant_stamp','evidence_revision','last_success_epoch','updated_epoch']);}
function vp3_github_dashboard_group_stamp_v1(PDO $pdo,int $owner,string $id,?array $expected=null):string
{
    $q=$pdo->prepare('SELECT id,agent_id,conversation_id,message_id,member_count,created_epoch FROM chat_github_watch_groups_v1 WHERE owner_user_id=? AND id=?');$q->execute([$owner,$id]);$group=$q->fetch(PDO::FETCH_ASSOC);$q->closeCursor();
    if($expected!==null&&$group!==$expected)throw new Vp3DevelopmentGitHubErrorV1('The saved watch group changed. Refresh this overview.',409);
    $members=vp3_chat_github_watch_members_v1($pdo,$id);
    // Exclude delivery counters: worker delivery does not change the reviewed membership.
    $members=array_map(static fn($m)=>array_intersect_key($m,array_flip(['position','owner_user_id','source_label','watch_id','repository_id','installation_id','number'])),$members);
    $plan=vp3_github_dependencies_row_v1($pdo,$owner,$id);
    return hash('sha256',json_encode([$group,$members,$plan],JSON_THROW_ON_ERROR));
}

/** Whitelist display facts; investigations, raw logs, credentials and write receipts stay in Chat. */
function vp3_github_dashboard_card_v1(array $watch):array
{
    $out=['id'=>$watch['id'],'watch_revision'=>$watch['revision'],'access_current'=>$watch['access_current'],'watch_status'=>$watch['status'],
        'category'=>'unverified','label'=>'Needs a current observation','observed_state'=>'','repository_id'=>null,'repository'=>'',
        'number'=>null,'title'=>'Saved watch · access needs review','url'=>'','head'=>'','base_sha'=>'','branch'=>'','base'=>'',
        'last_checked_epoch'=>(int)$watch['last_success_epoch'],'next_due_epoch'=>(int)$watch['next_due_epoch'],
        'health'=>$watch['health'],'counts'=>[],'merge_status'=>'unverified','merge_authorized'=>false];
    if(!$watch['access_current'])return $out;
    $out['repository_id']=(int)$watch['repository_id'];$out['repository']=$watch['repository'];$out['number']=(int)$watch['number'];
    $out['title']='PR #'.$watch['number'];$out['url']='https://github.com/'.$watch['repository'].'/pull/'.$watch['number'];
    $record=$watch['record'];
    if(is_array($record)&&($record['repository']??null)===$watch['repository']&&($record['number']??null)===(int)$watch['number']
        &&is_string($record['head']??null)&&preg_match('/\A[a-f0-9]{40}\z/D',$record['head'])
        &&is_string($record['base_sha']??null)&&preg_match('/\A[a-f0-9]{40}\z/D',$record['base_sha'])){
        $out['title']=vp3_dev_pr_text_v1($record['title']??'',180);$out['head']=$record['head'];$out['base_sha']=$record['base_sha'];
        $out['branch']=vp3_dev_pr_text_v1($record['branch']??'',150);$out['base']=vp3_dev_pr_text_v1($record['base']??'',150);
        $out['observed_state']=(string)($record['state']??'unknown');
        $countsValid=is_array($record['counts']??null);
        foreach(['success','failure','cancelled','skipped','neutral','running','queued','unknown'] as $key){$count=$record['counts'][$key]??0;
            if(!is_int($count)||$count<0||$count>50000){$countsValid=false;$count=0;}$out['counts'][$key]=$count;}
        $out['merge_status']=($record['mergeable']??null)===false||($record['merge_state']??'')==='dirty'?'conflict'
            :((($record['mergeable']??null)===true&&($record['merge_state']??'')==='clean')?'observed_clean':'unverified');
    }else $record=null;
    if($watch['status']!=='active')return array_replace($out,['category'=>'inactive','label'=>ucfirst($watch['status'])]);
    if(!$record||($watch['health']['state']??'')!=='healthy')return $out;
    if(!empty($record['merged']))return array_replace($out,['category'=>'merged','label'=>'Merge observed']);
    if(!empty($record['closed']))return array_replace($out,['category'=>'closed','label'=>'Closed without merge']);
    if($out['merge_status']==='conflict')return array_replace($out,['category'=>'attention','label'=>'Merge conflict']);
    if(!empty($record['changes_requested']))return array_replace($out,['category'=>'review','label'=>'Changes requested']);
    if(!empty($record['draft']))return array_replace($out,['category'=>'review','label'=>'Draft PR']);
    if($out['observed_state']==='failure')return array_replace($out,['category'=>'failing','label'=>'Checks need attention']);
    if(in_array($out['observed_state'],['running','queued'],true))return array_replace($out,['category'=>'waiting','label'=>'Waiting for checks']);
    $counts=$out['counts'];
    if($out['observed_state']==='passed'&&$countsValid&&empty($record['checks_omitted'])&&($counts['success']??0)>0
        &&array_sum(array_intersect_key($counts,array_flip(['failure','cancelled','running','queued','unknown'])))===0&&$out['merge_status']==='observed_clean')
        return array_replace($out,['category'=>'checks_passed','label'=>'Discovered checks passed']);
    return $out;
}

/** One bounded page of private Chat groups. No Chat creation, history/body reads or owner writes. */
function vp3_github_dashboard_groups_v1(PDO $pdo,array $actor,array $watches,?array $grant,int $now,string $cursor):array
{
    $result=['items'=>[],'next_cursor'=>null,'available'=>false,'scope_checks'=>[]];
    if(!$grant||empty($grant['policy']['agent_read'])||!vp3_chat_github_watches_ready_v1($pdo))return $result;
    $params=[(int)$actor['id']];$where='';
    if($cursor!==''){
        if(!preg_match('/\A([1-9][0-9]{0,9}):([a-f0-9]{32})\z/D',$cursor,$m)||(int)$m[1]>4102444800)throw new Vp3DevelopmentGitHubErrorV1('Choose a current watch-group page.',422);
        $where=' AND (created_epoch<? OR (created_epoch=? AND id<?))';$params[]=(int)$m[1];$params[]=(int)$m[1];$params[]=$m[2];
    }
    $q=$pdo->prepare('SELECT id,agent_id,conversation_id,message_id,member_count,created_epoch FROM chat_github_watch_groups_v1 WHERE owner_user_id=?'.$where.' ORDER BY created_epoch DESC,id DESC LIMIT 11');
    $q->execute($params);$rows=$q->fetchAll(PDO::FETCH_ASSOC);$q->closeCursor();$more=count($rows)>10;$rows=array_slice($rows,0,10);
    if($more){$last=end($rows);$result['next_cursor']=(int)$last['created_epoch'].':'.$last['id'];}
    $result['available']=true;
    foreach($rows as $row){
        $generation=vp3_github_dashboard_group_stamp_v1($pdo,(int)$actor['id'],$row['id'],$row);
        try{$scope=vp3_private_owner_chat_scope_v1($pdo,$actor,(int)$row['agent_id'],(int)$row['conversation_id']);}
        catch(Vp3PrivateOwnerChatExceptionV1){continue;}
        $q=$pdo->prepare("SELECT context_json FROM chat_messages WHERE id=? AND conversation_id=? AND user_id IS NULL AND role='assistant'");
        $q->execute([(int)$row['message_id'],(int)$row['conversation_id']]);$marker=$q->fetchColumn();$q->closeCursor();
        if(!is_string($marker)||(json_decode($marker,true)['chat_github_watch_group_id']??null)!==$row['id'])continue;
        $members=[];
        foreach(vp3_chat_github_watch_members_v1($pdo,$row['id']) as $member)$members[]=['watch_id'=>$member['watch_id'],'source_label'=>$member['source_label'],'watch'=>$watches[$member['watch_id']]??null];
        try{$graph=vp3_github_dependencies_project_v1($pdo,$scope,$row['id'],$members,$grant,$now);}
        catch(Throwable){$graph=['available'=>false,'reason'=>'plan_unavailable'];}
        $nodes=[];
        foreach($graph['nodes']??[] as $node)$nodes[]=['watch_id'=>$node['watch_id'],'label'=>$node['label'],'status'=>$node['status'],
            'reason'=>$node['reason'],'requires'=>$node['requires'],'blocking_dependencies'=>$node['blocking_dependencies']];
        $result['items'][]=['id'=>$row['id'],'count'=>(int)$row['member_count'],'created_epoch'=>(int)$row['created_epoch'],
            'agent_id'=>(int)$row['agent_id'],'conversation_id'=>(int)$row['conversation_id'],'watch_ids'=>array_column($members,'watch_id'),'chat_url'=>url('/chat.php?agent='.(int)$row['agent_id'].'&conversation_id='.(int)$row['conversation_id']),
            'dependencies'=>['available'=>!empty($graph['available']),'saved'=>!empty($graph['saved']),'reason'=>$graph['reason']??'unavailable',
                'nodes'=>$nodes,'order'=>$graph['order']??[],'merge_authorized'=>false]];
        $result['scope_checks'][]=[$scope,$row,$marker,$generation];
    }
    return $result;
}

function vp3_github_dashboard_v1(PDO $pdo,array $actor,string $cursor=''):array
{
    if($pdo->inTransaction())throw new LogicException('Read the dashboard outside a storage transaction.');
    if($cursor!==''&&!preg_match('/\A[1-9][0-9]{0,9}:[a-f0-9]{32}\z/D',$cursor))throw new Vp3DevelopmentGitHubErrorV1('Choose a current watch-group page.',422);
    $actor=vp3_github_dashboard_owner_v1($pdo,$actor);$now=time();$grant=vp3_github_dashboard_grant_v1($pdo,$actor);$stamp=vp3_github_dashboard_stamp_v1($grant);
    $ready=vp3_github_watches_ready_v1($pdo);$health=vp3_github_watch_health_v1($pdo,$now);$raw=[];$watches=[];$cards=[];$proof=[];
    if($ready){
        $q=$pdo->prepare('SELECT * FROM agent_github_watches_v1 WHERE owner_user_id=? ORDER BY created_epoch DESC,id LIMIT 50');$q->execute([(int)$actor['id']]);$raw=$q->fetchAll(PDO::FETCH_ASSOC);$q->closeCursor();
        foreach($raw as $row){$proof[$row['id']]=vp3_github_dashboard_watch_stamp_v1($row);$watch=vp3_github_watch_public_v1($pdo,$row,$grant,$now,$health);
            $watches[$row['id']]=$watch;$cards[]=vp3_github_dashboard_card_v1($watch);}
    }
    $groups=vp3_github_dashboard_groups_v1($pdo,$actor,$watches,$grant,$now,$cursor);
    // Recheck source/control generations and original private Chat before disclosure.
    foreach($groups['scope_checks'] as [$scope,$row,$marker,$generation]){
        $q=$pdo->prepare("SELECT context_json FROM chat_messages WHERE id=? AND conversation_id=? AND user_id IS NULL AND role='assistant'");$q->execute([(int)$row['message_id'],(int)$row['conversation_id']]);$current=$q->fetchColumn();$q->closeCursor();
        if($current!==$marker)throw new Vp3DevelopmentGitHubErrorV1('The original Chat watch card changed. Refresh this overview.',409);
        vp3_private_owner_chat_scope_v1($pdo,$actor,$scope['agent_id'],$scope['conversation_id']);
        if(!hash_equals($generation,vp3_github_dashboard_group_stamp_v1($pdo,(int)$actor['id'],$row['id'])))throw new Vp3DevelopmentGitHubErrorV1('The saved dependency group changed. Refresh this overview.',409);
    }
    if($ready){
        $q=$pdo->prepare('SELECT id,revision,status,grant_stamp,evidence_revision,last_success_epoch,updated_epoch FROM agent_github_watches_v1 WHERE owner_user_id=? ORDER BY created_epoch DESC,id LIMIT 50');$q->execute([(int)$actor['id']]);$latest=[];
        foreach($q->fetchAll(PDO::FETCH_ASSOC) as $row)$latest[$row['id']]=vp3_github_dashboard_watch_stamp_v1($row);$q->closeCursor();
        if($proof!==$latest)throw new Vp3DevelopmentGitHubErrorV1('Saved watches changed. Refresh this overview.',409);
    }
    unset($groups['scope_checks']);vp3_github_dashboard_owner_v1($pdo,$actor);
    if(!hash_equals($stamp,vp3_github_dashboard_stamp_v1(vp3_github_dashboard_grant_v1($pdo,$actor))))throw new Vp3DevelopmentGitHubErrorV1('GitHub access changed. Refresh your connection.',409);
    $counts=array_fill_keys(['total','attention','failing','waiting','review','checks_passed','merged','closed','inactive','unverified'],0);
    foreach($cards as $card){$counts['total']++;$counts[$card['category']]++;}
    return ['available'=>$ready,'connected'=>$grant!==null,'updates'=>!empty($grant['policy']['updates']),'as_of_epoch'=>$now,
        'health'=>$health,'counts'=>$counts,'watches'=>$cards,'groups'=>$groups,'watch_limit'=>50,'merge_authorized'=>false,
        'meaning'=>'Saved observations for your own watched PRs. Passing discovered checks does not certify branch rules or authorize a merge.'];
}
