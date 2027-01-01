import assert from 'node:assert/strict';
import {createRequire} from 'node:module';
import {readFileSync} from 'node:fs';
const {chromium}=createRequire(import.meta.url)(process.env.VP3_PLAYWRIGHT_MODULE||'playwright');
const js=readFileSync(new URL('../approvals-v028.js',import.meta.url),'utf8');
const browser=await chromium.launch({headless:true,executablePath:process.env.PLAYWRIGHT_CHROMIUM_EXECUTABLE_PATH||undefined});
try{
  for(const scenario of ['delayed','expired','offline','revoked','conflict','deny','local','malformed','restored','switched']){
    const page=await browser.newPage({viewport:{width:375,height:780}});
    page.setDefaultTimeout(6000);
    const calls=[],errors=[],owners=[];
    const decision=scenario==='deny'?'deny':'approve';
    const request='fixture-request';
    page.on('pageerror',error=>errors.push(String(error)));
    page.on('dialog',dialog=>dialog.accept());
    await page.route('**/*',async route=>{
      const req=route.request(),url=new URL(req.url());
      if(url.origin!=='https://fixture.invalid')return route.abort();
      if(url.pathname==='/')return route.fulfill({contentType:'text/html',body:`
        <main id="approvalsApp" data-owner="7" data-endpoint="/decisions" data-csrf="fixture">
        <span id="approvalsState"></span><h1 id="approvalsStatusTitle"></h1><p id="approvalsStatusDetail"></p>
        <button id="approvalsRefresh">Refresh</button><div id="approvalsList"></div></main>
        <script src="/approvals-v028.js"></script>`});
      if(url.pathname==='/approvals-v028.js')return route.fulfill({contentType:'application/javascript',body:js});
      if(url.pathname!=='/decisions')return route.abort();
      owners.push(req.headers()['x-vp3-approval-owner']);
      if(req.method()==='GET'){
        if(scenario==='switched'&&owners.length>1)return route.fulfill({status:403,json:{ok:false}});
        return route.fulfill({json:{ok:true,state:{connected:true,paired:true},items:[
          {id:request,status:'pending',action_key:'tasks.create',decision_held:scenario==='restored'}]}});
      }
      const body=Object.fromEntries(new URLSearchParams(req.postData()));
      calls.push(body);
      if(body.action===decision){
        if(scenario==='local')return route.fulfill({json:{ok:false,local_owner_required:true}});
        if(scenario==='malformed')return route.fulfill({json:{ok:true,request:{id:'other-id',status:'executed'}}});
        if(scenario==='deny')return route.fulfill({json:{ok:true,request:{id:request,status:'denied'}}});
        return route.abort();
      }
      if(scenario==='revoked')return route.fulfill({status:419,json:{ok:false,error:'Session expired'}});
      const state=scenario==='conflict'?'conflict':scenario==='expired'?'unknown':
        scenario==='restored'?'denied':calls.length===2?'waiting':'executed';
      return route.fulfill({json:{ok:true,state,contact:'stale'}});
    });
    await page.goto('https://fixture.invalid/');
    if(scenario==='offline')await page.evaluate(()=>Object.defineProperty(navigator,'onLine',{value:false,configurable:true}));
    if(scenario==='switched'){
      await page.locator('[data-decision="approve"]').waitFor();
      await page.locator('#approvalsRefresh').click();
    }else if(scenario!=='restored'){
      await page.locator(`[data-decision="${decision}"]`).click();
    }
    if(scenario==='offline'){
      await page.getByText(/device is offline/).waitFor();
      assert.equal(calls.length,1);
      await page.evaluate(()=>{delete navigator.onLine;dispatchEvent(new Event('online'))});
    }
    let expected=[decision,'receipt','receipt'];
    if(scenario==='revoked'||scenario==='switched'){
      await page.getByText('Approval access expired').waitFor();
      assert.equal(await page.locator('[data-request-id]').count(),0);
      expected=scenario==='revoked'?[decision,'receipt']:[];
    }else if(scenario==='expired'){
      await page.getByText(/Outcome unknown/).waitFor();
      const checked=page.waitForResponse(r=>r.request().method()==='POST');
      await page.locator('#approvalsRefresh').click();
      await checked;
      await page.getByText(/Outcome unknown/).waitFor();
    }else if(scenario==='conflict'){
      await page.getByText(/different decision/).waitFor();
      expected=[decision,'receipt'];
    }else if(scenario==='local'){
      await page.getByText(/requires local owner approval/).waitFor();
      expected=[decision];
    }else if(scenario==='deny'||scenario==='restored'){
      await page.getByText(/confirmed denial/).waitFor();
      expected=scenario==='restored'?['receipt']:[decision];
    }else{
      await page.getByText(/Contact is stale/).waitFor();
      await page.getByText(/confirmed execution/).waitFor();
    }
    assert.equal(await page.locator('[data-decision]').count(),0);
    assert.deepEqual(calls.map(c=>c.action),expected);
    assert.ok(calls.every(c=>c.request_id===request&&c.csrf_token==='fixture'));
    assert.ok(calls.every(c=>c.action!=='receipt'||scenario==='restored'||c.decision===decision));
    assert.ok(owners.length&&owners.every(o=>o==='7'));
    assert.deepEqual(await page.evaluate(()=>[localStorage.length,sessionStorage.length]),[0,0]);
    assert.deepEqual(errors,[]);
    console.log('PASS',scenario,'no duplicate decisions');
    await page.close();
  }
}finally{await browser.close()}
