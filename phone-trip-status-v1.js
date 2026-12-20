(() => {
  'use strict';
  const labels=Object.freeze({on_my_way:'On my way',nearby:'Nearby',arrived:'Arrived',ended:'Trip ended'});
  const reasons={completed:'Ended by the account owner.',sharing_stopped:'Location sharing stopped.',duration_ended:'Sharing time reached its limit.',updates_expired:'Location updates expired.',replaced:'A new location share replaced this trip.'};
  const stamp=n=>Number.isSafeInteger(n)&&n>0?new Date(n*1000).toLocaleString():'';
  function delayLabel(delay){
    const time=stamp(delay?.created_epoch);
    return time&&[5,10,15].includes(delay.minutes)?'Running about '+delay.minutes+' minutes late · '+time:'';
  }
  reasons.arrival_auto_end='Sharing ended automatically after arrival.';
  const acknowledgment=epoch=>{const time=stamp(epoch);return time?'Acknowledged · '+time:'';};
  const setText=(e,text)=>{if(e.textContent!==text)e.textContent=text;};
  function gpsAge(fix,now){
    if(!Number.isSafeInteger(fix)||fix<=0)return '';
    const seconds=Math.max(0,Math.floor(now)-fix);
    return 'Last GPS update '+(seconds<60?seconds+' sec':Math.floor(seconds/60)+' min')+' ago';
  }
  function gpsHealth(point,connected,live,now=Date.now()/1000){
    const state=!connected?'Offline':live?'Live':point?'Paused':'Not sharing';
    const fix=stamp(point?.fix_at);
    const accuracy=Number.isFinite(point?.accuracy)?' · ±'+Math.round(point.accuracy)+' m':'';
    return state+(fix?' · '+(live?'Last GPS '+fix:gpsAge(point.fix_at,now))+accuracy:'');
  }
  const delivery=n=>!n?'No notification queued.':n.opened_epoch?'Notification opened.':n.client_observed_epoch?'Browser accepted the notification. Display is unconfirmed.':n.state==='uncertain'?'Send outcome uncertain · no automatic resend.':['failed','cancelled','expired'].includes(n.state)?'Notification '+n.state+'.':n.provider_accepted_epoch?'Push service accepted · display unconfirmed.':n.state==='retry'?'Delivery waiting to retry.':'Notification queued · display unconfirmed.';
  function render(host,trip,{announce=true}={}){
    if(!host)return;
    const t=trip?.current;
    if(!t||!Object.hasOwn(labels,t.state)){host.hidden=true;return;}
    host.hidden=false;
    if(!host.dataset.tripLayout){
      host.dataset.tripLayout='1';host.classList.add('phone-trip-card');
      const add=(parent,tag,className)=>{const e=document.createElement(tag);e.className=className;parent.append(e);return e;};
      add(host,'h4','phone-trip-card-title');const state=add(host,'p','phone-trip-card-state');if(announce){state.setAttribute('role','status');state.setAttribute('aria-live','polite');}
      add(host,'p','phone-trip-card-destination');
      add(host,'p','phone-trip-card-note');const details=add(host,'details','phone-trip-card-details');add(details,'summary','').textContent='Trip progress';add(details,'ol','phone-trip-timeline');
      if(announce){const late=add(host,'p','phone-trip-delay');late.setAttribute('role','status');late.hidden=true;details.before(late);}
      if(announce){const ack=add(host,'p','phone-trip-card-acknowledgment');ack.setAttribute('role','status');ack.hidden=true;details.before(ack);}
      if(announce){
        for(const key of ['here','coming-out']){
          const message=add(host,'p','phone-trip-card-'+key);message.setAttribute('role','status');message.hidden=true;details.before(message);
        }
      }
    }
    host.dataset.state=t.state;
    setText(host.querySelector('.phone-trip-card-title'),t.state==='ended'?'Last trip':'Trip status');
    setText(host.querySelector('.phone-trip-card-state'),labels[t.state]);
    const destination=host.querySelector('.phone-trip-card-destination');
    destination.hidden=!t.destination;
    setText(destination,t.destination?.unavailable?'Destination removed':t.destination?.name||'');
    const autoEnd=t.state==='arrived'&&stamp(t.plan?.auto_end_epoch);
    setText(host.querySelector('.phone-trip-card-note'),autoEnd?'Sharing ends after arrival at '+autoEnd+'.':(reasons[t.ended_reason]||'Last trip update:')+' '+stamp(t.updated_epoch));
    const ack=host.querySelector('.phone-trip-card-acknowledgment');
    if(ack){const message=acknowledgment(t.acknowledged_epoch);ack.hidden=!message;setText(ack,message);}
    const here=host.querySelector('.phone-trip-card-here');
    if(here){const time=stamp(t.here_epoch);here.hidden=!time;setText(here,time?'I’m here · '+time:'');}
    const comingOut=host.querySelector('.phone-trip-card-coming-out');
    if(comingOut){const time=stamp(t.coming_out_epoch);comingOut.hidden=!time;setText(comingOut,time?'Coming out · '+time:'');}
    const timeline=Array.isArray(t.timeline)?t.timeline:[],signature=JSON.stringify([timeline,t.state]);
    const late=host.querySelector('.phone-trip-delay');
    if(late){const message=delayLabel(t.delay);late.hidden=!message;setText(late,message);}
    if(host.dataset.timeline===signature)return;host.dataset.timeline=signature;
    const list=host.querySelector('.phone-trip-timeline');list.replaceChildren();
    for(const [state,label] of Object.entries(labels)){
      const item=timeline.find(e=>e.state===state),li=document.createElement('li'),title=document.createElement('strong'),time=document.createElement('span'),notice=document.createElement('small');
      title.textContent=label;li.dataset.reached=String(Boolean(item));time.textContent=item?stamp(item.epoch):t.state==='ended'?'Not recorded':'Not reached';notice.textContent=item?delivery(item.notification):'';li.append(title,time,notice);list.append(li);
    }
  }
  window.VP3PhoneTripStatusV1=Object.freeze({labels,render,gpsHealth,gpsAge,acknowledgment,delayLabel});
})();
