import assert from 'node:assert/strict';
import {execFileSync} from 'node:child_process';

export async function wooJourney({page,shopper,origin,root,store,secret,endpoint,productId,compareCampaign,performanceUrl,metric}) {
  const config=JSON.stringify({id:store,secret,endpoint});
  const wp=(...args)=>execFileSync('php',['tests/fixtures/affiliate-woo-store.php',...args],{
    env:{...process.env,VP3_WOO_REPORT_CONFIG:config},encoding:'utf8'}).trim();
  const receipt=wp('probe');
  await page.goto(origin+'/affiliate-trace.php?store='+store+'&test=1');
  await page.getByText(receipt,{exact:true}).waitFor();

  // Deliver a sponsored placement for the campaign the merchant just created.
  const php=`require 'includes/bootstrap.php';
    $db=db();
    foreach(ad_query($db,'SELECT id,revision FROM vp3_ad_campaigns_v1 WHERE owner_user_id=1') as $row){
       $live=vp3_ad_live($db,vp3_ad_key($row));
       if(($live['store']??null)===getenv('VP3_WOO_STORE'))break;
    }
    if(($live['store']??null)!==getenv('VP3_WOO_STORE'))throw new LogicException('Missing merchant campaign');
    require_once 'includes/ad-topups.php';
    require_once 'includes/ad-budget-alerts.php';
    $deposit=ad_id();
    ad_query($db,'INSERT INTO vp3_ad_deposits(id,brand,amount,live,created_at) VALUES(?,1,100,1,?)',[$deposit,time()]);
    ad_topup_event($db,['type'=>'checkout.session.completed','livemode'=>true,'data'=>['object'=>[
      'metadata'=>['vp3_kind'=>'advertising_funds','vp3_brand'=>'1','vp3_deposit'=>$deposit],'client_reference_id'=>$deposit,
      'payment_intent'=>'pi_woo','id'=>'cs_woo','currency'=>'usd','amount_total'=>100,'mode'=>'payment','payment_status'=>'paid','livemode'=>true]]]);
    ad_recovery_announce($db,current_user(),0,11,time());
    $delivery=ad_tx($db,fn()=>ad_record_delivery($db,$live,['owner_user_id'=>3,'generation_id'=>ad_id()],
        ['advertising_keywords'=>['shirt','private-observation']],true));
    $msg=ad_row($db,'SELECT m.* FROM chat_messages m JOIN vp3_ad_recoveries r ON r.message_id=m.id WHERE r.deposit=?',[$deposit]);
    $view=ad_recovery_history($db,current_user(),0,11,$msg,json_decode($msg['context_json'],true));
    echo json_encode(['path'=>$delivery['url'],'deposit'=>json_decode($view['context_json'],true)['ad_recovery_card']['delivery_deposit']]);`;
  const {path,deposit}=JSON.parse(execFileSync('php',['-r',php],{cwd:root,encoding:'utf8',env:{...process.env,
    ADVERTISING_WEB_DB:root+'/test.sqlite',VP3_WOO_STORE:store}}));
  const detailsUrl=origin+'/ad-delivery.php?deposit='+deposit;
  assert.equal((await shopper.request.get(detailsUrl)).status(),404);
  const click=new URL(path,origin).searchParams.get('p');
  await shopper.goto(origin+'/advertising.php');
  const csrf=await shopper.locator('[name=csrf_token]').first().inputValue();
  await shopper.addScriptTag({url:origin+'/ad-offer-chat.js'});
  await shopper.evaluate(({csrf,saveUrl})=>{
    document.body.innerHTML=window.VP3AdOfferActions(csrf,()=>true)(new URL(saveUrl),{label:'Save to Considering'});
  },{csrf,saveUrl:origin+path.replace('ad-visit.php','ad-offer.php')});
  await shopper.getByRole('button',{name:'Save to Considering'}).click();
  await shopper.getByRole('button',{name:'In Considering'}).waitFor();
  async function tray(bucket){
    await shopper.goto(origin+'/advertising.php');
    await shopper.evaluate(bucket=>{
      document.body.innerHTML='<header class="chat-topbar"></header><div id="rewardTrayList"></div>';
      window.VP3_REWARD_TRAY_V110={endpoint:'tray-test.php',pageBucket:bucket};
    },bucket);
    await shopper.addScriptTag({url:origin+'/reward-tray-v110.js'});
    await shopper.getByRole('heading',{name:'Affiliate shirt'}).waitFor();
    return shopper.locator('#rewardTrayList').getByRole('heading',{name:'Affiliate shirt'}).locator('..');
  }
  await tray('considering');
  await compareCampaign(); // Explicitly publish the Marketing revision AFTER the real shopper saved revision 1.
  await page.goto(performanceUrl);
  assert.deepEqual(await metric('Saved to Considering').allTextContents(),['1','0']);
  assert.deepEqual(await metric('Paid orders').allTextContents(),['0','0']);
  const images=page.getByRole('table').getByRole('img');
  assert.equal(await images.count(),2);
  const pixels=await Promise.all((await images.evaluateAll(nodes=>nodes.map(n=>n.src))).map(async src=>Buffer.from(await (await page.request.get(src)).body())));
  assert(!pixels[0].equals(pixels[1]));
  const shopLink=shopper.getByRole('link',{name:'Shop now'}).and(shopper.locator('[href="'+path+'"]'));
  const redirect=await shopper.request.get(new URL(await shopLink.getAttribute('href'),origin).href,{maxRedirects:0});
  assert.equal(redirect.status(),302);
  const target=new URL(redirect.headers().location);
  assert.equal(target.hostname,'testshop.example');assert.equal(target.searchParams.get('vp3_click'),click);
  // The first click is already recorded under the original limit. Allow delivery of the new revision.
  const campaignId=new URL(performanceUrl).searchParams.get('id');
  execFileSync('php',['-r',`require 'includes/bootstrap.php';$db=db();$id=getenv('VP3_HISTORY_CAMPAIGN');
    $budget=ad_budget_read($db,$id);
    ad_budget_save($db,1,$id,['budget_version'=>$budget['version'],'daily_cap'=>'1.00','lifetime_cap'=>'1.00']);
    $live=vp3_ad_live($db,'ad-'.$id.'-2');
    ad_tx($db,fn()=>ad_record_delivery($db,$live,['owner_user_id'=>3,'generation_id'=>ad_id()],['advertising_keywords'=>['gray']],false));`],
    {cwd:root,env:{...process.env,ADVERTISING_WEB_DB:root+'/test.sqlite',VP3_HISTORY_CAMPAIGN:campaignId}});
  // The disposable WordPress storefront runs on HTTP on a dedicated local port.
  const woo='http://testshop.example:18882';
  const land=await shopper.request.get(woo+'/?p='+productId+'&'+target.searchParams);
  assert(land.ok(),String(land.status()));
  assert((await shopper.context().cookies(woo)).some(cookie=>cookie.name==='vp3_affiliate_click'&&cookie.value===click));
  const api=woo+'/?rest_route=/wc/store/v1/';
  const cart=await shopper.request.get(api+'cart');
  const token=cart.headers()['cart-token'];assert(token,'WooCommerce cart token');
  const headers={'Cart-Token':token};
  async function post(route,data){
    const response=await shopper.request.post(api+route,{headers,data});
    const json=await response.json();assert(response.ok(),JSON.stringify(json));return json;
  }
  await post('cart/add-item',{id:Number(productId),quantity:1});
  const result=await post('checkout',{billing_address:{first_name:'Fixture',last_name:'Shopper',address_1:'1 Test Street',
    city:'Phoenix',state:'AZ',postcode:'85001',country:'US',email:'shopper@example.test'},payment_method:'bacs',payment_data:[]});
  const order=String(result.order_id);assert(Number(order)>0);
  await tray('considering');
  wp('pay',order,click);
  await tray('inbox');await shopper.getByText('Purchased · Network store',{exact:true}).waitFor();
  await page.goto(performanceUrl);
  assert.deepEqual(await metric('Ad spend (USD)').allTextContents(),['$0.25','$0.25']);
  assert.deepEqual(await metric('Paid orders').allTextContents(),['1','0']);
  assert.deepEqual(await metric('Net affiliate commission (USD)').allTextContents(),['$10.00','$0.00']);
  const viewport=page.viewportSize();
  for(const width of [1280,390]){
    await page.setViewportSize({width,height:844});
    await page.goto(detailsUrl);
    await page.getByRole('heading',{name:'Affiliate shirt',exact:true}).waitFor();
    const artwork=page.getByRole('img',{name:/revision 1/});
    const src=await artwork.getAttribute('src');
    assert((await (await page.request.get(new URL(src,origin).href)).body()).equals(pixels[0]));
    const result=label=>page.getByText(label,{exact:true}).locator('..').locator('dd').textContent();
    assert.equal(await result('Render charge'),'$0.25');
    assert.equal(await result('Click charges'),'$0.00');
    assert.equal(await result('Clicks'),'1');
    assert.equal(await result('Saved to Considering'),'Yes');
    assert.equal(await result('Confirmed orders'),'1');
    assert.match(await page.locator('main').innerText(),/Personalized/);
    assert(!((await page.content()).includes('private-observation')));
    assert.equal(await page.locator('img').count(),1);
    assert(await page.evaluate(()=>document.documentElement.scrollWidth<=innerWidth));
    await page.getByRole('link',{name:'View campaign history'}).click();
    const historyUrl=page.url();
    assert.equal((await shopper.request.get(historyUrl)).status(),404);
    assert.equal(await page.getByRole('listitem').count(),2);
    assert(await page.evaluate(()=>document.documentElement.scrollWidth<=innerWidth));
    for(const [index,revision] of [2,1].entries()){
      const row=page.getByRole('listitem').nth(index);
      await row.getByText('Revision '+revision,{exact:true}).waitFor();
      assert.deepEqual(await row.locator('dd').allTextContents(),revision===1?['$0.25','1','Yes','1']:['$0.25','0','No','0']);
      await row.getByRole('link',{name:'View delivery details'}).click();
      const image=page.getByRole('img',{name:new RegExp('revision '+revision)});
      assert((await (await page.request.get(new URL(await image.getAttribute('src'),origin).href)).body()).equals(pixels[revision-1]));
      assert.equal((await shopper.request.get(page.url())).status(),404);
      assert.equal(await result('Confirmed orders'),revision===1?'1':'0');
      await page.getByRole('link',{name:'View campaign history'}).click();
    }
  }
  await page.setViewportSize(viewport);
  console.log('PASS original recovery placement on desktop and phone after version 2 publication and WooCommerce checkout');
  wp('refund',order,click,'25');
  const trace=origin+'/affiliate-trace.php?store='+store+'&q='+order;
  await page.goto(trace);
  await page.getByText(/Partial refund · Order .*Commission \$7.50/).waitFor();
  await page.goto(performanceUrl);
  assert.deepEqual(await metric('Merchandise refunded (USD)').allTextContents(),['$25.00','$0.00']);
  assert.deepEqual(await metric('Net affiliate commission (USD)').allTextContents(),['$7.50','$0.00']);
  wp('refund',order,click,'75');
  await tray('inbox');await shopper.getByText('Refunded · Network store',{exact:true}).waitFor();
  await page.goto(trace);
  for(const stage of ['Sponsored ad rendered','Saved to Considering','Shopper followed the affiliate link','Payment confirmed','Added to Inbox','Full refund']){
    await page.getByRole('listitem').filter({hasText:stage}).waitFor();
  }
  await page.getByText(/Current commission \$0.00/).waitFor();
  await page.goto(performanceUrl);
  assert.deepEqual(await metric('Ad renders').allTextContents(),['1','1']);
  for(const k of ['Clicks','Saved to Considering','Paid orders','Orders with a reported refund'])
    assert.deepEqual(await metric(k).allTextContents(),['1','0']);
  assert.deepEqual(await metric('Merchandise refunded (USD)').allTextContents(),['$100.00','$0.00']);
  assert.deepEqual(await metric('Net affiliate commission (USD)').allTextContents(),['$0.00','$0.00']);
  assert.deepEqual(await metric('Ad click-through rate').allTextContents(),['100.0%','0.0%']);
  assert.deepEqual(await metric('Purchase rate per click').allTextContents(),['100.0%','—']);
  assert(await page.evaluate(()=>document.documentElement.scrollWidth<=innerWidth));
  await page.locator('select[name=a]').selectOption('2');await page.locator('select[name=b]').selectOption('1');
  await page.getByRole('button',{name:'Compare revisions'}).click();
  assert.deepEqual(await metric('Paid orders').allTextContents(),['0','1']);
  await page.getByRole('button',{name:'Review revision 1 with Marketing'}).click();
  await page.getByRole('heading',{name:'Affiliate shirt · Revision 1'}).waitFor();
  console.log('PASS revision 1 save before revision 2 publication, original checkout and partial/full refund attribution, mobile comparison, historical artwork and Marketing review');
  console.log('PASS one sponsored placement, Considering, real WooCommerce Store API checkout, Inbox, partial and full refunds, merchant trace');
}
