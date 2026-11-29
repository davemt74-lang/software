<?php
declare(strict_types=1);

require_once __DIR__.'/coding-canvas-library-image-v1.php';
require_once __DIR__.'/agent-image-reference-v1.php';

function vp3_coding_canvas_images_edit_need_v1(array $settings): void
{
    if(empty($settings['edit_enabled']))throw new RuntimeException('The owner has not enabled image editing for this app version.',403);
}

function vp3_coding_canvas_images_reference_id_v1(mixed $source): string
{
    if(!is_string($source)||!preg_match('/\A(?:[a-f0-9]{8}(?:-[a-f0-9]{4}){3}-[a-f0-9]{12}|attached:[a-f0-9]{64})\z/D',$source)){
        throw new InvalidArgumentException('Choose a saved image from this app or its approved attached photo.',422);
    }
    return $source;
}

/** The app can name its own verified output or one owner-attached photo, never an arbitrary asset ID. */
function vp3_coding_canvas_images_reference_read_v1(PDO $pdo,array $ctx,array $settings,string $source,bool $lock=false,bool $pixels=false): array
{
    vp3_coding_canvas_images_edit_need_v1($settings);$source=vp3_coding_canvas_images_reference_id_v1($source);$reuseGrant=null;
    if(str_starts_with($source,'attached:')){
        $canvas=vp3_coding_canvas_require_row_v1($pdo,(int)$ctx['user']['id'],(int)$ctx['canvas']['agent_id'],$ctx['canvas']['id'],$lock);
        $manifest=vp3_coding_canvas_library_image_manifest_v1($pdo,$canvas,(int)$ctx['version']['id']);
        if(!$manifest['image']||!hash_equals('attached:'.$manifest['token'],$source))throw new RuntimeException('The approved app reference photo changed. Reopen the app.',409);
        $image=vp3_image_reference_source_v1($pdo,$ctx['user'],(int)$manifest['image']['id'],$lock);
        if(strlen($image['bytes'])>VP3_CODING_CANVAS_LIBRARY_IMAGE_BYTES_V1||!hash_equals($manifest['image']['digest'],$image['sha256'])){
            throw new RuntimeException('The approved app reference photo changed.',409);
        }
    }else{
        $binding=vp3_coding_canvas_images_binding_v1($pdo,$ctx,$settings,$source);
        $reuseGrant=$binding['reuse_grant']??null;
        $row=vp3_image_row_v1($pdo,$ctx['user'],$source);$job=vp3_image_view_v1($pdo,$ctx['user'],$row);
        if($job['status']!=='completed'||!is_array($job['asset'])||$job['asset']['available']!==true
            ||(int)($binding['output_asset_id']??0)!==(int)$job['asset']['id']||!is_string($binding['output_hash']??null)
            ||!vp3_coding_canvas_images_asset_verified_v1($pdo,$row,$job['asset']))throw new RuntimeException('This app image is not a verified saved result.',409);
        $image=vp3_image_reference_source_v1($pdo,$ctx['user'],(int)$binding['output_asset_id'],$lock);
        if(!hash_equals($binding['output_hash'],$image['sha256']))throw new RuntimeException('The saved app reference image changed.',409);
    }
    $bytes=$image['bytes'];unset($image['bytes']);
    return ['proof'=>['source_id'=>$source,'image'=>$image,...($reuseGrant===null?[]:['reuse_grant'=>$reuseGrant])],
        'pixels'=>$pixels?'data:'.$image['mime_type'].';base64,'.base64_encode($bytes):null];
}

function vp3_coding_canvas_images_plan_hash_v1(array $plan,?array $reference): string
{
    // Preserve every admitted manual/generation hash from the previous release.
    return hash('sha256',json_encode($reference===null?$plan:['plan'=>$plan,'reference'=>$reference],JSON_THROW_ON_ERROR));
}

/** The existing executor rechecks the frozen reference before dispatch and publication. */
function vp3_coding_canvas_image_reference_job_source_v1(PDO $pdo,array $user,array $row,array $config,bool $lock=false,bool $pixels=false): ?string
{
    if(($config['mode']??null)!=='canvas_app'||!is_array($config['reference']??null)
        ||!is_string($config['canvas_app']['reference_source']??null))throw new RuntimeException('canvas_app_source_changed');
    $q=$pdo->prepare('SELECT * FROM vp3_coding_canvas_image_requests_v1 WHERE generation_id=? AND owner_user_id=?');
    $q->execute([$row['generation_id'],(int)$user['id']]);$binding=$q->fetch(PDO::FETCH_ASSOC);
    if(!$binding||$binding['reference_json']===null||(int)$row['agent_id']!==(int)$binding['agent_id']
        ||(int)$row['conversation_id']!==(int)$binding['conversation_id'])throw new RuntimeException('canvas_app_source_changed');
    $reference=json_decode($binding['reference_json'],true,16,JSON_THROW_ON_ERROR);
    if(($reference['source_id']??null)!==$config['canvas_app']['reference_source']||($reference['image']??null)!==$config['reference']){
        throw new RuntimeException('canvas_app_source_changed');
    }
    $ctx=vp3_coding_canvas_images_context_v1($pdo,$user,(int)$binding['agent_id'],(int)$binding['conversation_id'],
        $binding['canvas_id'],(int)$binding['revision']);
    $settings=vp3_coding_canvas_images_need_v1($pdo,$ctx,null,false);
    $read=vp3_coding_canvas_images_reference_read_v1($pdo,$ctx,$settings,$reference['source_id'],$lock,$pixels);
    if($read['proof']!==$reference)throw new RuntimeException('canvas_app_source_changed');
    return $read['pixels'];
}
