(() => {
  'use strict';
  async function chatRequest(action,fields){
    const config=window.VP3_ORB_CONFIG;
    const url=new URL('phone-tracking-v1.php',new URL(config.taskControlsEndpoint,location.href));
    if(url.origin!==location.origin)throw Error('Open your private Agent Chat.');
    const response=await fetch(url,{method:'POST',credentials:'same-origin',headers:{'Content-Type':'application/json',
      'X-VP3-Working-Attention':config.workingAttentionBinding},body:JSON.stringify({action,request_id:crypto.randomUUID(),...fields,csrf_token:config.csrf})});
    const result=await response.json();
    if(!response.ok||!result.ok)throw Object.assign(Error(result.error||'Could not load the trip.'),{status:response.status});
    return result;
  }
  window.VP3RouteErrandsV1=({host,request=chatRequest,scope=()=>({}),current=()=>true,initial,onFind,onAdded})=>{
    const find=document.createElement('button'),status=document.createElement('p'),choices=document.createElement('div'),panel=document.createElement('div');
    find.type='button';find.textContent='Find errands on my route';status.setAttribute('role','status');
    host.append(find,status,choices,panel);
    let model=null,epoch=0,nonce=null;
    const review=window.VP3PhoneStopVoiceReviewV1({host:panel,manual:true,current:()=>host.isConnected&&current(),
      startLabel:'Review errands',preview:async(id,_search,live)=>{
        if(!live())throw Error('Trip changed.');
        return (await request('owner_trip_stop_preview',{...model.fields,source_kind:'errand',source_id:id})).stop_preview;
      },add:async(estimate,live)=>{
        if(!live())throw Error('Trip changed.');
        if(nonce?.ref!==estimate.ref)nonce={ref:estimate.ref,id:crypto.randomUUID()};
        await request('owner_trip_stop_set',{...model.fields,preview_ref:estimate.ref,request_id:nonce.id});
        if(!live())return;
        review.bind({routeScope:model.fields.trip_ref,options:[],live:false,added:true});
        status.textContent='Stop added.';onAdded?.();
      }});
    function reset(){
      epoch++;model=null;nonce=null;review.cancel();review.bind(null);choices.replaceChildren();
      find.disabled=false;status.textContent='';
    }
    function show(value,begin){
      model=value;status.textContent=value.message||'';choices.replaceChildren();
      for(const trip of value.trips||[]){
        const choose=document.createElement('button');choose.type='button';choose.textContent=trip.device_name;
        choose.onclick=()=>search({device_id:trip.id,trip_ref:trip.trip_ref});choices.append(choose);
      }
      review.bind(value.fields?{routeScope:value.fields.trip_ref,scope:JSON.stringify(value.fields),limit:value.limit,
        live:true,options:value.options}:null);
      if(begin&&value.options?.length)review.begin();
    }
    async function search(fields){
      if(find.disabled||!current())return;
      reset();onFind?.();const turn=epoch;find.disabled=true;status.textContent='Checking errands against your route…';
      try{
        const result=await request('route_errands',fields);
        if(turn===epoch&&current()&&host.isConnected)show(result.errands,true);
      }catch(error){if(turn===epoch&&current())status.textContent=error.message;}
      finally{if(turn===epoch)find.disabled=false;}
    }
    find.onclick=()=>search(scope());
    if(initial&&typeof initial==='object')show(initial,false);else review.bind(null);
    return {reset};
  };
})();
