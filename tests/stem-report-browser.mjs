import {execFileSync} from 'node:child_process';
import {createHash} from 'node:crypto';
import assert from 'node:assert/strict';
import fs from 'node:fs';

export async function exportChecks(page,trigger){
  // Exercise the real PHP serializer, including the hidden title markup,
  // previous decisions, two take links and guarded listening references.
  const result=execFileSync(process.env.PHP_BINARY||'php',['tests/stem-inspection.php'],{
    encoding:'utf8',env:{...process.env,VP3_TEST_REPORT_FIXTURE:'1'}
  });
  const [summary,production]=JSON.parse(result.match(/^REPORT_FIXTURE=(.+)$/m)[1]);
  const endpoint='**/api/stem-inspection.php';
  const calls=[];
  let corrupt=false;
  const reportRoute=route=>{
    const body=route.request().postDataJSON();
    assert.equal(body.id,'a'.repeat(64));
    calls.push(body.action);
    if(body.action==='verify_report'){
      assert.deepEqual(Object.keys(body).sort(),['action','id','sha256','track']);
      return route.fulfill({json:{ok:true,scope:'production',firstPrepared:production.firstPrepared,current:true,
        matched:body.sha256===production.sha256}});
    }
    assert.deepEqual(Object.keys(body).sort(),['action','id','scope','track']);
    assert.equal(body.action,'prepare_report');
    const record=body.scope==='inspection'?summary:production;
    return route.fulfill({json:{ok:true,...record,sha256:corrupt?'0'.repeat(64):record.sha256}});
  };
  await page.route(endpoint,reportRoute);
  const modal=page.getByRole('dialog',{name:'Export report',exact:true});
  const button=name=>modal.getByRole('button',{name,exact:true});
  const download=async label=>{
    const [file]=await Promise.all([page.waitForEvent('download',{timeout:6000}),modal.getByRole('link',{name:label}).click()]);
    assert.match(file.suggestedFilename(),/^VP3-(inspection|production)-[0-9-]+-[0-9a-f]{10}\.(json|html)$/);
    return fs.readFileSync(await file.path());
  };
  const ready=async()=>{
    await button('Prepare report').click();
    try{await modal.getByRole('link',{name:'Download HTML'}).waitFor({timeout:5000});}
    catch(e){console.error(await modal.innerText());throw e;}
    assert.equal(await modal.evaluate(el=>el.scrollWidth<=el.clientWidth+1),true);
  };
  try{
    await trigger.click();
    assert.equal(await modal.getByRole('radio').first().isChecked(),true);
    assert.deepEqual(calls,[],'opening the chooser does not issue a report');
    await ready();
    const publicFile=await download('Download HTML');
    assert.ok(!/Glass &amp; Steel|Correction decisions|Production timeline|<script|Casey/i.test(publicFile.toString()));
    assert.match(publicFile.toString(),/Local pattern screening/);
    await modal.getByRole('radio').last().check();
    assert.equal(await modal.getByRole('link').count(),0,'hide downloads from the previous scope');
    await ready();
    assert.equal(await modal.locator('#paper script').count(),0);
    const file=await download('Download JSON');
    assert.equal(createHash('sha256').update(file).digest('hex'),production.sha256);
    assert.equal(file.toString(),production.document);
    const html=await download('Download HTML');
    assert.match(html.toString(),/Glass &amp; Steel · 試聴 &lt;script&gt;/);
    assert.ok(!/<script|Secret|Casey|<audio|https?:\/\//i.test(html.toString()));
    assert.ok(html.toString().includes(production.sha256));
    assert.match(html.toString(),/1 credit · 4 edits · 1 saved mix · 1 completed review/);
    if(process.env.STEM_RECOVERY_SCREENSHOT)await page.screenshot({path:process.env.STEM_RECOVERY_SCREENSHOT.replace('.png','-report.png')});
    const print=button('Print / Save PDF');
    assert.equal(await print.isEnabled(),true);
    await modal.locator('iframe').evaluate(el=>{el.contentWindow.print=()=>el.dataset.printed=String(!!el.contentDocument.querySelector('#paper footer'));});
    await print.click();
    assert.equal(await modal.locator('iframe').getAttribute('data-printed'),'true');
    await modal.locator('summary').click();
    const input=modal.getByLabel('Verify JSON file');
    const check=buffer=>input.setInputFiles({name:'copy.json',mimeType:'application/json',buffer});
    await check(file);await modal.getByText(/Exact match/).waitFor();
    await check(Buffer.concat([file,Buffer.from(' ')]));await modal.getByText(/No match/).waitFor();
    assert.equal(calls.filter(c=>c==='verify_report').length,2);
    await button('Close').click();
    await trigger.click();
    assert.equal(await modal.getByRole('radio').first().isChecked(),true,'privacy default resets');
    corrupt=true;
    await button('Prepare report').click();
    await modal.getByText(/checksum did not match/).waitFor();
    assert.equal(await modal.getByRole('link').count(),0);
    await button('Close').click();
    const offline=await page.context().browser().newPage();
    try{
      const requests=[];offline.on('request',r=>requests.push(r.url()));
      await offline.setViewportSize({width:375,height:812});await offline.setContent(html.toString());
      assert.equal(await offline.evaluate(()=>document.documentElement.scrollWidth<=innerWidth),true);
      assert.match(await offline.locator('body').innerText(),/Correction decisions[\s\S]*Production timeline[\s\S]*Astra review/);
      await offline.setViewportSize({width:1280,height:900});
      const pdf=await offline.pdf({format:'Letter',printBackground:true});
      assert.equal(pdf.subarray(0,4).toString(),'%PDF');
      assert.deepEqual(requests,[]);
      if(process.env.STEM_REPORT_TEST_DIR){
        fs.writeFileSync(process.env.STEM_REPORT_TEST_DIR+'/report.pdf',pdf);
        fs.writeFileSync(process.env.STEM_REPORT_TEST_DIR+'/report.html',html);
        fs.writeFileSync(process.env.STEM_REPORT_TEST_DIR+'/summary.html',publicFile);
      }
    }finally{await offline.close();}
    console.log('STEM_REPORT_BROWSER=PASS mobile selection, offline HTML, print, JSON bytes, digest check and redaction');
  }finally{await page.unroute(endpoint,reportRoute);}
}
