<?php
declare(strict_types=1);

session_start();
define('STONEFELLOW_ROOT',sys_get_temp_dir().'/vp3-return-promotions-'.bin2hex(random_bytes(8)));
define('VP3_PROFILE_VISITOR_REPLIES_HELPERS_ONLY',true);
require __DIR__.'/fixtures/profile-promotion-capture-v1.php';
require __DIR__.'/fixtures/profile-visitor-replies-v1.php';
require_once dirname(__DIR__).'/includes/profile-analytics-period-v1.php';

// Real native conversation, verified email return, signed promotion, checkout
// and historical proof. Mail/payment transports are only local fixture spies.
$checks=0;
function vrp_check(bool $ok,string $label):void
{if(!$ok)throw new RuntimeException($label);++$GLOBALS['checks'];echo 'PASS '.$label.PHP_EOL;}
function vrp_reject(callable $work,string $label):void
{try{$result=$work();}catch(VP3ProfileAgentPublicException|VP3ProfileVisitorRepliesException|VP3ProfileCheckoutException){vrp_check(true,$label);return;}vrp_check($result===null||$result===false,$label);}
function vrp_query(string $key,int $cid):array
{parse_str((string)parse_url((string)profile_product_promotion_click_url_v1(['key'=>$key],'profile_agent',$cid),PHP_URL_QUERY),$query);return $query;}
function vrp_order_valid(int $id):bool
{
    $pdo=db();$pdo->beginTransaction();
    try{
        $order=agent_commerce_order_v800($pdo,$id);$q=$pdo->prepare('SELECT * FROM agent_commerce_order_items_v800 WHERE order_id=?');$q->execute([$id]);$items=$q->fetchAll(PDO::FETCH_ASSOC);
        $products=[];foreach($pdo->query('SELECT * FROM agent_commerce_products_v800')->fetchAll(PDO::FETCH_ASSOC) as $product)$products[(int)$product['id']]=$product;
        return vp3_profile_analytics_order_v1($pdo,$order,$items,$products,vp3_profile_analytics_native_history_v1($pdo,1));
    }finally{if($pdo->inTransaction())$pdo->rollBack();}
}

$f=pcap_fixture_init_v1('vr_reset');$pdo=db();$case=vr_new(0);$cid=$case['cid'];$key=$f['publication_id'];$profile=profile_by_username($pdo,'fixture-owner');
$binding=$pdo->query("SELECT context_json FROM profile_agent_messages WHERE conversation_id=$cid AND sender_type='system'")->fetchColumn();
$original=vr_resume($case);$record=profile_product_promotion_key_record_v1($pdo,$key);$oldQuery=vrp_query($key,$cid);
$oldClick=vp3_profile_promotion_accept_click_v1($pdo,$record,$key,$oldQuery);
vrp_check($oldClick!==null,'original browser accepts its own signed promotion');
profile_product_promotion_click_remember_v1($oldClick['click_id'],1,$f['product'],$cid);
$oldReview=vp3_profile_checkout_prepare_pa5($pdo,$profile,$original,$cid,['request_id'=>str_repeat('1',32),'product_slug'=>'field-guide','quantity'=>1,'connection_id'=>$f['seller'],'payer_email'=>'buyer@example.test']);
$oldReviewId=$oldReview['review']['review_id'];
vr_subscribe($case,'email');vp3_profile_visitor_replies_maintenance_v1($pdo,20,'vr_mail');
$fresh=vr_context(0,'c');vp3_profile_visitor_replies_redeem_v1($pdo,$fresh,vr_token($GLOBALS['vrMail'][0]['body']));
$before=pcap_fixture_observed_v1();$cookies=$_COOKIE;
$returned=profile_promotion_capture_native_context_v1($pdo,$profile,current_user(),$cid);
vrp_check(isset($returned['visitor_return_grant'])&&$returned['session_id']===$original['session_id']&&$returned['conversation_authority']['credential_hash']!==$original['conversation_authority']['credential_hash'],
    'verified returned browser captures the exact original conversation with its own current credential');
vrp_check($before===pcap_fixture_observed_v1()&&$_COOKIE===$cookies,'return capture is read-only and never rewrites browser cookies');
vrp_check(profile_product_promotion_click_claim_v1($key,$oldQuery)===null&&profile_product_promotion_attribution_click_v1(1,$f['product'],null,$cid)===null,
    'return verification does not transfer the original browser signed link or remembered attribution');
vrp_reject(fn()=>vp3_profile_checkout_confirm_pa5($pdo,$profile,$returned,$cid,['review_id'=>$oldReviewId,'terms_accepted'=>true]),
    'returned browser cannot confirm an old private checkout or acquire its charge claim');
vrp_check($GLOBALS['pa5ProviderRequests']===[],'rejected old checkout performs no payment transport work');

$query=vrp_query($key,$cid);$accepted=vp3_profile_promotion_accept_click_v1($pdo,$record,$key,$query);
vrp_check($accepted!==null&&$accepted['click_id']!==$oldClick['click_id'],'returned browser may explicitly accept a new independently signed promotion');
$click=pcap_fixture_click_v1($accepted['click_id']);$proof=json_decode($click['native_context_json_v1'],true,16,JSON_THROW_ON_ERROR);
vrp_check($proof['credential_hash']===$returned['conversation_authority']['credential_hash']&&$proof['public_conversation_id']===$cid
    &&$proof['visitor_return']['grant_id']===$returned['visitor_return_grant']['grant_id'],'new promotion freezes the exact returned-browser grant and conversation');
$evidence=profile_promotion_public_click_evidence_v1($pdo,1,$key,$accepted['click_id']);
vrp_check($evidence['availability']==='ready'&&$evidence['public_conversation_id']===$cid,'authorized historical promotion report recognizes the newly admitted returned browser');
vrp_check(vp3_profile_promotion_accept_click_v1($pdo,$record,$key,$query)===$accepted&&pcap_fixture_click_v1($accepted['click_id'])===$click,
    'retry retains the original click time and return admission marker');
profile_product_promotion_click_remember_v1($accepted['click_id'],1,$f['product'],$cid);
$newReview=vp3_profile_checkout_prepare_pa5($pdo,$profile,$returned,$cid,['request_id'=>str_repeat('2',32),'product_slug'=>'field-guide','quantity'=>1,'connection_id'=>$f['seller'],'payer_email'=>'new-buyer@example.test']);
$reviewId=$newReview['review']['review_id'];$review=vp3_profile_checkout_review_row_pa5($pdo,$returned,$cid,$reviewId);
$secret=vp3_profile_checkout_secret_pa5($review);
vrp_check($review['credential_hash']===$proof['credential_hash']&&$secret['visitor_return']['grant_id']===$proof['visitor_return']['grant_id']
    &&$secret['product_promotion_click_v1']===$accepted['click_id'],'new checkout freezes only the returned browser new promotion and private authority');
vrp_check(!str_contains(json_encode($newReview,JSON_THROW_ON_ERROR),'visitor_return')&&!str_contains(json_encode($newReview,JSON_THROW_ON_ERROR),'grant_id'),
    'private return authority remains encrypted and absent from the public purchase card');
vp3_profile_checkout_confirm_pa5($pdo,$profile,$returned,$cid,['review_id'=>$reviewId,'terms_accepted'=>true]);
$review=vp3_profile_checkout_review_row_pa5($pdo,$returned,$cid,$reviewId);$orderId=(int)$review['order_id'];
vrp_check($orderId>0&&count($GLOBALS['pa5ProviderRequests'])===1&&vrp_order_valid($orderId),
    'explicit new checkout has exact saved grant proof in owner commerce analytics with only injected transport');
vrp_check($pdo->query("SELECT context_json FROM profile_agent_messages WHERE conversation_id=$cid AND sender_type='system'")->fetchColumn()===$binding,
    'promotion and checkout admission never replace the hidden original conversation binding');
$other=vr_context(0,'d');vrp_reject(fn()=>profile_promotion_capture_native_context_v1($pdo,$profile,current_user(),$cid),'unverified browser cannot capture the returned conversation');
$original=vr_resume($case);vrp_reject(fn()=>vp3_profile_checkout_review_row_pa5($pdo,$original,$cid,$reviewId),'original browser cannot take the returned browser new private checkout');
$returned=vr_resume($case,'c');

$publication=profile_promotion_attribution_publication_v1($pdo,1,$key);
foreach(['credential_hash'=>str_repeat('0',64),'public_conversation_id'=>$cid+1,'profile_session_id'=>$returned['session_id']+1] as $field=>$value){
    $bad=$click;$bad['native_context_json_v1']=json_encode(array_replace($proof,[$field=>$value]),JSON_THROW_ON_ERROR);
    vrp_check(vp3_profile_promotion_native_click_proof_v1($pdo,$bad,$publication)===null,'saved return proof rejects transplanted '.$field);
}
$bad=$click;$altered=$proof;$altered['visitor_return']['admitted_at_ms']+=2000;$bad['native_context_json_v1']=json_encode($altered,JSON_THROW_ON_ERROR);
vrp_check(vp3_profile_promotion_native_click_proof_v1($pdo,$bad,$publication)===null,'a marker from another source second cannot certify a promotion click');
$revoked=max($proof['visitor_return']['admitted_at_ms'],$secret['visitor_return']['admitted_at_ms'])+1;
$pdo->prepare('UPDATE profile_visitor_reply_grants_v1 SET revoked_at_ms=? WHERE id=?')->execute([$revoked,$proof['visitor_return']['grant_id']]);
vrp_check(profile_promotion_public_click_evidence_v1($pdo,1,$key,$accepted['click_id'])===$evidence&&vrp_order_valid($orderId),
    'later return revocation preserves accepted promotion and checkout history');
vrp_reject(fn()=>profile_promotion_capture_native_context_v1($pdo,$profile,current_user(),$cid),'revoked grant cannot authorize a new promotion capture');
vrp_reject(fn()=>vp3_profile_checkout_confirm_pa5($pdo,$profile,$returned,$cid,['review_id'=>$reviewId,'terms_accepted'=>true]),
    'historical checkout proof never grants live charge recovery after return revocation');
$pdo->prepare('UPDATE profile_visitor_reply_grants_v1 SET revoked_at_ms=? WHERE id=?')->execute([$proof['visitor_return']['admitted_at_ms'],$proof['visitor_return']['grant_id']]);
vrp_check(profile_promotion_public_click_evidence_v1($pdo,1,$key,$accepted['click_id'])['availability']==='unavailable','authority revoked at or before saved admission cannot establish historical promotion proof');
vrp_check(profile_promotion_public_click_evidence_v1($pdo,4,$key,$accepted['click_id'])['availability']==='unavailable','historical grant proof cannot bypass the original owner scope');

echo 'PROFILE_VISITOR_REPLIES_PROMOTIONS_V1=PASS ('.$checks.' checks; '.$pdo->getAttribute(PDO::ATTR_DRIVER_NAME).')'.PHP_EOL;
