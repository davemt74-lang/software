(() => {
  'use strict';
  const cfg=window.VP3_IMAGE_COMPOSER_V1, tools=document.querySelector('#chatToolsContent');
  if(!cfg||!tools||window.VP3TryOn)return;
  const requestedCampaign=new URL(location.href).searchParams.get('vp3_campaign_test');
  const campaignKey=/^ad-[a-f0-9]{32}-[1-9][0-9]*$/.test(requestedCampaign||'')?requestedCampaign:null;
  const sampleTest=!campaignKey&&new URL(location.href).searchParams.get('vp3_ppr_test')==='1';
  const offerId=Number(new URL(location.href).searchParams.get('vp3_offer'));
  const linkedOffer=!campaignKey&&!sampleTest&&Number.isSafeInteger(offerId)&&offerId>0;
  const watchRef=new URL(location.href).searchParams.get('vp3_watch');
  const linkedWatch=!campaignKey&&!sampleTest&&!linkedOffer&&/^[a-f0-9]{32}$/.test(watchRef||'');
  const dialog=document.createElement('dialog');dialog.className='vp3-try-on';dialog.setAttribute('aria-labelledby','vp3-try-title');
  dialog.innerHTML=`<header><h2 id="vp3-try-title">Try this on</h2><button data-close aria-label="Close try-on">×</button></header>
    <details data-looks>
      <summary>My Looks</summary>
      <p>Private to this Chat. Search names, products and notes, or type /looks in Chat.</p>
      <div class="looks-filter"><input data-look-search type="search" aria-label="Search My Looks" placeholder="Find a look">
        <label><input type="checkbox" data-favorites> Favorites only</label></div>
      <p role="status" data-looks-status></p><div data-gallery></div>
      <button data-older hidden>Load older looks</button>
    </details>
    <details data-shopping>
      <summary>Shopping agent &amp; alerts</summary>
      <h3>Watching</h3><div data-watch-list></div>
      <p>Alerts use merchant updates. Enable notifications on your approved phone for push alerts.</p>
      <h3>Find a product</h3>
      <p>Search products already shared in this private Chat. Your favorites, previous looks and preferences help rank the results. You can also type /shop blue jacket under $75 in Chat.</p>
      <div class="shop-filter"><label>Product, color or size<input data-shop-query type="search" maxlength="120" placeholder="Blue jacket"></label>
      <label>Budget (USD)<input data-shop-budget type="text" maxlength="12" inputmode="decimal" placeholder="Any price"></label></div>
      <button data-find-picks>Find alternatives</button> <button data-watch-picks>Find options to watch</button>
      <p role="status" data-shopping-status></p><div data-picks></div>
    </details>
    <details data-compare>
      <summary>Compare private previews</summary>
      <p role="status" data-compare-status></p>
      <div data-pair hidden>
        <div><label>Left preview<select data-left></select><small data-when-left></small><img data-look-left alt="Left try-on preview"></label><div data-shop-left></div></div>
        <div><label>Right preview<select data-right></select><small data-when-right></small><img data-look-right alt="Right try-on preview"></label><div data-shop-right></div></div>
      </div>
      <button data-save-pair hidden>Save comparison</button>
      <button data-older-pair hidden>Load older looks</button>
    </details>
    <details data-preferences>
      <summary>Shopping preferences</summary>
      <p>Use commas to separate up to 12 terms per list. These break ties between equally relevant sponsored products when matching is on. Saving leaves ad and portrait permissions unchanged.</p>
      <div data-pref-fields hidden>
        <label>Styles<input data-styles maxlength="240" placeholder="striped, vintage"></label>
        <label>Brands<input data-brands maxlength="240" placeholder="Favorite brands"></label>
        <label>Categories<input data-categories maxlength="240" placeholder="shirt, sunglasses"></label>
        <button data-pref-save>Save preferences</button> <button data-pref-clear>Clear fields</button>
        <h3>Dismissed campaigns</h3><div data-dismissed></div>
      </div>
      <p role="status" data-pref-status></p>
    </details>
    <section data-option-panel hidden><strong data-option-title></strong>
      <label>Size, color &amp; style<select data-variant></select></label>
      <div data-option-control></div><p role="status" data-option-status></p>
    </section>
    <div class="try-pair"><section><h3>Product</h3><img data-product alt="Product to try on" hidden>
    <div><button data-camera>Take product photo</button> <button data-upload>Upload product photo</button> <button data-screen>Use shared screen</button></div>
    <input data-file type="file" accept="image/*" hidden><input data-native type="file" accept="image/*" capture="environment" hidden></section>
    <section data-subject><h3>Your portrait</h3><img data-portrait alt="Portrait for this preview" hidden>
    <label>Agent Eyes participant portrait<select data-grants><option value="">Choose a portrait</option></select></label>
    <p>Participants appear here after they approve a portrait for creative images in this Chat.</p>
    <button data-load>Add photo</button> <button data-selfie>Take selfie</button><input data-face type="file" accept="image/*" hidden>
    <input data-native-face type="file" accept="image/*" capture="user" hidden>
    <label><input data-remember type="checkbox"> Reuse this portrait in this Chat</label></section></div>
    <label data-recent-label hidden>Recent Try This On images<select data-recent></select></label>
    <label data-outfit-label hidden><input type="checkbox" data-outfit> This photo shows me. Use my likeness for this test.</label>
    <section data-camera-box hidden><video autoplay muted playsinline></video><button data-snap>Take photo</button> <button data-stop>Cancel camera</button></section>
    <section data-crop hidden><p>Frame the product using the four edges, or drag across the image.</p>
    <canvas aria-label="Frozen screen for selecting a product"></canvas><div data-edges></div><button data-use>Use selected area</button> <button data-discard>Cancel selection</button></section>
    <label>Product details (optional)<input data-details maxlength="500" placeholder="Add a detail you want in the try-on"></label>
    <section data-sponsor-box>
    <label><input data-placement type="checkbox"> <strong>Show matching sponsored ads in my private Chat</strong></label>
    <p data-policy></p>
    <p data-ad-status role="status" hidden></p>
    <label data-personal-label><input data-personal type="checkbox"> This is me. Allow this portrait in ads shown to me.</label>
    <p data-portrait-policy></p>
    <button data-revoke hidden>Turn off saved ad likeness permission</button></section>
    <details data-testing><summary>Sponsored ad testing</summary>
    <label>Match scenario<select data-scenario>
    <option value="photo">Analyze my product photo</option><option value="striped">Navy striped shirt</option><option value="competing">Shirt with no other details</option>
    <option value="eyewear">Sunglasses keywords</option><option value="none">Ceramic bowl with no matching ad</option>
    <option value="details">Use the product details I entered</option><option value="brand">Simulate a known catalog product</option></select></label>
    <p data-live-only>Photo analysis compares your product with published campaigns. The other scenarios use sample ads.</p>
    <button data-match>Preview ad match</button><p data-observation hidden></p><p data-keywords hidden></p><p data-reason role="status"></p><img data-creative alt="Selected campaign artwork" hidden>
    <a data-destination hidden target="_blank" rel="noopener"></a>
    <p data-live-only>Matching uses no ad funds. Personalizing a matched ad runs one additional image generation.</p></details>
    <section data-trial hidden><h3>Private campaign test</h3><p data-test-title></p><button data-approved hidden>Use approved ad portrait</button>
    <p>Use a centered apparel photo on a plain background. The on-device fitting places the product over your portrait. The test uses no paid AI.</p>
    <label>Horizontal position<input data-fit-x type="range" min="0" max="100" value="50"></label>
    <label>Vertical position<input data-fit-y type="range" min="0" max="95" value="43"></label>
    <label>Product width<input data-fit-size type="range" min="10" max="120" value="65"></label>
    <button data-adjust>Preview fit</button><p><a data-trace hidden>Open private purchase trace</a></p>
    <p data-retest-note hidden>Opening Marketing saves the tested product photo privately for side-by-side retests.</p><button data-marketing hidden>Review creative with Marketing</button> <a href="chat.php">Exit test</a></section>
    <p data-provider-note>Generating saves uploaded photos in your private Media Library and sends both references to your configured image provider.</p>
    <button data-generate>Generate preview</button><p role="status" data-status></p><img data-output alt="Generated try-on preview" hidden>`;
  document.body.append(dialog);
  const el=n=>dialog.querySelector('[data-'+n+']'),runtime=()=>window.STONEFELLOW_CHAT_CONTINUITY_V87;
  const owner=String(cfg.ownerKey),agent=Number(cfg.agentId);
  const chat=()=>Number(runtime()?.conversationId?.()||0);
  const privateChat=()=>!window.VP3ParticipantContinuity?.selectedContext?.()&&String(window.STONEFELLOW_CHAT?.userId)===owner
    &&Number(window.STONEFELLOW_CHAT?.agentId||0)===agent&&runtime()?.isReady?.()&&!runtime()?.isRestoring?.();
  let session=null;
  const say=text=>{el('status').textContent=text;};
  function adStatus(text){
    if(sampleTest){say(text);return;}
    const status=el('ad-status');status.textContent=text;status.hidden=!text;
  }
  const defaultProviderNote=el('provider-note').textContent;
  function clearComparison(){
    el('save-pair').hidden=el('older-pair').hidden=true;
    el('pair').hidden=true;el('compare-status').textContent='';
    for(const side of ['left','right']){
      el(side).replaceChildren();el('when-'+side).textContent='';
      el('look-'+side).removeAttribute('src');
      el('shop-'+side).replaceChildren();
    }
  }
  function showComparison(s){
    const items=s.previews;
    for(const side of ['left','right']){
      const pick=el(side),other=el(side==='left'?'right':'left').value;
      for(const option of pick.options)option.disabled=option.value===other;
      const image=el('look-'+side);
      const selected=items[Number(pick.value)];
      const selectedOption=pick.selectedOptions[0];
      el('when-'+side).textContent=selectedOption.dataset.when;
      const shop=el('shop-'+side);shop.replaceChildren();
      offerControls(s,selected,shop,false);
      image.alt=selectedOption.textContent+' try-on preview';
      if(image.getAttribute('src')!==selected.url)image.src=selected.url;
    }
  }
  async function compare(s,older=false){
    const version=s.comparison=(s.comparison||0)+1;
    const previous=older?pairIds(s):null;
    clearComparison();
    el('compare-status').textContent='Loading private previews…';
    try{
      const result=await library(s,older?s.pairPage:0);
      const previews=combine(older?s.previews:result.previews,older?result.previews:(s.requestedLooks||[]));
      if(!current(s)||s.comparison!==version||!el('compare').open)return;
      s.pairPage=result.next;
      s.previews=previews;
      el('older-pair').hidden=!result.next;
      if(!older)s.pair=result.pair;
      const selection=previous||s.requestedPair||s.pair?.ids||[];
      s.requestedPair=null;s.requestedLooks=null;
      const indexes=selection.map(id=>previews.findIndex(item=>item.id===id));
      const resume=indexes.length===2&&indexes.every(i=>i>=0);
      if(previews.length<2){
        el('compare-status').textContent='Save two previews in this Chat to compare them here.';
        return;
      }
      el('compare-status').textContent=resume&&selection===s.pair?.ids?'Your saved comparison from this Chat.':'Compare saved previews from this Chat without generating new images.';
      for(const side of ['left','right']){
        const pick=el(side);
        previews.forEach((item,i)=>{
          const when=lookDate(item);
          const option=new Option(lookTitle(item,i),String(i));
          option.dataset.when=when;
          pick.add(option);
        });
        const index=side==='left'?0:1;
        pick.selectedIndex=resume?indexes[index]:index;
      }
      showComparison(s);el('pair').hidden=el('save-pair').hidden=false;
    }catch(error){
      if(current(s)&&s.comparison===version)el('compare-status').textContent='Could not load your previews. Close and reopen Compare to try again.';
    }
  }
  el('compare').ontoggle=()=>{
    const s=session;
    if(!s||!current(s)||el('compare').hidden)return;
    if(el('compare').open){el('looks').open=false;void compare(s);}
    else {s.previews=null;clearComparison();}
  };
  for(const side of ['left','right']){
    el(side).onchange=()=>{if(session?.previews&&current(session))showComparison(session);};
    el('look-'+side).onerror=()=>{if(session?.previews&&!el('pair').hidden)el('compare-status').textContent='A preview is no longer available. Reopen Compare to refresh.';};
  }
  function lookDate(item){
    const date=new Date(item.created_at.replace(' ','T').replace(/^(.*T\d\d:\d\d:\d\d)$/,'$1Z'));
    return isNaN(date)?'':date.toLocaleString(undefined,{month:'short',day:'numeric',hour:'numeric',minute:'2-digit'});
  }
  function lookTitle(item,index){
    return (item.favorite?'★ ':'')+(item.name||item.offer?.product||(index===0?'Latest':'Preview '+(index+1)));
  }
  function library(s,before=0){return api(s,'try_on_history',{library:true,before});}
  function combine(previous,items){return Array.from(new Map([...previous,...items].map(item=>[item.id,item])).values());}
  function pairIds(s){return el('pair').hidden?null:['left','right'].map(side=>s.previews[Number(el(side).value)].id);}
  function node(parent,tag,text){
    const child=document.createElement(tag);
    if(text!=null)child.textContent=text;
    parent.append(child);return child;
  }
  function action(parent,label,onClick){
    const b=node(parent,'button',label);b.type='button';b.onclick=onClick;return b;
  }
  async function transact(s,status,work){
    if(!current(s)||busy(s))return;
    s.busy=true;update(s);status.textContent='Working…';
    try{await work();}
    catch(error){if(current(s))status.textContent=error.message;}
    finally{s.busy=false;update(s);}
  }
  el('save-pair').onclick=()=>{
    const s=session,status=el('compare-status'),ids=pairIds(s);
    if(!ids)return;
    void transact(s,status,async()=>{
      const {pair}=await api(s,'try_on_pair',{ids,version:s.pair?.version||''});
      s.pair=pair;status.textContent='Comparison saved. Open Compare in this Chat on your other device.';
    });
  };
  el('older-pair').onclick=()=>void compare(session,true);
  const money=cents=>'$'+(cents/100).toFixed(2);
  const optionKey=(message,o)=>({message,option:o.id,option_version:o.version});
  const optionLine=o=>o.label+' · '+money(o.price)+(o.available?'':' · Out of stock');
  const changedAt=stamp=>new Date(stamp*1000).toLocaleString(undefined,{month:'short',day:'numeric',hour:'numeric',minute:'2-digit'});
  function buyButton(s,root,status,option,actionName,fields){
    if(option&&!option.available)return;
    const buy=action(root,option?'Buy Now':'Shop the Look',()=>transact(s,status,async()=>{
      const {destination}=await api(s,actionName,fields);
      if(!/^https?:\/\//i.test(destination))throw Error('Destination unavailable.');
      const url=new URL(destination);
      if(url.username||url.password)throw Error('Destination unavailable.');
      status.textContent='Opening store…';location.assign(url.href);
    }));
    if(option)buy.className='shop-buy';
  }
  function priceControls(s,root,message,o,asset=0,initial=''){
    const wrap=node(root,'section');wrap.className='shop-price';
    node(wrap,'strong',o.label+' · '+money(o.price));
    if(o.price<o.regular)node(wrap,'small','On promotion · Usually '+money(o.regular));
    node(wrap,'small',(o.available?'In stock':'Out of stock')+' · Updated '+changedAt(o.updated));
    const history=node(wrap,'details');
    node(history,'summary','Price history');
    for(const snap of o.history||[])node(history,'small',changedAt(snap.updated)+' · '+money(snap.price)+(snap.available?'':' · Sold out'));
    node(history,'small','Last 12 merchant updates. Confirm the final price and fit at the store.');
    if(!o.direct)node(wrap,'small','Select this option again at the store.');
    const form=node(wrap,'div');
    function render(){
      form.replaceChildren();
      const watch=o.watch,active=watch?.active;
      if(active)node(form,'strong',watch.target?'Watching at '+money(watch.target)+' or less':'Watching for restock');
      const label=node(form,'label','Alert price (USD, optional)');
      const target=node(label,'input');target.inputMode='decimal';target.maxLength=12;target.placeholder='Any restock';
      target.value=active?(watch.target?(watch.target/100).toFixed(2):''):initial;
      node(form,'small','Alert me when this option becomes available at or below my price. Leave blank for the next restock.');
      const status=node(form,'span');status.setAttribute('role','status');
      action(form,active?'Update alert':'Watch this option',()=>transact(s,status,async()=>{
        const result=await api(s,'try_on_watch',{...optionKey(message,o),asset,target:target.value.trim(),version:watch?.version||''});
        o.watch=result.watch;render();
        const qualifies=o.available&&(!o.watch.target||o.price<=o.watch.target);
        node(form,'small',qualifies?'Available now. You’ll get an alert the next time it qualifies.':'Alert saved to this Chat.');
        if(el('shopping').open)await watches(s);
      }));
      if(active)action(form,'Stop watching',()=>transact(s,status,async()=>{
        o.watch=(await api(s,'try_on_unwatch',{ref:watch.ref,version:watch.version})).watch;
        render();if(el('shopping').open)await watches(s);
      }));
    }
    render();
  }
  function clearOptions(s){
    s.option=null;s.offeredProduct=null;
    el('option-panel').hidden=true;el('option-control').replaceChildren();el('variant').replaceChildren();
    el('option-status').textContent='';el('option-title').textContent='';el('variant').onchange=null;
  }
  async function selectOption(s,offer,id,version,initial=''){
    const selected=(offer.options||[]).find(item=>item.id===id);
    if(id&&!selected)throw Error('This option changed. Select a current option.');
    const message=s.offerId;
    const data=selected?await api(s,'try_on_option',optionKey(message,selected)):offer;
    const product=await getMedia(s,data.product_asset);
    if(version!==s.productVersion||s.offerId!==message)return;
    s.offeredProduct=product;s.option=data.option||null;
    showChoice(s,'product',product);
    const box=el('option-control');box.replaceChildren();
    el('variant').value=id;
    el('option-status').textContent='';
    if(s.option){
      node(box,'small',s.option.photo?'Fitting uses the option photo.':'Fitting uses the original photo with the selected color and style. Fit is approximate.');
      priceControls(s,box,message,s.option,0,initial);
      buyButton(s,box,el('option-status'),s.option,'try_on_option_shop',optionKey(message,s.option));
    }
  }
  async function loadOffer(s,message,id='',initial=''){
    const version=++s.productVersion;
    s.offerId=message;s.product=null;s.request=null;clearOptions(s);changeMatch();clearMatch();
    el('output').hidden=true;el('testing').hidden=true;el('testing').open=false;el('details').value='';
    el('provider-note').textContent='Choose a portrait and generate a private preview. Both references go to your configured image provider.';
    update(s);
    const offer=await api(s,'try_on_offer',{message});
    if(version!==s.productVersion)return;
    const picker=el('variant'),status=el('option-status');
    if(offer.options?.length){
      el('option-title').textContent=offer.brand+' · '+offer.product;
      picker.add(new Option('Original product', ''));
      for(const o of offer.options)picker.add(new Option(optionLine(o),o.id));
      el('option-panel').hidden=false;
      picker.onchange=()=>{
        const selected=picker.value;
        void transact(s,status,async()=>{
          try{await selectOption(s,offer,selected,++s.productVersion,initial);}
          catch(error){picker.value=s.option?.id||'';throw error;}
        });
      };
    }
    await selectOption(s,offer,id,version,initial);
  }
  function fittingButton(s,box,status,row,target=''){
    action(box,'Try another option',()=>transact(s,status,async()=>{
      await loadOffer(s,row.message,row.option?.id||'',target);
      el('shopping').open=el('looks').open=el('compare').open=false;
      status.textContent='';el('variant').focus();
    }));
  }
  async function watches(s,ref=''){
    const seq=s.watchSeq=(s.watchSeq||0)+1;
    const host=el('watch-list');host.replaceChildren();
    const {watches:items}=await api(s,'try_on_watches');
    if(seq!==s.watchSeq)return;
    const rows=items.filter(row=>!ref||row.watch.ref===ref);
    if(!rows.length)node(host,'p',ref?'This alert is no longer active.':'No active alerts in this Chat.');
    for(const row of rows){
      const card=node(host,'article'),{watch,option,look}=row;
      const status=node(card,'span');status.setAttribute('role','status');
      if(row.unavailable)node(card,'strong','Product unavailable · Alert paused');
      else{
        if(look){const img=node(card,'img');img.src=look.url;img.alt=look.name||row.product;img.loading='lazy';}
        node(card,'strong',row.brand+' · '+row.product);
        node(card,'p',optionLine(option));
        node(card,'small',(watch.met?'Matched · ':'')+(watch.target?'Target '+money(watch.target):'Restock alert'));
        buyButton(s,card,status,option,'try_on_option_shop',optionKey(row.message,option));
        if(look)action(card,'Compare',()=>transact(s,status,async()=>{
          const {previews}=await library(s);
          const other=previews.find(item=>item.id!==look.id);
          if(!other){status.textContent='Save another fitting to compare with this one.';return;}
          s.requestedLooks=[{...look,offer:{...row,look:undefined}}];s.requestedPair=[look.id,other.id];
          el('shopping').open=false;
          if(el('compare').open)await compare(s);else el('compare').open=true;
          status.textContent='';el('compare').scrollIntoView({block:'start'});
        }));
        action(card,'Keep watching',()=>{status.textContent='Still watching. Your next alert will arrive when this option qualifies again.';});
        fittingButton(s,card,status,row);
      }
      action(card,'Stop watching',()=>transact(s,status,async()=>{
        await api(s,'try_on_unwatch',{ref:watch.ref,version:watch.version});
        await watches(s);
        if(s.option?.id===option?.id&&s.option)await loadOffer(s,s.offerId,option.id);
      }));
    }
    if(ref)action(host,'View all alerts',()=>transact(s,el('shopping-status'),async()=>{
      await watches(s);el('shopping-status').textContent='';
    }));
  }
  function shopSearch(s,watch=false){
    const status=el('shopping-status');
    return transact(s,status,async()=>{
      const query=el('shop-query').value.trim(),budget=el('shop-budget').value.trim();
      const host=el('picks');host.replaceChildren();
      const {picks}=await api(s,'try_on_picks',{query,budget,watch});
      status.textContent=!picks.length?'No matching options from products in this Chat. Try fewer words or a higher budget.':
        watch?'Select the exact option, then confirm your alert.':'Available options from this Chat';
      for(const row of picks){
        const card=node(host,'article');
        const image=node(card,'img');image.src=row.thumbnail;image.alt=row.product;image.loading='lazy';
        node(card,'strong',row.brand+' · '+row.product);
        node(card,'p',optionLine(row.option));node(card,'small',row.why);
        action(card,watch?'Review alert':'Try this option',()=>transact(s,status,async()=>{
          await loadOffer(s,row.message,row.option.id,budget);
          status.textContent='';el('shopping').open=false;el('variant').focus();
        }));
      }
    });
  }
  el('find-picks').onclick=()=>void shopSearch(session);
  el('watch-picks').onclick=()=>void shopSearch(session,true);
  el('shopping').ontoggle=()=>{
    const s=session;
    if(!s||!el('shopping').open||!current(s))return;
    void watches(s,s.alertRef).catch(error=>{if(current(s))el('watch-list').textContent=error.message;});
    s.alertRef='';
  };
  function offerControls(s,item,container,photo){
    const offer=item.offer;
    if(!offer){
      if(item.linked)node(container,'small','Offer unavailable');
      return;
    }
    const status=node(container,'span');status.setAttribute('role','status');
    if(photo&&offer.thumbnail){
      const image=node(container,'img');image.alt=offer.product;image.loading='lazy';image.src=offer.thumbnail;
    }
    node(container,'strong',offer.brand+' · '+offer.product);
    if(offer.unavailable){node(container,'small','Option unavailable');return;}
    if(offer.option&&photo)priceControls(s,container,offer.message,offer.option,item.id);
    if(offer.option&&!photo)node(container,'small',optionLine(offer.option));
    buyButton(s,container,status,offer.option,'try_on_shop',{id:item.id,option_version:offer.option?.version});
    if(offer.message&&photo)fittingButton(s,container,status,offer);
    if(offer.saved)node(container,'small',offer.saved);
    else action(container,'Save offer',()=>transact(s,status,async()=>{
      const result=await api(s,'try_on_save_offer',{id:item.id});
      offer.saved=result.offer.saved;
      container.replaceChildren();offerControls(s,item,container,photo);
      window.dispatchEvent(new Event('vp3-ad-offer-saved'));
    }));
  }
  function lookText(item){
    return [item.name,item.notes,item.offer?.product,item.offer?.brand,item.offer?.option?.label].join(' ').toLocaleLowerCase();
  }
  function renderGallery(s){
    const gallery=el('gallery'),search=el('look-search').value.toLocaleLowerCase().trim().split(/\s+/);
    gallery.replaceChildren();
    s.looks.forEach((item,i)=>{
      if(el('favorites').checked&&!item.favorite||!search.every(term=>lookText(item).includes(term)))return;
      const card=node(gallery,'article');
      const title=node(card,'h3',lookTitle(item,i));
      node(card,'small',lookDate(item));
      const image=node(card,'img');image.loading='lazy';image.alt=title.textContent;image.src=item.url;
      const product=node(card,'div');product.className='look-product';
      offerControls(s,item,product,true);
      if(item.notes)node(card,'p',item.notes);
      const status=node(card,'p');status.setAttribute('role','status');
      function save(change){
        void transact(s,status,async()=>{
          const fields={name:item.name||'',notes:item.notes||'',favorite:!!item.favorite,...change};
          const result=await api(s,'try_on_edit',{id:item.id,version:item.version||'',...fields});
          Object.assign(item,fields,{version:result.version});renderGallery(s);
          el('looks-status').textContent='Look saved.';
        });
      }
      const star=action(card,item.favorite?'★ Favorite':'☆ Favorite',()=>save({favorite:!item.favorite}));
      star.setAttribute('aria-pressed',String(!!item.favorite));
      const edit=node(card,'details');node(edit,'summary','Edit look');
      const name=node(node(edit,'label','Name'),'input');name.maxLength=80;name.value=item.name||'';
      const notes=node(node(edit,'label','Private notes'),'textarea');notes.maxLength=500;notes.value=item.notes||'';
      action(edit,'Save changes',()=>save({name:name.value.trim(),notes:notes.value.trim()}));
      action(edit,'Remove from My Looks',()=>{
        if(!confirm('Remove this look and its notes from My Looks? Its original Chat image and any saved offer will remain.'))return;
        void transact(s,status,async()=>{
          await api(s,'try_on_remove',{id:item.id,version:item.version||''});
          s.looks=s.looks.filter(row=>row!==item);renderGallery(s);
          el('looks-status').textContent='Removed from My Looks. The original image remains in Chat.';
        });
      });
    });
    el('looks-status').textContent=gallery.childElementCount?'':(s.looks.length?'No matching looks on this page.':'Your completed private previews will appear here.');
  }
  async function gallery(s,older=false){
    const epoch=s.galleryEpoch=(s.galleryEpoch||0)+1;
    const status=el('looks-status');
    status.textContent='Loading private looks…';el('older').hidden=true;
    if(!older){s.looks=[];el('gallery').replaceChildren();}
    try{
      const result=await library(s,older?s.galleryPage:0);
      if(!el('looks').open||s.galleryEpoch!==epoch)return;
      s.galleryPage=result.next;s.looks=combine(s.looks,result.previews);
      el('older').hidden=!result.next;renderGallery(s);
    }catch(error){if(current(s)&&s.galleryEpoch===epoch)status.textContent=error.message;}
  }
  el('look-search').oninput=el('favorites').onchange=()=>{if(session?.looks)renderGallery(session);};
  el('older').onclick=()=>void gallery(session,true);
  el('looks').ontoggle=()=>{
    const s=session;if(!s||!current(s)||el('looks').hidden)return;
    if(el('looks').open){el('compare').open=false;void gallery(s);}
    else{el('gallery').replaceChildren();s.looks=[];}
  };
  const prefFields=['brands','styles','categories'];
  async function preferences(s,operation,extra={}){
    const status=el('pref-status');
    await transact(s,status,async()=>{
      const data=await api(s,operation,extra);
      s.prefVersion=data.version;
      if(operation!=='try_on_restore')for(const key of prefFields)el(key).value=data.preferences[key].join(', ');
      const list=el('dismissed');list.replaceChildren();
      if(!data.dismissed.length)node(list,'small','No dismissed campaigns.');
      for(const {label,campaign,dismissed_at} of data.dismissed){
        const row=node(list,'div',label+' ');
        action(row,'Restore',()=>preferences(s,'try_on_restore',{campaign,dismissed_at}));
      }
      el('pref-fields').hidden=false;
      status.textContent=operation==='try_on_preferences'?'':operation==='try_on_restore'?'Campaign restored.':'Shopping preferences saved.';
    });
  }
  el('preferences').ontoggle=()=>{
    const s=session;if(!s||!current(s)||!el('preferences').open||el('preferences').hidden)return;
    if(busy(s)){el('preferences').open=false;return;}
    el('pref-fields').hidden=true;void preferences(s,'try_on_preferences');
  };
  el('pref-clear').onclick=()=>{
    for(const key of prefFields)el(key).value='';
    el('pref-status').textContent='Save preferences to clear your lists on all devices.';
  };
  el('pref-save').onclick=()=>preferences(session,'try_on_preferences_save',{
    version:session.prefVersion,...Object.fromEntries(prefFields.map(key=>[key,el(key).value]))});
  // These commands run inside the active Chat. Search phrases and private notes stay out of model prompts.
  function lookupCommand(value){
    const text=value.trim();
    const watchText=text.replace(/^i like (?:that |the )?(.+?) in my saved looks[.!]?\s+(?:let me know|notify me) when /i,'let me know when $1 ');
    const shopping=/^(\/shop|\/watch|watch for|let me know when|notify me when)\b\s*(.*)$/i.exec(watchText);
    if(shopping&&(shopping[1].startsWith('/')||/\b(?:in stock|restock(?:ed|s)?|price|on sale)\b|\b(?:under|below|up to|at most)\s*\$\s*\d/i.test(shopping[2]))){
      const terms=shopping[2].replace(/[.!?]+$/,'');
      const price=/\b(under|below|up to|at most)\s*\$?\s*(\d{1,6}(?:\.\d{1,2})?)$/i.exec(terms);
      let budget=price?.[2]||'';
      if(price&&/^(under|below)$/i.test(price[1]))budget=((Math.round(Number(budget)*100)-1)/100).toFixed(2);
      const query=terms.slice(0,price?.index??terms.length).replace(/\b(?:is|are|available|back in stock|in stock|restocked|restocks|on sale|price|drops|falls|the|my|a|for|in|size|that|saved looks)\b/gi,' ').replace(/\s+/g,' ').trim();
      return {shopping:true,watch:shopping[1].toLowerCase()!=='/shop',query,budget};
    }
    const list=/^(?:\/looks|show (?:me )?my (favorite )?looks)\b\s*(.*)$/i.exec(text);
    if(list)return {favorites:!!list[1],query:list[2].replace(/[.!?]+$/,'')};
    const pair=/^(?:\/compare|compare my looks|show me (?:the )?(?=.+\bi tried on\b))\s+(.+?)\s+(?:vs\.?|and|alongside|with)\s+([^.!?]+)/i.exec(text.replace(/^show me (?:the )?(.+?) i tried on\b/i,'/compare $1 i tried on'));
    if(!pair)return null;
    return {terms:pair.slice(1).map(term=>({
      query:term.replace(/\b(?:the|one|i tried on|last week)\b/gi,' ').trim().toLocaleLowerCase().split(/\s+/),
      lastWeek:/\blast week\b/i.test(term)
    }))};
  }
  async function lookup(s,command){
    if(command.shopping){
      el('shopping').open=true;el('shop-query').value=command.query;el('shop-budget').value=command.budget;
      return shopSearch(s,command.watch);
    }
    if(!command.terms){
      el('look-search').value=command.query;el('favorites').checked=command.favorites;el('looks').open=true;return;
    }
    const end=new Date();end.setHours(0,0,0,0);end.setDate(end.getDate()-(end.getDay()+6)%7);
    const start=new Date(end);start.setDate(start.getDate()-7);
    let before=0,items=[],ids=[];
    do{
      const result=await library(s,before);
      items=combine(items,result.previews);before=result.next;ids=[];
      for(const term of command.terms){
        const found=items.find(item=>{
          const date=new Date(item.created_at.replace(' ','T').replace(/^(.*T\d\d:\d\d:\d\d)$/,'$1Z'));
          return !ids.includes(item.id)&&(!term.lastWeek||date>=start&&date<end)
            &&term.query.every(word=>word&&lookText(item).includes(word));
        });
        if(found)ids.push(found.id);
      }
    }while(before&&ids.length<2);
    if(ids.length<2){
      el('looks').open=true;
      say('I couldn’t find both looks in this Chat. Check the names or try a shorter search.');return;
    }
    s.requestedPair=ids;s.requestedLooks=items;el('compare').open=true;
  }
  const busy=s=>s.busy||s.fitting;
  function current(s){return s===session&&dialog.open&&privateChat()&&chat()===s.cid&&!s.controller.signal.aborted;}
  function check(s){if(!current(s))throw new DOMException('Chat changed.','AbortError');}
  const savedKey=s=>['vp3:try-on',owner,agent,s.cid].join(':');
  function approvedPortrait(s){
    const a=s.likeness?.portrait,b=s.portrait?.choice;
    return Boolean(a&&b&&a.kind===b.kind&&a.id===b.id&&a.revision===b.revision);
  }
  function update(s){
    if(!current(s))return;
    for(const name of ['product','portrait']){
      const img=el(name),url=s[name]?.preview;
      img.hidden=!url;if(url)img.src=url;else img.removeAttribute('src');
    }
    const chosen=s.portrait?.choice,approved=s.likeness?.portrait,matches=approvedPortrait(s);
    const live=s.sponsored?.enabled&&s.sponsored.available,guest=chosen?.kind==='portrait'&&chosen.id!==s.self;
    el('sponsor-box').hidden=sampleTest||!!campaignKey||s.offerId;
    el('placement').checked=s.changingAds??!!s.sponsored?.enabled;
    el('personal').checked=s.changingLikeness??matches;el('revoke').hidden=!approved||matches;
    el('policy').textContent=!s.sponsored?'Loading preferences…':!s.sponsored.ready?'Run Database Upgrade to enable matching.':
      !s.sponsored.available?'Matching is paused. Enable the Advertising Specialist to resume.':
      live?'Each product you select uploads immediately for matching. Your agent can post one ad per product in this Chat each day. Each campaign can appear once every 24 hours across your Chats.':
      'Off. Turn on to upload the selected product immediately and match it against published campaigns.';
    el('portrait-policy').textContent=guest?'Guest portraits are for private try-ons only.':
      matches?(live?'Approved portrait shown above. Each personalized ad uses one additional image request.':'Your portrait permission is saved. Automatic ads are off.'):
      'Choose and approve your own portrait before selecting a product. Otherwise any match uses brand artwork.';

    el('generate').disabled=(campaignKey&&!s.campaignReady)||!s.product||!s.portrait||busy(s)||!!s.frame||!!s.stream;
    for(const button of dialog.querySelectorAll('button:not([data-close]):not([data-generate]),select,input,textarea'))button.disabled=busy(s);
    if(campaignKey){el('placement').disabled=true;el('scenario').disabled=true;el('match').hidden=true;}
    // A fitting locks its inputs, but the shopper can still withdraw either permission.
    el('placement').disabled=s.busy||!s.sponsored?.ready||((s.fitting||!s.sponsored.available)&&!s.sponsored.enabled)||!!campaignKey||s.offerId;
    el('personal').disabled=Boolean(campaignKey)||s.busy||!s.likeness||!s.portrait||(!matches&&(s.fitting||!live||guest));
    el('revoke').disabled=s.busy;
    if(!campaignKey)el('match').disabled=busy(s)||(!live&&el('scenario').value==='photo');
    if(campaignKey){el('approved').hidden=!approved;el('revoke').hidden=true;}
  }
  function stopCamera(s){
    ++s.cameraVersion;s.stream?.getTracks().forEach(t=>t.stop());s.stream=null;
    dialog.querySelector('video').srcObject=null;el('camera-box').hidden=true;
  }
  function clearCrop(s){s.frame=null;el('crop').hidden=true;const c=dialog.querySelector('canvas');c.width=c.height=1;}
  function reset(){
    const s=session;if(!s)return;session=null;s.controller.abort();stopCamera(s);clearCrop(s);
    for(const url of s.urls)URL.revokeObjectURL(url);
    for(const n of ['product','portrait','output']){el(n).removeAttribute('src');el(n).hidden=true;}
    el('grants').replaceChildren(new Option('Choose a portrait',''));el('details').value='';el('remember').checked=false;say('');
    el('compare').open=el('looks').open=el('preferences').open=false;clearComparison();
    el('gallery').replaceChildren();el('dismissed').replaceChildren();
    el('shopping').open=false;el('shop-query').value=el('shop-budget').value=el('shopping-status').textContent='';
    el('watch-list').replaceChildren();el('picks').replaceChildren();clearOptions(s);
    el('favorites').checked=false;
    for(const field of ['look-search','brands','styles','categories'])el(field).value='';
    for(const field of ['looks-status','pref-status'])el(field).textContent='';
    el('pref-fields').hidden=el('older').hidden=true;
    clearMatch();adStatus('');el('placement').checked=false;el('personal').checked=false;el('personal-label').hidden=false;el('testing').open=false;el('scenario').value='photo';
    el('trace').hidden=true;el('marketing').hidden=true;el('retest-note').hidden=true;
    if(dialog.open)dialog.close();
  }
  async function api(s,action,more={}){
    check(s);
    const resp=await fetch(cfg.endpoint,{method:'POST',credentials:'same-origin',cache:'no-store',signal:s.controller.signal,
      headers:{'Content-Type':'application/json','X-VP3-Working-Attention':cfg.workingAttentionBinding},
      body:JSON.stringify({action,csrf_token:cfg.csrf,agent_id:agent,conversation_id:s.cid,...more})});
    const data=await resp.json();check(s);if(!resp.ok||!data.ok)throw Error(data.error||'Image request failed.');return data;
  }
  async function getMedia(s,id){
    const r=await api(s,'reference',{asset_id:id});
    return {choice:{kind:'media',id,revision:r.reference.revision},preview:r.asset.url};
  }
  function showChoice(s,name,value){
    check(s);
    if(name==='product'&&s.offerId&&s.offeredProduct&&s.offeredProduct!==value){
      clearOptions(s);
      el('provider-note').textContent='This replacement product will make a private preview without a shopping link.';
    }
    if(name==='product'){changeMatch();s.testId=null;s.brandAsset=null;el('marketing').hidden=true;el('retest-note').hidden=true;el('trace').hidden=true;}s[name]=value;s.request=null;el('output').hidden=true;update(s);
    if(name==='product')startMatching(s);
  }
  function startMatching(s){
    const value=s.product;
    adStatus('');
    if(!value||campaignKey||s.offerId||(!sampleTest&&(!s.sponsored?.enabled||!s.sponsored.available||el('scenario').value!=='photo')))return;
    const epoch=s.sponsored?.version;
    const active=()=>current(s)&&s.product===value&&(sampleTest||s.sponsored?.version===epoch);
    void observeProduct(s,value,epoch,active).catch(error=>{if(active())adStatus(error.message);});
  }
  async function observeProduct(s,value,epoch,active){
    const outfit=sampleTest&&el('outfit').checked;
    const photo=approvedPortrait(s)?s.portrait.choice:null;
    const permission=s.likeness?.version;
    const product=value.choice||await upload(s,'product');
    if(!active())return;
    adStatus('Your Agent is checking this product.');
    const options=sampleTest?{samples_only:true,own_outfit:outfit,owner_confirmed:outfit}:{sponsored_version:epoch};
    if(!sampleTest&&photo&&approvedPortrait(s)&&permission===s.likeness?.version)Object.assign(options,{portrait:photo,permission});
    const result=await api(s,'try_on_product_interest',{product,...options});
    if(!active())return;
    if(!sampleTest&&el('scenario').value==='photo')showMatch(result.match);
    if(!result.generation){
      if(result.match.winner)await runtime()?.syncConversation?.(s.cid);
      if(active())adStatus(result.existing?'This product already has a sponsored card in Chat.':
        result.free_fallback?'Brand artwork posted in Chat. No render charge.':result.match.reason+(result.match.winner?' See the sponsored card in Chat.':''));
      return;
    }
    let job=result.generation;
    adStatus(result.match.reason+' Creating your ad…');
    while(['queued','generating','approved','executing'].includes(job.status)){
      await new Promise(r=>setTimeout(r,1200));if(!active())return;
      job=(await api(s,'tick',{generation_id:job.id})).generation;
    }
    if(!active())return;
    await runtime()?.syncConversation?.(s.cid);
    if(!active())return;
    if(job.status!=='completed')throw Error(sampleTest?'The test ad could not be rendered.':'Personalization stopped. Check Chat for available brand artwork.');
    adStatus(result.match.reason+(sampleTest?' Your test ad is in Chat.':' Your personalized ad is in Chat.'));
  }
  async function setPortrait(s,choice){
    const token=++s.portraitVersion;
    let value;
    if(choice.kind==='portrait')value={choice,preview:(await api(s,'try_on_portrait',{portrait:choice})).image};
    else {value=await getMedia(s,choice.id);if(value.choice.revision!==choice.revision)throw Error('Your saved portrait changed. Choose it again.');}
    if(token!==s.portraitVersion)return;showChoice(s,'portrait',value);
  }
  async function open(options){
    if(!privateChat())throw Error('Open your private Agent Chat first.');
    const cid=chat()||await runtime().ensureConversation();if(!privateChat()||chat()!==cid||!cid)throw Error('Open a saved private Chat.');
    if(session&&current(session))return session;
    if(session?.awaitingShare&&session.cid===cid){session.awaitingShare=false;dialog.showModal();update(session);return session;}
    const offer=options?.offerMessage||0;
    if(offer&&(!Number.isSafeInteger(offer)||offer<1||options.cid!==cid||campaignKey||sampleTest))throw Error('Open this offer in its original private Chat.');
    reset();const s={cid,offerId:offer,controller:new AbortController(),urls:[],cameraVersion:0,productVersion:0,portraitVersion:0,busy:false,fitting:false};
    el('testing').hidden=!!offer||sampleTest;
    el('shopping').hidden=el('compare').hidden=el('looks').hidden=el('preferences').hidden=!!campaignKey||sampleTest;
    el('provider-note').textContent=defaultProviderNote;
    session=s;dialog.showModal();update(s);
    if(s.offerId){
      el('testing').hidden=true;
      el('provider-note').textContent='This fitting uses the advertised product. Choose a portrait and generate a private preview. Both references go to your configured image provider.';
    }
    if(sampleTest){
      dialog.querySelector('#vp3-try-title').textContent='Try products with your Agent';
      el('subject').hidden=true;el('testing').hidden=true;el('placement').parentElement.hidden=true;el('details').parentElement.hidden=true;
      el('generate').hidden=true;el('outfit-label').hidden=false;el('outfit').checked=false;
      el('upload').textContent='Upload product or try-on photo';
      el('provider-note').textContent='Your Agent checks each selected photo for a sample campaign match. A match uses one image request and posts the rendered ad in Chat. Your saved ad likeness applies when available. Advertiser charge $0.00.';
      const info=await api(s,'try_on_sample_info');
      const recent=el('recent');recent.replaceChildren(new Option('Choose a saved image',''));
      for(const photo of info.recent_photos||[])recent.add(new Option(photo.label,String(photo.id)));
      el('recent-label').hidden=recent.options.length<2;
    }
    if(campaignKey){
      el('trial').hidden=false;el('provider-note').hidden=true;el('generate').textContent='Run private test';el('testing').open=true;
      el('scenario').parentElement.hidden=true;el('placement').parentElement.hidden=true;el('details').parentElement.hidden=true;
      dialog.querySelectorAll('[data-live-only]').forEach(note=>note.hidden=true);
      try{
        const info=await api(s,'try_on_campaign_info',{campaign:campaignKey});
        el('test-title').textContent=info.product;s.campaignReady=true;
      }catch(error){if(current(s))say(error.message);return s;}
    }
    const initial=s.portraitVersion;
    try{
      const {portraits,likeness,sponsored,self_participant_id}=await api(s,'try_on_portraits');
      s.likeness=likeness;s.sponsored=sponsored;s.self=Number(self_participant_id);update(s);s.grants=portraits.map(p=>({kind:'portrait',id:Number(p.id),revision:p.revision}));
      portraits.forEach((p,i)=>el('grants').add(new Option(p.display_name,String(i))));
      if(offer&&!s.productVersion)await loadOffer(s,offer);
      if(options?.watchRef){s.alertRef=options.watchRef;el('shopping').open=true;}
      let saved;try{saved=JSON.parse(localStorage.getItem(savedKey(s)));}catch{}
      const remembered=!!saved;
      if(!saved&&!campaignKey&&!s.offerId&&sponsored?.enabled&&sponsored.available)saved=likeness?.portrait;
      if(!sampleTest&&saved&&s.portraitVersion===initial){
        await setPortrait(s,saved);el('remember').checked=remembered;
        const index=s.grants.findIndex(g=>g.id===saved.id&&g.kind===saved.kind&&g.revision===saved.revision);
        if(index>=0)el('grants').value=String(index);
      }
    }catch(error){if(current(s))say(error.message);}
    check(s);return s;
  }
  const trigger=document.createElement('button');trigger.type='button';trigger.textContent='Try this on';trigger.className='vp3-image-upload-button';
  tools.prepend(trigger);
  const campaigns=document.createElement('a');campaigns.textContent='Advertising Specialist';campaigns.className='vp3-chat-advertising';
  campaigns.href=new URL('advertising.php',location.href).href;tools.append(campaigns);
  function act(fn){return async()=>{const s=session;try{await fn(s);}catch(e){if((!s||current(s))&&e.name!=='AbortError')say(e.message);}};}
  trigger.onclick=act(open);el('close').onclick=reset;dialog.addEventListener('close',()=>{if(!dialog.open&&!session?.awaitingShare)reset();});
  for(const evt of ['stonefellow:chat-context-changing','vp3:participant-selection-changed','vp3:participant-task-context','pagehide'])window.addEventListener(evt,reset);
  function canvasBlob(canvas){return new Promise((ok,no)=>canvas.toBlob(b=>b?ok(b):no(Error('Photo could not be read.')),'image/jpeg',.9));}
  async function decode(url){const img=new Image();img.src=url;await img.decode();return img;}
  function normalized(img){
    const w=img.videoWidth||img.naturalWidth||img.width,h=img.videoHeight||img.naturalHeight||img.height;
    if(!w||!h||w*h>65e6)throw Error('Choose a smaller image.');
    const scale=Math.min(1,1400/Math.max(w,h)),c=document.createElement('canvas');c.width=Math.max(1,Math.round(w*scale));c.height=Math.max(1,Math.round(h*scale));
    const ctx=c.getContext('2d');ctx.fillStyle='#fff';ctx.fillRect(0,0,c.width,c.height);ctx.drawImage(img,0,0,c.width,c.height);return c;
  }
  async function choose(s,name,file){
    check(s);if(busy(s)||!file)return;
    const version=++s[name+'Version'];
    if(!file.type.startsWith('image/')||file.type==='image/svg+xml'||file.size>20*1024*1024)throw Error('Choose a camera photo or screenshot up to 20 MB.');
    const url=URL.createObjectURL(file);let blob;
    try{blob=await canvasBlob(normalized(await decode(url)));}finally{URL.revokeObjectURL(url);}
    check(s);if(s[name+'Version']!==version)return;
    const preview=URL.createObjectURL(blob);s.urls.push(preview);
    if(name==='portrait')el('grants').value='';
    showChoice(s,name,{blob,preview});say('');
  }
  function fileInput(name,picker,button){
    el(button).onclick=()=>el(picker).click();
    el(picker).onchange=act(async s=>{const file=el(picker).files[0];el(picker).value='';await choose(s,name,file);});
  }
  fileInput('product','file','upload');fileInput('portrait','face','load');
  for(const [picker,name] of [['native','product'],['native-face','portrait']])el(picker).onchange=act(async s=>{
    const file=el(picker).files[0];el(picker).value='';await choose(s,name,file);
  });
  async function camera(s,name){
    stopCamera(s);clearCrop(s);const version=s.cameraVersion;
    if(!navigator.mediaDevices?.getUserMedia){el(name==='product'?'native':'native-face').click();return;}
    const stream=await navigator.mediaDevices.getUserMedia({audio:false,video:{facingMode:{ideal:name==='product'?'environment':'user'}}});
    if(!current(s)||s.cameraVersion!==version||busy(s)){stream.getTracks().forEach(t=>t.stop());return;}
    s.stream=stream;s.cameraRole=name;const video=dialog.querySelector('video');video.srcObject=stream;el('camera-box').hidden=false;update(s);await video.play();
  }
  el('camera').onclick=act(s=>camera(s,'product'));el('selfie').onclick=act(s=>camera(s,'portrait'));
  el('stop').onclick=()=>{stopCamera(session);update(session);};
  el('snap').onclick=act(async s=>{const c=normalized(dialog.querySelector('video')),name=s.cameraRole;stopCamera(s);await choose(s,name,await canvasBlob(c));});
  for(const ev of ['dragover','drop','paste'])dialog.addEventListener(ev,e=>{
    const file=(e.dataTransfer||e.clipboardData)?.files?.[0];if(ev==='dragover'||file)e.preventDefault();
    if(file)void act(s=>choose(s,'product',file))();
  });
  el('grants').onchange=act(async s=>{
    s.portrait=null;++s.portraitVersion;update(s);
    if(el('grants').value!=='')await setPortrait(s,s.grants[Number(el('grants').value)]);
  });
  el('remember').onchange=()=>{if(!el('remember').checked)localStorage.removeItem(savedKey(session));};
  const cropCanvas=dialog.querySelector('canvas'),edges={};
  for(const [name,v] of [['left',0],['top',0],['right',100],['bottom',100]]){
    const label=document.createElement('label'),range=document.createElement('input');range.type='range';range.min='0';range.max='100';range.value=v;
    label.append(name,range);el('edges').append(label);edges[name]=range;range.oninput=()=>draw(session);
  }
  function bounds(){
    const x=Number(edges.left.value)/100,y=Number(edges.top.value)/100;
    return [x,y,Number(edges.right.value)/100-x,Number(edges.bottom.value)/100-y];
  }
  function draw(s){
    if(!s?.frame)return;
    const c=cropCanvas,ctx=c.getContext('2d');ctx.drawImage(s.frame,0,0,c.width,c.height);
    const [x,y,w,h]=bounds();ctx.strokeStyle='#00ffba';ctx.lineWidth=4;ctx.strokeRect(x*c.width,y*c.height,w*c.width,h*c.height);
    el('use').disabled=w<=0||h<=0;
  }
  function point(e){const r=cropCanvas.getBoundingClientRect();return [e.clientX-r.left,e.clientY-r.top].map((n,i)=>Math.min(100,Math.max(0,Math.round(100*n/(i?r.height:r.width)))));}
  cropCanvas.onpointerdown=e=>{cropCanvas.setPointerCapture(e.pointerId);session.anchor=point(e);};
  cropCanvas.onpointermove=e=>{if(!session?.anchor||!cropCanvas.hasPointerCapture(e.pointerId))return;const a=session.anchor,b=point(e);
    [edges.left.value,edges.right.value]=[Math.min(a[0],b[0]),Math.max(a[0],b[0])];[edges.top.value,edges.bottom.value]=[Math.min(a[1],b[1]),Math.max(a[1],b[1])];draw(session);};
  cropCanvas.onlostpointercapture=()=>{if(session)session.anchor=null;};
  async function freeze(s){
    const image=window.VP3AgentScreenShare?.productFrame?.();
    if(!image){
      if(!window.VP3AgentEyes?.open)throw Error('Start Agent Eyes screen sharing, then choose the product.');
      stopCamera(s);s.awaitingShare=true;dialog.close();window.VP3AgentEyes.open('screen-sharing');return;
    }
    stopCamera(s);const img=await decode(image);check(s);s.frame=img;cropCanvas.width=img.width;cropCanvas.height=img.height;
    edges.left.value=edges.top.value=0;edges.right.value=edges.bottom.value=100;el('crop').hidden=false;draw(s);update(s);
  }
  el('screen').onclick=act(freeze);el('discard').onclick=()=>{clearCrop(session);update(session);};
  el('use').onclick=act(async s=>{
    const img=s.frame,[x,y,w,h]=bounds();if(!img||w<=0||h<=0)return;
    const c=document.createElement('canvas');c.width=Math.max(1,Math.round(w*img.width));c.height=Math.max(1,Math.round(h*img.height));
    c.getContext('2d').drawImage(img,x*img.width,y*img.height,w*img.width,h*img.height,0,0,c.width,c.height);
    clearCrop(s);await choose(s,'product',await canvasBlob(c));
  });
  async function upload(s,name){
    const item=s[name];if(item.choice)return item.choice;
    // Match and preview share just the upload, never each other's analysis or render.
    if(!item.uploading)item.uploading=uploadPhoto(s,name,item).finally(()=>{delete item.uploading;});
    return item.uploading;
  }
  async function uploadPhoto(s,name,item){
    const post=async(action,fields)=>{
      check(s);const form=new FormData();form.set('csrf_token',cfg.csrf);form.set('action',action);for(const [k,v] of Object.entries(fields))form.set(k,v);
      const r=await fetch(cfg.uploadEndpoint,{method:'POST',headers:{'X-VP3-Media-Owner':owner},body:form,credentials:'same-origin',signal:s.controller.signal});
      const data=await r.json();check(s);if(!r.ok||!data.ok)throw Error(data.error||'Photo upload failed.');return data;
    };
    const filename='Try-on '+name+'.jpg';
    const {token,chunk_size}=await post('begin',{media_type:'photo',mime_type:'image/jpeg',title:filename,original_name:filename,source:'chat_image_reference'});
    const size=Math.min(1024*1024,Number(chunk_size)||1024*1024),total=Math.ceil(item.blob.size/size);
    for(let i=0;i<total;i++)await post('chunk',{token,index:String(i),total_chunks:String(total),chunk:item.blob.slice(i*size,(i+1)*size,'image/jpeg')});
    const done=await post('finish',{token});item.choice=(await getMedia(s,done.asset.id)).choice;return item.choice;
  }
  function clearMatch(){
    el('destination').hidden=true;el('destination').removeAttribute('href');
    for(const field of ['observation','keywords']){el(field).textContent='';el(field).hidden=true;}
    el('reason').textContent='';el('creative').hidden=true;el('creative').removeAttribute('src');
  }
  function showMatch(match){
    const prefix=match.campaign?match.campaign.brand+' · '+match.campaign.product+'. ':'';
    const description=el('observation'),keywords=el('keywords');
    description.hidden=!match.description;
    description.textContent=match.description?'What the agent sees: '+match.description:'';
    const terms=match.advertising_keywords??match.keywords??[];
    keywords.hidden=!terms.length;
    keywords.textContent=terms.length?'Advertising keywords: '+terms.join(', '):'';
    const rankings=match.campaign&&match.winner?.startsWith('ad-')?(match.eligible||[]).slice(0,4).map(row=>row.label+' ('+row.hits.join(', ')+')'):[];
    el('reason').textContent=prefix+match.reason+(rankings.length>1?' Ranked campaigns: '+rankings.join(' • '):'');
    const link=el('destination'),destination=match.campaign?.affiliate_url;
    link.hidden=!destination;
    if(campaignKey||match.winner?.startsWith('ad-')){link.hidden=true;link.removeAttribute('href');}
    else if(destination){link.href=destination;link.textContent='Shop '+match.campaign.product+' at '+match.campaign.brand;}
    else link.removeAttribute('href');
    el('creative').hidden=!match.creative;
    if(match.creative)el('creative').src=match.creative;else el('creative').removeAttribute('src');
  }
  async function previewMatch(s,product){
    const scenario=el('scenario').value;
    if(scenario==='photo'){
      if(!s.product)throw Error('Add a product photo first.');
      say('Analyzing the product photo for campaign keywords…');
      return api(s,'try_on_ad_preview',{scenario,product:product||await upload(s,'product')});
    }
    return api(s,'try_on_ad_preview',{scenario,details:el('details').value});
  }
  el('match').onclick=act(async s=>{
    if(busy(s))return;
    s.busy=true;update(s);
    try{const result=await previewMatch(s);showMatch(result.match);say('');}
    finally{if(current(s)){s.busy=false;update(s);}}
  });
  function changeMatch(){
    if(session){session.request=null;session.matchVersion=(session.matchVersion||0)+1;}
    clearMatch();
  }
  el('details').oninput=changeMatch;el('scenario').onchange=()=>{changeMatch();update(session);};
  el('placement').onchange=act(async s=>{
    const enabled=el('placement').checked;
    s.changingAds=enabled;s.busy=true;update(s);
    try{
      const result=await api(s,'try_on_sponsored',{enabled,version:s.sponsored.version});
      s.sponsored={...s.sponsored,...result.sponsored};clearMatch();
      adStatus(enabled?'Matching is on.':'Sponsored matching is off. You can still generate private previews.');
      if(!s.fitting&&el('scenario').value!=='photo')s.request=null;
      if(enabled&&s.product)startMatching(s);
    }catch(error){
      if(current(s))adStatus(error.message);
    }finally{if(current(s)){delete s.changingAds;s.busy=false;update(s);}}
  });
  async function saveLikeness(s,enabled){
    if(s.busy||!s.likeness)return;
    s.changingLikeness=enabled;s.busy=true;update(s);
    try{
      const portrait=enabled?await upload(s,'portrait'):null;
      const result=await api(s,'try_on_likeness',{enabled,owner_confirmed:enabled,version:s.likeness.version,portrait});
      s.likeness=result.likeness;
      if(!s.fitting&&el('scenario').value!=='photo')s.request=null;
      adStatus(enabled?'Likeness enabled for ads using this portrait.':'Likeness turned off for future ads.');
    }catch(error){
      if(current(s))adStatus(error.message);
    }finally{if(current(s)){delete s.changingLikeness;s.busy=false;update(s);}}
  }
  el('personal').onchange=act(s=>saveLikeness(s,el('personal').checked));
  el('revoke').onclick=act(s=>saveLikeness(s,false));

  async function privateFit(s){
    if(!s.product||!s.portrait)throw Error('Choose your product and portrait first.');
    const result=await window.VP3PrivateCampaignTest.fit(s.portrait.preview,s.product.preview,
      Number(el('fit-x').value)/100,Number(el('fit-y').value)/100,Number(el('fit-size').value)/100);
    check(s);el('output').src=result.canvas.toDataURL('image/jpeg',.88);el('output').hidden=false;return result;
  }
  el('recent').onchange=act(async s=>{
    const id=Number(el('recent').value);if(!id)return;
    const version=++s.productVersion;
    const value=await getMedia(s,id);
    if(s.productVersion===version)showChoice(s,'product',value);
  });
  el('approved').onclick=act(s=>setPortrait(s,s.likeness.portrait));
  el('adjust').onclick=act(privateFit);
  for(const n of ['fit-x','fit-y','fit-size'])el(n).onchange=act(async s=>{s.request=null;await privateFit(s);});
  el('marketing').onclick=act(async s=>{
    if(!s.brandAsset||!window.VP3InitiativeWorkbench)throw Error('Open Marketing in your private Agent Chat.');
    const source=String(s.brandAsset),prompt=s.marketingPrompt;
    const campaignTest=s.testId;
    if(campaignTest){
      const form=new FormData();form.set('csrf_token',cfg.csrf);form.set('action','capture');form.set('product',s.product.blob,'product.jpg');
      const target=new URL('ad-art-draft.php',location.href);target.searchParams.set('t',campaignTest);
      const response=await fetch(target,{method:'POST',body:form,signal:s.controller.signal,credentials:'same-origin'});
      check(s);if(!response.ok)throw Error((await response.text()).slice(0,200));
    }
    reset();window.VP3InitiativeWorkbench.open('marketing',source,{productId:s.marketingProduct,campaignTest,marketingPrefill:{level:1,prompt}});
  });
  async function privateTest(s){
    const fit=await privateFit(s);
    if(el('remember').checked){
      const choice=await upload(s,'portrait');
      try{localStorage.setItem(savedKey(s),JSON.stringify(choice));}catch{}
    }
    const digest=await crypto.subtle.digest('SHA-256',await s.product.blob.arrayBuffer());
    const photo_sha256=Array.from(new Uint8Array(digest),v=>v.toString(16).padStart(2,'0')).join('');
    const result=await api(s,'try_on_campaign_match',{campaign:campaignKey,request:s.request,photo_sha256,portrait:s.portrait?.choice||null,...fit.observation});
    showMatch(result.match);el('trace').hidden=true;
    s.testId=result.test||null;el('retest-note').hidden=!s.testId||!result.marketing_asset;
    s.brandAsset=result.marketing_asset;s.marketingProduct=result.product_id;
    s.marketingPrompt=('Review this private campaign test for '+result.product+'. Observed: '+result.match.description+
      ' Matching terms: '+result.match.advertising_keywords.join(', ')+'. Suggest one creative change for owner review.').slice(0,600);
    el('marketing').hidden=!s.brandAsset||!window.VP3InitiativeWorkbench;
    if(!result.test){say(result.match.reason);return;}
    const trace=new URL('ad-campaign-test.php',location.href);trace.searchParams.set('t',result.test);
    el('trace').href=trace;el('trace').hidden=false;
    if(!result.match.winner){say('No campaign matched. Review the observed keywords.');return;}
    let render=null,portrait=null;
    if(el('personal').checked){
      portrait=await upload(s,'portrait');
      const artwork=new URL(result.match.creative,location.href);
      if(artwork.origin!==location.origin)throw Error('Campaign artwork is unavailable.');
      s.personalized={blob:await window.VP3PrivateCampaignTest.personalize(fit.canvas,artwork.href)};
      render=await upload(s,'personalized');
    }
    await api(s,'try_on_campaign_card',{campaign:campaignKey,test:result.test,render,portrait,permission:s.likeness?.version||''});
    await runtime()?.syncConversation?.(s.cid);
    say(result.won?'Your campaign won. The private sponsored card is in this Chat.':'Another campaign won. Its private preview is in this Chat.');
  }
  el('generate').onclick=act(async s=>{
    if(!current(s)||busy(s)||!s.product||!s.portrait)return;
    s.fitting=true;update(s);s.request??=crypto.randomUUID().replaceAll('-','');
    try{
      if(campaignKey){await privateTest(s);return;}
      say('Preparing your references…');
      const portrait=await upload(s,'portrait'),product=await upload(s,'product');
      if(el('remember').checked){try{localStorage.setItem(savedKey(s),JSON.stringify(portrait));}catch{}}
      // Upload already handled live matching. A private fitting never requests another placement.
      const test=!sampleTest&&!s.offerId&&el('testing').open&&el('scenario').value!=='photo'&&el('placement').checked
        ?{test_ad:{scenario:el('scenario').value,likeness:el('personal').checked}}:{};
      const link=s.offerId&&s.product===s.offeredProduct?{offer_message:s.offerId,option:s.option?.id,option_version:s.option?.version}:{};
      let {generation}=await api(s,'try_on_generate',{portrait,product,...link,request:s.request,confirmed:true,details:el('details').value.trim(),...test});
      while(['queued','generating','approved','executing'].includes(generation.status)){
        say('Creating your preview. It will also appear in this Chat.');await new Promise(r=>setTimeout(r,1800));
        generation=(await api(s,'tick',{generation_id:generation.id})).generation;
      }
      if(generation.status!=='completed'||!generation.asset?.available)throw Error(generation.message||'The preview did not complete. Check Image History.');
      el('output').src=generation.asset.url;el('output').hidden=false;say('Preview saved in this Chat. Choose another product to compare.');
      if(el('compare').open)void compare(s);
      if(el('looks').open)void gallery(s);
      await runtime()?.syncConversation?.(s.cid);
      if(test.test_ad){
        try{
          const placement=await api(s,'try_on_ad_result',{parent:generation.id});
          showMatch(placement.match);
          let ad=placement.generation;
          while(ad&&['queued','generating','approved','executing'].includes(ad.status)){
            say('Try-on saved. Creating your personalized ad…');
            await new Promise(r=>setTimeout(r,1800));
            ad=(await api(s,'tick',{generation_id:ad.id})).generation;
          }
          const brandFallback=ad&&ad.status!=='completed';
          check(s);
          if(ad&&runtime()?.openConversation)await runtime().openConversation(s.cid);else await runtime()?.syncConversation?.(s.cid);
          check(s);
          say(brandFallback?'Try-on saved. The sponsored card uses the brand image because the personalized render did not complete.':placement.match.winner?'Try-on and sponsored ad saved in this Chat.':placement.match.analysis==='unavailable'?'Try-on saved. Product photo analysis was unavailable.':'Try-on saved. No campaign matched.');
        }catch(error){if(current(s))say('Try-on saved. '+error.message);}
      }
    }finally{if(current(s)){s.fitting=false;update(s);}}
  });
  if(campaignKey||sampleTest||linkedOffer||linkedWatch){
    let launched=false;
    const start=()=>{
      if(launched||!privateChat())return;
      if(linkedOffer||linkedWatch){
        const url=new URL(location.href),requested=Number(url.searchParams.get('conversation_id'));
        if(!chat()||(requested&&requested!==chat()))return;
        url.searchParams.delete('vp3_offer');url.searchParams.delete('vp3_watch');
        history.replaceState(history.state,'',url);
      }
      launched=true;
      void act(()=>open(linkedOffer?{offerMessage:offerId,cid:chat()}:linkedWatch?{watchRef}:null))();
    };
    window.addEventListener('vp3:chat-context-ready',start);queueMicrotask(start);
  }
  window.VP3TryOn=Object.freeze({open,openOffer:(message,cid)=>open({offerMessage:message,cid}),fromScreen:async()=>freeze(await open()),fromCompanion:async payload=>{
    if(!privateChat()||String(payload.owner)!==owner||Number(payload.agent)!==agent||(payload.chat&&Number(payload.chat)!==chat()))return false;
    if(!/^data:image\/jpeg;base64,[A-Za-z0-9+/=]+$/.test(payload.image)||payload.image.length>450000)return false;
    const s=await open();if(busy(s))return false;
    const file=await (await fetch(payload.image)).blob();await choose(s,'product',file);check(s);
    el('details').value=String(payload.details||'').slice(0,500);return true;
  }});
  document.addEventListener('submit',e=>{
    const input=document.querySelector('#chatInput');if(e.target.id!=='chatForm'||!input)return;
    const command=privateChat()&&!campaignKey&&!sampleTest&&lookupCommand(input.value);
    if(!command&&!/^\s*(?:\/tryon|try this on)[.!?]?\s*$/i.test(input.value))return;
    e.preventDefault();e.stopImmediatePropagation();input.value='';
    void act(async()=>{const s=await open();if(command)await lookup(s,command);})();
  },true);
})();
