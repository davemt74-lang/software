import assert from 'node:assert/strict';

export async function checkDeskRefresh({browser,origin,owner,call,check,id,sql}) {
  const [first,second]=[id(),id()];
  for (const [pid,title] of [[first,'Refresh board A'],[second,'Refresh board B']]) {
    const res=await fetch(origin+'/api/productions-v1.php',{method:'POST',headers:{'Content-Type':'application/json',Cookie:'PHPSESSID='+owner.session,'X-VP3-Working-Attention':owner.binding},body:JSON.stringify({action:'production_save',csrf_token:owner.csrf,id:pid,expected_revision:0,operation_id:id(),title,brief:'',project_id:0})});
    assert.equal(res.status,200);
  }
  for(const title of ['Interview','Credits'])assert.equal((await call(owner,'series_create',{production_id:first,id:id(),title,note:'',shared:true,folder_id:null,operation_id:id()})).status,200);
  for(const width of [1440,390]){
    const context=await browser.newContext({viewport:{width,height:900}});
    try {
      await context.addCookies([{name:'PHPSESSID',value:owner.session,url:origin}]);
      await context.addInitScript(()=>{const schedule=window.setInterval;window.setInterval=(fn,ms,...args)=>{
        if(ms===15000&&String(fn).includes('if_snapshot')){window.checkDeskPoll=fn;return 0;}return schedule(fn,ms,...args);
      };});
      const page=await context.newPage();await page.goto(origin+'/production-desk.php?production='+first);
      await page.locator('.desk-card').nth(1).waitFor();
      await page.getByText('Production activity',{exact:true}).click();
      const search=page.getByRole('searchbox',{name:'Find on this desk'});await search.fill('Interview');
      await page.evaluate(()=>window.checkDeskPoll());await page.evaluate(()=>window.checkDeskPoll());
      assert.equal(await page.locator('.desk-card').count(),1);
      check(await search.evaluate(e=>e.value==='Interview'&&e===document.activeElement&&document.querySelector('#desk-bottom details:last-child').open),'two polls preserve filter, focus and activity at '+width+' px');
      assert.equal((await call(owner,'series_create',{production_id:first,id:id(),title:'Changed '+width,note:'',shared:true,folder_id:null,operation_id:id()})).status,200);
      await page.evaluate(()=>window.checkDeskPoll());
      check(await search.evaluate(e=>e.value==='Interview'&&e===document.activeElement&&document.querySelector('#desk-bottom details:last-child').open),'a changed projection preserves the active controls at '+width+' px');
      if(width!==1440){
        const mediaId=id();
        assert.equal((await call(owner,'node_add',{production_id:first,id:mediaId,kind:'media',source_id:'1',title:'',note:'',shared:true,folder_id:null,operation_id:id()})).status,200);
        await search.fill('');await page.evaluate(()=>window.checkDeskPoll());
        const card=page.locator('[data-node-id="'+mediaId+'"]');
        await card.getByRole('button',{name:'Open',exact:true}).click();
        await page.locator('#desk-dialog-body img').waitFor();
        sql("$p->exec(\"UPDATE user_media_assets SET file_path='private/user-media/1/withdrawn.png' WHERE id=1\");");
        try{
          await page.evaluate(()=>window.checkDeskPoll());
          check(!await page.locator('#desk-dialog').evaluate(n=>n.open)&&await card.getByText('Source unavailable',{exact:true}).count()>0,
            'an unchanged desk with a withdrawn native media source immediately clears the open preview');
        }finally{sql("$p->exec(\"UPDATE user_media_assets SET file_path='private/user-media/1/photo.png' WHERE id=1\");");}
        continue;
      }
      for(const destination of ['B','Home']){
        let release,held;
        const waiting=new Promise(r=>held=r),gate=new Promise(r=>release=r);
        const route=async req=>{
          const body=req.request().postDataJSON();
          if(body.action==='read'&&body.if_snapshot){const result=await req.fetch();held();await gate;await req.fulfill({response:result});}else await req.continue();
        };
        // A saved change forces a real card response rather than a no-change result.
        await call(owner,'series_create',{production_id:first,id:id(),title:'Late '+destination,note:'',shared:true,folder_id:null,operation_id:id()});
        await page.route('**/api/production-desk-v1.php',route);
        const inFlight=page.evaluate(()=>window.checkDeskPoll());
        await Promise.race([waiting,new Promise((_,reject)=>{const t=setTimeout(()=>reject(Error('Conditional desk read was never intercepted')),9000);t.unref();})]);
        try {
          await page.getByRole('button',{name:'Production Home',exact:true}).click();
          await page.getByRole('heading',{name:'Production Home',exact:true}).waitFor();
          if(destination==='B'){
            await page.locator('.desk-production').filter({hasText:'Refresh board B'}).getByRole('button',{name:'Open desk'}).click();
            await page.getByRole('heading',{name:'Refresh board B',exact:true}).waitFor();
          }
        }finally{release();}
        await inFlight;await page.unroute('**/api/production-desk-v1.php',route);
        const isHome=destination==='Home';
        check((await page.locator('#desk-title').textContent())===(isHome?'Production Home':'Refresh board B')&&new URL(page.url()).searchParams.get('production')===(isHome?null:second)&&await page.locator('.desk-card').count()===0,'a delayed card response cannot replace '+destination);
        if(!isHome){await page.goto(origin+'/production-desk.php?production='+first);await page.locator('.desk-card').first().waitFor();}
      }
    }finally{await context.close();}
  }
}
