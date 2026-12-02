import assert from 'node:assert/strict';
import {githubWatchFixture} from './fixtures/chat-github-watches-browser-v1.mjs';
const f=await githubWatchFixture({dependencies:true,dashboard:true});let checks=0;
const check=(ok,label)=>{assert.ok(ok,label);checks++;};
const request=async(fields={},options={})=>{
  const response=await fetch(f.base+(options.admin?'/api/admin-github-connection-status-v1.php':'/api/github-project-dashboard-v1.php'),{
    method:options.method||'POST',headers:{Cookie:f.cookie,'Content-Type':'application/json',...options.headers},
    body:options.method==='GET'?undefined:options.raw??JSON.stringify({action:options.admin?'status':'overview',owner_key:options.admin?'2':'1',csrf_token:f.session.csrf,...fields})});
  const raw=await response.text();let data;try{data=JSON.parse(raw);}catch{throw Error('Invalid JSON '+response.status+': '+raw+'\n'+f.logs);}return {status:response.status,headers:response.headers,data};
};
try{
  const id=f.scalar('SELECT id FROM chat_github_watch_groups_v1');
  f.run('$f=["pdo"=>$pdo,"owner"=>csg_user(1),"scope"=>csg_scope(),"group"=>["id"=>'+JSON.stringify(id)+'],"edges"=>[]];gd_save($f,gd_review($f));');
  const before=f.scalar('SELECT COUNT(*) FROM chat_messages'),reads=(await f.providerReads()).length;
  let r=await request();check(r.status===200&&r.data.dashboard.counts.total===3&&r.data.dashboard.groups.items.length===1,'actual owner controller returns exact saved sources and original Chat group');
  check(r.headers.get('cache-control').includes('no-store')&&r.headers.get('x-content-type-options')==='nosniff','private source responses prohibit storage and content sniffing');
  for(const forbidden of ['access_token','PRIVATE_RAW','plan_enc','password_hash','refresh_token'])check(!JSON.stringify(r.data).includes(forbidden),'HTTP overview excludes '+forbidden);
  check((await f.providerReads()).length===reads&&f.scalar('SELECT COUNT(*) FROM chat_messages')===before,'repeated actual overview reads dispatch no provider calls or original Chat writes');
  r=await request({owner_user_id:3});check(r.status===422&&r.data.clear,'owner injection is rejected rather than selecting another user');
  r=await request({sharing:true});check(r.status===422,'unimplemented sharing cannot be enabled through hidden fields');
  r=await request({owner_key:'3'});check(r.status===419,'owner binding prevents cross-account requests');
  r=await request({csrf_token:'wrong'});check(r.status===419,'private reads require current CSRF');
  for(const raw of ['[]','null','{broken','{"action":"overview","cursor":[]}']){r=await request({}, {raw});check(r.status===422,'invalid request shapes are rejected');}
  r=await request({}, {raw:'x'.repeat(4097)});check(r.status===413,'dashboard requests retain a strict body budget');
  r=await request({}, {method:'GET'});check(r.status===405,'private overview cannot be loaded by a GET image or link');
  r=await request({cursor:'bad'});check(r.status===422,'malformed page cursor is rejected at HTTP edge');
  r=await request({owner_key:'2'},{headers:{'X-Test-User':'2'}});check(r.status===200&&r.data.dashboard.watches.length===0,'administrator dashboard reads only its own sources');
  r=await request({}, {admin:true,headers:{'X-Test-User':'2'}});check(r.status===200&&r.data.connections.users.every(row=>Object.keys(row).sort().join(',')==='display_name,status,user_id'),'Admin controller returns only the status-only field allowlist');
  check(!JSON.stringify(r.data).includes('fixture/private-repo')&&!JSON.stringify(r.data).includes('fixture-owner'),'Admin HTTP response never includes GitHub repository or identity');
  r=await request({owner_key:'1'},{admin:true,headers:{'X-Test-User':'1'}});check(r.status===403,'ordinary member cannot read cross-user connection status');
  r=await request({}, {headers:{'X-Test-User':'0'}});check(r.status===401&&r.data.clear,'signed-out sessions receive no saved GitHub data');
  f.run('$pdo->exec("UPDATE users SET account_access=0 WHERE id=1");');
  r=await request({}, {headers:{'X-Test-User':'1'}});check(r.status===403&&r.data.clear&&!JSON.stringify(r.data).includes('PRIVATE_PR'),'account revocation clears data on actual next read');
  f.run('$pdo->exec("UPDATE users SET account_access=1 WHERE id=1");');
  for(const [page,actor,selector] of [['/github-workspace.php','1','data-github-dashboard'],['/admin/github-connection-status.php','2','data-github-connection-status']]){
    const response=await fetch(f.base+page,{headers:{Cookie:f.cookie,'X-Test-User':actor}}),html=await response.text();check(response.ok&&html.includes(selector)&&html.includes('</html>'),'actual '+page+' renders a complete shared-shell page');
  }
  check(!/Fatal|Uncaught|Warning:/.test(f.logs),'actual controller and shared-shell journeys produce no PHP errors');
  console.log('GITHUB_PROJECT_DASHBOARD_HTTP_V1=PASS '+checks+' checks');
}finally{await f.close();}
