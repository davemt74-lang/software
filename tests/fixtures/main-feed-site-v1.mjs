import {execFileSync} from 'node:child_process';
import path from 'node:path';
import {preparePhoneSite} from './phone-site-v1.mjs';

export function prepareMainFeedSite(repo,site,sessions,php,temp){
  const [owner,other] = preparePhoneSite(repo, site, sessions, php);
  execFileSync(php, ['-r', `
    $db=new PDO('sqlite:'.$argv[1]);
    $db->exec(file_get_contents($argv[2]));
    require 'includes/agent-chat-read-v1.php';
    vp3_chat_read_ensure_schema_v1($db);
    $db->exec("ALTER TABLE knowledge_items ADD COLUMN knowledge_scope TEXT;
      INSERT INTO permissions VALUES ('personal_knowledge.access');
      INSERT INTO role_permissions VALUES ('fan','personal_knowledge.access');
      DROP TABLE user_agents;
      CREATE TABLE user_agents (id INTEGER PRIMARY KEY,owner_user_id INTEGER,agent_key TEXT,display_name TEXT,
        agent_role TEXT,engine_key TEXT,instructions TEXT,is_default INTEGER,is_profile_agent INTEGER,
        is_active INTEGER,voice_enabled INTEGER,created_at TEXT,updated_at TEXT);
      INSERT INTO user_agents(id,owner_user_id,display_name,agent_role,is_active,is_default,is_profile_agent)
        VALUES(7,1,'Longfellow','personal',1,1,0);
      UPDATE chat_conversations SET user_agent_id=7 WHERE id=8;
      INSERT INTO chat_messages(id,conversation_id,role,message) VALUES (100,8,'assistant','Existing Main Feed post'),
        (101,9,'assistant','Separate system conversation'),(102,8,'assistant','An incoming call'),(103,8,'user','Connected message');
      INSERT INTO vp3_phone_devices_v1(id,owner_user_id,token_hash,device_name,device_role,device_status,generation,location_state,created_at,expires_at,last_seen_at)
        VALUES ('fixture',1,'fake','Phone','owner','approved',1,'off',1,4102444800,1);
      INSERT INTO vp3_paired_phone_threads_v1(device_id,owner_user_id,agent_id,conversation_id) VALUES ('fixture',1,0,9);
      INSERT INTO vp3_paired_phone_turns_v1(device_id,request_id,owner_user_id,agent_id,conversation_id,user_message_id,message,state,attempted_at,origin_agent_id,origin_conversation_id)
        VALUES ('fixture','one',1,7,8,103,'Connected message','waiting',1,0,9)");
    $db->prepare('UPDATE chat_messages SET context_json=? WHERE id=102')
      ->execute([json_encode(['phone_v1'=>['kind'=>'call','call_id'=>str_repeat('a',32),'operator_signal'=>['kind'=>'incoming']]])]);
  `, path.join(temp, 'data.sqlite'), path.join(repo, 'tests/fixtures/phone-camera-chat-shell.sql')]);
  return {...owner,other};
}
