import {readFile} from 'node:fs/promises';
import {workbenches} from '../agent-discovery-tools-v1.js';

// Public lookup is intercepted. Every build, order record, inspection and transfer uses the real PHP handlers.
export async function testProduction({page,panel,builder,storeUrl,check,artifact}){
  const btn=(root,name)=>root.getByRole('button',{name,exact:true});
  const fit=async root=>root.evaluate(e=>e.scrollWidth<=e.clientWidth+1&&document.documentElement.scrollWidth<=innerWidth+1);
  const productURL='https://www.adafruit.com/product/2011';
  const lookup=async route=>{
    const req=route.request().postDataJSON();
    if(req.action!=='prod_supplier')return route.continue();
    check(req.url===productURL&&!req.inputs&&!req.draft,'Supplier lookup carries only the selected product URL and saved build references');
    await route.fulfill({json:{ok:true,source:productURL,offers:[{name:'Fixture board',available:true,quote:{
      sku:'FIXTURE-ONLY',supplier:'=Private test vendor',price:2500,stock:25,freight:0,url:productURL,date:new Date().toISOString().slice(0,10)
    }}]}});
  };
  await page.route('**/api/hardware-builds-v1.php',lookup);
  await page.setViewportSize({width:390,height:844});
  await page.goto(storeUrl(1));await panel.locator('#vps-builder').waitFor();
  await page.evaluate(p=>window.VP3HardwareBuildsV1.preview(p,null),workbenches.hardware.run(workbenches.hardware.fields.map(f=>f.example)).proposal);
  await builder.locator('[data-rendered=true]').waitFor();
  await builder.locator('#vhs-cost').click();
  const cost=builder.locator('#vhs-cost-panel'),prod=builder.locator('#vhs-production-panel');
  await cost.locator('.vpc-notice').filter({hasText:'remaining line'}).waitFor();
  check(await cost.locator('[data-part]').count()===7,'Welcome mat pilot has seven purchasing lines');
  let i=0;
  for(const part of await cost.locator('[data-part]').all()){
    await part.locator(':scope > summary').click();
    if(!i){
      await part.locator('summary').filter({hasText:'Find suppliers'}).click();
      await part.locator('[name=supplier_page]').fill(productURL);await btn(part,'Check supplier page').click();
      await part.getByText('Fixture board',{exact:true}).waitFor();
      check(await part.locator('.vpc-quote').count()===0,'Supplier evidence waits for review');
      await btn(part,'Use as private quote').click();
      check(await part.locator('[name=price]').inputValue()==='25','Selected source enters a private editable quote');
      await part.locator('summary').filter({hasText:'Find suppliers'}).click();
    }else{
      await btn(part,'Add quote').click();await part.locator('[name=supplier]').fill('Vendor B');
      await part.locator('[name=price]').fill(String([0,7.5,2,1.25,5,7,4.5][i]));
      await part.locator('[name=stock]').fill('25');
    }
    await part.locator('select option[value="quote-0"]').waitFor({state:'attached'});
    await part.locator('select').selectOption('quote-0');
    await part.locator(':scope > summary').click();i++;
  }
  await cost.locator('#vpc-save').click();
  await cost.locator('.vpc-notice').filter({hasText:/saved privately/i}).waitFor();
  await cost.locator('#vpc-production').click();
  await btn(prod,'Use 1000').waitFor();
  check(await prod.getByText('7 lines need a price or stock').count()===2,'Batch comparison shows larger supply shortages');
  check(await fit(prod),'Scenarios fit a phone screen');
  await btn(prod,'Use 10').click();
  check(await cost.locator('[name=units]').inputValue()==='10','Choosing a scenario updates only the open estimate');
  await cost.locator('.vpc-notice').filter({hasText:/Unsaved estimate/}).waitFor();
  check(await cost.locator('#vpc-production').isDisabled(),'Cannot start from an unsaved scenario');
  await cost.locator('[name=units]').fill('1');
  await cost.locator('.vpc-notice').filter({hasText:/Saved estimate/}).waitFor();
  await cost.locator('[name=title]').fill('VP3 Welcome Mat Prototype');
  await cost.locator('[name=description]').fill('Private test listing.');
  await cost.locator('[name=approved]').check();await cost.locator('#vpc-create').click();
  await btn(cost,'Open linked product').waitFor();
  await cost.locator('#vpc-production').click();await prod.locator('[name=batch_name]').fill('Single unit pilot');
  await prod.locator('[name=approved]').check();await btn(prod,'Start batch').click();
  await prod.locator('.vpr-banner').waitFor();
  check(await prod.locator('[data-purchase]').count()===7,'Approved prototype freezes required components');
  const revision=()=>prod.locator('.vpr-banner .vpr-note').first().innerText();
  const commit=async b=>{
    const initial=await revision();await b.click();
    await page.waitForFunction(before=>{
      const root=document.getElementById('vhs-production-panel');
      return root&&!root.hasAttribute('aria-busy')&&(root.querySelector('.vpr-status')?.textContent||root.querySelector('.vpr-banner .vpr-note')?.innerText!==before);
    },initial);
    const problem=await prod.locator('.vpr-status').textContent();if(problem)throw Error(problem);
  };
  const download=page.waitForEvent('download');await btn(prod,'Export purchase CSV').click();
  const data=await readFile(await (await download).path(),'utf8');
  check(data.includes("'=Private test vendor")&&data.trim().split('\n').length===8,'Purchasing CSV protects formula-like supplier names and exports seven rows');
  for(const key of await prod.locator('[data-purchase]').evaluateAll(nodes=>nodes.map(n=>n.dataset.purchase))){
    const item=prod.locator('[data-purchase="'+key+'"]');
    if(!await item.evaluate(e=>e.open))await item.locator('summary').click();
    await item.locator('[name=approved]').check();await commit(btn(item,'Approve line'));
    await item.locator('[name=reference]').fill('EXP-001');
    await item.locator('[name=paid]').fill('5');await item.locator('[name=approved]').check();
    await commit(btn(item,'Log external order'));
    await item.locator('[name=received]').fill(key==='data'?'2':'1');await commit(btn(item,'Record delivery'));
  }
  await prod.locator('.vpr-map').waitFor();
  check(await prod.locator('.vpr-node').count()===3&&await fit(prod),'Assembly diagram groups the actual components within the phone width');
  await prod.locator('.vpr-map').evaluate(e=>e.scrollIntoView({block:'center'}));
  await page.screenshot({path:artifact+'/production-assembly-mobile.png'});
  const step=async()=>{await prod.locator('li.next input').fill('Procedure A, repeatability checked.');await commit(btn(prod,'Complete step'));};
  await step();
  await page.setViewportSize({width:1360,height:920});await page.goto(storeUrl(1));
  await panel.locator('#vps-builder').click();await builder.locator('[data-rendered=true]').waitFor();
  await builder.locator('#vhs-production').click();await btn(prod,'Open batch').first().click();
  await prod.locator('li.next').waitFor();
  check(await prod.locator('.vpr-steps li.done').count()===1,'Desktop resumes the exact assembly step recorded at phone width');
  for(let n=0;n<16&&await prod.locator('li.next').count();n++)await step();
  await prod.locator('[name=serial]').fill('MAT-001');
  await prod.locator('[name=observation]').fill('Frame fit needs rework');
  await prod.getByLabel('I confirm this physical test',{exact:false}).check();await commit(btn(prod,'Save inspection'));
  check(await prod.getByText('MAT-001 · hold',{exact:true}).isVisible(),'Held device remains quarantined');
  await prod.getByText('MAT-001 · hold',{exact:true}).click();await btn(prod,'Retest unit').click();
  await prod.locator('[name=result]').selectOption('pass');
  await prod.locator('[name=observation]').fill('Frame corrected and unit retested.');
  for(const key of ['fit','power','function','software','approved'])await prod.locator('[data-current=inspection] [name='+key+']').check();
  await commit(btn(prod,'Save inspection'));
  for(const key of ['labor','setup','packaging','shipping'])await prod.locator('[name='+key+']').fill('2');
  await commit(btn(prod,'Save actual costs'));
  check(await prod.getByText('Stock on hand 0',{exact:false}).isVisible(),'Inspection alone leaves the draft unstocked');
  await prod.locator('[data-current=transfer] [name=approved]').check();await commit(btn(prod,'Transfer 1 unit'));
  check(await prod.getByText('Stock on hand 1',{exact:false}).isVisible()&&await btn(prod,'Transfer 1 unit').count()===0,'Unit transferred once after explicit review');
  const archive=page.waitForEvent('download');await btn(prod,'Export batch').click();
  const exported=JSON.parse(await readFile(await (await archive).path(),'utf8'));
  check(exported.batch.history.length===exported.batch.revision&&exported.batch.units[0].released&&exported.batch.history[0].operation==='release','Private export includes inspection evidence and revision history');
  await btn(prod,'Costs').click();
  check(await prod.getByText('$43.00',{exact:true}).count()>=1,'Actual unit cost includes recorded orders and all four cost categories');
  await prod.evaluate(e=>e.scrollIntoView({block:'start'}));await page.screenshot({path:artifact+'/production-costs-desktop.png'});
  await btn(prod,'Inventory').click();await btn(prod,'Review Store product').click();
  const product=panel.locator('#vps-product-form');await product.waitFor();
  check(await product.locator('[name=stock_on_hand]').evaluate(e=>e.readOnly&&e.value==='1')&&
    await product.locator('[name=status]').inputValue()==='draft','Managed inventory is read-only in the Store and stays unpublished');
  await btn(panel,'Back to catalog').click();await panel.locator('.vps-launch > summary').click();
  check(await panel.locator('[data-manufactured-product]').filter({hasText:'VP3 Welcome Mat Prototype'}).getByText(/1 passed and transferred/).isVisible(),'Launch checklist links the manufactured product and released count');
  await page.goto(storeUrl(2));await panel.locator('#vps-builder').click();await builder.locator('#vhs-production').click();
  await prod.getByText('No runs here yet',{exact:true}).waitFor();
  check(!(await prod.innerText()).includes('Single unit pilot'),'Second account cannot view production work');
  await page.unroute('**/api/hardware-builds-v1.php',lookup);
}
