<?php
declare(strict_types=1);

/** The same accessory balances are used by checkout and manufacturing. */
function vp3_batch_stock_v6(PDO $pdo,array $user,array $spec):array
{
    if(!vp3_hardware_store_is_admin_v1($user)||!vp3_hardware_store_ready_v1($pdo))return [];
    vp3_hardware_store_scope_v1($pdo,$user,true);
    $out=[];
    foreach($spec['items'] as $key=>$part){
        if(empty($part['stock_id']))continue;
        $row=vp3_hardware_store_product_row_v1($pdo,$part['stock_id']);
        if(!$row||$row['kind']!=='accessory'||$row['status']==='archived'||$row['stock_on_hand']===null)continue;
        $out[$key]=['sku'=>$row['sku'],'revision'=>(int)$row['revision'],'free'=>(int)$row['stock_on_hand']-(int)$row['stock_reserved']];
    }
    return $out;
}

function vp3_batch_reserve_v6(PDO $pdo,array $spec,array &$work,array $d):void
{
    vp3_hardware_fields_v1($d,['key','revision','approved','cost']);
    vp3_production_approval_v3($d);
    $key=$d['key']??null;
    if(!is_string($key)||empty($spec['items'][$key]['stock_id'])||isset($work['purchases'][$key]))
        throw new RuntimeException('Select an uncommitted inventory line.',409);
    $p=$spec['items'][$key];
    $cost=vp3_hardware_store_int_v1($d['cost']??null,0,999999999999,'total inventory cost');
    $row=vp3_hardware_store_product_row_v1($pdo,$p['stock_id'],true);
    $n=$p['count'];
    if(!$row||$row['kind']!=='accessory'||$row['status']==='archived'||$row['stock_on_hand']===null||
        $row['stock_on_hand']-$row['stock_reserved']<$n||($d['revision']??0)!==(int)$row['revision'])
        throw new RuntimeException('Stock changed or reserved elsewhere. Reload the batch.',409);
    $q=$pdo->prepare('UPDATE vp3_hardware_store_products_v1 SET stock_reserved=stock_reserved+?,revision=revision+1,updated_at=? WHERE id=? AND revision=? AND stock_on_hand>=stock_reserved+?');
    $q->execute([$n,time(),$p['stock_id'],$row['revision'],$n]);
    if(!$q->rowCount())throw new RuntimeException('Unable to reserve those parts.',409);
    $work['purchases'][$key]=['approved_at'=>gmdate('c'),'stock_id'=>$p['stock_id'],'reference'=>'Store · '.$row['sku'],
        'inventory'=>'reserved','received'=>$n,'paid'=>$cost];
}

/** Cancel before assembly to free the hold. Used parts never return automatically. */
function vp3_batch_stock_finish_v6(PDO $pdo,array &$work,bool $consume,?string $only=null):void
{
    $lines=$work['purchases'];
    uasort($lines,fn($a,$b)=>strcmp($a['stock_id']??'',$b['stock_id']??''));
    $changed=false;
    foreach($lines as $key=>$line){
        if(($only!==null&&$key!==$only)||($line['inventory']??'')!=='reserved')continue;
        $n=$line['received'];
        $q=$pdo->prepare('UPDATE vp3_hardware_store_products_v1 SET stock_reserved=stock_reserved-?,stock_on_hand=stock_on_hand-?,revision=revision+1,updated_at=? WHERE id=? AND stock_reserved>=? AND stock_on_hand>=?');
        $q->execute([$n,$consume?$n:0,time(),$line['stock_id'],$n,$n]);
        if(!$q->rowCount())throw new RuntimeException('Review this inventory hold before continuing.',409);
        if($consume)$work['purchases'][$key]['inventory']='consumed';
        else unset($work['purchases'][$key]);
        $changed=true;
    }
    if($only!==null&&!$changed)throw new RuntimeException('This line has no open reservation.',409);
}
