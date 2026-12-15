<?php
declare(strict_types=1);

/** SKU movement and estimates. Private production costs stay with the producer. */
function vp3_dispatch_insights_v4(PDO $pdo,array $user):array
{
    vp3_hardware_store_scope_v1($pdo,$user,true);
    if(!vp3_hardware_builds_ready_v1($pdo,true,false)||!vp3_production_ready_v3($pdo))return [];
    require_once __DIR__.'/hardware-builds-production-v3.php';
    $list=vp3_dispatch_rows_v4($pdo,"SELECT p.id,p.title,p.sku,p.status,p.stock_on_hand,p.stock_reserved,p.updated_at,s.owner_user_id,
        t.minimum_qty,t.target_qty,t.revision FROM vp3_hardware_store_products_v1 p
        JOIN vp3_hardware_plans_v2 s ON s.product_id=p.id LEFT JOIN vp3_hardware_reorder_v4 t ON t.product_id=p.id
        WHERE p.kind='manufactured' AND p.status<>'archived' ORDER BY p.title,p.id");
    if(!$list)return [];
    $data=[];$batches=[];
    foreach($list as $r){
        $free=max(0,(int)$r['stock_on_hand']-(int)$r['stock_reserved']);
        $low=$r['minimum_qty']===null?$free===0&&$r['status']==='published':$free<=(int)$r['minimum_qty'];
        $data[$r['id']]=['id'=>$r['id'],'title'=>$r['title'],'sku'=>$r['sku'],'stock'=>(int)$r['stock_on_hand'],
            'reserved'=>(int)$r['stock_reserved'],'free'=>$free,'low'=>$low,'minimum'=>(int)$r['minimum_qty'],
            'target'=>$r['target_qty']===null?null:(int)$r['target_qty'],'revision'=>(int)$r['revision'],
            'reorder'=>($low&&$r['target_qty']!==null)?max(0,(int)$r['target_qty']-$free):0,
            'service_orders'=>[],'released'=>0,'assigned'=>0,'sold'=>0,'pending'=>0,'cases'=>0,'replaced'=>0,'excluded'=>0,
            'gross'=>0,'fees'=>0,'cost'=>0,'run_cost'=>0,'known'=>(int)$r['owner_user_id']===(int)$user['id'],
            'updated'=>(int)$r['updated_at']];
    }
    $lots=vp3_dispatch_rows_v4($pdo,"SELECT batch_id,product_id,COUNT(*) AS qty FROM vp3_hardware_quality_v3
        WHERE result='pass' AND released_at IS NOT NULL GROUP BY batch_id,product_id");
    foreach($lots as $lot){
        $id=$lot['product_id'];if(!isset($data[$id]))continue;
        $data[$id]['released']+=(int)$lot['qty'];
        if(!$data[$id]['known'])continue;
        $b=vp3_dispatch_rows_v4($pdo,'SELECT specification_json,work_json FROM vp3_hardware_batches_v3 WHERE id=? AND owner_user_id=?',
            [$lot['batch_id'],$user['id']])[0]??null;
        if(!$b){$data[$id]['known']=false;continue;}
        $spec=json_decode($b['specification_json'],true,40,JSON_THROW_ON_ERROR);
        $cost=vp3_production_financials_v3($spec,json_decode($b['work_json'],true,40,JSON_THROW_ON_ERROR));
        if($cost['cost_per_pass']===null){$data[$id]['known']=false;continue;}
        $data[$id]['run_cost']+=$cost['actual'];
        $batches[$lot['batch_id']]=[$cost['cost_per_pass'],$spec['costs']['fee_bps'],$spec['costs']['fixed_fee']];
    }
    require_once __DIR__.'/hardware-owned-v1.php';
    if(!vp3_hardware_owned_ready_v1($pdo))throw new RuntimeException('Run Database Upgrade for the purchased unit register.',503);
    $records=$pdo->query("SELECT d.product_id,d.batch_id,d.replacement,d.service,d.updated_at,d.shipped_at,d.order_id,d.serial,o.payment_status,u.snapshot_json
        FROM vp3_hardware_dispatch_v4 d JOIN vp3_hardware_store_orders_v1 o ON o.id=d.order_id
        JOIN vp3_hardware_owned_units_v1 u ON u.id=d.unit_id AND u.order_id=d.order_id");
    while($r=$records->fetch(PDO::FETCH_ASSOC)){
        if(!isset($data[$r['product_id']]))continue;
        $a=&$data[$r['product_id']];$a['assigned']++;$a['updated']=max($a['updated'],(int)$r['updated_at']);
        if(in_array($r['service'],['requested','authorized','returned','repairing'],true)){
            $a['cases']++;
            $a['service_orders'][]=['order'=>$r['order_id'],'serial'=>$r['serial'],'status'=>$r['service']];
        }
        if($r['payment_status']!=='paid'){$a['excluded']++;continue;}
        if(!$r['shipped_at']){$a['pending']++;continue;}
        [$cost,$rate,$fixed]=$batches[$r['batch_id']]??[null,0,0];
        if($cost===null)$a['known']=false;
        $a['cost']+=$cost??0;
        if($r['replacement']){$a['replaced']++;continue;}
        $line=json_decode($r['snapshot_json'],true,40,JSON_THROW_ON_ERROR);
        $price=(int)$line['unit_price_cents'];
        $a['sold']++;$a['gross']+=$price;
        $a['fees']+=intdiv($price*$rate+5000,10000)+$fixed;
    }
    unset($a);
    require_once __DIR__.'/hardware-store-payments-v1.php';
    $accounted=vp3_hardware_store_payment_ready_schema_v1($pdo)?vp3_store_lifetime_v7($pdo,(int)$user['id']):[];
    foreach($data as &$a){
        $a['unassigned']=max(0,$a['released']-$a['assigned']-$a['stock']);
        $a['profit']=$a['known']?$a['gross']-$a['cost']-$a['fees']:null;
        if(!$a['known'])$a['fees']=$a['cost']=$a['run_cost']=null;
        $a['margin']=$a['profit']!==null&&$a['gross']>0?round(100*$a['profit']/$a['gross'],1):null;
        $r=$accounted[$a['id']]??null;
        $a['credits']=$r['credits']??0;$a['net']=$r['net']??$a['gross'];
        $a['fulfillment']=null;
        if($r&&$a['known']){
            $a['fees']=$r['fees'];$a['cost']=$r['goods'];$a['profit']=$r['profit'];$a['margin']=$r['margin'];
            $a['fulfillment']=$r['labor']+$r['packaging']+$r['postage']+$r['service']-$r['shipping'];
        }
        $actions=[];
        if($a['cases'])$actions[]='Review '.$a['cases'].' open service cases';
        if($a['unassigned']+$a['pending'])$actions[]='Check '.($a['unassigned']+$a['pending']).' units pending dispatch or reconciliation';
        if($a['excluded'])$actions[]='Reconcile '.$a['excluded'].' units on reversed or disputed sales';
        if($a['low'])$actions[]=$a['reorder']?'Plan '.$a['reorder'].' more units to reach '.$a['target']:'Out of stock. Set a replenishment target';
        if($a['profit']!==null&&$a['profit']<0)$actions[]='Review selling price and replacement costs';
        $a['actions']=$actions;
    }
    unset($a);
    usort($data,static fn($x,$y)=>count($y['actions'])<=>count($x['actions'])?:$y['updated']<=>$x['updated']);
    return array_values($data);
}

function vp3_dispatch_reorder_v4(PDO $pdo,array $user,array $input):array
{
    vp3_hardware_store_fields_v1($input,['product_id','revision','minimum','target']);
    $id=vp3_hardware_id_v1($input['product_id']??null);
    $min=vp3_hardware_store_int_v1($input['minimum']??null,0,99999,'reorder point');
    $target=vp3_hardware_store_int_v1($input['target']??null,$min+1,100000,'target above the reorder point');
    vp3_hardware_store_atomic_v1($pdo,static function()use($pdo,$user,$input,$id,$min,$target){
        vp3_hardware_store_scope_v1($pdo,$user,true);
        vp3_dispatch_expect_v4(vp3_hardware_store_product_row_v1($pdo,$id,true)&&isset(vp3_production_inventory_v3($pdo,[$id])[$id]),'Select a manufactured product.');
        $r=vp3_dispatch_rows_v4($pdo,'SELECT revision FROM vp3_hardware_reorder_v4 WHERE product_id=?'.vp3_hardware_store_lock_v1($pdo),[$id])[0]??null;
        vp3_dispatch_expect_v4((int)($r['revision']??0)===($input['revision']??null),'Reload the current reorder settings.');
        $pdo->prepare($r?'UPDATE vp3_hardware_reorder_v4 SET minimum_qty=?,target_qty=?,revision=revision+1 WHERE product_id=?'
            :'INSERT INTO vp3_hardware_reorder_v4 (minimum_qty,target_qty,product_id,revision) VALUES(?,?,?,1)')->execute([$min,$target,$id]);
    });
    return ['saved'=>true];
}

function vp3_dispatch_stock_v4(PDO $pdo,array $user,array $input):array
{
    vp3_hardware_store_scope_v1($pdo,$user,true);
    vp3_hardware_store_fields_v1($input,['product_id','serial','page']);
    $id=vp3_hardware_id_v1($input['product_id']??null);
    $page=vp3_hardware_store_int_v1($input['page']??0,0,100000,'page');
    $serial=($input['serial']??'')===''?'':vp3_dispatch_serial_v4($input);
    $args=[$id];if($serial!=='')$args[]=$serial;
    $rows=vp3_dispatch_rows_v4($pdo,"SELECT q.serial,q.batch_id,q.released_at,d.stage,d.service,d.order_id,d.replacement,d.registered_at
        FROM vp3_hardware_quality_v3 q LEFT JOIN vp3_hardware_dispatch_v4 d ON q.owner_user_id=d.producer_id AND q.serial=d.serial
        WHERE q.product_id=? AND q.result='pass' AND q.released_at IS NOT NULL".($serial!==''?' AND q.serial=?':'').
        ' ORDER BY q.released_at DESC,q.serial LIMIT 51 OFFSET '.(50*$page),$args);
    return ['rows'=>array_slice($rows,0,50),'more'=>count($rows)>50,'page'=>$page];
}
