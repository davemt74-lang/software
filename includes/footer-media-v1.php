<?php
declare(strict_types=1);

/** Media controls reuse the current private account and existing universal footer. */
function vp3_footer_media_assets_v1(array $user): string
{
    if(!empty($GLOBALS['VP3_FOOTER_MEDIA_ASSETS_V1'])||(int)($user['id']??0)<1
        ||!has_permission('chat.access',$user)||!has_permission('account.access',$user)
        ||(function_exists('vp3_participant_scope_v1')&&vp3_participant_scope_v1()!==null))return '';
    require_once __DIR__.'/agent-catch-up-v1.php';
    $root=dirname(__DIR__);foreach(['footer-media-v1.js','footer-media-v1.css','chat-youtube-v1.js','chat-youtube-v1.css','phone-camera-receiver-v1.js','phone-camera-ice-v1.js','phone-recording-chat-owner-v1.js'] as $file)if(!is_readable($root.'/'.$file))return '';
    $GLOBALS['VP3_FOOTER_MEDIA_ASSETS_V1']=true;
    $asset=static fn(string $name):string=>url('/'.$name.'?v='.substr(hash_file('sha256',$root.'/'.$name),0,12));
    $config=['owner_id'=>(int)$user['id'],'csrf'=>csrf_token(),'binding'=>vp3_catch_up_page_binding_v1($user),
        'youtube_endpoint'=>url('/api/chat-youtube-playback-v1.php'),'camera_endpoint'=>url('/api/phone-camera-v1.php'),
        'youtube_script'=>$asset('chat-youtube-v1.js'),'camera_receiver'=>$asset('phone-camera-receiver-v1.js'),
        'camera_ice'=>$asset('phone-camera-ice-v1.js'),'camera_recording'=>$asset('phone-recording-chat-owner-v1.js')];
    return '<link rel="stylesheet" href="'.e($asset('footer-media-v1.css')).'">'
        .'<link rel="stylesheet" href="'.e($asset('chat-youtube-v1.css')).'">'
        .'<script>window.VP3_FOOTER_MEDIA_V1='.json_encode($config,JSON_THROW_ON_ERROR|JSON_HEX_TAG|JSON_HEX_AMP|JSON_HEX_APOS|JSON_HEX_QUOT|JSON_UNESCAPED_SLASHES).';'
        .'window.VP3_YOUTUBE_PLAYBACK_V1??='.json_encode(['ownerId'=>(int)$user['id'],'endpoint'=>$config['youtube_endpoint'],'csrf'=>$config['csrf'],
            'connections'=>url('/connections.php?app=youtube#connections-app-youtube')],JSON_THROW_ON_ERROR|JSON_HEX_TAG|JSON_HEX_AMP|JSON_HEX_APOS|JSON_HEX_QUOT|JSON_UNESCAPED_SLASHES).';</script>'
        .'<script src="'.e($asset('companion-remote-host.js')).'" defer></script>'
        .'<script src="'.e($asset('footer-media-v1.js')).'" defer></script><script src="'.e($asset('chat-youtube-v1.js')).'" defer></script>';
}
