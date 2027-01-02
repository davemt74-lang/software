import assert from 'node:assert/strict';
import {createRequire} from 'node:module';
import {readFileSync,mkdirSync} from 'node:fs';
import {execFileSync} from 'node:child_process';
import {fileURLToPath} from 'node:url';
const {chromium}=createRequire(import.meta.url)(process.env.VP3_PLAYWRIGHT_MODULE||'playwright');
const root=new URL('../',import.meta.url),html=execFileSync(process.env.PHP_BINARY||'php',[fileURLToPath(new URL('phone-location.php',root))],{encoding:'utf8'});
const statuses=JSON.parse(execFileSync(process.env.PHP_BINARY||'php',[fileURLToPath(new URL('tests/fixtures/phone-notification-status-v1.php',root))],{encoding:'utf8'}));
const browser=await chromium.launch({headless:true,args:['--no-sandbox'],executablePath:process.env.PLAYWRIGHT_CHROMIUM_EXECUTABLE_PATH||undefined});
try{
 for(const width of [390,320,414,1280]){
  const page=await browser.newPage({viewport:{width,height:width===320?640:width===414?896:844},hasTouch:true});page.setDefaultTimeout(5000);
  const errors=[],requests=[];page.on('pageerror',e=>errors.push(e.message));
  const now=()=>Math.floor(Date.now()/1000),id='d'.repeat(32),profile='a'.repeat(32);
  const device={id,name:'David’s connected iPhone with a long device name',role:'owner',status:'approved',generation:2,allow_location:true,location_state:'live',fix_at:now(),accuracy:8,holder_can_save_places:true,holder_place_version:1,
    communication:{profile_id:profile,revision:1,request_permission_saved:true,information_pending:1},checkins:{ready:true,server_epoch:now(),active:null,recent:[],patterns:[]}};
  device.push=structuredClone(statuses.find(item=>item.name==='stale_worker').device.push);device.push.delivery.last_test.device_id=id;
  await page.addInitScript(()=>Object.defineProperty(navigator,'geolocation',{configurable:true,value:{watchPosition:()=>1,clearWatch:()=>{},getCurrentPosition:ok=>ok({timestamp:Date.now(),coords:{latitude:33.45,longitude:-112.07,accuracy:8}})}}));
  await page.route('https://phone-shell.test/**',async route=>{
   const u=new URL(route.request().url());if(u.pathname==='/phone-location.php')return route.fulfill({contentType:'text/html',body:html});
   if(/^\/phone-[a-z0-9-]+\.(js|css)$/.test(u.pathname))return route.fulfill({contentType:u.pathname.endsWith('.js')?'text/javascript':'text/css',body:readFileSync(new URL(u.pathname.slice(1),root))});
   if(u.pathname!=='/api/phone-location-v1.php')return route.fulfill({status:404});
   const q=route.request().postDataJSON();requests.push(q);
   const ok=data=>{device.checkins.server_epoch=now();return route.fulfill({json:{ok:true,device,owner_name:'David',...data}});};
   if(u.search)return route.fulfill({status:403,json:{ok:false}});
   if(q.action==='status')return ok({});
   if(q.action==='task_list_resume')return ok({list:{ref:'c'.repeat(32),name:'test list'}});
   if(q.action==='camera_status')return ok({camera:null});
   if(q.action==='transcript_list')return ok({sessions:[]});
   if(q.action==='information_list')return ok({information:{profile_id:profile,profile_revision:1,files_ready:true,delete_ready:true,items:[{exchange_id:'e'.repeat(32),version:1,kind:'question',state:'pending',message:'Can you review this?',response:'',created_epoch:now(),updated_epoch:now(),expires_epoch:now()+86400}]}});
   if(q.action==='location_checkin'){
    assert.equal(q.confirmed,true);assert.equal(q.generation,2);assert.equal(q.learn,true);
    device.checkins.active={visit_id:q.visit_id,version:1,label:'',started_epoch:now()-3660,last_fix_epoch:now(),duration_seconds:3660,learning:true};return ok({});
   }
   if(q.action==='location_checkout'){assert.equal(q.version,1);device.checkins.recent=[{...device.checkins.active,ended_epoch:now(),reason:'manual'}];device.checkins.active=null;return ok({});}
   if(q.action==='holder_save_place'){assert.equal(q.holder_place_version,1);assert.equal(q.name,'Studio');return ok({saved_place:{id:'f'.repeat(32),name:q.name}});}
   if(q.action==='chat_status')return ok({turns:[]});
   return route.fulfill({status:409,json:{ok:false}});
  });
  await page.goto('https://phone-shell.test/phone-location.php');
  await page.locator('#phone-home').waitFor();
  const tile=key=>page.locator('#phone-home-grid [data-app='+key+']');
  const logo=page.getByRole('button',{name:'VP3 Home'}),dialog=page.locator('#phone-app-settings');
  const done=()=>dialog.getByRole('button',{name:'Done'}).click();
  const first=()=>page.locator('#phone-home-grid button').first().getAttribute('data-app');
  const noStrip=async()=>{
    assert.equal(await page.locator('#phone-tabs').isVisible(),false,'No upper app strip');
    assert.equal(await page.locator('.phone-header [role="tab"]:visible').count(),0);
    assert.equal(await logo.isVisible(),true,'VP3 always returns to Home');
    const header=await page.locator('.phone-header').evaluate(el=>({
      home:el.closest('#phone-location').dataset.tab==='home',
      background:getComputedStyle(el).backgroundColor
    }));
    assert.equal(header.background,header.home?'rgba(0, 0, 0, 0)':'rgb(255, 255, 255)','Only Home has a transparent header');
    assert.equal(await page.evaluate(()=>document.documentElement.scrollWidth),width);
  };
  const go=async key=>{
    if(!await page.locator('#phone-home').isVisible())await logo.click();
    await tile(key).click();
    await noStrip();
  };
  await noStrip();
  assert.ok(await tile('chat').getAttribute('aria-label'));
  await tile('chat').locator('svg').waitFor();
  assert.equal(await tile('editor').isVisible(),false);
  assert.equal(await tile('requests').locator('.phone-tile-count').textContent(),'1');
  await page.locator('#phone-home').getByRole('button',{name:'Open test list'}).waitFor();
  if(process.env.VP3_PHONE_SCREENSHOTS){
    mkdirSync(process.env.VP3_PHONE_SCREENSHOTS,{recursive:true});
    await page.screenshot({path:process.env.VP3_PHONE_SCREENSHOTS+'/home-'+width+'.png'});
  }
  await tile('chat').dragTo(tile('agent'));
  assert.equal(await first(),'agent','drag reorders without launching Chat');
  assert.equal(await tile('agent').isVisible(),true);
  await page.reload();await page.locator('#phone-home').waitFor();
  assert.equal(await first(),'agent','same phone and pairing retain order');
  await page.locator('#phone-arrange').tap();await tile('agent').tap();await tile('chat').tap();
  assert.equal(await first(),'chat','tap swap also supports touch and keyboard users');
  await page.locator('#phone-arrange').tap();
  if(width===390){
    // Exercise the real local wallpaper picker with synthetic solid colors.
    for(const [tone,base,top] of [['light','#fff','#fff'],['dark','#000','#000'],['split','#000','#fff']]){
      await tile('settings').click();
      await dialog.getByRole('button',{name:'Choose or edit wallpaper'}).click();
      const png=await page.evaluate(([base,top])=>{
        const canvas=document.createElement('canvas'),ctx=canvas.getContext('2d');
        canvas.width=390;canvas.height=844;
        ctx.fillStyle=base;ctx.fillRect(0,0,390,844);
        ctx.fillStyle=top;ctx.fillRect(0,0,390,80);
        return canvas.toDataURL().split(',')[1];
      },[base,top]);
      await dialog.locator('[data-wallpaper-source=files]').setInputFiles({
        name:'private-test.png',mimeType:'image/png',buffer:Buffer.from(png,'base64')
      });
      await dialog.getByText(/Pinch to crop/).waitFor();
      await dialog.getByRole('button',{name:'Use wallpaper'}).click();
      const header=page.locator('.phone-header[data-wall-tone='+(top==='#fff'?'light':'dark')+']');
      await header.waitFor();
      await noStrip();
      const contrast=await page.evaluate(()=>{
        const luminance=channels=>{
          const [r,g,b]=Array.from(channels,c=>c/255<=.04045?c/3294.6:((c/255+.055)/1.055)**2.4);
          return .2126*r+.7152*g+.0722*b;
        };
        const canvas=document.querySelector('.phone-local-wall'),ctx=canvas.getContext('2d');
        return ['.brand','#phone-current-app','#phone-tab-connection svg','#phone-menu-label','#phone-app-dock button svg'].map(selector=>{
          const item=document.querySelector(selector),bounds=item.getBoundingClientRect();
          const bg=luminance(ctx.getImageData(0,(bounds.top+bounds.bottom)*canvas.height/(2*innerHeight),1,1).data);
          const fg=luminance(getComputedStyle(item).color.match(/\d+/g));
          return [selector,(Math.max(bg,fg)+.05)/(Math.min(bg,fg)+.05)];
        });
      });
      for(const [selector,ratio] of contrast)assert.ok(ratio>=4.5,selector+' contrast on '+tone+' wallpaper: '+ratio);
      if(process.env.VP3_PHONE_SCREENSHOTS)await page.screenshot({path:process.env.VP3_PHONE_SCREENSHOTS+'/home-'+tone+'.png'});
      await go('chat');await logo.click();await page.locator('#phone-home').waitFor();
      await header.waitFor();
    }
    assert.doesNotMatch(JSON.stringify(requests),/private-test.png|data:image/);
    console.log('PASS Adaptive Home header on light and dark local wallpapers, opaque in Chat');
  }
  await tile('settings').click();await dialog.getByLabel('Wallpaper').selectOption('Sunset');
  await dialog.getByLabel('Open Chat on launch').check();await done();
  await page.reload();await page.locator('#phone-chat').waitFor();
  assert.equal(await page.locator('#phone-location').getAttribute('data-wallpaper'),'Sunset');
  assert.equal(await page.locator('#phone-chat nav,#phone-dock-help,#phone-footer-guide').count(),0);
  assert.equal(await page.getByRole('button',{name:'Open test list'}).count(),0);
  await page.locator('#phone-chat-input').fill('My unsent draft');
  await page.locator('#phone-chat-settings').click();await dialog.getByLabel('Larger messages').check();await done();
  await logo.click();await page.locator('#phone-home').waitFor();
  await tile('settings').click();await dialog.getByLabel('Open Chat on launch').uncheck();await done();
  await tile('camera').click();
  await page.locator('#phone-camera-settings').click();await dialog.getByLabel('Show framing grid in preview').check();await done();
  assert.equal(await page.locator('#phone-camera-preview').isVisible(),false);
  await page.locator('#phone-camera-close').click();
  assert.ok(!requests.some(q=>['chat_send','camera_prepare','camera_start','start'].includes(q.action)));
  await go('chat');
  assert.equal(await page.locator('#phone-chat-input').inputValue(),'My unsent draft');
  assert.equal(await page.locator('#phone-chat').isVisible(),true);assert.equal(await page.locator('#phone-dock').isVisible(),true);assert.equal(requests.filter(q=>q.action==='location_checkin'||q.action==='information_list').length,0);
  await page.locator('#phone-user-menu summary').click();await page.locator('#phone-user-menu').getByRole('button',{name:'Phone settings',exact:true}).waitFor();await page.locator('#phone-user-menu summary').press('Escape');assert.equal(await page.locator('#phone-user-menu').evaluate(e=>e.open),false);
  await go('requests');await page.getByText('Can you review this?',{exact:true}).waitFor();assert.equal(await page.getByRole('button',{name:'Delete request',exact:true}).count(),0,'holder has no owner delete control');
  await page.locator('#phone-tab-connection').click();
  await noStrip();
  await assert.match(await page.locator('#phone-push-test-state').textContent(),/worker has not run recently.*Last test:.*was opened/,'current blocker and past success remain visible together');
  assert.equal(await page.locator('#phone-connection #phone-checkins').count(),0,'location controls have moved out of settings');
  await go('location');
  await page.locator('#phone-location-controls summary').click();
  await page.getByLabel('Let the Location Specialist learn from this check-in').check();await page.getByRole('button',{name:'Check In Location',exact:true}).click();
  await page.getByText(/Checked in · 1h 1m/).waitFor();assert.equal(requests.filter(q=>q.action==='location_checkin').length,1);
  assert.equal(await page.getByRole('button',{name:'Check Out Location',exact:true}).isEnabled(),true);
  await page.getByRole('button',{name:'Save this location',exact:true}).click();await page.getByLabel('Location name',{exact:true}).fill('Studio');await page.getByRole('button',{name:'Save current location',exact:true}).click();await page.getByText('Saved “Studio” to David’s saved locations.',{exact:true}).waitFor();await page.getByRole('button',{name:'Done',exact:true}).click();
  await page.getByRole('button',{name:'Check Out Location',exact:true}).click();await page.getByText(/Location visit · 1h 1m/).waitFor();assert.equal(await page.getByRole('button',{name:'Check In Location',exact:true}).isVisible(),true);
  device.holder_can_save_places=false;device.holder_place_version++;device.checkins.recent[0].reason='left_area';await page.evaluate(()=>window.dispatchEvent(new Event('online')));await page.getByText(/Automatically checked out after leaving/).waitFor();assert.equal(await page.getByRole('button',{name:'Save this location',exact:true}).isVisible(),false,'revoked saved-location permission removes the action');
  const geometry=await page.evaluate(()=>({width:innerWidth,body:document.documentElement.scrollWidth,bottom:document.getElementById('phone-location').getBoundingClientRect().bottom,height:innerHeight,overflowing:[...document.querySelectorAll('body *')].filter(n=>n.getBoundingClientRect().right>innerWidth+1&&n.getClientRects().length).slice(0,12).map(n=>({id:n.id,cls:String(n.className),right:n.getBoundingClientRect().right,scroll:n.scrollWidth,width:n.clientWidth})),nested:[...document.querySelectorAll('#phone-location-controls *')].filter(n=>['auto','scroll'].includes(getComputedStyle(n).overflowY)&&n.scrollHeight>n.clientHeight+2).map(n=>n.id)}));
  assert.ok(geometry.body<=geometry.width+1,JSON.stringify(geometry));assert.ok(geometry.bottom<=geometry.height+2,JSON.stringify(geometry));assert.deepEqual(geometry.nested,[]);
  if(process.env.VP3_PHONE_SCREENSHOTS){mkdirSync(process.env.VP3_PHONE_SCREENSHOTS,{recursive:true});await page.screenshot({path:process.env.VP3_PHONE_SCREENSHOTS+'/phone-location-checkins-'+width+'.png'});await go('chat');await page.screenshot({path:process.env.VP3_PHONE_SCREENSHOTS+'/phone-chat-'+width+'.png'});}
  if(width===414){
    device.editor_access={enabled:true,revision:1};
    await page.reload();await tile('editor').waitFor();
    for(const key of ['agent','requests','lists','transcriptions','editor','location','connection']){
      if(key==='connection')await page.locator('#phone-tab-connection').click();
      else await go(key);
      await noStrip();
      const dock=page.locator('#phone-app-dock');
      const box=await dock.boundingBox();
      assert.ok(box&&Math.abs(box.y+box.height-896)<2,key+' bottom dock');
      await dock.locator('[aria-haspopup=dialog]').click();await dialog.waitFor();
      assert.equal(await dialog.getAttribute('data-app'),key==='connection'?'home':key);
      await done();
    }
    await logo.click();await tile('settings').click();
    await dialog.getByLabel('Open Chat on launch').check();await done();
    device.id='b'.repeat(32);device.editor_access.enabled=false;
    await page.reload();await page.locator('#phone-home').waitFor();
    assert.equal(await tile('editor').isVisible(),false,'editor grant cannot cross pairings');
    assert.equal(await page.locator('#phone-location').getAttribute('data-wallpaper'),'Lagoon','other pairing has separate preferences');
  }
  assert.deepEqual(errors,[]);await page.close();console.log('PASS Phone shell, Requests, location check-in/checkout, and permission-scoped saved place at '+width+'px');
 }
}finally{await browser.close();}
