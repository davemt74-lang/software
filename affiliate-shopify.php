<?php
declare(strict_types=1);
require __DIR__.'/includes/bootstrap.php';
require_once __DIR__.'/includes/affiliate-reporting.php';
require_once __DIR__.'/includes/affiliate-shopify-install.php';
require_once __DIR__.'/includes/participant-updates-v1.php';
require_permission('account.access');
header('Cache-Control: private, no-store');header('Referrer-Policy: no-referrer');
if(vp3_participant_scope_v1()!==null){http_response_code(403);exit;}
$brand=(int)current_user()['id'];$client=(string)getenv('VP3_SHOPIFY_CLIENT_ID');$secret=(string)getenv('VP3_SHOPIFY_CLIENT_SECRET');
try{
    if(!$client||!$secret)throw new DomainException('The shared Shopify app is not configured.');
    if($_SERVER['REQUEST_METHOD']==='POST'&&verify_csrf()){
        $shop=aff_shop_domain((string)($_POST['shop']??''));$nonce=bin2hex(random_bytes(32));
        $_SESSION['vp3_aff_shop_install']=['brand'=>$brand,'shop'=>$shop,'nonce'=>$nonce,'until'=>time()+600];
        redirect('https://'.$shop.'/admin/oauth/authorize?'.http_build_query(['client_id'=>$client,'scope'=>'read_orders','redirect_uri'=>agent_commerce_absolute_url_v800('/affiliate-shopify.php'),'state'=>$nonce]));
    }
    $state=$_SESSION['vp3_aff_shop_install']??[];
    if($_SERVER['REQUEST_METHOD']!=='GET'||!aff_shopify_callback_valid($_GET,$state,$brand,$secret)||empty($_GET['code'])){http_response_code(403);exit('Reopen Shopify from Commerce.');}
    unset($_SESSION['vp3_aff_shop_install']);
    aff_shopify_install(db(),$brand,$state['shop'],$_GET['code'],$client,$secret,agent_commerce_absolute_url_v800('/affiliate-report.php'),'agent_commerce_http_v800');
    redirect(url('/affiliate-stores.php'));
}catch(Throwable $e){http_response_code(422);echo e($e instanceof DomainException||$e instanceof InvalidArgumentException?$e->getMessage():'Shopify setup could not finish. Reconnect from Commerce.');}
