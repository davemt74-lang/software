<?php
declare(strict_types=1);
require __DIR__.'/includes/bootstrap.php';
require_once __DIR__.'/includes/affiliate-reporting.php';
header('Cache-Control: no-store');
if($_SERVER['REQUEST_METHOD']!=='POST'){http_response_code(405);exit;}
$raw=file_get_contents('php://input',false,null,0,2097153);
if($raw===false||strlen($raw)>2097152){http_response_code(413);exit;}
$db=db();
try{
    $result=ad_tx($db,static function()use($db,$raw){
    $store=ad_row($db,'SELECT * FROM vp3_aff_stores WHERE id=? AND active=1'.ad_lock($db),[(string)($_GET['store']??'')]);
    if(!$store)throw new UnexpectedValueException('Unknown store.');
    if($store['platform']==='shopify_app'){
        require_once __DIR__.'/includes/affiliate-shopify-install.php';
        $key=(string)getenv('VP3_SHOPIFY_CLIENT_SECRET');
        if(!$key||!$store['secret']||!hash_equals(aff_shopify_capability($store['id'],$store['secret'],$key),(string)($_GET['installation']??'')))throw new UnexpectedValueException('Invalid installation.');
    }else $key=agent_commerce_decrypt_v800($store['secret']);
    return aff_receive($db,$store,['shopify_hmac'=>$_SERVER['HTTP_X_SHOPIFY_HMAC_SHA256']??'','shop'=>$_SERVER['HTTP_X_SHOPIFY_SHOP_DOMAIN']??'',
        'topic'=>$_SERVER['HTTP_X_SHOPIFY_TOPIC']??'','timestamp'=>$_SERVER['HTTP_X_VP3_TIMESTAMP']??'',
        'signature'=>$_SERVER['HTTP_X_VP3_SIGNATURE']??''],$raw,$key);
    });
    if(in_array($result,['missing_click','unmatched_click'],true)){
        http_response_code($result==='missing_click'?422:409);
    }else{
        if($result!==null)header('X-VP3-Test-Receipt: '.$result);
        http_response_code(204);
    }
}catch(UnexpectedValueException){http_response_code(401);}
catch(InvalidArgumentException|JsonException|TypeError){http_response_code(422);}
catch(DomainException){http_response_code(409);}
