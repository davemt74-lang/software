import assert from 'node:assert/strict';
import fs from 'node:fs';
import os from 'node:os';
import path from 'node:path';
import net from 'node:net';
import {spawn,execFileSync} from 'node:child_process';
import {createRequire} from 'node:module';
const {chromium}=createRequire(import.meta.url)(process.env.VP3_PLAYWRIGHT_MODULE||'playwright');
const root=path.resolve(new URL('..',import.meta.url).pathname),temp=fs.mkdtempSync(path.join(os.tmpdir(),'vp3-admin-report-http-')),php=process.env.PHP_BINARY||'php';
for(const dir of ['includes','api','admin'])fs.mkdirSync(path.join(temp,dir));
for(const file of fs.readdirSync(path.join(root,'includes')))if(file!=='bootstrap.php')fs.symlinkSync(path.join(root,'includes',file),path.join(temp,'includes',file));
for(const file of ['chat.php','chat-v236.php','chat-stream-v121.php','admin-agent-v1.php'])fs.copyFileSync(path.join(root,'api',file),path.join(temp,'api',file));
for(const file of ['index.php','_header.php','_footer.php','_dashboard-v1.php','_agent-development-prs-summary-v1.php','agent-development-prs-v1.css','agent-development-prs-summary-v1.js','platform-records.php','dashboard-v1.css','admin-header-standard-v1.css','admin-agent-v1.css'])fs.copyFileSync(path.join(root,'admin',file),path.join(temp,'admin',file));
fs.writeFileSync(path.join(temp,'includes/bootstrap.php'),`<?php
define('VP3_DASHBOARD_REAL_PARTICIPANT_FIXTURE',true);
define('STONEFELLOW_ROOT',${JSON.stringify(temp)});
require ${JSON.stringify(root+'/tests/fixtures/admin-agent-report-v1.php')};
$GLOBALS['dashboardDb']=$pdo=dashboard_fixture_connect('sqlite:'.STONEFELLOW_ROOT.'/state.sqlite');
$pdo->exec('PRAGMA busy_timeout=5000');
if(!schema_metadata_table_exists($pdo,'users')){admin_report_fixture_seed($pdo);dashboard_fixture_rebase_browser($pdo);}
if(!empty($_SERVER['HTTP_X_DENY_AI']))$GLOBALS['dashboardDenied']['ai.manage']=true;
if(!empty($_SERVER['HTTP_X_PARTICIPANT']))$GLOBALS['VP3_PARTICIPANT_RESOURCE_SCOPE_V1']=['owner'=>1];
function csrf_token(){return 'admin-report-http';}
function personal_capability_has_v242($p,$u=null,$fresh=false){return false;}
function require_login(){}
function require_permission($p){if(!has_permission($p))throw new RuntimeException('Forbidden',403);}
function user_role_labels($u){return ['Administrator'];}
function flash($key){return null;}
function permission_v105_has($p,$u=null){return false;}
function user_avatar_url($u){return '';}
function user_initials($u){return 'DE';}
function vp3_phone_workspace_available_v1($p,$u){return false;}
function member_agent_voice_enabled($u){return false;}
function chat_settings_agent_orb_shape_v237($p,$u){return 'orbit';}
function chat_settings_agent_orb_shape_schema_ready_v237($p){return false;}
require ${JSON.stringify(root+'/includes/phone-workspace-ui-v1.php')};
require ${JSON.stringify(root+'/includes/cognitive-runtime-v500.php')};
require ${JSON.stringify(root+'/includes/agent-chat-runtime-v2160.php')};
require_once ${JSON.stringify(root+'/includes/notifications.php')};
`);
fs.writeFileSync(path.join(temp,'chat.php'),`<!doctype html><html lang="en"><head><meta charset="utf-8"><title>Admin Chat transport fixture</title></head><body><pre id="answer"></pre><nav id="sources"></nav><script>
let cid=Number(new URL(location.href).searchParams.get('conversation_id'))||0;window.composeCount=0;
addEventListener('message',async event=>{
 if(event.source!==parent||event.origin!==location.origin||event.data?.channel!=='vp3-orb'||event.data.kind!=='compose')return;
 composeCount++;
 if(window.blockNext){window.blockNext=false;parent.postMessage({channel:'vp3-orb',kind:'draft-blocked'},location.origin);return;}
 const request={action:'send',csrf_token:'admin-report-http',conversation_id:cid,message:event.data.text};
 const response=await fetch('/api/chat-v236.php?agent=11',{method:'POST',headers:{'Content-Type':'application/json'},body:JSON.stringify(request)});const result=await response.json();
 if(!response.ok||!result.ok){document.getElementById('answer').textContent=result.error||'Report failed';parent.postMessage({channel:'vp3-orb',kind:'draft-blocked'},location.origin);return;}
 window.lastReport=result;cid=result.conversation_id;document.getElementById('answer').textContent=result.answer;
 document.getElementById('sources').replaceChildren();for(const source of result.sources){const link=document.createElement('a');link.textContent=source.title;link.href=source.url;document.getElementById('sources').append(link);}
 parent.postMessage({channel:'vp3-orb',kind:'draft-accepted'},location.origin);parent.postMessage({channel:'vp3-orb',kind:'state',conversation:{id:cid,agent:11},activity_context:{ready:true}},location.origin);
});
parent.postMessage({channel:'vp3-orb',kind:'ready',conversation:{id:cid,agent:11},activity_context:{ready:false}},location.origin);
setTimeout(()=>parent.postMessage({channel:'vp3-orb',kind:'state',conversation:{id:cid,agent:11},activity_context:{ready:true}},location.origin),80);
</script></body></html>`);
fs.writeFileSync(path.join(temp,'router.php'),`<?php
$path=parse_url($_SERVER['REQUEST_URI'],PHP_URL_PATH);
if(in_array($path,['/chat.php','/api/chat.php','/api/chat-v236.php','/api/chat-stream-v121.php','/api/admin-agent-v1.php','/admin/index.php','/admin/platform-records.php'],true)){$_SERVER['SCRIPT_NAME']=$path;require __DIR__.$path;return;}
if(str_ends_with($path,'.css')||str_ends_with($path,'.js')){
 $file=realpath(${JSON.stringify(root)}.$path);header('Content-Type: '.(str_ends_with($path,'.css')?'text/css':'text/javascript'));
 if($file&&str_starts_with($file,${JSON.stringify(root+'/')})&&(str_ends_with($path,'.css')||in_array($path,['/admin/admin.js','/admin/admin-agent-v1.js'],true)))readfile($file);return;
}
if(str_starts_with($path,'/api/')){header('Content-Type: application/json');echo '{"ok":true,"updates":[],"unread":0}';return;}http_response_code(404);
`);
const listener=net.createServer();await new Promise(resolve=>listener.listen(0,'127.0.0.1',resolve));const port=listener.address().port;await new Promise(resolve=>listener.close(resolve));
const base=`http://127.0.0.1:${port}`,server=spawn(php,['-d','display_errors=stderr','-S',`127.0.0.1:${port}`,path.join(temp,'router.php')],{cwd:temp,stdio:['ignore','pipe','pipe']});let logs='';server.stderr.on('data',chunk=>logs+=chunk);server.stdout.on('data',chunk=>logs+=chunk);
let browser,checks=0;const check=(ok,label)=>{assert.ok(ok,label);checks++;};
async function call(endpoint,input,headers={}){const response=await fetch(base+endpoint,{method:'POST',headers:{'Content-Type':'application/json',...headers},body:JSON.stringify({csrf_token:'admin-report-http',...input})});const text=await response.text();let result;try{result=JSON.parse(text);}catch{throw Error(text+'\n'+logs);}return {response,result};}
try{
 for(let n=0;n<80;n++){try{await fetch(base+'/admin/index.php');break;}catch{await new Promise(resolve=>setTimeout(resolve,50));}}
 const query='Who used the most tokens today in America/Phoenix?';
 const sent=await call('/api/chat-v236.php?agent=11',{action:'send',conversation_id:71,message:query,idempotency_key:'admin-http-retry-1'});
 check(sent.response.status===200&&sent.result.tool_receipt?.capability==='admin.dashboard.read','Named Agent API executes the governed report');
 check(sent.result.answer.includes('19,700')&&sent.result.answer.indexOf('Heavy User')<sent.result.answer.indexOf('Costly User'),'Actual HTTP report preserves token ranking');
 const again=await call('/api/chat-v236.php?agent=11',{action:'send',conversation_id:71,message:query,idempotency_key:'admin-http-retry-1'});
 check(again.result.replayed&&again.result.assistant_message_id===sent.result.assistant_message_id,'HTTP retry is idempotent');
 const fallback=await call('/api/chat.php',{action:'send',conversation_id:71,message:'Show rewards today in America/Phoenix'});
 check(fallback.result.tool_receipt?.capability==='admin.dashboard.read'&&fallback.result.answer.includes('issuance records'),'Fallback typed endpoint shares the same report executor');
 const voice=await fetch(base+'/api/chat-stream-v121.php',{method:'POST',headers:{'Content-Type':'application/json'},body:JSON.stringify({csrf_token:'admin-report-http',conversation_id:71,agent_context:{user_agent_id:11},message:'Review phone notifications today in America/Phoenix',idempotency_key:'admin-http-voice-1'})});
 const events=(await voice.text()).trim().split('\n').map(line=>JSON.parse(line));const done=events.find(e=>e.type==='done')?.data;
 check(voice.status===200&&events[0].type==='start'&&done?.tool_receipt?.capability==='admin.dashboard.read'&&done.input_mode==='voice','Actual streaming endpoint returns the same governed voice report');
 check(events.filter(e=>e.type==='delta').map(e=>e.delta).join('')===done.answer,'Streamed prose exactly matches the verified final result');
 const load=await call('/api/chat-v236.php?agent=11',{action:'load',conversation_id:71});
 check(load.response.status===200&&load.result.messages.some(row=>row.message.includes('19,700')),'Actual Chat history projects authorized saved reports');
 check(!JSON.stringify(load.result).includes('"parts"')&&!JSON.stringify(load.result).includes('PRIVATE-'),'History responses contain no raw report payload or source canaries');
 const revoked=await call('/api/chat-v236.php?agent=11',{action:'load',conversation_id:71},{'X-Deny-Ai':'1'});
 check(revoked.response.status===200&&!JSON.stringify(revoked.result).includes('Heavy User')&&!JSON.stringify(revoked.result).includes('19,700'),'Fine-grained revocation removes stored AI evidence from history');
 const blocked=await call('/api/chat-v236.php?agent=11',{action:'send',conversation_id:72,message:query});check(blocked.response.status===403&&!JSON.stringify(blocked.result).includes('19,700'),'Foreign Agent namespace returns no statistics');
 const csrf=await call('/api/chat-v236.php?agent=11',{message:query,csrf_token:'wrong'});check(csrf.response.status===419,'CSRF still guards report requests');
 const participant=await call('/api/chat-v236.php?agent=11',{message:query,conversation_id:71},{'X-Participant':'1'});check([403,404].includes(participant.response.status)&&!JSON.stringify(participant.result).includes('Heavy User'),'Participant context cannot inherit Admin reporting');
 browser=await chromium.launch({headless:true,args:['--no-sandbox'],executablePath:process.env.PLAYWRIGHT_CHROMIUM_EXECUTABLE_PATH||undefined});
 for(const width of [1280,390,320]){
  const page=await browser.newPage({viewport:{width,height:850}}),errors=[];page.on('pageerror',e=>errors.push(e.message));
  await page.goto(base+'/admin/index.php?period=today&timezone=America%2FPhoenix&rank=tokens');const button=page.getByRole('button',{name:'Explain this dashboard',exact:true});try{await button.waitFor({timeout:12000});}catch(error){throw Error(error.message+JSON.stringify(await page.evaluate(()=>({cfg:window.VP3_ADMIN_AGENT_V1,api:!!window.VP3AdminAgentV1,button:document.querySelector('[data-admin-explain]')?.outerHTML,body:document.body.textContent.slice(-2000)})))+JSON.stringify(errors));}
  check(await page.locator('iframe').count()===0,'Dashboard view does not start Chat '+width);
  const input=page.getByRole('textbox',{name:'Message the Admin Agent',exact:true});await input.fill('Keep this unsent Admin draft');await button.click();
  const frame=page.frameLocator('iframe');await frame.locator('#answer').filter({hasText:'USD 100.00 collected'}).waitFor();
  check(await input.inputValue()==='Keep this unsent Admin draft','Explain keeps the existing footer draft '+width);
  const report=await page.locator('iframe').evaluate(el=>el.contentWindow.lastReport);check(report.tool_receipt.status==='read_complete'&&report.admin_report_v1.view==='overview','Explain uses an actual verified report '+width);
  check(report.answer.includes('Top accounts ranked by reported tokens'),'Explain preserves the dashboard ranking '+width);
  const href=await frame.getByRole('link',{name:'Payments',exact:true}).getAttribute('href');check(new URL(href,base).searchParams.get('as_of')===report.admin_report_v1.as_of.replace(' ','T')+'Z','Source records preserve the exact activity cutoff '+width);
  check(await page.evaluate(()=>document.documentElement.scrollWidth<=innerWidth+1),'Explain button fits the viewport '+width);
  await page.getByRole('button',{name:'Close Admin Agent',exact:true}).click();await page.locator('iframe').evaluate(el=>el.contentWindow.blockNext=true);await button.click();await page.getByRole('status').filter({hasText:'Finish the existing Admin conversation draft first'}).waitFor();
  check(await input.inputValue()==='Keep this unsent Admin draft','A blocked Chat draft is preserved '+width);
  await page.getByRole('button',{name:'Close Admin Agent',exact:true}).click();
  if(process.env.VP3_SHELL_SCREENSHOT_DIR){fs.mkdirSync(process.env.VP3_SHELL_SCREENSHOT_DIR,{recursive:true});await page.screenshot({path:path.join(process.env.VP3_SHELL_SCREENSHOT_DIR,`admin-explain-${width}.png`)});}
  check(errors.length===0,'No browser errors '+width);await page.close();
 }
 const malformed=await call('/api/chat-v236.php?agent=11',{message:'Show sales for the last 14 days',conversation_id:71});check(malformed.result.tool_receipt?.status==='clarification_required','Unsupported dates ask for clarification over the actual transport');
 const week=await call('/api/chat-v236.php?agent=11',{message:'Summarize what changed this week in America/Phoenix',conversation_id:71});check(week.result.tool_receipt?.status==='read_complete'&&week.result.answer.includes('This calendar week (Monday to date)'),'This-week summaries use the actual calendar-week boundary');
 execFileSync(php,['-r',"$p=new PDO('sqlite:'.$argv[1]);$p->exec('ALTER TABLE chat_messages RENAME COLUMN context_json TO unavailable_context');",path.join(temp,'state.sqlite')]);
 const unavailable=await call('/api/chat-v236.php?agent=11',{conversation_id:71,message:query,idempotency_key:'admin-unavailable-retry'});check(unavailable.response.status===503&&!JSON.stringify(unavailable.result).includes('SQLSTATE')&&!JSON.stringify(unavailable.result).includes('context_json'),'Storage errors have a sanitized typed response');
 const voiceFailure=await fetch(base+'/api/chat-stream-v121.php',{method:'POST',headers:{'Content-Type':'application/json'},body:JSON.stringify({csrf_token:'admin-report-http',conversation_id:71,message:query,agent_context:{user_agent_id:11},idempotency_key:'admin-unavailable-voice'})});const voiceError=(await voiceFailure.text()).trim().split('\n').map(line=>JSON.parse(line));check(voiceFailure.status===503&&voiceError[0].code==='admin_report_unavailable'&&!JSON.stringify(voiceError).includes('SQLSTATE'),'Storage errors have a sanitized streaming response');
 console.log(`ADMIN_AGENT_REPORT_HTTP_V1=PASS (${checks} checks; actual named/fallback/streaming Chat endpoints, historical permission checks and Explain at 1280/390/320 px)`);
}catch(error){throw Error(error.stack+'\nPHP log:\n'+logs.slice(-8000));}
finally{if(browser)await browser.close();server.kill();await new Promise(resolve=>server.once('exit',resolve));fs.rmSync(temp,{recursive:true,force:true});}
