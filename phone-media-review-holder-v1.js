(() => {
  'use strict';
  window.VP3PhoneMediaReviewsHolderV1=({request,submission,openEditor})=>{
    const hosts=['phone-media-reviews','phone-media-retake-requests'].map(id=>document.getElementById(id)).filter(Boolean);
    const endpoint=new URL(document.getElementById('phone-location').dataset.endpoint,location.href);
    if(!hosts.length||endpoint.origin!==location.origin)return null;
    const make=(tag,text)=>{const n=document.createElement(tag);if(text!==undefined)n.textContent=text;return n;};
    const labels={received:'Received',reviewed:'Owner reviewed',retake_requested:'Retake requested',retake_expired:'Retake expired',new_take_received:'New take received',approved:'Approved'};
    let device=null,enabled=false,binding='',serial=0,busy=false,last=0,rows=[],key='',preview=null,fileController=null,selected='',pendingFocus='';
    const visible=()=>enabled&&!document.hidden&&navigator.onLine!==false;
    const available=()=>visible()&&hosts.some(h=>!h.closest('[role="tabpanel"]')?.hidden);
    function clearPreview(){fileController?.abort();fileController=null;if(preview){preview.node.pause?.();preview.node.remove();URL.revokeObjectURL(preview.url);preview=null;}}
    function clear(){serial++;busy=false;rows=[];key='';last=0;selected=pendingFocus='';clearPreview();for(const h of hosts)h.replaceChildren();}
    async function refresh(force=false,focus=''){
      if(!available()||busy||!force&&Date.now()-last<15000)return;const s=serial,d={...device};busy=true;last=Date.now();
      try{const data=await request('media_review_list',{device_id:d.id,generation:d.generation});
        if(s!==serial||!visible())return;let nextRows=Array.isArray(data.reviews)?data.reviews:[];
        if(selected&&!nextRows.some(r=>r.review_ref===selected)){
          const exact=await request('media_review_read',{device_id:d.id,generation:d.generation,review_ref:selected});
          if(s!==serial||!visible())return;nextRows=[exact.review,...nextRows.slice(0,29)];
        }
        rows=nextRows;
        const next=JSON.stringify(rows);if(next!==key){key=next;render();}
        const target=focus||pendingFocus;if(target){const card=hosts[0].querySelector('[data-media-review-ref="'+target+'"]');if(card){pendingFocus='';card.tabIndex=-1;card.focus();card.scrollIntoView({block:'nearest'});}}
      }catch(e){if(s===serial){clearPreview();key='';for(const h of hosts){h.replaceChildren(make('p',e.message||'Could not read current media review status.'));const retry=make('button','Refresh media reviews');retry.type='button';retry.onclick=()=>void refresh(true);h.append(retry);}}}
      finally{if(s===serial)busy=false;}
    }
    function render(){
      clearPreview();
      hosts.forEach((host,index)=>{
        const list=index===0?rows:rows.filter(r=>r.state==='retake_requested'&&r.retake?.state==='pending');
        host.replaceChildren(make('h2',index===0?'Media review status':'Media retake requests'));
        const status=make('p',list.length?'':'No '+(index===0?'submitted media reviews':'pending retake requests')+'.');status.role='status';host.append(status);
        const refreshButton=make('button','Refresh media reviews');refreshButton.type='button';refreshButton.onclick=()=>void refresh(true);host.append(refreshButton);
        for(const row of list){
          if(!/^[a-f0-9]{32}$/.test(row.review_ref)||!labels[row.state])continue;
          const card=make('article');card.dataset.mediaReviewRef=row.review_ref;
          card.append(make('strong',row.title),make('p',labels[row.state]));
          if(row.retake){card.append(make('p',row.retake.instructions),make('small','Retake '+row.retake.state.replaceAll('_',' ')+' · '+new Date(row.retake.expires_epoch*1000).toLocaleString()));}
          const actions=make('div');actions.className='phone-media-review-actions';card.append(actions);
          const view=make('button','View this file');view.type='button';actions.append(view);
          view.onclick=async()=>{
            if(!visible())return;const s=serial;clearPreview();const controller=new AbortController();fileController=controller;const timer=setTimeout(()=>controller.abort(),20000);view.disabled=true;
            try{const response=await fetch(endpoint,{method:'POST',credentials:'same-origin',cache:'no-store',redirect:'error',signal:controller.signal,headers:{'Content-Type':'application/json','X-VP3-Phone':'1'},
              body:JSON.stringify({action:'media_review_file',device_id:device.id,generation:device.generation,review_ref:row.review_ref})});
              if(!response.ok)throw Error('This shared file is no longer available.');
              const blob=await response.blob();if(s!==serial||!visible()||controller.signal.aborted)return;
              if(!blob.size||blob.size>32*1024*1024||!(row.media_type==='photo'?/^image\/(png|jpeg|webp)$/:/^video\/(mp4|webm|quicktime)$/).test(blob.type))throw Error('Media preview unavailable.');
              const node=make(row.media_type==='photo'?'img':'video'),url=URL.createObjectURL(blob);node.src=url;
              if(row.media_type==='photo')node.alt=row.title;else{node.controls=true;node.playsInline=true;node.preload='metadata';}preview={node,url};card.append(node);
            }catch(e){if(s===serial&&visible())status.textContent=e.message;}finally{clearTimeout(timer);if(fileController===controller)fileController=null;view.disabled=false;}
          };
          if(row.state==='retake_requested'&&row.retake?.state==='pending'){
            const retake=make('button','Capture / choose retake');retake.type='button';actions.append(retake);
            retake.onclick=async()=>{
              if(!visible())return;const s=serial;retake.disabled=true;
              try{const data=await request('media_review_read',{device_id:device.id,generation:device.generation,review_ref:row.review_ref});
                if(s!==serial||!visible())return;const current=data.review;
                if(current.state!=='retake_requested'||current.retake?.state!=='pending')throw Error('This retake request changed. Refresh its status.');
                if(submission?.setRetake(current)!==true)throw Error('Finish or discard the file already in review before selecting a retake.');
                await openEditor?.();document.getElementById('phone-media-submit')?.scrollIntoView({block:'nearest'});
              }catch(e){if(s===serial)status.textContent=e.message;}finally{retake.disabled=false;}
            };
          }
          if(row.has_history){const versions=make('details'),contents=make('div');versions.append(make('summary','Take history'),contents);
            versions.addEventListener('toggle',async()=>{if(!versions.open||!visible())return;const s=serial;contents.textContent='Reading take history…';
              try{const data=await request('media_review_read',{device_id:device.id,generation:device.generation,review_ref:row.review_ref});if(s!==serial||!visible())return;
                contents.replaceChildren(...data.review.versions.map(v=>make('p',v.title+' · '+(labels[v.state]||v.state))));
              }catch(e){if(s===serial)contents.textContent=e.message;}});card.append(versions);}
          host.append(card);
        }
      });
    }
    const timer=setInterval(()=>void refresh(),15000);
    for(const id of ['phone-tab-editor','phone-tab-requests'])document.getElementById(id)?.addEventListener('click',()=>setTimeout(()=>void refresh(true),0));
    window.addEventListener('vp3:phone-media-submitted',()=>void refresh(true));
    document.addEventListener('visibilitychange',()=>{if(document.hidden){clearPreview();serial++;busy=false;}else void refresh(true);});
    window.addEventListener('pagehide',()=>{clearInterval(timer);clear();});
    return {bind(d,active){const next=d?.status==='approved'&&d.editor_access?.enabled===true?d:null;
      const value=next?[next.id,next.generation,next.local_media_scope,next.editor_access.revision].join(':'):'';
      if(value!==binding||enabled!==!!active){clear();binding=value;}device=next;enabled=!!active&&!!next;
      hosts.forEach(h=>h.hidden=!enabled);if(enabled)void refresh();},
      async openNotification(ref){if(!/^[a-f0-9]{32}$/.test(ref)||!visible())return;selected=pendingFocus=ref;await openEditor?.();await refresh(true,ref);}};
  };
})();
