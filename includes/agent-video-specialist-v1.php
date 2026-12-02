<?php
declare(strict_types=1);

require_once __DIR__.'/media-studio-v86.php';
require_once __DIR__.'/schema-metadata.php';
require_once __DIR__.'/phone-project-routing-v1.php';

/** Deterministic Video Specialist intake. Called inside the authorized upload transaction. */
function vp3_video_specialist_receive_v1(PDO $pdo,int $owner,int $agent,int $cid,string $device,string $type,string $title,int $asset,array $routing=[]): array
{
    require_once __DIR__.'/phone-tracking-chat-v1.php';
    if (!in_array($type,['photo','video'],true) || !vp3_phone_camera_scope_v1($pdo,$owner,$agent,$cid))
        throw new RuntimeException('Video submission scope changed.',403);
    $q=$pdo->prepare("SELECT id FROM user_media_assets WHERE id=? AND user_id=? AND media_type=? AND source='phone_companion'");
    $q->execute([$asset,$owner,$type]);
    if (!$q->fetchColumn()) throw new RuntimeException('Submitted media unavailable.',404);
    $answer='Video Specialist · High priority'."\n".vp3_phone_chat_label_v1(['name'=>$device]).' submitted a '.$type.': '.$title.'.'
        ."\nSaved to your private media library. Review it in Chat or open the editor.";
    $answer.=match($routing['state']??'library'){
        'timeline_added'=>"\nAdded to the saved timeline for “".$routing['project_title'].'”.',
        'project_media'=>"\nFiled with “".$routing['project_title'].'”; timeline auto-add is off.',
        'needs_review'=>"\nProject placement needs review; the media is safely saved in your library and Chat.",
        default=>'',
    };
    return vp3_phone_chat_store_v1($pdo,$owner,$agent,$cid,'',$answer,'phone_media',null,null,(string)$asset);
}

/** Receipt-backed sources only; reads do not create jobs, inspect media, or call a model. */
function vp3_video_specialist_submissions_v1(PDO $pdo,int $owner,int $agent,int $cid,int $limit=5,int $message=0): array
{
    if ($owner<1 || $agent<0 || $cid<1) return [];
    foreach (['vp3_phone_media_submissions_v1','vp3_phone_chat_turns_v1','user_media_assets','chat_messages','chat_conversations'] as $table)
        if (!schema_metadata_table_exists($pdo,$table)) return [];
    $q=$pdo->prepare("SELECT a.*,s.id AS submission_id,s.receipt_id,s.announced,t.answer,a.created_at AS received_at
        FROM vp3_phone_media_submissions_v1 s
        JOIN vp3_phone_chat_turns_v1 t ON t.assistant_message_id=s.receipt_id AND t.owner_user_id=s.owner_user_id
            AND t.agent_id=s.agent_id AND t.conversation_id=s.conversation_id AND t.map_link='phone_media'
        JOIN chat_messages m ON m.id=s.receipt_id AND m.conversation_id=s.conversation_id AND m.role='assistant'
        JOIN chat_conversations c ON c.id=s.conversation_id AND c.user_id=s.owner_user_id AND COALESCE(c.user_agent_id,0)=s.agent_id
        JOIN user_media_assets a ON a.id=s.asset_id AND a.user_id=s.owner_user_id AND a.source='phone_companion'
            AND a.media_type IN ('photo','video')
        WHERE s.owner_user_id=? AND s.agent_id=? AND s.conversation_id=? AND CAST(a.id AS CHAR)=t.map_device_id"
        .($message>0?' AND s.receipt_id=?':'')." ORDER BY s.receipt_id DESC LIMIT ".max(1,min(30,$limit)));
    $q->execute([$owner,$agent,$cid,...($message>0?[$message]:[])]);$out=[];
    foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $asset=media_studio_asset_payload($row);
        if (!$asset['available']) continue;
        $message=(int)$row['receipt_id'];
        $signal=['version'=>1,'source'=>'companion_editor','signal_key'=>'phone-editor:'.$row['submission_id'],
            'owner_user_id'=>$owner,'agent_id'=>$agent,'conversation_id'=>$cid,'message_id'=>$message,
            'asset_id'=>(int)$row['id'],'media_type'=>$row['media_type'],'title'=>$row['title'],
            'specialist'=>'video','coordinator'=>'top_of_mind','priority'=>'high',
            'received_at'=>$row['received_at'],'saved_in_chat'=>true,
            'chat_url'=>url('/chat.php?'.http_build_query(['agent'=>$agent?:'system','conversation_id'=>$cid,'message_id'=>$message])),
            'editor_url'=>$asset['editor_url']];
        $routing=vp3_phone_project_delivery_v1($pdo,$owner,$row['submission_id']);
        $signal['routing']=$routing;
        if($routing['project_id']>0&&in_array($routing['state'],['timeline_added','project_media'],true))
            $signal['editor_url']=url('/video-editor.php?'.http_build_query(['project'=>$routing['project_id'],'asset'=>(int)$row['id']]));
        $out[]=['signal'=>$signal,'speech'=>$row['answer'],'announced'=>(bool)$row['announced'],'submission_id'=>$row['submission_id']];
    }
    return $out;
}

function vp3_video_specialist_receipt_v1(PDO $pdo,int $owner,int $agent,int $cid,int $message): ?array
{
    // The stored message, source asset and receipt must still agree at delivery and history hydration.
    foreach (vp3_video_specialist_submissions_v1($pdo,$owner,$agent,$cid,1,$message) as $row)
        if ($row['signal']['message_id']===$message) return $row;
    return null;
}

/** Top of Mind routes the specialist's saved receipt to Chat exactly once. */
function vp3_top_of_mind_video_updates_v1(PDO $pdo,int $owner,int $agent,int $cid,array $pending): array
{
    $updates=[];
    foreach ($pending as $item) {
        $row=vp3_video_specialist_receipt_v1($pdo,$owner,$agent,$cid,(int)$item['assistant_message_id']);
        if ($row && $row['submission_id']===$item['submission_id']) {
            $signal=$row['signal'];
            $actions=vp3_phone_chat_actions_v1('phone_media',$agent,$cid,(string)$signal['asset_id']);
            $actions[1]['url']=$signal['editor_url'];
            $updates[]=['message_id'=>$signal['message_id'],'owner_user_id'=>$owner,'agent_id'=>$agent,'conversation_id'=>$cid,
                'speech'=>$row['speech'],'priority'=>'high','specialist'=>'video','coordinator'=>'top_of_mind',
                'signal_key'=>$signal['signal_key'],
                'actions'=>$actions];
        }
        // Missing/deleted sources keep their durable content-free receipt, without a stale preview or alert.
        vp3_phone_sql_v1($pdo,'UPDATE vp3_phone_media_submissions_v1 SET announced=1 WHERE id=? AND owner_user_id=? AND agent_id=? AND conversation_id=?',
            [$item['submission_id'],$owner,$agent,$cid]);
    }
    return $updates;
}

function vp3_top_of_mind_video_signals_v1(PDO $pdo,array $user,array $principal,int $agent,int $cid): array
{
    if (!function_exists('vp3_participant_scope_v1') || vp3_participant_scope_v1()!==null
        || !function_exists('knowledge_retrieval_v162_owner_session') || !knowledge_retrieval_v162_owner_session($user,$principal)
        || !has_permission('account.access',$user) || !has_permission('chat.access',$user)
        || (int)($principal['agent_id']??-1)!==$agent) return [];
    return array_column(vp3_video_specialist_submissions_v1($pdo,(int)$user['id'],$agent,$cid),'signal');
}
