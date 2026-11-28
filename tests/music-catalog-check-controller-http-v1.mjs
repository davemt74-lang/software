import assert from 'node:assert/strict';
import fs from 'node:fs/promises';
import vm from 'node:vm';
import {webcrypto,randomUUID} from 'node:crypto';
import {startMusicCatalogCheckFixture} from './music-catalog-check-fixture-v1.mjs';
import {Document,Element} from './fixtures/profile-attention-pa4b.mjs';

// Actual private current-row reader and explicit Refresh. The shipped controller
// executes unchanged; this harness supplies DOM primitives, never API results.
Element.prototype.append=function(...nodes){for(const node of nodes){node.remove();node.parentElement=this;this.children.push(node);}};
const f=await startMusicCatalogCheckFixture();let checks=0;
const eq=(a,b,message)=>{assert.deepEqual(a,b,message);checks++;},ok=(value,message)=>{assert.ok(value,message);checks++;};
try{
  const issued=await f.check('check',{request_id:randomUUID(),workspace_id:330,filters:{query:'Shared composition'}});
  eq(issued.response.status,200,issued.raw);const initial=issued.data.check;
  const marker=value=>Object.fromEntries(['protocol','owner_user_id','agent_id','conversation_id','reference','result_hash'].map(key=>[key,value[key]]));
  const document=new Document();document.body.innerHTML='<section id="chatThread"></section><div id="recent"></div>';
  const thread=document.getElementById('chatThread'),message=document.createElement('article');message.className='message assistant';message.innerHTML='<div class="message-body"><div class="message-text">Earlier private facts</div></div>';thread.append(message);
  const events=new Map(),requests=[];let active=0;
  const config={endpoint:'/api/music-catalog-check-v1.php',ownerKey:'1',agentId:7,csrfToken:'fixture',workingAttentionBinding:f.workingAttentionBinding};
  const emit=(name,detail)=>{for(const fn of events.get(name)||[])fn({type:name,detail});};
  const window={VP3_MUSIC_CATALOG_CHECK_V1:config,STONEFELLOW_CHAT:{userId:1,agentId:7,csrf:'fixture',workingAttentionBinding:f.workingAttentionBinding},
    STONEFELLOW_CHAT_CONTINUITY:{agentId:()=>7,conversationId:()=>14,isReady:()=>true,isRestoring:()=>false},VP3ParticipantContinuity:{selectedContext:()=>null},
    addEventListener:(name,fn)=>{if(!events.has(name))events.set(name,[]);events.get(name).push(fn);},dispatchEvent:event=>emit(event.type,event.detail)};
  const fetchApi=async(url,options)=>{active++;try{requests.push(JSON.parse(options.body));const response=await fetch(new URL(url,f.base),{...options,headers:{...options.headers,Cookie:f.cookie}});const data=await response.json();return {ok:response.ok,status:response.status,json:async()=>data};}finally{active--;}};
  const source=await fs.readFile(new URL('../chat-music-catalog-check-v1.js',import.meta.url),'utf8');
  vm.runInNewContext(source,{window,document,location:new URL(f.base+'/chat.php'),URL,Intl,Date,crypto:webcrypto,AbortController,fetch:fetchApi,setTimeout,clearTimeout,CustomEvent:class{constructor(type,init={}){this.type=type;this.detail=init.detail;}}});
  const settle=async()=>{for(let i=0;i<3000;i++){await new Promise(resolve=>setTimeout(resolve,2));if(active===0){await new Promise(resolve=>setImmediate(resolve));if(active===0)return;}}throw new Error('Actual current-row read did not settle');};
  const scanBefore=f.scanCalls().length;
  ok(window.VP3MusicCatalogCheckV1.attachMessage(message,marker(initial)));await settle();
  eq(message.querySelectorAll('[data-catalog-check-row]').length,3,message.textContent);
  ok(!message.textContent.includes('Earlier private facts'),'Containing answer is replaced by generic text');
  ok(message.querySelector('[data-catalog-check-open-review]'),'Canonical Open review action is accepted');
  ok(message.querySelectorAll('a').some(link=>link.href.includes('/music-file-repair.php?workspace=330&kind=catalog&')),'Canonical audio repair destination survives both API and client validation');
  eq(f.scanCalls().length,scanBefore,'Attaching retained rows does not perform a full catalog scan');
  await message.querySelector('[data-catalog-check-refresh]').click();await settle();
  eq(f.scanCalls().length,scanBefore+1,'One explicit Refresh performs one native bounded scan');
  eq(requests.map(item=>item.action),['read','check']);
  const recent=(await f.check('read',{reference:message._vp3MusicCatalogCheckV1.reference,result_hash:message._vp3MusicCatalogCheckV1.result_hash})).data.check;
  const host=document.getElementById('recent');ok(window.VP3MusicCatalogCheckV1.attachRecentCheck(host,recent));
  eq(host.querySelectorAll('[data-catalog-check-row]').length,3,host.textContent);eq(f.scanCalls().length,scanBefore+1,'Top of Mind attachment does not rescan');
  ok(host.textContent.includes('Recent catalog check'));ok(!/PHP Warning|Fatal error|Parse error/.test(f.logs),f.logs);
  console.log('CATALOG_CHECK_CONTROLLER_ACTUAL_HTTP=PASS ('+checks+' checks; production current reader and unchanged JS; DOM harness, no browser claim)');
}finally{f.close();}
