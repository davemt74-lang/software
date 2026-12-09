import assert from 'node:assert/strict';
import {execFileSync,spawn} from 'node:child_process';
import {mkdtempSync,rmSync} from 'node:fs';
import {tmpdir} from 'node:os';
import path from 'node:path';
import {fileURLToPath} from 'node:url';
import {setTimeout as delay} from 'node:timers/promises';
import {chromium,webkit} from 'playwright';
import {localPort,preparePhoneSite} from './fixtures/phone-site-v1.mjs';

const repo=fileURLToPath(new URL('..',import.meta.url));
const temp=mkdtempSync(path.join(tmpdir(),'card-qr-'));
const site=path.join(temp,'site'),sessions=path.join(temp,'sessions');
const php=process.env.VP3_PHP_BINARY||'php';
let browser,server,logs='';
try {
  const [owner]=preparePhoneSite(repo,site,sessions,php);
  for(const fixture of ['phone-agent-paired-http-v1.php','companion-tools-schema.php']){
    execFileSync(php,['-d','session.save_path='+sessions,path.join(repo,'tests/fixtures',fixture),site]);
  }
  const port=await localPort(),baseURL='http://127.0.0.1:'+port;
  server=spawn(php,['-d','session.save_path='+sessions,'-d','display_errors=0','-S','127.0.0.1:'+port,'-t',site]);
  server.stderr.on('data',b=>logs=(logs+b).slice(-12000));
  for(let i=0;i<60;i++){try{if((await fetch(baseURL+'/health.txt')).ok)break;}catch{}await delay(80);}
  const engine=process.env.QR_BROWSER||'chromium';
  browser=await ({chromium,webkit}[engine]).launch({headless:true,
    executablePath:engine==='chromium'?process.env.PLAYWRIGHT_CHROMIUM_EXECUTABLE_PATH:undefined});
  const context=await browser.newContext({baseURL,viewport:{width:390,height:844},isMobile:true,hasTouch:true});
  await context.addCookies([{name:'PHPSESSID',value:owner.session,url:baseURL}]);
  const page=await context.newPage();
  const errors=[],requests=[];
  page.on('pageerror',e=>errors.push(e.message));
  page.on('request',r=>requests.push(r.url()));
  await page.goto('/companion-tools.php?mode=scan');
  const button=name=>page.getByRole('button',{name,exact:true});
  const value=field=>page.locator('#'+field).inputValue();
  async function photo(type){
    await page.locator('#upload').setInputFiles(path.join(repo,'tests/fixtures/card-qr',type+'.png'));
    await button('Use full photo').click();
    await button('Preview corrected card').click();
  }
  async function save(label){
    await button('Review contact').click();
    const result=page.waitForResponse(r=>r.request().postData()?.includes('"action":"card_save"'));
    await button(label).click();
    const payload=await (await result).json();
    assert.equal(payload.ok,true);
    await page.getByRole('link',{name:'Open contact'}).waitFor();
    return payload.contact_id;
  }
  // Use QR without an OCR request, even when the server's OCR provider is unavailable.
  await photo('website');
  await page.getByText(/no importable contact details/).waitFor();
  assert.equal(await value('name'),'');
  await button('Scan back').click();await photo('vcard');
  await button('Use QR details from back').click();
  assert.deepEqual(await Promise.all(['name','company','email','phone'].map(value)),
    ['Jordan Lee','North Print','jordan@north.example','+1-480-555-0142']);
  assert.ok(!requests.some(url=>url.startsWith('https://example.org/')));
  assert.ok(!requests.some(url=>url.includes('companion-tools-v1.php')));
  await page.locator('#name').fill('Jordan Lee Jr.');
  await button('Remove back').click();
  assert.equal(await value('email'),'');
  assert.equal(await value('name'),'Jordan Lee Jr.');
  await button('Scan back').click();await photo('vcard');
  await button('Use QR details from back').click();
  await button('Use email from back QR: jordan@home.example').click();
  await button('Use email from back QR: jordan@north.example').click();
  const front=await page.locator('#corrected').getAttribute('src');
  const back=await page.locator('#correctedBack').getAttribute('src');
  const who=await save('Save contact and card');
  const first=await (await context.request.post('/api/companion-tools-v1.php',{data:{
    action:'card_read',owner:1,csrf:owner.csrf,contact_id:who}})).json();
  assert.equal(first.image,front);assert.equal(first.back_image,back);
  console.log('PASS URL ignored, back-side vCard, preferred and alternate emails, manual edit, removal and saved image pair');

  await photo('mecard');
  await button('Use QR details from front').click();
  assert.equal(await value('phone'),'+1-602-555-0199');
  assert.equal(await value('name'),'Jordan Lee');
  // Supply deterministic printed text on CI; the local acceptance run uses Tesseract.
  if(!process.env.VP3_TEST_LOCAL_OCR){
    await page.route('**/api/companion-tools-v1.php',r=>r.request().postDataJSON().action==='card_extract'
      ?r.fulfill({json:{ok:true,fields:{name:'Jordan Lee',company:'North Print',email:'jordan@print.example',phone:'+1 602 555 0177'}}})
      :r.continue());
  }
  await button('Read contact details').click();
  const printed=page.getByRole('button',{name:/Use phone from front: .*602.*0177/});
  await printed.click();
  assert.match(await value('phone'),/0177/);
  assert.equal(await value('email'),'jordan@north.example');
  assert.equal(await save('Update this contact and save card'),who);
  const latest=await (await context.request.post('/api/companion-tools-v1.php',{data:{
    action:'card_read',owner:1,csrf:owner.csrf,contact_id:who}})).json();
  assert.ok(latest.older);assert.equal(latest.back_image,null);
  assert.deepEqual(errors,[]);
  assert.equal(await page.evaluate(()=>document.documentElement.scrollWidth<=innerWidth),true);
  console.log('PASS front-side MECARD, printed versus QR review, existing contact match, scan history and mobile width');
} catch(e){console.error(logs.slice(-1600));throw e;}finally{await browser?.close();server?.kill();rmSync(temp,{recursive:true,force:true});}
