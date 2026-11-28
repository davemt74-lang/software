/** Real-browser geometry and computed contrast shared by native and Chat checks. */
export async function catalogContrast(page,locator,label,check,evidence){
  const section=locator.locator('xpath=ancestor::section[1]');
  const localHeading=section.locator('h1:visible,h2:visible,h3:visible').first();
  const heading=await localHeading.count()?localHeading:page.locator('h1:visible,h2:visible,h3:visible').first();
  async function measure(state){
    const result=await locator.evaluate(node=>{
      const rgb=value=>{const match=value.match(/^rgba?\(([^)]+)\)$/);if(!match)throw new Error('Unsupported computed color: '+value);const values=match[1].split(/[,\s/]+/).filter(Boolean).map(Number);return [values[0],values[1],values[2],values[3]??1];};
      const style=getComputedStyle(node),foreground=rgb(style.color);let background=null;
      for(let parent=node;parent;parent=parent.parentElement){const current=rgb(getComputedStyle(parent).backgroundColor);if(current[3]===1){background=current;break;}if(current[3]!==0)throw new Error('A partially transparent control needs explicit compositing.');}
      if(!background)background=[255,255,255,1];
      const luminance=channels=>channels.slice(0,3).map(value=>value/255).map(value=>value<=.04045?value/12.92:((value+.055)/1.055)**2.4).reduce((sum,value,index)=>sum+value*[.2126,.7152,.0722][index],0);
      const a=luminance(foreground),b=luminance(background);
      return {foreground,background,ratio:(Math.max(a,b)+.05)/(Math.min(a,b)+.05),hover:node.matches(':hover'),focus:document.activeElement===node,focusVisible:node.matches(':focus-visible')};
    });
    check(result.foreground[3]===1&&result.ratio>=4.5,label+' '+state+' has at least 4.5:1 actual computed text contrast: '+JSON.stringify(result));
    if(state==='hover')check(result.hover,label+' is actually hovered.');
    if(state==='keyboard')check(result.focus&&result.focusVisible,label+' has actual keyboard focus-visible.');
    evidence.push({label,state,...result});
  }
  await heading.click();await locator.scrollIntoViewIfNeeded();await page.mouse.move(0,0);await measure('normal');
  await locator.hover();await measure('hover');await page.mouse.move(0,0);await heading.click();
  let found=false;for(let index=0;index<120;index++){await page.keyboard.press('Tab');if(await locator.evaluate(node=>document.activeElement===node)){found=true;break;}}
  check(found,label+' is reachable through actual Tab navigation.');await measure('keyboard');
}

export async function catalogCapture(page,locator,file,label,check,evidence){
  await locator.waitFor({state:'visible'});
  await locator.scrollIntoViewIfNeeded();
  const limits=await locator.evaluate(node=>{
    const visible=element=>element&&element.getClientRects().length>0;
    const drawer=node.closest('#chatNotificationDrawer');
    const header=[...(drawer||document).querySelectorAll(drawer?'.chat-notification-drawer-head,.chat-notification-tabs':'.chat-topbar')].filter(visible).map(element=>element.getBoundingClientRect()).filter(rect=>rect.top>=0&&rect.bottom<innerHeight/3);
    const bottom=drawer?[]:[...document.querySelectorAll('#chatComposerWrap,#chatComposerShell,#chatNowPlaying,.chat-composer')].filter(visible).map(element=>element.getBoundingClientRect()).filter(rect=>rect.top>innerHeight/2);
    let top=Math.max(0,...header.map(rect=>rect.bottom)),end=Math.min(innerHeight,...bottom.map(rect=>rect.top)),parent=null;
    for(let ancestor=node.parentElement;ancestor;ancestor=ancestor.parentElement){
      const overflow=getComputedStyle(ancestor).overflowY,rect=ancestor.getBoundingClientRect();
      if(/auto|scroll|hidden|clip/.test(overflow)){top=Math.max(top,rect.top+ancestor.clientTop);end=Math.min(end,rect.top+ancestor.clientTop+ancestor.clientHeight);}
      if(!parent&&/auto|scroll/.test(overflow)&&ancestor.scrollHeight>ancestor.clientHeight+1)parent=ancestor;
    }
    const r=node.getBoundingClientRect(),destination=r.height<=end-top-24?top+12+(end-top-24-r.height)/2:top+12;
    if(parent)parent.scrollBy({top:r.top-destination,behavior:'instant'});else scrollBy({top:r.top-destination,behavior:'instant'});
    return {top,bottom:end,scroll_delta:r.top-destination,scroll_owner:parent?.className||'window'};
  });
  await page.evaluate(()=>new Promise(resolve=>requestAnimationFrame(()=>requestAnimationFrame(resolve))));
  const geometry=await locator.evaluate((node,limits)=>{
    const r=node.getBoundingClientRect(),x=r.left+r.width/2,y=r.top+r.height/2;
    const points=[[x,r.top+2],[r.left+2,y],[x,y],[r.right-2,y],[x,r.bottom-2]];
    const hits=points.map(([px,py])=>{const hit=document.elementFromPoint(px,py);return {x:px,y:py,tag:hit?.tagName,className:hit?.className,inside:hit===node||node.contains(hit)};});
    return {top:r.top,bottom:r.bottom,left:r.left,right:r.right,width:innerWidth,height:innerHeight,limits,hits,
      clear:r.width>4&&r.height>4&&r.top>=limits.top-.5&&r.bottom<=limits.bottom+.5&&r.left>=0&&r.right<=innerWidth
        &&hits.every(hit=>hit.inside),
      documentFits:document.documentElement.scrollWidth<=innerWidth+1};
  },limits);
  await page.screenshot({path:file,fullPage:false});
  const captured=await locator.evaluate(node=>{const rect=node.getBoundingClientRect();return {top:rect.top,bottom:rect.bottom};});
  check(Math.abs(captured.top-geometry.top)<=1&&Math.abs(captured.bottom-geometry.bottom)<=1,label+' stays at its measured position during the screenshot.');
  check(geometry.clear,label+' is visible with five unobstructed edge/center hit targets: '+JSON.stringify(geometry));
  check(geometry.documentFits,label+' has no horizontal viewport overflow.');evidence.push({label,geometry});
}
