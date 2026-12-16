(() => {
  'use strict';
  const distance=(a,b)=>{
    const rad=Math.PI/180,dlat=(b.latitude-a.latitude)*rad,dlng=(b.longitude-a.longitude)*rad;
    const h=Math.sin(dlat/2)**2+Math.cos(a.latitude*rad)*Math.cos(b.latitude*rad)*Math.sin(dlng/2)**2;
    return 6371000*2*Math.asin(Math.sqrt(Math.min(1,Math.max(0,h))));
  };
  const formatDistance=metres=>metres===null?'—':metres<1609.344?Math.round(metres/0.3048/10)*10+' ft':(metres/1609.344).toFixed(metres<16093.44?1:0)+' mi';
  const remaining=(end,now)=>{
    if(end===null)return 'Not sharing';if(end===0)return 'Until stopped';
    const seconds=Math.max(0,Math.ceil(end-now));
    return seconds?Math.floor(seconds/60)+':'+String(seconds%60).padStart(2,'0')+' left':'Ended';
  };
  const coordinates=p=>p&&[p.latitude,p.longitude,p.accuracy].every(Number.isFinite)&&Math.abs(p.latitude)<=90&&Math.abs(p.longitude)<=180&&p.accuracy>=0;
  function routeView(trip,owner,destination,fresh,now){
    const route=trip?.route_eta;
    if(!route||!owner||!destination||trip.share_ref!==owner.share_ref||!['on_my_way','nearby'].includes(trip.state))return null;
    if(!fresh||route.status==='waiting_location')return {label:'Paused',note:'Last GPS · '+new Date(owner.fix_at*1000).toLocaleTimeString()};
    if(route.status==='at_stop')return {label:'At stop',note:'Driving ETA resumes after departure',atStop:true};
    const refresh=Number.isSafeInteger(route.retry_epoch)&&route.retry_epoch<=now;
    if(route.status==='estimated'&&Number.isSafeInteger(route.arrival_epoch)&&Number.isSafeInteger(route.valid_until)&&route.valid_until>now&&route.arrival_epoch>now){
      const seconds=route.arrival_epoch-now;
      const minutes=Math.ceil(seconds/60),hours=Math.floor(minutes/60);
      const duration=seconds<60?'Under 1 min':hours?`${hours} hr ${minutes%60} min`:`${minutes} min`;
      return {label:duration,arrival:route.arrival_epoch,refresh,path:Array.isArray(route.path)?route.path:undefined};
    }
    if(route.status==='rerouting')return {label:'Rerouting',note:'Updating the route from the car’s current location',refresh,rerouting:true};
    return route.status==='unavailable'?{label:'Unavailable',note:'Route estimate will retry when available',refresh}
      :{label:'Updating',note:'Estimating from road speeds',refresh};
  }
  function project(device,connected,now){
    const p=device?.owner_location?.point,approved=device?.status==='approved';
    const owner=approved&&coordinates(p)&&/^[a-f0-9]{32}$/.test(p.share_ref||'')
      &&[p.fix_at,p.updated_epoch,p.expires_epoch,p.ends_epoch??0].every(Number.isSafeInteger)
      &&p.fix_at>0&&p.fix_at<=now+5&&p.updated_epoch<=now+5&&p.expires_epoch>now&&(p.ends_epoch??0)>=0&&(!(p.ends_epoch>0)||p.ends_epoch>now)?p:null;
    const phone=approved&&device.allow_location&&['live','stale'].includes(device.location_state)&&coordinates(device)
      &&Number.isSafeInteger(device.fix_at)&&device.fix_at>0&&device.fix_at<=now+5?device:null;
    const ownerFresh=Boolean(owner&&connected&&!owner.paused&&now-owner.updated_epoch<=20&&now-owner.fix_at<60);
    const phoneFresh=Boolean(phone&&connected&&device.location_state==='live'&&now-phone.fix_at<60);
    const trip=device?.owner_location?.trip?.current,chosenDestination=trip?.destination;
    const destination=owner&&coordinates(chosenDestination)?chosenDestination:null;
    const candidate=trip?.stop_plan?.stop;
    const stop=owner&&destination&&candidate&&coordinates({...candidate,accuracy:0})?{...candidate,accuracy:0}:null;
    const target=chosenDestination?destination:phone;
    return {owner,phone,destination,stop,ownerFresh,phoneFresh,distance:owner&&target?distance(owner,target):null,
      route:routeView(trip,owner,destination,ownerFresh,now)};
  }
  window.VP3PhoneTripViewV1=Object.freeze({distance,formatDistance,remaining,project});
  window.VP3PhoneOwnerLocationV1=request=>{
    const get=id=>document.getElementById('phone-owner-'+id),host=get('map');if(!host)return null;
    const status=get('status'),details=get('details'),follow=get('follow'),directions=get('directions'),arrival=get('arrival');
    const roadLegend=get('road-legend'),stats=get('route').parentElement;
    const acknowledgment=get('trip-acknowledgment'),ackButton=get('trip-acknowledge'),ackStatus=get('trip-acknowledgment-status');
    let ack=null;
    let device=null,owner='',ready=false,map=null,viewMode='street',lastPoint='',offset=null,connection=null,roadLine=null;
    const replyButton=get('trip-reply'),replyStatus=get('trip-reply-status');
    const history=window.VP3PhoneTripHistoryV1?.({host:document.getElementById('phone-trip-history'),
      load:async(id,before)=>(await request('trip_history',before?{before}:{})).trip_history});
    const discovery=window.VP3PhoneDriveDiscoveryV1?.({host:document.getElementById('phone-drive-discovery'),
      suggestStop:request?fields=>request('trip_stop_suggest',fields):undefined});
    let routeRequest=null,reply=null;
    let ownerShare='',phoneShare='',streetSource='owner';
    let tiles=null,localLayer=null,fallbackWork=null,tilesFailed=false,framing=false;
    const street=get('street-view');
    function setViewMode(mode){
      viewMode=mode;
      setText(follow,mode==='trip'?'Following trip':'Fit trip');
      if(street)street.hidden=mode==='street'||follow.disabled;
    }
    let pickup=null,pickupMarker=null;
    const pins={owner:{marker:null,ring:null},phone:{marker:null,ring:null},destination:{marker:null,ring:null},stop:{marker:null,ring:null}};
    const now=()=>Math.floor(Date.now()/1000)+(offset??0);
    const setText=(element,text)=>{if(element.textContent!==text)element.textContent=text;};
    const pickupContext=()=>{
      const location=device?.owner_location,trip=location?.trip?.current,point=project(device,ready,now()).owner;
      if(trip&&trip.state!=='ended'&&point?.share_ref===trip.share_ref){
        if(!trip.plan||!['on_my_way','nearby'].includes(trip.state))return null;
        return {key:trip.trip_ref+':'+trip.plan.destination_revision,trip,pending:trip.plan.pickup};
      }
      return location?.pickup_request_ready===true?{key:'request:'+device.id,trip:null,pending:location.pickup_request}:null;
    };
    const leaflet=window.L;
    if(leaflet){
      map=leaflet.map(host,{scrollWheelZoom:false,minZoom:2,maxZoom:19}).setView([22,0],2);
      map.attributionControl.setPrefix(false);
      tiles=leaflet.tileLayer('https://tile.openstreetmap.org/{z}/{x}/{y}.png',{maxZoom:19,referrerPolicy:'origin',attribution:'&copy; <a href="https://www.openstreetmap.org/copyright" target="_blank" rel="noopener noreferrer">OpenStreetMap</a>'});
      tiles.on('tileerror',()=>{tilesFailed=true;void fallback();});
      tiles.on('tileload',()=>{
        tilesFailed=false;
        localLayer?.remove();
        get('map-note').hidden=true;
      });
      map.on('dragstart zoomstart',()=>{if(!framing)setViewMode('manual');});
      map.on('click',event=>{
        if(!pickup?.choosing||get('trip-pickup').hidden||!get('trip-pickup').open||!ready)return;
        pickup.choosing=false;
        draftPickup(event.latlng.lat,event.latlng.lng,0);
      });
    }
    async function fallback(){
      if(!fallbackWork){
        fallbackWork=(async()=>{
          const response=await fetch(new URL('./assets/phone-map/world.json',location.href),{credentials:'same-origin'});
          if(!response.ok)throw Error('Map unavailable');
          const data=await response.json();
          // Keep the fallback below street tiles, so later successful requests restore detail.
          map.createPane('phone-local-basemap').style.zIndex=190;
          const options={interactive:false,pane:'phone-local-basemap'};
          const layer=leaflet.layerGroup();
          leaflet.geoJSON(data,{...options,style:{color:'#a5bcae',weight:1,fillColor:'#edf0e6',fillOpacity:1},attribution:'Natural Earth'}).addTo(layer);
          leaflet.geoJSON(data.regions,{...options,style:{color:'#a5bcae',weight:1,fillOpacity:0}}).addTo(layer);
          for(const [lat,lng,name] of data.cities||[]){
            const label=document.createElement('span');label.textContent=name;
            leaflet.marker([lat,lng],{...options,keyboard:false,icon:leaflet.divIcon({className:'phone-owner-city',html:label,iconSize:[100,18],iconAnchor:[-8,10]})}).addTo(layer);
          }
          return layer;
        })();
      }
      try{localLayer=await fallbackWork;if(tilesFailed&&!map.hasLayer(localLayer))localLayer.addTo(map);}
      catch{fallbackWork=null;}
      if(tilesFailed){get('map-note').textContent='Street map tiles are unavailable. Shared coordinates remain available.';get('map-note').hidden=false;}
    }
    function clearPin(pin){pin.marker?.remove();pin.ring?.remove();pin.marker=null;pin.ring=null;}
    function clearMap(){Object.values(pins).forEach(clearPin);connection?.remove();connection=null;roadLine?.remove();roadLine=null;lastPoint='';}
    function updatePin(key,p,fresh,car=false){
      const pin=pins[key];if(!p){clearPin(pin);return;}
      const position=[p.latitude,p.longitude];
      const colour=key==='stop'?'#c45622':key==='destination'?'#823ab3':fresh?(key==='owner'?'#087f69':'#2766d0'):'#a07030';
      if(pin.marker&&pin.car!==car){pin.marker.remove();pin.marker=null;}
      if(!pin.marker){
        const label=document.createElement('span');
        label.textContent=key==='stop'?'Stop · '+p.name:key==='destination'?p.name:key==='owner'?(owner||'Shared location'):'This phone';
        if(car){
          const icon=document.createElement('span');
          icon.textContent='🚗';
          icon.setAttribute('aria-hidden','true');
          pin.marker=leaflet.marker(position,{title:label.textContent+' · Car',keyboard:false,zIndexOffset:100,
            icon:leaflet.divIcon({className:'phone-owner-position phone-owner-car',html:icon,iconSize:[32,32],iconAnchor:[16,16]})}).addTo(map);
        }else{
          pin.marker=leaflet.circleMarker(position,{className:key==='owner'?'phone-owner-position':'phone-trip-'+key+'-position',radius:key==='owner'?11:7,color:'#fff',weight:2,fillOpacity:1}).addTo(map);
        }
        pin.car=car;
        pin.marker.bindTooltip(label,{direction:'top'});
      }else pin.marker.setLatLng(position);
      if(car)pin.marker.getElement()?.classList.toggle('is-stale',!fresh);
      else pin.marker.setStyle({fillColor:colour});
      if(!pin.ring)pin.ring=leaflet.circle(position,{className:key==='owner'?'phone-owner-accuracy':'phone-trip-'+key+'-accuracy',weight:1,fillOpacity:.12,interactive:false}).addTo(map);else pin.ring.setLatLng(position);
      pin.ring.setStyle({color:colour});pin.ring.setRadius(p.accuracy);pin.marker.bringToFront?.();
    }
    function renderAcknowledgment(trip,point){
      if(!acknowledgment)return;
      const supported=trip&&Object.hasOwn(trip,'acknowledged_epoch');
      if(!supported){ack=null;acknowledgment.hidden=true;return;}
      if(ack?.ref!==trip.trip_ref)ack={ref:trip.trip_ref,epoch:0,pending:false,error:''};
      if(Number.isSafeInteger(trip.acknowledged_epoch)&&trip.acknowledged_epoch>0)ack.epoch=trip.acknowledged_epoch;
      const active=Boolean(point&&point.share_ref===trip.share_ref&&trip.state!=='ended');
      const showButton=Boolean(active&&!ack.epoch&&request);
      const focusStatus=ack.epoch&&document.activeElement===ackButton;
      acknowledgment.hidden=!showButton&&!ack.epoch;
      ackButton.hidden=!showButton;
      ackButton.setAttribute('aria-disabled',String(!ready||ack.pending));
      setText(ackButton,ack.pending?'Sending…':'Got it');
      const message=ack.epoch?window.VP3PhoneTripStatusV1?.acknowledgment(ack.epoch)||'Acknowledged'
        :!ready?'Reconnect to acknowledge this trip.':ack.error;
      setText(ackStatus,message);
      if(focusStatus)ackStatus.focus({preventScroll:true});
    }
    function render(){
      const view=project(device,ready,now()),p=view.owner,phone=view.phone;
      const destination=view.destination,stop=view.stop;
      const trip=device?.owner_location?.trip,current=trip?.current,badge=get('trip-state'),tripStatus=window.VP3PhoneTripStatusV1;
      const paused=Boolean(p&&current?.state!=='ended'&&current&&!view.ownerFresh);
      const tripLabel=tripStatus?.labels[current?.state];
      badge.hidden=!tripLabel;
      if(tripLabel)setText(badge,(paused?(ready?'Paused':'Offline')+' · ': '')+tripLabel+' · '+new Date(current.updated_epoch*1000).toLocaleTimeString());
      tripStatus?.render(get('trip-progress'),trip,{announce:false});
      renderAcknowledgment(current,p);
      const change=get('trip-destination-change'),changed=current?.plan?.destination_changed_epoch;
      change.hidden=!changed||!p;
      if(!change.hidden)setText(change,'Destination changed · '+new Date(changed*1000).toLocaleTimeString());
      const stopStatus=get('trip-stop');
      stopStatus.hidden=!stop;
      const stopLabel=current?.stop_plan?.at_stop?(view.ownerFresh&&current.stop_plan.live?'At ':'Last confirmed at '):'Next stop · ';
      setText(stopStatus,stop?stopLabel+stop.name:'');
      const upcoming=stop?(current?.stop_plan?.upcoming??[]):[];
      const upcomingStatus=get('trip-upcoming');
      if(upcomingStatus){upcomingStatus.hidden=!upcoming.length;setText(upcomingStatus,upcoming.length?'After that · '+upcoming.map(place=>place.name).join(' → '):'');}
      const here=get('trip-here'),hereEpoch=current?.here_epoch;
      here.hidden=!hereEpoch;
      setText(here,hereEpoch?'I’m here · '+new Date(hereEpoch*1000).toLocaleTimeString():'');
      const replyKey=current?.here_ref?device.id+':'+current.here_ref:null;
      if(reply?.key!==replyKey)reply=replyKey?{key:replyKey,pending:false,message:'',epoch:0}:null;
      const replyEpoch=current?.coming_out_epoch||reply?.epoch;
      replyButton.hidden=!reply||!p||p.share_ref!==current?.share_ref||current.state==='ended'||Boolean(replyEpoch);
      replyButton.disabled=!ready||Boolean(reply?.pending);
      const message=replyEpoch?'Coming out sent · '+new Date(replyEpoch*1000).toLocaleTimeString():reply?.message||'';
      replyStatus.hidden=!message;
      setText(replyStatus,message);
      history?.bind(device?.id,trip?.history_ready===true,ready,current?.state==='ended'?current.trip_ref:null);
      discovery?.bind(device,ready,now());
      renderPickup();
      const phoneHealth=get('gps-health');
      phoneHealth.hidden=!device||!tripStatus;
      if(!phoneHealth.hidden)setText(phoneHealth,'This phone · '+tripStatus.gpsHealth(phone,ready,view.phoneFresh));
      const delay=get('trip-delay'),delayMessage=tripStatus?.delayLabel(current?.delay)||'';
      delay.hidden=!delayMessage;
      setText(delay,delayMessage);
      follow.disabled=(!p&&!phone)||!map;
      const ownerKey=p?.share_ref||'',phoneKey=phone?phone.id+':'+(phone.first_fix_at||phone.generation):'';
      if(ownerKey&&ownerKey!==ownerShare){streetSource='owner';setViewMode('street');}
      else if(phoneKey&&phoneKey!==phoneShare){streetSource='phone';setViewMode('street');}
      ownerShare=ownerKey;phoneShare=phoneKey;
      if(street)street.hidden=viewMode==='street'||follow.disabled;
      setText(get('distance'),formatDistance(view.distance));
      const distanceFresh=view.ownerFresh&&(destination||view.phoneFresh);
      const distanceLabel=destination?(distanceFresh?'Distance to destination':'Last known distance to destination'):
        view.distance===null?'Distance apart':distanceFresh?'Live distance':'Last known distance';
      setText(get('distance-label'),distanceLabel);
      setText(get('distance-note'),view.distance!==null?'Approximate · straight-line':current?.destination?.unavailable?'Destination was removed':!p?'Waiting for a shared location':!device?.allow_location?'Phone location permission is off':'Share this phone’s location to see distance');
      setText(get('remaining'),remaining(p?p.ends_epoch??0:null,now()));
      setText(get('route-label'),stop?'ETA at destination':'Driving ETA');
      renderRoute(current,view.route);
      setText(get('owner-legend'),'Shared location · '+(p?(view.ownerFresh?'live':'paused'):'off'));
      setText(get('phone-legend'),'This phone · '+(phone?(view.phoneFresh?'live':'last known'):'not sharing'));
      const destinationLegend=get('destination-legend');
      destinationLegend.hidden=!destination;
      setText(destinationLegend,destination?destination.name:'');
      const stopLegend=get('stop-legend');
      stopLegend.hidden=!stop;
      setText(stopLegend,stop?'Stop · '+stop.name:'');
      get('owner-legend').classList.toggle('is-stale',Boolean(p&&!view.ownerFresh));
      get('phone-legend').classList.toggle('is-stale',Boolean(phone&&!view.phoneFresh));
      if(arrival){
        const a=device?.owner_location?.arrival;
        arrival.hidden=Boolean(current)||!a||!p&&!a.arrived_epoch;
        const messages={phone_location_off:'Share your phone location to detect when '+(owner||'the account owner')+' arrives.',waiting_accuracy:'Arrival alerts are waiting for fresh, accurate locations from both devices.',watching:'Arrival detection on · Watching for '+(owner||'the account owner')+' to reach your shared location.',confirming:'Confirming arrival near your shared location…',already_nearby:(owner||'The account owner')+' is already nearby.'};
        setText(arrival,a?.arrived_epoch?(owner||'The account owner')+' arrived near your shared location at '+new Date(a.arrived_epoch*1000).toLocaleTimeString()+'.':a?.ready===false?'Run Database Upgrade to enable arrival alerts.':messages[a?.state]||'');
        arrival.classList.toggle('is-arrived',Boolean(a?.arrived_epoch));
      }
      directions.hidden=!p;
      if(p){
        setText(status,(view.ownerFresh?'Live location from ':'Last known location from ')+(owner||'the account owner')+(view.ownerFresh?' · Updates about every 5 seconds.':(ready?' · Updates paused':' · Connection offline')+' · '+tripStatus.gpsAge(p.fix_at,now())));
        setText(details,new Date(p.fix_at*1000).toLocaleString()+' · Accuracy ±'+Math.round(p.accuracy)+' m · '+p.latitude.toFixed(5)+', '+p.longitude.toFixed(5));
        const point=destination||p;
        const target=new URL('https://www.google.com/maps/dir/');target.searchParams.set('api','1');target.searchParams.set('destination',point.latitude+','+point.longitude);
        if(stop)target.searchParams.set('waypoints',[stop,...upcoming].map(place=>place.latitude+','+place.longitude).join('|'));
        directions.href=target.href;
        setText(directions,stop?'Directions via stop':destination?'Directions to destination':'Directions');
      }else{
        directions.removeAttribute('href');setText(details,'');setText(status,device?.owner_location?.ready===false?'The account owner needs to run Database Upgrade to share a location.':'No location is being shared. The account owner can use Push location on their connected phones panel.');
      }
      const discoveryPath=Array.isArray(current?.drive?.path)?current.drive.path:[];
      const path=view.ownerFresh&&!view.route?.rerouting&&!view.route?.atStop?(view.route?.path??discoveryPath):[];
      const car=Boolean(view.route||path.length>1);
      roadLegend.hidden=!map||path.length<2;
      setText(roadLegend,view.route?.path?'Remaining route':'Planned route');
      if(!map){get('map-note').hidden=false;return;}
      const signature=JSON.stringify([path,p?.share_ref,p?.latitude,p?.longitude,p?.accuracy,phone?.latitude,phone?.longitude,phone?.accuracy,destination,stop,view.ownerFresh,view.phoneFresh,car]);
      if(lastPoint===signature)return;
      const mapLongitude=longitude=>p?p.longitude+(longitude-p.longitude+540)%360-180:longitude;
      const mapPoint=point=>point?{...point,longitude:mapLongitude(point.longitude)}:null;
      updatePin('owner',p,view.ownerFresh,car);updatePin('phone',mapPoint(phone),view.phoneFresh);
      updatePin('destination',mapPoint(destination),true);
      updatePin('stop',mapPoint(stop),true);
      const positions=[p,stop,destination||(!current?.destination?phone:null)].filter(Boolean).map(point=>[point.latitude,mapLongitude(point.longitude)]);
      const routePoints=path.map(([latitude,longitude])=>[latitude,mapLongitude(longitude)]);
      if(path.length>1){
        if(!roadLine)roadLine=leaflet.polyline(routePoints,{className:'phone-trip-road-route',color:'#127966',weight:5,interactive:false}).addTo(map);
        else roadLine.setLatLngs(routePoints);
        roadLine.bringToBack();
      }else{roadLine?.remove();roadLine=null;}
      if(positions.length===2&&path.length<2){
        if(!connection)connection=leaflet.polyline(positions,{className:'phone-trip-connection',color:'#496c63',weight:2,dashArray:'6 8',interactive:false}).addTo(map);else connection.setLatLngs(positions);
        connection.bringToBack();
      }else{connection?.remove();connection=null;}
      const mapPoints=positions.length?[...positions,...routePoints]:phone?[[phone.latitude,phone.longitude]]:[];
      const mapSize=map.getSize();
      const visible=mapSize.x&&mapSize.y&&!document.getElementById('phone-location-page').hidden;
      framing=true;
      try{
        if(!p&&!phone&&map.hasLayer(tiles)){
          tiles.remove();localLayer?.remove();tilesFailed=false;
          get('map-note').hidden=true;
          map.setView([22,0],2,{animate:false});
        }else if(viewMode==='street'&&visible&&(p||phone)){
          const point=streetSource==='phone'?(phone||p):(p||phone);
          map.setView([point.latitude,point.longitude],17,{animate:false});
        }else if(viewMode==='trip'&&mapPoints.length&&visible){
          const legend=roadLegend.parentElement;
          const top=Math.min(mapSize.y*.48,stats.offsetTop+stats.offsetHeight+20);
          const bottom=Math.min(mapSize.y*.32,mapSize.y-legend.offsetTop+20);
          map.fitBounds(mapPoints,{paddingTopLeft:[24,top],paddingBottomRight:[24,bottom],maxZoom:16,animate:false});
        }
      }finally{framing=false;}
      if(visible&&(p||phone)&&!map.hasLayer(tiles))tiles.addTo(map);
      lastPoint=signature;
    }
    function renderPickup(){
      const panel=get('trip-pickup');if(!panel)return;
      const context=pickupContext(),key=context?.key||'';
      if(pickup?.key!==key){
        pickup=key?{key,draft:null,notice:'',choosing:false,busy:false}:null;
        pickupMarker?.remove();pickupMarker=null;
        panel.open=false;
      }
      panel.hidden=!context;
      if(!context)return;
      const pending=context.pending?.expires_epoch>now()?context.pending:null;
      setText(get('pickup-title'),context.trip?'Meet me here':'Request a pickup');
      setText(get('pickup-send'),context.trip?'Send pickup pin':'Send pickup request');
      setText(get('pickup-withdraw'),context.trip?'Withdraw pickup pin':'Withdraw pickup request');
      const busy=!ready||pickup.busy;
      get('pickup-gps').disabled=busy||!navigator.geolocation;
      get('pickup-map').disabled=busy||!map;
      get('pickup-send').hidden=!pickup.draft;get('pickup-send').disabled=busy;
      get('pickup-withdraw').hidden=!pending;get('pickup-withdraw').disabled=busy;
      const draft=pickup.draft;
      const message=pickup.notice||(draft?'Pin selected · '+draft.latitude.toFixed(5)+', '+draft.longitude.toFixed(5)
        :pending?(context.trip?'Pickup pin sent. Waiting for the owner.':'Pickup requested. Waiting for the owner.'):'Choose a one-time pickup pin.');
      setText(get('pickup-status'),message);
    }
    function draftPickup(latitude,longitude,accuracy){
      if(!pickup||!coordinates({latitude,longitude,accuracy})||accuracy>50){
        if(pickup)pickup.notice='Choose a more accurate location or select a pin on the map.';
        renderPickup();return;
      }
      pickup.draft={latitude,longitude,accuracy,pickup_ref:crypto.randomUUID().replaceAll('-','')};pickup.notice='';
      if(map){
        pickupMarker?.remove();pickupMarker=leaflet.circleMarker([latitude,longitude],{radius:7,color:'#823ab3',dashArray:'3 3',fillOpacity:.4,interactive:false}).addTo(map);
      }
      renderPickup();
    }
    get('pickup-map')?.addEventListener('click',event=>{
      if(!event.isTrusted||!pickup||!ready||pickup.busy||document.hidden)return;
      pickup.choosing=true;pickup.notice='Tap the map where you want to meet.';renderPickup();
      host.scrollIntoView({block:'nearest'});
    });
    get('pickup-gps')?.addEventListener('click',event=>{
      if(!event.isTrusted||!pickup||!ready||pickup.busy||document.hidden||!navigator.geolocation)return;
      const attempt=pickup;attempt.choosing=false;attempt.busy=true;attempt.notice='Getting your location…';renderPickup();
      navigator.geolocation.getCurrentPosition(position=>{
        if(pickup!==attempt)return;
        attempt.busy=false;
        draftPickup(position.coords.latitude,position.coords.longitude,position.coords.accuracy);
      },()=>{
        if(pickup!==attempt)return;
        attempt.busy=false;attempt.notice='Your location is unavailable. Choose a pin on the map.';renderPickup();
      },{enableHighAccuracy:true,maximumAge:0,timeout:10000});
    });
    async function submitPickup(event,withdraw){
      const context=pickupContext(),attempt=pickup;
      const pin=withdraw?context?.pending:attempt?.draft;
      if(!event.isTrusted||!context||!attempt||!pin||attempt.busy||!ready||document.hidden||!request)return;
      attempt.busy=true;attempt.choosing=false;attempt.notice='Sending…';renderPickup();
      try{
        const fields={pickup_ref:pin.pickup_ref};
        if(!withdraw)Object.assign(fields,pin);
        if(context.trip){
          fields.trip_ref=context.trip.trip_ref;
          if(!withdraw)fields.destination_revision=context.trip.plan.destination_revision;
        }
        const action=context.trip?'trip_pickup':'pickup_request';
        const result=await request(withdraw?action+'_withdraw':action,fields);
        if(pickup!==attempt)return;
        if(result.owner_location)device={...device,owner_location:result.owner_location};
        attempt.draft=null;pickupMarker?.remove();pickupMarker=null;
        attempt.notice=withdraw?(context.trip?'Pickup pin withdrawn.':'Pickup request withdrawn.'):'';
      }catch(error){
        if(pickup===attempt)attempt.notice=error.status===409?'This trip changed. Check Location and try again.':'Couldn’t confirm. Try the same action again.';
      }finally{attempt.busy=false;if(pickup===attempt)render();}
    }
    replyButton.addEventListener('click',async event=>{
      const attempt=reply,current=device?.owner_location?.trip?.current;
      if(!event.isTrusted||!ready||document.hidden||replyButton.hidden||!attempt||attempt.pending||!current?.here_ref)return;
      attempt.pending=true;attempt.message='Sending…';render();
      try{
        const result=await request('trip_coming_out',{trip_ref:current.trip_ref,here_ref:current.here_ref});
        const updated=result.device?.owner_location?.trip?.current;
        if(reply!==attempt)return;
        if(result.device?.id!==device?.id||updated?.here_ref!==current.here_ref||!updated.coming_out_epoch)
          throw new Error('Reply unavailable');
        attempt.epoch=updated.coming_out_epoch;attempt.message='';
      }catch(error){
        if(reply===attempt)attempt.message=error.status===409?'This trip changed. Check Location before replying.':'Couldn’t confirm. Tap Coming out to try again.';
      }finally{attempt.pending=false;if(reply===attempt)render();}
    });
    get('pickup-send')?.addEventListener('click',event=>void submitPickup(event,false));
    get('pickup-withdraw')?.addEventListener('click',event=>void submitPickup(event,true));
    function renderRoute(trip,route){
      get('route').hidden=!route;
      setText(get('route-value'),route?.label??'');
      setText(get('route-note'),route?.arrival?'Around '+new Date(route.arrival*1000).toLocaleTimeString([], {hour:'numeric',minute:'2-digit'})+' · Road speeds':route?.note??'');
      if(!request||!route?.refresh||document.hidden||document.getElementById('phone-location-page').hidden)return;
      const ref=trip.trip_ref;
      if(routeRequest?.ref===ref&&(routeRequest.pending||Date.now()-routeRequest.sent<10000))return;
      const attempt={ref,sent:Date.now(),pending:true};
      routeRequest=attempt;
      void request('trip_eta',{trip_ref:ref}).catch(()=>{}).finally(()=>{attempt.pending=false;});
    }
    follow.addEventListener('click',()=>{setViewMode('trip');lastPoint='';render();});
    street?.addEventListener('click',()=>{setViewMode('street');lastPoint='';render();});
    ackButton?.addEventListener('click',async event=>{
      if(!event.isTrusted||document.hidden||!ready||!ack||ack.pending||ack.epoch||ackButton.hidden||!request)return;
      const attempt=ack;
      attempt.pending=true;attempt.error='';render();
      try{
        const result=await request('trip_acknowledge',{trip_ref:attempt.ref});
        const receipt=result.trip_acknowledgment;
        if(receipt?.trip_ref!==attempt.ref||!Number.isSafeInteger(receipt.acknowledged_epoch)||receipt.acknowledged_epoch<=0)throw Error('Trip acknowledgment unavailable');
        attempt.epoch=receipt.acknowledged_epoch;
      }catch(error){
        attempt.error=error.status===409?'This trip ended or changed.':'Couldn’t confirm. Tap Got it to try again.';
      }finally{attempt.pending=false;if(ack===attempt)render();}
    });
    function retryTiles(){
      if(tilesFailed && map?.hasLayer(tiles) && !document.hidden && !document.getElementById('phone-location-page').hidden)tiles.redraw();
    }
    window.addEventListener('online',retryTiles);
    setInterval(()=>{if(!document.hidden)render();},1000);
    function bind(d,name,available){
      if(device?.id!==d?.id||device?.generation!==d?.generation){
        clearMap();ownerShare=phoneShare='';streetSource='owner';setViewMode('street');
        offset=null;
      }
      device=d;owner=name;ready=available;
      const server=d?.owner_location?.server_epoch;
      if(Number.isSafeInteger(server)){
        // A reconnect or a redraw can replay a previous status. Never rewind
        // this pairing's expiry clock and bring an expired pin back to the map.
        const estimate=server-Math.floor(Date.now()/1000);
        offset=offset===null?estimate:Math.max(offset,estimate);
      }
      render();
    }
    return {bind,visible(){requestAnimationFrame(()=>{map?.invalidateSize();lastPoint='';render();retryTiles();});}};
  };
})();
