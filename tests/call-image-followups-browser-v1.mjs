import assert from 'node:assert/strict';
import fs from 'node:fs/promises';
import path from 'node:path';
import {createRequire} from 'node:module';
const playwright=createRequire(import.meta.url)(process.env.PLAYWRIGHT_MODULE||'playwright');
const engine=process.env.CALL_IMAGE_REVIEW_BROWSER||'chromium';
assert.ok(['chromium','webkit'].includes(engine));
const browser=await playwright[engine].launch({headless:true,...(engine==='chromium'&&process.env.PLAYWRIGHT_CHROMIUM_EXECUTABLE_PATH?{executablePath:process.env.PLAYWRIGHT_CHROMIUM_EXECUTABLE_PATH}:{})});
const script=await fs.readFile('call-image-followups-v1.js','utf8'),css=await fs.readFile('call-image-followups-v1.css','utf8');
const out=path.resolve('artifacts/call-image-review-v1',engine);await fs.mkdir(out,{recursive:true});
let checks=0;const check=(yes,label)=>{assert.ok(yes,label);checks++;};
try{
 for(const width of [1280,390,320]){
  const context=await browser.newContext({viewport:{width,height:900}}),page=await context.newPage(),errors=[];page.on('pageerror',error=>errors.push(error.message));
  await context.route('https://call-images.test/**',route=>route.fulfill({contentType:'text/html',body:'<!doctype html><meta name="viewport" content="width=device-width, initial-scale=1"><style>*{box-sizing:border-box}body{font:16px system-ui;margin:16px;background:#faf9f7;color:#232323}main{max-width:720px;margin:auto}button,input,select{padding:10px;font:inherit}button{cursor:pointer}</style><main id="host"></main>'}));
  await page.goto('https://call-images.test/');await page.addStyleTag({content:css});await page.addScriptTag({content:script});
  await page.evaluate(()=>{
   window.requests=[];window.saves=0;window.losePrepare=true;window.loseSave=true;window.loseCancel=true;window.hold=false;window.alive=true;
   const image={id:'first',label:'Version 1',status:'completed',selected:true,delivery:'inbox',displayed_at:'2026-11-30T12:00:00Z',parent_id:null};
   window.summary={images:[image,{...image,id:'second',label:'Version 2',selected:false,parent_id:'first'}],followups:[]};
   window.mountFollowups=()=>VP3CallImageFollowupsV1.mount({host:document.getElementById('host'),generationId:'first',current:()=>alive,request:async(action,fields)=>{
    requests.push({action,fields:structuredClone(fields)});
    if(hold)await new Promise(resolve=>{window.release=resolve;});
    if(action==='call_followup_options')return {options:{knowledge_enabled:true,folders:[{id:101,title:'Call images'}],projects:[{id:'project',title:'Mountain project'}]}};
    if(action==='call_followup_prepare'&&!summary.followups.some(p=>p.kind===fields.kind&&p.state==='pending'))summary.followups.push({id:fields.kind+'-'+(summary.followups.length+1),generation_id:fields.generation_id,kind:fields.kind,request:'Save the chosen call image',state:'pending',source_hash:'exact-source'});
    if(action==='call_followup_prepare'&&losePrepare){losePrepare=false;const error=new Error('Preparation reply interrupted');error.transportFailure=true;throw error;}
    if(action==='call_followup_save'){
     const p=summary.followups.find(p=>p.id===fields.proposal_id);
     if(p.state==='pending'){p.state='completed';p.result={kind:p.kind,id:42,url:'/knowledge.php?edit=42'};saves++;}
     if(loseSave){loseSave=false;const error=new Error('The reply was interrupted');error.transportFailure=true;throw error;}
    }
    if(action==='call_followup_cancel'){summary.followups.find(p=>p.id===fields.proposal_id).state='cancelled';if(loseCancel){loseCancel=false;const error=new Error('Cancel reply interrupted');error.transportFailure=true;throw error;}}
    return {summary:structuredClone(summary)};
   }});mountFollowups();
  });
  await page.getByRole('button',{name:'Call image summary',exact:true}).click();
  check(await page.getByText('Version 1 · Chosen version',{exact:true}).count()===1,'The saved summary distinguishes the chosen version');
  check(await page.getByText(/Displayed on the approved phone/).count()===2,'The saved display timestamps remain visible');
  await page.getByRole('button',{name:'Save to Knowledge',exact:true}).first().click();
  await page.getByText('The reply was interrupted. Retry this same image action to check its result.',{exact:true}).waitFor();
  await page.getByRole('button',{name:'Save to Knowledge',exact:true}).first().click();
  const preparations=await page.evaluate(()=>requests.filter(r=>r.action==='call_followup_prepare'));assert.deepEqual(preparations[0],preparations[1]);checks++;
  await page.getByLabel('Knowledge folder').selectOption('101');await page.getByLabel('Project',{exact:true}).selectOption('project');
  await page.getByLabel('Knowledge title').fill('Mountain concept');
  await page.evaluate(()=>{document.getElementById('host').replaceChildren();mountFollowups();});
  check(await page.getByLabel('Knowledge title').inputValue()==='Mountain concept','An image status refresh preserves the open follow-up and reviewed fields');
  await page.getByRole('button',{name:'Refresh saved call summary',exact:true}).click();
  check(await page.getByLabel('Knowledge title').inputValue()==='Mountain concept','Refreshing the summary preserves the owner review draft');
  await page.getByRole('button',{name:'Save Knowledge note',exact:true}).click();
  await page.getByRole('button',{name:'Retry saved decision',exact:true}).waitFor();
  check(await page.getByLabel('Knowledge title').isDisabled()&&await page.getByLabel('Knowledge folder').isDisabled(),'An uncertain saved decision freezes its exact reviewed fields');
  await page.getByRole('button',{name:'Retry saved decision',exact:true}).click();await page.getByText('Saved to Knowledge #42',{exact:true}).waitFor();
  const decisions=await page.evaluate(()=>requests.filter(r=>r.action==='call_followup_save'));
  assert.deepEqual(decisions[0],decisions[1]);checks++;
  check(await page.evaluate(()=>saves)===1,'The retry restores the same saved result without creating a duplicate');
  await page.getByRole('button',{name:'Set review reminder',exact:true}).first().click();
  await page.getByLabel('Reminder title').fill('Review mountain design');await page.getByLabel('Reminder date and time').fill('2026-12-01T11:05');await page.getByLabel('Reminder timezone').selectOption('America/Phoenix');
  const geometry=await page.evaluate(()=>({width:innerWidth,scroll:document.documentElement.scrollWidth,heights:[...document.querySelectorAll('button,input,select')].map(e=>e.getBoundingClientRect().height)}));
  check(geometry.scroll<=geometry.width+1&&geometry.heights.every(h=>h>=44),'Desktop and narrow phone reviews retain touch targets without horizontal scroll');
  await page.screenshot({path:path.join(out,'followups-'+width+'.png'),fullPage:true});
  await page.getByRole('button',{name:'Save reminder',exact:true}).click();await page.getByText('Saved reminder #42',{exact:true}).waitFor();
  const reminder=await page.evaluate(()=>requests.filter(r=>r.action==='call_followup_save').at(-1));
  check(reminder.fields.schedule.start_local==='2026-12-01T11:05:00'&&reminder.fields.schedule.timezone==='America/Phoenix','The explicit reminder review sends the chosen local time and timezone');
  await page.getByRole('button',{name:'Save to Knowledge',exact:true}).first().click();
  await page.getByRole('button',{name:'Cancel follow-up',exact:true}).click();await page.getByRole('button',{name:'Retry saved decision',exact:true}).waitFor();
  await page.getByRole('button',{name:'Retry saved decision',exact:true}).click();await page.getByText('Cancelled',{exact:true}).waitFor();
  const cancellations=await page.evaluate(()=>requests.filter(r=>r.action==='call_followup_cancel'));assert.equal(cancellations.length,2);assert.deepEqual(cancellations[0],cancellations[1]);checks++;
  check(await page.evaluate(()=>saves)===2,'A cancelled-decision retry never switches to the save action');
  await page.evaluate(()=>{hold=true;});await page.getByRole('button',{name:'Refresh saved call summary',exact:true}).click();
  await page.waitForFunction(()=>typeof release==='function');await page.evaluate(()=>{alive=false;document.getElementById('host').replaceChildren();release();});
  check(await page.locator('.vp3-call-image-followups').count()===0,'Changing the owner Chat fences a late result');
  assert.deepEqual(errors,[]);checks++;await context.close();
 }
 console.log(`CALL_IMAGE_FOLLOWUPS_BROWSER=${engine} PASS (${checks} checks; 3 layouts)`);
}finally{await browser.close();}
