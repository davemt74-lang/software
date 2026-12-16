(() => {
  'use strict';
  const root=document.querySelector('[data-canvas-catalog]');
  if(!root)return;
  const owner=Number(root.dataset.owner);
  if(!Number.isSafeInteger(owner)||owner<1)return;
  const cards=[...root.querySelectorAll('[data-catalog-card]')],search=root.querySelector('[data-catalog-search]');
  if(!search)return;
  const status=root.querySelector('[data-catalog-status]'),empty=root.querySelector('[data-catalog-empty]'),list=root.querySelector('[data-catalog-list]');
  const key='vp3.canvas.catalog.v1:'+owner;
  const favorites=new Set();
  let filter='all',layout='grid';
  try{
    // Bring forward the owner's existing favorites once, including older system chats.
    const keys=localStorage.getItem(key)===null ? Object.keys(localStorage).filter(k=>k.startsWith(key+':') && /^\d+$/.test(k.slice(key.length+1))) : [key];
    for(const savedKey of keys){
      const saved=JSON.parse(localStorage.getItem(savedKey)||'null');
      if(Array.isArray(saved?.favorites))for(const id of saved.favorites.slice(0,500)){
        if(typeof id==='string'&&/^[a-f0-9-]{36}$/.test(id))favorites.add(id);
      }
      if(saved?.layout==='list')layout='list';
    }
  }catch{}
  const persist=()=>{try{localStorage.setItem(key,JSON.stringify({favorites:[...favorites].slice(0,500),layout}));}catch{status.textContent='Favorites work for this visit. Browser storage is unavailable.';}};
  function render(){
    let visible=0;
    const query=search.value.trim().toLocaleLowerCase();
    for(const card of cards){
      const favorite=favorites.has(card.dataset.id),hidden=card.dataset.hidden==='1';
      const match=(!query||card.dataset.title.toLocaleLowerCase().includes(query))&&(filter==='hidden'?hidden:!hidden)&&
        (filter!=='favorites'||favorite)&&(filter!=='active'||card.dataset.active==='1')&&(filter!=='drafts'||card.dataset.draft==='1');
      card.hidden=!match;if(match)visible++;
      const button=card.querySelector('[data-catalog-favorite]');
      if(button){button.hidden=false;button.setAttribute('aria-pressed',String(favorite));button.textContent=favorite?'★':'☆';}
    }
    list.dataset.layout=layout;
    for(const button of root.querySelectorAll('[data-catalog-filter]'))button.setAttribute('aria-pressed',String(button.dataset.catalogFilter===filter));
    for(const button of root.querySelectorAll('[data-catalog-layout]'))button.setAttribute('aria-pressed',String(button.dataset.catalogLayout===layout));
    status.textContent=visible+' '+(visible===1?'canvas':'canvases')+(query?' matching “'+search.value.trim()+'”':'');
    empty.hidden=visible>0;
    if(!visible){empty.querySelector('h2').textContent=cards.length?'No matching canvases':'No canvases yet';empty.querySelector('p').textContent=cards.length?'Try another filter or search.':'Create an app with your Agent using the shared chat footer.';}
  }
  root.querySelector('[data-catalog-tools]').hidden=false;
  root.addEventListener('click',event=>{
    const button=event.target.closest('button');if(!button||!root.contains(button))return;
    if(button.dataset.catalogFilter){filter=button.dataset.catalogFilter;render();}
    if(button.dataset.catalogLayout){layout=button.dataset.catalogLayout;render();persist();}
    if(button.hasAttribute('data-catalog-favorite')){const id=button.closest('[data-catalog-card]').dataset.id;favorites.has(id)?favorites.delete(id):favorites.add(id);render();persist();}
  });
  search.addEventListener('input',render);render();
  let footerObserver,observer;
  function bindFooter(){
    const footer=document.querySelector('.vp3-orb-bar');if(!footer)return false;
    const reserve=()=>{root.closest('main').style.setProperty('--vp3-catalog-footer-height',Math.ceil(footer.getBoundingClientRect().height+24)+'px');};
    reserve();if('ResizeObserver'in window){footerObserver=new ResizeObserver(reserve);footerObserver.observe(footer);}
    return true;
  }
  if(!bindFooter()){observer=new MutationObserver(()=>{if(bindFooter())observer.disconnect();});observer.observe(document.body,{childList:true,subtree:true});}
  window.addEventListener('pageshow',event=>{if(event.persisted)location.reload();});
  window.addEventListener('pagehide',()=>{observer?.disconnect();footerObserver?.disconnect();},{once:true});
})();
