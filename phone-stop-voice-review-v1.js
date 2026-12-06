(() => {
  'use strict';
  function button(text){const node=document.createElement('button');node.type='button';node.textContent=text;return node;}
  const minutes=seconds=>Math.ceil(seconds/60);
  const detour=seconds=>seconds?`adds ${minutes(seconds)} ${minutes(seconds)===1?'minute':'minutes'} to your drive`:'is along your route';
  const command=value=>{
    const phrase=String(value).trim().toLowerCase().replace(/[.!?]+$/,'').replace(/\s+/g,' ');
    if(['add it','add this stop'].includes(phrase))return 'add';
    if(phrase==='next option')return 'next';
    if(phrase==='keep going')return 'continue';
    return null;
  };

  window.VP3PhoneStopVoiceReviewV1=({host,preview,add,manual=false,current=()=>true,startLabel='Hear stop options'})=>{
    const start=button(startLabel),reply=button('Listen for a reply'),accept=button('Add this stop');
    const next=button('Next option'),keepGoing=button('Keep going');
    const feedback=document.createElement('p'),controls=document.createElement('div');
    controls.className='phone-drive-voice-review';feedback.setAttribute('role','status');
    controls.append(reply,accept,next,keepGoing);host.append(start,controls,feedback);
    let route=null,turn=null;
    const supported=()=>Boolean(window.speechSynthesis&&window.SpeechSynthesisUtterance&&window.VP3TaskDictationV1
      &&(window.SpeechRecognition||window.webkitSpeechRecognition));
    const active=session=>turn===session&&current()&&route?.live&&route.scope===session.scope&&!document.hidden;
    const show=value=>{if(feedback.textContent!==value)feedback.textContent=value;feedback.hidden=!value;};
    function render(){
      const ready=route?.live&&route.options.length>0;
      start.hidden=(!manual&&!supported())||(!ready&&!turn);
      start.disabled=!ready||route.busy||Boolean(turn);
      controls.hidden=!turn;
      const waiting=turn?.phase==='waiting';
      const selectable=['waiting','speaking','listening'].includes(turn?.phase);
      reply.hidden=!supported();reply.disabled=!waiting||route?.busy;
      accept.disabled=!selectable||route?.busy||!turn?.canAdd;
      next.disabled=!selectable||route?.busy;
    }
    function clearAudio(session){
      clearTimeout(session.timer);
      const capture=session.capture;session.capture=null;capture?.cancel();
      if(session.utterance){
        session.utterance.onend=session.utterance.onerror=null;
        session.utterance=null;window.speechSynthesis.cancel();
      }
    }
    function finish(session,message=''){
      if(turn!==session)return;
      turn=null;clearAudio(session);show(message);render();
    }
    function speak(session,message,after){
      show(message);
      if(!supported()){after(false);return;}
      if(window.speechSynthesis.speaking||window.speechSynthesis.pending){after(false);return;}
      const utterance=new window.SpeechSynthesisUtterance(message);
      utterance.lang=document.documentElement.lang||navigator.language||'en-US';
      session.utterance=utterance;
      const complete=success=>{
        if(session.utterance!==utterance)return;
        clearTimeout(session.timer);session.utterance=null;
        utterance.onend=utterance.onerror=null;
        if(!success)window.speechSynthesis.cancel();
        if(turn===session)after(success);
      };
      utterance.onend=()=>complete(true);utterance.onerror=()=>complete(false);
      session.timer=setTimeout(()=>complete(false),15000);
      try{window.speechSynthesis.speak(utterance);}catch{complete(false);}
    }
    function question(session,message){
      session.phase='speaking';session.prompt=message;render();
      speak(session,message,spoken=>{
        if(!active(session))return finish(session);
        session.phase='waiting';render();
        if(spoken)session.timer=setTimeout(()=>listen(session),300);
      });
    }
    function conclude(session,message){
      session.phase='closing';render();speak(session,message,()=>finish(session,message));
    }
    function listen(session){
      if(!active(session)||session.phase!=='waiting'||route.busy)return;
      clearTimeout(session.timer);
      session.phase='listening';render();
      let answer='',notice='';
      const end=()=>{
        if(!active(session)||session.phase!=='listening')return;
        clearTimeout(session.timer);session.capture=null;session.phase='waiting';render();
        const intent=command(answer);
        if(intent)void respond(session,intent);
        else show(notice||`${session.prompt} Say ${session.canAdd?'“Add it,” ':''}“Next option,” or “Keep going.”`);
      };
      session.timer=setTimeout(()=>{
        const capture=session.capture;session.capture=null;
        notice='Reply timed out. Use the buttons or listen again.';capture?.cancel();end();
      },15000);
      session.capture=window.VP3TaskDictationV1.capture({current:()=>active(session)&&session.phase==='listening',
        onText:(value,final)=>{if(final)answer=value;},onStatus:value=>{
          if(!active(session))return;
          if(!['Connecting microphone…','Listening…'].includes(value))notice=value;
          show(value==='Listening…'?`${session.prompt} Listening…`:value);
        },onEnd:()=>queueMicrotask(end)});
    }
    function offer(session){
      let option;
      while(session.index<session.ids.length&&!option){
        option=route.options.find(candidate=>candidate.id===session.ids[session.index]);session.index++;
      }
      if(!option)return conclude(session,'You’ve reached the last stop option. Continuing to your destination.');
      session.option=option;session.preview=null;session.canAdd=true;
      question(session,`${option.reason?option.reason+' ':''}${option.name} is ${minutes(option.eta_seconds)} minutes ahead and ${detour(option.detour_seconds)}. Would you like this stop?`);
    }
    async function respond(session,intent){
      if(!active(session)||route.busy||!['waiting','speaking','listening'].includes(session.phase))return;
      session.phase='checking';clearAudio(session);render();
      if(intent==='continue')return conclude(session,'Continuing to your destination.');
      if(intent==='next')return offer(session);
      if(!session.canAdd){session.phase='waiting';show('Choose Next option or Keep going.');render();return;}
      show('Checking the current detour…');
      let estimate;
      try{
        estimate=session.preview&&Date.now()-session.preview.checked_at<=20000?session.preview
          :await preview(session.option.id,session.searchRef,()=>active(session));
      }catch(error){
        if(!active(session))return;
        session.canAdd=error.status===429;
        question(session,error.status===422&&error.message.includes('detour limit')?'This stop now exceeds your detour limit. Say Next option or Keep going.'
          :error.status===429?'Wait a moment before trying this stop again, or say Next option.'
          :'This stop could not be verified. Say Next option or Keep going.');
        return;
      }
      if(!active(session))return;
      if(!estimate||!Number.isSafeInteger(estimate.detour_seconds)||!Number.isSafeInteger(estimate.arrival_epoch)){
        return finish(session,'Couldn’t verify this stop. Review the current route.');
      }
      if(estimate.detour_seconds>session.limit){
        session.canAdd=false;question(session,'This stop now exceeds your detour limit. Say Next option or Keep going.');return;
      }
      if(minutes(estimate.detour_seconds)>minutes(session.option.detour_seconds)){
        session.option={...session.option,detour_seconds:estimate.detour_seconds};
        session.preview={...estimate,checked_at:Date.now()};
        question(session,`The detour changed. ${estimate.name} now ${detour(estimate.detour_seconds)}. Would you like this stop?`);return;
      }
      session.phase='adding';render();show('Adding the stop…');
      try{
        await add(estimate,()=>active(session));
        if(turn!==session||route?.routeScope!==session.routeScope||document.hidden)return;
        const arrival=new Date(estimate.arrival_epoch*1000).toLocaleTimeString([], {hour:'numeric',minute:'2-digit'});
        speak(session,`${estimate.name} added. Estimated arrival at your destination is ${arrival}.`,()=>finish(session,feedback.textContent));
      }catch(error){
        if(turn===session)finish(session,error.status===409?'The trip changed. Review the current route.'
          :'Couldn’t confirm the change. Check the trip before trying again.');
      }
    }
    function begin(){
      if(turn||!current()||(!manual&&!supported())||!route?.live||route.busy||!route.options.length||document.hidden)return false;
      turn={scope:route.scope,routeScope:route.routeScope,searchRef:route.searchRef,limit:route.limit,
        ids:route.options.slice(0,3).map(option=>option.id),index:0};
      offer(turn);return true;
    }
    start.addEventListener('click',event=>{if(event.isTrusted)begin();});
    reply.addEventListener('click',event=>{if(event.isTrusted&&turn)listen(turn);});
    accept.addEventListener('click',event=>{if(event.isTrusted&&turn)void respond(turn,'add');});
    next.addEventListener('click',event=>{if(event.isTrusted&&turn)void respond(turn,'next');});
    keepGoing.addEventListener('click',event=>{
      if(event.isTrusted&&turn)finish(turn,turn.phase==='adding'?'Check the trip for the result.':'Continuing to your destination.');
    });
    document.addEventListener('visibilitychange',()=>{if(turn&&document.hidden)finish(turn);});
    window.addEventListener('pagehide',()=>{if(turn)finish(turn);});
    return {begin,cancel(){if(turn)finish(turn);},bind(value){
      route=value;
      if(turn&&!active(turn)&&!(turn.phase==='adding'&&route?.routeScope===turn.routeScope&&route?.added))finish(turn);
      render();
    }};
  };
})();
