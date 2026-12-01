(() => {
  'use strict';
  if (window.VP3GmailEmailCaptureV1) return;
  const views = new Set();
  const node = (tag, text = '', cls = '') => {const el=document.createElement(tag);el.textContent=text;if(cls)el.className=cls;return el;};
  const bounded = (value, max) => Array.from(String(value ?? '')).slice(0,max).join('');
  const contextWords=value=>bounded(value,30000)
    .replace(/\b(?:[a-z][a-z\d+.-]*:\/\/|www\.)\S+|\b(?:mailto|tel|sms|javascript|data):\S+|\b\S+@\S+\b/gi,' ').toLowerCase();
  const uuid = () => crypto.randomUUID().replaceAll('-','');
  const formLabels={calendar:'Add to calendar',reminder:'Set reminder',task:'Save as task',chat:'Send finding to Chat',agent:'Ask Agent in Chat',reply:'Draft reply about this capture',research:'Research product in Chat',amazon:'Search Amazon'};
  const formText=(value,max,mark=false)=>{
    const text=String(value??'');if(text.length<=max)return text;
    const suffix=mark?'\n[Excerpt shortened to fit.]':'';
    return text.slice(0,Math.max(0,max-suffix.length)).replace(/[\uD800-\uDBFF]$/u,'')+suffix;
  };
  const publicQuery=(value,max)=>formText(String(value??'')
    .replace(/\b(?:[a-z][a-z\d+.-]*:\/\/|www\.)\S+|\b(?:mailto|tel|sms|javascript|data):\S+|\b\S+@\S+\b/gi,' ')
    .replace(/<[^>]*>|(?:\+?\d[\d\s().-]{6,}\d)|[?&=]\S+/g,' ').replace(/\s+/g,' ').trim(),max);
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
    let ownerNote='',activeForm=null,automaticWork=null,chatCapture=null,replyPreparation=null;
    const pendingSearchWindows=new Set();
    const ownBlank=popup=>{try{return !!popup&&!popup.closed&&popup.location.href==='about:blank';}catch{return false;}};
    const closeSearchBlank=popup=>{pendingSearchWindows.delete(popup);if(ownBlank(popup)){try{popup.close();}catch{}}};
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
    dialog.append(heading,origin,annotationSettings,back,selected,image,notice,output,history,formHost,controls,completed);root.append(dialog);
    let lastFocus=null;
    const say=text=>{if(current()){status.textContent=text;notice.textContent=text;}};
    const snapshot=()=>({generation,text:selection,photo});
    const matches=s=>current()&&s.generation===generation&&s.text===selection&&s.photo===photo;
    function clearAttempt() {clearTimeout(poll);poll=0;analysis=analysisRequest=null;automaticWork=null;activeForm=null;chatCapture=null;replyPreparation=null;ownerNote='';currentActions=[];output.replaceChildren();completed.replaceChildren();formHost.replaceChildren();history.hidden=true;history.replaceChildren();historyCursor=null;}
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
      ...Object.entries(formLabels).map(([id,label])=>({id,label,run:event=>openAction(id,event)})),
    ];
    const annotationPolicy=()=>window.VP3SpecialistManagement?.snapshot?.()?.state?.specialists?.find(s=>s.id==='annotation');
    const available=id=>!(['text','photo'].includes(id)&&annotationPolicy()?.allowed===false||id==='text'&&!selection.trim()||id==='photo'&&!photo||id==='snap'&&!region);
    const disabled=id=>busy||!available(id)||(['text','photo'].includes(id)&&automaticWork?.pending&&matches(automaticWork.snapshot));
    const actionViewId=uuid();
    function suggestedActions() {
      const ready=readyCapture()?.result;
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
            menu.hidden=true;if(action.id!=='snap'&&!formLabels[action.id])openPreview();void action.run(event);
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
    dialog.addEventListener('close',()=>{menu.hidden=true;if(activeForm){activeForm.acceptPrefill=false;activeForm.stopPreparation?.();activeForm.cancelPendingSearch?.();}lastFocus?.isConnected&&lastFocus.focus({preventScroll:true});});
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
          if(data?.card){error.card=data.card;error.chat_message_id=data.chat_message_id;}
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
      if(busy)return;activeForm=null;historyView++;history.hidden=true;formHost.replaceChildren();const form=node('form'),label=node('label','Annotation note (optional)'),note=node('textarea'),info=node('p');
      note.rows=4;note.maxLength=4096;note.name='note';note.value=bounded(ownerNote,4096);label.append(note);info.setAttribute('role','status');
      note.addEventListener('input',()=>{ownerNote=bounded(note.value,4096);annotationAttempt=null;});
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
        ownerNote=value.note;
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
      if(automaticWork?.pending&&matches(automaticWork.snapshot))return;
      if(annotationPolicy()?.allowed===false){say('Enable Annotation in Chat → Specialists to analyze this selection. Saved results and manual actions remain available.');return;}
      activeForm=null;automaticWork=null;historyView++;history.hidden=true;const attempt=analysisRequest=uuid(),s=snapshot();busy=true;refreshControls();output.replaceChildren();formHost.replaceChildren();say((annotationPolicy()?.display_name||'Annotation')+' is analyzing the selected email area…');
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
        const note=ownerNote;changed();ownerNote=note;photo=jpeg;image.src=photo;image.hidden=false;completed=true;say('Photo captured. Sharing has stopped. Choose an action when ready.');
      }catch(error){if(current()&&attempt===snapRun)say(error.name==='NotAllowedError'?'Photo capture was cancelled.':error.message);}
      finally {
        for(const track of ownStream?.getTracks()||[])track.stop();if(stream===ownStream)stream=null;if(video)video.srcObject=null;
        if(attempt===snapRun){snapActive=0;content.removeAttribute('data-vp3-capturing-photo');if(current()){busy=false;if(matches(s)||completed)openPreview();refreshControls();}}
      }
      return completed;
    }
    function readyCapture() {
      if(analysis?.state==='ready')return analysis;
      if(automaticWork?.value?.state==='ready'&&matches(automaticWork.snapshot))return automaticWork.value;
      const reading=chatCapture?.reading||analysis?.reading;
      return reading?.state==='ready'&&reading.kind!=='annotation'&&/^[a-f0-9]{32}$/.test(reading.id)
        &&reading.selected_text===selection&&reading.result&&typeof reading.result.summary==='string'&&reading.result.summary.length<=8000
        &&typeof reading.result.extracted_text==='string'&&reading.result.extracted_text.length<=24000
        &&typeof reading.result.product_query==='string'&&reading.result.product_query.length<=640
        &&Array.isArray(reading.result.dates)&&reading.result.dates.length<=5?reading:null;
    }
    function actionContext(value=readyCapture()) {
      const result=value?.state==='ready'&&value.kind!=='annotation'?value.result:null;
      const readable=result&&result.coverage!=='unreadable';
      const canonical=chatCapture||(analysis?.kind==='annotation'&&analysis.state==='saved'?analysis:null)||value||(analysis?.state==='ready'?analysis:null);
      return {text:selection,note:ownerNote,result,summary:readable?result.summary||'':'',extracted:readable?result.extracted_text||'':'',
        query:readable?result.product_query||'':'',dates:readable&&Array.isArray(result.dates)?result.dates:[],
        captureId:canonical?.id||null,captureAnchor:canonical?.anchor??null,readingId:result?value?.id:null};
    }
    function contextText(context,max,withSource=false) {
      const sections=[];
      if(withSource)sections.push('Source email: '+bounded(message.subject||'(No subject)',500)+(message.from?'\nFrom: '+bounded(message.from,500):''));
      if(context.note)sections.push('Your annotation:\n'+formText(context.note,Math.min(2000,Math.floor(max/3)),true));
      if(context.summary)sections.push('Analysis:\n'+formText(context.summary,1200,true));
      if(context.text)sections.push('Selected email text:\n'+context.text);
      if(context.extracted&&quoteText(context.extracted)!==quoteText(context.text))sections.push('Text read from the captured area:\n'+context.extracted);
      return formText(sections.join('\n\n'),max,true);
    }
    function actionValues(kind,context,index=0) {
      const d=context.dates[index]||{},first=(context.text||context.extracted).trim().split('\n')[0]||message.subject||'';
      if(kind==='task')return {title:formText(first,180),notes:contextText(context,4000)};
      if(kind==='chat')return {message:contextText(context,8000)};
      if(kind==='agent')return {prompt:'Help me with this selected email.'};
      if(['research','amazon'].includes(kind))return {query:publicQuery(context.query||context.extracted||context.text,kind==='research'?120:160)};
      const date=d.start_date||d.start_local?.slice(0,10)||'',time=d.start_time||d.start_local?.slice(11,16)||'';
      const partial=kind==='reminder'&&!(date&&time)?[date?'Captured date: '+date:'',time?'Captured time: '+time:''].filter(Boolean).join('\n'):'';
      const notes=[context.note?'Your annotation:\n'+context.note:'',partial,kind==='reminder'&&d.location?'Location: '+d.location:'',d.note?'Date details:\n'+d.note:''].filter(Boolean).join('\n\n');
      const values={title:formText(d.title||first,190),timezone:d.timezone||timezone(),notes:formText(notes,4000,true)};
      if(kind==='calendar')Object.assign(values,{date,start_time:time,end_date:d.end_date||d.end_local?.slice(0,10)||'',
        end_time:d.end_time||d.end_local?.slice(11,16)||'',location:formText(d.location||'',500)});
      else values.start_local=d.start_local||(date&&time?date+'T'+time:'');
      return values;
    }
    function needsPreparation(kind,context) {
      if(context.result)return false;
      if(photo)return true;
      if(!selection.trim())return false;
      return ['calendar','reminder'].includes(kind)||(['research','amazon'].includes(kind)&&(selection.length>120||selection.includes('\n')));
    }
    function readForAction() {
      const s=snapshot();
      if(automaticWork&&matches(automaticWork.snapshot))return automaticWork;
      const work={snapshot:s,request:uuid(),pending:true,value:null,error:null};automaticWork=work;
      work.promise=(async()=>{
        let value=null;const until=Date.now()+190000;
        try {
          const data=await request('analyze',{request_id:work.request,mode:photo?'photo':'text',text:selection,image:photo||'',timezone:timezone(),anchor},140000);value=data.capture||{};
        }catch(error){if([401,403,404,409,419,422,429].includes(error.status))throw error;}
        while(matches(s)&&automaticWork===work&&Date.now()<until){
          if(value?.state==='ready'){
            const result=value.result;
            if(!/^[a-f0-9]{32}$/.test(value.id)||value.kind==='annotation'||!result||!['readable','partial','unreadable'].includes(result.coverage)
              ||typeof result.summary!=='string'||result.summary.length>8000||typeof result.extracted_text!=='string'||result.extracted_text.length>24000
              ||typeof result.product_query!=='string'||result.product_query.length>640||!Array.isArray(result.dates)||result.dates.length>5
              ||result.dates.some(d=>!d||typeof d!=='object'||Array.isArray(d)||Object.entries(d).some(([name,value])=>!['title','start_local','end_local','timezone','note','start_date','start_time','end_date','end_time','location'].includes(name)||typeof value!=='string'||value.length>2000)))throw Error('The captured details could not be verified. Enter or review the fields below.');
            work.value=value;return value;
          }
          if(value?.state==='failed')throw Error(value.reason==='not_dispatched'?'The selected area could not be read. Enter or review the fields below.':'The reading did not finish. Enter or review the fields below; check the saved analysis before trying again.');
          if(value&& !['preparing','dispatched'].includes(value.state))throw Error('The captured details could not be verified. Enter or review the fields below.');
          if(value)await new Promise(resolve=>setTimeout(resolve,1800));
          if(!matches(s)||automaticWork!==work)return null;
          try {const data=await request('get',{request_id:work.request});value=data.capture||{};}
          catch(error){if([401,403,404,409,419,422,429].includes(error.status))throw error;await new Promise(resolve=>setTimeout(resolve,1800));}
        }
        if(matches(s)&&automaticWork===work)throw Error('Reading is still pending. Enter the details below or reopen the saved analysis later.');
        return null;
      })().catch(error=>{work.error=error;return null;}).finally(()=>{work.pending=false;if(current())refreshControls();});
      refreshControls();return work;
    }
    async function prepareReplySelection(event) {
      if(busy||!current())return;
      if(region&&!selection.trim()&&!photo&&!readyCapture()&&annotationPolicy()?.allowed!==false){
        const gate=replyComposerReadiness(captured);
        if(!gate.allowed){openPreview();say(gate.reason);return;}
        const before=snapshot(),ok=await snap(event);if(!current()||(!ok&&!matches(before)))return;
      }
      const initial=actionContext(),s=snapshot();
      const preview={subject:message.subject||'(No subject)',from:message.from||'',selected_text:initial.text,note:initial.note,extracted_text:initial.extracted,summary:initial.summary};
      await openReply(null,event,{preview,prepare:async valid=>{
        if(!matches(s)||!valid())return null;
        let context=actionContext();
        if(needsPreparation('reply',context)&&annotationPolicy()?.allowed!==false){
          const gate=replyComposerReadiness(captured);if(!gate.allowed)throw Error(gate.reason);
          const work=readForAction(),value=await work.promise;
          if(!matches(s)||!valid())return null;
          if(!value)throw Error(work.error?.message||'The captured area could not be read. Review the email selection before preparing a reply.');
          context=actionContext(value);keepHighlight(value);
        }
        const payload={text:context.text,note:context.note,anchor:context.captureId?context.captureAnchor:anchor,
          ...(context.captureId?{capture_id:context.captureId}:{}),...(context.readingId&&context.readingId!==context.captureId?{reading_id:context.readingId}:{})};
        const identity=signature(payload);if(replyPreparation?.identity!==identity)replyPreparation={identity,payload:{...payload,request_id:uuid()}};
        const data=await request('prepare_chat',replyPreparation.payload);if(!matches(s)||!valid())return null;
        if(data.capture?.id!==data.card?.capture_id)throw Error('The email capture could not be prepared. Reopen the selection.');
        chatCapture=data.capture;keepHighlight(data.capture);return data.card;
      },onPrepared:()=>{lastFocus=null;dialog.close();sourceDialog?.close();}});
    }
    async function openAction(kind,event) {
      if(busy||!current())return;
      if(kind==='reply'){await prepareReplySelection(event);return;}
      if(region&&!selection.trim()&&!photo&&!readyCapture()){
        if(annotationPolicy()?.allowed===false){openPreview();showForm(kind,{skipPreparation:true,reason:'Enable Annotation to read image text, or enter the details below.'});return;}
        const before=snapshot(),ok=await snap(event);
        if(!current()||(!ok&&!matches(before)))return;
        openPreview();showForm(kind,{skipPreparation:!ok,reason:ok?'':notice.textContent||'Photo capture was cancelled. Enter the details below.'});return;
      }
      openPreview();showForm(kind);
    }
    function showForm(kind,{skipPreparation=false,reason=''}={}) {
      if(busy||!current())return;historyView++;history.hidden=true;formHost.replaceChildren();
      const form=node('form'),fields={},info=node('p'),dateWrapper=node('label','Suggested date'),dateChoice=node('select');
      const state={kind,form,fields,snapshot:snapshot(),context:actionContext(),dirty:new Set(),acceptPrefill:true,preparing:false,frozen:null,preparation:null,handoffId:uuid(),actionRequest:uuid(),searchWindow:null,searchOpened:false};activeForm=state;
      const sameForm=()=>current()&&activeForm===state&&matches(state.snapshot)&&form.isConnected;
      const here=()=>sameForm()&&dialog.open;
      form.setAttribute('aria-label',formLabels[kind]);form.append(node('h3',formLabels[kind]));info.setAttribute('role','status');
      const values=actionValues(kind,state.context);
      const contextPreview=node('section','','vp3-email-capture-context');contextPreview.setAttribute('aria-label','Email capture attached to this request');
      const renderContext=()=>{
        contextPreview.replaceChildren(node('h4','Email capture'),node('p',bounded(message.subject||'(No subject)',500)+(message.from?' · '+bounded(message.from,500):''),'vp3-email-capture-origin'));
        const section=(label,text)=>{if(!text)return;const part=node('details');part.open=label==='Selected email text'||label==='Your annotation';part.append(node('summary',label),node('p',text));contextPreview.append(part);};
        section('Selected email text',state.context.text);section('Your annotation',state.context.note);
        if(state.context.extracted&&quoteText(state.context.extracted)!==quoteText(state.context.text))section('Text read from the captured area',state.context.extracted);
        section('Saved analysis',state.context.summary);
        if(!state.context.text&&!state.context.extracted&&!state.context.note)contextPreview.append(node('p','The selected email area will stay linked to this request.'));
      };
      if(kind==='agent'){renderContext();form.append(contextPreview);}
      const field=(name,label,type,max=500,required=true)=>{
        const wrapper=node('label',label),input=node(type==='textarea'?'textarea':'input');if(type==='textarea')input.rows=4;else input.type=type;
        input.name=name;input.value=values[name]||'';input.maxLength=max;input.required=required;wrapper.append(input);fields[name]=input;form.append(wrapper);
        for(const event of ['input','change'])input.addEventListener(event,()=>state.dirty.add(name));return input;
      };
      if(['calendar','reminder'].includes(kind)){dateChoice.setAttribute('aria-label','Suggested date');dateWrapper.append(dateChoice);form.append(dateWrapper);}
      if(kind==='task'){field('title','Task title','text',180);field('notes','Task notes (optional)','textarea',4000,false);}
      else if(kind==='chat')field('message','Finding to share','textarea',8000);
      else if(kind==='agent')field('prompt','Agent request','textarea',6000);
      else if(['research','amazon'].includes(kind))field('query','Search phrase','text',kind==='research'?120:160);
      else {
        field('title','Title','text',190);
        if(kind==='calendar'){field('date','Date','date');field('start_time','Start time','time');field('end_date','End date','date',500,false);field('end_time','End time','time',500,false);field('location','Location (optional)','text',500,false);}
        else field('start_local','Remind me at','datetime-local');
        field('timezone','Time zone','text',80);field('notes','Notes (optional)','textarea',4000,false);
      }
      form.append(node('p',({task:'Save to this Agent’s existing tasks with the email source attached.',chat:'Save this reviewed finding in this Chat. Your typed Chat draft is kept.',
        agent:'The email capture stays attached while you edit this instruction. Prepare it in Chat, then send when ready. Your current Chat draft is kept.',research:'Only this reviewed public search phrase goes to Research. Your current Chat draft is kept.',
        amazon:'Only this reviewed search phrase goes to Amazon.',calendar:'Review the date, time and time zone. The email source and selected text stay attached.',reminder:'Review the date, time and time zone. The email source and selected text stay attached.'})[kind]));
      const save=button(({calendar:'Save calendar event',reminder:'Save reminder',task:'Save task',chat:'Send to Chat',agent:'Prepare in Chat',research:'Prepare in Chat',amazon:'Search Amazon'})[kind],()=>form.requestSubmit());
      const captureReview=node('section'),captureLabel=node('label','Newly read captured details'),captureText=node('textarea');captureText.readOnly=true;captureText.rows=5;captureLabel.append(captureText);captureReview.hidden=true;
      let pendingDetails='',pendingField=null;
      const appendDetails=()=>{
        if(!pendingDetails||!pendingField)return false;
        const prefix=pendingField.value+(pendingField.value?'\n\n':''),room=pendingField.maxLength-prefix.length;
        if(room<Math.min(pendingDetails.length,200)){info.textContent='Your edited text is kept. Shorten it to make room, then add the captured details, or choose Use current details.';return false;}
        const part=formText(pendingDetails,room,true);pendingField.value=prefix+part;
        const shortened=part!==pendingDetails;pendingDetails='';captureReview.hidden=!shortened;addDetails.hidden=true;useCurrent.hidden=true;save.disabled=false;
        info.textContent=shortened?'A shortened capture excerpt was added after your edited text. Review it and the full captured details below.':'Captured details added after your edited text. Review them before continuing.';return true;
      };
      const addDetails=button('Add captured details',()=>{if(here())appendDetails();});captureReview.append(captureLabel,addDetails);
      state.stopPreparation=()=>{if(!sameForm()||(!state.preparing&&!pendingDetails))return;const omitted=!!pendingDetails;state.acceptPrefill=false;state.preparing=false;pendingDetails='';addDetails.hidden=true;useCurrent.hidden=true;save.disabled=false;info.textContent=omitted?'Your edited text is kept. The newly read details shown below were not added.':'Review or complete the captured details below. Any reading already started will remain in Recent analyses.';};
      const useCurrent=button('Use current details',()=>{if(here())state.stopPreparation();});useCurrent.hidden=true;
      form.append(captureReview,info,useCurrent,save);formHost.append(form);
      const setDates=()=>{const chosen=dateChoice.value;dateChoice.replaceChildren();for(const [i,d] of state.context.dates.entries()){const option=node('option',[d.title,dateLabel(d.start_local)||d.start_date].filter(Boolean).join(' · '));option.value=String(i);dateChoice.append(option);}dateWrapper.hidden=state.context.dates.length<2;if(chosen&&Number(chosen)<state.context.dates.length)dateChoice.value=chosen;};
      const apply=(explicitDate=false)=>{const next=actionValues(kind,state.context,Number(dateChoice.value)||0);for(const [name,value] of Object.entries(next))if(fields[name]&&(!state.dirty.has(name)||explicitDate&&['date','start_time','end_date','end_time','start_local','timezone','location'].includes(name)))fields[name].value=value;};
      setDates();dateChoice.addEventListener('change',()=>{if(here()&&!state.frozen)apply(true);});
      info.textContent=reason||'Captured content added. Review the details before continuing.';
      dialog.style.scrollPaddingTop=(heading.getBoundingClientRect().height+16)+'px';form.scrollIntoView({block:'start'});const focus=Object.values(fields).find(input=>input.required&&!input.value)||Object.values(fields)[0];focus?.focus({preventScroll:true});
      if(!skipPreparation&&needsPreparation(kind,state.context)){
        if(annotationPolicy()?.allowed===false)info.textContent='Annotation is off. Review or complete the captured details below.';
        else {
          state.preparing=true;save.disabled=true;useCurrent.hidden=false;info.textContent='Preparing captured details with '+bounded(annotationPolicy()?.display_name||'Annotation',60)+' (uses AI)…';
          const work=readForAction();
          void work.promise.then(value=>{
            if(!here()||!state.acceptPrefill||state.frozen)return;
            state.preparing=false;save.disabled=false;useCurrent.hidden=true;
            if(!value){info.textContent=work.error?.message||'Enter or review the captured details below.';return;}
            const previous=state.context;state.context=actionContext(value);setDates();apply();keepHighlight(value);if(kind==='agent')renderContext();
            info.textContent=value.result.coverage==='unreadable'?'The captured area could not be read. Enter the details below.':'Captured content added. Review the details before continuing.';
            const fieldName=({task:'notes',chat:'message'})[kind],input=fields[fieldName];
            if(input&&state.dirty.has(fieldName)){
              const absent=text=>text&& !quoteText(input.value).includes(quoteText(text));
              const delta={text:'',note:'',summary:state.context.summary!==previous.summary&&absent(state.context.summary)?state.context.summary:'',extracted:state.context.extracted!==previous.extracted&&quoteText(state.context.extracted)!==quoteText(state.context.text)&&absent(state.context.extracted)?state.context.extracted:''};
              if(delta.summary||delta.extracted){
                pendingDetails=formText([delta.extracted?'Text read from the captured area:\n'+delta.extracted:'',delta.summary?'Analysis:\n'+delta.summary:''].filter(Boolean).join('\n\n'),30000,true);
                pendingField=input;captureText.value=pendingDetails;captureReview.hidden=false;addDetails.hidden=false;
                if(!appendDetails()){save.disabled=true;useCurrent.hidden=false;}
              }
            }
          });
        }
      }else if(state.context.result?.coverage==='unreadable')info.textContent='The captured area could not be read. Enter the details below.';
      const chatBridge=()=>window.STONEFELLOW_CHAT_CONTINUITY_V87||window.STONEFELLOW_CHAT_CONTINUITY;
      const refreshCard=data=>{
        const card=data?.card;if(!card)return;
        void chatBridge()?.refreshGmailCaptureCard?.(card,captured.conversation_id,data.chat_message_id||card.chat_message_id||0);
      };
      const prepareChat=async()=>{
        state.preparation??={request_id:uuid(),text:state.context.text,note:state.context.note,anchor:state.context.captureId?state.context.captureAnchor:anchor,
          ...(state.context.captureId?{capture_id:state.context.captureId}:{}),
          ...(state.context.readingId&&state.context.readingId!==state.context.captureId?{reading_id:state.context.readingId}:{})};
        const data=await request('prepare_chat',state.preparation);
        if(!sameForm())return null;
        if(!data.capture||!/^[a-f0-9]{32}$/.test(data.capture.id)||data.card?.capture_id!==data.capture.id)throw Error('The email capture could not be attached. Reopen the selection and try again.');
        chatCapture=data.capture;state.context.captureId=data.capture.id;state.context.captureAnchor=data.capture.anchor??null;keepHighlight(data.capture);
        return here()?data:null;
      };
      const closeBlank=()=>{
        if(!state.searchWindow||state.searchOpened)return;
        closeSearchBlank(state.searchWindow);state.searchWindow=null;
      };
      state.cancelPendingSearch=closeBlank;
      const returnToChat=prompt=>{
        lastFocus=null;dialog.close();sourceDialog?.close();
        const composer=document.getElementById('chatInput');
        requestAnimationFrame(()=>{if(signature(scope())===key&&composer?.isConnected&&composer.value===prompt.trim()&&!composer.disabled&&!document.querySelector('dialog[open]'))composer.focus();});
      };
      form.addEventListener('submit',async event=>{
        event.preventDefault();if(!here()||busy||state.preparing||pendingDetails||!form.reportValidity())return;
        const reviewed=state.frozen?.fields||Object.fromEntries(Object.entries(fields).map(([key,input])=>[key,input.value.trim()]));
        if(['research','amazon'].includes(kind)&&publicQuery(reviewed.query,kind==='research'?120:160)!==reviewed.query.replace(/\s+/g,' ')){info.textContent='Use a public product name or topic without links or contact details.';return;}
        if(['agent','research'].includes(kind)&&typeof chatBridge()?.stageGmailCapturePrompt!=='function'){info.textContent='Refresh Chat to attach the captured email, then try again.';return;}
        if(kind==='amazon'&&!state.searchOpened){
          // Reserve the tab in the trusted click before any asynchronous save.
          // Navigation happens only after the exact capture and query are frozen.
          try{
            state.searchWindow=window.open('about:blank','_blank');
            if(!state.searchWindow||state.searchWindow.closed)throw Error('Allow a new tab to open the Amazon search, then try again.');
            pendingSearchWindows.add(state.searchWindow);state.searchWindow.opener=null;
            const meta=state.searchWindow.document.createElement('meta');meta.name='referrer';meta.content='no-referrer';state.searchWindow.document.head.append(meta);
            state.searchWindow.document.title='Preparing Amazon search';
          }catch(error){closeBlank();info.textContent=error.message||'The Amazon search tab could not be opened.';return;}
        }
        state.acceptPrefill=false;state.frozen??={text:state.context.text,fields:reviewed,request_id:state.actionRequest};
        let nativeRequestStarted=false;
        state.saving=true;busy=true;for(const input of Object.values(fields))input.disabled=true;dateChoice.disabled=true;save.disabled=true;info.textContent='Preparing email capture…';refreshControls();
        try {
          const prepared=await prepareChat();if(!prepared){if(sameForm()){state.frozen=null;for(const input of Object.values(fields))input.disabled=false;dateChoice.disabled=false;save.disabled=false;info.textContent='Review the captured details, then continue when ready.';}return;}
          state.frozen.capture_id=prepared.capture.id;
          if(kind==='agent'||kind==='research'){
            const prompt=kind==='research'?'/research '+reviewed.query:reviewed.prompt;
            if(chatBridge()?.stageGmailCapturePrompt(prompt,captured.conversation_id,prepared.card,kind)!==true){
              info.textContent='Finish the current Chat turn or save your typed draft, then try again.';
              state.frozen=null;for(const input of Object.values(fields))input.disabled=false;save.disabled=false;return;
            }
            if(kind==='research'){
              try{
                const logged=await request('handoff',{request_id:state.handoffId,capture_id:prepared.capture.id,route:'research',query:reviewed.query,status:'prepared'});
                if(!here())return;refreshCard(logged);
              }catch(error){if(sameForm()){info.textContent='The research request is prepared in Chat, but its capture activity could not be saved. Retry keeps the same request.';save.textContent='Retry activity save';save.disabled=false;}return;}
            }
            returnToChat(prompt);return;
          }
          if(kind==='amazon'){
            if(!state.searchOpened){
              if(!ownBlank(state.searchWindow))throw Error('The Amazon search tab changed or closed. Try again to open it.');
              const url=new URL('https://www.amazon.com/s');url.searchParams.set('k',reviewed.query);
              state.searchWindow.location.replace(url.href);state.searchOpened=true;pendingSearchWindows.delete(state.searchWindow);
            }
            const logged=await request('handoff',{request_id:state.handoffId,capture_id:prepared.capture.id,route:'amazon',query:reviewed.query,status:'opened'});
            if(!sameForm())return;refreshCard(logged);info.textContent='Amazon search opened. The search is recorded with this email capture in Chat.';save.textContent='Opened';return;
          }
          info.textContent='Saving…';nativeRequestStarted=true;const data=await request(kind,state.frozen);if(!sameForm())return;
          info.textContent=data.saved?.message||'Saved.';save.textContent='Saved';refreshCard(data.saved);
          if(data.saved?.action){const updated=[data.saved.action,...currentActions.filter(x=>x.id!==data.saved.action.id)];renderCompleted(updated);if(analysis)analysis.actions=updated;}
        }catch(error){closeBlank();if(sameForm()){
          if(error.card)refreshCard(error);
          else if(nativeRequestStarted&&(!error.status||error.status===200||error.status>=500)){
            // A missing save response cannot establish failure. Let the server
            // reconcile a completed receipt before marking this attempt unconfirmed.
            try{const issue=await request('action_issue',{capture_id:state.frozen.capture_id,request_id:state.actionRequest,kind,status:'unconfirmed'},5000);if(sameForm())refreshCard(issue);}catch{}
            if(!sameForm())return;
          }
          info.textContent=state.searchOpened?'Amazon search opened, but its capture activity could not be saved. Retry records the same search without opening another tab.':error.message+(error.status===422?'':' Retry keeps the same details.');
          if(error.status===422&&!state.searchOpened){state.frozen=null;state.preparation=null;state.actionRequest=uuid();for(const input of Object.values(fields))input.disabled=false;dateChoice.disabled=false;}
          save.textContent=state.searchOpened?'Retry activity save':error.status===422?'Save corrected details':'Retry save';save.disabled=false;
        }}finally{closeBlank();state.saving=false;if(matches(state.snapshot)){busy=false;refreshControls();}}
      });
    }
    let size=null;
    const resize=typeof ResizeObserver==='function'?new ResizeObserver(()=>{
      const rect=content.getBoundingClientRect(),next=[rect.width,rect.height];
      if(size&&size.some((v,i)=>Math.abs(v-next[i])>1)){
        cancelDrag();
        if(photo||stream||snapActive){
          activeForm?.stopPreparation?.();generation++;snapRun++;snapActive=0;clearTimeout(poll);poll=0;busy=activeForm?.saving===true;
          photo='';image.hidden=true;image.removeAttribute('src');for(const track of stream?.getTracks()||[])track.stop();stream=null;content.removeAttribute('data-vp3-capturing-photo');
          // Reflow invalidates live pixels, not the owner's reviewed form or save.
          // The original reading retains its own old snapshot and cannot fill it.
          if(activeForm)activeForm.snapshot=snapshot();
        }
        if(anchor&&!restoreHighlight(anchor))say('The email layout changed. Your saved text is kept; select the image area again if needed.');
        paintHighlights();refreshControls();
      }
      size=next;
    }):null;
    resize?.observe(content);
    function destroy() {
      if(disposed)return;disposed=true;life.abort();clearTimeout(poll);for(const popup of pendingSearchWindows)closeSearchBlank(popup);pendingSearchWindows.clear();for(const track of stream?.getTracks()||[])track.stop();stream=null;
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
  let replyView=null;
  const captureIdentity=/^[a-f0-9]{32}$/,captureRevision=/^[a-f0-9]{64}$/;
  function replyCardMatches(card,captured) {
    return captured&&card&&captureIdentity.test(card.capture_id||'')&&captureRevision.test(card.source_revision||'')
      &&card.owner_user_id===Number(captured.owner_key)&&card.agent_id===captured.agent_id
      &&card.conversation_id===captured.conversation_id&&card.available!==false;
  }
  function replyComposerReadiness(captured,draftId=null) {
    const composer=window.VP3EmailComposerV1;
    if(typeof composer?.canOpenDraft!=='function'||typeof composer.openDraft!=='function')
      return {allowed:false,reason:'Refresh Chat to open the email composer, then try again.'};
    return composer.canOpenDraft({owner_key:captured.owner_key,agent_id:captured.agent_id,conversation_id:captured.conversation_id,
      ...(draftId?{draft_id:draftId}:{})});
  }
  async function replyRequest(captured,action,input,signal) {
    const key=signature(captured);if(signature(scope())!==key)throw Error('The private Chat changed.');
    const endpoint=new URL(window.VP3_CHAT_EMAIL_V1.captureEndpoint,location.href);
    if(endpoint.origin!==location.origin||endpoint.username||endpoint.password)throw Error('The email capture service is unavailable.');
    const controller=new AbortController(),stop=()=>controller.abort();
    if(signal?.aborted)controller.abort();else signal?.addEventListener('abort',stop,{once:true});
    const timer=setTimeout(stop,25000);
    try{
      const response=await fetch(endpoint.href,{method:'POST',credentials:'same-origin',cache:'no-store',redirect:'error',signal:controller.signal,
        headers:{'Content-Type':'application/json'},body:JSON.stringify({...captured,action,...input})});
      const data=await response.json().catch(()=>null);if(signature(scope())!==key)throw Error('The private Chat changed.');
      if(!response.ok||data?.ok!==true){const error=Error(data?.error||'The reply could not be confirmed.');error.status=response.status;throw error;}
      return data;
    }finally{clearTimeout(timer);signal?.removeEventListener('abort',stop);}
  }
  function checkedReply(data,card,captured) {
    if(!replyCardMatches(data?.card,captured)||data.card.capture_id!==card.capture_id||data.card.source_revision!==card.source_revision
      ||!Number.isSafeInteger(data.chat_message_id)||data.chat_message_id<0||data.chat_message_id!==data.card.chat_message_id)
      throw Error('The selected email capture changed. Review it again before preparing a reply.');
    if(data.draft!==null){
      const proof=data.draft?.gmail_capture_reply_v1;
      if(!captureIdentity.test(data.draft?.id||'')||data.chat_message_id<1||!Array.isArray(data.card.actions)
        ||!data.card.actions.some(action=>action?.kind==='reply'&&action.draft_id===data.draft.id&&action.available!==false)
        ||!proof||proof.capture_id!==card.capture_id||proof.source_revision!==card.source_revision
        ||proof.owner_user_id!==Number(captured.owner_key)||proof.agent_id!==captured.agent_id||proof.conversation_id!==captured.conversation_id
        ||proof.chat_message_id!==data.chat_message_id)
        throw Error('The saved reply does not match this email capture. Refresh the capture before continuing.');
    }
    return data;
  }
  function publishReplyCard(data,captured) {
    if(signature(scope())!==signature(captured)||!replyCardMatches(data?.card,captured))return;
    const chat=window.STONEFELLOW_CHAT_CONTINUITY_V87||window.STONEFELLOW_CHAT_CONTINUITY;
    chat?.refreshGmailCaptureCard?.(data.card,captured.conversation_id,data.chat_message_id||data.card.chat_message_id||0);
  }
  async function openReply(card,event,options={}) {
    if(event&&!event.isTrusted)return false;
    const captured=scope();if(!captured||card&&!replyCardMatches(card,captured)||!card&&typeof options.prepare!=='function')return false;
    if(replyView?.current()){replyView.focus();return false;}
    const key=signature(captured),controller=new AbortController(),dialog=node('dialog','','vp3-email-capture-dialog vp3-email-capture-reply');
    dialog.setAttribute('aria-label','Draft reply about this capture');
    const header=node('header'),close=node('button','Close reply preparation');close.type='button';header.append(node('h2','Draft reply about this capture'),close);
    const preview=node('section','','vp3-email-capture-context'),form=node('form'),label=node('label','Reply direction (optional)'),instruction=node('textarea');
    form.setAttribute('aria-label','Draft reply about this capture');instruction.rows=3;instruction.maxLength=600;instruction.name='instruction';
    instruction.placeholder='For example: confirm I can attend and ask which materials to bring.';label.append(instruction);
    const fitDirection=()=>{instruction.style.height='auto';instruction.style.height=Math.max(90,instruction.scrollHeight)+'px';};instruction.addEventListener('input',fitDirection);
    const note=node('p','The Agent uses this capture and your saved email writing preferences. Review the reply in the email composer before sending.');
    const status=node('p','Checking the saved capture…','vp3-email-capture-notice');status.setAttribute('role','status');
    const actions=node('div','','vp3-email-capture-reply-actions'),prepare=node('button','Prepare reply draft'),check=node('button','Check saved reply'),review=node('button','Review updated capture'),currentEmail=node('button','Return to current email');
    prepare.type='submit';for(const value of [check,review,currentEmail])value.type='button';check.hidden=review.hidden=currentEmail.hidden=true;
    actions.append(prepare,check,review,currentEmail);form.append(label,note,status,actions);dialog.append(header,preview,form);document.body.append(dialog);dialog.showModal();
    const state={card,reply:null,busy:false,frozen:null,unknown:false,checkNeeded:false,loaded:false};let disposed=false;
    const current=()=>!disposed&&dialog.isConnected&&dialog.open&&signature(scope())===key;
    const destroy=()=>{if(disposed)return;disposed=true;controller.abort();dialog.close();dialog.remove();views.delete(entry);if(replyView===entry)replyView=null;};
    const entry={root:dialog,current,destroy,focus:()=>instruction.focus()};replyView=entry;views.add(entry);
    const memoryKey=()=>state.card?'vp3:gmail-capture-reply:v1:'+captured.owner_key+':'+captured.agent_id+':'+captured.conversation_id+':'+state.card.capture_id+':'+state.card.source_revision:'';
    const remember=()=>{try{if(state.frozen)sessionStorage.setItem(memoryKey(),JSON.stringify(state.frozen));}catch{}};
    const forget=()=>{try{sessionStorage.removeItem(memoryKey());}catch{}};
    function renderPreview(value){
      preview.replaceChildren(node('h4',bounded(value?.subject||'(No subject)',500)));
      if(value?.from)preview.append(node('p','From: '+bounded(value.from,500),'vp3-email-capture-origin'));
      const section=(title,text,open=false)=>{if(!text)return;const part=node('details');part.open=open;part.append(node('summary',title),node('p',bounded(text,24000)));preview.append(part);};
      section('Selected email text',value?.selected_text,true);section('Your annotation',value?.note,true);
      if(value?.extracted_text&&quoteText(value.extracted_text)!==quoteText(value?.selected_text))section('Text read from the captured area',value.extracted_text);
      section('Saved interpretation',value?.summary);
      if(!value?.selected_text&&!value?.extracted_text&&!value?.note&&!value?.summary)preview.append(node('p','This selected area has no readable text. Describe what the reply should address, or return to the email to read the captured image.'));
    }
    function controls(){
      const gate=replyComposerReadiness(captured,state.reply?.id);
      prepare.disabled=state.busy||!state.loaded||!gate.allowed;
      prepare.textContent=state.reply?'Open saved reply':state.unknown?'Retry preparation':'Prepare reply draft';
      instruction.disabled=state.busy||!!state.reply||!!state.frozen;
      check.disabled=state.busy||!state.card;check.hidden=!(state.unknown||state.checkNeeded);
      review.disabled=state.busy;currentEmail.hidden=gate.allowed||typeof window.VP3EmailComposerV1?.focusCurrentDraft!=='function';
      if(!gate.allowed&&!state.busy)status.textContent=gate.reason;
    }
    function restoreAttempt(){
      try{
        const saved=JSON.parse(sessionStorage.getItem(memoryKey())||'null');
        if(saved&&captureIdentity.test(saved.request_id||'')&&saved.capture_id===state.card.capture_id&&saved.source_revision===state.card.source_revision
          &&typeof saved.instruction==='string'&&saved.instruction.length<=600){state.frozen=saved;state.unknown=true;instruction.value=saved.instruction;fitDirection();}
      }catch{}
    }
    async function loadReply({refresh=false}={}){
      if(!current()||state.busy)return false;state.busy=true;controls();status.textContent=refresh?'Reviewing the current capture…':'Checking for a saved reply…';
      try{
        if(refresh){
          const fresh=await replyRequest(captured,'chat_card',{capture_id:state.card.capture_id},controller.signal);if(!current())return false;
          if(!replyCardMatches(fresh.card,captured)||fresh.card.capture_id!==state.card.capture_id)throw Error('This email capture is no longer available.');
          const changed=fresh.card.source_revision!==state.card.source_revision;state.card=fresh.card;state.reply=null;
          if(changed){state.frozen=null;state.unknown=false;}renderPreview(state.card);review.hidden=true;
        }
        const data=checkedReply(await replyRequest(captured,'reply_get',{capture_id:state.card.capture_id,source_revision:state.card.source_revision},controller.signal),state.card,captured);
        if(!current())return false;state.card=data.card;state.reply=data.draft;state.loaded=true;state.checkNeeded=false;publishReplyCard(data,captured);
        if(state.reply){forget();state.frozen=null;state.unknown=false;status.textContent='A reply is already saved for this capture. Open it to review or revise its wording; no new draft will be generated.';}
        else {if(!state.frozen)restoreAttempt();status.textContent=state.unknown?'The earlier preparation is not confirmed. Check again or retry the same preparation.':'Add any direction for the reply, then prepare an editable draft.';}
        return true;
      }catch(error){if(current()){status.textContent=error.name==='AbortError'?'The reply could not be checked. Try again when ready.':error.message;state.checkNeeded=true;review.hidden=error.status!==409;state.loaded=false;}return false;}
      finally{if(current()){state.busy=false;controls();}}
    }
    async function openNative(){
      if(!current()||!state.reply)return false;
      const target={owner_key:captured.owner_key,agent_id:captured.agent_id,conversation_id:captured.conversation_id,draft_id:state.reply.id,
        gmail_capture_reply_v1:state.reply.gmail_capture_reply_v1};
      const gate=replyComposerReadiness(captured,state.reply.id);if(!gate.allowed){status.textContent=gate.reason;controls();return false;}
      destroy();
      return window.VP3EmailComposerV1.openDraft(target,{surface:'canvas'});
    }
    close.addEventListener('click',event=>{if(event.isTrusted)destroy();});dialog.addEventListener('cancel',event=>{event.preventDefault();destroy();});
    check.addEventListener('click',event=>{if(event.isTrusted)void loadReply();});review.addEventListener('click',event=>{if(event.isTrusted)void loadReply({refresh:true});});
    currentEmail.addEventListener('click',event=>{if(event.isTrusted&&!state.busy){destroy();window.VP3EmailComposerV1?.focusCurrentDraft?.();}});
    form.addEventListener('submit',async event=>{
      event.preventDefault();if(!current()||state.busy||!state.loaded||!form.reportValidity())return;
      if(state.reply){state.busy=true;controls();try{await openNative();}finally{if(current()){state.busy=false;controls();}}return;}
      const gate=replyComposerReadiness(captured);if(!gate.allowed){status.textContent=gate.reason;controls();return;}
      state.frozen??={capture_id:state.card.capture_id,source_revision:state.card.source_revision,request_id:uuid(),instruction:instruction.value.trim()};remember();
      state.busy=true;controls();status.textContent='Preparing your reply draft…';
      try{
        const data=checkedReply(await replyRequest(captured,'reply_prepare',state.frozen,controller.signal),state.card,captured);
        if(!current())return;if(!data.draft)throw Error('The saved reply could not be confirmed.');
        state.card=data.card;state.reply=data.draft;state.unknown=false;forget();state.frozen=null;publishReplyCard(data,captured);
        window.dispatchEvent(new Event('vp3:chat-email-drafts-changed'));await openNative();
      }catch(error){if(current()){
        state.unknown=true;status.textContent=error.name==='AbortError'?'The reply outcome is not confirmed. Check the saved reply before trying again.':error.message;
        if(error.status===422){forget();state.frozen=null;state.unknown=false;}review.hidden=error.status!==409;
      }}finally{if(current()){state.busy=false;controls();}}
    });
    renderPreview(card||options.preview);controls();
    if(!state.card){
      state.busy=true;controls();status.textContent='Preparing the selected email capture…';
      try{
        const prepared=await options.prepare(current);if(!current())return false;
        if(!replyCardMatches(prepared,captured))throw Error('The selected capture could not be verified.');
        state.card=prepared;renderPreview(prepared);options.onPrepared?.();
      }catch(error){if(current()){status.textContent=error.message;state.busy=false;controls();}return true;}
      state.busy=false;
    }
    await loadReply();if(current()&&!state.reply&&!state.unknown)instruction.focus();return true;
  }
  async function openReplyDraft(action,card,event) {
    if(event&&!event.isTrusted)return false;
    const captured=scope();if(!replyCardMatches(card,captured)||action?.kind!=='reply'||!captureIdentity.test(action.draft_id||''))return false;
    const data=checkedReply(await replyRequest(captured,'reply_get',{capture_id:card.capture_id,source_revision:card.source_revision}),card,captured);
    if(signature(scope())!==signature(captured)||data.draft?.id!==action.draft_id)throw Error('This saved reply changed. Refresh the capture before opening it.');
    publishReplyCard(data,captured);
    const gate=replyComposerReadiness(captured,data.draft.id);if(!gate.allowed){await openReply(data.card,event);return false;}
    return window.VP3EmailComposerV1.openDraft({owner_key:captured.owner_key,agent_id:captured.agent_id,conversation_id:captured.conversation_id,draft_id:data.draft.id,
      gmail_capture_reply_v1:data.draft.gmail_capture_reply_v1},{surface:'canvas'});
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
  window.VP3GmailEmailCaptureV1=Object.freeze({mount,openSavedCapture,openReply,openReplyDraft});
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
