// Tests the real report over loopback and as a disconnected, portable file.
import {chromium} from 'playwright';
import {pathToFileURL} from 'node:url';
const [origin,file,screenshot]=process.argv.slice(2);
const checks = {};
const browser=await chromium.launch({executablePath:process.env.PLAYWRIGHT_CHROMIUM_EXECUTABLE_PATH||undefined});
try {
  const page = await browser.newPage({viewport:{width:1340,height:940}});
  const errors=[], outside=[];
  page.on('pageerror',e=>errors.push(String(e)));
  await page.route('**/*',route=>{
    const url=route.request().url();
    if(url.startsWith(origin+'/')||url===pathToFileURL(file).href)return route.continue();
    outside.push(url);
    return route.abort();
  });
  await page.goto(origin);
  const size=()=>page.evaluate(()=>document.documentElement.scrollWidth<=innerWidth);
  const cards=page.locator('#people button');
  checks['29 selectable participants']=await cards.count()===29 && await size();
  checks['203 window indicators']=await page.locator('#people i').count()===203;
  await page.fill('#find','commerce');
  await page.locator('button[data-role=commerce]').click();
  checks['Search and receipt drill-down']=await cards.count()===1 && await page.locator('#detail .rule').count()>=10
    && (await page.locator('#detail').innerText()).includes('OB1 proof');
  await page.click('#showcase');
  checks['Linked native cases']=await page.locator('#caseitems details').count()>0;
  await page.fill('#casefind','');
  await page.selectOption('#outcome','fail');
  checks['Failure filter']=await page.locator('#caseitems details').count()===
    await page.evaluate(()=>JSON.parse(document.querySelector('#data').textContent).scenarios.filter(x=>x.rc).length);
  await page.click('[data-tab=cost]');
  await page.fill('#inputrate','3');
  await page.fill('#outputrate','12');
  checks['Price calculation']=await page.evaluate(()=>{
    const p=JSON.parse(document.querySelector('#data').textContent).resources.projection;
    return document.querySelector('#estimate').textContent.endsWith(((p.input_tokens*3+p.output_tokens*12)/1e6).toFixed(6));
  });
  await page.click('[data-tab=proof]');
  checks['Run identity and digests']=await page.locator('#evidence code').count()===4;
  await page.evaluate(()=>{window.fetch=()=>Promise.reject(new Error('unavailable'))});
  await page.waitForFunction(()=>document.querySelector('#warning').dataset.offline,{},{timeout:20000});
  checks['Live refresh warns on missing evidence']=await page.locator('#warning').isVisible();
  await page.goto(pathToFileURL(file).href);
  if(screenshot)await page.screenshot({path:screenshot+'-desktop.png'});
  let fits=true;
  for(const width of [390,320]){
    await page.setViewportSize({width,height:844});
    for (const tab of ['team','cost','cases','proof']) {
      await page.click('[data-tab='+tab+']');
      fits=await size()&&fits;
    }
    await page.click('[data-tab=team]');
    await page.click('button[data-role=github]');
    fits=await size()&&fits&&await page.locator('#detail h2').innerText()==='GitHub';
    await page.click('#back');
    if(screenshot&&width===390)await page.screenshot({path:screenshot+'-mobile.png'});
  }
  checks['Mobile layout at 320 and 390 px']=fits;
  checks['Offline export without external requests']=!outside.length&&!errors.length&&await cards.count()===29;
  if(errors.length)console.error(errors.map(x=>x.slice(0,120)));
  console.log(JSON.stringify(checks));
} finally {await browser.close();}
