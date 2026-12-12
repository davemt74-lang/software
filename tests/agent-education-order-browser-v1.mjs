import assert from 'node:assert/strict';
import {execFileSync} from 'node:child_process';
import {readFileSync} from 'node:fs';
import {chromium} from 'playwright';
const result=execFileSync('php',['tests/agent-education-order-v1.php','--emit-order'],{encoding:'utf8'});
const fixture=JSON.parse(result.match(/^ORDER_JSON=(.+)$/m)[1]);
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
      await panel.getByText('Worked example',{exact:true}).waitFor();
      await page.waitForFunction(()=>!document.querySelector('dialog.vp3-education').textContent.includes('Preview change'));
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
}finally{await browser.close();}
