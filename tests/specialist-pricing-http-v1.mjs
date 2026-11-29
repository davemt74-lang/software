import assert from 'node:assert/strict';
import {randomBytes} from 'node:crypto';
import {execFileSync,spawn} from 'node:child_process';
import fs from 'node:fs/promises';
import net from 'node:net';
import os from 'node:os';
import path from 'node:path';
import {fileURLToPath} from 'node:url';

// The application bootstrap, sessions, permissions, pricing controller,
// calculator and persistence are production. Only isolated DB setup is a fixture.
const source=path.dirname(path.dirname(fileURLToPath(import.meta.url)));
const root=await fs.mkdtemp(path.join(os.tmpdir(),'vp3-pricing-http-'));
const fixture=path.join(source,'tests/fixtures/specialist-pricing-http-v1.php');
const mysql=process.argv.includes('mysql');
const php=process.env.PHP_BINARY||'php';
const env={...process.env,VP3_PRICING_HTTP_ROOT:root,VP3_PRICING_HTTP_MYSQL:mysql?'1':'0',
  VP3_PRICING_HTTP_DATABASE:'vp3_pricing_http_'+randomBytes(6).toString('hex')};
const run=(action,...args)=>{
  const value=execFileSync(php,[fixture,action,...args],{env,encoding:'utf8',maxBuffer:5*1024*1024});
  return value.trim()?JSON.parse(value):null;
};
const quote=value=>value===null?'NULL':typeof value==='number'?String(value):"'"+String(value).replaceAll("'","''")+"'";
const planKey=id=>'specialist_pricing_v1.package.'+id;
const servers=[];
let logs='',requests=0,nativeRaces=0;
try{
  await fs.mkdir(path.join(root,'api'));
  await fs.cp(path.join(source,'includes'),path.join(root,'includes'),{recursive:true});
  await fs.copyFile(path.join(source,'api/specialist-pricing-v1.php'),path.join(root,'api/specialist-pricing-v1.php'));
  await fs.writeFile(path.join(root,'ready.txt'),'ready');
  await fs.writeFile(path.join(root,'router.php'),[
    '<?php',
    "$path=parse_url($_SERVER['REQUEST_URI'],PHP_URL_PATH);",
    "if($path==='/fixture-participant'){",
    "require_once __DIR__.'/includes/participant-updates-v1.php';",
    "$GLOBALS['VP3_PARTICIPANT_RESOURCE_SCOPE_V1']=['owner'=>2,'participant'=>9,'agent'=>0];",
    "require __DIR__.'/api/specialist-pricing-v1.php';return true;}",
    'return false;',
  ].join('\n'));
  const setup=run('setup');
  assert.equal(setup.readonly_enforced,true);
  assert.equal(setup.writer_limited,mysql);
  const sessions=setup.sessions;
  async function start(role,currency='usd'){
    const probe=net.createServer();await new Promise(resolve=>probe.listen(0,'127.0.0.1',resolve));
    const port=probe.address().port;await new Promise(resolve=>probe.close(resolve));
    const server=spawn(php,['-d','session.save_path='+path.join(root,'sessions'),'-d','display_errors=0',
      '-S','127.0.0.1:'+port,'-t',root,path.join(root,'router.php')],
    {env:{...env,VP3_PRICING_HTTP_ROLE:role,VP3_PRICING_HTTP_CURRENCY:currency},stdio:['ignore','ignore','pipe']});
    server.stderr.on('data',chunk=>{logs+=chunk;});servers.push(server);
    const base='http://127.0.0.1:'+port;
    for(let n=0;n<100;n++){
      try{if((await fetch(base+'/ready.txt')).ok)return base;}catch{}
      await new Promise(resolve=>setTimeout(resolve,30));
    }
    throw Error('The real PHP server did not start: '+logs.slice(-4000));
  }
  const reader=await start('reader');
  const writer=await start('writer');
  const euro=await start('writer','eur');
  const writerTwo=mysql?await start('writer'):null;
  const privatePattern=/private-(?:password|email|key|soul|config|trace|model|subscription|invoice|live)[^"<]*|password_hash|setting_value|saved_by|SQLSTATE|PDOException/i;
  async function request(input,expected=200,options={}){
    const {method='GET',user=2,base=reader,binding=true,csrf=true,headers={},route='/api/specialist-pricing-v1.php',rawBody,query={}}=options;
    const parameters=method==='GET'?input:query;
    const queryString=new URLSearchParams(parameters).toString();
    const requestHeaders={Accept:'application/json',...(user===null?{}:{Cookie:sessions[user].cookie}),
      ...(user!==null&&binding?{'X-VP3-Owner-Binding':sessions[user].binding}:{}),
      ...(method==='POST'?{'Content-Type':'application/json',...(user!==null&&csrf?{'X-CSRF-Token':sessions[user].csrf}:{})}:{}),...headers};
    const response=await fetch(base+route+(queryString?'?'+queryString:''),{method,headers:requestHeaders,redirect:'manual',
      ...(method==='POST'?{body:rawBody??JSON.stringify(input)}:{})});
    const text=await response.text();
    assert.ok((Array.isArray(expected)?expected:[expected]).includes(response.status),
      'Expected '+expected+', got '+response.status+': '+text+'\n'+logs.slice(-2400));
    assert.match(response.headers.get('content-type')??'',/application\/json/);
    assert.match(response.headers.get('cache-control')??'',/private/);
    assert.match(response.headers.get('cache-control')??'',/no-store/);
    assert.equal(response.headers.get('x-content-type-options'),'nosniff');
    assert.doesNotMatch(text,privatePattern);
    const value=JSON.parse(text);assert.equal(value.ok,response.status===200);
    if(response.status===200){
      assert.equal(value.protocol,'specialist_pricing_v1');
      assert.equal(value.ownerBinding,sessions[user].binding);
      assert.deepEqual(Object.keys(value).sort(),['ok','protocol','ownerBinding','package','plan','catalog','preview','preview_context','uses_package_draft'].sort());
      assert.deepEqual(Object.keys(value.plan).sort(),['saved','revision','currency','saved_at','assumptions'].sort());
      assert.match(value.plan.revision,/^[a-f0-9]{64}$/);assert.match(value.package.revision,/^[a-f0-9]{64}$/);
    }else assert.deepEqual(Object.keys(value).sort(),['ok','error','message'].sort());
    if(response.status===405)assert.equal(response.headers.get('allow'),'GET, POST');
    requests++;
    return {status:response.status,value};
  }
  const get=async(packageId=1,expected=200,options={})=>(await request({package_id:packageId},expected,options)).value;
  const post=async(input,expected=200,options={})=>(await request(input,expected,{method:'POST',...options})).value;
  const assumptions={included_compute_monthly:'10',shared_overhead_monthly:'2',
    extra_group_compute_monthly:{coding:'5',gmail:'3',marketing:'7',development:'999'},
    commercial_mode:'fixed_fee',commercial_rate_percent:null,fixed_fee_monthly:'4'};
  const zero={included_compute_monthly:'0',shared_overhead_monthly:'0',
    extra_group_compute_monthly:{coding:'0',gmail:'0',marketing:'0'},
    commercial_mode:'fixed_fee',commercial_rate_percent:null,fixed_fee_monthly:'0'};
  const preview=(values=assumptions,extra={})=>({action:'preview',package_id:1,assumptions:values,...extra});
  const save=(state,values=assumptions)=>({action:'save',package_id:state.package.id,assumptions:values,
    revision:state.plan.revision,package_revision:state.package.revision});
  function unchanged(before,label){assert.deepEqual(run('snapshot'),before,label);}
  function onlyPlans(before,after,ids){
    const prior={...before.tables},next={...after.tables};delete prior.settings;delete next.settings;
    assert.deepEqual(next,prior,'Planning must not change any package, entitlement, subscription, billing or accounting table.');
    const a={...before.settings},b={...after.settings};
    for(const id of ids){delete a[planKey(id)];delete b[planKey(id)];}
    assert.deepEqual(b,a,'Only the explicitly selected planning setting may change.');
    assert.deepEqual(after.due,before.due,'An overdue period must not refresh while planning.');
  }
  const initial=run('snapshot');assert.deepEqual(initial,setup.snapshot);
  let state=await get();
  assert.equal(state.package.id,1);assert.equal(state.package.extra_slot_limit,2);
  assert.equal(state.package.monthly_price_cents,2900);assert.equal(state.package.annual_price_cents,30000);
  assert.equal(state.plan.saved,false);assert.equal(state.plan.saved_at,null);
  assert.equal(state.plan.assumptions.included_compute_monthly,null);
  assert.equal(state.preview.status,'incomplete');assert.equal(state.preview.price.low_cents,null);
  assert.equal(state.catalog.filter(row=>row.id==='coding').length,1);
  assert.equal(state.catalog.some(row=>row.id==='app-suggestions'),false);
  assert.equal(state.catalog.find(row=>row.id==='development').admin_only,true);
  await get(1,200,{user:3});
  await get(1,200,{user:7});
  await get(1,401,{user:null});await get(1,403,{user:1});await get(1,401,{user:4});
  await get(1,403,{user:5});await get(1,403,{user:6});
  await get(1,403,{route:'/fixture-participant'});
  await get(1,409,{binding:false});await get(1,409,{headers:{'X-VP3-Owner-Binding':sessions[3].binding}});
  for(const method of ['PUT','PATCH','DELETE'])await request({package_id:1},405,{method});
  for(const input of [{},{package_id:'1',ownerBinding:sessions[2].binding},{package_id:'1',user:3},
    {'package_id[]':'1'},{package_id:'-1'},{package_id:'1.0'},{package_id:'01'},{package_id:'4294967296'}]){
    await request(input,422);
  }
  await get(999,404);await get('4294967295',404);
  const newPackage=await get(0);assert.equal(newPackage.plan.saved,false);assert.equal(newPackage.package.id,0);
  for(const id of [3,6]){
    const value=await get(id);assert.equal(value.preview.status,'unconfigured_package');
    assert.equal(value.package.slots_configured,false);assert.equal(value.package.extra_slot_limit,null);
  }
  assert.equal((await get(4)).preview.status,'unsupported_trial');
  for(const id of [2,7]){
    const value=await post(preview(zero,{package_id:id}));
    assert.equal(value.preview.status,'ready');assert.equal(value.preview.scope.modeled_slots,0);
    assert.equal(value.preview.price.low_cents,0);assert.equal(value.preview.price.high_cents,0);
  }
  let result=await post(preview());
  assert.equal(result.preview.status,'ready');assert.equal(result.preview.scope.modeled_slots,2);
  assert.deepEqual(result.preview.scope.excluded_groups,['development']);
  assert.equal(result.preview.cost.total_low_micros,20000000);assert.equal(result.preview.cost.total_high_micros,24000000);
  assert.equal(result.preview.price.low_cents,2400);assert.equal(result.preview.price.high_cents,2800);
  assert.equal(result.preview.comparison.annual_price_cents,30000);assert.equal(result.plan.saved,false);
  assert.equal(result.uses_package_draft,false);assert.deepEqual(result.plan,state.plan);
  for(const [mode,rate] of [['markup','25'],['margin','20']]){
    const value=await post(preview({...assumptions,commercial_mode:mode,commercial_rate_percent:rate,fixed_fee_monthly:null}));
    assert.equal(value.preview.price.low_cents,2500);assert.equal(value.preview.price.high_cents,3000);
  }
  result=await post(preview({...zero,included_compute_monthly:'0.000001'}));
  assert.equal(result.preview.price.low_cents,1);assert.equal(result.preview.price.high_cents,1);
  result=await post(preview({...assumptions,extra_group_compute_monthly:{coding:'5',gmail:'3'}}));
  assert.equal(result.preview.status,'incomplete');assert.equal(result.preview.price.high_cents,null);
  result=await post(preview(assumptions,{draft:{extra_slot_limit:'1',eligible_groups:['coding','gmail','development'],
    monthly_price_cents:'1999',annual_price_cents:0,is_trial:false}}));
  assert.equal(result.uses_package_draft,true);assert.equal(result.package.extra_slot_limit,2);
  assert.equal(result.package.monthly_price_cents,2900);assert.equal(result.preview_context.monthly_price_cents,1999);
  assert.equal(result.preview.price.low_cents,1900);assert.equal(result.preview.price.high_cents,2100);
  result=await post(preview(assumptions,{package_id:0,draft:{extra_slot_limit:'1',eligible_groups:['coding']}}));
  assert.equal(result.preview.status,'ready');assert.equal(result.preview.price.high_cents,2100);
  await post(save(newPackage),422,{base:writer});
  await post({...preview(),ownerBinding:sessions[2].binding,csrf_token:sessions[2].csrf},200,{binding:false,csrf:false});
  await post(preview(),409,{binding:false});await post(preview(),419,{csrf:false});
  await post({...preview(),ownerBinding:sessions[3].binding},409);
  await post({...preview(),csrf_token:sessions[3].csrf},419);
  await post({...preview(),ownerBinding:[]},409);await post({...preview(),csrf_token:[]},419);
  await post(preview(),415,{headers:{'Content-Type':'text/plain'}});
  await post(preview(),422,{query:{package_id:1}});
  for(const rawBody of ['[]','null','{bad json','{"padding":"'+'x'.repeat(17000)+'"}'])await post({},422,{rawBody});
  for(const fields of [{action:'apply'},{monthly_price_cents:1},{currency:'EUR'},{user:3},{setting_key:'private_api_key'},
    {package_id:1.5},{package_id:true},{package_id:[]}])await post({...preview(),...fields},422);
  for(const values of [{...assumptions,included_compute_monthly:1},{...assumptions,included_compute_monthly:-1},
    {...assumptions,included_compute_monthly:'1e3'},{...assumptions,included_compute_monthly:'-0.1'},
    {...assumptions,included_compute_monthly:'0.0000001'},{...assumptions,included_compute_monthly:'999999999999999999'},
    {...assumptions,commercial_mode:'margin',commercial_rate_percent:'100'},
    {...assumptions,commercial_rate_percent:'1.234'},
    {...assumptions,extra_group_compute_monthly:{'app-suggestions':'1'}},
    {...assumptions,extra_group_compute_monthly:{research:'1'}},{...assumptions,unknown:'1'}])await post(preview(values),422);
  for(const draft of [{currency:'EUR'},{extra_slot_limit:'-1'},{extra_slot_limit:'1.2'},
    {eligible_groups:['coding','coding']},{eligible_groups:['app-suggestions']},{is_trial:'false'},
    {monthly_price_cents:-1},{monthly_price_cents:'4294967296'},{annual_price_cents:1.5}])await post(preview(assumptions,{draft}),422);
  const euroState=await get(1,200,{base:euro});assert.equal(euroState.preview.status,'unsupported_currency');
  await post(save(euroState),422,{base:euro});
  unchanged(initial,'All actual GET/preview/invalid requests must leave every stored table and overdue period unchanged.');

  const firstState=state;
  state=await post(save(state),200,{base:writer});
  assert.equal(state.plan.saved,true);assert.match(state.plan.saved_at,/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}Z$/);
  assert.notEqual(state.plan.revision,firstState.plan.revision);assert.equal(state.package.revision,firstState.package.revision);
  assert.equal(state.plan.assumptions.included_compute_monthly,'10');
  let stored=run('snapshot');onlyPlans(initial,stored,[1]);
  const document=JSON.parse(stored.settings[planKey(1)]);
  assert.equal(document.saved_by,2);assert.equal(document.version,1);assert.equal(document.currency,'USD');
  assert.equal(document.assumptions.included_compute_monthly,'10');
  assert.deepEqual((await get()).plan,state.plan);
  result=await post(preview({...assumptions,included_compute_monthly:'77'}));
  assert.equal(result.preview.price.low_cents,9100);assert.equal(result.plan.assumptions.included_compute_monthly,'10');
  unchanged(stored,'Unsaved assumptions must not replace the stored plan.');
  await post(save(firstState),409,{base:writer});
  await post({...save(state),package_revision:'a'.repeat(64)},409,{base:writer});
  await post({...save(state),revision:null},422,{base:writer});
  await post({...save(state),draft:{monthly_price_cents:1}},422,{base:writer});
  await post({...save(state),monthly_price_cents:1},422,{base:writer});
  await post({...save(state),csrf_token:'wrong'},419,{base:writer});
  await post(save(state,{...assumptions,included_compute_monthly:'12'}),503);
  unchanged(stored,'Conflicts, rejected billing payloads and a SELECT-only save must not write anything.');
  const again=await post(save(state),200,{base:writer});assert.deepEqual(again.plan,state.plan);
  unchanged(stored,'An identical assumptions save retains the exact persisted record and revision.');
  state=await post(save(state,{included_compute_monthly:'',shared_overhead_monthly:'2',extra_group_compute_monthly:{gmail:null}}),200,{base:writer});
  assert.equal(state.preview.status,'incomplete');assert.equal(state.plan.assumptions.included_compute_monthly,null);
  assert.equal(state.plan.assumptions.extra_group_compute_monthly.gmail,null);
  onlyPlans(stored,run('snapshot'),[1]);
  state=await post(save(state,zero),200,{base:writer});assert.equal(state.preview.status,'ready');
  assert.equal(state.preview.price.high_cents,0);assert.equal(state.plan.assumptions.included_compute_monthly,'0');
  stored=run('snapshot');

  // Source changes, including a zero-slot policy, must invalidate only the draft
  // that was reviewed against the previous saved package context.
  for(const [change,restore] of [
    ['UPDATE subscription_packages SET monthly_price_cents=2901 WHERE id=1','UPDATE subscription_packages SET monthly_price_cents=2900 WHERE id=1'],
    ['UPDATE subscription_packages SET annual_price_cents=30001 WHERE id=1','UPDATE subscription_packages SET annual_price_cents=30000 WHERE id=1'],
    ['UPDATE subscription_packages SET is_trial=1 WHERE id=1','UPDATE subscription_packages SET is_trial=0 WHERE id=1'],
    ["UPDATE package_entitlements SET limit_value=0 WHERE package_id=1 AND capability_key='specialists.extra_slots'","UPDATE package_entitlements SET limit_value=2 WHERE package_id=1 AND capability_key='specialists.extra_slots'"],
    ["UPDATE package_entitlements SET is_enabled=0 WHERE package_id=1 AND capability_key='specialist.marketing.access'","UPDATE package_entitlements SET is_enabled=1 WHERE package_id=1 AND capability_key='specialist.marketing.access'"],
  ]){
    run('sql',change);const expected=run('snapshot');
    await post(save(state),409,{base:writer});unchanged(expected,'A source revision conflict must not save assumptions.');
    run('sql',restore);unchanged(stored,'Restoring the explicit fixture mutation restores all stored records.');
  }
  for(const corrupt of ['{not-json',JSON.stringify({...JSON.parse(stored.settings[planKey(1)]),unexpected:'private-key-canary'})]){
    run('sql','UPDATE settings SET setting_value='+quote(corrupt)+' WHERE setting_key='+quote(planKey(1)));
    const expected=run('snapshot');await get(1,503);await post(save(state),503,{base:writer});
    unchanged(expected,'Corrupt saved assumptions must never be treated as an empty draft or overwritten.');
    run('sql','UPDATE settings SET setting_value='+quote(stored.settings[planKey(1)])+' WHERE setting_key='+quote(planKey(1)));
  }
  run('sql','ALTER TABLE settings RENAME TO saved_settings');
  const missing=run('snapshot');await get(1,503);await post(preview(),503);unchanged(missing,'Missing settings storage cannot be repaired by a preview.');
  run('sql','ALTER TABLE saved_settings RENAME TO settings');unchanged(stored,'Storage fixture restoration preserves all records.');
  assert.equal((await get(5)).plan.saved,false,'Another package never inherits these pricing assumptions.');
  run('sql',"UPDATE users SET password_hash='rotated-before-request' WHERE id=8");
  await get(1,401,{user:8});
  run('sql',"UPDATE users SET password_hash='private-password-canary-8' WHERE id=8");
  sessions[8]=run('session','8');
  unchanged(stored,'Stale-session rejection must not change package or planning storage.');

  if(mysql){
    async function acquire(action,id){
      const proc=spawn(php,[fixture,action,...(id===undefined?[]:[String(id)])],{env,stdio:['pipe','pipe','pipe']});
      let output='',errors='';proc.stderr.on('data',chunk=>{errors+=chunk;});
      await new Promise((resolve,reject)=>{
        const timer=setTimeout(()=>reject(Error('Native lock admission failed: '+errors)),10000);
        proc.stdout.on('data',chunk=>{output+=chunk;if(output.includes('locked\n')){clearTimeout(timer);resolve();}});
        proc.once('exit',code=>{clearTimeout(timer);if(!output.includes('locked\n'))reject(Error('Native lock process exited '+code+': '+errors));});
      });
      return async()=>{
        if(proc.exitCode!==null)return;
        proc.stdin.end('x');await new Promise(resolve=>proc.once('exit',resolve));
        assert.equal(proc.exitCode,0,errors);
      };
    }
    function capture(promise){
      const result={done:false};
      result.promise=promise.then(value=>{result.value=value;result.done=true;},error=>{result.error=error;result.done=true;});
      return result;
    }
    async function finish(pending){
      await Promise.all(pending.map(item=>item.promise));
      for(const item of pending)if(item.error)throw item.error;
      return pending.map(item=>item.value);
    }
    async function waitBlocked(action,count=1,pending=[]){
      for(let n=0;n<160;n++){
        if(run(action)>=count)return;
        const early=pending.find(item=>item.done);
        if(early)throw early.error??Error('A request completed before its expected native lock wait.');
        await new Promise(resolve=>setTimeout(resolve,25));
      }
      throw Error('The real request did not reach its native lock wait: '+JSON.stringify(run('processes'))+'\n'+logs.slice(-3000));
    }
    // Two absent planning keys share the same index gap. Hold both writers in a
    // fixture-only BEFORE INSERT trigger after the real missing-record reads.
    // A default REPEATABLE READ save deadlocks here; the scoped save isolation
    // must allow these independent packages to be created without false conflict.
    const freshTwo=await get(2),freshFour=await get(4),missingBefore=run('snapshot');
    assert.equal(freshTwo.plan.saved,false);assert.equal(freshFour.plan.saved,false);
    const gate='pricing_insert_gate_'+env.VP3_PRICING_HTTP_DATABASE.slice(-12);
    run('sql',"CREATE TRIGGER pricing_insert_gate BEFORE INSERT ON settings FOR EACH ROW BEGIN "
      +"IF NEW.setting_key IN ('specialist_pricing_v1.package.2','specialist_pricing_v1.package.4') THEN "
      +'SET @pricing_gate_result=GET_LOCK('+quote(gate)+',20); DO RELEASE_LOCK('+quote(gate)+'); END IF; END');
    let release=await acquire('hold-insert-gate');
    const missingWriters=[capture(request(save(freshTwo,zero),[200,409],{method:'POST',base:writer,user:2})),
      capture(request(save(freshFour,assumptions),[200,409],{method:'POST',base:writerTwo,user:3}))];
    let missingOutcomes;
    try{
      try{await waitBlocked('blocked-insert-gate',2,missingWriters);}finally{await release();}
      missingOutcomes=await finish(missingWriters);
    }finally{await finish(missingWriters);run('sql','DROP TRIGGER IF EXISTS pricing_insert_gate');}
    assert.deepEqual(missingOutcomes.map(x=>x.status),[200,200],
      'Two different packages and actors must not deadlock on absent settings keys in the same index gap.');
    assert.equal((await get(2)).plan.saved,true);assert.equal((await get(4)).plan.saved,true);
    onlyPlans(missingBefore,run('snapshot'),[2,4]);nativeRaces++;

    // Both real PHP servers reach the same package lock before either is let
    // through, so this exercises a first-save race rather than two sequential saves.
    const empty=await get(5);const raceBefore=run('snapshot');
    release=await acquire('hold-package',5);
    const contenders=[capture(request(save(empty,{...assumptions,included_compute_monthly:'11'}),[200,409],{method:'POST',base:writer,user:2})),
      capture(request(save(empty,{...assumptions,included_compute_monthly:'12'}),[200,409],{method:'POST',base:writerTwo,user:3}))];
    try{await waitBlocked('blocked',2,contenders);}finally{await release();await finish(contenders);}
    const outcomes=await finish(contenders);
    assert.deepEqual(outcomes.map(x=>x.status).sort(),[200,409]);
    const winner=outcomes.find(x=>x.status===200).value;
    assert.deepEqual((await get(5)).plan,winner.plan);onlyPlans(raceBefore,run('snapshot'),[5]);nativeRaces++;

    // Independently edited existing packages have no shared planning revision.
    const first=await get(1),second=await get(5),parallelBefore=run('snapshot');
    const parallel=await Promise.all([
      post(save(first,{...assumptions,included_compute_monthly:'21'}),200,{base:writer,user:2}),
      post(save(second,{...assumptions,included_compute_monthly:'31'}),200,{base:writerTwo,user:3}),
    ]);
    assert.equal(parallel[0].plan.assumptions.included_compute_monthly,'21');
    assert.equal(parallel[1].plan.assumptions.included_compute_monthly,'31');
    onlyPlans(parallelBefore,run('snapshot'),[1,5]);nativeRaces++;

    const mutations=[
      [403,'UPDATE users SET is_active=0 WHERE id=2','UPDATE users SET is_active=1 WHERE id=2'],
      [403,"DELETE FROM role_permissions WHERE role='manager' AND permission_key='account.access'","INSERT INTO role_permissions VALUES('manager','account.access')"],
      [403,"DELETE FROM role_permissions WHERE role='manager' AND permission_key='users.manage'","INSERT INTO role_permissions VALUES('manager','users.manage')"],
      [401,"UPDATE users SET password_hash='rotated-during-request' WHERE id=2","UPDATE users SET password_hash='private-password-canary-2' WHERE id=2"],
    ];
    for(const [status,mutate,restore] of mutations){
      const current=await get(),before=run('snapshot');release=await acquire('hold-package',1);
      let changed=false,admissionError;const pending=capture(post(save(current,{...assumptions,included_compute_monthly:'99'}),status,{base:writer}));
      try{await waitBlocked('blocked',1,[pending]);run('sql',mutate);changed=true;}
      catch(error){admissionError=error;}
      finally{await release();}
      try{await finish([pending]);if(admissionError)throw admissionError;}finally{if(changed)run('sql',restore);}
      unchanged(before,'Revoked authority while waiting for the package lock cannot save assumptions.');nativeRaces++;
    }
    for(const [status,mutate,restore] of [...mutations,
      [409,'UPDATE subscription_packages SET monthly_price_cents=2901 WHERE id=1','UPDATE subscription_packages SET monthly_price_cents=2900 WHERE id=1']]){
      const before=run('snapshot');release=await acquire('hold-policy');
      let changed=false,admissionError;const pending=capture(post(preview(),status));
      try{await waitBlocked('blocked-reader',1,[pending]);run('sql',mutate);changed=true;}
      catch(error){admissionError=error;}
      finally{await release();}
      try{await finish([pending]);if(admissionError)throw admissionError;}finally{if(changed)run('sql',restore);}
      unchanged(before,'A preview snapshot cannot release data after authority or its source package changed.');nativeRaces++;
    }
  }
  assert.doesNotMatch(logs,/Fatal error|Warning:|SQLSTATE|Notification create failed|activity reconcile failed|command denied|attempt to write a readonly database/i,
    'Real pricing API bootstrap must not attempt incidental storage maintenance or expose warnings.');
  console.log('PASS specialist pricing HTTP '+(mysql?'MySQL':'SQLite')+': '+requests+' actual API requests, '+nativeRaces
    +' native concurrency/revocation cases; real auth/bootstrap, SELECT-only previews, settings-only saves and unchanged live billing.');
}catch(error){
  console.error('Pricing HTTP fixture failed after '+requests+' completed requests.\n'+logs.slice(-5000));
  throw error;
}finally{
  for(const server of servers){
    if(server.exitCode!==null)continue;
    server.kill('SIGTERM');await new Promise(resolve=>server.once('exit',resolve));
  }
  try{run('cleanup');}finally{await fs.rm(root,{recursive:true,force:true});}
}
