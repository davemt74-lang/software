import assert from 'node:assert/strict';
import {chromium} from 'playwright';
import {readFileSync} from 'node:fs';

const browser=await chromium.launch({executablePath:process.env.PLAYWRIGHT_CHROMIUM_EXECUTABLE_PATH||undefined});
try {
  for(const [width,kind] of [[320,'lab'],[390,'visual'],[1280,'story']]){
    const page=await browser.newPage({viewport:{width,height:800},timezoneId:'America/Phoenix'});
    page.setDefaultTimeout(7000);
    const errors=[],writes=[];
    page.on('pageerror',e=>errors.push(e.message));
    const state={owner:1,agent:7,cid:11,scope:'v1',revision:2,responses:[],focus:null,goal:null,paused:false,
      trial:{id:'idea',from:['chat','tasks'],lesson:{learn_about_owner:'Do you like to hear the room?',share:'Direct sound changes with distance.',
        learning_goal:'How can I record clearer vocals?',teach:'Compare different positions.'},
        activity:{kind,title:'Try a recording setup',topic:'Home recording',why:'Compare room sound.',question:'Which arrangement would you test?',
          choices:[{label:'Close',result:'Try a pop filter.',ratings:[9,2]},{label:'Far',result:'Compare echoes.',ratings:[2,9]}],
          axes:['Clarity','Space'],background:'#1D3342',shapes:[['ellipse',110,115,150,150,0,'#DD7733'],['triangle',275,230,550,150,0,'#32604A'],['rect',300,335,600,50,0,'#13305A']]}}};
    const questions=Array.from({length:7},(_,i)=>({message_id:i+1,conversation_id:11,question:'Question '+(i+1),
      result_url:'/chat.php?agent=7&conversation_id=11&message_id='+(i+1)}));
    const top={owner_user_id:1,agent_id:7,conversation_id:11,state:'ready',working_attention_binding:'session',contract:'vp3.top-of-mind.v1',
      items:[],specialists:[{id:'tasks',state:'waiting_reply',open_engagements:questions.slice(0,6)},{id:'gmail',state:'ready',open_engagements:[questions[6]]}],
      decisions:[7,2,1,3,4,5,6].map(id=>({id,why:id===7?'High priority':'Awaiting your reply',specialists:[id===7?'gmail':'tasks']})),
      catchup:{items:[{name:'Gmail',count:2,first:7}]},discovery:{focus:'Recording',ready:true}};
    await page.route('**/*',async route=>{
      const req=route.request(),path=new URL(req.url()).pathname;
      if(path==='/chat.php')return route.fulfill({contentType:'text/html',body:'<!doctype html><meta name="viewport" content="width=device-width"><main id="chatThread" data-view="chat"></main><div id="chatComposerShell"></div><div id="feed"></div>'});
      if(path==='/api/agent-top-of-mind-v1.php')return route.fulfill({json:{ok:true,state:{...top,observed_at:new Date().toISOString()}}});
      if(path==='/media-library-file-v86.php')return route.fulfill({contentType:'image/svg+xml',body:'<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 30 20"><circle cx="12" cy="10" r="7" fill="green"/></svg>'});
      if(path==='/api/chat-image-studio-v1.php'){
        const picture={id:15,available:true,media_type:'photo',url:'/media-library-file-v86.php?id=15',source:'openai_image'};
        const generation={id:'a'.repeat(36),job_id:23,conversation_id:11,title:'Night lights',prompt:'Private example prompt',status:'completed',count:1,asset:picture,assets:[picture]};
        return route.fulfill({json:{ok:true,state:{owner_user_id:1,agent_id:7,conversation_id:11,working_attention_binding:'session',contract:'vp3.image-studio.v1',source_revision:'1'.repeat(64),sources:[],generations:[generation,{...generation,id:'b'.repeat(36),conversation_id:12}],next_before:null,brainstorm:null}}});
      }
      assert.equal(path,'/api/agent-discovery-v1.php');
      const body=req.postDataJSON();
      assert.equal(req.headers()['x-vp3-working-attention'],'session');
      assert.equal(body.csrf_token,'csrf');assert.equal(body.cid,11);
      if(body.action!=='read'){
        assert.equal(body.scope,state.scope);assert.equal(body.revision,state.revision);
        state.revision++;writes.push(body);
        if(body.action==='answer'){
          state.responses=[{id:'idea',topic:'Home recording',title:'Try a recording setup',choice:'Close',answer:body.answer}];state.trial=null;
        }
        if(body.action==='forget')state.responses=[];
        if(body.action==='focus')state.focus={topic:body.topic,until:0};
        if(body.action==='pause')state.paused=true;
      }
      return route.fulfill({json:{ok:true,state}});
    });
    await page.goto('http://vp3.test/chat.php');
    await page.evaluate(()=>{
      window.STONEFELLOW_CHAT={userId:1,agentId:7,csrf:'csrf',workingAttentionBinding:'session'};
      window.STONEFELLOW_NOTIFICATION_DRAWER={topOfMindEndpoint:'/api/agent-top-of-mind-v1.php',discoveryEndpoint:'/api/agent-discovery-v1.php'};
      window.STONEFELLOW_CHAT_CONTINUITY_V87={conversationId:()=>11,stageSpecialistPrompt:(prompt,cid)=>{window.staged={prompt,cid};return true;}};
    });
    for(const basename of ['agent-discovery-v1','agent-top-of-mind-v1']){
      await page.addStyleTag({content:readFileSync(basename+'.css','utf8')});
      await page.addScriptTag({content:readFileSync(basename+'.js','utf8')});
    }
    await page.evaluate(()=>window.VP3TopOfMindFeedV1.mount(document.getElementById('feed'),true));
    const ranked=page.locator('.vp3-decisions ul').first().locator('li');
    await ranked.first().waitFor();
    assert.equal(await ranked.count(),5);assert.match(await ranked.first().innerText(),/Question 7/);
    await page.getByText('Show 2 more').click();
    assert.equal(await page.locator('.vp3-decisions li:visible').count(),7);
    assert.match(await page.locator('.vp3-decision-recap a').getAttribute('href'),/message_id=7/);
    const panel=page.locator('.vp3-discovery');
    const click=name=>panel.getByRole('button',{name,exact:true}).click();
    await page.locator('.vp3-d-bar button:first-child').click();
    await panel.getByText('Why this idea?').click();
    await panel.getByText('Based on Your Chat + Tasks & Lists').waitFor();
    assert.ok(await panel.evaluate(p=>p.scrollWidth<=p.clientWidth+1));
    if(kind==='visual'){
      const rgba=await panel.locator('canvas').evaluate(c=>[...c.getContext('2d').getImageData(220,230,1,1).data]);
      assert.deepEqual(rgba,[221,119,51,255]);
    }
    if(kind==='lab'){
      const weights=panel.getByRole('slider');
      await weights.first().press('End');await weights.last().press('Home');
      assert.match(await panel.locator('.vp3-d-choices button').first().innerText(),/90%/);
    }
    await panel.locator('.vp3-d-choices button').first().click();
    await panel.getByText('Try a pop filter.').waitFor();assert.equal(writes.length,0);
    await click('More like this');await panel.getByText('Teach me',{exact:true}).waitFor();
    assert.equal(writes[0].choice,0);
    if(kind==='lab')assert.deepEqual(writes[0].weights,[10,0]);
    await click('Teach me');await panel.waitFor({state:'hidden'});
    assert.match((await page.evaluate(()=>window.staged)).prompt,/Teach me this/);assert.equal(writes.length,1);
    await page.locator('.vp3-d-bar button:first-child').click();await click('Forget');await panel.getByText('No reactions saved.').waitFor();
    await panel.getByLabel('Focus topic').fill('VP3 Cloud');
    await click('Set focus');await panel.getByText('VP3 Cloud',{exact:true}).waitFor();
    await click('Close');
    await page.evaluate(()=>{
      window.VP3_IMAGE_STUDIO_V1={endpoint:'/api/chat-image-studio-v1.php',csrf:'csrf',ownerKey:'1',agentId:7,workingAttentionBinding:'session'};
      document.body.append(Object.assign(document.createElement('div'),{id:'gallery',className:'vp3-chat-specialist-activity'}));
    });
    await page.addStyleTag({content:readFileSync('chat-image-studio-v1.css','utf8')});
    await page.addScriptTag({content:readFileSync('chat-image-studio-v1.js','utf8')});
    await page.evaluate(()=>{window.VP3ImageStudio.mountWorkspace(document.getElementById('gallery'),()=>({owner:1,agent:7,cid:11,hasChat:true,binding:'session'}),()=>{});});
    const imagePanel=page.locator('.vp3-d-image');
    await imagePanel.waitFor();
    assert.equal(await imagePanel.count(),1);
    await imagePanel.getByText('What caught your eye?').click();
    const prior=writes.length;
    await imagePanel.getByLabel('Image reaction').selectOption('composition');
    assert.equal(writes.length,prior);
    await imagePanel.getByText('Share with Curiosity').click();
    await imagePanel.getByText(/Saved. Edit or forget/).waitFor();
    assert.deepEqual([writes.at(-1).action,writes.at(-1).asset,writes.at(-1).aspect],['image_reaction',15,'composition']);
    assert.ok(!JSON.stringify(writes).includes('Private example prompt'));
    console.log('PASS finished image feedback',width);
    await page.locator('.vp3-d-bar button:first-child').click();
    await click('Pause activities');await panel.getByText('Resume activities').waitFor();
    await page.evaluate(()=>{window.VP3ParticipantContinuity={selectedContext:()=>({id:1})};window.dispatchEvent(new Event('vp3:participant-selection-changed'));});
    await panel.waitFor({state:'hidden'});assert.equal(await page.locator('.vp3-d-bar').isVisible(),false);
    assert.deepEqual(errors,[]);
    console.log('PASS',width,kind,'ranking, confirmed feedback, exact handoff, owner controls, private scope');
    await page.close();
  }
}finally{await browser.close();}
