// Run against the paired HomeServer's standalone synthetic recording.
// This exercises the view. Authorization and source checks run independently.
import assert from 'node:assert/strict';
import {readFile} from 'node:fs/promises';
import {createRequire} from 'node:module';
import {pathToFileURL} from 'node:url';

const {chromium}=createRequire(import.meta.url)(process.env.VP3_PLAYWRIGHT_MODULE||'playwright');
const url=pathToFileURL(process.argv[2]).href;
const html=await readFile(process.argv[2],'utf8');
const scripts=[...html.matchAll(/<script\b([^>]*)>([\s\S]*?)<\/script>/gi)];
assert.equal(scripts.length,2);
const source=ext=>readFile(new URL('../modules/ddd-studio-answers-v1.'+ext,import.meta.url),'utf8');
const clean=value=>value.replaceAll('\r\n','\n').trim();
const script=scripts.find(([,tag])=>tag.includes('module'))[2];
assert.equal(clean(script),clean(await source('js')));
assert.equal(clean(html.match(/<style\b[^>]*>([\s\S]*?)<\/style>/i)[1]),clean(await source('css')));
const payload=scripts.find(([,tag])=>tag.includes('application/json'))[2];
const expected=JSON.parse(payload);
assert.equal(expected.roles.length,29);
assert.equal(new Set(expected.roles.map(role=>role.id)).size,29);
assert.ok(expected.cases.length>=4);
const states=['open','closed'],decisions=['allow','deny','revoke'];
const entry=({status,question,answer,limit,source,date},speaker)=>({speaker,status,question,answer,limit,source,date});
const browser=await chromium.launch({executablePath:process.env.PLAYWRIGHT_CHROMIUM_EXECUTABLE_PATH});
try{
 const context=await browser.newContext({offline:true,serviceWorkers:'block',permissions:[],acceptDownloads:false});
 const page=await context.newPage();
 page.setDefaultTimeout(5000);
 const faults=[];
 page.on('request',r=>{if(r.url()!==url)faults.push(r.url())});
 page.on('console',m=>{if(m.type()==='error')faults.push(m.text())});
 page.on('pageerror',e=>faults.push(e.message));
 page.on('popup',()=>faults.push('popup'));
 page.on('download',()=>faults.push('download'));
 await page.addInitScript(()=>{
  window.unexpected=[];
  for(const [obj,key] of [[navigator.mediaDevices,'getUserMedia'],[navigator.geolocation,'watchPosition'],
   [navigator.geolocation,'getCurrentPosition'],[navigator,'sendBeacon'],[navigator.clipboard,'writeText'],
   [window,'fetch'],[window,'WebSocket'],[window,'open'],[window,'Worker'],[window,'Notification'],
   [window,'BroadcastChannel'],[window,'postMessage'],[window.speechSynthesis,'speak'],
   [XMLHttpRequest.prototype,'open'],[Storage.prototype,'setItem'],[Storage.prototype,'getItem'],
   [window.indexedDB,'open'],[window.caches,'open']]){
   if(obj)Object.defineProperty(obj,key,{value:()=>{unexpected.push(key);throw Error(key)}});
  }
 });
 await page.goto(url);
 const $=s=>page.locator(s),view=name=>$('[data-view="'+name+'"]');
 await $('#answer').waitFor();
 const calls=async()=>assert.deepEqual(await page.evaluate(()=>window.unexpected),[]);
 const fits=async()=>assert.equal(await page.evaluate(()=>document.documentElement.scrollWidth<=innerWidth),true);
 const questions=await page.evaluate(()=>{
  const text=id=>document.getElementById(id).textContent,rows=[];
  const next=document.getElementById('next');
  do{
   if(rows.length)next.click();
   const selected=document.querySelectorAll('#cards [aria-pressed=true]');
   if(selected.length!==1||selected[0].dataset.case!==String(rows.length))throw Error('Stale question');
   rows.push({status:document.getElementById('result').dataset.status,speaker:text('speaker'),question:text('question'),
    answer:text('answer'),limit:text('limit'),source:text('source'),date:text('date')});
  }while(!next.disabled&&rows.length<document.getElementById('pick').childElementCount);
  return rows;
 });
 assert.deepEqual(questions,expected.cases.map(item=>entry(item,expected.roles[0].label)));
 await $('#previous').press('Enter');
 assert.equal(await $('#question').textContent(),expected.cases.at(-2).question);
 await $('#cards button').first().click();
 await page.setViewportSize({width:375,height:790});
 await $('#jump').click();await page.keyboard.press('Escape');
 assert.equal(await $('#pick').isHidden(),true);
 await $('#jump').click();await $('#pick button').first().click();
 assert.equal(await $('#answer').textContent(),expected.cases[0].answer);
 await view('roles').click();
 assert.equal(await $('#cards').count(),0);
 assert.equal(await $('[data-access="deny"]').getAttribute('aria-pressed'),'true');
 // Walk every recorded combination through the actual controls. Check that
 // all display fields, even the empty ones, belong to the current record.
 const actual=await page.evaluate(({states,decisions})=>{
  const get=id=>document.getElementById(id),text=id=>get(id).textContent;
  const rows=[],select=get('role'),selectState=(key,value)=>document.querySelector('[data-'+key+'="'+value+'"]').click();
  for(let i=0;i<select.length;i++){
   select.selectedIndex=i;select.dispatchEvent(new Event('change'));
   for(const state of states){
    selectState('chat',state);
    if(document.querySelector('[data-access=deny]').getAttribute('aria-pressed')!=='true')throw Error('Inherited grant');
    for(const access of decisions){
     selectState('access',access);
     rows.push({speaker:text('speaker'),status:get('result').dataset.status,answer:text('answer'),
      question:text('question'),limit:text('limit'),source:text('source'),date:text('date')});
     if(document.querySelectorAll('#result').length!==1||document.documentElement.scrollWidth>innerWidth)
      throw Error('Duplicate result or layout overflow');
    }
   }
  }
  return rows;
 },{states,decisions});
 assert.equal(actual.length,174);
 assert.deepEqual(actual,expected.roles.flatMap(role=>states.flatMap(state=>decisions.map(p=>entry(role[state][p],role.label)))));
 for(const width of [320,375,430,760,768,820,1170]){
  await page.setViewportSize({width,height:850});
  await view('questions').click();await fits();
  await view('roles').click();await fits();
  await view('pilot').click();await fits();
 }
 assert.equal(await $('#result').count(),0);
 assert.deepEqual(await $('.reports h3').allTextContents(),expected.pilot.roles);
 assert.deepEqual(await $('.reports p').allTextContents(),expected.pilot.reports);
 assert.equal(await $('#decision').textContent(),expected.pilot.answer);
 assert.deepEqual(await $('#receipt').allTextContents(),[expected.pilot.receipt]);
 // An old click arriving during or after a visibility transition must do nothing.
 await view('roles').click();
 const old=await $('[data-access="allow"]').elementHandle();
 await old.click();
 await page.evaluate(()=>{
  Object.defineProperty(document,'hidden',{configurable:true,value:true});
  document.dispatchEvent(new Event('visibilitychange'));
  delete document.hidden;
  document.dispatchEvent(new Event('visibilitychange'));
 });
 await old.evaluate(el=>el.click());
 assert.equal(await $('#resume').isVisible(),true);
 assert.equal(await $('#result,#role,#panel,#decision,#fixture').count(),0);
 await $('#resume').click();await old.evaluate(el=>el.click());
 assert.equal(await $('#answer').textContent(),expected.cases[0].answer);
 assert.equal(await $('#role').count(),0);
 await page.evaluate(()=>window.dispatchEvent(new Event('pagehide')));
 assert.equal(await $('#panel').count(),0);
 await calls();
 // Probe text rendering and malformed data in memory, leaving the file intact.
 const injected=structuredClone(expected),attack='<img src=x onerror=alert(1)> & test';
 injected.cases[0].answer=attack;
 const load=sample=>page.setContent(html.replace(payload,()=>JSON.stringify(sample).replaceAll('<','\\u003c')));
 await load(injected);
 await $('#answer').waitFor();
 assert.equal(await $('#answer').textContent(),attack);
 assert.equal(await $('img').count(),0);
 for(const mutate of [v=>v.roles.pop(),v=>v.roles[0].closed.allow=v.roles[0].open.allow,
                      v=>v.roles.at(-1).open.revoke=v.roles.at(-1).open.allow]){
  const broken=structuredClone(expected);mutate(broken);
  await load(broken);
  await page.waitForFunction(()=>document.getElementById('lab').textContent.includes('incomplete'));
  assert.equal(await $('#answer,#role,#panel').count(),0);
 }
 await calls();
 assert.deepEqual(faults,[]);
 console.log(JSON.stringify({roomQuestions:questions.length,roleCases:actual.length,viewports:7,sharedReceipts:1,
  clearedOnHide:true,inertText:true,malformedRefused:3,unexpectedCalls:0,errors:faults.length}));
}finally{await browser.close()}
