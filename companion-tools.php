<?php
declare(strict_types=1);
require __DIR__.'/includes/bootstrap.php';
$mode=($_GET['mode']??'scan')==='remote'?'remote':'scan';
$device=preg_match('/^[a-f0-9]{32}$/D',(string)($_GET['device']??''))?$_GET['device']:'';
$csrf='';$owner=0;
if($mode==='scan'){require_permission('account.access');$owner=(int)current_user()['id'];$csrf=csrf_token();}
$asset=static fn(string $name):string=>e($name.'?v='.substr(hash_file('sha256',__DIR__.'/'.$name),0,12));
header('Cache-Control: private, no-store');header('Referrer-Policy: same-origin');
$title=$mode==='remote'?'Now playing':'Scan a business card';
?><!doctype html><html lang="en"><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title><?=e($title)?> · VP3</title>
<link rel="stylesheet" href="<?=$asset('companion-tools.css')?>"><main id="companion-tool" data-mode="<?=e($mode)?>" data-device="<?=e($device)?>" data-owner="<?=$owner?>" data-csrf="<?=e($csrf)?>">
<nav><a href="phone-location.php">VP3 Phone</a><?php if($mode==='scan'):?> · <a href="contacts.php">Contacts</a><?php endif;?></nav>
<h1><?=e($title)?></h1>
<?php if($mode==='remote'):?>
<section id="remote" hidden><img id="art" alt="" hidden><h2 id="title"></h2><label>Playback position <input id="seek" type="range" min="0" step="1"></label><output id="time"></output>
<div class="actions"><button id="back">Back 10 seconds</button><button id="toggle">Play</button><button id="next">Next</button></div>
<section id="queuePanel" hidden><h2>Up next</h2><p id="queueEmpty">The queue is empty.</p><ol id="upcoming"></ol>
<form id="catalog"><label for="query">Search VP3 Music</label><input id="query" type="search" maxlength="100" required> <button>Search</button></form>
<p id="searchStatus" role="status"></p><ul id="results"></ul></section></section>
<?php else:?>
<p id="sideLabel" hidden></p>
<div class="actions" id="pickPhoto"><label class="pick">Take photo<input type="file" id="camera" accept="image/*" capture="environment"></label><label class="pick">Choose photo<input type="file" id="upload" accept="image/*"></label><button id="cancelBack" type="button" hidden>Cancel back scan</button></div>
<section id="crop" hidden><h2>Card edges</h2><p>Drag each corner to the edge of the card.</p><div id="outline"><canvas id="original"></canvas></div><div class="actions"><button id="rotate">Rotate 90°</button><button id="full">Use full photo</button></div>
<label>Exposure <input id="exposure" type="range" min="-0.5" max="0.5" value="0" step=".05"></label><button id="review">Preview corrected card</button></section>
<section id="reviewed" hidden><h2>Corrected card</h2><figure><figcaption>Front</figcaption><img id="corrected" alt="Straightened business card front"></figure>
<figure id="backPreview" hidden><figcaption>Back</figcaption><img id="correctedBack" alt="Straightened business card back"></figure><div class="actions"><button id="adjust">Adjust front</button><button id="scanBack">Scan back</button><button id="adjustBack" hidden>Adjust back</button><button id="removeBack" hidden>Remove back</button><button id="read">Read contact details</button></div>
<div id="qrReview" aria-live="polite" data-worker="<?=$asset('companion-card-qr-worker.js')?>"></div>
<div id="alternatives"></div><form id="details"><label>Name<input id="name" maxlength="120" required></label><label>Company<input id="company" maxlength="190"></label><label>Email<input id="email" type="email" maxlength="190"></label><label>Phone<input id="phone" type="tel" maxlength="80"></label>
<button>Review contact</button></form><div id="match"></div></section>
<?php endif;?><p id="status" role="status"></p><?php if($mode==='scan'):?><div id="scan-meeting-note"></div><?php endif;?></main>
<?php if($mode==='scan'):?><script src="<?=$asset('companion-card-image.js')?>"></script><script src="<?=$asset('companion-card-meeting-notes.js')?>" defer></script><script src="<?=$asset('companion-card-scan.js')?>" defer></script><?php else:?><script src="<?=$asset('companion-remote-phone.js')?>" defer></script><?php endif;?></html>
