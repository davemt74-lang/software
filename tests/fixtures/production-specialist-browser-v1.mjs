import assert from 'node:assert/strict';

export async function checkProductionSpecialist({origin,ownerContext,member,production,call,holder,binding,id,check}){
  const pid=id(),story=id(),page=await ownerContext.newPage(),errors=[];
  page.setDefaultTimeout(12000);page.on('pageerror',e=>errors.push(e.message));
  const seed={id:pid,operation_id:id(),expected_revision:0,title:'Specialist browser shoot',brief:'Film the marquee. Interview the host.',project_id:0};
  assert.equal((await production('production_save',seed)).ok,true);
  assert.equal((await call('/api/production-desk-v1.php','story_create',{production_id:pid,id:story,operation_id:id(),title:'Venue interview',note:'Record the entrance. Interview the host.',shared:true,folder_id:null})).ok,true);
  await page.addInitScript(()=>{window.SpeechRecognition=class{
    start(){queueMicrotask(()=>{const result=[{transcript:'Confirm interview location'}];result.isFinal=true;this.onresult?.({resultIndex:0,results:[result]});this.onend?.();});}
    abort(){}
  };});
  try{
    await page.goto(origin+'/task-sidebar-fixture.php');
    await page.locator('#sfOnlineRailV109 button').filter({has:page.locator('svg')}).first().click();
    const popup=page.locator('#vp3ChatSpecialistActivity .vp3-production-specialist');
    await popup.getByLabel('Production',{exact:true}).selectOption(pid);
    await popup.getByRole('heading',{name:seed.title,exact:true}).waitFor();
    check(await popup.getByRole('heading',{name:'Needs attention'}).isVisible(),'real Chat rail opens the on-demand Production Specialist with selected native work');
    await popup.getByRole('button',{name:'+ Production Task',exact:true}).click();
    await popup.getByRole('button',{name:'Dictate task title'}).click();
    await page.waitForFunction(()=>document.querySelector('[aria-label="Task title"]')?.value==='Confirm interview location');
    await popup.getByLabel('Instructions',{exact:true}).fill('Call the venue');
    await popup.getByLabel('Assign to').selectOption('1');await popup.getByLabel('Story',{exact:true}).selectOption(story);
    await popup.getByLabel('Priority (10 is urgent)').selectOption('10');await popup.getByLabel('Remind in days').selectOption('30');
    await popup.getByRole('button',{name:'Remind in selected days'}).click();await popup.getByLabel('Recurring reminder').selectOption('2');
    let lost=true;const attempts=[];
    const lose=async route=>{const input=route.request().postDataJSON();
      if(input.action==='task_create'){attempts.push(input.operation_id);if(lost){lost=false;await route.fetch();await route.abort();return;}}await route.continue();};
    await page.route('**/api/production-desk-v1.php',lose);
    await popup.getByRole('button',{name:'Create production task'}).click();
    await popup.locator('[role=status]').filter({hasText:/fetch|network/i}).waitFor();
    await popup.getByRole('button',{name:'Create production task'}).click();
    await popup.getByText('Production task created.',{exact:true}).waitFor();await page.unroute('**/api/production-desk-v1.php',lose);
    check(attempts.length===2&&attempts[0]===attempts[1]&&await popup.getByText('Confirm interview location',{exact:true}).count()===1,'dictated task, priority and recurring reminder survive a lost save with the same operation');
    check(await page.locator('#chatInput').inputValue()==='Unsaved Chat draft','Production controls preserve the main Chat draft');
    await page.keyboard.press('Escape');await popup.waitFor({state:'detached'});
    check(await page.locator('#chatInput').inputValue()==='Unsaved Chat draft','Escape closes the Production Specialist and preserves the main Chat draft');
    await page.goto(origin+'/production-desk.php?production='+pid);await page.setViewportSize({width:390,height:844});
    await page.getByRole('button',{name:'Production Specialist',exact:true}).click();
    const desk=page.locator('#desk-dialog .vp3-production-specialist');
    await desk.getByRole('heading',{name:seed.title}).waitFor();
    check(await desk.getByLabel('Production',{exact:true}).inputValue()===pid&&await desk.evaluate(n=>n.scrollWidth<=n.clientWidth+1&&innerWidth-n.closest('dialog').getBoundingClientRect().right<=12),'the mobile Desk opens the scoped specialist popup without horizontal overflow');
    await desk.getByRole('button',{name:'Draft shot list from brief'}).click();await desk.getByLabel('Source brief').selectOption(story);
    await desk.getByLabel('Shot title').nth(1).waitFor();
    check(await desk.getByLabel('Shot title').first().inputValue()==='Record the entrance.','the editable draft comes from the selected saved story brief');
    await desk.getByLabel('Send this shot').nth(1).uncheck();await desk.getByLabel('Shot title').first().fill('Establish the entrance');
    await desk.getByLabel('Connected phone').first().selectOption(binding.device_id);
    const before=(await production('detail',{id:pid})).tasks;
    check(before.length===0,'drafting and selecting a phone creates no capture assignment');
    await desk.getByRole('button',{name:'Send selected capture requests'}).click();await desk.getByText('1 capture request(s) sent.').waitFor();
    const after=(await production('detail',{id:pid})).tasks;
    const received=await holder('production_task_read',{...binding,task_id:after[0].id});
    check(after.length===1&&received.task.title==='Establish the entrance'&&received.task.story_title==='Venue interview','only the selected edited shot reaches the exact phone and story');
    await desk.getByRole('button',{name:'Back to briefing'}).click();
    await desk.getByText('0 / 2 required captures approved · 1 unassigned',{exact:true}).waitFor();
    const plan=(await production('detail',{id:pid})).progress;
    check(plan.required===2&&plan.unassigned===1&&plan.total===2,'sending only one capture preserves both requirements and shows the outstanding assignment');
    const memberContext=await ownerContext.browser().newContext();
    try{
      await memberContext.addCookies([{name:'PHPSESSID',value:member.session,url:origin}]);
      const m=await memberContext.newPage();m.setDefaultTimeout(10000);m.on('pageerror',e=>errors.push(e.message));
      for(const [role,revision] of [['contributor',0],['viewer',1]]){
        const saved=await call('/api/production-desk-v1.php','member_save',{production_id:pid,email:'member2@example.test',role,expected_revision:revision,operation_id:id()});
        assert.equal(saved.ok,true);
        if(role==='contributor')assert.equal((await call('/api/production-desk-v1.php','task_create',{production_id:pid,id:id(),operation_id:id(),story_id:story,
          title:'Contributor handoff',note:'',assignee_id:2,due_local:'',reminder_local:'',priority:6,repeat_days:0,timezone:'UTC'})).ok,true);
        for(const width of [1280,390]){
          await m.setViewportSize({width,height:844});await m.goto(origin+'/production-desk.php?production='+pid);
          await m.getByRole('button',{name:'Production Specialist',exact:true}).click();const cv=m.locator('#desk-dialog .vp3-production-specialist');
          await cv.getByText(role+' · active',{exact:true}).waitFor();
          assert.equal(await cv.getByRole('button',{name:'+ Production Task'}).count(),0);
          assert.equal(await cv.getByText('Establish the entrance',{exact:true}).count(),0);
          if(role==='contributor'){await cv.locator('article').filter({hasText:'Contributor handoff'}).getByRole('button',{name:'Open task'}).click();await cv.getByRole('button',{name:'Mark complete'}).waitFor();}
          check(true,role+' sees the authorized specialist controls at '+width+' px');
        }
      }
      assert.equal((await production('production_archive',{id:pid,operation_id:id(),expected_revision:1})).ok,true);
      for(const width of [1280,390]){
        await page.setViewportSize({width,height:844});await page.goto(origin+'/production-desk.php?production='+pid);
        await page.getByRole('button',{name:'Production Specialist',exact:true}).click();
        await desk.getByText('owner · archived',{exact:true}).waitFor();
        check(await desk.getByRole('button',{name:'+ Production Task'}).count()===0&&await desk.getByRole('button',{name:'Request capture'}).count()===0,
          'archived production is readable with owner mutations closed at '+width+' px');
      }
    }finally{await memberContext.close();}
    check(errors.length===0,'the specialist desktop and phone journeys have no browser runtime errors');
  }catch(e){console.error('Specialist state',await page.locator('body').innerText().then(x=>x.slice(-1200)),errors);throw e;}finally{await page.close();}
}
