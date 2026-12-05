import assert from 'node:assert/strict';
import {randomUUID} from 'node:crypto';

export async function exerciseChecklistRecap({task,holder,desktop,handset,page,ownerAPI,data,owner,device,state,choose,start,fix,end,sql}){
  const save=async(kind,title,fields={})=>(await data(await task('save',{kind,title,request_id:randomUUID(),...fields},8))).record;
  const list=await save('list','Corner Market');
  const items=[];
  for(const title of ['Milk','Eggs','Batteries','Coffee']){
    const id=Number(sql(`$pdo->prepare("INSERT INTO agent_memory_items(user_id,subject,memory_text,memory_hash,memory_type,is_active,metadata_json,last_seen_at)
      VALUES(1,?,?,?,'task',1,'{}',CURRENT_TIMESTAMP)")->execute([$argv[2],$argv[2],hash('sha256',$argv[2])]);
      echo $id=$pdo->lastInsertId();$pdo->prepare('INSERT INTO agent_task_list_items_v1 VALUES(?,?,?,CURRENT_TIMESTAMP)')->execute([$argv[3],$id,$argv[2]]);`,title,String(list.id)));
    items.push({id});
  }
  const place=(await data(await ownerAPI('save_destination',{name:'Corner Market',latitude:33.53,longitude:-112.092,favorite:true}))).place;
  const shares=await data(await task('share_read',{id:list.id},8));
  const phone=shares.devices.find(row=>row.id===device.id);
  await data(await task('share_save',{id:list.id,revision:shares.record.revision,request_id:randomUUID(),shares:[
    {device_id:device.id,fingerprint:phone.fingerprint,enabled:true,can_check:true,can_add:false,expected_revision:phone.revision}]},8));
  const ref=(await holder('task_lists')).lists.find(r=>r.name===list.title).ref;
  async function phoneCheck(id){
    const {list:shared}=await holder('task_list_read',{share_ref:ref});
    const row=shared.items.find(r=>r.id===id);
    await holder('task_list_check',{share_ref:ref,task_id:id,task_revision:row.revision,done:true,share_revision:shared.share_revision,request_id:randomUUID()});
  }
  const observed=()=>Number(sql(`echo $pdo->query("SELECT count(*) FROM vp3_phone_chat_turns_v1 WHERE map_link='listrecap'")->fetchColumn();`));
  const before=observed();
  // Start the simulated GPS sequence after UI setup so the first sample remains fresh on a busy runner.
  const gpsSequence=()=>{
    const base=Math.floor(Date.now()/1000);
    return (delta,latitude)=>fix(delta,latitude,-112.092,base);
  };
  await start(place.id);
  let offer=(await state()).list_offer;await data(await choose(offer,'now'));
  await fix(-14,33.48);await fix(-4,33.49);await end();
  assert.equal(observed(),before,'showing before arrival must not generate a recap on a drive-by');

  await start(place.id);
  offer=(await state()).list_offer;
  const cid=offer.conversation_id;
  const shown=await data(await choose(offer,'now'));
  const mid=Number(new URL(shown.checklist_url,'https://example.org').searchParams.get('message_id'));
  // Simulate a checklist already shown on a trip that spans the database upgrade.
  sql("$pdo->prepare('DELETE FROM agent_trip_checklist_visits_v1 WHERE checklist_id=?')->execute([$argv[2]]);",String(mid));
  const milk=(await data(await task('place_list_items',{message_id:mid},cid))).items.find(i=>i.id===items[0].id);
  await data(await task('place_list_check',{message_id:mid,task_id:milk.id,task_revision:milk.revision,request_id:randomUUID()},cid));
  await phoneCheck(items[1].id);
  let point=gpsSequence();
  await point(-25,33.53);await point(-5,33.53);
  assert.equal(Number(sql("$q=$pdo->prepare('SELECT arrived FROM agent_trip_checklist_visits_v1 WHERE checklist_id=?');$q->execute([$argv[2]]);echo $q->fetchColumn();",String(mid))),1,'restored checklist must register the GPS-confirmed visit');
  await point(-4,33.54);assert.equal(observed(),before);
  await point(4,33.55);assert.equal(observed(),before+1);
  await point(4,33.55);assert.equal(observed(),before+1);
  await end();
  async function history(){
    const trips=[];let cursor='';
    do{
      const query=new URLSearchParams({action:'trip_history',device_id:device.id,...cursor&&{before:cursor}});
      const result=await data(await desktop.request.get('/api/phone-tracking-v1.php?'+query,{headers:{'X-VP3-Working-Attention':owner.binding}}));
      trips.push(...result.trip_history.items);cursor=result.trip_history.next;
    }while(cursor);
    return trips;
  }
  const trips=await history();
  const recap=trips.flatMap(trip=>trip.checklists??[]).find(card=>card.heading.startsWith('Corner Market'));
  assert.match(recap.heading,/2 of 4/);assert.ok(recap.url);
  await page.setViewportSize({width:390,height:844});
  await page.addScriptTag({url:'/phone-trip-history-v1.js'});
  await page.evaluate(({trips,device})=>{
    const host=document.createElement('details');host.id='recap-history';document.body.append(host);
    const view=window.VP3PhoneTripHistoryV1({host,load:async()=>({items:trips,next:null})});
    view.bind(device,true,true);host.open=true;
  },{trips,device:device.id});
  const tripPanel=page.locator('#recap-history details').filter({has:page.getByText(recap.heading,{exact:true})}).first();
  await tripPanel.locator('summary').click();
  assert.equal(await tripPanel.getByRole('link',{name:'Review remaining items'}).getAttribute('href'),recap.url);
  const recapId=Number(new URL(recap.url,'https://example.org').searchParams.get('message_id'));
  const phoneHistory=await data(await handset.request.post('/api/phone-location-v1.php',{headers:{'X-VP3-Phone':'1'},data:{action:'trip_history'}}));
  assert.ok(!phoneHistory.trip_history.items.some(trip=>trip.checklists));
  const ctx=await data(await desktop.request.post('/api/chat.php',{headers:{'X-VP3-Working-Attention':owner.binding},data:{action:'load',after_id:0,
    csrf_token:owner.csrf,conversation_id:cid,agent_context:{user_agent_id:0}}}));
  const record=ctx.messages.find(m=>Number(m.id)===recapId);assert.match(record.message,/2 of 4/);
  await page.evaluate(({context,cid,mid})=>{
    const host=document.createElement('section');host.id='departure-card';document.body.append(host);
    window.VP3TaskChatActionsV1.bind(host,context,{scope:{owner:1,agent:0,cid},messageId:mid,current:()=>true});
  },{context:JSON.parse(record.context_json),cid,mid:recapId});
  const panel=page.locator('#departure-card');
  const battery=panel.getByRole('group',{name:'Batteries',exact:true});
  await battery.getByRole('button',{name:'Remind me next visit'}).click();
  await panel.getByText('Reminder set for your next visit.').waitFor();
  await battery.getByRole('textbox').fill('Which rechargeable batteries fit my charger?');
  await battery.getByRole('button',{name:'Request research'}).click();
  await panel.getByText('Research request saved.').waitFor();
  const ask=await data(await desktop.request.post('/api/chat.php',{headers:{'X-VP3-Working-Attention':owner.binding},data:{action:'send',message:'What research have I requested?',
    csrf_token:owner.csrf,conversation_id:cid,agent_context:{user_agent_id:0},idempotency_key:randomUUID(),input_mode:'text'}}));
  assert.match(ask.answer,/Which rechargeable batteries fit my charger/);
  await panel.getByRole('group',{name:'Coffee',exact:true}).getByRole('button',{name:'Mark done'}).click();
  await panel.getByText('Marked done on your list.').waitFor();
  assert.equal((await data(await task('read',{kind:'task',id:items[3].id},cid))).record.status,'completed');
  assert.equal((await task('recap_item',{message_id:recapId,choice:'remind',task_id:milk.id},cid)).status(),409);
  assert.ok([403,404].includes((await task('recap_read',{message_id:recapId},cid===8?10:8)).status()));
  assert.ok((await history()).some(trip=>trip.checklists?.some(c=>c.heading===recap.heading)));
  const reminders=()=>Number(sql(`echo $pdo->query("SELECT count(*) FROM vp3_phone_chat_turns_v1 WHERE map_link='placealert' AND answer LIKE '%Batteries%'")->fetchColumn();`));
  const original=reminders();
  await start(place.id);
  offer=(await state()).list_offer;await data(await choose(offer,'arrival'));
  point=gpsSequence();
  await point(-25,33.53);assert.equal(reminders(),original);
  await point(-5,33.53);await point(-5,33.53);assert.equal(reminders(),original+1);
  await phoneCheck(items[2].id);
  await point(-4,33.54);await point(4,33.55);await end();assert.equal(observed(),before+1);
  assert.ok((await history()).some(trip=>trip.checklists?.some(c=>c.heading.includes('1 of 1')&&c.url===null)));
  console.log('PASS verified departure, owner and companion check-offs, frozen history, private actions, next-visit delivery, research question and quiet completion.');
}
