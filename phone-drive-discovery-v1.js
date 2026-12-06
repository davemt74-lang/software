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
  const categories={dinner:'Dinner',coffee:'Coffee',fuel:'Fuel',restroom:'Restrooms'};
  const defaults={category:'coffee',min_minutes:5,max_minutes:20,detour_minutes:5};
  const messages={
    waiting_location:'Waiting for fresh GPS.',
    waiting_direction:'Waiting for enough movement to find places ahead.',
    searching:'Looking for places to eat ahead…',
    unavailable:'Discovery is temporarily unavailable.',
    ready:'Looking for places to eat ahead…',
    empty:'No places to eat matched this stretch.',
    stop_planned:'Continue to the destination or skip the current stop to see more suggestions.'
  };
  function parseSearch(speech){
    const numbers='zero one two three four five six seven eight nine ten eleven twelve thirteen fourteen fifteen sixteen seventeen eighteen nineteen twenty'.split(' ');
    let phrase=speech.toLowerCase().replace(/(\d)\s*[-–—]\s*(?=\d)/g,'$1 to ').replace(/[^\w\s-]+/g,' ').replace(/-/g,' ').replace(/\s+/g,' ').trim();
    phrase=phrase.replace(/\btwenty (one|two|three|four|five|six|seven|eight|nine)\b/g,(_,word)=>20+numbers.indexOf(word))
      .replace(/\bthirty\b/g,'30').replace(new RegExp('\\b('+numbers.join('|')+')\\b','g'),word=>numbers.indexOf(word));
    const match=phrase.match(/^(?:(?:find|look for|search for) )?(coffee(?: shops?)?|fuel|gas(?: stations?)?|restrooms?|bathrooms?|toilets?|dinner|restaurants?)\b/);
    if(!match)return null;
    const settings={...defaults,category:match[1].startsWith('coffee')?'coffee':/^(fuel|gas)/.test(match[1])?'fuel'
      :/^(restroom|bathroom|toilet)/.test(match[1])?'restroom':'dinner'};
    let rest=phrase.slice(match[0].length).trim();
    rest=rest.replace(/^(?:(?:between|in) )?(\d+) (?:to|through|and) (\d+) minutes?(?: ahead| away)?\b/,
      (_,min,max)=>{settings.min_minutes=Number(min);settings.max_minutes=Number(max);return '';}).trim();
    rest=rest.replace(/^(?:with |and )?(?:(?:no more than|up to|maximum|max) )?(?:a )?(\d+) minutes? (?:of )?detour\b/,
      (_,max)=>{settings.detour_minutes=Number(max);return '';}).trim();
    if(rest&&!/^please$/.test(rest)||settings.min_minutes<5||settings.max_minutes>30||settings.max_minutes<=settings.min_minutes
        ||settings.detour_minutes>10)return null;
    return settings;
  }
  function publicOffer(value){
    if(!value?.title||!value.url)return null;
    try{
      const target=new URL(value.url,location.href);
      return target.origin===location.origin&&/\/campaign\/[^/]+$/.test(target.pathname)?target.href:null;
    }catch{return null;}
  }
  window.VP3PhoneDriveDiscoveryV1=({host,request,refresh,remember,previewStop,suggestStop,previewVoiceStop,addVoiceStop})=>{
    if(!host)return null;
    const owner=Boolean(request),title=node('h3','On the Way'),status=node('p'),toggle=action('Turn on discovery'),
      open=action('Find dinner'),list=node('ul'),source=node('a','© OpenStreetMap contributors');
    status.setAttribute('role','status');open.setAttribute('aria-expanded','false');
    list.hidden=true;source.href='https://www.openstreetmap.org/copyright';source.target='_blank';source.rel='noopener noreferrer';
    source.hidden=true;host.append(title,status);
    if(owner)host.append(toggle);
    const searchForm=node('form'),category=node('select'),searchButton=action('Search route'),voice=action('Say a stop search');
    searchForm.className='phone-drive-search';searchForm.hidden=true;
    const searchStatus=node('p');searchStatus.setAttribute('role','status');searchStatus.hidden=true;
    function label(value,field){const control=node('label',value);control.append(field);return control;}
    function number(min,max,value){
      const input=node('input');input.type='number';input.min=min;input.max=max;input.value=value;input.required=true;return input;
    }
    const min=number(5,29,defaults.min_minutes),max=number(6,30,defaults.max_minutes),detour=number(0,10,defaults.detour_minutes);
    for(const [value,title] of Object.entries(categories))category.append(new Option(title,value));
    searchButton.type='submit';
    searchForm.append(label('Stop type',category),label('From (min ahead)',min),label('To (min ahead)',max),label('Max detour (min)',detour),searchButton,voice);
    if(owner)host.append(searchForm,searchStatus);
    const review=owner&&previewVoiceStop&&addVoiceStop?window.VP3PhoneStopVoiceReviewV1?.({host,preview:previewVoiceStop,add:addVoiceStop}):null;
    host.append(open,list,source);
    const favorite=action('Suggest favorite'),suggestionStatus=node('p');
    if(suggestStop){
      favorite.hidden=true;suggestionStatus.setAttribute('role','status');
      host.append(favorite,suggestionStatus);
    }
    let scope='',fields=null,enabled=false,available=false,expanded=false,lastPoll=0,scanning=false,changing=false,error='';
    let stopPlan=null,suggesting=false,suggestionError='',suggestionIntent=null,sentUntil=0;
    let search=null,searchKey='',destinationRevision=null,searching=false,dictation=null,spokenSearch=null;
    let rendered=[],errandScope='';
    const errandHost=node('section');
    if(owner)host.append(errandHost);
    const errands=owner?window.VP3RouteErrandsV1?.({host:errandHost,request,scope:()=>fields,current:()=>Boolean(fields&&!errandHost.hidden),
      onFind:()=>{review?.cancel();dictation?.cancel();spokenSearch=null;},onAdded:()=>void refresh()}):null;
    function showSearchMessage(value){text(searchStatus,value);searchStatus.hidden=!value;}
    function setSearchInputs(value){category.value=value.category;min.value=value.min_minutes;max.value=value.max_minutes;detour.value=value.detour_minutes;}
    function searchControls(){
      searchButton.disabled=category.disabled=min.disabled=max.disabled=detour.disabled=!available||changing||searching;
      voice.disabled=!available||changing||searching;
      text(voice,dictation?.active?'Stop listening':'Say a stop search');
    }
    async function submitSearch(settings,spoken=false){
      if(!fields||!available||searchForm.hidden||searching||!enabled)return;
      if(settings.min_minutes>=settings.max_minutes){showSearchMessage('The end of the time window must be later than the start.');return;}
      errands?.reset();review?.cancel();spokenSearch=null;
      const attempt=scope;searching=true;searchControls();showSearchMessage('Updating route search…');
      try{
        await request('drive_discovery_search',{...fields,destination_revision:destinationRevision,...settings});
        if(attempt===scope){
          expanded=true;lastPoll=0;showSearchMessage('');
          if(spoken)spokenSearch={key:JSON.stringify(settings),until:Date.now()+45000};
        }
      }catch(error){
        if(attempt===scope)showSearchMessage(error.status?error.message:'Couldn’t update the route search. Try again.');
      }finally{searching=false;searchControls();await refresh();}
    }
    searchForm.addEventListener('submit',event=>{
      event.preventDefault();if(!event.isTrusted)return;
      void submitSearch({category:category.value,min_minutes:min.valueAsNumber,max_minutes:max.valueAsNumber,detour_minutes:detour.valueAsNumber});
    });
    voice.addEventListener('click',event=>{
      if(!event.isTrusted||searchForm.hidden||!available)return;
      if(dictation?.active){dictation.cancel();showSearchMessage('');return;}
      errands?.reset();review?.cancel();spokenSearch=null;
      const attempt=scope;
      const current=()=>scope===attempt&&!searchForm.hidden&&available&&!document.hidden;
      dictation=window.VP3TaskDictationV1?.capture({current,onStatus:showSearchMessage,onEnd:()=>{dictation=null;searchControls();},onText:(value,final)=>{
        if(!final||!current())return;
        const command=parseSearch(value);
        if(!command){showSearchMessage('Try “Find coffee 10 to 20 minutes ahead, with up to a five-minute detour,” or use the filters.');return;}
        setSearchInputs(command);void submitSearch(command,true);
      }});
      searchControls();
    });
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
          :error.status===422&&kind==='suggestion'?'This stop no longer matches the route search.'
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
            const call=node('a',search&&search.category!=='dinner'?'Call place':'Call restaurant');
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
        const arrival=search&&Number.isSafeInteger(stop.arrival_epoch)&&stop.arrival_epoch>0
          ?'Destination ETA '+new Date(stop.arrival_epoch*1000).toLocaleTimeString([], {hour:'numeric',minute:'2-digit'}):'';
        text(rendered[i].timing,[minutes(stop.eta_seconds)+' min away',via,arrival,hours].filter(Boolean).join(' · '));
      }
    }
    function showResults(){
      open.setAttribute('aria-expanded',String(expanded));
      text(open,search?(expanded?'Hide stops':'Show stops'):(expanded?'Hide dinner options':'Find dinner'));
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
    return {bind(device,connected,now,busy=false){
      const trip=device?.owner_location?.trip,current=trip?.current;
      const active=Boolean(current&&['on_my_way','nearby'].includes(current.state)&&device.owner_location.point);
      const next=active?device.id+':'+current.trip_ref+':'+(current.plan?.destination_revision??0):'';
      if(next!==scope){
        scope=next;lastPoll=0;expanded=false;error='';suggestionError='';suggestionIntent=null;sentUntil=0;renderStops([]);
        searchKey='';spokenSearch=null;dictation?.cancel();showSearchMessage('');setSearchInputs(defaults);
      }
      fields=active?{device_id:device.id,trip_ref:current.trip_ref}:null;
      stopPlan=current?.stop_plan;
      if(suggestStop&&fields)fields.destination_revision=current.plan?.destination_revision;
      enabled=Boolean(active&&current.drive);
      available=Boolean(connected&&!busy&&(trip?.drive_ready||enabled||stopPlan?.can_plan));
      host.hidden=!active||(!owner&&!enabled&&!stopPlan?.shared_favorite&&!stopPlan?.suggestion);
      const key=[next,current?.route_sharing?.revision,stopPlan?.revision,connected].join(':');
      if(key!==errandScope){errands?.reset();errandScope=key;}
      errandHost.hidden=!active||!connected;
      if(host.hidden){searchForm.hidden=true;dictation?.cancel();review?.bind(null);renderStops([]);return;}
      const drive=current.drive;
      destinationRevision=current.plan?.destination_revision;
      search=drive?.search;
      const applied=JSON.stringify(search??null);
      if(applied!==searchKey){searchKey=applied;if(search)setSearchInputs(search);}
      searchForm.hidden=!owner||!drive||!Object.hasOwn(drive,'search')||!Number.isSafeInteger(destinationRevision);
      voice.hidden=!window.VP3TaskDictationV1||!(window.SpeechRecognition||window.webkitSpeechRecognition);
      if(searchForm.hidden||!available)dictation?.cancel();
      searchControls();
      toggle.disabled=!available||changing;
      text(toggle,enabled?'Turn off discovery':'Turn on discovery');
      const count=drive?.state==='found'?drive.count:0;
      const statusText=search?(count?`${categories[search.category]} · ${Math.min(count,3)} ${count===1?'stop':'stops'} ahead`:drive.state==='empty'
        ?'No stops matched your time window and detour.':['ready','searching'].includes(drive.state)?'Searching your route…':messages[drive.state])
        :count===1?'I found one place to eat ahead.':count>1?'I found '+count+' places to eat ahead.':'';
      text(status,error||(enabled?statusText||messages[drive.state]||'':!owner?'':trip.drive_ready
        ?'Use live GPS with routing and OpenStreetMap to find places to eat ahead on this trip.'
        :'On the Way needs a routing and map places provider.'));
      open.hidden=!count;
      const stops=count?drive.stops:[];
      const routeScope=[scope,current.route_sharing?.revision].join(':');
      const reviewLive=Boolean(connected&&stopPlan?.can_plan&&stopPlan.live&&!stopPlan.stop&&drive?.mode==='route'&&drive.search_ref);
      review?.bind({routeScope,scope:[routeScope,stopPlan?.revision,drive?.search_ref].join(':'),live:reviewLive,
        searchRef:drive?.search_ref,limit:(search?.detour_minutes??5)*60,added:Boolean(stopPlan?.stop),busy:busy||searching||changing,
        options:stops.filter(stop=>Number.isFinite(stop.detour_seconds))});
      if(spokenSearch){
        if(Date.now()>spokenSearch.until||!connected||!enabled||stopPlan?.stop||!stopPlan?.can_plan)spokenSearch=null;
        else if(applied===spokenSearch.key&&reviewLive&&stops.length&&review?.begin())spokenSearch=null;
      }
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
