<?php
declare(strict_types=1);
$variants=vp3_option_list($db,$id,(int)$row['revision'],$owner);
$amount=static fn(int $cents)=>number_format($cents/100,2,'.','');
$submitted=($_POST['action']??'')==='option';
?>
<details id="options" <?=isset($_GET['option_saved'])||$submitted?'open':''?>>
<summary>Prices, stock &amp; variations (<?=count($variants)?>)</summary>
<?php if(isset($_GET['option_saved'])):?><p role="status">Product option saved.</p><?php endif;?>
<p>Manage options for campaign revision <?=(int)$row['revision']?>. These updates reach shoppers using this revision. A new campaign revision starts with no options.</p>
<p>Prices are in USD. Enter zero stock to offer restock alerts. Hide a listing to stop showing it. Keep prices and inventory in sync with your store, which sets the final checkout price.</p>
<?php foreach([...$variants,null] as $option):
$retry=$submitted&&($_POST['option_id']??'')===($option['id']??'');
$field=static fn($name,$fallback='')=>e((string)($retry?($_POST[$name]??$fallback):$fallback));
$listed=$retry?(($_POST['availability']??'')==='listed'):($option['active']??true);?>
<details class="product-option" <?=$retry?'open':''?>>
<summary><?php if($option):?><?=e($option['sku'].' · '.vp3_option_label($option))?> · $<?=$amount((int)$option['price_cents'])?> · <?=$option['active']?(int)$option['stock'].' in stock':'Hidden'?><?php else:?>+ Add a product option<?php endif;?></summary>
<form method="post" enctype="multipart/form-data" class="option-grid">
<?=csrf_field()?><input type="hidden" name="action" value="option"><input type="hidden" name="id" value="<?=e($id)?>">
<input type="hidden" name="revision" value="<?=(int)$row['revision']?>">
<input type="hidden" name="option_id" value="<?=e($option['id']??'')?>"><input type="hidden" name="option_version" value="<?=(int)($option['version']??0)?>">
<?php if(!$option):?>
<label>SKU<input name="sku" maxlength="80" required value="<?=$field('sku')?>"></label>
<label>Size<input name="size_label" maxlength="40" value="<?=$field('size_label')?>"></label>
<label>Color<input name="color_label" maxlength="60" value="<?=$field('color_label')?>"></label>
<label>Style<input name="style_label" maxlength="80" value="<?=$field('style_label')?>"></label>
<label>Option photo (up to 2 MB)<input type="file" name="option_photo" accept="image/jpeg,image/png,image/webp"></label>
<label>Store variant ID (optional)<input name="store_variant" maxlength="100" value="<?=$field('store_variant')?>"></label>
<small>Enter at least one of size, color or style. A photo helps match the option in fittings. Only enter a store ID if your product URL supports the variant parameter. Otherwise shoppers choose the option in your store. Use a new SKU for a different variant.</small>
<?php else:?><small><?=e($option['store_variant']!==''?'Store variant ID · '.$option['store_variant']:'Original product page')?> · <?=$option['mime']!==''?'Option photo':'Campaign photo'?></small><?php endif;?>
<label>Regular price<input type="number" step=".01" min=".01" max="999999.99" name="regular" required value="<?=$field('regular',$option?$amount((int)$option['regular_cents']):'')?>"></label>
<label>Promotional price<input type="number" step=".01" min=".01" max="999999.99" name="promo" placeholder="No promotion" value="<?=$field('promo',$option&&$option['price_cents']<$option['regular_cents']?$amount((int)$option['price_cents']):'')?>"></label>
<label>Stock<input type="number" name="stock" min="0" max="9999999" step="1" required value="<?=$field('stock',$option['stock']??'0')?>"></label>
<label>Visibility<select name="availability"><option value="listed">Listed</option><option value="hidden" <?=$listed?'':'selected'?>>Hidden</option></select></label>
<button type="submit"><?=$option?'Update option':'Add option'?></button>
</form></details>
<?php endforeach;?>
</details>
