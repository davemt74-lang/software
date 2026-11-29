/* Injected by a reviewed page gesture or an approved automatic website grant, in Chrome's isolated world. */
function vp3ReadVisiblePageV1() {
  const excluded='script,style,noscript,template,iframe,object,embed,input,textarea,select,option,button,nav,header,footer,aside,[contenteditable],[hidden],[aria-hidden="true"],[inert],#vp3-on-page-agent';
  const visible=element=>{
    if(!element||element.closest(excluded)||![...element.getClientRects()].some(r=>r.width>0&&r.height>0))return false;
    if(element.checkVisibility&&!element.checkVisibility({checkOpacity:true,checkVisibilityCSS:true}))return false;
    let bounds=element.getBoundingClientRect(),left=bounds.left,right=bounds.right,top=bounds.top,bottom=bounds.bottom;
    for(let p=element;p;p=p.parentElement){
      const s=getComputedStyle(p);if(s.display==='none'||s.visibility==='hidden'||s.visibility==='collapse'||s.contentVisibility==='hidden'||Number(s.opacity)===0||/opacity\(\s*0(?:%|\.0*)?\s*\)/.test(s.filter))return false;
      if(p!==element){const box=p.getBoundingClientRect();
        if(['hidden','clip'].includes(s.overflowX)){left=Math.max(left,box.left+p.clientLeft);right=Math.min(right,box.left+p.clientLeft+p.clientWidth);}
        if(['hidden','clip'].includes(s.overflowY)){top=Math.max(top,box.top+p.clientTop);bottom=Math.min(bottom,box.top+p.clientTop+p.clientHeight);}
        if(right<=left||bottom<=top)return false;
      }
    }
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
  return {text:parts.join('').trim(),truncated,url:location.href,title:document.title,visible:document.visibilityState==='visible',ready:document.readyState==='complete'};
}
