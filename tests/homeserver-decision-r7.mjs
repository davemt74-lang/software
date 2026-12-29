import assert from 'node:assert/strict';
import {createRequire} from 'node:module';
import {readFileSync} from 'node:fs';
const {chromium}=createRequire(import.meta.url)(process.env.VP3_PLAYWRIGHT_MODULE||'playwright');
const js=readFileSync(new URL('../approvals-v028.js',import.meta.url),'utf8');
const browser=await chromium.launch({headless:true,executablePath:process.env.PLAYWRIGHT_CHROMIUM_EXECUTABLE_PATH||undefined});
try{
  for(const scenario of ['delayed','expired','offline','revoked']){
    const page=await browser.newPage({viewport:{width:375,height:780}});
    const calls=[],errors=[];
    page.on('pageerror',error=>errors.push(String(error)));
    page.on('dialog',dialog=>dialog.accept());
    await page.route('**/*',async route=>{
      const req=route.request(),url=new URL(req.url());
      if(url.origin!=='https://fixture.invalid')return route.abort();
      if(url.pathname==='/')return route.fulfill({contentType:'text/html',body:`
        <main id="approvalsApp" data-endpoint="/decisions" data-csrf="fixture">
        <span id="approvalsState"></span><h1 id="approvalsStatusTitle"></h1><p id="approvalsStatusDetail"></p>
        <button id="approvalsRefresh">Refresh</button><div id="approvalsList"></div></main>
        <script src="/approvals-v028.js"></script>`});
      if(url.pathname==='/approvals-v028.js')return route.fulfill({contentType:'application/javascript',body:js});
      if(url.pathname!=='/decisions')return route.abort();
      if(req.method()==='GET')return route.fulfill({json:{ok:true,state:{connected:true,paired:true},items:[
        {id:'fixture-request',status:'pending',action_key:'tasks.create'}]}});
      const body=Object.fromEntries(new URLSearchParams(req.postData()));
      calls.push(body);
      if(body.action==='approve')return route.abort();
      if(scenario==='revoked')return route.fulfill({status:419,json:{ok:false,error:'Session expired'}});
      return route.fulfill({json:{ok:true,state:scenario==='expired'?'unknown':calls.length===2?'waiting':'executed',contact:'stale'}});
    });
    await page.goto('https://fixture.invalid/');
    if(scenario==='offline')await page.evaluate(()=>Object.defineProperty(navigator,'onLine',{value:false,configurable:true}));
    await page.locator('[data-decision="approve"]').click();
    if(scenario==='offline'){
      await page.getByText(/device is offline/).waitFor();
      assert.equal(calls.length,1);
      await page.evaluate(()=>{delete navigator.onLine;dispatchEvent(new Event('online'))});
    }
    if(scenario==='revoked'){
      await page.getByText('Approval access expired').waitFor();
      assert.equal(await page.locator('[data-request-id]').count(),0);
    } else if(scenario==='expired'){
      await page.getByText(/Outcome unknown/).waitFor();
      await page.locator('#approvalsRefresh').click();
      await page.getByText(/Outcome unknown/).waitFor();
    }else{
      await page.getByText(/Contact is stale/).waitFor();
      await page.getByText(/confirmed execution/).waitFor();
    }
    assert.equal(await page.locator('[data-decision]').count(),0);
    assert.deepEqual(calls.map(c=>c.action),['expired','revoked'].includes(scenario)?['approve','receipt']:['approve','receipt','receipt']);
    assert.ok(calls.every(c=>c.request_id==='fixture-request'&&c.csrf_token==='fixture'));
    assert.deepEqual(await page.evaluate(()=>[localStorage.length,sessionStorage.length]),[0,0]);
    assert.deepEqual(errors,[]);
    console.log('PASS',scenario,'one decision and only receipt checks thereafter');
    await page.close();
  }
}finally{await browser.close()}
