<?php
declare(strict_types=1);

function vp3_shop_live_v6(PDO $pdo):bool
{
    return (!function_exists('setting')||(string)setting('vp3_hardware_store_enabled_v1','1')==='1')
        &&vp3_hardware_store_ready_v1($pdo)&&!empty(vp3_hardware_store_settings_v1($pdo)['public_shop']);
}

function vp3_shop_catalog_v6(PDO $pdo):array
{
    if(!vp3_shop_live_v6($pdo))return [];
    $items=[];
    foreach(vp3_hardware_store_catalog_v1($pdo) as $p){
        if($p['status']!=='published')continue;
        $photo=$p['image_url'];
        if(!filter_var($photo,FILTER_VALIDATE_URL)||parse_url($photo,PHP_URL_SCHEME)!=='https'||parse_url($photo,PHP_URL_USER)!==null)$photo='';
        $parts=[];
        foreach($p['kit_contents'] as $line)if(!empty($line['title']))$parts[]=$line['quantity_per_kit'].' × '.$line['title'];
        $items[$p['id']]=array_intersect_key($p,array_flip(['id','sku','title','kind','description','price_cents','hardware_revision','lead_time']))+
            ['photo'=>$photo,'action'=>$p['purchase']['action'],'parts'=>$parts,'specs'=>$p['details']['specs']??[]];
    }
    return $items;
}

/** Merge into the current owner's cart once. No order, payment or stock hold on sign-in. */
function vp3_shop_merge_v6(PDO $pdo,array $user,array $input):array
{
    vp3_hardware_store_fields_v1($input,['items','expected_revision','transfer']);
    return vp3_hardware_store_atomic_v1($pdo,static function()use($pdo,$user,$input){
        $uid=(int)vp3_hardware_store_scope_v1($pdo,$user)['id'];
        $token=vp3_hardware_id_v1($input['transfer']??null);
        $add=$input['items']??null;
        if(!is_array($add)||!array_is_list($add)||!$add||count($add)>30)throw new InvalidArgumentException('Review your bag.');
        $digest=hash('sha256',vp3_hardware_store_json_v1($add));
        $previous=vp3_dispatch_rows_v4($pdo,'SELECT owner_user_id,digest FROM vp3_store_bags_v6 WHERE transfer_id=?',[$token])[0]??null;
        if($previous){
            if((int)$previous['owner_user_id']!==$uid||!hash_equals($digest,$previous['digest']))throw new RuntimeException('This bag has changed. Check your account cart.',409);
            return ['merged'=>true];
        }
        $current=vp3_hardware_store_cart_row_v1($pdo,$uid,true);
        $items=[];
        foreach(json_decode($current['items_json']??'[]',true,32,JSON_THROW_ON_ERROR) as $item)
            $items[$item['product_id'].'|'.($item['build_id']??'')]=array_diff_key($item,['build'=>true]);
        $public=vp3_shop_catalog_v6($pdo);
        foreach($add as $line){
            if(!is_array($line))throw new InvalidArgumentException('Check bag items.');
            vp3_hardware_store_fields_v1($line,['id','qty']);
            $id=vp3_hardware_id_v1($line['id']??null);
            if(!isset($public[$id])||$public[$id]['action']==='unavailable')throw new RuntimeException('A listing has changed. Refresh the storefront.',409);
            $qty=vp3_hardware_store_int_v1($line['qty']??null,1,99,'quantity');
            $items[$id.'|']=['product_id'=>$id,'quantity'=>$qty+($items[$id.'|']['quantity']??0)];
        }
        vp3_hardware_store_cart_set_v1($pdo,$user,['items'=>array_values($items),'expected_revision'=>$input['expected_revision']??null]);
        $pdo->prepare('INSERT INTO vp3_store_bags_v6(transfer_id,owner_user_id,digest,created_at) VALUES(?,?,?,?)')->execute([$token,$uid,$digest,time()]);
        return ['merged'=>true];
    });
}

function vp3_shop_page_v6(PDO $pdo,?array $user):void
{
    header('Cache-Control: private, no-store');
    header('Referrer-Policy: no-referrer');
    header("Content-Security-Policy: default-src 'self'; img-src 'self' https:; object-src 'none'; base-uri 'self'; frame-ancestors 'none'; form-action 'self'");
    if(!vp3_shop_live_v6($pdo)){
        http_response_code(404);echo 'The VP3 Store is currently closed.';return;
    }
    $catalog=vp3_shop_catalog_v6($pdo);
    $id=is_string($_GET['item']??null)?$_GET['item']:'';
    $selected=$catalog[$id]??null;
    if($id&&!$selected){http_response_code(404);echo 'This product is not available.';return;}
    $cart=null;
    if($user){
        try{
            vp3_hardware_store_scope_v1($pdo,$user);
            $cart=vp3_hardware_store_cart_row_v1($pdo,(int)$user['id'])?:['revision'=>0];
        }catch(RuntimeException){$cart=null;}
    }
    $shop=url('/shop.php');
    $links=['cart'=>url('/chat.php?hardware_store=1&hardware_store_tab=cart'),'api'=>url('/api/hardware-store-v1.php'),
        'signIn'=>url('/login.php?return_to='.rawurlencode($shop.'?bag=1')),'owner'=>$cart?(int)$user['id']:null,
        'token'=>$cart?csrf_token():null,'revision'=>(int)($cart['revision']??0),'signed'=>(bool)$user,
        'saved'=>$cart?array_sum(array_column(json_decode($cart['items_json']??'[]',true,32,JSON_THROW_ON_ERROR),'quantity')):0];
    $asset=static fn(string $path)=>e(url('/'.$path.'?v='.substr(hash_file('sha256',dirname(__DIR__).'/'.$path),0,12)));
    $categories=['kit'=>'Kit','manufactured'=>'Device','accessory'=>'Component'];
    require __DIR__.'/hardware-storefront-view-v6.php';
}
