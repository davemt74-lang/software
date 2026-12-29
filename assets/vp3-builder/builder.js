'use strict';
(() => {
const $ = id => document.getElementById(id);
const config = JSON.parse(document.body.dataset.config);
const params = new URLSearchParams(location.search);
const release = params.get('release') || '';
const escape = s => String(s ?? '').replace(/[&<>"']/g,c=>({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c]));
const hex = bytes => Array.from(new Uint8Array(bytes),v=>v.toString(16).padStart(2,'0')).join('');
const uuid = () => hex(crypto.getRandomValues(new Uint8Array(16)));
const digest = async data => hex(await crypto.subtle.digest('SHA-256',data));
const trackCount = n => n+(n===1?" track":" tracks");
const size = n => n<1048576 ? Math.ceil(n/1024)+' KiB' : (n/1048576).toFixed(2)+' MiB';
let state, draft, dirty=false, working=false, section=0, items=[], requestId;
const sections = [...$('sections').children];
function status(text='',error=false) {
    $('notice').textContent=text;
    $('notice').classList.toggle('error',error);
}
function url(op,query={}) {
    const endpoint=new URL(config.endpoint, location.href);
    if(endpoint.origin!==location.origin) throw Error('Reopen this workspace on its own site.');
    for(const [key,value] of Object.entries({op,...query})) endpoint.searchParams.set(key,value);
    return endpoint.href;
}
async function api(op,data,query={}) {
    const raw=op==='chunk';
    const response=await fetch(url(op,query),{method:data?'POST':'GET',credentials:'same-origin',cache:'no-store',
        headers:data?{'Content-Type':raw?'application/octet-stream':'application/json','X-VP3-Builder':config.csrf}:{},
        body:data?(raw?data:JSON.stringify(data)):undefined});
    const body=await response.json().catch(()=>null);
    if(!response.ok || !body) {
        if(response.status===409 && dirty) $('conflict').hidden=false;
        throw Error(body?.error || 'Check your session and connection. Reopen the saved draft to retry.');
    }
    return body;
}
async function run(action) {
    if(working) return;
    working=true;
    const nodes=[$('dashboard'),$('editor'),$('library'),$('save'),$('home')];
    nodes.forEach(n=>n.inert=true);
    $('notice').classList.add('busy');
    status('Working…');
    try { await action(); if($('notice').textContent==='Working…') status(); }
    catch(e) { status(e.message || 'Could not complete this step.',true); $('notice').scrollIntoView({block:'nearest'}); }
    finally { working=false; nodes.forEach(n=>n.inert=false); $('notice').classList.remove('busy'); }
}
const localKey=()=> 'vp3-builder/'+config.identity+'/'+draft.id;
function remember() {
    const {kind,title,artist,tracks,sources,photos,notes,fields,deferred}=draft;
    return {kind,title,artist,tracks,sources,photos,notes,fields,deferred};
}
function changed() {
    dirty=true;
    draft.candidate=null;
    $('revision').textContent='Revision '+draft.rev+' · Unsaved';
    $('save').disabled=false;
    $('reviewBuilt')?.remove();
    if($('rights')) $('rights').checked=false;
    try { sessionStorage.setItem(localKey(),JSON.stringify({rev:draft.rev,edit:remember()})); }
    catch { status('Browser storage full. Save your draft before leaving.',true); }
}
function saved(d) {
    draft=d;
    dirty=false;
    $('save').disabled=true;
    $('conflict').hidden=true;
    $('revision').textContent='Revision '+draft.rev+' · Saved';
    try {sessionStorage.removeItem(localKey());} catch {}
}
async function update(op,data={}) {
    const result=await api(op,{id:draft.id,rev:draft.rev,...data});
    saved(result.draft);
}
async function save() {
    if(dirty) await update('save',{edit:remember()});
}
function previewUrl(name,source) { return url('file',{id:draft.id,name,source}); }
function active() { return [...new Set(draft.tracks.map(t=>t.source))]; }
function heard(sid) {
    const player=$('player');
    player.src=previewUrl('audio',sid);
    player.hidden=false;
    player.play().catch(()=>status('Press play to listen to the prepared audio.'));
}
function stop() {
    const player=$('player');
    player.pause();player.removeAttribute('src');player.hidden=true;
}
function preview() {
    const guest=$('mode').value==='Guest';
    if(guest) {
        stop();$('preview').innerHTML='<p class="empty">Private draft. No audio, images or notes are public.</p>';
        $('queue').innerHTML='';return;
    }
    const art=draft.photos[0];
    $('preview').innerHTML=(art?`<img class="cover" alt="${escape(art.alt)}" src="${escape(previewUrl('photo',art.source))}">`:'<div class="cover art"></div>')+
        `<h2>${escape(draft.title||'Untitled release')}</h2><p>${escape(draft.artist)} · ${trackCount(draft.tracks.length)}</p>
        <small>${$('mode').value==='Buyer'?'Purchase unavailable in private review.':'After activation, keep the file and recovery materials. No renewal.'}</small>`;
    $('queue').innerHTML=draft.tracks.map((t,i)=>`<button data-play="${t.source}" ${draft.files[t.source].preview?'':'disabled'}>
        <span class="num">${String(i+1).padStart(2,'0')}</span> ${escape(t.title||'Untitled track')}</button>`).join('');
}
function field(label,path,value,area=false,extra='') {
    return `<label>${escape(label)}${area?`<textarea data-key="${path}">${escape(value)}</textarea>`:
        `<input data-key="${path}" value="${escape(value)}" ${extra}>`}</label>`;
}
function tools(list,i) {
    const title=list==='tracks'?'track':'photo';
    return `<span class="tools">
    <button data-move="${i},-1" aria-label="Move ${title} ${i+1} up" ${i?'':'disabled'}>↑</button>
    <button data-move="${i},1" aria-label="Move ${title} ${i+1} down" ${i===draft[list].length-1?'disabled':''}>↓</button>
    ${list==='tracks'?`<button data-repeat="${i}" ${draft.tracks.length>=40?'disabled':''}>Repeat</button>`:''}
    <button data-remove="${list}.${i}">Remove</button></span>`;
}
function upload(label,accept) {
    return `<button id="pick" class="primary">${label}</button><input id="files" hidden type="file" multiple accept="${accept}">`;
}
function tracks() {
    return `<div class="buttons">${upload('Add audio','.mp3,.wav')}<button id="choose">From library</button>
      <small>${draft.tracks.length} / 40</small></div>
      <p>Add mono or stereo MP3 or 16/24-bit PCM WAV at 44.1 or 48 kHz. WAV becomes a 256 kb/s MP3. Keep your lossless master. Select the same files to resume an interrupted upload.</p>`+
    (draft.tracks.length ? draft.tracks.map((t,i)=>{
        const f=draft.files[t.source],p=f.preview;
        return `<article class="box"><div class="row"><span class="num">TRACK ${i+1}</span>${tools('tracks',i)}</div>
        ${field('Song title','tracks.'+i+'.title',t.title)}
        <small>${escape(f.name)} · ${size(f.bytes)} · ${p?escape(p.quality):'Original held privately'}</small>
        <details><summary>Lyrics and track notes</summary>${field('Lyrics','tracks.'+i+'.lyrics',t.lyrics,true)}
        ${field('Track notes','tracks.'+i+'.notes',t.notes,true)}</details>
        ${p?`<button data-play="${t.source}">Play preview</button>`:`<button data-prepare="${t.source}">Prepare audio</button>`}</article>`;
    }).join(''):'<div class="empty">Your first song goes here. Use Repeat to place a recording twice.</div>');
}
function photos() {
    return `<div class="buttons">${upload('Add photos','.jpg,.jpeg,.png')}</div>
        <p>The first photo is your cover. We prepare a clean image up to 2,560 pixels wide or tall. Your original stays on this device.</p>`+
    draft.photos.map((p,i)=>`<article class="box"><div class="row">
        <img class="thumb" alt="" src="${escape(previewUrl('photo',p.source))}"><b>${i?'Photo '+(i+1):'Cover'}</b>${tools('photos',i)}</div>
        ${field('Caption','photos.'+i+'.caption',p.caption)}${field('Alt text','photos.'+i+'.alt',p.alt)}</article>`).join('');
}
function notes() {
    return field('Album notes','notes',draft.notes,true)+'<h2>Custom details</h2>'+
        draft.fields.map(([k,v],i)=>`<div class="box"><div class="pair">${field('Label','fields.'+i+'.0',k)}
        ${field('Value','fields.'+i+'.1',v)}</div><button data-remove="fields.${i}">Remove</button></div>`).join('')+
        `<button id="addField">Add detail</button><h2>Held extras</h2>
        <p>VP3M 1.0 excludes lossless audio, playable stems, video, video captions, PDF booklets and 3D models. List an extra here to prevent accidental approval without it.</p>`+
        draft.deferred.map((v,i)=>`<div class="box">${field('Promised item','deferred.'+i+'.label',v.label)}<button data-remove="deferred.${i}">Remove hold</button></div>`).join('')+
        '<button id="hold">Add hold</button>';
}
function origin(path,value) {
    const options={unknown:'Unknown',import:'Imported',capture:'Recorded',generated:'Generated',sample:'Sampled',synth:'Synthesized',mix:'Mixed'};
    return `<label>Origin<select data-key="${path}.origin">`+Object.entries(options).map(([key,title])=>
        `<option value="${key}" ${value===key?'selected':''}>${title}</option>`).join('')+'</select></label>';
}
function sources() {
    return `<p>Describe every part, including returns and generated layers. Keep uncertain origins marked unknown.
    A declaration alone cannot verify a human performance.</p>`+active().map(sid=>{
        const s=draft.sources[sid],path='sources.'+sid;
        return `<article class="box"><b>${escape(draft.files[sid].name)}</b><div class="pair">${origin(path,s.origin)}${field('Recording credit',path+'.credit',s.credit)}</div>`+
            s.parts.map((part,i)=>{
                const key=path+'.parts.'+i;
                return `<div class="row"><span class="num">PART ${i+1}</span>${part.id?'<small>Linked to original</small>':`<button data-remove="${key}">Remove part</button>`}</div>
                ${field('Role',key+'.role',part.role,false,part.id?'readonly':'')}<div class="pair">${origin(key,part.origin)}
                ${field('Credit',key+'.credit',part.credit)}</div>`;
            }).join('')+`<button data-part="${sid}">Add part</button></article>`;
    }).join('');
}
// Inform the artist about the delivery bytes, including older saved previews.
// The worker re-prepares and checks the approved digest and detail at build.
function offlineProfile(preview) {
    if(!Array.isArray(preview?.detail) || preview.detail.length!==6) return '';
    const [rate,channels]=preview.detail;
    if(![44100,48000].includes(rate) || ![1,2].includes(channels)) return '';
    return 'MPEG-1 Layer III · '+rate/1000+' kHz · '+(channels===1?'mono':'stereo');
}
function review() {
    const missing=active().filter(s=>!draft.files[s].preview);
    const issues=[];
    if(active().some(s=>draft.files[s].preview && !offlineProfile(draft.files[s].preview)))
        issues.push('Replace incompatible audio in Tracks before approval.');
    if(!state.publish) issues.push('A publisher must approve this test edition.');
    if(!state.worker) issues.push('Configure a local packaging worker to continue.');
    if(!draft.tracks.length || (draft.kind==='single' && draft.tracks.length!==1)) issues.push('Check the track count for this format.');
    if(draft.deferred.length) issues.push('Resolve held extras in Liner notes.');
    const c=draft.candidate;
    return `<h3>Check the delivery audio</h3><p>VP3M 1.0 · Offline playback</p>
    <p>Listen before you approve. Only the prepared MP3, photos and text go into this edition.
    Lossless masters, playable stems, video, video captions, PDF booklets and 3D models are excluded.
    Record any promised extras in Liner notes to hold approval.</p>`+
    active().map(sid=>{
        const f=draft.files[sid],p=f.preview;
        return `<div class="box"><b>${escape(f.name)}</b>${p?`<div class="row"><small>${escape(p.quality)} · ${size(p.bytes)}</small>
        <button data-play="${sid}">Listen</button></div>
        <small data-profile>${offlineProfile(p)||'Unsupported delivery audio'}</small><br><small>SHA-256 · ${escape(p.digest)}</small>`:'<p>Waiting for preparation</p>'}</div>`;
    }).join('')+(missing.length?'<button id="prepareAll" class="primary">Prepare all audio</button>':'')+
    issues.map(msg=>`<p>${msg}</p>`).join('')+
    (!issues.length && !missing.length ? `<label class="check"><input type="checkbox" id="rights">
        I have rights to test these assets and credits. I approve the exact delivery audio, source declarations and track order.</label>
        <button class="primary" id="build">Build private test</button>`:'')+
    (c?`<div class="box" id="reviewBuilt"><div class="overline">Ready for approval</div><h2>${escape(c.title)}</h2>
    <p>${c.bytes.toLocaleString()} bytes · ${trackCount(draft.tracks.length)} · ${draft.photos.length} photos</p>
    <ol>${draft.tracks.map(t=>'<li>'+escape(t.title)+'</li>').join('')}</ol>
    ${c.facts.map(f=>'<p>'+escape(f)+'</p>').join('')}<small>SHA-256 · ${escape(c.digest)}</small>
    <label class="check"><input type="checkbox" id="confirm">I reviewed this exact test edition. Freeze it privately.</label>
    <button id="freeze" class="primary">Freeze edition</button></div>`:'')+
    (draft.editions.length?'<h2>Frozen editions</h2><p>Use the offline reviewer with the album file, backup and test secret. Store recovery materials separately.</p>':'')+
    [...draft.editions].reverse().map(ed=>`<article class="box"><b>${escape(ed.title)} · ${size(ed.bytes)}</b>
        <p>${escape(ed.edition)}</p>
        <a class="outline" href="/vp3-player.php">Open .vp3 player</a>
        ${window.Vp3Desk && ed.inventory['dispatch.private']?`<button class="primary" data-dispatch="${ed.edition}">Manage distribution</button>`:''}${state.publish?'<div class="buttons">'+['media.vp3','review.html','backup.vp3b','secret','snapshot.vp3t','root'].map(name=>
        `<a class="download" href="${escape(url('file',{id:draft.id,edition:ed.edition,name}))}">${name==='secret'?'Test secret':name}</a>`).join('')+'</div>':'Publisher access required.'}</article>`).join('');
}

function render() {
    sections.forEach((el,i)=>el.setAttribute('aria-current',String(section===i)));
    $('panel').innerHTML=[tracks,photos,notes,sources,review][section]();
    preview();
}
function loadDraft(d,restore=true) {
    stop();
    $('editor').hidden=false;
    $('dashboard').hidden=true;
    $('save').hidden=$('home').hidden=false;
    let edit;
    try { if(restore) edit=JSON.parse(sessionStorage.getItem('vp3-builder/'+config.identity+'/'+d.id)); } catch {}
    saved(d);
    if(edit) {
        const stale=d.rev!==edit.rev;
        Object.assign(draft,edit.edit);
        draft.rev=edit.rev;
        changed();
        $('conflict').hidden=!stale;
        status(stale?'Another revision was saved. Keep your edits in a copy.':'Restored unsaved edits from this tab.');
    }
    for(const name of ['title','artist','kind']) $(name).value=draft[name];
    const next=new URL(location.href);
    next.searchParams.set('draft',d.id);
    history.replaceState(null,'',next);
    section=0;render();
}
async function dashboard() {
    stop();state=await api('list');
    $('dashboard').hidden=false;
    $('editor').hidden=$('save').hidden=$('home').hidden=$('conflict').hidden=true;
    $('count').textContent=state.drafts.length+' private';
    $('recent').innerHTML=state.drafts.map(row=>`<button class="recent" data-open="${row.id}">
        <span class="num">${row.kind.toUpperCase()}</span><b>${escape(row.title||'Untitled release')}</b>
        <small>${trackCount(row.count)} · Rev ${row.rev} · ${row.frozen} frozen</small><span>›</span></button>`).join('')||
        '<div class="empty">Your private drafts will appear here.</div>';
}
async function library(filter='') {
    items=(await api('library')).items;
    $('choices').innerHTML=items.map((r,i)=>`<label class="check"><input type="checkbox" value="${i}"
        ${r.eligible?(filter && filter===r.release?'checked':''):'disabled'}><span>${escape(r.title)}
        <br><small>${escape([r.artist,r.album,r.eligible?'Local master':r.reason||'Reference only'].filter(Boolean).join(' · '))}</small></span></label>`).join('')||
        '<p>No local masters are available. You can upload directly in the editor.</p>';
    $('library').showModal();
}
async function create(kind,ref='') {
    requestId ||= uuid();
    const result=await api('create',{kind,request:requestId,release:ref,title:ref?config.releaseTitle||'':''});
    requestId=undefined;
    loadDraft(result.draft);
    if(ref && !draft.tracks.length) await library(ref);
}
function locate(key) {
    const path=key.split('.'),last=path.pop();
    return [path.reduce((o,k)=>o[k],draft),last];
}
function changePosition(button) {
    const a=button.dataset;
    if(a.move) {
        const [i,dir]=a.move.split(',').map(Number);
        const list=section===0?draft.tracks:draft.photos;
        list.splice(i+dir,0,list.splice(i,1)[0]);
    } else if(a.repeat) {
        const t=draft.tracks[Number(a.repeat)];
        draft.tracks.push({...t,id:uuid()});
    } else if(a.remove) {
        const [list,i]=locate(a.remove);
        list.splice(Number(i),1);
        stop();
    } else if(a.part) draft.sources[a.part].parts.push({role:'',credit:'',origin:'unknown'});
    else if(button.id==='addField') draft.fields.push(['','']);
    else if(button.id==='hold') draft.deferred.push({label:''});
    else return;
    changed();render();
}
async function photoCopy(file) {
    const image=new Image();
    image.src=URL.createObjectURL(file);
    try {
        await image.decode();
        const canvas=document.createElement('canvas');
        const scale=Math.min(1,2560/Math.max(image.naturalWidth,image.naturalHeight));
        canvas.width=Math.max(1,Math.round(image.naturalWidth*scale));
        canvas.height=Math.max(1,Math.round(image.naturalHeight*scale));
        canvas.getContext('2d').drawImage(image,0,0,canvas.width,canvas.height);
        const png=/\.png$/i.test(file.name);
        const blob=await new Promise(resolve=>canvas.toBlob(resolve,png?'image/png':'image/jpeg',.92));
        if(!blob || blob.size>8388608) throw Error('Choose a smaller image. Each clean photo must fit in 8 MiB.');
        // Browser encoders may add a colour profile or resolution. Keep only
        // baseline image data so the Phase 2 reader accepts the delivery copy.
        const data=new Uint8Array(await blob.arrayBuffer());
        const view=new DataView(data.buffer);
        const blocks=[];
        if(png) {
            blocks.push(data.slice(0,8));
            for(let pos=8;pos<data.length;) {
                const len=view.getUint32(pos)+12;
                const name=String.fromCharCode(...data.slice(pos+4,pos+8));
                if(['IHDR','IDAT','IEND'].includes(name)) blocks.push(data.slice(pos,pos+len));
                pos+=len;
            }
        } else {
            blocks.push(data.slice(0,2));
            for(let pos=2;pos<data.length;) {
                const marker=data[pos+1];
                if(marker===218) {blocks.push(data.slice(pos));break;}
                const len=2+view.getUint16(pos+2);
                if(marker<225 || marker>239) blocks.push(data.slice(pos,pos+len));
                pos+=len;
            }
        }
        return new Blob(blocks,{type:blob.type});
    } finally {URL.revokeObjectURL(image.src);}
}
async function uploadOne(file,progress) {
    if(!crypto.subtle) throw Error('Open Builder over HTTPS for private file checks.');
    if(!file.size || file.size>536870912) throw Error('Use a non-empty file up to 512 MiB.');
    const bytes=section===1?await photoCopy(file):file;
    const hashes=[],step=state.chunk;
    status('Checking '+progress);
    for(let at=0;at<bytes.size;at+=step) hashes.push(await digest(await bytes.slice(at,at+step).arrayBuffer()));
    const token=await digest(new TextEncoder().encode(hashes.join('')));
    const id=draft.id;
    let {offset}=await api('begin',{id,token,name:file.name,size:bytes.size});
    while(offset<bytes.size) {
        status('Uploading '+progress+' · '+Math.floor(100*offset/bytes.size)+'%');
        const chunk=bytes.slice(offset,offset+step);
        const r=await api('chunk',chunk,{id,token,offset,hash:hashes[offset/step]});
        offset=r.offset;
    }
    await update('finish',{token});
}
async function prepare(list) {
    await save();
    for(const [i,source] of list.entries()) {
        status('Preparing audio '+(i+1)+' of '+list.length+'…');
        await update('prepare',{source});
    }
    status('Audio ready for review.');
}
$('dashboard').onclick=e=>{
    const button=e.target.closest('button');
    if(!button) return;
    run(async()=>{
        if(button.dataset.new) await create(button.dataset.new);
        else loadDraft((await api('open',null,{id:button.dataset.open})).draft);
    });
};
$('sections').onclick=e=>{
    if(e.target.dataset.section===undefined) return;
    section=Number(e.target.dataset.section);
    render();
};
$('mode').onchange=preview;
$('queue').onclick=e=>{const b=e.target.closest('button');if(b) heard(b.dataset.play);};
$('editor').oninput=e=>{
    if(['artist','title','kind'].includes(e.target.id)) {
        draft[e.target.id]=e.target.value;
        changed();preview();
        if(e.target.id==='kind') render();
    } else if(e.target.dataset.key) {
        const [obj,key]=locate(e.target.dataset.key);
        obj[key]=e.target.value;
        changed();preview();
    }
};
$('panel').onchange=e=>{
    if(e.target.id!=='files') return;
    const files=[...e.target.files];
    run(async()=>{
        await save();
        try {
            for(const [i,file] of files.entries()) await uploadOne(file,(i+1)+' of '+files.length+' · '+file.name);
            status('Private files saved.');
        } finally {render();}
    });
};
$('panel').onclick=e=>{
    const button=e.target.closest('button');
    if(!button) return;
    const a=button.dataset;
    if(a.dispatch) return run(async()=>{
        await save();
        stop();
        const args={id:draft.id,edition:a.dispatch};
        const desk=$('desk');
        const close=()=>{
            desk.hidden=true;
            desk.replaceChildren();
            $('editor').hidden=$('home').hidden=$('save').hidden=false;
            status();render();
        };
        const request=(op,body={})=>api(op,{...body,...args});
        const info=await request('dispatch');
        $('editor').hidden=$('home').hidden=$('save').hidden=true;
        desk.hidden=false;
        try {
            await window.Vp3Desk.open(desk,{info,request,close,status,escape,uuid,
                factoryURL:unit=>url('factory',{...args,unit})});
        } catch(e) {close();throw e;}
    });
    if(button.id==='pick') return $('files').click();
    if(a.play) return heard(a.play);
    if(a.move || a.repeat || a.remove || a.part || ['addField','hold'].includes(button.id)) return changePosition(button);
    run(async()=>{
        if(button.id==='choose') return library();
        if(a.prepare || button.id==='prepareAll') {
            try {await prepare(a.prepare?[a.prepare]:active().filter(s=>!draft.files[s].preview));} finally {render();}
            return;
        }
        if(button.id==='build') {
            if(!$('rights').checked) throw Error('Confirm your rights and the prepared audio first.');
            await save();
            status('Building and verifying the private file…');
            await update('build',{rights:true,approved:Object.fromEntries(active().map(s=>[s,draft.files[s].preview.digest]))});
            render();status('Review the exact edition before freezing.');
            $('reviewBuilt').scrollIntoView({block:'center'});
        } else if(button.id==='freeze') {
            if(!$('confirm').checked) throw Error('Confirm this specific edition to freeze it.');
            await update('freeze',{confirm:true,digest:draft.candidate.digest});
            render();status('Frozen privately. No changes to the public catalog.');
            document.querySelector('.download')?.scrollIntoView({block:'center'});
        }
    });
};
$('close').onclick=()=>$('library').close();
$('attach').onclick=()=>{
    const selection=[...$('choices').querySelectorAll(':checked')].map(n=>items[n.value]);
    $('library').close();
    run(async()=>{
        await save();
        try {
            for(const row of selection) await update('import',{ref:row.id,name:row.title});
            status('Selected originals saved privately.');
        } finally {render();}
    });
};
$('save').onclick=()=>run(async()=>{await save();render();status('Draft saved.');});
$('home').onclick=()=>run(async()=>{
    await save();
    const next=new URL(location.href);
    next.searchParams.delete('draft');next.searchParams.delete('release');
    history.replaceState(null,'',next);
    await dashboard();
});
$('fork').onclick=()=>run(async()=>{
    const copy=await api('create',{from:draft.id,edit:remember(),request:uuid()});
    sessionStorage.removeItem(localKey());
    loadDraft(copy.draft,false);
    status('Saved your edits in a separate draft.');
});
$('reload').onclick=()=>run(async()=>loadDraft((await api('open',null,{id:draft.id})).draft,false));
run(async()=>{
    await dashboard();
    if(params.get('draft')) loadDraft((await api('open',null,{id:params.get('draft')})).draft);
    else if(release) await create('album',release);
});
})();
