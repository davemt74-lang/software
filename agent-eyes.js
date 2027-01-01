/* Participant recognition stays local; TV Watching separately opts into screen crops. */
(() => {
  'use strict';
  const localModuleRoot=document.currentScript?.src;
  const RUNTIME_VERSION='3.3.6',RUNTIME_URL='https://cdn.jsdelivr.net/npm/@vladmandic/human@3.3.6/dist/human.esm.js';
  const MODEL_BASE='https://cdn.jsdelivr.net/npm/@vladmandic/human@3.3.6/models/';
  const MODEL_ASSETS={participant_models:[['blazeface','blazeface.json'],['facemesh','facemesh.json'],['faceres','faceres.json']],hand_models:[['handtrack','handtrack.json'],['handskeleton','handlandmark-lite.json']]};
  const FACE_CONFIG={backend:'webgl',debug:false,modelBasePath:MODEL_BASE,face:{enabled:true,detector:{enabled:true,modelPath:'blazeface.json',maxDetected:8,minConfidence:.65},mesh:{enabled:true,modelPath:'facemesh.json'},description:{enabled:true,modelPath:'faceres.json'},iris:{enabled:false},emotion:{enabled:false},antispoof:{enabled:false},liveness:{enabled:false}},body:{enabled:false},hand:{enabled:false},object:{enabled:false},gesture:{enabled:false},segmentation:{enabled:false}};
  const HAND_CONFIG={hand:{enabled:true,landmarks:true,maxDetected:2,minConfidence:.65,skipFrames:0,skipTime:0,detector:{modelPath:'handtrack.json'},skeleton:{modelPath:'handlandmark-lite.json'}}};
  const PROFILE_CHECK_MS=2500,PROFILE_MAX_AGE_MS=5000,PROFILE_TIMEOUT_MS=4000;
  const stageLabels={runtime:'Loading camera software…',backend:'Preparing camera processing…',participant_models:'Loading participant recognition models…',camera:'Waiting for camera permission…',video:'Starting camera preview…',inference:'Checking camera processing…',hand_models:'Loading hand controls…',ready:'Camera processing is ready.'};
  function startupError(stage,code,asset=null,status=null){return Object.assign(new Error(code),{eyesStage:stage,eyesCode:code,asset,status});}
  function startupMessage(error){
    if(error.eyesCode==='cancelled')return 'Camera startup stopped.';
    if(error.eyesCode==='camera_denied')return 'Camera permission was denied. Allow camera access in this browser, then retry.';
    if(error.eyesCode==='camera_not_found')return 'No camera was found. Connect a camera, then retry.';
    if(error.eyesCode==='camera_busy')return 'The camera is busy. Close another camera activity, then retry.';
    if(error.eyesCode==='stage_timeout'&&error.eyesStage==='inference')return 'Camera opened, but the first local frame took too long. Retry camera for a fresh processing session.';
    if(error.eyesCode==='stage_timeout')return error.eyesStage==='hand_models'?'Hand controls timed out. Enable Pinch to retry.':'Camera startup timed out. Retry camera when you are ready.';
    if(error.eyesStage==='hand_models')return 'Hand controls could not load. Enable Pinch to retry.';
    if(error.eyesStage==='runtime')return 'Camera software could not load. Check your connection, then retry.';
    if(error.eyesStage==='backend')return 'Camera processing could not initialize. Retry camera.';
    if(error.eyesStage==='participant_models')return 'Some camera models could not load. Check your connection, then retry.';
    return 'Camera processing could not start. Retry camera.';
  }
  async function boot(){
    const adapter=window.VP3_ORB_ADAPTER;if(!adapter||window.VP3AgentEyes||new URLSearchParams(location.search).get('orb_embed')==='1')return;
    const core=window.VP3EyesCore.create(),session=crypto.randomUUID();
    let generation=0,stream=null,engine=null,timer=0,profiles=[],observations=[],currentRows=[],starting=false,enrolling=false,pendingEnrollment=false,pending=[],flushing=false,flushGeneration=0,profileSignature='',introduction=null,savingIntroduction=false,recognitionOffer=null,refreshing=false,stablePhoto=null;const photoRetry=new Map();
    let presenceSequence=0,presenceBinding=null,presenceCaptureBinding=null,pendingCaptureBinding=null,captureId='',presenceObservedAt='',presenceTransition='unknown',presenceTransitionAt='',presenceObjectLabels=[],presenceObjectDetection=false;
    let greetingRevision=0,previousDiagnostics='',motionModelState='unloaded';
    let profileLookup=null,profileCheckedAt=-Infinity,nextProfileCheck=0,profileFailures=0,profilesUnavailable=false,photoEnrollment=null;
    const revokingVisual=new Set();
    let creativePhotos=null,recognitionTest=null,liveView=null,liveFrameAt=0,liveExpiry=0;
    let HumanClass=null,runtimeAttempts=0,sessionWork=null,engineNeedsReset=false,backendReady=false,faceReady=false,pendingCamera=null,freshModels=false;
    let startup={version:'eyes-startup-v1',state:'idle',stage:'off',attempt:0,failure:null,last_failure:null,recovery_result:'not_attempted'},startupScope=null;
    const arrivedTracks=new Set(),savedVisits=new Map();
    const panel=document.createElement('section');panel.className='vp3-eyes-panel';panel.hidden=true;panel.setAttribute('aria-label','Agent Eyes');
    const sections=[
      {id:'participants',label:'Participants',content:`
        <p data-eyes-status role="status">Camera is off.</p>
        <div class="vp3-eyes-actions"><button type="button" data-eyes-selfie>Selfie mirror</button><button type="button" data-eyes-start>Start camera</button><button type="button" data-eyes-stop disabled>Stop camera</button></div>
        <button type="button" data-eyes-global-stop hidden>Stop all cameras</button>
        <p>Selfie mirror uses video only. Start camera enables participant detection and recognition for approved profiles.</p>
        <div class="vp3-eyes-camera" hidden><video muted playsinline></video><div class="vp3-eyes-boxes"></div></div>
        <p data-eyes-people role="status" hidden>No participants in view.</p>
        <p data-eyes-recognition-status role="status" hidden></p>
        <div data-eyes-live-participants></div><button type="button" data-eyes-shoot hidden>Open photoshoot</button>
        <label>Participant<select data-eyes-profile aria-label="Existing participant"></select></label>
        <div class="vp3-eyes-actions"><button type="button" data-eyes-test aria-expanded="false" aria-controls="vp3-eyes-test-result">Test recognition</button></div>
        <section class="vp3-eyes-group vp3-eyes-test" id="vp3-eyes-test-result" data-eyes-test-result aria-label="Recognition test" hidden>
          <p data-eyes-test-profile></p>
          <p data-eyes-test-face role="status"></p>
          <p data-eyes-test-voice role="status"></p>
          <div class="vp3-eyes-actions"><button type="button" data-eyes-test-mic hidden>Test voice</button><button type="button" data-eyes-improve-face hidden>Improve face recognition</button><button type="button" data-eyes-improve-voice hidden>Improve voice recognition</button><button type="button" data-eyes-test-close>Close test</button></div>
          <div data-eyes-improvement hidden></div>
        </section>
        <section class="vp3-eyes-group" data-eyes-photos aria-labelledby="vp3-eyes-photos-heading">
          <h3 id="vp3-eyes-photos-heading">Participant photos</h3>
          <label>New participant name<input type="text" data-eyes-name maxlength="120"></label>
          <label><input type="checkbox" data-eyes-consent> This participant agrees to save local visual samples for recognition.</label>
          <div class="vp3-eyes-actions"><button type="button" data-eyes-enroll>Take and save three photos</button><button type="button" data-eyes-forget>Forget local samples</button><button type="button" data-eyes-revoke hidden>Turn off visual recognition</button></div>
          <label><input type="checkbox" data-eyes-photo-refresh checked> Refresh saved photos weekly while this participant is clearly recognized</label>
        </section>
        <section class="vp3-eyes-group" data-eyes-creative>
          <button type="button" data-creative-open hidden aria-expanded="false" aria-controls="vp3-creative-photo">Creative images</button>
          <div id="vp3-creative-photo" data-creative-content hidden>
            <h3 data-creative-name>Creative images</h3>
            <img data-creative-preview hidden width="64" height="64" alt="Portrait selected for creative use">
            <p data-creative-destination></p>
            <p>With Initiative enabled for this Chat, VP3 can send this portrait to its image provider and share up to one creative image per day across your participants. VP3 can use a theme from Top of Mind, specialists or this Chat. Image generation uses your account’s image allowance.</p>
            <label>Image style<select data-creative-style><option value="surprise">Surprise me</option><option value="funny">Funny</option><option value="serious">Serious</option><option value="relevant">Relevant to current activity</option></select></label>
            <label><input type="checkbox" data-creative-agree> This participant agrees to use the pictured portrait for private AI images.</label>
            <div class="vp3-eyes-actions"><button type="button" data-creative-save disabled>Allow creative images</button><button type="button" data-creative-revoke hidden>Turn off creative images</button></div>
            <p data-creative-status role="status"></p>
          </div>
        </section>
        <div data-eyes-voice></div>
        <div data-eyes-participant-details></div>
        <details class="vp3-eyes-group" data-eyes-camera-settings>
          <summary>Camera settings and recent activity</summary>
          <label><input type="checkbox" data-eyes-pause-hidden checked> Pause camera when this page is hidden</label>
          <label><input type="checkbox" data-eyes-greetings checked> Greet arrivals automatically</label>
          <ol data-eyes-history aria-label="Recent Agent Eyes activity"></ol>
        </details>
      `},
      {id:'screen-sharing',label:'Screen sharing',content:'<p class="vp3-eyes-tab-fallback">Screen sharing controls are unavailable on this page.</p>'},
      {id:'pinch-navigation',label:'Pinch navigation',content:'<p class="vp3-eyes-tab-fallback">Pinch navigation controls are unavailable on this page.</p>'},
      {id:'reserved',label:'Reserved',content:'<p>Reserved for future Agent Eyes controls.</p>'}
    ];
    panel.innerHTML=`<div class="vp3-eyes-chrome">
      <header><strong>Agent Eyes</strong><button type="button" data-eyes-close aria-label="Close Agent Eyes">×</button></header>
      <div class="vp3-eyes-tabs" role="tablist" aria-label="Agent Eyes sections">
        ${sections.map(({id,label},index)=>`<button type="button" role="tab" id="vp3-eyes-tab-${id}" data-eyes-tab="${id}"
          aria-controls="vp3-eyes-pane-${id}" aria-selected="${index===0}" tabindex="${index===0?0:-1}">${label}</button>`).join('')}
      </div></div>
      ${sections.map(({id,content},index)=>`<div class="vp3-eyes-content vp3-eyes-tab-pane" role="tabpanel" id="vp3-eyes-pane-${id}"
        data-eyes-pane="${id}" aria-labelledby="vp3-eyes-tab-${id}" tabindex="0"${index===0?'':' hidden'}>${content}</div>`).join('')}`;
    document.body.append(panel);
    const q=s=>panel.querySelector(s),camera=q('.vp3-eyes-camera'),video=camera.querySelector('video'),status=q('[data-eyes-status]'),peopleStatus=q('[data-eyes-people]');
    const tabs=[...panel.querySelectorAll('[data-eyes-tab]')];
    const panes=new Map([...panel.querySelectorAll('[data-eyes-pane]')].map(pane=>[pane.dataset.eyesPane,pane]));
    let activeTab='participants',opener=null;
    function tabShown(){
      if(activeTab==='participants')void loadProfiles().then(savedPortraits).catch(()=>{});
      window.dispatchEvent(new CustomEvent('vp3:eyes-tab-shown',{detail:{id:activeTab}}));
    }
    function selectTab(tab,focus=false){
      const id=tab.dataset.eyesTab,changed=id!==activeTab;
      const focused=document.activeElement;
      const moveFocus=changed&&(panes.get(activeTab).contains(focused)||tabs.includes(focused));
      activeTab=id;
      for(const button of tabs){
        const selected=button===tab;
        button.setAttribute('aria-selected',String(selected));button.tabIndex=selected?0:-1;
        panes.get(button.dataset.eyesTab).hidden=!selected;
      }
      if(changed){panel.scrollTop=0;if(id!=='participants'){closeRecognitionTest();creativePhotos?.close();}}
      if(focus||moveFocus)tab.focus({preventScroll:true});
      if(changed&&!panel.hidden)tabShown();
    }
    function open(id='participants',focus=false){
      const tab=tabs.find(button=>button.dataset.eyesTab===id);if(!tab)return;
      const wasHidden=panel.hidden,sameTab=id===activeTab;
      if(wasHidden){opener=document.activeElement;panel.hidden=false;panel.scrollTop=0;}
      selectTab(tab,focus);
      if(wasHidden&&sameTab)tabShown();
    }
    function close(){
      const returnFocus=panel.contains(document.activeElement);
      panel.hidden=true;closeRecognitionTest();creativePhotos?.close();
      if(returnFocus&&opener?.isConnected)opener.focus({preventScroll:true});
      opener=null;
    }
    for(const [index,tab] of tabs.entries()){
      tab.addEventListener('click',()=>selectTab(tab));
      tab.addEventListener('keydown',event=>{
        const next={ArrowLeft:(index+tabs.length-1)%tabs.length,ArrowRight:(index+1)%tabs.length,Home:0,End:tabs.length-1}[event.key];
        if(!Number.isInteger(next))return;
        event.preventDefault();selectTab(tabs[next],true);
      });
    }
    const startupStatus=document.createElement('p');startupStatus.dataset.eyesStartupStatus='';startupStatus.setAttribute('role','status');startupStatus.hidden=true;status.after(startupStatus);
    const startupProgress=document.createElement('progress');
    const cameraSteps=['runtime','backend','participant_models','camera','video','inference','ready'];
    startupProgress.dataset.eyesProgress='';
    startupProgress.setAttribute('aria-label','Camera startup');
    startupProgress.max=cameraSteps.length;
    startupProgress.hidden=true;
    startupStatus.after(startupProgress);
    let cameraStartedAt=null;
    function startupChanged(){
      // Count actual stages. Cached models can skip work. Pinch hand loading
      // happens after camera startup and must not reset its progress or time.
      if(cameraStartedAt!==null&&startup.state!=='loading'){
        startup.elapsed_ms=Math.round(performance.now()-cameraStartedAt);
        cameraStartedAt=null;
      }
      const step=cameraSteps.indexOf(startup.stage)+1;
      startupProgress.hidden=!step||!['loading','ready'].includes(startup.state);
      startupProgress.value=step;
      startupProgress.setAttribute('aria-valuetext',stageLabels[startup.stage]||'Camera off');
      startupStatus.hidden=startup.state==='idle';
      startupStatus.textContent=startup.state==='failed'?startupMessage({eyesStage:startup.failure?.stage,eyesCode:startup.failure?.code}):startup.state==='cancelled'?'Camera startup stopped.':stageLabels[startup.stage]||'';
      q('[data-eyes-start]').textContent=startup.state==='failed'&&!stream?'Retry camera':'Start camera';publishDiagnostics();
    }
    function activeWork(work){
      return work&&work===sessionWork&&work.token===generation&&!work.controller.signal.aborted
        &&(!document.hidden||(!pauseHidden.checked&&!!stream))
        &&(adapter.isMainChat?.()!==true||!work.identity||sameIdentity(work.identity,chatIdentity()))
        &&(!work.conversation||readyConversation()===work.conversation);
    }
    function checkWork(work,signal){if(!activeWork(work)||signal?.aborted)throw startupError('off','cancelled');}
    function markFailure(work,error){
      if(!activeWork(work)||error.eyesCode==='cancelled')return;
      const failure={stage:error.eyesStage||'inference',code:error.eyesCode||'inference_failed',asset:error.asset||null,status:error.status||null,at:new Date().toISOString()};
      startup={...startup,state:'failed',stage:failure.stage,failure,last_failure:{...failure},recovery_result:startup.recovery_result==='retrying'?'failed':'not_attempted'};
      startupChanged();
    }
    async function bounded(work,stage,operation,timeout=30000,visible=true){
      checkWork(work);if(visible){startup={...startup,state:'loading',stage,failure:null};startupChanged();}
      const timed=!work.cameraStarted&&work.timings&&cameraSteps.includes(stage),begin=performance.now();
      const controller=new AbortController();let timer,abort;
      const cancelled=new Promise((_,reject)=>{abort=()=>{controller.abort();reject(startupError(stage,'cancelled'));};work.controller.signal.addEventListener('abort',abort,{once:true});});
      const expired=new Promise((_,reject)=>{timer=setTimeout(()=>{controller.abort();reject(startupError(stage,'stage_timeout'));},timeout);});
      try{const result=await Promise.race([Promise.resolve().then(()=>operation(controller.signal)),cancelled,expired]);checkWork(work,controller.signal);return result;}
      catch(error){const safe=error?.eyesCode?error:startupError(stage,stage==='runtime'?'runtime_unavailable':stage==='backend'?'backend_unavailable':stage==='camera'?(error?.name==='NotAllowedError'?'camera_denied':error?.name==='NotFoundError'?'camera_not_found':error?.name==='NotReadableError'?'camera_busy':'camera_unavailable'):stage==='video'?'camera_unavailable':stage==='inference'?'inference_failed':'model_unavailable',stage==='runtime'?'human.esm.js':null);if(stage==='inference'&&safe.eyesCode!=='cancelled')engineNeedsReset=true;markFailure(work,safe);throw safe;}
      finally{
        clearTimeout(timer);work.controller.signal.removeEventListener('abort',abort);
        if(timed)work.timings[stage]=Math.max(0,Math.round(performance.now()-begin));
      }
    }
    function queued(work,signal,operation){const next=detection.catch(()=>{}).then(()=>{checkWork(work,signal);return operation();});detection=next;return next;}
    function resetOwnedModels(){
      for(const model of new Set(Object.values(engine?.models?.models||{})))try{model?.dispose?.();}catch(_){}
      engine?.reset?.();engine?.models?.reset?.();engine=null;freshModels=true;backendReady=false;faceReady=false;motionPrepared=false;motionModelState='unloaded';engineNeedsReset=false;clearPresence();
    }
    async function modelFetch(work,signal,stage,operation){
      const previous=window.fetch,base=new URL(MODEL_BASE);let active=true,fault=null;
      function wrapped(input,init){
        let url;try{url=new URL(typeof input==='string'||input instanceof URL?String(input):input.url,location.href);}catch{}
        if(!active||!url||url.origin!==base.origin||!url.pathname.startsWith(base.pathname))return previous.apply(this,arguments);
        const joined=new AbortController(),existing=init?.signal||input?.signal,abort=()=>joined.abort();
        for(const s of [signal,existing]){if(s?.aborted)abort();else s?.addEventListener('abort',abort,{once:true});}
        const asset=url.pathname.split('/').at(-1),safeAsset=/^[a-zA-Z0-9][a-zA-Z0-9._-]{0,79}\.(json|bin)$/.test(asset)?asset:null;
        return Promise.resolve().then(()=>previous.call(this,input,{...init,signal:joined.signal})).then(response=>{if(!response.ok&&!fault)fault={asset:safeAsset,status:response.status};return response;},error=>{if(!fault)fault={asset:safeAsset,status:null};throw error;}).finally(()=>{for(const s of [signal,existing])s?.removeEventListener('abort',abort);});
      }
      window.fetch=wrapped;
      try{await operation();checkWork(work,signal);return fault;}
      catch(error){if(fault&&!signal.aborted&&!error?.eyesCode)throw startupError(stage,'model_unavailable',fault.asset,fault.status);throw error;}
      finally{active=false;if(window.fetch===wrapped)window.fetch=previous;}
    }
    function validateModels(stage,fault){
      // Human 3.3.6 can resolve load() with a non-working GraphModel prototype.
      // Its download stats must also say loaded, not just models.loaded().
      if(typeof engine.models?.stats!=='function'||typeof engine.models?.loaded!=='function')throw startupError(stage,'model_unavailable');
      const stats=engine.models.stats().modelStats,loaded=engine.models.loaded();
      if(!Array.isArray(stats)||!Array.isArray(loaded))throw startupError(stage,'model_unavailable');
      for(const [name,asset] of MODEL_ASSETS[stage]){
        if(!loaded.includes(name)||!stats.some(row=>row.name===asset.replace(/\.json$/,'')&&row.loaded===true))throw startupError(stage,'model_unavailable',fault?.asset||asset,fault?.status||null);
      }
    }
    // Only after an explicit start and the privacy check. The browser can
    // fetch the three pinned manifests while the runtime compiles. It owns
    // request reuse. Model validation and camera permission remain sequential.
    function primeFaces(work){
      if(faceReady||freshModels||engineNeedsReset||!document.head)return;
      const links=[];
      for(const [,asset] of MODEL_ASSETS.participant_models){
        const link=document.createElement('link');
        link.rel='preload';link.as='fetch';link.crossOrigin='anonymous';link.href=MODEL_BASE+asset;
        document.head.append(link);links.push(link);
      }
      const clear=()=>links.forEach(link=>link.remove());
      work.controller.signal.addEventListener('abort',clear,{once:true});
      return ()=>{clear();work.controller.signal.removeEventListener('abort',clear)};
    }
    async function prepareModels(work,hands=false){
      if(work.cameraStarted&&engine&&!engineNeedsReset&&backendReady&&faceReady&&(!hands||motionPrepared))return;
      if(engineNeedsReset&&startup.last_failure){startup={...startup,recovery_result:'retrying'};startupChanged();}
      if(!HumanClass)await bounded(work,'runtime',async()=>{
        const attempt=runtimeAttempts++,url=RUNTIME_URL+(attempt?'?vp3_retry='+attempt:'');
        const module=await import(url);checkWork(work);HumanClass=module.Human||module.default;
        if(typeof HumanClass!=='function')throw startupError('runtime','runtime_unavailable','human.esm.js');
      },15000);
      await bounded(work,'backend',signal=>queued(work,signal,async()=>{
        try{
          if(engineNeedsReset)resetOwnedModels();if(!engine)engine=new HumanClass({...FACE_CONFIG,...(freshModels?{cacheModels:false}:{})});
          if(engine.version&&engine.version!==RUNTIME_VERSION){HumanClass=null;throw startupError('runtime','runtime_version_mismatch','human.esm.js');}
          if(!backendReady&&engine.init)await engine.init();checkWork(work,signal);
          if(engine.tf?.getBackend&&engine.tf.getBackend()!=='webgl')throw startupError('backend','backend_unavailable');
          backendReady=true;
        }catch(error){engineNeedsReset=true;throw error;}
      }),15000,!backendReady||engineNeedsReset||!faceReady);
      if(!faceReady)await bounded(work,'participant_models',signal=>queued(work,signal,async()=>{
        try{const fault=await modelFetch(work,signal,'participant_models',()=>engine.load(FACE_CONFIG));validateModels('participant_models',fault);checkWork(work,signal);faceReady=true;}
        catch(error){engineNeedsReset=true;throw error;}
      }));
      if(hands&&!motionPrepared)await bounded(work,'hand_models',signal=>queued(work,signal,async()=>{
        motionModelState='loading';publishDiagnostics();
        try{const fault=await modelFetch(work,signal,'hand_models',()=>engine.load(HAND_CONFIG));validateModels('hand_models',fault);checkWork(work,signal);motionPrepared=true;motionModelState='ready';}
        catch(error){motionModelState='failed';engineNeedsReset=true;throw error;}
        finally{publishDiagnostics();}
      }));
      if(hands&&activeWork(work)&&work.cameraStarted){startup={...startup,state:'ready',stage:'ready',failure:null,recovery_result:startup.last_failure?'recovered':'not_attempted'};startupChanged();}
    }
    function startupSnapshot(){
      if(adapter.isMainChat?.()===true&&startupScope&&(!sameIdentity(startupScope,chatIdentity())||(startupScope.conversation_id&&readyConversation()!==startupScope.conversation_id)))return null;
      return {...startup,timings:{...startup.timings},failure:startup.failure?{...startup.failure}:null,last_failure:startup.last_failure?{...startup.last_failure}:null,runtime_version:RUNTIME_VERSION,participant_models:faceReady?'ready':'unavailable',hand_models:motionModelState,cache_mode:freshModels?'fresh_network':'browser_cache'};
    }
    const speakerStatus=document.createElement('p');speakerStatus.dataset.eyesSpeaker='';speakerStatus.setAttribute('role','status');speakerStatus.hidden=true;camera.after(speakerStatus);
    const legend=document.createElement('p');legend.textContent='Blue: tracked participant. Green: recent voice match (up to 3 seconds).';legend.hidden=true;speakerStatus.after(legend);
    let speakerTimer=0;const boxNodes=new Map();
    function paintSpeaker(){
      clearTimeout(speakerTimer);const speaker=window.VP3ParticipantContinuity?.activeSpeaker?.(),track=window.VP3EyesCore.speakerTrack(currentRows,speaker);
      for(const row of currentRows){const node=boxNodes.get(row.track_id);if(!node)continue;const active=row.track_id===track;node.classList.toggle('vp3-eyes-speaker',active);node.dataset.speaker=String(active);node.querySelector('span').textContent=(row.display_name?`${row.display_name} · provisional`:`Participant ${row.number}`)+(active?' · voice match':'');}
      const row=currentRows.find(r=>r.track_id===track);speakerStatus.textContent=row?`Recent speaker: ${row.display_name} · provisional.`:'No current speaker match.';
      renderLiveParticipants();
      if(track)speakerTimer=setTimeout(paintSpeaker,Math.max(1,speaker.expires_at-Date.now()));
    }
    window.addEventListener('vp3:active-speaker',paintSpeaker);
    const movement=document.createElement('div');movement.innerHTML='<label><input type="checkbox" data-eyes-follow checked> Follow participant movement</label><label><input type="checkbox" data-eyes-mirror checked> Mirror camera movement</label>';q('[data-eyes-greetings]').closest('label').after(movement);
    for(const key of ['follow','mirror']){const input=q(`[data-eyes-${key}]`),pref=`vp3:eyes:${key}:${adapter.ownerKey}`;try{input.checked=localStorage.getItem(pref)!=='off';}catch(_){}input.addEventListener('change',()=>{try{localStorage.setItem(pref,input.checked?'on':'off');}catch(_){}draw(currentRows);});}
    const pauseHidden=q('[data-eyes-pause-hidden]'),pauseKey=`vp3:eyes:pause-hidden:${adapter.ownerKey}`;
    try{pauseHidden.checked=localStorage.getItem(pauseKey)!=='off';}catch(_){}
    const cameraAllowed=()=>adapter.cameraAllowed({allowHidden:!pauseHidden.checked,source:stream});
    pauseHidden.addEventListener('change',()=>{try{localStorage.setItem(pauseKey,pauseHidden.checked?'on':'off');}catch(_){}if(pauseHidden.checked&&document.hidden)void stop('Camera stopped while this page is hidden.');});
    function setText(node,text){if(node.textContent!==text)node.textContent=text;}
    const say=text=>setText(status,String(text));
    const history=q('[data-eyes-history]');
    const portraits=document.createElement('div');portraits.className='vp3-eyes-portraits';portraits.setAttribute('aria-label','Participant photo gallery');q('[data-eyes-enroll]').closest('.vp3-eyes-actions').after(portraits);
    function openGallery(){
      open('participants');
      portraits.scrollIntoView({block:'center'});
    }
    const enrollmentStatus=document.createElement('p');enrollmentStatus.dataset.eyesEnrollmentStatus='';enrollmentStatus.setAttribute('role','status');portraits.after(enrollmentStatus);const photoStatus=document.createElement('p');photoStatus.dataset.eyesPhotoStatus='';photoStatus.setAttribute('role','status');portraits.before(photoStatus);const enrollmentSay=text=>{enrollmentStatus.textContent=String(text);say(text);};
    const sampleStatus=document.createElement('p');sampleStatus.dataset.eyesSampleStatus='';q('#vp3-eyes-photos-heading').after(sampleStatus);
    const localSamples=window.VP3EyesCore.hasVisualSamples;
    const photoEvent=(state,message)=>window.dispatchEvent(new CustomEvent('vp3:participant-photo-state',{detail:{state,message}}));
    function showPortraits(rows=[],preview=false){portraits.replaceChildren();const saved=window.VP3EyesCore.cleanPortraits(rows);for(const [i,row] of saved.entries()){const figure=document.createElement('figure'),img=document.createElement('img'),caption=document.createElement('figcaption');img.src=row.image;img.alt=`${preview?'Captured':'Saved'} participant photo ${i+1}`;img.width=80;img.height=80;caption.textContent=new Date(row.captured_at).toLocaleString();figure.append(img,caption);portraits.append(figure);}photoStatus.textContent=preview?`${saved.length} of 3 photos captured · Not saved yet` :saved.length?`${saved.length} saved photo${saved.length===1?'':'s'} · Last updated ${new Date(saved.at(-1).captured_at).toLocaleString()}`:'No saved photos on this device.';}
    function savedPortraits(){
      creativePhotos?.refresh();
      const p=profiles.find(p=>String(p.id)===q('[data-eyes-profile]').value);
      showPortraits(p?.portraits||[]);
      if(p?.inactivePortraitCount)setText(photoStatus,p.inactivePortraitCount+' stored photo'+(p.inactivePortraitCount===1?'':'s')+' · New visual enrollment required.');
      q('[data-eyes-photo-refresh]').checked=p?p.portraitRefreshEnabled===true:true;
      showSampleStatus();
    }
    function showSampleStatus(){
      const profile=profiles.find(p=>String(p.id)===q('[data-eyes-profile]').value);
      let message='No visual recognition samples available in this browser.';
      const revoke=q('[data-eyes-revoke]');
      revoke.hidden=!adapter.revokeLocalRecognition||profile?.recognitionEnabled!==true;
      revoke.disabled=revokingVisual.has(profile?.id);
      if(profilesUnavailable)message='Participant profiles are temporarily unavailable.';
      else if(profile?.recognitionEnabled===false)message='Visual recognition consent is off.';
      else if(localSamples(profile))message='This browser has visual recognition samples for this profile.';
      else if(profile)message='This saved profile has no usable visual recognition samples in this browser.';
      else if(profiles.some(localSamples))message='Choose a participant to check their local recognition samples.';
      if(sampleStatus.textContent!==message)sampleStatus.textContent=message;
    }
    function portrait(face,source=video,{checkLighting=false}={}){
      const widthPx=source.videoWidth||source.width,heightPx=source.videoHeight||source.height;
      const [x,y,w,h]=face.box||[];
      if(!widthPx||!heightPx||![x,y,w,h].every(Number.isFinite)||w<64||h<64||x<0||y<0||x+w>widthPx||y+h>heightPx)
        throw Error(checkLighting?'Move closer and keep your whole face inside the camera view.':'Wait for a clear camera frame before saving samples.');
      const left=Math.max(0,x-w*.2),top=Math.max(0,y-h*.2);
      const width=Math.min(widthPx-left,w*1.4),height=Math.min(heightPx-top,h*1.4);
      const canvas=document.createElement('canvas');canvas.width=canvas.height=160;
      const ctx=canvas.getContext('2d');
      ctx.drawImage(source,left,top,width,height,0,0,160,160);
      if(checkLighting){
        const lighting=window.VP3EyesProfileGuide.assessLighting(ctx.getImageData(36,36,88,88).data);
        if(!lighting.ok)throw Error(lighting.message);
      }
      const image=canvas.toDataURL('image/jpeg',.72);
      if(image.length>65536)throw Error('Visual portrait exceeded its local size limit.');
      return {image,captured_at:new Date().toISOString()};
    }


    const greetingKey=`vp3:eyes:greetings:${adapter.ownerKey}`;
    try{q('[data-eyes-greetings]').checked=localStorage.getItem(greetingKey)!=='off';}catch(_){}
    if(adapter.isMainChat?.())q('[data-eyes-greetings]').closest('label').lastChild.textContent=' Let the Agent consider greeting arrivals';
    const contextUse=document.createElement('p');contextUse.textContent='While the camera is on in the active Chat, the Agent may use provisional arrivals, participant counts and already available local object labels as temporary context. Camera frames and recognition samples stay in this browser.';q('[data-eyes-greetings]').closest('label').after(contextUse);
    const greetingAllowed=()=>q('[data-eyes-greetings]').checked;
    q('[data-eyes-greetings]').addEventListener('change',()=>{greetingRevision++;try{localStorage.setItem(greetingKey,greetingAllowed()?'on':'off');}catch(_){}draw(currentRows);});
    for(const selector of ['[data-eyes-profile]','[data-eyes-name]'])q(selector).addEventListener('input',()=>{q('[data-eyes-consent]').checked=false;pendingEnrollment=false;photoEnrollment?.abort();recognitionOffer=null;window.VP3AgentOrb?.setIntroductionMode?.('');savedPortraits();});
    q('[data-eyes-photo-refresh]').addEventListener('change',async()=>{const id=q('[data-eyes-profile]').value,p=profiles.find(p=>String(p.id)===id),enabled=q('[data-eyes-photo-refresh]').checked;if(!p?.embeddings?.length)return;try{await adapter.setEyesPhotoRefresh({id,enabled,isCurrent:()=>q('[data-eyes-profile]').value===id});await loadProfiles();enrollmentSay(enabled?'Weekly photo refresh enabled for this participant.':'Automatic photo refresh disabled.');}catch(error){savedPortraits();enrollmentSay(String(error.message||'Photo preference could not be saved.'));}});
    function cameraIndicator(active){
      for(const node of [camera,peopleStatus,speakerStatus,legend])node.hidden=!active;
      q('[data-eyes-selfie]').disabled=active;
      q('[data-eyes-global-stop]').hidden=!active;
      if(!active)q('[data-eyes-recognition-status]').hidden=true;
      const root=document.querySelector('.vp3-orb-root');if(root)root.dataset.eyesActive=String(active);
      if(active)renderLiveParticipants();
      const button=document.querySelector('[data-orb-eyes]');if(button){button.textContent=active?'Eyes on':'Eyes';button.setAttribute('aria-pressed',String(active));}
    }

    const chatRuntime=()=>window.STONEFELLOW_CHAT_CONTINUITY_V87||window.STONEFELLOW_CHAT_CONTINUITY;
    function chatIdentity(){
      const live=window.STONEFELLOW_CHAT,owner=Number(live?.userId),agent=Number(live?.agentId||0);
      return Number.isSafeInteger(owner)&&owner>0&&owner===Number(adapter.ownerKey)&&Number.isSafeInteger(agent)&&agent>=0&&Number(chatRuntime()?.agentId?.())===agent
        ?{owner_user_id:owner,agent_id:agent}:null;
    }
    const sameIdentity=(a,b)=>!!a&&!!b&&a.owner_user_id===b.owner_user_id&&a.agent_id===b.agent_id;
    const sameChat=(a,b)=>sameIdentity(a,b)&&a.conversation_id===b.conversation_id;
    function readyConversation(){
      const chat=chatRuntime(),id=Number(chat?.conversationId?.());
      return chat?.isReady?.()===true&&chat?.isRestoring?.()===false&&Number.isSafeInteger(id)&&id>0?id:0;
    }
    function settleInitialCapture(){
      if(!pendingCaptureBinding||pendingCaptureBinding.conversation_id||chatRuntime()?.isInitialRestorePending?.()===true)return;
      const conversationId=readyConversation();
      if(!sameIdentity(chatIdentity(),pendingCaptureBinding))return void stop('Camera stopped because the Chat context changed.');
      pendingCaptureBinding=conversationId?{...pendingCaptureBinding,conversation_id:conversationId}:null;
      publishDiagnostics();
    }
    function bindRestoredChat(context){
      if(!sameChat(pendingCaptureBinding,context))return;
      presenceCaptureBinding=context;pendingCaptureBinding=null;
      // A restored Chat consumes fresh detections. Local-only tracks and events
      // are never replayed into the restored conversation.
      core.clear();arrivedTracks.clear();savedVisits.clear();
      observations=[];currentRows=[];stablePhoto=null;
      introduction=null;recognitionOffer=null;window.VP3AgentOrb?.setIntroductionMode?.('');
      presenceObservedAt='';presenceTransition='unknown';presenceTransitionAt='';presenceObjectLabels=[];presenceObjectDetection=false;
    }
    function matchedTrack(track){return currentRows.find(row=>row.track_id===track&&row.identity_source==='local_visual_similarity'&&row.participant_id);}
    function diagnostics(){
      let state=stream?'uncertain':'off';
      if(starting)state='starting';
      else if(cameraSourceActive()){
        const known=currentRows.filter(row=>row.identity_source==='local_visual_similarity'&&row.participant_id);
        if(known.some(row=>savedVisits.has(row.track_id)))state='history_saved';
        else if(known.some(row=>arrivedTracks.has(row.track_id)))state='arrival_detected';
        else if(known.length)state='local_match';
        else if(!profiles.some(localSamples))state='no_samples';
      }
      const binding=presenceBinding||presenceCaptureBinding||pendingCaptureBinding||chatIdentity();
      return {state,chat_linked:!!presenceBinding,waiting_for_chat:!!pendingCaptureBinding,owner_user_id:binding?.owner_user_id||0,agent_id:binding?.agent_id??0,conversation_id:binding?.conversation_id||0,capture_generation:generation,motion_model:motionModelState,history:{...historyStats,waiting:pending.length},startup:startupSnapshot()};
    }
    function publishDiagnostics(){
      const next=JSON.stringify(diagnostics());if(next===previousDiagnostics)return;previousDiagnostics=next;
      window.dispatchEvent(new Event('vp3:eyes-diagnostics-changed'));
    }
    function acceptVisit(body,visit,revision){
      if(!visit||visit.status!=='active'||!stream||!cameraSourceActive()||body.capture_id!==captureId||visit.capture_id!==captureId
        ||!sameChat(presenceCaptureBinding,adapter.liveSensoryContext?.())||visit.conversation_id!==presenceCaptureBinding.conversation_id
        ||visit.agent_namespace!==(presenceCaptureBinding.agent_id?`agent:${presenceCaptureBinding.agent_id}`:'system')||visit.track_id!==body.track_id
        ||!/^eyes-visit:[0-9a-f]{8}(?:-[0-9a-f]{4}){3}-[0-9a-f]{12}$/i.test(visit.ref||''))return;
      const row=matchedTrack(body.track_id);
      if(!row||String(row.participant_id)!==String(body.participant_id)||String(row.participant_id)!==String(visit.participant_id))return;
      savedVisits.set(body.track_id,{ref:visit.ref,participant_id:row.participant_id,greeting_revision:revision,greetings_allowed:visit.greetings_allowed===true});
      draw(currentRows);
    }
    // Keep one FIFO per page. A burst of frames or a second event cannot
    // bypass the current retry delay or create a second copy of an event.
    let retryHistory=0,historyDeadline=0,historyLeaving=false;
    const historyStats={busy:0,delayed:0,recovered:0,discarded:0};
    async function flush(){
      if(flushing||!pending.length||performance.now()<historyDeadline)return;flushing=true;
      const batch=flushGeneration;
      try{
        while(pending.length){
          const entry=pending[0],{body,revision}=entry;
          if(entry.binding&&(!sameIdentity(entry.binding,chatIdentity())||body.conversation_id!==readyConversation())){
            pending.shift();historyStats.discarded++;continue;
          }
          entry.payload??={...body,observed_at:window.VP3LiveContext?.serverObservationTime?.(body.observed_at)||body.observed_at};
          const control=new AbortController(),timeout=setTimeout(()=>control.abort(),8000);
          try{
            const receipt=await adapter.recordEyes(entry.payload,control.signal);
            if(batch!==flushGeneration)return;
            if(pending[0]===entry)pending.shift();
            if(entry.attempts)historyStats.recovered++;
            acceptVisit(body,receipt?.visit,revision);
          }catch(error){
            if(batch!==flushGeneration)return;
            if(pending[0]!==entry)continue;
            const status=Number(error?.status)||0;
            if(status===409)historyStats.busy++;
            if((status>=400&&status<500&&![408,409,429].includes(status))||entry.attempts>=6){
              pending.shift();historyStats.discarded++;
              say('Camera is local. An event could not be saved. Check Chat access.');
              if([401,403,419].includes(status)){historyStats.discarded+=pending.length;pending.length=0;break}
              continue;
            }
            const delay=Math.min(16000,2000*2**entry.attempts++);
            historyDeadline=performance.now()+delay;historyStats.delayed++;
            say('Camera is local. History will retry automatically.');
            clearTimeout(retryHistory);
            if(!historyLeaving)retryHistory=setTimeout(()=>void flush(),delay+10);
            break;
          }finally{clearTimeout(timeout)}
        }
      }
      finally{if(batch===flushGeneration)flushing=false;}
    }
    function log(event,observedAt=new Date().toISOString(),captureEnded=false){
      if(!event)return;
      if(event.event_type==='arrival')arrivedTracks.add(event.track_id);
      if(event.event_type==='departure'){arrivedTracks.delete(event.track_id);savedVisits.delete(event.track_id);}
      if(event.event_type==='identity_changed'&&String(savedVisits.get(event.track_id)?.participant_id)!==String(event.participant_id))savedVisits.delete(event.track_id);
      if(['arrival','departure'].includes(event.event_type)){presenceTransition=event.event_type;presenceTransitionAt=observedAt;}
      const conversationId=readyConversation(),mainChat=adapter.isMainChat?.()===true;
      const sameCapture=!mainChat||sameIdentity(chatIdentity(),presenceCaptureBinding)&&conversationId===presenceCaptureBinding.conversation_id;
      if(sameCapture){
        const body={...event,session_id:session,capture_id:captureId,observed_at:observedAt,greetings_allowed:greetingAllowed()&&sameChat(presenceCaptureBinding,adapter.liveSensoryContext?.()),...(captureEnded?{capture_ended:true}:{})};
        if(conversationId>0)body.conversation_id=conversationId;
        pending.push({body,revision:greetingRevision,binding:mainChat?chatIdentity():null,attempts:0});
      }
      if(pending.length>100){pending.splice(flushing?1:0,1);historyStats.discarded++;say('Some earlier events could not be saved.');}
      const item=document.createElement('li');item.textContent=`${new Date().toLocaleTimeString()} · ${event.event_type.replaceAll('_',' ')} · ${event.display_name||'Unidentified participant'}`;history.prepend(item);while(history.children.length>40)history.lastChild.remove();void flush();
    }
    const profilesVerified=()=>performance.now()-profileCheckedAt<PROFILE_MAX_AGE_MS;
    function keepVisibleIdentities(keep){
      core.keepIdentities(keep).forEach(event=>log(event));
      let changed=false;
      currentRows=currentRows.map(row=>{
        if(!row.participant_id)return row;
        if(keep({id:row.participant_id,introduced:row.identity_source==='self_introduction',manual:row.identity_source==='manual_correction'})){
          const name=profiles.find(p=>String(p.id)===String(row.participant_id))?.name||row.display_name;
          if(name!==row.display_name){changed=true;return {...row,display_name:name};}
          return row;
        }
        savedVisits.delete(row.track_id);changed=true;
        return {...row,participant_id:'',display_name:'',identity_source:'unidentified'};
      });
      if(changed)draw(currentRows);
    }
    function loadProfiles({force=false}={}){
      if(profileLookup&&!force)return profileLookup.promise;
      profileLookup?.controller.abort();
      const controller=new AbortController(),request={controller,promise:null};
      profileLookup=request;
      let timeout;
      const deadline=new Promise((_,reject)=>{
        timeout=setTimeout(()=>{reject(Error('Participant lookup took too long.'));controller.abort();},PROFILE_TIMEOUT_MS);
      });
      request.promise=Promise.race([Promise.resolve().then(()=>adapter.loadEyesProfiles({signal:controller.signal})),deadline])
        .then(rows=>{
          if(profileLookup!==request)return profileLookup?.promise;
          if(!Array.isArray(rows))throw Error('Participant lookup was unavailable.');
          profiles=rows;creativePhotos?.refresh();profileCheckedAt=performance.now();nextProfileCheck=profileCheckedAt+PROFILE_CHECK_MS;
          profileFailures=0;profilesUnavailable=false;
          const signature=JSON.stringify(rows.map(p=>[String(p.id),p.name]));
          if(signature!==profileSignature){
            profileSignature=signature;const select=q('[data-eyes-profile]'),selected=select.value;
            select.replaceChildren(new Option('Choose participant',''),...profiles.map(profile=>new Option(profile.name,String(profile.id))));
            select.value=selected;
          }
          keepVisibleIdentities(({id,introduced,manual})=>profiles.some(p=>String(p.id)===String(id)
            &&(introduced||manual||(!revokingVisual.has(String(id))&&localSamples(p)))));
          if(!enrolling&&!refreshing)showSampleStatus();
          showTrackingStatus(currentRows);renderLiveParticipants();
        }).catch(error=>{
          if(profileLookup!==request)return profileLookup?.promise;
          profilesUnavailable=true;profileCheckedAt=-Infinity;
          nextProfileCheck=performance.now()+Math.min(12000,1500*2**Math.min(profileFailures++,3));
          keepVisibleIdentities(()=>false);
          if([401,403,419].includes(error?.status)&&(stream||starting))void stop('Camera stopped because account access changed.');
          showSampleStatus();showTrackingStatus(currentRows);renderLiveParticipants();
          throw error;
        }).finally(()=>{
          clearTimeout(timeout);
          if(profileLookup===request)profileLookup=null;
        });
      return request.promise;
    }
    function pollProfiles(){
      if(!profileLookup&&performance.now()>=nextProfileCheck)void loadProfiles().catch(()=>{});
      if(!profilesVerified())keepVisibleIdentities(()=>false);
    }
    function clearPresence(){
      liveFrameAt=0;clearTimeout(liveExpiry);renderLiveParticipants();
      if(!presenceBinding)return;
      const context=presenceBinding;presenceBinding=null;presenceObservedAt='';
      window.dispatchEvent(new CustomEvent('vp3:participant-presence',{detail:{active:false,context_allowed:false,rows:[],context,observed_at:new Date().toISOString(),sequence:++presenceSequence,greetings_allowed:greetingAllowed(),last_event:'unknown'}}));
      publishDiagnostics();
    }
    const cameraSourceActive=()=>!!stream&&(stream.getVideoTracks?.()||stream.getTracks?.()||[])
      .some(track=>track.readyState==='live'&&track.enabled!==false&&track.muted!==true);
    function setTestStatus(kind,message){
      setText(q(kind==='face'?'[data-eyes-test-face]':'[data-eyes-test-voice]'),kind==='face'?'Face · '+message:'Voice · '+message);
    }
    function syncTestActions(){
      const run=recognitionTest,busy=!!run&&(run.voiceRunning||run.retesting||!!run.improvement);
      for(const selector of ['[data-eyes-test-mic]','[data-eyes-improve-face]','[data-eyes-improve-voice]']){
        const action=q(selector);action.hidden=!run;action.disabled=busy;
      }
    }
    function finishImprovement(run){
      const activity=run?.improvement;if(!activity)return;
      run.improvement=null;
      activity.abort.abort();
      const host=q('[data-eyes-improvement]');
      if(activity.kind==='voice')window.VP3VoiceEnrollment?.cancelWithin?.(host);
      host.replaceChildren();host.hidden=true;
      syncTestActions();
    }
    function improvementCurrent(run,activity){
      return recognitionTest===run&&run.improvement===activity&&!activity.abort.signal.aborted
        &&!panel.hidden&&activeTab==='participants'&&!document.hidden&&q('[data-eyes-profile]').value===run.id;
    }
    async function retestImprovement(run,kind){
      if(recognitionTest!==run)return;
      run.retesting=true;finishImprovement(run);
      await loadProfiles({force:true}).catch(()=>{});
      if(recognitionTest!==run||q('[data-eyes-profile]').value!==run.id)return;
      if(profilesVerified())savedPortraits();
      const current=await startRecognitionTest();
      if(!current||recognitionTest!==current)return;
      setText(q('[data-eyes-test-profile]'),'Updated profile · '+(profiles.find(p=>String(p.id)===current.id)?.name||'Participant'));
      if(kind==='voice')void testSelectedVoice();
    }
    async function startProfileImprovement(kind){
      const run=recognitionTest;
      if(!run||run.improvement||run.voiceRunning||run.retesting)return;
      if(enrolling||pendingEnrollment||refreshing||savingIntroduction){
        setTestStatus(kind,'Wait for the current capture to finish, then try again.');return;
      }
      if(kind==='face'&&!window.VP3EyesProfileGuide||kind==='voice'&&!window.VP3VoiceEnrollment?.open){
        setTestStatus(kind,'Reload Chat to open the guided recognition update.');return;
      }
      const activity={kind,abort:new AbortController(),trackId:''};
      run.improvement=activity;
      if(run.facePending)completeFaceTest(run,'Face check paused for profile improvement.');
      setTestStatus(kind,'Preparing the guided profile update.');
      introduction=null;recognitionOffer=null;window.VP3AgentOrb?.setIntroductionMode?.('');stablePhoto=null;
      syncTestActions();
      const host=q('[data-eyes-improvement]');host.hidden=false;
      setText(host,'Checking the selected participant…');
      const current=()=>improvementCurrent(run,activity);
      await loadProfiles({force:true}).catch(()=>{});
      if(!current())return;
      const profile=profiles.find(p=>String(p.id)===run.id);
      if(!profile||!profilesVerified()){
        finishImprovement(run);setTestStatus(kind,'Participant profile unavailable. Try again after reconnecting.');return;
      }
      const cancel=()=>{if(!current())return;finishImprovement(run);setTestStatus(kind,'Profile improvement cancelled.');};
      const saved=()=>{if(current())void retestImprovement(run,kind);};
      if(kind==='voice'){
        host.replaceChildren();
        void window.VP3VoiceEnrollment.open(host,{participantId:run.id,onSaved:saved,onCancel:cancel,isCurrent:current});
        return;
      }
      window.VP3EyesProfileGuide.open(host,{
        participant:profile,signal:activity.abort.signal,onSaved:saved,onCancel:cancel,
        capture:async(accepted,authorized)=>{
          if(!current()||!authorized())throw Error('Photo improvement stopped.');
          if(!cameraSourceActive()||!await cameraAllowed())throw Error('Start the camera above, then capture the photo.');
          if(!current()||!authorized())throw Error('Photo improvement stopped.');
          const token=generation,track=currentRows.length===1?currentRows[0].track_id:'';
          if(!track)throw Error('Keep only the selected participant in camera view.');
          if(!accepted.length)activity.trackId=track;
          if(track!==activity.trackId)throw Error('The tracked participant changed. Retake the three photos.');
          const frame=await detectFrame(true);
          if(!current()||!authorized()||token!==generation||!cameraSourceActive())throw Error('Photo improvement stopped.');
          const faces=roomFaces(frame);
          if(faces.length!==1||currentRows.length!==1||currentRows[0].track_id!==track)throw Error('Keep only the selected participant in camera view.');
          const face=faces[0],embedding=Array.from(face.embedding||[]);
          if(!window.VP3EyesCore.validEmbedding(embedding))throw Error('Face detected. Face the camera and use clearer light.');
          if(observations.length!==1||window.VP3EyesCore.similarity(embedding,observations[0].embedding)<.8||
            accepted.some(sample=>window.VP3EyesCore.similarity(embedding,sample.embedding)<.8))
            throw Error('Keep the same participant in view and turn only slightly.');
          return {embedding,portrait:portrait(face,frame.portraitSource,{checkLighting:true})};
        },
        save:async(accepted,authorized)=>{
          const token=generation;
          const saving=()=>current()&&authorized()&&token===generation&&cameraSourceActive()&&currentRows.length===1&&currentRows[0].track_id===activity.trackId;
          if(!saving()||!await cameraAllowed())throw Error('Return the selected participant to camera view before saving.');
          const result=await adapter.enrollEyes({id:run.id,embeddings:accepted.map(sample=>sample.embedding),
            portraits:accepted.map(sample=>sample.portrait),portraitRefreshEnabled:profiles.find(p=>String(p.id)===run.id)?.portraitRefreshEnabled===true,
            consentRevision:profile.consentRevision,isCurrent:saving,signal:activity.abort.signal});
          if(result?.saved===false)throw Error('Photos could not be saved. Try again.');
          return result;
        }
      });
    }
    function closeRecognitionTest(){
      const run=recognitionTest;recognitionTest=null;
      if(run){clearTimeout(run.faceTimer);run.controller.abort();finishImprovement(run);}
      q('[data-eyes-test]').setAttribute('aria-expanded','false');
      q('[data-eyes-test-result]').hidden=true;
    }
    function completeFaceTest(run,message){
      if(recognitionTest!==run)return;
      clearTimeout(run.faceTimer);run.facePending=false;
      setTestStatus('face',message);
    }
    function faceTestProfile(run){
      if(!profilesVerified())return 'Participant profiles are unavailable. Try the check again after the connection recovers.';
      const profile=profiles.find(person=>String(person.id)===run.id);
      if(!profile)return 'This participant is unavailable.';
      if(profile.recognitionEnabled===false||revokingVisual.has(run.id))return 'Allow local visual samples in Participant photos, then save three photos.';
      if(!localSamples(profile))return 'Allow local visual samples, then select Take and save three photos.';
      return '';
    }
    async function startRecognitionTest(){
      closeRecognitionTest();
      const id=q('[data-eyes-profile]').value,selected=profiles.find(person=>String(person.id)===id);
      const result=q('[data-eyes-test-result]'),mic=q('[data-eyes-test-mic]');
      result.hidden=false;q('[data-eyes-test]').setAttribute('aria-expanded','true');
      mic.textContent='Test voice';syncTestActions();
      setText(q('[data-eyes-test-profile]'),selected?'Testing '+selected.name:'Choose an existing participant above to run the test.');
      setText(q('[data-eyes-test-face]'),'');setText(q('[data-eyes-test-voice]'),'');
      if(!selected)return;
      const run={id,controller:new AbortController(),facePending:true,faceAfter:Infinity,faceTimer:0,faceReason:'',trackId:'',candidate:'',streak:0,voiceRunning:false};
      recognitionTest=run;syncTestActions();
      setTestStatus('face','Checking saved photos…');
      setTestStatus('voice','Select Test voice, then say a short phrase aloud.');
      if(enrolling||pendingEnrollment||refreshing){completeFaceTest(run,'Wait for the photo capture to finish, then test again.');return run;}
      await loadProfiles({force:true}).catch(()=>{});
      if(recognitionTest!==run)return;
      const unavailable=faceTestProfile(run);
      if(unavailable){completeFaceTest(run,unavailable);return run;}
      if(!run.facePending)return run;
      run.faceAfter=performance.now();
      setTestStatus('face',cameraSourceActive()?'Hold still with your face in view.':'Start the camera above to check the live match.');
      return run;
    }
    function observeFaceTest(startedAt,availableProfiles){
      const run=recognitionTest;
      if(!run?.facePending||startedAt<run.faceAfter)return;
      if(!run.faceTimer)run.faceTimer=setTimeout(()=>{
        completeFaceTest(run,run.faceReason||'A stable match took too long. Try again with your face centered.');
      },9000);
      if(!profilesVerified()){
        run.trackId='';run.candidate='';run.streak=0;
        run.faceReason=profilesUnavailable?'Participant profiles are unavailable. Try again after they reconnect.':'Waiting for the current participant profiles.';
        setTestStatus('face',run.faceReason);return;
      }
      const unavailable=faceTestProfile(run);
      if(unavailable){completeFaceTest(run,unavailable);return;}
      const [row]=currentRows,[observation]=observations;
      let reason='';
      if(currentRows.length>1||observations.length>1)reason='Keep only the test participant in camera view.';
      else if(!row||!observation)reason='Move into camera view.';
      else if(!window.VP3EyesCore.validEmbedding(observation.embedding))reason='Face detected. Face the camera in clearer light.';
      else {
        const profile=availableProfiles.find(person=>String(person.id)===run.id);
        if(!window.VP3EyesCore.hasVisualSamples(profile,observation.embedding.length)){
          completeFaceTest(run,'The saved samples need updating. Take and save three current photos.');return;
        }
        const match=window.VP3EyesCore.assessMatch(observation.embedding,availableProfiles);
        if(match.person){
          if(run.trackId===row.track_id&&run.candidate===match.person.id)run.streak++;
          else{run.trackId=row.track_id;run.candidate=match.person.id;run.streak=1;}
          if(run.streak>=3){
            completeFaceTest(run,match.person.id===run.id?'Matched '+match.person.name+'.':'Matched '+match.person.name+' instead. Confirm who is in view.');
            return;
          }
          run.faceReason='A stable match took too long. Hold still and try again.';
          setTestStatus('face','Hold still. Checking '+run.streak+' of 3 observations…');return;
        }
        reason=match.reason==='ambiguous'?'More than one saved profile looks similar. Try better lighting.':'Face detected. Try clearer lighting or update this profile with three current photos.';
      }
      run.trackId='';run.candidate='';run.streak=0;run.faceReason=reason;
      setTestStatus('face',reason);
    }
    const voiceTestMessages={
      'filter-off':'Turn on Filter background noise in Voice settings to use local voice matching.',
      busy:'Wait for Agent Voice or enrollment to finish, then try again.',
      'microphone-unavailable':'Open Chat, turn on Agent Voice, and check microphone access.',
      missing:'This participant is unavailable.',
      'consent-off':'Allow local voice features and learn this participant’s voice in Voice profiles.',
      'needs-profile':'Learn this participant’s voice on this device in Voice profiles.',
      'needs-trained-profile':'Save a trained voice profile, or switch to the lightweight matcher in Voice settings.',
      'trained-off':'Enable trained matching in Voice settings to test the saved trained profile.',
      'profiles-unavailable':'Voice profiles are temporarily unavailable. Try again.',
      'no-speech':'Speak clearly for the full check and verify the microphone input.',
      'sample-quality':'Try a longer phrase in a quiet room.',
      'consent-changed':'Voice enrollment changed during the test. Check Voice profiles and try again.',
      'engine-changed':'Voice settings changed. Test again.',
      'matcher-unavailable':'Voice matching is unavailable. Check Voice settings and try again.',
      ambiguous:'More than one saved voice sounds similar. Try again alone in a quiet room.',
      unrecognized:'The phrase did not match a saved voice. Try again or refresh the voice profile.',
      timeout:'The voice check timed out. Check the microphone and try again.',
      cancelled:'Voice check stopped.'
    };
    async function testSelectedVoice(){
      const run=recognitionTest,button=q('[data-eyes-test-mic]');
      if(!run||run.voiceRunning||run.improvement||run.retesting)return;
      if(!window.VP3VoiceGuard?.testRecognition){setTestStatus('voice',voiceTestMessages['microphone-unavailable']);return;}
      run.voiceRunning=true;syncTestActions();
      setTestStatus('voice','Checking the saved voice profile…');
      try{
        const result=await window.VP3VoiceGuard.testRecognition({id:run.id,signal:run.controller.signal,onProgress:second=>{
          if(recognitionTest===run)setTestStatus('voice',second<5?'Say a short phrase aloud · '+(second+1)+' of 5 seconds.':'Checking the voice match…');
        }});
        if(recognitionTest!==run)return;
        const message=result.status==='matched'?'Matched '+result.name+'.':result.status==='different'
          ?'Matched '+result.name+' instead. Confirm who is speaking.':result.message||voiceTestMessages[result.status]||voiceTestMessages['matcher-unavailable'];
        setTestStatus('voice',message);
      }catch(_){if(recognitionTest===run)setTestStatus('voice',voiceTestMessages['matcher-unavailable']);}
      finally{
        if(recognitionTest===run){run.voiceRunning=false;syncTestActions();button.textContent='Test voice again';}
      }
    }
    q('[data-eyes-test]').addEventListener('click',()=>void startRecognitionTest());
    q('[data-eyes-test-mic]').addEventListener('click',()=>void testSelectedVoice());
    q('[data-eyes-improve-face]').addEventListener('click',()=>void startProfileImprovement('face'));
    q('[data-eyes-improve-voice]').addEventListener('click',()=>void startProfileImprovement('voice'));

    q('[data-eyes-test-close]').addEventListener('click',()=>{closeRecognitionTest();q('[data-eyes-test]').focus();});

    function showTrackingStatus(rows){
      const activity=cameraSourceActive()&&rows.length
        ?'Tracking · '+rows.map(row=>row.display_name||'Unidentified participant').join(' · ')
        :cameraSourceActive()?'No participants in view.':'Camera is paused.';
      setText(peopleStatus,activity);
      const node=q('[data-eyes-recognition-status]');
      let message='';
      if(cameraSourceActive()){
        if(profilesUnavailable)message='Profile lookup unavailable. Retrying…';
        else if(!profilesVerified())message='Checking participant profiles…';
        else if(rows.some(row=>!row.participant_id)){
          if(!profiles.some(localSamples))message='Save photos for a participant to enable visual identification on this device.';
          else if(observations.some(row=>!window.VP3EyesCore.validEmbedding(row.embedding)))message='Face detected. Move into clearer light for identification.';
          else message='Waiting for a confident visual match.';
        }
      }
      node.hidden=!message;
      setText(node,message);
    }
    function liveCameraVisible(){
      return cameraSourceActive()&&!document.hidden&&document.hasFocus();
    }
    function freshLiveFrame(){
      return liveCameraVisible()&&activeWork(sessionWork)&&liveFrameAt>0&&Date.now()-liveFrameAt<3500;
    }
    function renderLiveParticipants(){
      if(!liveView)return;
      const active=liveCameraVisible(),fresh=freshLiveFrame(),verified=profilesVerified()&&!profilesUnavailable;
      const speaker=window.VP3ParticipantContinuity?.activeSpeaker?.();
      const speaking=window.VP3EyesCore.speakerTrack(currentRows,speaker);
      const rows=fresh?currentRows.map(row=>{
        const profile=verified&&profiles.find(p=>String(p.id)===row.participant_id);
        const id=profile?String(profile.id):'';
        const photos=profile?.recognitionEnabled===true&&!revokingVisual.has(id)?profile.portraits||[]:[];
        return {track:row.track_id,id,label:id?profile.name:'Participant '+row.number,
          source:id?row.identity_source:'unidentified',reason:verified?row.match_reason:'lookup',
          speaking:!!id&&row.track_id===speaking,photo:photos.at(-1)?.image||'',photoCount:photos.length};
      }):[];
      const chat=sameIdentity(sessionWork?.identity,chatIdentity())&&(!sessionWork.conversation||sessionWork.conversation===readyConversation());
      liveView.update({active,fresh,chat,verified,rows,choices:fresh&&verified?profiles.map(p=>({id:String(p.id),name:p.name})):[]});
    }
    function cancelVisitEnrollment(){
      introduction=null;recognitionOffer=null;pendingEnrollment=false;
      q('[data-eyes-consent]').checked=false;photoEnrollment?.abort();closeRecognitionTest();
      window.VP3VoiceGuard?.cancelEnrollment?.();window.VP3VoiceEnrollment?.cancel?.();
      window.VP3AgentOrb?.setIntroductionMode?.('');
    }
    function correctLiveParticipant(track,expectedId,id){
      if(!freshLiveFrame()||!profilesVerified()||profilesUnavailable)return false;
      const row=currentRows.find(r=>r.track_id===track&&r.participant_id===expectedId);
      const profile=id?profiles.find(p=>String(p.id)===id):null;
      if(!row||(id&&!profile))return false;
      const event=core.correct(track,expectedId,profile);if(!event)return false;
      cancelVisitEnrollment();stablePhoto=null;savedVisits.delete(track);
      window.VP3ParticipantContinuity?.correctedTrack?.(expectedId);
      Object.assign(row,{participant_id:event.participant_id,display_name:event.display_name,identity_source:event.identity_source,match_reason:'dismissed'});
      log(event);draw(currentRows);return true;
    }
    function draw(rows,observedAt=''){
      if(!cameraSourceActive()){rows=[];liveFrameAt=0;clearTimeout(liveExpiry);}
      if(observedAt){
        presenceObservedAt=observedAt;liveFrameAt=Date.parse(observedAt);
        clearTimeout(liveExpiry);liveExpiry=setTimeout(renderLiveParticipants,Math.max(1,liveFrameAt+3500-Date.now()));
      }
      const candidate=adapter.liveSensoryContext?.()||null,mainChat=adapter.isMainChat?.()===true;
      const context=!mainChat||sameChat(presenceCaptureBinding,candidate)?candidate:null;
      if(presenceBinding&&(!sameChat(presenceBinding,context)||!cameraSourceActive()))clearPresence();
      const active=!!presenceObservedAt&&cameraSourceActive()&&(!mainChat||!!context);
      if(context&&active)presenceBinding=context;
      const visibleRows=active?rows.map(({track_id,participant_id,display_name,identity_source})=>{
        const visit=savedVisits.get(track_id),row={track_id,participant_id,display_name,identity_source};
        if(visit&&greetingAllowed()&&visit.greetings_allowed&&visit.greeting_revision===greetingRevision&&identity_source==='local_visual_similarity'&&participant_id===visit.participant_id)row.visit_ref=visit.ref;
        return row;
      }):[];
      window.dispatchEvent(new CustomEvent('vp3:participant-presence',{detail:{active,context_allowed:active&&!!context,rows:visibleRows,context,observed_at:presenceObservedAt,sequence:++presenceSequence,capture_generation:generation,capture_id:active?captureId:null,greetings_allowed:greetingAllowed(),last_event:presenceTransition,last_event_at:presenceTransitionAt,object_detection_active:active&&presenceObjectDetection,object_labels:active?presenceObjectLabels:[],motion:active?window.VP3AgentMotion?.observation?.()||null:null}}));
      const mirrored=q('[data-eyes-mirror]').checked;video.style.transform=mirrored?'scaleX(-1)':'';
      window.VP3AgentOrb?.follow?.(q('[data-eyes-follow]').checked?rows:[],{mirrored});
      for(const [id,node] of boxNodes)if(!rows.some(r=>r.track_id===id)){node.remove();boxNodes.delete(id);}
      for(const row of rows){let b=boxNodes.get(row.track_id);if(!b){b=document.createElement('div');b.className='vp3-eyes-box';b.dataset.trackId=row.track_id;b.append(document.createElement('span'));boxNodes.set(row.track_id,b);q('.vp3-eyes-boxes').append(b);}const [x,y,w,h]=row.box;b.style.cssText=`left:${(mirrored?1-x-w:x)*100}%;top:${y*100}%;width:${w*100}%;height:${h*100}%`;b.dataset.tracking=row.tracking_state||'tracked';}
      paintSpeaker();
      showTrackingStatus(rows);
      publishDiagnostics();
    }
    async function hear(text,context={}){
      if(window.VP3TVWatching?.hear(text,context))return true;
      if(window.VP3ParticipantContinuity?.hear(text))return true;
      if(recognitionOffer&&stream&&!enrolling&&!savingIntroduction&&currentRows.length===1&&currentRows[0].track_id===recognitionOffer.track&&Date.now()<recognitionOffer.expires){
        const answer=window.VP3EyesCore.visualReply(text);
        if(answer==='decline'){recognitionOffer=null;window.VP3AgentOrb?.setIntroductionMode?.('');say('Your name is saved. No visual samples were saved.');return true;}
        if(recognitionOffer.prompted&&answer==='accept'){q('[data-eyes-profile]').value=recognitionOffer.id;q('[data-eyes-photo-refresh]').checked=true;q('[data-eyes-consent]').checked=true;recognitionOffer=null;window.VP3AgentOrb?.setIntroductionMode?.('');await enroll();return true;}
      }
      if(!stream||enrolling||savingIntroduction||!introduction||Date.now()>introduction.expires||currentRows.length!==1||currentRows[0].track_id!==introduction.track)return false;
      const name=window.VP3EyesCore.explicitIntroductionName(text);if(!name)return false;
      const token=generation,invitation=introduction,track=invitation.track;const current=()=>introduction===invitation&&token===generation&&!!stream&&currentRows.length===1&&currentRows[0].track_id===track;
      savingIntroduction=true;
      try{
        const profile=await adapter.introduceEyes({name,isCurrent:current});if(!current())return false;
        await loadProfiles({force:true});if(!current())return false;
        const event=core.introduce(track,profile);if(!event)return false;
        introduction=null;currentRows=currentRows.map(row=>({...row,participant_id:profile.id,display_name:profile.name,identity_source:'self_introduction'}));draw(currentRows);log(event);
        q('[data-eyes-profile]').value=String(profile.id);q('[data-eyes-name]').value='';q('[data-eyes-consent]').checked=false;
        recognitionOffer={id:String(profile.id),track,expires:Date.now()+90000,prompted:true,spoken:false};window.VP3AgentOrb?.setIntroductionMode?.('visual-consent');
        const message=`Thanks, ${profile.name}. May I take three photos for your local Agent Eyes gallery and refresh them weekly while I recognize you? Say “yes” or “remember me visually”, or “no”.`;
        recognitionOffer.message=message;
        window.VP3AgentOrb?.bubble(message);say(message);return true;
      }catch(error){if(current())say(String(error.message||'Your name could not be saved. Please try again.'));return false;}
      finally{savingIntroduction=false;}
    }
    // The mirror owns a single camera track. Keep it completely outside the
    // participant pipeline, including startup, history, Pinch and scene capture.
    let mirror=null,pairSession=null;
    function closeMirror(reason='Camera is off.'){
      const lease=mirror;
      if(!lease)return;
      mirror=null;
      lease.life.abort();
      clearInterval(lease.guard);
      releaseLens(lease);
      lease.dialog.close();lease.dialog.remove();
      q('[data-eyes-start]').disabled=false;q('[data-eyes-stop]').disabled=true;q('[data-eyes-global-stop]').hidden=true;
      say(reason);
      if(lease.pose)window.dispatchEvent(new CustomEvent('vp3:agent-eyes-stopped',{detail:{capture_generation:generation}}));
    }
    function releaseLens(lease){
      const tracks=new Set([lease.track,...(lease.stream?.getTracks()||[])]);
      lease.lensLife?.abort();lease.lensLife=null;
      lease.stream=null;lease.track=null;
      for(const track of tracks){try{track?.stop()}catch{}}
      lease.video.pause();
      lease.video.srcObject=null;
    }
    function lensCurrent(lease){
      return lease.stream&&lease.stream===lease.video.srcObject&&lease.stream.getTracks().length===1&&
        lease.stream.getVideoTracks()[0]===lease.track&&lease.track?.readyState==='live'&&!lease.track.muted&&
        !lease.track.getSettings?.().displaySurface;
    }
    const lensContext=()=>adapter.liveSensoryContext?.()||adapter.voiceTurnContext?.();
    function ownsLens(lease){
      if(!lease||mirror!==lease||document.hidden||lease.life.signal.aborted)return false;
      if(lease.context&&!sameChat(lease.context,lensContext()))return false;
      if(lease.owner!==adapter.ownerKey||lease.account!==window.STONEFELLOW_CHAT||
          lease.profile!==window.STONEFELLOW_CHAT?.profileId)return false;
      return !lease.scope||lease.scope.live();
    }
    function poseSource(scope){
      const lease=mirror;
      if(!lease?.pose||lease.scope.signal!==scope||!ownsLens(lease)||!document.hasFocus()||!lease.context||!lensCurrent(lease)||lease.video.readyState<2)return null;
      const track=lease.track;
      return {capture_id:lease.id,context:{...lease.context},image_aspect:lease.video.videoWidth/lease.video.videoHeight,
        frame_rate:track.getSettings?.().frameRate||30,pose_only:true};
    }
    async function openMirror(event,scope=null){
      if(!(event instanceof MouseEvent)||!event.isTrusted||!event.eventPhase||event.type!=='click'||stream||starting||mirror||pendingCamera||document.hidden||
          !document.hasFocus()||scope?.signal.aborted||!window.isSecureContext||!navigator.mediaDevices?.getUserMedia)return false;
      const context=lensContext();
      if((scope||adapter.isMainChat?.())&&!context)return false;
      const dialog=document.createElement('dialog');
      dialog.className='vp3-local-mirror';dialog.setAttribute('aria-label','Selfie mirror');
      dialog.innerHTML=`<header><strong>Selfie mirror</strong><button type="button" data-stop>Stop camera</button></header>
        <video playsinline muted disablepictureinpicture disableremoteplayback aria-label="Local preview"></video>
        <div role="status"></div><footer><button type="button" data-switch disabled>Switch lens</button>
        <button type="button" data-face disabled hidden>Face motion</button>
        <button type="button" data-pose disabled hidden>Use for pose only</button></footer>`;
      const view=dialog.querySelector('video'),message=dialog.querySelector('[role=status]');
      const lens=dialog.querySelector('[data-switch]'),pose=dialog.querySelector('[data-pose]');
      const face=dialog.querySelector('[data-face]');
      view.muted=true;
      const lease=mirror={dialog,video:view,context:context?{...context}:null,owner:adapter.ownerKey,
        account:window.STONEFELLOW_CHAT,profile:window.STONEFELLOW_CHAT?.profileId,scope,
        stream:null,track:null,pose:false,id:crypto.randomUUID(),life:new AbortController()};
      const options={signal:lease.life.signal};
      const finish=reason=>{if(mirror===lease)closeMirror(reason)};
      document.body.append(dialog);
      try{dialog.showModal()}catch{finish();return false}
      q('[data-eyes-start]').disabled=true;q('[data-eyes-stop]').disabled=false;
      // Discard any pending enrollment. A lens switch can never enroll a face.
      pendingEnrollment=false;q('[data-eyes-consent]').checked=false;
      dialog.querySelector('[data-stop]').addEventListener('click',()=>finish(),options);
      dialog.addEventListener('cancel',()=>finish(),options);
      dialog.addEventListener('close',()=>{if(!lease.pose&&!dialog.open)finish()},options);
      scope?.signal.addEventListener('abort',()=>finish(),options);
      lease.guard=setInterval(()=>{
        if(!ownsLens(lease)||(!lease.pose&&!dialog.open)||(lease.stream&&!lensCurrent(lease)))return finish();
        if(lease.stream)void Promise.resolve(adapter.cameraAllowed({source:lease.stream})).then(ok=>{
          if(!ok)finish('Camera stopped because another local camera opened.');
        }).catch(()=>finish());
      },400);
      let facing='user';
      async function acquire(){
        lens.disabled=pose.disabled=face.disabled=true;
        releaseLens(lease);view.hidden=true;
        message.textContent='Waiting for camera permission…';
        let acquired;
        try{
          if(!ownsLens(lease)||!await adapter.cameraAllowed({allowHidden:false})||!ownsLens(lease))throw Error();
          const videoOptions={facingMode:{ideal:facing}};
          // Prefer a modest preview. The independent pose camera keeps its negotiated mode.
          if(!scope)Object.assign(videoOptions,{width:{ideal:640},height:{ideal:480},frameRate:{ideal:30}});
          const request=navigator.mediaDevices.getUserMedia({video:videoOptions,audio:false});
          pendingCamera=request;
          try{acquired=await request}finally{if(pendingCamera===request)pendingCamera=null}
          const [track]=acquired.getVideoTracks();
          if(!ownsLens(lease)||!track||track.readyState!=='live'||acquired.getTracks().length!==1||
              track.getSettings?.().displaySurface||!await adapter.cameraAllowed({allowHidden:false})||
              !ownsLens(lease))throw Error();
          lease.stream=acquired;lease.track=track;
          lease.lensLife=new AbortController();
          const lensOptions={signal:lease.lensLife.signal};
          const ended=()=>{if(lease.stream===acquired)finish('Camera disconnected.')};
          track.addEventListener('ended',ended,lensOptions);
          track.addEventListener('mute',ended,lensOptions);
          acquired.addEventListener('addtrack',ended,lensOptions);
          acquired.addEventListener('removetrack',ended,lensOptions);
          view.style.transform=(track.getSettings?.().facingMode||facing)==='user'?'scaleX(-1)':'none';
          view.srcObject=acquired;view.hidden=false;
          await view.play();
          if(!ownsLens(lease)||!lensCurrent(lease))throw Error();
          message.textContent='Only you can see this preview. Microphone, recognition, recording and sharing are off.';
          lens.disabled=false;
          if(!scope&&adapter.isMainChat?.()&&lease.context?.conversation_id>0&&localModuleRoot&&
             typeof view.requestVideoFrameCallback==='function'){face.hidden=false;face.disabled=false}
          if(scope&&lease.context?.conversation_id>0){pose.hidden=false;pose.disabled=false}
          return true;
        }catch{
          acquired?.getTracks().forEach(track=>track.stop());
          finish('Mirror unavailable. Check camera access and try again.');
          return false;
        }
      }
      lens.addEventListener('click',e=>{
        if(!e.isTrusted||lens.disabled||!ownsLens(lease)||lease.pose)return;
        facing=facing==='user'?'environment':'user';void acquire();
      },options);
      face.addEventListener('click',async e=>{
        const valid=()=>ownsLens(lease)&&lensCurrent(lease)&&lease.track.enabled&&document.hasFocus();
        if(!e.isTrusted||face.disabled||face.hidden||!valid())return;
        lens.disabled=face.disabled=true;
        message.textContent='Checking the local motion pack…';
        // Cover the import and model download before the motion handlers exist.
        const cancelStart=()=>finish('Camera stopped because the window lost focus.');
        window.addEventListener('blur',cancelStart,options);
        const startup=setTimeout(()=>finish('Camera stopped. Loading the local motion pack took too long.'),30000);
        lease.life.signal.addEventListener('abort',()=>clearTimeout(startup),{once:true});
        try{
          const entry=new URL('modules/ddd-face-r7.js?v=4',localModuleRoot);
          if(entry.origin!==location.origin)throw Error();
          const module=await import(entry);
          if(!valid())throw Error();
          lease.face=await module.attach({signal:lease.life.signal,video:view,dialog,context:lease.context,valid,
            stop:reason=>finish(typeof reason==='string'?reason:undefined)});
          if(!valid())return finish();
          // Return focus to Chat. Keep one visible lens lease and an always available Stop.
          dialog.close();dialog.classList.add('vp3-avatar-dock');dialog.show();
          message.hidden=true;face.hidden=lens.hidden=true;
          q('[data-eyes-global-stop]').hidden=false;
          close();
        }catch{
          finish('Camera stopped. Face motion could not start. Check the local MediaPipe pack and try again.');
        }finally{
          clearTimeout(startup);
          window.removeEventListener('blur',cancelStart);
        }
      },options);
      pose.addEventListener('click',e=>{
        if(!e.isTrusted||!scope||pose.disabled||!ownsLens(lease)||!lensCurrent(lease)||lease.pose)return;
        lease.pose=true;dialog.close();q('[data-eyes-global-stop]').hidden=false;
        say('Pose camera active. Recognition and microphone are off.');
        window.dispatchEvent(new CustomEvent('vp3:eyes-diagnostics-changed'));
        scope.enablePose();
      },options);
      return acquire();
    }
    q('[data-eyes-selfie]').addEventListener('click',async e=>{
      if(!await openMirror(e)&&!mirror&&!stream&&!starting)
        say(pendingCamera?'Waiting for the previous camera request.':'Mirror unavailable. Check camera permissions and the active Chat.');
    });
    q('[data-eyes-global-stop]').addEventListener('click',()=>window.dispatchEvent(new Event('vp3:camera-stop-all')));
    window.addEventListener('vp3:camera-stop-all',()=>void stop());
    document.addEventListener('freeze',()=>closeMirror());
    async function stop(reason='Camera is off.'){
      if(mirror){closeMirror(reason);return}
      pairSession=null;
      sessionWork?.controller.abort();photoEnrollment?.abort();
      if(recognitionTest?.improvement?.kind==='face'){finishImprovement(recognitionTest);setTestStatus('face',reason);}
      if(recognitionTest?.facePending)completeFaceTest(recognitionTest,reason);
      if(startup.state==='loading')startup={...startup,state:'cancelled',failure:null,recovery_result:startup.recovery_result==='retrying'?'cancelled':startup.recovery_result};
      else if(startup.state==='ready')startup={...startup,state:'idle',stage:'off'};
      void window.VP3TVWatching?.stop();
      window.dispatchEvent(new CustomEvent('vp3:agent-eyes-stopped',{detail:{capture_generation:generation}}));
      introduction=null;recognitionOffer=null;window.VP3AgentOrb?.setIntroductionMode?.('');
      generation++;starting=false;pendingEnrollment=false;stablePhoto=null;cameraIndicator(false);q('[data-eyes-consent]').checked=false;clearTimeout(timer);timer=0;
      if(stream){stream.getTracks().forEach(t=>t.stop());stream=null;}video.srcObject=null;observations=[];currentRows=[];presenceObjectLabels=[];presenceObjectDetection=false;
      // Stop takes priority even if a previous sample is waiting for a response.
      // A late response from the old loop cannot drain the new queue or start a visit.
      if(captureId){
        pending=pending.filter(entry=>entry.body.capture_id!==captureId||entry.body.capture_ended);
        flushGeneration++;flushing=false;clearTimeout(retryHistory);historyDeadline=0;
      }
      const endedAt=new Date().toISOString();core.clear().forEach(event=>log(event,endedAt,true));
      presenceCaptureBinding=null;pendingCaptureBinding=null;captureId='';arrivedTracks.clear();savedVisits.clear();draw([]);savedPortraits();say(reason);q('[data-eyes-start]').disabled=false;q('[data-eyes-stop]').disabled=true;startupChanged();
    }
    let detection=Promise.resolve(),motionPrepared=false,lastMotionVideoTime=-1;
    function detectFrame(snapshot=false){
      const work=sessionWork,first=starting&&!snapshot;
      return bounded(work,'inference',signal=>queued(work,signal,async()=>{
        // The first WebGL frame includes shader compilation. Keep normal
        // frames bounded separately. A detector can stay pending after stop.
        if(pairSession)throw startupError('inference','cancelled');
        const current=engine;
        const abandon=()=>{
          if(!first||current!==engine)return;
          engine=null;backendReady=false;faceReady=false;motionPrepared=false;motionModelState='unloaded';
          engineNeedsReset=true;freshModels=true;
          // Detach only the abandoned camera's first inference. Model loads
          // and all live consumers continue to share the serialized queue.
          detection=Promise.resolve();
        };
        signal.addEventListener('abort',abandon,{once:true});
        try{
          const frame=await detectOneFrame(snapshot,current,signal);
          checkWork(work,signal);return frame;
        }finally{
          signal.removeEventListener('abort',abandon);
        }
      }),first?35000:15000,first);
    }
    async function detectOneFrame(snapshot,current,signal){
      if(!faceReady)throw startupError('participant_models','model_unavailable');
      let source=video;
      if(snapshot){source=document.createElement('canvas');source.width=video.videoWidth;source.height=video.videoHeight;if(!source.width||!source.height)throw Error('Wait for a clear camera frame.');source.getContext('2d').drawImage(video,0,0);}
      const tv=window.VP3TVWatching,enabled=tv?.needsDetection()===true;let result;
      const detect=async withObjects=>{
        const result=await current.detect(source,{face:{enabled:true},hand:{enabled:false},object:{enabled:withObjects}});
        if(signal.aborted||current!==engine)throw startupError('inference','cancelled');
        if(result?.error)throw startupError('inference','inference_failed');
        return result;
      };
      try{result=await detect(enabled);}
      catch(error){
        if(!enabled||signal.aborted||current!==engine)throw error;
        tv.detectorFailed();result=await detect(false);
      }
      return snapshot?{...result,portraitSource:source}:result;
    }
    function roomFaces(result){const tv=window.VP3TVWatching,boxes=tv?.screenBoxes(result.object,video.videoWidth,video.videoHeight)||[];return (result.face||[]).filter(face=>!tv?.faceOnScreen(face,boxes,video.videoWidth,video.videoHeight));}
    async function scan(token,firstResult=null){
      if(token!==generation||!stream||pairSession)return;
      let failureMessage='Camera privacy settings could not be checked.';
      try{
        if(!cameraSourceActive()){clearPresence();draw(currentRows);timer=setTimeout(()=>void scan(token),900);return;}
        settleInitialCapture();if(token!==generation||!stream||pairSession)return;
        const liveContext=adapter.liveSensoryContext?.(),expectedChat=presenceCaptureBinding||pendingCaptureBinding;
        if(expectedChat&&(!sameIdentity(chatIdentity(),expectedChat)||(liveContext&&expectedChat.conversation_id&&!sameChat(liveContext,expectedChat))))return void stop('Camera stopped because the Chat context changed.');
        if(!await cameraAllowed())return void stop('Camera stopped by privacy or session settings.');
        if(token!==generation||!stream||pairSession)return;
        pollProfiles();
        bindRestoredChat(liveContext&&sameChat(liveContext,adapter.liveSensoryContext?.())?liveContext:null);
        failureMessage='The local face detector could not process the camera frame.';
        const observationStarted=performance.now(),observedAt=new Date().toISOString(),result=firstResult||await detectFrame();if(token!==generation||!stream||pairSession)return;
        // Roster I/O runs independently of the local tracking loop.
        pollProfiles();
        failureMessage='Camera privacy settings could not be checked.';
        if(!await cameraAllowed())return void stop('Camera stopped by privacy settings.');
        if(token!==generation||!stream||pairSession)return;
        if(!cameraSourceActive()){clearPresence();timer=setTimeout(()=>void scan(token),900);return;}
        failureMessage='Participant observations could not be processed.';
        observations=roomFaces(result).slice(0,8).map(f=>({box:[f.box[0]/video.videoWidth,f.box[1]/video.videoHeight,f.box[2]/video.videoWidth,f.box[3]/video.videoHeight],embedding:f.embedding?Array.from(f.embedding):null}));
        presenceObjectDetection=window.VP3TVWatching?.needsDetection()===true;
        presenceObjectLabels=presenceObjectDetection?[...new Set((Array.isArray(result.object)?result.object:[])
          .filter(item=>typeof item?.label==='string'&&/^[a-z][a-z0-9 _-]{0,63}$/i.test(item.label)&&Number.isFinite(item.score)&&item.score>=.5)
          .map(item=>item.label.toLowerCase()))].sort().slice(0,8):[];
        window.VP3TVWatching?.observe(result.object,video,()=>token===generation&&!!stream&&!document.hidden);
        const availableProfiles=profilesVerified()?profiles.filter(p=>!revokingVisual.has(String(p.id))):[];
        const update=core.update(observations,availableProfiles);currentRows=update.rows;
        const testing=recognitionTest?.facePending||recognitionTest?.voiceRunning||recognitionTest?.improvement||recognitionTest?.retesting;
        observeFaceTest(observationStarted,availableProfiles);
        for(const row of currentRows){const visit=savedVisits.get(row.track_id);if(visit&&(row.identity_source!=='local_visual_similarity'||row.participant_id!==visit.participant_id))savedVisits.delete(row.track_id);}
        update.events.forEach(event=>log(event,observedAt));draw(update.rows,observedAt);if(pendingEnrollment&&q('[data-eyes-consent]').checked&&currentRows.length===1)void enroll();
        if(!recognitionTest?.improvement&&adapter.isMainChat?.()===true&&!introduction&&currentRows.length===1&&!currentRows[0].participant_id
          &&update.events.some(event=>event.event_type==='arrival'&&event.track_id===currentRows[0].track_id)){
          // An explicit self-introduction can still use the consented local flow;
          // being eligible does not speak, create a profile or grant recognition.
          introduction={track:currentRows[0].track_id,expires:Date.now()+90000};
        }
        if(introduction&&(Date.now()>introduction.expires||currentRows.length!==1||currentRows[0].track_id!==introduction.track||currentRows[0].participant_id)){introduction=null;window.VP3AgentOrb?.setIntroductionMode?.('');}
        if(recognitionOffer&&(Date.now()>recognitionOffer.expires||currentRows.length!==1||currentRows[0].track_id!==recognitionOffer.track)){recognitionOffer=null;window.VP3AgentOrb?.setIntroductionMode?.('');}
        if(recognitionOffer&&!recognitionOffer.spoken&&!document.hidden&&!adapter.busy()){
          const offer=recognitionOffer;offer.spoken=true;window.VP3AgentOrb?.setIntroductionMode?.('visual-consent');window.VP3AgentOrb?.bubble(offer.message);
          void Promise.resolve(adapter.greet(offer.message,()=>recognitionOffer===offer&&token===generation&&!!stream)).catch(()=>{});
        }
        if(testing)stablePhoto=null;
        else if(profilesVerified()&&!enrolling&&!savingIntroduction&&!recognitionOffer)void refreshPhoto(token,result);
        // Owner Chat's one model-driven engagement loop decides if/how to greet.
        // Standalone surfaces retain their existing local introduction flow.
        const greeting=!testing&&adapter.isMainChat?.()!==true&&q('[data-eyes-greetings]').checked&&!document.hidden&&!enrolling&&!adapter.busy()?core.greeting():null;
        if(greeting){
          if(!greeting.participant_id){introduction={track:greeting.track_id,expires:Date.now()+90000};window.VP3AgentOrb?.setIntroductionMode?.('name');}
          // No approval click: show immediately and speak through the existing voice owner.
          window.VP3AgentOrb?.bubble(greeting.text);log(core.acknowledge(greeting.track_id));
          void Promise.resolve(adapter.greet(greeting.text,()=>token===generation&&!!stream&&q('[data-eyes-greetings]').checked)).catch(()=>{});
        }
        let chatStatus='';
        if(adapter.isMainChat?.()===true){
          if(presenceBinding)chatStatus=' Chat linked.';
          else if(pendingCaptureBinding)chatStatus=' Waiting for the saved Chat before sharing a fresh arrival.';
          else if(presenceCaptureBinding)chatStatus=' Chat currently out of focus.';
          else chatStatus=' Local only. Start the camera in a ready, saved Chat to share arrivals.';
        }
        say(`Camera active · ${update.rows.length} participant${update.rows.length===1?'':'s'} in view.`
          +chatStatus);
        void flush();
      }catch(error){if(token===generation&&!pairSession){if(error.eyesStage==='inference')engineNeedsReset=true;return void stop(error.eyesCode?startupMessage(error):`Agent Eyes stopped. ${failureMessage}`);}}
      if(token===generation&&stream&&!pairSession)timer=setTimeout(()=>void scan(token),900);
    }
    async function refreshPhoto(token,result){
      const row=currentRows.length===1?currentRows[0]:null,p=profiles.find(p=>String(p.id)===row?.participant_id),face=roomFaces(result)[0];
      if(!row||row.identity_source!=='local_visual_similarity'||roomFaces(result).length!==1||document.hidden||!window.VP3EyesCore.portraitDue(p)||!window.VP3EyesCore.refreshMatch(Array.from(face?.embedding||[]),profiles,p.id)){stablePhoto=null;return;}
      if(stablePhoto?.track!==row.track_id||stablePhoto?.id!==p.id){stablePhoto={track:row.track_id,id:p.id,since:Date.now()};return;}
      if(refreshing||Date.now()-stablePhoto.since<3000||Date.now()-(photoRetry.get(p.id)||0)<60000)return;
      refreshing=true;photoRetry.set(p.id,Date.now());photoEvent('capturing','Capturing a weekly photo refresh…');
      let terminal=false;const finish=(state,message)=>{terminal=true;photoEvent(state,message);};
      const controller=new AbortController(),deadline=setTimeout(()=>controller.abort(),PROFILE_TIMEOUT_MS);
      const current=()=>!controller.signal.aborted&&token===generation&&cameraSourceActive()&&profilesVerified()&&!document.hidden&&!enrolling&&currentRows.length===1&&currentRows[0].track_id===row.track_id&&currentRows[0].participant_id===p.id&&currentRows[0].identity_source==='local_visual_similarity';
      try{
        if(!await cameraAllowed()||!current())return;
        const fresh=await detectFrame(true),faces=roomFaces(fresh);if(!current()||faces.length!==1||!window.VP3EyesCore.refreshMatch(Array.from(faces[0].embedding||[]),profiles,p.id))return;
        const picture=portrait(faces[0],fresh.portraitSource);const saved=await adapter.refreshEyesPortrait({id:p.id,portrait:picture,isCurrent:current,signal:controller.signal});if(!current())return;
        if(saved?.saved){finish('saved','A refreshed photo was saved to the gallery on this device.');await loadProfiles();if(!current())return;if(!q('[data-eyes-profile]').value)q('[data-eyes-profile]').value=p.id;if(q('[data-eyes-profile]').value===p.id)savedPortraits();enrollmentSay(`Updated ${p.name}’s saved photo. Next automatic refresh is in a week.`);}else finish('deferred','Photo refresh deferred. No new photo was saved.');
      }catch(error){if(current()){finish('failed',String(error.message||'Photo could not be saved. Will retry later.'));enrollmentSay(String(error.message||'Photo could not be saved. Will retry later.'));}}
      finally{clearTimeout(deadline);refreshing=false;if(!terminal&&!document.hidden)finish('deferred','Photo refresh stopped before confirmation. Check the gallery before retrying.');}
    }
    async function start(source='integration'){
      if(starting||stream||mirror)return;if(document.hidden)return;
      starting=true;const token=++generation;q('[data-eyes-start]').disabled=true;q('[data-eyes-stop]').disabled=false;
      profileCheckedAt=-Infinity;nextProfileCheck=0;
      captureId=crypto.randomUUID();presenceCaptureBinding=adapter.liveSensoryContext?.()||null;
      pendingCaptureBinding=!presenceCaptureBinding&&adapter.isMainChat?.()===true&&chatRuntime()?.isInitialRestorePending?.()===true?chatIdentity():null;
      startupScope=presenceCaptureBinding?{...presenceCaptureBinding}:chatIdentity();
      const work={token,identity:chatIdentity(),conversation:presenceCaptureBinding?.conversation_id||0,controller:new AbortController(),cameraStarted:false};sessionWork=work;
      const lastFailure=startup.last_failure||startup.failure||null;
      cameraStartedAt=performance.now();work.timings={};
      startup={version:'eyes-startup-v1',state:'loading',stage:'runtime',origin:['ddd','eyes','enrollment'].includes(source)?source:'integration',timings:work.timings,attempt:startup.attempt+1,failure:null,last_failure:lastFailure,recovery_result:lastFailure?'retrying':'not_attempted'};startupChanged();
      presenceObservedAt='';presenceTransition='unknown';presenceTransitionAt='';publishDiagnostics();
      let acquired=null;
      try{
        if(!await cameraAllowed())throw Error('Camera is unavailable while privacy is enabled or another camera activity is running.');
        checkWork(work);
        const clearHints=primeFaces(work);
        try{await prepareModels(work);}finally{clearHints?.()}
        checkWork(work);
        if(!await cameraAllowed())throw Error('Camera privacy or session changed.');
        acquired=await bounded(work,'camera',async signal=>{
          if(pendingCamera)await pendingCamera.catch(()=>{});checkWork(work,signal);
          const request=Promise.resolve().then(()=>{checkWork(work,signal);return navigator.mediaDevices.getUserMedia({video:{width:{ideal:640},height:{ideal:480},facingMode:{ideal:'user'}},audio:false});});
          pendingCamera=request;
          request.then(value=>{if(!activeWork(work)||signal.aborted)value.getTracks().forEach(t=>t.stop());},()=>{}).finally(()=>{if(pendingCamera===request)pendingCamera=null;});
          return request;
        });
        if(token!==generation){acquired.getTracks().forEach(t=>t.stop());return;}
        if(acquired.getTracks().length!==1||acquired.getTracks()[0].kind==='audio'||acquired.getTracks()[0].getSettings?.().displaySurface)throw Error('Invalid camera source.');
        stream=acquired;acquired=null;lastMotionVideoTime=-1;cameraIndicator(true);for(const track of stream.getTracks()){
          track.addEventListener('ended',()=>{if(token===generation)void stop('Camera disconnected.');},{once:true});
          track.addEventListener('mute',()=>{if(token===generation){clearPresence();draw([]);}});
        }video.srcObject=stream;await bounded(work,'video',()=>video.play(),10000);checkWork(work);
        const firstResult=await detectFrame();checkWork(work);
        starting=false;work.cameraStarted=true;startup={...startup,state:'ready',stage:'ready',failure:null,recovery_result:startup.last_failure?'recovered':'not_attempted'};startupChanged();
        window.dispatchEvent(new Event('vp3:agent-eyes-started'));
        // Initial Chat restore must bind before the observation is inferred.
        void scan(token,pendingCaptureBinding?null:firstResult);
      }catch(error){if(acquired)acquired.getTracks().forEach(t=>t.stop());if(token===generation){if(!error.eyesCode)markFailure(work,startupError('camera','camera_unavailable'));await stop(startupMessage(error));}}
    }
    async function enroll(){
      if(enrolling||refreshing)return;pendingEnrollment=false;if(!stream||currentRows.length!==1||observations.length!==1)return enrollmentSay('Start the camera with exactly one participant in view.');
      if(!q('[data-eyes-consent]').checked)return enrollmentSay('The participant must agree to local recognition samples.');
      let id=q('[data-eyes-profile]').value;const name=q('[data-eyes-name]').value.trim();if(!id&&!name&&currentRows[0]?.participant_id){id=String(currentRows[0].participant_id);q('[data-eyes-profile]').value=id;}if(!id&&!name)return enrollmentSay('Choose a participant or enter their name.');
      const reference=observations[0].embedding;
      if(!window.VP3EyesCore.validEmbedding(reference))return enrollmentSay('Face detected. Move into clearer light before saving photos.');
      enrolling=true;
      const token=generation,track=currentRows[0].track_id,samples=[],pictures=[],controller=new AbortController();
      const consentRevision=profiles.find(p=>String(p.id)===id)?.consentRevision;
      const current=()=>!controller.signal.aborted&&token===generation&&cameraSourceActive()
        &&q('[data-eyes-consent]').checked&&currentRows.length===1&&currentRows[0].track_id===track;
      photoEnrollment=controller;
      photoEvent('capturing','Capturing photo 1 of 3…');enrollmentSay('Capturing visual sample 1 of 3…');q('[data-eyes-enroll]').disabled=true;
      try{
        for(let i=0;i<3;i++){
          if(i)await new Promise(resolve=>setTimeout(resolve,700));
          if(!current()||!await cameraAllowed())throw Error('Enrollment stopped.');
          const result=await detectFrame(true),faces=roomFaces(result);
          if(!current())throw Error('Enrollment stopped.');
          if(faces.length!==1)throw Error('Keep one participant in view while taking photos.');
          const embedding=Array.from(faces[0].embedding||[]);
          if(!window.VP3EyesCore.validEmbedding(embedding))throw Error('A face is visible. Move into clearer light to save a recognition sample.');
          if(window.VP3EyesCore.similarity(embedding,reference)<.8||
            samples.length&&window.VP3EyesCore.similarity(embedding,samples[0])<.8)throw Error('Keep the same participant alone in view.');
          samples.push(embedding);pictures.push(portrait(faces[0],result.portraitSource));showPortraits(pictures,true);
          enrollmentSay('Visual sample '+samples.length+' of 3 captured…');photoEvent('capturing','Photo '+samples.length+' of 3 captured. Not saved yet.');
        }
        if(!current())throw Error('Enrollment stopped.');
        photoEvent('saving','Three photos captured. Saving to the local gallery…');
        const saved=await adapter.enrollEyes({id,name,embeddings:samples,portraits:pictures,portraitRefreshEnabled:q('[data-eyes-photo-refresh]').checked,
          consentRevision,isCurrent:current,signal:controller.signal});
        if(saved?.saved===false)throw Error('Photos were not saved. Please try again.');
        if(!current())return;
        showPortraits(pictures);
        const message='Three photos saved to the Agent Eyes gallery on this device.';
        enrollmentSay(message);photoEvent('saved',message);window.VP3AgentOrb?.bubble(message);
        await loadProfiles({force:true}).catch(()=>{});
        if(!current())return;
        if(saved?.id&&profiles.some(p=>String(p.id)===String(saved.id)))q('[data-eyes-profile]').value=String(saved.id);
        if(profilesVerified())savedPortraits();
        q('[data-eyes-consent]').checked=false;q('[data-eyes-name]').value='';
      }catch(error){
        if(token!==generation)return;
        savedPortraits();
        const message=String(error.message||'Photos could not be saved.');
        enrollmentSay(message);photoEvent('failed',message);window.VP3AgentOrb?.bubble(message);
      }finally{
        if(photoEnrollment===controller)photoEnrollment=null;
        enrolling=false;q('[data-eyes-enroll]').disabled=false;
      }
    }
    async function requestEnrollment(startCamera=false){if(!q('[data-eyes-consent]').checked)return enrollmentSay('The participant must agree to local recognition samples.');closeRecognitionTest();pendingEnrollment=true;if(!stream&&startCamera&&!starting)await start('enrollment');if(stream&&currentRows.length===1&&!enrolling&&!refreshing)await enroll();else if(!enrolling){const message='Authorized. Waiting for the camera and one clear participant; choose a participant or enter a name.';enrollmentSay(message);photoEvent('waiting',message);}}
    q('[data-eyes-consent]').addEventListener('change',()=>{pendingEnrollment=q('[data-eyes-consent]').checked;if(pendingEnrollment)void requestEnrollment();else photoEnrollment?.abort();});
    q('[data-eyes-profile]').addEventListener('change',()=>{closeRecognitionTest();savedPortraits();});
    q('[data-eyes-start]').addEventListener('click',()=>void start('eyes'));q('[data-eyes-stop]').addEventListener('click',()=>void stop());q('[data-eyes-close]').addEventListener('click',close);q('[data-eyes-enroll]').addEventListener('click',()=>void requestEnrollment(true));
    q('[data-eyes-forget]').addEventListener('click',async()=>{const id=q('[data-eyes-profile]').value;if(!id)return say('Choose a participant.');closeRecognitionTest();q('[data-eyes-consent]').checked=false;pendingEnrollment=false;photoEnrollment?.abort();recognitionOffer=null;window.VP3AgentOrb?.setIntroductionMode?.('');try{await adapter.forgetEyes(id);window.dispatchEvent(new CustomEvent('vp3:participant-forgotten',{detail:{id,name:profiles.find(p=>String(p.id)===id)?.name||''}}));await loadProfiles({force:true});savedPortraits();const endedAt=new Date().toISOString();core.clear().forEach(event=>log(event,endedAt,true));currentRows=[];observations=[];introduction=null;recognitionOffer=null;window.VP3AgentOrb?.setIntroductionMode?.('');draw([]);window.VP3VoiceGuard?.clear();say('Local visual samples removed.');}catch(_){say('Local samples could not be removed.');}});
    q('[data-eyes-revoke]').addEventListener('click',async()=>{
      const id=q('[data-eyes-profile]').value;if(!id||revokingVisual.has(id))return;
      closeRecognitionTest();revokingVisual.add(id);pendingEnrollment=false;photoEnrollment?.abort();q('[data-eyes-consent]').checked=false;
      keepVisibleIdentities(person=>person.introduced||person.manual||String(person.id)!==id);renderLiveParticipants();showSampleStatus();
      try{
        await adapter.revokeLocalRecognition(id,'visual');
        window.dispatchEvent(new CustomEvent('vp3:photographer-visual-revoked',{detail:{id}}));
        await loadProfiles({force:true});savedPortraits();enrollmentSay('Visual recognition turned off.');
      }catch(error){enrollmentSay(String(error.message||'Visual recognition could not be turned off.'));}
      finally{revokingVisual.delete(id);showSampleStatus();}
    });
    const hide=()=>{if(document.hidden){closeMirror();closeRecognitionTest();if(pauseHidden.checked)void stop('Camera stopped while this page is hidden.');}};document.addEventListener('visibilitychange',hide);
    const clearHidden=()=>{if(document.hidden)clearPresence();};document.addEventListener('visibilitychange',clearHidden);
    window.addEventListener('blur',clearPresence);
    window.addEventListener('vp3:chat-context-ready',settleInitialCapture);
    window.addEventListener('stonefellow:chat-context-changing',event=>{
      closeMirror();creativePhotos?.close();closeRecognitionTest();clearPresence();if(adapter.isMainChat?.()!==true)return;
      if(event.detail?.initialRestore===true&&chatRuntime()?.isInitialRestorePending?.()===true&&sameIdentity(chatIdentity(),pendingCaptureBinding)&&!pendingCaptureBinding.conversation_id)return;
      cameraStartedAt=null;
      startup={version:'eyes-startup-v1',state:'idle',stage:'off',attempt:0,failure:null,last_failure:null,recovery_result:'not_attempted'};startupScope=null;
      if(!stream&&!starting){startupChanged();return;}
      void stop('Camera stopped because the Chat context changed.');
    });
    const retry=setInterval(()=>void flush(),5000);
    window.addEventListener('pagehide',()=>{closeRecognitionTest();historyLeaving=true;clearTimeout(retryHistory);void stop();clearInterval(retry);clearTimeout(speakerTimer);window.removeEventListener('vp3:active-speaker',paintSpeaker);document.removeEventListener('visibilitychange',hide);},{once:true});
    function rejectCurrent(){cancelVisitEnrollment();if(!stream||currentRows.length!==1)return;const track=currentRows[0].track_id;const event=core.reject(track);currentRows=currentRows.map(row=>({...row,participant_id:'',display_name:'',identity_source:'unidentified'}));log(event);draw(currentRows);introduction={track,expires:Date.now()+90000};window.VP3AgentOrb?.setIntroductionMode?.('name');window.VP3AgentOrb?.bubble('Thanks for correcting me. Say “My name is” followed by your name.');}
    async function refreshProfiles(){await loadProfiles({force:true});if(!enrolling&&!refreshing)savedPortraits();}
    function acceptsPhotoReply(text){return !!recognitionOffer&&recognitionOffer.prompted&&!!stream&&!enrolling&&!savingIntroduction&&Date.now()<recognitionOffer.expires&&currentRows.length===1&&currentRows[0].track_id===recognitionOffer.track&&!!window.VP3EyesCore.visualReply(text);}
    function authorizedCamera(){const context=adapter.liveSensoryContext?.();return !starting&&!enrolling&&!refreshing&&cameraSourceActive()&&!document.hidden&&document.hasFocus()&&context&&sameChat(context,presenceCaptureBinding)?{capture_id:captureId,context:{...context},image_aspect:video.videoWidth/video.videoHeight,frame_rate:stream.getVideoTracks()[0]?.getSettings?.().frameRate||30}:null;}
    function motionSource(){return pairSession?null:authorizedCamera();}
    // The DDD pair uses the existing, authorized physical camera exclusively.
    // Stop on exit instead of silently resuming recognition in front of a guest.
    function claimPairCamera(id,event,signal){
      const source=motionSource(),work=sessionWork,motion=window.VP3AgentMotion?.diagnostics?.();
      if(motion?.state&&motion.state!=='idle')return null;
      if(!(event instanceof MouseEvent)||!event.isTrusted||event.type!=='click'||!event.currentTarget?.matches?.('[data-pair]')||
          !source||source.capture_id!==id||!id||!work||signal.aborted||mirror||recognitionTest||
          pendingEnrollment||savingIntroduction||photoEnrollment||work.controller.signal.aborted||window.VP3TVWatching?.enabled?.())return null;
      const track=stream.getVideoTracks()[0];
      const optics=()=>{
        const opt=track.getSettings?.()||{};
        return JSON.stringify([opt.deviceId,opt.facingMode,opt.zoom,opt.pan,opt.tilt,opt.resizeMode,video.videoWidth,video.videoHeight]);
      };
      const lens=optics(),lease=pairSession={};
      clearTimeout(timer);introduction=null;recognitionOffer=null;stablePhoto=null;
      window.VP3AgentOrb?.setIntroductionMode?.('');
      // End prior visits. No pair actor is added to the recognition roster.
      const endedAt=new Date().toISOString();core.clear().forEach(event=>log(event,endedAt,true));
      observations=[];currentRows=[];presenceObjectLabels=[];presenceObjectDetection=false;
      arrivedTracks.clear();savedVisits.clear();clearPresence();presenceObservedAt='';draw([]);
      if(motion?.enabled)window.VP3AgentMotion.disable('Pinch paused for Two people. Enable it again after restarting the camera.','context_changed');
      say('Local pair view · recognition and gesture controls paused.');
      const active=()=>{
        const live=authorizedCamera();
        return pairSession===lease&&!signal.aborted&&!work.controller.signal.aborted&&!window.VP3TVWatching?.enabled?.()&&
          live?.capture_id===id&&sameChat(source.context,live.context)&&
          stream.getVideoTracks()[0]===track&&optics()===lens;
      };
      function end(){if(pairSession===lease)void stop('Pair view ended. Camera is off.');}
      signal.addEventListener('abort',end,{once:true});
      // Recheck the privacy switch independently of the pose processing loop,
      // including while the consent and calibration screens are open.
      let checking=false,checked=performance.now(),approved=false;
      const guard=setInterval(async()=>{
        if(!active()||performance.now()-checked>4000){end();return;}
        if(checking)return;
        checking=true;
        try{if(!await cameraAllowed())end();else checked=performance.now();}
        catch{end();}finally{checking=false;}
      },450);
      work.controller.signal.addEventListener('abort',()=>clearInterval(guard),{once:true});
      return Object.freeze({active,
        async approve(click){
          if(!active()||!(click instanceof MouseEvent)||!click.isTrusted||click.type!=='click'||!click.currentTarget?.matches?.('[data-approve]:enabled'))return false;
          approved=await cameraAllowed()&&active();
          return approved;
        },
        frame(process){
          if(!approved||!active())return null;
          return queued(work,work.controller.signal,()=>active()&&performance.now()-checked<=4000?process(video):null);
        }
      });
    }
    // Body tracking shares the authorized camera and serialized inference queue.
    // Never issue another media request or expose coordinates in diagnostics.
    function detectBodyFrame(id,signal,process){
      if(mirror){
        if(signal.aborted||!id||poseSource(mirror.scope?.signal)?.capture_id!==id)return null;
        return process(mirror.video);
      }
      const source=motionSource(),work=sessionWork;
      if(!work||!source||source.capture_id!==id||signal.aborted)return null;
      return queued(work,work.controller.signal,()=>{
        const live=motionSource();
        if(signal.aborted||!live||live.capture_id!==id||!sameChat(source.context,live.context))return null;
        if(currentRows.length>1)return 'multiple';
        return process(video);
      });
    }
    async function detectMotionFrame(){
      const source=motionSource(),token=generation,queuedAt=performance.now();
      if(!source)return null;
      const work=sessionWork,prepared=motionPrepared&&!engineNeedsReset,loadStarted=performance.now();await prepareModels(work,true);const modelLoadMs=prepared?0:Math.max(0,performance.now()-loadStarted);
      const next=queued(work,work.controller.signal,async()=>{
        if(token!==generation||!motionSource()||!sameChat(source.context,motionSource().context))return null;
        const queueMs=Math.max(0,performance.now()-queuedAt-modelLoadMs);
        if(token!==generation||!motionSource())return null;
        const timestamp=performance.now();
        if(video.currentTime===lastMotionVideoTime)return {status:'waiting',timestamp};
        lastMotionVideoTime=video.currentTime;
        const result=await engine.detect(video,{face:{enabled:false},...HAND_CONFIG,body:{enabled:false},object:{enabled:false}});
        if(result?.error){engineNeedsReset=true;motionPrepared=false;motionModelState='failed';const error=startupError('inference','inference_failed');markFailure(work,error);throw error;}
        if(token!==generation||!motionSource())return null;
        const inferenceMs=Math.max(0,performance.now()-timestamp),timings={queue_ms:queueMs,inference_ms:inferenceMs,model_load_ms:modelLoadMs};
        if(inferenceMs>600)return {status:'stale',timestamp,timings};
        return {status:'ready',hands:result.hand||[],timestamp,width:video.videoWidth,height:video.videoHeight,participant_count:currentRows.length,timings};
      });return next;
    }
    window.addEventListener('vp3:motion-observed',()=>draw(currentRows));
    creativePhotos=window.VP3EyesCreativePhotos?.mount(q('[data-eyes-creative]'),adapter,
      ()=>profiles.find(p=>String(p.id)===q('[data-eyes-profile]').value));
    function openCreativePhoto(id){
      if(!creativePhotos||!profiles.some(p=>String(p.id)===id))return;
      open('participants');q('[data-eyes-profile]').value=id;closeRecognitionTest();savedPortraits();
      void creativePhotos.open();q('[data-creative-open]').focus();q('[data-eyes-creative]').scrollIntoView({block:'nearest'});
    }
    liveView=window.VP3EyesLiveParticipants?.mount({panelHost:q('[data-eyes-live-participants]'),adapter,
      correct:correctLiveParticipant,refreshProfiles,canAct:freshLiveFrame,openCreative:adapter.creativePhoto?openCreativePhoto:null});
    if(adapter.isMainChat?.()&&window.VP3Photographer){
      const launch=q('[data-eyes-shoot]');launch.hidden=false;
      const source=()=>{
        if(!motionSource()||recognitionTest||!freshLiveFrame()||currentRows.length!==1||observations.length!==1)return null;
        const row=currentRows[0],profile=profiles.find(p=>String(p.id)===String(row.participant_id));
        const matched=row.identity_source==='local_visual_similarity'&&profilesVerified()&&!profilesUnavailable
          &&profile?.consentRevision&&localSamples(profile)&&!revokingVisual.has(String(profile.id));
        return {video,visit:'visit:'+captureId+':'+row.track_id,subject:matched?'profile:'+profile.id+':'+profile.consentRevision:'visit:'+captureId+':'+row.track_id};
      };
      async function snapshot(expected){
        const anchor=observations[0]?.embedding;
        if(!anchor||!await cameraAllowed()||source()?.visit!==expected.visit)throw Error('Camera or participant changed.');
        const frame=await detectFrame(true), faces=roomFaces(frame), current=source();
        const bytes=Array.from(faces[0]?.embedding||[]);
        if(!current||current.visit!==expected.visit||current.subject!==expected.subject||frame.face?.length!==1||faces.length!==1
            ||!window.VP3EyesCore.validEmbedding(bytes)||window.VP3EyesCore.similarity(bytes,anchor)<.8)
          throw Error('Keep the same person clearly in view and try again.');
        return frame.portraitSource;
      }
      window.VP3EyesShoot=window.VP3Photographer.mount({adapter,source,snapshot,start,stop,preview:()=>stream,active:()=>!!stream||starting,
        launch,closeEyes:close});
    }
    // No video, observations or scores are returned to Chat, voice or other clients.
    const presentation=Object.freeze({
      mic(...args){mirror?.face?.mic(...args)},
      turn(...args){mirror?.face?.turn(...args)},
      cancel(){mirror?.face?.cancel()},
      start(data){
        const run=mirror?.face?.start(data);
        return {chunk:(...args)=>run?.chunk(...args),boundary:()=>run?.boundary(),stop:ok=>run?.stop(ok)};
      }
    });
    window.VP3AgentEyes={presentation,openMirror,isLocalPreview:()=>!!mirror,isPoseCamera:scope=>!!mirror?.pose&&mirror.scope.signal===scope,poseSource,motionSource,detectMotionFrame,detectBodyFrame,claimPairCamera,acceptsPhotoReply,start,rejectCurrent,refreshProfiles,diagnostics,open,openGallery,toggle:()=>panel.hidden?open('participants',true):close(),stop,hear,expectingIntroduction:()=>!!stream&&!!introduction&&Date.now()<introduction.expires&&currentRows.length===1&&currentRows[0].track_id===introduction.track,isActive:()=>!!stream};
  }
  if(document.readyState==='loading')document.addEventListener('DOMContentLoaded',()=>void boot(),{once:true});else void boot();
})();
