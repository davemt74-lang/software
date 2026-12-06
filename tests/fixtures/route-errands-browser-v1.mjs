import {exerciseItemPlaces} from './item-places-browser-v1.mjs';
import assert from 'node:assert/strict';
import {randomUUID} from 'node:crypto';

export async function exerciseRouteErrands({desktop,handset,unrelated,db,site,owner,ownerAPI,phoneAPI,data,device,destination,stopDurations}){
  const place=(await data(await ownerAPI('save_destination',{name:'Cable counter',latitude:33.45,longitude:-112.04,favorite:false}))).place;
  const sql=(code,...args)=>db("$pdo=new PDO('sqlite:'.$argv[1]);"+code,...args);
  const list=Number(db(`$pdo=new PDO('sqlite:'.$argv[1]);require $argv[2].'/includes/functions.php';
    require_once $argv[2].'/includes/agent-task-controls-v1.php';
    reminder_schema_v1($pdo);vp3_task_controls_schema_v1($pdo);vp3_task_place_list_schema_v1($pdo);
    vp3_task_phone_shares_schema_v3($pdo);vp3_task_ft_schema_v4($pdo);
    $list=vp3_task_list_create_v1($pdo,['id'=>1],['kind'=>'system'],'Cable errands');
    $pdo->prepare('INSERT INTO agent_task_list_items_v1 VALUES(?,?,?,CURRENT_TIMESTAMP)')->execute([$list['id'],9,'return']);
    echo $list['id'];`,site));
  const task=(action,fields)=>desktop.request.post('/api/agent-task-controls-v1.php',{data:{action,csrf_token:owner.csrf,owner_key:'1',agent_id:0,conversation_id:8,...fields}});
  const grants=await data(await task('share_read',{id:list}));
  const grant=grants.devices.find(d=>d.id===device.id);
  await data(await task('share_save',{id:list,revision:grants.record.revision,request_id:randomUUID(),shares:[
    {device_id:device.id,fingerprint:grant.fingerprint,enabled:true,can_check:false,can_add:false,expected_revision:grant.revision}]}));
  await data(await task('place_list_save',{id:list,source_key:'saved:'+place.id,device_id:device.id,frequency:'next',rule_version:'',request_id:randomUUID()}));
  const epoch=Math.floor(Date.now()/1000);
  const loc=(await data(await ownerAPI('owner_trip_start',{device_id:device.id,generation:device.generation,duration_minutes:30,
    latitude:33.45,longitude:-112.16,accuracy:3,fix_at:epoch-4,destination_place_id:destination.id,route_eta:true}))).owner_location;
  const keys={device_id:device.id,trip_ref:loc.trip.current.trip_ref};
  const holderList=async()=> (await data(await phoneAPI(handset,'task_lists',{device_id:device.id,generation:device.generation}))).lists.find(l=>l.name==='Cable errands');
  const stop=async()=> (await data(await phoneAPI(handset,'status'))).device.owner_location.trip.current.stop_plan.stop;
  const quoted=(await data(await ownerAPI('route_errands',keys))).errands;
  const attachment=await data(await task('place_list_read',{id:list}));
  await data(await task('place_list_remove',{id:list,rule_version:attachment.rule.version,request_id:randomUUID()}));
  assert.equal((await ownerAPI('owner_trip_stop_preview',{...quoted.fields,source_kind:'errand',source_id:quoted.options.find(o=>o.name==='Cable counter').id})).status(),409);
  // A return reminder can identify the stop even after the whole-list attachment is removed.
  sql(`$pdo->prepare('INSERT INTO agent_trip_checklist_returns_v1(device_id,credential_hash,source_key,list_id,task_id,conversation_id,checklist_id)
    SELECT id,token_hash,?,?,9,8,41 FROM vp3_phone_devices_v1 WHERE id=?')->execute([$argv[2],$argv[3],$argv[4]]);`,
    'saved:'+place.id,String(list),device.id);
  const chat=await data(await desktop.request.post('/api/chat.php',{headers:{'X-VP3-Working-Attention':owner.binding},data:{action:'send',
    message:'Find errands on my route',csrf_token:owner.csrf,conversation_id:8,agent_context:{user_agent_id:0},idempotency_key:randomUUID(),input_mode:'text'}}));
  const model=chat.task_context?.route_errands;
  assert.ok(model?.options?.length,JSON.stringify(chat).slice(0,1500));assert.match(chat.answer,/Cable counter/);
  assert.equal(model.options[0].detour_seconds,180);assert.match(model.options[0].reason,/return the XLR cables/);
  assert.equal(Boolean(await stop()),false);assert.ok(!(await holderList()).ready_epoch);
  assert.equal((await phoneAPI(unrelated,'route_errands',keys)).status(),422);
  const page=await desktop.newPage();page.setDefaultTimeout(12000);
  try{
    await page.goto('/health.txt');
    await page.evaluate(({csrf,binding})=>{window.VP3_ORB_CONFIG={taskControlsEndpoint:'/api/agent-task-controls-v1.php',csrf,workingAttentionBinding:binding};},owner);
    for(const url of ['task-workspace-v1.js','phone-stop-voice-review-v1.js','phone-route-errands-v1.js','task-chat-actions-v1.js'])await page.addScriptTag({url:'/'+url});
    await page.evaluate(ctx=>window.VP3TaskChatActionsV1.bind(document.body,ctx,{current:()=>true}),chat);
    await page.getByRole('button',{name:'Review errands'}).click();
    await page.getByRole('button',{name:'Keep going'}).click();assert.ok(!await stop());
    await page.setViewportSize({width:390,height:844});
    await page.goto('/phone-tracking.php?profile=trip&device_id='+device.id);
    const ui=page.locator('#phone-drive-discovery section');
    await ui.getByRole('button',{name:'Find errands on my route'}).click();
    await ui.getByText(/Cable counter is .*adds 3 minutes/).waitFor();
    stopDurations.set(-112.04,1200);
    const say=async words=>{await page.waitForFunction(()=>typeof window.replyToStopReview==='function');await page.evaluate(value=>window.replyToStopReview(value),words);};
    await say('Add it');await ui.getByText(/detour changed.*4 minutes/i).waitFor();assert.ok(!await stop());
    await say('Add it');await page.waitForFunction(()=>window.stopReviewSpeech.some(s=>s.includes('Cable counter added')));
    const waypoint=await stop();assert.equal(waypoint.name,'Cable counter');assert.ok(!('errand' in waypoint));
    assert.ok(!(await holderList()).ready_epoch);
    await page.close(); // Stop the owner page's GPS publisher before submitting simulated arrival fixes.
    for(const delay of [0,10500,10500]){
      if(delay)await new Promise(resolve=>setTimeout(resolve,delay));
      await data(await ownerAPI('owner_location_fix',{device_id:device.id,share_ref:loc.point.share_ref,
        latitude:33.45,longitude:-112.04,accuracy:3,fix_at:Math.floor(Date.now()/1000)}));
    }
    const delivered=await holderList();assert.ok(delivered.ready_epoch);assert.equal(delivered.can_check,false);
    assert.equal(Number(sql('echo $pdo->query("SELECT delivered FROM agent_trip_checklist_returns_v1 WHERE list_id=".(int)$argv[2])->fetchColumn();',String(list))),1);
    assert.equal(Number(sql('echo $pdo->query("SELECT count(*) FROM agent_trip_checklist_visits_v1 WHERE list_id=".(int)$argv[2]." AND arrived=1")->fetchColumn();',String(list))),1);
    const other=(await data(await phoneAPI(unrelated,'status'))).device;
    const otherLists=await data(await phoneAPI(unrelated,'task_lists',{device_id:other.id,generation:other.generation}));
    assert.ok(!otherLists.lists.some(l=>l.name==='Cable errands'));
  }finally{stopDurations.delete(-112.04);if(!page.isClosed())await page.close();}
  await data(await ownerAPI('owner_trip_end',{device_id:device.id,share_ref:loc.point.share_ref}));
  await exerciseItemPlaces({desktop,handset,unrelated,db,site,owner,ownerAPI,phoneAPI,data,device,destination});
}
