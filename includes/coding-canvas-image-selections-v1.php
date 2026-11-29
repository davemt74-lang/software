<?php
declare(strict_types=1);

require_once __DIR__.'/coding-canvas-image-areas-v1.php';

function vp3_coding_canvas_image_selection_context_v1(PDO $pdo,array $user,int $agent,int $chat,string $id,int $revision,string $permission): array
{
    $ctx=vp3_coding_canvas_images_context_v1($pdo,$user,$agent,$chat,$id,$revision);
    $ctx['settings']=vp3_coding_canvas_images_need_v1($pdo,$ctx,$permission);
    if(defined('VP3_PHONE_AGENT_NATIVE_V1')){
        $actor=vp3_coding_canvas_images_actor_v1($pdo);
        if($pdo->inTransaction())vp3_coding_canvas_images_actor_current_v1($pdo,$ctx,$ctx['settings'],$actor);
    }
    $ctx['areas']=vp3_coding_canvas_image_areas_v1($ctx['version']['artifact']['html']);
    return $ctx;
}

function vp3_coding_canvas_image_selection_row_v1(PDO $pdo,array $ctx): ?array
{
    $q=$pdo->prepare('SELECT * FROM vp3_coding_canvas_image_selections_v1 WHERE canvas_id=? AND revision=?');$q->execute([$ctx['canvas']['id'],(int)$ctx['version']['id']]);$row=$q->fetch(PDO::FETCH_ASSOC)?:null;
    if($row&&((int)$row['owner_user_id']!==(int)$ctx['user']['id']||(int)$row['agent_id']!==(int)$ctx['canvas']['agent_id']||(int)$row['conversation_id']!==$ctx['origin']||!hash_equals($row['source_hash'],$ctx['version']['source_hash'])))throw new RuntimeException('The saved image areas changed.',409);
    return $row;
}

function vp3_coding_canvas_image_selection_token_v1(array $ctx,?array $row): string
{
    return hash('sha256',json_encode(['canvas-image-selections-v1',$ctx['canvas']['id'],(int)$ctx['version']['id'],$ctx['version']['source_hash'],(int)($row['selection_version']??0)],JSON_THROW_ON_ERROR));
}

/** Read and freeze a canonical output, including its exact earlier-version approval identity. */
function vp3_coding_canvas_image_selection_source_v1(PDO $pdo,array $ctx,string $id,bool $verifyBytes=true): array
{
    $binding=vp3_coding_canvas_images_binding_v1($pdo,$ctx,$ctx['settings'],$id);
    $job=vp3_coding_canvas_images_view_v1($pdo,$ctx['user'],(int)$ctx['canvas']['agent_id'],$ctx['chat'],$ctx['canvas']['id'],(int)$ctx['version']['id'],$ctx['settings']['revision_token'],$id);
    if(!$job['image_available'])throw new RuntimeException('Choose a completed, available image from this app.',409);
    // Polls recheck current receipt, ownership and approval without hashing large PNGs every five seconds.
    // A deliberate choice and every pixel response still verify the full immutable bytes.
    if($verifyBytes){
        try{$image=vp3_image_reference_source_v1($pdo,$ctx['user'],(int)$binding['output_asset_id'],$pdo->inTransaction());}
        catch(DomainException $error){throw new RuntimeException('The saved image is no longer available.',409,$error);}
        if(!hash_equals($binding['output_hash'],$image['sha256']))throw new RuntimeException('The saved image changed.',409);
    }
    return ['proof'=>['generation_id'=>$id,'asset_id'=>(int)$binding['output_asset_id'],'hash'=>$binding['output_hash'],'reuse_grant'=>$binding['reuse_grant']??null],'title'=>$job['title']];
}

function vp3_coding_canvas_image_selection_available_v1(PDO $pdo,array $ctx,mixed $proof): ?array
{
    if(!is_array($proof)||!is_string($proof['generation_id']??null))return null;
    try{$source=vp3_coding_canvas_image_selection_source_v1($pdo,$ctx,$proof['generation_id'],false);return $source['proof']===$proof?$source:null;}
    catch(PDOException $e){throw $e;}catch(RuntimeException|InvalidArgumentException|JsonException){return null;}
}

function vp3_coding_canvas_image_selection_projection_v1(PDO $pdo,array $ctx,?array $row): array
{
    $saved=$row?json_decode($row['selections_json'],true,16,JSON_THROW_ON_ERROR):[];$areas=[];
    foreach($ctx['areas'] as $area){
        $value=$saved[$area['name']]??[];$current=vp3_coding_canvas_image_selection_available_v1($pdo,$ctx,$value['current']??null);
        $previous=vp3_coding_canvas_image_selection_available_v1($pdo,$ctx,$value['previous']??null);
        $areas[]=$area+['image_id'=>$current['proof']['generation_id']??null,'title'=>$current['title']??'',
            'has_selection'=>isset($value['current']),'available'=>$current!==null,'can_undo'=>$previous!==null,
            'previous_image_id'=>$previous['proof']['generation_id']??null,'previous_title'=>$previous['title']??''];
    }
    return ['areas'=>$areas,'revision_token'=>vp3_coding_canvas_image_selection_token_v1($ctx,$row)];
}

function vp3_coding_canvas_image_selections_v1(PDO $pdo,array $user,int $agent,int $chat,string $id,int $revision,string $permission): array
{
    $ctx=vp3_coding_canvas_image_selection_context_v1($pdo,$user,$agent,$chat,$id,$revision,$permission);
    return vp3_coding_canvas_image_selection_projection_v1($pdo,$ctx,vp3_coding_canvas_image_selection_row_v1($pdo,$ctx));
}

/** Metadata-only selection receipts: no generation, copies, allowance use, or second execution queue. */
function vp3_coding_canvas_image_selection_save_v1(PDO $pdo,array $user,int $agent,int $chat,string $id,int $revision,string $permission,
    string $expected,string $request,string $area,string $operation,?string $image,mixed $automatic=null): array
{
    vp3_coding_canvas_id_v1($request);
    if(!preg_match('/\A[a-f0-9]{64}\z/D',$expected)||!preg_match('/\A[a-z][a-z0-9_-]{0,39}\z/D',$area)||!in_array($operation,['select','undo'],true)
        ||($operation==='undo'&&($image!==null||$automatic!==null)))throw new InvalidArgumentException('Choose an exact image area and saved selection.',422);
    if($image!==null)vp3_coding_canvas_id_v1($image);
    $auto=$automatic===null?null:vp3_coding_canvas_images_automatic_v1($automatic);
    return vp3_coding_canvas_atomic_v1($pdo,(int)$user['id'],static function()use($pdo,$user,$agent,$chat,$id,$revision,$permission,$expected,$request,$area,$operation,$image,$auto):array{
        $ctx=vp3_coding_canvas_image_selection_context_v1($pdo,$user,$agent,$chat,$id,$revision,$permission);
        vp3_coding_canvas_images_permission_row_v1($pdo,$ctx['canvas'],true);vp3_coding_canvas_images_automatic_need_v1($ctx['settings'],$auto);
        if(!in_array($area,array_column($ctx['areas'],'name'),true))throw new InvalidArgumentException('Choose an image area declared in this saved app version.',422);
        $key=hash('sha256',json_encode(['canvas-image-selection-operation-v1',(int)$user['id'],$agent,$ctx['origin'],$id,$revision,$ctx['version']['source_hash'],$auto===null?$request:[$area,$auto]],JSON_THROW_ON_ERROR));
        $plan=hash('sha256',json_encode([$area,$operation,$image,$auto,$auto===null?$expected:null],JSON_THROW_ON_ERROR));
        $row=vp3_coding_canvas_image_selection_row_v1($pdo,$ctx);
        $q=$pdo->prepare('SELECT plan_hash,committed_version FROM vp3_coding_canvas_image_selection_ops_v1 WHERE operation_key=?');$q->execute([$key]);$receipt=$q->fetch(PDO::FETCH_ASSOC);
        if($receipt){
            if(!hash_equals($receipt['plan_hash'],$plan))throw new RuntimeException('This image selection request already has a different choice.',409);
            return vp3_coding_canvas_image_selection_projection_v1($pdo,$ctx,$row)+['duplicate'=>true,'applied'=>(int)$receipt['committed_version']===(int)($row['selection_version']??0)];
        }
        if(!hash_equals(vp3_coding_canvas_image_selection_token_v1($ctx,$row),$expected))throw new RuntimeException('The saved image choices changed. Reload image areas before saving.',409);
        $saved=$row?json_decode($row['selections_json'],true,16,JSON_THROW_ON_ERROR):[];$old=$saved[$area]??['current'=>null,'previous'=>null];
        if($operation==='undo'){
            $prior=vp3_coding_canvas_image_selection_available_v1($pdo,$ctx,$old['previous']);
            if(!$prior)throw new RuntimeException('The previous image is no longer available for this app.',409);
            vp3_coding_canvas_image_selection_source_v1($pdo,$ctx,$prior['proof']['generation_id']);
            $next=['current'=>$prior['proof'],'previous'=>$old['current']];
        }else{
            $source=$image===null?null:vp3_coding_canvas_image_selection_source_v1($pdo,$ctx,$image);
            $next=['current'=>$source['proof']??null,'previous'=>$old['current']];
            if($next['current']===$old['current'])$next=$old;
        }
        $saved[$area]=$next;$version=(int)($row['selection_version']??0)+1;
        $data=json_encode($saved,JSON_THROW_ON_ERROR);
        if($row){$q=$pdo->prepare('UPDATE vp3_coding_canvas_image_selections_v1 SET selection_version=?,selections_json=? WHERE canvas_id=? AND revision=?');$q->execute([$version,$data,$id,$revision]);}
        else{$q=$pdo->prepare('INSERT INTO vp3_coding_canvas_image_selections_v1(canvas_id,revision,owner_user_id,agent_id,conversation_id,source_hash,selection_version,selections_json) VALUES(?,?,?,?,?,?,?,?)');$q->execute([$id,$revision,(int)$user['id'],$agent,$ctx['origin'],$ctx['version']['source_hash'],$version,$data]);}
        $pdo->prepare('INSERT INTO vp3_coding_canvas_image_selection_ops_v1(operation_key,canvas_id,revision,plan_hash,committed_version,created_at) VALUES(?,?,?,?,?,?)')->execute([$key,$id,$revision,$plan,$version,gmdate('Y-m-d H:i:s')]);
        $ctx=vp3_coding_canvas_image_selection_context_v1($pdo,$user,$agent,$chat,$id,$revision,$permission);
        return vp3_coding_canvas_image_selection_projection_v1($pdo,$ctx,vp3_coding_canvas_image_selection_row_v1($pdo,$ctx))+['duplicate'=>false,'applied'=>true];
    });
}

/** Recheck both selected proof and paired authority after file I/O, before releasing trusted pixels. */
function vp3_coding_canvas_image_selection_pixels_v1(PDO $pdo,array $user,int $agent,int $chat,string $id,int $revision,string $permission,string $expected,string $area): array
{
    $ctx=vp3_coding_canvas_image_selection_context_v1($pdo,$user,$agent,$chat,$id,$revision,$permission);$row=vp3_coding_canvas_image_selection_row_v1($pdo,$ctx);
    if(!hash_equals(vp3_coding_canvas_image_selection_token_v1($ctx,$row),$expected))throw new RuntimeException('The saved image choices changed.',409);
    $view=vp3_coding_canvas_image_selection_projection_v1($pdo,$ctx,$row);$slot=array_column($view['areas'],null,'name')[$area]??null;
    if(!$slot||!$slot['available'])throw new RuntimeException('This image area has no available saved image.',404);
    try{$pixels=vp3_coding_canvas_images_pixels_v1($pdo,$user,$agent,$chat,$id,$revision,$permission,$slot['image_id']);}
    catch(DomainException $error){throw new RuntimeException('The saved image is no longer available.',409,$error);}
    $last=vp3_coding_canvas_image_selections_v1($pdo,$user,$agent,$chat,$id,$revision,$permission);
    $current=array_column($last['areas'],null,'name')[$area]??null;
    if(!hash_equals($expected,$last['revision_token'])||!$current||!$current['available']||$current['image_id']!==$pixels['id'])throw new RuntimeException('The saved image choices changed while loading.',409);
    return $pixels+['area'=>$area,'revision_token'=>$expected];
}
