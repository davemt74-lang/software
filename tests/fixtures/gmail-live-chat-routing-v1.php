<?php
declare(strict_types=1);

// Drive one mixed live scan and a subsequent priority-only scan through the worker commit.
$prioritySettings['content_analysis']='1';
$prioritySettings['inbox_revision']=$reviewRow()['revision'];
agent_connection_gmail_inbox_save_v1($pdo,$owner,$prioritySettings,$http);
$commitArrivals=static function(array $messages,int $chat=11) use ($pdo,$reviewRow,$owner): array {
    $claim=bin2hex(random_bytes(16));
    $pdo->prepare('UPDATE agent_connection_gmail_inbox_v1 SET claim_key=?,next_check_at=? WHERE owner_user_id=1')
        ->execute([$claim,gmdate('Y-m-d H:i:s',time()+90)]);
    $before=(int)$pdo->query('SELECT MAX(id) FROM chat_messages')->fetchColumn();
    agent_connection_gmail_inbox_finish_v1($pdo,$reviewRow(),$claim,['status'=>'checked','messages'=>$messages]);
    inbox_check($reviewRow()['claim_key']===null && $reviewRow()['last_status']==='checked','the worker commits a live arrival scan');
    $q=$pdo->prepare("SELECT * FROM chat_messages WHERE conversation_id=? AND id>? ORDER BY id");
    $q->execute([$chat,$before]);
    return agent_connection_gmail_inbox_chat_history_v1($pdo,$owner,0,$chat,$q->fetchAll());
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


$pdo->exec("ALTER TABLE chat_conversations ADD COLUMN is_shared TINYINT DEFAULT 0");
$pdo->exec("UPDATE chat_conversations SET updated_at='2090-01-01' WHERE id IN (12,13,21)");
$pdo->exec("UPDATE chat_conversations SET is_shared=1 WHERE id=13");
$pdo->exec("CREATE TABLE IF NOT EXISTS agent_activity_state (user_id INT PRIMARY KEY,surface VARCHAR(20),details_json TEXT)");
$pdo->prepare("INSERT INTO agent_activity_state (user_id,surface,details_json) VALUES (1,'chat',?)")
    ->execute([json_encode(['chat_focused'=>true,'conversation_id'=>12])]);
$pdo->exec("UPDATE chat_conversations SET updated_at='2092-01-01' WHERE id=11");
$next = $mailMeta('new-main-chat','news@other.test','New in the main Chat');
$more = $mailMeta('second-in-scan','other@other.test','Second in the same scan');
$group = $commitArrivals(['new-main-chat'=>$next,'second-in-scan'=>$more],12);
$list = json_decode($group[0]['context_json'] ?? '{}',true)['gmail_inbox_review_v1'] ?? [];
inbox_check(count($group)===1 && array_column($list['review']['items'] ?? [],'subject')===[$next['subject'],$more['subject']]
    && agent_connection_gmail_inbox_item_v1($pdo,$owner,$list['review']['items'][1]['item_ref'])['message_id']===$more['message_id'],
    'the worker posts both new messages in one list in the main private Chat despite an older Gmail destination and newer shared and foreign Chats');

require_once dirname(__DIR__,2).'/includes/agent-connection-gmail-link-source-v1.php';
$priorityRef = $byType['priority'][1]['review']['items'][0]['item_ref'];
$prioritySource = vp3_gmail_chat_link_source_v1($pdo,$owner,0,11,(int)$byType['priority'][0]['id'],$priorityRef);
$ordinaryRef = $list['review']['items'][1]['item_ref'];
$listSource = vp3_gmail_chat_link_source_v1($pdo,$owner,0,12,(int)$group[0]['id'],$ordinaryRef);
inbox_check($prioritySource['item_ref']===$priorityRef && $listSource['item_ref']===$ordinaryRef,
    'the exact priority post and second list entry resolve the original email for the inline reader');

$pdo->exec("CREATE TABLE user_agents (id INT PRIMARY KEY, owner_user_id INT, agent_key VARCHAR(32), display_name VARCHAR(32),
    agent_role VARCHAR(20), engine_key VARCHAR(32), instructions TEXT, is_default INT, is_profile_agent INT, is_active INT,
    voice_enabled INT, created_at DATETIME, updated_at DATETIME)");
$pdo->exec("INSERT INTO user_agents (id,owner_user_id,display_name,agent_role,is_default,is_profile_agent,is_active)
    VALUES (70,1,'Personal','personal',1,0,1),(71,1,'Public','profile',0,1,1)");
$pdo->exec("INSERT INTO chat_conversations(id,user_id,user_agent_id,updated_at) VALUES
    (56,1,70,'2020-01-01'),(57,1,71,'2099-01-01')");
$named = $mailMeta('default-private-agent','news@other.test','New mail for the personal agent');
$commitArrivals(['default-private-agent'=>$named],56);
$latestNamed = agent_connection_gmail_inbox_update_latest_v1($pdo,agent_connection_gmail_inbox_bound_scope_v1($pdo,$owner));
inbox_check($latestNamed['agent_id']===70 && $latestNamed['conversation_id']===56,
    'a named default agent receives mail in its own private conversation despite newer system and profile conversations');
