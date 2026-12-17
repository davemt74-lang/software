<?php
declare(strict_types=1);
if(is_file(__DIR__.'/includes/cloud-process-debug-v1.php')){require_once __DIR__.'/includes/cloud-process-debug-v1.php';Vp3CloudProcessV1::begin();}
header('Cache-Control: private, no-store');
header('Referrer-Policy: no-referrer');
header('X-Frame-Options: DENY');
header('Permissions-Policy: microphone=(self), camera=(), geolocation=()');
header("Content-Security-Policy: default-src 'none'; script-src 'self'; style-src 'self'; connect-src 'self'; frame-ancestors 'none'; base-uri 'none'; form-action 'none'");
?>
<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<title>Transcription · VP3 Phone</title><link rel="stylesheet" href="phone-location-v1.css">
<script defer src="phone-transcribe.js"></script></head>
<body><main class="phone-home-card"><a href="phone-location.php">Back to companion</a>
<h1 id="title">Transcription</h1><p id="source"></p>
<p>Your phone uses browser speech recognition. VP3 saves the words and microphone label. Raw audio is not saved.</p>
<button type="button" id="record" disabled>Start transcription</button> <button type="button" id="stop" disabled>Stop</button>
<button type="button" id="retry" hidden>Retry saving</button>
<p role="status" id="status">Checking access…</p><p id="preview"></p>
</main></body></html>
