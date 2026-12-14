import assert from 'node:assert/strict';
import {createHash} from 'node:crypto';

export async function revisionChecks({studio,phone,modal,click,btn,original,php,endpoint,f,shot,failures}){
  const query=q=>php('echo db()->query('+JSON.stringify(q)+')->fetchColumn();');
  const idle=()=>studio.waitForFunction(()=>!document.querySelector('.sm-studio>div[inert], .sm-studio [inert]'));
  const step=async label=>{await click(label);await idle();};
  const check=(ids,condition)=>{assert.ok(condition,ids+' did not pass');console.log('REVISION_CHECKS '+ids);};
  const status=async()=>modal.locator('.sm-status').innerText();
  studio.setDefaultTimeout(9000);
  const reply=await studio.evaluate(()=>window.VP3InspectionCommand('Flag the vocal at 0:00.800'));
  const mark=modal.getByLabel('Song time');
  await mark.waitFor();
  check('1.04',reply.includes('draft')&&await mark.inputValue()==='0:00.800'&&query('SELECT COUNT(*) FROM stem_revision_notes')==='0');
  await step('Save note');await btn('Defer').waitFor();
  await step('Defer');await step('Review note');await step('Reopen');await step('Review note');
  await step('Resolve');await step('Review note');await step('Reopen');
  await click('Close');
  await studio.reload();
  await studio.waitForFunction(()=>window.StonefellowStemProjectLoaderV232.isPlaybackReady());
  await studio.evaluate(()=>window.VP3InspectionCommand('Show my mix notes'));
  await btn('Review note').waitFor();
  check('1.03 1.07',await modal.getByText('the vocal',{exact:true}).isVisible()&&await modal.getByText(/0:00.800 · Studio/).isVisible());
  // The 19 stems in this import fixture are copies of the same MP3. Allow headroom for their coherent sum.
  await studio.evaluate(()=>{const api=window.StonefellowStemStudioV91;
    api.applyMixState({...api.getMixState(),masterVolume:.16});
  });
  await step('Phone');await step('Add to revisions');
  check('1.01 2.03',await modal.getByText('Keep the vocal here',{exact:true}).isVisible()&&await btn('Inspect passage').isDisabled());
  await modal.getByText('I checked the location in this arrangement').click();
  const baseline=await original();
  await step('Inspect passage');
  const target=modal.getByLabel('Stem at this passage');
  assert.ok(await target.isVisible(),await status());
  const instrument=await target.inputValue();
  check('2.02 3.01',Number(instrument)>0&&await modal.getByLabel('Start',{exact:true}).isVisible()&&await modal.getByLabel('Level change').isVisible());
  for(const method of ['Solo stem','Without stem','Full mix']){
    await step(method);assert.match(await status(),/restored/);
    assert.deepEqual(await original(),baseline);
  }
  check('2.09',await studio.evaluate(()=>!window.STONEFELLOW_STUDIO_RUNTIME_V87.isPlaying()));
  await step('Play original');await step('Play revision');
  assert.ok(await btn('Apply revision').isEnabled(),await status());
  await modal.getByLabel('Level change').fill('18');
  check('4.03',await btn('Apply revision').isDisabled());
  await step('Keep original');
  check('4.05',query('SELECT COUNT(*) FROM stem_revision_edits')==='0'&&JSON.stringify(await original())===JSON.stringify(baseline));
  await modal.getByText('I checked the location in this arrangement').click();
  await step('Inspect passage');await step('Play original');await step('Play revision');
  assert.ok(await btn('Apply revision').isEnabled(),await status());
  await studio.setViewportSize({width:375,height:812});
  assert.ok(await modal.evaluate(el=>el.scrollWidth<=el.clientWidth+1));
  await btn('Apply revision').evaluate(el=>el.scrollIntoView({block:'end'}));
  await shot(studio,'revision-preview');await studio.setViewportSize({width:1280,height:850});
  // Lose the acknowledgement after the receipt has already committed.
  let lost=false;
  const fault=async route=>{
    if(!lost&&route.request().postDataJSON().action==='revision_commit'){
      const response=await route.fetch();assert.equal(response.status(),200);lost=true;await route.abort();
    }else await route.continue();
  };
  await studio.route('**'+endpoint,fault);
  await step('Apply revision');
  assert.ok(lost,await status());await studio.unroute('**'+endpoint,fault);
  const changed=await original();
  assert.notDeepEqual(changed.stems[instrument].automation,baseline.stems[instrument].automation);
  await step('Retry history save');
  assert.deepEqual(await original(),changed);
  check('4.07 4.09',query('SELECT COUNT(*) FROM stem_revision_edits')==='1'&&query('SELECT COUNT(*) FROM stem_mix_saves')==='1');
  const saved=JSON.parse(query('SELECT mix_json FROM stem_mix_saves'));
  check('4.06',saved.stems[instrument].automation.volume.length===0);
  await step('Undo revision');assert.deepEqual(await original(),baseline);
  await step('Redo revision');assert.deepEqual(await original(),changed);
  check('4.08 5.01',query('SELECT COUNT(*) FROM stem_master_reviews WHERE goal="revision"')==='0');
  await modal.getByText('Ask for a second listen').click();
  const dest=modal.getByLabel('Review on',{exact:true}),consent=modal.getByText(/Share these two passages/);
  await dest.selectOption('a'.repeat(32));await consent.click();await dest.selectOption('b'.repeat(32));
  check('5.02',await btn('Send A/B review').isDisabled());
  await dest.selectOption('a'.repeat(32));await consent.click();await step('Send A/B review');
  assert.match(await status(),/Sent to Studio a/);
  const order=query("SELECT blind_order FROM stem_master_reviews WHERE goal='revision'");
  const rid=query("SELECT review_id FROM stem_master_reviews WHERE goal='revision'");
  const receipt=JSON.parse(query('SELECT details FROM stem_revision_edits'));
  check('5.03 5.05',order.length===2&&Number(query('SELECT SUM(length(pcm)) FROM stem_master_blocks'))===receipt.frames*8&&query('SELECT COUNT(*) FROM stem_master_reviews')==='2');
  await phone.reload();
  await phone.waitForFunction(()=>['unavailable','unsupported'].includes(document.getElementById('phone-install-panel').dataset.workerState));
  await phone.evaluate(()=>window.dispatchEvent(new Event('online')));
  await btn('Compare two versions',phone).waitFor();
  check('5.08',!failures.length&&await btn('Compare two versions',phone).isVisible());
  await click('Compare two versions',phone);
  const send=btn('Send feedback to Studio',phone);
  assert.equal(await btn('Load C',phone).count(),0);
  for(const [i,key] of ['A','B'].entries()){
    await click('Load '+key,phone);
    await phone.getByText('Version '+key+' · Tap Play when ready.',{exact:true}).waitFor();
    await phone.locator('audio').evaluate(el=>el.play());
    await phone.getByText('Listening to '+key+' · '+(i+1)+' of 2 played.',{exact:true}).waitFor();
    if(!i)assert.ok(await phone.getByLabel('My favorite').isDisabled());
  }
  await phone.getByLabel('My favorite').selectOption(String(order.indexOf('1')));
  check('5.06',await send.isEnabled()&&!/Original|Keep the vocal/.test(await phone.locator('body').innerText()));
  await shot(phone,'revision-phone');await send.click();await phone.getByText(/Sent to Studio/).waitFor();
  await step('Refresh result');
  check('6.01 6.02',await modal.getByText('Phone · Revision preferred').isVisible()&&
    query('SELECT learning+kept FROM stem_revision_edits')==='0'&&query("SELECT state FROM stem_revision_notes WHERE review_id IS NOT NULL")==='open'&&
    query("SELECT COUNT(*) FROM stem_revision_links WHERE review_id='"+rid+"'")==='1');
  await step('Keep revision');await step('Learn for this song');
  await btn('Pause learning').waitFor();
  await step('Check revised master');
  assert.equal(await modal.getByLabel('Full recording').inputValue(),'mix');
  check('6.09',await btn('Export').isDisabled()&&await modal.locator('a[download]').count()===0);
  await step('Build production plan');await btn('Export').waitFor();
  await step('Export');await step('Render and check WAV');
  assert.ok(await btn('Approve master').isDisabled());
  await modal.getByText(/I reviewed this master/).click();await step('Approve master');
  const hash=await modal.locator('a[download$=".wav"]').evaluate(async a=>Array.from(new Uint8Array(await (await fetch(a.href)).arrayBuffer())));
  const report=await modal.locator('a[download$=".json"]').evaluate(async a=>await (await fetch(a.href)).json());
  check('6.10',createHash('sha256').update(Buffer.from(hash)).digest('hex')===report.sha256&&
    !JSON.stringify(report).includes('Keep the vocal')&&JSON.stringify(await original())===JSON.stringify(changed));
  await step('Revisions');await modal.getByText('Keep the vocal here',{exact:true}).locator('..').getByRole('button',{name:'Review note'}).click();
  assert.ok(await modal.getByText(/Checkpoint #/).isVisible());
  assert.deepEqual((await studio.evaluate(async id=>(await window.StonefellowStemStudioV91.mixRequest('load',{mix_id:id})).mix.state,
    receipt.checkpoint)).stems[instrument].automation.volume,baseline.stems[instrument].automation.volume);
  await modal.locator('.sr-history').evaluate(el=>el.scrollIntoView({block:'end'}));
  await shot(studio,'revision-outcome');
  await click('Close');await studio.reload();
  await studio.waitForFunction(()=>window.StonefellowStemProjectLoaderV232.isPlaybackReady());
  // Studio can recover the latest mix across reload. Make an actual conflicting change.
  await studio.evaluate(()=>{const api=window.StonefellowStemStudioV91;
    api.applyMixState({...api.getMixState(),masterVolume:.11});
  });
  await studio.evaluate(()=>window.VP3InspectionCommand('Show my mix notes'));
  await modal.getByText('Keep the vocal here',{exact:true}).locator('..').getByRole('button',{name:'Review note'}).click();
  await modal.getByText('Find checkpoint #'+receipt.checkpoint,{exact:true}).click();
  check('4.10',await modal.getByText(/Earlier settings or recording/).isVisible()&&
    await modal.getByText(/Before revision /).isVisible()&&!failures.length);
}
