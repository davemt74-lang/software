(function(){
'use strict';

const cfg=window.VP3_REWARD_TRAY_V110||{};
if(!cfg.endpoint)return;

const routes=Object.assign({
  inbox:'/reward-inbox.php',
  considering:'/reward-considering.php',
  sent:'/reward-sent.php',
  claimed:'/reward-claimed.php'
},cfg.routes||{});
const pageBucket=['inbox','sent','claimed','considering'].includes(cfg.pageBucket)?cfg.pageBucket:'';
let state={tray:{inbox:[],sent:[],claimed:[],counts:{inbox:0,sent:0,claimed:0}},contacts:[]};
let claimCtx=null;

const qs=(s,r=document)=>r.querySelector(s);
const esc=v=>String(v??'').replace(/[&<>"']/g,m=>({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#039;'}[m]));

const post=async payload=>{
  const res=await fetch(cfg.endpoint,{method:'POST',credentials:'same-origin',headers:{'Content-Type':'application/json','Accept':'application/json'},body:JSON.stringify({...payload,csrf_token:cfg.csrf})});
  const data=await res.json().catch(()=>({ok:false,error:'Invalid server response.'}));
  if(!res.ok||!data.ok)throw new Error(data.error||'Reward action failed.');
  return data;
};

const getState=async()=>{
  const res=await fetch(cfg.endpoint+'?action=state',{credentials:'same-origin',headers:{'Accept':'application/json'}});
  const data=await res.json().catch(()=>({ok:false,error:'Invalid server response.'}));
  if(!res.ok||!data.ok)throw new Error(data.error||'Rewards are unavailable.');
  state={tray:data.tray||state.tray,contacts:Array.isArray(data.contacts)?data.contacts:[]};
  renderCounts();
  if(pageBucket)render(pageBucket);
  if(pageBucket==='inbox'&&cfg.autoClaimPublicId){
    const target=(state.tray?.inbox||[]).find(row=>String(row.public_id||'')===String(cfg.autoClaimPublicId));
    if(target){
      const clean=new URL(window.location.href);
      clean.searchParams.delete('claim');
      history.replaceState(null,'',clean.pathname+clean.search+clean.hash);
      await prepareClaim(Number(target.id));
    }
  }
};

function renderCounts(){
  const counts=state.tray?.counts||{};
  ['inbox','sent','claimed','considering'].forEach(k=>{
    document.querySelectorAll('[data-reward-count="'+k+'"]').forEach(el=>{el.textContent=String(Number(counts[k]||0));});
  });
}

function fmtDate(v){
  if(!v)return '';
  const d=new Date(String(v).replace(' ','T')+'Z');
  return Number.isNaN(d.getTime())?'':d.toLocaleDateString(undefined,{month:'short',day:'numeric',year:'numeric'});
}

function fmtClaimTime(v,timezone){
  if(!v)return '';
  const d=new Date(String(v).replace(' ','T')+'Z');
  if(Number.isNaN(d.getTime()))return '';
  const options={month:'short',day:'numeric',year:'numeric',hour:'numeric',minute:'2-digit',timeZoneName:'short'};
  try{return d.toLocaleString(undefined,{...options,timeZone:timezone||'UTC'});}
  catch{return d.toLocaleString(undefined,{...options,timeZone:'UTC'});}
}

function card(row,bucket){
  if (['inbox','considering'].includes(bucket) && row.kind==='saved_ad_offer') {
    const label=(row.private_test?'Private test · ':'')+(bucket==='considering'?'Considering':row.refunded?'Refunded':row.paid?'Purchased':'Free offer');
    const shop=row.shop_url?'<a href="'+esc(row.shop_url)+'">'+(row.private_test?'View test':'Shop now')+'</a>':'<span>Offer unavailable</span>';
    const promo=row.promo_url?'<a href="'+esc(row.promo_url)+'">'+esc(row.attachment)+'</a>':'';
    const product=row.thumbnail?'<img width="96" height="96" loading="lazy" alt="'+esc(row.product)+'" src="'+esc(row.thumbnail)+'">':'';
    const photos=(row.fittings||[]).map((url,i)=>'<a href="'+esc(url)+'"><img loading="lazy" width="80" height="80" alt="Open private fitting '+(i+1)+'" src="'+esc(url)+'"></a>').join('');
    const history=photos?'<div class="reward-cert-looks"><strong>Recent fittings</strong>'+photos+'</div>':'';
    const options=row.options_url?'<a href="'+esc(row.options_url)+'">View options &amp; watch</a>':'';
    const remove=bucket==='considering'&&row.remove_url?'<button type="button" data-remove-offer="'+esc(row.remove_url)+'">Remove from Considering</button>':'';
    return '<article class="reward-cert"><div class="reward-cert-kicker">'+label+' · '+esc(row.brand)+'</div><h3>'+esc(row.product)+'</h3>'+product+history+'<div class="reward-cert-actions">'+options+shop+promo+remove+'</div></article>';
  }
  const exp=row.expires_at?'<span>Expires '+esc(fmtDate(row.expires_at))+'</span>':'';
  const sent=row.sent_at?'<span>Sent '+esc(fmtDate(row.sent_at))+'</span>':'';
  const claimed=row.claimed_at?'<span>Claimed '+esc(fmtClaimTime(row.claimed_at,row.claim_location_timezone))+'</span>':'';
  const location=row.claim_location_name?'<span>'+esc(row.claim_location_name)+'</span>':'';
  const receipt=row.claim_public_id?'<span>Receipt '+esc(row.claim_public_id)+'</span>':'';
  const recipient=row.recipient_name||row.recipient_email?'<span>To '+esc(row.recipient_name||row.recipient_email)+(row.recipient_email&&row.recipient_name?' · '+esc(row.recipient_email):'')+'</span>':'';
  const value=row.value_label?'<span class="reward-cert-value">'+esc(row.value_label)+'</span>':'';
  let actions='';
  if(bucket==='inbox'){
    actions='<div class="reward-cert-actions">'+
      '<button type="button" data-reward-send="'+Number(row.id)+'"'+(row.transferable?'':' disabled title="The issuing Merchant marked this certificate non-transferable"')+'>SEND</button>'+
      '<button class="primary" type="button" data-reward-claim="'+Number(row.id)+'">SHOW VOUCHER</button></div>';
  }
  return '<article class="reward-cert"><div class="reward-cert-top"><div><div class="reward-cert-kicker">'+esc(row.merchant_name||'Reward')+'</div><h3>'+esc(row.reward_name||'Reward')+'</h3></div>'+value+'</div>'+
    '<div class="reward-cert-meta"><span>'+esc(row.campaign_name||'')+'</span>'+recipient+exp+sent+claimed+location+receipt+'</div>'+actions+'</article>';
}

function render(bucket){
  const list=qs('#rewardTrayList'),title=qs('#rewardTrayTitle'),sub=qs('#rewardTraySubtitle');
  if(!list)return;
  const rows=Array.isArray(state.tray?.[bucket])?state.tray[bucket]:[];
  const names={
    considering:['Considering','Paid offers saved for later checkout.'],
    inbox:['Inbox','Saved offers and certificates available to send or claim.'],
    sent:['Sent','Certificates you sent to your CRM contacts.'],
    claimed:['Claimed','Your claimed certificate history.']
  };
  if(title)title.textContent=names[bucket][0];
  if(sub)sub.textContent=names[bucket][1];
  list.innerHTML=rows.length?rows.map(r=>card(r,bucket)).join(''):'<div class="reward-tray-empty"><strong>No '+esc(names[bucket][0].toLowerCase())+(bucket==='considering'?' offers':' items')+'</strong><span>Your activity will appear here.</span></div>';
}

const tabIcons={
  considering:'M6 3h12v18l-6-4-6 4V3Z',
  inbox:'M4 5h16l2 9v5H2v-5l2-9Zm-2 9h6l2 2h4l2-2h6',
  sent:'m3 10 18-7-7 18-4-7-7-4Zm7 4 11-11',
  claimed:'M6 3h12v18l-3-2-3 2-3-2-3 2V3Zm3 8 2 2 4-4'
};

function tabHtml(key){
  return '<a class="reward-tray-tab" href="'+esc(routes[key])+'" data-reward-tray-tab="'+key+'" title="'+key[0].toUpperCase()+key.slice(1)+'">'+
    '<svg class="reward-tray-icon" viewBox="0 0 24 24" aria-hidden="true" focusable="false"><path d="'+tabIcons[key]+'"/></svg>'+
    '<span class="reward-tray-label">'+key.toUpperCase()+'</span> <span class="reward-tray-count" data-reward-count="'+key+'">0</span></a>';
}

function ensureHeaderTabs(){
  const top=qs('.chat-topbar');
  if(!top)return;

  const actions=qs('.chat-topbar-actions',top),spacer=qs('.chat-topbar-spacer',top);
  if(!qs('#rewardTrayTabs')){
    const nav=document.createElement('nav');
    nav.id='rewardTrayTabs';
    nav.className='reward-tray-tabs';
    nav.setAttribute('aria-label','Post purchase product management');
    nav.innerHTML=['inbox','sent','claimed','considering'].map(tabHtml).join('');
    top.insertBefore(nav,spacer||actions||top.firstChild);
  }

  document.body.classList.add('reward-tray-ready');
}

function showError(err){
  const dialog=qs('.reward-tray-modal:not([hidden]) .reward-tray-dialog');
  let el=dialog&&qs('.reward-tray-status',dialog);
  if(dialog&&!el){
    el=document.createElement('div');
    el.setAttribute('role','alert');
    dialog.querySelector('header').after(el);
  }
  el=el||qs('#rewardTrayStatus');
  if(!el)return;
  el.textContent=err instanceof Error?err.message:String(err);
  el.className='reward-tray-status error';
  el.hidden=false;
}

function openModal(id){
  const el=qs(id);
  if(el){
    const status=qs('.reward-tray-status',el);
    if(status)status.hidden=true;
    el.hidden=false;
    document.body.style.overflow='hidden';
  }
}

function closeModal(el){
  if(typeof el==='string')el=qs(el);
  if(el)el.hidden=true;
  document.body.style.overflow='';
  if(el?.id==='rewardClaimModal'){
    claimCtx=null;
    const q=qs('#rewardClaimQr');
    if(q)q.innerHTML='';
  }
}

function contactOptions(){
  return '<option value="">Choose a Contact</option>'+state.contacts.map(c=>'<option value="'+Number(c.id)+'">'+esc(c.name)+' · '+esc(c.email)+(c.company?' · '+esc(c.company):'')+'</option>').join('');
}

function requestKey(){
  return crypto.randomUUID?crypto.randomUUID():Date.now()+'-'+Math.random();
}

function installModals(){
  if(qs('#rewardSendModal')||!qs('#rewardTrayList'))return;
  document.body.insertAdjacentHTML('beforeend',
    '<div class="reward-tray-modal" id="rewardSendModal" hidden><button class="reward-tray-modal-backdrop" type="button" data-reward-modal-close></button><section class="reward-tray-dialog" role="dialog" aria-modal="true" aria-labelledby="rewardSendTitle"><header><div><small>Reward certificate</small><h2 id="rewardSendTitle">Send Reward</h2></div><button class="reward-tray-dialog-close" type="button" data-reward-modal-close>×</button></header><form id="rewardSendForm" class="reward-tray-form"><input type="hidden" name="issuance_id"><input type="hidden" name="idempotency_key"><label>Send to CRM Contact<select name="contact_id" required></select></label><label>Note<textarea name="note" maxlength="500" placeholder="Optional note about this transfer"></textarea></label><div class="reward-tray-form-actions"><button class="reward-tray-btn" type="button" data-reward-modal-close>Cancel</button><button class="reward-tray-btn primary" type="submit">SEND</button></div></form></section></div>'+
    '<div class="reward-tray-modal" id="rewardClaimModal" hidden><button class="reward-tray-modal-backdrop" type="button" data-reward-modal-close></button><section class="reward-tray-dialog" role="dialog" aria-modal="true" aria-labelledby="rewardClaimTitle"><header><div><small id="rewardClaimMerchant"></small><h2 id="rewardClaimTitle"><span id="rewardClaimName">Claim Reward</span></h2></div><button class="reward-tray-dialog-close" type="button" data-reward-modal-close>×</button></header><div class="reward-tray-form"><div class="reward-claim-layout"><div id="rewardClaimQr" class="reward-claim-qr"></div><div class="reward-claim-copy"><strong>Merchant redemption QR</strong><span>Scan this QR at the Merchant Claim Terminal. It contains a fresh one-time Reward Credential and opens the terminal without putting that credential in a server request.</span><div id="rewardClaimAuthority" class="reward-claim-warning">This account is not an authorized claim operator for the issuing Merchant. A Merchant operator must scan the QR and complete the claim.</div><a id="rewardClaimTerminal" href="#" target="_blank" rel="noopener">Open Claim Terminal ↗</a></div></div><form id="rewardClaimForm" class="reward-tray-form" style="padding:0"><input type="hidden" name="issuance_id"><label>Merchant Claim Code<input name="merchant_claim_code" autocomplete="off" spellcheck="false" required placeholder="Enter Merchant Claim Code"></label><label>Location<select name="location_id"><option value="">No location</option></select></label><label>Order / receipt reference<input name="order_ref" maxlength="190"></label><div class="reward-tray-form-actions"><button class="reward-tray-btn" type="button" data-reward-modal-close>Cancel</button><button class="reward-tray-btn primary" type="submit">CLAIM</button></div></form></div></section></div>'
  );
}

function startSend(id){
  const form=qs('#rewardSendForm');
  if(!form)return;
  form.reset();
  form.elements.issuance_id.value=String(id);
  form.elements.idempotency_key.value=requestKey();
  form.elements.contact_id.innerHTML=contactOptions();
  openModal('#rewardSendModal');
}

async function prepareClaim(id){
  try{
    const data=await post({action:'prepare_claim',issuance_id:id});
    claimCtx=data.claim||null;
    if(!claimCtx)throw new Error('Claim preparation failed.');
    claimCtx.idempotencyKey=requestKey();
    qs('#rewardClaimName').textContent=claimCtx.reward_name||'Reward';
    qs('#rewardClaimMerchant').textContent=claimCtx.merchant_name||'';
    const qr=qs('#rewardClaimQr');
    qr.innerHTML='';
    if(window.VP3RewardQR){
      const qrUrl=new URL(claimCtx.claim_terminal_url||'/campaign-claim.php',window.location.origin);
      qrUrl.hash='reward='+encodeURIComponent(String(claimCtx.credential||''));
      window.VP3RewardQR.render(qr,qrUrl.href,{scale:5});
    }
    const form=qs('#rewardClaimForm');
    form.reset();
    form.elements.issuance_id.value=String(id);
    const locations=claimCtx.locations||[];
    form.elements.location_id.innerHTML='<option value="">Choose a location</option>'+locations.map(l=>'<option value="'+Number(l.id)+'">'+esc(l.name)+'</option>').join('');
    form.elements.location_id.required=true;
    if(locations.length===1)form.elements.location_id.value=String(locations[0].id);
    const can=!!claimCtx.can_process&&locations.length>0;
    form.elements.merchant_claim_code.disabled=!can;
    form.elements.location_id.disabled=!can;
    form.elements.order_ref.disabled=!can;
    form.querySelector('[type=submit]').disabled=!can;
    const authority=qs('#rewardClaimAuthority');
    authority.hidden=can;
    authority.textContent=claimCtx.can_process?'An active in-person Merchant location is required.':'This account is not an authorized claim operator for the issuing Merchant. A Merchant operator must scan the QR and complete the claim.';
    qs('#rewardClaimTerminal').href=claimCtx.claim_terminal_url||'#';
    openModal('#rewardClaimModal');
  }catch(err){showError(err);}
}

async function removeOffer(button){
  if(button.disabled||!confirm('Remove this item from Considering? Your private fittings will stay in My Looks.'))return;
  button.disabled=true;
  try{
    const response=await fetch(button.dataset.removeOffer,{method:'POST',credentials:'same-origin',cache:'no-store',
      body:new URLSearchParams({csrf_token:cfg.csrf,remove_considering:'1'})});
    if(!response.ok||!(await response.json()).removed)throw Error('Could not remove the item. Refresh Considering to check its status.');
    await getState();
  }catch(error){showError(error);button.disabled=false;}
}

function wire(){
  ensureHeaderTabs();
  installModals();
  window.addEventListener('vp3-ad-offer-saved',()=>getState().catch(showError));

  document.addEventListener('click',e=>{
    const remove=e.target.closest('[data-remove-offer]');
    if(remove){void removeOffer(remove);return;}
    const send=e.target.closest('[data-reward-send]');
    if(send&&!send.disabled){startSend(Number(send.dataset.rewardSend));return;}
    const claim=e.target.closest('[data-reward-claim]');
    if(claim){prepareClaim(Number(claim.dataset.rewardClaim));return;}
    if(e.target.closest('[data-reward-modal-close]')){closeModal(e.target.closest('.reward-tray-modal'));return;}
  });

  qs('#rewardSendForm')?.addEventListener('submit',async e=>{
    e.preventDefault();
    const fd=new FormData(e.currentTarget);
    const contactId=Number(fd.get('contact_id'));
    const target=state.contacts.find(c=>Number(c.id)===contactId);
    try{
      await post({action:'send',issuance_id:Number(fd.get('issuance_id')),contact_id:contactId,target_user_id:Number(target?.vp3_user_id||0),note:String(fd.get('note')||''),idempotency_key:String(fd.get('idempotency_key')||'')});
      location.assign(routes.sent);
    }catch(err){showError(err);}
  });

  qs('#rewardClaimForm')?.addEventListener('submit',async e=>{
    e.preventDefault();
    if(!claimCtx)return;
    const fd=new FormData(e.currentTarget);
    try{
      await post({action:'claim',issuance_id:Number(fd.get('issuance_id')),reward_credential:claimCtx.credential,merchant_claim_code:String(fd.get('merchant_claim_code')||''),location_id:Number(fd.get('location_id')||0),order_ref:String(fd.get('order_ref')||''),idempotency_key:claimCtx.idempotencyKey});
      location.assign(routes.claimed);
    }catch(err){showError(err);}
  });

  if(cfg.schemaReady===false){
    renderCounts();
    return;
  }
  getState().catch(showError);
}

if(document.readyState==='loading')document.addEventListener('DOMContentLoaded',wire,{once:true});else wire();
})();
