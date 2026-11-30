<?php
declare(strict_types=1);

/** A revision must be explicitly addressed; ordinary conversation never edits an image. */
function vp3_call_image_revision_plan_v1(string $caption): ?array
{
    if(!preg_match('/\A(?:hey[, ]+)?(?:agent|assistant|vp3)[,.:]?\s+(.+)\z/isu',trim($caption),$m))return null;
    if(mb_strlen($caption)>1200||preg_match('~https?://|[\x00-\x1f]~iu',$caption))return null;
    if(preg_match('/\A(?:please\s+)?(?:save|add)\s+(?:this|that|the selected)\s+(?:image|picture|version)\s+to\s+(?:my\s+)?(?:knowledge|project)\b/iu',$m[1]))return ['operation'=>'followup','kind'=>'knowledge','text'=>$m[1]];
    if(preg_match('/\A(?:please\s+)?remind\s+(?:me|us)\s+to\s+(?:review|check|look at)\s+(?:this|that|the selected)\s+(?:image|picture|version)\b/iu',$m[1]))return ['operation'=>'followup','kind'=>'reminder','text'=>$m[1]];
    if(preg_match('/\A(?:please\s+)?use\s+(?:the\s+)?(first|second|latest)\s+(?:image|picture|version)[.!]?\z/iu',$m[1],$choice))
        return ['operation'=>'select','choice'=>strtolower($choice[1])];
    if(preg_match('/\Amake\s+(?:(?:the|its)\s+)?(background|foreground|lighting|contrast|brightness|saturation)\s+(.+)\z/isu',$m[1],$part))$m[1]='Change the '.$part[1].' to '.$part[2];
    $plan=vp3_chat_image_reference_plan_v1($m[1]);
    if(!$plan||($plan['count']??1)!==1||mb_strlen($caption)>1200)return null;
    return $plan+['operation'=>'revise'];
}

/** Attach only the asset returned by this exact, bound native upload. */
function vp3_call_image_reference_upload_v1(PDO $pdo,array $context,array $binding,array $response): void
{
    vp3_phone_workspace_atomic_v1($pdo,static function()use($pdo,$context,$binding,$response):array{
        [$user,$grant]=vp3_call_image_review_phone_v1($pdo,$context);vp3_call_image_authority_v1($pdo,$user,$grant,time());
        if(!(int)$grant['reference_enabled']||($binding['call_grant']??null)!==$grant['grant_id'])throw new RuntimeException('The caller photo permission changed.',409);
        $id=$response['asset']['id']??null;if(!is_int($id)||$id<1)throw new RuntimeException('The uploaded photo could not be verified.',409);
        require_once __DIR__.'/agent-image-reference-v1.php';$source=vp3_image_reference_source_v1($pdo,$user,$id,true);unset($source['bytes']);
        $asset=media_studio_asset($id,$user);if(($asset['source']??null)!=='call_reference'||(int)$asset['file_size']!==($binding['file_size']??0))throw new RuntimeException('Choose the photo uploaded for this call.',409);
        $key=hash('sha256','call-reference:'.$grant['grant_id'].':'.$id);
        if(vp3_call_image_sql_v1($pdo,'SELECT 1 FROM vp3_call_image_review_actions_v1 WHERE action_key=?',[$key])->fetchColumn())return [];
        $state=vp3_call_image_review_row_v1($pdo,$grant);
        if((int)$state['revision']!==($binding['review_revision']??null))throw new RuntimeException('The chosen image changed during upload. Choose the photo again.',409);
        if((int)vp3_call_image_sql_v1($pdo,"SELECT COUNT(*) FROM vp3_call_image_review_actions_v1 WHERE call_id=? AND grant_id=? AND kind='reference'",[$grant['call_id'],$grant['grant_id']])->fetchColumn()>=2)throw new RuntimeException('This call has used its two reference photo uploads.',429);
        vp3_call_image_review_write_v1($pdo,$grant,$state,null,$source,time());
        vp3_call_image_sql_v1($pdo,"INSERT INTO vp3_call_image_review_actions_v1(action_key,call_id,grant_id,input_hash,kind,created_epoch) VALUES(?,?,?,?,'reference',?)",[$key,$grant['call_id'],$grant['grant_id'],$source['sha256'],time()]);
        return [];
    });
}

function vp3_call_image_native_asset_url_v1(array $context,string $generation,int $asset): string
{
    return url('/api/phone-location-v1.php').'?'.http_build_query(['workspace_image'=>'1','device_id'=>$context['scope']['device']['id'],
        'item_ref'=>$context['resolved']['item']['item_ref'],'scope_revision'=>$context['scope']['scope_revision'],
        'source_revision'=>$context['resolved']['item']['source_revision'],'image_file'=>$asset,'call_version'=>$generation]);
}

/** File requests retain the narrow, HttpOnly phone-cookie route. No owner login is needed. */
function vp3_call_image_native_urls_v1(array $context,array $result): array
{
    if(isset($result['generation'])){
        $view=&$result['generation'];
        foreach($view['assets'] as &$asset){$asset['url']=vp3_call_image_native_asset_url_v1($context,$view['id'],(int)$asset['id']);unset($asset['editor_url']);}unset($asset);
        $view['asset']=$view['assets'][0]??null;unset($view['reference_asset'],$view['reference_asset_id']);unset($view);
    }
    if(isset($result['review']))foreach($result['review']['versions'] as &$version){
        $version['asset']['url']=vp3_call_image_native_asset_url_v1($context,$version['id'],(int)$version['asset']['id']);unset($version['asset']['editor_url']);
    }unset($version);
    return $result;
}

function vp3_call_image_native_file_v1(PDO $pdo,array $context,array $query): void
{
    $source=$context['resolved']['source']['target']['generation_id']??null;$id=$query['call_version']??null;
    $asset=filter_var($query['image_file']??null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
    if(!is_string($source)||!is_string($id)||!$asset)throw new RuntimeException('Image unavailable.',404);
    $user=$context['scope']['user'];vp3_phone_agent_native_response_current_v1($pdo,$context,'image');
    if($source!==$id){
        [, $grant]=vp3_call_image_review_phone_v1($pdo,$context);
        if(!in_array($id,array_column(vp3_call_image_versions_v1($pdo,$user,$grant,$context['scope']),'id'),true))throw new RuntimeException('Image unavailable.',404);
    }
    $row=vp3_image_row_v1($pdo,$user,$id);$view=vp3_image_view_v1($pdo,$user,$row);
    if($view['status']!=='completed'||!in_array($asset,array_column($view['assets'],'id'),true))throw new RuntimeException('Image unavailable.',404);
    require_once __DIR__.'/agent-image-reference-v1.php';$file=vp3_image_reference_source_v1($pdo,$user,(int)$asset);
    vp3_phone_agent_native_response_current_v1($pdo,$context,'image');
    if(!vp3_call_image_phone_allowed_v1($pdo,$user,'image',$id,$context['scope']['device'],$context['scope']['enrollment'],time()))throw new RuntimeException('Image unavailable.',404);
    header('Content-Type: '.$file['mime_type']);header('Content-Length: '.strlen($file['bytes']));header('Cache-Control: private, no-store, max-age=0');
    header('X-Content-Type-Options: nosniff');header('Content-Disposition: inline; filename="image-'.$asset.'.'.media_studio_extension_for_mime($file['mime_type']).'"');
    echo $file['bytes'];
}

/** Review metadata complements the canonical image queue; it never executes providers. */
function vp3_call_image_review_row_v1(PDO $pdo,array $grant): array
{
    if(!vp3_call_image_review_ready_v1($pdo))throw new RuntimeException('Run Database Upgrade for call image collaboration.',503);
    $row=vp3_call_image_sql_v1($pdo,'SELECT * FROM vp3_call_image_reviews_v1 WHERE call_id=?',[(int)$grant['call_id']])->fetch(PDO::FETCH_ASSOC);
    return $row&&hash_equals($row['grant_id'],$grant['grant_id'])?$row:
        ['call_id'=>(int)$grant['call_id'],'grant_id'=>$grant['grant_id'],'revision'=>0,'selected_generation_id'=>null,'reference_json'=>null];
}

function vp3_call_image_review_write_v1(PDO $pdo,array $grant,array $old,?string $selected,?array $reference,int $now): array
{
    $args=[$grant['grant_id'],(int)$old['revision']+1,$selected,$reference?json_encode($reference,JSON_THROW_ON_ERROR):null,$now,(int)$grant['call_id']];
    if(vp3_call_image_sql_v1($pdo,'SELECT 1 FROM vp3_call_image_reviews_v1 WHERE call_id=?',[(int)$grant['call_id']])->fetchColumn())
        vp3_call_image_sql_v1($pdo,'UPDATE vp3_call_image_reviews_v1 SET grant_id=?,revision=?,selected_generation_id=?,reference_json=?,updated_epoch=? WHERE call_id=?',$args);
    else vp3_call_image_sql_v1($pdo,'INSERT INTO vp3_call_image_reviews_v1(grant_id,revision,selected_generation_id,reference_json,updated_epoch,call_id) VALUES(?,?,?,?,?,?)',$args);
    return vp3_call_image_review_row_v1($pdo,$grant);
}

function vp3_call_image_versions_v1(PDO $pdo,array $user,array $grant,?array $phone=null): array
{
    $rows=vp3_call_image_sql_v1($pdo,'SELECT * FROM vp3_call_image_requests_v1 WHERE call_id=? AND grant_id=? AND owner_user_id=? ORDER BY created_epoch,notice_seq DESC LIMIT 2',
        [(int)$grant['call_id'],$grant['grant_id'],(int)$user['id']])->fetchAll(PDO::FETCH_ASSOC);
    $out=[];
    foreach($rows as $r){
        if($phone&&!vp3_call_image_phone_allowed_v1($pdo,$user,'image',$r['generation_id'],$phone['device'],$phone['enrollment'],time()))continue;
        $view=vp3_image_view_v1($pdo,$user,vp3_image_row_v1($pdo,$user,$r['generation_id']));
        if($view['status']==='completed'&&$view['asset']['available'])$out[]=['id'=>$r['generation_id'],'label'=>'Version '.(count($out)+1),'asset'=>$view['asset']];
    }
    return $out;
}

/** The exact frozen base is checked again before dispatch and publication. */
function vp3_call_image_review_base_v1(PDO $pdo,array $user,array $grant,array $state): array
{
    require_once __DIR__.'/agent-image-reference-v1.php';
    $parent=$state['selected_generation_id'];$reference=null;
    if($state['reference_json']!==null){
        if(!(int)$grant['reference_enabled']||!vp3_call_image_recipient_current_v1($pdo,$user,$grant,$grant,time()))throw new RuntimeException('The caller photo permission changed.',409);
        $reference=json_decode($state['reference_json'],true,16,JSON_THROW_ON_ERROR);
    }else{
        $versions=vp3_call_image_versions_v1($pdo,$user,$grant);
        if($parent===null&&count($versions)===1)$parent=$versions[0]['id'];
        $match=array_values(array_filter($versions,static fn(array $v):bool=>$v['id']===$parent));
        if(count($match)!==1)throw new RuntimeException('Choose an exact image version before requesting a revision.',409);
        $reference=vp3_image_reference_source_v1($pdo,$user,(int)$match[0]['asset']['id'],$pdo->inTransaction());unset($reference['bytes']);
    }
    $fresh=vp3_image_reference_source_v1($pdo,$user,(int)$reference['asset_id'],$pdo->inTransaction());
    if(!hash_equals($reference['sha256'],$fresh['sha256'])||!hash_equals($reference['revision'],$fresh['revision']))throw new RuntimeException('The selected reference image changed.',409);
    return ['reference'=>$reference,'parent'=>$parent,'revision'=>(int)$state['revision'],'caller_reference'=>$state['reference_json']!==null];
}

function vp3_call_image_reference_job_source_v1(PDO $pdo,array $user,array $row,array $config,bool $lock=false,bool $pixels=false): ?string
{
    $r=vp3_call_image_job_source_v1($pdo,$user,$row,$config);$saved=$r['reference_json']===null?null:json_decode($r['reference_json'],true,16,JSON_THROW_ON_ERROR);
    if(!is_array($saved)||($config['reference']??null)!==$saved)throw new RuntimeException('image_reference_changed');
    $g=vp3_call_image_grant_v1($pdo,(int)$r['call_id']);
    if(!empty($config['call_image']['caller_reference'])&&(!(int)$g['reference_enabled']||!vp3_call_image_recipient_current_v1($pdo,$user,$r,$g,time())))throw new RuntimeException('call_image_permission_changed');
    require_once __DIR__.'/agent-image-reference-v1.php';
    require_once __DIR__.'/agent-compute-v020.php';require_once __DIR__.'/agent-compute-v023.php';
    vp3_image_reference_cloud_v1($pdo,$user,(int)$row['agent_id']);
    $source=vp3_image_reference_source_v1($pdo,$user,(int)$saved['asset_id'],$lock);
    if(!hash_equals($saved['sha256'],$source['sha256'])||!hash_equals($saved['revision'],$source['revision'])
        ||($saved['generated_output']??null)!==($source['generated_output']??null))throw new RuntimeException('image_reference_changed');
    return $pixels?'data:'.$source['mime_type'].';base64,'.base64_encode($source['bytes']):null;
}

/** One request identity freezes prompt, source and review revision in one queue transaction. */
function vp3_call_image_queue_review_v1(PDO $pdo,array $user,array $g,array $plan,string $key,int $seq,?int $expected=null,?string $actionHash=null): array
{
    $native=vp3_image_workbench_key_v1((int)$user['id'],$key);$id=substr($native,0,8).'-'.substr($native,8,4).'-'.substr($native,12,4).'-'.substr($native,16,4).'-'.substr($native,20,12);
    $principal=['kind'=>(int)$g['agent_id']>0?'user_agent':'system','owner_user_id'=>(int)$user['id'],'agent_id'=>(int)$g['agent_id']];
    $hash=hash('sha256',json_encode([$plan,$expected,$actionHash],JSON_THROW_ON_ERROR));
    return vp3_image_queue_work_v1($pdo,$user,$principal,['conversation_id'=>(int)$g['conversation_id']],$key,
        static function(string $model)use($pdo,$user,$g,$plan,$key,$id,$seq,$expected,$hash,$actionHash):array{
            vp3_call_image_authority_v1($pdo,$user,$g,time());
            $old=vp3_call_image_sql_v1($pdo,'SELECT * FROM vp3_call_image_requests_v1 WHERE request_key=?',[$key])->fetch(PDO::FETCH_ASSOC);
            if($old){
                if(!hash_equals($old['input_hash'],$hash))throw new RuntimeException('This image request already has different instructions.',409);
                $saved=json_decode(vp3_image_row_v1($pdo,$user,$old['generation_id'])['config_json'],true,16,JSON_THROW_ON_ERROR);
                unset($saved['provider_route'],$saved['funding_source'],$saved['_specialist_management']);return [...$saved,'model'=>$model];
            }
            $count=(int)vp3_call_image_sql_v1($pdo,'SELECT COUNT(*) FROM vp3_call_image_requests_v1 WHERE call_id=?',[(int)$g['call_id']])->fetchColumn();
            if($count>=2)throw new RuntimeException('This call has used its two image requests, including revisions.',429);
            $state=vp3_call_image_review_row_v1($pdo,$g);
            if($expected!==null&&(int)$state['revision']!==$expected)throw new RuntimeException('The selected image changed. Review it again.',409);
            $base=($plan['operation']??'generate')==='revise'?vp3_call_image_review_base_v1($pdo,$user,$g,$state):null;
            if(!empty($plan['phone_review'])){
                if(!$actionHash||!vp3_call_image_recipient_current_v1($pdo,$user,$g,$g,time()))throw new RuntimeException('The requesting phone permission changed.',409);
                vp3_call_image_sql_v1($pdo,'INSERT INTO vp3_call_image_review_actions_v1(action_key,call_id,grant_id,input_hash,generation_id,created_epoch) VALUES(?,?,?,?,?,?)',[$key,$g['call_id'],$g['grant_id'],$actionHash,$id,time()]);
            }
            vp3_call_image_sql_v1($pdo,'INSERT INTO vp3_call_image_requests_v1(request_key,call_id,owner_user_id,agent_id,conversation_id,grant_id,source_seq,generation_id,prompt_hash,notice_seq,created_epoch,reference_json,parent_generation_id,review_revision,input_hash) VALUES(?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)',
                [$key,(int)$g['call_id'],(int)$user['id'],(int)$g['agent_id'],(int)$g['conversation_id'],$g['grant_id'],$seq,$id,hash('sha256',$plan['prompt']),-($count+1),time(),
                    $base?json_encode($base['reference'],JSON_THROW_ON_ERROR):null,$base['parent']??null,(int)$state['revision'],$hash]);
            if(isset($plan['visual_proposal_id'])){
                $proposal=vp3_call_image_sql_v1($pdo,'SELECT * FROM vp3_call_visual_proposals_v1 WHERE proposal_id=? AND call_id=?',[$plan['visual_proposal_id'],$g['call_id']])->fetch(PDO::FETCH_ASSOC);
                if(!$proposal||$proposal['state']!=='pending'||!(int)$g['visual_suggestions']||$proposal['grant_id']!==$g['grant_id']||(int)$proposal['expires_epoch']<=time()||$proposal['prompt']!==$plan['prompt'])throw new RuntimeException('The exact suggested image changed.',409);
                vp3_call_image_sql_v1($pdo,"UPDATE vp3_call_visual_proposals_v1 SET state='accepted',generation_id=? WHERE call_id=? AND state='pending'",[$id,$g['call_id']]);
            }
            unset($plan['operation']);
            return [...$plan,'model'=>$model,'mode'=>'call_image',...($base?['reference'=>$base['reference']]:[]),
                'call_image'=>['request_key'=>$key,'grant_id'=>$g['grant_id'],'caller_reference'=>$base['caller_reference']??false,'phone_review'=>!empty($plan['phone_review'])]];
        });
}

function vp3_call_image_review_phone_v1(PDO $pdo,array $context): array
{
    $scope=$context['scope'];vp3_phone_agent_workspace_scope_current_v1($pdo,$scope,true);
    $source=$context['resolved']['source']['target']['generation_id']??'';
    $r=vp3_call_image_sql_v1($pdo,'SELECT * FROM vp3_call_image_requests_v1 WHERE generation_id=? AND owner_user_id=?',[$source,(int)$scope['user']['id']])->fetch(PDO::FETCH_ASSOC);
    $g=$r?vp3_call_image_grant_v1($pdo,(int)$r['call_id']):null;
    if(!$r||!$g||!vp3_call_image_phone_allowed_v1($pdo,$scope['user'],'image',$source,$scope['device'],$scope['enrollment'],time()))throw new RuntimeException('This call image is unavailable.',404);
    return [$scope['user'],$g,$r];
}

function vp3_call_image_review_view_v1(PDO $pdo,array $user,array $g,?array $phone=null): array
{
    $state=vp3_call_image_review_row_v1($pdo,$g);$active=true;
    try{vp3_call_image_authority_v1($pdo,$user,$g,time());}catch(PDOException $e){throw $e;}catch(RuntimeException){$active=false;}
    $versions=vp3_call_image_versions_v1($pdo,$user,$g,$phone);
    return ['revision'=>(int)$state['revision'],'selected_id'=>$state['selected_generation_id'],'versions'=>$versions,
        'active'=>$active,'reference_enabled'=>$active&&(bool)$g['reference_enabled'],
        'followups_available'=>vp3_call_image_followups_ready_v1($pdo),
        'remaining_photo_uploads'=>max(0,2-(int)vp3_call_image_sql_v1($pdo,"SELECT COUNT(*) FROM vp3_call_image_review_actions_v1 WHERE call_id=? AND grant_id=? AND kind='reference'",[$g['call_id'],$g['grant_id']])->fetchColumn()),
        'has_reference'=>$state['reference_json']!==null,'remaining_requests'=>max(0,2-(int)vp3_call_image_sql_v1($pdo,'SELECT COUNT(*) FROM vp3_call_image_requests_v1 WHERE call_id=?',[(int)$g['call_id']])->fetchColumn())];
}

/** Explicit phone feedback is tied to its exact delivered card and approved enrollment. */
function vp3_call_image_review_request_v1(PDO $pdo,array $context,array $input): array
{
    $action=$input['action'];
    if(!in_array($action,['call_review','call_select','call_revise','call_displayed','call_followup'],true))throw new InvalidArgumentException('Choose a supported image review action.',422);
    $admit=vp3_phone_workspace_atomic_v1($pdo,static function()use($pdo,$context,$input,$action):array{
        if(in_array($action,['call_displayed','call_followup'],true))vp3_image_lock_owner_v1($pdo,(int)$context['scope']['user']['id']);
        [$user,$g,$r]=vp3_call_image_review_phone_v1($pdo,$context);$state=vp3_call_image_review_row_v1($pdo,$g);
        if($action==='call_displayed'){
            $id=$input['viewed_id']??null;
            if(!is_string($id)||!in_array($id,array_column(vp3_call_image_versions_v1($pdo,$user,$g,$context['scope']),'id'),true))throw new RuntimeException('This displayed version is unavailable.',404);
            $seen=vp3_call_image_sql_v1($pdo,'SELECT * FROM vp3_call_image_requests_v1 WHERE generation_id=? AND call_id=?',[$id,$g['call_id']])->fetch(PDO::FETCH_ASSOC);
            if($seen['opened_epoch']===null){
                $changed=vp3_call_image_sql_v1($pdo,'UPDATE vp3_call_image_requests_v1 SET opened_epoch=? WHERE request_key=? AND opened_epoch IS NULL',[time(),$seen['request_key']]);
                if($changed->rowCount()===1)vp3_call_image_post_v1($pdo,$seen,'The image was displayed on the caller’s approved phone.');
            }
            return compact('user','g','r');
        }
        if($action==='call_followup'){
            vp3_call_image_authority_v1($pdo,$user,$g,time());
            if(!is_string($input['request_id']??null)||!in_array($input['kind']??null,['knowledge','reminder'],true))throw new InvalidArgumentException('Choose a call image follow-up.',422);
            vp3_coding_canvas_id_v1($input['request_id']);
            if(($input['expected_revision']??null)!==(int)$state['revision']||($input['selected_id']??null)!==$state['selected_generation_id']||$state['reference_json']!==null)throw new RuntimeException('Choose the current completed image version again.',409);
            if(!in_array($input['selected_id'],array_column(vp3_call_image_versions_v1($pdo,$user,$g,$context['scope']),'id'),true))throw new RuntimeException('That call image is unavailable.',404);
            require_once __DIR__.'/call-image-followups-v1.php';
            vp3_call_image_followup_propose_v1($pdo,$user,$g,$input['selected_id'],$input['kind'],'The caller requested '.($input['kind']==='knowledge'?'saving this image to Knowledge.':'a reminder to review this image.'),
                hash('sha256','phone-image-followup:'.$g['grant_id'].':'.$context['scope']['device']['id'].':'.$input['request_id']));
            return compact('user','g','r');
        }
        if($action==='call_review')return compact('user','g','r');
        vp3_call_image_authority_v1($pdo,$user,$g,time());
        if(!is_int($input['expected_revision']??null)||$input['expected_revision']<0||!is_string($input['request_id']??null))throw new InvalidArgumentException('Use the current image review.',422);
        vp3_coding_canvas_id_v1($input['request_id']);
        $key=hash('sha256','call-review:'.$g['call_id'].':'.$g['grant_id'].':'.$context['scope']['device']['id'].':'.$input['request_id']);
        $hash=hash('sha256',json_encode([$action,$r['generation_id'],$input],JSON_THROW_ON_ERROR));
        $receipt=vp3_call_image_sql_v1($pdo,'SELECT * FROM vp3_call_image_review_actions_v1 WHERE action_key=?',[$key])->fetch(PDO::FETCH_ASSOC);
        if($receipt){if(!hash_equals($receipt['input_hash'],$hash))throw new RuntimeException('This review request already has different instructions.',409);return compact('user','g','r','key')+['done'=>true,'generation_id'=>$receipt['generation_id']];}
        if((int)$state['revision']!==$input['expected_revision'])throw new RuntimeException('The selected image changed. Review it again.',409);
        if($action==='call_select'){
            $selected=$input['selected_id']??null;$versions=vp3_call_image_versions_v1($pdo,$user,$g,$context['scope']);
            if(!is_string($selected)||!in_array($selected,array_column($versions,'id'),true))throw new RuntimeException('Choose a delivered version of this call image.',404);
            vp3_call_image_review_write_v1($pdo,$g,$state,$selected,null,time());
            vp3_call_image_sql_v1($pdo,'INSERT INTO vp3_call_image_review_actions_v1(action_key,call_id,grant_id,input_hash,created_epoch) VALUES(?,?,?,?,?)',[$key,$g['call_id'],$g['grant_id'],$hash,time()]);
            return compact('user','g','r','key')+['done'=>true];
        }
        $prompt=$input['prompt']??null;
        if(!is_string($prompt)||mb_strlen($prompt)>1200||!($plan=vp3_chat_image_reference_plan_v1($prompt))||($plan['count']??1)!==1)throw new InvalidArgumentException('Describe one concrete change to the selected image.',422);
        $plan['operation']='revise';$plan['phone_review']=true;return compact('user','g','r','key','hash','plan');
    });
    if(!empty($admit['generation_id']))$job=vp3_image_view_v1($pdo,$admit['user'],vp3_image_row_v1($pdo,$admit['user'],$admit['generation_id']));
    if(isset($admit['plan'])){
        $job=vp3_call_image_queue_review_v1($pdo,$admit['user'],$admit['g'],$admit['plan'],$admit['key'],-(100+(int)$input['expected_revision']),$input['expected_revision'],$admit['hash']);
    }
    if(isset($job)){
        vp3_phone_workspace_atomic_v1($pdo,static function()use($pdo,$context,$input,$admit,$job):array{
            [$user,$g]=vp3_call_image_review_phone_v1($pdo,$context);vp3_call_image_authority_v1($pdo,$user,$g,time());
            $request=vp3_call_image_sql_v1($pdo,'SELECT * FROM vp3_call_image_requests_v1 WHERE generation_id=?',[$job['id']])->fetch(PDO::FETCH_ASSOC);
            if($request['posted_message_id']===null){$mid=vp3_call_image_post_v1($pdo,$request,'The caller requested this image revision: '.$input['prompt']);vp3_call_image_sql_v1($pdo,'UPDATE vp3_call_image_requests_v1 SET posted_message_id=? WHERE request_key=?',[$mid,$request['request_key']]);}
            return [];
        });
    }
    vp3_phone_agent_native_response_current_v1($pdo,$context,'image');
    return ['review'=>vp3_call_image_review_view_v1($pdo,$admit['user'],$admit['g'],$context['scope']),...(isset($job)?['queued'=>['id'=>$job['id'],'status'=>$job['status']]]:[])];
}
