import fs from 'node:fs';
import vm from 'node:vm';
import assert from 'node:assert/strict';

const code=fs.readFileSync('chat-voice.js','utf8').match(/^  async function attachContext\([^)]*\)\{[\s\S]*?^  \}/m)?.[0];
assert.ok(code);
const selected={participant_id:'8',display_name:'Alex',source:'manual_selection',authentication_authority:false};
const voice={participant_id:'7',display_name:'David',source:'local_voice_similarity',confidence:.95,authentication_authority:false};
const snapshot={surface:'chat',conversation_id:41,user_agent_id:3,voice_speaker:selected,
  transcript_session_id:1,transcript_selected_text:'stale'};
const payload={action:'send',message:'How are you?',conversation_id:41,input_mode:'voice'};
const binding={transcript:payload.message,conversationId:41,agentId:3,speakerId:'7'};
let refreshes=0,guardReads=0,match=voice;
const ctx={
  window:{
    STONEFELLOW_CHAT:{agentId:3},
    VP3VoiceGuard:{
      takeContext:()=>{guardReads++;return match;},
      takeVerifiedContext:async()=>{guardReads++;return match;},
      wasVoiceTurn:()=>false
    },
    VP3ParticipantContinuity:{selectedContext:()=>selected}
  },
  AgentContext:{snapshot:()=>snapshot,refresh:()=>{refreshes++;return new Promise(()=>{});}}
};
vm.createContext(ctx);vm.runInContext(code+';globalThis.attach=attachContext;',ctx);
for(const [label,mode,matched,expected,proactive] of [
 ['typed, same text as a voice turn','text',voice,selected],
 ['matched voice','voice',voice,voice],
 ['uncertain voice','voice',null,undefined],
 ['checked proactive reply','voice',null,voice,{replySpeaker:voice}],
 ['unmatched proactive reply','voice',voice,undefined,{replySpeaker:null}],
]){
  match=matched;guardReads=0;
  const result=await ctx.attach({...payload,input_mode:mode},proactive);
  assert.deepEqual(result.agent_context.voice_speaker,expected,label);
  assert.equal(result.agent_context.conversation_id,41);
  assert.equal(result.action,'send');
  assert.equal(guardReads,proactive||mode==='text'?0:1,label);
}
match=voice;
assert.equal((await ctx.attach(payload,null,true,binding)).agent_context.voice_speaker,voice);
for(const [reason,matched,change] of [
  ['expired or revoked',null,{}],
  ['changed speaker',selected,{}],
  ['changed Chat',voice,{conversationId:43}],
  ['changed agent',voice,{agentId:9}],
  ['changed transcript',voice,{transcript:'Different message'}]
]){
  match=matched;
  await assert.rejects(ctx.attach(payload,null,true,{...binding,...change}),/please repeat/i,reason);
}
const send=ctx.attach({...payload,input_mode:'text',agent_context:{transcript_session_id:2,transcript_selected_text:'selected'}});
const result=await Promise.race([send,new Promise(resolve=>setImmediate(()=>resolve(null)))]);
assert.ok(result,'Send must not wait for suggestion history');
assert.equal(result.agent_context.transcript_session_id,2);
assert.equal(result.agent_context.transcript_selected_text,'selected');
assert.equal(refreshes,0,'Neither a background refresh nor a second POST belongs in Send');
match=null;
assert.equal((await ctx.attach({...payload,conversation_id:42})).agent_context,undefined,'Another Chat must not inherit the previous snapshot');
assert.equal(snapshot.voice_speaker,selected,'Voice does not mutate the source snapshot');
console.log('PARTICIPANT_CONTEXT_PAYLOAD=PASS');
