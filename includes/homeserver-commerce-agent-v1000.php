<?php
declare(strict_types=1);

require_once __DIR__.'/homeserver-connector-grants-r7.php';
require_once __DIR__.'/homeserver-connector-intent-r7.php';

require_once __DIR__.'/profile-commerce-v900.php';
require_once __DIR__.'/profile-commerce-checkout-v900.php';
require_once __DIR__.'/profile-commerce-ops-v900.php';

const VP3_HOMESERVER_COMMERCE_AGENT_V1000='homeserver-commerce-agent-v1000-20260912';
const VP3_COMMERCE_AGENT_CONTRACT='commerce-agent-v1';
const VP3_COMMERCE_AGENT_SHA256='b61b1baea945286fb006ef78f7f798b4a604284145a74f71628d43779173bf77';

function homeserver_commerce_agent_v1000_schema_ready(): bool
{
    $pdo = db();
    return $pdo && homeserver_readiness_r7($pdo,'commerce')['ready'];
}

function homeserver_commerce_agent_v1000_ensure_schema(PDO $pdo): void
{
    homeserver_grant_r7_ensure_schema($pdo);
    $pdo->exec("CREATE TABLE IF NOT EXISTS homeserver_commerce_agent_tokens (
        user_id INT UNSIGNED NOT NULL PRIMARY KEY,
        token_hash CHAR(64) NOT NULL UNIQUE,
        token_enc TEXT NOT NULL,
        token_prefix VARCHAR(16) NOT NULL DEFAULT '',
        status ENUM('active','revoked') NOT NULL DEFAULT 'active',
        provisioned_at DATETIME NULL,
        last_used_at DATETIME NULL,
        created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        CONSTRAINT fk_hs_commerce_agent_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    $pdo->exec("CREATE TABLE IF NOT EXISTS homeserver_commerce_agent_idempotency (
        id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
        user_id INT UNSIGNED NOT NULL,
        operation VARCHAR(96) NOT NULL,
        idempotency_key VARCHAR(160) NOT NULL,
        response_json LONGTEXT NULL,
        created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        UNIQUE KEY uq_hs_commerce_agent_idem (user_id,operation,idempotency_key),
        CONSTRAINT fk_hs_commerce_agent_idem_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
}

function homeserver_commerce_agent_v1000_revoke(int $userId): void
{
    homeserver_grant_r7_revoke($userId,'commerce');
}

function homeserver_commerce_agent_v1000_authenticate(string $rawToken): ?int
{
    return homeserver_grant_r7_authenticate('commerce',$rawToken);
}

function homeserver_commerce_agent_v1000_status(int $userId): array
{
    return homeserver_grant_r7_status($userId,'commerce') + ['version'=>'v10.00','contract'=>VP3_COMMERCE_AGENT_CONTRACT,'contract_sha256'=>VP3_COMMERCE_AGENT_SHA256];
}

function homeserver_commerce_agent_v1000_provision(int $userId,bool $rotate=false): array
{
    return homeserver_grant_r7_setup($userId,'commerce',$rotate,url('/api/homeserver-commerce-agent-v1000.php'),
        'vp3.commerce.connector.configure',[
            'contract'=>VP3_COMMERCE_AGENT_CONTRACT,'contract_sha256'=>VP3_COMMERCE_AGENT_SHA256,
            'capabilities'=>array_keys(homeserver_commerce_agent_v1000_permissions()),
        ],static fn(array $result): bool => ($result['contract_sha256'] ?? '') === VP3_COMMERCE_AGENT_SHA256
    ) + ['version'=>'v10.00','contract'=>VP3_COMMERCE_AGENT_CONTRACT,'contract_sha256'=>VP3_COMMERCE_AGENT_SHA256];
}

function homeserver_commerce_agent_v1000_permissions(): array
{
    return ['vp3.commerce.agent.status'=>'commerce.read','vp3.commerce.catalog.search'=>'commerce.read','vp3.commerce.product.get'=>'commerce.read','vp3.commerce.orders.list'=>'commerce.read','vp3.commerce.order.get'=>'commerce.read','vp3.commerce.checkout.handoff'=>'commerce.order','vp3.commerce.fulfillment.update'=>'commerce.fulfill'];
}

function homeserver_commerce_agent_v1000_operation_fields(): array
{
    return ['vp3.commerce.agent.status'=>[],'vp3.commerce.catalog.search'=>['query','limit','public_only'],'vp3.commerce.product.get'=>['product_id'],'vp3.commerce.orders.list'=>['limit','payment_status','order_status'],'vp3.commerce.order.get'=>['order_id'],'vp3.commerce.checkout.handoff'=>['product_id'],'vp3.commerce.fulfillment.update'=>['order_id','status','idempotency_key']];
}

function homeserver_commerce_agent_v1000_owned_product(PDO $pdo,int $userId,string $opaqueId): ?array
{
    if(!ctype_digit($opaqueId)||strlen($opaqueId)>20)return null;$id=(int)$opaqueId;$stmt=$pdo->prepare('SELECT p.*,b.binding_type,b.binding_id FROM agent_commerce_products_v800 p LEFT JOIN agent_commerce_product_bindings_v800 b ON b.product_id=p.id WHERE p.id=? AND (p.owner_user_id=? OR p.workspace_owner_user_id=?) LIMIT 1');$stmt->execute([$id,$userId,$userId]);return $stmt->fetch()?:null;
}
function homeserver_commerce_agent_v1000_owned_order(PDO $pdo,int $userId,string $opaqueId): ?array
{
    if(!ctype_digit($opaqueId)||strlen($opaqueId)>20)return null;$id=(int)$opaqueId;$stmt=$pdo->prepare('SELECT * FROM agent_commerce_orders_v800 WHERE id=? AND (owner_user_id=? OR workspace_owner_user_id=?) LIMIT 1');$stmt->execute([$id,$userId,$userId]);return $stmt->fetch()?:null;
}
function homeserver_commerce_agent_v1000_terms_digest(array $product): string
{
    return hash('sha256',(string)json_encode(agent_commerce_product_terms_v800($product),JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE));
}
function homeserver_commerce_agent_v1000_safe_product(PDO $pdo,int $userId,array $product): array
{
    $meta=profile_commerce_metadata_v900($product);$visibility=profile_commerce_visibility_v900($product);$profile=profile_for_user($pdo,$userId,false);$username=profile_username_normalize((string)($profile['username']??''));$isPersonal=(int)($product['owner_user_id']??0)===$userId;$public=$isPersonal&&!empty($product['is_active'])&&$visibility==='public'&&$username!==''&&!empty($profile['is_public']);$url=$public?profile_commerce_product_url_v900($username,$product):'';$checkout=$public?profile_commerce_checkout_url_v900($username,$product):'';
    return ['product_id'=>(string)$product['id'],'title'=>(string)$product['title'],'description'=>(string)$product['description'],'product_type'=>(string)$product['product_type'],'fulfillment_type'=>(string)$product['fulfillment_type'],'payment_mode'=>(string)$product['payment_mode'],'price_minor'=>(int)$product['price_cents'],'deposit_minor'=>(int)$product['deposit_cents'],'currency'=>(string)$product['currency'],'active'=>!empty($product['is_active']),'profile_visibility'=>$visibility,'binding_type'=>(string)($product['binding_type']??''),'terms_digest'=>homeserver_commerce_agent_v1000_terms_digest($product),'public_checkout_available'=>$public,'product_url'=>$url,'checkout_url'=>$checkout,'featured'=>!empty($meta['profile_featured'])];
}
function homeserver_commerce_agent_v1000_safe_order(PDO $pdo,array $order): array
{
    $items=[];foreach(agent_commerce_order_items_v800($pdo,(int)$order['id']) as $item)$items[]=['order_item_id'=>(string)$item['id'],'product_id'=>(string)$item['product_id'],'title'=>(string)$item['title_snapshot'],'product_type'=>(string)$item['product_type_snapshot'],'fulfillment_type'=>(string)$item['fulfillment_type'],'quantity'=>(int)$item['quantity'],'unit_price_minor'=>(int)$item['unit_price_cents'],'total_minor'=>(int)$item['total_cents'],'fulfillment_status'=>(string)$item['fulfillment_status']];
    return ['order_id'=>(string)$order['id'],'order_number'=>(string)$order['order_number'],'payment_status'=>(string)$order['payment_status'],'order_status'=>(string)$order['order_status'],'payment_mode'=>(string)$order['payment_mode'],'currency'=>(string)$order['currency'],'total_minor'=>(int)$order['total_cents'],'paid_minor'=>(int)$order['amount_paid_cents'],'refunded_minor'=>(int)$order['amount_refunded_cents'],'fulfillment_type'=>(string)$order['fulfillment_type'],'payer_email'=>(string)$order['payer_email'],'profile_commerce'=>profile_commerce_order_is_profile_v900($order),'created_at'=>(string)$order['created_at'],'updated_at'=>(string)$order['updated_at'],'items'=>$items];
}

function homeserver_commerce_agent_v1000_key(array $args): string
{
    $key=$args['idempotency_key']??null;
    if(!is_string($key)||trim($key)===''||strlen(trim($key))>160){
        throw new InvalidArgumentException('A stable idempotency key is required.');
    }
    return trim($key);
}

function homeserver_commerce_agent_v1000_fulfill(PDO $pdo,int $userId,array $args,string $rawToken): array
{
    $key=homeserver_commerce_agent_v1000_key($args);
    $status=is_string($args['status']??null)?strtolower(trim($args['status'])):'';
    if(!in_array($status,['processing','fulfilled'],true)){
        throw new InvalidArgumentException('Fulfillment status must be processing or fulfilled.');
    }
    $orderId=is_string($args['order_id']??null)?trim($args['order_id']):'';
    if(!ctype_digit($orderId)||(string)(int)$orderId!==ltrim($orderId,'0')){
        throw new InvalidArgumentException('A valid order ID is required.');
    }
    // A fresh approval has a new key. Serialize it against any other
    // fulfillment of this order in addition to the API's v1 key lock.
    $name='vp3-order:'.substr(hash('sha256',$userId.'|'.(int)$orderId),0,48);
    $lock=$pdo->prepare('SELECT GET_LOCK(?,5)');
    $lock->execute([$name]);
    if((int)$lock->fetchColumn()!==1)throw new RuntimeException('Order update in progress. Check the order.');
    try{
        $authorized=static fn()=>homeserver_commerce_agent_v1000_authenticate($rawToken)===$userId;
        if(!$authorized())throw new RuntimeException('Agent Commerce access changed.');
        $owned=homeserver_commerce_agent_v1000_owned_order($pdo,$userId,$orderId);
        if(!$owned||!profile_commerce_order_is_profile_v900($owned)||(int)$owned['owner_user_id']!==$userId){
            throw new RuntimeException('Eligible Profile Commerce order was not found.');
        }
        return homeserver_intent_r7_run($pdo,$userId,'commerce','vp3.commerce.fulfillment.update',$key,$args,false,
            static function() use ($pdo,$userId,$owned,$status): array {
                $current=$owned['order_status'];
                if($current===$status||$current==='fulfilled'){
                    throw new RuntimeException('Order already at this or a later fulfillment stage. Review the order.');
                }
                $updated=profile_commerce_set_fulfillment_v900($pdo,$userId,(int)$owned['id'],$status);
                return ['order'=>homeserver_commerce_agent_v1000_safe_order($pdo,$updated)];
            },$authorized);
    }finally{
        $pdo->prepare('SELECT RELEASE_LOCK(?)')->execute([$name]);
    }
}

function homeserver_commerce_agent_v1000_dispatch(int $userId,string $operation,array $args,string $rawToken=''): array
{
    $pdo=db();if(!$pdo||!agent_commerce_schema_ready_v800($pdo))throw new RuntimeException('Commerce is unavailable.');$operation=trim($operation);$permissions=homeserver_commerce_agent_v1000_permissions();if(!isset($permissions[$operation]))throw new RuntimeException('Agent Commerce operation is not allowlisted.');$allowed=homeserver_commerce_agent_v1000_operation_fields()[$operation]??[];$unknown=array_diff(array_keys($args),$allowed);if($unknown)throw new InvalidArgumentException('Unsupported Agent Commerce field: '.array_values($unknown)[0]);
    if($operation==='vp3.commerce.agent.status')return ['operations'=>array_keys($permissions),'permissions'=>$permissions,'canonical_owner'=>'vp3-cloud'];
    if($operation==='vp3.commerce.catalog.search'){$query=mb_strtolower(mb_strimwidth(trim((string)($args['query']??'')),0,240,''));$limit=max(1,min(100,(int)($args['limit']??40)));$publicOnly=!empty($args['public_only']);$items=[];foreach(agent_commerce_products_for_owner_v800($pdo,$userId,300) as $row){$safe=homeserver_commerce_agent_v1000_safe_product($pdo,$userId,$row);if($publicOnly&&!$safe['public_checkout_available'])continue;if($query!==''&&!str_contains(mb_strtolower($safe['title'].' '.$safe['description'].' '.$safe['product_type'].' '.$safe['fulfillment_type']),$query))continue;$items[]=$safe;if(count($items)>=$limit)break;}return ['items'=>$items,'count'=>count($items)];}
    if($operation==='vp3.commerce.product.get'){$product=homeserver_commerce_agent_v1000_owned_product($pdo,$userId,trim((string)($args['product_id']??'')));if(!$product)throw new RuntimeException('Commerce product was not found.');return ['product'=>homeserver_commerce_agent_v1000_safe_product($pdo,$userId,$product)];}
    if($operation==='vp3.commerce.orders.list'){$limit=max(1,min(100,(int)($args['limit']??40)));$payment=trim((string)($args['payment_status']??''));$status=trim((string)($args['order_status']??''));$items=[];foreach(agent_commerce_orders_for_owner_v800($pdo,$userId,300) as $row){if($payment!==''&&(string)$row['payment_status']!==$payment)continue;if($status!==''&&(string)$row['order_status']!==$status)continue;$items[]=homeserver_commerce_agent_v1000_safe_order($pdo,$row);if(count($items)>=$limit)break;}return ['items'=>$items,'count'=>count($items)];}
    if($operation==='vp3.commerce.order.get'){$order=homeserver_commerce_agent_v1000_owned_order($pdo,$userId,trim((string)($args['order_id']??'')));if(!$order)throw new RuntimeException('Commerce order was not found.');return ['order'=>homeserver_commerce_agent_v1000_safe_order($pdo,$order)];}
    if($operation==='vp3.commerce.checkout.handoff'){$product=homeserver_commerce_agent_v1000_owned_product($pdo,$userId,trim((string)($args['product_id']??'')));if(!$product)throw new RuntimeException('Commerce product was not found.');$safe=homeserver_commerce_agent_v1000_safe_product($pdo,$userId,$product);if(empty($safe['public_checkout_available']))throw new RuntimeException('This product is not available for public Profile Commerce checkout.');return ['product_id'=>$safe['product_id'],'product_url'=>$safe['product_url'],'checkout_url'=>$safe['checkout_url'],'terms_digest'=>$safe['terms_digest'],'requires_buyer_acceptance'=>true,'creates_order'=>false,'moves_money'=>false];}
    if($operation==='vp3.commerce.fulfillment.update'){
        return homeserver_commerce_agent_v1000_fulfill($pdo,$userId,$args,$rawToken);
    }
    throw new RuntimeException('Unsupported Agent Commerce operation.');
}

function homeserver_commerce_agent_v1000_execute(int $userId,string $operation,array $args,string $rawToken=''): array
{
    $result=homeserver_commerce_agent_v1000_dispatch($userId,$operation,$args,$rawToken);return ['contract'=>VP3_COMMERCE_AGENT_CONTRACT,'contract_sha256'=>VP3_COMMERCE_AGENT_SHA256,...$result];
}
