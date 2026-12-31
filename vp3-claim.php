<?php
declare(strict_types=1);

// No account bootstrap. One-shot proofs work for guests even if the store
// disconnects. Never accept a bearer token from a query string or a scan.
require_once __DIR__.'/includes/vp3-builder-core.php';
vp3b_private_headers();
umask(0077);
if (!vp3d_enabled()) { http_response_code(404); exit; }
require_once __DIR__.'/includes/vp3-dispatch.php';
try {
    vp3d_config();
    $method=$_SERVER['REQUEST_METHOD'];
    if (in_array($method,['GET','HEAD'],true) && isset($_GET['name'])) {
        $unit=vp3b_hex($_GET['unit'] ?? null);
        $name=vp3b_text($_GET['name'],40);
        $issuer=vp3d_open_unit($unit);
        $download=$issuer->download($unit,$name,$_COOKIE['vp3_test_'.$unit] ?? '');
        [$path,$digest]=$download;
        if ($path===null) {
            header('Content-Disposition: attachment; filename="'.$name.'"');
            header('Content-Type: application/octet-stream');
            header('Content-Length: '.strlen($download[2]));
            if ($method==='GET') echo $download[2];
            exit;
        }
        header('Content-Disposition: attachment; filename="'.$name.'"');
        if ($name!=='media.vp3' || !$issuer->range($unit,$path,$digest)) vp3b_stream($path,$digest);
        exit;
    }
    if ($method==='POST') {
        header('Content-Type: application/json; charset=utf-8');
        vp3d_check(($_SERVER['HTTP_X_VP3_CLAIM'] ?? '')==='private-test' &&
            in_array($_SERVER['HTTP_SEC_FETCH_SITE'] ?? 'same-origin',['same-origin','none'],true) &&
            explode(';',$_SERVER['CONTENT_TYPE'] ?? '')[0]==='application/json','Open the private handoff on this site.',403);
        $b=json_decode(file_get_contents('php://input',false,null,0,4097),true,8);
        vp3d_check(is_array($b) && !array_intersect(['secret','backup','private','payment','email'],array_keys($b)),
            'Send the public listener reference and proof only.',400);
        $unit=vp3b_hex($b['unit'] ?? null);
        $d=vp3d_open_unit($unit);
        if (($b['action'] ?? '')==='assistance') {
            echo vp3b_encode($d->assistance($b));
        } elseif (($b['action'] ?? '')==='challenge') {
            // Reveal the frozen rendition size only after the normal invitation
            // check. All personal copies have a fixed-size listener envelope.
            $challenge=$d->challenge($b);
            $row=$d->unit($unit);
            $challenge['bytes']=$d->offer['bytes'];
            if ($row['run'] && $d->press($row['run'])) {
                $challenge['bytes']=($challenge['usb']??$d->factory($unit))['bytes']+65536;
            }
            $challenge['assigned']=$row['recipient']!==null;
            echo vp3b_encode($challenge);
        } else {
            vp3d_check(($b['action'] ?? '')==='confirm','Select an activation step.');
            $delivery=$d->confirm($b);
            if (empty($delivery['preflight'])) $delivery=$d->handoff($delivery);
            echo vp3b_encode($delivery);
        }
        exit;
    }
    vp3d_check($method==='GET','Method unavailable.',405);
} catch (Throwable $e) {
    if (!headers_sent()) {
        $known=$e instanceof Vp3BuilderProblem;
        http_response_code($known?$e->getCode():503);
        header_remove('Content-Disposition');
        header('Content-Type: application/json; charset=utf-8');
        echo vp3b_encode(['error'=>$known?$e->getMessage():'Private delivery unavailable. Keep your backup and try again.']);
    }
    exit;
}
?>
<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<meta name="robots" content="noindex,nofollow"><title>Save your edition · VP3</title>
<link rel="stylesheet" href="/assets/vp3-builder/builder.css">
<link rel="stylesheet" href="/assets/vp3-builder/dispatch.css">
<script defer src="/assets/vendor/qrcode-generator-2.0.4.js"></script>
<script type="module" src="/assets/vp3-builder/claim.mjs"></script>
</head>
<body class="handoff">
<header><div class="wrap row"><strong class="logo"><i aria-hidden="true"></i> VP3</strong><span class="overline">Private test</span></div></header>
<main class="wrap" id="guest"><h1>Save your edition.</h1>
<p>You can listen offline after activation. No VP3 account or recurring check-in is required.</p>
<p>Standard digital, QR and USB editions need an online first claim. If the issuer closes before activation, an unopened copy may be lost. Sealed collector kits use their included offline materials.</p>
<p>This player accepts VP3M 1.0 and 1.1 personal .vp3 singles, EPs and albums with MP3 audio. Keep your personal file, reader, trusted root, snapshot and matching .vp3b backup. Store its secret separately. Losing a required item can prevent recovery after shutdown.</p>
<p>Already have a personal file? <a class="download" href="/vp3-player.php" rel="noreferrer">Open in Music</a> Choose Use once for a temporary session and supply your own unlock.</p>
<div id="claim-app"></div></main>
</body></html>
