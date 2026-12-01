<?php
declare(strict_types=1);
require __DIR__.'/fixtures/cloud-mission-isolated-mysql-v1.php';
if(getenv('VP3_CLOUD_SCHEDULE_DSN')){
    putenv('VP3_IMAGE_TEST_DSN='.getenv('VP3_CLOUD_SCHEDULE_DSN'));
    putenv('VP3_IMAGE_TEST_USER='.getenv('VP3_CLOUD_SCHEDULE_USER'));
    putenv('VP3_IMAGE_TEST_PASSWORD='.getenv('VP3_CLOUD_SCHEDULE_PASSWORD'));
}
define('STONEFELLOW_ROOT',sys_get_temp_dir().'/vp3-image-references-'.bin2hex(random_bytes(5)));
require __DIR__.'/fixtures/image-generation-v1.php';
require_once dirname(__DIR__).'/includes/participant-chat-v1.php';
require_once dirname(__DIR__).'/includes/chat-image-composer-v1.php';
require_once dirname(__DIR__).'/includes/agent-chat-reply-tool-plan-v1.php';
function vp3_agent_runtime_plan_v420(PDO $pdo,array $user,int $aid,string $surface): array {
    return ['route'=>empty($GLOBALS['referenceLocalOnly'])?'vp3_cloud':'homeserver','cloud'=>['ready'=>true],'blocked'=>false];
}
$checks=0;$calls=[];$owner=['id'=>1,'is_active'=>1];$principal=['kind'=>'user_agent','owner_user_id'=>1,'agent_id'=>7];
function refs_check(bool $value,string $label): void {if(!$value)throw new RuntimeException($label);$GLOBALS['checks']++;echo "PASS $label\n";}
function refs_reject(callable $run,string $label,?int $code=null): void {
    try{$run();}catch(Throwable $error){if($code!==null&&$code!==$error->getCode())throw new RuntimeException($label.' returned '.$error->getCode(),0,$error);refs_check(true,$label);return;}
    throw new RuntimeException('Expected rejection: '.$label);
}
function refs_asset(string $bytes,string $name,int $owner=1): int {
    $path=media_studio_ensure_user_root($owner).'/'.$name.'.png';file_put_contents($path,$bytes);
    db()->prepare("INSERT INTO user_media_assets(user_id,media_type,title,mime_type,file_path,file_size,duration_seconds,source,metadata_json,created_at,updated_at) VALUES(?,'photo',?,'image/png',?,?,0,'upload','{}',UTC_TIMESTAMP(),UTC_TIMESTAMP())")
        ->execute([$owner,$name,'private/user-media/'.$owner.'/'.$name.'.png',strlen($bytes)]);return (int)db()->lastInsertId();
}
function refs_transport(string $url,array $body,string $key): array {
    $GLOBALS['calls'][]=[$url,$body];return image_fixture_response_v1($body['size'],$body['n']);
}
function refs_context(array $ids,array $revisions): array {return image_fixture_turn_v1()+['image_reference_asset_ids'=>$ids,'image_reference_revisions'=>$revisions];}
function refs_tick(array $job,?callable $transport=null): array {return vp3_image_tick_v1(db(),$GLOBALS['owner'],vp3_image_row_v1(db(),$GLOBALS['owner'],$job['id']),$transport??'refs_transport');}
function refs_large(string $png,int $size): string {
    $length=$size-strlen($png)-12;$data="Reference\0".str_repeat('x',$length-10);$type='tEXt';
    return substr($png,0,-12).pack('N',strlen($data)).$type.$data.pack('N',crc32($type.$data)).substr($png,-12);
}
try{
    $photos=image_fixture_response_v1('1024x1024',4)['data'];$bytes=array_map(static fn(array $row):string=>base64_decode($row['b64_json']),$photos);
    $ids=[];foreach($bytes as $index=>$photo)$ids[]=refs_asset($photo,'reference-'.($index+1));
    $selected=[$ids[2],$ids[0],$ids[1]];
    $sources=vp3_image_references_validate_v1($pdo,$owner,$principal,['conversation_id'=>11],$selected);
    $revisions=array_column($sources,'revision');$input=['image_reference_asset_ids'=>$selected,'image_reference_revisions'=>$revisions,'message'=>'Create one new image using these reference photos'];
    refs_check(array_column($sources,'asset_id')===$selected&&!isset($sources[0]['bytes'])&&$calls===[],'review preserves exact photo order without inference or exposing pixels');
    refs_check(vp3_chat_image_reference_input_v1($input)===$selected[0],'existing typed and voice reference guards recognize an explicit plural selection');
    foreach([
        ['image_reference_asset_ids'=>[],'image_reference_revisions'=>[]],
        ['image_reference_asset_ids'=>[$ids[0],$ids[0]],'image_reference_revisions'=>[$revisions[1],$revisions[1]]],
        ['image_reference_asset_ids'=>array_merge($ids,[$ids[0]]),'image_reference_revisions'=>array_fill(0,5,$revisions[0])],
        ['image_reference_asset_ids'=>['1'],'image_reference_revisions'=>[$revisions[0]]],
        ['image_reference_asset_ids'=>[$ids[0]],'image_reference_revisions'=>[]],
        ['image_reference_asset_ids'=>[$ids[0]],'image_reference_revisions'=>['bad']],
        $input+['image_reference_asset_id'=>$ids[0]],$input+['canvas_image_target'=>[]],
        $input+['gmail_capture_v1'=>[]],$input+['chat_sources_v1'=>[]],
        ['image_reference_revisions'=>$revisions],
    ] as $index=>$invalid)refs_reject(fn()=>vp3_chat_image_reference_input_v1($invalid),'invalid or ambiguous reference input '.$index.' is rejected',422);
    $context=vp3_chat_image_reference_context_v1($pdo,$owner,$principal,$input,['conversation_id'=>11],$private);
    refs_check($context['image_reference_asset_ids']===$selected&&$context['image_reference']['count']===3&&!isset($context['image_reference_asset_id'])&&$private===$sources,'plural references remain separate from the legacy single editing base');
    $cache=vp3_chat_image_reference_request_v1($pdo,$owner,$principal,$input,['conversation_id'=>11]);
    $reordered=$input;$reordered['image_reference_asset_ids']=array_reverse($selected);$reordered['image_reference_revisions']=array_reverse($revisions);
    refs_check($cache!==vp3_chat_image_reference_request_v1($pdo,$owner,$principal,$reordered,['conversation_id'=>11]),'request retry binding includes the reviewed order, pixels and revisions');
    refs_check(vp3_chat_image_reference_context_v1($pdo,$owner,$principal,[],['conversation_id'=>11]+$context)===['conversation_id'=>11],'omitting references removes stale nested image context');
    foreach(['ephemeral_protocol'=>true,'initiative_reply'=>[]] as $key=>$value)refs_reject(fn()=>vp3_chat_image_reference_context_v1($pdo,$owner,$principal,$input+[$key=>$value],['conversation_id'=>11]),'plural photos reject '.$key.' surfaces',403);
    refs_reject(fn()=>vp3_image_references_validate_v1($pdo,['id'=>2,'is_active'=>1],['kind'=>'user_agent','owner_user_id'=>2,'agent_id'=>9],['conversation_id'=>13],$selected),'foreign owner cannot read selected photos',404);
    refs_reject(fn()=>vp3_image_references_validate_v1($pdo,$owner,$principal,['conversation_id'=>12],$selected),'another Agent conversation cannot validate private references',403);
    $foreign=refs_asset($bytes[0],'foreign',2);
    refs_reject(fn()=>vp3_image_references_validate_v1($pdo,$owner,$principal,['conversation_id'=>11],[$ids[0],$foreign]),'one unavailable photo rejects the whole set',404);
    refs_check($calls===[]&&!table_exists('agent_image_generations_v1'),'search and review create no paid generation');
    $plan=image_fixture_plan_v1();$plan['prompt']='Create a new product image: Reference 1 supplies the chair, Reference 2 the setting, Reference 3 the colors.';
    $turn=refs_context($selected,$revisions);$job=vp3_image_queue_v1($pdo,$owner,$principal,$plan,$turn);
    refs_check($job['reference_asset_ids']===$selected&&$job['reference_revisions']===$revisions&&$job['reference_asset_id']===0&&$job['count']===1,'queued job exposes the complete ordered source set and one output by default');
    $view=refs_tick($job);$wire=end($calls);
    refs_check($view['status']==='completed'&&count($calls)===1&&$wire[0]==='https://api.openai.com/v1/images/edits'&&$wire[1]['n']===1,'three reference photos produce one canonical provider request and one new output');
    refs_check($wire[1]['images']===array_map(static fn(int $id):array=>['image_url'=>'data:image/png;base64,'.base64_encode($bytes[array_search($id,$ids,true)])],$selected),'provider receives all three distinct original images in reviewed order');
    refs_check(str_contains($wire[1]['prompt'],'Reference 1 through Reference 3')&&str_contains($wire[1]['prompt'],'do not assume the first photo is an editing base'),'provider instructions identify each reference without inventing a primary subject');
    foreach($ids as $index=>$id)refs_check(file_get_contents(STONEFELLOW_ROOT.'/private/user-media/1/reference-'.($index+1).'.png')===$bytes[$index],'original reference '.($index+1).' is unchanged');
    $metadata=json_decode(media_studio_asset($view['asset']['id'],$owner)['metadata_json'],true);
    refs_check($metadata['reference_asset_ids']===$selected&&$view['asset']['id']!==$selected[0]&&$metadata['edit_mode']==='chat_references','new private output records all original references');
    refs_check(vp3_image_queue_v1($pdo,$owner,$principal,$plan,$turn)['id']===$job['id']&&refs_tick($job)['status']==='completed'&&count($calls)===1,'replayed send and repeated polling recover without another paid generation');
    $loaded=vp3_image_view_v1($pdo,$owner,vp3_image_row_v1($pdo,$owner,$job['id']));
    refs_check($loaded['reference_asset_ids']===$selected&&array_column($loaded['reference_assets'],'id')===$selected&&$loaded['prompt']===$plan['prompt'],'reloaded result retains the exact prompt and reference photos');
    refs_reject(fn()=>vp3_image_queue_v1($pdo,$owner,$principal,$plan,array_replace($turn,['image_reference_asset_ids'=>array_reverse($selected),'image_reference_revisions'=>array_reverse($revisions)])),'same user turn cannot replay different ordered photos');
    $two=vp3_image_queue_v1($pdo,$owner,$principal,[...$plan,'count'=>2],refs_context($selected,$revisions));$two=refs_tick($two);
    refs_check($two['count']===2&&count($two['assets'])===2&&count(end($calls)[1]['images'])===3,'explicit output count remains independent of selected photo count');
    $path=STONEFELLOW_ROOT.'/private/user-media/1/reference-1.png';
    foreach(['review','before_dispatch','before_publish'] as $change){
        $before=count($calls);$assetsBefore=(int)$pdo->query('SELECT COUNT(*) FROM user_media_assets')->fetchColumn();
        if($change==='review'){
            file_put_contents($path,$bytes[0].'changed');
            refs_reject(fn()=>vp3_chat_image_reference_request_v1($pdo,$owner,$principal,$input,['conversation_id'=>11]),'changed reviewed original blocks submission');
        }else{
            $pending=vp3_image_queue_v1($pdo,$owner,$principal,$plan,refs_context($selected,$revisions));
            if($change==='before_dispatch')file_put_contents($path,$bytes[0].'changed');
            $result=refs_tick($pending,static function($url,$body,$key)use($change,$path,$bytes):array{
                $response=refs_transport($url,$body,$key);if($change==='before_publish')file_put_contents($path,$bytes[0].'changed');return $response;
            });
            refs_check($result['status']==='failed'&&$result['assets']===[],'changed '.$change.' reference prevents publishing every output');
            refs_check(count($calls)===$before+($change==='before_publish'?1:0),'changed '.$change.' reference has the correct paid dispatch count');
        }
        refs_check((int)$pdo->query('SELECT COUNT(*) FROM user_media_assets')->fetchColumn()===$assetsBefore,'source change creates no partial output assets');
        file_put_contents($path,$bytes[0]);
    }
    $uncertain=vp3_image_queue_v1($pdo,$owner,$principal,$plan,refs_context($selected,$revisions));$before=count($calls);
    $failed=refs_tick($uncertain,static function($url,$body,$key):array{$GLOBALS['calls'][]=[$url,$body];throw new RuntimeException('provider_outcome_unconfirmed');});
    refs_tick($uncertain);
    refs_check($failed['status']==='failed'&&count($calls)===$before+1,'lost provider outcome never retries the multi-reference paid request');
    unlink($path);$missing=vp3_image_view_v1($pdo,$owner,vp3_image_row_v1($pdo,$owner,$job['id']));
    refs_check($missing['reference_assets'][1]['available']===false&&$missing['reference_assets'][1]['title']==='Reference photo unavailable','saved result marks missing original explicitly and retains its place');
    file_put_contents($path,$bytes[0]);
    $big=[];for($i=0;$i<3;$i++)$big[]=refs_asset(refs_large($bytes[0],3*1024*1024),'large-'.$i);
    refs_reject(fn()=>vp3_image_references_validate_v1($pdo,$owner,$principal,['conversation_id'=>11],$big),'aggregate reference bytes are bounded to8MiB',422);
    $tooBig=refs_asset(refs_large($bytes[0],4*1024*1024+1),'too-large');
    refs_reject(fn()=>vp3_image_references_validate_v1($pdo,$owner,$principal,['conversation_id'=>11],[$tooBig]),'one oversized photo cannot bypass the ordinary reference limit',422);
    $GLOBALS['referenceLocalOnly']=true;
    refs_reject(fn()=>vp3_image_queue_v1($pdo,$owner,$principal,$plan,refs_context($selected,$revisions)),'HomeServer-only route cannot silently send references to Cloud');
    $GLOBALS['referenceLocalOnly']=false;
    foreach(['Use these photos as inspiration for a new outdoor living space','Use these photos as references for a new image of a garden'] as $prompt)refs_check(vp3_chat_image_reference_plan_v1($prompt)!==null,'explicit new-image reference wording is recognized');
    foreach(['Use these photos as references for a new image tomorrow','What do these photos have in common?','Use these photos as references for a new report'] as $prompt)refs_check(!vp3_chat_image_reference_generation_requested_v1($prompt),'reference selection does not spend on deferred or analytical prompts');
    echo 'CHAT_IMAGE_REFERENCES=PASS ('.$checks.' assertions; '.$pdo->getAttribute(PDO::ATTR_DRIVER_NAME).")\n";
}finally{
    if(is_dir(STONEFELLOW_ROOT)){
        foreach(new RecursiveIteratorIterator(new RecursiveDirectoryIterator(STONEFELLOW_ROOT,FilesystemIterator::SKIP_DOTS),RecursiveIteratorIterator::CHILD_FIRST) as $file){if($file->isDir())rmdir($file->getPathname());else unlink($file->getPathname());}
        rmdir(STONEFELLOW_ROOT);
    }
}
