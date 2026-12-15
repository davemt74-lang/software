import './agent-discovery-tools-v1.mjs';
import assert from 'node:assert/strict';
import {spawn} from 'node:child_process';
import {createInterface} from 'node:readline';
import {readFileSync} from 'node:fs';

export async function testDirectory(browser,mobile=browser){
  const php=spawn('php',['tests/agent-discovery-directory-browser-v1.php'],{stdio:['pipe','pipe','inherit']});
  const lines=createInterface({input:php.stdout})[Symbol.asyncIterator]();
  const next=async()=>JSON.parse((await lines.next()).value);
  const pages=[],errors=[],writes=[];
  let queue=Promise.resolve(),hold=null,wrongOwner=false;
  const send=data=>queue=queue.then(()=>{php.stdin.write(JSON.stringify(data)+'\n');return next();});
  const dialog=p=>p.locator('dialog.vp3-specialist-homes');
  const launch=p=>p.getByRole('button',{name:'My specialists',exact:true}).click();
  const click=(p,name)=>dialog(p).getByRole('button',{name,exact:true}).click();
  const search=p=>dialog(p).getByLabel('Search specialists');
  const entry=(p,id)=>dialog(p).locator('[data-specialist="'+id+'"]');
  const open=(p,id)=>entry(p,id).locator('.vp3-directory-go').click();
  const fit=async p=>assert.equal(await dialog(p).evaluate(n=>n.scrollWidth<=n.clientWidth&&
    document.documentElement.scrollWidth<=innerWidth&&n.getBoundingClientRect().width<=innerWidth),true);
  async function visit(engine,width){
    const p=await engine.newPage({viewport:{width,height:820}});
    pages.push(p);p.setDefaultTimeout(7500);p.on('pageerror',e=>errors.push(e.message));
    await p.route('**/*',async route=>{
      const req=route.request(),url=new URL(req.url());
      if(url.origin!=='https://cloud.test')return route.abort();
      if(url.pathname==='/chat.php')return route.fulfill({contentType:'text/html',body:
        '<!doctype html><meta charset="utf-8"><meta name="viewport" content="width=device-width"><div class="chat-app"><aside class="chat-sidebar" id="chatSidebar"></aside><main class="chat-main"><div id="chatThread" class="chat-thread" data-view="chat"></div><div class="chat-composer-shell" id="chatComposerShell"><form class="chat-composer"><textarea id="chatInput"></textarea></form></div></main></div>'});
      if(url.pathname==='/agent-discovery-tools-v1.js')return route.fulfill({path:'.'+url.pathname,contentType:'text/javascript'});
      if(req.resourceType()==='stylesheet'&&/^\/[a-z0-9-]+\.css$/.test(url.pathname))return route.fulfill({path:'.'+url.pathname});
      if(['font','image'].includes(req.resourceType()))return route.abort();
      assert.equal(url.pathname,'/api/agent-discovery-v1.php');
      assert.equal(req.headers()['x-vp3-working-attention'],'owner');
      const data=req.postDataJSON();
      assert.ok(['read','home_directory','personal_home','specialist_dashboard','specialist_learning','education_home'].includes(data.action));
      if(data.action!=='specialist_learning'&&['pin','save','undo','reset'].includes(data.operation))writes.push([data.operation,data.kind]);
      const json=await send(data);
      assert.ok(json.ok||[403,409,422,503].includes(json.status),json.error);
      if(hold&&data.operation==='list')await hold;
      if(wrongOwner&&data.operation==='list')json.state.owner=2;
      return route.fulfill({json,status:json.ok?200:json.status||500});
    });
    await p.goto('https://cloud.test/chat.php');
    await p.evaluate(()=>{
      window.STONEFELLOW_CHAT={userId:1,agentId:7,csrf:'fixture',workingAttentionBinding:'owner'};
      window.STONEFELLOW_NOTIFICATION_DRAWER={discoveryEndpoint:'/api/agent-discovery-v1.php'};
      window.calls=[];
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
    const items=await next();
    const desk=await visit(browser,1360),phone=await visit(mobile,414);
    // Exercise the guided composer with the production controller and one shared DB.
    const review=async(p,id)=>{
      await entry(p,id).locator('.vp3-directory-learn').click();
      await dialog(p).locator('.vp3-learn-tag').waitFor();await fit(p);
    };
    const guided=async(p,question)=>{
      const q=dialog(p).locator('.vp3-learn textarea');
      await q.fill(question);await click(p,'Draft in Chat');await dialog(p).waitFor({state:'detached'});
      const prompt=await p.locator('#chatInput').inputValue();
      assert.ok(prompt.endsWith(question));
      await p.locator('#chatInput').fill('');
      const result=await send({fixture_turn:prompt});assert.ok(result.id);
      if(question.endsWith('one')){
        const other=await send({fixture_turn:'Unrelated private question'});
        await p.evaluate(ids=>{
          for(const id of ids){
            const el=document.createElement('div');el.dataset.chatMessageId=id;el.dataset.chatMessageRole='assistant';
            el.dataset.chatConversationId='11';document.querySelector('#chatThread').append(el);
            window.dispatchEvent(new CustomEvent('vp3:chat-message-persisted',{detail:{element:el,conversationId:11,agentId:7}}));
          }
        },[other.id,result.id]);
        await p.locator('[data-chat-message-id="'+result.id+'"] .vp3-guided-review').click();
        assert.equal(await p.locator('[data-chat-message-id="'+other.id+'"] .vp3-guided-review').count(),0);
        await dialog(p).getByLabel('Rating for reply '+result.id,{exact:true}).waitFor();
      }else{await launch(p);await review(p,'brainstorm');}
      return {prompt,id:result.id};
    };
    const rate=async(p,id,choice)=>{
      const select=dialog(p).getByLabel('Rating for reply '+id,{exact:true});
      await select.selectOption(choice);
      await select.locator('..').getByRole('button',{name:'Save rating'}).click();
      await dialog(p).getByText('Rating saved.',{exact:true}).waitFor();
      await dialog(p).getByLabel('Rating for reply '+id,{exact:true}).locator('..').getByRole('button',{name:'Save rating',disabled:true}).waitFor();
    };
    // Use the live discovery endpoint and two clients sharing the same test database.
    const request={action:'read',owner:1,agent:7,cid:11,csrf_token:'fixture'};
    const scope=(await send(request)).state.scope;
    const learning=async(operation,extra={})=>{
      const r=await send({...request,scope,action:'specialist_learning',kind:'production',operation,...extra});
      assert.ok(r.ok,r.error);return r.state.learning;
    };
    for(let i=0;i<2;i++){
      const {prefix}=await learning('open');
      await send({fixture_turn:prefix+'Private shoot question '+i});
      const {replies,revision,stamp,phase}=await learning('open');
      const {reply,hash}=replies[0];
      await learning('rate',{reply,hash,choice:'short',phase,stamp,learning_revision:revision});
    }
    await phone.setViewportSize({width:320,height:700});
    for(const p of [desk,phone]){
      await click(p,'Improvements');
      await dialog(p).locator('.vp3-improvement summary').click();
      await dialog(p).getByText('2 of 2 corrections asked for this.').waitFor();
      await fit(p);
      assert.equal(await dialog(p).locator('.vp3-improve-option').count(),3);
      assert.doesNotMatch(await dialog(p).innerText(),/Private shoot question/);
    }
    const startTrial=p=>dialog(p).getByRole('button',{name:'Start 7-day trial',exact:true}).first().click();
    phone.once('dialog',d=>d.dismiss());await startTrial(phone);
    assert.equal((await learning('open')).phase,'learning');
    phone.once('dialog',d=>d.accept());await startTrial(phone);
    await dialog(phone).getByText('In trial',{exact:true}).waitFor();await fit(phone);
    desk.once('dialog',d=>d.accept());await startTrial(desk);
    await click(desk,'Reload improvements');await click(desk,'Stop trial');
    await dialog(desk).getByText(/No recurring problems/).waitFor();
    await click(phone,'Refresh');await click(phone,'Main Feed reports off');
    await click(phone,'Main Feed reports on');
    await dialog(phone).getByText('Main Feed reports off',{exact:true}).waitFor();
    await phone.setViewportSize({width:414,height:820});
    for(const p of [phone,desk]){await click(p,'Back');await entry(p,'brainstorm').waitFor();}
    console.log('PASS private comparisons, responsive layout, confirmation, stale trial, restore and reports');
    await review(desk,'brainstorm');
    for(const k of ['one','two']){
      const result=await guided(desk,'Plan a project '+k);
      assert.match(result.prompt,/Help me with Brainstorm\. Use your usual approach/);
      await rate(desk,result.id,'next');
    }
    await review(phone,'brainstorm');await click(desk,'Preview suggestion');
    await dialog(desk).getByText('Start 7-day trial',{exact:true}).waitFor();
    await click(phone,'Preview suggestion');await click(phone,'Reload learning');
    await click(phone,'Start 7-day trial');await dialog(phone).getByText('Trial started.').waitFor();
    await click(desk,'Refresh');await dialog(desk).getByText('Seven-day trial',{exact:true}).waitFor();
    await fit(desk);await fit(phone);
    await phone.evaluate(()=>document.querySelector('#chatInput').value='Existing text');
    await dialog(phone).locator('.vp3-learn textarea').fill('Try this');
    await click(phone,'Draft in Chat');await dialog(phone).getByText(/Your question is still here/).waitFor();
    assert.equal(await phone.locator('#chatInput').inputValue(),'Existing text');
    await phone.evaluate(()=>document.querySelector('#chatInput').value='');
    for(const k of ['three','four','five']){
      const result=await guided(phone,'Plan a project '+k);
      assert.match(result.prompt,/one inexpensive test with a success criterion/);
      await rate(phone,result.id,'helpful');
    }
    await click(phone,'Keep this approach');await dialog(phone).getByText('Change saved.').waitFor();
    await click(desk,'Refresh');await click(desk,'Undo last change');await dialog(desk).getByText('Last change undone.').waitFor();
    await click(phone,'Back');await click(desk,'Back');
    for(const kind of ['operator','education','curiosity']){
      await review(phone,kind);await click(phone,'Pause learning');await click(phone,'Resume learning');
      await dialog(phone).getByText('Learning resumed.').waitFor();await click(phone,'Back');
    }
    await open(phone,'tasks');await click(phone,'Try example');await click(phone,'Try with feedback');
    const toolQuestion=dialog(phone).locator('.vp3-learn textarea');
    await toolQuestion.waitFor();assert.match(await toolQuestion.inputValue(),/prioritize this work block/);
    await click(phone,'Back');await entry(phone,'tasks').waitFor();
    console.log('PASS cross-device learning, guided replies, stale approval, trial, keep, undo and tool handoff');
    const task=await send({fixture_task:'open'});
    await review(phone,'brainstorm');
    const turn=await guided(phone,'Review the garden lighting');
    await click(phone,'Track a task');
    const taskPicker=dialog(phone).getByLabel('Open task for reply '+turn.id);
    await taskPicker.selectOption(String(task.id));await click(phone,'Link task');
    await dialog(phone).getByText('Task linked.',{exact:true}).waitFor();await fit(phone);
    await send({fixture_task:'completed',id:task.id});await click(phone,'Refresh');
    await dialog(phone).getByText('1/1 completed',{exact:true}).waitFor();
    await click(phone,'Stop tracking');await dialog(phone).getByText('Tracking stopped.',{exact:true}).waitFor();
    await click(phone,'Back');
    for(const result of ['completed','failed','failed'])await send({fixture_result:result,style:'standard'});
    await review(desk,'planning');await click(desk,'Preview suggestion');
    await click(desk,'Start 7-day trial');await dialog(desk).getByText('Trial started.',{exact:true}).waitFor();
    for(let i=0;i<3;i++)await send({fixture_result:'completed',style:'proof'});
    await click(desk,'Refresh');
    await dialog(desk).getByText('+67 percentage points',{exact:true}).waitFor();await fit(desk);
    await click(desk,'Keep this approach');await click(desk,'Share this approach');
    await dialog(desk).getByText('Approach shared.',{exact:true}).waitFor();
    await click(phone,'Learning dashboard');
    const filter=dialog(phone).getByLabel('Filter learning dashboard');
    await filter.selectOption('shared');await fit(phone);
    assert.equal(await dialog(phone).locator('.vp3-outcome-entry').count(),1);
    await filter.selectOption('all');await click(phone,'Review learning for Research');
    await click(phone,'See shared approaches');
    await dialog(phone).getByRole('button',{name:/^Preview from /}).click();
    await click(desk,'Stop sharing');await dialog(desk).getByText('Sharing stopped.',{exact:true}).waitFor();
    await click(phone,'Start 7-day trial');await click(phone,'Reload learning');
    await click(phone,'Dismiss');await dialog(phone).getByText('Current approach',{exact:true}).waitFor();
    await click(phone,'Back');await filter.waitFor();await click(phone,'Back');
    await click(phone,'Close');
    await click(desk,'Notify me in Main Feed');
    await dialog(desk).getByText('Main Feed alerts on.',{exact:true}).waitFor();
    for(const result of ['completed','failed','failed'])await send({fixture_result:result,style:'proof'});
    const post=await send({fixture_monitor_delivery:true});
    assert.ok(post.posted&&post.id>0);
    assert.equal((await send({fixture_monitor_delivery:true})).posted,false);
    await phone.evaluate(async id=>{
      const el=document.createElement('div');el.dataset.chatMessageId=id;el.dataset.chatMessageRole='assistant';
      el.dataset.chatConversationId='11';document.querySelector('#chatThread').append(el);
      await window.VP3Discovery.refresh();
    },post.id);
    const count=phone.locator('.vp3-monitor-count');
    assert.equal(await count.textContent(),'1');
    await phone.getByRole('button',{name:'Review suggested change'}).click();
    await dialog(phone).getByText('Results slipped',{exact:true}).waitFor();
    await dialog(phone).getByText('67 percentage points lower',{exact:true}).waitFor();await fit(phone);
    await click(phone,'Keep watching');await dialog(phone).getByText('Watching quietly',{exact:true}).waitFor();
    assert.equal(await count.textContent(),'');
    assert.equal(await phone.locator('.vp3-monitor-open').count(),0);
    await click(phone,'Show review again');await dialog(phone).getByText('Review restored.',{exact:true}).waitFor();
    await click(phone,'Back');await click(phone,'1 approach needs review');await filter.waitFor();
    assert.equal(await filter.inputValue(),'decline');
    assert.equal(await dialog(phone).locator('.vp3-outcome-entry').count(),1);
    await fit(phone);await click(phone,'Review learning for My week');
    await click(phone,'Preview correction');await dialog(phone).getByText('Recovery goal · Calendar bookings',{exact:true}).waitFor();
    await click(phone,'Start 7-day trial');await dialog(phone).getByText('Trial started.',{exact:true}).waitFor();
    for(let i=0;i<2;i++)await send({fixture_result:'completed',style:'example'});
    await click(phone,'Refresh');
    await dialog(phone).getByText(/Trial so far · 2\/2/).waitFor();
    assert.equal(await dialog(phone).getByRole('button',{name:'Keep this approach'}).count(),0);
    await send({fixture_result:'completed',style:'example'});await click(phone,'Refresh');
    await dialog(phone).getByText(/Recovery goal reached/).waitFor();await fit(phone);
    await click(phone,'Keep this approach');await dialog(phone).getByText('Change saved.',{exact:true}).waitFor();
    await dialog(phone).getByText('Checking your saved approach',{exact:true}).waitFor();
    await click(phone,'Stop Main Feed alerts');await dialog(phone).getByText('Main Feed alerts off.',{exact:true}).waitFor();
    await click(phone,'Back');await filter.waitFor();await click(phone,'Back');
    await click(desk,'Refresh');await dialog(desk).getByText('A worked example',{exact:true}).first().waitFor();
    console.log('PASS monitoring, private alert, quiet review, correction, objective recovery and renewed monitoring');
    await click(desk,'Undo last change');await dialog(desk).getByText('Last change undone.',{exact:true}).waitFor();
    await click(desk,'Back');await entry(desk,'tasks').waitFor();
    console.log('PASS live task completion, receipt-only trial, comparison, shared style, revocation and dashboard');
    // A plain Chat turn has no guided draft ticket. Approval is shared, but
    // evidence belongs to this private conversation and rechecks on every read.
    const everyday=async(p,text)=>{
      const result=await send({fixture_turn:text,everyday:true});
      await p.evaluate(id=>{
        const el=document.createElement('div');
        Object.assign(el.dataset,{chatMessageId:String(id),chatMessageRole:'assistant',chatConversationId:'11'});
        document.querySelector('#chatThread').append(el);
        window.dispatchEvent(new CustomEvent('vp3:chat-message-persisted',{detail:{element:el,conversationId:11,agentId:7}}));
      },result.id);
      return result;
    };
    await click(phone,'Close');
    const normal=await everyday(phone,'Find sources about community gardens');
    const chip=(p,id)=>p.locator('[data-chat-message-id="'+id+'"] .vp3-everyday');
    assert.equal(normal.approach,'standard');
    await chip(phone,normal.id).click();
    await dialog(phone).getByText(/One clear topic in your request/).waitFor();
    await fit(phone);await click(phone,'Close');
    const correction=await everyday(phone,'Please keep it short.');
    await chip(phone,correction.id).click();
    await dialog(phone).getByText('You asked for a change').waitFor();
    await fit(phone);
    await click(phone,'Preview my change');
    await dialog(phone).getByText('Preview ready. Your current approach is unchanged.',{exact:true}).waitFor();
    await review(desk,'research');
    await click(desk,'Start 7-day trial');
    await dialog(desk).getByText('Trial started.').waitFor();
    await click(phone,'Start 7-day trial');await click(phone,'Reload learning');
    await dialog(phone).getByText('Seven-day trial',{exact:true}).waitFor();
    for(let i=0;i<3;i++){
      await click(phone,'Close');
      const x=await everyday(phone,'Find sources for garden project '+i);
      assert.equal(x.approach,'short');await chip(phone,x.id).click();
      await rate(phone,x.id,'helpful');
    }
    await fit(phone);await click(phone,'Keep this approach');
    await dialog(phone).getByText('Change saved.',{exact:true}).waitFor();
    await click(desk,'Refresh');await dialog(desk).getByText('Shorter answers',{exact:true}).first().waitFor();
    await click(desk,'Undo last change');await dialog(desk).getByText('Last change undone.',{exact:true}).waitFor();
    await click(phone,'Refresh');await dialog(phone).getByText('Approaches VP3 will avoid suggesting').click();
    await dialog(phone).getByText(/You undid this change/).waitFor();await fit(phone);
    const restored=await send({fixture_turn:'Find sources on composting',everyday:true});
    assert.equal(restored.approach,'standard');
    await click(desk,'Back');await click(phone,'Back');await entry(phone,'tasks').waitFor();
    console.log('PASS everyday Chat, exact turn, feedback, preview, stale decision, cross-device keep, undo and avoidance');
    // Independent Media preferences, recovery and an edited suggestion on two screens.
    await click(phone,'Close');
    const taskPickerFor=p=>dialog(p).getByLabel('Type of work',{exact:true});
    const playback=await everyday(phone,'When I ask you to play a song, please skip the explanation and just play it.');
    await chip(phone,playback.id).click();
    await dialog(phone).getByText('You asked for a change',{exact:true}).waitFor();
    assert.equal(await taskPickerFor(phone).inputValue(),'play');
    await fit(phone);await click(phone,'Preview my change');await click(phone,'Start 7-day trial');
    await dialog(phone).getByText('Trial started.',{exact:true}).waitFor();await click(phone,'Close');
    assert.equal((await everyday(phone,'Media, review my mix')).approach,'standard');
    for(let i=0;i<2;i++){
      assert.equal((await everyday(phone,'Media, play Earth Girl '+i)).approach,'short');
      await everyday(phone,'Could you please give me a concrete example?');
    }
    assert.equal((await everyday(phone,'Media, play Earth Girl now')).approach,'standard');
    await review(desk,'media');
    await taskPickerFor(desk).selectOption('play');
    await dialog(desk).getByText('Trial stopped automatically',{exact:true}).waitFor();
    const ideaEditor=p=>dialog(p).getByLabel('Edit improvement');
    assert.equal(await ideaEditor(desk).inputValue(),'example');
    await fit(desk);await ideaEditor(desk).selectOption('proof');
    await click(desk,'Preview suggestion');await dialog(desk).getByText('Start 7-day trial',{exact:true}).waitFor();
    await click(desk,'Start 7-day trial');await dialog(desk).getByText('Trial started.',{exact:true}).waitFor();
    for(let i=0;i<3;i++){
      const x=await everyday(phone,'Media, play selection '+i);
      assert.equal(x.approach,'proof');await chip(phone,x.id).click();
      await rate(phone,x.id,'helpful');
      if(i<2)await click(phone,'Close');
    }
    await fit(phone);await click(phone,'Keep this approach');
    await dialog(phone).getByText('Change saved.',{exact:true}).waitFor();
    await click(desk,'Refresh');await dialog(desk).getByText('Undo last change',{exact:true}).waitFor();
    assert.equal((await send({fixture_turn:'Media, review this mix',everyday:true})).approach,'standard');
    await click(desk,'Undo last change');await dialog(desk).getByText('Last change undone.',{exact:true}).waitFor();
    await click(phone,'Back');await click(desk,'Back');await entry(phone,'tasks').waitFor();
    console.log('PASS task-specific correction, recovery, edited proposal, cross-device approval and undo');
    // Use the same owner on two devices. The proposed order is inert until approved.
    const lookup=i=>send({fixture_turn:'Coding, debug cobalt '+i,everyday:true,fixture_lookup:true});
    const ids=[];
    for(let i=0;i<3;i++){const r=await lookup(i);assert.equal(r.first,1);ids.push(r.id);}
    const flow=p=>dialog(p).locator('.vp3-flow');
    const openFlow=async p=>{
      await review(p,'coding');await taskPickerFor(p).selectOption('debug');
      await dialog(p).getByText(/Only for debugging/).waitFor();
      await flow(p).locator('summary').click();
    };
    const outcome=async(p,id,choice)=>{
      await flow(p).getByLabel('Outcome for reply '+id,{exact:true}).selectOption(choice);
      await dialog(p).getByText('Workflow updated.',{exact:true}).waitFor();
    };
    await openFlow(phone);
    for(const id of ids)await outcome(phone,id,'k2');
    await flow(phone).getByText('3 / 3 · 100%',{exact:true}).first().waitFor();await fit(phone);
    await openFlow(desk);await click(desk,'Approve strategy');
    await flow(desk).getByText('Undo strategy',{exact:true}).waitFor();await fit(desk);
    const nextA=await lookup(4),nextB=await lookup(5);assert.equal(nextA.first,2);assert.equal(nextB.first,2);
    await click(phone,'Refresh');await flow(phone).getByText('Undo strategy',{exact:true}).waitFor();
    await outcome(phone,nextA.id,'wrong');await outcome(phone,nextB.id,'retry');
    await flow(phone).getByText(/Two problems in a row/).waitFor();
    assert.equal((await lookup(6)).first,1);await fit(phone);
    await click(phone,'Back');await click(desk,'Back');await entry(phone,'tasks').waitFor();
    console.log('PASS private replay, cross-device approval, live ranking and automatic rollback');
    await search(phone).fill('my wEeK');assert.equal(await entry(phone,'planning').count(),1);
    await search(phone).fill('planning');assert.equal(await entry(phone,'planning').count(),1);
    await search(phone).fill('nonexistent');await dialog(phone).getByText('No matches.',{exact:false}).waitFor();
    await search(phone).fill('');assert.deepEqual(writes,[]);
    await click(desk,'Pin Tasks & Lists');await dialog(desk).getByText('Pinned',{exact:true}).waitFor();
    await entry(phone,'planning').locator('.vp3-directory-pin').click();
    await click(phone,'Reload list');await click(phone,'Unpin Tasks & Lists');
    await entry(phone,'tasks').locator('[aria-pressed=false]').waitFor();
    await entry(phone,'planning').locator('.vp3-directory-pin').click();
    await entry(phone,'planning').locator('[aria-pressed=true]').waitFor();
    await click(phone,'Pin Tasks & Lists');await entry(phone,'tasks').locator('[aria-pressed=true]').waitFor();
    await click(desk,'Close');await launch(desk);await entry(desk,'tasks').waitFor();
    assert.deepEqual(await dialog(desk).locator('[data-specialist]').evaluateAll(nodes=>nodes.slice(0,2).map(n=>n.dataset.specialist)),['planning','tasks']);
    console.log('PASS search by display and original name, no implicit writes, stale second device, pin order and reopen');
    const edit=async p=>{
      await click(p,'Customize Tasks & Lists');await click(p,'Move Activity up');
      await dialog(p).getByLabel('Expand Start in Chat on open',{exact:true}).uncheck();
      await dialog(p).getByLabel('Compact spacing').check();
      await fit(p);assert.equal(await dialog(p).locator('.vp3-home-cards').evaluate(el=>el.inert),true);
    };
    const verify=async(p,saved)=>{
      const cards=dialog(p).locator('.vp3-home-cards');await cards.waitFor();
      assert.deepEqual(await cards.evaluate(el=>[el.firstChild.dataset.homeSection,!!el.querySelector('details.vp3-home-fold'),el.classList.contains('is-compact')]),
        [saved?'activity':'workspace',saved,saved]);
    };
    const report=(p,key='tasks:fixture')=>p.evaluate(key=>VP3ChatSpecialists.update(key,{label:'Tasks',status:'In progress',state:'running',
      title:'Review list',detail:'<img src=x> is text',viewLabel:'View list',onView:()=>calls.push('report')}),key);
    await open(desk,'tasks');await open(phone,'tasks');await edit(desk);await edit(phone);
    await report(desk);
    await dialog(desk).getByText('<img src=x> is text',{exact:false}).waitFor();
    assert.equal(await dialog(desk).locator('img').count(),0);
    await click(desk,'Save layout');await dialog(desk).getByText('Layout saved for this agent.').waitFor();
    await click(phone,'Save layout');await click(phone,'Reload layout');
    await dialog(phone).getByText('Latest layout loaded.').waitFor();await verify(phone,true);
    await click(phone,'Customize Tasks & Lists');await click(phone,'Undo last save');await click(phone,'Restore layout');
    await dialog(phone).getByText('Layout saved for this agent.').waitFor();await verify(phone,false);
    await edit(phone);await click(phone,'Save layout');await dialog(phone).getByText('Layout saved for this agent.').waitFor();
    await click(phone,'Customize Tasks & Lists');await click(phone,'Reset to defaults');await click(phone,'Save defaults');
    await dialog(phone).getByText('Layout saved for this agent.').waitFor();await verify(phone,false);
    await click(desk,'View list');assert.deepEqual(await desk.evaluate(()=>calls),['report']);
    console.log('PASS 1360 + 414 shared database, activity during preview, inert text, save, conflict, reload, undo, reset and exact report');
    await click(phone,'Back');await open(phone,'gmail');
    await phone.evaluate(()=>VP3ChatSpecialists.update('email:latest',{state:'running',label:'Gmail',status:'Reading',title:'Inbox review'}));
    await dialog(phone).locator('[data-home-section=activity]').getByText('Inbox review').waitFor();
    await phone.evaluate(()=>VP3ChatSpecialists.remove('email:latest'));
    await dialog(phone).getByText('No current activity reported in this Chat.').waitFor();
    await click(phone,'Specialist settings');assert.deepEqual(await phone.evaluate(()=>calls),['settings-gmail']);
    const small=await visit(mobile,320);
    await small.evaluate(catalog=>{window.VP3_HARDWARE_BUILDS_V1={catalog};},
      JSON.parse(readFileSync('assets/hardware-builds/catalog-v1.json','utf8')));
    for(const item of items.filter(i=>!['education','operator','curiosity'].includes(i.id))){
      await open(small,item.id);await verify(small,false);await fit(small);
      await dialog(small).locator('[data-tool="'+item.id+'"]').waitFor();
      if(item.id==='hardware'){
        const parts=dialog(small).locator('details.vp3-hardware-parts');
        await parts.locator('summary').click();
        await parts.getByText(/ESP32-LyraT-Mini/).first().waitFor();
        assert.match(await parts.innerText(),/wireless network/);
        await fit(small);
      }
      await click(small,'Try example');
      await dialog(small).locator('.vp3-bench-copy strong').waitFor();
      await fit(small);
      assert.equal(await dialog(small).locator('[data-home-section="drafts"] .vp3-prompt-use').count(),2,item.id);
      await click(small,'Customize '+item.name);await fit(small);await click(small,'Cancel');await click(small,'Back');
    }
    await launch(desk);
    const promptFields=async(p,name,value)=>{
      await dialog(p).getByLabel('Button name',{exact:true}).fill(name);
      await dialog(p).getByLabel('Prompt',{exact:true}).fill(value);
    };
    const savePrompt=async p=>{
      await click(p,'Save prompt');await dialog(p).getByText('Prompt saved.',{exact:true}).waitFor();
    };
    const openDash=async(p,id)=>{
      await open(p,id);await dialog(p).locator('[data-tool="'+id+'"]').waitFor();
    };
    for(const item of items.filter(i=>!['education','operator','curiosity'].includes(i.id))){
      const key=item.id,title='My '+key,text='A private '+key+' draft <img src=x>\nSecond line';
      await openDash(desk,key);
      await click(desk,'Try example');await dialog(desk).locator('.vp3-bench-copy strong').waitFor();
      await fit(desk);
      await dialog(desk).locator('.vp3-source-head+ p').filter({hasText:'Updated'}).waitFor();
      await click(desk,'Add prompt');await promptFields(desk,title,text);await savePrompt(desk);
      await click(desk,'Back');
      await openDash(small,key);await click(small,'Edit '+title);
      const editor=dialog(small).getByLabel('Prompt',{exact:true});
      assert.equal(await editor.inputValue(),text);
      await promptFields(small,title+' edited',text+' edited');await fit(small);await savePrompt(small);
      await click(small,'Back');await openDash(desk,key);await click(desk,title+' edited');
      assert.equal(await desk.locator('#chatInput').inputValue(),text+' edited');
      await desk.locator('#chatInput').fill('');await launch(desk);
      console.log('PASS desktop save, phone reopen and edit, desktop exact draft',key);
    }
    await openDash(desk,'gmail');await openDash(small,'gmail');
    await dialog(desk).locator('.vp3-source-stats').waitFor();
    await dialog(desk).getByRole('button',{name:'Plan follow-up',exact:true}).first().click();
    assert.match(await dialog(desk).getByLabel('Email subject',{exact:true}).inputValue(),/EMAIL_CANVAS_PRIVATE_SUBJECT/);
    await click(desk,'Scan health');await dialog(desk).getByText('Last successful scan').waitFor();
    await click(desk,'Latest arrivals');await dialog(desk).getByLabel('Filter latest arrivals').fill('no_matching_123');
    await dialog(desk).getByText('No matches in this preview.').waitFor();
    await click(desk,'Refresh');await dialog(desk).locator('.vp3-source-card strong').first().waitFor();
    await click(desk,'Edit Check urgent email');await click(small,'Edit Check urgent email');
    await promptFields(desk,'Morning check','Only show important mail.');await savePrompt(desk);
    await promptFields(small,'Evening check','List mail waiting for me.');await click(small,'Save prompt');
    await click(small,'Compare latest');await dialog(small).getByText('Only show important mail.').waitFor();
    await click(small,'Keep mine as new');await savePrompt(small);
    await click(small,'Edit Evening check');await click(small,'Delete prompt');await click(small,'Confirm delete');
    await dialog(small).getByText('Prompt deleted.').waitFor();
    await click(small,'Edit Morning check');await click(small,'Restore original');await click(small,'Confirm restore');
    await dialog(small).getByText('Original restored.').waitFor();
    await click(small,'Check urgent email');assert.equal(await small.locator('#chatInput').inputValue(),'Any urgent emails today?');
    await small.locator('#chatInput').fill('');await launch(small);
    await click(desk,'Back');await openDash(desk,'video');await click(desk,'Try example');
    await click(desk,'Save as prompt');await savePrompt(desk);await click(desk,'Build a cut list');
    assert.match(await desk.locator('#chatInput').inputValue(),/0:43/);
    await desk.locator('#chatInput').fill('');
    console.log('PASS cross-device edit conflict, preserve both copies, restore, delete, saved tool output and Gmail health');
    await small.evaluate(()=>document.querySelector('#chatInput').value='Keep my draft');
    await open(small,'tasks');await click(small,'Review saved tasks');
    await dialog(small).getByText(/Your message is unchanged/).waitFor();
    assert.equal(await small.locator('#chatInput').inputValue(),'Keep my draft');
    await small.evaluate(()=>document.querySelector('#chatInput').value='');await click(small,'Review saved tasks');
    assert.equal(await small.locator('#chatInput').inputValue(),'List saved Brain tasks');
    assert.deepEqual(await small.evaluate(()=>calls),[]);
    await launch(small);await open(small,'media');await click(small,'Open workspace');
    await launch(small);await open(small,'operator');assert.deepEqual(await small.evaluate(()=>calls),['media','operator']);
    await launch(small);await open(small,'education');await small.locator('dialog.vp3-education[open]').waitFor();
    await small.locator('dialog.vp3-education').getByRole('button',{name:'Close',exact:true}).click();
    await launch(small);await open(small,'curiosity');await small.locator('dialog.vp3-discovery:not(.vp3-specialist-homes)[open]').waitFor();
    console.log('PASS Gmail activity, settings, 25 narrow dashboards, 50 prompt controls, protected draft, native app routing');
    wrongOwner=true;await launch(desk);await dialog(desk).getByText(/Could not verify/).waitFor();
    assert.equal(await dialog(desk).locator('[data-specialist]').count(),0);
    wrongOwner=false;await click(desk,'Reload list');await entry(desk,'tasks').waitFor();
    await desk.evaluate(()=>dispatchEvent(new CustomEvent('vp3:specialist-management-updated',{detail:{state:{ready:true,specialists:[]}}})));
    await dialog(desk).waitFor({state:'detached'});
    let resume;hold=new Promise(resolve=>{resume=resolve;});
    const pending=desk.waitForRequest(r=>r.postData()?.includes('"operation":"list"'));
    await launch(desk);await pending;
    await desk.evaluate(()=>dispatchEvent(new CustomEvent('vp3:participant-task-context',{detail:{participant_id:2}})));
    resume();hold=null;await dialog(desk).waitFor({state:'detached'});
    assert.equal(await desk.locator('.vp3-specialists-open').isVisible(),false);
    assert.deepEqual(errors,[]);
    console.log('PASS foreign owner response, revoked roster, pending read at participant switch');
  }finally{
    php.stdin.end();await Promise.all(pages.map(p=>p.close()));
  }
}
