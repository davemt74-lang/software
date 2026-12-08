<?php
declare(strict_types=1);

function ad_art_install(PDO $db): void
{
    $db->exec("CREATE TABLE IF NOT EXISTS vp3_ad_art_drafts (
        test_id CHAR(32) PRIMARY KEY, photo MEDIUMBLOB NOT NULL, original MEDIUMBLOB NOT NULL,
        original_mime VARCHAR(32) NOT NULL, source_asset BIGINT NOT NULL, category VARCHAR(80) NOT NULL,
        terms TEXT NOT NULL, artwork MEDIUMBLOB NULL, mime VARCHAR(32) NOT NULL DEFAULT '',
        version INT NOT NULL DEFAULT 0, comparison TEXT NULL, published_revision INT NOT NULL DEFAULT 0)");
}

function ad_art_test(PDO $db,int $owner,string $id,bool $lock=false): array
{
    $test=ad_row($db,'SELECT * FROM vp3_ad_tests WHERE id=? AND owner=?'.($lock?ad_lock($db):''),[$id,$owner]);
    if(!$test)throw new DomainException('Private campaign test unavailable.',404);
    return $test;
}

function ad_art_capture(PDO $db,int $owner,string $id,string $photo): void
{
    if(vp3_ad_image_type($photo)!=='image/jpeg')throw new InvalidArgumentException('Use the product photo from this test.');
    ad_tx($db,static function()use($db,$owner,$id,$photo){
        $test=ad_art_test($db,$owner,$id,true);
        $snap=json_decode($test['snapshot'],true);
        if(!isset($snap['photo_evidence'])||!hash_equals($snap['photo_evidence']['sha256'],hash('sha256',$photo)))
            throw new DomainException('Run the private test again with the original product photo.',409);
        $campaign=ad_test_campaign($db,$owner,vp3_ad_key(['id'=>$test['campaign'],'revision'=>$test['revision']]),true);
        if(ad_row($db,'SELECT test_id FROM vp3_ad_art_drafts WHERE test_id=?',[$id]))return;
        $brief=json_decode($campaign['brief'],true);
        ad_query($db,'INSERT INTO vp3_ad_art_drafts(test_id,photo,original,original_mime,source_asset,category,terms) VALUES(?,?,?,?,?,?,?)',
            [$id,$photo,$campaign['artwork'],$campaign['mime'],$snap['photo_evidence']['source_asset'],$campaign['category'],json_encode($brief['keywords'],JSON_THROW_ON_ERROR)]);
    });
}

/** A Marketing Canvas return must use the saved pixels and source of this private rehearsal. */
function ad_art_saved_graphic(PDO $db,array $user,array $test,array $draft,string $creative): string
{
    if(!table_exists('agent_commerce_promotions_v1'))throw new DomainException('Saved design unavailable.',404);
    $row=ad_row($db,"SELECT asset_id,asset_sha256 FROM agent_commerce_promotions_v1
        WHERE id=? AND owner_user_id=? AND agent_id=? AND conversation_id=? AND source_asset_id=?
        AND source_sha256=? AND status IN ('saved','published','paused')",
        [$creative,$user['id'],$test['agent_id'],$test['chat_id'],$draft['source_asset'],hash('sha256',$draft['original'])]);
    if(!$row)throw new DomainException('Choose a saved Marketing design for this campaign artwork.',404);
    require_once __DIR__.'/initiative-work-product-v1.php';
    $asset=ad_row($db,"SELECT file_path,metadata_json FROM user_media_assets WHERE id=? AND user_id=? AND source='promotion_design'",[$row['asset_id'],$user['id']]);
    $path=$asset?initiative_work_product_file_v1((int)$user['id'],$asset['file_path']):null;
    $bytes=$path?file_get_contents($path,false,null,0,2097153):false;
    if($bytes===false||strlen($bytes)>2097152)throw new DomainException('The saved design is unavailable or exceeds the 2 MB advertising image limit.',422);
    if((json_decode($asset['metadata_json'],true)['creative_id']??null)!==$creative||!hash_equals($row['asset_sha256'],hash('sha256',$bytes)))throw new DomainException('The saved artwork changed.',409);
    return $bytes;
}

function ad_art_update(PDO $db,array $user,string $id,int $version,string $action,array $input,?string $image=null): void
{
    ad_tx($db,static function()use($db,$user,$id,$version,$action,$input,$image){
        $owner=(int)$user['id'];$test=ad_art_test($db,$owner,$id,true);
        $draft=ad_row($db,'SELECT * FROM vp3_ad_art_drafts WHERE test_id=?'.ad_lock($db),[$id]);
        if(!$draft||(int)$draft['version']!==$version)throw new DomainException('The draft changed. Reopen it to review the latest version.',409);
        if($draft['published_revision']){
            if($action==='publish')return;
            throw new DomainException('This revision was published. Start a new private test to make further changes.',409);
        }
        $key='ad-'.$test['campaign'].'-'.$test['revision'];
        $base=ad_test_campaign($db,$owner,$key,true);
        $brief=json_decode($base['brief'],true);
        if($action==='save'){
            if(!empty($input['creative']))$image=ad_art_saved_graphic($db,$user,$test,$draft,$input['creative']);
            $image??=$draft['artwork'];
            if(!$image)throw new InvalidArgumentException('Preview a Marketing design before saving.');
            $mime=vp3_ad_image_type($image);
            $category=vp3_ad_term(vp3_ad_field($input,'category',80));
            $terms=array_values(array_unique(array_filter(array_merge([$category],array_map('vp3_ad_term',explode(',',vp3_ad_field($input,'keywords',600,false)))),'strlen')));
            if(!$category||count($terms)>24||max(array_map('mb_strlen',$terms))>80)throw new InvalidArgumentException('Review the product category and advertising keywords.');
            ad_query($db,'UPDATE vp3_ad_art_drafts SET artwork=?,mime=?,category=?,terms=?,version=version+1,comparison=NULL WHERE test_id=?',
                [$image,$mime,$category,json_encode($terms,JSON_THROW_ON_ERROR),$id]);
            return;
        }
        if(!$version)throw new DomainException('Save the artwork to a draft first.',409);
        if($action==='retest'){
            require_once __DIR__.'/try-on-campaign-test.php';
            $e=json_decode($test['snapshot'],true)['photo_evidence'];
            if(!hash_equals($e['sha256'],hash('sha256',$draft['photo'])))throw new DomainException('The original photo is unavailable.',409);
            $observation=ad_test_observe($e['pixels'],$e['color']);
            $candidate=$base;$candidate['category']=$draft['category'];
            $candidate['brief']=json_encode(array_replace($brief,['keywords'=>json_decode($draft['terms'],true)]),JSON_THROW_ON_ERROR);
            $result=['version'=>$version,'description'=>$observation['description'],'keywords'=>$observation['advertising_keywords']];
            foreach(['original'=>$base,'draft'=>$candidate] as $label=>$row){
                $match=vp3_ad_rank($db,$observation,$row,true);
                $result[$label]=['won'=>$match['winner']===$key,'winner'=>$match['campaign']['product']??null,'reason'=>$match['reason']];
            }
            ad_query($db,'UPDATE vp3_ad_art_drafts SET comparison=? WHERE test_id=?',[json_encode($result,JSON_THROW_ON_ERROR),$id]);
            return;
        }
        if($action!=='publish'||($input['confirm']??'')!=='publish'||(json_decode($draft['comparison']??'null',true)['version']??0)!==$version)
            throw new DomainException('Retest and confirm the current draft before publishing.',409);
        if($base['product_id']&&!ad_row($db,'SELECT id FROM agent_commerce_products_v800 WHERE id=? AND owner_user_id=? AND is_active=1'.ad_lock($db),[$base['product_id'],$owner]))
            throw new DomainException('The catalog product is unavailable.',409);
        if(!empty($brief['store'])&&!ad_row($db,'SELECT id FROM vp3_aff_stores WHERE id=? AND brand=? AND active=1'.ad_lock($db),[$brief['store'],$owner]))
            throw new DomainException('Reconnect the affiliate store before publishing.',409);
        $brief['keywords']=json_decode($draft['terms'],true);
        $changed=ad_query($db,"UPDATE vp3_ad_campaigns_v1 SET artwork=?,mime=?,category=?,brief=?,status='active',revision=revision+1,updated_at=?
            WHERE id=? AND owner_user_id=? AND revision=?",[$draft['artwork'],$draft['mime'],$draft['category'],json_encode($brief,JSON_THROW_ON_ERROR),gmdate('Y-m-d H:i:s'),$test['campaign'],$owner,$test['revision']]);
        if($changed->rowCount()!==1)throw new DomainException('Campaign changed. Start a fresh private test.',409);
        ad_archive_published($db,$test['campaign']);
        ad_query($db,'UPDATE vp3_ad_art_drafts SET published_revision=? WHERE test_id=?',[(int)$test['revision']+1,$id]);
    });
}
