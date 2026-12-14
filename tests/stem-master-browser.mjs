import assert from 'node:assert/strict';
import fs from 'node:fs';
import path from 'node:path';
import {execFileSync} from 'node:child_process';
import {createHash} from 'node:crypto';

function sample(hz,amplitude){
  const frames=96000,b=Buffer.alloc(44+frames*4);
  b.write('RIFF');b.writeUInt32LE(b.length-8,4);b.write('WAVEfmt ',8);b.writeUInt32LE(16,16);
  b.writeUInt16LE(1,20);b.writeUInt16LE(2,22);b.writeUInt32LE(48000,24);b.writeUInt32LE(192000,28);
  b.writeUInt16LE(4,32);b.writeUInt16LE(16,34);b.write('data',36);b.writeUInt32LE(b.length-44,40);
  for(let i=0;i<frames;i++)for(let c=0;c<2;c++){
    const x=amplitude*(Math.sin(i*Math.PI*hz/24000)+.18*Math.sin(i*.43+c*.08))*(i%12000<1750?1:.32);
    b.writeInt16LE(Math.round(x),44+4*i+2*c);
  }
  return b;
}

export async function masterChecks(browser,f){
  const dir=path.join(f.root,'private-mix');
  fs.mkdirSync(path.join(dir,'api'),{recursive:true});fs.mkdirSync(path.join(dir,'includes'));
  fs.copyFileSync('api/phone-location-v1.php',path.join(dir,'api/phone-location-v1.php'));
  fs.copyFileSync('api/stem-mastering.php',path.join(dir,'api/stem-mastering.php'));
  for(const name of ['phone-tracking-http-v1','phone-agent-workspace-v1','stem-mastering']){
    fs.writeFileSync(path.join(dir,'includes',name+'.php'),'<?php require_once '+JSON.stringify(path.resolve('includes',name+'.php'))+';');
  }
  const boot=path.join(dir,'includes/bootstrap.php');
  fs.writeFileSync(boot,'<?php define("MIX_DATABASE","sqlite:".__DIR__."/review.sqlite");require '+JSON.stringify(path.resolve('tests/fixtures/stem-master.php'))+';');
  const php=code=>execFileSync(process.env.PHP_BINARY||'php',['-r','require '+JSON.stringify(boot)+';'+code],{encoding:'utf8'}).trim();
  fs.copyFileSync('api/stem-mix.php',path.join(dir,'api/stem-mix.php'));
  fs.copyFileSync('includes/stem-mix-storage.php',path.join(dir,'includes/stem-mix-storage.php'));
  const rev=php('master_seed();db()->exec("ALTER TABLE track_stems ADD COLUMN sort_order INTEGER DEFAULT 0;DELETE FROM track_stems;'+
    f.stems.map(r=>"INSERT INTO track_stems VALUES("+Number(r.id)+",1,10,101,'part.mp3','now','',1,0);").join('')+
    '");echo stem_inspection_context(db(),["id"=>11],1)["revision"];'),source=sample(220,21000),reference=sample(4000,11000);
  const id='a'.repeat(32),endpoint='/private-mix/api/stem-mastering.php';
  for(const asset of ['admin/stem-revision-engine.js','admin/stem-version-engine.js','admin/stem-versions.js','admin/stem-revisions.js','admin/stem-master-studio.js','admin/stem-master-engine.js','admin/stem-master-studio.css','phone-stem-master-v1.js','phone-pwa-v1.js','phone-media-review-v1.css','phone-location-v1.css'])
    fs.copyFileSync(asset,path.join(f.root,asset));
  const html=fs.readFileSync(path.join(f.root,'fixture.html'),'utf8')
    .replace('"trackId":1,','"trackId":1,"canSaveMix":true,"mixEndpoint":"/private-mix/api/stem-mix.php",')
    .replace('data-revision="fixture"','data-revision="'+rev+'"')
    .replace('"csrf":'+JSON.stringify(f.formData.csrf),'"csrf":"studio-form"')
    .replace('</head>','<link rel="stylesheet" href="/admin/stem-master-studio.css"></head>')
    .replace('<script src="/admin/stem-adaptive.js">','<script src="/admin/stem-revision-engine.js"></script><script src="/admin/stem-version-engine.js"></script><script src="/admin/stem-versions.js"></script><script src="/admin/stem-revisions.js"></script><script data-worker="/admin/stem-master-engine.js" data-revision="'+rev+'" data-endpoint="'+endpoint+'" data-master="/media.php?track=1" src="/admin/stem-master-studio.js"></script><script src="/admin/stem-adaptive.js">');
  fs.writeFileSync(path.join(dir,'studio.html'),html);
  // Exercise the same Phone registration path with push unavailable.
  fs.writeFileSync(path.join(dir,'phone-location.php'),'<!doctype html><meta name="viewport" content="width=device-width,initial-scale=1"><link rel="stylesheet" href="/phone-location-v1.css"><link rel="stylesheet" href="/phone-media-review-v1.css"><main id="phone-location"><section hidden id="phone-install-panel"><p id="phone-install-status"></p><span id="phone-install-help"></span><button id="phone-install-button"></button></section><section id="phone-requests" role="tabpanel"><div class="phone-card"><section id="phone-mix-reviews" class="phone-media-review-list" hidden></section></div></section></main><script src="/phone-pwa-v1.js"></script><script src="/phone-stem-master-v1.js"></script><script>window.holder=VP3MixReviews();holder.bind({id:"'+id+'",status:"approved",generation:1},true)</script>');
  const studio=await browser.newPage({viewport:{width:1280,height:850}});
  const ctx=await browser.newContext({viewport:{width:390,height:844},hasTouch:true,serviceWorkers:'block'});
  // Use the real phone cookie restriction. A test cookie at '/' would hide
  // accidental requests to the artist-only endpoint.
  const phonePath='/private-mix/api/phone-location-v1.php';
  await ctx.addCookies([{name:'vp3_phone_device_v1',value:'a'.repeat(43),domain:new URL(f.base).hostname,
    path:phonePath,httpOnly:true,sameSite:'Strict'}]);
  assert.equal((await ctx.cookies(f.base+endpoint)).length,0);
  assert.equal((await ctx.cookies(f.base+phonePath+'?mix_review=1')).length,1);
  const phone=await ctx.newPage(),failures=[],cases=[],sent=[];
  const check=(name,ok)=>{assert.ok(ok,name);cases.push(name);};
  const shot=async(page,suffix)=>{if(process.env.STEM_RECOVERY_SCREENSHOT)await page.screenshot({path:process.env.STEM_RECOVERY_SCREENSHOT.replace('.png','-master-'+suffix+'.png')});};
  for(const page of [studio,phone]){
    page.setDefaultTimeout(15000);page.on('pageerror',e=>failures.push(e.message));
    page.on('request',req=>{
      if(/^https?:/.test(req.url())&&(!req.url().startsWith(f.base+'/')||/astra|api\/stem-listening/.test(req.url())))failures.push(req.url());
      if(req.url().endsWith(endpoint)&&req.headers()['content-type']==='application/octet-stream')sent.push(req.postDataBuffer().length);
    });
    page.on('response',r=>{if((r.url().endsWith(endpoint)||r.url().endsWith(phonePath+'?mix_review=1'))&&r.status()!==200)failures.push('HTTP '+r.status());});
  }
  await studio.route('**/media.php?track=1*',r=>r.fulfill({contentType:'audio/wav',body:source}));
  const modal=studio.getByRole('dialog',{name:'Master and review'});
  const btn=(name,root=modal)=>root.getByRole('button',{name,exact:true});
  const click=(name,root=modal)=>btn(name,root).click();
  const fits=el=>el.evaluate(n=>n.scrollWidth<=n.clientWidth+1);
  const original=()=>studio.evaluate(()=>window.StonefellowStemStudioV91.getMixState());
  try{
    await studio.goto(f.base+'/private-mix/studio.html');
    await studio.waitForFunction(()=>window.StonefellowStemProjectLoaderV232.isPlaybackReady());
    const revisions=async()=> (await import('./stem-revisions-browser.mjs')).revisionChecks({studio,phone,modal,click,btn,original,php,endpoint,f,shot,failures});
    const versions=async()=> (await import('./stem-versions-browser.mjs')).versionChecks({studio,phone,modal,click,btn,original,php,endpoint,f,shot,failures});
    const before=await original();
    await studio.locator('.vp3-inspect-open').click();await click('Master & review',studio);
    await modal.getByLabel('Reference track',{exact:true}).setInputFiles({name:'private.wav',mimeType:'audio/wav',buffer:reference});
    await click('Build production plan');await modal.getByText('Reference comparison',{exact:true}).waitFor();
    check('The artist can plan with a local reference without uploading audio',!sent.length&&await modal.locator('tr').count()===10);
    await modal.locator('.sm-metrics').scrollIntoViewIfNeeded();await shot(studio,'plan');await click('Listen');
    await modal.getByLabel('Version',{exact:true}).selectOption('2');
    await modal.getByLabel('Playback simulation').selectOption('phone');
    await click('Play 8 seconds');await modal.locator('audio').waitFor();
    await studio.waitForFunction(()=>document.querySelector('.sm-studio audio')?.currentTime>0);
    check('Simulated playback uses actual audio and leaves the mix untouched',JSON.stringify(before)===JSON.stringify(await original()));
    await studio.setViewportSize({width:320,height:700});
    await modal.getByLabel('Playback simulation').selectOption('car');
    check('Changing environments releases the player and the controls fit at 320 px',await fits(modal)&&!await modal.locator('audio').count());
    await studio.setViewportSize({width:1280,height:850});
    // A slow refresh must never offer the previous phone list, even to a
    // keyboard or automation client which can reach an inert form.
    const destination=modal.getByLabel('Your approved phone');
    let unblock;
    const held=new Promise(resolve=>{unblock=resolve;});
    await studio.route('**'+endpoint,async route=>{await held;await route.continue();},{times:1});
    const refreshing=studio.waitForRequest(req=>req.url().endsWith(endpoint)&&req.postDataJSON().action==='summary');
    try{
      await click('Phone');await refreshing;
      assert.equal(await destination.count(),0,'A pending grant check cannot expose stale destinations');
    }finally{unblock();}
    await destination.selectOption(id);
    assert.equal(await destination.inputValue(),id);
    check('Sending requires a named phone and separate sharing consent',await btn('Send to phone').isDisabled());
    await modal.getByText(/Share these three/).click();await click('Send to phone');
    await modal.getByText(/Waiting for feedback/).waitFor();
    assert.deepEqual(sent,[384000,384000,384000]);
    await phone.goto(f.base+'/private-mix/phone-location.php');
    await click('Compare three mixes',phone);
    const card=phone.locator('[data-mix-review]');
    check('A paired phone receives a blind review without mix labels or a track title',
      await fits(card)&&!/Balanced|Forward|Open|song.wav/.test(await card.innerText())&&await btn('Send feedback to Studio',phone).isDisabled());
    for(const [i,key] of ['C','A','B'].entries()){
      await click('Load '+key,phone);
      await phone.getByText('Version '+key+' · Tap Play when ready.',{exact:true}).waitFor();
      const player=phone.locator('audio');await player.evaluate(el=>el.play());
      await phone.getByText('Listening to '+key+' · '+(i+1)+' of 3 played.',{exact:true}).waitFor();
      if(!i){
        await player.evaluate(el=>{el.pause();el.currentTime=.8;});
        await phone.getByLabel('Listening note').fill('Keep the vocal here');
        await click('Add note at playhead',phone);
      }
    }
    await phone.getByLabel('My favorite').selectOption('1');
    await phone.setViewportSize({width:320,height:680});
    assert.ok(await fits(card)&&await fits(phone.locator('body')));
    await phone.setViewportSize({width:390,height:844});await shot(phone,'phone');
    await click('Send feedback to Studio',phone);await phone.getByText(/Sent to Studio/).waitFor();
    await click('Refresh reviews');await modal.getByText(/Keep the vocal here/).waitFor();
    check('A real phone response returns the playhead and starts as history only',
      await btn('Learn for this song').isVisible()&&await btn('Go to 0:00.8').isVisible()&&
      php('echo db()->query("SELECT COUNT(*) FROM stem_master_blocks")->fetchColumn();')==='0');
    await click('Learn for this song');await btn('Pause learning').waitFor();
    await click('Plan');await click('Build production plan');await modal.getByText(/1 active master/).waitFor();
    const chosen=Number(php('echo db()->query("SELECT winner FROM stem_master_reviews")->fetchColumn();'));
    check('Approved phone preferences select the next personalized master',
      await modal.getByText(['Open','Balanced','Forward'][chosen]+' · Suggested starting point',{exact:true}).isVisible());
    await click('Export');await click('Render and check WAV');await btn('Approve master').waitFor();
    check('A checked WAV still requires approval before download',await btn('Approve master').isDisabled()&&!await modal.locator('a[download$=".wav"]').count());
    await shot(studio,'export');
    await modal.getByText(/I reviewed this master/).click();await click('Approve master');
    const wav=modal.locator('a[download$=".wav"]');await wav.waitFor();
    const report=await modal.locator('a[download$=".json"]').evaluate(async a=>(await fetch(a.href)).json());
    const [download]=await Promise.all([studio.waitForEvent('download'),wav.click()]);
    const binary=fs.readFileSync(await download.path());
    check('Downloaded master matches the private report digest and duration',
      createHash('sha256').update(binary).digest('hex')===report.sha256&&binary.length===source.length&&!binary.equals(source)&&
      php('echo db()->query("SELECT wav_digest FROM stem_master_reviews WHERE device_id IS NULL")->fetchColumn();')===report.sha256);
    await click('Undo approval');await wav.waitFor({state:'detached'});
    await click('Plan');await click('Remove reference');
    await modal.getByLabel('Full recording').selectOption('mix');await modal.getByLabel('Production goal').selectOption('vocal');
    await click('Build production plan');await modal.getByText(/Suggested starting point/).waitFor();
    assert.deepEqual(await original(),before);
    await click('Close');await click('Close',studio.getByRole('dialog',{name:'Song inspection',exact:true}));
    const reply=await studio.evaluate(()=>window.VP3InspectionCommand('Finish mixing this song. Keep my vocals forward.'));
    await modal.waitFor();
    check('Live capture, Undo and Studio chat preserve the original and leave Astra off',
      reply.includes('production plan')&&await modal.getByLabel('Production goal').inputValue()==='vocal'&&
      php('echo (int)stem_soundbase_consent(db(),11)["enabled"];')==='0'&&!failures.length);
    assert.equal(cases.length,10);
    console.log('PHASE10_5='+JSON.stringify(cases));
    await click('Close');await revisions();await click('Close');await versions();
  }catch(error){
    console.error('Mastering fixture',failures,cases.length,await modal.innerText({timeout:500}).catch(()=>''),await phone.locator('body').innerText({timeout:500}).catch(()=>''));
    await shot(studio,'failure');throw error;
  }finally{await studio.close();await ctx.close();fs.rmSync(dir,{recursive:true,force:true});}
}
