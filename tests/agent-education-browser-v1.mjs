import assert from 'node:assert/strict';
import {execFileSync} from 'node:child_process';
import {readFileSync} from 'node:fs';
import {chromium} from 'playwright';
const result=execFileSync('php',['tests/agent-education-v1.php','--emit-education'],{encoding:'utf8'});
const fixture=JSON.parse(result.match(/^EDUCATION_JSON=(.+)$/m)[1]);
const origin='https://education.test';
const browser=await chromium.launch({executablePath:process.env.PLAYWRIGHT_CHROMIUM_EXECUTABLE_PATH||undefined});
try{
  for(const [width,deep] of [[320,true],[390,false],[1280,true]]){
    const page=await browser.newPage({viewport:{width,height:820}});
    const errors=[],writes=[];let last=fixture.open;
    page.on('pageerror',e=>errors.push(e.message));page.setDefaultTimeout(7000);
    await page.route(origin+'/**',async route=>{
      const req=route.request(),path=new URL(req.url()).pathname;
      if(path==='/chat.php')return route.fulfill({contentType:'text/html',body:'<!doctype html><meta name="viewport" content="width=device-width"><main id="chatThread" data-view="chat"></main><div id="chatComposerShell"></div>'});
      assert.equal(path,'/api/agent-discovery-v1.php');
      assert.equal(req.headers()['x-vp3-working-attention'],'owner');
      const data=req.postDataJSON();
      assert.equal(data.cid,11);assert.equal(data.agent,7);
      let state=data.action==='read'?fixture.read:data.action==='education_home'?fixture.home:last;
      if(!['read','education_home','education_open'].includes(data.action)){
        assert.equal(data.scope,last.scope);assert.equal(data.version,last.item.version);
        assert.equal(data.knowledge,last.item.id);
        if(data.action==='education_practice'){
          assert.deepEqual(data.values,[8,120]);assert.equal(data.choice,1);state=fixture.practice;
        }else if(data.action==='education_check')state=data.prediction===-100?fixture.missed:fixture.right;
        else{assert.equal(data.action,'education_apply');assert.equal(data.reflection,fixture.apply.item.progress.reflection);state=fixture.apply;}
        last=state;writes.push(data);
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
    if(!deep){await page.locator('.vp3-edu-open').click();await click('Continue');}
    await panel.getByRole('slider',{name:'Bars'}).press('End');
    await click('Fast');assert.equal(writes.length,0);
    await click('Save practice');
    await panel.getByText('Latest practice').waitFor();
    await panel.getByLabel('Your prediction').fill('-100');await click('Check answer');
    await panel.getByText('Worked answer',{exact:true}).waitFor();
    await panel.getByText('Guided practice',{exact:true}).waitFor();
    assert.equal(await panel.locator('textarea').count(),0);
    await panel.getByLabel('Your prediction').fill(String(fixture.right.item.progress.last_check.answer));await click('Check answer');
    await panel.getByLabel('How I will use this').fill(fixture.apply.item.progress.reflection);await click('Finish exercise');
    await panel.getByText('Completed',{exact:true}).first().waitFor();
    await panel.getByRole('button',{name:'Update application'}).waitFor();
    assert.ok(await panel.evaluate(p=>p.scrollWidth<=p.clientWidth+1));
    await page.evaluate(()=>window.dispatchEvent(new CustomEvent('vp3:specialist-management-updated',{detail:{state:{specialists:[{id:'education',active:true}]}}})));
    assert.ok(await panel.isVisible());
    await page.evaluate(()=>{window.VP3ParticipantContinuity={selectedContext:()=>({id:2})};window.dispatchEvent(new Event('vp3:participant-selection-changed'));});
    assert.equal(await panel.isVisible(),false);
    assert.deepEqual(errors,[]);assert.equal(writes.length,4);
    console.log('PASS',width,deep?'Knowledge link':'dashboard','practice, wrong/correct, apply, private reset');
    await page.close();
  }
}finally{await browser.close();}
