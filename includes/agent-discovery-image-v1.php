<?php
declare(strict_types=1);

/** Owner-chosen response to a specific completed generation, never its prompt or pixels. */
function vp3_discovery_image_reaction_v1(PDO $pdo,array $user,int $aid,int $cid,array $input,int $now): array
{
    require_once __DIR__.'/agent-image-generation-v1.php';
    $id=$input['generation']??null;$assetId=$input['asset']??null;$aspect=$input['aspect']??null;
    $aspects=['subject'=>'Subject','style'=>'Style','palette'=>'Colors','composition'=>'Composition','none'=>'Pass'];
    if(!is_string($id)||preg_match('/^[a-f0-9-]{36}$/D',$id)!==1||!is_int($assetId)||$assetId<1
        ||!is_string($aspect)||!isset($aspects[$aspect]))throw new InvalidArgumentException('Choose an image and response.',422);
    $row=vp3_image_row_v1($pdo,$user,$id);
    if($cid<1||(int)$row['agent_id']!==$aid||(int)$row['conversation_id']!==$cid)throw new RuntimeException('Image scope changed.',403);
    $view=vp3_image_view_v1($pdo,$user,$row);
    if(($view['status']??'')!=='completed')throw new RuntimeException('Completed image required.',409);
    foreach($view['assets']??[] as $asset){
        if(($asset['id']??0)!==$assetId||($asset['source']??null)!=='openai_image'
            ||($asset['media_type']??'')!=='photo'||($asset['available']??false)!==true)continue;
        $title=vp3_discovery_text_v1($view['title']??'',85)??'Generated image';
        $key=hash('sha256','image|'.$id.'|'.$assetId);
        return ['id'=>$key,'kind'=>'image','topic'=>'Image Studio','title'=>$title,'at'=>$now,
            'answer'=>$aspect==='none'?'pass':'more']+($aspect==='none'?[]:['choice'=>$aspects[$aspect]]);
    }
    throw new RuntimeException('The selected image is unavailable.',409);
}
