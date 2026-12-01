/* Participant recognition stays local; TV Watching separately opts into screen crops. */
(() => {
  'use strict';
  const RUNTIME_VERSION='3.3.6',RUNTIME_URL='https://cdn.jsdelivr.net/npm/@vladmandic/human@3.3.6/dist/human.esm.js';
  const MODEL_BASE='https://cdn.jsdelivr.net/npm/@vladmandic/human@3.3.6/models/';
  const MODEL_ASSETS={participant_models:[['blazeface','blazeface.json'],['facemesh','facemesh.json'],['faceres','faceres.json']],hand_models:[['handtrack','handtrack.json'],['handskeleton','handlandmark-lite.json']]};
  const FACE_CONFIG={backend:'webgl',debug:false,modelBasePath:MODEL_BASE,face:{enabled:true,detector:{enabled:true,modelPath:'blazeface.json',maxDetected:8,minConfidence:.65},mesh:{enabled:true,modelPath:'facemesh.json'},description:{enabled:true,modelPath:'faceres.json'},iris:{enabled:false},emotion:{enabled:false},antispoof:{enabled:false},liveness:{enabled:false}},body:{enabled:false},hand:{enabled:false},object:{enabled:false},gesture:{enabled:false},segmentation:{enabled:false}};
  const HAND_CONFIG={hand:{enabled:true,landmarks:true,maxDetected:2,minConfidence:.65,skipFrames:0,skipTime:0,detector:{modelPath:'handtrack.json'},skeleton:{modelPath:'handlandmark-lite.json'}}};
  const stageLabels={runtime:'Loading camera software…',backend:'Preparing camera processing…',participant_models:'Loading participant recognition models…',camera:'Waiting for camera permission…',video:'Starting camera preview…',inference:'Checking camera processing…',hand_models:'Loading hand controls…',ready:'Camera processing is ready.'};
  function startupError(stage,code,asset=null,status=null){return Object.assign(new Error(code),{eyesStage:stage,eyesCode:code,asset,status});}
  function startupMessage(error){
    if(error.eyesCode==='cancelled')return 'Camera startup stopped.';
    if(error.eyesCode==='camera_denied')return 'Camera permission was denied. Allow camera access in this browser, then retry.';
    if(error.eyesCode==='camera_not_found')return 'No camera was found. Connect a camera, then retry.';
    if(error.eyesCode==='camera_busy')return 'The camera is busy. Close another camera activity, then retry.';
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
    let generation=0,stream=null,engine=null,timer=0,profiles=[],observations=[],currentRows=[],starting=false,enrolling=false,pendingEnrollment=false,pending=[],flushing=false,profileVersion=0,profileSignature='',introduction=null,savingIntroduction=false,recognitionOffer=null,refreshing=false,stablePhoto=null;const photoRetry=new Map();
    let presenceSequence=0,presenceBinding=null,presenceCaptureBinding=null,pendingCaptureBinding=null,captureId='',presenceObservedAt='',presenceTransition='unknown',presenceTransitionAt='',presenceObjectLabels=[],presenceObjectDetection=false;
    let greetingRevision=0,previousDiagnostics='',latestProfileLoad=null,motionModelState='unloaded';
    let HumanClass=null,runtimeAttempts=0,sessionWork=null,engineNeedsReset=false,backendReady=false,faceReady=false,pendingCamera=null,freshModels=false;
    let startup={version:'eyes-startup-v1',state:'idle',stage:'off',attempt:0,failure:null,last_failure:null,recovery_result:'not_attempted'},startupScope=null;
    const arrivedTracks=new Set(),savedVisits=new Map();
    const panel=document.createElement('section');panel.className='vp3-eyes-panel';panel.hidden=true;panel.setAttribute('aria-label','Agent Eyes');
    panel.innerHTML='<header><strong>Agent Eyes</strong><button type="button" data-eyes-close aria-label="Close Agent Eyes">×</button></header><div class="vp3-eyes-content"><p data-eyes-status role="status">Camera is off.</p><div class="vp3-eyes-actions"><button type="button" data-eyes-start>Start camera</button><button type="button" data-eyes-stop disabled>Stop camera</button></div><div class="vp3-eyes-camera"><video muted playsinline></video><div class="vp3-eyes-boxes"></div></div><p data-eyes-people>No participants in view.</p><label><input type="checkbox" data-eyes-pause-hidden checked> Pause camera when this page is hidden</label><label><input type="checkbox" data-eyes-greetings checked> Greet arrivals automatically</label><details><summary>Introduce / recognize a participant</summary><p>A tracking ID is temporary. A local visual match is provisional and grants no account access.</p><label>Existing participant<select data-eyes-profile aria-label="Existing participant"></select></label><label>Or introduce someone<input type="text" data-eyes-name maxlength="120" placeholder="Participant name"></label><label><input type="checkbox" data-eyes-consent> This participant agrees to save local visual samples for recognition.</label><label><input type="checkbox" data-eyes-photo-refresh checked> Refresh saved photos weekly while this participant is clearly recognized</label><div class="vp3-eyes-actions"><button type="button" data-eyes-enroll>Take and save three photos</button><button type="button" data-eyes-forget>Forget local samples</button></div></details><details><summary>Recent Agent Eyes activity</summary><ol data-eyes-history></ol></details><p>Participant frames and visual samples stay in this browser. TV Watching has separate controls for cropped-screen sharing and account history.</p></div>';
    document.body.append(panel);const q=s=>panel.querySelector(s),video=q('video'),status=q('[data-eyes-status]');
    const startupStatus=document.createElement('p');startupStatus.dataset.eyesStartupStatus='';startupStatus.setAttribute('role','status');startupStatus.hidden=true;status.after(startupStatus);
    function startupChanged(){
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
      const controller=new AbortController();let timer,abort;
      const cancelled=new Promise((_,reject)=>{abort=()=>{controller.abort();reject(startupError(stage,'cancelled'));};work.controller.signal.addEventListener('abort',abort,{once:true});});
      const expired=new Promise((_,reject)=>{timer=setTimeout(()=>{controller.abort();reject(startupError(stage,'stage_timeout'));},timeout);});
      try{const result=await Promise.race([Promise.resolve().then(()=>operation(controller.signal)),cancelled,expired]);checkWork(work,controller.signal);return result;}
      catch(error){const safe=error?.eyesCode?error:startupError(stage,stage==='runtime'?'runtime_unavailable':stage==='backend'?'backend_unavailable':stage==='camera'?(error?.name==='NotAllowedError'?'camera_denied':error?.name==='NotFoundError'?'camera_not_found':error?.name==='NotReadableError'?'camera_busy':'camera_unavailable'):stage==='video'?'camera_unavailable':stage==='inference'?'inference_failed':'model_unavailable',stage==='runtime'?'human.esm.js':null);if(stage==='inference'&&safe.eyesCode!=='cancelled')engineNeedsReset=true;markFailure(work,safe);throw safe;}
      finally{clearTimeout(timer);work.controller.signal.removeEventListener('abort',abort);}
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
      return {...startup,failure:startup.failure?{...startup.failure}:null,last_failure:startup.last_failure?{...startup.last_failure}:null,runtime_version:RUNTIME_VERSION,participant_models:faceReady?'ready':'unavailable',hand_models:motionModelState,cache_mode:freshModels?'fresh_network':'browser_cache'};
    }
    const speakerStatus=document.createElement('p');speakerStatus.dataset.eyesSpeaker='';speakerStatus.setAttribute('role','status');q('.vp3-eyes-camera').after(speakerStatus);
    const legend=document.createElement('p');legend.textContent='Blue: tracked participant. Green: recent voice match (up to 3 seconds).';speakerStatus.after(legend);
    let speakerTimer=0;const boxNodes=new Map();
    function paintSpeaker(){
      clearTimeout(speakerTimer);const speaker=window.VP3ParticipantContinuity?.activeSpeaker?.(),track=window.VP3EyesCore.speakerTrack(currentRows,speaker);
      for(const row of currentRows){const node=boxNodes.get(row.track_id);if(!node)continue;const active=row.track_id===track;node.classList.toggle('vp3-eyes-speaker',active);node.dataset.speaker=String(active);node.querySelector('span').textContent=(row.display_name?`${row.display_name} · provisional`:`Participant ${row.track_id.slice(-5)}`)+(active?' · voice match':'');}
      const row=currentRows.find(r=>r.track_id===track);speakerStatus.textContent=row?`Recent speaker: ${row.display_name} · provisional.`:'No current speaker match.';
      if(track)speakerTimer=setTimeout(paintSpeaker,Math.max(1,speaker.expires_at-Date.now()));
    }
    window.addEventListener('vp3:active-speaker',paintSpeaker);
    const movement=document.createElement('div');movement.innerHTML='<label><input type="checkbox" data-eyes-follow checked> Follow participant movement</label><label><input type="checkbox" data-eyes-mirror checked> Mirror camera movement</label>';q('[data-eyes-greetings]').closest('label').after(movement);
    for(const key of ['follow','mirror']){const input=q(`[data-eyes-${key}]`),pref=`vp3:eyes:${key}:${adapter.ownerKey}`;try{input.checked=localStorage.getItem(pref)!=='off';}catch(_){}input.addEventListener('change',()=>{try{localStorage.setItem(pref,input.checked?'on':'off');}catch(_){}draw(currentRows);});}
    const pauseHidden=q('[data-eyes-pause-hidden]'),pauseKey=`vp3:eyes:pause-hidden:${adapter.ownerKey}`;
    try{pauseHidden.checked=localStorage.getItem(pauseKey)!=='off';}catch(_){}
    const cameraAllowed=()=>adapter.cameraAllowed({allowHidden:!pauseHidden.checked});
    pauseHidden.addEventListener('change',()=>{try{localStorage.setItem(pauseKey,pauseHidden.checked?'on':'off');}catch(_){}if(pauseHidden.checked&&document.hidden)void stop('Camera stopped while this page is hidden.');});
    const say=text=>{status.textContent=String(text);};
    const history=q('[data-eyes-history]');
    const portraits=document.createElement('div');portraits.className='vp3-eyes-portraits';portraits.setAttribute('aria-label','Participant photo gallery');q('[data-eyes-enroll]').closest('.vp3-eyes-actions').after(portraits);
    const enrollmentStatus=document.createElement('p');enrollmentStatus.dataset.eyesEnrollmentStatus='';enrollmentStatus.setAttribute('role','status');portraits.after(enrollmentStatus);const photoStatus=document.createElement('p');photoStatus.dataset.eyesPhotoStatus='';photoStatus.setAttribute('role','status');portraits.before(photoStatus);const enrollmentSay=text=>{enrollmentStatus.textContent=String(text);say(text);};
    const sampleStatus=document.createElement('p');sampleStatus.dataset.eyesSampleStatus='';q('[data-eyes-profile]').closest('label').after(sampleStatus);
    const localSamples=profile=>profile?.recognitionEnabled!==false&&(profile?.embeddings?.length||0)>=3;
    const photoEvent=(state,message)=>window.dispatchEvent(new CustomEvent('vp3:participant-photo-state',{detail:{state,message}}));
    function showPortraits(rows=[],preview=false){portraits.replaceChildren();const saved=window.VP3EyesCore.cleanPortraits(rows);for(const [i,row] of saved.entries()){const figure=document.createElement('figure'),img=document.createElement('img'),caption=document.createElement('figcaption');img.src=row.image;img.alt=`${preview?'Captured':'Saved'} participant photo ${i+1}`;img.width=80;img.height=80;caption.textContent=new Date(row.captured_at).toLocaleString();figure.append(img,caption);portraits.append(figure);}photoStatus.textContent=preview?`${saved.length} of 3 photos captured · Not saved yet` :saved.length?`${saved.length} saved photo${saved.length===1?'':'s'} · Last updated ${new Date(saved.at(-1).captured_at).toLocaleString()}`:'No saved photos on this device.';}
    function savedPortraits(){const p=profiles.find(p=>String(p.id)===q('[data-eyes-profile]').value);showPortraits(p?.portraits||[]);q('[data-eyes-photo-refresh]').checked=p?p.portraitRefreshEnabled===true:true;showSampleStatus();}
    function showSampleStatus(){
      const profile=profiles.find(p=>String(p.id)===q('[data-eyes-profile]').value);
      let message='No visual recognition samples available in this browser.';
      if(profile?.recognitionEnabled===false)message='Visual recognition consent is off.';
      else if(localSamples(profile))message='This browser has visual recognition samples for this profile.';
      else if(profile)message='This saved profile has no usable visual recognition samples in this browser.';
      else if(profiles.some(localSamples))message='Choose a participant to check their local recognition samples.';
      if(sampleStatus.textContent!==message)sampleStatus.textContent=message;
    }
    function portrait(face,source=video){const widthPx=source.videoWidth||source.width,heightPx=source.videoHeight||source.height;const [x,y,w,h]=face.box||[];if(!widthPx||!heightPx||![x,y,w,h].every(Number.isFinite)||w<64||h<64||x<0||y<0||x+w>widthPx||y+h>heightPx)throw Error('Wait for a clear camera frame before saving samples.');const left=Math.max(0,x-w*.2),top=Math.max(0,y-h*.2),width=Math.min(widthPx-left,w*1.4),height=Math.min(heightPx-top,h*1.4);const canvas=document.createElement('canvas');canvas.width=canvas.height=160;canvas.getContext('2d').drawImage(source,left,top,width,height,0,0,160,160);const image=canvas.toDataURL('image/jpeg',.72);if(image.length>65536)throw Error('Visual portrait exceeded its local size limit.');return {image,captured_at:new Date().toISOString()};}

    const greetingKey=`vp3:eyes:greetings:${adapter.ownerKey}`;
    try{q('[data-eyes-greetings]').checked=localStorage.getItem(greetingKey)!=='off';}catch(_){}
    if(adapter.isMainChat?.())q('[data-eyes-greetings]').closest('label').lastChild.textContent=' Let the Agent consider greeting arrivals';
    const contextUse=document.createElement('p');contextUse.textContent='While the camera is on in the active Chat, the Agent may use provisional arrivals, participant counts and already available local object labels as temporary context. Camera frames and recognition samples stay in this browser.';q('[data-eyes-greetings]').closest('label').after(contextUse);
    const greetingAllowed=()=>q('[data-eyes-greetings]').checked;
    q('[data-eyes-greetings]').addEventListener('change',()=>{greetingRevision++;try{localStorage.setItem(greetingKey,greetingAllowed()?'on':'off');}catch(_){}draw(currentRows);});
    for(const selector of ['[data-eyes-profile]','[data-eyes-name]'])q(selector).addEventListener('input',()=>{q('[data-eyes-consent]').checked=false;pendingEnrollment=false;recognitionOffer=null;window.VP3AgentOrb?.setIntroductionMode?.('');savedPortraits();});
    q('[data-eyes-photo-refresh]').addEventListener('change',async()=>{const id=q('[data-eyes-profile]').value,p=profiles.find(p=>String(p.id)===id),enabled=q('[data-eyes-photo-refresh]').checked;if(!p?.embeddings?.length)return;try{await adapter.setEyesPhotoRefresh({id,enabled,isCurrent:()=>q('[data-eyes-profile]').value===id});await loadProfiles();enrollmentSay(enabled?'Weekly photo refresh enabled for this participant.':'Automatic photo refresh disabled.');}catch(error){savedPortraits();enrollmentSay(String(error.message||'Photo preference could not be saved.'));}});
    function cameraIndicator(active){const root=document.querySelector('.vp3-orb-root');if(root)root.dataset.eyesActive=String(active);const button=document.querySelector('[data-orb-eyes]');if(button){button.textContent=active?'Eyes on':'Eyes';button.setAttribute('aria-pressed',String(active));}}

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
      return {state,chat_linked:!!presenceBinding,waiting_for_chat:!!pendingCaptureBinding,owner_user_id:binding?.owner_user_id||0,agent_id:binding?.agent_id??0,conversation_id:binding?.conversation_id||0,capture_generation:generation,motion_model:motionModelState,startup:startupSnapshot()};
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
    async function flush(){
      if(flushing||!pending.length)return;flushing=true;
      try{
        while(pending.length){
          const entry=pending[0],{body,revision}=entry;
          const observedAt=window.VP3LiveContext?.serverObservationTime?.(body.observed_at)||body.observed_at;
          const receipt=await adapter.recordEyes({...body,observed_at:observedAt});
          if(pending[0]===entry)pending.shift();
          acceptVisit(body,receipt?.visit,revision);
        }
      }
      catch(_){say('Camera status is local. Brain history could not be saved; it will retry.');}
      finally{flushing=false;}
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
        pending.push({body,revision:greetingRevision});
      }
      if(pending.length>100){pending.shift();say('Some earlier events could not be saved.');}
      const item=document.createElement('li');item.textContent=`${new Date().toLocaleTimeString()} · ${event.event_type.replaceAll('_',' ')} · ${event.display_name||'Unidentified participant'}`;history.prepend(item);while(history.children.length>40)history.lastChild.remove();void flush();
    }
    function loadProfiles(){
      const token=++profileVersion;
      latestProfileLoad=adapter.loadEyesProfiles().then(rows=>{
        if(token!==profileVersion)return latestProfileLoad;
        profiles=rows;
        const signature=JSON.stringify(rows.map(p=>[String(p.id),p.name]));
        if(signature!==profileSignature){
          profileSignature=signature;const select=q('[data-eyes-profile]'),selected=select.value;
          select.replaceChildren(new Option('Choose participant',''),...profiles.map(profile=>new Option(profile.name,String(profile.id))));
          select.value=selected;
        }
        showSampleStatus();
      });
      return latestProfileLoad;
    }
    function clearPresence(){
      if(!presenceBinding)return;
      const context=presenceBinding;presenceBinding=null;presenceObservedAt='';
      window.dispatchEvent(new CustomEvent('vp3:participant-presence',{detail:{active:false,context_allowed:false,rows:[],context,observed_at:new Date().toISOString(),sequence:++presenceSequence,greetings_allowed:greetingAllowed(),last_event:'unknown'}}));
      publishDiagnostics();
    }
    const cameraSourceActive=()=>!!stream&&(stream.getVideoTracks?.()||stream.getTracks?.()||[])
      .some(track=>track.readyState==='live'&&track.enabled!==false&&track.muted!==true);
    function draw(rows,observedAt=''){
      if(observedAt)presenceObservedAt=observedAt;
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
      window.dispatchEvent(new CustomEvent('vp3:participant-presence',{detail:{active,context_allowed:active&&!!context,rows:visibleRows,context,observed_at:presenceObservedAt,sequence:++presenceSequence,capture_generation:generation,greetings_allowed:greetingAllowed(),last_event:presenceTransition,last_event_at:presenceTransitionAt,object_detection_active:active&&presenceObjectDetection,object_labels:active?presenceObjectLabels:[],motion:active?window.VP3AgentMotion?.observation?.()||null:null}}));
      const mirrored=q('[data-eyes-mirror]').checked;video.style.transform=mirrored?'scaleX(-1)':'';
      window.VP3AgentOrb?.follow?.(q('[data-eyes-follow]').checked?rows:[],{mirrored});
      for(const [id,node] of boxNodes)if(!rows.some(r=>r.track_id===id)){node.remove();boxNodes.delete(id);}
      for(const row of rows){let b=boxNodes.get(row.track_id);if(!b){b=document.createElement('div');b.className='vp3-eyes-box';b.dataset.trackId=row.track_id;b.append(document.createElement('span'));boxNodes.set(row.track_id,b);q('.vp3-eyes-boxes').append(b);}const [x,y,w,h]=row.box;b.style.cssText=`left:${(mirrored?1-x-w:x)*100}%;top:${y*100}%;width:${w*100}%;height:${h*100}%`;b.dataset.tracking=row.tracking_state||'tracked';}
      paintSpeaker();
      q('[data-eyes-people]').textContent=rows.length?rows.map(r=>r.display_name?`${r.display_name} (provisional)`:`Participant ${r.track_id.slice(-5)} · unidentified`).join(' · '):'No participants in view.';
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
      const name=window.VP3EyesCore.introductionName(text,true);if(!name)return false;
      const token=generation,track=introduction.track;const current=()=>token===generation&&!!stream&&currentRows.length===1&&currentRows[0].track_id===track;
      savingIntroduction=true;
      try{
        const profile=await adapter.introduceEyes({name,isCurrent:current});if(!current())return false;
        await loadProfiles();if(!current())return false;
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
    async function stop(reason='Camera is off.'){
      sessionWork?.controller.abort();
      if(startup.state==='loading')startup={...startup,state:'cancelled',failure:null,recovery_result:startup.recovery_result==='retrying'?'cancelled':startup.recovery_result};
      else if(startup.state==='ready')startup={...startup,state:'idle',stage:'off'};
      void window.VP3TVWatching?.stop();
      window.dispatchEvent(new Event('vp3:agent-eyes-stopped'));
      introduction=null;recognitionOffer=null;window.VP3AgentOrb?.setIntroductionMode?.('');
      generation++;starting=false;pendingEnrollment=false;stablePhoto=null;cameraIndicator(false);q('[data-eyes-consent]').checked=false;clearTimeout(timer);timer=0;
      if(stream){stream.getTracks().forEach(t=>t.stop());stream=null;}video.srcObject=null;observations=[];currentRows=[];presenceObjectLabels=[];presenceObjectDetection=false;
      const endedAt=new Date().toISOString();core.clear().forEach(event=>log(event,endedAt,true));
      presenceCaptureBinding=null;pendingCaptureBinding=null;captureId='';arrivedTracks.clear();savedVisits.clear();draw([]);savedPortraits();say(reason);q('[data-eyes-start]').disabled=false;q('[data-eyes-stop]').disabled=true;startupChanged();
    }
    let detection=Promise.resolve(),motionPrepared=false,lastMotionVideoTime=-1;
    function detectFrame(snapshot=false){const work=sessionWork;return bounded(work,'inference',signal=>queued(work,signal,()=>detectOneFrame(snapshot)),15000,starting);}
    async function detectOneFrame(snapshot=false){
      if(!faceReady)throw startupError('participant_models','model_unavailable');
      let source=video;
      if(snapshot){source=document.createElement('canvas');source.width=video.videoWidth;source.height=video.videoHeight;if(!source.width||!source.height)throw Error('Wait for a clear camera frame.');source.getContext('2d').drawImage(video,0,0);}
      const tv=window.VP3TVWatching,enabled=tv?.needsDetection()===true;let result;
      try{result=await engine.detect(source,{face:{enabled:true},hand:{enabled:false},object:{enabled}});if(enabled&&result?.error)throw startupError('inference','inference_failed');}catch(error){if(!enabled)throw error;tv.detectorFailed();result=await engine.detect(source,{face:{enabled:true},hand:{enabled:false},object:{enabled:false}});}
      if(result?.error){engineNeedsReset=true;faceReady=false;throw startupError('inference','inference_failed');}
      return snapshot?{...result,portraitSource:source}:result;
    }
    function roomFaces(result){const tv=window.VP3TVWatching,boxes=tv?.screenBoxes(result.object,video.videoWidth,video.videoHeight)||[];return (result.face||[]).filter(face=>!tv?.faceOnScreen(face,boxes,video.videoWidth,video.videoHeight));}
    async function scan(token,firstResult=null){
      if(token!==generation||!stream)return;
      let failureMessage='Camera privacy settings could not be checked.';
      try{
        if(!cameraSourceActive()){clearPresence();draw(currentRows);timer=setTimeout(()=>void scan(token),900);return;}
        settleInitialCapture();if(token!==generation||!stream)return;
        const liveContext=adapter.liveSensoryContext?.(),expectedChat=presenceCaptureBinding||pendingCaptureBinding;
        if(expectedChat&&(!sameIdentity(chatIdentity(),expectedChat)||(liveContext&&expectedChat.conversation_id&&!sameChat(liveContext,expectedChat))))return void stop('Camera stopped because the Chat context changed.');
        if(!await cameraAllowed())return void stop('Camera stopped by privacy or session settings.');
        if(token!==generation||!stream)return;
        if(enrolling||refreshing){timer=setTimeout(()=>void scan(token),900);return;}
        bindRestoredChat(liveContext&&sameChat(liveContext,adapter.liveSensoryContext?.())?liveContext:null);
        failureMessage='The local face detector could not process the camera frame.';
        const observedAt=new Date().toISOString(),result=firstResult||await detectFrame();if(token!==generation||!stream)return;if(enrolling||refreshing){timer=setTimeout(()=>void scan(token),900);return;}
        // Check the current roster after inference before using any local samples.
        failureMessage='Participant profiles or local samples could not be checked.';
        await loadProfiles();if(token!==generation||!stream)return;
        failureMessage='Camera privacy settings could not be checked.';
        if(!await cameraAllowed())return void stop('Camera stopped by privacy settings.');
        if(token!==generation||!stream)return;
        if(!cameraSourceActive()){clearPresence();timer=setTimeout(()=>void scan(token),900);return;}
        failureMessage='Participant observations could not be processed.';
        observations=roomFaces(result).slice(0,8).map(f=>({box:[f.box[0]/video.videoWidth,f.box[1]/video.videoHeight,f.box[2]/video.videoWidth,f.box[3]/video.videoHeight],embedding:f.embedding?Array.from(f.embedding):null}));
        presenceObjectDetection=window.VP3TVWatching?.needsDetection()===true;
        presenceObjectLabels=presenceObjectDetection?[...new Set((Array.isArray(result.object)?result.object:[])
          .filter(item=>typeof item?.label==='string'&&/^[a-z][a-z0-9 _-]{0,63}$/i.test(item.label)&&Number.isFinite(item.score)&&item.score>=.5)
          .map(item=>item.label.toLowerCase()))].sort().slice(0,8):[];
        window.VP3TVWatching?.observe(result.object,video,()=>token===generation&&!!stream&&!document.hidden);
        const update=core.update(observations,profiles);currentRows=update.rows;
        for(const row of currentRows){const visit=savedVisits.get(row.track_id);if(visit&&(row.identity_source!=='local_visual_similarity'||row.participant_id!==visit.participant_id))savedVisits.delete(row.track_id);}
        update.events.forEach(event=>log(event,observedAt));draw(update.rows,observedAt);if(pendingEnrollment&&q('[data-eyes-consent]').checked&&currentRows.length===1)void enroll();
        if(adapter.isMainChat?.()===true&&!introduction&&currentRows.length===1&&!currentRows[0].participant_id
          &&update.events.some(event=>event.event_type==='arrival'&&event.track_id===currentRows[0].track_id)){
          // An explicit self-introduction can still use the consented local flow;
          // being eligible does not speak, create a profile or grant recognition.
          introduction={track:currentRows[0].track_id,expires:Date.now()+90000};
        }
        if(introduction&&(currentRows.length!==1||currentRows[0].track_id!==introduction.track||currentRows[0].participant_id)){introduction=null;window.VP3AgentOrb?.setIntroductionMode?.('');}
        if(recognitionOffer&&(Date.now()>recognitionOffer.expires||currentRows.length!==1||currentRows[0].track_id!==recognitionOffer.track)){recognitionOffer=null;window.VP3AgentOrb?.setIntroductionMode?.('');}
        if(recognitionOffer&&!recognitionOffer.spoken&&!document.hidden&&!adapter.busy()){
          const offer=recognitionOffer;offer.spoken=true;window.VP3AgentOrb?.setIntroductionMode?.('visual-consent');window.VP3AgentOrb?.bubble(offer.message);
          void Promise.resolve(adapter.greet(offer.message,()=>recognitionOffer===offer&&token===generation&&!!stream)).catch(()=>{});
        }
        if(!enrolling&&!savingIntroduction&&!recognitionOffer)void refreshPhoto(token,result);
        // Owner Chat's one model-driven engagement loop decides if/how to greet.
        // Standalone surfaces retain their existing local introduction flow.
        const greeting=adapter.isMainChat?.()!==true&&q('[data-eyes-greetings]').checked&&!document.hidden&&!enrolling&&!adapter.busy()?core.greeting():null;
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
      }catch(error){if(token===generation){if(error.eyesStage==='inference')engineNeedsReset=true;return void stop(error.eyesCode?startupMessage(error):`Agent Eyes stopped. ${failureMessage}`);}}
      if(token===generation&&stream)timer=setTimeout(()=>void scan(token),900);
    }
    async function refreshPhoto(token,result){
      const row=currentRows.length===1?currentRows[0]:null,p=profiles.find(p=>String(p.id)===row?.participant_id),face=roomFaces(result)[0];
      if(!row||row.identity_source!=='local_visual_similarity'||roomFaces(result).length!==1||document.hidden||!window.VP3EyesCore.portraitDue(p)||!window.VP3EyesCore.refreshMatch(Array.from(face?.embedding||[]),profiles,p.id)){stablePhoto=null;return;}
      if(stablePhoto?.track!==row.track_id||stablePhoto?.id!==p.id){stablePhoto={track:row.track_id,id:p.id,since:Date.now()};return;}
      if(refreshing||Date.now()-stablePhoto.since<3000||Date.now()-(photoRetry.get(p.id)||0)<60000)return;
      refreshing=true;photoRetry.set(p.id,Date.now());photoEvent('capturing','Capturing a weekly photo refresh…');
      let terminal=false;const finish=(state,message)=>{terminal=true;photoEvent(state,message);};
      const current=()=>token===generation&&!!stream&&!document.hidden&&!enrolling&&currentRows.length===1&&currentRows[0].track_id===row.track_id&&currentRows[0].participant_id===p.id&&currentRows[0].identity_source==='local_visual_similarity';
      try{
        if(!await cameraAllowed()||!current())return;
        const fresh=await detectFrame(true),faces=roomFaces(fresh);if(!current()||faces.length!==1||!window.VP3EyesCore.refreshMatch(Array.from(faces[0].embedding||[]),profiles,p.id))return;
        const picture=portrait(faces[0],fresh.portraitSource);const saved=await adapter.refreshEyesPortrait({id:p.id,portrait:picture,isCurrent:current});if(!current())return;
        if(saved?.saved){finish('saved','A refreshed photo was saved to the gallery on this device.');await loadProfiles();if(!current())return;if(!q('[data-eyes-profile]').value)q('[data-eyes-profile]').value=p.id;if(q('[data-eyes-profile]').value===p.id)savedPortraits();enrollmentSay(`Updated ${p.name}’s saved photo. Next automatic refresh is in a week.`);}else finish('deferred','Photo refresh deferred. No new photo was saved.');
      }catch(error){if(current()){finish('failed',String(error.message||'Photo could not be saved. Will retry later.'));enrollmentSay(String(error.message||'Photo could not be saved. Will retry later.'));}}
      finally{refreshing=false;if(!terminal&&!document.hidden)finish('deferred','Photo refresh stopped before confirmation. Check the gallery before retrying.');}
    }
    async function start(){
      if(starting||stream)return;if(document.hidden)return;
      starting=true;const token=++generation;q('[data-eyes-start]').disabled=true;q('[data-eyes-stop]').disabled=false;
      captureId=crypto.randomUUID();presenceCaptureBinding=adapter.liveSensoryContext?.()||null;
      pendingCaptureBinding=!presenceCaptureBinding&&adapter.isMainChat?.()===true&&chatRuntime()?.isInitialRestorePending?.()===true?chatIdentity():null;
      startupScope=presenceCaptureBinding?{...presenceCaptureBinding}:chatIdentity();
      const work={token,identity:chatIdentity(),conversation:presenceCaptureBinding?.conversation_id||0,controller:new AbortController(),cameraStarted:false};sessionWork=work;
      const lastFailure=startup.last_failure||startup.failure||null;
      startup={version:'eyes-startup-v1',state:'loading',stage:'runtime',attempt:startup.attempt+1,failure:null,last_failure:lastFailure,recovery_result:lastFailure?'retrying':'not_attempted'};startupChanged();
      presenceObservedAt='';presenceTransition='unknown';presenceTransitionAt='';publishDiagnostics();
      let acquired=null;
      try{
        if(!await cameraAllowed())throw Error('Camera is unavailable while privacy is enabled or another camera activity is running.');
        await prepareModels(work);checkWork(work);
        if(!await cameraAllowed())throw Error('Camera privacy or session changed.');
        acquired=await bounded(work,'camera',async signal=>{
          if(pendingCamera)await pendingCamera.catch(()=>{});checkWork(work,signal);
          const request=Promise.resolve().then(()=>{checkWork(work,signal);return navigator.mediaDevices.getUserMedia({video:{width:{ideal:640},height:{ideal:480},facingMode:{ideal:'user'}},audio:false});});
          pendingCamera=request;
          request.then(value=>{if(!activeWork(work)||signal.aborted)value.getTracks().forEach(t=>t.stop());},()=>{}).finally(()=>{if(pendingCamera===request)pendingCamera=null;});
          return request;
        });
        if(token!==generation){acquired.getTracks().forEach(t=>t.stop());return;}
        stream=acquired;acquired=null;lastMotionVideoTime=-1;cameraIndicator(true);for(const track of stream.getTracks()){
          track.addEventListener('ended',()=>{if(token===generation)void stop('Camera disconnected.');},{once:true});
          track.addEventListener('mute',()=>{if(token===generation)clearPresence();});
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
      enrolling=true;const token=generation,track=currentRows[0].track_id,reference=observations[0].embedding,samples=[],pictures=[];photoEvent('capturing','Capturing photo 1 of 3…');enrollmentSay('Capturing visual sample 1 of 3…');q('[data-eyes-enroll]').disabled=true;
      try{
        for(let i=0;i<3;i++){
          if(i)await new Promise(resolve=>setTimeout(resolve,700));
          if(token!==generation||!stream||!q('[data-eyes-consent]').checked||!await cameraAllowed())throw Error('Enrollment stopped.');
          const result=await detectFrame(true);
          if(token!==generation||!stream||!q('[data-eyes-consent]').checked||roomFaces(result).length!==1||currentRows[0]?.track_id!==track||currentRows.length!==1)throw Error('Keep the same participant alone in view.');
          const embedding=Array.from(roomFaces(result)[0].embedding||[]);if(window.VP3EyesCore.similarity(embedding,reference)<.8)throw Error('Keep the same participant alone in view.');if(window.VP3EyesCore.similarity(embedding,embedding)<.99)throw Error('Visual sample unavailable.');if(samples.length&&window.VP3EyesCore.similarity(embedding,samples[0])<.8)throw Error('Keep the same participant alone in view.');samples.push(embedding);pictures.push(portrait(roomFaces(result)[0],result.portraitSource));showPortraits(pictures,true);enrollmentSay(`Visual sample ${samples.length} of 3 captured…`);photoEvent('capturing',`Photo ${samples.length} of 3 captured. Not saved yet.`);
        }
        if(token!==generation||!q('[data-eyes-consent]').checked)throw Error('Enrollment stopped.');
        photoEvent('saving','Three photos captured. Saving to the local gallery…');
        const saved=await adapter.enrollEyes({id,name,embeddings:samples,portraits:pictures,portraitRefreshEnabled:q('[data-eyes-photo-refresh]').checked,isCurrent:()=>token===generation&&!!stream&&q('[data-eyes-consent]').checked&&currentRows.length===1&&currentRows[0].track_id===track});if(saved?.saved===false)throw Error('Photos were not saved. Please try again.');await loadProfiles();if(token!==generation||!stream)return;if(saved?.id)q('[data-eyes-profile]').value=String(saved.id);savedPortraits();q('[data-eyes-consent]').checked=false;q('[data-eyes-name]').value='';const message='Three photos saved to the Agent Eyes gallery on this device.';enrollmentSay(message);photoEvent('saved',message);window.VP3AgentOrb?.bubble(message);
      }catch(error){savedPortraits();const message=String(error.message||'Photos could not be saved.');enrollmentSay(message);photoEvent('failed',message);window.VP3AgentOrb?.bubble(message);}finally{enrolling=false;q('[data-eyes-enroll]').disabled=false;}
    }
    async function requestEnrollment(startCamera=false){if(!q('[data-eyes-consent]').checked)return enrollmentSay('The participant must agree to local recognition samples.');pendingEnrollment=true;if(!stream&&startCamera&&!starting)await start();if(stream&&currentRows.length===1&&!enrolling&&!refreshing)await enroll();else if(!enrolling){const message='Authorized. Waiting for the camera and one clear participant; choose a participant or enter a name.';enrollmentSay(message);photoEvent('waiting',message);}}
    q('[data-eyes-consent]').addEventListener('change',()=>{pendingEnrollment=q('[data-eyes-consent]').checked;if(pendingEnrollment)void requestEnrollment();});
    q('[data-eyes-profile]').addEventListener('change',savedPortraits);
    q('[data-eyes-start]').addEventListener('click',()=>void start());q('[data-eyes-stop]').addEventListener('click',()=>void stop());q('[data-eyes-close]').addEventListener('click',()=>{panel.hidden=true;});q('[data-eyes-enroll]').addEventListener('click',()=>void requestEnrollment(true));
    q('[data-eyes-forget]').addEventListener('click',async()=>{const id=q('[data-eyes-profile]').value;if(!id)return say('Choose a participant.');q('[data-eyes-consent]').checked=false;pendingEnrollment=false;recognitionOffer=null;window.VP3AgentOrb?.setIntroductionMode?.('');try{await adapter.forgetEyes(id);window.dispatchEvent(new CustomEvent('vp3:participant-forgotten',{detail:{id,name:profiles.find(p=>String(p.id)===id)?.name||''}}));await loadProfiles();savedPortraits();const endedAt=new Date().toISOString();core.clear().forEach(event=>log(event,endedAt,true));currentRows=[];observations=[];introduction=null;recognitionOffer=null;window.VP3AgentOrb?.setIntroductionMode?.('');draw([]);window.VP3VoiceGuard?.clear();say('Local visual samples removed.');}catch(_){say('Local samples could not be removed.');}});
    const hide=()=>{if(document.hidden&&pauseHidden.checked)void stop('Camera stopped while this page is hidden.');};document.addEventListener('visibilitychange',hide);
    const clearHidden=()=>{if(document.hidden)clearPresence();};document.addEventListener('visibilitychange',clearHidden);
    window.addEventListener('blur',clearPresence);
    window.addEventListener('vp3:chat-context-ready',settleInitialCapture);
    window.addEventListener('stonefellow:chat-context-changing',event=>{
      clearPresence();if(adapter.isMainChat?.()!==true)return;
      if(event.detail?.initialRestore===true&&chatRuntime()?.isInitialRestorePending?.()===true&&sameIdentity(chatIdentity(),pendingCaptureBinding)&&!pendingCaptureBinding.conversation_id)return;
      startup={version:'eyes-startup-v1',state:'idle',stage:'off',attempt:0,failure:null,last_failure:null,recovery_result:'not_attempted'};startupScope=null;
      if(!stream&&!starting){startupChanged();return;}
      void stop('Camera stopped because the Chat context changed.');
    });
    const retry=setInterval(()=>void flush(),5000);
    window.addEventListener('pagehide',()=>{void stop();clearInterval(retry);clearTimeout(speakerTimer);window.removeEventListener('vp3:active-speaker',paintSpeaker);document.removeEventListener('visibilitychange',hide);},{once:true});
    function rejectCurrent(){introduction=null;recognitionOffer=null;window.VP3AgentOrb?.setIntroductionMode?.('');if(!stream||currentRows.length!==1)return;const track=currentRows[0].track_id;const event=core.reject(track);currentRows=currentRows.map(row=>({...row,participant_id:'',display_name:'',identity_source:'unidentified'}));log(event);draw(currentRows);introduction={track,expires:Date.now()+90000};window.VP3AgentOrb?.setIntroductionMode?.('name');window.VP3AgentOrb?.bubble('Thanks for correcting me. What is your name?');}
    async function refreshProfiles(){await loadProfiles();currentRows=currentRows.map(row=>{const p=profiles.find(p=>String(p.id)===String(row.participant_id));if(p&&(row.identity_source!=='local_visual_similarity'||localSamples(p)))return {...row,display_name:p.name};savedVisits.delete(row.track_id);return {...row,participant_id:'',display_name:'',identity_source:'unidentified'};});draw(currentRows);}
    function acceptsPhotoReply(text){return !!recognitionOffer&&recognitionOffer.prompted&&!!stream&&!enrolling&&!savingIntroduction&&Date.now()<recognitionOffer.expires&&currentRows.length===1&&currentRows[0].track_id===recognitionOffer.track&&!!window.VP3EyesCore.visualReply(text);}
    function motionSource(){const context=adapter.liveSensoryContext?.();return !starting&&!enrolling&&!refreshing&&cameraSourceActive()&&!document.hidden&&document.hasFocus()&&context&&sameChat(context,presenceCaptureBinding)?{capture_id:captureId,context:{...context},image_aspect:video.videoWidth/video.videoHeight,frame_rate:stream.getVideoTracks()[0]?.getSettings?.().frameRate||30}:null;}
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
    window.VP3AgentEyes={motionSource,detectMotionFrame,acceptsPhotoReply,start,rejectCurrent,refreshProfiles,diagnostics,toggle:()=>{panel.hidden=!panel.hidden;if(!panel.hidden)void loadProfiles().then(savedPortraits).catch(()=>say('Participant list unavailable.'));},stop,hear,expectingIntroduction:()=>!!stream&&!!introduction&&Date.now()<introduction.expires&&currentRows.length===1&&currentRows[0].track_id===introduction.track,isActive:()=>!!stream};
  }
  if(document.readyState==='loading')document.addEventListener('DOMContentLoaded',()=>void boot(),{once:true});else void boot();
})();
