import assert from 'node:assert/strict';
import {readFileSync} from 'node:fs';
import {createRequire} from 'node:module';
const require=createRequire(import.meta.url);
const {JSDOM}=require(process.env.VP3_DOM_MODULE||'jsdom');
const dom=new JSDOM('<!doctype html><body><main></main></body>',{url:'https://vp3.test/vp3/chat.php',runScripts:'outside-only'});
const w=dom.window;
try{
  w.STONEFELLOW_CHAT={userId:1,agentId:7,workingAttentionBinding:'fixture'};
  w.VP3ParticipantContinuity={selectedContext:()=>null};
  w.eval(readFileSync(new URL('../agent-top-of-mind-v1.js',import.meta.url),'utf8'));
  const render=w.VP3TopOfMindFeedV1.renderVideoSubmissions;
  const current={hasChat:true,cid:8,agent:7};
  const signal={version:1,source:'companion_editor',owner_user_id:1,agent_id:7,conversation_id:8,
    message_id:10,asset_id:20,media_type:'photo',title:'Field <img src=x onerror=alert(1)>',
    priority:'high',specialist:'video',coordinator:'top_of_mind',
    chat_url:'/vp3/chat.php?agent=7&conversation_id=8&message_id=10',editor_url:'/vp3/video-editor.php?asset=20'};
  const host=w.document.querySelector('main');host.innerHTML=render(current,[signal,signal]);
  assert.equal(host.querySelectorAll('li').length,1,'repeated snapshots do not duplicate a submission');
  assert.equal(host.querySelector('[data-priority]').dataset.priority,'high');
  assert.equal(host.querySelectorAll('a').length,2);assert.equal(host.querySelector('img'),null,'titles are escaped');
  assert.match(host.textContent,/High priority · Video Specialist/);assert.match(host.textContent,/Top of Mind/);
  for(const change of [{owner_user_id:2},{agent_id:9},{conversation_id:9},{specialist:'gmail'},
    {priority:'normal'},{message_id:0},{asset_id:-1},{media_type:'audio'},{coordinator:'other'},
    {chat_url:'https://other.test/chat.php'},{chat_url:'/vp3/chat.php?agent=7&conversation_id=9&message_id=10'},
    {editor_url:'/vp3/video-editor.php?asset=21'},{editor_url:'//other.test/video-editor.php?asset=20'}]){
    assert.equal(render(current,[{...signal,...change}]),'',JSON.stringify(change));
  }
  assert.equal(render({...current,hasChat:false},[signal]),'','outside Chat cannot expose private submission titles');
  w.VP3ParticipantContinuity.selectedContext=()=>({id:2});
  assert.equal(render(current,[signal]),'','participant selection removes private media signals');
  w.VP3ParticipantContinuity.selectedContext=()=>null;

  // Exercise the actual Chat binder and context normalization without starting Chat's unrelated services.
  const chat=readFileSync(new URL('../chat.js',import.meta.url),'utf8');
  const functionSource=name=>{
    const start=chat.indexOf('  function '+name+'(');assert.ok(start>0);
    const end=chat.indexOf('\n  function ',start+5);assert.ok(end>start);
    return chat.slice(start,end);
  };
  w.eval('const initiativePage={owner:1,agent:7};let conversationId=8,historyParticipant=null;'
    +functionSource('bindVideoSubmissionV1')+functionSource('normalizeContext')
    +'window.videoBind=bindVideoSubmissionV1;window.videoContext=normalizeContext;');
  const message=()=>{
    const el=w.document.createElement('article');el.dataset.chatMessageId='10';el.dataset.chatMessageRole='assistant';
    el.innerHTML='<div class="message-avatar">S</div><div class="message-role">Stonefellow</div>';return el;
  };
  const context=w.videoContext({source:'private_phone_tracking',video_submission_v1:signal,canvas_media:{asset_ids:[20]}});
  const el=message();w.videoBind(el,context.video_submission_v1);
  assert.equal(el.dataset.priority,'high');assert.equal(el.querySelector('.message-avatar').textContent,'V');
  assert.match(el.querySelector('.message-role').textContent,/Video Specialist · High priority/);
  assert.equal(context.canvas_media.asset_ids[0],20,'Chat preserves the secure media canvas reference');
  assert.equal(w.videoContext({source:'public',video_submission_v1:signal}).video_submission_v1,null);
  const foreign=message();w.videoBind(foreign,{...signal,conversation_id:9});assert.equal(foreign.dataset.priority,undefined);
  const wrongReceipt=message();w.videoBind(wrongReceipt,{...signal,message_id:11});assert.equal(wrongReceipt.dataset.priority,undefined);
  const user=message();user.dataset.chatMessageRole='user';w.videoBind(user,signal);assert.equal(user.dataset.priority,undefined);
  console.log('PASS high-priority Top of Mind cards, private scope, safe links, escaped titles, and Chat specialist labels');
}finally{w.close();}
