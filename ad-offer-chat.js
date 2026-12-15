window.VP3AdOfferActions = function (csrf, isOwnChat) {
  'use strict';
  const savedAdOffers = new Map();
  document.addEventListener('click', async event => {
    const button = event.target.closest?.('button[data-ad-offer]');
    if (!button || button.disabled) return;
    if (!isOwnChat()) return;
    const token = button.dataset.adOffer;
    const status = button.nextElementSibling;
    const endpoint = new URL('ad-offer.php', location.href);
    endpoint.searchParams.set('p', token);
    button.disabled = true;
    status.textContent = '';
    try {
      const response = await fetch(endpoint, {method:'POST', credentials:'same-origin', redirect:'error',
        body:new URLSearchParams({csrf_token:csrf})});
      if (!response.ok) throw new Error('Save failed');
      const {label} = await response.json();
      if (!['In Inbox','In Considering'].includes(label)) throw new Error('Unknown offer state');
      savedAdOffers.set(token, label);
      button.textContent = label;
      window.dispatchEvent(new Event('vp3-ad-offer-saved'));
    } catch (_) {
      button.disabled = false;
      status.textContent = 'Could not save this offer. Try again.';
    }
  });

  // Enhance the pair of saved Shop/Save actions only after Chat binds a real assistant message.
  // A standalone offer outside Chat keeps the original save button.
  const refresh=new WeakMap();
  const visible='IntersectionObserver' in window?new IntersectionObserver(entries=>{
    for(const entry of entries)if(entry.isIntersecting){
      visible.unobserve(entry.target);
      refresh.get(entry.target)?.();
    }
  }):null;
  function refreshCards(except){
    if(!isOwnChat())return;
    for(const bar of document.querySelectorAll('[data-chat-offer]')){
      if(bar===except)continue;
      if(visible)visible.observe(bar);else refresh.get(bar)?.();
    }
  }
  window.addEventListener('pageshow',()=>refreshCards());
  window.addEventListener('focus',()=>refreshCards());
  window.addEventListener('vp3:chat-message-persisted',event=>{
    const {element,conversationId,agentId}=event.detail||{};
    const message=Number(element?.dataset.chatMessageId);
    if(!isOwnChat()||element?.dataset.chatMessageRole!=='assistant'||!Number.isSafeInteger(message)||message<1)return;
    const save=element.querySelector('button[data-ad-offer]');
    if(!save)return;
    const token=save.dataset.adOffer;
    const actions=save.closest('.chat-agent-actions');
    const visit=new URL('ad-visit.php',location.href);
    const shop=Array.from(actions?.querySelectorAll('a[href]')||[]).find(a=>{
      const url=new URL(a.href,location.href);
      return url.origin===visit.origin&&url.pathname===visit.pathname&&url.searchParams.get('p')===token;
    });
    if(!shop)return;
    const endpoint=new URL('ad-offer.php',location.href);
    endpoint.searchParams.set('p',token);
    const bar=document.createElement('div'),note=document.createElement('span');
    bar.dataset.chatOffer=token;note.setAttribute('role','status');note.textContent='Loading offer…';
    bar.append(note);
    shop.replaceWith(bar);
    if(save.nextElementSibling?.getAttribute('role')==='status')save.nextElementSibling.remove();
    save.remove();
    let pending=false;
    const active=()=>bar.isConnected&&isOwnChat()&&Number(element.dataset.chatConversationId)===conversationId
      &&Number(element.dataset.chatMessageId)===message&&Number(window.STONEFELLOW_CHAT?.agentId||0)===agentId
      &&Number(window.STONEFELLOW_CHAT_CONTINUITY_V87?.conversationId?.())===conversationId;
    function button(label,operation){
      const control=document.createElement('button');
      control.type='button';control.className='chat-agent-action-button';
      control.textContent=label;control.disabled=!operation;
      if(operation)control.addEventListener('click',()=>run(operation));
      bar.append(control);
    }
    function render(offer){
      const expanded=bar.querySelector('details')?.open;
      bar.replaceChildren();
      if(offer.muted)button('Undo Not Interested','undo');
      else{
        button('Shop Now','shop');
        button(offer.saved||'Save',offer.saved?null:'save');
        if(offer.can_try)button('Try It On','try');
        button('Not Interested','mute');
      }
      if(offer.why){
        const details=document.createElement('details'),title=document.createElement('summary'),reason=document.createElement('p');
        title.textContent='Why this ad?';reason.textContent=offer.why;
        details.append(title,reason);details.open=!!expanded;bar.append(details);
      }
      bar.append(note);
    }
    async function run(operation){
      if(pending||!active())return;
      pending=true;
      for(const control of bar.querySelectorAll('button'))control.disabled=true;
      if(operation!=='view')note.textContent='Working…';
      try{
        const response=await fetch(endpoint,{method:'POST',credentials:'same-origin',cache:'no-store',redirect:'error',
          body:new URLSearchParams({csrf_token:csrf,operation,agent_id:agentId,conversation_id:conversationId,message_id:message})});
        if(!response.ok)throw Error();
        const result=await response.json();
        if(!active())return;
        if(typeof result.offer?.muted!=='boolean'||!['','In Inbox','In Considering'].includes(result.offer.saved))throw Error();
        render(result.offer);note.textContent='';
        if(operation==='shop'){
          const dest=new URL(result.destination);
          if(!['https:','http:'].includes(dest.protocol)||dest.username||dest.password)throw Error();
          location.assign(dest.href);
        }else if(operation==='try'){
          if(result.message!==message||!window.VP3TryOn?.openOffer)throw Error();
          await window.VP3TryOn.openOffer(message,conversationId);
        }else if(operation==='save'){
          savedAdOffers.set(token,result.offer.saved);
          window.dispatchEvent(new Event('vp3-ad-offer-saved'));
          note.textContent=result.offer.saved+'.';
        }else if(operation==='mute'||operation==='undo'){
          note.textContent=result.offer.muted?'You won’t see new ads from this campaign.':'Matching restored for this campaign.';
          refreshCards(bar);
        }
      }catch{
        if(active()){
          bar.replaceChildren();button('Refresh offer','view');note.textContent='This offer could not be opened.';bar.append(note);
        }
      }finally{pending=false;}
    }
    refresh.set(bar,()=>run('view'));
    if(visible)visible.observe(bar);else queueMicrotask(()=>run('view'));
  });

  return function offerButton(endpoint, action) {
    const token = endpoint.searchParams.get('p') || '';
    if (!/^[a-f0-9]{32}$/.test(token) || !isOwnChat()) return '';
    const label = action.label === 'In Inbox' ? action.label : savedAdOffers.get(token) || action.label;
    const saved = label === 'In Inbox' || label === 'In Considering';
    const buttonLabel=saved || label==='Save to Considering' ? label : 'Save offer to Inbox';
    return '<button type="button" class="chat-agent-action-button" data-ad-offer="'+token+'"'+(saved?' disabled':'')+'>'+buttonLabel+'</button><span role="status"></span>';
  };
};
