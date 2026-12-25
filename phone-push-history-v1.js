(() => {
  'use strict';
  const labels={queued:'Queued',attempting:'Attempting delivery',accepted:'Push service accepted · display unconfirmed',shown:'Browser accepted · display unconfirmed',opened:'Opened in VP3 Phone',retry:'Waiting to retry',uncertain:'Send outcome uncertain · no automatic resend',failed:'Failed',cancelled:'Canceled',expired:'Expired'};
  const previewLabels={dispatch_action:'Request included agent name and action',activity:'Request included action',background_action:'Request included the action for this subscription',private:'Details hidden by your preference',timeout:'Preview timed out',unavailable:'Preview unavailable or no longer current',access:'Phone access could not be verified',no_template:'No description configured for this action',network:'Preview connection failed',invalid:'Preview could not be verified'};
  const kinds={test:'Test',owner_feed:'Main Feed',approval:'Connection approved',owner_notice:'Owner activity',private_chat:'Private reply',agent_request:'Information request',agent_item:'Agent update',draft_bundle:'Email drafts',location_visit:'Location update',owner_location:'Owner location',owner_arrival:'Account owner arrived',owner_trip:'Trip update',media_review:'Media review',mix_review:'Private mix review',capture_task:'Capture assignment'};
  const tripLabels={on_my_way:'On my way',nearby:'Nearby',arrived:'Arrived',ended:'Trip ended'};
  labels.not_shown='Phone could not show the alert';
  kinds.shared_list='Shared list';
  kinds.task_reminder='Task reminder';
  kinds.owner_trip_dest='Destination changed';
  kinds.owner_trip_here='I’m here';
  kinds.owner_trip_eta='Arrival time changed';
  const stamp=n=>Number.isSafeInteger(n)&&n>0?new Date(n*1000).toLocaleString():'';
  window.VP3PhonePushHistoryV1=(host,history,actions=null)=>{
    if(!host)return;
    const signature=JSON.stringify([history,actions?.revision,actions?.available]);if(host.dataset.signature===signature)return;host.dataset.signature=signature;
    host.replaceChildren();
    const add=(parent,tag,text)=>{const e=document.createElement(tag);e.textContent=text;parent.append(e);return e;};
    add(host,'h4','Notification history');
    add(host,'p','Latest 30 notifications from the last 30 days. Browser acceptance cannot confirm whether an alert appeared on the phone.');
    if(history?.available!==true){add(host,'p','History is unavailable. Ask the administrator to run Database Upgrade.');return;}
    const items=Array.isArray(history.items)?history.items.slice(0,30):[];
    if(!items.length){add(host,'p','No saved notifications for this phone.');return;}
    const list=add(host,'ol','');
    for(const item of items){
      if(!/^[a-f0-9]{32}$/.test(item.event_ref||'')||!Object.hasOwn(labels,item.stage))continue;
      const li=add(list,'li','');
      const title=item.kind==='owner_trip_delay'?([5,10,15].includes(item.delay_minutes)?'Running late · '+item.delay_minutes+' min':'Running late'):
        item.kind==='owner_trip'&&Object.hasOwn(tripLabels,item.trip_state)?tripLabels[item.trip_state]:kinds[item.kind]||'Notification';
      add(li,'strong',title+' · '+labels[item.stage]);
      const parts=['Requested '+stamp(item.created_epoch),'Attempts '+(Number.isSafeInteger(item.attempts)?item.attempts:0)];
      if(item.kind==='owner_trip_eta'&&stamp(item.eta_arrival_epoch))parts.unshift('Estimated arrival '+stamp(item.eta_arrival_epoch));
      for(const [key,label] of [['send_started_epoch','Attempt started'],['provider_accepted_epoch','Service accepted'],['client_observed_epoch','Browser accepted'],['opened_epoch','Opened'],['retry_at','Next retry']])if(stamp(item[key]))parts.push(label+' '+stamp(item[key]));
      add(li,'p',parts.join(' · '));
      if(item.explanation)add(li,'p',item.explanation);
      if(Object.hasOwn(previewLabels,item.preview_result))add(li,'p',previewLabels[item.preview_result]);
      if(typeof item.reason==='string'&&item.reason)add(li,'p',item.reason);
      // Only the receiving installation can ask the holder API to reopen a
      // delivered item. History itself never carries a destination or body.
      if(actions && item.subscription_revision===actions.revision && item.kind!=='test'
          && ['accepted','shown','opened','not_shown','uncertain'].includes(item.stage)){
        const button=add(li,'button','Open');
        button.type='button';button.className='secondary';button.disabled=!actions.available;
        button.setAttribute('aria-label','Open '+title+' from '+stamp(item.created_epoch));
        button.addEventListener('click',event=>{
          if(event.isTrusted && !button.disabled)actions.open(item.event_ref);
        });
      }
    }
  };
})();
