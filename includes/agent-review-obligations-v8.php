<?php
declare(strict_types=1);

require_once __DIR__.'/agent-review-access-v8.php';
require_once __DIR__.'/agent-owner-decisions-v6.php';

/**
 * Only repeatable, read-only planner assignments use this admission rule.
 * Native write tools, follow-ups, explicitly private Office entries and owner
 * continuations retain their own idempotency keys and approval requirements.
 */
function vp3_review_identity_v8(array $goal):?string
{
    $tool=$goal['tool']??'';
    if(!in_array($tool,['work.prepare_private','calendar.read','tasks.read','reminders.read','tasks.lists.read'],true)
        ||!isset($goal['_role_guard_v3']['digest'],$goal['primary'],$goal['sources'],$goal['focus'])
        ||!is_string($goal['focus'])||!is_array($goal['sources'])||!isset($goal['sources'][$goal['primary']])
        ||!is_bool($goal['report']??null)||!preg_match('/\A(?:calendar:event|task|task-list|reminder):[1-9]\d*(?:@\d{8}T\d{6}Z)?\z/D',$goal['primary'])
        ||array_intersect(['followup','followthrough','opportunity_lane','office_entry','coordination_route','coordination_work','owner_continuation'],array_keys($goal)))return null;
    $sources=$goal['sources'];$canonical=$goal['canonical_sources']??[];$capabilities=$goal['capability_sources']??[];
    ksort($sources);ksort($canonical);ksort($capabilities);
    $purpose=mb_strtolower(trim(preg_replace('/\s+/u',' ',$goal['focus'])));
    if($tool==='work.prepare_private'&&isset($goal['ob1_assessment_run_id'])){
        require_once __DIR__.'/agent-idea-intent-v8.php';
        $purpose=vp3_idea_intent_v8($purpose)['key'];
    }
    // The same preparation may support a separate, explicitly requested report.
    return vp3_role_hash_v3(['preparation-v8',$goal['binding'],$goal['_role_guard_v3']['digest'],
        $tool,$goal['primary'],$purpose,$sources,$canonical,$capabilities]);
}

function vp3_review_obligation_v8(PDO $db,array $scope,string $identity):?array
{
    $q=$db->prepare("SELECT * FROM vp3_role_journal_v3 WHERE ".VP3_ROLE_WHERE_V3."
        AND kind='obligation' AND evidence=? ORDER BY id DESC LIMIT 1");
    $q->execute([...$scope,$identity]);
    return $q->fetch(PDO::FETCH_ASSOC)?:null;
}

/** One native run, its actual attempt and its matching Cloud receipt. */
function vp3_review_proof_v8(PDO $db,array $scope,int $run):?array
{
    $q=$db->prepare("SELECT r.id AS run_id,r.goal,r.status,r.completed_at,a.id AS action_id,a.result_json,
        p.id AS receipt_id,p.result_json AS proof FROM agent_workflow_runs r
        LEFT JOIN agent_workflow_actions a ON a.run_id=r.id AND a.owner_user_id=r.owner_user_id
          AND a.sequence_no=1 AND a.capability_key='initiative.prepare' AND a.action_key='initiative.prepare'
          AND a.execution_target='cloud' AND a.status='completed'
        LEFT JOIN agent_workflow_receipts p ON p.run_id=r.id AND p.owner_user_id=r.owner_user_id
          AND p.action_id=a.id AND p.attempt_no=a.attempt_count AND p.status='completed' AND p.executor='cloud'
        WHERE r.owner_user_id=? AND COALESCE(r.agent_id,0)=CAST(? AS SIGNED) AND r.id=? AND r.source_kind='agent_initiative'
          AND r.capability_key='initiative.prepare' ORDER BY p.id DESC LIMIT 1");
    $q->execute([$scope[0],$scope[1],$run]);
    $row=$q->fetch(PDO::FETCH_ASSOC);
    if(!$row)return null;
    $row['goal']=json_decode($row['goal'],true,64,JSON_THROW_ON_ERROR);
    $row['result']=null;
    if($row['status']==='completed'&&$row['receipt_id']&&is_string($row['result_json'])&&$row['result_json']===$row['proof']){
        $result=json_decode($row['result_json'],true,64,JSON_THROW_ON_ERROR);
        if(($result['effect_state']??'')==='private_draft_ready'&&is_string($result['initiative_draft']??null)
            &&trim($result['initiative_draft'])!=='')$row['result']=$result;
    }
    return $row;
}

/** Called inside the planner's owner transaction. The journal stores references only. */
function vp3_review_bind_v8(PDO $db,array $user,array $goal,string $identity,int $run,int $now,?array $preparation=null):array
{
    $scope=vp3_role_scope_v3($user,$goal['binding']);
    $role=$goal['_role_guard_v3']['role'];
    $status=$goal['report']?'pending':'private';
    if($goal['report']&&$preparation!==null&&!$preparation['report']&&$goal['tool']==='work.prepare_private'
        &&$role==='planning'&&str_starts_with($goal['primary'],'calendar:event:')&&count($goal['sources'])===1
        &&!vp3_initiative_proactive_specialist_v1($preparation))$status='summary_due';
    if($goal['report']&&$role==='tasks'&&vp3_review_task_source_v8($goal))$status='summary_due';
    $key=vp3_role_record_v3($db,$scope,$role,'obligation',$identity,$goal['_role_guard_v3']['digest'],
        $identity,$status,1,$now,$now,0,$run);
    // A private request never downgrades a report already owed. A replacement
    // updates the preparation pointer without moving the original request date.
    if($goal['report']){
        $db->prepare("UPDATE vp3_role_journal_v3 SET status=?,
            item_count=item_count+CASE WHEN run_id<>? THEN 1 ELSE 0 END,run_id=?,observed_epoch=?
            WHERE entry_key=? AND status IN ('private','pending','summary_due','rule_hold') AND message_id=0 AND (run_id<>? OR status='private' OR (status IN ('pending','rule_hold') AND ?='summary_due'))")
            ->execute([$status,$run,$run,$now,$key,$run,$status]);
    }
    return vp3_review_obligation_v8($db,$scope,$identity);
}

/** Reuse work under the original scope only. Neither existence nor completion proves a response. */
function vp3_review_admission_v8(PDO $db,array $user,array $goal,string $identity,string $legacy,?int &$answer):?string
{
    $scope=vp3_role_scope_v3($user,$goal['binding']);$now=time();
    $duty=vp3_review_obligation_v8($db,$scope,$identity);
    $previous=(int)($duty['run_id']??0);
    if(!$previous){
        $q=$db->prepare('SELECT id FROM agent_workflow_runs WHERE owner_user_id=? AND dedupe_key=?');
        $q->execute([$scope[0],$legacy]);$previous=(int)$q->fetchColumn();
    }
    if($previous){
        $row=vp3_review_proof_v8($db,$scope,$previous);
        if(!$row||vp3_review_identity_v8($row['goal'])!==$identity){
            if($duty)throw new RuntimeException('Saved preparation changed.',409);
            $previous=0; // A different purpose shared the legacy key.
        }else{
            $duty=vp3_review_bind_v8($db,$user,$goal,$identity,$previous,$now,$row['goal']);
            if($duty['status']==='withdrawn')return null;
            $result=$row['result'];
            $mid=(int)$duty['message_id']?: (int)($result['initiative_message_id']??0);
            if($mid>0){
                $claim=vp3_initiative_principal_v1($db,$user,$scope[1]);
                require_once __DIR__.'/agent-initiative-followthrough-v1.php';
                try{$post=vp3_initiative_followthrough_load_v1($db,$user,$claim,$scope[2],$mid);}
                catch(RuntimeException $error){
                    if($error instanceof PDOException||!in_array($error->getCode(),[403,404,409,410],true))throw $error;
                    // A withdrawn result cannot trigger a replacement post or abort unrelated jobs.
                    return null;
                }
                if((int)$post['run']['id']!==$previous||!$result)return null;
                vp3_review_answer_v8($db,$user,$row['goal'],$previous,$mid);
                $answer=$mid;
                return null;
            }
            if(!in_array($row['status'],['failed','expired','completed'],true))return null;
            if($row['status']==='completed'){
                if(!$result||!in_array($result['initiative_delivery']??'',['private','pending'],true))return null;
                $finished=vp3_initiative_sql_timestamp_v1($row['completed_at']);
                if($finished>0&&$finished>$now-86400)return null;
            }
            // The workflow already has its own retries. Bound fresh generations
            // per evidence revision and respect the original private request.
            if(!$goal['report']||(int)$duty['item_count']>=3)return null;
        }
    }
    return vp3_role_hash_v3(['prepare-v8',$identity,$previous]);
}

function vp3_review_answer_v8(PDO $db,array $user,array $goal,int $run,int $mid):void
{
    $identity=vp3_review_identity_v8($goal);
    if(!$identity||!vp3_role_ready_v3($db))return;
    $scope=vp3_role_scope_v3($user,$goal['binding']);
    $q=$db->prepare("UPDATE vp3_role_journal_v3 SET status='answered',message_id=?,observed_epoch=?
        WHERE ".VP3_ROLE_WHERE_V3." AND kind='obligation' AND evidence=? AND run_id=? AND message_id=0 AND status IN ('pending','summary_due')");
    $q->execute([$mid,time(),...$scope,$identity,$run]);
}

/**
 * An answer based on an earlier private run has its own proof. Keep the
 * private action and the matching worker receipt byte-for-byte unchanged.
 * Only expose the public projection to reply, voice and notification readers.
 */
function vp3_review_summary_proof_v8(PDO $db,array $scope,int $run,int $message,string $body,array $result):bool
{
    if(($result['initiative_delivery']??'')!=='private'||!in_array($result['initiative_delivery_reason']??'',['private','specialist_report'],true)
        ||!empty($result['initiative_message_id'])||!vp3_role_ready_v3($db))return false;
    $q=$db->prepare("SELECT entry_key,authority,evidence,role_id FROM vp3_role_journal_v3 WHERE ".VP3_ROLE_WHERE_V3."
        AND run_id=? AND message_id=? AND kind='obligation' AND status='answered'");
    $q->execute([...$scope,$run,$message]);$duty=$q->fetch(PDO::FETCH_ASSOC);
    if(!$duty)return false;
    if(!in_array($duty['role_id'],['planning','tasks'],true)
        ||($duty['role_id']==='tasks')!==($result['initiative_delivery_reason']==='specialist_report'))return false;
    $key=vp3_role_hash_v3([$scope,$duty['role_id'],'summary',$duty['entry_key'],$duty['authority']]);
    $q=$db->prepare("SELECT 1 FROM vp3_role_journal_v3 WHERE ".VP3_ROLE_WHERE_V3."
        AND entry_key=? AND kind='summary' AND status='published' AND run_id=? AND message_id=? AND evidence=?");
    $q->execute([...$scope,$key,$run,$message,vp3_role_hash_v3([$duty['evidence'],$result['initiative_draft']??null,$body])]);
    return (bool)$q->fetchColumn();
}

/** Calendar summaries may only use a private draft and its optional
 * continuity guard. The guard is re-read before posting any summary. */
function vp3_review_calendar_draft_v8(array $result):bool
{
    $work=$result['initiative_tool_result']??null;
    if(!is_array($work)||!is_string($work['draft']??null)||$work['draft']!==($result['initiative_draft']??null)
        ||array_diff_key($work,['draft'=>true,'preparation_history_revision'=>true]))return false;
    if(!array_key_exists('preparation_history_revision',$work))return true;
    return is_string($work['preparation_history_revision'])
        &&preg_match('/\A[a-f0-9]{64}\z/D',$work['preparation_history_revision'])===1;
}

function vp3_review_task_source_v8(array $goal):bool
{
    $ref=$goal['primary']??'';
    return is_string($ref)&&preg_match('/\Atask:[1-9]\d*\z/D',$ref)===1
        &&($goal['capability_sources'][$ref]??null)==='tasks.read'
        &&in_array($goal['tool']??null,['work.prepare_private','tasks.read'],true)
        &&count($goal['sources']??[])===1&&isset($goal['sources'][$ref])&&vp3_review_identity_v8($goal)!==null;
}

/** Project only the verified native title, status and deadline. A private
 * analysis, note, recommendation or model response is never the message. */
function vp3_review_task_summary_v8(PDO $db,array $live,array $scope,array $item):?string
{
    if(($item['kind']??'')!=='task'||($item['office_tool']??'')!=='tasks.read'
        ||empty($item['title'])||!in_array($item['task_status']??null,['open','waiting','in_progress'],true))return null;
    $attention=$item['task_attention']??[];
    $triggers=array_filter([!empty($attention['waiting'])?'waiting_owner':null,
        ($attention['deadline']??null)==='overdue'?'overdue':null,
        in_array($attention['deadline']??null,['due_today','due_soon'],true)?'due_soon':null]);
    require_once __DIR__.'/agent-coordination-rules-v1.php';
    $route=vp3_coordination_route_v1(vp3_coordination_rules_v1($db,$live,$scope[1]),'tasks',$triggers);
    if(!in_array($route['action'],['ask','report'],true))return null;
    $status=match($item['task_status']){'waiting'=>'waiting','in_progress'=>'in progress',default=>'open'};
    $due=match($attention['deadline']??null){'overdue'=>' and overdue','due_today'=>' and due today','due_soon'=>' and due soon',default=>''};
    return '“'.mb_substr($item['title'],0,160).'” is '.$status.$due.'.';
}

/** Recheck the original authority and the current rule before any summary. */
function vp3_review_recover_v8(PDO $db,array $user,array $policy):bool
{
    if(!vp3_role_ready_v3($db)||!vp3_owner_ready_v6($db))return false;
    $scope=vp3_role_scope_v3($user,$policy);
    $q=$db->prepare("SELECT j.id FROM vp3_role_journal_v3 j JOIN agent_workflow_runs r
        ON r.id=j.run_id AND r.owner_user_id=j.owner_id AND COALESCE(r.agent_id,0)=j.agent_id
        WHERE j.owner_id=? AND j.agent_id=? AND j.chat_id=? AND j.policy_revision=?
        AND j.kind='obligation' AND j.status='summary_due' AND j.role_id IN ('planning','tasks')
        AND j.message_id=0 AND r.status='completed' ORDER BY j.observed_epoch,j.id LIMIT 2");
    $q->execute($scope);$ids=$q->fetchAll(PDO::FETCH_COLUMN);
    if(!$ids)return false;
    require_once __DIR__.'/agent-initiative-followthrough-v1.php';
    return vp3_initiative_followthrough_transaction_v1($db,static function()use($db,$user,$scope,$policy,$ids){
        // SQLite has no FOR UPDATE. Reserve the writer before opening a read snapshot.
        if($db->getAttribute(PDO::ATTR_DRIVER_NAME)==='sqlite'){
            $db->prepare('UPDATE vp3_role_journal_v3 SET id=id WHERE id=? AND owner_id=?')->execute([$ids[0],$scope[0]]);
        }
        vp3_initiative_owner_lock_v1($db,$user);
        $live=vp3_initiative_access_v1($db,$user,$policy);$now=time();
        if(vp3_owner_quiet_v6($db,$scope,$now)['active']||!vp3_initiative_can_report_v1($db,$live,$scope[2]))return false;
        foreach($ids as $id){
            $q=$db->prepare("SELECT * FROM vp3_role_journal_v3 WHERE ".VP3_ROLE_WHERE_V3."
                AND id=? AND kind='obligation' AND status='summary_due' AND message_id=0");
            $q->execute([...$scope,$id]);$duty=$q->fetch(PDO::FETCH_ASSOC);
            if(!$duty)continue;
            $run=(int)$duty['run_id'];$row=vp3_review_proof_v8($db,$scope,$run);
            $goal=$row['goal']??[];$result=$row['result']??[];
            // An unverifiable or expired result remains owed, but cannot occupy a
            // delivery slot every minute. The next admission can replace it.
            $defer=$db->prepare("UPDATE vp3_role_journal_v3 SET observed_epoch=?,status=? WHERE id=? AND status='summary_due'");
            $task=$duty['role_id']==='tasks';
            $permitted=$task
                ?vp3_review_task_source_v8($goal)&&($result['initiative_delivery_reason']??null)==='specialist_report'
                :($goal['tool']??'')==='work.prepare_private'&&$goal['report']===false
                    &&!vp3_initiative_proactive_specialist_v1($goal)&&count($goal['sources'])===1
                    &&str_starts_with($goal['primary'],'calendar:event:')&&vp3_review_calendar_draft_v8($result)
                    &&($result['initiative_delivery_reason']??null)==='private';
            if(!$result||!$permitted||vp3_review_identity_v8($goal)!==$duty['evidence']||$goal['binding']!==$policy
                ||($result['initiative_delivery']??null)!=='private'
                ||!empty($result['initiative_message_id'])||vp3_initiative_sql_timestamp_v1($row['completed_at'])<=$now-86400){
                $defer->execute([$now,'pending',$id]);
                continue;
            }
            $defer->execute([$now,'summary_due',$id]);
            try{
                if(vp3_review_delivery_access_v8($db,$live,$goal,$scope[1],$scope[2])!==$duty['role_id'])continue;
                $evidence=vp3_initiative_work_sources_v1($db,$live,$policy,$goal);
                vp3_initiative_result_current_v1($db,$live,$policy,$goal,$result['initiative_tool_result']??[],$evidence);
                $item=$evidence[$goal['primary']]??[];
                if(!vp3_initiative_suggestion_delivery_ready_v1($db,$live,$goal,$run))continue;
                if($task){
                    $text=vp3_review_task_summary_v8($db,$live,$scope,$item);
                    if($text===null){
                        $defer->execute([$now,'rule_hold',$id]);
                        continue;
                    }
                }else{
                    if(($item['kind']??'')!=='calendar'||empty($item['title'])||empty($item['detail'])||!empty($item['meeting_prep']))continue;
                    $text='Your calendar shows “'.mb_substr($item['title'],0,180).'”. '.mb_substr($item['detail'],0,240);
                }
            }catch(RuntimeException $error){
                if($error instanceof PDOException)throw $error;
                if($error instanceof Vp3InitiativeSourcesChangedV1||$error->getCode()===403){
                    $db->prepare("UPDATE vp3_role_journal_v3 SET status='withdrawn' WHERE id=? AND status='summary_due'")->execute([$id]);
                }elseif(!in_array($error->getCode(),[409,503],true))throw $error;
                continue;
            }
            $mid=vp3_initiative_report_v1($db,$live,$scope[2],$text,$evidence,$run);
            vp3_role_record_v3($db,$scope,$duty['role_id'],'summary',$duty['entry_key'],$duty['authority'],
                vp3_role_hash_v3([$duty['evidence'],$result['initiative_draft'],$text]),'published',1,$now,$now,0,$run,$mid);
            if(!vp3_review_summary_proof_v8($db,$scope,$run,$mid,$text,$result))throw new RuntimeException('Requested answer could not be verified.',409);
            agent_workflow_event_v1400($db,$scope[0],$run,'initiative_reported','completed','completed','system',
                'Verified summary delivered to the linked Chat.',['message_id'=>$mid]);
            return true;
        }
        return false;
    });
}
