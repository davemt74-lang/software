<?php
declare(strict_types=1);

require_once __DIR__.'/agent-role-journal-v3.php';

/** Persist a position, never a task title, a task ID or a copy of the list. */
function vp3_ob1_task_progress_v4(PDO $db,array $scope,string $authority,string $digest):array
{
    $q=$db->prepare("SELECT item_count,status FROM vp3_role_journal_v3 WHERE ".VP3_ROLE_WHERE_V3."
        AND role_id='tasks' AND kind='list_detail' AND authority=? AND evidence=?
        AND expiry_epoch>? ORDER BY item_count DESC LIMIT 1");
    $q->execute([...$scope,$authority,$digest,time()]);
    $row=$q->fetch(PDO::FETCH_ASSOC);
    return [(int)($row['item_count']??0),in_array($row['status']??null,['shortened','partial_text'],true)];
}

/** A private review question is scoped to one current Office inventory, not to a list name.
 * At most one extra page per assessment. Reading a preview never advances a position.
 */
function vp3_ob1_task_page_v4(PDO $db,array $user,array $policy,array $epochs,array $evidence):?array
{
    if(!isset($epochs['tasks'])||!vp3_role_ready_v3($db))return null;
    foreach($evidence as $key=>$item){
        if(($item['kind']??'')!=='specialist_finding'||($item['specialist']??'')!=='tasks'
            ||($item['coverage']??null)!=='limited'||($item['status']??null)!=='ready'
            ||($item['ref']??null)!==$key||!preg_match('/^specialist:office:(task-list:[1-9][0-9]{0,17})$/D',$key,$m)
            ||!preg_match('/^[a-f0-9]{64}$/D',$item['inventory_revision']??''))continue;
        require_once __DIR__.'/agent-initiative-office-entry-source-v1.php';
        $scope=vp3_role_scope_v3($user,$policy);
        $digest=vp3_role_hash_v3([$key,$item['inventory_revision']]);
        [$after,$short]=vp3_ob1_task_progress_v4($db,$scope,$epochs['tasks'],$digest);
        $source=vp3_initiative_office_entry_source_v1($db,vp3_initiative_tools_scope_v1($db,$user,$policy),$policy,$m[1],$after);
        if(($source['revision']??null)!==$item['inventory_revision'])throw new Vp3InitiativeSourcesChangedV1('tasks','revised');
        $page=$source['record']['detail_page'];
        if(!$page['items'])continue;
        $more=$page['through']<$page['authorized_count'];
        $status=($page['shortened']||$short)?($more?'partial_text':'shortened'):($more?'partial':'read');
        return ['source'=>$key,'digest'=>$digest,'status'=>$status,'page'=>$page];
    }
    return null;
}

/** The surrounding transaction already verified native sources, owner, lease and role epoch.
 * A different successful assessment may have reached this page during inference.
 */
function vp3_ob1_task_ack_v4(PDO $db,array $scope,string $authority,array $review,int $run):void
{
    $page=$review['page'];
    [$after]=vp3_ob1_task_progress_v4($db,$scope,$authority,$review['digest']);
    if($after!==$page['after']||$page['through']<=$after||$run<1||!$db->inTransaction())
        throw new Vp3InitiativeSourcesChangedV1('tasks','superseded');
    $now=time();
    vp3_role_record_v3($db,$scope,'tasks','list_detail',$review['digest'].'/'.$after,$authority,
        $review['digest'],$review['status'],$page['through'],$now,$now,$now+7*86400,$run);
}
