<?php
declare(strict_types=1);

require_once __DIR__.'/agent-specialist-catalog-v1.php';

define('VP3_SPECIALIST_STARTERS_V1', array_filter([
    'starter-video'=>['specialist'=>'video','title'=>'Video Specialist introduction','label'=>'Review phone submissions',
        'question'=>'Would you like help enabling a companion phone’s Editor uploads and reviewing submitted photos or videos?'],
    'starter-image'=>['specialist'=>'image-generator','title'=>'Image example','label'=>'Try an image',
        'question'=>'Want to try a sample image of a desert observatory under the stars?'],
    'starter-coding'=>['specialist'=>'coding','title'=>'Canvas example','label'=>'Try a demo canvas',
        'question'=>'Want to try a demo canvas with an interactive launch checklist?'],
    'starter-research'=>['specialist'=>'research','title'=>'Research example','label'=>'Try a research question',
        'question'=>'Want to see how Research compares public sources on speech-to-text accuracy?'],
    'starter-mission'=>['specialist'=>'mission','title'=>'Mission example','label'=>'Try a Mission plan',
        'question'=>'Want to try planning a Mission to compare three podcast microphones?'],
    'starter-tasks'=>['specialist'=>'tasks','title'=>'Tasks example','label'=>'Review saved tasks',
        'question'=>'Want to review your saved tasks together?'],
    'starter-gmail'=>['specialist'=>'gmail','title'=>'Gmail introduction','label'=>'Set up Gmail',
        'question'=>'Would you like help setting up Gmail Inbox Review and choosing which email updates reach Chat?'],
    'starter-media'=>['specialist'=>'media','title'=>'Media example','label'=>'See media options',
        'question'=>'Want to see what you can listen to or watch in Chat?'],
    'starter-canvas'=>['specialist'=>'canvas','title'=>'Canvas Apps example','label'=>'Open Canvas Apps',
        'question'=>'Want to see where your private Canvas apps and their saved data are managed?'],
    'starter-connected-sites'=>['specialist'=>'connected-sites','title'=>'Connected Sites example','label'=>'Open Connected Sites',
        'question'=>'Want to see what your connected sites let me read and report on?'],
    'starter-brainstorm'=>['specialist'=>'brainstorm','title'=>'Brainstorm example','label'=>'Explore an idea',
        'question'=>'Want to brainstorm a few ways to make your weekly planning easier?'],
    'starter-development'=>['specialist'=>'development','title'=>'Agent Development example','label'=>'Draft an example request',
        'question'=>'Want to try outlining a small change for review in Agent Development?'],
    'starter-planning'=>['specialist'=>'planning','title'=>'Planning introduction','label'=>'Plan one commitment',
        'question'=>'What is one upcoming commitment you would like help planning around?'],
    'starter-curiosity'=>['specialist'=>'curiosity','title'=>'Curiosity introduction','label'=>'Personalize my Agent',
        'question'=>'What is one interest or goal you would like your Agent to understand better?'],
    'starter-profile'=>['specialist'=>'profile','title'=>'Profile introduction','label'=>'Prepare my introduction',
        'question'=>'Would you like help preparing your public introduction and choosing what visitors can learn?'],
    'starter-github'=>['specialist'=>'github','title'=>'GitHub introduction','label'=>'Set up GitHub',
        'question'=>'Would you like help connecting GitHub and choosing repositories your Agent can follow?'],
    'starter-app-suggestions'=>['specialist'=>'app-suggestions','title'=>'App Suggestions introduction','label'=>'Explore a useful app',
        'question'=>'Is there a repeated task you would like to turn into a small app?'],
    'starter-transcripts'=>['specialist'=>'transcripts','title'=>'Transcriptions introduction','label'=>'Explore transcript notes',
        'question'=>'Would you like to see how an approved recording can become notes, questions and follow-ups?'],
    'starter-annotation'=>['specialist'=>'annotation','title'=>'Annotation introduction','label'=>'Try an annotation',
        'question'=>'Would you like to save a useful passage or approved page as an annotation?'],
    'starter-marketing'=>['specialist'=>'marketing','title'=>'Marketing introduction','label'=>'Describe my audience',
        'question'=>'Who would you like to reach, and what would you like them to discover?'],
    'starter-fitness'=>['specialist'=>'fitness','title'=>'Fitness introduction','label'=>'Practice a movement',
        'question'=>'Which movement would you like to practice, or would you like to compare two workouts you shared?'],
    'starter-hardware'=>['specialist'=>'hardware','title'=>'Hardware introduction','label'=>'Design a device',
        'question'=>'What should your device do, where will you use it and which parts do you already have?'],
    'starter-commerce'=>['specialist'=>'commerce','title'=>'Commerce introduction','label'=>'Set business priorities',
        'question'=>'Would you like help choosing the first product or store priority for your Agent?'],
    'starter-eyes'=>['specialist'=>'eyes','title'=>'Agent Eyes introduction','label'=>'Learn about Agent Eyes',
        'question'=>'Would you like an introduction to sharing screen or camera context with Agent Eyes?'],
    'starter-location'=>['specialist'=>'location','title'=>'Location introduction','label'=>'Learn about check-ins',
        'question'=>'Would you like to learn how approved phone check-ins and saved places can help your Agent?'],
    'starter-education'=>['specialist'=>'education','title'=>'Education introduction','label'=>'Try a learning exercise',
        'question'=>'Would you like to choose a topic and try a private example with the Education Specialist?'],
    'starter-operator'=>['specialist'=>'operator','title'=>'Operator introduction','label'=>'Prepare a call agenda',
        'question'=>'Would you like help preparing a call agenda or setting up your phone connection?'],
    'starter-advertising'=>['specialist'=>'advertising','title'=>'Advertising Specialist introduction','label'=>'Create a product campaign',
        'question'=>'Would you like to create a product campaign or test a keyword match with a product photo?'],
    'starter-production'=>['specialist'=>'production','title'=>'Production Specialist introduction','label'=>'Review production work',
        'question'=>'Would you like to review a story, assign a task or plan a capture in your Production Specialist sidebar?'],
], static fn(array $starter): bool=>isset(vp3_specialist_catalog_v1()[$starter['specialist']])));

function vp3_casual_starter_specialist_v1(string $ref): ?string
{
    return str_starts_with($ref,'casual:')?VP3_SPECIALIST_STARTERS_V1[substr($ref,strlen('casual:'))]['specialist']??null:null;
}

// Keep legacy identifiers readable for replies even when an invitation is forbidden.
function vp3_starter_ask_capable_v8(string $role,?array $settings=null): bool
{
    require_once __DIR__.'/agent-coordination-rules-v1.php';
    $rules=vp3_coordination_rule_definitions_v1()[$role]['triggers']??null;
    if($rules===null)return in_array($role,array_column(VP3_SPECIALIST_STARTERS_V1,'specialist'),true);
    foreach($rules as $key=>$definition){
        if(isset($definition['actions'])&&!in_array('ask',$definition['actions'],true))continue;
        if($settings===null||vp3_coordination_route_v1($settings,$role,[$key])['action']==='ask')return true;
    }
    return false;
}

function vp3_casual_starter_available_v1(PDO $pdo,array $scope,string $kind): bool
{
    $user=$scope['user'];
    $specialist=VP3_SPECIALIST_STARTERS_V1[$kind]['specialist']??null;
    if($specialist===null||!has_permission('chat.access',$user))return false;
    require_once __DIR__.'/agent-specialist-runtime-v1.php';
    if(!vp3_specialist_runtime_access_v1($pdo,$user,$specialist,true)['allowed'])return false;
    require_once __DIR__.'/agent-coordination-rules-v1.php';
    if(isset(vp3_coordination_rule_definitions_v1()[$specialist])){
        if(!agent_brain_schema_ready())return false;
        if(!vp3_starter_ask_capable_v8($specialist,vp3_coordination_rules_v1($pdo,$user,$scope['agent_id'])))return false;
    }
    $owner=(int)$user['id'];
    // These are introductions, not permission to read records, start capture, generate or call.
    if(in_array($kind,['starter-planning','starter-curiosity','starter-profile','starter-github','starter-app-suggestions',
        'starter-transcripts','starter-annotation','starter-marketing','starter-fitness','starter-hardware','starter-commerce','starter-eyes','starter-location','starter-education','starter-operator','starter-video','starter-production','starter-advertising'],true))
        return agent_brain_schema_ready()&&personal_capability_has_v242('agent_brain.access',$user);
    switch($kind){
        case 'starter-image':
            require_once __DIR__.'/agent-image-generation-v1.php';
            vp3_image_queue_ready_v1($pdo,$user);
            return true;
        case 'starter-coding':
            require_once __DIR__.'/coding-canvas-store-v1.php';
            require_once __DIR__.'/coding-canvas-model-v1.php';
            vp3_coding_canvas_authority_v1($pdo,$user,$scope['agent_id'],true);
            return vp3_coding_canvas_model_state_v1($pdo,$user)['effective']!==null;
        case 'starter-research':
            require_once __DIR__.'/knowledge.php';
            return agent_brain_schema_ready()&&personal_capability_has_v242('agent_brain.access',$user)&&personal_knowledge_available($user);
        case 'starter-mission':
            require_once __DIR__.'/cloud-missions-v1.php';
            return cloud_mission_ready_v1($pdo);
        case 'starter-tasks':
        case 'starter-brainstorm':
            return agent_brain_schema_ready()&&personal_capability_has_v242('agent_brain.access',$user);
        case 'starter-gmail':
            // A setup invitation is useful before a mailbox is connected. Native Inbox actions still require grants.
            return agent_brain_schema_ready()&&personal_capability_has_v242('agent_brain.access',$user);
        case 'starter-media':
            require_once __DIR__.'/agent-idle-media-preferences-v1.php';
            if(vp3_casual_checkin_preference_v1($pdo,$owner)===false)return false;
            $media=vp3_idle_media_preferences_v1($pdo,$user,$scope['agent_id']);
            return (!empty($media['allow_music'])||!empty($media['allow_youtube']))&&agent_brain_schema_ready();
        case 'starter-canvas':
            require_once __DIR__.'/coding-canvas-store-v1.php';
            return vp3_coding_canvas_authority_v1($pdo,$user,$scope['agent_id'])!==null;
        case 'starter-connected-sites':
            return agent_brain_schema_ready()&&personal_capability_has_v242('agent_brain.access',$user);
        case 'starter-development':
            require_once __DIR__.'/agent-development-v1.php';
            return vp3_dev_is_admin_v1($user)&&vp3_dev_schema_ready_v1($pdo)
                &&in_array(vp3_dev_control_v1($pdo,$owner)['mode'],['outline','code_stage'],true);
    }
    return false;
}

/** Starter offers are shared account-wide. A still-open offer does not block actual work. */
function vp3_casual_starter_offers_v1(array $delivery): array
{
    return array_filter(array_intersect_key(is_array($delivery['starter_offers']??null)?$delivery['starter_offers']:[],VP3_SPECIALIST_STARTERS_V1),
        static fn(mixed $message): bool=>is_int($message)&&$message>0);
}

function vp3_casual_starter_eligible_roles_v2(PDO $pdo,array $user,int $cid,array $delivery): array
{
    // Prior offers must remain readable by the reply validator. Discovery
    // excludes seen examples separately when constructing the offer list.
    $possible=array_fill_keys(array_filter(array_column(VP3_SPECIALIST_STARTERS_V1,'specialist'),'vp3_starter_ask_capable_v8'),true);
    $json="CASE WHEN JSON_VALID(context_json) THEN context_json ELSE '{}' END";
    // A genuine Chat turn starts onboarding. Pending replies to other specialists do not end it.
    $turn=$pdo->prepare("SELECT 1 FROM chat_messages WHERE conversation_id=? AND user_id=? AND role='user'
        AND JSON_EXTRACT($json,'$.casual_checkin_reply_v1') IS NULL
        AND JSON_EXTRACT($json,'$.initiative_reply_anchor_v1') IS NULL LIMIT 1");
    $turn->execute([$cid,(int)$user['id']]);
    if($turn->fetchColumn()!==false)return $possible;
    // A new opted-in account can begin onboarding after its first verified review,
    // without first knowing which Chat command to type. Status GETs cannot create this checkpoint.
    require_once __DIR__.'/agent-specialist-work-cycle-v1.php';
    $agentId=vp3_agent_memory_scope_current_v410($user);
    $policy=vp3_initiative_policy_v1($user,$agentId);
    if(($policy['enabled']??false)!==true||($policy['conversation_id']??null)!==$cid)return [];
    $cycle=vp3_specialist_cycle_read_v1($pdo,(int)$user['id'],$agentId);
    if(($cycle['binding_revision']??null)!==$policy['revision'])return [];
    $access=vp3_specialist_cycle_access_v1($pdo,$user);
    $eligible=[];
    foreach($cycle['specialists']??[] as $id=>$row){
        if(!empty($access[$id]['allowed'])&&$row['stamp']===vp3_specialist_runtime_stamp_v1($access[$id])
            &&(($row['coverage']==='ready'&&$row['checked_epoch']>0&&$row['checked_epoch']<=time())
                ||$row['idle_since_epoch']<=time()-VP3_SPECIALIST_IDLE_REVIEW_SECONDS_V1)
            &&!in_array($row['outcome'],['paused','on_request'],true))$eligible[$id]=true;
    }
    return array_intersect_key($eligible,$possible);
}

function vp3_casual_starter_may_offer_v1(PDO $pdo,array $user,int $cid,array $delivery,?string $kind=null): bool
{
    $eligible=vp3_casual_starter_eligible_roles_v2($pdo,$user,$cid,$delivery);
    if($kind!==null)return isset($eligible[VP3_SPECIALIST_STARTERS_V1[$kind]['specialist']??'']);
    $unseen=array_diff_key(VP3_SPECIALIST_STARTERS_V1,vp3_casual_starter_offers_v1($delivery));
    return (bool)array_intersect(array_keys($eligible),array_column($unseen,'specialist'));
}


/** A closed Chat does not disable an opted-in introduction. A busy
 * composer, active media or unknown presence still prevents admission.
 * The normal exact-source, access, spacing and delivery checks still run. */
function vp3_starter_background_v1(PDO $pdo,array $user,int $cid):bool
{
    if($cid<1||vp3_participant_scope_v1()!==null||
        !in_array(vp3_initiative_presence_v1($pdo,$user,$cid,true),['no_heartbeat','stale','not_visible','not_focused','other_chat'],true))return false;
    if(vp3_initiative_report_gate_v1($pdo,$user,$cid)!=='ready')return false;
    $q=$pdo->prepare('SELECT details_json,last_heartbeat_at,CURRENT_TIMESTAMP AS checked_at FROM agent_activity_state WHERE user_id=?');
    $q->execute([(int)$user['id']]);$row=$q->fetch(PDO::FETCH_ASSOC);
    if(!$row||!vp3_initiative_heartbeat_current_v1($row))return true;
    $details=json_decode((string)$row['details_json'],true);
    return is_array($details)&&empty($details['chat_busy'])&&empty($details['media_playing'])&&empty($details['page_busy']);
}

/** A read can explain the next step without admitting or sending it. */
function vp3_starter_status_v1(PDO $pdo,array $user,int $agent,int $cid,array $policy,array $access):array
{
    if($cid<1||empty($policy['enabled'])||($policy['conversation_id']??0)!==$cid
        ||vp3_initiative_binding_agent_v1($policy)!==$agent)return [];
    require_once __DIR__.'/agent-casual-checkin-v1.php';
    try{
        $delivery=vp3_casual_checkin_delivery_v1($pdo,(int)$user['id']);
        $offered=vp3_casual_starter_offers_v1($delivery);
        $eligible=vp3_casual_starter_eligible_roles_v2($pdo,$user,$cid,$delivery);
        $rules=vp3_coordination_rules_v1($pdo,$user,$agent);
        $presence=vp3_initiative_presence_v1($pdo,$user,$cid,true);
        $out=[];
        foreach(VP3_SPECIALIST_STARTERS_V1 as $kind=>$definition){
            $id=$definition['specialist'];$grant=$access[$id]??[];
            if(empty($grant['allowed']))continue;
            [$state,$label]=match(true){
                isset($offered[$kind])=>['offered','Already offered. The same introduction will not repeat.'],
                ($grant['activity_mode']??null)!=='proactive'=>['on_request','Automatic introductions are off.'],
                !vp3_starter_ask_capable_v8($id,$rules)=>['rules','Chat rules do not allow an introduction.'],
                empty($eligible[$id])=>['waiting','Waiting for the first eligible review or a new Chat turn.'],
                $presence==='busy'=>['busy','Waiting for the current conversation to finish.'],
                $presence==='unavailable'=>['unavailable','Chat availability could not be checked.'],
                default=>['candidate','Awaiting source verification, priority and question spacing.']
            };
            $out[$id]=compact('state','label');
        }
        return $out;
    }catch(Throwable $error){
        return array_fill_keys(array_keys(array_filter($access,static fn($r)=>!empty($r['allowed']))),
            ['state'=>'unavailable','label'=>'Introduction check failed.','failure'=>vp3_specialist_fault_v1($error,'onboarding')]);
    }
}
