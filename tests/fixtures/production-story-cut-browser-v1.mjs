import assert from 'node:assert/strict';

export async function checkStoryCut({context,origin,owner,ownerCall,tracking,holderCookie,binding,video,op,check}){
  const pid=op(),sid=op(),scope={production_id:pid,story_id:sid};
  const production=(action,fields)=>ownerCall('/api/productions-v1.php',action,fields);
  const request=async(action,fields)=>{
    const response=await production(action,fields);
    assert.equal(response.ok,true,JSON.stringify(response));
    return response;
  };
  await request('production_save',{id:pid,operation_id:op(),expected_revision:0,title:'Shoot day',brief:'',project_id:0});
  const story=await ownerCall('/api/production-desk-v1.php','story_create',{production_id:pid,id:sid,operation_id:op(),
    title:'Doorway interview',note:'Film the wide shot. Record the interview.',shared:true,folder_id:null});
  assert.equal(story.ok,true,JSON.stringify(story));
  const page=await context.newPage();
  const other=await context.browser().newContext({viewport:{width:390,height:844},isMobile:true,hasTouch:true});
  await other.addCookies([{name:'PHPSESSID',value:owner.session,url:origin}]);
  const mobile=await other.newPage();
  const url=origin+'/production-desk.php?production='+pid+'&source='+sid;
  const open=async p=>{
    await p.goto(url,{waitUntil:'domcontentloaded'});
    await p.locator('#desk-dialog').getByRole('button',{name:'Shot list',exact:true}).click();
    const panel=p.locator('#desk-dialog .vp3-production-specialist');
    await panel.getByRole('button',{name:'Save shot list',exact:true}).waitFor();
    return panel;
  };
  try{
    const plan=await open(page);
    await plan.getByLabel('Shot title').first().fill('Wide');
    await plan.getByLabel('Shot title').nth(1).fill('Interview');
    await plan.getByRole('button',{name:'Add shot',exact:true}).click();
    await plan.getByLabel('Shot title').nth(2).fill('Closing');
    await plan.getByRole('button',{name:'Move up',exact:true}).nth(1).click();
    await plan.getByRole('button',{name:'Save shot list'}).click();
    await plan.getByText('Shot list saved.',{exact:true}).waitFor();
    const phonePlan=await open(mobile);
    assert.deepEqual(await phonePlan.getByLabel('Shot title').evaluateAll(inputs=>inputs.map(i=>i.value)),['Interview','Wide','Closing']);
    check(!(await request('detail',{id:pid})).tasks.length,'a saved, reordered desktop list opens on a separate phone-width session before any assignment');
    for(const n of [0,1]){
      await phonePlan.getByLabel('Include this shot').nth(n).check();
      await phonePlan.getByLabel('Connected phone').nth(n).selectOption(binding.device_id);
    }
    await phonePlan.getByRole('button',{name:'Send selected capture requests'}).click();
    await phonePlan.getByText('2 capture request(s) sent.',{exact:true}).waitFor();
    const saved=await request('shot_list_read',scope);
    check(saved.shots.length===3&&saved.shots.filter(s=>s.sent).length===2,'sending selected shots retains the unsent closing shot');
    for(const shot of [saved.shots[1],saved.shots[0]]){
      const accepted=await fetch(origin+'/api/phone-location-v1.php',{method:'POST',
        headers:{'Content-Type':'application/json',Cookie:holderCookie,'X-VP3-Phone':'1'},
        body:JSON.stringify({action:'production_accept',...binding,task_id:shot.id,operation_id:op(),expected_revision:2,note:''})}).then(r=>r.json());
      assert.equal(accepted.ok,true,JSON.stringify(accepted));
      const upload=new FormData();
      for(const [k,v] of Object.entries({...binding,action:'media_submit_chunk',submission_id:op(),editor_revision:1,route_revision:0,
        assignment_ref:shot.id,assignment_revision:1,index:0,total_bytes:video.length,mime_type:'video/webm',title:shot.title+' take',duration_seconds:1}))upload.append(k,String(v));
      upload.append('chunk',new Blob([video]),'take.webm');
      const result=await fetch(origin+'/api/phone-location-v1.php?media_submit=1',{method:'POST',headers:{Cookie:holderCookie,'X-VP3-Phone':'1'},body:upload}).then(r=>r.json());
      assert.equal(result.ok,true,JSON.stringify(result));
      const {review}= (await request('detail',{id:pid})).tasks.find(t=>t.id===shot.id);
      const approved=await tracking('media_review_approve',{asset_id:review.asset_id,agent_id:review.agent_id,conversation_id:review.conversation_id,
        message_id:review.message_id,expected_revision:review.revision,operation_id:op()});
      assert.equal(approved.ok,true,JSON.stringify(approved));
    }
    for (const target of [page,mobile]) {
      const shotList = await open(target);
      await shotList.getByRole('button',{name:'Match this shot'}).first().click();
      const match = target.getByRole('dialog',{name:/Match this shot/});
      await match.getByRole('button',{name:'Stop camera'}).waitFor();
      const live = match.locator('video').first();
      const track = await live.evaluateHandle(v=>v.srcObject.getVideoTracks()[0]);
      const opacity = match.getByLabel('Reference opacity');
      await opacity.fill('20');
      assert.equal(await match.locator('[aria-label="Approved take reference"]').evaluate(v=>v.style.opacity),'0.2');
      const frame = match.getByLabel('Reference frame');
      if(target===page){
        await frame.fill('100');
        await match.getByRole('button',{name:'Save reference frame'}).click();
        await match.getByText('Reference frame saved to this shot.').waitFor();
      }else assert.equal(await frame.inputValue(),'100');
      check(await match.evaluate(n=>n.scrollWidth<=n.clientWidth+1),'live camera and approved frame fit the viewport');
      await match.getByRole('button',{name:'Close',exact:true}).click();
      check(await track.evaluate(t=>t.readyState==='ended'),'closing the shot releases the camera');
      await track.dispose();
      if (target===mobile) {
        await target.evaluate(()=>{
          const devices=navigator.mediaDevices, original=devices.getUserMedia.bind(devices);
          devices.getUserMedia=constraints=>{
            devices.getUserMedia=original;
            return Promise.reject(new DOMException('Permission denied','NotAllowedError'));
          };
        });
        await shotList.getByRole('button',{name:'Match this shot'}).first().click();
        await match.getByText(/access was declined/).waitFor();
        await match.getByRole('button',{name:'Start camera'}).click();
        await match.getByRole('button',{name:'Stop camera'}).click();
        check(await match.getByText('Camera stopped.').isVisible(),'phone camera can recover from declined permission and stop without losing the reference');
        await match.getByRole('button',{name:'Close',exact:true}).click();
      }
    }
    await mobile.goto(url);
    await mobile.locator('#desk-dialog').getByRole('button',{name:'Draft rough cut from this story',exact:true}).click();
    const editor=mobile.locator('#desk-dialog .vp3-video-rough-cut');
    await editor.getByText('2 selected · 2 seconds',{exact:true}).waitFor();
    assert.deepEqual(await editor.locator('ol li label span').allTextContents(),['Interview · Interview take','Wide · Wide take']);
    check(await editor.evaluate(n=>n.scrollWidth<=n.clientWidth+2),'the story editor opens only its approved videos, in saved shot order, at phone width');
    await editor.getByLabel('In (s) for Interview take',{exact:true}).fill('0.2');
    await editor.getByRole('button',{name:'Save rough cut'}).click();
    const link=editor.getByRole('link',{name:'Open draft in Video Editor'});
    await link.waitFor();
    await link.click();
    await mobile.waitForURL(/video-editor\.php\?project=\d+/);
    check(true,'saving the story sequence opens a separate editable project in the native Video Editor');
    const {checkPickups}=await import('./production-pickup-browser.mjs');
    await checkPickups({page,mobile,open,request,scope,task:saved.shots[0].id,check});
  }finally{await other.close();await page.close();}
}
