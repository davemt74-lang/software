<?php
declare(strict_types=1);

/** Purchase-backed hardware records. Native Tracky/HomeServer retains device authority. */
require_once __DIR__.'/hardware-store-v1.php';

function vp3_hardware_owned_install_v1(PDO $pdo): void
{
    if ($pdo->inTransaction()) throw new LogicException('Install My hardware outside a transaction.');
    $mysql=$pdo->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql';
    $options=$mysql?' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci':'';
    $pdo->exec("CREATE TABLE IF NOT EXISTS vp3_hardware_owned_orders_v1 (
        order_id CHAR(36) NOT NULL PRIMARY KEY,owner_user_id INT UNSIGNED NOT NULL,
        snapshot_sha256 CHAR(64) NOT NULL,instance_count INT NOT NULL,created_at BIGINT NOT NULL,
        FOREIGN KEY(order_id) REFERENCES vp3_hardware_store_orders_v1(id) ON DELETE RESTRICT,
        FOREIGN KEY(owner_user_id) REFERENCES users(id) ON DELETE CASCADE
    )".$options);
    $pdo->exec("CREATE TABLE IF NOT EXISTS vp3_hardware_owned_units_v1 (
        id CHAR(36) NOT NULL PRIMARY KEY,owner_user_id INT UNSIGNED NOT NULL,
        order_id CHAR(36) NOT NULL,order_line_id CHAR(36) NOT NULL,unit_ordinal INT NOT NULL,quantity INT NOT NULL,
        snapshot_json LONGTEXT NOT NULL,snapshot_sha256 CHAR(64) NOT NULL,
        name VARCHAR(80) NOT NULL,location VARCHAR(160) NOT NULL DEFAULT '',
        receipt_status VARCHAR(24) NOT NULL DEFAULT 'awaiting_delivery',installation_status VARCHAR(24) NOT NULL DEFAULT 'not_started',
        notes TEXT NOT NULL,substitutions TEXT NOT NULL,build_id CHAR(36) NULL,recorded_build_revision BIGINT NULL,
        tracky_site_id VARCHAR(100) NULL,tracky_source_id VARCHAR(128) NULL,
        revision BIGINT NOT NULL DEFAULT 1,created_at BIGINT NOT NULL,updated_at BIGINT NOT NULL,
        UNIQUE(order_id,order_line_id,unit_ordinal),UNIQUE(id,owner_user_id),UNIQUE(owner_user_id,build_id),
        FOREIGN KEY(order_id) REFERENCES vp3_hardware_store_orders_v1(id) ON DELETE RESTRICT,
        FOREIGN KEY(owner_user_id) REFERENCES users(id) ON DELETE CASCADE,
        FOREIGN KEY(build_id,owner_user_id) REFERENCES vp3_hardware_builds_v1(id,owner_user_id) ON DELETE RESTRICT
    )".$options);
    $sequence=$mysql?'BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY':'INTEGER PRIMARY KEY AUTOINCREMENT';
    $pdo->exec("CREATE TABLE IF NOT EXISTS vp3_hardware_owned_events_v1 (
        event_sequence $sequence,id CHAR(36) NOT NULL UNIQUE,unit_id CHAR(36) NOT NULL,owner_user_id INT UNSIGNED NOT NULL,
        revision BIGINT NOT NULL,event_type VARCHAR(40) NOT NULL,source VARCHAR(24) NOT NULL,summary VARCHAR(200) NOT NULL,
        detail_json LONGTEXT NOT NULL,created_at BIGINT NOT NULL,
        UNIQUE(unit_id,revision),FOREIGN KEY(unit_id,owner_user_id) REFERENCES vp3_hardware_owned_units_v1(id,owner_user_id) ON DELETE CASCADE
    )".$options);
    foreach ([['vp3_hardware_owned_units_v1','idx_hardware_owned_owner_v1','owner_user_id,created_at,id'],
        ['vp3_hardware_owned_events_v1','idx_hardware_owned_history_v1','owner_user_id,unit_id,event_sequence']] as [$table,$name,$columns]) {
        if ($mysql) {$q=$pdo->prepare('SELECT 1 FROM information_schema.statistics WHERE table_schema=DATABASE() AND table_name=? AND index_name=?');$q->execute([$table,$name]);if(!$q->fetchColumn())$pdo->exec('CREATE INDEX '.$name.' ON '.$table.'('.$columns.')');}
        else $pdo->exec('CREATE INDEX IF NOT EXISTS '.$name.' ON '.$table.'('.$columns.')');
    }
}

function vp3_hardware_owned_ready_v1(PDO $pdo): bool
{
    try {
        foreach (['vp3_hardware_owned_orders_v1'=>'order_id,owner_user_id,snapshot_sha256,instance_count,created_at',
            'vp3_hardware_owned_units_v1'=>'id,owner_user_id,order_id,order_line_id,unit_ordinal,quantity,snapshot_json,snapshot_sha256,name,location,receipt_status,installation_status,notes,substitutions,build_id,recorded_build_revision,tracky_site_id,tracky_source_id,revision,created_at,updated_at',
            'vp3_hardware_owned_events_v1'=>'event_sequence,id,unit_id,owner_user_id,revision,event_type,source,summary,detail_json,created_at'] as $table=>$columns) {
            if ($pdo->query('SELECT '.$columns.' FROM '.$table.' WHERE 1=0')===false) return false;
        }
        return true;
    } catch (PDOException) {return false;}
}

function vp3_hardware_owned_scope_v1(PDO $pdo,array $user): array
{
    // Purchased records remain available when new Store checkout is disabled.
    $live=vp3_hardware_scope_v1($pdo,$user);
    if (!vp3_hardware_owned_ready_v1($pdo)||!vp3_hardware_store_ready_v1($pdo)) throw new RuntimeException('Run Database Upgrade to enable My hardware.',503);
    return $live;
}

function vp3_hardware_owned_instance_id_v1(string $orderId,string $lineId,int $ordinal): string
{
    $bytes=substr(hash('sha256','vp3-owned-hardware-v1|'.$orderId.'|'.$lineId.'|'.$ordinal,true),0,16);
    $bytes[6]=chr((ord($bytes[6])&15)|80);$bytes[8]=chr((ord($bytes[8])&63)|128);$hex=bin2hex($bytes);
    return substr($hex,0,8).'-'.substr($hex,8,4).'-'.substr($hex,12,4).'-'.substr($hex,16,4).'-'.substr($hex,20);
}

function vp3_hardware_owned_event_v1(PDO $pdo,array $row,string $type,string $summary,array $detail,string $source='user_report'): void
{
    $pdo->prepare('INSERT INTO vp3_hardware_owned_events_v1(id,unit_id,owner_user_id,revision,event_type,source,summary,detail_json,created_at) VALUES(?,?,?,?,?,?,?,?,?)')
        ->execute([vp3_hardware_store_uuid_v1(),$row['id'],(int)$row['owner_user_id'],(int)$row['revision'],$type,$source,$summary,vp3_hardware_store_json_v1($detail),time()]);
}

/** Internal payment hook. Order lock is first, matching payment reconciliation. No DDL or owner lock. */
function vp3_hardware_owned_register_order_v1(PDO $pdo,string $orderId): int
{
    $orderId=vp3_hardware_id_v1($orderId);
    if (!vp3_hardware_owned_ready_v1($pdo)) throw new RuntimeException('My hardware storage is unavailable.',503);
    return vp3_hardware_store_atomic_v1($pdo,static function()use($pdo,$orderId):int{
        $order=vp3_hardware_store_order_row_v1($pdo,$orderId,true);
        // A paid label alone is insufficient. This event is written only after
        // server-side provider verification and successful stock allocation.
        $q=$pdo->prepare("SELECT 1 FROM vp3_hardware_store_events_v1 WHERE order_id=? AND event_type='payment_verified' LIMIT 1");$q->execute([$orderId]);
        if ($order['kind']!=='purchase'||vp3_store_test_order_v1($pdo,$order)||empty($order['paid_at'])||empty($order['stripe_payment_id'])||!$q->fetchColumn()) return 0;
        $hash=hash('sha256',$order['snapshot_json']);
        $q=$pdo->prepare('SELECT snapshot_sha256,owner_user_id FROM vp3_hardware_owned_orders_v1 WHERE order_id=?');$q->execute([$orderId]);$registered=$q->fetch(PDO::FETCH_ASSOC);
        if ($registered) {
            if ((int)$registered['owner_user_id']!==(int)$order['owner_user_id']||!hash_equals($registered['snapshot_sha256'],$hash)) throw new RuntimeException('The original purchased hardware record needs review.',409);
            return 0;
        }
        $snapshot=json_decode($order['snapshot_json'],true,40,JSON_THROW_ON_ERROR);$items=$snapshot['items']??null;
        if (!is_array($items)||!array_is_list($items)||!$items||count($items)>VP3_HARDWARE_STORE_MAX_LINES_V1) throw new RuntimeException('The purchased item list needs review.',409);
        $seen=[];$count=0;$owner=(int)$order['owner_user_id'];$now=time();
        foreach ($items as $index=>$line) {
            if (!is_array($line)||!in_array($line['kind']??null,['kit','manufactured','accessory'],true)) throw new RuntimeException('The purchased item identity needs review.',409);
            $lineId=vp3_hardware_id_v1($line['order_line_id']??vp3_hardware_store_order_line_id_v2($orderId,$index));
            if (isset($seen[$lineId])) throw new RuntimeException('The purchased item identity is duplicated.',409);
            $seen[$lineId]=true;$quantity=vp3_hardware_store_int_v1($line['quantity']??null,1,99,'purchased quantity');
            vp3_hardware_id_v1($line['product_id']??null);
            $json=vp3_hardware_store_json_v1($line);$lineHash=hash('sha256',$json);
            // Loose components retain their purchased quantity as one inventory
            // line. A kit's informational children never become duplicate stock.
            $grouped=$line['kind']==='accessory';$instances=$grouped?1:$quantity;
            for ($unit=1;$unit<=$instances;$unit++) {
                $ordinal=$grouped?0:$unit;$id=vp3_hardware_owned_instance_id_v1($orderId,$lineId,$ordinal);
                $title=vp3_hardware_text_v1($line['title']??'',160,true);
                $suffix=!$grouped&&$quantity>1?' · '.$unit.' of '.$quantity:'';
                preg_match('/\A.{0,'.(80-preg_match_all('/./us',$suffix)).'}/us',$title,$match);$name=($match[0]??$title).$suffix;
                $pdo->prepare("INSERT INTO vp3_hardware_owned_units_v1(id,owner_user_id,order_id,order_line_id,unit_ordinal,quantity,snapshot_json,snapshot_sha256,name,notes,substitutions,revision,created_at,updated_at) VALUES(?,?,?,?,?,?,?,?,?,'','',1,?,?)")
                    ->execute([$id,$owner,$orderId,$lineId,$ordinal,$grouped?$quantity:1,$json,$lineHash,$name,$now,$now]);
                vp3_hardware_owned_event_v1($pdo,['id'=>$id,'owner_user_id'=>$owner,'revision'=>1],'purchase_registered','Verified purchase added to My hardware.',
                    ['order_id'=>$orderId,'order_line_id'=>$lineId,'unit_ordinal'=>$ordinal,'quantity'=>$grouped?$quantity:1],'purchase_record');
                $count++;
            }
        }
        $pdo->prepare('INSERT INTO vp3_hardware_owned_orders_v1(order_id,owner_user_id,snapshot_sha256,instance_count,created_at) VALUES(?,?,?,?,?)')->execute([$orderId,$owner,$hash,$count,$now]);
        return $count;
    });
}

function vp3_hardware_owned_pending_orders_v1(PDO $pdo,int $owner,int $limit): array
{
    $limit=max(1,min(11,$limit));
    $q=$pdo->prepare("SELECT o.id FROM vp3_hardware_store_orders_v1 o WHERE o.owner_user_id=? AND o.kind='purchase' AND ".vp3_store_history_filter_v1($pdo)." AND o.paid_at IS NOT NULL AND o.stripe_payment_id IS NOT NULL
        AND EXISTS(SELECT 1 FROM vp3_hardware_store_events_v1 e WHERE e.order_id=o.id AND e.event_type='payment_verified')
        AND NOT EXISTS(SELECT 1 FROM vp3_hardware_owned_orders_v1 r WHERE r.order_id=o.id) ORDER BY o.created_at,o.id LIMIT ".$limit);
    $q->execute([$owner]);return $q->fetchAll(PDO::FETCH_COLUMN);
}

/** Bounded backfill advances through durable registration markers, including later refunds. */
function vp3_hardware_owned_reconcile_v1(PDO $pdo,int $owner,int $limit=10): array
{
    $limit=max(1,min(10,$limit));$ids=vp3_hardware_owned_pending_orders_v1($pdo,$owner,$limit+1);$count=0;
    foreach (array_slice($ids,0,$limit) as $id) $count+=vp3_hardware_owned_register_order_v1($pdo,(string)$id);
    return ['created'=>$count,'pending'=>count($ids)>$limit];
}

function vp3_hardware_owned_row_v1(PDO $pdo,int $owner,string $id,bool $lock=false): array
{
    $q=$pdo->prepare('SELECT * FROM vp3_hardware_owned_units_v1 WHERE id=? AND owner_user_id=?'.($lock?vp3_hardware_store_lock_v1($pdo):''));$q->execute([$id,$owner]);
    return $q->fetch(PDO::FETCH_ASSOC)?:throw new RuntimeException('Purchased hardware not found.',404);
}

function vp3_hardware_owned_history_v1(PDO $pdo,array $row,int $before=0): array
{
    $q=$pdo->prepare('SELECT * FROM vp3_hardware_owned_events_v1 WHERE unit_id=? AND owner_user_id=?'.($before>0?' AND event_sequence<?':'').' ORDER BY event_sequence DESC LIMIT 51');
    $q->execute([$row['id'],(int)$row['owner_user_id'],...($before>0?[$before]:[])]);$events=$q->fetchAll(PDO::FETCH_ASSOC);$more=count($events)>50;$events=array_slice($events,0,50);
    return ['timeline'=>array_map(static fn(array $event):array=>['id'=>$event['id'],'sequence'=>(int)$event['event_sequence'],'revision'=>(int)$event['revision'],
        'type'=>$event['event_type'],'summary'=>$event['summary'],'source'=>$event['source'],'created_at'=>gmdate('c',(int)$event['created_at']),
        'detail'=>json_decode($event['detail_json'],true,32,JSON_THROW_ON_ERROR)],$events),
        'timeline_more'=>$more,'next_before'=>$more?(int)$events[count($events)-1]['event_sequence']:null];
}

function vp3_hardware_owned_purchase_draft_v1(array $line): ?array
{
    // An explicit null in a current snapshot means its purchased component
    // composition requires review. Only legacy snapshots lacking this field
    // can use an attached historical build as their frozen configuration.
    $draft=array_key_exists('purchased_builder_draft',$line)?$line['purchased_builder_draft']:($line['build']['draft']??null);
    if (!is_array($draft)) return null;
    try {return vp3_hardware_draft_v1($draft);} catch (InvalidArgumentException) {return null;}
}

function vp3_hardware_owned_tracky_sources_v1(PDO $pdo,array $user): array
{
    if (!function_exists('vp3_hardware_tracky_sources_v1')&&is_file(__DIR__.'/hardware-tracky-v1.php')) require_once __DIR__.'/hardware-tracky-v1.php';
    return function_exists('vp3_hardware_tracky_sources_v1')?vp3_hardware_tracky_sources_v1($pdo,$user):['available'=>false,'reason'=>'Tracky integration is unavailable.','sources'=>[]];
}

function vp3_hardware_owned_tracky_view_v1(PDO $pdo,array $user,array $row,int $before=0,bool $withEvents=true): array
{
    if (!function_exists('vp3_hardware_tracky_view_v1')&&is_file(__DIR__.'/hardware-tracky-v1.php')) require_once __DIR__.'/hardware-tracky-v1.php';
    return function_exists('vp3_hardware_tracky_view_v1')?vp3_hardware_tracky_view_v1($pdo,$user,$row,$before,$withEvents)
        :['available'=>false,'status'=>'not_linked','paired'=>false,'events'=>[],'reason'=>'No Tracky connection is linked.'];
}

function vp3_hardware_owned_view_v1(PDO $pdo,array $user,array $row,bool $detail=true): array
{
    $owner=(int)$user['id'];if ((int)$row['owner_user_id']!==$owner) throw new RuntimeException('Purchased hardware not found.',404);
    $line=json_decode($row['snapshot_json'],true,40,JSON_THROW_ON_ERROR);
    $order=vp3_hardware_store_order_row_v1($pdo,$row['order_id']);
    if ((int)$order['owner_user_id']!==$owner) throw new RuntimeException('Purchased hardware not found.',404);
    $draft=vp3_hardware_owned_purchase_draft_v1($line);$build=null;
    if ($row['build_id']!==null) {
        $buildRow=vp3_hardware_row_v1($pdo,$owner,$row['build_id']);
        if($detail){$build=vp3_hardware_view_v1($pdo,$buildRow);$build['name']=$build['draft']['name'];}
        else $build=['id'=>$buildRow['id'],'revision'=>(int)$buildRow['revision'],'name'=>$buildRow['title'],'archived'=>(bool)$buildRow['archived'],
            'draft'=>['name'=>$buildRow['title']],'sdk'=>['reported_version'=>$buildRow['reported_sdk_version'],'verified_version'=>null,'events'=>[]]];
    }
    $out=['id'=>$row['id'],'revision'=>(int)$row['revision'],'name'=>$row['name'],'location'=>$row['location'],
        'purchase'=>['order_id'=>$row['order_id'],'order_line_id'=>$row['order_line_id'],'unit_ordinal'=>(int)$row['unit_ordinal'],'quantity'=>(int)$row['quantity'],
            'product_id'=>$line['product_id'],'title'=>$line['title'],'sku'=>$line['sku'],'kind'=>$line['kind'],'hardware_revision'=>$line['hardware_revision']??'',
            'kit_id'=>$line['kit_id']??($line['build']['kit_id']??null),'line'=>$line],
        'commercial'=>['payment_status'=>$order['payment_status'],'fulfillment_status'=>$order['fulfillment_status'],'paid_at'=>$order['paid_at']?gmdate('c',(int)$order['paid_at']):null,
            'tracking_number'=>$order['tracking_number'],'tracking_url'=>$order['tracking_url'],'purchase_verified'=>true],
        'setup'=>['receipt_status'=>$row['receipt_status'],'installation_status'=>$row['installation_status'],'notes'=>$row['notes'],'substitutions'=>$row['substitutions'],'source'=>'user_report'],
        'build_id'=>$row['build_id'],'build'=>$build,'can_create_build'=>$row['build_id']===null&&$draft!==null,
        'build_unavailable_reason'=>$draft===null?'This purchase needs a reviewed Builder configuration. Link a reviewed saved build.':null,
        'tracky'=>vp3_hardware_owned_tracky_view_v1($pdo,$user,$row,0,$detail),
        'created_at'=>gmdate('c',(int)$row['created_at']),'updated_at'=>gmdate('c',(int)$row['updated_at'])];
    require_once __DIR__.'/hardware-device-v1.php';
    if($detail&&$line['kind']==='manufactured')$out['dispatch']=vp3_dispatch_owner_v4($pdo,$row,$order);
    $out['device_connection']=(new Vp3DeviceServiceV1($pdo))->forUnit($user,$row['id']);
    return $out+($detail?vp3_hardware_owned_history_v1($pdo,$row):['timeline'=>[],'timeline_more'=>false,'next_before'=>null]);
}

function vp3_hardware_owned_draft_v1(array $draft): array
{
    vp3_hardware_fields_v1($draft,['name','location','receipt_status','installation_status','notes','substitutions']);
    if (!in_array($draft['receipt_status']??null,['awaiting_delivery','received'],true)
        ||!in_array($draft['installation_status']??null,['not_started','in_progress','installed','needs_attention','retired'],true)) throw new InvalidArgumentException('Choose the reported receipt and installation status.');
    if ($draft['receipt_status']!=='received'&&$draft['installation_status']!=='not_started') throw new InvalidArgumentException('Report this hardware received before recording its installation.');
    return ['name'=>vp3_hardware_text_v1($draft['name']??null,80,true),'location'=>vp3_hardware_text_v1($draft['location']??'',160),
        'receipt_status'=>$draft['receipt_status'],'installation_status'=>$draft['installation_status'],
        'notes'=>vp3_hardware_text_v1($draft['notes']??'',2000),'substitutions'=>vp3_hardware_text_v1($draft['substitutions']??'',2000)];
}

function vp3_hardware_owned_save_v1(PDO $pdo,array $user,string $id,int $expected,array $draft): array
{
    $draft=vp3_hardware_owned_draft_v1($draft);
    return vp3_hardware_atomic_v1($pdo,$user,static function(array $live)use($pdo,$id,$expected,$draft):array{
        $live=vp3_hardware_owned_scope_v1($pdo,$live);$row=vp3_hardware_owned_row_v1($pdo,(int)$live['id'],$id,true);$revision=(int)$row['revision'];
        $same=true;foreach ($draft as $key=>$value) if ($row[$key]!==$value) $same=false;
        if ($same&&in_array($expected,[$revision,$revision-1],true)) return vp3_hardware_owned_view_v1($pdo,$live,$row);
        if ($expected!==$revision) throw new RuntimeException('This hardware record changed. Reload it before saving.',409);
        $q=$pdo->prepare('UPDATE vp3_hardware_owned_units_v1 SET name=?,location=?,receipt_status=?,installation_status=?,notes=?,substitutions=?,revision=revision+1,updated_at=? WHERE id=? AND owner_user_id=? AND revision=?');
        $q->execute([...array_values($draft),time(),$id,(int)$live['id'],$expected]);
        if ($q->rowCount()!==1) throw new RuntimeException('This hardware record changed. Reload it before saving.',409);
        $row=vp3_hardware_owned_row_v1($pdo,(int)$live['id'],$id);
        vp3_hardware_owned_event_v1($pdo,$row,'setup_reported','Owner updated the hardware installation record.',$draft);
        return vp3_hardware_owned_view_v1($pdo,$live,$row);
    });
}

/** Each physical unit gets an independent saved configuration. Existing builds require explicit linking. */
function vp3_hardware_owned_build_v1(PDO $pdo,array $user,string $id,int $expected,?string $existingId=null,?int $buildRevision=null): array
{
    return vp3_hardware_atomic_v1($pdo,$user,static function(array $live)use($pdo,$id,$expected,$existingId,$buildRevision):array{
        $live=vp3_hardware_owned_scope_v1($pdo,$live);$owner=(int)$live['id'];$row=vp3_hardware_owned_row_v1($pdo,$owner,$id,true);$revision=(int)$row['revision'];
        if ($row['build_id']!==null&&($existingId===null||$existingId===$row['build_id'])&&in_array($expected,[$revision,$revision-1],true)) {
            $view=vp3_hardware_owned_view_v1($pdo,$live,$row);return ['item'=>$view,'build'=>$view['build']];
        }
        if ($expected!==$revision) throw new RuntimeException('This hardware record changed. Reload it before choosing a build.',409);
        if ($row['build_id']!==null) throw new RuntimeException('This hardware already has a saved build. Open that build to update its configuration.',409);
        if ($existingId!==null) {
            $buildRow=vp3_hardware_row_v1($pdo,$owner,$existingId,true);
            if ((bool)$buildRow['archived']||(int)$buildRow['revision']!==$buildRevision) throw new RuntimeException('This saved build changed or was archived. Reload it before linking.',409);
            $q=$pdo->prepare('SELECT id FROM vp3_hardware_owned_units_v1 WHERE owner_user_id=? AND build_id=?');$q->execute([$owner,$existingId]);
            if ($q->fetchColumn()) throw new RuntimeException('This saved build already belongs to another purchased unit. Create an independent build for this unit.',409);
            $build=vp3_hardware_view_v1($pdo,$buildRow);$buildId=$existingId;
        } else {
            $line=json_decode($row['snapshot_json'],true,40,JSON_THROW_ON_ERROR);$draft=vp3_hardware_owned_purchase_draft_v1($line);
            if ($draft===null) throw new RuntimeException('This purchase needs a reviewed Builder configuration. Link a reviewed saved build.',409);
            $draft['name']=$row['name'];$buildId=vp3_hardware_store_uuid_v1();$build=vp3_hardware_save_v1($pdo,$live,$buildId,0,$draft);
        }
        $q=$pdo->prepare('UPDATE vp3_hardware_owned_units_v1 SET build_id=?,recorded_build_revision=?,revision=revision+1,updated_at=? WHERE id=? AND owner_user_id=? AND revision=?');$q->execute([$buildId,$build['revision'],time(),$id,$owner,$expected]);
        if ($q->rowCount()!==1) throw new RuntimeException('This hardware record changed. Reload it before choosing a build.',409);
        $row=vp3_hardware_owned_row_v1($pdo,$owner,$id);
        vp3_hardware_owned_event_v1($pdo,$row,'build_linked',$existingId?'Owner linked a reviewed saved build.':'Created a separate build from the purchased configuration.',
            ['build_id'=>$buildId,'build_revision'=>$build['revision'],'configuration'=>$build['draft'],'source'=>$existingId?'owner_selected':'purchase_snapshot']);
        return ['item'=>vp3_hardware_owned_view_v1($pdo,$live,$row),'build'=>$build];
    });
}

/** Called by a successful Builder save in its owner-serialized transaction. */
function vp3_hardware_owned_build_updated_v1(PDO $pdo,array $user,array $build): void
{
    if (!vp3_hardware_owned_ready_v1($pdo)) return;
    vp3_hardware_atomic_v1($pdo,$user,static function(array $live)use($pdo,$build):void{
        $owner=(int)$live['id'];$buildId=vp3_hardware_id_v1($build['id']??null);$buildRevision=vp3_hardware_revision_v1($build['revision']??null);
        $q=$pdo->prepare('SELECT * FROM vp3_hardware_owned_units_v1 WHERE owner_user_id=? AND build_id=?'.vp3_hardware_store_lock_v1($pdo));$q->execute([$owner,$buildId]);$row=$q->fetch(PDO::FETCH_ASSOC);
        if(!$row||(int)$row['recorded_build_revision']>=$buildRevision)return;
        $draft=vp3_hardware_draft_v1($build['draft']??[]);$revision=(int)$row['revision'];
        $q=$pdo->prepare('UPDATE vp3_hardware_owned_units_v1 SET recorded_build_revision=?,revision=revision+1,updated_at=? WHERE id=? AND owner_user_id=? AND revision=?');$q->execute([$buildRevision,time(),$row['id'],$owner,$revision]);
        if($q->rowCount()!==1)throw new RuntimeException('This hardware record changed while saving its configuration.',409);
        $row=vp3_hardware_owned_row_v1($pdo,$owner,$row['id']);
        vp3_hardware_owned_event_v1($pdo,$row,'configuration_reported','Owner updated the linked hardware configuration.',
            ['build_id'=>$buildId,'build_revision'=>$buildRevision,'configuration'=>$draft,'source'=>'user_report']);
    });
}

function vp3_hardware_owned_tracky_link_v1(PDO $pdo,array $user,string $id,int $expected,?string $siteId,?string $sourceId): array
{
    return vp3_hardware_atomic_v1($pdo,$user,static function(array $live)use($pdo,$id,$expected,$siteId,$sourceId):array{
        $live=vp3_hardware_owned_scope_v1($pdo,$live);$row=vp3_hardware_owned_row_v1($pdo,(int)$live['id'],$id,true);$revision=(int)$row['revision'];
        if ($siteId!==null) {
            if (!function_exists('vp3_hardware_tracky_validate_v1')&&is_file(__DIR__.'/hardware-tracky-v1.php')) require_once __DIR__.'/hardware-tracky-v1.php';
            if (!function_exists('vp3_hardware_tracky_validate_v1')) throw new RuntimeException('Tracky integration is unavailable.',503);
            $binding=vp3_hardware_tracky_validate_v1($pdo,$live,$siteId,$sourceId??'');$siteId=$binding['site_id'];$sourceId=$binding['source_id'];
        } else $sourceId=null;
        if ($row['tracky_site_id']===$siteId&&$row['tracky_source_id']===$sourceId&&in_array($expected,[$revision,$revision-1],true)) return vp3_hardware_owned_view_v1($pdo,$live,$row);
        if ($expected!==$revision) throw new RuntimeException('This hardware record changed. Reload it before changing its Tracky link.',409);
        $q=$pdo->prepare('UPDATE vp3_hardware_owned_units_v1 SET tracky_site_id=?,tracky_source_id=?,revision=revision+1,updated_at=? WHERE id=? AND owner_user_id=? AND revision=?');
        $q->execute([$siteId,$sourceId,time(),$id,(int)$live['id'],$expected]);if($q->rowCount()!==1)throw new RuntimeException('This hardware record changed. Reload it first.',409);
        $row=vp3_hardware_owned_row_v1($pdo,(int)$live['id'],$id);
        vp3_hardware_owned_event_v1($pdo,$row,$siteId===null?'tracky_unlinked':'tracky_linked',$siteId===null?'Owner removed the Tracky context link.':'Owner linked existing Tracky context.',
            ['site_id'=>$siteId,'source_id'=>$sourceId,'grants_device_authority'=>false]);
        return vp3_hardware_owned_view_v1($pdo,$live,$row);
    });
}

// Owner evidence is recorded against the purchased unit and current revision only.
// It never updates a device report, permission, verified SDK or installation state.
function vp3_hardware_bench_v1(PDO $pdo,array $user,string $id,int $revision,array $input):array
{
    $result=$input['result']??null;$test=$input['test']??null;
    if(!in_array($result,['passed','failed'],true)||!in_array($test,['audio','camera','display','power','reconnect'],true))
        throw new InvalidArgumentException('Choose the physical test and observed result.');
    $fields=['test'=>$test,'result'=>$result];
    foreach(['board'=>80,'sdk'=>64,'observation'=>600] as $key=>$size)
        $fields[$key]=vp3_hardware_text_v1($input[$key]??null,$size,true);
    return vp3_hardware_atomic_v1($pdo,$user,static function($live)use($pdo,$revision,$id,$fields){
        $live=vp3_hardware_owned_scope_v1($pdo,$live);$owner=(int)$live['id'];
        $row=vp3_hardware_owned_row_v1($pdo,$owner,$id,true);
        if($row['receipt_status']!=='received'||$row['installation_status']==='retired')
            throw new RuntimeException('Record receipt of an active unit before adding a bench result.',409);
        if((int)$row['revision']===$revision+1){
            $last=vp3_hardware_owned_history_v1($pdo,$row)['timeline'][0]??[];
            if(($last['type']??null)==='bench_report'&&$last['detail']===$fields)
                return vp3_hardware_owned_view_v1($pdo,$live,$row);
        }
        if((int)$row['revision']!==$revision)throw new RuntimeException('Reload the current unit before recording a test.',409);
        $q=$pdo->prepare('UPDATE vp3_hardware_owned_units_v1 SET revision=revision+1,updated_at=? WHERE id=? AND owner_user_id=? AND revision=?');
        $q->execute([time(),$id,$owner,$revision]);
        if($q->rowCount()!==1)throw new RuntimeException('The unit changed. Reload before recording a test.',409);
        $row=vp3_hardware_owned_row_v1($pdo,$owner,$id);
        vp3_hardware_owned_event_v1($pdo,$row,'bench_report','Owner reported '.$fields['test'].' test '.$fields['result'].'.',$fields);
        return vp3_hardware_owned_view_v1($pdo,$live,$row);
    });
}

function vp3_hardware_owned_request_v1(PDO $pdo,array $user,array $input): array
{
    $live=vp3_hardware_owned_scope_v1($pdo,$user);$owner=(int)$live['id'];
    if (!is_int($input['owner_id']??null)||$input['owner_id']!==$owner) throw new RuntimeException('The workspace account changed. Refresh the page.',403);
    $action=$input['action']??null;
    if($action==='unit_service'){
        unset($input['owner_id'],$input['action']);
        return vp3_dispatch_change_v4($pdo,$live,$input,false);
    }
    $allowed=match($action){'list'=>['cursor','limit'],'get'=>['id'],'save'=>['id','expected_revision','draft'],
        'bench_report'=>['id','expected_revision','test','result','board','sdk','observation'],
        'open_build'=>['id','expected_revision'],'link_build'=>['id','expected_revision','build_id','build_revision'],
        'tracky_link'=>['id','expected_revision','site_id','source_id'],'tracky_unlink'=>['id','expected_revision'],
        'tracky_log','history'=>['id','before'],default=>throw new InvalidArgumentException('Unknown My hardware operation.')};
    vp3_hardware_fields_v1($input,['action','owner_id',...$allowed]);
    if ($action==='list') {
        $limit=vp3_hardware_store_int_v1($input['limit']??50,1,50,'page size');$cursor=$input['cursor']??null;$args=[$owner];$where='';
        if ($cursor!==null) {
            if (!is_string($cursor)||preg_match('/\A([0-9]{1,12}):([0-9a-f-]{36})\z/D',$cursor,$match)!==1) throw new InvalidArgumentException('Choose a valid hardware page.');
            $cursorId=vp3_hardware_id_v1($match[2]);$at=(int)$match[1];$where=' AND (created_at<? OR (created_at=? AND id<?))';$args=[...$args,$at,$at,$cursorId];
        }
        // A cursor walks the already registered set. Backfilling on a later
        // page would insert records ahead of that cursor and then hide the
        // refresh-needed notice. Only a first-page refresh advances backfill.
        $reconciled=$cursor===null?vp3_hardware_owned_reconcile_v1($pdo,$owner)
            :['created'=>0,'pending'=>vp3_hardware_owned_pending_orders_v1($pdo,$owner,1)!==[]];
        $q=$pdo->prepare('SELECT * FROM vp3_hardware_owned_units_v1 WHERE owner_user_id=?'.$where.' ORDER BY created_at DESC,id DESC LIMIT '.($limit+1));$q->execute($args);$rows=$q->fetchAll(PDO::FETCH_ASSOC);$more=count($rows)>$limit;$rows=array_slice($rows,0,$limit);
        $last=$rows?end($rows):null;
        return ['items'=>array_map(static fn(array $row):array=>vp3_hardware_owned_view_v1($pdo,$live,$row,false),$rows),
            'next_cursor'=>$more?$last['created_at'].':'.$last['id']:null,'reconciliation_pending'=>$reconciled['pending'],
            'tracky_sources'=>vp3_hardware_owned_tracky_sources_v1($pdo,$live)];
    }
    $id=vp3_hardware_id_v1($input['id']??null);$row=vp3_hardware_owned_row_v1($pdo,$owner,$id);
    if ($action==='get') return ['item'=>vp3_hardware_owned_view_v1($pdo,$live,$row),'tracky_sources'=>vp3_hardware_owned_tracky_sources_v1($pdo,$live)];
    if ($action==='tracky_log'||$action==='history') {
        $before=vp3_hardware_store_int_v1($input['before']??0,0,PHP_INT_MAX,'history cursor');
        return $action==='history'?vp3_hardware_owned_history_v1($pdo,$row,$before):['tracky'=>vp3_hardware_owned_tracky_view_v1($pdo,$live,$row,$before)];
    }
    $expected=vp3_hardware_revision_v1($input['expected_revision']??null);
    if ($action==='bench_report')return ['item'=>vp3_hardware_bench_v1($pdo,$live,$id,$expected,$input)];
    if ($action==='save') {
        if (!is_array($input['draft']??null)) throw new InvalidArgumentException('Review the installation details before saving.');
        return ['item'=>vp3_hardware_owned_save_v1($pdo,$live,$id,$expected,$input['draft'])];
    }
    if ($action==='open_build') return vp3_hardware_owned_build_v1($pdo,$live,$id,$expected);
    if ($action==='link_build') return vp3_hardware_owned_build_v1($pdo,$live,$id,$expected,vp3_hardware_id_v1($input['build_id']??null),vp3_hardware_revision_v1($input['build_revision']??null));
    if ($action==='tracky_unlink') return ['item'=>vp3_hardware_owned_tracky_link_v1($pdo,$live,$id,$expected,null,null)];
    return ['item'=>vp3_hardware_owned_tracky_link_v1($pdo,$live,$id,$expected,vp3_hardware_text_v1($input['site_id']??null,100,true),vp3_hardware_text_v1($input['source_id']??'',128))];
}

function vp3_hardware_owned_http_request_v1(?PDO $pdo,?array $user,string $method,string $raw,string $expectedCsrf,bool $pageBound=true): array
{
    if ($method!=='POST') throw new RuntimeException('Use POST.',405);
    if (!$user) throw new RuntimeException('Sign in to open My hardware.',401);
    if (strlen($raw)>32768) throw new RuntimeException('This hardware request is too large.',413);
    $object=json_decode($raw,false,24,JSON_THROW_ON_ERROR);if(!$object instanceof stdClass)throw new InvalidArgumentException('Enter a My hardware request.');
    $input=json_decode($raw,true,24,JSON_THROW_ON_ERROR);
    if (!is_string($input['csrf_token']??null)||$expectedCsrf===''||!hash_equals($expectedCsrf,$input['csrf_token'])) throw new RuntimeException('Refresh the page to restore this session.',419);
    unset($input['csrf_token']);if(!$pageBound)throw new RuntimeException('The workspace account changed. Refresh the page.',403);
    if (!$pdo) throw new RuntimeException('My hardware storage is unavailable.',503);
    return vp3_hardware_owned_request_v1($pdo,$user,$input);
}
