(() => {
  'use strict';
  window.VP3PhoneOwnerLocationV1=()=>{
    const get=id=>document.getElementById('phone-owner-'+id),host=get('map');if(!host)return null;
    const status=get('status'),details=get('details'),follow=get('follow'),directions=get('directions'),arrival=get('arrival');
    let device=null,owner='',ready=false,map=null,marker=null,accuracy=null,following=true,lastPoint='',offset=0,localMap=false;
    const now=()=>Math.floor(Date.now()/1000)+offset;
    const setText=(element,text)=>{if(element.textContent!==text)element.textContent=text;};
    const leaflet=window.L;
    if(leaflet){
      map=leaflet.map(host,{scrollWheelZoom:false,minZoom:2,maxZoom:19}).setView([22,0],2);
      map.attributionControl.setPrefix(false);
      const tiles=leaflet.tileLayer('https://tile.openstreetmap.org/{z}/{x}/{y}.png',{maxZoom:19,referrerPolicy:'origin',attribution:'&copy; <a href="https://www.openstreetmap.org/copyright" target="_blank" rel="noopener noreferrer">OpenStreetMap</a>'});
      tiles.on('tileerror',()=>void fallback(tiles));tiles.addTo(map);
      map.on('dragstart',()=>{following=false;follow.textContent='Follow owner';});
    }
    async function fallback(tiles){
      if(localMap)return;localMap=true;get('map-note').hidden=false;
      try{
        const response=await fetch(new URL('./assets/phone-map/world.json',location.href),{credentials:'same-origin'});if(!response.ok)throw Error('Map unavailable');const data=await response.json();
        leaflet.geoJSON(data,{interactive:false,pane:'tilePane',style:{color:'#a5bcae',weight:1,fillColor:'#edf0e6',fillOpacity:1}}).addTo(map);
        leaflet.geoJSON(data.regions,{interactive:false,pane:'tilePane',style:{color:'#a5bcae',weight:1,fillOpacity:0}}).addTo(map);
        for(const [lat,lng,name] of data.cities||[]){const label=document.createElement('span');label.textContent=name;leaflet.marker([lat,lng],{interactive:false,keyboard:false,icon:leaflet.divIcon({className:'phone-owner-city',html:label,iconSize:[100,18],iconAnchor:[-8,10]})}).addTo(map);}
        tiles.remove();map.attributionControl.addAttribution('Natural Earth');map.setMaxZoom(9);
        get('map-note').textContent='Street map tiles are unavailable. Showing the local area map.';lastPoint='';render();
      }catch{/* Coordinates and directions remain available without imagery. */}
    }
    function clearMarker(){if(marker){marker.remove();marker=null;}if(accuracy){accuracy.remove();accuracy=null;}lastPoint='';directions.hidden=true;directions.removeAttribute('href');}
    function render(){
      const p=device?.owner_location?.point;
      const valid=device?.status==='approved'&&p&&/^[a-f0-9]{32}$/.test(p.share_ref||'')
        &&[p.latitude,p.longitude,p.accuracy].every(Number.isFinite)&&Math.abs(p.latitude)<=90&&Math.abs(p.longitude)<=180&&p.accuracy>=0
        &&[p.fix_at,p.updated_epoch,p.expires_epoch].every(Number.isSafeInteger)&&p.expires_epoch>now();
      follow.disabled=!valid||!map;
      if(arrival){
        const a=device?.owner_location?.arrival;
        arrival.hidden=!a||!valid&&!a.arrived_epoch;
        const messages={phone_location_off:'Share your phone location to detect when '+(owner||'the account owner')+' arrives.',waiting_accuracy:'Arrival alerts are waiting for fresh, accurate locations from both people.',watching:'Arrival detection on · Watching for '+(owner||'the account owner')+' to reach your shared location.',confirming:'Confirming arrival near your shared location…',already_nearby:(owner||'The account owner')+' is already nearby.'};
        setText(arrival,a?.arrived_epoch?(owner||'The account owner')+' arrived near your shared location at '+new Date(a.arrived_epoch*1000).toLocaleTimeString()+'.':a?.ready===false?'Run Database Upgrade to enable arrival alerts.':messages[a?.state]||'');
        arrival.classList.toggle('is-arrived',Boolean(a?.arrived_epoch));
      }
      if(!valid){clearMarker();details.textContent='';setText(status,device?.owner_location?.ready===false?'The account owner needs to run Database Upgrade to share a location.':'No location is being shared. The account owner can use Push location on their connected phones panel.');return;}
      const fresh=ready&&now()-p.updated_epoch<=20&&now()-p.fix_at<=60;
      setText(status,(fresh?'Live location from ':'Last known location from ')+(owner||'the account owner')+(fresh?' · Updates about every 5 seconds.':' · Updates paused.'));
      details.textContent=new Date(p.fix_at*1000).toLocaleString()+' · Accuracy ±'+Math.round(p.accuracy)+' m · '+p.latitude.toFixed(5)+', '+p.longitude.toFixed(5);
      const target=new URL('https://www.google.com/maps/dir/');target.searchParams.set('api','1');target.searchParams.set('destination',p.latitude+','+p.longitude);directions.href=target.href;directions.hidden=false;
      if(!map){get('map-note').hidden=false;return;}
      const signature=JSON.stringify([p.share_ref,p.latitude,p.longitude,p.accuracy,fresh]);
      if(lastPoint!==signature){
        const position=[p.latitude,p.longitude];
        if(!marker)marker=leaflet.circleMarker(position,{className:'phone-owner-position',radius:9,color:'#fff',weight:3,fillOpacity:1}).addTo(map);else marker.setLatLng(position);
        marker.setStyle({fillColor:fresh?'#087f69':'#a07030'});
        if(!accuracy)accuracy=leaflet.circle(position,{className:'phone-owner-accuracy',weight:1,fillOpacity:.12,color:'#087f69',interactive:false}).addTo(map);else accuracy.setLatLng(position);
        accuracy.setRadius(p.accuracy);
        if(following)map.setView(position,lastPoint?map.getZoom():localMap?7:16,{animate:false});marker.bringToFront();lastPoint=signature;
      }
    }
    follow.addEventListener('click',()=>{following=true;lastPoint='';follow.textContent='Following owner';render();});
    setInterval(()=>{if(!document.hidden)render();},1000);
    return {bind(d,name,available){if(device?.id!==d?.id){clearMarker();following=true;}device=d;owner=name;ready=available;const server=d?.owner_location?.server_epoch;if(Number.isSafeInteger(server))offset=server-Math.floor(Date.now()/1000);render();},visible(){requestAnimationFrame(()=>{map?.invalidateSize();render();});}};
  };
})();
