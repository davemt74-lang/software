import assert from 'node:assert/strict';
import fs from 'node:fs/promises';
const {chromium}=await import(process.env.VP3_PLAYWRIGHT_MODULE||'playwright');
const browser=await chromium.launch({headless:true,executablePath:process.env.PLAYWRIGHT_CHROMIUM_EXECUTABLE_PATH,args:['--no-sandbox']});
const scripts=await Promise.all(['gmail-email-capture-v1.js','gmail-email-display-v1.js'].map(p=>fs.readFile(p,'utf8')));
const css=(await Promise.all(['gmail-email-capture-v1.css','gmail-email-display-v1.css'].map(p=>fs.readFile(p,'utf8')))).join('\n');
const analysis={coverage:'readable',summary:'Camera launch is on December 12.',extracted_text:'Camera launch December 12 at 10:00.',product_query:'Example Camera X2',
  dates:[{title:'Camera launch',start_local:'2026-12-12T10:00',end_local:'2026-12-12T11:00',timezone:'America/Phoenix',note:'Review the date.'},
    {title:'Offer deadline',start_local:'2026-12-14T16:00',end_local:'',timezone:'America/Phoenix',note:'Review the deadline.'}]};
let checks=0;
async function check(label,fn){await fn();checks++;console.log('PASS '+label);}
async function setup(viewport={width:1100,height:900},modal=false,inputOptions={}){
  const page=await browser.newPage({viewport,...inputOptions}),errors=[],requests=[],highlightReads=[],records=new Map(),saves=new Map(),receipts=new Map();
  const analysisFixture={result:analysis,state:'ready',defer:false,finishAfterGets:0,abort:false},pendingAnalyses=[];
  const saveFixture={defer:false},pendingSaves=[];
  const cardFor=value=>({id:value.id,capture_id:value.id,source_revision:'c'.repeat(64),owner_user_id:1,agent_id:7,conversation_id:11,chat_message_id:value.chat_message_id||0,
    subject:'Camera launch <script>bad()</script>',from:'sender@example.test',selected_text:value.selected_text||'',note:value.note||'',mode:value.mode||'text',
    summary:(value.reading?.result||value.result)?.summary||'',extracted_text:(value.reading?.result||value.result)?.extracted_text||'',created_at:value.created_at,actions:value.actions||[],available:true});
  page.on('pageerror',e=>errors.push(e.message));
  await page.route('https://capture.test/**',async route=>{
    const request=route.request();
    if(request.method()==='POST'){
      const body=request.postDataJSON();(body.action==='highlights'?highlightReads:requests).push(body);
      const denied=await page.evaluate(()=>window.denyStatus||0);if(denied)return route.fulfill({status:denied,json:{ok:false,error:'Email access changed.'}});
      assert.equal(body.owner_key,'1');assert.equal(body.agent_id,7);assert.equal(body.conversation_id,11);assert.equal(body.csrf_token,'capture-csrf');
      if(body.action==='reopen'){
        assert.equal('source_ref' in body,false);
        if(await page.evaluate(()=>window.deferReopen||false)){await page.evaluate(()=>window.reopenWaiting=true);await page.waitForFunction(()=>window.releaseReopen,{timeout:5000});}
        const capture=records.get(body.capture_id);if(!capture)return route.fulfill({status:404,json:{ok:false,error:'Saved analysis unavailable.'}});
        return route.fulfill({json:{ok:true,message:await page.evaluate(()=>window.emailMessage),capture}});
      }
      assert.equal(body.source_ref,'ab'.repeat(100));
      if(body.action==='prepare_chat'){
        const value=records.get(body.capture_id||body.request_id)||{id:body.request_id,kind:'annotation',state:'saved',reason:null,result:null,
          selected_text:body.text||'',note:body.note||'',anchor:body.anchor||null,mode:'text',created_at:new Date().toISOString(),actions:[]};
        if(body.reading_id){const reading=records.get(body.reading_id);assert.ok(reading);assert.equal(reading.selected_text,value.selected_text);value.reading=structuredClone(reading);}
        records.set(value.id,value);
        if(await page.evaluate(()=>window.deferPrepareChat||false)){await page.evaluate(()=>window.prepareChatWaiting=true);await page.waitForFunction(()=>window.releasePrepareChat,{timeout:5000});}
        try{return await route.fulfill({json:{ok:true,capture:value,card:cardFor(value),chat_message_id:value.chat_message_id||0}});}
        finally{if(!page.isClosed())await page.evaluate(()=>window.prepareChatDelivered=true);}
      }
      if(body.action==='handoff'){
        assert.ok(['research','amazon'].includes(body.route));assert.equal(body.status,body.route==='research'?'prepared':'opened');
        const value=records.get(body.capture_id);assert.ok(value,'External handoff is tied to a canonical capture');
        const receipt={id:body.request_id,kind:body.route,status:body.status,title:body.query,detail:body.route==='research'?'Research prepared in Chat.':'Amazon search opened.',available:true,href:null};
        value.actions=value.actions.filter(action=>action.id!==receipt.id);value.actions.push(receipt);value.chat_message_id=9001;
        if(await page.evaluate(()=>window.loseHandoffBody||false)){await page.evaluate(()=>window.loseHandoffBody=false);return route.fulfill({status:503,json:{ok:false,error:'Lost activity response'}});}
        return route.fulfill({json:{ok:true,card:cardFor(value),chat_message_id:9001}});
      }
      if(body.action==='action_issue'){
        const value=records.get(body.capture_id);assert.ok(value);assert.equal(body.status,'unconfirmed');
        return route.fulfill({json:{ok:true,card:cardFor(value),chat_message_id:value.chat_message_id||0}});
      }
      if(body.action==='highlights'){
        if(await page.evaluate(()=>window.deferHighlights||false)){await page.evaluate(()=>window.highlightsWaiting=true);await page.waitForFunction(()=>window.releaseHighlights,{timeout:5000});}
        const rows=[...records.values()].filter(v=>['saved','ready'].includes(v.state)&&v.anchor).reverse(),offset=body.cursor?50:0;
        return route.fulfill({json:{ok:true,highlights:{items:rows.slice(offset,offset+50).map(v=>({...v,result:undefined,actions:undefined})),next_cursor:rows.length>offset+50?'next-highlight-page':null}}});
      }
      if(body.action==='annotate'){
        assert.ok(body.anchor?.version===1);assert.ok(body.anchor.text||body.anchor.region);
        const value=records.get(body.request_id)||{id:body.request_id,kind:'annotation',state:'saved',reason:null,result:null,received_text:'',received_response_retained:false,selected_text:body.text,note:body.note,anchor:body.anchor,mode:'text',created_at:new Date().toISOString(),actions:[]};records.set(value.id,value);
        if(await page.evaluate(()=>window.loseAnnotationBody)){await page.evaluate(()=>window.loseAnnotationBody=false);return route.fulfill({status:503,json:{ok:false,error:'Lost annotation response'}});}
        return route.fulfill({json:{ok:true,capture:value}});
      }
      if(body.action==='analyze'){
        const fixture={...analysisFixture};
        const value={id:body.request_id,kind:'analysis',state:fixture.state,reason:fixture.state==='failed'?'invalid_response':null,result:fixture.result,received_text:'',received_response_retained:fixture.state==='ready',selected_text:body.text,note:body.note||'',anchor:body.anchor||null,mode:body.mode,created_at:new Date().toISOString(),actions:[],finishAfterGets:fixture.finishAfterGets,gets:0};records.set(body.request_id,value);
        let delivered;
        if(fixture.defer){const done=new Promise(resolve=>delivered=resolve);await new Promise(resolve=>pendingAnalyses.push({id:body.request_id,release:resolve,done}));}
        try{
          if(fixture.abort)return await route.abort('timedout');
          if(await page.evaluate(()=>window.loseAnalysisBody)){await page.evaluate(()=>window.loseAnalysisBody=false);return await route.fulfill({status:503,json:{ok:false,error:'Lost response'}});}
          return await route.fulfill({json:{ok:true,capture:value}});
        }finally{delivered?.();}
      }
      if(body.action==='get'){
        const value=records.get(body.capture_id||body.request_id);if(value?.finishOnPoll&&++value.gets>1)value.state='ready';
        if(value?.finishAfterGets&&++value.gets>=value.finishAfterGets){value.state='ready';value.received_response_retained=true;}
        return route.fulfill({json:{ok:true,capture:value}});
      }
      if(body.action==='history'){
        if(await page.evaluate(()=>window.deferHistory||false)){await page.evaluate(()=>window.historyWaiting=true);await page.waitForFunction(()=>window.releaseHistory,{timeout:5000});}
        const rows=[...records.values()].reverse(),offset=body.cursor?10:0;
        return route.fulfill({json:{ok:true,history:{items:rows.slice(offset,offset+10).map(v=>({id:v.id,kind:v.kind||'analysis',state:v.state,reason:v.reason,mode:v.mode,note:v.note||'',anchor:v.anchor||null,selected_text:v.selected_text,created_at:v.created_at,excerpt:v.selected_text,summary:v.result?.summary||'',received_response_retained:v.received_response_retained})),next_cursor:rows.length>offset+10?'next-page':null,actions:[...receipts.values()]}}});
      }
      const effect={...body};delete effect.capture_id;delete effect.request_id;const hash=JSON.stringify(effect),id=saves.get(hash)||saves.size+1;saves.set(hash,id);
      const receipt={id:id.toString(16).padStart(64,'0'),kind:body.action,record_id:id,available:true,status:body.action==='task'?'open':'saved',title:body.fields.title||'Finding shared in Chat',detail:body.fields.notes||body.fields.message||body.fields.start_local||body.fields.date||'',href:body.action==='calendar'?`https://capture.test/calendar-event.php?id=${id}`:body.action==='chat'?'https://capture.test/chat.php?agent_id=7&conversation_id=11':null,created_at:new Date().toISOString()};receipts.set(receipt.id,receipt);
      const saved=records.get(body.capture_id);if(saved){saved.chat_message_id=9001;if(!saved.actions.some(v=>v.id===receipt.id))saved.actions.push(receipt);}
      let delivered;
      if(saveFixture.defer){const done=new Promise(resolve=>delivered=resolve);await new Promise(resolve=>pendingSaves.push({release:resolve,done}));}
      try{
        if(await page.evaluate(()=>window.loseSaveBody)){await page.evaluate(()=>window.loseSaveBody=false);return await route.fulfill({status:503,json:{ok:false,error:'Lost save reply'}});}
        return await route.fulfill({json:{ok:true,saved:{id,kind:body.action,message:({calendar:'Calendar event saved.',reminder:'Reminder saved.',task:'Task saved.',chat:'Finding sent to Chat.'})[body.action],action:receipt,
          ...(saved?{card:cardFor(saved),chat_message_id:9001}:{})}}});
      }finally{delivered?.();}
    }
    return route.fulfill({contentType:'text/html',body:'<!doctype html><html><meta name="viewport" content="width=device-width,initial-scale=1"><body style="margin:16px;font-family:Arial"><textarea id="chatInput" aria-label="Chat draft"></textarea><main id="email"></main></body></html>'});
  });
  async function boot(navigate=true){
  if(navigate)await page.goto('https://capture.test/');await page.addStyleTag({content:'[hidden]{display:none!important}\n'+css});
  if(modal)await page.evaluate(()=>{const dialog=document.createElement('dialog');dialog.id='sourceReader';dialog.style.cssText='width:min(900px,calc(100vw - 24px));max-height:90vh;overflow:auto;box-sizing:border-box';const close=document.createElement('button');close.textContent='Close original email';close.onclick=()=>dialog.close();dialog.append(close,document.getElementById('email'));document.body.append(dialog);dialog.showModal();});
  await page.evaluate(()=>{
    window.cfg={owner_key:'1',agent_id:7,conversation_id:11};window.STONEFELLOW_CHAT={userId:1,agentId:7};
    window.VP3_CHAT_EMAIL_V1={ownerKey:'1',agentId:7,csrf:'capture-csrf',captureEndpoint:'/api/gmail-email-capture-v1.php'};
    window.stagedPrompts=[];window.stagedCaptures=[];window.refreshedCaptureCards=[];
    window.STONEFELLOW_CHAT_CONTINUITY_V87={conversationId:()=>window.cfg.conversation_id,agentId:()=>window.cfg.agent_id,isReady:()=>true,isRestoring:()=>false,
      stageSpecialistPrompt:(text,cid)=>{const input=document.getElementById('chatInput');if(typeof text!=='string'||!text.trim()||text.length>8000||cid!==window.cfg.conversation_id||input.value.trim()&&input.value!==text)return false;if(input.value===text)return true;input.value=text;window.stagedPrompts.push({text,cid});return true;},
      stageGmailCapturePrompt:(text,cid,card,route='agent')=>{const chat=window.STONEFELLOW_CHAT_CONTINUITY_V87;if(!chat.stageSpecialistPrompt(text,cid))return false;window.stagedCaptures.push({text,cid,card,route});return true;},
      refreshGmailCaptureCard:(card,cid,messageId)=>{window.refreshedCaptureCards.push({card,cid,messageId});return cid===window.cfg.conversation_id;}};
    window.pickers=[];window.mediaOrder=[];window.stopped=0;window.popups=[];window.searchWindows=[];window.linkReceipts=[];window.captureTracks=[];window.frameReleases=[];
    window.open=(...args)=>{
      if(window.blockSearchPopup)return null;
      const index=window.popups.length;window.popups.push(args);
      const doc=document.implementation.createHTMLDocument(''),popup={closed:false,opener:window,document:doc,
        location:{href:'about:blank',replace(url){this.href=url;window.popups[index][0]=url;}},close(){this.closed=true;}};
      window.searchWindows.push(popup);return popup;
    };
    window.CropTarget={fromElement:async element=>({element})};
    Object.defineProperty(navigator,'mediaDevices',{configurable:true,value:{getDisplayMedia:async options=>{
      const pickerIndex=window.pickers.length;
      window.pickers.push({gesture:navigator.userActivation.isActive,options});
      if(window.deferPicker)await new Promise(resolve=>window.releasePicker=resolve);
      if(window.rejectPicker)throw new DOMException('Cancelled','NotAllowedError');
      const canvas=document.createElement('canvas');canvas.width=800;canvas.height=600;
      const ctx=canvas.getContext('2d');ctx.fillStyle='#800080';ctx.fillRect(0,0,800,600);
      const stream=canvas.captureStream(30),track=stream.getVideoTracks()[0],stop=track.stop.bind(track);
      stream.fixturePickerIndex=pickerIndex;window.captureTracks[pickerIndex]=track;
      track.getSettings=()=>({displaySurface:window.wrongSurface?'window':'browser'});
      track.cropTo=async target=>{
        window.mediaOrder.push('crop');assertTarget(target.element);
        const rect=target.element.getBoundingClientRect();canvas.width=Math.max(1,Math.round(rect.width));canvas.height=Math.max(1,Math.round(rect.height));
        ctx.fillStyle='#00a040';ctx.fillRect(0,0,canvas.width,canvas.height);window.croppedSize={width:canvas.width,height:canvas.height};
      };
      function assertTarget(el){if(!el?.matches('.vp3-email-capture-box')||!el.isConnected)throw Error('Wrong capture target');}
      const timer=setInterval(()=>{ctx.fillStyle=window.mediaOrder.includes('crop')?'#00a040':'#800080';ctx.fillRect(0,0,canvas.width,canvas.height);},30);
      track.stop=()=>{clearInterval(timer);window.stopped++;stop();};window.latestTrack=track;return stream;
    }}});
    const descriptor=Object.getOwnPropertyDescriptor(HTMLMediaElement.prototype,'srcObject');
    Object.defineProperty(HTMLMediaElement.prototype,'srcObject',{configurable:true,get:descriptor.get,set(value){if(value)window.mediaOrder.push('video');descriptor.set.call(this,value);}});
    const requestFrame=HTMLVideoElement.prototype.requestVideoFrameCallback;
    HTMLVideoElement.prototype.requestVideoFrameCallback=function(callback){
      const index=this.srcObject?.fixturePickerIndex;
      if(window.deferFrames&&Number.isInteger(index)){window.frameReleases[index]=()=>callback(performance.now(),{});return index+1;}
      return requestFrame.call(this,callback);
    };
  });
  for(const content of scripts)await page.addScriptTag({content});
  await page.evaluate(()=>{
    window.emailMessage={subject:'Camera launch <script>bad()</script>',from:'sender@example.test',body:'Camera launch December 12 at 10:00. Example Camera X2.',capture_source:'ab'.repeat(100),
      display:{version:1,html:'<style>body{font:18px/1.6 Arial;padding:8px}p{margin:0 0 28px}a{color:blue}</style><h1 style="font-size:22px">Camera launch</h1><p id="date">December 12 at 10:00</p><p id="product">Example Camera X2</p><p id="outside">Outside this selected area</p><a href="https://product.example.test/item">Open product details</a>',remote_images:0}};
    VP3GmailEmailDisplayV1.mount(document.getElementById('email'),window.emailMessage,{onLink:(event,url)=>{event.preventDefault();window.linkReceipts.push(url);}});
  });
  await page.frameLocator('iframe').locator('#date').waitFor();
  await page.waitForFunction(()=>{const f=document.querySelector('iframe');return f?.contentDocument?.body&&f.clientHeight>=f.contentDocument.body.scrollHeight;});
  await page.evaluate(()=>new Promise(resolve=>requestAnimationFrame(()=>requestAnimationFrame(resolve))));
  }
  await boot();
  return {page,errors,requests,highlightReads,records,saves,receipts,analysisFixture,pendingAnalyses,saveFixture,pendingSaves,reload:async()=>{await page.reload();await boot(false);}};
}
async function openReaderHistory(page){
  if(!await page.locator('.vp3-email-capture-dialog').isVisible())await page.getByRole('button',{name:'Email actions',exact:true}).click();
  await page.getByRole('button',{name:'Saved analyses',exact:true}).click();
}
async function dragRegion(page,selector='#date',{plain=false,reverse=false,screenshots=null}={}){
  const target=plain?page.locator(selector):page.frameLocator('iframe').locator(selector);
  await target.scrollIntoViewIfNeeded();const box=await target.boundingBox();assert.ok(box);
  const from={x:box.x+1,y:box.y+1},to={x:box.x+Math.min(box.width-2,330),y:box.y+box.height-1};
  const start=reverse?to:from,end=reverse?from:to,input=await page.context().newCDPSession(page);
  // Chromium's native input keeps these events trusted without Playwright's
  // drag-listener injection, whose timers cannot run in the scriptless email frame.
  await input.send('Input.dispatchMouseEvent',{type:'mouseMoved',x:start.x,y:start.y,buttons:0});
  await input.send('Input.dispatchMouseEvent',{type:'mousePressed',x:start.x,y:start.y,button:'left',buttons:1,clickCount:1});
  for(let i=1;i<=6;i++)await input.send('Input.dispatchMouseEvent',{type:'mouseMoved',x:start.x+(end.x-start.x)*i/6,y:start.y+(end.y-start.y)*i/6,button:'left',buttons:1});
  const live=page.locator('.vp3-email-capture-box:not([hidden])');assert.equal(await live.count(),1);
  const painted=await live.evaluate(el=>{const s=getComputedStyle(el),r=el.getBoundingClientRect();return {display:s.display,visibility:s.visibility,border:s.borderStyle,borderWidth:parseFloat(s.borderWidth),fill:s.backgroundColor,width:r.width,height:r.height};});
  assert.notEqual(painted.display,'none');assert.equal(painted.visibility,'visible');assert.notEqual(painted.border,'none');assert.ok(painted.borderWidth>=2&&painted.width>4&&painted.height>4);assert.ok(!['transparent','rgba(0, 0, 0, 0)'].includes(painted.fill),'Live drag region must have a visible fill');
  if(screenshots&&process.env.VP3_GMAIL_CAPTURE_SCREENSHOTS){await fs.mkdir(process.env.VP3_GMAIL_CAPTURE_SCREENSHOTS,{recursive:true});await page.screenshot({path:process.env.VP3_GMAIL_CAPTURE_SCREENSHOTS+'/'+screenshots+'-during.png',fullPage:true});}
  await input.send('Input.dispatchMouseEvent',{type:'mouseReleased',x:end.x,y:end.y,button:'left',buttons:0,clickCount:1});await input.detach();assert.equal(await live.count(),1);
  await page.getByRole('menu',{name:'Selected email actions'}).waitFor();
  if(screenshots&&process.env.VP3_GMAIL_CAPTURE_SCREENSHOTS)await page.screenshot({path:process.env.VP3_GMAIL_CAPTURE_SCREENSHOTS+'/'+screenshots+'-after.png',fullPage:true});
}
async function selectNativeText(page,selector,{plain=false}={}){
  const target=plain?page.locator(selector):page.frameLocator('iframe').locator(selector);
  await target.evaluate(el=>{const range=document.createRange();range.selectNodeContents(el);const selected=el.ownerDocument.getSelection();selected.removeAllRanges();selected.addRange(range);});
}
async function waitForSavedHighlights(page){
  // Resize and display changes replace these nodes. Read the current highlight's
  // visibility and paint in one browser turn, without retaining a detached node.
  const observed=await page.waitForFunction(()=>{
    const el=document.querySelector('.vp3-email-saved-highlight');if(!el?.isConnected)return false;
    const s=getComputedStyle(el),r=el.getBoundingClientRect();
    if(r.width<=0||r.height<=0||s.visibility!=='visible'||s.display==='none')return false;
    return {width:r.width,height:r.height,visibility:s.visibility,events:s.pointerEvents};
  });
  const paint=await observed.jsonValue();await observed.dispose();
  assert.ok(paint.width>0&&paint.height>0);assert.equal(paint.visibility,'visible');assert.equal(paint.events,'none');
}
async function annotationAllowed(page,allowed){
  await page.evaluate(allowed=>window.VP3SpecialistManagement={snapshot:()=>({state:{specialists:[{id:'annotation',allowed}]}})},allowed);
}
async function waitForPendingAnalysis(fixture){
  for(let attempt=0;attempt<100;attempt++){
    if(fixture.pendingAnalyses.length)return fixture.pendingAnalyses.shift();
    await fixture.page.waitForTimeout(20);
  }
  assert.fail('The chosen action did not prepare the selected capture.');
}
async function waitForPendingSave(fixture){
  for(let attempt=0;attempt<100;attempt++){
    if(fixture.pendingSaves.length)return fixture.pendingSaves.shift();
    await fixture.page.waitForTimeout(20);
  }
  assert.fail('The reviewed action did not submit its save.');
}
async function deliverResponse(page,pending){
  pending.release();await pending.done;await page.evaluate(()=>new Promise(resolve=>requestAnimationFrame(()=>requestAnimationFrame(resolve))));
}
async function openPhotoSelection(page){
  await page.frameLocator('iframe').locator('#date').evaluate(el=>{const img=document.createElement('img');img.id='actionPhoto';img.width=180;img.height=70;img.alt='Selected product photo';img.src='data:image/svg+xml,'+encodeURIComponent('<svg xmlns="http://www.w3.org/2000/svg" width="180" height="70"><rect width="180" height="70" fill="green"/></svg>');el.replaceWith(img);});
  await page.frameLocator('iframe').locator('#actionPhoto').click({button:'right'});await page.getByRole('menu',{name:'Selected email actions'}).waitFor();
}
try{
  const gestures=await setup(),gp=gestures.page;
  await check('ordinary email clicks and links preserve native behavior without starting a selection',async()=>{
    await gp.frameLocator('iframe').locator('#date').click();assert.equal(await gp.getByRole('menu').count(),0);assert.equal(await gp.locator('.vp3-email-capture-box:not([hidden])').count(),0);
    await gp.frameLocator('iframe').getByRole('link',{name:'Open product details'}).click();assert.deepEqual(await gp.evaluate(()=>linkReceipts),['https://product.example.test/item']);assert.equal(await gp.getByRole('menu').count(),0);assert.equal(gestures.requests.length,0);
  });
  await check('native highlighted text is captured by Email actions instead of the whole email',async()=>{
    await selectNativeText(gp,'#product');await gp.getByRole('button',{name:'Email actions',exact:true}).click();
    assert.equal(await gp.getByLabel('Selected email text',{exact:true}).inputValue(),'Example Camera X2');assert.equal(gestures.requests.length,0);await gp.getByRole('button',{name:'Close',exact:true}).click();
    await selectNativeText(gp,'#date');await gp.getByRole('button',{name:'Email actions',exact:true}).click();
    assert.equal(await gp.getByLabel('Selected email text',{exact:true}).inputValue(),'December 12 at 10:00');await gp.getByRole('button',{name:'Close',exact:true}).click();
  });
  await check('dragging a link shows the selected region without following the link',async()=>{
    const before=await gp.evaluate(()=>linkReceipts.length);await dragRegion(gp,'a');assert.equal(await gp.evaluate(()=>linkReceipts.length),before);assert.equal(await gp.evaluate(()=>popups.length),0);await gp.keyboard.press('Escape');
  });
  await check('a reverse drag selects only its bounded email text',async()=>{
    await dragRegion(gp,'#date',{reverse:true});await gp.getByRole('menuitem',{name:'Analyze text (uses AI)',exact:true}).focus();await gp.keyboard.press('Escape');
    await gp.getByRole('button',{name:'Email actions',exact:true}).click();assert.equal(await gp.getByLabel('Selected email text',{exact:true}).inputValue(),'December 12 at 10:00');await gp.getByRole('button',{name:'Close',exact:true}).click();
  });
  assert.deepEqual(gestures.errors,[]);await gp.close();
  const repeated=await setup(),rp=repeated.page;
  await check('repeated native text selections keep the anchor for the selected occurrence',async()=>{
    await rp.frameLocator('iframe').locator('#product').evaluate(el=>{const copy=el.cloneNode(true);copy.id='productRepeated';el.ownerDocument.querySelector('#outside').after(copy);});
    const saveOccurrence=async(selector,note)=>{await selectNativeText(rp,selector);await rp.getByRole('button',{name:'Email actions',exact:true}).click();await rp.getByRole('button',{name:'Save annotation',exact:true}).first().click();await rp.getByLabel('Annotation note (optional)',{exact:true}).fill(note);await rp.locator('.vp3-email-capture-dialog form').getByRole('button',{name:'Save annotation',exact:true}).click();await rp.getByText('Annotation saved.',{exact:true}).last().waitFor();await rp.getByRole('button',{name:'Back to email',exact:true}).click();return repeated.requests.filter(r=>r.action==='annotate').at(-1);};
    const first=await saveOccurrence('#product','First occurrence'),second=await saveOccurrence('#productRepeated','Second occurrence');
    assert.equal(first.text,second.text);assert.ok(second.anchor.text.start>first.anchor.text.start);assert.notDeepEqual(second.anchor.text,first.anchor.text);assert.equal(repeated.records.size,2);
    const selected=await rp.locator('.vp3-email-capture-box:not([hidden])').boundingBox(),target=await rp.frameLocator('iframe').locator('#productRepeated').boundingBox();assert.ok(selected.y>=target.y-2&&selected.y<=target.y+target.height);
  });
  assert.deepEqual(repeated.errors,[]);await rp.close();
  const cancelled=await setup(),cancelPage=cancelled.page;
  await check('Escape cancels an in-progress direct drag without leaving a stuck region',async()=>{
    const box=await cancelPage.frameLocator('iframe').locator('#date').boundingBox(),input=await cancelPage.context().newCDPSession(cancelPage);
    await input.send('Input.dispatchMouseEvent',{type:'mouseMoved',x:box.x+1,y:box.y+1,buttons:0});await input.send('Input.dispatchMouseEvent',{type:'mousePressed',x:box.x+1,y:box.y+1,button:'left',buttons:1,clickCount:1});await input.send('Input.dispatchMouseEvent',{type:'mouseMoved',x:box.x+200,y:box.y+box.height-1,button:'left',buttons:1});
    assert.equal(await cancelPage.locator('.vp3-email-capture-box:not([hidden])').count(),1);await cancelPage.keyboard.press('Escape');await input.send('Input.dispatchMouseEvent',{type:'mouseReleased',x:box.x+200,y:box.y+box.height-1,button:'left',buttons:0,clickCount:1});await input.detach();assert.equal(await cancelPage.getByRole('menu').count(),0);assert.equal(await cancelPage.locator('.vp3-email-capture-box:not([hidden])').count(),0);
    await dragRegion(cancelPage);await cancelPage.keyboard.press('Escape');assert.equal(cancelled.requests.length,0);
  });
  assert.deepEqual(cancelled.errors,[]);await cancelPage.close();
  const plainCapture=await setup(),plainPage=plainCapture.page;
  await check('plain text supports direct drag and a visible region without a Capture area mode',async()=>{
    await plainPage.getByRole('button',{name:'Plain text',exact:true}).click();await dragRegion(plainPage,'.vp3-gmail-email-plain p',{plain:true,screenshots:'capture-direct-plain'});
    await plainPage.keyboard.press('Escape');await plainPage.getByRole('button',{name:'Email actions',exact:true}).click();const value=await plainPage.getByLabel('Selected email text',{exact:true}).inputValue();assert.ok(value.length>0);assert.ok('Camera launch December 12 at 10:00. Example Camera X2.'.includes(value));assert.equal(plainCapture.requests.length,0);
  });
  assert.deepEqual(plainCapture.errors,[]);await plainPage.close();
  const touchCapture=await setup({width:390,height:844},false,{isMobile:true,hasTouch:true}),touchPage=touchCapture.page;
  await check('touch scrolling through a long email does not activate the direct mouse capture gesture',async()=>{
    await touchPage.frameLocator('iframe').locator('body').evaluate(body=>{for(let i=0;i<40;i++){const line=document.createElement('p');line.textContent='Email reading line '+i;body.append(line);}});
    await touchPage.waitForFunction(()=>document.querySelector('iframe').clientHeight>1500);
    const input=await touchPage.context().newCDPSession(touchPage);
    await input.send('Input.dispatchTouchEvent',{type:'touchStart',touchPoints:[{x:180,y:650}]});
    for(let y=600;y>=250;y-=50)await input.send('Input.dispatchTouchEvent',{type:'touchMove',touchPoints:[{x:180,y}]});
    await input.send('Input.dispatchTouchEvent',{type:'touchEnd',touchPoints:[]});await input.detach();
    await touchPage.waitForFunction(()=>scrollY>0);assert.equal(await touchPage.getByRole('menu').count(),0);assert.equal(await touchPage.locator('.vp3-email-capture-box:not([hidden])').count(),0);assert.equal(touchCapture.requests.length,0);assert.ok(await touchPage.evaluate(()=>document.documentElement.scrollWidth<=innerWidth));
  });
  assert.deepEqual(touchCapture.errors,[]);await touchPage.close();
  const annotations=await setup(),ap=annotations.page,note='Check this product later. <img src=x onerror="window.annotationExecuted=true">';
  await check('a manually saved annotation keeps its text, private note and source anchor without AI',async()=>{
    await ap.evaluate(()=>window.VP3SpecialistManagement={snapshot:()=>({state:{specialists:[{id:'annotation',allowed:false}]}})});
    await dragRegion(ap,'#product',{screenshots:'capture-direct-formatted'});await ap.getByRole('menuitem',{name:'Save annotation',exact:true}).click();
    assert.equal(await ap.getByRole('button',{name:'Analyze text (uses AI)',exact:true}).isDisabled(),true);
    assert.equal(await ap.getByLabel('Selected email text',{exact:true}).inputValue(),'Example Camera X2');await ap.getByLabel('Annotation note (optional)',{exact:true}).fill(note);
    await ap.locator('.vp3-email-capture-dialog form').getByRole('button',{name:'Save annotation',exact:true}).click();await ap.getByText('Annotation saved.',{exact:true}).last().waitFor();
    const saved=[...annotations.records.values()][0];assert.equal(saved.kind,'annotation');assert.equal(saved.state,'saved');assert.equal(saved.note,note);assert.equal(saved.selected_text,'Example Camera X2');assert.equal(saved.anchor.version,1);assert.equal(saved.anchor.text.exact,'Example Camera X2');assert.ok(saved.anchor.region.width>4);assert.equal(annotations.requests.filter(r=>r.action==='analyze').length,0);assert.equal(annotations.saves.size,0);
    assert.equal(await ap.evaluate(()=>window.annotationExecuted),undefined);assert.equal(await ap.getByLabel('Chat draft').inputValue(),'');
  });
  await check('reloading restores the saved email highlight and note without another analysis',async()=>{
    await annotations.reload();await waitForSavedHighlights(ap);await openReaderHistory(ap);await ap.getByRole('button',{name:'Reopen annotation',exact:true}).click();await ap.getByText('Saved annotation reopened.',{exact:true}).last().waitFor();
    assert.equal(await ap.getByLabel('Selected email text',{exact:true}).inputValue(),'Example Camera X2');assert.match(await ap.locator('.vp3-email-capture-dialog').innerText(),/Check this product later/);assert.equal(await ap.evaluate(()=>window.annotationExecuted),undefined);assert.equal(annotations.records.size,1);assert.equal(annotations.requests.filter(r=>r.action==='analyze').length,0);
    await ap.getByRole('button',{name:'Back to email',exact:true}).click();assert.equal(await ap.locator('.vp3-email-capture-box:not([hidden])').count(),1);await waitForSavedHighlights(ap);
  });
  await check('saved text highlights survive display changes and remain visible on a phone',async()=>{
    await ap.getByRole('button',{name:'Plain text',exact:true}).click();await waitForSavedHighlights(ap);await ap.getByRole('button',{name:'Formatted',exact:true}).click();await waitForSavedHighlights(ap);
    await ap.setViewportSize({width:390,height:844});await waitForSavedHighlights(ap);assert.ok(await ap.evaluate(()=>document.documentElement.scrollWidth<=innerWidth));
    await openReaderHistory(ap);const bounds=await ap.locator('.vp3-email-capture-dialog').boundingBox();assert.ok(bounds.x>=0&&bounds.x+bounds.width<=391);await ap.getByRole('button',{name:'Reopen annotation',exact:true}).click();await ap.getByText('Saved annotation reopened.',{exact:true}).last().waitFor();assert.match(await ap.locator('.vp3-email-capture-dialog').innerText(),/Check this product later/);
    if(process.env.VP3_GMAIL_CAPTURE_SCREENSHOTS)await ap.screenshot({path:process.env.VP3_GMAIL_CAPTURE_SCREENSHOTS+'/capture-saved-note-phone.png',fullPage:true});
    await ap.getByRole('button',{name:'Back to email',exact:true}).click();assert.equal(annotations.requests.filter(r=>r.action==='analyze').length,0);
  });
  await check('a highlight without a note retries one exact save and preserves a typed Chat draft',async()=>{
    await ap.getByLabel('Chat draft').fill('Keep this draft');await dragRegion(ap);await ap.getByRole('menuitem',{name:'Save annotation',exact:true}).click();assert.equal(await ap.getByLabel('Annotation note (optional)',{exact:true}).getAttribute('required'),null);
    await ap.evaluate(()=>window.loseAnnotationBody=true);await ap.locator('.vp3-email-capture-dialog form').getByRole('button',{name:'Save annotation',exact:true}).click();await ap.getByRole('button',{name:'Retry annotation',exact:true}).waitFor();const firstSave=annotations.requests.at(-1);
    await ap.getByRole('button',{name:'Retry annotation',exact:true}).click();await ap.getByText('Annotation saved.',{exact:true}).last().waitFor();assert.deepEqual(annotations.requests.at(-1),firstSave);assert.equal(annotations.records.size,2);assert.equal([...annotations.records.values()][1].note,'');assert.equal(await ap.getByLabel('Chat draft').inputValue(),'Keep this draft');assert.equal(annotations.requests.filter(r=>r.action==='analyze').length,0);
  });
  assert.deepEqual(annotations.errors,[]);await ap.close();
  const delayedHighlights=await setup(),dhp=delayedHighlights.page;
  delayedHighlights.records.set([...annotations.records.keys()][0],{...[...annotations.records.values()][0]});
  await check('a delayed highlight restoration cannot reveal saved material after switching Chats',async()=>{
    await dhp.evaluate(()=>window.deferHighlights=true);await dhp.getByRole('button',{name:'Plain text',exact:true}).click();await dhp.waitForFunction(()=>window.highlightsWaiting);
    await dhp.evaluate(()=>{dispatchEvent(new Event('stonefellow:chat-context-changing'));window.releaseHighlights=true;});await dhp.waitForTimeout(50);
    assert.equal(await dhp.locator('.vp3-email-saved-highlight,.vp3-email-capture-dialog,.vp3-email-capture-box').count(),0);assert.equal(delayedHighlights.requests.length,0);
  });
  assert.deepEqual(delayedHighlights.errors,[]);await dhp.close();
  const historyRace=await setup(),hrp=historyRace.page;
  await check('a background highlight read cannot replace the selected history view',async()=>{
    await hrp.evaluate(()=>window.deferHighlights=true);await hrp.getByRole('button',{name:'Plain text',exact:true}).click();await hrp.waitForFunction(()=>window.highlightsWaiting);
    await hrp.getByRole('button',{name:'Email actions',exact:true}).click();
    await hrp.getByRole('button',{name:'Saved analyses',exact:true}).click();await hrp.getByText('Saved analyses loaded. Choose one to reopen.',{exact:true}).last().waitFor();
    const response=hrp.waitForResponse(r=>r.request().method()==='POST'&&r.request().postDataJSON().action==='highlights');await hrp.evaluate(()=>window.releaseHighlights=true);await (await response).finished();await hrp.evaluate(()=>new Promise(resolve=>requestAnimationFrame(()=>requestAnimationFrame(resolve))));
    assert.equal(await hrp.locator('.vp3-email-capture-history').getByRole('heading',{name:'Recent analyses',exact:true}).count(),1);assert.equal(await hrp.locator('.vp3-email-capture-history').getByRole('heading',{name:'Saved annotations',exact:true}).count(),0);assert.equal(historyRace.requests.filter(r=>r.action!=='history').length,0);
  });
  assert.deepEqual(historyRace.errors,[]);await hrp.close();
  const {page,errors,requests,highlightReads,saves}=await setup();
  await check('the reader shows one button row on desktop and phone without duplicate history controls',async()=>{
    for(const width of [1100,390,320]){
      await page.setViewportSize({width,height:900});
      const bar=page.getByRole('group',{name:'Email display'});
      assert.doesNotMatch(await bar.innerText(),/Saved annotations|Recent analyses/);
      const centers=await bar.locator('button:visible').evaluateAll(items=>items.map(el=>{const r=el.getBoundingClientRect();return Math.round(r.y+r.height/2);}));
      assert.ok(centers.length>=3 && Math.max(...centers)-Math.min(...centers)<=1);
      assert.ok(await page.evaluate(()=>document.documentElement.scrollWidth<=innerWidth));
    }
    await page.setViewportSize({width:1100,height:900});
  });
  await check('opening email restores highlights with one read and does not request inference or external navigation',async()=>{assert.equal(await page.evaluate(()=>pickers.length+popups.length),0);assert.equal(requests.length,0);assert.equal(highlightReads.length,1);assert.equal(await page.getByRole('button',{name:'Capture area',exact:true}).count(),0);});
  await check('a trusted drag selects only visible text in the email region',async()=>{
    await annotationAllowed(page,false);
    await dragRegion(page);await page.getByRole('menuitem',{name:'Add to calendar',exact:true}).click();
    const text=await page.getByRole('textbox',{name:'Selected email text'}).inputValue();assert.match(text,/December 12 at 10:00/);assert.doesNotMatch(text,/Outside|Example Camera/);
    assert.equal(requests.length,0);assert.equal(await page.locator('.vp3-email-capture-dialog script').count(),0);
  });
  await check('text analysis sends the selected excerpt with its exact private scope',async()=>{
    await annotationAllowed(page,true);await page.getByLabel('Selected email text',{exact:true}).fill('December 12 at 10:00');
    await page.getByRole('button',{name:'Analyze text (uses AI)',exact:true}).click();await page.getByText('Analysis ready. Review the details before saving an action.',{exact:true}).last().waitFor();
    const r=requests.find(r=>r.action==='analyze');assert.equal(r.mode,'text');assert.equal(r.image,'');assert.match(r.text,/December 12/);assert.doesNotMatch(r.text,/Outside/);
    if(process.env.VP3_GMAIL_CAPTURE_SCREENSHOTS){await fs.mkdir(process.env.VP3_GMAIL_CAPTURE_SCREENSHOTS,{recursive:true});await page.screenshot({path:process.env.VP3_GMAIL_CAPTURE_SCREENSHOTS+'/capture-desktop.png',fullPage:true});}
  });
  await check('calendar suggestions are editable and saved only by the explicit form',async()=>{
    assert.equal(saves.size,0);await page.getByRole('button',{name:'Add to calendar',exact:true}).click();
    assert.equal(await page.getByLabel('Date',{exact:true}).inputValue(),'2026-12-12');
    await page.getByLabel('Title',{exact:true}).fill('Reviewed camera launch');await page.getByRole('button',{name:'Save calendar event',exact:true}).click();
    await page.getByText('Calendar event saved.',{exact:true}).waitFor();assert.equal(saves.size,1);assert.equal(requests.at(-1).fields.title,'Reviewed camera launch');
  });
  await check('a lost save acknowledgement retries the same reviewed fields',async()=>{
    await page.getByRole('button',{name:'Set reminder',exact:true}).click();await page.getByLabel('Remind me at',{exact:true}).fill('2026-12-11T10:00');
    await page.evaluate(()=>window.loseSaveBody=true);await page.getByRole('button',{name:'Save reminder',exact:true}).click();await page.getByRole('button',{name:'Retry save',exact:true}).waitFor();
    const original=requests.filter(request=>request.action==='reminder').at(-1);assert.equal(await page.getByLabel('Suggested date',{exact:true}).isDisabled(),true);await page.getByRole('button',{name:'Retry save',exact:true}).click();await page.getByText('Reminder saved.',{exact:true}).waitFor();assert.deepEqual(requests.at(-1),original);assert.equal(saves.size,2);
  });
  await check('multiple dates can be selected without silently saving another event',async()=>{
    await page.getByRole('button',{name:'Add to calendar',exact:true}).click();await page.getByLabel('Suggested date',{exact:true}).selectOption('1');
    assert.equal(await page.getByLabel('Title',{exact:true}).inputValue(),'Offer deadline');assert.equal(await page.getByLabel('Date',{exact:true}).inputValue(),'2026-12-14');assert.equal(await page.getByLabel('Start time',{exact:true}).inputValue(),'16:00');assert.equal(saves.size,2);
  });
  await check('native link receipt behavior survives capture controls',async()=>{
    await page.getByRole('button',{name:'Close',exact:true}).click();await page.frameLocator('iframe').getByRole('link',{name:'Open product details'}).click();assert.deepEqual(await page.evaluate(()=>linkReceipts),['https://product.example.test/item']);
  });
  await check('right-click and keyboard actions use selected text',async()=>{
    await page.frameLocator('iframe').locator('#product').evaluate(el=>{const range=document.createRange();range.selectNodeContents(el);const s=getSelection();s.removeAllRanges();s.addRange(range);});
    await page.frameLocator('iframe').locator('#product').click({button:'right'});const menu=page.getByRole('menu');await menu.waitFor();
    assert.equal(await page.evaluate(()=>document.activeElement.dataset.emailCaptureAction),'research');
    await page.keyboard.press('End');assert.equal(await page.evaluate(()=>document.activeElement.dataset.emailCaptureAction),await menu.getByRole('menuitem').last().getAttribute('data-email-capture-action'));
    await page.keyboard.press('Home');assert.equal(await page.evaluate(()=>document.activeElement.dataset.emailCaptureAction),'research');
    await page.keyboard.press('ArrowDown');assert.equal(await page.evaluate(()=>document.activeElement.dataset.emailCaptureAction),'amazon');
    await page.keyboard.press('Escape');assert.equal(await page.getByRole('menu').count(),0);
  });
  await check('research preserves an existing draft and stages only the reviewed search phrase',async()=>{
    await page.getByRole('button',{name:'Email actions',exact:true}).click();await page.getByRole('button',{name:'Research product in Chat',exact:true}).click();
    await page.getByLabel('Search phrase',{exact:true}).fill('Example Camera X2');await page.evaluate(()=>document.getElementById('chatInput').value='Keep my draft');
    await page.getByRole('button',{name:'Prepare in Chat',exact:true}).click();await page.getByText('Finish the current Chat turn or save your typed draft, then try again.',{exact:true}).waitFor();assert.equal(await page.getByLabel('Chat draft').inputValue(),'Keep my draft');
    await page.evaluate(()=>document.getElementById('chatInput').value='');await page.getByRole('button',{name:'Prepare in Chat',exact:true}).click();await page.waitForFunction(()=>document.getElementById('chatInput').value==='/research Example Camera X2');assert.equal(await page.getByLabel('Chat draft').inputValue(),'/research Example Camera X2');await page.locator('.vp3-email-capture-dialog').waitFor({state:'hidden'});
  });
  await check('Amazon search requires its explicit reviewed action',async()=>{
    await page.getByRole('button',{name:'Email actions',exact:true}).click();await page.getByRole('button',{name:'Search Amazon',exact:true}).click();await page.getByLabel('Search phrase',{exact:true}).fill('Example Camera X2');
    await page.locator('.vp3-email-capture-dialog form').getByRole('button',{name:'Search Amazon',exact:true}).click();await page.getByText('Amazon search opened. The search is recorded with this email capture in Chat.',{exact:true}).waitFor();const result=await page.evaluate(()=>({url:popups.at(-1)[0],opener:searchWindows.at(-1).opener,referrer:searchWindows.at(-1).document.querySelector('meta[name="referrer"]').content}));assert.equal(result.url,'https://www.amazon.com/s?k=Example+Camera+X2');assert.equal(result.opener,null);assert.equal(result.referrer,'no-referrer');
    await page.getByRole('button',{name:'Close',exact:true}).click();
  });
  await check('Snap uses a trusted current-tab picker and stops after a cropped JPEG',async()=>{
    await dragRegion(page);await page.getByRole('menuitem',{name:'Snap photo',exact:true}).click();await page.getByAltText('Captured email area').waitFor();
    assert.equal(await page.evaluate(()=>pickers.at(-1).gesture),true);assert.equal(await page.evaluate(()=>pickers.at(-1).options.audio),false);
    assert.deepEqual(await page.evaluate(()=>mediaOrder.slice(-2)),['crop','video']);assert.ok(await page.evaluate(()=>stopped>=1));
    const pixel=await page.getByAltText('Captured email area').evaluate(async img=>{await img.decode();const c=document.createElement('canvas');c.width=c.height=1;c.getContext('2d').drawImage(img,0,0,1,1);return [...c.getContext('2d').getImageData(0,0,1,1).data];});assert.ok(pixel[1]>120&&pixel[0]<30,'Full uncropped purple frame must never enter the photo.');
  });
  await check('photo analysis sends only bounded JPEG pixels and no source URLs',async()=>{
    await page.getByRole('button',{name:'Analyze photo (uses AI)',exact:true}).click();await page.getByText('Analysis ready. Review the details before saving an action.',{exact:true}).last().waitFor();
    const r=requests.at(-1);assert.equal(r.mode,'photo');assert.match(r.image,/^data:image\/jpeg;base64,/);assert.ok(r.image.length<420000);assert.equal('url' in r,false);
  });
  await check('lost analysis body recovers the saved attempt without another inference',async()=>{
    await page.evaluate(()=>window.loseAnalysisBody=true);const before=requests.filter(r=>r.action==='analyze').length;
    await page.getByRole('button',{name:'Analyze text (uses AI)',exact:true}).click();await page.waitForFunction(()=>document.querySelector('.vp3-email-capture-notice')?.textContent.startsWith('Analysis ready'));
    assert.equal(requests.filter(r=>r.action==='analyze').length,before+1);assert.equal(requests.at(-1).action,'get');
  });
  await check('private results and capture controls are removed on Chat change',async()=>{
    await page.getByRole('textbox',{name:'Selected email text'}).fill('');assert.equal(await page.getByRole('button',{name:'Analyze text (uses AI)',exact:true}).isDisabled(),true);
    const before=requests.length;await page.getByRole('textbox',{name:'Selected email text'}).fill('Reviewed excerpt');assert.equal(await page.getByRole('button',{name:'Analyze text (uses AI)',exact:true}).isEnabled(),true);assert.equal(requests.length,before);
    await page.evaluate(()=>{cfg.conversation_id=12;dispatchEvent(new Event('stonefellow:chat-context-changing'));});assert.equal(await page.locator('.vp3-email-capture-dialog,.vp3-email-capture-menu,.vp3-email-capture-box').count(),0);assert.equal(await page.locator('iframe').count(),0);
  });
  assert.deepEqual(errors,[]);await page.close();
  const mobile=await setup({width:390,height:844});
  await check('phone layout provides a visible Actions button and fits its dialog',async()=>{
    await mobile.page.getByRole('button',{name:'Email actions',exact:true}).click();const rect=await mobile.page.locator('.vp3-email-capture-dialog').boundingBox();assert.ok(rect.x>=0&&rect.x+rect.width<=391);assert.ok(await mobile.page.evaluate(()=>document.documentElement.scrollWidth<=innerWidth));
    if(process.env.VP3_GMAIL_CAPTURE_SCREENSHOTS)await mobile.page.screenshot({path:process.env.VP3_GMAIL_CAPTURE_SCREENSHOTS+'/capture-phone.png',fullPage:true});
    await mobile.page.getByRole('button',{name:'Close',exact:true}).click();await mobile.page.getByRole('button',{name:'Plain text',exact:true}).click();await mobile.page.getByRole('button',{name:'Email actions',exact:true}).click();assert.match(await mobile.page.getByRole('textbox',{name:'Selected email text'}).inputValue(),/Camera launch/);
  });
  assert.deepEqual(mobile.errors,[]);await mobile.page.close();
  const late=await setup();
  await check('a late picker grant after closing the source releases every track',async()=>{
    await late.page.evaluate(()=>window.deferPicker=true);await dragRegion(late.page);await late.page.getByRole('menuitem',{name:'Snap photo',exact:true}).click();await late.page.waitForFunction(()=>typeof releasePicker==='function');
    await late.page.evaluate(()=>{dispatchEvent(new Event('stonefellow:chat-context-changing'));releasePicker();});await late.page.waitForFunction(()=>window.latestTrack?.readyState==='ended');assert.equal(late.requests.length,0);assert.equal(await late.page.locator('.vp3-email-capture-dialog').count(),0);
  });
  assert.deepEqual(late.errors,[]);await late.page.close();
  const snapRace=await setup(),srp=snapRace.page;
  await check('an older capture finishing after resize cannot stop or reopen the newer capture',async()=>{
    await srp.evaluate(()=>window.deferFrames=true);await dragRegion(srp);await srp.getByRole('menuitem',{name:'Snap photo',exact:true}).click();await srp.waitForFunction(()=>typeof frameReleases[0]==='function');
    await srp.setViewportSize({width:1000,height:900});await srp.waitForFunction(()=>captureTracks[0].readyState==='ended'&&!document.querySelector('.vp3-email-capture-host').hasAttribute('data-vp3-capturing-photo'));
    await dragRegion(srp);await srp.getByRole('menuitem',{name:'Snap photo',exact:true}).click();await srp.waitForFunction(()=>typeof frameReleases[1]==='function');assert.equal(await srp.evaluate(()=>captureTracks[1].readyState),'live');
    await srp.evaluate(()=>frameReleases[0]());await srp.evaluate(()=>new Promise(resolve=>requestAnimationFrame(()=>requestAnimationFrame(resolve))));
    assert.equal(await srp.evaluate(()=>captureTracks[1].readyState),'live');assert.equal(await srp.getByRole('button',{name:'Email actions',exact:true}).isDisabled(),true);assert.equal(await srp.locator('.vp3-email-capture-dialog[open]').count(),0);assert.equal(await srp.locator('[data-vp3-capturing-photo]').count(),1);
    await srp.evaluate(()=>frameReleases[1]());await srp.getByAltText('Captured email area').waitFor();await srp.waitForFunction(()=>captureTracks[1].readyState==='ended');assert.equal(await srp.getByRole('button',{name:'Analyze photo (uses AI)',exact:true}).isEnabled(),true);assert.equal(snapRace.requests.length,0);
  });
  assert.deepEqual(snapRace.errors,[]);await srp.close();
  const wrong=await setup();
  await check('a non-tab share is rejected and stopped without photo inference',async()=>{
    await wrong.page.evaluate(()=>window.wrongSurface=true);await dragRegion(wrong.page);await wrong.page.getByRole('menuitem',{name:'Snap photo',exact:true}).click();
    await wrong.page.getByText('Choose this VP3 browser tab to capture the email area.',{exact:true}).last().waitFor();assert.equal(await wrong.page.evaluate(()=>latestTrack.readyState),'ended');assert.equal(wrong.requests.length,0);
  });
  await check('a cancelled picker leaves text actions available',async()=>{
    await wrong.page.getByRole('button',{name:'Close',exact:true}).click();await wrong.page.evaluate(()=>{window.wrongSurface=false;window.rejectPicker=true;});await dragRegion(wrong.page);await wrong.page.getByRole('menuitem',{name:'Snap photo',exact:true}).click();
    await wrong.page.getByText('Photo capture was cancelled.',{exact:true}).last().waitFor();assert.equal(await wrong.page.getByRole('button',{name:'Analyze text (uses AI)',exact:true}).isEnabled(),true);assert.equal(wrong.requests.length,0);
  });
  assert.deepEqual(wrong.errors,[]);await wrong.page.close();
  const hidden=await setup();
  await check('closing and reopening a reader restores fresh controls without the old selection',async()=>{
    await dragRegion(hidden.page);await hidden.page.keyboard.press('Escape');await hidden.page.evaluate(()=>document.getElementById('email').hidden=true);await hidden.page.waitForFunction(()=>document.querySelectorAll('.vp3-email-capture-box').length===0);
    await hidden.page.evaluate(()=>document.getElementById('email').hidden=false);await hidden.page.getByRole('button',{name:'Email actions',exact:true}).waitFor();assert.equal(await hidden.page.locator('.vp3-email-capture-box:not([hidden])').count(),0);
  });
  await check('revoked email access scrubs saved analysis and disables the old reader tools',async()=>{
    await hidden.page.getByRole('button',{name:'Email actions',exact:true}).click();await hidden.page.evaluate(()=>window.denyStatus=409);await hidden.page.getByRole('button',{name:'Analyze text (uses AI)',exact:true}).click();
    await hidden.page.getByText('Email access changed. Reopen the original email.',{exact:true}).waitFor();assert.equal(await hidden.page.locator('.vp3-email-capture-dialog,.vp3-email-capture-box').count(),0);assert.equal(await hidden.page.getByRole('button',{name:'Email actions',exact:true}).count(),0);
  });
  assert.deepEqual(hidden.errors,[]);await hidden.page.close();
  const sourceClosed=await setup({width:1100,height:900},true);
  await check('closing the original email fences a pending sharing grant',async()=>{
    await sourceClosed.page.evaluate(()=>window.deferPicker=true);await dragRegion(sourceClosed.page);await sourceClosed.page.getByRole('menuitem',{name:'Snap photo',exact:true}).click();await sourceClosed.page.waitForFunction(()=>typeof releasePicker==='function');
    await sourceClosed.page.getByRole('button',{name:'Close original email',exact:true}).click();await sourceClosed.page.evaluate(()=>releasePicker());await sourceClosed.page.waitForFunction(()=>window.latestTrack?.readyState==='ended');assert.equal(await sourceClosed.page.locator('.vp3-email-capture-dialog').count(),0);assert.equal(sourceClosed.requests.length,0);
  });
  assert.deepEqual(sourceClosed.errors,[]);await sourceClosed.page.close();
  const history=await setup();const hp=history.page;
  await check('saved text analysis survives a full page reload without another model request',async()=>{
    await hp.getByRole('button',{name:'Email actions',exact:true}).click();await hp.getByRole('button',{name:'Analyze text (uses AI)',exact:true}).click();await hp.getByText('Analysis ready. Review the details before saving an action.',{exact:true}).last().waitFor();
    const original=await hp.getByLabel('Selected email text',{exact:true}).inputValue();assert.equal(history.requests.filter(r=>r.action==='analyze').length,1);
    await history.reload();await openReaderHistory(hp);await hp.getByRole('button',{name:'Reopen analysis',exact:true}).click();
    await hp.getByText('Saved analysis reopened.',{exact:true}).last().waitFor();assert.equal(await hp.getByLabel('Selected email text',{exact:true}).inputValue(),original);assert.equal(history.requests.filter(r=>r.action==='analyze').length,1);assert.match(await hp.locator('.vp3-email-capture-result').innerText(),/Camera launch/);
  });
  await check('restored analysis links a real saved calendar action and recovers it after reload',async()=>{
    await hp.getByRole('button',{name:'Add to calendar',exact:true}).click();await hp.getByRole('button',{name:'Save calendar event',exact:true}).click();await hp.getByText('Calendar event saved.',{exact:true}).waitFor();
    assert.equal(history.requests.at(-1).capture_id,[...history.records.keys()][0]);assert.match(await hp.getByRole('link',{name:'Open calendar event',exact:true}).getAttribute('href'),/calendar-event\.php\?id=1$/);
    await history.reload();await openReaderHistory(hp);await hp.getByRole('button',{name:'Reopen analysis',exact:true}).click();await hp.getByRole('link',{name:'Open calendar event',exact:true}).waitFor();assert.equal(history.saves.size,1);assert.equal(history.requests.filter(r=>r.action==='analyze').length,1);
  });
  await check('task handoff reviews notes, preserves the Chat draft and retries one exact save',async()=>{
    await hp.evaluate(()=>document.getElementById('chatInput').value='Keep my typed draft');await hp.getByRole('button',{name:'Save as task',exact:true}).click();assert.equal(history.saves.size,1);
    await hp.getByLabel('Task title',{exact:true}).fill('Reviewed camera task');await hp.getByLabel('Task notes (optional)',{exact:true}).fill('Follow up with the sender.');await hp.evaluate(()=>window.loseSaveBody=true);
    await hp.getByRole('button',{name:'Save task',exact:true}).click();await hp.getByRole('button',{name:'Retry save',exact:true}).click();await hp.getByText('Task saved.',{exact:true}).waitFor();assert.equal(history.saves.size,2);assert.equal(await hp.getByLabel('Chat draft').inputValue(),'Keep my typed draft');
    await hp.getByText('View saved task',{exact:true}).click();assert.match(await hp.locator('.vp3-email-capture-completed').innerText(),/Follow up with the sender/);
  });
  await check('Chat handoff sends only the reviewed finding without overwriting a typed draft',async()=>{
    await hp.getByRole('button',{name:'Send finding to Chat',exact:true}).click();await hp.getByLabel('Finding to share',{exact:true}).fill('Owner-reviewed finding <script>bad()</script>');
    await hp.getByRole('button',{name:'Send to Chat',exact:true}).click();await hp.getByText('Finding sent to Chat.',{exact:true}).waitFor();assert.equal(history.saves.size,3);assert.equal(history.requests.at(-1).fields.message,'Owner-reviewed finding <script>bad()</script>');assert.equal(await hp.getByLabel('Chat draft').inputValue(),'Keep my typed draft');assert.equal(history.requests.filter(r=>r.action==='analyze').length,1);assert.equal(await hp.locator('.vp3-email-capture-completed script').count(),0);
    if(process.env.VP3_GMAIL_CAPTURE_SCREENSHOTS)await hp.screenshot({path:process.env.VP3_GMAIL_CAPTURE_SCREENSHOTS+'/capture-history-desktop.png',fullPage:true});
  });
  await check('saved analyses paginate without another inference or duplicate history rows',async()=>{
    await hp.getByRole('button',{name:'Close',exact:true}).click();const template=[...history.records.values()][0];
    for(let i=1;i<13;i++){const id=i.toString(16).padStart(32,'0');history.records.set(id,{...template,id,actions:[]});}
    await openReaderHistory(hp);await hp.getByRole('button',{name:'More analyses',exact:true}).click();await hp.waitForFunction(()=>document.querySelectorAll('.vp3-email-capture-history-item').length===13);assert.equal(await hp.getByRole('button',{name:'Reopen analysis',exact:true}).count(),13);assert.equal(history.requests.filter(r=>r.action==='analyze').length,1);
  });
  await check('history and saved actions fit a phone-sized viewport',async()=>{
    await hp.setViewportSize({width:390,height:844});await hp.evaluate(()=>new Promise(resolve=>requestAnimationFrame(()=>requestAnimationFrame(resolve))));assert.ok(await hp.evaluate(()=>document.documentElement.scrollWidth<=innerWidth));const box=await hp.locator('.vp3-email-capture-dialog').boundingBox();assert.ok(box.x>=0&&box.x+box.width<=391);
    if(process.env.VP3_GMAIL_CAPTURE_SCREENSHOTS)await hp.screenshot({path:process.env.VP3_GMAIL_CAPTURE_SCREENSHOTS+'/capture-history-phone.png',fullPage:true});
  });
  assert.deepEqual(history.errors,[]);await hp.close();
  const stopped=await setup(),stoppedId='d'.repeat(32);stopped.records.set(stoppedId,{id:stoppedId,state:'failed',reason:'invalid_response',mode:'text',selected_text:'Saved excerpt',created_at:new Date().toISOString(),received_response_retained:true,received_text:'<script>received response</script>',result:null,actions:[]});
  await check('failed received output is recoverable from history as plain text',async()=>{
    await openReaderHistory(stopped.page);await stopped.page.getByRole('button',{name:'Reopen analysis',exact:true}).click();await stopped.page.getByText('Received analysis',{exact:true}).click();assert.equal(await stopped.page.locator('.vp3-email-capture-result pre').innerText(),'<script>received response</script>');assert.equal(await stopped.page.locator('.vp3-email-capture-result script').count(),0);assert.equal(stopped.requests.filter(r=>r.action==='analyze').length,0);
  });
  assert.deepEqual(stopped.errors,[]);await stopped.page.close();
  const pending=await setup(),pendingId='e'.repeat(32);pending.records.set(pendingId,{id:pendingId,state:'dispatched',reason:null,mode:'text',selected_text:'Pending saved excerpt',created_at:new Date().toISOString(),received_response_retained:false,received_text:'',result:analysis,actions:[],finishOnPoll:true,gets:0});
  await check('reopening an in-flight attempt polls its saved identity and leaves controls usable',async()=>{
    await openReaderHistory(pending.page);await pending.page.getByRole('button',{name:'Reopen analysis',exact:true}).click();await pending.page.getByText('Analysis ready. Review the details before saving an action.',{exact:true}).last().waitFor();assert.equal(pending.requests.filter(r=>r.action==='analyze').length,0);assert.equal(pending.requests.filter(r=>r.action==='get').length,2);
    await pending.page.getByRole('button',{name:'Analyze text (uses AI)',exact:true}).click();await pending.page.waitForFunction(()=>!document.querySelector('[data-email-capture-action="text"]').disabled);assert.equal(pending.requests.filter(r=>r.action==='analyze').length,1);
  });
  assert.deepEqual(pending.errors,[]);await pending.page.close();
  const photoHistory=await setup();
  await check('saved photo analysis reopens without retaining screenshot pixels or restarting sharing',async()=>{
    await dragRegion(photoHistory.page);await photoHistory.page.getByRole('menuitem',{name:'Snap photo',exact:true}).click();await photoHistory.page.getByAltText('Captured email area').waitFor();await photoHistory.page.getByRole('button',{name:'Analyze photo (uses AI)',exact:true}).click();await photoHistory.page.getByText('Analysis ready. Review the details before saving an action.',{exact:true}).last().waitFor();
    await photoHistory.reload();await openReaderHistory(photoHistory.page);await photoHistory.page.getByRole('button',{name:'Reopen analysis',exact:true}).click();await photoHistory.page.getByText('Saved analysis reopened.',{exact:true}).last().waitFor();assert.equal(await photoHistory.page.getByAltText('Captured email area').getAttribute('src'),null);assert.equal(await photoHistory.page.getByRole('button',{name:'Analyze photo (uses AI)',exact:true}).isDisabled(),true);assert.equal(await photoHistory.page.evaluate(()=>pickers.length),0);assert.equal(photoHistory.requests.filter(r=>r.action==='analyze').length,1);
  });
  assert.deepEqual(photoHistory.errors,[]);await photoHistory.page.close();
  const lateHistory=await setup();
  await check('late history delivery cannot restore private results after a Chat change',async()=>{
    await lateHistory.page.evaluate(()=>window.deferHistory=true);await openReaderHistory(lateHistory.page);await lateHistory.page.waitForFunction(()=>window.historyWaiting);
    await lateHistory.page.evaluate(()=>{dispatchEvent(new Event('stonefellow:chat-context-changing'));window.releaseHistory=true;});await lateHistory.page.waitForTimeout(50);assert.equal(await lateHistory.page.locator('.vp3-email-capture-dialog,.vp3-email-capture-history').count(),0);assert.equal(lateHistory.requests.filter(r=>r.action==='analyze').length,0);
  });
  assert.deepEqual(lateHistory.errors,[]);await lateHistory.page.close();
  const prepared=await setup(),pf=prepared.page;
  prepared.analysisFixture.defer=true;
  prepared.analysisFixture.result={...analysis,dates:analysis.dates.map((date,i)=>({...date,location:i?'':'Main studio'}))};
  await check('choosing calendar focuses an editable form and prepares only the selected capture',async()=>{
    await dragRegion(pf);await pf.getByRole('menuitem',{name:'Add to calendar',exact:true}).click();const pending=await waitForPendingAnalysis(prepared);
    assert.equal(await pf.getByLabel('Title',{exact:true}).isEditable(),true);assert.equal(await pf.getByLabel('Date',{exact:true}).isEditable(),true);
    assert.equal(await pf.getByRole('button',{name:'Save calendar event',exact:true}).isDisabled(),true);
    assert.equal(await pf.getByLabel('Date',{exact:true}).evaluate(el=>el===document.activeElement),true);
    const bounds=await pf.getByLabel('Date',{exact:true}).boundingBox();assert.ok(bounds.y>=0&&bounds.y+bounds.height<=900,'The chosen action must be in the visible viewport.');
    await pf.getByLabel('Title',{exact:true}).fill('Owner chosen launch');await pf.getByLabel('Time zone',{exact:true}).fill('Europe/London');await pf.getByLabel('Notes (optional)',{exact:true}).fill('My edited event note.');
    await deliverResponse(pf,pending);await pf.waitForFunction(()=>document.querySelector('input[name="date"]')?.value==='2026-12-12');
    assert.equal(await pf.getByLabel('Title',{exact:true}).inputValue(),'Owner chosen launch');assert.equal(await pf.getByLabel('Time zone',{exact:true}).inputValue(),'Europe/London');assert.equal(await pf.getByLabel('Notes (optional)',{exact:true}).inputValue(),'My edited event note.');
    assert.equal(await pf.getByLabel('Start time',{exact:true}).inputValue(),'10:00');assert.equal(await pf.getByLabel('Location (optional)',{exact:true}).inputValue(),'Main studio');
    assert.equal(prepared.requests.filter(r=>r.action==='analyze').length,1);assert.equal(prepared.requests[0].text,'December 12 at 10:00');assert.equal(prepared.requests[0].mode,'text');assert.equal(prepared.requests[0].image,'');assert.equal(prepared.saves.size,0);
    await pf.getByRole('button',{name:'Save calendar event',exact:true}).click();await pf.getByText('Calendar event saved.',{exact:true}).waitFor();assert.equal(prepared.saves.size,1);assert.equal(prepared.requests.at(-1).fields.notes,'My edited event note.');
  });
  await check('a prepared result fills another destination without another analysis or automatic save',async()=>{
    await pf.getByRole('button',{name:'Set reminder',exact:true}).click();assert.equal(await pf.getByLabel('Remind me at',{exact:true}).inputValue(),'2026-12-12T10:00');
    assert.match(await pf.getByLabel('Notes (optional)',{exact:true}).inputValue(),/Review the date/);assert.equal(await pf.getByLabel('Title',{exact:true}).isEditable(),true);
    assert.equal(prepared.requests.filter(r=>r.action==='analyze').length,1);assert.equal(prepared.saves.size,1);
    if(process.env.VP3_GMAIL_PREFILL_SCREENSHOTS){await fs.mkdir(process.env.VP3_GMAIL_PREFILL_SCREENSHOTS,{recursive:true});await pf.screenshot({path:process.env.VP3_GMAIL_PREFILL_SCREENSHOTS+'/prefilled-reminder-desktop.png',fullPage:true});}
  });
  await check('choosing a different suggested date updates edited schedule fields while preserving the owner title and note',async()=>{
    await pf.getByRole('button',{name:'Add to calendar',exact:true}).click();await pf.getByLabel('Title',{exact:true}).fill('My title for the selected event');await pf.getByLabel('Notes (optional)',{exact:true}).fill('Keep my custom event note.');
    await pf.getByLabel('Date',{exact:true}).fill('2026-12-16');await pf.getByLabel('Start time',{exact:true}).fill('08:15');await pf.getByLabel('Time zone',{exact:true}).fill('UTC');await pf.getByLabel('Location (optional)',{exact:true}).fill('An earlier location');await pf.getByLabel('Suggested date',{exact:true}).selectOption('1');
    assert.equal(await pf.getByLabel('Date',{exact:true}).inputValue(),'2026-12-14');assert.equal(await pf.getByLabel('Start time',{exact:true}).inputValue(),'16:00');assert.equal(await pf.getByLabel('Time zone',{exact:true}).inputValue(),'America/Phoenix');assert.equal(await pf.getByLabel('Location (optional)',{exact:true}).inputValue(),'');assert.equal(await pf.getByLabel('End date',{exact:true}).inputValue(),'');
    assert.equal(await pf.getByLabel('Title',{exact:true}).inputValue(),'My title for the selected event');assert.equal(await pf.getByLabel('Notes (optional)',{exact:true}).inputValue(),'Keep my custom event note.');assert.equal(prepared.requests.filter(r=>r.action==='analyze').length,1);assert.equal(prepared.saves.size,1);
  });
  await check('the populated action form fits a phone viewport and keeps its fields visible',async()=>{
    await pf.setViewportSize({width:390,height:844});await pf.getByRole('button',{name:'Add to calendar',exact:true}).click();
    assert.ok(await pf.evaluate(()=>document.documentElement.scrollWidth<=innerWidth));const bounds=await pf.locator('.vp3-email-capture-dialog').boundingBox();assert.ok(bounds.x>=0&&bounds.x+bounds.width<=391);
    const active=await pf.evaluate(()=>{const el=document.activeElement,r=el.getBoundingClientRect(),hit=document.elementFromPoint(r.left+r.width/2,r.top+r.height/2);return {inside:Boolean(el.closest('.vp3-email-capture-dialog form')),top:r.top,bottom:r.bottom,unobscured:hit===el||el.contains(hit)};});assert.ok(active.inside&&active.top>=0&&active.bottom<=844&&active.unobscured,'The focused field must be visible below the sticky dialog header.');
    assert.equal(await pf.getByLabel('Date',{exact:true}).inputValue(),'2026-12-12');assert.equal(prepared.requests.filter(r=>r.action==='analyze').length,1);
    if(process.env.VP3_GMAIL_PREFILL_SCREENSHOTS)await pf.screenshot({path:process.env.VP3_GMAIL_PREFILL_SCREENSHOTS+'/prefilled-calendar-phone.png',fullPage:true});
  });
  assert.deepEqual(prepared.errors,[]);await pf.close();
  const sharedPreparation=await setup(),shp=sharedPreparation.page;sharedPreparation.analysisFixture.defer=true;
  await check('switching Calendar to Reminder shares the in-flight analysis and preserves the new form edits',async()=>{
    await dragRegion(shp);await shp.getByRole('menuitem',{name:'Add to calendar',exact:true}).click();const pending=await waitForPendingAnalysis(sharedPreparation);
    await shp.getByRole('button',{name:'Set reminder',exact:true}).click();await shp.getByLabel('Title',{exact:true}).fill('My follow-up reminder');await shp.getByLabel('Notes (optional)',{exact:true}).fill('Use the reminder destination.');
    await deliverResponse(shp,pending);await shp.waitForFunction(()=>document.querySelector('input[name="start_local"]')?.value==='2026-12-12T10:00');
    assert.equal(await shp.getByLabel('Title',{exact:true}).inputValue(),'My follow-up reminder');assert.equal(await shp.getByLabel('Notes (optional)',{exact:true}).inputValue(),'Use the reminder destination.');assert.equal(await shp.getByLabel('Date',{exact:true}).count(),0);
    assert.equal(sharedPreparation.requests.filter(r=>r.action==='analyze').length,1);assert.equal(sharedPreparation.saves.size,0);assert.equal(await shp.getByRole('button',{name:'Save reminder',exact:true}).isEnabled(),true);
  });
  assert.deepEqual(sharedPreparation.errors,[]);await shp.close();
  const manualPreparation=await setup(),mp=manualPreparation.page;manualPreparation.analysisFixture.defer=true;
  await check('using current details freezes a reviewed retry while a late preparation completes',async()=>{
    await dragRegion(mp);await mp.getByRole('menuitem',{name:'Add to calendar',exact:true}).click();const pending=await waitForPendingAnalysis(manualPreparation);
    await mp.getByLabel('Title',{exact:true}).fill('Manually reviewed appointment');await mp.getByLabel('Date',{exact:true}).fill('2026-12-20');await mp.getByLabel('Start time',{exact:true}).fill('14:30');await mp.getByLabel('Notes (optional)',{exact:true}).fill('Keep these reviewed notes.');
    await mp.getByRole('button',{name:'Use current details',exact:true}).click();await mp.evaluate(()=>window.loseSaveBody=true);
    await mp.getByRole('button',{name:'Save calendar event',exact:true}).click();await mp.getByRole('button',{name:'Retry save',exact:true}).waitFor();const firstSave=manualPreparation.requests.filter(request=>request.action==='calendar').at(-1);
    await deliverResponse(mp,pending);assert.equal(await mp.getByLabel('Date',{exact:true}).inputValue(),'2026-12-20');assert.equal(await mp.getByLabel('Start time',{exact:true}).inputValue(),'14:30');assert.equal(await mp.getByLabel('Notes (optional)',{exact:true}).inputValue(),'Keep these reviewed notes.');
    assert.equal(await mp.getByLabel('Title',{exact:true}).isDisabled(),true);await mp.getByRole('button',{name:'Retry save',exact:true}).click();await mp.getByText('Calendar event saved.',{exact:true}).waitFor();
    assert.deepEqual(manualPreparation.requests.at(-1),firstSave);assert.equal(manualPreparation.saves.size,1);assert.equal(manualPreparation.requests.filter(r=>r.action==='analyze').length,1);
  });
  assert.deepEqual(manualPreparation.errors,[]);await mp.close();
  for(const recovery of ['poll','timeout']){
    const resumed=await setup(),rr=resumed.page;Object.assign(resumed.analysisFixture,{defer:true,state:recovery==='poll'?'dispatched':'ready',finishAfterGets:recovery==='poll'?2:0,abort:recovery==='timeout'});
    await check('action preparation preserves edited fields through '+(recovery==='poll'?'saved-attempt polling':'a lost transport response'),async()=>{
      await dragRegion(rr);await rr.getByRole('menuitem',{name:'Set reminder',exact:true}).click();const pending=await waitForPendingAnalysis(resumed);
      await rr.getByLabel('Title',{exact:true}).fill('My reminder title');await rr.getByLabel('Notes (optional)',{exact:true}).fill('My reminder details.');await deliverResponse(rr,pending);
      await rr.waitForFunction(()=>document.querySelector('input[name="start_local"]')?.value==='2026-12-12T10:00');assert.equal(await rr.getByLabel('Title',{exact:true}).inputValue(),'My reminder title');assert.equal(await rr.getByLabel('Notes (optional)',{exact:true}).inputValue(),'My reminder details.');
      assert.equal(resumed.requests.filter(r=>r.action==='analyze').length,1);assert.ok(resumed.requests.some(r=>r.action==='get'));assert.equal(resumed.saves.size,0);assert.equal(await rr.getByRole('button',{name:'Save reminder',exact:true}).isEnabled(),true);
    });
    assert.deepEqual(resumed.errors,[]);await rr.close();
  }
  for(const change of ['action','close','selection','conversation']){
    const stale=await setup(),sp=stale.page;stale.analysisFixture.defer=true;
    await check('a late automatic preparation cannot overwrite a newer '+change,async()=>{
      await dragRegion(sp);await sp.getByRole('menuitem',{name:'Add to calendar',exact:true}).click();const pending=await waitForPendingAnalysis(stale);
      if(change==='action'){
        await sp.getByRole('button',{name:'Save as task',exact:true}).click();await sp.getByLabel('Task title',{exact:true}).fill('Task edited after switching');await sp.getByLabel('Task notes (optional)',{exact:true}).fill('Keep the newer task details.');
      }else if(change==='close'){await sp.getByLabel('Title',{exact:true}).fill('My paused calendar draft');await sp.getByRole('button',{name:'Close',exact:true}).click();}
      else if(change==='selection'){
        await sp.getByLabel('Selected email text',{exact:true}).fill('An unrelated second excerpt.');await sp.getByRole('button',{name:'Save as task',exact:true}).click();await sp.getByLabel('Task title',{exact:true}).fill('Second excerpt task');
      }else await sp.evaluate(()=>{cfg.conversation_id=12;dispatchEvent(new Event('stonefellow:chat-context-changing'));});
      await deliverResponse(sp,pending);
      if(change==='action'){assert.equal(await sp.getByLabel('Task title',{exact:true}).inputValue(),'Task edited after switching');assert.equal(await sp.getByLabel('Task notes (optional)',{exact:true}).inputValue(),'Keep the newer task details.');assert.equal(await sp.getByLabel('Date',{exact:true}).count(),0);}
      else if(change==='close'){
        assert.equal(await sp.locator('.vp3-email-capture-dialog[open]').count(),0);await sp.getByRole('button',{name:'Email actions',exact:true}).click();
        assert.equal(await sp.getByLabel('Title',{exact:true}).inputValue(),'My paused calendar draft');assert.equal(await sp.getByLabel('Title',{exact:true}).isEditable(),true);assert.equal(await sp.getByRole('button',{name:'Save calendar event',exact:true}).isEnabled(),true);
      }
      else if(change==='selection'){assert.equal(await sp.getByLabel('Task title',{exact:true}).inputValue(),'Second excerpt task');assert.match(await sp.getByLabel('Task notes (optional)',{exact:true}).inputValue(),/An unrelated second excerpt/);assert.doesNotMatch(await sp.getByLabel('Task notes (optional)',{exact:true}).inputValue(),/Camera launch|December 12/);}
      else assert.equal(await sp.locator('.vp3-email-capture-dialog,.vp3-email-capture-result').count(),0);
      assert.equal(stale.requests.filter(r=>r.action==='analyze').length,1);assert.equal(stale.saves.size,0);assert.equal(await sp.getByLabel('Chat draft').inputValue(),'');
    });
    assert.deepEqual(stale.errors,[]);await sp.close();
  }
  for(const outcome of ['success','lost response']){
    const closedSave=await setup(),cs=closedSave.page;closedSave.saveFixture.defer=true;
    await check('closing and reopening an action retains a pending save '+outcome,async()=>{
      await dragRegion(cs,'#product');await cs.getByRole('menuitem',{name:'Save as task',exact:true}).click();await cs.getByLabel('Task title',{exact:true}).fill('Reviewed task before closing');await cs.getByLabel('Task notes (optional)',{exact:true}).fill('Keep this saved task detail.');
      if(outcome==='lost response')await cs.evaluate(()=>window.loseSaveBody=true);
      await cs.getByRole('button',{name:'Save task',exact:true}).click();const pending=await waitForPendingSave(closedSave),original=closedSave.requests.at(-1);
      await cs.getByRole('button',{name:'Close',exact:true}).click();await deliverResponse(cs,pending);assert.equal(await cs.locator('.vp3-email-capture-dialog[open]').count(),0);
      await cs.getByRole('button',{name:'Email actions',exact:true}).click();assert.equal(await cs.getByLabel('Task title',{exact:true}).inputValue(),'Reviewed task before closing');
      if(outcome==='lost response'){closedSave.saveFixture.defer=false;await cs.getByRole('button',{name:'Retry save',exact:true}).click();}
      await cs.getByText('Task saved.',{exact:true}).waitFor();if(outcome==='lost response')assert.deepEqual(closedSave.requests.at(-1),original);assert.equal(closedSave.saves.size,1);assert.equal(closedSave.requests.filter(r=>r.action==='analyze').length,0);assert.match(await cs.locator('.vp3-email-capture-completed').innerText(),/Reviewed task before closing/);
    });
    assert.deepEqual(closedSave.errors,[]);await cs.close();
  }
  const historyForm=await setup(),hf=historyForm.page;
  await check('reading saved history does not invalidate a still-visible reviewed action form',async()=>{
    await dragRegion(hf,'#product');await hf.getByRole('menuitem',{name:'Save as task',exact:true}).click();await hf.getByLabel('Task title',{exact:true}).fill('Task kept while reviewing history');
    await hf.getByRole('button',{name:'Saved analyses',exact:true}).click();await hf.getByText('No saved analyses for this email in this Chat yet.',{exact:true}).waitFor();
    await hf.getByRole('button',{name:'Save task',exact:true}).click();await hf.getByText('Task saved.',{exact:true}).waitFor();assert.equal(historyForm.saves.size,1);assert.equal(historyForm.requests.at(-1).fields.title,'Task kept while reviewing history');
  });
  assert.deepEqual(historyForm.errors,[]);await hf.close();
  const noteHandoff=await setup(),np=noteHandoff.page,ownerNote='Compare the warranty before buying. <img src=x onerror="window.noteExecuted=true">';
  await check('a current annotation note follows literal task and Chat prefills without AI',async()=>{
    await dragRegion(np,'#product');await np.getByRole('menuitem',{name:'Save annotation',exact:true}).click();await np.getByLabel('Annotation note (optional)',{exact:true}).fill(ownerNote);
    await np.getByRole('button',{name:'Save as task',exact:true}).click();const taskNotes=await np.getByLabel('Task notes (optional)',{exact:true}).inputValue();assert.ok(taskNotes.includes(ownerNote));assert.match(taskNotes,/Example Camera X2/);
    await np.getByRole('button',{name:'Send finding to Chat',exact:true}).click();const finding=await np.getByLabel('Finding to share',{exact:true}).inputValue();assert.ok(finding.includes(ownerNote));assert.match(finding,/Example Camera X2/);assert.equal(noteHandoff.requests.length,0);
    await np.getByRole('button',{name:'Save annotation',exact:true}).click();assert.equal(await np.getByLabel('Annotation note (optional)',{exact:true}).inputValue(),ownerNote);await np.locator('.vp3-email-capture-dialog form').getByRole('button',{name:'Save annotation',exact:true}).click();await np.getByText('Annotation saved.',{exact:true}).last().waitFor();
  });
  await check('a reopened owner note fills calendar and reminder notes with Annotation disabled',async()=>{
    await noteHandoff.reload();await annotationAllowed(np,false);await openReaderHistory(np);await np.getByRole('button',{name:'Reopen annotation',exact:true}).click();await np.getByText('Saved annotation reopened.',{exact:true}).last().waitFor();
    for(const action of ['Add to calendar','Set reminder']){await np.getByRole('button',{name:action,exact:true}).click();assert.ok((await np.getByLabel('Notes (optional)',{exact:true}).inputValue()).includes(ownerNote));}
    assert.equal(noteHandoff.requests.filter(r=>r.action==='analyze').length,0);assert.equal(noteHandoff.saves.size,0);
  });
  await check('Ask Agent prepares an editable source-aware prompt and preserves an existing Chat draft',async()=>{
    await np.getByRole('button',{name:'Ask Agent in Chat',exact:true}).click();const prompt=await np.getByLabel('Agent request',{exact:true}).inputValue();
    const preview=await np.locator('.vp3-email-capture-context').innerText();assert.match(preview,/Example Camera X2/);assert.ok(preview.includes(ownerNote));assert.match(preview,/sender@example\.test/);assert.match(preview,/Camera launch/);
    assert.doesNotMatch(prompt,/Example Camera X2|sender@example\.test|source_ref|data:image/);assert.ok(!prompt.includes(ownerNote));assert.ok(prompt.length<=6000);assert.equal(await np.getByLabel('Agent request',{exact:true}).getAttribute('maxlength'),'6000');
    assert.equal(await np.getByLabel('Agent request',{exact:true}).isEditable(),true);assert.equal(await np.getByLabel('Chat draft').inputValue(),'');assert.deepEqual(await np.evaluate(()=>stagedPrompts),[]);
    await np.evaluate(()=>document.getElementById('chatInput').value='Keep my unfinished draft');await np.getByRole('button',{name:'Prepare in Chat',exact:true}).click();await np.getByText('Finish the current Chat turn or save your typed draft, then try again.',{exact:true}).waitFor();assert.equal(await np.getByLabel('Chat draft').inputValue(),'Keep my unfinished draft');assert.deepEqual(await np.evaluate(()=>stagedPrompts),[]);
    const reviewed=prompt+'\n\nCompare the options for me.';await np.getByLabel('Agent request',{exact:true}).fill(reviewed);await np.evaluate(()=>document.getElementById('chatInput').value='');await np.getByRole('button',{name:'Prepare in Chat',exact:true}).click();await np.waitForFunction(text=>document.getElementById('chatInput').value===text,reviewed);assert.equal(await np.getByLabel('Chat draft').inputValue(),reviewed);assert.deepEqual(await np.evaluate(()=>stagedPrompts),[{text:reviewed,cid:11}]);
    const staged=await np.evaluate(()=>stagedCaptures.at(-1));assert.equal(staged.route,'agent');assert.equal(staged.card.selected_text,'Example Camera X2');assert.equal(staged.card.note,ownerNote);assert.ok(staged.card.capture_id);
    assert.equal(noteHandoff.requests.filter(r=>['analyze','chat','task','calendar','reminder'].includes(r.action)).length,0);assert.equal(await np.evaluate(()=>window.noteExecuted),undefined);
  });
  await check('research carries only its reviewed public phrase and excludes the saved note and source',async()=>{
    await np.evaluate(()=>document.getElementById('chatInput').value='');await np.getByRole('button',{name:'Email actions',exact:true}).click();await np.getByRole('button',{name:'Research product in Chat',exact:true}).click();
    assert.equal(await np.getByLabel('Search phrase',{exact:true}).inputValue(),'Example Camera X2');await np.getByRole('button',{name:'Prepare in Chat',exact:true}).click();await np.waitForFunction(()=>document.getElementById('chatInput').value==='/research Example Camera X2');assert.equal(await np.getByLabel('Chat draft').inputValue(),'/research Example Camera X2');
    const staged=await np.evaluate(()=>stagedCaptures.at(-1));assert.equal(staged.route,'research');assert.equal(staged.text,'/research Example Camera X2');assert.doesNotMatch(staged.text,/sender@example|Compare the warranty|Source email/);
    assert.equal(noteHandoff.requests.filter(r=>r.action==='analyze').length,0);assert.equal(noteHandoff.saves.size,0);
  });
  assert.deepEqual(noteHandoff.errors,[]);await np.close();
  const photoPrepared=await setup(),ip=photoPrepared.page;
  await check('an image-only action captures under the trusted click then resumes its populated form',async()=>{
    await openPhotoSelection(ip);await ip.getByRole('menuitem',{name:'Add to calendar',exact:true}).click();await ip.waitForFunction(()=>document.querySelector('input[name="date"]')?.value==='2026-12-12');
    assert.equal(await ip.evaluate(()=>pickers.length),1);assert.equal(await ip.evaluate(()=>pickers[0].gesture),true);assert.equal(await ip.evaluate(()=>latestTrack.readyState),'ended');assert.equal(await ip.getByLabel('Selected email text',{exact:true}).inputValue(),'');
    const request=photoPrepared.requests.find(r=>r.action==='analyze');assert.equal(request.mode,'photo');assert.equal(request.text,'');assert.match(request.image,/^data:image\/jpeg;base64,/);assert.equal('url' in request,false);assert.equal(photoPrepared.saves.size,0);
    await ip.getByRole('button',{name:'Save as task',exact:true}).click();assert.match(await ip.getByLabel('Task notes (optional)',{exact:true}).inputValue(),/Camera launch December 12 at 10:00/);assert.equal(photoPrepared.requests.filter(r=>r.action==='analyze').length,1);assert.equal(await ip.evaluate(()=>pickers.length),1);
  });
  assert.deepEqual(photoPrepared.errors,[]);await ip.close();
  const editedPhoto=await setup(),ep=editedPhoto.page;editedPhoto.analysisFixture.defer=true;
  await check('editing an image-only Agent request keeps the instruction and adds newly read text to its separate source preview',async()=>{
    await openPhotoSelection(ep);await ep.getByRole('menuitem',{name:'Ask Agent in Chat',exact:true}).click();const pending=await waitForPendingAnalysis(editedPhoto);
    const instruction='Compare the pictured options and explain the warranty.';await ep.getByLabel('Agent request',{exact:true}).fill(instruction);await deliverResponse(ep,pending);
    await ep.waitForFunction(()=>document.querySelector('.vp3-email-capture-context')?.textContent.includes('Camera launch December 12 at 10:00.'));
    const prompt=await ep.getByLabel('Agent request',{exact:true}).inputValue();assert.equal(prompt,instruction);assert.doesNotMatch(prompt,/Camera launch December 12|data:image/);
    await ep.getByRole('button',{name:'Prepare in Chat',exact:true}).click();await ep.waitForFunction(text=>document.getElementById('chatInput').value===text,prompt);assert.equal(await ep.getByLabel('Chat draft').inputValue(),prompt);assert.equal(editedPhoto.requests.filter(r=>r.action==='analyze').length,1);assert.equal(editedPhoto.saves.size,0);
    const staged=await ep.evaluate(()=>stagedCaptures.at(-1));assert.equal(staged.card.extracted_text,analysis.extracted_text);assert.equal(staged.card.mode,'photo');
  });
  assert.deepEqual(editedPhoto.errors,[]);await ep.close();
  const boundedPhoto=await setup(),bp=boundedPhoto.page;boundedPhoto.analysisFixture.defer=true;
  await check('a nearly full Agent request retains its complete instruction while the source preview carries image text',async()=>{
    await bp.evaluate(()=>window.emailMessage.subject='A long email subject '.repeat(30).slice(0,500));await openPhotoSelection(bp);await bp.getByRole('menuitem',{name:'Ask Agent in Chat',exact:true}).click();const pending=await waitForPendingAnalysis(boundedPhoto);
    const instruction='Compare these product options and keep my requirements. '.repeat(160).slice(0,5600).trim();await bp.getByLabel('Agent request',{exact:true}).fill(instruction);await deliverResponse(bp,pending);
    await bp.waitForFunction(()=>document.querySelector('.vp3-email-capture-context')?.textContent.includes('Camera launch December 12 at 10:00.'));
    const prompt=await bp.getByLabel('Agent request',{exact:true}).inputValue();assert.equal(prompt,instruction.trim());assert.ok(prompt.length<=6000);assert.doesNotMatch(prompt,/Camera launch December 12/);
    await bp.getByRole('button',{name:'Prepare in Chat',exact:true}).click();await bp.waitForFunction(text=>document.getElementById('chatInput').value===text,prompt);assert.equal(await bp.getByLabel('Chat draft').inputValue(),prompt);assert.equal(boundedPhoto.requests.filter(r=>r.action==='analyze').length,1);assert.equal(boundedPhoto.saves.size,0);
  });
  assert.deepEqual(boundedPhoto.errors,[]);await bp.close();
  const resizedPhoto=await setup(),rpp=resizedPhoto.page;resizedPhoto.analysisFixture.defer=true;
  await check('resizing an image during preparation keeps an editable manual form and rejects the obsolete OCR result',async()=>{
    await openPhotoSelection(rpp);await rpp.getByRole('menuitem',{name:'Add to calendar',exact:true}).click();const pending=await waitForPendingAnalysis(resizedPhoto);
    await rpp.getByLabel('Title',{exact:true}).fill('My event after resizing');await rpp.setViewportSize({width:1000,height:900});await rpp.waitForFunction(()=>!document.querySelector('img[alt="Captured email area"]')?.getAttribute('src'));
    assert.equal(await rpp.getByLabel('Title',{exact:true}).isEditable(),true);assert.equal(await rpp.getByRole('button',{name:'Save calendar event',exact:true}).isEnabled(),true);
    await deliverResponse(rpp,pending);assert.equal(await rpp.getByLabel('Title',{exact:true}).inputValue(),'My event after resizing');assert.equal(await rpp.getByLabel('Date',{exact:true}).inputValue(),'');
    await rpp.getByLabel('Date',{exact:true}).fill('2026-12-22');await rpp.getByLabel('Start time',{exact:true}).fill('09:30');await rpp.getByRole('button',{name:'Save calendar event',exact:true}).click();await rpp.getByText('Calendar event saved.',{exact:true}).waitFor();assert.equal(resizedPhoto.saves.size,1);assert.equal(resizedPhoto.requests.filter(r=>r.action==='analyze').length,1);
  });
  assert.deepEqual(resizedPhoto.errors,[]);await rpp.close();
  for(const outcome of ['cancelled','disabled','unreadable','failed']){
    const unavailable=await setup(),up=unavailable.page;
    await check('image preparation '+outcome+' leaves the chosen action editable without saving or repeating AI',async()=>{
      if(outcome==='cancelled')await up.evaluate(()=>window.rejectPicker=true);
      if(outcome==='disabled')await annotationAllowed(up,false);
      if(outcome==='unreadable')unavailable.analysisFixture.result={coverage:'unreadable',summary:'This photo cannot be read.',extracted_text:'',product_query:'',dates:[]};
      if(outcome==='failed')Object.assign(unavailable.analysisFixture,{state:'failed',result:null});
      await openPhotoSelection(up);await up.getByRole('menuitem',{name:'Add to calendar',exact:true}).click();await up.getByLabel('Title',{exact:true}).waitFor();
      await up.waitForFunction(()=>{const b=[...document.querySelectorAll('.vp3-email-capture-dialog button')].find(el=>el.textContent==='Save calendar event');return b&&!b.disabled;});
      assert.equal(await up.getByLabel('Date',{exact:true}).inputValue(),'');assert.equal(await up.getByLabel('Title',{exact:true}).isEditable(),true);await up.getByLabel('Title',{exact:true}).fill('My manual event');await up.getByRole('button',{name:'Save calendar event',exact:true}).click();assert.equal(unavailable.saves.size,0);
      assert.equal(unavailable.requests.filter(r=>r.action==='analyze').length,['unreadable','failed'].includes(outcome)?1:0);assert.equal(await up.evaluate(()=>pickers.length),outcome==='disabled'?0:1);
      if(['unreadable','failed'].includes(outcome))assert.equal(await up.evaluate(()=>latestTrack.readyState),'ended');
    });
    assert.deepEqual(unavailable.errors,[]);await up.close();
  }
  const partial=await setup(),dp=partial.page;
  partial.analysisFixture.result={coverage:'partial',summary:'The event day is known; the starting time is missing.',extracted_text:'Studio open day on December 18.',product_query:'',dates:[{title:'Studio open day',start_local:'',end_local:'',start_date:'2026-12-18',start_time:'',end_date:'',end_time:'',timezone:'America/Phoenix',location:'Studio foyer',note:'Ask the sender for the start time.'}]};
  await check('a date-only capture fills the known day and location while leaving an unknown time for review',async()=>{
    await dragRegion(dp);await dp.getByRole('menuitem',{name:'Add to calendar',exact:true}).click();await dp.waitForFunction(()=>document.querySelector('input[name="date"]')?.value==='2026-12-18');
    assert.equal(await dp.getByLabel('Start time',{exact:true}).inputValue(),'');assert.equal(await dp.getByLabel('End date',{exact:true}).inputValue(),'');assert.equal(await dp.getByLabel('Location (optional)',{exact:true}).inputValue(),'Studio foyer');assert.match(await dp.getByLabel('Notes (optional)',{exact:true}).inputValue(),/Ask the sender for the start time/);
    await dp.getByRole('button',{name:'Save calendar event',exact:true}).click();assert.equal(partial.saves.size,0);assert.equal(partial.requests.filter(r=>r.action==='analyze').length,1);
  });
  await check('a date-only reminder keeps the known day in notes and does not invent a midnight schedule',async()=>{
    await dp.getByRole('button',{name:'Set reminder',exact:true}).click();assert.equal(await dp.getByLabel('Remind me at',{exact:true}).inputValue(),'');assert.match(await dp.getByLabel('Notes (optional)',{exact:true}).inputValue(),/2026-12-18/);assert.match(await dp.getByLabel('Notes (optional)',{exact:true}).inputValue(),/Ask the sender for the start time/);assert.match(await dp.getByLabel('Notes (optional)',{exact:true}).inputValue(),/Studio foyer/);
    await dp.getByRole('button',{name:'Save reminder',exact:true}).click();assert.equal(partial.saves.size,0);assert.equal(partial.requests.filter(r=>r.action==='analyze').length,1);
  });
  assert.deepEqual(partial.errors,[]);await dp.close();
  const longResearch=await setup(),lr=longResearch.page;
  await check('a long captured product passage prepares a concise research query without carrying private source details',async()=>{
    await lr.getByRole('button',{name:'Email actions',exact:true}).click();await lr.getByLabel('Selected email text',{exact:true}).fill('Please compare this camera with the alternatives. '.repeat(5)+'Contact owner@private.example.test at https://private.example.test/token=secret.');await lr.getByRole('button',{name:'Research product in Chat',exact:true}).click();
    await lr.waitForFunction(()=>document.querySelector('input[name="query"]')?.value==='Example Camera X2');await lr.getByRole('button',{name:'Prepare in Chat',exact:true}).click();await lr.waitForFunction(()=>document.getElementById('chatInput').value==='/research Example Camera X2');assert.equal(await lr.getByLabel('Chat draft').inputValue(),'/research Example Camera X2');assert.equal(longResearch.requests.filter(r=>r.action==='analyze').length,1);assert.equal(longResearch.saves.size,0);
  });
  assert.deepEqual(longResearch.errors,[]);await lr.close();
  const cancelledPreparation=await setup(),cc=cancelledPreparation.page;
  await check('closing the action while its source is being saved cancels native execution and leaves a reusable canonical capture',async()=>{
    await dragRegion(cc,'#product');await cc.getByRole('menuitem',{name:'Save as task',exact:true}).click();await cc.evaluate(()=>window.deferPrepareChat=true);
    await cc.getByRole('button',{name:'Save task',exact:true}).click();await cc.waitForFunction(()=>window.prepareChatWaiting);
    await cc.getByRole('button',{name:'Close',exact:true}).click();await cc.evaluate(()=>window.releasePrepareChat=true);await cc.waitForFunction(()=>window.prepareChatDelivered);
    await cc.getByRole('button',{name:'Email actions',exact:true}).click();await cc.getByRole('button',{name:'Save task',exact:true}).waitFor();await cc.waitForFunction(()=>![...document.querySelectorAll('button')].find(b=>b.textContent==='Save task')?.disabled);
    assert.equal(cancelledPreparation.requests.filter(r=>r.action==='task').length,0);assert.equal(cancelledPreparation.records.size,1);
    await cc.getByRole('button',{name:'Save task',exact:true}).click();await cc.getByText('Task saved.',{exact:true}).waitFor();assert.equal(cancelledPreparation.saves.size,1);assert.equal(cancelledPreparation.records.size,1);
    assert.equal(cancelledPreparation.requests.filter(r=>r.action==='analyze').length,0);
  });
  assert.deepEqual(cancelledPreparation.errors,[]);await cc.close();
  const latePreparation=await setup(),lprep=latePreparation.page;
  await check('a late source preparation cannot stage its instruction in a different Chat',async()=>{
    await dragRegion(lprep,'#product');await lprep.getByRole('menuitem',{name:'Ask Agent in Chat',exact:true}).click();await lprep.evaluate(()=>window.deferPrepareChat=true);
    await lprep.getByRole('button',{name:'Prepare in Chat',exact:true}).click();await lprep.waitForFunction(()=>window.prepareChatWaiting);
    await lprep.evaluate(()=>{cfg.conversation_id=12;dispatchEvent(new Event('stonefellow:chat-context-changing'));window.releasePrepareChat=true;});await lprep.waitForFunction(()=>window.prepareChatDelivered);
    assert.deepEqual(await lprep.evaluate(()=>stagedCaptures),[]);assert.equal(await lprep.getByLabel('Chat draft').inputValue(),'');assert.equal(await lprep.locator('.vp3-email-capture-dialog').count(),0);
  });
  assert.deepEqual(latePreparation.errors,[]);await lprep.close();
  const enriched=await setup(),en=enriched.page;
  await check('a later saved reading enriches the same manual capture and is reused after reopening',async()=>{
    await dragRegion(en,'#product');await en.getByRole('menuitem',{name:'Save as task',exact:true}).click();await en.getByRole('button',{name:'Save task',exact:true}).click();await en.getByText('Task saved.',{exact:true}).waitFor();
    const canonical=enriched.requests.find(r=>r.action==='task').capture_id;assert.ok(canonical);await en.getByRole('button',{name:'Analyze text (uses AI)',exact:true}).click();await en.waitForFunction(()=>document.querySelector('.vp3-email-capture-notice')?.textContent.startsWith('Analysis ready'));
    const reading=enriched.requests.find(r=>r.action==='analyze').request_id;assert.notEqual(reading,canonical);await en.getByRole('button',{name:'Ask Agent in Chat',exact:true}).click();await en.getByRole('button',{name:'Prepare in Chat',exact:true}).click();await en.waitForFunction(()=>stagedCaptures.length===1);
    const prepared=enriched.requests.filter(r=>r.action==='prepare_chat').at(-1),staged=await en.evaluate(()=>stagedCaptures[0]);assert.equal(prepared.capture_id,canonical);assert.equal(prepared.reading_id,reading);assert.equal(staged.card.capture_id,canonical);assert.equal(staged.card.extracted_text,analysis.extracted_text);
    await enriched.reload();await openReaderHistory(en);await en.getByRole('button',{name:'Reopen annotation',exact:true}).click();await en.getByText('Saved annotation reopened.',{exact:true}).last().waitFor();await en.getByRole('button',{name:'Add to calendar',exact:true}).click();
    await en.waitForFunction(()=>document.querySelector('input[name="date"]')?.value==='2026-12-12');assert.equal(enriched.requests.filter(r=>r.action==='analyze').length,1);
  });
  assert.deepEqual(enriched.errors,[]);await en.close();
  const externalRetry=await setup(),er=externalRetry.page;
  await check('an Amazon activity retry reuses one opened search and its exact capture',async()=>{
    await dragRegion(er,'#product');await er.getByRole('menuitem',{name:'Search Amazon',exact:true}).click();await er.evaluate(()=>window.loseHandoffBody=true);
    await er.locator('.vp3-email-capture-dialog form').getByRole('button',{name:'Search Amazon',exact:true}).click();await er.getByRole('button',{name:'Retry activity save',exact:true}).waitFor();assert.equal(await er.evaluate(()=>popups.length),1);
    const first=externalRetry.requests.filter(r=>r.action==='handoff').at(-1);await er.getByRole('button',{name:'Retry activity save',exact:true}).click();await er.getByText('Amazon search opened. The search is recorded with this email capture in Chat.',{exact:true}).waitFor();
    assert.deepEqual(externalRetry.requests.filter(r=>r.action==='handoff').at(-1),first);assert.equal(await er.evaluate(()=>popups.length),1);assert.equal(externalRetry.records.size,1);assert.equal(externalRetry.saves.size,0);assert.equal(externalRetry.requests.filter(r=>r.action==='analyze').length,0);
  });
  assert.deepEqual(externalRetry.errors,[]);await er.close();
  const blockedSearch=await setup(),bs=blockedSearch.page;
  await check('a blocked Amazon tab is not recorded as an opened search',async()=>{
    await dragRegion(bs,'#product');await bs.getByRole('menuitem',{name:'Search Amazon',exact:true}).click();await bs.evaluate(()=>window.blockSearchPopup=true);await bs.locator('.vp3-email-capture-dialog form').getByRole('button',{name:'Search Amazon',exact:true}).click();
    await bs.getByText('Allow a new tab to open the Amazon search, then try again.',{exact:true}).waitFor();assert.equal(blockedSearch.requests.filter(r=>r.action==='handoff').length,0);assert.equal(blockedSearch.records.size,0);
  });
  assert.deepEqual(blockedSearch.errors,[]);await bs.close();
  const navigatedSearch=await setup(),ns=navigatedSearch.page;
  await check('an Amazon tab navigated by the owner during preparation is neither redirected nor closed',async()=>{
    await dragRegion(ns,'#product');await ns.getByRole('menuitem',{name:'Search Amazon',exact:true}).click();await ns.evaluate(()=>window.deferPrepareChat=true);
    await ns.locator('.vp3-email-capture-dialog form').getByRole('button',{name:'Search Amazon',exact:true}).click();await ns.waitForFunction(()=>window.prepareChatWaiting);
    await ns.evaluate(()=>{searchWindows.at(-1).location.href='https://example.test/owner-chosen-page';window.releasePrepareChat=true;});await ns.getByText('The Amazon search tab changed or closed. Try again to open it. Retry keeps the same details.',{exact:true}).waitFor();
    const state=await ns.evaluate(()=>({href:searchWindows.at(-1).location.href,closed:searchWindows.at(-1).closed}));assert.equal(state.href,'https://example.test/owner-chosen-page');assert.equal(state.closed,false);assert.equal(navigatedSearch.requests.filter(request=>request.action==='handoff').length,0);
  });
  assert.deepEqual(navigatedSearch.errors,[]);await ns.close();
  const contextual=await setup(),cp=contextual.page;
  await annotationAllowed(cp,false);
  const suggestionIds=()=>cp.locator('.vp3-email-capture-dialog [data-suggested]').evaluateAll(items=>items.map(el=>el.dataset.emailCaptureAction));
  async function selectText(value){await cp.getByLabel('Selected email text',{exact:true}).fill(value);}
  await check('date selection prioritizes calendar and reminder without dispatching analysis or saves',async()=>{
    await dragRegion(cp);const menu=cp.getByRole('menu');
    assert.deepEqual(await menu.locator('[data-suggested]').evaluateAll(items=>items.map(el=>el.dataset.emailCaptureAction)),['calendar','reminder']);
    assert.equal(await menu.getByRole('menuitem').count(),13);assert.equal(contextual.requests.length,0);assert.equal(await cp.evaluate(()=>pickers.length+popups.length),0);
    if(process.env.VP3_GMAIL_CAPTURE_SCREENSHOTS)await cp.screenshot({path:process.env.VP3_GMAIL_CAPTURE_SCREENSHOTS+'/capture-context-menu-desktop.png',fullPage:true});
    await menu.getByRole('menuitem',{name:'Add to calendar',exact:true}).click();assert.equal(contextual.saves.size,0);assert.equal(await cp.getByLabel('Date',{exact:true}).inputValue(),'');
  });
  await check('typed product selection immediately promotes research and Amazon while preserving every action once',async()=>{
    await selectText('Example Camera X2');assert.deepEqual(await suggestionIds(),['research','amazon']);
    const all=await cp.locator('.vp3-email-capture-actions [data-email-capture-action]').evaluateAll(items=>items.map(el=>el.dataset.emailCaptureAction));assert.equal(all.length,13);assert.equal(new Set(all).size,13);
    assert.equal(contextual.requests.length,0);assert.equal(await cp.getByRole('button',{name:'Search Amazon',exact:true}).count(),1);
  });
  await check('a requested follow-up prioritizes an editable task and reminder without saving',async()=>{
    await selectText('Please review the contract and send your feedback.');assert.deepEqual(await suggestionIds(),['task','reminder']);
    await cp.getByRole('button',{name:'Save as task',exact:true}).click();assert.match(await cp.getByLabel('Task title',{exact:true}).inputValue(),/Please review/);assert.equal(contextual.saves.size,0);
  });
  await check('explicit reminders lead date and task suggestions without assigning a time',async()=>{
    await selectText('Remind me to submit the form tomorrow.');assert.deepEqual(await suggestionIds(),['reminder','task','calendar']);
    await cp.getByRole('button',{name:'Set reminder',exact:true}).click();assert.equal(await cp.getByLabel('Remind me at',{exact:true}).inputValue(),'');assert.equal(contextual.saves.size,0);
  });
  await check('mixed date product and follow-up content offers different relevant actions first',async()=>{
    await selectText('Please review the camera offer by December 12.');assert.deepEqual(await suggestionIds(),['task','calendar','research']);assert.equal(contextual.requests.length,0);
  });
  await check('ordinary text falls back to analysis instead of inventing a date or product',async()=>{
    await annotationAllowed(cp,true);
    await selectText('Thanks for the thoughtful conversation.');assert.deepEqual(await suggestionIds(),['text']);assert.equal(contextual.requests.length,0);
  });
  await check('links addresses and product model numbers do not become context from URL tokens or email headers',async()=>{
    await selectText('https://private.example.test/action?camera=tomorrow&token=secret person@camera.example.test Model X2026 14');assert.deepEqual(await suggestionIds(),['text']);
    await selectText('www.example.test/camera/tomorrow ftp://private.example.test/camera/tomorrow javascript:camera(tomorrow)');assert.deepEqual(await suggestionIds(),['text']);
    await selectText('<img src=x onerror="alert(1)"> Plain selected excerpt.');assert.deepEqual(await suggestionIds(),['text']);assert.equal(await cp.locator('.vp3-email-capture-actions img,.vp3-email-capture-actions script').count(),0);assert.equal(contextual.requests.length,0);
  });
  await check('editing a selection clears stale analysis recommendations and carries no data from another excerpt',async()=>{
    await annotationAllowed(cp,true);
    await selectText('Selected excerpt');await cp.getByRole('button',{name:'Analyze text (uses AI)',exact:true}).click();await cp.getByText('Analysis ready. Review the details before saving an action.',{exact:true}).last().waitFor();
    assert.deepEqual(await suggestionIds(),['calendar','research','amazon']);assert.equal(contextual.requests.filter(r=>r.action==='analyze').length,1);
    await selectText('Unrelated new excerpt.');assert.deepEqual(await suggestionIds(),['text']);assert.equal(contextual.requests.filter(r=>r.action==='analyze').length,1);
  });
  await check('phone action groups and right-click alternatives fit without hiding any action',async()=>{
    await cp.setViewportSize({width:390,height:844});await cp.evaluate(()=>new Promise(resolve=>requestAnimationFrame(()=>requestAnimationFrame(resolve))));
    await selectText('Please review the camera offer by December 12.');assert.deepEqual(await suggestionIds(),['task','calendar','research']);assert.ok(await cp.evaluate(()=>document.documentElement.scrollWidth<=innerWidth));
    assert.equal(await cp.locator('.vp3-email-capture-notice').innerText(),'Selected text updated. Choose an action.');
    assert.equal(await cp.locator('.vp3-email-capture-actions [data-email-capture-action]').count(),13);
    if(process.env.VP3_GMAIL_CAPTURE_SCREENSHOTS)await cp.screenshot({path:process.env.VP3_GMAIL_CAPTURE_SCREENSHOTS+'/capture-context-phone.png',fullPage:true});
    await cp.getByRole('button',{name:'Close',exact:true}).click();await dragRegion(cp,'#product');const box=await cp.getByRole('menu').boundingBox();assert.ok(box.x>=0&&box.y>=0&&box.x+box.width<=391&&box.y+box.height<=845);
    if(process.env.VP3_GMAIL_CAPTURE_SCREENSHOTS)await cp.screenshot({path:process.env.VP3_GMAIL_CAPTURE_SCREENSHOTS+'/capture-context-menu-phone.png',fullPage:true});
  });
  assert.deepEqual(contextual.errors,[]);await cp.close();
  const photoContext=await setup(),pp=photoContext.page;
  await check('image-only selection recommends Snap without requesting sharing or reading surrounding text',async()=>{
    await pp.frameLocator('iframe').locator('#date').evaluate(el=>{const img=document.createElement('img');img.id='photoRegion';img.width=180;img.height=70;img.alt='Selected photo';img.src='data:image/svg+xml,'+encodeURIComponent('<svg xmlns="http://www.w3.org/2000/svg" width="180" height="70"><rect width="180" height="70" fill="green"/></svg>');el.replaceWith(img);});
    await pp.frameLocator('iframe').locator('#photoRegion').click({button:'right'});await pp.getByRole('menu').waitFor();
    assert.equal(await pp.getByRole('menu').locator('[data-suggested]').first().getAttribute('data-email-capture-action'),'snap');assert.equal(await pp.evaluate(()=>pickers.length),0);assert.equal(photoContext.requests.length,0);
  });
  await check('dragging a real email image keeps the visible region and suppresses native image dragging',async()=>{
    await pp.keyboard.press('Escape');await pp.frameLocator('iframe').locator('body').evaluate(body=>{window.nativeImageDrags=[];body.addEventListener('dragstart',event=>window.nativeImageDrags.push(event.defaultPrevented));});
    await dragRegion(pp,'#photoRegion');assert.ok((await pp.frameLocator('iframe').locator('body').evaluate(()=>window.nativeImageDrags)).every(Boolean));assert.equal(await pp.getByRole('menu').locator('[data-suggested]').first().getAttribute('data-email-capture-action'),'snap');assert.equal(photoContext.requests.length,0);
  });
  await check('a captured photo promotes its explicit analysis and does not analyze automatically',async()=>{
    await pp.getByRole('menuitem',{name:'Snap photo',exact:true}).click();await pp.getByAltText('Captured email area').waitFor();
    assert.equal(await pp.locator('.vp3-email-capture-dialog [data-suggested]').first().getAttribute('data-email-capture-action'),'photo');assert.equal(photoContext.requests.length,0);
  });
  assert.deepEqual(photoContext.errors,[]);await pp.close();
  const linked=await setup(),lp=linked.page;
  await check('a saved capture URL reopens the exact original email and paid interpretation after a full reload',async()=>{
    await lp.getByRole('button',{name:'Email actions',exact:true}).click();await lp.getByRole('button',{name:'Analyze text (uses AI)',exact:true}).click();await lp.getByText('Analysis ready. Review the details before saving an action.',{exact:true}).last().waitFor();
    const id=[...linked.records.keys()][0];await lp.evaluate(id=>history.replaceState({},'',`?agent=7&conversation_id=11&email_capture=${id}`),id);await linked.reload();
    await lp.getByRole('dialog',{name:'Saved email capture',exact:true}).waitFor();await lp.getByText('Saved analysis reopened.',{exact:true}).last().waitFor();
    assert.equal(linked.requests.filter(r=>r.action==='analyze').length,1);assert.equal(linked.requests.filter(r=>r.action==='reopen').length,1);assert.match(await lp.locator('.vp3-email-capture-source-dialog .vp3-email-capture-result').innerText(),/Camera launch/);
  });
  await check('returning to the source uses the normal formatted email reader without clearing a typed Chat draft',async()=>{
    await lp.evaluate(()=>document.getElementById('chatInput').value='Keep this Chat draft');await lp.getByRole('button',{name:'Back to email',exact:true}).click();
    assert.match(await lp.frameLocator('.vp3-email-capture-source-dialog iframe').locator('#date').innerText(),/December 12/);assert.equal(await lp.getByLabel('Chat draft').inputValue(),'Keep this Chat draft');
    assert.equal(await lp.evaluate(()=>pickers.length+popups.length),0);await lp.getByRole('button',{name:'Close email',exact:true}).click();assert.equal(await lp.locator('.vp3-email-capture-source-dialog').count(),0);
  });
  await check('saved source reopening fits a phone and retains its text actions',async()=>{
    await lp.setViewportSize({width:390,height:844});const id=[...linked.records.keys()][0];await lp.evaluate(id=>VP3GmailEmailCaptureV1.openSavedCapture(id),id);await lp.getByText('Saved analysis reopened.',{exact:true}).last().waitFor();
    assert.ok(await lp.evaluate(()=>document.documentElement.scrollWidth<=innerWidth));const box=await lp.locator('.vp3-email-capture-dialog[open]').boundingBox();assert.ok(box.x>=0&&box.x+box.width<=391);assert.equal(await lp.getByRole('button',{name:'Analyze photo (uses AI)',exact:true}).isDisabled(),true);
    if(process.env.VP3_GMAIL_CAPTURE_SCREENSHOTS)await lp.screenshot({path:process.env.VP3_GMAIL_CAPTURE_SCREENSHOTS+'/capture-specialist-source-phone.png',fullPage:true});
    await lp.getByRole('button',{name:'Back to email',exact:true}).click();await lp.getByRole('button',{name:'Close email',exact:true}).click();
  });
  await check('an unavailable source link displays its error without exposing a reader or starting inference',async()=>{
    const before=linked.requests.filter(r=>r.action==='analyze').length;await lp.evaluate(()=>VP3GmailEmailCaptureV1.openSavedCapture('f'.repeat(32)));await lp.getByText('Saved analysis unavailable.',{exact:true}).waitFor();
    assert.equal(await lp.locator('.vp3-email-capture-source-dialog iframe,.vp3-email-capture-source-dialog .vp3-email-capture-dialog').count(),0);assert.equal(linked.requests.filter(r=>r.action==='analyze').length,before);await lp.getByRole('button',{name:'Close email',exact:true}).click();
  });
  await check('a late saved-source response cannot restore private content after the Chat changes',async()=>{
    const id=[...linked.records.keys()][0];await lp.evaluate(id=>{window.deferReopen=true;void VP3GmailEmailCaptureV1.openSavedCapture(id);},id);await lp.waitForFunction(()=>window.reopenWaiting);
    await lp.evaluate(()=>{dispatchEvent(new Event('stonefellow:chat-context-changing'));window.releaseReopen=true;});await lp.waitForTimeout(50);assert.equal(await lp.locator('.vp3-email-capture-source-dialog,.vp3-email-capture-dialog').count(),0);
  });
  assert.deepEqual(linked.errors,[]);await lp.close();
  console.log(`GMAIL_EMAIL_CAPTURE_BROWSER=PASS (${checks} workflows)`);
}finally{await browser.close();}
