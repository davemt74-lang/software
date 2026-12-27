<?php
declare(strict_types=1);

require_once __DIR__.'/agent-owner-decisions-v6.php';
require_once __DIR__.'/agent-specialist-work-cycle-v1.php';
require_once __DIR__.'/private-owner-chat-v1.php';
require_once __DIR__.'/agent-ob1-commitments-v4.php';

/** Only locally verified, closed descriptions cross the owner-facing boundary. */
function vp3_owner_explain_v6(string $reason):string
{
    return match($reason){
        'time_remaining'=>'OB1 checked your travel and setup time. There is still time to prepare.',
        'setup_at_risk'=>'Travel and setup may overlap your appointment. Review the timing.',
        'private_rules'=>'OB1 kept the schedule conflict private under your alert settings.',
        'prepared_work'=>'Review the prepared result in its original conversation.',
        'image_review'=>'Review a proposed image before generating or sharing it.',
        'playlist_review'=>'Consider a listening suggestion. Playback requires its own evidence.',
        'draft_review'=>'Review a proposed reply before sending.',
        'check_in'=>'Check whether a timely follow-up would help.',
        'canvas_review'=>'Review a Canvas proposal before any changes.',
        'opportunity'=>'OB1 reviewed an opportunity. See Opportunities for its current evidence.',
        'buyer_followup'=>'A buyer follow-up needs review.',
        'inbox_priority'=>'OB1 reviewed a priority inbox update.',
        'open_ticket_exception'=>'An open ticket needs attention.',
        'component_conflict'=>'The prototype check found a component conflict.',
        'simulation_fault'=>'A simulation reported a fault.',
        'closed_day_sales_only'=>'OB1 reviewed the last complete day of sales.',
        'recent_authorized_zone_entry'=>'OB1 reviewed an authorized location update.',
        'saved_option_only'=>'OB1 considered a saved option.',
        'authorized_reference_only'=>'OB1 reviewed an authorized reference.',
        'provisional_camera_signal'=>'OB1 reviewed a provisional camera observation.',
        'review_proof'=>'OB1 reviewed the evidence for a delivery.',
        'creative_review'=>'OB1 reviewed a creative result.',
        default=>'OB1 reviewed this finding privately.'
    };
}

function vp3_owner_roles_v6(PDO $db,array $user,array $policy,array $access,int $now,?array $projection=null):array
{
    $scope=vp3_role_scope_v3($user,$policy);
    $cycle=$projection['state']??vp3_specialist_cycle_read_v1($db,$scope[0],$scope[1]);
    $matched=($cycle['binding_revision']??'')===$scope[3];
    $progress=$projection['progress']??vp3_role_progress_v3($db,$user,$policy,$access,$now);
    $roles=[];
    foreach(['ob1'=>[]]+vp3_specialist_catalog_v1() as $id=>$_){
        $entry=$progress[$id]??[];
        $live=$access[$id]??[];
        $row=$matched?($cycle['specialists'][$id]??[]):[];
        $last=0;$next=0;$attempt=0;
        if($id==='ob1'){
            $last=(int)($entry['last_assessment_epoch']??0);
            $state=($entry['report_status']??'')==='unavailable'?'unavailable':($last?'assessed':'awaiting_assessment');
        }elseif(empty($live['allowed'])){
            $state=($live['activity_mode']??'')==='on_request'?'on_request':'paused';
        }elseif(isset($cycle['invalid'][$id])||($entry['report_status']??'')==='unavailable'){
            $state='unavailable';
        }elseif(!$row||$row['stamp']!==vp3_specialist_runtime_stamp_v1($live)){
            $state='awaiting_review';
        }else{
            $attempt=(int)$row['attempt_epoch'];$last=(int)$row['checked_epoch'];
            $next=(int)($row['retry_epoch']?:$row['next_review_epoch']);
            $state=match(true){
                ($row['lease_until']??0)>$now=>'reviewing',
                // The scheduled continuation of a healthy scan is progress.
                $row['coverage']==='limited'&&empty($row['reader_fault'])
                    &&in_array($row['coverage_detail']['pages']??null,['scanning','confirming'],true)=>'limited',
                $row['failures']>0||$row['retry_epoch']>0=>'retrying',
                $row['coverage']==='unavailable'=>'unavailable',
                $row['coverage']==='limited'=>'limited',
                $row['coverage']==='unconfigured'=>'unconfigured',
                $row['coverage']==='queue_only'=>'queue_only',
                !empty($row['handoff'])||!empty($entry['waiting_inspection'])=>'awaiting_ob1',
                !empty($entry['waiting_reports'])=>'awaiting_ob1',
                $next>0&&$next<=$now=>'due',
                !$last=>'awaiting_review',
                $row['found']>0=>'reviewed',
                default=>'quiet'
            };
        }
        $roles[$id]=['state'=>$state,'checked'=>$last,'attempt'=>$attempt,'next'=>$next,
            'reviewed_by_ob1'=>(int)($entry['last_ob1_epoch']??0)];
    }
    $issues=[];
    foreach(vp3_history_view_v8($db,$user,$scope[1],$scope[2],$policy,$access,[],$now,$issues) as $role=>$history){
        // DDD can correlate attempts with the worker and Chat without titles, source text or URLs.
        $fields=array_flip(['id','state','phase','action_id','attempt','failure_code','retry_epoch',
            'created_epoch','updated_epoch','last_engagement_epoch','assignment_reason']);
        $history['rows']=array_map(static fn($task)=>array_intersect_key($task,$fields),$history['rows']);
        $roles[$role]['history']=$history;
    }
    return $roles;
}

/** Join to the exact revision. A superseded, unacknowledged or withdrawn
 * result is not a live opportunity. A read must never start a new inspection. */
function vp3_owner_rows_v6(PDO $db,array $scope,int $now,?string $key=null,int $limit=64):array
{
    $limit=max(1,min(513,$limit));
    $where='d.owner_id=? AND d.agent_id=? AND d.chat_id=? AND d.policy_revision=?';
    $params=$scope;
    if($key!==null){$where.=' AND d.decision_id=?';$params[]=$key;}
    $params[]=$now;
    $schedule=schema_metadata_table_exists($db,'vp3_ob1_decisions_v4');
    $columns=$schedule?'b.disposition,b.callback_state':'NULL AS disposition,NULL AS callback_state';
    $attention=vp3_attention_ready_v8($db);
    $columns.=$attention?',a.disposition AS attention,a.basis AS attention_reason,a.due_epoch AS reconsider_at,a.deadline_epoch AS deadline,a.reviewed_epoch AS attention_reviewed'
        :',NULL AS attention,NULL AS attention_reason,0 AS reconsider_at,0 AS deadline,0 AS attention_reviewed';
    $q=$db->prepare("SELECT d.*,j.entry_key AS verified_entry,$columns
        FROM vp3_owner_decisions_v6 d
        LEFT JOIN vp3_role_journal_v3 j ON d.kind='report' AND j.entry_key=d.report_id
            AND j.role_id=d.role_id AND j.owner_id=d.owner_id AND j.agent_id=d.agent_id AND j.chat_id=d.chat_id
            AND j.policy_revision=d.policy_revision AND j.authority=d.authority AND j.kind='report' AND j.status='verified'
            AND j.superseded_by IS NULL AND j.ob1_epoch>0 AND j.run_id=d.run_id
        ".($schedule?"LEFT JOIN vp3_ob1_decisions_v4 b ON d.kind='ob1_adjustment' AND b.decision_key=d.report_id
            AND b.owner_id=d.owner_id AND b.agent_id=d.agent_id AND b.chat_id=d.chat_id
            AND b.policy_revision=d.policy_revision AND b.authority=d.authority":"")."
        ".($attention?"LEFT JOIN vp3_report_attention_v8 a ON a.decision_id=d.decision_id":"")."
        WHERE $where AND d.expiry_epoch>?
            AND (d.kind<>'report' OR j.entry_key IS NOT NULL)
            AND (d.kind<>'ob1_adjustment' ".($schedule?"OR b.disposition IN ('pending','held','posted')":"").")
        ORDER BY d.changed_epoch DESC,d.decision_id DESC LIMIT $limit");
    $q->execute($params);
    return $q->fetchAll(PDO::FETCH_ASSOC);
}

function vp3_owner_visible_v6(array $user,array $row,array $access,array &$epochs):bool
{
    $id=$row['role_id'];
    if($row['kind']==='ob1_adjustment'){
        if($id!=='ob1'||!in_array($row['disposition'],['pending','held','posted'],true))return false;
        foreach(['tasks','planning','gmail'] as $source)if(empty($access[$source]['allowed']))return false;
        return $row['callback_state']==='none'||!empty($access['operator']['allowed']);
    }
    if($row['kind']==='report'&&!$row['verified_entry'])return false;
    if($id!=='ob1'&&empty($access[$id]['allowed']))return false;
    $epochs[$id]??=vp3_role_epoch_v3($user,$id,$access[$id]??null);
    return hash_equals($epochs[$id],$row['authority']);
}

/** One read model for Orb, Top of Mind and DDD. No browser/device IDs,
 * source content, conversation text, credentials or private instructions. */
function vp3_owner_snapshot_v6(PDO $db,array $user,array $policy,bool $debug=false,?int $now=null,?array $projection=null):array
{
    if(!vp3_owner_ready_v6($db))return ['state'=>'upgrade_required'];
    $now??=time();
    $scope=vp3_role_scope_v3($user,$policy);
    $user=vp3_initiative_access_v1($db,$user,$policy);
    vp3_private_owner_chat_scope_v1($db,$user,$scope[1],$scope[2],false,true);
    $access=$projection['access']??vp3_specialist_cycle_access_v1($db,$user);
    $quiet=vp3_owner_quiet_v6($db,$scope,$now);
    $result=['state'=>'ready','observed'=>$now,'revision'=>$policy['revision'],'quiet'=>$quiet,'items'=>[]];
    if($debug)$result['roles']=vp3_owner_roles_v6($db,$user,$policy,$access,$now,$projection);
    $rows=[];$epochs=[];
    foreach(vp3_owner_rows_v6($db,$scope,$now) as $row){
        try{if(vp3_owner_visible_v6($user,$row,$access,$epochs))$rows[]=$row;}
        catch(RuntimeException){$result['state']='partial';}
    }
    $progress=vp3_owner_progress_v8($db,$rows);
    $corrected=vp3_owner_corrections_v8($db,$scope,$user,array_column($rows,'decision_id'),$now,$access);
    $work=[];
    $runs=array_map('intval',array_column(array_filter($rows,static fn($r)=>$r['kind']==='work'),'run_id'));
    if($runs&&schema_metadata_table_exists($db,'agent_workflow_runs')){
        $slots=implode(',',array_fill(0,count($runs),'?'));
        $q=$db->prepare("SELECT id,status FROM agent_workflow_runs WHERE owner_user_id=? AND COALESCE(agent_id,0)=CAST(? AS SIGNED)
            AND id IN ($slots) AND source_kind='agent_initiative' AND capability_key='initiative.prepare'");
        $q->execute([$scope[0],$scope[1],...$runs]);
        foreach($q as $run)$work[(int)$run['id']]=match($run['status']){
            'approved','queued'=>'queued','completed'=>'executed','executing'=>'working',
            'failed','cancelled','blocked'=>$run['status'],default=>'unconfirmed'
        };
    }
    $paired=[];
    try{$paired=vp3_owner_paired_v6($db,$scope,$now);}
    catch(PDOException){$result['state']='partial';}
    try{$companion=vp3_owner_companion_v8($db,$scope,$now);}
    catch(PDOException){
        $result['state']='partial';
        $companion=['reason'=>'unavailable','events'=>[],'oldest_unsent'=>null];
    }
    $result['companion']=$companion;
    $result['companion']['events']=array_slice($companion['events'],0,12);
    try{$browserPosts=vp3_owner_browser_posts_v8($db,$scope);}
    catch(PDOException){$result['state']='partial';$browserPosts=[];}
    $phonePosts=array_slice(array_unique(array_filter([...$paired,...$browserPosts,...array_column($companion['events'],'message')])),0,24);
    try{$channels=vp3_owner_channels_v6($db,$scope,[...array_column($rows,'message_id'),...$phonePosts],$paired,$companion);}
    catch(PDOException){$result['state']='partial';$channels=[];}
    $result['phone']=[];
    foreach($phonePosts as $mid)if(isset($channels[$mid]))$result['phone'][]=['message'=>$mid,'channels'=>$channels[$mid]];
    $rank=['critical'=>0,'high'=>1,'medium'=>2,'low'=>3,'informational'=>4];
    foreach($rows as $row){
        $mid=(int)$row['message_id'];
        $priority=vp3_owner_importance_v6($row['owner_priority']?:$row['importance']);
        $held=vp3_owner_hold_v6($row,$now);
        if(in_array($held,['private',''],true)&&in_array($row['kind'],['opportunity','report'],true)&&!$mid)$held=vp3_owner_preference_v6($db,$scope,$row,$now)?:$held;
        $route=match(true){
            $mid>0=>isset($channels[$mid])?'posted':'unconfirmed',
            $held!==''&&$held!=='private'=>$held,
            $row['attention']==='pending'&&$quiet['active']=>'quiet_hours',
            $row['attention']==='pending'&&$held!=='private'=>'awaiting_verification',
            $row['kind']==='work'&&$quiet['active']=>'quiet_hours',
            $row['kind']==='report'||$row['kind']==='work'||$held==='private'||$row['disposition']==='held'
                ||($row['kind']==='opportunity'&&$row['importance']!=='high')=>'private',
            $quiet['active']=>'quiet_hours',
            default=>'awaiting_verification'
        };
        if(isset($corrected[$row['decision_id']]))$route='corrected';
        $execution=$row['kind']==='work'?($work[(int)$row['run_id']]??'unconfirmed'):null;
        $item=['id'=>$row['decision_id'],'report'=>$row['report_id'],'role'=>$row['role_id'],'kind'=>$row['kind'],
            'version'=>(int)$row['version_no'],'priority'=>$priority,'original'=>$row['importance'],
            'expires'=>(int)$row['expiry_epoch'],'changed'=>(int)$row['changed_epoch'],
            'summary'=>vp3_owner_explain_v6($row['reason']),'route'=>$route,'response'=>$row['response'],
            'execution'=>$execution,'verified'=>($channels[$mid]['work']??'')==='verified',
            'outcome'=>$row['outcome'],'until'=>(int)$row['snooze_until'],'at'=>(int)$row['created_epoch'],
            'message'=>isset($channels[$mid])?$mid:0,'channels'=>$channels[$mid]??null];
        $item+=$progress[$row['decision_id']]??[];
        if($row['attention']!==null)$item['review']=['state'=>$row['attention'],'reason'=>$row['attention_reason'],
            'due'=>(int)$row['reconsider_at'],'deadline'=>(int)$row['deadline']];
        $result['items'][]=$item;
    }
    usort($result['items'],static fn($a,$b)=>$rank[$a['priority']]<=>$rank[$b['priority']]?:$b['at']<=>$a['at']);
    if($debug){
        $result['items']=array_map(static fn($r)=>['id'=>substr($r['id'],0,12)]+array_intersect_key($r,
            array_flip(['role','message','summary','kind','priority','route','response','outcome','execution','verified','channels','at','review','stage'])),$result['items']);
        unset($result['revision']);$result['quiet']=$quiet['active'];
    }
    return $result;
}

function vp3_owner_read_v6(PDO $db,array $user,array $policy,bool $debug=false,?array $projection=null):array
{
    try{return vp3_owner_snapshot_v6($db,$user,$policy,$debug,null,$projection);}
    catch(Throwable){return ['state'=>'unavailable'];}
}

/** A disabled schedule is an explicit versioned choice. Overnight windows
 * are evaluated in the owner's time zone, including daylight saving changes. */
function vp3_owner_hours_v6(PDO $db,array $scope,array $input):void
{
    $zone=$input['timezone']??'';
    if(!is_string($zone)||!in_array($zone,DateTimeZone::listIdentifiers(),true))
        throw new RuntimeException('Invalid timezone.',422);
    $clock=static function($value):int{
        if(!is_string($value)||!preg_match('/^([01]\d|2[0-3]):([0-5]\d)$/D',$value,$m))
            throw new RuntimeException('Invalid time.',422);
        return (int)$m[1]*60+(int)$m[2];
    };
    $start=$clock($input['start']??null);$end=$clock($input['end']??null);
    $version=$input['version'];
    if(vp3_owner_quiet_v6($db,$scope,time())['version']!==$version)
        throw new RuntimeException('Hours changed.',409);
    if(!$version){
        $db->prepare('INSERT INTO vp3_owner_quiet_v6
            (owner_id,agent_id,chat_id,policy_revision,start_minute,end_minute,zone_name,version_no)
            VALUES(?,?,?,?,?,?,?,1)')->execute([...$scope,$start,$end,$zone]);
    }else{
        $q=$db->prepare('UPDATE vp3_owner_quiet_v6 SET start_minute=?,end_minute=?,zone_name=?,version_no=version_no+1
            WHERE '.VP3_ROLE_WHERE_V3.' AND version_no=?');
        $q->execute([$start,$end,$zone,...$scope,$version]);
        if(!$q->rowCount())throw new RuntimeException('Hours changed.',409);
    }
}

/** Apply owner feedback under the same owner and private Chat locks as
 * delivery. A response never calls a tool, contacts a provider or creates a conversation. */
function vp3_owner_change_v6(PDO $db,array $actor,array $input):int
{
    foreach(['agent_id','conversation_id','version'] as $field)
        if(!is_int($input[$field]??null)||$input[$field]<0)throw new RuntimeException('Invalid request.',422);
    $agent=$input['agent_id'];$chat=$input['conversation_id'];$version=$input['version'];
    $action=$input['action']??'';
    if(!is_string($action)||!vp3_owner_ready_v6($db))throw new RuntimeException('Owner review unavailable.',503);
    $db->beginTransaction();
    try{
        $user=vp3_private_owner_chat_scope_v1($db,$actor,$agent,$chat,true,true)['user'];
        $policy=vp3_initiative_policy_v1($user,$agent);
        if(empty($policy['enabled'])||$policy['conversation_id']!==$chat||$policy['revision']!==($input['revision']??''))
            throw new RuntimeException('Owner settings changed.',409);
        $user=vp3_initiative_access_v1($db,$user,$policy);
        $scope=vp3_role_scope_v3($user,$policy);
        $now=time();
        if($action==='quiet_hours'){
            vp3_owner_hours_v6($db,$scope,$input);
        }else{
            $key=$input['decision_id']??'';
            if(!is_string($key)||!preg_match('/^[a-f0-9]{64}$/D',$key))throw new RuntimeException('Invalid request.',422);
            $row=vp3_owner_rows_v6($db,$scope,$now,$key)[0]??null;
            $epochs=[];
            if(!$row||(int)$row['version_no']!==$version
                ||!vp3_owner_visible_v6($user,$row,vp3_specialist_cycle_access_v1($db,$user),$epochs))
                throw new RuntimeException('Review changed.',409);
            $reply=$row['response'];$outcome=$row['outcome'];$priority=$row['owner_priority'];$until=(int)$row['snooze_until'];
            switch($action){
                case 'seen':break;
                case 'correct':
                    if(empty(vp3_owner_progress_v8($db,[$row])[$key]['correctable']))throw new RuntimeException('Source changed.',409);
                    $reply='corrected';$until=0;break;
                case 'performed':$reply='performed';$until=0;break;
                case 'accept':case 'decline':case 'dismiss':
                    $reply=['accept'=>'accepted','decline'=>'declined','dismiss'=>'dismissed'][$action];$until=0;break;
                case 'snooze':
                    $reply='deferred';$until=min($now+3600,(int)$row['expiry_epoch']);break;
                case 'useful':case 'unhelpful':$outcome=$action;break;
                case 'priority_high':case 'priority_medium':case 'priority_low':
                    $priority=substr($action,9);break;
                case 'forget':case 'restore':
                    $reply='suggested';$priority='';$until=0;$outcome='unknown';break;
                default:throw new RuntimeException('Unknown choice.',422);
            }
            $q=$db->prepare('UPDATE vp3_owner_decisions_v6 SET response=?,outcome=?,owner_priority=?,snooze_until=?,
                version_no=version_no+1,changed_epoch=? WHERE '.VP3_ROLE_WHERE_V3.' AND decision_id=? AND version_no=?');
            $q->execute([$reply,$outcome,$priority,$until,$now,...$scope,$key,$version]);
            if(!$q->rowCount())throw new RuntimeException('Review changed.',409);
            if($action==='forget'){
                $db->prepare('DELETE FROM vp3_owner_feedback_v6 WHERE decision_id=?')->execute([$key]);
            }else $db->prepare('INSERT INTO vp3_owner_feedback_v6(decision_id,version_no,action_name,observed_epoch,until_epoch)
                VALUES(?,?,?,?,?)')->execute([$key,$version+1,$action,$now,$until]);
        }
        $db->commit();
        return $version+1;
    }catch(Throwable $error){
        if($db->inTransaction())$db->rollBack();
        throw $error;
    }
}
