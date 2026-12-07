<?php
declare(strict_types=1);
require __DIR__.'/includes/bootstrap.php';
require_once __DIR__.'/includes/advertising-campaigns-v1.php';
header('Cache-Control: private, no-store');
header('Referrer-Policy: no-referrer');
$id=(string)($_GET['c']??'');$db=db();
if(!preg_match('/^[a-f0-9]{32}$/D',$id)||!$db||!table_exists('vp3_aff_clicks')){http_response_code(404);exit;}
function aff_public_campaign(PDO $db,string $id): array {
    $row=ad_row($db,'SELECT id,revision FROM vp3_ad_campaigns_v1 WHERE id=?',[$id]);
    $live=$row?vp3_ad_live($db,vp3_ad_key($row),false,$db->inTransaction()):null;
    if(($live['affiliate_mode']??'')!=='vp3')throw new DomainException('Offer unavailable.');
    return $live;
}
try{
    $c=aff_public_campaign($db,$id);
    if($_SERVER['REQUEST_METHOD']==='POST'){
        if(!verify_csrf()){http_response_code(403);exit;}
        $viewer=(int)(current_user()['id']??0);
        $key=$viewer.'-'.$id.'-'.$c['revision'];
        $prior=$_SESSION['vp3_public_affiliate']??[];
        $token=ad_tx($db,static function()use($db,$viewer,$id,$prior,$key){
            $campaign=aff_public_campaign($db,$id);
            if(($prior['key']??'')===$key&&($prior['until']??0)>time())return $prior['token'];
            $link=ad_record_delivery($db,$campaign,['generation_id'=>'link-'.ad_id(),'owner_user_id'=>$viewer],[],false,true);
            return $link['id'];
        });
        $to=ad_visit($db,$viewer,$token,true);
        $_SESSION['vp3_public_affiliate']=['key'=>$key,'until'=>time()+86400,'token'=>$token];
        $_SESSION['vp3_ad_checkout_click']=$token;
        header('Location: '.$to,true,303);exit;
    }
}catch(DomainException $e){http_response_code(404);exit('Offer unavailable.');}
?><!doctype html><html lang="en"><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title><?=e($c['product'])?></title><link rel="stylesheet" href="<?=e(url('/advertising.css'))?>"><main><p><?=e($c['brand'])?> · VP3 affiliate offer</p><h1><?=e($c['product'])?></h1><p><?=e($c['description'])?></p><form method="post"><?=csrf_field()?><button>Shop now</button></form></main></html>
