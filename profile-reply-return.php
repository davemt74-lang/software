<?php
declare(strict_types=1);
require __DIR__.'/includes/bootstrap.php';
require_once __DIR__.'/includes/profile-visitor-replies-v1.php';

header('Cache-Control: private, no-store');
header('Referrer-Policy: no-referrer');
header('X-Content-Type-Options: nosniff');
header('X-Frame-Options: DENY');
header("Content-Security-Policy: default-src 'none'; script-src 'self'; style-src 'self'; connect-src 'self'; base-uri 'none'; frame-ancestors 'none'; form-action 'none'");
$method=strtoupper((string)($_SERVER['REQUEST_METHOD']??'GET'));
if(!in_array($method,['GET','HEAD'],true)){header('Allow: GET, HEAD');http_response_code(405);exit('Open the return link in your browser.');}
$username=is_string($_GET['u']??null)?profile_username_normalize($_GET['u']):'';
$pdo=db();$profile=$pdo&&$username!==''?profile_by_username($pdo,$username):null;
$ready=$profile&&!empty($profile['is_public'])&&!empty($profile['is_active'])&&!empty($profile['profile_agent_enabled'])
    &&$pdo&&vp3_profile_visitor_replies_ready_v1($pdo);
$viewer=current_user();$payload=null;
if($ready){
    $owner=(int)$profile['user_id'];
    $payload=['username'=>$username,'endpoint'=>url('/api/profile-agent.php'),
        'profile_token'=>profile_chat_token($owner),
        'conversation_namespace'=>profile_conversation_browser_namespace_v1($owner,(int)($viewer['id']??0)),
        'profile_path'=>url('/profile.php')];
}else http_response_code(404);
$profileUrl=$profile?url('/profile.php?username='.rawurlencode($username)):url('/');
?>
<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<meta name="referrer" content="no-referrer">
<title>Return to your conversation</title>
<link rel="stylesheet" href="<?= e(url('/profile-reply-return-v1.css?v='.substr(hash_file('sha256',__DIR__.'/profile-reply-return-v1.css'),0,12))) ?>">
</head>
<body>
<main class="reply-return">
    <p class="reply-return-eyebrow">Profile conversation</p>
    <h1><?= $ready?'Return to your conversation':'This conversation is unavailable' ?></h1>
    <p><?= $ready?'Open your conversation in this browser to see the replies and images, or continue chatting. A verification link also confirms your email for reply notifications.':'The Profile may be unavailable, or this installation may need an update.' ?></p>
    <?php if($ready): ?>
    <button type="button" id="replyReturnOpen" disabled>Open conversation</button>
    <p id="replyReturnStatus" role="status" aria-live="polite">Checking your return link…</p>
    <noscript><p>Enable JavaScript to open this conversation securely.</p></noscript>
    <script type="application/json" id="replyReturnConfig"><?= json_encode($payload,JSON_HEX_TAG|JSON_HEX_AMP|JSON_HEX_APOS|JSON_HEX_QUOT|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR) ?></script>
    <script src="<?= e(url('/profile-reply-return-v1.js?v='.substr(hash_file('sha256',__DIR__.'/profile-reply-return-v1.js'),0,12))) ?>" defer></script>
    <?php endif; ?>
    <a href="<?= e($profileUrl) ?>" rel="noreferrer">Visit Profile</a>
</main>
</body>
</html>
