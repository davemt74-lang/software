import assert from 'node:assert/strict';
import {readFileSync} from 'node:fs';
import {createRequire} from 'node:module';
const {JSDOM}=createRequire(import.meta.url)(process.env.VP3_DOM_MODULE||'jsdom');
const dom=new JSDOM('<!doctype html><main></main>',{url:'https://vp3.test/chat.php',runScripts:'outside-only'});
const w=dom.window;
try{
  w.VP3_PRODUCTION_EMAIL_V1={csrf:'test',binding:'test',endpoint:'/api/production-desk-v1.php'};
  const spans=[{trim_ms:10000,from:0,to:600},{trim_ms:40000,from:720,to:900},{trim_ms:10000,from:990,to:1290}];
  const audio={fps:30,sources:{'track:32':[spans[0]],'track:56':spans}};
  const card={id:'a'.repeat(32),production_id:'b'.repeat(32),title:'Sponsor cut',production_title:'Concert',revision:2,version:3,
    review_work:{state:'approved',priority:3,checklist:{ready:true,can_edit:true,audio}}};
  let requests=0;
  w.fetch=async(url,opts)=>{
    assert.equal(JSON.parse(opts.body).action,'video_review_queue');++requests;
    return {ok:true,json:async()=>({ok:true,items:[card]})};
  };
  w.eval(readFileSync(new URL('../production-review-inbox-v1.js',import.meta.url),'utf8'));
  const host=w.document.querySelector('main');
  const mount=async()=>{
    const mounted=w.VP3ProductionReviewInboxV1.mount({host,initialFilter:'ready'});
    await new Promise(resolve=>setTimeout(resolve,0));
    return mounted;
  };
  const first=await mount(),field=label=>host.querySelector('[aria-label="'+label+'"]');
  const source=field('Source in this export'),second=field('Change at source second'),exact=field('Brief requires the exact master');
  const check=at=>{
    second.value=String(at);second.dispatchEvent(new w.Event('input',{bubbles:true}));
    return second.closest('details').querySelector('[role=status]').textContent;
  };
  assert.match(check(18),/at 8 s\./);assert.match(check(10),/at 0 s\./);
  assert.match(check(29.999),/19.999 s/);assert.match(check(30),/outside/);assert.match(check(42),/outside/);
  exact.checked=true;assert.match(check(42),/Hold delivery/);
  exact.checked=false;source.value='track:56';
  assert.match(check(42),/at 26 s\./);assert.match(check(18),/8 s, 41 s/);
  assert.match(check(''),/Enter a source time/);assert.equal(requests,1);
  first.dispose();
  card.review_work.checklist={ready:false,input_warning:'Recheck permission for the artwork.'};
  card.review_work.delivery_count=1;
  const next=await mount();
  assert.match(host.textContent,/1 delivery recorded/);assert.match(host.textContent,/Recheck permission/);
  assert.doesNotMatch(host.textContent,/Save delivery|Record delivery|Ready for delivery/);
  assert.equal(requests,2);next.dispose();
  console.log('PRODUCTION_CUT_REVIEW_V5=PASS · boundaries, inserts, exact master, prior deliveries and consent hold');
}finally{w.close();}
