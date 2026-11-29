import assert from 'node:assert/strict';
import {execFileSync} from 'node:child_process';
import fs from 'node:fs';
import os from 'node:os';
import path from 'node:path';
import {createRequire} from 'node:module';
import {fileURLToPath} from 'node:url';

const source=path.dirname(path.dirname(fileURLToPath(import.meta.url))),php=process.env.PHP_BINARY||'php';
const quote=value=>"'"+value.replaceAll('\\','\\\\').replaceAll("'","\\'")+"'";
const calculator="require "+quote(path.join(source,'includes/agent-specialist-pricing-v1.php'))+";$v=json_decode(stream_get_contents(STDIN),true,32,JSON_THROW_ON_ERROR);echo json_encode(vp3_specialist_pricing_calculate_v1(vp3_specialist_pricing_normalize_assumptions_v1($v['raw']),$v['context']),JSON_THROW_ON_ERROR);";
const catalog=JSON.parse(execFileSync(php,['-r',"require "+quote(path.join(source,'includes/agent-specialist-catalog-v1.php'))+";$out=[];foreach(vp3_specialist_catalog_v1() as $id=>$row)if($row['kind']==='extra'&&$row['slot_group']===$id)$out[]=['id'=>$id,'label'=>$row['label'],'admin_only'=>$row['admin_only']];echo json_encode($out);"],{encoding:'utf8'}));
const calculate=(raw,context)=>JSON.parse(execFileSync(php,['-r',calculator],{input:JSON.stringify({raw,context}),encoding:'utf8'}));
const empty=()=>({included_compute_monthly:null,shared_overhead_monthly:null,extra_group_compute_monthly:{},
  commercial_mode:null,commercial_rate_percent:null,fixed_fee_monthly:null});
const original={id:1,name:'Two specialist plan',revision:'package-1',currency:'USD',slots_configured:true,extra_slot_limit:2,
  eligible_groups:['gmail','coding','marketing','development'],monthly_price_cents:2900,annual_price_cents:30000,is_trial:false};
let stored=empty(),planRevision='plan-0',saved=false,current={...original},failNext=false,conflictNext=false,wrongBinding=false,holdNext=false,held=null;
const requests=[],errors=[];
const response=(raw=stored,draft)=> {
  const context={currency:current.currency,slots_configured:current.slots_configured,extra_slot_limit:current.extra_slot_limit,
    eligible_groups:current.eligible_groups,monthly_price_cents:current.monthly_price_cents,annual_price_cents:current.annual_price_cents,is_trial:current.is_trial};
  if(draft){
    context.extra_slot_limit=draft.extra_slot_limit===null?null:Number(draft.extra_slot_limit);context.slots_configured=draft.extra_slot_limit!==null;
    context.eligible_groups=draft.eligible_groups;context.monthly_price_cents=Number(draft.monthly_price_cents);
    context.annual_price_cents=Number(draft.annual_price_cents);context.is_trial=draft.is_trial;
  }
  return {ok:true,protocol:'specialist_pricing_v1',ownerBinding:wrongBinding?'another-account':'fixture-owner',
    package:current,plan:{saved,revision:planRevision,currency:'USD',saved_at:saved?'2026-11-29T12:00:00Z':null,assumptions:structuredClone(stored)},
    catalog,preview:calculate(raw,context),preview_context:context,
    uses_package_draft:Boolean(draft&&(JSON.stringify(context.eligible_groups)!==JSON.stringify(current.eligible_groups)
      ||context.extra_slot_limit!==current.extra_slot_limit||context.monthly_price_cents!==current.monthly_price_cents
      ||context.annual_price_cents!==current.annual_price_cents||context.is_trial!==current.is_trial))};
};
const {chromium}=createRequire(import.meta.url)(process.env.VP3_PLAYWRIGHT_MODULE||'playwright');
const browser=await chromium.launch({headless:true,args:['--no-sandbox'],executablePath:process.env.PLAYWRIGHT_CHROMIUM_EXECUTABLE_PATH||undefined});
const page=await browser.newPage({viewport:{width:1280,height:1000}});page.setDefaultTimeout(10000);page.on('pageerror',error=>errors.push(error.message));
const origin='https://pricing.test',artifacts=process.env.VP3_SM2B_SCREENSHOT_DIR||path.join(os.tmpdir(),'vp3-sm2b-browser');
fs.mkdirSync(artifacts,{recursive:true});
const assets=['specialist-pricing-v1.js','specialist-pricing-v1.css','admin/admin.js','admin/admin.css','admin/admin-tech.css'];
await page.route(origin+'/**',async route=>{
  const request=route.request(),url=new URL(request.url()),file=url.pathname.slice(1);
  if(assets.includes(file))return route.fulfill({contentType:file.endsWith('.js')?'text/javascript; charset=utf-8':'text/css',body:fs.readFileSync(path.join(source,file),'utf8')});
  if(file==='pricing'){
    assert.equal(request.headers()['x-vp3-owner-binding'],'fixture-owner');
    const input=request.method()==='POST'?request.postDataJSON():null;requests.push(input||{action:'load'});
    if(input){
      assert.equal(request.headers()['x-csrf-token'],'fixture-csrf');assert.equal(input.csrf_token,'fixture-csrf');
      assert.equal(input.ownerBinding,'fixture-owner');
      assert.ok(['save','preview'].includes(input.action));
      assert.ok(!Object.hasOwn(input,'monthly_price_cents'));
      if(input.action==='save'){
        assert.equal(input.draft,undefined);assert.equal(input.revision,planRevision);
        if(conflictNext){conflictNext=false;stored={...stored,shared_overhead_monthly:'100'};planRevision='plan-other';current={...current,revision:'package-other'};
          return route.fulfill({status:409,json:{ok:false,message:'These pricing assumptions changed.'}});}
      }
    }
    if(failNext){failNext=false;return route.fulfill({status:503,json:{ok:false,message:'Planning storage is unavailable. Try again.'}});}
    let value;
    try{
      if(input?.action==='save'){stored=structuredClone(input.assumptions);planRevision='saved-'+requests.length;saved=true;}
      value=response(input?.assumptions||stored,input?.action==='preview'?input.draft:undefined);
    }catch{return route.fulfill({status:422,json:{ok:false,message:'Enter valid decimal assumptions.'}});}
    if(holdNext){holdNext=false;held=()=>route.fulfill({json:value});return;}
    return route.fulfill({json:value});
  }
  const fresh=url.searchParams.get('new')==='1';
  current={...original,id:fresh?0:1,currency:url.searchParams.get('currency')||'USD',is_trial:url.searchParams.get('trial')==='1'};
  stored=empty();saved=false;planRevision='plan-0';
  const html=[
    '<!doctype html><html><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">',
    '<link rel="stylesheet" href="/admin/admin.css"><link rel="stylesheet" href="/admin/admin-tech.css"><link rel="stylesheet" href="/specialist-pricing-v1.css">',
    '</head><body><main><div class="admin-modal" data-admin-modal data-admin-modal-auto-open="1" aria-hidden="false" id="packageModal">',
    '<div class="admin-modal-dialog" role="dialog" aria-modal="true" aria-labelledby="packageModalTitle"><header class="admin-modal-head"><h2 id="packageModalTitle">Edit package</h2></header>',
    '<div class="admin-modal-body"><form class="admin-form" id="packageForm"><div class="form-row"><label>Name<input name="name" value="Two specialist plan"></label><label>Slug<input name="slug" value="two-specialists"></label></div>',
    '<label>Description<textarea name="description">Retained description</textarea></label>',
    '<div class="form-row"><label>Monthly price (cents)<input name="monthly_price_cents" type="number" value="2900"></label><label>Annual price (cents)<input name="annual_price_cents" type="number" value="30000"></label></div>',
    '<label>Monthly AI tokens<input name="ai_tokens_monthly" value="10000"></label><label>Trial package<input name="is_trial" type="checkbox" '+(current.is_trial?'checked':'')+'></label>',
    '<fieldset class="admin-form"><legend>Extra-value specialists</legend><label>Extra specialist slots<input name="specialist_slots" value="2"></label><div class="admin-check-grid">',
    catalog.map(item=>'<label><input type="checkbox" name="specialist_eligible[specialist.'+item.id+'.access]" '+(current.eligible_groups.includes(item.id)?'checked':'')+'>'+item.label+'</label>').join(''),
    '</div></fieldset><details class="sp-pricing" id="specialistPricingPreview"><summary>Specialist pricing preview</summary><div data-pricing-content></div></details></form></div>',
    '<footer class="admin-modal-foot"><button form="packageForm" type="submit">Save package</button></footer></div></div></main>',
    '<script>window.packageSubmissions=0;document.getElementById("packageForm").addEventListener("submit",event=>{event.preventDefault();window.packageSubmissions++;});window.VP3_SPECIALIST_PRICING='+JSON.stringify({endpoint:'/pricing',packageId:current.id,csrf:'fixture-csrf',ownerBinding:'fixture-owner'})+';</script>',
    '<script src="/specialist-pricing-v1.js"></script><script src="/admin/admin.js"></script></body></html>'
  ].join('\n');
  return route.fulfill({contentType:'text/html; charset=utf-8',body:html});
});
let checks=0;const check=async(label,fn)=>{await fn();checks++;console.log('PASS '+label);};
const panel=()=>page.locator('#specialistPricingPreview'),result=()=>page.locator('[data-pricing-results]');
const field=key=>page.locator('[data-pricing-field="'+key+'"]'),group=id=>page.locator('[data-pricing-group="'+id+'"]');
const idle=()=>page.waitForFunction(()=>document.getElementById('specialistPricingPreview').getAttribute('aria-busy')!=='true');
const click=async name=>{await panel().getByRole('button',{name,exact:true}).click();await idle();};
const open=async(url=origin)=>{await page.goto(url);await panel().locator(':scope > summary').click();await field('included_compute_monthly').waitFor();await idle();};
const fill=async()=>{
  await field('included_compute_monthly').fill('2');await field('shared_overhead_monthly').fill('1');
  await group('coding').fill('1');await group('gmail').fill('3');await group('marketing').fill('5');
  await field('commercial_mode').selectOption('markup');await field('commercial_rate_percent').fill('20');
};
const packageDraft=()=>page.locator('#packageForm').evaluate(form=>Object.fromEntries([...new FormData(form)].map(([key,value])=>[key,value])));
try{
  await open();
  await check('Unknown assumptions remain blank; eligible customer groups are explicit and Development is excluded',async()=>{
    assert.equal(await field('included_compute_monthly').inputValue(),'');
    assert.equal(await result().getAttribute('data-pricing-status'),'incomplete');
    assert.equal(await panel().locator('[data-pricing-group]:visible').count(),3);
    assert.equal(await group('development').count(),0);assert.equal(await group('coding').count(),1);
    assert.match(await panel().innerText(),/Coding and App Suggestions share one slot group/);
    assert.equal(await panel().getByRole('button',{name:'Save assumptions',exact:true}).isDisabled(),false);
    await field('included_compute_monthly').press('Enter');
    assert.equal(await page.evaluate(()=>packageSubmissions),0,'Enter in a planning field must not submit live package edits');
  });
  await page.locator('[name="name"]').fill('Unsaved name');await page.locator('[name="description"]').fill('Unsaved package description');
  await page.locator('[name="monthly_price_cents"]').fill('3500');await page.locator('[name="ai_tokens_monthly"]').fill('12000');
  const draft=await packageDraft();
  await fill();await click('Preview');
  await check('Authoritative full-capacity scenarios compare explicit monthly markup without altering package inputs',async()=>{
    assert.equal(await result().getAttribute('data-pricing-status'),'ready');
    assert.match(await result().innerText(),/\$7\.00 – \$11\.00/);assert.match(await result().innerText(),/\$8\.40 – \$13\.20/);
    assert.match(await result().innerText(),/Uses unsaved package inputs/);assert.match(await result().innerText(),/\$300\.00\/year/);
    assert.match(await result().innerText(),/weekly and one-time billing are not modeled/);
    assert.deepEqual(await packageDraft(),draft);assert.equal(await page.evaluate(()=>packageSubmissions),0);
  });
  await check('Every eligible estimate is required while zero and hidden group drafts retain their meaning',async()=>{
    await group('marketing').fill('');await click('Preview');assert.equal(await result().getAttribute('data-pricing-status'),'incomplete');
    await group('marketing').fill('0');await click('Preview');assert.equal(await result().getAttribute('data-pricing-status'),'ready');
    assert.match(await result().innerText(),/\$4\.00 – \$7\.00/);
    await group('marketing').fill('5');await page.locator('[name="specialist_eligible[specialist.marketing.access]"]').uncheck();
    assert.equal(await group('marketing').isVisible(),false);
    await page.locator('[name="specialist_eligible[specialist.marketing.access]"]').check();assert.equal(await group('marketing').inputValue(),'5');
  });
  await check('Fixed fee and target margin remain distinct from markup and each scenario retains its contribution',async()=>{
    await field('commercial_mode').selectOption('fixed_fee');await field('fixed_fee_monthly').fill('5');await click('Preview');
    assert.match(await result().innerText(),/\$12\.00 – \$16\.00/);
    await field('commercial_mode').selectOption('margin');await click('Preview');assert.match(await result().innerText(),/\$8\.75 – \$13\.75/);
    assert.equal(await result().getByText(/Modeled VP3 contribution:/).count(),2);
    assert.equal(await field('fixed_fee_monthly').inputValue(),'5');
  });
  await check('Assumption save is independent, revision conflicts preserve both drafts and review enables an intentional retry',async()=>{
    await click('Save assumptions');assert.match(await panel().locator('.sp-status').first().innerText(),/Assumptions saved/);
    assert.deepEqual(await packageDraft(),draft);assert.equal(await result().isVisible(),false);
    await field('shared_overhead_monthly').fill('3');conflictNext=true;await click('Save assumptions');
    assert.match(await panel().innerText(),/Review saved assumptions before retrying/);assert.equal(await field('shared_overhead_monthly').inputValue(),'3');
    assert.equal(await panel().getByRole('button',{name:'Save assumptions',exact:true}).isDisabled(),true);
    await click('Review saved assumptions');assert.match(await panel().locator('.sp-review').innerText(),/USD 100\/month/);
    assert.equal(await field('shared_overhead_monthly').inputValue(),'3');assert.deepEqual(await packageDraft(),draft);
    await click('Save assumptions');assert.equal(requests.at(-1).package_revision,'package-other');
  });
  await check('Preview cannot silently adopt changed saved revisions and authorize an overwrite',async()=>{
    stored={...stored,included_compute_monthly:'88'};planRevision='plan-preview-remote';current={...current,revision:'package-preview-remote'};
    const local=await field('included_compute_monthly').inputValue();
    await click('Preview');assert.match(await panel().innerText(),/Review saved assumptions before saving/);
    assert.equal(await panel().getByRole('button',{name:'Save assumptions',exact:true}).isDisabled(),true);
    assert.equal(await field('included_compute_monthly').inputValue(),local);assert.deepEqual(await packageDraft(),draft);
    await click('Review saved assumptions');assert.match(await panel().locator('.sp-review').innerText(),/USD 88\/month/);
    assert.equal(await field('included_compute_monthly').inputValue(),local);
    await click('Save assumptions');assert.equal(requests.at(-1).package_revision,'package-preview-remote');
  });
  await check('Saved review distinguishes a missing paid-package annual price from a genuinely free annual package',async()=>{
    current={...current,revision:'paid-monthly-no-annual',monthly_price_cents:2900,annual_price_cents:0};
    await click('Review saved assumptions');
    assert.equal(await panel().locator('.sp-review').getByText('No annual price available',{exact:true}).count(),1);
    assert.equal(await panel().locator('.sp-review').getByText('$0.00/year',{exact:true}).count(),0);
    current={...current,revision:'free-monthly-and-annual',monthly_price_cents:0,annual_price_cents:0};
    await click('Review saved assumptions');
    assert.equal(await panel().locator('.sp-review').getByText('$0.00/year',{exact:true}).count(),1);
    assert.deepEqual(await packageDraft(),draft);
  });
  await check('Late preview and save responses cannot overwrite newer assumption edits or revive a stale price',async()=>{
    holdNext=true;await panel().getByRole('button',{name:'Preview',exact:true}).click();
    for(let attempt=0;attempt<100&&!held;attempt++)await new Promise(resolve=>setTimeout(resolve,10));assert.ok(held);
    await field('included_compute_monthly').fill('9');await held();held=null;await idle();
    assert.equal(await field('included_compute_monthly').inputValue(),'9');assert.equal(await result().isVisible(),false);
    holdNext=true;await panel().getByRole('button',{name:'Save assumptions',exact:true}).click();
    for(let attempt=0;attempt<100&&!held;attempt++)await new Promise(resolve=>setTimeout(resolve,10));assert.ok(held);
    await field('included_compute_monthly').fill('10');await held();held=null;await idle();
    assert.equal(await field('included_compute_monthly').inputValue(),'10');assert.match(await panel().locator('.sp-saved').innerText(),/Unsaved assumption changes/);
    assert.match(await panel().innerText(),/newer edits are still unsaved/);
  });
  await check('Unavailable requests preserve every draft and retry returns a current preview',async()=>{
    failNext=true;await click('Preview');assert.match(await panel().innerText(),/Planning storage is unavailable/);
    assert.equal(await field('included_compute_monthly').inputValue(),'10');assert.deepEqual(await packageDraft(),draft);
    await click('Preview');assert.equal(await result().getAttribute('data-pricing-status'),'ready');
    await field('commercial_rate_percent').fill('100');await click('Preview');
    assert.match(await panel().innerText(),/Enter valid decimal assumptions/);
    await field('commercial_rate_percent').fill('20');await click('Preview');
  });
  await check('Desktop, 390px and 320px controls fit the existing modal without nested scrolling',async()=>{
    await panel().locator('.sp-review').evaluate(node=>{node.open=false;});
    for(const width of [1280,390,320]){
      await page.setViewportSize({width,height:1000});await panel().evaluate(node=>node.scrollIntoView({block:'start'}));
      const geometry=await panel().evaluate(node=>({width:node.clientWidth,scroll:node.scrollWidth,overflow:getComputedStyle(node).overflowY,
        viewport:innerWidth,document:document.documentElement.scrollWidth,controls:[...node.querySelectorAll('input,select,button')].filter(item=>item.getClientRects().length).map(item=>item.getBoundingClientRect().height)}));
      assert.ok(geometry.scroll<=geometry.width+1&&geometry.document<=geometry.viewport+1,JSON.stringify(geometry));
      assert.equal(geometry.overflow,'visible');assert.ok(geometry.controls.every(height=>height>=43.5));
      await page.screenshot({path:path.join(artifacts,'pricing-preview-'+width+'.png')});
    }
  });
  await check('New packages can preview but require an existing package before assumptions can be saved',async()=>{
    await open(origin+'/?new=1');await fill();await click('Preview');
    assert.equal(await result().getAttribute('data-pricing-status'),'ready');
    assert.equal(await panel().getByRole('button',{name:'Save assumptions',exact:true}).isDisabled(),true);
    assert.match(await panel().innerText(),/Create the package before saving assumptions/);
  });
  await check('Unsupported currency and trial package states never present a calculated recurring price',async()=>{
    await open(origin+'/?currency=EUR');assert.equal(await result().getAttribute('data-pricing-status'),'unsupported_currency');
    assert.equal(await panel().getByRole('button',{name:'Save assumptions',exact:true}).isDisabled(),true);
    assert.equal(await result().getByText('Modeled package price',{exact:true}).count(),0);
    await open(origin+'/?trial=1');assert.equal(await result().getAttribute('data-pricing-status'),'unsupported_trial');
    await click('Save assumptions');assert.match(await panel().innerText(),/Assumptions saved/);
    assert.equal(await result().getByText('Modeled package price',{exact:true}).count(),0);
  });
  await check('An unexpected account binding removes private planning data and stale controls',async()=>{
    wrongBinding=true;await click('Preview');await panel().getByText(/Pricing access changed/).waitFor();
    assert.equal(await panel().locator('input,select,button,[data-pricing-results]').count(),0);
    assert.equal(await page.evaluate(()=>packageSubmissions),0);
  });
  await check('An account config change fences a response that was authorized for the previous page account',async()=>{
    wrongBinding=false;await open();holdNext=true;await panel().getByRole('button',{name:'Preview',exact:true}).click();
    for(let attempt=0;attempt<100&&!held;attempt++)await new Promise(resolve=>setTimeout(resolve,10));assert.ok(held);
    await page.evaluate(()=>{window.VP3_SPECIALIST_PRICING.ownerBinding='changed-page-binding';});
    await held();held=null;await panel().getByText(/Pricing access changed/).waitFor();
    assert.equal(await panel().locator('input,select,button,[data-pricing-results]').count(),0);
  });
  await check('Leaving the page clears private planning fields before a back-forward cache restore',async()=>{
    await open();await fill();
    await page.evaluate(()=>window.dispatchEvent(new PageTransitionEvent('pagehide',{persisted:true})));
    assert.equal(await panel().locator('input,select,button,[data-pricing-results]').count(),0);
    await page.evaluate(()=>window.dispatchEvent(new PageTransitionEvent('pageshow',{persisted:true})));
    assert.match(await panel().innerText(),/Reload this page to reopen pricing assumptions/);
  });
  assert.deepEqual(errors,[]);console.log('SPECIALIST_PRICING_BROWSER_V1=PASS ('+checks+' scenarios)');
}finally{await browser.close();}
