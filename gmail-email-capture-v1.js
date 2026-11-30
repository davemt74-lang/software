(() => {
  'use strict';
  if (window.VP3GmailEmailCaptureV1) return;
  const views = new Set();
  const node = (tag, text = '', cls = '') => {const el=document.createElement(tag);el.textContent=text;if(cls)el.className=cls;return el;};
  const bounded = (value, max) => Array.from(String(value ?? '')).slice(0,max).join('');
  const contextWords=value=>bounded(value,30000)
    .replace(/\b(?:[a-z][a-z\d+.-]*:\/\/|www\.)\S+|\b(?:mailto|tel|sms|javascript|data):\S+|\b\S+@\S+\b/gi,' ').toLowerCase();
  const uuid = () => crypto.randomUUID().replaceAll('-','');
  function scope() {
    const cfg=window.VP3_CHAT_EMAIL_V1,live=window.STONEFELLOW_CHAT;
    const chat=window.STONEFELLOW_CHAT_CONTINUITY_V87||window.STONEFELLOW_CHAT_CONTINUITY;
    const conversation=Number(chat?.conversationId?.()),agent=Number(cfg?.agentId);
    if (!cfg?.captureEndpoint||!cfg.csrf||String(live?.userId)!==String(cfg.ownerKey)||Number(live?.agentId||0)!==agent
      ||Number(chat?.agentId?.()??agent)!==agent||chat?.isRestoring?.()||chat?.isReady?.()===false
      ||window.VP3ParticipantContinuity?.selectedContext?.()||!Number.isSafeInteger(conversation)||conversation<1) return null;
    return {owner_key:String(cfg.ownerKey),agent_id:agent,conversation_id:conversation,csrf_token:cfg.csrf};
  }
  const signature = value => JSON.stringify(value);
  const dateLabel = value => {
    if(typeof value!=='string'||!/^\d{4}-\d\d-\d\dT\d\d:\d\d$/.test(value))return '';
    const [y,m,d,h,min]=value.split(/[-T:]/).map(Number);
    return new Date(Date.UTC(y,m-1,d,h,min)).toLocaleString(undefined,{timeZone:'UTC',dateStyle:'medium',timeStyle:'short'});
  };
  const intersects = (a,b) => a.right>b.left&&a.left<b.right&&a.bottom>b.top&&a.top<b.bottom;
  const quoteText = value => String(value ?? '').replace(/\s+/gu,' ').trim();
  // Keep DOM positions with a whitespace-normalized quote, so a highlight follows
  // the original passage when the reader reflows instead of retaining old pixels.
  function textIndex(body) {
    const doc=body.ownerDocument,walker=doc.createTreeWalker(body,NodeFilter.SHOW_TEXT),points=[];
    const blocks='address,article,aside,blockquote,dd,div,dt,figcaption,h1,h2,h3,h4,h5,h6,li,p,pre,section,td,th';
    let text='',current,previousBlock=null,scanned=0;
    while((current=walker.nextNode())&&scanned++<12000&&text.length<500000){
      const parent=current.parentElement;if(!parent||parent.closest('script,style,noscript,template,[hidden]'))continue;
      const style=doc.defaultView.getComputedStyle(parent);if(style.visibility==='hidden'||style.display==='none'||style.opacity==='0')continue;
      const test=doc.createRange();test.selectNodeContents(current);if(!test.getClientRects().length)continue;
      const block=parent.closest(blocks)||body;
      if(text&&block!==previousBlock&&!text.endsWith(' ')){text+=' ';points.push({node:current,start:0,end:0});}
      previousBlock=block;
      for(let i=0;i<current.textContent.length&&text.length<500000;i++){
        const ch=current.textContent[i],space=/\s/u.test(ch);
        if(space&&(!text||text.endsWith(' ')))continue;
        text+=space?' ':ch;points.push({node:current,start:i,end:i+1});
      }
    }
    if(text.endsWith(' ')){text=text.slice(0,-1);points.pop();}
    return {text,range(start,end){
      const a=points[start],b=points[end-1];if(!a||!b||end<=start)return null;
      const range=doc.createRange();range.setStart(a.node,a.start);range.setEnd(b.node,b.end);return range;
    }};
  }
  function quoteMatches(index,anchor) {
    if(!anchor||typeof anchor.exact!=='string'||!anchor.exact||anchor.exact.length>12000)return [];
    const exact=anchor.exact,positions=[];let at=0;
    while(positions.length<100&&(at=index.text.indexOf(exact,at))!==-1){
      const end=at+exact.length;
      if((!anchor.prefix||index.text.slice(Math.max(0,at-anchor.prefix.length),at)===anchor.prefix)
        &&(!anchor.suffix||index.text.slice(end,end+anchor.suffix.length)===anchor.suffix))positions.push(at);
      at=end;
    }
    return positions;
  }
  function selectedText(body,rect) {
    const doc=body.ownerDocument,walker=doc.createTreeWalker(body,NodeFilter.SHOW_TEXT),parts=[];
    let scanned=0,characters=0,total=0,current;
    while ((current=walker.nextNode())&&scanned++<12000&&total<6000) {
      if (!current.textContent.trim()||current.parentElement?.closest('script,style,noscript,template,[hidden]')) continue;
      const parent=current.parentElement,style=doc.defaultView.getComputedStyle(parent);
      if (style.visibility==='hidden'||style.display==='none'||style.opacity==='0') continue;
      const whole=doc.createRange();whole.selectNodeContents(current);
      if (![...whole.getClientRects()].some(box=>intersects(box,rect))) continue;
      // Intersect characters, rather than copying an entire paragraph touching an edge.
      let text='';const value=current.textContent;
      for (let i=0;i<value.length&&total+text.length<6000&&characters++<50000;i++) {
        const range=doc.createRange();range.setStart(current,i);range.setEnd(current,i+1);
        if ([...range.getClientRects()].some(box=>intersects(box,rect))) text+=value[i];
      }
      if (text.trim()) {parts.push(text.trim());total+=text.length;}
    }
    return bounded(parts.join('\n'),6000);
  }
  function mount({root,toolbar,content,body,frame,message,source,isCurrent=()=>true}) {
    const captured=scope();
    if (!captured||!root||!body||typeof source!=='string'||source.length>6000||!/^[a-f0-9]+$/.test(source)) return null;
    let endpoint;try {endpoint=new URL(window.VP3_CHAT_EMAIL_V1.captureEndpoint,location.href);if(endpoint.origin!==location.origin||endpoint.username||endpoint.password) return null;}catch{return null;}
    const life=new AbortController(),key=signature(captured),doc=body.ownerDocument,sourceDialog=root.closest('dialog');
    let disposed=false,drag=null,region=null,selection='',photo='',anchor=null,generation=0,busy=false,stream=null,analysis=null,analysisRequest=null,poll=0,currentActions=[],historyCursor=null;
    let pendingNative=null,skipClickUntil=0,highlightCursor=null,highlightLoad=0,historyView=0,annotationAttempt=null,snapRun=0,snapActive=0;
    const savedHighlights=new Map(),view=frame?'formatted':'plain';
    const current=()=>!disposed&&root.isConnected&&root.getClientRects().length>0&&(!sourceDialog||sourceDialog.open)&&signature(scope())===key&&isCurrent();
    const button=(label,fn)=>{const el=node('button',label);el.type='button';el.addEventListener('click',event=>{if(event.isTrusted&&current())void fn(event);});return el;};
    const status=node('span','','vp3-email-capture-status');status.setAttribute('role','status');
    const actions=button('Email actions',()=>{if(!useNativeSelection(pendingNative)&&!region&&!selection)useWholeText();pendingNative=null;openPreview();});
    const recent=button('Recent analyses',()=>{openPreview();void loadHistory();});
    const annotations=button('Saved annotations',()=>{openPreview();void loadHighlights(null,true);});
    toolbar.append(actions,annotations,recent,status);
    actions.addEventListener('pointerdown',()=>{pendingNative=readNativeSelection();},{signal:life.signal});
    content.classList.add('vp3-email-capture-host');
    const highlights=node('div','','vp3-email-saved-highlights'),box=node('div','','vp3-email-capture-box');
    const dimensions=node('span','','vp3-email-capture-dimensions');box.append(dimensions);
    highlights.setAttribute('aria-hidden','true');box.setAttribute('aria-hidden','true');box.hidden=true;content.append(highlights,box);
    body.classList.add('vp3-email-capture-surface');
    const surfaceStyle=doc.createElement('style');
    surfaceStyle.textContent='.vp3-email-capture-surface{cursor:crosshair!important}.vp3-email-capture-surface a{cursor:pointer!important}.vp3-email-capture-surface[data-vp3-capturing],.vp3-email-capture-surface[data-vp3-capturing] *{user-select:none!important;-webkit-user-select:none!important;cursor:crosshair!important}';
    (doc.head||body).append(surfaceStyle);
    const menu=node('div','','vp3-email-capture-menu');menu.hidden=true;menu.setAttribute('role','menu');menu.setAttribute('aria-label','Selected email actions');root.append(menu);
    const dialog=node('dialog','','vp3-email-capture-dialog');dialog.setAttribute('aria-label','Selected email area');
    const heading=node('header'),title=node('h2','Selected email area'),close=button('Close',()=>dialog.close());heading.append(title,close);
    const origin=node('p',bounded(message.subject||'(No subject)',500)+(message.from?' · '+bounded(message.from,500):''),'vp3-email-capture-origin');
    const selected=node('textarea');selected.rows=5;selected.maxLength=6000;selected.setAttribute('aria-label','Selected email text');
    const image=node('img');image.alt='Captured email area';image.hidden=true;
    const output=node('section','','vp3-email-capture-result'),notice=node('p','','vp3-email-capture-notice');notice.setAttribute('role','status');
    const controls=node('div','','vp3-email-capture-actions'),formHost=node('section'),completed=node('section','','vp3-email-capture-completed');
    const history=node('section','','vp3-email-capture-history');history.hidden=true;
    const back=button('Back to email',()=>{dialog.close();root.scrollIntoView({block:'nearest'});});
    const annotationSettings=node('a','Annotation settings');const settingsUrl=new URL(location.href);settingsUrl.searchParams.set('specialist','annotation');settingsUrl.searchParams.delete('annotation_history');annotationSettings.href=settingsUrl.href;annotationSettings.target='_blank';annotationSettings.rel='noopener noreferrer';
    dialog.append(heading,origin,annotationSettings,back,selected,image,notice,output,history,controls,completed,formHost);root.append(dialog);
    let lastFocus=null;
    const say=text=>{if(current()){status.textContent=text;notice.textContent=text;}};
    const snapshot=()=>({generation,text:selection,photo});
    const matches=s=>current()&&s.generation===generation&&s.text===selection&&s.photo===photo;
    function clearAttempt() {clearTimeout(poll);poll=0;analysis=analysisRequest=null;currentActions=[];output.replaceChildren();completed.replaceChildren();formHost.replaceChildren();history.hidden=true;history.replaceChildren();historyCursor=null;}
    function changed() {generation++;historyView++;annotationAttempt=null;clearAttempt();}
    function localRect(rect) {
      const base=content.getBoundingClientRect();return {x:rect.left-base.left,y:rect.top-base.top,width:rect.width,height:rect.height};
    }
    function viewportRect() {
      if (!region) return null;const base=content.getBoundingClientRect();
      return {left:base.left+region.x,top:base.top+region.y,right:base.left+region.x+region.width,bottom:base.top+region.y+region.height,width:region.width,height:region.height};
    }
    const fullyVisible=()=>{const r=viewportRect();return r&&r.left>=0&&r.top>=0&&r.right<=innerWidth&&r.bottom<=innerHeight;};
    function paint(rect) {
      region=localRect(rect);box.hidden=false;
      Object.assign(box.style,{left:region.x+'px',top:region.y+'px',width:region.width+'px',height:region.height+'px'});
      dimensions.textContent=Math.round(region.width)+' × '+Math.round(region.height);
    }
    function bodyRect(rect) {
      if (!frame) return rect;
      const f=frame.getBoundingClientRect();return {left:rect.left-f.left,top:rect.top-f.top,right:rect.right-f.left,bottom:rect.bottom-f.top};
    }
    function outerRect(rect) {
      const f=frame?.getBoundingClientRect(),left=rect.left+(f?.left||0),top=rect.top+(f?.top||0);
      return {left,top,right:left+rect.width,bottom:top+rect.height,width:rect.width,height:rect.height};
    }
    const surfaceRect=()=>outerRect(body.getBoundingClientRect());
    function makeAnchor(rect,text) {
      const value={version:1},surface=surfaceRect(),exact=quoteText(text),index=exact?textIndex(body):null;
      if(index){
        const candidates=quoteMatches(index,{exact});let start=candidates.length===1?candidates[0]:null;
        if(start===null&&rect){
          const matched=candidates.filter(at=>{
            const r=outerRect(index.range(at,at+exact.length).getBoundingClientRect());
            return intersects(r,rect)&&Math.abs(r.top-rect.top)<Math.max(5,r.height);
          });
          if(matched.length===1)start=matched[0];
        }
        if(start!==null){const end=start+exact.length;value.text={exact,prefix:Array.from(index.text.slice(0,start)).slice(-128).join(''),suffix:Array.from(index.text.slice(end)).slice(0,128).join(''),start,end};}
      }
      if(rect&&surface.width>0&&surface.height>0){
        const left=Math.max(surface.left,rect.left),top=Math.max(surface.top,rect.top),right=Math.min(surface.right,rect.right),bottom=Math.min(surface.bottom,rect.bottom);
        if(right>left&&bottom>top)value.region={x:left-surface.left,y:top-surface.top,width:right-left,height:bottom-top,body_width:surface.width,body_height:surface.height,view};
      }
      return value.text||value.region?value:null;
    }
    function anchorRects(value,index=null) {
      if(!value||value.version!==1)return [];
      if(value.text){
        index??=textIndex(body);let matches=quoteMatches(index,value.text);
        // HTML and plain MIME bodies can have different surrounding whitespace
        // or punctuation. A unique exact quote is still safe to restore.
        if(!matches.length){const exact=quoteMatches(index,{exact:value.text.exact});if(exact.length===1)matches=exact;}
        // Context must identify one occurrence; never attach a saved note to an
        // arbitrary repeated phrase just because it happens to be first.
        let start=matches.length===1?matches[0]:null;
        if(matches.length>1&&value.region?.view===view&&matches.includes(value.text.start)&&value.text.end===value.text.start+value.text.exact.length)start=value.text.start;
        if(start===null)return [];
        const range=index.range(start,start+value.text.exact.length);if(!range)return [];
        const rects=[...range.getClientRects()].filter(r=>r.width>0&&r.height>0);
        return (rects.length>80?[range.getBoundingClientRect()]:rects).map(outerRect);
      }
      const r=value.region,surface=surfaceRect();
      if(!r||r.view!==view||![r.x,r.y,r.width,r.height,r.body_width,r.body_height].every(Number.isFinite)
        ||r.width<=0||r.height<=0||r.x<0||r.y<0||Math.abs(surface.width-r.body_width)>1||Math.abs(surface.height-r.body_height)>1
        ||r.x+r.width>surface.width+1||r.y+r.height>surface.height+1)return [];
      return [{left:surface.left+r.x,top:surface.top+r.y,right:surface.left+r.x+r.width,bottom:surface.top+r.y+r.height,width:r.width,height:r.height}];
    }
    function restoreHighlight(value) {
      const rects=anchorRects(value);region=null;box.hidden=true;
      if(!rects.length)return false;
      const left=Math.min(...rects.map(r=>r.left)),top=Math.min(...rects.map(r=>r.top)),right=Math.max(...rects.map(r=>r.right)),bottom=Math.max(...rects.map(r=>r.bottom));
      paint({left,top,right,bottom,width:right-left,height:bottom-top});return true;
    }
    function paintHighlights() {
      if(!current())return;highlights.replaceChildren();const index=textIndex(body);let count=0;
      for(const saved of savedHighlights.values())for(const rect of anchorRects(saved.anchor,index)){
        if(count++>=400)return;
        const mark=node('span','','vp3-email-saved-highlight'),local=localRect(rect);
        mark.dataset.captureId=saved.id;
        Object.assign(mark.style,{left:local.x+'px',top:local.y+'px',width:local.width+'px',height:local.height+'px'});highlights.append(mark);
      }
    }
    function selectRect(rect) {
      changed();photo='';image.hidden=true;image.removeAttribute('src');paint(rect);
      selection=selectedText(body,bodyRect(rect));selected.value=selection;anchor=makeAnchor(rect,selection);
      say(selection?'Email area selected. Right-click it or choose Email actions.':'Photo area selected. Choose Snap photo to capture it.');
    }
    function useWholeText() {
      changed();selection=bounded(body.innerText||message.body||'',6000);selected.value=selection;photo='';region=null;box.hidden=true;anchor=makeAnchor(null,selection);
    }
    function readNativeSelection() {
      const sel=doc.getSelection();
      if(!sel||sel.isCollapsed||!sel.rangeCount||!body.contains(sel.anchorNode)||!body.contains(sel.focusNode))return null;
      const text=bounded(sel.toString(),6000);if(!text.trim())return null;
      return {text,rect:outerRect(sel.getRangeAt(0).getBoundingClientRect())};
    }
    function useNativeSelection(pending=null) {
      const native=readNativeSelection()||pending;if(!native)return false;
      const nextAnchor=makeAnchor(native.rect,native.text);
      if(selection===native.text&&anchor&&signature(anchor)===signature(nextAnchor))return true;
      changed();selection=native.text;selected.value=selection;photo='';image.hidden=true;image.removeAttribute('src');paint(native.rect);anchor=nextAnchor;return true;
    }
    const pointerPoint=event=>{const f=frame?.getBoundingClientRect();return {x:event.clientX+(f?.left||0),y:event.clientY+(f?.top||0)};};
    const dragRect=event=>{
      const base=surfaceRect(),a=drag,p=pointerPoint(event);
      const x=Math.max(base.left,Math.min(base.right,p.x)),y=Math.max(base.top,Math.min(base.bottom,p.y));
      return {left:Math.min(a.x,x),top:Math.min(a.y,y),right:Math.max(a.x,x),bottom:Math.max(a.y,y),width:Math.abs(x-a.x),height:Math.abs(y-a.y)};
    };
    function cancelDrag() {
      if(!drag)return;const before=drag.before,id=drag.id;drag=null;body.removeAttribute('data-vp3-capturing');
      if(body.hasPointerCapture?.(id))body.releasePointerCapture(id);
      region=before;box.hidden=!region;if(region){const r=viewportRect();paint(r);}
    }
    body.addEventListener('pointerdown',event=>{
      if(!event.isTrusted||!current()||busy||event.button!==0||event.isPrimary===false||event.pointerType==='touch'||event.shiftKey||event.ctrlKey||event.metaKey||event.altKey)return;
      const p=pointerPoint(event),bounds=surfaceRect();pendingNative=null;
      drag={id:event.pointerId,x:Math.max(bounds.left,Math.min(bounds.right,p.x)),y:Math.max(bounds.top,Math.min(bounds.bottom,p.y)),active:false,before:region};
    },{signal:life.signal});
    body.addEventListener('dragstart',event=>{if(drag&&current())event.preventDefault();},{signal:life.signal});
    doc.addEventListener('pointermove',event=>{
      if(!drag||event.pointerId!==drag.id||!current())return;
      if(!(event.buttons&1)){cancelDrag();return;}
      const rect=dragRect(event);if(!drag.active&&Math.max(rect.width,rect.height)<4)return;
      if(!drag.active){drag.active=true;body.setAttribute('data-vp3-capturing','');doc.getSelection()?.removeAllRanges();try{body.setPointerCapture(event.pointerId);}catch{}}
      event.preventDefault();paint(rect);
    },{signal:life.signal});
    doc.addEventListener('pointerup',event=>{
      if(!drag||event.pointerId!==drag.id)return;
      const rect=dragRect(event),active=drag.active,id=drag.id,before=drag.before;drag=null;body.removeAttribute('data-vp3-capturing');
      if(body.hasPointerCapture?.(id))body.releasePointerCapture(id);
      if(!active)return;event.preventDefault();skipClickUntil=performance.now()+500;
      if(rect.width<4||rect.height<4){region=before;box.hidden=!region;if(region)paint(viewportRect());return;}
      selectRect(rect);openMenu(rect.right+8,rect.bottom+8);
    },{signal:life.signal});
    for(const name of ['pointercancel','lostpointercapture'])body.addEventListener(name,()=>cancelDrag(),{signal:life.signal});
    doc.defaultView.addEventListener('blur',()=>cancelDrag(),{signal:life.signal});
    doc.addEventListener('click',event=>{
      if(event.isTrusted&&event.detail>0&&performance.now()<skipClickUntil){skipClickUntil=0;event.preventDefault();event.stopImmediatePropagation();}
    },{capture:true,signal:life.signal});
    doc.addEventListener('keydown',event=>{if(event.key==='Escape'&&drag){event.preventDefault();cancelDrag();say('Selection cancelled.');}},{signal:life.signal});
    selected.addEventListener('input',()=>{if(busy)return;selection=bounded(selected.value,6000);anchor=makeAnchor(null,selection);region=null;box.hidden=true;changed();say(selection.trim()?'Selected text updated. Choose an action.':'Select text or a photo in this email.');refreshControls();});
    function contextMenu(event) {
      if (!event.isTrusted||!current()||busy||drag?.active) return;
      if(useNativeSelection()) {
        // The toolbar and context menu use the same exact native selection.
      } else if(event.target.closest?.('img')&&body.contains(event.target)) {
        selectRect(outerRect(event.target.getBoundingClientRect()));
      } else if(!region&&!selection) return;
      event.preventDefault();const f=frame?.getBoundingClientRect();openMenu(event.clientX+(f?.left||0),event.clientY+(f?.top||0));
    }
    body.addEventListener('contextmenu',contextMenu,{signal:life.signal});
    const registry=[
      {id:'history',label:'Saved analyses',run:()=>loadHistory()},
      {id:'annotate',label:'Save annotation',run:()=>showAnnotationForm()},
      {id:'text',label:'Analyze text (uses AI)',run:()=>analyze('text')},
      {id:'snap',label:'Snap photo',run:event=>snap(event)},
      {id:'photo',label:'Analyze photo (uses AI)',run:()=>analyze('photo')},
      {id:'calendar',label:'Add to calendar',run:()=>showForm('calendar')},
      {id:'reminder',label:'Set reminder',run:()=>showForm('reminder')},
      {id:'task',label:'Save as task',run:()=>showForm('task')},
      {id:'chat',label:'Send finding to Chat',run:()=>showForm('chat')},
      {id:'research',label:'Research product in Chat',run:()=>showForm('research')},
      {id:'amazon',label:'Search Amazon',run:()=>showForm('amazon')},
    ];
    const annotationPolicy=()=>window.VP3SpecialistManagement?.snapshot?.()?.state?.specialists?.find(s=>s.id==='annotation');
    const available=id=>!(['text','photo'].includes(id)&&annotationPolicy()?.allowed===false||id==='text'&&!selection.trim()||id==='photo'&&!photo||id==='snap'&&!region);
    const disabled=id=>busy||!available(id);
    const actionViewId=uuid();
    function suggestedActions() {
      const ready=analysis?.state==='ready'?analysis.result:null;
      // Rank this selection locally. URLs, account data and other emails are not inputs.
      const text=contextWords([selection,typeof ready?.extracted_text==='string'?ready.extracted_text:''].join('\n'));
      const month='(?:jan(?:uary)?|feb(?:ruary)?|mar(?:ch)?|apr(?:il)?|may|jun(?:e)?|jul(?:y)?|aug(?:ust)?|sep(?:tember)?|oct(?:ober)?|nov(?:ember)?|dec(?:ember)?)';
      const day='(?:0?[1-9]|[12]\\d|3[01])(?:st|nd|rd|th)?';
      const analyzedDate=Array.isArray(ready?.dates)&&ready.dates.some(d=>typeof d?.start_local==='string'&&/^\d{4}-\d\d-\d\dT\d\d:\d\d$/.test(d.start_local));
      const dated=analyzedDate||new RegExp('\\b(?:'+month+'\\.?\\s+'+day+'|'+day+'\\s+'+month+')\\b','i').test(text)
        ||/\b\d{4}-(?:0[1-9]|1[0-2])-(?:0[1-9]|[12]\d|3[01])\b/.test(text)
        ||/\b(?:today|tomorrow|tonight|monday|tuesday|wednesday|thursday|friday|saturday|sunday|next\s+(?:week|month))\b/.test(text)
        ||/\b(?:[1-9]|1[0-2])(?::[0-5]\d)?\s?(?:a\.?m\.?|p\.?m\.?)\b/.test(text)
        ||/\b(?:on|by|before|due)\s+(?:[0-2]?\d|3[01])[/.](?:[0-2]?\d|3[01])(?:[/.]\d{2,4})?\b/.test(text);
      const analyzedProduct=typeof ready?.product_query==='string'&&contextWords(ready.product_query).trim()!=='';
      const product=analyzedProduct||/\b(?:product|sku|part\s+(?:number|no)|buy|shop|shopping|price|coupon|discount|camera|laptop|headphones|earbuds|tablet|monitor|printer|microphone|speaker|keyboard|mattress|blender|espresso\s+machine)\b/.test(text)
        ||/\b(?:phone|shoes?|jacket|sofa)\b/.test(text)&&/(?:[$€£]\s?\d|\b\d[\d.,]*\s?(?:usd|eur|gbp)\b)/.test(text);
      const task=/\b(?:please|could\s+you|can\s+you|(?:i|we|you)\s+(?:need|have)\s+to|remember\s+to|don['’]t\s+forget|do\s+not\s+forget|follow[ -]?up)\b/.test(text)
        ||/\b(?:send|submit|complete|finish|review|approve|confirm|renew|pay|reply|respond|schedule|book)\s+(?:the|this|that|your|my|our|a|an|to|by)\b/.test(text);
      const reminder=/\b(?:remind(?:er)?|remember\s+to|don['’]t\s+forget|do\s+not\s+forget|deadline)\b/.test(text);
      const ranked=new Map();
      const add=(id,score,reason)=>{if(available(id)&&(!ranked.has(id)||ranked.get(id).score<score))ranked.set(id,{id,score,reason});};
      if(!ready){
        if(photo)add('photo',120,'Read the captured photo');
        else if(region&&!selection.trim()&&navigator.mediaDevices?.getDisplayMedia&&window.CropTarget?.fromElement)add('snap',120,'Capture the selected image area');
        add('text',40,'Understand the selected text');
      }
      if(dated){add('calendar',100,analyzedDate?'Dates from the analysis':'Date or time in the selection');add('reminder',75,'Follow up on this date');}
      if(product){add('research',95,analyzedProduct?'Product from the analysis':'Product details in the selection');add('amazon',85,'Search for this product');}
      if(task){add('task',105,'Request or follow-up in the selection');add('reminder',80,'Choose when to follow up');}
      if(reminder)add('reminder',115,'Reminder or deadline in the selection');
      if(ready)add('chat',45,'Share the reviewed finding in this Chat');
      if(!ranked.size)add('history',20,'Reopen a saved analysis');
      return [...ranked.values()].sort((a,b)=>b.score-a.score||registry.findIndex(x=>x.id===a.id)-registry.findIndex(x=>x.id===b.id)).slice(0,3);
    }
    function renderActions(host,forMenu=false) {
      const suggested=suggestedActions(),ids=new Set(suggested.map(x=>x.id));
      host.replaceChildren();
      const group=(label,items,recommended)=>{
        if(!items.length)return;
        const section=node('div','','vp3-email-capture-action-group'),heading=node('p',label,'vp3-email-capture-action-heading'),itemsHost=node('div','','vp3-email-capture-action-items');
        section.dataset.actionGroup=recommended?'suggested':'other';
        if(forMenu){section.setAttribute('role','group');section.setAttribute('aria-label',label);heading.setAttribute('role','presentation');}
        section.append(heading,itemsHost);host.append(section);
        for(const item of items){
          const action=registry.find(x=>x.id===item.id),el=button(action.label,event=>{
            menu.hidden=true;if(action.id!=='snap')openPreview();void action.run(event);
          });
          el.dataset.emailCaptureAction=action.id;el.disabled=disabled(action.id);if(forMenu)el.setAttribute('role','menuitem');
          if(recommended){
            el.dataset.suggested='true';el.setAttribute('aria-label',action.label);
            const reason=node('small',item.reason,'vp3-email-capture-action-reason');reason.id=actionViewId+'-'+(forMenu?'menu':'dialog')+'-'+action.id;
            el.setAttribute('aria-describedby',reason.id);el.append(reason);
          }
          itemsHost.append(el);
        }
      };
      group('Suggested actions',suggested,true);
      group(suggested.length?'Other actions':'Email actions',registry.filter(x=>!ids.has(x.id)),false);
    }
    function refreshControls(){renderActions(controls);selected.disabled=busy;actions.disabled=busy;recent.disabled=busy;annotations.disabled=busy;for(const b of history.querySelectorAll('button'))b.disabled=busy;}
    function openPreview() {
      if(!current())return;menu.hidden=true;selected.value=selection;image.hidden=!photo;if(photo)image.src=photo;
      refreshControls();if(!dialog.open){lastFocus=document.activeElement;dialog.showModal();}
    }
    function openMenu(x,y) {
      if(!current())return;renderActions(menu,true);menu.hidden=false;menu.scrollTop=0;
      menu.style.left=Math.max(8,Math.min(x,innerWidth-menu.offsetWidth-8))+'px';
      menu.style.top=Math.max(8,Math.min(y,innerHeight-menu.offsetHeight-8))+'px';
      menu.querySelector('button:not(:disabled)')?.focus();
    }
    menu.addEventListener('keydown',event=>{
      if(!['ArrowDown','ArrowUp','Home','End','Escape'].includes(event.key))return;event.preventDefault();
      if(event.key==='Escape'){menu.hidden=true;actions.focus();return;}
      const items=[...menu.querySelectorAll('button:not(:disabled)')],index=items.indexOf(document.activeElement);
      items[event.key==='Home'?0:event.key==='End'?items.length-1:(index+(event.key==='ArrowUp'?-1:1)+items.length)%items.length]?.focus();
    });
    document.addEventListener('pointerdown',event=>{if(!menu.contains(event.target))menu.hidden=true;},{signal:life.signal});
    document.addEventListener('keydown',event=>{if(event.key==='Escape'){menu.hidden=true;if(drag)cancelDrag();}},{signal:life.signal});
    dialog.addEventListener('close',()=>{menu.hidden=true;lastFocus?.isConnected&&lastFocus.focus({preventScroll:true});});
    if(doc!==document)doc.addEventListener('pointerdown',()=>{menu.hidden=true;},{signal:life.signal});
    async function request(action,fields={},timeout=25000) {
      if(!current())throw Error('The selected email changed.');
      const control=new AbortController(),stop=()=>control.abort();life.signal.addEventListener('abort',stop,{once:true});
      const timer=setTimeout(stop,timeout);
      try {
        const response=await fetch(endpoint.href,{method:'POST',credentials:'same-origin',cache:'no-store',redirect:'error',signal:control.signal,
          headers:{'Content-Type':'application/json'},body:JSON.stringify({...fields,...captured,action,source_ref:source})});
        const data=await response.json().catch(()=>null);if(!current())throw Error('The selected email changed.');
        if(!response.ok||data?.ok!==true){
          const error=Error(data?.error||'The email action could not be completed.');error.status=response.status;
          if([401,403,409,419].includes(response.status)){
            entry.accessRevoked=true;
            destroy();root.append(node('p',error.message+' Reopen the original email.','vp3-email-capture-notice'));
          }
          throw error;
        }
        return data;
      } finally {clearTimeout(timer);life.signal.removeEventListener('abort',stop);}
    }
    const timezone=()=>{try{return Intl.DateTimeFormat().resolvedOptions().timeZone||'UTC';}catch{return 'UTC';}};
    function receiptNode(value) {
      const item=node('article','','vp3-email-capture-receipt');
      const kind=({calendar:'Calendar event',reminder:'Reminder',task:'Task',chat:'Chat message'})[value.kind]||'Saved action';
      const status=bounded(value.status,40).replaceAll('_',' ');
      item.append(node('strong',bounded(value.title||'Saved action',240)),node('p',`${kind} #${Number(value.record_id)||0} · ${status.charAt(0).toUpperCase()+status.slice(1)}`));
      if(value.available!==true)return item;
      if(value.detail){const details=node('details');details.append(node('summary','View saved '+bounded(value.kind,12)),node('p',bounded(value.detail,10000)));item.append(details);}
      if(typeof value.href==='string'){
        try{const target=new URL(value.href,location.href);if(target.origin===location.origin&&!target.username&&!target.password){
          const link=node('a',value.kind==='calendar'?'Open calendar event':'Open Chat');link.href=target.href;link.target='_blank';link.rel='noopener noreferrer';item.append(link);
        }}catch{}
      }
      if(value.kind==='reminder'&&window.VP3TaskNotes?.open)item.append(button('Open reminder list',()=>{
        dialog.close();sourceDialog?.close();window.VP3TaskNotes.open({kind:'reminders',id:0,view:'all',timezone:timezone()});
      }));
      return item;
    }
    function renderCompleted(values=[]) {
      currentActions=Array.isArray(values)?values.slice(0,40):[];completed.replaceChildren();
      if(currentActions.length){completed.append(node('h3','Saved actions'));for(const value of currentActions)completed.append(receiptNode(value));}
    }
    function keepHighlight(value) {
      if(!value||!/^[a-f0-9]{32}$/.test(value.id)||!['ready','saved'].includes(value.state))return;
      if(value.anchor||value.kind==='annotation')savedHighlights.set(value.id,value);
      paintHighlights();
    }
    async function loadHighlights(cursor=null,show=false) {
      if(!current())return;const attempt=++highlightLoad,s=snapshot(),viewIntent=show?++historyView:historyView;
      if(show){history.hidden=false;if(cursor===null){savedHighlights.clear();history.replaceChildren(node('h3','Saved annotations'),node('p','Loading saved annotations…'));}}
      try{
        const data=await request('highlights',cursor?{cursor}:{});
        if(!current()||attempt!==highlightLoad)return;
        const page=data.highlights;if(!page||!Array.isArray(page.items)||page.items.length>50)throw Error('Saved annotations could not be verified.');
        for(const item of page.items){
          if(!item||!/^[a-f0-9]{32}$/.test(item.id)||!['ready','saved'].includes(item.state))throw Error('Saved annotations could not be verified.');
          savedHighlights.set(item.id,item);
        }
        highlightCursor=typeof page.next_cursor==='string'?page.next_cursor:null;paintHighlights();
        if(!show||!matches(s)||viewIntent!==historyView)return;
        history.replaceChildren(node('h3','Saved annotations'));
        if(!savedHighlights.size)history.append(node('p','No saved annotations for this email in this Chat yet.'));
        for(const item of savedHighlights.values()){
          const row=node('article','','vp3-email-capture-history-item'),manual=item.kind==='annotation';
          row.append(node('strong',manual?'Your annotation':'Analyzed selection'),node('p',bounded(item.note||item.selected_text||'Saved email area',500)),button(manual?'Reopen annotation':'Reopen analysis',()=>restoreAnalysis(item.id)));
          history.append(row);
        }
        if(highlightCursor)history.append(button('More annotations',()=>loadHighlights(highlightCursor,true)));
        say('Saved annotations loaded. Choose one to reopen.');
      }catch(error){if(current()&&show&&matches(s)&&viewIntent===historyView){history.replaceChildren(node('h3','Saved annotations'),node('p',error.message));say(error.message);}}
    }
    function showAnnotationForm() {
      if(busy)return;historyView++;history.hidden=true;formHost.replaceChildren();const form=node('form'),label=node('label','Annotation note (optional)'),note=node('textarea'),info=node('p');
      note.rows=4;note.maxLength=4096;note.name='note';note.value=bounded(analysis?.note||'',4096);label.append(note);info.setAttribute('role','status');
      form.append(node('h3','Save annotation'),label,node('p','Keep this selection and your note with the original email.'));
      const save=button('Save annotation',()=>form.requestSubmit());form.append(save,info);formHost.append(form);annotationAttempt=null;note.focus();
      form.addEventListener('submit',async event=>{
        event.preventDefault();if(!current()||busy)return;
        if(!selection.trim()&&!note.value.trim()&&!anchor){info.textContent='Select an email area or write an annotation note.';return;}
        annotationAttempt??={request_id:uuid(),text:selection,note:note.value.trim(),anchor};
        const s=snapshot();busy=true;note.disabled=true;save.disabled=true;info.textContent='Saving annotation…';refreshControls();
        try{
          const data=await request('annotate',annotationAttempt);if(!matches(s))return;
          if(data.capture?.kind!=='annotation'||data.capture.state!=='saved')throw Error('The saved annotation could not be verified.');
          showAnalysis(data.capture);keepHighlight(data.capture);info.textContent='Annotation saved.';save.textContent='Saved';say('Annotation saved.');
        }catch(error){if(matches(s)){
          info.textContent=error.message+(error.status===422?'':' Retry keeps the same note and selection.');
          if(error.status===422){annotationAttempt=null;note.disabled=false;}
          save.textContent=error.status===422?'Save corrected annotation':'Retry annotation';save.disabled=false;
        }}finally{if(matches(s)){busy=false;refreshControls();}}
      });
    }
    async function loadHistory(cursor=null) {
      if(busy||!current())return;const s=snapshot(),viewIntent=++historyView;busy=true;refreshControls();history.hidden=false;
      if(cursor===null)history.replaceChildren(node('h3','Recent analyses'),node('p','Loading saved analyses…'));
      try{
        const data=await request('history',cursor?{cursor}:{});if(!matches(s)||viewIntent!==historyView)return;
        const saved=data.history;if(!saved||!Array.isArray(saved.items)||saved.items.length>10)throw Error('The saved analysis list could not be verified.');
        if(cursor===null)history.replaceChildren(node('h3','Recent analyses'),node('div','','vp3-email-capture-history-list'));
        const list=history.querySelector('.vp3-email-capture-history-list')||history;
        history.querySelector('[data-history-more]')?.remove();
        if(!saved.items.length&&cursor===null)history.append(node('p','No saved analyses for this email in this Chat yet.'));
        for(const item of saved.items){
          if(!item||!/^[a-f0-9]{32}$/.test(item.id))throw Error('The saved analysis list could not be verified.');
          const row=node('article','','vp3-email-capture-history-item'),date=new Date(item.created_at);
          const manual=item.kind==='annotation';
          row.append(node('strong',manual?'Your annotation':`${item.mode==='photo'?'Photo':'Text'} analysis · ${bounded(item.state,20)}`),node('small',Number.isFinite(date.getTime())?date.toLocaleString():''),node('p',bounded(item.note||item.summary||item.excerpt||'Saved analysis attempt',300)),button(manual?'Reopen annotation':'Reopen analysis',()=>restoreAnalysis(item.id)));
          list.append(row);
        }
        historyCursor=typeof saved.next_cursor==='string'?saved.next_cursor:null;
        if(historyCursor){const more=button('More analyses',()=>loadHistory(historyCursor));more.dataset.historyMore='true';history.append(more);}
        if(cursor===null&&Array.isArray(saved.actions)&&saved.actions.length){
          const details=node('details','','vp3-email-capture-source-actions');details.append(node('summary','Saved actions from this email'));const seen=new Set();
          for(const value of saved.actions.slice(0,40)){const key=value.kind+':'+value.record_id;if(!seen.has(key)){details.append(receiptNode(value));seen.add(key);}}history.append(details);
        }
        say('Saved analyses loaded. Choose one to reopen.');
      }catch(error){if(matches(s)&&viewIntent===historyView){if(cursor===null)history.replaceChildren(node('h3','Recent analyses'));history.append(node('p',error.message));say(error.message);}}
      finally{if(matches(s)){busy=false;refreshControls();}}
    }
    async function restoreAnalysis(id) {
      if(busy||!current())return;const s=snapshot();busy=true;refreshControls();say('Reopening saved analysis…');
      try{
        const data=await request('get',{capture_id:id});if(!matches(s))return;
        changed();selection=bounded(data.capture?.selected_text||'',6000);selected.value=selection;photo='';anchor=data.capture?.anchor||makeAnchor(null,selection);image.hidden=true;image.removeAttribute('src');
        restoreHighlight(anchor);showAnalysis(data.capture);keepHighlight(data.capture);history.hidden=true;
        if(['preparing','dispatched'].includes(data.capture.state)){
          const token=analysisRequest='saved:'+id,next=snapshot();poll=setTimeout(()=>void checkAttempt(token,next,id),1500);return;
        }
        say(data.capture.kind==='annotation'?'Saved annotation reopened.':'Saved analysis reopened.');
      }catch(error){if(current())say(error.message);}
      finally{if(current()&&!poll){busy=false;refreshControls();}}
    }
    function showAnalysis(value) {
      if(!value||!/^[a-f0-9]{32}$/.test(value.id)||!['preparing','dispatched','ready','failed','saved'].includes(value.state))throw Error('The saved analysis could not be verified.');
      analysis=value;output.replaceChildren();renderCompleted(value.actions);
      if(value.state==='saved'){
        if(value.kind!=='annotation'||typeof value.note!=='string'||value.note.length>8192||value.result!==null)throw Error('The saved annotation could not be verified.');
        output.append(node('h3','Your annotation'),node('p',value.note||'Saved highlight'));
        if(anchor&&!region)output.append(node('p','The saved text and note are available. The original highlight cannot be matched in this email layout.'));
      }else if(value.state==='ready'){
        const result=value.result;
        if(!result||typeof result.summary!=='string'||result.summary.length>8000||typeof result.extracted_text!=='string'||result.extracted_text.length>24000
          ||typeof result.product_query!=='string'||result.product_query.length>640||!Array.isArray(result.dates)||result.dates.length>5)throw Error('The saved analysis could not be verified.');
        output.append(node('h3','Analysis'),node('p',result.summary));
        if(result.extracted_text){const details=node('details');details.append(node('summary','Read captured text'),node('p',result.extracted_text));output.append(details);}
        if(result.dates.length){const dates=node('ul');for(const date of result.dates)dates.append(node('li',[date.title,dateLabel(date.start_local),date.timezone,date.note].filter(Boolean).join(' · ')));output.append(dates);}
        say('Analysis ready. Review the details before saving an action.');
      }else if(value.state==='failed'){
        say(value.reason==='not_dispatched'?'Analysis did not start. Check your Agent’s model settings or AI allowance.':'This attempt stopped. Check AI usage before starting another analysis.');
        if(typeof value.received_text==='string'&&value.received_text){const details=node('details');details.append(node('summary','Received analysis'),node('pre',value.received_text));output.append(details);}
      }else say('Annotation is analyzing the selected email area…');
    }
    async function checkAttempt(attempt,s,captureId=null) {
      if(!matches(s)||analysisRequest!==attempt)return;
      poll=0;
      try {
        const data=await request('get',captureId?{capture_id:captureId}:{request_id:attempt});if(!matches(s)||analysisRequest!==attempt)return;
        showAnalysis(data.capture);keepHighlight(data.capture);
        if(['preparing','dispatched'].includes(data.capture.state))poll=setTimeout(()=>void checkAttempt(attempt,s,captureId),2000);
        else {busy=false;refreshControls();}
      }catch(error){if(matches(s)){busy=false;refreshControls();say(error.message);}}
    }
    async function analyze(mode) {
      if(busy||!current()||mode==='text'&&!selection.trim()||mode==='photo'&&!photo)return;
      if(annotationPolicy()?.allowed===false){say('Enable Annotation in Chat → Specialists to analyze this selection. Saved results and manual actions remain available.');return;}
      historyView++;history.hidden=true;const attempt=analysisRequest=uuid(),s=snapshot();busy=true;refreshControls();output.replaceChildren();formHost.replaceChildren();say((annotationPolicy()?.display_name||'Annotation')+' is analyzing the selected email area…');
      try {
        const data=await request('analyze',{request_id:attempt,mode,text:selection,image:mode==='photo'?photo:'',timezone:timezone(),anchor},140000);
        if(!matches(s)||analysisRequest!==attempt)return;showAnalysis(data.capture);keepHighlight(data.capture);
        if(['preparing','dispatched'].includes(data.capture.state)){poll=setTimeout(()=>void checkAttempt(attempt,s),2000);return;}
      }catch(error){
        if(!matches(s))return;
        if([401,403,409,419,422].includes(error.status)){say(error.message);}
        else {say('Checking the saved analysis attempt…');poll=setTimeout(()=>void checkAttempt(attempt,s),0);return;}
      }
      finally {if(matches(s)&&analysisRequest===attempt&&!poll){busy=false;refreshControls();}}
    }
    async function snap(event) {
      if(!event.isTrusted||busy||!current()||!region)return;
      if(!fullyVisible()){openPreview();say('Bring the whole marked area into view, or select a smaller area, before snapping a photo.');return;}
      if(!navigator.mediaDevices?.getDisplayMedia||!window.CropTarget?.fromElement){openPreview();say('Photo area capture needs a desktop browser with region sharing. Text actions are available here.');return;}
      const s=snapshot(),attempt=++snapRun;snapActive=attempt;busy=true;refreshControls();menu.hidden=true;if(dialog.open)dialog.close();
      say('Choose this VP3 tab to capture the marked email area.');
      let video=null,completed=false,ownStream=null;
      try {
        content.setAttribute('data-vp3-capturing-photo','');
        // The picker is invoked directly in the trusted click, before any await.
        const pending=navigator.mediaDevices.getDisplayMedia({video:{displaySurface:'browser'},audio:false,preferCurrentTab:true,selfBrowserSurface:'include',monitorTypeSurfaces:'exclude',surfaceSwitching:'exclude'});
        ownStream=await pending;
        if(!matches(s)||attempt!==snapRun)return;
        stream=ownStream;const track=ownStream.getVideoTracks()[0];
        if(track?.getSettings?.().displaySurface!=='browser'||typeof track.cropTo!=='function')throw Error('Choose this VP3 browser tab to capture the email area.');
        const target=await CropTarget.fromElement(box);await track.cropTo(target);
        if(!matches(s)||attempt!==snapRun)return;
        // Only attach a video sink after the native track has been cropped.
        video=document.createElement('video');video.muted=true;video.playsInline=true;video.srcObject=ownStream;
        await Promise.race([video.play().then(()=>new Promise((resolve,reject)=>{
          const timer=setTimeout(()=>reject(Error('No current cropped photo was received.')),10000);
          const ready=()=>{clearTimeout(timer);resolve();};
          if(typeof video.requestVideoFrameCallback==='function')video.requestVideoFrameCallback(ready);
          else if(video.readyState>=2)ready();else video.addEventListener('loadeddata',ready,{once:true});
        })),new Promise((_,reject)=>setTimeout(()=>reject(Error('Photo capture timed out.')),12000))]);
        if(!matches(s)||attempt!==snapRun||!fullyVisible()||track.readyState!=='live'||!video.videoWidth||!video.videoHeight)return;
        const scale=Math.min(1,1280/Math.max(video.videoWidth,video.videoHeight)),canvas=document.createElement('canvas');
        canvas.width=Math.max(1,Math.round(video.videoWidth*scale));canvas.height=Math.max(1,Math.round(video.videoHeight*scale));
        canvas.getContext('2d').drawImage(video,0,0,canvas.width,canvas.height);
        const jpeg=canvas.toDataURL('image/jpeg',.75);if(jpeg.length>420000)throw Error('Select a smaller photo area.');
        changed();photo=jpeg;image.src=photo;image.hidden=false;completed=true;say('Photo captured. Sharing has stopped. Choose Analyze photo when ready.');
      }catch(error){if(current()&&attempt===snapRun)say(error.name==='NotAllowedError'?'Photo capture was cancelled.':error.message);}
      finally {
        for(const track of ownStream?.getTracks()||[])track.stop();if(stream===ownStream)stream=null;if(video)video.srcObject=null;
        if(attempt===snapRun){snapActive=0;content.removeAttribute('data-vp3-capturing-photo');if(current()){busy=false;if(matches(s)||completed)openPreview();refreshControls();}}
      }
    }
    function showForm(kind) {
      if(busy)return;historyView++;history.hidden=true;formHost.replaceChildren();const form=node('form'),fields={},info=node('p');info.setAttribute('role','status');
      form.append(node('h3',({calendar:'Add to calendar',reminder:'Set reminder',task:'Save as task',chat:'Send finding to Chat',research:'Research product in Chat',amazon:'Search Amazon'})[kind]));
      const field=(name,label,type,value='',max=500)=>{const wrapper=node('label',label),input=node(type==='textarea'?'textarea':'input');if(type==='textarea')input.rows=4;else input.type=type;input.name=name;input.value=value;input.maxLength=max;input.required=true;wrapper.append(input);fields[name]=input;form.append(wrapper);return input;};
      const suggested=analysis?.state==='ready'?analysis.result:null;
      const date=suggested?.dates?.[0]||{},defaultTitle=bounded(date.title||selection.trim().split('\n')[0]||message.subject||'',190);
      let dateChoice=null;
      if(['calendar','reminder'].includes(kind)&&suggested?.dates?.length>1){
        const label=node('label','Suggested date'),select=node('select');select.setAttribute('aria-label','Suggested date');dateChoice=select;
        for(const [i,d] of suggested.dates.entries()){const option=node('option',[d.title,dateLabel(d.start_local)].filter(Boolean).join(' · '));option.value=String(i);select.append(option);}
        label.append(select);form.append(label);
      }
      if(['task','chat'].includes(kind)){
        const finding=[suggested?.summary,suggested?.extracted_text||selection].filter(Boolean).join('\n\n');
        if(kind==='task'){field('title','Task title','text',bounded(defaultTitle,180),180);field('notes','Task notes (optional)','textarea',bounded(finding,4000),4000).required=false;}
        else field('message','Finding to share','textarea',bounded(finding,8000),8000);
        form.append(node('p',kind==='task'?'Save to this Agent’s existing tasks with the email source attached.':'Save this reviewed finding in this Chat. Your typed Chat draft is kept.'));
      }else if(['research','amazon'].includes(kind)) {
        const cleaned=selection.replace(/https?:\/\/\S+|\b\S+@\S+\b/g,'').replace(/\s+/g,' ').trim();
        const max=kind==='research'?120:160;
        field('query','Search phrase','text',bounded(suggested?.product_query||cleaned,max),max);
        form.append(node('p',kind==='research'?'Prepare a request in Chat. Your current Chat draft is kept.':'Open an Amazon search for this phrase.'));
      }else {
        field('title','Title','text',defaultTitle,190);
        if(kind==='calendar'){
          field('date','Date','date',date.start_local?.slice(0,10)||'');field('start_time','Start time','time',date.start_local?.slice(11,16)||'');
          field('end_date','End date','date',date.end_local?.slice(0,10)||date.start_local?.slice(0,10)||'').required=false;
          field('end_time','End time','time',date.end_local?.slice(11,16)||'').required=false;
          field('location','Location (optional)','text','',500).required=false;
        }else field('start_local','Remind me at','datetime-local',date.start_local||'');
        field('timezone','Time zone','text',date.timezone||timezone(),80);
        form.append(node('p','Review the date, time and time zone. The email source and selected text stay attached to this action.'));
      }
      dateChoice?.addEventListener('change',()=>{
        const d=suggested.dates[Number(dateChoice.value)];if(!d)return;
        fields.title.value=d.title||defaultTitle;fields.timezone.value=d.timezone||timezone();
        if(kind==='calendar'){
          fields.date.value=d.start_local?.slice(0,10)||'';fields.start_time.value=d.start_local?.slice(11,16)||'';
          fields.end_date.value=d.end_local?.slice(0,10)||d.start_local?.slice(0,10)||'';fields.end_time.value=d.end_local?.slice(11,16)||'';
        }else fields.start_local.value=d.start_local||'';
      });
      const save=button(({calendar:'Save calendar event',reminder:'Save reminder',task:'Save task',chat:'Send to Chat',research:'Prepare in Chat',amazon:'Search Amazon'})[kind],()=>form.requestSubmit());
      form.append(save,info);formHost.append(form);
      form.addEventListener('submit',async event=>{
        event.preventDefault();if(!current()||busy||!form.reportValidity())return;
        const values=Object.fromEntries(Object.entries(fields).map(([key,input])=>[key,input.value.trim()]));
        if(kind==='research'){
          const chat=window.STONEFELLOW_CHAT_CONTINUITY_V87||window.STONEFELLOW_CHAT_CONTINUITY;
          if(chat?.stageSpecialistPrompt?.('/research '+values.query,captured.conversation_id)!==true){info.textContent='Finish the current Chat turn or save your typed draft, then try again.';return;}
          dialog.close();root.closest('dialog')?.close();return;
        }
        if(kind==='amazon'){
          const url=new URL('https://www.amazon.com/s');url.searchParams.set('k',values.query);
          window.open(url.href,'_blank','noopener,noreferrer');info.textContent='Amazon search opened.';return;
        }
        const s=snapshot();busy=true;for(const input of Object.values(fields))input.disabled=true;if(dateChoice)dateChoice.disabled=true;save.disabled=true;info.textContent='Saving…';refreshControls();
        try {
          const data=await request(kind,{text:selection,fields:values,...(analysis?.id?{capture_id:analysis.id}:{})});if(!matches(s))return;
          info.textContent=data.saved?.message||'Saved.';save.textContent='Saved';
          if(data.saved?.action){const updated=[data.saved.action,...currentActions.filter(x=>x.id!==data.saved.action.id)];renderCompleted(updated);if(analysis)analysis.actions=updated;}
        }catch(error){if(matches(s)){
          info.textContent=error.message+(error.status===422?'':' Retry keeps the same details.');
          if(error.status===422){for(const input of Object.values(fields))input.disabled=false;if(dateChoice)dateChoice.disabled=false;}
          save.textContent=error.status===422?'Save corrected details':'Retry save';save.disabled=false;
        }}
        finally {if(matches(s)){busy=false;refreshControls();}}
      });
    }
    let size=null;
    const resize=typeof ResizeObserver==='function'?new ResizeObserver(()=>{
      const rect=content.getBoundingClientRect(),next=[rect.width,rect.height];
      if(size&&size.some((v,i)=>Math.abs(v-next[i])>1)){
        cancelDrag();
        if(photo||stream||snapActive){generation++;snapRun++;snapActive=0;clearTimeout(poll);poll=0;busy=false;photo='';image.hidden=true;image.removeAttribute('src');for(const track of stream?.getTracks()||[])track.stop();stream=null;content.removeAttribute('data-vp3-capturing-photo');}
        if(anchor&&!restoreHighlight(anchor))say('The email layout changed. Your saved text is kept; select the image area again if needed.');
        paintHighlights();refreshControls();
      }
      size=next;
    }):null;
    resize?.observe(content);
    function destroy() {
      if(disposed)return;disposed=true;life.abort();clearTimeout(poll);for(const track of stream?.getTracks()||[])track.stop();stream=null;
      resize?.disconnect();cancelDrag();surfaceStyle.remove();body.classList.remove('vp3-email-capture-surface');body.removeAttribute('data-vp3-capturing');content.removeAttribute('data-vp3-capturing-photo');
      image.removeAttribute('src');selected.value='';output.replaceChildren();completed.replaceChildren();history.replaceChildren();formHost.replaceChildren();
      for(const el of [actions,annotations,recent,status,highlights,box,menu,dialog])el.remove();selection=photo='';anchor=null;savedHighlights.clear();analysis=analysisRequest=null;currentActions=[];historyCursor=null;views.delete(entry);
    }
    sourceDialog?.addEventListener('close',destroy,{signal:life.signal});
    const entry={root,destroy,current,openSaved:value=>{
      if(!current()||busy||!['ready','saved'].includes(value?.state)||typeof value.selected_text!=='string')return false;
      changed();selection=bounded(value.selected_text||'',6000);selected.value=selection;photo='';anchor=value.anchor||makeAnchor(null,selection);image.hidden=true;image.removeAttribute('src');
      restoreHighlight(anchor);showAnalysis(value);keepHighlight(value);say(value.kind==='annotation'?'Saved annotation reopened.':'Saved analysis reopened.');openPreview();return true;
    }};views.add(entry);refreshControls();say(window.matchMedia('(pointer: coarse)').matches?'Select text, then choose Email actions.':'Drag to mark an area. Hold Shift to select text, then choose Email actions.');void loadHighlights();return entry;
  }
  async function openSavedCapture(captureId,event) {
    if(event&&!event.isTrusted)return false;
    const captured=scope();if(!captured||!/^[a-f0-9]{32}$/.test(captureId))return false;
    let endpoint;try{endpoint=new URL(window.VP3_CHAT_EMAIL_V1.captureEndpoint,location.href);if(endpoint.origin!==location.origin||endpoint.username||endpoint.password)return false;}catch{return false;}
    const key=signature(captured),dialog=node('dialog','','vp3-email-capture-source-dialog'),header=node('header'),host=node('div'),status=node('p','Opening the original email…');
    dialog.setAttribute('aria-label','Saved email capture');status.setAttribute('role','status');
    const close=node('button','Close email');close.type='button';header.append(node('h2','Saved email capture'),close);dialog.append(header,status,host);
    const abort=new AbortController();let disposed=false,opened=false;
    const current=()=>!disposed&&dialog.isConnected&&dialog.open&&signature(scope())===key;
    const destroy=()=>{if(disposed)return;disposed=true;abort.abort();host.replaceChildren();dialog.close();dialog.remove();views.delete(entry);};
    const entry={root:dialog,current,destroy};
    close.addEventListener('click',event=>{if(event.isTrusted)destroy();});dialog.addEventListener('cancel',event=>{event.preventDefault();destroy();});
    document.body.append(dialog);dialog.showModal();views.add(entry);
    const timer=setTimeout(()=>abort.abort(),25000);
    try{
      const response=await fetch(endpoint.href,{method:'POST',credentials:'same-origin',cache:'no-store',redirect:'error',signal:abort.signal,
        headers:{'Content-Type':'application/json'},body:JSON.stringify({...captured,action:'reopen',capture_id:captureId})});
      const data=await response.json();if(!current()){destroy();return false;}
      if(!response.ok||data?.ok!==true)throw Error(data?.error||'This saved email analysis is unavailable.');
      if(data.capture?.id!==captureId||!['ready','saved'].includes(data.capture.state)||typeof data.message?.capture_source!=='string'
        ||typeof data.message?.body!=='string'||data.message.body.length>16000)throw Error('The saved email source could not be verified.');
      const mounted=window.VP3GmailEmailDisplayV1?.mount(host,data.message,{isCurrent:current,onCaptureMount:capture=>{
        if(opened||!current())return;opened=true;
        try{if(!capture.openSaved(data.capture))throw Error('The saved email analysis could not be reopened.');}
        catch(error){capture.destroy();host.replaceChildren();status.textContent=error.message;}
      }});
      if(!mounted)throw Error('The email reader is unavailable. Refresh Chat and try again.');
      status.textContent='Original email and its saved analysis. No new analysis was started.';
    }catch(error){if(!disposed){if(!current())destroy();else{host.replaceChildren();status.textContent=error.name==='AbortError'?'The email source check timed out. Try reopening the original email.':error.message;}}}
    finally{clearTimeout(timer);}
    return true;
  }
  new MutationObserver(()=>{for(const view of views)if(!view.current())view.destroy();}).observe(document.documentElement,{childList:true,subtree:true,attributes:true,attributeFilter:['hidden','open','data-view']});
  for(const name of ['stonefellow:chat-context-changing','vp3:participant-selection-changed','pagehide'])window.addEventListener(name,()=>{for(const view of views)view.destroy();});
  window.VP3GmailEmailCaptureV1=Object.freeze({mount,openSavedCapture});
  const requested=new URL(location.href).searchParams.get('email_capture');
  if(/^[a-f0-9]{32}$/.test(requested||'')){
    let tries=0;const timer=setInterval(()=>{
      const live=scope(),params=new URL(location.href).searchParams;
      if(params.get('email_capture')!==requested){clearInterval(timer);return;}
      if(live&&Number(params.get('conversation_id'))===live.conversation_id&&Number(params.get('agent')==='system'?0:params.get('agent'))===live.agent_id){clearInterval(timer);void openSavedCapture(requested);}
      else if(++tries>=60)clearInterval(timer);
    },500);
  }
})();
