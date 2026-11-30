(() => {
  'use strict';
  const cfg=window.VP3_ADMIN_AGENT_V1;if(!cfg||window.VP3AdminAgentV1||!Number.isSafeInteger(cfg.owner_id)||cfg.owner_id<1)return;
  const endpoint=new URL(cfg.endpoint,location.href);if(endpoint.origin!==location.origin)return;
  const create=(tag,text)=>{const n=document.createElement(tag);if(text)n.textContent=text;return n;};
  const key='vp3:admin-agent:'+cfg.owner_id;
  let state=null,preparing=null,frame=null,ready=false,pendingText='',sentPending=false,conversation=0,disposed=false,returnFocus=null,handshakeTimer=0;
  const bar=create('form');bar.className='vp3-orb-bar vp3-agent-composer vp3-admin-agent-composer';bar.setAttribute('aria-label','Admin Agent chatbar');
  const tools=create('button','+');tools.type='button';tools.setAttribute('aria-label','Admin Agent tools');
  const input=create('textarea');input.rows=1;input.maxLength=6000;input.placeholder='Message the Admin Agent…';input.setAttribute('aria-label','Message the Admin Agent');
  const voice=create('button','◉');voice.type='button';voice.setAttribute('aria-label','Start Admin Agent voice conversation');
  const send=create('button','↑');send.type='submit';send.setAttribute('aria-label','Send Admin Agent message');
  bar.append(tools,input,voice,send);
  const launcher=create('button','Admin Agent');launcher.type='button';launcher.className='vp3-admin-agent-launcher';launcher.setAttribute('aria-expanded','false');
  const panel=create('section');panel.className='vp3-admin-agent-panel';panel.hidden=true;panel.setAttribute('role','dialog');panel.setAttribute('aria-label','Admin Agent');
  const header=create('header'),title=create('strong','VP3 Admin'),history=create('select'),fresh=create('button','New chat'),close=create('button','×');
  history.setAttribute('aria-label','Recent Admin conversations');fresh.type=close.type='button';close.setAttribute('aria-label','Close Admin Agent');
  fresh.disabled=true;
  header.append(title,history,fresh,close);
  const notice=create('p');notice.className='vp3-admin-agent-notice';notice.setAttribute('role','status');
  const host=create('div');host.className='vp3-admin-agent-frame';panel.append(header,notice,host);
  document.body.append(bar,launcher,panel);document.body.classList.add('vp3-admin-agent-active');
  try{input.value=sessionStorage.getItem(key+':draft')||'';}catch{}
  const current=()=>!disposed&&window.VP3_ADMIN_AGENT_V1===cfg&&!window.VP3ParticipantContinuity?.selectedContext?.();
  function layout(){
    input.style.height='auto';input.style.height=Math.min(160,input.scrollHeight)+'px';
    const sidebar=document.querySelector('.admin-sidebar'),rect=sidebar?.getBoundingClientRect();
    const edge=innerWidth>900&&rect&&rect.left<=1&&rect.right>0&&rect.right<innerWidth/2?Math.ceil(rect.right):0;
    bar.style.setProperty('--vp3-chat-sidebar-edge',edge+'px');
    document.documentElement.style.setProperty('--vp3-admin-agent-space',Math.ceil(innerHeight-bar.getBoundingClientRect().top+20)+'px');
  }
  const observer=new ResizeObserver(layout);observer.observe(bar);if(document.querySelector('.admin-sidebar'))observer.observe(document.querySelector('.admin-sidebar'));
  input.addEventListener('input',()=>{layout();try{sessionStorage.setItem(key+':draft',input.value);}catch{}});layout();
  function hide(){panel.hidden=true;pendingCommand='';if(!ready)pendingText='';launcher.setAttribute('aria-expanded','false');returnFocus?.focus();}
  function unavailable(error){notice.textContent=error?.message||'The Admin Agent could not be opened. Your draft is still here.';pendingText='';pendingCommand='';if(error?.denied){frame?.remove();frame=null;ready=false;state=null;history.replaceChildren();fresh.disabled=true;}}
  async function request(action){
    const response=await fetch(endpoint,{method:'POST',credentials:'same-origin',cache:'no-store',headers:{'Content-Type':'application/json'},body:JSON.stringify({action,csrf_token:cfg.csrf})});
    const data=await response.json().catch(()=>({ok:false,error:'The Admin Agent did not return a usable response. Your draft is kept in the footer.'}));if(!current())throw Error('Admin Agent context changed. Refresh Admin to continue.');
    if(!response.ok||data.ok!==true){const error=Error(typeof data.error==='string'?data.error:'The Admin Agent is unavailable. Your draft is still here.');error.denied=[401,403,419].includes(response.status);throw error;}
    const url=new URL(data.chat_url,location.href),expected=new URL('../chat.php',endpoint);
    if(data.owner_id!==cfg.owner_id||!Number.isSafeInteger(data.agent_id)||data.agent_id<1||url.origin!==location.origin||url.username||url.password||url.pathname!==expected.pathname||url.searchParams.get('admin_agent')!=='1'||url.searchParams.get('agent')!==String(data.agent_id)||!Array.isArray(data.threads)){const error=Error('The Admin Agent context could not be verified. Refresh Admin to continue.');error.denied=true;throw error;}
    return data;
  }
  function apply(next){
    if(state&&state.agent_id!==next.agent_id){frame?.remove();frame=null;ready=false;conversation=0;}
    state=next;history.replaceChildren(create('option','Recent Admin conversations'));
    fresh.disabled=false;
    history.firstChild.value='';
    for(const row of next.threads.slice(0,30)){if(!Number.isSafeInteger(Number(row.id))||Number(row.id)<1)continue;const item=create('option',String(row.title||'Admin conversation').slice(0,190));item.value=String(row.id);history.append(item);}
    history.value=String(conversation||'');
  }
  function mount(id=0){
    if(!current()||!state)return;
    ready=false;conversation=id;const url=new URL(state.chat_url,location.href);if(id>0)url.searchParams.set('conversation_id',String(id));
    if(!frame){frame=create('iframe');frame.title='VP3 Admin Agent conversation';frame.allow='microphone; camera';host.append(frame);}
    frame.src=url.href;history.value=String(id||'');notice.textContent='Opening Admin conversation…';
    clearTimeout(handshakeTimer);handshakeTimer=setTimeout(()=>{if(!ready&&current()){frame?.remove();frame=null;unavailable(Error('Admin Chat did not finish opening. Your draft is kept in the footer. Try opening it again.'));}},20000);
  }
  async function open(){
    if(!current())return false;
    returnFocus=document.activeElement;panel.hidden=false;launcher.setAttribute('aria-expanded','true');notice.textContent='Preparing Admin Agent…';close.focus();
    try{
      preparing??=request('prepare').finally(()=>{preparing=null;});const next=await preparing;apply(next);
      if(panel.hidden)return false;
      if(!frame){let saved;try{saved=JSON.parse(sessionStorage.getItem(key+':conversation')||'null');}catch{}
        const savedId=saved?.agent_id===state.agent_id&&state.threads.some(row=>Number(row.id)===saved.id)?saved.id:0;
        mount(savedId||Number(state.threads[0]?.id||0));
      }else notice.textContent='';
      return true;
    }catch(error){unavailable(error);return false;}
  }
  function command(kind){if(current()&&ready)frame?.contentWindow?.postMessage({channel:'vp3-orb',kind},location.origin);}
  function flush(){if(!ready||panel.hidden)return;if(pendingText&&!sentPending){sentPending=true;frame.contentWindow.postMessage({channel:'vp3-orb',kind:'compose',text:pendingText},location.origin);}if(pendingCommand){command(pendingCommand);pendingCommand='';}}
  let pendingCommand='';
  tools.addEventListener('click',async()=>{pendingCommand='tools';if(await open())flush();});
  voice.addEventListener('click',async()=>{pendingCommand='voice-toggle';if(await open())flush();});
  launcher.addEventListener('click',()=>panel.hidden?void open():hide());close.addEventListener('click',hide);
  history.addEventListener('change',()=>{const id=Number(history.value);if(pendingText){history.value=String(conversation||'');return;}if(state?.threads.some(row=>Number(row.id)===id))mount(id);});
  fresh.addEventListener('click',async()=>{if(fresh.disabled||pendingText)return;fresh.disabled=true;try{const next=await request('new_chat');apply(next);mount(next.conversation_id);}catch(error){unavailable(error);}finally{fresh.disabled=!state;}});
  bar.addEventListener('submit',async event=>{event.preventDefault();if(!current()||pendingText||!input.value.trim())return;pendingText=input.value;sentPending=false;if(await open())flush();});
  input.addEventListener('keydown',event=>{if(event.key==='Enter'&&!event.shiftKey&&!event.isComposing){event.preventDefault();bar.requestSubmit();}});
  window.addEventListener('message',event=>{
    if(!current()||event.origin!==location.origin||event.source!==frame?.contentWindow||event.data?.channel!=='vp3-orb')return;
    const data=event.data;
    if(data.conversation){const ref=data.conversation;if(Number(ref.agent)!==state?.agent_id||!Number.isSafeInteger(Number(ref.id))||Number(ref.id)<0)return;conversation=Number(ref.id);if(conversation>0)try{sessionStorage.setItem(key+':conversation',JSON.stringify({id:conversation,agent_id:state.agent_id}));}catch{}}
    if(data.kind==='ready'||data.kind==='state'&&typeof data.activity_context?.ready==='boolean'){ready=data.activity_context?.ready!==false;if(ready){clearTimeout(handshakeTimer);notice.textContent='';flush();}}
    if(data.kind==='draft-accepted'){if(input.value===pendingText){input.value='';layout();try{sessionStorage.removeItem(key+':draft');}catch{}}pendingText='';sentPending=false;}
    if(['draft-blocked','draft-conflict'].includes(data.kind)){pendingText='';sentPending=false;notice.textContent='Finish the existing Admin conversation draft first. Your message is kept in the footer.';}
  });
  window.addEventListener('resize',layout);document.addEventListener('keydown',event=>{if(event.key==='Escape'&&!panel.hidden)hide();});
  window.addEventListener('pagehide',()=>{disposed=true;clearTimeout(handshakeTimer);observer.disconnect();});
  async function explain(options={}){
    if(!current()||pendingText)return false;
    const periods={today:'today',week:'this calendar week','7d':'the last 7 calendar days','30d':'the last 30 calendar days',all:'all recorded time'};
    const period=periods[options.period],zone=options.timezone,rank=options.rank;
    if(!period||typeof zone!=='string'||zone.length>80||!/^[A-Za-z_]+(?:\/[A-Za-z0-9_+\-]+){0,2}$/.test(zone)||!['tokens','cost'].includes(rank))return false;
    // Explicitly requested report text is separate from the user's unsent footer draft.
    pendingText=`Explain this Admin dashboard for ${period} in ${zone}, with AI accounts ranked by ${rank==='tokens'?'model tokens':'estimated cost'}.`;
    if(options.asof&&/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}Z$/.test(options.asof))pendingText+=' As of '+options.asof+'.';
    sentPending=false;
    if(await open()){flush();return true;}return false;
  }
  for(const button of document.querySelectorAll('[data-admin-explain]')){
    button.hidden=false;button.addEventListener('click',async()=>{button.disabled=true;button.setAttribute('aria-busy','true');try{await explain(button.dataset);}finally{button.disabled=false;button.removeAttribute('aria-busy');}});
  }
  window.VP3AdminAgentV1={open,close:hide,explain};
})();
