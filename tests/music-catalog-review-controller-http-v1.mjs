import assert from 'node:assert/strict';
import fs from 'node:fs/promises';
import vm from 'node:vm';
import {webcrypto} from 'node:crypto';
import {startMusicCatalogReviewFixture} from './music-catalog-review-fixture-v1.mjs';
import {Document,Element} from './fixtures/profile-attention-pa4b.mjs';
Element.prototype.append=function(...nodes){for(const node of nodes){node.remove();node.parentElement=this;this.children.push(node);}};
Document.prototype.createTextNode=function(value){const node=new Element(this,'text');node.textContent=value;return node;};
// Exercise the shipped controller against the actual PHP DTO and writer. Only
// DOM layout is simulated; no API response or canonical mutation is substituted.
const f=await startMusicCatalogReviewFixture();let checks=0;const eq=(a,b,msg)=>{assert.deepEqual(a,b,msg);checks++;};const ok=(a,msg)=>{assert.ok(a,msg);checks++;};
try{
 const page=await f.get('/music-catalog-review.php?workspace=1&state=all&query=Shared+composition');eq(page.status,200);ok((await page.text()).includes('data-catalog-review'));
 const document=new Document(),root=document.createElement('section');root.dataset.catalogReview='';root.dataset.owner='11';root.dataset.workspace='1';root.dataset.workspaceName='Fixture';root.dataset.csrf=f.csrf;root.dataset.endpoint='/api/music-catalog-review-v1.php';root.dataset.reviewUrl='/music-catalog-review.php';root.dataset.filters=JSON.stringify({state:'all',review:'all',query:'Shared composition',album_id:0,work_id:'',party_id:''});root.dataset.preview='null';document.body.append(root);
 const requests=[],responses=[],events=new Map();let active=0;
 const current=new URL(f.base+'/music-catalog-review.php?workspace=1&state=all&query=Shared+composition');current.reload=()=>{};
 const runtimeFetch=async(url,options)=>{active++;try{requests.push(JSON.parse(options.body));const r=await fetch(url,{...options,headers:{...options.headers,Cookie:f.cookie,'X-User':'11'}});const json=await r.json();responses.push({status:r.status,data:json});return {ok:r.ok,status:r.status,json:async()=>json};}finally{active--;}};
 const window={addEventListener:(name,fn)=>{if(!events.has(name))events.set(name,[]);events.get(name).push(fn);}};
 const source=await fs.readFile(new URL('../assets/js/music-catalog-review-v1.js',import.meta.url),'utf8');
 vm.runInNewContext(source,{window,document,location:current,history:{replaceState:(_a,_b,url)=>{current.href=new URL(url,current).href;}},fetch:runtimeFetch,URL,Intl,Date,crypto:webcrypto,AbortController,setTimeout:(fn,ms)=>{const id=setTimeout(fn,ms);id.unref();return id;},clearTimeout});
 const settle=async()=>{for(let i=0;i<3000;i++){await new Promise(r=>setTimeout(r,2));if(active===0){await new Promise(r=>setImmediate(r));if(active===0)return;}}throw new Error('Timed out waiting for actual controller HTTP');};
 const control=name=>root.querySelector('[data-'+name+']');const button=(host,name)=>host.querySelectorAll('button').find(x=>x.textContent===name);const click=async el=>{assert.ok(el);await el.click();await settle();};
 await settle();eq(root.querySelectorAll('[data-recording-select]').length,3,root.textContent);
 const select=root.querySelectorAll('[data-recording-select]').find(x=>x.value===f.seed.shared_recording_ids[0]);select.checked=true;await select.fire('change');
 for(const [kind,party] of [['source',f.seed.source_credit],['target',f.seed.target_party]]){const input=control('credit-'+kind+'-search');input.value=party.name;await click(button(input.closest('.mcr-lookup'),'Search contributors'));const choice=input.closest('.mcr-lookup').querySelectorAll('input').find(x=>x.type==='radio'&&x.value===party.party_id);ok(choice,'Real party lookup accepted');choice.checked=true;await choice.fire('change');}
 const field=root.querySelector('[data-credit-field="writers"]');field.checked=true;await field.fire('change');
 await click(control('credit-preview'));eq(control('credit-preview-result').dataset.previewState,'incomplete',JSON.stringify(responses.at(-1)));eq(root.querySelectorAll('[data-additional-recording]').length,2);ok(!control('credit-apply'));
 for(const el of root.querySelectorAll('[data-additional-recording]'))el.checked=true;await click(button(root,'Add the checked recordings'));await click(control('credit-preview'));eq(control('credit-preview-result').dataset.previewState,'ready',root.textContent);eq(control('credit-apply').disabled,true);
 const before=f.seed.shared_catalog_ids.map(id=>f.getMetadata(id).revision);const confirm=control('credit-confirm');confirm.checked=true;await confirm.fire('change');await click(control('credit-apply'));ok(control('credit-receipt'),root.textContent);eq(requests.filter(x=>x.action==='apply').length,1);for(let i=0;i<before.length;i++)eq(f.getMetadata(f.seed.shared_catalog_ids[i]).revision,before[i]+1);
 ok(!/PHP Warning|Fatal error|Parse error/.test(f.logs),f.logs);console.log('CATALOG_CONTROLLER_ACTUAL_HTTP=PASS ('+checks+' checks; production PHP DTO and unchanged production JS; DOM harness, no browser claim)');
}catch(error){console.error(f.logs.split('\n').filter(x=>!/ Accepted$| Closing$/.test(x)).slice(-20).join('\n'));throw error;}finally{f.close();}
