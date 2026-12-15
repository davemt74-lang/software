<?php
declare(strict_types=1);
// All requests stop at an injected fixture. These are test values, never production quote data.
$source='https://www.adafruit.com/product/2011';
$lookup=['action'=>'prod_supplier','owner_id'=>1,'id'=>$id,'expected_revision'=>2,'key'=>'board','url'=>$source.'?ref=fixture'];
$baseOffer=['@type'=>'Offer','availability'=>'https://schema.org/InStock','price'=>'12.45','priceCurrency'=>'USD','inventoryLevel'=>['value'=>80]];
$mock=static function(array $offers){
    $product=['@type'=>'Product','name'=>'Reviewed product','sku'=>'TEST-1','offers'=>$offers];
    return '<html><script type="application/ld+json">'.json_encode(['@graph'=>[$product]]).'</script></html>';
};
$fetch=static function($url)use($pdo,$source,$mock,$baseOffer){
    hs_check(!$pdo->inTransaction(),'External reads do not hold account locks');
    hs_check($url===$source,'Only the canonical product URL is passed to the vendor');
    return ['content_type'=>'text/html; charset=utf-8','status'=>200,'body'=>$mock($baseOffer)];
};
$live=vp3_supplier_lookup_v3($pdo,$admin,$lookup,$fetch);
hs_check($live['source']===$source&&$live['offers'][0]['quote']['price']===1245&&$live['offers'][0]['quote']['stock']===80,'Structured USD amount and supplier inventory');
hs_check($live['offers'][0]['available']&&$live['offers'][0]['quote']['date']===$today&&$live['offers'][0]['quote']['sku']==='TEST-1','Fresh date, manufacturer code and availability');
hs_check(vp3_supplier_parse_v3('<p>Price $1, stock 100</p>',$source,$today)===[],'Never infer an offer from page text');
$parse=static fn($patch)=>vp3_supplier_parse_v3($mock($patch+$baseOffer),$source,$today);
hs_check($parse(['priceCurrency'=>'EUR'])===[],'Non-USD pricing excluded');
hs_check($parse(['price'=>'10.888'])===[],'Sub-cent price requires manual review');
hs_check($parse(['priceValidUntil'=>'2000-01-01'])===[],'Expired quote ignored');
hs_check($parse(['inventoryLevel'=>null])[0]['quote']['stock']===null,'No invented numeric inventory');
hs_check(!$parse(['availability'=>'https://schema.org/OutOfStock'])[0]['available'],'Unavailable item cannot be selected');
hs_check(count(vp3_supplier_parse_v3($mock([$baseOffer,['price'=>'9.20']+$baseOffer]),$source,$today))===2,'Preserve alternate offer records for review');
foreach(['https://example.test/product/2011','https://www.adafruit.com/checkout','http://www.adafruit.com/product/1','https://www.adafruit.com:8443/product/1','https://user@www.adafruit.com/product/1'] as $blocked){
    hs_denied(0,fn()=>vp3_supplier_lookup_v3($pdo,$admin,['url'=>$blocked]+$lookup,$fetch),'Unsupported source rejected locally');
}
hs_denied(409,fn()=>vp3_supplier_lookup_v3($pdo,$admin,['expected_revision'=>1]+$lookup,$fetch),'Stale design prevents retrieval');
hs_denied(404,fn()=>vp3_supplier_lookup_v3($pdo,$buyer,$lookup,$fetch),'No lookup for another account');
hs_denied(0,fn()=>vp3_supplier_lookup_v3($pdo,$admin,['key'=>'invented']+$lookup,$fetch),'No unrelated component lookup');
hs_denied(503,fn()=>vp3_supplier_lookup_v3($pdo,$admin,$lookup,static fn()=>['status'=>302]),'No redirected product requests');
$pdo->exec('UPDATE vp3_hardware_supplier_limits_v3 SET used_count=60 WHERE owner_user_id=1');
hs_denied(429,fn()=>vp3_supplier_lookup_v3($pdo,$admin,$lookup,$fetch),'Lookup quota enforced before network access');
