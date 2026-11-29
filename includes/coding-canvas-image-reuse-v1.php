<?php
declare(strict_types=1);

/** Explicit owner approvals reuse immutable canonical outputs, never another execution queue. */
function vp3_coding_canvas_image_reuse_rows_v1(PDO $pdo,array $ctx): array
{
    $q=$pdo->prepare('SELECT * FROM vp3_coding_canvas_image_reuse_v1 WHERE owner_user_id=? AND canvas_id=? AND revision=? AND source_hash=? ORDER BY generation_id');
    $q->execute([(int)$ctx['user']['id'],$ctx['canvas']['id'],(int)$ctx['version']['id'],$ctx['version']['source_hash']]);
    return $q->fetchAll(PDO::FETCH_ASSOC);
}

function vp3_coding_canvas_image_reuse_token_v1(PDO $pdo,array $ctx,array $rows): string
{
    $permission=vp3_coding_canvas_images_permission_row_v1($pdo,$ctx['canvas']);
    return hash('sha256',json_encode(['canvas-image-reuse-v1',$ctx['canvas']['id'],(int)$ctx['version']['id'],$ctx['version']['source_hash'],
        (int)($permission['reuse_version']??0),array_map(static fn(array $r):array=>[$r['generation_id'],(int)$r['output_asset_id'],$r['output_hash'],$r['grant_id']],$rows)],JSON_THROW_ON_ERROR));
}

function vp3_coding_canvas_image_reuse_need_v1(PDO $pdo,array $ctx,array $binding): string
{
    foreach(vp3_coding_canvas_image_reuse_rows_v1($pdo,$ctx) as $grant){
        if($grant['generation_id']!==$binding['generation_id'])continue;
        if((int)$grant['agent_id']===(int)$ctx['canvas']['agent_id']&&(int)$grant['conversation_id']===$ctx['origin']
            &&(int)$grant['output_asset_id']===(int)$binding['output_asset_id']&&is_string($binding['output_hash'])
            &&hash_equals($grant['output_hash'],$binding['output_hash'])&&preg_match('/\A[a-f0-9]{64}\z/D',$grant['grant_id']))return $grant['grant_id'];
    }
    throw new RuntimeException('This earlier image is not approved for this app version.',404);
}

/** Resolve a previous version's completed output without inheriting its execution permissions. */
function vp3_coding_canvas_image_reuse_source_v1(PDO $pdo,array $ctx,string $generation): array
{
    $generation=vp3_coding_canvas_id_v1($generation);
    $q=$pdo->prepare('SELECT * FROM vp3_coding_canvas_image_requests_v1 WHERE generation_id=? AND owner_user_id=? AND canvas_id=?');
    $q->execute([$generation,(int)$ctx['user']['id'],$ctx['canvas']['id']]);$binding=$q->fetch(PDO::FETCH_ASSOC);
    if(!$binding||(int)$binding['agent_id']!==(int)$ctx['canvas']['agent_id']||(int)$binding['conversation_id']!==$ctx['origin']
        ||(int)$binding['revision']>=(int)$ctx['version']['id'])throw new RuntimeException('Choose an image from an earlier version of this app.',404);
    $version=vp3_coding_canvas_read_v1($pdo,$ctx['user'],(int)$ctx['canvas']['agent_id'],$ctx['canvas']['id'],(int)$binding['revision']);
    if(!hash_equals($binding['source_hash'],$version['revision']['source_hash']))throw new RuntimeException('The earlier image version changed.',409);
    $row=vp3_image_row_v1($pdo,$ctx['user'],$generation);$view=vp3_image_view_v1($pdo,$ctx['user'],$row);
    if($view['status']!=='completed'||!is_array($view['asset'])||$view['asset']['available']!==true
        ||(int)$binding['output_asset_id']!==(int)$view['asset']['id']||!is_string($binding['output_hash'])
        ||!vp3_coding_canvas_images_asset_verified_v1($pdo,$row,$view['asset']))throw new RuntimeException('The earlier image is not a verified saved result.',409);
    $image=vp3_image_reference_source_v1($pdo,$ctx['user'],(int)$binding['output_asset_id'],$pdo->inTransaction());
    if(!hash_equals($binding['output_hash'],$image['sha256']))throw new RuntimeException('The earlier image changed.',409);
    return ['binding'=>$binding,'image'=>$image,'view'=>$view];
}

function vp3_coding_canvas_image_reuse_context_v1(PDO $pdo,array $user,int $agent,int $chat,string $id,int $revision,string $permission): array
{
    if(defined('VP3_PHONE_AGENT_NATIVE_V1'))throw new RuntimeException('Open the owner Canvas editor to review earlier images.',403);
    $ctx=vp3_coding_canvas_images_context_v1($pdo,$user,$agent,$chat,$id,$revision,true);
    if($chat!==$ctx['origin'])throw new RuntimeException('Open this app in its original Chat.',403);
    vp3_coding_canvas_images_need_v1($pdo,$ctx,$permission);
    return $ctx;
}

function vp3_coding_canvas_image_reuse_catalog_v1(PDO $pdo,array $user,int $agent,int $chat,string $id,int $revision,string $permission,?string $before=null): array
{
    $ctx=vp3_coding_canvas_image_reuse_context_v1($pdo,$user,$agent,$chat,$id,$revision,$permission);
    $params=[(int)$ctx['user']['id'],$id,$revision];$cursor='';
    if($before!==null){
        $before=vp3_coding_canvas_id_v1($before);$q=$pdo->prepare('SELECT * FROM vp3_coding_canvas_image_requests_v1 WHERE generation_id=? AND owner_user_id=? AND canvas_id=? AND revision<? AND agent_id=? AND conversation_id=?');
        $q->execute([$before,(int)$user['id'],$id,$revision,$agent,$ctx['origin']]);$binding=$q->fetch(PDO::FETCH_ASSOC);
        if(!$binding)throw new RuntimeException('Choose an earlier image from this app.',404);
        $cursor=' AND (created_at<? OR (created_at=? AND request_key<?))';array_push($params,$binding['created_at'],$binding['created_at'],$binding['request_key']);}
    $q=$pdo->prepare('SELECT generation_id FROM vp3_coding_canvas_image_requests_v1 WHERE owner_user_id=? AND canvas_id=? AND revision<?
        AND output_asset_id IS NOT NULL AND output_hash IS NOT NULL'.$cursor.' ORDER BY created_at DESC,request_key DESC LIMIT 13');$q->execute($params);$ids=$q->fetchAll(PDO::FETCH_COLUMN);
    $page=array_slice($ids,0,12);$rows=[];
    foreach($page as $generation){
        try{$source=vp3_coding_canvas_image_reuse_source_v1($pdo,$ctx,$generation);}
        catch(PDOException $e){throw $e;}catch(RuntimeException|InvalidArgumentException|JsonException){continue;}
        $rows[]=['id'=>$generation,'title'=>$source['view']['title'],'source_revision'=>(int)$source['binding']['revision'],'available'=>true];
    }
    $grants=vp3_coding_canvas_image_reuse_rows_v1($pdo,$ctx);
    // Always show every current approval, including a missing file, so the owner can remove it.
    foreach($grants as $grant){
        if(in_array($grant['generation_id'],array_column($rows,'id'),true))continue;
        $entry=['id'=>$grant['generation_id'],'title'=>'Unavailable saved image','source_revision'=>null,'available'=>false];
        $q=$pdo->prepare('SELECT revision FROM vp3_coding_canvas_image_requests_v1 WHERE generation_id=? AND owner_user_id=? AND canvas_id=? AND agent_id=? AND conversation_id=?');
        $q->execute([$grant['generation_id'],(int)$user['id'],$id,$agent,$ctx['origin']]);$origin=$q->fetchColumn();
        if($origin!==false){$entry['source_revision']=(int)$origin;
            try{$view=vp3_image_view_v1($pdo,$ctx['user'],vp3_image_row_v1($pdo,$ctx['user'],$grant['generation_id']));
                $entry['title']=$view['title'];$entry['available']=$view['status']==='completed'&&!empty($view['asset']['available']);}
            catch(PDOException $e){throw $e;}catch(RuntimeException|InvalidArgumentException|JsonException){}
        }
        $rows[]=$entry;
    }
    return ['rows'=>$rows,'selected'=>array_column($grants,'generation_id'),'revision_token'=>vp3_coding_canvas_image_reuse_token_v1($pdo,$ctx,$grants),
        'next_before'=>count($ids)>12?$page[count($page)-1]:null];
}

function vp3_coding_canvas_image_reuse_save_v1(PDO $pdo,array $user,int $agent,int $chat,string $id,int $revision,string $permission,string $expected,array $selected): array
{
    if(!array_is_list($selected)||count($selected)>20||count(array_unique($selected,SORT_REGULAR))!==count($selected)
        ||!preg_match('/\A[a-f0-9]{64}\z/D',$expected))throw new InvalidArgumentException('Choose up to 20 earlier images and review the current selection.',422);
    foreach($selected as $generation)if(!is_string($generation)||!preg_match('/\A[a-f0-9]{8}(?:-[a-f0-9]{4}){3}-[a-f0-9]{12}\z/D',$generation))throw new InvalidArgumentException('Choose saved image identities.',422);
    return vp3_coding_canvas_atomic_v1($pdo,(int)$user['id'],static function()use($pdo,$user,$agent,$chat,$id,$revision,$permission,$expected,$selected):array{
        $ctx=vp3_coding_canvas_image_reuse_context_v1($pdo,$user,$agent,$chat,$id,$revision,$permission);
        vp3_coding_canvas_images_permission_row_v1($pdo,$ctx['canvas'],true);
        $old=vp3_coding_canvas_image_reuse_rows_v1($pdo,$ctx);
        if(!hash_equals(vp3_coding_canvas_image_reuse_token_v1($pdo,$ctx,$old),$expected))throw new RuntimeException('The approved images changed. Reload before saving your selection.',409);
        $grants=array_column($old,'grant_id','generation_id');$sources=[];
        foreach($selected as $generation){$source=vp3_coding_canvas_image_reuse_source_v1($pdo,$ctx,$generation);$sources[$generation]=[$source['image']['asset_id'],$source['image']['sha256'],$grants[$generation]??bin2hex(random_bytes(32))];}
        $sorted=$selected;sort($sorted);if($sorted===array_column($old,'generation_id'))return vp3_coding_canvas_image_reuse_catalog_v1($pdo,$user,$agent,$chat,$id,$revision,$permission);
        $q=$pdo->prepare('DELETE FROM vp3_coding_canvas_image_reuse_v1 WHERE owner_user_id=? AND canvas_id=? AND revision=?');$q->execute([(int)$user['id'],$id,$revision]);
        $q=$pdo->prepare('INSERT INTO vp3_coding_canvas_image_reuse_v1(canvas_id,revision,generation_id,owner_user_id,agent_id,conversation_id,source_hash,output_asset_id,output_hash,grant_id,created_at) VALUES(?,?,?,?,?,?,?,?,?,?,?)');
        foreach($sources as $generation=>[$asset,$hash,$grantId])$q->execute([$id,$revision,$generation,(int)$user['id'],$agent,$ctx['origin'],$ctx['version']['source_hash'],$asset,$hash,$grantId,gmdate('Y-m-d H:i:s')]);
        $pdo->prepare('UPDATE vp3_coding_canvas_image_permissions_v1 SET reuse_version=reuse_version+1 WHERE canvas_id=?')->execute([$id]);
        return vp3_coding_canvas_image_reuse_catalog_v1($pdo,$user,$agent,$chat,$id,$revision,$permission);
    });
}

function vp3_coding_canvas_image_reuse_pixels_v1(PDO $pdo,array $user,int $agent,int $chat,string $id,int $revision,string $permission,string $generation): array
{
    $ctx=vp3_coding_canvas_image_reuse_context_v1($pdo,$user,$agent,$chat,$id,$revision,$permission);
    $source=vp3_coding_canvas_image_reuse_source_v1($pdo,$ctx,$generation);
    $bytes=$source['image']['bytes'];$title=$source['view']['title'];unset($source);
    vp3_coding_canvas_image_reuse_context_v1($pdo,$user,$agent,$chat,$id,$revision,$permission);
    return ['id'=>$generation,'title'=>$title,'data'=>'data:image/png;base64,'.base64_encode($bytes)];
}
