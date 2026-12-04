import assert from 'node:assert/strict';
import {spawn,execFileSync} from 'node:child_process';
import {mkdtempSync,writeFileSync,readFileSync,rmSync,mkdirSync} from 'node:fs';
import {tmpdir} from 'node:os';
import {fileURLToPath} from 'node:url';
import {createRequire} from 'node:module';
import {randomUUID} from 'node:crypto';
import {setTimeout as delay} from 'node:timers/promises';
import {preparePhoneSite,localPort} from './fixtures/phone-site-v1.mjs';
const {chromium}=createRequire(import.meta.url)(process.env.PLAYWRIGHT_MODULE||'playwright');
const repo=fileURLToPath(new URL('..',import.meta.url)),php=process.env.VP3_PHP_BINARY||'php',nonce=()=>randomUUID().replaceAll('-','');
const root=mkdtempSync(tmpdir()+'/production-email-browser-'),site=root+'/web',sessions=root+'/sessions';
let server,browser,checks=0,serverErrors='';const errors=[];
const check=(v,label)=>{assert.ok(v,label);checks++;console.log('PASS '+label);};
try{
  const [owner,member]=preparePhoneSite(repo,site,sessions,php);
  const sql=code=>execFileSync(php,['-r',"$p=new PDO('sqlite:'.$argv[1]);$p->setAttribute(PDO::ATTR_ERRMODE,PDO::ERRMODE_EXCEPTION);"+code,root+'/data.sqlite'],{encoding:'utf8'});
  const dbFile=site+'/includes/db.php',dbCode=readFileSync(dbFile,'utf8');
  assert.ok(dbCode.includes('        );\n        return $pdo;'));
  writeFileSync(dbFile,dbCode.replace('        );\n        return $pdo;', "        );\n        $pdo->sqliteCreateFunction('NOW', static fn()=>gmdate('Y-m-d H:i:s'));\n        return $pdo;"));
  execFileSync(php,['-r',"require $argv[1].'/includes/agent-reminders-v1.php';$p=new PDO('sqlite:'.$argv[2]);reminder_schema_v1($p);",site,root+'/data.sqlite']);
  sql("$p->exec('CREATE TABLE notifications(id INTEGER PRIMARY KEY,user_id INTEGER,type TEXT,title TEXT,body TEXT,target_url TEXT,source_type TEXT,source_id INTEGER,is_read INTEGER DEFAULT 0,created_at TEXT DEFAULT CURRENT_TIMESTAMP,read_at TEXT)');");
  sql("$p->exec('CREATE TABLE agent_connections_v1(id INTEGER PRIMARY KEY,owner_user_id INTEGER,provider TEXT,status TEXT,read_enabled INTEGER,send_enabled INTEGER,followups_enabled INTEGER,authorization_key TEXT,client_fingerprint TEXT,account_email TEXT,access_token_enc TEXT,refresh_token_enc TEXT,access_expires_at INTEGER)');");
  writeFileSync(site+'/private/ai-key.php',"<?php return '"+Buffer.alloc(32,7).toString('base64')+"';");
  writeFileSync(site+'/config.php',"<?php return ['db'=>['dsn'=>'sqlite:'.dirname(__DIR__).'/data.sqlite'],'site'=>['name'=>'VP3 Test','base_path'=>''],'connections'=>['gmail'=>['client_id'=>'desk-browser-client','client_secret'=>'desk-browser-secret']]];");
  execFileSync(php,['-r',"define('STONEFELLOW_ROOT',$argv[1]);require $argv[1].'/includes/ai-settings.php';$p=new PDO('sqlite:'.$argv[2]);$p->prepare(\"INSERT INTO agent_connections_v1 VALUES(1,1,'gmail','connected',1,0,0,?,?,?,?,'',?)\")->execute([str_repeat('c',64),hash('sha256','desk-browser-client'),'member1@example.test',ai_encrypt_secret('fixture-browser-token'),time()+3600]);",site,root+'/data.sqlite']);
  writeFileSync(site+'/production-email-provider-fixture.php',readFileSync(repo+'/tests/fixtures/production-email-browser-provider-v1.php'));
  writeFileSync(site+'/email-reader-fixture.php',readFileSync(repo+'/tests/fixtures/production-email-browser-page-v1.php'));
  writeFileSync(site+'/task-sidebar-fixture.php',readFileSync(repo+'/tests/fixtures/production-task-sidebar-page-v1.php'));
  const api=site+'/api/production-desk-v1.php';let source=readFileSync(api,'utf8').replace('vp3_phone_http_headers_v1();',"require dirname(__DIR__).'/production-email-provider-fixture.php';\nvp3_phone_http_headers_v1();");
  for(const name of ['picker','preview','attach','check','read']){
    const before=`vp3_desk_email_${name}_v1($pdo,(int)$user['id'],$in,$authority)`;assert.ok(source.includes(before));source=source.replace(before,`vp3_desk_email_${name}_v1($pdo,(int)$user['id'],$in,$authority,$productionEmailHttp)`);
  }writeFileSync(api,source);
  const origin='http://127.0.0.1:'+await localPort();
  server=spawn(php,['-d','session.save_path='+sessions,'-d','display_errors=0','-S',origin.slice(7),'-t',site],{stdio:['ignore','ignore','pipe']});
  server.stderr.on('data',b=>{if(/Fatal error|Parse error|Uncaught|Warning:/.test(String(b)))serverErrors+=b;});
  for(let i=0;i<100;i++){try{if((await fetch(origin+'/health.txt')).ok)break;}catch{}await delay(50);}
  const providerCalls=()=>{try{return JSON.parse(readFileSync(site+'/private/production-email-provider-calls.json'));}catch{return [];}};
  async function call(u,action,data={},headers={}){const r=await fetch(origin+'/api/production-desk-v1.php',{method:'POST',headers:{'Content-Type':'application/json',Cookie:'PHPSESSID='+u.session,'X-VP3-Working-Attention':u.binding,...headers},body:JSON.stringify({action,csrf_token:u.csrf,...data})});return {status:r.status,...await r.json()};}
  check((await call(owner,'email_destinations',{}, {Cookie:''})).status===401,'production email destinations require a real signed-in owner session');
  check((await call(owner,'email_destinations',{csrf_token:'wrong'})).status===419,'email read actions enforce CSRF');
  check((await call(owner,'email_destinations',{}, {'X-VP3-Working-Attention':'wrong'})).status===403,'email actions require the current account page binding');
  check(providerCalls().length===0,'rejected HTTP requests perform no provider work');
  browser=await chromium.launch({headless:true,args:['--no-sandbox'],...(process.env.PLAYWRIGHT_CHROMIUM_EXECUTABLE_PATH?{executablePath:process.env.PLAYWRIGHT_CHROMIUM_EXECUTABLE_PATH}:{})});
  const oc=await browser.newContext({viewport:{width:1440,height:1050},timezoneId:'America/Phoenix'}),mc=await browser.newContext({viewport:{width:1440,height:1050}});
  await oc.addCookies([{name:'PHPSESSID',value:owner.session,url:origin}]);await mc.addCookies([{name:'PHPSESSID',value:member.session,url:origin}]);
  const o=await oc.newPage(),m=await mc.newPage();for(const p of [o,m]){p.setDefaultTimeout(12000);p.on('pageerror',e=>errors.push(String(e)));}
  await o.goto(origin+'/production-desk.php');await o.getByText('Create a production to begin.',{exact:true}).waitFor();
  await o.getByRole('button',{name:'+ Production',exact:true}).click();await o.getByLabel('Production title',{exact:true}).fill('Desert production');await o.getByRole('button',{name:'Create production',exact:true}).click();await o.getByText('Production created.',{exact:true}).waitFor();
  const pid=new URL(o.url()).searchParams.get('production');
  await o.getByRole('button',{name:'Team',exact:true}).click();await o.getByRole('button',{name:'Add member',exact:true}).click();await o.getByLabel('Exact VP3 account email').fill('member2@example.test');await o.getByLabel('Role',{exact:true}).selectOption('editor');await o.getByRole('button',{name:'Save team member'}).click();await o.getByText('Saved.',{exact:true}).waitFor();
  await m.goto(origin+'/production-desk.php?production='+pid);await m.getByText('Desk ready. Your layout is private.',{exact:true}).waitFor();
  await m.getByRole('button',{name:'+ Add item'}).click();check(await m.getByRole('button',{name:'Add incoming email',exact:true}).count()===0&&await m.getByRole('button',{name:'Create email filter',exact:true}).count()===0,'production members are not offered owner inbox or sender rule controls');await m.getByRole('button',{name:'Close dialog'}).click();
  check((await call(member,'email_picker',{production_id:pid,connection_id:1})).status===403,'the native HTTP API rejects an editor who forges an inbox picker request');
  await o.getByRole('button',{name:'+ Add item'}).click();await o.getByRole('button',{name:'Create story',exact:true}).click();await o.getByLabel('Story title',{exact:true}).fill('Arrival scene');await o.getByRole('button',{name:'Create story',exact:true}).click();await o.locator('.desk-card h2',{hasText:'Arrival scene'}).waitFor();
  const story=(await call(owner,'email_destinations',{production_id:pid})).stories[0].id;
  const openPicker=async()=>{await o.getByRole('button',{name:'+ Add item'}).click();await o.getByRole('button',{name:'Add incoming email',exact:true}).click();await o.getByLabel('Your connected inbox').selectOption('1');};
  const before=providerCalls().length;await openPicker();await o.getByLabel('Your connected inbox').selectOption('1');
  check(providerCalls().length===before,'opening the picker lists the connected inbox without searching or reading email');
  check(await o.getByLabel('Gmail message ID').count()===0&&await o.getByRole('button',{name:'Add email to production',exact:true}).isDisabled(),'manual message IDs are gone and Add waits for a preview');
  await o.getByRole('button',{name:'Search emails',exact:true}).click();await o.getByRole('heading',{name:'Location agreement <b>literal</b>',exact:true}).waitFor();
  check(providerCalls().slice(before).every(c=>c.query.format!=='full'),'search results use only native metadata requests');
  check(await o.getByText('Outgoing email',{exact:true}).count()===0,'outgoing messages returned by the provider are excluded from incoming results');
  check(await o.locator('#desk-dialog-body h3 b').count()===0,'email subjects are rendered literally in the picker');
  await o.getByRole('button',{name:'More emails',exact:true}).click();await o.getByRole('heading',{name:'Equipment list',exact:true}).waitFor();check(await o.locator('.production-email-result').count()===2,'More emails appends the correct next page');
  await o.locator('.production-email-result').first().getByRole('button',{name:'Preview email',exact:true}).click();await o.getByText('Production email body <img src=x onerror=alert(1)> · first',{exact:true}).waitFor();
  check(await o.locator('.production-email-preview img').count()===0,'selected email preview never executes embedded markup or loads message images');
  check(!await o.getByLabel('Share this email with the production team',{exact:true}).isChecked(),'the picker requires an explicit sharing choice');
  await o.getByLabel('Story (optional)').selectOption(story);await o.getByLabel('Share this email with the production team',{exact:true}).check();await o.getByRole('button',{name:'Add email to production',exact:true}).click();await o.getByText('Email added to production · Shared with the team.',{exact:true}).waitFor();
  const mail=(await call(owner,'read',{production_id:pid})).nodes.find(n=>n.kind==='email');check(mail.shared&&mail.folder_id===story,'native assignment saves the explicit sharing choice and canonical story destination');
  await m.getByRole('button',{name:'Refresh',exact:true}).click();await m.getByText('Desk refreshed.',{exact:true}).waitFor();await m.locator('[data-node-id="'+mail.id+'"]').getByRole('button',{name:'Open',exact:true}).click();await m.getByText('Production email body <img src=x onerror=alert(1)> · first',{exact:true}).waitFor();check(await m.locator('#desk-dialog-body img').count()===0,'team read access is scoped to the shared message and remains literal');await m.getByRole('button',{name:'Close dialog'}).click();
  await openPicker();writeFileSync(site+'/private/provider-failed','1');await o.getByRole('button',{name:'Search emails',exact:true}).click();await o.getByText('Gmail could not be reached. Retry this email action.',{exact:true}).waitFor();check(!(await o.locator('#desk-dialog-body').innerText()).includes('SECRET'),'picker provider failures have an accurate safe message');rmSync(site+'/private/provider-failed');await o.getByRole('button',{name:'Close dialog'}).click();
  // Native exact-reader proof and shipped display integration; all production requests use real PHP/SQL.
  const reader=await oc.newPage();reader.setDefaultTimeout(12000);reader.on('pageerror',e=>errors.push(String(e)));await reader.goto(origin+'/email-reader-fixture.php');await reader.getByRole('button',{name:'Add to production',exact:true}).waitFor();
  check(await reader.getByRole('button',{name:'Add to production',exact:true}).count()===1,'the shipped formatted/plain email reader exposes one Add to production action');
  await reader.getByRole('button',{name:'Plain text',exact:true}).click();check(await reader.getByRole('button',{name:'Add to production',exact:true}).count()===1,'switching email display modes never duplicates the production action');
  const readerBefore=providerCalls().length;await reader.getByRole('button',{name:'Add to production',exact:true}).click();await reader.getByLabel('Production',{exact:true}).selectOption(pid);await reader.getByLabel('Story (optional)').selectOption(story);
  check(providerCalls().length===readerBefore,'choosing the destination does not search or scan the inbox');
  await reader.getByRole('button',{name:'Add email to production',exact:true}).click();await reader.getByText(/Email added to production · Private to you/).waitFor();
  const privateMail=(await call(owner,'read',{production_id:pid})).nodes.find(n=>n.kind==='email'&&n.id!==mail.id);check(privateMail&&!privateMail.shared&&(await call(member,'node_read',{production_id:pid,id:privateMail.id})).status===404,'the reader action can link one email privately without exposing it to production members');
  check(await reader.getByLabel('Chat draft').inputValue()==='Unsaved Chat reply stays here','adding an email leaves the unsaved Chat draft intact');
  check(new URL(await reader.getByRole('link',{name:'Open production desk'}).getAttribute('href')).searchParams.get('production')===pid,'successful assignments provide the exact native production destination');
  await reader.goto(origin+'/email-reader-fixture.php?message=lost');await reader.getByRole('button',{name:'Add to production',exact:true}).click();await reader.getByLabel('Production',{exact:true}).selectOption(pid);await reader.getByLabel('Story (optional)').selectOption('');
  let dropped=false;const attempts=[];await reader.route('**/api/production-desk-v1.php',async route=>{const data=route.request().postDataJSON();if(data.action==='email_attach'){attempts.push(data);if(!dropped){dropped=true;await route.fetch();await route.abort();return;}}await route.continue();});
  await reader.getByRole('button',{name:'Add email to production',exact:true}).click();await reader.getByText(/The response could not be confirmed/).waitFor();const afterDrop=providerCalls().length;
  await reader.getByRole('button',{name:'Add email to production',exact:true}).click();await reader.getByText(/Email added to production · Private to you/).waitFor();
  check(attempts.length===2&&attempts[0].operation_id===attempts[1].operation_id&&providerCalls().length===afterDrop,'a dropped save response retries the same nonce and performs no second Gmail read');await reader.unroute('**/api/production-desk-v1.php');
  await reader.goto(origin+'/email-reader-fixture.php?message=stale');await reader.getByRole('button',{name:'Add to production',exact:true}).click();await reader.getByLabel('Production',{exact:true}).selectOption(pid);await reader.getByLabel('Story (optional)').selectOption('');writeFileSync(site+'/private/changed-message','stale');
  await reader.getByRole('button',{name:'Add email to production',exact:true}).click();await reader.getByText('The selected incoming email changed. Open it again before adding it.',{exact:true}).waitFor();check(!sql("echo $p->query(\"SELECT COUNT(*) FROM vp3_desk_nodes_v1 WHERE source_id='stale' AND kind='email'\")->fetchColumn();").includes('1'),'the reader cannot publish an email whose displayed content changed');rmSync(site+'/private/changed-message');
  const afterContext=providerCalls().length;await reader.evaluate(()=>window.dispatchEvent(new Event('stonefellow:chat-context-changing')));check(await reader.getByRole('button',{name:'Add to production',exact:true}).count()===0&&providerCalls().length===afterContext,'changing Chat context disposes private production email controls without background work');

  const out=repo+'/tests/artifacts/production-email';mkdirSync(out,{recursive:true});
  await o.getByRole('button',{name:'Refresh',exact:true}).click();
  const openCard=(page,id)=>page.locator('[data-node-id="'+id+'"]').getByRole('button',{name:'Open',exact:true}).click();
  await openCard(o,privateMail.id);await o.getByRole('link',{name:'Open email in Gmail',exact:true}).waitFor();
  check(await o.getByRole('button',{name:'Create task from email',exact:true}).count()===0,'the owner’s private email has no shared task action');
  await o.getByRole('button',{name:'Close dialog'}).click();
  await openCard(m,mail.id);await m.getByText('Production email body <img src=x onerror=alert(1)> · first',{exact:true}).waitFor();
  check(await m.getByRole('button',{name:'Create task from email',exact:true}).count()===0,'teammates can read shared email and creation is reserved for the owner');
  await m.getByRole('button',{name:'Close dialog'}).click();
  await o.setViewportSize({width:390,height:844});await openCard(o,mail.id);
  await o.getByRole('button',{name:'Create task from email',exact:true}).click();
  const taskTitle='Confirm parking for <em>crew</em>',taskNote='Ask the location lead about the loading entrance.';
  check(await o.getByLabel('Task title',{exact:true}).inputValue()===''&&await o.getByLabel('Instructions (optional)',{exact:true}).inputValue()==='','the task form does not copy the email into shared text fields');
  const [remindLocal,dueLocal]=await o.evaluate(()=>[30,60].map(minutes=>{
    const at=new Date(Date.now()+minutes*60000);
    return new Date(at.getTime()-at.getTimezoneOffset()*60000).toISOString().slice(0,16);
  }));
  await o.getByLabel('Task title',{exact:true}).fill(taskTitle);
  await o.getByLabel('Instructions (optional)',{exact:true}).fill(taskNote);
  await o.getByLabel('Assignee',{exact:true}).selectOption('2');
  await o.getByLabel('Due date and time (optional)',{exact:true}).fill(dueLocal);
  await o.getByLabel('Remind assignee at (optional)',{exact:true}).fill(remindLocal);
  check(await o.evaluate(()=>{
    const dialog=document.querySelector('#desk-dialog');
    return dialog.getBoundingClientRect().right<=innerWidth+1 && dialog.scrollWidth<=dialog.clientWidth+1;
  }),'the task form fits the phone viewport with its date and time controls');
  await o.screenshot({path:out+'/phone-task.png',fullPage:true});
  const taskAttempts=[],callsBeforeTask=providerCalls().length;
  await o.route('**/api/production-desk-v1.php',async route=>{
    const payload=route.request().postDataJSON();
    if(payload.action==='task_create_from_email'){
      taskAttempts.push(payload);
      if(taskAttempts.length===1){await route.fetch();await route.abort();return;}
    }
    await route.continue();
  });
  await o.getByRole('button',{name:'Create task',exact:true}).click();
  await o.locator('[data-form-status]').getByText('The task response could not be confirmed. Retry the same action.',{exact:true}).waitFor();
  await o.getByRole('button',{name:'Create task',exact:true}).click();
  await o.getByText('Production task created.',{exact:true}).waitFor();await o.unroute('**/api/production-desk-v1.php');
  const taskNodes=(await call(owner,'read',{production_id:pid})).nodes.filter(n=>n.kind==='production_task');
  check(taskNodes.length===1&&taskAttempts.length===2&&taskAttempts[0].operation_id===taskAttempts[1].operation_id&&providerCalls().length===callsBeforeTask,'a lost save response retries one native task without reading Gmail again');
  const task=taskNodes[0];
  check(task.source.task.email_id===mail.id&&task.source.task.story_id===story&&task.source.task.timezone==='America/Phoenix'&&task.source.task.assignee_id===2,'the task persists the exact email, story, assignee and local schedule');
  check(await o.locator('[data-node-id="'+task.id+'"] h2 em').count()===0,'the task title renders as literal text');
  await m.goto(origin+'/notifications.php');
  await m.locator('.notification-row').getByText('Production task assigned',{exact:true}).click();
  await m.getByRole('dialog').getByRole('heading',{name:taskTitle,exact:true}).waitFor();
  check(sql("echo $p->query(\"SELECT COUNT(*) FROM notifications WHERE type='production_task_assigned' AND user_id=2 AND is_read=1\")->fetchColumn();")==='1',
    'the assigned member can open the exact task from one in-app assignment notice after a retried save');
  const elapsedMinute=Math.floor(Date.now()/60000)*60-60;
  sql("$p->exec(\"UPDATE vp3_desk_tasks_v1 SET reminder_epoch="+elapsedMinute+" WHERE node_id='"+task.id+"'\");");
  const reminderPoll=()=>fetch(origin+'/api/agent-reminders-v1.php',{
    method:'POST',headers:{'Content-Type':'application/json',Cookie:'PHPSESSID='+member.session},
    body:JSON.stringify({action:'claim',csrf_token:member.csrf,owner_key:'2'})
  }).then(r=>r.json());
  check((await reminderPoll()).ok&&(await reminderPoll()).ok,'the current assignee can deliver a due task reminder through the native clock');
  const notices=JSON.parse(sql("echo json_encode($p->query(\"SELECT user_id FROM notifications WHERE type='production_task_reminder'\")->fetchAll(PDO::FETCH_ASSOC));"));
  check(notices.length===1&&Number(notices[0].user_id)===2,'the browser and repeated polls deliver one notification to the assignee');
  await m.goto(origin+'/notifications.php');
  await m.locator('.notification-row').getByText('Production task reminder',{exact:true}).click();
  await m.getByRole('dialog').getByRole('heading',{name:taskTitle,exact:true}).waitFor();
  await m.getByRole('button',{name:'Open story',exact:true}).waitFor();
  check(await m.getByRole('button',{name:'Open story',exact:true}).count()===1&&await m.getByRole('button',{name:'Edit task',exact:true}).count()===0&&
    sql("echo $p->query(\"SELECT is_read FROM notifications WHERE type='production_task_reminder'\")->fetchColumn();")==='1','the native notification opens the exact task and is marked read');
  await m.getByRole('button',{name:'Open source email',exact:true}).click();
  await m.getByText('Production email body <img src=x onerror=alert(1)> · first',{exact:true}).waitFor();
  await m.getByRole('dialog').getByRole('button',{name:taskTitle,exact:true}).click();
  await m.getByRole('button',{name:'Mark complete',exact:true}).click();
  await m.getByText('Production task completed.',{exact:true}).waitFor();
  check((await call(owner,'node_read',{production_id:pid,id:task.id})).node.source.task.completed,'the assignee’s completion updates the same task for the owner');
  await o.setViewportSize({width:1440,height:1050});
  await openCard(o,task.id);
  await o.getByRole('button',{name:'Edit task',exact:true}).click();
  check(await o.getByLabel('Task title',{exact:true}).inputValue()===taskTitle&&await o.getByLabel('Assignee',{exact:true}).inputValue()==='2','the owner can reopen the persisted task in the editor');
  await o.screenshot({path:out+'/desktop-task.png',fullPage:true});
  await o.getByLabel('Instructions (optional)',{exact:true}).fill('Use the west loading entrance.');
  await o.getByRole('button',{name:'Save task',exact:true}).click();
  await o.getByText('Production task updated.',{exact:true}).waitFor();
  const updated=(await call(member,'node_read',{production_id:pid,id:task.id})).node;
  check(updated.note==='Use the west loading entrance.'&&updated.source.task.email_id===mail.id&&updated.source.task.completed,'editing the shared task preserves its source link and completion');

  const queueTask=nonce(),queueTitle='Confirm permit pickup';
  const queued=await call(owner,'task_create_from_email',{
    production_id:pid,id:queueTask,email_id:mail.id,expected_revision:1,title:queueTitle,note:'Bring ID.',
    assignee_id:0,due_local:'',reminder_local:'',timezone:'America/Phoenix',operation_id:nonce()
  });
  assert.equal(queued.status,200,JSON.stringify(queued));
  check(await m.getByRole('button',{name:'Team Tasks',exact:true}).count()===0&&
    (await call(member,'task_queue',{scope:'team',production_id:pid})).status===403,'Team Tasks is private to the owner in the browser and API');
  await o.getByRole('button',{name:'Team Tasks',exact:true}).click();
  const ownerQueue=o.getByRole('dialog'),ownerRow=ownerQueue.locator('[data-production-task-id="'+queueTask+'"]');
  await ownerQueue.getByLabel('Production task filter',{exact:true}).selectOption('unassigned');
  await ownerRow.getByRole('button',{name:'Edit assignment',exact:true}).click();
  await o.getByLabel('Assignee',{exact:true}).selectOption('2');
  await o.getByLabel('Due date and time (optional)',{exact:true}).fill(dueLocal);
  await o.getByRole('button',{name:'Save task',exact:true}).click();
  await ownerQueue.getByRole('heading',{name:'Team Tasks',exact:true}).waitFor();
  await ownerRow.waitFor();
  check((await call(member,'node_read',{production_id:pid,id:queueTask})).node.source.task.assignee_id===2&&
    (await ownerRow.innerText()).includes('Due '),'the owner can assign and set a due time from the Team Tasks queue');
  await ownerRow.getByRole('button',{name:'Edit assignment',exact:true}).click();
  const currentDue=await o.getByLabel('Due date and time (optional)',{exact:true}).inputValue();
  const laterDue=new Date(Date.parse(currentDue+'Z')+3600000).toISOString().slice(0,16);
  await o.getByLabel('Due date and time (optional)',{exact:true}).fill(laterDue);
  await o.getByRole('button',{name:'Save task',exact:true}).click();
  await ownerQueue.getByRole('heading',{name:'Team Tasks',exact:true}).waitFor();
  await ownerRow.waitFor();
  await m.goto(origin+'/notifications.php');
  await m.locator('.notification-row').getByText('Production task due date changed',{exact:true}).click();
  await m.getByRole('dialog').getByRole('heading',{name:queueTitle,exact:true}).waitFor();
  check(sql("echo $p->query(\"SELECT COUNT(*) FROM notifications WHERE type='production_task_due_changed' AND user_id=2 AND is_read=1\")->fetchColumn();")==='1',
    'changing a deadline from Team Tasks opens the same task for the assignee through the new due-date notice');
  await o.screenshot({path:out+'/team-tasks.png',fullPage:true});

  await m.setViewportSize({width:390,height:844});
  const openMy=async()=>{
    await m.goto(origin+'/production-desk.php');
    await m.getByRole('button',{name:'My Production Tasks',exact:true}).click();
  };
  await openMy();
  const myRow=m.getByRole('dialog').locator('[data-production-task-id="'+queueTask+'"]');
  await myRow.getByRole('link',{name:'Open story',exact:true}).click();
  await m.getByRole('dialog').getByRole('heading',{name:'Arrival scene',exact:true}).waitFor();
  await openMy();
  await myRow.getByRole('link',{name:'Open email',exact:true}).click();
  await m.getByText('Production email body <img src=x onerror=alert(1)> · first',{exact:true}).waitFor();
  check(!new URL(m.url()).searchParams.has('source'),'the My Tasks source links open the exact email and story with native permissions');
  await openMy();
  await myRow.waitFor();
  check(await m.getByRole('dialog').evaluate(n=>n.scrollWidth<=n.clientWidth+1),'My Production Tasks fits the phone viewport');
  await m.screenshot({path:out+'/my-production-tasks.png',fullPage:true});
  const progressNote='Called the city permit office.';
  await myRow.getByText('Update progress',{exact:true}).click();
  await myRow.getByLabel('Progress',{exact:true}).selectOption('in_progress');
  await myRow.getByLabel('Progress note (optional)',{exact:true}).fill(progressNote);
  check(await m.getByRole('dialog').evaluate(n=>n.scrollWidth<=n.clientWidth+1),'the progress form fits the Production Home phone layout');
  await myRow.getByRole('button',{name:'Save progress',exact:true}).click();
  await m.getByRole('dialog').getByText('Production task progress updated.',{exact:true}).waitFor();
  await myRow.getByText(progressNote,{exact:true}).waitFor();
  const startedTask=(await call(owner,'node_read',{production_id:pid,id:queueTask})).node.source.task;
  check(startedTask.progress==='in_progress'&&startedTask.progress_note===progressNote,'Production Home saves the assignee’s progress and note to the shared task');
  const statusRetries=[];
  await m.route('**/api/production-desk-v1.php',async route=>{
    const payload=route.request().postDataJSON();
    if(payload.action==='task_status'){
      statusRetries.push(payload);
      if(statusRetries.length===1){await route.fetch();await route.abort();return;}
    }
    await route.continue();
  });
  await myRow.getByRole('button',{name:'Mark complete',exact:true}).click();
  await m.getByRole('dialog').getByText('The task response could not be confirmed. Retry the same action.',{exact:true}).waitFor();
  await myRow.getByRole('button',{name:'Mark complete',exact:true}).click();
  await m.getByRole('dialog').getByText('Production task completed.',{exact:true}).waitFor();
  await m.unroute('**/api/production-desk-v1.php');
  check(statusRetries.length===2&&statusRetries[0].operation_id===statusRetries[1].operation_id&&
    (await call(owner,'node_read',{production_id:pid,id:queueTask})).node.source.task.completed,'My Production Tasks completes the shared record and safely retries a lost response');
  await ownerQueue.getByLabel('Production task filter',{exact:true}).selectOption('completed');await ownerRow.waitFor();

  const sidebar=await mc.newPage();sidebar.setDefaultTimeout(12000);sidebar.on('pageerror',e=>errors.push(String(e)));
  await sidebar.setViewportSize({width:390,height:844});
  await sidebar.route('**/production-task-activity-fixture**',route=>route.fulfill({json:{ok:true,state:{
    contract:'vp3.agent.activity.v1',owner_user_id:2,agent_id:7,conversation_id:10,working_attention_binding:member.binding,
    observed_at:new Date().toISOString(),agent_name:'Agent',poll_seconds:30,coverage:{},
    pages:Object.fromEntries(['tasks','lists','reminders'].map(id=>[id,{next_cursor:null}])),
    sections:['tasks','lists','reminders'].map(id=>({id,label:id,items:[]}))
  }}}));
  await sidebar.route('**/production-task-controls-fixture**',route=>route.fulfill({json:{ok:true,items:[],next_cursor:''}}));
  await sidebar.goto(origin+'/task-sidebar-fixture.php');await sidebar.getByRole('button',{name:'Tasks and Lists',exact:true}).click();
  const popup=sidebar.locator('.vp3-chat-specialist-activity');
  await popup.getByRole('button',{name:'Open workspace',exact:true}).click();
  await popup.getByRole('button',{name:'My Production Tasks',exact:true}).click();
  await popup.getByLabel('Production task filter',{exact:true}).selectOption('completed');
  const sidebarRow=popup.locator('[data-production-task-id="'+queueTask+'"]');
  const mailLink=sidebarRow.getByRole('link',{name:'Open email',exact:true});
  check(await mailLink.getAttribute('target')==='_blank'&&await popup.evaluate(n=>n.scrollWidth<=n.clientWidth+1),'the Tasks & Lists sidebar fits mobile and opens sources without replacing Chat');
  await sidebar.screenshot({path:out+'/sidebar-production-tasks.png',fullPage:true});
  const reopenResponse=sidebar.waitForResponse(response=>response.url().includes('/api/production-desk-v1.php')&&
    response.request().postDataJSON()?.action==='task_status');
  await sidebarRow.getByRole('button',{name:'Reopen task',exact:true}).click();
  const reopened=await reopenResponse;
  assert.equal(reopened.status(),200,await reopened.text());
  await popup.getByText('Production task reopened.',{exact:true}).waitFor().catch(async error=>{
    throw new Error(error.message+' · '+await popup.innerText({timeout:1000}).catch(()=> 'Sidebar closed')+' · '+errors.join(', '));
  });
  check(await sidebar.locator('#chatInput').inputValue()==='Unsaved Chat draft'&&
    !(await call(owner,'node_read',{production_id:pid,id:queueTask})).node.source.task.completed,'sidebar actions update the shared task and preserve the Chat draft');
  await popup.getByLabel('Production task filter',{exact:true}).selectOption('open');
  const blockerNote='Waiting for <strong>signed permit</strong>.';
  await sidebarRow.getByText('Update progress',{exact:true}).click();
  await sidebarRow.getByLabel('Progress',{exact:true}).selectOption('blocked');
  await sidebarRow.getByLabel('Progress note (optional)',{exact:true}).fill(blockerNote);
  const progressRetries=[];
  await sidebar.route('**/api/production-desk-v1.php',async route=>{
    const payload=route.request().postDataJSON();
    if(payload.action==='task_progress'){
      progressRetries.push(payload);
      if(progressRetries.length===1){await route.fetch();await route.abort();return;}
    }
    await route.continue();
  });
  await sidebarRow.getByRole('button',{name:'Save progress',exact:true}).click();
  await popup.getByText('The task response could not be confirmed. Retry the same action.',{exact:true}).waitFor();
  await sidebarRow.getByRole('button',{name:'Save progress',exact:true}).click();
  await popup.getByText('Production task progress updated.',{exact:true}).waitFor();
  await sidebar.unroute('**/api/production-desk-v1.php');
  await sidebarRow.getByText(blockerNote,{exact:true}).waitFor();
  check(progressRetries.length===2&&progressRetries[0].operation_id===progressRetries[1].operation_id&&
    await sidebar.locator('#chatInput').inputValue()==='Unsaved Chat draft'&&await sidebarRow.locator('.vp3-production-task-note strong').count()===0,
    'the sidebar saves a literal blocker note, retries the same operation, and preserves the Chat draft');
  await ownerQueue.getByLabel('Production task filter',{exact:true}).selectOption('blocked');
  await ownerRow.getByText(blockerNote,{exact:true}).waitFor();
  check(await ownerQueue.locator('[data-production-task-id]').count()===1,'the Team Tasks Blocked filter shows the task and its note');
  await o.screenshot({path:out+'/team-blocked-tasks.png',fullPage:true});
  const ownerNotices=await oc.newPage();ownerNotices.setDefaultTimeout(12000);ownerNotices.on('pageerror',e=>errors.push(String(e)));
  await ownerNotices.goto(origin+'/notifications.php');
  await ownerNotices.locator('.notification-row').getByText('Production task blocked',{exact:true}).click();
  await ownerNotices.getByRole('dialog').getByRole('heading',{name:queueTitle,exact:true}).waitFor();
  await ownerNotices.getByRole('dialog').getByText(blockerNote,{exact:true}).waitFor();
  check(sql("echo $p->query(\"SELECT COUNT(*) FROM notifications WHERE type='production_task_blocked' AND user_id=1 AND is_read=1\")->fetchColumn();")==='1',
    'one blocker notice reaches the owner and opens the exact task with the assignee’s note');
  await ownerNotices.close();
  const ownerHistory=ownerRow.locator('.vp3-production-task-history');
  await ownerHistory.getByText('Task history',{exact:true}).click();
  await ownerHistory.getByText(blockerNote,{exact:true}).waitFor();
  const decision='Pick up the signed copy at <west desk>.';
  await ownerHistory.getByLabel('Reply',{exact:true}).fill(decision);
  const replyRetries=[];
  await o.route('**/api/production-desk-v1.php',async route=>{
    const payload=route.request().postDataJSON();
    if(payload.action==='task_reply'){
      replyRetries.push(payload);
      if(replyRetries.length===1){await route.fetch();await route.abort();return;}
    }
    await route.continue();
  });
  await ownerHistory.getByRole('button',{name:'Send reply',exact:true}).click();
  await ownerHistory.getByText('The reply could not be confirmed. Send it again to check.',{exact:true}).waitFor();
  await ownerHistory.getByRole('button',{name:'Send reply',exact:true}).click();
  await ownerHistory.getByText('Reply sent.',{exact:true}).waitFor();
  await o.unroute('**/api/production-desk-v1.php');
  check(replyRetries.length===2&&replyRetries[0].operation_id===replyRetries[1].operation_id&&
    await ownerHistory.getByText(decision,{exact:true}).count()===1&&await ownerRow.isVisible(),
    'the owner replies in Team Tasks and retrying a lost response leaves one dated message and keeps the task blocked');

  await m.goto(origin+'/notifications.php');
  await m.locator('.notification-row').getByText('Reply on production task',{exact:true}).click();
  const linkedHistory=m.getByRole('dialog').locator('.vp3-production-task-history');
  await m.getByRole('dialog').getByRole('heading',{name:queueTitle,exact:true}).waitFor();
  await linkedHistory.getByText(decision,{exact:true}).waitFor();
  check(await linkedHistory.locator('time[datetime]').count()>1&&
    sql("echo $p->query(\"SELECT COUNT(*) FROM notifications WHERE type='production_task_reply' AND user_id=2 AND is_read=1\")->fetchColumn();")==='1',
    'the reply notice opens the exact task and displays the dated discussion to the assignee');

  await openMy();
  const homeHistory=myRow.locator('.vp3-production-task-history');
  await homeHistory.getByText('Task history',{exact:true}).click();
  await homeHistory.getByText(decision,{exact:true}).waitFor();
  const followUp='The copy is there. I still need the witness signature.';
  await homeHistory.getByLabel('Reply',{exact:true}).fill(followUp);
  await homeHistory.getByRole('button',{name:'Send reply',exact:true}).click();
  await homeHistory.getByText('Reply sent.',{exact:true}).waitFor();
  check(await homeHistory.getByText(followUp,{exact:true}).isVisible()&&
    sql("echo $p->query(\"SELECT COUNT(*) FROM notifications WHERE type='production_task_reply' AND user_id=1\")->fetchColumn();")==='1',
    'the assignee can reply from Production Home and the owner receives the follow-up notice');

  const sidebarHistory=sidebarRow.locator('.vp3-production-task-history');
  await sidebarHistory.getByText('Task history',{exact:true}).click();
  await sidebarHistory.getByText(followUp,{exact:true}).waitFor();
  check(await popup.evaluate(n=>n.scrollWidth<=n.clientWidth+1)&&
    await sidebar.locator('#chatInput').inputValue()==='Unsaved Chat draft','Task history fits the mobile sidebar and keeps the Chat draft');
  await sidebarHistory.getByRole('button',{name:'Resume work',exact:true}).click();
  await popup.getByText('Production task resumed.',{exact:true}).waitFor();
  await ownerQueue.getByRole('button',{name:'Refresh tasks',exact:true}).click();
  await ownerRow.waitFor({state:'detached'});
  await sidebarHistory.getByText('Task history',{exact:true}).click();
  await sidebarHistory.getByText(followUp,{exact:true}).waitFor();
  check((await call(owner,'node_read',{production_id:pid,id:queueTask})).node.source.task.progress==='in_progress'&&
    await sidebarHistory.getByText('Work resumed',{exact:false}).isVisible()&&
    await sidebarHistory.getByRole('button',{name:'Send reply',exact:true}).count()===0,
    'resuming from the sidebar clears the Team Tasks blocker and retains its dated discussion');
  await sidebar.screenshot({path:out+'/resumed-task-history.png',fullPage:true});
  await sidebar.evaluate(()=>window.dispatchEvent(new Event('stonefellow:chat-context-changing')));
  await sidebar.locator('.vp3-production-task-queue').waitFor({state:'detached'});
  check(await sidebar.locator('[data-production-task-id]').count()===0,'the production queue closes when the Chat context changes');
  await o.getByRole('button',{name:'Close dialog',exact:true}).click();

  await openCard(o,story);
  const ownerReadiness=o.getByRole('region',{name:'Story readiness',exact:true});
  await ownerReadiness.getByText('Not reviewed',{exact:true}).waitFor();
  check(await ownerReadiness.getByText('1 open · 0 overdue · 0 blocked',{exact:true}).isVisible()&&
    await ownerReadiness.getByText('Next due ',{exact:false}).isVisible(),
    'the story details show the linked open work and its next deadline');

  const readinessRetries=[];
  await o.route('**/api/production-desk-v1.php',async route=>{
    const payload=route.request().postDataJSON();
    if(payload.action==='story_mark_ready'){
      readinessRetries.push(payload);
      if(readinessRetries.length===1){await route.fetch();await route.abort();return;}
    }
    await route.continue();
  });
  await ownerReadiness.getByRole('button',{name:'Mark Ready',exact:true}).click();
  await ownerReadiness.getByText('The story response could not be confirmed. Retry the same action.',{exact:true}).waitFor();
  await ownerReadiness.getByRole('button',{name:'Mark Ready',exact:true}).click();
  await ownerReadiness.getByText('Ready',{exact:true}).waitFor();
  await o.unroute('**/api/production-desk-v1.php');
  const storyCard=o.locator('.desk-card[data-node-id="'+story+'"]');
  check(readinessRetries.length===2&&readinessRetries[0].operation_id===readinessRetries[1].operation_id&&
    await storyCard.locator('[data-readiness=ready]').count()===1,
    'the owner marks the reviewed story Ready and a lost response replays the same review');

  await m.goto(origin+'/production-desk.php?production='+pid+'&source='+story);
  const memberReadiness=m.getByRole('region',{name:'Story readiness',exact:true});
  await memberReadiness.getByText('Ready',{exact:true}).waitFor();
  check(await memberReadiness.getByRole('button',{name:'Mark Ready',exact:true}).count()===0&&
    await m.getByRole('dialog').evaluate(n=>n.scrollWidth<=n.clientWidth+1)&&
    (await call(member,'story_mark_ready',{production_id:pid,id:story,expected_revision:1,review_token:'a'.repeat(64),operation_id:nonce()})).status===403,
    'a production member sees mobile readiness but cannot mark a story Ready in the browser or API');
  await m.screenshot({path:out+'/story-readiness-phone.png',fullPage:true});
  await memberReadiness.getByRole('button',{name:queueTitle,exact:true}).click();
  await m.getByRole('dialog').getByRole('heading',{name:queueTitle,exact:true}).waitFor();
  await m.getByRole('dialog').locator('.vp3-production-task-history').getByText(followUp,{exact:true}).waitFor();
  check(await m.getByRole('dialog').getByRole('heading',{name:queueTitle,exact:true}).isVisible(),
    'the story task link opens that exact task and its authorized blocker discussion');

  await m.getByRole('dialog').getByText('Update progress',{exact:true}).click();
  await m.getByRole('dialog').getByLabel('Progress',{exact:true}).selectOption('blocked');
  await m.getByRole('dialog').getByLabel('Progress note (optional)',{exact:true}).fill('Recording access needs a second signature.');
  await m.getByRole('dialog').getByRole('button',{name:'Save progress',exact:true}).click();
  await m.getByText('Production task progress updated.',{exact:true}).waitFor();
  await ownerReadiness.getByRole('button',{name:'Refresh readiness',exact:true}).click();
  await ownerReadiness.getByText('Needs review',{exact:true}).waitFor();
  check(await ownerReadiness.getByText('1 open · 0 overdue · 1 blocked',{exact:true}).isVisible()&&
    await storyCard.locator('[data-readiness=needs_review]').count()===1,
    'a newly blocked task moves the Ready story back to Needs review in both detail and card');
  await o.getByRole('button',{name:'Close dialog',exact:true}).click();

  await o.setViewportSize({width:390,height:844});
  const reviewHome=o.getByRole('region',{name:'Story Review Queue',exact:true});
  const reviewRow=reviewHome.locator('[data-story-id="'+story+'"]');
  let failReviews=true;
  await o.route('**/api/production-desk-v1.php',async route=>{
    if(failReviews&&route.request().postDataJSON().action==='story_review_queue'){
      failReviews=false;await route.fulfill({status:503,json:{ok:false,error:'Story reviews are temporarily unavailable.'}});return;
    }
    await route.continue();
  });
  await o.getByRole('button',{name:'Production Home',exact:true}).click();
  await reviewHome.getByText('Story reviews are temporarily unavailable.',{exact:true}).waitFor();
  await reviewHome.getByRole('button',{name:'Retry story reviews',exact:true}).click();
  await reviewRow.getByRole('heading',{name:'Arrival scene',exact:true}).waitFor();
  await o.unroute('**/api/production-desk-v1.php');
  check(await reviewRow.getByText('Desert production',{exact:true}).isVisible()&&
    await reviewRow.getByText('Task blocked · '+queueTitle,{exact:false}).isVisible()&&
    await reviewRow.getByText('Next due ',{exact:false}).isVisible()&&
    await o.evaluate(()=>document.querySelector('.desk-workspace').scrollWidth<=document.querySelector('.desk-workspace').clientWidth+1),
    'Production Home recovers from a temporary review error and shows the exact blocker and deadline on a phone');
  await o.screenshot({path:out+'/story-review-queue-phone.png',fullPage:true});

  await m.goto(origin+'/production-desk.php');await m.getByText('Productions ready.',{exact:true}).waitFor();
  const memberReviews=await call(member,'story_review_queue');
  check(await m.getByRole('region',{name:'Story Review Queue',exact:true}).count()===0&&memberReviews.items.length===0&&
    (await call(owner,'story_review_queue',{}, {'X-VP3-Working-Attention':'wrong'})).status===403,
    'the review queue is scoped to owned productions and requires the current page binding');

  await reviewRow.getByRole('link',{name:'Open task',exact:true}).click();
  const queueDialog=o.getByRole('dialog');
  await queueDialog.getByRole('heading',{name:queueTitle,exact:true}).waitFor();
  await queueDialog.getByText('Recording access needs a second signature.',{exact:true}).first().waitFor();
  check(await queueDialog.getAttribute('data-node-id')===queueTask,'Open task opens the exact blocker and its authorized history');
  await o.getByRole('button',{name:'Close dialog',exact:true}).click();
  await o.getByRole('button',{name:'Production Home',exact:true}).click();
  await reviewRow.getByRole('link',{name:'Open story',exact:true}).click();
  await ownerReadiness.getByText('Needs review',{exact:true}).waitFor();
  check(await queueDialog.getAttribute('data-node-id')===story,'Open story opens the exact flagged story');
  await ownerReadiness.getByRole('button',{name:'Mark Ready',exact:true}).click();
  await ownerReadiness.getByText('Ready',{exact:true}).waitFor();
  await o.getByRole('button',{name:'Close dialog',exact:true}).click();
  await o.getByRole('button',{name:'Production Home',exact:true}).click();
  await reviewHome.getByText('No stories need review.',{exact:true}).waitFor();
  check(await reviewRow.count()===0,'marking the exact story Ready removes its row on return to Production Home');
  await o.goto(origin+'/production-desk.php?production='+pid);
  await o.getByText('Desk ready. Your layout is private.',{exact:true}).waitFor();

  await o.setViewportSize({width:390,height:844});await openPicker();await o.getByRole('button',{name:'Search emails',exact:true}).click();await o.getByRole('button',{name:'Preview email',exact:true}).first().click();await o.getByText('Production email body <img src=x onerror=alert(1)> · first',{exact:true}).waitFor();
  check(await o.evaluate(()=>document.documentElement.scrollWidth<=innerWidth+1),'the email picker fits the phone viewport without horizontal overflow');
  await o.screenshot({path:out+'/phone-picker.png',fullPage:true});
  await o.setViewportSize({width:1440,height:1050});await o.screenshot({path:out+'/desktop-picker.png',fullPage:true});await reader.goto(origin+'/email-reader-fixture.php');await reader.getByRole('button',{name:'Add to production',exact:true}).click();await reader.getByLabel('Production',{exact:true}).selectOption(pid);await reader.getByLabel('Story (optional)').selectOption(story);await reader.screenshot({path:out+'/reader-destination.png',fullPage:true});
  check(providerCalls().every(c=>c.method==='GET'&&!c.path.includes('/attachments')&&!c.path.includes('/send')),'all browser journeys used only fixed read-only Gmail message requests');
  check(errors.length===0&&serverErrors==='', 'native HTTP and actual Chrome complete without PHP or JavaScript errors');
  console.log('PRODUCTION_EMAIL_BROWSER_V1=PASS '+checks+' checks');
}finally{await browser?.close();server?.kill('SIGTERM');await delay(100);rmSync(root,{recursive:true,force:true});}
