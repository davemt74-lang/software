'use strict';

// Each tab owns its unfinished card. The event and confirmed encounters live on the server.
window.VP3EventDraft = async function(owner,event) {
  const tabKey='vp3-event-scanner-tab';
  let tab=sessionStorage.getItem(tabKey);
  if(!tab){tab=crypto.randomUUID();sessionStorage.setItem(tabKey,tab);}
  const key=[owner,event,tab];
  const db=await new Promise((resolve,reject)=>{
    const open=indexedDB.open('vp3-event-card-drafts',1);
    open.onupgradeneeded=()=>open.result.createObjectStore('cards');
    open.onsuccess=()=>resolve(open.result);
    open.onerror=()=>reject(open.error);
  });
  function operate(mode,action){
    return new Promise((resolve,reject)=>{
      const tx=db.transaction('cards',mode);
      const request=action(tx.objectStore('cards'));
      tx.oncomplete=()=>resolve(request.result);
      tx.onabort=()=>reject(tx.error||Error('Draft storage unavailable.'));
    });
  }
  return {
    read:()=>operate('readonly',s=>s.get(key)),
    write:data=>operate('readwrite',s=>s.put(data,key)),
    clear:()=>operate('readwrite',s=>s.delete(key))
  };
};
