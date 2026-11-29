(() => {
  'use strict';
  const contract='vp3.profile-reply-evidence.v1';
  const states=new Set(['none','queued','sending','sent','failed','suppressed','uncertain','unknown']);
  const times=['saved_at_ms','queued_at_ms','sent_at_ms','failed_at_ms','viewed_at_ms','replied_at_ms'];
  const positive=value=>Number.isSafeInteger(value)&&value>0;
  function normalize(value,conversationId,messageId){
    if(value?.contract!==contract||!positive(conversationId)||!positive(messageId)||value.conversation_id!==conversationId||value.message_id!==messageId
      ||typeof value.available!=='boolean'||!states.has(value.notification_status)||![null,'account','email'].includes(value.channel)
      ||times.some(key=>value[key]!==null&&!positive(value[key]))
      ||value.visitor_reply_message_id!==null&&!positive(value.visitor_reply_message_id))return null;
    if(!value.available){
      if(value.notification_status!=='unknown'||value.channel!==null||times.some(key=>value[key]!==null)||value.visitor_reply_message_id!==null)return null;
    }else{
      if(value.notification_status==='unknown'||!positive(value.saved_at_ms)||times.slice(1).some(key=>value[key]!==null&&value[key]<value.saved_at_ms)
        ||(value.replied_at_ms===null)!==(value.visitor_reply_message_id===null)
        ||value.visitor_reply_message_id!==null&&value.visitor_reply_message_id<=messageId
        ||value.notification_status==='sent'&&(!positive(value.sent_at_ms)||value.channel===null)
        ||value.notification_status==='failed'&&!positive(value.failed_at_ms))return null;
    }
    return Object.fromEntries(['contract','message_id','conversation_id','available','channel','notification_status',...times,'visitor_reply_message_id'].map(key=>[key,value[key]]));
  }
  const labels={
    none:'Notification not requested',queued:'Notification queued',sending:'Notification sending',
    sent:'Notification sent',failed:'Notification failed',suppressed:'Notification not sent',
    uncertain:'Notification outcome unknown',unknown:'Notification status unavailable'
  };
  function render(host,value,conversationId,messageId){
    if(!host)return null;
    const data=normalize(value,conversationId,messageId),signature=JSON.stringify(data);
    if(host.dataset.replyEvidenceSignature===signature)return data;
    host.dataset.replyEvidenceSignature=signature;host.classList.add('profile-owner-reply-status');
    host.dataset.replyEvidence=String(messageId);host.setAttribute('aria-label','Saved reply, notification, and viewing status');host.replaceChildren();
    function fact(key,label,stamp,kind=''){
      const item=document.createElement('span');item.dataset.replyFact=key;if(kind)item.dataset.state=kind;item.textContent=label;
      if(stamp){const full=new Date(stamp).toLocaleString();item.title=full;item.setAttribute('aria-label',label+' · '+full);}
      host.append(item);return item;
    }
    fact('saved','Reply saved',data?.saved_at_ms);
    if(!data?.available){fact('notification',labels.unknown,null,'unknown');fact('viewed','Viewing status unavailable',null,'unknown');return data;}
    const stamp=data.notification_status==='sent'?data.sent_at_ms:data.notification_status==='failed'?data.failed_at_ms:data.queued_at_ms;
    const notification=fact('notification',labels[data.notification_status],stamp,data.notification_status);
    if(data.notification_status==='sent')notification.title=(notification.title?notification.title+'. ':'')+'Sending was confirmed. This does not confirm delivery or viewing.';
    if(data.notification_status==='uncertain')notification.title='A sending attempt has no verified final result. It is not counted as sent or failed.';
    fact('viewed',data.viewed_at_ms?'Viewed':'No viewed confirmation',data.viewed_at_ms,data.viewed_at_ms?'viewed':'unviewed');
    if(data.replied_at_ms)fact('visitor_reply','Visitor replied',data.replied_at_ms,'replied');
    return data;
  }
  window.VP3ProfileOwnerReplyStatusV1=Object.freeze({normalize,render});
})();
