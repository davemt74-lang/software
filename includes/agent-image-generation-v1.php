<?php
declare(strict_types=1);
require_once __DIR__.'/agent-image-provider-v1.php';
require_once __DIR__.'/ai-service-policy-v1.php';
require_once __DIR__.'/ai-service-usage-v1.php';
require_once __DIR__.'/user-llm-v1.php';
require_once __DIR__.'/agent-specialist-runtime-v1.php';

/** Native product image tools keep their own grants; specialist work has its owning specialist. */
function vp3_image_specialist_v1(array $config): ?string
{
    return match($config['mode']??''){
        'workspace','profile_owner_reference','canvas_app','canvas_icon'=>null,
        'marketing_scene','marketing_reference'=>'marketing',
        default=>'image-generator',
    };
}

/** A rejected new request points to existing owner work, never to an accepted generation. */
final class Vp3ImageActiveRequestExceptionV1 extends RuntimeException
{
    public function __construct(public readonly array $conflict)
    {
        parent::__construct('An image request is already active. Finish or cancel it before creating another.',409);
    }
}

/** Only the exact model and funding are persisted with a job. Credentials are read at execution. */
function vp3_image_route_v1(PDO $pdo,array $user,?array $config=null): array
{
    $settings=vp3_image_settings_v1();
    if(!$settings['enabled']||!function_exists('curl_init'))throw new RuntimeException('provider_unavailable',503);
    $policy=vp3_ai_service_policy_v1($pdo,$user,'image_generation');
    if(!$policy['enabled'])throw new RuntimeException($policy['reason']==='service_budget_exhausted'?'service_budget_exceeded':'service_policy_denied',503);
    $funding=vp3_user_llm_v1_funding($pdo,$user);
    $frozen=null;
    if($config!==null){
        $saved=$config['provider_route']??null;
        // Older queued jobs implicitly used site funding, except for explicit per-service grants.
        $admittedFunding=$config['funding_source']??$saved['funding']??'system';
        $oldPersonal=!isset($config['funding_source'])&&$admittedFunding==='own_key';
        if($oldPersonal||$admittedFunding!==$funding||($saved!==null&&(!$policy['configured']||($saved['model']??null)!==$config['model']))){
            throw new RuntimeException('provider_route_changed',503);
        }
        $frozen=['provider'=>$saved['provider']??'openai','model'=>$config['model']];
    }
    if(($policy['configured']||$funding==='own_key')&&!vp3_ai_service_usage_ready_v1($pdo))throw new RuntimeException('service_usage_unavailable',503);

    $targets=$policy['configured']?[$policy['primary'],$policy['fallback']]:[['provider'=>'openai','model'=>$settings['model']]];
    foreach($targets as $target){
        if($target===null||$target['provider']!=='openai'||!vp3_ai_service_target_allowed_v1($policy,$target))continue;
        if($frozen!==null&&$target!==$frozen)continue;
        $key=$funding==='own_key'
            ?vp3_user_llm_v1_saved_key($pdo,(int)$user['id'],'openai')
            :(ai_provider_enabled('openai')?ai_provider_api_key('openai'):'');
        if($key!=='')return ['target'=>$target,'funding'=>$funding,'api_key'=>$key,'policy'=>$policy];
        if($frozen===null&&$funding==='own_key')throw new RuntimeException('personal_image_key_unavailable',503);
        break;
    }
    throw new RuntimeException($frozen===null?'provider_unavailable':'provider_route_changed',503);
}

function vp3_image_account_provider_ready_v1(PDO $pdo,array $user): bool
{
    try{vp3_image_route_v1($pdo,$user);return true;}
    catch(RuntimeException $e){return false;}
}

function vp3_image_admission_route_v1(PDO $pdo,array $user): array
{
    try{return vp3_image_route_v1($pdo,$user);}
    catch(RuntimeException $e){
        $message=match($e->getMessage()){
            'service_usage_unavailable'=>'Run Database Upgrade to enable image-generation usage tracking.',
            'service_policy_denied'=>'Image generation is unavailable under the current account policy.',
            'service_budget_exceeded'=>'The account’s image-generation token limit was reached.',
            'personal_image_key_unavailable'=>'Save an OpenAI key in AI Providers to generate images with your own keys.',
            default=>'Image generation needs an available route in Admin → AI.',
        };
        throw new RuntimeException($message,503,$e);
    }
}

function vp3_image_schema_v1(PDO $pdo,bool $workbench=false): void
{
    $pdo->exec("CREATE TABLE IF NOT EXISTS agent_image_generations_v1 (generation_id CHAR(36) NOT NULL PRIMARY KEY,owner_user_id BIGINT NOT NULL,agent_id BIGINT NOT NULL,conversation_id BIGINT NOT NULL,user_message_id BIGINT NULL,request_hash CHAR(64) NOT NULL,run_id BIGINT NOT NULL UNIQUE,config_json TEXT NOT NULL,provider_started_at VARCHAR(32) NOT NULL DEFAULT '',asset_id BIGINT NOT NULL DEFAULT 0,usage_json TEXT NULL,error_code VARCHAR(60) NOT NULL DEFAULT '',created_at VARCHAR(32) NOT NULL,UNIQUE(owner_user_id,user_message_id))");
    $pdo->exec("CREATE TABLE IF NOT EXISTS agent_image_generation_assets_v1 (generation_id CHAR(36) NOT NULL,owner_user_id BIGINT NOT NULL,sequence_no INTEGER NOT NULL,asset_id BIGINT NOT NULL,PRIMARY KEY(generation_id,sequence_no),UNIQUE(owner_user_id,asset_id))");
    if($workbench&&$pdo->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql'){
        $nullable=$pdo->query("SELECT IS_NULLABLE FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE()
            AND TABLE_NAME='agent_image_generations_v1' AND COLUMN_NAME='user_message_id'")->fetchColumn();
        if($nullable==='NO')$pdo->exec('ALTER TABLE agent_image_generations_v1 MODIFY user_message_id BIGINT NULL');
    }
}
function vp3_image_scope_v1(PDO $pdo,array $user,array $principal,array $context): array
{
    if(!function_exists('vp3_agent_chat_resolve_agent_v380'))require_once __DIR__.'/agent-chat-boundary-v380.php';
    if(!function_exists('knowledge_retrieval_v162_owner_session'))require_once __DIR__.'/knowledge-retrieval-v162.php';
    if(!knowledge_retrieval_v162_owner_session($user,$principal)||(int)($context['conversation_id']??0)<1)throw new RuntimeException('Owner conversation required.',403);
    return vp3_capability_live_user_v1($pdo,$user,$principal,$context,null);
}
function vp3_image_row_v1(PDO $pdo,array $user,string $id): array
{
    if(!preg_match('/^[a-f0-9-]{36}$/D',$id))throw new InvalidArgumentException('Invalid image request.');
    $q=$pdo->prepare('SELECT * FROM agent_image_generations_v1 WHERE generation_id=? AND owner_user_id=?');$q->execute([$id,(int)$user['id']]);$row=$q->fetch(PDO::FETCH_ASSOC);if(!$row)throw new RuntimeException('Image request not found.',404);return $row;
}
function vp3_image_authority_v1(PDO $pdo,array $user,array $row): array
{
    if((int)$row['owner_user_id']!==(int)$user['id'])throw new RuntimeException('Image request not found.',404);
    if(vp3_image_workspace_row_v1($row))return vp3_image_workspace_owner_v1($pdo,$user);
    $principal=['kind'=>(int)$row['agent_id']>0?'user_agent':'system','owner_user_id'=>(int)$user['id'],'agent_id'=>(int)$row['agent_id']];
    return vp3_image_scope_v1($pdo,$user,$principal,['conversation_id'=>(int)$row['conversation_id']]);
}
function vp3_image_workspace_row_v1(array $row): bool
{
    return (int)$row['conversation_id']===0&&(int)$row['agent_id']===0&&$row['user_message_id']===null;
}
function vp3_image_workspace_owner_v1(PDO $pdo,array $user): array
{
    return vp3_capability_live_user_v1($pdo,$user,['kind'=>'system'],[],null);
}
function vp3_image_text_plan_v1(array $plan): array
{
    $prompt=$plan['prompt']??'';$title=$plan['title']??'';$size=$plan['size']??'1024x1024';$quality=$plan['quality']??'medium';$background=$plan['background']??'opaque';
    $count=vp3_image_count_v1($plan);
    if(!is_string($prompt)||mb_strlen(trim($prompt))<3||mb_strlen($prompt)>4000||!is_string($title)||mb_strlen($title)>190||!in_array($size,['1024x1024','1536x1024','1024x1536'],true)||!in_array($quality,['low','medium','high'],true)||!in_array($background,['opaque','transparent'],true))throw new InvalidArgumentException('Use a prompt of 3 to 4,000 characters, an optional title of up to 190 characters, and one of the available image settings.');
    return ['prompt'=>trim($prompt),'title'=>trim($title),'size'=>$size,'quality'=>$quality,'background'=>$background,
        ...(array_key_exists('count',$plan)?['count'=>$count]:[])];
}
function vp3_image_lock_conversation_v1(PDO $pdo,int $uid,int $cid,int $aid): void
{
    if(!vp3_agent_chat_conversation_v380($pdo,$cid,$uid,$aid>0?['id'=>$aid]:null,true)){
        throw new RuntimeException('Image conversation access changed.',403);
    }
}
function vp3_image_lock_owner_v1(PDO $pdo,int $owner): void
{
    $lock=$pdo->prepare('SELECT id FROM users WHERE id=? FOR UPDATE');
    $lock->execute([$owner]);
    $lock->fetchColumn();
}
function vp3_image_run_v1(PDO $pdo,array $user,array $row,bool $lock=false): array
{
    require_once __DIR__.'/agent-worker-cloud-v1910.php';
    $run=agent_workflow_row_v1400($pdo,(int)$user['id'],(int)$row['run_id'],$lock);
    $origin=vp3_image_workspace_row_v1($row)?'media_library':'chat';
    if(!$run||$run['origin']!==$origin||$run['source_kind']!=='image_generation'||$run['source_key']!==$row['generation_id']||(int)($run['agent_id']??0)!==(int)$row['agent_id']||$run['execution_target']!=='cloud'||$run['capability_key']!=='images.generate')throw new RuntimeException('Image job binding is unavailable.',409);
    return $run;
}

/** Canonical lease recovery owns its transactions and never starts provider work. */
function vp3_image_reconcile_expired_v1(PDO $pdo,array $user): void
{
    if($pdo->inTransaction())throw new LogicException('Recover image leases before opening the admission transaction.');
    if(table_exists('vp3_coding_canvas_image_requests_v1')){
        require_once __DIR__.'/coding-canvas-images-v1.php';
        vp3_coding_canvas_images_reconcile_v1($pdo,$user);
    }
    $q=$pdo->prepare("SELECT g.* FROM agent_image_generations_v1 g
        JOIN agent_workflow_runs r ON r.id=g.run_id AND r.owner_user_id=g.owner_user_id
        WHERE g.owner_user_id=? AND r.status='executing' AND r.lease_expires_at IS NOT NULL
        AND r.lease_expires_at<UTC_TIMESTAMP() ORDER BY r.lease_expires_at,r.id LIMIT 5");
    $q->execute([(int)$user['id']]);
    foreach($q->fetchAll(PDO::FETCH_ASSOC) as $row){
        try{
            $live=vp3_image_authority_v1($pdo,$user,$row);
            $run=vp3_image_run_v1($pdo,$live,$row);
        }catch(PDOException $error){throw $error;}
        catch(RuntimeException $error){continue;} // Changed source authority stays available through owner workflow management.
        agent_job_recover_expired_v1900($pdo,$live,1,(int)$run['id']);
    }
}

/** Only a server-created live product placement may overlap a private fitting. */
function vp3_image_try_on_role_v1(array $config): string
{
    if(($config['mode']??'')!=='try_on'||isset($config['sample_ppr'])||isset($config['test_ad']))return '';
    if(!isset($config['ad_delivery']))return 'preview';
    $ad=$config['ad_delivery'];
    return is_array($ad['interest']??null)&&($ad['ad_scope']['demo']??null)===false
        &&str_starts_with($ad['campaign']??'','ad-')?'automatic_ad':'';
}

/** The owner lock serializes admission. A compatible job cannot hide a second, conflicting one. */
function vp3_image_active_conflict_v1(PDO $pdo,array $user,array $incoming=[]): ?array
{
    $q=$pdo->prepare("SELECT g.*,r.status AS active_status FROM agent_image_generations_v1 g
        JOIN agent_workflow_runs r ON r.id=g.run_id AND r.owner_user_id=g.owner_user_id
        WHERE g.owner_user_id=? AND r.status IN ('approved','executing','paused') ORDER BY r.id LIMIT 2");
    $q->execute([(int)$user['id']]);
    $compatible=match(vp3_image_try_on_role_v1($incoming)){
        'preview'=>'automatic_ad','automatic_ad'=>'preview',default=>null
    };
    while($row=$q->fetch(PDO::FETCH_ASSOC)){
        if($compatible===null||vp3_image_try_on_role_v1(json_decode($row['config_json'],true)?:[])!==$compatible)break;
        $compatible=null; // At most one automatic ad and one preview per owner.
    }
    $q->closeCursor();
    if(!$row)return null;
    $run=vp3_image_run_v1($pdo,$user,$row);
    $workspace=vp3_image_workspace_row_v1($row);$source=null;
    try{
        vp3_image_authority_v1($pdo,$user,$row);
        if($workspace)$source=url('/media-library.php');
        else{
            $source=url('/chat.php?agent='.((int)$row['agent_id']>0?(int)$row['agent_id']:'system')
                .'&conversation_id='.(int)$row['conversation_id']);
            if($row['user_message_id']!==null){
                $turn=$pdo->prepare("SELECT id FROM chat_messages WHERE id=? AND conversation_id=? AND user_id=? AND role='user'");
                $turn->execute([(int)$row['user_message_id'],(int)$row['conversation_id'],(int)$user['id']]);
                if($turn->fetchColumn())$source.='&message_id='.(int)$row['user_message_id'];
            }
        }
    }catch(PDOException $error){throw $error;}
    catch(RuntimeException $error){$source=null;}
    return ['contract'=>'vp3.image-conflict.v1','generation_id'=>$row['generation_id'],'job_id'=>(int)$run['id'],
        'status'=>match($row['active_status']){'approved'=>'queued','executing'=>'generating',default=>'paused'},
        'origin'=>$workspace?'media_library':'chat','agent_id'=>(int)$row['agent_id'],
        'conversation_id'=>(int)$row['conversation_id'],'user_message_id'=>$row['user_message_id']===null?null:(int)$row['user_message_id'],
        'provider_started'=>$row['provider_started_at']!=='',
        'manage_url'=>has_permission('account.access',$user)?url('/agent-workflows.php?id='.(int)$run['id']):null,'source_url'=>$source];
}

function vp3_image_view_v1(PDO $pdo,array $user,array $row): array
{
    vp3_image_authority_v1($pdo,$user,$row);$run=vp3_image_run_v1($pdo,$user,$row);
    $config=json_decode($row['config_json'],true,16,JSON_THROW_ON_ERROR);$count=vp3_image_count_v1($config);
    $status=match($run['status']){'approved','queued'=>'queued','executing'=>'generating',default=>$run['status']};
    $activeLeaseExpiresAt=null;$leaseExpired=false;
    if($run['status']==='executing'&&(int)($run['current_action_id']??0)>0&&!empty($run['lease_token'])){
        $expires=strtotime((string)($run['lease_expires_at']??'').' UTC');
        if($expires!==false){
            $now=time();
            if($expires>$now)$activeLeaseExpiresAt=$expires*1000;
            elseif($expires<$now)$leaseExpired=true;
        }
    }
    $assets=[];$asset=null;
    if($status==='completed'){
        $ids=[];
        if(table_exists('agent_image_generation_assets_v1')){
            $q=$pdo->prepare('SELECT asset_id FROM agent_image_generation_assets_v1 WHERE generation_id=? AND owner_user_id=? ORDER BY sequence_no');
            $q->execute([$row['generation_id'],(int)$user['id']]);$ids=array_map('intval',$q->fetchAll(PDO::FETCH_COLUMN));
        }
        if(!$ids&&(int)$row['asset_id']>0)$ids=[(int)$row['asset_id']];
        foreach($ids as $id){$saved=media_studio_asset($id,$user);if($saved)$assets[]=media_studio_asset_payload($saved);}
        $asset=$assets[0]??null;
        if(count($assets)!==$count||count(array_filter($assets,static fn(array $item):bool=>$item['available']))!==$count)$status='file_unavailable';
    }
    $referenceId=(int)($config['reference']['asset_id']??0);$referenceAsset=null;
    if($referenceId>0){$saved=media_studio_asset($referenceId,$user);if($saved&&$saved['media_type']==='photo')$referenceAsset=media_studio_asset_payload($saved);}
    $referenceIds=[];$referenceAssets=[];
    if(($config['mode']??null)==='chat_references'){
        foreach($config['references']??[] as $source){
            $id=(int)($source['asset_id']??0);$referenceIds[]=$id;
            $saved=$id>0?media_studio_asset($id,$user):null;$payload=null;
            if($saved&&$saved['media_type']==='photo'){
                try{
                    require_once __DIR__.'/agent-image-reference-v1.php';
                    $current=vp3_image_reference_source_v1($pdo,$user,$id);
                    if(hash_equals((string)($source['revision']??''),$current['revision']))$payload=media_studio_asset_payload($saved);
                }catch(DomainException){}
            }
            $referenceAssets[]=$payload??['id'=>$id,'available'=>false,'title'=>'Reference photo unavailable'];
        }
    }
    $messages=[
        'provider_access_denied'=>'OpenAI denied this image request. Check image-model access for the selected API key.',
        'provider_rate_limited'=>'OpenAI rate-limited the image request. It was not automatically retried.',
        'provider_request_rejected'=>'OpenAI rejected the image request. Revise the prompt or check the image settings.',
        'subscription_required'=>'The account needs sufficient AI quota before generating an image.',
        'provider_unavailable'=>'Image generation is disabled or the selected OpenAI key is unavailable.',
        'provider_route_changed'=>'The approved image route changed or its API key became unavailable. Start a new request to use the current route.',
        'service_policy_denied'=>'Image generation is unavailable under the current account policy.',
        'service_budget_exceeded'=>'The account’s image-generation token limit was reached.',
        'service_usage_unavailable'=>'Image-generation usage tracking is unavailable.',
        'provider_usage_unconfirmed'=>'OpenAI did not return verifiable usage. The request was not automatically retried.',
        'quota_preflight_failed'=>'The AI quota check did not complete. No image request was sent to OpenAI.',
        'specialist_unavailable'=>'The specialist settings changed, so this image assignment stopped. Enable the specialist and start a fresh request to continue.',
        'image_storage_unavailable'=>'The generated image could not be saved in private storage. The request was not automatically retried.',
        'image_concept_changed'=>'The concept, its sources or your permission changed. The image request stopped.',
        'image_concept_cloud_unavailable'=>'The permitted Cloud connection for this suggestion is unavailable. Check the Agent’s compute settings.',
        'image_source_changed'=>'The selected screen capture changed or was removed. No edited image was saved.',
        'participant_image_permission_changed'=>'The participant photo, inspiration or Chat permission changed. The creative image stopped.',
        'image_reference_changed'=>'An attached reference image changed or was removed. No new images were saved.',
        'marketing_source_changed'=>'The reviewed marketing variant or product photo changed. No image was saved.',
        'canvas_icon_source_changed'=>'The private Canvas or its icon changed before this image finished.',
        'canvas_app_source_changed'=>'The app version, image permission or connected-phone access changed. No app image was published.',
        'call_image_permission_changed'=>'The call, Agent conversation permission or image settings changed. No call image was published.',
    ];
    $error=$row['error_code'];$message=$error!==''?($messages[$error]??'The image result could not be confirmed. The provider may already have processed the request; it was not automatically retried.'):($status==='failed'?'The image job stopped without a confirmed result. It was not automatically retried.':'');
    if($error===''&&$status==='failed'&&($run['last_error_class']??'')==='lease_expired'){
        $message=$row['provider_started_at']!==''
            ?'The Cloud worker stopped before confirming the image. OpenAI may have processed the request. It was not automatically retried.'
            :'The Cloud worker stopped before sending the image request to OpenAI.';
    }
    $providerStarted=$row['provider_started_at']!==''?strtotime($row['provider_started_at'].' UTC'):false;
    return ['id'=>$row['generation_id'],'title'=>$config['title'],'prompt'=>$config['prompt'],'model'=>$config['model'],'size'=>$config['size'],'quality'=>$config['quality'],'background'=>$config['background'],'status'=>$status,'message'=>$message,'asset'=>$asset,'assets'=>$assets,'count'=>$count,
        'completed_count'=>count(array_filter($assets,static fn(array $item):bool=>$item['available'])),'reference_asset_id'=>$referenceId,'reference_asset'=>$referenceAsset,
        ...($referenceIds?['reference_asset_ids'=>$referenceIds,'reference_assets'=>$referenceAssets,
            'reference_revisions'=>array_column($config['references'],'revision'),'reference_mode'=>'references']:[]),
        'job_id'=>(int)$row['run_id'],'provider_started'=>$row['provider_started_at']!=='','provider_started_at'=>$providerStarted!==false?gmdate('c',$providerStarted):null,'created_at'=>$row['created_at'],'active_lease_expires_at'=>$activeLeaseExpiresAt,
        ...($leaseExpired?['lease_expired'=>true]:[]),...(isset($config['mode'])?['mode'=>$config['mode']]:[])];
}

/** The canonical workflow is the execution queue; this table binds prompt, turn and output. */
function vp3_image_queue_v1(PDO $pdo,array $user,array $principal,array $plan,array $context): array
{
    $user=vp3_image_scope_v1($pdo,$user,$principal,$context);$uid=(int)$user['id'];$cid=(int)$context['conversation_id'];$aid=($principal['kind']??'')==='user_agent'?(int)$principal['agent_id']:0;$turn=(int)($context['chat_user_message_id']??0);
    vp3_image_queue_ready_v1($pdo,$user,false);
    $q=$pdo->prepare("SELECT id FROM chat_messages WHERE id=? AND conversation_id=? AND user_id=? AND role='user'");$q->execute([$turn,$cid,$uid]);if(!$q->fetchColumn())throw new RuntimeException('The current user turn could not be verified.',403);
    $plan=vp3_image_text_plan_v1($plan);
    $config=['prompt'=>$plan['prompt'],'title'=>mb_substr($plan['title']?:$plan['prompt'],0,190),'size'=>$plan['size'],'quality'=>$plan['quality'],'background'=>$plan['background'],'count'=>vp3_image_count_v1($plan)];
    $referenceId=array_key_exists('image_reference_asset_id',$context)?$context['image_reference_asset_id']:0;
    $referenceIds=$context['image_reference_asset_ids']??[];
    if(!is_int($referenceId)||$referenceId<0)throw new InvalidArgumentException('Choose a valid private base image.');
    if(!is_array($referenceIds)||!array_is_list($referenceIds)||($referenceIds&&$referenceId>0))throw new InvalidArgumentException('Choose one image reference mode.');
    if($referenceId>0||$referenceIds)require_once __DIR__.'/agent-image-reference-v1.php';
    return vp3_image_admit_v1($pdo,$user,$cid,$aid,$turn,hash('sha256','image:'.$uid.':'.$turn),
        static function(string $model)use($pdo,$user,$principal,$context,$aid,$referenceId,$referenceIds,$config):array{
            if($referenceIds){
                vp3_image_reference_cloud_v1($pdo,$user,$aid);
                $revisions=$context['image_reference_revisions']??null;
                if(!is_array($revisions))throw new InvalidArgumentException('Review the selected reference photos again.');
                $sources=vp3_image_references_validate_v1($pdo,$user,$principal,$context,$referenceIds,$revisions);
                return [...$config,'model'=>$model,'mode'=>'chat_references','references'=>$sources];
            }
            if($referenceId===0)return [...$config,'model'=>$model];
            vp3_image_reference_cloud_v1($pdo,$user,$aid);
            $source=vp3_image_reference_validate_v1($pdo,$user,$principal,$context,$referenceId);
            return [...$config,'model'=>$model,'mode'=>'chat_reference','reference'=>$source];
        });
}

function vp3_image_queue_ready_v1(PDO $pdo,array $user,bool $checkProvider=true): void
{
    require_once __DIR__.'/agent-worker-cloud-v1910.php';
    if(!subscription_has_entitlement($user,'main_ai.access'))throw new RuntimeException('AI image generation is not included in this account.',403);
    if(!agent_job_engine_schema_ready_v1900($pdo)||!agent_job_control_ready_v1900($pdo)||!media_studio_schema_ready())throw new RuntimeException('Image generation needs the current job and Media Studio database upgrade.',503);
    if($checkProvider)vp3_image_admission_route_v1($pdo,$user);
}

function vp3_image_workbench_key_v1(int $owner,string $request): string
{
    return hash('sha256','image:workbench:'.$owner.':'.$request);
}

function vp3_image_queue_work_v1(PDO $pdo,array $user,array $principal,array $context,string $request,callable $configure): array
{
    if(!preg_match('/\A[a-f0-9]{64}\z/',$request))throw new DomainException('Review the image edit again before creating it.',409);
    $user=vp3_image_scope_v1($pdo,$user,$principal,$context);
    vp3_image_queue_ready_v1($pdo,$user,false);
    return vp3_image_admit_v1($pdo,$user,(int)$context['conversation_id'],(int)$principal['agent_id'],null,
        vp3_image_workbench_key_v1((int)$user['id'],$request),$configure);
}

function vp3_image_queue_workspace_v1(PDO $pdo,array $user,array $plan,string $request,?array $profileReference=null): array
{
    if (defined('VP3_PHONE_AGENT_NATIVE_V1')) vp3_phone_agent_native_execution_current_v1($pdo);
    if(!preg_match('/\A[a-f0-9]{32}\z/',$request))throw new InvalidArgumentException('Review this image request again.');
    $user=vp3_image_workspace_owner_v1($pdo,$user);
    vp3_image_queue_ready_v1($pdo,$user,false);
    $plan=vp3_image_text_plan_v1($plan);
    $plan['title']=mb_substr($plan['title']!==''?$plan['title']:$plan['prompt'],0,190);
    if($profileReference===null){
        return vp3_image_admit_v1($pdo,$user,0,0,null,hash('sha256','image:media-library:'.$user['id'].':'.$request),
            static fn(string $model):array=>[...$plan,'model'=>$model,'mode'=>'workspace']);
    }
    require_once __DIR__.'/profile-image-owner-generation-v1.php';
    $selection=vp3_profile_owner_image_selection_v1($profileReference);
    return vp3_image_admit_v1($pdo,$user,0,0,null,hash('sha256','image:media-library:'.$user['id'].':'.$request),
        static function(string $model)use($pdo,$user,$plan,$selection):array{
            $source=vp3_profile_owner_image_frozen_source_v1($pdo,$user,$selection,$pdo->inTransaction());
            return [...$plan,'model'=>$model,'mode'=>'profile_owner_reference',
                'profile_reference'=>$selection,'reference'=>$source];
        });
}

function vp3_image_admit_v1(PDO $pdo,array $user,int $cid,int $aid,?int $turn,string $key,callable $configure): array
{
    $uid=(int)$user['id'];$id=substr($key,0,8).'-'.substr($key,8,4).'-'.substr($key,12,4).'-'.substr($key,16,4).'-'.substr($key,20,12);
    $workspace=$cid===0&&$aid===0&&$turn===null;
    $edit=$turn===null&&!$workspace;
    vp3_image_schema_v1($pdo,$turn===null);
    vp3_image_reconcile_expired_v1($pdo,$user);
    $pdo->beginTransaction();try{
        // One owner lock serializes concurrent admission without a separate queue.
        vp3_image_lock_owner_v1($pdo,$uid);
        if (defined('VP3_PHONE_AGENT_NATIVE_V1')) vp3_phone_agent_native_execution_current_v1($pdo);
        if($workspace)vp3_image_workspace_owner_v1($pdo,$user);
        elseif($edit)vp3_image_lock_conversation_v1($pdo,$uid,$cid,$aid);
        $q=$pdo->prepare('SELECT * FROM agent_image_generations_v1 WHERE owner_user_id=? AND '.($turn===null?'generation_id=?':'user_message_id=?'));
        $q->execute([$uid,$turn??$id]);$old=$q->fetch(PDO::FETCH_ASSOC);
        if($old){
            $saved=json_decode($old['config_json'],true,16,JSON_THROW_ON_ERROR);
            $config=$configure($saved['model'],$saved);
            if(isset($saved['provider_route']))$config['provider_route']=$saved['provider_route'];
            if(isset($saved['funding_source']))$config['funding_source']=$saved['funding_source'];
            if(!isset($saved['count'])&&($config['count']??1)===1)unset($config['count']);
        }else{
            $route=vp3_image_admission_route_v1($pdo,$user);
            $config=$configure($route['target']['model']);
            if($route['policy']['configured'])$config['provider_route']=$route['target'];
            $config['funding_source']=$route['funding'];
        }
        $marketing=in_array($config['mode']??null,['marketing_scene','marketing_reference'],true);
        $specialist=vp3_image_specialist_v1($config);
        if($specialist!==null){
            $specialistState=vp3_specialist_runtime_assert_v1($pdo,$user,$specialist,(($config['mode']??'')==='participant_creative'||isset($config['concept']['grant'])),$old?($saved['_specialist_management']??null):null,$old!==false);
            if(!$old)$config['_specialist_management']=vp3_specialist_runtime_stamp_v1($specialistState);
            elseif(isset($saved['_specialist_management']))$config['_specialist_management']=$saved['_specialist_management'];
        }
        $icon=($config['mode']??null)==='canvas_icon';
        $canvasApp=($config['mode']??null)==='canvas_app';
        $callImage=($config['mode']??null)==='call_image';
        $creative=($config['mode']??null)==='participant_creative';if($callImage||$creative||in_array($config['mode']??'',['try_on','initiative_concept'],true))$edit=false;
        $hash=hash('sha256',json_encode([$cid,$aid,$config],JSON_THROW_ON_ERROR));
        if($old){if(!hash_equals($old['request_hash'],$hash))throw new RuntimeException($turn===null?'This approval already has a different image request.':'This user turn already has a different image request.',409);$pdo->commit();return vp3_image_view_v1($pdo,$user,$old);}
        $conflict=vp3_image_active_conflict_v1($pdo,$user,$config);
        if($conflict!==null){
            $error=new Vp3ImageActiveRequestExceptionV1($conflict);
            throw $edit?new DomainException($error->getMessage(),409,$error):$error;
        }
        $title=mb_substr(($edit&&!$marketing&&!$icon&&!$canvasApp?'Edit capture: ':'Generate image: ').$config['title'],0,190);
        $label=match(true){$creative=>'Create a private participant portrait',$callImage=>'Create requested image during live Agent conversation',$canvasApp=>'Create image for approved Canvas app',$icon=>'Create Canvas app icon',$marketing=>'Create marketing image',$edit=>'Edit selected screen capture',default=>'Generate requested image'};
        $instruction=match(true){$creative=>'Use the participant portrait approved for this private Chat.',$canvasApp&&isset($config['canvas_app']['automatic'])=>'Create one image for the exact saved app and its owner-approved automatic trigger.',$canvasApp=>'Create one image for the exact saved app, permission and user interaction.',$icon=>'Create one private icon for the tested Canvas.',$marketing=>'Prepare one private image for the exact reviewed marketing variant.',$edit=>'Edit one reviewed capture with the frozen owner instruction.',default=>'Create one image from the frozen owner prompt.'};
        // Only auto-approved text concepts may resume an abandoned preparation.
        // Dispatch consumes that allowance in the same transaction as the provider marker.
        $resumable=($config['mode']??null)==='initiative_concept'&&isset($config['concept']['grant'])&&empty($config['references']);
        $attempts=$resumable?2:1;
        $decision=$resumable?'Auto-create enabled for this Chat. One recovery before dispatch. One provider call.'
            :'Explicit owner image request. One provider call. No automatic replay.';
        $pdo->prepare("INSERT INTO agent_workflow_runs(owner_user_id,agent_id,workflow_type,origin,source_kind,source_key,source_hash,dedupe_key,title,goal,decision_summary,status,risk_level,requires_approval,approval_status,execution_target,capability_key,max_attempts,retry_backoff_seconds,timeout_seconds,current_action_id) VALUES(?,?,'image_generation',?,'image_generation',?,?,?,?,?,?,'approved','low',0,'not_required','cloud','images.generate',?,60,300,NULL)")->execute([$uid,$aid?:null,$workspace?'media_library':'chat',$id,sha1($config['prompt']),$key,$title,$config['title'],$decision,$attempts]);$run=(int)$pdo->lastInsertId();
        $pdo->prepare("INSERT INTO agent_workflow_actions(run_id,owner_user_id,sequence_no,action_key,action_type,label,summary,status,requires_approval,execution_target,capability_key,max_attempts,timeout_seconds) VALUES(?,?,1,?,'execute',?,?,'queued',0,'cloud','images.generate',?,300)")->execute([$run,$uid,$id,$label,$instruction,$attempts]);
        $pdo->prepare('INSERT INTO agent_image_generations_v1(generation_id,owner_user_id,agent_id,conversation_id,user_message_id,request_hash,run_id,config_json,created_at) VALUES(?,?,?,?,?,?,?,?,?)')->execute([$id,$uid,$aid,$cid,$turn,$hash,$run,json_encode($config,JSON_THROW_ON_ERROR),gmdate('Y-m-d H:i:s')]);
        $summary=match(true){$creative=>'Creative portrait queued under the saved participant permission.',$canvasApp=>'App image queued under the owner-enabled saved Canvas permission.',$icon=>'App icon queued for the tested owner Canvas.',$workspace=>'Image request approved in the owner Media Library.',$marketing=>'Marketing image queued for the exact owner-reviewed variant.',$edit=>'Image edit queued from the current owner Workbench approval.',default=>'Image request queued from the current owner Chat turn.'};
        agent_workflow_event_v1400($pdo,$uid,$run,'image_requested','','approved','user',$summary,['generation_id'=>$id]);$pdo->commit();return vp3_image_view_v1($pdo,$user,vp3_image_row_v1($pdo,$user,$id));
    }catch(Throwable $e){if($pdo->inTransaction())$pdo->rollBack();throw $e;}
}

function vp3_image_execute_v1(PDO $pdo,array $user,array $claim,?callable $transport=null): array
{
    require_once __DIR__.'/agent-worker-cloud-v1910.php';
    $run=agent_worker_cloud_active_row_v1910($pdo,$user,$claim);if(!$run||$run['action_capability_key']!=='images.generate'||$run['source_kind']!=='image_generation')throw new RuntimeException('Image execution lease is unavailable.',409);
    $row=vp3_image_row_v1($pdo,$user,$run['source_key']);$bound=vp3_image_run_v1($pdo,$user,$row);if((int)$bound['id']!==(int)$run['id']||$run['action_key']!==$row['generation_id'])throw new RuntimeException('Image action binding changed.',409);$reservation=0;$createdFiles=[];$committed=false;$sent=false;
    $edit=$row['user_message_id']===null&&!vp3_image_workspace_row_v1($row);$sourceImage=null;$referenceImages=[];$marketing=false;$icon=false;$canvasApp=false;$callImage=false;$reference=false;$count=1;$confirmedImages=0;
    $ticket=[];$reportedUsage=[];$usageSettled=false;$startedAt=null;$target=[];$funding='';
    $settleUsage=static function(string $status,bool $confirmedNoCharge=false)use($pdo,$row,&$user,&$target,&$funding,&$ticket,&$reservation,&$reportedUsage,&$usageSettled,&$startedAt,&$confirmedImages):void{
        if($usageSettled)return;
        if(!empty($ticket['metered'])){
            $options=$confirmedImages>0?['units'=>$confirmedImages,'unit'=>'image']:[];
            if($confirmedNoCharge)$options['confirmed_no_charge']=true;
            if($startedAt!==null)$options['latency_ms']=(int)round((microtime(true)-$startedAt)*1000);
            $settled=vp3_ai_service_usage_finish_v1($pdo,$ticket,$reportedUsage,$status,$options);
            if($status!=='aborted'&&(int)($settled['id']??0)!==(int)$ticket['id'])throw new RuntimeException('service_usage_unavailable');
        }elseif($reportedUsage!==[]&&$funding==='system'){
            subscription_ai_commit_usage($reservation,$user,'image_generation',$target['provider'],$target['model'],$reportedUsage,'image:'.$row['generation_id']);
            $reservation=0;
        }
        $usageSettled=true;
        if($reportedUsage!==[]){
            $pdo->prepare('UPDATE agent_image_generations_v1 SET usage_json=? WHERE generation_id=? AND owner_user_id=?')->execute([json_encode($reportedUsage,JSON_THROW_ON_ERROR),$row['generation_id'],(int)$user['id']]);
        }
    };
    try{
        $user=vp3_image_authority_v1($pdo,$user,$row);if(!subscription_has_entitlement($user,'main_ai.access'))throw new RuntimeException('subscription_required');
        $config=json_decode($row['config_json'],true,16,JSON_THROW_ON_ERROR);
        $specialist=vp3_image_specialist_v1($config);
        $specialistRuntime=$specialist!==null?Vp3SpecialistRuntimeV1::begin($pdo,$user,$specialist,(($config['mode']??'')==='participant_creative'||isset($config['concept']['grant'])),$config['_specialist_management']??null,true):null;
        $callImage=($config['mode']??null)==='call_image';
        if($callImage){require_once __DIR__.'/call-images-v1.php';vp3_call_image_job_source_v1($pdo,$user,$row,$config);$edit=false;}
        $providerConfig=$config;
        if($specialistRuntime!==null)$providerConfig['prompt'].=$specialistRuntime->instructions();
        $count=vp3_image_count_v1($config);$maxOutput=16000*$count;
        if(!table_exists('agent_image_generation_assets_v1'))vp3_image_schema_v1($pdo);
        $ownerProfileReference=($config['mode']??null)==='profile_owner_reference';
        $canvasReference=($config['mode']??null)==='canvas_app'&&isset($config['reference']);
        $callReference=$callImage&&isset($config['reference']);
        $creative=($config['mode']??null)==='participant_creative';
        $tryOn=($config['mode']??null)==='try_on';
        $concept=($config['mode']??null)==='initiative_concept';
        if($concept){
            require_once __DIR__.'/agent-image-concept-actions.php';
            vp3_image_concept_current($pdo,$user,(int)$row['agent_id'],(int)$row['conversation_id'],$config['concept'],true);
            $edit=false;
        }
        $portraitConcept=($concept||$creative)&&!empty($config['references']);
        if($portraitConcept)$providerConfig['prompt'].=' Reference 1 is the main user. Preserve their likeness.'.(count($config['references'])===2?' Include the exact product in reference 2 naturally.':'');
        $multipleReferences=$portraitConcept||$tryOn||($config['mode']??null)==='chat_references';
        $reference=($config['mode']??null)==='chat_reference'||$multipleReferences||$ownerProfileReference||$canvasReference||$callReference||$creative;
        if($reference)$edit=true;
        $icon=($config['mode']??null)==='canvas_icon';
        if($icon){
            require_once __DIR__.'/coding-canvas-icon-v1.php';
            vp3_coding_canvas_icon_job_source_v1($pdo,$user,$row,$config);
            $edit=false;
        }
        $canvasApp=($config['mode']??null)==='canvas_app';
        if($canvasApp){
            require_once __DIR__.'/coding-canvas-images-v1.php';
            vp3_coding_canvas_image_job_source_v1($pdo,$user,$row,$config);
            $edit=$canvasReference;
        }
        $route=vp3_image_route_v1($pdo,$user,$config);$target=$route['target'];$funding=$route['funding'];$policy=$route['policy'];
        if($edit){
            $marketing=in_array($config['mode']??null,['marketing_scene','marketing_reference'],true);
            if($portraitConcept){
                require_once __DIR__.'/agent-image-concept-actions.php';
                $resolveSource='vp3_image_concept_reference_images';
            }elseif($tryOn){
                require_once __DIR__.'/agent-try-on-v1.php';
                $resolveSource='vp3_try_on_job_sources';
            }elseif($creative){
                require_once __DIR__.'/participant-creative-images-v1.php';
                $resolveSource='vp3_participant_creative_job_source';
            }elseif($callReference){
                $resolveSource='vp3_call_image_reference_job_source_v1';
            }elseif($ownerProfileReference){
                require_once __DIR__.'/profile-image-owner-generation-v1.php';
                $resolveSource='vp3_profile_owner_image_job_source_v1';
            }elseif($canvasReference){
                require_once __DIR__.'/coding-canvas-images-v1.php';
                $resolveSource='vp3_coding_canvas_image_reference_job_source_v1';
            }elseif($reference){
                require_once __DIR__.'/agent-image-reference-v1.php';
                $resolveSource=$multipleReferences?'vp3_image_references_job_sources_v1':'vp3_image_reference_job_source_v1';
            }elseif($marketing){
                require_once __DIR__.'/initiative-marketing-creative-v1.php';
                $resolveSource='initiative_marketing_creative_job_source_v1';
            }else{
                require_once __DIR__.'/initiative-work-screen-v1.php';
                $resolveSource='initiative_work_screen_job_source_v1';
            }
            $resolveSource($pdo,$user,$row,$config);
        }
        $inputTokens=max(1,(int)ceil(mb_strlen($providerConfig['prompt'])/3.5))+($edit&&($config['mode']??'')!=='marketing_scene'?4096*($multipleReferences?count($config['references']):1):0);
        try{
            $ticket=vp3_ai_service_usage_begin_v1($pdo,$user,'image_generation',$target['provider'],$target['model'],$funding,$inputTokens,$maxOutput,[
                'agent_id'=>(int)$row['agent_id'],'conversation_id'=>(int)$row['conversation_id'],'run_id'=>(int)$row['run_id'],
                'phone_canvas_generation'=>$canvasApp?$row['generation_id']:null,
                'stage'=>$edit&&($config['mode']??'')!=='marketing_scene'?'edit':'generate','attempt_key'=>'image:'.$row['generation_id'],
                'job_tokens'=>$policy['job_tokens'],'daily_tokens'=>$policy['daily_tokens'],'monthly_tokens'=>$policy['monthly_tokens'],
                'billing_scope'=>'image_generation','required'=>$policy['configured']||$funding==='own_key',
            ]+($specialistRuntime?->receipt()??[]));
        }catch(RuntimeException $e){
            throw new RuntimeException(match($e->getCode()){402=>'service_budget_exceeded',403=>'service_policy_denied',409=>'provider_outcome_unconfirmed',503=>'service_usage_unavailable',default=>'quota_preflight_failed'},0,$e);
        }
        // The image endpoint has no request parameter to apply a reduced token allowance.
        if(!empty($ticket['metered'])){
            if((int)$ticket['max_output_tokens']<$maxOutput)throw new RuntimeException('service_budget_exceeded');
        }elseif($funding==='system'){
            $quota=subscription_ai_preflight($user,'image_generation',$inputTokens,$maxOutput);$reservation=(int)$quota['reservation_id'];if((int)$quota['max_output_tokens']<$maxOutput)throw new RuntimeException('subscription_required');
        }else{
            throw new RuntimeException('service_usage_unavailable');
        }
        $user=vp3_image_authority_v1($pdo,$user,$row);if(!agent_worker_cloud_active_row_v1910($pdo,$user,$claim))throw new RuntimeException('execution_cancelled');
        // Commit the dispatch marker while account funding and credentials are stable.
        $pdo->beginTransaction();
        vp3_ai_service_usage_lock_owner_v1($pdo,(int)$user['id']);
        if(!empty($ticket['phone_origin'])){
            $bound=$ticket['phone_control'];
            $d=vp3_phone_row_v1($pdo,(int)$user['id'],$bound['keys'][1]);
            $current=vp3_phone_dashboard_control_v1($pdo,$d);
            if($current['revision']!==$bound['revision']||$current['account_revision']!==$bound['account_revision']
                ||(int)$d['generation']!==(int)$bound['keys'][5])throw new RuntimeException('service_policy_denied');
        }
        if($specialistRuntime!==null)$specialistRuntime->assertCurrent();
        if($edit){
            vp3_image_run_v1($pdo,$user,$row,true);
            if(!$ownerProfileReference)vp3_image_lock_conversation_v1($pdo,(int)$user['id'],(int)$row['conversation_id'],(int)$row['agent_id']);
            if($multipleReferences)$referenceImages=$resolveSource($pdo,$user,$row,$config,true,true);
            else $sourceImage=$resolveSource($pdo,$user,$row,$config,true,true);
        }
        if($concept)vp3_image_concept_current($pdo,$user,(int)$row['agent_id'],(int)$row['conversation_id'],$config['concept'],true);
        if($icon)vp3_coding_canvas_icon_job_source_v1($pdo,$user,$row,$config);
        if($canvasApp)vp3_coding_canvas_image_job_source_v1($pdo,$user,$row,$config);
        if($callImage)vp3_call_image_job_source_v1($pdo,$user,$row,$config);
        if(!agent_worker_cloud_active_row_v1910($pdo,$user,$claim,true))throw new RuntimeException('execution_cancelled');
        $route=vp3_image_route_v1($pdo,$user,$config);
        if (defined('VP3_PHONE_AGENT_NATIVE_V1')) vp3_phone_agent_native_execution_current_v1($pdo);
        if($concept&&isset($config['concept']['grant'])&&empty($config['references'])){
            $pdo->prepare("UPDATE agent_workflow_actions SET max_attempts=attempt_count
                WHERE run_id=? AND owner_user_id=? AND capability_key='images.generate' AND status='executing'")
                ->execute([(int)$row['run_id'],(int)$user['id']]);
        }
        $q=$pdo->prepare("UPDATE agent_image_generations_v1 SET provider_started_at=? WHERE generation_id=? AND owner_user_id=? AND provider_started_at=''");$q->execute([gmdate('Y-m-d H:i:s'),$row['generation_id'],(int)$user['id']]);if($q->rowCount()!==1)throw new RuntimeException('provider_outcome_unconfirmed');
        $pdo->commit();
        $startedAt=microtime(true);
        if($specialistRuntime!==null)$specialistRuntime->assertCurrent();
        if($tryOn&&(isset($config['ad_delivery'])||isset($config['sample_ppr'])))$resolveSource($pdo,$user,$row,$config);
        $sent=true;
        $output=vp3_image_provider_v1($providerConfig,$user,$transport,vp3_image_take_source_v1($sourceImage),$route['api_key'],static function(array $usage)use(&$reportedUsage):void{$reportedUsage=$usage;},vp3_image_take_styles_v1($referenceImages));
        $confirmedImages=count($output['images']);
        // Record actual paid usage even if the owner cancels while the provider runs.
        $settleUsage('completed');
        if($specialistRuntime!==null)$specialistRuntime->assertCurrent();
        $user=vp3_image_authority_v1($pdo,$user,$row);if(!agent_worker_cloud_active_row_v1910($pdo,$user,$claim))throw new RuntimeException('execution_cancelled');
        if($canvasApp)vp3_coding_canvas_image_job_source_v1($pdo,$user,$row,$config);
        if($callImage)vp3_call_image_job_source_v1($pdo,$user,$row,$config);
        if($edit)$resolveSource($pdo,$user,$row,$config);
        $root=media_studio_ensure_user_root((int)$user['id']);$base=realpath(media_studio_private_root());if(!$base||realpath($root)!==$base.DIRECTORY_SEPARATOR.(int)$user['id'])throw new RuntimeException('image_storage_unavailable');
        foreach($output['images'] as $index=>$image){
            $file=$root.'/generated-'.$row['generation_id'].($count>1?'-'.($index+1):'').'.png';
            $handle=@fopen($file,'x+b');if(!$handle)throw new RuntimeException('image_storage_unavailable');$createdFiles[]=$file;
            try{if(fwrite($handle,$image['bytes'])!==strlen($image['bytes']))throw new RuntimeException('image_storage_unavailable');}finally{fclose($handle);}@chmod($file,0600);
        }
        $pdo->beginTransaction();
        if($specialistRuntime!==null)$specialistRuntime->assertCurrent();
        if($concept||$marketing||$icon||$canvasApp||$reference||$callImage)vp3_image_lock_owner_v1($pdo,(int)$user['id']);
        vp3_image_run_v1($pdo,$user,$row,true);$user=vp3_image_authority_v1($pdo,$user,$row);if(!agent_worker_cloud_active_row_v1910($pdo,$user,$claim,$edit||$icon||$canvasApp))throw new RuntimeException('execution_cancelled');
        if($concept)vp3_image_concept_current($pdo,$user,(int)$row['agent_id'],(int)$row['conversation_id'],$config['concept'],true);
        if($icon)vp3_coding_canvas_icon_job_source_v1($pdo,$user,$row,$config);
        if($canvasApp)vp3_coding_canvas_image_job_source_v1($pdo,$user,$row,$config);
        if($callImage)vp3_call_image_job_source_v1($pdo,$user,$row,$config);
        if($edit){
            if(!$ownerProfileReference)vp3_image_lock_conversation_v1($pdo,(int)$user['id'],(int)$row['conversation_id'],(int)$row['agent_id']);
            $resolveSource($pdo,$user,$row,$config,true);
        }
        $assets=[];
        foreach($output['images'] as $index=>$image){
            $meta=['generation_id'=>$row['generation_id'],'model'=>$target['model'],'provider'=>$target['provider'],'funding'=>$funding,'prompt'=>$config['prompt'],'size'=>$config['size'],'quality'=>$config['quality'],'background'=>$config['background'],'sha256'=>$image['sha256'],'width'=>$image['width'],'height'=>$image['height'],'usage'=>$output['usage'],
                'usage_scope'=>'generation','generation_count'=>$count,'generation_index'=>$index+1];
            if($edit)$meta['edit_mode']=$config['mode'];
            if($icon)$meta['canvas_id']=$config['canvas_icon']['id'];
            if($canvasApp)$meta['canvas_id']=$config['canvas_app']['id'];
            if($marketing)$meta['marketing_variant_id']=$config['marketing']['id'];
            if($tryOn||$portraitConcept)$meta['reference_asset_ids']=array_values(array_column(array_filter($config['references'],static fn($r)=>$r['kind']==='media'),'id'));
            elseif($multipleReferences)$meta['reference_asset_ids']=array_column($config['references'],'asset_id');
            elseif($reference&&!$creative)$meta['reference_asset_id']=$config['reference']['asset_id'];
            $relative='private/user-media/'.(int)$user['id'].'/'.basename($createdFiles[$index]);
            $title=$count>1?mb_substr($config['title'],0,175).' · '.($index+1).' of '.$count:$config['title'];
            $pdo->prepare("INSERT INTO user_media_assets(user_id,media_type,title,mime_type,file_path,file_size,duration_seconds,source,metadata_json,created_at,updated_at) VALUES(?,'photo',?,'image/png',?,?,0,'openai_image',?,UTC_TIMESTAMP(),UTC_TIMESTAMP())")->execute([(int)$user['id'],$title,$relative,strlen($image['bytes']),json_encode($meta,JSON_THROW_ON_ERROR)]);
            $asset=(int)$pdo->lastInsertId();$assets[]=$asset;
            if($canvasApp){
                $saved=$pdo->prepare('UPDATE vp3_coding_canvas_image_requests_v1 SET output_asset_id=?,output_hash=?
                    WHERE request_key=? AND owner_user_id=? AND generation_id=? AND output_asset_id IS NULL');
                $saved->execute([$asset,$image['sha256'],$config['canvas_app']['request_key'],(int)$user['id'],$row['generation_id']]);
                if($saved->rowCount()!==1)throw new RuntimeException('canvas_app_source_changed');
            }
            $pdo->prepare('INSERT INTO agent_image_generation_assets_v1(generation_id,owner_user_id,sequence_no,asset_id) VALUES(?,?,?,?)')->execute([$row['generation_id'],(int)$user['id'],$index+1,$asset]);
        }
        $pdo->prepare('UPDATE agent_image_generations_v1 SET asset_id=?,error_code=\'\' WHERE generation_id=? AND owner_user_id=?')->execute([$assets[0],$row['generation_id'],(int)$user['id']]);
        if($tryOn){
            if(isset($config['sample_ppr']))vp3_sample_ads_card($pdo,$row,['winner'=>$config['sample_ppr'],'ad_scope'=>$config['ad_scope']??[],'sample_ppr'=>true,'sample_personal'=>$config['sample_personal'],'hits'=>$config['sample_hits']],false,$assets[0]);
            elseif(isset($config['ad_delivery']))vp3_sample_ads_deliver($pdo,$row,$config['ad_delivery'],$assets[0]);
            else vp3_try_on_deliver($pdo,$row,$assets[0]);
        }
        if($concept){
            $context=['canvas_media'=>['asset_ids'=>$assets,'generation_ids'=>[]],'image_concept_message_id'=>$config['concept']['message']];
            $pdo->prepare("INSERT INTO chat_messages(conversation_id,user_id,role,message,context_json,created_at) VALUES(?,NULL,'assistant',?,?,UTC_TIMESTAMP())")
                ->execute([(int)$row['conversation_id'],$config['title'],json_encode($context,JSON_THROW_ON_ERROR)]);
            $pdo->prepare('UPDATE chat_conversations SET updated_at=UTC_TIMESTAMP() WHERE id=? AND user_id=?')->execute([$row['conversation_id'],$row['owner_user_id']]);
        }
        if(!$creative&&!$tryOn&&$row['conversation_id']>0&&!isset($config['sample_ppr'])&&!isset($config['ad_delivery'])){
            require_once __DIR__.'/owner-alert-events-v3.php';
            vp3_owner_alert_event_v3($pdo,(int)$row['owner_user_id'],'image_ready',$row['generation_id']);
        }
        if($creative)vp3_participant_creative_deliver($pdo,$row,$config,$assets[0]);
        $receipt=agent_worker_cloud_result_v1910($pdo,$user,$claim,true,$count===1?'Requested image saved in the private media library.':'Requested images saved in the private media library.',
            ['asset_id'=>$assets[0],'image_asset_ids'=>$assets,'image_count'=>$count,'generation_id'=>$row['generation_id'],'effect_state'=>'image_saved']
                +($specialistRuntime!==null?['specialist_receipt'=>$specialistRuntime->receipt()]:[]),'',false);$pdo->commit();$committed=true;
        if($tryOn&&isset($config['test_ad'])){
            // The shopper's image is committed. Reopening its result can recover a deferred test placement.
            try{vp3_sample_ads_follow($pdo,$user,vp3_image_row_v1($pdo,$user,$row['generation_id']));}
            catch(Throwable $e){error_log('VP3 sample ad deferred for '.$row['generation_id'].' ('.get_class($e).')');}
        }
        if($callImage){try{vp3_call_image_reconcile_v1($pdo,$user,$row);}catch(Throwable){/* Status polling recovers the committed outcome without regenerating. */}}
        if($icon)return ['ok'=>true,'reason'=>'completed','receipt'=>$receipt];
        if($marketing){
            try{
                require_once __DIR__.'/initiative-product-launch-v1.php';
                initiative_product_launch_wake_v1($pdo,(int)$user['id'],(int)$config['marketing']['product_id'],$config['marketing']['id']);
            }catch(Throwable $ignored){} // The persisted launch remains eligible for the regular sweep.
        }
        $priorScope=$GLOBALS['VP3_AGENT_MEMORY_SCOPE_V410']??null;
        try{
            if(function_exists('vp3_agent_memory_scope_set_current_v410'))vp3_agent_memory_scope_set_current_v410((int)$user['id'],(int)$row['agent_id']);
            foreach($assets as $asset){
                if(function_exists('vp3_cognitive_media_event_v2390'))vp3_cognitive_media_event_v2390($pdo,(int)$user['id'],$asset,'photo','openai_image');
                if(function_exists('agent_brain_store_memory')&&personal_capability_has_v242('agent_brain.access',$user))agent_brain_store_memory($user,'file','Media asset #'.$asset,'Saved generated image "'.$config['title'].'" in the private media library.',0,.95,['asset_id'=>$asset,'media_type'=>'photo','source'=>'openai_image']);
            }
        }catch(Throwable $ignored){}finally{if($priorScope===null)unset($GLOBALS['VP3_AGENT_MEMORY_SCOPE_V410']);else $GLOBALS['VP3_AGENT_MEMORY_SCOPE_V410']=$priorScope;}
        return ['ok'=>true,'reason'=>'completed','receipt'=>$receipt];
    }catch(Throwable $e){
        if($pdo->inTransaction())$pdo->rollBack();
        if($e instanceof Vp3SpecialistUnavailableV1)$e=new RuntimeException('specialist_unavailable',403,$e);
        $code=in_array($e->getMessage(),[
            'provider_access_denied','provider_rate_limited','provider_request_rejected','provider_outcome_unconfirmed',
            'provider_image_unconfirmed','provider_usage_unconfirmed','image_too_large','image_storage_unavailable',
            'subscription_required','provider_unavailable','provider_route_changed','service_policy_denied','service_budget_exceeded',
            'service_usage_unavailable','quota_preflight_failed','execution_cancelled','image_concept_changed','image_concept_cloud_unavailable','call_image_permission_changed','participant_image_permission_changed','specialist_unavailable','image_source_changed','image_reference_changed','marketing_source_changed','canvas_icon_source_changed','canvas_app_source_changed',
        ],true)?$e->getMessage():($sent?'provider_outcome_unconfirmed':'quota_preflight_failed');
        if(!empty($concept)&&$e instanceof RuntimeException&&$e->getCode()===409&&!$sent
            &&$code==='quota_preflight_failed')$code='image_concept_changed';
        if($edit&&$e instanceof DomainException)$code=$e->getCode()===503?'provider_unavailable':($marketing?'marketing_source_changed':($reference?'image_reference_changed':'image_source_changed'));
        $providerRejected=in_array($code,['provider_access_denied','provider_rate_limited','provider_request_rejected'],true);
        $knownFailure=$providerRejected||in_array($code,['image_source_changed','image_reference_changed','marketing_source_changed','canvas_icon_source_changed','canvas_app_source_changed','call_image_permission_changed','participant_image_permission_changed'],true);
        try{$settleUsage(!$sent?'aborted':($reportedUsage!==[]||$knownFailure?'failed':'unknown'),$sent&&$providerRejected&&$reportedUsage===[]);}
        catch(Throwable $ignored){$code='service_usage_unavailable';}
        $pdo->prepare('UPDATE agent_image_generations_v1 SET error_code=? WHERE generation_id=? AND owner_user_id=?')->execute([$code,$row['generation_id'],(int)$user['id']]);
        $receipt=null;if(agent_worker_cloud_active_row_v1910($pdo,$user,$claim))$receipt=agent_worker_cloud_result_v1910($pdo,$user,$claim,false,'Image result was not confirmed; no automatic provider replay.',['effect_state'=>'unconfirmed'],$code,false);
        if(isset($config['ad_delivery'])){
            try{
                require_once __DIR__.'/agent-try-on-v1.php';
                vp3_ad_brand_fallback($pdo,$user,$row,$config['ad_delivery']);
            }catch(Throwable){/* The parent result can recover the brand card. */}
        }
        if($callImage){try{vp3_call_image_reconcile_v1($pdo,$user,$row);}catch(Throwable){}}
        return ['ok'=>false,'reason'=>$code,'receipt'=>$receipt];
    }finally{if($reservation>0)subscription_ai_release_reservation($reservation);if(!$committed)foreach($createdFiles as $file)if(is_file($file))@unlink($file);}
}

/** Reconcile a stale lease for this exact image without starting provider work. */
function vp3_image_recover_expired_v1(PDO $pdo,array $user,array $row): array
{
    $user=vp3_image_authority_v1($pdo,$user,$row);
    $run=vp3_image_run_v1($pdo,$user,$row);
    agent_job_recover_expired_v1900($pdo,$user,1,(int)$run['id']);
    return vp3_image_view_v1($pdo,$user,vp3_image_row_v1($pdo,$user,$row['generation_id']));
}

function vp3_image_tick_v1(PDO $pdo,array $user,array $row,?callable $transport=null): array
{
    if (defined('VP3_PHONE_AGENT_NATIVE_V1')) vp3_phone_agent_native_execution_current_v1($pdo);
    $user=vp3_image_authority_v1($pdo,$user,$row);$run=vp3_image_run_v1($pdo,$user,$row);agent_job_recover_expired_v1900($pdo,$user,1,(int)$run['id']);
    $claim=agent_job_claim_run_v1900($pdo,$user,(int)$row['run_id'],'cloud',agent_worker_cloud_worker_id_v1910((int)$user['id']),300);if($claim)vp3_image_execute_v1($pdo,$user,$claim,$transport);
    return vp3_image_view_v1($pdo,$user,vp3_image_row_v1($pdo,$user,$row['generation_id']));
}

function vp3_cloud_media_read_v1(PDO $pdo,array $user,array $principal,array $plan,array $context): array
{
    try{
    $user=vp3_image_scope_v1($pdo,$user,$principal,$context);if(!media_studio_schema_ready())return ['handled'=>true,'answer'=>'The private media library needs its database upgrade.','tool_receipt'=>vp3_tool_receipt_v1('media.assets.read','search','blocked','upgrade_required')];
    $where='user_id=?';$params=[(int)$user['id']];if($plan['media_type']!==''){$where.=' AND media_type=?';$params[]=$plan['media_type'];}
    if(($plan['view']??'all')==='generated')$where.=" AND source='openai_image'";
    elseif(($plan['view']??'all')==='uploaded')$where.=" AND COALESCE(source,'')<>'openai_image'";
    $fields = ['title'=>'title'];
    $json = "CASE WHEN JSON_VALID(metadata_json) THEN metadata_json ELSE '{}' END";
    foreach (['caption'=>'caption','tags'=>'tags','generation prompt'=>'prompt','original filename'=>'original_name'] as $label=>$key) {
        $fields[$label] = "JSON_EXTRACT(($json), '$.$key')";
    }
    $query = mb_strtolower($plan['query']);
    if ($query !== '') {
        $pattern = '%'.str_replace(['!','%','_'],['!!','!%','!_'],$query).'%';
        $clauses = array_fill(0,count($fields),$pattern);
        $matches = array_map(static fn(string $field): string => "LOWER($field) LIKE ? ESCAPE '!'", $fields);
        if (table_exists('agent_commerce_products_v800')) {
            $matches[] = "EXISTS (SELECT 1 FROM agent_commerce_products_v800 p
                WHERE p.owner_user_id=user_media_assets.user_id
                AND CAST(JSON_EXTRACT(CASE WHEN JSON_VALID(p.metadata_json) THEN p.metadata_json ELSE '{}' END,'$.source_asset_id') AS CHAR)
                    IN (CAST(user_media_assets.id AS CHAR),JSON_QUOTE(CAST(user_media_assets.id AS CHAR)))
                AND LOWER(p.title) LIKE ? ESCAPE '!')";
            $clauses[] = $pattern;
        }
        $where .= ' AND ('.implode(' OR ',$matches).')';
        $params = [...$params,...$clauses];
    }
    $q=$pdo->prepare('SELECT id,title,media_type,source,metadata_json FROM user_media_assets WHERE '.$where.' ORDER BY created_at DESC,id DESC LIMIT 13');$q->execute($params);$rows=$q->fetchAll(PDO::FETCH_ASSOC);$more=count($rows)>12;$rows=array_slice($rows,0,12);vp3_image_scope_v1($pdo,$user,$principal,$context);
    $lines = array_map(static function(array $row) use ($query): string {
        $provenance = match($row['source']) {
            'openai_image'=>'AI-generated',
            'upload'=>'uploaded',
            default=>'saved media',
        };
        $reason = '';
        if ($query !== '') {
            $meta = json_decode((string)$row['metadata_json'],true);
            $reason = 'linked product title';
            $values = ['title'=>$row['title'],'caption'=>$meta['caption']??null,'tags'=>$meta['tags']??null,
                'generation prompt'=>$meta['prompt']??null,'original filename'=>$meta['original_name']??null];
            foreach ($values as $label=>$value) {
                $value = is_array($value) ? json_encode($value,JSON_UNESCAPED_UNICODE) : $value;
                if (is_string($value) && str_contains(mb_strtolower($value),$query)) {
                    $reason = $label;
                    break;
                }
            }
            $reason = ' · matched '.$reason;
        }
        return '#'.$row['id'].' '.mb_substr($row['title'],0,190).' · '.$row['media_type'].' · '.$provenance.$reason;
    },$rows);
    return ['handled'=>true,'answer'=>$rows?"Your private media library results (saved metadata):\n".implode("\n",$lines).($more?"\nMore results exist; narrow the search.":''):'The private media search completed with no matching saved assets.','actions'=>[],'sources'=>[['source'=>'cloud:private-media','title'=>'Your private media library']],'canvas_media'=>['asset_ids'=>array_map(static fn($r)=>(int)$r['id'],$rows),'generation_ids'=>[]],'tool_receipt'=>vp3_tool_receipt_v1('media.assets.read','search',$rows?'read_complete':'no_matches','',0,count($rows))];
    }catch(Throwable $e){$denied=$e->getCode()===403;return ['handled'=>true,'answer'=>$denied?'This conversation no longer permits the private media read.':'The private media search could not be verified. This is not an empty library result.','actions'=>[],'sources'=>[],'tool_receipt'=>vp3_tool_receipt_v1('media.assets.read','search',$denied?'blocked':'failed',$denied?'permission_denied':'execution_failed')];}
}
