<?php
declare(strict_types=1);

/** Fashion-MNIST classifier for the unmetered, catalog-style apparel preview. */
function ad_test_observe(string $sample,string $color): array
{
    $raw=base64_decode($sample,true);
    if(!is_string($raw)||strlen($raw)!==196)throw new InvalidArgumentException('Choose a product photograph.');
    $model=json_decode(file_get_contents(dirname(__DIR__).'/assets/campaign-test/fashion.json'),true,8,JSON_THROW_ON_ERROR);
    $x=array_map(static fn($v)=>$v/255,array_values(unpack('C*',$raw)));
    $layer=static function(array $inputs,array $weights,array $bias,bool $rectify):array{
        $outputs=[];
        foreach($weights as $i=>$row){
            $v=$bias[$i];
            foreach($row as $n=>$w)$v+=$inputs[$n]*$w;
            $outputs[]=$rectify?max(0,$v):$v;
        }
        return $outputs;
    };
    $h=$layer($x,$model['w1'],$model['b1'],true);
    $scores=$layer($h,$model['w2'],$model['b2'],false);$best=max($scores);
    $confidence=1/array_sum(array_map(static fn($s)=>exp($s-$best),$scores));
    if($confidence<0.55||max($x)-min($x)<0.08){
        return ['scenario'=>'photo','analysis'=>'unavailable','description'=>'The apparel category is uncertain. Use a centered product photo on a plain background.',
            'advertising_keywords'=>[],'keywords'=>[],'eligible'=>[],'winner'=>null,'reason'=>'Insufficient visual evidence for a campaign match.'];
    }
    $label=$model['labels'][array_search($best,$scores,true)];
    $color=in_array($color,['red','orange','yellow','green','blue','purple','pink','brown','white','black','gray'],true)?$color:'';
    $terms=[$label];if($label==='t-shirt')$terms[]='shirt';
    if($color!=='')$terms[]=$color;
    $description='The catalog photo appears to show a '.trim($color.' '.$label).'.';
    return ['scenario'=>'photo','analysis'=>'complete','description'=>$description,'keywords'=>$terms,'advertising_keywords'=>$terms,'winner'=>null,'eligible'=>[],'reason'=>''];
}

function vp3_campaign_test_action(PDO $db,array $user,array $principal,array $context,array $in): array
{
    require_once __DIR__.'/agent-specialist-runtime-v1.php';
    $owner=(int)$user['id'];$chat=(int)$context['conversation_id'];$agent=(int)$principal['agent_id'];
    vp3_image_scope_v1($db,$user,$principal,$context);
    vp3_specialist_runtime_assert_v1($db,$user,'advertising');
    if(!table_exists('vp3_ad_tests'))throw new DomainException('Run Database Upgrade to test campaigns.',409);
    $campaign=ad_test_campaign($db,$owner,(string)($in['campaign']??''));
    $brief=json_decode($campaign['brief'],true,16,JSON_THROW_ON_ERROR);
    if($in['action']==='try_on_campaign_info')return ['product'=>$brief['product']];
    if($in['action']==='try_on_campaign_match'){
        $photo=ad_test_observe((string)($in['pixels']??''),(string)($in['color']??''));
        $match=vp3_ad_rank($db,$photo,$campaign);
        $marketingAsset=null;
        if(vp3_specialist_runtime_access_v1($db,$user,'marketing')['allowed']){
            $marketingAsset=vp3_sample_ads_asset($db,$owner,vp3_ad_key($campaign),$brief+$campaign);
        }
        $review=['marketing_asset'=>$marketingAsset,'product'=>$brief['product'],'product_id'=>(int)$campaign['product_id']];
        if($match['analysis']!=='complete')return ['match'=>$match]+$review;
        $evidence=null;
        if($marketingAsset&&preg_match('/^[a-f0-9]{64}$/D',(string)($in['photo_sha256']??''))){
            $evidence=['sha256'=>$in['photo_sha256'],'pixels'=>$in['pixels'],'color'=>(string)($in['color']??''),'source_asset'=>$marketingAsset];
        }
        $r=ad_test_begin($db,$owner,$campaign,$match,(string)($in['request']??''),$chat,$agent,is_array($in['portrait']??null)?$in['portrait']:null,$evidence);
        $saved=json_decode($r['snapshot'],true);
        if($saved['keywords']!==$match['advertising_keywords']||$saved['winner']!==$match['winner'])throw new DomainException('The match changed. Start a fresh test.',409);
        return ['match'=>$match,'test'=>$r['id'],'won'=>$saved['won']]+$review;
    }
    return ad_tx($db,static function()use($db,$user,$in,$owner,$chat,$agent,$campaign){
        vp3_image_lock_owner_v1($db,$owner);
        vp3_image_lock_conversation_v1($db,$owner,$chat,$agent,is_array($in['portrait']??null)?$in['portrait']:null);
        $r=ad_row($db,'SELECT * FROM vp3_ad_tests WHERE id=? AND owner=? AND chat_id=? AND agent_id=? AND campaign=? AND revision=?'.ad_lock($db),
            [(string)($in['test']??''),$owner,$chat,$agent,$campaign['id'],$campaign['revision']]);
        if(!$r)throw new DomainException('Test unavailable in this Chat.',404);
        $s=json_decode($r['snapshot'],true);
        if(!$s['winner'])return ['message'=>0];
        $selected=ad_test_campaign($db,$owner,vp3_ad_key($campaign),true);
        $winner=$s['won']?json_decode($selected['brief'],true)+$selected:vp3_ad_live($db,$s['winner'],true,true);
        if(!$winner)throw new DomainException('The winning campaign changed. Run the test again.',409);
        $brandAsset=vp3_sample_ads_asset($db,$owner,$s['winner'],$winner);
        if($r['message_id'])return ['message'=>(int)$r['message_id']];
        $asset=$brandAsset;$personal=false;
        if(!empty($in['render'])){
            $pref=vp3_ad_likeness($db,$owner,true);
            if(($s['likeness']??null)===$pref&&$pref['version']!==''&&$pref['version']===($in['permission']??null)&&vp3_ad_likeness_matches($pref,$in['portrait']??[])){
                vp3_try_on_reference($db,$user,$agent,$chat,$in['portrait'],true,true);
                $ref=vp3_try_on_reference($db,$user,$agent,$chat,$in['render'],false,true);
                $asset=$ref['id'];$personal=true;
            }
        }
        $actions=[['type'=>'open_url','label'=>'Open private purchase trace','url'=>url('/ad-campaign-test.php?t='.$r['id'])]];
        if($s['won'])$actions[]=['type'=>'open_url','label'=>'Save test to Considering','url'=>url('/ad-campaign-test.php?t='.$r['id'].'#considering')];
        $meta=['source'=>'private_campaign_test','ad_brand'=>$winner['brand'],'ad_product'=>$winner['product'],'test'=>$r['id'],'personalized'=>$personal,'actions'=>$actions,'canvas_media'=>['asset_ids'=>[$asset],'generation_ids'=>[]]];
        $now=gmdate('Y-m-d H:i:s');
        ad_query($db,"INSERT INTO chat_messages(conversation_id,user_id,role,message,context_json,created_at) VALUES(?,NULL,'assistant',?,?,?)",
            [$chat,'Sponsored · Private test · '.$winner['brand']."\n".$winner['product'],json_encode($meta,JSON_THROW_ON_ERROR),$now]);
        $msg=(int)$db->lastInsertId();
        ad_query($db,'UPDATE chat_conversations SET updated_at=? WHERE id=? AND user_id=?',[$now,$chat,$owner]);
        ad_query($db,'UPDATE vp3_ad_tests SET message_id=?,creative=? WHERE id=?',[$msg,$asset,$r['id']]);
        return ['message'=>$msg,'personalized'=>$personal];
    });
}
