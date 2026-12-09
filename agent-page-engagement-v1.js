/* Personal Agent engagement on visible member pages; no hidden Chat runtime. */
(() => {
  'use strict';
  const cfg=window.VP3_ORB_CONFIG;
  if(!cfg?.pageEngagementEndpoint||window.VP3AgentPageEngagement||window.STONEFELLOW_CHAT||document.getElementById('chatForm')
    ||window!==top||/(?:^|\/)admin(?:\/|$)/.test(location.pathname))return;
  const owner=Number(cfg.ownerKey),agent=Number(cfg.agentId||0),binding=String(cfg.workingAttentionBinding||'');
  if(!Number.isSafeInteger(owner)||owner<1||!Number.isSafeInteger(agent)||agent<0||!binding||!cfg.csrf)return;
  for(const value of [cfg.pageEngagementEndpoint,cfg.presentationEndpoint]){
    const url=new URL(value,location.href);if(url.origin!==location.origin||url.username||url.password)return;
  }
  const tab=crypto.randomUUID().replaceAll('-',''),seen=new Set();
  let state=null,cursor=0,sequence=0,generation=0,disposed=false,denied=false,controller=null,tickController=null;
  let timer=0,nextTick=0,nextNotice=0,failures=0,lastInput=0,voiceEnabled=cfg.agentVoiceEnabled!==false,voiceController=null;
  const card=document.createElement('section');card.className='vp3-agent-page-engagement';card.hidden=true;
  card.setAttribute('role','region');card.setAttribute('aria-label','Agent update');card.setAttribute('aria-live','polite');document.body.append(card);
  const current=()=>!disposed&&!denied&&window.VP3_ORB_CONFIG===cfg&&Number(cfg.ownerKey)===owner&&Number(cfg.agentId||0)===agent
    &&String(cfg.workingAttentionBinding||'')===binding&&!window.VP3ParticipantContinuity?.selectedContext?.()
    &&!window.STONEFELLOW_CHAT&&!window.VP3AgentOrb?.activityContext?.()?.participant;
  const foreground=()=>current()&&!document.hidden&&document.hasFocus()&&navigator.onLine!==false;
  const busy=(ownSpeech=false)=>Boolean(Date.now()-lastInput<10000||document.activeElement?.matches('input,textarea,select,[contenteditable="true"]')
    ||document.activeElement?.tagName==='IFRAME'||document.querySelector('#vp3AgentChatPopup:not([hidden])')
    ||window.VP3PhoneWorkspaceV1?.attention?.()||window.VP3LiveContext?.voiceDeferral?.()?.defer
    ||!ownSpeech&&window.VP3_ORB_ADAPTER?.busy?.()||['recording','processing','thinking',...(!ownSpeech?['speaking']:[])].includes(document.body.dataset.stonefellowAgentState)
    ||document.querySelector('[data-recording="true"],.is-recording,[data-agent-state="recording"]'));
  let openerVoice=null,autoGreet=window.VP3_AGENT_PREFERENCE_STATE?.autoGreetEnabled!==false;
  function clear(){openerVoice=null;voiceController?.abort();card.hidden=true;card.replaceChildren();}
  function context(extra={}){return {agent_id:agent,conversation_id:state?.conversation_id,policy_revision:state?.policy_revision,
    activity_tab:tab,working_attention_binding:binding,...extra};}
  async function request(url,body,signal){
    const response=await fetch(url,{method:body?'POST':'GET',credentials:'same-origin',cache:'no-store',signal,
      headers:{'X-VP3-Working-Attention':binding,...(body?{'Content-Type':'application/json'}:{})},
      body:body?JSON.stringify({...body,csrf_token:cfg.csrf}):undefined});
    if([401,403,419].includes(response.status)){denied=true;clear();}
    const data=await response.json();if(!response.ok||data.ok!==true)throw Object.assign(Error('Agent page request unavailable'),{status:response.status});
    return data;
  }
  function valid(value){return value?.contract==='vp3.agent.page-engagement.v1'&&value.owner_user_id===owner&&value.agent_id===agent
    &&value.working_attention_binding===binding&&Number.isSafeInteger(value.conversation_id)&&value.conversation_id>=0
    &&Number.isSafeInteger(value.latest_id)&&value.latest_id>=0&&typeof value.enabled==='boolean'
    &&(!value.enabled||value.conversation_id>0&&/^[a-f0-9]{32}$/.test(value.policy_revision));}
  function seenKey(id){return `vp3:agent-page-notice:${owner}:${agent}:${id}`;}
  function presented(id){try{return localStorage.getItem(seenKey(id))==='shown';}catch{return false;}}
  function position(){if(card.hidden)return;const anchor=document.querySelector('.vp3-orb-ball')?.getBoundingClientRect();
    card.style.left=Math.max(12,Math.min(innerWidth-card.offsetWidth-12,anchor?.left??innerWidth-card.offsetWidth-12))+'px';
    card.style.top=Math.max(12,Math.min(innerHeight-card.offsetHeight-12,(anchor?.top??innerHeight)-card.offsetHeight-12))+'px';}
  async function speak(row,mine){
    if(!row.voice_allowed||!voiceEnabled||!foreground()||busy()||!window.STONEFELLOW_NOTIFICATION_CENTER?.announceWhen)return;
    const control=new AbortController();voiceController=control;let claim=null;
    const identity=context({live_post:true,live_notice:row.live_notice===true,member_page:true,run_id:row.run_id,
      message_id:row.message_id,request_id:crypto.randomUUID()});
    const allowed=()=>mine===generation&&!control.signal.aborted&&foreground()&&!busy(true)&&voiceEnabled;
    const timeout=setTimeout(()=>control.abort(),45000);
    try{
      const data=await request(cfg.presentationEndpoint,{...identity,action:'voice_claim'},control.signal);
      claim=data.claim;if(!claim||data.owner_user_id!==owner||data.agent_id!==agent||data.conversation_id!==state?.conversation_id
        ||data.working_attention_binding!==binding||data.activity_tab!==tab||claim.message_id!==row.message_id||typeof claim.text!=='string')return;
      const spoken=allowed()?await window.STONEFELLOW_NOTIFICATION_CENTER.announceWhen(claim.text,allowed,{signal:control.signal,autoReply:false}):false;
      await request(cfg.presentationEndpoint,{...identity,action:'voice_finish',token:claim.token,outcome:spoken?'spoken':'suppressed'},undefined);
    }catch(_){/* The exact native claim prevents another tab replaying this announcement. */}
    finally{clearTimeout(timeout);if(voiceController===control)voiceController=null;}
  }
  function present(row,mine){
    if(!Number.isSafeInteger(row?.message_id)||row.message_id<=cursor||!Number.isSafeInteger(row.run_id)||row.run_id<1
      ||typeof row.text!=='string'||!row.text.trim()||seen.has(row.message_id)||presented(row.message_id))return;
    const url=new URL(row.url,location.href);if(url.origin!==location.origin||url.pathname!==new URL(cfg.chatUrl,location.href).pathname
      ||Number(url.searchParams.get('conversation_id'))!==state.conversation_id||Number(url.searchParams.get('message_id'))!==row.message_id
      ||url.searchParams.get('agent')!==(agent>0?String(agent):'system'))return;
    clear();const title=document.createElement('strong');title.textContent='Your Agent has an update';
    const text=document.createElement('p');text.textContent=row.text.slice(0,600);
    const open=document.createElement('a');open.href=url.href;open.textContent='Open in Chat';
    const close=document.createElement('button');close.type='button';close.textContent='Dismiss';close.addEventListener('click',clear);
    card.append(title,text,open,close);card.hidden=false;position();seen.add(row.message_id);nextNotice=Date.now()+60000;
    try{localStorage.setItem(seenKey(row.message_id),'shown');}catch{}
    void speak(row,mine);
  }
  let openerPending=typeof cfg.specialistPage==='string'&&cfg.specialistPage===location.pathname.split('/').pop();
  function showOpener(row,mine){
    if(!row||row.page!==cfg.specialistPage||typeof row.name!=='string'||typeof row.text!=='string'||!row.text.trim()
      ||!/^([a-f0-9]{64})$/.test(row.token)||!foreground()||busy())return;
    const chat=new URL(cfg.chatUrl,location.href),report=new URL(row.report_url,location.href);
    if(report.origin!==chat.origin||report.pathname!==new URL('agent-finding-report.php',chat).pathname
      ||report.searchParams.get('agent_id')!==String(agent)||report.searchParams.get('conversation_id')!==String(state.conversation_id))return;
    const exact=row.chat_url?new URL(row.chat_url,location.href):null;
    if(exact&&(exact.origin!==chat.origin||exact.pathname!==chat.pathname||exact.searchParams.get('agent')!==(agent?String(agent):'system')
      ||exact.searchParams.get('conversation_id')!==String(state.conversation_id)||!(/^[1-9]\d*$/).test(exact.searchParams.get('message_id')||'')))return;
    const key=`vp3:page-specialist:${owner}:${agent}:${state.conversation_id}:${report.searchParams.get('specialist')}`;
    try{if(localStorage.getItem(key)===row.token)return;localStorage.setItem(key,row.token);}catch{}
    clear();const title=document.createElement('strong');title.textContent=row.name;
    const text=document.createElement('p');text.textContent=row.text;
    const source=document.createElement('a');source.href=(exact||report).href;source.textContent=exact?'Open Chat post':'View specialist report';
    const discuss=document.createElement('button');discuss.type='button';discuss.textContent='Discuss in Chat';
    discuss.addEventListener('click',async()=>{
      if(!foreground()||mine!==generation)return;
      const cid=state.conversation_id;
      const action={kind:'chat',agent_id:agent,conversation_id:cid};
      if(exact)action.message_id=Number(exact.searchParams.get('message_id'));
      else action.discussion='Let’s discuss this update from '+row.name+': '+row.text;
      if(await window.VP3AgentOrb?.activityAction?.(action))clear();
      else if(foreground()&&mine===generation){text.textContent=row.text+' Open the source to continue.';}
    });
    const close=document.createElement('button');close.type='button';close.textContent='Dismiss';close.onclick=clear;
    card.append(title,text,source,discuss,close);card.hidden=false;position();nextNotice=Date.now()+60000;
    if(autoGreet&&exact&&row.post_voice?.message_id===Number(exact.searchParams.get('message_id'))&&Number.isSafeInteger(row.post_voice.run_id)){
      openerVoice=row.post_voice;
    }
    if(row.speech_enabled===true&&autoGreet&&voiceEnabled&&window.STONEFELLOW_NOTIFICATION_CENTER?.announceWhen){
      const control=new AbortController();voiceController=control;
      const allowed=()=>!control.signal.aborted&&autoGreet&&voiceEnabled&&mine===generation&&foreground()&&!busy(true)&&!card.hidden;
      void Promise.resolve(window.STONEFELLOW_NOTIFICATION_CENTER.announceWhen(row.name+'. '+row.text,allowed,{signal:control.signal,autoReply:false}))
        .catch(()=>{}).finally(()=>{if(voiceController===control)voiceController=null;});
    }
  }
  function observation(visible=foreground()){return context({action:'pulse',after_id:cursor,visible,focused:visible,
    page_busy:!visible||busy(),activity_observed_at:Date.now(),activity_sequence:++sequence});}
  async function tick(mine){
    if(tickController||Date.now()<nextTick||!foreground()||!state?.enabled)return;
    nextTick=Date.now()+30000;const control=new AbortController();tickController=control;
    const timeout=setTimeout(()=>control.abort(),185000);
    try{await request(cfg.presentationEndpoint,context({action:'initiative_tick',private_only:busy()}),control.signal);}
    catch(_){nextTick=Date.now()+60000;}
    finally{clearTimeout(timeout);if(tickController===control)tickController=null;if(mine===generation&&foreground())schedule(1000);}
  }
  function schedule(delay=10000){clearTimeout(timer);if(current())timer=setTimeout(()=>void poll(),delay);}
  async function poll(){
    if(controller||!foreground())return;
    const mine=generation,control=new AbortController();controller=control;const timeout=setTimeout(()=>control.abort(),10000);
    try{
      const boot=!state;
      const url=new URL(cfg.pageEngagementEndpoint,location.href);url.searchParams.set('agent_id',String(agent));
      const input=boot?null:observation();
      const wantsOpener=openerPending&&!busy()&&(boot||state.enabled);
      if(wantsOpener){if(boot)url.searchParams.set('page',cfg.specialistPage);else input.page=cfg.specialistPage;}
      const data=await request(url.href,input,control.signal);
      if(mine!==generation||!foreground()||!valid(data.state))return;
      if(!boot&&(data.state.conversation_id!==state.conversation_id||data.state.policy_revision!==state.policy_revision)){
        state=null;clear();return;
      }
      state=data.state;failures=0;
      if(boot)cursor=state.latest_id; // Opening another page never replays old unread posts.
      else if(!input.page_busy&&Date.now()>=nextNotice){
        for(const row of (Array.isArray(state.updates)?state.updates:[]).slice(0,1))present(row,mine);
        cursor=Math.max(cursor,state.latest_id);
      }
      if(wantsOpener&&!busy()&&Object.hasOwn(data.state,'opener')){
        openerPending=false;
        if(card.hidden)showOpener(data.state.opener,mine);
      }
      if(!boot&&!input.page_busy&&openerVoice&&!busy()){
        const row=openerVoice;openerVoice=null;void speak(row,mine);
      }
      if(state.enabled&&!boot)void tick(mine);
    }catch(error){
      failures=Math.min(5,failures+1);
      if(error.status===409){state=null;clear();}
    }finally{
      clearTimeout(timeout);if(controller===control)controller=null;
      if(mine===generation&&foreground())schedule(state?.enabled?Math.min(120000,10000*2**failures):60000);
    }
  }
  function pause(){
    generation++;clearTimeout(timer);controller?.abort();controller=null;voiceController?.abort();clear();
    if(state?.enabled&&!denied&&window.VP3_ORB_CONFIG===cfg)void fetch(cfg.pageEngagementEndpoint,{method:'POST',credentials:'same-origin',keepalive:true,
      headers:{'Content-Type':'application/json','X-VP3-Working-Attention':binding},body:JSON.stringify({...observation(false),csrf_token:cfg.csrf})}).catch(()=>{});
  }
  function wake(){if(foreground()){schedule(0);}else pause();}
  function dispose(){pause();disposed=true;tickController?.abort();card.remove();}
  document.addEventListener('input',()=>{lastInput=Date.now();voiceController?.abort();},true);
  document.addEventListener('visibilitychange',wake);
  for(const event of ['focus','blur','online','offline','pageshow','vp3:participant-selection-changed','vp3:phone-attention-changed'])window.addEventListener(event,wake);
  for(const event of ['stonefellow:session-expired','stonefellow:logout'])window.addEventListener(event,dispose);
  window.addEventListener('stonefellow:agent-voice',event=>{voiceEnabled=event.detail?.enabled!==false;if(!voiceEnabled)voiceController?.abort();});
  window.addEventListener('vp3:agent-auto-greet',event=>{
    autoGreet=event.detail?.enabled===true;
    if(!autoGreet){openerVoice=null;voiceController?.abort();}
  });
  window.addEventListener('storage',event=>{if(event.key!==`vp3:agent-voice-sync:${owner}`)return;try{
    const update=JSON.parse(event.newValue);if(typeof update?.enabled==='boolean'){voiceEnabled=update.enabled;if(!voiceEnabled)voiceController?.abort();}
  }catch{}});
  window.addEventListener('pagehide',pause);window.addEventListener('resize',position);
  window.VP3AgentPageEngagement=Object.freeze({refresh:wake,dispose,status:()=>({enabled:state?.enabled===true,
    stopped:disposed||denied,focused:foreground(),checking:Boolean(controller),working:Boolean(tickController),failures})});wake();
})();
