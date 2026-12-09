<?php
declare(strict_types=1);
function vp3_production_email_runtime_v1(array $user,string $binding): string
{
    $root=dirname(__DIR__);$asset=static fn(string $file):string=>e(url('/'.$file.'?v='.substr(hash_file('sha256',$root.'/'.$file),0,12)));
    $cfg=['endpoint'=>url('/api/production-desk-v1.php'),'deskUrl'=>url('/production-desk.php'),'captureEndpoint'=>url('/api/productions-v1.php'),'csrf'=>csrf_token(),'binding'=>$binding,'ownerKey'=>(string)$user['id']];
    return '<link rel="stylesheet" href="'.$asset('production-email-v1.css').'">'
        .'<link rel="stylesheet" href="'.$asset('production-task-queue-v1.css').'">'
        .'<link rel="stylesheet" href="'.$asset('production-review-inbox-v1.css').'">'
        .'<script>window.VP3_PRODUCTION_EMAIL_V1='.json_encode($cfg,JSON_HEX_TAG|JSON_HEX_AMP|JSON_HEX_APOS|JSON_HEX_QUOT|JSON_UNESCAPED_SLASHES).';</script>'
        .'<script src="'.$asset('production-email-v1.js').'" defer></script>'
        .'<script src="'.$asset('production-task-queue-v1.js').'" defer></script>'
        .'<script src="'.$asset('production-review-inbox-v1.js').'" defer></script>'
        .'<link rel="stylesheet" href="'.$asset('production-specialist-v1.css').'">'
        .'<script src="'.$asset('chat-soundcheck.js').'" defer></script>'
        .'<script src="'.$asset('production-pickup.js').'" defer></script>'
        .'<script src="'.$asset('production-take-history.js').'" defer></script>'
        .'<script src="'.$asset('production-shot-match.js').'" defer></script>'
        .'<script src="'.$asset('production-specialist-v1.js').'" defer></script>';
}
