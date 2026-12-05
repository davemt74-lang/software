(() => {
  'use strict';
  const root=document.querySelector('[data-trip-view]');
  if(!root)return;
  const message=root.querySelector('[data-trip-message]'),eta=root.querySelector('[data-trip-eta]'),mapHost=root.querySelector('[data-trip-map]');
  let capability='',generation=0,controller=null;
  let map=null,marker=null,line=null,timer=null,reading=false,closed=false;
  const coordinates=value=>Array.isArray(value)&&value.length===2&&value.every(Number.isFinite)&&Math.abs(value[0])<=90&&Math.abs(value[1])<=180;

  function clearMap(){marker?.remove();line?.remove();marker=line=null;mapHost.hidden=true;}
  function clear(messageText){eta.hidden=true;eta.textContent='';clearMap();message.textContent=messageText;}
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
      const hasEta=Number.isSafeInteger(trip?.arrival_epoch)&&trip.valid_until>trip.server_epoch;
      eta.hidden=!hasEta;
      eta.textContent=hasEta?'ETA '+new Date(trip.arrival_epoch*1000).toLocaleTimeString([],{hour:'numeric',minute:'2-digit'}):'';
      message.textContent=trip?.state==='live'?(hasEta?'Live trip updates':'Waiting for a route estimate.'): 'Waiting for fresh GPS.';
      if(trip?.mode==='map')draw(trip.point,trip.path);else clearMap();
    }catch{if(attempt===generation)clear('Connection interrupted. Checking for trip updates…');}
    finally{
      clearTimeout(timeout);
      if(attempt===generation){controller=null;reading=false;if(!closed&&!document.hidden)timer=setTimeout(refresh,5000);}
    }
  }
  document.addEventListener('visibilitychange',()=>{
    clearTimeout(timer);
    if(document.hidden){if(!closed)clear('Checking for trip updates…');}else void refresh();
  });
  function openLink(){
    generation++;clearTimeout(timer);controller?.abort();reading=false;
    capability=location.hash.slice(1);
    closed=!/^[a-f0-9]{32}\.[a-f0-9]{64}$/.test(capability);
    clear(closed?'This trip link has ended or is unavailable.':'Opening trip link…');
    if(!closed)void refresh();
  }
  window.addEventListener('hashchange',openLink);
  openLink();
})();
