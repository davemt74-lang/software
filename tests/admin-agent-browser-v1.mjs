import assert from 'node:assert/strict';
import fs from 'node:fs';
import os from 'node:os';
import path from 'node:path';
import http from 'node:http';
import {execFileSync} from 'node:child_process';
import {createRequire} from 'node:module';
const {chromium}=createRequire(import.meta.url)(process.env.VP3_PLAYWRIGHT_MODULE||'playwright');
const root=path.resolve(new URL('..',import.meta.url).pathname),temp=fs.mkdtempSync(path.join(os.tmpdir(),'vp3-admin-agent-'));
for(const dir of ['admin','includes'])fs.mkdirSync(path.join(temp,dir));
for(const file of ['_header.php','_footer.php','_music-summary-v1.php','admin-header-standard-v1.css','admin-agent-v1.css'])fs.copyFileSync(path.join(root,'admin',file),path.join(temp,'admin',file));
for(const file of ['agent-orb.php','browser-usage-assets-v1.php','phone-workspace-ui-v1.php'])fs.copyFileSync(path.join(root,'includes',file),path.join(temp,'includes',file));
for(const file of ['participant-updates-v1.php','agent-catch-up-v1.php','chat-settings-v237.php'])fs.writeFileSync(path.join(temp,'includes',file),'<?php');
fs.symlinkSync(path.join(root,'includes/admin-music-summary-v1.php'),path.join(temp,'includes/admin-music-summary-v1.php'));
fs.symlinkSync(path.join(root,'includes/admin-agent-v1.php'),path.join(temp,'includes/admin-agent-v1.php'));
for(const file of fs.readdirSync(root))if(/\.(js|css)$/.test(file))fs.symlinkSync(path.join(root,file),path.join(temp,file));
fs.writeFileSync(path.join(temp,'includes/bootstrap.php'),`<?php
define('MUSIC_ANALYTICS_TEST_LIBRARY_ONLY',true);
require ${JSON.stringify(root+'/tests/music-analytics-v1.php')};
music_analytics_test_seed();$GLOBALS['musicSongTestUserId']=91;
$musicPermission=$GLOBALS['musicSongTestPermissionResolver'];
$GLOBALS['musicSongTestPermissionResolver']=static function($p,$u)use($musicPermission){
 if(getenv('VP3_ADMIN_RESTRICTED')&&in_array($p,['chat.access','listening.view'],true))return false;
 if(in_array($p,['admin.access','account.access'],true))return true;
 return $musicPermission($p,$u);
};
if(!function_exists('require_login')){function require_login(){}}
if(!function_exists('user_role_labels')){function user_role_labels($u){return ['Administrator'];}}
if(!function_exists('notification_unread_count')){function notification_unread_count($u){return 0;}}
if(!function_exists('notification_recent')){function notification_recent($u,$n){return [];}}
if(!function_exists('permission_v105_has')){function permission_v105_has($p){return false;}}
if(!function_exists('subscription_is_internal_admin')){function subscription_is_internal_admin($u){return true;}}
if(!function_exists('vp3_phone_workspace_available_v1')){function vp3_phone_workspace_available_v1($p,$u){return false;}}
if(!function_exists('vp3_catch_up_page_binding_v1')){function vp3_catch_up_page_binding_v1($u){return 'admin-owner-binding';}}
if(!function_exists('member_agent_voice_enabled')){function member_agent_voice_enabled($u){return true;}}
if(!function_exists('chat_settings_agent_orb_shape_v237')){function chat_settings_agent_orb_shape_v237($p,$u){return 'orbit';}}
if(!function_exists('chat_settings_agent_orb_shape_schema_ready_v237')){function chat_settings_agent_orb_shape_schema_ready_v237($p){return false;}}
require ${JSON.stringify(temp+'/includes/phone-workspace-ui-v1.php')};
register_shutdown_function(static fn()=>music_listening_test_clean_files(STONEFELLOW_ROOT));
`);
function render(u){
 const canvas=u.searchParams.has('canvas'),readonly=u.searchParams.has('readonly');
 const content=canvas?`echo '<div class="daw-canvas-header">Project controls</div><div class="daw-studio" style="display:flex!important;flex-direction:column;justify-content:space-between;padding:16px;box-sizing:border-box"><p>Fullscreen workspace</p><a id="lastControl" href="#">Last studio control</a></div>';`:`$pdo=db();require ${JSON.stringify(temp+'/admin/_music-summary-v1.php')};echo '<a id="lastControl" href="#">Last dashboard control</a>';`;
 const code=`$_SERVER['SCRIPT_NAME']='/admin/review.php';${readonly?"define('VP3_SPECIALIST_USAGE_READ_ONLY',true);":''}$adminTitle='Dashboard';$adminActive='dashboard';$adminCanvasMode=${canvas?'true':'false'};require ${JSON.stringify(temp+'/admin/_header.php')};${content}require ${JSON.stringify(temp+'/admin/_footer.php')};`;
 return execFileSync(process.env.PHP_BINARY||'php',['-r',code],{encoding:'utf8',env:{...process.env,VP3_ADMIN_RESTRICTED:u.searchParams.has('restricted')?'1':''}});
}
let voiceLoads=0,drawerLoads=0,prepareCalls=0,denyAdmin=false;
const liveScripts=new Set(['/admin/admin.js','/admin/admin-agent-v1.js','/team-chat-admin-v109.js','/agent-phone-shell-v1.js']);
const server=http.createServer((req,res)=>{
 const u=new URL(req.url,'http://fixture');
 if(u.pathname==='/chat.php'){assert.equal(u.searchParams.get('admin_agent'),'1');assert.equal(u.searchParams.get('agent'),'77');res.setHeader('Content-Type','text/html');return res.end(`<!doctype html><body><p id="received"></p><script>addEventListener('message',e=>{if(e.source===parent&&e.origin===location.origin&&e.data?.kind==='compose'){document.getElementById('received').textContent=e.data.text;parent.postMessage({channel:'vp3-orb',kind:'draft-accepted'},location.origin);parent.postMessage({channel:'vp3-orb',kind:'state',conversation:{id:42,agent:77}},location.origin);}});parent.postMessage({channel:'vp3-orb',kind:'ready',conversation:{id:${Number(u.searchParams.get('conversation_id')||0)},agent:77},activity_context:{ready:false}},location.origin);requestAnimationFrame(()=>parent.postMessage({channel:'vp3-orb',kind:'state',conversation:{id:${Number(u.searchParams.get('conversation_id')||0)},agent:77},activity_context:{ready:true}},location.origin));</script>`);}
 if(u.pathname==='/api/admin-agent-v1.php'){prepareCalls++;let body='';req.on('data',chunk=>body+=chunk);req.on('end',()=>{res.setHeader('Content-Type','application/json');if(denyAdmin){res.statusCode=403;return res.end(JSON.stringify({ok:false,error:'Current administrator access is required.'}));}const action=JSON.parse(body).action;res.end(JSON.stringify({ok:true,owner_id:91,agent_id:77,agent_name:'VP3 Admin',chat_url:'/chat.php?admin_agent=1&agent=77&orb_embed=1',threads:prepareCalls===1?[]:[{id:42,title:'Admin operations'}],...(action==='new_chat'?{conversation_id:43}:{})}));});return;}
 if(u.pathname.startsWith('/api/')){res.setHeader('Content-Type','application/json');return res.end(JSON.stringify({ok:true,owner_user_id:91,updates:[],unread:0,items:[],notifications:[],jobs:[],queue:[],profiles:[]}));}
 if(u.pathname==='/premium-voice-v117.js'){voiceLoads++;res.setHeader('Content-Type','text/javascript');return res.end('window.StonefellowPremiumVoiceV122=()=>({stop(){},speak:async()=>true});');}
 if(u.pathname==='/chat-notifications-drawer-v240.js'){drawerLoads++;res.setHeader('Content-Type','text/javascript');return res.end('window.STONEFELLOW_NOTIFICATION_CENTER={announceWhen:async()=>true,cancelSpeech(){}};');}
 if(u.pathname.endsWith('.css')||u.pathname.endsWith('.js')){const file=path.join(root,u.pathname);res.setHeader('Content-Type',u.pathname.endsWith('.css')?'text/css':'text/javascript');return res.end(fs.existsSync(file)&&(u.pathname.endsWith('.css')||liveScripts.has(u.pathname))?fs.readFileSync(file):'');}
 res.setHeader('Content-Type','text/html');res.end(render(u));
});
await new Promise(resolve=>server.listen(0,'127.0.0.1',resolve));
const browser=await chromium.launch({headless:true,args:['--no-sandbox'],executablePath:process.env.PLAYWRIGHT_CHROMIUM_EXECUTABLE_PATH||undefined});
let cases=0;
try{
 for(const width of [1280,390,320])for(const canvas of [false,true]){
  voiceLoads=drawerLoads=prepareCalls=0;denyAdmin=false;
  const page=await browser.newPage({viewport:{width,height:850}}),errors=[];page.on('pageerror',e=>errors.push(e.message));
  await page.goto(`http://127.0.0.1:${server.address().port}/admin/review.php${canvas?'?canvas=1':''}`);
  await page.locator('.vp3-orb-bar').waitFor();
  assert.equal(await page.locator('.vp3-orb-bar').count(),1);assert.equal(await page.locator('.vp3-admin-agent-launcher').count(),1);assert.equal(await page.locator('.vp3-orb-root').count(),0);
  assert.equal(prepareCalls,0,'Ordinary Admin views do not provision an Agent or create conversations');
  assert.equal(await page.locator('iframe').count(),0,'Admin navigation does not open Chat');
  assert.equal(await page.locator('.chat-transcription-canvas-button,#sfOnlineRailV109').count(),0,'No duplicate member or Team Chat controls');
  if(!canvas){assert.deepEqual(await page.locator('[aria-label="Music listening totals"] strong').allTextContents(),['2','40 s','2','2']);assert.equal(await page.locator('[data-admin-music-state]').getAttribute('data-admin-music-state'),'ready');}
  const bar=await page.locator('.vp3-orb-bar').boundingBox(),sidebar=await page.locator('#adminSidebar').boundingBox();
  assert.ok(bar.x>=0&&bar.x+bar.width<=width+1&&bar.y+bar.height<=850,JSON.stringify({width,canvas,bar}));
  if(width>900&&!canvas)assert.ok(bar.x>=sidebar.x+sidebar.width,'Composer clears desktop navigation');
  assert.ok(await page.evaluate(()=>document.documentElement.scrollWidth<=innerWidth+1),'No horizontal overflow');
  if(width<=900||canvas){await page.locator('#adminMenuToggle').click();assert.equal(await page.locator('.vp3-orb-bar').isVisible(),false);await page.locator('#adminSidebarClose').click();await page.locator('.vp3-orb-bar').waitFor();await page.waitForFunction(()=>document.getElementById('adminSidebar').getBoundingClientRect().right<=1);}
  if(process.env.VP3_SHELL_SCREENSHOT_DIR){fs.mkdirSync(process.env.VP3_SHELL_SCREENSHOT_DIR,{recursive:true});await page.screenshot({path:path.join(process.env.VP3_SHELL_SCREENSHOT_DIR,`admin-music-agent-${canvas?'canvas':'page'}-${width}.png`),fullPage:true});}
  const input=page.getByRole('textbox',{name:'Message the Admin Agent',exact:true});
  await input.fill('Keep this multi-line draft\nwhile reviewing users\nand music analytics\nand phone settings\nwithout covering the final control.');
  await page.locator('#lastControl').scrollIntoViewIfNeeded();
  await page.waitForFunction(()=>document.getElementById('lastControl').getBoundingClientRect().bottom<=document.querySelector('.vp3-orb-bar').getBoundingClientRect().top);
  await input.fill('Review listening activity');
  await page.getByRole('button',{name:'Send Admin Agent message',exact:true}).click();
  await page.frameLocator('iframe').locator('#received').filter({hasText:'Review listening activity'}).waitFor();
  await page.waitForFunction(()=>document.querySelector('.vp3-orb-bar textarea').value==='');
  assert.equal(await page.locator('iframe').count(),1,'Explicit send opens one canonical Chat surface');
  await page.getByRole('button',{name:'Close Admin Agent',exact:true}).click();await page.getByRole('button',{name:'Admin Agent',exact:true}).click();await page.waitForFunction(()=>document.querySelector('.vp3-admin-agent-panel select').options.length===2);
  assert.equal(await page.getByRole('combobox',{name:'Recent Admin conversations'}).locator('option').count(),2,'Admin history uses the dedicated namespace');
  await page.getByRole('button',{name:'New chat',exact:true}).click();await page.waitForFunction(()=>new URL(document.querySelector('iframe').src).searchParams.get('conversation_id')==='43');
  await page.getByRole('button',{name:'Close Admin Agent',exact:true}).click();
  assert.equal(voiceLoads,1,'Personal Phone initializes its voice service once');assert.equal(drawerLoads,1,'Personal phone announcements retain one queue');
  denyAdmin=true;await page.getByRole('button',{name:'Admin Agent',exact:true}).click();await page.getByRole('status').filter({hasText:'Current administrator access is required'}).waitFor();assert.equal(await page.locator('iframe').count(),0,'Fresh access denial removes the previous Admin transcript');await page.getByRole('button',{name:'Close Admin Agent',exact:true}).click();denyAdmin=false;
  await page.locator('#lastControl').scrollIntoViewIfNeeded();
  const last=await page.locator('#lastControl').boundingBox();assert.ok(last.y+last.height<(await page.locator('.vp3-orb-bar').boundingBox()).y,'Last control can scroll above the fixed composer');
  if(process.env.VP3_SHELL_SCREENSHOT_DIR){fs.mkdirSync(process.env.VP3_SHELL_SCREENSHOT_DIR,{recursive:true});await page.screenshot({path:path.join(process.env.VP3_SHELL_SCREENSHOT_DIR,`admin-agent-${canvas?'canvas':'dashboard'}-${width}.png`)});}
  assert.deepEqual(errors,[]);await page.close();cases++;
 }
 for(const flag of ['restricted','readonly']){
  const page=await browser.newPage();await page.goto(`http://127.0.0.1:${server.address().port}/admin/review.php?${flag}=1`);
  assert.equal(await page.locator('.vp3-orb-bar,.vp3-orb-root,script[src*="agent-orb.js"]').count(),0,'Current access and usage-only opt-out gate Agent loading');
  if(flag==='restricted')assert.equal(await page.locator('[data-admin-music-state]').getAttribute('data-admin-music-state'),'restricted');
  await page.close();cases++;
 }
 console.log(`ADMIN_AGENT_BROWSER_V1=PASS (${cases} cases; dedicated Admin identity, recent/new conversations, role revocation, real audience reports and responsive layout)`);
}finally{await browser.close();await new Promise(resolve=>server.close(resolve));fs.rmSync(temp,{recursive:true,force:true});}
