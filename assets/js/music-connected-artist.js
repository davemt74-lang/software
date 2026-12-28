(() => {
  const target=document.getElementById('connectedArtist');
  if(!target)return;
  const pane=target.closest('[data-profile-panel]');
  const labels={bio:'Artist story',shows:'Upcoming shows',releases:'Music',merch:'Merchandise'};
  let revision=0;
  async function refresh(){
    const current=++revision;
    target.replaceChildren();
    if(pane.hidden)return;
    try{
      const r=await fetch(target.dataset.endpoint,{cache:'no-store'});
      if(!r.ok)return;
      const {origin,fields}=await r.json();
      if(current!==revision||!fields||!Object.keys(fields).length||new URL(origin).protocol!=='https:')return;
      if(fields.photo&&new URL(fields.photo).origin===origin){
        const image=document.createElement('img');
        image.src=fields.photo;image.alt='Artist portrait';image.loading='lazy';image.referrerPolicy='no-referrer';
        image.style.cssText='width:min(320px,100%);height:auto;border-radius:10px';
        target.append(image);
      }
      Object.entries(labels).forEach(([field,label])=>{
        if(!fields[field])return;
        const name=document.createElement('h3'), text=document.createElement('p');
        name.textContent=label;text.textContent=fields[field];target.append(name,text);
      });
      const a=document.createElement('a');
      a.href=origin;a.textContent='Visit the artist site ↗';a.rel='noopener noreferrer';a.target='_blank';target.append(a);
    }catch{if(current===revision)target.replaceChildren();}
  }
  new MutationObserver(refresh).observe(pane,{attributes:true,attributeFilter:['hidden']});
  window.addEventListener('pageshow',e=>{if(e.persisted)refresh()});
  refresh();
})();
