import assert from 'node:assert/strict';
import {readFile} from 'node:fs/promises';
import {chromium} from 'playwright';

// Real shared Top of Mind and Activity Hub modules. Native persistence/scope/engagement are checked by the PHP and MySQL suites.
const browser=await chromium.launch({headless:true,args:['--no-sandbox'],executablePath:process.env.PLAYWRIGHT_CHROMIUM_EXECUTABLE_PATH||undefined});

try{
  for(const width of [1440,390]){
    const page=await browser.newPage({viewport:{width,height:900},timezoneId:'America/Phoenix'});
    page.setDefaultTimeout(5000);
    let release,reads=0,started=0,roles=[];
    const gate=new Promise(r=>{release=r;});
    const errors=[];
    page.on('pageerror',err=>errors.push(err.message));
    await page.route('https://specialists.test/**',async route=>{
      const req=route.request(),url=new URL(req.url());
      if(url.pathname==='/api/activity'){
        if(url.searchParams.get('view')!=='task_history'){
          started++;
          await gate;
          await route.fulfill({status:503,json:{ok:false}}).catch(()=>{});
          return;
        }
        reads++;
        assert.equal(req.headers()['x-vp3-working-attention'],'fixture-binding');
        assert.equal(url.searchParams.get('conversation_id'),'42');
        const now=Math.floor(Date.now()/1000);
        const specialists=roles.map(id=>({
          id,state:'idle',detail:'',progress:null,
          work_cycle:{enabled:true,observed_epoch:now,checking:id==='research',next_review_epoch:now+60,
            diagnostics:{phase:'scheduled',attempt_epoch:now-7,findings:1,checked_epoch:now-7,
              reader_fault:id==='planning'?{stage:'inspection',code:'storage_collation',database_code:1267,sqlstate:'HY000'}:null}},
          task_history:{state:id==='gmail'?'ready':'empty'},
          recent_tasks:id==='gmail'?[5,4,3,2,1].map(n=>({id:'workflow:'+n,title:'Inbox check '+n,state:'completed',observed_epoch:now})):[]}));
        await route.fulfill({json:{ok:true,state:{contract:'vp3.agent.activity.v1',owner_user_id:1,agent_id:7,
          conversation_id:42,working_attention_binding:'fixture-binding',observed_at:new Date().toISOString(),
          sections:[],view:'task_history',specialists}}});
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

    roles=await page.evaluate(()=>Object.keys(window.VP3TopOfMindFeedV1.specialistNames).filter(k=>k!=='casual'));
    assert.equal(roles.length,29);
    assert.deepEqual(await page.evaluate(()=>{
      const label=window.VP3TopOfMindFeedV1.actionLabel;
      return [label({id:'image-generator'},'working','generating'),label({id:'ob1'},'thinking','thinking'),
        label({id:'planning',work_cycle:{awaiting_ob1:true}},'working','presenting')];
    }),['Creating an image','Thinking','Contributing to OB1']);
    await page.evaluate(()=>window.VP3AgentActivityHub.open());
    const hub=page.locator('#vp3AgentActivityHub');
    const gmail=hub.locator('[data-specialist-tasks="gmail"]');
    await gmail.locator('summary').waitFor();
    await gmail.locator('summary').click();
    await gmail.getByText('Inbox check 5',{exact:true}).waitFor();
    assert.equal(started,1);
    assert.equal(reads,1);
    assert.equal(await hub.locator('[data-specialist-tasks]').count(),29);
    assert.equal(await gmail.locator('[data-specialist-task]').count(),5);
    assert.match(await hub.locator('[data-activity-specialist="research"]').textContent(),/Researching/);
    assert.match(await hub.locator('[data-specialist-tasks="planning"]').textContent(),/different collations.*1267/);
    assert.match(await hub.locator('[data-specialist-tasks="ob1"]').textContent(),/No recorded tasks/);
    release();
    await page.waitForTimeout(300);
    assert.equal(await gmail.getAttribute('open'),'');
    assert.equal(await gmail.locator('[data-specialist-task]').count(),5);
    assert.equal(reads,1);
    assert.deepEqual(errors,[]);
    await page.close();
    console.log('PASS '+width+'px, independent history for 28 specialists and OB1 during a stalled and then failed overview');
  }
}finally{await browser.close();}
