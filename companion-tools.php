<?php
declare(strict_types=1);
require __DIR__.'/includes/bootstrap.php';
$mode=($_GET['mode']??'scan')==='remote'?'remote':'scan';
$device=preg_match('/^[a-f0-9]{32}$/D',(string)($_GET['device']??''))?$_GET['device']:'';
$csrf='';$owner=0;
if($mode==='scan'){require_permission('account.access');$owner=(int)current_user()['id'];$csrf=csrf_token();}
header('Cache-Control: private, no-store');header('Referrer-Policy: same-origin');
$title=$mode==='remote'?'Now playing':'Scan a business card';
?><!doctype html><html lang="en"><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title><?=e($title)?> · VP3</title>
<link rel="stylesheet" href="companion-tools.css"><main id="companion-tool" data-mode="<?=e($mode)?>" data-device="<?=e($device)?>" data-owner="<?=$owner?>" data-csrf="<?=e($csrf)?>">
<nav><a href="phone-location.php">VP3 Phone</a><?php if($mode==='scan'):?> · <a href="contacts.php">Contacts</a><?php endif;?></nav>
<h1><?=e($title)?></h1>
<?php if($mode==='remote'):?>
<section id="remote" hidden><img id="art" alt="" hidden><h2 id="title"></h2><label>Playback position <input id="seek" type="range" min="0" step="1"></label><output id="time"></output>
<div class="actions"><button id="back">Back 10 seconds</button><button id="toggle">Play</button><button id="next">Next</button></div></section>
<?php else:?>
<div class="actions"><label class="pick">Take photo<input type="file" id="camera" accept="image/*" capture="environment"></label><label class="pick">Choose photo<input type="file" id="upload" accept="image/*"></label></div>
<section id="crop" hidden><h2>Card edges</h2><p>Drag each corner to the edge of the card.</p><div id="outline"><canvas id="original"></canvas></div><div class="actions"><button id="rotate">Rotate 90°</button><button id="full">Use full photo</button></div>
<label>Exposure <input id="exposure" type="range" min="-0.5" max="0.5" value="0" step=".05"></label><button id="review">Preview corrected card</button></section>
<section id="reviewed" hidden><h2>Corrected card</h2><img id="corrected" alt="Straightened business card"><div class="actions"><button id="adjust">Adjust corners</button><button id="read">Read contact details</button></div>
<form id="details"><label>Name<input id="name" maxlength="120" required></label><label>Company<input id="company" maxlength="190"></label><label>Email<input id="email" type="email" maxlength="190"></label><label>Phone<input id="phone" type="tel" maxlength="80"></label>
<button>Review contact</button></form><div id="match"></div></section>
<?php endif;?><p id="status" role="status"></p></main>
<?php if($mode==='scan'):?><script src="companion-card-image.js"></script><script src="companion-card-scan.js" defer></script><?php else:?><script src="companion-remote-phone.js" defer></script><?php endif;?></html>
