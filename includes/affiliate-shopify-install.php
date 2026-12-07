<?php
declare(strict_types=1);

function aff_shop_domain(string $input): string
{
    $shop=strtolower(trim($input));
    if(!preg_match('/^[a-z0-9][a-z0-9-]{0,62}\.myshopify\.com$/D',$shop))throw new InvalidArgumentException('Enter your myshopify.com shop domain.');
    return $shop;
}

function aff_shopify_callback_valid(array $query,array $state,int $brand,string $key): bool
{
    $signature=$query['hmac']??'';unset($query['hmac']);
    foreach($query as $value)if(!is_string($value))return false;
    ksort($query,SORT_STRING);
    return $key!=='' && is_string($signature) && ($state['brand']??null)===$brand && ($state['until']??0)>=time()
        && ($query['shop']??'')===($state['shop']??null) && isset($state['nonce']) && hash_equals($state['nonce'],$query['state']??'')
        && hash_equals(hash_hmac('sha256',http_build_query($query,'','&',PHP_QUERY_RFC3986),$key),$signature);
}

function aff_shopify_capability(string $id,string $generation,string $secret): string
{
    return hash_hmac('sha256','vp3:shopify:subscription:'.$id.':'.$generation,$secret);
}

/** The short-lived token is used only during installation and never persisted. */
function aff_shopify_install(PDO $db,int $brand,string $shop,string $code,string $client,string $secret,string $origin, callable $http): void
{
    $shop=aff_shop_domain($shop);
    $token=$http('POST','https://'.$shop.'/admin/oauth/access_token',['Content-Type: application/json'],
        ['client_id'=>$client,'client_secret'=>$secret,'code'=>$code,'expiring'=>1])['json'];
    if(empty($token['access_token'])||empty($token['expires_in'])||!in_array('read_orders',explode(',',(string)($token['scope']??'')),true))throw new DomainException('Shopify did not grant expiring order access.');
    $api=static function(string $query,array $variables=[])use($http,$shop,$token){
        $r=$http('POST','https://'.$shop.'/admin/api/2026-10/graphql.json',['Content-Type: application/json','X-Shopify-Access-Token: '.$token['access_token']],['query'=>$query,'variables'=>(object)$variables])['json'];
        if(!empty($r['errors'])||!isset($r['data']))throw new DomainException('Shopify could not complete app setup.');
        return $r['data'];
    };
    $identity=$api('{shop{myshopifyDomain primaryDomain{host}}}')['shop']??[];
    $host=strtolower((string)($identity['primaryDomain']['host']??''));
    if(($identity['myshopifyDomain']??null)!==$shop||!filter_var($host,FILTER_VALIDATE_DOMAIN,FILTER_FLAG_HOSTNAME)||strlen($host)>190)throw new DomainException('Shopify did not verify the storefront.');
    [$id,$generation]=ad_tx($db,static function()use($db,$shop,$host,$client,$brand){
        $binding=ad_row($db,'SELECT store FROM vp3_aff_shop_bindings WHERE shop=?'.ad_lock($db),[$shop]);
        if($binding){
            $s=ad_row($db,'SELECT * FROM vp3_aff_stores WHERE id=?'.ad_lock($db),[$binding['store']]);
            if((int)$s['brand']!==$brand)throw new DomainException('That shop is already linked to another VP3 merchant.');
            $generation=$s['secret']?:bin2hex(random_bytes(32));
            ad_query($db,'UPDATE vp3_aff_stores SET host=?,secret=? WHERE id=?',[$host,$generation,$s['id']]);
            return [$s['id'],$generation];
        }
        $id=ad_id();$generation=bin2hex(random_bytes(32));
        ad_query($db,"INSERT INTO vp3_aff_stores VALUES(?,?,'shopify_app',?,?,?,?,0)",[$id,$brand,$host,$shop,$client,$generation]);
        ad_query($db,'INSERT INTO vp3_aff_shop_bindings(shop,store) VALUES(?,?)',[$shop,$id]);return [$id,$generation];
    });
    $callback=$origin.'?store='.$id.'&installation='.aff_shopify_capability($id,$generation,$secret);
    $existing=$api('query($uri:String!){webhookSubscriptions(first:10,uri:$uri){nodes{topic uri}}}',['uri'=>$callback]);
    $topics=array_column($existing['webhookSubscriptions']['nodes']??[],'topic');
    foreach(['ORDERS_PAID','ORDERS_UPDATED','APP_UNINSTALLED'] as $topic){
        if(in_array($topic,$topics,true))continue;
        $subscription=['uri'=>$callback,'format'=>'JSON'];
        if($topic!=='APP_UNINSTALLED')$subscription['includeFields']=['id','note_attributes','line_items','financial_status','currency','refunds','test'];
        $result=$api('mutation($topic:WebhookSubscriptionTopic!,$input:WebhookSubscriptionInput!){webhookSubscriptionCreate(topic:$topic,webhookSubscription:$input){webhookSubscription{id} userErrors{message}}}',
            ['topic'=>$topic,'input'=>$subscription])['webhookSubscriptionCreate']??[];
        if(empty($result['webhookSubscription']['id'])||!empty($result['userErrors']))throw new DomainException('Shopify could not subscribe to order events. Reconnect to retry.');
    }
    ad_tx($db,static function()use($db,$id,$brand,$generation){
        $store=ad_row($db,'SELECT secret FROM vp3_aff_stores WHERE id=? AND brand=?'.ad_lock($db),[$id,$brand]);
        if(!$store||!hash_equals($store['secret'],$generation))throw new DomainException('The connection changed during setup. Reconnect from Commerce.');
        ad_query($db,'UPDATE vp3_aff_stores SET active=1 WHERE id=?',[$id]);
    });
}
