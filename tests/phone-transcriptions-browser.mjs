import {openPhoneApp} from './fixtures/phone-navigation-v1.mjs';
import assert from 'node:assert/strict';
import {execFileSync} from 'node:child_process';
import {readFileSync} from 'node:fs';
import {createRequire} from 'node:module';
import {fileURLToPath} from 'node:url';
const {chromium}=createRequire(import.meta.url)(process.env.VP3_PLAYWRIGHT_MODULE||'playwright');
const root=new URL('../',import.meta.url);
const html=name=>execFileSync(process.env.PHP_BINARY||'php',[fileURLToPath(new URL(name,root))],{encoding:'utf8'});
const shell=html('phone-location.php'),recorder=html('phone-transcribe.php');
const browser=await chromium.launch({headless:true,executablePath:process.env.PLAYWRIGHT_CHROMIUM_EXECUTABLE_PATH,args:['--no-sandbox']});
try{
 const page=await browser.newPage({viewport:{width:390,height:844},hasTouch:true});
 const errors=[],sent=[];
 page.on('pageerror',error=>errors.push(error.message));
 const device={id:'a'.repeat(32),name:'Dave',status:'approved',role:'guest',generation:1,allow_location:false,location_state:'off'};
 await page.addInitScript(()=>{
   window.SpeechRecognition=class {
     start(){window.testMic=this;this.onstart?.();}
     stop(){queueMicrotask(()=>this.onend?.());}
     abort(){this.stop();}
   };
 });
 let loseResponse=true;
 await page.route('https://companion.test/**',async route=>{
   const path=new URL(route.request().url()).pathname.slice(1);
   if(path==='phone-location.php'||path==='phone-transcribe.php')return route.fulfill({contentType:'text/html',body:path==='phone-location.php'?shell:recorder});
   if(/^[\w-]+\.(css|js)$/.test(path))return route.fulfill({contentType:path.endsWith('.js')?'text/javascript':'text/css',body:readFileSync(new URL(path,root))});
   if(path!=='api/phone-location-v1.php')return route.fulfill({status:404});
   const q=route.request().postDataJSON(),ok=data=>route.fulfill({json:{ok:true,...data}});
   if(q.action==='status')return ok({device,owner_name:'Owner'});
   if(q.action==='transcript_list')return ok({sessions:[{id:7,title:'Studio interview',language:'en-US'}],source:'Dave'});
   if(q.action==='transcript_begin')return ok({take:'b'.repeat(32)});
   if(q.action==='transcript_append'){sent.push(q);if(loseResponse){loseResponse=false;return route.abort();}return ok({saved:true});}
   if(q.action==='transcript_end')return ok({saved:true});
   return ok({});
 });
 await page.goto('https://companion.test/phone-location.php');
 await openPhoneApp(page,'transcriptions');
 await page.getByRole('link',{name:'Studio interview'}).click();
 await page.getByRole('heading',{name:'Studio interview'}).waitFor();
 assert.equal(await page.evaluate(()=>!!window.testMic),false);
 await page.getByRole('button',{name:'Start transcription'}).click();
 await page.getByText('Recording · 0 saved').waitFor();
 await page.evaluate(()=>{
   window.testMic.onspeechstart();
   const row=[{transcript:'Meet at the studio'}];row.isFinal=true;
   window.testMic.onresult({results:[row],resultIndex:0});
 });
 await page.getByRole('button',{name:'Retry saving'}).click();
 await page.getByText('Stopped. Saved segments: 1.').waitFor();
 assert.equal(sent.length,2);
 assert.deepEqual(sent[0],sent[1]);
 assert.ok(sent[0].end_ms>=sent[0].start_ms);
 assert.equal(sent[0].device_id,device.id);
 assert.deepEqual(errors,[]);
 console.log('PASS companion tab, assigned recorder, explicit microphone start, retry with the same key and confirmation at iPhone width');
 const owner=await browser.newPage();
 await owner.setContent('<details id="settings"><summary>Transcriptions</summary><div data-controls></div><p data-status></p></details>');
 await owner.addScriptTag({path:fileURLToPath(new URL('phone-transcript-settings.js',root))});
 await owner.evaluate(()=>{
   const data={catalog:{research_brief:'Research Brief'},sessions:[{id:7,title:'Studio interview',grant:'',plugins:[]}]};
   window.VP3PhoneTranscriptSettings(document.getElementById('settings'),async(action,input)=>{
     if(action==='transcript_configure'){
       window.saved=input;data.sessions[0].grant='new';data.sessions[0].plugins=input.plugins;
     }
     return data;
   },{binding:'account',csrf:'token'}).bind('paired');
   window.fetch=async(_url,opts)=>{window.run=JSON.parse(opts.body);return {ok:true,json:async()=>({ok:true})};};
 });
 await owner.getByText('Transcriptions',{exact:true}).click();
 await owner.getByRole('checkbox',{name:'Allow this phone to record here'}).check();
 await owner.getByText('Research plugins',{exact:true}).click();
 await owner.getByRole('checkbox',{name:'Research Brief'}).check();
 await owner.getByRole('button',{name:'Save settings'}).click();
 await owner.getByText('Settings saved.').waitFor();
 await owner.getByRole('button',{name:'Run saved plugins'}).click();
 await owner.getByText(/Analysis finished/).waitFor();
 const values=await owner.evaluate(()=>[window.saved,window.run]);
 assert.deepEqual(values[0].plugins,['research_brief']);assert.equal(values[0].allowed,true);
 assert.deepEqual(values[1].apps,['research_brief']);assert.equal(values[1].session_id,7);
 console.log('PASS owner grants, research plugin selection and dispatch to the chosen transcript');
}finally{await browser.close();}
