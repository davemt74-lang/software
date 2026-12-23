<?php
declare(strict_types=1);
require_once dirname(__DIR__,2).'/includes/user-agent-system-v236.php';
require_once dirname(__DIR__,2).'/includes/agent-phone-shell-v1.php';
if(!column_exists('chat_conversations','artist_workspace_id'))$pdo->exec('ALTER TABLE chat_conversations ADD COLUMN artist_workspace_id INTEGER NULL');
$user=$pdo->query('SELECT * FROM users WHERE id=1')->fetch();
$before=(int)$pdo->query('SELECT COUNT(*) FROM chat_conversations')->fetchColumn();
$empty=vp3_agent_phone_shell_context_v1($pdo,$user,0);
c($empty['conversation_id']===0&&(int)$pdo->query('SELECT COUNT(*) FROM chat_conversations')->fetchColumn()===$before,'viewing another page creates no Chat or Phone conversation');
$system=vp3_agent_phone_shell_context_v1($pdo,$user,0,true);
c($system['conversation_id']>0&&$system['owner_user_id']===1&&$system['agent_id']===0,'explicit enable creates a private owner Phone context');
c(vp3_agent_phone_shell_context_v1($pdo,$user,0,true)===$system,'repeated enable/reload reuses the same saved Phone conversation');
$named=vp3_agent_phone_shell_context_v1($pdo,$user,7,true);
c($named['conversation_id']!==$system['conversation_id']&&$named['agent_id']===7,'named Agents have separate durable Phone contexts');
denies(fn()=>vp3_agent_phone_shell_context_v1($pdo,$user,8,true),403,'another owner Agent cannot be a Phone context');
c((int)$pdo->query('SELECT COUNT(*) FROM chat_conversations')->fetchColumn()===$before,'phone setup reuses existing chats without inserting any');
$pdo->exec("INSERT INTO chat_conversations(user_id,user_agent_id,title) VALUES(2,8,'Owner-created chat')");
$other=$pdo->query('SELECT * FROM users WHERE id=2')->fetch();$foreign=vp3_agent_phone_shell_context_v1($pdo,$other,8,true);
c($foreign['conversation_id']!==$named['conversation_id'],'owners never share a Phone conversation');
$pdo->prepare('UPDATE phone_browser_contexts_v1 SET conversation_id=? WHERE owner_user_id=1 AND agent_id=7')->execute([$foreign['conversation_id']]);
c(vp3_agent_phone_shell_context_v1($pdo,$user,7)['conversation_id']===0,'a stale/foreign saved reference is not exposed');
$repaired=vp3_agent_phone_shell_context_v1($pdo,$user,7,true);
c($repaired['conversation_id']!==$foreign['conversation_id']&&$repaired['conversation_id']===$named['conversation_id'],'explicit enable safely replaces an invalid context without adopting another owner history');
$pdo->prepare('DELETE FROM chat_conversations WHERE id=?')->execute([$repaired['conversation_id']]);
c(vp3_agent_phone_shell_context_v1($pdo,$user,7)['conversation_id']===0,'deleted context is not resurrected by page reads');
try{
    vp3_agent_phone_shell_context_v1($pdo,$user,7,true);
    throw new LogicException('Phone setup recreated a deleted chat');
}catch(VP3PhoneWorkspaceException $error){c($error->publicCode==='phone_chat_required'&&$error->getCode()===409,'only the owner can create the replacement chat');}
$pdo->exec("ALTER TABLE chat_conversations ADD COLUMN is_shared INTEGER DEFAULT 0;
    INSERT INTO chat_conversations(user_id,user_agent_id,title,is_shared) VALUES(1,7,'Shared',1)");
$shared=$pdo->lastInsertId();
$pdo->prepare('UPDATE phone_browser_contexts_v1 SET conversation_id=? WHERE owner_user_id=1 AND agent_id=7')->execute([$shared]);
c(vp3_agent_phone_shell_context_v1($pdo,$user,7)['conversation_id']===0,'a shared conversation cannot restore a saved private context');
try{
    vp3_agent_phone_shell_context_v1($pdo,$user,7,true);
    throw new LogicException('An unrelated scope was used for browser calls');
}catch(VP3PhoneWorkspaceException $error){c($error->publicCode==='phone_chat_required','a missing private Agent Chat cannot borrow a shared or System Chat');}
$pdo->exec("INSERT INTO chat_conversations(user_id,user_agent_id,title) VALUES(1,7,'Private')");
$replacement=(int)$pdo->lastInsertId();
c(vp3_agent_phone_shell_context_v1($pdo,$user,7,true)['conversation_id']===$replacement,'explicit setup recovers when a matching private Chat exists');
$pdo->exec('UPDATE users SET is_active=0 WHERE id=1');
denies(fn()=>vp3_agent_phone_shell_context_v1($pdo,$user,0,true),403,'revoked account permission blocks a cached enable choice');
$pdo->exec('UPDATE users SET is_active=1 WHERE id=1');
c((int)$pdo->query('SELECT COUNT(*) FROM phone_browser_calls_v1')->fetchColumn()===0,'context restoration never dials or prepares a call');
echo 'GLOBAL_PHONE_CONTEXT_V1=PASS ('.$checks.' checks)'.PHP_EOL;
