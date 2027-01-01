import assert from 'node:assert/strict';
import {randomBytes, randomUUID} from 'node:crypto';
import {createRequire} from 'node:module';
import {copyCompanionApp,taskControlsServer} from './fixtures/task-controls-http-v1.mjs';

const {chromium}=createRequire(import.meta.url)(process.env.PLAYWRIGHT_MODULE||'playwright');
const fitness='https://fitness.vp3.me';
const server=await taskControlsServer({followthrough:true});
const browser=await chromium.launch({executablePath:process.env.PLAYWRIGHT_CHROMIUM_EXECUTABLE_PATH});
const ctx=await browser.newContext({viewport:{width:360,height:760},isMobile:true,hasTouch:true,serviceWorkers:'block'});
const errors=[],imports=[],results=[],verification=[],proof='1777777777.'+'2'.repeat(32)+'.'+'4'.repeat(64);
const device={id:'a'.repeat(32),status:'approved',generation:1,name:'Kitchen',role:'owner',
  allow_location:false,location_state:'off',editor_access:{enabled:true,revision:1,destination:{revision:1}}};
let eligible=true,drop=false;
async function owner(data){
  const response=await fetch(server.base+'/api/agent-task-controls-v1.php',{method:'POST',headers:{'Content-Type':'application/json'},
    body:JSON.stringify({csrf_token:'fixture',owner_key:'1',agent_id:7,conversation_id:10,request_id:randomUUID(),...data})});
  const body=await response.json();
  assert.equal(response.status,200,JSON.stringify(body));
  return body;
}
async function share(id,allowed){
  const view=await owner({action:'share_read',id});
  await owner({action:'share_save',id,revision:view.record.revision,shares:view.devices.map(d=>({
    device_id:d.id,fingerprint:d.fingerprint,expected_revision:d.revision,enabled:allowed,can_check:allowed,can_add:allowed}))});
}
try{
  copyCompanionApp(server.tmp);
  const list=(await owner({action:'save',kind:'list',title:'Groceries'})).record;
  async function items(){
    const titles=[];
    let cursor=0;
    do{
      const response=await owner({action:'list_followthrough_read',id:list.id,cursor});
      titles.push(...response.items.map(r=>r.record.title));
      cursor=response.next_cursor;
    }while(cursor);
    return titles.sort();
  }
  await share(list.id,true);
  ctx.on('page',p=>p.on('pageerror',e=>errors.push(e.message)));
  ctx.setDefaultTimeout(10000);
  await ctx.addCookies([{name:'vp3_phone_device_v1',value:'a'.repeat(43),url:server.base+'/api/phone-location-v1.php',httpOnly:true,sameSite:'Strict'}]);
  // Exercise the real phone entry point, list grants, revisions and transaction receipts.
  // Intercept the Fitness opener, phone status and meal proof. No external connections.
  await ctx.route('**/*',async route=>{
    const req=route.request(),url=new URL(req.url());
    if(url.origin===fitness)return route.fulfill({contentType:'text/html',body:'<!doctype html><title>Fitness fixture</title>'});
    if(url.origin!==server.base){errors.push('Unexpected external request '+url.origin);return route.abort();}
    if(url.pathname!=='/api/phone-location-v1.php'||req.method()!=='POST')return route.continue();
    const data=req.postDataJSON();
    if(data.action==='meal_status'||data.action==='meal_open'){
      verification.push(data);
      return route.fulfill({json:{ok:true,eligible,...(data.action==='meal_open'&&eligible?{proof}:{})}});
    }
    if(data.action==='task_list_import'){
      imports.push(data);
      const response=await route.fetch();
      results.push({status:response.status(),body:await response.json()});
      if(drop){drop=false;return route.abort('failed');}
      return route.fulfill({response});
    }
    if(data.action?.startsWith('task_list'))return route.continue();
    return route.fulfill({json:{ok:true,device,owner_name:'Owner',turns:[]}});
  });
  const source=await ctx.newPage();
  await source.goto(fitness+'/');
  await source.evaluate(()=>{
    window.addEventListener('message',e=>{
      if(e.source===window.target&&e.data?.type==='vp3-groceries-ready')window.ready={origin:e.origin,...e.data};
    });
  });
  async function open(nonce=randomBytes(16).toString('hex')){
    const popup=source.waitForEvent('popup');
    await source.evaluate(url=>{window.ready=null;window.target=window.open(url,'_blank');},
      server.base+'/phone-location.php?groceries='+nonce);
    const page=await popup;
    await page.waitForLoadState();
    return {page,nonce};
  }
  async function send(nonce,titles){
    await source.evaluate(({nonce,titles,origin})=>window.target.postMessage({type:'fitness-items',nonce,titles},origin),
      {nonce,titles,origin:server.base});
  }
  async function handshake(nonce){
    await source.waitForFunction(()=>window.ready!==null);
    assert.deepEqual(await source.evaluate(()=>window.ready),{type:'vp3-groceries-ready',origin:server.base,nonce,proof});
  }
  const invalid=await open('missing-nonce');
  await invalid.page.waitForFunction(()=>!document.querySelector('#phone-share-open').hidden);
  assert.equal(verification.filter(r=>r.action==='meal_open').length,0);
  await invalid.page.close();
  eligible=false;
  const denied=await open();
  await denied.page.locator('#share-status').filter({hasText:'No grocery items were transferred'}).waitFor();
  assert.equal(await source.evaluate(()=>window.ready),null);
  assert.equal(await denied.page.locator('#share-text').inputValue(),'');
  await denied.page.close();
  eligible=true;
  const {page,nonce}=await open();
  await handshake(nonce);
  await send('1'.repeat(32),['Wrong nonce']);
  await page.evaluate(({nonce,fitness})=>{
    const data={type:'fitness-items',nonce,titles:['Wrong source']};
    for(const [origin,source] of [[fitness+'.example.test',opener],[fitness,window]]){
      window.dispatchEvent(new MessageEvent('message',{origin,source,data}));
    }
  },{nonce,fitness});
  const titles=Array.from({length:40},(_,i)=>String(i+1).padStart(2,'0')+' g Ingredient '+i);
  await send(nonce,titles);
  const status=text=>page.locator('#share-status').filter({hasText:text}).waitFor();
  const click=id=>page.locator('#share-'+id).click();
  await status('Choose a list');
  assert.equal(await page.locator('#share-text').inputValue(),titles.join('\n'));
  assert.equal(await page.locator('#share-chat').isHidden(),true);
  assert.equal(await page.locator('#share-photo-label').isHidden(),true);
  await send(nonce,['Replayed']);
  await click('preview');await status('Review 40 items');
  assert.equal(await page.locator('#share-items label').count(),40);
  assert.deepEqual(await items(),[]);
  console.log('PASS Phone matches the Fitness opener and nonce, ignores shadow origins and previews without writing');

  eligible=false;
  await click('add');await status('access changed');
  assert.equal(imports.length,0);
  eligible=true;
  await click('preview');await status('Review 40 items');
  await share(list.id,false);
  await click('add');await status('access changed');
  assert.ok([403,404,409].includes(results.at(-1).status));
  assert.deepEqual(await items(),[]);
  await share(list.id,true);
  await click('lists');await status('Choose a list');
  await click('preview');await status('Review 40 items');
  const old=(await owner({action:'read',kind:'list',id:list.id})).record;
  await owner({action:'save',kind:'list',id:list.id,revision:old.revision,title:'Updated groceries'});
  await click('add');await status('access changed');
  assert.equal(results.at(-1).status,409);
  assert.deepEqual(await items(),[]);
  console.log('PASS Revoked Fitness permission, revoked list access and stale list revisions block all writes');

  await click('preview');await status('Review 40 items for Updated groceries');
  drop=true;
  await click('add');await status('Could not complete');
  assert.equal(results.at(-1).status,200);
  assert.deepEqual(await items(),titles.slice(0,30));
  assert.notEqual(imports.at(-1).list_revision,imports.at(-2).list_revision);
  await click('add');await status('10 remain');
  assert.deepEqual(imports.at(-1),imports.at(-2));
  assert.equal(results.at(-1).body.replayed,true);
  assert.equal(await page.locator('#share-text').inputValue(),titles.slice(30).join('\n'));
  await click('preview');await status('Review 10 items');
  await click('add');await status('40 items processed');
  assert.notEqual(imports.at(-1).request_id,imports.at(-2).request_id);
  assert.deepEqual(imports.at(-1).titles,titles.slice(30));
  assert.deepEqual(await items(),titles);
  assert.equal(await page.locator('#share-text').inputValue(),'');
  assert.equal(verification.filter(r=>r.action==='meal_status').length>=6,true);
  for(const req of verification)assert.equal(req.device_id,device.id);
  for(const batch of imports){
    assert.equal(batch.device_id,device.id);assert.equal(batch.generation,device.generation);
    assert.ok(batch.titles.length<=30);
  }
  console.log('PASS Lost acknowledgement retries once with the same request ID and imports 40 items in reviewed batches');
  await page.close();
  const changed=await open();
  await handshake(changed.nonce);
  await send(changed.nonce,['Only for the original device']);
  await changed.page.locator('#share-preview').click();
  await changed.page.locator('#share-add').waitFor();
  const writes=imports.length;
  device.generation++;
  await changed.page.evaluate(()=>window.dispatchEvent(new Event('online')));
  await changed.page.locator('#phone-share-dialog').waitFor({state:'hidden'});
  assert.equal(await changed.page.locator('#share-text').inputValue(),'');
  assert.equal(await changed.page.locator('#share-items label').count(),0);
  assert.equal(imports.length,writes);
  assert.deepEqual(errors,[]);
  console.log('PASS Ineligible phones receive no proof and a new pairing generation discards the previous preview');
}finally{
  await browser.close();
  await server.stop();
}
