<?php
declare(strict_types=1);

$GLOBALS['profileSpecialistCapabilities']['profile_agent.access']=true;
$GLOBALS['profileSpecialistCapabilities']['profile_chat.access']=true;
$pdo->exec("CREATE TABLE user_profiles(user_id INTEGER PRIMARY KEY,is_public INTEGER,username TEXT,profile_agent_enabled INTEGER,profile_agent_id INTEGER);
    INSERT INTO user_profiles VALUES(1,1,'merchant',1,18),(2,1,'other',1,19);
    CREATE TABLE user_blocks(blocker_user_id INTEGER,blocked_user_id INTEGER);
    CREATE TABLE profile_visit_sessions(id INTEGER PRIMARY KEY,owner_user_id INTEGER,visitor_user_id INTEGER);
    INSERT INTO profile_visit_sessions VALUES(81,1,NULL),(82,1,2),(83,2,NULL);
    CREATE TABLE profile_agent_conversations(id INTEGER PRIMARY KEY,owner_user_id INTEGER,profile_agent_id INTEGER,profile_session_id INTEGER,status TEXT);
    CREATE TABLE profile_agent_handoff_conversations_pa3(conversation_id INTEGER,owner_user_id INTEGER,mode TEXT,epoch INTEGER,pickup_deadline_ms INTEGER,delivery_until_ms INTEGER);
    CREATE TABLE profile_agent_handoff_turns_pa3(id INTEGER PRIMARY KEY,owner_user_id INTEGER,conversation_id INTEGER,profile_agent_id INTEGER,profile_session_id INTEGER,
        visitor_message_id INTEGER,version INTEGER,state TEXT,conversation_epoch INTEGER,answer_message_id INTEGER,last_owner_message_id INTEGER,created_at TEXT);
    CREATE TABLE profile_agent_messages(id INTEGER PRIMARY KEY,conversation_id INTEGER,sender_type TEXT,message TEXT);
    INSERT INTO profile_agent_conversations VALUES (1,1,18,81,'open'),(2,1,18,82,'open'),(3,2,19,83,'open');
    INSERT INTO profile_agent_handoff_conversations_pa3 VALUES(1,1,'agent',1,NULL,NULL),(2,1,'agent',1,NULL,NULL),(3,2,'agent',1,NULL,NULL);
    INSERT INTO profile_agent_handoff_turns_pa3 VALUES(1,1,1,18,81,1,1,'agent_ready',1,NULL,NULL,CURRENT_TIMESTAMP),
        (2,1,2,18,82,2,1,'agent_ready',1,NULL,NULL,CURRENT_TIMESTAMP),(3,2,3,19,83,3,1,'agent_ready',1,NULL,NULL,CURRENT_TIMESTAMP);
    INSERT INTO profile_agent_messages VALUES(1,1,'visitor','DO NOT COPY when do you ship?'),(2,2,'visitor','DO NOT COPY delivery?'),
        (3,3,'visitor','DO NOT COPY delivery?');
    ALTER TABLE profile_agent_conversations ADD COLUMN visitor_user_id INTEGER;
    ALTER TABLE profile_agent_handoff_turns_pa3 ADD COLUMN visitor_user_id INTEGER DEFAULT 0;
    ALTER TABLE profile_agent_handoff_turns_pa3 ADD COLUMN transport TEXT DEFAULT 'native';
    ALTER TABLE profile_agent_messages ADD COLUMN sender_user_id INTEGER;
    UPDATE profile_agent_conversations SET visitor_user_id=2 WHERE id=2;
    UPDATE profile_agent_handoff_turns_pa3 SET visitor_user_id=2 WHERE id=2;
    UPDATE profile_agent_messages SET sender_user_id=2 WHERE id=2;");
