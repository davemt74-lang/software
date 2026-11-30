<?php
declare(strict_types=1);
require __DIR__.'/fixtures/coding-canvas-images-v1.php';
require_once dirname(__DIR__).'/includes/canvas-image-chat-v1.php';
require_once dirname(__DIR__).'/includes/participant-chat-v1.php';
require_once dirname(__DIR__).'/includes/agent-chat-reply-tool-plan-v1.php';
$checks=0;$calls=0;$owner=['id'=>1,'is_active'=>1];$principal=['kind'=>'user_agent','owner_user_id'=>1,'agent_id'=>7];
function chat_image_check(bool $yes,string $label):void{if(!$yes)throw new RuntimeException($label);$GLOBALS['checks']++;echo "PASS $label\n";}
function chat_image_deny(int $code,callable $fn,string $label):void{try{$fn();}catch(Throwable $e){if($e instanceof PDOException||$e->getCode()!==$code)throw $e;chat_image_check(true,$label);return;}throw new RuntimeException('Expected rejection: '.$label);}
$transport=static function($url,$body,$key):array{$GLOBALS['calls']++;return image_fixture_response_v1($body['size']);};
try{
    $app=canvas_images_fixture_app();$id=$app['canvas']['id'];
    $app=vp3_coding_canvas_save_draft_v1($pdo,$owner,7,11,$id,'Story app',['html'=>'<h1>Story</h1><div data-canvas-image-slot="cover" data-canvas-image-label="Cover image"></div>','css'=>'','js'=>''],[],0,null,1);
    $app=vp3_coding_canvas_mark_tested_v1($pdo,$owner,7,$id,2,$app['state']['revision']);$app=vp3_coding_canvas_activate_v1($pdo,$owner,7,$id,2,1);
    $grant=canvas_images_fixture_settings($app,['edit_enabled'=>true,'daily_limit'=>20]);
    $selection=vp3_coding_canvas_image_selections_v1($pdo,$owner,7,11,$id,2,$grant['revision_token']);
    $target=['canvas_id'=>$id,'revision'=>2,'area'=>'cover','selection_token'=>$selection['revision_token'],'permission_token'=>$grant['revision_token']];
    chat_image_deny(409,fn()=>vp3_canvas_image_chat_prepare_v1($pdo,$owner,7,11,$target),'An empty area cannot be an editing base');
    $source=vp3_coding_canvas_images_generate_v1($pdo,$owner,7,11,$id,2,$grant['revision_token'],agent_event_uuid_v1920(),['prompt'=>'A desert cover']);
    $source=vp3_coding_canvas_images_view_v1($pdo,$owner,7,11,$id,2,$grant['revision_token'],$source['id'],true,$transport);
    $selection=vp3_coding_canvas_image_selection_save_v1($pdo,$owner,7,11,$id,2,$grant['revision_token'],$selection['revision_token'],agent_event_uuid_v1920(),'cover','select',$source['id']);
    $target['selection_token']=$selection['revision_token'];
    $prepared=vp3_canvas_image_chat_prepare_v1($pdo,$owner,7,11,$target);
    chat_image_check($prepared['source_id']===$source['id']&&$prepared['label']==='Cover image','The native area yields the exact canonical image and label');
    chat_image_deny(422,fn()=>vp3_canvas_image_chat_input_v1($target+['asset_id'=>88]),'Extra target fields are rejected');
    chat_image_deny(409,fn()=>vp3_canvas_image_chat_prepare_v1($pdo,$owner,7,0,$target),'Editing requires the original saved Chat');
    $context=vp3_chat_image_reference_context_v1($pdo,$owner,$principal,['canvas_image_target'=>$target,'image_reference_asset_id'=>$prepared['asset']['id']],['conversation_id'=>11]);
    chat_image_check($context['image_reference_asset_id']===$prepared['asset']['id']&&!isset($context['canvas_image_target']),'Only the verified base enters model context');
    chat_image_deny(409,fn()=>vp3_chat_image_reference_context_v1($pdo,$owner,$principal,['canvas_image_target'=>$target,'image_reference_asset_id'=>999],['conversation_id'=>11]),'A forged asset cannot replace the frozen base');
    chat_image_check(vp3_chat_image_reference_plan_v1('Maybe later, make this image blue')===null,'Deferred discussion spends no image credits');
    $plan=vp3_chat_image_reference_plan_v1('Make this image look like a watercolor painting');
    $job=vp3_canvas_image_chat_queue_v1($pdo,$owner,$principal,11,100,$target,$plan);
    chat_image_check($job['status']==='queued'&&$calls===1,'The edit uses the native queue without synchronous provider work');
    $current=vp3_coding_canvas_image_selections_v1($pdo,$owner,7,11,$id,2,$grant['revision_token']);
    chat_image_check($current['areas'][0]['image_id']===$source['id'],'A proposed edit keeps the current app image');
    chat_image_deny(409,fn()=>vp3_canvas_image_chat_apply_v1($pdo,$owner,7,11,$job['id']),'An unfinished edit cannot be applied');
    $done=vp3_image_tick_v1($pdo,$owner,vp3_image_row_v1($pdo,$owner,$job['id']),$transport);
    chat_image_check($done['status']==='completed'&&$calls===2,'The canonical editor produces the reviewed proposal');
    $row=vp3_image_row_v1($pdo,$owner,$job['id']);$projection=vp3_canvas_image_chat_projection_v1($pdo,$owner,$row);
    chat_image_check($projection['can_apply']&&!$projection['can_undo'],'Only the unchanged target can apply the proposal');
    vp3_canvas_image_chat_apply_v1($pdo,$owner,7,11,$job['id']);
    $after=vp3_coding_canvas_image_selections_v1($pdo,$owner,7,11,$id,2,$grant['revision_token']);
    chat_image_check($after['areas'][0]['image_id']===$job['id'],'Apply replaces the exact native area');
    vp3_canvas_image_chat_apply_v1($pdo,$owner,7,11,$job['id']);
    chat_image_check(vp3_coding_canvas_image_selections_v1($pdo,$owner,7,11,$id,2,$grant['revision_token'])['revision_token']===$after['revision_token'],'A lost Apply response reuses its durable receipt');
    vp3_canvas_image_chat_apply_v1($pdo,$owner,7,11,$job['id'],true);
    $undo=vp3_coding_canvas_image_selections_v1($pdo,$owner,7,11,$id,2,$grant['revision_token']);
    chat_image_check($undo['areas'][0]['image_id']===$source['id'],'Undo restores the original image');
    vp3_canvas_image_chat_apply_v1($pdo,$owner,7,11,$job['id'],true);
    chat_image_check(vp3_coding_canvas_image_selections_v1($pdo,$owner,7,11,$id,2,$grant['revision_token'])['revision_token']===$undo['revision_token'],'A repeated Undo never toggles the choice again');
    chat_image_deny(409,fn()=>vp3_canvas_image_chat_queue_v1($pdo,$owner,$principal,11,101,$target,$plan),'An ABA selection change still rejects the old editing target');
    $grant=canvas_images_fixture_settings($app,['edit_enabled'=>false]);
    chat_image_check(!vp3_canvas_image_chat_projection_v1($pdo,$owner,$row)['can_apply'],'Revoked edit permission clears the proposal controls');
    chat_image_deny(404,fn()=>vp3_canvas_image_chat_apply_v1($pdo,['id'=>2,'is_active'=>1],7,11,$job['id']),'Another owner cannot apply a private image');
    chat_image_check($calls===2,'Apply, Undo, recovery and stale requests make no provider calls');
    echo "$checks app image Chat checks passed.\n";
}finally{if(is_dir(STONEFELLOW_ROOT)){$it=new RecursiveIteratorIterator(new RecursiveDirectoryIterator(STONEFELLOW_ROOT,FilesystemIterator::SKIP_DOTS),RecursiveIteratorIterator::CHILD_FIRST);foreach($it as $file)$file->isDir()?rmdir($file->getPathname()):unlink($file->getPathname());rmdir(STONEFELLOW_ROOT);}}
