import {exerciseTripListSuggestions} from './trip-list-suggestions-browser-v1.mjs';
import assert from 'node:assert/strict';
import {randomUUID} from 'node:crypto';

export async function exercisePlaceLists({desktop,db,site,owner,ownerAPI,data,device,cid,chatRead,stopRef,handset}){
  const id=Number(db(`$pdo=new PDO('sqlite:'.$argv[1]);require $argv[2].'/includes/functions.php';
    require_once $argv[2].'/includes/agent-task-controls-v1.php';
    reminder_schema_v1($pdo);vp3_task_controls_schema_v1($pdo);vp3_task_place_list_schema_v1($pdo);
    $list=vp3_task_list_create_v1($pdo,['id'=>1],['kind'=>'system'],'Costco');
    $insert=$pdo->prepare('INSERT INTO agent_task_list_items_v1 VALUES(?,?,?,CURRENT_TIMESTAMP)');
    foreach([2,4] as $task)$insert->execute([$list['id'],$task,(string)$task]);echo $list['id'];`,site));
  const saved=(await data(await ownerAPI('save_destination',{name:'Costco',latitude:33.451,longitude:-112.092,favorite:true}))).place;
  const task=(action,fields={})=>desktop.request.post('/api/agent-task-controls-v1.php',{
    data:{action,csrf_token:owner.csrf,owner_key:'1',agent_id:0,conversation_id:cid,...fields}
  });
  const rule=async()=>(await data(await task('place_list_read',{id}))).rule;
  const cards=async()=>(await chatRead('load')).messages.filter(m=>m.message==='Location Specialist · Costco at Costco');
  const ask=message=>chatRead('send',{message,idempotency_key:randomUUID(),input_mode:'text'});
  const page=await desktop.newPage();
  await page.goto('/health.txt');
  await page.evaluate(csrf=>{
    document.body.replaceChildren(document.createElement('main'));
    window.VP3_ORB_CONFIG={taskControlsEndpoint:'/api/agent-task-controls-v1.php',csrf};
  },owner.csrf);
  for(const url of ['/task-workspace-v1.js','/task-chat-actions-v1.js'])await page.addScriptTag({url});
  await page.evaluate(cid=>window.VP3TaskWorkspaceV1.mount({host:document.querySelector('main'),scope:{owner:1,agent:0,cid},current:()=>true})&&true,cid);
  await page.getByRole('button',{name:'Lists',exact:true}).click();
  const open=()=>page.locator('article').filter({has:page.getByText('Costco',{exact:true})}).getByRole('button',{name:'Attach to a place'}).click({timeout:7000});
  await open();
  await page.getByLabel('Place',{exact:true}).selectOption('saved:'+saved.id);
  await page.getByLabel('Trip connection').selectOption(device.id);
  await page.getByRole('button',{name:'Preview arrival'}).click();
  await page.getByText('Buy groceries',{exact:true}).waitFor();
  assert.equal(await page.getByText('Recording: archived mix',{exact:true}).count(),0);
  assert.equal(await rule(),null);
  await page.setViewportSize({width:390,height:844});
  await page.getByLabel('Notify on').selectOption('every');
  await page.getByRole('button',{name:'Save attachment'}).click();
  await page.getByRole('button',{name:'Attach to a place'}).first().waitFor();
  assert.equal((await rule()).frequency,'every');
  const visit=async()=>{
    const now=Math.floor(Date.now()/1000);
    const point=(await data(await ownerAPI('owner_trip_start',{device_id:device.id,generation:device.generation,duration_minutes:15,
      latitude:33.462,longitude:-112.092,accuracy:5,fix_at:now-21}))).owner_location.point;
    for(const delta of [-17,-5,-2])await data(await ownerAPI('owner_location_fix',{device_id:device.id,share_ref:point.share_ref,
      latitude:33.451,longitude:-112.092,accuracy:5,fix_at:now+delta}));
    await data(await ownerAPI('owner_trip_end',{device_id:device.id,share_ref:point.share_ref}));
  };
  await visit();
  const first=await cards();
  assert.equal(first.length,1);assert.equal((await rule()).frequency,'every');
  await visit();assert.equal((await cards()).length,2);
  const mid=Number(first[0].id);
  const ctx=typeof first[0].context_json==='string'?JSON.parse(first[0].context_json):first[0].context_json||first[0].context;
  assert.equal(ctx.task_context.place_list,true);
  assert.equal((await task('place_list_items',{message_id:mid,conversation_id:cid===8?9:8})).status(),404);
  assert.equal((await task('place_list_check',{message_id:mid,task_id:1,task_revision:'',request_id:randomUUID()})).status(),409);
  await page.evaluate(({ctx,cid,mid})=>{
    const node=document.createElement('aside');document.body.append(node);
    window.VP3TaskChatActionsV1.bind(node,ctx,{scope:{owner:1,agent:0,cid},messageId:mid,current:()=>true});
  },{ctx,cid,mid});
  await page.getByRole('checkbox',{name:'Buy groceries'}).check();
  await page.getByText('Checked off Buy groceries.').waitFor({timeout:7000});
  assert.equal((await data(await task('read',{kind:'task',id:4}))).record.status,'completed');
  assert.match((await ask('When I get to Costco, show me my Costco list')).answer,/Next visit to Costco/);
  await visit();assert.equal((await cards()).length,2);assert.equal((await rule()).frequency,'next');
  db(`$pdo=new PDO('sqlite:'.$argv[1]);$pdo->prepare('INSERT INTO agent_task_list_items_v1 VALUES(?,?,?,CURRENT_TIMESTAMP)')->execute([$argv[2],1,'another']);`,String(id));
  await visit();assert.equal((await cards()).length,3);assert.equal(await rule(),null);
  await visit();assert.equal((await cards()).length,3);
  if(stopRef){
    await open();
    await page.getByLabel('Place',{exact:true}).selectOption('stop:'+stopRef);
    assert.equal(await page.getByLabel('Trip connection').inputValue(),device.id);
    assert.ok(await page.getByLabel('Trip connection').isDisabled());
    await page.getByRole('button',{name:'Save attachment'}).click();
    await page.getByRole('button',{name:'Attach to a place'}).first().waitFor();
    assert.equal((await rule()).source_key,'stop:'+stopRef);
    assert.equal((await task('place_list_remove',{id,request_id:randomUUID(),rule_version:''})).status(),409);
    await open();await page.getByRole('button',{name:'Remove attachment'}).click();
    await page.getByRole('button',{name:'Attach to a place'}).first().waitFor();
    assert.equal(await rule(),null);
  }
  await exerciseTripListSuggestions({desktop,handset,db,site,owner,ownerAPI,data,device,list:id,place:saved,page});
  await page.close();
  console.log('PASS place lists: desktop preview, mobile attachment, every visit, private Chat check-off, empty arrival, next visit and replay isolation.');
}
