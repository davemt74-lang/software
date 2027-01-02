import {openPhoneApp} from './fixtures/phone-navigation-v1.mjs';
import assert from 'node:assert/strict';
import {execFileSync,spawn} from 'node:child_process';
import {randomUUID} from 'node:crypto';
import {mkdtempSync,rmSync,writeFileSync} from 'node:fs';
import {createRequire} from 'node:module';
import {tmpdir} from 'node:os';
import path from 'node:path';
import {setTimeout as delay} from 'node:timers/promises';
import {fileURLToPath} from 'node:url';
import {localPort,preparePhoneSite,watchPhoneApi} from './fixtures/phone-site-v1.mjs';

const {chromium,webkit,request}=createRequire(import.meta.url)(process.env.VP3_PLAYWRIGHT_MODULE||'playwright');
const repo=fileURLToPath(new URL('..',import.meta.url)),temp=mkdtempSync(path.join(tmpdir(),'vp3-phone-reply-'));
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
  const main=await browser.newContext({baseURL}),phone=await mobile.newContext({baseURL,isMobile:true,hasTouch:true,viewport:{width:390,height:740}});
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
  // A browser can resolve register() with no registration. Foreground
  // Requests must remain usable without a receipt flusher or runtime errors.
  const restricted=await browser.newPage({baseURL,serviceWorkers:'block'});
  restricted.on('pageerror',e=>errors.push(e.message));
  await restricted.goto('/phone-location.php');
  await restricted.waitForFunction(()=>['unavailable','unsupported'].includes(document.getElementById('phone-install-panel').dataset.workerState));
  await restricted.evaluate(()=>{
    window.dispatchEvent(new Event('pageshow'));window.dispatchEvent(new Event('online'));
    document.dispatchEvent(new Event('visibilitychange'));
  });
  await restricted.close();
  assert.deepEqual(errors,[]);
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
  const publish=()=>Number(sql("require_once $argv[2].'/includes/phone-tracking-chat-v1.php';echo vp3_reply_publish_v1($pdo,$now);"));
  const requests=[],chunks=[];
  let dropMiddle=true,dropFinal=true,dropText=true;
  // Let the real origin commit each write, then drop its response before
  // the app can read it. This also covers a service-worker-controlled page.
  await phone.exposeFunction('loseAcknowledgment',({action,offset,total_bytes})=>{
    requests.push(action);
    if(action==='information_chunk'){
      chunks.push(offset);
      if(dropMiddle&&offset>0){dropMiddle=false;return true;}
      if(dropFinal&&offset+196608>=total_bytes){dropFinal=false;return true;}
    }
    if(dropText&&action==='information_reply'){dropText=false;return true;}
    return false;
  });
  await phone.addInitScript(()=>{
    const send=window.fetch.bind(window);
    window.fetch=async (url,options)=>{
      const response=await send(url,options);
      if(String(url).includes('/api/phone-location-v1.php')&&response.ok&&typeof options?.body==='string'){
        const {action,offset,total_bytes}=JSON.parse(options.body);
        if(action?.startsWith('information_')&&await window.loseAcknowledgment({action,offset,total_bytes})){
          await response.arrayBuffer();throw new TypeError('Connection lost');
        }
      }
      return response;
    };
  });
  const text=randomUUID().replaceAll('-',''),doc=randomUUID().replaceAll('-','');
  ok(await create(exchange,'photo_request','Photo of the garden'));
  ok(await create(text,'question','When can you visit?'));
  ok(await create(doc,'file_request','Please share a document'));
  await open();
  for(const ref of [exchange,text,doc])await button(pick(ref),'Accept request').click();
  const answer=pick(text).getByLabel('Your response'),msg='Tomorrow at noon ✓';
  await answer.fill(msg);
  await pick(text).getByText(/Draft saved on this phone/).waitFor();
  const file=pick(doc).getByLabel('Choose attachment');
  await file.setInputFiles({name:'notes.txt',mimeType:'text/plain',buffer:Buffer.from('A private document')});
  await pick(doc).getByText(/Draft saved on this phone/).waitFor();
  const photo=pick(exchange),choose=photo.getByLabel('Choose attachment');
  await choose.setInputFiles({name:'broken.png',mimeType:'image/png',buffer:Buffer.from('bad image')});
  await photo.getByText(/cannot open that photo/).waitFor();
  assert.equal(await button(photo,'Share selected file').isDisabled(),true);
  const image=await holder.evaluate(()=>{
    const c=document.createElement('canvas');c.width=2880;c.height=1620;
    const ctx=c.getContext('2d'),im=ctx.createImageData(c.width,c.height);
    let x=411;
    for(let i=0;i<im.data.length;i+=4){
      x=(Math.imul(1664525,x)+1013904223)>>>0;
      im.data[i]=x>>>24;im.data[i+1]=(x>>>16)&255;im.data[i+2]=(x>>>8)&255;im.data[i+3]=255;
    }
    ctx.putImageData(im,0,0);return c.toDataURL('image/png').split(',')[1];
  });
  const source=Buffer.from(image,'base64');
  assert.ok(source.length>2097152);
  const photoPath=path.join(temp,'garden.png');
  writeFileSync(photoPath,source);
  await choose.setInputFiles(photoPath);
  await photo.getByText(/Draft saved on this phone/).waitFor();
  await photo.getByText(/Prepared JPEG/).waitFor();
  await photo.getByLabel('Caption (optional)').fill('Behind the refrigerator');
  await photo.getByText(/Draft saved/).waitFor();
  const preview=photo.getByRole('img',{name:'Photo to share'});
  await preview.waitFor();
  const previewSize=await preview.evaluate(async i=>{await i.decode();return [i.naturalWidth,i.naturalHeight];});
  assert.equal(previewSize[0]/previewSize[1],16/9);
  assert.ok(previewSize[0]<2880,'an oversized photo is reduced before upload');
  assert.equal(requests.filter(s=>s==='information_reply'||s==='information_chunk').length,0,'choosing saves only on the device');
  await open();
  for(const ref of [text,exchange,doc])await pick(ref).getByText(/Draft restored/).waitFor();
  assert.equal(await answer.inputValue(),msg);
  assert.equal(await photo.getByLabel('Caption (optional)').inputValue(),'Behind the refrigerator');
  assert.equal(await photo.getByRole('checkbox').isChecked(),false);
  assert.equal(chunks.length,0);
  await button(pick(doc),'Discard draft').click();
  await pick(doc).getByText('Draft removed.').waitFor();
  await open();
  await photo.getByText(/Draft restored/).waitFor();
  assert.equal(await button(pick(doc),'Discard draft').isVisible(),false);
  await button(pick(text),'Send response').click();
  await pick(text).getByText('Response: '+msg,{exact:true}).waitFor();
  assert.equal(requests.filter(s=>s==='information_reply').length,1);
  await photo.getByLabel('AI analysis').selectOption('on');
  await photo.getByRole('checkbox').check();
  await button(photo,'Share selected file').click();
  await button(photo,'Resume upload').waitFor();
  assert.deepEqual(chunks,[0,196608]);
  assert.equal(count('vp3_phone_reply_parts_v1'),2);
  assert.equal(count('vp3_phone_information_files_v1'),0);
  await phone.setOffline(true);await holder.waitForFunction(()=>!navigator.onLine);
  await phone.setOffline(false);
  await open();await photo.getByText(/Draft restored/).waitFor();
  assert.deepEqual(chunks,[0,196608]);
  assert.equal(await photo.getByRole('checkbox').isChecked(),false);
  assert.equal(await photo.getByLabel('AI analysis').inputValue(),'off');
  await holder.setViewportSize({width:320,height:688});
  assert.ok(await holder.evaluate(()=>document.documentElement.scrollWidth<=innerWidth+1),'single page fits a narrow phone');
  await photo.getByLabel('AI analysis').selectOption('on');
  await photo.getByRole('checkbox').check();
  await button(photo,'Resume upload').click();
  await button(photo,'Download file').waitFor();
  assert.equal(dropFinal,false);
  assert.deepEqual(chunks,chunks.map((_,i)=>i*196608),'each piece transferred exactly once despite lost replies');
  assert.equal(count('vp3_phone_reply_parts_v1'),0);
  assert.equal(count('vp3_phone_information_files_v1'),1);
  const saved=JSON.parse(sql('echo json_encode($pdo->query("SELECT byte_count,mime,digest FROM vp3_phone_information_files_v1")->fetch());'));
  assert.ok(saved.byte_count<=2097152&&saved.byte_count>393216&&saved.mime==='image/jpeg');
  assert.equal(publish(),2);
  assert.equal(publish(),0);
  assert.equal(count('vp3_phone_reply_reviews_v1'),1);
  await ownerPage.goto('/chat.php?agent=system&conversation_id=8');
  const receipt=ownerPage.locator('#chatThread [data-chat-message-role="assistant"]').filter({hasText:'Photo of the garden'});
  await receipt.getByRole('link',{name:'View photo'}).click();
  const ownerImage=receipt.locator('.phone-check-result img');
  await ownerImage.waitFor();
  assert.deepEqual(await ownerImage.evaluate(i=>[i.naturalWidth,i.naturalHeight]),previewSize);
  await button(receipt,'Close photo').click();
  assert.equal(await ownerImage.count(),0);
  await ownerPage.locator('#chatThread').getByText(new RegExp(msg)).first().waitFor();
  ownerPage.once('dialog',dialog=>dialog.dismiss());
  await receipt.getByRole('link',{name:'Analyze photo'}).click();
  assert.equal(sql("echo (int)$pdo->query('SELECT started_epoch FROM vp3_phone_reply_reviews_v1')->fetchColumn();"),'0','viewing does not authorize analysis');
  // Open a real Main Feed turn, request a retake, review both photos and close the loop.
  const thread=receipt.locator('.phone-request-thread');
  await receipt.getByRole('link',{name:'Conversation',exact:true}).click();
  await thread.getByText('Phone · Behind the refrigerator').waitFor();
  await button(thread,'Draft my task').click();
  assert.match(await ownerPage.locator('#chatInput').inputValue(),/Behind the refrigerator/);
  await button(thread,'Draft reminder').click();
  await thread.getByText(/Finish your current/).waitFor();
  await ownerPage.locator('#chatInput').fill('');
  await button(thread,'Draft reminder').click();
  assert.match(await ownerPage.locator('#chatInput').inputValue(),/Remind me tomorrow/);
  await ownerPage.locator('#chatInput').fill('');
  ownerPage.once('dialog',dialog=>dialog.accept());
  await button(thread,'Confirm receipt').click();
  await thread.getByText('Receipt confirmed.',{exact:true}).waitFor();
  const select=thread.getByLabel('Follow-up type'),instructions=thread.getByLabel('Follow-up instructions');
  await select.selectOption('photo_request');
  assert.match(await instructions.inputValue(),/close/);
  await ownerPage.locator('#chatInput').fill('Ask him to get a closer picture of the connection.');
  await ownerPage.locator('#chatInput').press('Enter');
  await thread.getByText(/Review this follow-up for Dave/).waitFor();
  assert.equal(await instructions.inputValue(),'Please get a closer picture of the connection.');
  assert.equal(await select.inputValue(),'photo_request');
  assert.equal(await ownerPage.locator('#chatInput').inputValue(),'');
  await instructions.fill('Show the connection up close');
  ownerPage.once('dialog',dialog=>dialog.dismiss());
  await button(thread,'Send follow-up').click();
  assert.equal(count('vp3_phone_information_v1'),3);
  ownerPage.once('dialog',dialog=>dialog.accept());
  await button(thread,'Send follow-up').click();
  await thread.getByText('Follow-up sent.').waitFor();
  const child=sql('echo $pdo->query("SELECT exchange_id FROM vp3_phone_information_v1 WHERE thread_step=1")->fetchColumn();');
  assert.match(child,/^[a-f0-9]{32}$/);
  await open();
  await photo.getByText('Receipt confirmed').waitFor();
  const follow=pick(child);
  await follow.getByText('Show the connection up close').waitFor();
  await follow.locator('summary').click();
  await follow.getByText(/You replied · Behind the refrigerator/).waitFor();
  await button(follow,'Accept request').click();
  const closeup=Buffer.from('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+ip1sAAAAASUVORK5CYII=','base64');
  await follow.getByLabel('Choose attachment').setInputFiles({name:'retake.png',mimeType:'image/png',buffer:closeup});
  await follow.getByText(/Draft saved/).waitFor();
  await follow.getByLabel('Caption (optional)').fill('Here is the connection');
  await follow.getByRole('checkbox').check();
  await button(follow,'Share selected file').click();
  await follow.getByText('Caption: Here is the connection').waitFor();
  // The open owner tab and the worker race on the same announcement flag.
  publish();
  assert.equal(publish(),0);
  assert.equal(sql("echo vp3_phone_sql_v1($pdo,\"SELECT COUNT(*) FROM vp3_phone_chat_turns_v1 WHERE map_link='information' AND query_hash=? AND conversation_id=8 AND map_device_id=?\",[$argv[4],$id])->fetchColumn();",child),'1','retake delivered exactly once to Main Feed');
  assert.equal(count('vp3_phone_reply_reviews_v1'),1,'a retake does not inherit analysis consent');
  await ownerPage.reload();
  await receipt.getByRole('link',{name:'Conversation',exact:true}).click();
  await ownerPage.setViewportSize({width:360,height:740});
  await button(thread,'Compare photos').click();
  await thread.locator('figure img').nth(1).waitFor();
  assert.deepEqual(await thread.locator('figcaption').allTextContents(),['Behind the refrigerator','Here is the connection']);
  assert.ok(await thread.evaluate(el=>el.scrollWidth<=el.clientWidth+1),'review fits a phone');
  ownerPage.once('dialog',dialog=>dialog.accept());
  await button(thread,'Mark resolved').click();
  await thread.getByText('Request resolved.').waitFor();
  assert.equal(await button(thread,'Send follow-up').count(),0);
  await open();
  await follow.getByText('Resolved',{exact:true}).waitFor();
  assert.equal(count('vp3_phone_information_files_v1'),2);
  console.log('PASS caption recovery, task and reminder drafts, receipt, edited retake, comparison, consent and resolution');
  const textReceipt=ownerPage.locator('#chatThread [data-chat-message-role="assistant"]').filter({hasText:msg});
  ownerPage.once('dialog',dialog=>dialog.accept());
  await textReceipt.getByRole('link',{name:'Request another'}).click();
  await textReceipt.getByRole('link',{name:'View new request'}).waitFor();
  assert.equal(count('vp3_phone_information_v1'),5);
  await ownerPage.reload();
  await textReceipt.getByRole('link',{name:'View new request'}).waitFor();
  assert.equal(await textReceipt.getByRole('link',{name:'Request another'}).count(),0);
  await open();
  await button(photo,'Download file').waitFor();
  assert.equal(count('vp3_phone_information_files_v1'),2);
  assert.deepEqual(errors,[]);
  console.log('PASS drafts, photo preview, document discard, reconnect, chunk resume, both lost acknowledgments, exact Main Feed actions',source.length,saved.byte_count,chunks.length);
} catch(error){
  console.error(logs.split('\n').filter(s=>/Fatal error|Uncaught|Warning/.test(s)).slice(-5));throw error;
} finally{
  if(mobile!==browser)await mobile?.close();await browser?.close();server?.kill();rmSync(temp,{recursive:true,force:true});
}
