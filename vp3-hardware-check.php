<?php
declare(strict_types=1);
// Standalone lab surface. No account, device, purchase or microphone access.
header('Content-Type: text/html; charset=utf-8');
header('Cache-Control: private, no-store, max-age=0');
header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: no-referrer');
header('Cross-Origin-Opener-Policy: same-origin');
header('Cross-Origin-Resource-Policy: same-origin');
header('Permissions-Policy: camera=(), microphone=(), geolocation=(), usb=(), display-capture=()');
header('X-Frame-Options: DENY');
header("Content-Security-Policy: default-src 'none'; style-src 'self'; script-src 'self'; connect-src 'none'; frame-ancestors 'none'; base-uri 'none'; form-action 'none'");
if (!in_array($_SERVER['REQUEST_METHOD'] ?? 'GET',['GET','HEAD'],true)) {
    http_response_code(405);
    header('Allow: GET, HEAD');
    exit;
}
?>
<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1,viewport-fit=cover">
<meta name="robots" content="noindex,nofollow">
<title>Player checks · .vp3</title>
<link rel="stylesheet" href="/assets/vp3-hardware/bench.css">
<script type="module" src="/assets/vp3-hardware/bench.mjs"></script>
</head>
<body>
<header><a href="/vp3-player.php" class="brand">.vp3 <span>Player</span></a><span class="tag">Local lab</span></header>
<main>
<h1>Hardware checks</h1>
<p class="lead">Test this browser’s output or record a trial on one device. All results stay here. A lab report cannot certify hardware or authorize resale.</p>
<noscript>Enable JavaScript to run these checks.</noscript>
<nav aria-label="Checks">
    <a href="#sound">Output</a><a href="#device">Device trial</a><a href="#reset">Reset</a><a href="#stock">Returns</a>
</nav>

<section id="sound" aria-labelledby="sound-title">
<p class="eyebrow">01 · Browser only</p>
<h2 id="sound-title">Check your audio path</h2>
<p>Set a comfortable volume and listen for two quiet pulses each second. Start with six seconds. Keep this tab visible. Detected output changes or leaving the page stop the check.</p>
<div class="row">
<label>Duration<select id="duration"><option value="6">6 seconds</option><option value="900">15 minutes</option></select></label>
<button id="play" disabled>Run sound check</button>
<button id="stop" class="quiet" hidden>Stop sound</button>
</div>
<progress id="progress" aria-label="Sound check progress" value="0" max="6"></progress>
<div class="readings">
<div>Rendered <strong id="elapsed">—</strong></div>
<div>First signal <strong id="first">—</strong></div>
<div>Clock skew <strong id="skew">—</strong></div>
<div>Stall flags <strong id="stalls">—</strong></div>
</div>
<p id="sound-status" role="status">Waiting for a test.</p>
<button id="save-sound" class="quiet" disabled>Save timing report</button>
<details><summary>How to read these results</summary>
<p>The browser decodes a local PCM sample. First signal measures the time to detect that signal inside the browser. Clock skew compares the audio and page timers. Stall flags count delayed observations or a stopped audio clock. They can include scheduling pauses.</p>
<p>Confirm actual sound, startup time, drift and gaps with separate equipment. This test cannot observe speakers, prove album playback or measure board power and temperature.</p>
</details>
</section>

<section id="device" aria-labelledby="trial-title">
<p class="eyebrow">02 · Test record</p>
<h2 id="trial-title">One setup per report</h2>
<p>Use disposable equipment and synthetic albums. Test VP3 and Stoneward separately. Keep failed reports alongside retries. Fields clear when you change the configuration or leave this page.</p>
<label>Device class<select id="role" disabled></select></label>
<div class="info"><strong id="capability">Select a class</strong><p id="policy"></p></div>
<div id="trial" hidden>
<div class="grid" id="setup">
<label>Source<select id="product"><option>VP3</option><option>Stoneward</option></select></label>
<label>Evidence<select id="scope"><option value="simulation">Simulated</option><option value="physical">Physical · self-reported</option></select></label>
<label>Board<select id="board"></select></label>
<label>Firmware / OS build<input id="firmware" maxlength="27" placeholder="1.0.0" autocomplete="off"></label>
<label>Decoder<select id="decoder"></select></label>
<label>Output<select id="output"></select></label>
<label id="edition-label">Edition format<select id="edition"><option value="1.0">VP3M 1.0</option><option value="1.1">VP3M 1.1 · Video</option></select></label>
<label id="reader-label">Reader profile<input id="reader" maxlength="27" placeholder="1.0 or 1.1" autocomplete="off"></label>
</div>
<h3>Measurements</h3>
<p>Use external measurements from this setup. Enter zero only for a measured zero. Leave unknowns blank.</p>
<div id="values" class="grid"></div>
<fieldset><legend>Observed on this setup</legend><div id="observations"></div></fieldset>
<div class="info" role="status"><strong id="decision">On hold</strong><p id="summary"></p></div>
<button id="save">Save trial report</button>
</div>
</section>

<section id="reset" aria-labelledby="reset-title">
<p class="eyebrow">03 · Personal players</p>
<h2 id="reset-title">Before changing owners</h2>
<p><b>Disconnect</b> ends remote access. A local copy can remain playable. Back up the original purchase and test recovery elsewhere before using the device’s local erase controls.</p>
<p><b>Erase this device</b> requires local confirmation. If the device is unreachable, reset was interrupted or proof is missing, quarantine it. Check the old credentials, history, queue, wallet and artwork after restart and rollback. Verify another owner cannot access them.</p>
<h3>Rehearse a reset</h3>
<p>This drill uses six random samples in a separate browser database. It cannot erase your music, hardware or pairing. Reload after requesting a reset to simulate interruption.</p>
<div class="info"><strong id="state">Practice only</strong><p id="drill-status" role="status">Open the lab to start or resume this browser’s rehearsal.</p></div>
<button id="step" disabled>Open reset lab</button>
</section>

<section id="stock" aria-labelledby="stock-title">
<p class="eyebrow">04 · Passive media</p>
<h2 id="stock-title">Returned USB or QR card</h2>
<p>These are delivery items. Never enroll them as powered players. This guide makes no inventory changes.</p>
<label>Condition<select id="condition">
<option value="unknown">Unknown</option><option value="sealed">Intact and sealed</option>
<option value="opened">Opened or code exposed</option><option value="failed">Unreadable USB</option>
</select></label>
<div class="info"><p id="stock-status" role="status">Quarantine pending inspection.</p></div>
</section>
</main>
<footer><a href="/vp3-player.php">Return to .vp3 Player</a><span>Private test · VP3 &amp; Stoneward</span></footer>
</body>
</html>
