<?php
declare(strict_types=1);
require __DIR__.'/includes/bootstrap.php';
require_once __DIR__.'/includes/advertising-campaigns-v1.php';
require_once __DIR__.'/includes/agent-specialist-runtime-v1.php';
require_once __DIR__.'/includes/participant-updates-v1.php';
require_permission('chat.access');
header('Cache-Control: private, no-store');header('Referrer-Policy: no-referrer');header('X-Content-Type-Options: nosniff');
if(vp3_participant_scope_v1()!==null){http_response_code(403);exit;}
$db=db();$user=current_user();$owner=(int)$user['id'];$testId=(string)($_GET['t']??'');
$address=url('/ad-art-draft.php?t='.rawurlencode($testId));
function ad_art_upload(string $name): ?string
{
    $upload=$_FILES[$name]??[];
    if(($upload['error']??UPLOAD_ERR_NO_FILE)===UPLOAD_ERR_NO_FILE)return null;
    if($upload['error']!==UPLOAD_ERR_OK||$upload['size']>2097152||!is_uploaded_file($upload['tmp_name']))
        throw new InvalidArgumentException('Use an image up to 2 MB.');
    return file_get_contents($upload['tmp_name']);
}
try{
    vp3_specialist_runtime_assert_v1($db,$user,'advertising');
    vp3_specialist_runtime_assert_v1($db,$user,'marketing');
    if(!table_exists('vp3_ad_art_drafts'))throw new DomainException('Run Database Upgrade before revising artwork.',409);
    $test=ad_art_test($db,$owner,$testId);
    if($_SERVER['REQUEST_METHOD']==='POST'){
        if(!verify_csrf())throw new DomainException('Refresh this page and try again.',403);
        $action=(string)($_POST['action']??'');
        if($action==='capture'){
            ad_art_capture($db,$owner,$testId,ad_art_upload('product')??'');
            http_response_code(204);exit;
        }
        ad_art_update($db,$user,$testId,(int)($_POST['version']??-1),$action,$_POST,ad_art_upload('artwork'));
        if(($_POST['response']??'')==='json'){header('Content-Type: application/json');echo json_encode(['url'=>$address]);exit;}
        header('Location: '.$address,true,303);exit;
    }
    if($_SERVER['REQUEST_METHOD']!=='GET'){http_response_code(405);exit;}
    $draft=ad_row($db,'SELECT * FROM vp3_ad_art_drafts WHERE test_id=?',[$testId]);
    if(!$draft)throw new DomainException('Run a private campaign test and open Review creative with Marketing to keep the product photo.',404);
    $creative=(string)($_GET['creative']??'');
    if(isset($_GET['image'])){
        [$bytes,$mime]=match($_GET['image']){
            'product'=>[$draft['photo'],'image/jpeg'],'original'=>[$draft['original'],$draft['original_mime']],
            'draft'=>[$draft['artwork'],$draft['mime']],'marketing'=>[ad_art_saved_graphic($db,$user,$test,$draft,$creative),'image/png'],
            default=>[null,'']
        };
        if(!$bytes)throw new DomainException('Artwork unavailable.',404);
        header('Content-Type: '.$mime);header('Content-Length: '.strlen($bytes));echo $bytes;exit;
    }
    if($creative!=='')ad_art_saved_graphic($db,$user,$test,$draft,$creative);
}catch(Throwable $e){
    $code=(int)$e->getCode();http_response_code(in_array($code,[403,404,409,422],true)?$code:($e instanceof InvalidArgumentException?422:500));
    header('Content-Type: text/plain; charset=utf-8');
    exit($e instanceof DomainException||$e instanceof InvalidArgumentException?$e->getMessage():'The private campaign revision is unavailable.');
}
$s=json_decode($test['snapshot'],true);$result=json_decode($draft['comparison']??'null',true);
$base=ad_row($db,'SELECT revision FROM vp3_ad_campaigns_v1 WHERE id=? AND owner_user_id=?',[$test['campaign'],$owner]);
$editable=!$draft['published_revision']&&$base&&(int)$base['revision']===(int)$test['revision'];
$terms=json_decode($draft['terms'],true);
?><!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<title>Campaign artwork · Advertising Specialist</title><link rel="stylesheet" href="<?=e(url('/advertising.css'))?>"></head><body><main class="art-revision">
<a href="<?=e(url('/advertising.php?id='.$test['campaign']))?>">Back to campaign</a>
<h1><?=e($s['brand'].' · '.$s['product'])?></h1>
<p>Private artwork revision · Campaign version <?= (int)$test['revision']?> · Retests cost $0</p>
<?php if($draft['published_revision']):?><p role="status">Published as campaign version <?= (int)$draft['published_revision']?>.</p>
<?php elseif(!$editable):?><p role="status">The campaign changed. Open a new private test to revise its current artwork.</p><?php endif;?>
<?php if($editable):?>
<form id="art-editor" method="post" enctype="multipart/form-data" action="<?=e($address)?>" data-source="<?=e(url('/media-library-file-v86.php?id='.$draft['source_asset']))?>">
<?=csrf_field()?><input type="hidden" name="version" value="<?=(int)$draft['version']?>"><input type="hidden" name="action" value="save">
<h2>Marketing artwork</h2>
<?php if($creative!==''):?><input type="hidden" name="creative" value="<?=e($creative)?>">
<img class="draft-preview" src="<?=e($address.'&image=marketing&creative='.$creative)?>" alt="Selected saved Marketing artwork">
<?php else:?><fieldset><legend>Design with Marketing</legend>
<label>Headline<input name="headline" maxlength="120" value="<?=e(mb_substr($s['product'],0,120))?>" required></label>
<label>Ad copy<textarea name="copy" maxlength="600"></textarea></label>
<div class="pair"><label>Layout<select aria-label="Layout" name="level"><?php foreach([1=>'Original',2=>'Inset',3=>'Framed',4=>'Close crop'] as $v=>$text):?><option value="<?=$v?>"><?=$text?></option><?php endforeach;?></select></label>
<label>Style<select aria-label="Style" name="style"><option value="clean">Clean</option><option value="warm">Warm</option><option value="bold">Bold</option></select></label></div>
<button type="button" id="preview-design">Preview Marketing artwork</button>
<img id="design-image" class="draft-preview" alt="New Marketing artwork" hidden></fieldset>
<?php endif;?>
<fieldset><legend>Ad targeting</legend><label>Product category<input name="category" required maxlength="80" value="<?=e($draft['category'])?>"></label>
<label>Related keywords<input name="keywords" maxlength="600" value="<?=e(implode(', ',array_slice($terms,1)))?>"></label></fieldset>
<button id="save-design" <?=!$creative&&!$draft['version']?'disabled':''?>>Save artwork to campaign draft</button><p id="design-status" role="status"></p>
</form><?php endif;?>
<?php if($draft['version']):?><section><h2>Compare both ads</h2>
<p>Brand artwork · Draft version <?=(int)$draft['version']?></p>
<div class="art-pair"><?php foreach(['original'=>'Original ad','draft'=>'Draft ad'] as $which=>$label):?><article>
<h3><?=$label?></h3><img src="<?=e($address.'&image='.$which)?>" alt="<?=e($label.' for '.$s['product'])?>">
<?php if($result):?><p><?=e($result[$which]['won']?'Your campaign won':($result[$which]['winner']?'Winner: '.$result[$which]['winner']:'No match'))?></p><p><?=e($result[$which]['reason'])?></p><?php endif;?></article><?php endforeach;?></div>
<details><summary>Original product photo</summary><img class="draft-preview" src="<?=e($address.'&image=product')?>" alt="Product photo used in both tests"></details>
<?php if($editable):?><form method="post" action="<?=e($address)?>"><?=csrf_field()?><input type="hidden" name="version" value="<?=(int)$draft['version']?>"><button name="action" value="retest">Retest with the same product photo</button></form><?php endif;?>
<?php if($result):?><p><?=e($result['description'])?> · <?=e(implode(', ',$result['keywords']))?></p>
<?php if($editable):?><form method="post" action="<?=e($address)?>"><?=csrf_field()?><input type="hidden" name="version" value="<?=(int)$draft['version']?>"><input type="hidden" name="confirm" value="publish"><p>Publishing makes this artwork and targeting live on the existing campaign.</p><button name="action" value="publish">Publish this revision</button></form><?php endif;endif;?></section><?php endif;?>
</main><script src="<?=e(url('/chat-marketing-creative-render-v1.js'))?>"></script><script src="<?=e(url('/ad-art-draft.js'))?>"></script></body></html>
