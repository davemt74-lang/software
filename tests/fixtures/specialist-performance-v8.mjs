import assert from 'node:assert/strict';
import {chromium} from 'playwright';
import {execFileSync} from 'node:child_process';
import {join} from 'node:path';

export async function contention({origin,owner,alternate,request,headers,php,temp,httpOnly}){
  const contexts=[['same',owner.session],['alternate',alternate],['other',owner.other.session]];
  await Promise.all(contexts.map(async ([label,id],i)=>{
    const t=performance.now();
    const response=await request(i+1,'chat.php',{headers:{Cookie:'PHPSESSID='+id,Accept:'text/html'}});
    assert.equal(response.status,200,label);
    assert.match(await response.text(),/id="chatThread"/);
    const ms=Math.ceil(performance.now()-t);
    console.log('ACCOUNT8',label,ms,response.headers.get('server-timing')?.replace(/vp3_trace;desc="[^"]+"/,'trace'));
    assert.ok(ms<2000);
  }));
  const marker='Synthetic private draft 817';
  const post=async(action,extra={})=>{
    const t=performance.now();
    const response=await request(1,'api/chat-v236.php?agent=7',{method:'POST',headers:{...headers,'Content-Type':'application/json'},
      body:JSON.stringify({action,conversation_id:8,csrf_token:owner.csrf,...extra})});
    const payload=await response.json();
    assert.equal(response.status,200,JSON.stringify(payload).slice(0,330));
    assert.equal(payload.ok,true);
    console.log('API8',action,Math.ceil(performance.now()-t));
    return payload;
  };
  if(httpOnly){
    const initial=await post('load');
    assert.ok(initial.messages.some(m=>m.id==103));
    await post('send',{message:marker,input_mode:'text'});
    const replay=await post('load');
    for(const message of [marker,'Offline acknowledgment 817'])assert.equal(replay.messages.filter(m=>m.message===message).length,1);
    console.log('PASS one submission and one saved response after HTTP reload');
    return;
  }
  const browser=await chromium.launch({executablePath:process.env.PLAYWRIGHT_CHROMIUM_EXECUTABLE_PATH||undefined});
  try{
    const ctx=await browser.newContext({serviceWorkers:'block'});
    await ctx.addCookies([{name:'PHPSESSID',value:owner.session,url:origin,httpOnly:true,sameSite:'Lax'}]);
    const page=await ctx.newPage();
    await page.route('**/*',r=>new URL(r.request().url()).origin===origin?r.continue():r.abort());
    await page.goto(origin+'/chat.php',{waitUntil:'domcontentloaded'});
    await page.locator('[data-chat-message-id="103"]').waitFor({timeout:5000});
    await page.locator('#chatInput').fill(marker);
    const sent=page.waitForResponse(r=>{
      if(new URL(r.url()).pathname!=='/api/chat-v236.php'||r.request().method()!=='POST')return false;
      const body=r.request().postDataJSON();
      return body?.action==='send'&&body.message===marker&&Number(body.conversation_id)===8;
    },{timeout:8000});
    await page.locator('#sendChatButton').click({timeout:3000});
    const response=await sent;
    console.log('SUBMIT8',new URL(response.url()).pathname,response.status());
    assert.equal(response.status(),200);
    assert.equal((await response.json()).ok,true);
    const row=text=>page.locator('[data-chat-message-id]').filter({hasText:text});
    await row('Offline acknowledgment 817').first().waitFor({timeout:6000});
    await page.reload({waitUntil:'domcontentloaded'});
    for(const message of [marker,'Offline acknowledgment 817']){
      const saved=row(message);
      await saved.first().waitFor({timeout:5000});
      assert.equal(await saved.count(),1);
    }
    const counts=execFileSync(php,['-r',`
      $db=new PDO('sqlite:'.$argv[1]);
      $q=$db->prepare("SELECT COUNT(*) FROM chat_messages WHERE conversation_id=8 AND role=? AND message=?");
      $q->execute(['user',$argv[2]]);echo $q->fetchColumn();
      $q->execute(['assistant',$argv[3]]);echo $q->fetchColumn();
    `,join(temp,'data.sqlite'),marker,'Offline acknowledgment 817'],{encoding:'utf8'});
    assert.equal(counts,'11');
    console.log('PASS one submission and one saved response after reload');
    // Measure only the last mile here. The PHP pace fixture verifies actual
    // source selection, OB1 review and the independent minute worker.
    await page.bringToFront();
    await page.waitForFunction(()=>document.hasFocus()&&document.visibilityState==='visible'
      &&window.STONEFELLOW_CHAT_CONTINUITY_V87?.conversationId?.()===8
      &&window.STONEFELLOW_CHAT_CONTINUITY_V87?.isReady?.()&&!document.querySelector('#chatInput')?.value);
    const question='A shot is due soon. Review who can take it?';
    const mid=Number(execFileSync(php,['-r',`
      require 'includes/specialist-events-v1.php';
      $db=new PDO('sqlite:'.$argv[1]);
      $db->exec('PRAGMA busy_timeout=2500');
      vp3_specialist_events_install_v1($db);
      $db->beginTransaction();
      vp3_specialist_event_record_v1($db,1,'tasks','test','browser-check','browser-check',
        ['agent'=>7,'chat'=>8,'revision'=>str_repeat('a',32)]);
      $event=$db->query("SELECT * FROM vp3_specialist_events_v1 WHERE source_key='browser-check'")->fetch(PDO::FETCH_ASSOC);
      $mid=vp3_specialist_event_chat_v1($db,$event,$argv[2]);
      $db->prepare("UPDATE vp3_specialist_events_v1 SET state='posted',message_id=? WHERE id=?")->execute([$mid,$event['id']]);
      vp3_role_event_v3($db,$event,$mid);
      $db->commit();
      echo $mid;
    `,join(temp,'data.sqlite'),question],{encoding:'utf8'}));
    const savedAt=performance.now();
    assert.ok(mid>103);
    const decision=page.locator('[data-chat-message-id="'+mid+'"]').filter({hasText:question});
    await decision.waitFor({state:'visible',timeout:5000});
    const elapsed=Math.ceil(performance.now()-savedAt);
    const box=await decision.boundingBox();
    assert.ok(box&&box.y<page.viewportSize().height&&box.y+box.height>0);
    assert.ok(elapsed<=5000);
    assert.equal(await decision.count(),1);
    console.log('VISIBLE8 live specialist question',elapsed,'ms');
    await page.reload({waitUntil:'domcontentloaded'});
    await decision.waitFor({state:'visible',timeout:5000});
    assert.equal(await decision.count(),1);
    console.log('PASS saved specialist question retained its message ID after reload');

    // Check the actual controls separately from the API response timings.
    // The disposable schema check is read-only. Never submit an upgrade.
    page.on('response',r=>{
      const url=new URL(r.url());
      if(url.pathname==='/api/cognitive-presentation-v510.php'&&r.status()>=400)
        console.log('PRESENTATION8',url.searchParams.get('action'),r.status());
    });
    for(let sample=1;sample<=4;sample++){
      const returning=sample===4;
      // Take independent samples on a fresh Chat document after each
      // separate Upgrade tab. The last sample returns without reloading.
      await page.bringToFront();
      if(sample>1&&!returning)await page.reload({waitUntil:'domcontentloaded'});
      await page.locator('[data-chat-message-id="103"]').waitFor({timeout:5000});
      await page.waitForFunction(()=>{
        const chat=window.STONEFELLOW_CHAT_CONTINUITY_V87;
        return chat?.conversationId?.()===8&&chat.isReady()&&!chat.isRestoring();
      },null,{timeout:5000});
      await page.evaluate(()=>{
        document.activeElement?.blur();
        window.dddKeyTargets=[];
        document.addEventListener('keydown',e=>{
          if(e.key==='d')window.dddKeyTargets.push(e.target.tagName);
        },{capture:true});
      });
      const diagnostics=page.waitForResponse(r=>{
        const url=new URL(r.url());
        return url.pathname==='/api/cognitive-presentation-v510.php'
          &&url.searchParams.get('action')==='initiative_diagnostics';
      },{timeout:5000});
      const start=performance.now();
      await page.keyboard.type('ddd');
      const report=await diagnostics.catch(async error=>{
        const details=await page.evaluate(()=>({
          keys:window.dddKeyTargets,hasFocus:document.hasFocus(),hidden:document.hidden,
          leaving:window.VP3PageLeavingV1?.(),dialog:!!document.querySelector('dialog.chat-initiative-debug[open]'),
          view:document.querySelector('#chatThread')?.dataset.view
        }));
        console.log('DASHBOARD8',sample,details);
        throw error;
      });
      assert.equal(report.status(),200);
      assert.equal((await report.json()).diagnostics.conversation_id,8);
      const dialog=page.locator('dialog.chat-initiative-debug[open]');
      // The live dashboard hides the legacy grid once it mounts.
      const ob1=dialog.locator('.ddd-rail .ddd-tile[data-id="ob1"][aria-label]');
      await ob1.waitFor({state:'visible',timeout:5000});
      assert.match(await ob1.getAttribute('aria-label'),/OB1/i);
      await dialog.locator('[data-initiative-debug-close]').click({timeout:5000});
      await dialog.waitFor({state:'hidden',timeout:5000});
      const elapsed=Math.ceil(performance.now()-start);
      console.log(returning?'INTERACTIVE8 Reopen':'INTERACTIVE8 DDD',sample,elapsed);
      assert.ok(elapsed<5000);
      if(returning)break;
      const upgrade=await ctx.newPage();
      await upgrade.route('**/*',r=>new URL(r.request().url()).origin===origin&&r.request().method()==='GET'?r.continue():r.abort());
      const began=performance.now();
      await upgrade.goto(origin+'/upgrade.php',{waitUntil:'domcontentloaded',timeout:5000});
      await upgrade.locator('#upgradeNeeded button[type="submit"]').click({trial:true,timeout:5000});
      const ready=Math.ceil(performance.now()-began);
      console.log('INTERACTIVE8 Upgrade',sample,ready);
      assert.ok(ready<5000);
      await upgrade.close();
    }
  }finally{await browser.close();}
}
