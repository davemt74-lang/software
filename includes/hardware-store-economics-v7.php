<?php
declare(strict_types=1);

/** Private operator inputs never enter public product data, receipts or order timelines. */
function vp3_store_economics_install_v7(PDO $pdo,string $options):void
{
    foreach(['plans'=>'vp3_hardware_store_products_v1','expenses'=>'vp3_hardware_store_orders_v1'] as $table=>$parent){
        $pdo->exec("CREATE TABLE IF NOT EXISTS vp3_store_{$table}_v7 (
            owner_user_id INT UNSIGNED NOT NULL, record_id CHAR(36) NOT NULL, revision BIGINT NOT NULL,
            data_json LONGTEXT NOT NULL, updated_at BIGINT NOT NULL, PRIMARY KEY(owner_user_id,record_id),
            FOREIGN KEY(owner_user_id) REFERENCES users(id) ON DELETE CASCADE,
            FOREIGN KEY(record_id) REFERENCES $parent(id) ON DELETE CASCADE
        )".$options);
    }
    $pdo->exec("CREATE TABLE IF NOT EXISTS vp3_store_signals_v7 (
        owner_user_id INT UNSIGNED NOT NULL, product_id CHAR(36) NOT NULL, signal_kind VARCHAR(24) NOT NULL,
        sent_at BIGINT NOT NULL, PRIMARY KEY(owner_user_id,product_id,signal_kind),
        FOREIGN KEY(owner_user_id) REFERENCES users(id) ON DELETE CASCADE
    )".$options);
    $index='idx_hardware_store_paid_v7';
    if($options!==''){
        if(vp3_dispatch_rows_v4($pdo,"SELECT 1 FROM information_schema.statistics WHERE table_schema=DATABASE() AND table_name='vp3_hardware_store_orders_v1' AND index_name=?",[$index]))return;
        $pdo->exec("CREATE INDEX $index ON vp3_hardware_store_orders_v1(kind,paid_at,id)");
    }else $pdo->exec("CREATE INDEX IF NOT EXISTS $index ON vp3_hardware_store_orders_v1(kind,paid_at,id)");
}

function vp3_store_plan_defaults_v7():array
{
    return ['unit'=>null,'bps'=>null,'fixed'=>null,'target'=>3000,'lead'=>null,'build'=>0,'buffer'=>7,'capacity'=>null];
}

function vp3_store_expense_defaults_v7():array
{
    return ['postage'=>null,'packaging'=>0,'labor'=>0,'fees'=>null,'service'=>0,'shipping_credit'=>0,'tax_credit'=>0,'unit_costs'=>[]];
}

function vp3_store_private_read_v7(PDO $pdo,int $owner,string $table,string $id,bool $lock=false):array
{
    $defaults=$table==='plans'?vp3_store_plan_defaults_v7():vp3_store_expense_defaults_v7();
    $r=vp3_dispatch_rows_v4($pdo,"SELECT revision,data_json,updated_at FROM vp3_store_{$table}_v7 WHERE owner_user_id=? AND record_id=?".($lock?vp3_hardware_store_lock_v1($pdo):''),[$owner,$id])[0]??null;
    return ['revision'=>(int)($r['revision']??0),'updated'=>(int)($r['updated_at']??0),
        'values'=>$r?json_decode($r['data_json'],true,16,JSON_THROW_ON_ERROR)+$defaults:$defaults];
}

function vp3_store_accounting_v7(PDO $pdo,array $user,string $action,array $d):array
{
    vp3_hardware_store_fields_v1($d,['id','revision','values','source_revision']);
    $id=vp3_hardware_id_v1($d['id']??null);
    $plan=$action==='sales_plan';
    $write=$action!=='sales_costs';
    $table=$plan?'plans':'expenses';
    return vp3_hardware_store_atomic_v1($pdo,static function()use($pdo,$user,$plan,$write,$table,$d,$id){
        $owner=(int)vp3_hardware_store_scope_v1($pdo,$user,true)['id'];
        $items=[];
        if($plan){
            $source=vp3_hardware_store_product_row_v1($pdo,$id,true);
            if(!$source||$source['status']==='archived')throw new RuntimeException('Reopen a current product.',409);
        }else{
            $source=vp3_hardware_store_order_row_v1($pdo,$id,$write);
            if(!$source||$source['kind']!=='purchase'||!$source['paid_at']||!vp3_dispatch_rows_v4($pdo,"SELECT 1 FROM vp3_hardware_store_events_v1 WHERE order_id=? AND event_type='payment_verified'",[$id]))
                throw new RuntimeException('Choose a verified sale.',409);
            foreach(json_decode($source['snapshot_json'],true,40,JSON_THROW_ON_ERROR)['items'] as $item){
                if($item['kind']!=='manufactured')$items[$item['product_id']]=$item['sku'].' · '.$item['title'];
            }
        }
        $saved=vp3_store_private_read_v7($pdo,$owner,$table,$id,$write);
        $ctx=['id'=>$id,'items'=>$items,'source_revision'=>(int)$source['revision']];
        if(!$plan){
            $ctx['credit']=(int)(vp3_dispatch_rows_v4($pdo,'SELECT refunded_cents FROM vp3_hardware_store_payments_v1 WHERE order_id=?',[$id])[0]['refunded_cents']??0);
            $ctx['shipping']=(int)$source['shipping_cents'];$ctx['tax']=(int)$source['tax_cents'];
        }
        if(!$write)return $ctx+$saved;
        if(($d['revision']??null)!==$saved['revision']||($d['source_revision']??null)!==$ctx['source_revision'])
            throw new RuntimeException('This record changed. Reopen it before saving.',409);
        $v=$d['values']??null;$defaults=$plan?vp3_store_plan_defaults_v7():vp3_store_expense_defaults_v7();
        if(!is_array($v)||array_diff_key($defaults,$v))throw new InvalidArgumentException('Review all fields before saving.');
        vp3_hardware_store_fields_v1($v,array_keys($defaults));
        $caps=['lead'=>730,'build'=>730,'buffer'=>365,'bps'=>9999,'target'=>9999,'capacity'=>100000000];
        foreach($defaults as $key=>$base){
            if($base===null&&$v[$key]===null||$key==='unit_costs')continue;
            vp3_hardware_store_int_v1($v[$key],0,$caps[$key]??VP3_HARDWARE_STORE_MAX_TOTAL_V1,'value for '.str_replace('_',' ',$key));
        }
        if($plan){
            if(($v['bps']===null)!==($v['fixed']===null)||$v['target']+($v['bps']??0)>=10000)
                throw new InvalidArgumentException('Set both fee fields or leave both blank. Fees and margin must total less than 100%.');
        }else{
            if(!is_array($v['unit_costs'])||array_diff_key($v['unit_costs'],$items))throw new InvalidArgumentException('Choose a kit or component from this order.');
            foreach($v['unit_costs'] as $cost)vp3_hardware_store_int_v1($cost,0,VP3_HARDWARE_STORE_MAX_TOTAL_V1,'unit cost');
            $assigned=(int)vp3_dispatch_rows_v4($pdo,"SELECT COALESCE(SUM(amount),0) AS n FROM vp3_store_refunds_v6 WHERE order_id=? AND unit_id IS NOT NULL AND state='succeeded'",[$id])[0]['n'];
            if($v['shipping_credit']>$ctx['shipping']||$v['tax_credit']>$ctx['tax']||$v['shipping_credit']+$v['tax_credit']>max(0,$ctx['credit']-$assigned))
                throw new InvalidArgumentException('Allocate only verified credits that have no assigned item.');
        }
        $params=[vp3_hardware_store_json_v1($v),time(),$owner,$id];
        if(!$saved['revision'])$pdo->prepare("INSERT INTO vp3_store_{$table}_v7(data_json,updated_at,owner_user_id,record_id,revision) VALUES(?,?,?,?,1)")->execute($params);
        else{
            $q=$pdo->prepare("UPDATE vp3_store_{$table}_v7 SET data_json=?,updated_at=?,revision=revision+1 WHERE owner_user_id=? AND record_id=? AND revision=?");
            $q->execute([...$params,$saved['revision']]);if(!$q->rowCount())throw new RuntimeException('Refresh this record.',409);
        }
        return $ctx+vp3_store_private_read_v7($pdo,$owner,$table,$id);
    });
}

/** Largest remainder, with stable ties. All money remains integer USD cents. */
function vp3_store_split_v7(int $total,array $weights):array
{
    $sum=array_sum($weights);
    if(!$sum){$weights=array_fill_keys(array_keys($weights),1);$sum=count($weights);}
    if(!$sum)return [];
    $amounts=[];$fractions=[];$left=$total;
    foreach($weights as $id=>$weight){
        $scaled=$total*$weight;$amounts[$id]=intdiv($scaled,$sum);$left-=$amounts[$id];$fractions[$id]=$scaled%$sum;
    }
    arsort($fractions,SORT_NUMERIC);
    foreach($fractions as $id=>$fraction){if($left--<=0)break;$amounts[$id]++;}
    return $amounts;
}

function vp3_store_metrics_v7():array
{
    return array_fill_keys(['units','sold','replaced','replacement_cost','reversed','gross','credits','net','shipping','tax','goods','labor','packaging','postage','fees','service','unknown','estimated','review','profit'],0);
}

function vp3_store_add_metrics_v7(array &$dest,array $row):void
{
    foreach($dest as $key=>$n)$dest[$key]+=$row[$key];
}

function vp3_store_finish_metrics_v7(array $r):array
{
    $r['revenue']=$r['net']+$r['shipping'];
    $r['expenses']=$r['goods']+$r['fees']+$r['postage']+$r['labor']+$r['packaging']+$r['service'];
    if($r['unknown'])$r['profit']=$r['expenses']=null;
    $r['margin']=$r['net']>0&&$r['profit']!==null?round(100*$r['profit']/$r['net'],1):null;
    return $r;
}

/** Only the producer sees recorded production costs. Replacements never add revenue. */
function vp3_store_batches_v7(PDO $pdo,int $owner):array
{
    require_once __DIR__.'/hardware-builds-production-v3.php';
    $result=[];
    $q=$pdo->prepare("SELECT id,specification_json,work_json FROM vp3_hardware_batches_v3 WHERE owner_user_id=? AND stage IN ('ready','closed') ORDER BY updated_at,id");
    $q->execute([$owner]);
    while($r=$q->fetch(PDO::FETCH_ASSOC)){
        $spec=json_decode($r['specification_json'],true,40,JSON_THROW_ON_ERROR);
        $v=vp3_production_financials_v3($spec,json_decode($r['work_json'],true,40,JSON_THROW_ON_ERROR));
        if($v['cost_per_pass']!==null)$result[$r['id']]=['unit'=>$v['cost_per_pass'],'bps'=>$spec['costs']['fee_bps'],'fixed'=>$spec['costs']['fixed_fee']];
    }
    return $result;
}

/** Project an original paid order once, even if it has several shipments or serials. */
function vp3_store_sale_v7(array $order,array $dispatch,array $refunds,array $plans,array $batches):array
{
    require_once __DIR__.'/hardware-owned-v1.php';
    $values=json_decode($order['expense']??'[]',true,12,JSON_THROW_ON_ERROR)+vp3_store_expense_defaults_v7();
    $items=json_decode($order['snapshot_json'],true,40,JSON_THROW_ON_ERROR)['items']??[];
    $gross=[];$lines=[];$specific=[];$units=[];
    $lost=$order['payment_status']==='refunded'||$order['dispute_status']==='lost';
    $pending=!$lost&&($order['dispute_status']==='open'||$order['payment_status']==='review_required'&&!(int)$order['refunded_cents']);
    foreach($items as $i=>$item){
        $id=$item['product_id'];$price=(int)$item['unit_price_cents'];$qty=(int)$item['quantity'];
        $r=$lines[$id]??vp3_store_metrics_v7();$r['units']+=$qty;$r['gross']+=$qty*$price;
        $gross[$id]=$r['gross'];$specific[$id]=0;
        $r['sold']=$lost||$pending?0:$r['units'];$r['reversed']=$lost?$r['units']:0;$r['review']=$pending?$r['units']:0;
        $plan=$plans[$id]['values']??vp3_store_plan_defaults_v7();
        $line=$item['order_line_id']??vp3_hardware_store_order_line_id_v2($order['id'],$i);
        for($n=1;$n<=$qty;$n++){
            $unit=vp3_hardware_owned_instance_id_v1($order['id'],$line,$n);
            $units[$unit]=$id;
            $rate=$plan['bps'];$fixed=$plan['fixed'];
            if($item['kind']==='manufactured'){
                $original=false;
                foreach($dispatch[$unit]??[] as $part){
                    $lot=$batches[$part['batch_id']]??null;
                    if(!$lot)$r['unknown']=1;
                    else $r['goods']+=$lot['unit'];
                    if($part['replacement']){$r['replaced']++;$r['replacement_cost']+=$lot['unit']??0;}
                    else{
                        $original=true;
                        if($lot){$rate=$lot['bps'];$fixed=$lot['fixed'];}
                    }
                }
                if(!$original){
                    if($plan['unit']===null)$r['unknown']=1;
                    else{$r['goods']+=$plan['unit'];$r['estimated']=1;}
                }
            }else{
                $cost=$values['unit_costs'][$id]??$plan['unit'];
                if($cost===null)$r['unknown']=1;
                elseif(!isset($values['unit_costs'][$id]))$r['estimated']=1;
                $r['goods']+=$cost??0;
            }
            if($values['fees']===null){
                if($rate===null||$fixed===null)$r['unknown']=1;
                else $r['fees']+=intdiv($price*$rate+5000,10000)+$fixed;
                $r['estimated']=1;
            }
        }
        if($values['postage']===null||!isset($order['expense']))$r['estimated']=1;
        $lines[$id]=$r;
    }
    if(!$lines)return [];
    $left=$lost?(int)$order['total_cents']:(int)$order['refunded_cents'];
    // An item-specific refund is part of the provider total, never an additional deduction.
    foreach($refunds as $ref){
        $id=$units[$ref['unit_id']]??null;if(!$id)continue;
        $amount=min($left,(int)$ref['amount'],$gross[$id]-$specific[$id]);$specific[$id]+=$amount;$left-=$amount;
    }
    $ship=(int)$order['shipping_cents'];$tax=(int)$order['tax_cents'];
    foreach(['shipping_credit'=>&$ship,'tax_credit'=>&$tax] as $key=>&$charge){
        $cut=min($charge,$values[$key],$left);$charge-=$cut;$left-=$cut;
    }
    unset($charge);
    $weights=[];
    foreach($gross as $id=>$amount)$weights[$id]=$amount-$specific[$id];
    $general=min($left,array_sum($weights));$left-=$general;
    $credits=vp3_store_split_v7($general,$weights);
    $shippingCut=min($ship,$left);$ship-=$shippingCut;$tax=max(0,$tax-($left-$shippingCut));
    $shared=['shipping'=>$ship,'tax'=>$tax,'postage'=>$values['postage']??(int)$order['shipping_cents'],
        'packaging'=>$values['packaging'],'labor'=>$values['labor'],'service'=>$values['service']];
    if($values['fees']!==null)$shared['fees']=$values['fees'];
    foreach($shared as $key=>$sum){
        foreach(vp3_store_split_v7($sum,$gross) as $id=>$amount)$lines[$id][$key]=$amount;
    }
    foreach($lines as $id=>&$r){
        $r['credits']=$specific[$id]+$credits[$id];
        $r['net']=$r['gross']-$r['credits'];
        $r['profit']=$r['net']+$r['shipping']-$r['goods']-$r['packaging']-$r['fees']-$r['postage']-$r['labor']-$r['service'];
        if($pending)$r['unknown']=1;
    }
    return $lines;
}

/** Read in pages so an order history is never silently truncated to the newest 100. */
function vp3_store_sales_v7(PDO $pdo,int $owner,int $from,int $until,?int $live,array $plans,array $batches):Generator
{
    $cursor='';$time=$from;
    do{
        $sql="SELECT o.id,o.paid_at,o.snapshot_json,o.payment_status,o.shipping_cents,o.tax_cents,o.total_cents,
            pay.refunded_cents,pay.livemode,c.dispute_status,x.data_json AS expense
            FROM vp3_hardware_store_orders_v1 o
            JOIN vp3_hardware_store_payments_v1 pay ON pay.order_id=o.id
            LEFT JOIN vp3_store_cases_v6 c ON c.order_id=o.id
            LEFT JOIN vp3_store_expenses_v7 x ON x.record_id=o.id AND x.owner_user_id=?
            WHERE o.kind='purchase' AND o.fulfillment_status IN ('shipped','completed') AND o.paid_at>=? AND o.paid_at<?
            AND (o.paid_at>? OR o.id>?) AND o.currency='usd' AND o.payment_status IN ('paid','review_required','refunded')
            AND EXISTS(SELECT 1 FROM vp3_hardware_store_events_v1 e WHERE e.order_id=o.id AND e.event_type='payment_verified')".
            ($live===null?'':' AND pay.livemode='.(int)$live)." ORDER BY o.paid_at,o.id LIMIT 64";
        $page=vp3_dispatch_rows_v4($pdo,$sql,[$owner,$time,$until,$time,$cursor]);
        if(!$page)break;
        $ids=array_column($page,'id');$marks=implode(',',array_fill(0,count($ids),'?'));
        $dispatch=$refunds=[];
        foreach(vp3_dispatch_rows_v4($pdo,"SELECT unit_id,batch_id,order_id,replacement FROM vp3_hardware_dispatch_v4 WHERE order_id IN ($marks) AND shipped_at IS NOT NULL",$ids) as $r)
            $dispatch[$r['order_id']][$r['unit_id']][]=$r;
        foreach(vp3_dispatch_rows_v4($pdo,"SELECT order_id,unit_id,amount FROM vp3_store_refunds_v6 WHERE order_id IN ($marks) AND state='succeeded' AND unit_id IS NOT NULL ORDER BY created_at,id",$ids) as $r)
            $refunds[$r['order_id']][]=$r;
        foreach($page as $order){
            $time=(int)$order['paid_at'];$cursor=$order['id'];
            yield [$time,$cursor,vp3_store_sale_v7($order,$dispatch[$cursor]??[],$refunds[$cursor]??[],$plans,$batches)];
        }
    }while(count($page)===64);
}

/** Align the original manufactured inventory report with all shipped order adjustments. */
function vp3_store_lifetime_v7(PDO $pdo,int $owner):array
{
    $out=[];
    foreach(vp3_store_sales_v7($pdo,$owner,1,time()+1,null,[],vp3_store_batches_v7($pdo,$owner)) as [,, $parts]){
        foreach($parts as $id=>$r){
            $out[$id]??=vp3_store_metrics_v7();vp3_store_add_metrics_v7($out[$id],$r);
        }
    }
    return array_map('vp3_store_finish_metrics_v7',$out);
}
