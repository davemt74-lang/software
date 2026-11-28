import assert from 'node:assert/strict';
import {mkdirSync,writeFileSync} from 'node:fs';
import {join,resolve} from 'node:path';
import {startMusicCatalogCheckFixture} from './music-catalog-check-fixture-v1.mjs';
import {catalogCapture,catalogContrast} from './music-catalog-browser-helpers-v1.mjs';

// Actual private Chat, voice NDJSON, current-reference readers, Top of Mind and
// native destination HTTP. Only speech hardware/synthesis use explicit adapters.
const playwright=await import(process.env.PLAYWRIGHT_MODULE||'playwright');
const engine=process.env.MUSIC_CATALOG_CHECK_BROWSER||'chromium';assert.ok(['chromium','webkit'].includes(engine));
const artifacts=resolve(process.env.MUSIC_CATALOG_CHECK_ARTIFACT_DIR||`artifacts/music-catalog-check-v1/${engine}`);mkdirSync(artifacts,{recursive:true});
const f=await startMusicCatalogCheckFixture(),contexts=[],screenshots=[],evidence=[],errors=[],requests=[];
const query='Check catalog metadata for workspace 330';
let browser,checks=0;
const equal=(a,b,label)=>{assert.deepEqual(a,b,label);checks++;};
const ok=(value,label)=>{assert.ok(value,label);checks++;};
const cards=page=>page.locator('[data-music-catalog-check][data-catalog-check-source="chat"]');
const mindCard=page=>page.locator('[data-music-catalog-check][data-catalog-check-source="top-of-mind"]');
const changed=(page,action)=>page.waitForResponse(response=>new URL(response.url()).pathname==='/api/music-catalog-check-v1.php'&&response.request().postDataJSON()?.action===action);
const capture=async(page,anchor,name)=>{await catalogCapture(page,anchor,join(artifacts,name+'.png'),name,ok,evidence);screenshots.push(name+'.png');};
async function accepted(promise){const response=await promise,data=await response.json();equal(response.status(),200,JSON.stringify(data));equal(data.ok,true,JSON.stringify(data));return data;}
async function settled(card){await card.waitFor({state:'visible'});await card.page().waitForFunction(node=>node?.isConnected&&node.getAttribute('aria-busy')==='false',await card.elementHandle());}
async function ready(page){await page.waitForFunction(()=>window.VP3MusicCatalogCheckV1&&window.STONEFELLOW_CHAT_CONTINUITY?.isReady?.()
  &&!window.STONEFELLOW_CHAT_CONTINUITY?.isRestoring?.()&&window.STONEFELLOW_CHAT_CONTINUITY?.conversationId?.()===14
  &&[...document.querySelectorAll('[data-music-catalog-check]')].every(node=>node.getAttribute('aria-busy')==='false'));}
function speechHardware(){
  const recognizers=[];window.__catalogSpeech=[];
  window.SpeechRecognition=class{constructor(){this.started=false;recognizers.push(this);}start(){this.started=true;queueMicrotask(()=>this.onstart?.());}stop(){this.started=false;queueMicrotask(()=>this.onend?.());}abort(){this.stop();}};
  window.__catalogRecognizers=recognizers;
  window.__catalogSay=text=>{const active=recognizers.findLast(item=>item.started);if(!active)throw new Error('The production voice client has not started recognition.');active.onresult({resultIndex:0,results:[{0:{transcript:text,confidence:.99},isFinal:true}]});};
  Object.defineProperty(navigator,'mediaDevices',{configurable:true,value:undefined});
  window.StonefellowPremiumVoiceV122=()=>({warm:async()=>true,stop(){},
    createStream(callbacks={}){let started=false,resolve;const promise=new Promise(done=>{resolve=done;});return {started:promise,push(value){window.__catalogSpeech.push(value);if(!started){started=true;callbacks.onStart?.();resolve(true);}},end(){queueMicrotask(()=>callbacks.onEnd?.());},stop(){}};},
    speak:async(value,callbacks={})=>{window.__catalogSpeech.push(value);callbacks.onStart?.();queueMicrotask(()=>callbacks.onEnd?.());return true;}});
  const fetch=window.fetch.bind(window);window.__catalogVoice=[];
  window.fetch=async(input,init)=>{
    const url=new URL(input instanceof Request?input.url:String(input),location.href);
    if(url.origin!==location.origin||url.pathname!=='/api/chat-stream-v121.php'||init?.method!=='POST')return fetch(input,init);
    const item={request:JSON.parse(init.body),complete:false};window.__catalogVoice.push(item);
    const response=await fetch(input,init);item.status=response.status;item.contentType=response.headers.get('content-type');
    void response.clone().text().then(body=>{item.body=body;item.complete=true;},error=>{item.error=String(error);item.complete=true;});return response;
  };
}
async function pageFor(width,height){
  const context=await browser.newContext({viewport:{width,height},hasTouch:width<600,locale:'en-US',timezoneId:'UTC'});contexts.push(context);
  const [name,...parts]=f.cookie.split('=');await context.addCookies([{name,value:parts.join('='),url:f.base}]);await context.addInitScript(speechHardware);
  const page=await context.newPage();page.catalogStage='load';page.on('pageerror',error=>errors.push({message:error.message,stack:error.stack,url:page.url(),viewport:width,stage:page.catalogStage,at:new Date().toISOString()}));
  page.on('request',request=>{if(new URL(request.url()).pathname==='/api/music-catalog-check-v1.php')requests.push({width,body:request.postDataJSON()});});
  const before=f.scanCalls().length;await page.goto(f.base+'/chat.php?agent=7&conversation_id=14');await ready(page);
  equal(f.scanCalls().length,before,'Restoring actual Chat history never performs an ambient catalog scan.');return page;
}
async function send(page,message=query){
  const typed=page.waitForResponse(response=>new URL(response.url()).pathname==='/api/chat-v236.php'&&response.request().postDataJSON()?.action==='send');
  const reading=changed(page,'read');await page.locator('#chatInput').fill(message);await page.locator('#sendChatButton').click();
  const done=await accepted(typed),loaded=await accepted(reading);equal(loaded.check.reference,done.music_catalog_check_v1.reference,'The rendered card resolves the exact real typed result.');
  equal(loaded.check.result_hash,done.music_catalog_check_v1.result_hash);const card=cards(page).nth(await cards(page).count()-1);await settled(card);return {done,check:loaded.check,card};
}
async function render(card,value){
  equal(await card.getByRole('heading',{level:3}).textContent(),value.workspace.name,'The current authorized workspace is visible.');
  equal(await card.locator('[data-catalog-check-items]>li').count(),Math.min(3,value.items.length),'The initial card displays at most three saved rows.');
  equal(await card.locator('[data-catalog-check-open-review]').getAttribute('href'),new URL(value.actions.open_review.url,f.base).href,'Open review retains exact native workspace and filters.');
  const text=await card.textContent();ok(text.includes('Recent catalog check')&&text.includes('Checked')&&text.includes('Current rows verified'),'Original and current-check timing are honestly named.');
  ok(text.includes('candidate songs'),'The bounded original scan coverage is visible.');
  for(const secret of f.catalogSeed.private_sentinels)ok(!text.includes(secret),'The browser does not display private '+secret+'.');
  equal(await card.locator('[data-credit-preview],[data-credit-apply],[data-performance-review]').count(),0,'Chat has no mutation preview, Apply or review-acknowledgment control.');
  const targets=await card.locator('button,a,summary').evaluateAll(nodes=>nodes.filter(node=>node.getClientRects().length).map(node=>({label:node.textContent,height:node.getBoundingClientRect().height})));
  ok(targets.every(item=>item.height>=43.5),'Visible card actions have 44px targets: '+JSON.stringify(targets.filter(item=>item.height<43.5)));
}
async function nativeDestination(page,value,label){
  const target=await page.context().newPage();target.on('pageerror',error=>errors.push({message:error.message,stack:error.stack,url:target.url(),destination:true,at:new Date().toISOString()}));
  const list=target.waitForResponse(response=>new URL(response.url()).pathname==='/api/music-catalog-review-v1.php'&&response.request().postDataJSON()?.action==='list');
  equal((await target.goto(new URL(value.actions.open_review.url,f.base).href)).status(),200,'The real native catalog page authorizes the same owner.');
  const response=await list,data=await response.json();equal(response.status(),200,JSON.stringify(data));equal(data.ok,true);
  equal(response.request().postDataJSON().filters,value.filters,'The native controller submits the exact retained filters.');
  equal(data.filters,value.filters);equal(data.workspace.id,value.workspace.id);
  await target.locator('[data-review-results]').waitFor();await target.waitForFunction(()=>document.querySelector('[data-review-coverage]')?.textContent.includes('Checked'));
  await capture(target,target.locator('[data-review-coverage]'),'exact-review-'+label);await target.close();
}
try{
  browser=await playwright[engine].launch({headless:true,executablePath:process.env.MUSIC_CATALOG_CHECK_BROWSER_EXECUTABLE||undefined});
  for(const [width,height,label] of [[1440,1000,'desktop'],[390,844,'phone390'],[320,740,'phone320']]){
    const page=await pageFor(width,height),canonical=await f.canonicalCatalog(),before=f.scanCalls().length;
    const live=await send(page);await render(live.card,live.check);equal(f.scanCalls().length,before+1,'One deliberate typed request runs one bounded scan.');
    equal(await f.canonicalCatalog(),canonical,'Typed Chat cannot mutate catalog metadata.');
    await capture(page,live.card.locator('.vp3-catalog-check-actions').last(),'check-'+label);
    if(label==='desktop'){
      await catalogContrast(page,live.card.locator('[data-catalog-check-open-review]'),'Open review',ok,evidence);
      await catalogContrast(page,live.card.locator('[data-catalog-check-refresh]'),'Refresh catalog check',ok,evidence);
    }
    if(live.check.items.length>3){
      const scanned=f.scanCalls().length;await live.card.locator('[data-catalog-check-more]').click();
      equal(await live.card.locator('[data-catalog-check-items]>li').count(),live.check.items.length,'Expansion shows only the bounded saved reference set.');
      equal(f.scanCalls().length,scanned,'Expanding saved rows never scans the catalog.');
      await live.card.locator('[data-catalog-check-more]').click();
    }
    await live.card.getByText('What is current in this check',{exact:true}).click();
    ok((await live.card.locator('details').textContent()).includes('Duplicate checks and catalog-wide matching update only'),'Scope text does not imply that duplicate checks stay continuously fresh.');
    await capture(page,live.card.locator('details'),'coverage-'+label);await live.card.locator('summary').click();
    if(label!=='phone390')await nativeDestination(page,live.check,label);

    const beforeMind=f.scanCalls().length,mindResponse=page.waitForResponse(response=>new URL(response.url()).pathname==='/api/agent-top-of-mind-v1.php');
    await page.locator('#fixtureOpenMind').click();const mind=await accepted(mindResponse);await settled(mindCard(page));
    equal(mind.state.music_catalog_check_v1.reference,live.check.reference,'Top of Mind opens the most recent exact catalog check.');
    await render(mindCard(page),mind.state.music_catalog_check_v1);equal(f.scanCalls().length,beforeMind,'Opening Top of Mind does not run a catalog scan.');
    await capture(page,mindCard(page).locator('.vp3-catalog-check-actions').last(),'recent-check-'+label);
    await page.locator('#fixtureCloseMind').click();

    if(label==='phone390'){
      let lost=null,lostBody=null;
      await page.route('**/api/music-catalog-check-v1.php',async route=>{
        if(!lost&&route.request().postDataJSON()?.action==='check'){
          lostBody=route.request().postDataJSON();const actual=await route.fetch();equal(actual.status(),200,'Refresh really commits before delivery is interrupted.');lost=await actual.json();await route.abort('failed');
        }else await route.continue();
      });
      await live.card.locator('[data-catalog-check-refresh]').click();await live.card.locator('[data-catalog-check-retry]').waitFor({state:'visible'});
      ok(lost?.ok,'The retry case lost the delivery of an actual durable check.');const once=await f.catalogCounts(),scanned=f.scanCalls().length;
      await capture(page,live.card.locator('[data-catalog-check-retry]'),'retry-phone390');
      const reply=changed(page,'check');await live.card.locator('[data-catalog-check-retry]').click();const retried=await accepted(reply);await settled(live.card);
      equal(retried.replayed,true);equal(retried.check.reference,lost.check.reference);equal(retried.check.result_hash,lost.check.result_hash);
      equal(requests.filter(item=>item.width===390&&item.body?.action==='check').at(-1).body,lostBody,'Retry preserves exact UUID, workspace, filters and private Chat scope.');
      equal(await f.catalogCounts(),once);equal(f.scanCalls().length,scanned,'A lost-response retry does not scan again.');await page.unroute('**/api/music-catalog-check-v1.php');
    }
    if(label==='desktop'){
      const beforeVoice=f.scanCalls().length,index=await page.evaluate(()=>window.__catalogVoice.length),reading=changed(page,'read');
      await page.getByRole('button',{name:'Start voice conversation',exact:true}).click();
      await page.waitForFunction(()=>window.__catalogRecognizers.some(item=>item.started));
      await page.evaluate(text=>window.__catalogSay(text),query);await page.waitForFunction(index=>window.__catalogVoice[index]?.complete,index);
      const captured=await page.evaluate(index=>window.__catalogVoice[index],index);
      equal(captured.status,200,'The shipped voice client reaches actual PHP NDJSON.');ok(captured.contentType.startsWith('application/x-ndjson')&&!captured.error,'The actual voice response completed without transport errors.');
      equal([captured.request.message,captured.request.conversation_id,captured.request.input_mode],[query,14,'voice']);
      const done=captured.body.trim().split('\n').map(line=>JSON.parse(line)).findLast(event=>event.type==='done')?.data;
      ok(done?.ok&&done.music_catalog_check_v1,'Actual voice returns an authorized opaque catalog reference.');
      const loaded=await accepted(reading);equal(loaded.check.reference,done.music_catalog_check_v1.reference);const voiceCard=cards(page).last();await settled(voiceCard);await render(voiceCard,loaded.check);
      await page.waitForFunction(()=>!window.VP3ConversationControls.isBusy());await page.evaluate(()=>window.VP3ConversationControls.stop());
      equal(f.scanCalls().length,beforeVoice+1,'One spoken request performs one canonical catalog scan.');
      await capture(page,voiceCard.locator('.vp3-catalog-check-actions').last(),'voice-check-desktop');
    }
    if(label==='phone320'){
      const id=f.catalogSeed.shared_catalog_ids[0],input=(await f.catalogHelper('edit_input',{catalog_track_id:id})).data.input;
      const edit=await f.json('/api/music-song-metadata-v1.php',{csrf_token:'fixture',workspace_id:330,action:'save',...input,title:'Current canonical title after saved browser check'});
      equal(edit.response.status,200,edit.raw);equal(edit.data.ok,true);const scanned=f.scanCalls().length;
      // Let the actual background activity read settle before deliberate page
      // navigation; this case proves quiet restoration, not a transport abort.
      await page.waitForLoadState('networkidle');page.catalogStage='reload';await page.reload();await ready(page);page.catalogStage='after-reload';equal(f.scanCalls().length,scanned,'Reload revalidates saved rows without rescan.');
      const stale=cards(page).nth(await cards(page).count()-1);await settled(stale);if(await stale.locator('[data-catalog-check-more]').count())await stale.locator('[data-catalog-check-more]').click();
      const row=stale.locator('[data-catalog-check-row="'+id+'"]');await row.waitFor();
      ok((await row.textContent()).includes('This song changed since the saved check'),'Changed recording gets explicit stale guidance.');
      equal(await row.locator('a').count(),0,'A stale row has no old correction links.');
      ok(!(await row.textContent()).includes('Current canonical title after'),'Quiet restoration never substitutes fresh scan content into a retained identity.');
      await capture(page,row,'stale-row-phone320');
      const refreshed=changed(page,'check');await stale.locator('[data-catalog-check-refresh]').click();const fresh=await accepted(refreshed);await settled(stale);
      ok(fresh.check.reference.id!==live.check.reference.id,'Explicit Refresh allocates a new immutable check.');
      if(await stale.locator('[data-catalog-check-more]').count())await stale.locator('[data-catalog-check-more]').click();
      equal(await stale.locator('[data-catalog-check-row="'+id+'"] h4').textContent(),'Current canonical title after saved browser check','Explicit Refresh shows current canonical identity.');
      await f.control("INSERT INTO artist_workspaces_v181(id,artist_user_id,workspace_name) VALUES(331,1,'Second catalog workspace')");
      await f.control("INSERT INTO artist_catalog_tracks_v181(id,workspace_id,title,source_track_id,is_published,visibility) VALUES(9901,331,'Independent catalog song',0,0,'private')");
      const other=await send(page,'Check catalog metadata for workspace 331');await render(other.card,other.check);
      equal(other.check.workspace.id,331,'The comparison card belongs to a separately authorized workspace.');
      const latest=await send(page);await render(latest.card,latest.check);
      const sameIndices=await cards(page).evaluateAll(nodes=>nodes.flatMap((node,index)=>node.querySelector('h3')?.textContent==='Performance Studio'?[index]:[]));
      ok(sameIndices.length>=2,'At least two independent cards for the soon-revoked workspace are mounted.');
      const mindReply=page.waitForResponse(response=>new URL(response.url()).pathname==='/api/agent-top-of-mind-v1.php');
      await page.locator('#fixtureOpenMind').click();const mounted=await accepted(mindReply);await settled(mindCard(page));
      equal(mounted.state.music_catalog_check_v1.reference,latest.check.reference,'The mounted Top of Mind card covers the same workspace.');
      await f.control('UPDATE artist_workspaces_v181 SET artist_user_id=2 WHERE id=330');
      const denied=changed(page,'check');await mindCard(page).locator('[data-catalog-check-refresh]').click();equal((await denied).status(),403);await settled(mindCard(page));
      for(const panel of [...sameIndices.map(index=>cards(page).nth(index)),mindCard(page)]){
        await settled(panel);
        equal(await panel.locator('[data-catalog-check-open-review],[data-catalog-check-refresh],[data-catalog-check-retry]').count(),0,'Known workspace revocation removes matching current actions.');
        equal(await panel.locator('[data-catalog-check-items]').count(),0,'Known workspace revocation removes every matching rendered row.');
        ok(!(await panel.textContent()).includes('Performance Studio'),'Known workspace revocation removes the matching private workspace label.');
        ok((await panel.textContent()).includes('Workspace access changed. Reopen this check'),'Matching cards use neutral access-change guidance.');
      }
      equal(await other.card.getByRole('heading',{level:3}).textContent(),'Second catalog workspace','An unrelated authorized workspace stays visible after the403.');
      ok((await other.card.textContent()).includes('Independent catalog song'),'The unrelated workspace retains its current canonical song.');
      equal(await other.card.locator('[data-catalog-check-open-review]').count(),1,'The unrelated workspace retains its exact native action.');
      await capture(page,mindCard(page).locator('[data-catalog-check-status]'),'workspace-access-changed-phone320');
      await page.locator('#fixtureCloseMind').click();
      await capture(page,latest.card.locator('[data-catalog-check-status]'),'unavailable-phone320');
    }
    const storage=await page.evaluate(()=>JSON.stringify({local:{...localStorage},session:{...sessionStorage}}));
    for(const secret of f.catalogSeed.private_sentinels)ok(!storage.includes(secret),'Browser storage excludes unrelated private source data.');
    await page.waitForLoadState('networkidle');page.catalogStage='close';await page.context().close();
  }
  ok(requests.every(item=>['read','check'].includes(item.body?.action)),'The Chat/ToM journey issues no preview, Apply, acknowledgment or playback operation.');
  equal(errors,[],'Actual shipped Chat, voice, ToM and native destination controllers have no uncaught exceptions.');
  ok(!/PHP Warning|Fatal error|Parse error/.test(f.logs),'Actual PHP routes finish without warnings or fatal errors.');
  writeFileSync(join(artifacts,'evidence.json'),JSON.stringify({browser:engine,checks,skips:0,screenshots,evidence,externalAdapters:['speech recognition input','speech synthesis output']},null,2)+'\n');
  console.log('MUSIC_CATALOG_CHECK_BROWSER_V1=PASS '+engine+' ('+checks+' actual HTTP/UI checks; '+screenshots.length+' screenshots; zero skips)');
}catch(error){
  for(const [index,context] of contexts.entries())for(const page of context.pages())await page.screenshot({path:join(artifacts,'failure-'+index+'.png')}).catch(()=>{});
  writeFileSync(join(artifacts,'failure.json'),JSON.stringify({browser:engine,checks,error:String(error),evidence,errors,requests,server:f.logs},null,2)+'\n');throw error;
}finally{await browser?.close();f.close();}
