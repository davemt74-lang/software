<?php
declare(strict_types=1);

require_once __DIR__.'/coding-canvas-jobs-v1.php';
require_once __DIR__.'/coding-canvas-images-schema-v1.php';
require_once __DIR__.'/agent-image-generation-v1.php';
require_once __DIR__.'/agent-image-reference-v1.php';
require_once __DIR__.'/coding-canvas-image-references-v1.php';
require_once __DIR__.'/coding-canvas-image-reuse-v1.php';
require_once __DIR__.'/coding-canvas-image-selections-v1.php';

const VP3_CODING_CANVAS_IMAGES_V1='canvas-images-v1-20261128';
const VP3_CODING_CANVAS_IMAGES_LIMIT_V1=20;
const VP3_CODING_CANVAS_IMAGES_TRIGGERS_V1=['startup','event','timer'];

function vp3_coding_canvas_images_triggers_v1(mixed $value): array
{
    if(!is_array($value)||!array_is_list($value)||count($value)>3||count(array_unique($value,SORT_REGULAR))!==count($value)
        ||array_filter($value,static fn($trigger):bool=>!is_string($trigger)||!in_array($trigger,VP3_CODING_CANVAS_IMAGES_TRIGGERS_V1,true))){
        throw new InvalidArgumentException('Choose app opening, app events or timers for automatic images.',422);
    }
    return array_values(array_intersect(VP3_CODING_CANVAS_IMAGES_TRIGGERS_V1,$value));
}

function vp3_coding_canvas_images_context_v1(PDO $pdo,array $user,int $agent,int $chat,string $id,int $revision,bool $manage=false): array
{
    $live=vp3_coding_canvas_scope_v1($pdo,$user,$agent,$chat);
    $agentRow=vp3_coding_canvas_authority_v1($pdo,$live,$agent,$manage);
    $view=vp3_coding_canvas_read_v1($pdo,$live,$agent,vp3_coding_canvas_id_v1($id),$revision);
    $origin=(int)$view['canvas']['conversation_id'];
    if($origin<1||!vp3_agent_chat_conversation_v380($pdo,$origin,(int)$live['id'],$agentRow))throw new RuntimeException('The Canvas Chat is unavailable.',404);
    return ['user'=>$live,'canvas'=>$view['canvas'],'version'=>$view['revision'],'origin'=>$origin,'chat'=>$chat];
}

function vp3_coding_canvas_images_permission_row_v1(PDO $pdo,array $canvas,bool $lock=false): ?array
{
    $q=$pdo->prepare('SELECT p.*,c.owner_user_id AS actual_owner_user_id,c.agent_id AS actual_agent_id,c.conversation_id AS actual_conversation_id
        FROM vp3_coding_canvas_image_permissions_v1 p JOIN vp3_coding_canvases_v1 c ON c.id=p.canvas_id WHERE p.canvas_id=?'
        .($lock&&$pdo->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql'?' FOR UPDATE':''));$q->execute([$canvas['id']]);$row=$q->fetch(PDO::FETCH_ASSOC)?:null;
    if($row)foreach(['owner_user_id','agent_id','conversation_id'] as $field){
        if((int)$row[$field]!==(int)$row['actual_'.$field]||(array_key_exists($field,$canvas)&&(int)$row[$field]!==(int)$canvas[$field]))throw new RuntimeException('Canvas image permission scope changed.',409);
    }
    return $row;
}

function vp3_coding_canvas_images_settings_v1(PDO $pdo,array $canvas,array $version): array
{
    if(!vp3_coding_canvas_images_ready_v1($pdo))return ['available'=>false,'enabled'=>false,'phone_enabled'=>false,'edit_enabled'=>false,
        'daily_limit'=>5,'automatic_triggers'=>[],'timer_interval_seconds'=>900,
        'revision_token'=>null,'grant_generation'=>0,'message'=>'Run Database Upgrade to enable Canvas image generation.'];
    $row=vp3_coding_canvas_images_permission_row_v1($pdo,$canvas);
    $matches=$row&&(int)$row['revision']===(int)$version['id']&&hash_equals($row['source_hash'],(string)$version['source_hash'])
        &&(int)($canvas['active_revision']??0)===(int)$version['id']&&!empty($version['test_passed']);
    return ['available'=>true,'enabled'=>$matches&&!empty($row['enabled']),'phone_enabled'=>!empty($row['phone_enabled']),
        'edit_enabled'=>$matches&&!empty($row['enabled'])&&!empty($row['edit_enabled']),
        'daily_limit'=>(int)($row['daily_limit']??5),'grant_generation'=>(int)($row['grant_generation']??0),
        'automatic_triggers'=>$matches?vp3_coding_canvas_images_triggers_v1(json_decode($row['automatic_triggers_json']??'[]',true,8,JSON_THROW_ON_ERROR)):[],
        'timer_interval_seconds'=>(int)($row['timer_interval_seconds']??900),
        'revision_token'=>hash('sha256',json_encode(['canvas-images-v1',$canvas['id'],(int)($row['settings_version']??0)],JSON_THROW_ON_ERROR)),
        'message'=>!empty($row['enabled'])&&!$matches?'Enable image generation for this saved app version.':''];
}

function vp3_coding_canvas_images_settings_save_v1(PDO $pdo,array $user,int $agent,int $chat,string $id,int $revision,
    string $expected,array $settings): array
{
    if(defined('VP3_PHONE_AGENT_NATIVE_V1'))throw new RuntimeException('Open the owner Canvas editor to change image permissions.',403);
    if(array_diff(array_keys($settings),['enabled','phone_enabled','edit_enabled','daily_limit','automatic_triggers','timer_interval_seconds'])||!is_bool($settings['enabled']??null)
        ||!is_bool($settings['phone_enabled']??null)||!is_int($settings['daily_limit']??null)
        ||$settings['daily_limit']<1||$settings['daily_limit']>VP3_CODING_CANVAS_IMAGES_LIMIT_V1||!preg_match('/\A[a-f0-9]{64}\z/D',$expected)){
        throw new InvalidArgumentException('Choose image permissions and a limit from 1 to 20 requests per 24 hours.',422);
    }
    if(array_key_exists('edit_enabled',$settings)&&!is_bool($settings['edit_enabled']))throw new InvalidArgumentException('Choose whether this app may edit approved images.',422);
    if(array_key_exists('automatic_triggers',$settings))$settings['automatic_triggers']=vp3_coding_canvas_images_triggers_v1($settings['automatic_triggers']);
    if(array_key_exists('timer_interval_seconds',$settings)&&(!is_int($settings['timer_interval_seconds'])
        ||$settings['timer_interval_seconds']<60||$settings['timer_interval_seconds']>86400||$settings['timer_interval_seconds']%60!==0)){
        throw new InvalidArgumentException('Choose a timer interval from 1 to 1440 whole minutes.',422);
    }
    if(!vp3_coding_canvas_images_ready_v1($pdo))throw new RuntimeException('Run Database Upgrade for Canvas image permissions.',503);
    return vp3_coding_canvas_atomic_v1($pdo,(int)$user['id'],static function()use($pdo,$user,$agent,$chat,$id,$revision,$expected,$settings):array{
        $ctx=vp3_coding_canvas_images_context_v1($pdo,$user,$agent,$chat,$id,$revision,true);$canvas=$ctx['canvas'];$version=$ctx['version'];
        $old=vp3_coding_canvas_images_permission_row_v1($pdo,$canvas,true);$current=vp3_coding_canvas_images_settings_v1($pdo,$canvas,$version);
        if(!hash_equals($current['revision_token'],$expected))throw new RuntimeException('Canvas image permissions changed. Reopen the app.',409);
        if($settings['enabled']&&((int)($canvas['active_revision']??0)!==$revision||empty($version['test_passed'])))throw new RuntimeException('Apply the tested app version before enabling image generation.',409);
        // Old clients may edit the common limit without silently widening or discarding an existing grant.
        $settings['automatic_triggers']=$settings['enabled']?($settings['automatic_triggers']??$current['automatic_triggers']):[];
        $settings['edit_enabled']=$settings['enabled']?($settings['edit_enabled']??$current['edit_enabled']):false;
        $settings['timer_interval_seconds']??=$current['timer_interval_seconds'];
        $authorityChanged=!$old||(bool)$old['enabled']!==$settings['enabled']||(bool)$old['phone_enabled']!==$settings['phone_enabled']
            ||$current['edit_enabled']!==$settings['edit_enabled']
            ||$current['automatic_triggers']!==$settings['automatic_triggers']||$current['timer_interval_seconds']!==$settings['timer_interval_seconds']
            ||(int)$old['revision']!==$revision||!hash_equals($old['source_hash'],$version['source_hash']);
        if(!$authorityChanged&&(int)$old['daily_limit']===$settings['daily_limit'])return $current;
        $values=[(int)($old['settings_version']??0)+1,(int)($old['grant_generation']??0)+(int)$authorityChanged,
            (int)$settings['enabled'],(int)$settings['phone_enabled'],(int)$settings['edit_enabled'],$settings['daily_limit'],
            json_encode($settings['automatic_triggers'],JSON_THROW_ON_ERROR),$settings['timer_interval_seconds'],$revision,$version['source_hash'],gmdate('Y-m-d H:i:s')];
        if($old){$q=$pdo->prepare('UPDATE vp3_coding_canvas_image_permissions_v1 SET settings_version=?,grant_generation=?,enabled=?,phone_enabled=?,edit_enabled=?,daily_limit=?,automatic_triggers_json=?,timer_interval_seconds=?,revision=?,source_hash=?,updated_at=? WHERE canvas_id=?');$q->execute([...$values,$canvas['id']]);}
        else{$q=$pdo->prepare('INSERT INTO vp3_coding_canvas_image_permissions_v1(canvas_id,owner_user_id,agent_id,conversation_id,settings_version,grant_generation,enabled,phone_enabled,edit_enabled,daily_limit,automatic_triggers_json,timer_interval_seconds,revision,source_hash,updated_at) VALUES(?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)');$q->execute([$canvas['id'],(int)$user['id'],$agent,$ctx['origin'],...$values]);}
        return vp3_coding_canvas_images_settings_v1($pdo,$canvas,$version);
    });
}

function vp3_coding_canvas_images_need_v1(PDO $pdo,array $ctx,?string $expected=null,bool $checkCurrentPhone=true): array
{
    $settings=vp3_coding_canvas_images_settings_v1($pdo,$ctx['canvas'],$ctx['version']);
    if(!$settings['available'])throw new RuntimeException('Canvas image generation needs Database Upgrade.',503);
    if(!$settings['enabled'])throw new RuntimeException('The owner has not enabled image generation for this app version.',403);
    if($expected!==null&&!hash_equals($settings['revision_token'],$expected))throw new RuntimeException('Canvas image permissions changed. Reopen this app.',409);
    if($checkCurrentPhone&&defined('VP3_PHONE_AGENT_NATIVE_V1')&&!$settings['phone_enabled'])throw new RuntimeException('Image generation is not enabled for connected phones in this app.',403);
    return $settings;
}

/** Private paired-device proof, never a raw holder credential or provider key. */
function vp3_coding_canvas_images_actor_v1(PDO $pdo): ?array
{
    if(!defined('VP3_PHONE_AGENT_NATIVE_V1'))return null;
    vp3_phone_agent_native_execution_current_v1($pdo);
    $context=$GLOBALS['VP3_PHONE_AGENT_NATIVE_EXECUTION_CONTEXT_V1']['context']??null;
    if(!is_array($context)||empty($context['scope']['paired_access'])||($context['resolved']['item']['source_kind']??null)!=='canvas'){
        throw new RuntimeException('Use an owner-approved connected phone to generate app images.',403);
    }
    $original=$context['scope'];
    $scope=['paired_access'=>true,
        'user'=>['id'=>(int)$original['user']['id']],
        'device'=>array_intersect_key($original['device'],array_flip(['id','token_hash','generation'])),
        'agent'=>['id'=>(int)$original['agent']['id']],
        'enrollment'=>array_intersect_key($original['enrollment'],array_flip(['owner_user_id','device_id','grant_id','revision']))];
    return ['scope'=>$scope,'item_ref'=>$context['resolved']['item']['item_ref'],
        'source_revision'=>$context['resolved']['item']['source_revision']];
}

function vp3_coding_canvas_images_actor_current_v1(PDO $pdo,array $ctx,array $settings,?array $actor): void
{
    if($actor===null)return;
    if(!$settings['phone_enabled']||!is_array($actor['scope']??null)||empty($actor['scope']['paired_access'])
        ||(int)($actor['scope']['user']['id']??0)!==(int)$ctx['user']['id']
        ||(int)($actor['scope']['agent']['id']??-1)!==(int)$ctx['canvas']['agent_id'])throw new RuntimeException('Canvas phone image permission changed.',403);
    require_once __DIR__.'/phone-agent-workspace-v1.php';
    // Queue execution may be in another worker session. Recheck durable paired authority,
    // never replay a phone-session MAC or manufacture an owner login in that worker.
    $scope=$actor['scope'];$owner=(int)$ctx['user']['id'];$lock=$pdo->inTransaction();
    $live=vp3_phone_agent_workspace_user_v1($pdo,$owner,$lock);
    $deviceId=vp3_phone_agent_workspace_id_v1($scope['device']['id']??null);
    $device=vp3_phone_sql_v1($pdo,'SELECT * FROM vp3_phone_devices_v1 WHERE owner_user_id=? AND id=?'.($lock?vp3_phone_lock_v1($pdo):''),[$owner,$deviceId])->fetch(PDO::FETCH_ASSOC);
    $enrollment=vp3_phone_agent_workspace_enrollment_v1($pdo,$owner,$deviceId,$lock);
    if(!$device||$device['device_status']!=='approved'||(int)$device['expires_at']<=time()
        ||!hash_equals((string)($scope['device']['token_hash']??''),$device['token_hash'])||!$enrollment||(int)$enrollment['enabled']!==1
        ||!hash_equals((string)($scope['enrollment']['grant_id']??''),$enrollment['grant_id'])
        ||(int)($scope['enrollment']['revision']??0)!==(int)$enrollment['revision']
        ||(int)$enrollment['selected_agent_id']!==(int)$ctx['canvas']['agent_id']
        ||!hash_equals($enrollment['credential_hash'],$device['token_hash'])
        ||!hash_equals($enrollment['owner_fingerprint'],hash('sha256',$owner.':'.(string)($live['password_hash']??'')))
        ||!vp3_phone_agent_device_marker_v1($pdo,$enrollment))throw new RuntimeException('Canvas phone authority changed.',403);
    $item=vp3_phone_sql_v1($pdo,'SELECT * FROM vp3_phone_agent_items_v1 WHERE item_ref=? AND owner_user_id=? AND agent_id=?',
        [(string)($actor['item_ref']??''),$owner,(int)$ctx['canvas']['agent_id']])->fetch(PDO::FETCH_ASSOC);
    $source=vp3_phone_agent_workspace_source_v1($pdo,$live,(int)$ctx['canvas']['agent_id'],'canvas',$ctx['canvas']['id'],time());
    if($item&&$source)vp3_phone_dashboard_item_v1($pdo,['device'=>$device,'enrollment'=>$enrollment],$item,$source);
    $target=$source['target']??[];
    if(!$item||$item['source_kind']!=='canvas'||$item['source_id']!==$ctx['canvas']['id']||($target['canvas_id']??null)!==$ctx['canvas']['id']
        ||($target['revision']??null)!==(int)$ctx['version']['id']||!$source
        ||!hash_equals((string)($actor['source_revision']??''),$source['source_revision'])){
        throw new RuntimeException('The connected Canvas changed.',409);
    }
}

function vp3_coding_canvas_images_plan_v1(array $options): array
{
    if(array_diff(array_keys($options),['prompt','title','size','background']))throw new InvalidArgumentException('Choose a prompt, title, image size and background.',422);
    try{$plan=vp3_image_text_plan_v1($options+['quality'=>'medium','count'=>1]);}
    catch(InvalidArgumentException $error){throw new InvalidArgumentException($error->getMessage(),422,$error);}
    if($plan['title']==='')$plan['title']=mb_substr($plan['prompt'],0,120);
    return $plan;
}

/** Code chooses a stable logical key; only its hash is retained with the image binding. */
function vp3_coding_canvas_images_automatic_v1(mixed $value): array
{
    if($value instanceof stdClass)$value=(array)$value;
    if(!is_array($value)||array_diff(array_keys($value),['trigger','key'])
        ||!is_string($value['trigger']??null)||!in_array($value['trigger'],VP3_CODING_CANVAS_IMAGES_TRIGGERS_V1,true)
        ||!is_string($value['key']??null)||!preg_match('/\A[A-Za-z0-9][A-Za-z0-9._:\/-]{0,159}\z/D',$value['key'])){
        throw new InvalidArgumentException('Automatic images need an allowed trigger and a stable key of 1 to 160 letters, numbers or . _ : / -.',422);
    }
    return ['trigger'=>$value['trigger'],'key_hash'=>hash('sha256',$value['key'])];
}

function vp3_coding_canvas_images_automatic_need_v1(array $settings,?array $automatic): void
{
    if($automatic!==null&&!in_array($automatic['trigger'],$settings['automatic_triggers'],true)){
        throw new RuntimeException('The owner has not enabled this automatic image trigger for this app version.',403);
    }
}

function vp3_coding_canvas_images_request_key_v1(array $ctx,array $settings,string $request,?array $automatic=null): string
{
    if($automatic!==null)return hash('sha256',json_encode(['canvas-app-automatic-image-v1',(int)$ctx['user']['id'],
        $ctx['canvas']['id'],(int)$ctx['version']['id'],$ctx['version']['source_hash'],$automatic],JSON_THROW_ON_ERROR));
    return hash('sha256',json_encode(['canvas-app-image-v1',(int)$ctx['user']['id'],$ctx['canvas']['id'],
        (int)$ctx['version']['id'],$ctx['version']['source_hash'],$settings['grant_generation'],$request],JSON_THROW_ON_ERROR));
}

function vp3_coding_canvas_images_generation_v1(int $owner,string $requestKey): string
{
    $hash=vp3_image_workbench_key_v1($owner,$requestKey);
    return substr($hash,0,8).'-'.substr($hash,8,4).'-'.substr($hash,12,4).'-'.substr($hash,16,4).'-'.substr($hash,20,12);
}

/** Called inside canonical admission's owner lock and transaction; no second execution queue. */
function vp3_coding_canvas_images_admission_v1(PDO $pdo,array $user,int $agent,int $chat,string $id,int $revision,
    string $permission,string $request,array $plan,?array $actor,string $model,?array $automatic=null,?array $reference=null): array
{
    if(!$pdo->inTransaction())throw new RuntimeException('Image admission needs its canonical transaction.',503);
    $ctx=vp3_coding_canvas_images_context_v1($pdo,$user,$agent,$chat,$id,$revision);
    $settings=vp3_coding_canvas_images_need_v1($pdo,$ctx,$permission);
    vp3_coding_canvas_images_automatic_need_v1($settings,$automatic);
    if($reference!==null&&vp3_coding_canvas_images_reference_read_v1($pdo,$ctx,$settings,$reference['source_id'],true)['proof']!==$reference){
        throw new RuntimeException('The approved app reference image changed.',409);
    }
    $key=vp3_coding_canvas_images_request_key_v1($ctx,$settings,$request,$automatic);$hash=vp3_coding_canvas_images_plan_hash_v1($plan,$reference);
    $q=$pdo->prepare('SELECT * FROM vp3_coding_canvas_image_requests_v1 WHERE request_key=?');$q->execute([$key]);$old=$q->fetch(PDO::FETCH_ASSOC);
    if($old){
        if(!hash_equals($old['plan_hash'],$hash))throw new RuntimeException('This app image request already has a different prompt or source image.',409);
        $actor=$old['actor_json']===null?null:json_decode($old['actor_json'],true,16,JSON_THROW_ON_ERROR);
    }
    vp3_coding_canvas_images_actor_current_v1($pdo,$ctx,$settings,$actor);
    if(!$old){
        if(($automatic['trigger']??null)==='timer'){
            $q=$pdo->prepare("SELECT created_at FROM vp3_coding_canvas_image_requests_v1 WHERE owner_user_id=? AND canvas_id=? AND trigger_kind='timer' ORDER BY created_at DESC LIMIT 1");
            $q->execute([(int)$user['id'],$id]);$last=$q->fetchColumn();
            if(is_string($last)&&$last>gmdate('Y-m-d H:i:s',time()-$settings['timer_interval_seconds'])){
                throw new RuntimeException('Wait for this app’s saved timer interval before generating another timer image.',429);
            }
        }
        $q=$pdo->prepare('SELECT COUNT(*) FROM vp3_coding_canvas_image_requests_v1 WHERE owner_user_id=? AND canvas_id=? AND created_at>=?');
        $q->execute([(int)$user['id'],$id,gmdate('Y-m-d H:i:s',time()-86400)]);
        if((int)$q->fetchColumn()>=$settings['daily_limit'])throw new RuntimeException('This app has reached its image request limit for the last 24 hours.',429);
        $q=$pdo->prepare('INSERT INTO vp3_coding_canvas_image_requests_v1(request_key,canvas_id,owner_user_id,agent_id,conversation_id,
            revision,source_hash,grant_generation,request_id,generation_id,plan_hash,trigger_kind,event_key_hash,actor_json,reference_json,created_at) VALUES(?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)');
        $q->execute([$key,$id,(int)$user['id'],$agent,$ctx['origin'],$revision,$ctx['version']['source_hash'],$settings['grant_generation'],
            $request,vp3_coding_canvas_images_generation_v1((int)$user['id'],$key),$hash,$automatic['trigger']??'manual',$automatic['key_hash']??null,
            $actor===null?null:json_encode($actor,JSON_THROW_ON_ERROR),$reference===null?null:json_encode($reference,JSON_THROW_ON_ERROR),gmdate('Y-m-d H:i:s')]);
    }
    return [...$plan,'model'=>$model,'mode'=>'canvas_app','canvas_app'=>['request_key'=>$key,'id'=>$id,
        'revision'=>$revision,'source_hash'=>$ctx['version']['source_hash'],'grant_generation'=>(int)($old['grant_generation']??$settings['grant_generation']),
        ...($automatic===null?[]:['automatic'=>$automatic]),...($reference===null?[]:['reference_source'=>$reference['source_id']])],
        ...($reference===null?[]:['reference'=>$reference['image']])];
}

function vp3_coding_canvas_images_generate_v1(PDO $pdo,array $user,int $agent,int $chat,string $id,int $revision,
    string $permission,string $request,array $options): array
{
    return vp3_coding_canvas_images_request_v1($pdo,$user,$agent,$chat,$id,$revision,$permission,$request,$options);
}

function vp3_coding_canvas_images_edit_v1(PDO $pdo,array $user,int $agent,int $chat,string $id,int $revision,
    string $permission,string $request,array $options): array
{
    return vp3_coding_canvas_images_request_v1($pdo,$user,$agent,$chat,$id,$revision,$permission,$request,$options,true);
}

function vp3_coding_canvas_images_request_v1(PDO $pdo,array $user,int $agent,int $chat,string $id,int $revision,
    string $permission,string $request,array $options,bool $edit=false): array
{
    $request=vp3_coding_canvas_id_v1($request);
    $automatic=array_key_exists('automatic',$options)?vp3_coding_canvas_images_automatic_v1($options['automatic']):null;
    $referenceId=$edit?vp3_coding_canvas_images_reference_id_v1($options['source']??null):null;
    $plan=vp3_coding_canvas_images_plan_v1(array_diff_key($options,['automatic'=>true]+($edit?['source'=>true]:[])));
    $ctx=vp3_coding_canvas_images_context_v1($pdo,$user,$agent,$chat,$id,$revision);$user=$ctx['user'];
    $settings=vp3_coding_canvas_images_need_v1($pdo,$ctx,$permission);$actor=vp3_coding_canvas_images_actor_v1($pdo);
    vp3_coding_canvas_images_automatic_need_v1($settings,$automatic);
    vp3_coding_canvas_images_actor_current_v1($pdo,$ctx,$settings,$actor);
    $reference=$edit?vp3_coding_canvas_images_reference_read_v1($pdo,$ctx,$settings,$referenceId)['proof']:null;
    $key=vp3_coding_canvas_images_request_key_v1($ctx,$settings,$request,$automatic);
    $principal=['kind'=>$agent>0?'user_agent':'system','owner_user_id'=>(int)$user['id'],'agent_id'=>$agent];
    try{
        $job=vp3_image_queue_work_v1($pdo,$user,$principal,['conversation_id'=>$ctx['origin']],$key,
            static fn(string $model):array=>vp3_coding_canvas_images_admission_v1($pdo,$user,$agent,$chat,$id,$revision,$permission,$request,$plan,$actor,$model,$automatic,$reference));
    }catch(RuntimeException|DomainException $error){
        if($error->getCode()!==409||$automatic!==null)throw $error;
        $known=$pdo->prepare('SELECT 1 FROM vp3_coding_canvas_image_requests_v1 WHERE request_key=? AND owner_user_id=?');
        $known->execute([$key,(int)$user['id']]);if($known->fetchColumn())throw $error;
        // A second click/reload with the same prompt recovers this Canvas's existing active job.
        // Existing Image Specialist tables may use the server default collation.
        $generationJoin=$pdo->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql'?'BINARY g.generation_id=BINARY b.generation_id':'g.generation_id=b.generation_id';
        $q=$pdo->prepare("SELECT b.generation_id FROM vp3_coding_canvas_image_requests_v1 b
            JOIN agent_image_generations_v1 g ON $generationJoin AND g.owner_user_id=b.owner_user_id
            JOIN agent_workflow_runs r ON r.id=g.run_id AND r.owner_user_id=b.owner_user_id
            WHERE b.owner_user_id=? AND b.canvas_id=? AND b.revision=? AND b.grant_generation=? AND b.plan_hash=?
                AND b.trigger_kind='manual' AND r.status IN ('approved','queued','executing') ORDER BY b.created_at DESC LIMIT 1");
        $q->execute([(int)$user['id'],$id,$revision,$settings['grant_generation'],vp3_coding_canvas_images_plan_hash_v1($plan,$reference)]);$existing=$q->fetchColumn();
        if(!is_string($existing)||$existing==='')throw $error;
        return vp3_coding_canvas_images_view_v1($pdo,$user,$agent,$chat,$id,$revision,$permission,$existing);
    }
    return vp3_coding_canvas_images_view_v1($pdo,$user,$agent,$chat,$id,$revision,$permission,$job['id']);
}

/** The canonical executor calls this before dispatch and again before publishing any pixels. */
function vp3_coding_canvas_image_job_source_v1(PDO $pdo,array $user,array $row,array $config): void
{
    try{
        $source=$config['canvas_app']??null;
        if(($config['mode']??null)!=='canvas_app'||!is_array($source)||!is_string($source['request_key']??null))throw new RuntimeException('Invalid app image source.');
        $q=$pdo->prepare('SELECT * FROM vp3_coding_canvas_image_requests_v1 WHERE request_key=? AND owner_user_id=?');
        $q->execute([$source['request_key'],(int)$user['id']]);$binding=$q->fetch(PDO::FETCH_ASSOC);
        if(!$binding||$binding['generation_id']!==$row['generation_id']
            ||!hash_equals(vp3_coding_canvas_images_generation_v1((int)$user['id'],$source['request_key']),$row['generation_id'])
            ||(int)$row['agent_id']!==(int)$binding['agent_id']||(int)$row['conversation_id']!==(int)$binding['conversation_id'])throw new RuntimeException('App image binding changed.');
        $ctx=vp3_coding_canvas_images_context_v1($pdo,$user,(int)$binding['agent_id'],(int)$binding['conversation_id'],$binding['canvas_id'],(int)$binding['revision']);
        $settings=vp3_coding_canvas_images_need_v1($pdo,$ctx,null,false);
        $automatic=$binding['trigger_kind']==='manual'?null:['trigger'=>$binding['trigger_kind'],'key_hash'=>$binding['event_key_hash']];
        if(($source['automatic']??null)!==$automatic)throw new RuntimeException('Automatic app image binding changed.');
        vp3_coding_canvas_images_automatic_need_v1($settings,$automatic);
        $reference=$binding['reference_json']===null?null:json_decode($binding['reference_json'],true,16,JSON_THROW_ON_ERROR);
        if(($config['reference']??null)!==($reference['image']??null)||($source['reference_source']??null)!==($reference['source_id']??null)){
            throw new RuntimeException('App image reference binding changed.');
        }
        if($source['id']!==$binding['canvas_id']||$source['revision']!==(int)$binding['revision']
            ||!hash_equals($source['source_hash'],$binding['source_hash'])||!hash_equals($ctx['version']['source_hash'],$binding['source_hash'])
            ||$source['grant_generation']!==(int)$binding['grant_generation']||$settings['grant_generation']!==(int)$binding['grant_generation'])throw new RuntimeException('App image permission changed.');
        $plan=vp3_coding_canvas_images_plan_v1(array_intersect_key($config,array_flip(['prompt','title','size','background'])));
        if(($config['count']??null)!==1||($config['quality']??null)!=='medium'
            ||!hash_equals($binding['plan_hash'],vp3_coding_canvas_images_plan_hash_v1($plan,$reference))
            ||!hash_equals($binding['request_key'],vp3_coding_canvas_images_request_key_v1($ctx,$settings,$binding['request_id'],$automatic)))throw new RuntimeException('The frozen app image request changed.');
        $actor=$binding['actor_json']===null?null:json_decode($binding['actor_json'],true,16,JSON_THROW_ON_ERROR);
        vp3_coding_canvas_images_actor_current_v1($pdo,$ctx,$settings,$actor);
        if($reference!==null)vp3_coding_canvas_image_reference_job_source_v1($pdo,$user,$row,$config,$pdo->inTransaction());
    }catch(PDOException $error){throw $error;}
    catch(Throwable $error){throw new RuntimeException('canvas_app_source_changed',409,$error);}
}

function vp3_coding_canvas_images_binding_v1(PDO $pdo,array $ctx,array $settings,string $generation): array
{
    $generation=vp3_coding_canvas_id_v1($generation);
    $q=$pdo->prepare('SELECT * FROM vp3_coding_canvas_image_requests_v1 WHERE generation_id=? AND owner_user_id=? AND canvas_id=?');
    $q->execute([$generation,(int)$ctx['user']['id'],$ctx['canvas']['id']]);$row=$q->fetch(PDO::FETCH_ASSOC);
    if(!$row||(int)$row['agent_id']!==(int)$ctx['canvas']['agent_id']||(int)$row['conversation_id']!==$ctx['origin'])throw new RuntimeException('This app image request is unavailable.',404);
    if((int)$row['revision']!==(int)$ctx['version']['id']||!hash_equals($row['source_hash'],$ctx['version']['source_hash'])){
        $row['reuse_grant']=vp3_coding_canvas_image_reuse_need_v1($pdo,$ctx,$row);
    }
    return $row;
}

function vp3_coding_canvas_images_asset_verified_v1(PDO $pdo,array $row,array $asset): bool
{
    $q=$pdo->prepare("SELECT a.result_json AS action_result,p.result_json AS receipt_result
        FROM agent_workflow_actions a JOIN agent_workflow_receipts p ON p.run_id=a.run_id AND p.action_id=a.id
            AND p.owner_user_id=a.owner_user_id AND p.attempt_no=a.attempt_count AND p.executor='cloud' AND p.status='completed'
        WHERE a.owner_user_id=? AND a.run_id=? AND a.sequence_no=1 AND a.capability_key='images.generate'
            AND a.status='completed' ORDER BY p.id DESC LIMIT 1");
    $q->execute([(int)$row['owner_user_id'],(int)$row['run_id']]);$proof=$q->fetch(PDO::FETCH_ASSOC);
    if(!$proof||!is_string($proof['action_result'])||$proof['action_result']!==$proof['receipt_result'])return false;
    $result=json_decode($proof['action_result'],true,16);
    return ($result['effect_state']??null)==='image_saved'&&($result['generation_id']??null)===$row['generation_id']
        &&(int)($result['asset_id']??0)===(int)$asset['id'];
}

/** Safe app projection; no provider route, raw private URL, prompt history or other Canvas jobs. */
function vp3_coding_canvas_images_view_v1(PDO $pdo,array $user,int $agent,int $chat,string $id,int $revision,
    string $permission,string $generation,bool $advance=false,?callable $transport=null): array
{
    $ctx=vp3_coding_canvas_images_context_v1($pdo,$user,$agent,$chat,$id,$revision);
    $settings=vp3_coding_canvas_images_need_v1($pdo,$ctx,$permission);
    $binding=vp3_coding_canvas_images_binding_v1($pdo,$ctx,$settings,$generation);
    $row=vp3_image_row_v1($pdo,$ctx['user'],$generation);$view=vp3_image_view_v1($pdo,$ctx['user'],$row);
    $withdrawn=(int)$binding['grant_generation']!==$settings['grant_generation']&&in_array($view['status'],['queued','generating'],true);
    if($advance&&!$withdrawn&&$view['status']==='queued'){
        $view=vp3_image_tick_v1($pdo,$ctx['user'],$row,$transport);
    }
    $last=vp3_coding_canvas_images_context_v1($pdo,$ctx['user'],$agent,$chat,$id,$revision);
    $current=vp3_coding_canvas_images_need_v1($pdo,$last,$permission);
    $binding=vp3_coding_canvas_images_binding_v1($pdo,$last,$current,$generation);
    $ready=$view['status']==='completed'&&is_array($view['asset'])&&$view['asset']['available']===true
        &&(int)($binding['output_asset_id']??0)===(int)$view['asset']['id']&&is_string($binding['output_hash']??null)
        &&vp3_coding_canvas_images_asset_verified_v1($pdo,$row,$view['asset']);
    $reference=$binding['reference_json']===null?null:json_decode($binding['reference_json'],true,16,JSON_THROW_ON_ERROR);
    return ['id'=>$view['id'],'request_id'=>$binding['request_id'],'trigger'=>$binding['trigger_kind'],
        'operation'=>$reference===null?'generate':'edit','source_id'=>$reference['source_id']??null,
        'source_revision'=>(int)$binding['revision'],
        'status'=>$withdrawn?'withdrawn':($view['status']==='completed'&&!$ready?'file_unavailable':$view['status']),
        'title'=>$view['title'],'message'=>$withdrawn?'The image permission changed before this request finished.':$view['message'],'created_at'=>$view['created_at'],
        'provider_started_at'=>$view['provider_started_at'],'active_lease_expires_at'=>$view['active_lease_expires_at'],
        'image_available'=>$ready,'saved_to_library'=>$ready];
}

function vp3_coding_canvas_images_list_v1(PDO $pdo,array $user,int $agent,int $chat,string $id,int $revision,string $permission,?string $before=null): array
{
    $ctx=vp3_coding_canvas_images_context_v1($pdo,$user,$agent,$chat,$id,$revision);$settings=vp3_coding_canvas_images_need_v1($pdo,$ctx,$permission);
    $params=[(int)$ctx['user']['id'],$id,$revision,$ctx['version']['source_hash'],(int)$ctx['user']['id'],$id,$revision,$ctx['version']['source_hash']];$cursor='';
    if($before!==null){
        $binding=vp3_coding_canvas_images_binding_v1($pdo,$ctx,$settings,$before);
        $cursor=' AND (created_at<? OR (created_at=? AND request_key<?))';
        array_push($params,$binding['created_at'],$binding['created_at'],$binding['request_key']);
    }
    $q=$pdo->prepare('SELECT generation_id FROM vp3_coding_canvas_image_requests_v1 WHERE owner_user_id=? AND canvas_id=?
        AND ((revision=? AND source_hash=?) OR generation_id IN
            (SELECT generation_id FROM vp3_coding_canvas_image_reuse_v1 WHERE owner_user_id=? AND canvas_id=? AND revision=? AND source_hash=?))'
        .$cursor.' ORDER BY created_at DESC,request_key DESC LIMIT 12');
    $q->execute($params);$ids=$q->fetchAll(PDO::FETCH_COLUMN);
    $out=[];foreach($ids as $generation)$out[]=vp3_coding_canvas_images_view_v1($pdo,$ctx['user'],$agent,$chat,$id,$revision,$permission,$generation);
    return $out;
}

/** Pixels travel only between trusted hosts. Generated worker code receives no file URL/data URI. */
function vp3_coding_canvas_images_pixels_v1(PDO $pdo,array $user,int $agent,int $chat,string $id,int $revision,string $permission,string $generation): array
{
    $view=vp3_coding_canvas_images_view_v1($pdo,$user,$agent,$chat,$id,$revision,$permission,$generation);
    if(!$view['image_available'])throw new RuntimeException('This generated image is not ready.',409);
    $row=vp3_image_row_v1($pdo,$user,$generation);$job=vp3_image_view_v1($pdo,$user,$row);
    $ctx=vp3_coding_canvas_images_context_v1($pdo,$user,$agent,$chat,$id,$revision);
    $settings=vp3_coding_canvas_images_need_v1($pdo,$ctx,$permission);$binding=vp3_coding_canvas_images_binding_v1($pdo,$ctx,$settings,$generation);
    $asset=media_studio_asset((int)$job['asset']['id'],$user);
    if(!$asset||$asset['source']!=='openai_image'||$asset['mime_type']!=='image/png')throw new RuntimeException('The generated image is unavailable.',404);
    $root=realpath(media_studio_user_root((int)$user['id']));$path=realpath(STONEFELLOW_ROOT.'/'.ltrim($asset['file_path'],'/'));
    if(!$root||!$path||!str_starts_with($path,$root.DIRECTORY_SEPARATOR)||!is_file($path))throw new RuntimeException('The generated image is unavailable.',404);
    $bytes=@file_get_contents($path,false,null,0,26214401);
    $metadata=json_decode((string)$asset['metadata_json'],true,16,JSON_THROW_ON_ERROR);
    if($bytes===false||strlen($bytes)>26214400||!str_starts_with($bytes,"\x89PNG\x0d\x0a\x1a\x0a")
        ||!str_ends_with($bytes,"\x00\x00\x00\x00IEND\xae\x42\x60\x82")
        ||!is_string($binding['output_hash']??null)||!hash_equals($binding['output_hash'],hash('sha256',$bytes))
        ||($metadata['generation_id']??null)!==$generation||($metadata['canvas_id']??null)!==$id)throw new RuntimeException('The saved image changed.',409);
    // Reauthorize after private file I/O, including the exact native phone delivery when present.
    $ctx=vp3_coding_canvas_images_context_v1($pdo,$user,$agent,$chat,$id,$revision);
    $settings=vp3_coding_canvas_images_need_v1($pdo,$ctx,$permission);vp3_coding_canvas_images_binding_v1($pdo,$ctx,$settings,$generation);
    if(defined('VP3_PHONE_AGENT_NATIVE_V1'))vp3_phone_agent_native_execution_current_v1($pdo);
    return ['id'=>$generation,'title'=>$view['title'],'data'=>'data:image/png;base64,'.base64_encode($bytes)];
}

/** Invalidated app jobs must not keep the owner's one-image admission slot forever. */
function vp3_coding_canvas_images_reconcile_v1(PDO $pdo,array $user): void
{
    if($pdo->inTransaction())throw new LogicException('Reconcile app image jobs before admission.');
    $q=$pdo->prepare("SELECT g.* FROM agent_image_generations_v1 g JOIN agent_workflow_runs r
        ON r.id=g.run_id AND r.owner_user_id=g.owner_user_id WHERE g.owner_user_id=?
        AND r.status IN ('approved','queued','executing') ORDER BY r.id LIMIT 10");$q->execute([(int)$user['id']]);
    foreach($q->fetchAll(PDO::FETCH_ASSOC) as $row){
        $config=json_decode($row['config_json'],true,16);
        if(!is_array($config)||($config['mode']??null)!=='canvas_app')continue;
        try{vp3_coding_canvas_image_job_source_v1($pdo,$user,$row,$config);}
        catch(RuntimeException $error){
            if($error->getMessage()!=='canvas_app_source_changed')throw $error;
            agent_job_cancel_v1900($pdo,$user,(int)$row['run_id']);
        }
    }
}
