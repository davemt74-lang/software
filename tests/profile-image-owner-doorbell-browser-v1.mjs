import assert from 'node:assert/strict';
import fs from 'node:fs';
import http from 'node:http';
import {createRequire} from 'node:module';
import {deflateSync} from 'node:zlib';
import {copy,contract,ownerCard,mainChatMarkup} from './fixtures/profile-visitor-doorbell-pa3.mjs';

const {chromium}=createRequire(import.meta.url)(process.env.VP3_PLAYWRIGHT_MODULE||'playwright');
const read=name=>fs.readFileSync(new URL('../'+name,import.meta.url),'utf8');
const files={'/chat.js':read('chat.js'),'/doorbell.js':read('profile-visitor-doorbell-pa3.js'),'/chat.css':read('chat.css'),'/doorbell.css':read('profile-visitor-doorbell-pa3.css')};
const app='/tenant',api=app+'/api/profile-agent.php',imagesContract='vp3.profile-image-owner-notices.v1';
function previewPng(rgb){
 const chunk=(type,bytes)=>{const data=Buffer.concat([Buffer.from(type),bytes]);let crc=0xffffffff;for(const byte of data){crc^=byte;for(let bit=0;bit<8;bit++)crc=(crc>>>1)^((crc&1)?0xedb88320:0);}const size=Buffer.alloc(4),sum=Buffer.alloc(4);size.writeUInt32BE(bytes.length);sum.writeUInt32BE((crc^0xffffffff)>>>0);return Buffer.concat([size,data,sum]);};
 const header=Buffer.alloc(13);header.writeUInt32BE(64,0);header.writeUInt32BE(64,4);header[8]=8;header[9]=6;const pixels=Buffer.alloc(64*(1+64*4));
 for(let y=0;y<64;y++)for(let x=0;x<64;x++){const at=y*257+1+x*4,light=(x+y)/126*.45+.55;for(let c=0;c<3;c++)pixels[at+c]=Math.round(rgb[c]*light);pixels[at+3]=255;}
 return Buffer.concat([Buffer.from([137,80,78,71,13,10,26,10]),chunk('IHDR',header),chunk('IDAT',deflateSync(pixels)),chunk('IEND',Buffer.alloc(0))]);
}
const previews={result:previewPng([74,170,145]),blue:previewPng([56,130,191]),warm:previewPng([210,150,83])};
const style='html,body{margin:0;height:100%;overflow:hidden}.chat-app{height:100dvh}.chat-sidebar{display:none}.chat-main{height:100dvh;display:flex;flex-direction:column;min-width:0}.chat-topbar-actions{display:flex;padding:10px;flex-shrink:0}.chat-thread{overflow:auto;flex:1;min-height:0;padding:12px}.chat-thread .message{max-width:100%;box-sizing:border-box}.message-body{min-width:0;max-width:100%}#chatComposerShell{flex-shrink:0;padding:8px}#chatForm{display:flex;gap:8px}#chatInput{min-width:0;flex:1}';
const server=http.createServer((req,res)=>{
 const path=new URL(req.url,'http://localhost').pathname;
 if(files[path]){res.writeHead(200,{'Content-Type':path.endsWith('.css')?'text/css; charset=utf-8':'text/javascript; charset=utf-8'});res.end(files[path]);return;}
 res.writeHead(200,{'Content-Type':'text/html; charset=utf-8'});res.end(mainChatMarkup.replace('</head>','<link rel="stylesheet" href="/chat.css"><link rel="stylesheet" href="/doorbell.css"><style>'+style+'</style></head>').replace('</body>',
  '<script>window.STONEFELLOW_CHAT={userId:1,agentId:7,endpoint:"'+app+'/api/chat-v236.php",csrf:"fixture",initialView:"chat",initialConversationId:42};</script><script src="/chat.js"></script><script>window.VP3_PROFILE_DOORBELL_PA3={endpoint:"'+app+'/api/chat-notifications-brain-v240.php",ownerEndpoint:"'+api+'",csrf:"fixture",userId:1};</script><script src="/doorbell.js"></script></body>'));
});
await new Promise(resolve=>server.listen(0,'127.0.0.1',resolve));const base='http://127.0.0.1:'+server.address().port;
fs.mkdirSync('artifacts/profile-image-owner-doorbell',{recursive:true});let browser,checks=0;
const check=(value,label)=>{assert.ok(value,label);checks++;console.log('PASS '+label);};
const until=async(test)=>{const end=Date.now()+5000;while(!test()&&Date.now()<end)await new Promise(resolve=>setTimeout(resolve,25));assert.ok(test(),'expected browser request completed');};
function imageItem(index=1,extra={}){
 const request=index.toString(16).padStart(32,'0'),cid=1101;
 const url=(kind,ref=0,preview=true)=>api+'?'+new URLSearchParams({action:'owner_image_notice',conversation_id:String(cid),request_id:request,kind,...(ref?{reference_id:String(ref)}:{}),...(preview?{preview:'1'}:{})});
 return {request_id:request,public_conversation_id:cid,turn_id:90+index,visitor_message_id:2000+index,result_message_id:3000+index,completed_at:'2026-11-28 16:00:00',visitor_prompt:'Use the blue reference. <img src=x onerror="window.imageInjected=true">',collection_name:'Owner reference collection',is_revision:index>1,source_hash:index.toString(16).padStart(64,'0'),source_credit:{},attention_id:4000+index,notification_id:5000+index,state_revision:1,wake_generation:1,read:false,disposition:'pending',delivery_needed:true,presentation_needed:true,
  result:{available:true,preview_url:url('result'),download_url:url('result',0,false)},references:[{asset_id:11,title:'Blue reference',available:true,preview_url:url('reference',11)},{asset_id:12,title:'Warm reference',available:true,preview_url:url('reference',12)}],...(extra.presentation_needed===false?{delivery_needed:false}:{}),...extra};
}
const envelope=(items,extra={})=>({contract:imagesContract,ready:true,items,truncated:false,...extra});
const card=(items=[imageItem()],extra={})=>ownerCard(101,{state:'replied',responder:'agent',answer_message_id:3001,visitor_label:'Visitor Maya',visitor_message:'Please render an image using your reference collection.',image_uses:envelope(items),...extra});

async function fixture({viewport={width:390,height:900},initial=card(),availability='available'}={}){
 const page=await browser.newPage({viewport}),errors=[],calls=[],media=[],holds=[],mediaHolds=[],turns=new Map([[101,copy(initial)]]),messages=new Map([[42,[]],[55,[]]]),deliveries=new Map(),operations=new Map();let nextMessage=700,denyList=false;
 await page.addInitScript(()=>{const create=URL.createObjectURL.bind(URL),revoke=URL.revokeObjectURL.bind(URL);window.fixtureImageUrls={created:[],revoked:[]};URL.createObjectURL=blob=>{const url=create(blob);window.fixtureImageUrls.created.push(url);return url;};URL.revokeObjectURL=url=>{window.fixtureImageUrls.revoked.push(url);return revoke(url);};});
 const failures=new Set();page.on('pageerror',error=>errors.push(error.message));
 const put=(cid,id,turn)=>messages.get(cid).push({id,role:'assistant',message:'Profile visitor conversation.',context_json:JSON.stringify({profile_handoff:{contract,turn_id:turn.turn_id,revision:turn.revision,conversation_id:turn.conversation_id}})});
 await page.route('**/api/**',async route=>{
  const request=route.request(),url=new URL(request.url()),input=request.method()==='GET'?Object.fromEntries(url.searchParams):request.postDataJSON()||{},path=url.pathname;
  calls.push({path,...copy(input)});
  if(input.action==='owner_image_notice'){
   media.push({url:request.url(),headers:request.headers(),input});
   assert.equal(path,api);assert.equal(input.conversation_id,'1101');assert.ok(['42','55'].includes(input.chat_conversation_id));assert.equal(input.chat_agent_id,'7');assert.equal(new Set(url.searchParams.keys()).size,[...url.searchParams.keys()].length);
   const finish=async(status=200)=>route.fulfill({status,contentType:status===200?'image/png':'application/json',headers:{'Cache-Control':'private, no-store'},body:status===200?previews[input.kind==='result'?'result':input.reference_id==='11'?'blue':'warm']:'{"ok":false}'});
   const index=mediaHolds.findIndex(hold=>hold.kind===input.kind);if(index>=0){mediaHolds.splice(index,1)[0].arrived({input,release:finish});return;}
   await finish(failures.has(input.kind+':'+(input.reference_id||''))?404:200);return;
  }
  let payload={ok:true};
  if(path.endsWith('/chat-v236.php')){
   if(input.action==='load')Object.assign(payload,{conversation:{id:input.conversation_id},messages:copy(messages.get(input.conversation_id)||[])});
   else if(input.action==='messages_after')Object.assign(payload,{conversation_id:input.conversation_id,messages:copy((messages.get(input.conversation_id)||[]).filter(row=>row.id>input.after_id))});
   else Object.assign(payload,{conversations:[...messages.keys()].map(id=>({id,title:'Private Chat '+id,updated_at:'2026-11-28 16:00:00'})),updates:[],items:[],tracks:[],route:'chat'});
  }else if(input.action==='doorbell_list'){
   if(denyList){await route.fulfill({status:403,json:{ok:false}});return;}
   Object.assign(payload,{contract,availability,reachable:availability==='available',server_now_ms:Date.now(),turns:input.chat_conversation_id>0?[...turns.values()].map(turn=>({...copy(turn),server_now_ms:Date.now(),chat_conversation_id:input.chat_conversation_id,chat_agent_id:input.chat_agent_id,chat_message_id:0})):[]});
  }else if(input.action==='doorbell_presence')Object.assign(payload,{contract,accepted:true,availability,reachable:availability==='available',server_now_ms:Date.now()});
  else if(input.action==='doorbell_delivery'){
   const turn=turns.get(input.turn_id);assert.equal(input.revision,turn.revision);const key=input.turn_id+':'+input.chat_conversation_id;let delivery=deliveries.get(key);
   if(!delivery){delivery={delivery_id:(++nextMessage).toString(16).padStart(32,'0'),chat_message_id:nextMessage};deliveries.set(key,delivery);put(input.chat_conversation_id,nextMessage,turn);}
   for(const item of turn.image_uses.items)item.delivery_needed=false;
   Object.assign(payload,{contract,...delivery,message_id:delivery.chat_message_id,chat_conversation_id:input.chat_conversation_id,chat_agent_id:input.chat_agent_id,turn:{...copy(turn),server_now_ms:Date.now(),chat_conversation_id:input.chat_conversation_id,chat_agent_id:input.chat_agent_id,chat_message_id:delivery.chat_message_id}});
  }else if(input.action==='doorbell_ack'){
   const turn=turns.get(input.turn_id);assert.equal(input.revision,turn.revision);const delivery=deliveries.get(input.turn_id+':'+input.chat_conversation_id);assert.equal(input.delivery_id,delivery.delivery_id);assert.equal(input.chat_message_id,delivery.chat_message_id);
   for(const shown of input.image_uses||[]){const item=turn.image_uses.items.find(item=>item.request_id===shown.request_id);assert.ok(item);assert.equal(shown.source_hash,item.source_hash);assert.equal(shown.attention_id,item.attention_id);assert.equal(shown.wake_generation,item.wake_generation);assert.equal(item.delivery_needed,false);item.read=true;item.presentation_needed=false;item.state_revision++;}
   if(availability==='available'&&turn.state==='awaiting_delivery'){turn.state='awaiting_owner';turn.revision++;turn.acknowledged_at_ms=Date.now();turn.pickup_deadline_ms=Date.now()+15000;}
   Object.assign(payload,{contract,duplicate:false,turn:{...copy(turn),server_now_ms:Date.now()}});
  }else if(input.action==='doorbell_reply'){
   if(operations.has(input.request_id))Object.assign(payload,copy(operations.get(input.request_id)),{duplicate:true});
   else{const turn=turns.get(input.turn_id);assert.equal(input.revision,turn.revision);assert.equal(input.conversation_id,turn.conversation_id);turn.revision++;turn.responder='owner';turn.state='replied';turn.history.push({id:++nextMessage,sender_type:'owner',message:input.message,created_at:'2026-11-28 16:01:00'});Object.assign(payload,{contract,duplicate:false,turn:{...copy(turn),server_now_ms:Date.now()}});operations.set(input.request_id,copy(payload));}
  }else Object.assign(payload,{items:[],updates:[],conversations:[],route:'chat'});
  const index=holds.findIndex(hold=>hold.action===input.action);
  if(index>=0){holds.splice(index,1)[0].arrived({input,payload,release:async(override={},status=200)=>{await route.fulfill({status,json:{...payload,...override}});await page.evaluate(()=>new Promise(resolve=>requestAnimationFrame(resolve)));},fail:()=>route.abort('failed')});return;}
  await route.fulfill({json:payload});
 });
 const f={page,errors,calls,media,turns,messages,deliveries,operations,failures,hold:action=>new Promise(arrived=>holds.push({action,arrived})),holdMedia:kind=>new Promise(arrived=>mediaHolds.push({kind,arrived})),setAvailability(value){availability=value;},deny(){denyList=true;},card:id=>page.locator('[data-profile-doorbell-turn="'+id+'"]'),refresh:()=>page.evaluate(()=>window.VP3_PROFILE_DOORBELL_PA3_RUNTIME.refresh()),
  async boot(){await page.goto(base+'/');await this.card(101).waitFor();},async close(){check(errors.length===0,'native Chat image notice has no browser errors: '+errors.join('; '));await page.close();}};
 return f;
}

try{
 browser=await chromium.launch({headless:true,executablePath:process.env.PLAYWRIGHT_CHROMIUM_EXECUTABLE_PATH||undefined});
 {
  const f=await fixture({initial:card([imageItem(1,{presentation_needed:false})],{image_uses:envelope([imageItem(1,{presentation_needed:false})],{truncated:true})})});await f.boot();
  await f.page.waitForFunction(()=>[...document.querySelectorAll('.profile-doorbell-image-preview img')].every(img=>img.complete&&img.naturalWidth>0));
  check(await f.card(101).locator('.profile-doorbell-image-preview img').count()===3,'native card displays both selected references and the visitor result');
  check((await f.card(101).locator('.profile-doorbell-image-prompt').textContent()).includes('<img src=x')&&await f.page.evaluate(()=>!window.imageInjected)&&await f.card(101).locator('.profile-doorbell-image-prompt img').count()===0,'visitor prompt is literal text and cannot create markup');
  check(f.media.length===3&&f.media.every(request=>request.input.request_id===imageItem().request_id&&request.input.chat_conversation_id==='42'&&request.input.chat_agent_id==='7'),'every preview carries the exact render and private Chat identity under the app base');
  check(await f.card(101).getByRole('link',{name:'Open visitor conversation',exact:true}).getAttribute('href')==='/tenant/profile-agent.php?tab=inbox&conversation=1101','truncated image history provides a usable exact conversation link');
  const downloads=await f.card(101).getByRole('link',{name:'Download result',exact:true}).getAttribute('href');check(new URL(downloads,base).searchParams.get('chat_conversation_id')==='42','download uses the same exact authenticated native context');
  await f.page.locator('#chatInput').fill('Private Chat draft');await f.card(101).getByRole('button',{name:'Reply to visitor',exact:true}).click();
  check(await f.card(101).locator('textarea').evaluate(el=>el===document.activeElement)&&f.calls.filter(call=>call.action==='doorbell_reply').length===0,'Reply to visitor focuses the existing explicit recipient composer without sending');
  await f.card(101).locator('textarea').fill('Thank you for trying my references.');await f.card(101).getByRole('button',{name:'Send to visitor',exact:true}).click();
  await f.page.waitForFunction(()=>document.querySelector('.profile-doorbell-history-owner'));
  const reply=f.calls.find(call=>call.action==='doorbell_reply');check(reply.turn_id===101&&reply.conversation_id===1101&&reply.chat_conversation_id===42&&reply.chat_agent_id===7&&f.operations.size===1,'owner sends through the current exact native turn action once');
  check(await f.page.locator('#chatInput').inputValue()==='Private Chat draft'&&f.messages.get(42).length===1,'visitor reply preserves the private Chat draft and the single existing notice');
  const mediaCount=f.media.length;await f.refresh();await f.refresh();check(f.media.length===mediaCount,'unchanged receipt and poll updates retain verified pixels without repeated downloads');
  await f.card(101).locator('.profile-doorbell-image-uses').scrollIntoViewIfNeeded();check(await f.page.evaluate(()=>document.documentElement.scrollWidth<=innerWidth&&[...document.querySelectorAll('.profile-doorbell-image-preview')].every(el=>el.getBoundingClientRect().right<=innerWidth+1)),'reference and result previews fit a 390px viewport without horizontal overflow');
  await f.page.screenshot({path:'artifacts/profile-image-owner-doorbell/mobile.png',fullPage:true});await f.close();
 }
 {
  const first=imageItem(1,{presentation_needed:false}),second=imageItem(2,{presentation_needed:false});const f=await fixture({availability:'away',initial:card([first,second],{state:'awaiting_delivery',responder:'waiting'})});await f.boot();
  await f.card(101).locator('[data-profile-image-use="'+second.request_id+'"]').evaluate(el=>el.style.marginTop='1400px');await f.card(101).locator('[data-profile-image-use="'+first.request_id+'"]').scrollIntoViewIfNeeded();
  for(const item of f.turns.get(101).image_uses.items){item.presentation_needed=true;item.delivery_needed=true;}
  await f.refresh();await f.page.waitForFunction(()=>document.querySelector('.profile-doorbell-image-uses'));
  await until(()=>f.turns.get(101).image_uses.items[0].read);const acks=f.calls.filter(call=>call.action==='doorbell_ack'&&call.image_uses?.length);
  check(acks.length>0&&acks.every(call=>call.image_uses.every(item=>item.request_id===first.request_id))&&!f.turns.get(101).image_uses.items[1].read,'Away owner acknowledges only the visible image group and leaves the below-fold image unread');
  check(f.turns.get(101).state==='awaiting_delivery'&&f.turns.get(101).pickup_deadline_ms===null,'image visibility while Away does not start a live visitor pickup timer');
  await f.card(101).locator('[data-profile-image-use="'+second.request_id+'"]').scrollIntoViewIfNeeded();await until(()=>f.turns.get(101).image_uses.items[1].read);
  check(f.turns.get(101).image_uses.items[1].read&&f.deliveries.size===1,'scrolling the second exact image into view acknowledges it on the same native card');await f.close();
 }
 {
  const historical=imageItem(1,{attention_id:0,notification_id:0,state_revision:0,wake_generation:0,disposition:'unavailable',delivery_needed:false,presentation_needed:false});const f=await fixture({initial:card([historical])});await f.boot();
  await f.page.waitForFunction(()=>document.querySelector('.profile-doorbell-image-preview img')?.naturalWidth>0);
  check(await f.card(101).locator('.profile-doorbell-image-use').count()===1&&f.calls.every(call=>call.action!=='doorbell_ack'),'pre-deploy historical completion with no attention record stays reviewable without creating a read receipt');
  f.failures.add('result:');await f.page.reload();await f.card(101).waitFor();await f.card(101).getByText('Preview unavailable.',{exact:true}).waitFor();
  check(await f.card(101).getByRole('link',{name:'Download result',exact:true}).count()===0&&await f.card(101).locator('.profile-doorbell-image-preview img').count()===2,'fresh preview access failure removes the result image and every related download link');await f.close();
 }
 {
  const f=await fixture({initial:card([imageItem(1,{presentation_needed:false})])});const held=f.holdMedia('result');await f.boot();const pending=await held;
  await f.page.locator('#chatInput').fill('Keep this private draft');await f.card(101).locator('textarea').fill('Keep visitor draft');
  f.deny();await f.refresh();await pending.release();
  check(await f.page.locator('.profile-doorbell-image-preview img').count()===0&&await f.card(101).isHidden(),'authorization loss clears preview pixels and rejects a delayed successful image response');
  check(await f.page.locator('#chatInput').inputValue()==='Keep this private draft','authorization loss keeps the owner’s private Chat draft');await f.close();
 }
 {
  const f=await fixture({initial:card([imageItem(1,{presentation_needed:false})])});const held=f.holdMedia('result');await f.boot();const pending=await held;
  await f.page.waitForFunction(()=>window.fixtureImageUrls.created.length===2);await f.page.evaluate(()=>window.STONEFELLOW_CHAT_CONTINUITY_V87.openConversation(55));await f.card(101).waitFor();
  await f.page.waitForFunction(()=>[...document.querySelectorAll('.profile-doorbell-image-preview img')].length===3&&[...document.querySelectorAll('.profile-doorbell-image-preview img')].every(img=>img.naturalWidth>0));
  const created=await f.page.evaluate(()=>window.fixtureImageUrls.created.length);await pending.release();await f.page.evaluate(()=>new Promise(resolve=>requestAnimationFrame(()=>requestAnimationFrame(resolve))));
  check(await f.page.evaluate(()=>window.STONEFELLOW_CHAT_CONTINUITY_V87.conversationId())===55&&await f.page.evaluate(()=>window.fixtureImageUrls.created.length)===created,'a delayed image fetch from the previous private Chat cannot install pixels in the new context');
  check(await f.page.evaluate(()=>window.fixtureImageUrls.revoked.length)>=2&&f.media.filter(item=>item.input.chat_conversation_id==='55').length===3,'private Chat switching revokes old image URLs and fetches the new exact binding');await f.close();
 }
 {
  const f=await fixture({initial:card([imageItem(1,{presentation_needed:false})])});const held=f.hold('doorbell_delivery');const boot=f.boot();const pending=await held;await pending.fail();await f.refresh();await boot;
  check(f.messages.get(42).length===1&&await f.card(101).locator('.profile-doorbell-image-use').count()===1,'lost delivery response rehydrates the image notice on the single saved native card');
  await f.page.locator('#chatInput').fill('Private draft');await f.card(101).locator('textarea').fill('Visitor follow-up draft');
  const original=f.turns.get(101);const latest=ownerCard(102,{...copy(original),turn_id:102,revision:1,visitor_message_id:2102,state:'owner_requested',responder:'waiting',visitor_message:'Can you explain that image?',history:[...original.history,{id:2102,sender_type:'visitor',message:'Can you explain that image?',created_at:'2026-11-28 16:02:00'}]});f.turns.clear();f.turns.set(102,latest);await f.refresh();await f.card(102).waitFor();
  check(await f.card(101).locator('img').count()===0&&await f.card(102).locator('.profile-doorbell-image-use').count()===1,'new visitor turn removes old card pixels and shows the historical render on the current reply card');
  check(await f.card(102).locator('textarea').inputValue()==='Visitor follow-up draft'&&await f.page.locator('#chatInput').inputValue()==='Private draft','new current visitor card preserves both owner drafts');await f.close();
 }
 {
  const invalids=[item=>{item.result.preview_url+='&conversation_id=999';},item=>{item.result.preview_url='https://foreign.example'+item.result.preview_url;},item=>{item.result.preview_url=item.result.preview_url.replace('/api/profile-agent.php','/api/other.php');},item=>{item.references[0].preview_url+='&reference_id=12';},item=>{item.result.preview_url+='#fragment';},item=>{item.result.download_url=item.result.download_url.replace(item.request_id,'f'.repeat(32));}];
  for(const [index,mutate] of invalids.entries()){
   const f=await fixture({initial:card([imageItem(1,{presentation_needed:false})])});await f.boot();
   // Mounting the card precedes its lazy authenticated image requests. Freeze
   // the baseline only after the three authorized previews actually load.
   await f.page.waitForFunction(()=>{const images=[...document.querySelectorAll('.profile-doorbell-image-preview img')];return images.length===3&&images.every(img=>img.complete&&img.naturalWidth>0);});
   const before=f.media.length;assert.equal(before,3);
   if(index===0){
    // refresh() deliberately returns early when a poll is already in flight.
    // Hold that old valid response to exercise the exact queued-refresh race.
    const held=f.hold('doorbell_list'),refreshing=f.refresh(),old=await held;
    mutate(f.turns.get(101).image_uses.items[0]);await f.refresh();
    check(await f.card(101).isVisible(),'queued refresh does not pretend that the newer projection has already been applied');
    const next=f.hold('doorbell_list');await old.release();await refreshing;const invalid=await next;
    assert.ok(invalid.payload.turns[0].image_uses.items[0].result.preview_url.endsWith('&conversation_id=999'));
    await invalid.release();
   }else{mutate(f.turns.get(101).image_uses.items[0]);await f.refresh();}
   await f.card(101).waitFor({state:'hidden'});
   check(await f.card(101).locator('img').count()===0&&await f.page.evaluate(()=>window.fixtureImageUrls.revoked.length)===3,'invalid image projection withdraws all displayed pixels and revokes their object URLs');
   check(f.media.length===before,'malformed preview URL cannot issue a request using the native card’s render or owner authority');await f.close();
  }
 }
 fs.rmSync('artifacts/profile-image-owner-doorbell/failure.png',{force:true});
 console.log('PROFILE_IMAGE_OWNER_DOORBELL_BROWSER_V1=PASS ('+checks+' checks)');
}catch(error){for(const page of browser?.contexts().flatMap(context=>context.pages())||[])await page.screenshot({path:'artifacts/profile-image-owner-doorbell/failure.png',fullPage:true}).catch(()=>{});throw error;}
finally{await browser?.close();await new Promise(resolve=>server.close(resolve));}
