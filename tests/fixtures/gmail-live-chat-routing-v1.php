<?php
declare(strict_types=1);

// Drive one mixed live scan and a subsequent priority-only scan through the worker commit.
$prioritySettings['content_analysis']='1';
$prioritySettings['inbox_revision']=$reviewRow()['revision'];
agent_connection_gmail_inbox_save_v1($pdo,$owner,$prioritySettings,$http);
$commitArrivals=static function(array $messages) use ($pdo,$reviewRow,$owner): array {
    $claim=bin2hex(random_bytes(16));
    $pdo->prepare('UPDATE agent_connection_gmail_inbox_v1 SET claim_key=?,next_check_at=? WHERE owner_user_id=1')
        ->execute([$claim,gmdate('Y-m-d H:i:s',time()+90)]);
    $before=(int)$pdo->query('SELECT MAX(id) FROM chat_messages')->fetchColumn();
    agent_connection_gmail_inbox_finish_v1($pdo,$reviewRow(),$claim,['status'=>'checked','messages'=>$messages]);
    inbox_check($reviewRow()['claim_key']===null && $reviewRow()['last_status']==='checked','the worker commits a live arrival scan');
    agent_connection_gmail_inbox_update_deliver_v1($pdo,$owner,0,11);
    $q=$pdo->prepare("SELECT * FROM chat_messages WHERE conversation_id=11 AND id>? ORDER BY id");
    $q->execute([$before]);
    return agent_connection_gmail_inbox_chat_history_v1($pdo,$owner,0,11,$q->fetchAll());
};
$ordinary=$mailMeta('ordinary-needs-action','billing@other.test','Action required: Please pay the invoice');
$ordinary['important']=true;
$ordinary['labels'][]='IMPORTANT';
$watched=$mailMeta('watched-chat-test','vip@example.test','Dispatch date');
$watched['preview']='The dispatch date has moved to Friday.';
$messages=['ordinary-needs-action'=>$ordinary,'watched-chat-test'=>$watched];
$byType=[];
foreach ($commitArrivals($messages) as $post) {
    $view=json_decode($post['context_json'],true)['gmail_inbox_review_v1']??[];
    $byType[!empty($view['priority_item'])?'priority':'ordinary']=[$post,$view];
}
inbox_check(count($byType)===2 && ($byType['ordinary'][1]['routine_digest']??false)===true
    && array_column($byType['ordinary'][1]['review']['items'],'subject')===[$ordinary['subject']]
    && ($byType['priority'][1]['review']['items'][0]['summary']??null)===$watched['preview'],
    'an important untagged request posts silently and the watched email gets its own exact summary');
inbox_check($commitArrivals($messages)===[],'replaying the live scan creates no additional Chat post');
$priorityOnly=$mailMeta('priority-only-marker','vip@example.test','Second dispatch');
$posts=$commitArrivals(['priority-only-marker'=>$priorityOnly]);
$inbox=agent_connection_gmail_inbox_bound_scope_v1($pdo,$owner);
$latest=agent_connection_gmail_inbox_update_latest_v1($pdo,$inbox);
inbox_check(count($posts)===1 && $latest['message_id']===(int)$posts[0]['id']
    && $latest['report_ref']===json_decode($posts[0]['context_json'],true)['gmail_inbox_review_v1']['report_ref'],
    'a priority-only scan publishes the exact Chat marker consumed by the browser');
require_once dirname(__DIR__,2).'/includes/agent-initiative-followthrough-v1.php';
require_once dirname(__DIR__,2).'/includes/agent-initiative-voice-v1.php';
$voiceContext=['scope'=>['user'=>$owner,'agent_id'=>0,'conversation_id'=>11],'policy'=>[]];
$claimNotice=static fn(int $id):array=>vp3_initiative_voice_notice_record_v1($pdo,$voiceContext,$id,$id,true);
$voice=$claimNotice((int)$posts[0]['id']);
inbox_check($voice['text']==='A high-priority Gmail message needs your attention.' && $voice['reply']===null,
    'the verified priority notice can speak without reading private email content aloud');
try {
    $claimNotice((int)$byType['ordinary'][0]['id']);
    throw new LogicException('Routine digest accepted a voice claim');
} catch (Vp3InitiativeVoiceRefusalV1 $error) {
    inbox_check($error->reason==='post_unverified','routine Gmail never qualifies for a voice claim');
}
