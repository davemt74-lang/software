import assert from 'node:assert/strict';

export async function testDelegation({ownerPage,holder,button,sql,open,chat,count,chats,before,errors,mainAction}){
  await ownerPage.addInitScript(()=>{
    window.SpeechRecognition=class {
      constructor(){window.testRecognition=this;}
      start(){this.active=true;queueMicrotask(()=>this.onstart?.());}
      stop(){this.active=false;queueMicrotask(()=>this.onend?.());}
      abort(){this.stop();}
    };
    window.emitPhrase=phrase=>{
      const result=[{transcript:phrase,confidence:0.99}];result.isFinal=true;
      window.testRecognition.onresult({resultIndex:0,results:[result]});
    };
  });
  const board=ownerPage.getByRole('dialog',{name:'Phone tasks',exact:true});
  const wait=async text=>board.getByText(text,{exact:true}).first().waitFor();
  const send=async text=>{
    const input=ownerPage.locator('#chatInput');
    await input.fill(text);await input.press('Enter');await board.waitFor();
  };
  const close=()=>button(board,'Close').click();
  const fits=async item=>assert.ok(await item.evaluate(el=>el.scrollWidth<=el.clientWidth+1),'fits at phone width');
  const picker=board.getByRole('checkbox',{name:'Dave',exact:true});
  const form=board.locator('.dispatch-compose');
  const field=name=>form.getByLabel(name,{exact:true});
  const openBoard=async()=>{
    await button(ownerPage,'Chat tools').click();
    await button(ownerPage.locator('#chatToolsPanel'),'Phone tasks').click();
    await button(board,'New assignment').waitFor();
  };
  try{
    await ownerPage.setViewportSize({width:360,height:770});
    await chat();
    await ownerPage.waitForFunction(()=>window.STONEFELLOW_CHAT_CONTINUITY?.phoneCameraScope?.());
    await openBoard();
    await button(board,'New assignment').click();
    assert.equal(await picker.isChecked(),false);
    assert.equal(await field('Repeat').inputValue(),'once');
    await fits(form);await close();
    assert.equal(count('vp3_phone_information_v1'),0);
    await send('Ask Dave to check the refrigerator leak tomorrow at 9 AM, send me a picture and let me know if he needs a plumber.');
    await picker.waitFor();assert.equal(await picker.isChecked(),true);
    assert.match(await field('Send at').inputValue(),/T09:00$/);
    assert.equal(await field('Instructions for selected phones').inputValue(),'Check the refrigerator leak, send me a picture and let me know if he needs a plumber');
    assert.equal(count('vp3_phone_information_v1'),0);
    await field('Repeat').selectOption('weekly');
    await field('Total occurrences').fill('5');
    await button(form,'Review and send').click();await wait('Assignment scheduled.');
    assert.equal(count('agent_memory_items'),before);
    assert.equal(count('vp3_phone_information_v1'),0);
    await board.getByText('Schedules · 1',{exact:true}).click();
    await wait('weekly · 5 remaining');await fits(board);
    const lines=await board.locator('.dispatch-plans article > *').evaluateAll(items=>
      items.map(el=>{const {top,bottom}=el.getBoundingClientRect();return {top,bottom};}));
    assert.equal(lines.length,5);
    assert.ok(lines.every((line,i)=>!i||line.top>lines[i-1].bottom),'separate title, phone, time, repeat and schedule action');
    await button(board,'Stop schedule').click();
    await wait('Schedule stopped. Current assignments are unchanged.');
    await close();
    console.log('PASS direct entry, typed time, editable preview, weekly schedule, stop without an early send');
    await ownerPage.locator('#chatVoiceButton').click();
    await ownerPage.waitForFunction(()=>window.testRecognition?.active,null,{timeout:5000});
    await ownerPage.evaluate(()=>window.emitPhrase('Have Dave check the kitchen every Friday at 9 AM.'));
    await picker.waitFor();
    assert.equal(await ownerPage.evaluate(()=>window.STONEFELLOW_CHAT_CONTINUITY.pendingVoiceSubmit()),false);
    await ownerPage.evaluate(()=>window.VP3ConversationControls.stop());
    assert.ok(await picker.isChecked());assert.equal(await field('Repeat').inputValue(),'weekly');
    assert.equal(new Date(await field('Send at').inputValue()).getDay(),5);
    assert.equal(await field('Instructions for selected phones').inputValue(),'Check the kitchen');
    await close();
    await send('Ask Missing to check the kitchen');
    await picker.waitFor();assert.equal(await picker.isChecked(),false);
    await close();
    assert.equal(count('vp3_phone_information_v1'),0);
    await send('Ask Dave to arrange the repair');
    await field('Private task title').fill('Confidential kitchen budget');
    await field('Instructions for selected phones').fill('Book the repair');
    await button(form,'Review and send').click();
    await wait('Awaiting acceptance');await fits(board);
    assert.equal(count('agent_memory_items'),before+1);
    await close();
    await open();
    const task=holder.locator('[data-exchange-id]').filter({hasText:'Book the repair'}).first();
    await button(task,'Accept request').click();
    await button(task,'Submit for review').waitFor();
    assert.doesNotMatch(await task.innerText(),/Confidential kitchen budget/);
    await send('What is Dave working on?');await wait('In progress');await wait('Dave · 1 open assignments');
    await close();
    await send('Who has the most outstanding work?');await wait('1 open · 0 blocked · 0 overdue');
    await close();
    await send('Give this assignment to Dave.');await wait('Hand off task');
    assert.equal(await board.getByLabel('Instructions for selected phones').inputValue(),'');
    await close();
    console.log('PASS controlled speech, no match, editable immediate task, private title, status questions, handoff preview');
    await openBoard();
    await task.getByText('Report progress or ask a question',{exact:true}).click();
    await task.getByLabel('Progress note or question').fill('Need the gate code');
    await button(task,'Blocked').click();
    await board.getByText('Blocked',{exact:true}).waitFor({timeout:24500});
    await button(board,'Ask for update').click();
    await board.getByLabel('Progress check').fill('Can I help?');
    await fits(board);await close();
    const source=await ownerPage.evaluate(()=>{
      const host=document.createElement('div');
      document.body.append(host);
      const s=window.STONEFELLOW_CHAT_CONTINUITY.phoneCameraScope();
      window.VP3TaskWorkspaceV1.mount({host,scope:{owner:Number(s.owner),agent:s.agent,cid:s.conversation},current:()=>true});
      return true;
    });
    assert.ok(source);
    const saved=ownerPage.locator('[data-task-record]').filter({hasText:'return the XLR cables'}).first();
    await button(saved,'Assign to phone').click();
    assert.equal(await field('Private task title').isEditable(),false);
    assert.equal(await field('Instructions for selected phones').inputValue(),'');
    await picker.check();await field('Instructions for selected phones').fill('Return the audio cables');
    await button(form,'Review and send').click();
    await wait('Awaiting acceptance');
    assert.equal(count('agent_memory_items'),before+1);
    await close();
    console.log('PASS Tasks & Lists button, read-only private title and same task ID');
    assert.equal(count('chat_conversations'),chats);assert.deepEqual(errors,[]);
    console.log('PASS live change from active to blocked, owner action, no extra chats or page errors');
  }catch(error){
    console.error('Phone tasks', (await board.textContent({timeout:400}).catch(()=>''))?.slice(0,530),errors);
    throw error;
  }
}
