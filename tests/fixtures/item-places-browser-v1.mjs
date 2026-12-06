import assert from 'node:assert/strict';
import {randomUUID} from 'node:crypto';

export async function exerciseItemPlaces({desktop,handset,unrelated,db,site,owner,ownerAPI,phoneAPI,data,device,destination}){
  const [near,far]=await Promise.all([['Corner supply',-112.09],['East supply',-112.04]].map(async([name,longitude])=>
    (await data(await ownerAPI('save_destination',{name,latitude:33.45,longitude,favorite:false}))).place));
  const [list,item,others]=JSON.parse(db(`$pdo=new PDO('sqlite:'.$argv[1]);require $argv[2].'/includes/functions.php';
    require_once $argv[2].'/includes/agent-task-controls-v1.php';reminder_schema_v1($pdo);vp3_task_controls_schema_v1($pdo);
    vp3_task_place_list_schema_v1($pdo);vp3_task_phone_shares_schema_v3($pdo);vp3_task_ft_schema_v4($pdo);
    $l=vp3_task_list_create_v1($pdo,['id'=>1],['kind'=>'system'],'Weekend errands')['id'];
    $add=$pdo->prepare("INSERT INTO agent_memory_items(user_id,subject,memory_text,memory_hash,memory_type,is_active,metadata_json,last_seen_at)
      VALUES(1,?,?,?,'task',1,'{}',CURRENT_TIMESTAMP)");
    $other=[];
    for($i=0;$i<=52;$i++){$title=$i===52?'Buy rechargeable batteries':'Other errand '.$i;
      $add->execute([$title,$title,hash('sha256',$title)]);$id=(int)$pdo->lastInsertId();if($i<52)$other[]=$id;}
    $pdo->prepare("INSERT INTO agent_task_list_items_v1 VALUES(?,?,?,CURRENT_TIMESTAMP)")->execute([$l,$id,'battery']);
    echo json_encode([$l,$id,$other]);`,site));
  const task=(action,fields,cid=8)=>desktop.request.post('/api/agent-task-controls-v1.php',{data:{action,csrf_token:owner.csrf,owner_key:'1',agent_id:0,conversation_id:cid,...fields}});
  const ids={id:item,list_id:list};
  const read=async()=> (await data(await task('item_places_read',ids))).selections[device.id];
  const previous=await read();
  const page=await desktop.newPage();
  try{
    await page.setViewportSize({width:390,height:844});await page.goto('/health.txt');
    await page.evaluate(csrf=>{document.body.replaceChildren(document.createElement('main'));window.VP3_ORB_CONFIG={csrf,taskControlsEndpoint:'/api/agent-task-controls-v1.php'};},owner.csrf);
    await page.addScriptTag({url:'/task-workspace-v1.js'});
    await page.evaluate(()=>Boolean(window.VP3TaskWorkspaceV1.mount({host:document.querySelector('main'),scope:{owner:1,agent:0,cid:8},current:()=>true})));
    await page.getByRole('button',{name:'Lists',exact:true}).click();
    await page.locator('article').filter({has:page.getByText('Weekend errands',{exact:true})}).getByRole('button',{name:'Open list'}).click();
    await page.getByRole('button',{name:'Add places',exact:true}).click();
    await page.getByLabel('Trip connection').selectOption(device.id);
    await page.getByLabel('Corner supply',{exact:true}).check();await page.getByLabel('East supply',{exact:true}).check();
    await page.getByRole('button',{name:'Save places'}).click();
    await page.getByText('Item places saved.',{exact:true}).waitFor();
    await page.evaluate(csrf=>{window.VP3_TASK_NOTES_V1={csrf,userId:1,agentId:0,endpoint:'/api/task-notes-v1.php'};},owner.csrf);
    await page.addScriptTag({url:'/chat-task-notes-v1.js'});
    await page.addScriptTag({url:'/task-chat-actions-v1.js'});
    await page.evaluate(id=>{
      const message=document.createElement('article');message.id='list-answer';document.body.append(message);
      window.VP3TaskChatActionsV1.bind(message,{tool_receipt:{capability:'tasks.lists',operation:'claim_status',status:'read_complete',record_id:id}},{current:()=>true});
    },list);
    const noteLoaded=page.waitForResponse(r=>r.url().endsWith('/api/task-notes-v1.php'));
    await page.locator('#list-answer').getByRole('button',{name:'Open list'}).click();
    const opened=await noteLoaded;
    assert.equal(opened.status(),200,await opened.text());
    await page.getByRole('region',{name:'Weekend errands'}).waitFor();
  }finally{await page.close();}
  const keys=[near,far].map(p=>'saved:'+p.id).sort();
  assert.deepEqual((await read()).keys,keys);
  const save=(source_keys,rule_version)=>task('item_places_save',{...ids,device_id:device.id,source_keys,rule_version,request_id:randomUUID()});
  assert.equal((await save([],previous.revision)).status(),409);
  assert.equal((await task('item_places_read',ids,10)).status(),403);
  db(`$pdo=new PDO('sqlite:'.$argv[1]);$q=$pdo->prepare("INSERT INTO agent_task_list_items_v1 VALUES(?,?,?,CURRENT_TIMESTAMP)");
    foreach(json_decode($argv[3]) as $id)$q->execute([$argv[2],$id,'other'.$id]);`,String(list),JSON.stringify(others));
  const grants=await data(await task('share_read',{id:list}));
  const grant=grants.devices.find(d=>d.id===device.id);
  await data(await task('share_save',{id:list,revision:grants.record.revision,request_id:randomUUID(),shares:[
    {device_id:device.id,fingerprint:grant.fingerprint,enabled:true,can_check:true,can_add:false,expected_revision:grant.revision}]}));
  const holder=async(action,fields={})=>data(await phoneAPI(handset,action,{device_id:device.id,generation:device.generation,...fields}));
  const shared=(await holder('task_lists')).lists.find(l=>l.name==='Weekend errands');
  const checklist=async(cursor=0)=>(await holder('task_list_read',{share_ref:shared.ref,cursor})).list;
  assert.ok(!(await checklist()).items.some(r=>r.id===item));
  const loc=(await data(await ownerAPI('owner_trip_start',{device_id:device.id,generation:device.generation,duration_minutes:30,
    latitude:33.45,longitude:-112.16,accuracy:3,fix_at:Math.floor(Date.now()/1000)-4,destination_place_id:destination.id,route_eta:true}))).owner_location;
  const trip={device_id:device.id,trip_ref:loc.trip.current.trip_ref};
  const options=async()=>(await data(await ownerAPI('route_errands',trip))).errands;
  const found=await options();assert.deepEqual(found.options.filter(o=>o.reason.includes('Buy rechargeable batteries')).map(o=>o.name),['Corner supply','East supply']);
  const first=found.options.find(o=>o.name==='Corner supply');
  const estimate=(await data(await ownerAPI('owner_trip_stop_preview',{...found.fields,source_kind:'errand',source_id:first.id}))).stop_preview;
  await data(await ownerAPI('owner_trip_stop_set',{...found.fields,preview_ref:estimate.ref}));
  assert.ok(!(await checklist()).items.some(r=>r.matches_arrival));
  for(const delay of [0,10500,10500]){
    if(delay)await new Promise(r=>setTimeout(r,delay));
    await data(await ownerAPI('owner_location_fix',{device_id:device.id,share_ref:loc.point.share_ref,latitude:33.45,longitude:-112.09,accuracy:3,fix_at:Math.floor(Date.now()/1000)}));
  }
  const top=await checklist();assert.equal(top.items[0].id,item);assert.equal(top.items[0].matches_arrival,true);
  const companion=await handset.newPage();
  try{
    await companion.goto('/phone-location.php');
    await companion.getByRole('tab',{name:'Lists',exact:true}).click();
    const panel=companion.locator('#phone-shared-task-lists');
    await panel.getByRole('button',{name:'Open Weekend errands',exact:true}).click();
    const firstRow=panel.locator('article').first();await firstRow.getByText('For this stop',{exact:true}).waitFor();
    assert.equal(await firstRow.getAttribute('data-shared-task'),String(item));
    await panel.getByRole('button',{name:'Load more list items'}).click();
    await panel.getByText('Other errand 51',{exact:true}).waitFor();
    assert.equal(await panel.locator('[data-shared-task]').count(),53);
    await panel.getByRole('button',{name:'My items',exact:true}).click();
    await panel.getByText('You have no open items on this list.').waitFor();
    await panel.getByRole('button',{name:'Available',exact:true}).click();
    await firstRow.getByText('For this stop',{exact:true}).waitFor();
    assert.equal(await firstRow.getAttribute('data-shared-task'),String(item));
    await companion.reload();
    await companion.getByRole('tab',{name:'Lists',exact:true}).click();
    await panel.getByRole('heading',{name:'Weekend errands'}).waitFor();
    await firstRow.getByText('For this stop',{exact:true}).waitFor();
  }finally{await companion.close();}
  const second=await checklist(top.next_cursor);
  assert.deepEqual([...top.items,...second.items].map(r=>r.id),[item,...others]);
  const other=(await data(await phoneAPI(unrelated,'status'))).device;
  assert.equal((await phoneAPI(unrelated,'task_list_read',{device_id:other.id,generation:other.generation,share_ref:shared.ref})).status(),404);
  const done=await holder('task_list_check',{share_ref:shared.ref,share_revision:top.share_revision,task_id:item,task_revision:top.items[0].revision,done:true,request_id:randomUUID()});
  assert.ok(!done.list.items.some(r=>r.matches_arrival));
  await data(await ownerAPI('owner_trip_end',{device_id:device.id,share_ref:loc.point.share_ref}));
  const next=(await data(await ownerAPI('owner_trip_start',{device_id:device.id,generation:device.generation,duration_minutes:30,
    latitude:33.45,longitude:-112.16,accuracy:3,fix_at:Math.floor(Date.now()/1000),destination_place_id:destination.id,route_eta:true}))).owner_location;
  const fresh=(await data(await ownerAPI('route_errands',{device_id:device.id,trip_ref:next.trip.current.trip_ref}))).errands;
  assert.ok(!fresh.options.some(o=>o.reason.includes('Buy rechargeable batteries')));
  await data(await save([], (await read()).revision));assert.deepEqual((await read()).keys,[]);
  await data(await ownerAPI('owner_trip_end',{device_id:device.id,share_ref:next.point.share_ref}));
  console.log('PASS item place editing, both road detours, matched-first companion pagination, credential isolation and completion at all locations.');
}
