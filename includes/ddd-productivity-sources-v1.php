<?php
declare(strict_types=1);

require_once __DIR__.'/agent-initiative-v1.php';
require_once __DIR__.'/agent-review-decisions-v8.php';
require_once __DIR__.'/agent-initiative-brainstorm-v1.php';
require_once __DIR__.'/agent-owner-experience-v6.php';
require_once __DIR__.'/agent-specialist-task-history-v1.php';
require_once __DIR__.'/agent-top-of-mind-v1.php';
require_once __DIR__.'/agent-initiative-result-evidence-v1.php';
require_once __DIR__.'/agent-initiative-research-artifact-v1.php';

/**
 * Native evidence for DDD. SELECT only, under the worker's existing private
 * Chat authorization. Never open sources, run a tool or request delivery here.
 * IDs identify native facts rather than polls, so overlapping scans upsert.
 */
function vp3_prod_sources_v1(PDO $db,array $live,array $scope,array $grants,array $epochs,int $since,int $now,array &$issues,bool $includeOwner=true):array
{
    $policy=vp3_initiative_policy_v1($live,$scope[1]);
    if(empty($policy['enabled'])||vp3_role_scope_v3($live,$policy)!==$scope||!isset($epochs['ob1'])){
        $issues[]='source_scope';
        return [];
    }
    foreach($epochs as $role=>$epoch){
        if($role!=='ob1'&&empty($grants[$role]['allowed']))unset($epochs[$role]);
    }
    $events=$runs=[];
    try{
        $runs=vp3_prod_workflows_v1($db,$live,$scope,$policy,$grants,$epochs,$since,$now,$issues);
        $events=vp3_prod_work_events_v1($db,$live,$scope,$runs,$epochs,$issues);
    }catch(Throwable $error){$issues[]='workflow_history';}
    if($includeOwner){
        try{$events+=vp3_prod_owner_events_v1($db,$live,$scope,$grants,$epochs,$now,$issues);}
        catch(Throwable $error){$issues[]='owner_history';}
    }
    try{
        $events+=vp3_prod_usage_v1($db,$scope,$runs,$epochs,$since,$now,$issues);
    }catch(Throwable $error){$issues[]='usage_history';}
    return array_values($events);
}

/** Scope and cap before reading action bodies. Database wall time, not PHP local time. */
function vp3_prod_run_rows_v1(PDO $db,array $scope,int $since,array $ids,array &$issues,bool $images=true):array
{
    $native=vp3_specialist_task_native_sql_v1($db,$images);
    $sqlite=$db->getAttribute(PDO::ATTR_DRIVER_NAME)==='sqlite';
    $time=static fn(string $field):string=>$sqlite?"STRFTIME('%s',$field)":"UNIX_TIMESTAMP($field)";
    $cutoff=$sqlite?"DATETIME(?,'unixepoch')":"FROM_UNIXTIME(?)";
    $filter=$ids?'r.id IN ('.implode(',',array_fill(0,count($ids),'?')).')'
        :"(r.updated_at >= $cutoff OR r.status IN ('approved','queued','paused','executing'))";
    $imageFields=$native['join']?',g.asset_id,g.conversation_id AS image_chat':'';
    $sql="SELECT r.id,r.capability_key,r.source_kind,r.source_key,r.status,r.lease_expires_at,r.current_action_id,r.last_error_class,
        {$native['id']} AS specialist,{$native['config']} AS config_json,
        ".$time('r.created_at')." AS created_epoch,".$time('r.updated_at')." AS changed_epoch$imageFields,
        a.status AS action_state,a.id AS action_id,a.result_json,a.attempt_count,
        (SELECT CASE WHEN p.status='completed' THEN p.result_json END FROM agent_workflow_receipts p
            WHERE p.owner_user_id=r.owner_user_id AND p.run_id=r.id AND p.action_id=a.id
            AND p.attempt_no=a.attempt_count AND p.executor='cloud' ORDER BY p.id DESC LIMIT 1) AS receipt
        FROM agent_workflow_runs r {$native['join']}
        LEFT JOIN agent_workflow_actions a ON a.owner_user_id=r.owner_user_id AND a.run_id=r.id AND a.sequence_no=1
            AND a.execution_target='cloud' AND a.capability_key=r.capability_key
        WHERE r.owner_user_id=? AND CAST(COALESCE(r.agent_id,0) AS CHAR)=?
            AND r.execution_target='cloud' AND {$native['scope']} AND CAST({$native['cid']} AS CHAR)=? AND $filter
        ORDER BY r.updated_at DESC,r.id DESC LIMIT 97";
    try{
        $q=$db->prepare($sql);
        $q->execute([$scope[0],(string)$scope[1],(string)$scope[2],...($ids?:[$since])]);
        $rows=$q->fetchAll(PDO::FETCH_ASSOC);
    }catch(PDOException $error){
        if(!$images||!$native['join'])throw $error;
        $issues[]='image_history';
        return vp3_prod_run_rows_v1($db,$scope,$since,$ids,$issues,false);
    }
    if(count($rows)>96){array_pop($rows);$issues[]='workflow_limit';}
    return $rows;
}

/** Read one additional, bounded batch of exact referenced parents. No matching by title, time or proximity. */
function vp3_prod_workflows_v1(PDO $db,array $live,array $scope,array $policy,array $grants,array $epochs,int $since,int $now,array &$issues):array
{
    $out=$parents=[];
    for($pass=0;$pass<=1;$pass++){
        $ids=array_keys(array_diff_key($parents,$out));
        if($pass&&!$ids)break;
        if(count($ids)>96){$issues[]='workflow_limit';$ids=array_slice($ids,0,96);}
        foreach(vp3_prod_run_rows_v1($db,$scope,$since,$ids,$issues) as $row){
            $role=$row['specialist'];
            if(!isset($epochs[$role]))continue;
            $id=(int)$row['id'];$start=(int)$row['created_epoch'];$at=(int)$row['changed_epoch'];
            $goal=json_decode((string)$row['config_json'],true,32);
            if(!is_array($goal)||$id<1||$start<1||$at<$start){$issues[]='workflow_data';continue;}
            if($role!=='ob1'&&($goal['_specialist_management']??null)!==vp3_specialist_runtime_stamp_v1($grants[$role]))continue;
            $native=$row['source_kind'];
            if($native==='agent_initiative'){
                if(($goal['binding']??null)!==$policy)continue;
                $guard=$goal['_role_guard_v3']??null;
                if(($guard['role']??null)!==$role||$guard!==vp3_role_guard_v3($live,$goal,$row['capability_key']))continue;
            }elseif($native==='image_generation'&&(int)$row['image_chat']!==$scope[2])continue;
            $result=json_decode((string)$row['result_json'],true,32);
            $proof=$row['status']==='completed'&&$row['action_state']==='completed'&&is_array($result)
                &&$row['result_json']===$row['receipt'];
            $state=vp3_top_of_mind_state_v1($row,['id'=>$row['action_id'],'status'=>$row['action_state'],'result_json'=>$row['result_json']],
                $proof?['status'=>'completed','result_json'=>$row['receipt']]:null,$proof?$result:[],$now);
            if($proof&&$native!=='agent_initiative')$state='unverified';
            if($proof&&$native==='image_generation'&&($result['effect_state']??null)==='image_saved'
                &&($result['generation_id']??null)===$row['source_key']&&(int)$row['asset_id']>0
                &&($result['asset_id']??null)===(int)$row['asset_id'])$state='completed';
            if($proof&&$native==='coding_canvas'&&!empty($result['canvas_id'])&&(int)($result['canvas_revision']??0)>0
                &&($goal['canvas_id']??null)===$result['canvas_id'])$state='completed';
            if($state==='unverified'&&(!$proof||($result['effect_state']??null)!=='idle'))$issues[]='workflow_proof';
            $plan=$row['capability_key']==='initiative.plan';
            $parent=$goal['ob1_assessment_run_id']??0;
            if(!is_int($parent)||$parent<1||$parent>=$id||$plan)$parent=0;
            if($parent)$parents[$parent]=true;
            $primary=$goal['primary']??null;
            $revision=is_string($primary)?($goal['sources'][$primary]??null):null;
            $context=[];
            if($native==='coding_canvas'&&is_string($goal['canvas_id']??null))
                $context['project']=vp3_prod_id_v1($scope,'canvas',$goal['canvas_id']);
            if(is_string($revision)&&preg_match('/^[0-9a-f]{64}$/D',$revision)){
                $context=['project'=>vp3_prod_id_v1($scope,'project',$primary),
                    'source'=>vp3_prod_id_v1($scope,'source',vp3_role_hash_v3([$scope,$primary,$revision]))];
                if(vp3_initiative_result_ref_v1($primary))$parents[(int)substr($primary,18)]=true;
            }
            $out[$id]=compact('role','start','at','goal','state','native','plan','parent','context')
                +['linked_only'=>(bool)$pass,'result'=>$proof?$result:[],'attempts'=>(int)$row['attempt_count']];
        }
    }
    return $out;
}

/** A reusable artifact must be the exact research revision actually included by the consumer. */
function vp3_prod_predecessor_v1(array $runs,int $id):?int
{
    $goal=$runs[$id]['goal'];
    $ref=$goal['primary']??null;
    if(!vp3_initiative_result_ref_v1($ref)||!vp3_initiative_result_inputs_v1($goal['tool']??''))return null;
    $prior=(int)substr($ref,18);
    $producer=$runs[$prior]??null;
    if(!$producer||$prior>=$id||$producer['role']===$runs[$id]['role']
        ||!in_array($producer['state'],['completed','ready_to_report','waiting_owner'],true))return null;
    $source=$producer['goal'];$work=$producer['result']['initiative_tool_result']??null;
    if(!is_array($work)||!isset(vp3_initiative_result_producers_v1()[$source['tool']??''])
        ||($work['draft']??null)!==$producer['result']['initiative_draft'])return null;
    $artifact=vp3_initiative_research_artifact_v1($work);
    if(!$artifact)return null;
    $revision=hash('sha256',json_encode([$ref,$source['tool'],$source['sources'],$artifact],JSON_THROW_ON_ERROR));
    return ($goal['sources'][$ref]??null)===$revision?$prior:null;
}

function vp3_prod_work_events_v1(PDO $db,array $live,array $scope,array $runs,array $epochs,array &$issues):array
{
    $events=$admissions=$posts=$advisors=[];
    $revision=vp3_review_rules_v8($db,$live,$scope[1])['revision']??'unavailable';
    $fences=[];
    foreach($epochs as $role=>$epoch)$fences[$role]=hash('sha256',$epoch.':'.$revision);
    foreach($runs as $plan=>$row){
        if(!$row['plan']||$row['state']!=='assessed'||$row['role']!=='ob1')continue;
        $proof=$row['result'];$reviews=$proof['role_reviews_v8']??[];
        if(!is_array($reviews))continue;
        $links=[];
        foreach(is_array($proof['ob1_assignment_run_ids']??null)?$proof['ob1_assignment_run_ids']:[] as $child){
            if(!is_int($child)||($runs[$child]['parent']??null)!==$plan)continue;
            $links[$runs[$child]['role']][$child]=$runs[$child]['context'];
        }
        // A typed idea marked queued is not enough by itself. Match it
        // to the admitted child by tool, references, revisions and intent.
        $ideas=[];
        if(!$row['linked_only']&&$links&&is_array($proof['initiative_tool_result']??null)){
            $toolResult=vp3_initiative_brainstorm_tool_result_v1($proof['initiative_tool_result']);
            foreach($toolResult['output']['opportunities']??[] as $idea){
                if($idea['status']==='queued')$ideas[$idea['id']]=true;
            }
        }
        foreach(vp3_review_safe_v8($reviews) as $role=>$review){
            if(($fences[$role]??null)!==$review['fence'])continue;
            $comparison=$review['comparison']??null;
            $advisor=$comparison['advisor']??null;
            if($advisor!==null&&($fences[$advisor]??null)!==$comparison['authority'])continue;
            $id=vp3_prod_id_v1($scope,'review',(string)$plan,$role);
            $event=['id'=>$id,'kind'=>'review','role'=>$role,'run'=>$plan,'at'=>$row['at'],'start'=>$row['start'],
                'status'=>$review['outcome'],'count'=>$review['assigned_count'],
                'validated'=>isset($review['depth'],$review['inspection'],$review['comparison'])];
            foreach(['source','project'] as $key){
                $value=$review['review_'.$key]??null;
                if(is_string($value)&&preg_match('/^[a-f0-9]{24}$/D',$value))$event[$key]=$value;
            }
            if(isset($review['next']))$event['next']=$review['next'];
            if($review['outcome']==='queued'&&isset($links[$role])){
                foreach($links[$role] as $child=>$context){
                    $admissions[$child]=$id;
                    $goal=$runs[$child]['goal'];
                    if(!$ideas||!$context||!is_string($goal['focus']??null))continue;
                    $key=vp3_initiative_brainstorm_identity_v1($goal['tool'],$goal['primary'],$goal['sources'],$goal['focus']);
                    if(!isset($ideas[$key]))continue;
                    $ideaId=vp3_prod_id_v1($scope,'admitted_idea',$key);
                    $events[$ideaId]=['id'=>$ideaId,'kind'=>'opportunity','status'=>'assigned','role'=>$role,
                        'parent'=>$id,'link'=>vp3_prod_id_v1($scope,'assignment',(string)$child),
                        'run'=>$plan,'at'=>$row['at'],'start'=>$row['start']]+$context;
                }
                // Never pick one arbitrary project out of several.
                if(count($links[$role])===1&&!isset($event['source'])&&!isset($event['project']))$event+=reset($links[$role]);
            }
            if($row['linked_only'])continue;
            $events[$id]=$event;
            if($advisor===null||($comparison['outcome']==='changed'&&$comparison['solo']===$review['next']))continue;
            $cid=vp3_prod_id_v1($scope,'comparison',(string)$plan,$role,$advisor);
            $events[$cid]=['id'=>$cid,'kind'=>'comparison','from'=>$advisor,'role'=>$role,'parent'=>$id,
                'run'=>$plan,'at'=>$row['at'],'original'=>$comparison['solo'],'next'=>$review['next'],
                'status'=>$comparison['outcome'],'reason'=>$comparison['effect']]+array_intersect_key($event,['source'=>true,'project'=>true]);
            // Never grant every job of a role the same peer. Verify both
            // the admitted run and its exact primary revision before credit.
            $advised=$review['advised_child']??null;
            if($role!=='ob1'&&$advisor!=='ob1'&&is_int($advised)&&isset($event['source'],$review['review_source'])
                &&($links[$role][$advised]['source']??null)===$review['review_source']
                &&($admissions[$advised]??null)===$id){
                $events[$cid]['advised_child']=$advised;
                $advisors[$advised]=$advisor;
            }
            if(is_string($comparison['link']??null)&&preg_match('/^[a-f0-9]{24}$/D',$comparison['link']))$events[$cid]['link']=$comparison['link'];
        }
    }
    foreach($runs as $run=>$row){
        if($row['linked_only'])continue;
        $id=vp3_prod_id_v1($scope,'assignment',(string)$run);
        $status=match($row['state']){
            'working'=>'running','assessed','ready_to_report','waiting_owner'=>'completed',
            'unverified'=>($row['result']['effect_state']??null)==='idle'?'no_action':'unverified',
            default=>$row['state'],
        };
        $base=['run'=>$run,'role'=>$row['role'],'start'=>$row['start'],'at'=>$row['at']]+$row['context'];
        $events[$id]=['id'=>$id,'kind'=>'assignment','status'=>$status,'attempts'=>$row['attempts']??0]+$base;
        $goal=$row['goal']??[];
        if(($goal['tool']??null)==='work.prepare_private'&&isset($goal['ob1_assessment_run_id'])
            &&is_string($goal['focus']??null)&&($goal['report']??null)===false&&isset($base['source'])){
            require_once __DIR__.'/agent-idea-intent-v8.php';
            $events[$id]['objective']=vp3_prod_id_v1($scope,'retry',$base['source'],vp3_idea_intent_v8($goal['focus'])['key']);
        }
        if(isset($admissions[$run]))$events[$id]['assessment']=$row['parent'];
        if($status==='completed'&&!$row['plan']){
            $delivery=$row['result']['initiative_delivery']??null;
            if(in_array($delivery,['private','pending','withheld'],true))$events[$id]['delivery']=$delivery;
            if(function_exists('vp3_agent_protocol_reason_v1')&&($reason=vp3_agent_protocol_reason_v1($row['result'])))
                $events[$id]['reason']=$reason;
        }
        if(in_array($status,['queued','running','paused','interrupted'],true))$events[$id]['active']=true;
        if(isset($admissions[$run]))$events[$id]['parent']=$admissions[$run];
        if($status!=='completed'||$row['plan'])continue;
        $result=$row['result'];
        $tool=$row['goal']['tool']??'';
        $output=$result['initiative_tool_result']['output']??[];
        $type=match(true){
            $row['native']==='image_generation'=>'image',
            $row['native']==='coding_canvas'=>'canvas',
            $tool==='image.prepare'=>'image_concept',
            $tool==='canvas.prepare'=>'canvas_plan',
            $tool==='gmail.prepare_reply'=>'reply_draft',
            in_array($tool,['topic.research','artist.research'],true)&&($output['status']??null)==='read_complete'=>'research',
            in_array($tool,['brainstorm.explore','curiosity.analyze','coordination.review'],true)=>'report',
            default=>'draft',
        };
        $outcome=vp3_prod_id_v1($scope,'outcome',(string)$run);
        $events[$outcome]=['id'=>$outcome,'kind'=>'outcome','status'=>$type,'parent'=>$id]+$base;
        $contributors=isset($admissions[$run])&&$row['role']!=='ob1'?['ob1']:[];
        if(isset($advisors[$run]))$contributors[]=$advisors[$run];
        $prior=vp3_prod_predecessor_v1($runs,$run);
        if($prior!==null){
            $contributors[]=$runs[$prior]['role'];
            $events[$outcome]['link']=vp3_prod_id_v1($scope,'outcome',(string)$prior);
        }
        if($contributors)$events[$outcome]['contributors']=array_values(array_unique($contributors));
        if($row['attempts']>1){
            $recovery=vp3_prod_id_v1($scope,'recovery',(string)$run);
            $events[$recovery]=['id'=>$recovery,'kind'=>'progress','status'=>'recovered','parent'=>$id]+$base;
        }
        $message=match($row['native']){
            'coding_canvas'=>(int)($result['canvas_message_id']??0),
            'agent_initiative'=>($result['initiative_delivery']??null)==='delivered'?(int)($result['initiative_message_id']??0):0,
            default=>0,
        };
        if($message>0)$posts[$message]=['parent'=>$outcome]+$base;
    }
    try{$events+=vp3_prod_posts_v1($db,$scope,$posts);}
    catch(Throwable $error){$issues[]='post_history';}
    return $events;
}

/** A post needs an existing assistant message in the same private conversation.
 * Delivery or notification success is a separate measure. */
function vp3_prod_posts_v1(PDO $db,array $scope,array $posts):array
{
    if(!$posts)return [];
    $slots=implode(',',array_fill(0,count($posts),'?'));
    $bound=schema_metadata_column_exists($db,'chat_conversations','user_agent_id');
    $guard=$bound?' AND COALESCE(c.user_agent_id,0)=CAST(? AS SIGNED)':'';
    // Chat uses UTC independently of the SQL session time zone.
    $q=$db->prepare("SELECT m.id,m.created_at AS posted FROM chat_messages m JOIN chat_conversations c ON c.id=m.conversation_id
        WHERE c.user_id=? AND c.id=? $guard AND m.id IN ($slots) AND m.role='assistant' AND m.user_id IS NULL");
    $q->execute([$scope[0],$scope[2],...($bound?[$scope[1]]:[]),...array_keys($posts)]);
    $events=[];
    foreach($q as $row){
        $message=(int)$row['id'];$id=vp3_prod_id_v1($scope,'post',(string)$message);
        $events[$id]=['id'=>$id,'kind'=>'post','status'=>'posted','message'=>$message,
            'at'=>strtotime((string)$row['posted'].' UTC')?:$posts[$message]['at']]+$posts[$message];
    }
    return $events;
}

/** Only live, authority-matched decisions. The opportunities projection
 * expires or defers a decision when its native board action changes it. */
function vp3_prod_owner_events_v1(PDO $db,array $live,array $scope,array $grants,array $epochs,int $now,array &$issues):array
{
    $rows=vp3_owner_rows_v6($db,$scope,$now,limit:513);
    if(count($rows)>512){array_pop($rows);$issues[]='owner_limit';}
    $eligible=[];
    foreach($rows as $row){
        $role=$row['role_id'];
        if(!isset($epochs[$role])||!vp3_owner_visible_v6($live,$row,$grants,$epochs))continue;
        if(!in_array($row['kind'],['work','report','opportunity','ob1_adjustment'],true))continue;
        if(vp3_owner_key_v6($scope,$role,$row['kind'],$row['report_id'])!==$row['decision_id'])continue;
        $eligible[$row['decision_id']]=$row;
    }
    if(!$eligible)return [];
    $slots=implode(',',array_fill(0,count($eligible),'?'));
    $keys=array_keys($eligible);
    $sources=$posts=$parents=$events=[];
    if(vp3_owner_evidence_ready_v8($db)){
        $q=$db->prepare("SELECT decision_id,fact FROM vp3_owner_evidence_v8 WHERE decision_id IN ($slots) AND primary_fact=1");
        $q->execute($keys);
        foreach($q as $item)$sources[$item['decision_id']]=vp3_prod_id_v1($scope,'source',$item['fact']);
    }else $issues[]='owner_evidence';
    foreach($eligible as $key=>$row){
        $role=$row['role_id'];$run=(int)$row['run_id'];
        $opportunity=$row['kind']==='opportunity';
        $kind=$opportunity?'opportunity':'decision';
        $id=vp3_prod_id_v1($scope,$kind,$key);
        $parents[$key]=$id;
        $held=vp3_owner_hold_v6($row,$now);
        $priority=vp3_owner_importance_v6($row['owner_priority']?:$row['importance']);
        $status=$opportunity?match($held){
            '','private'=>'open','deferred'=>'deferred',default=>'closed',
        }:(in_array($held,['','private'],true)?'private':'held');
        $base=['role'=>$role,'at'=>(int)$row['changed_epoch'],'start'=>(int)$row['created_epoch'],
            'priority'=>$priority,'project'=>vp3_prod_id_v1($scope,'topic',$row['topic'])];
        if($run>0)$base['run']=$run;
        if(isset($sources[$key]))$base['source']=$sources[$key];
        $events[$id]=compact('id','kind','status')+$base;
        if($status==='open')$events[$id]['active']=true;
        if($row['kind']==='work'&&$run>0)$events[$id]['parent']=vp3_prod_id_v1($scope,'assignment',(string)$run);
        if(($message=(int)$row['message_id'])>0)$posts[$message]=['parent'=>$id]+$base;
    }
    try{
        foreach(vp3_prod_posts_v1($db,$scope,$posts) as $id=>$post){
            $events[$id]=$post;
            $parent=$post['parent'];
            if($events[$parent]['kind']==='decision')$events[$parent]['status']='posted';
            $events[$parent]['message']=$post['message'];
        }
    }catch(Throwable $error){$issues[]='post_history';}
    $actions=['useful'=>'useful','unhelpful'=>'unhelpful','correct'=>'corrected','accept'=>'accepted',
        'decline'=>'declined','dismiss'=>'dismissed','snooze'=>'deferred','performed'=>'performed'];
    $q=$db->prepare("SELECT decision_id,version_no,action_name,observed_epoch FROM vp3_owner_feedback_v6
        WHERE decision_id IN ($slots) ORDER BY observed_epoch DESC,decision_id,version_no DESC LIMIT 257");
    $q->execute($keys);$seen=0;
    foreach($q as $feedback){
        if(++$seen>256){$issues[]='owner_limit';break;}
        $key=$feedback['decision_id'];$action=$feedback['action_name'];
        if(!isset($actions[$action])||(int)$feedback['version_no']>(int)$eligible[$key]['version_no'])continue;
        $id=vp3_prod_id_v1($scope,'feedback',$key,(string)$feedback['version_no']);
        $parent=$parents[$key];
        $events[$id]=['id'=>$id,'kind'=>'feedback','parent'=>$parent,'status'=>$actions[$action],
            'at'=>(int)$feedback['observed_epoch']]+array_intersect_key($events[$parent],array_flip(['role','project','source','run']));
    }
    return $events;
}

/** One ledger attempt, one event. Never divide one shared planner call by 28.
 * Unknown token counts or non-USD costs remain absent, not estimated as zero. */
function vp3_prod_usage_v1(PDO $db,array $scope,array $runs,array $epochs,int $since,int $now,array &$issues):array
{
    $q=$db->prepare("SELECT id,run_id,specialist_key,service_key,service_job_key,service_status,usage_known,
        total_tokens,cost_currency,estimated_cost_micros,created_at FROM ai_execution_ledger
        WHERE user_id=? AND CAST(COALESCE(agent_id,0) AS CHAR)=? AND conversation_id=?
        AND source IN ('user_provider','vp3_cloud','homeserver_local')
        AND (run_id>0 OR specialist_key<>'') AND created_at>=? AND created_at<=?
        ORDER BY created_at DESC,id DESC LIMIT 257");
    $q->execute([$scope[0],(string)$scope[1],$scope[2],gmdate('Y-m-d H:i:s',$since),gmdate('Y-m-d H:i:s',$now)]);
    $events=[];$seen=0;
    foreach($q as $entry){
        if(++$seen>256){$issues[]='usage_limit';break;}
        $run=(int)$entry['run_id'];
        $role=$entry['specialist_key']??'';
        if($run>0){
            if(!isset($runs[$run]))continue;
            if($entry['service_key']==='initiative'&&$entry['service_job_key']!==hash('sha256','run:'.$run))continue;
            if($role!==''&&$role!==$runs[$run]['role'])continue;
            $role=$runs[$run]['role'];
        }
        if(!isset($epochs[$role]))continue;
        $status=$entry['service_status'];
        if(!in_array($status,['completed','failed','pending','rejected','unknown','legacy'],true))$status='unknown';
        $at=vp3_specialist_task_epoch_v1($entry['created_at']);
        if($at<=0){$issues[]='usage_data';continue;}
        $id=vp3_prod_id_v1($scope,'usage',(string)$entry['id']);
        $event=compact('id','role','at','status')+['kind'=>'usage','count'=>1,'measured'=>0];
        if($run>0)$event+=['run'=>$run,'parent'=>vp3_prod_id_v1($scope,'assignment',(string)$run)];
        if((int)$entry['usage_known']===1&&$entry['total_tokens']!==null){
            $event['tokens']=max(0,(int)$entry['total_tokens']);
            $event['measured']=1;
        }
        if($entry['cost_currency']==='USD'&&$entry['estimated_cost_micros']!==null)
            $event['value']=max(0,(int)$entry['estimated_cost_micros']);
        $events[$id]=$event;
    }
    return $events;
}
