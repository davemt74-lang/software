<?php
declare(strict_types=1);
require_once __DIR__.'/coding-canvas-images-v1.php';
require_once __DIR__.'/conversation-images-schema-v1.php';

function vp3_canvas_image_chat_input_v1(mixed $target): array
{
    if(!is_array($target)||array_diff(array_keys($target),['canvas_id','revision','area','selection_token','permission_token'])
        ||count($target)!==5||!is_int($target['revision']??null)||$target['revision']<1
        ||!is_string($target['canvas_id']??null)||!is_string($target['area']??null)
        ||!preg_match('/\A[a-z][a-z0-9_-]{0,39}\z/D',$target['area']))throw new InvalidArgumentException('Choose an exact saved app image area.',422);
    vp3_coding_canvas_id_v1($target['canvas_id']);
    foreach(['selection_token','permission_token'] as $field)if(!is_string($target[$field]??null)||!preg_match('/\A[a-f0-9]{64}\z/D',$target[$field]))throw new InvalidArgumentException('Reopen the current app image area.',422);
    return $target;
}
function vp3_canvas_image_chat_context_v1(PDO $pdo,array $user,int $agent,int $chat,array $target,bool $current=true): array
{
    if(defined('VP3_PHONE_AGENT_NATIVE_V1'))throw new RuntimeException('Use the private owner Chat to edit an app image.',403);
    $target=vp3_canvas_image_chat_input_v1($target);
    $ctx=vp3_coding_canvas_image_selection_context_v1($pdo,$user,$agent,$chat,$target['canvas_id'],$target['revision'],$target['permission_token']);
    if($ctx['origin']!==$chat)throw new RuntimeException('Open this app in its original Chat.',409);
    vp3_coding_canvas_images_edit_need_v1($ctx['settings']);
    $row=vp3_coding_canvas_image_selection_row_v1($pdo,$ctx);$view=vp3_coding_canvas_image_selection_projection_v1($pdo,$ctx,$row);
    $area=array_column($view['areas'],null,'name')[$target['area']]??null;
    if(!$area||($current&&(!hash_equals($view['revision_token'],$target['selection_token'])||!$area['available'])))throw new RuntimeException('The selected app image changed. Choose it again.',409);
    return [$ctx,$view,$area];
}
function vp3_canvas_image_chat_prepare_v1(PDO $pdo,array $user,int $agent,int $chat,array $target): array
{
    [$ctx,,$area]=vp3_canvas_image_chat_context_v1($pdo,$user,$agent,$chat,$target);
    $source=vp3_coding_canvas_image_selection_source_v1($pdo,$ctx,$area['image_id']);
    $asset=media_studio_asset_payload(media_studio_asset((int)$source['proof']['asset_id'],$user));
    return ['target'=>$target,'asset'=>$asset,'source_id'=>$area['image_id'],'label'=>$area['label'],'title'=>$ctx['canvas']['title']];
}
function vp3_canvas_image_chat_queue_v1(PDO $pdo,array $user,array $principal,int $chat,int $turn,array $target,array $plan): array
{
    if(!vp3_conversation_images_ready_v1($pdo))throw new RuntimeException('Run Database Upgrade for app image edits in Chat.',503);
    if(vp3_image_count_v1($plan)!==1)throw new InvalidArgumentException('Edit one selected app image at a time.',422);
    $agent=(int)$principal['agent_id'];[$ctx,,$area]=vp3_canvas_image_chat_context_v1($pdo,$user,$agent,$chat,$target);
    $request=vp3_canvas_image_chat_uuid_v1('request:'.$user['id'].':'.$agent.':'.$chat.':'.$turn);
    $job=vp3_coding_canvas_images_edit_v1($pdo,$user,$agent,$chat,$target['canvas_id'],$target['revision'],$target['permission_token'],$request,
        ['prompt'=>$plan['prompt'],'source'=>$area['image_id'],'background'=>$plan['background']??'opaque']);
    // Canonical admission can recover an active edit. Never silently retarget that job.
    vp3_coding_canvas_atomic_v1($pdo,(int)$user['id'],static function()use($pdo,$user,$agent,$chat,$target,$area,$request,$job):array{
        vp3_canvas_image_chat_context_v1($pdo,$user,$agent,$chat,$target);
        $q=$pdo->prepare('SELECT request_id FROM vp3_coding_canvas_image_requests_v1 WHERE generation_id=? AND owner_user_id=?');$q->execute([$job['id'],(int)$user['id']]);
        if($q->fetchColumn()!==$request)throw new RuntimeException('Another app image edit is already active.',409);
        $row=vp3_canvas_image_chat_row_v1($pdo,$user,$agent,$chat,$job['id']);
        if($row){
            if($row['request_id']!==$request||vp3_canvas_image_chat_target_v1($row)!==$target)throw new RuntimeException('Another app image edit is already active.',409);
            return [];
        }
        $pdo->prepare('INSERT INTO vp3_canvas_image_chat_v1(generation_id,owner_user_id,agent_id,conversation_id,canvas_id,revision,area_name,selection_token,permission_token,source_id,request_id,created_epoch) VALUES(?,?,?,?,?,?,?,?,?,?,?,?)')
            ->execute([$job['id'],(int)$user['id'],$agent,$chat,$target['canvas_id'],$target['revision'],$target['area'],$target['selection_token'],$target['permission_token'],$area['image_id'],$request,time()]);
        return [];
    });
    return vp3_image_view_v1($pdo,$user,vp3_image_row_v1($pdo,$user,$job['id']));
}
function vp3_canvas_image_chat_uuid_v1(string $key): string
{
    $s=hash('sha256',$key);return substr($s,0,8).'-'.substr($s,8,4).'-'.substr($s,12,4).'-'.substr($s,16,4).'-'.substr($s,20,12);
}
function vp3_canvas_image_chat_row_v1(PDO $pdo,array $user,int $agent,int $chat,string $id): ?array
{
    if(!vp3_conversation_images_ready_v1($pdo))return null;
    $q=$pdo->prepare('SELECT * FROM vp3_canvas_image_chat_v1 WHERE generation_id=? AND owner_user_id=? AND agent_id=? AND conversation_id=?');
    $q->execute([$id,(int)$user['id'],$agent,$chat]);return $q->fetch(PDO::FETCH_ASSOC)?:null;
}
function vp3_canvas_image_chat_target_v1(array $row): array
{
    return ['canvas_id'=>$row['canvas_id'],'revision'=>(int)$row['revision'],'area'=>$row['area_name'],'selection_token'=>$row['selection_token'],'permission_token'=>$row['permission_token']];
}
function vp3_canvas_image_chat_receipt_v1(PDO $pdo,array $ctx,array $row,string $operation): ?array
{
    $request=vp3_canvas_image_chat_uuid_v1($operation.':'.$row['generation_id']);
    $key=hash('sha256',json_encode(['canvas-image-selection-operation-v1',(int)$row['owner_user_id'],(int)$row['agent_id'],(int)$row['conversation_id'],$row['canvas_id'],(int)$row['revision'],$ctx['version']['source_hash'],$request],JSON_THROW_ON_ERROR));
    $q=$pdo->prepare('SELECT committed_version FROM vp3_coding_canvas_image_selection_ops_v1 WHERE operation_key=?');$q->execute([$key]);return $q->fetch(PDO::FETCH_ASSOC)?:null;
}
function vp3_canvas_image_chat_projection_v1(PDO $pdo,array $user,array $generation): ?array
{
    $row=vp3_canvas_image_chat_row_v1($pdo,$user,(int)$generation['agent_id'],(int)$generation['conversation_id'],$generation['generation_id']);if(!$row)return null;
    $out=['label'=>$row['area_name'],'can_apply'=>false,'can_undo'=>false,'is_applied'=>false];
    try{
        [$ctx,$view,$area]=vp3_canvas_image_chat_context_v1($pdo,$user,(int)$row['agent_id'],(int)$row['conversation_id'],vp3_canvas_image_chat_target_v1($row),false);
        $receipt=vp3_canvas_image_chat_receipt_v1($pdo,$ctx,$row,'apply');$current=vp3_coding_canvas_image_selection_row_v1($pdo,$ctx);
        $out['label']=$area['label'];$out['title']=$ctx['canvas']['title'];
        $out['can_apply']=$receipt===null&&$area['available']&&$area['image_id']===$row['source_id']&&hash_equals($view['revision_token'],$row['selection_token']);
        $out['is_applied']=$receipt!==null&&(int)$receipt['committed_version']===(int)($current['selection_version']??0)&&$area['image_id']===$row['generation_id'];
        $out['can_undo']=$out['is_applied']&&$area['can_undo'];
    }catch(PDOException $e){throw $e;}catch(RuntimeException|InvalidArgumentException){}
    return $out;
}
function vp3_canvas_image_chat_apply_v1(PDO $pdo,array $user,int $agent,int $chat,string $id,bool $undo=false): array
{
    $row=vp3_canvas_image_chat_row_v1($pdo,$user,$agent,$chat,$id);if(!$row)throw new RuntimeException('App image edit not found.',404);
    $target=vp3_canvas_image_chat_target_v1($row);[$ctx]=vp3_canvas_image_chat_context_v1($pdo,$user,$agent,$chat,$target,false);
    $generation=vp3_image_row_v1($pdo,$user,$id);$view=vp3_image_view_v1($pdo,$user,$generation);
    if($view['status']!=='completed')throw new RuntimeException('Wait for the completed image before applying it.',409);
    $expected=$target['selection_token'];
    if(!$undo&&vp3_canvas_image_chat_receipt_v1($pdo,$ctx,$row,'apply')===null){
        [,,$area]=vp3_canvas_image_chat_context_v1($pdo,$user,$agent,$chat,$target);
        if($area['image_id']!==$row['source_id'])throw new RuntimeException('The app base image changed.',409);
        vp3_coding_canvas_image_selection_source_v1($pdo,$ctx,$row['source_id']);
    }
    if($undo){
        $receipt=vp3_canvas_image_chat_receipt_v1($pdo,$ctx,$row,'apply');if(!$receipt)throw new RuntimeException('Apply the proposed image first.',409);
        $expected=vp3_coding_canvas_image_selection_token_v1($ctx,['selection_version'=>$receipt['committed_version']]);
    }
    vp3_coding_canvas_image_selection_save_v1($pdo,$user,$agent,$chat,$target['canvas_id'],$target['revision'],$target['permission_token'],$expected,
        vp3_canvas_image_chat_uuid_v1(($undo?'undo':'apply').':'.$id),$target['area'],$undo?'undo':'select',$undo?null:$id);
    return vp3_canvas_image_chat_projection_v1($pdo,$user,$generation)??[];
}
