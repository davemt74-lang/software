import assert from 'node:assert/strict';

export async function checkPickups({page,mobile,open,request,scope,task,check}) {
  const shot={...scope,task_id:task};
  const before=await request('shot_match_read',shot);
  const match=async target=>{
    const plan=await open(target);
    await plan.getByRole('button',{name:'Match this shot'}).first().click();
    const dialog=target.getByRole('dialog',{name:/Match this shot/});
    await dialog.getByRole('button',{name:'Stop camera'}).waitFor();
    return dialog;
  };
  for(const target of [page,mobile]) {
    const dialog=await match(target);
    await target.evaluate(()=>{
      window.pickupTracks=[];
      const Native=window.MediaRecorder;
      window.MediaRecorder=class extends Native {
        constructor(stream,...options){super(stream,...options);window.pickupTracks.push(stream.getTracks());}
      };
    });
    const frame=dialog.locator('.vp3-shot-stage video').first();
    const cameraId=await frame.evaluate(v=>v.srcObject.getVideoTracks()[0].id);
    await dialog.getByRole('button',{name:'Soundcheck'}).click();
    const sound=target.getByRole('dialog',{name:'Soundcheck',exact:true});
    await sound.getByRole('button',{name:'Record five seconds'}).click();
    const use=sound.getByRole('button',{name:'Use this microphone'});
    await sound.locator('audio').waitFor({state:'visible'});
    await use.click();
    await dialog.getByRole('button',{name:'Record pickup'}).click();
    await target.waitForFunction(()=>window.pickupTracks.length===2);
    const raw=await target.evaluate(()=>{
      const [checked,recorded]=window.pickupTracks;
      return {same:checked[0]===recorded.find(t=>t.kind==='audio'),video:recorded.find(t=>t.kind==='video').id,count:recorded.length};
    });
    check(raw.same && raw.video===cameraId && raw.count===2,'pickup recorder receives the Soundcheck mic object and the raw camera track');
    await target.waitForTimeout(1300);
    await dialog.getByRole('button',{name:'Stop pickup',exact:true}).click();
    const preview=dialog.getByLabel('Clean pickup preview');
    await preview.evaluate(async v=>{await v.play();v.pause();});
    await dialog.getByRole('button',{name:'Save pickup to this shot'}).click();
    await dialog.getByText(target===page?'Review pickup 1':'Review pickup 2',{exact:true}).waitFor();
    const current=await request('shot_match_read',shot);
    assert.equal(current.asset_id,before.asset_id);
    assert.equal(current.pending.length,target===page?1:2);
    check(await target.evaluate(()=>window.pickupTracks.flat().every(t=>t.readyState==='ended')),'saving releases the microphone and previous camera stream');
    if(target===mobile){
      await dialog.getByText('Review pickup 2',{exact:true}).click();
      const review=dialog.locator('details[open]');
      for(const label of ['Currently approved take','Saved pickup']){
        await review.getByLabel(label).evaluate(async v=>{await v.play();v.pause();});
      }
      check(await dialog.evaluate(n=>n.scrollWidth<=n.clientWidth+1),'phone comparison fits the viewport and plays both saved videos');
      await review.getByRole('button',{name:'Use pickup as approved take'}).click();
      await target.waitForFunction(()=>document.querySelector('.vp3-shot-match .vp3-shot-stage video:nth-child(2)')?.readyState>=2 && !document.querySelector('.vp3-shot-match details'));
      const selected=await request('shot_match_read',shot);
      check(selected.asset_id!==before.asset_id && selected.original_asset===before.original_asset,'explicit mobile selection changes the approved reference while retaining the original');
    }
    await dialog.getByRole('button',{name:'Close',exact:true}).click();
  }
  const dialog=await match(page);
  const after=await request('shot_match_read',shot);
  assert.equal(await dialog.getByLabel('Approved take reference').getAttribute('src'),new URL(after.media_url,page.url()).href);
  await page.evaluate(()=>{
    const media=navigator.mediaDevices, get=media.getUserMedia.bind(media);
    media.getUserMedia=async constraints=>{
      const s=await get(constraints);
      if(constraints.audio)window.checkedTrack=s.getAudioTracks()[0];
      return s;
    };
  });
  await dialog.getByRole('button',{name:'Soundcheck'}).click();
  const sound=page.getByRole('dialog',{name:'Soundcheck',exact:true});
  await sound.getByRole('button',{name:'Record five seconds'}).click();
  await sound.getByRole('button',{name:'Use this microphone'}).click();
  await page.evaluate(()=>window.checkedTrack.dispatchEvent(new Event('ended')));
  await dialog.getByText('Microphone disconnected. Run Soundcheck again before recording.').waitFor();
  check(await dialog.getByRole('button',{name:'Record pickup'}).isDisabled() && await page.evaluate(()=>window.checkedTrack.readyState==='ended'),'a disconnected checked mic blocks pickup recording until another Soundcheck');
  await dialog.getByRole('button',{name:'Take history'}).click();
  const history=page.getByRole('dialog',{name:'Take history',exact:true});
  const original=history.getByRole('listitem',{name:'Original take'});
  await history.getByRole('listitem',{name:'Pickup 2'}).getByText('Currently approved').waitFor();
  await original.getByRole('button',{name:'Use this take'}).click();
  await original.getByText('Currently approved').waitFor();
  await history.getByRole('button',{name:'Back to shot'}).click();
  await page.waitForFunction(id=>document.querySelector('.vp3-shot-stage [aria-label="Approved take reference"]')?.src.endsWith('id='+id),before.asset_id);
  await dialog.getByRole('button',{name:'Close',exact:true}).click();
  for (const device of [mobile,page]) {
    const shotDialog=await match(device);
    await shotDialog.getByRole('button',{name:'Take history'}).click();
    const historyDialog=device.getByRole('dialog',{name:'Take history',exact:true});
    await historyDialog.getByRole('listitem',{name:'Original take'}).getByText('Currently approved').waitFor();
    const saved=historyDialog.getByRole('listitem',{name:'Pickup 2'});
    assert.match(await saved.locator('time').innerText(),/^Recorded /);
    await saved.getByRole('button',{name:'Play take'}).click();
    await saved.locator('video').evaluate(async v=>{await v.play();v.pause();});
    check(await historyDialog.evaluate(d=>d.scrollWidth<=d.clientWidth+1),'the reopened shot identifies the restored original and plays the superseded pickup within this viewport');
    await historyDialog.getByRole('button',{name:'Back to shot'}).click();
    await shotDialog.getByRole('button',{name:'Close',exact:true}).click();
  }

}
