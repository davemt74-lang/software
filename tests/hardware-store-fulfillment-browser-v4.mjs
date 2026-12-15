import fs from 'node:fs/promises';
import {execFileSync,spawn} from 'node:child_process';
import {createServer} from 'node:net';

export async function testDispatch({browser,root,tmp,artifact,check}){
  const probe=createServer();
  await new Promise(resolve=>probe.listen(0,'127.0.0.1',resolve));
  const port=probe.address().port;
  await new Promise(resolve=>probe.close(resolve));
  const origin='http://127.0.0.1:'+port,db=tmp+'/pilot.sqlite',php=process.env.PHP_BINARY||'php';
  const env={...process.env,VP3_TEST_MYSQL_DSN:'',VP3_HARDWARE_STORE_TEST_DB:db,STRIPE_SECRET_KEY:'',VP3_HARDWARE_STRIPE_WEBHOOK_SECRET:''};
  execFileSync(php,['tests/hardware-store-v1.php'],{env:{...env,VP3_DISPATCH_TEST_DB:db}});
  await fs.writeFile(db+'.owned-seeded','1');
  const id=await fs.readFile(db+'.order','utf8');
  const server=spawn(php,['-S','127.0.0.1:'+port,'-t',root,root+'/tests/fixtures/hardware-device-router-v1.php'],{env,stdio:['ignore','ignore','pipe']});
  let logs='';server.stderr.on('data',b=>logs=(logs+b).slice(-2400));
  const page=await browser.newPage({viewport:{width:1360,height:940}});
  page.setDefaultTimeout(15000);
  page.setDefaultNavigationTimeout(30000);
  const errors=[];page.on('pageerror',e=>errors.push(e.message));
  const btn=(s,t)=>s.getByRole('button',{name:t,exact:true});
  const fit=async s=>s.evaluate(e=>e.scrollWidth<=e.clientWidth+1&&document.documentElement.scrollWidth<=innerWidth+1&&e.getBoundingClientRect().right<=innerWidth+1);
  const url=origin+'/fixture/hardware-store?owner=1&hardware_store=1&hardware_store_tab=admin-orders&hardware_order_id='+id;
  const idle=async()=>page.waitForFunction(()=>!document.querySelector('#vp3-hardware-store[aria-busy=true],#vp3-hardware-owned[aria-busy=true]'));
  const visit=async url=>{await page.waitForLoadState('networkidle');await page.goto(url);};
  const board=page.locator('[data-packing]'),units=board.locator('[data-packing-unit]');
  const click=async b=>{await b.click();await idle();};
  const qr=async()=>{
    await btn(board,'Preview packing slip').click();
    await page.addScriptTag({path:root+'/assets/vendor/jsQR-1.4.0.js'});
    return page.locator('.vpd-label img').evaluateAll(async images=>Promise.all(images.map(async image=>{
      await image.decode();
      const c=document.createElement('canvas');c.width=image.naturalWidth;c.height=image.naturalHeight;
      const ctx=c.getContext('2d');ctx.drawImage(image,0,0);
      return window.jsQR(ctx.getImageData(0,0,c.width,c.height).data,c.width,c.height)?.data;
    })));
  };
  try{
    for(let i=0;i<60;i++){try{const r=await fetch(url);if(r.ok)break;}catch{}await new Promise(r=>setTimeout(r,40));}
    // Exercise slow writes and searches. The next step waits on the live Store root.
    await page.route('**/api/hardware-store-v1.php',async route=>{
      if(['dispatch_change','serial_stock'].includes(route.request().postDataJSON()?.action))await new Promise(resolve=>setTimeout(resolve,225));
      await route.continue();
    });
    await page.goto(url);await board.waitFor();await idle();
    check(await units.count()===2,'Two separate verified purchase units reach the packing bench');
    for(let i=0;i<2;i++){
      const card=units.nth(i);
      await card.getByLabel('Pick serial').fill('MAT-'+(i+1));
      await click(btn(card,'Assign serial'));
      await card.getByLabel('Verify packed serial').fill('MAT-'+(i+1));
      await card.locator('[name=days]').fill('365');
      await click(btn(card,'Verify package'));
      await card.getByText('Verified · MAT-'+(i+1)).waitFor();
    }
    check(await board.getByText(/2 of 2 verified/).isVisible(),'Both serials verified in the same order');
    const codes=await qr();
    check(codes.length===2&&codes[0]!==codes[1]&&codes.every(c=>c?.startsWith(origin+'/chat.php?hardware_owned=1')&&!/MAT-|@|example.test|TRACK/.test(c)),'QR images decode locally to private per-unit references');
    await page.evaluate(()=>{window.print=()=>{window.paper=document.querySelector('#vpd-print-copy')?.innerText||document.querySelector('#vpd-print-copy')?.textContent;};});
    await btn(board,'Print slip and labels').click();
    check(await page.evaluate(()=>window.paper.includes('MAT-1')&&window.paper.includes('MAT-2')&&window.paper.includes('Phoenix')&&!window.paper.includes('Private fixture')&&!document.querySelector('#vpd-print-copy')),'Print includes the two labels and destination, with no supplier data or leftover copy');
    await page.locator('.vpd-paper').evaluate(e=>e.scrollIntoView({block:'center'}));
    await page.screenshot({path:artifact+'/dispatch-labels.png'});
    await btn(board,'Close preview').click();
    await page.getByLabel('Next fulfillment status').selectOption('shipped');
    await page.getByLabel('Tracking number',{exact:true}).fill('MAT-TRACK-01');
    await page.getByLabel('Tracking URL',{exact:true}).fill('https://shipping.example.test/mat');
    await click(btn(page,'Save order update'));
    await page.getByText('Fulfillment: Shipped',{exact:true}).waitFor();
    check(await page.getByText('Open tracking',{exact:true}).isVisible(),'Shipment exposes the saved tracking link');
    await page.setViewportSize({width:390,height:844});
    const openCode=(code,user)=>visit(code.replace('/chat.php?','/fixture/hardware-owned?owner='+user+'&'));
    const owner=page.locator('[data-device-service]');
    for(let i=0;i<2;i++){
      await openCode(codes[i],2);await owner.waitFor();await idle();
      check(await owner.getByText('MAT-'+(i+1),{exact:true}).isVisible()&&await fit(owner),'Correct serial from mobile QR '+(i+1));
      await owner.getByLabel('Device serial').fill('MAT-'+(i+1));
      await owner.getByRole('checkbox').check();
      await click(btn(owner,'Register device'));
      await btn(owner,'Save setup result').waitFor();
      if(i===0){
        await owner.locator('select').selectOption('installed');
        await owner.getByRole('checkbox').check();
        await click(btn(owner,'Save setup result'));
        await owner.evaluate(e=>e.scrollIntoView({block:'start'}));await page.screenshot({path:artifact+'/owner-setup-mobile.png'});
        await testMonitor({page,btn,check,fit,artifact});
        if(!await owner.locator('[name=note]').isVisible())await owner.getByText('Warranty or return request',{exact:true}).click();
        await owner.locator('[name=note]').fill('Housing does not fit');
        await click(btn(owner,'Request service'));
        await owner.getByText(/Your request is open/).waitFor();
      }
    }
    await openCode(codes[0],3);await page.locator('#vp3-hardware-owned').waitFor();await idle();
    check(!await owner.count()&&!((await page.locator('#vp3-hardware-owned').innerText()).includes('MAT-1')),'Scanning from a different account reveals no serial');
    await visit(url);await board.waitFor();await idle();
    const service=units.first();
    for(const title of ['Authorize return','Confirm returned unit']){
      await btn(service,title).waitFor();
      await service.locator('[name=note]').fill('Returned pilot unit');
      await click(btn(service,title));
    }
    await service.locator('select option[value="replace"]').waitFor({state:'attached'});
    await service.getByLabel('Service action').selectOption('replace');
    await service.locator('[name=note]').fill('Inspected return, sending new unit');
    await service.getByLabel('Replacement serial').fill('MAT-3');
    await service.getByLabel('New shipment tracking number').fill('R-03');
    await service.getByRole('checkbox').check();
    check(await fit(board),'Mobile service form fits a single chat surface');
    await click(btn(service,'Send replacement'));
    await service.getByText('MAT-3',{exact:true}).waitFor();
    const updated=await qr();
    check(updated[0]!==codes[0]&&updated[1]===codes[1],'Replacement changes only one QR label');
    await openCode(codes[0],2);await owner.waitFor();
    check(await owner.getByText(/label has been retired/).isVisible()&&!await btn(owner,'Register device').count(),'Retired QR cannot register the new device');
    await openCode(updated[0],2);await owner.waitFor();
    check(await owner.getByText('MAT-3',{exact:true}).isVisible()&&await owner.getByText('Tracking · R-03').isVisible(),'Replacement QR opens the correct serial and shipment');
    await visit(origin+'/fixture/hardware-store?owner=1&hardware_store=1&hardware_store_tab=catalog&hardware_insights=1');
    const stats=page.locator('[data-insight]').filter({hasText:'Production pilot'});await stats.waitFor();await idle();
    check(await fit(stats)&&await stats.getByText('$57.07',{exact:true}).isVisible()&&await stats.getByText('19.2%',{exact:true}).isVisible(),'Mobile specialist view deducts the replacement from margin');
    await stats.getByText('Reorder levels',{exact:true}).click();
    await stats.locator('[name=minimum]').fill('6');await stats.locator('[name=target]').fill('10');
    await click(btn(stats,'Save reorder levels'));await stats.getByText(/Plan 4 more/).waitFor();
    await page.setViewportSize({width:1360,height:930});
    await stats.locator('[name=serial]').fill('MAT-1');await click(btn(stats,'Show inventory'));
    await stats.locator('.vpd-stock-line').getByText('MAT-1',{exact:true}).waitFor();
    check(await stats.locator('.vpd-stock-line').count()===1&&await stats.getByText('Replaced',{exact:true}).isVisible(),'Find the retired serial and its service outcome');
    await stats.evaluate(e=>e.scrollIntoView({block:'center'}));
    await page.screenshot({path:artifact+'/dispatch-insights.png'});
    await click(btn(stats,'Open order'));await board.waitFor();
    check(await service.getByText('MAT-3',{exact:true}).isVisible(),'Original serial links back to the current replacement order');
    check(errors.length===0,'No browser errors during dispatch and service '+errors.join(' '));
    await visit(origin+'/fixture/hardware-store?owner=1&hardware_store=1&hardware_store_tab=catalog&hardware_sales=1');
    const dash=page.locator('[data-sales-dashboard]'),profit=dash.locator('[data-metric=profit] strong');
    await dash.waitFor();await idle();
    check(await fit(dash)&&await profit.innerText()==='$57.07','Sales dashboard shows test profit after replacement');
    const filter=async(name,value)=>{await dash.locator('select[name='+name+']').selectOption(value);await idle();};
    await filter('mode','live');
    check(await profit.innerText()==='$0.00'&&await dash.getByText(/No verified shipped/).isVisible(),'Live totals omit sandbox orders');
    await filter('mode','test');await filter('days','7');await filter('kind','manufactured');
    const row=dash.locator('[data-sales-product]').filter({hasText:'Production pilot'}).first();
    const product=await row.getAttribute('data-sales-product');
    await filter('product',product);
    check(await row.getAttribute('open')!==null&&await dash.locator('.v7-col').count()===7,'Selected product expands and groups the last seven days');
    await filter('trend','expenses');await dash.locator('.v7-col').first().click();
    check(await dash.locator('.v7-detail').innerText().then(t=>t.includes('Expenses $0.00')),'Select a trend point to see daily results');
    await dash.evaluate(e=>e.scrollIntoView({block:'start'}));
    await page.screenshot({path:artifact+'/sales-dashboard.png'});
    await row.getByText('Edit planning assumptions',{exact:true}).click();
    for(const [name,n] of [['lead',60],['build',30],['capacity',1],['target',35]])await row.locator('[name='+name+']').fill(String(n));
    await click(btn(row,'Save planning assumptions'));
    check(await row.getByText(/Supply falls short by 2/).isVisible()&&await row.getByText('At 35% margin').isVisible(),'Save supplier and pricing assumptions without changing stock');
    await page.setViewportSize({width:390,height:844});
    check(await fit(row)&&await fit(dash),'Stock and pricing fit a phone');
    const order=dash.locator('.v7-order').first();
    await order.locator('summary').click();await click(btn(order,'Record actual costs'));
    check(await fit(order)&&await fit(dash),'Cost editor fits a phone');
    await order.locator('[name=fees]').fill('0.01');await click(btn(order,'Cancel'));
    await click(btn(order,'Record actual costs'));
    check(await order.locator('[name=fees]').inputValue()==='','Cancelled costs stay private and the editor opens again');
    await order.locator('[name=fees]').fill('8.00');await order.locator('[name=packaging]').fill('2.50');
    await click(btn(order,'Save order costs'));
    check(await profit.innerText()==='$55.81','Actual fees replace estimates and packaging applies once');
    await page.waitForLoadState('networkidle');await page.reload();await dash.waitFor();await idle();
    check(await profit.innerText()==='$55.81'&&await fit(dash),'Actual costs survive reload');
    await dash.evaluate(e=>e.scrollIntoView({block:'start'}));
    await page.screenshot({path:artifact+'/sales-mobile.png'});
    await click(btn(dash,'Back to catalog'));await click(btn(page,'Sales dashboard'));await dash.waitFor();
    check(await fit(dash)&&!errors.length,'Catalog opens the mobile report without browser errors');
    await visit(origin+'/fixture/hardware-store?owner=2&hardware_store=1&hardware_store_tab=catalog&hardware_sales=1');
    await page.locator('#vp3-hardware-store').waitFor();await idle();
    check(!await dash.count()&&!await btn(page,'Sales dashboard').count(),'Customer cannot open reporting by deep link');
  }catch(e){
    console.error((await page.locator('body').innerText()).slice(0,2400),errors,logs.slice(-550));
    await page.screenshot({path:artifact+'/dispatch-error.png'});throw e;
  }finally{await page.close();server.kill();}
}

async function testMonitor({page,btn,check,fit,artifact}){
  const panel=page.locator('[data-product-monitor]');
  const wait=async()=>page.waitForFunction(()=>document.querySelector('[data-product-monitor]')?.getAttribute('aria-busy')===null);
  const press=async t=>{await btn(panel,t).click();await wait();};
  const pressure=panel.locator('g[data-part="pressure"]');
  const post=async()=>page.evaluate(async()=>(await fetch('/fixture/device-control')).json());
  await btn(panel,'Use welcome mat profile').waitFor();
  check(!await panel.getByLabel('Pressure sensor').isChecked()&&!await panel.getByLabel(/Post steps/).isChecked(),'No default sensor or alert selection');
  await press('Use welcome mat profile');
  await panel.getByLabel(/Post steps/).check();
  await press('Save device profile');
  await press('Start simulator');
  await pressure.waitFor();
  check(await pressure.getAttribute('data-live-state')==='ready'&&await fit(panel),'Mobile 3D view uses the selected pressure profile');
  check(await panel.getByText('86% battery · Firmware sim-1.0').isVisible(),'Battery and firmware came from the authenticated simulator');
  const geometry=()=>panel.locator('polygon[data-part=pressure]').first().getAttribute('points');
  const initial=await geometry();await press('Turn left');await page.waitForTimeout(120);
  check(initial!==await geometry(),'Changing the camera reprojects the component');
  await panel.locator('svg').evaluate(el=>el.scrollIntoView({block:'center'}));
  const target=await pressure.locator('rect').boundingBox();
  await page.mouse.click(target.x+target.width/2,target.y+target.height/2);
  check((await panel.locator('.vp5-detail').innerText()).includes('pressed 0'),'3D selection opens measured state');
  await press('Simulate step');await press('Simulate step');
  const feed=await post();
  check(feed.messages.length===1&&feed.messages[0].conversation_id===42&&feed.messages[0].message.includes('Step detected'),'One simulated step in the private Main Feed');
  await press('Release pressure');await press('Fail pressure sensor');
  check(await pressure.getAttribute('data-live-state')==='error'&&await panel.getByText(/Pressure sensor fault.*request service/).first().isVisible(),'Pressure fault highlighted with service advice');
  await page.setViewportSize({width:390,height:1260});
  await panel.locator('.vp5-panels').evaluate(el=>el.scrollIntoView({block:'center'}));
  await panel.locator('.vp5-panels').screenshot({path:artifact+'/monitor-mobile.png'});
  await page.setViewportSize({width:320,height:760});
  check(await fit(panel),'Monitor fits 320px');
  await page.setViewportSize({width:1360,height:940});await page.waitForTimeout(150);
  check(await fit(panel),'Desktop monitor fits the Chat canvas');
  await panel.locator('.vp5-panels').screenshot({path:artifact+'/monitor.png'});
  await press('Review service request');
  check(await page.locator('[data-device-service] [name=note]').isVisible(),'Service request opens for owner review');
  await press('Restore sensor');
  await press('Toggle low battery');await press('Simulate firmware change');
  check(await panel.getByText('12% battery · Firmware sim-1.1').isVisible()&&await pressure.getAttribute('data-live-state')==='ready','Recovery and firmware revision refresh the same diagram');
  await panel.getByText('Connection and maintenance history',{exact:true}).click();
  await panel.getByLabel('Maintenance note').fill('Tested after reset');
  await press('Save maintenance');
  check(await panel.getByText('Tested after reset',{exact:true}).first().isVisible(),'Owner maintenance saved');
  await press('Stop simulator');await btn(panel,'Start simulator').waitFor();
  check(!await panel.locator('svg').count()&&await panel.getByText(/Alerts off/).isVisible(),'Revocation clears readings and alert permission');
  await page.setViewportSize({width:390,height:844});
}
