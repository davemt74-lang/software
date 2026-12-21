import assert from 'node:assert/strict';
import {readFile,mkdir} from 'node:fs/promises';
import {chromium} from 'playwright';

// Real shared Top of Mind and Activity Hub modules. Native persistence/scope/engagement are checked by the PHP and MySQL suites.
const browser=await chromium.launch({headless:true,args:['--no-sandbox'],executablePath:process.env.PLAYWRIGHT_CHROMIUM_EXECUTABLE_PATH||undefined});
const artifacts=process.env.VP3_SPECIALIST_CYCLE_SCREENSHOTS||'artifacts/specialist-work-cycle';
await mkdir(artifacts,{recursive:true});
let checks=0;
try{
  for(const width of [1440,768,390,320]){
    const context=await browser.newContext({viewport:{width,height:900},timezoneId:'America/Phoenix'});
    const page=await context.newPage();page.setDefaultTimeout(10000);
    const errors=[];page.on('pageerror',error=>errors.push(error.message));
    let requests=0,expired=false,unavailable=false;
    const now=Math.floor(Date.now()/1000);
    const task=(id,engaged)=>({id:'workflow:'+id,run_id:id,title:id===9?'Task <img src=x onerror=alert(1)>':'Task '+id,
      state:id===9?'waiting_owner':'completed',created_epoch:now-600-id,updated_epoch:now-60,
      last_engagement_epoch:engaged?now-120:null,observed_epoch:now,phase:null});
    const cycle={enabled:true,idle_since_epoch:now-360,checked_epoch:now-20,next_review_epoch:now+280,
      observed_epoch:now,interval_seconds:300,outcome:'no_work'};
    const rows=()=>[
      {id:'tasks',state:'idle',detail:'Ready to look for useful work.',progress:4,work_cycle:cycle,
        recent_tasks:[9,8,7,6,5,4,3].map(id=>({...task(id,id===9),assignment_reason:id===9?'office_reminder':'executor'}))},
      {id:'gmail',state:'checked',detail:'Inbox check complete.',progress:null,report_progress:{report_status:'unavailable',waiting_reports:2},work_cycle:{...cycle,coverage:'limited',checked_epoch:null,
          retry_epoch:now+50,awaiting_ob1:true,outcome:'assigned'},recent_tasks:[]},
      {id:'research',state:'working',work_phase:'researching',detail:'Researching the selected source.',progress:37,
        lease_expires_at:new Date((expired?now-60:now+180)*1000).toISOString(),work_cycle:{...cycle,idle_since_epoch:null},
        recent_tasks:[{...task(15,true),state:'working',phase:'researching',lease_expires_epoch:now+180}]},
      {id:'image-generator',state:'idle',detail:'Ready for an approved image request.',progress:null,
        work_cycle:{...cycle,enabled:false,outcome:'on_request'},recent_tasks:[]},
      {id:'curiosity',state:'unknown',detail:'Waiting for a verified status.',progress:null,
        ...(unavailable?{task_history_unavailable:true}:{recent_tasks:[{...task(20,false),id:'execution:20',run_id:0,
          title:'Curiosity analysis',state:'step_completed'}]})}
    ];
    await page.route('https://specialists.test/**',async route=>{
      const url=new URL(route.request().url());
      if(url.pathname==='/api/activity'){
        requests++;assert.equal(route.request().method(),'GET');
        assert.equal(route.request().headers()['x-vp3-working-attention'],'fixture-binding');
        assert.equal(url.searchParams.get('conversation_id'),'42');
        await route.fulfill({json:{ok:true,state:{contract:'vp3.agent.activity.v1',owner_user_id:1,agent_id:7,
          conversation_id:42,current_chat:{title:'Specialist work '+requests},working_attention_binding:'fixture-binding',
          observed_at:new Date().toISOString(),coverage:{},sections:[],specialists:rows(),coordination:{phase:'idle'}}}});
        return;
      }
      if(url.pathname==='/'){
        await route.fulfill({contentType:'text/html',body:'<!doctype html><meta name="viewport" content="width=device-width,initial-scale=1"><style>body{margin:0;font-family:Arial}#sfOnlineRailV109{position:fixed;right:0;top:0}</style><main><h1>Workspace</h1><section id="chatThread"></section><form id="chatForm"><textarea id="chatInput"></textarea><button>Send</button></form></main><aside id="sfOnlineRailV109"></aside>'});return;
      }
      await route.fulfill({status:404,body:''});
    });
    await page.goto('https://specialists.test/');
    await page.evaluate(()=>{
      window.STONEFELLOW_CHAT={userId:1,agentId:7,workingAttentionBinding:'fixture-binding'};
      window.VP3_ORB_CONFIG={ownerKey:'1',agentId:7,workingAttentionBinding:'fixture-binding',activityEndpoint:'/api/activity'};
      window.STONEFELLOW_CHAT_CONTINUITY={agentId:()=>7,conversationId:()=>42,isReady:()=>true,isRestoring:()=>false};
      window.VP3ParticipantContinuity={selectedContext:()=>window.selectedParticipant||null};
      window.VP3_ORB_ADAPTER={ownerKey:'1',chatUrl:'/chat.php',state:()=>({state:'idle'}),
        conversationRef:()=>({id:42,agent:7}),conversationUrl:()=>'/chat.php?agent=7&conversation_id=42',isMainChat:()=>true,stop:()=>{}};
    });
    for(const file of ['agent-orb.css','agent-top-of-mind-v1.css','agent-activity-hub-v1.css'])await page.addStyleTag({content:await readFile(new URL('../'+file,import.meta.url),'utf8')});
    for(const file of ['agent-eyes-core.js','agent-top-of-mind-v1.js','agent-activity-hub-v1.js','agent-orb.js'])await page.addScriptTag({content:await readFile(new URL('../'+file,import.meta.url),'utf8')});
    assert.equal(requests,0,'closed Top of Mind performs no private history reads');checks++;
    await page.evaluate(()=>window.VP3AgentActivityHub.open());
    const hub=page.locator('#vp3AgentActivityHub');
    const refresh=async()=>{
      const next=requests+1;
      await hub.getByRole('button',{name:'Refresh',exact:true}).click();
      await hub.getByText('Specialist work '+next,{exact:true}).waitFor();
    };
    const tasks=hub.locator('[data-activity-specialist="tasks"]');
    await tasks.getByText('Ready to look for useful work.',{exact:true}).waitFor();
    assert.match(await tasks.locator('.vp3-specialist-cycle').textContent(),/Idle for 6m.*Last work check 20s ago.*Next work check in 4m/);checks++;
    assert.equal(await tasks.getByRole('progressbar').count(),0);
    assert.equal(await hub.locator('[data-activity-specialist="gmail"]').getByRole('progressbar').count(),0);checks++;
    const mail=hub.locator('[data-activity-specialist="gmail"] .vp3-specialist-cycle');
    assert.match(await mail.textContent(),/No verified inspection yet.*partial.*Waiting for OB1.*Retry scheduled.*assigned/);checks++;
    assert.doesNotMatch(await mail.textContent(),/Last work check|Last verified inspection/);checks++;
    assert.match(await mail.textContent(),/Report source unavailable.*2 reports awaiting OB1/);checks++;
    assert.doesNotMatch(await tasks.textContent(),/Report source unavailable/);checks++;
    const summary=tasks.locator('[data-specialist-task-summary]');
    await summary.focus();await page.keyboard.press('Enter');
    assert.match(await tasks.textContent(),/Office reminder review/);checks++;
    assert.equal(await tasks.locator('details').getAttribute('open'),'');
    assert.equal(await tasks.locator('[data-specialist-task]').count(),5);checks++;
    assert.match(await tasks.locator('[data-specialist-task="workflow:9"]').textContent(),/Last engagement 2m ago/);
    assert.match(await tasks.locator('[data-specialist-task="workflow:8"]').textContent(),/No linked engagement yet/);
    assert.equal(await tasks.locator('img').count(),0);checks++;
    assert.equal(await tasks.locator('[data-specialist-task="workflow:4"]').count(),0);
    assert.equal(await hub.locator('[data-activity-specialist="research"]').getByRole('progressbar').getAttribute('value'),'37');
    assert.equal(await hub.locator('[data-activity-specialist="research"] .agent-top-of-mind-specialist-heading span').textContent(),'Researching');checks++;
    assert.match(await hub.locator('[data-activity-specialist="image-generator"] .vp3-specialist-cycle').textContent(),/On request.*off/);checks++;
    const initialCuriosity=hub.locator('[data-activity-specialist="curiosity"]');
    await initialCuriosity.locator('summary').click();
    assert.equal(await initialCuriosity.getByText('Analysis step complete',{exact:true}).count(),1);
    assert.equal(await initialCuriosity.getByRole('progressbar').count(),0);checks++;
    await initialCuriosity.locator('summary').click();
    const priorRequests=requests;
    await page.evaluate(()=>{
      const original=performance.now.bind(performance),anchor=original();
      window.__cycleOriginalNow=original;
      Object.defineProperty(performance,'now',{configurable:true,value:()=>anchor+65000});
      window.VP3TopOfMindFeedV1.startTaskClocks();
    });
    assert.match(await tasks.locator('[data-specialist-task="workflow:9"]').textContent(),/Last engagement 3m ago/);
    assert.equal(requests,priorRequests,'elapsed time advances locally without an extra API request');checks++;
    await page.locator('#chatInput').fill('Unrelated draft');
    assert.match(await tasks.locator('[data-specialist-task="workflow:9"]').textContent(),/Last engagement 3m ago/);checks++;
    await page.evaluate(()=>Object.defineProperty(performance,'now',{configurable:true,value:window.__cycleOriginalNow}));
    await refresh();
    assert.equal(await tasks.locator('details').getAttribute('open'),'','poll/refresh retains the accordion selection');checks++;
    await summary.focus();
    await page.evaluate(()=>window.dispatchEvent(new Event('vp3:chat-specialists-changed')));
    assert.equal(await summary.evaluate(element=>element===document.activeElement),true,'status events preserve keyboard focus');checks++;
    expired=true;
    await refresh();
    await hub.locator('[data-activity-specialist="research"] [data-specialist-state="interrupted"]').waitFor();
    assert.equal(await hub.locator('[data-activity-specialist="research"]').getByRole('progressbar').count(),0);checks++;
    unavailable=true;
    await refresh();
    const curiosity=hub.locator('[data-activity-specialist="curiosity"]');
    await curiosity.locator('summary').click();
    await curiosity.getByText('Task history could not be read. Refresh to try again.',{exact:true}).waitFor();checks++;
    const box=await hub.boundingBox();assert.ok(box&&box.x>=-1&&box.x+box.width<=width+1,'Top of Mind fits the viewport');
    const overflow=await hub.evaluate(element=>element.scrollWidth>element.clientWidth+2);
    assert.equal(overflow,false,'long task titles and elapsed labels do not create horizontal overflow');checks++;
    await hub.evaluate(element=>{element.scrollTop=0;});
    await page.screenshot({path:artifacts+'/specialist-tasks-'+width+'.png'});
    await page.keyboard.press('Escape');
    assert.equal(await hub.isVisible(),false);checks++;
    assert.deepEqual(errors,[]);checks++;
    await context.close();
  }
  console.log('SPECIALIST_WORK_CYCLE_BROWSER_V1=PASS ('+checks+' cases, 4 responsive screenshots)');
}finally{await browser.close();}
