import assert from 'node:assert/strict';
import fs from 'node:fs';
import path from 'node:path';
import http from 'node:http';
import {execFileSync} from 'node:child_process';
import {createRequire} from 'node:module';
const {chromium}=createRequire(import.meta.url)(process.env.VP3_PLAYWRIGHT_MODULE||'playwright');
const root=path.resolve(new URL('..',import.meta.url).pathname),php=process.env.PHP_BINARY||'php';
const id='10000000-0000-4000-8000-000000000001',other='20000000-0000-4000-8000-000000000002';
const canvas={id,title:'Workshop checklist',agent_id:0,conversation_id:42,active_revision:1,draft_revision:2,hidden:false};
const checklist={html:'<h1>Workshop checklist</h1><label><input id="ready" type="checkbox"> Ready</label><p id="result"></p>',css:'h1{color:#187561}',js:"CanvasUI.checked('#ready',Boolean(CanvasData.get().ready));CanvasUI.on('#ready','change',async ({checked})=>{await CanvasData.save({ready:checked});CanvasUI.text('#result','Saved in app');});"};
const invaders={html:'<main class="game"><h1>Inbox Invaders</h1><div class="scoreboard"><span>Score: <strong id="score">0</strong></span><span>Lives: <strong>3</strong></span><span>Wave: <strong>1</strong></span></div><section class="arena" aria-label="Inbox Invaders game"><div class="enemies"><span>✉</span><span>✉</span><span>✉</span></div><div class="ship">▲</div></section><p>Clear your inbox, one wave at a time.</p><button id="fire">Fire</button></main>',css:'.game{min-height:100%;box-sizing:border-box;padding:24px;text-align:center;background:#11172d;color:#f6f8ff;font-family:monospace}.game h1{margin:0 0 20px;font-size:28px}.scoreboard{display:flex;justify-content:space-around;gap:8px;font-size:14px}.scoreboard strong{color:#ffe568}.arena{height:240px;background:radial-gradient(circle at 20% 30%,#a5d6e8 1px,transparent 2px),radial-gradient(circle at 80% 70%,#b9dfe7 1px,transparent 2px);background-size:70px 90px;border-bottom:1px solid #39516c;display:flex;flex-direction:column;justify-content:space-between;padding:24px 12px 0}.enemies{display:flex;justify-content:space-around;font-size:46px}.ship{color:#65efd7;font-size:52px}.game button{padding:10px 24px;border:0;border-radius:8px;background:#65efd7;color:#112822}',js:`const enemySpeed = 2.5;
const enemyRows = 1;
let wave = 1;
let score = 0;
let lives = 3;

function startWave() {
  const y = 80;
  const enemies = [];
  for (let i = 0; i < 3; i++) {
    enemies.push({
      x: 140 + i * 160,
      y,
      speed: enemySpeed * wave,
    });
  }
  return enemies;
}

const enemies = startWave();
CanvasUI.on('#fire', 'click', () => {
  score += 10;
  CanvasUI.text('#score', String(score));
});`};
let artifact=checklist;
let state={revision:'b'.repeat(64),value:{ready:false}},requests=[],chatRequests=[],phoneRequests=[],incomingDemo=false,incomingState='running';
let revisions=[];
function configureFixture(mode){
 canvas.agent_id=mode==='owner'?7:0;canvas.conversation_id=mode==='owner'?87:42;
 incomingDemo=mode==='incoming';incomingState='running';
 artifact=mode==='invaders'||incomingDemo?invaders:checklist;
 canvas.title=mode==='invaders'||incomingDemo?'Inbox Invaders':mode==='failed'?'Private Launch Checklist':'Workshop checklist';
 canvas.active_revision=mode==='failed'?2:1;canvas.draft_revision=mode==='failed'?null:2;
 revisions=[{id:2,status:mode==='failed'?'active':'draft',test_passed:mode==='failed',can_rollback:false,artifact,source_hash:'a'.repeat(64)},
  {id:1,status:mode==='failed'?'saved':'active',test_passed:mode!=='failed',can_rollback:false,artifact:mode==='failed'?{...artifact,js:'throw new Error("Fixture startup failure");'}:artifact,source_hash:'a'.repeat(64)}];
}
configureFixture('checklist');
const detail=(canvasId,revision)=>({canvas:canvasId===id?canvas:{...canvas,id:other,title:'Research notes',active_revision:null,draft_revision:1},revision:revisions.find(r=>r.id===(revision||1)),revisions,state,source_editor:{ready:true,can_edit:true}});
const shellMarkup=JSON.parse(execFileSync(php,[root+'/tests/fixtures/canvas-editor-shell-v2.php'],{encoding:'utf8'}));
const inertScripts=html=>html.replace(/<script\b[^>]*>[\s\S]*?<\/script>/gi,'');
const nativeForm=fs.readFileSync(root+'/chat-legacy-v108.php','utf8').match(/<form class="chat-composer" id="chatForm">[\s\S]*?<\/form>/)[0];
const assets=['chat.css','chat-media-v86.css','chat-media-v91.css','chat-media-v93.css','agent-proactive-v93.css','chat-v97.css','agent-composer-v1.css','agent-orb.css','agent-orb-particles.css','chat-coding-canvas-v1.css'];
const shellStyles=['chat-v100.css','chat-header-ui.css','member-page-scroll.css','agent-ui-v034.css','team-chat-v109.css','chat-rail-controls-v132.css','chat-specialist-rail-v1.css','chat-cognitive-presentation-v510.css','chat-tools.css'];
const scripts=['chat.js','chat-tools.js','coding-canvas-runtime-v1.js','coding-canvas-diff-v1.js','assets/vendor/acorn-8.19.0.js','coding-canvas-source-editor-v1.js','coding-canvas-live-source-v1.js','chat-coding-canvas-v1.js','agent-eyes-core.js','agent-orb-adapter.js','agent-orb.js','agent-orb-particles.js','phone-reply-composer-v1.js'];
function chatPage(fresh=false){return `<!doctype html><html><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">${assets.map(f=>'<link rel="stylesheet" href="/'+f+'">').join('')}</head><body class="sf-team-rail-active"><div class="chat-app">${inertScripts(shellMarkup.sidebar)}<div class="chat-sidebar-backdrop" id="chatSidebarBackdrop"></div><main class="chat-main">${inertScripts(shellMarkup.header)}<section class="chat-thread" id="chatThread"><div id="chatWelcome" hidden></div></section><div class="chat-composer-shell" id="chatComposerShell">${nativeForm}</div></main></div><aside id="sfOnlineRailV109" class="sf-online-rail-v109" data-agent-chat-rail><nav class="vp3-chat-specialist-rail" aria-label="VP3 specialists"><button aria-label="Messages">✉</button><button aria-label="Media">♫</button></nav></aside>${shellStyles.map(f=>'<link rel="stylesheet" href="/'+f+'">').join('')}<style>body.sf-team-rail-active .chat-main{padding-right:0!important}body.sf-team-rail-active .chat-thread,body.sf-team-rail-active .chat-composer-shell{padding-right:68px!important}@media(max-width:820px){.sf-online-rail-v109{display:none!important}body.sf-team-rail-active .chat-thread,body.sf-team-rail-active .chat-composer-shell{padding-right:0!important}}</style><script>window.STONEFELLOW_CHAT={userId:1,agentId:0,endpoint:'/fixture/chat-api',csrf:'fixture',initialView:'chat',initialConversationId:${fresh?0:42},workingAttentionBinding:'fixture-owner'};window.VP3_AGENT_PHONE_SHELL_V1={reply_endpoint:'/fixture/phone-reply',owner_id:1,binding:'fixture-owner',csrf:'fixture'};window.VP3_CODING_CANVAS_V1={endpoint:'/fixture/coding-api',csrf:'fixture',agentId:0};window.STONEFELLOW_NOTIFICATION_CENTER={};window.StonefellowPremiumVoiceV122={};window.VP3_ORB_CONFIG={ownerKey:'1',agentId:0,chatUrl:'/chat.php',csrf:'fixture',workingAttentionBinding:'fixture-owner'};</script>${scripts.map(f=>'<script src="/'+f+'" defer></script>').join('')}</body></html>`;}
const server=http.createServer(async(req,res)=>{
 const u=new URL(req.url,'http://fixture');
 if(u.pathname==='/canvases.php'){
  res.setHeader('Content-Type','text/html');try{res.end(execFileSync(php,[root+'/tests/fixtures/canvas-catalog-views-v2.php',u.searchParams.get('owner')||'1',u.searchParams.get('state')||''],{encoding:'utf8'}));}catch(error){res.statusCode=500;res.end(error.stdout||String(error));}return;
 }
 if(u.pathname==='/chat.php'){configureFixture(u.searchParams.get('demo'));res.setHeader('Content-Type','text/html');res.end(chatPage(u.searchParams.has('fresh')));return;}
 if(u.pathname==='/fixture/phone-reply'){let raw='';for await(const chunk of req)raw+=chunk;phoneRequests.push(JSON.parse(raw));res.setHeader('Content-Type','application/json');res.end(JSON.stringify({ok:true,reply_message_id:303}));return;}
 if(u.pathname==='/fixture/chat-api'||u.pathname==='/fixture/coding-api'){
  let raw='';for await(const chunk of req)raw+=chunk;const body=raw?JSON.parse(raw):{};
  res.setHeader('Content-Type','application/json');const send=data=>res.end(JSON.stringify({ok:true,...data}));
  if(u.pathname==='/fixture/chat-api'){
   chatRequests.push(body);
   if(body.action==='send'){send({conversation_id:42,agent_id:0,answer:'Actual main footer reply.',reply_message_id:202,actions:[],sources:[]});return;}
   send({conversation_id:42,agent_id:0,conversations:[],updates:[],messages:[],settings:{}});return;
  }
  requests.push(body);
  if(body.action==='list'){send({owner_id:1,canvases:[canvas,{...canvas,id:other,title:'Research notes',active_revision:null,draft_revision:1}],command_catalog:[]});return;}
  if(body.action==='resume'||body.action==='job'){send({job:incomingDemo?{run_id:77,conversation_id:42,canvas_id:id,state:incomingState,revision:null,operation:'repair',can_retry:incomingState==='failed',reason:incomingState==='failed'?'The model stopped before finishing the app because it reached its output limit.':'',model:{model:'fixture-coder'},live_source_available:true}:null});return;}
  if(body.action==='received_source'){send({received_source:{run_id:77,text:JSON.stringify({title:'Inbox Invaders',html:null,css:null,js:'CanvasUI.text("#score","20");'}),terminal:incomingState==='failed',stop_reason:incomingState==='failed'?'max_tokens':'',duration_ms:18000,can_recover:false}});return;}
  if(body.action==='open'){
   send(detail(body.canvas_id,body.revision));return;
  }
  if(body.action==='save_state'){state={revision:'c'.repeat(64),value:body.value};send({state});return;}
  if(['build','repair'].includes(body.action)){res.statusCode=422;res.end(JSON.stringify({ok:false,error:'Fixture rejection before provider admission.'}));return;}
  if(body.action==='recover'){send({job:null});return;}
  res.statusCode=422;res.end(JSON.stringify({ok:false,error:'Unexpected fixture action '+body.action}));return;
 }
 const f=path.resolve(root,'.'+u.pathname);if(f.startsWith(root+'/')&&fs.existsSync(f)&&fs.statSync(f).isFile()&&/\.(js|css)$/.test(f)){res.setHeader('Content-Type',f.endsWith('.css')?'text/css':'text/javascript');res.end(fs.readFileSync(f));return;}
 res.statusCode=404;res.end('Fixture resource not found');
});
await new Promise(resolve=>server.listen(0,'127.0.0.1',resolve));const origin='http://127.0.0.1:'+server.address().port;
const browser=await chromium.launch({headless:true,args:['--no-sandbox'],executablePath:process.env.PLAYWRIGHT_CHROMIUM_EXECUTABLE_PATH||undefined});
const page=await browser.newPage({viewport:{width:1440,height:1000}});page.setDefaultTimeout(12000);const errors=[],checks=[];
page.on('pageerror',e=>errors.push(e.message));const check=(value,name)=>{assert.ok(value,name);checks.push(name);console.log('PASS '+name);};
const out=process.env.VP3_CANVAS_VIEWS_SCREENSHOT_DIR||root+'/artifacts/canvas-views';fs.mkdirSync(out,{recursive:true});
const panel=page.locator('#chatCodingCanvasV1'),input=page.locator('#chatInput');
async function app(){await page.evaluate(({id})=>VP3CodingCanvasV1.open(id,1),{id});await panel.frameLocator('iframe').getByRole('heading',{name:'Workshop checklist'}).waitFor();}
async function popupPosition(wait=true){
 const measure=requireFit=>{
  const f=document.querySelector('#chatForm')?.closest('#chatComposerShell')||document.querySelector('.vp3-orb-bar'),p=document.querySelector('#vp3AgentChatPopup');
  const a=f.getBoundingClientRect(),b=p.getBoundingClientRect(),bar=(document.querySelector('#chatForm')||f).getBoundingClientRect();
  const value={footer:a.toJSON(),bar:bar.toJSON(),popup:b.toJSON(),center:Math.abs((bar.left+bar.width/2)-(b.left+b.width/2)),overflow:document.documentElement.scrollWidth>innerWidth};
  return requireFit&&!(value.center<2&&b.bottom<=a.top-7)?false:value;
 };
 if(wait&&await page.locator('#vp3AgentChatPopup').isVisible()){
  // Assert the exact snapshot that passed the real layout wait. A second
  // evaluate can otherwise race the next footer/ResizeObserver frame.
  const snapshot=await page.waitForFunction(measure,true);
  try{return await snapshot.jsonValue();}finally{await snapshot.dispose();}
 }
 return await page.evaluate(measure,false);
}
try{
 await page.goto(origin+'/canvases.php');await page.locator('.vp3-orb-bar').waitFor();
 const catalog=page.locator('[data-canvas-catalog]'),header=await page.locator('.chat-main>.chat-topbar').innerHTML(),sidebar=await page.locator('.workspace-main-sidebar').innerHTML();
 check(await catalog.getByRole('heading',{name:'My canvases'}).isVisible(),'The real catalog template renders the new view');
 check(await catalog.locator('[data-catalog-card]:visible').count()===4,'All view includes available apps and the built-in hardware workspace');
 await catalog.getByRole('button',{name:'Drafts',exact:true}).click();check(await catalog.locator('[data-catalog-card]:visible').count()===2,'Draft filtering uses real active/draft pointers');
 await catalog.getByRole('button',{name:'Hidden',exact:true}).click();check(await catalog.getByRole('heading',{name:'Hidden app'}).isVisible(),'Hidden apps remain discoverable without inventing an archive state');
 await catalog.getByRole('button',{name:'All',exact:true}).click();await catalog.getByRole('button',{name:'Favorite Workshop checklist',exact:true}).click();await catalog.getByRole('button',{name:'Favorites',exact:true}).click();check(await catalog.locator('[data-catalog-card]:visible').count()===1,'Favorite filtering works');
 await catalog.getByRole('button',{name:'List',exact:true}).click();await page.reload();await page.locator('.vp3-orb-bar').waitFor();await catalog.getByRole('button',{name:'Favorites',exact:true}).click();check(await catalog.locator('[data-catalog-card]:visible').count()===1&&await catalog.locator('[data-catalog-list]').getAttribute('data-layout')==='list','Catalog preferences survive reload for the same account');
 await page.goto(origin+'/canvases.php?owner=2');await page.locator('.vp3-orb-bar').waitFor();await catalog.getByRole('button',{name:'Favorites',exact:true}).click();check(await catalog.locator('[data-catalog-card]:visible').count()===0,'Other owners do not inherit favorite choices');
 await page.goto(origin+'/canvases.php');await page.locator('.vp3-orb-bar').waitFor();await catalog.getByRole('button',{name:'Grid',exact:true}).click();await catalog.getByRole('searchbox',{name:'Search canvases'}).fill('no match');check(await catalog.getByRole('heading',{name:'No matching canvases'}).isVisible(),'Catalog search has an actionable empty state');
 await catalog.getByRole('searchbox',{name:'Search canvases'}).fill('');check(await catalog.locator('img[onerror],script').count()===0,'Catalog titles remain escaped text');
 check(await page.locator('.chat-main>.chat-topbar').innerHTML()===header&&await page.locator('.workspace-main-sidebar').innerHTML()===sidebar,'Catalog enhancement preserves the existing header and sidebar');
 check(await page.locator('.vp3-orb-bar').count()===1&&await page.locator('.vp3-orb-bar textarea').count()===1,'The catalog uses the existing Orb footer without another composer');
 await page.screenshot({path:out+'/catalog-desktop.png',fullPage:true});
 for(const width of [390,320]){await page.setViewportSize({width,height:900});check(await page.evaluate(()=>document.documentElement.scrollWidth<=innerWidth),'Catalog and existing footer fit '+width+'px');await page.screenshot({path:out+'/catalog-'+width+'.png',fullPage:true});}
 await page.setViewportSize({width:1440,height:1000});
 // A single named agent saved an app before the owner returned to an older system Main Feed.
 await page.goto(origin+'/chat.php?demo=owner');
 const savedApp=page.getByRole('group',{name:'Saved Canvas apps'}).getByRole('button',{name:'Workshop checklist'});
 await savedApp.waitFor();
 await input.fill('Keep this Main Feed draft');
 await savedApp.click();
 await panel.frameLocator('iframe').getByRole('heading',{name:'Workshop checklist'}).waitFor();
 const opened=requests.filter(r=>r.action==='open').at(-1);
 check(opened.canvas_id===id&&opened.agent_id===7&&opened.conversation_id===87,'Main Feed opens the exact private app saved under the named identity');
 check(await input.inputValue()==='Keep this Main Feed draft'&&await page.evaluate(()=>STONEFELLOW_CHAT_CONTINUITY.conversationId()===42&&STONEFELLOW_CHAT.agentId===0),'Opening an app in place preserves the active Main Feed and draft');
 check(!chatRequests.some(r=>r.action==='new')&&page.context().pages().length===1,'No chat or extra browser tab is created');
 await panel.getByRole('button',{name:'Edit app',exact:true}).click();
 await panel.locator('option[value="'+id+'"]').first().waitFor({state:'attached'});
 check(await panel.locator('option[value="'+id+'"]').first().textContent()==='Workshop checklist','The saved canvas picker uses the same account library');
 await page.goto(origin+'/chat.php?demo=owner&canvas_id='+id+'&canvas_revision=1&canvas_edit=1');
 await panel.frameLocator('iframe').getByRole('heading',{name:'Workshop checklist'}).waitFor();
 check(requests.filter(r=>r.action==='open').at(-1).agent_id===7,'A cold catalog edit link resolves the same app before opening it');
 requests.length=0;chatRequests.length=0;
 await page.goto(origin+'/chat.php');await page.waitForFunction(()=>window.VP3CodingCanvasV1&&window.VP3AgentOrb&&STONEFELLOW_CHAT_CONTINUITY?.isReady());
 await page.locator('.chat-main>.chat-topbar').evaluate(el=>window.originalVp3Header=el);await page.locator('.workspace-main-sidebar').evaluate(el=>window.originalVp3Sidebar=el);
 const mainHeader=await page.locator('.chat-main>.chat-topbar').innerHTML(),mainSidebar=await page.locator('.workspace-main-sidebar').evaluate(el=>el.querySelector('strong').outerHTML),footerForm=await page.locator('#chatForm').evaluate(el=>({className:el.className,children:[...el.children].filter(c=>c.id!=='chatStopButton').map(c=>[c.tagName,c.id,c.className])}));
 await input.fill('Keep my normal chat draft.');await app();
 check(await input.isVisible()&&await input.inputValue()==='Keep my normal chat draft.','Open apps preserve the actual chat footer and its draft');
 const shellGeometry=await panel.evaluate(el=>({panel:el.getBoundingClientRect().toJSON(),footer:document.querySelector('#chatComposerShell').getBoundingClientRect().toJSON(),rail:document.querySelector('#sfOnlineRailV109').getBoundingClientRect().toJSON(),preview:el.querySelector('.vp3-coding-canvas-preview').getBoundingClientRect().toJSON(),main:getComputedStyle(el.parentElement).gridTemplateRows,footerPosition:getComputedStyle(document.querySelector('#chatComposerShell')).position}));console.log('FULL SHELL GEOMETRY',JSON.stringify(shellGeometry));
 check(shellGeometry.panel.right<=shellGeometry.rail.left&&shellGeometry.preview.height>=400,'Full production shell keeps the app inside the specialist rail with a usable preview');
 check(await panel.getAttribute('data-mode')==='app'&&await panel.locator('.vp3-canvas-files').isVisible()===false,'The open app view has no editor file rail or prompt');
 await panel.locator('iframe').evaluate(el=>el.dataset.retained='active-frame');await page.evaluate(()=>VP3AgentOrb.open());await page.locator('#vp3AgentChatPopup').waitFor({state:'visible'});
 check(await panel.isVisible()&&await panel.locator('iframe').getAttribute('data-retained')==='active-frame','Opening the existing chat popup keeps the active app mounted');
 let pos=await popupPosition();check(pos.center<2&&pos.popup.bottom<=pos.footer.top-7,'The chat popup is centered above the actual existing footer: '+JSON.stringify(pos));
 check(await page.locator('#vp3AgentChatPopup #chatThread').count()===1&&await page.locator('#vp3AgentChatPopup #chatForm').count()===0,'The popup reuses the current transcript while the only composer stays in the footer');
 await page.locator('#sendChatButton').click();await page.getByText('Actual main footer reply.',{exact:true}).waitFor();
 check(chatRequests.some(r=>r.action==='send')&&await panel.isVisible(),'Ordinary Chat sends and receives through the real runtime while the app stays open');
 await page.getByRole('button',{name:'Close Agent Chat',exact:true}).click();await input.fill('Chat from the running app');await page.locator('#sendChatButton').click();await page.locator('#vp3AgentChatPopup').waitFor({state:'visible'});check(await panel.isVisible(),'Sending ordinary Chat from an app opens the existing popup without closing the app');
 await page.waitForFunction(()=>!document.querySelector('#sendChatButton').disabled);
 await page.getByRole('button',{name:'Close Agent Chat',exact:true}).click();await input.fill('Unsent normal draft');await panel.getByRole('button',{name:'Edit app',exact:true}).click();
 const mode=panel.getByLabel('Canvas input mode');await mode.selectOption('repair');check(await input.inputValue()==='','Selecting edit mode parks the ordinary Chat draft');
 await input.fill('Make headings teal.');await mode.selectOption('chat');check(await input.inputValue()==='Unsent normal draft','Returning to Agent chat restores the ordinary draft');
 await mode.selectOption('repair');check(await input.inputValue()==='Make headings teal.','Canvas instructions are kept separately in the same input');
 await page.locator('#sendChatButton').click();await panel.getByRole('status').filter({hasText:'Fixture rejection before provider admission.'}).first().waitFor({state:'attached'});
 check(requests.filter(r=>r.action==='repair').length===1&&requests.find(r=>r.action==='repair').canvas_id===id&&requests.find(r=>r.action==='repair').revision===1,'Edit sends once to the exact reviewed Canvas/version, not ordinary Chat');
 check(await input.inputValue()==='Make headings teal.','Rejected requests preserve the instruction');
 await page.evaluate(()=>VP3PhoneReplyComposer.begin({type:'phone_owner_reply',device_id:'f'.repeat(32),request_id:'30000000-0000-4000-8000-000000000003',agent_id:0,conversation_id:42,message_id:99},'Connected iPhone','Test message'));
 await input.fill('Reply to the connected phone.');await panel.getByRole('tab',{name:'Split',exact:true}).click();
 check(await input.getAttribute('aria-label')==='Message to Connected iPhone'&&await input.getAttribute('maxlength')==='1000','Canvas controls respect an existing phone reply target and its input limits');
 await page.locator('#sendChatButton').click();await page.waitForFunction(()=>!VP3PhoneReplyComposer.target());
 check(phoneRequests.length===1&&requests.filter(r=>r.action==='repair').length===1&&await input.inputValue()==='Make headings teal.','A phone reply sends through its native endpoint and restores the Canvas instruction');
 await panel.getByLabel('Version',{exact:true}).selectOption('2');await page.waitForFunction(()=>document.querySelector('.vp3-coding-canvas-version-status').textContent.includes('Reviewing version 2'));check(await input.inputValue()==='','Changing versions does not retarget an unsent instruction');
 await panel.getByLabel('Version',{exact:true}).selectOption('1');await page.waitForFunction(()=>document.querySelector('.vp3-coding-canvas-version-status').textContent.includes('Reviewing version 1'));check(await input.inputValue()==='Make headings teal.','Returning to a version restores its own unsent instruction');
 await panel.getByRole('tab',{name:'Split',exact:true}).click();check(await panel.locator('.vp3-coding-canvas-source').isVisible()&&await panel.locator('.vp3-coding-canvas-preview').isVisible(),'Split view keeps both source and the existing sandboxed preview available');
 check(await page.locator('#chatForm').evaluate(el=>JSON.stringify({className:el.className,children:[...el.children].filter(c=>c.id!=='chatStopButton').map(c=>[c.tagName,c.id,c.className])}))===JSON.stringify(footerForm),'The existing footer markup, controls and layout classes are retained');
 check(await panel.locator('.vp3-coding-source-input').count()===1&&await panel.getByLabel('Canvas instruction').count()===0&&await page.locator('#chatForm').count()===1,'Canvas instructions use only the existing footer field; source and permission fields retain their own purposes');
 const editorGeometry=await panel.evaluate(el=>({right:el.getBoundingClientRect().right,rail:document.querySelector('#sfOnlineRailV109').getBoundingClientRect().left,preview:el.querySelector('.vp3-coding-canvas-preview').getBoundingClientRect().height,source:el.querySelector('.vp3-coding-canvas-source').getBoundingClientRect().height}));check(editorGeometry.right<=editorGeometry.rail&&editorGeometry.preview>=300&&editorGeometry.source>=300,'Full-shell editor fits beside the visible specialist rail and uses its content height');
 await page.screenshot({path:out+'/editor-desktop.png',fullPage:true});
 await panel.getByRole('button',{name:'Open app',exact:true}).click();await panel.frameLocator('iframe').getByRole('heading',{name:'Workshop checklist'}).waitFor();
 for(const width of [1440,768,390,320]){
  await page.setViewportSize({width,height:900});await page.evaluate(()=>VP3AgentOrb.open());await page.waitForTimeout(80);pos=await popupPosition();
  check(!pos.overflow&&pos.popup.left>=-1&&pos.popup.right<=width+1&&pos.popup.bottom<=pos.footer.top-6&&pos.footer.bottom<=900+1,'Existing footer and anchored popup fit at '+width+'px');
  await page.getByRole('button',{name:'Close Agent Chat',exact:true}).click();check(await panel.isVisible()&&await input.isVisible(),'App and existing footer stay usable at '+width+'px');
  await page.screenshot({path:out+'/app-'+width+'.png',fullPage:true});
 }
 await panel.getByRole('button',{name:'Edit app',exact:true}).click();await panel.getByRole('tab',{name:'Split',exact:true}).click();
 check(await page.evaluate(()=>{const a=document.querySelector('.vp3-canvas-files').getBoundingClientRect(),b=document.querySelector('.vp3-coding-canvas-editor-content').getBoundingClientRect();return document.documentElement.scrollWidth<=innerWidth&&a.bottom<=b.top;})&&await input.isVisible(),'Mobile Split editor stacks files above the preview without overlap and keeps the existing footer available');await page.screenshot({path:out+'/editor-320.png',fullPage:true});
 check(await page.evaluate(()=>document.querySelector('.chat-main>.chat-topbar')===originalVp3Header&&document.querySelector('.workspace-main-sidebar')===originalVp3Sidebar),'Editor/app changes retain the original member header and left navigation elements through responsive native controls');
 await page.evaluate(()=>VP3AgentOrb.open());await page.evaluate(()=>{window.VP3ParticipantContinuity={selectedContext:()=>({participant_id:8})};window.dispatchEvent(new Event('vp3:participant-selection-changed'));});await page.getByRole('button',{name:'Close Agent Chat',exact:true}).click();
 check(await panel.isVisible()===false&&await page.locator('#chatThread').getAttribute('data-view')==='chat','Closing a popup after participant/context changes cannot revive a private Canvas');
 await page.evaluate(()=>{localStorage.clear();sessionStorage.clear();});await page.goto(origin+'/chat.php?fresh=1');
 await page.waitForFunction(()=>window.VP3CodingCanvasV1&&STONEFELLOW_CHAT_CONTINUITY?.isReady());
 await input.fill('Fresh ordinary Chat draft');await page.getByRole('button',{name:'Code / App Canvas',exact:true}).click();
 await panel.getByLabel('Canvas input mode').selectOption('build');await input.fill('Create a fresh checklist.');await page.locator('#sendChatButton').click();
 await panel.getByText('Fixture rejection before provider admission.',{exact:true}).waitFor();
 check(chatRequests.filter(r=>r.action==='first_chat').length===1&&!chatRequests.some(r=>r.action==='new')&&requests.filter(r=>r.action==='build').length===1&&requests.find(r=>r.action==='build').conversation_id===42&&await input.inputValue()==='Create a fresh checklist.','The first build reuses the existing conversation and keeps its instruction on rejected admission');
 await panel.getByLabel('Canvas input mode').selectOption('chat');check(await input.inputValue()==='Fresh ordinary Chat draft','First-conversation creation preserves the ordinary Chat draft separately');
 await page.setViewportSize({width:1280,height:800});
 const emptyLayout=await panel.evaluate(el=>{const pane=el.getBoundingClientRect(),empty=el.querySelector('.vp3-coding-canvas-empty').getBoundingClientRect(),options=el.querySelector('.vp3-canvas-editor-options').getBoundingClientRect();return {pane:pane.toJSON(),empty:empty.toJSON(),options:options.toJSON(),scrollable:getComputedStyle(el).overflowY==='auto',innerScrollable:getComputedStyle(el.querySelector('.vp3-coding-canvas-editor-content')).overflowY==='auto'};});
 check((emptyLayout.options.bottom<=emptyLayout.pane.bottom||emptyLayout.scrollable||emptyLayout.innerScrollable)&&emptyLayout.empty.height>=160,'A new Canvas keeps build/recovery controls reachable in a smaller desktop window: '+JSON.stringify(emptyLayout));
 await panel.getByRole('button',{name:'Build new',exact:true}).scrollIntoViewIfNeeded();
 check(await panel.getByRole('button',{name:'Build new',exact:true}).evaluate(el=>el.getBoundingClientRect().bottom<=document.querySelector('#chatComposerShell').getBoundingClientRect().top)&&await input.isVisible(),'New-build controls can scroll into view above the existing footer');
 await page.setViewportSize({width:1440,height:1000});await page.goto(origin+'/chat.php?demo=invaders');
 await page.waitForFunction(()=>window.VP3CodingCanvasV1&&STONEFELLOW_CHAT_CONTINUITY?.isReady());
 await page.evaluate(({id})=>VP3CodingCanvasV1.open(id,1),{id});
 await panel.frameLocator('iframe').getByRole('heading',{name:'Inbox Invaders'}).waitFor();
 await panel.frameLocator('iframe').getByRole('button',{name:'Fire',exact:true}).click();
 await panel.frameLocator('iframe').locator('#score').getByText('10',{exact:true}).waitFor();
 await panel.getByRole('button',{name:'Edit app',exact:true}).click();await panel.getByRole('tab',{name:'Split',exact:true}).click();
 await panel.getByRole('button',{name:'app.js',exact:true}).click();
 check(await panel.getByLabel('JavaScript source',{exact:true}).inputValue()===invaders.js,'Reference-style editor shows real formatted source beside a working sandboxed app');
 for(const viewport of [{width:1920,height:1080},{width:1536,height:864},{width:1280,height:800},{width:1440,height:1000}]){
  await page.setViewportSize(viewport);await page.waitForFunction(()=>{const p=document.querySelector('#chatCodingCanvasV1').getBoundingClientRect(),r=document.querySelector('#sfOnlineRailV109').getBoundingClientRect(),f=document.querySelector('#chatComposerShell').getBoundingClientRect();return Math.abs(p.right-r.left)<2&&Math.abs(p.bottom-f.top)<2;});
  const layout=await panel.evaluate(el=>{const bounds=el.getBoundingClientRect(),rail=document.querySelector('#sfOnlineRailV109').getBoundingClientRect(),source=el.querySelector('.vp3-coding-canvas-source').getBoundingClientRect(),preview=el.querySelector('.vp3-coding-canvas-preview').getBoundingClientRect(),code=el.querySelector('.vp3-coding-source-field').getBoundingClientRect();return {codeHeight:Math.max(0,Math.min(source.bottom,code.bottom)-Math.max(source.top,code.top)),width:bounds.width,source:source.toJSON(),preview:preview.toJSON(),rail:rail.width,overflow:document.documentElement.scrollWidth>innerWidth,clipped:[...el.querySelectorAll('.vp3-coding-canvas-header button')].filter(n=>n.getClientRects().length).some(n=>{const r=n.getBoundingClientRect();return r.left<bounds.left||r.right>bounds.right;})};});
  check(!layout.overflow&&!layout.clipped&&layout.rail>0&&layout.source.height>=240&&layout.preview.height>=240&&layout.codeHeight>=100&&layout.source.right<=layout.preview.left,'Code, preview, header controls and retained specialist rail fit '+viewport.width+' × '+viewport.height+': '+JSON.stringify(layout));
  await page.screenshot({path:out+'/editor-invaders-'+viewport.width+'.png',fullPage:true});
 }
 await page.setViewportSize({width:1280,height:800});await panel.locator('.vp3-coding-canvas-editor-controls > summary').click();
 const expandedLayout=await panel.evaluate(el=>({source:el.querySelector('.vp3-coding-canvas-source').getBoundingClientRect().height,preview:el.querySelector('.vp3-coding-canvas-preview').getBoundingClientRect().height,footer:document.querySelector('#chatComposerShell').getBoundingClientRect().bottom}));
 check(expandedLayout.source>=240&&expandedLayout.preview>=240&&expandedLayout.footer<=801,'Expanded recovery keeps code and preview usable above the native footer: '+JSON.stringify(expandedLayout));
 await panel.locator('.vp3-canvas-app-tools > summary').click();
 check(await panel.locator('.vp3-coding-canvas-source').evaluate(el=>el.getBoundingClientRect().height>=240)&&await input.isVisible(),'Expanded app settings and recovery can coexist without collapsing the editor');
 await page.screenshot({path:out+'/editor-expanded-tools-1280.png',fullPage:true});
 await panel.getByRole('button',{name:'Open app',exact:true}).click();await panel.frameLocator('iframe').getByRole('heading',{name:'Inbox Invaders'}).waitFor();
 check(await panel.locator('.vp3-coding-canvas-preview').evaluate(el=>el.getBoundingClientRect().height>=350)&&!await panel.locator('.vp3-canvas-editor-options').isVisible()&&await input.isVisible(),'Leaving expanded tools for the running app restores its full native content row');
 await page.setViewportSize({width:1440,height:1000});
 const beforeFailureRequests=requests.filter(r=>['build','repair'].includes(r.action)).length;
 await page.goto(origin+'/chat.php?demo=failed');await page.waitForFunction(()=>window.VP3CodingCanvasV1&&STONEFELLOW_CHAT_CONTINUITY?.isReady());
 await page.evaluate(({id})=>VP3CodingCanvasV1.open(id,1),{id});await panel.locator('.vp3-coding-canvas-preview-error').waitFor();
 await panel.getByRole('button',{name:'Edit app',exact:true}).click();await panel.getByRole('tab',{name:'Split',exact:true}).click();await panel.locator('.vp3-coding-canvas-preview-error').waitFor();
 const failedLayout=await panel.evaluate(el=>({source:el.querySelector('.vp3-coding-canvas-source').getBoundingClientRect().height,preview:el.querySelector('.vp3-coding-canvas-preview').getBoundingClientRect().height,badges:el.querySelector('.vp3-canvas-revision-badges').textContent,error:el.querySelector('.vp3-coding-canvas-preview-error').textContent,stages:el.querySelectorAll('.vp3-coding-canvas-stages').length}));
 check(failedLayout.source>=300&&failedLayout.preview>=300&&failedLayout.badges.includes('v2 Active')&&failedLayout.error.length>0&&failedLayout.stages===0&&await panel.getByLabel('Version',{exact:true}).inputValue()==='1','A saved-version startup error keeps full editor height, actual active revision and its error visible without a Build/Test/Use row');
 check(requests.filter(r=>['build','repair'].includes(r.action)).length===beforeFailureRequests,'Opening a broken saved app does not silently start a metered build or repair');
 await page.screenshot({path:out+'/editor-failed-saved-version.png',fullPage:true});
 await panel.getByRole('button',{name:'View working version',exact:true}).click();await panel.frameLocator('iframe').getByRole('heading',{name:'Workshop checklist'}).waitFor();
 check(await panel.getByLabel('Version',{exact:true}).inputValue()==='2'&&await input.isVisible(),'The real working-version control recovers the active app while retaining the native footer');
 await page.goto(origin+'/chat.php?demo=incoming');await page.waitForFunction(()=>window.VP3CodingCanvasV1&&STONEFELLOW_CHAT_CONTINUITY?.isReady());
 await page.evaluate(({id})=>VP3CodingCanvasV1.open(id,1),{id});await panel.frameLocator('iframe').getByRole('heading',{name:'Inbox Invaders'}).waitFor();
 await panel.getByRole('button',{name:'Edit app',exact:true}).click();await panel.getByRole('tab',{name:'Split',exact:true}).click();
 const incoming=panel.locator('.vp3-coding-live-source');await incoming.getByLabel('Live code language').selectOption('js');
 await incoming.getByLabel('Live generated source').getByText('CanvasUI.text("#score","20");',{exact:true}).waitFor();
 check(await panel.getByRole('tab',{name:'Incoming code',exact:true}).getAttribute('aria-selected')==='true'&&await panel.locator('.vp3-coding-canvas-editor-body .vp3-coding-live-source').count()===0,'An existing app receives new code in one tabbed source area without a lower duplicate');
 check((await page.locator('.vp3-coding-canvas-dock-status').textContent()).includes('Receiving code'),'The full native footer visibly reports a running edit');
 await panel.getByRole('tab',{name:'Saved v1',exact:true}).click();await panel.getByRole('button',{name:'app.js',exact:true}).click();
 check(await panel.getByLabel('JavaScript source',{exact:true}).inputValue()===invaders.js,'Saved source remains unchanged while incoming code is being written');
 await panel.getByRole('tab',{name:'Incoming code',exact:true}).click();
 const incomingLayout=await panel.evaluate(el=>({source:el.querySelector('.vp3-coding-canvas-source').getBoundingClientRect().height,preview:el.querySelector('.vp3-coding-canvas-preview').getBoundingClientRect().height,stages:el.querySelectorAll('.vp3-coding-canvas-stages').length}));
 check(incomingLayout.source>=300&&incomingLayout.preview>=300&&incomingLayout.stages===0,'Incoming code and the running app retain the main workspace height without the stage row');
 await page.screenshot({path:out+'/editor-incoming-canvas-v3.png',fullPage:true});
 incomingState='failed';await page.locator('.vp3-coding-canvas-dock-status').getByText('Coding Agent · Output limit reached · Review Incoming code',{exact:true}).waitFor();
 check(await panel.frameLocator('iframe').locator('#score').textContent()==='0','An interrupted response does not execute its incoming code or replace the active app');
 check(await incoming.getByLabel('Live generated source').textContent()==='CanvasUI.text("#score","20");','Failed runs retain the received code in its source tab');
 await page.setViewportSize({width:390,height:844});
 check(await page.locator('.vp3-coding-canvas-dock-status').isVisible()&&await input.isVisible()&&await page.evaluate(()=>document.documentElement.scrollWidth<=innerWidth+1),'The actual mobile footer keeps edit failures visible without horizontal overflow');
 await page.screenshot({path:out+'/editor-incoming-failed-mobile-v3.png',fullPage:true});
 check(errors.length===0,'No browser runtime errors: '+errors.join('; '));
 console.log('CANVAS_THREE_VIEWS_V2=PASS ('+checks.length+' checks)');
}catch(error){await page.screenshot({path:out+'/failure.png',fullPage:true}).catch(()=>{});console.log('UI geometry',await popupPosition(false).catch(()=>null));throw error;}finally{await browser.close();await new Promise(resolve=>server.close(resolve));}
