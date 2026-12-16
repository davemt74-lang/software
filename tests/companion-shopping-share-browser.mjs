import assert from 'node:assert/strict';
import fs from 'node:fs';
import {execFileSync} from 'node:child_process';
import {chromium} from 'playwright';
import {copyCompanionApp,taskControlsServer} from './fixtures/task-controls-http-v1.mjs';

const server=await taskControlsServer({followthrough:true});
const browser=await chromium.launch({headless:true,args:['--no-sandbox'],executablePath:process.env.PLAYWRIGHT_CHROMIUM_EXECUTABLE_PATH||undefined});
let checks=0;
const check=(condition,message)=>{assert.ok(condition,message);checks++;console.log('PASS '+message);};
async function owner(data){
  const res=await fetch(server.base+'/api/agent-task-controls-v1.php',{method:'POST',headers:{'Content-Type':'application/json'},
    body:JSON.stringify({csrf_token:'fixture',owner_key:'1',agent_id:7,conversation_id:10,request_id:crypto.randomUUID(),...data})});
  const body=await res.json();assert.equal(res.status,200,JSON.stringify(body));return body;
}
const save=async(kind,title,list_id)=>(await owner({action:'save',kind,title,list_id})).record;
async function share(id,enabled){
  const view=await owner({action:'share_read',id});
  await owner({action:'share_save',id,revision:view.record.revision,shares:view.devices.map(d=>({
    device_id:d.id,fingerprint:d.fingerprint,expected_revision:d.revision,enabled,can_check:enabled,can_add:enabled}))});
}
async function phone(letter,width){
  const page=await browser.newPage({viewport:{width,height:844},hasTouch:true,serviceWorkers:'allow'});
  const device={id:letter.repeat(32),status:'approved',generation:1,name:letter,editor_access:{enabled:true,revision:1,destination:{revision:1}},role:'owner',allow_location:false,location_state:'off',
    owner_location:{trip:{current:{trip_ref:'e'.repeat(32),state:'on_my_way'}}}};
  const errors=[];page.on('pageerror',e=>errors.push(e.message));
  page.setDefaultTimeout(9000);
  await page.context().addCookies([{name:'vp3_phone_device_v1',value:letter.repeat(43),url:server.base+'/api/phone-location-v1.php',httpOnly:true,sameSite:'Strict'}]);
  await page.route('**/api/phone-location-v1.php*',route=>{
    const action=route.request().postDataJSON()?.action;
    if(action?.startsWith('task_list'))return route.continue();
    return route.fulfill({json:{ok:true,device,owner_name:'Owner',turns:[]}});
  });
  await page.goto(server.base+'/phone-location.php');
  return {page,device,errors};
}
async function options(row){
  await row.locator('.list-options-button').click();
  await row.getByRole('dialog').waitFor();
}
const click=(p,name)=>p.getByRole('button',{name,exact:true}).click();
const tab=(p,name)=>p.getByRole('tab',{name,exact:true}).click();
const item=(p,id)=>p.locator('[data-shared-task="'+id+'"]');
try{
  copyCompanionApp(server.tmp);
  const list=await save('list','Groceries');await save('list','Private list');
  const bread=await save('task','Bread',list.id),milk=await save('task','Milk',list.id);
  await share(list.id,true);
  const {page,errors}=await phone('a',390);
  await page.getByRole('tab',{name:'Chat',exact:true}).click();
  await page.locator('#phone-apps-toggle').waitFor();
  check(await page.locator('#phone-share-open').count()===1 && await page.locator('#phone-share-open').isHidden(),'Chat has no standalone share action');
  await click(page,'Phone apps');
  await click(page.locator('#phone-apps'),'Send this to my agent');
  check(await page.locator('#phone-apps').isHidden() && await page.locator('#phone-apps-toggle').getAttribute('aria-expanded')==='false','opening Share closes the + menu');
  const dialog=page.getByRole('dialog');
  await dialog.getByLabel('Shared text or recipe link').fill('Ingredients\n2 eggs\n1 tsp salt\n1 lemon\nDirections\nMix.');
  await click(dialog,'Choose a shopping list');
  await dialog.getByRole('option',{name:'Groceries'}).waitFor({state:'attached'});
  check(await dialog.getByRole('option').count()===1,'phone sees only its permitted destination');
  await click(dialog,'Preview ingredients');
  await dialog.getByRole('checkbox',{name:'Include 1 lemon'}).uncheck();
  const listView=()=>owner({action:'list_followthrough_read',id:list.id});
  await dialog.getByRole('textbox',{name:'Ingredient',exact:true}).first().fill('3 eggs');
  check((await listView()).items.length===2,'editing the recipe preview writes nothing');
  const write=page.waitForRequest(r=>r.method()==='POST'&&r.postData()?.includes('"action":"task_list_import"'));
  await click(dialog,'Add selected items');const body=(await write).postDataJSON();
  await dialog.getByText('Added 2 to Groceries. Already on list: 0.').waitFor();
  const post=async payload=>page.request.post(server.base+'/api/phone-location-v1.php',{headers:{'X-VP3-Phone':'1',Origin:server.base},data:payload});
  const retry=await post(body);check((await retry.json()).replayed,'retry after delivery uses original receipt');
  const sample='<script type="application/ld+json">'+JSON.stringify({'@graph':[{'@type':'Recipe',recipeIngredient:['2 eggs','1 cup flour']}]})+'</script>';
  const domain=fs.readFileSync(server.tmp+'/includes/phone-shared-recipe.php','utf8');
  // Substitute only the public web transport. Parsing, URL validation, grants and HTTP remain real.
  fs.writeFileSync(server.tmp+'/includes/phone-shared-recipe.php',domain.replace("cloud_mission_web_request_v1($url,[],static function(){},null,4)","['status'=>200,'content_type'=>'text/html','body'=>base64_decode('"+Buffer.from(sample).toString('base64')+"')]"));
  const preview=(url)=>post({action:'task_recipe_preview',device_id:body.device_id,generation:body.generation,share_ref:body.share_ref,url});
  const recipe=await preview('https://example.com/recipe');
  assert.deepEqual((await recipe.json()).ingredients,['2 eggs','1 cup flour']);
  check((await preview('https://localhost/recipe')).status()===422,'recipe URL imports use structured ingredients and reject private destinations');
  const records=(await listView()).items.map(i=>i.record.title);
  check(records.includes('3 eggs')&&records.includes('1 tsp salt')&&!records.includes('1 lemon')&&records.length===4,'only selected quantities saved once');
  check((await post({...body,share_ref:'0'.repeat(32)})).status()!==200,'ungranted destination cannot receive items');
  await click(dialog,'Close');
  // POST through the installed-app share target, as a browser would when sharing a photo.
  const manifest=JSON.parse(fs.readFileSync('phone-app.webmanifest'));
  const receiver=new URL(manifest.share_target.action,server.base+'/');
  const picture=Buffer.from('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+jk1EAAAAASUVORK5CYII=','base64');
  const shared=await page.request.post(receiver.href,{multipart:{title:'Recipe card',photo:{name:'recipe.png',mimeType:'image/png',buffer:picture}}});
  assert.equal(shared.status(),200);
  await page.route(receiver.href,route=>route.fulfill({response:shared}),{times:1});
  await page.goto(receiver.href);
  await dialog.getByRole('button',{name:'Review photo in Editor'}).waitFor();
  check(await dialog.getByLabel('Shared text or recipe link').inputValue()==='Recipe card','native multipart share preserves the title and photo');
  await click(dialog,'Review photo in Editor');
  await page.locator('#phone-media-image').waitFor();
  check(await page.getByRole('button',{name:'Submit to owner'}).isEnabled(),'photo opens in the authorized Editor and waits for submission');
  await page.goto(server.base+'/phone-location.php?receive=1');
  await dialog.getByRole('textbox',{name:'Shared text or recipe link'}).fill('Please check this recipe');
  await click(dialog,'Review message in Chat');
  check(await page.locator('#phone-chat-input').inputValue()==='Please check this recipe','shortcut opens a reviewable Chat draft');
  await tab(page,'Lists');await click(page,'Open Groceries');
  for(const entry of [milk,bread]){
    await options(item(page,entry.id));await click(item(page,entry.id),'I’ll get this');await options(item(page,entry.id));await item(page,entry.id).getByRole('button',{name:'Release claim'}).waitFor();await page.getByRole('button',{name:'Close dialog',exact:true}).click();
  }
  await page.evaluate(()=>navigator.serviceWorker.ready.then(()=>true));
  await page.getByRole('button',{name:'List settings',exact:true}).click();await click(page,'Keep for offline shopping');
  await page.waitForURL('**/phone-location.php?shopping=offline');
  await page.getByRole('heading',{name:'Groceries'}).waitFor();
  await page.context().setOffline(true);
  await page.reload({waitUntil:'domcontentloaded'});await page.getByRole('heading',{name:'Groceries'}).waitFor();
  for(const name of ['Milk','Bread'])await click(page.locator('article').filter({has:page.getByText(name,{exact:true})}),'Mark picked up');
  const waiting=page.getByText('Waiting to sync',{exact:true});
  try{
    await waiting.nth(1).waitFor();
    await page.getByRole('status').filter({hasText:'2 waiting to sync'}).waitFor();
  }catch(error){throw Error('Offline queue: '+await page.locator('#offline-shopping').innerText(),{cause:error});}
  check((await owner({action:'read',kind:'task',id:bread.id})).record.status!=='completed','offline pickups remain local until reconnect');
  await page.reload();
  await waiting.nth(1).waitFor();
  check(await waiting.count()===2,'two offline pickups survive closing the document and reopening');
  // Finish the same checkout from a second online session while the first holds unsynced pickups.
  const second=(await phone('a',1280)).page;
  await tab(second,'Lists');await click(second,'Open Groceries');await second.getByRole('button',{name:'List settings',exact:true}).click();await click(second,'Review before checkout');
  const finishRequest=second.waitForRequest(r=>r.postData()?.includes('"action":"task_list_finish"'));
  await click(second,'Finish my stop');const finishBody=(await finishRequest).postDataJSON();
  await second.getByText(/Recap sent to private Agent Chat/).waitFor();
  const replay=await second.request.post(server.base+'/api/phone-location-v1.php',{headers:{'X-VP3-Phone':'1',Origin:server.base},data:finishBody});
  assert.equal(replay.status(),200);
  const messages=()=>JSON.parse(execFileSync('php',['-r',
    'echo json_encode((new PDO("sqlite:".$argv[1]))->query("SELECT m.id,m.conversation_id,m.context_json FROM chat_messages m JOIN agent_shopping_recaps_v1 r ON r.message_id=m.id")->fetchAll(PDO::FETCH_ASSOC));',server.tmp+'/state.sqlite'],{encoding:'utf8'}));
  const [message]=messages();check(messages().length===1,'retried finish produces one private Chat message');
  const ownerPage=await browser.newPage({viewport:{width:390,height:844}});
  fs.writeFileSync(server.tmp+'/recap-review.html','<!doctype html><meta name="viewport" content="width=device-width"><article><div class="message-body"></div></article>');
  async function mountRecap(recapMessage){
    await ownerPage.goto(server.base+'/recap-review.html');
    await ownerPage.evaluate(()=>{window.VP3_ORB_CONFIG={csrf:'fixture',taskControlsEndpoint:'api/agent-task-controls-v1.php'};});
    for(const script of ['task-workspace-v1.js','task-chat-actions-v1.js'])await ownerPage.addScriptTag({path:script});
    await ownerPage.evaluate(m=>{
      window.VP3TaskChatActionsV1.bind(document.querySelector('article'),JSON.parse(m.context_json),{
        messageId:Number(m.id),scope:{owner:1,agent:7,cid:Number(m.conversation_id)},current:()=>true
      });
    },recapMessage);
    await ownerPage.addStyleTag({path:'task-workspace-v1.css'});
  }
  await mountRecap(message);
  await ownerPage.locator('summary').filter({hasText:'4 still needed'}).click();
  const recapRow=name=>ownerPage.locator('details p').filter({has:ownerPage.getByText(name,{exact:true})});
  await click(recapRow('3 eggs'),'Keep on list');await ownerPage.getByText(/Kept on list/).waitFor();
  await click(recapRow('1 tsp salt'),'Skip this time');await ownerPage.getByText(/Skipped this time/).waitFor();
  const stale=await owner({action:'shopping_recap_read',message_id:Number(message.id)});
  const staleMilk=stale.rows.find(r=>r.id===milk.id);
  const view=await listView(),entry=view.items.find(i=>i.record.id===milk.id),other=view.phones.find(d=>d.name==='Shopping');
  await owner({action:'list_assign',id:list.id,revision:view.record.revision,task_id:milk.id,task_revision:entry.record.revision,assignment_revision:entry.assignment_revision,assignee_ref:other.ref,share_revision:other.revision});
  const act=await second.request.post(server.base+'/api/agent-task-controls-v1.php',{data:{csrf_token:'fixture',owner_key:'1',agent_id:7,conversation_id:10,action:'shopping_recap_decide',message_id:Number(message.id),task_id:milk.id,task_revision:staleMilk.task_revision,assignment_revision:staleMilk.assignment_revision,choice:'skip'}});
  check(act.status()===409,'a stale owner action cannot skip a reassigned item');
  await ownerPage.evaluate(()=>window.dispatchEvent(new Event('focus')));
  await recapRow('Milk').getByText(/With Shopping/).waitFor();
  check(await recapRow('Milk').getByRole('button').count()===0,'other shopper is named and keeps control of the item');
  await page.context().setOffline(false);await click(page,'Refresh and sync');
  await page.getByText('Bread · Pickup confirmed.').waitFor();
  check((await owner({action:'read',kind:'task',id:bread.id})).record.status==='completed','unchanged offline pickup reaches the owner');
  check((await owner({action:'read',kind:'task',id:milk.id})).record.status!=='completed'&&await page.getByText(/Milk · Reassigned/).isVisible(),'competing reassignment wins and the phone explains it');
  await ownerPage.evaluate(()=>window.dispatchEvent(new Event('focus')));
  await ownerPage.locator('summary').filter({hasText:'1 picked up, 0 substitutions, 2 still needed'}).waitFor();
  check(messages().length===1&&await recapRow('Bread').isVisible(),'late pickup updates the same expanded private card');
  await ownerPage.setViewportSize({width:1280,height:820});
  check(await recapRow('3 eggs').isVisible()&&await recapRow('1 tsp salt').isVisible(),'desktop retains both owner decisions');
  await share(list.id,false);await click(page,'Refresh and sync');
  await page.getByText('No shopping list is saved on this phone.').waitFor();
  check((await post(body)).status()!==200,'revoked grant erases offline copy and rejects old imports');
  const weekly=await save('list','Weekly groceries');
  const dairy=await save('task','Milk',weekly.id);
  for(const title of ['Apples','Bread','Tea'])await save('task',title,weekly.id);
  await share(weekly.id,true);
  async function shopping(action,fields={}){
    const response=await post({action,device_id:body.device_id,generation:body.generation,...fields});
    const result=await response.json();assert.equal(response.status(),200,JSON.stringify(result));return result;
  }
  const share_ref=(await shopping('task_lists')).lists.find(l=>l.ref!==body.share_ref).ref;
  const weeklyView=async()=>(await shopping('task_list_read',{share_ref,view:'checkout'})).list;
  async function dairyReply(choice,extra={}){
    const v=await weeklyView(),i=v.items.find(row=>row.id===dairy.id);
    await shopping('task_list_reply',{share_ref,share_revision:v.share_revision,task_id:i.id,task_revision:i.revision,
      assignment_revision:i.followthrough.assignment_revision,request_id:crypto.randomUUID(),choice,...extra});
  }
  await dairyReply('claim');await dairyReply('replacement',{text:'Oat milk'});
  const proposal=(await owner({action:'replacement_pending'})).first.message_id;
  await owner({action:'replacement_decide',message_id:proposal,choice:'use'});await dairyReply('pickup_decision',{decision_message:proposal});
  const weeklyStop=await weeklyView();
  await shopping('task_list_finish',{share_ref,share_revision:weeklyStop.share_revision,after_stop:weeklyStop.after_stop});
  const weeklyMessage=messages().find(m=>m.id!==message.id);
  const history=await owner({action:'shopping_recap_read',message_id:weeklyMessage.id});
  for(const [width,choice] of [[390,'substitute'],[1280,'original']]){
    await ownerPage.setViewportSize({width,height:844});await mountRecap(weeklyMessage);
    await ownerPage.locator('summary').filter({hasText:'1 substitution'}).click();
    await click(ownerPage,'Shop again');
    const form=ownerPage.locator('.vp3-shop-again');
    await form.getByRole('checkbox',{name:'Milk',exact:true}).check();
    check(await form.getByRole('button',{name:'Create list'}).isDisabled(),'a previous substitute needs an explicit choice at '+width+'px');
    await form.getByLabel('Use for Milk').selectOption(choice);
    check(await ownerPage.evaluate(()=>document.documentElement.scrollWidth<=innerWidth),'the item review fits '+width+'px');
    for(const title of ['Apples','Bread'])await form.getByRole('checkbox',{name:title,exact:true}).check();
    await ownerPage.evaluate(()=>window.dispatchEvent(new Event('focus')));
    const newName='Trip '+width;
    await form.getByLabel('New list name').fill(newName);
    const createResponse=ownerPage.waitForResponse(r=>r.request().postData()?.includes('"action":"shopping_again_create"'));
    await form.getByRole('button',{name:'Create list'}).dblclick();
    const savedResponse=await createResponse,created=await savedResponse.json();
    await ownerPage.getByText('Created '+newName+' with 3 items.').waitFor();
    const repeated=await owner(savedResponse.request().postDataJSON());
    const newItems=(await owner({action:'list_followthrough_read',id:created.list_id})).items.map(row=>row.record);
    assert.deepEqual(newItems.map(r=>r.title).sort(),['Apples','Bread',choice==='original'?'Milk':'Oat milk'].sort());
    check(created.list_id===repeated.list_id&&newItems.every(r=>r.status==='open')&&await ownerPage.getByRole('button',{name:'Open list'}).isVisible(),'double tap and replay produce one list with the three chosen open tasks at '+width+'px');
    assert.deepEqual(await owner({action:'shopping_recap_read',message_id:weeklyMessage.id}),history);
  }
  check(true,'reopening the source recap preserves the original pickup and substitution');
  check(!errors.length,'mobile flow has no uncaught errors: '+errors.join(', '));
}finally{await browser.close();await server.stop();}
console.log(checks+' shopping and share checks passed.');
