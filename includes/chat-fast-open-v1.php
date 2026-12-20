<?php
declare(strict_types=1);

/**
 * Until history starts, avoid a separate network dependency for every tiny
 * adapter. Keep currentScript attributes and execution order intact. Only
 * embed trusted, fixed local files in the already private Chat document.
 */
function vp3_chat_fast_open_v1(string $html):string
{
    $scripts=['agent-image-concept-controls.js','assets/js/music-listening-v1.js','phone-chat-owner-reply-v1.js',
        'phone-media-review-owner-v1.js','ad-offer-chat.js','page-navigation-v1.js',
        'chat-connection-diagnostics-v1.js','chat-startup-requests-v1.js','chat-voice-diagnostics-v1.js'];
    $styles=['chat-media-v86.css','chat-media-v91.css','chat-media-v93.css','agent-proactive-v93.css',
        'chat-v97.css','chat-v100.css','assets/css/music-song-metadata-form-v1.css','phone-media-review-v1.css'];
    $styles=[...$styles,'site-branding.css','homeserver-vp3.css','agent-policy-v035.css','coding-canvas-sidebar-v1.css',
        'chat-coding-canvas-v1.css','profile-commerce-products-shell-v1310.css','member-agent-voice-menu.css',
        'coding-canvas-image-gallery-v1.css','footer-media-v1.css','chat-youtube-v1.css','agent-orb.css',
        'agent-orb-particles.css','chat-notifications-drawer-v240.css','agent-top-of-mind-v1.css',
        'agent-activity-hub-v1.css','agent-email-call-settings-v1.css','task-workspace-v1.css','video-rough-cut-v1.css',
        'participant-updates-v1.css','agent-page-engagement-v1.css',
        'agent-eyes-photoshoot.css','agent-motion-v1.css','chat-voice-enrollment-v1.css'];
    // The footer and the full Chat template both supply these singleton
    // assets. Keep the first execution and the final CSS cascade position.
    $single=['companion-remote-host.js','agent-top-of-mind-v1.js','agent-image-concept-controls.js',
        'hardware-store-dispatch-v4.js','chat-soundcheck.js','voice-lease-v122.js'];
    $cascade=['chat-header-ui.css','agent-top-of-mind-v1.css','chat-notifications-drawer-v240.css',
        'hardware-store-dispatch-v4.css','chat-youtube-v1.css'];
    $seen=$last=[];
    foreach($single as $file)$seen[parse_url(url('/'.$file),PHP_URL_PATH)]=false;
    foreach($cascade as $file){
        $path=parse_url(url('/'.$file),PHP_URL_PATH);
        $last[$path]=strrpos($html,'href="'.url('/'.$file).'?');
    }
    $critical=[];
    foreach(['chat-sidebar-unread-v1.css','agent-composer-v1.css','chat-rail-controls-v132.css'] as $file){
        $critical[parse_url(url('/'.$file),PHP_URL_PATH)]=$file;
    }
    $sources=[];
    foreach($scripts as $file)$sources[parse_url(url('/'.$file),PHP_URL_PATH)]=$file;
    $optional=[];
    foreach($styles as $file)$optional[parse_url(url('/'.$file),PHP_URL_PATH)]=true;
    $main=parse_url(url('/chat.js'),PHP_URL_PATH);
    $youtube=parse_url(url('/chat-youtube-v1.js'),PHP_URL_PATH);
    $hasChatYoutube=str_contains($html,'<script src="'.url('/chat-youtube-v1.js').'?');
    return preg_replace_callback('~<script\b([^<>]*?) src="([^"]+)"([^<>]*)></script>|<link rel="stylesheet"[^<>]*? href="([^"]+)">~i',
        static function(array $m)use($sources,$optional,$critical,$main,&$seen,$last,$youtube,$hasChatYoutube):string{
            $end=$m[0][1]+strlen($m[0][0]);
            $m=array_column($m,0);
            if(isset($m[4])){
                $path=parse_url($m[4],PHP_URL_PATH);
                if(($last[$path]??0)>$end)return '';
                if(isset($critical[$path])){
                    $file=dirname(__DIR__).'/'.$critical[$path];
                    $css=is_readable($file)?file_get_contents($file):false;
                    if($css&&stripos($css,'</style')===false)return '<style data-chat-style="'.$critical[$path].'">'.$css.'</style>';
                }
                if(!isset($optional[$path]))return $m[0];
                return '<link media="print" onload="this.media=\'all\'" '.substr($m[0],6);
            }
            $path=parse_url($m[2],PHP_URL_PATH);
            if($hasChatYoutube&&$path===$youtube&&str_contains($m[0],' defer'))return '';
            if(isset($seen[$path])){
                if($seen[$path])return '';
                $seen[$path]=true;
            }
            if($path===$main)return '<script fetchpriority="high" '.substr($m[0],8);
            if(!isset($sources[$path])||preg_match('/\b(?:async|defer|type)\b/i',$m[1].$m[3]))return $m[0];
            $file=dirname(__DIR__).'/'.$sources[$path];
            $body=is_readable($file)?file_get_contents($file):false;
            if(!$body||stripos($body,'</script')!==false)return $m[0];
            return '<script'.$m[1].' data-chat-embedded="'.$sources[$path].'"'.$m[3].'>'.$body."\n</script>";
        },$html,-1,$count,PREG_OFFSET_CAPTURE)??$html;
}

/** The read-only dashboard opens from Chat even when the host stops serving new requests.
 * Use the same ES module as the standalone route. Load optional 3D assets on demand.
 */
function vp3_chat_ddd_assets_v1():string
{
    $assets=[];
    foreach(['chat-ddd-live-v1.css','chat-ddd-icons-v1.js','chat-ddd-live-v1.js'] as $name){
        $path=dirname(__DIR__).'/'.$name;
        $body=is_readable($path)?file_get_contents($path):false;
        if(!$body || preg_match('~</(?:style|script|template)~i',$body))return '';
        $assets[]=$body;
    }
    [$css,$icons,$dashboard]=$assets;
    return '<template id="vp3-ddd-style"><style>'.$css.'</style></template>'
        .'<script type="module" async data-ddd-embedded>'."\n".$icons."\n"
        .'import.meta.dddAssets={icons,base:window.VP3_COGNITIVE_PRESENTATION_V510.debugCanvas};'."\n"
        .$dashboard."\n".<<<'JS'
window.VP3BundledDDD=Object.freeze({
  mount(panel,options){
    const template=document.getElementById('vp3-ddd-style');
    if(template){
      document.head.append(template.content.cloneNode(true));
      template.remove();
    }
    return mount(panel,options);
  }
});
</script>
JS;
}
