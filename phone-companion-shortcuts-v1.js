(() => {
  'use strict';
  window.VP3CompanionShortcuts=({request,lists,openLists,openTrip})=>{
    const host=document.getElementById('phone-companion-shortcuts');
    const landing=document.getElementById('phone-chat');
    if(!host||!landing||!lists)return null;
    let device=null,identity='',sequence=0,loading=false,recheck=false,last=0,signature='',result=null;
    const visible=()=>!!identity&&!landing.hidden&&!document.hidden;
    const skipKey=()=>'vp3:seen-skip:'+location.pathname+':'+identity;
    function seenSkip(){try{return Number(localStorage.getItem(skipKey()))||0;}catch{return 0;}}
    function reset(){
      ++sequence;loading=false;recheck=false;last=0;result=null;signature='';
      host.hidden=true;host.replaceChildren();
    }
    function render(){
      if(!visible())return;
      const trip=device?.owner_location?.trip?.current;
      const activeTrip=trip&&['on_my_way','nearby','arrived'].includes(trip.state);
      const decision=result?.decision,bookmark=result?.list;
      const key=JSON.stringify([identity,decision,bookmark,activeTrip?trip.trip_ref:false]);
      if(key===signature)return;
      signature=key;host.replaceChildren();
      const action=(text,fn)=>{
        const b=document.createElement('button');b.type='button';b.textContent=text;b.addEventListener('click',fn);host.append(b);
      };
      const scope=identity;
      async function open(ref,id){
        if(!visible()||scope!==identity||await openLists()===false||scope!==identity)return false;
        return lists.openNotification(ref,id);
      }
      if(decision){
        const label=document.createElement('p');
        label.textContent=decision.choice==='use'?decision.suggestion+' approved for '+decision.original:
          decision.choice==='look'?'Keep looking for '+decision.original:'Owner skipped '+decision.original;
        host.append(label);
        action('View item',async()=>{
          if(await open(decision.ref,decision.task_id)&&identity===scope&&decision.choice==='skip'){
            try{localStorage.setItem(skipKey(),String(Math.max(seenSkip(),decision.message_id)));}catch{}
          }
        });
      }
      if(bookmark)action('Open '+bookmark.name,()=>open(bookmark.ref,0));
      if(activeTrip)action('View current trip',()=>{if(visible()&&scope===identity)void openTrip();});
      host.hidden=!host.childElementCount;
    }
    async function refresh(force=false){
      if(!visible()){reset();return;}
      // A wake can race a poll that was authorized before a share was revoked.
      if(force){result=null;if(loading)recheck=true;}
      render();
      if(loading||(!force&&Date.now()-last<14000))return;
      const token=++sequence;
      loading=true;last=Date.now();
      try{
        const data=await request('task_list_resume',{device_id:device.id,generation:device.generation,share_ref:lists.lastList(),seen_skip:seenSkip()});
        if(token===sequence&&!recheck&&visible())result=data;
      }catch{if(token===sequence)result=null;}
      finally{
        if(token===sequence){
          loading=false;
          if(recheck){recheck=false;void refresh(true);}
          else render();
        }
      }
    }
    const wake=()=>void refresh(true);
    const timer=setInterval(()=>{if(visible())void refresh();},15000);
    document.addEventListener('visibilitychange',wake);
    window.addEventListener('focus',wake);
    window.addEventListener('pagehide',event=>{
      reset();
      if(event.persisted)return;
      clearInterval(timer);document.removeEventListener('visibilitychange',wake);window.removeEventListener('focus',wake);
    });
    return {wake,bind(d,active){
      const next=active&&d?.status==='approved'?d.id+':'+d.generation:'';
      if(identity!==next)reset();
      identity=next;device=d;
      if(visible())void refresh();else if(!host.hidden||loading)reset();
    }};
  };
})();
