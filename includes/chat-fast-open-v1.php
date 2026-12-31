<?php
declare(strict_types=1);

/** Start only an ordinary Main Feed read. The Chat controller must claim
 * the exact same request before it can render any response. */
function vp3_chat_early_feed_v1(string $html,string $endpoint,int $owner,int $agent,int $feed,string $binding,string $csrf):string
{
    $head=strpos($html,'<head>');
    if($head===false||$owner<=0||$feed<=0||$binding===''||$csrf==='')return $html;
    $args=json_encode([$endpoint,$owner,$agent,$feed,$binding,$csrf],JSON_HEX_TAG|JSON_HEX_AMP|JSON_HEX_QUOT|JSON_HEX_APOS|JSON_UNESCAPED_SLASHES);
    if(!$args)return $html;
    $start=<<<'JS'
<script data-main-feed-start>
(([endpoint,owner,agent,id,binding,csrf])=>{
  if(location.search||location.hash||window.VP3TakeOpeningFeed||new URL(endpoint,location.href).origin!==location.origin)return;
  try{
    const scope=owner+':'+agent;
    if(JSON.parse(sessionStorage.getItem('vp3:chat:drafts:'+scope)||'{}')[id])return;
    const slow=JSON.parse(sessionStorage.getItem('vp3:chat:active:'+scope+':slow-open')||'null');
    if(slow?.id===id&&slow.until>Date.now())return;
  }catch{return}
  const body=JSON.stringify({action:'load',defer_briefs:true,defer_findings:true,start_main_feed:true,conversation_id:id,csrf_token:csrf});
  const controller=new AbortController();
  const request=fetch(endpoint,{method:'POST',priority:'high',credentials:'same-origin',signal:controller.signal,body,
    headers:{'Content-Type':'application/json','X-VP3-Working-Attention':binding}});
  request.catch(()=>{}); // The existing error handler takes over when claimed.
  const discard=()=>{cleanup();controller.abort()};
  function cleanup(){
    clearTimeout(deadline);
    window.removeEventListener('pagehide',discard);
    window.removeEventListener('vp3:participant-selection-changed',discard);
    delete window.VP3TakeOpeningFeed;
  }
  const deadline=setTimeout(discard,12000);
  window.addEventListener('pagehide',discard,{once:true});
  window.addEventListener('vp3:participant-selection-changed',discard,{once:true});
  window.VP3TakeOpeningFeed=(cfg,options)=>{
    if(cfg!==window.STONEFELLOW_CHAT||Number(cfg.userId)!==owner||Number(cfg.agentId||0)!==agent||
      cfg.endpoint!==endpoint||cfg.workingAttentionBinding!==binding||cfg.csrf!==csrf||
      options.body!==body||options.signal.aborted||window.VP3ParticipantContinuity?.selectedContext?.()){
      discard();return null;
    }
    cleanup();
    options.signal.addEventListener('abort',()=>controller.abort(),{once:true});
    return request;
  };
})(
JS;
    return substr_replace($html,$start.$args.');</script>',$head+6,0);
}

/**
 * Until history starts, avoid a separate network dependency for every tiny
 * adapter. Keep currentScript attributes and execution order intact. Only
 * embed trusted, fixed local files in the already private Chat document.
 */
function vp3_chat_fast_open_v1(string $html):string
{
    // Preserve the parser position of Chat and its two initial styles. No
    // separate download may hold the composer, header and rail behind it.
    $scripts=['chat.js','music-hosting-chat-v1.js','member-agent-voice-menu.js','agent-image-concept-controls.js','assets/js/music-listening-v1.js','phone-chat-owner-reply-v1.js',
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
    // None of these specialist panels is open when Main Feed paints. Keep
    // the original URLs and cascade slots, without blocking the composer,
    // history or the page load event on their individual stylesheets.
    $styles=[...$styles,'hardware-builds-production-v3.css','hardware-builds-cost-v2.css',
        'hardware-builds-lab-v1.css','hardware-builds-v1.css','hardware-store-v1.css','hardware-store-sales-v7.css',
        'hardware-owned-v1.css','hardware-device-v1.css','hardware-store-dispatch-v4.css',
        'chat-marketing-workspace-v1.css','chat-marketing-editor-v1.css','chat-marketing-canvas-link-v1.css',
        'chat-marketing-product-media-v1.css','chat-marketing-activation-v1.css','production-email-v1.css',
        'production-task-queue-v1.css','production-review-inbox-v1.css','production-specialist-v1.css',
        'production-video-v1.css','chat-try-on.css','chat-image-studio-v1.css','media-library-picker-v1.css',
        'profile-agent-analytics.css','profile-specialist-workspace-v1.css','chat-settings-v237.css',
        'chat-specialist-management-v1.css','specialist-usage-v1.css','chat-initiative-workbench-v1.css',
        'email-writing-preferences-v1.css','chat-email-composer-v1.css',
        'assets/css/music-discovery-v1.css','assets/css/music-history-v1.css','assets/css/music-preferences-v1.css',
        'assets/css/music-session-v1.css','chat-music-performance-v1.css','chat-image-composer-v1.css',
        'agent-education-v1.css','agent-discovery-v1.css','chat-media-research-v1.css','chat-source-commands-v1.css',
        'chat-github-watches-v1.css','github-releases-v1.css','chat-media-commands-v1.css','chat-task-notes-v1.css',
        'chat-screen-insights-v1.css','gmail-documents-v1.css','gmail-email-display-v1.css','gmail-email-capture-v1.css',
        'chat-gmail-capture-v1.css','chat-email-followthrough-v1.css','chat-email-v1.css'];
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
    foreach(['chat.css','music-hosting-chat-v1.css','agent-ui-v034.css','chat-sidebar-unread-v1.css','agent-composer-v1.css','chat-rail-controls-v132.css',
        'chat-message-unread-v1.css','chat-browser-context-v2130.css','profile-owner-reply-status-v1.css',
        'phone-camera-chat-preview-v1.css','chat-browser-research-v1.css','call-image-followups-v1.css'] as $file){
        $critical[parse_url(url('/'.$file),PHP_URL_PATH)]=$file;
    }
    $sources=[];
    foreach($scripts as $file)$sources[parse_url(url('/'.$file),PHP_URL_PATH)]=$file;
    $optional=[];
    foreach($styles as $file)$optional[parse_url(url('/'.$file),PHP_URL_PATH)]=true;
    // Leave network slots for saved history, the composer and the first
    // activity check. Keep deferred modules in their original execution order.
    $secondary=[];
    foreach(['chat-email-composer-v1.js','chat-email-followthrough-v1.js','gmail-email-display-v1.js',
        'gmail-inbox-initial-v1.js','gmail-email-capture-v1.js','chat-gmail-capture-v1.js','gmail-documents-v1.js',
        'chat-email-v1.js','email-writing-preferences-v1.js','chat-agent-development-v1.js',
        'production-video-v1.js','production-shot-match.js','production-specialist-v1.js'] as $file)
        $secondary[parse_url(url('/'.$file),PHP_URL_PATH)]=true;
    $youtube=parse_url(url('/chat-youtube-v1.js'),PHP_URL_PATH);
    $hasChatYoutube=str_contains($html,'<script src="'.url('/chat-youtube-v1.js').'?');
    // Self-initializing optional panels, in dependency order. Keep scripts
    // needed by the composer, identity, calls and restored Chat in place.
    $panels=[];
    foreach(['chat-marketing-creative-render-v1.js','chat-marketing-canvas-v1.js','chat-initiative-workbench-v1.js',
        'chat-marketing-followthrough-v1.js','chat-marketing-workspace-v1.js','chat-marketing-editor-v1.js',
        'chat-marketing-canvas-link-v1.js','chat-marketing-product-media-v1.js','chat-marketing-activation-v1.js'] as $file)
        $panels[url('/'.$file)]=true;
    $lateStyles=[];$latePlayer='';$latePanels=[];
    $out=preg_replace_callback('~<script\b([^<>]*?) src="([^"]+)"([^<>]*)></script>|<link rel="stylesheet"[^<>]*? href="([^"]+)">~i',
        static function(array $m)use($sources,$optional,$critical,$secondary,&$seen,$last,$youtube,$hasChatYoutube,&$lateStyles,&$latePlayer,$panels,&$latePanels):string{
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
                $lateStyles[]=html_entity_decode($m[4],ENT_QUOTES|ENT_HTML5,'UTF-8');
                return '<link rel="stylesheet" data-chat-later="'.(count($lateStyles)-1).'">';
            }
            $path=parse_url($m[2],PHP_URL_PATH);
            if($hasChatYoutube&&$path===$youtube&&str_contains($m[0],' defer'))return '';
            if($hasChatYoutube&&$path===$youtube&&str_starts_with($m[2],url('/chat-youtube-v1.js').'?')&&str_contains($m[3],' async')){
                $latePlayer=html_entity_decode($m[2],ENT_QUOTES|ENT_HTML5,'UTF-8');
                return '';
            }
            if(isset($seen[$path])){
                if($seen[$path])return '';
                $seen[$path]=true;
            }
            if(isset($panels[explode('?',$m[2],2)[0]])&&trim($m[1])===''&&trim($m[3])==='defer'){
                $latePanels[]=html_entity_decode($m[2],ENT_QUOTES|ENT_HTML5,'UTF-8');
                return '';
            }
            if(isset($secondary[$path])&&str_contains($m[0],' defer')&&!str_contains($m[0],'fetchpriority'))
                return '<script fetchpriority="low" '.substr($m[0],8);
            if(!isset($sources[$path])||preg_match('/\b(?:async|defer|type)\b/i',$m[1].$m[3]))return $m[0];
            $file=dirname(__DIR__).'/'.$sources[$path];
            $body=is_readable($file)?file_get_contents($file):false;
            if(!$body||stripos($body,'</script')!==false)return $m[0];
            return '<script'.$m[1].' data-chat-embedded="'.$sources[$path].'"'.$m[3].'>'.$body."\n</script>";
        },$html,-1,$count,PREG_OFFSET_CAPTURE);
    if($out===null)return $html;
    // Keep deferred modules in their original static tags. Routing them
    // through the PHP pool put DOMContentLoaded and the orb behind busy
    // database workers, even when the server had already sent the page.
    // Album art is cosmetic. Native lazy images cannot delay window.load.
    $out=preg_replace_callback('~<img\b[^<>]*\bsrc="[^"<>]*/media[.]php[?][^"<>]*"[^<>]*>~i',
        static fn($tag)=>preg_match('~\bloading=~i',$tag[0])?$tag[0]:'<img loading="lazy" decoding="async" '.substr($tag[0],5),
        $out)??$out;
    if(!$lateStyles&&$latePlayer===''&&!$latePanels)return $out;
    $end=strrpos($out,'</body>');
    if($end===false)return $html;
    $urls=json_encode([$lateStyles,$latePlayer,$latePanels],JSON_HEX_TAG|JSON_HEX_AMP|JSON_HEX_QUOT|JSON_HEX_APOS|JSON_UNESCAPED_SLASHES);
    if(!is_string($urls))return $html;
    // Print styles and async scripts also hold the load event. Keep each
    // stylesheet's cascade position, then attach the original trusted URLs.
    $later=<<<'JS'
<script data-chat-later-loader>
(([styles,player,panels])=>{
  let started=false;
  function attach(){
    if(started)return;
    started=true;clearTimeout(timer);
    for(const link of document.querySelectorAll('link[data-chat-later]')){
      const href=styles[Number(link.dataset.chatLater)];
      if(href)link.href=href;
    }
    if(panels.length){
      const pending=new Set(panels),failed=new Set();
      let notice;
      function status(){
        if(!pending.size&&!failed.size){notice?.remove();return;}
        if(!notice){
          notice=document.createElement('div');
          notice.setAttribute('role','status');
          notice.dataset.chatPanelStatus='marketing';
          notice.style.cssText='position:fixed;top:64px;right:12px;background:#142932;color:white;border-radius:8px;padding:10px;z-index:1005';
          document.body.append(notice);
        }
        notice.textContent=failed.size?'Some campaign tools failed to load. ':'Loading campaign tools…';
        if(failed.size){
          const button=document.createElement('button');
          button.type='button';button.textContent='Retry';
          button.onclick=()=>{for(const url of [...failed])load(url);status();};
          notice.append(button);
        }
      }
      function load(url){
        failed.delete(url);pending.add(url);
        const s=document.createElement('script');
        s.async=false;s.fetchPriority='low';s.src=url;
        s.onload=()=>{pending.delete(url);if(notice)status();};
        s.onerror=()=>{pending.delete(url);failed.add(url);s.remove();status();};
        document.head.append(s);
      }
      for(const url of panels)load(url);
      setTimeout(status,5000);
    }
    if(player){
      const script=document.createElement('script');
      script.async=true;script.src=player;document.head.append(script);
    }
  }
  // Don't strand the optional UI if an unrelated resource hangs.
  const timer=setTimeout(attach,8000);
  window.addEventListener('load',()=>setTimeout(attach,0),{once:true});
})(
JS;
    return substr_replace($out,$later.$urls.');</script>',$end,0);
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
    // Start page-local timing before the deferred Chat handlers run. Loading DDD stays optional.
    $path=dirname(__DIR__).'/chat-conversation-trace-v1.js';
    $trace=is_readable($path)?file_get_contents($path):false;
    $capture=$trace&&!preg_match('~</(?:style|script|template)~i',$trace)
        ?'<script data-conversation-trace>'.$trace.'</script>':'';
    return $capture.'<template id="vp3-ddd-style"><style>'.$css.'</style></template>'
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
