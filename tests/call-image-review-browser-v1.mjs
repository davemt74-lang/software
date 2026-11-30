import assert from 'node:assert/strict';
import fs from 'node:fs/promises';
import path from 'node:path';
import {createRequire} from 'node:module';
const playwright=createRequire(import.meta.url)(process.env.PLAYWRIGHT_MODULE||'playwright');
const engine=process.env.CALL_IMAGE_REVIEW_BROWSER||'chromium';assert.ok(['chromium','webkit'].includes(engine));
const browser=await playwright[engine].launch({headless:true,...(engine==='chromium'&&process.env.PLAYWRIGHT_CHROMIUM_EXECUTABLE_PATH?{executablePath:process.env.PLAYWRIGHT_CHROMIUM_EXECUTABLE_PATH}:{})});
const pixel=(await fs.readFile(new URL('../coding-canvas-runtime-v1.js',import.meta.url),'utf8')).match(/const samplePixel = '([^']+)'/)[1];
const root=process.cwd(),out=path.resolve('artifacts/call-image-review-v1',engine);await fs.mkdir(out,{recursive:true});
const script=await fs.readFile(path.join(root,'call-image-review-v1.js'),'utf8'),css=await fs.readFile(path.join(root,'call-image-review-v1.css'),'utf8');
let checks=0;const check=(yes,label)=>{assert.ok(yes,label);checks++;};
try{
 for(const width of [1280,390,320]){
  const context=await browser.newContext({viewport:{width,height:900}}),page=await context.newPage(),errors=[];page.on('pageerror',e=>errors.push(e.message));
  await context.route('https://call-images.test/**',route=>new URL(route.request().url()).searchParams.has('image_file')?route.fulfill({contentType:'image/png',body:Buffer.from(pixel.split(',')[1],'base64')}):route.fulfill({contentType:'text/html',body:'<!doctype html><meta name="viewport" content="width=device-width, initial-scale=1"><style>*{box-sizing:border-box}body{font:16px system-ui;margin:16px;background:#faf9f7;color:#232323}main{max-width:720px;margin:auto}button,a{padding:10px;font:inherit}button{cursor:pointer}img{max-width:100%}</style><main id="host"></main>'}));
  await page.goto('https://call-images.test/');await page.addStyleTag({content:css});await page.addScriptTag({content:script});
  await page.evaluate(()=>{
   window.controller=new AbortController();window.displayReceipts=[];window.requests=[];window.uploads=[];window.receipts=new Map();window.loseReply=true;window.hold=false;
   const image={available:true,mime_type:'image/png',url:'/api/phone-location-v1.php?workspace_image=1&image_file=1'};
   window.state={revision:5,selected_id:'second',versions:[{id:'first',label:'Version 1',asset:image},{id:'second',label:'Version 2',asset:{...image,url:image.url+'2'}}],active:true,reference_enabled:true,has_reference:false,remaining_requests:1,followups_available:true};
   window.mount=()=>VP3CallImageReviewV1.mount({displayed:async id=>{displayReceipts.push(id);},host:document.getElementById('host'),review:structuredClone(state),signal:controller.signal,
    request:async(action,fields={})=>{
     requests.push({action,fields:structuredClone(fields)});
     if(action==='call_review'||action==='call_followup')return {review:structuredClone(state)};
     if(hold)await new Promise(resolve=>{window.release=resolve;});
     if(!receipts.has(fields.request_id)){
      if(action==='call_select'){state.selected_id=fields.selected_id;state.has_reference=false;state.revision++;}
      else if(action==='call_revise')state.remaining_requests--;
      receipts.set(fields.request_id,structuredClone(state));
     }
     if(loseReply){loseReply=false;const error=new Error('Lost response');error.transportFailure=true;throw error;}
     return {review:structuredClone(state),...(action==='call_revise'?{queued:{id:'proposed'}}:{})};
    },upload:async file=>{uploads.push({type:file.type,size:file.size});state.has_reference=true;state.selected_id=null;state.revision++;}});
   window.view=mount();
  });
  check(await page.getByRole('img').count()===2,'Both delivered versions can be compared');
  await page.waitForFunction(()=>displayReceipts.length===2);
  check(await page.evaluate(()=>new Set(displayReceipts).size)===2,'Loaded image versions that enter the foreground viewport report their display');
  await page.getByRole('button',{name:'Request reminder',exact:true}).click();
  await page.getByText('The account owner can review and save this request in the original Chat.').waitFor();
  check(await page.evaluate(()=>requests.filter(x=>x.action==='call_followup').length)===1,'The caller requests owner review before a reminder is saved');
  await page.evaluate(()=>{loseReply=true;});
  await page.getByRole('button',{name:'Use version 1',exact:true}).click();
  await page.getByRole('button',{name:'Retry saved request'}).click();
  await page.getByText('Version 1 · Selected',{exact:true}).waitFor();
  check(await page.evaluate(()=>displayReceipts.length)===2,'Rerendered delivered versions do not repeat their display receipt');
  const retry=await page.evaluate(()=>requests.filter(x=>x.action==='call_select'));
  check(retry.length===2&&retry[0].fields.request_id===retry[1].fields.request_id,'A lost reply retries the exact saved request identity');
  assert.deepEqual(retry[0],retry[1]);checks++;
  check(await page.evaluate(()=>state.revision)===6,'Selection recovery cannot apply a second state mutation');
  const prompt=page.getByRole('textbox',{name:'Request an image change'});await prompt.fill('Make it look like a watercolor painting');
  await page.getByRole('button',{name:'Refresh image versions'}).click();
  check(await prompt.inputValue()==='Make it look like a watercolor painting','Refreshing version metadata preserves the typed change');
  await page.getByLabel('Choose a reference photo for this call').setInputFiles({name:'reference.png',mimeType:'image/png',buffer:Buffer.from('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+jL1sAAAAASUVORK5CYII=','base64')});
  await page.getByText('Your uploaded photo is selected as the base for the next revision.').waitFor();
  check(await page.evaluate(()=>uploads.length)===1,'One explicit file choice uploads one reference photo');
  check(await prompt.inputValue()==='Make it look like a watercolor painting','Uploading a reference preserves the typed change');
  const geometry=await page.evaluate(()=>({width:innerWidth,scroll:document.documentElement.scrollWidth,buttons:[...document.querySelectorAll('button')].map(e=>e.getBoundingClientRect().height)}));
  check(geometry.scroll<=geometry.width+1,'Version comparison fits the viewport without horizontal scrolling');
  check(geometry.buttons.every(height=>height>=44),'Phone actions retain usable touch targets');
  await page.screenshot({path:path.join(out,'review-'+width+'.png'),fullPage:true});
  await page.getByRole('button',{name:'Request change',exact:true}).click();
  await page.getByText('Your revision is queued. The Agent will confirm the result in the conversation.').waitFor();
  const revision=await page.evaluate(()=>requests.find(x=>x.action==='call_revise'));
  check(revision.fields.prompt==='Make it look like a watercolor painting'&&revision.fields.expected_revision===7,'Feedback binds the exact current reference revision and instruction');
  check(await page.getByRole('button',{name:'Request change',exact:true}).isDisabled(),'A spent call allowance disables another paid request');
  await page.evaluate(()=>{state.remaining_requests=1;state.reference_enabled=false;});await page.getByRole('button',{name:'Refresh image versions'}).click();
  check(await page.getByRole('button',{name:'Use my reference photo'}).count()===0,'Reference uploads disappear when their call permission is off');
  await page.evaluate(()=>{state.active=false;});await page.getByRole('button',{name:'Refresh image versions'}).click();
  check(await page.getByRole('button',{name:'Request change',exact:true}).isDisabled(),'A stopped call cannot accept a new paid revision');
  check(await page.getByRole('link',{name:'Save version 1',exact:true}).count()===1,'Saved delivered images remain available when the call ends');
  await page.evaluate(()=>{controller.abort();state.active=true;controller=new AbortController();view=mount();hold=true;});
  await page.getByRole('textbox',{name:'Request an image change'}).fill('Make it brighter');await page.getByRole('button',{name:'Request change',exact:true}).click();
  await page.waitForFunction(()=>typeof release==='function');await page.evaluate(()=>{controller.abort();release();});
  check(await page.locator('.vp3-call-image-review').count()===0,'Closing the private view fences a late successful response');
  assert.deepEqual(errors,[]);checks++;await context.close();
 }
 console.log(`CALL_IMAGE_REVIEW_BROWSER=${engine} PASS (${checks} checks; 3 reviewed layouts)`);
}finally{await browser.close();}
