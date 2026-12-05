<?php
declare(strict_types=1);

require_once __DIR__.'/video-export-v1.php';
require_once __DIR__.'/private-owner-chat-v1.php';
require_once __DIR__.'/phone-tracking-chat-v1.php';

function vp3_video_export_chat_ready_v1(PDO $pdo): bool
{
    return schema_metadata_table_exists($pdo,'vp3_video_export_chat_v1')
        && schema_metadata_table_exists($pdo,'vp3_video_exports_v1')
        && schema_metadata_table_exists($pdo,'vp3_phone_chat_turns_v1');
}

/** Keep the scope of the first request for this saved revision. */
function vp3_video_export_chat_attach_v1(PDO $pdo, array $user, string $export, array $origin): void
{
    if (!vp3_video_export_chat_ready_v1($pdo)) return;
    $existing = $pdo->prepare('SELECT 1 FROM vp3_video_export_chat_v1 WHERE export_id=?');
    $existing->execute([$export]);
    if ($existing->fetchColumn()) return;

    $agent = $origin['agent_id'] ?? 0;
    $conversation = $origin['conversation_id'] ?? 0;
    if (!$conversation) {
        $sql = 'SELECT id FROM chat_conversations WHERE user_id=? AND user_agent_id IS NULL';
        if (schema_metadata_column_exists($pdo,'chat_conversations','team_workspace_id')) $sql .= ' AND COALESCE(team_workspace_id,0)=0';
        if (schema_metadata_column_exists($pdo,'chat_conversations','is_shared')) $sql .= ' AND COALESCE(is_shared,0)=0';
        $latest = $pdo->prepare($sql.' ORDER BY updated_at DESC,id DESC LIMIT 1');
        $latest->execute([(int)$user['id']]);
        $conversation = (int)$latest->fetchColumn();
        if (!$conversation) {
            $chat = vp3_agent_chat_create_conversation_v380($pdo,$user,null,'Video exports');
            $conversation = (int)$chat['id'];
        }
    }
    vp3_private_owner_chat_scope_v1($pdo,$user,$agent,$conversation,true);
    $pdo->prepare('INSERT INTO vp3_video_export_chat_v1(export_id,agent_id,conversation_id) VALUES (?,?,?)')
        ->execute([$export,$agent,$conversation]);
}

function vp3_video_export_chat_job_v1(PDO $pdo, string $id, int $owner, bool $lock=false): ?array
{
    $query = $pdo->prepare('SELECT j.*,c.agent_id,c.conversation_id,c.message_id,c.delivered,c.announced
        FROM vp3_video_exports_v1 j JOIN vp3_video_export_chat_v1 c ON c.export_id=j.id
        WHERE j.id=? AND j.owner_user_id=?'.vp3_private_owner_chat_lock_v1($pdo,$lock));
    $query->execute([$id,$owner]);
    return $query->fetch(PDO::FETCH_ASSOC) ?: null;
}

/** The export state is the durable source. A worker restart can still deliver a completed job. */
function vp3_video_export_chat_flush_v1(PDO $pdo): void
{
    if (!vp3_video_export_chat_ready_v1($pdo)) return;
    $pending = $pdo->query("SELECT j.id,j.owner_user_id,c.agent_id,c.conversation_id
        FROM vp3_video_export_chat_v1 c JOIN vp3_video_exports_v1 j ON j.id=c.export_id
        WHERE c.delivered=0 AND j.state IN ('ready','failed')
        ORDER BY j.updated_epoch,j.id LIMIT 8")->fetchAll(PDO::FETCH_ASSOC);
    foreach ($pending as $item) {
        try {
            vp3_phone_transaction_v1($pdo,static function() use ($pdo,$item): array {
                $owner = (int)$item['owner_user_id'];
                $agent = (int)$item['agent_id'];
                $conversation = (int)$item['conversation_id'];
                try {
                    $scope = vp3_private_owner_chat_scope_v1($pdo,['id'=>$owner],$agent,$conversation,true);
                } catch (Vp3PrivateOwnerChatExceptionV1) {
                    $scope = null;
                }
                $job = vp3_video_export_chat_job_v1($pdo,$item['id'],$owner,true);
                if (!$job || $job['delivered'] || !in_array($job['state'],['ready','failed'],true)) return [];
                $message = null;
                if ($scope) {
                    $plan = json_decode($job['plan_json'],true);
                    $title = mb_substr(trim(preg_replace('/\s+/u',' ',(string)($plan['title']??''))??''),0,190);
                    $ready = $job['state']==='ready';
                    $answer = 'Video Specialist'."\n".($ready?'Export ready':'Export failed').' · '.($title?:'Video project');
                    if (!$ready && $job['error_message']!=='') $answer .= "\n".$job['error_message'];
                    $fingerprint = $ready ? hash('sha256','ready:'.$job['asset_id']) : null;
                    $receipt = vp3_phone_chat_store_v1($pdo,$owner,$agent,$conversation,'',$answer,'video_export',null,$fingerprint,$job['id']);
                    $message = $receipt['assistant_message_id'];
                }
                $pdo->prepare('UPDATE vp3_video_export_chat_v1 SET delivered=1,message_id=?,announced=0 WHERE export_id=?')
                    ->execute([$message,$job['id']]);
                return [];
            });
        } catch (Throwable) {
            error_log('Video Specialist export delivery will retry after a storage error.');
        }
    }
}

/** A private message may outlive its export, project, or rendered file. */
function vp3_video_export_chat_result_v1(PDO $pdo, array $user, array $receipt): ?array
{
    if (!vp3_video_export_chat_ready_v1($pdo)) return null;
    $agent = (int)$receipt['agent_id'];
    $conversation = (int)$receipt['conversation_id'];
    $message = (int)$receipt['assistant_message_id'];
    try {
        $scope = vp3_private_owner_chat_scope_v1($pdo,$user,$agent,$conversation);
    } catch (Vp3PrivateOwnerChatExceptionV1) {
        return null;
    }
    $owner = $scope['owner_user_id'];
    if ($owner !== (int)$receipt['owner_user_id']) return null;
    $job = vp3_video_export_chat_job_v1($pdo,(string)$receipt['map_device_id'],$owner);
    if (!$job || (int)$job['agent_id']!==$agent || (int)$job['conversation_id']!==$conversation) return null;

    $projectId = (int)$job['project_id'];
    $project = vp3_video_project_row_v1($pdo,$owner,$projectId);
    $title = json_decode($job['plan_json'],true)['title'] ?? 'Video project';
    $answer = $receipt['answer'];
    $actions = [];
    $state = $receipt['query_hash']===null ? 'failed' : 'ready';
    if ($state==='ready') {
        $asset = hash_equals($receipt['query_hash'],hash('sha256','ready:'.$job['asset_id']))
            ? vp3_video_export_asset_v1($job,$scope['user']) : null;
        if ($asset) {
            $actions[] = ['type'=>'video_export_preview','asset_id'=>$asset['id'],'url'=>$asset['url']];
            $actions[] = ['type'=>'video_export_download','asset_id'=>$asset['id'],'url'=>$asset['url']];
            require_once __DIR__.'/production-desk-schema-v1.php';
            if (vp3_desk_ready_v1($pdo) && vp3_desk_video_ready_v1($pdo)) {
                $actions[] = ['type'=>'video_export_production','export_id'=>$job['id'],'asset_id'=>$asset['id'],
                    'message_id'=>$message,'agent_id'=>$agent,'conversation_id'=>$conversation];
            }
        } else {
            $state = 'unavailable';
            $answer .= "\nThe exported MP4 is no longer available.";
        }
    } elseif ($job['delivered'] && (int)$job['message_id']===$message && $job['state']==='failed'
        && $project && hash_equals($job['revision'],vp3_video_project_revision_v1($project))) {
        $actions[] = ['type'=>'video_export_retry','export_id'=>$job['id'],'message_id'=>$message,
            'agent_id'=>$agent,'conversation_id'=>$conversation];
    }
    if ($project) {
        $actions[] = ['type'=>'open_url','label'=>'Open project','url'=>url('/video-editor.php?'.http_build_query([
            'project'=>$projectId,'agent'=>$agent?:'system','conversation_id'=>$conversation,
        ]))];
    }
    return ['owner_user_id'=>$owner,'agent_id'=>$agent,'conversation_id'=>$conversation,'message_id'=>$message,
        'specialist'=>'video','coordinator'=>'top_of_mind','signal_key'=>'video-export:'.$message,
        'title'=>$title,'state'=>$state,'speech'=>$answer,'actions'=>$actions,
        'chat_url'=>url('/chat.php?'.http_build_query(['agent'=>$agent?:'system','conversation_id'=>$conversation,'message_id'=>$message]))];
}

function vp3_video_export_chat_pending_v1(PDO $pdo, int $owner, int $agent, int $conversation): bool
{
    if (!vp3_video_export_chat_ready_v1($pdo)) return false;
    $query = $pdo->prepare('SELECT 1 FROM vp3_video_export_chat_v1 c
        JOIN vp3_video_exports_v1 j ON j.id=c.export_id JOIN vp3_phone_chat_turns_v1 t ON t.assistant_message_id=c.message_id
        WHERE j.owner_user_id=? AND c.agent_id=? AND c.conversation_id=? AND c.delivered=1 AND c.announced=0 LIMIT 1');
    $query->execute([$owner,$agent,$conversation]);
    return (bool)$query->fetchColumn();
}

/** The existing Video Specialist polling lane handles both export and
 * production-revision receipts; unrelated phone/location lanes stay independent. */
function vp3_video_delivery_chat_pending_v1(PDO $pdo,int $owner,int $agent,int $conversation): bool
{
    require_once __DIR__.'/production-desk-schema-v1.php';
    return vp3_video_export_chat_pending_v1($pdo,$owner,$agent,$conversation)
        || vp3_desk_video_revision_chat_pending_v1($pdo,$owner,$agent,$conversation)
        || vp3_desk_video_review_chat_pending_v1($pdo,$owner,$agent,$conversation);
}

/** Prepare pending revision receipts before entering the foreground Chat transaction. */
function vp3_video_delivery_chat_prepare_v1(PDO $pdo,int $owner,int $agent,int $conversation): void
{
    require_once __DIR__.'/production-desk-schema-v1.php';
    if (vp3_desk_video_revision_chat_pending_v1($pdo,$owner,$agent,$conversation)) {
        require_once __DIR__.'/production-video-revision-chat-v1.php';
        vp3_desk_video_revision_chat_flush_v1($pdo,$owner,$agent,$conversation);
    }
    if (vp3_desk_video_review_chat_pending_v1($pdo,$owner,$agent,$conversation)) {
        require_once __DIR__.'/production-video-review-chat-v1.php';
        vp3_desk_video_review_chat_flush_v1($pdo,$owner,$agent,$conversation);
    }
}

/** Claim each current receipt once using its original authority checks. */
function vp3_video_delivery_chat_updates_v1(PDO $pdo,array $user,int $agent,int $conversation): array
{
    $updates=vp3_video_export_chat_updates_v1($pdo,$user,$agent,$conversation,true);
    require_once __DIR__.'/production-desk-schema-v1.php';
    if (vp3_desk_video_revision_chat_pending_v1($pdo,(int)$user['id'],$agent,$conversation)) {
        require_once __DIR__.'/production-video-revision-chat-v1.php';
        $updates=array_merge($updates,vp3_desk_video_revision_chat_updates_v1($pdo,$user,$agent,$conversation,true));
    }
    if (vp3_desk_video_review_chat_pending_v1($pdo,(int)$user['id'],$agent,$conversation)) {
        require_once __DIR__.'/production-video-review-chat-v1.php';
        $updates=array_merge($updates,vp3_desk_video_review_chat_updates_v1($pdo,$user,$agent,$conversation,true));
    }
    return $updates;
}

/** Top of Mind claims each terminal receipt once in its exact private Chat. */
function vp3_video_export_chat_updates_v1(PDO $pdo, array $user, int $agent, int $conversation, bool $claim): array
{
    if (!vp3_video_export_chat_ready_v1($pdo)) return [];
    $query = $pdo->prepare('SELECT t.* FROM vp3_video_export_chat_v1 c
        JOIN vp3_video_exports_v1 j ON j.id=c.export_id
        JOIN vp3_phone_chat_turns_v1 t ON t.assistant_message_id=c.message_id AND t.owner_user_id=j.owner_user_id
            AND t.agent_id=c.agent_id AND t.conversation_id=c.conversation_id AND t.map_link=\'video_export\'
        JOIN chat_messages m ON m.id=t.assistant_message_id AND m.conversation_id=t.conversation_id AND m.role=\'assistant\'
        WHERE j.owner_user_id=? AND c.agent_id=? AND c.conversation_id=? AND c.delivered=1'
        .($claim?' AND c.announced=0':'').' ORDER BY t.assistant_message_id DESC LIMIT 5');
    $query->execute([(int)$user['id'],$agent,$conversation]);
    $updates = [];
    foreach ($query->fetchAll(PDO::FETCH_ASSOC) as $receipt) {
        $result = vp3_video_export_chat_result_v1($pdo,$user,$receipt);
        if ($claim) {
            $update = $pdo->prepare('UPDATE vp3_video_export_chat_v1 SET announced=1
                WHERE export_id=? AND message_id=? AND delivered=1 AND announced=0');
            $update->execute([$receipt['map_device_id'],$receipt['assistant_message_id']]);
            if ($update->rowCount()!==1 || ($result['state']??null)==='unavailable') continue;
        }
        if ($result) $updates[] = $result;
    }
    return $updates;
}

function vp3_video_export_chat_retry_v1(PDO $pdo, string $export, int $message, callable $authority): array
{
    if (!vp3_video_export_chat_ready_v1($pdo)) throw new RuntimeException('Run Database Upgrade for export delivery in Chat.',503);
    return vp3_phone_transaction_v1($pdo,static function() use ($pdo,$export,$message,$authority): array {
        $user = $authority(true);
        $owner = (int)$user['id'];
        $job = vp3_video_export_chat_job_v1($pdo,$export,$owner);
        if (!$job || (int)$job['message_id']!==$message) throw new RuntimeException('This export receipt is unavailable.',404);
        vp3_private_owner_chat_scope_v1($pdo,$user,(int)$job['agent_id'],(int)$job['conversation_id'],true);
        $receipt = $pdo->prepare("SELECT 1 FROM vp3_phone_chat_turns_v1 t JOIN chat_messages m ON m.id=t.assistant_message_id
            AND m.conversation_id=t.conversation_id AND m.role='assistant' WHERE t.assistant_message_id=? AND t.owner_user_id=?
            AND t.conversation_id=? AND t.agent_id=? AND t.map_link='video_export' AND t.map_device_id=? AND t.query_hash IS NULL");
        $receipt->execute([$message,$owner,$job['conversation_id'],$job['agent_id'],$export]);
        if (!$receipt->fetchColumn()) throw new RuntimeException('This export receipt is unavailable.',404);
        if (!$job['delivered'] && in_array($job['state'],['queued','rendering'],true)) {
            return ['export'=>vp3_video_export_public_v1($job,$user)];
        }
        if (!$job['delivered'] || $job['state']!=='failed') throw new RuntimeException('Open the latest export result in Chat.',409);
        $project = vp3_video_project_row_v1($pdo,$owner,(int)$job['project_id'],true);
        if (!$project || !hash_equals($job['revision'],vp3_video_project_revision_v1($project))) {
            throw new RuntimeException('The project changed. Open the editor to export its current version.',409);
        }
        // A retry must still have the exact same source files and saved timeline.
        $plan = json_encode(vp3_video_export_plan_v1($pdo,$user,vp3_video_project_snapshot_v1($project)),JSON_THROW_ON_ERROR|JSON_UNESCAPED_SLASHES);
        if (!hash_equals($job['plan_json'],$plan)) {
            throw new RuntimeException('The export sources changed. Open the editor to export again.',409);
        }
        return vp3_video_export_requeue_v1($pdo,$job,$plan);
    });
}
