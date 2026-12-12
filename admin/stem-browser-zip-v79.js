(() => {
  const BUILD = 'v79';
  const decoder = new TextDecoder('utf-8');
  const RECOVERY_PROTOCOL = 'vp3_stem_recovery_v1';
  const hex = bytes => [...new Uint8Array(bytes)].map(value => value.toString(16).padStart(2, '0')).join('');
  const stopped = signal => { if (signal?.aborted) { const error = new Error('Upload paused.'); error.name = 'AbortError'; throw error; } };

  async function fingerprintFile(file, chunkBytes, options = {}) {
    if (!file || !Number.isSafeInteger(file.size) || file.size < 1 || !Number.isInteger(chunkBytes) || chunkBytes < 65536 || chunkBytes > 8388608) {
      throw new Error('Choose a nonempty file with the current safe upload chunk size.');
    }
    const hashes = [];
    for (let start = 0; start < file.size; start += chunkBytes) {
      stopped(options.signal);
      const part = await file.slice(start, Math.min(file.size, start + chunkBytes)).arrayBuffer();
      hashes.push(hex(await crypto.subtle.digest('SHA-256', part)));
      stopped(options.signal);
      options.onProgress?.(Math.min(file.size, start + chunkBytes), file.size);
    }
    stopped(options.signal);
    const input = new TextEncoder().encode(`vp3-file-v1\n${file.size}\n${chunkBytes}\n${hashes.join('\n')}`);
    return hex(await crypto.subtle.digest('SHA-256', input));
  }

  function createStemPackageImporter(config, hooks = {}) {
    const owner = Number(config.ownerUserId), workspace = Number(config.workspaceId), track = Number(config.trackId);
    if (![owner, workspace, track].every(value => Number.isSafeInteger(value) && value > 0)) throw new Error('Choose the exact signed-in workspace and song before importing.');
    const endpoint = new URL(config.endpoint, window.location.href);
    if (endpoint.origin !== window.location.origin) throw new Error('The project importer must use this site.');
    const saved = config.checkpoint || {};
    if (saved.owner_user_id && (saved.owner_user_id !== owner || saved.workspace_id !== workspace || saved.track_id !== track)) throw new Error('This saved project belongs to a different account or song.');
    let sessionId = /^[a-f0-9]{32}$/.test(saved.session_id || config.sessionId || '') ? (saved.session_id || config.sessionId) : '';
    let localIdentity = !!config.checkpoint;
    let manifest = saved.manifest || null, pendingReview = saved.pending_review || null, pendingControl = saved.pending_control || null, initialIntent=saved.initial_intent || null;
    let recovery = null, controller = null, running = false, unavailable = false, epoch = 0;
    const clone = value => value == null ? value : JSON.parse(JSON.stringify(value));
    const checkpoint = () => ({version:1,owner_user_id:owner,workspace_id:workspace,track_id:track,session_id:sessionId,
      manifest:clone(manifest),pending_review:clone(pendingReview),pending_control:clone(pendingControl),initial_intent:clone(initialIntent)});
    const persist = () => hooks.onCheckpoint?.(checkpoint());
    const progress = (percent, message) => hooks.onProgress?.({percent:Math.max(0,Math.min(100,percent)),message});
    const fail = (message, status = 0, code = '') => Object.assign(new Error(message), {status,code});
    function acceptScope(data) {
      if (data.recovery_protocol !== RECOVERY_PROTOCOL || data.owner_user_id !== owner || data.workspace_id !== workspace || data.track_id !== track) {
        unavailable = true; controller?.abort(); hooks.onUnavailable?.();
        throw fail('Your account or song access changed. Reload this page before continuing.', 403, 'scope_changed');
      }
      if (data.recovery) {
        const next = data.recovery;
        if (next.owner_user_id !== owner || next.workspace_id !== workspace || next.track_id !== track || next.session_id !== sessionId) {
          unavailable = true; controller?.abort(); hooks.onUnavailable?.();
          throw fail('The saved import no longer matches this song.',403,'scope_changed');
        }
        recovery = next; manifest = next.manifest;
        if (next.review_approved) pendingReview = null;
        persist(); hooks.onState?.(clone(next));
      }
      return data;
    }
    async function request(action, fields = {}, options = {}) {
      if (unavailable) throw fail('Reload your signed-in song before continuing.',403,'scope_changed');
      const requestEpoch=epoch;
      const form = new FormData();
      for (const [key,value] of Object.entries(fields)) form.append(key, value instanceof Blob ? value : String(value));
      for (const [key,value] of Object.entries({recovery_protocol:RECOVERY_PROTOCOL,csrf_token:config.csrf,
        workspace_id:workspace,track_id:track,upload_id:sessionId || '0'.repeat(32),action})) form.set(key,String(value));
      if (!['probe','status','list'].includes(action)) form.set('operation_key',options.key || action);
      const response = await fetch(endpoint, {method:'POST',body:form,credentials:'same-origin',cache:'no-store',redirect:'error',
        signal:options.detached || ['status','list'].includes(action) ? undefined : controller?.signal});
      let data;
      try { data = await response.json(); } catch (_) { throw fail('The server response was interrupted. Check saved progress before retrying.',response.status); }
      if(requestEpoch!==epoch)throw Object.assign(new Error('A newer import state is being checked.'),{name:'AbortError'});
      if (!response.ok || !data?.ok) {
        if ([401,403,419].includes(response.status)) { unavailable = true; controller?.abort(); hooks.onUnavailable?.(); }
        throw fail(data?.error || 'The project import could not complete. Its saved progress is retained.',response.status,data?.code || '');
      }
      if (unavailable) throw fail('Your song access changed. Reload before continuing.',403,'scope_changed');
      return acceptScope(data);
    }
    async function read(id = sessionId) {
      if (!/^[a-f0-9]{32}$/.test(id || '')) throw new Error('Choose the exact saved project import.');
      sessionId = id;
      return (await request('status')).recovery;
    }
    async function list(after = 0) {
      const data = await request('list',{after});
      if (!Array.isArray(data.items) || data.items.length > 25 || data.items.some(item => item.owner_user_id !== owner || item.workspace_id !== workspace || item.track_id !== track)) {
        unavailable = true; hooks.onUnavailable?.(); throw fail('The saved project list belongs to a different song.',403,'scope_changed');
      }
      return data;
    }
    async function control(action) {
      if (action !== 'resume') controller?.abort();
      if (!sessionId) return null;
      if (!pendingControl || pendingControl.action !== action) pendingControl = {action,key:`${action}:${randomId()}`};
      persist();
      const data = await request(action,{}, {detached:true,key:pendingControl.key});
      pendingControl = null; persist();
      return data.recovery;
    }
    async function describe(file, chunkBytes, name, label) {
      const fingerprint = await fingerprintFile(file,chunkBytes,{signal:controller.signal,
        onProgress:(done,total)=>progress(3 + done / total * 5,`Verifying ${label} · ${Math.round(done / total * 100)}%`)});
      return {name,size:file.size,fingerprint,chunk_bytes:chunkBytes};
    }
    function sameFile(a,b) { return a && b && a.size === b.size && a.fingerprint === b.fingerprint && a.chunk_bytes === b.chunk_bytes; }
    async function sendFile(blob, descriptor, index) {
      const rpp = index === 'rpp', total = Math.ceil(descriptor.size / descriptor.chunk_bytes);
      const state = rpp ? recovery.rpp : recovery.files.find(item => item.index === index);
      if (!state || !Number.isInteger(state.next_chunk) || state.next_chunk < 0 || state.next_chunk > total) throw new Error('The saved file offset is unavailable. Check this import again.');
      const key = rpp ? 'rpp' : `stem-${index}`;
      if (state.complete) { hooks.onFile?.({key,name:descriptor.name,status:'uploaded',percent:100}); return; }
      for (let part = state.next_chunk; part < total; part++) {
        stopped(controller.signal);
        const start = part * descriptor.chunk_bytes, end = Math.min(descriptor.size,start + descriptor.chunk_bytes);
        const fields = {chunk_index:part,total_chunks:total,chunk_bytes:descriptor.chunk_bytes,chunk:blob.slice(start,end)};
        if (!rpp) fields.file_index = index;
        hooks.onFile?.({key,name:descriptor.name,status:'uploading',percent:Math.round(start / descriptor.size * 100)});
        const action = rpp ? 'rpp_chunk' : 'file_chunk';
        await request(action,fields,{key:`${action}:${rpp?'rpp':index}:${part}`});
        const ack = rpp ? recovery.rpp : recovery.files.find(item => item.index === index);
        if (ack.next_chunk < part + 1 || (part === total - 1 && !ack.complete)) throw new Error(`The server did not confirm the next part of ${descriptor.name}.`);
        hooks.onFile?.({key,name:descriptor.name,status:ack.complete?'uploaded':'uploading',percent:Math.round(end / descriptor.size * 100)});
        const all = [...recovery.files,recovery.rpp], written = all.reduce((sum,item)=>sum+Number(item.written || 0),0);
        const totalBytes = manifest.files.reduce((sum,item)=>sum+item.size,manifest.rpp?.size || 0);
        progress(18 + written / totalBytes * 68,`Uploading ${descriptor.name}`);
      }
    }
    async function importPackage(file) {
      if (running) throw new Error('This project import is already running.');
      if (!file || !/\.zip$/i.test(file.name || '')) throw new Error('Reselect the original REAPER ZIP file.');
      running = true; controller = new AbortController();
      try {
        const helper = window.STONEFELLOW_STEM_IMPORT_META;
        if (!helper) throw new Error('Reload the REAPER metadata review before importing.');
        progress(1,'Checking this song and the upload limits…');
        const probe = await request('probe');
        const safeChunk = Math.min(Number(config.chunkBytes) || 8388608,Number(probe.max_chunk_bytes) || 0);
        const maxBytes = Math.min(Number(config.maxBytes) || Infinity,Number(probe.max_package_bytes) || Infinity);
        if (safeChunk < 65536 || !Number.isFinite(maxBytes)) throw new Error('The hosting limits do not currently allow a safe project upload.');
        if (file.size > maxBytes) throw new Error('This ZIP exceeds the current project-size limit.');
        if (sessionId) {
          try { await read(); } catch (error) { if (error.status !== 404 || !localIdentity) throw error; }
          if (recovery?.status === 'complete') {progress(100,'REAPER project already saved.');hooks.onComplete?.(clone(recovery.receipt));return recovery.receipt;}
          if(pendingControl){
            // An explicit Resume first settles the earlier uncertain control.
            // A delayed replay then returns its receipt instead of pausing or
            // cancelling a later stage after this Resume has already begun.
            await request(pendingControl.action,{}, {detached:true,key:pendingControl.key});
            pendingControl=null;persist();
          }
          if (recovery && !recovery.can_resume) throw new Error(recovery.availability || (recovery.conflict ? 'The song or project changed. Cancel this saved staging and review the current project.' : 'This saved import can no longer resume.'));
        } else {
          sessionId = randomId(); localIdentity = true; persist();
        }
        const expectedZip = manifest?.zip || config.zipDescriptor || null;
        const zipChunk = expectedZip?.chunk_bytes || safeChunk;
        if (zipChunk > safeChunk) throw new Error('The hosting limit decreased. This saved package cannot resume with a different chunk size.');
        const zip = await describe(file,zipChunk,expectedZip?.name || file.name,'REAPER package');
        if (expectedZip && !sameFile(zip,expectedZip)) throw new Error('This is not the original REAPER package. Reselect the file with the saved content.');
        const entries = await listZip(file), chosen = chooseFiles(entries);
        if (config.musicLibrary && chosen.format!=='MP3') throw new Error('This REAPER package must contain the exported MP3 stems alongside the .rpp project.');
        if (config.requireProject && !chosen.rpp) throw new Error('This ZIP has no REAPER .rpp project.');
        if (config.requireProject && entries.filter(entry=>/\.rpp$/i.test(entry.name)).length>1) throw new Error('Choose one REAPER project and its exported stems.');
        if (chosen.audio.reduce((sum,entry)=>sum+entry.size,chosen.rpp?.size || 0)>maxBytes) throw new Error('The expanded project exceeds the configured size limit.');
        const names = chosen.audio.map(entry=>baseName(entry.name).toLowerCase());
        if (new Set(names).size !== names.length) throw new Error('Two stems have the same file name. Rename them before importing.');
        hooks.onFiles?.([...(chosen.rpp?[{key:'rpp',name:baseName(chosen.rpp.name),kind:'project'}]:[]),...chosen.audio.map((entry,index)=>({key:`stem-${index}`,name:baseName(entry.name),kind:'stem'}))]);
        const rppBlob = chosen.rpp ? await extractEntry(file,chosen.rpp,'text/plain',Math.min(maxBytes,67108864),controller.signal) : null;
        const rppName = chosen.rpp ? baseName(chosen.rpp.name).replace(/\.rpp-bak$/i,'.rpp') : '';
        const rppMeta = rppBlob ? helper.parseRppText(await rppBlob.text(),rppName) : null;
        if (!manifest) {
          const files = [];
          for (let index=0;index<chosen.audio.length;index++) {
            stopped(controller.signal);
            const entry=chosen.audio[index], blob=await extractEntry(file,entry,'application/octet-stream',maxBytes,controller.signal);
            files.push(await describe(blob,safeChunk,baseName(entry.name),baseName(entry.name)));
          }
          const rpp = rppBlob ? await describe(rppBlob,safeChunk,rppName,rppName) : null;
          manifest={zip,files,rpp,requires_rpp:!!config.requireProject,intake_session_id:config.intakeSessionId || ''};persist();
        } else {
          if (manifest.files.length!==chosen.audio.length || manifest.files.some((item,index)=>item.name!==baseName(chosen.audio[index].name)||item.size!==chosen.audio[index].size)
            || !!manifest.rpp !== !!rppBlob || (rppBlob && manifest.rpp.size!==rppBlob.size)) throw new Error('The package files no longer match the original import.');
          if ([...manifest.files,...(manifest.rpp?[manifest.rpp]:[])].some(item=>item.chunk_bytes>safeChunk)) throw new Error('The current hosting limit is smaller than this saved upload. Cancel it and start a new import.');
        }
        if (!recovery) {
          if(!initialIntent){
            if(!/^[a-f0-9]{64}$/.test(probe.target_revision || '')||typeof probe.has_existing_project!=='boolean')throw new Error('Reload the current project importer before saving.');
            if(probe.has_existing_project && !(await (hooks.confirmReplace || window.confirm)('Replace the current stem package with this REAPER ZIP?')))return null;
            initialIntent={target_revision:probe.target_revision,replace_existing:probe.has_existing_project};persist();
          }
          const fields={zip_json:JSON.stringify(manifest.zip),files_json:JSON.stringify(manifest.files.map(item=>({...item,duration:0}))),
            has_rpp:manifest.rpp?'1':'0',require_rpp:manifest.requires_rpp?'1':'0',rpp_size:manifest.rpp?.size || 0,rpp_name:manifest.rpp?.name || '',
            target_revision:initialIntent.target_revision,replace_existing:initialIntent.replace_existing?'1':'0'};
          if (manifest.rpp) {fields.rpp_fingerprint=manifest.rpp.fingerprint;fields.rpp_chunk_bytes=manifest.rpp.chunk_bytes;}
          if (manifest.intake_session_id) fields.intake_session_id=manifest.intake_session_id;
          try{await request('init',fields);}catch(error){if(error.status===409){initialIntent=null;persist();}throw error;}
        }
        if (recovery.status==='paused') await control('resume');
        if (['uploading','uploaded','metadata'].includes(recovery.stage)) {
          if (rppBlob) await sendFile(rppBlob,manifest.rpp,'rpp');
          const meta = {};if(rppMeta)meta.rpp_meta_json=JSON.stringify(rppMeta);
          await request('meta',meta);
          for (let index=0;index<chosen.audio.length;index++) {
            if (recovery.files.find(item=>item.index===index)?.complete) {hooks.onFile?.({key:`stem-${index}`,name:manifest.files[index].name,status:'uploaded',percent:100});continue;}
            const entry=chosen.audio[index],blob=await extractEntry(file,entry,/\.mp3$/i.test(entry.name)?'audio/mpeg':'audio/wav',maxBytes,controller.signal);
            await sendFile(blob,manifest.files[index],index);
          }
          progress(88,'Preparing the REAPER metadata review…');
          const prepared=await request('review_prepare');
          if (!pendingReview) {
            const key=name=>baseName(name).toLowerCase().replace(/\.(?:mp3|wav)$/i,'');
            const available=new Set(chosen.audio.map(entry=>key(entry.name)));
            const missing=Object.keys(rppMeta?.file_map || {}).filter(name=>!available.has(key(name)));
            hooks.onReview?.(true);
            let reviewed;
            try { reviewed=await helper.review(prepared.review || recovery.review || {},{beforeSave:true,projectOnly:true,signal:controller.signal,warning:missing.length?'RPP media references without a matching selected stem: '+missing.slice(0,12).join(', ')+'. Review the exported stems before saving.':''}); }
            finally {hooks.onReview?.(false);}
            stopped(controller.signal);
            if (!reviewed) {await control('abort');throw Object.assign(new Error('Project import cancelled before saving. The song and its current project are unchanged.'),{cancelled:true});}
            pendingReview={key:`review:${randomId()}`,value:reviewed};persist();
          }
          await request('review',{review_json:JSON.stringify(pendingReview.value)},{key:pendingReview.key});
          pendingReview=null;persist();
        }
        hooks.onImporting?.();
        const stages=['reviewed','save_open','save_rpp','save_db','rows','complete'];
        if (!stages.includes(recovery.stage) || recovery.review_approved!==true) throw new Error('Review the parsed project before saving its stems.');
        if (recovery.stage==='reviewed') {progress(92,'Opening the reviewed project save…');await request('save_open');}
        if (recovery.stage==='save_open') {progress(93,'Saving the REAPER file…');await request('save_rpp');}
        if (recovery.stage==='save_rpp') {progress(94,'Preparing the saved project…');await request('save_db');}
        while (recovery.next_index<manifest.files.length) {
          const index=recovery.next_index;
          progress(95+index/manifest.files.length*4,`Saving stem ${index+1} of ${manifest.files.length} · ${manifest.files[index].name}`);
          if (recovery.pending_index!==index) await request('row_add',{file_index:index},{key:`row_add:${index}`});
          await request('file_place',{file_index:index},{key:`file_place:${index}`});
          if (recovery.next_index!==index+1) throw new Error('The server did not confirm the saved stem position.');
          hooks.onFile?.({key:`stem-${index}`,name:manifest.files[index].name,status:'complete',percent:100});
        }
        const done=await request('save_finish');
        if (recovery.status!=='complete' || !recovery.receipt) throw new Error('The saved project acknowledgement is incomplete. Check its saved status.');
        hooks.onFile?.({key:'rpp',name:manifest.rpp?.name || '',status:'complete',percent:100});
        progress(100,'REAPER project saved.');hooks.onComplete?.(clone(recovery.receipt));
        return recovery.receipt || done;
      } finally {running=false;}
    }
    return Object.freeze({importPackage,read,list,pause:()=>control('pause'),resume:importPackage,cancel:()=>control('abort'),
      stop:()=>{epoch++;controller?.abort();},checkpoint,getState:()=>clone(recovery),isRunning:()=>running});
  }

  function mountStemRecoveryAdapter(config) {
    const storageKey=`vp3.stem-import.v1:${config.ownerUserId}:${config.workspaceId}:${config.trackId}`;
    let saved=null;
    try {saved=JSON.parse(localStorage.getItem(storageKey) || 'null');} catch (_) {}
    let engine, current=null, active=false, removed=false, nextAfter=null, pendingControl=false, hasExisting=!!config.hasExisting;
    const sessions=new Map();
    const panel=document.createElement('section');panel.className='project-method';panel.dataset.stemRecovery='';
    const heading=document.createElement('h3');heading.textContent='Saved project uploads';
    const intro=document.createElement('p');intro.textContent='Reopening checks saved progress. Reselect the original ZIP and choose Resume to continue. Paused files are kept until their expiry; cancelling removes only unfinished staging.';
    const select=document.createElement('select');select.setAttribute('aria-label','Saved project upload');select.className='project-recovery-select';
    const note=document.createElement('p');note.setAttribute('role','status');note.setAttribute('aria-live','polite');
    const actions=document.createElement('div');actions.className='project-actions';
    const check=document.createElement('button');check.type='button';check.className='project-btn';check.textContent='Check saved progress';
    const more=document.createElement('button');more.type='button';more.className='project-btn';more.textContent='More saved uploads';more.hidden=true;
    const fresh=document.createElement('button');fresh.type='button';fresh.className='project-btn';fresh.textContent='Start a new import';fresh.hidden=true;
    const pause=document.createElement('button');pause.type='button';pause.className='project-btn';pause.textContent='Pause upload';pause.hidden=true;button.parentElement.append(pause);
    actions.append(check,more,fresh);panel.append(heading,intro,select,note,actions);status.parentElement.append(panel);
    const safeUrl=value=>{try{const url=new URL(value,window.location.href);return url.origin===window.location.origin&&['http:','https:'].includes(url.protocol)?url.href:'';}catch(_){return '';}};
    const say=(message,error=false)=>{status.textContent=message;status.classList.toggle('error',error);};
    function withdraw() {
      if(removed)return;removed=true;engine?.stop();saved=null;current=null;sessions.clear();
      try{localStorage.removeItem(storageKey);}catch(_){}
      input.value='';musicUI?.failed('Song access changed. Reload your signed-in workspace.');musicUI?.close();
      const wrap=document.querySelector('.project-wrap');
      if(wrap){const message=document.createElement('p');message.textContent='This song is no longer available with your current access. Reload your signed-in workspace.';const reload=document.createElement('button');reload.className='project-btn';reload.textContent='Reload';reload.addEventListener('click',()=>window.location.reload());wrap.replaceChildren(message,reload);}
    }
    function save(value) {saved=value;try{localStorage.setItem(storageKey,JSON.stringify(value));}catch(_){note.textContent='Browser recovery storage is unavailable. Saved server uploads remain listed for this song.';}}
    function make(checkpoint=null,sessionId='') {
      engine=createStemPackageImporter({...config,hasExisting,checkpoint,sessionId},{onCheckpoint:save,onUnavailable:withdraw,
        onState:value=>{current=value;if(value.status==='complete')hasExisting=true;sessions.set(value.session_id,value);render();},onFiles:files=>musicUI?.setFiles(files),
        onProgress:({percent,message})=>{if(musicUI){progress.hidden=true;musicUI.phase(message,percent);}else{progress.hidden=false;bar.style.width=percent+'%';progressText.textContent=message;}},
        onFile:row=>musicUI?.file(row.key,row.status,row.percent),onReview:open=>open?musicUI?.pause():musicUI?.resume(),onImporting:()=>musicUI?.importing(),
        onComplete:receipt=>musicUI?.finish({stemCount:receipt.stem_count,url:receipt.available===false?'':safeUrl(config.successUrl || receipt.studio_url)})});
      return engine;
    }
    const date=value=>{const parsed=new Date(value);return Number.isNaN(parsed.valueOf())?'the displayed server expiry':parsed.toLocaleString();};
    function render() {
      if(removed)return;
      select.replaceChildren();
      const empty=document.createElement('option');empty.value='';empty.textContent='Choose a saved upload';select.append(empty);
      for(const item of sessions.values()){const option=document.createElement('option');option.value=item.session_id;option.textContent=`${item.manifest.zip.name} · ${item.status}`;select.append(option);}
      select.value=current?.session_id || saved?.session_id || '';select.disabled=active;
      input.disabled=active;button.disabled=active;pause.hidden=!active;cancel.hidden=!current || ['complete','cancelled','expired'].includes(current.status);cancel.disabled=pendingControl;
      check.disabled=active||pendingControl;fresh.hidden=active||!current;more.hidden=nextAfter===null;
      if(current){
        const completed=current.status==='complete';
        button.textContent=completed?'Import another package':'Resume project import';
        button.disabled=active||(!completed&&!current.can_resume);
        note.textContent=completed?(current.receipt?.available===false?'This import completed, but the song or project has changed since then. Open the current song to review it.':'This project import is complete. Its saved receipt is retained.')
          :current.status==='stale'?(current.availability || 'The song or project changed. Cancel this staging and review the current project before starting another import.')
          :['expired','cancelled'].includes(current.status)?`This upload is ${current.status}. Start a new import to use the package again.`
          :`${current.status==='paused'?'Paused':'Saved progress'} · files retained until ${date(current.expires_at)}. Reselect the original ZIP and choose Resume.`;
      }else{button.textContent=saved?.session_id?'Resume project import':'Upload REAPER package';note.textContent=sessions.size?'Choose a saved upload to check its current progress.':'No saved project uploads have been loaded.';}
    }
    async function refresh(morePage=false) {
      try{
        if(!engine)make(saved);
        const data=await engine.list(morePage?nextAfter || 0:0);
        if(!morePage)sessions.clear();for(const item of data.items)sessions.set(item.session_id,item);
        nextAfter=data.pagination?.has_more?data.pagination.next_after:null;
        if(saved?.session_id)try{await engine.read(saved.session_id);}catch(error){if(error.status!==404)throw error;say('The saved import has not started on the server. Reselect its original ZIP to retry the same import.');}
        render();
      }catch(error){if(!removed)say(error.message,true);}
    }
    async function pauseCurrent() {
      if(pendingControl||!engine)return;pendingControl=true;render();
      try{const state=await engine.pause();if(state?.status==='complete')musicUI?.finish({stemCount:state.receipt?.stem_count,url:safeUrl(config.successUrl)});
        else{musicUI?.paused(`Upload paused. Files are kept until ${date(state?.expires_at)}.`);say('Upload paused. Resume uses the same saved files and song.');}}
      catch(error){if(!removed){musicUI?.failed('Pause was not confirmed. Check saved progress before retrying.');say(error.message,true);}}
      finally{pendingControl=false;active=false;render();}
    }
    async function start() {
      if(active||removed)return;
      const file=input.files?.[0];if(!file){say('Reselect the original REAPER ZIP first.',true);input.focus();return;}
      if(current?.status==='complete'){make(null);current=null;saved=null;}
      if(!engine)make(saved);
      active=true;render();say('Verifying the exact package before continuing…');
      musicUI?.begin({name:config.track?.title || file.name,files:[],onPause:()=>void pauseCurrent(),onRetry:()=>void start(),onCancel:()=>void cancelCurrent()});
      try{const done=await engine.importPackage(file);if(done)say('REAPER project saved. Open Stem Studio to review the exact song.');else{musicUI?.cancelled();musicUI?.close();}}
      catch(error){if(!removed){if(error.name==='AbortError'){if(!pendingControl)say('Upload stopped. Check saved progress before resuming.');}
        else if(error.cancelled){musicUI?.cancelled();say(error.message);}
        else{musicUI?.failed(error.message);say(error.message,true);}}}
      finally{active=false;render();}
    }
    async function cancelCurrent() {
      if(pendingControl||!engine)return;pendingControl=true;render();
      try{const state=await engine.cancel();if(state?.status==='complete')say('This project already completed; its song and project remain saved.');else{musicUI?.cancelled();say('Unfinished project staging cancelled. The saved song and current project are unchanged.');}}
      catch(error){if(!removed)say('Cancellation was not confirmed. Check saved progress. '+error.message,true);}
      finally{pendingControl=false;active=false;render();}
    }
    button.addEventListener('click',()=>void start());pause.addEventListener('click',()=>void pauseCurrent());cancel.addEventListener('click',()=>void cancelCurrent());
    check.addEventListener('click',()=>void refresh());more.addEventListener('click',()=>void refresh(true));
    select.addEventListener('change',async()=>{const item=sessions.get(select.value);if(!item)return;current=null;make(saved?.session_id===item.session_id?saved:null,item.session_id);try{await engine.read(item.session_id);}catch(error){if(!removed)say(error.message,true);}});
    fresh.addEventListener('click',()=>{engine?.stop();make(null);current=null;saved=null;try{localStorage.removeItem(storageKey);}catch(_){}render();say('Choose a package to start a new, separate import. Earlier saved uploads remain in the list.');input.focus();});
    document.addEventListener('visibilitychange',()=>{if(document.hidden){engine?.stop();active=false;}else if(!removed)void refresh();});
    render();void refresh();
  }
  window.VP3StemPackageImporterV1=Object.freeze({create:createStemPackageImporter,fingerprintFile});
  const cfg = window.STONEFELLOW_BROWSER_ZIP;
  if (!cfg) return;

  const musicUI = cfg.musicLibrary ? window.VP3MusicImportProgress : null;
  const metaHelper = window.STONEFELLOW_STEM_IMPORT_META;
  if (!metaHelper) return;

  const input = document.getElementById('stemZipInput');
  const button = document.getElementById('stemUploadButton');
  const cancel = document.getElementById('stemUploadCancel');
  const progress = document.getElementById('stemUploadProgress');
  const bar = document.getElementById('stemUploadProgressBar');
  const progressText = document.getElementById('stemUploadProgressText');
  const status = document.getElementById('stemUploadStatus');

  if (!input || !button || !cancel || !progress || !bar || !progressText || !status) return;
  if (Number.isSafeInteger(cfg.workspaceId) && cfg.workspaceId > 0 && Number.isSafeInteger(cfg.ownerUserId) && cfg.ownerUserId > 0) {
    mountStemRecoveryAdapter(cfg);return;
  }

  let controller = null;
  let uploadId = '';
  let safeChunkBytes = 0;
  let committed = false;
  let finalizing = false;
  const receiptKey='vp3:stem-finish:'+String(cfg.ownerUserId||0)+':'+cfg.trackId+':stem-browser-zip';
  function rememberFinish(value){
    try{
      if(value)window.sessionStorage.setItem(receiptKey,value);
      else window.sessionStorage.removeItem(receiptKey);
    }catch(_){}
  }
  async function confirmFinish(count){
    finalizing=true;
    cancel.hidden=true;
    rememberFinish(uploadId);
    const valid=data=>data?.phase==='complete'&&Number(data.stem_count)===count;
    try{
      const result=await request(base('save_finish'));
      if(valid(result))return result;
    }catch(error){
      if(error.rejected){
        finalizing=false;rememberFinish('');
        throw error;
      }
    }
    setStatus('Checking whether the project was saved…');
    try{
      const receipt=await request(base('receipt'));
      if(valid(receipt))return receipt;
    }catch(_){}
    throw new Error('Could not confirm activation. Reload to check the saved project before uploading again.');
  }
  async function checkPreviousFinish(){
    try{uploadId=window.sessionStorage.getItem(receiptKey)||'';}catch(_){return;}
    if(!/^[a-f0-9]{32}$/.test(uploadId))return;
    button.disabled=true;
    try{
      const receipt=await request(base('receipt'));
      if(receipt.phase==='complete'){
        setStatus('Previous import saved · '+receipt.stem_count+' stems. Open Studio to review.');
        rememberFinish('');
      }else setStatus('Previous import unconfirmed. Review Studio before starting another upload.',true);
    }catch(_){setStatus('Could not verify the previous import. Check Studio before retrying.',true);}
    finally{uploadId='';button.disabled=false;}
  }
  let activeItem = '';

  function randomId() {
    const bytes = new Uint8Array(16);
    crypto.getRandomValues(bytes);
    return [...bytes].map(v => v.toString(16).padStart(2, '0')).join('');
  }

  function setProgress(percent, text) {
    progress.hidden = false;
    bar.style.width = `${Math.max(0, Math.min(100, percent))}%`;
    progressText.textContent = text;
    musicUI?.phase(text,percent);
  }

  function setStatus(message, error = false) {
    status.textContent = message;
    status.classList.toggle('error', error);
  }

  function cleanResponse(text) {
    return String(text || '')
      .replace(/<script[\s\S]*?<\/script>/gi, '')
      .replace(/<style[\s\S]*?<\/style>/gi, '')
      .replace(/<[^>]+>/g, ' ')
      .replace(/\s+/g, ' ')
      .trim()
      .slice(0, 320);
  }

  function base(action) {
    const form = new FormData();
    form.append('csrf_token', cfg.csrf);
    form.append('track_id', String(cfg.trackId));
    form.append('upload_id', uploadId);
    form.append('action', action);
    return form;
  }

  async function request(form) {
    const action = String(form.get('action') || 'unknown');
    const response = await fetch(cfg.endpoint, {
      method: 'POST',
      credentials: 'same-origin',
      body: form,
      signal: controller?.signal,
      cache: 'no-store'
    });

    const raw = await response.text();
    let data;

    try {
      data = JSON.parse(raw);
    } catch (error) {
      const preview = cleanResponse(raw);
      throw new Error(
        `[${BUILD}] HTTP ${response.status} during ${action}` +
        (preview ? `: ${preview}` : '.')
      );
    }

    if (!response.ok || !data?.ok) {
      const failure=new Error(
        `[${BUILD}] ${data?.error || 'Upload failed.'}` +
        (data?.request_id ? ` [${data.request_id}]` : '')
      );
      failure.rejected=data?.ok===false && response.status>=400 && response.status<500;
      throw failure;
    }

    return data;
  }

  function u16(view, offset) {
    return view.getUint16(offset, true);
  }

  function u32(view, offset) {
    return view.getUint32(offset, true);
  }

  async function listZip(file) {
    if (file.size < 22) {
      throw new Error('The selected ZIP is too small to be valid.');
    }

    const tailSize = Math.min(file.size, 65557);
    const tailOffset = file.size - tailSize;
    const tailBuffer = await file.slice(tailOffset).arrayBuffer();
    const tail = new DataView(tailBuffer);

    let eocd = -1;
    for (let i = tail.byteLength - 22; i >= 0; i--) {
      if (u32(tail, i) === 0x06054b50) {
        eocd = i;
        break;
      }
    }

    if (eocd < 0) {
      throw new Error('Could not locate the ZIP central directory.');
    }

    const totalEntries = u16(tail, eocd + 10);
    const centralSize = u32(tail, eocd + 12);
    const centralOffset = u32(tail, eocd + 16);

    if (
      totalEntries === 0xffff ||
      centralSize === 0xffffffff ||
      centralOffset === 0xffffffff
    ) {
      throw new Error('ZIP64 archives are not supported by the browser importer.');
    }

    if (totalEntries > 2500) {
      throw new Error('This ZIP contains too many files.');
    }

    if (centralSize > 8 * 1024 * 1024 || centralOffset + centralSize > file.size || centralOffset < 0) {
      throw new Error('ZIP directory extends beyond the archive. Please export it again.');
    }
    const centralBuffer = await file
      .slice(centralOffset, centralOffset + centralSize)
      .arrayBuffer();
    if (centralBuffer.byteLength !== centralSize) {
      throw new Error('The ZIP directory is incomplete.');
    }

    const view = new DataView(centralBuffer);
    const bytes = new Uint8Array(centralBuffer);
    const entries = [];
    let cursor = 0;

    for (let index = 0; index < totalEntries; index++) {
      if (cursor + 46 > view.byteLength || u32(view, cursor) !== 0x02014b50) {
        throw new Error('The ZIP central directory is damaged.');
      }

      const flags = u16(view, cursor + 8);
      const method = u16(view, cursor + 10);
      const crc = u32(view, cursor + 16);
      const compressedSize = u32(view, cursor + 20);
      const size = u32(view, cursor + 24);
      const nameLength = u16(view, cursor + 28);
      const extraLength = u16(view, cursor + 30);
      const commentLength = u16(view, cursor + 32);
      const localOffset = u32(view, cursor + 42);

      const nameStart = cursor + 46;
      const nameEnd = nameStart + nameLength;

      if (nameEnd > bytes.byteLength) {
        throw new Error('The ZIP filename table is damaged.');
      }

      const name = decoder.decode(bytes.slice(nameStart, nameEnd));

      cursor = nameEnd + extraLength + commentLength;

      if (!name || name.endsWith('/')) continue;

      if (
        name.includes('\0') ||
        name.startsWith('/') ||
        name.startsWith('\\') ||
        /(^|[\\/])\.\.([\\/]|$)/.test(name)
      ) {
        throw new Error('The ZIP contains an unsafe file path.');
      }

      entries.push({
        name,
        flags,
        method,
        crc,
        compressedSize,
        size,
        localOffset
      });
    }

    return entries;
  }

  async function extractEntry(zipFile, entry, mime = 'application/octet-stream', maxBytes = Number(cfg?.maxBytes || 0), signal = null) {
    stopped(signal);
    const localHeader = await zipFile
      .slice(entry.localOffset, entry.localOffset + 30)
      .arrayBuffer();

    if (localHeader.byteLength !== 30) {
      throw new Error(`Could not read ${entry.name} from the ZIP.`);
    }

    const local = new DataView(localHeader);
    if (u32(local, 0) !== 0x04034b50) {
      throw new Error(`Invalid ZIP header for ${entry.name}.`);
    }

    const nameLength = u16(local, 26);
    const extraLength = u16(local, 28);
    const dataStart = entry.localOffset + 30 + nameLength + extraLength;
    if (dataStart + entry.compressedSize > zipFile.size || dataStart < 0 || u16(local,8) !== entry.method || (u16(local,6) & 1)) {
      throw new Error(`The ZIP entry for ${entry.name} is invalid.`);
    }
    const compressed = zipFile.slice(
      dataStart,
      dataStart + entry.compressedSize
    );

    if (entry.flags & 1) throw new Error(`${entry.name} is encrypted. Re-export an unencrypted ZIP or upload the files separately.`);
    if (!Number.isSafeInteger(entry.size) || entry.size < 1 || entry.size > maxBytes) throw new Error(`${entry.name} exceeds the project-size limit or is empty.`);
    if (entry.method === 0) {
      if (compressed.size !== entry.size) throw new Error(`Extracted size mismatch for ${entry.name}.`);
      return compressed.slice(0, compressed.size, mime);
    }

    if (entry.method !== 8) {
      throw new Error(
        `${entry.name} uses unsupported ZIP compression method ${entry.method}.`
      );
    }

    if (typeof DecompressionStream !== 'function') {
      throw new Error(
        'This browser cannot expand this ZIP. Please re-export the REAPER package with its MP3 stems and try again.'
      );
    }

    let stream;
    try {
      stream = compressed
        .stream()
        .pipeThrough(new DecompressionStream('deflate-raw'));
    } catch (error) {
      throw new Error(
        'The browser could not decompress this ZIP. Use the separate REAPER project and stem file inputs below.'
      );
    }

    const reader = stream.getReader(), parts = [];
    let expanded = 0;
    try {
      for (;;) {
        stopped(signal);
        const {done,value} = await reader.read();
        if (done) break;
        expanded += value.byteLength;
        if (expanded > entry.size || expanded > maxBytes) throw new Error(`Expanded size exceeds the limit for ${entry.name}.`);
        parts.push(value);
      }
      if (expanded !== entry.size) throw new Error(`Extracted size mismatch for ${entry.name}.`);
    } catch (error) {
      await reader.cancel().catch(()=>{});
      if (error.name === 'AbortError' || /size|limit/.test(error.message)) throw error;
      throw new Error(`Could not decompress ${entry.name}. Re-export the package and try again.`);
    } finally {reader.releaseLock();}
    return new Blob(parts, {type: mime});
  }

  function baseName(path) {
    return String(path).replace(/\\/g, '/').split('/').pop() || 'file';
  }

  function chooseFiles(entries) {
    const rpp = entries.find(e => /\.rpp$/i.test(e.name))
      || entries.find(e => /\.rpp-bak$/i.test(e.name))
      || null;

    const mp3 = entries.filter(e => /\.mp3$/i.test(e.name));
    const wav = entries.filter(e => /\.wav$/i.test(e.name));
    const consolidated = wav.filter(e => /consolidated/i.test(baseName(e.name)));

    const audio = mp3.length
      ? mp3
      : (consolidated.length ? consolidated : wav);

    if (!audio.length) {
      throw new Error('No MP3 or WAV stems were found inside this ZIP.');
    }

    if (audio.length > 96) {
      throw new Error('More than 96 candidate stems were found.');
    }

    return {
      rpp,
      audio,
      format: mp3.length ? 'MP3' : 'WAV'
    };
  }

  function parseRppText(text, fileName) {
    const result = {
      project_name: String(fileName || 'REAPER Project')
        .replace(/\.rpp(?:-bak)?$/i, ''),
      tempo_bpm: null,
      time_signature: '',
      project_sample_rate: null,
      tracks: [],
      file_map: {}
    };

    const tempo = text.match(/^\s*TEMPO\s+([0-9.]+)\s+(\d+)\s+(\d+)/m);
    if (tempo) {
      result.tempo_bpm = Number(tempo[1]) || null;
      result.time_signature = `${Number(tempo[2])}/${Number(tempo[3])}`;
    }

    const sampleRate = text.match(/^\s*SAMPLERATE\s+(\d+)/m);
    if (sampleRate) {
      result.project_sample_rate = Number(sampleRate[1]) || null;
    }

    const parts = text.split(/(?=^  <TRACK\s)/m);

    for (const part of parts) {
      if (!part.startsWith('  <TRACK ')) continue;

      let trackName = '';
      const quotedName = part.match(/^\s{4}NAME\s+"([^"]*)"/m);
      const rawName = part.match(/^\s{4}NAME\s+([^\r\n]*)/m);

      if (quotedName) {
        trackName = quotedName[1].trim();
      } else if (rawName) {
        trackName = rawName[1].trim().replace(/^"|"$/g, '');
      }

      const guidMatch = part.match(/^\s{4}TRACKID\s+(\{[^}]+\})/m);
      const trackGuid = guidMatch ? guidMatch[1] : '';

      let volume = 1;
      let pan = 0;
      const volPan = part.match(
        /^\s{4}VOLPAN\s+([-0-9.eE]+)\s+([-0-9.eE]+)/m
      );

      if (volPan) {
        volume = Number(volPan[1]);
        if (!Number.isFinite(volume)) volume = 1;

        pan = Number(volPan[2]);
        if (!Number.isFinite(pan)) pan = 0;
        pan = Math.max(-1, Math.min(1, pan));
      }

      const presets = [];
      for (const match of part.matchAll(/^\s+PRESETNAME\s+"([^"]+)"/gm)) {
        const value = String(match[1] || '').trim();
        if (value && !presets.includes(value)) presets.push(value);
      }

      const fxSummary = presets.join(', ');
      const files = {};
      const itemRegex = /<ITEM\b([\s\S]*?)^\s{4}>/gm;
      let itemMatch;

      while ((itemMatch = itemRegex.exec(part)) !== null) {
        const block = itemMatch[1];
        const fileMatch = block.match(/^\s+FILE\s+"([^"]+)"/m);
        if (!fileMatch) continue;

        const sourceFile = String(fileMatch[1])
          .replace(/\\/g, '/')
          .split('/')
          .pop();

        if (!sourceFile) continue;

        const positionMatch = block.match(
          /^\s+POSITION\s+([-0-9.eE]+)/m
        );
        const lengthMatch = block.match(
          /^\s+LENGTH\s+([-0-9.eE]+)/m
        );

        files[sourceFile] = {
          position: positionMatch ? Number(positionMatch[1]) || 0 : 0,
          length: lengthMatch ? Number(lengthMatch[1]) || 0 : 0
        };
      }

      if (!Object.keys(files).length) {
        for (const match of part.matchAll(/^\s+FILE\s+"([^"]+)"/gm)) {
          const sourceFile = String(match[1])
            .replace(/\\/g, '/')
            .split('/')
            .pop();

          if (sourceFile) {
            files[sourceFile] = {
              position: 0,
              length: 0
            };
          }
        }
      }

      result.tracks.push({
        name: trackName,
        guid: trackGuid,
        volume,
        pan,
        fx_summary: fxSummary,
        files
      });

      for (const [sourceFile, item] of Object.entries(files)) {
        result.file_map[sourceFile.toLowerCase()] = {
          track_name: trackName,
          track_guid: trackGuid,
          volume,
          pan,
          fx_summary: fxSummary,
          position: Number(item.position) || 0,
          length: Number(item.length) || 0
        };
      }
    }

    return result;
  }

  async function abortUpload() {
    if (!uploadId || committed || finalizing) return;
    try {
      // Cancellation aborts the primary signal. Cleanup MUST use its own request.
      await fetch(cfg.endpoint,{method:'POST',credentials:'same-origin',cache:'no-store',body:base('abort')});
    } catch (_) {}
  }

  async function uploadProject(blob,name) {
    if(!blob.size || blob.size>64*1024*1024) throw new Error('REAPER project must be between 1 byte and 64 MB.');
    const chunkBytes=safeChunkBytes;
    const chunks=Math.ceil(blob.size/chunkBytes);
    for(let i=0;i<chunks;i++){
      const part=blob.slice(i*chunkBytes,Math.min(blob.size,(i+1)*chunkBytes));
      const form=base('rpp_chunk');
      form.append('chunk_index',String(i));form.append('total_chunks',String(chunks));
      form.append('chunk_bytes',String(chunkBytes));
      form.append('chunk',part,`${name}.part`);
      activeItem='rpp';musicUI?.file('rpp','uploading',Math.round(i/chunks*100));
      const ack=await request(form);
      if(ack.phase!=='uploading_rpp'||(i===chunks-1&&!ack.complete))throw new Error('REAPER upload was not acknowledged by the server.');
      musicUI?.file('rpp',i===chunks-1?'uploaded':'uploading',Math.round((i+1)/chunks*100));
      setProgress(9+((i+1)/chunks)*2,`Uploading REAPER file · ${i+1}/${chunks} chunks`);
    }
    musicUI?.rppUploaded();activeItem='';
  }

  async function uploadBlob(blob, name, fileIndex, totalBytesState) {
    const chunkBytes = safeChunkBytes;
    const chunks = Math.ceil(blob.size / chunkBytes);

    for (let chunkIndex = 0; chunkIndex < chunks; chunkIndex++) {
      const start = chunkIndex * chunkBytes;
      const end = Math.min(blob.size, start + chunkBytes);
      const part = blob.slice(start, end);

      const form = base('file_chunk');
      form.append('file_index', String(fileIndex));
      form.append('chunk_index', String(chunkIndex));
      form.append('total_chunks', String(chunks));
      form.append('chunk', part, `${name}.part`);

      activeItem=`stem-${fileIndex}`;
      musicUI?.file(activeItem,'uploading',Math.round(start/blob.size*100));
      const ack=await request(form);
      if(ack.file_index!==fileIndex || (chunkIndex===chunks-1 && !ack.complete)){
        throw new Error(`The server did not confirm uploading ${name}.`);
      }
      musicUI?.file(activeItem,chunkIndex===chunks-1?'uploaded':'uploading',Math.round(end/blob.size*100));
      if(chunkIndex===chunks-1)activeItem='';
      totalBytesState.uploaded += part.size;
      const fraction = totalBytesState.total > 0
        ? totalBytesState.uploaded / totalBytesState.total
        : 1;

      setProgress(
        20 + fraction * 72,
        `Uploading ${fileIndex + 1}/${totalBytesState.count}: ${name}`
      );
    }
  }

  async function run(file) {
    if (!file.name.toLowerCase().endsWith('.zip')) {
      throw new Error('Choose a REAPER ZIP file.');
    }

    if (file.size > Number(cfg.maxBytes || 0)) {
      throw new Error('The ZIP exceeds the configured project-size limit.');
    }

    if (
      cfg.hasExisting &&
      !window.confirm('Replace the current stem package with this REAPER ZIP?')
    ) {
      return;
    }

    controller = new AbortController();
    uploadId = randomId();
    committed = false;finalizing=false;
    activeItem = '';
    musicUI?.begin({name:cfg.track?.title||file.name,files:[],onCancel:()=>cancel.click(),onRetry:()=>button.click()});

    button.disabled = true;
    input.disabled = true;
    cancel.hidden = false;

    setStatus(cfg.reviewBeforeSave?'Preparing your REAPER project…':'Browser ZIP importer v79 · parsed metadata stays editable until save');
    setProgress(1, 'Checking direct-upload endpoint…');

    const probe = await request(base('probe'));
    safeChunkBytes=Math.min(Number(cfg.chunkBytes)||8*1024*1024,Number(probe.max_chunk_bytes)||0);
    if(safeChunkBytes<65536)throw new Error('The server PHP upload limits are too small for safe chunk uploads. Contact the site administrator.');
    if (probe.importer_build !== BUILD) {
      throw new Error(
        `Deployment mismatch: browser ${BUILD}, server ${probe.importer_build || 'unknown'}.`
      );
    }

    setProgress(4, 'Reading ZIP directory in your browser…');
    const entries = await listZip(file);
    const chosen = chooseFiles(entries);
    if(cfg.musicLibrary && chosen.format!=='MP3')throw new Error('This REAPER package must contain the exported MP3 stems alongside the .rpp project.');
    musicUI?.setFiles([
      ...(chosen.rpp?[{key:'rpp',name:baseName(chosen.rpp.name),kind:'project'}]:[]),
      ...chosen.audio.map((entry,index)=>({key:`stem-${index}`,name:baseName(entry.name),kind:'stem'}))
    ]);
    setStatus(
      `${entries.length} files found · ${chosen.audio.length} ${chosen.format} stems` +
      (chosen.rpp ? ' · REAPER project found' : ' · no RPP found')
    );

    if(cfg.requireProject&&entries.filter(e=>/\.rpp$/i.test(e.name)).length>1)throw new Error('This ZIP contains multiple REAPER projects. Choose one project and its exported stems.');
    if(cfg.reviewBeforeSave&&chosen.audio.reduce((sum,e)=>sum+e.size,Number(chosen.rpp?.size||0))>Number(cfg.maxBytes||0))throw new Error('The extracted project exceeds the configured project-size limit.');
    const names=chosen.audio.map(e=>baseName(e.name).toLowerCase());
    if(new Set(names).size!==names.length)throw new Error('Two stems have the same file name. Rename them before importing.');
    if(cfg.requireProject&&!chosen.rpp)throw new Error('This ZIP has no REAPER .rpp project. Export the project with its MP3/WAV stems.');

    const metadata = chosen.audio.map(entry => ({
      name: baseName(entry.name),
      size: entry.size,
      duration: 0
    }));

    const init = base('init');
    init.append('files_json', JSON.stringify(metadata));
    init.append('has_rpp', chosen.rpp ? '1' : '0');
    init.append('require_rpp',cfg.requireProject?'1':'0');
    init.append('rpp_size',String(chosen.rpp?.size||0));
    init.append('rpp_name',chosen.rpp?baseName(chosen.rpp.name):'');
    await request(init);

    let rppMeta = null;
    let missingReferences=[];

    if (chosen.rpp) {
      setProgress(8, 'Extracting and reading REAPER project in your browser…');
      const rppBlob = await extractEntry(
        file,
        chosen.rpp,
        'text/plain'
      );

      let rppName = baseName(chosen.rpp.name);
      if (/\.rpp-bak$/i.test(rppName)) {
        rppName = rppName.replace(/\.rpp-bak$/i, '.rpp');
      }

      const rppText = await rppBlob.text();
      rppMeta = metaHelper.parseRppText(rppText, rppName);
      if(cfg.reviewBeforeSave){
        const key=name=>baseName(name).toLowerCase().replace(/\.(?:mp3|wav)$/i,'');
        const available=new Set(chosen.audio.map(e=>key(e.name)));
        missingReferences=Object.keys(rppMeta.file_map||{}).filter(name=>!available.has(key(name)));
      }

      await uploadProject(rppBlob,rppName);
    }

    const metaForm = base('meta');
    if (rppMeta) {
      metaForm.append('rpp_meta_json', JSON.stringify(rppMeta));
    }
    await request(metaForm);

    const totalBytesState = {
      total: chosen.audio.reduce((sum, entry) => sum + entry.size, 0),
      uploaded: 0,
      count: chosen.audio.length
    };

    for (let index = 0; index < chosen.audio.length; index++) {
      const entry = chosen.audio[index];
      const name = baseName(entry.name);
      const mime = /\.mp3$/i.test(name) ? 'audio/mpeg' : 'audio/wav';

      setProgress(
        10 + (index / chosen.audio.length) * 8,
        `Extracting ${index + 1}/${chosen.audio.length}: ${name}`
      );

      const audioBlob = await extractEntry(file, entry, mime);

      await uploadBlob(
        audioBlob,
        name,
        index,
        totalBytesState
      );
    }

    setProgress(93, 'Analyzing stems and auto-mapping metadata…');
    const preparedReview = await request(base('review_prepare'));

    if(cfg.reviewBeforeSave){
      let reviewed;
      musicUI?.pause();
      try { reviewed=await metaHelper.review(preparedReview.review||{},{beforeSave:true,warning:missingReferences.length?'RPP media references without a matching selected stem: '+missingReferences.slice(0,12).join(', ')+'. Check your consolidated exports before saving.':''}); }
      finally {musicUI?.resume();}
      if(!reviewed)throw new Error('Import cancelled. The existing project is unchanged.');
      const reviewForm=base('review');reviewForm.append('review_json',JSON.stringify(reviewed));await request(reviewForm);
    }

    musicUI?.importing();
    for(let i=0;i<chosen.audio.length;i++)musicUI?.file(`stem-${i}`,'importing',100);
    setProgress(93.5, 'Opening stem save session…');
    await request(base('save_open'));

    setProgress(94, 'Saving REAPER project file…');
    await request(base('save_rpp'));

    setProgress(94.5, 'Preparing project database record…');
    const preparedSave = await request(base('save_db'));
    const totalSaveStems = Number(
      preparedSave.total_stems ?? chosen.audio.length
    );

    let saved = 0;

    while (saved < totalSaveStems) {
      setProgress(
        95 + (saved / totalSaveStems) * 4,
        `Creating stem record ${saved + 1} of ${totalSaveStems}…`
      );

      const row = await request(base('row_add'));

      setProgress(
        95 + ((saved + 0.5) / totalSaveStems) * 4,
        `Placing stem ${saved + 1} of ${totalSaveStems}` +
          (row.stem_name ? ` · ${row.stem_name}` : '')
      );

      const placed = await request(base('file_place'));
      if(placed.phase!=='file_place' || Number(placed.completed)!==saved+1)throw new Error('Stem import placement was not confirmed.');
      musicUI?.file(`stem-${saved}`,'complete',100);
      saved = Number(placed.completed || 0);
    }

    setProgress(99.4, 'Activating parsed stem library…');
    const done = await confirmFinish(chosen.audio.length);
    if(done.phase!=='complete'||Number(done.stem_count)!==chosen.audio.length)throw new Error('The server did not confirm completing all imported stems.');
    committed=true;finalizing=false;rememberFinish('');
    musicUI?.file('rpp','complete',100);
    musicUI?.finish({stemCount:chosen.audio.length,url:cfg.successUrl||done.studio_url});

    setProgress(100, cfg.reviewBeforeSave?'REAPER project saved.':'REAPER package imported. Review saved metadata…');
    setStatus(
      `${Number(done.stem_count || chosen.audio.length)} stems imported from ${file.name}. Review the saved mapping before closing.`
    );

    const reviewed = cfg.reviewBeforeSave ? null : await metaHelper.review(preparedReview.review || {});
    if (reviewed) {
      setStatus('Saving metadata corrections…');
      const reviewForm = base('metadata_update');
      reviewForm.append('review_json', JSON.stringify(reviewed));
      const updated = await request(reviewForm);
      setStatus(
        `Metadata saved · ${Number(updated.updated_stems || chosen.audio.length)} stems updated.`
      );
    } else {
      setStatus(cfg.reviewBeforeSave?'Import saved. Your reviewed metadata and stems are ready.':'Parsed metadata kept as imported.');
    }

    uploadId = '';

    if(cfg.musicLibrary)return;
    window.setTimeout(() => {
      if (cfg.successUrl || done.studio_url) {
        window.location.href = cfg.successUrl || done.studio_url;
      } else {
        window.location.reload();
      }
    }, 500);
  }

  button.addEventListener('click', async () => {
    const file = input.files?.[0];

    if (!file) {
      setStatus('Choose a REAPER ZIP first.', true);
      return;
    }

    try {
      await run(file);
    } catch (error) {
      if(committed){
        setStatus('Import saved. Metadata corrections could not be confirmed. Open Studio to review.',true);
        cancel.hidden=true;
        return;
      }
      if (error.name === 'AbortError') {
        setStatus('Upload cancelled.', true);
        musicUI?.cancelled();
      } else {
        setStatus(error.message || 'Browser ZIP import failed.', true);
        musicUI?.failed(error.message||'Browser ZIP import failed.',activeItem);
      }

      await abortUpload();
      uploadId = '';
      button.disabled = false;
      input.disabled = false;
      cancel.hidden = true;
    }
  });

  void checkPreviousFinish();
  cancel.addEventListener('click', async () => {
    if(finalizing||committed)return;
    controller?.abort();
    musicUI?.cancelled();
    await abortUpload();

    controller = null;
    uploadId = '';
    button.disabled = false;
    input.disabled = false;
    cancel.hidden = true;
    setStatus('Upload cancelled.', true);
  });
})();
