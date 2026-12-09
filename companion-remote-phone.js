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
  let knownQueue=null,searchVersion=0;
  function clearSearch(){
    searchVersion++;el('results').replaceChildren();el('searchStatus').textContent='';el('query').value='';
  }
  function showQueue(p){
    if(!p || p.media!==player?.media || !p.editable&&player?.editable)clearSearch();
    if(!p){knownQueue=null;el('upcoming').replaceChildren();return;}
    el('queuePanel').hidden=!p.queue_revision;
    el('catalog').hidden=!p.editable;
    if(Array.isArray(p.upcoming)&&knownQueue!==p.queue_revision){
      const rows=p.upcoming.map(title=>{const row=document.createElement('li');row.textContent=title;return row;});
      el('upcoming').replaceChildren(...rows);
      el('queueEmpty').hidden=rows.length>0;knownQueue=p.queue_revision;
    }
    el('results').querySelectorAll('button').forEach(b=>b.disabled=writing||p.waiting);
  }
  el('catalog').onsubmit=async event=>{
    event.preventDefault();
    const query=el('query').value.trim(),media=player?.media,ticket=++searchVersion;
    if(!media||!query)return;
    el('results').replaceChildren();el('searchStatus').textContent='Searching…';
    try{
      const result=await request('remote_search',{media,query,known_queue:knownQueue});
      if(searchVersion!==ticket||media!==player?.media)return;
      for(const track of result.tracks){
        const row=document.createElement('li'),label=document.createElement('strong'),buttons=document.createElement('div');
        label.textContent=[track.title,track.artist,track.album].filter(Boolean).join(' · ');buttons.className='actions';
        for(const [command,title] of [['queue_next','Play next'],['queue_end','Add to end']]){
          const b=document.createElement('button');b.type='button';b.textContent=title;
          b.disabled=writing||player.waiting;b.onclick=()=>send(command,undefined,track.id);buttons.append(b);
        }
        row.append(label,buttons);el('results').append(row);
      }
      el('searchStatus').textContent=result.tracks.length?'':'No matching tracks.';
    }catch(error){if(ticket===searchVersion)el('searchStatus').textContent=error.message;}
  };
  function show(p){
    showQueue(p);
    if(p?.media!==player?.media)editing=false;
    player=p;el('remote').hidden=!p;
    if(!p){status('In desktop Agent Chat, open Chat tools (+) and choose Enable phone remote. Play music or a video to connect. For video on another member page, use its player control.');return;}
    el('title').textContent=p.title;el('art').hidden=!p.cover;
    if(p.cover&&el('art').getAttribute('src')!==p.cover)el('art').src=p.cover;
    el('toggle').textContent=p.paused?'Play':'Pause';el('time').textContent=format(p.position)+' / '+format(p.duration);
    if(!editing){el('seek').max=p.duration;el('seek').value=p.position;}
    el('seek').disabled=el('back').disabled=!p.duration||p.waiting||writing;
    el('next').disabled=!p.next||p.waiting||writing;el('toggle').disabled=p.waiting||writing;
    status(p.waiting?'Waiting for the desktop…':p.queue_notice||'');
  }
  async function poll(){
    if(polling||writing||document.hidden)return;
    const ticket=version;polling=true;
    try{const r=await request('remote_read',{known_queue:knownQueue});if(ticket===version)show(r.player);}
    catch(e){if(ticket===version){show(null);status(e.message);}}finally{polling=false;}
  }
  async function send(command,position,track_id){
    if(writing||!player)return;
    ++version;writing=true;show(player);
    try{await request('remote_command',{media:player.media,seq:player.seq,command,position,track_id});}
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
