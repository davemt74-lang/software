import {testDispatch} from './hardware-store-fulfillment-browser-v4.mjs';
import {testProduction} from './hardware-store-production-browser-v3.mjs';
import assert from 'node:assert/strict';
import fs from 'node:fs/promises';
import os from 'node:os';
import path from 'node:path';
import {spawn} from 'node:child_process';
import {createServer} from 'node:net';
import {createRequire} from 'node:module';

const {chromium}=createRequire(import.meta.url)(process.env.VP3_PLAYWRIGHT_MODULE||'playwright');
const root=path.resolve(new URL('..',import.meta.url).pathname);
const tmp=await fs.mkdtemp(path.join(os.tmpdir(),'vp3-hardware-store-'));
const probe=createServer();await new Promise(resolve=>probe.listen(0,'127.0.0.1',resolve));
const port=probe.address().port;await new Promise(resolve=>probe.close(resolve));
const origin='http://127.0.0.1:'+port;
const server=spawn(process.env.PHP_BINARY||'php',['-S','127.0.0.1:'+port,'-t',root,root+'/tests/fixtures/hardware-store-router-v1.php'],{
  env:{...process.env,STRIPE_SECRET_KEY:'',VP3_HARDWARE_STRIPE_WEBHOOK_SECRET:'',VP3_HARDWARE_STORE_TEST_DB:tmp+'/store.sqlite'},stdio:['ignore','pipe','pipe'],
});
let logs='';server.stdout.on('data',c=>logs+=c);server.stderr.on('data',c=>logs+=c);
let browser,page,privacyServer;
const checks=[];const check=(ok,label)=>{assert.ok(ok,label);checks.push(label);};
const artifact=root+'/artifacts/hardware-store';await fs.mkdir(artifact,{recursive:true});
const storeUrl=owner=>origin+'/fixture/hardware-store?hardware_store=1&owner='+owner;
const api=async(page,owner,action,data={})=>{
  const response=await page.request.post(origin+'/api/hardware-store-v1.php',{data:{action,owner_id:owner,csrf_token:'fixture-store-token-'+owner,...data}});
  return {status:response.status(),body:await response.json()};
};
const productInput=product=>Object.fromEntries(['id','sku','kind','kit_id','title','description','status','availability','price_cents','stock_on_hand','bom','lead_time','ready','hardware_revision','image_url','details','kit_items'].filter(key=>key in product).map(key=>[key,product[key]]));
const noOverflow=()=>{const canvas=document.getElementById('vp3HardwareStoreCanvas');return document.documentElement.scrollWidth<=innerWidth+1&&canvas.scrollWidth<=canvas.clientWidth+1;};
const fillDelivery=async panel=>{
  for(const [label,value]of [['Email','buyer@example.test'],['Full name','Fixture Buyer'],['Street address','120 Test Lane'],['City','Phoenix'],['State / region','AZ'],['Postal code','85020']])await panel.getByLabel(label,{exact:true}).fill(value);
};
try{
  browser=await chromium.launch({headless:true,args:['--no-sandbox',...(process.env.VP3_BROWSER_SINGLE_PROCESS==='1'?['--no-zygote','--single-process']:[])],
    ...(process.env.PLAYWRIGHT_CHROMIUM_EXECUTABLE_PATH?{executablePath:process.env.PLAYWRIGHT_CHROMIUM_EXECUTABLE_PATH}:{})});
  let ready=false;
  // Readiness probes must drain their bodies too: abandoning a large response
  // can leave Node's HTTP parser paused when the PHP connection closes.
  for(let i=0;i<80;i++){try{const response=await fetch(storeUrl(2));await response.arrayBuffer();if(response.ok){ready=true;break;}}catch{}await new Promise(resolve=>setTimeout(resolve,50));}
  assert.ok(ready,'The real PHP store fixture must start. '+logs.slice(-3000));
  // A separate ordinary PHP document-root server has no fixture router, cookies,
  // or application bootstrap. These requests therefore exercise real file
  // serving and the data file's own direct-access guard.
  const privacyProbe=createServer();await new Promise(resolve=>privacyProbe.listen(0,'127.0.0.1',resolve));
  const privacyPort=privacyProbe.address().port;await new Promise(resolve=>privacyProbe.close(resolve));
  const privacyOrigin='http://127.0.0.1:'+privacyPort;
  privacyServer=spawn(process.env.PHP_BINARY||'php',['-S','127.0.0.1:'+privacyPort,'-t',root],{stdio:['ignore','pipe','pipe']});
  privacyServer.stdout.on('data',c=>logs+=c);privacyServer.stderr.on('data',c=>logs+=c);
  let privacyReady=false;
  for(let i=0;i<80;i++){try{const response=await fetch(privacyOrigin+'/hardware-store-v1.js');await response.arrayBuffer();if(response.ok){privacyReady=true;break;}}catch{}await new Promise(resolve=>setTimeout(resolve,50));}
  assert.ok(privacyReady,'The ordinary PHP file server must start. '+logs.slice(-3000));
  for(const [resource,label]of [
    ['/assets/hardware-store/catalog-v1.json','The removed public JSON URL returns no supplier research through ordinary anonymous file serving'],
    ['/includes/hardware-store-catalog-data-v1.php','Direct anonymous PHP access cannot expose the guarded supplier seed or its source'],
  ]){
    const response=await fetch(privacyOrigin+resource,{redirect:'manual'}),body=await response.text();
    check(response.status===404&&!/supplier_offers|unit_price_cents|stock_quantity|<\?php/.test(body)&&(!resource.endsWith('.php')||body===''),label);
  }
  privacyServer.kill();privacyServer=null;
  page=await browser.newPage({viewport:{width:1440,height:960}});page.setDefaultTimeout(12000);
  const errors=[],requests=[];page.on('pageerror',e=>errors.push(e.message));
  page.on('request',r=>{if(r.url().endsWith('/api/hardware-store-v1.php')||r.url().endsWith('/api/hardware-builds-v1.php'))requests.push(r.postDataJSON());});
  await page.route('https://checkout.stripe.com/**',route=>route.fulfill({contentType:'text/html',body:'<!doctype html><title>Fixture payment</title><h1>Offline Stripe fixture</h1>'}));
  await page.goto(storeUrl(2));
  const panel=page.locator('#vp3HardwareStoreCanvas');await panel.waitFor();await panel.getByRole('heading',{name:'Shop VP3'}).waitFor();
  const builder=page.locator('#vp3HardwareBuildsCanvas');
  check(await page.locator('#chatComposerShell').isVisible()&&await page.locator('.vp3-orb-ball').isVisible(),'The existing Chat footer and Agent orb remain available in VP3 Store');
  check(await page.locator('#chatForm').count()===1&&await page.locator('iframe').count()===0,'The store uses one existing composer and no nested iframe');
  check(await panel.getByRole('button',{name:'Manage catalog',exact:true}).isHidden(),'Buyer accounts do not see store administration');
  check(!(await panel.textContent()).includes('Private Draft'),'Unpublished products remain absent from the buyer catalog');
  const initial=(await api(page,2,'bootstrap')).body;
  const kits=['audio-starter-v1','screen-camera-starter-v1'].map(id=>initial.catalog.find(p=>p.kit_id===id&&p.kind==='kit'));
  check(kits.every(p=>p?.status==='published')&&initial.catalog.some(p=>p.kind==='manufactured'),'The central store contains both published builder kits and manufactured VP3 products');
  check(await panel.getByRole('heading',{name:'VP3 Store',exact:true}).isVisible()&&await panel.locator('[data-product-id]').count()===initial.catalog.length,'VP3 Store presents the whole shared catalog under one storefront');
  check(initial.catalog.every(p=>!Object.hasOwn(p.details,'supplier_offers'))&&!JSON.stringify(initial).includes('Fixture procurement private')&&!JSON.stringify(initial).includes('supplier.example.test/private-control'),'Buyer bootstrap omits supplier offers and purchasing reference links before they reach the browser');
  check(kits.every(kit=>kit.kit_contents_ready&&kit.kit_contents.length>0&&kit.kit_contents.every(part=>initial.catalog.some(p=>p.id===part.product_id&&p.details.mpn===part.mpn))),'Every published kit item resolves to the same canonical product identity and MPN in the central catalog');
  await page.setViewportSize({width:1440,height:1450});
  await page.screenshot({path:artifact+'/store-catalog-1440.png',fullPage:true});
  await page.setViewportSize({width:360,height:800});
  check(await page.evaluate(()=>document.documentElement.scrollWidth<=innerWidth+1&&document.getElementById('vp3HardwareStoreCanvas').scrollWidth<=document.getElementById('vp3HardwareStoreCanvas').clientWidth+1)&&await page.locator('#chatComposerShell').isVisible()&&await page.locator('.vp3-orb-ball').isVisible(),'The central product catalog fits a phone while preserving Chat and the orb');
  await page.screenshot({path:artifact+'/store-catalog-360.png',fullPage:true});await page.setViewportSize({width:1440,height:960});
  const controlId='c1000000-0000-4000-8000-000000000001';
  await page.goto(storeUrl(2)+'&hardware_item='+controlId);
  await panel.locator('[data-product-detail="'+controlId+'"]').waitFor();
  check(await panel.getByRole('button',{name:'Back to products',exact:true}).isVisible(),'A signed-in DDD link opens the selected product directly');
  await panel.getByRole('button',{name:'Back to products',exact:true}).click();
  await panel.getByRole('heading',{name:'Shop VP3'}).waitFor();
  await page.goto(storeUrl(2));
  await panel.locator('[data-product-id="'+controlId+'"]').getByRole('button',{name:'View product',exact:true}).click();
  const controlDetail=panel.locator('[data-product-detail="'+controlId+'"]');await controlDetail.waitFor();
  check((await controlDetail.textContent()).includes('Fixture Instruments')&&(await controlDetail.textContent()).includes('FIX-CONTROL-01')&&(await controlDetail.locator('.vps-specs').textContent()).includes('5 V DC'),'A component detail view exposes manufacturer MPN and technical specifications');
  check(await controlDetail.getByRole('link',{name:/^Fixture technical reference/}).getAttribute('href')==='https://docs.example.test/control-module','Public technical references use the saved canonical source URL');
  check((await controlDetail.locator('.vps-specs').textContent()).includes('<img src=x onerror=alert(1)>')&&await controlDetail.locator('img[src="x"]').count()===0,'Specification values render as text without creating injected HTML');
  check(!(await controlDetail.textContent()).includes('Fixture procurement private')&&await panel.locator('#vps-supplier-offers').count()===0,'Buyer product details do not expose purchasing costs or supplier editor controls');
  await page.screenshot({path:artifact+'/store-component-1440.png',fullPage:true});await page.setViewportSize({width:360,height:800});
  check(await page.evaluate(noOverflow)&&await page.locator('#chatComposerShell').isVisible()&&await page.locator('.vp3-orb-ball').isVisible(),'Detailed component specifications fit a phone while preserving the shared Chat controls');
  await page.screenshot({path:artifact+'/store-component-360.png',fullPage:true});await controlDetail.locator('.vps-technical-details').evaluate(e=>e.scrollIntoView({block:'start'}));
  await page.screenshot({path:artifact+'/store-component-specs-360.png',fullPage:true});await page.setViewportSize({width:1440,height:960});
  await panel.getByRole('button',{name:'Back to products',exact:true}).click();await panel.getByRole('heading',{name:'Shop VP3'}).waitFor();
  const screenKit=kits[1],includedPart=screenKit.kit_contents.find(part=>part.included_with_product_id);
  assert.ok(includedPart,'The canonical screen kit must identify its manufacturer-included component.');
  const includedParent=screenKit.kit_contents.find(part=>part.product_id===includedPart.included_with_product_id);assert.ok(includedParent);
  await panel.locator('[data-product-id="'+screenKit.id+'"]').getByRole('button',{name:'View product',exact:true}).click();
  const kitDetail=panel.locator('[data-product-detail="'+screenKit.id+'"]');await kitDetail.waitFor();
  check(await kitDetail.locator('.vps-kit-contents [data-component-id]').count()===screenKit.kit_contents.length,'A kit detail view itemizes every canonical component instead of only a free-text packing list');
  const includedRow=kitDetail.locator('[data-component-id="'+includedPart.product_id+'"]');
  check((await includedRow.textContent()).includes(includedPart.title)&&(await includedRow.textContent()).includes(includedParent.title),'The kit identifies which component is already included with its parent product');
  await page.screenshot({path:artifact+'/store-kit-components-1440.png',fullPage:true});
  await page.setViewportSize({width:360,height:800});await panel.evaluate(e=>e.scrollTop=0);
  check(await page.evaluate(noOverflow),'The researched kit component list fits a narrow phone without horizontal overflow');
  await page.screenshot({path:artifact+'/store-kit-components-360.png',fullPage:true});await kitDetail.locator('.vps-kit-contents').evaluate(e=>e.scrollIntoView({block:'start'}));
  await page.screenshot({path:artifact+'/store-kit-contents-focused-360.png',fullPage:true});await page.setViewportSize({width:1440,height:960});
  await includedRow.getByRole('button',{name:'View component',exact:true}).click();
  const includedDetail=panel.locator('[data-product-detail="'+includedPart.product_id+'"]');await includedDetail.waitFor();
  check((await includedDetail.textContent()).includes(includedPart.mpn)&&await includedDetail.getByRole('button',{name:'Add for quote',exact:true}).isVisible()&&await includedDetail.getByRole('button',{name:'Add to cart',exact:true}).count()===0,'Included component links open their canonical listing without inventing a separately priced purchase');
  await page.screenshot({path:artifact+'/store-included-component-1440.png',fullPage:true});
  await page.setViewportSize({width:360,height:800});await includedDetail.locator('.vps-technical-details').evaluate(e=>e.scrollIntoView({block:'start'}));
  await page.screenshot({path:artifact+'/store-included-component-specs-360.png',fullPage:true});await page.setViewportSize({width:1440,height:960});
  await panel.getByRole('button',{name:'Back to products',exact:true}).click();await kitDetail.waitFor();
  check(await kitDetail.isVisible(),'Returning from a component restores the exact parent kit detail');
  await panel.getByRole('button',{name:'Back to products',exact:true}).click();await panel.getByRole('heading',{name:'Shop VP3'}).waitFor();
  for(const [index,kit]of kits.entries()){
    const card=panel.locator('[data-product-id="'+kit.id+'"]');
    const identity={sku:await card.locator(':scope > .vps-sku').textContent(),price:await card.locator('.vps-price').textContent()};
    const savesBefore=requests.filter(r=>r.action==='save').length;
    await panel.locator('#vps-builder').click();await builder.locator('[data-rendered=true]').waitFor();
    if(index===0){
      await builder.locator('#vhs-build-name').fill('Unsaved private kit design');await builder.locator('#vhs-battery').selectOption('v25');
      await builder.locator('#vhs-service').selectOption('custom_sdk');await builder.locator('#vhs-sdk-request').fill('Keep my unsaved driver notes.');
    }
    await builder.getByRole('button',{name:'Buy this kit',exact:true}).nth(1).waitFor();
    check(await builder.getByRole('button',{name:'Buy this kit',exact:true}).count()===2&&await builder.locator('#vhs-order').isDisabled(),'Both offered builder kits can be bought before saving a custom build ('+kit.kit_id+')');
    await builder.locator('[data-hardware-kit-buy="'+kit.kit_id+'"]').click();await panel.locator('#vps-kit-products').waitFor();
    const linked=panel.locator('#vps-kit-products [data-product-id="'+kit.id+'"]');await linked.waitFor();
    check(await panel.locator('#vps-kit-products [data-product-id]').count()===1&&await linked.locator(':scope > .vps-sku').textContent()===identity.sku&&await linked.locator('.vps-price').textContent()===identity.price,'Builder purchase opens the exact store SKU and price ('+kit.kit_id+')');
    await linked.getByRole('button',{name:'Add to cart',exact:true}).click();await panel.locator('#vps-status').getByText(/added to your cart/).waitFor();
    const linkedCart=(await api(page,2,'bootstrap')).body.cart,line=linkedCart.items.find(item=>item.product_id===kit.id);
    check(line?.quantity===1&&!line.build_id&&line.product.sku===kit.sku&&line.product.price_cents===kit.price_cents&&line.product.available_quantity===kit.available_quantity,'Direct kit purchase uses canonical catalog stock and adds no unsaved build configuration ('+kit.kit_id+')');
    if(index===0){
      await panel.locator('#vps-builder').click();await builder.locator('[data-rendered=true]').waitFor();
      check(await builder.locator('#vhs-build-name').inputValue()==='Unsaved private kit design'&&await builder.locator('#vhs-battery').inputValue()==='v25'&&await builder.locator('#vhs-sdk-request').inputValue()==='Keep my unsaved driver notes.','Returning from a kit listing restores private unsaved configuration and SDK notes');
      await builder.locator('[data-hardware-kit-buy="'+kit.kit_id+'"]').click();await panel.locator('#vps-kit-products').waitFor();
    }
    check(requests.filter(r=>r.action==='save').length===savesBefore,'Buying a standard kit does not silently save the private builder draft ('+kit.kit_id+')');
    await page.locator('[data-hardware-store-open]').click();await panel.getByRole('heading',{name:'Shop VP3'}).waitFor();
    const mainCard=panel.locator('[data-product-id="'+kit.id+'"]');
    check(await mainCard.locator('.vps-price').textContent()===identity.price&&(await api(page,2,'bootstrap')).body.cart.items.some(item=>item.product_id===kit.id&&item.quantity===1),'Returning to the central store preserves the same product and cart ('+kit.kit_id+')');
    await mainCard.getByRole('button',{name:'Add to cart',exact:true}).click();await panel.locator('#vps-status').getByText(/added to your cart/).waitFor();
    const merged=(await api(page,2,'bootstrap')).body.cart.items.filter(item=>item.product_id===kit.id);
    check(merged.length===1&&merged[0].quantity===2,'Main-store and builder additions combine in one canonical cart line ('+kit.kit_id+')');
  }
  const directCart=(await api(page,2,'bootstrap')).body.cart;
  check(directCart.items.length===2&&await panel.locator('#vps-cart-count').textContent()==='4','The shared cart retains both kits across storefront and builder switches');
  const resetCart=await api(page,2,'cart_set',{expected_revision:directCart.revision,items:[]});assert.equal(resetCart.status,200);
  await page.reload();await panel.getByRole('heading',{name:'Shop VP3'}).waitFor();
  const product=panel.locator('[data-product-id="c1000000-0000-4000-8000-000000000001"]');
  await product.getByLabel('Quantity for VP3 Control Module').fill('2');await product.getByRole('button',{name:'Add to cart',exact:true}).click();
  await panel.locator('#vps-status').getByText(/added to your cart/).waitFor();
  check(await panel.locator('#vps-cart-count').textContent()==='2','Adding a quantity updates the persisted cart and visible count');
  await page.reload();await panel.getByRole('heading',{name:'Shop VP3'}).waitFor();
  check(await panel.locator('#vps-cart-count').textContent()==='2','The account cart survives a page reload');
  await panel.locator('[data-store-tab="cart"]').click();await fillDelivery(panel);
  await panel.locator('#vps-review-order').click();await panel.locator('#vps-checkout').waitFor();
  check((await panel.locator('#vps-review-box').textContent()).includes('$106.90'),'The order review uses the real server subtotal plus configured shipping');
  check(await panel.getByLabel('Full name',{exact:true}).inputValue()==='Fixture Buyer','Form values survive the review request');
  await page.screenshot({path:artifact+'/store-cart-1440.png',fullPage:true});
  const beforeCheckout=requests.filter(r=>r.action==='checkout').length;
  await panel.locator('#vps-checkout').click();await panel.locator('#vps-status').getByText(/accept the order terms/).waitFor();
  check(requests.filter(r=>r.action==='checkout').length===beforeCheckout,'An unaccepted review never sends a payment creation request');
  await panel.getByRole('checkbox',{name:/I have reviewed my order/}).check();
  let loseCheckoutResponse=true;
  await page.route('**/api/hardware-store-v1.php',async route=>{
    const body=route.request().postDataJSON();
    if(body.action==='checkout'&&loseCheckoutResponse){loseCheckoutResponse=false;const response=await route.fetch();assert.equal(response.status(),200,await response.text());await route.abort('connectionreset');}
    else await route.continue();
  });
  await panel.locator('#vps-checkout').click();
  await panel.locator('#vps-status[data-error="true"]').waitFor();
  const savedAfterLoss=await api(page,2,'orders');
  check(savedAfterLoss.status===200&&savedAfterLoss.body.orders.length===1&&savedAfterLoss.body.orders[0].payment_status==='pending','A lost checkout response leaves one recoverable unpaid order');
  const purchaseId=savedAfterLoss.body.orders[0].id;
  await panel.locator('#vps-checkout').click();await page.waitForURL('https://checkout.stripe.com/**');
  const checkoutRequests=requests.filter(r=>r.action==='checkout');
  check(checkoutRequests.length===2&&checkoutRequests[0].request_id===checkoutRequests[1].request_id,'Retrying after a lost response preserves the same checkout request identity');
  check(checkoutRequests[1].shipping.region==='AZ'&&checkoutRequests[1].email==='buyer@example.test'&&!('total_cents'in checkoutRequests[1]),'Checkout submits reviewed delivery and IDs without client-controlled prices');
  const provider=JSON.parse(await fs.readFile(tmp+'/store.sqlite.provider.json','utf8'));
  check(Object.keys(provider.sessions).length===1&&provider.calls.filter(c=>c.method==='POST').length===1,'Browser recovery reuses the original provider session');
  await page.goto(storeUrl(2)+'&hardware_store_tab=orders&hardware_order_id='+purchaseId);
  await panel.getByText('Payment: Pending',{exact:true}).waitFor();
  check(!(await panel.textContent()).includes('Payment: Paid'),'A return from the payment page cannot fabricate a paid order');

  await panel.locator('#vps-builder').click();
  await builder.waitFor();await builder.locator('[data-rendered=true]').waitFor();
  check(await builder.locator('#vhs-order').isDisabled(),'An unsaved hardware configuration cannot be attached to an order');
  await builder.locator('#vhs-build-name').fill('My SDK review build');await builder.locator('#vhs-service').selectOption('custom_sdk');
  await builder.locator('#vhs-sdk-request').fill('Review the custom speaker driver.');
  await builder.getByRole('button',{name:'Save to VP3',exact:true}).click();await builder.locator('#vhs-save-note').getByText(/Saved privately to VP3/).waitFor();
  const savedBuild=requests.findLast(r=>r.action==='save');assert.ok(savedBuild);
  await builder.locator('#vhs-order').click();await panel.getByRole('heading',{name:'Review your saved build'}).waitFor();
  check((await panel.textContent()).includes('Review the custom speaker driver.')&&await panel.locator('#vps-checkout').count()===0,'Custom SDK requirements are preserved and directed to a reviewed quote');
  await panel.getByLabel('Email',{exact:true}).fill('buyer@example.test');await panel.getByLabel('What would you like us to review?').fill('Check assembly and SDK availability.');
  await panel.locator('#vps-build-quote').click();await panel.locator('#vps-status').getByText(/Quote request saved/).waitFor();
  const quoteRequest=requests.findLast(r=>r.action==='quote_request');
  check(quoteRequest.build_id===savedBuild.id&&quoteRequest.build_revision===1,'A build quote carries the saved build identity and exact revision');
  const orders=await api(page,2,'orders');const quoteOrder=orders.body.orders.find(o=>o.kind==='quote');assert.ok(quoteOrder);
  check(quoteOrder.snapshot.build.draft.custom_sdk_request==='Review the custom speaker driver.'&&quoteOrder.payment_status==='unpaid','The quote snapshot preserves SDK requirements without confirming a payment or installation');
  const changedDraft={...savedBuild.draft,name:'Edited after ordering'};
  const changed=await page.request.post(origin+'/api/hardware-builds-v1.php',{data:{action:'save',id:savedBuild.id,expected_revision:1,draft:changedDraft,csrf_token:'fixture-store-token-2'}});
  assert.equal(changed.status(),200,await changed.text());
  const frozen=await api(page,2,'order_get',{id:quoteOrder.id});
  check(frozen.body.order.snapshot.build.draft.name==='My SDK review build','Later build edits cannot change the configuration attached to an existing quote');

  for(const viewport of[{width:1440,height:960},{width:768,height:1024},{width:360,height:800}]){
    await page.setViewportSize(viewport);await page.waitForTimeout(60);
    const bounds=await page.evaluate(()=>{const canvas=document.getElementById('vp3HardwareStoreCanvas'),footer=document.getElementById('chatComposerShell');return{pageWidth:document.documentElement.scrollWidth,canvasWidth:canvas.scrollWidth,canvasClient:canvas.clientWidth,footer:footer.getBoundingClientRect().toJSON()};});
    check(bounds.pageWidth<=viewport.width+1&&bounds.canvasWidth<=bounds.canvasClient+1,'No horizontal overflow at '+viewport.width+' px');
    check(bounds.footer.bottom<=viewport.height+2&&bounds.footer.height>30&&await page.locator('.vp3-orb-ball').isVisible(),'The shared footer and orb remain on-screen at '+viewport.width+' px');
    await panel.evaluate(e=>e.scrollTop=0);await page.screenshot({path:artifact+'/store-'+viewport.width+'.png',fullPage:true});
  }
  await page.setViewportSize({width:1440,height:960});
  const adminPage=await browser.newPage();await adminPage.goto(storeUrl(1));
  const saveProduct=async(id,changes)=>{
    const current=(await api(adminPage,1,'admin_bootstrap')).body.catalog.find(p=>p.id===id);assert.ok(current);
    const saved=await api(adminPage,1,'product_save',{expected_revision:current.revision,product:{...productInput(current),...changes}});
    assert.equal(saved.status,200,JSON.stringify(saved.body));return saved;
  };
  const audioProduct=(await api(adminPage,1,'admin_bootstrap')).body.catalog.find(p=>p.id===kits[0].id);
  const variant={...productInput(audioProduct),id:'c1000000-0000-4000-8000-000000000004',sku:'VP3-FIXTURE-KIT-AUDIO-ALT',title:'VP3 Audio starter alternate pack',price_cents:15900,stock_on_hand:3,hardware_revision:'TEST-B'};
  const variantSaved=await api(adminPage,1,'product_save',{expected_revision:0,product:variant});assert.equal(variantSaved.status,200,JSON.stringify(variantSaved.body));
  const mutationsBeforeChoice=requests.filter(r=>r.action==='cart_set'||r.action==='checkout').length;
  await page.goto(storeUrl(2)+'&hardware_kit_id=audio-starter-v1');await panel.locator('#vps-kit-products').waitFor();
  check(await panel.locator('#vps-kit-products [data-product-id]').count()===2&&await panel.locator('#vps-kit-status').isVisible(),'A kit deep link displays every published SKU variant for explicit choice');
  check(requests.filter(r=>r.action==='cart_set'||r.action==='checkout').length===mutationsBeforeChoice,'Opening a kit with multiple products never silently chooses or purchases a SKU');
  const variantCard=panel.locator('[data-product-id="'+variant.id+'"]');
  await variantCard.getByRole('button',{name:'Add to cart',exact:true}).click();await panel.locator('#vps-status').getByText(/added to your cart/).waitFor();
  const chosenCart=(await api(page,2,'bootstrap')).body.cart;
  check(chosenCart.items.some(line=>line.product_id===variant.id&&line.product.sku===variant.sku&&line.product.price_cents===15900&&!line.build_id)&&!chosenCart.items.some(line=>line.product_id===audioProduct.id),'Explicit kit choice adds only the chosen canonical variant at its own price');
  await page.screenshot({path:artifact+'/store-kit-choices-1440.png',fullPage:true});
  await page.setViewportSize({width:360,height:800});
  check(await page.evaluate(()=>document.documentElement.scrollWidth<=innerWidth+1&&document.getElementById('vp3HardwareStoreCanvas').scrollWidth<=document.getElementById('vp3HardwareStoreCanvas').clientWidth+1)&&await page.locator('#chatComposerShell').isVisible()&&await page.locator('.vp3-orb-ball').isVisible(),'Multiple standard kit choices fit a phone without replacing the shared composer or orb');
  await panel.evaluate(e=>e.scrollTop=0);await page.screenshot({path:artifact+'/store-kit-choices-360.png',fullPage:true});await page.setViewportSize({width:1440,height:960});
  await panel.locator('#vps-builder').click();await builder.locator('[data-rendered=true]').waitFor();
  await builder.locator('[data-preset="audio"]').click();await builder.locator('#vhs-build-name').fill('My standard variant build');
  await builder.locator('#vhs-service').selectOption('self_install');await builder.locator('#vhs-sdk-request').fill('');await builder.locator('#vhs-homeserver-required').uncheck();
  await builder.evaluate(e=>e.scrollTop=0);
  await page.screenshot({path:artifact+'/builder-kit-actions-1440.png',fullPage:true});
  await builder.getByRole('button',{name:'Save to VP3',exact:true}).click();await builder.locator('#vhs-save-note').getByText(/Saved privately to VP3/).waitFor();
  const standardBuild=requests.findLast(r=>r.action==='save');assert.ok(standardBuild);
  const beforeBuildChoice=requests.filter(r=>r.action==='cart_set').length;
  await builder.locator('#vhs-order').click();await panel.getByRole('heading',{name:'Review your saved build'}).waitFor();
  check(await panel.locator('[data-product-id]').count()===2&&await panel.locator('#vps-build-quote').count()===0&&requests.filter(r=>r.action==='cart_set').length===beforeBuildChoice,'A saved standard build also requires an explicit product choice when multiple kits match');
  await panel.locator('[data-product-id="'+variant.id+'"]').getByRole('button',{name:'Add this build to cart',exact:true}).click();await panel.getByRole('heading',{name:'Your cart'}).waitFor();
  const withBuild=(await api(page,2,'bootstrap')).body.cart;
  check(withBuild.items.some(line=>line.product_id===variant.id&&line.build_id===standardBuild.id&&line.build_revision===1),'The selected saved-build variant attaches exactly the reviewed build revision');
  const clearChosen=await api(page,2,'cart_set',{expected_revision:withBuild.revision,items:[]});assert.equal(clearChosen.status,200);
  await saveProduct(variant.id,{status:'archived'});
  for(const status of['draft','archived']){
    await saveProduct(audioProduct.id,{status});
    await page.goto(storeUrl(2)+'&hardware_kit_id=audio-starter-v1');await panel.locator('#vps-kit-status').waitFor();
    check(await panel.locator('[data-store-add]').count()===0&&await panel.locator('[data-product-id]').count()===0,(status==='archived'?'An ':'A ')+status+' kit cannot be bought through the builder deep link');
    const unavailableCart=(await api(page,2,'bootstrap')).body.cart;
    const unavailable=await api(page,2,'cart_set',{expected_revision:unavailableCart.revision,items:[{product_id:audioProduct.id,quantity:1}]});
    check(unavailable.status===409,'The real cart API rejects the '+status+' kit even when its product ID is supplied directly');
  }
  await page.goto(storeUrl(2)+'&hardware_kit_id=missing-kit-v1');await panel.locator('#vps-kit-status').waitFor();
  check(await panel.locator('[data-product-id]').count()===0&&await panel.locator('[data-store-add]').count()===0,'A missing kit displays an unavailable state without another product being substituted');
  await saveProduct(audioProduct.id,{status:'published'});await adminPage.close();
  await page.goto(storeUrl(1));await panel.getByRole('button',{name:'Manage catalog',exact:true}).waitFor();
  await panel.locator('[data-store-tab="catalog"]').click();await panel.getByRole('heading',{name:'Manage VP3 catalog'}).waitFor();
  check((await panel.textContent()).includes('Private Draft <img src=x onerror=alert(1)>')&&await panel.locator('img[src="x"]').count()===0,'Admin-only product text is escaped instead of inserted as HTML');
  const adminControl=(await api(page,1,'admin_bootstrap')).body.catalog.find(p=>p.id===controlId);
  check(adminControl.details.supplier_offers[0].unit_price_cents===1299&&adminControl.details.supplier_offers[0].stock_quantity===999&&adminControl.details.supplier_offers[0].url==='https://supplier.example.test/private-control','Only the administrator API includes recorded supplier prices stock and evidence URLs');
  await panel.locator('[data-catalog-product-id="'+controlId+'"]').getByRole('button',{name:'Edit product',exact:true}).click();
  const supplierRow=panel.locator('#vps-supplier-offers [data-supplier-row]').first();
  check(await panel.getByLabel('Manufacturer',{exact:true}).inputValue()==='Fixture Instruments'&&await supplierRow.getByLabel('Supplier reference price (USD)',{exact:true}).inputValue()==='12.99'&&await supplierRow.getByLabel('Supplier URL (HTTPS)',{exact:true}).inputValue()==='https://supplier.example.test/private-control','The real product editor loads manufacturer identity and separate purchasing references');
  await panel.getByLabel('Manufacturer',{exact:true}).fill('Fixture Instruments updated');await panel.getByLabel('Manufacturer part number',{exact:true}).fill('FIX-CONTROL-02');
  await panel.getByLabel('Hardware catalog reference',{exact:true}).fill('fixture-control-module-v2');await panel.getByLabel('Product notes',{exact:true}).fill('Edited notes <script>ignored</script>');
  await panel.locator('[data-spec-row]').first().getByLabel('Specification value',{exact:true}).fill('6 V DC');
  await panel.getByRole('button',{name:'Add specification',exact:true}).click();
  const extraSpec=panel.locator('[data-spec-row]').last();await extraSpec.getByLabel('Specification name',{exact:true}).fill('Enclosure');await extraSpec.getByLabel('Specification value',{exact:true}).fill('Prototype <b>only</b>');
  await panel.getByRole('button',{name:'Add technical source',exact:true}).click();
  const extraSource=panel.locator('[data-source-row]').last();await extraSource.getByLabel('Source label',{exact:true}).fill('Updated fixture reference');await extraSource.getByLabel('Source URL (HTTPS)',{exact:true}).fill('https://docs.example.test/control-module-v2');
  await supplierRow.getByLabel('Supplier reference price (USD)',{exact:true}).fill('14.99');
  await panel.getByRole('button',{name:'Add supplier offer',exact:true}).click();const extraOffer=panel.locator('[data-supplier-row]').last();
  for(const [label,value]of [['Supplier','Private alternate supplier'],['Supplier SKU','SUP-ALT-CONTROL'],['Supplier URL (HTTPS)','https://supplier.example.test/alternate'],['Checked on','2026-12-01'],['Supplier research notes','Search-index fixture only; no owned VP3 stock.']])await extraOffer.getByLabel(label,{exact:true}).fill(value);
  await extraOffer.getByLabel('Supplier availability',{exact:true}).selectOption('backorder');await extraOffer.getByLabel('Evidence',{exact:true}).selectOption('search_index');
  await page.screenshot({path:artifact+'/store-supplier-editor-1440.png',fullPage:true});
  await panel.locator('#vps-save-product').click();await panel.locator('#vps-status').getByText('Product saved.',{exact:true}).waitFor();
  const editedControl=(await api(page,1,'admin_bootstrap')).body.catalog.find(p=>p.id===controlId);
  check(editedControl.details.manufacturer==='Fixture Instruments updated'&&editedControl.details.mpn==='FIX-CONTROL-02'&&editedControl.details.specs.length===3&&editedControl.details.specs[0].value==='6 V DC'&&editedControl.details.sources.length===2,'Manufacturer MPN specifications and technical references persist through the actual product form');
  check(editedControl.details.supplier_offers[0].unit_price_cents===1499&&editedControl.details.supplier_offers[1].unit_price_cents===null&&editedControl.details.supplier_offers[1].stock_quantity===null&&editedControl.details.supplier_offers[1].evidence==='search_index'&&editedControl.price_cents===4995&&editedControl.stock_on_hand===8,'Supplier edits preserve unknown values and do not alter the retail price or owned inventory');
  const frozenControl=(await api(page,1,'order_get',{id:purchaseId})).body.order.snapshot.items[0];
  check(frozenControl.details.manufacturer==='Fixture Instruments'&&frozenControl.details.mpn==='FIX-CONTROL-01'&&frozenControl.details.specs[0].value==='5 V DC'&&!JSON.stringify(frozenControl).includes('supplier_offers'),'An existing buyer order keeps its original technical details after a real admin edit');
  await panel.locator('[data-catalog-product-id="'+screenKit.id+'"]').getByRole('button',{name:'Edit product',exact:true}).click();await panel.evaluate(e=>e.scrollTop=0);
  await page.screenshot({path:artifact+'/store-seeded-editor-1440.png',fullPage:true});await page.setViewportSize({width:360,height:800});
  check(await page.evaluate(noOverflow)&&await page.locator('#chatComposerShell').isVisible(),'A researched kit with all canonical component controls fits the mobile editor');
  await page.screenshot({path:artifact+'/store-seeded-editor-360.png',fullPage:true});await panel.locator('#vps-specs').evaluate(e=>e.scrollIntoView({block:'start'}));
  await page.screenshot({path:artifact+'/store-seeded-spec-editor-360.png',fullPage:true});await panel.locator('#vps-kit-items').evaluate(e=>e.scrollIntoView({block:'start'}));
  await page.screenshot({path:artifact+'/store-seeded-kit-controls-360.png',fullPage:true});await page.setViewportSize({width:1440,height:960});
  await panel.getByRole('button',{name:'Back to catalog',exact:true}).click();
  await panel.getByRole('button',{name:'Add product',exact:true}).click();
  await panel.getByLabel('Product name',{exact:true}).fill('VP3 Bench <b>Device</b>');await panel.getByLabel('SKU',{exact:true}).fill('VP3-FIXTURE-BENCH');
  await panel.getByLabel('Product type',{exact:true}).selectOption('manufactured');await panel.getByLabel('Visibility',{exact:true}).selectOption('published');
  await panel.getByLabel('Availability',{exact:true}).selectOption('coming_soon');await panel.getByLabel('Description',{exact:true}).fill('A future manufactured product.');
  await panel.locator('#vps-save-product').click();await panel.locator('#vps-status').getByText('Product saved.',{exact:true}).waitFor();
  const catalog=await api(page,1,'admin_bootstrap');const newProduct=catalog.body.catalog.find(p=>p.sku==='VP3-FIXTURE-BENCH');
  check(newProduct?.kind==='manufactured'&&newProduct?.price_cents===null&&newProduct?.availability==='coming_soon','Admin can publish a future manufactured product without inventing a sale price');
  check(await panel.locator('b').count()===0,'New catalog names remain escaped after saving');
  await panel.getByRole('button',{name:'Add product',exact:true}).click();
  await panel.getByLabel('Product name',{exact:true}).fill('QA canonical kit fixture');await panel.getByLabel('SKU',{exact:true}).fill('VP3-FIXTURE-EDITOR-KIT');await panel.getByLabel('Builder kit',{exact:true}).selectOption('screen-camera-starter-v1');
  for(const [index,part]of [{id:includedParent.product_id,quantity:1},{id:includedPart.product_id,quantity:1,parent:includedParent.product_id},{id:controlId,quantity:2}].entries()){
    await panel.getByRole('button',{name:'Add kit component',exact:true}).click();const row=panel.locator('[data-kit-item-row]').nth(index);
    await row.getByLabel('Component product',{exact:true}).selectOption(part.id);await row.getByLabel('Quantity per kit',{exact:true}).fill(String(part.quantity));
    if(part.parent)await row.getByLabel('Included with',{exact:true}).selectOption(part.parent);
  }
  await panel.locator('#vps-save-product').click();await panel.locator('#vps-status').getByText('Product saved.',{exact:true}).waitFor();
  const editorKit=(await api(page,1,'admin_bootstrap')).body.catalog.find(p=>p.sku==='VP3-FIXTURE-EDITOR-KIT');
  check(editorKit?.kit_items.length===3&&editorKit.kit_items[1].included_with_product_id===includedParent.product_id&&editorKit.kit_items[2].quantity===2&&editorKit.kit_contents[2].mpn==='FIX-CONTROL-02','Real component selectors save canonical identities quantities and included-with relationships');
  await panel.locator('[data-catalog-product-id="'+editorKit.id+'"]').getByRole('button',{name:'Edit product',exact:true}).click();
  check(await panel.locator('[data-kit-item-row]').count()===3&&await panel.locator('[data-kit-item-row]').nth(1).getByLabel('Included with',{exact:true}).inputValue()===includedParent.product_id&&await panel.locator('[data-kit-item-row]').nth(2).getByLabel('Quantity per kit',{exact:true}).inputValue()==='2','Saved canonical component choices reload into editable controls');
  await panel.locator('[data-store-tab="settings"]').click();await panel.getByLabel('Order terms',{exact:true}).fill('Reviewed fixture terms.');
  await panel.locator('#vps-save-settings').click();await panel.locator('#vps-status').getByText('Store settings saved.',{exact:true}).waitFor();
  const settings=(await api(page,1,'admin_bootstrap')).body.settings;
  check(settings.shipping_cents===700&&settings.tax_mode==='no_tax'&&settings.terms==='Reviewed fixture terms.','Settings preserve integer shipping and explicit tax handling through the real form');
  await panel.locator('[data-store-tab="admin-orders"]').click();
  const quoteCard=panel.locator('.vps-order-list>.vps-card').filter({has:page.getByText('Quote',{exact:true})});
  await quoteCard.getByRole('button',{name:'View order',exact:true}).click();
  await panel.getByLabel('Next fulfillment status',{exact:true}).selectOption('reviewing');await panel.getByLabel('Customer-visible order note',{exact:true}).fill('We are reviewing the requested SDK driver.');
  await panel.getByRole('button',{name:'Save order update',exact:true}).click();await panel.locator('#vps-status').getByText('Order update saved.',{exact:true}).waitFor();
  const reviewed=(await api(page,1,'order_get',{id:quoteOrder.id})).body.order;
  check(reviewed.fulfillment_status==='reviewing'&&reviewed.timeline.some(e=>e.detail?.note==='We are reviewing the requested SDK driver.'),'Admin review notes and status are saved in the real order history');
  await page.goto(storeUrl(2));await panel.getByRole('heading',{name:'Shop VP3'}).waitFor();
  const updatedPublic=(await api(page,2,'bootstrap')).body;
  check(!JSON.stringify(updatedPublic).includes('supplier_offers')&&!JSON.stringify(updatedPublic).includes('Private alternate supplier')&&updatedPublic.catalog.find(p=>p.id===controlId).details.mpn==='FIX-CONTROL-02','Updated public catalog exposes current technical facts while excluding all saved supplier research');
  await panel.locator('[data-product-id="'+controlId+'"]').getByRole('button',{name:'View product',exact:true}).click();await controlDetail.waitFor();
  check((await controlDetail.textContent()).includes('Prototype <b>only</b>')&&(await controlDetail.textContent()).includes('Edited notes <script>ignored</script>')&&await controlDetail.locator('script,b,img[src="x"]').count()===0,'Edited specification values and product notes stay escaped in the public detail view');
  await page.goto(storeUrl(2)+'&hardware_store_tab=orders&hardware_order_id='+quoteOrder.id);await panel.getByText('Fulfillment: Reviewing',{exact:true}).waitFor();
  check(await panel.getByText(/We are reviewing the requested SDK driver\./).isVisible(),'The buyer can read the customer-visible review note');
  // Price a fresh request for the edited build. The original quote remains unchanged.
  const fresh=await api(page,2,'quote_request',{request_id:crypto.randomUUID(),email:'buyer@example.test',build_id:savedBuild.id,build_revision:2});
  assert.equal(fresh.status,200,JSON.stringify(fresh.body));
  const pricedId=fresh.body.order.id;
  await page.goto(storeUrl(1));await panel.getByRole('button',{name:'Manage catalog',exact:true}).waitFor();
  await panel.locator('[data-store-tab="catalog"]').click();
  await panel.locator('details.vps-launch>summary').click();
  check(await panel.getByText(/Packed stock/).first().isVisible(),'Launch checklist shows stock by kit');
  await page.setViewportSize({width:360,height:780});
  await panel.locator('[data-store-tab="admin-orders"]').click();
  await panel.getByLabel('Find orders').fill(pricedId);await panel.getByRole('button',{name:'Search orders'}).click();
  await panel.getByText('Page 1',{exact:true}).waitFor();
  check(await panel.getByRole('button',{name:'View order',exact:true}).count()===1,'Order search finds only this quote');
  await panel.getByRole('button',{name:'View order',exact:true}).click();
  await panel.getByLabel('Next fulfillment status',{exact:true}).selectOption('reviewing');
  await panel.getByLabel('Customer-visible order note',{exact:true}).fill('Reviewing your edited build.');
  await panel.getByRole('button',{name:'Save order update',exact:true}).click();
  await panel.getByLabel('Fulfillment product').selectOption(audioProduct.id);
  await panel.getByLabel('Included work and conditions').fill('Confirm SDK revision with the buyer.');
  await panel.getByLabel('Service fee per unit (USD)').fill('3.45');
  await panel.getByRole('button',{name:'Send priced offer'}).click();
  await panel.getByRole('button',{name:'Replace offer'}).waitFor();
  check(await page.evaluate(noOverflow),'Admin offer fits a 360 px viewport');
  await page.goto(storeUrl(2)+'&hardware_store_tab=orders&hardware_order_id='+pricedId);
  await panel.getByRole('button',{name:'Accept and review payment'}).waitFor();
  check(await panel.getByLabel('Email',{exact:true}).inputValue()==='buyer@example.test','Priced quote retains the buyer email');
  for(const [key,value]of [['Full name','Buyer'],['Street address','120 Test Lane'],['City','Phoenix'],['State / region','AZ'],['Postal code','85020']])await panel.getByLabel(key,{exact:true}).fill(value);
  check(await page.evaluate(noOverflow),'Buyer offer fits a 360 px viewport');
  await panel.getByRole('checkbox',{name:/I accept the quoted/}).check();
  await panel.getByRole('button',{name:'Accept and review payment'}).click();
  await panel.getByRole('button',{name:'Continue payment'}).waitFor();
  check((await panel.innerText()).includes('From quote '+pricedId),'Accepted quote opens its own reserved checkout');
  await panel.getByRole('button',{name:'Continue payment'}).click();
  await page.getByText('Offline Stripe fixture',{exact:true}).waitFor();
  check(requests.filter(r=>r.action==='quote_accept').length===1,'One acceptance reaches the offline payment provider');

  await page.goto(storeUrl(3));await panel.getByRole('heading',{name:'Shop VP3'}).waitFor();
  const denied=await api(page,3,'order_get',{id:purchaseId});check(denied.status===404,'Another signed-in account cannot inspect the buyer’s hardware order');
  const forged=await api(page,3,'orders',{owner_id:2});check(forged.status===403,'A forged owner selector cannot switch the order account');
  await panel.locator('#vps-builder').click();await builder.locator('[data-rendered=true]').waitFor();
  check(await builder.locator('#vhs-build-name').inputValue()==='VP3 audio test','Another owner does not inherit the previous owner’s private builder checkpoint');
  await builder.locator('#vhs-build-name').fill('Other owner private unsaved draft');await builder.locator('#vhs-battery').selectOption('v25');
  await builder.locator('[data-hardware-kit-buy="audio-starter-v1"]').click();await panel.locator('#vps-kit-products').waitFor();
  await page.evaluate(()=>{window.VP3ParticipantContinuity={selectedContext:()=>({participant_id:8})};window.dispatchEvent(new Event('vp3:participant-selection-changed'));});
  await panel.waitFor({state:'detached'});check(await page.locator('#chatComposerShell').isVisible(),'Participant switching clears private order content while preserving the composer');
  await page.evaluate(()=>{window.VP3ParticipantContinuity={selectedContext:()=>null};window.dispatchEvent(new Event('vp3:participant-selection-changed'));return window.VP3HardwareBuildsV1.open();});
  await builder.locator('[data-rendered=true]').waitFor();
  check(await builder.locator('#vhs-build-name').inputValue()==='VP3 audio test'&&await builder.locator('#vhs-battery').inputValue()==='lipo','Participant switching discards the owner-bound unsaved builder checkpoint');
  await page.goto(storeUrl(1));
  await page.setViewportSize({width:390,height:844});
  await panel.locator('#vps-builder').click();await builder.locator('[data-rendered=true]').waitFor();
  await builder.locator('#vhs-build-name').fill('Private assembly trial');
  await builder.locator('#vhs-cost').click();
  const pricing=builder.locator('#vhs-cost-panel'),estimate=pricing.locator('#vpc-save');
  await pricing.locator('.vpc-metrics').waitFor();
  check(await pricing.locator('[data-part]').count()===5,'Saved audio build gets five itemized part groups');
  check(await pricing.evaluate(el=>el.scrollWidth<=el.clientWidth+1),'Estimate fits the phone layout');
  const put=async(name,value)=>pricing.locator('input[name="'+name+'"]').first().fill(String(value));
  await put('budget',75);await put('retail',149);await put('units',10);
  await put('minutes',15);await put('hourly',20);await put('setup',100);
  await put('shipping',3);await put('packaging',2);await put('fee_bps',2.9);await put('fixed_fee',0.30);
  const create=pricing.locator('#vpc-create');
  check(await create.isDisabled(),'Unreviewed estimate cannot become a Store listing');
  for(const part of await pricing.locator('[data-part]').all()){
    await part.locator(':scope > summary').click();
    await part.getByRole('button',{name:'Add quote',exact:true}).click();
    await part.locator('input[name=supplier]').fill('Private quote');
    await part.locator('input[name=price]').fill('5');
    await part.locator('input[name=stock]').fill('80');
    await part.locator('select option[value="quote-0"]').waitFor({state:'attached'});
    await part.locator('select').selectOption('quote-0');
    check(await pricing.evaluate(el=>el.scrollWidth<=el.clientWidth+1),'Open quote fits mobile width');
    await part.locator(':scope > summary').click();
  }
  await pricing.locator('.vpc-metrics').getByText('$94.38',{exact:true}).waitFor();
  check(await pricing.locator('.vpc-metrics').getByText('$50.00',{exact:true}).isVisible(),'Batch math and payment fees update from live input');
  await pricing.evaluate(el=>el.scrollIntoView({block:'start'}));
  await page.screenshot({path:artifact+'/cost-mobile.png',fullPage:true});
  await estimate.click();await pricing.locator('.vpc-notice').getByText(/saved privately/i).waitFor();
  await pricing.getByRole('button',{name:'Reload saved'}).click();
  await pricing.locator('.vpc-notice').getByText(/Saved estimate/).waitFor();
  check(await pricing.locator('input[name=budget]').inputValue()==='75','Reload restores the private estimate');
  await page.setViewportSize({width:1360,height:900});
  await pricing.locator('input[name=title]').fill('Assembly trial');
  await pricing.locator('textarea[name=description]').fill('Review required.');
  await pricing.locator('input[name=approved]').check();
  await put('units',90);await pricing.locator('.vpc-notice').getByText(/remaining line/).waitFor();
  check(await create.isDisabled()&&!await pricing.locator('input[name=approved]').isChecked(),'Changing the batch clears approval and detects a stock shortage');
  await put('units',10);await pricing.locator('.vpc-notice').getByText(/Saved estimate/).waitFor();
  await pricing.locator('input[name=approved]').check();await create.click();
  await pricing.getByRole('button',{name:'Open linked product'}).click();
  await panel.locator('#vps-product-form').waitFor();
  check(await panel.locator('#vps-product-form [name=title]').first().inputValue()==='Assembly trial'&&
    await panel.locator('#vps-product-form [name=status]').inputValue()==='draft','Pricing opens the exact new unpublished product in the catalog');
  await testProduction({page,panel,builder,storeUrl,check,artifact});
  await page.goto(storeUrl(2)+'&disabled=1');
  check(await page.locator('#vp3HardwareStoreTemplate').count()===0&&await page.locator('#chatComposerShell').isVisible(),'Feature-disabled pages preserve ordinary Chat without a store workspace');
  check(errors.length===0,'No JavaScript runtime errors: '+errors.join('; '));
  await testDispatch({browser,root,tmp,artifact,check});
  console.log(JSON.stringify({checks:checks.length,results:checks},null,2));
}catch(error){
  if(page){console.error(JSON.stringify({url:page.url(),status:await page.locator('#vps-status').textContent().catch(()=>''),visibleText:(await page.locator('body').innerText().catch(()=>'')).slice(-3500)},null,2));await page.screenshot({path:artifact+'/failure.png',fullPage:true}).catch(()=>{});}
  console.error(logs.slice(-2500));throw error;
}
finally{await browser?.close();privacyServer?.kill();server.kill();await fs.rm(tmp,{recursive:true,force:true});}
await import('./hardware-storefront-browser-v6.mjs');
