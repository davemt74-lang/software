<?php
declare(strict_types=1);
require __DIR__ . '/includes/bootstrap.php';
require_once __DIR__ . '/includes/chat-settings-v237.php';
require_once __DIR__ . '/includes/profile-public-media-v174.php';
require_once __DIR__ . '/includes/profile-commerce-v900.php';
require_once __DIR__ . '/includes/profile-product-promotion-v1.php';
require_once __DIR__ . '/includes/agent-scheduling-public-v450.php';
require_once __DIR__ . '/includes/profile-webmcp-v100.php';
require_once __DIR__ . '/includes/profile-webmcp-continuity-v194.php';

// Only the dedicated public route selects this mode; a query parameter cannot
// turn an ordinary Profile into a different rendering surface.
$profileCanvasMode=defined('VP3_PROFILE_CANVAS_PAGE_V1')&&VP3_PROFILE_CANVAS_PAGE_V1===true;
$profileCanvasRelease=null;$profileCanvasPayload=null;$profileCanvasNonce='';

if (!function_exists('vp3_profile_optional_failure')) {
    function vp3_profile_optional_failure(string $stage, Throwable $e, string $username = ''): void
    {
        $suffix = $username !== '' ? ' @' . $username : '';
        error_log('VP3 public profile optional stage failed [' . $stage . ']' . $suffix . ': ' . $e->getMessage());
    }
}

$pdo=db();
if(!$pdo||!profile_agent_schema_ready($pdo)){http_response_code(503);exit(system_agent_name().' profiles are not ready. Run /upgrade.php.');}
$username=profile_username_normalize((string)($_GET['username']??''));
try {
    $profile=profile_by_username($pdo,$username);
    $viewer=current_user();
} catch (Throwable $e) {
    error_log('VP3 public profile core lookup failed @'.$username.': '.$e->getMessage());
    http_response_code(503);
    exit('Profile temporarily unavailable.');
}
$isOwner=$profile&&$viewer&&(int)$viewer['id']===(int)$profile['user_id'];
$preview=$isOwner&&!empty($_GET['preview']);
$chatPreview=$isOwner;
if(!$profile||empty($profile['is_active'])||(($profileCanvasMode||!$preview)&&empty($profile['is_public']))){http_response_code(404);exit('Profile not found.');}
header('Cache-Control: private, no-store');
header('Vary: Cookie');
$musicSelectors=[];
if(!$profileCanvasMode){
    // Exact destinations must never degrade into an ambient first-page item.
    $musicFields=['music_album'=>1,'music_track'=>1,'music_albums_after'=>0,'music_tracks_after'=>0];
    $musicSeen=[];$musicInvalid=false;
    foreach(explode('&',(string)($_SERVER['QUERY_STRING']??'')) as $pair){
        $parts=explode('=',$pair,2);$key=urldecode($parts[0]);
        if(!str_starts_with(strtolower(str_replace([' ','.'],'_',$key)),'music_'))continue;
        if(!array_key_exists($key,$musicFields)||isset($musicSeen[$key])){$musicInvalid=true;break;}
        $musicSeen[$key]=true;
    }
    foreach($_GET as $key=>$value){
        if(!is_string($key)||!str_starts_with(strtolower($key),'music_'))continue;
        if(!array_key_exists($key,$musicFields)||!is_string($value)||!preg_match('/\A(?:0|[1-9][0-9]{0,15})\z/D',$value)
            ||(int)$value<$musicFields[$key]||(int)$value>9007199254740991){$musicInvalid=true;break;}
        $musicSelectors[$key]=(int)$value;
    }
    if($musicInvalid||array_diff_key($musicSeen,$musicSelectors)||(isset($musicSelectors['music_album'])&&isset($musicSelectors['music_track']))){
        http_response_code(422);exit('Choose one exact artist, album or recording destination.');
    }
}
if($profileCanvasMode){
    try {
        require_once __DIR__.'/includes/profile-canvases-v1.php';
        $profileCanvasSlug=$_GET['canvas']??null;
        $profileCanvasRelease=is_string($profileCanvasSlug)?vp3_profile_canvas_release_v1($pdo,$profile,$profileCanvasSlug):null;
        if($profileCanvasRelease===null){http_response_code(404);exit('This Profile Canvas is not available.');}
        require_once __DIR__.'/includes/coding-canvas-public-view-v1.php';
        $profileCanvasData=vp3_public_canvas_payload_v1($pdo,$profileCanvasRelease);
        $profileCanvasData['fullPage']=true;
        $profileCanvasPayload=json_encode($profileCanvasData,JSON_HEX_TAG|JSON_HEX_AMP|JSON_HEX_APOS|JSON_HEX_QUOT|JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR);
        $profileCanvasNonce=bin2hex(random_bytes(24));
    } catch(Throwable $e) {
        vp3_profile_optional_failure('public-canvas',$e,$username);
        http_response_code(503);exit('This Profile Canvas is temporarily unavailable.');
    }
}
$visitTicket='';
if(!$preview&&!$isOwner){
    require_once __DIR__.'/includes/profile-visit-confirmation-v1.php';
    if(($_SERVER['REQUEST_METHOD']??'')==='POST'&&isset($_POST['vp3_music_visit'])){
        require_once __DIR__.'/includes/profile-visit-music-v1.php';
        try {
            http_response_code(vp3_profile_visit_music_report_v1($pdo,$profile,$viewer,$_POST)?204:403);
        } catch (Throwable $e) {
            // A stale or blocked visit must not disclose the reason to the browser.
            http_response_code(403);
        }
        exit;
    }
    if(($_SERVER['REQUEST_METHOD']??'')==='POST'&&isset($_POST['vp3_visit'])){
        $ticket=is_string($_POST['vp3_visit'])?$_POST['vp3_visit']:'';
        $page=vp3_profile_visit_receipt_v1($ticket,$profile,$viewer);
        if(!$page){http_response_code(403);exit;}
        try {
            if(!isset($page['event_id'])){
                $visit=profile_runtime_record_view($pdo,$profile,$viewer,$page['entry']);
                $_SESSION['vp3_profile_visits_v1'][$ticket]['event_id']=(int)($visit['profile_view_event_id']??0);
            }
            http_response_code(204);
        } catch (Throwable $e) {
            vp3_profile_optional_failure('view-telemetry',$e,$username);
            http_response_code(503);
        }
        exit;
    }
    try { $visitTicket=vp3_profile_visit_ticket_v1($pdo,$profile,$viewer); }
    catch (Throwable $e) { vp3_profile_optional_failure('view-ticket',$e,$username); }
}
$catalogViewer=$preview?null:$viewer;
$catalog=['workspace'=>null,'tracks'=>[],'albums'=>[],'photos'=>[],'posts'=>[],'merch'=>[],'shows'=>[]];
try {
    $loadedCatalog=profile_public_catalog($pdo,$profile,$catalogViewer);
    if(is_array($loadedCatalog))$catalog=array_replace($catalog,$loadedCatalog);
} catch (Throwable $e) {
    vp3_profile_optional_failure('public-catalog',$e,$username);
}
$workspace=is_array($catalog['workspace']??null)?$catalog['workspace']:null;
$agent=null;
try { $agent=profile_active_agent($pdo,$profile); }
catch (Throwable $e) { vp3_profile_optional_failure('profile-agent',$e,$username); }
$displayName=trim((string)$profile['display_name'])?:$username;
$bio=trim((string)($profile['bio']??''));if($bio===''&&$workspace)$bio=trim((string)($workspace['bio']??''));
$canSave=$catalogViewer&&has_permission('account.access',$catalogViewer);

$avatar=profile_public_media_url_v174((string)($profile['avatar_path']??''),'avatars');
if($avatar===''&&$workspace&&!empty($workspace['profile_image_path']))$avatar=url('/artist-profile-image.php?user_id='.(int)$profile['user_id'].'&type=profile');
$cover=profile_public_media_url_v174((string)($profile['cover_path']??''),'profile-covers');
if($cover===''&&$workspace&&!empty($workspace['cover_image_path']))$cover=url('/artist-profile-image.php?user_id='.(int)$profile['user_id'].'&type=cover');

$links=['Website'=>(string)($profile['website_url']??''),'Instagram'=>(string)($profile['instagram_url']??''),'TikTok'=>(string)($profile['tiktok_url']??''),'YouTube'=>(string)($profile['youtube_url']??''),'Spotify'=>(string)($profile['spotify_url']??''),'Apple Music'=>(string)($profile['apple_music_url']??'')];
if($workspace){foreach(['Website'=>'website_url','Instagram'=>'instagram_url','TikTok'=>'tiktok_url','YouTube'=>'youtube_url','Spotify'=>'spotify_url','Apple Music'=>'apple_music_url'] as $label=>$field)if($links[$label]==='')$links[$label]=(string)($workspace[$field]??'');}
$links=array_filter($links,static fn(string $v):bool=>(bool)filter_var($v,FILTER_VALIDATE_URL)&&in_array(strtolower((string)parse_url($v,PHP_URL_SCHEME)),['http','https'],true));
$roleLabel=function_exists('role_label')?role_label((string)($profile['role']??'')):ucfirst((string)($profile['role']??''));
$profileOrbShape=$agent?chat_settings_agent_orb_shape_v237($pdo,(int)$profile['user_id']):'orbit';
$agentGreeting=$agent?(trim((string)($profile['profile_agent_greeting']??''))?:'Hi — I’m '.(string)$agent['display_name'].', '.$displayName.'’s AI representative. What would you like to know?'):'';
$profileToken='';$conversationNamespace='';
if($agent&&!$chatPreview){
    try { $profileToken=profile_chat_token((int)$profile['user_id']);$conversationNamespace=profile_conversation_browser_namespace_v1((int)$profile['user_id'],(int)($viewer['id']??0)); }
    catch (Throwable $e) {
        vp3_profile_optional_failure('profile-agent-token',$e,$username);
        $agent=null;$agentGreeting='';$profileToken='';
    }
}

$workspaceId=$workspace?(int)$workspace['id']:0;
$musicPage=['artist'=>null,'album'=>null,'albums'=>['items'=>[],'has_more'=>false,'next_after'=>null],
    'recordings'=>['items'=>[],'has_more'=>false,'next_after'=>null],
    'target'=>['kind'=>null,'id'=>null,'available'=>false],'notice'=>null];
if(!$profileCanvasMode){
    try {
        require_once __DIR__.'/includes/music-discovery-profile-v1.php';
        $musicInput=['allow_owner_preview'=>$preview];
        foreach(['music_album'=>'album_id','music_track'=>'track_id','music_albums_after'=>'albums_after','music_tracks_after'=>'tracks_after'] as $key=>$field){
            if(isset($musicSelectors[$key]))$musicInput[$field]=$musicSelectors[$key];
        }
        $musicPage=vp3_music_discovery_profile_page_v1($pdo,$profile,$viewer,$musicInput);
    } catch(Throwable $e) {
        if((int)$e->getCode()!==404)vp3_profile_optional_failure('canonical-music',$e,$username);
        if($musicSelectors||!empty($catalog['tracks'])||!empty($catalog['albums'])){
            $musicPage['notice']=$musicSelectors?'That exact music destination is currently unavailable on this profile.':'Published music is temporarily unavailable.';
        }
    }
}
$tracks=$musicPage['recordings']['items'];$albums=$musicPage['albums']['items'];
$visitRecordings=[];
if($visitTicket!==''&&$agent&&$tracks){
    try {
        require_once __DIR__.'/includes/profile-visit-music-v1.php';
        if(vp3_profile_visit_music_ready_v1($pdo)){
            $visitMusic=vp3_profile_visit_music_page_v1((int)$musicPage['artist']['workspace_id'],$tracks);
            $_SESSION['vp3_profile_visits_v1'][$visitTicket]['music']=$visitMusic;
            $visitRecordings=$visitMusic['recordings'];
        }
    } catch (Throwable $e) { vp3_profile_optional_failure('visit-music',$e,$username); }
}
$musicHref=static function(array $changes=[],string $anchor='music')use($username,$preview,$musicSelectors):string{
    $query=array_replace($musicSelectors,$changes);
    $query=array_filter($query,static fn(mixed $value):bool=>$value!==null);
    if($preview)$query['preview']=1;
    return profile_public_url($username).($query?'?'.http_build_query($query,'','&',PHP_QUERY_RFC3986):'').'#'.$anchor;
};
$musicArrival='';
if($musicSelectors){
    if($musicPage['notice'])$musicArrival='profileMusicNotice';
    elseif(isset($musicSelectors['music_track'])&&$musicPage['target']['available'])$musicArrival='music-track-'.$musicPage['target']['id'];
    elseif(isset($musicSelectors['music_tracks_after']))$musicArrival='profileMusicRecordings';
    elseif(isset($musicSelectors['music_album'])&&$musicPage['target']['available'])$musicArrival='music-album-'.$musicPage['target']['id'];
    elseif(isset($musicSelectors['music_albums_after']))$musicArrival='profileMusicAlbums';
    else $musicArrival='profileMusicTitle';
}
$photos=is_array($catalog['photos']??null)?$catalog['photos']:[];
$posts=is_array($catalog['posts']??null)?$catalog['posts']:[];
$merch=is_array($catalog['merch']??null)?$catalog['merch']:[];
$catalogShows=is_array($catalog['shows']??null)?$catalog['shows']:[];
$shows=array_values(array_filter($catalogShows,static function(array $show):bool{$when=strtotime((string)($show['show_date']??''));return $when!==false&&$when>=time();}));

$commerceProducts=[];
try { $commerceProducts=profile_commerce_products_for_profile_v900($pdo,$profile,true,40); }
catch (Throwable $e) { vp3_profile_optional_failure('commerce',$e,$username); }
$productPromotions=[];
if(!$preview){
    try {
        $productPromotions=profile_product_promotions_public_v1($pdo,$profile);
        if($productPromotions&&!$isOwner){
            require_once __DIR__.'/includes/profile-promotion-attribution-v1.php';
            require_once __DIR__.'/includes/profile-promotion-click-v1.php';
            if(profile_promotion_attribution_ready_v1($pdo)){
                foreach($productPromotions as &$promotion){
                    $promotion['click_url']=profile_product_promotion_click_url_v1($promotion,'profile');
                }
                unset($promotion);
            }
        }
    }
    catch (Throwable $e) { vp3_profile_optional_failure('product-promotions',$e,$username); }
}
$checkoutAvailable=false;
foreach($commerceProducts as $product){
    if($product['payment_mode']==='full'&&$product['binding_type']!=='appointment_event_type'&&$product['fulfillment_type']!=='physical'){
        $checkoutAvailable=true;
        break;
    }
}

$campaigns=[];
try {
    if(function_exists('campaigns_rewards_schema_ready_v100')&&campaigns_rewards_schema_ready_v100($pdo)){
        $campaigns=campaigns_rewards_profile_campaigns_v100($pdo,(int)$profile['user_id'],24);
    }
} catch (Throwable $e) {
    vp3_profile_optional_failure('campaigns-rewards',$e,$username);
    $campaigns=[];
}
$publicSchedule=null;$bookingTypes=[];
try {
    if(table_exists('agent_scheduling_schedules')&&table_exists('agent_scheduling_event_types')){
        $publicSchedule=agent_scheduling_public_schedule_v450($pdo,(int)$profile['user_id']);
        if($publicSchedule)$bookingTypes=agent_scheduling_public_events_v450($pdo,(int)$publicSchedule['id']);
    }
} catch (Throwable $e) {
    vp3_profile_optional_failure('scheduling',$e,$username);
    $publicSchedule=null;$bookingTypes=[];
}

$commerceNotice=null;
$commerceReturn=trim((string)($_GET['commerce']??''));
if($commerceReturn==='return'){
    $commerceNotice=$_SESSION['profile_commerce_return_notices'][(string)(int)$profile['user_id']]??null;
    unset($_SESSION['profile_commerce_return_notices'][(string)(int)$profile['user_id']]);
    if(!is_array($commerceNotice)||(int)($commerceNotice['expires_at']??0)<time())$commerceNotice=null;
}elseif($commerceReturn==='cancelled'){
    $commerceNotice=['kind'=>'cancelled','headline'=>'Checkout cancelled.','message'=>'No purchase is reported as paid until the provider verifies it.'];
}

$profileCanvases=[];$profileCanvasesUnavailable=false;
if(!$profileCanvasMode){
    try {
        require_once __DIR__.'/includes/profile-canvases-v1.php';
        $profileCanvases=vp3_profile_canvases_list_v1($pdo,$profile);
    } catch(Throwable $e) {
        vp3_profile_optional_failure('public-canvases',$e,$username);
        $profileCanvasesUnavailable=true;
    }
}
$profileTabs=[];
$connectedArtist=false;
if($workspace&&!empty($profile['is_public'])){
    try{
        $approved=$pdo->prepare('SELECT 1 FROM music_provider_artist_v1 a JOIN music_provider_sites_v1 s ON s.site_id=a.site_id AND a.site_revision=s.revision WHERE s.workspace_id=? AND a.approved=1 LIMIT 1');
        $approved->execute([(int)$workspace['id']]);$connectedArtist=(bool)$approved->fetchColumn();
    }catch(Throwable){}
}
if($bio!==''||$links||$connectedArtist)$profileTabs['about']='About';
if($profileCanvases||($isOwner&&!$preview))$profileTabs['canvases']='Canvases';
if($shows)$profileTabs['calendar']='Calendar';
if($bookingTypes)$profileTabs['booking']='Booking';
if($campaigns)$profileTabs['campaigns']='Campaigns';
if($commerceProducts||$productPromotions)$profileTabs['products']='Products';
if($tracks||$albums||$musicSelectors||$musicPage['notice']||$musicPage['albums']['has_more']||$musicPage['recordings']['has_more'])$profileTabs['music']='Music';
if($photos)$profileTabs['photos']='Photos';
if($posts)$profileTabs['posts']='Posts';
if($merch)$profileTabs['merch']='Merch';
$activeTab=(string)(array_key_first($profileTabs)??'');
if($musicSelectors&&isset($profileTabs['music']))$activeTab='music';
$webmcpManifest=[];$webmcpSessionProof='';$webmcpResume=null;$webmcpResumeRequested=false;
if(!$preview&&!$profileCanvasMode){
    try {
        $webmcpManifest=vp3_profile_webmcp_manifest_v100($pdo,$profile,$viewer,['surface'=>'native_profile']);
        $webmcpSessionProof=vp3_profile_webmcp_session_proof_v100((int)$profile['user_id']);
        $resumeToken=trim((string)($_GET['webmcp_resume']??''));
        $webmcpResumeRequested=$resumeToken!=='';
        if($webmcpResumeRequested)$webmcpResume=vp3_profile_webmcp_resume_consume_v194($pdo,$profile,$viewer,$resumeToken);
    } catch (Throwable $e) {
        vp3_profile_optional_failure('webmcp-foundation',$e,$username);
        $webmcpManifest=[];$webmcpSessionProof='';
    }
}
if($webmcpResumeRequested){
    header('Referrer-Policy: no-referrer');
}
?>
<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<meta name="description" content="<?= e(mb_strimwidth($bio!==''?$bio:$displayName.' on '.system_agent_name(),0,155,'…')) ?>">
<meta name="theme-color" content="#f6f5f2">
<?php if($visitTicket!==''): ?>
<script defer src="<?= e(url('/profile-visit-v1.js?v='.substr(hash_file('sha256',__DIR__.'/profile-visit-v1.js'),0,12))) ?>"
        data-vp3-visit="<?= e($visitTicket) ?>" data-endpoint="<?= e(url('/profile.php?username='.rawurlencode($username))) ?>"></script>
<?php endif; ?>
<link rel="canonical" href="<?= e(profile_public_url($username).($profileCanvasMode?'/canvas/'.rawurlencode((string)$profileCanvasRelease['slug']):'')) ?>">
<title><?= $profileCanvasMode?e((string)$profileCanvasRelease['title']).' | ':'' ?><?= e($displayName) ?> | <?= e(system_agent_name()) ?></title>
<link rel="stylesheet" href="<?= e(url('/profile.css?v=profile-live-text-pa3d-'.substr(hash_file('sha256',__DIR__.'/profile.css'),0,12))) ?>">
<?php if($chatPreview&&$agent): ?>
<link rel="stylesheet" href="<?= e(url('/chat-canvas-media-v1.css?v='.substr(hash_file('sha256',__DIR__.'/chat-canvas-media-v1.css'),0,12))) ?>">
<link rel="stylesheet" href="<?= e(url('/profile-image-owner-preview-v1.css?v='.substr(hash_file('sha256',__DIR__.'/profile-image-owner-preview-v1.css'),0,12))) ?>">
<?php endif; ?>
<?php if(!$profileCanvasMode): ?>
<link rel="stylesheet" href="<?= e(url('/profile-cleanup-v174.css?v=profile-cleanup-v174-20260913')) ?>">
<link rel="stylesheet" href="<?= e(url('/assets/css/profile-music-discovery-v1.css?v='.substr(hash_file('sha256',__DIR__.'/assets/css/profile-music-discovery-v1.css'),0,12))) ?>">
<script src="<?= e(url('/assets/js/profile-music-discovery-v1.js?v='.substr(hash_file('sha256',__DIR__.'/assets/js/profile-music-discovery-v1.js'),0,12))) ?>" defer></script>
<?php endif; ?>
<link rel="stylesheet" href="<?= e(url('/profile-canvases-v1.css?v='.substr(hash_file('sha256',__DIR__.'/profile-canvases-v1.css'),0,12))) ?>">
<?php if($profileCanvasMode): ?>
<script src="<?= e(url('/coding-canvas-runtime-v1.js?v='.substr(hash_file('sha256',__DIR__.'/coding-canvas-runtime-v1.js'),0,12))) ?>" defer></script>
<script src="<?= e(url('/canvas-app-v1.js?v='.substr(hash_file('sha256',__DIR__.'/canvas-app-v1.js'),0,12))) ?>" nonce="<?= e($profileCanvasNonce) ?>" defer></script>
<?php endif; ?>
<?php if($agent): ?>
<link rel="stylesheet" href="<?= e(url('/agent-orb-particles.css?v='.substr(hash_file('sha256',__DIR__.'/agent-orb-particles.css'),0,12))) ?>">
<?php endif; ?>
</head>
<body class="<?= $profileCanvasMode?'profile-canvas-page':'profile-page' ?>">
<?php if($profileCanvasMode): ?>
  <a class="profile-canvas-back" href="<?= e(profile_public_url($username).'#canvases') ?>" aria-label="Back to <?= e($displayName) ?>’s profile canvases">← Profile</a>
  <main class="profile-canvas-main" id="publicCanvas" aria-label="<?= e((string)$profileCanvasRelease['title']) ?>">
    <p class="public-canvas-status" id="publicCanvasStatus" role="status" hidden></p>
    <noscript><p class="public-canvas-status">Enable JavaScript to open this Canvas.</p></noscript>
  </main>
  <script type="application/json" id="publicCanvasData"><?= $profileCanvasPayload ?></script>
<?php else: ?>
<?php if($viewer): ?>
  <?php
    $memberHeaderUser=$viewer;
    $memberHeaderTitle='Profile';
    $memberHeaderSubtitle='@'.$username;
    $memberHeaderClass='';
    $memberHeaderShowSidebarToggle=false;
    $memberHeaderShowAgentOrb=false;
    $memberHeaderActions='';
    require __DIR__.'/includes/member-header.php';
  ?>
<?php else: ?>
  <header class="profile-topbar profile-guest-topbar">
    <a class="profile-brand" href="<?= e(url('/')) ?>"><span class="profile-brand-mark"><?= e(mb_strtoupper(mb_substr(system_agent_name(),0,1))) ?></span><span><?= e(system_agent_name()) ?></span></a>
    <nav class="profile-top-actions"><a href="<?= e(url('/login.php')) ?>">Sign in</a></nav>
  </header>
<?php endif; ?>
<?php if($preview): ?><div class="profile-preview-banner"><span>Visitor preview — public visibility rules are active and this view is not being counted.</span><a href="<?= e(url('/profile-agent.php')) ?>">Back to Profile Agent</a></div><?php endif; ?>
<section class="profile-cover profile-cover-full"><?php if($cover!==''): ?><img src="<?= e($cover) ?>" alt=""><?php endif; ?></section>
<main class="profile-shell">
  <section class="profile-identity">
    <div class="profile-avatar"><?php if($avatar!==''): ?><img src="<?= e($avatar) ?>" alt="<?= e($displayName) ?>"><?php else: ?><span><?= e(mb_strtoupper(mb_substr($displayName,0,1))) ?></span><?php endif; ?></div>
    <div class="profile-name"><small><?= e($roleLabel) ?></small><h1><?= e($displayName) ?></h1><span>@<?= e($username) ?></span></div>
  </section>

  <section class="profile-webmcp-resume" data-profile-webmcp-resume hidden aria-live="polite">
    <div><strong>Continuing from Agent Brain</strong><span data-profile-webmcp-resume-text></span></div>
    <div class="profile-webmcp-resume-actions"><button type="button" data-profile-webmcp-resume-continue>Continue</button><a href="/chat.php" data-profile-webmcp-return hidden>Return to Agent</a></div>
  </section>

  <?php if($commerceNotice): $noticeKind=(string)($commerceNotice['kind']??'pending'); ?>
    <div class="profile-commerce-return-v900<?= in_array($noticeKind,['verified'],true)?'':' '.e($noticeKind==='cancelled'?'cancelled':'pending') ?>" role="status"><strong><?= e((string)($commerceNotice['headline']??'Payment return received.')) ?></strong><span><?= e((string)($commerceNotice['message']??'VP3 is verifying the provider result.')) ?></span></div>
  <?php endif; ?>

  <?php if(!$shows): ?><div class="profile-public-calendar-empty" role="status">This user has no public calendar events.</div><?php endif; ?>

  <?php if($profileTabs): ?>
    <div class="profile-tabs" role="tablist" aria-label="Profile sections">
      <?php foreach($profileTabs as $key=>$label): ?><button type="button" role="tab" aria-selected="<?= $key===$activeTab?'true':'false' ?>" tabindex="<?= $key===$activeTab?'0':'-1' ?>" data-profile-tab="<?= e($key) ?>"><?= e($label) ?></button><?php endforeach; ?>
    </div>
  <?php endif; ?>

  <div class="profile-grid"><div>
    <?php if(isset($profileTabs['canvases'])): ?>
      <section class="profile-card profile-panel" data-profile-panel="canvases"<?= $activeTab==='canvases'?'':' hidden' ?> aria-labelledby="profileCanvasesTitle">
        <div class="profile-panel-heading"><h2 id="profileCanvasesTitle">Canvases</h2><?php if($isOwner&&!$preview): ?><a class="profile-tab-manage" href="<?= e(url('/canvases.php')) ?>">Manage canvases</a><?php endif; ?></div>
        <?php if($profileCanvases): ?>
          <p class="profile-canvases-intro">Open a Canvas to explore its full page.<?php if($agent): ?> This profile’s chat is available on every Canvas.<?php endif; ?></p>
          <div class="profile-canvases-grid">
            <?php foreach($profileCanvases as $profileCanvas): ?>
              <article class="profile-canvas-card">
                <span class="profile-canvas-card-mark" aria-hidden="true"><svg viewBox="0 0 24 24" fill="none"><rect x="3" y="4" width="18" height="16" rx="2"/><path d="M3 9h18M8 9v11"/></svg></span>
                <h3><?= e((string)$profileCanvas['title']) ?></h3>
                <a href="<?= e((string)$profileCanvas['url']) ?>" aria-label="Open <?= e((string)$profileCanvas['title']) ?> Canvas">Open canvas <span aria-hidden="true">↗</span></a>
              </article>
            <?php endforeach; ?>
          </div>
        <?php elseif($profileCanvasesUnavailable): ?>
          <p role="status">Your published canvases could not be loaded. Refresh to try again.</p>
        <?php else: ?>
          <p>Open a published Canvas from your Canvas library, then turn on “Show on my Profile” in Public publishing to add it here.</p>
        <?php endif; ?>
      </section>
    <?php endif; ?>
    <?php if(isset($profileTabs['about'])): ?>
      <section class="profile-card profile-panel" data-profile-panel="about"<?= $activeTab==='about'?'':' hidden' ?>><h2>About</h2><?php if($bio!==''): ?><p><?= nl2br(e($bio)) ?></p><?php endif; ?><?php if($links): ?><div class="profile-links profile-about-links"><?php foreach($links as $label=>$href): ?><a href="<?= e($href) ?>" target="_blank" rel="noopener noreferrer nofollow"><?= e($label) ?> ↗</a><?php endforeach; ?></div><?php endif; ?><?php if($connectedArtist): ?><div id="connectedArtist" data-endpoint="<?=e(url('/api/music-connected-artist-public.php?artist='.rawurlencode($username)))?>"></div>
<script defer src="<?=e(url('/assets/js/music-connected-artist.js?v=392'))?>"></script><?php endif; ?>
</section>
    <?php endif; ?>

    <?php if(isset($profileTabs['calendar'])): ?>
      <section class="profile-card profile-panel" data-profile-panel="calendar"<?= $activeTab==='calendar'?'':' hidden' ?>>
        <h2>Calendar</h2>
        <?php foreach($shows as $show): $when=strtotime((string)$show['show_date']);$status=(string)($show['show_status']??'scheduled');$eventName=trim((string)($show['event_name']??''));$location=trim((string)($show['city']??'').(trim((string)($show['region']??''))!==''?', '.(string)$show['region']:'')); ?>
          <article class="profile-show"><div class="profile-show-date"><strong><?= e(date('M j, Y',$when)) ?></strong><span><?= e(date('g:i A',$when)) ?></span></div><div class="profile-show-copy"><span class="profile-show-status <?= e($status) ?>"><?= e(function_exists('artist_shows_v184_statuses')?(artist_shows_v184_statuses()[$status]??ucfirst($status)):ucfirst($status)) ?></span><strong><?= e($eventName!==''?$eventName:(string)($show['venue']??'Event')) ?></strong><?php if($eventName!==''&&trim((string)($show['venue']??''))!==''): ?><div class="profile-show-venue"><?= e((string)$show['venue']) ?></div><?php endif; ?><?php if($location!==''): ?><div class="profile-show-location"><?= e($location) ?></div><?php endif; ?><?php if(trim((string)($show['notes']??''))!==''): ?><div class="profile-show-notes"><?= nl2br(e((string)$show['notes'])) ?></div><?php endif; ?></div><div class="profile-show-actions"><?php if($status!=='cancelled'&&!empty($show['ticket_url'])): ?><a href="<?= e((string)$show['ticket_url']) ?>" target="_blank" rel="noopener noreferrer">Tickets ↗</a><?php endif; ?><?php if($canSave): ?><form method="post" action="<?= e(url('/my-library.php')) ?>"><?= csrf_field() ?><input type="hidden" name="kind" value="shows"><input type="hidden" name="item_id" value="<?= (int)$show['id'] ?>"><button type="submit">Save</button></form><?php endif; ?></div></article>
        <?php endforeach; ?>
      </section>
    <?php endif; ?>

    <?php if(isset($profileTabs['booking'])): ?>
      <section class="profile-card profile-panel" data-profile-panel="booking"<?= $activeTab==='booking'?'':' hidden' ?>>
        <div class="profile-panel-heading"><h2>Booking</h2><?php if($isOwner): ?><a class="profile-tab-manage" href="<?= e(url('/scheduling.php')) ?>">Manage scheduling</a><?php endif; ?></div>
        <div class="profile-booking-list">
          <?php foreach($bookingTypes as $event): $duration=max(0,(int)($event['duration_minutes']??0)); ?>
            <article class="profile-booking-item"><div class="profile-booking-meta"><?php if($duration>0): ?><span><?= $duration ?> min</span><?php endif; ?></div><h3><?= e((string)($event['title']??'Appointment')) ?></h3><?php if(trim((string)($event['description']??''))!==''): ?><p><?= e(mb_strimwidth((string)$event['description'],0,260,'…')) ?></p><?php endif; ?><a href="<?= e(agent_scheduling_public_booking_url_v450($username,(string)($event['slug']??''))) ?>">Book a time →</a></article>
          <?php endforeach; ?>
        </div>
      </section>
    <?php endif; ?>

    <?php if(isset($profileTabs['campaigns'])): ?>
      <section class="profile-card profile-panel" data-profile-panel="campaigns"<?= $activeTab==='campaigns'?'':' hidden' ?>>
        <div class="profile-panel-heading"><h2>Campaigns</h2><?php if($isOwner&&function_exists('campaigns_rewards_user_has_access_v100')&&$viewer&&campaigns_rewards_user_has_access_v100($pdo,$viewer)): ?><a class="profile-tab-manage" href="<?= e(url('/campaigns.php')) ?>">Manage campaigns</a><?php endif; ?></div>
        <div class="profile-products-list">
          <?php foreach($campaigns as $campaign): ?>
            <article class="profile-product-item"><div class="profile-product-tags"><span><?= e((string)$campaign['merchant_name']) ?></span><?php if(!empty($campaign['ends_at'])): ?><span>Ends <?= e(date('M j',strtotime((string)$campaign['ends_at']))) ?></span><?php endif; ?></div><h3><?= e((string)$campaign['title']) ?></h3><?php if(trim((string)$campaign['subtitle'])!==''): ?><p><?= e((string)$campaign['subtitle']) ?></p><?php elseif(trim((string)$campaign['description'])!==''): ?><p><?= e(mb_strimwidth((string)$campaign['description'],0,260,'…')) ?></p><?php endif; ?><a href="<?= e(campaigns_rewards_campaign_url_v100((string)$campaign['slug'])) ?>"><?= e((string)$campaign['cta_label']) ?> →</a></article>
          <?php endforeach; ?>
        </div>
      </section>
    <?php endif; ?>

    <?php if(isset($profileTabs['products'])): ?>
      <section class="profile-card profile-panel" data-profile-panel="products"<?= $activeTab==='products'?'':' hidden' ?>>
        <div class="profile-panel-heading"><h2>Products & services</h2><?php if($isOwner): ?><a class="profile-tab-manage" href="<?= e(url('/profile-commerce-products.php')) ?>">Manage products</a><?php endif; ?></div>
        <?php if($productPromotions): ?>
          <section class="profile-product-promotions" aria-label="Product promotions">
            <?php foreach($productPromotions as $promotion): ?>
              <article class="profile-product-promotion" id="product-promotion-<?= e($promotion['key']) ?>" data-profile-product-promotion="<?= e($promotion['key']) ?>">
                <img src="<?= e($promotion['image_url']) ?>" alt="<?= e(trim($promotion['headline'].'. '.$promotion['copy'])) ?>" loading="lazy">
                <a href="<?= e($promotion['click_url']??$promotion['product_url']) ?>"><?= e($promotion['cta']) ?> →</a>
              </article>
            <?php endforeach; ?>
          </section>
        <?php endif; ?>
        <div class="profile-products-list">
          <?php foreach($commerceProducts as $product): ?>
            <article class="profile-product-item<?= !empty($product['featured'])?' featured':'' ?>"><div class="profile-product-tags"><span><?= e(ucfirst((string)$product['product_type'])) ?></span><span><?= e(ucfirst((string)$product['fulfillment_type'])) ?></span></div><h3><?= e((string)$product['title']) ?></h3><?php if(trim((string)$product['description'])!==''): ?><p><?= e(mb_strimwidth((string)$product['description'],0,260,'…')) ?></p><?php endif; ?><strong class="profile-product-price"><?= e((string)$product['price_label']) ?></strong><a href="<?= e((string)$product['product_url']) ?>"><?= e((string)$product['cta']) ?> →</a></article>
          <?php endforeach; ?>
        </div>
      </section>
    <?php endif; ?>

    <?php if(isset($profileTabs['music'])): ?>
      <section id="music" class="profile-card profile-panel profile-music-discovery" data-profile-panel="music" data-profile-music data-music-arrival="<?= e($musicArrival) ?>"<?= $activeTab==='music'?'':' hidden' ?>>
        <h2 id="profileMusicTitle" tabindex="-1">Music</h2>
        <a class="profile-music-link" href="<?= e(url('/vp3-player.php')) ?>" data-open-vp3 rel="noreferrer">Open .vp3</a>
        <?php if($isOwner&&!$preview): ?><a class="profile-music-link" href="<?= e(url('/my-soundbase.php')) ?>">My Soundbase</a><?php endif; ?>
        <?php if($musicPage['notice']): ?><p id="profileMusicNotice" class="profile-music-notice" role="status" tabindex="-1"><?= e((string)$musicPage['notice']) ?></p><?php endif; ?>
        <?php $musicExactMissing=(isset($musicSelectors['music_album'])||isset($musicSelectors['music_track']))&&!$musicPage['target']['available']; ?>
        <?php if($musicSelectors): ?><nav class="profile-music-actions" aria-label="Artist music"><a class="profile-music-link" href="<?= e($musicHref(['music_album'=>null,'music_track'=>null,'music_albums_after'=>null,'music_tracks_after'=>null])) ?>">All artist music</a></nav><?php endif; ?>
        <?php if(!$musicExactMissing): ?>
          <?php if($musicPage['album']): $album=$musicPage['album']; ?>
            <article class="profile-music-album" id="music-album-<?= (int)$album['id'] ?>" data-profile-music-album tabindex="-1">
              <?php if($album['cover_url']): ?><img class="profile-music-cover" src="<?= e((string)$album['cover_url']) ?>" alt="" loading="lazy"><?php endif; ?>
              <div class="profile-music-copy"><h3><?= e((string)$album['title']) ?></h3><?php if($album['release_date']): ?><p>Released <time datetime="<?= e((string)$album['release_date']) ?>"><?= e((string)$album['release_date']) ?></time></p><?php endif; ?></div>
            </article>
          <?php elseif(!isset($musicSelectors['music_album'])): ?>
            <section class="profile-music-section" id="music-albums" aria-labelledby="profileMusicAlbums">
              <h3 id="profileMusicAlbums" tabindex="-1">Albums</h3>
              <ul class="profile-music-cards">
                <?php foreach($albums as $album): ?>
                  <li><article class="profile-music-album" id="music-album-<?= (int)$album['id'] ?>" data-profile-music-album tabindex="-1">
                    <?php if($album['cover_url']): ?><img class="profile-music-cover" src="<?= e((string)$album['cover_url']) ?>" alt="" loading="lazy"><?php endif; ?>
                    <div class="profile-music-copy"><h3><?= e((string)$album['title']) ?></h3><?php if($album['release_date']): ?><p>Released <time datetime="<?= e((string)$album['release_date']) ?>"><?= e((string)$album['release_date']) ?></time></p><?php endif; ?>
                      <div class="profile-music-actions"><a class="profile-music-link" href="<?= e($musicHref(['music_album'=>(int)$album['id'],'music_track'=>null,'music_tracks_after'=>null],'music-album-'.(int)$album['id'])) ?>">View album</a></div>
                    </div>
                  </article></li>
                <?php endforeach; ?>
              </ul>
              <?php if(!$albums): ?><p><?= $musicPage['albums']['has_more']?'No available albums in this group. Continue to check more albums.':'No published albums are currently available.' ?></p><?php endif; ?>
              <nav class="profile-music-actions" aria-label="Album pages">
                <?php if((int)($musicSelectors['music_albums_after']??0)>0): ?><a class="profile-music-link" href="<?= e($musicHref(['music_albums_after'=>0,'music_track'=>null],'music-albums')) ?>">First albums</a><?php endif; ?>
                <?php if($musicPage['albums']['has_more']): ?><a class="profile-music-link" data-profile-music-more-albums href="<?= e($musicHref(['music_albums_after'=>(int)$musicPage['albums']['next_after'],'music_track'=>null],'music-albums')) ?>">More albums</a><?php endif; ?>
              </nav>
            </section>
          <?php endif; ?>
          <section class="profile-music-section" id="music-recordings" aria-labelledby="profileMusicRecordings">
            <h3 id="profileMusicRecordings" tabindex="-1"><?= $musicPage['album']?'Album recordings':'Recordings' ?></h3>
            <ul class="profile-music-recordings">
              <?php foreach($tracks as $track): ?>
                <li class="profile-music-recording" id="music-track-<?= (int)$track['catalog_track_id'] ?>" data-profile-music-track tabindex="-1">
                  <?php if($track['cover_url']): ?><img class="profile-music-cover" src="<?= e((string)$track['cover_url']) ?>" alt="" loading="lazy"><?php endif; ?>
                  <div class="profile-music-copy"><h3><?= $musicPage['album']&&(int)($track['track_number']??0)>0?(int)$track['track_number'].'. ':'' ?><?= e((string)$track['title']) ?></h3>
                    <?php $trackFacts=array_filter([$track['album']['title']??'',(string)($track['genre']??''),$track['duration_seconds']?sprintf('%d:%02d',intdiv((int)$track['duration_seconds'],60),(int)$track['duration_seconds']%60):''],static fn(string $value):bool=>$value!==''); ?>
                    <?php if($trackFacts): ?><p><?= e(implode(' · ',$trackFacts)) ?></p><?php endif; ?>
                    <?php if(!$track['available']): ?><p class="profile-music-unavailable"><?= e((string)($track['reason']?:'This recording is currently unavailable.')) ?></p><?php endif; ?>
                  </div>
                  <div class="profile-music-player">
                    <?php if($track['audio_url']&&$track['available']): ?><audio controls preload="none" src="<?= e((string)$track['audio_url']) ?>"<?php if(isset($visitRecordings[$track['catalog_track_id']])): ?> data-visit-recording="<?= (int)$track['catalog_track_id'] ?>"<?php endif; ?> aria-label="<?= e('Play '.(string)$track['title']) ?>"></audio><?php endif; ?>
                    <div class="profile-music-actions">
                      <a class="profile-music-link" data-profile-music-player href="<?= e((string)$track['track_url']) ?>">Open recording</a>
                      <?php if($track['album']&&!$musicPage['album']): ?><a class="profile-music-link" href="<?= e($musicHref(['music_album'=>(int)$track['album']['id'],'music_track'=>null,'music_tracks_after'=>null],'music-album-'.(int)$track['album']['id'])) ?>">View album</a><?php endif; ?>
                    </div>
                  </div>
                </li>
              <?php endforeach; ?>
            </ul>
            <?php if(!$tracks): ?><p><?= $musicPage['recordings']['has_more']?'No available recordings in this group. Continue to check more recordings.':'No published recordings are currently available.' ?></p><?php endif; ?>
            <nav class="profile-music-actions" aria-label="Recording pages">
              <?php if((int)($musicSelectors['music_tracks_after']??0)>0): ?><a class="profile-music-link" href="<?= e($musicHref(['music_tracks_after'=>0,'music_track'=>null],'music-recordings')) ?>">First recordings</a><?php endif; ?>
              <?php if($musicPage['recordings']['has_more']): ?><a class="profile-music-link" data-profile-music-more-recordings href="<?= e($musicHref(['music_tracks_after'=>(int)$musicPage['recordings']['next_after'],'music_track'=>null],'music-recordings')) ?>">More recordings</a><?php endif; ?>
            </nav>
          </section>
        <?php endif; ?>
      </section>
    <?php endif; ?>

    <?php if(isset($profileTabs['photos'])): ?>
      <section class="profile-card profile-panel" data-profile-panel="photos"<?= $activeTab==='photos'?'':' hidden' ?>><h2>Photos</h2><div class="profile-media-grid"><?php foreach($photos as $photo): ?><article class="profile-media"><img src="<?= e(url('/content-image.php?type=artist_photo&id='.(int)$photo['id'])) ?>" alt="<?= e((string)($photo['alt_text']??$photo['title']??'')) ?>" loading="lazy"><div><strong><?= e((string)($photo['title']??'')) ?></strong><?php if(trim((string)($photo['caption']??''))!==''): ?><p><?= e((string)$photo['caption']) ?></p><?php endif; ?><?php if($canSave): ?><form method="post" action="<?= e(url('/my-library.php')) ?>"><?= csrf_field() ?><input type="hidden" name="kind" value="photos"><input type="hidden" name="item_id" value="<?= (int)$photo['id'] ?>"><button class="profile-save-button" type="submit">Save</button></form><?php endif; ?></div></article><?php endforeach; ?></div></section>
    <?php endif; ?>

    <?php if(isset($profileTabs['posts'])): ?>
      <section class="profile-card profile-panel" data-profile-panel="posts"<?= $activeTab==='posts'?'':' hidden' ?>><h2>Posts</h2><div class="profile-posts"><?php foreach($posts as $post): ?><article class="profile-post"><?php if(function_exists('artist_posts_v183_schema_ready')&&artist_posts_v183_schema_ready()&&(int)($post['image_photo_id']??0)>0): ?><img src="<?= e(url('/artist-post-image.php?post='.(int)$post['id'])) ?>" alt="" loading="lazy"><?php endif; ?><div class="profile-post-copy"><div class="profile-post-meta"><span><?= e(ucwords(str_replace('-',' ',(string)($post['post_type']??'update')))) ?></span><?php if(!empty($post['published_at'])): ?><span>·</span><time datetime="<?= e(date(DATE_ATOM,strtotime((string)$post['published_at']))) ?>"><?= e(date('M j, Y',strtotime((string)$post['published_at']))) ?></time><?php endif; ?></div><h3><?= e((string)$post['title']) ?></h3><p><?= nl2br(e((string)$post['body'])) ?></p><?php if(!empty($post['media_url'])): ?><a class="profile-post-link" href="<?= e((string)$post['media_url']) ?>" target="_blank" rel="noopener noreferrer nofollow">Open media ↗</a><?php endif; ?></div></article><?php endforeach; ?></div></section>
    <?php endif; ?>

    <?php if(isset($profileTabs['merch'])): ?>
      <section class="profile-card profile-panel" data-profile-panel="merch"<?= $activeTab==='merch'?'':' hidden' ?>><h2>Merch</h2><div class="profile-media-grid"><?php foreach($merch as $item): ?><article class="profile-media"><?php if(trim((string)($item['image_path']??''))!==''): ?><img src="<?= e(url('/content-image.php?type=artist_merch&id='.(int)$item['id'])) ?>" alt="<?= e((string)$item['title']) ?>" loading="lazy"><?php endif; ?><div><strong><?= e((string)$item['title']) ?></strong><?php if(isset($item['price_cents'])): ?><p>$<?= e(number_format(((int)$item['price_cents'])/100,2)) ?></p><?php endif; ?><?php if(trim((string)($item['description']??''))!==''): ?><p><?= e((string)$item['description']) ?></p><?php endif; ?><?php if(!empty($item['product_url'])): ?><a href="<?= e((string)$item['product_url']) ?>" target="_blank" rel="noopener noreferrer">View item ↗</a><?php endif; ?></div></article><?php endforeach; ?></div></section>
    <?php endif; ?>

    <?php if(!$profileTabs): ?><div class="profile-tabs-empty">This user has no additional public profile sections.</div><?php endif; ?>
  </div></div>
</main>
<?php endif; ?>
<?php if($agent): ?>
<div class="profile-agent-widget-root" data-profile-agent-widget>
  <section class="profile-agent-widget" id="profileAgentShell" hidden aria-label="Chat with <?= e((string)$agent['display_name']) ?>">
    <header class="profile-agent-widget-head">
      <span class="vp3-public-orb" data-vp3-public-orb data-orb-shape="<?= e($profileOrbShape) ?>"<?= $isOwner ? ' data-vp3-orb-personal' : '' ?> aria-hidden="true"></span>
      <div><strong><?= e((string)$agent['display_name']) ?> <span class="profile-agent-identity-label">Profile Agent</span></strong><small class="profile-agent-presence" data-profile-agent-presence aria-live="polite"><?= $chatPreview ? 'Owner preview' : 'Checking live availability…' ?></small></div>
      <button type="button" class="profile-agent-widget-close" data-close-profile-agent aria-label="Close Profile Agent">×</button>
    </header>
    <div class="profile-agent-sections" role="group" aria-label="Profile chat sections">
      <button type="button" data-profile-conversation-open aria-controls="profileAgentMessages" aria-pressed="true">Chat</button>
      <button type="button" data-profile-image-collection-open aria-controls="profileImageEditPanel" aria-pressed="false">Image collection</button>
    </div>
    <div class="profile-agent-thread" id="profileAgentMessages" data-profile-agent-thread role="log" aria-label="Messages">
      <?php if($chatPreview): ?><div class="profile-agent-message agent"><strong class="profile-agent-message-speaker"><?= e((string)$agent['display_name']) ?></strong><span class="profile-agent-message-body"><?= e($agentGreeting) ?></span></div><?php endif; ?>
    </div>
    <section class="profile-agent-panel" id="profileChatOptions" data-profile-chat-options aria-labelledby="profileChatOptionsTitle" hidden>
      <h2 id="profileChatOptionsTitle" tabindex="-1">Chat options</h2>
      <?php if($chatPreview): ?>
        <p>You’re viewing your own profile. This preview shows your greeting without starting a visitor conversation.</p>
        <ul class="profile-agent-preview-options">
          <li>Visitors can message your Profile Agent.</li>
          <li>Live text, audio and video requests appear when available.</li>
          <li>Images and files can be shared after you join the visitor’s conversation.</li>
          <li>You can enable AI photo edits with approved free style catalogs in Profile Agent settings.</li>
        </ul>
        <div class="profile-agent-panel-actions">
          <a class="profile-agent-panel-action" href="<?= e(url('/chat.php')) ?>">Open my Chat</a>
          <a class="profile-agent-panel-action" href="<?= e(url('/profile-agent.php')) ?>">Manage Profile Agent</a>
        </div>
      <?php else: ?>
        <p data-profile-chat-contact-status></p>
        <button type="button" class="profile-agent-panel-action" data-profile-chat-settings-jump>Live text chat</button>
        <button type="button" class="profile-agent-panel-action" data-profile-image-edit-open aria-controls="profileImageEditPanel" hidden>Edit photo with AI</button>
        <div data-profile-chat-call-offers></div>
      <?php endif; ?>
    </section>
    <section class="profile-agent-panel" id="profileChatSettings" data-profile-chat-settings aria-labelledby="profileChatSettingsTitle" hidden>
      <h2 id="profileChatSettingsTitle" tabindex="-1">Chat settings</h2>
      <?php if($chatPreview): ?>
        <p>Preview the greeting visitors see on your profile. Manage visitor chat and access from your Profile Agent dashboard.</p>
        <a class="profile-agent-panel-action" href="<?= e(url('/profile-agent.php')) ?>">Manage Profile Agent</a>
      <?php else: ?>
        <div class="profile-agent-live-choice" data-profile-live-choice>
          <label><input type="checkbox" data-profile-live-chat disabled><span>Request live text chat with <strong data-profile-owner-name><?= e($displayName) ?></strong></span></label>
          <small data-profile-live-availability role="status">Checking live chat availability…</small>
          <button type="button" data-profile-end-live hidden>Return to Agent chat</button>
        </div>
        <div data-profile-chat-voice-settings></div>
        <p data-profile-agent-disclosure>Profile Agent replies use information approved for this profile. The owner can accept a request to chat directly.</p>
      <?php endif; ?>
    </section>
    <section class="profile-agent-panel" id="profileAttachmentHelp" data-profile-attachment-help aria-labelledby="profileAttachmentHelpTitle" hidden>
      <h2 id="profileAttachmentHelpTitle" data-profile-attachment-help-title tabindex="-1">Sharing images and files</h2>
      <p data-profile-attachment-help-message role="status"></p>
      <div class="profile-agent-panel-actions">
        <button type="button" class="profile-agent-panel-action" data-profile-image-edit-open aria-controls="profileImageEditPanel" hidden>Edit photo with AI</button>
        <button type="button" class="profile-agent-panel-action" data-profile-image-share-owner hidden>Share image with owner</button>
        <button type="button" class="profile-agent-panel-action" data-profile-attachment-help-options hidden>Open chat options</button>
        <button type="button" class="profile-agent-panel-action" data-profile-attachment-help-close>Back to conversation</button>
      </div>
    </section>
    <footer class="profile-agent-footer">
      <form class="profile-agent-compose"<?= $chatPreview ? ' data-profile-chat-preview' : '' ?>>
        <textarea maxlength="2000" rows="2" placeholder="<?= $chatPreview ? 'Select a reference image to generate privately…' : 'Message…' ?>" aria-label="<?= $chatPreview ? 'Describe an image to generate privately' : 'Message Profile Agent' ?>"></textarea>
        <div class="profile-agent-attachments" data-profile-chat-attachments></div>
        <div class="profile-agent-toolbar" role="group" aria-label="Chat actions">
          <button type="button" data-profile-chat-add-image aria-label="Add image" title="Add image" aria-controls="profileAttachmentHelp" aria-expanded="false"><svg viewBox="0 0 24 24" aria-hidden="true"><rect x="3" y="3" width="18" height="18" rx="3"/><path d="m3 16 5-5 4 4 3-3 6 6"/><circle cx="15.5" cy="8.5" r="1"/></svg></button>
          <button type="button" data-profile-chat-add-file aria-label="Add file" title="Add file" aria-controls="profileAttachmentHelp" aria-expanded="false"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="m21 11-8 8a5 5 0 0 1-7-7l8-8a3 3 0 0 1 4 4l-8 8a1 1 0 0 1-2-2l7-7"/></svg></button>
          <button type="button" data-profile-chat-options-toggle aria-label="Chat options" title="Chat options" aria-controls="profileChatOptions" aria-expanded="false"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M21 11.5a8.5 8.5 0 0 1-8.5 8.5H4l1.7-3.7A8.5 8.5 0 1 1 21 11.5Z"/><path d="M9 12h6"/></svg></button>
          <button type="submit" class="profile-agent-send" title="Send"<?= $chatPreview ? ' disabled' : '' ?>><svg viewBox="0 0 24 24" aria-hidden="true"><path d="m22 2-7 20-4-9-9-4 20-7ZM22 2 11 13"/></svg><span class="profile-agent-visually-hidden" data-profile-send-label>Send</span></button>
          <button type="button" data-profile-chat-settings-toggle aria-label="Chat settings" title="Chat settings" aria-controls="profileChatSettings" aria-expanded="false"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="m9 3-.5 2.4-2 .9-2-.9-2 3.4 1.6 1.7v2.4L2.5 14l2 3.5 2.1-.7 2 .9.4 2.3h4l.4-2.3 2-.9 2.2.7 2-3.5-1.7-1.1v-2.4l1.6-1.7-2-3.4-2 .9-2-.9L13 3Z"/><circle cx="11" cy="11.5" r="3"/></svg></button>
        </div>
        <div class="profile-agent-status" data-profile-agent-status role="status"><?= $chatPreview ? 'Owner preview · Select a reference image to generate privately. Visitor messaging is off.' : '' ?></div>
      </form>
    </footer>
  </section>
  <button type="button" class="profile-agent-launcher" data-open-profile-agent aria-controls="profileAgentShell" aria-expanded="false"><span class="vp3-public-orb" data-vp3-public-orb data-orb-shape="<?= e($profileOrbShape) ?>"<?= $isOwner ? ' data-vp3-orb-personal' : '' ?> aria-hidden="true"></span><span>Ask <?= e((string)$agent['display_name']) ?></span></button>
</div>
<?php endif; ?>
<script>
window.STONEFELLOW_PROFILE_AGENT={username:<?= json_encode($username,JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE|JSON_HEX_TAG|JSON_HEX_AMP|JSON_HEX_APOS|JSON_HEX_QUOT) ?>,endpoint:<?= json_encode(url('/api/profile-agent.php'),JSON_UNESCAPED_SLASHES) ?>,callEndpoint:<?= json_encode(url('/api/profile-calls-pa3c.php'),JSON_UNESCAPED_SLASHES) ?>,speechEndpoint:<?= json_encode(url('/api/profile-speech-pa4a.php'),JSON_UNESCAPED_SLASHES) ?>,callOwnerName:<?= json_encode($displayName,JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE|JSON_HEX_TAG|JSON_HEX_AMP|JSON_HEX_APOS|JSON_HEX_QUOT) ?>,profileToken:<?= json_encode($profileToken,JSON_UNESCAPED_SLASHES) ?>,conversationNamespace:<?= json_encode($conversationNamespace,JSON_UNESCAPED_SLASHES) ?>,agentName:<?= json_encode((string)($agent['display_name']??''),JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE|JSON_HEX_TAG|JSON_HEX_AMP|JSON_HEX_APOS|JSON_HEX_QUOT) ?>,ownerName:<?= json_encode($displayName,JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE|JSON_HEX_TAG|JSON_HEX_AMP|JSON_HEX_APOS|JSON_HEX_QUOT) ?>,greeting:<?= json_encode($agentGreeting,JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE|JSON_HEX_TAG|JSON_HEX_AMP|JSON_HEX_APOS|JSON_HEX_QUOT) ?>};
<?php if($agent&&!$chatPreview): ?>
window.STONEFELLOW_PROFILE_AGENT.checkoutEndpoint=<?= json_encode(url('/api/profile-conversation-checkout-pa5.php'),JSON_UNESCAPED_SLASHES) ?>;
window.STONEFELLOW_PROFILE_AGENT.checkoutAvailable=<?= json_encode($checkoutAvailable) ?>;
<?php endif; ?>
window.STONEFELLOW_PROFILE_AGENT.imageSettingsUrl=<?= json_encode(url('/profile-agent.php?tab=agent'),JSON_UNESCAPED_SLASHES) ?>;
<?php if($chatPreview&&$agent): ?>
window.STONEFELLOW_PROFILE_AGENT.ownerImage={
  endpoint:<?= json_encode(url('/api/media-library-image-v1.php'),JSON_UNESCAPED_SLASHES) ?>,
  csrf_token:<?= json_encode(csrf_token(),JSON_UNESCAPED_SLASHES) ?>,
  owner_key:<?= json_encode((string)(int)$viewer['id'],JSON_UNESCAPED_SLASHES) ?>,
  library_url:<?= json_encode(url('/media-library.php'),JSON_UNESCAPED_SLASHES) ?>
};
<?php endif; ?>
const profileTabButtons=[...document.querySelectorAll('[data-profile-tab]')];
for(const tab of profileTabButtons){
  const panel=document.querySelector('[data-profile-panel="'+tab.dataset.profileTab+'"]');
  tab.id='profileTab-'+tab.dataset.profileTab;
  if(panel){panel.id='profilePanel-'+tab.dataset.profileTab;panel.setAttribute('role','tabpanel');panel.setAttribute('aria-labelledby',tab.id);tab.setAttribute('aria-controls',panel.id);}
  tab.addEventListener('click',()=>{const key=tab.dataset.profileTab;profileTabButtons.forEach(t=>{t.setAttribute('aria-selected',String(t===tab));t.tabIndex=t===tab?0:-1;});document.querySelectorAll('[data-profile-panel]').forEach(p=>p.hidden=p.dataset.profilePanel!==key);});
  tab.addEventListener('keydown',event=>{
    const index=profileTabButtons.indexOf(tab);let next=index;
    if(event.key==='ArrowRight')next=(index+1)%profileTabButtons.length;
    else if(event.key==='ArrowLeft')next=(index-1+profileTabButtons.length)%profileTabButtons.length;
    else if(event.key==='Home')next=0;
    else if(event.key==='End')next=profileTabButtons.length-1;
    else return;
    event.preventDefault();profileTabButtons[next].click();profileTabButtons[next].focus();
  });
}
const openProfileHashTab=()=>{if(window.location.hash==='#canvases'){const tab=document.querySelector('[data-profile-tab="canvases"]');tab?.click();if(tab)requestAnimationFrame(()=>tab.scrollIntoView({block:'nearest'}));}};
openProfileHashTab();window.addEventListener('hashchange',openProfileHashTab);
const promotionAnchor=/^#product-promotion-[a-f0-9]{32}$/.test(window.location.hash)?document.getElementById(window.location.hash.slice(1)):null;
if(promotionAnchor){
  document.querySelector('[data-profile-tab="products"]')?.click();
  requestAnimationFrame(()=>promotionAnchor.scrollIntoView({block:'nearest'}));
}
for(const image of document.querySelectorAll('.profile-product-promotions img')){
  const remove=()=>image.closest('[data-profile-product-promotion]')?.remove();
  image.addEventListener('error',remove,{once:true});
  if(image.complete&&!image.naturalWidth)remove();
}
const profileAgentShell=document.getElementById('profileAgentShell');
const profileAgentLauncher=document.querySelector('[data-open-profile-agent]');
const profileAgentClose=document.querySelector('[data-close-profile-agent]');
function setProfileAgentOpen(open){if(!profileAgentShell||!profileAgentLauncher)return;profileAgentShell.hidden=!open;profileAgentLauncher.setAttribute('aria-expanded',String(open));window.dispatchEvent(new CustomEvent('vp3:profile-agent-visibility',{detail:{open}}));if(open){(profileAgentShell.querySelector('textarea:not(:disabled)')||profileAgentClose)?.focus();window.dispatchEvent(new CustomEvent('vp3:profile-agent-open'));}else{profileAgentLauncher.focus();}}
profileAgentLauncher?.addEventListener('click',()=>setProfileAgentOpen(profileAgentShell?.hidden!==false));
profileAgentClose?.addEventListener('click',()=>setProfileAgentOpen(false));
document.addEventListener('keydown',event=>{if(event.key==='Escape'&&profileAgentShell&&!profileAgentShell.hidden)setProfileAgentOpen(false);});
const webmcpResumeBox=document.querySelector('[data-profile-webmcp-resume]');
const webmcpResumeText=document.querySelector('[data-profile-webmcp-resume-text]');
const webmcpResumeContinue=document.querySelector('[data-profile-webmcp-resume-continue]');
const webmcpReturn=document.querySelector('[data-profile-webmcp-return]');
let webmcpResumeDetail=null;
document.addEventListener('vp3:webmcp-resume',event=>{
  const detail=event.detail||{};if(detail.contract!=='vp3.webmcp.resume.v1')return;
  webmcpResumeDetail=detail;
  const caps=Array.isArray(detail.recommended_capabilities)?detail.recommended_capabilities:[];
  const cap=caps[0]||'profile';
  const tabMap={booking:'booking',commerce:'products',campaigns:'campaigns'};
  const tab=tabMap[cap]?document.querySelector('[data-profile-tab="'+tabMap[cap]+'"]'):null;
  tab?.click();
  if(webmcpResumeText)webmcpResumeText.textContent=detail.goal?(' '+detail.goal):(' Resume '+cap+'.');
  if(webmcpResumeBox)webmcpResumeBox.hidden=false;
});
webmcpResumeContinue?.addEventListener('click',()=>{
  if(!webmcpResumeDetail)return;
  webmcpResumeContinue.disabled=true;
  document.dispatchEvent(new CustomEvent('vp3:webmcp-resume-continue',{detail:webmcpResumeDetail}));
});
document.addEventListener('vp3:webmcp-resume-result',event=>{
  const result=event.detail||{};
  if(webmcpResumeText)webmcpResumeText.textContent=result.ok?' Ready to continue on this Profile.':' The resumed capability could not be loaded.';
  if(webmcpResumeContinue)webmcpResumeContinue.hidden=true;
});
document.addEventListener('vp3:webmcp-return-ready',event=>{
  const detail=event.detail||{};if(detail.contract!=='vp3.webmcp.return.v1')return;
  if(webmcpResumeText)webmcpResumeText.textContent=' '+String(detail.status_text||'Profile action status updated.');
  if(webmcpReturn&&detail.return_path){webmcpReturn.href=String(detail.return_path);webmcpReturn.hidden=false;}
});
</script>
<?php if($webmcpManifest&&$webmcpSessionProof): ?>
<script>
window.VP3_PROFILE_WEBMCP={
  manifest:<?= json_encode($webmcpManifest,JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE|JSON_HEX_TAG|JSON_HEX_AMP|JSON_HEX_APOS|JSON_HEX_QUOT) ?>,
  endpoint:<?= json_encode(url('/api/profile-webmcp-v100.php'),JSON_UNESCAPED_SLASHES) ?>,
  continuityEndpoint:<?= json_encode(url('/api/profile-webmcp-continuity-v195.php'),JSON_UNESCAPED_SLASHES) ?>,
  sessionProof:<?= json_encode($webmcpSessionProof,JSON_UNESCAPED_SLASHES) ?>,
  resume:<?= json_encode($webmcpResume,JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE|JSON_HEX_TAG|JSON_HEX_AMP|JSON_HEX_APOS|JSON_HEX_QUOT) ?>
};
</script>
<script type="module" src="<?= e(url('/profile-webmcp-v100.js?v=profile-checkout-pa2-20261103-'.substr(hash_file('sha256',__DIR__.'/profile-webmcp-v100.js'),0,12))) ?>"></script>
<?php endif; ?>
<?php if($viewer&&!$profileCanvasMode): ?><script src="<?= e(url('/member-shell-v77.js?v=universal-member-header-20260905')) ?>"></script><?php endif; ?>
<?php if($agent): ?>
<script src="<?= e(url('/agent-orb-particles.js?v='.substr(hash_file('sha256',__DIR__.'/agent-orb-particles.js'),0,12))) ?>" defer></script>
<?php endif; ?>
<?php if($agent): ?>
<link rel="stylesheet" href="<?= e(url('/profile-phone-v1.css?v='.substr(hash_file('sha256',__DIR__.'/profile-phone-v1.css'),0,12))) ?>">
<script>Object.assign(window.STONEFELLOW_PROFILE_AGENT,{phoneEndpoint:<?= json_encode(url('/api/profile-phone-v1.php'),JSON_HEX_TAG|JSON_HEX_AMP|JSON_HEX_APOS|JSON_HEX_QUOT) ?>,phoneSettingsUrl:<?= json_encode($chatPreview?url('/profile-agent.php?tab=agent'):null,JSON_HEX_TAG|JSON_HEX_AMP|JSON_HEX_APOS|JSON_HEX_QUOT) ?>,browserPhoneEndpoint:<?= json_encode(url('/api/profile-phone-browser-v1.php'),JSON_HEX_TAG|JSON_HEX_AMP|JSON_HEX_APOS|JSON_HEX_QUOT) ?>,phoneSdkUrl:<?= json_encode(url('/assets/twilio-voice-2.18.5.min.js'),JSON_HEX_TAG|JSON_HEX_AMP|JSON_HEX_APOS|JSON_HEX_QUOT) ?>,phoneSdkIntegrity:'sha384-LUG7DmzDPWNKRYoqyGpV4d/IByMLiya/oUhMSc/4/6hi0wbzO/8PffM4lzeFEYS8'});</script>
<script src="<?= e(url('/profile-phone-v1.js?v='.substr(hash_file('sha256',__DIR__.'/profile-phone-v1.js'),0,12))) ?>"></script>
<?php endif; ?>
<?php if($agent&&!$chatPreview): $profileCallsBuild='profile-calls-pa3c-'.substr(hash('sha256',hash_file('sha256',__DIR__.'/profile-calls-pa3c.js').hash_file('sha256',__DIR__.'/profile-calls-pa3c.css')),0,12); ?>
<link rel="stylesheet" href="<?= e(url('/profile-calls-pa3c.css?v='.$profileCallsBuild)) ?>">
<link rel="stylesheet" href="<?= e(url('/profile-speech-pa4a.css?v='.substr(hash_file('sha256',__DIR__.'/profile-speech-pa4a.css'),0,12))) ?>">
<script data-voice-capture-scope="<?= e($viewer?(string)(int)$viewer['id']:'guest') ?>" src="<?= e(url('/voice-lease-v122.js?v=interactive-capture-native-receiver-20261023')) ?>"></script>
<script src="<?= e(url('/profile-calls-pa3c.js?v='.$profileCallsBuild)) ?>"></script>
<script src="<?= e(url('/profile-conversation-checkout-pa5.js?v='.substr(hash_file('sha256',__DIR__.'/profile-conversation-checkout-pa5.js'),0,12))) ?>"></script>
<?php endif; ?>
<?php if($agent): ?>
<?php if($chatPreview): ?>
<script src="<?= e(url('/profile-image-owner-preview-v1.js?v='.substr(hash_file('sha256',__DIR__.'/profile-image-owner-preview-v1.js'),0,12))) ?>"></script>
<?php endif; ?>
<script src="<?= e(url('/profile-image-edits-v1.js?v='.substr(hash_file('sha256',__DIR__.'/profile-image-edits-v1.js'),0,12))) ?>"></script>
<link rel="stylesheet" href="<?= e(url('/profile-visitor-replies-v1.css?v='.substr(hash_file('sha256',__DIR__.'/profile-visitor-replies-v1.css'),0,12))) ?>">
<script src="<?= e(url('/profile-visitor-replies-v1.js?v='.substr(hash_file('sha256',__DIR__.'/profile-visitor-replies-v1.js'),0,12))) ?>"></script>
<script>Object.assign(window.STONEFELLOW_PROFILE_AGENT,{notificationPreferencesUrl:<?= json_encode(url('/notification-settings.php'),JSON_HEX_TAG|JSON_HEX_AMP|JSON_HEX_APOS|JSON_HEX_QUOT) ?>,returnConversationId:<?= (int)(is_scalar($_GET['profile_conversation']??null)?max(0,(int)$_GET['profile_conversation']):0) ?>,returnReplyMessageId:<?= (int)(is_scalar($_GET['profile_reply']??null)?max(0,(int)$_GET['profile_reply']):0) ?>});</script>
<script src="<?= e(url('/profile-agent.js?v=profile-direct-calls-pa3c-'.substr(hash_file('sha256',__DIR__.'/profile-agent.js'),0,12))) ?>"></script>
<?php endif; ?>
</body>
</html>
