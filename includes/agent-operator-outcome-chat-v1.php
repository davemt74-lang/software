<?php
declare(strict_types=1);
require_once __DIR__.'/phone-workspace-v1.php';
require_once __DIR__.'/section12-data.php';
require_once __DIR__.'/user-calendar-v1300.php';

/** Close prepared calls that waited past their dialing window. */
function vp3_operator_expire_prepared_v1(PDO $pdo,int $now,int $limit=40):int
{
    require_once __DIR__.'/agent-github-escalations-schema-v1.php';
    $typed=0;$limit=max(1,min(100,$limit));
    if(vp3_github_escalations_ready_v1($pdo)){
        require_once __DIR__.'/agent-operator-owner-github-v1.php';
        $typed=vp3_operator_owner_github_expire_v1($pdo,$now,$limit);
        if($typed>=$limit)return $typed;
        $limit-=$typed;
    }
    $where="state='prepared' AND end_epoch<=?";
    $scan=$pdo->prepare("SELECT owner_user_id,event_id,start_epoch,contact_id FROM phone_operator_occurrences_v1
        WHERE ".$where." AND EXISTS (SELECT 1 FROM users u WHERE u.id=phone_operator_occurrences_v1.owner_user_id AND u.is_active=1)
        ORDER BY end_epoch,owner_user_id,event_id,start_epoch LIMIT ".max(1,min(100,$limit)));
    $scan->execute([$now]);
    $candidates=$scan->fetchAll(PDO::FETCH_ASSOC);
    $blocked=implode(',',array_map([$pdo,'quote'],array_keys(vp3_operator_dispatch_block_labels_v1())));
    $update=$pdo->prepare("UPDATE phone_operator_occurrences_v1 SET state='missed',reason=CASE WHEN reason IN ({$blocked}) THEN reason ELSE 'dispatch_window_expired' END,observed_epoch=?
        WHERE owner_user_id=? AND event_id=? AND start_epoch=? AND ".$where);
    $missed=$typed;
    foreach($candidates as $row){
        $owner=(int)$row['owner_user_id'];
        $missed+=section12_owner_transaction($pdo,$owner,static function()use($pdo,$update,$owner,$row,$now){
            $update->execute([$now,$owner,$row['event_id'],$row['start_epoch'],$now]);
            $changed=$update->rowCount();
            if($changed&&(int)$row['contact_id']===0){
                $event=user_calendar_event_v1300($pdo,$owner,(int)$row['event_id']);
                if($event&&$event['source']==='agent'&&str_starts_with((string)$event['source_reference'],'operator-owner-email:')){
                    require_once __DIR__.'/agent-operator-owner-email-v1.php';
                    vp3_operator_owner_email_sync_v1($pdo,$owner,(int)$row['event_id'],(int)$row['start_epoch'],$now);
                }
            }
            return $changed;
        });
    }
    return $missed;
}

/** Deliver saved end-of-call outcomes from cron even if the owner's browser is closed. */
function vp3_operator_outcome_chat_tick_v1(PDO $pdo,int $now,int $limit=40):array
{
    $counts=['delivered'=>0,'deferred'=>0,'errors'=>0];
    $missedReasons=implode(',',array_map([$pdo,'quote'],['dispatch_window_expired',...array_keys(vp3_operator_dispatch_block_labels_v1())]));
    // Owner escalation calls have their own notices. Only add newly covered
    // terminal states for contact calls bound to their original private Chat.
    $contactTerminal="(contact_id>0 AND chat_notice_after>0 AND (state='blocked' OR (state='missed' AND reason='window_ended')))";
    $terminal="({$contactTerminal} OR state='ended' OR (state='missed' AND reason IN ({$missedReasons})))";
    $query=$pdo->prepare("SELECT owner_user_id,event_id,start_epoch FROM phone_operator_occurrences_v1
        WHERE {$terminal} AND conversation_id>0 AND chat_notice_after BETWEEN 0 AND ?
        ORDER BY chat_notice_after,start_epoch,owner_user_id,event_id LIMIT ".max(1,min(100,$limit)));
    $query->execute([$now]);
    foreach($query->fetchAll(PDO::FETCH_ASSOC) as $item){
        $owner=(int)$item['owner_user_id'];
        $key=[$owner,(int)$item['event_id'],(int)$item['start_epoch']];
        $where="owner_user_id=? AND event_id=? AND start_epoch=? AND {$terminal} AND chat_notice_after BETWEEN 0 AND ?";
        try{
            $result=section12_owner_transaction($pdo,$owner,static function()use($pdo,$owner,$key,$where,$now){
                $q=$pdo->prepare('SELECT * FROM phone_operator_occurrences_v1 WHERE '.$where.vp3_phone_workspace_lock_v1($pdo));
                $q->execute([...$key,$now]);
                $row=$q->fetch(PDO::FETCH_ASSOC);
                if(!$row)return null;
                require_once __DIR__.'/agent-operator-dispatch-preview-v1.php';
                $ownerGitHub=vp3_operator_github_occurrence_id_v1($pdo,$row)!==null;
                if($ownerGitHub){
                    require_once __DIR__.'/agent-operator-owner-github-v1.php';
                    $scope=vp3_operator_owner_github_private_scope_v1($pdo,['id'=>$owner],(int)$row['chat_agent_id'],(int)$row['conversation_id'],true);
                }else $scope=vp3_phone_workspace_scope_v1($pdo,['id'=>$owner],['conversation_id'=>$row['conversation_id'],'agent_id'=>$row['chat_agent_id']]);
                $labels=['window_ended'=>'The worker first saw this call after its dialing window ended.',
                    'contact_or_line_changed'=>'The contact or assigned line changed.',
                    'dispatch_window_expired'=>'The call window ended before dialing.',
                    'answer_consented'=>'The recipient agreed to a recorded and transcribed conversation.',
                    'owner_review_required'=>'Owner review required. No agreement was authorized. Review the call before following up.',
                    'conversation_completed'=>'The recipient ended the conversation by voice.',
                    'conversation_opted_out'=>'The recipient asked the agent to stop calling this number. Future calls to this number are blocked.',
                    'conversation_silent'=>'The call ended while the agent was waiting for a spoken response.',
                    'conversation_turn_limit'=>'The conversation reached its eight-turn limit.',
                    'conversation_reply_withheld'=>'The agent stopped before speaking because the call was no longer authorized to continue.',
                    'conversation_model_failed'=>'The agent could not generate a reply and ended the call.',
                    'conversation_ended'=>'The call ended during the conversation.',
                    'answer_declined'=>'The recipient declined the conversation.','answer_no_input'=>'The recipient gave no keypad response.',
                    'answer_permission_changed'=>'Permission or availability changed before the conversation could start.',
                    'carrier_busy'=>'The recipient’s line was busy.','carrier_failed'=>'The carrier could not connect the call.',
                    'carrier_no_answer'=>'The call went unanswered.','carrier_canceled'=>'The call was canceled.',
                    'ended_before_consent'=>'The call ended before the recipient confirmed.'];
                $label=$labels[$row['reason']]??'The call ended.';
                if($row['state']==='blocked')$label=vp3_operator_dispatch_block_labels_v1()[$row['reason']]??$labels[$row['reason']]??'The scheduled call was blocked.';
                if($row['state']==='missed'&&isset(vp3_operator_dispatch_block_labels_v1()[$row['reason']]))
                    $label='The call window ended before dialing. Last dialing check: '.vp3_operator_dispatch_block_labels_v1()[$row['reason']];
                $event=user_calendar_event_v1300($pdo,$owner,$key[1]);
                $ownerEmail=(int)$row['contact_id']===0&&$event&&$event['source']==='agent'
                    &&str_starts_with((string)$event['source_reference'],'operator-owner-email:');
                if($ownerGitHub)$ownerEmail=false;
                $name='';
                if($ownerGitHub){
                    require_once __DIR__.'/agent-operator-owner-github-v1.php';
                    vp3_operator_owner_github_private_scope_v1($pdo,['id'=>$owner],(int)$row['chat_agent_id'],(int)$row['conversation_id'],true);
                    vp3_operator_owner_github_sync_v1($pdo,$owner,$key[1],$key[2],$now);
                }elseif($ownerEmail){
                    require_once __DIR__.'/agent-operator-owner-email-v1.php';
                    vp3_operator_owner_email_sync_v1($pdo,$owner,$key[1],$key[2],$now);
                }else{
                    $contact=$pdo->prepare('SELECT name FROM crm_contacts WHERE owner_user_id=? AND id=?');
                    $contact->execute([$owner,$row['contact_id']]);
                    $name=trim(preg_replace("/[^\p{L}\p{M}\p{N} .’'-]+/u",' ',(string)$contact->fetchColumn())??'');
                }
                $proactive=$event&&$event['source']==='agent'&&str_starts_with((string)$event['source_reference'],'operator-outreach:');
                $title=$ownerGitHub?'GitHub update phone call':($ownerEmail?'Gmail review phone call':($proactive?'Operator-initiated phone call':'Scheduled phone call'));
                if($name!=='')$title.=' with '.mb_substr($name,0,120);
                $text=$title.' · '.gmdate('Y-m-d H:i \U\T\C',$key[2])."\n".$label;
                if(!$ownerGitHub&&!$ownerEmail&&(int)$row['contact_id']>0){
                    if(in_array($row['reason'],['carrier_busy','carrier_no_answer','carrier_failed'],true))
                        $text.="\nNo automatic retry. Review the original schedule in Phone to choose a replacement time.";
                    elseif($row['reason']==='owner_review_required')
                        $text.="\nOpen Recent calls to record the decision and schedule any follow-up.";
                    elseif(in_array($row['reason'],['conversation_completed','conversation_ended','conversation_turn_limit'],true))
                        $text.="\nReview the call against your objectives. Mark what was resolved and what still needs follow-up in Recent calls.";
                }
                $receipt='scheduled:'.$key[1].':'.$key[2];
                vp3_phone_workspace_delivery_v1($pdo,['owner_user_id'=>$owner,'conversation_id'=>$scope['conversation_id'],
                    'chat_agent_id'=>$scope['agent_id'],'public_id'=>$receipt,'contact_id'=>(int)$row['contact_id']],'scheduled_outcome',$receipt,$text,['status'=>$row['reason']]);
                $pdo->prepare('UPDATE phone_operator_occurrences_v1 SET chat_notice_after=-1 WHERE '.$where)->execute([...$key,$now]);
                return 'delivered';
            });
            if($result!==null)$counts[$result]++;
        }catch(Throwable $error){
            // A missing destination never redirects delivery. Let other calls progress while this receipt waits.
            $counts[$error instanceof VP3PhoneWorkspaceException&&$error->httpStatus===403?'deferred':'errors']++;
            $pdo->prepare('UPDATE phone_operator_occurrences_v1 SET chat_notice_after=? WHERE '.$where)->execute([$now+300,...$key,$now]);
        }
    }
    return $counts;
}
