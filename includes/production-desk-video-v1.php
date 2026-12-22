<?php
declare(strict_types=1);
require_once __DIR__.'/video-project-state-v1.php';
require_once __DIR__.'/production-cut-inputs-v5.php';

function vp3_desk_video_need_v1(PDO $pdo): void
{
    if (!vp3_desk_video_ready_v1($pdo)) throw new RuntimeException('Run Database Upgrade for finished video delivery.',503);
}

function vp3_desk_video_row_v1(PDO $pdo,string $id): ?array
{
    if (!vp3_desk_video_ready_v1($pdo)) return null;
    return vp3_desk_q_v1($pdo,'SELECT * FROM vp3_desk_video_deliveries_v1 WHERE node_id=?',[$id])->fetch(PDO::FETCH_ASSOC) ?: null;
}

/** A historical delivery always identifies the exact rendered asset and saved project revision. */
function vp3_desk_video_source_matches_v1(array $delivery,array $node,array $asset): bool
{
    $metadata=json_decode((string)($asset['metadata_json']??''),true);
    return $node['kind']==='media' && $delivery['production_id']===$node['production_id']
        && (int)$node['contributor_id']===(int)$delivery['source_owner_id']
        && (int)$node['source_owner_id']===(int)$delivery['source_owner_id']
        && (int)$node['source_id']===(int)$asset['id'] && (int)$asset['id']===(int)$delivery['asset_id']
        && (int)$asset['user_id']===(int)$delivery['source_owner_id']
        && $asset['source']==='video_export' && $asset['media_type']==='video' && $asset['mime_type']==='video/mp4'
        && ($metadata['export_id']??null)===$delivery['export_id']
        && ($metadata['project_id']??null)===(int)$delivery['project_id']
        && ($metadata['project_revision']??null)===$delivery['project_revision'];
}

/** Only a currently available, exact ready receipt in the actor's own private Chat can be submitted. */
function vp3_desk_video_origin_v1(PDO $pdo,int $actor,array $in): array
{
    vp3_desk_video_need_v1($pdo);
    require_once __DIR__.'/video-export-chat-v1.php';
    if (!vp3_video_export_chat_ready_v1($pdo)) throw new RuntimeException('Run Database Upgrade for export delivery.',503);
    $export=vp3_desk_id_v1($in['export_id']??null);
    $assetId=vp3_desk_int_v1($in['asset_id']??null,1);
    $message=vp3_desk_int_v1($in['message_id']??null,1);
    $receipt=vp3_desk_q_v1($pdo,"SELECT t.* FROM vp3_phone_chat_turns_v1 t
        JOIN chat_messages m ON m.id=t.assistant_message_id AND m.conversation_id=t.conversation_id AND m.role='assistant'
        WHERE t.owner_user_id=? AND t.assistant_message_id=? AND t.map_link='video_export' AND t.map_device_id=?
        AND t.query_hash=?",[$actor,$message,$export,hash('sha256','ready:'.$assetId)])->fetch(PDO::FETCH_ASSOC);
    if (!$receipt) throw new RuntimeException('This finished export is unavailable. Reopen the ready card.',404);
    $scope=vp3_private_owner_chat_scope_v1($pdo,['id'=>$actor],(int)$receipt['agent_id'],(int)$receipt['conversation_id'],true);
    $job=vp3_video_export_chat_job_v1($pdo,$export,$actor,true);
    if (!$job || $job['state']!=='ready' || (int)$job['asset_id']!==$assetId
        || (int)$job['agent_id']!==$scope['agent_id'] || (int)$job['conversation_id']!==$scope['conversation_id']) {
        throw new RuntimeException('This finished export changed. Reopen the ready card.',409);
    }
    $asset=media_studio_asset($assetId,$scope['user']);
    $metadata=$asset?json_decode((string)$asset['metadata_json'],true):null;
    if (!$asset || !media_studio_asset_payload($asset)['available'] || $asset['source']!=='video_export'
        || $asset['media_type']!=='video' || $asset['mime_type']!=='video/mp4'
        || ($metadata['export_id']??null)!==$export || ($metadata['project_id']??null)!==(int)$job['project_id']
        || ($metadata['project_revision']??null)!==$job['revision']) {
        throw new RuntimeException('The exact exported video is no longer available.',409);
    }
    vp3_cut_require_current_v5($pdo,$actor,(int)$job['project_id'],$job['revision'],$export);
    return ['job'=>$job,'asset'=>$asset];
}

/** A production owner may select their saved native stories; other roles need a visible story card. */
function vp3_desk_video_story_v1(PDO $pdo,array $s,string $id): ?array
{
    $story=vp3_desk_q_v1($pdo,'SELECT id,title FROM vp3_production_stories_v1 WHERE id=? AND production_id=? AND owner_user_id=?',
        [$id,$s['production']['id'],(int)$s['production']['owner_user_id']])->fetch(PDO::FETCH_ASSOC);
    if (!$story) return null;
    $nodes=vp3_desk_q_v1($pdo,"SELECT * FROM vp3_desk_nodes_v1 WHERE production_id=? AND kind='story'
        AND source_id=? AND source_owner_id=? AND deleted=0 ORDER BY created_epoch,id",
        [$s['production']['id'],$id,(int)$s['production']['owner_user_id']])->fetchAll(PDO::FETCH_ASSOC);
    foreach ($nodes as $node) {
        if (vp3_desk_node_visible_v1($pdo,$s,$node)) return $story+['node_id'=>$node['id']];
    }
    return $s['actor']===(int)$s['production']['owner_user_id'] ? $story+['node_id'=>null] : null;
}

function vp3_desk_video_destinations_v1(PDO $pdo,int $actor,array $in): array
{
    vp3_desk_video_origin_v1($pdo,$actor,$in);
    $after=$in['after']??'';
    if ($after!=='') vp3_desk_id_v1($after);
    if (isset($in['production_id'])) {
        $s=vp3_desk_scope_v1($pdo,$actor,vp3_desk_id_v1($in['production_id']));
        if (!$s['write'] || $s['production']['state']!=='active') throw new RuntimeException('Choose an active production you can contribute to.',403);
        $rows=vp3_desk_q_v1($pdo,'SELECT id FROM vp3_production_stories_v1 WHERE production_id=? AND id>? ORDER BY id LIMIT 31',
            [$s['production']['id'],$after])->fetchAll(PDO::FETCH_ASSOC);
        $page=array_slice($rows,0,30);$items=[];
        foreach ($page as $row) {
            if ($story=vp3_desk_video_story_v1($pdo,$s,$row['id'])) $items[]=['id'=>$story['id'],'title'=>$story['title']];
        }
        return ['stories'=>$items,'next'=>count($rows)>30?end($page)['id']:''];
    }
    $rows=vp3_desk_q_v1($pdo,"SELECT p.id,p.title FROM vp3_productions_v1 p JOIN users u ON u.id=p.owner_user_id AND u.is_active=1
        WHERE p.state='active' AND p.id>? AND (p.owner_user_id=? OR EXISTS(
            SELECT 1 FROM vp3_production_members_v1 m WHERE m.production_id=p.id AND m.user_id=?
            AND m.role IN ('producer','editor','contributor'))) ORDER BY p.id LIMIT 31",[$after,$actor,$actor])->fetchAll(PDO::FETCH_ASSOC);
    $page=array_slice($rows,0,30);$items=[];
    foreach ($page as $row) {
        try {
            $scope=vp3_desk_scope_v1($pdo,$actor,$row['id']);
            if ($scope['write'] && $scope['production']['state']==='active') $items[]=$row;
        } catch (RuntimeException $e) {
            if ($e instanceof PDOException || !in_array((int)$e->getCode(),[403,404],true)) throw $e;
        }
    }
    return ['productions'=>$items,'next'=>count($rows)>30?end($page)['id']:''];
}

/** Replays never change an existing video's sharing or review state. */
function vp3_desk_video_attachment_v1(PDO $pdo,array $s,array $delivery,bool $already): array
{
    $n=vp3_desk_row_v1($pdo,$s,'nodes',$delivery['node_id']);
    if ((int)$n['contributor_id']!==$s['actor']) throw new RuntimeException('Video contribution unavailable.',404);
    if ((int)$n['deleted']) throw new RuntimeException('Restore this video from Removed contributions before adding it again.',409);
    if (!vp3_desk_source_safe_v1($pdo,$s,$n)['available']) throw new RuntimeException('The delivered video is unavailable.',409);
    return ['id'=>$n['id'],'version'=>(int)$delivery['version_number'],'shared'=>(bool)$n['shared'],'already_added'=>$already];
}

function vp3_desk_video_group_args_v1(array $v): array
{
    return [$v['production_id'],(int)$v['source_owner_id'],(int)$v['project_id'],$v['story_id']];
}

function vp3_desk_video_attach_v1(PDO $pdo,array $s,array $in): array
{
    $actor=$s['actor'];$pid=$s['production']['id'];
    $origin=vp3_desk_video_origin_v1($pdo,$actor,$in);
    $job=$origin['job'];$asset=$origin['asset'];$shared=vp3_desk_bool_v1($in['shared']??null);
    $storyId=$in['story_id']??null;$story=null;
    if ($storyId!==null) {
        $story=vp3_desk_video_story_v1($pdo,$s,vp3_desk_id_v1($storyId));
        if (!$story) throw new RuntimeException('Choose a story you can access in this production.',404);
    }
    $existing=vp3_desk_q_v1($pdo,'SELECT * FROM vp3_desk_video_deliveries_v1 WHERE production_id=?
        AND source_owner_id=? AND story_id=? AND asset_id=?',[$pid,$actor,$storyId??'',(int)$asset['id']])->fetch(PDO::FETCH_ASSOC);
    if ($existing) return vp3_desk_video_attachment_v1($pdo,$s,$existing,true);
    $parent=$story['node_id']??null;
    if ($story && $parent===null) {
        $parent=substr(hash('sha256','production-video-story:'.$pid.':'.$storyId),0,32);
        if (vp3_desk_q_v1($pdo,'SELECT 1 FROM vp3_desk_nodes_v1 WHERE id=?',[$parent])->fetchColumn()) {
            throw new RuntimeException('Restore the story card before assigning this video.',409);
        }
        vp3_desk_insert_node_v1($pdo,$s,['id'=>$parent,'kind'=>'story','source_id'=>$storyId,'source_owner_id'=>$actor,
            'source_grant'=>'','title'=>'','note'=>'','payload'=>[],'shared'=>false,'folder_id'=>null]);
    }
    $id=bin2hex(random_bytes(16));
    $version=1+(int)vp3_desk_q_v1($pdo,'SELECT MAX(version_number) FROM vp3_desk_video_deliveries_v1
        WHERE production_id=? AND source_owner_id=? AND project_id=? AND story_id=?',
        [$pid,$actor,(int)$job['project_id'],$storyId??''])->fetchColumn();
    vp3_desk_insert_node_v1($pdo,$s,['id'=>$id,'kind'=>'media','source_id'=>(string)$asset['id'],'source_owner_id'=>$actor,
        'source_grant'=>'','title'=>'','note'=>'','payload'=>[],'shared'=>$shared,'folder_id'=>$parent]);
    vp3_desk_q_v1($pdo,"INSERT INTO vp3_desk_video_deliveries_v1
        (node_id,production_id,source_owner_id,project_id,story_id,export_id,asset_id,project_revision,version_number,review_state,created_epoch)
        VALUES (?,?,?,?,?,?,?,?,?,'pending',?)",
        [$id,$pid,$actor,(int)$job['project_id'],$storyId??'',$job['id'],(int)$asset['id'],$job['revision'],$version,time()]);
    if ($shared) {
        $delivery=vp3_desk_video_row_v1($pdo,$id);
        vp3_desk_video_revision_submitted_v1($pdo,$s,$delivery);
        vp3_desk_video_review_work_shared_v1($pdo,$s,$delivery);
    }
    return ['id'=>$id,'version'=>$version,'shared'=>$shared,'already_added'=>false];
}

function vp3_desk_video_review_token_v1(PDO $pdo,array $v,array $node): string
{
    $approved=vp3_desk_q_v1($pdo,"SELECT d.node_id,n.revision FROM vp3_desk_video_deliveries_v1 d
        JOIN vp3_desk_nodes_v1 n ON n.id=d.node_id WHERE d.production_id=? AND d.source_owner_id=?
        AND d.project_id=? AND d.story_id=? AND d.review_state='approved' ORDER BY d.node_id",vp3_desk_video_group_args_v1($v))->fetchAll(PDO::FETCH_ASSOC);
    return hash('sha256',json_encode([$v['node_id'],(int)$node['revision'],$v['review_state'],$approved],JSON_THROW_ON_ERROR));
}

function vp3_desk_video_view_v1(PDO $pdo,array $s,array $n,array $v): array
{
    $state=(bool)$n['shared']?$v['review_state']:'draft';
    $revisionTask=null;
    if (vp3_desk_video_revisions_ready_v1($pdo)&&($s['actor']===(int)$s['production']['owner_user_id']||$s['actor']===(int)$v['source_owner_id'])) {
        $revisionTask=vp3_desk_q_v1($pdo,"SELECT r.task_id FROM vp3_desk_video_revision_tasks_v1 r
            JOIN vp3_desk_nodes_v1 t ON t.id=r.task_id WHERE t.production_id=? AND t.deleted=0
            AND (r.request_node_id=? OR r.submitted_node_id=? OR r.approved_node_id=?) ORDER BY t.updated_epoch DESC,t.id DESC LIMIT 1",
            [$v['production_id'],$v['node_id'],$v['node_id'],$v['node_id']])->fetchColumn()?:null;
    }
    return ['version'=>(int)$v['version_number'],'state'=>$state,'review_state'=>$v['review_state'],
        'cut_group'=>hash('sha256',json_encode(vp3_desk_video_group_args_v1($v),JSON_THROW_ON_ERROR)),
        'revision_task_id'=>$revisionTask,
        'review_work'=>vp3_desk_video_review_work_view_v1($pdo,$s,$v),
        'story'=>$v['story_id']!==''?vp3_desk_video_story_v1($pdo,$s,$v['story_id']):null,
        'can_review'=>$s['actor']===(int)$s['production']['owner_user_id'] && $s['production']['state']==='active' && (bool)$n['shared']
            && in_array($v['review_state'],['pending','changes_requested'],true),
        'can_share'=>(int)$n['contributor_id']===$s['actor'] && $s['write'] && $s['production']['state']==='active' && !(bool)$n['shared'],
        'editor_url'=>(int)$v['source_owner_id']===$s['actor'] && vp3_video_project_row_v1($pdo,$s['actor'],(int)$v['project_id'])
            ?url('/video-editor.php?project='.(int)$v['project_id']):''];
}

/** Version history uses the same current source and membership checks as normal desk media. */
function vp3_desk_video_detail_v1(PDO $pdo,array $s,array $n,array $v): array
{
    $versions=vp3_desk_q_v1($pdo,'SELECT d.* FROM vp3_desk_video_deliveries_v1 d JOIN vp3_desk_nodes_v1 n ON n.id=d.node_id
        WHERE d.production_id=? AND d.source_owner_id=? AND d.project_id=? AND d.story_id=? AND n.deleted=0
        ORDER BY d.version_number DESC LIMIT 500',vp3_desk_video_group_args_v1($v))->fetchAll(PDO::FETCH_ASSOC);
    $history=[];
    foreach ($versions as $version) {
        $node=vp3_desk_row_v1($pdo,$s,'nodes',$version['node_id']);
        if (!vp3_desk_node_visible_v1($pdo,$s,$node)) continue;
        $source=vp3_desk_source_safe_v1($pdo,$s,$node);
        $history[]=['id'=>$node['id'],'version'=>(int)$version['version_number'],
            'state'=>$source['available']?((bool)$node['shared']?$version['review_state']:'draft'):'unavailable',
            'title'=>$source['available']?($node['title']?:$source['title']):'Video unavailable','available'=>$source['available']];
    }
    $decisions=vp3_desk_q_v1($pdo,'SELECT r.decision,r.note,r.created_epoch FROM vp3_desk_video_reviews_v1 r
        JOIN vp3_desk_activity_v1 a ON a.id=r.event_id WHERE r.node_id=? ORDER BY a.event_number DESC LIMIT 50',
        [$n['id']])->fetchAll(PDO::FETCH_ASSOC);
    $view=vp3_desk_video_view_v1($pdo,$s,$n,$v);
    return $view+['versions'=>$history,'decisions'=>$decisions,
        'review_token'=>$view['can_review']?vp3_desk_video_review_token_v1($pdo,$v,$n):''];
}

function vp3_desk_video_review_v1(PDO $pdo,array $s,array $in): array
{
    vp3_desk_video_need_v1($pdo);
    if (!vp3_desk_video_revisions_ready_v1($pdo)) throw new RuntimeException('Run Database Upgrade for video revision assignments.',503);
    if ($s['actor']!==(int)$s['production']['owner_user_id']) throw new RuntimeException('Only the production owner can review a finished video.',403);
    $n=vp3_desk_row_v1($pdo,$s,'nodes',vp3_desk_id_v1($in['id']??null));
    $v=vp3_desk_video_row_v1($pdo,$n['id']);
    if (!$v || !vp3_desk_video_revision_source_v1($pdo,$s,$n['id'])) throw new RuntimeException('Shared finished video unavailable.',404);
    vp3_desk_revision_v1($n,$in['expected_revision']??null);
    $token=$in['review_token']??null;
    if (!is_string($token) || !hash_equals(vp3_desk_video_review_token_v1($pdo,$v,$n),$token)
        || !in_array($v['review_state'],['pending','changes_requested'],true)) {
        throw new RuntimeException('Video review changed. Reopen the version before reviewing it.',409);
    }
    $decision=$in['decision']??'';
    if (!in_array($decision,['approve','request_revisions'],true)) throw new RuntimeException('Choose a video review decision.',422);
    $note=vp3_production_text_v1($in['note']??'',1000,$decision==='request_revisions');
    $state=$decision==='approve'?'approved':'changes_requested';
    if ($state==='approved') {
        vp3_cut_require_current_v5($pdo,(int)$v['source_owner_id'],(int)$v['project_id'],$v['project_revision'],$v['export_id']);
        $previous=vp3_desk_q_v1($pdo,"SELECT node_id FROM vp3_desk_video_deliveries_v1 WHERE production_id=?
            AND source_owner_id=? AND project_id=? AND story_id=? AND review_state='approved'",
            vp3_desk_video_group_args_v1($v))->fetchAll(PDO::FETCH_COLUMN);
        foreach ($previous as $id) {
            vp3_desk_q_v1($pdo,"UPDATE vp3_desk_video_deliveries_v1 SET review_state='previously_approved' WHERE node_id=?",[$id]);
            vp3_desk_q_v1($pdo,'UPDATE vp3_desk_nodes_v1 SET revision=revision+1,updated_epoch=? WHERE id=?',[time(),$id]);
        }
    }
    $now=time();
    vp3_desk_q_v1($pdo,'UPDATE vp3_desk_video_deliveries_v1 SET review_state=?,reviewed_epoch=? WHERE node_id=?',[$state,$now,$n['id']]);
    vp3_desk_q_v1($pdo,'UPDATE vp3_desk_nodes_v1 SET revision=revision+1,updated_epoch=? WHERE id=?',[$now,$n['id']]);
    $event=vp3_desk_event_v1($pdo,$s,$state==='approved'?'video_approved':'video_revision_requested',$n['id']);
    vp3_desk_q_v1($pdo,'INSERT INTO vp3_desk_video_reviews_v1(event_id,node_id,reviewer_id,decision,note,created_epoch) VALUES(?,?,?,?,?,?)',
        [$event,$n['id'],$s['actor'],$state,$note,$now]);
    $task=$state==='changes_requested'?vp3_desk_video_revision_request_v1($pdo,$s,$n,$v,$event):vp3_desk_video_revision_approved_v1($pdo,$s,$v);
    $reviewTask=vp3_desk_video_review_work_decided_v1($pdo,$s,$v,$event);
    return ['id'=>$n['id'],'revision'=>(int)$n['revision']+1,'state'=>$state,'revision_task_id'=>$task,'review_task_id'=>$reviewTask];
}

function vp3_desk_video_submit_v1(PDO $pdo,array $s,array $in): array
{
    vp3_desk_video_need_v1($pdo);
    $n=vp3_desk_row_v1($pdo,$s,'nodes',vp3_desk_id_v1($in['id']??null));
    if ((int)$n['contributor_id']!==$s['actor'] || !vp3_desk_video_row_v1($pdo,$n['id'])
        || !vp3_desk_node_visible_v1($pdo,$s,$n)) throw new RuntimeException('Private video draft unavailable.',404);
    vp3_desk_revision_v1($n,$in['expected_revision']??null);
    if ((bool)$n['shared']) throw new RuntimeException('This video is already shared. Reopen it.',409);
    if (!vp3_desk_source_safe_v1($pdo,$s,$n)['available']) throw new RuntimeException('The exported video is unavailable.',409);
    vp3_desk_q_v1($pdo,'UPDATE vp3_desk_nodes_v1 SET shared=1,revision=revision+1,updated_epoch=? WHERE id=?',[time(),$n['id']]);
    vp3_desk_event_v1($pdo,$s,'video_shared',$n['id']);
    $delivery=vp3_desk_video_row_v1($pdo,$n['id']);
    vp3_desk_video_revision_submitted_v1($pdo,$s,$delivery);
    vp3_desk_video_review_work_shared_v1($pdo,$s,$delivery);
    return ['id'=>$n['id'],'revision'=>(int)$n['revision']+1];
}
