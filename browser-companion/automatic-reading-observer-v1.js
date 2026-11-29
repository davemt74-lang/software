/* No page content, URL, credentials or result data is sent by this observer. */
(()=>{
  if(globalThis.__vp3AutomaticObserverV1)return;globalThis.__vp3AutomaticObserverV1=true;
  let timer=null,last=0;
  const hint=()=>{clearTimeout(timer);if(document.visibilityState!=='visible')return;timer=setTimeout(()=>{if(Date.now()-last<2000)return;last=Date.now();chrome.runtime.sendMessage({type:'orb_auto_dirty'}).catch(()=>{observer.disconnect();});},3000);};
  const observer=new MutationObserver(records=>{if(records.some(r=>{const p=r.target.nodeType===1?r.target:r.target.parentElement;return p&&!p.closest('#vp3-on-page-agent,script,style,input,textarea,select,[contenteditable]');}))hint();});
  if(document.body)observer.observe(document.body,{subtree:true,childList:true,characterData:true,attributes:true,attributeFilter:['hidden','aria-hidden']});
  document.addEventListener('visibilitychange',hint);window.addEventListener('pageshow',hint);hint();
})();
