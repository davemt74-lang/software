import assert from 'node:assert/strict';
import {spawn,execFileSync} from 'node:child_process';
import {createInterface} from 'node:readline';
import {readFileSync} from 'node:fs';

import {createRequire} from 'node:module';
const {chromium,webkit}=createRequire(import.meta.url)(process.env.VP3_PLAYWRIGHT_MODULE||'playwright');
const bin=process.env.VP3_PHP_BINARY||'php';
const preferences=process.argv.includes('--preferences');
const plans=process.argv.includes('--plans');
const library=process.argv.includes('--strategies');
const output=execFileSync(bin,['tests/phone-work-v1.php','--learning','--decisions','--samples'],{encoding:'utf8'});
const sample=JSON.parse(output.split('\n').find(s=>s.startsWith('DECISION_SAMPLES=')).slice('DECISION_SAMPLES='.length));
const browser=process.env.VP3_REPLY_WEBKIT?await webkit.launch():await chromium.launch({
  headless:true,args:['--no-sandbox'],executablePath:process.env.PLAYWRIGHT_CHROMIUM_EXECUTABLE_PATH||undefined
});
async function decisions(){
  // Launch the directory against its isolated fixture. Replay real phone
  // board responses from the separate project suite at the API boundary.
  let state;
  const live=library||plans||preferences?spawn(bin,['tests/phone-work-v1.php','--learning','--decisions','--strategies',...(preferences?['--preferences','--preference-browser']:plans?['--plans','--plan-browser']:['--library-browser'])],{stdio:['pipe','pipe','inherit']}):null;
  const events=live?createInterface({input:live.stdout})[Symbol.asyncIterator]():null;
  const exchange=async payload=>{
    live.stdin.write(JSON.stringify(payload)+'\n');
    const answer=JSON.parse((await events.next()).value);
    assert.equal(answer.ok,true,JSON.stringify(answer));return answer.result;
  };
  const php=spawn(bin,['tests/agent-discovery-directory-browser-v1.php'],{stdio:['pipe','pipe','inherit']});
  const lines=createInterface({input:php.stdout})[Symbol.asyncIterator]();
  const next=async()=>JSON.parse((await lines.next()).value);
  const pages=[],errors=[],writes=[];
  let queue=Promise.resolve();
  const send=data=>queue=queue.then(()=>{php.stdin.write(JSON.stringify(data)+'\n');return next();});
  const dialog=p=>p.locator('dialog.vp3-specialist-homes');
  const launch=p=>p.getByRole('button',{name:'My specialists',exact:true}).click();
  const click=(p,name)=>dialog(p).getByRole('button',{name,exact:true}).click();
  const entry=(p,id)=>dialog(p).locator('[data-specialist="'+id+'"]');
  const fit=async p=>assert.equal(await dialog(p).evaluate(n=>n.scrollWidth<=n.clientWidth&&
    document.documentElement.scrollWidth<=innerWidth&&n.getBoundingClientRect().width<=innerWidth),true);
  async function visit(engine,width){
    const p=await engine.newPage({viewport:{width,height:820}});
    pages.push(p);p.setDefaultTimeout(14000);p.on('pageerror',e=>errors.push(e.message));
    await p.route('**/*',async route=>{
      const req=route.request(),url=new URL(req.url());
      if(url.origin!=='https://cloud.test')return route.abort();
      if(url.pathname==='/chat.php')return route.fulfill({contentType:'text/html',body:
        '<!doctype html><meta charset="utf-8"><meta name="viewport" content="width=device-width"><div class="chat-app"><aside class="chat-sidebar" id="chatSidebar"></aside><main class="chat-main"><div id="chatThread" class="chat-thread" data-view="chat"></div><div class="chat-composer-shell" id="chatComposerShell"><form class="chat-composer"><textarea id="chatInput"></textarea></form></div></main></div>'});
      if(['/agent-discovery-tools-v1.js','/agent-project-planner-v1.js','/agent-preferences-v1.js'].includes(url.pathname))return route.fulfill({path:'.'+url.pathname,contentType:'text/javascript'});
      if(req.resourceType()==='stylesheet'&&/^\/[a-z0-9-]+\.css$/.test(url.pathname))return route.fulfill({path:'.'+url.pathname});
      if(['font','image'].includes(req.resourceType()))return route.abort();
      assert.equal(url.pathname,'/api/agent-discovery-v1.php');
      assert.equal(req.headers()['x-vp3-working-attention'],'owner');
      const data=req.postDataJSON();
      assert.ok(['read','home_directory','personal_home','specialist_dashboard','specialist_learning','education_home'].includes(data.action));
      if(preferences&&data.operation==='preferences'){
        const state=await exchange(data);
        return route.fulfill({json:{ok:true,state:{owner:data.owner,cid:data.cid,agent:data.agent,scope:data.scope,preferences:state}}});
      }
      if(plans&&data.operation==='plans'){
        const plans=await exchange(data);
        return route.fulfill({json:{ok:true,state:{owner:data.owner,cid:data.cid,agent:data.agent,scope:data.scope,plans}}});
      }
      if(library&&data.operation==='strategies'){
        const strategies=await exchange(data);
        return route.fulfill({json:{ok:true,state:{owner:data.owner,cid:data.cid,agent:data.agent,scope:data.scope,strategies}}});
      }
      if(data.operation==='improvements'){
        if(data.decision!=='review'){
          writes.push(data);
          assert.equal(data.confirmed,true);
          assert.equal(data.revision,state.revision);
          assert.equal(data.token,state.items[0].token);
          if(data.decision==='goal')state=data.goal==='auto'?sample.ready9:sample.personal9;
          if(data.decision==='compare')state=sample.test9;
          if(data.decision==='adopt')state=sample.adopted9;
          if(data.decision==='stop')state=sample.quiet9;
        }
        const improvements=data.decision==='draft'?{draft:sample.armDrafts.B}:state;
        return route.fulfill({json:{ok:true,state:{owner:data.owner,cid:data.cid,agent:data.agent,scope:data.scope,improvements}}});
      }
      const json=await send(data);
      return route.fulfill({json,status:json.ok?200:json.status||500});
    });
    await p.goto('https://cloud.test/chat.php');
    await p.evaluate(()=>{
      window.STONEFELLOW_CHAT={userId:1,agentId:7,csrf:'fixture',workingAttentionBinding:'owner'};
      window.STONEFELLOW_NOTIFICATION_DRAWER={discoveryEndpoint:'/api/agent-discovery-v1.php'};
      window.calls=[];
      window.VP3PhoneDelegationV1={projectTrial:(scope,draft)=>{window.draft=draft;return true;}};
      window.STONEFELLOW_CHAT_CONTINUITY_V87={conversationId:()=>11,stageSpecialistPrompt:(text,id)=>{
        if(id!==11||document.querySelector('#chatInput').value)return false;
        document.querySelector('#chatInput').value=text;return true;
      }};
      window.VP3AgentActivityHub={openSpecialist:id=>{calls.push(id);return true;}};
      window.VP3PhoneWorkspaceV1={openOperator:()=>{calls.push('operator');return true;}};
      window.VP3SpecialistManagement={open:id=>{calls.push('settings-'+id);return true;}};
    });
    for(const name of ['chat','chat-header-ui','chat-tools','stonefellow-ui']){
      await p.addStyleTag({content:readFileSync(name+'.css','utf8')});
    }
    for(const name of ['chat-specialist-rail-v1','agent-discovery-v1','agent-education-v1']){
      if(!name.includes('rail'))await p.addStyleTag({content:readFileSync(name+'.css','utf8')});
      await p.addScriptTag({content:readFileSync(name+'.js','utf8')});
    }
    await p.locator('.vp3-specialists-open').waitFor();
    assert.equal(await p.locator('.vp3-d-bar').evaluate(n=>[...n.children].every(b=>b.scrollWidth<=b.clientWidth||
      b.textContent.startsWith('Focus · ')||b.textContent.startsWith('Explore · '))),true,'Three visible shortcuts');
    await launch(p);await entry(p,'tasks').waitFor();await fit(p);
    return p;
  }
  try{
    await next();
    if(live)for(;;){const line=await events.next();assert.ok(!line.done,'Could not seed the project comparison');if(line.value==='READY')break;}
    for(const width of [320,390,1100]){
      state=sample.initial9;
      const p=await visit(browser,width),box=dialog(p);
      await click(p,'Improvements');
      if(preferences){
        await exchange({seed:true});
        const shot=async name=>{if(process.env.VP3_PROJECT_SCREENSHOTS)await p.screenshot({path:process.env.VP3_PROJECT_SCREENSHOTS+'/'+name+'-'+width+'.png'});};
        await click(p,'What my agent has learned');
        const card=box.locator('[data-preference="length"]'),pick=card.getByLabel('Answer length');
        const action=name=>card.getByRole('button',{name,exact:true}).click();
        await card.getByText('Suggested · Short answers',{exact:true}).waitFor();
        await fit(p);await shot('suggestion');
        await card.getByText('Review evidence',{exact:true}).click();
        await card.getByText('Chat corrections · 2',{exact:true}).waitFor();
        assert.doesNotMatch(await box.innerText(),/89123|88123|54321/);
        await action('Preview');await action('Cancel');
        assert.equal((await exchange({})).used,0);
        await action('Preview');await card.getByText('Default → Short answers',{exact:true}).waitFor();
        await fit(p);await shot('preview');
        await pick.selectOption('detail');
        assert.equal(await card.getByText('Approve preference').count(),0);
        await action('Preview');await action('Approve preference');
        await card.getByText('Active',{exact:true}).waitFor();
        await card.locator('strong').filter({hasText:/^More detail$/}).waitFor();
        p.on('dialog',d=>d.accept());
        await action('Dismiss');await card.getByText(/Dismissed\./).waitFor();
        await click(p,'Refresh');await box.getByText('Recent decisions (2)',{exact:true}).click();
        await box.getByText('Dismissed · Short answers',{exact:true}).waitFor();
        await action('Undo');await card.getByText('Default',{exact:true}).waitFor();
        await action('Preview');await action('Approve preference');
        await card.getByText('Active',{exact:true}).waitFor();
        await click(p,'Pause');await card.getByText('Paused',{exact:true}).waitFor();
        assert.equal(await card.locator('select').count(),0);
        await click(p,'Resume');await card.getByText('Active',{exact:true}).waitFor();
        await fit(p);await action('Forget choice');
        await card.getByText('Default',{exact:true}).waitFor();
        await click(p,'Forget all preferences');await click(p,'Resume');
        await box.getByRole('button',{name:'Pause',exact:true}).waitFor();
        assert.equal((await exchange({})).history.length,0);
        await fit(p);await click(p,'Improvements');await box.getByText('What my agent has learned',{exact:true}).waitFor();
        assert.deepEqual(errors,[]);await p.close();
        console.log('PASS '+width+'px · evidence, preview, edit, approval, dismissal, undo, pause, resume and reset');
        continue;
      }
      if(plans){
        const show=async()=>{
          await click(p,'Project planner');
          await box.getByText('Project workspace',{exact:true}).waitFor();await fit(p);
        };
        const shot=async name=>{if(process.env.VP3_PROJECT_SCREENSHOTS)await p.screenshot({path:process.env.VP3_PROJECT_SCREENSHOTS+'/'+name+'-'+width+'.png'});};
        await show();await click(p,'New project');
        await box.getByLabel('Project goal').fill('Launch a <private> shop '+width);
        await box.getByLabel('Budget in USD (optional)').fill('15');
        await box.getByLabel('Workflow',{exact:true}).selectOption('sequence');
        await fit(p);await shot('setup');
        await click(p,'Preview plan');
        await box.getByLabel('Specialist for step 1',{exact:true}).selectOption('planning');
        await click(p,'Update preview');
        await box.getByRole('button',{name:'Approve plan'}).waitFor();
        assert.equal(await box.getByLabel('Specialist for step 1',{exact:true}).inputValue(),'planning');
        await fit(p);await shot('preview');
        p.once('dialog',d=>d.dismiss());await click(p,'Approve plan');
        assert.equal(await box.locator('progress').count(),0);
        p.on('dialog',d=>d.accept());await click(p,'Approve plan');
        await box.getByText('0 of 7 accepted',{exact:true}).waitFor();await fit(p);await shot('project');
        await p.evaluate(()=>{document.querySelector('#chatInput').value='Unsent';});
        await click(p,'Prepare Chat draft');
        await box.getByText(/Finish your current Chat draft/).waitFor();
        assert.equal(await p.locator('#chatInput').inputValue(),'Unsent');
        await p.evaluate(()=>{document.querySelector('#chatInput').value='';});
        await click(p,'Prepare Chat draft');
        await box.waitFor({state:'detached'});
        assert.match(await p.locator('#chatInput').inputValue(),/^Planning & Scheduling: Routine project.+<private>/);
        await launch(p);await click(p,'Improvements');await show();
        await box.getByText('Record result',{exact:true}).first().click();
        await box.getByLabel('Actual cost in USD').first().fill('18.40');
        await box.getByLabel('I used this specialist’s advice').first().check();
        await click(p,'Accept result');
        await box.getByText('1 of 7 accepted',{exact:true}).waitFor();
        await box.getByText('Recorded spending exceeds the project budget.').waitFor();
        await box.getByText('Flag a blocker',{exact:true}).first().click();
        await box.getByLabel('Reason',{exact:true}).first().selectOption('delay');
        await click(p,'Flag blocker');
        await box.getByText('Waiting for work',{exact:true}).first().waitFor({state:'attached'});
        await box.getByText('Replan unfinished work',{exact:true}).click();
        await click(p,'Review changes');await box.getByText(/Let independent steps/).waitFor();await fit(p);await shot('changes');
        await click(p,'Apply changes');await click(p,'Undo replan');
        await box.getByText('Product launch · One step at a time',{exact:true}).waitFor();
        await click(p,'Pause project');await click(p,'Resume project');
        await box.getByText('End project early',{exact:true}).click();
        await click(p,'End project');
        await box.getByText(/Stopped · \$18.40/).waitFor();
        await fit(p);await click(p,'Forget project history');
        await box.getByText('Project history',{exact:true}).waitFor({state:'detached'});
        assert.deepEqual(errors,[]);await p.close();
        console.log('PASS '+width+'px · approval, draft protection, cost, blocker, replan, undo, pause and forget');
        continue;
      }
      if(library){
        p.on('dialog',d=>d.accept());
        const show=async()=>{await click(p,'Strategy library');await box.getByText('Proven methods',{exact:true}).waitFor();await fit(p);};
        const shot=async name=>{if(process.env.VP3_PROJECT_SCREENSHOTS)await p.screenshot({path:process.env.VP3_PROJECT_SCREENSHOTS+'/'+name+'-'+width+'.png'});};
        await show();await click(p,'Save method');
        await box.getByLabel('Tasks & Lists',{exact:true}).check();
        await box.getByLabel('Planning & Scheduling',{exact:true}).check();
        await box.getByText('Preview adaptation',{exact:true}).last().click();
        await box.getByText(/Check availability, dependencies/).waitFor();await fit(p);await shot('adapt');
        await click(p,'Approve 2 trials');
        const planning=box.locator('[data-role=planning]'),tasks=box.locator('[data-role=tasks]');
        await planning.getByText('Testing',{exact:true}).waitFor();await fit(p);await shot('trials');
        await planning.getByText('Try in Chat',{exact:true}).click();
        const input=planning.getByRole('textbox');
        await input.fill('Review my dates.');
        await p.evaluate(()=>{document.querySelector('#chatInput').value='Existing draft';});
        await planning.getByRole('button',{name:'Prepare Chat draft'}).click();
        await box.getByText(/Finish your current Chat draft/).waitFor();
        assert.equal(await input.inputValue(),'Review my dates.');
        assert.equal(await p.locator('#chatInput').inputValue(),'Existing draft');
        await p.evaluate(()=>{document.querySelector('#chatInput').value='';});
        await planning.getByRole('button',{name:'Prepare Chat draft'}).click();
        await box.waitFor({state:'detached'});
        assert.equal(await p.locator('#chatInput').inputValue(),'Planning & Scheduling: Routine project. Review my dates.');
        const first=await exchange({simulate:1});
        await launch(p);await click(p,'Improvements');await show();
        await click(p,'Read reply');
        await box.getByText('Private reply 54321',{exact:true}).waitFor();
        await click(p,first.arm==='B'?'Helpful':'Needs changes');
        await planning.getByText('Testing',{exact:true}).waitFor();
        await exchange({simulate:11,rate:true});await click(p,'Refresh');
        await planning.getByText('Ready for review',{exact:true}).waitFor();
        await planning.getByText('Review evidence',{exact:true}).click();
        await planning.getByText(/6 wins for B/).waitFor();
        assert.equal(await tasks.getByText('Approve strategy').count(),0);
        await fit(p);await shot('results');await click(p,'Approve strategy');
        await planning.getByText('Approved',{exact:true}).waitFor();
        for(let i=0;i<2;i++){
          assert.equal((await exchange({simulate:1})).arm,'B');await click(p,'Refresh');
          await click(p,'Needs changes');
          await planning.getByText(new RegExp('Since approval .*0/'+(i+1))).waitFor();
        }
        await planning.getByText('Original restored',{exact:true}).waitFor();
        await tasks.getByText('Testing',{exact:true}).waitFor();
        await fit(p);await shot('restored');await click(p,'Clear library');
        await box.getByText('Save method',{exact:true}).waitFor();
        assert.deepEqual(errors,[]);await p.close();
        console.log('PASS '+width+'px · scoped drafts, batch approval, private reply, evidence, adoption, rollback and removal');
        continue;
      }
      const select=box.getByLabel('Project priority');
      await select.selectOption('speed');await click(p,'Save priority');
      await box.getByText('Priority · Speed',{exact:true}).waitFor();
      assert.equal(writes.at(-1).goal,'speed');
      await select.selectOption('auto');await click(p,'Save priority');
      await box.getByText('Priority · Accuracy',{exact:true}).waitFor();
      await box.locator('.vp3-improvement summary').first().click();await fit(p);
      const compare=()=>box.getByRole('button',{name:'Approve A/B test'}).first().click();
      p.once('dialog',d=>d.dismiss());await compare();
      assert.equal(writes.at(-1).decision,'goal');
      p.once('dialog',d=>d.accept());await compare();
      await box.getByText('Start routine project',{exact:true}).waitFor();
      assert.equal(writes.at(-1).option,0);
      assert.equal(await box.getByText('Approve strategy',{exact:true}).count(),0);
      state=sample.rich9;await click(p,'Refresh');
      const routine=box.locator('.vp3-decision').first();
      await routine.locator('summary').click();
      await routine.getByText(/6 wins for B/).waitFor();await fit(p);
      assert.equal(await routine.locator('tr').count(),6);
      assert.equal(await box.getByText('Approve strategy',{exact:true}).count(),1);
      if(process.env.VP3_PROJECT_SCREENSHOTS){
        await routine.scrollIntoViewIfNeeded();
        await p.screenshot({path:process.env.VP3_PROJECT_SCREENSHOTS+'/decision-'+width+'.png'});
      }
      p.once('dialog',d=>d.accept());await click(p,'Approve strategy');
      await click(p,'Use approved strategy');
      await box.waitFor({state:'hidden'});
      assert.equal(writes.at(-1).context,'routine');
      assert.deepEqual(await p.evaluate(()=>window.draft.active.receipt),sample.armDrafts.B.active.receipt);
      state=sample.after9;await launch(p);await click(p,'Improvements');
      await box.getByText(/Routine · Original restored/).waitFor();await fit(p);
      assert.equal(await routine.getByRole('button').count(),0);
      await click(p,'Stop test and undo');
      await box.getByText(/No recurring problems/).waitFor();
      // The same production composer must handle a blank control and
      // a candidate checklist. Neither may silently send or preselect a phone.
      await p.addScriptTag({path:'chat-phone-projects-v1.js'});
      await p.evaluate(()=>{
        document.querySelector('dialog[open]').close();
        const d=document.createElement('dialog');d.className='phone-task-board';
        document.body.append(d);d.showModal();window.sent=[];
        window.openDraft=draft=>{
          const body=document.createElement('section');d.replaceChildren(body);
          const people=['One','Two'].map((name,i)=>({name,load:{open:0},binding:{device_id:String(i+1).repeat(32)}}));
          VP3PhoneProjectsV1.compose(body,people,draft,(op,data)=>sent.push(data));
        };
      });
      for(const arm of ['A','B']){
        const draft=sample.armDrafts[arm];
        await p.evaluate(d=>openDraft(d),draft);
        const names=p.getByLabel('Assigned phone'),notes=p.getByLabel('Instructions to send');
        assert.deepEqual(await names.evaluateAll(es=>es.map(e=>e.value)),['','']);
        assert.equal(await notes.first().inputValue(),arm==='A'?'':draft.active.instruction);
        await p.getByLabel('Project title').fill('New project');
        await names.first().selectOption('1'.repeat(32));await names.last().selectOption('2'.repeat(32));
        if(arm==='A')await notes.first().fill('Inspect the equipment.');
        await notes.last().fill('Confirm availability.');
        await p.getByRole('button',{name:'Review project'}).click();
        assert.equal(await p.evaluate(()=>sent.length),arm==='A'?0:1);
        await p.getByRole('button',{name:'Start project',exact:true}).click();
        assert.deepEqual(await p.evaluate(()=>sent.at(-1).lesson),draft.active.receipt);
      }
      assert.deepEqual(errors,[]);await p.close();
      console.log('PASS '+width+'px · priority, comparison consent, evidence, adoption, rollback, A and B drafts');
    }
  }finally{live?.stdin.end();php.stdin.end();await Promise.all(pages.map(p=>p.close()));}
}
try{await decisions();}finally{await browser.close();}
