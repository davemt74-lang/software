<?php
declare(strict_types=1);
/** The callback's session-bound attempt is a notification, never a browser-held credential. */
$githubPopup=$pending['popup'];
?>
<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>GitHub connection | VP3</title><link rel="stylesheet" href="<?= e(url('/github-connect-v2.css')) ?>"></head>
<body data-github-popup-result="<?= e($popupResult) ?>" data-owner-key="<?= (int)$pending['owner'] ?>" data-popup-attempt="<?= e($githubPopup['attempt']) ?>" data-github-origin="<?= e($githubPopup['origin']) ?>">
<main class="github-popup-result"><h1><?= $popupResult==='connected'?'GitHub connected':'GitHub connection incomplete' ?></h1><p><?= $popupResult==='connected'?'Return to VP3 to choose repositories and Agent permissions. This window will close automatically.':e($message) ?></p><a href="<?= e(url('/connection-github.php')) ?>">Return to GitHub settings</a></main>
<script src="<?= e(url('/github-connect-v2.js?v='.substr(hash_file('sha256',dirname(__DIR__).'/github-connect-v2.js'),0,12))) ?>" defer></script></body></html>
