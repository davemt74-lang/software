<?php
declare(strict_types=1);
require __DIR__.'/includes/bootstrap.php';
require_once __DIR__.'/includes/advertising-campaigns-v1.php';
require_once __DIR__.'/includes/participant-updates-v1.php';
require_once __DIR__.'/includes/agent-specialist-runtime-v1.php';
require_permission('chat.access');
header('Cache-Control: private, no-store');header('X-Content-Type-Options: nosniff');header('Referrer-Policy: no-referrer');
if(vp3_participant_scope_v1()!==null){http_response_code(403);exit('Open Advertising from your own account.');}
$db=db();$user=current_user();$owner=(int)$user['id'];
$id=(string)($_GET['id']??'');$address=url('/ad-performance.php?id='.rawurlencode($id));
try{
    vp3_specialist_runtime_assert_v1($db,$user,'advertising');
    if(!in_array($_SERVER['REQUEST_METHOD'],['GET','POST'],true)){http_response_code(405);exit;}
    if(!table_exists('vp3_ad_published_revisions'))throw new DomainException('Run Database Upgrade to compare campaign revisions.',409);
    $campaign=ad_row($db,'SELECT brief FROM vp3_ad_campaigns_v1 WHERE id=? AND owner_user_id=?',[$id,$owner]);
    if(!$campaign)throw new DomainException('Campaign unavailable.',404);
    if(isset($_GET['handoff'])){
        vp3_specialist_runtime_assert_v1($db,$user,'marketing');
        $receipt=$_SESSION['vp3_ad_performance_review'][(string)$_GET['handoff']]??null;
        if(!$receipt||$receipt['campaign']!==$id||$receipt['owner']!==$owner||$receipt['expires']<time())
            throw new DomainException('Reopen the review from campaign performance.',404);
        header('Content-Type: application/json');echo json_encode($receipt,JSON_THROW_ON_ERROR);exit;
    }
    if(isset($_GET['image'])||$_SERVER['REQUEST_METHOD']==='POST'){
        $rev=(int)($_GET['image']??$_POST['revision']??0);
        $row=ad_row($db,'SELECT * FROM vp3_ad_published_revisions WHERE campaign=? AND brand=? AND revision=?',[$id,$owner,$rev]);
        if(!$row)throw new DomainException('Archived artwork unavailable.',404);
        if($_SERVER['REQUEST_METHOD']==='POST'){
            if(!verify_csrf())throw new DomainException('Refresh before opening Marketing.',403);
            vp3_specialist_runtime_assert_v1($db,$user,'marketing');
            require_once __DIR__.'/includes/media-studio-v86.php';
            require_once __DIR__.'/includes/try-on-sample-ads-v1.php';
            $brief=json_decode($row['brief'],true,16,JSON_THROW_ON_ERROR);
            $asset=vp3_sample_ads_asset($db,$owner,'ad-'.$id.'-'.$rev,$brief+$row);
            $m=ad_performance_display(ad_revision_performance($db,$owner,$id,$rev));
            $token=bin2hex(random_bytes(16));
            $reviews=array_slice($_SESSION['vp3_ad_performance_review']??[],-7,null,true);
            $reviews[$token]=['owner'=>$owner,'campaign'=>$id,'source'=>$asset,'product'=>(int)$row['product_id'],
                'title'=>$brief['product'].' · Revision '.$rev,'metrics'=>$m,'expires'=>time()+1800];
            $_SESSION['vp3_ad_performance_review']=$reviews;
            header('Location: '.url('/chat.php?ad_campaign='.$id.'&performance_review='.$token),true,303);exit;
        }
        header('Content-Type: '.$row['mime']);echo $row['artwork'];exit;
    }
    $versions=ad_performance_revisions($db,$owner,$id);
    $left=isset($_GET['a'])?(int)$_GET['a']:($versions[1]??$versions[0]??0);
    $right=isset($_GET['b'])?(int)$_GET['b']:($versions[0]??0);
    if($versions&&(!in_array($left,$versions,true)||!in_array($right,$versions,true)))throw new DomainException('Published revision unavailable.',404);
    $same=count($versions)>1&&$left===$right;
    $selected=$versions?array_values(array_unique([$left,$right])):[];
    $reports=ad_tx($db,static function()use($db,$owner,$id,$selected){
        $reports=[];
        foreach($selected as $rev){
            $art=ad_row($db,'SELECT brief FROM vp3_ad_published_revisions WHERE brand=? AND campaign=? AND revision=?',[$owner,$id,$rev]);
            $reports[$rev]=['brief'=>$art?json_decode($art['brief'],true):null,'metrics'=>ad_performance_display(ad_revision_performance($db,$owner,$id,$rev))];
        }
        return $reports;
    });
    $marketing=vp3_specialist_runtime_access_v1($db,$user,'marketing')['allowed'];
}catch(Throwable $e){
    $code=(int)$e->getCode();http_response_code(in_array($code,[403,404,409,422],true)?$code:500);
    exit($e instanceof DomainException?htmlspecialchars($e->getMessage(),ENT_QUOTES,'UTF-8'):'Campaign performance unavailable.');
}
$product=json_decode($campaign['brief'],true)['product'];
?><!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<title>Compare campaign performance · Advertising Specialist</title><link rel="stylesheet" href="<?=e(url('/advertising.css'))?>"></head>
<body><main class="campaign-performance"><a href="<?=e(url('/advertising.php?id='.$id))?>">Back to campaign</a>
<h1>Compare campaign performance</h1><h2><?=e($product)?></h2>
<?php if(!$versions):?><p>Publish this campaign to start tracking performance.</p><?php else:?>
<p>Lifetime live activity. Saves, purchases and refunds follow the original placement. Private tests are excluded.</p>
<?php if(count($versions)>1):?><form method="get" class="pair"><input type="hidden" name="id" value="<?=e($id)?>">
<?php foreach(['a'=>['First revision',$left],'b'=>['Second revision',$right]] as $field=>[$label,$current]):?><label><?=e($label)?><select name="<?=$field?>">
<?php foreach($versions as $rev):?><option value="<?=$rev?>" <?=$rev===$current?'selected':''?>>Revision <?=$rev?></option><?php endforeach;?></select></label><?php endforeach;?>
<button>Compare revisions</button></form><?php if($same):?><p role="status">Choose a different second revision for a side-by-side comparison.</p><?php endif;?><?php else:?><p>Your next published revision will appear alongside this one.</p><?php endif;?>
<table><caption>Live results by published revision</caption><thead><tr><th scope="col">Metric</th>
<?php foreach($reports as $rev=>$report):?><th scope="col">Revision <?=$rev?>
<?php if($report['brief']):?><img src="<?=e($address.'&image='.$rev)?>" alt="<?=e($report['brief']['product'].' artwork for revision '.$rev)?>">
<?php else:?><small>Historical artwork unavailable</small><?php endif;?></th><?php endforeach;?></tr></thead><tbody>
<?php foreach(array_keys(reset($reports)['metrics']) as $label):?><tr><th scope="row"><?=e($label)?></th>
<?php foreach($reports as $report):?><td><?=e((string)$report['metrics'][$label])?></td><?php endforeach;?></tr><?php endforeach;?>
<?php if($marketing):?><tr><th scope="row">Creative review</th><?php foreach($reports as $rev=>$report):?><td><?php if($report['brief']):?>
<form method="post" action="<?=e($address)?>"><?=csrf_field()?><input type="hidden" name="revision" value="<?=$rev?>">
<button aria-label="Review revision <?=$rev?> with Marketing">Review with Marketing</button></form><?php endif;?></td><?php endforeach;?></tr><?php endif;?>
</tbody></table>
<p>Clicks include shared affiliate links. Ad click-through rate counts clicked ads per render. Purchase rate counts clicks with at least one paid order. A dash means there is no denominator yet.</p>
<p>Refund amounts cover eligible merchandise reported to VP3. Net affiliate commission includes reported outside commissions and reversals.</p>
<?php endif;?></main></body></html>
