(() => {
  'use strict';
  const node=(tag,text)=>{
    const element=document.createElement(tag);
    if(text)element.textContent=text;
    return element;
  };
  const button=(label,run)=>{
    const control=node('button',label);
    control.type='button';
    control.addEventListener('click',event=>{if(event.isTrusted)void run(control);});
    return control;
  };
  const stamp=epoch=>new Date(epoch*1000).toLocaleDateString();
  window.VP3PhoneLocationMemoryV1=({host,request})=>{
    if(!host)return null;
    const status=node('p'),list=node('div');
    status.setAttribute('role','status');status.tabIndex=-1;
    const retry=button('Retry',load);retry.hidden=true;
    host.append(status,retry,list);
    let online=false,reading=false,writing=false,memory=null,active=null,version=0;
    function render(){
      if(!memory?.ready){
        list.replaceChildren();
        return;
      }
      const sections=[
        ['Saved stops',memory.saved],
        ['Preferences',memory.preferences],
        ['Confirmed visits',memory.visits],
        ['Remembered trips',memory.summaries]
      ];
      list.replaceChildren();
      for(const [title,rows] of sections){
        if(!rows.length)continue;
        const group=node('section'),items=node('ul');group.append(node('h3',title),items);
        for(const row of rows){
          const archived=row.ended_epoch==null?'Current trip':row.destination_label+' · '+stamp(Number(row.ended_epoch));
          const label=row.kind==='summary'?archived:row.label+(row.kind==='visit'?' · '+archived:'');
          const item=node('li'),actions=node('div');actions.className='phone-memory-stop-actions';
          const forget=button('Forget',control=>manage({choice:'forget',memory_ref:row.memory_ref},control,'Memory removed.'));
          forget.setAttribute('aria-label','Forget '+title.toLowerCase()+' entry '+label);
          actions.append(forget);
          if(row.kind==='saved'&&active){
            const current=active;
            const visited=memory.visits.some(visit=>visit.trip_ref===current.trip_ref&&visit.source_ref===row.source_ref);
            const confirm=button(visited?'Visit confirmed':'We stopped here',control=>
              manage({choice:'visit',...current,saved_ref:row.memory_ref},control,'Visit confirmed.'));
            confirm.disabled=visited;actions.prepend(confirm);
          }
          item.append(node('strong',label),actions);items.append(item);
        }
        list.append(group);
      }
      if(!list.childElementCount)list.append(node('p','Save a stop from On the Way or remember a completed trip from Trip History.'));
    }
    async function load(){
      if(!online||reading||writing)return;
      const attempt=version;reading=true;retry.hidden=true;status.textContent='Loading Location memory…';
      try{
        const reply=await request('location_memory');
        if(attempt!==version)return;
        memory=reply.location_memory;
        status.textContent=memory?.ready?'Private to your account.':'Run Database Upgrade to enable Location memory.';
        render();
      }catch(error){
        if(attempt!==version)return;
        if([401,403,419].includes(error.status)){memory=null;render();}
        status.textContent='Couldn’t load Location memory.';retry.hidden=false;
      }finally{
        reading=false;
        if(attempt!==version&&online&&host.open&&!memory&&!writing)void load();
      }
    }
    async function write(fields){
      if(!online||writing)throw Error('Location memory is busy. Try again.');
      writing=true;version++;
      try{
        const reply=await request('location_memory_write',fields);
        if(online){memory=reply.location_memory;retry.hidden=true;render();}
      }catch(error){
        if([401,403,419].includes(error.status)){memory=null;render();}
        throw error;
      }finally{writing=false;}
    }
    async function manage(fields,control,message){
      control.disabled=true;
      try{await write(fields);status.textContent=message;status.focus({preventScroll:true});}
      catch(error){status.textContent=error.status===409?'The trip or stop changed. Refresh and try again.':'Couldn’t update Location memory.';}
      finally{if(control.isConnected)control.disabled=false;}
    }
    host.addEventListener('toggle',()=>{if(host.open)void load();});
    if(location.hash==='#phone-location-memory')host.open=true;
    return {
      write,
      bind(device,available){
        const trip=device?.owner_location?.trip?.current;
        const next=trip&&['on_my_way','nearby','arrived'].includes(trip.state)&&device.owner_location.point
          ?{device_id:device.id,trip_ref:trip.trip_ref}:null;
        const changed=next?.trip_ref!==active?.trip_ref;active=next;
        if(online!==available){
          online=available;version++;
          if(!online){
            memory=null;retry.hidden=true;status.textContent='Reconnect to view Location memory.';render();
          }else if(host.open)void load();
        }
        if(changed&&online&&host.open)void load();
        if(changed)render();
      }
    };
  };
})();
