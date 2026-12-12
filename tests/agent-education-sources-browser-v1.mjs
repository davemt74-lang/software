import assert from 'node:assert/strict';
import {execFileSync} from 'node:child_process';
import {readFileSync} from 'node:fs';
import {chromium} from 'playwright';
const output=execFileSync('php',['tests/agent-education-signals-v1.php','--emit-signals'],{encoding:'utf8'});
const signals=JSON.parse(output.match(/^SIGNALS_JSON=(.+)$/m)[1]);
const workshops=JSON.parse(execFileSync('php',['tests/agent-education-workshops-v1.php','--emit-workshops'],
  {encoding:'utf8'}).match(/^WORKSHOP_JSON=(.+)$/m)[1]);
const origin='https://lessons.test';
const browser=await chromium.launch({executablePath:process.env.PLAYWRIGHT_CHROMIUM_EXECUTABLE_PATH||undefined});
try{
  for(const [width,example] of [[320,false],[390,false],[1280,false],[320,true],[1280,true]]){
    const fixture=example?{...workshops,video:workshops.read,sources:workshops.home}:signals;
    const page=await browser.newPage({viewport:{width,height:800}});page.setDefaultTimeout(7000);
    let created=false,revoked=false,sends=0;
    const faults=[];page.on('pageerror',error=>faults.push(error.message));
    const picked=fixture.sources.sources?.find(s=>s.type==='YouTube · played');
    const before={...fixture.video,revision:fixture.sources.revision,trial:null};
    await page.route('**/*',async route=>{
      const req=route.request(),url=new URL(req.url());
      if(req.resourceType()==='image')return route.fulfill({status:204});
      assert.equal(url.origin,origin);
      if(url.pathname==='/chat.php')return route.fulfill({contentType:'text/html',body:'<!doctype html><meta name="viewport" content="width=device-width"><main id="chatThread" data-view="chat"></main><div id="chatComposerShell"></div>'});
      assert.equal(url.pathname,'/api/agent-discovery-v1.php');
      const data=req.postDataJSON();
      assert.equal(data.cid,11);assert.equal(data.owner,1);assert.equal(data.agent,7);
      let state;
      if(data.action==='read'){
        state=created?structuredClone(fixture.video):before;
        if(revoked)delete state.trial.material;
      }else if(data.action==='education_home')state=created?fixture.home:{...fixture.home,active:null,revision:before.revision};
      else if(data.action==='education_status')state=fixture.status;
      else if(example){
        assert.equal(data.action,'education_workshop');assert.equal(data.family,'media');assert.equal(data.pick,undefined);
        assert.equal(data.revision,before.revision);assert.equal(data.scope,before.scope);
        created=true;state=fixture.receipt;sends++;
      }else if(data.action==='education_sources')state=fixture.sources;
      else{
        assert.equal(data.action,'education_create');
        assert.equal(data.kind,'snippet');assert.equal(data.topic,'');assert.equal(data.family,'media');
        assert.equal(data.pick,picked.key);assert.equal(data.revision,before.revision);
        assert.equal(data.scope,before.scope);assert.ok(!req.postData().includes('Mic placement'));
        created=true;state=fixture.receipt;sends++;
      }
      return route.fulfill({json:{ok:true,state}});
    });
    await page.goto(origin+'/chat.php');
    await page.evaluate(message=>{
      window.STONEFELLOW_CHAT={userId:1,agentId:7,csrf:'fixture',workingAttentionBinding:'owner'};
      window.STONEFELLOW_NOTIFICATION_DRAWER={discoveryEndpoint:'/api/agent-discovery-v1.php'};
      window.STONEFELLOW_CHAT_CONTINUITY_V87={conversationId:()=>11,syncConversation:async cid=>{
        const post=document.createElement('article');
        Object.assign(post.dataset,{vp3DiscoveryPost:'1',chatMessageId:message,chatMessageRole:'assistant',chatConversationId:cid});
        document.getElementById('chatThread').append(post);
        window.dispatchEvent(new CustomEvent('vp3:chat-message-persisted',{detail:{agentId:7,element:post}}));
      }};
    },fixture.receipt.created);
    for(const name of ['chat-youtube-v1','agent-discovery-v1','agent-education-v1']){
      if(name!=='chat-youtube-v1')await page.addStyleTag({content:readFileSync(name+'.css','utf8')});
      await page.addScriptTag({content:readFileSync(name+'.js','utf8')});
    }
    const panel=page.locator('dialog.vp3-education'),click=name=>panel.getByRole('button',{name,exact:true}).click();
    await page.locator('.vp3-edu-open').click();
    if(example){
      await click('Check delivery');
      await panel.getByText('Automatic invitations',{exact:true}).waitFor();
      await panel.getByText('Learning reviews',{exact:true}).waitFor();
      await panel.getByText(/Delivered to Chat · Message/).first().waitFor();
      assert.equal(sends,0);
      await click('Back to exercises');
      await panel.locator('article').filter({hasText:'Cut a video to the beat'}).getByRole('button',{name:'Post example'}).click();
      await click('Return to Chat');
      const cut=page.locator('#chatThread .vp3-d-activity');
      await cut.getByText('Cut a video to the beat',{exact:true}).waitFor();
      assert.match(await cut.locator('.vp3-d-total').innerText(),/shot\s+4$/);
      await cut.getByRole('slider',{name:'Tempo in BPM'}).press('Home');
      assert.match(await cut.locator('.vp3-d-total').innerText(),/shot\s+8$/);
      assert.equal(sends,1);assert.deepEqual(faults,[]);
      console.log('PASS Delivery check and one-click interactive exercise at '+width+'px');
      await page.close();continue;
    }
    await click('New exercise');
    await panel.getByRole('heading',{name:'Build an exercise'}).waitFor().catch(async error=>{
      console.error('Education form',await panel.innerText(),faults);throw error;
    });
    await panel.getByRole('combobox',{name:'Specialist',exact:true}).selectOption('media');
    await panel.getByRole('combobox',{name:'Starting point',exact:true}).selectOption(picked.key);
    await panel.getByRole('combobox',{name:'Activity format',exact:true}).selectOption('snippet');
    await panel.getByText('Mic placement',{exact:true}).first().waitFor();
    assert.equal(await page.locator('iframe').count(),0);
    assert.ok(await panel.evaluate(el=>el.scrollWidth<=el.clientWidth+1),'No horizontal scroll at '+width);
    await click('Build and post in Chat');await click('Return to Chat');
    const chat=page.locator('#chatThread');
    await chat.getByRole('button',{name:'Watch in Chat'}).click();
    await chat.getByRole('button',{name:'Play in Chat · Mic placement'}).waitFor();
    assert.equal(await chat.locator('iframe').count(),0);
    assert.equal(await chat.locator('.vp3-d-activity').count(),1);
    assert.equal(sends,1);
    revoked=true;
    await page.evaluate(()=>window.VP3Discovery.refresh());
    await chat.locator('.edu-material').waitFor({state:'detached'});
    assert.equal(await chat.locator('.vp3-d-activity').count(),1);
    await page.locator('.vp3-edu-open').click();await panel.getByText('Open current exercise',{exact:true}).waitFor();
    assert.equal(await panel.getByText('New exercise',{exact:true}).count(),0);
    assert.deepEqual(faults,[]);await page.close();
    console.log('PASS Education posts once, mounts native video on demand, removes revoked media and preserves practice at '+width+'px');
  }
}finally{await browser.close();}
