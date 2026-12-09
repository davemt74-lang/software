<?php
declare(strict_types=1);
require __DIR__.'/includes/bootstrap.php';

header('Cache-Control: private, no-store');
header('Referrer-Policy: no-referrer');
$paired = ($_GET['phone'] ?? '') === '1';
$scope = '';
if (!$paired) {
    require_permission('account.access');
    $scope = 'account-'.(int)current_user()['id'];
}
$asset = static fn(string $path): string => e($path.'?v='.substr(hash_file('sha256', __DIR__.'/'.$path), 0, 12));
$fields = [
    'name' => ['Name','text',120], 'company' => ['Company','text',190],
    'phone' => ['Phone','tel',80], 'email' => ['Email','email',190],
];
?>
<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<title>My contact QR · VP3</title><link rel="stylesheet" href="<?=$asset('companion-tools.css')?>"></head>
<body><main id="my-contact-qr" data-scope="<?=e($scope)?>">
<nav><a href="phone-location.php">VP3 Phone</a><?php if (!$paired):?> · <a href="contacts.php">Contacts</a><?php endif;?></nav>
<h1>My contact QR</h1>
<form id="qr-editor" autocomplete="off" hidden>
<fieldset><legend>Choose what to share</legend>
<p>Only checked details appear in the code. Your choices are saved in this browser.</p>
<?php foreach ($fields as $key => [$label, $type, $limit]):?>
<div class="qr-field"><label><input type="checkbox" data-share="<?=$key?>"> Share <?=strtolower($label)?></label>
<input aria-label="<?=$label?>" name="<?=$key?>" type="<?=$type?>" maxlength="<?=$limit?>" disabled required></div>
<?php endforeach;?></fieldset>
<button>Show my contact QR</button></form>
<section id="qr-card" aria-label="My shared contact details" hidden>
<p>Scan with your phone camera to add this contact.</p>
<canvas id="contact-code" aria-label="QR code containing the contact details below" role="img"></canvas>
<dl id="shared-details"></dl>
<div class="actions"><button id="edit-qr" type="button">Edit shared details</button>
<button id="forget-qr" type="button">Forget this card</button></div>
</section><p id="qr-status" role="status"></p>
</main><script defer src="<?=$asset('assets/vendor/qrcode-generator-2.0.4.js')?>"></script>
<script defer src="<?=$asset('companion-card-show-qr.js')?>"></script></body></html>
