/* Pinch adapter and the initial personal training connection. No camera owner,
 * raw-video recording, model training, shared uploads or reward authority. */
(() => {
  'use strict';
  const scriptUrl=document.currentScript?.src||location.href;
  const moduleUrl=new URL(window.VP3_ORB_CONFIG?.motionModuleUrl||'./modules/agent-motion-v1.js?v=1',scriptUrl).href;
  const context=()=>window.VP3_ORB_ADAPTER?.liveSensoryContext?.()||null;
  const key=value=>value?JSON.stringify([value.owner_user_id,value.agent_id,value.conversation_id]):'';
  const safe=()=>!document.hidden&&document.hasFocus()&&window.VP3AgentEyes?.motionSource?.();
  async function boot(){
    if(window.VP3AgentMotion||!window.VP3_ORB_ADAPTER)return;
    const host=document.querySelector('[data-eyes-pane="pinch-navigation"], .vp3-eyes-content:not(.vp3-eyes-tab-pane)');if(!host)return;
    const section=document.createElement('section');section.className='vp3-motion';section.setAttribute('aria-label','Pinch and motion training');
    section.innerHTML='<h3>Pinch &amp; motion examples</h3><label><input type="checkbox" data-motion-enabled> Enable Pinch hand controls</label><p>Uses the Agent Eyes camera. Show one hand. Point toward a motion button, pinch, then release to select it.</p><p data-motion-status role="status">Pinch is off.</p><details data-motion-training><summary>Personal motion examples</summary><p>Record a short hand motion, review the skeleton and save it privately. Saving an example does not train motion recognition yet.</p><label>Motion name<input type="text" data-motion-label maxlength="80" placeholder="For example: pinch and release"></label><label><input type="checkbox" data-motion-consent> I agree to record and save my hand landmarks to my personal training inbox.</label><div class="vp3-eyes-actions"><button type="button" data-motion-record data-motion-target="record" disabled>Record example</button><button type="button" data-motion-stop data-motion-target="stop" disabled>Stop &amp; review</button><button type="button" data-motion-replay data-motion-target="replay" disabled>Replay</button><button type="button" data-motion-discard data-motion-target="discard" disabled>Discard</button><button type="button" data-motion-save disabled>Save reviewed example</button></div><canvas data-motion-preview hidden width="320" height="240" aria-label="Recorded hand skeleton preview"></canvas><p data-motion-review role="status">No recording. Camera video is never saved.</p><button type="button" data-motion-refresh>Open personal training inbox</button><ul data-motion-inbox></ul></details>';
    host.append(section);
    const q=selector=>section.querySelector(selector),enabled=q('[data-motion-enabled]'),status=q('[data-motion-status]'),review=q('[data-motion-review]');
    const mappingsPanel=document.createElement('details');mappingsPanel.dataset.motionMappings='';
    mappingsPanel.innerHTML='<summary>VP3 gesture actions</summary><p>Choose an action for each gesture. Mappings are saved for this Agent in this browser. Start with Preview to try them.</p><label>Activation<select data-gesture-mode aria-label="Gesture action activation"><option value="off">Off</option><option value="preview">Preview only</option><option value="active">Active controls</option></select></label><p data-gesture-status role="status">Gesture actions are off.</p><div data-gesture-mappings></div><p>Use global gestures over empty space. Point, pinch and release to select the buttons below.</p><div class="vp3-eyes-actions" data-gesture-controls></div><button type="button" data-gesture-reset>Restore default mappings</button>';
    status.after(mappingsPanel);
    const pointer=document.createElement('div');pointer.className='vp3-motion-pointer';pointer.hidden=true;pointer.setAttribute('aria-hidden','true');document.body.append(pointer);
    let connection=null,recorder=null,loading=null,epoch=0,loopTimer=0,replayTimer=0,recordTimer=0,activeKey='',captureId='',saving=false,latest=null,requestGeneration=0,inboxGeneration=0;
    let metrics=null,pacer=null,runtimeVersion='unloaded',lastFrameAt=null,lastDiagnosticsAt=-Infinity,pauseReason='off',trackingState='off';
    let actionRouter=null,actionModule=null,mappingStorageKey='',lastGestureFrameAt=-Infinity,moduleAttempts=0;
    const endpoint=()=>window.VP3_ORB_CONFIG?.motionTrainingEndpoint;
    const say=text=>{const value=String(text);if(status.textContent!==value)status.textContent=value;};
    function runtimeChanged(force=false){const now=performance.now();if(force||now-lastDiagnosticsAt>=1000){lastDiagnosticsAt=now;window.dispatchEvent(new Event('vp3:motion-diagnostics-changed'));}}
    function buttons(){
      const recording=recorder?.state==='recording',ready=recorder?.state==='review';
      q('[data-motion-record]').disabled=!enabled.checked||recording||saving;
      q('[data-motion-stop]').disabled=!recording;
      q('[data-motion-replay]').disabled=!ready||saving;
      q('[data-motion-discard]').disabled=(!ready&&!recording)||saving;
      q('[data-motion-save]').disabled=!ready||saving||!q('[data-motion-consent]').checked;
      for(const button of section.querySelectorAll('[data-gesture-control]'))button.disabled=!enabled.checked||recording||saving;
    }
    function clearPreview(){clearTimeout(replayTimer);replayTimer=0;const canvas=q('canvas');canvas.hidden=true;canvas.getContext('2d').clearRect(0,0,canvas.width,canvas.height);}
    function discard(message='Recording discarded. No example was saved.'){
      clearTimeout(recordTimer);recordTimer=0;recorder?.cancel();clearPreview();review.textContent=message;buttons();
    }
    function publish(){window.dispatchEvent(new Event('vp3:motion-observed'));}
    function suspend(message='Pinch is off.',reason='user_disabled'){
      epoch++;clearTimeout(loopTimer);loopTimer=0;enabled.checked=false;pointer.hidden=true;connection?.reset();latest=null;publish();
      pauseReason=reason;trackingState='off';
      actionRouter?.setMode('off');q('[data-gesture-mode]').value='off';q('[data-gesture-status]').textContent='Gesture actions are off. Choose Preview or Active after enabling Pinch.';lastGestureFrameAt=-Infinity;
      runtimeChanged(true);
      q('[data-motion-consent]').checked=false;
      discard('No recording. Camera video is never saved.');say(message);buttons();
    }
    async function loadModule(){
      if(!loading){
        const url=new URL(moduleUrl),attempt=moduleAttempts++;if(attempt)url.searchParams.set('vp3_retry',String(attempt));let deadline;
        loading=Promise.race([import(url.href),new Promise((_,reject)=>{deadline=setTimeout(()=>reject(Error('Pinch controls timed out. Enable Pinch or reopen gesture actions to retry.')),15000);})]).then(module=>{
        recorder=new module.MotionSampleRecorder();connection=new module.PinchConnection(onGesture);
        metrics=new module.MotionRuntimeMetrics();pacer=new module.MotionFramePacer();runtimeVersion=module.MOTION_RUNTIME_VERSION;
        actionModule=module;actionRouter=new module.GestureActionRouter();setupMappings();return module;
        }).catch(error=>{loading=null;throw error;}).finally(()=>clearTimeout(deadline));
      }
      return loading;
    }
    function setupMappings(){
      const scope=context();mappingStorageKey=scope?`vp3-gesture-actions-v1:${scope.owner_user_id}:${scope.agent_id}`:'';
      let saved=null;try{const raw=mappingStorageKey&&localStorage.getItem(mappingStorageKey);if(raw&&raw.length<2048)saved=JSON.parse(raw);}catch{}
      actionRouter.configure(saved);const fields=q('[data-gesture-mappings]');fields.replaceChildren();
      for(const [trigger,label] of Object.entries(actionModule.GESTURE_TRIGGERS)){
        const row=document.createElement('label'),select=document.createElement('select');row.textContent=label;select.dataset.gestureTrigger=trigger;
        for(const [action,text] of Object.entries(actionModule.GESTURE_ACTIONS)){const option=document.createElement('option');option.value=action;option.textContent=text;select.append(option);}
        select.value=actionRouter.mappings[trigger];row.append(select);fields.append(row);
        select.addEventListener('change',()=>{actionRouter.configure({...actionRouter.mappings,[trigger]:select.value});connection.reset();saveMappings();});
      }
      const controls=q('[data-gesture-controls]');controls.replaceChildren();
      for(const [action,text] of Object.entries(actionModule.GESTURE_ACTIONS)){
        if(action==='none')continue;const button=document.createElement('button');button.type='button';button.textContent=text;button.dataset.gestureControl=action;button.dataset.motionTarget='gesture:'+action;
        button.addEventListener('click',()=>{if(gestureCurrent()&&recorder?.state!=='recording')showAction({gesture:'button',action,result:performAction(action)?'executed':'unavailable'});});controls.append(button);
      }
      buttons();
    }
    function saveMappings(){
      const scope=context();
      try{if(!scope||mappingStorageKey!==`vp3-gesture-actions-v1:${scope.owner_user_id}:${scope.agent_id}`)throw Error();localStorage.setItem(mappingStorageKey,JSON.stringify(actionRouter.mappings));q('[data-gesture-status]').textContent='Mappings saved. '+(actionRouter.mode==='off'?'Gesture actions are off.':'Show an open hand before trying a new gesture.');}
      catch{q('[data-gesture-status]').textContent='Mappings work for this page; browser storage is unavailable.';}
      runtimeChanged(true);
    }
    function gestureCurrent(){const source=safe();return !!(enabled.checked&&source&&key(source.context)===activeKey&&source.capture_id===captureId&&performance.now()-lastGestureFrameAt<=250);}
    function performAction(action){
      if(action==='focus_chat'){const input=document.getElementById('chatInput');if(!input||input.disabled||input.readOnly)return false;window.VP3_ORB_ADAPTER.focusChat?.();return document.activeElement===input;}
      if(action==='open_examples'){window.VP3AgentEyes?.open?.('pinch-navigation');q('[data-motion-training]').open=true;q('[data-motion-training] summary').focus();q('[data-motion-training]').scrollIntoView({block:'nearest'});return true;}
      if(action==='stop_agent'){const stop=window.VP3_ORB_ADAPTER?.stop;if(typeof stop!=='function')return false;window.VP3_ORB_ADAPTER.cancelResponseWindow?.();stop();return true;}
      if(action==='pause_pinch'){suspend('Pinch paused by gesture.','gesture_paused');return true;}
      if(action==='stop_camera'){const stop=window.VP3AgentEyes?.stop;if(typeof stop!=='function')return false;void stop();return true;}
      return false;
    }
    function showAction(receipt){
      if(!receipt)return;const label=actionModule.GESTURE_TRIGGERS[receipt.gesture]||(receipt.gesture==='pinchclick'?'Point and select':'Button');
      q('[data-gesture-status]').textContent=`${label} → ${actionModule.GESTURE_ACTIONS[receipt.action]} · ${receipt.result==='preview'?'Preview only':receipt.result==='executed'?'Activated':'Control unavailable'}.`;runtimeChanged(true);
    }
    mappingsPanel.addEventListener('toggle',()=>{if(mappingsPanel.open)void loadModule().catch(()=>{q('[data-gesture-status]').textContent='Gesture controls could not load. Close and reopen to retry.';});});
    q('[data-gesture-mode]').addEventListener('change',async()=>{
      const mode=q('[data-gesture-mode]').value,token=epoch;
      try{await loadModule();if(token!==epoch||!enabled.checked||!safe())throw Error();actionRouter.setMode(mode);connection.reset();q('[data-gesture-status]').textContent=mode==='off'?'Gesture actions are off.':mode==='preview'?'Preview ready. Gestures will show their action.':'Controls active. Show an open hand before each gesture.';}
      catch{actionRouter?.setMode('off');q('[data-gesture-mode]').value='off';q('[data-gesture-status]').textContent='Enable Pinch in the current Chat before choosing Preview or Active.';}
      runtimeChanged(true);
    });
    q('[data-gesture-reset]').addEventListener('click',async()=>{try{await loadModule();actionRouter.configure(null);for(const select of section.querySelectorAll('[data-gesture-trigger]'))select.value=actionRouter.mappings[select.dataset.gestureTrigger];connection.reset();saveMappings();}catch{q('[data-gesture-status]').textContent='Gesture controls could not load. Close and reopen to retry.';}});
    function targetAt(hand){
      if(!hand)return null;const x=hand.x*innerWidth,y=hand.y*innerHeight;let target=null,best=36;
      for(const button of section.querySelectorAll('[data-motion-target]')){
        if(button.dataset.gestureControl&&actionRouter?.mode==='off')continue;
        if(button.disabled||!(button.checkVisibility?.()??button.getClientRects().length>0))continue;
        const r=button.getBoundingClientRect();
        const distance=Math.hypot(x-Math.max(r.left,Math.min(r.right,x)),y-Math.max(r.top,Math.min(r.bottom,y)));
        if(distance<best){best=distance;target=button.dataset.motionTarget;}
      }
      return target;
    }
    function onGesture(event){
      const source=safe();if(!enabled.checked||!source||key(source.context)!==activeKey||source.capture_id!==captureId)return;
      if((event.type==='pinchclick'&&event.targetId?.startsWith('gesture:'))||event.type!=='pinchclick'){
        showAction(actionRouter?.route(event,{now:performance.now(),current:gestureCurrent,recording:recorder?.state==='recording'||saving},performAction));
        if(!gestureCurrent())return;
      }
      if(event.type==='pinchclick'&&typeof event.targetId==='string'){
        const button=[...section.querySelectorAll('[data-motion-target]')].find(b=>b.dataset.motionTarget===event.targetId);
        if(button&&!button.dataset.gestureControl&&!button.disabled&&(button.checkVisibility?.()??button.getClientRects().length>0))button.click();
      }
      // The observation is deliberately bounded. No frames, names, sample labels
      // or commands enter the Agent's temporary conversational context.
      if(['pinchclick','hold','swipe'].includes(event.type)&&recorder?.state!=='recording'){
        latest={kind:event.type,...(event.type==='swipe'?{direction:event.direction}:{}),observed_at:new Date().toISOString()};publish();
        window.dispatchEvent(new CustomEvent('vp3:motion-gesture',{detail:{contract:'vp3.motion.gesture.v1',...latest,context:{...source.context},source:'camera',authentication_authority:false}}));
      }
    }
    async function loop(token){
      const cycleStarted=performance.now();
      const source=safe();
      if(token!==epoch||!enabled.checked)return;
      if(!source||key(source.context)!==activeKey||source.capture_id!==captureId)return suspend('Pinch stopped because the camera or Chat changed.','context_changed');
      try{
        const frame=await window.VP3AgentEyes.detectMotionFrame();if(token!==epoch)return;
        const current=safe();if(!current||key(current.context)!==activeKey||current.capture_id!==captureId)return suspend('Pinch stopped because the camera or Chat changed.','context_changed');
        if(!frame)return suspend('Hand tracking is unavailable. Start the camera and enable Pinch again.','tracking_unavailable');
        const receivedAt=performance.now();metrics.record(frame,receivedAt);runtimeChanged();
        if(frame.status==='stale')return suspend('Hand tracking took too long. Enable Pinch to retry.','slow_inference');
        if(frame.status==='waiting'){
          // A repeated decoded image is not evidence of a missing hand. Do not
          // feed it into recognizers or the recorder as a new observation.
          if(lastFrameAt!==null&&receivedAt-lastFrameAt>600)return suspend('The camera stopped supplying fresh frames. Enable Pinch to retry.','camera_stalled');
          if(lastFrameAt!==null&&receivedAt-lastFrameAt>250){connection.reset();pointer.hidden=true;trackingState='waiting_frame';if(latest){latest=null;publish();}}
        }else{
          lastFrameAt=receivedAt;
          const module=await loading;if(token!==epoch)return;
          const hands=module.humanHandInput(frame.hands,frame.width,frame.height);
          const hand=frame.participant_count>1?null:hands.left;hands.left=hand;
          lastGestureFrameAt=receivedAt;
          const snapshot=connection.update(hands,frame.timestamp,{target:targetAt(hand),aspect:frame.width/frame.height});
          pointer.hidden=!hand;if(hand){pointer.style.left=`${hand.x*innerWidth}px`;pointer.style.top=`${hand.y*innerHeight}px`;pointer.dataset.pinched=String(snapshot?.hand?.pinched===true);}
          trackingState=frame.participant_count>1?'multiple_participants':hand?'tracking':'no_hand';
          say(frame.participant_count>1?'Use one participant at a time for this first connection.':hand?`Pinch connected · ${snapshot?.pose?.pose||'tracking'}.`:'Pinch connected · show one clear hand.');
          if(recorder?.state==='recording'){
            const result=recorder.observe(hand,frame.timestamp,current.context,current.capture_id,frame.width/frame.height);
            review.textContent=`Recording · ${recorder.sample?.frames.length||0} skeleton frames. Keep one hand in view.`;
            if(result==='complete')finish(true);
          }
        }
      }catch(error){
        if(token!==epoch)return;
        if(recorder?.state!=='recording'&&/Tracking was interrupted|Recording discarded/.test(error.message||''))discard(error.message);
        else return suspend(String(error.message||'Hand tracking stopped. Enable Pinch to retry.'),window.VP3AgentEyes?.diagnostics?.()?.motion_model==='failed'?'model_load_failed':'tracking_failed');
      }
      if(token===epoch&&enabled.checked)loopTimer=setTimeout(()=>void loop(token),pacer.delay(cycleStarted,performance.now()));
    }
    async function enable(){
      if(!enabled.checked)return suspend();
      const source=safe();if(!source?.context||!endpoint())return suspend('Start Agent Eyes in a ready, saved Chat before enabling Pinch.','camera_not_ready');
      const token=++epoch;clearTimeout(loopTimer);say('Loading Pinch hand controls…');
      pauseReason='';trackingState='loading';runtimeChanged(true);
      try{const module=await loadModule();if(token!==epoch||!enabled.checked)return;const current=safe();
        if(!current||key(source.context)!==key(current.context)||source.capture_id!==current.capture_id)return suspend('The camera or Chat changed while loading.','context_changed');
        if(!mappingStorageKey)setupMappings();
        activeKey=key(current.context);captureId=current.capture_id;connection.reset();metrics.reset();pacer=new module.MotionFramePacer(current.frame_rate);lastFrameAt=null;buttons();runtimeChanged(true);void loop(token);
      }catch(error){if(token===epoch)suspend(String(error.message||'Pinch could not load.'),'module_load_failed');}
    }
    function drawFrame(frame){
      const canvas=q('canvas'),ctx=canvas.getContext('2d');canvas.hidden=!frame;canvas.width=Math.round(240*(recorder?.sample?.image_aspect||4/3));ctx.clearRect(0,0,canvas.width,canvas.height);if(!frame)return;
      ctx.strokeStyle='#70d6ca';ctx.fillStyle='#eafcf9';ctx.lineWidth=2;
      for(const chain of [[0,1,2,3,4],[0,5,6,7,8],[0,9,10,11,12],[0,13,14,15,16],[0,17,18,19,20],[5,9,13,17]]){
        ctx.beginPath();for(const [j,i] of chain.entries()){const p=frame.points[i];if(j)ctx.lineTo(p[0]*canvas.width,p[1]*240);else ctx.moveTo(p[0]*canvas.width,p[1]*240);}ctx.stroke();
      }
      for(const p of frame.points){ctx.beginPath();ctx.arc(p[0]*canvas.width,p[1]*240,2.5,0,Math.PI*2);ctx.fill();}
    }
    function replay(){
      if(recorder?.state!=='review')return;clearTimeout(replayTimer);const frames=recorder.packet().frames;let i=0;
      const tick=()=>{drawFrame(frames[i]);if(i<frames.length-1){const delay=frames[i+1].t_ms-frames[i].t_ms;i++;replayTimer=setTimeout(tick,delay);}};tick();
    }
    function begin(){
      const source=safe();if(!enabled.checked||!source||key(source.context)!==activeKey||source.capture_id!==captureId)return say('Enable Pinch in the current Chat first.');
      try{
        clearPreview();recorder.begin({id:crypto.randomUUID(),label:q('[data-motion-label]').value,consent:q('[data-motion-consent]').checked,context:source.context,captureId:source.capture_id,aspect:source.image_aspect});
        connection.reset();latest=null;publish();review.textContent='Recording · show one clear hand. Stop after two to twelve seconds.';
        clearTimeout(recordTimer);recordTimer=setTimeout(()=>finish(true),12500);buttons();
      }catch(error){review.textContent=error.message;buttons();}
    }
    function finish(automatic=false){
      try{recorder.finish();clearTimeout(recordTimer);connection.reset();review.textContent=`Review ${recorder.sample.frames.length} skeleton frames. Save only if the example is correct.`;drawFrame(recorder.sample.frames[0]);buttons();}
      catch(error){if(automatic)discard(error.message);else review.textContent=error.message;}
    }
    async function request(action,extra={}){
      const current=context(),url=endpoint();if(!current||!url)throw Error('Open a ready, saved Chat to use your personal training inbox.');
      const binding=key(current),generation=requestGeneration;
      const controller=new AbortController(),timeout=setTimeout(()=>controller.abort(),15000);
      try{
        const response=await fetch(url,{method:'POST',credentials:'same-origin',signal:controller.signal,headers:{'Content-Type':'application/json'},
          body:JSON.stringify({action,agent_id:current.agent_id,conversation_id:current.conversation_id,csrf_token:window.VP3_ORB_CONFIG.csrf,...extra})});
        const data=await response.json().catch(()=>null);
        if(binding!==key(context())||generation!==requestGeneration)throw Error('The Chat changed. Reopen the personal training inbox.');
        if(!response.ok||data?.ok!==true)throw Error(data?.error||'The motion inbox could not confirm this request.');return data;
      }catch(error){if(controller.signal.aborted)throw Error('The motion inbox timed out. Retry to confirm the same example.');throw error;}
      finally{clearTimeout(timeout);}
    }
    async function inbox(){
      const generation=++inboxGeneration,list=q('[data-motion-inbox]');list.replaceChildren();
      try{
        const data=await request('list');
        if(generation!==inboxGeneration)return;
        if(!Array.isArray(data.samples))throw Error('The personal inbox could not be read. Retry shortly.');
        if(!data.samples.length){const li=document.createElement('li');li.textContent='No saved examples for this Agent.';list.append(li);}
        for(const sample of data.samples){
          const li=document.createElement('li'),label=document.createElement('span'),view=document.createElement('button'),remove=document.createElement('button');
          label.textContent=sample.label;view.type=remove.type='button';view.textContent='Review';remove.textContent='Delete';
          view.addEventListener('click',async()=>{if(saving||recorder?.state==='recording')return;view.disabled=true;try{await loadModule();const data=await request('get',{sample_id:sample.sample_id});discard('Saved example loaded for review.');recorder.sample=data.sample;recorder.state='review';drawFrame(data.sample.frames[0]);q('[data-motion-consent]').checked=false;buttons();}catch(error){review.textContent=error.message;}finally{view.disabled=false;}});
          remove.addEventListener('click',async()=>{if(saving)return;remove.disabled=true;try{await request('delete',{sample_id:sample.sample_id});if(recorder?.sample?.sample_id===sample.sample_id)discard('Saved example deleted.');await inbox();}catch(error){review.textContent=error.message;remove.disabled=false;}});
          li.append(label,view,remove);list.append(li);
        }
      }catch(error){if(generation===inboxGeneration){const li=document.createElement('li');li.textContent=error.message;list.replaceChildren(li);}}
    }
    q('[data-motion-save]').addEventListener('click',async()=>{
      if(saving||!q('[data-motion-consent]').checked||recorder?.state!=='review')return;
      const sample=recorder.packet();saving=true;buttons();
      try{const data=await request('save',{sample});if(data.saved!==true||data.sample_id!==sample.sample_id)throw Error('The saved example could not be confirmed. Retry this recording.');discard('Example saved privately. It has not trained a model or earned tokens.');await inbox();}
      catch(error){review.textContent=error.message+(recorder?.state==='review'&&recorder.sample?.sample_id===sample.sample_id?' Your reviewed example remains available to retry.':' Open the original Agent’s inbox to check whether the example was saved.');}
      finally{saving=false;buttons();}
    });
    enabled.addEventListener('change',()=>void enable());
    q('[data-motion-record]').addEventListener('click',begin);q('[data-motion-stop]').addEventListener('click',()=>finish());
    q('[data-motion-replay]').addEventListener('click',replay);q('[data-motion-discard]').addEventListener('click',()=>discard());
    q('[data-motion-refresh]').addEventListener('click',()=>void inbox());
    q('[data-motion-consent]').addEventListener('change',()=>{if(!q('[data-motion-consent]').checked&&recorder?.state==='recording')discard('Recording discarded because consent was turned off.');buttons();});
    window.addEventListener('vp3:agent-eyes-stopped',()=>suspend('Pinch stopped with the camera.','camera_stopped'));
    window.addEventListener('stonefellow:chat-context-changing',()=>{requestGeneration++;metrics?.reset();actionRouter?.clear();suspend('Pinch stopped because the Chat changed.','context_changed');q('[data-motion-inbox]').replaceChildren();q('[data-motion-consent]').checked=false;});
    window.addEventListener('blur',()=>{if(enabled.checked)suspend('Pinch paused while this window is out of focus. Enable it to resume.','window_unfocused');});
    document.addEventListener('visibilitychange',()=>{if(document.hidden){requestGeneration++;suspend('Pinch paused while this page is hidden.','page_hidden');}});
    window.addEventListener('pagehide',()=>{requestGeneration++;suspend('Pinch is off.','page_closed');pointer.remove();});
    function diagnostics(){
      const runtime=metrics?.snapshot(performance.now())||null;if(runtime&&!enabled.checked)runtime.effective_fps=0;
      return {enabled:enabled.checked,state:recorder?.state||'idle',tracking:trackingState,pause_reason:pauseReason,runtime_version:runtimeVersion,
        pinch_version:'1.7.0',extractor:'human-3.3.6',target_fps:pacer?.fps||0,metrics:runtime,
        gesture_actions:actionRouter?.snapshot()||{version:'gesture-actions-v1',mode:'off',last:null},
        training_status:'examples_only',shared_training_available:false,rewards_available:false};
    }
    window.VP3AgentMotion=Object.freeze({disable:suspend,diagnostics,observation:()=>enabled.checked&&latest&&Date.now()-Date.parse(latest.observed_at)<=10000?{...latest}:null});
    buttons();
  }
  if(document.readyState==='loading')document.addEventListener('DOMContentLoaded',()=>void boot(),{once:true});else void boot();
})();
