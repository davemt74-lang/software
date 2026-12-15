import assert from 'node:assert/strict';
import {randomUUID} from 'node:crypto';

export async function testRecovery({mobile,baseURL,mainAction,ok,post,endpoint,ownerPage,holder,button,sql,open,errors,count,chats,before,run}){
  const context=await mobile.newContext({baseURL,isMobile:true,hasTouch:true,viewport:{width:375,height:740}});
  const invitation=ok(await mainAction('invite',{request_id:randomUUID()}));
  const second=ok(await post(context.request,endpoint,{action:'claim',invite:new URL(invitation.phone_url,baseURL).hash.slice(8),name:'Mike'},{'X-VP3-Phone':'1'})).device;
  ok(await mainAction('approve',{device_id:second.id,generation:second.generation,allow_location:false,request_id:randomUUID()}));
  sql("vp3_phone_sql_v1($pdo,'INSERT INTO vp3_phone_communication_profiles_v1(owner_user_id,device_id,profile_id,revision,owner_requests,holder_requests,updated_epoch) VALUES(1,?,?,1,1,1,?)',[$argv[4],$argv[5],$now]);",second.id,randomUUID().replaceAll('-',''));
  const board=ownerPage.getByRole('dialog',{name:'Phone tasks',exact:true});
  const call=async(operation,data={})=>ok(await mainAction('phone_response',{operation,confirmed:true,agent_id:0,conversation_id:8,...data}));
  const link='/chat.php?agent=system&conversation_id=8';
  const step=board.locator('.project-target'),editor=board.locator('.project-editor');
  const fits=async item=>assert.ok(await item.evaluate(el=>el.scrollWidth<=el.clientWidth+1),'fits at phone width');
  const screen=async(page,name)=>{
    if(process.env.VP3_PROJECT_SCREENSHOTS)await page.screenshot({path:process.env.VP3_PROJECT_SCREENSHOTS+'/'+name+'.png'});
  };
  const force=()=>sql('$pdo->exec("UPDATE vp3_phone_routines_v1 SET fire_at=".$now." WHERE state=\'scheduled\'");');
  const monitor=()=>sql('$pdo->exec("UPDATE vp3_phone_project_runs_v1 SET check_epoch=1 WHERE finished_epoch=0");');
  const state=()=>call('workboard');
  const people=(await state()).people;
  const id=()=>randomUUID().replaceAll('-','');
  const data={title:'Closing inspection',timezone:'America/Phoenix',routine_id:id(),revision:0,start:Math.floor(Date.now()/1000)+7200,count:4,repeat:'daily',
    steps:['Inspect refrigerator','Review results'].map((label,i)=>({label,recipient:people.find(p=>p.name===(i?'Mike':'Dave')).binding,message:'Please '+label,
      hours:4,after:0,need:'answer',hold:!!i,when:'always'}))};
  const wait=text=>board.getByText(text,{exact:true}).first().waitFor();
  const request=holder.locator('[data-exchange-id]').filter({hasText:'Please Inspect refrigerator'}).first();
  holder.on('dialog',d=>d.accept());
  try{
    await ownerPage.setViewportSize({width:375,height:790});
    await call('project_schedule',data);force();run();
    const initial=(await state()).projects[0];
    const target=link+'&phone_project='+initial.id+'&phone_step=1';
    sql('$pdo->exec("UPDATE vp3_phone_information_v1 SET work_due=".$now."+1200 WHERE work_id>0");');
    monitor();run();run();
    await ownerPage.goto(target);
    await step.getByText(/no one has accepted/).waitFor();
    await fits(board);await fits(step);await screen(ownerPage,'warning');
    console.log('PASS worker flags an unaccepted assignment before its deadline');
    await open();
    await button(request,'Accept request').click();
    await request.getByText('Request more time',{exact:true}).click();
    await fits(request);await screen(holder,'request');
    await button(request,'Send deadline request').click();
    await request.getByText(/Waiting for approval to extend/).waitFor();
    await ownerPage.goto(target);
    await button(step,'Review deadline').click();
    await button(board,'Decline extension').waitFor();
    await fits(board);await screen(ownerPage,'decision');
    await button(board,'Approve extension').click();
    await wait('New deadline approved.');
    assert.ok(!(await state()).projects[0].steps[0].extension);
    console.log('PASS recipient requests more time and owner approves in Main Feed');
    await open();
    await button(request,'Report progress or ask a question').click();
    await button(request,'Blocked').click();
    await request.getByText('Task #'+initial.steps[0].task+' · Blocked',{exact:true}).waitFor();
    monitor();run();await ownerPage.goto(link);
    const feed=ownerPage.locator('#chatThread [data-chat-message-role="assistant"]').filter({hasText:'Work blocked'}).last();
    await feed.getByRole('link',{name:'Review backup',exact:true}).click();
    const backup=step.locator('.recovery-backup');
    await backup.getByText(/Suggested · Mike/).waitFor();
    for(const width of [320,390,1024,375]){
      await ownerPage.setViewportSize({width,height:780});await fits(board);await fits(backup);
    }
    assert.equal(await backup.getByLabel('New instructions for backup').inputValue(),'');
    await backup.getByLabel('Backup phone').selectOption(second.id);
    await backup.getByLabel('New instructions for backup').fill('Report the refrigerator temperature.');
    await screen(ownerPage,'backup');
    await button(backup,'Confirm handoff').click();await wait('Backup assigned. The original task number is unchanged.');
    assert.equal((await state()).projects[0].steps[0].phone.device_id,second.id);
    assert.equal(count('agent_memory_items'),before+1);
    console.log('PASS live intervention link and reviewed backup handoff at 320–1024 px');
    force();run();run();
    await ownerPage.goto(link+'&phone_routines=1');
    await button(board,'Reschedule missed run').click();
    assert.ok(await editor.getByLabel('Repeat project').isDisabled());
    assert.ok(await editor.locator('fieldset').last().getByRole('checkbox').isDisabled());
    await button(editor,'Review project').click();
    await button(editor,'Schedule replacement').click();
    await button(board,'Cancel replacement').waitFor();
    await fits(board);await screen(ownerPage,'replacement');
    await button(board,'Cancel replacement').click();await wait('Replacement cancelled.');
    await ownerPage.goto(target+'&phone_review=separate');
    await button(step,'Move to follow-up').click();await wait('Follow-up created. The original task and approval holds are intact.');
    await button(board,'View original project').click();await button(board,'View follow-up').waitFor();
    assert.equal(count('agent_memory_items'),before+1);
    assert.equal(count('chat_conversations'),chats);
    assert.deepEqual(errors,[]);
    console.log('PASS schedule a missed run, cancel it, then move independent work with no duplicate assignment');
  }catch(error){
    console.error((await board.innerText({timeout:500}).catch(()=>'' )).slice(0,1300),errors);
    await screen(ownerPage,'unexpected');await screen(holder,'unexpected-phone');
    throw error;
  }finally{await context.close();}
}
