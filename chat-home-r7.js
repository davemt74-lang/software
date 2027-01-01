// This module runs inside the owner-only, network-disabled Chat document.
// A provider may project a verified turn. It cannot promote a local draft or
// trigger model selection, commands, uploads or remote delivery.
class PrivateMainFeed {
  #scope;
  #grants = new Map();
  #rows = new Map();
  #versions = new Map();

  constructor({owner, agent, thread}) {
    if (![owner, agent, thread].every(v=>typeof v==='string' && /^\d+$/.test(v))
        || owner === '0' || thread === '0') throw new Error('Missing Main Feed scope');
    this.#scope = Object.freeze({owner,agent,thread});
  }

  // The caller supplies current authority independently from the turn.
  // Only page-owned channel references are registered here. A turn from
  // content, an event, a URL or another window can never issue a grant.
  channel({source,actor,origin,revision,enabled,authors}) {
    if (!['draft','cloud','phone','home'].includes(source) || typeof actor!=='string' || !actor
        || typeof origin!=='string' || !origin || !Number.isSafeInteger(revision) || revision<1
        || typeof enabled!=='boolean' || !Array.isArray(authors)) throw new Error('Invalid feed authority');
    const ref=JSON.stringify([source,actor]);
    const previous=this.#grants.get(ref);
    if (previous && revision<=previous.revision) return false;
    this.#grants.set(ref,{revision,origin,enabled,authors:new Set(authors)});
    // Retire the old visibility and read state before accepting a new grant.
    for (const [key,row] of this.#rows) if (row.ref===ref) this.#rows.delete(key);
    return true;
  }

  project(turn) {
    const {source,actor,origin,owner,agent,destination,id,author,revision,version,text}=turn;
    const ref=JSON.stringify([source,actor]);
    const grant=this.#grants.get(ref);
    if (!grant?.enabled || revision!==grant.revision || origin!==grant.origin || !grant.authors.has(author)
        || owner!==this.#scope.owner || agent!==this.#scope.agent || destination!==this.#scope.thread
        || typeof id!=='string' || !/^[a-zA-Z0-9_-]{1,96}$/.test(id)
        || typeof text!=='string' || text.length>6000 || !Number.isSafeInteger(version) || version<1
        || !['phone','owner','agent'].includes(author)) return false;
    // Owner takeover and the agent response compete for one response slot.
    // A delayed agent response can never overwrite an owner's response.
    const slot=source==='phone' && author!=='phone'?'reply':author;
    const key=JSON.stringify([ref,origin,destination,id,revision,slot]);
    const previous=this.#rows.get(key);
    if ((this.#versions.get(key) || 0)>=version || (previous?.author==='owner' && author==='agent')) return false;
    this.#versions.set(key,version);
    // Whitelist display fields. Never spread tool, title, grant or reaction data.
    const row={ref,source,id,author,text,read:author==='owner'||previous?.read===true};
    this.#rows.set(key,row);
    return true;
  }

  visible() { return [...this.#rows.values()].map(({source,id,author,text,read})=>({source,id,author,text,read})); }
  markRead() { for (const item of this.#rows.values()) item.read=true; }
  discard(id) {
    for (const [key,row] of this.#rows) if(row.source==='draft' && row.id===id) this.#rows.delete(key);
  }
  clear() { this.#rows.clear(); this.#grants.clear(); this.#versions.clear(); }
}

function mountHomeDraft({owner,agent,thread,history}) {
  const node=id=>document.getElementById(id);
  const text=node('text'), image=node('image'), hold=node('hold'), discard=node('clear');
  const status=node('status'), threadNode=node('thread');
  const feed=new PrivateMainFeed({owner,agent,thread});
  // An isolated page is one authority snapshot. No phone receiver, broadcast
  // channel or bearer capability is registered in a disconnected editor.
  const scope={owner,agent,origin:thread,destination:thread,actor:owner,revision:1};
  feed.channel({...scope,enabled:true,source:'cloud',authors:['owner','agent']});
  feed.channel({...scope,enabled:true,source:'draft',authors:['owner']});
  for(const {id,author,text} of history) feed.project({...scope,source:'cloud',id,author,text,version:1});
  history.length=0;
  const held=new Map();
  let cleared=false;
  let attachment=null;
  let nextId=0;
  const hasDraft=()=>Boolean(text.value || attachment || held.size);
  const describe=()=>{
    const prefix=held.size?held.size+' '+(held.size===1?'draft':'drafts')+' held in this tab. ':'';
    if(held.size>=24)return prefix+'Discard a draft to make room.';
    return prefix+(attachment?'Image selected. ':'')+'Nothing will be sent or saved.';
  };
  function update(message) {
    if(cleared)return;
    status.textContent=message||describe();
    hold.disabled=(!text.value.trim() && !attachment) || held.size>=24;
    discard.disabled=!text.value && !attachment;
    image.disabled=Boolean(attachment);
  }
  function resetEditor() {
    text.value=''; image.value=''; attachment=null; update();
  }
  function render() {
    if(cleared)return;
    const fragment=document.createDocumentFragment();
    for(const row of feed.visible()) {
      const item=document.createElement('article');
      if(row.author==='owner') item.dataset.owner='';
      const label=document.createElement('small');
      label.textContent=row.source==='draft'?'You · Held in this tab':(row.author==='agent'?'Agent':'You')+' · Cloud history';
      const body=document.createElement('p');
      body.textContent=row.text;
      item.append(label,body);
      if(row.source==='draft'){
        item.dataset.draft='';
        if(held.get(row.id)){
          const note=document.createElement('p');
          note.textContent='Image held locally';
          item.append(note);
        }
        const cancel=document.createElement('button');
        cancel.type='button';cancel.textContent='Discard draft';
        cancel.onclick=()=>{
          if(!confirm('Discard this draft and its image?'))return;
          held.delete(row.id);feed.discard(row.id);render();update();
        };
        item.append(cancel);
      }
      fragment.append(item);
    }
    if(!fragment.childNodes.length){
      const empty=document.createElement('p');
      empty.textContent='No recent plain text to display. Phone replies and tools stay in Cloud Chat.';
      fragment.append(empty);
    }
    threadNode.replaceChildren(fragment);
    threadNode.scrollTop=threadNode.scrollHeight;
    feed.markRead();
  }

  function attach(files) {
    const file=files?.[0];
    if(cleared || !file)return;
    if(attachment || files.length!==1 || !['image/png','image/jpeg','image/webp'].includes(file.type)
        || file.size<=0 || file.size>8*1024*1024) {
      update('Add one PNG, JPEG or WebP image up to 8 MB. Your current draft is unchanged.');return;
    }
    // Hold the original reference. No decoding, thumbnails, upload, captions or OCR.
    attachment=file; update();
  }
  window.addEventListener('dragover',event=>event.preventDefault());
  window.addEventListener('drop',event=>{ event.preventDefault();attach(event.dataTransfer?.files); });
  window.addEventListener('paste',event=>{
    if(event.clipboardData?.files?.length){event.preventDefault();attach(event.clipboardData.files);}
  });
  image.onchange=()=>{attach(image.files); image.value='';};
  text.oninput=()=>update();
  hold.onclick=()=>{
    if(cleared || hold.disabled)return;
    const id='draft-'+(++nextId);
    if(!feed.project({...scope,source:'draft',id,author:'owner',version:1,text:text.value})) {
      update('Unable to hold this draft. Your text is still in the editor.');return;
    }
    held.set(id,attachment);resetEditor();render();text.focus();
  };
  discard.onclick=()=>{if(confirm('Discard the current text and image?'))resetEditor();};
  const guard=event=>{if(hasDraft()){event.preventDefault();event.returnValue=true;}};
  window.addEventListener('beforeunload',guard);
  node('return').onclick=event=>{
    if(!hasDraft())return;
    event.preventDefault();
    if(confirm('Return to Cloud Chat and discard every private draft in this tab?')){
      wipe();
      location.replace(node('return').href);
    }
  };
  function wipe(){
    if(cleared)return;
    cleared=true;
    resetEditor();held.clear();feed.clear();threadNode.replaceChildren();
    text.disabled=image.disabled=hold.disabled=discard.disabled=true;
    window.removeEventListener('beforeunload',guard);
    status.textContent='Private drafts cleared. Reopen Main Feed to start again.';
  }
  for(const event of ['pagehide','stonefellow:logout','stonefellow:session-expired','vp3:participant-selection-changed']){
    window.addEventListener(event,wipe);
  }
  window.addEventListener('pageshow',event=>{if(event.persisted){wipe();location.reload();}});
  // Do not restore a browser-populated value after history navigation.
  resetEditor();render();text.disabled=false;
}
