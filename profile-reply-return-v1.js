(()=>{
  'use strict';
  const configNode=document.getElementById('replyReturnConfig'),button=document.getElementById('replyReturnOpen'),status=document.getElementById('replyReturnStatus');
  if(!configNode||!button||!status)return;
  let config;try{config=JSON.parse(configNode.textContent);}catch{return;}
  const fragment=location.hash.slice(1),token=fragment.startsWith('token=')?fragment.slice(6):fragment;
  // Keep the bearer out of later history entries, requests and referrers.
  history.replaceState(null,'',location.pathname+location.search);
  if(!/^[a-f0-9]{64}$/.test(token)){status.textContent='This return link is incomplete. Open the full link from your notification.';return;}
  let endpoint;try{endpoint=new URL(config.endpoint,location.href);}catch{return;}
  if(endpoint.origin!==location.origin)return;
  button.disabled=false;status.textContent='The conversation will open after you choose Open conversation.';
  let busy=false;
  button.addEventListener('click',async()=>{
    if(busy)return;busy=true;button.disabled=true;status.textContent='Opening your conversation…';
    const controller=new AbortController(),timeout=setTimeout(()=>controller.abort(),12000);
    try{
      const response=await fetch(endpoint,{method:'POST',credentials:'same-origin',cache:'no-store',referrerPolicy:'no-referrer',
        signal:controller.signal,
        headers:{'Content-Type':'application/json'},body:JSON.stringify({action:'reply_notifications_return',username:config.username,
          profile_token:config.profile_token,conversation_namespace:config.conversation_namespace,token})});
      const data=await response.json();
      if(!response.ok||data.ok!==true)throw new Error(typeof data.error==='string'?data.error:'The conversation could not be opened. Try again.');
      const id=Number(data.conversation_id),reply=Number(data.reply_message_id??0);
      if(!Number.isSafeInteger(id)||id<1||!Number.isSafeInteger(reply)||reply<0)throw new Error('The conversation could not be confirmed. Try again.');
      const target=new URL(config.profile_path,location.href);
      if(target.origin!==location.origin)throw new Error('The conversation could not be confirmed.');
      target.searchParams.set('username',config.username);target.searchParams.set('profile_conversation',String(id));
      if(reply>0)target.searchParams.set('profile_reply',String(reply));
      // Only non-secret selectors leave the return page; ordinary authority is
      // checked again when the widget loads this exact conversation.
      location.replace(target.href);
    }catch(error){status.textContent=controller.signal.aborted?'Opening the conversation timed out. Choose Open conversation to try again.':(error instanceof Error?error.message:'The conversation could not be opened. Try again.');button.disabled=false;}
    finally{clearTimeout(timeout);busy=false;}
  });
})();
