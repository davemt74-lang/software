(() => {
  'use strict';
  const labels={
    on_my_way:'On my way',nearby:'Nearby',arrived:'Arrived',ended:'Trip ended',
    destination_changed:'Destination changed',here:'I’m here',coming_out:'Coming out',
    acknowledged:'Got it',running_late:'Running late'
  };
  const stamp=epoch=>new Date(epoch*1000).toLocaleString(undefined,{month:'short',day:'numeric',hour:'numeric',minute:'2-digit'});
  function node(tag,text){
    const element=document.createElement(tag);
    if(text)element.textContent=text;
    return element;
  }
  function entry(trip,remember,stopAction){
    const details=node('details'),summary=node('summary',trip.destination+' · '+stamp(trip.ended_epoch));
    const timeline=node('ol');
    timeline.className='phone-trip-timeline';
    for(const event of trip.events){
      if(!Object.hasOwn(labels,event.kind))continue;
      const item=node('li');
      item.dataset.reached='true';
      const label=event.kind==='running_late'?labels[event.kind]+' · '+event.minutes+' min':labels[event.kind];
      item.append(node('strong',label),node('span',stamp(event.epoch)));
      timeline.append(item);
    }
    details.append(summary,timeline);
    for(const stop of trip.stops??[]){
      const section=node('section'),actions=node('div'),notice=node('p');
      const confirmed=['stopped','visited'].includes(stop.outcome);
      const label=confirmed?'Visited':stop.outcome==='skipped'?'Skipped':'Not reached';
      const parked=Number.isSafeInteger(stop.parked_seconds)?' · '+(stop.parked_seconds<60?`${stop.parked_seconds} sec`:`${Math.floor(stop.parked_seconds/60)} min`)+' parked':'';
      section.append(node('h4',stop.name),node('p',label+parked+' · '+stamp(stop.epoch)));
      if(stopAction&&confirmed&&stop.ref){
        notice.setAttribute('role','status');
        for(const [choice,title,success] of [['favorite','Save as favorite','Saved as a favorite.'],['remember_visit','Remember this visit','Saved to your private Location memory.']]){
          const control=node('button',title);control.type='button';
          control.addEventListener('click',async event=>{
            if(!event.isTrusted)return;
            control.disabled=true;
            try{await stopAction(trip.trip_ref,stop.ref,choice);notice.textContent=success;}
            catch(error){notice.textContent=error.status===409?'This stop is no longer available.':'Couldn’t save this stop.';control.disabled=false;}
          });actions.append(control);
        }
        section.append(actions,notice);
      }
      details.append(section);
    }
    for(const recap of trip.checklists??[]){
      const section=node('section');
      section.append(node('h4','Checklist recap'),node('p',recap.heading),node('span',stamp(recap.epoch)));
      if(recap.url){const link=node('a','Review remaining items');link.href=recap.url;section.append(node('br'),link);}
      details.append(section);
    }
    if(remember){
      const control=node('button','Remember this trip'),notice=node('p');
      control.type='button';notice.setAttribute('role','status');
      control.addEventListener('click',async event=>{
        if(!event.isTrusted)return;
        control.disabled=true;
        try{await remember(trip.trip_ref);notice.textContent='Saved to your private Location memory.';}
        catch(error){notice.textContent=error.status===409?'This trip is no longer available.':error.status===503?'Run Database Upgrade to use Location memory.':'Couldn’t remember this trip.';}
        finally{control.disabled=false;}
      });
      details.append(control,notice);
    }
    return details;
  }
  window.VP3PhoneTripHistoryV1=({host,load,remember,saveStop})=>{
    if(!host)return null;
    const status=node('p'),list=node('div'),more=node('button','More trips');
    status.setAttribute('role','status');
    more.type='button';more.hidden=true;
    host.append(status,list,more);
    const params=new URLSearchParams(location.search);
    let target=saveStop&&/^[a-f0-9]{32}$/.test(params.get('past_stop')||'')?params.get('past_stop'):null;
    const targetDevice=params.get('device_id');
    let scope='',online=false,lastEnded='',version=0,loading=false,loaded=false,failed=false,cursor=null;
    function controls(){
      more.disabled=!online||loading;
      more.hidden=!cursor&&!failed;
      more.textContent=failed?'Retry':'More trips';
    }
    async function refresh(){
      if(!scope||!online||loading||(loaded&&!cursor))return;
      const attempt=version,connection=scope;
      loading=true;failed=false;controls();
      status.textContent=loaded?'Loading more trips…':'Loading trip history…';
      try{
        const result=await load(scope,cursor);
        if(attempt!==version)return;
        const save=remember?tripRef=>{
          if(attempt!==version||!online)return Promise.reject(Error('Trip history changed.'));
          return remember(connection,tripRef);
        }:null;
        const stopAction=saveStop?(tripRef,stopRef,choice)=>{
          if(attempt!==version||!online)return Promise.reject(Error('Trip history changed.'));
          return saveStop(connection,tripRef,stopRef,choice);
        }:null;
        for(const trip of result.items){
          const card=entry(trip,save,stopAction);
          list.append(card);
          if(target&&scope===targetDevice&&trip.stops?.some(stop=>stop.ref===target)){
            target=null;card.open=true;card.scrollIntoView({block:'center'});
          }
        }
        cursor=result.next;loaded=true;
        status.textContent=list.childElementCount?'Completed trips from the last 30 days.':'No completed trips in the last 30 days.';
      }catch(error){
        if(attempt!==version)return;
        if([401,403].includes(error.status)){
          list.replaceChildren();loaded=false;cursor=null;
          status.textContent='Trip history is unavailable for this connection.';
        }else{
          failed=true;
          status.textContent='Couldn’t load trip history.';
        }
      }finally{
        if(attempt===version){
          loading=false;controls();
          if(target&&scope===targetDevice&&host.open&&!failed&&online&&loaded){
            if(cursor)void refresh();
            else{target=null;status.textContent='That stop is no longer available in Trip History.';}
          }
        }
      }
    }
    function reset(){
      version++;loading=false;loaded=false;failed=false;cursor=null;
      list.replaceChildren();status.textContent='';
    }
    host.addEventListener('toggle',()=>{if(host.open&&!loaded&&!failed)void refresh();});
    more.addEventListener('click',()=>void refresh());
    return {bind(id,enabled,connected,ended){
      const next=enabled?id||'':'';
      const changed=next!==scope;
      if(changed){
        host.open=false;scope=next;lastEnded='';reset();
      }
      const newEnd=Boolean(ended&&ended!==lastEnded);
      if(newEnd){
        if(lastEnded||loaded||loading)reset();
        lastEnded=ended;
      }
      host.hidden=!scope;
      if(changed&&target&&scope===targetDevice)host.open=true;
      const wentOnline=connected&&!online;
      online=connected;controls();
      if(!host.open||!scope)return;
      if(!online&&!loaded&&!loading)status.textContent='Reconnect to load trip history.';
      if(!loaded&&!failed&&(wentOnline||newEnd))void refresh();
    }};
  };
})();
