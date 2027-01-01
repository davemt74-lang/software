import assert from 'node:assert/strict';
import {createHash} from 'node:crypto';
import {spawn} from 'node:child_process';
import fs from 'node:fs/promises';
import net from 'node:net';
import os from 'node:os';
import path from 'node:path';
import {createRequire} from 'node:module';
import {fileURLToPath} from 'node:url';

// Only authentication and General settings are fixtures. The specialist API,
// admin controller, private storage, package/quota composition and UI are real.
const source=path.dirname(path.dirname(fileURLToPath(import.meta.url)));
const root=await fs.mkdtemp(path.join(os.tmpdir(),'vp3-sm1-http-browser-'));
const quote=value=>"'"+value.replaceAll('\\','\\\\').replaceAll("'","\\'")+"'";
const files=['specialist-training-first-list.php','specialist-training.php','specialist-training-lesson.css',
  'specialist-training.js','task-workspace-v1.css','task-workspace-v1.js','includes/specialist-training-page.php','specialist-training-dashboard.php','specialist-training-planning.php','specialist-training-reminder.php','specialist-training.css','specialist-training-dashboard.css',
  'chat.css','chat-header-ui.css','site-branding.css','homeserver-vp3.css','agent-policy-v035.css','agent-ui-v034.css',
  'coding-canvas-sidebar-v1.css','profile-commerce-products-shell-v1310.css','member-agent-voice-menu.css','member-page-scroll.css',
  'chat-notifications-drawer-v240.css','homeserver-status-r7.js','homeserver-vp3.js','agent-ui-v034.js','coding-canvas-sidebar-v1.js','member-agent-voice-menu.js',
  'vp3-authenticated-runtime-bridge.js','member-shell-v77.js','chat-notifications-drawer-v240.js','media-library-picker-v1.js','chat-settings-v237.js','chat-settings-v237.css','chat-specialist-management-v1.js',
  'chat-specialist-management-v1.css','specialist-usage-v1.js','specialist-usage-v1.css','chat-specialist-rail-v1.js','chat-specialist-rail-v1.css','chat-mobile-specialists-v1.js',
  'api/specialist-management-v1.php','admin/specialists.php'];
for(const dir of ['api','admin','includes'])await fs.mkdir(path.join(root,dir));
for(const file of files)await fs.copyFile(path.join(source,file),path.join(root,file));
await fs.writeFile(path.join(root,'admin/_header.php'),'<!doctype html><html><body>');
await fs.writeFile(path.join(root,'admin/_footer.php'),'</body></html>');
await fs.writeFile(path.join(root,'includes/bootstrap.php'),`<?php require ${quote(path.join(source,'tests/fixtures/specialist-management-http-v1.php'))};
require_once ${quote(path.join(source,'includes/media-studio-v86.php'))};
if(!table_exists('user_media_assets')){
    db()->exec('CREATE TABLE user_media_assets(id INTEGER PRIMARY KEY,user_id INTEGER,media_type TEXT,title TEXT,mime_type TEXT,file_path TEXT,file_size INTEGER,duration_seconds REAL,source TEXT,metadata_json TEXT,created_at TEXT,updated_at TEXT)');
    db()->exec("INSERT INTO user_media_assets(id,user_id,media_type,mime_type,title) VALUES(51,1,'photo','image/png','Portrait'),(52,2,'photo','image/png','Other portrait'),(53,1,'video','video/mp4','Clip')");
}
function personal_capability_has_v242(string $key,?array $user=null):bool{return true;}
function require_login():void{if(!current_user()){http_response_code(401);exit('Sign in');}}
function require_permission(string $key):void{if(!has_permission($key,current_user())){http_response_code(403);exit('Denied');}}
function verify_csrf():bool{return ($_POST['csrf_token']??'')===csrf_token();}
function csrf_field():string{return '<input type="hidden" name="csrf_token" value="fixture-sm1-csrf">';}
function e(mixed $value):string{return htmlspecialchars((string)$value,ENT_QUOTES,'UTF-8');}
function url(string $value):string{return $value;}
`);
await fs.writeFile(path.join(root,'includes/agent-specialist-management-http-v1.php'),`<?php require_once ${quote(path.join(source,'includes/agent-specialist-management-http-v1.php'))};`);
await fs.writeFile(path.join(root,'api/chat-settings-v237.php'),`<?php header('Content-Type: application/json'); echo json_encode(['ok'=>true,'chat'=>['presence_mode'=>'online','social_chat_enabled'=>true,'sound_enabled'=>true,'agent_voice_enabled'=>false]]);`);
await fs.writeFile(path.join(root,'includes/specialist-training-dashboard-v1.php'),`<?php require_once ${quote(path.join(source,'includes/specialist-training-dashboard-v1.php'))};`);
for (const file of ['specialist-training-calendar-v1.php','agent-specialist-management-v1.php','specialist-training-curriculum-v1.php',
  'specialist-training-first-list-v1.php','agent-chat-boundary-v380.php','knowledge-retrieval-v162.php','phone-workspace-v1.php','specialist-training-v1.php']) {
  await fs.writeFile(path.join(root,'includes',file),`<?php require_once ${quote(path.join(source,'includes',file))};`);
}
await fs.appendFile(path.join(root,'includes/bootstrap.php'),`require_once ${quote(path.join(source,'tests/fixtures/specialist-training-calendar-v1.php'))};`);
// Render the shared navigation and header with the same signed-in fixture as the dashboard.
await fs.writeFile(path.join(root,'includes/main-sidebar.php'),`<?php
require_once ${quote(path.join(source,'includes/member-navigation.php'))};
require_once ${quote(path.join(source,'tests/fixtures/github-dashboard-shell-v1.php'))};
function user_has_role(string $role,?array $user=null): bool { return ($user['role']??'')===$role; }
$GLOBALS['VP3_MEMBER_TRANSCRIPTIONS_V1']=true;
require ${quote(path.join(source,'includes/main-sidebar.php'))};`);
await fs.symlink(path.join(source,'includes/member-header.php'),path.join(root,'includes/member-header.php'));
// Authentication is synthetic. First-list checkpoint and native list writes use the production tables.
await fs.writeFile(path.join(root,'includes/participant-updates-v1.php'),'<?php // Participant scope is supplied by the fixture bootstrap.');
await fs.appendFile(path.join(root,'includes/bootstrap.php'),`
require_once ${quote(path.join(source,'includes/specialist-training-first-list-v1.php'))};
function user_agent_principal_v236($user,$agent){return ['kind'=>'system','owner_user_id'=>(int)$user['id']];}
if(!table_exists('specialist_training_first_list_v1')){
    reminder_schema_v1(db());vp3_task_lists_schema_v1(db());vp3_task_controls_schema_v1(db());vp3_training_first_list_install_v1(db());
}`);
// Exercise the production update kernel called by the calendar event editor.
await fs.writeFile(path.join(root,'calendar-event.php'),`<?php require __DIR__.'/includes/bootstrap.php';
$id=(int)$_GET['id'];$event=user_calendar_event_v1300(db(),1,$id);
user_calendar_update_event_v1300(db(),current_user(),$id,['title'=>$event['title'],'date'=>'2035-06-01','start_time'=>'14:30','timezone'=>'America/Phoenix']);
echo 'Event updated';`);
await fs.writeFile(path.join(root,'training-brief.php'),`<?php require __DIR__.'/includes/bootstrap.php';
require_once ${quote(path.join(source,'includes/specialist-training-dashboard-v1.php'))};
if(!table_exists('chat_conversations')) {
    db()->exec('CREATE TABLE chat_conversations(id INTEGER PRIMARY KEY,user_id INTEGER,user_agent_id INTEGER,is_shared INTEGER,artist_workspace_id INTEGER)');
    db()->exec('INSERT INTO chat_conversations VALUES(11,2,NULL,0,NULL),(12,2,NULL,1,NULL)');
}
echo json_encode(vp3_training_brief_suggestion_v1(db(),current_user(),0,(int)$_GET['chat']));`);
await fs.writeFile(path.join(root,'clock.php'),`<?php require __DIR__.'/includes/bootstrap.php';
if(isset($_GET['due']))db()->exec("UPDATE user_calendar_events SET start_at_utc='2001-01-01 00:00:00' WHERE id IN (SELECT event_id FROM specialist_training_reminders_v1)");
echo json_encode(['delivered'=>vp3_training_reminder_tick_v1(db()),'notifications'=>db()->query('SELECT target_url FROM notifications')->fetchAll(PDO::FETCH_COLUMN),
'reminders'=>db()->query('SELECT COUNT(*) FROM specialist_training_reminders_v1')->fetchColumn(),
'events'=>db()->query("SELECT COUNT(*) FROM user_calendar_events WHERE status='active'")->fetchColumn()]);`);
await fs.writeFile(path.join(root,'chat.php'),"<?php require __DIR__.'/index.php';");
const chat=await fs.readFile(path.join(source,'chat.php'),'utf8');
const runtime=chat.slice(chat.indexOf('$chatSettingsRuntime ='),chat.indexOf('\n$cognitiveCardsRuntime ='));
assert.match(runtime,/STONEFELLOW_SPECIALIST_MANAGEMENT/);
assert.ok(chat.indexOf('. $chatSettingsRuntime')<chat.indexOf('. $cognitiveCardsRuntime'),'Chat must load settings before the rail');
await fs.writeFile(path.join(root,'index.php'),`<?php require __DIR__.'/includes/bootstrap.php'; $user=current_user(); $chatSettingsBuild='http-browser'; ${runtime} ?>
<!doctype html><html><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<link rel="stylesheet" href="/chat-specialist-rail-v1.css"><style>
body{margin:0;font:16px Arial;background:#f5f6f8}#sfOnlineRailV109{position:fixed;right:8px;top:20px;bottom:70px;width:44px}
#chatSidebar{display:none}#chatInput{position:fixed;bottom:12px;left:12px;width:50%}#openChatSidebar{position:fixed;top:8px;left:8px}
body.chat-nav-open #chatSidebar{display:block;position:fixed;left:0;top:45px;width:min(300px,100%);background:white;z-index:4000}
#chatSettingsLauncher{z-index:5000}</style></head><body>
<aside id="sfOnlineRailV109" data-agent-chat-rail><div id="sfChatSettingsRailSlotV132"></div></aside>
<section id="chatThread" data-view="chat"></section><textarea id="chatInput" aria-label="Chat message"></textarea>
<button id="openChatSidebar">Menu</button><aside id="chatSidebar"><button id="closeChatSidebar">Close menu</button><div class="vp3-chat-mobile-tabs">
<button data-chat-mobile-tab="home">Home</button><button data-chat-mobile-tab="specialists">Specialists</button></div>
<div id="chatMobileHomePanel"></div><section data-chat-mobile-specialists><p data-chat-specialist-mobile-empty>No active specialists</p>
<ul data-chat-specialist-mobile-list></ul></section></aside>
<script>document.getElementById('openChatSidebar').onclick=()=>document.body.classList.add('chat-nav-open');document.getElementById('closeChatSidebar').onclick=()=>document.body.classList.remove('chat-nav-open');</script>
<?php echo $chatSettingsRuntime; ?><script src="/media-library-picker-v1.js"></script><script src="/chat-specialist-rail-v1.js"></script><script src="/chat-mobile-specialists-v1.js"></script></body></html>`);
await fs.writeFile(path.join(root,'ready.txt'),'ready');
const probe=net.createServer();await new Promise(resolve=>probe.listen(0,'127.0.0.1',resolve));
const port=probe.address().port;await new Promise(resolve=>probe.close(resolve));
const server=spawn(process.env.PHP_BINARY||'php',['-S',`127.0.0.1:${port}`,'-t',root],{
  env:{...process.env,VP3_SM1_TEST_ROOT:root,VP3_SM1_TEST_DSN:`sqlite:${path.join(root,'fixture.sqlite')}`},stdio:['ignore','ignore','pipe'],
});
let logs='';server.stderr.on('data',chunk=>{logs+=chunk;});
const base=`http://127.0.0.1:${port}`;
const endpoint=base+'/api/specialist-management-v1.php';
const binding=user=>createHash('sha256').update(`vp3.specialist-management.v1\0${user}\0\0fixture-sm1-csrf`).digest('hex');
const item=(state,id)=>state.specialists.find(row=>row.id===id);
const headers=user=>({'X-Fixture-User':String(user),'X-VP3-Owner-Binding':binding(user),'X-CSRF-Token':'fixture-sm1-csrf'});
async function api(input={},post=false,user=1){
  const response=await fetch(endpoint+(post?'':'?'+new URLSearchParams(input)),{
    method:post?'POST':'GET',headers:headers(user),...(post?{body:JSON.stringify(input)}:{})});
  const text=await response.text();assert.equal(response.status,200,text+'\n'+logs.slice(-1500));return JSON.parse(text);
}
const {chromium}=createRequire(import.meta.url)(process.env.VP3_PLAYWRIGHT_MODULE||'playwright');
let browser,checks=0;const errors=[];
const check=async(label,fn)=>{await fn();checks++;console.log('PASS '+label);};
try{
  let ready=false;for(let i=0;i<60;i++){try{if((await fetch(base+'/ready.txt')).ok){ready=true;break;}}catch{}await new Promise(r=>setTimeout(r,50));}
  assert.ok(ready,logs);
  browser=await chromium.launch({headless:true,args:['--no-sandbox'],executablePath:process.env.PLAYWRIGHT_CHROMIUM_EXECUTABLE_PATH||undefined});
  const context=await browser.newContext({viewport:{width:1280,height:900},extraHTTPHeaders:{'X-Fixture-User':'1'}});
  const page=await context.newPage();page.setDefaultTimeout(8000);page.on('pageerror',error=>errors.push(error.message));
  const idle=()=>page.waitForFunction(()=>window.VP3SpecialistManagement&&!VP3SpecialistManagement.isBusy());
  const toggle=async(id,value)=>{await page.locator(`[data-specialist-toggle="${id}"]`).setChecked(value);await idle();};
  const back=async()=>{await page.getByRole('button',{name:'All specialists',exact:false}).click();};
  await check('Training uses the member header and Build & Host navigation on desktop and mobile',async()=>{
    const response=await page.goto(base+'/specialist-training-dashboard.php');
    assert.equal(response.status(),200);
    const sidebar=page.locator('#chatSidebar');
    const training=sidebar.getByRole('link',{name:/Specialist Training/});
    await page.locator('[data-member-header][data-shell-section="Build & Host"]').waitFor();
    assert.equal(await page.getByRole('heading',{name:'Specialist Training',level:1}).count(),1);
    assert.equal(await training.getAttribute('aria-current'),'page');
    assert.equal(await training.evaluate(link=>link.previousElementSibling.dataset.vp3NavKey),'apps');
    assert.equal(await training.locator('xpath=preceding-sibling::div[1]').textContent(),'Build & Host');
    assert.equal(await sidebar.locator('a[href$="/workspace-data.php"]').count(),0);
    assert.equal(await sidebar.getByText('Workspace',{exact:true}).count(),1);
    await page.setViewportSize({width:375,height:720});
    await page.getByRole('button',{name:'Open VP3 navigation'}).click();
    await training.click();
    await page.locator('.training-card').first().waitFor();
    assert.equal(await page.locator('body').evaluate(body=>body.classList.contains('chat-nav-open')),false);
    const last=page.locator('.training-card').last();
    await last.scrollIntoViewIfNeeded();
    assert.ok(await page.locator('.training-scroll').evaluate(el=>el.scrollTop>0));
    assert.ok(await page.evaluate(()=>document.documentElement.scrollWidth<=innerWidth && window.scrollY===0));
    await page.setViewportSize({width:1280,height:900});
  });
  await check('A phone closes My first list and resumes its saved list and checkpoint in a fresh tab',async()=>{
    const phone=await browser.newContext({viewport:{width:390,height:844},isMobile:true,hasTouch:true,extraHTTPHeaders:{'X-Fixture-User':'2'}});
    const first=await phone.newPage();
    await first.goto(base+'/specialist-training-dashboard.php');
    await first.getByRole('link',{name:'Open lesson · My first list',exact:true}).click();
    await first.getByLabel('List name').fill('Supplies for the event');
    await first.getByRole('button',{name:'Create a list',exact:true}).click();
    await first.getByRole('heading',{name:'Add an item',exact:true}).waitFor();
    assert.match(await first.locator('main').innerText(),/1 of 4 checkpoints/);
    await first.getByRole('button',{name:'Open VP3 navigation'}).click();
    await first.locator('#chatSidebar [data-vp3-nav-key="specialist_training"]').click();
    const session=first.locator('#continue-training article').filter({hasText:'My first list'});
    const target=await session.getByText('Resume lesson').getAttribute('href');
    assert.match(target,/list=[1-9]/);
    assert.match(await session.innerText(),/Next step · Add an item/);
    const briefing=await (await first.request.get(base+'/training-brief.php?chat=11')).json();
    assert.equal(briefing.url,target);assert.equal(briefing.next,'Add an item');
    assert.equal(await (await first.request.get(base+'/training-brief.php?chat=12')).json(),null);
    assert.equal(await (await page.request.get(base+'/training-brief.php?chat=11')).json(),null);
    assert.equal(await (await first.request.get(base+'/training-brief.php?chat=11',{headers:{'X-Fixture-Participant':'1'}})).json(),null);
    await first.close();
    const returned=await phone.newPage();
    await returned.goto(base+'/specialist-training-dashboard.php');
    await returned.getByRole('region',{name:'Suggested training'}).getByRole('link',{name:'Continue · My first list'}).click();
    assert.equal(returned.url(),new URL(target,base).href);
    await returned.getByRole('heading',{name:'Add an item',exact:true}).waitFor();
    assert.match(await returned.locator('main').innerText(),/Supplies for the event/);
    assert.ok(await returned.evaluate(()=>document.documentElement.scrollWidth<=innerWidth));
    await phone.close();
  });
  await check('Operator and shared-shopping entry points use the owner shell and hide it for participants',async()=>{
    for(const target of ['/specialist-training.php','/specialist-training.php?lesson=shared-shopping']){
      await page.goto(base+target);
      await page.locator('[data-member-header][data-shell-active="specialist_training"]').waitFor();
      assert.equal(await page.locator('#chatSidebar a[aria-current="page"]').getAttribute('href'),'/specialist-training-dashboard.php');
      const denied=await page.request.get(base+target,{headers:{'X-Fixture-Participant':'1'}});
      assert.equal(denied.status(),403);assert.doesNotMatch(await denied.text(),/id="chatSidebar"/);
    }
  });
  await check('Dashboard covers the canonical roster, handles no assigned line and opens the selected private editor',async()=>{
    await page.goto(base+'/specialist-training-dashboard.php');
    const ids=(await api()).state.specialists.map(row=>row.id).sort();
    assert.deepEqual((await page.locator('article[id^=specialist-]').evaluateAll(cards=>cards.map(c=>c.id.slice(11)))).sort(),ids);
    for(const card of await page.locator('.training-card').all()){
      const published=await card.locator('progress').count(), planned=await card.locator('.training-planned li').count();
      assert.ok(published+planned>=2,'Each canonical specialist has a multi-lesson curriculum.');
    }
    await page.locator('#specialist-github summary').click();
    await page.getByText('Verify which commit a check tested',{exact:true}).waitFor();
    await page.getByRole('link',{name:'Edit specialist · Research',exact:true}).click();
    await page.locator('[data-sm1-name]').waitFor();
    assert.equal(await page.locator('[data-sm1-heading]').innerText(),'Research');
    assert.equal(await page.getByRole('button',{name:'Choose photo'}).count(),1);
    await page.route('**/api/media-library-v86.php?**',route=>route.fulfill({json:{ok:true,assets:[
      {id:51,title:'Portrait',available:true,media_type:'photo',mime_type:'image/png',file_size:90,url:base+'/media-library-file-v86.php?id=51'}]}}));
    await page.route('**/media-library-file-v86.php?id=51',route=>route.fulfill({contentType:'image/png',body:Buffer.from('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+aD2cAAAAASUVORK5CYII=','base64')}));
    await page.getByRole('button',{name:'Choose photo'}).click();
    await page.locator('[data-media-picker-asset="51"]').click();
    await page.getByRole('button',{name:'Use image',exact:true}).click();
    await page.getByRole('button',{name:'Save preferences'}).click();await idle();
    assert.equal(item((await api()).state,'research').photo_asset_id,51);
    for(const photo of [52,53]){
      const state=(await api()).state;
      const res=await fetch(endpoint,{method:'POST',headers:headers(1),body:JSON.stringify({action:'update',specialist:'research',revision:state.revision,changes:{photo_asset_id:photo}})});
      assert.equal(res.status,422);
    }
    await page.goto(base+'/specialist-training-dashboard.php');
    assert.equal(await page.locator('#specialist-research img').getAttribute('src'),'/media-library-file-v86.php?id=51');
    await page.setViewportSize({width:320,height:700});
    assert.ok(await page.evaluate(()=>document.documentElement.scrollWidth<=innerWidth));
    await page.setViewportSize({width:1280,height:900});
    await page.getByRole('link',{name:'Edit specialist · Research',exact:true}).click();
    await page.getByRole('button',{name:'Remove photo'}).click();
    await page.getByRole('button',{name:'Save preferences'}).click();await idle();
    assert.equal(item((await api()).state,'research').photo_asset_id,0);
    const denied=await page.request.get(base+'/specialist-training-dashboard.php',{headers:{'X-Fixture-Participant':'1'}});
    assert.equal(denied.status(),403);
    assert.doesNotMatch(await denied.text(),/Edit specialist|data-member-header|id="chatSidebar"/);
  });
  await check('Planning verifies a calendar change and optional reminders resume the exact unfinished attempt',async()=>{
    const clock=async(query='')=>(await page.request.get(base+'/clock.php'+query)).json();
    const start=async(time)=>{
      await page.goto(base+'/specialist-training-planning.php');
      await page.getByLabel('Date and time').fill(time);
      await page.getByLabel('Time zone',{exact:true}).selectOption('America/Phoenix');
      await page.getByRole('button',{name:'Create practice event'}).click();
      return page.url();
    };
    const lesson=await start('2035-06-01T12:00');
    await page.locator('[data-member-header][data-shell-active="specialist_training"]').waitFor();
    assert.ok(lesson.includes('event=1'));
    await page.getByRole('button',{name:'Open saved event'}).click();
    assert.equal((await clock()).reminders,0);
    await page.getByRole('button',{name:'Check saved change'}).click();
    await page.getByRole('alert').getByText(/Move the start time/).waitFor();
    await page.goto(base+'/specialist-training-dashboard.php');
    await page.setViewportSize({width:375,height:720});
    const block=page.locator('#continue-training');
    assert.equal(new URL(await block.getByText('Resume lesson').getAttribute('href'),base).href,lesson);
    await block.getByText('Remind me').click();
    const reminder=page.url();
    await page.locator('[data-member-header][data-shell-active="specialist_training"]').waitFor();
    assert.equal((await page.request.get(reminder,{headers:{'X-Fixture-User':'2'}})).status(),404);
    assert.equal((await page.request.post(reminder,{form:{action:'save',owner:'1'}})).status(),403);
    const schedule=async(time,button)=>{
      await page.getByLabel('Date and time').fill(time);
      await page.getByLabel('Time zone',{exact:true}).selectOption('America/Phoenix');
      await page.getByRole('button',{name:button,exact:true}).click();
    };
    await schedule('2001-01-01T12:00','Save reminder');
    await page.getByRole('alert').getByText(/future/).waitFor();
    await schedule('2035-06-01T13:00','Save reminder');
    assert.equal((await clock()).events,2);
    await block.getByText('Manage reminder').click();
    await schedule('2035-06-02T13:00','Reschedule reminder');
    assert.equal((await clock()).events,2);
    await block.getByText('Manage reminder').click();
    await page.getByRole('button',{name:'Cancel reminder'}).click();
    assert.equal((await clock()).events,1);
    await block.getByText('Remind me').click();
    assert.ok(await page.evaluate(()=>document.documentElement.scrollWidth<=innerWidth));
    await schedule('2035-06-02T13:00','Save reminder');
    const second=await start('2035-06-03T12:00');
    assert.notEqual(second,lesson);
    const due=await clock('?due=1');assert.equal(due.delivered,1);assert.equal((await clock()).delivered,0);
    await page.goto(base+due.notifications[0]);assert.equal(page.url(),lesson);
    const editor=await page.getByRole('link',{name:/Edit practice event/}).getAttribute('href');
    await page.request.get(base+editor);
    await page.getByRole('button',{name:'Check saved change'}).click();
    await page.getByText('2035-06-01 14:30 America/Phoenix',{exact:false}).waitFor();
    await page.getByRole('checkbox').check();
    await page.getByRole('button',{name:'Finish lesson'}).click();
    await page.getByRole('heading',{name:'Lesson completed'}).waitFor();
    assert.deepEqual(await clock(),{delivered:0,notifications:[],reminders:0,events:2});
    assert.equal((await page.request.get(reminder)).status(),404);
    await page.goto(base+'/specialist-training-dashboard.php');
    await page.getByRole('region',{name:'Completed training'}).getByText('Reschedule a practice event',{exact:true}).waitFor();
    assert.doesNotMatch(await page.getByRole('region',{name:'Suggested training'}).innerText(),/Reschedule a practice event/);
    assert.equal(await block.getByText('Resume lesson').count(),1);
    assert.equal(new URL(await block.getByText('Resume lesson').getAttribute('href'),base).href,second);
    await page.setViewportSize({width:1280,height:900});
  });
  await page.goto(base);
  await page.waitForFunction(()=>window.VP3ChatSpecialists?.snapshot({includeResults:true}).length===5);
  await page.locator('#chatSettingsButton').click();await page.getByRole('tab',{name:'Specialists',exact:true}).click();
  await check('Production chat runtime loads real roster, package allowance and measured usage',async()=>{
    const roster=(await api()).state;
    assert.equal(await page.locator('[data-specialist-id]').count(),roster.specialists.length);
    const video=item(roster,'video');assert.equal(video.kind,'extra');assert.equal(video.slot_group,'video');assert.equal(video.enabled,false);assert.equal(video.activity_mode,'on_request');
    const github=item(roster,'github');assert.equal(github.kind,'extra');assert.equal(github.enabled,false);assert.equal(github.activity_mode,'proactive');
    const annotation=item((await api()).state,'annotation');
    assert.equal(annotation.kind,'extra');assert.equal(annotation.slot_group,'annotation');
    assert.equal(annotation.enabled,false);assert.equal(annotation.activity_mode,'proactive');
    assert.deepEqual(await page.evaluate(()=>VP3ChatSpecialists.snapshot({includeResults:true}).map(row=>row.key.split(':')[0]).sort()),['brainstorm','curiosity','planning','research','tasks']);
    assert.equal(await page.evaluate(()=>STONEFELLOW_SPECIALIST_MANAGEMENT.ownerBinding),binding(1));
    assert.match(await page.locator('.sm1-plan').innerText(),/0 of 5 extra specialist slots selected/);
    assert.match(await page.locator('.sm1-plan').innerText(),/250 of 1,000 tokens used · 700 available/);
    assert.equal(await page.locator('[data-specialist-toggle="development"]').isDisabled(),true);
    assert.equal(await page.locator('#chatSettingsButton').count(),1);
  });
  await check('Names and activity persist without enabling; private Soul save/history/reset use real storage',async()=>{
    await page.locator('[data-specialist-id="gmail"] .sm1-row-open').click();
    await page.locator('[data-sm1-name]').fill('June');await page.locator('[name="activity_mode"]').selectOption('proactive');
    await page.locator('[data-sm1-save-preferences]').click();await idle();
    let state=(await api()).state;assert.equal(item(state,'gmail').display_name,'June');assert.equal(item(state,'gmail').enabled,false);
    const text=page.locator('[data-sm1-soul-text]');await text.waitFor();const original=await text.inputValue();
    const saved='Private browser-verified instructions. Confirm the requested email and summarize the next step.';
    await text.fill(saved);await page.locator('[data-sm1-save-soul]').click();await idle();
    let soul=await api({specialist:'email',view:'soul'});assert.equal(soul.soul.content,saved+'\n');assert.equal(soul.soul.version,1);
    const other=await api({specialist:'gmail',view:'soul'},false,2);assert.equal(other.soul.content,original);assert.equal(other.soul.version,0);
    await page.locator('.sm1-history summary').click();await page.locator('[data-sm1-history]').selectOption('0');
    await page.getByRole('button',{name:'Preview selected version',exact:true}).click();
    await page.locator('.sm1-history-preview:not([hidden])').waitFor();assert.equal(await page.locator('.sm1-history-preview').textContent(),original);
    await page.locator('[data-sm1-restore-soul]').click();await idle();assert.equal((await api({specialist:'gmail',view:'soul'})).soul.version,2);
    await page.locator('.sm1-history summary').click();await page.locator('[data-sm1-reset-soul]').click();await idle();
    soul=await api({specialist:'gmail',view:'soul'});assert.equal(soul.soul.version,3);assert.equal(soul.soul.content,original);
    state=(await api()).state;assert.equal(item(state,'gmail').enabled,false);assert.equal(state.slots.used,0);
    await page.reload();await page.waitForFunction(()=>window.VP3SpecialistManagement?.snapshot()?.state.ready);
    await page.locator('#chatSettingsButton').click();await page.getByRole('tab',{name:'Specialists',exact:true}).click();
    assert.match(await page.locator('[data-specialist-id="gmail"]').innerText(),/June/);
  });
  await check('Real slot limit rejects a sixth slot; Coding and App Suggestions share one slot',async()=>{
    for(const id of ['gmail','coding','app-suggestions','image-generator','marketing','operator'])await toggle(id,true);
    let state=(await api()).state;assert.equal(state.slots.used,5);assert.equal(state.slots.selected,5);assert.equal(item(state,'app-suggestions').active,true);
    assert.match(await page.locator('.sm1-plan').innerText(),/5 of 5 extra specialist slots selected/);
    // This is a deliberately rejected activation. A successful setChecked(true)
    // incorrectly requires the rejected checkbox to stay checked during the rollback.
    await page.locator('[data-specialist-toggle="transcripts"]').click();await idle();await page.getByText('Disable an extra-value specialist or choose a package with more slots.',{exact:true}).waitFor();
    assert.equal(await page.locator('[data-specialist-toggle="transcripts"]').isChecked(),false);
    state=(await api()).state;assert.equal(item(state,'transcripts').enabled,false);assert.equal(state.slots.used,5);
    await toggle('operator',false);await toggle('transcripts',true);
    state=(await api()).state;assert.equal(state.slots.used,5);assert.equal(item(state,'transcripts').active,true);
    assert.equal(state.usage.used,250);assert.equal(state.usage.remaining,700);
  });
  await check('Every canonical alias resolves to its private Soul and rail callbacks obey activation',async()=>{
    const aliases={email:'gmail',image:'image-generator',images:'image-generator',image_generation:'image-generator',missions:'mission',
      'agent-eyes':'eyes',transcriptions:'transcripts',transcript:'transcripts','annotations':'annotation','annotate':'annotation','canvas-apps':'canvas','agent-development':'development',brainstorming:'brainstorm'};
    for(const [alias,id] of Object.entries(aliases))assert.equal((await api({specialist:alias,view:'soul'})).specialist,id);
    await page.evaluate(()=>{window.nativeViews=0;for(const key of ['email','gmail-inbox-review'])VP3ChatSpecialists.update(key,{label:'Gmail',state:'waiting_reply',presence:true,onView:()=>{window.nativeViews++;return true;}});});
    assert.equal(await page.evaluate(()=>VP3ChatSpecialists.view('gmail-inbox-review')),true);
    await toggle('gmail',false);
    assert.equal(await page.evaluate(()=>VP3ChatSpecialists.view('email')),false);assert.equal(await page.evaluate(()=>VP3ChatSpecialists.view('gmail-inbox-review')),false);
    assert.equal(await page.evaluate(()=>window.nativeViews),1);
    assert.equal(await page.evaluate(()=>VP3ChatSpecialists.snapshot({includeResults:true}).some(row=>['email','gmail-inbox-review','gmail:managed'].includes(row.key))),false);
    await toggle('gmail',true);
    assert.equal(await page.evaluate(()=>VP3ChatSpecialists.snapshot({includeResults:true}).filter(row=>['email','gmail-inbox-review','gmail:managed'].includes(row.key)).length),1);
  });
  await check('Real revision conflicts preserve user input until review and retry',async()=>{
    await page.locator('[data-specialist-id="gmail"] .sm1-row-open').click();await page.locator('[data-sm1-name]').fill('Local June');
    const state=(await api()).state;await api({action:'update',specialist:'gmail',revision:state.revision,changes:{display_name:'Other tab June'}},true);
    await page.locator('[data-sm1-save-preferences]').click();await page.getByRole('button',{name:'Review current settings',exact:true}).waitFor();
    assert.equal(await page.locator('[data-sm1-name]').inputValue(),'Local June');
    await page.getByRole('button',{name:'Review current settings',exact:true}).click();await page.getByText(/Current saved name: Other tab June/).waitFor();
    assert.equal(await page.locator('[data-sm1-name]').inputValue(),'Local June');await page.locator('[data-sm1-save-preferences]').click();await idle();
    assert.equal(item((await api()).state,'gmail').display_name,'Local June');await back();
  });
  await check('Real administrator account restriction updates owner rail and keeps activation choice',async()=>{
    const admin=await browser.newContext({extraHTTPHeaders:{'X-Fixture-User':'3'}});const adminPage=await admin.newPage();
    await adminPage.goto(base+'/admin/specialists.php?user=1');
    await adminPage.getByRole('button',{name:'Disable Gmail',exact:true}).click();await adminPage.getByText('Specialist availability saved.',{exact:true}).waitFor();
    await page.evaluate(()=>VP3SpecialistManagement.refresh());
    const state=(await api()).state;assert.equal(item(state,'gmail').enabled,true);assert.equal(item(state,'gmail').active,false);assert.equal(item(state,'gmail').reason,'account_disabled');
    assert.equal(await page.evaluate(()=>VP3ChatSpecialists.snapshot({includeResults:true}).some(row=>['email','gmail-inbox-review','gmail:managed'].includes(row.key))),false);
    assert.match(await page.locator('[data-specialist-id="gmail"]').innerText(),/Disabled by the administrator for this account/);
    await adminPage.getByRole('button',{name:'Allow Gmail',exact:true}).click();await adminPage.getByText('Specialist availability saved.',{exact:true}).waitFor();
    await page.evaluate(()=>VP3SpecialistManagement.refresh());assert.equal(item((await api()).state,'gmail').active,true);await admin.close();
  });
  await check('Real specialist catalog stays within desktop and phone viewports; mobile roster matches',async()=>{
    const screenshots=process.env.VP3_SM1_SCREENSHOT_DIR;if(screenshots)await fs.mkdir(screenshots,{recursive:true});
    for(const width of [1280,390,320]){
      await page.setViewportSize({width,height:900});
      const size=await page.locator('.chat-settings-dialog').evaluate(node=>({client:node.clientWidth,scroll:node.scrollWidth,right:node.getBoundingClientRect().right,viewport:innerWidth}));
      assert.ok(size.scroll<=size.client+1&&size.right<=size.viewport+1,JSON.stringify(size));
      assert.equal(await page.locator('.sm1-panel').evaluate(node=>getComputedStyle(node).overflowY),'visible');
      if(screenshots)await page.screenshot({path:path.join(screenshots,`specialists-real-php-${width}.png`),fullPage:true});
    }
    await page.locator('.chat-settings-close').click();await page.locator('#openChatSidebar').click();await page.locator('[data-chat-mobile-tab="specialists"]').click();
    assert.equal(await page.locator('[data-chat-mobile-specialist]').count(),await page.evaluate(()=>VP3ChatSpecialists.snapshot({includeResults:true}).length));
    await page.locator('#closeChatSidebar').click();
  });
  await check('Session owner changes quarantine private state; participant entry has an honest unavailable state',async()=>{
    await page.evaluate(()=>VP3SpecialistManagement.open('gmail'));await page.locator('[data-sm1-soul-text]').waitFor();
    await page.locator('[data-sm1-soul-text]').fill('Owner One unsaved private instructions');
    await context.setExtraHTTPHeaders({'X-Fixture-User':'2'});await page.evaluate(()=>VP3SpecialistManagement.refresh());
    assert.equal(await page.evaluate(()=>VP3SpecialistManagement.snapshot()),null);
    assert.equal(await page.locator('[data-sm1-soul-text]').count(),0);
    assert.equal(await page.evaluate(()=>VP3ChatSpecialists.snapshot({includeResults:true}).length),0);
    const participant=await browser.newContext({extraHTTPHeaders:{'X-Fixture-User':'1','X-Fixture-Participant':'1'}});const participantPage=await participant.newPage();
    await participantPage.goto(base);await participantPage.locator('#chatSettingsButton').click();await participantPage.getByRole('tab',{name:'Specialists',exact:true}).click();
    assert.equal(await participantPage.evaluate(()=>typeof window.STONEFELLOW_SPECIALIST_MANAGEMENT),'undefined');
    await participantPage.getByText('Specialist settings are available in your own Agent chat.',{exact:true}).waitFor();await participant.close();
  });
  assert.deepEqual(errors,[]);console.log(`PASS specialist management real PHP browser: ${checks} integration scenarios`);
}finally{
  if(browser)await browser.close();server.kill('SIGTERM');await new Promise(resolve=>server.once('exit',resolve));
  await fs.rm(root,{recursive:true,force:true});
}
