(() => {
  const root=document.getElementById('federationFleetHealthV280'); if(!root)return;
  const endpoint=root.dataset.endpoint||'/api/tracky-federation-fleet-health-v280.php';
  const esc=(v='')=>String(v).replace(/[&<>'"]/g,c=>({'&':'&amp;','<':'&lt;','>':'&gt;',"'":'&#39;','"':'&quot;'}[c]));
  const pretty=v=>String(v||'unknown').replaceAll('_',' ');
  const badge=s=>'<span class="cffh280-state '+esc(s||'unknown')+'">'+esc(pretty(s))+'</span>';
  function device(d){return '<article class="cffh280-device"><div class="cffh280-row"><div><strong>'+esc(d.label||d.device_id||'Device')+'</strong><small>'+esc(pretty(d.hardware_profile||'custom'))+'</small></div>'+badge(d.state)+'</div><div class="cffh280-meta"><span>OS <b>'+esc(d.os_version||'n/a')+'</b></span><span>Runtime <b>'+esc(d.runtime_status||'unknown')+'</b></span><span>Upgrade <b>'+esc(d.upgrade_state||d.update_status||'unknown')+'</b></span><span>Storage <b>'+esc(d.storage_state||'unknown')+'</b></span><span>Backup <b>'+esc(d.backup_state||'unknown')+'</b></span><span>Cameras <b>'+Number(d.camera_count||0)+'</b></span><span>Sensors <b>'+Number(d.sensor_count||0)+'</b></span><span>Models <b>'+Number(d.active_models||0)+' · '+esc(d.model_health||'unknown')+'</b></span><span>Calibration <b>'+Number(d.calibration_profiles||0)+' · '+esc(d.calibration_state||'unknown')+'</b></span><span>Errors <b>'+Number(d.error_count||0)+'</b></span></div></article>'}
  function site(s){return '<section class="cffh280-site"><div class="cffh280-row"><div><strong>'+esc(s.label||s.site_id)+'</strong><small>'+esc(s.site_id||'')+'</small></div>'+badge(s.state)+'</div><p>'+esc(s.message||'')+'</p><div class="cffh280-trust">Federation '+esc(pretty(s.federation_state))+' · diagnostics '+(s.diagnostics_current?'current':'qualified / last-known')+'</div>'+(s.devices?.length?s.devices.map(device).join(''):'<div class="cffh280-empty">No device diagnostics projected.</div>')+'</section>'}
  function render(wrapper){const report=wrapper.preferred_fleet_health||{};root.querySelector('[data-cffh280-overall]').innerHTML=badge(report.overall_state);root.querySelector('[data-cffh280-sites]').textContent=Number(report.counts?.sites||0);root.querySelector('[data-cffh280-devices]').textContent=Number(report.counts?.devices||0);root.querySelector('[data-cffh280-degraded]').textContent=Number(report.counts?.degraded||0);root.querySelector('[data-cffh280-critical]').textContent=Number(report.counts?.critical||0);root.querySelector('[data-cffh280-list]').innerHTML=(report.sites||[]).length?report.sites.map(site).join(''):'<div class="cffh280-empty">No fleet diagnostics mirrored yet.</div>'}
  let generation=0,controller=null;
  async function load(){
    const ticket=++generation;
    controller?.abort();controller=new AbortController();
    const activeController=controller;
    const timeout=setTimeout(()=>activeController.abort(),12000);
    const status=root.querySelector('[data-cffh280-status]');status.textContent='Refreshing…';
    try{
      const r=await fetch(endpoint,{credentials:'same-origin',headers:{Accept:'application/json'},signal:activeController.signal});
      const data=await r.json();if(ticket!==generation)return;
      if(!r.ok||data.ok===false)throw new Error(data.error||'Fleet diagnostics unavailable.');
      const wrapper=data.federation_fleet_health||{};render(wrapper);
      status.textContent=wrapper.available?(wrapper.snapshots?.[0]?.fresh?'Current HomeServer report':'Last-known HomeServer report'):'No current fleet report available.';
    }catch(error){
      if(ticket!==generation)return;
      // A failed refresh must not leave private records or healthy badges
      // from a previously authorized source on the screen.
      render({});status.textContent=error.name==='AbortError'?'Fleet refresh timed out. Try again.':error.message;
    }finally{clearTimeout(timeout);}
  }
  root.querySelector('[data-cffh280-refresh]')?.addEventListener('click',load);
  setInterval(()=>{if(!document.hidden)void load();},20000);
  document.addEventListener('visibilitychange',()=>{if(!document.hidden)void load();});
  void load();
})();
