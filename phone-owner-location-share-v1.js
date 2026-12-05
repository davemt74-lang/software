(() => {
  'use strict';
  window.VP3PhoneOwnerLocationShareV1=({request,allowed,onChange,onStatus,onActivity=()=>{},now=()=>Math.floor(Date.now()/1000)})=>{
    const sessions=new Map(),attempts=new Map();let epoch=0,reading=false;
    const sample=()=>new Promise((resolve,reject)=>{
      if(!window.isSecureContext||!navigator.geolocation){reject(Error('Location is unavailable. Open this page over HTTPS in a browser with location access.'));return;}
      navigator.geolocation.getCurrentPosition(position=>{
        const c=position.coords,p={latitude:c.latitude,longitude:c.longitude,accuracy:c.accuracy,fix_at:Math.floor(position.timestamp/1000)};
        if(![p.latitude,p.longitude,p.accuracy,p.fix_at].every(Number.isFinite)||Math.abs(p.latitude)>90||Math.abs(p.longitude)>180||p.accuracy<0||p.fix_at<=Math.floor(Date.now()/1000)-60){reject(Error('Waiting for a fresh location. Try again.'));return;}
        resolve(p);
      },error=>reject(Object.assign(Error(error.code===1?'Location access was denied. Allow location in your browser to share it.':'Could not get a fresh location. Check location access and try again.'),{denied:error.code===1})),{enableHighAccuracy:true,maximumAge:0,timeout:15000});
    });
    async function start(device,{durationMinutes=0,trip=false,destination='',routeEta=false,autoEndMinutes=0,shortcut='',pickupRequest=''}={}){
      const version=epoch;
      const action=trip?'owner_trip_start':'push_location';
      if(!allowed(device.id))return;
      onStatus('Getting your current location…');
      try{
        let attempt=attempts.get(device.id);
        if(attempt&&(attempt.action!==action||attempt.body.duration_minutes!==durationMinutes||
            (attempt.body.destination_place_id||'')!==destination||Boolean(attempt.body.route_eta)!==routeEta||(attempt.body.shortcut_ref||'')!==shortcut
            ||(attempt.body.pickup_request_ref||'')!==pickupRequest||Number(attempt.body.auto_end_minutes||0)!==autoEndMinutes)){attempts.delete(device.id);attempt=null;}
        if(!attempt){
          const body={device_id:device.id,generation:device.generation,duration_minutes:durationMinutes,request_id:crypto.randomUUID(),...await sample()};
          if(version!==epoch||!allowed(device.id))return;
          if(trip&&destination)body.destination_place_id=destination;
          if(trip&&destination&&routeEta)body.route_eta=true;
          if(trip&&autoEndMinutes>0)body.auto_end_minutes=autoEndMinutes;
          if(trip&&shortcut)body.shortcut_ref=shortcut;
          if(trip&&pickupRequest)body.pickup_request_ref=pickupRequest;
          attempt={action,body};attempts.set(device.id,attempt);
        }
        onStatus('Sharing your location with '+device.name+'…');
        const result=await request(action,attempt.body);
        if(version!==epoch||!allowed(device.id)){
          const ref=result.owner_location?.point?.share_ref;
          if(ref)void request(trip?'owner_trip_pause':'owner_location_stop',{device_id:device.id,share_ref:ref},true).catch(()=>{});
          return;
        }
        attempts.delete(device.id);
        const point=result.owner_location?.point;
        if(!point)throw Error('The sharing session has ended. Push your location again.');
        if(point.paused||point.publisher_changed){
          onChange(device.id,result.owner_location);
          onStatus('Trip paused. Select Resume trip to share a fresh location.');
          return;
        }
        sessions.set(device.id,{id:device.id,name:device.name,share_ref:point.share_ref,ends_epoch:point.ends_epoch||0,busy:false,trip,trip_ref:result.owner_location.trip?.current?.trip_ref,publisher_ref:''});
        onChange(device.id,result.owner_location);
        const started=trip?'Trip started.':'Live location sharing started.';
        onStatus(result.owner_location.notification?started+' Notification queued for '+device.name+'.':started+' A notification could not be queued; open Location on '+device.name+'.');
      }catch(error){
        if(version!==epoch)return;
        if(error.status&&error.status<500)attempts.delete(device.id);
        onStatus(error.status>=500?'Location sharing could not be confirmed. Retry '+(trip?'On my way':'Push location')+' to check the same request.':error.message);
      }
    }
    function pause(session){
      const {id,share_ref,publisher_ref}=session;
      return request('owner_trip_pause',{device_id:id,share_ref,publisher_ref},true);
    }
    async function resumeTrip(device){
      if(!allowed(device.id)||!device.owner_location?.point)return;
      const version=epoch;
      const session={
        id:device.id,name:device.name,share_ref:device.owner_location.point.share_ref,
        trip_ref:device.owner_location.trip?.current?.trip_ref,ends_epoch:device.owner_location.point.ends_epoch||0,trip:true,busy:false,
        publisher_ref:crypto.randomUUID().replaceAll('-','')
      };
      onStatus('Getting fresh GPS to resume your trip…');
      let submitted=false;
      try{
        const point=await sample();
        if(version!==epoch||!allowed(device.id))return;
        submitted=true;
        const result=await request('owner_trip_resume',{
          device_id:session.id,share_ref:session.share_ref,publisher_ref:session.publisher_ref,...point
        });
        if(version!==epoch||!allowed(device.id)){
          void pause(session).catch(()=>{});
          return;
        }
        if(!result.owner_location?.point||result.owner_location.point.paused)
          throw Error('Trip sharing is unavailable. Refresh the connection and try again.');
        attempts.delete(device.id);
        sessions.set(device.id,session);
        onChange(device.id,result.owner_location);
        onStatus('Trip resumed.');
      }catch(error){
        if(submitted&&(!error.status||error.status>=500))void pause(session).catch(()=>{});
        if(version===epoch)onStatus(error.message||'Could not resume the trip. Try again.');
      }
    }
    async function pauseTrip(device){
      const session=sessions.get(device.id);
      if(!session?.trip)return;
      sessions.delete(device.id);
      onActivity();
      try{
        const result=await pause(session);
        if(allowed(device.id))onChange(device.id,result.owner_location);
        onStatus('Trip paused. Select Resume trip to share again.');
      }catch{onStatus('GPS stopped on this page. The server could not confirm the pause.');}
    }
    function reconcile(devices){
      for(const session of sessions.values()){
        if(!session.trip)continue;
        const device=devices.find(device=>device.id===session.id);
        const point=device?.owner_location?.point,trip=device?.owner_location?.trip?.current;
        if(device?.status!=='approved'||!trip||trip.trip_ref!==session.trip_ref||
            !['on_my_way','nearby','arrived'].includes(trip.state)||point?.share_ref!==session.share_ref||
            point.paused||Boolean(point.publisher_changed)!==Boolean(session.publisher_ref)||
            point.expires_epoch<=now()||(point.ends_epoch>0&&point.ends_epoch<=now())){
          sessions.delete(session.id);
        }else if(session.suspended){
          session.suspended=false;
          session.recoveredAfter=Math.floor(Date.now()/1000);
        }
      }
    }
    async function stop(device,expired=false,tripEnd=false){
      const ref=sessions.get(device.id)?.share_ref||device.share_ref||device.owner_location?.point?.share_ref
        ||(tripEnd?device.owner_location?.trip?.current?.share_ref:null);
      sessions.delete(device.id);attempts.delete(device.id);
      if(!ref)return;
      try{const result=await request(tripEnd?'owner_trip_end':'owner_location_stop',{device_id:device.id,share_ref:ref});onChange(device.id,result.owner_location);onStatus(expired?'Sharing time ended for '+device.name+'.':tripEnd?'Trip ended for '+device.name+'.':'Stopped sharing your location with '+device.name+'.');}
      catch{onStatus(expired?'Sharing time ended. Updates stopped; the phone removes the shared location at its time limit.':'Updates stopped on this page. Retry '+(tripEnd?'End trip':'Stop pushing location')+' to confirm removal from the phone.');}
    }
    function refreshEta(session,location){
      const trip=location?.trip?.current,alerts=trip?.route_sharing?.eta_alerts;
      const currentTime=now();
      const refreshAt=trip?.route_eta?.departure_refresh_epoch??trip?.route_eta?.guest_refresh_epoch??(trip?.stop_plan?.stop&&trip.stop_plan.live
        ?trip.route_eta?.retry_epoch:alerts?.refresh_epoch);
      if(!Number.isSafeInteger(refreshAt)||refreshAt>currentTime
          ||session.etaPending||currentTime-(session.etaRequestedAt??0)<10)return;
      session.etaPending=true;session.etaRequestedAt=currentTime;
      void request('owner_trip_eta_refresh',{
        device_id:session.id,trip_ref:trip.trip_ref,share_ref:session.share_ref,publisher_ref:session.publisher_ref
      }).catch(()=>{}).finally(()=>{session.etaPending=false;});
    }
    async function tick(){
      if(reading||document.hidden||!sessions.size)return;
      for(const session of sessions.values())if(session.ends_epoch>0&&session.ends_epoch<=now())void stop(session,true);
      const targets=[...sessions.values()].filter(s=>allowed(s.id)&&!s.busy&&!s.suspended);
      if(!targets.length)return;
      const version=epoch;reading=true;
      try{
        const point=await sample();if(version!==epoch||document.hidden)return;
        await Promise.all(targets.map(async session=>{
          if(!allowed(session.id)||session.suspended||sessions.get(session.id)!==session)return;
          if(session.recoveredAfter&&point.fix_at<session.recoveredAfter)return;
          if(session.ends_epoch>0&&session.ends_epoch<=now()){void stop(session,true);return;}
          session.busy=true;
          try{
            const result=await request('owner_location_fix',{
              device_id:session.id,share_ref:session.share_ref,...point,
              ...(session.publisher_ref?{publisher_ref:session.publisher_ref}:{})
            });
            if(version===epoch&&sessions.get(session.id)===session&&allowed(session.id)){
              delete session.recoveredAfter;
              const deadline=result.owner_location?.point?.ends_epoch;
              if(Number.isSafeInteger(deadline))session.ends_epoch=deadline;
              onChange(session.id,result.owner_location);
              if(session.trip)refreshEta(session,result.owner_location);
            }
          }catch(error){
            if(version===epoch&&sessions.get(session.id)===session){
              if([401,403,404,409,419].includes(error.status))sessions.delete(session.id);
              else if(session.trip)session.suspended=true;
              onStatus('Live location updates are paused for '+session.name+'. Check the connection and location access.');
            }
          }finally{session.busy=false;}
        }));
      }catch(error){
        if(version===epoch){
          for(const session of targets){
            if(!session.trip||sessions.get(session.id)!==session)continue;
            if(error.denied)void pauseTrip(session);
            else session.suspended=true;
          }
          onStatus(error.message);
        }
      }
      finally{if(version===epoch)reading=false;}
    }
    function clear(keepTrips=false){
      epoch++;reading=false;attempts.clear();
      const old=[...sessions.values()];
      for(const s of old){
        if(keepTrips&&s.trip&&s.trip_ref){
          sessions.set(s.id,{...s,suspended:true,busy:false,etaPending:false});
          continue;
        }
        sessions.delete(s.id);
        const cleanup=s.trip?pause(s):request('owner_location_stop',{device_id:s.id,share_ref:s.share_ref},true);
        void cleanup.catch(()=>{});
      }
    }
    setInterval(()=>void tick(),5000);
    return {start,stop,pauseTrip,reconcile,resumeTrip,endTrip:device=>stop(device,false,true),clear,active:id=>sessions.has(id),pendingTrip:id=>attempts.get(id)?.action==='owner_trip_start',
      pendingShortcut:id=>attempts.get(id)?.body?.shortcut_ref||'',pendingPickup:id=>attempts.get(id)?.body?.pickup_request_ref||''};
  };
})();
