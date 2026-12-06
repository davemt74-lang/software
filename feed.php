<?php
declare(strict_types=1);
require __DIR__.'/includes/bootstrap.php';
require_login();
$html=file_get_contents(__DIR__.'/feed-app/index.html');
if($html===false){http_response_code(503);exit('Feed is unavailable.');}
$config=json_encode(['endpoint'=>url('/api/social-feed-v1.php'),'csrf'=>csrf_token(),'home_url'=>url('/chat.php')],JSON_THROW_ON_ERROR|JSON_HEX_TAG|JSON_HEX_AMP|JSON_HEX_APOS|JSON_HEX_QUOT);
$html=str_replace(['href="assets/app.css"','src="assets/app.js"','<script id="feed-config" type="application/json">{}</script>'],['href="'.e(url('/feed-app/app.css?v=feed-v1')).'"','src="'.e(url('/feed-app/app.js?v=feed-v1')).'"','<script id="feed-config" type="application/json">'.$config.'</script>'],$html);
require_once __DIR__.'/includes/ad-operations.php';
require_once __DIR__.'/includes/participant-updates-v1.php';
if(vp3_participant_scope_v1()===null&&table_exists('vp3_ad_deals')){
    $me=(int)current_user()['id'];
    $offers=ad_query(db(),"SELECT d.title,d.start_sec,d.seconds,d.render_bp,d.affiliate_bp,d.status,c.brief FROM vp3_ad_deals d JOIN vp3_ad_campaigns_v1 c ON c.id=d.campaign WHERE d.turn=? AND d.status IN ('offered','countered') ORDER BY d.created_at DESC LIMIT 10",[$me]);
    $cards='';
    foreach($offers as $offer){
        $ad=json_decode($offer['brief'],true);
        $cards.='<article class="card"><h2>Music partnership offer</h2><p>'.e($ad['brand'].' · '.$ad['product'].' · '.$offer['title']).'</p><p>'.(int)$offer['start_sec'].'s start · '.(int)$offer['seconds'].'s duration · Render '.($offer['render_bp']/100).'% · Affiliate '.($offer['affiliate_bp']/100).'%</p><a href="'.e(url('/ad-partners.php')).'">Review offer</a></article>';
    }
    if($cards!=='')$html=str_replace('<main id="app"', '<section aria-label="Your music offers">'.$cards.'</section><main id="app"', $html);
}
header('Content-Type: text/html; charset=utf-8');header('Cache-Control: private, no-store');header('X-Content-Type-Options: nosniff');
echo $html;
