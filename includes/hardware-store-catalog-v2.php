<?php
declare(strict_types=1);

/** Canonical component identities. Supplier research never sets VP3 retail price or inventory. */
function vp3_hardware_store_url_v2(mixed $value,bool $required=false): string
{
    $url=vp3_hardware_text_v1($value,1000,$required);
    if($url==='')return '';
    $parts=parse_url($url);
    if(!is_array($parts)||($parts['scheme']??'')!=='https'||empty($parts['host'])||isset($parts['user'])||isset($parts['pass'])||preg_match('/[\x00-\x20\x7f]/',$url)){
        throw new InvalidArgumentException('Use an HTTPS product reference without credentials.');
    }
    return $url;
}

function vp3_hardware_store_details_normalize_v2(mixed $input): array
{
    if(!is_array($input)||($input!==[]&&array_is_list($input)))throw new InvalidArgumentException('Enter product details as an object.');
    vp3_hardware_store_fields_v1($input,['manufacturer','mpn','hardware_catalog_ref','specs','sources','supplier_offers','notes']);
    $out=[];
    foreach(['manufacturer'=>120,'mpn'=>120,'hardware_catalog_ref'=>190] as $key=>$limit)$out[$key]=vp3_hardware_text_v1($input[$key]??'',$limit);
    foreach(['specs'=>40,'sources'=>12,'supplier_offers'=>12] as $key=>$limit){
        $entries=$input[$key]??[];
        if(!is_array($entries)||!array_is_list($entries)||count($entries)>$limit)throw new InvalidArgumentException('Too many or invalid product '.$key.'.');
        $out[$key]=[];
        foreach($entries as $entry){
            if(!is_array($entry)||array_is_list($entry))throw new InvalidArgumentException('Enter valid product '.$key.'.');
            if($key==='specs'){
                vp3_hardware_store_fields_v1($entry,['name','value']);
                $out[$key][]=['name'=>vp3_hardware_text_v1($entry['name']??null,80,true),'value'=>vp3_hardware_text_v1($entry['value']??null,500,true)];
            }elseif($key==='sources'){
                vp3_hardware_store_fields_v1($entry,['label','url']);
                $out[$key][]=['label'=>vp3_hardware_text_v1($entry['label']??null,100,true),'url'=>vp3_hardware_store_url_v2($entry['url']??null,true)];
            }else{
                vp3_hardware_store_fields_v1($entry,['supplier','sku','url','currency','unit_price_cents','availability','stock_quantity','checked_at','notes','evidence']);
                $availability=$entry['availability']??'unknown';$evidence=$entry['evidence']??'unknown';
                if(($entry['currency']??'usd')!=='usd'||!in_array($availability,['in_stock','out_of_stock','backorder','unknown','included'],true)
                    ||!in_array($evidence,['page','search_index','manufacturer_included','unknown'],true))throw new InvalidArgumentException('Choose valid supplier currency, availability, and evidence.');
                $date=vp3_hardware_text_v1($entry['checked_at']??null,10,true);
                if(preg_match('/^(\d{4})-(\d{2})-(\d{2})$/D',$date,$match)!==1||!checkdate((int)$match[2],(int)$match[3],(int)$match[1]))throw new InvalidArgumentException('Use a real YYYY-MM-DD supplier research date.');
                $price=$entry['unit_price_cents']??null;$stock=$entry['stock_quantity']??null;
                $out[$key][]=['supplier'=>vp3_hardware_text_v1($entry['supplier']??null,100,true),'sku'=>vp3_hardware_text_v1($entry['sku']??'',120),
                    'url'=>vp3_hardware_store_url_v2($entry['url']??null,true),'currency'=>'usd',
                    'unit_price_cents'=>$price===null?null:vp3_hardware_store_int_v1($price,0,VP3_HARDWARE_STORE_MAX_TOTAL_V1,'supplier price in cents'),
                    'availability'=>$availability,'stock_quantity'=>$stock===null?null:vp3_hardware_store_int_v1($stock,0,100000000,'supplier stock count'),
                    'checked_at'=>$date,'notes'=>vp3_hardware_text_v1($entry['notes']??'',2000),'evidence'=>$evidence];
            }
        }
    }
    $out['notes']=vp3_hardware_text_v1($input['notes']??'',4000);
    if(strlen(vp3_hardware_store_json_v1($out))>100000)throw new InvalidArgumentException('This product has too much listing detail.');
    return $out;
}

function vp3_hardware_store_details_view_v2(array $row,bool $admin=false): array
{
    $details=isset($row['details_json'])?json_decode($row['details_json'],true,16,JSON_THROW_ON_ERROR):vp3_hardware_store_details_normalize_v2([]);
    if(!$admin)unset($details['supplier_offers']);
    return $details;
}

function vp3_hardware_store_kit_items_normalize_v2(mixed $input,string $productId,string $kind): array
{
    if(!is_array($input)||!array_is_list($input)||count($input)>80)throw new InvalidArgumentException('Keep at most 80 canonical kit components.');
    if($kind!=='kit'&&$input)throw new InvalidArgumentException('Only kit products have kit components.');
    $out=[];$parents=[];
    foreach($input as $item){
        if(!is_array($item)||array_is_list($item))throw new InvalidArgumentException('Enter a canonical kit component.');
        vp3_hardware_store_fields_v1($item,['product_id','quantity','included_with_product_id']);
        $id=vp3_hardware_id_v1($item['product_id']??null);
        if($id===$productId||array_key_exists($id,$parents))throw new InvalidArgumentException('Kit components must be distinct products other than the kit itself.');
        $parent=isset($item['included_with_product_id'])?vp3_hardware_id_v1($item['included_with_product_id']):null;
        $parents[$id]=$parent;
        $out[]=['product_id'=>$id,'quantity'=>vp3_hardware_store_int_v1($item['quantity']??null,1,1000,'kit component quantity'),'included_with_product_id'=>$parent];
    }
    foreach($parents as $id=>$parent){
        if($parent!==null&&!array_key_exists($parent,$parents))throw new InvalidArgumentException('An included component must reference another component in this kit.');
        $seen=[$id=>true];
        while($parent!==null){
            if(isset($seen[$parent]))throw new InvalidArgumentException('Included kit components cannot form a cycle.');
            $seen[$parent]=true;$parent=$parents[$parent]??null;
        }
    }
    return $out;
}

function vp3_hardware_store_kit_items_v2(array $row): array
{
    return isset($row['kit_items_json'])?json_decode($row['kit_items_json'],true,16,JSON_THROW_ON_ERROR):[];
}

/** Resolve components without recursively allocating or reserving loose stock. */
function vp3_hardware_store_kit_contents_v2(PDO $pdo,array $row,int $quantity=1,bool $admin=false,?array $rows=null): array
{
    $out=['items'=>[],'ready'=>true,'issues'=>[]];
    if($row['kind']!=='kit')return $out;
    $refs=vp3_hardware_store_kit_items_v2($row);
    if(!$refs){$out['ready']=false;$out['issues'][]='Canonical kit components need administrator review.';return $out;}
    $resolved=$rows??[];$membership=array_column($refs,null,'product_id');
    if($rows===null)foreach($refs as $ref)$resolved[$ref['product_id']]=vp3_hardware_store_product_row_v1($pdo,$ref['product_id']);
    foreach($refs as $ref){
        $part=$resolved[$ref['product_id']]??null;
        if(!$part||$part['kind']==='kit'||$part['id']===$row['id']||$part['status']!=='published'){
            $out['ready']=false;$out['issues'][]='A kit component is unavailable or not published.';
            if(!$admin||!$part||$part['kind']==='kit'||$part['id']===$row['id'])continue;
        }
        if(!$admin){
            // An included child must not disclose an unpublished parent's UUID.
            $parent=$ref['included_with_product_id'];$seen=[$ref['product_id']=>true];
            while($parent!==null){
                $parentRow=$resolved[$parent]??null;
                if(isset($seen[$parent])||!isset($membership[$parent])||!$parentRow||$parentRow['kind']==='kit'||$parentRow['status']!=='published'){
                    $out['ready']=false;$out['issues'][]='A kit component is unavailable or not published.';continue 2;
                }
                $seen[$parent]=true;$parent=$membership[$parent]['included_with_product_id'];
            }
        }
        $details=vp3_hardware_store_details_view_v2($part);
        $entry=['product_id'=>$part['id'],'product_revision'=>(int)$part['revision'],'sku'=>$part['sku'],'title'=>$part['title'],'kind'=>$part['kind'],
            'hardware_revision'=>$part['hardware_revision'],'image_url'=>$part['image_url'],
            'manufacturer'=>$details['manufacturer'],'mpn'=>$details['mpn'],'hardware_catalog_ref'=>$details['hardware_catalog_ref'],
            'specs'=>$details['specs'],'sources'=>$details['sources'],'notes'=>$details['notes'],
            'quantity_per_kit'=>(int)$ref['quantity'],'quantity_total'=>(int)$ref['quantity']*$quantity,'included_with_product_id'=>$ref['included_with_product_id']];
        if($admin)$entry['status']=$part['status'];
        $out['items'][]=$entry;
    }
    $out['issues']=array_values(array_unique($out['issues']));
    return $out;
}

/** Lock the complete shallow product graph in UUID order before a purchase review. */
function vp3_hardware_store_product_graph_v2(PDO $pdo,array $ids,bool $lock=false): array
{
    $ids=array_values(array_unique($ids));$all=array_fill_keys($ids,true);
    foreach($ids as $id){$row=vp3_hardware_store_product_row_v1($pdo,$id);if($row&&$row['kind']==='kit')foreach(vp3_hardware_store_kit_items_v2($row) as $ref)$all[$ref['product_id']]=true;}
    $ids=array_keys($all);sort($ids,SORT_STRING);$rows=[];
    foreach($ids as $id)$rows[$id]=vp3_hardware_store_product_row_v1($pdo,$id,$lock);
    // If a kit changed its references while locks were being acquired, newly
    // referenced rows are absent. The review fails closed and must be refreshed.
    return $rows;
}

function vp3_hardware_store_order_line_id_v2(string $orderId,int $index): string
{
    $bytes=substr(hash('sha1',hex2bin(str_replace('-','',$orderId)).'vp3-hardware-order-line:'.$index,true),0,16);
    $bytes[6]=chr((ord($bytes[6])&15)|80);$bytes[8]=chr((ord($bytes[8])&63)|128);
    $hex=bin2hex($bytes);return substr($hex,0,8).'-'.substr($hex,8,4).'-'.substr($hex,12,4).'-'.substr($hex,16,4).'-'.substr($hex,20);
}

/** Freeze the purchased planning profile now; later catalog edits cannot change it. */
function vp3_hardware_store_purchased_builder_draft_v2(array $row,?array $build,array $contents=[]): ?array
{
    if (($row['kind']??'')!=='kit') return null;
    // A kit identifier can survive an administrator changing its composition.
    // Automatic Builder creation is valid only for the complete reviewed parts
    // profile, including quantities and manufacturer-included relationships.
    static $profiles;
    if ($profiles===null) {
        $seed=vp3_hardware_store_seed_data_v2();$parts=[];$profiles=[];
        foreach ($seed['components'] as $part) $parts[$part['id']]=$part['details']['hardware_catalog_ref']??'';
        foreach ($seed['kits'] as $kit) {
            $profile=[];
            foreach ($kit['kit_items'] as $ref) $profile[]=[$parts[$ref['product_id']]??'',(int)$ref['quantity'],
                $ref['included_with_product_id']===null?null:($parts[$ref['included_with_product_id']]??'')];
            sort($profile);$profiles[$kit['kit_id']]=$profile;
        }
    }
    $refs=[];$actual=[];
    foreach ($contents as $part) $refs[$part['product_id']]=$part['hardware_catalog_ref']??'';
    foreach ($contents as $part) {
        $ref=$part['hardware_catalog_ref']??'';
        if ($ref==='') return null;
        $parent=$part['included_with_product_id']??null;
        $actual[]=[$ref,(int)($part['quantity_per_kit']??0),$parent===null?null:($refs[$parent]??'')];
    }
    sort($actual);
    if (!$actual||!isset($profiles[$row['kit_id']??''])||$actual!==$profiles[$row['kit_id']]) return null;
    if (is_array($build['draft']??null)) return vp3_hardware_draft_v1($build['draft']);
    foreach (vp3_hardware_catalog_v1()['kits'] as $kit) {
        if ($kit['id']!==($row['kit_id']??'')) continue;
        return vp3_hardware_draft_v1([
            'name'=>$kit['title'],
            'configuration'=>[
                'board'=>$kit['board'],'battery'=>$kit['battery'],'speaker'=>$kit['speaker'],
                'lcd'=>$kit['lcd'],'camera'=>$kit['camera'],'custom_name'=>'My device',
                'custom_width_mm'=>null,'custom_depth_mm'=>null,'component_records'=>[],'custom_components'=>[],
            ],
            'service_mode'=>'self_install','custom_sdk_request'=>'','homeserver_required'=>false,'homeserver_notes'=>'',
        ]);
    }
    return null;
}

/** Public technical facts only; procurement offers never enter buyer records. */
function vp3_hardware_store_line_snapshot_v2(PDO $pdo,array $row,int $quantity,?array $build,?array $components=null,bool $quote=false): array
{
    $price=$row['price_cents']===null?null:(int)$row['price_cents'];
    $contents=vp3_hardware_store_kit_contents_v2($pdo,$row,$quantity,false,$components);
    return ['product_id'=>$row['id'],'product_revision'=>(int)$row['revision'],'sku'=>$row['sku'],'title'=>$row['title'],'kind'=>$row['kind'],
        'kit_id'=>$row['kit_id'],'purchased_builder_draft'=>vp3_hardware_store_purchased_builder_draft_v2($row,$build,$contents['items']),
        'builder_catalog_version'=>vp3_hardware_catalog_v1()['version'],
        'hardware_revision'=>$row['hardware_revision'],'image_url'=>$row['image_url'],'quantity'=>$quantity,
        'unit_price_cents'=>$price,'line_total_cents'=>$quote||$price===null?null:$price*$quantity,
        'bom'=>json_decode($row['bom_json'],true,16,JSON_THROW_ON_ERROR),'build'=>$build,
        'details'=>vp3_hardware_store_details_view_v2($row),'inventory_policy'=>$row['kind']==='kit'?'prepacked_kit':'individual_product',
        'kit_contents'=>$contents['items'],'kit_contents_ready'=>$contents['ready'],'kit_contents_issues'=>$contents['issues']];
}

/** The local include flag cannot be supplied by an HTTP request or survive the caller's scope. */
function vp3_hardware_store_seed_data_v2(): array
{
    $path=__DIR__.'/hardware-store-catalog-data-v1.php';
    if(!is_file($path))throw new RuntimeException('The Hardware Store seed catalog is missing from this installation.',503);
    $vp3HardwareStoreCatalogSeedInternalV1=true;
    $asset=require $path;
    if(!is_array($asset))throw new RuntimeException('The Hardware Store seed catalog is invalid.',503);
    return $asset;
}

/** Setup/upgrade only. Repeated imports never replace an administrator's product. */
function vp3_hardware_store_seed_catalog_v2(PDO $pdo,?array $asset=null): void
{
    $asset??=vp3_hardware_store_seed_data_v2();
    vp3_hardware_store_fields_v1($asset,['schema','components','kits']);
    if(($asset['schema']??'')!=='vp3.hardware-store.catalog.v1')throw new InvalidArgumentException('Unsupported Hardware Store seed catalog.');
    $products=[];$skus=[];
    foreach(['components'=>'accessory','kits'=>'kit'] as $key=>$kind){
        $entries=$asset[$key]??[];
        if(!is_array($entries)||!array_is_list($entries)||count($entries)>200)throw new InvalidArgumentException('Invalid Hardware Store seed products.');
        foreach($entries as $entry){
            if(!is_array($entry))throw new InvalidArgumentException('Invalid Hardware Store seed product.');
            vp3_hardware_store_fields_v1($entry,['seed_key','id','sku','kit_id','title','description','hardware_revision','image_url','details','kit_items']);
            $id=vp3_hardware_id_v1($entry['id']??null);$sku=vp3_hardware_text_v1($entry['sku']??null,64,true);
            if(preg_match('/^[A-Z0-9][A-Z0-9._-]{0,63}$/D',$sku)!==1||isset($products[$id])||isset($skus[$sku]))throw new InvalidArgumentException('Seed products need unique canonical IDs and SKUs.');
            $kit=vp3_hardware_text_v1($entry['kit_id']??'',80);
            if($kit!==''&&($kind!=='kit'||!in_array($kit,array_column(vp3_hardware_catalog_v1()['kits'],'id'),true)))throw new InvalidArgumentException('Unknown seed kit.');
            $products[$id]=['id'=>$id,'sku'=>$sku,'kind'=>$kind,'kit_id'=>$kit,'title'=>vp3_hardware_text_v1($entry['title']??null,160,true),
                'description'=>vp3_hardware_text_v1($entry['description']??'',4000),'hardware_revision'=>vp3_hardware_text_v1($entry['hardware_revision']??'',64),
                'image_url'=>vp3_hardware_store_url_v2($entry['image_url']??''),'details'=>vp3_hardware_store_details_normalize_v2($entry['details']??[]),
                'kit_items'=>vp3_hardware_store_kit_items_normalize_v2($entry['kit_items']??[],$id,$kind)];
            $skus[$sku]=true;
        }
    }
    foreach($products as $product)foreach($product['kit_items'] as $ref){
        if(!isset($products[$ref['product_id']])||$products[$ref['product_id']]['kind']==='kit')throw new InvalidArgumentException('Seed kits must reference canonical component products in this asset.');
    }
    vp3_hardware_store_atomic_v1($pdo,function()use($pdo,$products):void{
        foreach($products as $product){
            $row=vp3_hardware_store_product_row_v1($pdo,$product['id'],true);
            if($row){
                // The original installer created only these untouched private
                // starter kits. A revision, price, stock, or content edit stops
                // automatic enrichment permanently, including archived rows.
                $legacy=null;foreach(vp3_hardware_catalog_v1()['kits'] as $kit)if($kit['id']===$row['kit_id'])$legacy=$kit;
                if(!$legacy||$product['kind']!=='kit'||$product['kit_id']!==$row['kit_id']||(int)$row['revision']!==1||$row['kind']!=='kit'||$row['status']!=='draft'||$row['availability']!=='quote'
                    ||$row['price_cents']!==null||$row['stock_on_hand']!==null||(int)$row['stock_reserved']!==0||(int)$row['ready']!==0
                    ||$row['hardware_revision']!==''||$row['image_url']!==''||$row['lead_time']!==''||$row['title']!=='VP3 '.$legacy['title']
                    ||$row['description']!=='A hardware kit based on the saved Hardware Builds configuration. Availability and fulfillment require review. SDK installation is not included.'
                    ||$row['sku']!==$product['sku']||$row['bom_json']!==vp3_hardware_store_json_v1(vp3_hardware_store_kit_bom_v1($legacy))
                    ||$row['details_json']!==null||$row['kit_items_json']!==null)continue;
                $pdo->prepare('UPDATE vp3_hardware_store_products_v1 SET title=?,description=?,hardware_revision=?,image_url=?,details_json=?,kit_items_json=?,updated_at=? WHERE id=? AND revision=1')
                    ->execute([$product['title'],$product['description'],$product['hardware_revision'],$product['image_url'],vp3_hardware_store_json_v1($product['details']),vp3_hardware_store_json_v1($product['kit_items']),time(),$product['id']]);
                continue;
            }
            $q=$pdo->prepare('SELECT id FROM vp3_hardware_store_products_v1 WHERE sku=?');$q->execute([$product['sku']]);
            if($q->fetchColumn())continue; // A locally assigned SKU belongs to its existing product.
            $pdo->prepare("INSERT INTO vp3_hardware_store_products_v1
                (id,revision,sku,kind,kit_id,title,description,status,availability,price_cents,currency,stock_on_hand,stock_reserved,bom_json,lead_time,ready,hardware_revision,image_url,details_json,kit_items_json,created_at,updated_at)
                VALUES(?,1,?,?,?,?,?,'draft','quote',NULL,'usd',NULL,0,'[]','',0,?,?,?,?,?,?)")
                ->execute([$product['id'],$product['sku'],$product['kind'],$product['kit_id'],$product['title'],$product['description'],$product['hardware_revision'],$product['image_url'],vp3_hardware_store_json_v1($product['details']),vp3_hardware_store_json_v1($product['kit_items']),time(),time()]);
        }
    });
}
