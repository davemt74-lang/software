<?php
declare(strict_types=1);
require_once __DIR__.'/private-owner-chat-v1.php';
require_once __DIR__.'/agent-chat-reply-tool-plan-v1.php';
require_once __DIR__.'/agent-initiative-followthrough-v1.php';
require_once __DIR__.'/agent-initiative-image-v1.php';
require_once __DIR__.'/agent-image-generation-v1.php';
require_once __DIR__.'/agent-image-reference-v1.php';

function vp3_image_auto_preference(array $user,int $agent,int $chat):array
{
    return vp3_initiative_in_scope_v1($user,$agent,static function()use($user,$chat):array{
        $row=agent_brain_v122_memory($user,'initiative_sweep','image-auto:'.$chat);
        return $row['metadata']??[];
    });
}

function vp3_image_auto_save(PDO $db,array $user,int $agent,int $chat,bool $enabled):void
{
    vp3_private_owner_chat_scope_v1($db,$user,$agent,$chat);
    vp3_initiative_in_scope_v1($user,$agent,static function()use($db,$user,$agent,$chat,$enabled):void{
        vp3_initiative_followthrough_transaction_v1($db,static function()use($db,$user,$agent,$chat,$enabled):void{
            vp3_image_lock_owner_v1($db,(int)$user['id']);
            $existing=vp3_image_auto_preference($user,$agent,$chat);
            if(($existing['enabled']??null)===$enabled)return;
            $q=$db->prepare('SELECT MAX(id) FROM chat_messages WHERE conversation_id=?');$q->execute([$chat]);
            $saved=agent_brain_v122_upsert_system_memory($user,'initiative_sweep','image-auto:'.$chat,'Image generation preference.',
                ['enabled'=>$enabled,'after'=>(int)$q->fetchColumn(),'grant'=>bin2hex(random_bytes(16))]);
            if(!$saved)throw new RuntimeException('Image preference could not be saved.',503);
        });
    });
}

/** A reviewed text prompt uses the image service. Automatic Chat can
 * prefer HomeServer while still explicitly permitting Cloud fallback.
 * Keep local-only policies and the stricter checks for photos intact. */
function vp3_image_concept_route_v1(PDO $db,array $user,int $agent,bool $automatic):void
{
    if(!function_exists('vp3_agent_runtime_plan_v420'))require_once __DIR__.'/agent-runtime-routing-v420.php';
    $plan=vp3_agent_runtime_plan_v420($db,$user,$agent,'chat');
    $route=$plan['route']??null;
    if(empty($plan['blocked'])&&!empty($plan['cloud']['ready'])){
        if($route==='vp3_cloud')return;
        if(!$automatic&&$route==='homeserver'&&($plan['effective_preference']??null)==='auto'
            &&!empty($plan['allow_vp3_fallback'])
            &&(!empty($plan['home']['cloud_allowed'])||!empty($plan['homeserver_cloud_allowed'])))return;
    }
    throw new DomainException('image_concept_cloud_unavailable',503);
}

/** Report why an enabled preference cannot currently run without exposing credentials. */
function vp3_image_auto_state_v1(PDO $db,array $user,int $agent,int $chat):array
{
    if(empty(vp3_image_auto_preference($user,$agent,$chat)['enabled']))return ['enabled'=>false];
    $state=['enabled'=>true];
    try{
        if(!vp3_specialist_runtime_access_v1($db,$user,'image-generator',true)['allowed'])
            return $state+['blocked'=>'Allow background work for Image Generator in Specialists.'];
        vp3_image_concept_route_v1($db,$user,$agent,true);
        vp3_image_queue_ready_v1($db,$user);
    }catch(PDOException $e){throw $e;}
    catch(DomainException $e){
        if($e->getMessage()!=='image_concept_cloud_unavailable')throw $e;
        return $state+['blocked'=>'Automatic images require an available VP3 Cloud route for this Chat. Check the Agent model setting.'];
    }catch(RuntimeException $e){
        if(!in_array($e->getCode(),[403,503],true))throw $e;
        // Admission errors are already owner-facing. Never surface an arbitrary exception.
        $reason=match($e->getPrevious()?->getMessage()){
            'personal_image_key_unavailable'=>'Check your OpenAI key in AI Providers.',
            'service_budget_exceeded'=>'Your image generation budget has been reached.',
            'service_policy_denied'=>'Your current account policy does not allow image generation.',
            'service_usage_unavailable'=>'Image usage tracking needs a database upgrade.',
            default=>$e->getCode()===403?'Your account does not include image generation.':'Check Image Studio availability and the image provider in Admin.',
        };
        return $state+['blocked'=>$reason];
    }
    return $state;
}

/** Use only the reviewed objective. No file contents, other findings, or client-supplied prompts. */
function vp3_image_opportunity_plan_v1(PDO $db,array $user,int $agent,int $chat,array $ref):array
{
    require_once __DIR__.'/specialist-events-v1.php';
    $q=$db->prepare("SELECT id,role,message,context_json FROM chat_messages WHERE id=? AND conversation_id=? AND role='assistant'");
    $q->execute([$ref['message'],$chat]);
    $post=$q->fetch(PDO::FETCH_ASSOC);
    $context=$post?json_decode((string)$post['context_json'],true,32):null;
    if(($context['source']??null)!=='specialist_event_v1'||($context['priority_opportunity']??false)!==true
        ||isset($ref['grant']))throw new RuntimeException('image_concept_changed',409);
    vp3_specialist_event_history_v1($db,$user,$agent,$chat,$post,$context,$image);
    if(!$image||!hash_equals($image['revision'],$ref['opportunity']))throw new RuntimeException('image_concept_changed',409);
    $plan=vp3_agent_chat_reply_image_plan_v1('Generate an image of '.$image['objective']);
    if(!$plan)throw new RuntimeException('image_concept_changed',409);
    $plan['title']=mb_substr($image['objective'],0,190);
    return $plan;
}

/** Verify the original Chat receipt and each source before paying for, or publishing, an image. */
function vp3_image_concept_current(PDO $db,array $user,int $agent,int $chat,array $ref,bool $worker=false):array
{
    vp3_private_owner_chat_scope_v1($db,$user,$agent,$chat,$db->inTransaction());
    vp3_image_concept_route_v1($db,$user,$agent,isset($ref['grant']));
    if(isset($ref['opportunity']))return vp3_image_opportunity_plan_v1($db,$user,$agent,$chat,$ref);
    $principal=vp3_initiative_principal_v1($db,$user,$agent);
    $loaded=vp3_initiative_followthrough_load_v1($db,$user,$principal,$chat,$ref['message'],$db->inTransaction());
    $s=$loaded['state'];
    if($s['state']!=='open'||$s['reply_ref']!==$ref['reply_ref']
        ||($loaded['goal']['tool']??null)!=='image.prepare')throw new RuntimeException('image_concept_changed',409);
    if($s['revision']!==$ref['revision']){
        // A typed confirmation can follow a click while the same image job is running.
        if(!$worker||$s['revision']<$ref['revision'])throw new RuntimeException('image_concept_changed',409);
        $q=$db->prepare("SELECT context_json FROM chat_messages WHERE conversation_id=? AND id=? AND role='user' AND user_id=?");
        $q->execute([$chat,$s['last_reply_message_id'],$user['id']]);
        $reply=json_decode((string)$q->fetchColumn(),true);
        if(($reply['initiative_reply_tool_v1']??null)!==vp3_initiative_image_proposal_plan_v1($loaded)
            ||($reply['initiative_reply_anchor_v1']['initiative_reply']['reply_ref']??null)!==$s['reply_ref'])
            throw new RuntimeException('image_concept_changed',409);
    }
    if(isset($ref['grant'])){
        $pref=vp3_image_auto_preference($user,$agent,$chat);
        if(empty($pref['enabled'])||$pref['grant']!==$ref['grant']||$ref['message']<=$pref['after'])
            throw new RuntimeException('image_concept_changed',409);
    }
    vp3_initiative_access_v1($db,$user,$loaded['goal']['binding']);
    vp3_initiative_work_sources_v1($db,$user,$loaded['goal']['binding'],$loaded['goal']);
    $plan=vp3_initiative_image_proposal_plan_v1($loaded)['plan'];
    $plan['title']=mb_substr($plan['prompt'],0,190);
    return $plan;
}

function vp3_image_concept_key(int $agent,int $chat,int $message):string
{
    return hash('sha256',"initiative-image|$agent|$chat|$message");
}

function vp3_image_concept_queue(PDO $db,array $user,int $agent,int $chat,array $ref):array
{
    $principal=vp3_initiative_principal_v1($db,$user,$agent);
    return vp3_image_queue_work_v1($db,$user,$principal,['conversation_id'=>$chat],vp3_image_concept_key($agent,$chat,$ref['message']),
        static function(string $model,array $prior=[])use($db,$user,$agent,$chat,$ref):array{
            $plan=vp3_image_concept_current($db,$user,$agent,$chat,$ref);
            if($prior)return array_intersect_key($prior,array_flip(['prompt','title','size','quality','background','count','mode','model','concept','references']));
            $refs=isset($ref['opportunity'])?[]:vp3_image_concept_portrait_refs($db,$user,$agent,$chat,$plan['prompt']);
            return $plan+['mode'=>'initiative_concept','model'=>$model,'concept'=>$ref]+($refs?['references'=>$refs]:[]);
        });
}

/** Advance only this already approved image. The worker and open Chat
 * compete for the same claim. A status check cannot admit a second job. */
function vp3_image_concept_advance_v1(PDO $db,array $user,int $agent,int $chat,int $message,string $id,?callable $transport=null):array
{
    vp3_private_owner_chat_scope_v1($db,$user,$agent,$chat);
    $row=vp3_image_row_v1($db,$user,$id);
    $config=json_decode($row['config_json'],true,16,JSON_THROW_ON_ERROR);
    if((int)$row['agent_id']!==$agent||(int)$row['conversation_id']!==$chat
        ||($config['mode']??null)!=='initiative_concept'||($config['concept']['message']??null)!==$message)
        throw new RuntimeException('Image request not found.',404);
    $view=vp3_image_view_v1($db,$user,$row);
    return ($view['status']==='queued'||!empty($view['lease_expired']))
        ?vp3_image_tick_v1($db,$user,$row,$transport):$view;
}

function vp3_image_auto_scan(PDO $db,array $user,int $agent,int $chat,array $pref):bool
{
    if(empty($pref['enabled']))return false;
    // Bound the number of source validations, not the number of old, closed or
    // already attempted suggestions. The queue rechecks the grant and exact source.
    $json=static function(string $path)use($db):string{
        $value="JSON_EXTRACT(CASE WHEN JSON_VALID(context_json) THEN context_json ELSE '{}' END,'$path')";
        return $db->getAttribute(PDO::ATTR_DRIVER_NAME)==='sqlite'?$value:"JSON_UNQUOTE($value)";
    };
    $params=[$chat,$pref['after']];
    $unattempted='';
    if(table_exists('agent_image_generations_v1')){
        $unattempted=" AND id NOT IN (
            SELECT COALESCE(CAST(JSON_EXTRACT(CASE WHEN JSON_VALID(config_json) THEN config_json ELSE '{}' END,
                '$.concept.message') AS SIGNED),0) FROM agent_image_generations_v1
            WHERE owner_user_id=? AND agent_id=? AND conversation_id=? AND user_message_id IS NULL)";
        array_push($params,(int)$user['id'],$agent,$chat);
    }
    $q=$db->prepare("SELECT id,context_json FROM chat_messages WHERE conversation_id=? AND id>? AND role='assistant' AND user_id IS NULL
        AND ".$json('$.source')."='agent_initiative'
        AND ".$json('$.initiative_output.type')."='initiative_image_concept'
        AND ".$json('$.initiative_work.followthrough.state')."='open'
        AND LENGTH(".$json('$.initiative_work.followthrough.reply_ref').")=64
        $unattempted ORDER BY id DESC LIMIT 24");
    $q->execute($params);
    foreach($q->fetchAll(PDO::FETCH_ASSOC) as $post){
        $id=(int)$post['id'];$context=json_decode($post['context_json'],true);
        $state=$context['initiative_work']['followthrough']??[];
        if(($state['state']??null)!=='open'||!is_int($state['revision']??null)||$state['revision']<1
            ||!is_string($state['reply_ref']??null)||!preg_match('/^[a-f0-9]{64}$/D',$state['reply_ref']))continue;
        try{
            vp3_image_concept_queue($db,$user,$agent,$chat,['message'=>$id,'revision'=>$state['revision'],'reply_ref'=>$state['reply_ref'],'grant'=>$pref['grant']]);
            return true;
        }catch(Vp3ImageActiveRequestExceptionV1){return false;}
        catch(RuntimeException|DomainException $e){if(!in_array($e->getCode(),[403,404,409],true))throw $e;}
    }
    return false;
}

/** Use the explicitly identified owner and their active creative-photo permission. */
function vp3_image_concept_portrait_refs(PDO $db,array $user,int $agent,int $chat,string $prompt):array
{
    if(!preg_match('/^(?:(?:create|draw|paint|make) (?:an? )?(?:editorial |stylized |realistic )?)?(?:portrait of (?:you|me|the (?:main user|owner))|(?:feature|depict|show) the (?:main user|owner))\b/iu',$prompt))return [];
    return vp3_image_owner_portrait_refs($db,$user,$agent,$chat);
}

function vp3_image_owner_portrait_refs(PDO $db,array $user,int $agent,int $chat,?int $requiredParticipant=null):array
{
    require_once __DIR__.'/agent-try-on-v1.php';
    require_once __DIR__.'/participant-updates-v1.php';
    $self=vp3_participant_settings_v1($db,$user)['self_participant_id'];
    if(!$self||($requiredParticipant!==null&&$self!==$requiredParticipant)||!table_exists('vp3_participant_creative_photos_v1'))return [];
    $grant=vp3_participant_creative_state($db,$user,$self);
    if(!$grant['enabled']||$grant['agent_id']!==$agent||$grant['conversation_id']!==$chat)return [];
    vp3_image_reference_cloud_v1($db,$user,$agent);
    $portrait=['kind'=>'portrait','id'=>$self,'revision'=>$grant['revision'],'sha256'=>$grant['photo_hash']];
    $portrait=vp3_try_on_reference($db,$user,$agent,$chat,$portrait,true);
    unset($portrait['bytes']);
    $q=$db->prepare("SELECT config_json FROM agent_image_generations_v1 WHERE owner_user_id=? AND agent_id=? AND conversation_id=?
        AND asset_id>0 AND JSON_EXTRACT(config_json,'$.mode')='try_on' AND JSON_EXTRACT(config_json,'$.ad_delivery') IS NULL AND JSON_EXTRACT(config_json,'$.sample_ppr') IS NULL
        ORDER BY created_at DESC,generation_id DESC LIMIT 24");
    $q->execute([(int)$user['id'],$agent,$chat]);
    foreach($q->fetchAll(PDO::FETCH_COLUMN) as $json){
        $refs=json_decode($json,true)['references']??[];
        if(($refs[0]['sha256']??null)!==$portrait['sha256']||($refs[1]['kind']??null)!=='media')continue;
        try{$current=vp3_try_on_reference($db,$user,$agent,$chat,$refs[1],false);}
        catch(DomainException|InvalidArgumentException){continue;}
        if($current['sha256']===$refs[1]['sha256'])return [$portrait,$refs[1]];
    }
    return [$portrait];
}

function vp3_image_concept_reference_images(PDO $db,array $user,array $row,array $config,bool $lock=false,bool $pixels=false):array
{
    require_once __DIR__.'/agent-try-on-v1.php';
    require_once __DIR__.'/participant-updates-v1.php';
    if(($config['mode']??null)==='participant_creative'){
        require_once __DIR__.'/participant-creative-images-v1.php';
        vp3_participant_creative_job_source($db,$user,$row,$config,$lock);
    }
    vp3_image_reference_cloud_v1($db,$user,(int)$row['agent_id']);
    if(vp3_participant_settings_v1($db,$user)['self_participant_id']!==$config['references'][0]['id'])
        throw new DomainException('Owner portrait changed.',409);
    $images=[];
    foreach($config['references'] as $index=>$saved){
        $ref=vp3_try_on_reference($db,$user,(int)$row['agent_id'],(int)$row['conversation_id'],$saved,$index===0,$lock);
        if($ref['sha256']!==$saved['sha256'])throw new DomainException('Reference changed.',409);
        if($pixels)$images[]='data:'.$ref['mime_type'].';base64,'.base64_encode($ref['bytes']);
    }
    return $images;
}
