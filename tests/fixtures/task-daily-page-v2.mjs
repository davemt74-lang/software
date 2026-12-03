import fs from 'node:fs';
export function taskDailyPage(server){
  const scripts=['voice-lease-v122.js','task-controls-voice-v1.js','task-workspace-v1.js','agent-activity-hub-v1.js'];
  const html=`<!doctype html><html lang="en"><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><style>body{margin:0;font:15px system-ui}button{font:inherit}#launch{position:fixed;right:20px;top:80px}</style><style>${fs.readFileSync('agent-activity-hub-v1.css','utf8')}${fs.readFileSync('task-workspace-v1.css','utf8')}</style><button id="launch">Tasks</button><div id="chatThread" data-view="chat"></div><form id="chatForm"><textarea id="chatInput"></textarea></form><script>
window.STONEFELLOW_CHAT={userId:1,agentId:7,workingAttentionBinding:'fixture-binding'};
window.STONEFELLOW_CHAT_CONTINUITY={conversationId:()=>10,agentId:()=>7,isReady:()=>true,isRestoring:()=>false};
window.VP3_ORB_CONFIG={ownerKey:'1',agentId:7,csrf:'fixture',workingAttentionBinding:'fixture-binding',activityEndpoint:'/api/hub',taskControlsEndpoint:'/api/agent-task-controls-v1.php',taskControlsTimezone:'America/Phoenix'};
window.VP3TopOfMindFeedV1={specialistNames:{tasks:'Tasks & Lists'}};
</script>${scripts.map(file=>'<script>'+fs.readFileSync(file,'utf8')+'</script>').join('')}<script>document.getElementById('launch').onclick=e=>VP3AgentActivityHub.openSpecialist('tasks',e.currentTarget,{label:'Tasks & Lists'});</script></html>`;
  fs.writeFileSync(server.tmp+'/index.html',html);
}
