'use strict';
window.VP3PhoneTranscriptSettings = (host, request, dataset) => {
  if (!host) return;
  const controls=host.querySelector('[data-controls]'),status=host.querySelector('[data-status]');
  let device=null,revision=0;
  const node=(tag,text)=>{const el=document.createElement(tag);el.textContent=text;return el;};
  function draw(data,selected) {
    controls.replaceChildren();
    if(!data.sessions.length){status.textContent='Create a transcript in the transcription library first.';return;}
    const select=document.createElement('select'),label=node('label','Transcript '), form=document.createElement('fieldset');
    for(const item of data.sessions)select.add(new Option(item.title,item.id));
    if(data.sessions.some(item=>item.id===selected))select.value=String(selected);
    label.append(select);controls.append(label,form);
    const render=()=>{
      ++revision;
      const item=data.sessions.find(item=>String(item.id)===select.value);
      const check=(caption,checked)=>{
        const label=node('label',''),box=document.createElement('input');
        box.type='checkbox';box.checked=checked;label.append(box,' '+caption);form.append(label,document.createElement('br'));return box;
      };
      form.replaceChildren();form.append(node('legend',item.title));
      const allowed=check('Allow this phone to record here',Boolean(item.grant));
      const plugins=new Map();
      const details=document.createElement('details'),summary=node('summary','Research plugins');
      details.append(summary);form.append(details);
      for(const [id,title] of Object.entries(data.catalog)){
        const label=node('label',''),box=document.createElement('input');
        box.type='checkbox';box.checked=item.plugins.includes(id);plugins.set(id,box);label.append(box,' '+title);details.append(label,document.createElement('br'));
      }
      const web=check('Include web research in this run',false);
      const save=node('button','Save settings'),run=node('button','Run saved plugins'),view=node('a','Open transcript and results');
      view.href='artist-listening.php?session='+item.id+(item.plugins.length?'#phone-results='+item.plugins.join(','):'');
      save.type=run.type='button';run.disabled=!item.plugins.length;form.append(save,' ',run,' ',view);
      save.onclick=async()=>{
        const version=++revision;form.disabled=true;status.textContent='Saving…';
        try{
          const result=await request('transcript_configure',{device_id:device,session_id:item.id,allowed:allowed.checked,
            expected_grant:item.grant,expected_plugins:item.plugins,plugins:[...plugins].filter(([,box])=>box.checked).map(([id])=>id)});
          if(version===revision){draw(result,item.id);status.textContent='Settings saved.';}
        }catch(error){if(version===revision){form.disabled=false;status.textContent=error.status===409?'Settings changed elsewhere. Reopen Transcriptions to refresh.':'Could not save settings. Try again.';}}
      };
      run.onclick=async()=>{
        const version=++revision;form.disabled=true;status.textContent='Running saved plugins…';
        try {
          const response=await fetch('api/artist-listening-intelligence-v300.php',{method:'POST',credentials:'same-origin',cache:'no-store',
            headers:{'Content-Type':'application/json','X-VP3-Working-Attention':dataset.binding},
            body:JSON.stringify({action:'analyze',mode:'manual',session_id:item.id,apps:item.plugins,workflow:{web_research:web.checked},csrf_token:dataset.csrf})});
          const result=await response.json();
          if(!response.ok||!result.ok)throw new Error(result.error||'Plugin analysis failed.');
          if(version===revision)status.textContent=Object.keys(result.plugin_errors||{}).length?'Some plugins need attention. Open the transcript for details.':result.skipped?'No new analysis. Open the transcript for details.':'Analysis finished. Open the transcript to review results.';
        }catch(error){if(version===revision)status.textContent=error.message;}
        finally{if(version===revision)form.disabled=false;}
      };
      status.textContent='';
    };
    select.onchange=render;render();
  }
  async function refresh(){
    const version=++revision;controls.replaceChildren();status.textContent='';
    if(!device||!host.open)return;
    status.textContent='Loading transcriptions…';
    try{const result=await request('transcript_settings',{device_id:device});if(version===revision)draw(result);}
    catch{if(version===revision)status.textContent='Could not load transcriptions. Check access and Database Upgrade, then reopen this section.';}
  }
  host.addEventListener('toggle',refresh);
  return {bind(id){if(device!==id){device=id;void refresh();}}};
};
