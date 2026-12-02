<?php
declare(strict_types=1);
require dirname(__DIR__).'/includes/bootstrap.php';require_once dirname(__DIR__).'/includes/agent-github-specialist-v1.php';require_once dirname(__DIR__).'/includes/agent-github-watches-v1.php';
header('Content-Type: application/json; charset=UTF-8');header('Cache-Control: private, no-store');header('X-Content-Type-Options: nosniff');
try{
    if(($_SERVER['REQUEST_METHOD']??'')!=='POST')throw new Vp3DevelopmentGitHubErrorV1('Use the GitHub controls.',405);
    $actor=current_user();$pdo=db();if(!$actor||!$pdo)throw new Vp3DevelopmentGitHubErrorV1('Sign in to your VP3 account.',401);
    $actor=vp3_github_user_v1($pdo,$actor);$raw=file_get_contents('php://input',false,null,0,4097);if(!is_string($raw)||strlen($raw)>4096)throw new Vp3DevelopmentGitHubErrorV1('This GitHub request is too large.',413);
    $input=json_decode($raw,true,8,JSON_THROW_ON_ERROR);if(!is_array($input)||array_is_list($input))throw new Vp3DevelopmentGitHubErrorV1('Choose a GitHub action.',422);
    if(($input['owner_key']??null)!==(string)$actor['id']||!is_string($input['csrf_token']??null)||!hash_equals(csrf_token(),$input['csrf_token']))throw new Vp3DevelopmentGitHubErrorV1('Your account or session changed. Reload first.',419);
    $action=$input['action']??'';if(!in_array($action,['state','list','pr','events','watches','watch_create','watch_control','escalation_state','escalation_review','escalation_save','incident_control'],true))throw new Vp3DevelopmentGitHubErrorV1('Choose a supported GitHub action.',422);
    $selectionFields=['selected_agent_id','conversation_id','number_id'];
    $policyFields=['watch_id','watch_revision','expected_revision','enabled','importance','min_priority','triggers','github_revision','binding_revision',...$selectionFields];
    $fields=match($action){'list'=>['repository_id','page'],'pr','watch_create'=>['repository_id','number'],'watch_control'=>['watch_id','watch_revision','operation'],
        'escalation_review'=>['watch_id','watch_revision','github_revision',...$selectionFields],'escalation_save'=>$policyFields,
        'incident_control'=>['incident_id','incident_revision','operation','snooze_minutes'],default=>[]};
    if(array_diff(array_keys($input),array_merge(['action','csrf_token','owner_key','revision'],$fields)))throw new Vp3DevelopmentGitHubErrorV1('This GitHub action contains unrelated fields.',422);
    $hex=static fn(mixed $value,int $length=32):bool=>is_string($value)&&preg_match('/\A[a-f0-9]{'.$length.'}\z/D',$value)===1;
    if($action==='watch_control'&&(!is_string($input['watch_id']??null)||!preg_match('/\A[a-f0-9]{32}\z/D',$input['watch_id'])
        ||!is_string($input['watch_revision']??null)||!preg_match('/\A[a-f0-9]{32}\z/D',$input['watch_revision'])||!in_array($input['operation']??null,['pause','resume','stop','remove'],true)))throw new Vp3DevelopmentGitHubErrorV1('Choose a current saved watch and action.',422);
    if(in_array($action,['escalation_review','escalation_save'],true)&&(!$hex($input['watch_id']??null)||!$hex($input['watch_revision']??null)))throw new Vp3DevelopmentGitHubErrorV1('Choose a current saved watch.',422);
    if($action==='escalation_save'){
        if(!is_bool($input['enabled']??null)||!(($input['expected_revision']??null)===''||$hex($input['expected_revision']??null)))throw new Vp3DevelopmentGitHubErrorV1('Review the current GitHub call settings.',422);
        foreach(['importance','min_priority','triggers'] as $field)if($input['enabled']&&!array_key_exists($field,$input))throw new Vp3DevelopmentGitHubErrorV1('Review the priority and call triggers.',422);
        if(array_key_exists('importance',$input)&&!in_array($input['importance'],['normal','high','critical'],true)
            ||array_key_exists('min_priority',$input)&&(!is_int($input['min_priority'])||$input['min_priority']<0||$input['min_priority']>100))throw new Vp3DevelopmentGitHubErrorV1('Choose a valid importance and priority from 0 to 100.',422);
        if(array_key_exists('triggers',$input)){
            $triggers=$input['triggers'];$names=['failure','conflict','changes_requested','checks_passed','merged'];
            if(!is_array($triggers)||array_is_list($triggers)||count($triggers)!==5||array_diff(array_keys($triggers),$names))throw new Vp3DevelopmentGitHubErrorV1('Review all five call triggers.',422);
            foreach($names as $name)if(!is_bool($triggers[$name]??null))throw new Vp3DevelopmentGitHubErrorV1('Choose call triggers using the checkboxes.',422);
        }
        // Turning calls off never needs a working phone route or a current GitHub grant.
        if(!$input['enabled']&&array_intersect(array_keys($input),['github_revision','binding_revision',...$selectionFields]))throw new Vp3DevelopmentGitHubErrorV1('Turn calls off without submitting a new phone route.',422);
    }
    $reviewedRoute=$action==='escalation_review'||$action==='escalation_save'&&$input['enabled'];
    if($reviewedRoute){
        foreach($selectionFields as $field)if(!is_int($input[$field]??null)||$input[$field]<($field==='selected_agent_id'?0:1)||$input[$field]>2147483647)throw new Vp3DevelopmentGitHubErrorV1('Choose a private Agent, conversation and assigned line.',422);
        if(!$hex($input['github_revision']??null))throw new Vp3DevelopmentGitHubErrorV1('Reload GitHub permissions before reviewing calls.',409);
        if($action==='escalation_save'&&!$hex($input['binding_revision']??null,64))throw new Vp3DevelopmentGitHubErrorV1('Review the current phone route before saving calls.',409);
        if(isset($input['revision'])&&$input['revision']!==$input['github_revision'])throw new Vp3DevelopmentGitHubErrorV1('GitHub permissions changed. Reload before saving.',409);
    }
    if($action==='incident_control'){
        if(!$hex($input['incident_id']??null)||!$hex($input['incident_revision']??null)||!in_array($input['operation']??null,['acknowledge','snooze','resume'],true))throw new Vp3DevelopmentGitHubErrorV1('Choose a current incident and control.',422);
        if($input['operation']==='snooze'&&(!is_int($input['snooze_minutes']??null)||$input['snooze_minutes']<1||$input['snooze_minutes']>10080)
            ||$input['operation']!=='snooze'&&array_key_exists('snooze_minutes',$input))throw new Vp3DevelopmentGitHubErrorV1('Choose a snooze duration from one minute to seven days.',422);
    }
    // Owner controls remain available after a grant is withdrawn; reviewed enrollment does not.
    $requiresGrant=!in_array($action,['state','watches','escalation_state','incident_control'],true)
        &&!($action==='watch_control'&&in_array($input['operation'],['pause','stop','remove'],true))
        &&!($action==='escalation_save'&&!$input['enabled']);
    $grantRevision=$reviewedRoute?($input['github_revision']??null):($input['revision']??null);
    if($requiresGrant){
        if(!$hex($grantRevision))throw new Vp3DevelopmentGitHubErrorV1('Reload GitHub permissions.',409);
        vp3_github_grant_v1($pdo,$actor,$grantRevision);
    }
    if(in_array($action,['list','pr','watch_create'],true)&&(!is_int($input['repository_id']??null)||$input['repository_id']<1))throw new Vp3DevelopmentGitHubErrorV1('Choose a connected repository.',422);
    if($action==='list'&&(!is_int($input['page']??null)||$input['page']<1||$input['page']>100))throw new Vp3DevelopmentGitHubErrorV1('Choose a PR page.',422);
    if(in_array($action,['pr','watch_create'],true)&&(!is_int($input['number']??null)||$input['number']<1||$input['number']>2147483647))throw new Vp3DevelopmentGitHubErrorV1('Choose a PR.',422);
    if(session_status()===PHP_SESSION_ACTIVE)session_write_close();
    if(in_array($action,['escalation_state','escalation_review','escalation_save','incident_control'],true)){
        require_once dirname(__DIR__).'/includes/agent-github-escalations-v1.php';
        if($action!=='escalation_state'||vp3_github_escalations_ready_v1($pdo))require_once dirname(__DIR__).'/includes/agent-operator-owner-github-v1.php';
    }
    if($action==='escalation_review'){
        if(!vp3_github_escalations_ready_v1($pdo))throw new Vp3DevelopmentGitHubErrorV1('Run Database Upgrade to enable GitHub priority calls.',503);
        $watch=vp3_github_watch_row_v1($pdo,(int)$actor['id'],$input['watch_id']);
        if(!$watch)throw new Vp3DevelopmentGitHubErrorV1('This saved watch is unavailable.',404);
        if(!hash_equals($watch['revision'],$input['watch_revision']))throw new Vp3DevelopmentGitHubErrorV1('This watch changed. Refresh before reviewing calls.',409);
        $grant=vp3_github_watch_authority_v1($pdo,$actor,(int)$watch['repository_id'],$input['github_revision']);
        if($watch['status']!=='active'||!vp3_github_watch_current_v1($watch,$grant))throw new Vp3DevelopmentGitHubErrorV1('Resume this watch with current repository access before enabling calls.',409);
        if(empty($grant['policy']['agent_read']))throw new Vp3DevelopmentGitHubErrorV1('Enable GitHub Agent reading in Connections before reviewing calls.',403);
        $binding=vp3_operator_owner_github_binding_v1($pdo,$actor,array_intersect_key($input,array_flip($selectionFields)),time());
        $result=['review'=>$binding['public']];
    }elseif($action==='escalation_state'){
        $escalation=vp3_github_escalation_state_v1($pdo,$actor);
        $result=['escalation'=>$escalation,'choices'=>$escalation['available']?vp3_operator_owner_github_choices_v1($pdo,$actor):['ready'=>false,'reason'=>'operator_upgrade_required','agents'=>[],'conversations'=>[],'numbers'=>[],'preferences'=>[]],
            'calls'=>$escalation['available']?vp3_operator_owner_github_calls_state_v1($pdo,$actor):['available'=>false,'calls'=>[]],
            'reasons'=>$escalation['available']?vp3_operator_owner_github_reasons_v1():[]];
    }elseif($action==='escalation_save'){
        $result=['saved'=>vp3_github_escalation_policy_save_v1($pdo,$actor,array_intersect_key($input,array_flip($policyFields)))];
    }elseif($action==='incident_control'){
        $now=time();$result=['incident'=>vp3_github_incident_control_v1($pdo,$actor,$input['incident_id'],$input['incident_revision'],$input['operation'],$input['operation']==='snooze'?$now+$input['snooze_minutes']*60:null,$now)];
    }else{
    $result=match($action){'state'=>['state'=>vp3_github_state_v1($pdo,$actor)],'events'=>['events'=>vp3_github_events_v1($pdo,$actor)],
        'list'=>vp3_github_discover_v1($pdo,$actor,$input['repository_id'],$input['page']),'pr'=>['record'=>vp3_github_read_pr_v1($pdo,$actor,$input['repository_id'],$input['number'])],
        'watches'=>['monitoring'=>vp3_github_watches_state_v1($pdo,$actor)],
        'watch_create'=>['watch'=>vp3_github_watch_create_v1($pdo,$actor,$input['repository_id'],$input['number'],null,null,$input['revision'])],
        'watch_control'=>['watch'=>vp3_github_watch_control_v1($pdo,$actor,$input['watch_id'],$input['watch_revision'],$input['operation'],null,$requiresGrant?$input['revision']:null)]};
    }
    vp3_github_user_v1($pdo,$actor);if($requiresGrant)vp3_github_grant_v1($pdo,$actor,$grantRevision);
    echo json_encode(['ok'=>true,'owner_key'=>(string)$actor['id']]+$result,JSON_THROW_ON_ERROR|JSON_INVALID_UTF8_SUBSTITUTE);
}catch(Throwable $e){$status=$e instanceof JsonException?422:(int)$e->getCode();if(!in_array($status,[401,403,404,405,409,413,419,422,429,503],true))$status=503;$retry=$e instanceof Vp3DevelopmentGitHubErrorV1?$e->retryAfter:0;
    http_response_code($status);if($retry)header('Retry-After: '.min(86400,$retry));echo json_encode(['ok'=>false,'error'=>$e instanceof Vp3DevelopmentGitHubErrorV1?$e->getMessage():'GitHub is temporarily unavailable. Retry shortly.','clear'=>in_array($status,[401,403,404,409,419],true),'retry_after'=>$retry],JSON_INVALID_UTF8_SUBSTITUTE);
}
