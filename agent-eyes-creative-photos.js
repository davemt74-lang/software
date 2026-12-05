(() => {
  'use strict';
  function mount(host,adapter,currentProfile) {
    const button=host.querySelector('[data-creative-open]'),section=host.querySelector('[data-creative-content]');
    const field=k=>section.querySelector('[data-creative-'+k+']');
    const preview=field('preview'),status=field('status'),consent=field('agree'),style=field('style');
    const save=field('save'),revoke=field('revoke');
    let session=null;
    function close() {
      session?.controller.abort();session=null;section.hidden=true;button.setAttribute('aria-expanded','false');
      preview.removeAttribute('src');preview.hidden=true;consent.checked=false;status.textContent='';
    }
    function sameChat(a,b){return a&&b&&a.owner_user_id===b.owner_user_id&&a.agent_id===b.agent_id&&a.conversation_id===b.conversation_id;}
    function valid(s) {return session===s&&String(currentProfile()?.id)===s.id&&!s.controller.signal.aborted;}
    function controls() {
      const s=session,p=currentProfile(),bound=adapter.liveSensoryContext?.();
      save.disabled=!s?.permission||s.busy||!consent.checked||!s.photo||!sameChat(s.binding,bound)||
        p?.consentRevision!==s.visual||!p?.recognitionEnabled||!p.portraits?.some(item=>item.image===s.photo);
      revoke.hidden=!s?.permission?.enabled;revoke.disabled=!!s?.busy;style.disabled=!!s?.busy;consent.disabled=!!s?.busy;
    }
    function paint(s,grant){
      s.permission=grant;style.value=grant.style||'surprise';consent.checked=false;
      save.textContent=grant.enabled?'Update permission':'Allow creative images';
      status.textContent=grant.enabled?'Enabled for Chat #'+grant.conversation_id+'.':
        'Creative images are off for this participant.';
      if(!s.photo)status.textContent+=' A saved face photo on this device is needed to grant permission.';
      else if(!s.binding)status.textContent+=' Open a saved Agent Chat to choose the destination.';
      controls();
    }
    async function open(){
      close();const p=currentProfile();if(!p)return;
      const s={id:String(p.id),visual:p.consentRevision,photo:p.recognitionEnabled?(p.portraits?.at(-1)?.image||''):'',
        binding:adapter.liveSensoryContext?.(),controller:new AbortController(),permission:null,busy:false};
      session=s;section.hidden=false;button.setAttribute('aria-expanded','true');
      field('name').textContent='Creative images for '+p.name;
      field('destination').textContent=s.binding?'Destination: this private Agent Chat (#'+s.binding.conversation_id+').':'Open a saved Agent Chat to enable sharing.';
      if(s.photo){preview.src=s.photo;preview.hidden=false;}
      status.textContent='Loading permission…';controls();
      try{const grant=await adapter.creativePhoto(s.id,{},s.controller.signal);if(valid(s))paint(s,grant);}
      catch(e){if(valid(s))status.textContent=e.message||'Photo permission is unavailable.';}
    }
    async function change(allow){
      const s=session;if(!s?.permission||s.busy||!valid(s))return;
      controls();if(allow&&save.disabled)return;
      s.busy=true;controls();status.textContent='Saving permission…';
      const data={allow,revision:s.permission.revision};
      if(allow)Object.assign(data,{participant_agrees:true,photo:s.photo,visual_revision:s.visual,style:style.value,
        conversation_id:s.binding.conversation_id,agent_id:s.binding.agent_id});
      try{const grant=await adapter.creativePhoto(s.id,data,s.controller.signal);if(valid(s))paint(s,grant);}
      catch(e){if(valid(s)){status.textContent=e.message||'Permission could not be saved.';if(e.status===409)s.permission=null;}}
      finally{if(valid(s)){s.busy=false;controls();}}
    }
    function refresh() {
      const profile=currentProfile();
      button.disabled=!profile;
      button.title=profile?'':'Choose a saved participant to manage creative images';
      if(session&&(String(profile?.id)!==session.id||profile?.consentRevision!==session.visual))close();
      else if(session)controls();
    }
    refresh();
    button.hidden=typeof adapter.creativePhoto!=='function';button.addEventListener('click',()=>section.hidden?void open():close());
    consent.addEventListener('change',controls);
    save.addEventListener('click',()=>void change(true));revoke.addEventListener('click',()=>void change(false));
    return {open,close,refresh};
  }
  window.VP3EyesCreativePhotos={mount};
})();
