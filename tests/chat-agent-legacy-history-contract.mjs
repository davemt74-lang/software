import assert from 'node:assert/strict';
import fs from 'node:fs';
import {execFileSync} from 'node:child_process';

const chatApi = fs.readFileSync('api/chat-v236.php', 'utf8');
const agentSystem = fs.readFileSync('includes/user-agent-system-v236.php', 'utf8');

// v380 permanently scopes NULL-agent conversations to the system agent.
// Opening Chat must not transfer those posts to the first named agent.
const boundary=fs.readFileSync('includes/agent-chat-boundary-v380.php','utf8');
assert.match(chatApi,/return vp3_agent_chat_conversation_v380\(\$pdo,\$conversationId,\$userId,\$agent\)/);
assert.match(chatApi,/vp3_agent_chat_history_v380\(\$pdo,\$userId,\$activeAgent,\$mainId\)/);
assert.doesNotMatch(chatApi+boundary,/UPDATE\s+chat_conversations\s+SET\s+user_agent_id\s*=/i);
const rows=JSON.parse(execFileSync('php',['-r',`
  require 'includes/agent-chat-boundary-v380.php';
  $db=new PDO('sqlite::memory:');
  $db->exec("CREATE TABLE chat_conversations(id INTEGER PRIMARY KEY,user_id INTEGER,user_agent_id INTEGER);
      INSERT INTO chat_conversations VALUES(41,1,NULL),(42,1,5),(43,1,6),(44,2,NULL),(45,2,5)");
  $results=[];
  foreach([null,['id'=>5],['id'=>6]] as $agent){
      $ids=[];
      foreach(range(41,45) as $chat)if(vp3_agent_chat_conversation_v380($db,$chat,1,$agent))$ids[]=$chat;
      $results[]=$ids;
  }
  echo json_encode($results);
`],{encoding:'utf8'}));
assert.deepEqual(rows,[[41],[42],[43]],'System, first agent, later agent and other owners must remain separate.');

const updateStart = agentSystem.indexOf('function user_agent_update_v236');
const updateEnd = agentSystem.indexOf('function user_agent_delete_v236', updateStart);
assert.ok(updateStart >= 0 && updateEnd > updateStart, 'Agent update function must exist.');
const updateAgent = agentSystem.slice(updateStart, updateEnd);
assert.match(
  updateAgent,
  /UPDATE user_agents SET display_name=/,
  'Renaming an existing agent must update the same row.'
);
assert.doesNotMatch(
  updateAgent,
  /INSERT INTO user_agents/,
  'Renaming an existing agent must never create a replacement agent ID.'
);

assert.match(
  boundary,
  /WHERE c\.id=\? AND c\.user_id=\? AND \{\$scope\}/,
  'Conversation access must remain owner- and agent-scoped for continuity reads.'
);

console.log('chat agent legacy history contract: ok');
