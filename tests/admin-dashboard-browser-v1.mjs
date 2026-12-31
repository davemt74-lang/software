import assert from 'node:assert/strict';
import fs from 'node:fs';
import os from 'node:os';
import path from 'node:path';
import http from 'node:http';
import {execFileSync} from 'node:child_process';
import {createRequire} from 'node:module';
const {chromium}=createRequire(import.meta.url)(process.env.VP3_PLAYWRIGHT_MODULE||'playwright');
const root=path.resolve(new URL('..',import.meta.url).pathname),temp=fs.mkdtempSync(path.join(os.tmpdir(),'vp3-dashboard-'));
fs.mkdirSync(path.join(temp,'admin'));fs.mkdirSync(path.join(temp,'includes'));
for(const file of ['index.php','_header.php','_footer.php','_dashboard-v1.php','_agent-development-prs-summary-v1.php','agent-development-prs-v1.css','agent-development-prs-summary-v1.js','platform-records.php','dashboard-v1.css','admin-header-standard-v1.css','admin-agent-v1.css'])fs.copyFileSync(path.join(root,'admin',file),path.join(temp,'admin',file));
fs.writeFileSync(path.join(temp,'includes/bootstrap.php'),`<?php
require ${JSON.stringify(root+'/tests/fixtures/admin-dashboard-v1.php')};
dashboard_fixture_seed(dashboard_fixture_connect());
for($id=10;$id<40;$id++)db()->exec("INSERT INTO users(id,display_name,role,is_active,created_at) VALUES($id,'Paged account $id','member',1,'2026-11-30 08:00:00')");
dashboard_fixture_rebase_browser(db());
db()->exec('PRAGMA query_only=ON');
function require_login(){}
function require_permission($p){if(!has_permission($p))throw new RuntimeException('Forbidden');}
function user_role_labels($u){return ['Administrator'];}
function flash($key){return null;}
function notification_unread_count($u){return 0;}
function notification_recent($u,$n){return [];}
function permission_v105_has($p){return false;}
function user_avatar_url($u){return '';}
function user_initials($u){return 'DE';}
function csrf_token(){return 'dashboard-browser-fixture';}
function vp3_phone_workspace_available_v1($p,$u){return false;}
function vp3_catch_up_page_binding_v1($u){return 'dashboard-owner-binding';}
function member_agent_voice_enabled($u){return false;}
function chat_settings_agent_orb_shape_v237($p,$u){return 'orbit';}
function chat_settings_agent_orb_shape_schema_ready_v237($p){return false;}
require ${JSON.stringify(root+'/includes/phone-workspace-ui-v1.php')};
`);
for(const file of ['admin-dashboard-v1.php','admin-dashboard-ui-v1.php','admin-platform-records-v1.php','browser-usage-assets-v1.php','admin-agent-v1.php'])fs.symlinkSync(path.join(root,'includes',file),path.join(temp,'includes',file));
function render(u){
 const entry=u.pathname==='/admin/platform-records.php'?'platform-records.php':'index.php';
 const code=`$_GET=json_decode($argv[1],true);$_SERVER['SCRIPT_NAME']=${JSON.stringify('/admin/'+entry)};$_SERVER['HTTP_X_USER']=$_GET['restricted']??1;ob_start();require ${JSON.stringify(temp+'/admin/'+entry)};$html=ob_get_clean();echo json_encode(['status'=>http_response_code()?:200,'html'=>$html],JSON_THROW_ON_ERROR);`;
 return JSON.parse(execFileSync(process.env.PHP_BINARY||'php',['-d','display_errors=stderr','-r',code,JSON.stringify(Object.fromEntries(u.searchParams))],{encoding:'utf8'}));
}
const liveScripts=new Set(['/admin/admin.js','/admin/admin-agent-v1.js']);
const server=http.createServer((req,res)=>{
 const u=new URL(req.url,'http://fixture');
 try{
  if(u.pathname.endsWith('.css')||u.pathname.endsWith('.js')){const file=path.resolve(root,'.'+u.pathname);res.setHeader('Content-Type',u.pathname.endsWith('.css')?'text/css':'text/javascript');return res.end(file.startsWith(root+path.sep)&&fs.existsSync(file)&&(u.pathname.endsWith('.css')||liveScripts.has(u.pathname))?fs.readFileSync(file):'');}
  if(u.pathname.startsWith('/api/')){res.setHeader('Content-Type','application/json');return res.end(JSON.stringify({ok:true,updates:[],unread:0}));}
  const result=render(u);res.statusCode=result.status;res.setHeader('Content-Type','text/html');res.end(result.html);
 }catch(error){res.statusCode=500;res.end(String(error.stack));}
});
await new Promise(resolve=>server.listen(0,'127.0.0.1',resolve));
const base=`http://127.0.0.1:${server.address().port}`;
const browser=await chromium.launch({headless:true,args:['--no-sandbox'],executablePath:process.env.PLAYWRIGHT_CHROMIUM_EXECUTABLE_PATH||undefined});
let cases=0;
try{
 for(const width of [1280,390,320]){
  const page=await browser.newPage({viewport:{width,height:850}}),errors=[];page.on('pageerror',error=>errors.push(error.message));
  // A click can return after navigation commits but before the new table parses.
  // Confirm the actual link destination is ready before inspecting its records.
  const follow=async link=>{const destination=await link.evaluate(node=>node.href);await Promise.all([page.waitForURL(destination,{waitUntil:'domcontentloaded'}),link.click()]);};
  const response=await page.goto(base+'/admin/index.php?period=today&timezone=America%2FPhoenix');assert.equal(response.status(),200);
  await page.locator('.vp3-orb-bar').waitFor();
  for(const title of ['Business growth','Commerce & sales','Campaigns','Rewards','AI usage & high-usage accounts','Subscriptions','Operating health','Music & listening'])assert.equal(await page.getByRole('heading',{name:title,exact:true}).count(),1,title);
  const content=await page.locator('.vp3-admin-dashboard').textContent();assert.ok(!content.includes('PRIVATE-')&&!content.includes('Warning:')&&!content.includes('Fatal error:'));
  assert.ok(content.toLowerCase().includes('heavy user')&&content.toLowerCase().includes('costly user')&&content.includes('Campaign delivery'));
  assert.equal(await page.locator('iframe').count(),0,'Viewing metrics does not start Chat');
  assert.ok(await page.evaluate(()=>document.documentElement.scrollWidth<=innerWidth+1),'No horizontal overflow at '+width+' '+JSON.stringify(await page.evaluate(()=>({width:innerWidth,scroll:document.documentElement.scrollWidth,offenders:[...document.querySelectorAll('.vp3-admin-dashboard *')].map(n=>({tag:n.tagName,cls:n.className,text:n.textContent.slice(0,80),right:n.getBoundingClientRect().right,width:n.getBoundingClientRect().width})).filter(n=>n.right>innerWidth+1).slice(0,18)}))));
  assert.deepEqual(await page.locator('.vp3-admin-dashboard').evaluate(el=>[...el.querySelectorAll('*')].filter(n=>n.scrollHeight>n.clientHeight+2&&['auto','scroll'].includes(getComputedStyle(n).overflowY)).map(n=>n.className)),[],'No nested scrolling inside metrics');
  if(process.env.VP3_SHELL_SCREENSHOT_DIR){fs.mkdirSync(process.env.VP3_SHELL_SCREENSHOT_DIR,{recursive:true});await page.screenshot({path:path.join(process.env.VP3_SHELL_SCREENSHOT_DIR,`admin-dashboard-top-${width}.png`)});}
  const draft=page.getByRole('textbox',{name:'Message the Admin Agent',exact:true});await draft.fill('Review today’s campaign failures');
  await follow(page.getByRole('link',{name:'Heavy User',exact:true}));await page.getByRole('heading',{name:'AI execution and historical debit records',level:2,exact:true}).waitFor();
  assert.equal(new URL(page.url()).searchParams.get('account'),'2');assert.equal(new URL(page.url()).searchParams.get('period'),'today');assert.equal(new URL(page.url()).searchParams.get('timezone'),'America/Phoenix');
  assert.equal(await page.locator('.vd-data tbody tr').count(),7);assert.ok(!(await page.locator('.vd-data').innerText()).includes('PRIVATE-'));
  assert.equal(await draft.inputValue(),'Review today’s campaign failures','Admin draft survives a drilldown');
  await follow(page.locator('.vd-data tbody tr').first().getByRole('link',{name:'Exact record'}));assert.ok(new URL(page.url()).searchParams.get('origin'));assert.equal(await page.locator('.vd-data tbody tr').count(),1);
  await page.goto(base+'/admin/platform-records.php?kind=users&period=today&timezone=America%2FPhoenix');assert.equal(await page.locator('.vd-data tbody tr').count(),25);await follow(page.getByRole('link',{name:'Next 25 →',exact:true}));assert.equal(await page.locator('.vd-data tbody tr').count(),7);
  assert.ok(await page.evaluate(()=>document.documentElement.scrollWidth<=innerWidth+1),'Record cards fit viewport');
  if(process.env.VP3_SHELL_SCREENSHOT_DIR)await page.screenshot({path:path.join(process.env.VP3_SHELL_SCREENSHOT_DIR,`admin-records-${width}.png`)});
  await page.goto(base+'/admin/index.php?period=7d&timezone=America%2FPhoenix');await page.getByRole('combobox',{name:'Activity period',exact:true}).selectOption('30d');await Promise.all([page.waitForURL(url=>url.pathname==='/admin/index.php'&&url.searchParams.get('period')==='30d',{waitUntil:'domcontentloaded'}),page.getByRole('button',{name:'Update dashboard',exact:true}).click()]);assert.equal(new URL(page.url()).searchParams.get('period'),'30d');
  await follow(page.getByRole('link',{name:'Model tokens',exact:true}));assert.equal(new URL(page.url()).searchParams.get('rank'),'tokens');assert.equal(await page.locator('section[aria-labelledby=vdAI] > .vd-data tbody tr').first().getByRole('link').textContent(),'Heavy User');
  await page.locator('#vdMusic').scrollIntoViewIfNeeded();
  if(process.env.VP3_SHELL_SCREENSHOT_DIR){fs.mkdirSync(process.env.VP3_SHELL_SCREENSHOT_DIR,{recursive:true});await page.screenshot({path:path.join(process.env.VP3_SHELL_SCREENSHOT_DIR,`admin-dashboard-${width}.png`),fullPage:true});}
  const last=page.locator('section[aria-labelledby=vdMusic]');await last.scrollIntoViewIfNeeded();await page.keyboard.press('End');
  assert.deepEqual(errors,[]);await page.close();cases++;
 }
 const page=await browser.newPage();const denied=await page.goto(base+'/admin/index.php?restricted=4');assert.equal(denied.status(),200);assert.equal(await page.locator('.vd-source-status').count(),10);assert.ok(!(await page.locator('.vp3-admin-dashboard').innerText()).includes('Heavy User'));
 const bad=await page.goto(base+'/admin/index.php?period=bad');assert.equal(bad.status(),422);assert.equal(await page.getByRole('link',{name:'Reset filters and retry'}).count(),1);
 await page.close();cases+=2;
 console.log(`ADMIN_DASHBOARD_BROWSER_V1=PASS (${cases} cases; real controllers/templates, exact record origins, pagination, filter navigation, retained Admin draft, restricted data and 1280/390/320 layouts)`);
}finally{await browser.close();await new Promise(resolve=>server.close(resolve));fs.rmSync(temp,{recursive:true,force:true});}
