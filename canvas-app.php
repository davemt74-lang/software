<?php
declare(strict_types=1);
require __DIR__.'/includes/bootstrap.php';
require_once __DIR__.'/includes/coding-canvas-publishing-v1.php';
require_once __DIR__.'/includes/coding-canvas-public-view-v1.php';

if (session_status() === PHP_SESSION_ACTIVE) session_write_close();
header('Content-Type: text/html; charset=UTF-8');
header('Cache-Control: private, no-store');
header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: no-referrer');
header('X-Robots-Tag: noindex, nofollow');
header('Permissions-Policy: camera=(), microphone=(), geolocation=(), midi=(), payment=()');

// An opaque srcdoc inherits this policy as well as its own tighter policy.
$nonce=bin2hex(random_bytes(24));
header("Content-Security-Policy: default-src 'none'; script-src 'self' 'nonce-$nonce' blob:; style-src 'self' 'nonce-$nonce';"
    ." frame-src 'self'; worker-src blob:; connect-src 'none'; form-action 'none'; base-uri 'none'; object-src 'none'; frame-ancestors 'none'");

$error='';
$payload=null;
$title='Canvas app';
$slug=$_GET['app']??null;
$preview=$_GET['preview']??null;
$notice='';
try {
    $pdo=db();
    if(!$pdo)throw new RuntimeException('Canvas storage unavailable.');
    if ($preview !== null) {
        require_once __DIR__.'/includes/coding-canvas-jobs-v1.php';
        $user=current_user();
        $agent=filter_var($_GET['agent']??null,FILTER_VALIDATE_INT,['options'=>['min_range'=>0]]);
        $revision=filter_var($_GET['revision']??null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
        $id=$_GET['canvas']??null;
        if (!$user || !in_array($preview,['visitor','records'],true) || $agent===false || $revision===false || !is_string($id)) {
            throw new RuntimeException('Preview unavailable.',404);
        }
        $user=vp3_coding_canvas_scope_v1($pdo,$user,$agent,0);
        vp3_coding_canvas_authority_v1($pdo,$user,$agent,true);
        $canvas=vp3_coding_canvas_require_row_v1($pdo,(int)$user['id'],$agent,vp3_coding_canvas_id_v1($id));
        $title=$canvas['title'].' · Version '.$revision;
        if ($preview==='visitor') {
            $review=vp3_coding_canvas_publishing_source_v1($pdo,$canvas,$revision,true);
            if ($review['source']===null) throw new RuntimeException('Preview unavailable.',403);
            $view=vp3_public_canvas_payload_v1($pdo,$review['source']+['owner_user_id'=>(int)$user['id']]);
            $notice='Visitor preview · Only you can open this preview.';
        } else {
            require_once __DIR__.'/includes/coding-canvas-command-grants-v1.php';
            $settings=vp3_coding_canvas_command_settings_v1($pdo,$canvas);
            if (!$settings['app_data']['app_access']) throw new RuntimeException('Preview unavailable.',403);
            $source=vp3_coding_canvas_revision_artifact_v1($pdo,$canvas,$revision);
            $view=['artifact'=>$source['artifact'],'sources'=>[], 'recordCopy'=>vp3_coding_canvas_state_v1($pdo,$canvas)['value']];
            $notice='Saved-record preview · Edits affect this copy only. Close this tab to discard them.';
        }
    } else {
        $release=is_string($slug)?vp3_coding_canvas_public_release_v1($pdo,$slug):null;
        if ($release===null) throw new RuntimeException('Unavailable.',404);
        $title=trim($release['title'])?:$title;
        $view=vp3_public_canvas_payload_v1($pdo,$release);
    }
    $payload=json_encode($view, JSON_HEX_TAG|JSON_HEX_AMP|JSON_HEX_APOS|JSON_HEX_QUOT|JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR);
} catch(Throwable $errorInfo) {
    $status=$errorInfo instanceof PDOException ? 503 : (int)$errorInfo->getCode();
    http_response_code(in_array($status,[403,404,409,422],true)?404:503);
    $error='This Canvas app is temporarily unavailable.';
    if (http_response_code()===404) $error='This Canvas app isn’t available.';
    else error_log('Public Canvas unavailable: '.get_class($errorInfo));
}

$asset=static fn(string $file):string=>url('/'.$file.'?v='.substr(hash_file('sha256',__DIR__.'/'.$file),0,12));
?>
<!doctype html>
<html lang="en">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title><?= e($title) ?></title>
  <link rel="stylesheet" href="<?= e($asset('canvas-app-v1.css')) ?>">
  <?php if($payload!==null): ?>
  <script src="<?= e($asset('coding-canvas-runtime-v1.js')) ?>" defer></script>
  <script src="<?= e($asset('canvas-app-v1.js')) ?>" nonce="<?= e($nonce) ?>" defer></script>
  <?php endif; ?>
</head>
<body class="public-canvas">
  <header class="public-canvas-header"><h1><?= e($title) ?></h1><?php if($payload!==null && $notice!==''): ?><p><?= e($notice) ?></p><?php endif; ?></header>
  <main class="public-canvas-main" id="publicCanvas">
    <?php if($payload===null): ?>
    <p class="public-canvas-status" role="status"><?= e($error) ?></p>
    <?php else: ?>
    <p class="public-canvas-status" id="publicCanvasStatus" role="status" hidden></p>
    <noscript><p class="public-canvas-status">Enable JavaScript to open this app.</p></noscript>
    <?php endif; ?>
  </main>
  <?php if($payload!==null): ?>
  <script type="application/json" id="publicCanvasData"><?= $payload ?></script>
  <?php endif; ?>
</body>
</html>
