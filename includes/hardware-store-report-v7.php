<?php
declare(strict_types=1);

require_once __DIR__.'/hardware-store-payments-v1.php';
require_once __DIR__.'/hardware-builds-production-v3.php';

/** Latest usable supplier evidence. Do not sum potentially overlapping distributor balances. */
function vp3_store_supply_v7(array $product,array $profile,int $today):array
{
    $values=$profile['values'];
    $manual=$values['capacity']!==null;
    $offers=$manual?[['checked_at'=>gmdate('Y-m-d',$profile['updated']),'availability'=>'in_stock','stock_quantity'=>$values['capacity']]]:
        (json_decode($product['details_json']??'[]',true,24,JSON_THROW_ON_ERROR)['supplier_offers']??[]);
    $capacity=null;$status='unknown';$asOf=null;
    foreach($offers as $offer){
        $day=strtotime(($offer['checked_at']??'').' UTC');
        if(empty($offer['checked_at'])||!$day||$day>$today)continue;
        if($day<$today-30*86400){if($status==='unknown')$status='stale';continue;}
        $available=$offer['availability']??'unknown';
        if(!in_array($available,['in_stock','backorder','out_of_stock'],true))continue;
        $n=$available==='in_stock'?($offer['stock_quantity']??null):0;
        if($asOf!==null&&($capacity??-1)>=($n??-1))continue;
        $asOf=$offer['checked_at'];$capacity=$n;$status=$available;
    }
    return ['capacity'=>$capacity,'status'=>$status,'date'=>$asOf,'source'=>$manual?'operator':'catalog'];
}

function vp3_store_forecast_v7(array $product,array $profile,int $count,int $before,int $today):array
{
    $p=$profile['values'];$supply=vp3_store_supply_v7($product,$profile,$today);
    $free=$product['stock_on_hand']===null?null:max(0,(int)$product['stock_on_hand']-(int)$product['stock_reserved']);
    $lead=$p['lead']===null?null:$p['lead']+$p['build'];
    $days=$count&&$free!==null?intdiv($free*30,$count):null;
    $need=$count&&$lead!==null?(int)ceil($count*($lead+$p['buffer'])/30):null;
    $urgent=$need!==null&&$free!==null&&$need>=$free;
    $qty=$urgent?max(1,(int)ceil($count*($lead+$p['buffer']+30)/30)-$free):0;
    $available=$supply['capacity'];
    return ['volume'=>$count,'prior_volume'=>$before,'daily'=>round($count/30,3),'free'=>$free,'days'=>$days,'lead'=>$lead,
        'stockout'=>$days===null?null:gmdate('Y-m-d',$today+$days*86400),'point'=>$need,'reorder'=>$qty,
        'supply'=>$supply,'covered'=>$available===null?null:min($available,$qty),
        'shortfall'=>$available===null?null:max(0,$qty-$available),
        'risk'=>$free===null?'Count stock':(!$free?'Out of stock':(!$count?'No recent sales':($lead===null?'Set lead time':($urgent?'Reorder due':'Covered'))))];
}

/** Find the first attainable cent at the requested margin with rounded processing fees. */
function vp3_store_floor_v7(int $unit,int $bps,int $fixed,int $target):?int
{
    $den=10000-$target-$bps;
    if($den<=0||$unit+$fixed>VP3_HARDWARE_STORE_MAX_TOTAL_V1)return null;
    $price=max(1,(int)ceil((($unit+$fixed)*10000-4999)/$den));
    while($price<=VP3_HARDWARE_STORE_MAX_TOTAL_V1){
        $fee=intdiv($price*$bps+5000,10000)+$fixed;
        if(($price-$fee-$unit)*10000>=$price*$target)return $price;
        $price++;
    }
    return null;
}

function vp3_store_price_v7(array $p,array $lot,array $trailing,array $forecast,?int $price):array
{
    $bps=$p['bps']??$lot['bps']??null;$fixed=$p['fixed']??$lot['fixed']??null;
    $unit=$p['unit']??$lot['unit']??null;
    $source=$p['unit']!==null?'Your unit cost':($unit!==null?'Last released batch':'Cost needed');
    $n=$trailing['units'];$extra=0;
    if($n&&!$trailing['unknown']){
        if($unit===null){$unit=(int)ceil(($trailing['goods']-$trailing['replacement_cost'])/$n);$source='Shipped average';}
        // Include service, net shipping losses, handling and credits, without double-counting batch overhead.
        $extra=(int)ceil(($trailing['replacement_cost']+$trailing['credits']+$trailing['labor']+$trailing['packaging']+$trailing['service']+
            max(0,$trailing['postage']-$trailing['shipping']))/$n);
    }
    $cost=$unit===null?null:$unit+$extra;
    $can=$cost!==null&&$bps!==null&&$fixed!==null;
    $floor=$can?vp3_store_floor_v7($cost,$bps,$fixed,0):null;
    $target=$can?vp3_store_floor_v7($cost,$bps,$fixed,$p['target']):null;
    $strong=$forecast['volume']>=3&&$forecast['volume']>$forecast['prior_volume'];
    $constrained=$forecast['reorder']>0||$forecast['free']===0;
    $suggest=$target;
    $reason='Covers cost and the selected margin.';
    if(!$can)$reason='Record a unit cost and both fee assumptions first.';
    elseif($target===null)$reason='This target cannot be reached within the Store price limit.';
    elseif($price!==null&&$price<$target)$reason='Current price misses the target after costs and fees.';
    elseif($price!==null&&($strong||$constrained)){
        $suggest=max($target,$price);
        $reason=$constrained?'Protect the current price while stock is constrained.':'Demand increased. Hold the current price while it covers the target.';
    }elseif($price!==null&&$price>$target){
        if($forecast['volume']<$forecast['prior_volume']&&$forecast['free']>0)$reason='Demand eased. Consider testing the target price, then review sales.';
        else{$suggest=$price;$reason='The current price covers the target. No reduction is suggested.';}
    }
    return ['price'=>$price,'cost'=>$cost,'unit'=>$unit,'source'=>$source,'extra'=>$extra,'bps'=>$bps,'fixed'=>$fixed,
        'floor'=>$floor,'target'=>$target,'suggested'=>$suggest,'reason'=>$reason];
}

function vp3_store_warnings_v7(array $r):array
{
    $now=$r['current'];$prior=$r['previous'];$f=$r['forecast'];$out=[];
    $money=static fn($n)=>'$'.number_format(abs($n)/100,2);
    if($now['profit']!==null&&$now['profit']<0)$out['loss']=($now['estimated']?'Estimated loss of ':'Loss of ').$money($now['profit']).'. Review credits and fulfillment costs.';
    if($now['margin']!==null&&$prior['margin']!==null&&$prior['margin']-$now['margin']>=3)
        $out['margin']='Margin fell from '.$prior['margin'].'% to '.$now['margin'].'%. Check unit costs and pricing.';
    if($f['reorder']>0||$f['free']===0&&$f['volume']>0){
        $out['supply']=$f['free'].' available with '.$f['volume'].' shipped in 30 days. '.
            ($f['reorder']?'Plan '.$f['reorder'].' more. '.($f['shortfall']?'Supply falls short by '.$f['shortfall'].'.':'Check current availability.'):'Set lead time before replenishing.');
    }
    if($now['profit']>0&&$now['margin']!==null&&$now['sold']>=3&&$now['sold']>$prior['sold']&&$now['margin']*100>=$r['plan']['values']['target'])
        $out['growth']='Sales grew from '.$prior['sold'].' to '.$now['sold'].' units at '.$now['margin'].'% margin. Review production capacity.';
    if($now['unknown'])$out['missing']='Profit is incomplete. Review open disputes and missing costs.';
    return $out;
}

function vp3_store_report_v7(PDO $pdo,array $user,array $d,?int $clock=null):array
{
    vp3_hardware_store_fields_v1($d,['days','mode','kind','product','page']);
    $owner=(int)vp3_hardware_store_scope_v1($pdo,$user,true)['id'];
    if(!vp3_hardware_store_payment_ready_schema_v1($pdo)||!vp3_production_ready_v3($pdo))throw new RuntimeException('Run Database Upgrade for Store reporting.',503);
    $days=$d['days']??30;$kind=$d['kind']??'all';$mode=$d['mode']??'auto';
    if(!in_array($days,[7,30,90,365],true)||!in_array($kind,['all','manufactured','kit','accessory'],true)||!in_array($mode,['auto','live','test'],true))
        throw new InvalidArgumentException('Choose a valid report period, category and payment mode.');
    $selected=empty($d['product'])?'':vp3_hardware_id_v1($d['product']);
    $page=vp3_hardware_store_int_v1($d['page']??0,0,1000000,'report page');
    if($mode==='auto'){
        $live=vp3_hardware_store_payment_config_v1()['live']||$pdo->query("SELECT 1 FROM vp3_hardware_store_payments_v1 WHERE livemode=1 LIMIT 1")->fetchColumn();
        $mode=$live?'live':'test';
    }
    $clock??=time();$today=intdiv($clock,86400)*86400;$end=$today+86400;$start=$end-$days*86400;$prior=$start-$days*86400;
    $recent=$end-30*86400;$past=$recent-30*86400;
    $plans=[];$catalog=[];$list=[];$lots=[];$batches=vp3_store_batches_v7($pdo,$owner);
    foreach(vp3_dispatch_rows_v4($pdo,'SELECT record_id,revision,data_json,updated_at FROM vp3_store_plans_v7 WHERE owner_user_id=?',[$owner]) as $v){
        $plans[$v['record_id']]=['revision'=>(int)$v['revision'],'updated'=>(int)$v['updated_at'],'values'=>json_decode($v['data_json'],true,16,JSON_THROW_ON_ERROR)];
    }
    foreach(vp3_dispatch_rows_v4($pdo,"SELECT product_id,batch_id,MAX(released_at) AS last_release FROM vp3_hardware_quality_v3 WHERE owner_user_id=? AND released_at IS NOT NULL AND result='pass' GROUP BY product_id,batch_id ORDER BY last_release,batch_id",[$owner]) as $v)
        if(isset($batches[$v['batch_id']]))$lots[$v['product_id']]=$batches[$v['batch_id']];
    $products=$pdo->query("SELECT id,sku,title,kind,status,revision,price_cents,stock_on_hand,stock_reserved,details_json FROM vp3_hardware_store_products_v1 ORDER BY title,id");
    while($p=$products->fetch(PDO::FETCH_ASSOC)){
        $id=$p['id'];
        if($kind!=='all'&&$kind!==$p['kind'])continue;
        $list[]=['id'=>$id,'title'=>$p['title'],'sku'=>$p['sku']];
        if($selected&&$selected!==$id)continue;
        $catalog[$id]=['id'=>$id,'sku'=>$p['sku'],'title'=>$p['title'],'kind'=>$p['kind'],'status'=>$p['status'],
            'revision'=>(int)$p['revision'],'price'=>$p['price_cents']===null?null:(int)$p['price_cents'],'product'=>$p,
            'plan'=>$plans[$id]??['revision'=>0,'updated'=>0,'values'=>vp3_store_plan_defaults_v7()],
            'current'=>vp3_store_metrics_v7(),'previous'=>vp3_store_metrics_v7(),'recent'=>vp3_store_metrics_v7(),'prev_count'=>0];
    }
    if($selected&&!$catalog)throw new RuntimeException('That product is outside this report.',404);
    $current=vp3_store_metrics_v7();$previous=vp3_store_metrics_v7();$series=[];
    $step=match($days){7=>1,30=>3,90=>9,365=>31};
    for($i=0;$i<$days;$i+=$step)$series[]=vp3_store_metrics_v7();
    $orders=[];$orderCount=0;$previousCount=0;
    foreach(vp3_store_sales_v7($pdo,$owner,min($prior,$past),$clock+1,(int)($mode==='live'),$plans,$batches) as [$at,$order,$parts]){
        $one=vp3_store_metrics_v7();
        foreach($parts as $id=>$metrics){
            if(!isset($catalog[$id]))continue;
            $r=&$catalog[$id];
            if($at>=$recent)vp3_store_add_metrics_v7($r['recent'],$metrics);
            elseif($at>=$past)$r['prev_count']+=$metrics['sold'];
            if($at>=$prior){
                $key=$at>=$start?'current':'previous';
                vp3_store_add_metrics_v7($r[$key],$metrics);
                vp3_store_add_metrics_v7($one,$metrics);
            }
            unset($r);
        }
        if(!$one['units'])continue;
        if($at<$start){vp3_store_add_metrics_v7($previous,$one);$previousCount++;continue;}
        $orderCount++;vp3_store_add_metrics_v7($current,$one);
        vp3_store_add_metrics_v7($series[intdiv($at-$start,$step*86400)],$one);
        $orders[]=['id'=>$order,'day'=>gmdate('Y-m-d',$at),'metrics'=>vp3_store_finish_metrics_v7($one)];
        if(count($orders)>25*($page+1))array_shift($orders);
    }
    $rows=[];
    foreach($catalog as $r){
        if(!$selected&&$r['status']==='archived'&&!$r['current']['units']&&!$r['previous']['units'])continue;
        $r['current']=vp3_store_finish_metrics_v7($r['current']);$r['previous']=vp3_store_finish_metrics_v7($r['previous']);
        $r['forecast']=vp3_store_forecast_v7($r['product'],$r['plan'],$r['recent']['sold'],$r['prev_count'],$today);
        $r['pricing']=vp3_store_price_v7($r['plan']['values'],$lots[$r['id']]??[],$r['recent'],$r['forecast'],$r['price']);
        $r['warnings']=vp3_store_warnings_v7($r);
        unset($r['product'],$r['recent'],$r['prev_count']);$rows[]=$r;
    }
    usort($rows,static fn($a,$b)=>$b['current']['gross']<=>$a['current']['gross']?:strcmp($a['title'],$b['title']));
    foreach($series as $i=>$s){
        $date=$start+$i*$step*86400;$series[$i]=['start'=>gmdate('Y-m-d',$date),'end'=>gmdate('Y-m-d',min($end-86400,$date+($step-1)*86400))]+vp3_store_finish_metrics_v7($s);
    }
    return ['days'=>$days,'mode'=>$mode,'kind'=>$kind,'product'=>$selected,'start'=>gmdate('Y-m-d',$start),'end'=>gmdate('Y-m-d',$today),
        'previous_start'=>gmdate('Y-m-d',$prior),'previous_end'=>gmdate('Y-m-d',$start-86400),'series'=>$series,'products'=>$rows,'catalog'=>$list,
        'current'=>vp3_store_finish_metrics_v7($current)+['orders'=>$orderCount],'previous'=>vp3_store_finish_metrics_v7($previous)+['orders'=>$previousCount],
        'page'=>$page,'orders'=>array_slice(array_reverse($orders),$page*25,25),'more'=>$orderCount>($page+1)*25];
}

/** Business alerts stay in the owner's private Main Feed. Never pass margins to the phone queue. */
function vp3_store_signal_v7(PDO $pdo,array $user):?array
{
    if(!vp3_hardware_store_is_admin_v1($user))return null;
    $owner=(int)vp3_hardware_store_scope_v1($pdo,$user,true)['id'];
    if(!vp3_store_prefs_v6($pdo,$owner,$pdo->inTransaction())['enabled']||!vp3_hardware_store_payment_ready_schema_v1($pdo)
        ||!vp3_production_ready_v3($pdo))return null;
    $clock=time();$recent=[];
    foreach(vp3_dispatch_rows_v4($pdo,'SELECT product_id,signal_kind,sent_at FROM vp3_store_signals_v7 WHERE owner_user_id=? AND sent_at>?',[$owner,$clock-604800]) as $row){
        if((int)$row['sent_at']>$clock-86400)return null;
        $recent[$row['product_id']][$row['signal_kind']]=true;
    }
    if(!vp3_dispatch_rows_v4($pdo,"SELECT 1 FROM vp3_hardware_store_orders_v1 o JOIN vp3_hardware_store_payments_v1 p ON p.order_id=o.id
        WHERE o.paid_at>=? AND p.livemode=1 AND o.fulfillment_status IN ('shipped','completed') LIMIT 1",[$clock-30*86400]))return null;
    $report=vp3_store_report_v7($pdo,$user,['mode'=>'live'],$clock);
    foreach(['loss','margin','supply','growth'] as $kind){
        foreach($report['products'] as $r){
            $id=$r['id'];
            if($r['status']!=='published'||!$r['current']['units']||isset($recent[$id][$kind])||!isset($r['warnings'][$kind]))continue;
            $url=(function_exists('url')?url('/chat.php'):'/chat.php').'?hardware_store=1&hardware_store_tab=catalog&hardware_sales=1&hardware_product_id='.$id;
            return ['kind'=>'business','id'=>$id,'reason'=>$kind,
                'text'=>'Hardware · '.$r['sku'].' · Last 30 days. '.$r['warnings'][$kind].' [Review sales dashboard]('.$url.')'];
        }
    }
    return null;
}

/** Called after the chat insert, in the same owner-locked transaction. */
function vp3_store_signal_record_v7(PDO $pdo,int $owner,array $item):void
{
    if(!$pdo->inTransaction())throw new LogicException('Store alert needs a delivery transaction.');
    $key=[$owner,$item['id'],$item['reason']];
    $q=$pdo->prepare('UPDATE vp3_store_signals_v7 SET sent_at=? WHERE owner_user_id=? AND product_id=? AND signal_kind=?');
    $q->execute([time(),...$key]);
    if(!$q->rowCount())$pdo->prepare('INSERT INTO vp3_store_signals_v7 (owner_user_id,product_id,signal_kind,sent_at) VALUES (?,?,?,?)')->execute([...$key,time()]);
}
