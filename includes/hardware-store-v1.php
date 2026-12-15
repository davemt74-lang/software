<?php
declare(strict_types=1);

/** VP3-owned physical catalog and order records. Payments have a separate provider adapter. */
require_once __DIR__.'/hardware-builds-v1.php';
require_once __DIR__.'/hardware-store-catalog-v2.php';
require_once __DIR__.'/hardware-store-operations-v1.php';
require_once __DIR__.'/hardware-store-offers-v1.php';
require_once __DIR__.'/hardware-store-fulfillment-v4.php';
require_once __DIR__.'/hardware-store-insights-v4.php';
require_once __DIR__.'/hardware-store-economics-v7.php';
require_once __DIR__.'/hardware-store-service-v6.php';
require_once __DIR__.'/hardware-store-notices-v6.php';
require_once __DIR__.'/hardware-store-confirmation-v1.php';

const VP3_HARDWARE_STORE_MAX_TOTAL_V1=99999999;
const VP3_HARDWARE_STORE_MAX_LINES_V1=30;

function vp3_hardware_store_uuid_v1(): string
{
    $bytes=random_bytes(16);$bytes[6]=chr((ord($bytes[6])&15)|64);$bytes[8]=chr((ord($bytes[8])&63)|128);
    $hex=bin2hex($bytes);return substr($hex,0,8).'-'.substr($hex,8,4).'-'.substr($hex,12,4).'-'.substr($hex,16,4).'-'.substr($hex,20);
}

function vp3_hardware_store_json_v1(mixed $value): string
{
    return json_encode($value,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES);
}

function vp3_hardware_store_lock_v1(PDO $pdo): string
{
    return $pdo->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql'?' FOR UPDATE':'';
}

function vp3_hardware_store_atomic_v1(PDO $pdo,callable $work): mixed
{
    $owns=!$pdo->inTransaction();if($owns)$pdo->beginTransaction();
    try{$result=$work();if($owns)$pdo->commit();return $result;}
    catch(Throwable $error){
        // A nested operation leaves rollback and error translation to the
        // transaction owner. Never retry against silently changed prices.
        if(!$owns)throw $error;
        if($pdo->inTransaction())$pdo->rollBack();
        if($error instanceof PDOException){
            $state=(string)($error->errorInfo[0]??$error->getCode());$driver=(int)($error->errorInfo[1]??0);
            if($state==='40001'||in_array($driver,[1020,1205,1213],true)){
                throw new RuntimeException('The store changed while this request was being saved. Refresh and review the current details before trying again.',409,$error);
            }
        }
        throw $error;
    }
}

function vp3_hardware_store_install_v1(PDO $pdo): void
{
    if($pdo->inTransaction())throw new LogicException('Install Hardware Store outside a transaction.');
    $mysql=$pdo->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql';
    $options=$mysql?' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci':'';
    $pdo->exec("CREATE TABLE IF NOT EXISTS vp3_hardware_store_settings_v1 (
        id SMALLINT NOT NULL PRIMARY KEY,revision BIGINT NOT NULL,data_json TEXT NOT NULL,updated_at BIGINT NOT NULL
    )".$options);
    $pdo->exec("CREATE TABLE IF NOT EXISTS vp3_hardware_store_products_v1 (
        id CHAR(36) NOT NULL PRIMARY KEY,revision BIGINT NOT NULL,sku VARCHAR(64) NOT NULL UNIQUE,
        kind VARCHAR(20) NOT NULL,kit_id VARCHAR(80) NOT NULL DEFAULT '',title VARCHAR(160) NOT NULL,
        description TEXT NOT NULL,status VARCHAR(20) NOT NULL,availability VARCHAR(20) NOT NULL,
        price_cents BIGINT NULL,currency CHAR(3) NOT NULL DEFAULT 'usd',stock_on_hand BIGINT NULL,
        stock_reserved BIGINT NOT NULL DEFAULT 0,bom_json TEXT NOT NULL,lead_time VARCHAR(160) NOT NULL DEFAULT '',
        ready SMALLINT NOT NULL DEFAULT 0,hardware_revision VARCHAR(64) NOT NULL DEFAULT '',image_url VARCHAR(1000) NOT NULL DEFAULT '',
        details_json LONGTEXT NULL,kit_items_json LONGTEXT NULL,
        created_at BIGINT NOT NULL,updated_at BIGINT NOT NULL
    )".$options);
    $pdo->exec("CREATE TABLE IF NOT EXISTS vp3_hardware_store_carts_v1 (
        owner_user_id INT UNSIGNED NOT NULL PRIMARY KEY,revision BIGINT NOT NULL,items_json TEXT NOT NULL,updated_at BIGINT NOT NULL,
        FOREIGN KEY(owner_user_id) REFERENCES users(id) ON DELETE CASCADE
    )".$options);
    $pdo->exec("CREATE TABLE IF NOT EXISTS vp3_hardware_store_orders_v1 (
        id CHAR(36) NOT NULL PRIMARY KEY,owner_user_id INT UNSIGNED NOT NULL,kind VARCHAR(20) NOT NULL,
        revision BIGINT NOT NULL,request_id CHAR(36) NOT NULL,request_sha256 CHAR(64) NOT NULL,
        payment_status VARCHAR(24) NOT NULL,fulfillment_status VARCHAR(24) NOT NULL,currency CHAR(3) NOT NULL,
        subtotal_cents BIGINT NOT NULL,shipping_cents BIGINT NOT NULL,tax_cents BIGINT NOT NULL,total_cents BIGINT NOT NULL,
        snapshot_json LONGTEXT NOT NULL,shipping_json TEXT NOT NULL,email VARCHAR(190) NOT NULL,
        stripe_session_id VARCHAR(190) NULL,stripe_payment_id VARCHAR(190) NULL,checkout_url TEXT NULL,
        stock_reserved SMALLINT NOT NULL DEFAULT 0,stock_released SMALLINT NOT NULL DEFAULT 0,
        hold_expires_at BIGINT NOT NULL,paid_at BIGINT NULL,tracking_number VARCHAR(100) NOT NULL DEFAULT '',
        tracking_url VARCHAR(1000) NOT NULL DEFAULT '',created_at BIGINT NOT NULL,updated_at BIGINT NOT NULL,
        UNIQUE(owner_user_id,request_id),FOREIGN KEY(owner_user_id) REFERENCES users(id) ON DELETE RESTRICT
    )".$options);
    $eventSequence=$mysql?'BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY':'INTEGER PRIMARY KEY AUTOINCREMENT';
    $pdo->exec("CREATE TABLE IF NOT EXISTS vp3_hardware_store_events_v1 (
        event_sequence $eventSequence,id CHAR(36) NOT NULL UNIQUE,order_id CHAR(36) NULL,actor_user_id INT UNSIGNED NULL,
        event_type VARCHAR(64) NOT NULL,detail_json TEXT NOT NULL,created_at BIGINT NOT NULL,
        FOREIGN KEY(order_id) REFERENCES vp3_hardware_store_orders_v1(id) ON DELETE CASCADE
    )".$options);
    foreach(['hardware_revision'=>"VARCHAR(64) NOT NULL DEFAULT ''",'image_url'=>"VARCHAR(1000) NOT NULL DEFAULT ''",'details_json'=>'LONGTEXT NULL','kit_items_json'=>'LONGTEXT NULL'] as $column=>$definition){
        if($mysql){$q=$pdo->prepare("SELECT 1 FROM information_schema.columns WHERE table_schema=DATABASE() AND table_name='vp3_hardware_store_products_v1' AND column_name=?");$q->execute([$column]);$exists=(bool)$q->fetchColumn();}
        else $exists=in_array($column,array_column($pdo->query('PRAGMA table_info(vp3_hardware_store_products_v1)')->fetchAll(PDO::FETCH_ASSOC),'name'),true);
        if(!$exists)$pdo->exec('ALTER TABLE vp3_hardware_store_products_v1 ADD COLUMN '.$column.' '.$definition);
    }
    foreach([
        ['vp3_hardware_store_products_v1','idx_hardware_store_catalog_v1','status,kind,updated_at'],
        ['vp3_hardware_store_orders_v1','idx_hardware_store_due_v1','stock_reserved,stock_released,hold_expires_at'],
        ['vp3_hardware_store_orders_v1','idx_hardware_store_owner_v1','owner_user_id,created_at'],
        ['vp3_hardware_store_events_v1','idx_hardware_store_events_v1','order_id,event_sequence'],
    ] as [$table,$index,$columns]){
        if($mysql){$q=$pdo->prepare('SELECT 1 FROM information_schema.statistics WHERE table_schema=DATABASE() AND table_name=? AND index_name=?');$q->execute([$table,$index]);if(!$q->fetchColumn())$pdo->exec('CREATE INDEX '.$index.' ON '.$table.'('.$columns.')');}
        else $pdo->exec('CREATE INDEX IF NOT EXISTS '.$index.' ON '.$table.'('.$columns.')');
    }
    $insert=$mysql?'INSERT IGNORE':'INSERT OR IGNORE';
    $settings=['checkout_enabled'=>false,'currency'=>'usd','allowed_countries'=>['US'],'shipping_cents'=>null,'tax_mode'=>'unconfigured','terms'=>''];
    $pdo->prepare($insert.' INTO vp3_hardware_store_settings_v1(id,revision,data_json,updated_at) VALUES(1,1,?,?)')->execute([vp3_hardware_store_json_v1($settings),time()]);
    foreach(vp3_hardware_catalog_v1()['kits'] as $kit){
        $key=$kit['id'];$hash=md5('vp3-hardware-store:'.$key);$id=substr($hash,0,8).'-'.substr($hash,8,4).'-4'.substr($hash,13,3).'-8'.substr($hash,17,3).'-'.substr($hash,20);
        $sku=$key==='audio-starter-v1'?'VP3-KIT-AUDIO-V1':'VP3-KIT-SCREEN-CAMERA-V1';
        $bom=vp3_hardware_store_kit_bom_v1($kit);
        $pdo->prepare($insert." INTO vp3_hardware_store_products_v1
            (id,revision,sku,kind,kit_id,title,description,status,availability,price_cents,currency,stock_on_hand,stock_reserved,bom_json,lead_time,ready,created_at,updated_at)
            VALUES(?,1,?,'kit',?,?,?,'draft','quote',NULL,'usd',NULL,0,?,'',0,?,?)")
            ->execute([$id,$sku,$key,'VP3 '.$kit['title'],'A hardware kit based on the saved Hardware Builds configuration. Availability and fulfillment require review. SDK installation is not included.',vp3_hardware_store_json_v1($bom),time(),time()]);
    }
    vp3_dispatch_install_v4($pdo,$options);
    vp3_store_service_install_v6($pdo,$options);
    vp3_store_economics_install_v7($pdo,$options);
    vp3_hardware_store_seed_catalog_v2($pdo);
}

function vp3_hardware_store_ready_v1(PDO $pdo): bool
{
    try{
        foreach([
            'vp3_store_plans_v7'=>'owner_user_id,record_id,revision,data_json,updated_at',
            'vp3_store_expenses_v7'=>'owner_user_id,record_id,revision,data_json,updated_at',
            'vp3_store_signals_v7'=>'owner_user_id,product_id,signal_kind,sent_at',
            'vp3_store_bags_v6'=>'transfer_id,owner_user_id,digest,created_at',
            'vp3_store_packages_v6'=>'id,order_id,tracking,tracking_url,contents_json,shipped_at,delivered_at',
            'vp3_store_cases_v6'=>'order_id,dispute_id,dispute_status,approved_cents,updated_at',
            'vp3_store_refunds_v6'=>'id,order_id,unit_id,actor_id,amount,reason,state,reference_id,created_at,updated_at',
            'vp3_hardware_notices_v6'=>'owner_user_id,source_kind,source_seq,phone_result,created_at',
            'vp3_store_preferences_v6'=>'owner_user_id,revision,phone_key,enabled,after_seq',
            'vp3_hardware_dispatch_v4'=>'id,unit_id,serial,order_id,current_slot,service,stage,registered_at',
            'vp3_hardware_dispatch_log_v4'=>'order_id,unit_id,order_revision,note',
            'vp3_hardware_reorder_v4'=>'product_id,revision,target_qty,minimum_qty',
            'vp3_hardware_store_settings_v1'=>'id,revision,data_json,updated_at',
            'vp3_hardware_store_products_v1'=>'id,revision,sku,kind,kit_id,title,description,status,availability,price_cents,currency,stock_on_hand,stock_reserved,bom_json,lead_time,ready,hardware_revision,image_url,details_json,kit_items_json,created_at,updated_at',
            'vp3_hardware_store_carts_v1'=>'owner_user_id,revision,items_json,updated_at',
            'vp3_hardware_store_orders_v1'=>'id,owner_user_id,kind,revision,request_id,request_sha256,payment_status,fulfillment_status,currency,subtotal_cents,shipping_cents,tax_cents,total_cents,snapshot_json,shipping_json,email,stripe_session_id,stripe_payment_id,checkout_url,stock_reserved,stock_released,hold_expires_at,paid_at,tracking_number,tracking_url,created_at,updated_at',
            'vp3_hardware_store_events_v1'=>'event_sequence,id,order_id,actor_user_id,event_type,detail_json,created_at',
        ] as $table=>$columns)if($pdo->query('SELECT '.$columns.' FROM '.$table.' WHERE 1=0')===false)return false;
        return true;
    }catch(PDOException){return false;}
}

function vp3_hardware_store_is_admin_v1(array $user): bool
{
    $internal=function_exists('user_has_role')?user_has_role('admin',$user,true):(function_exists('subscription_is_internal_admin')&&subscription_is_internal_admin($user));
    return has_permission('admin.access',$user,true)&&$internal;
}

function vp3_hardware_store_scope_v1(PDO $pdo,array $user,bool $admin=false): array
{
    $id=(int)($user['id']??0);if($id<1)throw new RuntimeException('Sign in to open the VP3 Hardware Store.',401);
    $q=$pdo->prepare('SELECT * FROM users WHERE id=?'.($pdo->inTransaction()?vp3_hardware_store_lock_v1($pdo):''));$q->execute([$id]);$live=$q->fetch(PDO::FETCH_ASSOC);
    if(!$live||empty($live['is_active']))throw new RuntimeException('This account is unavailable.',403);
    $live=array_replace($user,$live);
    if(!has_permission('account.access',$live,true)||!has_permission('chat.access',$live,true)||(function_exists('vp3_participant_scope_v1')&&vp3_participant_scope_v1()!==null))throw new RuntimeException('Use your own account to manage hardware orders.',403);
    if(function_exists('setting')&&(string)setting('vp3_hardware_store_enabled_v1','1')!=='1')throw new RuntimeException('The VP3 Hardware Store is unavailable.',403);
    if($admin&&!vp3_hardware_store_is_admin_v1($live))throw new RuntimeException('Hardware Store administration is restricted to platform administrators.',403);
    if(!vp3_hardware_store_ready_v1($pdo))throw new RuntimeException('Run Database Upgrade to enable the Hardware Store.',503);
    return $live;
}

function vp3_hardware_store_fields_v1(array $input,array $allowed): void
{
    if(array_diff(array_keys($input),$allowed))throw new InvalidArgumentException('Unsupported Hardware Store fields.');
}

function vp3_hardware_store_int_v1(mixed $value,int $min,int $max,string $label='value'): int
{
    if(!is_int($value)||$value<$min||$value>$max)throw new InvalidArgumentException('Enter a valid '.$label.'.');return $value;
}

function vp3_hardware_store_settings_v1(PDO $pdo,bool $lock=false): array
{
    $q=$pdo->query('SELECT revision,data_json FROM vp3_hardware_store_settings_v1 WHERE id=1'.($lock?vp3_hardware_store_lock_v1($pdo):''));$row=$q->fetch(PDO::FETCH_ASSOC);
    if(!$row)throw new RuntimeException('Hardware Store settings are unavailable.',503);
    return ['revision'=>(int)$row['revision']]+json_decode($row['data_json'],true,16,JSON_THROW_ON_ERROR);
}

function vp3_hardware_store_settings_save_v1(PDO $pdo,array $user,array $input): array
{
    vp3_hardware_store_fields_v1($input,['expected_revision','settings']);
    $expected=vp3_hardware_store_int_v1($input['expected_revision']??null,1,PHP_INT_MAX,'settings revision');$s=$input['settings']??null;
    if(!is_array($s)||array_is_list($s))throw new InvalidArgumentException('Enter Hardware Store settings.');
    vp3_hardware_store_fields_v1($s,['checkout_enabled','currency','allowed_countries','shipping_cents','tax_mode','terms','rates','public_shop']);
    if(!is_bool($s['checkout_enabled']??null)||($s['currency']??'')!=='usd'||!in_array($s['tax_mode']??null,['unconfigured','stripe_automatic','no_tax'],true))throw new InvalidArgumentException('Choose valid checkout, currency, and tax settings.');
    $countries=$s['allowed_countries']??null;
    if(!is_array($countries)||!array_is_list($countries)||count($countries)<1||count($countries)>30)throw new InvalidArgumentException('Choose supported shipping countries.');
    foreach($countries as $country)if(!is_string($country)||preg_match('/^[A-Z]{2}$/D',$country)!==1)throw new InvalidArgumentException('Use two-letter shipping country codes.');
    $countries=array_values(array_unique($countries));sort($countries,SORT_STRING);
    $shipping=$s['shipping_cents']??null;if($shipping!==null)$shipping=vp3_hardware_store_int_v1($shipping,0,1000000,'shipping amount');
    $terms=vp3_hardware_text_v1($s['terms']??'',4000);
    if($s['checkout_enabled']&&($shipping===null||$s['tax_mode']==='unconfigured'||$terms===''))throw new InvalidArgumentException('Set shipping, tax handling, and purchase terms before enabling checkout.');
    $clean=['checkout_enabled'=>$s['checkout_enabled'],'currency'=>'usd','allowed_countries'=>$countries,'shipping_cents'=>$shipping,'tax_mode'=>$s['tax_mode'],'terms'=>$terms];
    if(isset($s['rates'])||isset($s['public_shop']))$clean+=['rates'=>vp3_store_rates_v6($s),'public_shop'=>$s['public_shop']??false];
    return vp3_hardware_store_atomic_v1($pdo,function()use($pdo,$user,$expected,$clean):array{
        $live=vp3_hardware_store_scope_v1($pdo,$user,true);$current=vp3_hardware_store_settings_v1($pdo,true);
        if($current['revision']!==$expected)throw new RuntimeException('Store settings changed. Reload before saving.',409);
        $pdo->prepare('UPDATE vp3_hardware_store_settings_v1 SET revision=revision+1,data_json=?,updated_at=? WHERE id=1')->execute([vp3_hardware_store_json_v1($clean),time()]);
        vp3_hardware_store_event_v1($pdo,null,(int)$live['id'],'settings_updated',['revision'=>$expected+1]);
        return vp3_hardware_store_settings_v1($pdo);
    });
}

function vp3_hardware_store_kit_bom_v1(array $kit): array
{
    $c=vp3_hardware_catalog_v1();$bom=[['name'=>$c['boards'][$kit['board']]['name'],'quantity'=>1],['name'=>$c['batteries'][$kit['battery']]['name'],'quantity'=>1]];
    foreach(['speaker'=>'Speaker','lcd'=>'Display module','camera'=>'Camera module'] as $key=>$name)if($kit[$key])$bom[]=['name'=>$name,'quantity'=>1];
    return $bom;
}

function vp3_hardware_store_product_row_v1(PDO $pdo,string $id,bool $lock=false): ?array
{
    $q=$pdo->prepare('SELECT * FROM vp3_hardware_store_products_v1 WHERE id=?'.($lock?vp3_hardware_store_lock_v1($pdo):''));$q->execute([$id]);return $q->fetch(PDO::FETCH_ASSOC)?:null;
}

function vp3_hardware_store_product_view_v1(array $row,bool $admin=false,?PDO $pdo=null,int $quantity=1,?array $componentRows=null): array
{
    $available=$row['stock_on_hand']===null?null:max(0,(int)$row['stock_on_hand']-(int)$row['stock_reserved']);
    $out=['id'=>$row['id'],'revision'=>(int)$row['revision'],'sku'=>$row['sku'],'kind'=>$row['kind'],'kit_id'=>$row['kit_id'],
        'title'=>$row['title'],'description'=>$row['description'],'status'=>$row['status'],'availability'=>$row['availability'],
        'price_cents'=>$row['price_cents']===null?null:(int)$row['price_cents'],'currency'=>$row['currency'],'available_quantity'=>$available,
        'bom'=>json_decode($row['bom_json'],true,16,JSON_THROW_ON_ERROR),'lead_time'=>$row['lead_time'],'ready'=>(bool)$row['ready'],
        'hardware_revision'=>$row['hardware_revision'],'image_url'=>$row['image_url'],'details'=>vp3_hardware_store_details_view_v2($row,$admin),
        'inventory_policy'=>$row['kind']==='kit'?'prepacked_kit':'individual_product',
        'updated_at'=>gmdate('c',(int)$row['updated_at'])];
    $contents=$pdo?vp3_hardware_store_kit_contents_v2($pdo,$row,$quantity,$admin,$componentRows):['items'=>[],'ready'=>$row['kind']!=='kit','issues'=>$row['kind']==='kit'?['Canonical kit components need administrator review.']:[]];
    $out['kit_contents']=$contents['items'];$out['kit_contents_ready']=$contents['ready'];$out['kit_contents_issues']=$contents['issues'];
    $out['kit_items']=$admin?vp3_hardware_store_kit_items_v2($row):array_map(static fn(array $part):array=>['product_id'=>$part['product_id'],'quantity'=>$part['quantity_per_kit'],'included_with_product_id'=>$part['included_with_product_id']],$contents['items']);
    $out['purchase']=vp3_store_purchase_state_v1($out);
    if($admin&&isset($row['production_count']))$out['production_count']=$row['production_count'];
    if($admin){$out['stock_on_hand']=$row['stock_on_hand']===null?null:(int)$row['stock_on_hand'];$out['stock_reserved']=(int)$row['stock_reserved'];}
    return $out;
}

function vp3_hardware_store_catalog_v1(PDO $pdo,bool $admin=false): array
{
    $q=$pdo->query('SELECT * FROM vp3_hardware_store_products_v1'.($admin?'':" WHERE status='published'").' ORDER BY kind,title,id LIMIT 300');
    $rows=$q->fetchAll(PDO::FETCH_ASSOC);$components=vp3_hardware_store_product_graph_v2($pdo,array_column($rows,'id'));
    if($admin){
        $managed=vp3_production_inventory_v3($pdo,array_column(array_filter($rows,static fn($row)=>$row['kind']==='manufactured'),'id'));
        foreach($rows as $i=>$r)if(isset($managed[$r['id']]))$rows[$i]['production_count']=$managed[$r['id']];
    }
    return array_map(static fn(array $row):array=>vp3_hardware_store_product_view_v1($row,$admin,$pdo,1,$components),$rows);
}

function vp3_hardware_store_product_save_v1(PDO $pdo,array $user,array $input): array
{
    vp3_hardware_store_fields_v1($input,['expected_revision','product']);$p=$input['product']??null;
    if(!is_array($p)||array_is_list($p))throw new InvalidArgumentException('Enter a product.');
    vp3_hardware_store_fields_v1($p,['id','sku','kind','kit_id','title','description','status','availability','price_cents','stock_on_hand','bom','lead_time','ready','hardware_revision','image_url','details','kit_items']);
    $id=vp3_hardware_id_v1($p['id']??null);$expected=vp3_hardware_store_int_v1($input['expected_revision']??null,0,PHP_INT_MAX,'product revision');
    $sku=strtoupper(vp3_hardware_text_v1($p['sku']??null,64,true));if(!preg_match('/^[A-Z0-9][A-Z0-9._-]{0,63}$/D',$sku))throw new InvalidArgumentException('Use letters, numbers, dots, underscores, or hyphens for the SKU.');
    $title=vp3_hardware_text_v1($p['title']??null,160,true);$description=vp3_hardware_text_v1($p['description']??'',4000);$lead=vp3_hardware_text_v1($p['lead_time']??'',160);
    $hardwareRevision=vp3_hardware_text_v1($p['hardware_revision']??'',64);$image=vp3_hardware_store_url_v2($p['image_url']??'');
    if(!in_array($p['kind']??null,['kit','accessory','manufactured'],true)||!in_array($p['status']??null,['draft','published','archived'],true)||!in_array($p['availability']??null,['in_stock','quote','coming_soon'],true)||!is_bool($p['ready']??null))throw new InvalidArgumentException('Choose valid product and availability settings.');
    $kit=vp3_hardware_text_v1($p['kit_id']??'',80);$kitIds=array_column(vp3_hardware_catalog_v1()['kits'],'id');
    if($kit!==''&&($p['kind']!=='kit'||!in_array($kit,$kitIds,true)))throw new InvalidArgumentException('Choose a supported Hardware Builds kit.');
    $price=$p['price_cents']??null;if($price!==null)$price=vp3_hardware_store_int_v1($price,1,VP3_HARDWARE_STORE_MAX_TOTAL_V1,'price in cents');
    $stock=$p['stock_on_hand']??null;if($stock!==null)$stock=vp3_hardware_store_int_v1($stock,0,1000000,'stock count');
    $bom=$p['bom']??[];if(!is_array($bom)||!array_is_list($bom)||count($bom)>80)throw new InvalidArgumentException('Keep at most 80 bill-of-materials entries.');
    $parts=[];foreach($bom as $part){if(!is_array($part))throw new InvalidArgumentException('Enter a component.');vp3_hardware_store_fields_v1($part,['name','quantity']);$parts[]=['name'=>vp3_hardware_text_v1($part['name']??null,160,true),'quantity'=>vp3_hardware_store_int_v1($part['quantity']??null,1,1000,'component quantity')];}
    $details=array_key_exists('details',$p)?vp3_hardware_store_details_normalize_v2($p['details']):null;
    $kitItems=array_key_exists('kit_items',$p)?vp3_hardware_store_kit_items_normalize_v2($p['kit_items'],$id,$p['kind']):null;
    if($p['status']==='published'&&$p['availability']==='in_stock'&&(!$p['ready']||$price===null||$stock===null))throw new InvalidArgumentException('Approve the contents, price, and stock before publishing an in-stock product.');
    return vp3_hardware_store_atomic_v1($pdo,function()use($pdo,$user,$p,$id,$expected,$sku,$title,$description,$lead,$kit,$price,$stock,$parts,$hardwareRevision,$image,$details,$kitItems):array{
        $live=vp3_hardware_store_scope_v1($pdo,$user,true);$row=vp3_hardware_store_product_row_v1($pdo,$id,true);
        if(($row?(int)$row['revision']:0)!==$expected)throw new RuntimeException('This product changed. Reload before saving.',409);
        if($row&&$row['kind']==='manufactured'){
            $managed=vp3_production_inventory_v3($pdo,[$id]);
            if(isset($managed[$id])){
                $currentStock=$row['stock_on_hand']===null?null:(int)$row['stock_on_hand'];
                if($stock!==$currentStock||$hardwareRevision!==$row['hardware_revision']||$p['kind']!==$row['kind']
                    ||$parts!==json_decode($row['bom_json'],true,16,JSON_THROW_ON_ERROR))
                    throw new RuntimeException('The linked design controls its parts, revision and type. Transfer inspected units in Production to increase stock.',409);
                if($p['status']==='published'&&$p['availability']==='in_stock'&&(!$image||!$description||!$managed[$id]||$stock>$managed[$id]))
                    throw new RuntimeException('Add a photo and description and confirm inspected stock before offering this product for sale.',409);
            }
        }
        $details??=$row?vp3_hardware_store_details_view_v2($row,true):vp3_hardware_store_details_normalize_v2([]);
        $kitItems??=$row?vp3_hardware_store_kit_items_v2($row):[];
        $kitItems=vp3_hardware_store_kit_items_normalize_v2($kitItems,$id,$p['kind']);
        $componentRows=[];$componentIds=array_column($kitItems,'product_id');sort($componentIds,SORT_STRING);
        foreach($componentIds as $componentId){
            $componentRows[$componentId]=vp3_hardware_store_product_row_v1($pdo,$componentId,true);
            if(!$componentRows[$componentId]||$componentRows[$componentId]['kind']==='kit')throw new InvalidArgumentException('Kit contents must reference existing non-kit products.');
        }
        if($p['kind']==='kit'&&$p['status']==='published'&&$p['availability']==='in_stock'){
            $contents=vp3_hardware_store_kit_contents_v2($pdo,['id'=>$id,'kind'=>'kit','kit_items_json'=>vp3_hardware_store_json_v1($kitItems)],1,true,$componentRows);
            if(!$contents['ready'])throw new InvalidArgumentException('Publish and approve the canonical component listings before making this kit available for checkout.');
        }
        $reserved=(int)($row['stock_reserved']??0);if($reserved>0&&($stock===null||$stock<$reserved))throw new RuntimeException('Stock cannot be lower than quantities reserved for payment.',409);
        $q=$pdo->prepare('SELECT id FROM vp3_hardware_store_products_v1 WHERE sku=? AND id<>?');$q->execute([$sku,$id]);if($q->fetchColumn())throw new RuntimeException('That SKU is already in use.',409);
        // Several SKUs may share a builder preset (for example, kit revisions).
        // The cart always requires the buyer's exact product UUID; kit_id is a
        // discovery link and never chooses a price or inventory record itself.
        $values=[$expected+1,$sku,$p['kind'],$kit,$title,$description,$p['status'],$p['availability'],$price,$stock,vp3_hardware_store_json_v1($parts),$lead,$p['ready']?1:0,$hardwareRevision,$image,vp3_hardware_store_json_v1($details),vp3_hardware_store_json_v1($kitItems),time()];
        if($row)$pdo->prepare('UPDATE vp3_hardware_store_products_v1 SET revision=?,sku=?,kind=?,kit_id=?,title=?,description=?,status=?,availability=?,price_cents=?,stock_on_hand=?,bom_json=?,lead_time=?,ready=?,hardware_revision=?,image_url=?,details_json=?,kit_items_json=?,updated_at=? WHERE id=?')->execute([...$values,$id]);
        else $pdo->prepare("INSERT INTO vp3_hardware_store_products_v1(revision,sku,kind,kit_id,title,description,status,availability,price_cents,stock_on_hand,bom_json,lead_time,ready,hardware_revision,image_url,details_json,kit_items_json,updated_at,id,currency,stock_reserved,created_at) VALUES(?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,'usd',0,?)")->execute([...$values,$id,time()]);
        vp3_hardware_store_event_v1($pdo,null,(int)$live['id'],$row?'product_updated':'product_created',['product_id'=>$id,'revision'=>$expected+1]);
        return vp3_hardware_store_product_view_v1(vp3_hardware_store_product_row_v1($pdo,$id)??throw new RuntimeException('Product save failed.',503),true,$pdo);
    });
}

function vp3_hardware_store_build_v1(PDO $pdo,array $user,string $id,int $revision,bool $lock=false): array
{
    if(!vp3_hardware_builds_ready_v1($pdo,false))throw new RuntimeException('Hardware Builds storage is unavailable.',503);
    $row=vp3_hardware_row_v1($pdo,(int)$user['id'],$id,$lock);
    if((int)$row['revision']!==$revision||!empty($row['archived']))throw new RuntimeException('This hardware build changed or was archived. Open its current version.',409);
    $view=vp3_hardware_view_v1($pdo,$row);$draft=$view['draft'];
    $custom=$draft['service_mode']!=='self_install'||trim((string)$draft['custom_sdk_request'])!==''||!empty($draft['homeserver_required'])||!empty($draft['configuration']['custom_components'])||$view['kit_id']===null;
    return ['id'=>$id,'revision'=>$revision,'name'=>$draft['name'],'kit_id'=>$view['kit_id'],'draft'=>$draft,'catalog_version'=>$view['catalog_version'],
        'requires_quote'=>$custom,'sdk_installation_available'=>false,'compatibility_note'=>'Dimensions, wiring, power, and SDK support require the checks shown in Hardware Builds. Ordering does not certify compatibility or install an SDK.'];
}

function vp3_hardware_store_build_preview_v1(PDO $pdo,array $user,array $input): array
{
    vp3_hardware_store_fields_v1($input,['build_id','build_revision']);
    $build=vp3_hardware_store_build_v1($pdo,$user,vp3_hardware_id_v1($input['build_id']??null),vp3_hardware_store_int_v1($input['build_revision']??null,1,PHP_INT_MAX,'build revision'));
    $products=[];
    if($build['kit_id']){
        $q=$pdo->prepare("SELECT * FROM vp3_hardware_store_products_v1 WHERE kind='kit' AND kit_id=? AND status='published' ORDER BY title,id LIMIT 300");$q->execute([$build['kit_id']]);
        $products=array_map(static fn(array $row):array=>vp3_hardware_store_product_view_v1($row,false,$pdo),$q->fetchAll(PDO::FETCH_ASSOC));
    }
    $product=count($products)===1?$products[0]:null;
    $buyable=array_filter($products,static fn($p)=>$p['purchase']['action']==='buy');
    $requires=$build['requires_quote']||!$buyable;
    $choose=!$requires&&count($products)>1;
    $reason=$requires?'This configuration needs VP3 availability and compatibility review before payment.':($choose
        ?'Several VP3 products match this kit. Choose the exact SKU and hardware revision before adding it to your cart.'
        :'The saved configuration matches this catalog kit. Review the bill of materials before checkout.');
    return ['build'=>$build,'matched_product'=>$product,'matched_products'=>$products,'requires_product_choice'=>$choose,'requires_quote'=>$requires,'reason'=>$reason];
}

function vp3_hardware_store_cart_row_v1(PDO $pdo,int $owner,bool $lock=false): ?array
{
    $q=$pdo->prepare('SELECT * FROM vp3_hardware_store_carts_v1 WHERE owner_user_id=?'.($lock?vp3_hardware_store_lock_v1($pdo):''));$q->execute([$owner]);return $q->fetch(PDO::FETCH_ASSOC)?:null;
}

function vp3_hardware_store_cart_v1(PDO $pdo,int $owner): array
{
    $row=vp3_hardware_store_cart_row_v1($pdo,$owner);$items=$row?json_decode($row['items_json'],true,32,JSON_THROW_ON_ERROR):[];$out=[];
    foreach($items as $item){$p=vp3_hardware_store_product_row_v1($pdo,$item['product_id']);$item['product']=$p&&$p['status']==='published'?vp3_hardware_store_product_view_v1($p,false,$pdo,(int)$item['quantity']):null;$out[]=$item;}
    return ['revision'=>(int)($row['revision']??0),'items'=>$out,'updated_at'=>$row?gmdate('c',(int)$row['updated_at']):null];
}

function vp3_hardware_store_cart_set_v1(PDO $pdo,array $user,array $input): array
{
    vp3_hardware_store_fields_v1($input,['expected_revision','items']);$expected=vp3_hardware_store_int_v1($input['expected_revision']??null,0,PHP_INT_MAX,'cart revision');$items=$input['items']??null;
    if(!is_array($items)||!array_is_list($items)||count($items)>VP3_HARDWARE_STORE_MAX_LINES_V1)throw new InvalidArgumentException('A cart supports at most 30 items.');
    return vp3_hardware_store_atomic_v1($pdo,function()use($pdo,$user,$items,$expected):array{
        $live=vp3_hardware_store_scope_v1($pdo,$user);$owner=(int)$live['id'];$row=vp3_hardware_store_cart_row_v1($pdo,$owner,true);
        if((int)($row['revision']??0)!==$expected)throw new RuntimeException('Your cart changed in another tab. Reload before editing.',409);
        $clean=[];$seen=[];
        foreach($items as $item){
            if(!is_array($item))throw new InvalidArgumentException('Enter a cart item.');vp3_hardware_store_fields_v1($item,['product_id','quantity','build_id','build_revision']);
            $id=vp3_hardware_id_v1($item['product_id']??null);$quantity=vp3_hardware_store_int_v1($item['quantity']??null,1,99,'quantity');
            $p=vp3_hardware_store_product_row_v1($pdo,$id);if(!$p||$p['status']!=='published')throw new RuntimeException('A product is no longer available.',409);
            $build=null;$line=['product_id'=>$id,'quantity'=>$quantity];
            if(isset($item['build_id'])){
                $build=vp3_hardware_store_build_v1($pdo,$live,vp3_hardware_id_v1($item['build_id']),vp3_hardware_store_int_v1($item['build_revision']??null,1,PHP_INT_MAX,'build revision'));
                if($build['requires_quote']||$p['kind']!=='kit'||$build['kit_id']!==$p['kit_id'])throw new RuntimeException('This custom configuration needs a quote request.',409);
                $line['build_id']=$build['id'];$line['build_revision']=$build['revision'];
            }elseif(isset($item['build_revision']))throw new InvalidArgumentException('Choose the saved build for this revision.');
            $key=$id.'|'.($build['id']??'');if(isset($seen[$key]))throw new InvalidArgumentException('Combine repeated cart items into one quantity.');$seen[$key]=true;
            $line['build']=$build;$clean[]=$line;
        }
        $json=vp3_hardware_store_json_v1($clean);if(strlen($json)>200000)throw new InvalidArgumentException('This cart contains too much build detail.');
        if($row)$pdo->prepare('UPDATE vp3_hardware_store_carts_v1 SET revision=revision+1,items_json=?,updated_at=? WHERE owner_user_id=?')->execute([$json,time(),$owner]);
        else $pdo->prepare('INSERT INTO vp3_hardware_store_carts_v1(owner_user_id,revision,items_json,updated_at) VALUES(?,1,?,?)')->execute([$owner,$json,time()]);
        return vp3_hardware_store_cart_v1($pdo,$owner);
    });
}

function vp3_hardware_store_shipping_v1(mixed $input): array
{
    if(!is_array($input)||array_is_list($input))throw new InvalidArgumentException('Enter a shipping address.');
    vp3_hardware_store_fields_v1($input,['name','line1','line2','city','region','postal_code','country']);$out=[];
    foreach(['name'=>120,'line1'=>180,'line2'=>180,'city'=>100,'region'=>100,'postal_code'=>20,'country'=>2] as $key=>$max)$out[$key]=vp3_hardware_text_v1($input[$key]??'',$max,$key!=='line2');
    $out['country']=strtoupper($out['country']);if(!preg_match('/^[A-Z]{2}$/D',$out['country']))throw new InvalidArgumentException('Choose a valid shipping country.');
    return $out;
}

function vp3_hardware_store_email_v1(mixed $value): string
{
    $email=strtolower(vp3_hardware_text_v1($value,190,true));if(!filter_var($email,FILTER_VALIDATE_EMAIL))throw new InvalidArgumentException('Enter a valid order email.');return $email;
}

/** Calculates an account-bound review from current server prices and frozen build references. */
/** Frozen into the signed-off price review. Clients cannot select a payment mode. */
function vp3_store_checkout_kind_v1():string
{
    return function_exists('vp3_hardware_store_payment_config_v1') && vp3_hardware_store_payment_config_v1()['live'] ? 'purchase' : 'test';
}

/** The payment table is optional on installations with only the catalog enabled. */
function vp3_store_history_filter_v1(PDO $pdo,bool $tests=false):string
{
    $test="kind='test'";
    try{
        if($pdo->query('SELECT order_id,livemode FROM vp3_hardware_store_payments_v1 WHERE 1=0')!==false)
            $test.=" OR (kind='purchase' AND id IN (SELECT order_id FROM vp3_hardware_store_payments_v1 WHERE livemode=0))";
    }catch(PDOException $e){
        if(!in_array($e->getCode(),['42S02','HY000'],true))throw $e;
    }
    return ($tests?'':'NOT ')."($test)";
}

/** Old test orders predate the separate kind. Retain their history for reconciliation. */
function vp3_store_test_order_v1(PDO $pdo,array $order):bool
{
    if($order['kind']!=='purchase')return $order['kind']==='test';
    $snapshot=json_decode($order['snapshot_json'],true,40,JSON_THROW_ON_ERROR);
    if(isset($snapshot['checkout_kind']))return $snapshot['checkout_kind']==='test';
    $q=$pdo->prepare('SELECT 1 FROM vp3_hardware_store_orders_v1 WHERE id=? AND '.vp3_store_history_filter_v1($pdo,true));
    $q->execute([$order['id']]);
    return (bool)$q->fetchColumn();
}

function vp3_hardware_store_review_v1(PDO $pdo,array $user,array $input,bool $lock=false): array
{
    vp3_hardware_store_fields_v1($input,['shipping','email']);$shipping=vp3_hardware_store_shipping_v1($input['shipping']??null);$email=vp3_hardware_store_email_v1($input['email']??null);
    $settings=vp3_hardware_store_settings_v1($pdo,$lock);$cart=vp3_hardware_store_cart_row_v1($pdo,(int)$user['id'],$lock);
    $lines=$cart?json_decode($cart['items_json'],true,32,JSON_THROW_ON_ERROR):[];if(!$lines)throw new RuntimeException('Add a product to your cart first.',409);
    $products=vp3_hardware_store_product_graph_v2($pdo,array_column($lines,'product_id'),$lock);
    $reasons=[];$items=[];$subtotal=0;$wanted=[];
    foreach($lines as $line){
        $p=$products[$line['product_id']]??null;if(!$p||$p['status']!=='published')throw new RuntimeException('A cart product is no longer available. Update your cart.',409);
        $quantity=(int)$line['quantity'];$wanted[$p['id']]=($wanted[$p['id']]??0)+$quantity;
        $build=null;if(isset($line['build_id'])){$build=vp3_hardware_store_build_v1($pdo,$user,$line['build_id'],(int)$line['build_revision'],$lock);if($build['requires_quote']||$build['kit_id']!==$p['kit_id'])throw new RuntimeException('This build now requires a custom quote.',409);}
        if(!$p['ready']||$p['availability']!=='in_stock'||$p['price_cents']===null)$reasons[]=$p['title'].' requires a quote or availability review.';
        if($p['currency']!==$settings['currency'])$reasons[]='The cart contains an unsupported currency.';
        $price=$p['price_cents']===null?null:(int)$p['price_cents'];$total=$price===null?null:$price*$quantity;
        if($total!==null){if($total>VP3_HARDWARE_STORE_MAX_TOTAL_V1-$subtotal)throw new RuntimeException('This cart is too large for online checkout. Request a quote.',409);$subtotal+=$total;}
        $item=vp3_hardware_store_line_snapshot_v2($pdo,$p,$quantity,$build,$products);
        if(!$item['kit_contents_ready'])$reasons[]=$p['title'].' requires a review of its canonical components.';
        $items[]=$item;
    }
    foreach($wanted as $id=>$quantity){$p=$products[$id];if($p['stock_on_hand']===null||$quantity>((int)$p['stock_on_hand']-(int)$p['stock_reserved']))$reasons[]=$p['title'].' does not have enough confirmed available stock.';}
    if(!$settings['checkout_enabled'])$reasons[]='Online payment is not enabled for this store.';
    if($settings['shipping_cents']===null||$settings['tax_mode']==='unconfigured'||trim($settings['terms'])==='')$reasons[]='Shipping, tax handling, and purchase terms need administrator review.';
    if(!in_array($shipping['country'],$settings['allowed_countries'],true))$reasons[]='This shipping destination requires a quote.';
    if(!function_exists('vp3_hardware_store_payment_ready_v1')||!vp3_hardware_store_payment_ready_v1()
        ||(function_exists('vp3_hardware_store_payment_ready_schema_v1')&&!vp3_hardware_store_payment_ready_schema_v1($pdo)))$reasons[]='Secure payment is not configured yet.';
    $freight=vp3_store_freight_v6($settings,$shipping['country'],$items,$subtotal);
    $ship=(int)$freight;if($subtotal>VP3_HARDWARE_STORE_MAX_TOTAL_V1-$ship)throw new RuntimeException('This cart is too large for online checkout.',409);
    $review=['cart_revision'=>(int)$cart['revision'],'items'=>$items,'subtotal_cents'=>$subtotal,'shipping_cents'=>$freight,'tax_cents'=>0,
        'total_cents'=>$subtotal+$ship,'currency'=>$settings['currency'],'tax_mode'=>$settings['tax_mode'],'settings_revision'=>$settings['revision'],
        'terms'=>$settings['terms'],'settings'=>$settings,'can_checkout'=>!$reasons,'reasons'=>array_values(array_unique($reasons))];
    $review['checkout_kind']=vp3_store_checkout_kind_v1();
    $reviewJson=vp3_hardware_store_json_v1([(int)$user['id'],$review,$shipping,$email]);
    if(strlen($reviewJson)>1000000)throw new RuntimeException('This cart has too much component detail for one order. Use a smaller cart.',409);
    $review['hash']=hash('sha256',$reviewJson);
    return $review;
}

function vp3_hardware_store_event_v1(PDO $pdo,?string $orderId,?int $actor,string $event,array $detail=[]): void
{
    if(!preg_match('/^[a-z][a-z0-9_]{0,63}$/D',$event))throw new InvalidArgumentException('Invalid order event.');
    $pdo->prepare('INSERT INTO vp3_hardware_store_events_v1(id,order_id,actor_user_id,event_type,detail_json,created_at) VALUES(?,?,?,?,?,?)')
        ->execute([vp3_hardware_store_uuid_v1(),$orderId,$actor,$event,vp3_hardware_store_json_v1($detail),time()]);
}

function vp3_hardware_store_order_row_v1(PDO $pdo,string $id,bool $lock=false): array
{
    $q=$pdo->prepare('SELECT * FROM vp3_hardware_store_orders_v1 WHERE id=?'.($lock?vp3_hardware_store_lock_v1($pdo):''));$q->execute([$id]);return $q->fetch(PDO::FETCH_ASSOC)?:throw new RuntimeException('Hardware order not found.',404);
}

function vp3_hardware_store_order_view_v1(PDO $pdo,array $row): array
{
    $out=[];foreach(['id','kind','payment_status','fulfillment_status','currency','email','tracking_number','tracking_url'] as $key)$out[$key]=$row[$key];
    foreach(['revision','subtotal_cents','shipping_cents','tax_cents','total_cents'] as $key)$out[$key]=(int)$row[$key];
    $out['snapshot']=json_decode($row['snapshot_json'],true,40,JSON_THROW_ON_ERROR);$out['shipping']=json_decode($row['shipping_json'],true,16,JSON_THROW_ON_ERROR);
    foreach(['created_at','updated_at'] as $key)$out[$key]=gmdate('c',(int)$row[$key]);
    $out['paid_at']=$row['paid_at']===null?null:gmdate('c',(int)$row['paid_at']);$out['hold_expires_at']=$row['hold_expires_at']?(int)$row['hold_expires_at']:null;
    $q=$pdo->prepare('SELECT event_type,detail_json,created_at FROM vp3_hardware_store_events_v1 WHERE order_id=? ORDER BY event_sequence LIMIT 100');$q->execute([$row['id']]);$out['timeline']=[];
    foreach($q->fetchAll(PDO::FETCH_ASSOC) as $event)$out['timeline'][]=['type'=>$event['event_type'],'detail'=>json_decode($event['detail_json'],true,16,JSON_THROW_ON_ERROR),'at'=>gmdate('c',(int)$event['created_at'])];
    $out['test']=vp3_store_test_order_v1($pdo,$row);
    if($row['kind']==='purchase'&&!$out['test']){
        $out['packages']=vp3_store_packages_v6($pdo,$row['id']);
        if($row['paid_at']&&$row['stripe_payment_id']){
            $out['confirmation']=vp3_store_confirmation_v1($pdo,$row,$out['packages']);
        }
        if($row['paid_at'])$out['pieces']=vp3_store_pieces_v6($row);
        if($row['paid_at']&&function_exists('vp3_store_finances_v6'))$out['finance']=vp3_store_finances_v6($pdo,$row['id']);
    }
    if($row['kind']==='quote')$out['offer']=vp3_store_current_offer_v1($pdo,$row);
    return $out;
}

function vp3_hardware_store_orders_v1(PDO $pdo,int $owner,bool $admin=false): array
{
    $q=$pdo->prepare("SELECT * FROM vp3_hardware_store_orders_v1 WHERE ".vp3_store_history_filter_v1($pdo).($admin?'':' AND owner_user_id=?').' ORDER BY created_at DESC,id DESC LIMIT 100');$q->execute($admin?[]:[$owner]);
    return array_map(static fn(array $row):array=>vp3_hardware_store_order_view_v1($pdo,$row),$q->fetchAll(PDO::FETCH_ASSOC));
}

function vp3_hardware_store_prior_order_v1(PDO $pdo,int $owner,string $request,string $digest): ?array
{
    $q=$pdo->prepare('SELECT * FROM vp3_hardware_store_orders_v1 WHERE owner_user_id=? AND request_id=?'.vp3_hardware_store_lock_v1($pdo));$q->execute([$owner,$request]);$row=$q->fetch(PDO::FETCH_ASSOC);
    if($row&&!hash_equals($row['request_sha256'],$digest))throw new RuntimeException('That order request was already used with different contents.',409);
    if($row)return $row;
    // A page reload may replace the client request UUID after a lost response.
    // The same reviewed purchase still resumes the one existing active order.
    $q=$pdo->prepare("SELECT * FROM vp3_hardware_store_orders_v1 WHERE owner_user_id=? AND request_sha256=? AND kind IN ('test','purchase') AND payment_status IN ('unpaid','pending') AND fulfillment_status<>'cancelled' ORDER BY created_at DESC LIMIT 1".vp3_hardware_store_lock_v1($pdo));
    $q->execute([$owner,$digest]);return $q->fetch(PDO::FETCH_ASSOC)?:null;
}

/** Only this transaction reserves inventory. Provider retries reuse its durable request ID. */
function vp3_hardware_store_prepare_order_v1(PDO $pdo,array $user,array $input): array
{
    vp3_hardware_store_fields_v1($input,['cart_revision','review_hash','shipping','email','request_id','terms_accepted']);
    $request=vp3_hardware_id_v1($input['request_id']??null);$revision=vp3_hardware_store_int_v1($input['cart_revision']??null,1,PHP_INT_MAX,'cart revision');
    $hash=$input['review_hash']??null;if(!is_string($hash)||!preg_match('/^[a-f0-9]{64}$/D',$hash)||($input['terms_accepted']??null)!==true)throw new InvalidArgumentException('Review the current order and accept its purchase terms.');
    $shipping=vp3_hardware_store_shipping_v1($input['shipping']??null);$email=vp3_hardware_store_email_v1($input['email']??null);
    $digest=hash('sha256',vp3_hardware_store_json_v1(['purchase',$revision,$hash,$shipping,$email,true]));
    return vp3_hardware_store_atomic_v1($pdo,function()use($pdo,$user,$request,$revision,$hash,$shipping,$email,$digest):array{
        $live=vp3_hardware_store_scope_v1($pdo,$user);$owner=(int)$live['id'];$prior=vp3_hardware_store_prior_order_v1($pdo,$owner,$request,$digest);if($prior)return $prior;
        $q=$pdo->prepare("SELECT COUNT(*) FROM vp3_hardware_store_orders_v1 WHERE owner_user_id=? AND kind=? AND payment_status IN ('unpaid','pending') AND fulfillment_status<>'cancelled'");$q->execute([$owner,vp3_store_checkout_kind_v1()]);
        if((int)$q->fetchColumn()>=3)throw new RuntimeException('Finish or cancel an existing checkout before starting another order.',409);
        $review=vp3_hardware_store_review_v1($pdo,$live,['shipping'=>$shipping,'email'=>$email],true);
        if($review['cart_revision']!==$revision||!hash_equals($review['hash'],$hash))throw new RuntimeException('Your cart, product terms, or availability changed. Review the order again.',409);
        if(!$review['can_checkout'])throw new RuntimeException(implode(' ',$review['reasons']),409);
        return vp3_store_reserve_v1($pdo,$owner,$request,$digest,$review,$shipping,$email);
    });
}

/** The cart and an accepted, versioned quote both reserve the exact reviewed products. */
function vp3_store_reserve_v1(PDO $pdo,int $owner,string $request,string $digest,array $review,array $shipping,string $email):array
{
        if(!$pdo->inTransaction())throw new LogicException('Order transaction required.');
        $hash=$review['hash'];
        $kind=vp3_store_checkout_kind_v1();
        if($review['checkout_kind']!==$kind)throw new RuntimeException('Payment mode changed. Review checkout again.',409);
        $totals=[];foreach($review['items'] as $item)$totals[$item['product_id']]=($totals[$item['product_id']]??0)+$item['quantity'];ksort($totals,SORT_STRING);
        if($kind==='purchase')foreach($totals as $id=>$quantity){
            $q=$pdo->prepare('UPDATE vp3_hardware_store_products_v1 SET stock_reserved=stock_reserved+?,revision=revision+1,updated_at=? WHERE id=? AND stock_on_hand-stock_reserved>=?');
            $q->bindValue(1,$quantity,PDO::PARAM_INT);$q->bindValue(2,time(),PDO::PARAM_INT);$q->bindValue(3,$id,PDO::PARAM_STR);$q->bindValue(4,$quantity,PDO::PARAM_INT);$q->execute();
            if($q->rowCount()!==1)throw new RuntimeException('Stock changed. Review the order again.',409);
        }
        $id=vp3_hardware_store_uuid_v1();$items=$review['items'];
        foreach($items as $index=>&$item)$item['order_line_id']=vp3_hardware_store_order_line_id_v2($id,$index);unset($item);
        $snapshot=['checkout_kind'=>$kind,'items'=>$items,'settings_revision'=>$review['settings_revision'],'settings'=>$review['settings'],'terms'=>$review['terms'],'tax_mode'=>$review['tax_mode'],'review_hash'=>$hash,'terms_accepted_at'=>gmdate('c')];
        if(isset($review['offer']))$snapshot['offer']=$review['offer'];
        $pdo->prepare("INSERT INTO vp3_hardware_store_orders_v1
            (id,owner_user_id,kind,revision,request_id,request_sha256,payment_status,fulfillment_status,currency,subtotal_cents,shipping_cents,tax_cents,total_cents,snapshot_json,shipping_json,email,stock_reserved,stock_released,hold_expires_at,created_at,updated_at)
            VALUES(?,?,?,1,?,?,'unpaid','awaiting_payment',?,?,?,?,?,?,?,?,?,0,?,?,?)")
            ->execute([$id,$owner,$kind,$request,$digest,$review['currency'],$review['subtotal_cents'],$review['shipping_cents'],0,$review['total_cents'],vp3_hardware_store_json_v1($snapshot),vp3_hardware_store_json_v1($shipping),$email,(int)($kind==='purchase'),time()+3600,time(),time()]);
        vp3_hardware_store_event_v1($pdo,$id,$owner,'order_created',['payment_status'=>'unpaid','fulfillment_status'=>'awaiting_payment']);
        return vp3_hardware_store_order_row_v1($pdo,$id);
}

function vp3_hardware_store_quote_v1(PDO $pdo,array $user,array $input): array
{
    vp3_hardware_store_fields_v1($input,['request_id','build_id','build_revision','cart_revision','email','shipping','note']);
    $request=vp3_hardware_id_v1($input['request_id']??null);$email=vp3_hardware_store_email_v1($input['email']??null);$note=vp3_hardware_text_v1($input['note']??'',4000);
    $shipping=isset($input['shipping'])?vp3_hardware_store_shipping_v1($input['shipping']):[];
    $buildId=isset($input['build_id'])?vp3_hardware_id_v1($input['build_id']):null;$buildRevision=$buildId?vp3_hardware_store_int_v1($input['build_revision']??null,1,PHP_INT_MAX,'build revision'):null;
    $cartRevision=isset($input['cart_revision'])?vp3_hardware_store_int_v1($input['cart_revision'],1,PHP_INT_MAX,'cart revision'):null;
    if(!$buildId&&isset($input['build_revision']))throw new InvalidArgumentException('Choose the saved build for this revision.');
    if(!$buildId&&!$cartRevision)throw new InvalidArgumentException('Choose a saved build or cart to request a quote.');
    $digest=hash('sha256',vp3_hardware_store_json_v1(['quote',$buildId,$buildRevision,$cartRevision,$email,$shipping,$note]));
    return vp3_hardware_store_atomic_v1($pdo,function()use($pdo,$user,$request,$email,$note,$shipping,$buildId,$buildRevision,$cartRevision,$digest):array{
        $live=vp3_hardware_store_scope_v1($pdo,$user);$owner=(int)$live['id'];$prior=vp3_hardware_store_prior_order_v1($pdo,$owner,$request,$digest);if($prior)return $prior;
        $rules=vp3_hardware_store_settings_v1($pdo);
        if(!empty($rules['rates'])&&!in_array($shipping['country']??null,$rules['allowed_countries'],true))throw new InvalidArgumentException('Include a supported delivery address for this quote.');
        $q=$pdo->prepare("SELECT COUNT(*) FROM vp3_hardware_store_orders_v1 WHERE owner_user_id=? AND kind='quote' AND fulfillment_status IN ('requested','reviewing')");$q->execute([$owner]);
        if((int)$q->fetchColumn()>=100)throw new RuntimeException('Your account has too many open quote requests. Review the existing requests first.',409);
        $snapshot=['items'=>[],'build'=>null,'note'=>$note,'quote_only'=>true,'sdk_installation_available'=>false];
        if($buildId)$snapshot['build']=vp3_hardware_store_build_v1($pdo,$live,$buildId,$buildRevision,true);
        if($cartRevision){$cart=vp3_hardware_store_cart_row_v1($pdo,$owner,true);if(!$cart||(int)$cart['revision']!==$cartRevision)throw new RuntimeException('Your cart changed. Reload before requesting a quote.',409);
            $lines=json_decode($cart['items_json'],true,32,JSON_THROW_ON_ERROR);if(!$lines)throw new RuntimeException('Your cart is empty.',409);
            $products=vp3_hardware_store_product_graph_v2($pdo,array_column($lines,'product_id'),true);
            foreach($lines as $line){$p=$products[$line['product_id']]??null;if(!$p||$p['status']!=='published')throw new RuntimeException('A product is no longer available. Update your cart.',409);
                $build=isset($line['build_id'])?vp3_hardware_store_build_v1($pdo,$live,$line['build_id'],(int)$line['build_revision'],true):null;
                $snapshot['items'][]=vp3_hardware_store_line_snapshot_v2($pdo,$p,(int)$line['quantity'],$build,$products,true);
            }
        }
        $id=vp3_hardware_store_uuid_v1();
        foreach($snapshot['items'] as $index=>&$item)$item['order_line_id']=vp3_hardware_store_order_line_id_v2($id,$index);unset($item);
        $snapshotJson=vp3_hardware_store_json_v1($snapshot);if(strlen($snapshotJson)>240000)throw new InvalidArgumentException('This quote contains too much build detail.');
        $pdo->prepare("INSERT INTO vp3_hardware_store_orders_v1
            (id,owner_user_id,kind,revision,request_id,request_sha256,payment_status,fulfillment_status,currency,subtotal_cents,shipping_cents,tax_cents,total_cents,snapshot_json,shipping_json,email,stock_reserved,stock_released,hold_expires_at,created_at,updated_at)
            VALUES(?,?,'quote',1,?,?,'unpaid','requested','usd',0,0,0,0,?,?,?,0,0,0,?,?)")
            ->execute([$id,$owner,$request,$digest,$snapshotJson,vp3_hardware_store_json_v1($shipping),$email,time(),time()]);
        vp3_hardware_store_event_v1($pdo,$id,$owner,'quote_requested',['note'=>$note,'payment_required'=>false]);return vp3_hardware_store_order_row_v1($pdo,$id);
    });
}

/** Called only with an order lock inside the payment transaction. */
function vp3_hardware_store_stock_v1(PDO $pdo,array $row,bool $consume,string $reason): void
{
    if(!$pdo->inTransaction())throw new LogicException('Stock changes require an order transaction.');
    $live=vp3_hardware_store_order_row_v1($pdo,$row['id'],true);
    if($live['kind']==='test'){
        if(!$live['stock_released']){
            $pdo->prepare('UPDATE vp3_hardware_store_orders_v1 SET stock_released=1 WHERE id=?')->execute([$live['id']]);
            vp3_hardware_store_event_v1($pdo,$live['id'],null,'test_closed',['reason'=>$reason]);
        }
        return;
    }
    if(empty($live['stock_reserved'])||!empty($live['stock_released']))return;
    $snapshot=json_decode($live['snapshot_json'],true,40,JSON_THROW_ON_ERROR);$totals=[];
    // Inventory belongs to the purchased SKU. A kit is prepacked inventory;
    // its informational kit_contents never allocate or consume loose stock.
    foreach($snapshot['items'] as $item)$totals[$item['product_id']]=($totals[$item['product_id']]??0)+(int)$item['quantity'];ksort($totals,SORT_STRING);
    foreach($totals as $id=>$quantity){$p=vp3_hardware_store_product_row_v1($pdo,$id,true);if(!$p||(int)$p['stock_reserved']<$quantity||($consume&&(int)$p['stock_on_hand']<$quantity))throw new RuntimeException('Reserved inventory requires administrator review.',409);
        if($consume)$pdo->prepare('UPDATE vp3_hardware_store_products_v1 SET stock_on_hand=stock_on_hand-?,stock_reserved=stock_reserved-?,revision=revision+1,updated_at=? WHERE id=?')->execute([$quantity,$quantity,time(),$id]);
        else $pdo->prepare('UPDATE vp3_hardware_store_products_v1 SET stock_reserved=stock_reserved-?,revision=revision+1,updated_at=? WHERE id=?')->execute([$quantity,time(),$id]);
    }
    $pdo->prepare('UPDATE vp3_hardware_store_orders_v1 SET stock_reserved=0,stock_released=1 WHERE id=?')->execute([$row['id']]);
    vp3_hardware_store_event_v1($pdo,$row['id'],null,$consume?'stock_consumed':'stock_released',['reason'=>$reason]);
}

function vp3_hardware_store_release_stock_v1(PDO $pdo,array $row,string $reason): void
{
    vp3_hardware_store_stock_v1($pdo,$row,false,$reason);
}

function vp3_hardware_store_consume_stock_v1(PDO $pdo,array $row): void
{
    vp3_hardware_store_stock_v1($pdo,$row,true,'verified_payment');
}

function vp3_hardware_store_order_update_v1(PDO $pdo,array $user,array $input): array
{
    vp3_hardware_store_fields_v1($input,['id','expected_revision','fulfillment_status','note','tracking_number','tracking_url','packages']);
    $id=vp3_hardware_id_v1($input['id']??null);$expected=vp3_hardware_store_int_v1($input['expected_revision']??null,1,PHP_INT_MAX,'order revision');
    $status=vp3_hardware_text_v1($input['fulfillment_status']??null,24,true);$note=vp3_hardware_text_v1($input['note']??'',2000);
    $tracking=vp3_hardware_text_v1($input['tracking_number']??'',100);$url=vp3_hardware_text_v1($input['tracking_url']??'',1000);
    if($url!==''){$parts=parse_url($url);if(!is_array($parts)||($parts['scheme']??'')!=='https'||empty($parts['host'])||isset($parts['user'])||isset($parts['pass'])||preg_match('/[\x00-\x20\x7f]/',$url))throw new InvalidArgumentException('Use an HTTPS shipment tracking link.');}
    return vp3_hardware_store_atomic_v1($pdo,function()use($pdo,$user,$id,$expected,$status,$note,$tracking,$url,$input):array{
        $live=vp3_hardware_store_scope_v1($pdo,$user,true);$row=vp3_hardware_store_order_row_v1($pdo,$id,true);
        if((int)$row['revision']!==$expected)throw new RuntimeException('This order changed. Reload before updating.',409);
        $from=$row['fulfillment_status'];
        if(vp3_store_test_order_v1($pdo,$row))throw new RuntimeException('Test checkouts cannot be fulfilled.',409);
        if($row['kind']==='quote'){
            $allowed=['requested'=>['reviewing','cancelled'],'reviewing'=>['quoted','cancelled'],'quoted'=>['reviewing','cancelled'],'cancelled'=>[]];
            if(!in_array($status,$allowed[$from]??[],true))throw new RuntimeException('Choose a valid quote review step.',409);
            if($note==='')throw new InvalidArgumentException('Add a customer-visible quote review note.');
            if($tracking!==''||$url!=='')throw new InvalidArgumentException('Quote requests do not have shipments.');
        }else{
            if($row['payment_status']!=='paid')throw new RuntimeException('Only a verified paid order can enter fulfillment.',409);
            $allowed=['awaiting_payment'=>['processing'],'queued'=>['processing'],'processing'=>['ready','shipped'],'ready'=>['shipped','completed'],'shipped'=>['completed'],'completed'=>[]];
            if(!in_array($status,$allowed[$from]??[],true))throw new RuntimeException('Choose the next valid fulfillment step.',409);
            if(vp3_dispatch_rows_v4($pdo,"SELECT id FROM vp3_store_refunds_v6 WHERE order_id=? AND state IN ('requested','pending')",[$id]))throw new RuntimeException('Review the pending refund before shipping.',409);
            if(isset($input['packages'])){
                if($status!=='shipped'||!is_array($input['packages']))throw new InvalidArgumentException('Review the package list.');
                [$tracking,$url]=vp3_store_ship_v6($pdo,$row,(int)$live['id'],$input['packages']);
            }
            if($status==='completed'&&vp3_store_packages_v6($pdo,$id))throw new RuntimeException('Confirm each package separately.',409);
            if($status==='shipped'&&$tracking==='')throw new InvalidArgumentException('Enter the actual shipment tracking number.');
            if($from==='shipped'&&(($tracking!==''&&$tracking!==$row['tracking_number'])||($url!==''&&$url!==$row['tracking_url'])))
                throw new InvalidArgumentException('Keep the original shipment details when confirming delivery.');
            if(!isset($input['packages']))vp3_dispatch_ship_v4($pdo,$row,(int)$live['id'],$status,$tracking);
        }
        $pdo->prepare('UPDATE vp3_hardware_store_orders_v1 SET fulfillment_status=?,revision=revision+1,tracking_number=?,tracking_url=?,updated_at=? WHERE id=?')
            ->execute([$status,$tracking!==''?$tracking:$row['tracking_number'],$url!==''?$url:$row['tracking_url'],time(),$id]);
        vp3_hardware_store_event_v1($pdo,$id,(int)$live['id'],'fulfillment_updated',['from'=>$from,'to'=>$status,'note'=>$note,'tracking_number'=>$tracking,'tracking_url'=>$url]);
        return vp3_hardware_store_order_view_v1($pdo,vp3_hardware_store_order_row_v1($pdo,$id));
    });
}

function vp3_hardware_store_request_v1(PDO $pdo,array $user,array $input): array
{
    $user=vp3_hardware_store_scope_v1($pdo,$user);$owner=(int)$user['id'];
    if(!is_int($input['owner_id']??null)||$input['owner_id']!==$owner)throw new RuntimeException('The workspace account changed. Reload this page.',403);
    $action=$input['action']??null;if(!is_string($action))throw new InvalidArgumentException('Choose a Hardware Store action.');unset($input['owner_id'],$input['action']);
    switch($action){
        case 'refund_issue':case 'refund_check':case 'credit_review':
            require_once __DIR__.'/hardware-store-payments-v1.php';
            return vp3_store_money_v6($pdo,$user,$action,$input);
        case 'bag_merge':
            require_once __DIR__.'/hardware-storefront-v6.php';
            return vp3_shop_merge_v6($pdo,$user,$input);
        case 'store_prefs':case 'store_prefs_save':return vp3_store_notifications_v6($pdo,$user,$input,$action==='store_prefs_save');
        case 'delivery_response':return vp3_store_delivery_response_v1($pdo,$user,$input);
        case 'store_readiness':
            vp3_hardware_store_fields_v1($input,[]);
            vp3_hardware_store_scope_v1($pdo,$user,true);
            require_once __DIR__.'/hardware-store-readiness-v1.php';
            return ['readiness'=>vp3_store_readiness_v1($pdo,$user)];
        case 'package_delivered':return vp3_store_delivered_v6($pdo,$user,$input);
        case 'dispatch_get':return vp3_dispatch_admin_v4($pdo,$user,$input);
        case 'dispatch_change':return vp3_dispatch_change_v4($pdo,$user,$input,true);
        case 'serial_stock':return vp3_dispatch_stock_v4($pdo,$user,$input);
        case 'reorder_set':return vp3_dispatch_reorder_v4($pdo,$user,$input);
        case 'sales_plan':case 'sales_costs':case 'sales_costs_save':
            return ['record'=>vp3_store_accounting_v7($pdo,$user,$action,$input)];
        case 'sales_report':
            require_once __DIR__.'/hardware-store-report-v7.php';
            return ['report'=>vp3_store_report_v7($pdo,$user,$input)];
        case 'hardware_insights':
            vp3_hardware_store_fields_v1($input,[]);
            return ['products'=>vp3_dispatch_insights_v4($pdo,$user)];
        case 'kit_options':
            vp3_hardware_store_fields_v1($input,[]);
            return ['options'=>vp3_store_kit_options_v1($pdo)];
        case 'order_units':
            vp3_hardware_store_fields_v1($input,['id']);
            return ['units'=>vp3_store_order_units_v1($pdo,$user,vp3_hardware_id_v1($input['id']??null))];
        case 'order_page':return vp3_store_order_page_v1($pdo,$user,$input);
        case 'review_reservations':
            vp3_hardware_store_fields_v1($input,[]);vp3_hardware_store_scope_v1($pdo,$user,true);
            return ['outcomes'=>vp3_store_reservations_v1($pdo,null,3)];
        case 'quote_offer':return ['order'=>vp3_store_issue_offer_v1($pdo,$user,$input)];
        case 'quote_accept':return ['order'=>vp3_hardware_store_order_view_v1($pdo,vp3_store_accept_offer_v1($pdo,$user,$input))];
        case 'cart_summary':
            vp3_hardware_store_fields_v1($input,[]);
            return ['owner_id'=>$owner,'cart'=>vp3_hardware_store_cart_v1($pdo,$owner),'currency'=>vp3_hardware_store_settings_v1($pdo)['currency']];
        case 'bootstrap':
            vp3_hardware_store_fields_v1($input,[]);return ['catalog'=>vp3_hardware_store_catalog_v1($pdo),'cart'=>vp3_hardware_store_cart_v1($pdo,$owner),'orders'=>vp3_hardware_store_orders_v1($pdo,$owner),'settings'=>vp3_hardware_store_settings_v1($pdo),'admin'=>vp3_hardware_store_is_admin_v1($user)];
        case 'admin_bootstrap':
            vp3_hardware_store_fields_v1($input,[]);vp3_hardware_store_scope_v1($pdo,$user,true);$catalog=vp3_hardware_store_catalog_v1($pdo,true);return ['catalog'=>$catalog,'launch'=>vp3_store_launch_v1($pdo,$catalog),'orders'=>vp3_hardware_store_orders_v1($pdo,$owner,true),'settings'=>vp3_hardware_store_settings_v1($pdo),'admin'=>true];
        case 'cart_set':return ['cart'=>vp3_hardware_store_cart_set_v1($pdo,$user,$input)];
        case 'build_preview':return vp3_hardware_store_build_preview_v1($pdo,$user,$input);
        case 'cart_review':return ['review'=>vp3_hardware_store_review_v1($pdo,$user,$input),'cart'=>vp3_hardware_store_cart_v1($pdo,$owner)];
        case 'quote_request':return ['order'=>vp3_hardware_store_order_view_v1($pdo,vp3_hardware_store_quote_v1($pdo,$user,$input))];
        case 'orders':vp3_hardware_store_fields_v1($input,[]);return ['orders'=>vp3_hardware_store_orders_v1($pdo,$owner)];
        case 'order_get':
            vp3_hardware_store_fields_v1($input,['id']);$row=vp3_hardware_store_order_row_v1($pdo,vp3_hardware_id_v1($input['id']??null));
            if((int)$row['owner_user_id']!==$owner&&!vp3_hardware_store_is_admin_v1($user))throw new RuntimeException('Hardware order not found.',404);return ['order'=>vp3_hardware_store_order_view_v1($pdo,$row)];
        case 'product_save':return ['product'=>vp3_hardware_store_product_save_v1($pdo,$user,$input)];
        case 'settings_save':return ['settings'=>vp3_hardware_store_settings_save_v1($pdo,$user,$input)];
        case 'order_update':return ['order'=>vp3_hardware_store_order_update_v1($pdo,$user,$input)];
        case 'checkout':
            require_once __DIR__.'/hardware-store-payments-v1.php';
            $row=vp3_hardware_store_prepare_order_v1($pdo,$user,$input);
            return vp3_hardware_store_checkout_v1($pdo,$user,$row['id'],(int)$row['revision']);
        case 'resume_checkout':
            vp3_hardware_store_fields_v1($input,['order_id','expected_revision']);require_once __DIR__.'/hardware-store-payments-v1.php';
            return vp3_hardware_store_checkout_v1($pdo,$user,vp3_hardware_id_v1($input['order_id']??null),vp3_hardware_store_int_v1($input['expected_revision']??null,1,PHP_INT_MAX,'order revision'));
        case 'cancel_checkout':
            vp3_hardware_store_fields_v1($input,['order_id','expected_revision']);require_once __DIR__.'/hardware-store-payments-v1.php';
            return vp3_hardware_store_cancel_checkout_v1($pdo,$user,vp3_hardware_id_v1($input['order_id']??null),vp3_hardware_store_int_v1($input['expected_revision']??null,1,PHP_INT_MAX,'order revision'));
        default:throw new InvalidArgumentException('Unknown Hardware Store action.');
    }
}

function vp3_hardware_store_http_request_v1(?PDO $pdo,?array $user,string $method,string $raw,string $expectedCsrf,bool $pageBound=true): array
{
    if($method!=='POST')throw new RuntimeException('Use POST.',405);
    if(!$user)throw new RuntimeException('Sign in to open the Hardware Store.',401);
    if(strlen($raw)>262144)throw new RuntimeException('This Hardware Store request is too large.',413);
    $object=json_decode($raw,false,40,JSON_THROW_ON_ERROR);if(!$object instanceof stdClass)throw new InvalidArgumentException('Enter a Hardware Store request.');
    $input=json_decode($raw,true,40,JSON_THROW_ON_ERROR);
    if(!is_string($input['csrf_token']??null)||$expectedCsrf===''||!hash_equals($expectedCsrf,$input['csrf_token']))throw new RuntimeException('Refresh the page to restore this session.',419);
    unset($input['csrf_token']);if(!$pageBound)throw new RuntimeException('The workspace account changed. Refresh the page.',403);
    if(!$pdo)throw new RuntimeException('Hardware Store storage is unavailable.',503);
    return vp3_hardware_store_request_v1($pdo,$user,$input);
}
