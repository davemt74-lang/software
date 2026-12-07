import assert from 'node:assert/strict';
import {execFileSync} from 'node:child_process';
import path from 'node:path';

export async function privateCampaignJourney({page,band,origin,root,store,secret,endpoint,woo}){
  const sql=(expression)=>execFileSync(process.env.VP3_PHP||'php',['-r',"require 'includes/bootstrap.php';$db=db();"+expression],{
    cwd:root,env:{...process.env,ADVERTISING_WEB_DB:path.join(root,'test.sqlite')},encoding:'utf8'}).trim();
  const ledger=()=>sql(`foreach(['vp3_ad_placements','vp3_ad_events','vp3_aff_orders','vp3_ad_payouts','vp3_aff_clicks'] as $t) echo $db->query("SELECT COUNT(*) FROM ".$t)->fetchColumn().',';`);
  const before=ledger();
  await page.getByRole('link',{name:'Test this campaign',exact:true}).click();
  await page.getByText('Affiliate shirt',{exact:true}).waitFor();
  const dialog=page.getByRole('dialog');
  await dialog.locator('[data-file]').setInputFiles('tests/fixtures/advertising-shirt.jpg');
  await dialog.locator('[data-face]').setInputFiles('tests/fixtures/eyes-creative-portrait.jpg');
  await dialog.getByRole('button',{name:'Run private test'}).click();
  const status=dialog.locator('[data-status]');
  try{await page.waitForFunction(()=>document.querySelector('[data-status]')?.textContent.includes('campaign won'),{},{timeout:12000});}
  catch(e){throw Error('Private test: '+await status.textContent()+' '+e);}
  assert.match(await dialog.locator('[data-observation]').innerText(),/shirt/i);
  assert.match(await dialog.locator('[data-keywords]').innerText(),/shirt/i);
  const fit=dialog.locator('[data-output]');assert(await fit.isVisible());
  assert(await fit.evaluate(async img=>{await img.decode();return img.naturalWidth>100}));
  const trace=await dialog.locator('[data-trace]').getAttribute('href');
  const result=JSON.parse(sql(`echo $db->query("SELECT context_json FROM chat_messages WHERE context_json LIKE '%private_campaign_test%' ORDER BY id DESC LIMIT 1")->fetchColumn();`));
  assert.equal(result.personalized,false);assert.equal(result.canvas_media.asset_ids.length,1);
  await dialog.getByRole('button',{name:'Review creative with Marketing'}).click();
  const marketing=page.locator('#vp3InitiativeWorkbench');
  await marketing.getByRole('option',{name:/Network store · Affiliate shirt/}).waitFor({state:'attached'});
  assert.equal(await marketing.locator('[data-workbench-tool]').inputValue(),'marketing');
  assert.equal(await marketing.locator('[data-workbench-source]').inputValue(),String(result.canvas_media.asset_ids[0]));
  assert.equal((await band.request.get(trace)).status(),404);
  await page.goto(trace);
  await page.getByRole('button',{name:'Save test to Considering'}).click();
  const tray=async()=>(await (await page.request.get(origin+'/tray-test.php')).json()).tray;
  assert((await tray()).considering.some(x=>x.private_test&&x.product==='Affiliate shirt'));
  if(woo){
    const csrf=await page.locator('[name=csrf_token]').inputValue();
    const res=await page.request.post(trace,{form:{csrf_token:csrf,action:'checkout'},maxRedirects:0});
    assert([302,303].includes(res.status()));
    const signed=res.headers().location;
    const wp=(action,env)=>execFileSync('php',['tests/fixtures/affiliate-woo-store.php','private-'+action,signed],{encoding:'utf8',
      env:{...process.env,WP_ENVIRONMENT_TYPE:env,VP3_WOO_REPORT_CONFIG:JSON.stringify({id:store,secret,endpoint})}}).trim();
    assert.equal(wp('denied','production'),'denied');
    const storeSession=await page.context().browser().newContext();
    const host='http://testshop.example:18882';
    try{
      const cookies=JSON.parse(wp('session','staging'));
      await storeSession.addCookies(Object.entries(cookies).map(([name,value])=>({name,value,url:host,httpOnly:true})));
      const checkout=await storeSession.newPage();
      const url=new URL(signed);
      await checkout.goto(host+url.pathname+url.search,{waitUntil:'domcontentloaded'});
      await checkout.getByRole('button',{name:'Complete test checkout'}).click();
      const orderText=await checkout.getByText(/^Test order [0-9]+/).innerText();
      const order=orderText.match(/^Test order ([0-9]+)/)[1];
      assert.equal(wp('checkout','staging'),order);
      let lists=await tray();
      assert(!lists.considering.some(x=>x.private_test));assert(lists.inbox.some(x=>x.private_test&&!x.refunded));
      await checkout.getByRole('button',{name:'Refund test order'}).click();
      await checkout.getByText(/Test order [0-9]+ · Refunded/).waitFor();
      await checkout.getByRole('button',{name:'Resend test report'}).click();
      assert.equal(wp('resend','staging'),order);
    }finally{await storeSession.close();}
    const lists=await tray();assert(lists.inbox.some(x=>x.private_test&&x.refunded));
    await page.reload();await page.getByText(/Full refund/).waitFor();
    console.log('PASS private WooCommerce checkout, signed paid receipt, Inbox, full refund, duplicate retries and production-store denial');
  }
  assert.equal(ledger(),before);
  console.log('PASS actual Zalando shirt photo through Try this on, campaign ranking, single-image private Chat card, Marketing draft handoff, Considering and unchanged production ledgers');
}
