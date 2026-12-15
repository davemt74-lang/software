// Exercise the production view with snapshots from the real PHP project fixture.
// The full checked-in phone browser suite separately covers the Main Feed route.
import assert from 'node:assert/strict';
import {execFileSync} from 'node:child_process';
import {createRequire} from 'node:module';
const {chromium,webkit}=createRequire(import.meta.url)(process.env.VP3_PLAYWRIGHT_MODULE||'playwright');
const output=execFileSync(process.env.VP3_PHP_BINARY||'php',['tests/phone-work-v1.php','--learning','--samples'],{encoding:'utf8'});
const samples=JSON.parse(output.split('\n').find(line=>line.startsWith('SAMPLES=')).slice(8));
const revised=JSON.parse(output.split('\n').find(line=>line.startsWith('PROJECT_IMPROVE_SAMPLES=')).split('=',2)[1]);
const browser=process.env.VP3_REPLY_WEBKIT?await webkit.launch():await chromium.launch({
  headless:true,args:['--no-sandbox'],executablePath:process.env.PLAYWRIGHT_CHROMIUM_EXECUTABLE_PATH||undefined
});
try{
  for(const width of [320,390,1100]){
    const page=await browser.newPage({viewport:{width,height:810}});
    const errors=[];page.on('pageerror',e=>errors.push(e.message));
    page.setDefaultTimeout(5000);
    await page.route('https://vp3.test/**',route=>route.fulfill({contentType:'text/html',
      body:'<!doctype html><meta name="viewport" content="width=device-width"><style>body{font:16px system-ui}</style><dialog class="phone-task-board"><header><h2>Phone tasks</h2></header><section></section></dialog>'}));
    await page.goto('https://vp3.test/');
    await page.addStyleTag({path:'chat-tools.css'});
    await page.addScriptTag({path:'chat-phone-projects-v1.js'});
    await page.evaluate(samples=>{
      window.calls=[];window.sent=[];window.prompts=[];window.mode='snapshot';
      const dialog=document.querySelector('dialog'),box=dialog.querySelector('section');
      dialog.showModal();
      const request=async(decision,fields)=>{
        calls.push([decision,fields]);
        if(decision==='approve')window.mode='accepted';
        if(decision==='transfer')return {prompt:samples.prompt};
        if(decision==='undo')window.mode='restored';
        return samples[mode];
      };
      window.openEditor=draft=>{
        box.replaceChildren();
        const people=['Dave','Mike'].map((name,i)=>({name,load:{open:0},binding:{device_id:String(i+1).repeat(32)}}));
        VP3PhoneProjectsV1.compose(box,people,draft,(op,data)=>sent.push([op,data]),request);
      };
      window.panel=()=>{box.replaceChildren();VP3PhoneProjectsV1.learn(box,request,openEditor,p=>{prompts.push(p);return true;});};
      window.newPlan=()=>openEditor({steps:samples.snapshot.groups[0].steps});
      panel();
    },samples);
    const text=what=>page.getByText(what,{exact:true}).first();
    const click=async what=>page.getByRole('button',{name:what,exact:true}).click();
    const fits=async()=>assert.ok(await page.locator('dialog').evaluate(d=>d.scrollWidth<=d.clientWidth+1));
    await page.getByText(/Private replay/).first().click();
    assert.equal(await page.getByText(/Time savings are unknown/).count(),3);
    await page.getByText(/The checklist covers 6 details requested in corrections. Time savings are unknown/).waitFor();
    await fits();
    assert.equal(await page.evaluate(()=>sent.length),0);
    if(process.env.VP3_PROJECT_SCREENSHOTS)await page.screenshot({path:process.env.VP3_PROJECT_SCREENSHOTS+'/learning-'+width+'.png'});
    await click('Approve strategy');
    assert.equal(await page.evaluate(()=>calls.at(-1)[1].token),samples.snapshot.token);
    await text('Adapt for another specialist').click();
    await click('Tasks & Lists');
    assert.deepEqual(await page.evaluate(()=>prompts),[samples.prompt]);
    await fits();
    await click('Use approved plan');
    const names=page.getByLabel('Assigned phone'),notes=page.getByLabel('Instructions to send');
    assert.deepEqual(await names.evaluateAll(es=>es.map(e=>e.value)),['','']);
    assert.match(await notes.first().inputValue(),/model number and available times/);
    assert.equal(await notes.last().inputValue(),'');
    await page.getByLabel('Project title').fill('Fresh project');
    await names.first().selectOption('1'.repeat(32));await names.last().selectOption('2'.repeat(32));
    await notes.last().fill('Please confirm your availability.');
    await click('Review project');await fits();
    assert.equal(await page.evaluate(()=>sent.length),0);
    await click('Start project');
    const submission=await page.evaluate(()=>sent[0]);
    assert.equal(submission[0],'project_start');
    assert.deepEqual(submission[1].lesson,samples.accepted.groups[0].active.receipt);
    await page.evaluate(()=>newPlan());
    await notes.first().fill('Inspect the fan.');
    await click('Check approved strategies');await click('Apply to this draft');
    assert.match(await notes.first().inputValue(),/^Inspect the fan\. Please include/);
    await click('Stop tracking this draft');
    await page.evaluate(()=>{window.mode='lost';panel();});
    await text('Suspended').waitFor();
    assert.equal(await page.getByText('Use approved plan').count(),0);
    await fits();
    await page.evaluate(()=>{window.mode='restored';panel();});
    await page.getByText(/two consecutive setbacks/).waitFor();
    await page.evaluate(draft=>openEditor(draft),revised.draft);
    assert.deepEqual(await names.evaluateAll(es=>es.map(e=>e.value)),['','']);
    assert.equal(await notes.first().inputValue(),revised.draft.active.instruction);
    await page.getByLabel('Project title').fill('Revised trial');
    await names.first().selectOption('1'.repeat(32));await names.last().selectOption('2'.repeat(32));
    await notes.last().fill('Confirm availability.');
    await click('Review project');await fits();
    assert.equal(await page.evaluate(()=>sent.length),1);
    await click('Start project');
    assert.deepEqual(await page.evaluate(()=>sent[1][1].lesson),revised.draft.active.receipt);
    assert.deepEqual(errors,[]);await page.close();
    console.log('PASS '+width+'px · replay, approval, specialist draft, fresh phone choices, explicit start, match, suspension and rollback');
  }
}finally{await browser.close();}
