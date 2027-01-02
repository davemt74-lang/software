import {openPhoneApp} from './fixtures/phone-navigation-v1.mjs';
import assert from 'node:assert/strict';
import {execFileSync,spawn} from 'node:child_process';
import {randomUUID} from 'node:crypto';
import {mkdtempSync,rmSync,symlinkSync} from 'node:fs';
import {createRequire} from 'node:module';
import {tmpdir} from 'node:os';
import path from 'node:path';
import {setTimeout as delay} from 'node:timers/promises';
import {fileURLToPath} from 'node:url';
import {localPort,preparePhoneSite,watchPhoneApi} from './fixtures/phone-site-v1.mjs';

const {chromium,webkit,request}=createRequire(import.meta.url)(process.env.VP3_PLAYWRIGHT_MODULE||'playwright');
const repo=fileURLToPath(new URL('..',import.meta.url)),temp=mkdtempSync(path.join(tmpdir(),'vp3-phone-work-'));
const site=path.join(temp,'web'),sessions=path.join(temp,'sessions'),php=process.env.VP3_PHP_BINARY||'php';
const endpoint='/api/phone-location-v1.php',tracking='/api/phone-tracking-v1.php';
let browser,mobile,server,logs='';
try{
  const [owner]=preparePhoneSite(repo,site,sessions,php);
  const port=await localPort(),baseURL='http://127.0.0.1:'+port;
  server=spawn(php,['-d','session.save_path='+sessions,'-d','display_errors=0','-d','log_errors=1','-d','error_reporting=-1','-S','127.0.0.1:'+port,'-t',site],{stdio:['ignore','ignore','pipe']});
  server.stderr.on('data',b=>{logs+=b;});
  const ready=await request.newContext({baseURL});
  for(let i=0;i<60;i++){try{if((await ready.get('/health.txt')).ok())break;}catch{}await delay(100);}
  browser=await chromium.launch({headless:true,args:['--no-sandbox'],executablePath:process.env.PLAYWRIGHT_CHROMIUM_EXECUTABLE_PATH||undefined});
  mobile=process.env.VP3_REPLY_WEBKIT?await webkit.launch():browser;
  const main=await (process.env.VP3_PROJECT_OWNER_WEBKIT?mobile:browser).newContext({baseURL}),phone=await mobile.newContext({baseURL,isMobile:true,hasTouch:true,viewport:{width:390,height:740}});
  await main.addCookies([{name:'PHPSESSID',value:owner.session,url:baseURL}]);
  const mainHeaders={'X-VP3-Working-Attention':owner.binding};
  async function post(api,url,data,headers={}){const r=await api.post(url,{headers,data});const j=await r.json();return {status:r.status(),...j};}
  async function mainAction(action,data={}){return post(main.request,tracking,{action,csrf_token:owner.csrf,...data},mainHeaders);}
  function ok(r){assert.equal(r.ok,true,JSON.stringify(r));return r;}
  const invite=ok(await mainAction('invite',{request_id:randomUUID()}));
  const claim=ok(await post(phone.request,endpoint,{action:'claim',invite:new URL(invite.phone_url,baseURL).hash.slice(8),name:'Dave'},{'X-VP3-Phone':'1'}));
  let d=claim.device;d=ok(await mainAction('approve',{device_id:d.id,generation:d.generation,allow_location:false,request_id:randomUUID()})).device;
  const sql=(work,...args)=>execFileSync(php,['-r',`
    define('STONEFELLOW_ROOT',$argv[1]);
    function url(string $path):string{return $path;}
    require $argv[2].'/tests/phone-push-delivery-fixture-v1.php';
    $GLOBALS['ppd_db']=$pdo=ppd_connect('sqlite:'.dirname($argv[1]).'/data.sqlite');
    $id=$argv[3];$now=time();
    ${work}`,site,repo,d.id,...args],{encoding:'utf8'}).trim();
  const ownerPage=await main.newPage(),holder=await phone.newPage(),errors=[];
  for(const p of [ownerPage,holder]){
    p.setDefaultTimeout(14000);p.on('pageerror',e=>errors.push(e.message));
  }
  const profile=randomUUID().replaceAll('-',''),exchange=randomUUID().replaceAll('-','');
  sql("vp3_phone_sql_v1($pdo,'INSERT INTO vp3_phone_communication_profiles_v1(owner_user_id,device_id,profile_id,revision,owner_requests,holder_requests,updated_epoch) VALUES(1,?,?,1,1,1,?)',[$id,$argv[4],$now]);",profile);
  sql("require_once $argv[2].'/includes/phone-tracking-chat-v1.php';vp3_main_feed_install_v1($pdo);"+
      "$pdo->exec(file_get_contents($argv[2].'/tests/fixtures/phone-camera-chat-shell.sql'));");
  const create=(ref,kind,message)=>mainAction('information_create',{device_id:d.id,generation:d.generation,profile_id:profile,
    profile_revision:1,exchange_id:ref,kind,message,request_id:randomUUID()});
  const pick=id=>holder.locator('[data-exchange-id="'+id+'"]');
  const button=(card,name)=>card.getByRole('button',{name,exact:true});
  const phoneIdle=watchPhoneApi(holder);
  const open=async()=>{
    await phoneIdle();
    await holder.goto('/phone-location.php');
    await openPhoneApp(holder,'requests');
    await holder.locator('#phone-information > summary').waitFor();
  };
  const count=table=>Number(sql('echo $pdo->query("SELECT COUNT(*) FROM '+table+'")->fetchColumn();'));
  // A live Chat poll can win the race with the closed-Chat publisher. Check
  // the actual receipts for this phone after both paths have had a chance.
  const receipts=expected=>{
    const counts=sql(`require_once $argv[2].'/includes/phone-tracking-chat-v1.php';
      vp3_reply_publish_v1($pdo,$now);
      $more=vp3_reply_publish_v1($pdo,$now);
      $q=$pdo->prepare("SELECT COUNT(*),COUNT(DISTINCT query_hash) FROM vp3_phone_chat_turns_v1
        WHERE map_link='information' AND query_hash IS NOT NULL AND conversation_id=8 AND map_device_id=?");
      $q->execute([$id]);
      echo json_encode([$more,...$q->fetch(PDO::FETCH_NUM)]);`);
    assert.deepEqual(JSON.parse(counts).map(Number),[0,expected,expected]);
  };
  sql("require_once $argv[2].'/includes/agent-task-controls-v1.php';reminder_schema_v1($pdo);vp3_task_controls_schema_v1($pdo);vp3_task_daily_schema_v2($pdo);");
  ownerPage.on('dialog',dialog=>dialog.accept());
  const chat=()=>ownerPage.goto('/chat.php?agent=system&conversation_id=8');
  const receipt=text=>ownerPage.locator('#chatThread [data-chat-message-role="assistant"]').filter({hasText:text}).first();
  const show=async(text,name='Conversation')=>{
    const post=receipt(text);
    await post.getByRole('link',{name,exact:true}).click();
    const thread=post.locator('.phone-request-thread');
    await button(thread,'Refresh').waitFor();
    return thread;
  };
  const before=count('agent_memory_items'),chats=count('chat_conversations');
  if(process.argv.includes('--recovery')){
    const {testRecovery}=await import('./fixtures/phone-recovery-browser-v1.mjs');
    symlinkSync(path.join(repo,'vendor'),path.join(site,'vendor'),'dir');
    const run=()=>JSON.parse(execFileSync(php,[path.join(site,'phone-push-worker-v1.php')],{encoding:'utf8',cwd:site,timeout:20000}));
    await testRecovery({mobile,baseURL,mainAction,ok,post,endpoint,ownerPage,holder,button,sql,open,errors,count,chats,before,run});
  }else if(process.argv.includes('--routines')){
    const {testRoutines}=await import('./fixtures/phone-routines-browser-v1.mjs');
    symlinkSync(path.join(repo,'vendor'),path.join(site,'vendor'),'dir');
    const run=()=>JSON.parse(execFileSync(php,[path.join(site,'phone-push-worker-v1.php')],{encoding:'utf8',cwd:site,timeout:20000}));
    await testRoutines({mobile,baseURL,mainAction,ok,post,endpoint,ownerPage,holder,button,sql,open,chat,errors,count,chats,before,run});
  }else if(process.argv.includes('--projects')){
    const {testProjects}=await import('./fixtures/phone-projects-browser-v1.mjs');
    await testProjects({mobile,baseURL,mainAction,ok,post,endpoint,ownerPage,holder,button,sql,open,chat,errors,count,chats,before});
  }else if(process.argv.includes('--scheduled-worker')){
    const at=Math.floor(Date.now()/1000)+3600;
    const result=ok(await mainAction('phone_response',{operation:'delegate',conversation_id:8,agent_id:0,
      confirmed:true,plan_id:randomUUID().replaceAll('-',''),title:'Test maintenance',message:'Inspect the kitchen',
      recipients:[{device_id:d.id,generation:d.generation,profile_id:profile,profile_revision:1}],
      start:at,due:at+3*86400,repeat:'weekly',count:4,timezone:'America/Phoenix'}));
    assert.equal(result.state,'scheduled');
    await phone.close();await main.close();
    symlinkSync(path.join(repo,'vendor'),path.join(site,'vendor'),'dir');
    const run=()=>{
      const output=execFileSync(php,[path.join(site,'phone-push-worker-v1.php')],{encoding:'utf8',cwd:site,timeout:20000});
      assert.equal(JSON.parse(output).attempted,0);
    };
    assert.equal(count('vp3_phone_push_outbox_v1'),0);
    run();assert.equal(count('vp3_phone_information_v1'),0);
    sql('$pdo->exec("UPDATE vp3_phone_plans_v1 SET fire_at=".$now);');
    run();run();
    assert.equal(count('vp3_phone_information_v1'),1);
    assert.equal(count('agent_memory_items'),before+1);
    assert.equal(count('vp3_phone_chat_turns_v1'),1);
    sql('$pdo->exec("UPDATE vp3_phone_work_routes_v1 SET changed_epoch=".($now-86500));$pdo->exec("UPDATE vp3_phone_information_v1 SET work_watch=".$now);');
    run();run();
    assert.equal(count('vp3_phone_chat_turns_v1'),2);
    assert.equal(count('chat_conversations'),chats);
    console.log('PASS five real cron launches with both apps closed, no early send, one assignment, one stall notice and zero duplicates');
  }else if(process.argv.includes('--delegation')){
    const {testDelegation}=await import('./fixtures/phone-delegation-browser-v1.mjs');
    await testDelegation({ownerPage,holder,button,sql,open,chat,count,chats,before,errors,mainAction});
  }else{
  ok(await create(exchange,'question','What needs fixing?'));
  await open();
  const root=pick(exchange);
  await root.getByText('Ask a question',{exact:true}).click();
  await root.getByLabel('Progress note or question').fill('Which room?');
  await button(root,'Send question').click();
  await root.getByText('Which room?',{exact:true}).waitFor();
  await chat();
  const ask=await show('Which room?','Answer question');
  await ask.getByLabel('Answer for Dave').fill('The kitchen');
  await button(ask,'Send answer').click();
  await ask.getByText(/Answer sent/).waitFor();
  await open();
  await root.getByText('The kitchen',{exact:true}).waitFor();
  await button(root,'Accept request').click();
  await root.getByLabel('Your response').fill('Leaking pipe');
  await root.getByText(/Draft saved on this phone/).waitFor();
  await button(root,'Send response').click();
  await root.getByText('Response: Leaking pipe').waitFor();
  receipts(1);
  await chat();
  const thread=await show('Leaking pipe');
  if(process.argv.includes('--coordination')){
    const {testDispatch}=await import('./fixtures/phone-dispatch-browser-v1.mjs');
    await testDispatch({thread,mobile,baseURL,mainAction,ok,post,endpoint,ownerPage,holder,button,sql,open,chat,receipts,errors,count,chats,before});
  }else{
  await thread.getByText('Assign linked task',{exact:true}).click();
  await thread.getByLabel('Task title').fill('Arrange repairs');
  await thread.getByLabel('Instructions for Dave').fill('Please arrange a plumber');
  const local=time=>new Date(time-new Date(time).getTimezoneOffset()*60000).toISOString().slice(0,16);
  await thread.getByLabel('Deadline').fill(local(Date.now()+172800000));
  await thread.getByLabel('Check-in (optional)').fill(local(Date.now()+3600000));
  await button(thread,'Create and assign').click();
  await thread.getByText('Task created and assigned.').waitFor();
  assert.equal(count('agent_memory_items'),before+1);
  const taskId=()=>sql('echo $pdo->query("SELECT exchange_id FROM vp3_phone_information_v1 WHERE work_id>0 ORDER BY thread_step DESC LIMIT 1")->fetchColumn();');
  const task=pick(taskId());
  await open();
  await button(task,'Accept request').click();
  const update=async(label,note)=>{
    await task.getByText('Report progress or ask a question',{exact:true}).click();
    await task.getByLabel('Progress note or question').fill(note);
    await button(task,label).click();
    await task.getByText(note,{exact:true}).waitFor();
  };
  await update('Started','Checking availability');
  await update('Blocked','Waiting for confirmation');
  await update('In progress','Thursday appointment');
  await button(task,'Snooze 1 hour').click();
  await task.getByText(/Reminder snoozed/).waitFor();
  await task.getByText('Report progress or ask a question',{exact:true}).click();
  await button(task,'Add progress photo').click();
  const evidence=holder.locator('[data-exchange-id]').filter({hasText:'Optional progress photo'}).first();
  await evidence.getByLabel('Choose attachment').setInputFiles({name:'repair.png',mimeType:'image/png',
    buffer:Buffer.from('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+ip1sAAAAASUVORK5CYII=','base64')});
  await evidence.getByText(/Draft saved on this phone/).waitFor();
  await evidence.getByLabel('Caption (optional)').fill('New seal');
  await evidence.getByText(/Draft saved on this phone/).waitFor();
  assert.equal(await button(evidence,'Share selected file').isDisabled(),true);
  await evidence.getByRole('checkbox').check();
  await button(evidence,'Share selected file').click();
  await evidence.getByText('Caption: New seal').waitFor();
  const finish=async(card,text)=>{
    await card.getByLabel('Your response').fill(text);
    await card.getByText(/Draft saved on this phone/).waitFor();
    await button(card,'Submit for review').click();
    await card.getByText('Response: '+text,{exact:true}).waitFor();
  };
  await finish(task,'First repair complete');
  receipts(3);
  await chat();
  const review=await show('First repair complete');
  await review.getByText(/Thursday appointment/).waitFor();
  await button(review,'Open photo').click();
  await review.locator('img').waitFor();
  assert.equal(await button(review,'Mark resolved').count(),0);
  await review.getByText('Request changes',{exact:true}).click();
  await review.getByLabel('Changes needed').fill('Please check once more for a leak');
  await button(review,'Send changes').click();
  await review.getByText(/Changes requested. The same task remains open/).waitFor();
  assert.equal(count('agent_memory_items'),before+1);
  await open();
  const again=pick(taskId());
  await button(again,'Accept request').click();
  await finish(again,'Dry and confirmed');
  receipts(4);
  await ownerPage.setViewportSize({width:360,height:740});
  await chat();
  const final=await show('Dry and confirmed');
  const noOverflow=box=>box.evaluate(e=>e.scrollWidth<=e.clientWidth+1);
  assert.ok(await noOverflow(final)&&await noOverflow(again),'narrow review and phone fit');
  await button(final,'Approve completion').click();
  await final.getByText('Work approved. Task completed.').waitFor();
  await final.getByText('Review this assignment').click();
  await final.getByLabel('Check-in timing').selectOption('early');
  await final.getByLabel('Progress reports').selectOption('brief');
  await final.getByLabel('When to intervene').selectOption('check');
  await button(final,'Save review').click();
  await final.getByText('Review saved.').waitFor();
  await open();
  await again.getByText('Resolved',{exact:true}).waitFor();
  assert.equal(sql('echo json_decode($pdo->query("SELECT metadata_json FROM agent_memory_items WHERE id=(SELECT MAX(work_id) FROM vp3_phone_information_v1)")->fetchColumn(),true)["task_status"];'),'completed');
  assert.equal(count('chat_conversations'),chats);
  assert.deepEqual(errors,[]);
  console.log('PASS phone task assignment, pre-acceptance question, inline reply, progress, snooze, authorized photo, rework, approval and owner review');
  }
  }
} catch(error){
  console.error(logs.split('\n').filter(s=>/Fatal error|Uncaught|Warning|\[4\d\d\]|\[5\d\d\]/.test(s)).slice(-8));throw error;
} finally{
  if(mobile!==browser)await mobile?.close();await browser?.close();server?.kill();rmSync(temp,{recursive:true,force:true});
}
