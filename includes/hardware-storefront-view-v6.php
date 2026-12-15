<?php
declare(strict_types=1);
if(!isset($links,$asset,$catalog))return;
$price=static fn($p)=>$p['price_cents']?'$'.number_format($p['price_cents']/100,2):'Price on request';
$art=static function(array $p)use($asset){
    ?><div class="art <?=e($p['kind'])?>">
    <?php if($p['photo']):?><img loading="lazy" src="<?=e($p['photo'])?>" alt="<?=e($p['title'])?>" referrerpolicy="no-referrer"><?php endif;?>
    <svg viewBox="0 0 340 190" aria-hidden="true" fill="none" stroke="currentColor" stroke-width="2" stroke-linejoin="round">
    <?php if($p['kind']==='kit'):?>
      <path fill="#133e48" d="M81 70l114-35 70 39v49l-114 36-70-40z"/><path fill="#f2fffc" d="M81 70l114-35 70 39-114 37z"/>
      <path stroke="#91e8d5" d="M151 111v48m-54-65 37 21m-37-12 23 13m114-12 18-6"/>
      <path fill="#4ed7b8" d="M152 49l17-5 68 39v31l-17 5V89z"/>
    <?php elseif($p['kind']==='manufactured'):?>
      <path fill="#26444f" d="M75 86q-1-5 10-9l109-31q9-3 19 3l47 29q5 3 5 11v14q1 8-13 12l-108 31q-10 3-18-3l-45-27q-6-4-6-11Z"/>
      <path fill="#fff6ee" d="M78 81l114-35q9-3 21 3l48 29q9 7-4 11l-115 34q-9 3-19-3L78 92q-8-5 0-11Z"/>
      <ellipse fill="#ec6941" cx="169" cy="84" rx="21" ry="12"/><path stroke="#bfffe9" d="M200 119l14-4"/>
    <?php else:?>
      <path fill="#184c51" d="M80 87l115-43 67 47v12l-117 44-65-47z"/><path fill="#dcebd0" d="M80 87l115-43 67 47-117 44z"/>
      <path d="M114 81l25 18 74-27m-74 46 67-24 11 7m-69-30 33 23"/>
      <path fill="#1d3b4d" d="M138 89l48-18 24 16-48 18z"/>
      <path stroke="#ffd474" stroke-dasharray="4 4" stroke-width="7" d="M168 132l63-24"/>
    <?php endif;?></svg></div><?php
};?>
<!doctype html>
<html lang="en">
<head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<title><?=e(($selected['title']??'Hardware').' · VP3 Store')?></title>
<link rel="stylesheet" href="<?=$asset('hardware-storefront-v6.css')?>"><script src="<?=$asset('hardware-storefront-v6.js')?>" defer></script></head>
<body data-shop="<?=e(vp3_hardware_store_json_v1($links))?>" data-products="<?=e(vp3_hardware_store_json_v1(array_map(static fn($p)=>array_intersect_key($p,array_flip(['id','title','action','price_cents'])),$catalog)))?>">
<header><div class="wrap nav"><a class="brand" href="<?=e($shop)?>"><span>VP3</span> Store</a>
<nav><?php if($cart):?><a href="<?=e($links['cart'])?>">My cart</a><?php elseif(!$user):?><a href="<?=e(url('/login.php?return_to='.rawurlencode($shop)))?>">Sign in</a><?php endif;?>
<button id="bag" aria-controls="basket" aria-expanded="false">Bag <b id="count">0</b></button></nav></div></header>
<main class="wrap"><section id="basket" hidden tabindex="-1"><div class="row"><h2>Your bag</h2><button id="back" class="light">Continue shopping</button></div>
<div id="lines"></div><p id="subtotal"></p><p id="hint"></p><button id="checkout" hidden>Review checkout</button></section>
<p id="status" role="status" aria-live="polite"></p>
<section id="shelf">
<?php if($selected):$p=$selected;?>
<a class="crumb" href="<?=e($shop)?>">← All hardware</a>
<article class="product"><?php $art($p);?><div><small><?=e($categories[$p['kind']].' / '.$p['sku'])?></small>
<h1><?=e($p['title'])?></h1><p><?=nl2br(e($p['description']))?></p>
<p class="price"><?=e($price($p))?></p>
<?php if($p['action']!=='unavailable'):?><button data-add="<?=e($p['id'])?>"><?=$p['action']==='quote'?'Add for quote':'Add to bag'?></button><?php else:?><p>Unavailable for ordering</p><?php endif;?>
<?php if($p['lead_time']):?><p><?=e($p['lead_time'])?></p><?php endif;?>
<?php if($p['parts']):?><h2>In the kit</h2><ul><?php foreach($p['parts'] as $t):?><li><?=e($t)?></li><?php endforeach;?></ul><?php endif;?>
<dl><?php if($p['hardware_revision']):?><dt>Revision</dt><dd><?=e($p['hardware_revision'])?></dd><?php endif;?>
<?php foreach($p['specs'] as $spec):?><dt><?=e($spec['name'])?></dt><dd><?=e($spec['value'])?></dd><?php endforeach;?></dl></div></article>
<?php else:?>
<div class="intro"><div><small>VP3 / Hardware</small><h1>Devices, kits &amp; parts</h1></div>
<label>Search the store<input id="search" type="search" placeholder="Product name or SKU"></label></div>
<div class="filters" aria-label="Product type"><?php foreach(['all'=>'All products','manufactured'=>'Devices','kit'=>'Kits','accessory'=>'Components'] as $k=>$label):?>
<button data-kind="<?=e($k)?>" aria-pressed="<?=$k==='all'?'true':'false'?>"><?=e($label)?></button><?php endforeach;?></div>
<div class="grid"><?php foreach($catalog as $p):$href=$shop.'?item='.$p['id'];?>
<article data-category="<?=e($p['kind'])?>" data-query="<?=e($p['title'].' '.$p['sku'].' '.$p['description'])?>">
<a href="<?=e($href)?>" class="listing"><?php $art($p);?><small><?=e($categories[$p['kind']].' / '.$p['sku'])?></small><h2><?=e($p['title'])?></h2></a>
<div class="row"><strong><?=e($price($p))?></strong>
<?php if($p['action']==='unavailable'):?><span>Unavailable</span><?php else:?><button data-add="<?=e($p['id'])?>" aria-label="<?=e('Add '.$p['title'])?>"><?=$p['action']==='buy'?'Add to bag':'Add for quote'?></button><?php endif;?></div>
</article><?php endforeach;?></div>
<p id="empty" <?=$catalog?'hidden':''?>><?=$catalog?'No matching products. Try another search.':'No products are published yet.'?></p>
<?php endif;?></section></main>
<footer class="wrap">VP3 Store · USD pricing · Sign in to review delivery costs, taxes and availability before payment.</footer>
</body></html>
