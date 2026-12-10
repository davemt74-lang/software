import assert from 'node:assert/strict';
import {createHash,randomUUID} from 'node:crypto';
import {execFileSync,spawn} from 'node:child_process';
import {mkdtempSync,rmSync} from 'node:fs';
import {tmpdir} from 'node:os';
import path from 'node:path';
import {fileURLToPath} from 'node:url';
import {setTimeout as delay} from 'node:timers/promises';
import {chromium,webkit} from 'playwright';
import {localPort,preparePhoneSite} from './fixtures/phone-site-v1.mjs';

const repo=fileURLToPath(new URL('..',import.meta.url));
const temp=mkdtempSync(path.join(tmpdir(),'card-qr-'));
const site=path.join(temp,'site'),sessions=path.join(temp,'sessions');
const php=process.env.VP3_PHP_BINARY||'php';
let browser,server,logs='';
try {
  const [owner,other]=preparePhoneSite(repo,site,sessions,php);
  for(const fixture of ['phone-agent-paired-http-v1.php','companion-tools-schema.php','contact-followup-phone-site.php']){
    execFileSync(php,['-d','session.save_path='+sessions,path.join(repo,'tests/fixtures',fixture),site]);
  }
  const port=await localPort(),baseURL='http://127.0.0.1:'+port;
  server=spawn(php,['-d','session.save_path='+sessions,'-d','display_errors=0','-S','127.0.0.1:'+port,'-t',site]);
  server.stderr.on('data',b=>logs=(logs+b).slice(-12000));
  for(let i=0;i<60;i++){try{if((await fetch(baseURL+'/health.txt')).ok)break;}catch{}await delay(80);}
  const engine=process.env.QR_BROWSER||'chromium';
  browser=await ({chromium,webkit}[engine]).launch({headless:true,
    executablePath:engine==='chromium'?process.env.PLAYWRIGHT_CHROMIUM_EXECUTABLE_PATH:undefined});
  const context=await browser.newContext({baseURL,viewport:{width:390,height:844},isMobile:true,hasTouch:true});
  await context.addCookies([{name:'PHPSESSID',value:owner.session,url:baseURL}]);
  context.setDefaultTimeout(15000);
  let page=await context.newPage();
  const errors=[],requests=[];
  page.on('pageerror',e=>errors.push(e.message));
  page.on('request',r=>requests.push(r.url()));
  await page.goto('/companion-tools.php?mode=scan');
  const button=name=>page.getByRole('button',{name,exact:true});
  const value=field=>page.locator('#'+field).inputValue();
  async function photo(type){
    await page.locator('#upload').setInputFiles(path.join(repo,'tests/fixtures/card-qr',type+'.png'));
    await button('Use full photo').click();
    await button('Preview corrected card').click();
  }
  async function save(label){
    await button('Review contact').click();
    const [response]=await Promise.all([
      page.waitForResponse(r=>r.request().postData()?.includes('"action":"card_save"')),button(label).click()
    ]).catch(async error=>{throw Error('Saving '+label+' failed. Scanner displayed: '+await page.locator('#status').innerText(),{cause:error});});
    const payload=await response.json();
    assert.equal(payload.ok,true);
    await page.getByRole('link',{name:'Open contact'}).waitFor();
    return payload.contact_id;
  }
  // Use QR without an OCR request, even when the server's OCR provider is unavailable.
  await photo('website');
  await page.getByText(/no importable contact details/).waitFor();
  assert.equal(await value('name'),'');
  await button('Scan back').click();await photo('vcard');
  await button('Use QR details from back').click();
  assert.deepEqual(await Promise.all(['name','company','email','phone'].map(value)),
    ['Jordan Lee','North Print','jordan@north.example','+1-480-555-0142']);
  assert.ok(!requests.some(url=>url.startsWith('https://example.org/')));
  assert.ok(!requests.some(url=>url.includes('companion-tools-v1.php')));
  await page.locator('#name').fill('Jordan Lee Jr.');
  await button('Remove back').click();
  assert.equal(await value('email'),'');
  assert.equal(await value('name'),'Jordan Lee Jr.');
  await button('Scan back').click();await photo('vcard');
  await button('Use QR details from back').click();
  await button('Use email from back QR: jordan@home.example').click();
  await button('Use email from back QR: jordan@north.example').click();
  const front=await page.locator('#corrected').getAttribute('src');
  const back=await page.locator('#correctedBack').getAttribute('src');
  const who=await save('Save contact and card');
  const first=await (await context.request.post('/api/companion-tools-v1.php',{data:{
    action:'card_read',owner:1,csrf:owner.csrf,contact_id:who}})).json();
  assert.equal(first.image,front);assert.equal(first.back_image,back);
  console.log('PASS URL ignored, back-side vCard, preferred and alternate emails, manual edit, removal and saved image pair');

  const firstNote='Met at the Phoenix food expo. She supplies the pistachio paste we liked for the gelato shop.';
  const secondNote='Talked again about frozen desserts.';
  async function meeting(text){
    await button('Add meeting note').click();
    await page.getByLabel('Meeting note',{exact:true}).fill(text);
    const saved=page.waitForResponse(r=>r.request().postData()?.includes('"action":"meeting_note_save"'));
    await button('Save meeting note').click();
    const res=await saved, body=res.request().postDataJSON();
    const data=await res.json();assert.ok(data.ok,JSON.stringify(data));
    return {data,body};
  }
  const note=await meeting(firstNote);
  const noteApi=async(ctx,data)=>(await ctx.request.post('/api/companion-tools-v1.php',{data})).json();
  const replay=await noteApi(context,note.body);
  assert.equal(replay.note_id,note.data.note_id);
  assert.equal((await noteApi(context,{...note.body,note:'Different text'})).ok,false);
  await photo('mecard');
  await button('Use QR details from front').click();
  assert.equal(await value('phone'),'+1-602-555-0199');
  assert.equal(await value('name'),'Jordan Lee');
  // Supply deterministic printed text on CI; the local acceptance run uses Tesseract.
  if(!process.env.VP3_TEST_LOCAL_OCR){
    await page.route('**/api/companion-tools-v1.php',r=>r.request().postDataJSON().action==='card_extract'
      ?r.fulfill({json:{ok:true,fields:{name:'Jordan Lee',company:'North Print',email:'jordan@print.example',phone:'+1 602 555 0177'}}})
      :r.continue());
  }
  await button('Read contact details').click();
  const printed=page.getByRole('button',{name:/Use phone from front: .*602.*0177/});
  await printed.click();
  assert.match(await value('phone'),/0177/);
  assert.equal(await value('email'),'jordan@north.example');
  assert.equal(await save('Update this contact and save card'),who);
  await meeting(secondNote);
  const desktop=await browser.newContext({baseURL,viewport:{width:1365,height:900}});
  await desktop.addCookies([{name:'PHPSESSID',value:owner.session,url:baseURL}]);
  const chat=async(message,id)=> (await desktop.request.post('/api/chat.php',{
    headers:{'X-VP3-Working-Attention':owner.binding},
    data:{csrf_token:owner.csrf,conversation_id:9,agent_context:{user_agent_id:0},action:'send',input_mode:'text',message,idempotency_key:id}})).json();
  const matched=await chat('Who had the pistachio paste?',randomUUID());
  assert.equal(matched.ok,true,JSON.stringify(matched));
  assert.ok(matched.answer.includes(firstNote)&&matched.answer.includes('Jordan Lee'));
  assert.ok(!matched.answer.includes(secondNote));
  const deep=matched.actions.find(a=>a.url?.includes('meeting_note='));
  assert.equal(Number(new URL(deep.url,baseURL).searchParams.get('meeting_note')),note.data.note_id);
  const detail=await desktop.newPage();detail.setDefaultTimeout(45000);
  await detail.goto('/chat.php?conversation_id=8',{waitUntil:'domcontentloaded'});
  await detail.waitForFunction(()=>{
    const chat=window.STONEFELLOW_CHAT_CONTINUITY;
    return chat?.isReady() && !chat.isBusy() && chat.conversationId()===8;
  });
  const composer=detail.locator('#chatInput');
  await composer.fill('Who had the pistachio paste?');
  await detail.locator('#chatForm button[type=submit]').last().click();
  await detail.getByRole('link',{name:'Open meeting note · Jordan Lee'}).last().click({noWaitAfter:true});
  await detail.waitForURL(url=>url.pathname.endsWith('/contacts.php'),{waitUntil:'commit'});

  await detail.getByText('Matched meeting note',{exact:true}).waitFor();
  await detail.locator('#contact-meeting-notes').getByText(firstNote,{exact:true}).waitFor();
  await detail.locator('#contact-meeting-notes').getByText(secondNote,{exact:true}).waitFor();
  await detail.waitForFunction(expected=>document.getElementById('savedContactCardBack').getAttribute('src')===expected,back);
  assert.equal(await detail.locator('#savedContactCard').getAttribute('src'),front);
  const reloadChat = async () => (await desktop.request.post('/api/chat-v236.php',{headers:{'X-VP3-Working-Attention':owner.binding},
    data:{csrf_token:owner.csrf,conversation_id:9,action:'load',agent_context:{user_agent_id:0}}})).json();
  function updateFixture(sql){
    execFileSync(php,['-r',"$db=new PDO('sqlite:'.$argv[1]); $db->exec($argv[2]);",path.join(temp,'data.sqlite'),sql]);
  }
  const privateHistory=await reloadChat();assert.ok(privateHistory.ok);assert.ok(JSON.stringify(privateHistory).includes(firstNote));
  updateFixture('ALTER TABLE chat_conversations ADD COLUMN is_shared INTEGER DEFAULT 0; UPDATE chat_conversations SET is_shared=1 WHERE id=9');
  assert.ok(!JSON.stringify(await reloadChat()).includes(firstNote));
  updateFixture("UPDATE chat_conversations SET is_shared=0 WHERE id=9; UPDATE crm_contacts SET status='archived' WHERE id="+Number(who));
  assert.ok(!JSON.stringify(await reloadChat()).includes(firstNote));
  updateFixture("UPDATE crm_contacts SET status='active' WHERE id="+Number(who));
  console.log('PASS shared Chat and archived contact redact earlier private meeting notes on reload');
  const singleScanner=page;
  page=await context.newPage();
  page.on('pageerror',e=>errors.push(e.message));
  await page.goto('/companion-tools.php');
  await page.getByText('Scan cards at an event',{exact:true}).click();
  await page.getByLabel('Event name').fill('Phoenix Food Expo');
  await button('Start event').click();
  await page.getByRole('heading',{name:'Phoenix Food Expo'}).waitFor();
  const eventID=Number(await page.locator('main').getAttribute('data-event'));
  async function enterEventCard(name,email,note){
    await photo('website');
    await page.locator('#name').fill(name);await page.locator('#email').fill(email);
    await page.locator('#eventNote').fill(note);
  }
  const alice=await (async()=>{
    await enterEventCard('Alice Moreno','alice@expo.example','Brought the lemon sample.');
    return save('Save & scan next');
  })();
  await page.locator('#upload').setInputFiles(path.join(repo,'tests/fixtures/card-qr/website.png'));
  await button('Use full photo').click();
  await page.reload();await page.getByText('Resumed your unfinished card.').waitFor();
  await button('Preview corrected card').click();
  await page.locator('#name').fill('Ben Chan');await page.locator('#email').fill('ben@expo.example');
  await page.locator('#eventNote').fill('Discussed a fall delivery.');
  await page.reload();await page.getByText('Resumed your unfinished card.').waitFor();
  assert.equal(await value('name'),'Ben Chan');assert.equal(await value('eventNote'),'Discussed a fall delivery.');
  await save('Save & scan next');
  await enterEventCard('Casey Park','casey@expo.example','');await save('Save & scan next');
  await enterEventCard('Alice Moreno','alice@expo.example','Second visit, brought a price sheet.');
  await button('Review contact').click();
  const dropped=page.waitForEvent('requestfailed',r=>r.postData()?.includes('"action":"card_save"'));
  await page.route('**/api/companion-tools-v1.php',async r=>{
    if(r.request().postDataJSON().action==='card_save'){assert.equal((await r.fetch()).ok(),true);await r.abort();}else await r.fallback();
  });
  await button('Confirm contact & scan next').click();await dropped;
  await page.unroute('**/api/companion-tools-v1.php');
  await page.reload();await page.getByText('Your last card was saved. Scan the next card.').waitFor();
  await page.getByRole('link',{name:'View event meetings'}).click();
  assert.equal(await page.locator('article').count(),4);
  const repeats=page.locator('article').filter({has:page.getByRole('heading',{name:'Alice Moreno'})});
  assert.equal(await repeats.count(),2);
  const firstLink=await repeats.first().getByRole('link',{name:'Open card from this meeting'}).getAttribute('href'),secondLink=await repeats.last().getByRole('link',{name:'Open card from this meeting'}).getAttribute('href');
  const eventContact=await noteApi(context,{action:'event_history',owner:1,csrf:owner.csrf,contact_id:alice});
  assert.deepEqual(eventContact.meetings.map(row=>row.name),['Phoenix Food Expo','Phoenix Food Expo']);
  assert.ok(firstLink.includes('edit_cloud='+alice));assert.ok(secondLink.includes('edit_cloud='+alice));assert.notEqual(firstLink,secondLink);
  const followHref=await repeats.first().getByRole('link',{name:'Follow up'}).getAttribute('href');
  await page.goto('/'+followHref);
  await page.getByText('Second visit, brought a price sheet.',{exact:true}).waitFor();
  assert.equal(await page.getByText('Brought the lemon sample.',{exact:true}).count(),0);
  async function submitFollow(view,label,expected){
    await view.getByRole('button',{name:label,exact:true}).click();
    await expected.waitFor({timeout:8000}).catch(async e=>{throw Error(await view.locator('main').innerText(),{cause:e});});
  }
  await submitFollow(page,'Meeting follow-up',page.getByRole('button',{name:'Save and review'}));
  assert.equal(await page.getByLabel('To',{exact:true}).inputValue(),'alice@expo.example');
  await page.getByRole('button',{name:'Insert meeting note into email'}).click();
  assert.ok((await page.getByLabel('Message',{exact:true}).inputValue()).includes('Second visit'));
  await page.getByLabel('Subject',{exact:true}).fill('Expo price sheet');
  await submitFollow(page,'Save and review',page.getByRole('button',{name:'Send email'}));
  await detail.goto('/contacts.php?edit_cloud='+alice);
  await detail.getByRole('link',{name:'Follow up',exact:true}).click();
  await detail.getByText('Expo price sheet',{exact:true}).waitFor();
  await submitFollow(detail,'Add to high-priority list',detail.getByRole('button',{name:'Remove from high-priority list'}));
  await detail.goto('/contacts.php?edit_cloud='+alice);
  await detail.getByText('High-priority email sender',{exact:true}).waitFor();
  // Project the same verified ledger fields used by the native MySQL send test into the browser fixture.
  const draftId=await page.locator('input[name=draft_id]').first().inputValue();assert.match(draftId,/^[a-f0-9]{32}$/);
  const operation=createHash('sha256').update('vp3-chat-email-v1:'+draftId).digest('hex');
  updateFixture("INSERT INTO agent_connection_sends_v1(owner_user_id,connection_id,operation_key,provider_message_id,status,sent_at) VALUES(1,7,'"+operation+"','expo_sent','sent',1700000000);UPDATE agent_connection_email_drafts_v1 SET status='sent',sent_message_id='expo_sent' WHERE id='"+draftId+"'");
  await page.evaluate(()=>window.dispatchEvent(new Event('focus')));
  await page.getByRole('status').filter({hasText:'Nov 14, 2023 22:13:20 UTC'}).waitFor();
  assert.equal(await page.getByRole('button',{name:'Send email'}).count(),0);
  const savedLink=await singleScanner.getByRole('link',{name:'Follow up',exact:true}).getAttribute('href');
  const recent=await desktop.newPage();await recent.goto('/companion-tools.php?mode=scan');
  await recent.getByRole('link',{name:'Recent card scans'}).click();
  const recentLinks=await recent.getByRole('link',{name:'Follow up',exact:true}).evaluateAll(links=>links.map(a=>a.getAttribute('href')));
  assert.ok(recentLinks.includes(followHref)&&recentLinks.includes(savedLink));await recent.close();
  assert.match(savedLink,/contact-email-followup\.php\?contact=\d+&scan=\d+/);
  assert.equal(await page.evaluate(()=>document.documentElement.scrollWidth<=innerWidth),true);
  await page.goto('/companion-tools.php');await button('Finish event').click();
  console.log('PASS scan, event and contact follow-up entry points, encounter-specific email, cross-device draft and inbox priority');
  await page.getByText('Scan cards at an event',{exact:true}).waitFor();
  const roster=await chat('Who did I meet at the Phoenix Food Expo?',randomUUID());
  assert.ok(roster.ok,JSON.stringify(roster));assert.match(roster.answer,/Alice Moreno · 2 meetings/);
  assert.match(roster.answer,/Ben Chan/);assert.match(roster.answer,/Casey Park/);assert.match(roster.answer,/Second visit, brought a price sheet/);
  assert.equal(roster.actions.filter(a=>a.url.includes('event_scan=')).length,3);
  await detail.goto('/chat.php?conversation_id=8',{waitUntil:'domcontentloaded'});
  await detail.waitForFunction(()=>window.STONEFELLOW_CHAT_CONTINUITY?.isReady()&&!window.STONEFELLOW_CHAT_CONTINUITY.isBusy()&&window.STONEFELLOW_CHAT_CONTINUITY.conversationId()===8);
  await composer.fill('Who did I meet at the Phoenix Food Expo?');await detail.locator('#chatForm button[type=submit]').last().click();
  await detail.getByRole('link',{name:'View all event meetings and notes'}).last().click();
  await detail.getByText('Second visit, brought a price sheet.').waitFor();
  updateFixture("UPDATE crm_contacts SET status='archived' WHERE id="+Number(alice));
  assert.ok(!JSON.stringify(await reloadChat()).includes('Alice Moreno'));
  updateFixture('UPDATE chat_conversations SET is_shared=1 WHERE id=9');
  assert.ok(!JSON.stringify(await reloadChat()).includes('Casey Park'));
  updateFixture('UPDATE chat_conversations SET is_shared=0 WHERE id=9');
  await page.close();page=singleScanner;
  console.log('PASS interrupted crop and reviewed draft, three people, four encounters, acknowledged-save replay, finished event desktop recall and history redaction');
  await desktop.addCookies([{name:'PHPSESSID',value:other.session,url:baseURL}]);
  assert.equal((await desktop.request.get('/'+followHref)).status(),404);
  assert.equal((await desktop.request.get('/contact-card-event.php?event='+eventID)).status(),404);
  assert.equal((await noteApi(desktop,{action:'meeting_note_list',csrf:other.csrf,owner:2,contact_id:who})).ok,false);
  const otherChat=await (await desktop.request.post('/api/chat.php',{headers:{'X-VP3-Working-Attention':other.binding},data:{
    action:'send',message:'Search my meeting notes for pistachio paste',idempotency_key:randomUUID(),csrf_token:other.csrf,
    conversation_id:10,agent_context:{user_agent_id:0}}})).json();
  assert.equal(otherChat.ok,true,JSON.stringify(otherChat));assert.deepEqual(otherChat.actions,[]);
  assert.ok(!otherChat.answer.includes(firstNote));
  await desktop.close();
  console.log('PASS mobile meeting notes, safe retry, private desktop Chat recall, exact earlier scan, repeat meetings and account isolation');
  const latest=await (await context.request.post('/api/companion-tools-v1.php',{data:{
    action:'card_read',owner:1,csrf:owner.csrf,contact_id:who}})).json();
  assert.ok(latest.older);assert.equal(latest.back_image,null);
  assert.deepEqual(errors,[]);
  assert.equal(await page.evaluate(()=>document.documentElement.scrollWidth<=innerWidth),true);
  console.log('PASS front-side MECARD, printed versus QR review, existing contact match, scan history and mobile width');
  await page.getByRole('link',{name:'Show my contact QR'}).click();
  await button('Show my contact QR').click();
  assert.match(await page.locator('#qr-status').textContent(),/Choose at least one/);
  const check = field => page.getByRole('checkbox',{name:'Share '+field,exact:true});
  const input = label => page.getByRole('textbox',{name:label,exact:true});
  const sharedName = 'Renée Rivera';
  const sharedCompany = 'A;B, ' + 'Café '.repeat(18) + 'Studio';
  await check('name').check();await input('Name').fill(sharedName);
  await check('company').check();await input('Company').fill(sharedCompany);
  await check('email').check();await input('Email').fill('hidden@example.org');await check('email').uncheck();
  await check('phone').check();await input('Phone').fill('+1 602 555 0199');
  await button('Show my contact QR').click();
  const recipient = await browser.newContext();
  recipient.setDefaultTimeout(15000);
  const reader = await recipient.newPage();
  await reader.addScriptTag({path:path.join(repo,'assets/vendor/jsQR-1.4.0.js')});
  async function readScreenCode(){
    const screenshot=await page.locator('#contact-code').screenshot();
    return reader.evaluate(async data => {
      const img=new Image();img.src='data:image/png;base64,'+data;await img.decode();
      const canvas=document.createElement('canvas');canvas.width=img.width;canvas.height=img.height;
      const ctx=canvas.getContext('2d');ctx.drawImage(img,0,0);
      return jsQR(ctx.getImageData(0,0,img.width,img.height).data,img.width,img.height)?.data;
    },screenshot.toString('base64'));
  }
  const payload=await readScreenCode();
  assert.ok(payload.startsWith('BEGIN:VCARD\r\nVERSION:3.0\r\n'));
  assert.ok(payload.includes('FN:'+sharedName+'\r\n'));assert.ok(payload.includes('TEL:+1 602 555 0199'));
  assert.ok(payload.includes('\r\n '));assert.ok(payload.replace(/\r\n /g,'').includes('ORG:'+sharedCompany.replace(/[;,]/g,c=>'\\'+c)));
  assert.ok(!payload.includes('EMAIL')&&!payload.includes('hidden@example.org'));
  assert.ok(!payload.includes(firstNote)&&!payload.includes(secondNote));
  assert.deepEqual(await page.locator('#shared-details dd').allTextContents(),[sharedName,sharedCompany,'+1 602 555 0199']);
  await page.goto('/contacts.php',{waitUntil:'domcontentloaded'});await page.getByRole('link',{name:'Show my contact QR',exact:true}).click();
  assert.equal(await readScreenCode(),payload);
  await page.setViewportSize({width:320,height:640});assert.equal(await readScreenCode(),payload);
  assert.equal(await page.evaluate(()=>document.documentElement.scrollWidth<=innerWidth),true);
  await page.setViewportSize({width:1280,height:800});assert.equal(await readScreenCode(),payload);
  await context.addCookies([{name:'PHPSESSID',value:other.session,url:baseURL}]);await page.reload();
  assert.equal(await page.locator('#qr-editor').isVisible(),true);
  assert.equal(await input('Name').inputValue(),'');
  await context.addCookies([{name:'PHPSESSID',value:owner.session,url:baseURL}]);await page.reload();
  await button('Edit shared details').click();await check('name').uncheck();await check('company').uncheck();
  await button('Show my contact QR').click();
  const phoneOnly=await readScreenCode();assert.ok(!phoneOnly.includes(sharedName)&&!phoneOnly.includes('ORG:'));
  assert.ok(phoneOnly.includes('TEL:+1 602 555 0199'));
  await button('Forget this card').click();await page.reload();assert.equal(await check('phone').isChecked(),false);
  console.log('PASS saved-card and Contacts links, anonymous recipient, selected fields, UTF-8, narrow and desktop screens, account isolation and forgetting');
  const tracking=async(action,params)=> (await context.request.post('/api/phone-tracking-v1.php',{
    data:{action,csrf_token:owner.csrf,...params},headers:{'X-VP3-Working-Attention':owner.binding}})).json();
  const invite=await tracking('invite',{request_id:randomUUID()});
  const claim=await (await recipient.request.post(baseURL+'/api/phone-location-v1.php',{
    data:{action:'claim',invite:new URL(invite.phone_url,baseURL).hash.slice(8),name:'Contact QR phone'},
    headers:{'X-VP3-Phone':'1'}})).json();
  assert.equal(claim.ok,true);
  await reader.goto(baseURL+'/my-contact-qr.php?phone=1');
  await reader.getByText('Open your contact QR from an approved phone.').waitFor();
  assert.equal(await reader.locator('#qr-editor').isVisible(),false);
  const d=claim.device;
  const approved=await tracking('approve',{device_id:d.id,generation:d.generation,role:'owner',allow_location:false,request_id:randomUUID()});
  assert.equal(approved.ok,true);
  await reader.goto(baseURL+'/phone-location.php');
  await reader.locator('#phone-open-contact-qr:not([hidden])').waitFor({state:'attached'});
  await reader.locator('#phone-user-menu summary').click();
  await reader.getByRole('link',{name:'Show my contact QR'}).click();
  await reader.getByRole('checkbox',{name:'Share email'}).check();
  await reader.getByRole('textbox',{name:'Email',exact:true}).fill('phone@example.org');
  await reader.getByRole('button',{name:'Show my contact QR'}).click();
  await reader.reload();await reader.locator('#shared-details dd').waitFor();
  assert.deepEqual(await reader.locator('#shared-details dd').allTextContents(),['phone@example.org']);
  assert.deepEqual(errors,[]);
  console.log('PASS approved companion without member login can reopen its own QR from the phone menu');
} catch(e){console.error(logs.slice(-1600));throw e;}finally{await browser?.close();server?.kill();rmSync(temp,{recursive:true,force:true});}
