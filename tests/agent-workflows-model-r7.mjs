import assert from 'node:assert/strict';
import {readFileSync} from 'node:fs';
import {chromium} from 'playwright';

const url='http://127.0.0.1:33101';
const read=file=>readFileSync(new URL('../'+file,import.meta.url),'utf8');
const source=read('agent-workflows.php');
const field=source.match(/<div class="workflow-local-model"[\s\S]*?<\/div>/)[0]
  .replace(/data-local-model-url="[^"]*"/,'data-local-model-url="/api/homeserver-model-inventory-v1.php"');
const form='<form><input type="hidden" name="csrf_token" value="sample">'+field+'</form>';
const inventory={version:'vp3.local-model-inventory.v1',provider:'ollama',state:'reported',enabled:true,
  models:['second:b','stock:a','hosted:cloud','wrong/../model','stock:a'].map(model=>({model}))};
inventory.chat_models=[...inventory.models,{model:'other'}].map(m=>({...m,proof:'ignored-sample'}));
const browser=await chromium.launch({headless:true,executablePath:process.env.PLAYWRIGHT_CHROMIUM_EXECUTABLE_PATH||undefined});
try{
  const page=await browser.newPage({viewport:{width:375,height:810}});
  const calls=[],errors=[];
  let failure=false;
  page.on('pageerror',e=>errors.push(e.message));
  await page.route('**/*',async route=>{
    const req=route.request();
    if(req.url()===url+'/')return route.fulfill({contentType:'text/html',body:
      '<style>'+read('agent-workflows-v1400.css')+'</style>'+form+form+'<script>'+read('agent-workflows-model-r7.js')+'</script>'});
    calls.push([req.method(),req.url(),req.postData()]);
    return route.fulfill(failure?{status:403}:{json:{ok:true,inventory}});
  });
  await page.goto(url);
  const fields=page.locator('select'), first=fields.first(),second=fields.last();
  const button=page.locator('[data-refresh-local]').first();
  const options=()=>first.locator('option').evaluateAll(items=>items.map(i=>i.value));
  const check=async()=>{
    const done=page.waitForResponse(url+'/api/homeserver-model-inventory-v1.php');
    await button.click();
    await done;
    await page.waitForSelector('[data-refresh-local]:enabled');
  };
  assert.deepEqual(calls,[]);
  assert.deepEqual(await options(),['']);
  await check();
  assert.deepEqual(await options(),['','second:b','stock:a']);
  await first.selectOption('second:b');
  assert.equal(await second.inputValue(),'');
  inventory.models=[{model:'stock:a'}];
  await check();
  assert.match(await first.locator('option:checked').textContent(),/unavailable/);
  assert.equal(await first.inputValue(),'second:b');
  failure=true;
  await check();
  assert.equal(await first.inputValue(),'second:b');
  assert.deepEqual(calls,Array(3).fill(['POST',url+'/api/homeserver-model-inventory-v1.php','csrf_token=sample']));
  await page.evaluate(()=>window.dispatchEvent(new PageTransitionEvent('pagehide',{persisted:true})));
  assert.deepEqual(await options(),['','second:b']);
  assert.equal(await first.evaluate(e=>new FormData(e.form).get('local_model_r7')),'second:b');
  assert.equal(await second.inputValue(),'');
  assert.equal(await page.evaluate(()=>localStorage.length+sessionStorage.length),0);
  assert.equal((await page.content()).includes('ignored-sample'),false);
  assert.deepEqual(errors,[]);
  console.log('PASS owner inventory request, local filtering, independent picks, offline and restored form');
}finally{await browser.close();}
