import assert from 'node:assert/strict';
import {mkdir} from 'node:fs/promises';
import {chromium} from 'playwright';
import {startProfileWorkspaceServer} from './fixtures/profile-specialist-workspace-server.mjs';

// Real endpoint, owner session, SQLite evidence, native reminder save, and browser DOM.
const server=await startProfileWorkspaceServer({analytics:true,voiceReporting:true});
let browser,page,checks=0,mode='ready';
const errors=[],mutations=[];
const check=(ok,label)=>{assert.ok(ok,label);checks++;};
try{
  await mkdir('artifacts/profile-voice-reporting',{recursive:true});
  browser=await chromium.launch({headless:true,args:['--no-sandbox'],executablePath:process.env.PLAYWRIGHT_CHROMIUM_EXECUTABLE_PATH||undefined});
  page=await browser.newPage({viewport:{width:1280,height:960},timezoneId:'America/New_York'});page.setDefaultTimeout(15000);
  page.on('pageerror',error=>errors.push(error.message));
  page.on('request',request=>{if(request.method()==='POST'&&request.url().includes('/api/'))mutations.push(request.postDataJSON());});
  await page.route('**/api/profile-specialist-workspace-v1.php**',async route=>{
    const requestMode=mode;
    const response=await route.fetch();if(!response.ok())return route.fulfill({response});
    const data=await response.json(),action=new URL(route.request().url()).searchParams.get('action');
    if(requestMode==='bad_voice'&&action==='conversation'&&data.data.voice_timeline?.calls.length){data.data.voice_timeline.calls[0].turns[0].visitor_message_id++;}
    if(requestMode==='bad_target'&&action==='analytics_period'){data.data.analytics_period.response_targets.metrics[0].current.value=-1;}
    if(requestMode==='hostile'&&action==='conversation')data.data.messages.items[0].text='<img src=x onerror="window.voiceAttack=true">';
    await route.fulfill({response,json:data});
  });
  await page.goto(server.base);await page.waitForFunction(()=>window.VP3AgentActivityHub?.openProfile&&window.VP3ProfileOwnerFollowthroughV1);
  const panel=()=>page.locator('#vp3ChatSpecialistActivity'),voice=()=>panel().locator('[data-profile-additional-period="voice"]'),targets=()=>panel().locator('[data-profile-additional-period="targets"]');
  const metric=key=>panel().locator('[data-profile-analytics-metric="'+key+'"]');
  const settled=async()=>{await page.waitForFunction(()=>{const note=document.querySelector('#vp3ChatSpecialistActivity .vp3-profile-notice');return note&&note.textContent.trim()==='';});};
  const openPeriod=async()=>{await page.evaluate(()=>VP3AgentActivityHub.openProfile({tab:'analytics',analyticsRef:fixtureSeed.analytics.ref}));await voice().waitFor();await settled();};
  const openThread=async cid=>{
    const source=[...Object.values(server.seed.voice_reporting.requests),server.seed.voice_reporting.reminder].find(row=>row.conversation_id===cid);assert.ok(source);
    await page.evaluate(cid=>VP3AgentActivityHub.openProfile({tab:'conversations',publicConversationId:cid}),cid);
    await panel().locator('[data-message-id="'+source.visitor_message_id+'"]').waitFor();await settled();
  };
  const control=async action=>{const response=await page.request.post(server.base+'/fixture/control',{data:{action}});assert.equal(response.status(),200,await response.text());};
  const refresh=async()=>{
    await settled();const action=await panel().getByRole('tab',{name:'Analytics',exact:true}).getAttribute('aria-selected')==='true'?'analytics_period':'conversation';
    const delivered=page.waitForResponse(response=>response.url().includes('/api/profile-specialist-workspace-v1.php')&&new URL(response.url()).searchParams.get('action')===action);
    await panel().getByRole('button',{name:'Refresh Profile',exact:true}).click();await (await delivered).finished();await settled();
  };
  const layout=async()=>{
    const box=await panel().boundingBox(),size=page.viewportSize();check(box&&box.x>=0&&box.y>=0&&box.x+box.width<=size.width+1&&box.y+box.height<=size.height+1,'voice and target workspace stays inside the viewport');
    check(await panel().evaluate(el=>el.scrollWidth<=el.clientWidth+1),'voice and target workspace has no horizontal overflow');
    const tiny=await panel().locator('.vp3-profile-period p,.vp3-profile-period td,.vp3-profile-period th,.vp3-profile-voice-timeline p,.vp3-profile-voice-label,.profile-owner-followthrough p').evaluateAll(nodes=>nodes.filter(node=>node.getClientRects().length&&node.textContent.trim()&&parseFloat(getComputedStyle(node).fontSize)<12).length);
    check(tiny===0,'new report and conversation details remain readable');
  };
  await openPeriod();
  for(const [key,count] of Object.entries({browser_calls_requested:3,browser_calls_connected:2,browser_calls_owner_answered:1,browser_calls_agent_routed:1,browser_calls_terminal:3,browser_calls_completed:2}))
    check((await metric(key).locator('td').first().innerText()).trim()===String(count),'actual immutable call evidence renders '+key);
  check((await voice().innerText()).includes('separately from native Profile calls')&&(await voice().innerText()).includes('Completed: 2'),'browser totals and terminal breakdown stay separate from native calls');
  check((await targets().innerText()).includes('50%')&&(await metric('owner_answers_within_target').locator('td').first().innerText()).trim()==='1','owner attainment uses verified frozen targets and exact deadline equality');
  check((await panel().locator('[data-profile-target-metric="overdue_now"]').innerText()).includes('2'),'current overdue questions are shown outside the completed-period cohort');
  const order=await panel().locator('.vp3-profile-period > .vp3-profile-period-group > h4').allTextContents();
  check(JSON.stringify(order.slice(0,4))===JSON.stringify(['Free image creations','Owner responses and knowledge gaps','Owner response targets','Visits'])&&order.indexOf('Browser phone calling')>order.indexOf('Calls'),'images remain first and browser calls follow native calls');
  await layout();await voice().scrollIntoViewIfNeeded();await page.screenshot({path:'artifacts/profile-voice-reporting/desktop-reports.png',fullPage:true});
  await page.setViewportSize({width:390,height:844});await layout();await targets().scrollIntoViewIfNeeded();await page.screenshot({path:'artifacts/profile-voice-reporting/mobile-targets.png',fullPage:true});
  const spoken=server.seed.voice_reporting.requests.spoken_answer;
  await openThread(spoken.conversation_id);await panel().getByRole('region',{name:'Browser phone conversation history'}).waitFor();
  check(await panel().locator('.vp3-profile-voice-label').count()===2&&await panel().getByText('Aurora consultations are available on Tuesdays.',{exact:true}).count()===1,'spoken question and Agent answer decorate the existing canonical messages once');
  check((await panel().innerText()).includes('does not prove it was heard')&&!(await panel().innerText()).includes('PRIVATE_PROVIDER_TWIML'),'owner timeline distinguishes saved speech from confirmed playback and excludes provider payloads');
  await layout();await page.screenshot({path:'artifacts/profile-voice-reporting/mobile-voice.png',fullPage:true});
  const reminder=server.seed.voice_reporting.reminder;
  await openThread(reminder.conversation_id);const widget=()=>panel().getByRole('region',{name:'Owner response targets and reminders'});
  await widget().waitFor();
  check((await widget().innerText()).includes('America/New_York')&&(await widget().innerText()).includes('Please ask the owner about my exact voice question.'),'conversation reminders identify the exact submitted question and local timezone');
  const originalTarget=await widget().locator('.profile-owner-followthrough-target').innerText();
  await widget().locator('summary').click();await widget().getByRole('button',{name:'Pause reminders',exact:true}).click();
  await page.waitForFunction(()=>[...document.querySelectorAll('.profile-owner-followthrough-question')].some(row=>row.textContent.includes('No reminder scheduled.')&&!row.textContent.includes('Saving reminder')&&!row.querySelector('button[type="submit"]').disabled));
  check(await widget().locator('.profile-owner-followthrough-target').innerText()===originalTarget,'real owner reminder save pauses only the prompt and preserves the response deadline');
  check(mutations.length===1&&mutations[0].action==='owner_response_reminder'&&mutations[0].owner_request_id===reminder.id&&mutations[0].conversation_id===reminder.conversation_id&&mutations[0].chat_agent_id===7&&mutations[0].chat_conversation_id===11,'reminder mutation carries exact request, conversation, and private Chat scope');
  if(await widget().locator('details').getAttribute('open')===null)await widget().locator('summary').click();const input=widget().locator('input[type="datetime-local"]');
  const time=await page.evaluate(()=>{const date=new Date(Date.now()+2*3600000),pad=value=>String(value).padStart(2,'0');return date.getFullYear()+'-'+pad(date.getMonth()+1)+'-'+pad(date.getDate())+'T'+pad(date.getHours())+':'+pad(date.getMinutes());});
  await input.fill(time);await widget().getByRole('button',{name:'Save reminder',exact:true}).click();
  await page.waitForFunction(()=>[...document.querySelectorAll('.profile-owner-followthrough-question')].some(row=>row.textContent.includes('Next reminder')&&!row.textContent.includes('Saving reminder')&&!row.querySelector('button[type="submit"]').disabled));
  check(await widget().locator('.profile-owner-followthrough-target').innerText()===originalTarget&&mutations.length===2,'an explicit future reminder changes the schedule without changing frozen target evidence');
  await layout();await page.screenshot({path:'artifacts/profile-voice-reporting/mobile-reminder.png',fullPage:true});
  await openThread(spoken.conversation_id);check(await panel().locator('.profile-owner-followthrough-question').count()===0,'changing conversations removes the previous question reminder controls');
  mode='hostile';await refresh();await panel().getByText('<img src=x onerror="window.voiceAttack=true">',{exact:true}).waitFor();check(!await page.evaluate(()=>window.voiceAttack===true)&&await panel().locator('.vp3-profile-message img').count()===0,'spoken text is rendered literally without executing markup');
  mode='bad_voice';await refresh();await panel().getByRole('button',{name:'Retry',exact:true}).waitFor();check(await panel().locator('.vp3-profile-voice-timeline').count()===0,'mismatched spoken-message projection clears the unverified conversation');
  mode='ready';await openPeriod();await control('analytics_voice_off');await refresh();await voice().waitFor();
  check((await voice().innerText()).includes('not configured')&&await metric('browser_calls_requested').count()===0,'missing event storage displays unavailable coverage without fabricated zero counters');
  await control('analytics_voice_restore');await refresh();await metric('browser_calls_requested').waitFor();
  mode='bad_target';await refresh();await panel().getByRole('button',{name:'Retry completed period',exact:true}).waitFor();check(await targets().count()===0,'invalid target metrics fail closed instead of rendering malformed attainment');
  mode='ready';await openThread(reminder.conversation_id);await widget().waitFor();await control('analytics_revoke');await refresh();await panel().getByRole('button',{name:'Reload Chat',exact:true}).waitFor();
  check(await widget().count()===0&&await panel().locator('.vp3-profile-voice-timeline').count()===0,'owner access loss removes private voice history and reminder controls');
  check(server.readWriteFailure()==='','new read projections perform no SQL writes or model dispatches');assert.deepEqual(errors,[]);check(true,'new real-browser flows produce no runtime errors');
  console.log('PROFILE_VOICE_REPORTING_BROWSER_V1=PASS ('+checks+' checks; real API/SQL; desktop and390px)');
}catch(error){if(page)try{await page.screenshot({path:'artifacts/profile-voice-reporting/failure.png',fullPage:true,timeout:5000});}catch{}error.message+='\nPHP log:\n'+server.logs();throw error;}
finally{await browser?.close();await server.close();}
