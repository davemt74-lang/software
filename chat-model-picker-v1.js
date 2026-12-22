// Private interactive Chat only. Keep the choice in this page, separate from Coding and workers.
(() => {
  'use strict';
  const cfg=window.VP3_COGNITIVE_PRESENTATION_V510,config=cfg?.connections;
  const row=document.querySelector('[data-chat-model-owner]'),trigger=row?.querySelector('button');
  if(!trigger||!config||!cfg.csrf||window.VP3ChatModelV1)return;
  const owner=Number(row.dataset.chatModelOwner),agent=Number(cfg.agentId);
  let participant=false,selected=null,controller,inventory=null;
  const allowed=()=>owner>0&&owner===config.owner&&owner===Number(window.STONEFELLOW_CHAT?.userId)
    &&agent===Number(window.STONEFELLOW_CHAT?.agentId)&&!participant&&!window.VP3ParticipantContinuity?.selectedContext?.();
  const element=(tag,text,cls='')=>{
    const node=document.createElement(tag);node.className=cls;if(text)node.textContent=text;return node;
  };
  const dialog=element('dialog','','vp3-model-menu');
  dialog.setAttribute('aria-labelledby','vp3ChatModelTitle');
  const heading=element('h2','Agent Chat model');heading.id='vp3ChatModelTitle';
  const close=element('button','×','vp3-model-close');close.type='button';close.setAttribute('aria-label','Close model selector');
  close.onclick=()=>dialog.close();
  const header=element('header');header.append(heading,close);
  const list=element('div'),local=element('section'),cloud=element('section');
  const info=element('p','Applies to replies in this tab. Tools and the Coding Agent use their own settings.');
  const homeStatus=element('p');homeStatus.setAttribute('role','status');
  const retry=element('button','Refresh models','vp3-model-retry');retry.type='button';
  dialog.append(header,info,list,local,cloud,retry);
  document.body.append(dialog);
  const key=pin=>JSON.stringify([pin?.route,pin?.provider,pin?.model,pin?.funding]);
  function choose(pin){
    selected=pin;
    const label=!pin?'Automatic':(pin.route==='homeserver'?'HomeServer':pin.provider==='openai'?'OpenAI':'Anthropic')+' · '+pin.model;
    trigger.textContent=label;trigger.title=label;trigger.setAttribute('aria-label','Agent Chat model · '+label);
    dialog.close();
  }
  function option(name,caption,pin){
    const button=element('button','','vp3-model-choice');button.type='button';
    button.setAttribute('aria-pressed',String(key(pin)===key(selected)));
    button.append(element('strong',name),element('small',caption));
    button.onclick=()=>{if(allowed())choose(pin);};
    return button;
  }
  async function read(path,fields,signal){
    const url=new URL(path,location.href);
    if(url.origin!==location.origin)throw new Error();
    const response=await fetch(url,{method:'POST',credentials:'same-origin',cache:'no-store',
      body:new URLSearchParams({csrf_token:cfg.csrf,...fields}),signal});
    if(!response.ok)throw new Error(String(response.status));
    const result=await response.json();
    if(!result.ok||!allowed())throw new Error();
    return result;
  }
  async function load(force=false){
    controller?.abort();const request=controller=new AbortController();
    const current=()=>controller===request&&dialog.open&&allowed();
    const timeout=setTimeout(()=>request.abort(),16000);
    retry.disabled=true;
    list.replaceChildren(option('Automatic','Use your Agent compute settings',null));
    local.replaceChildren(element('h3','HomeServer'),homeStatus);
    cloud.replaceChildren(element('h3','Cloud providers'),element('p','Checking access…'));
    homeStatus.textContent='Checking connection…';
    let loaded=false;
    try{
      const result=await read(config.url,{action:'models',agent,owner},request.signal);
      if(!current()||result.owner!==owner||result.agent!==agent)throw new Error();
      cloud.lastChild.remove();
      for(const item of result.cloud){
        const provider=item.provider==='openai'?'OpenAI':'Anthropic';
        cloud.append(option(item.label||item.model,provider+' · '+item.model+(item.funding==='own_key'?' · Personal key':' · VP3 Cloud'),
          {owner,agent,route:'vp3_cloud',provider:item.provider,model:item.model,funding:item.funding}));
      }
      if(!result.cloud.length)cloud.append(element('p',result.pref==='homeserver_only'?'HomeServer only is enabled.':'No Cloud model is available under your current settings.'));
      loaded=true;
      if(result.pref==='vp3_cloud'||!result.home.inventory){
        inventory=null;
        homeStatus.textContent=result.pref==='vp3_cloud'?'VP3 Cloud only is enabled.':
          result.home.connected?'Enable Agent Chat on an updated, paired HomeServer.':result.home.state;
        return;
      }
      homeStatus.textContent='Checking installed models…';
      if(force||!inventory||Date.now()-inventory.at>=15000){
        const data=await read(config.inventory,{},request.signal);
        if(!current())return;
        inventory={at:Date.now(),view:data.inventory};
      }
      const {chat_models:models,state,truncated}=inventory.view;
      if(state!=='reported'||!Array.isArray(models)){
        homeStatus.textContent=state==='reported'||state==='unsupported'?'Update HomeServer to select individual models.':'Local models are unavailable. Check Ollama on HomeServer.';return;
      }
      homeStatus.textContent=models.length?'Local only. No Cloud fallback.'+(truncated?' Showing a partial inventory.':''):'No local Chat models were reported.';
      for(const item of models){
        local.append(option(item.model,'Ollama · HomeServer',{owner,agent,route:'homeserver',model:item.model,proof:item.proof}));
      }
    }catch(error){
      if(!current())return;
      inventory=null;homeStatus.textContent=error.message==='429'?'Wait 15 seconds before checking again.':'Could not check HomeServer. Refresh to try again.';
      if(!loaded)cloud.lastChild.textContent='Cloud model information is unavailable.';
    }finally{clearTimeout(timeout);if(current())retry.disabled=false;}
  }
  function scope(){
    row.hidden=!allowed();
    if(row.hidden){controller?.abort();inventory=null;dialog.close();}
  }
  trigger.addEventListener('click',()=>{
    if(!allowed())return;
    dialog.showModal();void load();
  });
  retry.onclick=()=>void load(true);
  dialog.addEventListener('close',()=>controller?.abort());
  dialog.addEventListener('click',event=>{if(event.target===dialog){
    const r=dialog.getBoundingClientRect();
    if(event.clientX<r.left||event.clientX>r.right||event.clientY<r.top||event.clientY>r.bottom)dialog.close();
  }});
  window.addEventListener('vp3:participant-task-context',event=>{participant=Number(event.detail?.participant_id)>0;scope();});
  for(const event of ['vp3:participant-selection-changed','vp3:chat-context-ready','pageshow'])window.addEventListener(event,scope);
  window.addEventListener('pagehide',()=>{controller?.abort();inventory=null;dialog.close();});
  window.VP3ChatModelV1=Object.freeze({selection:()=>allowed()&&selected?{...selected}:null});
  scope();
})();
