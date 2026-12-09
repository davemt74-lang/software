<?php
declare(strict_types=1);

require_once __DIR__.'/phone-agent-workspace-v1.php';
require_once __DIR__.'/agent-connection-email-chat-v1.php';
require_once __DIR__.'/phone-notification-audit-v1.php';

/** Called after the owner composer has displayed this exact saved version. */
function vp3_phone_draft_review_v1(PDO $pdo,array $user,array $principal,int $chat,string $id,string $revision,int $now):array
{
    $owner=(int)$user['id'];$agent=(int)$principal['agent_id'];
    if(!preg_match('/^[a-f0-9]{64}$/D',$revision))throw new DomainException('Refresh the saved draft.',422);
    return vp3_phone_transaction_v1($pdo,static function()use($pdo,$user,$principal,$chat,$id,$revision,$now,$owner,$agent):array{
        agent_connection_email_chat_authority_v1($pdo,$user,$principal,$chat);
        $draft=agent_connection_email_chat_draft_v1($pdo,$owner,$agent,$chat,$id,true);
        if(!hash_equals(agent_connection_email_chat_review_hash_v1($draft,false),$revision))throw new DomainException('This draft changed. Review the saved version.',409);
        if(!schema_metadata_table_exists($pdo,'vp3_phone_draft_reviews_v1'))return ['summary'=>'Run Database Upgrade to enable phone reminder updates.','phones'=>[]];
        $source=vp3_phone_agent_workspace_source_v1($pdo,$user,$agent,'gmail_draft',$id,$now);
        if(!$source || $source['state']!=='needs_review')throw new DomainException('This version is unavailable for review.',409);
        if(empty($source['desktop_reviewed_epoch'])){
            $params=[$owner,$id,$revision,$now];
            $sql='INSERT INTO vp3_phone_draft_reviews_v1(owner_user_id,draft_id,edit_revision,reviewed_epoch) VALUES(?,?,?,?)';
            $sql.=$pdo->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql'
                ?' ON DUPLICATE KEY UPDATE edit_revision=VALUES(edit_revision),reviewed_epoch=VALUES(reviewed_epoch)'
                :' ON CONFLICT(owner_user_id,draft_id) DO UPDATE SET edit_revision=excluded.edit_revision,reviewed_epoch=excluded.reviewed_epoch';
            vp3_phone_sql_v1($pdo,$sql,$params);
        }
        $phones=[];
        $devices=vp3_phone_sql_v1($pdo,"SELECT * FROM vp3_phone_devices_v1 WHERE owner_user_id=? AND device_status='approved' AND expires_at>? ORDER BY device_name,id",[$owner,$now])->fetchAll(PDO::FETCH_ASSOC);
        $status=vp3_phone_push_delivery_status_v1($pdo,$now);
        foreach($devices as $device){
            $enrollment=vp3_phone_agent_workspace_enrollment_v1($pdo,$owner,$device['id']);
            $event=null;
            if($enrollment && vp3_phone_push_delivery_ready_v1($pdo)){
                $event=vp3_phone_sql_v1($pdo,"SELECT o.* FROM vp3_phone_agent_items_v1 i JOIN vp3_phone_push_outbox_v1 o
                    ON o.owner_user_id=i.owner_user_id AND o.source_type='agent_item' AND o.source_id=i.item_ref AND o.source_revision=i.revision
                    WHERE i.owner_user_id=? AND i.agent_id=? AND i.source_kind='gmail_draft' AND i.source_id=? AND i.source_revision=?
                    AND o.device_id=? AND o.source_grant_id=? AND o.credential_hash=? ORDER BY o.created_epoch DESC,o.event_ref DESC LIMIT 1".vp3_phone_lock_v1($pdo),
                    [$owner,$agent,$id,$source['source_revision'],$device['id'],$enrollment['grant_id'],$device['token_hash']])->fetch(PDO::FETCH_ASSOC);
            }
            if($event){
                if (in_array($event['state'],['queued','retry'],true) && !(int)$event['send_started_epoch'])
                    $event=vp3_phone_push_delivery_terminal_v1($pdo,$event,'cancelled','draft_reviewed',$now);
                $reason=vp3_phone_notification_explanation_v1($event,$status,$now);
                if($event['last_code']==='draft_grouped' && schema_metadata_table_exists($pdo,'vp3_phone_draft_bundle_items_v1')){
                    $group=vp3_phone_sql_v1($pdo,"SELECT o.* FROM vp3_phone_draft_bundle_items_v1 b JOIN vp3_phone_push_outbox_v1 o
                        ON o.source_type='draft_bundle' AND o.source_id=b.bundle_ref AND o.owner_user_id=b.owner_user_id AND o.device_id=b.device_id
                        AND o.source_grant_id=b.grant_id WHERE b.member_event=? AND o.credential_hash=? LIMIT 1",
                        [$event['event_ref'],$device['token_hash']])->fetch(PDO::FETCH_ASSOC);
                    if($group)$reason.=' '.vp3_phone_notification_explanation_v1($group,$status,$now);
                }
            }else{
                $push=vp3_phone_push_view_v1($pdo,$device,$now);
                $reason=match(true){
                    !$enrollment||!$enrollment['enabled']=>'This phone has no active private Agent workspace.',
                    (int)$enrollment['selected_agent_id']!==$agent=>'This phone follows a different agent.',
                    (($push['alert_routes']['draft']??'now')==='brief')=>'Email drafts are routed to Daily Briefing on this phone.',
                    (($push['alert_routes']['draft']??'now')==='chat')=>'Email drafts are routed to Agent Chat only.',
                    !$enrollment['notifications_enabled']=>'Agent alerts are off for this phone.',
                    ($push['state']??'')!=='registered'=>'This phone has no current push subscription.',
                    $source['updated_epoch']<=(int)$enrollment['notifications_since_epoch']=>'This draft predates the current alert opt-in.',
                    !$status['enabled']=>'Server push delivery is off.',
                    default=>'No queued alert was recorded for this version before review.',
                };
            }
            $phones[]=['name'=>$device['device_name'],'reason'=>$reason];
        }
        return ['summary'=>$phones?'Reviewed in Agent Chat. Phone reminders for this version are cleared.':'Reviewed in Agent Chat. No approved phone is connected.','phones'=>$phones];
    });
}
