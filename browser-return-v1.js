(() => {
  'use strict';
  const script = document.currentScript;
  if (!script || window.top !== window.self) return;
  const { returnUrl, returnProof } = script.dataset;
  if (!returnUrl || !returnProof || new URL(returnUrl,location.href).origin !== location.origin) return;
  let busy=false, done=false, last=0, lastVisible=Date.now(), bar=null, followUp;
  // Compare live controls to their saved defaults. Never copy private form
  // values to a recovery log, send them to the probe or resubmit a form.
  const edited = new WeakSet();
  document.addEventListener('input', e => { if (e.isTrusted) edited.add(e.target); },true);
  function unfinished() {
    const voice=window.STONEFELLOW_CHAT_CONTINUITY;
    if (document.querySelector('#chatStopButton:not([hidden]),#chatVoiceStatus[data-state="listening"]')
        || voice?.hasVoicePreview?.() || voice?.isBusy?.()
        || window.VP3ChatSources?.hasSelection?.()) return true;
    return [...document.querySelectorAll('textarea,[contenteditable=true],input,select')].some(el=>{
      if (el.type==='file') return !!el.files?.length;
      if (el.isContentEditable) return !!el.textContent.trim();
      if (el.id==='chatInput') return !!el.value.trim();
      if (el.tagName==='TEXTAREA') return el.value!==el.defaultValue;
      if (!edited.has(el)) return false;
      if (el.type==='radio'||el.type==='checkbox') return el.checked!==el.defaultChecked;
      if (el.tagName==='SELECT') return [...el.options].some(o=>o.defaultSelected!==o.selected);
      return el.value!==el.defaultValue;
    });
  }
  function resume() {
    if (done || document.hidden || !document.hasFocus()) return;
    if (!unfinished()) {
      done=true;
      location.replace(location.href);
      return;
    }
    if (bar) return;
    bar=document.createElement('aside');
    bar.setAttribute('role','status');
    bar.style.cssText='position:fixed;z-index:2147483647;bottom:1rem;left:5%;max-width:85%;padding:.8rem;background:#152736;color:white;border-radius:8px';
    bar.append('Finish or save your work before reconnecting. ');
    const btn=document.createElement('button');
    btn.type='button';
    btn.textContent='Reconnect';
    // The account may have changed while this prompt was visible. Recheck
    // the binding before navigating. Never restart a pending send.
    btn.onclick=()=>check(!document.querySelector('#chatStopButton:not([hidden])'));
    bar.append(btn);
    document.body.append(bar);
  }
  async function check(manual=false) {
    if (done || busy || document.hidden || !document.hasFocus() || !navigator.onLine) return;
    clearTimeout(followUp);
    if (manual!==true && Date.now()-last<3000) {
      followUp=setTimeout(check,3000-(Date.now()-last));
      return;
    }
    busy=true;
    last=Date.now();
    try {
      const res=await fetch(returnUrl,{credentials:'same-origin',cache:'no-store',redirect:'error',
        headers:{'X-VP3-Return':returnProof},signal:AbortSignal.timeout(8000)});
      if (!res.ok) return;
      const data=await res.json();
      if (data.status==='current') { bar?.remove(); bar=null; }
      if (data.status==='refresh') {
        if (manual===true && !document.hidden && document.hasFocus()
            && !document.querySelector('#chatStopButton:not([hidden])')) {
          done=true;
          location.replace(location.href);
        } else resume();
      }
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
