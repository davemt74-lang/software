import {probe} from './stem-origin.mjs';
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
  let unavailable=false,report=null,calls=0,media=wav;
  const messages=[];
  const correctionCalls=[];
  const compare=page.getByRole('dialog',{name:'Preview correction',exact:true});
  const edit=name=>compare.getByRole('button',{name,exact:true});
  const applyAndCheck=async()=>{
    await edit('Apply correction').click();
    try{await compare.waitFor({state:'hidden',timeout:7000});}
    catch(e){console.error('Apply interrupted',await compare.innerText(),correctionCalls.map(c=>c.action));throw e;}
  };
  const playBoth=async()=>{
    try{await edit('Play A · Original').click({timeout:5000});}
    catch(e){console.error('Comparison unavailable',await dialog.innerText());throw e;}
    await compare.getByText('Play the other version to compare.').waitFor({timeout:12000});
    await edit('Play B · Correction').click();
    try{await compare.getByText('Choose the version you prefer.').waitFor({timeout:12000});}
    catch(e){console.error('Comparison interrupted',await compare.innerText());throw e;}
  };

  page.on('request',req=>{if(/stem-listening|openai\.com/.test(req.url()))calls++;});
  await page.route('**/media.php?track=1*',route=>unavailable?route.fulfill({status:404,body:'missing'}):
    route.fulfill({body:media,headers:{'Content-Length':String(media.length),'Content-Type':'audio/wav'}}));
  await page.route('**/api/stem-inspection.php',route=>{
    const req=route.request(),body=req.postDataJSON();
    assert.equal(req.method(),'POST');assert.ok(req.headers()['x-vp3-csrf']);
    if(body.action.startsWith('correction_')){
      correctionCalls.push(body);
      return route.fulfill({json:{ok:true,amount:18,count:1,base:10,reasons:[{choice:'adjust',amount:34,sameSong:false,weight:1}],
        stamp:'b'.repeat(64),decision:'c'.repeat(64)}});
    }
    messages.push(body.action);
    if(body.action==='history'){
      if(body.before){
        assert.deepEqual(body.before,{edits:17});
        return route.fulfill({json:{ok:true,revision:'fixture',gaps:[],before:[],items:[
          {group:'edits',kind:'restore',at:1770000000,keys:[],controls:['Tempo'],position:null}
        ]}});
      }
      assert.deepEqual(Object.keys(body).sort(),['action','revision','track']);
      assert.equal(body.revision,'fixture');
      const entry={group:'reports',kind:'report',run:'a'.repeat(64),current:true,at:1780000010,
        origin:true,snapshot:{source:{kind:'master'},project:{edits:2,credits:1,mixes:1,reviews:0},marked:1,score:980}};
      return route.fulfill({json:{ok:true,revision:'fixture',gaps:[],before:{edits:17},items:[
        {...entry,key:'master',fingerprint:report[0].fingerprint},
        {...entry,key:report[1].key,fingerprint:report[1].fingerprint,snapshot:null},
        {...entry,key:'master',current:false,at:1780000000,fingerprint:'f'.repeat(64),snapshot:null},
        {group:'sources',kind:'take',at:1780000000,key:report[2].key,parent:report[1].key,role:'Vocal'},
        {group:'edits',kind:'agent',at:1780000000,keys:[report[1].key],controls:['Pan'],position:350},
        {group:'listening',kind:'review',key:'mix',at:1780000000,state:'completed',review:11,variant:'A',from:200,to:1500,current:true},
        {group:'credits',kind:'credit',at:1780000000,role:'Guitar',name:'<em>Artist</em>'}
      ]}});
    }
    if(body.action==='save'){
      report=body.sources;
      assert.equal(body.version,report[0].origin?2:1);
    }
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
  const origin=dialog.getByRole('checkbox',{name:'Check AI origin locally'});
  await trigger.click();
  assert.equal(await origin.isChecked(),false);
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
  await btn('Preview correction').click();
  await playBoth();
  await edit('Create WAV copy').click();
  const copy=compare.getByRole('link',{name:'Download WAV copy'});
  await copy.waitFor();
  const header=await copy.evaluate(async link=>{
    const bytes=await (await fetch(link.href)).arrayBuffer(),v=new DataView(bytes);
    return [v.getUint16(20,true),v.getUint32(24,true),v.getUint16(34,true),bytes.byteLength];
  });
  assert.deepEqual(header,[3,48000,32,44+62208*8]);
  assert.deepEqual(correctionCalls,[],'local preview never records a decision');
  await edit('Discard local copy').click();
  await btn('Listen here').click();
  await dialog.locator('audio').waitFor({timeout:5000});
  await btn('Save report').click();
  await btn('Saved').waitFor();
  assert.ok(report.every(s=>!('origin' in s)));
  assert.equal(report.length,20);assert.equal(report[0].fullScale,100);
  await (await import('./stem-report-browser.mjs')).exportChecks(page,btn('Export report'));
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
  await dialog.locator('.vi-tick[title^="Highest peak"]').first().click();
  await btn('Preview correction').click();
  await compare.waitFor({timeout:7000});
  assert.equal(await compare.getByLabel('Listen in').inputValue(),'solo');
  assert.equal(await compare.getByLabel('How VP3 uses this choice').inputValue(),'history');
  await compare.locator('summary').first().click();
  assert.match(await compare.innerText(),/Marker alone · 1.0 dB[\s\S]*With your choices · 1.8 dB[\s\S]*Similar source · Adjusted to 3.4 dB/);
  await compare.locator('summary').first().click();
  await playBoth();
  assert.deepEqual(before,await studio(),'solo A/B is non-destructive');
  await compare.getByLabel('Listen in').selectOption('mix');
  assert.equal(await edit('Apply correction').isDisabled(),true);
  await playBoth();
  assert.deepEqual(before,await studio(),'mix A/B is non-destructive');
  await compare.getByLabel('Correction strength').fill('35');
  assert.equal(await edit('Apply correction').isDisabled(),true);
  await edit('Play B · Correction').click();
  await compare.getByText('Choose the version you prefer.').waitFor({timeout:12000});
  await compare.getByLabel('How VP3 uses this choice').selectOption('song');
  await applyAndCheck();
  const changed=await studio(),id=report[1].key.slice(5);
  assert.notDeepEqual(changed.stems[id].automation.volume,before.stems[id].automation.volume);
  const native=type=>page.evaluate(type=>window.StonefellowStemStudioV91.executeAgentCommand({type}),type);
  await native('undo');assert.deepEqual(await studio(),before);
  await native('redo');assert.deepEqual(await studio(),changed);
  await native('undo');await page.waitForTimeout(300);
  assert.deepEqual(correctionCalls.map(x=>x.action),['correction_proposal','correction_proposal','correction_review','correction_undo','correction_redo','correction_undo']);
  assert.equal(correctionCalls[2].choice,'adjust');assert.equal(correctionCalls[2].scope,'song');
  assert.ok(correctionCalls[2].before.rms<0&&!/base64|file_path|audio_url|fixture-/.test(JSON.stringify(correctionCalls)));
  console.log('STEM_CORRECTION_BROWSER=PASS local WAV, solo and mix A/B, adjustment, undo, redo and decision links');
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
  await origin.check();
  await btn('Play and inspect mix').click();
  try{await dialog.getByText('1 source inspected',{exact:true}).waitFor({timeout:9500});}
  catch(e){console.error('Live inspection UI',await dialog.innerText());throw e;}
  assert.ok((await dialog.getByLabel('Inspected source').innerText()).includes('Current mix'));
  assert.equal(await page.evaluate(()=>window.STONEFELLOW_STUDIO_RUNTIME_V87.isPlaying()),false);
  await dialog.getByText('At least 10 seconds of audio are needed.').waitFor({timeout:4000});
  assert.equal(await origin.isChecked(),false);
  // This summed fixture reaches full scale. The inspector uses clipping regions
  // instead of adding a duplicate highest-peak reference in that case.
  await dialog.locator('.vi-list button').filter({hasText:'Possible clipping'}).first().click({timeout:5000});
  assert.match(await page.evaluate(()=>window.VP3InspectionCommand('explain this marker')),/Possible clipping/);
  await page.evaluate(()=>window.VP3InspectionCommand('preview this marker'));
  await playBoth();
  await applyAndCheck();
  const mixed=await studio();
  assert.ok(Object.keys(mixed.stems).filter(k=>mixed.stems[k].automation.volume.length).length>1);
  await native('undo');assert.deepEqual(await studio(),before);
  console.log('STEM_CORRECTION_MIX=PASS marker command, measured master A/B and one native undo');
  if(await btn('Clear').isVisible())await btn('Clear').click();

  // Test local inference, interactive findings and saved evidence with identical
  // metadata to the previous recording. Only the PCM has changed.
  unavailable=false;
  const impulse=probe(.12),noise=probe(0);
  media=Buffer.alloc(44+48000*30*4);
  wav.copy(media,0,0,44);media.writeUInt32LE(media.length-8,4);media.writeUInt32LE(media.length-44,40);
  for(let i=0;i<48000*30;i++){
    const value=Math.round((i<impulse.length?impulse[i]:noise[i-impulse.length])*32768);
    media.writeInt16LE(value,44+i*4);media.writeInt16LE(value,46+i*4);
  }
  await dialog.getByLabel('Audio to inspect').selectOption('all');
  await origin.check();
  await scan();
  await dialog.getByText('Pattern to review',{exact:true}).waitFor({timeout:15000});
  assert.equal(await origin.isChecked(),false);
  assert.equal(await dialog.locator('.vi-tick.origin').count(),1);
  assert.equal(await page.locator('.vi-pin.origin').count(),1);
  assert.deepEqual(messages,['save','list','read']);
  await shot('origin');
  await dialog.locator('.vi-wave .vi-tick').first().click();
  assert.match(await dialog.locator('.vi-focus h3').innerText(),/Highest peak/);
  await dialog.locator('.vi-passages .vi-tick.origin').click();
  assert.match(await dialog.locator('.vi-focus h3').innerText(),/AI pattern/);
  await dialog.getByLabel('Inspected source').selectOption('1');
  await dialog.getByText(/Limited confidence on isolated stems/).waitFor();
  assert.equal(await page.locator('.vi-pin.origin').count(),0);
  await btn('Next source to review').click();
  await btn('Review passage').click();
  assert.match(await dialog.locator('.vi-focus h3').innerText(),/0:00.000 – 0:15.000/);
  await btn('Save report').click();await btn('Saved').waitFor();
  assert.equal(report[0].origin.sections.length,2);
  assert.equal(report.length,20);
  assert.ok(report.slice(1).every(s=>s.origin.reason==='short'&&s.origin.score===null));
  assert.deepEqual(Object.keys(report[0].origin).sort(),['model','reason','score','sections']);
  assert.ok(!report[0].events.some(e=>e.code==='origin'));
  await btn('Go to timeline').click();
  await page.locator('.vi-pin.origin').click();
  await dialog.getByText('Pattern to review',{exact:true}).waitFor();
  await btn('Clear').click();
  await btn('Saved reports').click();await btn('Open').click();
  await dialog.getByText('Pattern to review',{exact:true}).waitFor();
  await btn('Production history').click();
  const production=dialog.locator('.vi-production');
  await production.waitFor();
  await btn('Load earlier records').click();
  await production.getByText('Tempo',{exact:true}).waitFor();
  assert.equal(await btn('Load earlier records').isVisible(),false);
  await shot('history');
  const source=production.getByLabel('History source'),type=production.getByLabel('History type');
  assert.equal(await production.locator('em').count(),0);
  await source.selectOption('master');
  assert.equal(await btn('Open findings').count(),1,'earlier revision excluded');
  await production.getByText('File evidence at save').first().click();
  await production.getByText('Project at save · 1 credit · 2 editor entries · 1 mix · 0 completed reviews',{exact:true}).waitFor();
  await btn('Compare file').first().click();
  await production.getByText(/Loaded file matches/).waitFor();
  await btn('Compare file').last().click();
  await production.getByText(/Loaded file differs/).waitFor();
  const original=media;media=wav;
  await btn('Open findings').click();
  await dialog.getByText(/Loaded file differs from this report/).waitFor();
  media=original;
  await source.selectOption('');
  await type.selectOption('listening');
  await production.getByText(/0:00.200 – 0:01.500/).waitFor();
  await type.selectOption('sources');
  await production.getByRole('button',{name:/View parent/}).click();
  assert.equal(await source.inputValue(),report[1].key);
  assert.match(await production.innerText(),/Pan/);
  await btn('Open findings').click();
  await production.waitFor({state:'hidden'});
  assert.equal(await dialog.getByLabel('Inspected source').inputValue(),'1');
  await btn('Production history').click();
  await btn('Back to inspection').click();
  await btn('Next source to review').click();
  assert.equal(await origin.isChecked(),false);
  await btn('Listen here').click();
  await dialog.locator('audio').waitFor();
  await btn('Clear').click();
  await dialog.getByLabel('Audio to inspect').selectOption('stems');
  await origin.check();await scan();await btn('Cancel').click();await dialog.waitFor({state:'hidden'});
  await page.waitForTimeout(200);
  assert.equal(await page.locator('.vi-pin').count(),0);
  assert.deepEqual(messages,['save','list','read','save','list','read','history','history','read','read','history']);
  assert.equal(calls,0,'inspection made no listening or external AI request');
  console.log('STEM_PRODUCTION_HISTORY_BROWSER=PASS mobile filters, take links, file match and mismatch, stale reports, exact source, privacy');
  await page.setViewportSize({width:1440,height:900});
  await page.evaluate(()=>window.STONEFELLOW_STUDIO_RUNTIME_V87.seekTo(0));
  await page.unroute('**/media.php?track=1*');await page.unroute('**/api/stem-inspection.php');
  console.log('STEM_INSPECTION_BROWSER=PASS opt-in local AI origin, passage pins, saved master, 19 real MP3s, live mix, local preview, private report, marker navigation, cancellation, mobile and missing master');
}
