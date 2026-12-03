import assert from 'node:assert/strict';
import fs from 'node:fs/promises';
import path from 'node:path';
import {githubWatchFixture} from './fixtures/chat-github-watches-browser-v1.mjs';
const f=await githubWatchFixture({releases:true});let checks=0;const check=(value,label)=>{assert.ok(value,label);checks++;};
const group=f.scalar('SELECT id FROM chat_github_watch_groups_v1 LIMIT 1');
async function call(action,fields={},options={}){
  const response=await fetch(f.base+'/api/github-releases-v1.php',{method:options.method||'POST',signal:options.signal,headers:{Cookie:options.cookie||f.cookie,'Content-Type':'application/json',...options.headers},body:options.method==='GET'?undefined:options.raw??JSON.stringify({action,owner_key:'1',csrf_token:f.session.csrf,agent_id:7,conversation_id:11,group_id:group,...fields})});
  const raw=await response.text();let data;try{data=JSON.parse(raw);}catch{throw Error('Invalid JSON '+response.status+': '+raw+'\n'+f.logs);}return {status:response.status,data,headers:response.headers};
}
const counter=async name=>{try{return (await fs.readFile(path.join(f.root,name),'utf8')).trim().split('\n').filter(Boolean).length;}catch{return 0;}};
const rowFields=v=>({release_id:v.id,revision:v.revision});
try{
  let r=await call('read');check(r.status===200&&r.data.result.releases.length===0&&await counter('release-reads.jsonl')===0,'actual saved history is read-only and creates no provider work');
  check(r.headers.get('cache-control').includes('no-store')&&r.headers.get('x-content-type-options')==='nosniff','private release response is noncacheable');
  const request_id='1234567890abcdef1234567890abcdef',context_revision=r.data.result.context_revision;
  r=await call('review',{request_id,context_revision});check(r.status===200&&r.data.result.state==='reviewed','actual controller records merged source, exact checks and official producer');let v=r.data.result;
  const count=await counter('release-reads.jsonl');r=await call('review',{request_id,context_revision});check(r.status===200&&r.data.result.id===v.id&&await counter('release-reads.jsonl')===count,'HTTP request replay reads its durable receipt without a second provider collection');
  await f.configure({release_hold:true});const abort=new AbortController(),submission=call('prepare',rowFields(v),{signal:abort.signal}).catch(error=>({aborted:error.name==='AbortError'}));
  for(let i=0;;i++){try{await fs.stat(path.join(f.root,'release-entered'));break;}catch{}if(i>100)throw Error('Package did not enter the bounded transport: '+f.logs);await new Promise(resolve=>setTimeout(resolve,25));}
  const session=await fetch(f.base+'/session.php'),cookie=session.headers.get('set-cookie').split(';')[0];r=await call('prepare',rowFields(v),{cookie});check(r.status===409&&await counter('release-downloads.jsonl')===1,'independent sessions cannot download twice while the durable package lease is held');
  abort.abort();check((await submission).aborted,'closing the real HTTP client interrupts delivery without cancelling the bounded approved operation');await fs.writeFile(path.join(f.root,'release-release'),'release');
  for(let i=0;;i++){if(f.scalar('SELECT state FROM agent_github_releases_v1 LIMIT 1')==='prepared')break;if(i>120)throw Error('Closed-client package not retained: '+f.logs);await new Promise(resolve=>setTimeout(resolve,25));}
  r=await call('read');v=r.data.result.releases[0];check(r.status===200&&v.state==='prepared'&&v.package.complete_source_verified&&await counter('release-downloads.jsonl')===1,'closed-client preparation is recovered through saved history with one exact verified archive');
  const blocked=await fetch(f.base+'/github-release-download-v1.php?id='+v.id,{headers:{Cookie:f.cookie}});check(blocked.status===403,'actual download controller denies unapproved bytes');
  r=await call('approve',{...rowFields(v),review_revision:v.review_revision});check(r.status===200&&r.data.result.state==='approved','exact separately reviewed package approval succeeds');v=r.data.result;
  const zip=await fetch(f.base+'/github-release-download-v1.php?id='+v.id,{headers:{Cookie:f.cookie}}),bytes=Buffer.from(await zip.arrayBuffer());const {createHash}=await import('node:crypto');check(zip.status===200&&zip.headers.get('content-type')==='application/zip'&&createHash('sha256').update(bytes).digest('hex')===v.proof.package_sha256,'download HTTP body matches the official provider artifact digest exactly');
  r=await call('propose',{...rowFields(v),kind:'deploy'});check(r.status===200&&r.data.result.proposal.state==='proposed'&&!r.data.result.deployment_executed,'approved ZIP does not execute or approve deployment');v=r.data.result;
  await f.configure({owner_lock_pause:true});
  const handoffs=await Promise.all([call('approve_proposal',{...rowFields(v),kind:'deploy',review_revision:v.proposal.review_revision}),call('approve_proposal',{...rowFields(v),kind:'deploy',review_revision:v.proposal.review_revision},{cookie})]);
  await f.configure({owner_lock_pause:false});
  check(handoffs.filter(x=>x.status===200).length===1&&handoffs.filter(x=>x.status===409).length===1,'independent sessions preserve one exact handoff revision: '+JSON.stringify(handoffs.map(x=>({status:x.status,error:x.data.error}))));
  r=handoffs.find(x=>x.status===200);check(r.data.result.proposal.state==='handoff_approved'&&r.data.result.proposal.native_authority_required&&!r.data.result.deployment_executed,'native handoff has separate approval without deployment execution');v=r.data.result;
  r=await call('report_installed',rowFields(v));check(r.status===200&&r.data.result.package.installation.state==='owner_reported'&&!r.data.result.package.installation.database_upgrade_verified,'owner installation report cannot become verified evidence');v=r.data.result;
  r=await call('propose',rowFields(v));check(r.status===422,'missing handoff kind is a rejected request rather than an implementation error');
  r=await call('verify_installation',rowFields(v));check(r.status===403,'ordinary owner cannot read the platform installation filesystem');
  for(const field of [{owner_user_id:2},{path:'/etc/passwd'},{token:'secret'},{url:'https://evil.test/zip'},{action:'deploy'},{target:'production'}]){r=await call('read',field);check(r.status===422,'unreviewed authority, source and live executor fields are rejected');}
  r=await call('read',{owner_key:'2'});check(r.status===419,'exact signed-in owner is required');r=await call('read',{csrf_token:'bad'});check(r.status===419,'current CSRF is required');
  r=await call('read',{}, {headers:{'X-Test-User':'0'}});check(r.status===401,'signed-out sessions receive no source metadata');
  r=await call('read',{owner_key:'2'},{headers:{'X-Test-User':'2'}});check([403,404].includes(r.status),'Admin cannot read another owner release scope');
  const denied=await fetch(f.base+'/github-release-download-v1.php?id='+v.id,{headers:{Cookie:f.cookie,'X-Test-User':'2'}});check(denied.status===404,'Admin cannot fetch another owner private package');
  r=await call('read',{}, {method:'GET',headers:{'X-Test-User':'1'}});check(r.status===405,'GET cannot create or inspect releases through the mutation endpoint');r=await call('read',{}, {raw:'x'.repeat(4097)});check(r.status===413,'request body is bounded');r=await call('read',{}, {raw:'[]'});check(r.status===422,'array-shaped requests are rejected');
  f.run('$pdo->exec("UPDATE chat_conversations SET is_shared=1 WHERE id=11");');r=await call('read');check(r.status===403&&!JSON.stringify(r.data).includes('fixture/private-repo'),'changed private Chat authority withdraws all retained details');
  check(!/Fatal|Uncaught|Warning:/.test(f.logs),'actual release HTTP journey produces no PHP errors: '+f.logs);console.log('GITHUB_RELEASE_HTTP_V1=PASS '+checks+' checks');
}finally{await f.close();}
