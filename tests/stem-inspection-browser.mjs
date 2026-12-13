import assert from 'node:assert/strict';

export async function inspectSong(page){
  const wav=Buffer.alloc(44+62208*4);
  wav.write('RIFF');wav.writeUInt32LE(wav.length-8,4);wav.write('WAVEfmt ',8);wav.writeUInt32LE(16,16);
  wav.writeUInt16LE(1,20);wav.writeUInt16LE(2,22);wav.writeUInt32LE(48000,24);wav.writeUInt32LE(192000,28);
  wav.writeUInt16LE(4,32);wav.writeUInt16LE(16,34);wav.write('data',36);wav.writeUInt32LE(wav.length-44,40);
  for(let i=0;i<62208;i++){
    const x=i>=48000&&i<48050?32767:Math.round((10000+7000*Math.sin(i/1800))*Math.sin(i*Math.PI/24));
    wav.writeInt16LE(x,44+i*4);wav.writeInt16LE(i>=14400&&i<36000?-x:x,46+i*4);
  }
  let unavailable=false,report=null,calls=0;
  const messages=[];
  page.on('request',req=>{if(/stem-listening|openai\.com/.test(req.url()))calls++;});
  await page.route('**/media.php?track=1*',route=>unavailable?route.fulfill({status:404,body:'missing'}):
    route.fulfill({body:wav,headers:{'Content-Length':String(wav.length),'Content-Type':'audio/wav'}}));
  await page.route('**/api/stem-inspection.php',route=>{
    const req=route.request(),body=req.postDataJSON();
    assert.equal(req.method(),'POST');assert.ok(req.headers()['x-vp3-csrf']);
    messages.push(body.action);
    if(body.action==='save')report=body.sources;
    return route.fulfill({json:{ok:true,revision:'fixture',id:'a'.repeat(64),sources:report,skipped:0,
      runs:[{run_id:'a'.repeat(64),created_at:1780000000,media_revision:'fixture',source_count:report?.length,finding_count:22}]}});
  });
  const studio=()=>page.evaluate(()=>window.StonefellowStemStudioV91.getMixState());
  const before=await studio(),trigger=page.locator('.vp3-inspect-open');
  const dialog=page.getByRole('dialog',{name:'Song inspection',exact:true});
  const btn=name=>dialog.getByRole('button',{name,exact:true});
  const scan=()=>btn('Inspect').click();
  const shot=async name=>{
    assert.equal(await dialog.evaluate(d=>d.scrollWidth<=d.clientWidth+1),true);
    if(process.env.STEM_RECOVERY_SCREENSHOT)await page.screenshot({path:process.env.STEM_RECOVERY_SCREENSHOT.replace('.png','-inspect-'+name+'.png')});
  };
  await trigger.click();
  await scan();
  try{await dialog.getByText('20 sources inspected',{exact:true}).waitFor({timeout:25000});}
  catch(e){console.error('Inspection UI',await dialog.innerText());throw e;}
  assert.deepEqual(messages,[],'no save on inspection');
  assert.equal(await dialog.locator('.vi-list button').count(),2);
  assert.equal(await dialog.locator('.vi-pin').count(),0);
  assert.ok(await page.locator('.vp3-inspect-lane .vi-pin').count()>=2);
  await shot('desktop');
  await page.setViewportSize({width:390,height:844});await shot('mobile');
  await dialog.locator('.vi-spectrum summary').click();
  assert.equal(await dialog.locator('.vi-spectrum progress').count(),5);
  await dialog.locator('.vi-tick[title^="Possible clipping"]').click();
  assert.match(await dialog.locator('.vi-focus h3').innerText(),/Possible clipping/);
  await dialog.locator('.vi-list button').filter({hasText:'Mono loss'}).click();
  await dialog.locator('.vi-list button').filter({hasText:'Possible clipping'}).click();
  await btn('Listen here').click();
  await dialog.locator('audio').waitFor({timeout:5000});
  await btn('Save report').click();
  await btn('Saved').waitFor();
  assert.equal(report.length,20);assert.equal(report[0].fullScale,100);
  assert.ok(!/base64|file_path|audio_url|\.php|fixture-/.test(JSON.stringify(report)));
  await btn('Go to timeline').click();
  await dialog.waitFor({state:'hidden'});
  assert.ok(Math.abs((await page.evaluate(()=>window.STONEFELLOW_STUDIO_RUNTIME_V87.getPosition()))-1)<.03);
  await page.locator('.vp3-inspect-lane .vi-pin').first().click();
  await dialog.waitFor({state:'visible'});
  await btn('Clear').click();assert.equal(await page.locator('.vi-pin').count(),0);
  await btn('Saved reports').click();await btn('Open').click();
  await dialog.getByText('20 sources inspected · Saved report').waitFor();
  await dialog.getByLabel('Inspected source').selectOption('1');
  await btn('Go to timeline').click();await dialog.waitFor({state:'hidden'});
  const selected=await page.evaluate(()=>window.StonefellowStemStudioV91.getAgentState().selected_id);
  assert.equal(selected,Number(report[1].key.slice(5)));
  assert.deepEqual(before,await studio(),'finding navigation preserves mix, regions and manual markers');
  await trigger.click();
  unavailable=true;
  await dialog.getByLabel('Audio to inspect').selectOption('master');
  await scan();
  await dialog.getByText(/No readable saved master/).waitFor({timeout:7000});
  assert.equal(await page.locator('.vi-pin').count(),0);
  await btn('Play and inspect mix').click();
  try{await dialog.getByText('1 source inspected',{exact:true}).waitFor({timeout:9500});}
  catch(e){console.error('Live inspection UI',await dialog.innerText());throw e;}
  assert.ok((await dialog.getByLabel('Inspected source').innerText()).includes('Current mix'));
  assert.equal(await page.evaluate(()=>window.STONEFELLOW_STUDIO_RUNTIME_V87.isPlaying()),false);
  await btn('Clear').click();
  await dialog.getByLabel('Audio to inspect').selectOption('stems');
  await scan();await btn('Cancel').click();await dialog.waitFor({state:'hidden'});
  await page.waitForTimeout(200);
  assert.equal(await page.locator('.vi-pin').count(),0);
  assert.deepEqual(messages,['save','list','read']);assert.equal(calls,0,'inspection made no listening or external AI request');
  await page.setViewportSize({width:1440,height:900});
  await page.evaluate(()=>window.STONEFELLOW_STUDIO_RUNTIME_V87.seekTo(0));
  await page.unroute('**/media.php?track=1*');await page.unroute('**/api/stem-inspection.php');
  console.log('STEM_INSPECTION_BROWSER=PASS saved master, 19 real MP3s, live mix, local preview, private report, marker navigation, cancellation, mobile and missing master');
}
