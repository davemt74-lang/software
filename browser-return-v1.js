(() => {
  'use strict';
  const script = document.currentScript;
  if (!script || window.top !== window.self) return;
  const { returnUrl, returnProof } = script.dataset;
  if (!returnUrl || !returnProof || new URL(returnUrl,location.href).origin !== location.origin) return;
  let busy=false, done=false, waiting=false, dirty=false, last=0, lastVisible=Date.now();
  // Do not replace unsaved input or retry a purchase, message or upload.
  document.addEventListener('input', e => { if (e.isTrusted) dirty=true; },true);
  function resume() {
    if (done || !waiting || document.hidden || !document.hasFocus()) return;
    done=true;
    const draft = [...document.querySelectorAll('textarea,[contenteditable=true],input[type=file]')]
      .some(el=>el.files?.length || (el.value || el.textContent || '').trim());
    if (!dirty && !draft && !document.querySelector('textarea:focus,input:focus')) {
      location.replace(location.href);
      return;
    }
    const bar=document.createElement('aside');
    bar.setAttribute('role','status');
    bar.style.cssText='position:fixed;z-index:2147483647;bottom:1rem;left:5%;max-width:85%;padding:.8rem;background:#152736;color:white;border-radius:8px';
    bar.append('Save any unfinished text before reconnecting. ');
    const btn=document.createElement('button');
    btn.type='button';
    btn.textContent='Reconnect';
    btn.onclick=()=>location.replace(location.href);
    bar.append(btn);
    document.body.append(bar);
  }
  async function check() {
    if (done || busy || document.hidden || !document.hasFocus() || !navigator.onLine || Date.now()-last<3000) return;
    busy=true;
    last=Date.now();
    try {
      const res=await fetch(returnUrl,{credentials:'same-origin',cache:'no-store',redirect:'error',
        headers:{'X-VP3-Return':returnProof},signal:AbortSignal.timeout(8000)});
      if (!res.ok) return;
      const data=await res.json();
      if (data.status==='refresh') { waiting=true; resume(); }
      if (data.status==='changed') {
        done=true;
        window.dispatchEvent(new Event('stonefellow:session-expired'));
        // Do not reopen this private URL against another profile.
        const panel=document.createElement('main');
        panel.style.cssText='font:18px/1.5 system-ui;margin:12vh auto;padding:1rem;max-width:30em';
        panel.append('This browser’s sign-in changed. ');
        const link=document.createElement('a');
        link.href=new URL('../home.php',new URL(returnUrl,location.href)).href;
        link.textContent='Return to VP3';
        panel.append(link);
        document.body.replaceChildren(panel);
      }
    } catch (_) { /* A temporary outage never clears an authorization. */ }
    finally { busy=false; }
  }
  document.addEventListener('visibilitychange',()=>{
    if (!document.hidden) check();
  });
  // A suspended tab may resume without a focus event. Check the first real
  // interaction after a quiet period, never a periodic background timer.
  function awaken(event) {
    if (!event.isTrusted) return;
    const now=Date.now();
    if (now-lastVisible>90000) check();
    lastVisible=now;
  }
  for (const type of ['pointerdown','keydown','touchstart']) window.addEventListener(type,awaken,{passive:true});
  window.addEventListener('focus',check);
  window.addEventListener('online',check);
  window.addEventListener('pageshow',e=>{if(e.persisted)check();});
  window.addEventListener('vp3:browser-check',check);
})();
