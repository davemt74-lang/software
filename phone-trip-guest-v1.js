(() => {
  'use strict';
  const root=document.querySelector('[data-trip-view]');
  if(!root)return;
  const message=root.querySelector('[data-trip-message]'),eta=root.querySelector('[data-trip-eta]'),mapHost=root.querySelector('[data-trip-map]');
  let capability='',generation=0,controller=null;
  let map=null,marker=null,line=null,timer=null,reading=false,closed=false;
  let lastFix=0,clockDelta=0,expiryTimer=null,etaTimer=null;
  const replies=root.querySelector('[data-pickup-replies]'),feedback=root.querySelector('[data-pickup-feedback]');
  const buttons=[...replies.querySelectorAll('button')];
  let sending=false,replyRevision=0;
  const serverNow=()=>Math.floor(Date.now()/1000)+clockDelta;
  const waiting=()=>[window.VP3PhoneTripStatusV1.gpsAge(lastFix,serverNow()),'Waiting for fresh GPS.'].filter(Boolean).join(' · ');
  const coordinates=value=>Array.isArray(value)&&value.length===2&&value.every(Number.isFinite)&&Math.abs(value[0])<=90&&Math.abs(value[1])<=180;

  function clearMap(){marker?.remove();line?.remove();marker=line=null;mapHost.hidden=true;}
  function clear(messageText){replies.hidden=true;clearTimeout(expiryTimer);clearTimeout(etaTimer);eta.hidden=true;eta.textContent='';clearMap();message.textContent=messageText;}
  function draw(point,path){
    if(!window.L||!coordinates(point)){clearMap();return;}
    mapHost.hidden=false;
    if(!map){
      map=L.map(mapHost,{scrollWheelZoom:false,maxZoom:14}).setView(point,11);
      void fetch(root.dataset.basemap).then(r=>r.ok?r.json():null).then(data=>{
        if(data)L.geoJSON(data,{interactive:false,pane:'tilePane',style:{color:'#9cb8a4',fillColor:'#e0ebdf',weight:1,fillOpacity:1}}).addTo(map);
      }).catch(()=>{});
      map.attributionControl.setPrefix('');map.attributionControl.addAttribution('Natural Earth');
    }
    map.invalidateSize();
    if(!marker)marker=L.circleMarker(point,{radius:8,color:'#fff',weight:2,fillColor:'#126649',fillOpacity:1}).addTo(map).bindTooltip('Current location');
    else marker.setLatLng(point);
    if(Array.isArray(path)&&path.length>1&&path.every(coordinates)){
      const points=path.map(([latitude,longitude])=>[latitude,point[1]+((longitude-point[1]+540)%360)-180]);
      if(!line)line=L.polyline(points,{color:'#176549',weight:4}).addTo(map);else line.setLatLngs(points);
      map.fitBounds(L.latLngBounds([point,...points]),{padding:[24,24],maxZoom:12,animate:false});
    }else{line?.remove();line=null;map.setView(point,11,{animate:false});}
  }

  async function refresh(){
    if(reading||closed||document.hidden)return;
    reading=true;
    const attempt=generation,fetchController=new AbortController(),timeout=setTimeout(()=>fetchController.abort(),5000);
    controller=fetchController;
    try{
      const response=await fetch(location.pathname,{method:'POST',credentials:'omit',cache:'no-store',signal:fetchController.signal,
        headers:{'Content-Type':'application/json','X-VP3-Trip-Guest':'1'},body:JSON.stringify({capability})});
      if(attempt!==generation)return;
      if(response.status===404){closed=true;clear('This trip link has ended or is unavailable.');return;}
      if(!response.ok)throw Error('Could not load trip');
      const {trip}=await response.json();
      if(attempt!==generation||document.hidden)return;
      clockDelta=trip.server_epoch-Math.floor(Date.now()/1000);
      lastFix=trip.last_fix_epoch;
      replies.hidden=trip.allow_replies!==true;
      replyRevision=trip.reply_revision;
      const live=trip.state==='live'&&trip.fresh_until>serverNow();
      const hasEta=live&&Number.isSafeInteger(trip?.arrival_epoch)&&trip.valid_until>trip.server_epoch;
      eta.hidden=!hasEta;
      eta.textContent=hasEta?'ETA '+new Date(trip.arrival_epoch*1000).toLocaleTimeString([],{hour:'numeric',minute:'2-digit'}):'';
      message.textContent=live?(hasEta?'Live trip updates':'Waiting for a route estimate.'):waiting();
      if(live&&trip?.mode==='map')draw(trip.point,trip.path);else clearMap();
      clearTimeout(expiryTimer);
      clearTimeout(etaTimer);
      if(hasEta)etaTimer=setTimeout(()=>{
        eta.hidden=true;eta.textContent='';
        message.textContent='Waiting for a route estimate.';
      },Math.max(0,trip.valid_until-serverNow())*1000);
      if(live){
        const expires=Math.min(trip.expires_epoch,trip.fresh_until);
        expiryTimer=setTimeout(()=>{
          if(attempt!==generation)return;
          if(serverNow()>=trip.expires_epoch)clear('This trip link has ended or is unavailable.');
          else{eta.hidden=true;eta.textContent='';clearMap();message.textContent=waiting();}
        },Math.max(0,expires-serverNow())*1000);
      }
    }catch{if(attempt===generation)clear(lastFix?waiting():'Connection interrupted. Checking for trip updates…');}
    finally{
      clearTimeout(timeout);
      if(attempt===generation){controller=null;reading=false;if(!closed&&!document.hidden)timer=setTimeout(refresh,5000);}
    }
  }
  replies.addEventListener('click',async event=>{
    const button=event.target.closest('button[data-pickup-choice]');
    if(!button||!event.isTrusted||sending||closed||replies.hidden||document.hidden)return;
    const attempt=generation;
    sending=true;buttons.forEach(b=>b.disabled=true);
    feedback.textContent='Sending…';
    const controller=new AbortController(),timeout=setTimeout(()=>controller.abort(),8000);
    try{
      const response=await fetch(location.pathname,{method:'POST',credentials:'omit',cache:'no-store',signal:controller.signal,
        headers:{'Content-Type':'application/json','X-VP3-Trip-Guest':'1'},
        body:JSON.stringify({capability,choice:button.dataset.pickupChoice,revision:replyRevision})});
      const data=await response.json();
      if(attempt!==generation)return;
      if(data.ok&&data.sent)feedback.textContent='Sent · '+button.textContent;
      else if(response.status===429)feedback.textContent='Wait a few seconds before changing your reply.';
      else if(response.status===409)feedback.textContent='Pickup status changed. Choose again.';
      else if(response.status===403||response.status===404){replies.hidden=true;feedback.textContent='Pickup replies are unavailable.';}
      else throw Error();
    }catch{if(attempt===generation)feedback.textContent='Couldn’t confirm your reply. Try again.';}
    finally{
      clearTimeout(timeout);
      if(attempt===generation){sending=false;buttons.forEach(b=>b.disabled=false);clearTimeout(timer);void refresh();}
    }
  });
  document.addEventListener('visibilitychange',()=>{
    clearTimeout(timer);
    if(document.hidden){if(!closed)clear('Checking for trip updates…');}else void refresh();
  });
  function openLink(){
    generation++;lastFix=0;sending=false;feedback.textContent='';buttons.forEach(b=>b.disabled=false);clearTimeout(timer);controller?.abort();reading=false;
    capability=location.hash.slice(1);
    closed=!/^[a-f0-9]{32}\.[a-f0-9]{64}$/.test(capability);
    clear(closed?'This trip link has ended or is unavailable.':'Opening trip link…');
    if(!closed)void refresh();
  }
  window.addEventListener('hashchange',openLink);
  openLink();
})();
