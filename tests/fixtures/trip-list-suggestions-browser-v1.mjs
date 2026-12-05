import {exerciseChecklistRecap} from './trip-checklist-recap-browser-v1.mjs';
import assert from 'node:assert/strict';
import {randomUUID} from 'node:crypto';

export async function exerciseTripListSuggestions({desktop,handset,db,site,owner,ownerAPI,data,device,list,place,page}){
  const sql=(code,...args)=>db("$pdo=new PDO('sqlite:'.$argv[1]);"+code,...args);
  db(`$pdo=new PDO('sqlite:'.$argv[1]);require $argv[2].'/includes/functions.php';require_once $argv[2].'/includes/agent-task-controls-v1.php';
    vp3_task_phone_shares_schema_v3($pdo);vp3_task_ft_schema_v4($pdo);`,site);
  const task=(action,fields,cid)=>desktop.request.post('/api/agent-task-controls-v1.php',{data:{action,csrf_token:owner.csrf,owner_key:'1',agent_id:0,conversation_id:cid,...fields}});
  const state=async()=>(await data(await desktop.request.get('/api/phone-tracking-v1.php?action=state',{headers:{'X-VP3-Working-Attention':owner.binding}}))).devices.find(d=>d.id===device.id);
  const cards=()=>Number(sql(`echo $pdo->query("SELECT COUNT(*) FROM vp3_phone_chat_turns_v1 WHERE map_link='placelist'")->fetchColumn();`));
  let share,epoch;
  async function start(dest){
    epoch=Math.floor(Date.now()/1000);
    share=(await data(await ownerAPI('owner_trip_start',{device_id:device.id,generation:device.generation,duration_minutes:15,
      latitude:33.471,longitude:-112.092,accuracy:3,fix_at:epoch-28,...dest&&{destination_place_id:dest}}))).owner_location.point.share_ref;
  }
  const end=async()=>data(await ownerAPI('owner_trip_end',{device_id:device.id,share_ref:share}));
  const fix=async(t,lat=33.451,lon=-112.092,base=epoch)=>data(await ownerAPI('owner_location_fix',{device_id:device.id,share_ref:share,latitude:lat,longitude:lon,accuracy:3,fix_at:base+t}));
  const choose=(offer,choice)=>task('trip_list_choice',{message_id:offer.message_id,choice},offer.conversation_id);
  const grants=(await data(await task('share_read',{id:list},8)));
  const phone=grants.devices.find(d=>d.id===device.id);
  await data(await task('share_save',{id:list,revision:grants.record.revision,request_id:randomUUID(),
    shares:[{device_id:device.id,fingerprint:phone.fingerprint,enabled:true,can_check:false,can_add:false,expected_revision:phone.revision}]},8));
  const holder=async(action,fields={})=>data(await handset.request.post('/api/phone-location-v1.php',{headers:{'X-VP3-Phone':'1'},data:{action,device_id:device.id,generation:device.generation,...fields}}));
  const sharedRef=(await holder('task_lists')).lists.find(r=>r.name==='Costco').ref;
  sql(`$pdo->prepare("INSERT INTO agent_task_list_settings_v4(owner_user_id,agent_scope_id,list_id,conversation_id,alerts,quiet_start,quiet_end) VALUES(1,0,?,8,1,'00:00','00:00')")->execute([$argv[2]]);
      $pdo->prepare('INSERT INTO agent_task_list_phone_prefs_v4 VALUES(?,1,1,1,?)')->execute([$argv[3],time()-5]);`,String(list),sharedRef);
  const pushTarget=()=>JSON.parse(db(`error_reporting(E_ALL & ~E_DEPRECATED);require $argv[2].'/includes/bootstrap.php';require_once $argv[2].'/includes/phone-tracking-chat-v1.php';
      require_once $argv[2].'/includes/phone-push-events-v1.php';$pdo=db();$d=vp3_phone_row_v1($pdo,1,$argv[3]);
      $n=$pdo->query('SELECT * FROM agent_place_list_phone_v1')->fetch(PDO::FETCH_ASSOC);
      echo json_encode(vp3_phone_push_source_target_v1($pdo,$d,['type'=>'shared_list','id'=>$n['notice_ref'],'revision'=>1,'grant_id'=>$n['share_ref'],'expires_epoch'=>time()+300],time()));`,site,device.id));
  const previous=cards();
  await start(place.id);
  let offer=(await state()).list_offer;assert.match(offer.heading,/destination is Costco/);
  assert.equal((await choose({...offer,conversation_id:10},'now')).status(),403);
  const context=await data(await desktop.request.post('/api/chat.php',{headers:{'X-VP3-Working-Attention':owner.binding},data:{action:'load',after_id:0,
    csrf_token:owner.csrf,conversation_id:offer.conversation_id,agent_context:{user_agent_id:0}}}));
  const msg=context.messages.find(m=>Number(m.id)===offer.message_id);
  assert.ok(msg);const ctx=JSON.parse(msg.context_json);
  await page.evaluate(({offer,ctx})=>{
    const node=document.createElement('section');node.id='trip-choice-test';document.body.append(node);
    window.VP3TaskChatActionsV1.bind(node,ctx,{scope:{owner:1,agent:0,cid:offer.conversation_id},messageId:offer.message_id,current:()=>true});
  },{offer,ctx});
  const panel=page.locator('#trip-choice-test');
  assert.equal(await panel.getByRole('button').count(),4);
  await panel.getByRole('button',{name:'Show now'}).click();await panel.getByText('Shown in Agent Chat.').waitFor();
  await data(await choose(offer,'now'));assert.equal(cards(),previous+1);
  const loaded=(await holder('task_lists')).lists.find(g=>g.name==='Costco');assert.ok(loaded.ready_epoch);assert.equal(loaded.can_check,false);
  assert.equal(pushTarget()?.shared_list_ref,sharedRef);
  sql(" $pdo->exec('UPDATE agent_task_list_phone_prefs_v4 SET enabled=0,revision=revision+1');");
  assert.equal(pushTarget(),null);
  assert.equal((await holder('task_list_read',{share_ref:loaded.ref})).list.can_check,false);
  const grantGone=await task('share_read',{id:list},8);
  const grant=(await data(grantGone)).devices.find(d=>d.id===device.id);
  assert.ok(grant.enabled);
  for(const [kind,id] of [['list',list],['task',1]])for(let attempt=0;attempt<2;attempt++)
    await data(await task('research_interest',{kind,id},offer.conversation_id));
  assert.equal(Number(sql("echo $pdo->query('SELECT COUNT(*) FROM agent_task_research_interest_v1')->fetchColumn();")),2);
  const summary=await data(await desktop.request.post('/api/chat.php',{headers:{'X-VP3-Working-Attention':owner.binding},data:{action:'send',message:'What research have I requested?',
    csrf_token:owner.csrf,conversation_id:offer.conversation_id,agent_context:{user_agent_id:0},idempotency_key:randomUUID(),input_mode:'text'}}));
  assert.match(summary.answer,/Costco/);assert.match(summary.answer,/mic check/);assert.match(summary.answer,/tools are pending/);
  await end();await start(place.id);offer=(await state()).list_offer;await data(await choose(offer,'arrival'));
  assert.equal(cards(),previous+1);
  await fix(-22);assert.equal(cards(),previous+1);await fix(0);assert.equal(cards(),previous+2);
  await end();await start(place.id);offer=(await state()).list_offer;
  const ownerPage=await desktop.newPage();
  await ownerPage.setViewportSize({width:390,height:844});
  await ownerPage.goto('/phone-tracking.php?profile=trip&device_id='+device.id);
  const inline=ownerPage.getByRole('region',{name:'Suggested list'});
  await inline.getByRole('button',{name:'Skip'}).click({timeout:10000});
  await inline.waitFor({state:'hidden',timeout:10000});await ownerPage.close();
  await data(await choose(offer,'skip'));
  await fix(-22);await fix(0);assert.ok(!(await state()).list_offer);assert.equal(cards(),previous+2);
  await end();await start();await fix(-22);assert.ok(!(await state()).list_offer);await fix(0);
  offer=(await state()).list_offer;assert.match(offer.heading,/stopped at Costco/);
  await data(await choose(offer,'always'));assert.equal(cards(),previous+3);
  assert.equal((await data(await task('place_list_read',{id:list},offer.conversation_id))).rule.frequency,'every');
  await end();await start(place.id);assert.ok(!(await state()).list_offer);await fix(-22);await fix(0);assert.equal(cards(),previous+4);
  await end();
  const rule=(await data(await task('place_list_read',{id:list},offer.conversation_id))).rule;
  await data(await task('place_list_remove',{id:list,rule_version:rule.version,request_id:randomUUID()},offer.conversation_id));
  const revoked=await data(await task('share_read',{id:list},8));
  const g=revoked.devices.find(d=>d.id===device.id);
  await data(await task('share_save',{id:list,revision:revoked.record.revision,request_id:randomUUID(),shares:[{device_id:device.id,
    fingerprint:g.fingerprint,enabled:false,can_check:false,can_add:false,expected_revision:g.revision}]},8));
  assert.equal((await holder('task_lists')).lists.some(r=>r.ref===sharedRef),false);
  await start();
  sql(`$stmt=$pdo->prepare("INSERT INTO vp3_phone_trip_stop_history_v1(stop_ref,trip_ref,owner_user_id,device_id,credential_hash,source_ref,name,latitude,longitude,added_epoch,outcome,parked_epoch)
    SELECT ?,trip_ref,owner_user_id,device_id,credential_hash,'waypoint','Costco North',33.432,-112.092,?,'planned',? FROM vp3_phone_owner_trips_v1 WHERE device_id=?");
    $stmt->execute([bin2hex(random_bytes(16)),time()-29,time()-24,$argv[2]]);`,device.id);
  await fix(-22,33.432);await fix(0,33.432);
  assert.match((await state()).list_offer.heading,/stopped at Costco North/);
  await end();
  await start();await fix(-22);await fix(0,33.456);assert.ok(!(await state()).list_offer);await end();
  await data(await ownerAPI('save_destination',{name:'Adjacent venue',latitude:33.45104,longitude:-112.092,favorite:false}));
  await start();await fix(-22);await fix(0);assert.ok(!(await state()).list_offer);await end();
  const groceries=Number(sql(`$pdo->prepare("INSERT INTO agent_task_lists_v1(owner_user_id,agent_scope_id,name,name_key,created_at) VALUES(1,0,'Groceries','groceries',CURRENT_TIMESTAMP)")->execute();
    echo $id=$pdo->lastInsertId();$pdo->prepare("INSERT INTO agent_task_list_items_v1 VALUES(?,1,'test',CURRENT_TIMESTAMP)")->execute([$id]);`));
  const market=(await data(await ownerAPI('save_destination',{name:"Fry's Food & Drug",latitude:33.51,longitude:-112.01,favorite:false}))).place;
  await start(market.id);assert.match((await state()).list_offer.heading,/Groceries has 1 unchecked item/);await end();
  sql(" $pdo->prepare('DELETE FROM agent_task_list_items_v1 WHERE list_id=?')->execute([$argv[2]]);",String(groceries));
  await start(market.id);assert.ok(!(await state()).list_offer);await end();
  await exerciseChecklistRecap({task,holder,desktop,handset,page,ownerAPI,data,owner,device,state,choose,start,fix,end,sql});
  console.log('PASS destination and confirmed-stop suggestions, all four choices, companion authorization, idempotent research interest and repeat visits.');
}
