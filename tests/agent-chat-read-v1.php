<?php
declare(strict_types=1);
require_once dirname(__DIR__).'/includes/participant-updates-v1.php';

require __DIR__.'/fixtures/image-generation-v1.php';
require_once dirname(__DIR__).'/includes/agent-chat-read-v1.php';

function read_check(bool $ok,string $message): void
{
    if(!$ok)throw new RuntimeException($message);
    $GLOBALS['readChecks']=($GLOBALS['readChecks']??0)+1;
    echo 'PASS '.$message.PHP_EOL;
}
function read_reject(callable $operation,string $message,int $code=0): void
{
    try{$operation();}catch(RuntimeException|InvalidArgumentException|DomainException $e){
        read_check($code===0||$e->getCode()===$code,$message);
        return;
    }
    throw new RuntimeException('Expected rejection: '.$message);
}

$pdo->exec("INSERT INTO chat_conversations(id,user_id,user_agent_id) VALUES (42,1,NULL),(43,2,NULL);
    INSERT INTO chat_messages(id,conversation_id,role,message) VALUES
        (1,42,'assistant','Historical assistant post'),(2,42,'user','Historical user post'),
        (3,42,'assistant',''),(4,42,'system','Internal system note'),(5,11,'assistant','Historical named Agent post')");
$owner=['id'=>1,'is_active'=>1];
require_once dirname(__DIR__).'/includes/agent-chat-boundary-v380.php';
read_check((int)vp3_agent_chat_conversation_v380($pdo,42,1,null)['id']===42
    &&(int)vp3_agent_chat_conversation_v380($pdo,11,1,['id'=>7])['id']===11,
    'Full Chat links can open the exact owner conversation in the requested Agent');
foreach([[42,['id'=>7]],[11,null],[11,['id'=>8]],[43,null],[-1,null],[0,null]] as [$requested,$agent]){
    read_check(vp3_agent_chat_conversation_v380($pdo,$requested,1,$agent)===null,
        'Full Chat rejects a cross-Agent, foreign or invalid conversation link');
}
read_check(!vp3_chat_read_schema_ready_v1($pdo),'an installation without read state is explicitly unavailable');
read_reject(static fn()=>vp3_chat_read_state_v1(db(),['id'=>1],0,42,[1]),'missing schema cannot report a historical post as new',503);
$pdo->exec("CREATE TABLE vp3_paired_phone_turns_v1(user_message_id INTEGER PRIMARY KEY,conversation_id INTEGER, owner_user_id INT DEFAULT 1, agent_id INT DEFAULT 0,device_id INT DEFAULT 1,assistant_message_id INT NULL);
        CREATE TABLE vp3_paired_phone_owner_replies_v1(phone_message_id INT PRIMARY KEY);
        CREATE TABLE vp3_phone_devices_v1(id INT PRIMARY KEY,owner_user_id INT,device_status VARCHAR(12),expires_at BIGINT);
        INSERT INTO vp3_phone_devices_v1 VALUES(1,1,'approved',4102444800);
    INSERT INTO chat_messages(id,conversation_id,role,message) VALUES(14,42,'user','Historical incoming phone message');
    INSERT INTO vp3_paired_phone_turns_v1(user_message_id,conversation_id) VALUES(14,42); INSERT INTO vp3_paired_phone_owner_replies_v1 VALUES(14)");
vp3_chat_read_ensure_schema_v1($pdo);
read_check(vp3_chat_read_state_v1($pdo,$owner,0,42,[14])['unread_message_ids']===[],'existing incoming phone history starts read at its one-time rollout');
read_check(vp3_chat_read_schema_ready_v1($pdo),'schema initialization commits its rollout marker and receipt table');
read_check(vp3_chat_read_state_v1($pdo,$owner,0,42,[1])['unread_message_ids']===[]
    &&vp3_chat_read_state_v1($pdo,$owner,7,11,[5])['unread_message_ids']===[],
    'existing System and named Agent history starts read');
$pdo->exec("INSERT INTO chat_messages(id,conversation_id,role,message) VALUES
    (6,42,'assistant','New typed reply'),(7,42,'assistant','New worker report'),(8,42,'assistant','New Profile update'),
    (9,11,'assistant','New named Agent reply'),(10,43,'assistant','Foreign reply'),(11,42,'user','New user turn'),
    (12,42,'assistant','   ')");
$read=static fn(array $ids): array=>vp3_chat_read_state_v1(db(),['id'=>1,'is_active'=>1],0,42,$ids);
$ack=static fn(array $ids): array=>vp3_chat_read_acknowledge_v1(db(),['id'=>1,'is_active'=>1],0,42,$ids);
read_check($read([8,6,7])['unread_message_ids']===[8,6,7],'new persisted assistant posts are unread across typed, worker and Profile sources');
$ack([8]);
read_check($read([6,7,8])['unread_message_ids']===[6,7],'viewing a later post leaves lower offscreen posts unread');
$pdo->exec("UPDATE chat_messages SET message='The previously unfinished stream completed' WHERE id=3");
read_check($read([3])['unread_message_ids']===[3],'a stream placeholder present during rollout becomes new when completed');
$ack([3,6]);
$count=(int)$pdo->query('SELECT COUNT(*) FROM agent_chat_read_receipts_v1')->fetchColumn();
$pdo->exec("UPDATE agent_chat_read_receipts_v1 SET read_at='2001-01-01 00:00:00' WHERE message_id=6");
$ack([6,8]);$ack([8,6]);
read_check((int)$pdo->query('SELECT COUNT(*) FROM agent_chat_read_receipts_v1')->fetchColumn()===$count
    &&$pdo->query('SELECT read_at FROM agent_chat_read_receipts_v1 WHERE message_id=6')->fetchColumn()==='2001-01-01 00:00:00'
    &&$read([3,6,7,8])['unread_message_ids']===[7],
    'repeated and out-of-order tab acknowledgements preserve exact first-read receipts');

foreach([2,4,9,10,11,12,999] as $id){
    read_reject(static fn()=>$read([$id]),'state rejects a user, system, other-Agent, foreign, blank or missing post '.$id);
    read_reject(static fn()=>$ack([7,$id]),'acknowledgement rejects an invalid mixed batch atomically '.$id);
}
read_check($read([7])['unread_message_ids']===[7],'an invalid batch never marks its valid message read');
foreach([[7,7],[0],[-1],[true],[1.1],['7x'],[9007199254740992],array_fill(0,101,7)] as $ids){
    read_reject(static fn()=>$ack($ids),'malformed, duplicate or oversized acknowledgement batches are rejected');
}
read_reject(static fn()=>vp3_chat_read_state_v1($pdo,$owner,7,42,[7]),'a named Agent cannot read the System Agent Chat',404);
read_reject(static fn()=>vp3_chat_read_acknowledge_v1($pdo,$owner,0,11,[9]),'a System Agent cannot acknowledge a named Agent Chat',404);
read_reject(static fn()=>vp3_chat_read_state_v1($pdo,['id'=>2,'is_active'=>1],0,42,[7]),'another owner cannot read the first owner Chat',404);
$GLOBALS['VP3_PARTICIPANT_RESOURCE_SCOPE_V1']=['participant_id'=>3];
read_reject(static fn()=>$ack([7]),'a participant scope cannot acknowledge owner messages',403);
unset($GLOBALS['VP3_PARTICIPANT_RESOURCE_SCOPE_V1']);
$pdo->exec('UPDATE users SET is_active=0 WHERE id=1');
read_reject(static fn()=>$ack([7]),'a deactivated owner is rechecked before acknowledgement',403);
$pdo->exec('UPDATE users SET is_active=1 WHERE id=1');
$pdo->exec('UPDATE user_agents SET is_active=0 WHERE id=7');
read_reject(static fn()=>vp3_chat_read_state_v1($pdo,$owner,7,11,[9]),'an inactive named Agent loses access',404);
vp3_chat_read_ensure_schema_v1($pdo);
read_check($read([7])['unread_message_ids']===[7],'re-running an upgrade never backfills posts created after initial rollout');
$ack([7]);
read_check($read([3,6,7,8])['unread_message_ids']===[],'only the exact acknowledged persisted assistant posts become read');
$pdo->exec("UPDATE user_agents SET is_active=1 WHERE id=7;
    INSERT INTO chat_messages(id,conversation_id,role,message) VALUES(15,42,'user','New incoming phone chat'),(16,42,'user','Owner reply to phone');
    INSERT INTO vp3_paired_phone_turns_v1(user_message_id,conversation_id) VALUES(15,42)");
read_check($read([15])['unread_message_ids']===[15],'a canonical incoming phone turn is unread even though its Chat role is user');
read_reject(static fn()=>$read([16]),'an owner reply to a phone cannot acquire an unread receipt');
$counts=vp3_chat_read_sidebar_v1($pdo,$owner,[42,11,43]);$map=array_column($counts['conversations'],'phone_count','conversation_id');
read_check($counts['owner_user_id']===1&&$map===[11=>0,42=>1],'sidebar counts exact unread incoming posts per owned System/named Agent Chat without foreign-owner rows');
vp3_chat_read_ensure_schema_v1($pdo);
read_check($read([15])['unread_message_ids']===[15],'repeated upgrades never consume a new incoming phone message');
$ack([15]);$map=array_column(vp3_chat_read_sidebar_v1($pdo,$owner,[42,11])['conversations'],'phone_count','conversation_id');
read_check($map===[11=>0,42=>1],'viewing a phone post keeps its unanswered badge');
$pdo->exec('INSERT INTO vp3_paired_phone_owner_replies_v1 VALUES(15)');
$afterReply=vp3_chat_read_sidebar_v1($pdo,$owner,[42,11])['conversations'];
read_check(array_sum(array_column($afterReply,'phone_count'))===0 && array_sum(array_column($afterReply,'agent_count'))===1,'one reply clears only Phone, preserving unread Agent responses');
vp3_main_feed_install_v1($pdo);
$card=$pdo->prepare("INSERT INTO chat_messages(id,conversation_id,role,message,context_json) VALUES(?,42,'assistant','Saved post',?)");
$card->execute([17,json_encode(['phone_v1'=>['kind'=>'call','operator_signal'=>['kind'=>'incoming']]])]);
$card->execute([18,json_encode(['phone_v1'=>['kind'=>'voicemail','operator_signal'=>['kind'=>'voicemail']]])]);
$card->execute([19,json_encode(['source'=>'agent_connection_gmail_inbox_update'])]);
$card->execute([20,'{malformed']);
$card->execute([21,json_encode(['phone_v1'=>['kind'=>'call']])]);
$mainCounts=static fn()=>vp3_chat_read_sidebar_v1(db(),['id'=>1,'is_active'=>1],[42])['conversations'][0];
read_check($mainCounts()['call_count']===1 && $mainCounts()['agent_count']===4
    && (int)$pdo->query('SELECT COUNT(*) FROM agent_main_feeds_v1')->fetchColumn()===0,
    'one incoming call counts separately from voicemail, email, legacy and outbound updates without assigning a feed');
$ack([19]);
read_check($mainCounts()['call_count']===1 && $mainCounts()['agent_count']===3,'viewing an email affects only Updates');
$ack([17]);
read_check($mainCounts()['call_count']===0 && $mainCounts()['agent_count']===3,'the exact read receipt clears only the incoming call badge');
$GLOBALS['VP3_PARTICIPANT_RESOURCE_SCOPE_V1']=['participant_id'=>3];
read_reject(static fn()=>vp3_chat_read_sidebar_v1(db(),['id'=>1],[42]),'participant scope cannot read owner sidebar counts',403);
unset($GLOBALS['VP3_PARTICIPANT_RESOURCE_SCOPE_V1']);
$pdo->exec('UPDATE users SET is_active=0 WHERE id=1');
read_reject(static fn()=>vp3_chat_read_sidebar_v1(db(),['id'=>1],[42]),'inactive owner cannot read sidebar counts',403);
$pdo->exec('UPDATE users SET is_active=1 WHERE id=1;UPDATE user_agents SET is_active=0 WHERE id=7');
read_check(count(vp3_chat_read_sidebar_v1($pdo,$owner,[11])['conversations'])===0,'sidebar counts exclude inactive Agents');
read_reject(static fn()=>vp3_chat_read_sidebar_v1(db(),$owner,range(1,51)),'sidebar count requests are bounded to fifty conversations');
echo 'AGENT_CHAT_READ_V1=PASS ('.$GLOBALS['readChecks'].' cases)'.PHP_EOL;
