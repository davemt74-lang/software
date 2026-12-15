import {watchPhoneApi} from './phone-site-v1.mjs';
import assert from 'node:assert/strict';
import {randomUUID} from 'node:crypto';

export async function testProjects({mobile,baseURL,mainAction,ok,post,endpoint,ownerPage,holder,button,sql,open,chat,errors,count,chats,before}){
  const context=await mobile.newContext({baseURL,isMobile:true,hasTouch:true,viewport:{width:375,height:740}});
  const invitation=ok(await mainAction('invite',{request_id:randomUUID()}));
  const second=ok(await post(context.request,endpoint,{action:'claim',invite:new URL(invitation.phone_url,baseURL).hash.slice(8),name:'Mike'},{'X-VP3-Phone':'1'})).device;
  ok(await mainAction('approve',{device_id:second.id,generation:second.generation,allow_location:false,request_id:randomUUID()}));
  sql("vp3_phone_sql_v1($pdo,'INSERT INTO vp3_phone_communication_profiles_v1(owner_user_id,device_id,profile_id,revision,owner_requests,holder_requests,updated_epoch) VALUES(1,?,?,1,1,1,?)',[$argv[4],$argv[5],$now]);",second.id,randomUUID().replaceAll('-',''));
  const mike=await context.newPage();
  mike.on('pageerror',e=>errors.push(e.message));
  for(const p of [ownerPage,holder,mike])p.setDefaultTimeout(16000);
  const phoneIdle=watchPhoneApi(holder);
  const visit=async()=>{
    await mike.goto('/phone-location.php');
    await mike.getByRole('tab',{name:'Requests',exact:true}).click();
    await mike.locator('#phone-information > summary').waitFor();
  };
  const board=ownerPage.getByRole('dialog',{name:'Phone tasks',exact:true});
  const project=board.locator('.project-card').first(),editor=board.locator('.project-editor');
  const wait=async text=>board.getByText(text,{exact:true}).first().waitFor();
  const task=(page,text)=>page.locator('[data-exchange-id]').filter({hasText:text}).filter({hasText:'Project step'}).first();
  const fits=async item=>assert.ok(await item.evaluate(el=>el.scrollWidth<=el.clientWidth+1),'fits at phone width');
  const screen=async(page,name)=>{
    if(process.env.VP3_PROJECT_SCREENSHOTS)await page.screenshot({path:process.env.VP3_PROJECT_SCREENSHOTS+'/'+name+'.png'});
  };
  const finish=async(card,text)=>{
    await card.getByLabel('Your response').fill(text);
    await card.getByText(/Draft saved on this phone/).waitFor();
    await button(card,'Submit for review').click();
    await card.getByText('Response: '+text,{exact:true}).waitFor();
  };
  const photo=async(card,note)=>{
    await button(card,'Accept request').click();
    await button(card,'Add required photo').waitFor();
    await fits(card);
    await button(card,'Add required photo').click();
    const evidence=holder.locator('[data-exchange-id]').filter({hasText:'Required photo for task #'}).filter({has:holder.getByLabel('Choose attachment')});
    await evidence.getByLabel('Choose attachment').setInputFiles({name:'repair.png',mimeType:'image/png',
      buffer:Buffer.from('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+ip1sAAAAASUVORK5CYII=','base64')});
    await evidence.getByText(/Draft saved on this phone/).waitFor();
    assert.equal(await button(evidence,'Share selected file').isDisabled(),true);
    await evidence.getByRole('checkbox').check();
    await button(evidence,'Share selected file').click();
    await card.getByText('Photo shared. Send your completion note.').waitFor();
    await finish(card,note);
  };
  const approve=async(n,reply)=>{
    await button(board,'Refresh').click();
    await project.getByText(reply,{exact:true}).waitFor();
    await button(project,'Review submission').click();
    await button(board,'Approve completion').click();
    await wait('Work approved. Task completed.');
    await button(board,'All tasks').click();
    await project.getByText(n+' of 3 approved',{exact:true}).waitFor();
  };
  try{
    await ownerPage.setViewportSize({width:375,height:770});
    await chat();
    await ownerPage.waitForFunction(()=>window.STONEFELLOW_CHAT_CONTINUITY?.phoneCameraScope?.());
    const input=ownerPage.locator('#chatInput');
    await input.fill('Have Dave inspect the refrigerator leak, get a repair estimate from Mike and let me approve the repair before anyone proceeds.');
    await input.press('Enter');
    await editor.waitFor();
    const fields=editor.locator('fieldset');
    assert.equal(await fields.count(),3);
    assert.deepEqual(await editor.getByLabel('Required response').evaluateAll(es=>es.map(e=>e.value)),['photo','estimate','photo']);
    assert.equal(await fields.last().getByRole('checkbox').isChecked(),true);
    await button(editor,'Add step').click();assert.equal(await fields.count(),4);
    await button(editor,'Remove last step').click();
    await button(editor,'Review project').click();
    await button(editor,'Edit steps').click();
    await button(editor,'Review project').click();
    await button(editor,'Start project').waitFor();
    for(const width of [320,390,1024,375]){
      await ownerPage.setViewportSize({width,height:770});
      await fits(editor);await fits(board);
    }
    await screen(ownerPage,'preview');
    assert.equal(count('vp3_phone_projects_v1'),0);
    assert.equal(count('vp3_phone_information_v1'),0);
    await button(editor,'Start project').click();
    await wait('Project started.');
    assert.equal(count('vp3_phone_information_v1'),1);
    await fits(project);
    console.log('PASS private preview, edit, remove, phone matching, responsive review and controlled start');
    await open();
    const inspect=task(holder,'Inspect the refrigerator leak');
    await button(inspect,'Accept request').waitFor();
    // Regression guard for a failed phone-location request during WebKit reload.
    await phoneIdle();
    const refreshed=holder.waitForResponse(response=>response.url()===baseURL+endpoint
      &&response.request().postDataJSON()?.action==='status'&&response.ok());
    await holder.reload();
    await refreshed;
    await holder.getByRole('tab',{name:'Requests',exact:true}).click();
    await photo(inspect,'Behind the refrigerator');
    await approve(1,'Behind the refrigerator');
    await visit();
    const estimate=task(mike,'Estimate the cost');
    await button(estimate,'Accept request').click();
    assert.doesNotMatch(await mike.locator('#phone-information').innerText(),/Behind the refrigerator|repair\.png/);
    await finish(estimate,'$125 parts and labor');
    await approve(2,'$125 parts and labor');
    await project.getByText('Review next step',{exact:true}).click();
    await fits(project);
    assert.equal(count('vp3_phone_information_v1'),3);
    console.log('PASS phone reload, required photo and note, separate recipient, USD estimate and owner hold');
    const final=project.getByLabel('Final instructions');
    await final.fill('Replace the seal and show the finished repair.');
    await final.scrollIntoViewIfNeeded();
    await screen(ownerPage,'approval');
    await button(project,'Approve and send').click();
    await wait('Step sent.');
    await phoneIdle();
    await open();
    const repair=task(holder,'Replace the seal');
    await button(repair,'Accept request').waitFor();
    assert.doesNotMatch(await holder.locator('#phone-information').innerText(),/125 parts and labor/);
    await photo(repair,'Seal replaced');
    await approve(3,'Seal replaced');
    await project.getByText('Complete',{exact:true}).waitFor();
    await button(board,'Close').click();
    // Reopen from a fresh owner tab. This also checks the project survives
    // without the first tab's state while its background Chat polls continue.
    const reopened=await ownerPage.context().newPage();
    reopened.on('pageerror',error=>errors.push(error.message));
    await reopened.goto('/chat.php?agent=system&conversation_id=8');
    const completion=reopened.locator('#chatThread [data-chat-message-role="assistant"]').filter({hasText:'3 of 3 approved'});
    await completion.getByRole('link',{name:'Open project',exact:true}).click();
    const reopenedBoard=reopened.getByRole('dialog',{name:'Phone tasks',exact:true});
    const completed=reopenedBoard.locator('.project-card').first();
    await completed.getByText('Seal replaced',{exact:true}).waitFor();
    assert.equal(await button(completed,'View submission').count(),3);
    await button(completed,'View submission').first().click();
    await button(reopenedBoard,'Open photo').waitFor();
    await button(reopenedBoard,'Close').click();
    await ownerPage.bringToFront();
    await button(ownerPage,'Chat tools').click();
    await button(ownerPage.locator('#chatToolsPanel'),'Phone tasks').click();
    await button(board,'New project').waitFor();
    assert.equal(count('chat_conversations'),chats);
    assert.equal(count('agent_memory_items'),before+3);
    assert.deepEqual(errors,[]);
    console.log('PASS owner release, isolated instructions, completion in Main Feed, deep link and no extra chats');
    await button(board,'Project learning').click();
    const lessons=board.locator('.project-learning');
    await lessons.getByText('1 eligible project · Private to this Main Feed',{exact:true}).waitFor();
    await fits(lessons);
    assert.doesNotMatch(await lessons.innerText(),/Seal replaced|Behind the refrigerator|125 parts/);
    await button(lessons,'Pause learning').click();
    await button(lessons,'Resume learning').click();
    await button(lessons,'Pause learning').waitFor();
    await button(board,'All tasks').click();
    console.log('PASS private project review, pause and resume in Main Feed');
    await button(board,'New project').click();
    await editor.getByLabel('Project title').fill('Store opening');
    await button(editor,'Add step').click();
    const assign=async(n,name,note)=>{
      const step=fields.nth(n);
      await step.getByLabel('Step name').fill('Private step '+(n+1));
      const select=step.getByLabel('Assigned phone');
      await select.selectOption(await select.locator('option').filter({hasText:name}).getAttribute('value'));
      await step.getByLabel('Instructions to send').fill(note);
    };
    await assign(0,'Dave','Is a delivery needed?');
    await assign(1,'Mike','Review opening checklist');
    await assign(2,'Mike','Book delivery');
    await fields.first().getByLabel('Required response').selectOption('confirm');
    await fields.nth(1).getByLabel('Start',{exact:true}).selectOption('0');
    await fields.last().getByLabel('Start',{exact:true}).selectOption('1');
    await fields.last().getByLabel('Which answer').selectOption('yes');
    await button(editor,'Review project').click();
    await editor.getByText('After step 1 · Yes',{exact:true}).waitFor();
    await button(editor,'Start project').click();
    await wait('Project started.');
    await project.getByText('Store opening',{exact:true}).waitFor();
    assert.equal(count('agent_memory_items'),before+5);
    await button(project,'Stop future steps').click();
    await wait('Future steps stopped.');
    await project.getByText('Stopped',{exact:true}).waitFor();
    assert.equal(count('agent_memory_items'),before+5);
    assert.equal(count('chat_conversations'),chats);
    assert.deepEqual(errors,[]);
    console.log('PASS manual builder, simultaneous assignments, conditional preview and cancellation');
  }catch(error){
    for(const p of [board,holder.locator('#phone-information'),mike.locator('#phone-information')]){
      console.error((await p.innerText({timeout:500}).catch(()=>'' )).slice(0,1250));
    }
    console.error(errors);throw error;
  }finally{await context.close();}
}
