import {createHash} from 'node:crypto';
import fs from 'node:fs';
import path from 'node:path';
import assert from 'node:assert/strict';
import {execFileSync} from 'node:child_process';
import {createRequire} from 'node:module';
import {recoveryFixture} from './stem-recovery-fixture-v235.mjs';
const {chromium}=createRequire(import.meta.url)(process.env.PLAYWRIGHT_MODULE||'playwright');
const f=await recoveryFixture();let browser;
try{
 const assets=['admin/stem-origin-v1.js','admin/stem-origin-weights-v1.js','admin/stem-inspection-audio.js','admin/stem-adaptive.js','admin/stem-corrections.js','admin/stem-report.js','admin/stem-inspection.js','admin/stem-inspection.css','admin/stem-listening.js','admin/stem-whole-mix.js','admin/stem-refinement.js','admin/stem-mix-meter.js','admin/stem-analysis.css','admin/stem-analysis.js','admin/stem-analysis-worker.js','admin/admin.css','admin/stems-v107.css','admin/stems-extra-v107.css','admin/stem-controls.css','admin/stem-editor.js','admin/stem-master-clock-v201.js','admin/stem-buffer-scheduler-v202.js','admin/stem-loop-planner-v204.js','admin/stem-project-loader.js','admin/stem-media-loader-v235.js','admin/stem-media-health-v235.js','admin/stem-transport-v200.js','admin/stem-agent-v131.js','editor-agent.js','agent-eyes-core.js','agent-orb-adapter.js','agent-orb.js','agent-orb.css','agent-orb-particles.css','editor-agent-v87.css','editor-agent-v107.css'];
 for(const asset of assets){fs.mkdirSync(path.dirname(path.join(f.root,asset)),{recursive:true});fs.copyFileSync(asset,path.join(f.root,asset));}
 const layout=execFileSync(process.env.PHP_BINARY||'php',['-r',`
 function e($v){return htmlspecialchars((string)$v,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');}function url($p){return $p;}function stem_format_duration($v){return '0:02';}
 $source=file_get_contents('admin/stems-legacy-v108.php');$a=strpos($source,'<div class="daw-studio" id="stemStudio">');$b=strpos($source,'  <div class="daw-modal" id="recordingSaveDialog"',$a);
 $maxDuration=1.296;$sourceTempo=170;$durationMeasures=0;$project=['project_name'=>'Recovery fixture','project_sample_rate'=>48000,'time_signature'=>'4/4'];
 $stems=json_decode($argv[1],true);eval('?>'.substr($source,$a,$b-$a).'</div>');
 `,JSON.stringify(f.stems)],{encoding:'utf8'}).replace(/(<audio\b[^>]*class="stem-audio"[^>]*)(>)/g,(_,attrs,end)=>attrs.replace(/preload="[^"]*"/g,'preload="none"').replace(/\bsrc=/g,'data-stem-media-source=')+end);
 const stems=f.stems.map((row,index)=>({id:row.id,mediaVersion:'fixture-'+row.id,name:row.stem_name,role:row.stem_role,duration:row.duration_seconds,durationMetadataRecovered:index===0,storedSourceDuration:index===0?0:row.duration_seconds,offset:0,volume:1,pan:0,channels:1,sampleRate:48000,sourceTempo:170,initialSourceStart:0,initialSourceEnd:row.duration_seconds,url:'/stem-media-v34.php?id='+row.id}));
 const cfg={userId:11,trackId:1,stems,duration:1.296,sourceTempo:170,projectTitle:'Recovery fixture',csrf:f.formData.csrf};
 const healthStyle=fs.readFileSync('admin/_footer.php','utf8').match(/<style data-stem-media-health-v229>([\s\S]*?)<\/style>/)?.[1];assert.ok(healthStyle);
 const missing=f.stems.at(-1),missingPath=path.join(f.root,missing.file_path.replace(/^\//,''));fs.unlinkSync(missingPath);
 const html=`<!doctype html><html><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">${assets.filter(x=>x.endsWith('.css')).map(x=>`<link rel="stylesheet" href="/${x}">`).join('')}<style>${healthStyle}</style></head><body class="admin-canvas-mode"><div class="admin-layout admin-layout-canvas"><main class="admin-content admin-content-canvas"><header class="daw-canvas-header"><div class="daw-canvas-actions"></div></header>${layout}</main></div>
 <script>window.STONEFELLOW_STEM_STUDIO=${JSON.stringify(cfg)};window.STONEFELLOW_STUDIO_AGENT={endpoint:'/studio-test.php',userId:11,trackId:1,agentId:7,conversationId:101,csrf:'fixture'};window.STONEFELLOW_AGENT_CONTEXT={surface:'stem'};
 window.calls=[];window.StonefellowEditorAgent={build:'fixture',hasSurface:()=>true};
 window.STONEFELLOW_NOTIFICATION_CENTER={};window.StonefellowPremiumVoiceV122={};
 window.VP3_ORB_CONFIG={ownerKey:'11',agentId:99,chatUrl:'/chat.php',voiceScript:'',drawerScript:''};
 </script>${['stem-master-clock-v201','stem-buffer-scheduler-v202','stem-loop-planner-v204','stem-transport-v200','stem-media-loader-v235','stem-project-loader','stem-editor','stem-media-health-v235','stem-agent-v131'].map(x=>`<script src="/admin/${x}.js"></script>`).join('')}
 <script src="/agent-eyes-core.js"></script><script src="/agent-orb-adapter.js"></script><script src="/agent-orb.js"></script><script data-worker="/admin/stem-analysis-worker.js" src="/admin/stem-analysis.js"></script><script data-meter="/admin/stem-mix-meter.js" src="/admin/stem-whole-mix.js"></script><script src="/admin/stem-refinement.js"></script><script data-endpoint="/api/stem-listening.php" src="/admin/stem-listening.js"></script><script src="/admin/stem-inspection-audio.js"></script><script src="/admin/stem-adaptive.js"></script><script src="/admin/stem-corrections.js"></script><script src="/admin/stem-report.js"></script><script data-worker="/admin/stem-analysis-worker.js" data-revision="fixture" data-endpoint="/api/stem-inspection.php" data-master="/media.php?track=1" src="/admin/stem-inspection.js"></script></body></html>`;
 fs.writeFileSync(path.join(f.root,'fixture.html'),html);
 fs.writeFileSync(path.join(f.root,'studio-test.php'),`<?php header('Content-Type: application/json');$p=json_decode(file_get_contents('php://input'),true);echo json_encode(['ok'=>true,'session_id'=>1,'conversation_id'=>101,'history'=>[],'history_id'=>1,'assistant_message_id'=>55,'answer'=>'Your production is private.','commands'=>[]]);`);
 browser=await chromium.launch({headless:true,executablePath:process.env.CHROME_EXECUTABLE_PATH,args:['--no-sandbox','--autoplay-policy=no-user-gesture-required']});
 const page=await browser.newPage({viewport:{width:1440,height:900}}),errors=[];page.on('pageerror',e=>errors.push(e.message));
 let transient=0,sourceCalls=0;
 await page.route('**/stem-media-v34.php?id=*',async route=>{sourceCalls++;if(route.request().url().endsWith('id='+f.stems[0].id)&&transient++===0)return route.fulfill({status:503,body:'temporary'});return route.continue();});
 await page.goto(f.base+'/fixture.html');
 await page.waitForFunction(()=>window.STONEFELLOW_STUDIO_RUNTIME_V87?.getStem&&window.StonefellowStemMediaHealthV235,{timeout:15000});
 await page.waitForFunction(id=>window.StonefellowStemMediaHealthV235.snapshot().some(x=>x.id===id&&['missing','not_found'].includes(x.reason)),missing.id,{timeout:15000});
 assert.equal(await page.evaluate(()=>window.StonefellowStemProjectLoaderV232.isPlaybackReady()),false,'missing required audio keeps the gate closed');
 assert.equal(await page.locator('.vp3-orb-bar').count(),0,'no permanent bottom composer');
 fs.writeFileSync(missingPath,f.mp3);
 await page.getByRole('button',{name:'Reload and retry'}).click();
 await page.waitForFunction(()=>window.StonefellowStemProjectLoaderV232.isPlaybackReady(),{timeout:15000});
 assert.equal(await page.evaluate(()=>window.StonefellowStemMediaHealthV235.snapshot().length),0);
 const pool=await page.evaluate(()=>window.StonefellowStemMediaV235.snapshot());assert.equal(pool.stems.length,19);assert.ok(pool.stems.every(x=>x.state==='ready'));assert.ok(pool.maxActive<=2);assert.ok(sourceCalls<=22,'source loading shares bytes and retries only failed sources');
 const legacyId=f.stems[0].id;
 await page.evaluate(id=>{const bridge=window.StonefellowStemStudioV91,mix=bridge.getMixState();mix.stems[String(id)].volume=.42;mix.stems[String(id)].clips[0].sourceEnd=.05;mix.stems[String(id)].clips[0].timelineLength=.05;bridge.applyMixState(mix);},legacyId);
 const repair=page.locator(`[data-source-length-repair="${legacyId}"]`);await repair.waitFor({state:'visible'});
 assert.equal(await page.evaluate(id=>window.StonefellowStemStudioV91.getMixState().stems[String(id)].clips[0].sourceEnd,legacyId),.05,'metadata recovery preserves saved clips until the owner acts');
 await repair.click();
 const repaired=await page.evaluate(id=>window.StonefellowStemStudioV91.getMixState().stems[String(id)],legacyId);
 assert.ok(repaired.clips[0].sourceEnd>1);assert.equal(repaired.volume,.42,'source recovery preserves the mix level');
 await page.keyboard.press('Control+z');await repair.waitFor({state:'visible'});
 const undone=await page.evaluate(id=>window.StonefellowStemStudioV91.getMixState().stems[String(id)],legacyId);assert.equal(undone.clips[0].sourceEnd,.05);assert.equal(undone.volume,.42,'Undo restores only the source-length edit');
 await repair.click();
 const late=f.stems[1],latePath=path.join(f.root,late.file_path.replace(/^\//,''));
 await page.waitForFunction(id=>!!window.STONEFELLOW_STUDIO_RUNTIME_V87.getStem(id).waveformData,late.id);
 fs.unlinkSync(latePath);
 await page.evaluate(id=>{const s=window.STONEFELLOW_STUDIO_RUNTIME_V87.getStem(id);s.waveformData=null;s.waveformError=true;return window.StonefellowStemMediaHealthV235.retry(id);},late.id);
 await page.waitForFunction(id=>window.StonefellowStemMediaHealthV235.snapshot().some(x=>x.id===id),late.id);
 await page.evaluate(id=>document.querySelector(`[data-stem-audio="${id}"]`).dispatchEvent(new Event('canplay')),late.id);
 assert.equal(await page.evaluate(id=>window.StonefellowStemMediaHealthV235.snapshot().some(x=>x.id===id),late.id),true,'a stale canplay event cannot erase the newer missing-file failure');
 await page.getByRole('button',{name:`Retry loading track ${late.id}`,exact:true}).waitFor({state:'visible'});
 assert.equal(await page.locator(`.daw-arrange-row[data-arrange-stem="${late.id}"] .daw-arrange-track`).getAttribute('data-stem-media-label'),'MISSING MEDIA','the arrangement lane carries its visible failure reason');
 assert.equal(await page.evaluate(()=>window.StonefellowStemProjectLoaderV232.isPlaybackReady()),true,'late failures do not close the editor');
 fs.writeFileSync(latePath,f.mp3);await page.getByRole('button',{name:`Retry loading track ${late.id}`,exact:true}).click();
 await page.waitForFunction(id=>{const s=window.STONEFELLOW_STUDIO_RUNTIME_V87.getStem(id);return !s.mediaUnavailable&&!!s.waveformData&&!s.waveformError;},late.id,{timeout:15000});
 await (await import('./stem-inspection-browser.mjs')).inspectSong(page);
 await (await import('./stem-learning-browser.mjs')).learningChecks(browser,f);
 await (await import('./stem-adaptive-browser.mjs')).adaptiveChecks(browser,f);
 await (await import('./stem-master-browser.mjs')).masterChecks(browser,f);
 await page.getByRole('button',{name:'Analyze stems',exact:true}).click();
 const panel=page.locator('.vp3-stem-analysis');
 await panel.getByRole('button',{name:'Analyze stems',exact:true}).click();
 await page.waitForFunction(()=>window.VP3StemAnalysis.snapshot().length===19,null,{timeout:30000});
 assert.equal(await panel.locator('dl').count(),19);
 await panel.getByRole('button',{name:'Close',exact:true}).click();
 await page.waitForFunction(()=>!!window.VP3AgentOrb,{timeout:10000});
 assert.equal(await page.evaluate(()=>window.VP3_ORB_CONFIG.agentId),7,'the editor conversation overrides another default Agent consistently');
 const recordingGuard=await page.evaluate(()=>{const r=window.STONEFELLOW_STUDIO_RUNTIME_V87,original=r.isCoreRecording;try{r.isCoreRecording=()=>true;return {recording:window.VP3_ORB_ADAPTER.state().recording,busy:window.VP3_ORB_ADAPTER.busy()};}finally{r.isCoreRecording=original;}});assert.deepEqual(recordingGuard,{recording:true,busy:true},'the shared orb honors the canonical recording state');
 await page.locator('.studio-agent-trigger').click();await page.locator('.studio-agent-orb-mounted').waitFor({state:'visible'});
 assert.equal(await page.locator('iframe').count(),0,'the editor mounts its one verified conversation');
 assert.equal(await page.locator('.studio-agent-panel').count(),1);
 const mounted=await page.locator('.studio-agent-panel').boundingBox();assert.ok(mounted.x>=0&&mounted.x+mounted.width<=1441,'legacy panel transforms cannot displace the orb conversation');
 await page.locator('.studio-agent-panel textarea').fill('What needs attention in this production?');
 const request=page.waitForRequest(r=>r.url().endsWith('/studio-test.php')&&r.postDataJSON()?.action==='send');
 await page.locator('.studio-agent-panel button[type=submit]').click();const posted=(await request).postDataJSON();assert.equal(posted.state.source_analysis,undefined);assert.equal(posted.agent_id,7);assert.equal(posted.conversation_id,101);
 await page.locator('.editor-agent-line.assistant').filter({hasText:'Your production is private.'}).waitFor();
 await page.locator('.studio-agent-trigger').click();await page.locator('.studio-agent-orb-mounted').waitFor({state:'detached'});
 await page.evaluate(()=>window.VP3AgentOrb.open());await page.locator('.studio-agent-orb-mounted').waitFor({state:'visible'});
 assert.equal(await page.locator('.studio-agent-panel').count(),1);
 await page.locator('.editor-agent-line.user').filter({hasText:'What needs attention in this production?'}).waitFor();
 const fullLink=page.locator('#vp3AgentChatPopup a').first();assert.match(await fullLink.getAttribute('href'),/conversation_id=101/);
 await page.evaluate(()=>window.VP3AgentOrb.close());
 const readings=await page.evaluate(()=>{
   const api=window.StonefellowStemStudioV91,input=document.querySelector('[data-group-volume="vocals"]');
   return [0,.42,1.5,1].map(value=>{
     input.value=String(value);input.dispatchEvent(new Event('input',{bubbles:true}));
     return [api.getMixState().groups.vocals.volume,api.getAgentState().buses.find(b=>b.key==='vocals').volume];
   });
 });
 assert.deepEqual(readings,[[0,0],[.42,.42],[1.5,1.5],[1,1]]);
 await page.locator('#stemPlayButton').click();
 await page.waitForFunction(()=>window.STONEFELLOW_STUDIO_RUNTIME_V87.isPlaying(),{timeout:10000});
 const signal=await page.evaluate(async()=>{
   const runtime=window.STONEFELLOW_STUDIO_RUNTIME_V87;
   const analyser=runtime.getContext().createAnalyser();
   const master=runtime.getMasterSource();master.connect(analyser);
   try{
     const values=new Float32Array(analyser.fftSize);
     let peak=0;const start=runtime.getPosition();
     for(let i=0;i<20;i++){
       await new Promise(r=>setTimeout(r,15));
       analyser.getFloatTimeDomainData(values);
       for(const v of values)peak=Math.max(peak,Math.abs(v));
       if(peak>.00001&&runtime.getPosition()>start+.05)break;
     }
     return {peak,elapsed:runtime.getPosition()-start};
   }finally{master.disconnect(analyser);}
 });
 console.log('Master output',signal);
 assert.ok(signal.peak>.00001&&signal.elapsed>0,'transport must advance with measurable master audio');
 await page.evaluate(()=>window.STONEFELLOW_STUDIO_RUNTIME_V87.pause());
 await page.waitForTimeout(300);assert.equal(await page.evaluate(()=>window.STONEFELLOW_STUDIO_RUNTIME_V87.isPlaying()),false,'Stop remains authoritative');
 if(process.env.STEM_RECOVERY_SCREENSHOT){await page.screenshot({path:process.env.STEM_RECOVERY_SCREENSHOT,fullPage:true});}
 await page.setViewportSize({width:390,height:844});await page.locator('.studio-agent-trigger').click();
 await page.locator('.studio-agent-orb-mounted').waitFor({state:'visible'});assert.equal(await page.locator('.vp3-orb-bar').count(),0);
 const mobilePanel=await page.locator('.studio-agent-panel').boundingBox();assert.ok(mobilePanel.x>=0&&mobilePanel.x+mobilePanel.width<=391,'one composer fits the mobile popup');
 const composer=await page.locator('.studio-agent-panel textarea').boundingBox();assert.ok(composer.height<90&&composer.y+composer.height<=844,'mobile composer is visible within the viewport');
 if(process.env.STEM_RECOVERY_SCREENSHOT)await page.screenshot({path:process.env.STEM_RECOVERY_SCREENSHOT.replace('.png','-mobile.png'),fullPage:true});
 const actions=[];
 await page.route('**/studio-test.php',route=>{
   const body=route.request().postDataJSON();
   if(body.action==='feedback'){
     actions.push([body.choice,body.version,body.history_id]);
     return route.fulfill({json:{ok:true,feedback:{choice:body.choice,value:body.value},version:body.version+1}});
   }
   if(body.action==='result')return route.fulfill({json:{ok:true,candidate:{stem_id:f.stems[0].id,control:'volume',value:.42,previous:1}}});
   return route.fulfill({json:{ok:true,history_id:19,answer:'Reviewed level',commands:[]}});
 });
 await page.locator('.studio-agent-panel textarea').fill('Review level');
 await page.locator('.studio-agent-panel button[type=submit]').click();
 await page.getByRole('button',{name:'Remember for song',exact:true}).click({timeout:5000});
 await page.getByText(/Saved for this song/).waitFor({timeout:5000});
 await page.getByRole('button',{name:'Forget',exact:true}).click();
 await page.getByText(/Preference removed/).waitFor({timeout:5000});
 assert.deepEqual(actions,[['accepted',0,19],['forgotten',1,19]]);
 await page.unroute('**/studio-test.php');
 assert.equal(await page.evaluate(()=>window.VP3StemAnalysis.snapshot().length),19,'playback and seek preserve measurements for unchanged sources');
 let explanationRequest;
 await page.route('**/studio-test.php',route=>{
   const body=route.request().postDataJSON();
   if(body.action==='send'&&body.message==='What have you learned about my mix?'){
     explanationRequest=body;
     return route.fulfill({json:{ok:true,history_id:33,answer:'Two similar saved trims.',commands:[]}});
   }
   if(body.action==='send')return route.fulfill({json:{ok:true,history_id:32,answer:'Trim reviewed.',commands:[]}});
   if(body.action==='result'&&body.history_id===32)return route.fulfill({json:{ok:true,candidate:{stem_id:f.stems[0].id,control:'trim',value:0,previous:1}}});
   if(body.action==='feedback')return route.fulfill({json:{ok:true,feedback:{choice:body.choice,value:body.value},version:1}});
   return route.fulfill({json:{ok:true}});
 });
 await page.locator('.studio-agent-panel textarea').fill('Review this trim');
 await page.locator('.studio-agent-panel button[type=submit]').click();
 const reviewed=page.locator('.editor-agent-line.assistant').filter({hasText:'Trim reviewed.'});
 await reviewed.getByRole('button',{name:'Remember for song',exact:true}).click({timeout:6000});
 await reviewed.getByRole('button',{name:'What have you learned?',exact:true}).click({timeout:6000});
 await page.getByText('Two similar saved trims.',{exact:true}).waitFor({timeout:6000});
 assert.equal(explanationRequest.state.source_analysis,undefined);
 await page.waitForFunction(()=>window.VP3_ORB_ADAPTER.state().state==='idle',null,{timeout:6000});
 await page.unroute('**/studio-test.php');
 const sampleId=f.stems[0].id;
 let declined=false,shared=0;
 await page.route('**/studio-test.php',route=>{
   const body=route.request().postDataJSON();
   if(body.action==='send'){
     shared=body.state.source_analysis?.length;
     return route.fulfill({json:{ok:true,history_id:21,answer:'Try reducing trim.',commands:[],
       preview:{stem_id:sampleId,name:'First stem',peak:0,previous:0,value:-3,version:'fixture-'+sampleId}}});
   }
   if(body.action==='reject_preview')declined=body.preview_id===21;
   return route.fulfill({json:{ok:true}});
 });
 await page.locator('.studio-agent-panel textarea').fill('Suggest a mix adjustment');
 await page.locator('.studio-agent-panel button[type=submit]').click();
 const compare=page.getByRole('button',{name:'Compare A/B',exact:true});
 await compare.click({timeout:8000});
 assert.equal(shared,19);
 const dialog=page.getByRole('dialog',{name:'Compare mix adjustment'});
 const previewButton=name=>dialog.getByRole('button',{name,exact:true});
 assert.ok((await dialog.boundingBox()).width<=390);
 const trim=()=>page.evaluate(id=>window.StonefellowStemStudioV91.getMixState().stems[id].trim,sampleId);
 const gain=async db=>page.waitForFunction(([id,db])=>Math.abs(window.STONEFELLOW_STUDIO_RUNTIME_V87.getStem(id).trimNode.gain.value-10**(db/20))<.01,[sampleId,db],{timeout:4000});
 await previewButton('Play').click();
 await page.waitForFunction(()=>window.STONEFELLOW_STUDIO_RUNTIME_V87.isPlaying(),null,{timeout:5000});
 assert.ok(await dialog.isVisible(),await page.evaluate(id=>{
   const s=window.STONEFELLOW_STUDIO_RUNTIME_V87.getStem(id);
   return JSON.stringify({trim:s.trimDb,volume:s.userGain,muted:s.muted,unavailable:s.mediaUnavailable,ready:s.audio.readyState,chat:document.querySelector('.studio-agent-panel').innerText.slice(-240)});
 },sampleId));
 await previewButton('B · -3 dB').click();await gain(-3);assert.equal(await trim(),0);
 await previewButton('A · Original 0 dB').click();await gain(0);
 await dialog.getByRole('slider').press('ArrowRight');
 await gain(-2.9);assert.equal(await trim(),0);
 await previewButton('Cancel').click();await gain(0);
 await compare.click();
 await previewButton('B · -3 dB').click();
 await previewButton('Reject').click();
 await page.getByText('Rejected · mix unchanged',{exact:true}).waitFor({timeout:5000});
 assert.ok(declined);assert.equal(await trim(),0);await gain(0);
 await page.unroute('**/studio-test.php');
 const fxBase={stem_id:sampleId,name:'Test stem',peak:0,previous:null,plugin_index:0,insert:true,version:'fixture-'+sampleId,reason:'Compare the current mix.'};
 const eqPlan={...fxBase,control:'eq5.b4',label:'EQ at 4000 Hz',min:-3,max:-.5,value:-2};
 const effectState=()=>page.evaluate(id=>window.StonefellowStemStudioV91.getMixState().stems[id].plugins,sampleId);
 const beginTrial=async plan=>{
   await page.evaluate(p=>{
     const a=window.VP3StemAnalysis;
     window.trialPromise=a.compare({...p,mixKey:a.mixKey()});
   },plan);
 };
 const waitTrial=()=>page.evaluate(()=>window.trialPromise);
 await beginTrial({...fxBase,control:'compressor.threshold',label:'Compressor threshold',min:-22,max:-16,value:-19});
 await previewButton('B · -19 dB').click();
 assert.deepEqual(await page.evaluate(id=>{
   const node=window.STONEFELLOW_STUDIO_RUNTIME_V87.getStem(id).effectAudition.effect._runtime.compressor;
   return [node.threshold.value,node.ratio.value];
 },sampleId),[-19,2]);
 assert.deepEqual(await effectState(),[]);
 await previewButton('Cancel').click();assert.equal((await waitTrial()).choice,'cancel');
 const panPlan={...fxBase,plugin_index:undefined,control:'pan',previous:0,label:'Stereo pan',min:-.12,max:0,value:-.12};
 await beginTrial(panPlan);
 await previewButton('B · 12% left').click();
 const checkPan=value=>page.waitForFunction(([id,x])=>Math.abs(window.STONEFELLOW_STUDIO_RUNTIME_V87.getStem(id).panNode.pan.value-x)<.005,[sampleId,value],{timeout:4000});
 await checkPan(-.12);await previewButton('Cancel').click();await waitTrial();await checkPan(0);
 let sentEffect=false;
 await page.route('**/studio-test.php',route=>{
   const body=route.request().postDataJSON();
   if(body.action==='send'&&body.preview_id===75){
     sentEffect=true;
     return route.fulfill({json:{ok:true,history_id:76,commands:[{type:'studio_effect',stem_id:sampleId,control:'eq5.b4',value:-2}]}});
   }
   if(body.action==='send'&&body.state.source_analysis?.length===19)
     return route.fulfill({json:{ok:true,history_id:75,answer:'Compare EQ.',commands:[],preview:eqPlan}});
   return route.fulfill({json:{ok:true}});
 });
 await page.locator('.studio-agent-panel textarea').fill('Suggest EQ');
 await page.locator('.studio-agent-panel button[type=submit]').click();
 await compare.click({timeout:6000});
 await previewButton('B · -2 dB').click();
 const responseDb=await page.evaluate(id=>{
   const filter=window.STONEFELLOW_STUDIO_RUNTIME_V87.getStem(id).effectAudition.effect._runtime.filters[3];
   const mag=new Float32Array(1);
   filter.getFrequencyResponse(new Float32Array([4000]),mag,new Float32Array(1));
   return 20*Math.log10(mag[0]);
 },sampleId);
 assert.ok(Math.abs(responseDb+2)<.05);
 assert.deepEqual(await effectState(),[]);
 await previewButton('A · Original Off').click();
 assert.equal(await page.evaluate(id=>!!window.STONEFELLOW_STUDIO_RUNTIME_V87.getStem(id).effectAudition,sampleId),false);
 await previewButton('B · -2 dB').click();await previewButton('Apply B').click();
 await page.waitForFunction(id=>window.STONEFELLOW_STUDIO_RUNTIME_V87.getStem(id).plugins[0]?.params.b4===-2,sampleId,{timeout:6000});
 assert.equal(sentEffect,true);
 await page.unroute('**/studio-test.php');
 await page.waitForFunction(()=>window.VP3_ORB_ADAPTER.state().state==='idle');
 await page.evaluate(()=>window.STONEFELLOW_STUDIO_RUNTIME_V87.seekTo(0));
 const trims=()=>page.evaluate(()=>Object.values(window.StonefellowStemStudioV91.getMixState().stems).map(s=>s.trim));
 const beforeGroup=await trims();
 const moves=f.stems.slice(1,4).map(({id})=>({id,before:0,after:-2}));
 let aPass,bPass;
 await page.route('**/studio-test.php',route=>{
   const body=route.request().postDataJSON();
   if(body.action==='send'&&body.whole_a){
     aPass=body.whole_a;
     return route.fulfill({json:{ok:true,history_id:80,answer:'Master measured.',commands:[],preview:{kind:'whole',a:aPass,moves,labels:['Reduce three stems by 2 dB']}}});
   }
   if(body.action==='send'&&body.whole_b){
     bPass=body.whole_b;
     return route.fulfill({json:{ok:true,history_id:81,commands:[{type:'whole_trim',moves}]}});
   }
   return route.fulfill({json:{ok:true}});
 });
 const mixDialog=page.getByRole('dialog',{name:'Whole mix',exact:true});
 const mixButton=name=>mixDialog.getByRole('button',{name,exact:true});
 const debugMix=async()=>console.log('Mix dialog',await mixDialog.allTextContents(),errors,await page.locator('.editor-agent-line.assistant').last().innerText());
 await page.locator('.studio-agent-panel textarea').fill('Analyze my whole mix');
 await page.locator('.studio-agent-panel button[type=submit]').click();
 await mixButton('Play and measure').click({timeout:5000});
 const openGroup=page.getByRole('button',{name:'Compare whole mix',exact:true});
 try{await openGroup.click({timeout:12000});}catch(error){await debugMix();throw error;}
 assert.ok(Number.isFinite(aPass.lufs)&&Number.isFinite(aPass.peak)&&Object.keys(aPass.levels).length>=2,JSON.stringify(aPass));
 assert.deepEqual(Object.keys(aPass).sort(),['from','levels','lufs','peak','rightPct','seconds']);
 await mixButton('Play B').click();
 await page.waitForFunction(()=>window.STONEFELLOW_STUDIO_RUNTIME_V87.isPlaying(),null,{timeout:5000});
 await mixButton('Cancel').click();
 await mixDialog.waitFor({state:'hidden',timeout:6000});
 assert.deepEqual(await trims(),beforeGroup);
 await openGroup.click();
 await mixButton('Play B').click();
 try{await page.waitForFunction(()=>document.querySelector('.vp3-stem-analysis[open] [role=status]')?.textContent.includes('Choose the version'),null,{timeout:12000});}catch(error){await debugMix();throw error;}
 assert.deepEqual(await trims(),beforeGroup);
 await mixButton('Apply B').click();
 try{await page.waitForFunction(id=>window.STONEFELLOW_STUDIO_RUNTIME_V87.getStem(id).trimDb===-2,moves[0].id,{timeout:6000});}catch(error){await debugMix();throw error;}
 assert.ok(bPass&&bPass.from===aPass.from&&Number.isFinite(bPass.peak));
 for(const move of moves)assert.ok(Math.abs(bPass.levels[move.id]-aPass.levels[move.id]+2)<.5,JSON.stringify([aPass,bPass]));
 const applied=await trims();assert.equal(applied.filter(t=>t===-2).length,3);
 await page.waitForFunction(()=>window.VP3_ORB_ADAPTER.state().state==='idle');
 await page.evaluate(()=>window.VP3AgentOrb.close());
 await page.keyboard.press('Control+z');
 assert.deepEqual(await trims(),beforeGroup);
 await page.unroute('**/studio-test.php');
 // Let the real graph audition two variants. Have the fixture pick the
 // earlier one so a last-pass-wins regression cannot silently pass.
 await page.evaluate(()=>window.STONEFELLOW_STUDIO_RUNTIME_V87.seekTo(0));
 const refineMoves=[{...moves[0],after:-1.5}];
 let measuredRun,refinePreview,chosenPass;
 await page.route('**/studio-test.php',route=>{
   const body=route.request().postDataJSON();
   if(body.action==='refine_step'){
     const {original,trials}=body.refinement;
     if(trials.length<2){
       const changes=trials.length?[{...refineMoves[0],after:-2.5}]:refineMoves;
       return route.fulfill({json:{ok:true,step:{best:trials.length,next:{token:'t'+trials.length,moves:changes}}}});
     }
     const passes=trials.map((t,i)=>({...t.reading,pass:i+1,error:i+.1}));
     refinePreview={kind:'whole',a:original,b:trials[0].reading,moves:refineMoves,labels:['Reduce backing'],
       refinement:{goal:'vocal',title:'Vocal focus',pass:1,token:trials[0].token,passes}};
     return route.fulfill({json:{ok:true,step:{next:null,preview:refinePreview}}});
   }
   if(body.action==='send'&&body.refinement){
     measuredRun=body.refinement;
     return route.fulfill({json:{ok:true,history_id:82,commands:[],answer:'Best pass 1.',preview:refinePreview}});
   }
   if(body.preview_id===82){
     chosenPass=body.whole_b;
     return route.fulfill({json:{ok:true,history_id:83,commands:[{type:'whole_trim',moves:refineMoves}]}});
   }
   return route.fulfill({json:{ok:true}});
 });
 await page.locator('.studio-agent-trigger').click();
 const startRefine=async()=>{
   await page.locator('.studio-agent-panel textarea').fill('Refine my mix for vocals');
   await page.locator('.studio-agent-panel button[type=submit]').click();
   assert.equal(await page.getByLabel('Mix goal',{exact:true}).inputValue({timeout:5000}),'vocal');
   await page.getByRole('button',{name:'Start refinement'}).click();
 };
 const refineBox=page.locator('dialog.vp3-refine[open]');
 const refineButton=name=>refineBox.getByRole('button',{name,exact:true});
 await startRefine();
 await page.waitForFunction(()=>window.STONEFELLOW_STUDIO_RUNTIME_V87.isPlaying(),null,{timeout:6000});
 await refineButton('Cancel').click();
 await refineBox.waitFor({state:'hidden',timeout:6000});
 assert.deepEqual(await trims(),beforeGroup);
 assert.equal(measuredRun,undefined);
 await startRefine();
 const reviewBest=page.getByRole('button',{name:'Review best pass',exact:true});
 try{await reviewBest.click({timeout:24000});}catch(error){
   console.log('Refinement',await refineBox.allTextContents(),errors,await page.locator('.editor-agent-line.assistant').last().innerText());throw error;
 }
 assert.deepEqual(await trims(),beforeGroup);
 assert.deepEqual(Object.keys(measuredRun).sort(),['goal','original','target','trials']);
 assert.equal(measuredRun.trials.length,2);
 assert.equal(measuredRun.goal,'vocal');
 for(const [i,t] of measuredRun.trials.entries()){
   assert.deepEqual(Object.keys(t.reading).sort(),['from','levels','lufs','peak','rightPct','seconds']);
   const shift=id=>t.reading.levels[id]-measuredRun.original.levels[id];
   assert.ok(Math.abs(shift(moves[1].id))<.5,'Untouched channel drifted '+JSON.stringify(measuredRun));
   assert.ok(Math.abs(shift(moves[0].id)-shift(moves[1].id)+1.5+i)<.2,JSON.stringify(measuredRun));
 }
 if(process.env.STEM_RECOVERY_SCREENSHOT)await page.screenshot({path:process.env.STEM_RECOVERY_SCREENSHOT.replace('.png','-refinement.png')});
 assert.ok(await refineBox.evaluate(el=>el.scrollWidth<=el.clientWidth+1),'review fits narrow screens');
 await refineButton('Play A').click();await refineButton('Play B').click();await refineButton('Stop').click();
 const [download]=await Promise.all([page.waitForEvent('download',{timeout:5000}),refineButton('Download A/B WAV').click()]);
 const wave=fs.readFileSync(await download.path());
 assert.equal(wave.toString('ascii',0,4),'RIFF');
 assert.equal(wave.readUInt32LE(4),wave.length-8);
 assert.equal(wave.readUInt16LE(22),2);assert.equal(wave.readUInt32LE(24),48000);
 const split=44+(wave.length-44-48000*4)/2;
 assert.ok(wave.subarray(44,split).some(x=>x));
 assert.ok(wave.subarray(split,split+48000*4).every(x=>x===0));
 assert.ok(wave.subarray(split+48000*4).some(x=>x));
 // This is a simulated provider boundary. Exact request bytes must match
 // the preview even when the browser also holds a second mix.
 let listenConsent={enabled:false,version:0};
 const listeningCalls=[],reviews=[];
 await page.route('**/api/stem-listening.php',route=>{
   const req=route.request(),meta=JSON.parse(req.headers()['x-vp3-selection']),body=req.postDataBuffer();
   listeningCalls.push({meta,body});
   const action=meta.action;
   if(action==='prepare')return route.fulfill({json:{ok:true,revision:'test-revision'}});
   if(action==='consent')listenConsent={enabled:meta.enabled,version:listenConsent.version+1};
   if(action==='submit')reviews.unshift({id:701,request_id:meta.request,from_ms:meta.from_ms,frames:(body.length-44)/4,
     variant:meta.variant,created_at:1780000000,sent_at:1780000000,state:'completed',model:'gpt-6.3-astra',
     family:'vocal',concern:'balance',energy:'medium',recipe:'center',assessment:'Check the image near the chorus.',
     plan:{recipe:'center',learned_from:null},input_sha256:'test'});
   if(action==='generate')Object.assign(reviews[0],{asset_id:'a'.repeat(32),applied:'center',feedback:0,made_at:1780000001});
   if(action==='vote')reviews[0].feedback=meta.vote;
   return route.fulfill({json:{ok:true,review:701,consent:listenConsent,reviews}});
 });
 const listening=page.getByRole('dialog',{name:'AI listening',exact:true});
 const listenButton=name=>listening.getByRole('button',{name,exact:true});
 const listenToggle=listening.getByRole('switch',{name:'Allow AI listening'});
 const submissions=()=>listeningCalls.filter(x=>x.meta.action==='submit');
 await refineButton('AI listening').click();
 await listening.getByText('Allow AI listening · Off').waitFor({timeout:6000});
 assert.equal(await listenButton('Send to Astra').isVisible(),false);
 await listenToggle.click();
 await listening.getByLabel('Source',{exact:true}).selectOption('B');
 await listenButton('Prepare passage').click();
 await listenButton('Send to Astra').waitFor({timeout:6000});
 assert.equal(submissions().length,0);
 const previewBytes=await listening.locator('audio').evaluate(async el=>{
   const bytes=await (await fetch(el.src)).arrayBuffer();
   const digest=await crypto.subtle.digest('SHA-256',bytes);
   return {hash:[...new Uint8Array(digest)].map(n=>n.toString(16).padStart(2,'0')).join(''),length:bytes.byteLength};
 });
 assert.equal(previewBytes.length,split,'only one variant and no WAV comparison gap');
 assert.ok(await listening.evaluate(el=>el.scrollWidth<=el.clientWidth+1));
 if(process.env.STEM_RECOVERY_SCREENSHOT)await page.screenshot({path:process.env.STEM_RECOVERY_SCREENSHOT.replace('.png','-listening.png')});
 await listenButton('Send to Astra').click();
 await listenButton('Create reference WAV').waitFor({timeout:6000});
 assert.equal(submissions().length,1);
 const sent=submissions()[0];
 assert.equal(sent.meta.variant,'B');assert.equal(sent.meta.confirmed,true);
 assert.equal(createHash('sha256').update(sent.body).digest('hex'),previewBytes.hash);
 assert.deepEqual(Object.keys(sent.meta).sort(),['action','confirmed','from_ms','request','revision','track','variant','version']);
 await listenButton('Create reference WAV').click();await listenButton('Prefer').click();
 await listening.locator('button[aria-pressed=true]',{hasText:'Prefer'}).waitFor({timeout:5000});
 assert.equal(submissions().length,1);
 await listenButton('Close').click();
 await refineButton('Cancel').click();assert.deepEqual(await trims(),beforeGroup);
 await reviewBest.click();await refineButton('Apply B').click();
 await page.waitForFunction(id=>window.STONEFELLOW_STUDIO_RUNTIME_V87.getStem(id).trimDb===-1.5,moves[0].id,{timeout:6000});
 assert.deepEqual(chosenPass,measuredRun.trials[0].reading);
 await page.waitForFunction(()=>window.VP3_ORB_ADAPTER.state().state==='idle');
 await page.evaluate(()=>window.VP3AgentOrb.close());
 await page.keyboard.press('Control+z');assert.deepEqual(await trims(),beforeGroup);
 await page.unroute('**/studio-test.php');
 await page.evaluate(()=>window.STONEFELLOW_STUDIO_RUNTIME_V87.seekTo(0));
 await page.getByRole('button',{name:'Analyze stems',exact:true}).click();
 await page.getByRole('button',{name:'AI listening',exact:true}).click();
 await listening.getByText('Allow AI listening · On').waitFor({timeout:6000});
 await listening.getByLabel('Length (seconds)').fill('0.65');
 await listenButton('Prepare passage').click();
 try{await listenButton('Send to Astra').waitFor({timeout:9000});}catch(error){console.log('Listening',await listening.innerText(),errors);throw error;}
 await listenToggle.click();
 await listening.getByText('Allow AI listening · Off').waitFor({timeout:6000});
 assert.equal(await listenButton('Send to Astra').isVisible(),false);
 assert.equal(submissions().length,1,'switching off discards the new local capture');
 await listenButton('Close').click();
 console.log('STEM_LISTENING_BROWSER=PASS opt-in, exact single-pass audio, no auto-submit, receipt, private reference, feedback and revocation');
 console.log('STEM_REFINEMENT_BROWSER=PASS actual repeated master passes, cancellation, earlier winner, stereo WAV, explicit Apply and undo');
 console.log('STEM_WHOLE_BROWSER=PASS master PCM, per-stem level changes, cancellation, coordinated Apply and one undo');
 console.log('STEM_ENGINEERING_BROWSER=PASS mobile EQ response and Apply, compressor ratio, stereo pan and cancellation');
 console.log('STEM_PREVIEW_BROWSER=PASS mobile A/B, live gain, adjustment, cancel and reject');
 assert.deepEqual(errors,[],'canonical editor and one Agent UI have no uncaught browser errors');
 await Promise.all([page.waitForNavigation(),page.evaluate(()=>window.dispatchEvent(new PageTransitionEvent('pageshow',{persisted:true})))]);
 await page.waitForFunction(()=>window.StonefellowStemProjectLoaderV232?.isPlaybackReady(),{timeout:15000});
 assert.equal(await page.evaluate(()=>window.STONEFELLOW_STUDIO_RUNTIME_V87.isPlaying()),false,'restoring a disposed history entry reloads audio without starting playback');
 console.log('STEM_RECOVERY_BROWSER_V235=PASS 19 real imported MP3s, 503 recovery, missing/retry gate, shared loading, playback/Stop, desktop/mobile single-Agent UI');
}finally{await browser?.close();f.close();}
