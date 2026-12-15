<?php
declare(strict_types=1);

// Continue the real sponsored-card fixture before its paid order arrives.
(function()use($pdo,$user,$original,$mid,$call,$run,$tick,$render,$choices,$newProduct,$phone,$balance,$brand){
    vp3_looks_install($pdo); // Upgrades are repeatable.
    $before=$balance();
    $asset=$original['creative'];
    $ref=['kind'=>'media','id'=>$asset,'revision'=>vp3_image_reference_source_v1($pdo,$user,$asset)['revision']];
    $request=static fn($product)=>['product'=>$product,'portrait'=>$choices[1],'confirmed'=>true,'request'=>ad_id(),
        'details'=>'Blue cup','offer_message'=>$mid];
    $history=static fn()=>$call('try_on_history',['library'=>true]);
    $metrics=static fn()=>ad_revision_performance($pdo,2,$brand['id'],1);
    denyTry(fn()=>$run($request($newProduct())),'an unrelated product cannot acquire the advertised shopping link');
    $first=$request($ref);
    $queued=$run($first);
    expectTry($run($first)['id']===$queued['id']&&$metrics()['fittings']===0,'queued previews and retries are not conversions');
    expectTry($tick($queued,$render)['status']==='completed','a sponsored product can create a private fitting');
    $a=$history()['previews'][0];
    expectTry($a['offer']['product']===$brand['product']&&$a['offer']['brand']===$brand['brand']
        &&$a['offer']['saved']==='In Considering'&&$a['offer']['thumbnail']&&!isset($a['offer']['destination']),
        'gallery resolves exact original product, thumbnail and save status without visiting a store');
    $second=$run($request($ref));$tick($second,$render);
    $b=$history()['previews'][0];
    expectTry($a['id']!==$b['id']&&$a['name']==='Blue cup'&&!$a['favorite'],'two fittings for one product remain distinct');
    $edit=['id'=>$a['id'],'version'=>$a['version'],'name'=>'Blue jacket','notes'=>'private note <b>','favorite'=>true];
    $version=$call('try_on_edit',$edit)['version'];
    $look=$history()['previews'][1];
    expectTry($look['favorite']&&$look['name']==='Blue jacket'&&$look['notes']==='private note <b>'&&$version===$look['version'],
        'private favorites, names and notes survive another read');
    denyTry(fn()=>$call('try_on_edit',$edit),'a stale tab cannot overwrite private notes');
    denyTry(fn()=>$call('try_on_edit',['id'=>$asset,'version'=>'']+$edit),'the ad creative itself cannot become a look');
    denyTry(fn()=>$call('try_on_pair',['ids'=>[$a['id'],$a['id']],'version'=>'']),'cannot compare a fitting to itself');
    $selection=['ids'=>[$a['id'],$b['id']],'version'=>''];
    $pair=$call('try_on_pair',$selection)['pair'];
    expectTry($history()['pair']===$pair&&$pair['ids']===$selection['ids'],'comparison resumes from the database in the original left and right order');
    denyTry(fn()=>$call('try_on_pair',$selection),'stale comparison save cannot replace a newer selection');
    $tray=static fn()=>array_values(array_filter(ad_inbox_offers($pdo,1,'considering'),static fn($row)=>$row['brand']===$brand['brand']));
    $entry=$tray()[0];
    expectTry($entry['thumbnail']===$a['offer']['thumbnail']&&$entry['fittings']===[$b['url'],$a['url']]&&$entry['shop_url']===url('/ad-visit.php?p='.$original['id']),
        'Considering shows product art, both private fittings and the original shop link');
    denyTry(fn()=>ad_remove_considering($pdo,2,$original['id']),'another shopper cannot remove a saved item');
    ad_remove_considering($pdo,1,$original['id']);ad_remove_considering($pdo,1,$original['id']);
    expectTry(!$tray()&&$history()['previews'][0]['offer']['saved']==='','removing twice hides one item and resets the save control');
    expectTry($call('try_on_save_offer',['id'=>$a['id']])['offer']['saved']==='In Considering'&&count($tray())===1,
        'saving again restores the existing bookmark');
    $report=$metrics();
    expectTry($report['fittings']===2&&$report['tried']===1&&$report['tried_saved']===1&&$report['tried_purchased']===0
        &&$report['fitting_rate']===0&&$report['saves']===1&&$report['clicks']===0&&$balance()===$before,
        'revisiting and re-saving two previews count one tried offer, one save and zero new debits');
    expectTry(ad_revision_performance($pdo,1,$brand['id'],1)['fittings']===0&&ad_revision_performance($pdo,2,$brand['id'],2)['fittings']===0
        &&!isset(ad_revision_performance($pdo,2,$brand['id'],1,$original['id'])['fittings'])
        &&!str_contains(json_encode(ad_performance_display($report)),'private note'),'other brands, revisions and individual delivery reports reveal no fitting data');
    // Exercise the real checkout redirect, then roll it back to isolate the surrounding ledger assertions.
    $pdo->beginTransaction();
    try{
        foreach([1,2] as $tap)expectTry($call('try_on_shop',['id'=>$b['id']])['destination']===$brand['affiliate_url']
            &&$balance()===$before-45,'Shop the Look preserves the original affiliate URL and charges only once on tap '.$tap);
    }finally{$pdo->rollBack();}
    $phone($mid,'mute');
    expectTry(!$history()['previews'][0]['offer']&&$tray()[0]['shop_url']===null,'dismissal disables shopping without losing the private look');
    denyTry(fn()=>$call('try_on_shop',['id'=>$a['id']]),'stale shop button cannot open a dismissed offer');
    $settings=$call('try_on_preferences');
    $dismissed=$settings['dismissed'][0];
    expectTry(str_contains($dismissed['label'],$brand['product'])&&!$call('try_on_restore',$dismissed)['dismissed'],
        'the shopper can review and restore their dismissed campaigns');
    denyTry(fn()=>$call('try_on_restore',$dismissed),'stale restoration is rejected');
    $call('try_on_remove',['id'=>$a['id'],'version'=>$version]);
    expectTry(!$history()['pair']['ids']&&!in_array($a['id'],array_column($call('try_on_history')['previews'],'id'),true)
        &&$tray()[0]['fittings']===[$b['url']]&&$metrics()['fittings']===2&&vp3_look_photo($user,$a['id'])===$a['url'],
        'removal unpins a pair and hides the look everywhere without erasing Chat media or historical totals');
    denyTry(fn()=>$call('try_on_shop',['id'=>$a['id']]),'removed looks cannot initiate checkout');
})();
