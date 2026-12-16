<?php
declare(strict_types=1);

// Exercise real delivered placements, image references and phone projections before the paid order.
(function()use($pdo,$user,$mid,$call,$run,$tick,$render,$choices,$balance,$brand,$design,$original,$phone){
    vp3_shopping_install($pdo);
    $before=$balance();
    $base=['revision'=>'1','sku'=>'BL-L','size_label'=>'Large','color_label'=>'Blue','style_label'=>'Classic',
        'regular'=>'89.99','stock'=>'0','availability'=>'listed','store_variant'=>'blue-l'];
    $save=static fn($fields,$owner=2,$photo=null)=>vp3_option_save($pdo,$owner,$brand['id'],$fields+$base,$photo);
    denyTry(fn()=>$save([],1),'only the campaign owner can add product options');
    foreach([['revision'=>'2'],['stock'=>'-1'],['promo'=>'90'],['regular'=>'9e1'],['store_variant'=>'https://other.example/']] as $fields)
        denyTry(fn()=>$save($fields),'invalid revision, inventory, price or destination rejected');
    $id=$save([],2,$design);
    denyTry(fn()=>$save([]),'duplicate SKU cannot replace an existing option');
    $alt=$save(['sku'=>'RD-M','store_variant'=>'red-m','color_label'=>'Red','size_label'=>'Medium','stock'=>'1','regular'=>'77']);
    $offer=$call('try_on_offer',['message'=>$mid]);
    expectTry(count($offer['options'])===2&&$offer['options'][0]['id']===$id&&!$offer['options'][0]['available']
        &&!isset($offer['options'][0]['stock'],$offer['options'][0]['store_variant']),'exact options and public availability omit merchant inventory and routing keys');
    $request=['message'=>$mid,'option'=>$id,'option_version'=>1];
    denyTry(fn()=>$call('try_on_option',['option'=>ad_id()]+$request),'foreign SKU cannot be attached to a placement');
    $choice=$call('try_on_option',$request);
    $asset=$choice['product_asset'];
    expectTry($asset!==$offer['product_asset']&&$choice['option']['photo']&&$choice['option']['history'][0]['price']===8999,
        'merchant option artwork and initial price reach the shopper');
    $ref=static fn($id)=>['kind'=>'media','id'=>$id,'revision'=>vp3_image_reference_source_v1($pdo,$user,$id)['revision']];
    $fit=static fn($option,$asset)=>$run(['product'=>$ref($asset),'portrait'=>$choices[1],'confirmed'=>true,'request'=>ad_id(),
        'offer_message'=>$mid,'option'=>$option,'option_version'=>1]);
    denyTry(fn()=>$fit($id,$offer['product_asset']),'cannot substitute the wrong option photo');
    $early=$call('try_on_watch',['asset'=>0,'target'=>'50','version'=>'','option'=>$alt]+$request)['watch'];
    $history=static fn()=>$call('try_on_history',['library'=>true])['previews'];
    foreach([[$alt,$offer['product_asset']],[$id,$asset]] as [$option,$product]){
        expectTry($tick($fit($option,$product),$render)['status']==='completed'&&$history()[0]['offer']['option']['id']===$option,
            'one approved portrait produces a distinct fitting bound to the correct option');
    }
    [$look,$other]=$history();
    expectTry($call('try_on_watches')['watches'][0]['look']['id']===$other['id'],'a product watch follows the first matching private fitting');
    $call('try_on_unwatch',$early);
    $edit=$call('try_on_edit',['id'=>$look['id'],'version'=>$look['version'],'name'=>'Blue','favorite'=>true,'notes'=>'']);
    $fields=['asset'=>$look['id'],'target'=>'75','version'=>'']+$request;
    denyTry(fn()=>$call('try_on_watch',['asset'=>$other['id']]+$fields),'a watch cannot be moved to another variant');
    denyTry(fn()=>$call('try_on_option_shop',$request),'sold out options cannot open checkout');
    // The Chat option picker submits asset 0 even if a matching fitting already exists.
    $pdo->beginTransaction();
    try{
        $pick=$call('try_on_picks',['query'=>'blue large','budget'=>'74.99','watch'=>true])['picks'][0];
        $fromChat=$call('try_on_watch',['asset'=>0,'target'=>'74.99','version'=>'','message'=>$pick['message'],
            'option'=>$pick['option']['id'],'option_version'=>$pick['option']['version']])['watch'];
        expectTry($fromChat['asset']===$look['id'],'a watch started in Chat finds the existing fitting for this exact option');
        $save(['option_id'=>$id,'option_version'=>1,'stock'=>'1','promo'=>'75']);
        expectTry(!$call('try_on_watches')['watches'][0]['watch']['met'],'under $75 excludes exactly $75');
        $save(['option_id'=>$id,'option_version'=>2,'stock'=>'0']);
        $save(['option_id'=>$id,'option_version'=>3,'stock'=>'1','promo'=>'69']);
        $hit=$call('try_on_watches')['watches'][0];
        $alert=vp3_phone_agent_source_resolve_v1($pdo,$user,7,'shopping_watch',$fromChat['ref'],time());
        expectTry($alert['target']['watch_ref']===$hit['watch']['ref']&&$hit['look']['id']===$look['id']
            &&$hit['option']['price']===6900&&$balance()===$before,'a qualifying restock opens the saved fitting without a new debit');
    }finally{$pdo->rollBack();}
    $pdo->beginTransaction();
    try{
        $call('try_on_remove',['id'=>$look['id'],'version'=>$edit['version']]);
        $unbound=$call('try_on_watch',['asset'=>0]+$fields)['watch'];
        expectTry($unbound['asset']===0,'removed fittings and different variants cannot be linked to a new watch');
    }finally{$pdo->rollBack();}
    $watch=$call('try_on_watch',$fields)['watch'];
    denyTry(fn()=>$call('try_on_watch',$fields),'two devices cannot overwrite a newer watch');
    $read=static fn()=>$call('try_on_watches')['watches'][0];
    $source=static fn()=>vp3_phone_agent_source_resolve_v1($pdo,$user,7,'shopping_watch',$watch['ref'],time());
    $update=static fn($v,$stock,$promo='')=>$save(['option_id'=>$id,'option_version'=>$v,'stock'=>$stock,'promo'=>$promo]);
    expectTry(!$source()&&$read()['look']['id']===$look['id']&&$read()['watch']['target']===7500,'private target and fitting persist before qualification');
    $update(1,'1');
    expectTry(!$source(),'restock above the target stays quiet');
    denyTry(fn()=>$update(1,'9'),'stale merchant edits do not overwrite newer inventory');
    $update(2,'2','75');
    $ready=$source();
    expectTry($ready&&str_contains($ready['summary'],'$75.00')&&$ready['target']['watch_ref']===$watch['ref']
        &&$ready['conversation_id']===11&&$ready['source_kind']==='shopping_watch','target crossing creates an exact private phone alert with current price');
    $detail=vp3_phone_agent_source_detail_v1($pdo,$user,7,'shopping_watch',$watch['ref'],time(),$ready['source_revision']);
    expectTry($detail['text']===$ready['summary']&&!$detail['truncated'],'phone detail contains the current price without disclosing notes or merchant secrets');
    $update(3,'3','65');
    $update(4,'3','65');
    expectTry($source()['source_revision']===$ready['source_revision']&&count($read()['option']['history'])===4,
        'one alert per qualifying period and no duplicate snapshots for unchanged saves');
    $update(4,'0','65');
    expectTry(!$source()&&!$read()['watch']['met'],'stock loss retires pending alerts');
    $update(5,'1','64.99');
    expectTry($source()['source_revision']!==$ready['source_revision']&&str_contains($source()['summary'],'Back in stock'),
        'restock at the requested price creates a new alert');
    denyTry(fn()=>$call('try_on_option_shop',$request),'old price cannot initiate a store click');
    $picks=$call('try_on_picks',['budget'=>'65','query'=>'blue'])['picks'];
    expectTry(count($picks)===1&&$picks[0]['option']['id']===$id&&str_contains($picks[0]['why'],'favorite')&&
        !$call('try_on_picks',['budget'=>'64.98'])['picks'],'shopping agent explains a favorite match and enforces the exact budget');
    $phone($mid,'mute');
    expectTry(!$source()&&!$call('try_on_picks')['picks']&&$read()['unavailable'],'dismissal suppresses recommendations and pending watch details');
    $phone($mid,'undo');
    expectTry($balance()===$before,'watching, fitting and recommendations never charge the advertiser');
    $pdo->beginTransaction();
    try{
        $link=$call('try_on_shop',['id'=>$look['id'],'option_version'=>6])['destination'];
        expectTry($link===ad_affiliate_destination($brand['affiliate_url'],'variant','blue-l')&&
            $call('try_on_option_shop',['option_version'=>6]+$request)['destination']===$link&&$balance()===$before-45,
            'two explicit Buy Now actions retain original attribution and charge one click');
    }finally{$pdo->rollBack();}
    $stopped=$call('try_on_unwatch',$watch)['watch'];
    expectTry(!$source()&&!$call('try_on_watches')['watches'],'stopping an alert invalidates its deep link');
    $call('try_on_watch',['target'=>'','version'=>$stopped['version'],'option_version'=>6]+$fields);
    $update(6,'0');$update(7,'1');
    expectTry(str_contains($source()['summary'],'Back in stock'),'blank target supports stock-only alerts');
    $call('try_on_remove',['id'=>$look['id'],'version'=>$edit['version']]);
    expectTry(!$source()&&!$call('try_on_watches')['watches'],'removing a fitting stops its private watch');
})();
