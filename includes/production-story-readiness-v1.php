<?php
declare(strict_types=1);

/** Keep review decisions in the desk's existing ordered activity log. */
function vp3_desk_story_reviews_v1(PDO $pdo, string $production, array $ids): array
{
    $placeholders=implode(',',array_fill(0,count($ids),'?'));
    $rows=vp3_desk_q_v1($pdo,"SELECT a.target_id,a.label,a.event_number,a.created_epoch
        FROM vp3_desk_activity_v1 a JOIN (
            SELECT target_id,MAX(event_number) AS latest
            FROM vp3_desk_activity_v1
            WHERE production_id=? AND target_id IN ($placeholders) AND label IN ('story_marked_ready','story_needs_review')
            GROUP BY target_id
        ) r ON r.target_id=a.target_id AND r.latest=a.event_number
        WHERE a.production_id=? AND a.label IN ('story_marked_ready','story_needs_review')",
        [$production,...$ids,$production])->fetchAll(PDO::FETCH_ASSOC);
    return array_column($rows,null,'target_id');
}

/** Call only with visible story card IDs from this production. */
function vp3_desk_story_readiness_v1(PDO $pdo, array $s, array $ids, bool $details=false): array
{
    if (!$ids) return [];
    $production=$s['production']['id'];
    $reviews=vp3_desk_story_reviews_v1($pdo,$production,$ids);
    $stories=[];
    foreach ($ids as $id) {
        $review=$reviews[$id]??null;
        $stories[$id]=[
            'state'=>match($review['label']??null) {
                'story_marked_ready'=>'ready','story_needs_review'=>'needs_review',default=>'not_reviewed',
            },
            'open_count'=>0,'overdue_count'=>0,'blocked_count'=>0,'next_due_epoch'=>0,
        ];
        if ($details) $stories[$id]['tasks']=[];
    }
    $snapshot=[];
    if (vp3_desk_tasks_ready_v1($pdo)) {
        $placeholders=implode(',',array_fill(0,count($ids),'?'));
        $progress=vp3_desk_task_handoffs_ready_v1($pdo)?'t.progress_state':"'open'";
        $rows=vp3_desk_q_v1($pdo,"SELECT n.id,n.folder_id,n.title,n.revision,t.completed_epoch,t.due_epoch,t.timezone,$progress AS progress_state
            FROM vp3_desk_nodes_v1 n JOIN vp3_desk_tasks_v1 t ON t.node_id=n.id
            WHERE n.production_id=? AND n.kind='production_task' AND n.deleted=0 AND n.shared=1
            AND n.contributor_id=? AND n.folder_id IN ($placeholders)
            ORDER BY n.folder_id,t.completed_epoch>0,CASE WHEN $progress='blocked' THEN 0 ELSE 1 END,
                CASE WHEN t.due_epoch=0 THEN 999999999999 ELSE t.due_epoch END,n.id",
            [$production,(int)$s['production']['owner_user_id'],...$ids])->fetchAll(PDO::FETCH_ASSOC);
        $now=time();
        foreach ($rows as $task) {
            $story=&$stories[$task['folder_id']];
            $open=(int)$task['completed_epoch']===0;
            $due=(int)$task['due_epoch'];
            $overdue=$open&&$due>0&&$due<$now;
            if ($open) {
                ++$story['open_count'];
                $story['overdue_count']+=(int)$overdue;
                $story['blocked_count']+=(int)($task['progress_state']==='blocked');
                if ($due>=$now&&(!$story['next_due_epoch']||$due<$story['next_due_epoch'])) $story['next_due_epoch']=$due;
            }
            if ($details) {
                $snapshot[$task['folder_id']][]=[$task['id'],(int)$task['revision']];
                $story['tasks'][]=['id'=>$task['id'],'title'=>$task['title'],'due_epoch'=>$due,'timezone'=>$task['timezone'],
                    'progress'=>$open?$task['progress_state']:'completed','overdue'=>$overdue];
            }
            unset($story);
        }
    }
    if ($details&&$s['role']==='owner'&&$s['production']['state']==='active') {
        foreach ($ids as $id) {
            $stories[$id]['review_token']=hash('sha256',json_encode(
                [$production,$id,(int)($reviews[$id]['event_number']??0),$snapshot[$id]??[]],JSON_THROW_ON_ERROR
            ));
        }
    }
    return $stories;
}

function vp3_desk_mark_story_ready_v1(PDO $pdo, array $s, array $in): array
{
    if ($s['role']!=='owner') throw new RuntimeException('Only the production owner can mark a story ready.',403);
    $id=vp3_desk_id_v1($in['id']??null);
    $story=vp3_desk_row_v1($pdo,$s,'nodes',$id);
    if ($story['kind']!=='story'||!vp3_desk_node_visible_v1($pdo,$s,$story)||!vp3_desk_source_safe_v1($pdo,$s,$story)['available']) {
        throw new RuntimeException('Story unavailable.',404);
    }
    vp3_desk_revision_v1($story,$in['expected_revision']??null);
    $token=$in['review_token']??null;
    if (!is_string($token)||!preg_match('/\A[a-f0-9]{64}\z/D',$token)) throw new RuntimeException('Open the story to review its readiness.',422);
    $current=vp3_desk_story_readiness_v1($pdo,$s,[$id],true)[$id];
    if (!hash_equals($current['review_token'],$token)) throw new RuntimeException('The story’s work changed. Refresh readiness and review it again.',409);
    if ($current['state']!=='ready') vp3_desk_event_v1($pdo,$s,'story_marked_ready',$id);
    return ['id'=>$id,'revision'=>(int)$story['revision']];
}

/** The task change and story review flag share the production transaction. */
function vp3_desk_story_needs_review_v1(PDO $pdo, array $s, ?string $story): void
{
    if (!$story) return;
    $review=vp3_desk_story_reviews_v1($pdo,$s['production']['id'],[$story])[$story]??null;
    if (($review['label']??null)==='story_marked_ready') vp3_desk_event_v1($pdo,$s,'story_needs_review',$story);
}

/** Read pending reviews across the actor's active productions. */
function vp3_desk_story_review_queue_v1(PDO $pdo, int $actor, mixed $after): array
{
    if (!is_string($after)) throw new RuntimeException('Choose a saved story review page.',422);
    $at=time();$cursor=[];
    if ($after!=='') {
        if (!preg_match('/\A([0-9]{1,12}):([01]):([0-9]{1,12}):([a-f0-9]{32})\z/D',$after,$cursor)) {
            throw new RuntimeException('Choose a saved story review page.',422);
        }
        if ((int)$cursor[1]>$at || (int)$cursor[1]<$at-900) throw new RuntimeException('Refresh Production Home before loading more reviews.',409);
        $at=(int)$cursor[1];
    }
    $owned=(bool)vp3_desk_q_v1($pdo,"SELECT 1 FROM vp3_productions_v1 WHERE owner_user_id=? AND state='active' LIMIT 1",[$actor])->fetchColumn();
    if (!$owned || !vp3_desk_tasks_ready_v1($pdo)) return ['ok'=>true,'can_review'=>$owned,'items'=>[],'next'=>''];

    // A review flag follows its triggering task event in the same locked write, including on earlier builds.
    $sql="SELECT q.* FROM (
      SELECT p.id AS production_id,p.title AS production_title,n.id AS story_id,
        COALESCE(NULLIF(n.title,''),s.title) AS story_title,n.contributor_id,n.source_owner_id,
        review.created_epoch AS review_epoch,cause.label AS trigger_label,task.id AS task_id,task.title AS task_title,
        COALESCE(d.overdue_count,0) AS overdue_count,COALESCE(d.next_due_epoch,0) AS next_due_epoch,
        CASE WHEN d.overdue_count>0 THEN 0 ELSE 1 END AS overdue_order,
        COALESCE(d.next_due_epoch,999999999999) AS deadline_order
      FROM vp3_productions_v1 p JOIN vp3_desk_nodes_v1 n ON n.production_id=p.id AND n.kind='story' AND n.deleted=0
      JOIN vp3_production_stories_v1 s ON s.id=n.source_id AND s.production_id=p.id AND s.owner_user_id=n.source_owner_id
      JOIN vp3_desk_activity_v1 review ON review.id=(SELECT r.id FROM vp3_desk_activity_v1 r
        WHERE r.production_id=p.id AND r.target_id=n.id AND r.label IN ('story_marked_ready','story_needs_review')
        ORDER BY r.event_number DESC,r.id DESC LIMIT 1) AND review.label='story_needs_review'
      LEFT JOIN vp3_desk_activity_v1 cause ON cause.production_id=p.id AND cause.event_number=review.event_number-1
        AND cause.user_id=review.user_id AND cause.label IN ('task_progress_blocked','task_reopened')
        AND EXISTS (SELECT 1 FROM vp3_desk_nodes_v1 original WHERE original.id=cause.target_id
          AND original.production_id=p.id AND original.folder_id=n.id AND original.kind='production_task')
      LEFT JOIN vp3_desk_nodes_v1 task ON task.id=cause.target_id AND task.production_id=p.id AND task.folder_id=n.id
        AND task.kind='production_task' AND task.contributor_id=p.owner_user_id AND task.deleted=0 AND task.shared=1
        AND EXISTS (SELECT 1 FROM vp3_desk_tasks_v1 t WHERE t.node_id=task.id)
      LEFT JOIN (
        SELECT child.production_id,child.folder_id,
          SUM(CASE WHEN t.due_epoch>0 AND t.due_epoch<? THEN 1 ELSE 0 END) AS overdue_count,
          MIN(CASE WHEN t.due_epoch>=? THEN t.due_epoch END) AS next_due_epoch
        FROM vp3_desk_nodes_v1 child JOIN vp3_desk_tasks_v1 t ON t.node_id=child.id
        JOIN vp3_productions_v1 parent ON parent.id=child.production_id
        WHERE parent.owner_user_id=? AND parent.state='active' AND child.contributor_id=parent.owner_user_id
          AND child.kind='production_task' AND child.deleted=0 AND child.shared=1 AND t.completed_epoch=0
        GROUP BY child.production_id,child.folder_id
      ) d ON d.production_id=p.id AND d.folder_id=n.id
      WHERE p.owner_user_id=? AND p.state='active' AND (n.contributor_id=p.owner_user_id OR (n.shared=1 AND EXISTS (
        SELECT 1 FROM vp3_production_members_v1 m JOIN users u ON u.id=m.user_id AND u.is_active=1
        WHERE m.production_id=p.id AND m.user_id=n.contributor_id AND m.role IN ('producer','editor','contributor','viewer'))))
    ) q";
    $args=[$at,$at,$actor,$actor];
    if ($cursor) {
        $sql.=' WHERE q.overdue_order>CAST(? AS DECIMAL(18,0)) OR (q.overdue_order=CAST(? AS DECIMAL(18,0))
            AND (q.deadline_order>CAST(? AS DECIMAL(18,0)) OR (q.deadline_order=CAST(? AS DECIMAL(18,0)) AND q.story_id>?)))';
        array_push($args,(int)$cursor[2],(int)$cursor[2],(int)$cursor[3],(int)$cursor[3],$cursor[4]);
    }
    $rows=vp3_desk_q_v1($pdo,$sql.' ORDER BY q.overdue_order,q.deadline_order,q.story_id LIMIT 51',$args)->fetchAll(PDO::FETCH_ASSOC);
    $items=[];$accounts=[$actor=>true];$last=null;
    foreach ($rows as $row) {
        if (count($items)===25) break;
        $last=$row;
        foreach ([(int)$row['contributor_id'],(int)$row['source_owner_id']] as $id) {
            if (!array_key_exists($id,$accounts)) {
                try { vp3_desk_user_v1($pdo,$id);$accounts[$id]=true; }
                catch (RuntimeException $error) {
                    if ($error instanceof PDOException || $error->getCode()!==403) throw $error;
                    $accounts[$id]=false;
                }
            }
            if (!$accounts[$id]) continue 2;
        }
        $items[]=[
            'production_id'=>$row['production_id'],'production_title'=>$row['production_title'],
            'story_id'=>$row['story_id'],'story_title'=>$row['story_title'],
            'task_id'=>$row['task_id'],'task_title'=>$row['task_title'],
            'reason'=>match($row['trigger_label']) {'task_progress_blocked'=>'blocked','task_reopened'=>'reopened',default=>null},
            'review_epoch'=>(int)$row['review_epoch'],'overdue_count'=>(int)$row['overdue_count'],'next_due_epoch'=>(int)$row['next_due_epoch'],
        ];
    }
    $next=$last&&(count($rows)===51||$last!==end($rows))
        ?implode(':',[$at,$last['overdue_order'],$last['deadline_order'],$last['story_id']]):'';
    return ['ok'=>true,'can_review'=>true,'items'=>$items,'next'=>$next];
}
