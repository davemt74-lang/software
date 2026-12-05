<?php
declare(strict_types=1);

/** Read the shared Desk task rows through their current production permissions. */
function vp3_production_task_queue_v1(PDO $pdo, int $actor, array $in, callable $authority): array
{
    if (array_diff(array_keys($in),['scope','production_id','filter','timezone','cursor'])) {
        throw new RuntimeException('Unsupported production task filters.',422);
    }
    $scope=$in['scope']??null;
    $filter=$in['filter']??'open';
    if (!in_array($scope,['mine','team','managed_revisions'],true) ||
        !in_array($filter,['open','overdue','today','upcoming','unscheduled','completed',...($scope==='team'?['unassigned','blocked']:[])],true)) {
        throw new RuntimeException('Choose a production task view.',422);
    }
    if ($scope!=='team' && array_key_exists('production_id',$in)) throw new RuntimeException('Choose a team view to filter by production.',422);
    $production=$scope==='team'?vp3_desk_id_v1($in['production_id']??null):null;
    require_once __DIR__.'/agent-reminders-v1.php';
    try {
        $zone=new DateTimeZone(reminder_zone_v1($in['timezone']??'UTC'));
    } catch (InvalidArgumentException $error) {
        throw new RuntimeException($error->getMessage(),422,$error);
    }
    if (!vp3_desk_tasks_ready_v1($pdo)) throw new RuntimeException('Run Database Upgrade for production tasks.',503);

    return vp3_desk_transaction_v1($pdo,static function() use($pdo,$actor,$in,$authority,$scope,$filter,$production,$zone): array {
        $authority();
        vp3_desk_user_v1($pdo,$actor);
        $team=$production!==null?vp3_desk_scope_v1($pdo,$actor,$production):null;
        if ($team && $team['role']!=='owner') throw new RuntimeException('Only the production owner can open Team Tasks.',403);
        $supportsProgress=vp3_desk_task_handoffs_ready_v1($pdo);
        if ($filter==='blocked' && !$supportsProgress) throw new RuntimeException('Run Database Upgrade for task progress.',503);

        $key=hash('sha256',json_encode([$actor,$scope,$production,$filter,$zone->getName()],JSON_THROW_ON_ERROR));
        $now=time();
        $asOf=$now;
        $cursor=$in['cursor']??'';
        $after=null;
        if ($cursor!=='') {
            if (!is_string($cursor)||strlen($cursor)>1200||!preg_match('/\A(?:[a-f0-9]{2})+\z/D',$cursor)) {
                throw new RuntimeException('Choose a saved task page.',422);
            }
            $after=json_decode(ai_decrypt_secret(hex2bin($cursor)),true);
            if (!is_array($after)||($after['key']??null)!==$key||!is_int($after['at']??null)||
                $after['at']>$now||$after['at']<$now-900||!is_int($after['sort']??null)) {
                throw new RuntimeException('Refresh this task view before loading more.',409);
            }
            vp3_desk_id_v1($after['id']??null);
            $asOf=$after['at'];
        }
        $tomorrow=(new DateTimeImmutable('@'.$asOf))->setTimezone($zone)->setTime(0,0)->modify('+1 day')->getTimestamp();
        $sort=$filter==='completed'?'-t.completed_epoch':'CASE WHEN t.due_epoch=0 THEN 999999999999 ELSE t.due_epoch END';
        $sql="SELECT n.*,t.assignee_id,$sort AS queue_order FROM vp3_desk_tasks_v1 t JOIN vp3_desk_nodes_v1 n ON n.id=t.node_id
            JOIN vp3_productions_v1 p ON p.id=n.production_id JOIN users u ON u.id=p.owner_user_id
            WHERE n.kind='production_task' AND n.deleted=0 AND n.shared=1 AND n.contributor_id=p.owner_user_id AND u.is_active=1";
        $args=[];
        if ($team) {
            $sql.=' AND p.id=?';
            $args[]=$production;
        } elseif ($scope==='managed_revisions') {
            if (!vp3_desk_video_revisions_ready_v1($pdo)) throw new RuntimeException('Run Database Upgrade for video revision assignments.',503);
            $sql.=" AND p.owner_user_id=? AND p.state='active' AND EXISTS (SELECT 1 FROM vp3_desk_video_revision_tasks_v1 r WHERE r.task_id=n.id)";
            $args=[$actor];
        } else {
            $sql.=" AND p.state='active' AND t.assignee_id=? AND (p.owner_user_id=? OR EXISTS (
                SELECT 1 FROM vp3_production_members_v1 m WHERE m.production_id=p.id AND m.user_id=? AND m.role IN ('producer','editor','contributor')))";
            $args=[$actor,$actor,$actor];
        }
        $sql.=$filter==='completed'?' AND t.completed_epoch>0':' AND t.completed_epoch=0';
        $sql.=match($filter) {
            'overdue'=>' AND t.due_epoch>0 AND t.due_epoch<?',
            'today'=>' AND t.due_epoch>=? AND t.due_epoch<?',
            'upcoming'=>' AND t.due_epoch>=?',
            'unscheduled'=>' AND t.due_epoch=0',
            'blocked'=>" AND t.progress_state='blocked'",
            default=>'',
        };
        $args=array_merge($args,match($filter) {
            'overdue'=>[$asOf],'today'=>[$asOf,$tomorrow],'upcoming'=>[$tomorrow],default=>[],
        });
        if ($after) {
            $sql.=" AND (($sort)>CAST(? AS DECIMAL(18,0)) OR (($sort)=CAST(? AS DECIMAL(18,0)) AND n.id>?))";
            array_push($args,$after['sort'],$after['sort'],$after['id']);
        }
        // One production has at most 500 cards. Inspect all assignments for the
        // Unassigned filter so disabled accounts cannot hide behind a later page.
        $limit=$filter==='unassigned'?501:51;
        $rows=vp3_desk_q_v1($pdo,$sql.' ORDER BY queue_order,n.id LIMIT '.$limit,$args)->fetchAll(PDO::FETCH_ASSOC);
        $items=[];$members=[];$last=null;$more=false;
        foreach ($rows as $n) {
            if (count($items)===25) { $more=true; break; }
            $last=$n;
            try {
                $s=$team??vp3_desk_scope_v1($pdo,$actor,$n['production_id']);
            } catch (RuntimeException $error) {
                if ($error instanceof PDOException||!in_array($error->getCode(),[403,404],true)) throw $error;
                continue;
            }
            if (!$team && (!$s['write'] || $s['production']['state']!=='active')) continue;
            if ($filter==='unassigned' && (int)$n['assignee_id']>0) {
                $memberId=(int)$n['assignee_id'];
                if (!array_key_exists($memberId,$members)) $members[$memberId]=vp3_desk_task_member_v1($pdo,$s,$memberId)!==null;
                if ($members[$memberId]) continue;
            }
            $view=vp3_desk_node_view_v1($pdo,$s,$n);
            $task=$view['source']['task']??null;
            if (!$task || ($scope==='mine' && $task['assignee_id']!==$actor)
                || ($scope==='managed_revisions' && ($s['role']!=='owner'||!$task['video_revision']))) continue;
            $due=$task['due_epoch'];
            $bucket=$task['completed']?'completed':($due===0?'unscheduled':($due<$asOf?'overdue':($due<$tomorrow?'today':'upcoming')));
            if (match ($filter) {
                'open','unassigned'=>$task['completed'],
                'blocked'=>$task['progress']!=='blocked',
                default=>$bucket!==$filter,
            }) continue;
            if ($filter==='unassigned' && $task['assignee_id']!==0) continue;
            $items[]=[
                'id'=>$view['id'],'title'=>$view['title'],'revision'=>$view['revision'],'production_id'=>$n['production_id'],
                'production_title'=>$s['production']['title'],'bucket'=>$bucket,'can_edit'=>$view['can_edit'],
                'priority'=>$task['priority'],'repeat_days'=>$task['repeat_days'],'assignee_name'=>$task['assignee_name'],'due_epoch'=>$due,'can_update'=>$task['can_update'],
                'progress'=>$task['progress'],'progress_note'=>$task['progress_note'],'can_progress'=>$task['can_progress'],
                'can_view_history'=>$task['can_view_history'],
                'email_id'=>$task['email_id'],'story_id'=>$task['story_id'],
                'video_revision'=>$task['video_revision']??null,'video_review'=>$task['video_review']??null,
            ];
        }
        $next='';
        if ($last && ($more||count($rows)===$limit)) {
            $encrypted=ai_encrypt_secret(json_encode(['key'=>$key,'at'=>$asOf,'sort'=>(int)$last['queue_order'],'id'=>$last['id']],JSON_THROW_ON_ERROR));
            if ($encrypted==='') throw new RuntimeException('Production task pagination is unavailable.',503);
            $next=bin2hex($encrypted);
        }
        return ['ok'=>true,'items'=>$items,'next_cursor'=>$next,'supports_progress'=>$supportsProgress];
    });
}
