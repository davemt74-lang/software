<?php
declare(strict_types=1);

/** One permanent record per issued serial. Only the latest record has a non-null current slot. */
function vp3_dispatch_install_v4(PDO $pdo,string $options):void
{
    $pdo->exec("CREATE TABLE IF NOT EXISTS vp3_hardware_dispatch_v4 (
        id CHAR(36) PRIMARY KEY,unit_id CHAR(36) NOT NULL,order_id CHAR(36) NOT NULL,product_id CHAR(36) NOT NULL,
        batch_id CHAR(36) NOT NULL,producer_id INT UNSIGNED NOT NULL,serial VARCHAR(64) NOT NULL,
        current_slot SMALLINT NULL,replacement SMALLINT NOT NULL DEFAULT 0,
        stage VARCHAR(20) NOT NULL,service VARCHAR(20) NOT NULL DEFAULT '',claim_id CHAR(36) NULL,
        warranty_days INT NOT NULL DEFAULT 0,shipped_at BIGINT NULL,warranty_until BIGINT NULL,
        tracking_number VARCHAR(100) NOT NULL DEFAULT '',delivered_at BIGINT NULL,registered_at BIGINT NULL,
        created_at BIGINT NOT NULL,updated_at BIGINT NOT NULL,
        UNIQUE(producer_id,serial),UNIQUE(unit_id,current_slot),
        FOREIGN KEY(order_id) REFERENCES vp3_hardware_store_orders_v1(id) ON DELETE RESTRICT
    )".$options);
    $pdo->exec("CREATE TABLE IF NOT EXISTS vp3_hardware_dispatch_log_v4 (
        order_id CHAR(36) NOT NULL,order_revision BIGINT NOT NULL,unit_id CHAR(36) NOT NULL,
        dispatch_id CHAR(36) NOT NULL,serial VARCHAR(64) NOT NULL,claim_id CHAR(36) NULL,
        actor_id INT UNSIGNED NOT NULL,operation VARCHAR(32) NOT NULL,note TEXT NOT NULL,created_at BIGINT NOT NULL,
        PRIMARY KEY(order_id,order_revision,unit_id),
        FOREIGN KEY(order_id) REFERENCES vp3_hardware_store_orders_v1(id) ON DELETE RESTRICT
    )".$options);
    $pdo->exec("CREATE TABLE IF NOT EXISTS vp3_hardware_reorder_v4 (
        product_id CHAR(36) PRIMARY KEY,minimum_qty INT NOT NULL,target_qty INT NOT NULL,revision BIGINT NOT NULL,
        FOREIGN KEY(product_id) REFERENCES vp3_hardware_store_products_v1(id) ON DELETE CASCADE
    )".$options);
    foreach([['vp3_hardware_dispatch_v4','idx_hd4_product','product_id,current_slot'],
        ['vp3_hardware_dispatch_v4','idx_hd4_order','order_id,current_slot'],
        ['vp3_hardware_dispatch_log_v4','idx_hd4_history','unit_id,order_revision']] as [$table,$index,$columns]){
        if($pdo->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql'){
            $q=$pdo->prepare('SELECT 1 FROM information_schema.statistics WHERE table_schema=DATABASE() AND table_name=? AND index_name=?');
            $q->execute([$table,$index]);
            if(!$q->fetchColumn())$pdo->exec("CREATE INDEX $index ON $table($columns)");
        }else $pdo->exec("CREATE INDEX IF NOT EXISTS $index ON $table($columns)");
    }
}

function vp3_dispatch_rows_v4(PDO $pdo,string $sql,array $args=[]):array
{
    $q=$pdo->prepare($sql);$q->execute($args);
    return $q->fetchAll(PDO::FETCH_ASSOC);
}

function vp3_dispatch_expect_v4(bool $valid,string $message):void
{
    if(!$valid)throw new RuntimeException($message,409);
}

function vp3_dispatch_serial_v4(array $input):string
{
    $serial=strtoupper(vp3_hardware_text_v1($input['serial']??null,64,true));
    if(!preg_match('/^[A-Z0-9][A-Z0-9._-]{0,63}$/D',$serial))throw new InvalidArgumentException('Enter the exact serial on this device.');
    return $serial;
}

function vp3_dispatch_log_v4(PDO $pdo,array $order,array $record,int $actor,string $op,string $note=''):void
{
    $pdo->prepare('INSERT INTO vp3_hardware_dispatch_log_v4
        (order_id,order_revision,unit_id,dispatch_id,serial,claim_id,actor_id,operation,note,created_at) VALUES(?,?,?,?,?,?,?,?,?,?)')
        ->execute([$order['id'],(int)$order['revision']+1,$record['unit_id'],$record['id'],$record['serial'],
            $record['claim_id']??null,$actor,$op,$note,time()]);
}

function vp3_dispatch_current_v4(PDO $pdo,string $unit,bool $lock=false):?array
{
    return vp3_dispatch_rows_v4($pdo,'SELECT * FROM vp3_hardware_dispatch_v4 WHERE unit_id=? AND current_slot=1'.
        ($lock?vp3_hardware_store_lock_v1($pdo):''),[$unit])[0]??null;
}

function vp3_dispatch_public_v4(PDO $pdo,array $record,array $order,bool $admin=false):array
{
    $safe=array_intersect_key($record,array_flip(['id','stage','service','claim_id','serial','tracking_number']));
    foreach(['warranty_days','warranty_until','shipped_at','delivered_at','registered_at'] as $key)
        $safe[$key]=$record[$key]===null?null:(int)$record[$key];
    $safe['revision']=(int)$order['revision'];
    $safe['replacement']=(bool)$record['replacement'];
    $safe['history']=vp3_dispatch_rows_v4($pdo,'SELECT serial,operation,note,created_at,claim_id FROM vp3_hardware_dispatch_log_v4
        WHERE unit_id=? AND order_id=?'.($admin?'':" AND operation NOT IN ('pick','unpick','pack')").' ORDER BY order_revision DESC',
        [$record['unit_id'],$order['id']]);
    return $safe;
}

function vp3_dispatch_owner_v4(PDO $pdo,array $unit,array $order):?array
{
    if((int)$order['owner_user_id']!==(int)$unit['owner_user_id']||$order['id']!==$unit['order_id'])return null;
    $r=vp3_dispatch_current_v4($pdo,$unit['id']);
    if(!$r||!$r['shipped_at']||$r['order_id']!==$order['id'])return null;
    return vp3_dispatch_public_v4($pdo,$r,$order);
}

/** Only manufactured products backed by a production plan require serial packing. */
function vp3_dispatch_items_v4(PDO $pdo,array $order):array
{
    $snapshot=json_decode($order['snapshot_json'],true,40,JSON_THROW_ON_ERROR);
    $products=[];
    foreach($snapshot['items']??[] as $line)if(($line['kind']??'')==='manufactured')$products[$line['product_id']]=true;
    if(!$products)return [];
    $managed=vp3_production_inventory_v3($pdo,array_keys($products));
    $items=[];
    foreach($snapshot['items'] as $i=>$line){
        if(!isset($managed[$line['product_id']]))continue;
        $lineId=$line['order_line_id']??vp3_hardware_store_order_line_id_v2($order['id'],$i);
        for($k=1;$k<=(int)$line['quantity'];$k++){
            $unit=vp3_hardware_owned_instance_id_v1($order['id'],$lineId,$k);
            $items[$unit]=['unit_id'=>$unit,'ordinal'=>$k,'title'=>$line['title'],'sku'=>$line['sku'],'product_id'=>$line['product_id']];
        }
    }
    return $items;
}

function vp3_dispatch_admin_v4(PDO $pdo,array $user,array $input):array
{
    require_once __DIR__.'/hardware-owned-v1.php';
    vp3_hardware_store_scope_v1($pdo,$user,true);
    vp3_hardware_store_fields_v1($input,['id']);
    $order=vp3_hardware_store_order_row_v1($pdo,vp3_hardware_id_v1($input['id']??null));
    vp3_dispatch_expect_v4($order['kind']==='purchase'&&!vp3_store_test_order_v1($pdo,$order)&&$order['payment_status']==='paid','Open a verified paid sale.');
    $items=vp3_dispatch_items_v4($pdo,$order);
    if($items){
        vp3_hardware_owned_register_order_v1($pdo,$order['id']);
        $known=array_column(vp3_dispatch_rows_v4($pdo,'SELECT id FROM vp3_hardware_owned_units_v1 WHERE order_id=? AND owner_user_id=?',
            [$order['id'],$order['owner_user_id']]),'id');
        vp3_dispatch_expect_v4(!array_diff(array_keys($items),$known),'The verified purchase record is unavailable.');
    }
    $choices=[];
    foreach($items as $id=>&$item){
        $r=vp3_dispatch_current_v4($pdo,$id);
        $item['record']=$r?vp3_dispatch_public_v4($pdo,$r,$order,true):null;
        $p=$item['product_id'];
        if((!$r||in_array($r['service'],['returned','repairing'],true))&&!isset($choices[$p]))
            $choices[$p]=array_column(vp3_dispatch_rows_v4($pdo,"SELECT q.serial FROM vp3_hardware_quality_v3 q
                WHERE q.product_id=? AND q.released_at IS NOT NULL AND q.result='pass'
                AND NOT EXISTS (SELECT 1 FROM vp3_hardware_dispatch_v4 d WHERE d.producer_id=q.owner_user_id AND d.serial=q.serial)
                ORDER BY q.released_at,q.serial LIMIT 50",[$p]),'serial');
    }
    unset($item);
    return ['order'=>vp3_hardware_store_order_view_v1($pdo,$order),'units'=>array_values($items),'choices'=>$choices];
}

/** Payment consumes the purchased quantity. A replacement consumes another unit. */
function vp3_dispatch_pick_v4(PDO $pdo,array $unit,array $order,string $serial,?array $prior=null,string $tracking=''):array
{
    $product=vp3_hardware_store_product_row_v1($pdo,$unit['product_id'],true);
    vp3_dispatch_expect_v4($product&&$product['kind']==='manufactured','The original manufactured listing is unavailable.');
    $rows=vp3_dispatch_rows_v4($pdo,"SELECT * FROM vp3_hardware_quality_v3 WHERE serial=? AND product_id=? AND result='pass' AND released_at IS NOT NULL".
        vp3_hardware_store_lock_v1($pdo),[$serial,$product['id']]);
    vp3_dispatch_expect_v4(count($rows)===1,'Choose one released, passed serial for this SKU.');
    $quality=$rows[0];
    $used=vp3_dispatch_rows_v4($pdo,'SELECT id FROM vp3_hardware_dispatch_v4 WHERE producer_id=? AND serial=?'.vp3_hardware_store_lock_v1($pdo),[$quality['owner_user_id'],$serial]);
    vp3_dispatch_expect_v4(!$used,'That serial is already assigned or retired.');
    $now=time();
    if($prior){
        $q=$pdo->prepare("UPDATE vp3_hardware_store_products_v1 SET stock_on_hand=stock_on_hand-1,revision=revision+1,updated_at=? WHERE id=? AND stock_on_hand>stock_reserved");
        $q->execute([$now,$product['id']]);
        vp3_dispatch_expect_v4($q->rowCount()===1,'No unreserved replacement stock remains.');
        $pdo->prepare("UPDATE vp3_hardware_dispatch_v4 SET current_slot=NULL,service='replaced',updated_at=? WHERE id=?")->execute([$now,$prior['id']]);
    }
    $id=vp3_hardware_store_uuid_v1();
    $pdo->prepare('INSERT INTO vp3_hardware_dispatch_v4 (id,unit_id,order_id,product_id,batch_id,producer_id,serial,current_slot,
        replacement,stage,warranty_days,shipped_at,warranty_until,tracking_number,created_at,updated_at) VALUES(?,?,?,?,?,?,?,1,?,?,?,?,?,?,?,?)')
        ->execute([$id,$unit['unit_id'],$order['id'],$product['id'],$quality['batch_id'],$quality['owner_user_id'],$serial,
            (int)(bool)$prior,$prior?'shipped':'picked',$prior['warranty_days']??0,$prior?$now:null,$prior['warranty_until']??null,$tracking,$now,$now]);
    return vp3_dispatch_current_v4($pdo,$unit['unit_id'],true);
}

/** The existing order transaction enforces this for every client, including older ones. */
function vp3_dispatch_ship_v4(PDO $pdo,array $order,int $actor,string $next,string $tracking,array $numbers=[],?array $delivered=null):void
{
    if(!in_array($next,['ready','shipped','completed'],true))return;
    require_once __DIR__.'/hardware-owned-v1.php';
    $items=vp3_dispatch_items_v4($pdo,$order);
    if(!$items)return;
    $now=time();
    if($next==='completed')vp3_dispatch_expect_v4($order['fulfillment_status']==='shipped','Ship the verified package before confirming delivery.');
    foreach($items as $id=>$item){
        if($delivered!==null&&!in_array($id,$delivered,true))continue;
        if($numbers)$tracking=$numbers[$id]??throw new RuntimeException('Missing shipment assignment.',409);
        $r=vp3_dispatch_current_v4($pdo,$id,true);
        vp3_dispatch_expect_v4($r&&$r['order_id']===$order['id']&&$r['product_id']===$item['product_id'],'Pick each required serial before shipping.');
        if($next==='completed'){
            vp3_dispatch_expect_v4(in_array($r['stage'],['shipped','delivered'],true),'Missing shipment record.');
            if($r['stage']==='delivered'||$r['replacement']||$r['service']==='repaired')continue;
            $pdo->prepare("UPDATE vp3_hardware_dispatch_v4 SET stage='delivered',delivered_at=?,updated_at=? WHERE id=?")->execute([$now,$now,$r['id']]);
            vp3_dispatch_log_v4($pdo,$order,$r,$actor,'delivery_confirmed');
        }else{
            vp3_dispatch_expect_v4($r['stage']==='packed','Verify each packed serial first.');
            if($next==='ready')continue;
            $until=$r['warranty_days']?$now+86400*(int)$r['warranty_days']:null;
            $pdo->prepare("UPDATE vp3_hardware_dispatch_v4 SET stage='shipped',tracking_number=?,shipped_at=?,warranty_until=?,updated_at=? WHERE id=?")
                ->execute([$tracking,$now,$until,$now,$r['id']]);
            vp3_dispatch_log_v4($pdo,$order,$r,$actor,'shipped',$tracking);
        }
    }
}

/** Owner and Store staff use separate entry points. Both serialize changes on the paid order. */
function vp3_dispatch_change_v4(PDO $pdo,array $user,array $input,bool $admin):array
{
    require_once __DIR__.'/hardware-owned-v1.php';
    vp3_hardware_store_fields_v1($input,['id','unit_id','revision','op','serial','label_id','days','note','confirmed','tracking','setup']);
    $op=$input['op']??null;
    $allowed=$admin?['pick','unpick','pack','authorize','decline','receive_return','repair','reship','replace','retire']:['register','setup','claim'];
    if(!in_array($op,$allowed,true))throw new RuntimeException('This operation is unavailable for this account.',403);
    $unitId=vp3_hardware_id_v1($input['unit_id']??null);
    $orderId=vp3_hardware_id_v1($input['id']??null);
    $now=time();
    return vp3_hardware_store_atomic_v1($pdo,static function()use($pdo,$user,$input,$admin,$op,$unitId,$orderId,$now){
        $live=$admin?vp3_hardware_store_scope_v1($pdo,$user,true):vp3_hardware_owned_scope_v1($pdo,$user);
        $actor=(int)$live['id'];
        $order=vp3_hardware_store_order_row_v1($pdo,$orderId,true);
        $owner=(int)$order['owner_user_id'];
        if(!$admin&&$owner!==$actor)throw new RuntimeException('Hardware order not found.',404);
        vp3_dispatch_expect_v4($order['payment_status']==='paid'&&$order['kind']==='purchase'&&!vp3_store_test_order_v1($pdo,$order)&&$order['paid_at']
            &&$order['stripe_payment_id']&&vp3_dispatch_rows_v4($pdo,"SELECT 1 FROM vp3_hardware_store_events_v1 WHERE order_id=? AND event_type='payment_verified'",[$orderId]),
            'This sale needs payment review.');
        vp3_dispatch_expect_v4((int)$order['revision']===($input['revision']??null),'This order changed. Refresh before trying again.');
        $item=vp3_dispatch_items_v4($pdo,$order)[$unitId]??null;
        $unit=vp3_hardware_owned_row_v1($pdo,$owner,$unitId,true);
        vp3_dispatch_expect_v4($item&&$unit['order_id']===$orderId,'Choose the purchased unit for this order.');
        $r=vp3_dispatch_current_v4($pdo,$unitId,true);
        if($op!=='pick')vp3_dispatch_expect_v4($r&&$r['order_id']===$orderId&&$r['id']===($input['label_id']??null),'This label is no longer current. Open the current hardware record.');
        $note='';$log=$r;
        if(in_array($op,['pick','unpick','pack'],true)){
            vp3_dispatch_expect_v4($order['fulfillment_status']==='processing'||($op==='unpick'&&$order['fulfillment_status']==='ready'),'Open a paid order in Processing first.');
            if($op==='pick'){
                vp3_dispatch_expect_v4(!$r,'This unit already has a serial.');
                $log=vp3_dispatch_pick_v4($pdo,$item,$order,vp3_dispatch_serial_v4($input));
            }elseif($op==='unpick'){
                vp3_dispatch_expect_v4(in_array($r['stage'],['picked','packed'],true),'Already shipped.');
                $pdo->prepare('DELETE FROM vp3_hardware_dispatch_v4 WHERE id=?')->execute([$r['id']]);
                if($order['fulfillment_status']==='ready'){
                    $pdo->prepare("UPDATE vp3_hardware_store_orders_v1 SET fulfillment_status='processing' WHERE id=?")->execute([$orderId]);
                    vp3_hardware_store_event_v1($pdo,$orderId,$actor,'fulfillment_updated',['from'=>'ready','to'=>'processing','note'=>'Package reopened for a serial check.']);
                }
            }else{
                vp3_dispatch_expect_v4($r['stage']==='picked'&&vp3_dispatch_serial_v4($input)===$r['serial'],'Recheck the serial on the package.');
                $days=vp3_hardware_store_int_v1($input['days']??null,0,3650,'warranty period in days');
                $pdo->prepare("UPDATE vp3_hardware_dispatch_v4 SET stage='packed',warranty_days=?,updated_at=? WHERE id=?")->execute([$days,$now,$r['id']]);
            }
        }elseif($op==='register'){
            vp3_dispatch_expect_v4($r['shipped_at']&&!$r['registered_at']&&$r['service']!=='retired'&&
                $r['serial']===vp3_dispatch_serial_v4($input)&&($input['confirmed']??false)===true,'Confirm receipt and match the serial on the delivered device.');
            $pdo->prepare("UPDATE vp3_hardware_dispatch_v4 SET stage='delivered',delivered_at=COALESCE(delivered_at,?),registered_at=?,updated_at=? WHERE id=?")
                ->execute([$now,$now,$now,$r['id']]);
            $pdo->prepare("UPDATE vp3_hardware_owned_units_v1 SET receipt_status='received',revision=revision+1,updated_at=? WHERE id=?")->execute([$now,$unitId]);
            vp3_hardware_owned_event_v1($pdo,['id'=>$unitId,'owner_user_id'=>$owner,'revision'=>$unit['revision']+1],
                'serial_registered','Owner confirmed delivery and serial.',['serial'=>$r['serial']]);
        }elseif($op==='setup'){
            $step=$input['setup']??null;
            vp3_dispatch_expect_v4($r['registered_at']&&!in_array($r['service'],['returned','repairing','retired'],true)
                &&in_array($step,['in_progress','installed','needs_attention'],true)&&($input['confirmed']??false)===true,'Confirm the setup status for your registered device.');
            $pdo->prepare("UPDATE vp3_hardware_owned_units_v1 SET receipt_status='received',installation_status=?,revision=revision+1,updated_at=? WHERE id=?")
                ->execute([$step,$now,$unitId]);
            $note=str_replace('_',' ',$step);
            vp3_hardware_owned_event_v1($pdo,['id'=>$unitId,'owner_user_id'=>$owner,'revision'=>$unit['revision']+1],
                'setup_reported','Owner reported setup status.',['serial'=>$r['serial'],'status'=>$step]);
        }else{
            $routes=['claim'=>[['','declined','repaired'],'requested'],'authorize'=>[['requested'],'authorized'],
                'decline'=>[['requested'],'declined'],'receive_return'=>[['authorized'],'returned'],'repair'=>[['returned'],'repairing'],
                'reship'=>[['repairing'],'repaired'],'replace'=>[['returned','repairing'],'replaced'],'retire'=>[['returned','repairing'],'retired']];
            [$from,$status]=$routes[$op];
            vp3_dispatch_expect_v4($r['registered_at']&&in_array($r['service'],$from,true),'Review the current return stage first.');
            $note=vp3_hardware_text_v1($input['note']??null,700,true);
            if($op==='claim')$log['claim_id']=vp3_hardware_store_uuid_v1();
            if($op==='authorize'){
                // Cut off the previous installation before the unit leaves its owner.
                require_once __DIR__.'/schema-metadata.php';
                if(schema_metadata_table_exists($pdo,'vp3_product_profiles_v5')){
                    $old=vp3_dispatch_rows_v4($pdo,'SELECT device_id FROM vp3_product_profiles_v5 WHERE label_id=? AND owner_user_id=?'.vp3_hardware_store_lock_v1($pdo),[$r['id'],$owner]);
                    if($device=$old[0]['device_id']??null){
                        $pdo->prepare("UPDATE vp3_connected_devices_v1 SET state='revoked',revision=revision+1,policy_revision=policy_revision+1,
                            active_unit_id=NULL,credential_hash=NULL,previous_hash=NULL,session_id=NULL,session_hash=NULL,session_until=NULL,
                            last_seen_at=NULL,report_at=NULL,report_json='{}',updated_at=? WHERE id=? AND owner_user_id=? AND owned_unit_id=?")
                            ->execute([$now,$device,$owner,$unitId]);
                        $pdo->prepare("UPDATE vp3_device_commands_v1 SET state='cancelled' WHERE device_id=? AND state IN ('queued','delivered')")->execute([$device]);
                    }
                    $pdo->prepare("UPDATE vp3_product_profiles_v5 SET revision=revision+1,device_id=NULL,alerts=0,phone_binding='',signals_json='{}' WHERE label_id=? AND owner_user_id=?")
                        ->execute([$r['id'],$owner]);
                }
            }
            if(in_array($op,['replace','reship','retire'],true)){
                vp3_dispatch_expect_v4(($input['confirmed']??false)===true,'Confirm the resolution first.');
                if($op!=='retire')$tracking=vp3_hardware_text_v1($input['tracking']??null,100,true);
                if($op!=='reship'){
                    require_once __DIR__.'/hardware-device-schema-v1.php';
                    if(vp3_device_ready_v1($pdo,true))vp3_dispatch_expect_v4(!vp3_dispatch_rows_v4($pdo,'SELECT id FROM vp3_connected_devices_v1 WHERE active_unit_id=?'.vp3_hardware_store_lock_v1($pdo),[$unitId]),'Ask the owner to disconnect the original device first.');
                    vp3_dispatch_expect_v4(!$unit['tracky_site_id'],'Ask the owner to unlink the original Tracky source first.');
                }
                $pdo->prepare('UPDATE vp3_hardware_owned_units_v1 SET receipt_status=?,installation_status=?,revision=revision+1,updated_at=? WHERE id=?')
                    ->execute([$op==='retire'?'received':'awaiting_delivery',$op==='retire'?'retired':'not_started',$now,$unitId]);
                vp3_hardware_owned_event_v1($pdo,['id'=>$unitId,'owner_user_id'=>$owner,'revision'=>$unit['revision']+1],
                    'service_resolution','Store recorded a service resolution.',['serial'=>$r['serial'],'outcome'=>$status],'purchase_record');
            }
            if($op==='replace'){
                $next=vp3_dispatch_pick_v4($pdo,$item,$order,vp3_dispatch_serial_v4($input),$r,$tracking);
                $note.=' · Replacement '.$next['serial'].' · Tracking '.$tracking;
            }elseif($op==='reship'){
                $pdo->prepare("UPDATE vp3_hardware_dispatch_v4 SET service='repaired',stage='shipped',registered_at=NULL,delivered_at=NULL,
                    tracking_number=?,shipped_at=?,updated_at=? WHERE id=?")->execute([$tracking,$now,$now,$r['id']]);
                $note.=' · Tracking '.$tracking;
            }else{
                $pdo->prepare('UPDATE vp3_hardware_dispatch_v4 SET service=?,claim_id=?,updated_at=? WHERE id=?')
                    ->execute([$status,$log['claim_id'],$now,$r['id']]);
            }
        }
        if(isset($routes[$op]))vp3_hardware_store_event_v1($pdo,$orderId,$actor,'warranty_update',[
            'unit_id'=>$unitId,'outcome'=>match($op){
                'claim'=>'request received','authorize'=>'return approved','receive_return'=>'return received','decline'=>'request declined',
                'repair'=>'repair started','replace'=>'replacement shipped','reship'=>'repaired device shipped','retire'=>'device retired'
            }]);
        vp3_dispatch_log_v4($pdo,$order,$log,$actor,$op,$note);
        $q=$pdo->prepare('UPDATE vp3_hardware_store_orders_v1 SET revision=revision+1,updated_at=? WHERE id=? AND revision=?');
        $q->execute([$now,$orderId,$order['revision']]);
        vp3_dispatch_expect_v4($q->rowCount()===1,'Refresh this order.');
        return ['saved'=>true];
    });
}
