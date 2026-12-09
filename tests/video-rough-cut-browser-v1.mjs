import assert from 'node:assert/strict';
import {spawn, spawnSync, execFileSync} from 'node:child_process';
import {appendFileSync, mkdtempSync, writeFileSync, readFileSync, renameSync, rmSync} from 'node:fs';
import {tmpdir} from 'node:os';
import {fileURLToPath} from 'node:url';
import {randomUUID} from 'node:crypto';
import {createRequire} from 'node:module';
import {setTimeout as delay} from 'node:timers/promises';
import {preparePhoneSite, localPort} from './fixtures/phone-site-v1.mjs';

const {chromium} = createRequire(import.meta.url)(process.env.PLAYWRIGHT_MODULE || 'playwright');
const repo = fileURLToPath(new URL('..',import.meta.url));
const php = process.env.VP3_PHP_BINARY || 'php';
const root = mkdtempSync(tmpdir()+'/vp3-rough-cut-');
const site = root+'/web', sessions = root+'/sessions';
let server, browser, checks = 0, errors = '';
const check = (ok, label) => { assert.ok(ok,label); console.log('PASS '+label); checks++; };
const op = () => randomUUID().replaceAll('-','');
const rows = code => JSON.parse(execFileSync(php,['-r',
  "$db=new PDO('sqlite:'.$argv[1]);$db->setAttribute(PDO::ATTR_ERRMODE,PDO::ERRMODE_EXCEPTION);"+code,
  root+'/data.sqlite'],{encoding:'utf8'}));
const fixture = command => execFileSync(php,[repo+'/tests/fixtures/video-rough-cut-site-v1.php',site,command]);

try {
  const [owner, outsider] = preparePhoneSite(repo,site,sessions,php);
  appendFileSync(site+'/includes/bootstrap.php',"\ndb()->sqliteCreateFunction('NOW', static fn(): string => gmdate('Y-m-d H:i:s'));\n");
  fixture('install');
  const origin = 'http://127.0.0.1:'+await localPort();
  server = spawn(php,['-d','session.save_path='+sessions,'-d','display_errors=0','-S',origin.slice(7),'-t',site],{stdio:['ignore','ignore','pipe']});
  server.stderr.on('data',chunk => { if (/Fatal error|Parse error|Uncaught|Warning:/.test(String(chunk))) errors += chunk; });
  for (let i=0;i<100;i++) { try { if ((await fetch(origin+'/health.txt')).ok) break; } catch {} await delay(50); }

  async function ownerCall(path, action, fields = {}, headers = {}) {
    const response = await fetch(origin+path,{
      method:'POST', headers:{'Content-Type':'application/json',Cookie:'PHPSESSID='+owner.session,'X-VP3-Working-Attention':owner.binding,...headers},
      body:JSON.stringify({action,csrf_token:owner.csrf,...fields}),
    });
    const body = await response.text();
    try { return {status:response.status,...JSON.parse(body)}; }
    catch { throw new Error(path+' '+action+' returned HTTP '+response.status+' without JSON: '+body.slice(0,500)+errors); }
  }
  const rough = (action,fields,headers) => ownerCall('/api/video-rough-cut-v1.php',action,fields,headers);
  const tracking = (action,fields) => ownerCall('/api/phone-tracking-v1.php',action,fields);
  const disabled = await rough('projects');
  assert.equal(disabled.status,403,JSON.stringify(disabled));
  check(disabled.ok === false,'manual drafts require the active Video Specialist');
  fixture('enable');
  const inventory = await rough('projects');
  check(inventory.ok && inventory.projects.length === 1 && inventory.projects[0].id === 1,
    'owner project picker excludes the other account: '+JSON.stringify(inventory));
  check((await rough('preview',{project_id:2})).status === 404,'foreign source project is denied at the real API');
  check((await rough('projects',{}, {'X-VP3-Working-Attention':'wrong'})).status === 403,'stale page binding is denied');
  check((await rough('projects',{csrf_token:'wrong'})).status === 419,'rough cut requests require the owner CSRF token');

  const invite = await tracking('invite',{request_id:randomUUID()});
  assert.equal(invite.ok,true,JSON.stringify(invite));
  const claimResponse = await fetch(origin+'/api/phone-location-v1.php',{
    method:'POST',headers:{'Content-Type':'application/json','X-VP3-Phone':'1'},
    body:JSON.stringify({action:'claim',invite:invite.invite,name:'Camera phone'}),
  });
  const claim = await claimResponse.json();
  assert.equal(claim.ok,true);
  const holderCookie = claimResponse.headers.getSetCookie().find(value => value.startsWith('vp3_phone_device_v1=')).split(';')[0];
  assert.equal((await tracking('approve',{device_id:claim.device.id,generation:claim.device.generation,request_id:randomUUID(),allow_location:false})).ok,true);
  const holder = await fetch(origin+'/api/phone-location-v1.php',{
    method:'POST',headers:{'Content-Type':'application/json','X-VP3-Phone':'1',Cookie:holderCookie},body:'{"action":"status"}',
  }).then(response => response.json());
  const binding = {device_id:holder.device.id,generation:holder.device.generation};
  assert.equal((await tracking('editor_access',{...binding,expected_revision:0,enabled:true})).ok,true);
  assert.equal((await tracking('editor_destination',{...binding,expected_revision:0,project_id:1,auto_add:true})).ok,true);
  check((await rough('projects',{}, {Cookie:holderCookie})).status === 401,'paired phone cannot open the private draft workspace');

  const video = readFileSync(repo+'/tests/fixtures/phone-camera-recording-vp8.webm');
  for (const title of ['Opening','Answer','Closing','Unreviewed']) {
    const data = new FormData();
    for (const [key,value] of Object.entries({
      ...binding,action:'media_submit_chunk',submission_id:op(),editor_revision:1,route_revision:1,index:0,
      total_bytes:video.length,mime_type:'video/webm',title,duration_seconds:1,
    })) data.append(key,String(value));
    data.append('chunk',new Blob([video]),'take.webm');
    const uploaded = await fetch(origin+'/api/phone-location-v1.php?media_submit=1',{
      method:'POST',headers:{Cookie:holderCookie,'X-VP3-Phone':'1'},body:data,
    }).then(response => response.json());
    assert.equal(uploaded.ok,true,JSON.stringify(uploaded));
  }
  const receipts = rows("echo json_encode($db->query('SELECT asset_id,agent_id,conversation_id,receipt_id AS message_id FROM vp3_phone_media_submissions_v1 ORDER BY receipt_id')->fetchAll(PDO::FETCH_ASSOC));");
  const chatConfig = {userId:1,csrf:owner.csrf,workingAttentionBinding:owner.binding,agentId:0};
  const article = row => `<article data-chat-conversation-id="${row.conversation_id}" data-chat-message-id="${row.message_id}" data-chat-message-role="assistant"><div class="message-body"></div></article>`;
  writeFileSync(site+'/rough-cut-owner.html',`<!doctype html><meta name="viewport" content="width=device-width">
    <link rel="stylesheet" href="agent-activity-hub-v1.css"><link rel="stylesheet" href="video-rough-cut-v1.css">
    <link rel="stylesheet" href="phone-media-review-v1.css">
    <button id="videoSpecialist">Video Specialist</button><main id="chatThread">${receipts.map(article).join('')}</main>
    <script>
    window.STONEFELLOW_CHAT=${JSON.stringify(chatConfig)};
    window.VP3_ORB_CONFIG={activityEndpoint:'api/agent-activity-hub-v1.php',csrf:STONEFELLOW_CHAT.csrf};
    window.STONEFELLOW_CHAT_CONTINUITY={agentId:()=>0,conversationId:()=>${receipts[0].conversation_id},
      isReady:()=>true,phoneCameraScope:()=>({owner:1,agent:0,conversation:${receipts[0].conversation_id}})};
    </script>
    <script data-review-endpoint="api/phone-tracking-v1.php" src="phone-media-review-owner-v1.js"></script>
    <script data-rough-cut-endpoint="api/video-rough-cut-v1.php" src="video-rough-cut-v1.js"></script>
    <script src="agent-activity-hub-v1.js"></script>
    <script>
    ${JSON.stringify(receipts)}.forEach((take,i)=>VP3PhoneMediaReviewOwnerV1.mount(document.querySelectorAll('article')[i],take));
    document.querySelector('#videoSpecialist').onclick=event=>VP3AgentActivityHub.openSpecialist('video',event.currentTarget,{label:'Video Specialist'});
    </script>`);
  browser = await chromium.launch({headless:true,args:['--no-sandbox','--use-fake-device-for-media-stream','--use-fake-ui-for-media-stream'],...(process.env.PLAYWRIGHT_CHROMIUM_EXECUTABLE_PATH
    ? {executablePath:process.env.PLAYWRIGHT_CHROMIUM_EXECUTABLE_PATH} : {})});
  const context = await browser.newContext({viewport:{width:360,height:820}});
  await context.addCookies([{name:'PHPSESSID',value:owner.session,url:origin}]);
  const page = await context.newPage();
  const pageErrors = [];
  page.on('pageerror',error => pageErrors.push(error.message));
  await page.goto(origin+'/rough-cut-owner.html');
  for (const index of [0,1,2]) {
    const card = page.locator('#chatThread article').nth(index);
    await card.getByText('Review take / request retake',{exact:true}).click();
    await card.getByRole('button',{name:'Approve take',exact:true}).click();
    await card.getByText('Approved',{exact:true}).waitFor();
  }
  check((await rough('preview',{project_id:1})).takes.length === 3,'three actual Chat approvals reach the saved project with the editor closed');
  const originalTimeline = rows("echo $db->query('SELECT timeline_json FROM video_editor_projects WHERE id=1')->fetchColumn();");

  await page.locator('#videoSpecialist').click();
  const popup = page.getByRole('dialog',{name:'Video Specialist'});
  await popup.getByRole('button',{name:'Draft a rough cut'}).click();
  await popup.getByText('Interview',{exact:true}).waitFor({state:'attached'});
  await popup.getByLabel('Source project').selectOption('1');
  await popup.getByText('3 selected · 3 seconds',{exact:true}).waitFor();
  check(await popup.getByText('Unreviewed',{exact:true}).count() === 0,'unapproved takes never appear in the specialist draft picker');
  const fits = await popup.evaluate(node => node.scrollWidth <= node.clientWidth + 2);
  check(fits,'the rough cut stays within the existing specialist popup at phone width');
  await popup.getByRole('button',{name:'Move Answer up'}).click();
  await popup.getByLabel('In (s) for Answer',{exact:true}).fill('0.2');
  await popup.getByLabel('Out (s) for Answer',{exact:true}).fill('0.8');
  await popup.getByText('3 selected · 2.6 seconds',{exact:true}).waitFor();
  check(await popup.locator('ol li').first().getByText('Answer',{exact:true}).count() === 1,
    'owner can reorder and trim the suggested sequence before saving');
  await popup.getByRole('button',{name:'Preview Answer'}).click();
  await popup.locator('video').waitFor();
  await popup.getByRole('button',{name:'Close preview'}).click();
  check(await popup.locator('video').count() === 0,'inline preview is removed when closed');

  let firstOperation;
  await page.route('**/api/video-rough-cut-v1.php',async route => {
    const request = route.request().postDataJSON();
    if (request.action !== 'save') return route.continue();
    if (firstOperation) { assert.equal(request.operation_id,firstOperation); return route.continue(); }
    firstOperation = request.operation_id;
    const response = await route.fetch();
    assert.ok(response.ok(),await response.text());
    return route.abort();
  });
  await popup.getByRole('button',{name:'Save rough cut'}).click();
  await popup.getByRole('button',{name:'Retry save'}).click();
  await popup.getByRole('link',{name:'Open draft in Video Editor'}).waitFor();
  check(rows("echo $db->query('SELECT COUNT(*) FROM vp3_video_rough_cut_saves_v1')->fetchColumn();") === 1,
    'a committed save with a lost response opens its one draft on retry');
  assert.deepEqual(rows("echo $db->query('SELECT timeline_json FROM video_editor_projects WHERE id=1')->fetchColumn();"),originalTimeline);
  await page.setViewportSize({width:1280,height:900});
  await popup.getByRole('link',{name:'Open draft in Video Editor'}).click();
  await page.waitForURL(url => url.pathname.endsWith('/video-editor.php') && url.searchParams.get('project') === '3');
  await page.locator('.video-v90-clip').first().waitFor();
  const editorAssets = await page.locator('.video-v90-clip').count();
  check(editorAssets === 3,'the canonical Video Editor opens the saved draft with all three editable clips');
  await page.evaluate(() => {
    window.playedTakes = [];
    document.getElementById('videoPreviewVideo').addEventListener('playing', event => {
      window.playedTakes.push(Number(new URL(event.target.currentSrc).searchParams.get('id')));
    });
  });
  const expected = [receipts[1].asset_id,receipts[0].asset_id,receipts[2].asset_id].map(Number);
  let heldFirst = false;
  await page.route('**/media-library-file-v86.php?*',async route => {
    if (!heldFirst && Number(new URL(route.request().url()).searchParams.get('id')) === expected[0]) {
      heldFirst = true;
      await delay(750);
    }
    await route.continue();
  });
  await page.locator('#videoTimelinePlay').click();
  try {
    await page.waitForFunction(ids => ids.every(id => window.playedTakes.includes(id)),expected,{timeout:10000});
  } catch (error) {
    const playback = await page.evaluate(() => {
      const video = document.getElementById('videoPreviewVideo');
      return {played:window.playedTakes,src:video.currentSrc,mediaError:video.error?.message,
        status:document.querySelector('.video-preview-stage')?.innerText,ready:video.readyState};
    });
    throw new Error(error.message+' '+JSON.stringify({expected,playback,pageErrors,errors}));
  }
  check(heldFirst && (await page.evaluate(() => [...new Set(window.playedTakes)])).join(',') === expected.join(','),
    'real playback preserves all three clips in order even when the first trimmed take loads slowly');
  check(!pageErrors.length&&!errors,'rough cut flow produced no PHP or script errors: '+pageErrors.join('; ')+errors);
  console.log(`VIDEO_ROUGH_CUT_BROWSER_V1=PASS (${checks} cases)`);
  if (process.argv.includes('--with-export')) {
    const before = checks;
    await page.locator('#videoExportMp4').click();
    const pane = page.getByRole('dialog',{name:'MP4 exports'});
    await pane.getByText('Queued',{exact:true}).waitFor();
    check(rows("echo $db->query(\"SELECT COUNT(*) FROM vp3_video_exports_v1 WHERE project_id=3 AND state='queued'\")->fetchColumn();")===1,
      'Export MP4 queues one job from the actual editor draft');
    const runWorker = () => {
      const result = spawnSync(php,['-d','session.save_path='+sessions,site+'/video-export-worker-v1.php'],{encoding:'utf8',timeout:120000});
      assert.ok(result.stdout, result.error?.message||result.stderr);
      return JSON.parse(result.stdout).state;
    };
    await page.close();
    check(runWorker()==='ready','the CLI worker finishes the draft export with the editor closed');
    const reopened = await context.newPage();
    reopened.on('pageerror',error=>pageErrors.push(error.message));
    await reopened.setViewportSize({width:1280,height:900});
    await reopened.goto(origin+'/video-editor.php?project=3');
    await reopened.locator('#videoMainMenuToggle').click();
    await reopened.getByRole('button',{name:'Recent exports'}).click();
    const link = reopened.getByRole('link',{name:'Download MP4'});
    const media = await link.getAttribute('href');
    const [download] = await Promise.all([reopened.waitForEvent('download'),link.click()]);
    await download.saveAs(root+'/downloaded.mp4');
    const info = JSON.parse(execFileSync(process.env.VP3_VIDEO_FFPROBE||'ffprobe',[
      '-v','error','-show_entries','stream=codec_name,nb_frames:format=duration','-of','json',root+'/downloaded.mp4',
    ],{encoding:'utf8'}));
    check(info.streams[0].codec_name==='h264'&&info.streams[1].codec_name==='aac'&&Number(info.streams[0].nb_frames)===78
      &&Math.abs(Number(info.format.duration)-2.6)<0.05,'the reopened editor downloads a valid MP4 of the trimmed 2.6-second rough cut');
    check((await fetch(new URL(media,origin),{headers:{Cookie:'PHPSESSID='+outsider.session}})).status===404,
      'another signed-in account cannot download the completed MP4');
    const privateMedia = await fetch(new URL(media,origin),{method:'HEAD',headers:{Cookie:'PHPSESSID='+owner.session}});
    check(privateMedia.ok&&privateMedia.headers.get('cache-control')?.includes('no-store'),
      'private export bytes are never reused from an earlier browser account’s cache');
    check(!pageErrors.length&&!errors,'export and reopen produce no PHP or script errors: '+pageErrors.join('; ')+errors);
    console.log(`VIDEO_EXPORT_BROWSER_V1=PASS (${checks-before} cases)`);

    const deliveryStart = checks;
    const conversation = Number(receipts[0].conversation_id);
    const [receipt] = rows(`echo json_encode($db->query("SELECT c.*,j.asset_id FROM vp3_video_export_chat_v1 c JOIN vp3_video_exports_v1 j ON j.id=c.export_id WHERE project_id=3")->fetchAll());`);
    check(receipt.delivered===1 && receipt.conversation_id===conversation && receipt.announced===0
      && runWorker()==='idle', 'the closed-editor worker saves one completion card in the original private Chat');
    const history = await ownerCall('/api/chat.php','load',{conversation_id:conversation,agent_context:{user_agent_id:0}});
    check(history.ok&&history.messages.filter(message=>message.id===receipt.message_id).length===1,
      'the real Chat history endpoint hydrates the same single export receipt');
    const topOfMind = async cid => fetch(`${origin}/api/agent-top-of-mind-v1.php?scope=chat&agent_id=0&conversation_id=${cid}`,{
      headers:{Cookie:'PHPSESSID='+owner.session,'X-VP3-Working-Attention':owner.binding},
    }).then(response=>response.json());
    const top = await topOfMind(conversation);
    check(top.ok && top.state.video_exports.some(item=>item.message_id===receipt.message_id&&item.state==='ready')
      && (await topOfMind(9)).state.video_exports.length===0,
      'Top of Mind links the exact Chat receipt and excludes another thread');
    writeFileSync(site+'/export-owner-chat.html',`<!doctype html><meta name="viewport" content="width=device-width,initial-scale=1">
      <link rel="stylesheet" href="chat.css">
      <link rel="stylesheet" href="production-video-v1.css">
      <div class="chat-app"><aside class="chat-sidebar"><button id="newChatButton">New chat</button><div id="chatHistory"></div></aside>
      <main class="chat-main"><header class="chat-topbar">Agent Chat</header><section class="chat-thread" id="chatThread"><div id="chatWelcome" hidden></div></section>
      <div class="chat-composer-shell" id="chatComposerShell"><form class="chat-composer" id="chatForm"><textarea id="chatInput"></textarea>
      <button id="sendChatButton">Send</button></form></div></main></div>
      <script>window.STONEFELLOW_CHAT=${JSON.stringify({...chatConfig,endpoint:'/api/chat.php',initialView:'chat',initialConversationId:conversation})};</script>
      <script>
      window.fakeVoice={active:null,starts:0};
      class FixtureRecognizer{start(){fakeVoice.active=this;fakeVoice.starts++;this.onstart?.();}abort(){this.onend?.();}stop(){this.onend?.();}}
      window.SpeechRecognition=FixtureRecognizer;
      window.emitRevisionVoice=text=>{const r=fakeVoice.active;r?.onresult?.({resultIndex:0,results:[Object.assign([{transcript:text}],{isFinal:true})]});r?.onend?.();};
      </script><script src="task-controls-voice-v1.js"></script><script src="production-video-v1.js"></script><script src="chat.js"></script>`);
    const chatPage = await context.newPage();
    chatPage.on('pageerror',error=>pageErrors.push(error.message));
    await chatPage.goto(origin+'/export-owner-chat.html');
    const message = id => chatPage.locator(`[data-chat-message-id="${id}"][data-chat-message-role="assistant"]`);
    const ready = message(receipt.message_id);
    await ready.getByText('Export ready',{exact:false}).waitFor();
    check((await ready.getByRole('link',{name:'Open project'}).getAttribute('href')).includes('project=3')
      && (await ready.getByRole('link',{name:'Preview',exact:true}).getAttribute('href'))===media,
      'normal Chat rendering exposes the private preview and exact saved project');
    const [chatDownload] = await Promise.all([chatPage.waitForEvent('download'),ready.getByRole('link',{name:'Download MP4'}).click()]);
    await chatDownload.saveAs(root+'/chat-download.mp4');
    check(readFileSync(root+'/chat-download.mp4').equals(readFileSync(root+'/downloaded.mp4')),
      'the Chat card downloads the exact verified 2.6-second cut');

    await reopened.bringToFront();
    await reopened.goto(origin+`/video-editor.php?project=3&agent=system&conversation_id=${conversation}`);
    await reopened.locator('#videoMainMenuToggle').click();
    await reopened.getByRole('textbox',{name:'Project title'}).fill('Retry this cut');
    await reopened.locator('#videoMainMenuToggle').click();
    await reopened.locator('#videoExportMp4').click();
    await reopened.getByRole('dialog',{name:'MP4 exports'}).getByText('Queued',{exact:true}).waitFor();
    await reopened.close();
    const source = rows(`echo json_encode($db->query("SELECT file_path FROM user_media_assets WHERE id=${Number(receipts[0].asset_id)}")->fetchColumn());`);
    renameSync(site+'/'+source,site+'/'+source+'.temporarily-missing');
    assert.equal(runWorker(),'failed');
    renameSync(site+'/'+source+'.temporarily-missing',site+'/'+source);
    const [failure] = rows(`echo json_encode($db->query("SELECT c.* FROM vp3_video_export_chat_v1 c JOIN vp3_video_exports_v1 j ON j.id=c.export_id WHERE j.state='failed'")->fetchAll());`);
    const denied = await ownerCall('/api/video-export-v1.php','retry',
      {export_id:failure.export_id,message_id:failure.message_id,csrf_token:outsider.csrf},
      {Cookie:'PHPSESSID='+outsider.session,'X-VP3-Working-Attention':outsider.binding});
    check(denied.status===404,'a different signed-in owner cannot replay the failed card’s retry');
    await chatPage.bringToFront();
    await chatPage.reload();
    const failedCard = message(failure.message_id);
    const retry = failedCard.getByRole('button',{name:'Retry export'});
    await retry.waitFor();
    check(await failedCard.getByRole('link',{name:'Download MP4'}).count()===0
      && (await failedCard.innerText()).includes('Export failed'),
      'a failed worker presents the reason and Retry export without a download');
    await retry.click();
    await failedCard.locator('[data-video-export-status]').filter({hasText:'Retry queued.'}).waitFor();
    check(runWorker()==='ready','one trusted Chat click requeues the original saved cut');
    await chatPage.reload();
    const recovered = rows(`echo json_encode($db->query("SELECT message_id FROM vp3_video_export_chat_v1 WHERE export_id='${failure.export_id}'")->fetchColumn());`);
    await message(recovered).getByRole('link',{name:'Download MP4'}).waitFor();
    check(recovered!==failure.message_id && await failedCard.getByRole('button',{name:'Retry export'}).count()===0
      && runWorker()==='idle','one ready card follows the retry and the old failure is no longer actionable');
    check(!pageErrors.length&&!errors,'Chat export delivery produced no PHP or script errors: '+pageErrors.join('; ')+errors);
    console.log(`VIDEO_EXPORT_CHAT_BROWSER_V1=PASS (${checks-deliveryStart} cases)`);

    const productionStart=checks,production='a'.repeat(32),story='b'.repeat(32);
    const attachToProduction=async (messageId,shared,storyId=story)=>{
      await chatPage.bringToFront();
      await message(messageId).getByRole('button',{name:'Add to Production',exact:true}).click();
      const picker=chatPage.getByRole('dialog',{name:'Add video to production'});
      try {
        await picker.getByLabel('Production',{exact:true}).selectOption(production,{timeout:10000});
      } catch (error) {
        throw new Error(error.message+' '+JSON.stringify(await chatPage.evaluate(()=>({
          module:!!window.VP3ProductionVideoV1,dialog:document.querySelector('.production-video-dialog')?.innerText,
          selects:[...document.querySelectorAll('.production-video-dialog select')].map(s=>({html:s.outerHTML,disabled:s.disabled}))
        })))+' '+pageErrors.join('; ')+errors);
      }
      await picker.getByLabel('Story (optional)',{exact:true}).selectOption(storyId);
      assert.equal(await picker.getByLabel('Sharing',{exact:true}).inputValue(),'private');
      if(shared)await picker.getByLabel('Sharing',{exact:true}).selectOption('team');
      const bounds=await picker.boundingBox();
      assert.ok(bounds&&bounds.x>=0&&bounds.x+bounds.width<=391);
      await picker.getByRole('button',{name:shared?'Share for review':'Save private draft',exact:true}).click();
      const link=picker.getByRole('link',{name:'Open in Production Desk'});
      await link.waitFor();
      const destination=new URL(await link.getAttribute('href'),origin);
      assert.equal(destination.searchParams.get('production'),production);
      const saved=destination.searchParams.get('source');
      await picker.getByRole('button',{name:'Close',exact:true}).click();
      return {saved,href:destination.href};
    };
    await chatPage.setViewportSize({width:390,height:844});
    const firstDelivery=await attachToProduction(receipt.message_id,false);
    const firstUrl=origin+'/production-desk-media-v1.php?production='+production+'&node='+firstDelivery.saved;
    check((await fetch(firstUrl,{headers:{Cookie:'PHPSESSID='+outsider.session}})).status===404,
      'the real mobile Chat picker saves a private story-linked draft without exposing bytes to the producer');
    const contributor=await context.newPage();
    contributor.on('pageerror',error=>pageErrors.push(error.message));
    await contributor.goto(firstDelivery.href);
    const contribution=contributor.getByRole('dialog').getByRole('region',{name:'Finished video review'});
    await contribution.getByText('Version 1 · Private draft',{exact:true}).first().waitFor();
    await contribution.getByRole('button',{name:'Share for review',exact:true}).click();
    await contribution.getByText('Version 1 · Awaiting review',{exact:true}).first().waitFor();
    const producerContext=await browser.newContext({viewport:{width:1280,height:900}});
    await producerContext.addCookies([{name:'PHPSESSID',value:outsider.session,url:origin}]);
    const producer=await producerContext.newPage();producer.on('pageerror',error=>pageErrors.push(error.message));
    await producer.goto(firstDelivery.href);
    const review=producer.getByRole('dialog').getByRole('region',{name:'Finished video review'});
    await review.getByRole('button',{name:'Approve',exact:true}).waitFor();
    const [teamDownload]=await Promise.all([producer.waitForEvent('download'),review.getByRole('link',{name:'Download MP4',exact:true}).click()]);
    await teamDownload.saveAs(root+'/production-approved-first.mp4');
    check(readFileSync(root+'/production-approved-first.mp4').equals(readFileSync(root+'/chat-download.mp4')),
      'sharing the private draft authorizes the production owner to download the exact rendered file');
    await review.getByRole('button',{name:'Approve',exact:true}).click();
    await review.getByText('Version 1 · Approved',{exact:true}).first().waitFor();
    check(await review.getByRole('button',{name:'Approve',exact:true}).count()===0,
      'the owner’s review approves version one through the real Production Desk');
    const nextDelivery=await attachToProduction(recovered,true);
    await producer.goto(nextDelivery.href);
    await review.getByText('Version 2 · Awaiting review',{exact:true}).first().waitFor();
    check(await review.getByText('Version 1 · Approved',{exact:true}).count()===1,
      'version two awaits review while the earlier exported cut remains approved');
    await review.getByRole('textbox',{name:'Review notes'}).fill('Tighten the introduction.');
    await review.getByRole('button',{name:'Request revisions',exact:true}).click();
    await review.getByText('Version 2 · Revisions requested',{exact:true}).first().waitFor();
    await contributor.goto(nextDelivery.href);
    await contribution.getByText('Tighten the introduction.',{exact:true}).waitFor();
    check(await contribution.getByRole('link',{name:'Open video project',exact:true}).count()===1
      && await contribution.getByRole('button',{name:'Approve',exact:true}).count()===0,
      'the contributor sees the request and editor link while owner approval remains owner-only');
    const revisionStart=checks;
    const revisionTask=rows(`echo json_encode($db->query("SELECT task_id FROM vp3_desk_video_revision_tasks_v1 WHERE request_node_id='${nextDelivery.saved}'")->fetchColumn());`);
    const revisionInfo=async(uid=owner,id=revisionTask)=>(await ownerCall('/api/production-desk-v1.php','node_read',
      {production_id:production,id,csrf_token:uid.csrf},{Cookie:'PHPSESSID='+uid.session,'X-VP3-Working-Attention':uid.binding})).node.source.task;
    check(runWorker()==='idle'&&/^[a-f0-9]{32}$/.test(revisionTask),'the existing closed-editor worker delivers an assigned revision without another render');
    const revisionMessage=rows(`echo json_encode($db->query("SELECT message_id FROM vp3_desk_video_revision_signals_v1 WHERE task_id='${revisionTask}'")->fetchColumn());`);
    await chatPage.bringToFront();await chatPage.reload();
    const revisionCard=message(revisionMessage);
    await revisionCard.getByRole('button',{name:'Acknowledge',exact:true}).waitFor();
    check((await revisionCard.innerText()).includes('Tighten the introduction.')
      &&await revisionCard.getByRole('link',{name:'Open editor',exact:true}).count()===1,
      'actual private Chat history shows the linked revision instructions and one-click actions');
    await chatPage.locator('#chatInput').fill('Keep my unsent Chat draft');
    await revisionCard.getByRole('button',{name:'Acknowledge',exact:true}).click();
    await revisionCard.getByText('Revision acknowledged.',{exact:true}).waitFor();
    check((await revisionInfo()).video_revision.state==='acknowledged'&&await chatPage.locator('#chatInput').inputValue()==='Keep my unsent Chat draft',
      'acknowledgement writes the same production task without consuming an unrelated Chat draft');
    await revisionCard.getByRole('button',{name:'🎤 Reply',exact:true}).click();
    await chatPage.waitForFunction(()=>window.fakeVoice.starts===1);
    await chatPage.evaluate(()=>window.emitRevisionVoice('Start revisions'));
    await revisionCard.getByText('Revision work started.',{exact:true}).waitFor();
    check((await revisionInfo()).progress==='in_progress','a simulated microphone reply starts the exact revision without a Chat round trip');
    const remind=revisionCard.getByLabel('Remind in days',{exact:true});
    check(await remind.locator('option').count()===30,'the Chat snooze selector contains exactly 1–30 days');
    await remind.selectOption('30');
    await revisionCard.getByRole('button',{name:'Remind me',exact:true}).click();
    await revisionCard.getByText('Reminder saved for 30 day(s) from now.',{exact:true}).waitFor();
    check((await revisionInfo()).video_revision.reminder_epoch>=Date.now()/1000+30*86400-90,'one click saves the selected relative reminder on the native task');
    await revisionCard.getByRole('button',{name:'🎤 Reply',exact:true}).click();
    await chatPage.waitForFunction(()=>window.fakeVoice.starts===2);
    await chatPage.evaluate(()=>window.emitRevisionVoice('Remind me in three days'));
    await revisionCard.getByText('Reminder saved for 3 day(s) from now.',{exact:true}).waitFor();
    check((await revisionInfo()).video_revision.reminder_epoch<Date.now()/1000+3*86400+60,'the constrained spoken reminder uses the same native scheduling action');
    await revisionCard.getByRole('button',{name:'🎤 Reply',exact:true}).click();
    await chatPage.waitForFunction(()=>window.fakeVoice.starts===3);
    await chatPage.evaluate(()=>window.emitRevisionVoice('I will send an updated introduction.'));
    const replyInput=revisionCard.getByRole('textbox',{name:'Revision reply'});
    await replyInput.waitFor();
    check(await replyInput.inputValue()==='I will send an updated introduction.','unstructured speech remains an editable reply until the user sends it');
    await revisionCard.getByRole('button',{name:'Send reply',exact:true}).click();
    await revisionCard.getByText('Reply saved.',{exact:true}).waitFor();
    check((await revisionInfo()).progress_note==='I will send an updated introduction.','sending dictated feedback updates the native task and its history');
    writeFileSync(site+'/task-sidebar-fixture.php',readFileSync(repo+'/tests/fixtures/production-task-sidebar-page-v1.php'));
    const openSidebar=async(ctx,account)=>{
      const p=await ctx.newPage();p.on('pageerror',error=>pageErrors.push(error.message));p.setDefaultTimeout(12000);
      await p.setViewportSize({width:390,height:844});
      await p.route('**/production-task-activity-fixture**',route=>route.fulfill({json:{ok:true,state:{
        contract:'vp3.agent.activity.v1',owner_user_id:account===owner?1:2,agent_id:7,conversation_id:10,working_attention_binding:account.binding,
        observed_at:new Date().toISOString(),agent_name:'Agent',poll_seconds:30,coverage:{},
        pages:Object.fromEntries(['tasks','lists','reminders'].map(id=>[id,{next_cursor:null}])),
        sections:['tasks','lists','reminders'].map(id=>({id,label:id,items:[]}))
      }}}));
      await p.route('**/production-task-controls-fixture**',route=>route.fulfill({json:{ok:true,items:[],next_cursor:''}}));
      await p.goto(origin+'/task-sidebar-fixture.php');await p.getByRole('button',{name:'Tasks and Lists',exact:true}).click();
      const popup=p.locator('.vp3-chat-specialist-activity');
      await popup.getByRole('button',{name:'Open workspace',exact:true}).click();
      await popup.getByRole('button',{name:'My Production Tasks',exact:true}).click();
      return {p,popup,row:id=>popup.locator('[data-production-task-id="'+id+'"]')};
    };
    const assigneeSidebar=await openSidebar(context,owner);
    const assignedRow=assigneeSidebar.row(revisionTask);
    await assignedRow.getByText('Revisions in progress',{exact:true}).waitFor();
    check(await assignedRow.getByRole('button',{name:'Mark complete',exact:true}).count()===0
      &&await assigneeSidebar.popup.evaluate(n=>n.scrollWidth<=n.clientWidth+1),
      'the real mobile Tasks & Lists popup has the linked work and no premature completion control or horizontal overflow');
    const ownerSidebar=await openSidebar(producerContext,outsider);
    await ownerSidebar.popup.getByLabel('Production assignment view',{exact:true}).selectOption('managed_revisions');
    const managedRow=ownerSidebar.row(revisionTask);
    await managedRow.getByText('Revisions in progress',{exact:true}).waitFor();
    await managedRow.getByText('Revision priority and reminders',{exact:true}).click();
    const scheduled=await ownerSidebar.p.evaluate(()=>{
      const local=ms=>{const d=new Date(ms),pad=n=>String(n).padStart(2,'0');return d.getFullYear()+'-'+pad(d.getMonth()+1)+'-'+pad(d.getDate())+'T'+pad(d.getHours())+':'+pad(d.getMinutes());};
      return {due:local(Date.now()+7*86400000),reminder:local(Date.now()+86400000)};
    });
    await managedRow.getByLabel('Priority (10 is urgent)',{exact:true}).selectOption('10');
    await managedRow.getByLabel('Due date and time',{exact:true}).fill(scheduled.due);
    await managedRow.getByLabel('Reminder date and time',{exact:true}).fill(scheduled.reminder);
    await managedRow.getByLabel('Recurring reminder',{exact:true}).selectOption('7');
    await managedRow.getByRole('button',{name:'Save revision settings',exact:true}).click();
    await ownerSidebar.popup.getByText('Revision settings saved.',{exact:true}).waitFor();
    const configured=(await revisionInfo()).video_revision;
    check(configured.priority===10&&configured.repeat_days===7&&configured.due_epoch>0&&configured.reminder_epoch>0,
      'the owner edits the real deadline, urgent rating and recurring reminder from the same specialist popup');
    await assigneeSidebar.popup.getByRole('button',{name:'Refresh tasks',exact:true}).click();
    await assignedRow.getByText('Priority 10/10 · Urgent',{exact:true}).waitFor();
    check(await assigneeSidebar.p.locator('#chatInput').inputValue()==='Unsaved Chat draft','the assignee sees the owner’s saved settings without replacing the sidebar’s Chat draft');
    await producer.bringToFront();
    await review.getByRole('button',{name:'Approve',exact:true}).click();
    await review.getByText('Version 2 · Approved',{exact:true}).first().waitFor();
    await review.getByText('Version 1 · Previously approved',{exact:true}).waitFor();
    check(await review.getByText('Tighten the introduction.',{exact:true}).count()===1,
      'the latest approval keeps the earlier cut and original revision instructions in history');
    await assigneeSidebar.popup.getByLabel('Production task filter',{exact:true}).selectOption('completed');
    await assignedRow.getByText('Approved and completed',{exact:true}).waitFor();
    check((await revisionInfo()).completed&&!(await revisionInfo()).video_revision.reminder_epoch,
      'owner approval completes the linked task in the existing sidebar and ends all scheduled revision reminders');
    await chatPage.bringToFront();await chatPage.reload();
    await revisionCard.getByText(/Video revision approved/).waitFor();
    check(await revisionCard.locator('[data-video-revision-command]').count()===0,'the previous Chat receipt refreshes to approved rather than retaining stale response controls');
    const revisionBrowserChecks=checks-revisionStart-1;
    await review.getByRole('button',{name:'Open version 1',exact:true}).click();
    await review.getByText('Version 1 · Previously approved',{exact:true}).first().waitFor();
    check((await review.getByRole('link',{name:'Download MP4',exact:true}).getAttribute('href')).includes(firstDelivery.saved),
      'the historical approved cut retains an independent authorized download');
    await producer.goto(origin+'/production-desk.php?production='+production+'&source='+story);
    const storyPanel=producer.getByRole('dialog');
    await storyPanel.getByRole('heading',{name:'Finished videos',exact:true}).waitFor();
    check(await storyPanel.getByRole('button',{name:/Version 2 · Approved/}).count()===1,
      'the actual story inspector links the current approved cut');
    const replacementStart=checks,revisionStory=op();
    const madeStory=await ownerCall('/api/production-desk-v1.php','story_create',
      {production_id:production,id:revisionStory,operation_id:op(),title:'Revision resubmission',note:'',shared:true,folder_id:null,csrf_token:outsider.csrf},
      {Cookie:'PHPSESSID='+outsider.session,'X-VP3-Working-Attention':outsider.binding});
    assert.equal(madeStory.ok,true,JSON.stringify(madeStory));
    const originCut=await attachToProduction(receipt.message_id,true,revisionStory);
    await chatPage.goto(origin+'/health.txt');
    await producer.goto(originCut.href);
    await review.getByRole('textbox',{name:'Review notes'}).fill('Replace this ending.');
    await review.getByRole('button',{name:'Request revisions',exact:true}).click();
    await review.getByText('Version 1 · Revisions requested',{exact:true}).first().waitFor();
    const resubmitTask=rows(`echo json_encode($db->query("SELECT task_id FROM vp3_desk_video_revision_tasks_v1 WHERE request_node_id='${originCut.saved}'")->fetchColumn());`);
    const foreground=await ownerCall('/api/chat.php','activity',{conversation_id:conversation,agent_context:{user_agent_id:0},phone_updates:true,after_id:1});
    const currentSignal=rows(`echo json_encode($db->query("SELECT message_id FROM vp3_desk_video_revision_signals_v1 WHERE task_id='${resubmitTask}'")->fetchColumn());`);
    const delivered=foreground.ok&&Number(currentSignal)>0&&foreground.phone_updates?.some(update=>Number(update.message_id)===Number(currentSignal));
    assert.ok(delivered,JSON.stringify({status:foreground.status,ok:foreground.ok,error:foreground.error,signal:currentSignal,updates:foreground.phone_updates}));
    check(delivered,'foreground private Chat polling can deliver the saved revision without waiting for the export worker');
    await chatPage.goto(origin+'/export-owner-chat.html');
    const draftCut=await attachToProduction(recovered,false,revisionStory);
    check((await revisionInfo(owner,resubmitTask)).video_revision.state==='open','a second exported MP4 saved privately leaves the revision task open');
    await contributor.goto(draftCut.href);
    await contribution.getByRole('button',{name:'Share for review',exact:true}).click();
    await contribution.getByText('Version 2 · Awaiting review',{exact:true}).first().waitFor();
    await assigneeSidebar.popup.getByLabel('Production task filter',{exact:true}).selectOption('open');
    const resubmitRow=assigneeSidebar.row(resubmitTask);
    await resubmitRow.getByText('Awaiting video approval',{exact:true}).waitFor();
    check((await resubmitRow.getByRole('link',{name:'Open submitted cut (version 2)',exact:true}).getAttribute('href')).includes(draftCut.saved),
      'sharing a later export links its exact preview to the same task and awaits approval');
    await producer.goto(originCut.href);await review.getByRole('button',{name:'Approve',exact:true}).click();
    await review.getByText('Version 1 · Approved',{exact:true}).first().waitFor();
    check(!(await revisionInfo(owner,resubmitTask)).completed,'approving the original cut cannot prematurely finish a later submission');
    await producer.goto(draftCut.href);await review.getByRole('button',{name:'Approve',exact:true}).click();
    await review.getByText('Version 2 · Approved',{exact:true}).first().waitFor();
    await assigneeSidebar.popup.getByLabel('Production task filter',{exact:true}).selectOption('completed');
    await resubmitRow.getByText('Approved and completed',{exact:true}).waitFor();
    check((await revisionInfo(owner,resubmitTask)).video_revision.approved_node_id===draftCut.saved
      &&await review.getByText('Version 1 · Previously approved',{exact:true}).count()===1,
      'the actual revised-cut review completes exactly its linked task and retains the approved predecessor');
    const replacementChecks=checks-replacementStart;
    const inboxStart=checks,inboxStory=op();
    const ownerDesk=(action,fields={})=>ownerCall('/api/production-desk-v1.php',action,{...fields,csrf_token:outsider.csrf},
      {Cookie:'PHPSESSID='+outsider.session,'X-VP3-Working-Attention':outsider.binding});
    assert.equal((await ownerDesk('story_create',{production_id:production,id:inboxStory,operation_id:op(),title:'Owner review inbox',note:'',shared:true,folder_id:null})).ok,true);
    const inboxDraft=await attachToProduction(receipt.message_id,true,inboxStory);
    const currentReview=async(id,filter='pending')=>(await ownerDesk('video_review_queue',{filter})).items.find(x=>x.id===id);
    const ownerTask=(await currentReview(inboxDraft.saved)).review_work.task_id;
    await ownerSidebar.popup.locator('[data-task-workspace]').getByRole('button',{name:'Back',exact:true}).click();
    await ownerSidebar.popup.getByRole('button',{name:'Review Inbox',exact:true}).click();
    const inbox=ownerSidebar.popup.locator('[data-production-review-inbox]'),inboxRow=id=>inbox.locator('[data-review-delivery="'+id+'"]');
    let pendingCut=inboxRow(inboxDraft.saved);
    await pendingCut.getByRole('button',{name:'Approve this cut',exact:true}).waitFor();
    check(await pendingCut.getByRole('link',{name:'Open review task',exact:true}).count()===1
      &&(await pendingCut.getByRole('link',{name:'Preview exact video',exact:true}).getAttribute('href')).includes(inboxDraft.saved)
      &&await ownerSidebar.popup.evaluate(n=>n.scrollWidth<=n.clientWidth+1),
      'owner Review Inbox opens inside the existing mobile Tasks & Lists popup with the exact preview and task');
    await pendingCut.getByText('Review priority and reminders',{exact:true}).click();
    await pendingCut.getByLabel('Priority (10 is urgent)',{exact:true}).selectOption('10');
    await pendingCut.getByLabel('Review deadline',{exact:true}).fill(scheduled.due);
    await pendingCut.getByLabel('Reminder date and time',{exact:true}).fill(scheduled.reminder);
    await pendingCut.getByLabel('Recurring reminder',{exact:true}).selectOption('2');
    await pendingCut.getByRole('button',{name:'Save review settings',exact:true}).click();
    try{await inbox.getByText('Review settings saved.',{exact:true}).waitFor();}
    catch(e){throw Error(e.message+' · '+await inbox.innerText()+' · '+pageErrors.join('; ')+errors);}
    const reviewSettings=(await currentReview(inboxDraft.saved)).review_work;
    check(reviewSettings.priority===10&&reviewSettings.repeat_days===2&&reviewSettings.task_id===ownerTask,
      'priority, deadline and recurring date/time settings persist on the original native owner task');
    await pendingCut.getByRole('button',{name:'Archive review task',exact:true}).click();
    await pendingCut.getByRole('button',{name:'Restore review task',exact:true}).waitFor();
    check(!(await currentReview(inboxDraft.saved)).review_work.reminder_epoch,'archiving review work cancels reminders but retains the cut');
    await pendingCut.getByRole('button',{name:'Restore review task',exact:true}).click();
    await pendingCut.getByRole('button',{name:'Remind in',exact:true}).waitFor();
    const remindDays=pendingCut.getByLabel('Remind in days',{exact:true});
    check(await remindDays.locator('option').count()===30,'the Review Inbox offers exactly thirty relative calendar-day choices');
    await remindDays.selectOption('30');await pendingCut.getByRole('button',{name:'Remind in',exact:true}).click();
    await inbox.getByText('Review reminder saved.',{exact:true}).waitFor();
    check((await currentReview(inboxDraft.saved)).review_work.reminder_epoch>=Date.now()/1000+30*86400-90,'the selected relative reminder writes its actual scheduled time');
    check(runWorker()==='idle','closed-editor worker delivers owner review signals without starting another export');
    const ownerConversation=10;
    const reviewerConfig={userId:2,agentId:0,workingAttentionBinding:outsider.binding,csrf:outsider.csrf,endpoint:'/api/chat.php',initialView:'chat',initialConversationId:ownerConversation};
    writeFileSync(site+'/production-review-owner-chat.html',readFileSync(site+'/export-owner-chat.html','utf8')
      .replace(/window\.STONEFELLOW_CHAT=.*?;<\/script>/,()=> 'window.STONEFELLOW_CHAT='+JSON.stringify(reviewerConfig)+';</script>')
      .replace('<script src="chat.js">','<script src="production-review-inbox-v1.js"></script><script src="chat.js">')
      .replace('<link rel="stylesheet" href="chat.css">','<link rel="stylesheet" href="chat.css"><link rel="stylesheet" href="production-review-inbox-v1.css">'));
    const reviewChat=await producerContext.newPage();reviewChat.on('pageerror',error=>pageErrors.push(error.message));
    await reviewChat.goto(origin+'/production-review-owner-chat.html');
    const signalFor=id=>rows(`echo json_encode($db->query("SELECT message_id FROM vp3_desk_video_review_signals_v1 WHERE delivery_node_id='${id}' AND signal_kind='requested'")->fetchColumn());`);
    const ownerCard=id=>reviewChat.locator('[data-chat-message-id="'+signalFor(id)+'"][data-chat-message-role="assistant"]');
    const reviewCard=ownerCard(inboxDraft.saved);
    await reviewCard.getByRole('button',{name:'Approve this cut',exact:true}).waitFor();
    const reviewTop=await fetch(origin+'/api/agent-top-of-mind-v1.php?scope=chat&agent_id=0&conversation_id=10',{
      headers:{Cookie:'PHPSESSID='+outsider.session,'X-VP3-Working-Attention':outsider.binding}}).then(r=>r.json());
    check(reviewTop.ok&&reviewTop.state.production_video_reviews?.some(x=>x.message_id===signalFor(inboxDraft.saved)&&x.priority===10)
      &&(await reviewCard.innerText()).includes('Priority 10/10'),'Top of Mind and native owner Chat identify the exact urgent review');
    await reviewChat.locator('#chatInput').fill('Keep my private unsent draft');
    await reviewCard.getByLabel('Remind in days',{exact:true}).selectOption('3');
    await reviewCard.getByRole('button',{name:'Remind in',exact:true}).click();
    await reviewCard.getByText('Review reminder saved for 3 day(s) from now.',{exact:true}).waitFor();
    check((await currentReview(inboxDraft.saved)).review_work.reminder_epoch<Date.now()/1000+3*86400+60,'the native Chat quick reminder uses the same saved owner task');
    await reviewCard.getByRole('button',{name:'🎤 Review by voice',exact:true}).click();
    await reviewChat.waitForFunction(()=>window.fakeVoice.starts===1);
    await reviewChat.evaluate(()=>window.emitRevisionVoice('Yes'));
    const dictated=reviewCard.getByRole('textbox',{name:'Revision instructions',exact:true});
    await dictated.waitFor();
    check(await dictated.inputValue()==='Yes'&&!!(await currentReview(inboxDraft.saved)),'ambiguous spoken answers never silently approve a cut');
    await reviewCard.getByRole('button',{name:'🎤 Review by voice',exact:true}).click();
    await reviewChat.waitForFunction(()=>window.fakeVoice.starts===2);
    await reviewChat.evaluate(()=>window.emitRevisionVoice('Please use a shorter closing scene.'));
    await reviewCard.getByRole('button',{name:'Send revision request',exact:true}).click();
    await reviewCard.getByText('Revisions requested. Contributor follow-through is linked.',{exact:true}).waitFor();
    const revisionItem=await currentReview(inboxDraft.saved,'revisions');
    check(revisionItem.review_work.completed&&revisionItem.revision_task_id&&await reviewChat.locator('#chatInput').inputValue()==='Keep my private unsent draft',
      'one-click dictated revision feedback closes exact owner review, opens contributor work and preserves Chat draft');
    const inboxReplacement=await attachToProduction(recovered,true,inboxStory);
    check(runWorker()==='idle','a real shared replacement generates the next owner review');
    await reviewChat.reload();const replacementCard=ownerCard(inboxReplacement.saved);
    await replacementCard.getByRole('button',{name:'🎤 Review by voice',exact:true}).click();
    await reviewChat.waitForFunction(()=>window.fakeVoice.starts===1);
    await reviewChat.evaluate(()=>window.emitRevisionVoice('Approve this cut'));
    await replacementCard.getByText('Approved. Prepare the delivery checklist in Review Inbox.',{exact:true}).waitFor();
    check((await currentReview(inboxReplacement.saved,'ready')).review_work.completed&&(await revisionInfo(owner,revisionItem.revision_task_id)).completed,
      'an explicit spoken approval completes the replacement review and contributor assignment');
    await ownerSidebar.popup.getByRole('button',{name:'Approved delivery',exact:true}).click();
    const approvedRow=inboxRow(inboxReplacement.saved);
    await approvedRow.getByText('Approved — delivery preparation needed',{exact:true}).waitFor();
    await approvedRow.getByLabel('I previewed this exact MP4',{exact:true}).check();
    await approvedRow.getByLabel('Correct approved version confirmed',{exact:true}).check();
    await approvedRow.getByLabel('Delivery destination confirmed',{exact:true}).check();
    await approvedRow.getByLabel('Intended destination',{exact:true}).fill('Client delivery folder');
    await approvedRow.getByRole('button',{name:'Save delivery checklist',exact:true}).click();
    await approvedRow.getByText('Ready for delivery — not published',{exact:true}).waitFor();
    check((await currentReview(inboxReplacement.saved,'ready')).review_work.checklist.ready,'approved checklist readiness is explicit and does not publish a file');
    await producer.goto(origin+'/production-desk.php');
    await producer.getByRole('button',{name:'Review Inbox',exact:true}).click();
    await producer.getByRole('dialog').getByRole('button',{name:'Approved delivery',exact:true}).click();
    await producer.locator('[data-review-delivery="'+inboxReplacement.saved+'"]').getByText('Ready for delivery — not published',{exact:true}).waitFor();
    check(true,'Production Home opens the same saved review inbox and checklist');
    await ownerSidebar.popup.getByRole('button',{name:'Close',exact:true}).click();
    await ownerSidebar.p.getByRole('button',{name:'Video Specialist',exact:true}).click();
    await ownerSidebar.popup.getByRole('button',{name:'Review Inbox',exact:true}).click();
    const videoInbox=ownerSidebar.popup.locator('[data-production-review-inbox]');
    await videoInbox.getByRole('button',{name:'Approved delivery',exact:true}).click();
    await videoInbox.locator('[data-review-delivery="'+inboxReplacement.saved+'"]').getByText('Ready for delivery — not published',{exact:true}).waitFor();
    check(await ownerSidebar.popup.evaluate(n=>n.scrollWidth<=n.clientWidth+1),'Video Specialist opens the same approved checklist inside its mobile popup');

    await assigneeSidebar.popup.locator('[data-task-workspace]').getByRole('button',{name:'Back',exact:true}).click();
    await assigneeSidebar.popup.getByRole('button',{name:'Review Inbox',exact:true}).click();
    await assigneeSidebar.popup.getByText('No matching video reviews.',{exact:true}).waitFor();
    check(await assigneeSidebar.popup.locator('[data-review-delivery]').count()===0,'the contributor Review Inbox never exposes the production owner’s private queue');
    const receiptCard=videoInbox.locator('[data-review-delivery="'+inboxReplacement.saved+'"]');
    await receiptCard.getByText('Record delivery',{exact:true}).click();
    await receiptCard.getByLabel('Delivered to',{exact:true}).fill('Client screening');
    await receiptCard.getByLabel('Receipt link (optional)',{exact:true}).fill('https://example.test/proof');
    await receiptCard.getByLabel('I delivered this exact cut',{exact:true}).check();
    await receiptCard.getByRole('button',{name:'Save delivery record'}).click();
    await receiptCard.getByText('1 delivery recorded',{exact:true}).waitFor();
    await receiptCard.getByText('Delivery history',{exact:true}).click();
    check(await receiptCard.getByRole('link',{name:'Receipt',exact:true}).getAttribute('href')==='https://example.test/proof',
      'the specialist records an actual destination and opens the receipt on the exact approved cut');
    const inboxChecks=checks-inboxStart;
    const revoke=await ownerCall('/api/production-desk-v1.php','member_remove',
      {production_id:production,user_id:1,expected_revision:1,operation_id:op(),csrf_token:outsider.csrf},
      {Cookie:'PHPSESSID='+outsider.session,'X-VP3-Working-Attention':outsider.binding});
    check(revoke.ok&&(await fetch(firstUrl,{headers:{Cookie:'PHPSESSID='+outsider.session}})).status===404
      &&(await fetch(firstUrl,{headers:{Cookie:holderCookie}})).status===401,
      'revoking the contributor withdraws previously shared MP4 access and paired holders cannot read the desk');
    check(!pageErrors.length&&!errors,'production delivery and review produce no PHP or script errors: '+pageErrors.join('; ')+errors);
    console.log(`PRODUCTION_VIDEO_DELIVERY_BROWSER_V1=PASS (${checks-productionStart-revisionBrowserChecks-replacementChecks-inboxChecks} cases)`);
    console.log(`PRODUCTION_VIDEO_REVISION_FOLLOWTHROUGH_BROWSER_V1=PASS (${revisionBrowserChecks+replacementChecks} cases)`);
    console.log(`PRODUCTION_VIDEO_REVIEW_INBOX_BROWSER_V1=PASS (${inboxChecks} cases)`);
  }
  const {checkStoryCut}=await import('./fixtures/production-story-cut-browser-v1.mjs');
  // End the export/review sessions before opening a fresh desktop and phone on the fixture server.
  for (const previous of browser.contexts()) await previous.close();
  const desktop = await browser.newContext({viewport:{width:1280,height:900}});
  await desktop.addCookies([{name:'PHPSESSID',value:owner.session,url:origin}]);
  await checkStoryCut({context:desktop,origin,owner,ownerCall,tracking,holderCookie,binding,video,op,check});
  check(!errors,'story planning and video handoff complete without PHP errors: '+errors);
} finally {
  await browser?.close();
  server?.kill();
  rmSync(root,{recursive:true,force:true});
}
