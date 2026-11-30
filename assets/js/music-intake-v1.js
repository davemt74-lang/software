(() => {
  'use strict';
  const protocol='vp3_music_intake_v1';
  const uuidPattern=/^[a-f0-9]{8}-[a-f0-9]{4}-[1-8][a-f0-9]{3}-[89ab][a-f0-9]{3}-[a-f0-9]{12}$/i;
  const sessionPattern=/^[a-f0-9]{32}$/;
  const states=new Set(['uploading','paused','ready','committed','cancelled','expired']);
  const clone=value=>value==null?value:JSON.parse(JSON.stringify(value));
  const positive=value=>Number.isSafeInteger(value)&&value>0;
  const bytes=value=>value>=1073741824?(value/1073741824).toFixed(1)+' GB':value>=1048576?(value/1048576).toFixed(1)+' MB':Math.max(1,Math.ceil(value/1024))+' KB';
  const date=value=>{const parsed=new Date(value);return Number.isNaN(parsed.valueOf())?'the server expiry':parsed.toLocaleString();};
  const uuid=()=>{if(crypto.randomUUID)return crypto.randomUUID();const data=crypto.getRandomValues(new Uint8Array(16));data[6]=(data[6]&15)|64;data[8]=(data[8]&63)|128;const text=[...data].map(n=>n.toString(16).padStart(2,'0')).join('');return `${text.slice(0,8)}-${text.slice(8,12)}-${text.slice(12,16)}-${text.slice(16,20)}-${text.slice(20)}`;};
  const element=(tag,attrs={},text='')=>{const node=document.createElement(tag);for(const [key,value] of Object.entries(attrs)){if(key==='class')node.className=value;else node.setAttribute(key,String(value));}if(text)node.textContent=text;return node;};
  const button=(text,handler,kind='')=>{const node=element('button',{type:'button',class:'mi-button'+(kind?' '+kind:'')},text);node.addEventListener('click',handler);return node;};
  const descriptor=(value,key=null)=>({...(key?{key}:{}),name:String(value.name||'').slice(0,240),size:value.size,fingerprint:value.fingerprint,chunk_bytes:value.chunk_bytes});

  function mount(root) {
    if(root.dataset.intakeMounted)return null;root.dataset.intakeMounted='1';
    let config;
    try{config=JSON.parse(root.dataset.config || '{}');}catch(_){root.textContent='Reload the song intake page.';return null;}
    const owner=config.owner_user_id,workspace=config.workspace_id;
    if(!positive(owner)||!positive(workspace)||typeof config.csrf_token!=='string'){root.textContent='Choose a signed-in Music Workspace first.';return null;}
    const endpoint=new URL(config.endpoint,window.location.href),stemEndpoint=new URL(config.stem_endpoint,window.location.href);
    if(endpoint.origin!==window.location.origin||stemEndpoint.origin!==window.location.origin){root.textContent='The intake service must use this site.';return null;}
    const importer=window.VP3StemPackageImporterV1;
    if(!importer){root.textContent='Reload the current song importer.';return null;}
    const key=`vp3.music-intake.v1:${owner}:${workspace}`,items=new Map(),requests=new Set();
    let batchId=uuid(),limits=null,formats=null,nextAfter=null,epoch=0,withdrawn=false,loaded=false,loading=false,running=false,current=null,pauseRequested=false;
    const heading=element('h1',{},'Add several songs');
    const intro=element('p',{class:'mi-intro'},'Choose up to 30 listening masters, then attach optional artwork and a REAPER package to each song. Each song is saved as an unpublished draft. Review the REAPER mapping before its stems are saved.');
    const notice=element('p',{class:'mi-status',role:'status','aria-live':'polite',tabindex:'-1'},'Checking this workspace and saved uploads…');
    const retry=button('Check saved uploads',()=>void refresh());
    const privateArea=element('div',{'data-intake-private':''});privateArea.hidden=true;
    const add=element('section',{class:'mi-panel mi-add','aria-label':'Choose listening masters'});
    const mastersLabel=element('label',{},'Listening masters');
    const masters=element('input',{type:'file',multiple:'',accept:'.mp3,.m4a,.wav,.ogg','data-intake-masters':''});mastersLabel.append(masters);
    const addActions=element('div',{class:'mi-actions'}),newBatch=button('Start another batch',()=>{batchId=uuid();save();renderSummary();announce('New batch ready. Choose up to 30 listening masters.');masters.focus();});addActions.append(newBatch);add.append(mastersLabel,addActions);
    const hint=element('p',{class:'mi-caption'},'Artwork and REAPER packages are chosen per song. File names never decide which song receives a file.');
    const queue=element('section',{class:'mi-panel','aria-label':'Queue progress'});
    const summary=element('p',{class:'mi-summary','data-intake-summary':''});
    const queueActions=element('div',{class:'mi-actions'});
    const startAll=button('Start queued songs',()=>void runQueue([...items.values()].filter(item=>item.batchId===batchId&&!item.frozen&&!item.session)), 'primary');startAll.dataset.intakeStart='';
    const pauseAll=button('Pause queue',()=>void pauseCurrent());pauseAll.dataset.intakePause='';pauseAll.hidden=true;
    queueActions.append(startAll,pauseAll);queue.append(summary,queueActions);
    const list=element('div',{'data-intake-items':''});
    const empty=element('p',{class:'mi-empty'},'Choose listening masters above to prepare your songs. Saved uploads from this workspace will also appear here.');
    const more=button('More saved songs',()=>void refresh(true));more.dataset.intakeMore='';more.hidden=true;
    privateArea.append(add,hint,queue,empty,list,more);root.replaceChildren(heading,intro,notice,retry,privateArea);

    function announce(message,error=false){notice.textContent=message;notice.className='mi-status'+(error?' error':'');}
    function safeUrl(value){try{const url=new URL(value,window.location.href);return url.origin===window.location.origin&&['http:','https:'].includes(url.protocol)?url.href:null;}catch(_){return null;}}
    function halt(){epoch++;for(const abort of requests)abort.abort();requests.clear();for(const item of items.values()){item.abort?.abort();item.engine?.stop();}pauseRequested=true;}
    function withdraw(){if(withdrawn)return;withdrawn=true;halt();try{localStorage.removeItem(key);}catch(_){}items.clear();masters.value='';const title=element('h1',{},'Song intake unavailable');const message=element('p',{},'Your signed-in account or workspace access changed. Reload to check current access.');root.replaceChildren(title,message,button('Reload',()=>window.location.reload()));}
    function save(){
      if(withdrawn)return;
      const saved=[...items.values()].filter(item=>item.batchId===batchId||item.frozen&&item.session?.status!=='cancelled'&&item.session?.status!=='expired'&&(!item.session?.receipt||item.projectCheckpoint&&!item.projectState?.receipt)).slice(-90)
        .map(item=>({item_id:item.id,batch_id:item.batchId,title:item.title,album_id:item.albumId,frozen:clone(item.frozen),session_id:item.session?.session_id || item.sessionId || null,
          draft_files:clone(item.draftFiles),project_checkpoint:clone(item.projectCheckpoint),project_cancelled:item.projectCancelled===true}));
      try{localStorage.setItem(key,JSON.stringify({version:1,owner_user_id:owner,workspace_id:workspace,batch_id:batchId,items:saved}));}
      catch(_){announce('Browser recovery storage is unavailable. Saved server uploads can still be reopened with Check saved uploads.',true);}
    }
    function restore(){
      let saved;try{saved=JSON.parse(localStorage.getItem(key)||'null');}catch(_){}
      if(!saved||saved.version!==1||saved.owner_user_id!==owner||saved.workspace_id!==workspace||!Array.isArray(saved.items)||saved.items.length>90)return;
      if(uuidPattern.test(saved.batch_id||''))batchId=saved.batch_id;
      for(const value of saved.items){
        if(!uuidPattern.test(value.item_id||'')||!uuidPattern.test(value.batch_id||'')||typeof value.title!=='string'||!Number.isSafeInteger(value.album_id)||value.album_id<0)continue;
        const item=makeItem(value.item_id,value.batch_id,value.title.slice(0,190),value.album_id);
        if(value.frozen&&value.frozen.item_id===item.id&&value.frozen.batch_id===item.batchId&&Array.isArray(value.frozen.assets)&&value.frozen.assets.length<=2)item.frozen=value.frozen;
        item.sessionId=sessionPattern.test(value.session_id||'')?value.session_id:null;
        item.draftFiles=value.draft_files&&typeof value.draft_files==='object'?value.draft_files:{};
        const checkpoint=value.project_checkpoint;
        if(checkpoint&&checkpoint.owner_user_id===owner&&checkpoint.workspace_id===workspace&&positive(checkpoint.track_id)&&sessionPattern.test(checkpoint.session_id||''))item.projectCheckpoint=checkpoint;
        item.projectCancelled=value.project_cancelled===true;items.set(item.id,item);
      }
    }
    async function api(action,fields={},file=null,signal=null){
      if(withdrawn)throw new Error('Workspace access changed.');
      const requestEpoch=epoch,abort=new AbortController();requests.add(abort);
      const relay=()=>abort.abort();signal?.addEventListener('abort',relay,{once:true});if(signal?.aborted)abort.abort();
      let body;
      const common={protocol,action,csrf_token:config.csrf_token,workspace_id:workspace};
      if(file){body=new FormData();for(const [name,value]of Object.entries({...fields,...common}))body.append(name,String(value));body.append('chunk',file,'chunk.part');}
      else body=JSON.stringify({...fields,...common});
      try{
        const response=await fetch(endpoint,{method:'POST',body,headers:file?undefined:{'Content-Type':'application/json'},credentials:'same-origin',cache:'no-store',redirect:'error',signal:abort.signal});
        let data;try{data=await response.json();}catch(_){throw Object.assign(new Error('The server reply was interrupted. Check saved progress before retrying.'),{status:response.status});}
        if(requestEpoch!==epoch||withdrawn)throw Object.assign(new Error('A newer workspace check replaced this response.'),{name:'AbortError'});
        if(!response.ok||!data?.ok){if([401,403,419].includes(response.status))withdraw();throw Object.assign(new Error(data?.error||'This upload could not complete. Its saved progress is retained.'),{status:response.status,code:data?.code});}
        if(data.protocol!==protocol||data.owner_user_id!==owner||data.workspace?.id!==workspace){withdraw();throw Object.assign(new Error('Your signed-in workspace changed.'),{status:403});}
        return data;
      }finally{requests.delete(abort);signal?.removeEventListener('abort',relay);}
    }
    function validSession(value){return value&&sessionPattern.test(value.session_id||'')&&uuidPattern.test(value.item_id||'')&&uuidPattern.test(value.batch_id||'')&&states.has(value.status)
      &&typeof value.title==='string'&&Number.isSafeInteger(value.album_id)&&Array.isArray(value.assets)&&value.assets.length>=1&&value.assets.length<=2
      &&new Set(value.assets.map(asset=>asset.key)).size===value.assets.length&&value.assets.some(asset=>asset.key==='master')
      &&value.assets.every(asset=>['master','artwork'].includes(asset.key)&&positive(asset.size)&&/^[a-f0-9]{64}$/.test(asset.fingerprint||'')&&positive(asset.chunk_bytes)
        &&Number.isSafeInteger(asset.received_bytes)&&asset.received_bytes>=0&&asset.received_bytes<=asset.size&&Number.isInteger(asset.received_chunks)&&asset.received_chunks>=0
        &&Number.isInteger(asset.total_chunks)&&asset.total_chunks===Math.ceil(asset.size/asset.chunk_bytes)&&asset.received_chunks<=asset.total_chunks&&typeof asset.complete==='boolean');}
    function fromSession(value){return {batch_id:value.batch_id,item_id:value.item_id,title:value.title,album_id:value.album_id,duration_seconds:value.duration_seconds||0,
      assets:value.assets.map(asset=>descriptor(asset,asset.key)),project:value.project?descriptor(value.project):null};}
    function accept(value){
      if(!validSession(value))throw new Error('The saved song response is incomplete. Reload its current status.');
      let item=items.get(value.item_id);
      if(!item){item=makeItem(value.item_id,value.batch_id,value.title,value.album_id);items.set(item.id,item);}
      if(item.sessionId&&item.sessionId!==value.session_id)throw new Error('The server returned a different upload identity. Reload this workspace.');
      item.sessionId=value.session_id;item.session=value;item.title=value.title;item.albumId=value.album_id;item.frozen=fromSession(value);
      if(!item.busy){const total=value.assets.reduce((sum,asset)=>sum+asset.size,0),received=value.assets.reduce((sum,asset)=>sum+asset.received_bytes,0);
        item.percent=value.status==='committed'?100:received/total*85;item.progressText=value.status==='committed'?'Song and listening master saved.':received?`${bytes(received)} of ${bytes(total)} acknowledged by the server.`:'';}
      item.phase=value.status;renderItem(item);save();return item;
    }
    function makeItem(id,batch,title,albumId=0){return {id,batchId:batch,title,albumId,files:{},draftFiles:{},verified:{},frozen:null,session:null,sessionId:null,phase:'draft',message:'',error:false,percent:0,
      projectCheckpoint:null,projectState:null,projectCancelled:false,projectFiles:new Map(),engine:null,abort:null,busy:false,hashing:false,refs:null};}
    function currentDescriptor(item,role){return role==='project'?item.frozen?.project:item.frozen?.assets?.find(asset=>asset.key===role);}
    function availabilityAttention(item){return item.session?.receipt?.availability?.catalog===false||item.session?.receipt?.availability?.master===false||item.projectState?.receipt?.available===false;}
    function statusLabel(item){if(item.busy)return item.phase==='project'?'Importing project':'Working';if(item.error)return 'Needs attention';if(item.session?.status==='committed'){if(item.session.receipt?.availability?.catalog===false)return 'Saved song unavailable';if(item.session.receipt?.availability?.master===false)return 'Song saved · needs review';if(item.projectState?.receipt?.available===false)return 'Song saved · project changed';return item.projectState?.status==='complete'?'Complete':['cancelled','expired'].includes(item.projectState?.status)?`Song saved · project ${item.projectState.status}`:item.frozen?.project&&!item.projectCancelled?'Song saved · project pending':'Song saved';}return {draft:'Ready to prepare',uploading:'Upload saved',paused:'Paused',ready:'Ready to save',cancelled:'Cancelled',expired:'Expired'}[item.session?.status||item.phase]||'Saved progress';}
    function buildItem(item){
      const row=element('article',{class:'mi-item','data-intake-item':item.id});
      const head=element('div',{class:'mi-item-head'}),title=element('h3'),state=element('span',{class:'mi-state'});head.append(title,state);
      const fields=element('div',{class:'mi-fields'}),titleLabel=element('label'),titleInput=element('input',{type:'text',maxlength:'190','data-intake-title':''});titleLabel.append(element('span',{},'Song title'),titleInput);
      const albumLabel=element('label'),album=element('select',{'data-intake-album':''});album.append(element('option',{value:'0'},'Single / unassigned'));
      for(const option of Array.isArray(config.albums)?config.albums:[])if(positive(option.id))album.append(element('option',{value:option.id},String(option.title||'Untitled album')));albumLabel.append(element('span',{},'Album'),album);fields.append(titleLabel,albumLabel);
      titleInput.addEventListener('input',()=>{if(item.frozen)return;item.title=titleInput.value;title.textContent=item.title||'Untitled song';save();});album.addEventListener('change',()=>{if(item.frozen)return;item.albumId=Number(album.value);save();});
      const files=element('div',{class:'mi-files'}),fileRefs={};
      for(const role of ['master','artwork','project']){
        const box=element('div',{class:'mi-file'}),label=element('label'),text=element('span',{},({master:'Listening master',artwork:'Artwork (optional)',project:'REAPER ZIP (optional)'})[role]);
        const picker=element('input',{type:'file',accept:({master:'.mp3,.m4a,.wav,.ogg',artwork:'.jpg,.jpeg,.png,.webp',project:'.zip'})[role],'data-intake-file':role});
        if(item.files[role]&&typeof DataTransfer==='function'){const chosen=new DataTransfer();chosen.items.add(item.files[role]);picker.files=chosen.files;}
        const name=element('p',{class:'mi-file-name'}),detail=element('small');label.append(text,picker);box.append(label,name,detail);
        const remove=button(`Remove ${role==='project'?'REAPER package':'artwork'}`,()=>{delete item.files[role];delete item.draftFiles[role];delete item.verified[role];picker.value='';save();renderItem(item);});
        if(role!=='master')box.append(remove);else remove.hidden=true;
        picker.addEventListener('change',()=>void chooseFile(item,role,picker.files?.[0]));files.append(box);fileRefs[role]={picker,name,detail,remove};
      }
      const progress=element('progress',{class:'mi-progress',max:'100',value:'0','aria-label':'Song upload progress'}),progressText=element('p',{class:'mi-progress-text'}),message=element('p',{class:'mi-status',role:'status','aria-live':'polite'});
      const actions=element('div',{class:'mi-actions'}),start=button('Start song',()=>void runQueue([item]),'primary'),check=button('Check saved status',()=>void checkItem(item)),pause=button('Pause',()=>void pauseCurrent()),cancel=button('Cancel unfinished upload',()=>void cancelItem(item),'danger'),remove=button('Remove from queue',()=>{items.delete(item.id);row.remove();save();renderSummary();});
      start.dataset.intakeResume='';check.dataset.intakeCheck='';cancel.dataset.intakeCancel='';actions.append(start,check,pause,cancel,remove);
      const links=element('div',{class:'mi-actions','data-intake-links':''});
      const projectDetails=element('details'),projectSummary=element('summary',{},'REAPER file progress'),projectFiles=element('ul',{class:'mi-project-files'});projectDetails.append(projectSummary,projectFiles);projectDetails.hidden=true;
      row.append(head,fields,files,progress,progressText,message,actions,links,projectDetails);list.append(row);
      item.refs={row,title,state,titleInput,album,files:fileRefs,progress,progressText,message,start,check,pause,cancel,remove,links,projectDetails,projectSummary,projectFiles};
    }
    function renderItem(item){
      if(withdrawn||!loaded)return;if(!item.refs)buildItem(item);const r=item.refs,session=item.session,committed=session?.status==='committed';
      r.title.textContent=item.title||'Untitled song';r.state.textContent=statusLabel(item);r.row.dataset.state=item.error||availabilityAttention(item)?'error':item.projectState?.status==='complete'?'complete':session?.status||'draft';
      if(document.activeElement!==r.titleInput)r.titleInput.value=item.title;if(document.activeElement!==r.album)r.album.value=String(item.albumId);
      r.titleInput.readOnly=!!item.frozen||item.busy;r.album.disabled=!!item.frozen||item.busy;
      for(const role of ['master','artwork','project']){
        const f=r.files[role],desc=currentDescriptor(item,role),file=item.files[role],draft=item.draftFiles[role],name=desc?.name||file?.name||draft?.name;
        f.name.textContent=name?`${name} · ${bytes(desc?.size||file?.size||draft?.size||0)}`:'No file selected';
        const upload=session?.assets.find(asset=>asset.key===role);
        f.picker.hidden=!!upload?.complete||committed&&role!=='project'||role==='project'&&(['complete','cancelled','expired'].includes(item.projectState?.status)||item.projectCancelled);
        f.detail.textContent=role==='project'&&committed?(item.projectState?.status==='complete'?'Project import complete.':item.projectCancelled?'Optional project cancelled.':desc?'Attached to this exact saved song. Reselect the original ZIP to resume.':'No project package selected.')
          :upload?.complete?'Uploaded and verified by the server.':item.verified[role]?'Original file verified; ready to continue.':desc?`${upload?.received_bytes?bytes(upload.received_bytes)+' of '+bytes(upload.size)+' received. ':''}Reselect the original file to continue from its saved offset.`:role==='master'?'Required listening audio.':'Choose a file for this song, or leave it empty.';
        f.picker.disabled=item.busy||item.hashing||committed&&role!=='project'||role==='project'&&(item.projectState?.status==='complete'||item.projectCancelled)||!!item.frozen&&!desc;
        f.remove.hidden=!!item.frozen||!name||role==='master';f.remove.disabled=item.busy||item.hashing;
      }
      r.progress.value=item.percent;r.progress.hidden=item.percent===0&&!item.busy;r.progressText.textContent=item.progressText||'';
      let message=item.message;
      if(!message&&session?.restart_required)message=session.message||'This upload needs a new item. Cancel it and choose the original files again.';
      if(!message&&session&&!committed)message=['cancelled','expired'].includes(session.status)?`This upload is ${session.status}. Its identity will not create another song.`:`Saved files expire ${date(session.expires_at)}. Reopening never starts an upload.`;
      if(!message&&committed)message=session.receipt?.availability?.catalog===false?'The saved song is currently unavailable. Reopening this receipt will not recreate it.':item.frozen.project&&!item.projectCancelled&&item.projectState?.status!=='complete'?'Song and master saved. The optional REAPER project is still unfinished.':'Song saved as an unpublished draft.';
      if(!item.busy&&item.projectState?.status==='stale')message=item.projectState.availability||'The song or project changed while this package was unfinished. Cancel its staging and review the current REAPER import before starting another.';
      if(!item.busy&&['cancelled','expired'].includes(item.projectState?.status))message=`The optional project upload is ${item.projectState.status}. The saved song remains available. Open Review REAPER import to prepare a new project upload.`;
      if(!item.busy&&item.projectState?.receipt?.available===false)message=item.projectState.receipt.availability||'This project import completed, but the current song or project has changed. Open the current song to review it.';
      if(!item.busy&&committed&&session.receipt?.availability?.master===false)message='This song was saved, but its listening master is currently unavailable. Open Edit song details to review or repair it; this receipt will not create a replacement song.';
      r.message.textContent=message||'';r.message.className='mi-status'+(item.error||availabilityAttention(item)||session?.restart_required||item.projectState?.status==='stale'?' error':committed?' success':'');
      const terminal=['cancelled','expired'].includes(session?.status),projectDone=['complete','cancelled','expired'].includes(item.projectState?.status)||item.projectCancelled;
      r.start.hidden=terminal||committed&&(!item.frozen.project||projectDone);r.start.textContent=committed?'Resume REAPER project':item.frozen?'Resume song upload':'Start song';
      r.start.disabled=running||item.hashing||!!session?.restart_required||committed&&(session.receipt?.availability?.project_import!==true||item.projectState?.can_resume===false);
      r.check.hidden=!item.frozen;r.check.disabled=item.busy||loading;r.pause.hidden=!item.busy;r.cancel.hidden=!item.frozen||terminal||committed&&(!item.frozen.project||projectDone);r.cancel.disabled=item.hashing||loading;
      r.cancel.textContent=committed?'Cancel project upload':'Cancel unfinished upload';r.remove.hidden=!!item.frozen;r.remove.disabled=running||item.hashing;
      r.links.replaceChildren();
      if(committed)for(const [field,label]of [['editor_url','Edit song details'],['studio_url','Open Stem Studio']]){const href=safeUrl(session.receipt?.[field]);if(href)r.links.append(element('a',{href,class:'mi-button'},label));}
      if(committed&&item.frozen.project&&(item.projectCancelled||['stale','cancelled','expired'].includes(item.projectState?.status))){const href=safeUrl(session.receipt?.project_import_url);if(href)r.links.append(element('a',{href,class:'mi-button'},'Review REAPER import'));}
      r.projectDetails.hidden=item.projectFiles.size===0;r.projectSummary.textContent=`REAPER file progress (${item.projectFiles.size})`;
      r.projectFiles.replaceChildren();for(const file of item.projectFiles.values()){const li=element('li'),name=element('span',{},file.name),status=element('strong',{},`${({waiting:'Waiting',uploading:'Uploading',uploaded:'Uploaded',importing:'Saving',complete:'Saved'})[file.status]||file.status}${Number.isFinite(file.percent)?' · '+Math.round(file.percent)+'%':''}`);li.append(name,status);r.projectFiles.append(li);}
      renderSummary();
    }
    function renderSummary(){
      if(withdrawn)return;const all=[...items.values()],batch=all.filter(item=>item.batchId===batchId),saved=all.filter(item=>item.session?.status==='committed').length;
      summary.textContent=`${batch.length} of 30 songs in this batch · ${saved} saved song${saved===1?'':'s'} shown`;
      empty.hidden=items.size>0;masters.disabled=!limits||running||batch.length>=30;newBatch.disabled=running;
      startAll.disabled=!loaded||running||!batch.some(item=>!item.frozen&&!item.session);pauseAll.hidden=!running;more.hidden=nextAfter===null;more.disabled=loading||running;retry.disabled=loading||running;
    }
    async function chooseFile(item,role,file){
      if(!file||!limits||item.busy)return;
      const extensions=formats[role],extension=file.name.split('.').pop().toLowerCase();
      if(!extensions.includes(extension)||file.size<1||file.size>limits[role+'_max_bytes']){delete item.files[role];delete item.verified[role];if(!item.frozen)delete item.draftFiles[role];item.refs.files[role].picker.value='';item.error=true;item.message=`Choose a ${role==='project'?'ZIP':role} file within ${bytes(limits[role+'_max_bytes'])}.`;save();renderItem(item);return;}
      const expected=currentDescriptor(item,role);
      if(item.frozen&&!expected){item.error=true;item.message='This file role was not part of the saved item. Its original associations are fixed.';renderItem(item);return;}
      if(expected){
        item.hashing=true;item.error=false;item.message=`Verifying the original ${role} file…`;renderItem(item);
        try{const fp=await importer.fingerprintFile(file,expected.chunk_bytes);if(file.size!==expected.size||fp!==expected.fingerprint)throw new Error('The selected file does not match the original content. The saved upload is unchanged.');item.files[role]=file;item.verified[role]=true;item.message='Original file verified. Choose Resume when ready.';}
        catch(error){item.error=true;item.message=error.message;delete item.files[role];delete item.verified[role];}
        finally{item.hashing=false;renderItem(item);}
      }else{item.files[role]=file;item.draftFiles[role]={name:file.name,size:file.size};item.error=false;item.message='';save();renderItem(item);}
    }
    masters.addEventListener('change',()=>{
      const files=[...(masters.files||[])],count=[...items.values()].filter(item=>item.batchId===batchId).length;
      if(count+files.length>30){announce('A batch can contain at most 30 songs. No extra files were added.',true);masters.value='';return;}
      for(const file of files){const extension=file.name.split('.').pop().toLowerCase();if(!formats.master.includes(extension)||file.size<1||file.size>limits.master_max_bytes){announce(`Choose supported listening masters up to ${bytes(limits.master_max_bytes)}. No files from this selection were added.`,true);masters.value='';return;}}
      for(const file of files){const item=makeItem(uuid(),batchId,file.name.replace(/\.[^.]+$/,'').slice(0,190));item.files.master=file;item.draftFiles.master={name:file.name,size:file.size};items.set(item.id,item);renderItem(item);}
      masters.value='';save();renderSummary();announce(`${files.length} song${files.length===1?'':'s'} added to the queue. Review each file association before starting.`);
    });
    async function refresh(morePage=false){
      if(loading||running||withdrawn)return;const refreshEpoch=epoch;loading=true;renderSummary();
      const visibleBefore=loaded;
      try{
        const [probe,result]=await Promise.all([api('probe'),api('list',{after:morePage?nextAfter||0:0})]);
        if(!positive(probe.limits?.chunk_bytes)||probe.limits.chunk_bytes<65536||probe.limits.chunk_bytes>8388608||probe.limits.max_batch_items!==30||!Array.isArray(result.items)||result.items.length>25
          ||['master','artwork','project'].some(role=>!positive(probe.limits[role+'_max_bytes'])||!Array.isArray(probe.formats?.[role])||!probe.formats[role].length))throw new Error('Reload the current intake service before uploading.');
        limits=probe.limits;formats=probe.formats;loaded=true;
        const seen=new Set();for(const value of result.items){accept(value);seen.add(value.session_id);}
        if(!morePage)for(const item of items.values())if(item.sessionId&&!seen.has(item.sessionId))try{accept((await api('read',{session_id:item.sessionId})).session);}catch(error){if(error.status!==404)throw error;item.error=true;item.message='This saved upload is currently unavailable. It will not be recreated automatically.';}
        nextAfter=result.pagination?.has_more?result.pagination.next_after:null;
        const projects=[...items.values()].filter(item=>item.session?.status==='committed'&&item.frozen?.project&&!item.projectCancelled);
        // Recovery reads the separate project receipt as well as the catalog
        // receipt. A lost final project reply must not leave a completed song
        // looking unfinished. These readers never initialize or resume work.
        let projectIndex=0;
        await Promise.all(Array.from({length:Math.min(4,projects.length)},async()=>{
          while(projectIndex<projects.length&&!withdrawn&&refreshEpoch===epoch){
            const item=projects[projectIndex++];
            try{await checkProject(item);item.error=false;item.message='';}
            catch(error){if(refreshEpoch===epoch&&!withdrawn&&error.name!=='AbortError'){item.error=true;item.message=error.message;}}
          }
        }));
        if(withdrawn||refreshEpoch!==epoch)return;
        for(const item of items.values())renderItem(item);
        privateArea.hidden=false;announce('Saved progress checked. Uploads continue only when you choose Start or Resume.');
      }catch(error){if(refreshEpoch===epoch&&!withdrawn&&error.name!=='AbortError'){announce(error.message,true);if(!visibleBefore)privateArea.hidden=true;}}
      finally{if(refreshEpoch===epoch){loading=false;renderSummary();}}
    }
    async function checkItem(item){
      if(item.busy||withdrawn)return;
      try{
        item.error=false;item.message='Checking saved progress…';renderItem(item);
        if(item.sessionId)accept((await api('read',{session_id:item.sessionId})).session);
        else{let after=0,found=false;do{const data=await api('list',{batch_id:item.batchId,after});for(const value of data.items)if(value.item_id===item.id){accept(value);found=true;}after=data.pagination?.has_more?data.pagination.next_after:0;}while(after&&!found);if(!found)item.message='No acknowledged server upload was found. Resume will retry the same frozen song identity.';}
        if(item.session?.status==='committed'&&item.frozen.project)await checkProject(item);
        if(!item.message.startsWith('No acknowledged'))item.message='Saved progress checked. Choose Resume to continue.';
      }catch(error){if(!withdrawn){item.error=true;item.message=error.message;}}finally{renderItem(item);}
    }
    async function freeze(item){
      if(item.frozen)return;
      if(!item.title.trim())throw new Error('Enter a song title before starting.');
      if(!item.files.master)throw new Error('Choose this song’s listening master first.');
      for(const role of ['artwork','project'])if(item.draftFiles[role]&&!item.files[role])throw new Error(`Reselect the intended ${role==='project'?'REAPER package':role}, or remove that optional association before starting.`);
      item.title=item.title.trim();const assets=[];let project=null;
      for(const role of ['master','artwork','project']){
        const file=item.files[role];if(!file)continue;
        item.progressText=`Verifying ${role==='project'?'REAPER package':role} · ${file.name}`;item.percent=1;renderItem(item);
        const fp=await importer.fingerprintFile(file,limits.chunk_bytes,{signal:item.abort.signal,onProgress:(done,total)=>{item.percent=done/total*9;renderItem(item);}});
        const value={name:file.name,size:file.size,fingerprint:fp,chunk_bytes:limits.chunk_bytes};item.verified[role]=true;
        if(role==='project')project=value;else assets.push({key:role,...value});
      }
      item.frozen={batch_id:item.batchId,item_id:item.id,title:item.title,album_id:item.albumId,duration_seconds:0,assets,project};save();
    }
    async function ensureSession(item,detached=false){if(item.sessionId)return;accept((await api('start',item.frozen,null,detached?null:item.abort?.signal)).session);}
    async function uploadSong(item){
      await freeze(item);await ensureSession(item);
      accept((await api('read',{session_id:item.sessionId},null,item.abort.signal)).session);
      if(item.session.status==='committed')return;
      if(item.session.restart_required)throw new Error(item.session.message||'Cancel this saved item and start again with the original files.');
      if(['cancelled','expired'].includes(item.session.status))throw new Error(`This upload is ${item.session.status}; its identity cannot create another song.`);
      if(item.session.status==='paused')accept((await api('resume',{session_id:item.sessionId},null,item.abort.signal)).session);
      for(const asset of item.session.assets){
        if(asset.complete)continue;
        const file=item.files[asset.key];if(!file)throw new Error(`Reselect the original ${asset.key} file before resuming.`);
        if(!item.verified[asset.key]){const fp=await importer.fingerprintFile(file,asset.chunk_bytes,{signal:item.abort.signal});if(file.size!==asset.size||fp!==asset.fingerprint)throw new Error(`The selected ${asset.key} is not the original file.`);item.verified[asset.key]=true;}
        for(let index=asset.received_chunks;index<asset.total_chunks;index++){
          const start=index*asset.chunk_bytes,end=Math.min(asset.size,start+asset.chunk_bytes);
          item.progressText=`Uploading ${asset.key} · ${asset.name}`;renderItem(item);
          accept((await api('chunk',{session_id:item.sessionId,asset_key:asset.key,chunk_index:index},file.slice(start,end),item.abort.signal)).session);
          const ack=item.session.assets.find(value=>value.key===asset.key);if(ack.received_chunks<index+1)throw new Error('The server did not confirm the next file offset.');
          const size=item.session.assets.reduce((sum,value)=>sum+value.size,0),done=item.session.assets.reduce((sum,value)=>sum+value.received_bytes,0);item.percent=10+done/size*75;renderItem(item);
        }
      }
      if(!item.session.can_commit)throw new Error('The server has not verified every file yet. Check saved progress.');
      item.progressText='Saving the verified song and listening master…';item.percent=90;renderItem(item);
      accept((await api('commit',{session_id:item.sessionId},null,item.abort.signal)).session);
      if(item.session.status!=='committed'||!item.session.receipt)throw new Error('The song save was not acknowledged. Check the existing upload before retrying.');
      item.percent=100;item.progressText='Listening master and song saved.';save();renderItem(item);
    }
    function projectEngine(item){
      if(item.engine)return item.engine;const receipt=item.session?.receipt;
      if(!positive(receipt?.production_track_id)||receipt.availability?.project_import!==true)throw new Error('This saved song is not currently available for project import.');
      const checkpoint=item.projectCheckpoint;
      if(checkpoint&&checkpoint.track_id!==receipt.production_track_id)throw new Error('The saved project target changed. Open the current song to review it.');
      item.engine=importer.create({endpoint:stemEndpoint.href,ownerUserId:owner,workspaceId:workspace,trackId:receipt.production_track_id,csrf:config.csrf_token,
        checkpoint,chunkBytes:limits.chunk_bytes,maxBytes:limits.project_max_bytes,requireProject:true,reviewBeforeSave:true,musicLibrary:true,hasExisting:false,
        zipDescriptor:item.frozen.project,intakeSessionId:item.sessionId},{
        onCheckpoint:value=>{item.projectCheckpoint=value;save();},onUnavailable:withdraw,
        onState:value=>{item.projectState=value;
          for(const file of value.files||[]){const desc=value.manifest.files[file.index];item.projectFiles.set(`stem-${file.index}`,{key:`stem-${file.index}`,name:desc.name,status:value.status==='complete'?'complete':file.complete?'uploaded':'uploading',percent:file.written/desc.size*100});}
          if(value.manifest.rpp)item.projectFiles.set('rpp',{key:'rpp',name:value.manifest.rpp.name,status:value.status==='complete'?'complete':value.rpp.complete?'uploaded':'uploading',percent:value.rpp.written/value.manifest.rpp.size*100});
          renderItem(item);},
        onFiles:values=>{for(const value of values)item.projectFiles.set(value.key,{...value,status:'waiting',percent:0});renderItem(item);},
        onFile:value=>{item.projectFiles.set(value.key,{...item.projectFiles.get(value.key),...value});renderItem(item);},
        onProgress:({percent,message})=>{item.percent=percent;item.progressText=message;renderItem(item);},
        onReview:open=>{item.message=open?'Review the REAPER project and stem mapping, then choose Save Import.':'Continuing the reviewed project import…';renderItem(item);},
        onComplete:()=>{item.message='Song, listening master and REAPER project saved.';item.percent=100;save();renderItem(item);}
      });return item.engine;
    }
    async function checkProject(item){
      if(item.projectCancelled)return;
      let engine=projectEngine(item);
      if(item.projectCheckpoint?.session_id){try{item.projectState=await engine.read(item.projectCheckpoint.session_id);return;}catch(error){if(error.status!==404)throw error;}}
      let after=0,found=[];
      do{const data=await engine.list(after);found.push(...data.items.filter(value=>value.manifest?.intake_session_id===item.sessionId));after=data.pagination?.has_more?data.pagination.next_after:0;}while(after);
      const value=found.filter(value=>value.status==='complete').sort((a,b)=>b.sequence-a.sequence)[0]||found.sort((a,b)=>b.sequence-a.sequence)[0];
      if(value){item.projectCheckpoint={version:1,owner_user_id:owner,workspace_id:workspace,track_id:item.session.receipt.production_track_id,session_id:value.session_id,manifest:value.manifest};item.engine=null;engine=projectEngine(item);item.projectState=await engine.read(value.session_id);save();}
    }
    async function runQueue(selected){
      if(running||withdrawn||!loaded)return;const runEpoch=epoch;running=true;pauseRequested=false;renderSummary();
      try{for(const item of selected){
        if(pauseRequested||withdrawn||runEpoch!==epoch)break;current=item;item.busy=true;item.error=false;item.message='';item.abort=new AbortController();const operationAbort=item.abort;renderItem(item);
        try{
          await uploadSong(item);
          if(item.frozen.project&&!item.projectCancelled){item.phase='project';await checkProject(item);if(item.projectState?.status!=='complete'){
            if(!item.files.project)throw new Error('The song is saved. Reselect its original REAPER ZIP and choose Resume REAPER project.');
            await projectEngine(item).importPackage(item.files.project);
          }}
          item.message=item.projectState?.receipt?.available===false?(item.projectState.receipt.availability||'This import completed, but the current project has changed. Open the song to review it.')
            :item.frozen.project&&!item.projectCancelled?'Song, master and REAPER project saved.':'Song and listening master saved as an unpublished draft.';item.percent=100;
        }catch(error){if(withdrawn||runEpoch!==epoch)break;if(error.name==='AbortError'){item.message='Upload stopped. Check saved progress before resuming.';}
          else if(error.cancelled){item.projectCancelled=true;item.message='Optional REAPER import cancelled. The saved song and master remain available.';}
          else{item.error=true;item.message=error.message;}}
        finally{if(runEpoch===epoch&&item.abort===operationAbort){item.busy=false;item.abort=null;renderItem(item);save();}}
      }}finally{if(runEpoch===epoch){running=false;current=null;for(const item of items.values())renderItem(item);renderSummary();if(!withdrawn)announce(pauseRequested?'Queue paused. Saved items remain available; Resume is always explicit.':'Queue finished checking the selected songs. Review each result and its next action.');}}
    }
    async function pauseCurrent(){
      pauseRequested=true;const item=current;if(!item)return;
      try{
        if(item.phase==='project'&&item.engine){item.projectState=await item.engine.pause();item.message=item.projectState?.status==='complete'?'The project completed before the pause.':'Project paused. Files are retained until '+date(item.projectState?.expires_at)+'.';}
        else{item.abort?.abort();if(item.frozen){await ensureSession(item,true);accept((await api('pause',{session_id:item.sessionId})).session);item.message=item.session.status==='committed'?'The song completed before the pause.':'Upload paused. Saved files remain until '+date(item.session.expires_at)+'.';}else{item.phase='paused';item.message='Preparation paused before creating a server upload.';}}
      }catch(error){if(!withdrawn){item.error=true;item.message='Pause was not confirmed. Check saved status. '+error.message;}}
      finally{renderItem(item);save();}
    }
    async function cancelItem(item){
      if(item.hashing||withdrawn)return;if(item===current)pauseRequested=true;
      try{
        item.error=false;
        if(item.session?.status==='committed'){
          await checkProject(item);
          if(item.engine&&item.projectCheckpoint?.session_id){const value=await item.engine.cancel();item.projectState=value;if(value?.status==='complete'){item.message='The project already completed and remains saved.';renderItem(item);return;}}
          item.projectCancelled=true;item.message='Optional project upload cancelled. The saved song and master remain available.';
        }else{item.abort?.abort();await ensureSession(item,true);accept((await api('cancel',{session_id:item.sessionId})).session);item.message=item.session.status==='committed'?'The song already completed and remains saved.':'Unfinished staging cancelled. No song was created by cancellation.';}
      }catch(error){if(!withdrawn){item.error=true;item.message='Cancellation was not confirmed. Check saved status before retrying. '+error.message;}}
      finally{renderItem(item);save();}
    }
    document.addEventListener('visibilitychange',()=>{if(document.hidden){halt();privateArea.hidden=true;loaded=false;loading=false;}else if(!withdrawn){running=false;for(const item of items.values())item.busy=false;void refresh();}});
    window.addEventListener('pagehide',halt);
    restore();void refresh();
    return Object.freeze({refresh,checkItem,stop:halt});
  }
  window.VP3MusicIntakeV1=Object.freeze({mount});
  const boot=()=>document.querySelectorAll('[data-music-intake]').forEach(mount);
  if(document.readyState==='loading')document.addEventListener('DOMContentLoaded',boot);else boot();
})();
