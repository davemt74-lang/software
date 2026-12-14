import assert from 'node:assert/strict';
import {createHash} from 'node:crypto';

export async function versionChecks({studio,phone,modal,click,btn,original,php,endpoint,f,shot,failures}){
  const q=sql=>php('echo db()->query('+JSON.stringify(sql)+')->fetchColumn();');
  const check=(ids,b)=>{assert.ok(b,ids);console.log('VERSION_CHECKS '+ids);};
  const idle=()=>studio.waitForFunction(()=>!document.querySelector('.sm-studio [inert]'));
  const step=async label=>{await click(label);await idle();};
  const ask=async text=>{const r=await studio.evaluate(m=>window.VP3InspectionCommand(m),text);await modal.waitFor();await idle();return r;};
  const reload=async()=>{await click('Close');await studio.reload();await studio.waitForFunction(()=>window.StonefellowStemProjectLoaderV232.isPlaybackReady());};
  const open=async()=>{await ask('Show mix versions');await step('Open version');};
  const status=()=>modal.locator('.sm-status').innerText();
  const fit=()=>modal.evaluate(el=>el.scrollWidth<=el.clientWidth+1);
  studio.setDefaultTimeout(12000);
  php(`db()->exec("UPDATE stem_revision_notes SET state='deferred'");`);
  // Headroom for the fixture's 19 coherent imports.
  await studio.evaluate(()=>{const api=window.StonefellowStemStudioV91;api.applyMixState({...api.getMixState(),masterVolume:.12});});
  const baseline=await original();
  const rollback=await studio.evaluate(()=>{
    const api=window.STONEFELLOW_STUDIO_RUNTIME_V87,read=()=>JSON.stringify(window.StonefellowStemStudioV91.getMixState());
    const before=read(),id=Number(Object.keys(JSON.parse(before).stems)[0]),token='version:rollback-test';
    const lane={id,parameter:'volume',points:[{t:0,v:.4},{t:.25,v:.8}]};
    let rejected=false;
    try{api.inspectionEdit([lane,{...lane,parameter:'pan',points:[{t:0,v:2}]}],0,token);}catch{rejected=true;}
    if(!rejected||read()!==before)return false;
    api.inspectionEdit([lane],0,token);
    return read()!==before&&api.revisionHistory(token,'discard')&&read()===before&&!api.revisionHistory(token,'redo');
  });
  check('5.08',rollback);
  assert.deepEqual(await original(),baseline);
  for(const text of ['Flag the quiet word at 0:00.200','Flag the second phrase at 0:00.920','Flag the outro at 0:01.150']){
    await ask(text);await step('Save note');await btn('Defer').waitFor();await click('Close');
  }
  const response=await ask('Prepare Mix 2 from my open notes. Let me hear the changes first.');
  const cards=modal.locator('.mv-note');
  check('1.01 1.02',response.includes('private mix')&&await cards.count()===3&&q('SELECT COUNT(*) FROM stem_mix_versions')==='0');
  const openCard=async i=>{const card=cards.nth(i);if(!await card.evaluate(d=>d.open))await card.locator('summary').first().click();return card;};
  await (await openCard(2)).getByText('Include this change').click();
  for(const [i,a,b] of [[0,'0:00.040','0:00.500'],[1,'0:00.740','0:01.200']]){
    const card=await openCard(i);
    await card.getByLabel('Start',{exact:true}).fill(a);await card.getByLabel('End',{exact:true}).fill(b);
    await card.getByRole('button',{name:'Use this range'}).click();
  }
  await step('Prepare suggestions');
  for(const i of [1,0]){
    const menu=(await openCard(i)).getByLabel('Suggested change');
    assert.equal(await menu.inputValue(),'');
    await menu.selectOption('0');
  }
  const part=await openCard(0);
  assert.ok(await part.getByLabel('Suggested change').isVisible(),await status());
  await part.getByText('Add another move').click();
  const sid=await part.getByLabel('Another stem').inputValue();
  await part.getByLabel('Another control').selectOption('pan');
  await part.getByRole('button',{name:'Add move'}).click();
  check('2.02',await part.getByText(/% pan/).isVisible()&&await part.getByText(/dB$/).first().isVisible());
  await step('Save draft');assert.match(await status(),/Draft saved/);
  await reload();await open();
  check('1.09',await cards.count()===3&&await cards.first().evaluate(d=>d.open)&&
    (await cards.last().innerText()).includes('Skipped')&&await modal.getByText(/% pan/).first().isVisible());
  await studio.setViewportSize({width:375,height:812});
  await shot(studio,'mix-draft');
  await step('Play changes');
  assert.ok(await btn('Save mix version').isVisible(),await status());
  check('3.01 3.03',await modal.getByLabel('Compare passage').locator('option').count()===2&&
    await modal.getByLabel('Compare passage').inputValue()==='0');
  await step('Original');await step('Mix 2');
  check('3.04',await btn('Mix 2').getAttribute('aria-pressed')==='true');
  await modal.getByText('Match levels for replay only').click();await step('Stop replay');
  assert.deepEqual(await original(),baseline);
  check('3.05 3.09 3.10',await fit()&&!await studio.evaluate(()=>window.STONEFELLOW_STUDIO_RUNTIME_V87.isPlaying()));
  const level=(await openCard(0)).getByRole('slider').first();
  await level.press('ArrowRight');
  check('3.07',!await btn('Save mix version').count());
  await (await openCard(1)).getByText('Include this change').click();
  await step('Play changes');
  check('3.06',await modal.getByLabel('Compare passage').locator('option').count()===1);
  await (await openCard(1)).getByText('Include this change').click();
  await step('Play changes');
  assert.equal(await modal.getByLabel('Compare passage').locator('option').count(),2);
  await step('Save mix version');
  assert.ok(await btn('Revise a copy').isVisible(),await status());
  check('5.01 5.07',q('SELECT COUNT(*) FROM stem_mix_versions WHERE sealed IS NOT NULL')==='1'&&
    JSON.stringify(await original())===JSON.stringify(baseline));
  await reload();await open();
  check('5.02 5.06',await btn('Play changes').isVisible()&&await btn('Apply mix version').count()===0);
  await step('Play changes');await step('Check whole song');
  assert.ok(await modal.locator('.mv-report').isVisible(),await status());
  check('6.01 6.02 6.04',await modal.locator('.mv-report tr').count()===7&&
    (await modal.locator('.mv-report').innerText()).includes('Master EQ')&&await fit());
  await shot(studio,'mix-comparison');
  await modal.getByText('Request phone review').click();
  const dest=modal.getByLabel('Send to phone'),agree=modal.getByText('Share the selected comparisons with this phone');
  await dest.selectOption('a'.repeat(32));await agree.click();await dest.selectOption('b'.repeat(32));
  assert.ok(await btn('Send passages').isDisabled());
  await dest.selectOption('a'.repeat(32));await agree.click();
  await modal.getByText(/Passage 2 ·/).click();
  check('4.01',await btn('Send passages').isDisabled());
  await modal.getByText(/Passage 2 ·/).click();await agree.click();await step('Send passages');
  assert.match(await status(),/Sent to Studio a/);
  const id=q("SELECT review_id FROM stem_master_reviews WHERE goal='passages'");
  check('4.02',Number(q("SELECT SUM(length(pcm)) FROM stem_master_blocks WHERE review_id='"+id+"'"))===1296*48*8);
  await phone.goto(f.base+'/private-mix/phone-location.php');
  await click('Compare passages',phone);
  assert.ok(await phone.getByText('Passage 1 of 2').isVisible());
  for(const key of ['A','B']){
    await click('Load '+key,phone);
    await phone.getByText('Version '+key+' · Tap Play when ready.',{exact:true}).waitFor();
    await phone.locator('audio').evaluate(a=>a.play());
    await phone.getByText(new RegExp('Listening to '+key)).waitFor();
    if(key==='A')assert.ok(await phone.getByLabel('My favorite').isDisabled());
  }
  const order=q('SELECT blind_order FROM stem_mix_passages WHERE ordinal=0');
  await phone.getByLabel('My favorite').selectOption(String(order.indexOf('1')));
  check('4.05 4.06',await btn('Save choice',phone).isEnabled()&&!/Mix 2|Original|quiet word/.test(await phone.locator('body').innerText()));
  await shot(phone,'mix-phone');await click('Save choice',phone);
  await phone.getByText('Passage 2 of 2').waitFor();
  await phone.reload();await click('Compare passages',phone);
  check('4.08',await phone.getByText('Passage 2 of 2').isVisible()&&q('SELECT COUNT(*) FROM stem_master_blocks')==='2');
  await click('Leave unanswered',phone);await phone.getByText(/Review complete/).waitFor();
  await step('Refresh feedback');
  check('4.07 4.10',await modal.getByText(/Revision preferred/).isVisible()&&await modal.getByText(/Unanswered/).isVisible()&&
    q('SELECT COUNT(*) FROM stem_master_blocks')==='0');
  await studio.setViewportSize({width:1280,height:850});
  await step('Play changes');await modal.getByText('I reviewed this combination and want to apply it.').click();
  let lost=false;
  const fault=async route=>{
    if(!lost&&route.request().postDataJSON().action==='version_apply'){
      const result=await route.fetch();assert.equal(result.status(),200);lost=true;await route.abort();
    }else await route.continue();
  };
  await studio.route('**'+endpoint,fault);await step('Apply mix version');await studio.unroute('**'+endpoint,fault);
  assert.ok(lost,await status());
  const changed=await original();
  const automation=changed.stems[sid].automation;
  assert.ok(automation.pan.length&&automation.volume.length);
  check('2.04 5.08',await btn('Retry mix history').isVisible());
  await step('Retry mix history');assert.deepEqual(await original(),changed);
  check('5.09',q('SELECT COUNT(*) FROM stem_mix_versions WHERE receipt IS NOT NULL')==='1'&&await btn('Undo mix version').isVisible());
  check('6.05 6.06',await btn('Learn this move').count()===0&&q("SELECT COUNT(*) FROM stem_revision_notes WHERE state='open'")==='3'&&
    q("SELECT COUNT(*) FROM stem_revision_edits WHERE details LIKE '%mixVersion%' AND learning=1")==='0');
  await step('Undo mix version');assert.deepEqual(await original(),baseline);
  await step('Redo mix version');assert.deepEqual(await original(),changed);
  check('5.10',await btn('Undo mix version').isVisible());
  await btn('Undo mix version').evaluate(el=>el.scrollIntoView({block:'end'}));await shot(studio,'mix-outcome');
  await step('Check new master');
  assert.ok(await btn('Export').isDisabled());
  await step('Build production plan');await step('Export');await step('Render and check WAV');
  assert.ok(await btn('Approve master').isDisabled());await modal.getByText(/I reviewed this master/).click();await step('Approve master');
  const bytes=await modal.locator('a[download$=".wav"]').evaluate(async a=>Array.from(new Uint8Array(await (await fetch(a.href)).arrayBuffer())));
  const report=await modal.locator('a[download$=".json"]').evaluate(async a=>await (await fetch(a.href)).json());
  check('6.09 6.10',createHash('sha256').update(Buffer.from(bytes)).digest('hex')===report.sha256&&
    !JSON.stringify(report).includes('quiet word')&&!failures.length&&JSON.stringify(await original())===JSON.stringify(changed));
  await click('Close');console.log('STEM_VERSIONS_BROWSER=PASS');
}
