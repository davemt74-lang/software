(() => {
  'use strict';
  const el=id=>document.getElementById(id),device=el('companion-tool').dataset.device;
  const status=text=>el('status').textContent=text;
  let player=null,writing=false,polling=false,version=0,editing=false;
  const format=n=>Math.floor(n/60)+':'+String(Math.floor(n%60)).padStart(2,'0');
  async function request(action,data={}){
    const r=await fetch('api/phone-location-v1.php?companion_remote=1',{method:'POST',cache:'no-store',
      headers:{'Content-Type':'application/json','X-VP3-Phone':'1'},body:JSON.stringify({action,device_id:device,...data})});
    const result=await r.json();if(!r.ok||!result.ok)throw Error(r.status===403||r.status===401?'Open the remote from an approved phone with private Agent access.':result.error||'The player is unavailable.');return result;
  }
  function show(p){
    if(p?.media!==player?.media)editing=false;
    player=p;el('remote').hidden=!p;
    if(!p){status('Play music or a video in VP3 on your desktop, then choose Enable phone remote on the player.');return;}
    el('title').textContent=p.title;el('art').hidden=!p.cover;
    if(p.cover&&el('art').getAttribute('src')!==p.cover)el('art').src=p.cover;
    el('toggle').textContent=p.paused?'Play':'Pause';el('time').textContent=format(p.position)+' / '+format(p.duration);
    if(!editing){el('seek').max=p.duration;el('seek').value=p.position;}
    el('seek').disabled=el('back').disabled=!p.duration||p.waiting||writing;
    el('next').disabled=!p.next||p.waiting||writing;el('toggle').disabled=p.waiting||writing;
    status(p.waiting?'Waiting for the desktop…':'');
  }
  async function poll(){
    if(polling||writing||document.hidden)return;
    const ticket=version;polling=true;
    try{const r=await request('remote_read');if(ticket===version)show(r.player);}
    catch(e){if(ticket===version){show(null);status(e.message);}}finally{polling=false;}
  }
  async function send(command,position){
    if(writing||!player)return;
    ++version;writing=true;show(player);
    try{await request('remote_command',{media:player.media,seq:player.seq,command,position});}
    catch(e){status(e.message);}finally{writing=false;void poll();}
  }
  el('back').onclick=()=>send('seek',Math.max(0,player.position-10));
  el('toggle').onclick=()=>send(player.paused?'play':'pause');
  el('next').onclick=()=>send('next');
  el('seek').oninput=()=>{editing=true;};
  el('seek').onchange=()=>{editing=false;void send('seek',Number(el('seek').value));};
  window.addEventListener('focus',poll);document.addEventListener('visibilitychange',poll);
  setInterval(poll,1500);void poll();
})();
