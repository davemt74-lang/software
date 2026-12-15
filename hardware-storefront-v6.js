(()=>{
  'use strict';
  const el=id=>document.getElementById(id),node=(tag,value,cls)=>{
    const n=document.createElement(tag);if(value!==undefined)n.textContent=value;if(cls)n.className=cls;return n;
  };
  const products=JSON.parse(document.body.dataset.products),config=JSON.parse(document.body.dataset.shop);
  const key='vp3.bag.v6.'+location.pathname,usd=v=>new Intl.NumberFormat('en-US',{style:'currency',currency:'USD'}).format(v/100);
  const status=msg=>{el('status').textContent=msg;};
  let transfer=crypto.randomUUID(),items=new Map(),category='all',busy=false;
  const valid=id=>Object.hasOwn(products,id)&&products[id].action!=='unavailable';
  for(const img of document.querySelectorAll('.art img')){
    img.onerror=()=>img.remove();if(img.complete&&!img.naturalWidth)img.remove();
  }
  try{
    const prior=JSON.parse(localStorage.getItem(key)||'null');
    if(prior&&prior.until>Date.now()&&Array.isArray(prior.items)&&prior.items.length<=30){
      transfer=prior.transfer;
      for(const {id,qty} of prior.items){
        if(valid(id)&&Number.isInteger(qty)&&qty>0&&qty<=99)items.set(id,qty);
        else status('An unavailable item was removed. Check the current selection.');
      }
    }
  }catch{status('Only this page can remember your bag.');}
  const contents=()=>Array.from(items,([id,qty])=>({id,qty}));
  function save(){
    transfer=crypto.randomUUID();
    try{localStorage.setItem(key,JSON.stringify({transfer,items:contents(),until:Date.now()+604800000}));}
    catch{status('Browser storage is unavailable. Sign in first to keep your bag.');}
    paint();
  }
  function paint(){
    el('count').textContent=[...items.values()].reduce((a,b)=>a+b,0);
    const lines=el('lines');lines.replaceChildren();
    let subtotal=0,quote=false;
    for(const [id,qty] of items){
      const p=products[id],row=node('div',undefined,'row'),input=node('input'),remove=node('button','Remove','light');
      input.type='number';input.min=1;input.max=99;input.value=qty;input.setAttribute('aria-label','Quantity for '+p.title);
      input.onchange=()=>{if(!busy&&Number.isInteger(+input.value)&&+input.value>0&&+input.value<=99){items.set(id,+input.value);save();}else input.value=qty;};
      remove.onclick=()=>{if(!busy){items.delete(id);save();}};
      const cost=p.action==='buy'?p.price_cents*qty:0;
      if(p.action!=='buy')quote=true;
      subtotal+=cost;
      row.append(node('strong',p.title),input,node('span',cost?usd(cost):'Quote required'),remove);lines.append(row);
    }
    el('subtotal').textContent=items.size?(quote?'Priced items · ':'Subtotal · ')+usd(subtotal):'Your bag is empty.';
    el('hint').textContent=!items.size?'':config.owner?(config.saved?'Adds to your '+config.saved+' saved cart items. ':'')+(quote?'This selection requires a quote.':'Confirm delivery, current pricing and terms before payment.'):
      config.signed?'Use an eligible personal account to check out.':'Sign in to connect your purchases, service and warranties to your account.';
    el('checkout').hidden=!items.size||(!config.owner&&config.signed);
    el('checkout').textContent=config.owner?(quote?'Review cart for a quote':'Continue to checkout'):'Sign in to check out';
  }
  function showBag(open){
    el('basket').hidden=!open;el('shelf').hidden=open;el('bag').setAttribute('aria-expanded',String(open));
    if(open){paint();el('basket').focus();}else el('bag').focus();
  }
  el('checkout').onclick=async()=>{
    if(busy||!items.size)return;
    if(!config.owner){location.assign(config.signIn);return;}
    busy=true;el('basket').inert=true;
    try{
      const res=await fetch(config.api,{method:'POST',credentials:'same-origin',headers:{'Content-Type':'application/json'},
        body:JSON.stringify({action:'bag_merge',owner_id:config.owner,csrf_token:config.token,transfer,expected_revision:config.revision,items:contents()})});
      const reply=await res.json();
      if(!res.ok||!reply.merged)throw new Error(reply.error||'Refresh and review your bag.');
      try{if(JSON.parse(localStorage.getItem(key)||'null')?.transfer===transfer)localStorage.removeItem(key);}catch{}
      items.clear();paint();location.assign(config.cart);
    }catch(e){status(e.message||'Unable to open checkout. Your bag is retained.');}
    finally{busy=false;el('basket').inert=false;}
  };
  el('bag').onclick=()=>showBag(el('basket').hidden);el('back').onclick=()=>showBag(false);
  for(const btn of document.querySelectorAll('[data-add]'))btn.onclick=()=>{
    const id=btn.dataset.add,n=items.get(id)||0;
    if(n>=99||(!n&&items.size>=30))return status('Review quantities before adding more items.');
    items.set(id,n+1);save();showBag(true);status(products[id].title+' added.');
  };
  const search=el('search');
  if(search){
    const filter=()=>{
      let count=0;
      for(const card of document.querySelectorAll('[data-category]')){
        card.hidden=(category!=='all'&&category!==card.dataset.category)||!card.dataset.query.toLowerCase().includes(search.value.trim().toLowerCase());
        if(!card.hidden)count++;
      }
      el('empty').hidden=count>0;
    };
    const filters=document.querySelectorAll('[data-kind]');
    for(const b of filters)b.onclick=()=>{category=b.dataset.kind;filters.forEach(x=>x.setAttribute('aria-pressed',String(b===x)));filter();};
    search.oninput=filter;
  }
  paint();
  if(new URLSearchParams(location.search).get('bag')==='1')showBag(true);
  addEventListener('pageshow',e=>{if(e.persisted)location.reload();});
})();
