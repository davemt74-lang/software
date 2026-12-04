'use strict';

/** Private project save/read coordination. Source revisions are enforced again by PHP. */
window.VP3VideoProjectSyncV1 = ({cfg,getId,setId,read,apply,normalize,setStatus,setProjectMedia}) => {
  const stable=value=>JSON.stringify(value,(_key,item)=>item&&typeof item==='object'&&!Array.isArray(item)
    ?Object.fromEntries(Object.keys(item).sort().map(key=>[key,item[key]])):item);
  const copy=value=>JSON.parse(JSON.stringify(value));
  let baseline=copy(read()),revision=String(cfg.projectRevision||''),blocked=false,remote=null,saving=false,reading=false;
  const banner=document.getElementById('videoProjectConflict');
  const reload=document.getElementById('videoLoadSaved');
  const saveCopy=document.getElementById('videoSaveConflictCopy');
  const dirty=()=>stable(read())!==stable(baseline);
  const savedEvent=()=>document.dispatchEvent(new CustomEvent('stonefellow:video-saved',{detail:{projectId:getId(),dirty:dirty(),blocked}}));
  const conflict=project=>{
    blocked=true;remote=project||null;
    if(banner)banner.hidden=false;
    if(reload)reload.disabled=!remote;
    setStatus(project?'This project changed elsewhere. Your edits are kept in this tab.':'The saved project is unavailable. Save your work as a copy.','error');
    savedEvent();
  };
  const clearConflict=()=>{blocked=false;remote=null;if(banner)banner.hidden=true;};
  const accept=(project,replace=false)=>{
    baseline=normalize(project);revision=String(project.revision||'');
    if(replace)apply(copy(baseline));
    clearConflict();savedEvent();
  };
  function mergeArrivals(project){
    const latest=normalize(project),before=baseline;
    if(latest.title!==before.title||stable(latest.settings)!==stable(before.settings))return false;
    const original=new Set(before.timeline.map(clip=>clip.id));
    const retained=latest.timeline.filter(clip=>original.has(clip.id));
    if(stable(retained)!==stable(before.timeline))return false;
    const added=latest.timeline.filter(clip=>!original.has(clip.id));
    if(added.some(clip=>!/^phone-[a-f0-9]{32}$/.test(clip.id)||clip.source_kind!=='asset'
      ||!['photo','video'].includes(clip.media_type)||Number(clip.lane)!==0))return false;
    const local=copy(read()),ids=new Set(local.timeline.map(clip=>clip.id));
    let end=local.timeline.filter(clip=>clip.media_type!=='audio'&&Number(clip.lane)===0)
      .reduce((max,clip)=>Math.max(max,clip.start+clip.duration),0);
    for(const clip of added){
      if(ids.has(clip.id))continue;
      const next={...clip,start:Math.max(end,clip.start),order:local.timeline.length};
      if(next.start+next.duration>86400||local.timeline.length>=300)return false;
      local.timeline.push(next);ids.add(next.id);end=next.start+next.duration;
    }
    apply(local);baseline=latest;revision=String(project.revision);clearConflict();savedEvent();return true;
  }
  function integrate(project){
    if(!project||project.project_id!==getId()||!/^[a-f0-9]{64}$/.test(project.revision||''))return false;
    if(project.revision===revision)return true;
    if(!dirty()){accept(project,true);return true;}
    if(mergeArrivals(project))return true;
    conflict(project);return false;
  }
  async function transport(action,fields={}){
    const controller=new AbortController(),timer=setTimeout(()=>controller.abort(),15000);
    try{
      const response=await fetch(cfg.saveEndpoint,{method:'POST',credentials:'same-origin',cache:'no-store',
        headers:{'Content-Type':'application/json'},signal:controller.signal,
        body:JSON.stringify({action,csrf_token:cfg.csrfToken,...fields})});
      return {response,data:await response.json()};
    }finally{clearTimeout(timer);}
  }
  async function refresh(){
    const id=getId();
    if(!id||!revision||reading||saving||document.hidden||blocked)return false;
    reading=true;
    try{
      const {response,data}=await transport('read',{project_id:id});
      if(getId()!==id)return false;
      if(response.status===404||response.status===403){conflict(null);return false;}
      if(!response.ok||!data.ok||!data.project)return false;
      if(Array.isArray(data.project_media))setProjectMedia(data.project_media);
      return integrate(data.project);
    }catch{return false;}finally{reading=false;}
  }
  async function save(asCopy=false){
    if(saving||blocked&&!asCopy)return false;
    saving=true;if(saveCopy)saveCopy.disabled=true;
    setStatus('Saving…','working');
    try{
      for(let attempt=0;attempt<2;attempt++){
        const id=asCopy?0:getId(),sent=copy(read());
        const {response,data}=await transport('save',{project_id:id,title:sent.title,timeline:sent.timeline,
          ...sent.settings,expected_revision:asCopy?'':revision});
        if(response.status===409&&data.code==='project_conflict'&&!asCopy){
          if(attempt===0&&integrate(data.project))continue;
          conflict(data.project);return false;
        }
        if(!response.ok||!data.ok)throw Error(data.error||'Could not save project.');
        const unchanged=stable(read())===stable(sent);
        setId(Number(data.project_id||id));
        if(data.project){
          const normalized=normalize(data.project);
          const replace=unchanged&&stable(read())!==stable(normalized);
          accept(data.project,replace);
        }else{baseline=sent;clearConflict();savedEvent();}
        setStatus(data.message||'Saved.','success');return true;
      }
      return false;
    }catch(error){setStatus(error.name==='AbortError'?'Saving timed out. Your edits remain in this tab.':error.message,'error');return false;}
    finally{saving=false;if(saveCopy)saveCopy.disabled=false;}
  }
  reload?.addEventListener('click',()=>{
    if(!remote||saving)return;
    if(dirty()&&!confirm('Replace this tab’s unsaved edits with the saved project? Save a copy first if you want to keep both.'))return;
    accept(remote,true);setStatus('Loaded the saved project.','success');
  });
  saveCopy?.addEventListener('click',()=>void save(true));
  return Object.freeze({save,refresh,isBlocked:()=>blocked,isSaving:()=>saving,isDirty:dirty,integrate,revision:()=>revision});
};
