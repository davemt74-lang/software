import assert from 'node:assert/strict';
import fs from 'node:fs';
import {createRequire} from 'node:module';
const {JSDOM}=createRequire(import.meta.url)(process.env.VP3_DOM_MODULE || 'jsdom');
const read=name=>fs.readFileSync(new URL('../'+name,import.meta.url),'utf8');
const drain=()=>new Promise(resolve=>setImmediate(resolve));
const asset=(id,type='photo',source='upload')=>({id,media_type:type,source,title:'Media '+id,url:'/media/'+id,mime_type:type==='photo'?'image/png':type==='video'?'video/mp4':'audio/mpeg',available:true});

function editor({auto=false,autoAssetId=0}={}) {
  const dom=new JSDOM(read('video-editor.php').replace(/<\?[\s\S]*?\?>/g,''),{url:'https://test.invalid/video-editor.php',runScripts:'outside-only',pretendToBeVisual:true});
  const w=dom.window,d=w.document,calls=[];
  d.querySelector('.video-media-filters').innerHTML=['all','photo','video','audio'].map(kind=>`<button data-media-filter="${kind}" aria-pressed="${kind==='all'}">${kind}<span data-media-count="${kind}"></span></button>`).join('');
  w.HTMLMediaElement.prototype.pause=function(){};w.HTMLMediaElement.prototype.load=function(){};
  w.HTMLMediaElement.prototype.play=async function(){};w.HTMLMediaElement.prototype.canPlayType=()=> 'probably';
  w.matchMedia=()=>({matches:false});w.confirm=()=>true;
  let listed=[asset(1),asset(2,'video'),asset(3,'audio')],failDelete=false;
  w.fetch=async(url,options={})=>{
    if(!options.method)return {ok:true,json:async()=>({ok:true,assets:listed})};
    const action=options.body instanceof w.FormData?options.body.get('action'):JSON.parse(options.body).action;
    calls.push(action);return {ok:!(failDelete&&action==='delete'),json:async()=>({ok:!(failDelete&&action==='delete'),error:'Delete failed'})};
  };
  w.STONEFELLOW_VIDEO_EDITOR={userId:1,projectId:0,assets:[...listed],tracks:[],timeline:[],mediaEndpoint:'/media-api',ledgerEndpoint:'/ledger',autoAssetId};
  if(auto)w.localStorage.setItem('vp3:video:auto-add:1','1');
  w.eval(read('video-editor.js'));
  return {w,d,calls,close:()=>w.close(),bridge:w.StonefellowVideoEditor,
    list:value=>{listed=value;},fail:value=>{failDelete=value;},click:selector=>d.querySelector(selector).click()};
}
{
  const f=editor();
  assert.equal(f.d.querySelector('#videoAutoAdd').getAttribute('aria-pressed'),'false');
  f.click('[data-media-filter="video"]');assert.equal(f.d.querySelectorAll('[data-preview-asset]').length,1);
  assert.equal(f.d.querySelector('[data-preview-asset]').dataset.previewAsset,'2');
  f.list([asset(4,'photo','phone_companion')]);await f.bridge.refreshMedia();
  assert.equal(f.bridge.getState().clips.length,0,'auto-add off leaves incoming media in the library');
  assert.ok(f.bridge.getState().assets.some(item=>item.id===4));
  f.click('#videoAutoAdd');f.list([asset(5,'photo','phone_companion'),asset(4,'photo','phone_companion')]);await f.bridge.refreshMedia();
  assert.equal(f.bridge.getState().clips.length,1,'auto-add on adds new arrivals');
  await f.bridge.refreshMedia();assert.equal(f.bridge.getState().clips.length,1,'refresh never duplicates clips');
  f.click('[data-media-filter="all"]');
  f.click('[data-add-asset="4"]');await drain();assert.equal(f.d.querySelectorAll('.video-v90-clip').length,2);
  f.click('.video-v90-clip');assert.equal(f.d.querySelector('#videoClipInspector').inert,false);
  assert.equal(f.d.querySelector('.video-editor-workspace').classList.contains('inspector-hidden'),false);
  f.click('#videoInspectorClose');assert.equal(f.d.querySelector('#videoClipInspector').inert,true);
  f.click('#videoInspectorToggle');f.d.dispatchEvent(new f.w.KeyboardEvent('keydown',{key:'Escape'}));
  assert.equal(f.d.querySelector('.video-editor-workspace').classList.contains('inspector-hidden'),true);
  f.w.confirm=()=>false;f.click('[data-delete-asset="4"]');await drain();assert.ok(!f.calls.includes('delete'));
  f.w.confirm=()=>true;f.fail(true);f.click('[data-delete-asset="4"]');await drain();
  assert.ok(f.d.querySelector('[data-delete-asset="4"]'),'failed deletion retains the item');
  f.fail(false);f.click('[data-delete-asset="4"]');await drain();
  assert.equal(f.d.querySelector('[data-delete-asset="4"]'),null);
  assert.equal(f.bridge.getState().clips.length,2,'deleting the media source preserves timeline entries');
  assert.match(f.d.querySelector('#videoEditorStatus').textContent,/source is now unavailable/);
  f.close();
}
{
  const off=editor({autoAssetId:1});await drain();assert.equal(off.bridge.getState().clips.length,0);off.close();
  const on=editor({auto:true,autoAssetId:1});await drain();assert.equal(on.bridge.getState().clips.length,1);on.close();
}
console.log('PASS editor media categories, explicit add, auto-add preference, incoming deduplication, deletion cancel/failure, and preserved timeline sources');

{
  const dom=new JSDOM('<div id="phone-location" data-endpoint="/api/phone-location-v1.php"></div>'+read('includes/phone-editor-app-view.php'),{url:'https://test.invalid/phone-location.php',runScripts:'outside-only'});
  const w=dom.window,d=w.document;const by=id=>d.getElementById('phone-media-'+id);
  Object.defineProperty(d,'hidden',{value:false});
  w.HTMLMediaElement.prototype.pause=function(){};w.HTMLMediaElement.prototype.load=function(){};
  let capture=0,requests=[],failed=true,next=0,revoked=[];
  w.URL.createObjectURL=()=> 'blob:photo';w.URL.revokeObjectURL=url=>revoked.push(url);
  w.fetch=async(url,options)=>{
    requests.push(options);if(failed)throw Error('Disconnected');
    return {ok:true,json:async()=>({ok:true,next_index:++next,submitted:true})};
  };
  w.eval(read('phone-media-submission-v1.js'));
  const app=w.VP3PhoneMediaSubmissionV1({beforeCapture:()=>capture++});
  const device={id:'a'.repeat(32),generation:2,status:'approved',editor_access:{enabled:true,revision:1}};
  app.bind({...device,editor_access:{enabled:false,revision:0}},true);assert.equal(by('submit').hidden,true);
  app.bind(device,true);
  const file=new w.File(['photo bytes'],'capture.png',{type:'image/png'});
  Object.defineProperty(by('choose-input'),'files',{value:[file],configurable:true});
  by('choose-input').dispatchEvent(new w.Event('change'));
  assert.equal(by('review').hidden,false);assert.equal(requests.length,0,'selection never submits implicitly');
  by('send').click();await drain();assert.match(by('status').textContent,/still here/);
  assert.equal(by('send').disabled,false,'a lost connection leaves a retryable local take');
  failed=false;by('send').click();await drain();
  assert.equal(by('send').disabled,true);assert.match(by('status').textContent,/Submitted/);
  assert.equal(requests.at(-1).headers['X-VP3-Phone'],'1');
  assert.equal(requests.at(-1).body.get('device_id'),device.id);
  app.bind({...device,id:'b'.repeat(32)},true);assert.equal(by('review').hidden,true);assert.deepEqual(revoked,['blob:photo']);
  app.bind(null,false);assert.equal(by('submit').hidden,true);w.close();
}
console.log('PASS companion media review, explicit submission, failed upload retry, confirmation, and pairing isolation');

{
  const dom=new JSDOM(read('phone-location.php').replace(/<\?[\s\S]*?\?>/g,''),{url:'https://test.invalid/phone-location.php',runScripts:'outside-only',pretendToBeVisual:true});
  const w=dom.window,d=w.document;
  w.eval(read('phone-agent-chat-v1.js'));
  const chat=w.VP3PhoneAgentChat(async()=>({turns:[]}),{});
  chat.bind('a'.repeat(32),true);await drain();
  const tab=d.getElementById('phone-tab-editor'),panel=d.getElementById('phone-editor');
  assert.equal(tab.hidden,true,'Editor tab is unavailable without the owner permission');
  await chat.openEditor();assert.equal(chat.selectedTab(),'chat','forced navigation cannot open a disabled Editor tab');
  chat.setEditor({enabled:true});assert.equal(tab.hidden,false);tab.click();await drain();
  assert.equal(chat.selectedTab(),'editor');assert.equal(panel.hidden,false);
  assert.equal(d.getElementById('phone-dock').hidden,true,'upload tab does not keep the Chat composer open');
  chat.setEditor({enabled:false});assert.equal(tab.hidden,true);assert.equal(panel.hidden,true);assert.equal(chat.selectedTab(),'chat');
  chat.setEditor({enabled:true});await chat.openEditor();chat.bind(null,false);
  assert.equal(tab.hidden,true);assert.equal(panel.hidden,true);w.close();
}
console.log('PASS permission-gated Editor navigation, Chat layout, live revocation, and disconnect');
