import assert from 'node:assert/strict';
import fs from 'node:fs';
import path from 'node:path';
import {execFileSync} from 'node:child_process';

// Real Studio, Web Audio, the inspection endpoint and SQLite. The bootstrap
// supplies a single fixture identity, a CSRF token and a disposable database.
export async function adaptiveChecks(browser,f){
  const dir=path.join(f.root,'adaptive');
  for(const folder of ['api','includes'])fs.mkdirSync(path.join(dir,folder),{recursive:true});
  for(const file of fs.readdirSync('includes').filter(x=>/^stem-.*\.php$/.test(x)))
    fs.copyFileSync('includes/'+file,path.join(dir,'includes',file));
  fs.copyFileSync('api/stem-inspection.php',path.join(dir,'api/stem-inspection.php'));
  fs.writeFileSync(path.join(dir,'includes/bootstrap.php'),`<?php
    function current_user(){return ['id'=>11];}
    function csrf_token(){return 'trial-session';}
    function can_manage_track_production($t,$u){return true;}
    function db(){static $p;return $p??=new PDO('sqlite:'.__DIR__.'/trial.sqlite',null,null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);}
  `);
  const run=code=>execFileSync(process.env.PHP_BINARY||'php',['-r',
    `require ${JSON.stringify(path.join(dir,'includes/bootstrap.php'))};require ${JSON.stringify(path.join(dir,'includes/stem-inspection.php'))};$p=db();`+code],{encoding:'utf8'});
  const id=f.stems[1].id;
  const revision=run(`$p->exec("CREATE TABLE users(id INTEGER PRIMARY KEY,is_active INTEGER);INSERT INTO users VALUES(11,1);
    CREATE TABLE tracks(id INTEGER PRIMARY KEY,workspace_id INTEGER,owner_user_id INTEGER,audio_path TEXT,created_at TEXT,updated_at TEXT);
    INSERT INTO tracks VALUES(1,10,11,'master.wav',NULL,NULL);
    CREATE TABLE artist_workspaces_v181(id INTEGER PRIMARY KEY,artist_user_id INTEGER);INSERT INTO artist_workspaces_v181 VALUES(10,11);
    CREATE TABLE track_projects(id INTEGER PRIMARY KEY,track_id INTEGER,workspace_id INTEGER);INSERT INTO track_projects VALUES(101,1,10);
    CREATE TABLE track_stems(id INTEGER PRIMARY KEY,workspace_id INTEGER,project_id INTEGER,track_id INTEGER,file_path TEXT,
      rpp_fx_summary TEXT,created_at TEXT,updated_at TEXT,is_active INTEGER,rpp_track_guid TEXT,stem_role TEXT);
    INSERT INTO track_stems VALUES(${Number(id)},10,101,1,'source.mp3','',NULL,NULL,1,'','Guitar')");
    stem_soundbase_install($p);echo stem_inspection_context($p,current_user(),1)['revision'];`);
  assert.match(revision,/^[a-f0-9]{64}$/);
  const html=fs.readFileSync(path.join(f.root,'fixture.html'),'utf8')
    .replace('data-revision="fixture"','data-revision="'+revision+'"')
    .replace('data-endpoint="/api/stem-inspection.php"','data-endpoint="/adaptive/api/stem-inspection.php"')
    .replace('"csrf":'+JSON.stringify(f.formData.csrf),'"csrf":"trial-session"');
  fs.writeFileSync(path.join(dir,'studio.html'),html);
  const page=await browser.newPage({viewport:{width:390,height:844}});
  const errors=[],calls=[],outside=[],checks=[];
  page.setDefaultTimeout(12000);
  page.on('pageerror',e=>errors.push(e.message));
  page.on('request',r=>{
    if(r.url().endsWith('/api/stem-inspection.php'))calls.push(r.postDataJSON());
    if(/^https?:/.test(r.url())&&(!r.url().startsWith(f.base+'/')||/stem-listening|astra/i.test(r.url())))outside.push(r.url());
  });
  const check=(title,ok)=>{assert.ok(ok,title);checks.push(title);};
  const dialog=page.getByRole('dialog',{name:'Song inspection',exact:true});
  const preview=page.getByRole('dialog',{name:'Preview correction',exact:true});
  const button=(name,box=preview)=>box.getByRole('button',{name,exact:true});
  const state=()=>page.evaluate(()=>window.StonefellowStemStudioV91.getMixState());
  const fits=box=>box.evaluate(d=>d.scrollWidth<=d.clientWidth+1);
  const shot=async suffix=>{if(process.env.STEM_RECOVERY_SCREENSHOT)await page.screenshot({path:process.env.STEM_RECOVERY_SCREENSHOT.replace('.png','-adaptive-'+suffix+'.png')});};
  const decisions=()=>JSON.parse(run(`echo json_encode(stem_inspection_handle($p,current_user(),1,['action'=>'corrections'])['choices']);`));
  const wav=Buffer.alloc(44+48000*2);
  wav.write('RIFF');wav.writeUInt32LE(wav.length-8,4);wav.write('WAVEfmt ',8);wav.writeUInt32LE(16,16);
  wav.writeUInt16LE(1,20);wav.writeUInt16LE(1,22);wav.writeUInt32LE(48000,24);wav.writeUInt32LE(96000,28);
  wav.writeUInt16LE(2,32);wav.writeUInt16LE(16,34);wav.write('data',36);wav.writeUInt32LE(wav.length-44,40);
  for(let i=0;i<48000;i++)wav.writeInt16LE(i===12000?32767:Math.round(14000*Math.sin(i*Math.PI/24)),44+2*i);
  await page.route('**/media.php?track=1*',r=>r.fulfill({body:wav,contentType:'audio/wav'}));
  try{
    await page.goto(f.base+'/adaptive/studio.html');
    await page.waitForFunction(()=>window.StonefellowStemProjectLoaderV232.isPlaybackReady());
    const before=await state();
    await page.locator('.vp3-inspect-open').click();
    const scan=async key=>{
      await dialog.getByLabel('Audio to inspect').selectOption(key);
      await button('Inspect',dialog).click();
      await dialog.getByText('1 source inspected',{exact:true}).waitFor();
    };
    await scan('master');
    const plan=dialog.locator('.vi-advice');
    await plan.locator('summary').click();
    assert.equal(calls.length,0);
    await button('Dismiss',plan).click();await button('Restore dismissed',plan).click();
    await shot('plan');
    await button('Save & preview',plan).click();
    await preview.waitFor();
    check('First preview offers two real versions without manufacturing a preference',
      !await button('Blind comparison').isVisible()&&await preview.getByLabel('How VP3 uses this choice').inputValue()==='history');
    await preview.getByLabel('Correction strength').fill('56');
    await button('Play A · Original').click();await preview.getByText('Play the other version to compare.').waitFor();
    await button('Play B · Correction').click();await preview.getByText('Choose the version you prefer.').waitFor();
    await preview.getByLabel('How VP3 uses this choice').selectOption('workspace');
    await button('Create WAV copy').click();await button('Discard local copy').click();
    check('An approved adjustment produces distinct personalized settings',decisions()[0].amount===56&&
      await button('Preview improvement',plan).isVisible());
    await button('Preview improvement',plan).click();
    await button('Blind comparison').click();
    check('Blind mode hides strength, labels and readings',
      !await preview.getByLabel('Correction strength').isVisible()&&!/dBFS|Personalized|Standard|Original/.test(await preview.locator('.vi-trio').innerText()));
    check('No pick is possible before all passes finish',await button('Choose A').isDisabled()&&await button('Choose C').isDisabled());
    await page.setViewportSize({width:320,height:640});
    const narrow=await fits(preview)&&await fits(dialog)&&await button('Close').evaluate(el=>{
      const label=document.createRange();label.selectNodeContents(el);
      return label.getClientRects().length===1;
    });
    await page.setViewportSize({width:390,height:844});
    check('The blind dialog fits a phone screen',narrow&&await fits(preview)&&await fits(dialog));
    for(const letter of ['C','A','B']){
      await button('Play '+letter).click();
      await preview.locator('.vi-trio').getByText('Played',{exact:true}).nth(['C','A','B'].indexOf(letter)).waitFor();
    }
    await shot('blind');
    check('Playback order is optional and all three choices unlock',await button('Choose B').isEnabled()&&decisions().length===1);
    await button('Choose B').click();
    check('Reveal identifies all versions without saving the pick',
      (await preview.locator('.vi-trio').innerText()).match(/Original|Standard|Personalized/g)?.length===3&&decisions().length===1);
    await button('Close').click();
    assert.deepEqual(await state(),before);
    await page.setViewportSize({width:1320,height:820});
    await button('Preview improvement',plan).click();
    await button('Compare three versions').click();
    for(const key of ['Personalized','Original','Standard']){
      await button('Play '+key).click();
      await preview.getByText(key==='Standard'?'Choose the version you prefer.':'Play each remaining version.',{exact:true}).waitFor();
    }
    await button('Choose Standard').click();await shot('revealed');
    await preview.getByLabel('How VP3 uses this choice').selectOption('workspace');
    await button('Create WAV copy').click();await button('Discard local copy').click();
    const selected=decisions().find(d=>d.trial);
    check('An explicit standard vote stores three measured versions of one passage',selected?.trial.winner==='standard'&&!selected.trial.blind&&
      selected.before.rms>selected.trial.standard.rms&&selected.trial.standard.rms>selected.trial.personal.rms&&selected.from===0&&selected.to===1000);
    await button('Clear',dialog).click();
    // Compare two different saved versions of the same master before
    // inspecting another source. This must not reopen or apply the old mix.
    wav.writeInt16LE(14000,44+2*12000);
    await scan('master');
    await button('Save report',dialog).click();
    await button('Saved reports',dialog).click();
    await dialog.getByText('Compare revisions',{exact:true}).click();
    await button('Compare reports',dialog).click();
    await dialog.locator('[data-trend="improved"]').first().waitFor();
    assert.match(await dialog.locator('.vi-revision').innerText(),/different file/);
    await shot('revision-deltas');
    await button('Clear',dialog).click();
    await scan('stem-'+id);
    await plan.locator('summary').click();
    const eq=plan.locator('article').filter({hasText:'gentle EQ cut'});
    await button('Save & preview',eq).click();
    await button('Play A · Original').click();await preview.getByText('Play the other version to compare.').waitFor();
    await button('Play B · Correction').click();await preview.getByText('Choose the version you prefer.').waitFor();
    assert.deepEqual(await state(),before);
    await preview.getByLabel('How VP3 uses this choice').selectOption('song');
    await button('Apply correction').click();
    await preview.waitFor({state:'hidden'});
    const changed=await state();
    assert.equal(changed.stems[id].plugins.at(-1).type,'eq5');
    await Promise.all([page.waitForResponse(r=>r.url().endsWith('stem-inspection.php')&&r.request().postDataJSON().action==='correction_undo'),
      page.evaluate(()=>window.StonefellowStemStudioV91.executeAgentCommand({type:'undo'}))]);
    assert.deepEqual(await state(),before);
    check('Live EQ is temporary until approval and native Undo reverses its learning',
      decisions().some(d=>d.issue.startsWith('eq')&&d.status==='undone'&&d.before.rms!==d.after.rms));
    await button('Saved reports',dialog).click();await dialog.getByText('Compare revisions',{exact:true}).click();
    await button('Compare reports',dialog).click();
    await dialog.getByText(/First → second/).waitFor();
    await shot('revisions');
    assert.deepEqual(outside.filter(url=>url!==f.base+'/admin/stem-listening.js'),[],'no listening or off-site request');
    check('Comparisons use private numeric data without external listening',!errors.length&&
      !/file_path|base64|assessment|audio_url/.test(JSON.stringify(calls))&&
      run("echo (int)stem_soundbase_consent($p,11)['enabled'];")==='0');
    assert.equal(checks.length,10);
    console.log('PHASE9_3='+JSON.stringify(checks));
  }catch(e){
    console.error('Adaptive Studio',outside,errors,await page.locator('dialog[open]').allInnerTexts().then(t=>t.map(s=>s.slice(0,1050))),calls.map(c=>c.action));
    throw e;
  }finally{await page.close();fs.rmSync(dir,{recursive:true,force:true});}
}
