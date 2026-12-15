<?php
declare(strict_types=1);

// Reuse signed checkout fixtures. Never contact a payment provider.
(static function()use($pdo,$admin,$buyer,$provider,$disputed,$disputedSession,$dispute,$partial,$partialSession,$product){
    $provider->sessions[$disputedSession]['_disputed']=false;
    $fetch=static function($method,$path,$params=[],$key='')use($provider,$dispute){
        if($path==='disputes/dp_fixture')return ['status'=>'won']+$dispute;
        return $provider($method,$path,$params,$key);
    };
    hsp_deliver($pdo,hsp_event($dispute+['status'=>'won'],'dispute_won','charge.dispute.closed'),$fetch);
    $row=static fn($id)=>vp3_hardware_store_order_row_v1($pdo,$id);
    hsp_check($row($disputed['id'])['payment_status']==='paid','A verified win reopens the paid order');
    hsp_deliver($pdo,hsp_event($dispute,'delayed_dispute','charge.dispute.created'),$fetch);
    hsp_check($row($disputed['id'])['payment_status']==='paid','A late opening event cannot undo a win');
    $id=$partial['id'];$posts=[];
    $gateway=static function($method,$path,$params=[],$key='')use(&$posts,$provider,$partialSession){
        if($method!=='POST'||$path!=='refunds')return $provider($method,$path,$params,$key);
        $posts[]=[$params,$key];
        if(count($posts)===1){
            $provider->sessions[$partialSession]['_refunded']+=$params['amount'];
            throw new RuntimeException('Connection interrupted',503);
        }
        return $params+['id'=>'re_fixture','object'=>'refund','status'=>'succeeded','currency'=>'usd'];
    };
    $info=['id'=>$id,'confirmed'=>true,'expected_revision'=>(int)$row($id)['revision'],'reason'=>'Price adjustment'];
    $money=static fn($op,$d,$who=null)=>vp3_store_money_v6($pdo,$who??$admin,$op,$d,$gateway);
    hsp_reject(fn()=>$money('credit_review',$info+['credit'=>500],$buyer),'Buyer cannot approve a credit',403);
    hsp_reject(fn()=>$money('credit_review',$info+['credit'=>100]),'Stale provider balance denied',409);
    $money('credit_review',$info+['credit'=>500]);
    $unit=array_key_first(vp3_store_pieces_v6($row($id)));
    $refund=['amount'=>100,'unit_id'=>$unit,'request_id'=>hsp_id()]+$info;
    hsp_reject(fn()=>$money('refund_issue',$refund),'Stale revision rejected',409);
    $refund['expected_revision']=(int)$row($id)['revision'];
    hsp_reject(fn()=>$money('refund_issue',['amount'=>5000]+$refund),'Reject refund over item price');
    hsp_reject(fn()=>$money('refund_issue',$refund),'Interrupted refund preserves intent',503);
    $money('refund_check',$refund);
    $money('refund_check',$refund);
    $finance=vp3_store_finances_v6($pdo,$id);
    hsp_check(count($posts)===2&&$posts[0]===$posts[1]&&$finance['refunded']===600&&$finance['refunds'][0]['state']==='succeeded','Retries repeat one refund exactly once');
    hsp_reject(fn()=>$money('refund_issue',['amount'=>101]+$refund),'Request cannot be repurposed',409);
    $later=['request_id'=>hsp_id(),'amount'=>50,'expected_revision'=>(int)$row($id)['revision']]+$refund;
    $unknown=static function($method,$path,$params=[],$key='')use($provider,$partialSession,$later){
        if($path==='refunds'){
            $provider->sessions[$partialSession]['_refunded']+=50;
            throw new RuntimeException('Lost provider receipt',503);
        }
        if(str_starts_with($path,'refunds/'))return ['id'=>substr($path,8),'object'=>'refund','status'=>'succeeded','currency'=>'usd',
            'payment_intent'=>$provider->payment($partialSession)['id'],'amount'=>50,
            'metadata'=>['vp3_refund_id'=>$path==='refunds/re_later'?$later['request_id']:'wrong','vp3_order_id'=>$later['id']]];
        return $provider($method,$path,$params,$key);
    };
    $recover=static fn($d,$op='refund_check')=>vp3_store_money_v6($pdo,$admin,$op,$d+$later,$unknown);
    hsp_reject(fn()=>$recover([],'refund_issue'),'Lost response for delayed refund',503);
    $pdo->prepare('UPDATE vp3_store_refunds_v6 SET created_at=? WHERE id=?')->execute([time()-86400,$later['request_id']]);
    hsp_reject(fn()=>$recover([]),'Expired provider key cannot resend money',409);
    hsp_reject(fn()=>$recover(['receipt'=>'re_other']),'Wrong refund receipt rejected',409);
    $recover(['receipt'=>'re_later']);
    hsp_check(vp3_store_finances_v6($pdo,$id)['refunded']===650&&$provider->sessions[$partialSession]['_refunded']===650,'Late receipt recovers without a second refund');
    $rates=['rates'=>['US'=>['base'=>700,'extra'=>150,'free'=>15000]],'shipping_cents'=>950];
    $items=[['quantity'=>2]];
    hsp_check(vp3_store_freight_v6($rates,'US',$items,9990)===850&&vp3_store_freight_v6($rates,'US',$items,15000)===0
        &&vp3_store_freight_v6($rates,'CA',$items,9990)===950,'Country rate, extra piece, threshold and fallback');
    $sale=hsp_order($pdo,$buyer,$product['id'],2);$id=$sale['id'];
    vp3_hardware_store_checkout_v1($pdo,$buyer,$id,1,$provider);
    $sid=vp3_hardware_store_payment_row_v1($pdo,$id)['session_id'];$provider->paid($sid);
    hsp_deliver($pdo,hsp_event($provider->sessions[$sid],'split_shipment'),$provider);
    $pieces=array_keys(vp3_store_pieces_v6($row($id)));
    $boxes=[['units'=>[$pieces[0]],'tracking'=>'A1'],['units'=>[$pieces[1]],'tracking'=>'A2']];
    $ship=static fn($parts)=>hsp_request($pdo,$admin,'order_update',['id'=>$id,'fulfillment_status'=>'shipped','expected_revision'=>(int)$row($id)['revision'],'packages'=>$parts]);
    hsp_reject(fn()=>$ship([$boxes[0]]),'Missing unit rejected');
    hsp_reject(fn()=>$ship([$boxes[0],['tracking'=>'A2']+$boxes[0]]),'Duplicate item rejected');
    hsp_check(!vp3_store_packages_v6($pdo,$id),'Incomplete shipments roll back');
    $ship($boxes);$packages=vp3_store_packages_v6($pdo,$id);
    $respond=static fn($actor,$package,$response,$extra=[])=>hsp_request($pdo,$actor,'delivery_response',$extra+[
        'id'=>$id,'package'=>$package,'response'=>$response,'expected_revision'=>(int)$row($id)['revision'],'confirmed'=>true]);
    $first=$packages[0]['id'];$second=$packages[1]['id'];$stale=(int)$row($id)['revision'];
    $stranger=['id'=>3,'role'=>'user'];
    hsp_reject(fn()=>$respond($stranger,$first,'received'),'A stranger cannot acknowledge a package',404);
    hsp_reject(fn()=>$respond($admin,$first,'received'),'Admin cannot acknowledge for the customer',404);
    hsp_reject(fn()=>$respond($buyer,hsp_id(),'received'),'Mismatched package',409);
    hsp_reject(fn()=>$respond($buyer,$first,'received',['confirmed'=>false]),'Explicit acknowledgement required');
    $received=$respond($buyer,$first,'received')['order']['confirmation'];
    hsp_check((bool)$received['verified_at']&&$received['shipments'][0]['response']==='received'&&!$received['shipments'][0]['store_confirmed'],'Receipt and carrier state are independent');
    hsp_reject(fn()=>$respond($buyer,$first,'received'),'Duplicate receipt rejected',409);
    hsp_reject(fn()=>$respond($buyer,$second,'missing',['expected_revision'=>$stale]),'Stale delivery report',409);
    $respond($buyer,$second,'missing');
    hsp_check(vp3_store_open_deliveries_v1($pdo)===['count'=>1,'orders'=>[$id]],'Store can find the affected order');
    hsp_reject(fn()=>$respond($buyer,$second,'resolved',['note'=>'x']),'Only store staff resolve reports',403);
    hsp_reject(fn()=>$respond($admin,$second,'resolved'),'Resolution requires a note');
    $respond($admin,$second,'resolved',['note'=>'Buyer located package']);
    hsp_check(vp3_store_open_deliveries_v1($pdo)['count']===0&&$row($id)['fulfillment_status']==='shipped','Resolution clears queue without closing shipment');
    $deliver=static fn($n)=>hsp_request($pdo,$admin,'package_delivered',['id'=>$id,'package'=>$packages[$n]['id'],'confirmed'=>true,'expected_revision'=>(int)$row($id)['revision']]);
    $deliver(1);
    hsp_check($row($id)['fulfillment_status']==='shipped','One arrival cannot close the order');
    hsp_reject(fn()=>$deliver(1),'Already confirmed package rejected',409);
    $deliver(0);
    hsp_check($row($id)['fulfillment_status']==='completed','Both arrivals close the order');
    $confirm=$respond($buyer,$second,'received')['order']['confirmation'];
    hsp_check($confirm['shipments'][1]['store_confirmed']&&$confirm['shipments'][1]['response']==='received','Both kinds of delivery confirmation persist');
    $respond($buyer,$first,'damaged',['note'=>'Box dented']);
    $respond($admin,$first,'resolved',['note'=>'Buyer confirmed contents intact']);
    hsp_check(vp3_store_open_deliveries_v1($pdo)['count']===0,'Damage after arrival can be resolved');
    $cost=hsp_request($pdo,$admin,'sales_costs',['id'=>$id])['record'];
    hsp_check(isset($cost['items'][$product['id']]),'Verified shipped components accept actual unit costs');
    $save=['id'=>$id,'revision'=>0,'source_revision'=>$cost['source_revision'],'values'=>[
        'unit_costs'=>[$product['id']=>1100],'labor'=>300,'fees'=>150,'postage'=>600]+$cost['values']];
    hsp_request($pdo,$admin,'sales_costs_save',$save);
    $read=hsp_request($pdo,$admin,'sales_report',['mode'=>'live','kind'=>'accessory','product'=>$product['id']])['report'];
    $orders=array_values(array_filter($read['orders'],static fn($o)=>$o['id']===$id));
    hsp_check(count($orders)===1&&$orders[0]['metrics']['units']===2,'Two package deliveries count as a single order');
    $record=$orders[0]['metrics'];
    hsp_check($record['goods']===2200&&$record['expenses']===3250&&$record['profit']===9990+$row($id)['shipping_cents']-3250,'Component costs, shipping and fees reconcile');
    hsp_check(!str_contains(json_encode($read),'@')&&!str_contains(json_encode($read),'tracking_number'),'Dashboard omits addresses and tracking');
    hsp_check(!str_contains(json_encode(hsp_request($pdo,$buyer,'order_get',['id'=>$id])),'unit_costs'),'Customer receipt excludes internal costs');
})();
