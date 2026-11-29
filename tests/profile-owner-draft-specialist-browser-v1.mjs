import assert from 'node:assert/strict';
import {readFileSync,mkdirSync} from 'node:fs';
import {createRequire} from 'node:module';

// Actual workspace and existing settings UI; only owner-scoped HTTP responses
// are controlled. No email, visitor message or inference reaches a provider.
const {chromium}=createRequire(import.meta.url)(process.env.VP3_PLAYWRIGHT_MODULE||'playwright');
const origin='https://profile-draft-specialist.test';
const scripts=['chat-settings-v237.js','chat-specialist-management-v1.js','profile-specialist-workspace-v1.js'];
const styles=['chat-settings-v237.css','chat-specialist-management-v1.css','profile-specialist-workspace-v1.css'];
const source=file=>readFileSync(new URL('../'+file,import.meta.url),'utf8');
const revision='a'.repeat(64),calls=[],errors=[];
let policy={enabled:false,reason:'user_disabled',revision:1},nextPrepare='',drafts=new Map(),dispatches=0,heldThread=null,checks=0;
const check=(truth,label)=>{assert.ok(truth,label);++checks;console.log('PASS '+label);};
const defer=()=>{let resolve;const promise=new Promise(done=>{resolve=done;});return {promise,resolve};};
const available=()=>policy.enabled&&!policy.reason;
const row=()=>({id:'profile',label:'Profile',kind:'basic',display_name:'',enabled:policy.enabled,
  available:!['platform_disabled','account_disabled'].includes(policy.reason),active:available(),rail_visible:available(),
  activity_mode:'on_request',reason:policy.reason||null,soul_role:'profile',uses_slot:false});
const management=()=>({contract:'vp3.specialist-management.v1',ready:true,version:1,revision:'r'+policy.revision,origin:'configured',
  package:{name:'Fixture package'},slots:{limit:0,used:0,remaining:0,legacy:false},specialists:[row()]});
const view=(cid=1)=>({public_conversation_id:cid,conversation:{public_conversation_id:cid,profile_agent_id:7,profile_agent_name:'Guide',
  visitor_label:'Visitor '+cid,identity_disclosed:false,status:'owner_joined',mode:'owner',started_at:'2026-11-29 12:00:00',last_message_at:'2026-11-29 12:00:00',
  latest_message_id:10,source_revision:revision,can_manual_reply:true},
  messages:{items:[{message_id:10,sender_type:'visitor',text:'Exact visitor question '+cid,created_at:'2026-11-29 12:00:00'}],has_more:false,next_before_message_id:null},
  current_turn:{turn_id:101,revision:1,can_claim:false,can_reply:true,can_delegate:true,can_resolve:true,responder:'owner',visitor_message_id:10},
  assistance:{can_prepare:available(),reason:available()?'':'specialist_'+(policy.reason||'access_unavailable')}});
const projectDraft=draft=>{
  if(!draft)return null;
  const projected=draft.state==='ready'&&!available()
    ?{...draft,state:'failed',reason:'specialist_'+policy.reason,text:'',current:false}:draft;
  return {...projected,can_regenerate:available()&&projected.state==='failed',can_resume:false};
};
const envelope=(action,data)=>({ok:true,contract:'vp3.profile-workspace.v1',action,scope:{owner_user_id:1,chat_agent_id:7,chat_conversation_id:11},
  working_attention_binding:'fixture-owner',observed_at:'2026-11-29T12:00:00Z',data});
const browser=await chromium.launch({headless:true,args:['--no-sandbox'],executablePath:process.env.PLAYWRIGHT_CHROMIUM_EXECUTABLE_PATH||undefined});
const page=await browser.newPage({viewport:{width:1280,height:1000}});page.setDefaultTimeout(10000);
page.on('pageerror',error=>errors.push(error.message));
await page.route(origin+'/**',async route=>{
  const request=route.request(),url=new URL(request.url()),path=url.pathname.slice(1);
  if(scripts.includes(path))return route.fulfill({contentType:'text/javascript; charset=utf-8',body:source(path)});
  if(styles.includes(path))return route.fulfill({contentType:'text/css',body:source(path)});
  if(path==='settings')return route.fulfill({json:{ok:true,chat:{presence_mode:'online',social_chat_enabled:true,sound_enabled:true,agent_voice_enabled:false}}});
  if(path==='specialists'){
    assert.equal(request.headers()['x-vp3-owner-binding'],'fixture-owner');
    const payload=request.method()==='POST'?request.postDataJSON():Object.fromEntries(url.searchParams);
    calls.push({path,method:request.method(),payload});
    if(request.method()==='POST'){
      assert.equal(payload.action,'update');assert.equal(payload.specialist,'profile');assert.equal(payload.ownerBinding,'fixture-owner');
      policy.enabled=payload.changes.enabled;policy.reason=policy.enabled?'':'user_disabled';policy.revision++;
    }
    if(payload.view==='soul')return route.fulfill({json:{ok:true,ownerBinding:'fixture-owner',specialist:'profile',
      soul:{role:'profile',content:'Private owner instructions for this specialist.',version:1,revision:'s1'},history:[1]}});
    return route.fulfill({json:{ok:true,ownerBinding:'fixture-owner',state:management()}});
  }
  if(path==='workspace'){
    const payload=request.method()==='POST'?request.postDataJSON():Object.fromEntries(url.searchParams);
    assert.equal(request.headers()['x-vp3-working-attention'],'fixture-owner');
    assert.equal(Number(payload.chat_agent_id),7);assert.equal(Number(payload.chat_conversation_id),11);
    calls.push({path,method:request.method(),payload});const cid=Number(payload.public_conversation_id||1);let data;
    if(payload.action==='conversation'){
      data=view(cid);
      if(heldThread){const gate=heldThread;heldThread=null;gate.started.resolve();await gate.release.promise;}
    }else if(payload.action==='draft_status')data={public_conversation_id:cid,draft:projectDraft(drafts.get(cid))};
    else if(payload.action==='draft_prepare'){
      let draft=drafts.get(cid);const mode=nextPrepare;nextPrepare='';
      if(!draft||draft.prepare_request_id!==payload.prepare_request_id){
        if(mode==='deny'){policy.enabled=false;policy.reason='user_disabled';policy.revision++;}
        draft={draft_id:payload.prepare_request_id,prepare_request_id:payload.prepare_request_id,public_conversation_id:cid,
          source:{turn_id:101,revision:1,visitor_message_id:10,latest_message_id:10,source_revision:revision},
          state:available()?'ready':'failed',text:available()?'Private draft from a fresh approved request.':'',current:available(),
          reason:available()?'':'specialist_'+policy.reason,prepare:{...payload},can_resume:false};
        if(available())dispatches++;drafts.set(cid,draft);
      }
      if(mode==='lose')return route.abort('failed');
      data={public_conversation_id:cid,draft:projectDraft(draft)};
    }else if(payload.action==='conversation_action')data={...view(cid),request_id:payload.request_id,operation:payload.operation,duplicate:false,message_id:1001};
    else throw new Error('Unexpected workspace action '+payload.action);
    try{return await route.fulfill({json:envelope(payload.action,data)});}catch(error){if(!/closed|disposed|cancel|abort/i.test(error.message))throw error;return;}
  }
  return route.fulfill({contentType:'text/html',body:`<!doctype html><html><head><meta name="viewport" content="width=device-width,initial-scale=1">
    ${styles.map(file=>`<link rel="stylesheet" href="/${file}">`).join('')}
    <style>*{box-sizing:border-box}body{margin:0;background:#f5f6f8;color:#18212e;font:16px Arial}main{max-width:850px;margin:24px auto;padding:12px;box-sizing:border-box}#chatInput{display:block;box-sizing:border-box;width:100%;min-height:44px}#chatSettingsLauncher{position:fixed;top:8px;right:8px}.vp3-profile-workspace{background:white;padding:12px;box-sizing:border-box}</style></head>
    <body><main><h1>Profile conversations</h1><div id="workspaceHost"></div><label>Main Chat message<textarea id="chatInput"></textarea></label></main>
    <script>window.STONEFELLOW_CHAT_SETTINGS={endpoint:'/settings',csrf:'fixture-csrf'};window.STONEFELLOW_SPECIALIST_MANAGEMENT={endpoint:'/specialists',csrf:'fixture-csrf',ownerBinding:'fixture-owner'};
    window.VP3_PROFILE_WORKSPACE_V1={endpoint:'/workspace',csrf:'fixture-csrf',profileUrl:'/profile-agent.php',chatUrl:'/chat.php'};
    window.fixtureScope={owner:1,agent:7,cid:11,binding:'fixture-owner',hasChat:true};</script>
    ${scripts.map(file=>`<script src="/${file}"></script>`).join('')}
    <script>window.profileWorkspace=VP3ProfileWorkspaceV1.mountWorkspace(document.getElementById('workspaceHost'),{scope:()=>({...fixtureScope}),selection:{tab:'conversations',publicConversationId:1}});</script></body></html>`});
});
const panel=()=>page.locator('#workspaceHost'),reply=()=>panel().locator('[data-profile-reply-body]');
const button=label=>panel().getByRole('button',{name:label,exact:true});
const preparationCalls=()=>calls.filter(call=>call.path==='workspace'&&call.payload.action==='draft_prepare');
const mutationCalls=()=>calls.filter(call=>call.method==='POST');
async function ready(){await reply().waitFor();await page.waitForFunction(()=>window.VP3SpecialistManagement?.snapshot()?.state?.specialists?.length===1);}
async function closeSettings(){await page.locator('#chatSettingsModal .chat-settings-dialog [data-close-chat-settings]').first().click();}
async function openSettings(){await button('Open Profile specialist settings').click();await page.locator('#chatSettingsModal').waitFor({state:'visible'});await page.locator('[data-sm1-heading]').waitFor();}
async function toggleEnabled(){
  if(!await page.locator('[data-specialist-toggle="profile"]').isVisible())await page.getByRole('button',{name:'All specialists',exact:false}).click();
  await page.locator('[data-specialist-toggle="profile"]').check();await page.waitForFunction(()=>VP3SpecialistManagement.snapshot()?.state?.specialists[0].enabled===true);
}
async function refreshPolicy(){await page.evaluate(()=>VP3SpecialistManagement.refresh({quiet:true}));}
try{
  await page.goto(origin);await ready();
  check(await button('Prepare private draft').isDisabled(),'disabled private specialist disables draft preparation');
  check((await panel().innerText()).includes('Turn on the private Profile specialist in Chat Settings'),'disabled specialist has an actionable explanation');
  await reply().fill('My manual answer remains available.');
  check(!await button('Send reply to visitor').isDisabled(),'manual owner reply stays enabled while private specialist is off');
  await openSettings();
  check((await page.locator('[data-sm1-heading]').innerText()).includes('Profile'),'shortcut opens the existing exact Profile specialist settings');
  check(!await page.locator('[data-specialist-toggle="profile"]').isChecked()&&mutationCalls().length===0,'opening settings never activates a specialist or sends a visitor message');
  await closeSettings();
  check(await reply().inputValue()==='My manual answer remains available.','settings navigation preserves typed manual reply');
  const reads=calls.filter(call=>call.path==='workspace').length;await refreshPolicy();await refreshPolicy();
  check(calls.filter(call=>call.path==='workspace').length===reads,'unchanged roster refresh does not replace the active reply editor');
  await button('Send reply to visitor').click();
  await page.waitForFunction(()=>document.querySelector('[data-profile-reply-body]')?.value==='');
  check(calls.filter(call=>call.payload.action==='conversation_action').length===1&&preparationCalls().length===0,'manual reply remains an explicit exact-conversation action with no inference request');

  await openSettings();await toggleEnabled();await closeSettings();
  await page.waitForFunction(()=>[...document.querySelectorAll('#workspaceHost button')].some(button=>button.textContent==='Prepare private draft'&&!button.disabled));
  check(preparationCalls().length===0,'enabling private specialist only refreshes source availability');
  await reply().fill('Keep this owner-written reply while checking assistance.');nextPrepare='deny';
  await button('Prepare private draft').click();await panel().getByText('This preparation was stopped. It will not resume automatically.',{exact:true}).waitFor();
  const denied=preparationCalls().at(-1).payload;
  check((await panel().innerText()).includes('Turn on the private Profile specialist')&&await button('Retry saved preparation').count()===0,'scoped policy denial is terminal and does not offer old-request retry');
  check(await reply().inputValue()==='Keep this owner-written reply while checking assistance.'&&!await button('Send reply to visitor').isDisabled(),'late specialist denial preserves manual text and reply access');
  check(dispatches===0,'blocked preparation does not claim an inference dispatch');
  await openSettings();await page.waitForFunction(()=>VP3SpecialistManagement.snapshot()?.state?.specialists[0].enabled===false);
  check(!await page.locator('[data-specialist-toggle="profile"]').isChecked(),'settings shortcut refreshes stale specialist state after denial');
  await toggleEnabled();await closeSettings();
  await button('Prepare a new draft').waitFor();
  check(preparationCalls().length===1&&(await panel().innerText()).includes('available now'),'re-enabling exposes a fresh explicit action without resuming the failed preparation');
  check(await reply().inputValue()==='Keep this owner-written reply while checking assistance.','availability refresh preserves the owner-written reply');
  await button('Prepare a new draft').click();await panel().getByText('Private draft ready to review.',{exact:true}).waitFor();
  const fresh=preparationCalls().at(-1).payload;
  check(fresh.prepare_request_id!==denied.prepare_request_id&&fresh.supersedes_request_id===denied.prepare_request_id,'fresh preparation uses a new request ID and exact superseded request');
  check(dispatches===1&&await reply().inputValue()==='Keep this owner-written reply while checking assistance.','fresh successful assistance never overwrites typed owner text');

  await button('Use saved draft').click();const preservedDraft=await reply().inputValue();
  policy={enabled:false,reason:'user_disabled',revision:policy.revision+1};await refreshPolicy();
  await panel().getByText('Private Profile specialist settings or availability changed after this draft was prepared. Review the saved text before using it as your manual reply.',{exact:true}).waitFor();
  check(await reply().inputValue()===preservedDraft&&await button('Send reply to visitor').isDisabled()
    &&!(await panel().innerText()).includes('The conversation changed after this text was started.'),
    'specialist-only change preserves linked draft text and asks for manual review with the correct reason');
  await button('Use this text for the current reply').click();
  check(!await button('Send reply to visitor').isDisabled()&&await reply().inputValue()===preservedDraft,'explicit manual review restores send access without discarding the saved text');
  await button('Send reply to visitor').click();await page.waitForFunction(()=>document.querySelector('[data-profile-reply-body]')?.value==='');
  const manual=calls.filter(call=>call.payload.action==='conversation_action').at(-1).payload;
  check(manual.message===preservedDraft&&!('prepare_request_id' in manual)&&dispatches===1,
    'reviewed saved text sends as a manual owner reply with no draft authority or new inference');

  policy={enabled:true,reason:'',revision:policy.revision+1};
  drafts.clear();dispatches=0;nextPrepare='lose';await page.reload();await ready();
  await button('Prepare private draft').click();await button('Retry saved preparation').waitFor();
  const lost=preparationCalls().at(-1).payload;check(await button('Prepare private draft').isDisabled(),'unknown transport outcome blocks a competing new preparation');
  await button('Retry saved preparation').click();await panel().getByText('Private draft ready to review.',{exact:true}).waitFor();
  check(JSON.stringify(preparationCalls().at(-1).payload)===JSON.stringify(lost)&&dispatches===1,'unknown outcome recovery retries the identical saved request without another dispatch');

  drafts.clear();policy={enabled:false,reason:'account_disabled',revision:policy.revision+1};await page.reload();await ready();
  check((await panel().innerText()).includes('disabled for your account by an administrator'),'administrator denial explains who can resolve availability');
  check(!await reply().isDisabled(),'administrator specialist setting does not disable manual reply input');
  policy.reason='unexpected_policy';policy.revision++;await refreshPolicy();
  await panel().getByText('Private Profile specialist availability could not be verified. Check its settings before preparing a new draft.',{exact:true}).waitFor();
  check(!(await panel().innerText()).includes('specialist_unexpected_policy'),'unknown policy reason uses safe plain copy rather than exposing a raw code');

  policy={enabled:false,reason:'user_disabled',revision:policy.revision+1};await refreshPolicy();
  await panel().getByText('Turn on the private Profile specialist in Chat Settings to prepare a reply draft.',{exact:true}).waitFor();
  await reply().fill('Mobile owner reply stays in this conversation.');await page.setViewportSize({width:320,height:900});
  const layout=await panel().evaluate(host=>({overflow:host.scrollWidth>host.clientWidth+1,
    nested:[...host.querySelectorAll('*')].some(element=>element.tagName!=='TEXTAREA'&&['auto','scroll'].includes(getComputedStyle(element).overflowY)&&element.scrollHeight>element.clientHeight+1)}));
  check(!layout.overflow&&!layout.nested,'320px draft explanation and actions fit without adding a nested scroller');
  const tabs=await panel().locator('.vp3-profile-tabs button').evaluateAll(buttons=>buttons.map(button=>{
    const bounds=button.getBoundingClientRect(),style=getComputedStyle(button),range=document.createRange();range.selectNodeContents(button);
    const text=range.getBoundingClientRect();
    return {label:button.textContent,width:bounds.width,scrollWidth:button.scrollWidth,clientWidth:button.clientWidth,
      labelWidth:text.width,labelFits:text.left>=bounds.left+parseFloat(style.paddingLeft)-1&&text.right<=bounds.right-parseFloat(style.paddingRight)+1};
  }));
  check(tabs.every(tab=>tab.scrollWidth<=tab.clientWidth+1&&tab.labelFits),'320px navigation labels fit their buttons without clipping: '+JSON.stringify(tabs));
  mkdirSync('artifacts/profile-owner-draft-specialist',{recursive:true});
  await page.screenshot({path:'artifacts/profile-owner-draft-specialist/narrow-availability.png',fullPage:true});
  await openSettings();
  const settingsBounds=await page.locator('#chatSettingsModal .chat-settings-dialog').boundingBox();
  check(settingsBounds&&settingsBounds.x>=0&&settingsBounds.x+settingsBounds.width<=321,'existing specialist settings remain inside the narrow viewport');
  await closeSettings();await page.setViewportSize({width:1280,height:1000});
  await page.screenshot({path:'artifacts/profile-owner-draft-specialist/desktop-availability.png',fullPage:true});

  policy={enabled:true,reason:'',revision:policy.revision+1};await refreshPolicy();
  await page.waitForFunction(()=>[...document.querySelectorAll('#workspaceHost button')].some(button=>button.textContent==='Prepare private draft'&&!button.disabled));
  const gate={started:defer(),release:defer()};heldThread=gate;
  const old=page.evaluate(()=>profileWorkspace.refresh());await gate.started.promise;
  policy={enabled:false,reason:'platform_disabled',revision:policy.revision+1};await refreshPolicy();
  await panel().getByText('Private Profile drafting is disabled by the site administrator.',{exact:true}).waitFor();
  gate.release.resolve();await old;
  check(await button('Prepare private draft').isDisabled()&&await reply().inputValue()==='Mobile owner reply stays in this conversation.','late earlier availability response cannot override current denial or lose owner text');
  const foreignBefore=calls.filter(call=>call.path==='workspace').length;
  await page.evaluate(()=>window.dispatchEvent(new CustomEvent('vp3:specialist-management-updated',{detail:{ownerBinding:'another-owner',state:{revision:'foreign',specialists:[{id:'profile',active:true}]}}})));
  check(calls.filter(call=>call.path==='workspace').length===foreignBefore,'another account settings event cannot refresh or authorize this conversation');
  const stale={started:defer(),release:defer()};heldThread=stale;const oldAccount=page.evaluate(()=>profileWorkspace.refresh());await stale.started.promise;
  await page.evaluate(()=>{fixtureScope.owner=2;fixtureScope.binding='new-account';return profileWorkspace.refresh();});stale.release.resolve();await oldAccount;
  check(await reply().count()===0&&!(await panel().innerText()).includes('Exact visitor question'),'account switch withholds an in-flight private conversation and editor');
  check(errors.length===0,'production workspace and settings render without uncaught browser errors: '+errors.join('; '));
  console.log('PROFILE_OWNER_DRAFT_SPECIALIST_BROWSER_V1=PASS ('+checks+' checks)');
}finally{heldThread?.release.resolve();await browser.close();}
