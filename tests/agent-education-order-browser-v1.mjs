import {testDirectory} from "./agent-discovery-directory-browser-v1.mjs";
import assert from 'node:assert/strict';
import {execFileSync} from 'node:child_process';
import {readFileSync} from 'node:fs';
import {chromium} from 'playwright';
const result=execFileSync('php',['tests/agent-education-order-v1.php','--emit-order','--emit-trial','--emit-homes'],{encoding:'utf8'});
const homes=JSON.parse(result.match(/^HOMES_JSON=(.+)$/m)[1]);
const fixture=JSON.parse(result.match(/^ORDER_JSON=(.+)$/m)[1]);
const trials=JSON.parse(result.match(/^TRIAL_JSON=(.+)$/m)[1]);
const origin='https://education.test';
const browser=await chromium.launch({executablePath:process.env.PLAYWRIGHT_CHROMIUM_EXECUTABLE_PATH||undefined});
try{
  for(const [width,deep] of [[320,true],[390,true],[1280,true]]){
    const page=await browser.newPage({viewport:{width,height:820}});
    const errors=[],writes=[];let last=fixture.question;
    page.on('pageerror',e=>errors.push(e.message));page.setDefaultTimeout(7000);
    await page.route(origin+'/**',async route=>{
      const req=route.request(),path=new URL(req.url()).pathname;
      if(path==='/chat.php')return route.fulfill({contentType:'text/html',body:'<!doctype html><meta name="viewport" content="width=device-width"><main id="chatThread" data-view="chat"></main><div id="chatComposerShell"></div>'});
      assert.equal(path,'/api/agent-discovery-v1.php');
      assert.equal(req.headers()['x-vp3-working-attention'],'owner');
      const data=req.postDataJSON();
      assert.equal(data.cid,11);assert.equal(data.agent,7);

      const map={read:fixture.read,education_open:fixture.question,education_example:fixture.suggestion,
        education_preview_order:fixture.preview,education_accept_order:fixture.accepted,education_undo_order:fixture.undo,
        education_dismiss_order:fixture.dismissed};
      const state=map[data.action];assert.ok(state,data.action);
      if(!['read','education_open'].includes(data.action)){
        assert.equal(data.scope,last.scope);
        if(data.action!=='education_example')assert.equal(data.order_revision,last.order.revision);
        if(data.action==='education_accept_order')assert.equal(data.preview,last.order.preview);
        writes.push(data.action);last=state;
      }
      return route.fulfill({json:{ok:true,state}});
    });
    await page.goto(origin+'/chat.php?conversation_id=11'+(deep?'&education='+fixture.open.item.id:''));
    await page.evaluate(()=>{
      window.STONEFELLOW_CHAT={userId:1,agentId:7,csrf:'fixture',workingAttentionBinding:'owner'};
      window.STONEFELLOW_NOTIFICATION_DRAWER={discoveryEndpoint:'/api/agent-discovery-v1.php'};
      window.STONEFELLOW_CHAT_CONTINUITY_V87={conversationId:()=>11};
    });
    for(const name of ['agent-discovery-v1','agent-education-v1']){
      await page.addStyleTag({content:readFileSync(name+'.css','utf8')});
      await page.addScriptTag({content:readFileSync(name+'.js','utf8')});
    }
    const panel=page.locator('dialog.vp3-education');
    const click=name=>panel.getByRole('button',{name,exact:true}).click();

    await click('Show a worked example');
    await panel.getByText('Show worked examples first?',{exact:true}).waitFor();
    assert.equal(writes.length,1);
    if(width===390){
      await click('Dismiss');
      await page.waitForFunction(()=>!document.querySelector('dialog.vp3-education').textContent.includes('Preview change'));
      await panel.getByText('Worked example',{exact:true}).waitFor();
      assert.deepEqual(writes,['education_example','education_dismiss_order']);
    }else{
      await click('Preview change');
      await panel.getByText('Preview · Worked example first',{exact:true}).waitFor();
      assert.ok(await panel.evaluate(p=>p.scrollWidth<=p.clientWidth+1));
      await click('Use examples first');
      await panel.getByText('Worked examples first',{exact:true}).waitFor();
      const text=await panel.innerText();
      assert.ok(text.includes('Worked example')&&text.indexOf('Worked example')<text.indexOf('Guided practice'));
      assert.ok(await panel.evaluate(p=>p.scrollWidth<=p.clientWidth+1));
      await click('Undo example setting');
      await panel.getByRole('button',{name:'Allow example suggestions'}).waitFor();
      assert.deepEqual(writes,['education_example','education_preview_order','education_accept_order','education_undo_order']);
    }
    assert.deepEqual(errors,[]);
    await page.close();
    console.log('PASS',width,'Education demo, owner approval, dismissal or undo');
  }
  for(const width of [320,414,1360]){
    const page=await browser.newPage({viewport:{width,height:860}});
    const errors=[],sent=[];
    page.on('pageerror',e=>errors.push(e.message));page.setDefaultTimeout(6500);
    const offer=trials.posted.personal[0],review=trials.reviewPost.personal[0];
    let state=trials.posted;
    await page.route(origin+'/**',async route=>{
      const req=route.request();
      if(req.method()==='GET'){
        const post=(mid,cid)=>'<article data-chat-message-role="assistant" data-chat-conversation-id="'+cid+'" data-chat-message-id="'+mid+'"><div class="message-body"></div></article>';
        return route.fulfill({contentType:'text/html',body:'<!doctype html><meta name="viewport" content="width=device-width"><main id="chatThread" data-view="chat">'+
          post(offer.message_id,11)+post(offer.message_id,12)+post(review.message_id,11)+'</main><div id="chatComposerShell"></div>'});
      }
      const payload=req.postDataJSON();
      assert.equal(payload.cid,11);assert.equal(payload.agent,7);
      if(payload.action==='read')return route.fulfill({json:{ok:true,state}});
      sent.push(payload.action);
      if(payload.action==='education_open')assert.equal(payload.knowledge,offer.lesson);
      if(payload.action==='education_try_order'){
        assert.equal(payload.preview,trials.offer.order.preview);assert.equal(payload.order_revision,trials.offer.order.revision);
        state={...state,personal:[]};
      }
      if(['education_file_order','education_modify_order'].includes(payload.action))assert.equal(payload.ticket,trials.week.order.personal.ticket);
      const response={education_open:trials.offer,education_try_order:trials.week,education_home:trials.finished,
        education_file_order:trials.filed,education_modify_order:trials.modified}[payload.action];
      assert.ok(response,payload.action);return route.fulfill({json:{ok:true,state:response}});
    });
    await page.goto(origin+'/chat.php');
    await page.evaluate(()=>{
      window.STONEFELLOW_CHAT={userId:1,agentId:7,csrf:'fixture',workingAttentionBinding:'owner'};
      window.STONEFELLOW_NOTIFICATION_DRAWER={discoveryEndpoint:'/api/agent-discovery-v1.php'};
      window.STONEFELLOW_CHAT_CONTINUITY_V87={conversationId:()=>11};
    });
    for(const file of ['agent-discovery-v1','agent-education-v1']){
      await page.addStyleTag({content:readFileSync(file+'.css','utf8')});
      await page.addScriptTag({content:readFileSync(file+'.js','utf8')});
    }
    const click=name=>page.getByRole('button',{name,exact:true}).click();
    const dialog=page.locator('dialog.vp3-education');
    const fit=async()=>assert.ok(await dialog.evaluate(el=>el.clientWidth>0&&el.scrollWidth<=el.clientWidth+1));
    await click('View suggestion in Education');await click('Try for a week');
    await dialog.getByText('Trying examples first').waitFor();await fit();
    assert.equal(await page.locator('[data-chat-conversation-id="12"] button').count(),0);
    await click('Close');state=trials.reviewPost;
    await page.evaluate(()=>window.VP3Discovery.refresh());
    await click('Review trial in Education');await fit();
    await click('Save review to Knowledge');await dialog.getByText(/Saved in Knowledge/).waitFor();
    await click('Only after a missed answer');await dialog.getByText('Examples after a missed answer').waitFor();await fit();
    assert.deepEqual(sent,['education_open','education_try_order','education_home','education_file_order','education_modify_order']);
    assert.deepEqual(errors,[]);await page.close();
    console.log('PASS',width,'private feed, seven-day trial, review, filing and modified order');
  }
  for(const width of [320,414,1360]){
    const page=await browser.newPage({viewport:{width,height:820}});
    const errors=[],writes=[];
    page.on('pageerror',e=>errors.push(e.message));page.setDefaultTimeout(6500);
    const saved={education:homes.education.startHome.home,curiosity:homes.curiosity.startHome.home};
    let conflict=false;
    await page.route(origin+'/**',async route=>{
      const req=route.request();
      if(req.method()==='GET')return route.fulfill({contentType:'text/html',body:'<!doctype html><meta name="viewport" content="width=device-width"><main id="chatThread" data-view="chat"></main><div id="chatComposerShell"></div>'});
      const data=req.postDataJSON(),kind=data.action==='read'?'curiosity':data.action==='education_home'?'education':data.kind;
      const f=homes[kind];
      assert.equal(data.owner,1);assert.equal(data.agent,7);assert.equal(data.cid,11);
      assert.equal(req.headers()['x-vp3-working-attention'],'owner');
      if(data.action==='read'||data.action==='education_home')return route.fulfill({json:{ok:true,state:{...f.startHome,home:saved[kind]}}});
      assert.equal(data.action,'personal_home');assert.equal(data.scope,f.startHome.scope);
      assert.equal(data.stamp,saved[kind].stamp);assert.equal(data.home_revision,data.operation==='load'?0:saved[kind].revision);
      writes.push([kind,data.operation]);
      if(conflict){
        conflict=false;saved[kind]=f.savedHome.home;
        return route.fulfill({status:409,json:{ok:false}});
      }
      const state={save:saved[kind].revision===0?f.savedHome:f.againHome,undo:f.undoHome,reset:f.resetHome,load:f.savedHome}[data.operation];
      if(data.operation==='save')assert.deepEqual(data.layout,state.home.layout);
      else assert.ok(!Object.hasOwn(data,'layout'));
      saved[kind]=state.home;
      return route.fulfill({json:{ok:true,state}});
    });
    await page.goto(origin+'/chat.php');
    await page.evaluate(()=>{
      window.STONEFELLOW_CHAT={userId:1,agentId:7,csrf:'fixture',workingAttentionBinding:'owner'};
      window.STONEFELLOW_NOTIFICATION_DRAWER={discoveryEndpoint:'/api/agent-discovery-v1.php'};
      window.STONEFELLOW_CHAT_CONTINUITY_V87={conversationId:()=>11};
    });
    for(const file of ['agent-discovery-v1','agent-education-v1']){
      await page.addStyleTag({content:readFileSync(file+'.css','utf8')});
      await page.addScriptTag({content:readFileSync(file+'.js','utf8')});
    }
    for(const [kind,title,moved,fold] of [['education','Education','Quick start','My exercises'],['curiosity','Curiosity','Automatic activities','Learning goal']]){
      const f=homes[kind],start=writes.length;
      const dialog=page.locator(kind==='education'?'dialog.vp3-education':'dialog.vp3-discovery:not(.vp3-education)');
      const cards=dialog.locator('.vp3-home-cards');
      const click=name=>dialog.getByRole('button',{name,exact:true}).click();
      const show=async()=>{
        await page.evaluate(k=>k==='education'?window.VP3Education.open():window.VP3Discovery.open(),kind);
        await cards.waitFor();
      };
      const check=async(layout,inert=false)=>{
        const actual=await cards.evaluate(el=>({
          order:[...el.children].map(n=>n.dataset.homeSection),
          collapsed:[...el.querySelectorAll(':scope > details:not([open])')].map(n=>n.dataset.homeSection),
          compact:el.classList.contains('is-compact')
        }));
        assert.deepEqual(actual,layout);assert.equal(await cards.evaluate(el=>el.inert),inert);
        assert.ok(await dialog.evaluate(el=>el.clientWidth>0&&el.scrollWidth<=el.clientWidth+1));
      };
      const edit=async()=>{
        await click('Customize '+title);
        await click('Move '+moved+' up');
        await dialog.getByLabel('Expand '+fold+' on open').uncheck();
        await dialog.getByLabel('Compact spacing').check();
        await check(f.savedHome.home.layout,true);
      };
      await show();await check(f.startHome.home.layout);
      const topic=dialog.getByLabel('Focus topic');
      if(kind==='curiosity')await topic.fill('Unsaved topic');
      await edit();await click('Cancel');await check(f.startHome.home.layout);
      assert.equal(writes.length,start);
      if(kind==='curiosity')assert.equal(await topic.inputValue(),'Unsaved topic');
      await edit();conflict=width===414;
      await click('Save layout');
      if(width===414){
        await dialog.getByText(/Could not confirm this layout/).waitFor();
        await check(f.savedHome.home.layout,true);
        assert.ok(await dialog.getByRole('button',{name:'Save layout'}).isDisabled());
        await click('Reload layout');
      }
      await dialog.getByText(/Latest layout loaded|Layout saved for this agent/).waitFor();
      await check(f.savedHome.home.layout);
      if(kind==='curiosity')assert.equal(await topic.inputValue(),'Unsaved topic');
      // A queued close event must not clear a reopened dialog or expose the prior view.
      const stale=await dialog.evaluate((el,k)=>{
        el.close();
        if(k==='education')window.VP3Education.open();else void window.VP3Discovery.open();
        return !!el.querySelector('.vp3-home-cards');
      },kind);
      assert.equal(stale,false);
      await cards.waitFor();await check(f.savedHome.home.layout);
      await cards.locator('details > summary').first().click();
      await cards.locator('details[open]').first().waitFor();
      await click('Customize '+title);await click('Undo last save');await check(f.undoHome.home.layout,true);
      await click('Restore layout');await dialog.getByText('Layout saved for this agent.').waitFor();
      await check(f.undoHome.home.layout);
      await edit();await click('Save layout');await dialog.getByText('Layout saved for this agent.').waitFor();
      await click('Customize '+title);await click('Reset to defaults');await click('Save defaults');
      await dialog.getByText('Layout saved for this agent.').waitFor();
      await check(f.resetHome.home.layout);
      assert.deepEqual(writes.slice(start),['save',...(width===414?['load']:[]),'undo','save','reset'].map(op=>[kind,op]));
      await click('Close');
      console.log('PASS',width,title,'custom layout, inert preview, drafts, cancel, save, reopen, undo and reset');
    }
    assert.deepEqual(errors,[]);await page.close();
  }
  await testDirectory(browser);
}finally{await browser.close();}
