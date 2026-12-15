<?php
declare(strict_types=1);
require_once __DIR__.'/hardware-builds-cost-v2.php';
require_once __DIR__.'/hardware-builds-stock-v6.php';

/** A run keeps its approved design, commercial assumptions and line quantities independent of future edits. */
function vp3_production_spec_v3(array $build,array $plan):array
{
    $d=$build['draft'];$c=$d['configuration'];$items=[];$bom=[];$steps=[];$privateCatalog=false;
    [$canonical]=vp3_cost_components_v2($build);
    foreach($plan['bom'] as $part){
        $bom[]=['name'=>$part['name'],'quantity'=>$part['quantity']];
        if($part['included'])continue;
        $source=array_column($part['offers'],null,'key')[$part['selected']]??null;
        if(!$source||$part['reason']!==''||$part['cost']===null)throw new RuntimeException('Check every supplier price and stock level first.',409);
        if(str_starts_with($source['key'],'catalog-'))$privateCatalog=true;
        $items[$part['key']]=['stock_id'=>$canonical[$part['key']]['product_id']??null,'name'=>$part['name'],'quantity'=>$part['quantity'],'count'=>$part['count'],
            'supplier'=>$source['supplier'],'sku'=>$source['sku'],'url'=>$source['url'],'date'=>$source['date'],
            'unit_price'=>$source['price'],'freight'=>$source['freight'],'total'=>$part['cost']];
    }
    $board=$items['board']['name'];
    $steps[]=['title'=>'Check the parts against revision '.$build['revision'],'instruction'=>'Match part numbers and counts to the receiving record. Resolve the compatibility notes and record the assembly drawing or procedure used.'];
    $steps[]=['title'=>'Check board and enclosure fit','instruction'=>'Confirm mounting, connector access and clearance for '.$board.' using its reviewed mechanical drawing. Record any change before continuing.'];
    if($c['speaker']||$c['camera']||$c['lcd']){
        $modules=array_filter([$c['speaker']?'speaker':'',$c['camera']?'camera':'',$c['lcd']?'display':'']);
        $steps[]=['title'=>'Review the selected modules','instruction'=>'Follow the approved board assembly guide for the '.implode(', ',$modules).'. Confirm that the installed modules match the design.'];
    }
    foreach($c['custom_components'] as $p){
        $steps[]=['title'=>'Inspect '.$p['name'],'instruction'=>implode(' ',array_filter([
            $p['connector']?'Check the specified interface ('.$p['connector'].').':'Confirm the mounting method and any required interface.',
            $p['notes'],$p['sdk_change_required']?'Record the approved driver and its test result.':''
        ]))];
    }
    $steps[]=['title'=>'Review power and software','instruction'=>'Verify '.$items['battery']['name'].' and the supply against the approved board documentation. Record the installed firmware version and test procedure for '.str_replace('_',' ',$d['service_mode']).'.'];
    $steps[]=['title'=>'Finish assembly and identify each unit','instruction'=>'Check the completed enclosure, label each device with a distinct serial number and prepare the inspection record. Hold any damaged unit for review.'];
    $in=$plan['inputs'];unset($in['lines']);
    return ['private_catalog'=>$privateCatalog,'design'=>$d['name'],'board'=>$board,'items'=>$items,'bom'=>$bom,'steps'=>$steps,'checks'=>$plan['checks'],
        'estimate'=>$plan['totals'],'costs'=>$in,'review'=>$plan['review'],'date'=>$plan['today']];
}

function vp3_production_row_v3(PDO $pdo,int $owner,string $id,bool $lock=false):?array
{
    $q=$pdo->prepare('SELECT * FROM vp3_hardware_batches_v3 WHERE id=? AND owner_user_id=?'.($lock?vp3_hardware_store_lock_v1($pdo):''));
    $q->execute([$id,$owner]);return $q->fetch(PDO::FETCH_ASSOC)?:null;
}

function vp3_production_history_v3(PDO $pdo,array $row,string $operation,array $detail,string $token,string $digest):void
{
    $q=$pdo->prepare('INSERT INTO vp3_hardware_batch_events_v3(batch_id,owner_user_id,revision,event_id,request_hash,operation,detail_json,created_at) VALUES(?,?,?,?,?,?,?,?)');
    $q->execute([$row['id'],$row['owner_user_id'],$row['revision'],$token,$digest,$operation,vp3_hardware_store_json_v1($detail),time()]);
}

function vp3_production_plan_v3(PDO $pdo,array $user,array $input):array
{
    $start=$input['action']==='prod_start';
    $fields=['action','owner_id','id','expected_revision','plan_revision','review'];
    if($start)$fields=[...$fields,'batch_id','name','approved'];
    vp3_hardware_fields_v1($input,$fields);
    $owner=(int)$user['id'];$id=vp3_hardware_id_v1($input['id']??null);
    if($start){
        if(($input['approved']??false)!==true)throw new InvalidArgumentException('Approve the batch plan first.');
        $batch=vp3_hardware_id_v1($input['batch_id']??null);
        $name=vp3_hardware_text_v1($input['name']??null,100,true);
        $digest=hash('sha256',vp3_hardware_store_json_v1($input));
        $prior=vp3_production_row_v3($pdo,$owner,$batch,true);
        if($prior){
            if(!hash_equals($prior['request_hash'],$digest))throw new RuntimeException('That batch reference is already used.',409);
            return ['batch'=>vp3_production_view_v3($pdo,$user,$prior)];
        }
    }
    $row=vp3_hardware_row_v1($pdo,$owner,$id,$start);
    $build=vp3_hardware_view_v1($pdo,$row);
    $plan=vp3_cost_request_v2($pdo,$user,['action'=>'cost_load','owner_id'=>$owner,'id'=>$id,'expected_revision'=>$input['expected_revision']??null]);
    if(!$plan['matches']||$plan['revision']!==($input['plan_revision']??null)||$plan['review']!==($input['review']??null))
        throw new RuntimeException('Reload and save the current estimate before planning.',409);
    if(!$start){
        $scenarios=[];
        foreach(array_unique([1,10,100,1000,$plan['inputs']['units']]) as $size){
            $params=$plan['inputs'];$params['units']=$size;
            try{$p=vp3_cost_review_v2($pdo,$user,$build,$params,false);}
            catch(InvalidArgumentException $e){$scenarios[]=['units'=>$size,'error'=>$e->getMessage()];continue;}
            $rows=[];
            foreach($p['bom'] as $part){
                $o=array_column($part['offers'],null,'key')[$part['selected']]??null;
                $rows[]=['name'=>$part['name'],'count'=>$part['count'],'cost'=>$part['cost'],'reason'=>$part['reason'],
                    'supplier'=>$part['included']?'Included':($o['supplier']??''),'available'=>$o['stock']??null];
            }
            $scenarios[]=['units'=>$size,'totals'=>$p['totals'],'items'=>$rows];
        }
        return ['scenarios'=>$scenarios];
    }
    $locked=vp3_cost_review_v2($pdo,$user,$build,$plan['inputs'],true);
    if(!hash_equals($plan['review'],$locked['review'])||$locked['totals']['missing']||in_array('block',array_column($locked['checks'],'severity'),true))
        throw new RuntimeException('Resolve missing prices, inventory changes and blocking compatibility checks before starting.',409);
    $spec=vp3_production_spec_v3($build,$locked);
    $work=['purchases'=>[],'steps'=>[],'overhead'=>null,'tested'=>0,'passed'=>0,'released'=>0,'scrapped'=>0];
    $now=time();
    $insert=$pdo->prepare("INSERT INTO vp3_hardware_batches_v3
        (id,owner_user_id,build_id,build_revision,plan_revision,request_hash,name,units,revision,stage,specification_json,work_json,created_at,updated_at)
        VALUES(?,?,?,?,?,?,?,?,1,'purchasing',?,?,?,?)");
    try{
        $insert->execute([$batch,$owner,$id,$build['revision'],$plan['revision'],$digest,$name,$locked['inputs']['units'],
            vp3_hardware_store_json_v1($spec),vp3_hardware_store_json_v1($work),$now,$now]);
    }catch(PDOException $e){
        if((string)$e->getCode()==='23000')throw new RuntimeException('Batch reference conflict. Reload production.',409);
        throw $e;
    }
    $r=vp3_production_row_v3($pdo,$owner,$batch);
    vp3_production_history_v3($pdo,$r,'start',['name'=>$name,'units'=>(int)$r['units']],$batch,$digest);
    return ['batch'=>vp3_production_view_v3($pdo,$user,$r)];
}

function vp3_production_stage_v3(array $spec,array $work):string
{
    $count=$spec['costs']['units'];
    foreach($spec['items'] as $key=>$item)if(($work['purchases'][$key]['received']??0)<$item['count'])return 'purchasing';
    if(count($work['steps'])!==count($spec['steps']))return 'assembly';
    if($work['released']+$work['scrapped']===$count&&$work['overhead']!==null)return 'closed';
    if($work['tested']<$count||$work['tested']>$work['passed']+$work['scrapped'])return 'inspection';
    return $work['overhead']===null?'costs':'ready';
}

function vp3_production_financials_v3(array $spec,array $work):array
{
    $bought=0;$ordered=0;$deliveries=0;
    foreach($work['purchases'] as $key=>$line){
        if(isset($line['paid'])){$ordered++;$bought+=$line['paid'];}
        if($line['received']===$spec['items'][$key]['count'])$deliveries++;
    }
    $in=$spec['costs'];$n=$in['units'];$actual=null;$profit=null;$perGood=null;
    if($ordered===count($spec['items'])&&$work['overhead']!==null){
        $actual=$bought+array_sum($work['overhead']);
        if($work['tested']===$n&&$work['passed']+$work['scrapped']===$n){
            if($work['passed']>0)$perGood=vp3_cost_ceil_v2($actual,$work['passed']);
            if($in['retail']||!$work['passed'])$profit=($in['retail']-($spec['estimate']['processing_each']??0))*$work['passed']-$actual;
        }
    }
    return ['parts_spend'=>$bought,'ordered'=>$ordered,'delivered'=>$deliveries,'actual'=>$actual,
        'variance'=>$actual===null?null:$actual-$spec['estimate']['batch'],'cost_per_pass'=>$perGood,
        'potential_profit'=>$profit,'profit_delta'=>$profit===null?null:$profit-$spec['estimate']['profit_batch']];
}

/** The product is resolved from the owner's saved estimate, never from a browser-supplied catalog id. */
function vp3_production_destination_v3(PDO $pdo,array $user,array $batch,array $spec,bool $lock=false):?array
{
    if(!vp3_hardware_store_ready_v1($pdo)||!vp3_hardware_store_is_admin_v1($user)
        ||(function_exists('setting')&&(string)setting('vp3_hardware_store_enabled_v1','1')!=='1'))return null;
    vp3_hardware_store_scope_v1($pdo,$user,true);
    $q=$pdo->prepare('SELECT product_id FROM vp3_hardware_plans_v2 WHERE build_id=? AND owner_user_id=?'.($lock?vp3_hardware_store_lock_v1($pdo):''));
    $q->execute([$batch['build_id'],$batch['owner_user_id']]);$product=$q->fetchColumn();
    if(!$product)return null;
    $p=vp3_hardware_store_product_row_v1($pdo,$product,$lock);
    if(!$p||$p['kind']!=='manufactured'||$p['status']==='archived'||$p['hardware_revision']!=='Build revision '.$batch['build_revision']
        ||json_decode($p['bom_json'],true,16,JSON_THROW_ON_ERROR)!==$spec['bom'])return null;
    return ['id'=>$p['id'],'revision'=>(int)$p['revision'],'title'=>$p['title'],'status'=>$p['status'],'sku'=>$p['sku'],
        'stock'=>(int)$p['stock_on_hand'],'price'=>$p['price_cents']===null?null:(int)$p['price_cents']];
}

function vp3_production_log_v3(PDO $pdo,array $r,int $before):array
{
    $q=$pdo->prepare('SELECT revision,operation,detail_json,created_at FROM vp3_hardware_batch_events_v3 WHERE batch_id=? AND owner_user_id=? AND revision<? ORDER BY revision DESC LIMIT 50');
    $q->execute([$r['id'],$r['owner_user_id'],$before]);$history=[];
    while($item=$q->fetch(PDO::FETCH_ASSOC))$history[]=['revision'=>(int)$item['revision'],'operation'=>$item['operation'],
        'at'=>gmdate('c',(int)$item['created_at']),'detail'=>json_decode($item['detail_json'],true,12,JSON_THROW_ON_ERROR)];
    return $history;
}

function vp3_production_view_v3(PDO $pdo,array $user,array $r):array
{
    $spec=json_decode($r['specification_json'],true,24,JSON_THROW_ON_ERROR);
    if($spec['private_catalog'])vp3_hardware_store_scope_v1($pdo,$user,true);
    $work=json_decode($r['work_json'],true,24,JSON_THROW_ON_ERROR);
    $q=$pdo->prepare('SELECT serial,result,report_json,released_at FROM vp3_hardware_quality_v3 WHERE batch_id=? AND owner_user_id=? ORDER BY updated_at DESC,serial');
    $q->execute([$r['id'],$r['owner_user_id']]);$units=[];
    while($line=$q->fetch(PDO::FETCH_ASSOC)){
        $units[]=['serial'=>$line['serial'],'result'=>$line['result'],'released'=>$line['released_at']!==null,
            'report'=>json_decode($line['report_json'],true,12,JSON_THROW_ON_ERROR)];
    }
    $history=vp3_production_log_v3($pdo,$r,(int)$r['revision']+1);
    return ['id'=>$r['id'],'name'=>$r['name'],'revision'=>(int)$r['revision'],'stage'=>$r['stage'],
        'build_id'=>$r['build_id'],'build_revision'=>(int)$r['build_revision'],'plan_revision'=>(int)$r['plan_revision'],
        'spec'=>$spec,'work'=>$work,'units'=>$units,'history'=>$history,'cost'=>vp3_production_financials_v3($spec,$work),
        'stock'=>vp3_batch_stock_v6($pdo,$user,$spec),
        'destination'=>vp3_production_destination_v3($pdo,$user,$r,$spec)];
}

function vp3_production_approval_v3(array $detail):void
{
    if(($detail['approved']??false)!==true)throw new InvalidArgumentException('Confirm this action before continuing.');
}

function vp3_production_purchase_v3(array $spec,array &$work,string $op,array $d):void
{
    $key=$d['key']??null;
    if(!is_string($key)||!isset($spec['items'][$key]))throw new InvalidArgumentException('Select a required component.');
    $part=$spec['items'][$key];$line=$work['purchases'][$key]??null;
    if($op==='approve'){
        vp3_hardware_fields_v1($d,['key','approved']);vp3_production_approval_v3($d);
        if($line)throw new RuntimeException('This line is already approved.',409);
        $line=['approved_at'=>gmdate('c'),'received'=>0];
    }elseif($op==='order'){
        vp3_hardware_fields_v1($d,['key','reference','paid','approved']);vp3_production_approval_v3($d);
        if(!$line||isset($line['reference']))throw new RuntimeException('Approve the line once before recording the external order.',409);
        $line['reference']=vp3_hardware_text_v1($d['reference']??null,100,true);
        $line['paid']=vp3_hardware_store_int_v1($d['paid']??null,0,999999999999,'actual line cost in cents');
        $line['ordered_at']=gmdate('c');
    }else{
        vp3_hardware_fields_v1($d,['key','received']);
        if(!isset($line['reference']))throw new RuntimeException('Record the order first.',409);
        $line['received']=vp3_hardware_store_int_v1($d['received']??null,$line['received']+1,$part['count'],'cumulative received quantity');
        $line['received_at']=gmdate('c');
    }
    $work['purchases'][$key]=$line;
}

function vp3_production_quality_v3(PDO $pdo,array $r,array &$work,array $d):void
{
    vp3_hardware_fields_v1($d,['serial','result','fit','power','function','software','note','approved']);
    vp3_production_approval_v3($d);
    $serial=strtoupper(vp3_hardware_text_v1($d['serial']??null,64,true));
    if(!preg_match('/^[A-Z0-9][A-Z0-9._-]{0,63}$/D',$serial))throw new InvalidArgumentException('Use a serial number with letters, digits, dots, hyphens or underscores.');
    $result=$d['result']??'';
    if(!in_array($result,['pass','hold','scrap'],true))throw new InvalidArgumentException('Choose a quality result.');
    $report=['note'=>vp3_hardware_text_v1($d['note']??null,600,true),'at'=>gmdate('c')];
    foreach(['fit','power','function','software'] as $k){
        if(!is_bool($d[$k]??null)||($result==='pass'&&!$d[$k]))throw new InvalidArgumentException('A passing unit needs all four recorded physical checks.');
        $report[$k]=$d[$k];
    }
    $q=$pdo->prepare('SELECT * FROM vp3_hardware_quality_v3 WHERE owner_user_id=? AND serial=?'.vp3_hardware_store_lock_v1($pdo));
    $q->execute([$r['owner_user_id'],$serial]);$prior=$q->fetch(PDO::FETCH_ASSOC);
    $json=vp3_hardware_store_json_v1($report);
    if($prior){
        if($prior['batch_id']!==$r['id']||$prior['released_at']!==null||$prior['result']==='scrap')
            throw new RuntimeException('Serial is already assigned, released or retired.',409);
        if($prior['result']==='pass')$work['passed']--;
        $pdo->prepare('UPDATE vp3_hardware_quality_v3 SET result=?,report_json=?,updated_at=? WHERE owner_user_id=? AND batch_id=? AND serial=? AND released_at IS NULL')
            ->execute([$result,$json,time(),$r['owner_user_id'],$r['id'],$serial]);
    }else{
        if($work['tested']>=(int)$r['units'])throw new RuntimeException('All units are assigned. Select an existing serial for a retest.',409);
        $pdo->prepare('INSERT INTO vp3_hardware_quality_v3(batch_id,owner_user_id,serial,result,report_json,updated_at) VALUES(?,?,?,?,?,?)')
            ->execute([$r['id'],$r['owner_user_id'],$serial,$result,$json,time()]);
        $work['tested']++;
    }
    if($result==='pass')$work['passed']++;
    if($result==='scrap')$work['scrapped']++;
}

/** A release changes physical counts only. Existing reservations, visibility and sale settings are untouched. */
function vp3_production_release_v3(PDO $pdo,array $user,array $r,array $spec,array &$work,array $d):void
{
    vp3_hardware_fields_v1($d,['approved','product_revision','count']);vp3_production_approval_v3($d);
    vp3_hardware_store_scope_v1($pdo,$user,true);
    if($r['stage']!=='ready')throw new RuntimeException('Finish assembly, resolve held units and record costs first.',409);
    $dest=vp3_production_destination_v3($pdo,$user,$r,$spec,true);
    if(!$dest||$dest['revision']!==($d['product_revision']??null))throw new RuntimeException('The linked product changed. Review it before transferring stock.',409);
    $count=$work['passed']-$work['released'];
    if($count<1||$count!==($d['count']??null)||$count+$dest['stock']>1000000)throw new RuntimeException('Review the approved count.',409);
    $move=$pdo->prepare("UPDATE vp3_hardware_quality_v3 SET product_id=?,released_at=? WHERE batch_id=? AND owner_user_id=? AND result='pass' AND released_at IS NULL");
    $move->execute([$dest['id'],time(),$r['id'],$r['owner_user_id']]);
    if($move->rowCount()!==$count)throw new RuntimeException('Inspection counts changed. Reload the batch.',409);
    $inc=$pdo->prepare("UPDATE vp3_hardware_store_products_v1 SET stock_on_hand=COALESCE(stock_on_hand,0)+?,revision=revision+1,updated_at=? WHERE id=? AND revision=? AND kind='manufactured' AND status<>'archived'");
    $inc->execute([$count,time(),$dest['id'],$dest['revision']]);
    if($inc->rowCount()!==1)throw new RuntimeException('Stock changed. Review the product again.',409);
    $work['released']+=$count;
    $work['product_id']=$dest['id'];
}

function vp3_production_change_v3(PDO $pdo,array $user,array $r,array $input):array
{
    $id=$r['id'];$owner=$r['owner_user_id'];
    $token=vp3_hardware_id_v1($input['event_id']??null);
    $digest=hash('sha256',vp3_hardware_store_json_v1($input));
    $q=$pdo->prepare('SELECT request_hash FROM vp3_hardware_batch_events_v3 WHERE owner_user_id=? AND batch_id=? AND event_id=?');
    $q->execute([$owner,$id,$token]);$seen=$q->fetchColumn();
    if($seen){
        if(hash_equals($seen,$digest))return $r;
        throw new RuntimeException('An earlier change used that reference.',409);
    }
    if(($input['revision']??null)!==(int)$r['revision'])throw new RuntimeException('Another tab changed this batch. Reload to review it.',409);
    if(in_array($r['stage'],['closed','cancelled'],true))throw new RuntimeException('This run is closed.',409);
    $spec=json_decode($r['specification_json'],true,24,JSON_THROW_ON_ERROR);
    $work=json_decode($r['work_json'],true,24,JSON_THROW_ON_ERROR);
    if($spec['private_catalog']||in_array('reserved',array_column($work['purchases'],'inventory'),true))vp3_hardware_store_scope_v1($pdo,$user,true);
    $op=$input['operation']??null;$d=$input['detail']??null;
    if(!is_array($d))throw new InvalidArgumentException('Enter the production details.');
    if(in_array($op,['reserve','unreserve'],true)){
        vp3_hardware_store_scope_v1($pdo,$user,true);
        if($op==='reserve'){
            if($r['stage']!=='purchasing')throw new RuntimeException('Purchasing is finished.',409);
            vp3_batch_reserve_v6($pdo,$spec,$work,$d);
        }else{
            vp3_hardware_fields_v1($d,['key','approved']);vp3_production_approval_v3($d);
            vp3_batch_stock_finish_v6($pdo,$work,false,vp3_hardware_text_v1($d['key']??null,100,true));
        }
    }elseif(in_array($op,['approve','order','receive'],true)){
        if($r['stage']!=='purchasing')throw new RuntimeException('Receiving is complete.',409);
        vp3_production_purchase_v3($spec,$work,$op,$d);
    }elseif($op==='step'){
        vp3_hardware_fields_v1($d,['index','note']);
        if($r['stage']!=='assembly'||count($work['steps'])!==($d['index']??null))throw new RuntimeException('Receive all components and complete the steps in order.',409);
        if(!$work['steps'])vp3_batch_stock_finish_v6($pdo,$work,true);
        $work['steps'][]=['note'=>vp3_hardware_text_v1($d['note']??null,600,true),'at'=>gmdate('c')];
    }elseif($op==='quality'){
        if(!in_array($r['stage'],['inspection','costs','ready'],true))throw new RuntimeException('Finish all assembly steps first.',409);
        vp3_production_quality_v3($pdo,$r,$work,$d);
    }elseif($op==='costs'){
        if(!in_array($r['stage'],['inspection','costs','ready'],true))throw new RuntimeException('Complete assembly first.',409);
        $fields=['labor','setup','packaging','shipping'];vp3_hardware_fields_v1($d,$fields);
        foreach($fields as $k)$work['overhead'][$k]=vp3_hardware_store_int_v1($d[$k]??null,0,999999999999,$k.' batch cost');
    }elseif($op==='release'){
        vp3_production_release_v3($pdo,$user,$r,$spec,$work,$d);
    }elseif($op==='cancel'){
        vp3_hardware_fields_v1($d,['reason','approved']);vp3_production_approval_v3($d);
        vp3_batch_stock_finish_v6($pdo,$work,false);
        $work['cancelled']=vp3_hardware_text_v1($d['reason']??null,300,true);
    }else throw new InvalidArgumentException('Unknown production action.');
    $stage=$op==='cancel'?'cancelled':vp3_production_stage_v3($spec,$work);
    $update=$pdo->prepare('UPDATE vp3_hardware_batches_v3 SET work_json=?,stage=?,updated_at=?,revision=revision+1 WHERE id=? AND owner_user_id=? AND revision=?');
    $update->execute([vp3_hardware_store_json_v1($work),$stage,time(),$id,$owner,$r['revision']]);
    if($update->rowCount()!==1)throw new RuntimeException('This run has changed. Reload it first.',409);
    $r=vp3_production_row_v3($pdo,$owner,$id);
    vp3_production_history_v3($pdo,$r,$op,$d,$token,$digest);
    return $r;
}

function vp3_production_request_v3(PDO $pdo,array $user,array $input):array
{
    if(!vp3_production_ready_v3($pdo))throw new RuntimeException('Run Database Upgrade to enable production.',503);
    if(($input['owner_id']??null)!==(int)$user['id'])throw new RuntimeException('Reopen the owner workspace.',403);
    $action=$input['action'];
    if($action==='prod_supplier'){
        require_once __DIR__.'/hardware-builds-supplier-v3.php';
        return vp3_supplier_lookup_v3($pdo,$user,$input);
    }
    return vp3_hardware_atomic_v1($pdo,$user,static function($user)use($pdo,$input,$action){
        $owner=(int)$user['id'];
        if(in_array($action,['prod_compare','prod_start'],true))return vp3_production_plan_v3($pdo,$user,$input);
        if($action==='prod_list'){
            vp3_hardware_fields_v1($input,['action','owner_id','offset']);
            $offset=vp3_hardware_store_int_v1($input['offset']??0,0,10000000,'offset');
            $q=$pdo->prepare('SELECT id,build_id,build_revision,name,units,stage,revision,updated_at FROM vp3_hardware_batches_v3 WHERE owner_user_id=? ORDER BY updated_at DESC,id LIMIT 31 OFFSET '.$offset);
            $q->execute([$owner]);$rows=$q->fetchAll(PDO::FETCH_ASSOC);
            return ['batches'=>array_slice($rows,0,30),'more'=>count($rows)>30];
        }
        if(!in_array($action,['prod_get','prod_change','prod_history'],true))throw new InvalidArgumentException('Unknown production request.');
        $write=$action==='prod_change';
        $allowed=['action','owner_id','batch_id'];
        if($action==='prod_history')$allowed[]='before_revision';
        if($write)$allowed=[...$allowed,'event_id','operation','detail','revision'];
        vp3_hardware_fields_v1($input,$allowed);
        $id=vp3_hardware_id_v1($input['batch_id']??null);
        $r=vp3_production_row_v3($pdo,$owner,$id,$write);
        if(!$r)throw new RuntimeException('No matching batch.',404);
        if($action==='prod_history'){
            $spec=json_decode($r['specification_json'],true,24,JSON_THROW_ON_ERROR);
            if($spec['private_catalog'])vp3_hardware_store_scope_v1($pdo,$user,true);
            $before=vp3_hardware_store_int_v1($input['before_revision']??null,1,(int)$r['revision']+1,'history cursor');
            return ['history'=>vp3_production_log_v3($pdo,$r,$before)];
        }
        if($write)$r=vp3_production_change_v3($pdo,$user,$r,$input);
        return ['batch'=>vp3_production_view_v3($pdo,$user,$r)];
    });
}
