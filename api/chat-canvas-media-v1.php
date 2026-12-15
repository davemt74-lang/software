<?php
declare(strict_types=1);
require dirname(__DIR__).'/includes/bootstrap.php';
require_once dirname(__DIR__).'/includes/agent-catch-up-v1.php';
if (!function_exists('vp3_agent_chat_resolve_agent_v380')) require_once dirname(__DIR__) . '/includes/agent-chat-boundary-v380.php';
header('Content-Type: application/json; charset=UTF-8');header('Cache-Control: no-store');
try{
    if(($_SERVER['REQUEST_METHOD']??'')!=='POST')throw new RuntimeException('Use POST.',405);
    $raw=(string)file_get_contents('php://input');if(strlen($raw)>4096)throw new RuntimeException('Request is too large.',413);
    $input=json_decode($raw,true,16,JSON_THROW_ON_ERROR);if(!is_array($input))throw new InvalidArgumentException('Invalid media request.');
    $user=current_user();if(!$user)throw new RuntimeException('Sign in to view private media.',401);
    if(!has_permission('chat.access',$user))throw new RuntimeException('Chat access is unavailable.',403);
    if(isset($_SERVER['HTTP_X_VP3_WORKING_ATTENTION'])
        &&!hash_equals(vp3_catch_up_page_binding_v1($user),(string)$_SERVER['HTTP_X_VP3_WORKING_ATTENTION'])){
        throw new RuntimeException('Your Chat session changed. Refresh the page and try again.',403);
    }
    if(!is_string($input['csrf_token']??null)||!hash_equals(csrf_token(),$input['csrf_token']))throw new RuntimeException('Refresh the page to restore this session.',419);
    $pdo=db();if(!$pdo)throw new RuntimeException('Media storage is unavailable.',503);
    $cid=$input['conversation_id']??null;$aid=$input['agent_id']??null;if(!is_int($cid)||$cid<1||!is_int($aid)||$aid<0)throw new InvalidArgumentException('Use the current conversation and Agent.');
    $agent=vp3_agent_chat_resolve_agent_v380($pdo,$user,$aid);$principal=vp3_agent_chat_principal_v380($user,$agent);$context=['conversation_id'=>$cid];
    $user=vp3_image_scope_v1($pdo,$user,$principal,$context);$action=$input['action']??'';
    if(in_array($action,['try_on_picks','try_on_watch','try_on_watches','try_on_unwatch','try_on_option_shop','try_on_option',
        'try_on_edit','try_on_remove','try_on_pair','try_on_preferences','try_on_preferences_save','try_on_restore','try_on_shop','try_on_save_offer',
        'try_on_sponsored','try_on_history','try_on_offer','try_on_sample_info','try_on_product_interest','try_on_campaign_info','try_on_campaign_match','try_on_campaign_card','try_on_likeness','try_on_portraits','try_on_portrait','try_on_generate','try_on_ad_preview','try_on_ad_result'],true)){
        require_once dirname(__DIR__).'/includes/agent-try-on-v1.php';
        $result=vp3_try_on_action($pdo,$user,$principal,$context,$input);
    }elseif($action==='reference'){
        $id=$input['asset_id']??null;
        if(!is_int($id)||$id<1||$id>9007199254740991)throw new InvalidArgumentException('Choose a valid base image.');
        require_once dirname(__DIR__).'/includes/agent-image-reference-v1.php';
        $reference=vp3_image_reference_validate_v1($pdo,$user,$principal,$context,$id);
        $asset=media_studio_asset($id,$user);
        vp3_image_scope_v1($pdo,$user,$principal,$context);
        $result=['reference'=>$reference,'asset'=>media_studio_asset_payload($asset)];
    }elseif($action==='references'){
        $ids=$input['asset_ids']??null;
        if(!is_array($ids))throw new InvalidArgumentException('Choose reference photos.');
        require_once dirname(__DIR__).'/includes/agent-image-reference-v1.php';
        $references=vp3_image_references_validate_v1($pdo,$user,$principal,$context,$ids);
        $assets=[];
        foreach($references as $reference){
            $asset=media_studio_asset($reference['asset_id'],$user);
            if(!$asset)throw new RuntimeException('A selected reference photo is unavailable.',409);
            $assets[]=media_studio_asset_payload($asset);
        }
        vp3_image_scope_v1($pdo,$user,$principal,$context);
        $result=['references'=>$references,'assets'=>$assets];
    }elseif($action==='assets'){
        $ids=$input['asset_ids']??null;if(!is_array($ids)||!array_is_list($ids)||count($ids)>12)throw new InvalidArgumentException('Choose up to twelve assets.');
        foreach($ids as $id)if(!is_int($id)||$id<1)throw new InvalidArgumentException('Invalid asset reference.');
        $assets=media_studio_assets_by_ids($ids,$user);$order=array_flip($ids);usort($assets,static fn($a,$b)=>$order[$a['id']]<=>$order[$b['id']]);vp3_image_scope_v1($pdo,$user,$principal,$context);$result=['assets'=>$assets];
    }elseif(in_array($action,['app_apply','app_undo'],true)){
        if(($input['confirmed']??null)!==true||!is_string($input['generation_id']??null))throw new InvalidArgumentException('Review the proposed app image first.');
        require_once dirname(__DIR__).'/includes/canvas-image-chat-v1.php';
        vp3_canvas_image_chat_apply_v1($pdo,$user,$aid,$cid,$input['generation_id'],$action==='app_undo');
        $row=vp3_image_row_v1($pdo,$user,$input['generation_id']);$view=vp3_image_view_v1($pdo,$user,$row);
        $view['app_target']=vp3_canvas_image_chat_projection_v1($pdo,$user,$row);$result=['generation'=>$view];
    }elseif(in_array($action,['call_summary','call_followup_prepare','call_followup_save','call_followup_cancel','call_followup_options'],true)){
        require_once dirname(__DIR__).'/includes/call-image-followups-v1.php';
        $result=vp3_call_image_followup_request_v1($pdo,$user,$aid,$cid,$input);
    }elseif(in_array($action,['get','tick','recover','cancel'],true)){
        $id=$input['generation_id']??null;if(!is_string($id))throw new InvalidArgumentException('Choose an image request.');
        if(!table_exists('agent_image_generations_v1'))throw new RuntimeException('Image request not found.',404);
        $row=vp3_image_row_v1($pdo,$user,$id);if((int)$row['conversation_id']!==$cid||(int)$row['agent_id']!==(int)$principal['agent_id'])throw new RuntimeException('Image request not found in this conversation.',404);
        if($action==='cancel'){
            if(($input['confirmed']??null)!==true)throw new InvalidArgumentException('Confirm the image cancellation.');
            $run=agent_workflow_row_v1400($pdo,(int)$user['id'],(int)$row['run_id']);if($run&&!in_array($run['status'],['completed','cancelled','failed'],true))agent_job_cancel_v1900($pdo,$user,(int)$row['run_id']);
            $row=vp3_image_row_v1($pdo,$user,$id);
        }
        if(session_status()===PHP_SESSION_ACTIVE)session_write_close();
        $view=match($action){
            'tick'=>vp3_image_tick_v1($pdo,$user,$row),
            'recover'=>vp3_image_recover_expired_v1($pdo,$user,$row),
            default=>vp3_image_view_v1($pdo,$user,$row),
        };
        require_once dirname(__DIR__).'/includes/canvas-image-chat-v1.php';
        $view['app_target']=vp3_canvas_image_chat_projection_v1($pdo,$user,$row);
        require_once dirname(__DIR__).'/includes/call-images-v1.php';vp3_call_image_reconcile_v1($pdo,$user,$row);
        if(($view['mode']??null)==='call_image'){
            $callImage=vp3_call_image_sql_v1($pdo,'SELECT opened_epoch FROM vp3_call_image_requests_v1 WHERE generation_id=? AND owner_user_id=?',[$id,(int)$user['id']])->fetch(PDO::FETCH_ASSOC);
            if($callImage)$view['call_image']=['displayed_at'=>$callImage['opened_epoch']===null?null:gmdate('c',(int)$callImage['opened_epoch'])];
        }
        $result=['generation'=>$view];
    }else throw new InvalidArgumentException('Unknown media operation.');
    echo json_encode(['ok'=>true]+$result,JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR);
}catch(Throwable $e){
    $status=$e instanceof InvalidArgumentException||$e instanceof JsonException?422:($e instanceof PDOException?503:(in_array($e->getCode(),[401,403,404,405,409,413,419,422,429,503],true)?$e->getCode():503));
    http_response_code($status);echo json_encode(['ok'=>false,'error'=>$e instanceof PDOException?'Media storage is unavailable.':($status===503?'The media operation could not be verified. Refresh its status before creating another request.':$e->getMessage())]);
}
