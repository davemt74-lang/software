<?php
declare(strict_types=1);

function vp3_store_service_install_v6(PDO $pdo,string $options):void
{
    $pdo->exec("CREATE TABLE IF NOT EXISTS vp3_store_bags_v6 (
        transfer_id CHAR(36) PRIMARY KEY,owner_user_id INT UNSIGNED NOT NULL,digest CHAR(64) NOT NULL,created_at BIGINT NOT NULL,
        FOREIGN KEY(owner_user_id) REFERENCES users(id) ON DELETE CASCADE
    )".$options);
    $pdo->exec("CREATE TABLE IF NOT EXISTS vp3_store_packages_v6 (
        id CHAR(36) PRIMARY KEY,order_id CHAR(36) NOT NULL,tracking VARCHAR(100) NOT NULL,tracking_url VARCHAR(1000) NOT NULL,
        contents_json LONGTEXT NOT NULL,shipped_at BIGINT NOT NULL,delivered_at BIGINT NULL,
        UNIQUE(order_id,tracking),FOREIGN KEY(order_id) REFERENCES vp3_hardware_store_orders_v1(id)
    )".$options);
    $pdo->exec("CREATE TABLE IF NOT EXISTS vp3_store_cases_v6 (
        order_id CHAR(36) PRIMARY KEY,dispute_id VARCHAR(160) NOT NULL DEFAULT '',dispute_status VARCHAR(40) NOT NULL DEFAULT '',
        approved_cents BIGINT NOT NULL DEFAULT 0,updated_at BIGINT NOT NULL,
        FOREIGN KEY(order_id) REFERENCES vp3_hardware_store_orders_v1(id)
    )".$options);
    $pdo->exec("CREATE TABLE IF NOT EXISTS vp3_store_refunds_v6 (
        id CHAR(36) PRIMARY KEY,order_id CHAR(36) NOT NULL,unit_id CHAR(36) NULL,actor_id INT UNSIGNED NOT NULL,
        amount BIGINT NOT NULL,reason VARCHAR(300) NOT NULL,state VARCHAR(20) NOT NULL,reference_id VARCHAR(160) NULL UNIQUE,
        created_at BIGINT NOT NULL,updated_at BIGINT NOT NULL,FOREIGN KEY(order_id) REFERENCES vp3_hardware_store_orders_v1(id)
    )".$options);
    $pdo->exec("CREATE TABLE IF NOT EXISTS vp3_hardware_notices_v6 (
        owner_user_id INT UNSIGNED NOT NULL,source_kind VARCHAR(24) NOT NULL,source_seq BIGINT NOT NULL,
        phone_result VARCHAR(50) NOT NULL,created_at BIGINT NOT NULL,PRIMARY KEY(owner_user_id,source_kind,source_seq),
        FOREIGN KEY(owner_user_id) REFERENCES users(id) ON DELETE CASCADE
    )".$options);
    $pdo->exec("CREATE TABLE IF NOT EXISTS vp3_store_preferences_v6 (
        owner_user_id INT UNSIGNED PRIMARY KEY,revision BIGINT NOT NULL,phone_key CHAR(64) NOT NULL,
        enabled SMALLINT NOT NULL,after_seq BIGINT NOT NULL,FOREIGN KEY(owner_user_id) REFERENCES users(id) ON DELETE CASCADE
    )".$options);
}

function vp3_store_rates_v6(array $settings):array
{
    $rates=$settings['rates']??[];
    if(!is_array($rates)||count($rates)>30||!is_bool($settings['public_shop']??false))throw new InvalidArgumentException('Review delivery and storefront settings.');
    $clean=[];
    foreach($rates as $country=>$line){
        if(!in_array($country,$settings['allowed_countries'],true)||!is_array($line))throw new InvalidArgumentException('Choose a supported delivery country.');
        vp3_hardware_store_fields_v1($line,['base','extra','free']);
        foreach(['base','extra','free'] as $field)$clean[$country][$field]=vp3_hardware_store_int_v1($line[$field]??null,0,99999999,'rate in cents');
    }
    return $clean;
}

function vp3_store_freight_v6(array $settings,string $country,array $items,int $subtotal):?int
{
    $rate=$settings['rates'][$country]??null;
    if(!$rate)return $settings['shipping_cents'];
    if($rate['free']&&$subtotal>=$rate['free'])return 0;
    return $rate['base']+$rate['extra']*max(0,array_sum(array_column($items,'quantity'))-1);
}

/** Expand purchased lines, never informational kit contents. */
function vp3_store_pieces_v6(array $row):array
{
    require_once __DIR__.'/hardware-owned-v1.php';
    $pieces=[];
    foreach(json_decode($row['snapshot_json'],true,40,JSON_THROW_ON_ERROR)['items']??[] as $i=>$item){
        $line=$item['order_line_id']??vp3_hardware_store_order_line_id_v2($row['id'],$i);
        for($n=1;$n<=$item['quantity'];$n++){
            $unit=vp3_hardware_owned_instance_id_v1($row['id'],$line,$n);
            $pieces[$unit]=['name'=>$item['sku'].' · '.$item['title'].' #'.$n,'amount'=>$item['unit_price_cents']];
        }
    }
    return $pieces;
}

function vp3_store_packages_v6(PDO $pdo,string $id,bool $lock=false):array
{
    $q=$pdo->prepare('SELECT id,tracking,tracking_url,contents_json,shipped_at,delivered_at FROM vp3_store_packages_v6 WHERE order_id=? ORDER BY shipped_at,id'.($lock?vp3_hardware_store_lock_v1($pdo):''));
    $q->execute([$id]);$out=[];
    foreach($q as $row){
        $row['items']=json_decode($row['contents_json'],true,6,JSON_THROW_ON_ERROR);
        unset($row['contents_json']);$out[]=$row;
    }
    return $out;
}

/** The readiness test uses this exact packing check without creating shipments. */
function vp3_store_pack_v6(array $order,array $packages):array
{
    if(!array_is_list($packages)||!$packages||count($packages)>30)throw new InvalidArgumentException('Use 1 to 30 packages.');
    $remaining=vp3_store_pieces_v6($order);$tracking=[];$boxes=[];$taken=[];
    foreach($packages as $box){
        if(!is_array($box)||!is_array($box['units']??null)||!array_is_list($box['units'])||!$box['units'])throw new InvalidArgumentException('Every package needs items.');
        vp3_hardware_store_fields_v1($box,['tracking','url','units']);
        $number=vp3_hardware_text_v1($box['tracking']??null,100,true);
        $url=vp3_hardware_text_v1($box['url']??'',1000);
        $parsed=parse_url($url);
        if($url!==''&&(!is_array($parsed)||($parsed['scheme']??'')!=='https'||empty($parsed['host'])||isset($parsed['user'])||isset($parsed['pass'])||preg_match('/[\x00-\x20\x7f\\\\]/',$url)))throw new InvalidArgumentException('Use a valid HTTPS tracking link.');
        if(isset($taken[strtolower($number)]))throw new InvalidArgumentException('Use distinct tracking numbers.');
        $taken[strtolower($number)]=true;$contents=[];
        foreach($box['units'] as $id){
            if(!is_string($id)||!isset($remaining[$id]))throw new InvalidArgumentException('Pack each purchased item exactly once.');
            $tracking[$id]=$number;$contents[$id]=$remaining[$id]['name'];unset($remaining[$id]);
        }
        $boxes[]=compact('number','url','contents');
    }
    if($remaining)throw new InvalidArgumentException('Assign every item to a package.');
    return [$tracking,$boxes];
}

function vp3_store_ship_v6(PDO $pdo,array $order,int $actor,array $packages):array
{
    if(!in_array($order['fulfillment_status'],['processing','ready'],true)||vp3_store_packages_v6($pdo,$order['id'],true))
        throw new RuntimeException('Cannot replace a shipment.',409);
    [$tracking,$boxes]=vp3_store_pack_v6($order,$packages);
    foreach($boxes as $box){
        $pdo->prepare('INSERT INTO vp3_store_packages_v6(id,order_id,tracking,tracking_url,contents_json,shipped_at) VALUES(?,?,?,?,?,?)')
            ->execute([vp3_hardware_store_uuid_v1(),$order['id'],$box['number'],$box['url'],vp3_hardware_store_json_v1($box['contents']),time()]);
    }
    $first=reset($tracking);
    vp3_dispatch_ship_v4($pdo,$order,$actor,'shipped',$first,$tracking);
    return [$first,$boxes[0]['url']];
}

function vp3_store_delivered_v6(PDO $pdo,array $user,array $input):array
{
    return vp3_hardware_store_atomic_v1($pdo,static function()use($pdo,$user,$input){
        $actor=(int)vp3_hardware_store_scope_v1($pdo,$user,true)['id'];
        $row=vp3_hardware_store_order_row_v1($pdo,vp3_hardware_id_v1($input['id']??null),true);
        if(vp3_store_test_order_v1($pdo,$row)||$row['payment_status']!=='paid'||$row['fulfillment_status']!=='shipped'||($input['expected_revision']??null)!==(int)$row['revision']||($input['confirmed']??false)!==true)
            throw new RuntimeException('Review the shipped order and confirm delivery.',409);
        $pending=[];$target=null;
        foreach(vp3_store_packages_v6($pdo,$row['id'],true) as $p){
            if($p['delivered_at'])continue;
            if($p['id']===($input['package']??null))$target=$p;else $pending[]=$p;
        }
        if(!$target)throw new RuntimeException('Choose an outstanding shipment.',409);
        $pdo->prepare('UPDATE vp3_store_packages_v6 SET delivered_at=? WHERE id=?')->execute([time(),$target['id']]);
        vp3_dispatch_ship_v4($pdo,$row,$actor,'completed','',[],array_keys($target['items']));
        $pdo->prepare('UPDATE vp3_hardware_store_orders_v1 SET revision=revision+1,fulfillment_status=?,updated_at=? WHERE id=?')
            ->execute([$pending?'shipped':'completed',time(),$row['id']]);
        vp3_hardware_store_event_v1($pdo,$row['id'],$actor,'package_delivered',['tracking_number'=>$target['tracking'],'complete'=>!$pending]);
        return ['order'=>vp3_hardware_store_order_view_v1($pdo,vp3_hardware_store_order_row_v1($pdo,$row['id']))];
    });
}
