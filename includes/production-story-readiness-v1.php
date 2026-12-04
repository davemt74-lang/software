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
