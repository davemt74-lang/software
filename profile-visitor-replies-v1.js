(() => {
  'use strict';
  const CONTRACT='vp3.profile-visitor-replies.v1';
  const statuses=['off','pending_verification','enabled','stopped'];
  const verificationStatuses=[null,'queued','sending','sent','failed','uncertain'];
  const positive=value=>Number.isSafeInteger(value)&&value>0;
  const element=(tag,className,text)=>{const node=document.createElement(tag);if(className)node.className=className;if(text!==undefined)node.textContent=text;return node;};
  const button=text=>{const node=element('button','profile-agent-panel-action',text);node.type='button';return node;};
  function projection(value,cid){
    if(!value||value.contract!==CONTRACT||typeof value.ready!=='boolean'||value.conversation_id!==cid
      ||!Number.isSafeInteger(value.revision)||value.revision<0||!statuses.includes(value.status)
      ||![null,'account','email'].includes(value.channel)
      ||!(value.destination_label===null||(typeof value.destination_label==='string'&&value.destination_label.length<=254))
      ||typeof value.channels?.account!=='boolean'||typeof value.channels?.email!=='boolean'
      ||typeof value.account_preference_enabled!=='boolean'||!verificationStatuses.includes(value.verification_status)
      ||!positive(value.server_now_ms))return null;
    return value;
  }
  function sameOriginLink(value){
    if(typeof value!=='string'||!value)return null;
    try{const url=new URL(value,location.href);return url.origin===location.origin&&['https:','http:'].includes(url.protocol)?url.href:null;}catch{return null;}
  }
  function requestId(){
    const bytes=new Uint8Array(16);crypto.getRandomValues(bytes);return Array.from(bytes,value=>value.toString(16).padStart(2,'0')).join('');
  }
  function mount(options){
    const {shell,thread,form,settingsHost}=options;
    if(!shell||!thread||!form||!settingsHost||typeof options.context!=='function'||typeof options.request!=='function')return null;
    const card=element('section','profile-reply-notifications');card.hidden=true;card.dataset.profileReplyNotifications='';
    const heading=element('h3','','Reply notifications');
    const explanation=element('p','','Choose how to be notified when the owner replies. Notifications return to this conversation and its saved images.');
    const summary=element('p','profile-reply-notifications-summary');
    const account=button('Use account notifications');account.dataset.profileReplyAccount='';
    const preference=element('p','profile-reply-notifications-preference');
    const preferencesUrl=sameOriginLink(options.preferencesUrl);
    const emailBox=element('div','profile-reply-notifications-email');
    const emailLabel=element('label','','Email me the owner’s reply');
    const email=element('input');email.type='email';email.autocomplete='email';email.maxLength=190;email.id='profileReplyNotificationEmail';emailLabel.htmlFor=email.id;
    const emailAction=button('Send verification email');emailAction.dataset.profileReplyEmail='';
    const emailHelp=element('p','','Confirm your email using the link we send. Emails include the owner’s reply and a secure link to this chat and its images.');
    const owner=typeof options.ownerName==='string'&&options.ownerName.trim()?options.ownerName.trim().slice(0,160):'the profile owner';
    const emailDisclosure=element('p','','Your verified email will be shared with '+owner+' and saved with this conversation in their contacts. This is optional.');
    emailBox.append(emailLabel,email,emailHelp,emailDisclosure,emailAction);
    const actions=element('div','profile-agent-panel-actions');
    const stop=button('Stop reply notifications');stop.dataset.profileReplyStop='';
    const refresh=button('Check notification status');refresh.dataset.profileReplyRefresh='';
    actions.append(stop,refresh);
    const notice=element('p','profile-reply-notifications-notice');notice.setAttribute('role','status');
    card.append(heading,explanation,summary,account,preference,emailBox,actions,notice);settingsHost.append(card);
    const prompt=element('div','profile-reply-notifications-prompt');prompt.hidden=true;
    const promptText=element('span');const manage=button('Notify me when there’s a reply');manage.dataset.profileReplyManage='';
    prompt.append(promptText,manage);form.before(prompt);
    let state=null,key='',epoch=0,busy=false,attempt=null,stopped=false,noticeText='';
    let visibilityTimer=0,viewBusy=false,nextViewAttempt=0;
    const viewed=new Set(),visibleSince=new Map();
    function context(){return options.context()||{};}
    function current(){
      const ctx=context();
      if(ctx.key!==key){
        key=ctx.key||'';epoch++;state=null;busy=false;attempt=null;noticeText='';email.value='';viewed.clear();visibleSince.clear();viewBusy=false;nextViewAttempt=0;
        clearTimeout(visibilityTimer);visibilityTimer=0;
      }
      return ctx;
    }
    function validCurrent(captured,cid){const ctx=current();return !stopped&&captured===epoch&&ctx.id===cid&&!ctx.sessionChanged;}
    function statusText(){
      if(!state?.ready)return 'Reply notifications are unavailable right now. Replies remain in this chat.';
      if(state.status==='stopped')return 'Reply notifications are stopped for this conversation.';
      if(state.status==='off')return 'Reply notifications are off for this conversation.';
      if(state.status==='pending_verification'){
        const destination=state.destination_label?' to '+state.destination_label:'';
        if(state.verification_status==='sent')return 'A verification email was sent'+destination+'. Open its link to confirm reply notifications.';
        if(state.verification_status==='failed')return 'The verification email could not be sent'+destination+'. Notifications are not enabled.';
        if(state.verification_status==='uncertain')return 'We could not confirm whether the verification email was sent'+destination+'. Check your email and notification status before trying again.';
        if(state.verification_status==='sending')return 'The verification email is being sent'+destination+'. Notifications stay off until you confirm.';
        return 'The verification email is queued'+destination+'. Notifications stay off until you confirm.';
      }
      if(state.channel==='account')return state.account_preference_enabled?'Reply notifications are enabled through your account.':'This conversation is subscribed, but your account notification preferences currently turn delivery off.';
      return 'Reply notifications are enabled'+(state.destination_label?' for '+state.destination_label:' for your verified email')+'.';
    }
    function render(){
      const ctx=current(),available=!stopped&&positive(ctx.id)&&!ctx.sessionChanged&&Boolean(state);
      card.hidden=!available;
      prompt.hidden=!available||!ctx.awaitingOwner;
      if(!available)return;
      summary.textContent=statusText();notice.textContent=noticeText;
      const editable=ctx.ready===true&&state.ready&&!busy,uncertain=Boolean(attempt);
      promptText.textContent=state.status==='enabled'?'Reply notifications are on.':state.status==='pending_verification'?'Confirm your email to receive replies.':'Waiting for an owner reply?';
      manage.textContent=['enabled','pending_verification'].includes(state.status)?'Manage notifications':'Notify me when there’s a reply';
      manage.disabled=ctx.ready!==true;
      account.hidden=!state.channels.account;
      account.disabled=!editable||!state.account_preference_enabled||(uncertain&&attempt.payload.channel!=='account')||(state.status==='enabled'&&state.channel==='account'&&!uncertain);
      account.textContent=attempt?.payload.channel==='account'?'Retry account notification request':'Use account notifications';
      preference.replaceChildren();preference.hidden=!state.channels.account;
      if(state.channels.account){
        preference.append(document.createTextNode(state.account_preference_enabled?'Account notifications follow your current preferences.':'Account reply notifications are turned off in your preferences.'));
        if(preferencesUrl){const link=element('a','','Notification preferences');link.href=preferencesUrl;preference.append(' ',link);}
      }
      emailBox.hidden=!state.channels.email;
      email.disabled=!editable||uncertain;
      emailAction.disabled=!editable||(uncertain&&attempt.payload.channel!=='email');
      emailAction.textContent=attempt?.payload.channel==='email'?'Retry verification request':'Send verification email';
      stop.hidden=!['enabled','pending_verification'].includes(state.status)&&attempt?.action!=='reply_notifications_stop';
      stop.disabled=!editable||(uncertain&&attempt.action!=='reply_notifications_stop');
      stop.textContent=attempt?.action==='reply_notifications_stop'?'Retry stopping notifications':'Stop reply notifications';
      refresh.disabled=busy||ctx.ready!==true;
    }
    function update(value){
      const ctx=current(),next=projection(value,ctx.id);
      if(!next){state=null;render();return false;}
      if(state&&(next.revision<state.revision||(next.revision===state.revision&&next.server_now_ms<state.server_now_ms)))return false;
      state=next;render();scheduleVisibility();return true;
    }
    async function refreshState(){
      const ctx=current();if(stopped||busy||ctx.ready!==true||!positive(ctx.id))return;
      const captured=epoch,cid=ctx.id;noticeText='Checking the current notification settings…';render();
      try{await options.refresh?.();if(validCurrent(captured,cid)){noticeText='';render();}}
      catch(error){if(!error.stale&&validCurrent(captured,cid)){noticeText='Notification settings could not be refreshed. Your chat remains available.';render();}}
    }
    async function save(action,channel=null){
      const ctx=current();if(stopped||busy||ctx.ready!==true||!positive(ctx.id)||!state?.ready)return;
      if(attempt&&(attempt.action!==action||(action==='reply_notifications_subscribe'&&attempt.payload.channel!==channel)))return;
      if(!attempt){
        const payload={conversation_id:ctx.id,revision:state.revision,request_id:requestId()};
        if(action==='reply_notifications_subscribe'){
          if(!state.channels[channel]||(channel==='account'&&!state.account_preference_enabled))return;
          payload.channel=channel;
          if(channel==='email'){
            const address=email.value.trim();
            if(!address||address.length>190||!email.checkValidity()){noticeText='Enter a valid email address up to 190 characters to verify.';render();email.focus();return;}
            payload.email=address;payload.share_email_with_owner=true;payload.email_owner_answer=true;
          }
        }
        attempt={action,payload};
      }
      const sent=attempt,captured=epoch,cid=ctx.id;busy=true;noticeText=action==='reply_notifications_stop'?'Stopping reply notifications…':'Saving your notification choice…';render();
      try{
        const result=await options.request(sent.action,sent.payload);
        if(!validCurrent(captured,cid))return;
        const next=projection(result.reply_notifications,cid);if(!next)throw new Error('Notification receipt unavailable.');
        const newer=state&&next.revision<state.revision;
        update(next);attempt=null;email.value='';noticeText=newer?'Showing the newer notification settings.':action==='reply_notifications_stop'?'Reply notifications stopped.':next.status==='pending_verification'?'Confirm your email before reply notifications begin.':'Reply notification settings saved.';
      }catch(error){
        if(error.stale||!validCurrent(captured,cid))return;
        if([400,403,404,409,419,422].includes(error.status)){
          attempt=null;noticeText=error.status===409?'The notification settings changed. Check the current status before trying again.':(typeof error.message==='string'?error.message:'This notification request could not be saved.');
        }else noticeText='We could not confirm whether this was saved. Retry keeps the same request; check the current status before changing it.';
      }finally{if(validCurrent(captured,cid)){busy=false;render();}}
    }
    account.addEventListener('click',()=>void save('reply_notifications_subscribe','account'));
    emailAction.addEventListener('click',()=>void save('reply_notifications_subscribe','email'));
    email.addEventListener('keydown',event=>{if(event.key==='Enter'){event.preventDefault();void save('reply_notifications_subscribe','email');}});
    stop.addEventListener('click',()=>void save('reply_notifications_stop'));
    refresh.addEventListener('click',()=>void refreshState());
    manage.addEventListener('click',()=>{options.openSettings?.();card.scrollIntoView({block:'nearest'});heading.tabIndex=-1;heading.focus({preventScroll:true});});
    function canView(){
      const ctx=current();return !stopped&&ctx.ready===true&&ctx.active===true&&positive(ctx.id)&&state?.ready===true
        &&document.visibilityState==='visible'&&document.hasFocus()&&!shell.hidden&&!thread.hidden&&shell.isConnected&&thread.isConnected;
    }
    function visibleOwnerMessages(){
      if(!canView())return [];
      const bounds=thread.getBoundingClientRect(),left=Math.max(0,bounds.left),right=Math.min(innerWidth,bounds.right),top=Math.max(0,bounds.top),bottom=Math.min(innerHeight,bounds.bottom);
      if(right-left<20||bottom-top<20)return [];
      return [...thread.querySelectorAll('.profile-agent-message.owner[data-message-id]')].filter(node=>{
        const id=Number(node.dataset.messageId);if(!positive(id)||viewed.has(id))return false;
        const box=node.getBoundingClientRect(),style=getComputedStyle(node),x1=Math.max(left,box.left),x2=Math.min(right,box.right),y1=Math.max(top,box.top),y2=Math.min(bottom,box.bottom);
        if(style.visibility!=='visible'||Number(style.opacity)===0||x2-x1<Math.min(20,box.width)||y2-y1<Math.min(80,box.height*.6))return false;
        const exposed=document.elementFromPoint((x1+x2)/2,(y1+y2)/2);return Boolean(exposed&&node.contains(exposed));
      }).map(node=>Number(node.dataset.messageId));
    }
    function scheduleVisibility(){
      if(stopped)return;clearTimeout(visibilityTimer);visibilityTimer=window.setTimeout(scanVisible,100);
    }
    function scanVisible(){
      visibilityTimer=0;const ids=visibleOwnerMessages(),now=Date.now();
      for(const id of visibleSince.keys())if(!ids.includes(id))visibleSince.delete(id);
      for(const id of ids)if(!visibleSince.has(id))visibleSince.set(id,now);
      const ready=ids.filter(id=>now-visibleSince.get(id)>=750).slice(0,50);
      if(ready.length&&!viewBusy&&now>=nextViewAttempt)void acknowledge(ready);
      if(ids.length)visibilityTimer=window.setTimeout(scanVisible,Math.max(150,viewBusy?750:Math.min(1000,Math.max(0,nextViewAttempt-now))));
    }
    async function acknowledge(ids){
      const ctx=current(),captured=epoch,cid=ctx.id;
      const present=visibleOwnerMessages(),messages=ids.filter(id=>present.includes(id));if(!messages.length)return;
      viewBusy=true;nextViewAttempt=Date.now()+10000;
      try{
        const result=await options.request('reply_notifications_viewed',{conversation_id:cid,message_ids:messages});
        if(!validCurrent(captured,cid))return;
        const receipt=result.reply_views,confirmed=receipt?.message_ids;
        if(receipt?.contract!=='vp3.profile-visitor-reply-viewed.v1'||receipt.conversation_id!==cid||!Array.isArray(confirmed)||confirmed.some(id=>!positive(id)||!messages.includes(id)))throw new Error('Viewed receipt unavailable.');
        confirmed.forEach(id=>{viewed.add(id);visibleSince.delete(id);});
        // Historical replies can have no view ledger. An empty/partial receipt
        // is not a view, and must not turn the visibility scan into a hot loop.
        nextViewAttempt=messages.every(id=>confirmed.includes(id))?0:Date.now()+10000;
      }catch(error){if(!error.stale&&validCurrent(captured,cid)&&[400,403,404,419,422].includes(error.status))visibleSince.clear();}
      finally{if(validCurrent(captured,cid)){viewBusy=false;scheduleVisibility();}}
    }
    const observer=typeof MutationObserver==='function'?new MutationObserver(scheduleVisibility):null;
    observer?.observe(thread,{childList:true,subtree:true,attributes:true,attributeFilter:['hidden','class']});
    const onVisibility=()=>{if(!canView())visibleSince.clear();scheduleVisibility();};
    const listeners=[[thread,'scroll',scheduleVisibility],[window,'resize',scheduleVisibility],[window,'focus',onVisibility],[window,'blur',onVisibility],[document,'visibilitychange',onVisibility],[window,'vp3:profile-agent-visibility',onVisibility],[window,'vp3:profile-agent-open',onVisibility]];
    for(const [target,name,listener] of listeners)target.addEventListener(name,listener,{passive:true});
    return {
      update,
      refresh(){current();render();scheduleVisibility();},
      reset(dispose=false){
        epoch++;key='';state=null;busy=false;attempt=null;noticeText='';email.value='';viewed.clear();visibleSince.clear();viewBusy=false;nextViewAttempt=0;clearTimeout(visibilityTimer);visibilityTimer=0;
        if(dispose){stopped=true;observer?.disconnect();for(const [target,name,listener] of listeners)target.removeEventListener(name,listener);}
        card.hidden=true;prompt.hidden=true;
      }
    };
  }
  window.VP3ProfileVisitorRepliesV1={mount};
})();
