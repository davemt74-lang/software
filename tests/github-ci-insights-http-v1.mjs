import assert from 'node:assert/strict';
import fs from 'node:fs/promises';
import path from 'node:path';
import {githubWatchFixture} from './fixtures/chat-github-watches-browser-v1.mjs';
const f=await githubWatchFixture({insights:true});let checks=0;const check=(value,label)=>{assert.ok(value,label);checks++;};
const watch=f.value('$pdo->query("SELECT id,revision,record_enc FROM agent_github_watches_v1 WHERE number=17")->fetch(PDO::FETCH_ASSOC)'),record=f.value('json_decode(ai_decrypt_secret('+JSON.stringify(watch.record_enc)+'),true)');
async function call(action,fields={},options={}){
  const response=await fetch(f.base+'/api/github-ci-insights-v1.php',{method:options.method||'POST',signal:options.signal,headers:{Cookie:options.cookie||f.cookie,'Content-Type':'application/json',...options.headers},
    body:options.method==='GET'?undefined:options.raw??JSON.stringify({action,owner_key:'1',csrf_token:f.session.csrf,watch_id:watch.id,...(action==='analyze'?{watch_revision:watch.revision,head:record.head,base_sha:record.base_sha}:{}),...fields})});
  const raw=await response.text();let data;try{data=JSON.parse(raw);}catch{throw Error('Invalid JSON '+response.status+': '+raw+'\n'+f.logs);}return {status:response.status,data,headers:response.headers};
}
const reads=async()=>{try{return (await fs.readFile(path.join(f.root,'ci-reads.jsonl'),'utf8')).trim().split('\n').filter(Boolean).length;}catch{return 0;}};
try{
  let r=await call('read');check(r.status===200&&r.data.insights.report===null&&await reads()===0,'actual saved CI read makes no provider request');
  const session=await fetch(f.base+'/session.php'),cookie=session.headers.get('set-cookie').split(';')[0];
  await f.configure({owner_lock_pause:true});
  const results=await Promise.all([call('analyze'),call('analyze',{}, {cookie})]);
  await f.configure({owner_lock_pause:false});
  check(results.filter(r=>r.status===200).length===1&&results.filter(r=>r.status===429).length===1,'independent HTTP sessions share one durable credential lease/cooldown: '+JSON.stringify(results.map(x=>({status:x.status,error:x.data.error}))));
  r=results.find(r=>r.status===200);check(r.data.insights.report.attempts.length===4&&r.data.insights.report.metrics.retries.failed_then_passed===1,'actual controller collects exact run attempts and retry outcomes');
  const count=await reads();check(count>0&&count<=26,'real controller metadata collection retains a hard request budget');
  check(Number(f.scalar('SELECT COUNT(*) FROM agent_github_ci_insights_v1'))===1&&Number(f.scalar('SELECT COUNT(*) FROM chat_messages'))===1,'concurrent analysis preserves one encrypted snapshot and original Chat message');
  r=await call('read',{rate:'0.01'});check(r.status===200&&r.data.insights.estimate.amount===0.4&&!r.data.insights.estimate.billing_verified&&await reads()===count,'saved snapshot pricing uses supplied measured-minute assumptions without another provider read');
  check(r.headers.get('cache-control').includes('no-store')&&r.headers.get('x-content-type-options')==='nosniff','CI responses remain private and noncacheable');
  for(const privateValue of ['PRIVATE_RUNNER_NAME','PRIVATE_GROUP','PRIVATE_PROVIDER_BODY','access_token','refresh_token'])check(!JSON.stringify(r.data).includes(privateValue),'actual HTTP projection excludes '+privateValue);
  r=await call('analyze');check(r.status===429&&Number(r.headers.get('retry-after'))>0&&await reads()===count,'duplicate requests recover through saved reads rather than re-dispatching metadata collection');
  for(const fields of [{owner_user_id:3},{rate:'-1'},{rate:1},{rate:'NaN'},{action:'rerun'}]){r=await call('read',fields);check(r.status===422,'unsupported authority, pricing or write fields are rejected');}
  r=await call('read',{owner_key:'2'});check(r.status===419,'CI reads bind the exact signed-in owner');
  r=await call('read',{csrf_token:'bad'});check(r.status===419,'CI reads require current CSRF');
  r=await call('read',{}, {headers:{'X-Test-User':'0'}});check(r.status===401,'signed-out users receive no CI metadata');
  r=await call('read',{owner_key:'2'}, {headers:{'X-Test-User':'2'}});check(r.status===404,'administrator cannot read another owner’s watched CI');
  r=await call('read',{}, {headers:{'X-Test-User':'1'},method:'GET'});check(r.status===405,'CI endpoints reject GET side channels');
  r=await call('read',{}, {raw:'x'.repeat(4097)});check(r.status===413,'CI requests retain a bounded body');
  r=await call('read',{}, {raw:'[]'});check(r.status===422,'array-shaped requests are rejected');
  f.run('$pdo->exec("UPDATE agent_github_ci_insights_v1 SET requested_epoch=0,refreshed_epoch=0,report_enc=\'\'");');
  await f.configure({ci_hold:true});const abort=new AbortController(),submitted=call('analyze',{}, {signal:abort.signal}).catch(error=>({aborted:error.name==='AbortError'}));
  for(let i=0;;i++){try{await fs.stat(path.join(f.root,'ci-entered'));break;}catch{}if(i>80)throw Error('CI collector never reached the bounded provider fixture.');await new Promise(resolve=>setTimeout(resolve,25));}
  abort.abort();check((await submitted).aborted,'closing the real HTTP client interrupts delivery without a second collection request');await fs.writeFile(path.join(f.root,'ci-release'),'release');
  for(let i=0;;i++){if(Number(f.scalar('SELECT refreshed_epoch FROM agent_github_ci_insights_v1'))>0)break;if(i>80)throw Error('Closed-client CI snapshot was not saved.');await new Promise(resolve=>setTimeout(resolve,25));}
  r=await call('read');check(r.status===200&&r.data.insights.report.attempts.length===4,'bounded collection finishes after the client closes and is recovered through a saved read');
  f.run('$pdo->exec("UPDATE users SET account_access=0 WHERE id=1");');r=await call('read');check(r.status===403&&r.data.clear&&!JSON.stringify(r.data).includes('Native MySQL'),'fresh account revocation withdraws encrypted snapshot projection');
  check(!/Fatal|Uncaught|Warning:/.test(f.logs),'actual CI HTTP journeys produce no PHP errors');
  console.log('GITHUB_CI_INSIGHTS_HTTP_V1=PASS '+checks+' checks');
}finally{await f.close();}
