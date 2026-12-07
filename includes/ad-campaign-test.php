<?php
declare(strict_types=1);

/** Private campaign rehearsals have no row in the advertising or affiliate ledgers. */
function ad_test_install(PDO $db): void
{
    $index=$db->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql'?', INDEX by_owner(owner,campaign,created_at)':'';
    $db->exec("CREATE TABLE IF NOT EXISTS vp3_ad_tests (
        id CHAR(32) PRIMARY KEY, owner BIGINT NOT NULL, campaign CHAR(32) NOT NULL, revision INT NOT NULL,
        store VARCHAR(32) NOT NULL, item VARCHAR(100) NOT NULL, snapshot TEXT NOT NULL,
        created_at BIGINT NOT NULL, considered BIGINT NOT NULL DEFAULT 0, clicked BIGINT NOT NULL DEFAULT 0,
        chat_id BIGINT NOT NULL, agent_id BIGINT NOT NULL, message_id BIGINT NOT NULL DEFAULT 0, creative BIGINT NOT NULL DEFAULT 0,
        paid BIGINT NOT NULL DEFAULT 0, order_ref VARCHAR(100) NOT NULL DEFAULT '', gross BIGINT NOT NULL DEFAULT 0,
        returned BIGINT NOT NULL DEFAULT 0, refunded BIGINT NOT NULL DEFAULT 0 $index)");
}

function ad_test_campaign(PDO $db,int $owner,string $key,bool $lock=false): array
{
    if(!preg_match('/^ad-([0-9a-f]{32})-([1-9][0-9]*)$/D',$key,$m))throw new DomainException('Choose a saved campaign.',404);
    $row=ad_row($db,'SELECT * FROM vp3_ad_campaigns_v1 WHERE owner_user_id=? AND id=? AND revision=?'.($lock?ad_lock($db):''),[$owner,$m[1],$m[2]]);
    if(!$row||ad_row($db,'SELECT campaign FROM vp3_ad_holds WHERE campaign=?',[$m[1]]))throw new DomainException('The campaign changed or is unavailable. Reopen it in Advertising.',409);
    return $row;
}

function ad_test_begin(PDO $db,int $owner,array $campaign,array $match,string $request,int $chat,int $agent,?array $portrait=null,?array $evidence=null): array
{
    if(!preg_match('/^[0-9a-f]{32}$/D',$request)||($match['analysis']??'')!=='complete')throw new InvalidArgumentException('Analyze the product photo first.');
    $key=vp3_ad_key($campaign);$id=substr(hash('sha256',$owner.'|'.$chat.'|'.$agent.'|'.$key.'|'.$request),0,32);
    return ad_tx($db,static function()use($db,$owner,$key,$id,$match,$chat,$agent,$portrait,$evidence){
        $campaign=ad_test_campaign($db,$owner,$key,true);
        if($prior=ad_row($db,'SELECT * FROM vp3_ad_tests WHERE id=? AND owner=?',[$id,$owner]))return $prior;
        $brief=json_decode($campaign['brief'],true,16,JSON_THROW_ON_ERROR);
        $won=($match['winner']??null)===$key;
        $snapshot=['brand'=>$brief['brand'],'product'=>$brief['product'],'destination'=>$brief['affiliate_url'],
            'winner'=>$match['winner']??null,'eligible'=>$match['eligible']??[],'description'=>$match['description'],
            'keywords'=>$match['advertising_keywords'],'reason'=>$match['reason'],'won'=>$won,'product_id'=>(int)$campaign['product_id']];
        if($evidence)$snapshot['photo_evidence']=$evidence;
        $pref=vp3_ad_likeness($db,$owner,true);
        if($portrait&&isset($portrait['kind'],$portrait['id'],$portrait['revision'])&&vp3_ad_likeness_matches($pref,$portrait)){
            $snapshot['likeness']=$pref;
        }
        $store=$won&&($brief['affiliate_mode']??'')==='vp3'?(string)$brief['store']:'';
        ad_query($db,'INSERT INTO vp3_ad_tests(id,owner,campaign,revision,store,item,snapshot,created_at,chat_id,agent_id) VALUES(?,?,?,?,?,?,?,?,?,?)',
            [$id,$owner,$campaign['id'],$campaign['revision'],$store,(string)($brief['store_item']??''),json_encode($snapshot,JSON_THROW_ON_ERROR),time(),$chat,$agent]);
        return ad_row($db,'SELECT * FROM vp3_ad_tests WHERE id=?',[$id]);
    });
}

function ad_test_consider(PDO $db,int $owner,string $id): void
{
    ad_tx($db,static function()use($db,$id,$owner){
        $r=ad_row($db,'SELECT * FROM vp3_ad_tests WHERE id=? AND owner=?'.ad_lock($db),[$id,$owner]);
        if(!$r||!$r['message_id']||!json_decode($r['snapshot'],true)['won'])throw new DomainException('Test offer unavailable.',404);
        if(!$r['considered'])ad_query($db,'UPDATE vp3_ad_tests SET considered=? WHERE id=?',[time(),$id]);
    });
}

function ad_test_checkout(PDO $db,int $owner,string $id): string
{
    return ad_tx($db,static function()use($db,$owner,$id){
        $r=ad_row($db,'SELECT * FROM vp3_ad_tests WHERE id=? AND owner=?'.ad_lock($db),[$id,$owner]);
        if(!$r||!$r['considered'])throw new DomainException('Save the test offer to Considering first.');
        ad_test_campaign($db,$owner,'ad-'.$r['campaign'].'-'.$r['revision'],true);
        $s=ad_row($db,"SELECT host,secret FROM vp3_aff_stores WHERE id=? AND brand=? AND platform='woocommerce' AND active=1",[$r['store'],$owner]);
        if(!$s||!ctype_digit($r['item']))throw new DomainException('Connect a WooCommerce staging store to test checkout.');
        $expires=time()+900;
        $signature=hash_hmac('sha256',implode('|',['vp3-test',$id,$r['item'],$expires]),agent_commerce_decrypt_v800($s['secret']));
        if(!$r['clicked'])ad_query($db,'UPDATE vp3_ad_tests SET clicked=? WHERE id=?',[time(),$id]);
        return 'https://'.$s['host'].'/wp-admin/admin.php?'.http_build_query(['page'=>'vp3-affiliate','vp3_test'=>$id,'product'=>$r['item'],'expires'=>$expires,'sig'=>$signature]);
    });
}

/** Invoked only after the WooCommerce store signature is verified. */
function ad_test_report(PDO $db,array $connection,array $report): void
{
    if($connection['platform']!=='woocommerce'||($report['currency']??'')!=='USD')throw new DomainException('Invalid test connection or currency.');
    $order=aff_id($report['order']??null);$gross=aff_minor($report['gross']??null);$returned=aff_minor($report['returned']??null);
    if(!$gross||$returned>$gross)throw new InvalidArgumentException('Invalid test order amounts.');
    ad_tx($db,static function()use($db,$connection,$report,$order,$gross,$returned){
        $r=ad_row($db,'SELECT * FROM vp3_ad_tests WHERE id=? AND store=? AND owner=?'.ad_lock($db),
            [(string)($report['test']??''),$connection['id'],$connection['brand']]);
        if(!$r||!$r['clicked']||$r['item']!==aff_id($report['item']??null))throw new DomainException('No matching test checkout.');
        if($r['paid']&&($r['order_ref']!==$order||(int)$r['gross']!==$gross))throw new DomainException('Conflicting test order.');
        if($r['paid']&&(int)$r['returned']>=$returned)return;
        ad_query($db,'UPDATE vp3_ad_tests SET paid=?,order_ref=?,gross=?,returned=?,refunded=? WHERE id=?',
            [$r['paid']?:time(),$order,$gross,$returned,$returned?time():0,$r['id']]);
    });
}

function ad_test_offers(PDO $db,int $owner,bool $considering): array
{
    $predicate=$considering?'considered>0 AND paid=0':'paid>0';
    $rows=ad_query($db,"SELECT * FROM vp3_ad_tests WHERE owner=? AND $predicate ORDER BY created_at DESC",[$owner]);
    $offers=[];
    foreach($rows as $r){
        $s=json_decode($r['snapshot'],true);
        $offers[]=['product'=>$s['product'],'brand'=>$s['brand'],'attachment'=>'','paid'=>true,'private_test'=>true,
            'refunded'=>$r['paid']&&(int)$r['gross']===(int)$r['returned'],'shop_url'=>url('/ad-campaign-test.php?t='.$r['id']),'promo_url'=>null];
    }
    return $offers;
}
