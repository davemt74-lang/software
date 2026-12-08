<?php
declare(strict_types=1);
require dirname(__DIR__).'/includes/ad-topups.php';
if(!function_exists('url')){function url(string $s):string{return $s;}}
function site_config(string $key,string $default=''):string{return $key==='base_url'?'https://vp3.example':$default;}
$db??=new PDO('sqlite::memory:',null,null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
vp3_ad_install($db);
$secret='whsec_fixture';putenv('STRIPE_WEBHOOK_SECRET='.$secret);putenv('STRIPE_SECRET_KEY=sk_live_fixture');
function verifyFunds(bool $ok,string $msg):void{if(!$ok)throw new RuntimeException($msg);echo "PASS $msg\n";}
$id=ad_id();$params=null;$url='https://checkout.stripe.com/c/pay/mock';
$provider=static function($method,$path,$data=[],$key='')use(&$params,$id,$url){
    if($method==='POST'){
        verifyFunds($data['line_items'][0]['price_data']['unit_amount']===2500 && $key==='vp3-ad-deposit-'.$id,'stored amount and stable checkout idempotency key');
        $params=$data;
    }
    return ['id'=>'cs_fixture','status'=>'open','url'=>$url];
};
verifyFunds(ad_topup_checkout($db,7,$id,2500,$provider)===$url && ad_topup_checkout($db,7,$id,2500,$provider)===$url,'reopening pending checkout reuses its Stripe session');
$balance=fn()=>(int)ad_row($db,'SELECT balance FROM vp3_ad_wallets WHERE brand=7')['balance'];
$object=['metadata'=>$params['metadata'],'livemode'=>true,'payment_status'=>'paid','mode'=>'payment','id'=>'cs_fixture','payment_intent'=>'pi_fixture','currency'=>'usd','amount_total'=>2500,'client_reference_id'=>$id];
$send=static function($type,$obj)use($db,$secret){
    $event=['type'=>$type,'livemode'=>$obj['livemode'],'data'=>['object'=>$obj]];$body=json_encode($event);
    $now=time();$sig='t='.$now.',v1='.hash_hmac('sha256',$now.'.'.$body,$secret);
    if(!billing_stripe_verify_webhook($body,$sig))throw new RuntimeException('Signature failed');
    ad_topup_event($db,$event);
};
$send('checkout.session.completed',array_replace($object,['payment_status'=>'unpaid']));
verifyFunds($balance()===0,'unpaid checkout and browser return cannot credit funds');
foreach([['amount_total'=>5000],['currency'=>'eur'],['livemode'=>false],['id'=>'cs_other'],['metadata'=>array_replace($params['metadata'],['vp3_brand'=>'8'])]] as $change){
    try{$send('checkout.session.completed',array_replace($object,$change));throw new RuntimeException('Mismatch accepted');}catch(DomainException){}
}
$send('checkout.session.completed',$object);$send('checkout.session.async_payment_succeeded',$object);
verifyFunds($balance()===2500 && count(ad_funds_history($db,7))===1,'two confirmations credit one deposit and restore spend eligibility');
$refund=array_replace($object,['id'=>'ch_test','amount'=>2500,'amount_refunded'=>200]);
$send('charge.refunded',$refund);$send('charge.refunded',$refund);
verifyFunds($balance()===2300 && count(ad_funds_history($db,7))===2,'partial refund and replay debit once');
$send('charge.refunded',array_replace($refund,['amount_refunded'=>2500]));
verifyFunds($balance()===0,'full refund returns the remaining funds');
$test=ad_id();ad_query($db,'INSERT INTO vp3_ad_deposits(id,brand,amount,live,created_at) VALUES(?,7,2500,0,?)',[$test,time()]);
$send('checkout.session.completed',array_replace($object,['id'=>'cs_test_fixture','payment_intent'=>'pi_test_fixture','client_reference_id'=>$test,'livemode'=>false,'metadata'=>array_replace($params['metadata'],['vp3_deposit'=>$test])]));
verifyFunds($balance()===0 && count(ad_funds_history($db,7))===3,'Stripe test payments never fund live campaigns');
