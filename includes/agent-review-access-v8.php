<?php
declare(strict_types=1);

require_once __DIR__.'/agent-role-continuity-v3.php';

/** Preserve the original foreground/background distinction when reopening an actionable result. */
function vp3_review_open_access_v8(PDO $db,array $user,array $goal):string
{
    $role=vp3_initiative_goal_specialist_v1($goal)??'ob1';
    if($role!=='ob1'){
        vp3_specialist_runtime_assert_v1($db,$user,$role,vp3_initiative_specialist_background_v1($goal),
            $goal['_specialist_management']??null,true);
    }
    return $role;
}

/** A saved assignment is not permission to deliver. Reuse the same native fences as the executor.
 * Owner-requested continuations retain their foreground mode. Never use the currently selected tab.
 */
function vp3_review_delivery_access_v8(PDO $db,array $user,array $goal,int $agent,int $chat):string
{
    $binding=$goal['binding']??null;
    if(!is_array($binding)||($binding['conversation_id']??0)!==$chat
        ||vp3_initiative_binding_agent_v1($binding)!==$agent||($binding['owner_user_id']??(int)$user['id'])!==(int)$user['id']
        ||($binding['enabled']??false)!==true||$binding!==vp3_initiative_policy_v1($user,$agent)){
        throw new RuntimeException('The original private destination has changed.',403);
    }
    $role=vp3_review_open_access_v8($db,$user,$goal);
    vp3_role_assert_v3($db,$user,$goal,'initiative.prepare');
    return $role;
}

/** Replaying the direct or deferred writer may recover the same receipt, never another run with similar text.
 * The caller holds the private conversation lock. Do not wake delivery or re-attach controls on a replay.
 */
function vp3_review_existing_post_v8(PDO $db,array $scope,string $decision,int $run,string $draft):int
{
    $prior=vp3_owner_lookup_v6($db,$scope,$decision);
    if(!$prior||!(int)$prior['message_id'])return 0;
    $id=(int)$prior['message_id'];
    $q=$db->prepare("SELECT context_json,message FROM chat_messages
        WHERE id=? AND conversation_id=? AND role='assistant' AND user_id IS NULL");
    $q->execute([$id,$scope[2]]);
    $post=$q->fetch(PDO::FETCH_ASSOC);
    $ctx=json_decode((string)($post['context_json']??''),true,32);
    $work=$ctx['initiative_work']??[];
    if(!$post||(int)$prior['run_id']!==$run||($ctx['source']??'')!=='agent_initiative'
        ||($ctx['owner_decision_id']??null)!==$decision||($ctx['initiative_run_id']??null)!==$run
        ||($work['run_id']??null)!==$run||($work['owner_user_id']??null)!==$scope[0]
        ||($work['agent_id']??null)!==$scope[1]||($work['conversation_id']??null)!==$scope[2]
        ||!hash_equals((string)$post['message'],$draft)){
        throw new RuntimeException('The stored decision no longer matches its Chat post.',409);
    }
    return $id;
}

/** The initial Ask or Report must still be authorized for this specific finding. */
function vp3_review_alert_route_v8(PDO $db,array $loaded):void
{
    if(($loaded['goal']['tool']??null)==='coordination.review'){
        require_once __DIR__.'/agent-coordination-work-v1.php';
        vp3_coordination_route_current_v1($db,$loaded['user'],$loaded['goal'],$loaded['evidence']);
    }
}

/** Historical records stay private. Only a current, independently verified message may cause a new alert. */
function vp3_review_push_v8(PDO $db,array $user,array $feed,array $post,array $context):?string
{
    $work=$context['initiative_work']??null;
    $agent=(int)$feed['agent_id'];$chat=(int)$feed['conversation_id'];
    if(!is_array($work)||!is_int($context['initiative_run_id']??null)||($work['run_id']??0)!==$context['initiative_run_id']
        ||($work['agent_id']??null)!==$agent||($work['conversation_id']??null)!==$chat
        ||($work['owner_user_id']??null)!==(int)$user['id']||($post['role']??'')!=='assistant'||isset($post['user_id'])
        ||($context['initiative_followthrough_state']['state']??null)!=='open')return null;
    require_once __DIR__.'/agent-initiative-followthrough-v1.php';
    try{
        $principal=vp3_initiative_principal_v1($db,$user,$agent);
        $loaded=vp3_initiative_followthrough_load_v1($db,$user,$principal,$chat,(int)$post['id']);
        if($loaded['context']!==$context||!empty($loaded['state']['coordination_source_changed']))return null;
        $role=vp3_review_delivery_access_v8($db,$loaded['user'],$loaded['goal'],$agent,$chat);
        require_once __DIR__.'/agent-owner-decisions-v6.php';
        $now=time();
        if(vp3_owner_work_hold_v6($db,$loaded['user'],$loaded['goal'],$work['run_id'],$now))return null;
        // A saved answer is historical. The owner may have handled it while
        // this installation was offline or between selection and the claim.
        if(isset($context['owner_decision_id'])){
            if(!vp3_owner_ready_v6($db)||!is_string($context['owner_decision_id']))return null;
            $scope=vp3_role_scope_v3($loaded['user'],$loaded['goal']['binding']);
            $decision=vp3_owner_lookup_v6($db,$scope,$context['owner_decision_id']);
            if(!$decision||$decision['role_id']!==$role||$decision['kind']!=='work'
                ||(int)$decision['run_id']!==$work['run_id']||(int)$decision['message_id']!==(int)$post['id']
                ||$decision['report_id']!==($context['owner_report_id']??null)
                ||!in_array(vp3_owner_hold_v6($decision,$now),['','private'],true))return null;
        }
        vp3_review_alert_route_v8($db,$loaded);
        $label=vp3_specialist_catalog_v1()[$role]['label']??null;
        return $label!==null?$label.' has an update for you.':'A new agent result is ready in Main Feed.';
    }catch(PDOException $e){throw $e;}
    catch(JsonException|InvalidArgumentException $e){return null;}
    catch(RuntimeException $e){
        if($e instanceof Vp3InitiativeSourcesChangedV1||in_array($e->getCode(),[401,403,404,409,410],true))return null;
        // Let temporary storage/adapter failures retry instead of silently advancing the notification cursor.
        throw $e;
    }
}
