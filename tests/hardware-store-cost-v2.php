<?php
declare(strict_types=1);
// Runs at the end of the Store suite on both database drivers.
(static function(PDO $pdo,array $admin,array $buyer,array $other):void{
    $today=gmdate('Y-m-d');
    $id=hs_id(8080);$buyerId=hs_id(8081);
    $build=vp3_hardware_save_v1($pdo,$admin,$id,0,hs_draft());
    vp3_hardware_save_v1($pdo,$buyer,$buyerId,0,hs_draft());
    $request=static fn($user,$action,$key,$data=[])=>vp3_hardware_request_v1($pdo,$user,$data+[
        'action'=>'cost_'.$action,'id'=>$key,'owner_id'=>$user['id'],'expected_revision'=>1])['plan'];
    $cost=static fn($action,$data=[])=>$request($admin,$action,$id,$data);
    $private=static fn($action,$data=[])=>$request($buyer,$action,$buyerId,$data);
    $pdo->exec('DROP TABLE vp3_hardware_plans_v2');
    hs_check(!vp3_hardware_builds_ready_v1($pdo)&&vp3_hardware_builds_ready_v1($pdo,false),'Pre-upgrade builds remain accessible and the new table is detected as missing');
    hs_denied(503,fn()=>$cost('load'),'Estimates explain required upgrade');
    vp3_hardware_builds_install_v1($pdo);
    $plan=$cost('load');
    hs_check($plan['revision']===0&&!$plan['matches']&&$plan['can_create'],'A new build has no saved estimate');
    hs_check(array_column($plan['bom'],'key')===['board','battery','speaker','data','supply'],'Audio list uses the canonical board, inputs and cables');
    hs_check($plan['bom'][3]['count']===2&&$plan['totals']['unit']===null&&$plan['totals']['profit']===null,'Incomplete estimates never treat missing parts as free');
    hs_denied(403,fn()=>$cost('load',['owner_id'=>2]),'Changed page owner rejected');
    hs_denied(404,fn()=>$request($other,'load',$buyerId),'Estimates are private');
    $GLOBALS['participant']=['owner_user_id'=>2];hs_denied(403,fn()=>$private('load'),'Participant blocked');$GLOBALS['participant']=null;
    hs_denied(403,fn()=>$private('draft'),'Buyer cannot create catalog entries');
    hs_check(!$private('load')['can_create'],'No admin privileges on a buyer build');
    $GLOBALS['enabled']=false;
    hs_check(!$cost('load')['store_enabled']&&$cost('load')['bom'][0]['offers']===[],'Store off excludes its offers');
    hs_denied(403,fn()=>$cost('draft'),'Cannot create a draft with Store off');$GLOBALS['enabled']=true;
    $quote=['supplier'=>'Private test vendor','sku'=>'PRIVATE-COST','price'=>500,'stock'=>80,'freight'=>0,'date'=>$today,'url'=>'https://supplier.example.test/part'];
    $in=array_replace($plan['inputs'],['units'=>10,'budget'=>7500,'retail'=>14900,'minutes'=>15,'hourly'=>2000,'packaging'=>200,'shipping'=>300,
        'setup'=>10000,'fee_bps'=>290,'fixed_fee'=>30,'margin_bps'=>3000]);
    foreach($in['lines'] as &$line){$line['source']='quote-0';$line['quotes']=[$quote];}unset($line);
    $review=static fn($input,$version=0)=>$cost('review',['plan_revision'=>$version,'inputs'=>$input]);
    $r=$review($in);$t=$r['totals'];
    hs_check($t['parts_batch']===30000&&$t['assembly_each']===500&&$t['batch']===50000&&$t['unit']===5000,'Six parts per unit, assembly, outbound shipping, packaging and once-only setup');
    hs_check($t['budget_left']===2500&&$t['processing_each']===462&&$t['profit']===9438&&$t['profit_batch']===94380&&$t['margin_bps']===6334,'Margin calculations include payment fees');
    hs_check($t['break_even']===5180&&$t['target_price']===7496,'Prices for zero profit and 30% margin');
    hs_check($review(['retail'=>4100,'budget'=>3500]+$in)['totals']['profit']<0&&$review(['budget'=>3500]+$in)['totals']['budget_left']<0,'Loss and overrun are visible');
    hs_check($review(['retail'=>0]+$in)['totals']['profit']===null,'Zero retail means undecided');
    $variant=$in;$variant['lines']['board']=['source'=>'auto','quotes'=>[$quote,['price'=>450,'freight'=>501]+$quote]];
    $best=$private('review',['inputs'=>$variant,'plan_revision'=>0]);
    hs_check($best['bom'][0]['selected']==='quote-0'&&$best['bom'][0]['cost']===5000,'Rank full lots including freight');
    $variant['lines']['board']['quotes'][1]['freight']=100;
    hs_check($private('review',['inputs'=>$variant,'plan_revision'=>0])['bom'][0]['selected']==='quote-1','Less expensive landed alternative wins');
    foreach([['stock',9,'Short by 1'],['stock',null,'Confirm stock'],['date',gmdate('Y-m-d',time()-31*86400),'Recheck date']] as [$key,$v,$problem]){
        $bad=$in;$bad['lines']['board']['quotes'][0][$key]=$v;$out=$review($bad);
        hs_check($out['bom'][0]['reason']===$problem&&$out['totals']['missing']===1&&$out['totals']['break_even']===null,$problem);
    }
    foreach([['stock',-1],['price',0],['date','2000-02-31'],['date','2099-12-31'],['url','javascript:invalid'],['url','https://user:secret@example.test/']] as [$key,$v]){
        $bad=$in;$bad['lines']['board']['quotes'][0][$key]=$v;
        hs_denied(0,fn()=>$review($bad),'Quote validation '.$key);
    }
    hs_denied(0,fn()=>$review(['units'=>0]+$in),'Require a positive batch');
    hs_denied(0,fn()=>$review(['fee_bps'=>1000,'margin_bps'=>9000]+$in),'Impossible margin rejected');
    hs_denied(0,fn()=>$review(['lines'=>['data'=>['quantity'=>1]]]),'Cannot omit a required lead');
    hs_denied(0,fn()=>$review(['lines'=>['extra'=>[]]]),'Cannot introduce fake BOM lines');
    hs_denied(0,fn()=>$review(['lines'=>['board'=>['quotes'=>array_fill(0,5,$quote)]]]),'Private quote limit');
    hs_denied(0,fn()=>$review(['profit'=>999]),'Forged total rejected');
    $save=['plan_revision'=>0,'inputs'=>$in,'review'=>$r['review']];
    hs_denied(409,fn()=>$cost('save',['review'=>'fake']+$save),'Forged review');
    $saved=$cost('save',$save);
    hs_check($saved['matches']&&$saved['revision']===1&&$cost('save',$save)['revision']===1,'Retry after lost response is safe');
    vp3_hardware_builds_install_v1($pdo);
    hs_check($cost('load')['inputs']===$r['inputs']&&$cost('load')['matches'],'Reload after repeat schema upgrade');
    hs_denied(409,fn()=>$review($variant),'Stale tab rejected');
    $draft=['plan_revision'=>1,'review'=>$saved['review'],'title'=>'Test product','description'=>'Manual review required.','approved'=>true];
    hs_denied(0,fn()=>$cost('draft',['approved'=>false]+$draft),'Explicit approval required');
    hs_denied(0,fn()=>$cost('draft',['status'=>'published']+$draft),'Cannot publish via pricing');
    $pdo->exec("UPDATE users SET role='user' WHERE id=1");
    hs_denied(403,fn()=>$cost('draft',$draft),'Revoked admin cannot create');
    $pdo->exec("UPDATE users SET role='admin' WHERE id=1");
    $product=$cost('draft',$draft)['product_id'];
    $row=vp3_hardware_store_product_row_v1($pdo,$product);
    hs_check($row['kind']==='manufactured'&&$row['status']==='draft'&&!$row['ready']&&$row['stock_on_hand']===null&&$row['availability']==='quote','New product is private, unstocked and unavailable');
    hs_check((int)$row['price_cents']===14900&&count(json_decode($row['bom_json'],true))===5&&!str_contains(json_encode($row),'PRIVATE-COST'),'Only reviewed product data leaves the estimate');
    hs_check($cost('draft',['title'=>'Do not overwrite']+$draft)['product_id']===$product&&vp3_hardware_store_product_row_v1($pdo,$product)===$row,'One linked product per build, no overwrite');
    // Real catalog state, including a reservation and a supplier entry with weak evidence.
    [$parts]=vp3_cost_components_v2($build);$board=$parts['board']['product_id'];
    $boardRow=vp3_hardware_store_product_row_v1($pdo,$board);
    $details=vp3_hardware_store_details_view_v2($boardRow,true);
    $offer=['supplier'=>'Private catalog supplier','sku'=>'CONFIDENTIAL-SOURCE','url'=>'https://example.test/vendor','currency'=>'usd','unit_price_cents'=>555,'stock_quantity'=>10,'checked_at'=>$today,'availability'=>'in_stock','evidence'=>'page'];
    $details['supplier_offers']=[$offer,['unit_price_cents'=>50,'evidence'=>'search_index']+$offer];
    $stmt=$pdo->prepare("UPDATE vp3_hardware_store_products_v1 SET details_json=?,status='published',availability='in_stock',ready=1,price_cents=789,stock_on_hand=13,stock_reserved=3 WHERE id=?");
    $stmt->execute([json_encode($details),$board]);
    $auto=['units'=>10,'lines'=>['board'=>['source'=>'auto']]];
    $adminOffers=$review($auto,1)['bom'][0]['offers'];
    hs_check(count($adminOffers)===3&&$adminOffers[0]['price']===555&&$adminOffers[2]['reason']==='Verify source','Review direct supplier pages ahead of weaker evidence');
    $checkStock=['inputs'=>$auto,'plan_revision'=>0];
    $forBuyer=$private('review',$checkStock);
    hs_check($forBuyer['bom'][0]['cost']===7890&&$forBuyer['bom'][0]['offers'][0]['stock']===10&&
        !str_contains(json_encode($forBuyer),'CONFIDENTIAL-SOURCE'),'Net stock and current price are visible without exposing private admin pricing');
    $pdo->prepare('UPDATE vp3_hardware_store_products_v1 SET price_cents=999 WHERE id=?')->execute([$board]);
    hs_denied(409,fn()=>$private('save',$checkStock+['review'=>$forBuyer['review']]),'Catalog price changed after review');
    hs_check($private('review',$checkStock)['bom'][0]['cost']===9990,'Fresh review reads the new price');
    $pdo->prepare('UPDATE vp3_hardware_store_products_v1 SET stock_reserved=4 WHERE id=?')->execute([$board]);
    hs_check($private('review',$checkStock)['bom'][0]['reason']==='Short by 1','Reservations reduce available stock');
    $pdo->prepare("UPDATE vp3_hardware_store_products_v1 SET status='archived' WHERE id=?")->execute([$board]);
    hs_check(!$private('review',$checkStock)['bom'][0]['offers'],'Archived source disappears');
    $changed=hs_draft();$changed['configuration']=array_replace($changed['configuration'],['board'=>'s31','camera'=>false,'lcd'=>true]);
    $changed['configuration']['custom_components'][]=['id'=>hs_id(8090),'name'=>'Pressure sensor','category'=>'sensor','sdk_change_required'=>true];
    $changed['homeserver_required']=true;$changed['service_mode']='custom_sdk';
    vp3_hardware_save_v1($pdo,$admin,$id,1,$changed);
    hs_denied(409,fn()=>$cost('draft',$draft),'Stale build revision blocks draft');
    $later=$cost('load',['expected_revision'=>2]);
    hs_check(!$later['matches']&&$later['previous_build']===1&&$later['inputs']['lines']['board']['quotes']===[]&&$later['inputs']['lines']['speaker']['quotes']==[$quote],'Only identical parts retain quotes on revision');
    $codes=array_column($later['checks'],'code');
    foreach(['fitted_camera','battery','sdk_work','bridge','part-'.hs_id(8090),'bench'] as $key)hs_check(in_array($key,$codes,true),'Compatibility finding '.$key);
    $items=array_column($later['bom'],null,'key');
    hs_check($items['lcd']['cost']===0&&$items['camera']['included']==='board','Bundled extras never double counted');
    $revised=$later['inputs'];foreach($later['bom'] as $part)if(!$part['included'])$revised['lines'][$part['key']]=['source'=>'quote-0','quotes'=>[$quote]];
    $params=['expected_revision'=>2,'plan_revision'=>1,'inputs'=>$revised];
    $priced=$cost('review',$params);$cost('save',$params+['review'=>$priced['review']]);
    hs_denied(409,fn()=>$cost('draft',['expected_revision'=>2,'plan_revision'=>2,'review'=>$priced['review']]+$draft),'Blocked incompatibility prevents handoff');
    vp3_hardware_request_v1($pdo,$admin,['id'=>$id,'expected_revision'=>2,'archived'=>true,'action'=>'archive']);
    hs_denied(409,fn()=>$cost('load',['expected_revision'=>3]),'Archived designs cannot be priced');
})($pdo,$admin,$buyer,$other);
