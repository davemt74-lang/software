(() => {
  'use strict';
  if (window.VP3VideoExportV1) return;
  const element = (tag,text='') => {
    const node=document.createElement(tag);
    node.textContent=text;
    return node;
  };

  function sameOrigin(value,path) {
    try {
      const url=new URL(value,location.href);
      return url.origin===location.origin&&url.pathname.endsWith(path)?url.href:'';
    } catch {return '';}
  }

  function mount({cfg,projectId,saveRevision}) {
    const endpoint=sameOrigin(cfg.exportEndpoint,'/api/video-export-v1.php');
    const panel=document.getElementById('videoExports');
    const status=document.getElementById('videoExportStatus');
    const projects=document.getElementById('videoExportList');
    const start=document.getElementById('videoExportMp4');
    const recent=document.getElementById('videoRecentExports');
    const close=document.getElementById('videoExportsClose');
    if (!endpoint||!panel||!status||!projects||!start||!recent||!close) return;
    const labels={queued:'Queued',rendering:'Rendering',ready:'Ready to download',failed:'Export failed'};
    let timer=0, controller=null, saving=false, returnFocus=null, displayedProject=0;

    async function post(action,input,signal) {
      const response=await fetch(endpoint,{
        method:'POST',credentials:'same-origin',cache:'no-store',signal,
        headers:{'Content-Type':'application/json','X-VP3-Working-Attention':cfg.exportPageBinding},
        body:JSON.stringify({action,csrf_token:cfg.csrfToken,...input}),
      });
      const data=await response.json();
      if (!response.ok||!data.ok) throw new Error(data.error||'The export status could not be loaded.');
      return data;
    }

    function card(job) {
      const item=element('li');
      item.dataset.videoExportState=job.state;
      const heading=element('strong',labels[job.state]||'Export');
      item.append(heading);
      if (job.state==='rendering') {
        const progress=element('progress');
        progress.max=100;
        progress.value=job.progress;
        progress.setAttribute('aria-label','Render progress');
        item.append(progress,element('span',`${job.progress}%`));
      }
      if (job.message) item.append(element('p',job.message));
      const path=sameOrigin(job.asset?.url,'/media-library-file-v86.php');
      if (job.state==='ready'&&path) {
        const link=element('a','Download MP4');
        link.href=path;
        link.download=(job.asset.title||'Export')+'.mp4';
        item.append(element('span',job.asset.title||'MP4 export'),link);
      }
      return item;
    }

    function report(data) {
      const jobs=data.exports||[];
      projects.replaceChildren(...jobs.map(card));
      if (jobs.some(job=>job.state==='queued')&&data.worker!=='ready') {
        status.textContent=data.worker==='unavailable'?'The export worker needs FFmpeg and FFprobe to render.':'Waiting for the export worker.';
      } else {
        status.textContent=jobs.length?'':'No exports for this saved project.';
      }
      return jobs.some(job=>['queued','rendering'].includes(job.state));
    }

    function stopRefresh() {
      clearTimeout(timer);
      controller?.abort();
      controller=null;
    }

    async function refresh() {
      const id=projectId();
      if (saving||panel.hidden||document.hidden||controller) return;
      if (displayedProject!==id) projects.replaceChildren();
      displayedProject=id;
      if (!id) {status.textContent='Save this project before exporting.';return;}
      const request=new AbortController();
      controller=request;
      const timeout=setTimeout(()=>request.abort(),12000);
      let poll=false;
      try {
        const data=await post('list',{project_id:id},request.signal);
        if (controller===request&&id===projectId()&&!panel.hidden) poll=report(data);
      } catch (error) {
        if (controller===request&&!panel.hidden) {
          status.textContent=error.name==='AbortError'?'Export status timed out. Checking again.':error.message;
          poll=error.name==='AbortError'||error instanceof TypeError;
        }
      } finally {
        clearTimeout(timeout);
        if (controller===request) {
          controller=null;
          if (poll&&!panel.hidden) timer=setTimeout(refresh,4000);
        }
      }
    }

    function open(trigger) {
      returnFocus=trigger;
      panel.hidden=false;
      close.focus({preventScroll:true});
    }

    function dismiss() {
      panel.hidden=true;
      stopRefresh();
      returnFocus?.focus({preventScroll:true});
    }

    start.addEventListener('click',async event=>{
      if(!event.isTrusted||saving)return;
      open(start);
      stopRefresh();
      saving=true;
      start.disabled=true;
      status.textContent='Preparing the saved project…';
      let queued=false;
      try {
        const saved=await saveRevision();
        const request=new AbortController();
        const timeout=setTimeout(()=>request.abort(),15000);
        try {
          const fields=cfg.exportChatOrigin?{...saved,chat_origin:cfg.exportChatOrigin}:saved;
          const data=await post('enqueue',fields,request.signal);
          if(!panel.hidden)projects.replaceChildren(card(data.export));
          queued=true;
        } finally {clearTimeout(timeout);}
      } catch(error) {
        status.textContent=error.name==='AbortError'?'The export could not be confirmed. Use Export MP4 again to check the same saved version.':error.message;
      } finally {
        saving=false;
        start.disabled=false;
        if(queued)void refresh();
      }
    });
    recent.addEventListener('click',()=>{
      open(recent);
      status.textContent='Loading exports…';
      void refresh();
    });
    close.addEventListener('click',dismiss);
    panel.addEventListener('keydown',event=>{
      if(event.key==='Escape'&&!panel.hidden){event.preventDefault();event.stopPropagation();dismiss();}
    });
    document.addEventListener('visibilitychange',()=>{
      if(document.hidden)stopRefresh();else void refresh();
    });
    document.addEventListener('stonefellow:video-saved',()=>{
      if(!panel.hidden&&displayedProject!==projectId()){stopRefresh();void refresh();}
    });
    window.addEventListener('pagehide',stopRefresh);
  }

  window.VP3VideoExportV1=Object.freeze({mount});
})();
