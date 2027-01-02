import {openPhoneApp} from './fixtures/phone-navigation-v1.mjs';
import vm from 'node:vm';
import assert from 'node:assert/strict';
import fs from 'node:fs';
import {chromium} from 'playwright';
import {copyCompanionApp,taskControlsServer} from './fixtures/task-controls-http-v1.mjs';

// A focus event during a poll must not resurrect a revoked shortcut.
{
  const events={},pending=[],buttons=[];
  const window={addEventListener:(k,fn)=>events[k]=fn};
  const host={replaceChildren(){buttons.length=0;},append:b=>buttons.push(b.textContent),get childElementCount(){return buttons.length;}};
  const document={hidden:false,getElementById:id=>id==='phone-home'?{hidden:false}:host,createElement:()=>({addEventListener(){}}),addEventListener(){}};
  let now=30000;
  vm.runInNewContext(fs.readFileSync('phone-companion-shortcuts-v1.js','utf8'),{window,document,Date:{now:()=>now},setInterval:fn=>events.poll=fn});
  const bar=window.VP3CompanionShortcuts({request:()=>new Promise(resolve=>pending.push(resolve)),lists:{lastList:()=>42}});
  const settle=async data=>{pending.shift()(data);await new Promise(resolve=>setImmediate(resolve));};
  const saved={list:{name:'Market',ref:42}};
  bar.bind({status:'approved',generation:1,id:'a'},true);
  await settle(saved);assert.deepEqual(buttons,['Open Market']);
  now+=15000;events.poll();events.focus();events.focus();
  assert.equal(pending.length,1);await settle(saved);
  assert.deepEqual(buttons,[]);assert.equal(pending.length,1);
  await settle({list:null});assert.ok(host.hidden);assert.equal(pending.length,0);
  events.focus();events.focus();bar.bind(null,false);await settle(saved);
  assert.ok(host.hidden);assert.equal(pending.length,0);
  console.log('PASS overlapping focus rechecks access once, discards revoked bookmarks and respects unpairing');
}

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
  const page=await browser.newPage({viewport:{width,height:844},hasTouch:true,serviceWorkers:'block'});
  const device={id:letter.repeat(32),status:'approved',generation:1,name:letter,role:'owner',allow_location:false,location_state:'off',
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
const item=(p,id)=>p.locator('[data-shared-task="'+id+'"]');
try{
  copyCompanionApp(server.tmp);
  const list=await save('list','Grocery list');
  for(let n=1;n<=50;n++)await save('task','Shelf item '+n,list.id);
  const milk=await save('task','Milk',list.id),bread=await save('task','Bread',list.id);
  await share(list.id,true);
  const a=await phone('a',390),b=await phone('b',1280);
  const home=a.page.locator('#phone-companion-shortcuts');
  await click(home,'View current trip');
  check(await a.page.locator('#phone-location-page').isVisible(),'active trip shortcut opens the Location tab');
  for(const p of [a.page,b.page]){
    await openPhoneApp(p,'lists');await click(p,'Open Grocery list');
    const footer=p.locator('.list-footer');
    await footer.waitFor();
    const fixed=await footer.boundingBox();
    check(fixed.y+fixed.height<=p.viewportSize().height+1 && fixed.y>p.viewportSize().height-140,
      'List settings and Add item stay in view above a long list at '+p.viewportSize().width+'px');
    await click(p,'Load more list items');
  }
  await options(item(b.page,bread.id));await click(item(b.page,bread.id),'I’ll get this');
  await options(item(a.page,milk.id));await click(item(a.page,milk.id),'I’ll get this');
  const m=item(a.page,milk.id);
  await options(m);await m.getByText('Can’t find it',{exact:true}).click();await m.getByLabel('Suggest a replacement').fill('Oat milk');await click(m,'Ask owner');
  await m.getByText('Waiting for owner · Oat milk').waitFor();
  await a.page.getByRole('button',{name:'List settings',exact:true}).click();await click(a.page,'Review before checkout');
  await a.page.getByText('Unclaimed (50)',{exact:true}).waitFor();
  await a.page.getByText('With another shopper (1)',{exact:true}).click();
  check(await a.page.getByText('Claimed by Shopping',{exact:true}).isVisible(),'full-list counts include page two and name the other claimant');
  await a.page.getByText('Waiting for an answer (1)',{exact:true}).click();
  await a.page.getByText('Asked about Oat milk',{exact:true}).waitFor();
  const pending=(await owner({action:'replacement_pending'})).first;
  await owner({action:'replacement_decide',choice:'use',message_id:pending.message_id,conversation_id:pending.conversation_id});
  await a.page.getByText('Ready for pickup (1)',{exact:true}).waitFor({timeout:22000});
  check((await owner({action:'read',kind:'task',id:milk.id})).record.status!=='completed','owner approval refreshes an open review and leaves pickup outstanding');
  await a.page.reload();
  await home.getByText('Oat milk approved for Milk',{exact:true}).waitFor();
  check(await home.getByRole('button',{name:'Open Grocery list'}).isVisible(),'reopen restores named list and the phone’s own decision');
  await openPhoneApp(b.page,'home');
  await b.page.locator('#phone-companion-shortcuts').getByRole('button',{name:'Open Grocery list'}).waitFor();
  check(await b.page.locator('#phone-companion-shortcuts').getByRole('button',{name:'View item'}).count()===0,'the other phone does not get the decision shortcut');
  await click(home,'View item');
  await m.waitFor();check(await m.evaluate(n=>document.activeElement===n),'decision opens and focuses its exact second-page item');
  await options(m);await m.getByRole('button',{name:'Mark picked up'}).waitFor();await a.page.getByRole('button',{name:'Close dialog',exact:true}).click();
  await a.page.getByRole('button',{name:'List settings',exact:true}).click();await click(a.page,'Review before checkout');await a.page.getByText('Ready for pickup (1)',{exact:true}).click();
  await click(a.page,'Mark picked up');await a.page.getByText('Picked up (1)',{exact:true}).click();
  await a.page.getByText('Oat milk',{exact:true}).waitFor();
  await click(a.page,'Finish my stop');await a.page.getByRole('status').filter({hasText:'Stop finished on this phone'}).waitFor();
  await a.page.reload();await click(home,'View current trip');await openPhoneApp(a.page,'home');
  check(await home.getByRole('button',{name:'Open Grocery list'}).count()===0,'finishing clears that phone’s list bookmark across reopen');
  await click(b.page.locator('#phone-companion-shortcuts'),'Open Grocery list');
  await b.page.getByRole('button',{name:'List settings',exact:true}).click();await click(b.page,'Review before checkout');await b.page.getByText('Picked up (1)',{exact:true}).click();
  await b.page.getByText('Oat milk',{exact:true}).waitFor();
  await b.page.getByText('On this phone (1)',{exact:true}).click();await click(b.page,'Mark picked up');
  await b.page.getByText('Picked up (2)',{exact:true}).waitFor();
  check((await owner({action:'read',kind:'task',id:bread.id})).record.status==='completed','second phone keeps its claim and completes its pickup independently');
  await openPhoneApp(b.page,'home');await share(list.id,false);
  await b.page.evaluate(()=>window.dispatchEvent(new Event('focus')));
  await b.page.locator('#phone-companion-shortcuts').getByRole('button',{name:'Open Grocery list'}).waitFor({state:'hidden'});
  b.device.owner_location.trip.current.state='ended';await b.page.reload();await b.page.locator('#phone-home-grid').waitFor();
  check(await b.page.locator('#phone-companion-shortcuts').isHidden(),'revoked list and ended trip leave no shortcuts');
  for(const p of [a,b]){
    check(await p.page.evaluate(()=>document.documentElement.scrollWidth<=innerWidth),'landing fits '+p.page.viewportSize().width+'px');
    check(p.errors.length===0,'no companion runtime errors: '+p.errors.join(', '));
  }
  console.log('COMPANION_CHECKOUT_BROWSER=PASS ('+checks+' cases)');
}finally{await browser.close();await server.stop();}
