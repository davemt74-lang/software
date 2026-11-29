/* Injected only by an explicit Read this page gesture, in Chrome's isolated world. */
function vp3ReadVisiblePageV1() {
  const excluded='script,style,noscript,template,iframe,object,embed,input,textarea,select,option,button,nav,header,footer,aside,[contenteditable],[hidden],[aria-hidden="true"],[inert],#vp3-on-page-agent';
  const visible=element=>{
    if(!element||element.closest(excluded)||!element.getClientRects().length)return false;
    for(let p=element;p;p=p.parentElement){const s=getComputedStyle(p);if(s.display==='none'||s.visibility==='hidden'||s.visibility==='collapse'||Number(s.opacity)===0)return false;}
    return true;
  };
  let root=document.body;
  for(const selector of ['main','[role="main"]','article']){const found=[...document.querySelectorAll(selector)].find(visible);if(found){root=found;break;}}
  if(!root)return {text:'',truncated:false};
  const walker=document.createTreeWalker(root,NodeFilter.SHOW_TEXT),parts=[];
  let size=0,visited=0,previous=null,truncated=false;
  while(walker.nextNode()){
    if(++visited>20000){truncated=true;break;}
    const node=walker.currentNode,parent=node.parentElement;
    if(!visible(parent))continue;
    const text=node.textContent.replace(/[\x00-\x08\x0b\x0c\x0e-\x1f\x7f]/g,'').replace(/\s+/gu,' ').trim();
    if(!text)continue;
    const block=parent.closest('p,li,h1,h2,h3,h4,h5,h6,dt,dd,blockquote,figcaption,section,div')||parent;
    const separator=parts.length?(block===previous?' ':'\n\n'):'';
    const available=6000-size-separator.length;
    if(available<1){truncated=true;break;}
    const characters=Array.from(text),piece=characters.slice(0,available).join('');
    parts.push(separator+piece);size+=separator.length+Math.min(characters.length,available);previous=block;
    if(characters.length>available){truncated=true;break;}
  }
  return {text:parts.join('').trim(),truncated};
}
