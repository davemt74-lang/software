(() => {
  'use strict';
  const node=(tag,text)=>{
    const element=document.createElement(tag);
    if(text)element.textContent=text;
    return element;
  };
  const action=(label)=>{
    const button=node('button',label);button.type='button';return button;
  };
  const text=(element,value)=>{if(element.textContent!==value)element.textContent=value;};
  const minutes=seconds=>Math.ceil(seconds/60);
  const messages={
    waiting_location:'Waiting for fresh GPS.',
    waiting_direction:'Waiting for enough movement to find places ahead.',
    searching:'Looking for places to eat ahead…',
    unavailable:'Discovery is temporarily unavailable.',
    ready:'Looking for places to eat ahead…',
    empty:'No places to eat matched this stretch.',
    stop_planned:'Continue to the destination or skip the current stop to see more suggestions.'
  };
  function publicOffer(value){
    if(!value?.title||!value.url)return null;
    try{
      const target=new URL(value.url,location.href);
      return target.origin===location.origin&&/\/campaign\/[^/]+$/.test(target.pathname)?target.href:null;
    }catch{return null;}
  }
  window.VP3PhoneDriveDiscoveryV1=({host,request,refresh,remember,previewStop,suggestStop})=>{
    if(!host)return null;
    const owner=Boolean(request),title=node('h3','On the Way'),status=node('p'),toggle=action('Turn on discovery'),
      open=action('Find dinner'),list=node('ul'),source=node('a','© OpenStreetMap contributors');
    status.setAttribute('role','status');open.setAttribute('aria-expanded','false');
    list.hidden=true;source.href='https://www.openstreetmap.org/copyright';source.target='_blank';source.rel='noopener noreferrer';
    source.hidden=true;host.append(title,status);
    if(owner)host.append(toggle);
    host.append(open,list,source);
    const favorite=action('Suggest favorite'),suggestionStatus=node('p');
    if(suggestStop){
      favorite.hidden=true;suggestionStatus.setAttribute('role','status');
      host.append(favorite,suggestionStatus);
    }
    let scope='',fields=null,enabled=false,available=false,expanded=false,lastPoll=0,scanning=false,changing=false,error='';
    let stopPlan=null,suggesting=false,suggestionError='',suggestionIntent=null,sentUntil=0;
    let rendered=[];
    function suggestionActions(now){
      const pending=stopPlan?.suggestion;
      if(pending)sentUntil=0;
      const shared=stopPlan?.shared_favorite;
      const disabled=!available||!stopPlan?.can_suggest||Boolean(pending)||suggesting||sentUntil>now;
      favorite.hidden=!shared;favorite.disabled=disabled;
      if(shared)text(favorite,'Suggest favorite · '+shared.name);
      for(const entry of rendered)if(entry.suggest)entry.suggest.disabled=disabled;
      text(suggestionStatus,pending?'Suggested '+pending.name+' · Waiting for the owner':suggesting?'Calculating the detour…'
        :sentUntil>now?'Suggestion sent.':suggestionError);
    }
    async function sendSuggestion(kind,id){
      const now=Math.floor(Date.now()/1000);
      if(!fields||!stopPlan?.can_suggest||!available||suggesting||sentUntil>now)return;
      const active=scope;
      const key=JSON.stringify([active,stopPlan.revision,kind,id]);
      if(suggestionIntent?.key!==key)suggestionIntent={key,request:crypto.randomUUID()};
      suggesting=true;suggestionError='';suggestionActions(now);
      try{
        await suggestStop({trip_ref:fields.trip_ref,destination_revision:fields.destination_revision,
          stop_revision:stopPlan.revision,source_kind:kind,source_id:id,request_id:suggestionIntent.request});
        if(active===scope){sentUntil=Math.floor(Date.now()/1000)+10;suggestionIntent=null;}
      }catch(error){
        if(active===scope)suggestionError=error.status===409?'This stop is unavailable or a suggestion is awaiting review.'
          :error.status===429?'Wait a moment before suggesting another stop.':'Couldn’t confirm the suggestion. Try again.';
      }finally{suggesting=false;if(active===scope)suggestionActions(Math.floor(Date.now()/1000));}
    }
    favorite.addEventListener('click',event=>{if(event.isTrusted&&stopPlan?.shared_favorite)void sendSuggestion('favorite',stopPlan.shared_favorite.id);});
    function renderStops(stops,canPlan=false){
      // Keep links focused while only the ETA changes.
      const ids=stops.map(stop=>JSON.stringify([stop.id,stop.name,stop.latitude,stop.longitude,stop.offer,stop.phone,canPlan]));
      if(ids.length!==rendered.length||ids.some((id,i)=>rendered[i]?.id!==id)){
        rendered=stops.map((stop,i)=>{
          const item=node('li'),timing=node('p'),maps=node('a','Directions');
          let suggest=null;
          const target=new URL('https://www.google.com/maps/dir/');
          target.searchParams.set('api','1');target.searchParams.set('destination',stop.latitude+','+stop.longitude);
          maps.href=target.href;maps.target='_blank';maps.rel='noopener noreferrer';maps.referrerPolicy='no-referrer';
          maps.setAttribute('aria-label','Directions to '+stop.name);
          item.append(node('strong',stop.name),timing,maps);
          if(owner&&previewStop&&canPlan&&Number.isFinite(stop.detour_seconds)){
            const preview=action('Preview stop');
            preview.setAttribute('aria-label','Preview stop · '+stop.name);
            preview.addEventListener('click',event=>{
              if(event.isTrusted&&available&&fields)void previewStop('suggestion',stop.id);
            });
            item.append(preview);
          }
          if(suggestStop&&canPlan&&Number.isFinite(stop.detour_seconds)){
            suggest=action('Suggest a stop');
            suggest.setAttribute('aria-label','Suggest stop · '+stop.name);
            suggest.addEventListener('click',event=>{if(event.isTrusted)void sendSuggestion('suggestion',stop.id);});
            item.append(suggest);
          }
          if(typeof stop.phone==='string'&&/^\+[1-9][0-9]{7,14}$/.test(stop.phone)){
            const call=node('a','Call restaurant');
            call.className='phone-drive-call';
            call.href='tel:'+stop.phone;
            call.setAttribute('aria-label','Call '+stop.name);
            call.addEventListener('click',event=>{
              if(!event.isTrusted){event.preventDefault();return;}
              const drawer=owner?window.VP3PhoneWorkspaceV1:null;
              if(typeof drawer?.openPlaceDialer==='function'){
                event.preventDefault();
                drawer.openPlaceDialer(stop.phone,stop.name,call);
              }
            });
            item.append(call);
          }
          const offerUrl=publicOffer(stop.offer);
          if(offerUrl){
            const offer=node('a','VP3 · '+stop.offer.title);offer.href=offerUrl;
            item.append(offer);
          }
          if(owner&&remember&&fields){
            const selected={...fields},group=node('div'),result=node('p');
            group.className='phone-memory-stop-actions';result.setAttribute('role','status');
            for(const [choice,label,done] of [
              ['save','Save this stop','Stop saved.'],['prefer','More like this','Preference saved for future suggestions.'],
              ['visit','We stopped here','Visit confirmed.']
            ]){
              const control=action(label);
              control.setAttribute('aria-label',label+' · '+stop.name);
              control.addEventListener('click',async event=>{
                if(!event.isTrusted||!available||!fields||fields.trip_ref!==selected.trip_ref||fields.device_id!==selected.device_id)return;
                control.disabled=true;
                try{await remember({choice,...selected,stop_id:stop.id});text(result,done);}
                catch(error){text(result,error.status===409?'This option changed. Review the current stops.':error.status===503?'Run Database Upgrade to use Location memory.':'Couldn’t update Location memory.');}
                finally{control.disabled=false;}
              });
              group.append(control);
            }
            item.append(group,result);
          }
          return {id:ids[i],item,timing,suggest};
        });
        list.replaceChildren(...rendered.map(entry=>entry.item));
      }
      for(const [i,stop] of stops.entries()){
        const via=Number.isFinite(stop.detour_seconds)?(stop.detour_seconds?'+ '+minutes(stop.detour_seconds)+' min detour':'Along your route'):'';
        const hours=stop.hours==='24 hours'?'Listed as open 24 hours':'Hours unverified';
        text(rendered[i].timing,[minutes(stop.eta_seconds)+' min away',via,hours].filter(Boolean).join(' · '));
      }
    }
    function showResults(){
      open.setAttribute('aria-expanded',String(expanded));
      text(open,expanded?'Hide dinner options':'Find dinner');
      list.hidden=!expanded||open.hidden;
    }
    open.addEventListener('click',()=>{expanded=!expanded;showResults();});
    if(owner)toggle.addEventListener('click',async event=>{
      if(!event.isTrusted||!fields||changing||!available)return;
      const attempt=scope;changing=true;error='';toggle.disabled=true;
      try{
        await request('drive_discovery_set',{...fields,enabled:!enabled});
        if(attempt===scope)lastPoll=0;
      }catch(err){
        if(attempt===scope)error=err.status===409?'This trip changed.':'Couldn’t change discovery. Try again.';
      }finally{changing=false;await refresh();}
    });
    return {bind(device,connected,now){
      const trip=device?.owner_location?.trip,current=trip?.current;
      const active=Boolean(current&&['on_my_way','nearby'].includes(current.state)&&device.owner_location.point);
      const next=active?device.id+':'+current.trip_ref+':'+(current.plan?.destination_revision??0):'';
      if(next!==scope){
        scope=next;lastPoll=0;expanded=false;error='';suggestionError='';suggestionIntent=null;sentUntil=0;renderStops([]);
      }
      fields=active?{device_id:device.id,trip_ref:current.trip_ref}:null;
      stopPlan=current?.stop_plan;
      if(suggestStop&&fields)fields.destination_revision=current.plan?.destination_revision;
      enabled=Boolean(active&&current.drive);
      available=Boolean(connected&&(trip?.drive_ready||enabled||stopPlan?.can_plan));
      host.hidden=!active||(!owner&&!enabled&&!stopPlan?.shared_favorite&&!stopPlan?.suggestion);
      if(host.hidden){renderStops([]);return;}
      const drive=current.drive;
      toggle.disabled=!available||changing;
      text(toggle,enabled?'Turn off discovery':'Turn on discovery');
      const count=drive?.state==='found'?drive.count:0;
      const statusText=count===1?'I found one place to eat ahead.':count>1?'I found '+count+' places to eat ahead.':'';
      text(status,error||(enabled?statusText||messages[drive.state]||'':!owner?'':trip.drive_ready
        ?'Use live GPS with routing and OpenStreetMap to find places to eat ahead on this trip.'
        :'On the Way needs a routing and map places provider.'));
      open.hidden=!count;
      const stops=count?drive.stops:[];
      source.hidden=!count;
      renderStops(stops,Boolean(stopPlan?.can_plan&&(owner?stopPlan.live:Object.hasOwn(stopPlan,'can_suggest'))));
      if(suggestStop)suggestionActions(now);
      showResults();
      if(!owner||!enabled||!available||scanning||changing||document.hidden||Date.now()-lastPoll<16000
          ||drive.retry_epoch>now||['waiting_direction','waiting_location','stop_planned'].includes(drive.state))return;
      const attempt=scope;
      scanning=true;lastPoll=Date.now();
      void request('drive_discovery_scan',fields).then(result=>{if(result.refreshed&&attempt===scope)return refresh();})
        .catch(()=>{}).finally(()=>{scanning=false;});
    }};
  };
})();
