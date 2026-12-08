<?php
declare(strict_types=1);

/** Keep the daily assessment's original incoming calls; re-read their outstanding state on each presentation. */
function vp3_operator_daily_brief_v1(PDO $pdo,array $user,int $agent,int $cid,int $through=0): ?array
{
    if (!table_exists('phone_browser_deliveries_v1')) return null;
    require_once __DIR__.'/phone-workspace-v1.php';
    require_once __DIR__.'/private-owner-chat-v1.php';
    require_once __DIR__.'/agent-specialist-runtime-v1.php';
    try {
        $private=vp3_private_owner_chat_scope_v1($pdo,$user,$agent,$cid,false,true);
        if (!vp3_specialist_runtime_access_v1($pdo,$private['user'],'operator',true)['allowed']) return null;
        $scope=vp3_phone_workspace_scope_v1($pdo,$private['user'],['agent_id'=>$agent,'conversation_id'=>$cid]);
        $lines=array_column(vp3_phone_workspace_numbers_v1($pdo,$scope),null,'id');
        if (!$lines) return null;
        $states=[];
        $queue=vp3_phone_returns_v1($pdo,$scope,$lines,[],$states,$through);
        $groups=$queue['groups'];
        $names=vp3_phone_caller_contacts_lookup_v1($pdo,$scope['owner_user_id'],array_column($groups,'peer_e164'));
        $items=[];
        foreach ($groups as $group) {
            $line=$lines[$group['number_id']];
            $items[]=['caller'=>$names[$group['peer_e164']]['name']??$group['peer_e164'],
                'line'=>$line['phone_e164'],'attempts'=>$group['attempts'],'message_id'=>$group['anchor'],
                'voicemail_message_id'=>vp3_operator_brief_voicemail_v1($pdo,$scope,$line,$group)];
        }
        return ['count'=>$queue['count'],'items'=>$items,'through'=>$through?:($groups[0]['latest_message_id']??0)];
    } catch (Vp3PrivateOwnerChatExceptionV1|VP3PhoneWorkspaceException $e) {
        return null;
    }
}

/** Prefer the newest surviving voicemail card for any attempt in this group. Never return a carrier URL. */
function vp3_operator_brief_voicemail_v1(PDO $pdo,array $scope,array $line,array $group): ?int
{
    if (!table_exists('phone_recording_jobs_v1')||!table_exists('phone_voicemail_deletions_v1')) return null;
    $sqlite=$pdo->getAttribute(PDO::ATTR_DRIVER_NAME)==='sqlite';
    $callKey=$sqlite?"'call:' || j.call_public_id":"CONCAT('call:',j.call_public_id)";
    $vmKey=$sqlite?"'phone-recording:' || j.public_id":"CONCAT('phone-recording:',j.public_id)";
    $q=$pdo->prepare("SELECT m.id,m.context_json,j.id AS job_id,j.call_public_id
        FROM phone_recording_jobs_v1 j
        JOIN phone_browser_deliveries_v1 c ON c.owner_user_id=j.owner_user_id AND c.event_key=$callKey
        JOIN phone_browser_deliveries_v1 v ON v.owner_user_id=c.owner_user_id AND v.event_key=$vmKey
            AND v.conversation_id=c.conversation_id AND v.chat_agent_id=c.chat_agent_id
        JOIN chat_messages m ON m.id=v.chat_message_id AND m.conversation_id=v.conversation_id AND m.role='assistant'
        WHERE j.owner_user_id=? AND j.agent_id=? AND j.phone_number_id=? AND j.peer_e164=?
            AND c.conversation_id=? AND c.chat_agent_id=? AND c.chat_message_id BETWEEN ? AND ?
            AND j.state NOT IN ('failed','deleted') AND j.error_code<>'recording_unavailable'
            AND NOT EXISTS(SELECT 1 FROM phone_voicemail_deletions_v1 t WHERE t.provider_recording_sid=j.provider_recording_sid)
        ORDER BY m.id DESC");
    $q->execute([$scope['owner_user_id'],$line['agent_id'],$line['id'],$group['peer_e164'],$scope['conversation_id'],
        $scope['agent_id'],$group['anchor'],$group['latest_message_id']]);
    while ($row=$q->fetch(PDO::FETCH_ASSOC)) {
        $phone=json_decode((string)$row['context_json'],true)['phone_v1']??[];
        if (($phone['kind']??null)==='voicemail' && ($phone['voicemail_offer']??false)===true
            && ($phone['voicemail_id']??null)==='job-'.$row['job_id'] && ($phone['call_id']??null)===$row['call_public_id']) return (int)$row['id'];
    }
    return null;
}
