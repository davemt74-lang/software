(() => {
  'use strict';
  const cfg=window.VP3_HARDWARE_STORE_V1;
  const thread=document.getElementById('chatThread'),main=thread?.closest('.chat-main');
  const template=document.getElementById('vp3HardwareStoreTemplate');
  if(!cfg||!main||!template)return;
  let current=null,participantActor=0;
  const node=(tag,text,className)=>{const item=document.createElement(tag);if(text!==undefined)item.textContent=String(text);if(className)item.className=className;return item;};
  const labelize=value=>String(value||'').replaceAll('_',' ').replace(/^./,v=>v.toUpperCase());
  const money=(cents,currency='USD')=>Number.isSafeInteger(cents)?new Intl.NumberFormat(undefined,{style:'currency',currency}).format(cents/100):'Price pending';
  const timestamp=value=>{if(value==null)return '';const date=new Date(typeof value==='number'?value*1000:value);return Number.isNaN(date.getTime())?'':date.toLocaleString();};
  const stable=value=>JSON.stringify(value,(_,item)=>item&&typeof item==='object'&&!Array.isArray(item)?Object.fromEntries(Object.entries(item).sort(([a],[b])=>a.localeCompare(b))):item);
  const ownerCurrent=()=>String(window.STONEFELLOW_CHAT?.userId||'')===String(cfg.ownerId)
    &&String(window.STONEFELLOW_CHAT?.workingAttentionBinding||'')===String(cfg.pageBinding||'')
    &&participantActor===0&&!window.VP3ParticipantContinuity?.selectedContext?.();
  const active=s=>current===s&&s.panel.isConnected&&ownerCurrent();
  const field=(s,id)=>s.root.querySelector('#vps-'+id);
  function notify(s,message,error=false){if(!active(s))return;const box=field(s,'status');box.textContent=message;box.dataset.error=String(error);}
  function button(text,work,primary=false){const b=node('button',text,'vps-button'+(primary?' primary':''));b.type='button';if(work)b.addEventListener('click',work);return b;}
  function label(text,input,wide=false){const l=node('label',undefined,'vps-label'+(wide?' wide':''));input.setAttribute('aria-label',text);l.append(node('span',text),input);return l;}
  function input(name,value='',options={}){const i=node('input');i.name=name;i.type=options.type||'text';i.value=value??'';for(const[k,v]of Object.entries(options)){if(k==='type')continue;i[k]=v;}return i;}
  function select(name,choices,value){const i=node('select');i.name=name;for(const [key,title]of choices)i.add(new Option(title,key));i.value=value??'';return i;}
  function textArea(name,value='',max=2000){const i=node('textarea');i.name=name;i.value=value??'';i.maxLength=max;i.rows=3;return i;}
  function checkbox(name,text,checked=false){const i=input(name,'1',{type:'checkbox'});i.checked=checked;const l=node('label',undefined,'vps-check');l.append(i,node('span',text));return l;}
  function note(text,warning=false){return node('div',text,'vps-note'+(warning?' warning':''));}
  function empty(title,description,action){const e=node('div',undefined,'vps-empty');e.append(node('h3',title),node('p',description));if(action)e.append(action);return e;}
  function totals(s,data,estimated=false){const dl=node('dl',undefined,'vps-totals');for(const [name,value]of[
    ['Items',money(data.subtotal_cents,data.currency)],['Shipping',money(data.shipping_cents,data.currency)],
    ['Tax',estimated&&data.tax_mode==='stripe_automatic'?'Calculated at checkout':money(data.tax_cents,data.currency)],
    [estimated?'Estimated total':'Total',money(data.total_cents,data.currency)]])dl.append(node('dt',name),node('dd',value));return dl;}
  async function request(s,action,data={}){
    if(!active(s))throw new Error('Your workspace changed. Reopen the VP3 Store.');
    const controller=new AbortController(),abort=()=>controller.abort();let timedOut=false;
    s.controller.signal.addEventListener('abort',abort,{once:true});
    const timeout=setTimeout(()=>{timedOut=true;controller.abort();},30000);
    s.root.inert=true;
    try {
    const response=await fetch(cfg.endpoint,{method:'POST',credentials:'same-origin',signal:controller.signal,
      headers:{'Content-Type':'application/json','X-VP3-Working-Attention':cfg.pageBinding||''},
      body:JSON.stringify({action,csrf_token:cfg.csrf,owner_id:Number(cfg.ownerId),...data})});
    let result;try{result=await response.json();}catch{throw new Error('The server response could not be read. Refresh the store before starting another order.');}
    if(!active(s))throw new Error('Your workspace changed. Reopen the VP3 Store.');
    if(!response.ok||result.ok!==true){const error=new Error(result.error||'This VP3 Store request could not be completed.');error.status=response.status;throw error;}
    return result;
    } catch(error){if(timedOut)throw new Error('The store request timed out. Check My orders before starting another payment or quote.');throw error;}
    finally {clearTimeout(timeout);s.controller.signal.removeEventListener('abort',abort);if(active(s))s.root.inert=false;}
  }
  async function operation(s,work){
    if(s.busy||!active(s))return;s.busy=true;s.root.setAttribute('aria-busy','true');
    // FormData intentionally excludes disabled controls: preserve form values while blocking interaction.
    const disabled=[...s.root.querySelectorAll('button')].map(e=>[e,e.disabled]);for(const[e]of disabled)e.disabled=true;
    try{await work();}catch(error){if(error.name!=='AbortError')notify(s,error.message,true);}
    finally{if(active(s)){for(const[e,value]of disabled)if(e.isConnected)e.disabled=value;s.root.inert=false;s.root.removeAttribute('aria-busy');s.busy=false;}}
  }
  function apply(s,result){
    for(const key of['catalog','cart','orders','settings','launch'])if(result[key]!==undefined)s[key]=result[key];
    if(typeof result.admin==='boolean')s.admin=result.admin;
    for(const tab of s.root.querySelectorAll('[data-store-admin]'))tab.hidden=!s.admin;
    field(s,'cart-count').textContent=String((s.cart?.items||[]).reduce((n,item)=>n+item.quantity,0));
  }
  async function refresh(s){apply(s,await request(s,'bootstrap'));s.review=null;}
  function content(s){const e=field(s,'content');e.replaceChildren();s.panel.scrollTop=0;return e;}
  function tabState(s,tab){s.tab=tab;for(const b of s.root.querySelectorAll('[data-store-tab]'))b.setAttribute('aria-pressed',String(b.dataset.storeTab===tab));}
  async function navigate(s,tab){
    if(['catalog','admin-orders','settings'].includes(tab)&&!s.admin)return;
    await operation(s,async()=>{
      s.orderPage=null;
      if(tab==='orders')apply(s,await request(s,'orders'));
      if(['catalog','admin-orders','settings'].includes(tab))apply(s,await request(s,'admin_bootstrap'));
      if(tab==='shop')s.kitId=null;
      s.detail=null;s.productView=null;tabState(s,tab);render(s);notify(s,'');
    });
  }
  function buildDetails(build){
    const draft=build?.draft||build?.configuration_snapshot||build,configuration=draft?.configuration;
    if(!configuration)return null;
    const d=node('details',undefined,'vps-details');d.append(node('summary','Build configuration'));const dl=node('dl');
    const rows=[['Build',draft.name||build.title||'Saved build'],['Revision',build.revision??build.build_revision??''],['Board',configuration.board],['Battery',configuration.battery],
      ['Components',['speaker','lcd','camera'].filter(k=>configuration[k]).map(labelize).join(', ')||'None selected'],['SDK service',labelize(draft.service_mode)],
      ['SDK requirements',draft.custom_sdk_request],['HomeServer',draft.homeserver_required?(draft.homeserver_notes||'Integration requested'):'Not requested']];
    for(const [key,value]of rows)if(value!==undefined&&value!=='')dl.append(node('dt',key),node('dd',value));
    const extras=configuration.custom_components||[];if(extras.length)dl.append(node('dt','Additional parts'),node('dd',extras.map(p=>p.name+(p.connector?' · '+p.connector:'')).join('\n')));
    d.append(dl);return d;
  }
  function bomDetails(bom,title='What is included'){if(!Array.isArray(bom)||!bom.length)return null;const d=node('details',undefined,'vps-details');d.append(node('summary',title));const ul=node('ul');for(const part of bom)ul.append(node('li',String(part.quantity||1)+' × '+part.name));d.append(ul);return d;}
  function referenceUrl(value){try{const url=new URL(value);return url.protocol==='https:'&&!url.username&&!url.password&&!/[\u0000-\u0020\u007f]/.test(value)?url.href:null;}catch{return null;}}
  function technicalDetails(details={},options={}){
    const rows=[['Manufacturer',details.manufacturer],['Manufacturer part number',details.mpn],...(details.specs||[]).map(spec=>[spec.name,spec.value])].filter(([,value])=>value!==undefined&&value!==null&&value!=='');
    const sources=(details.sources||[]).filter(source=>referenceUrl(source.url));
    if(!rows.length&&!sources.length&&!details.notes)return null;
    const box=node('details',undefined,'vps-details vps-technical-details');box.open=Boolean(options.open);
    box.append(node('summary',options.title||'Specifications & technical references'));
    if(rows.length){const dl=node('dl',undefined,'vps-specs');for(const [name,value]of rows)dl.append(node('dt',name),node('dd',value));box.append(dl);}
    if(details.notes)box.append(node('p',details.notes,'vps-product-notes'));
    if(sources.length){const links=node('ul',undefined,'vps-source-list');for(const source of sources){const li=node('li'),a=node('a',source.label);a.href=referenceUrl(source.url);a.target='_blank';a.rel='noopener noreferrer';a.append(node('span',' ↗'));li.append(a);links.append(li);}box.append(node('h4','Technical references'),links);}
    return box;
  }
  function kitContents(s,items,options={}){
    if(!Array.isArray(items)||!items.length)return null;
    const box=node('details',undefined,'vps-details vps-kit-contents');box.open=Boolean(options.open||options.frozen);
    box.append(node('summary',options.frozen?'Kit contents saved with this order':'Kit contents ('+items.length+' component'+(items.length===1?'':'s')+')'));
    if(options.frozen)box.append(node('p','These component identities, quantities and specifications were saved when the order was created.','vps-muted'));
    const names=new Map(items.map(item=>[item.product_id,item.title||item.sku]));const list=node('ul',undefined,'vps-component-list');
    for(const item of items){
      const row=node('li',undefined,'vps-component');row.dataset.componentId=item.product_id;
      const per=Number.isSafeInteger(item.quantity_per_kit)?item.quantity_per_kit:1,total=Number.isSafeInteger(item.quantity_total)?item.quantity_total:per;
      const head=node('div',undefined,'vps-component-heading');head.append(node('strong',(options.total?total:per)+' × '+(item.title||item.sku||'Component')));row.append(head);
      row.append(node('p',item.sku||'','vps-sku'));
      if(options.total)row.append(node('p',per+' per kit · '+total+' total','vps-muted'));
      if(item.manufacturer||item.mpn)row.append(node('p',[item.manufacturer,item.mpn].filter(Boolean).join(' · '),'vps-muted'));
      if(item.hardware_revision)row.append(node('p','Hardware revision '+item.hardware_revision,'vps-muted'));
      if(options.frozen&&item.product_revision)row.append(node('p','Product revision '+item.product_revision,'vps-muted'));
      if(item.included_with_product_id)row.append(node('span','Included with '+(names.get(item.included_with_product_id)||'another kit component'),'vps-badge'));
      const facts=technicalDetails(item,{title:'Component specifications'});if(facts)row.append(facts);
      if(!options.frozen&&(s.catalog||[]).some(p=>p.id===item.product_id&&p.status==='published')){
        const view=button('View component',()=>showProduct(s,item.product_id,options.back||(()=>renderShop(s))));view.dataset.viewComponent=item.product_id;row.append(view);
      }
      list.append(row);
    }box.append(list);return box;
  }
  function showProduct(s,id,back=()=>renderShop(s),build=null){
    if(s.busy||!active(s))return;
    const product=(s.catalog||[]).find(p=>p.id===id&&p.status==='published');
    if(!product){notify(s,'This component is not currently published. Refresh the store for its latest availability.',true);return;}
    s.productView={id,back,build};renderProductDetail(s,product,back,build);field(s,'content').focus();
  }
  function renderProductDetail(s,product,back,build=null){
    const root=content(s),bar=node('div',undefined,'vps-toolbar');bar.append(node('h3','Product details'),button('Back to products',()=>{s.productView=null;back();field(s,'content').focus();}));root.append(bar);
    const detail=productCard(s,product,{expanded:true,build,back});detail.dataset.productDetail=product.id;root.append(detail);
  }
  function productImage(product){
    if(!product.image_url)return null;let url;try{url=new URL(product.image_url);}catch{return null;}
    if(url.protocol!=='https:'||url.username||url.password)return null;
    const img=node('img',undefined,'vps-product-image');img.src=url.href;img.alt=product.title||'Hardware product';img.loading='lazy';img.decoding='async';img.referrerPolicy='no-referrer';img.addEventListener('error',()=>img.remove(),{once:true});return img;
  }
  function productCard(s,p,options={}){
    const card=node('article',undefined,'vps-card vps-product-card');card.dataset.productId=p.id;
    const soldOut=p.availability==='in_stock'&&p.available_quantity===0;
    const offer=p.purchase?.action||'unavailable',blocked=offer==='unavailable';
    const availability=p.availability==='coming_soon'?'Coming soon':blocked?'Unavailable':soldOut?'Out of stock':offer==='quote'?'Quote required':'In stock';
    const mark=node('div',undefined,'vps-product-mark');mark.append(node('span',p.kind==='kit'?'KIT':p.kind==='manufactured'?'VP3 PRODUCT':'COMPONENT'),node('span',availability,'vps-badge'+(offer==='buy'?'':' warning')));
    card.append(mark,node('div',p.sku,'vps-sku'),node('h3',p.title),node('p',p.description,'vps-description'),node('div',money(p.price_cents,s.settings?.currency),'vps-price'));
    const picture=productImage(p);if(picture)card.insertBefore(picture,mark);
    if(p.hardware_revision)card.append(node('p','Hardware revision '+p.hardware_revision,'vps-muted'));
    if(p.details?.manufacturer||p.details?.mpn)card.append(node('p',[p.details.manufacturer,p.details.mpn].filter(Boolean).join(' · '),'vps-muted'));
    if(p.lead_time)card.append(node('p',p.lead_time,'vps-muted'));
    if(!p.ready)card.append(note('Release and availability need review before purchase.',true));
    if(p.kind==='kit'&&p.kit_contents_ready===false)card.append(note('Kit contents are being reviewed before purchase.',true));
    const returnTo=options.back||(()=>renderShop(s));
    const parts=kitContents(s,p.kit_contents,{open:options.expanded,back:()=>showProduct(s,p.id,returnTo,options.build)});if(parts)card.append(parts);
    else {const bom=bomDetails(p.bom,p.kind==='kit'?'Descriptive parts list':'What is included');if(bom){if(p.kind==='kit')bom.append(node('p','Catalog-linked kit contents are being prepared.','vps-muted'));card.append(bom);}}
    if(options.expanded){const facts=technicalDetails(p.details,{open:true});if(facts)card.append(facts);}
    else {const view=button('View product',()=>showProduct(s,p.id,returnTo,options.build));view.dataset.viewProduct=p.id;card.append(view);}
    const actions=node('div',undefined,'vps-actions');const qty=input('quantity','1',{type:'number',min:'1',max:'99',step:'1'});qty.className='vps-quantity';qty.setAttribute('aria-label','Quantity for '+p.title);
    const add=button(offer==='quote'?'Add for quote':options.build?'Add this build to cart':'Add to cart',()=>void operation(s,async()=>{
      const quantity=Number(qty.value);if(!Number.isInteger(quantity)||quantity<1||quantity>99)throw new Error('Choose a quantity from 1 to 99.');
      await addCart(s,p.id,quantity,options.build||null);
      if(options.build){tabState(s,'cart');renderCart(s);notify(s,'Your selected product and saved build are attached to the cart.');}
      else notify(s,p.title+' added to your cart.');
    }),true);add.dataset.storeAdd=p.id;
    if(blocked){add.disabled=true;add.textContent=availability;qty.disabled=true;}
    if(p.purchase?.reason&&p.kit_contents_ready)card.append(note(p.purchase.reason,true));
    if(p.kind==='kit')card.append(node('p','Development kit · confirm the hardware revision and SDK support before installation.','vps-muted'));
    actions.append(qty,add);card.append(actions);return card;
  }
  async function addCart(s,productId,quantity,build=null){
    const items=(s.cart?.items||[]).map(item=>({product_id:item.product_id,quantity:item.quantity,...(item.build_id?{build_id:item.build_id,build_revision:item.build_revision}:{})}));
    const prior=items.find(item=>item.product_id===productId&&(item.build_id||null)===(build?.id||null));
    if(prior){prior.quantity+=quantity;if(prior.quantity>99)throw new Error('A cart line supports up to 99 items.');if(build)prior.build_revision=build.revision;}
    else items.push({product_id:productId,quantity,...(build?{build_id:build.id,build_revision:build.revision}:{})});
    apply(s,await request(s,'cart_set',{expected_revision:s.cart?.revision||0,items}));s.review=null;
  }
  function renderShop(s){
    if(s.kitId){renderKit(s);return;}
    const root=content(s),bar=node('div',undefined,'vps-toolbar');bar.append(node('h3','Shop VP3'));
    const filter=select('category',[['all','All products'],['kit','Kits'],['manufactured','VP3 products'],['accessory','Accessories']],s.filter||'all');filter.setAttribute('aria-label','Product category');
    filter.addEventListener('change',()=>{s.filter=filter.value;renderShop(s);});bar.append(label('Browse',filter));root.append(bar);
    const products=(s.catalog||[]).filter(p=>p.status==='published'&&(!s.filter||s.filter==='all'||p.kind===s.filter));
    if(!products.length){root.append(empty('Products are being prepared','Published kits and products will appear here with their price, availability and included parts.',s.admin?button('Prepare the catalog',()=>void navigate(s,'catalog')):button('Open Hardware Builds',()=>openBuilder(s))));return;}
    const grid=node('div',undefined,'vps-product-grid');for(const p of products)grid.append(productCard(s,p));root.append(grid);
  }
  function renderKit(s){
    const root=content(s),kit=(cfg.kits||[]).find(item=>item.id===s.kitId),bar=node('div',undefined,'vps-toolbar');
    bar.append(node('h3',kit?.title||'Kit unavailable'),button('Shop all VP3 products',()=>void navigate(s,'shop')));root.append(bar);
    const products=kit?(s.catalog||[]).filter(p=>p.status==='published'&&p.kind==='kit'&&p.kit_id===kit.id):[];
    const status=node('div',undefined,'vps-note'+(products.length?'':' warning'));status.id='vps-kit-status';
    if(!products.length){status.textContent='This kit is not available for sale in the VP3 Store yet. You can keep planning in Hardware Builds or browse the other VP3 products.';root.append(status,button('Return to Hardware Builds',()=>openBuilder(s)));return;}
    status.textContent=products.length>1?'Choose the version of this kit you want. Review its price, contents and availability before adding it to your cart.':'This standard kit uses the same product, price and availability as the main VP3 Store.';
    root.append(status,node('p','Your custom build changes are kept in Hardware Builds. These listings contain the standard kit described below.','vps-muted'));
    const grid=node('div',undefined,'vps-product-grid');grid.id='vps-kit-products';grid.dataset.kitId=kit.id;
    for(const p of products)grid.append(productCard(s,p));root.append(grid);
  }
  function shippingForm(s,withNote=false){
    const form=node('form');form.id='vps-order-form';const grid=node('div',undefined,'vps-form-grid'),saved=s.shipping||{};
    const fields=[['email','Email','email'],['name','Full name','text'],['line1','Street address','text'],['line2','Apartment, suite, etc.','text'],['city','City','text'],['region','State / region','text'],['postal_code','Postal code','text']];
    for(const [key,title,type]of fields){const i=input(key,key==='email'?s.email||'':saved[key]||'',{type,maxLength:key==='email'?254:160,required:!['line2'].includes(key)});if(key==='email')i.autocomplete='email';grid.append(label(title,i,['line1','line2'].includes(key)));}
    const countries=s.settings?.allowed_countries||[];const country=select('country',countries.length?countries.map(c=>[c,c]):[['','Store has no delivery countries configured']],saved.country||countries[0]||'');country.required=true;grid.append(label('Country',country));
    if(withNote)grid.append(label('Request notes',textArea('note',s.quoteNote||'',2000),true));form.append(grid);
    form.addEventListener('input',()=>{captureShipping(s,form);s.review=null;const review=field(s,'review-box');if(review)review.replaceChildren(note('Review your updated details before continuing to payment.'));});
    return form;
  }
  function captureShipping(s,form){const values=new FormData(form);s.email=String(values.get('email')||'').trim();s.shipping=Object.fromEntries(['name','line1','line2','city','region','postal_code','country'].map(k=>[k,String(values.get(k)||'').trim()]));s.quoteNote=String(values.get('note')||'').trim();}
  function renderCart(s){
    const root=content(s);root.append(node('h3','Your cart'));
    if(!s.cart?.items?.length){root.append(empty('Your cart is empty','Choose a kit or component, or save a configuration in Hardware Builds.',button('Browse products',()=>void navigate(s,'shop'),true)));return;}
    const split=node('div',undefined,'vps-split'),items=node('div',undefined,'vps-card vps-stack'+(s.cart.items.length<=3?' vps-cart-summary':''));
    s.cart.items.forEach((item,index)=>{
      const p=item.product||(s.catalog||[]).find(p=>p.id===item.product_id),line=node('div',undefined,'vps-line'),info=node('div');
      info.append(node('h4',p?.title||'Unavailable product'),node('p',p?.sku||item.product_id,'vps-sku'),node('p',money(p?.price_cents,s.settings?.currency)+' each','vps-muted'));
      if(!p||p.purchase?.action!=='buy')info.append(note(p?.purchase?.reason||'Unavailable. Remove this item or refresh the cart.',true));
      else if(item.quantity>p.available_quantity)info.append(note('Only '+p.available_quantity+' available. Reduce the quantity.',true));
      const contents=kitContents(s,p?.kit_contents,{total:true,back:()=>renderCart(s)});if(contents)info.append(contents);
      const build=buildDetails(item.build);if(build)info.append(build);
      const actions=node('div',undefined,'vps-actions'),qty=input('quantity',item.quantity,{type:'number',min:'1',max:'99',step:'1'});qty.className='vps-quantity';qty.setAttribute('aria-label','Quantity for '+(p?.title||'cart item'));
      const update=quantity=>void operation(s,async()=>{
        if(!Number.isInteger(quantity)||quantity<0||quantity>99)throw new Error('Choose a quantity from 1 to 99.');
        const next=s.cart.items.map((v,i)=>({product_id:v.product_id,quantity:i===index?quantity:v.quantity,...(v.build_id?{build_id:v.build_id,build_revision:v.build_revision}:{})})).filter(v=>v.quantity>0);
        apply(s,await request(s,'cart_set',{expected_revision:s.cart.revision,items:next}));s.review=null;renderCart(s);notify(s,'Cart updated.');
      });actions.append(qty,button('Update',()=>update(Number(qty.value))),button('Remove',()=>update(0)));line.append(info,actions);items.append(line);
    });
    const details=node('section',undefined,'vps-card');details.append(node('h3','Delivery & order review'),node('p','Prices and availability are checked again before a payment session is created.','vps-muted'));
    const form=shippingForm(s,true);details.append(form);const reviewButton=button('Review order',()=>void operation(s,async()=>{
      captureShipping(s,form);if(!form.reportValidity())return;
      const result=await request(s,'cart_review',{shipping:s.shipping,email:s.email});apply(s,result);s.review=result.review;renderCart(s);notify(s,'Review your current items, prices and delivery details below.');
    }),true);reviewButton.id='vps-review-order';
    const quoteButton=button('Request a quote',()=>void operation(s,async()=>{captureShipping(s,form);const email=form.elements.namedItem('email');if(!email.reportValidity()||(Object.keys(s.settings?.rates||{}).length&&!form.reportValidity()))return;await quote(s,{cart_revision:s.cart.revision,email:s.email,note:s.quoteNote,...(s.shipping.name&&s.shipping.line1&&s.shipping.country?{shipping:s.shipping}:{})});}));quoteButton.id='vps-cart-quote';
    const actions=node('div',undefined,'vps-actions');actions.append(reviewButton,quoteButton);form.append(actions);
    form.addEventListener('submit',e=>{e.preventDefault();reviewButton.click();});const review=node('div');review.id='vps-review-box';details.append(review);split.append(items,details);root.append(split);if(s.review)renderReview(s);
  }
  function renderReview(s){
    const box=field(s,'review-box');if(!box||!s.review)return;box.replaceChildren();const review=s.review;
    box.append(totals(s,review,true));
    if(review.checkout_kind==='test')box.append(note('Test mode. No charge, inventory reservation or shipment. Use test payment details only.',true));
    for(const item of review.items||[]){const parts=kitContents(s,item.kit_contents,{total:true,back:()=>renderCart(s)});if(parts){parts.querySelector('summary').textContent='Reviewed contents: '+item.title;box.append(parts);}}
    if(review.reasons?.length){const ul=node('ul',undefined,'vps-requirements');for(const reason of review.reasons)ul.append(node('li',typeof reason==='string'?reason:reason.message||reason.code||'Review required'));box.append(ul);}
    if(review.tax_mode==='stripe_automatic')box.append(note('Stripe calculates the final tax for your delivery address before you pay.'));
    const terms=review.terms??s.settings?.terms;
    if(terms){const details=node('details',undefined,'vps-details');details.append(node('summary','Order terms'),node('p',terms,'vps-terms'));box.append(details);}
    const agree=checkbox('terms_accepted','I have reviewed my order, delivery details and the store terms.');box.append(agree);
    const pay=button(review.checkout_kind==='test'?'Continue to test payment':'Continue to secure payment',()=>void operation(s,async()=>{
      if(!agree.querySelector('input').checked)throw new Error('Review and accept the order terms before continuing.');
      if(!s.review?.can_checkout)throw new Error('This order needs review before payment.');
      const body={cart_revision:s.review.cart_revision,review_hash:s.review.hash,shipping:s.shipping,email:s.email,terms_accepted:true};
      const fingerprint=stable(body);if(s.pendingCheckout&&s.pendingCheckout.fingerprint!==fingerprint)throw new Error('Check My orders before changing a checkout whose result is uncertain.');
      const pending=s.pendingCheckout||{fingerprint,request_id:crypto.randomUUID()};s.pendingCheckout=pending;
      const result=await request(s,'checkout',{...body,request_id:pending.request_id});s.detail=result.order;
      redirectToCheckout(s,result);if(!result.checkout_url){tabState(s,'orders');renderOrder(s,result.order);}
    }),true);pay.id='vps-checkout';pay.disabled=!review.can_checkout;box.append(pay);
  }
  function redirectToCheckout(s,result){
    if(result.order?.payment_status==='paid'){s.detail=result.order;tabState(s,'orders');renderOrder(s,result.order,false);notify(s,'Payment confirmed. Your order is ready for fulfillment.');return;}
    if(!result.checkout_url){notify(s,'The order is saved. Payment has not been confirmed. Check the order for the next step.');return;}
    let url;try{url=new URL(result.checkout_url);}catch{throw new Error('The payment destination could not be verified. Open your saved order to retry.');}
    if(url.protocol!=='https:'||url.hostname!=='checkout.stripe.com'||url.username||url.password||url.port)throw new Error('The payment destination could not be verified. Open your saved order to retry.');
    notify(s,'Opening Stripe secure payment…');window.location.assign(url.href);
  }
  async function quote(s,data){
    const fingerprint=stable(data);if(s.pendingQuote&&s.pendingQuote.fingerprint!==fingerprint)throw new Error('Check My orders before changing a request whose result is uncertain.');
    const pending=s.pendingQuote||{fingerprint,request_id:crypto.randomUUID()};s.pendingQuote=pending;
    const result=await request(s,'quote_request',{...data,request_id:pending.request_id});s.pendingQuote=null;s.detail=result.order;tabState(s,'orders');renderOrder(s,result.order);notify(s,'Quote request saved. No payment has been taken.');
  }
  function renderBuild(s,preview){
    const root=content(s),build=preview.build;root.append(node('h3','Review your saved build'));
    const card=node('section',undefined,'vps-card');card.append(node('h4',build?.draft?.name||build?.title||'Hardware build'));
    const details=buildDetails(build);if(details){details.open=true;card.append(details);}
    if(preview.reason)card.append(note(preview.reason,Boolean(preview.requires_quote)));
    const p=preview.matched_product;
    if(preview.requires_product_choice&&!preview.requires_quote){
      const candidates=(preview.matched_products||[]).filter(item=>item.status==='published'&&item.kind==='kit'&&item.kit_id===build.kit_id);
      const choice=note('Choose the product listing for this saved build. Your exact build revision is attached only after you choose a listing.');choice.id='vps-build-product-choice';card.append(choice);
      if(candidates.length){const grid=node('div',undefined,'vps-product-grid');for(const candidate of candidates)grid.append(productCard(s,candidate,{build:{id:build.id,revision:build.revision},back:()=>renderBuild(s,preview)}));card.append(grid);}
      else card.append(note('No published product matches this saved configuration. Refresh the store to review current availability.',true));
      root.append(card);return;
    }
    if(p){card.append(node('p',p.title+' · '+money(p.price_cents,s.settings?.currency),'vps-price'));const parts=kitContents(s,p.kit_contents,{back:()=>renderBuild(s,preview)});if(parts)card.append(parts);const facts=technicalDetails(p.details);if(facts)card.append(facts);}
    if(p&&!preview.requires_quote){card.append(button('Add this build to cart',()=>void operation(s,async()=>{await addCart(s,p.id,1,{id:build.id,revision:build.revision});tabState(s,'cart');renderCart(s);notify(s,'Saved configuration attached to your cart.');}),true));}
    else {
      card.append(node('p','Request a review of this configuration, its included parts, SDK work and availability.','vps-muted'));
      const needsAddress=Object.keys(s.settings?.rates||{}).length>0,form=needsAddress?shippingForm(s,true):node('form');
      if(!needsAddress){const grid=node('div',undefined,'vps-form-grid');grid.append(label('Email',input('email',s.email||'',{type:'email',maxLength:254,required:true})),label('What would you like us to review?',textArea('note',s.quoteNote||'',2000),true));form.append(grid);}
      const submit=button('Request build quote',()=>void operation(s,async()=>{if(!form.reportValidity())return;const values=new FormData(form);s.email=String(values.get('email')||'').trim();s.quoteNote=String(values.get('note')||'').trim();if(needsAddress)captureShipping(s,form);await quote(s,{build_id:build.id,build_revision:build.revision,email:s.email,note:s.quoteNote,...(needsAddress?{shipping:s.shipping}:{})});}),true);submit.id='vps-build-quote';form.append(submit);form.addEventListener('submit',e=>{e.preventDefault();submit.click();});card.append(form);
    }
    card.append(node('p','Your order or quote keeps a copy of this saved revision. Later build edits do not change it.','vps-muted'));root.append(card);
  }
  function orderLabel(order){return order.order_number||order.reference||'VP3 '+String(order.id).slice(0,8).toUpperCase();}
  function quoteSummary(order){return order.fulfillment_status==='accepted'?'Offer accepted':order.fulfillment_status==='cancelled'?'Request cancelled':order.fulfillment_status==='quoted'?'Quote details available':'Quote pending';}
  function renderOrders(s,admin=false){
    const root=content(s);root.append(node('h3',admin?'Manage orders':'My orders'));
    if(!admin)orderPreferences(s,root);
    else root.append(salesButton(s));
    const search=input('order_search',s.orderPage?.search||'',{type:'search',maxLength:100,placeholder:'Reference, email, tracking or status'});
    search.setAttribute('aria-label','Find orders');
    const go=(page=0,term=search.value.trim(),tests=!!s.orderPage?.tests)=>void operation(s,async()=>{
      const result=await request(s,'order_page',{admin,page,search:term,tests});
      s.orders=result.orders;s.orderPage={page,search:term,more:result.more,tests};renderOrders(s,admin);
    });
    const tools=node('div',undefined,'vps-toolbar');tools.append(search,button('Search orders',()=>go()));
    tools.append(button(s.orderPage?.tests?'Show regular orders':'Test orders',()=>go(0,'',!s.orderPage?.tests)));
    if(s.orderPage?.tests)root.append(note('Test history only. These checkouts do not reserve inventory or create shipments.'));
    search.addEventListener('keydown',e=>{if(e.key==='Enter'){e.preventDefault();go();}});
    if(s.orderPage){
      const p=s.orderPage;
      if(p.page>0)tools.append(button('Previous page',()=>go(p.page-1,p.search)));
      tools.append(node('span','Page '+(p.page+1)));
      if(p.more)tools.append(button('Next page',()=>go(p.page+1,p.search)));
    }else if(s.orders.length>=100)tools.append(button('Older orders',()=>go(4,'')));
    root.append(tools);
    if(!admin&&window.VP3HardwareOwnedV1)root.append(button('Manage purchased hardware',()=>openOwned(s)));
    if(!s.orders?.length){root.append(empty('No orders yet','Orders and quote requests will appear here with payment and fulfillment updates.',button('Browse products',()=>void navigate(s,'shop'))));return;}
    const list=node('div',undefined,'vps-order-list');for(const order of s.orders){const card=node('article',undefined,'vps-card'),head=node('div',undefined,'vps-order-head'),left=node('div');left.append(node('h4',orderLabel(order)),node('p',timestamp(order.created_at),'vps-muted'));
      const right=node('div',undefined,'vps-actions');right.append(node('span',labelize(order.kind),'vps-badge'),node('span',labelize(order.fulfillment_status),'vps-badge muted'),node('span','Payment: '+labelize(order.payment_status),'vps-badge'+(order.payment_status==='paid'?'':' warning')));head.append(left,right);card.append(head);
      const actions=node('div',undefined,'vps-actions');actions.append(node('strong',order.kind==='quote'?quoteSummary(order):money(order.total_cents,order.currency)),button('View order',()=>void operation(s,async()=>{const result=await request(s,'order_get',{id:order.id});s.detail=result.order;renderOrder(s,result.order,admin);notify(s,'');})));card.append(actions);list.append(card);}root.append(list);
  }
  function showUnits(s,order,card){
    void operation(s,async()=>{
      const {units}=await request(s,'order_units',{id:order.id});
      const choose=id=>{if(!active(s))return;close(false);void window.VP3HardwareOwnedV1.open(null,{id});};
      if(units.length===1){choose(units[0].id);return;}
      card.querySelector('[data-unit-picker]')?.remove();
      const picker=node('div',undefined,'vps-stack');picker.dataset.unitPicker=order.id;
      picker.append(node('h4',units.length?'Choose hardware from this order':'Registration pending for this order. Check again shortly.'));
      for(const unit of units)picker.append(button(unit.name+' · Unit '+unit.unit_ordinal+' · '+unit.id.slice(0,8),()=>choose(unit.id)));
      card.append(picker);picker.scrollIntoView({block:'nearest'});
    });
  }
  function renderOffer(s,order,card,admin){
    const offer=order.offer,ref={id:order.id,expected_revision:order.revision};
    if(offer?.purchase_id){
      card.append(button('View linked purchase',()=>void operation(s,async()=>{
        const result=await request(s,'order_get',{id:offer.purchase_id});s.detail=result.order;renderOrder(s,result.order,admin);
      })));return;
    }
    if(offer){
      const panel=node('section',undefined,'vps-card vps-stack');
      panel.append(node('h4','Offer '+offer.version+' · valid until '+timestamp(offer.expires_at)),node('p',offer.description));
      for(const line of offer.items)panel.append(node('p',line.title+' · '+line.sku+' · '+line.quantity+' × ('+money(line.base_price_cents)+' + '+money(line.service_cents)+' service) = '+money(line.line_total_cents)));
      panel.append(node('p','Shipping '+money(offer.shipping_cents)),node('strong','Total '+money(offer.total_cents)+(offer.tax_mode==='stripe_automatic'?' before tax':'')),node('p',offer.terms));
      if(offer.checkout_kind==='test')panel.append(note('This test checkout leaves the original offer open and reserves no inventory.',true));
      if(offer.expires_at<=Date.now()/1000)panel.append(note('This offer has expired. Request another review.',true));
      else if(!admin){
        const data={...s,email:order.email,shipping:order.shipping};
        const form=shippingForm(data);form.elements.email.readOnly=true;
        const accepted=checkbox('terms','I accept the quoted items, services and terms.');accepted.querySelector('input').required=true;
        const accept=button('Accept and review payment',()=>void operation(s,async()=>{
          if(!form.reportValidity())return;
          captureShipping(data,form);
          const result=await request(s,'quote_accept',{...ref,offer_hash:offer.hash,shipping:data.shipping,terms_accepted:true});
          s.detail=result.order;renderOrder(s,result.order,false);notify(s,result.order.test?'Test checkout saved. No stock reserved.':'Stock reserved. Choose Continue payment to open secure checkout.');
        }),true);
        form.append(accepted,accept);form.addEventListener('submit',e=>e.preventDefault());panel.append(form);
      }
      card.append(panel);
    }
    if(!admin||!['reviewing','quoted'].includes(order.fulfillment_status))return;
    const form=node('form',undefined,'vps-form-grid'),packageId=order.snapshot.build;
    if(packageId){
      const products=s.catalog.filter(p=>p.status==='published'&&p.ready&&(p.kind==='manufactured'||(p.kind==='kit'&&p.kit_id===packageId.kit_id)));
      const listing=select('product_id',[['','Choose a packed product'],...products.map(p=>[p.id,p.sku+' · '+p.title])],offer?.product_id||'');
      const selected=node('p',undefined,'vps-muted wide');
      const showProduct=()=>{
        const p=products.find(p=>p.id===listing.value);
        selected.hidden=!p;
        selected.textContent=p?[p.sku,p.title,money(p.price_cents),'Available '+(p.available_quantity??'unknown')].join(' · '):'';
      };
      listing.required=true;listing.addEventListener('change',showProduct);showProduct();
      const productField=label('Fulfillment product',listing,true);
      productField.classList.add('vps-offer-product');
      form.append(productField,selected);
    }
    const work=textArea('description',offer?.description||'',1200);work.required=true;
    form.append(label('Included work and conditions',work,true),label('Service fee per unit (USD)',input('service','0.00',{type:'number',min:0,step:0.01,required:true})),
      label('Valid for days',input('days','7',{type:'number',min:1,max:90,required:true})));
    form.append(button(offer?'Replace offer':'Send priced offer',()=>void operation(s,async()=>{
      if(!form.reportValidity())return;
      const data=new FormData(form);
      const result=await request(s,'quote_offer',{...ref,product_id:data.get('product_id'),description:data.get('description'),days:Number(data.get('days')),service_cents:cents(data.get('service'))});
      s.detail=result.order;renderOrder(s,result.order,true);notify(s,'The buyer can review this offer in My orders.');
    })));
    form.addEventListener('submit',e=>e.preventDefault());
    card.append(node('h4','Price this request'),hintOffer(),form);
    function hintOffer(){return note('Uses current listing prices plus the service fee for every unit. Shipping and Store terms apply. A new offer replaces the previous one.');}
  }
  async function showPacking(s,id){
    const shipment=await request(s,'dispatch_get',{id});
    s.detail=shipment.order;tabState(s,'admin-orders');renderOrder(s,shipment.order,true,shipment);
    notify(s,'');
  }
  function salesButton(s){return button('Sales dashboard',()=>void operation(s,()=>showSales(s)),true);}
  function salesActions(s){
    return {node,money,button,label,input,select,note,run:work=>void operation(s,work),request:(action,data)=>request(s,action,data),
      notify:(message,error=false)=>notify(s,message,error),back:()=>void navigate(s,'catalog'),
      reload:(filters,focus)=>showSales(s,filters,focus)};
  }
  async function showSales(s,filters={},focus=''){
    const {report}=await request(s,'sales_report',filters);
    tabState(s,'catalog');s.detail=null;s.productView=null;notify(s,'');
    window.VP3StoreSalesV7.render(content(s),report,salesActions(s),focus);
  }
  async function showInsights(s){
    const data=await request(s,'hardware_insights');
    tabState(s,'catalog');notify(s,'');
    window.VP3DispatchV4.insights(content(s),data.products,{
      sales:()=>void operation(s,()=>showSales(s)),
      back:()=>void navigate(s,'catalog'),
      reload:()=>void operation(s,()=>showInsights(s)),
      update:data=>void operation(s,async()=>{await request(s,'reorder_set',data);await showInsights(s);notify(s,'Reorder levels saved.');}),
      stock:(data,draw)=>void operation(s,async()=>draw(await request(s,'serial_stock',data))),
      order:id=>void operation(s,async()=>{
        const result=await request(s,'order_get',{id});
        if(result.order.payment_status==='paid')return showPacking(s,id);
        tabState(s,'admin-orders');renderOrder(s,result.order,true);
      })
    });
  }
  function orderPreferences(s,root){
    const panel=node('div',undefined,'vps-card vps-stack');
    const open=button('Order notifications',()=>void operation(s,async()=>{
      const p=await request(s,'store_prefs');
      const flag=checkbox('store-notices','Send order and service updates to my Main Feed',p.enabled);
      const toggle=flag.querySelector('input'),phone=select('store-phone',[['','No phone updates'],...p.phones.map(x=>[x.key,x.name])],p.phone);
      if(!phone.value)phone.value='';
      const sync=()=>{phone.disabled=!toggle.checked;if(phone.disabled)phone.value='';};
      toggle.onchange=sync;sync();
      const save=button('Save notifications',()=>void operation(s,async()=>{
        await request(s,'store_prefs_save',{revision:p.revision,enabled:toggle.checked,phone:phone.value});
        panel.hidden=true;notify(s,'Order notification settings saved.');
      }),true);
      panel.hidden=false;
      panel.replaceChildren(flag,note('Requires proactive Hardware Specialist updates and an existing private Main Feed. Phone delivery follows the selected phone’s sharing and notification settings.'),
        label('Also notify an owner phone',phone),save);
      if(p.phone&&!phone.value)panel.append(note('Phone access changed. Choose an approved phone again.',true));
      if(p.latest)panel.append(note('Last update · '+p.latest));
    }));
    panel.hidden=true;root.append(open,panel);
  }

  function rateEditor(settings,form){
    const editor=node('details',undefined,'vps-details'),body=node('div',undefined,'vps-stack');
    editor.append(node('summary','Shipping rates by country'),note('Use the flat shipping amount for other supported countries. Rates are in USD. A zero threshold disables free shipping.'),body);
    function row(country='',v={base:0,extra:0,free:0}){
      const line=node('div',undefined,'vps-form-grid vps-card');
      line.append(label('Country code',input('country',country,{maxLength:2,required:true})));
      for(const [key,title] of Object.entries({base:'First item',extra:'Each additional item',free:'Free above subtotal'})){
        line.append(label(title,input(key,amount(v[key]),{required:true,inputMode:'decimal'})));
      }
      line.append(button('Remove rate',()=>line.remove()));body.append(line);
    }
    for(const [code,rate] of Object.entries(settings.rates||{}))row(code,rate);
    editor.append(button('Add shipping rate',()=>row()));
    const url=node('a','Open public storefront');url.href=cfg.shopUrl;url.target='_blank';url.rel='noopener';
    form.append(editor,checkbox('public_shop','Show published Store products on the public storefront',!!settings.public_shop),
      note('Visitors can browse and fill a cart. Sign-in is required before paying.'),url);
    return ()=>{
      const rates={};
      for(const line of body.children){
        const value=k=>line.querySelector('[name="'+k+'"]').value.trim();
        const key=value('country').toUpperCase();
        if(!/^[A-Z]{2}$/.test(key)||rates[key])throw new Error('Use a distinct two-letter delivery country for each rate.');
        rates[key]={base:cents(value('base')),extra:cents(value('extra')),free:cents(value('free'))};
      }
      return rates;
    };
  }

  function serviceControls(s,order,admin,card){
    if(order.kind!=='purchase'||!order.paid_at)return;
    const ref={id:order.id,expected_revision:order.revision},items=Object.entries(order.pieces||{});
    const submit=(action,data)=>void operation(s,async()=>{
      const result=await request(s,action,{...ref,...data});
      s.detail=result.order;renderOrder(s,result.order,admin);notify(s,'Order record refreshed.');
    });
    for(const [index,box] of (order.packages||[]).entries()){
      const part=node('section',undefined,'vps-card vps-stack');
      part.append(node('strong','Package '+(index+1)+' · '+(box.delivered_at?'Delivered '+timestamp(Number(box.delivered_at)):'In transit')),
        node('p',Object.values(box.items).join(' · ')),node('p','Tracking '+box.tracking));
      if(referenceUrl(box.tracking_url)){
        const a=node('a','Track package');a.href=box.tracking_url;a.target='_blank';a.rel='noopener noreferrer';part.append(a);
      }
      if(admin&&!box.delivered_at&&order.payment_status==='paid'){
        const confirm=checkbox('delivered','Delivery verified for '+box.tracking);
        part.append(confirm,button('Confirm package delivery',()=>{
          if(!confirm.querySelector('input').checked)return notify(s,'Verify delivery for this package first.',true);
          submit('package_delivered',{package:box.id,confirmed:true});
        }));
      }
      card.append(part);
    }
    if(!admin){
      if(order.finance?.refunded)card.append(note('Refunded · '+money(order.finance.refunded)));
      if(order.payment_status==='review_required')card.append(note('The Store is reviewing this payment. Your order history is preserved.'));
      return;
    }
    window.VP3StoreSalesV7.costs(card,order.id,salesActions(s));
    if(order.payment_status==='paid'&&items.length>1&&['processing','ready'].includes(order.fulfillment_status)){
      const editor=node('details',undefined,'vps-details'),boxes=node('div',undefined,'vps-stack'),assign=node('div',undefined,'vps-form-grid');
      const count=select('packages',Array.from({length:Math.min(30,items.length)-1},(_,i)=>[String(i+2),String(i+2)]),'2');
      const display=()=>{
        const choices=Array.from({length:Number(count.value)},(_,i)=>[String(i),'Package '+(i+1)]);
        const existing=Array.from(boxes.children,x=>[...x.querySelectorAll('input')].map(y=>y.value));
        const selection=[...assign.querySelectorAll('select')].map(e=>e.value);
        boxes.replaceChildren();assign.replaceChildren();
        choices.forEach(([key,title],i)=>{
          const row=node('div',undefined,'vps-form-grid');
          row.append(label(title+' tracking number',input('tracking',existing[i]?.[0]||'',{maxLength:100})),label(title+' tracking URL',input('url',existing[i]?.[1]||'',{type:'url'})));
          boxes.append(row);
        });
        items.forEach(([id,item],i)=>assign.append(label(item.name,select(id,choices,selection[i]<choices.length?selection[i]:String(i%choices.length)))));
      };
      count.onchange=display;display();
      const confirmed=checkbox('packed','I checked every item, serial and tracking number.');
      editor.append(node('summary','Ship in multiple packages'),label('Package count',count),boxes,assign,confirmed,button('Ship packages',()=>{
        if(!confirmed.querySelector('input').checked)return notify(s,'Check the packing details before shipping.',true);
        const packages=Array.from(boxes.children,x=>({tracking:x.querySelector('[name=tracking]').value.trim(),url:x.querySelector('[name=url]').value.trim(),units:[]}));
        for(const input of assign.querySelectorAll('select'))packages[Number(input.value)].units.push(input.name);
        submit('order_update',{fulfillment_status:'shipped',packages});
      },true));
      card.append(editor);
    }
    const f=order.finance;
    if(!f)return;
    const panel=node('details',undefined,'vps-details');
    panel.open=order.payment_status==='review_required';
    panel.append(node('summary','Refunds & payment review'),node('p','Refunded '+money(f.refunded)+' · Remaining '+money(order.total_cents-f.refunded)));
    if(f.dispute)panel.append(note('Dispute · '+labelize(f.dispute)));
    const pending=f.refunds.find(x=>['requested','pending'].includes(x.state));
    for(const r of f.refunds)panel.append(node('p',(order.pieces[r.unit_id]?.name||'Order credit')+' · '+money(r.amount)+' · '+labelize(r.state)));
    if(pending){
      const receipt=input('receipt','',{maxLength:160});
      const uncertain=pending.state==='requested';
      panel.append(note(uncertain?'The response was interrupted. Enter the existing Stripe refund ID to verify it, or leave it blank to retry with the same reference within 23 hours.':'A refund is pending. Check its status in Stripe.'));
      if(uncertain)panel.append(label('Stripe refund ID',receipt));
      panel.append(button('Check refund',()=>submit('refund_check',{request_id:pending.id,confirmed:true,receipt:receipt.value.trim()})));
    }
    else if(['lost','open'].includes(f.dispute))panel.append(note('Fulfillment is on hold. Resolve the dispute in Stripe. VP3 checks the provider’s decision.'));
    else if(f.refunded<order.total_cents){
      const choice=select('piece',[['','Order credit, shipping or tax'],...items.map(([id,v])=>[id,v.name+' · '+money(v.amount)])],'');
      const sum=input('amount','',{inputMode:'decimal'}),why=input('reason','',{maxLength:300});
      const approval=checkbox('approval','I have reviewed this payment and authorize the selected action.');
      const grid=node('div',undefined,'vps-form-grid'),review=node('div',undefined,'vps-actions');
      grid.append(label('Item to refund',choice),label('Refund amount in USD',sum),label('Reason visible on the order',why,true));
      const reset=()=>{review.replaceChildren();approval.querySelector('input').checked=false;};
      grid.addEventListener('input',reset);choice.onchange=reset;
      const approve=(action,amount)=>{
        if(!why.value.trim())return notify(s,'Enter the reason first.',true);
        const data={reason:why.value.trim(),confirmed:true};
        const refund=action==='refund_issue';
        if(refund)Object.assign(data,{unit_id:choice.value||null,amount,request_id:crypto.randomUUID()});
        else data.credit=f.refunded;
        reset();
        review.append(note(refund?'Return '+money(amount)+' to the original payment for '+choice.selectedOptions[0].text+'? This cannot be undone.':'Accept the verified credit and allow normal order processing. No additional refund is issued.',true),
          approval,button(refund?'Issue refund':'Accept verified credit',()=>{
            if(!approval.querySelector('input').checked)return notify(s,'Confirm your review first.',true);
            submit(action,data);
          },true));
      };
      panel.append(note('Refunds do not restock goods. Record returns and replacements separately.'),grid,
        button('Review refund',()=>{try{const n=cents(sum.value);if(!n||n>order.total_cents-f.refunded)throw new Error('Review the remaining balance.');approve('refund_issue',n);}catch(e){notify(s,e.message,true);}}));
      if(order.payment_status==='review_required'&&f.refunded>0&&order.fulfillment_status!=='cancelled')panel.append(button('Review partial credit',()=>approve('credit_review',0)));
      panel.append(review);
    }
    card.append(panel);
  }

  function renderOrder(s,order,admin=s.tab==='admin-orders',shipment=null){
    if(!order)return;const root=content(s),bar=node('div',undefined,'vps-toolbar');bar.append(node('h3',orderLabel(order)),button('Back to orders',()=>void navigate(s,admin?'admin-orders':'orders')));root.append(bar);
    const card=node('section',undefined,'vps-card'),head=node('div',undefined,'vps-actions');head.append(node('span',labelize(order.kind),'vps-badge'),node('span','Payment: '+labelize(order.payment_status),'vps-badge'),node('span','Fulfillment: '+labelize(order.fulfillment_status),'vps-badge muted'));card.append(head,node('p','Reference '+order.id,'vps-sku'),node('p','Created '+timestamp(order.created_at),'vps-muted'));
    if(order.test)card.append(note('Test checkout · No real payment or shipment. Test orders are excluded from fulfillment.',true));
    if(!order.test&&admin&&order.payment_status==='paid'&&order.snapshot?.items?.some(line=>line.kind==='manufactured')){
      if(shipment)window.VP3DispatchV4.packing(card,shipment,cfg.chatUrl,data=>void operation(s,async()=>{
        await request(s,'dispatch_change',data);await showPacking(s,order.id);notify(s,'Device record updated.');
      }));
      else card.append(button('Pack & service devices',()=>void operation(s,()=>showPacking(s,order.id)),true));
    }
    if(order.kind==='quote')card.append(note('This is a quote request. A request or quoted amount does not confirm a payment.'));
    for(const item of order.snapshot?.items||[]){const line=node('div',undefined,'vps-line'),info=node('div');info.append(node('h4',item.title||item.sku||'Hardware item'),node('p',item.sku||'','vps-sku'),node('p',String(item.quantity)+' × '+money(item.unit_price_cents,order.currency),'vps-muted'));if(item.hardware_revision)info.append(node('p','Hardware revision '+item.hardware_revision,'vps-muted'));const parts=kitContents(s,item.kit_contents,{frozen:true,total:true});if(parts)info.append(parts);else{const bom=bomDetails(item.bom);if(bom)info.append(bom);}const facts=technicalDetails(item.details,{title:'Product specifications saved with this order'});if(facts)info.append(facts);const build=buildDetails(item.build);if(build)info.append(build);line.append(info,node('strong',money(item.line_total_cents,order.currency)));card.append(line);}
    const standalone=buildDetails(order.snapshot?.build);if(standalone)card.append(standalone);
    if(order.kind==='quote'){card.append(node('p',quoteSummary(order)+' · review notes appear in the order history.','vps-muted'));if(order.snapshot?.note)card.append(note('Your request: '+order.snapshot.note));}
    else card.append(totals(s,order,false));if(order.snapshot?.tax_mode==='stripe_automatic'&&order.payment_status!=='paid')card.append(note('The saved amount excludes tax until Stripe confirms the final payment total.'));
    if(order.shipping?.name){const address=node('div',undefined,'vps-details');address.append(node('h4','Delivery'),node('p',[order.shipping.name,order.shipping.line1,order.shipping.line2,[order.shipping.city,order.shipping.region,order.shipping.postal_code].filter(Boolean).join(', '),order.shipping.country].filter(Boolean).join(' · ')));card.append(address);}
    if(order.email)card.append(node('p',order.email,'vps-muted'));
    if(order.tracking_number&&!order.packages?.length){const tracking=node('p','Tracking: '+order.tracking_number);if(order.tracking_url){try{const u=new URL(order.tracking_url);if(u.protocol==='https:'){const a=node('a','Open tracking');a.href=u.href;a.target='_blank';a.rel='noopener noreferrer';tracking.append(document.createTextNode(' · '),a);}}catch{}}card.append(tracking);}
    const actions=node('div',undefined,'vps-actions');actions.append(button('Refresh status',()=>void operation(s,async()=>{const result=await request(s,'order_get',{id:order.id});s.detail=result.order;renderOrder(s,result.order,admin);notify(s,'Order status refreshed.');})));
    if(!order.test&&!admin&&order.kind==='purchase'&&order.payment_status==='paid'&&window.VP3HardwareOwnedV1)actions.append(button('View purchased hardware',()=>showUnits(s,order,card)));
    if(!admin&&order.kind!=='quote'&&['unpaid','pending'].includes(order.payment_status)&&order.fulfillment_status==='awaiting_payment'){
      actions.append(button('Refresh payment status',()=>void operation(s,async()=>{const result=await request(s,'resume_checkout',{order_id:order.id,expected_revision:order.revision});s.detail=result.order;renderOrder(s,result.order,false);notify(s,result.order.test?'Test checkout only. No shipment will be created.':result.order.payment_status==='paid'?'Payment confirmed. Your order is ready for fulfillment.':'The current payment status is '+labelize(result.order.payment_status)+'.');})),button('Continue payment',()=>void operation(s,async()=>{const result=await request(s,'resume_checkout',{order_id:order.id,expected_revision:order.revision});redirectToCheckout(s,result);}),true));
      const cancel=button('Cancel unpaid order',()=>void operation(s,async()=>{const result=await request(s,'cancel_checkout',{order_id:order.id,expected_revision:order.revision});s.detail=result.order;renderOrder(s,result.order,false);notify(s,result.order.fulfillment_status==='cancelled'?'Unpaid order cancelled. The server confirmed the order status.':'The order status changed. Review the current payment and fulfillment status above.');}));cancel.classList.add('danger');actions.append(cancel);
    }
    if(!admin&&order.kind==='quote'&&!['cancelled','accepted'].includes(order.fulfillment_status)&&order.payment_status==='unpaid'){
      const withdraw=button('Withdraw request',()=>void operation(s,async()=>{const result=await request(s,'cancel_checkout',{order_id:order.id,expected_revision:order.revision});s.detail=result.order;renderOrder(s,result.order,false);notify(s,result.order.fulfillment_status==='cancelled'?'Quote request withdrawn.':'Review the updated request status.');}));withdraw.classList.add('danger');actions.append(withdraw);
    }card.append(actions);
    if(order.kind==='quote')renderOffer(s,order,card,admin);
    if(order.snapshot?.offer)card.append(note('From quote '+order.snapshot.offer.quote_id+' · '+order.snapshot.offer.description));
    if(order.timeline?.length){const details=node('details',undefined,'vps-details');details.open=order.kind==='quote';details.append(node('summary','Order history'));const list=node('ol');for(const entry of order.timeline){const detail=entry.detail||{},eventNote=detail.note||entry.note;const li=node('li',labelize(entry.status||entry.fulfillment_status||entry.type||entry.event||'Update')+(detail.to?' · '+labelize(detail.to):'')+(eventNote?' · '+eventNote:''));const at=timestamp(entry.created_at||entry.at);if(at)li.append(node('div',at,'vps-muted'));list.append(li);}details.append(list);card.append(details);}
    if(!order.test){buyerReceipt(s,order,admin,card);serviceControls(s,order,admin,card);}
    const transitions=order.kind==='quote'?{requested:['reviewing','cancelled'],reviewing:['quoted','cancelled'],quoted:['reviewing','cancelled']}:{awaiting_payment:['processing'],queued:['processing'],processing:['ready','shipped'],ready:['shipped','completed'],shipped:['completed']};
    const nextSteps=transitions[order.fulfillment_status]||[];
    if(order.packages?.length)nextSteps.length=0;
    if(shipment?.units?.length&&order.fulfillment_status==='ready')nextSteps.splice(1);
    if(!order.packages?.length&&shipment?.units?.length&&order.fulfillment_status==='shipped')card.append(note('Choose Completed after confirming delivery. The buyer can also confirm each device on receipt.'));
    if(!order.test&&admin&&nextSteps.length&&(order.kind==='quote'||order.payment_status==='paid')){const form=node('form'),grid=node('div',undefined,'vps-form-grid');grid.append(label('Next fulfillment status',select('fulfillment_status',nextSteps.map(v=>[v,labelize(v)]),nextSteps[0])));
      if(order.kind!=='quote')grid.append(label('Tracking number',input('tracking_number',order.tracking_number||'',{maxLength:100})),label('Tracking URL',input('tracking_url',order.tracking_url||'',{type:'url',maxLength:1000})));
      grid.append(label('Customer-visible order note',textArea('note','',2000),true));form.append(node('h4','Update fulfillment'),grid);
      const save=button('Save order update',()=>void operation(s,async()=>{if(!form.reportValidity())return;const v=new FormData(form),result=await request(s,'order_update',{id:order.id,expected_revision:order.revision,fulfillment_status:String(v.get('fulfillment_status')),note:String(v.get('note')||'').trim(),tracking_number:String(v.get('tracking_number')||'').trim(),tracking_url:String(v.get('tracking_url')||'').trim()});s.detail=result.order;renderOrder(s,result.order,true);notify(s,'Order update saved.');}),true);form.append(save);form.addEventListener('submit',e=>{e.preventDefault();save.click();});card.append(node('hr'),form);}
    root.append(card);
  }
  function cents(value,nullable=false){const raw=String(value??'').trim();if(nullable&&raw==='')return null;if(!/^\d{1,8}(?:\.\d{1,2})?$/.test(raw))throw new Error('Enter an amount with up to two decimal places.');const [whole,fraction='']=raw.split('.');const result=Number(whole)*100+Number(fraction.padEnd(2,'0'));if(!Number.isSafeInteger(result))throw new Error('This amount is too large.');return result;}
  function amount(centsValue){return Number.isSafeInteger(centsValue)?(centsValue/100).toFixed(2):'';}
  function wholeNumber(value,title,nullable=false,max=100000000){const raw=String(value??'').trim();if(nullable&&raw==='')return null;if(!/^\d+$/.test(raw)||!Number.isSafeInteger(Number(raw))||Number(raw)>max)throw new Error('Enter a whole '+title+' from 0 to '+max+'.');return Number(raw);}
  function checkedReference(value,title){const raw=String(value||'').trim();if(!referenceUrl(raw))throw new Error(title+' must be an HTTPS URL without credentials or spaces.');return raw;}
  function editorSection(title,description){const section=node('fieldset',undefined,'vps-editor-section');section.append(node('legend',title));if(description)section.append(node('p',description,'vps-muted'));return section;}
  function repeatableEditor({id,title,description,addLabel,rowTitle,initial=[],limit,build}){
    const root=editorSection(title,description);root.id=id;
    const list=node('div',undefined,'vps-repeat-list'),emptyState=node('p','No entries yet.','vps-muted'),editor={root,rows:[],onChange:null};
    const add=button(addLabel,()=>append({},true));add.dataset.repeatAdd=id;
    const update=()=>{editor.rows.forEach((row,index)=>row.legend.textContent=rowTitle+' '+(index+1));emptyState.hidden=editor.rows.length>0;add.disabled=editor.rows.length>=limit;editor.onChange?.();};
    function append(value,focus){
      if(editor.rows.length>=limit)return;
      const row={element:node('fieldset',undefined,'vps-repeat-row'),legend:node('legend'),fields:node('div',undefined,'vps-form-grid')};
      row.element.dataset[id.replace('vps-','').replace(/-([a-z])/g,(_,v)=>v.toUpperCase())+'Row']='';
      row.element.append(row.legend,row.fields);build(row,value,()=>editor.onChange?.());
      const remove=button('Remove '+rowTitle.toLowerCase(),()=>{const index=editor.rows.indexOf(row);editor.rows.splice(index,1);row.element.remove();update();(editor.rows[index]?.element.querySelector('input,select,textarea')||add).focus();});remove.classList.add('vps-remove');
      row.element.append(remove);editor.rows.push(row);list.append(row.element);update();if(focus)row.element.querySelector('input,select,textarea')?.focus();
    }
    root.append(list,emptyState,add);for(const value of initial)append(value,false);update();editor.read=()=>editor.rows.map(row=>row.read());return editor;
  }
  function readinessButton(s){
    return button('Run Store Readiness Test',()=>void operation(s,()=>showReadiness(s)),true);
  }
  async function showReadiness(s){
    notify(s,'Checking store settings, payments, inventory and delivery…');
    const {readiness:r}=await request(s,'store_readiness');
    const root=content(s),panel=node('section',undefined,'vps-card vps-readiness'),h=r.health;
    panel.dataset.storeReadiness='';panel.setAttribute('aria-label','Store readiness results');
    const bar=node('div',undefined,'vps-toolbar');
    bar.append(node('h3','Store readiness'),button('Back to catalog',()=>void navigate(s,'catalog')),readinessButton(s));
    const title=node('div',undefined,'vps-run-title'),state=r.blockers.length?'Review before launch':r.warnings.length?'Review next steps':'Launch checks passed';
    title.append(node('strong',state),node('span',timestamp(r.checked_at),'vps-muted'));
    const stats=node('div',undefined,'vps-snapshot');
    for(const [name,value] of [['Launch blockers',r.blockers.length],['Listings ready',r.ready_listings+' / '+r.listings.length],['Payment mode',labelize(h.mode)],['Public shop',r.public?'Open':'Closed']]){
      const cell=node('div');cell.append(node('span',name),node('strong',value));stats.append(cell);
    }
    panel.append(bar,title,stats);
    for(const [heading,list] of [['Fix before launch',r.blockers],['Review',r.warnings]]){
      if(!list.length)continue;
      const ul=node('ul');for(const message of list)ul.append(node('li',message));
      panel.append(node('h4',heading),ul);
    }
    const actions=node('div',undefined,'vps-actions');
    actions.append(button('Store settings',()=>void navigate(s,'settings')),button('Manage orders',()=>void navigate(s,'admin-orders')));
    if(r.public&&cfg.shopUrl){
      const shop=node('a','Preview storefront');shop.href=cfg.shopUrl;shop.target='_blank';shop.rel='noopener';actions.append(shop);
    }
    panel.append(actions,node('h4','Checkout rehearsal'));
    if(!r.rehearsals.length)panel.append(note('No sample completed. Review listing and shipping requirements, then run the test again.',true));
    for(const item of r.rehearsals){
      panel.append(node('p',item.sku+' · '+item.country+' · '+money(item.subtotal)+' + '+money(item.shipping)+' shipping · '+(item.tax_mode==='stripe_automatic'?'automatic tax simulated':'no tax')));
    }
    if(r.rehearsals.length)panel.append(node('p','Sample item, signed payment, charge, package and receipt checks passed. Altered totals and signatures were rejected.'));
    panel.append(node('p','Local simulation only. No order, stock change, Stripe request or message was created.','vps-muted'));
    panel.append(node('h4','Payment and webhook history'));
    const details=node('dl',undefined,'vps-run-evidence');
    for(const [term,value] of [['Payment configuration',h.configured?'Present':'Incomplete'],['Last verified payment',timestamp(h.payment_at)||'No evidence'],['Last signed completion',timestamp(h.webhook_at)||'No evidence'],['Test receipt across keys',timestamp(r.test_receipt)||'None'],['Overdue holds',r.overdue],['Open delivery reports',r.deliveries.count]]){
      details.append(node('dt',term),node('dd',value));
    }
    panel.append(details,node('p','History reflects the current payment key unless marked otherwise. Verify the webhook endpoint in Stripe after configuration changes.','vps-muted'));
    for(const id of r.deliveries.orders){
      panel.append(button('Review delivery · '+id.slice(0,8),()=>void operation(s,async()=>{
        const {order}=await request(s,'order_get',{id});tabState(s,'admin-orders');s.detail=order;renderOrder(s,order,true);
      })));
    }
    panel.append(node('h4','Listing review'),node('p','In-stock products with missing details block launch. Draft, upcoming and quote-only products are listed for review.','vps-muted'));
    for(const [kind,name] of [['manufactured','Devices'],['kit','Kits'],['accessory','Components']]){
      const rows=r.listings.filter(p=>p.kind===kind).sort((a,b)=>Number(b.blocking)-Number(a.blocking));
      const group=node('details',undefined,'vps-details');group.dataset.listingKind=kind;
      group.append(node('summary',name+' · '+rows.filter(p=>!p.needs.length).length+' of '+rows.length+' ready'));
      if(!rows.length)group.append(node('p','No active listings in this category.'));
      for(const item of rows){
        const row=node('div',undefined,'vps-line'),info=node('div');
        info.append(node('strong',item.title),node('p',item.sku+' · '+labelize(item.status)+' · '+labelize(item.action)+' · '+(item.stock??'Unknown')+' available','vps-muted'),
          node('span',item.blocking?'Fix before launch':item.needs.length?'Review':'Ready','vps-badge'+(item.needs.length?' warning':'')));
        if(item.needs.length)info.append(node('p',item.needs.join(' · ')));
        row.append(info,button('Edit '+item.sku,()=>void operation(s,async()=>{
          apply(s,await request(s,'admin_bootstrap'));
          const currentProduct=s.catalog.find(p=>p.id===item.id);
          if(!currentProduct)throw new Error('The product changed. Run the test again.');
          renderProductForm(s,currentProduct);
        })));
        group.append(row);
      }
      panel.append(group);
    }
    root.append(panel);notify(s,state+' · '+r.blockers.length+' launch blockers.');
  }
  function buyerReceipt(s,order,admin,card){
    const receipt=order.confirmation;
    if(!receipt?.verified_at)return;
    const area=node('section',undefined,'vps-receipt');
    area.append(node('h4','Order confirmation'),node('p','Payment verified '+timestamp(receipt.verified_at)+' · '+money(order.total_cents,order.currency)+' · Current status '+labelize(order.payment_status)));
    if(!receipt.shipments.length)area.append(node('p','Tracking will appear here when the store records a shipment.','vps-muted'));
    for(const box of receipt.shipments){
      const open=['damaged','missing'].includes(box.response),row=node('div',undefined,'vps-stack');
      row.dataset.delivery=box.package;
      const names={awaiting:'Awaiting your response',received:'Received',missing:'Reported missing',damaged:'Reported damage',resolved:'Report resolved by store'};
      row.append(node('strong','Shipment '+box.tracking),node('span',box.store_confirmed?'Store marked delivered':'Store marked shipped'),
        node('span',(admin?'Buyer response · ':'')+(admin&&box.response==='awaiting'?'Awaiting buyer':names[box.response])+(box.at?' · '+timestamp(box.at):'')));
      if(box.note)row.append(node('p',box.note));
      if(admin?open:!open){
        const controls=node('div',undefined,'vps-actions'),entry=node('div');
        const respond=(response,text)=>{
          const b=button(text,()=>{
            const send=button(admin?'Save resolution':'Confirm response',()=>void operation(s,async()=>{
              if(!message.reportValidity())return;
              const {order:updated}=await request(s,'delivery_response',{id:order.id,package:box.package,response,expected_revision:order.revision,confirmed:true,note:message.value.trim()});
              s.detail=updated;renderOrder(s,updated,admin);notify(s,'Delivery update saved.');
            }),true);
            const message=input('delivery_note','',{maxLength:500,required:admin});
            const actions=node('div',undefined,'vps-actions');actions.append(send,button('Cancel',()=>{entry.replaceChildren();b.focus();}));
            entry.replaceChildren(node('p',text+' · '+box.tracking),label(admin?'Resolution shared with buyer':'Note for the store (optional)',message),actions);
            message.focus();
          });
          controls.append(b);
        };
        if(admin)respond('resolved','Resolve report');
        else{
          if(box.response!=='received'){respond('received','Confirm receipt');respond('missing','Report missing');}
          respond('damaged','Report damage');
        }
        row.append(controls,entry);
      }
      area.append(row);
    }
    card.append(area);
  }
  function renderCatalog(s){
    const root=content(s),bar=node('div',undefined,'vps-toolbar');bar.append(node('h3','Manage VP3 catalog'),button('Add product',()=>renderProductForm(s),true));root.append(bar);
    bar.append(salesButton(s));
    bar.append(readinessButton(s));
    bar.append(button('Production and sales',()=>void operation(s,()=>showInsights(s))));
    if(s.launch){
      const panel=node('details',undefined,'vps-card vps-launch'),data=s.launch;
      panel.append(node('summary','Launch checklist · '+data.overdue+' overdue reservations'),
        node('p',data.settings.join(' · ')||'Store settings configured.'),
        node('p',data.test_receipt?'Most recent Store test payment · '+timestamp(data.test_receipt):'No verified test payment recorded.'),
        button('Review settings',()=>void navigate(s,'settings')));
      for(const kit of data.kits){
        const item=node('div',undefined,'vps-line'),info=node('div');
        info.append(node('strong',kit.title),node('p',kit.sdk+' · Packed stock '+(kit.stock??'unknown')),node('p',kit.needs.join(' · ')||'Listing checks passed. Verify the physical kit separately.'));
        item.append(info,button('Review kit',()=>renderProductForm(s,s.catalog.find(p=>p.id===kit.id))));panel.append(item);
      }
      for(const product of data.manufactured||[]){
        const row=node('div',undefined,'vps-line'),info=node('div');
        row.dataset.manufacturedProduct=product.id;
        const source=product.released==null?'Manual inventory':product.released+' passed and transferred';
        info.append(node('strong',product.title),node('p',[product.revision,source,'Available '+(product.stock??'unknown')].filter(Boolean).join(' · ')),
          node('p',product.needs.join(' · ')||'Manufactured product checks passed.'));
        row.append(info,button('Review product',()=>renderProductForm(s,s.catalog.find(p=>p.id===product.id))));
        panel.append(row);
      }
      if(data.overdue)panel.append(button('Check overdue reservations',()=>void operation(s,async()=>{
        const {outcomes}=await request(s,'review_reservations');
        apply(s,await request(s,'admin_bootstrap'));renderCatalog(s);
        const results=Object.entries(outcomes).map(([id,state])=>id+' · '+(state==='review'?'Payment uncertain. Stock retained for review.':state));
        notify(s,results.join(' / ')||'No overdue reservations.');
      })));
      root.append(panel);
    }
    if(!s.catalog?.length){root.append(empty('Create your catalog','Add a kit, component or manufactured VP3 product. Draft products are visible only to administrators.',button('Add product',()=>renderProductForm(s),true)));return;}
    const list=node('div',undefined,'vps-stack');for(const p of s.catalog){const card=node('article',undefined,'vps-card'),line=node('div',undefined,'vps-line'),info=node('div');card.dataset.catalogProductId=p.id;info.append(node('h4',p.title),node('p',p.sku+' · '+labelize(p.kind),'vps-muted'));if(p.details?.mpn)info.append(node('p',[p.details.manufacturer,p.details.mpn].filter(Boolean).join(' · '),'vps-muted'));const actions=node('div',undefined,'vps-actions');actions.append(node('span',labelize(p.status),'vps-badge'),node('span','VP3 price: '+money(p.price_cents,s.settings?.currency)),button('Edit product',()=>renderProductForm(s,p)));line.append(info,actions);card.append(line,node('p',(p.kind==='kit'?'Completed kits on hand: ':'Stock on hand: ')+(p.stock_on_hand??'Not set')+' · Reserved: '+(p.stock_reserved||0)+' · '+labelize(p.availability),'vps-muted'));if(p.kind==='kit'&&p.kit_contents_ready===false)card.append(note((p.kit_contents_issues||['Kit contents need review.']).join(' '),true));list.append(card);}root.append(list);
  }
  function renderProductForm(s,product=null){
    const p=product||{id:crypto.randomUUID(),revision:0,kind:'kit',status:'draft',availability:'quote',ready:false,bom:[]};
    const root=content(s),bar=node('div',undefined,'vps-toolbar');bar.append(node('h3',product?'Edit product':'Add VP3 product'),button('Back to catalog',()=>renderCatalog(s)));root.append(bar);
    const form=node('form',undefined,'vps-card vps-product-form'),identity=editorSection('Product identity','Customer-facing product information.'),grid=node('div',undefined,'vps-form-grid'),details=p.details||{};form.id='vps-product-form';
    for(const [key,title,max]of[['title','Product name',160],['sku','SKU',64],['hardware_revision','Hardware / manufacturing revision',64],['lead_time','Availability / lead time',160]])grid.append(label(title,input(key,p[key]||'',{maxLength:max,required:['title','sku'].includes(key)}),key==='title'));
    grid.append(label('Product image URL (HTTPS)',input('image_url',p.image_url||'',{type:'url',maxLength:1000,placeholder:'Optional product photo'}),true));
    const kind=select('kind',[['kit','Kit'],['accessory','Component / accessory'],['manufactured','Manufactured VP3 product']],p.kind),linkedKit=select('kit_id',[['','No linked kit'],['audio-starter-v1','Audio starter kit'],['screen-camera-starter-v1','Screen + camera starter kit']],p.kit_id||'');
    grid.append(label('Product type',kind),label('Builder kit',linkedKit),label('Description',textArea('description',p.description||'',4000),true));identity.append(grid);form.append(identity);
    const technical=editorSection('Specifications & references','These details appear in the store and are copied into new order snapshots.'),metadata=node('div',undefined,'vps-form-grid');
    metadata.append(label('Manufacturer',input('manufacturer',details.manufacturer||'',{maxLength:120})),label('Manufacturer part number',input('mpn',details.mpn||'',{maxLength:120})),label('Hardware catalog reference',input('hardware_catalog_ref',details.hardware_catalog_ref||'',{maxLength:190}),true),label('Product notes',textArea('product_notes',details.notes||'',4000),true));technical.append(metadata);
    const specs=repeatableEditor({id:'vps-specs',title:'Technical specifications',description:'Use one name and value per specification, including units.',addLabel:'Add specification',rowTitle:'Specification',initial:details.specs||[],limit:40,build(row,value){row.element.dataset.specRow='';const name=input('spec_name',value.name||'',{maxLength:80,required:true}),specValue=textArea('spec_value',value.value||'',500);specValue.required=true;row.fields.append(label('Specification name',name),label('Specification value',specValue));row.read=()=>({name:name.value.trim(),value:specValue.value.trim()});}});
    const sources=repeatableEditor({id:'vps-sources',title:'Technical sources',description:'Public links to manufacturer specifications, documentation or product references.',addLabel:'Add technical source',rowTitle:'Source',initial:details.sources||[],limit:12,build(row,value){row.element.dataset.sourceRow='';const name=input('source_label',value.label||'',{maxLength:100,required:true}),url=input('source_url',value.url||'',{type:'url',maxLength:1000,required:true});row.fields.append(label('Source label',name),label('Source URL (HTTPS)',url));row.read=()=>({label:name.value.trim(),url:checkedReference(url.value,'Technical source')});}});technical.append(specs.root,sources.root);form.append(technical);
    const components=(s.catalog||[]).filter(item=>item.kind!=='kit'&&item.id!==p.id);
    const kit=repeatableEditor({id:'vps-kit-items',title:'Kit components',description:'Choose products from this catalog. Quantities are per completed kit, including any parts already supplied with another component. Mark those parts “Included with” so they are not counted as separate procurement purchases.',addLabel:'Add kit component',rowTitle:'Kit component',initial:p.kit_items||[],limit:80,build(row,value,changed){
      row.element.dataset.kitItemRow='';const choices=[['','Choose a component'],...components.map(item=>[item.id,item.title+' · '+item.sku+' · '+labelize(item.status)])];if(value.product_id&&!components.some(item=>item.id===value.product_id))choices.push([value.product_id,'Unavailable component · '+value.product_id]);
      const productSelect=select('component_product',choices,value.product_id||''),quantity=input('component_quantity',value.quantity??1,{type:'number',min:'1',max:'1000',step:'1',required:true}),included=select('component_included',[['','Purchased separately for this kit'],...(value.included_with_product_id?[[value.included_with_product_id,'Included component']]:[])],value.included_with_product_id||'');productSelect.required=true;
      row.controls={product:productSelect,quantity,included};row.status=node('p','','vps-muted');row.fields.append(label('Component product',productSelect,true),label('Quantity per kit',quantity),label('Included with',included));row.element.append(row.status);productSelect.addEventListener('change',changed);included.addEventListener('change',changed);
      row.read=()=>{const count=wholeNumber(quantity.value,'component quantity',false,1000);if(count<1)throw new Error('Each kit component needs a quantity of at least 1.');return {product_id:productSelect.value,quantity:count,included_with_product_id:included.value||null};};
    }});
    kit.onChange=()=>{for(const row of kit.rows){const chosen=row.controls.product.value,parent=row.controls.included.value,choices=[['','Purchased separately for this kit'],...kit.rows.filter(other=>other!==row&&other.controls.product.value&&other.controls.product.value!==chosen).map(other=>{const id=other.controls.product.value,item=components.find(component=>component.id===id);return[id,item?item.title+' · '+item.sku:'Unavailable component · '+id];})];if(parent&&!choices.some(([id])=>id===parent))choices.push([parent,'Missing parent — choose a component in this kit']);row.controls.included.replaceChildren(...choices.map(([id,title])=>new Option(title,id)));row.controls.included.value=parent;const item=components.find(component=>component.id===chosen),parentItem=components.find(component=>component.id===parent),status=!chosen?'Select a component product.':item?.status==='published'?'Published component.':item?'This component is '+item.status+'. Publish it before approving the kit for sale.':'This component is unavailable. Choose an existing component.';row.status.textContent=[item?item.title+' · '+item.sku:'',status,parentItem?'Included with '+parentItem.title+' · '+parentItem.sku:''].filter(Boolean).join('\n');row.status.classList.add('vps-selection-summary');}};kit.onChange();form.append(kit.root);
    if(p.bom?.length){const legacy=bomDetails(p.bom);legacy.querySelector('summary').textContent='Previous descriptive parts list';legacy.append(node('p','This historical text does not define catalog-linked kit contents.','vps-muted'));kit.root.append(legacy);}
    const descriptive=editorSection('Descriptive included parts','For accessories or manufactured products that need an additional packing description.'),bomInput=textArea('bom',(p.bom||[]).map(part=>part.name+' | '+part.quantity).join('\n'),6000);descriptive.append(label('Included parts — one per line: name | quantity',bomInput,true));form.append(descriptive);
    const offers=repeatableEditor({id:'vps-supplier-offers',title:'Supplier research · admin only',description:'Supplier reference prices and reported availability are procurement research. They never set the VP3 selling price, owned stock or customer availability. Search-index evidence may be stale; record its crawl age in the notes.',addLabel:'Add supplier offer',rowTitle:'Supplier offer',initial:details.supplier_offers||[],limit:12,build(row,value){
      row.element.dataset.supplierRow='';const supplier=input('offer_supplier',value.supplier||'',{maxLength:100,required:true}),sku=input('offer_sku',value.sku||'',{maxLength:120}),url=input('offer_url',value.url||'',{type:'url',maxLength:1000,required:true}),price=input('offer_price',amount(value.unit_price_cents),{inputMode:'decimal',placeholder:'Unknown / included if blank'}),stock=input('offer_stock',value.stock_quantity??'',{type:'number',min:'0',max:'100000000',step:'1',placeholder:'Unknown if blank'}),date=input('offer_checked_at',value.checked_at||'',{type:'date',required:true}),availability=select('offer_availability',[['unknown','Unknown'],['in_stock','Supplier reports in stock'],['out_of_stock','Supplier reports out of stock'],['backorder','Backorder'],['included','Included with another product']],value.availability||'unknown'),evidence=select('offer_evidence',[['unknown','Not verified'],['page','Direct supplier page'],['search_index','Search index (may be stale)'],['manufacturer_included','Manufacturer confirms included']],value.evidence||'unknown'),notes=textArea('offer_notes',value.notes||'',2000);
      row.fields.append(label('Supplier',supplier),label('Supplier SKU',sku),label('Supplier URL (HTTPS)',url,true),label('Supplier reference price (USD)',price),label('Supplier stock quantity',stock),label('Supplier availability',availability),label('Evidence',evidence),label('Checked on',date),label('Supplier research notes',notes,true));
      const openReference=node('a','Open supplier reference','vps-supplier-reference');openReference.target='_blank';openReference.rel='noopener noreferrer';const updateReference=()=>{const safe=referenceUrl(url.value.trim());openReference.hidden=!safe;if(safe)openReference.href=safe;else openReference.removeAttribute('href');};url.addEventListener('input',updateReference);updateReference();row.element.append(openReference);
      row.read=()=>({supplier:supplier.value.trim(),sku:sku.value.trim(),url:checkedReference(url.value,'Supplier reference'),currency:'usd',unit_price_cents:cents(price.value,true),availability:availability.value,stock_quantity:wholeNumber(stock.value,'supplier stock quantity',true),checked_at:date.value,notes:notes.value.trim(),evidence:evidence.value});
    }});form.append(offers.root);
    const sale=editorSection('VP3 sale & inventory','Set the selling price and physical VP3 stock here. Supplier research above does not change these values.'),saleGrid=node('div',undefined,'vps-form-grid'),inventoryNote=note('');inventoryNote.id='vps-inventory-policy';
    saleGrid.append(label('Visibility',select('status',[['draft','Draft'],['published','Published'],['archived','Archived']],p.status)),label('Availability',select('availability',[['quote','Quote required'],['in_stock','In stock'],['coming_soon','Coming soon']],p.availability)),label('Price ('+(s.settings?.currency||'USD')+')',input('price',amount(p.price_cents),{inputMode:'decimal',placeholder:'Leave blank until priced'})),label('Stock on hand',input('stock_on_hand',p.stock_on_hand??'',{type:'number',min:'0',step:'1',placeholder:'Leave blank if not set'})));
    sale.append(saleGrid,inventoryNote,checkbox('ready','Approved for sale: the product, included parts and advertised service are ready to fulfill.',Boolean(p.ready)),note('Publishing makes the product visible. Checkout also requires a price, sufficient stock, a configured store and any required hardware review.'));form.append(sale);
    const syncKind=()=>{const isKit=kind.value==='kit';kit.root.hidden=!isKit;for(const control of kit.root.querySelectorAll('input,select,textarea,button'))control.disabled=!isKit;if(isKit)kit.root.querySelector('[data-repeat-add]').disabled=kit.rows.length>=80;descriptive.hidden=isKit;bomInput.disabled=isKit;linkedKit.disabled=!isKit;if(!isKit)linkedKit.value='';inventoryNote.textContent=isKit?'Inventory policy: completed, prepacked kits. Stock on hand counts finished kits ready to fulfill. Ordering a kit reserves that kit stock; loose component inventory is managed separately.':'Inventory policy: individual product. Stock on hand counts the physical units VP3 owns and can fulfill.';};kind.addEventListener('change',syncKind);syncKind();
    if(p.production_count!=null){
      kind.disabled=true;bomInput.readOnly=true;
      form.elements.namedItem('hardware_revision').readOnly=true;
      form.elements.namedItem('stock_on_hand').readOnly=true;
      inventoryNote.textContent='Production controls stock, revision and components for this design. '+p.production_count+' inspected units transferred so far.';
    }
    const save=button('Save product',()=>void operation(s,async()=>{
      if(!form.reportValidity())return;const v=new FormData(form),isKit=kind.value==='kit';
      const bom=(isKit||p.production_count!=null)?p.bom||[]:String(v.get('bom')||'').split('\n').map(row=>row.trim()).filter(Boolean).map(row=>{const parts=row.split('|');if(parts.length!==2||!parts[0].trim()||!/^\d+$/.test(parts[1].trim())||Number(parts[1].trim())<1)throw new Error('Write each included part as name | quantity.');return {name:parts[0].trim(),quantity:Number(parts[1].trim())};});
      const kitItems=isKit?kit.read():[],parents=new Map();for(const item of kitItems){if(parents.has(item.product_id))throw new Error('Each component product can appear only once. Combine its quantities into one row.');parents.set(item.product_id,item.included_with_product_id);}for(const item of kitItems){const seen=new Set([item.product_id]);let parent=item.included_with_product_id;while(parent){if(!parents.has(parent))throw new Error('Choose an included-with parent that is present in this kit.');if(seen.has(parent))throw new Error('Included-with relationships cannot refer back to the same component.');seen.add(parent);parent=parents.get(parent);}}
      const imageUrl=String(v.get('image_url')||'').trim();if(imageUrl)checkedReference(imageUrl,'Product image');
      const next={id:p.id,sku:String(v.get('sku')).trim(),kind:kind.value,kit_id:isKit?linkedKit.value:'',title:String(v.get('title')).trim(),description:String(v.get('description')||'').trim(),status:String(v.get('status')),availability:String(v.get('availability')),price_cents:cents(v.get('price'),true),stock_on_hand:wholeNumber(v.get('stock_on_hand'),'stock quantity',true),bom,lead_time:String(v.get('lead_time')||'').trim(),hardware_revision:String(v.get('hardware_revision')||'').trim(),image_url:imageUrl,ready:v.has('ready'),kit_items:kitItems,details:{manufacturer:String(v.get('manufacturer')||'').trim(),mpn:String(v.get('mpn')||'').trim(),hardware_catalog_ref:String(v.get('hardware_catalog_ref')||'').trim(),notes:String(v.get('product_notes')||'').trim(),specs:specs.read(),sources:sources.read(),supplier_offers:offers.read()}};
      await request(s,'product_save',{expected_revision:p.revision||0,product:next});apply(s,await request(s,'admin_bootstrap'));renderCatalog(s);notify(s,'Product saved.');
    }),true);save.id='vps-save-product';form.append(save);form.addEventListener('submit',e=>{e.preventDefault();save.click();});root.append(form);
  }
  function renderSettings(s){
    const root=content(s),settings=s.settings||{};root.append(node('h3','Store settings'));const form=node('form',undefined,'vps-card'),grid=node('div',undefined,'vps-form-grid');
    grid.append(label('Currency',select('currency',[['usd','USD · US dollar']],String(settings.currency||'usd').toLowerCase())),label('Delivery countries (two-letter codes, separated by commas)',input('allowed_countries',(settings.allowed_countries||[]).join(', '),{maxLength:400})),label('Flat shipping amount',input('shipping',amount(settings.shipping_cents),{inputMode:'decimal',placeholder:'Enter an amount; 0 means free shipping'})),label('Tax setup',select('tax_mode',[['unconfigured','Choose tax setup'],['stripe_automatic','Calculate tax in Stripe Checkout'],['no_tax','No tax collected']],settings.tax_mode||'unconfigured')),label('Order terms',textArea('terms',settings.terms||'',4000),true));
    form.append(grid,checkbox('checkout_enabled','Enable paid checkout for published, available products.',Boolean(settings.checkout_enabled)),note('Checkout uses the configured Stripe account. Keep checkout disabled while prices, stock, delivery and order terms are being prepared.'));
    const readRates=rateEditor(settings,form);
    const save=button('Save store settings',()=>void operation(s,async()=>{if(!form.reportValidity())return;const v=new FormData(form),countries=String(v.get('allowed_countries')||'').split(',').map(c=>c.trim().toUpperCase()).filter(Boolean);if(countries.some(c=>!/^[A-Z]{2}$/.test(c)))throw new Error('Use two-letter country codes, such as US.');
      const result=await request(s,'settings_save',{expected_revision:settings.revision||0,settings:{currency:String(v.get('currency')),public_shop:v.has('public_shop'),rates:readRates(),allowed_countries:[...new Set(countries)],shipping_cents:cents(v.get('shipping'),true),tax_mode:String(v.get('tax_mode')),terms:String(v.get('terms')||'').trim(),checkout_enabled:v.has('checkout_enabled')}});apply(s,result);renderSettings(s);notify(s,'Store settings saved.');}),true);save.id='vps-save-settings';form.append(save);form.addEventListener('submit',e=>{e.preventDefault();save.click();});root.append(form);
  }
  function render(s){if(!active(s))return;if(s.productView){const {id,back,build}=s.productView,p=(s.catalog||[]).find(item=>item.id===id&&item.status==='published');if(p){renderProductDetail(s,p,back,build);return;}s.productView=null;}switch(s.tab){case 'cart':renderCart(s);break;case 'orders':renderOrders(s);break;case 'catalog':renderCatalog(s);break;case 'admin-orders':renderOrders(s,true);break;case 'settings':renderSettings(s);break;default:renderShop(s);}}
  function openBuilder(s){if(s.busy||!active(s))return;close(false);window.VP3HardwareBuildsV1?.open?.();}
  function openOwned(s){if(s.busy||!active(s)||!window.VP3HardwareOwnedV1)return;close(false);void window.VP3HardwareOwnedV1.open();}
  function close(restoreFocus=true){
    const s=current;current=null;if(!s)return;
    if(!ownerCurrent())window.VP3HardwareBuildsV1?.close?.(false);
    if(thread.closest('.vp3-orb-chat-host')){const view=thread.dataset.view,views=[...thread.querySelectorAll('[data-chat-view]')].map(n=>({node:n,hidden:n.hidden}));window.VP3AgentOrb?.close?.();if(view&&view!=='chat'){thread.dataset.view=view;for(const item of views)item.node.hidden=item.hidden;}}
    s.footerObserver?.disconnect();window.removeEventListener('resize',s.positionPopup);s.form?.removeEventListener('submit',s.showChat,true);document.body.classList.remove('vp3-hardware-store-view');
    for(const key of['center','bottom','height','width','footer-space'])document.body.style.removeProperty('--vp3-store-popup-'+key);
    clearInterval(s.scopeTimer);s.controller.abort();s.panel.remove();main.classList.remove('vp3-hardware-store-open');if(restoreFocus&&s.opener?.isConnected)s.opener.focus();
  }
  async function loadDestination(s,options={}){
    await refresh(s);s.productView=null;s.kitId=typeof options.kitId==='string'&&options.kitId?options.kitId:null;
    const requestedTab=options.tab;tabState(s,'shop');
    if(['shop','cart','orders'].includes(requestedTab)||s.admin&&['catalog','admin-orders','settings'].includes(requestedTab))tabState(s,requestedTab);
    if(s.kitId){tabState(s,'shop');s.filter='all';}
    if(options.storeItem&&s.tab==='shop'){
      const product=s.catalog.find(p=>p.id===options.storeItem&&p.status==='published');
      if(!product){render(s);notify(s,'This product is no longer available.',true);return;}
      s.productView={id:product.id,back:()=>renderShop(s),build:null};
      render(s);notify(s,'');return;
    }
    if(['catalog','admin-orders','settings'].includes(s.tab))apply(s,await request(s,'admin_bootstrap'));
    if(options.readiness&&s.tab==='catalog'&&s.admin){await showReadiness(s);return;}
    if(options.sales&&s.tab==='catalog'&&s.admin){await showSales(s,{product:options.salesProduct||''});return;}
    if(options.insights&&s.tab==='catalog'&&s.admin){await showInsights(s);return;}
    if(options.productId&&s.tab==='catalog'&&s.admin){
      const product=s.catalog.find(item=>item.id===options.productId);
      if(product){renderProductForm(s,product);notify(s,'Review the linked catalog product.');return;}
      render(s);notify(s,'The linked product is unavailable. Refresh the catalog.');return;
    }
    if(options.buildId){const buildRevision=options.buildRevision;if(!Number.isSafeInteger(buildRevision)||buildRevision<1)throw new Error('Open a saved build in Hardware Builds, then choose Review saved build.');const result=await request(s,'build_preview',{build_id:options.buildId,build_revision:buildRevision});renderBuild(s,result);notify(s,'Your saved configuration is ready for review.');}
    else if(options.orderId&&requestedTab==='admin-orders'&&s.admin){await showPacking(s,options.orderId);}
    else if(options.orderId){const result=await request(s,'order_get',{id:options.orderId});s.detail=result.order;tabState(s,'orders');renderOrder(s,result.order,false);notify(s,result.order.test?'Test checkout only. No shipment will be created.':result.order.payment_status==='paid'?'Payment confirmed.':'Your order is saved. Payment status is shown from the server.');}
    else {render(s);notify(s,'');}
  }
  async function open(opener=null,options={}){
    if(!ownerCurrent())return false;
    if(current){const s=current;s.heading.focus();if(options.storeItem||options.kitId||options.buildId||options.orderId||options.tab)await operation(s,()=>loadDestination(s,options));return true;}
    window.VP3HardwareOwnedV1?.close?.(false);window.VP3HardwareBuildsV1?.close?.(false,true);window.STONEFELLOW_CHAT_CONTINUITY_V87?.showChatView?.();if(thread.dataset.view&&thread.dataset.view!=='chat')return false;
    const panel=node('section',undefined,'vp3-hardware-store-canvas');panel.id='vp3HardwareStoreCanvas';panel.setAttribute('aria-labelledby','vp3HardwareStoreTitle');
    const header=node('header',undefined,'vp3-hardware-store-head'),heading=node('h1','VP3 Store');heading.id='vp3HardwareStoreTitle';heading.tabIndex=-1;const dismiss=button('Close',()=>close());dismiss.setAttribute('aria-label','Close VP3 Store');header.append(heading,dismiss);panel.append(header,template.content.cloneNode(true));main.insertBefore(panel,thread);main.classList.add('vp3-hardware-store-open');
    const s={panel,heading,root:panel.querySelector('#vp3-hardware-store'),opener,controller:new AbortController(),busy:false,admin:false,tab:'shop',kitId:null,catalog:[],cart:{revision:0,items:[]},orders:[],settings:{},review:null,shipping:{},email:'',quoteNote:'',pendingQuote:null,pendingCheckout:null};current=s;document.body.classList.add('vp3-hardware-store-view');
    s.positionPopup=()=>{if(!active(s))return;const footer=document.getElementById('chatComposerShell'),r=footer?.getBoundingClientRect();if(!r)return;const style=document.body.style;style.setProperty('--vp3-store-popup-footer-space',Math.max(0,innerHeight-r.top)+'px');style.setProperty('--vp3-store-popup-center',(r.left+r.width/2)+'px');style.setProperty('--vp3-store-popup-bottom',Math.max(8,innerHeight-r.top+8)+'px');style.setProperty('--vp3-store-popup-height',Math.max(80,r.top-76)+'px');style.setProperty('--vp3-store-popup-width',Math.max(100,r.width-24)+'px');};
    s.showChat=()=>{if(active(s)){s.positionPopup();window.VP3AgentOrb?.open?.();}};s.form=document.getElementById('chatForm');s.form?.addEventListener('submit',s.showChat,true);
    if('ResizeObserver'in window){s.footerObserver=new ResizeObserver(s.positionPopup);const footer=document.getElementById('chatComposerShell');if(footer)s.footerObserver.observe(footer);}window.addEventListener('resize',s.positionPopup);s.positionPopup();
    for(const b of s.root.querySelectorAll('[data-store-tab]'))b.addEventListener('click',()=>void navigate(s,b.dataset.storeTab));field(s,'builder').addEventListener('click',()=>openBuilder(s));
    if(window.VP3_HARDWARE_OWNED_V1){const owned=button('My hardware',()=>openOwned(s));owned.id='vps-owned';field(s,'builder').parentElement.append(owned);}
    field(s,'refresh').addEventListener('click',()=>void operation(s,async()=>{await refresh(s);if(s.admin&&['catalog','admin-orders','settings'].includes(s.tab))apply(s,await request(s,'admin_bootstrap'));s.detail=null;s.orderPage=null;render(s);notify(s,'Store refreshed. Check My orders for any request whose result was uncertain.');}));
    s.scopeTimer=setInterval(()=>{if(!ownerCurrent())close(false);},800);heading.focus();
    await operation(s,()=>loadDestination(s,options));return true;
  }
  document.addEventListener('click',event=>{const link=event.target.closest('[data-hardware-store-open],a[href]');if(!link)return;let target;try{target=new URL(link.href||location.href,location.href);}catch{return;}
    if(!link.hasAttribute('data-hardware-store-open')&&!(target.origin===location.origin&&target.pathname.endsWith('/chat.php')&&target.searchParams.get('hardware_store')==='1'))return;
    if(event.ctrlKey||event.metaKey||event.shiftKey||event.altKey||!ownerCurrent())return;event.preventDefault();void open(link,{storeItem:target.searchParams.get('hardware_item'),readiness:target.searchParams.get('hardware_readiness')==='1',sales:target.searchParams.get('hardware_sales')==='1',salesProduct:target.searchParams.get('hardware_product_id'),insights:target.searchParams.get('hardware_insights')==='1',tab:target.searchParams.get('hardware_store_tab')||'shop',kitId:target.searchParams.get('hardware_kit_id'),orderId:target.searchParams.get('hardware_order_id')});});
  window.addEventListener('vp3:chat-canvas-view-changed',()=>{if(current&&thread.dataset.view!=='chat')close(false);});
  window.addEventListener('vp3:participant-selection-changed',()=>{if(!ownerCurrent())close(false);});
  window.addEventListener('vp3:participant-task-context',event=>{participantActor=Number(event.detail?.participant_id)||0;if(!ownerCurrent())close(false);});
  async function kitOptions(signal){
    if(!ownerCurrent())return {};
    const response=await fetch(cfg.endpoint,{method:'POST',credentials:'same-origin',redirect:'error',cache:'no-store',signal,
      headers:{'Content-Type':'application/json','X-VP3-Working-Attention':cfg.pageBinding||''},
      body:JSON.stringify({action:'kit_options',csrf_token:cfg.csrf,owner_id:Number(cfg.ownerId)})});
    const result=await response.json();
    if(!response.ok||!result.ok||!ownerCurrent())return {};
    return result.options;
  }
  window.addEventListener('pagehide',()=>close(false));window.VP3HardwareStoreV1=Object.freeze({open,close,kitOptions});if(cfg.autoOpen)void open(null,{tab:cfg.initialTab,storeItem:cfg.storeItem,readiness:cfg.readiness,sales:cfg.sales,salesProduct:cfg.salesProduct,insights:cfg.insights,kitId:cfg.kitId,orderId:cfg.orderId});
})();
