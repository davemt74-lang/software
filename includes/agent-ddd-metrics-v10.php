<?php
declare(strict_types=1);
require_once __DIR__.'/agent-ob1-integrity-v13.php';


require_once __DIR__.'/ddd-productivity-v1.php';
require_once __DIR__.'/ddd-productivity-sources-v1.php';
require_once __DIR__.'/agent-specialist-diagnostics-v1.php';
require_once __DIR__.'/agent-work-protocol-v1.php';

/** Read the authorized worker's durable facts. Never run the worker or invoke
 * a notification, delivery, model, schema installer or source adapter here. */
function vp3_ddd_metrics_v10(PDO $db,array $user,array $binding,int $start,int $end,array $window=[]):array
{
    if($start<1||$end<=$start||$end-$start>86400)throw new InvalidArgumentException('Invalid measurement window.',422);
    [$live,$scope,$grants,$epochs]=vp3_loop_scope_v1($db,$user,$binding,$unavailable);
    $metrics=(new Vp3DddMetricsV10($db,$live,$binding,$scope,$grants,$epochs,$start,$end,$unavailable,$window))->read();
    if(vp3_loop_scope_v1($db,$user,$binding)[3]!=$epochs)throw new RuntimeException('Measurement scope changed.',409);
    return $metrics;
}

final class Vp3DddMetricsV10
{
    private const FINDINGS='finding_decline finding_defer finding_correct finding_resolve finding_discuss';
    private const HANDOFF='checked_handoffs routing_only withdrawn_handoffs unavailable_handoffs handoff_samples p95_handoff_seconds';
    private array $handoffTimes=[],$creditedReplies=[],$staleTurns=[];
    private const COUNTS='result_tokens measured_results released strategy_decisions at_risk missed finding_decline finding_defer finding_correct finding_resolve finding_discuss stale_replies checked_handoffs routing_only withdrawn_handoffs unavailable_handoffs inspections ready_checks queue_only unconfigured plan_started prepare_started changed_handoffs unchanged_handoffs partial_handoffs reviews acknowledgments assignments started completed failed retries held private superseded handoffs received resolved posted responses replies feedback events calls measured push_queued push_attempted push_accepted push_failed push_displayed push_opened proactive requested native unknown_origin findings limited decisions held_decisions private_decisions proposals outputs accepted declined useful unhelpful dismissed corrected snoozed performed positive prior_feedback';
    private const REVIEWS='validated no_assignment review_holds grounded_reviews grounded_holds peer_proposed peer_sent peer_answered accepted_peers peer_changes hardware_failures';
    private const FEEDBACK='accepted declined useful unhelpful dismissed corrected snoozed performed positive prior_feedback';
    private const ORIGINS='proactive requested native unknown_origin';
    private const DIAGNOSTICS='storage_contention source_changed source_unverified';
    private const USAGE='result_tokens measured_results calls measured tokens cost_micros latency_ms tokens_per_result';
    private const PUSH='push_attempted push_accepted push_failed push_displayed push_opened';
    private const RUN_LIMIT=1536;
    private array $roles=[],$issues=[],$missing=[],$messages=[],$runs=[],$replies=[],$pickups=[],$fences=[];
    private array $resultIds=[];
    private array $origins=[],$status=[],$holds=[],$latestReview=[],$pending=[],$nextCheck=[];
    private ?int $unlinked=null;
    private bool $sqlite;
    private ?array $siteHandoffs=null;
    private ?array $routing=null;
    private array $fresh=[],$latestFinding=[],$ruleAt=[];
    private array $leadership=['reports'=>0,'acknowledged'=>0,'pending'=>0,'receipts'=>0,'unverified'=>0];
    private array $diagnosticCost=['queries'=>0,'rows'=>0,'sql_us'=>0];
    private array $requestedResults=[];

    public function __construct(private PDO $db,private array $live,private array $binding,private array $scope,
        private array $grants,private array $epochs,private int $start,private int $end,private array $unavailable=[],private array $window=[])
    {
        $this->sqlite=$db->getAttribute(PDO::ATTR_DRIVER_NAME)==='sqlite';
        foreach(vp3_prod_roles_v1() as $role=>$label){
            $eligible=isset($epochs[$role]);
            $this->roles[$role]=compact('label','eligible')+self::blank();
        }
    }

    private static function blank():array
    {
        return array_fill_keys(explode(' ',self::COUNTS.' '.self::REVIEWS.' '.self::DIAGNOSTICS.' tokens cost_micros priced latency_sum timed'),0)+['last_at'=>null];
    }

    private function issue(string $issue,string $missing=''):void
    {
        $this->issues[$issue]=true;
        if($missing!=='')$this->missing+=array_fill_keys(explode(' ',$missing),null);
    }

    private function collect(string $name,string $fields,callable $read):void
    {
        try{$read();}
        catch(Throwable){$this->issue($name.'_unavailable',$fields);}
    }

    /** All SQL statements use a fixed scope or an exact set of authorized IDs.
     * Read one extra row to distinguish an exact result from a lower bound. */
    private function rows(string $name,int $cap,string $sql,array $args):Generator
    {
        $began=hrtime(true);
        ++$this->diagnosticCost['queries'];
        $q=$this->db->prepare($sql.' LIMIT '.($cap+1));
        $q->execute($args);
        $this->diagnosticCost['sql_us']+=(int)((hrtime(true)-$began)/1000);
        try{
            while($row=$q->fetch(PDO::FETCH_ASSOC)){
                ++$this->diagnosticCost['rows'];
                if($cap--===0){$this->issue($name.'_limit');break;}
                yield $row;
            }
        }finally{$q->closeCursor();}
    }

    private function in(int $at):bool{return $at>=$this->start&&$at<$this->end;}

    // Every invocation represents one native primary key or one independent
    // lifecycle transition. Subtotals such as withheld and superseded overlap.
    private function event(string $role,string $field,int $at):bool
    {
        if(!isset($this->epochs[$role])||!$this->in($at))return false;
        $row=&$this->roles[$role];
        ++$row[$field];++$row['events'];
        $row['last_at']=max($at,(int)$row['last_at']);
        return true;
    }

    private function link(int $message,string $role,string $origin='unknown_origin'):void
    {
        if($message<1||!isset($this->epochs[$role]))return;
        if(isset($this->messages[$message])&&$this->messages[$message]!==$role){
            $this->messages[$message]='';$this->issue('post_conflict');return;
        }
        $this->messages[$message]=$role;
        // More than one projection may point to the same assistant message.
        // An explicit owner request always takes precedence.
        $weight=['unknown_origin'=>0,'native'=>1,'proactive'=>2,'requested'=>3];
        if($weight[$origin]>$weight[$this->origins[$message]??'unknown_origin'])$this->origins[$message]=$origin;
    }

    private function status(string $role,int $at,string $reason,int $next=0):void
    {
        if(!$this->in($at)||$at<($this->status[$role]['at']??0))return;
        $this->status[$role]=['at'=>$at,'reason'=>$reason,'next'=>$next>$at?$next:null];
    }

    // Machine-generated codes only. Unknown values never cross the boundary.
    private function hold(string $role,string $reason):string
    {
        if(!in_array($reason,['quiet','deferred','composing','voice_playback','voice_turn','voice_preview','chat_request','awaiting_evidence','delivery_unavailable',
            'duplicate','question_spacing','transcript_history','transcript_pacing','specialist_report',
            'result_unavailable','meeting_changed','source_changed','policy_changed','delivery_held',
            'native_presentation','owner_priority','private','pending','withheld'],true))$reason='other_hold';
        $this->holds[$role][$reason]=($this->holds[$role][$reason]??0)+1;
        return $reason;
    }

    private function journal():void
    {
        if($this->start<time()-VP3_INSPECTION_TTL_V7)$this->issue('inspection_retention');
        $where=VP3_ROLE_WHERE_V3;
        foreach($this->rows('journal',8192,"SELECT role_id,kind,authority,observed_epoch,ob1_epoch,status,run_id,message_id
            FROM vp3_role_journal_v3 WHERE $where AND kind IN ('inspection','report','event')
            AND ((observed_epoch>=? AND observed_epoch<?) OR (ob1_epoch>=? AND ob1_epoch<?))",
            [...$this->scope,$this->start-3600,$this->end,$this->start,$this->end]) as $row){
            $role=$row['role_id'];
            if(!isset($this->epochs[$role]))continue;
            if($row['kind']==='event'){
                if($row['authority']===vp3_role_hash_v3($this->scope)&&$row['status']==='delivered')
                    $this->link((int)$row['message_id'],$role,'native');
                continue;
            }
            if($row['authority']!==$this->epochs[$role])continue;
            $at=(int)$row['observed_epoch'];
            if($row['kind']==='inspection'&&in_array($row['status'],['ready','limited','queue_only','unconfigured'],true)
                &&$this->event($role,'inspections',$at)){
                $field=$row['status']==='ready'?'ready_checks':$row['status'];
                ++$this->roles[$role][$field];
                $this->status($role,$at,$row['status']);
                $this->fresh[$role]=max($this->fresh[$role]??0,$at);
            }
            if($row['kind']==='report'&&$row['status']==='verified'&&$this->event($role,'findings',$at)){
                $this->latestFinding[$role]=max($this->latestFinding[$role]??0,$at);
                ++$this->leadership['reports'];
                $seen=(int)$row['ob1_epoch'];
                $ack=(int)$row['run_id']>0&&$seen>=$at&&$this->in($seen);
                ++$this->leadership[$ack?'acknowledged':'pending'];
            }
            if((int)$row['run_id']>0&&(int)$row['ob1_epoch']>=(int)$row['observed_epoch'])
                $this->event($role,'acknowledgments',(int)$row['ob1_epoch']);
        }
    }

    // A local disposition is a routing fact. Only verified planner receipts below
    // can count as model reviews. Never persist source keys, release names or text.
    private function decisions(array $loop):array
    {
        $labels=vp3_loop_labels_v1();
        $out=['routed'=>0,'deferred'=>0,'recovered'=>0,'carry_in'=>0,'retained_only'=>count($loop['exchanges'])>=192,
            'trail'=>[],'omitted'=>0];
        foreach($loop['exchanges'] as $e){
            if(!isset($this->epochs[$e['from']],$this->epochs[$e['to']])||$e['at']>=$this->end)continue;
            $when=(int)($e['decision_at']??0);
            $decision=$e['decision']??'';$reason=$e['decision_reason']??'';
            $known=isset($labels[$decision],$labels[$reason])&&$when>=$e['at']&&$when<$this->end;
            $held=(int)($e['held_since']??$e['last_held']??0);
            $recovered=(int)($e['recovered_at']??0);
            $finished=(int)$e['completed'];
            if($known&&$this->in($when))++$out['routed'];
            if($this->in($held))++$out['deferred'];
            if($this->in($recovered))++$out['recovered'];
            $times=array_filter([$e['at'],$e['received'],$finished,$held,$recovered,$known?$when:0],fn($t)=>$this->in($t));
            if(!$times||(!$known&&!$held&&!$recovered))continue;
            if($e['at']<$this->start)++$out['carry_in'];
            $out['trail'][]=['at'=>max($times),'from'=>$e['from'],'to'=>$e['to'],
                'decision'=>$known?$decision:null,'reason'=>$known?$reason:null,
                'assigned'=>$e['at'],'received'=>$e['received']<$this->end?$e['received']:0,
                'decided'=>$known?$when:0,'finished'=>$finished<$this->end?$finished:0,
                'held'=>$held<$this->end?$held:0,
                'on_hold'=>$held>0&&$held<$this->end&&(!empty($e['held_since'])||$when>=$this->end),'recovered'=>$recovered<$this->end?$recovered:0,
                'outcome'=>$finished>0&&$finished<$this->end&&in_array($e['outcome'],
                    ['changed','unchanged','partial','unavailable','withdrawn'],true)?$e['outcome']:null];
        }
        usort($out['trail'],static fn($a,$b)=>$b['at']<=>$a['at']);
        $out['omitted']=max(0,count($out['trail'])-12);
        $out['trail']=array_slice($out['trail'],0,12);
        return $out;
    }

    /** Newest lifecycle state for each durable edge, across retained slots and the current worker turn. */
    private function exchanges():void
    {
        $edges=$issues=[];
        $loop=vp3_loop_load_v1($this->db,$this->scope,$this->epochs);
        if(!$loop)$this->issue('loop_missing');
        else $this->routing=$this->decisions($loop);
        foreach($loop['management']['trace']['checks']??[] as $role=>$rule){
            $at=(int)($rule['at']??0);
            if(isset($this->epochs[$role])&&$this->in($at))$this->ruleAt[$role]=$at;
        }
        // Count only timestamped milestones that were inside this sample.
        // Keep no grant, case reference, order, site name or evidence text.
        if($loop&&isset($this->epochs['connected-sites'])){
            $this->siteHandoffs=['assigned'=>0,'received'=>0,'verified'=>0,'withdrawn'=>0,
                'longest_seconds'=>null,'retention_limited'=>count($loop['exchanges'])>=192];
            foreach($loop['exchanges'] as $e){
                if(!isset($e['site_proof'])||$e['from']!=='ob1')continue;
                if($this->in($e['at']))++$this->siteHandoffs['assigned'];
                if($this->in($e['received']))++$this->siteHandoffs['received'];
                if(!$this->in($e['completed']))continue;
                if($e['outcome']==='withdrawn')++$this->siteHandoffs['withdrawn'];
                if(!in_array($e['outcome'],['changed','unchanged'],true)||!$e['received'])continue;
                ++$this->siteHandoffs['verified'];
                $this->siteHandoffs['longest_seconds']=max((int)$this->siteHandoffs['longest_seconds'],$e['completed']-$e['at']);
            }
        }
        $labels=vp3_loop_labels_v1();
        foreach($loop['roles']??[] as $role=>$checkpoint){
            $why=$checkpoint['reason']??'';
            if(is_string($why)&&isset($labels[$why]))
                $this->status($role,(int)($checkpoint['at']??0),$why,(int)($checkpoint['next']??0));
        }
        $slots=vp3_prod_blocks_v1($this->db,$this->scope,$this->epochs,intdiv($this->start,VP3_PROD_SLOT_V1),
            intdiv($this->end-1,VP3_PROD_SLOT_V1),$issues);
        $history=false;
        foreach($slots as $block){
            $history=true;
            if(!empty($block['omitted']))$this->issue('handoff_retention');
            foreach($block['events'] as $id=>$e)if($e['kind']==='handoff')$edges[$id]??=$e;
        }
        if(!$history&&count($loop['exchanges']??[])>=192)$this->issue('handoff_retention');
        if($issues)$this->issue('handoff_history');
        foreach(vp3_prod_handoffs_v1($this->scope,$this->epochs,$loop,$this->start-1) as $id=>$e){
            if($e['kind']!=='handoff')continue;
            if($e['at']>=($edges[$id]['at']??0))$edges[$id]=$e;
        }
        if(!$history&&!$loop){$this->issue('handoff_missing','handoffs received resolved changed_handoffs unchanged_handoffs partial_handoffs '.self::HANDOFF);return;}
        foreach($edges as $e){
            if(!isset($e['from'],$e['role'],$e['start'],$e['received'],$e['completed'])){$this->issue('handoff_data');continue;}
            $this->event($e['from'],'handoffs',$e['start']);
            $this->event($e['role'],'received',$e['received']);
            $status=$e['status'];$to=$e['role'];$end=(int)$e['completed'];
            if(in_array($status,['withdrawn','unavailable'],true)){
                $this->event($to,$status.'_handoffs',$end);continue;
            }
            if(!$e['received']||$end<$e['received']||$status==='pending'||!$this->event($to,'resolved',$end))continue;
            if(in_array($status,['changed','unchanged','partial'],true)){
                ++$this->roles[$to][$status.'_handoffs'];
                if($status!=='partial'){
                    ++$this->roles[$to]['checked_handoffs'];
                    if($e['start']>0&&$e['start']<=$end)$this->handoffTimes[$to][]=$end-$e['start'];
                }
            }elseif($to==='ob1')++$this->roles[$to]['routing_only'];
        }
    }

    // SQL-default timestamps are in the DB session's zone. Explicit worker
    // timestamps (started_at), Chat and AI ledger timestamps are UTC.
    private function epoch(string $column):string
    {
        return $this->sqlite?"CAST(strftime('%s',$column) AS INTEGER)":"UNIX_TIMESTAMP($column)";
    }
    private function bound():string{return $this->sqlite?"datetime(?,'unixepoch')":"FROM_UNIXTIME(?)";}
    private static function marks(array $rows):string{return implode(',',array_fill(0,count($rows),'?'));}

    // A delayed post changes the action and receipt in place. Its run may
    // have completed days ago, so select its immutable delivery event too.
    private function ownerReplies():void
    {
        $when=$this->bound();
        foreach($this->rows('reply',512,"SELECT run_id,event_type,to_status,metadata_json FROM agent_workflow_events
            WHERE owner_user_id=? AND created_at>=$when AND created_at<$when
            AND ((event_type='initiative_owner_decision' AND actor_kind='owner') OR
                 (event_type='initiative_reported' AND actor_kind='system'))",[$this->scope[0],$this->start-3600,$this->end]) as $row){
            if($row['event_type']==='initiative_reported'){
                $this->replies[(int)$row['run_id']]??=[];continue;
            }
            $meta=json_decode((string)$row['metadata_json'],true,8);
            $post=$meta['message_id']??0;$reply=$meta['reply_message_id']??0;
            if(is_int($post)&&is_int($reply)&&$post>0&&$reply>$post){
                $this->replies[(int)$row['run_id']][$reply]=$post;
                if($row['to_status']==='stale')$this->staleTurns[$reply]=$post;
            }
        }
    }

    /** Use the full chat binding, current runtime stamp and recomputed role
     * guard. A matching name, Chat ID, or title by itself never credits work. */
    private function workflows():void
    {
        $revision=vp3_review_rules_v8($this->db,$this->live,$this->scope[1])['revision']??null;
        if(!$revision)$this->issue('review_rules','reviews');
        else foreach($this->epochs as $role=>$epoch)$this->fences[$role]=hash('sha256',$epoch.':'.$revision);
        $when=$this->bound();
        $replyIds=array_keys($this->replies);
        $extra=$replyIds?' OR id IN ('.self::marks($replyIds).')':'';
        $ids=[];
        $json="CASE WHEN JSON_VALID(goal) THEN goal ELSE '{}' END";
        $revisionField="JSON_EXTRACT($json,'$.binding.revision')";
        if(!$this->sqlite)$revisionField="JSON_UNQUOTE($revisionField)";
        // Include older jobs whose receipt or delayed delivery changed in
        // this interval, plus prior proposals with a new owner decision.
        foreach($this->rows('workflow',self::RUN_LIMIT,"SELECT id FROM agent_workflow_runs
            WHERE owner_user_id=? AND CAST(COALESCE(agent_id,0) AS CHAR)=? AND source_kind='agent_initiative'
            AND capability_key IN ('initiative.plan','initiative.prepare') AND execution_target='cloud'
            AND created_at<$when AND (updated_at>=$when OR created_at>=$when $extra)
            AND $revisionField=? AND CAST(JSON_EXTRACT($json,'$.binding.conversation_id') AS CHAR)=? ORDER BY id DESC",
            [$this->scope[0],$this->scope[1],$this->end,$this->start-3600,$this->start-3600,...$replyIds,
                $this->scope[3],(string)$this->scope[2]]) as $row)$ids[]=(int)$row['id'];
        $manual=in_array('on_request',$this->unavailable,true)?vp3_specialist_cycle_access_v1($this->db,$this->live,false):[];
        foreach(array_chunk($ids,48) as $page){
            $marks=self::marks($page);
            $created=$this->epoch('r.created_at');
            $accepted=[];
            foreach($this->rows('workflow',48,"SELECT r.id,r.goal,r.capability_key,r.status,$created AS created,
                COALESCE(r.started_at,a.started_at) AS started,a.id AS action_id,a.status AS action_state,a.attempt_count
                FROM agent_workflow_runs r JOIN agent_workflow_actions a ON a.run_id=r.id AND a.owner_user_id=r.owner_user_id
                AND a.sequence_no=1 AND a.execution_target='cloud' AND a.capability_key=r.capability_key
                WHERE r.owner_user_id=? AND CAST(COALESCE(r.agent_id,0) AS CHAR)=? AND r.id IN ($marks)",
                [$this->scope[0],$this->scope[1],...$page]) as $row){
                $goal=json_decode((string)$row['goal'],true,32);
                if(($goal['binding']??null)!==$this->binding)continue;
                $guard=$goal['_role_guard_v3']??null;$role=$guard['role']??null;
                if(!is_string($role))continue;
                $manualOnly=!isset($this->epochs[$role]);
                if($manualOnly&&(($this->unavailable[$role]??'')!=='on_request'||empty($manual[$role]['allowed'])
                    ||($manual[$role]['activity_mode']??'')!=='on_request'||vp3_initiative_specialist_background_v1($goal)))continue;
                if($role!=='ob1'&&($goal['_specialist_management']??null)!==vp3_specialist_runtime_stamp_v1($manualOnly?$manual[$role]:$this->grants[$role]))continue;
                try{if($guard!==vp3_role_guard_v3($this->live,$goal,$row['capability_key']))continue;}
                catch(Throwable){$this->issue('workflow_authority');continue;}
                $id=(int)$row['id'];$at=(int)$row['created'];$started=vp3_specialist_task_epoch_v1($row['started']);
                unset($row['goal']);
                $origin=vp3_initiative_specialist_background_v1($goal)?'proactive':'requested';
                $accepted[$id]=$row+compact('role','origin','manualOnly');
                if($manualOnly)continue;
                $this->runs[$id]=$role;
                $this->event($role,'assignments',$at);
                if($this->event($role,'started',$started)){
                    ++$this->roles[$role][$row['capability_key']==='initiative.plan'?'plan_started':'prepare_started'];
                    if($at>0&&$started>=$at)$this->pickups[$role][]=$started-$at;
                }
            }
            if($accepted)$this->receipts($accepted);
        }
    }

    // Diagnose an attempt once, even when its writer saved the same code
    // on both the receipt and its result. An unavailable model, invalid
    // assessment or generic storage error does not establish a source fault.
    private function diagnostic(string $role,string $error,array $result):void
    {
        $cause=$result['failure_cause']??null;
        $storage=vp3_specialist_workflow_storage_v1($result['storage_diagnostic']??null,$result['failure_phase']??null,$cause);
        $reasons=[];
        foreach([$error,$cause,$storage['storage_diagnostic']['code']??null] as $code){
            $key=match($code){
                'storage_contention'=>'storage_contention',
                'source_changed','assessment_sources_changed'=>'source_changed',
                'source_unavailable'=>'source_unverified',
                default=>null,
            };
            if($key!==null)$reasons[$key]=true;
        }
        if(count($reasons)>1){$this->issue('failure_conflict');return;}
        if($reasons)++$this->roles[$role][array_key_first($reasons)];
    }

    private function receipts(array $runs):void
    {
        $marks=self::marks($runs);$created=$this->epoch('p.created_at');
        $seen=[];
        // Compare bytes, even on case-insensitive MySQL installations.
        $same=$this->sqlite?'a.result_json=p.result_json':'BINARY a.result_json=BINARY p.result_json';
        foreach($this->rows('receipt',384,"SELECT p.run_id,p.action_id,p.attempt_no,p.status,p.error_class,
            $created AS recorded,($same) AS matching,p.result_json
            FROM agent_workflow_receipts p JOIN agent_workflow_actions a
            ON a.run_id=p.run_id AND a.id=p.action_id AND a.owner_user_id=p.owner_user_id
            WHERE p.owner_user_id=? AND p.run_id IN ($marks) AND p.executor='cloud' ORDER BY p.id DESC",
            [$this->scope[0],...array_keys($runs)]) as $row){
            $id=(int)$row['run_id'];$run=$runs[$id];$role=$run['role'];$attempt=(int)$row['attempt_no'];
            if((int)$row['action_id']!==(int)$run['action_id']||$attempt<1)continue;
            if(isset($seen[$id][$attempt])){$this->issue('receipt_duplicate');continue;}
            $seen[$id][$attempt]=true;
            $at=(int)$row['recorded'];
            if(!$at){$this->issue('receipt_time');continue;}
            if($at>=$this->end)continue;
            $result=json_decode((string)$row['result_json'],true,32);
            if(in_array($row['status'],['failed','retry_scheduled'],true)){
                if(!$this->event($role,$row['status']==='failed'?'failed':'retries',$at))continue;
                $this->diagnostic($role,(string)$row['error_class'],is_array($result)?$result:[]);
                if(($result['change_kind']??null)==='superseded'||$row['error_class']==='assessment_sources_changed')
                    ++$this->roles[$role]['superseded'];
                continue;
            }
            if($row['status']!=='completed')continue;
            if(!$row['matching']||!is_array($result)||$run['status']!=='completed'||$run['action_state']!=='completed'
                ||$attempt!==(int)$run['attempt_count']){$this->issue('receipt_unverified');continue;}
            if($run['manualOnly']){
                if($this->in($at))$this->requestedResults[$role][$id]=true;
                continue;
            }
            $in=$this->event($role,'completed',$at);
            if($in)$this->resultIds[$id]=$role;
            if($in&&$role==='ob1'&&$run['capability_key']==='initiative.plan'&&isset($result['ob1_leadership_v14'])){
                require_once __DIR__.'/agent-ob1-leadership-v14.php';
                $summary=vp3_leadership_summary_v14($result['ob1_leadership_v14']);
                if(!empty($summary['unverified']))++$this->leadership['unverified'];
                else{
                    ++$this->leadership['receipts'];
                    foreach($summary as $name=>$value)$this->leadership[$name]=($this->leadership[$name]??0)+(int)$value;
                }
            }
            if($in&&$role==='ob1'&&is_array($result['ob1_strategy_v13']??null)){
                $decision=$result['ob1_strategy_v13'];
                ++$this->roles[$role]['strategy_decisions'];
                if(!empty($decision['at_risk']))++$this->roles[$role]['at_risk'];
                if(!empty($decision['missed']))++$this->roles[$role]['missed'];
            }
            if(!empty($result['ob1_delivery_v13']['released']))$this->event($role,'released',(int)$result['ob1_delivery_v13']['released']);
            if($run['capability_key']==='initiative.plan'){
                if(!$in||$role!=='ob1')continue;
                $reviews=vp3_review_safe_v8($result['role_reviews_v8']??[]);
                foreach($reviews as $reviewed=>$review){
                    if(($this->fences[$reviewed]??null)!==$review['fence'])continue;
                    $advisor=$review['comparison']['advisor']??null;
                    if($advisor!==null&&($this->fences[$advisor]??null)!==$review['comparison']['authority'])continue;
                    $this->event($reviewed,'reviews',$at);
                    if($review['outcome']==='no_assignment')++$this->roles[$reviewed]['no_assignment'];
                    foreach(['peer_suggested'=>'peer_proposed','peer_transmitted'=>'peer_sent','peer_replied'=>'peer_answered'] as $flag=>$counter)
                        if(!empty($review[$flag]))++$this->roles[$reviewed][$counter];
                    $valid=($review['decision_status']??'')==='validated';
                    $grounded=$valid&&!empty($review['source_bound'])&&($review['inspection']['observations']??0)>0
                        &&isset($review['review_source'])&&!in_array($review['inspection']['gap'],['unbound','withdrawn'],true);
                    if($grounded){
                        if(in_array($review['next'],['hold','verify'],true))++$this->roles[$reviewed]['grounded_holds'];
                        elseif($review['inspection']['gap']==='none')++$this->roles[$reviewed]['grounded_reviews'];
                        if($advisor!==null){
                            ++$this->roles[$reviewed]['accepted_peers'];
                            if($review['comparison']['solo']!==$review['next'])++$this->roles[$reviewed]['peer_changes'];
                            if($review['comparison']['effect']==='measured_failure')++$this->roles[$reviewed]['hardware_failures'];
                        }
                    }
                    if($valid){
                        ++$this->roles[$reviewed]['validated'];
                        if(in_array($review['next'],['hold','verify'],true))++$this->roles[$reviewed]['review_holds'];
                    }
                    if(($this->latestReview[$reviewed]['at']??0)<$at){
                        $this->latestReview[$reviewed]=['at'=>$at,'outcome'=>$review['outcome'],
                            'basis'=>$valid?$review['basis']:null,'next'=>$valid?$review['next']:null];
                        if($grounded&&isset($this->window['id'])){
                            $this->latestReview[$reviewed]['receipt_ref']=vp3_ddd_key_v14($this->window,'review',"$id.$attempt");
                            $this->latestReview[$reviewed]['source_ref']=vp3_ddd_key_v14($this->window,'review-source',
                                $reviewed.'|'.json_encode($review['review_source']));
                        }
                        if($grounded&&$advisor!==null){
                            $this->latestReview[$reviewed]['effect']=$review['comparison']['effect'];
                            if(isset($review['comparison']['measurement'])){
                                $measurement=$review['comparison']['measurement'];
                                $measurement['device']=substr($measurement['device'],0,12);
                                $this->latestReview[$reviewed]['measurement']=$measurement;
                            }
                        }
                    }
                }
                continue;
            }
            $result=vp3_ob1_delivery_at_v13($result,$this->end);
            $delivery=$result['initiative_delivery']??null;
            if($delivery==='delivered'&&is_int($result['initiative_message_id']??null)){
                $message=$result['initiative_message_id'];
                $this->link($message,$role,$run['origin']);
                foreach($this->replies[$id]??[] as $reply=>$post)if($post===$message)$this->replyPosts[$reply]=$post;
            }
            if($in&&($result['effect_state']??'')==='private_draft_ready'){
                ++$this->roles[$role]['outputs'];
                if($delivery==='private')++$this->roles[$role]['private'];
                if(in_array($delivery,['pending','withheld'],true)){
                    ++$this->roles[$role]['held'];
                    $reason=$this->hold($role,vp3_agent_protocol_reason_v1($result)??$delivery);
                    $next=function_exists('vp3_agent_protocol_hold_next_v1')?vp3_agent_protocol_hold_next_v1($result):0;
                    $this->status($role,$at,$reason,$next);
                    if($next>$at)$this->nextCheck[$role]=min($next,$this->nextCheck[$role]??$next);
                }
            }
        }
        foreach($runs as $id=>$run)if(in_array($run['status'],['completed','failed'],true)
            &&!isset($seen[$id][(int)$run['attempt_count']]))$this->issue('receipt_missing');
    }
    private array $replyPosts=[];

    private function ownerFeedback():void
    {
        $eligible=[];
        $rows=vp3_owner_rows_v6($this->db,$this->scope,min(time(),$this->end-1),limit:513);
        if(count($rows)>512){
            $boundary=array_pop($rows);
            if((int)$boundary['changed_epoch']>=$this->start-3600)$this->issue('decision_limit');
        }
        foreach($rows as $row){
            $role=$row['role_id'];$key=$row['decision_id'];
            if(!isset($this->epochs[$role])||!in_array($row['kind'],['work','report','opportunity','ob1_adjustment'],true)
                ||vp3_owner_key_v6($this->scope,$role,$row['kind'],$row['report_id'])!==$key
                ||!vp3_owner_visible_v6($this->live,$row,$this->grants,$this->epochs))continue;
            $created=(int)$row['created_epoch'];
            if($created>=$this->end)continue;
            $eligible[$key]=[$role,(int)$row['version_no'],$created];
            if($this->in($created))++$this->roles[$role]['decisions'];
            $report=$row['kind']==='report';
            // A mutable disposition is evidence only at its own review time.
            // It is separate from workflow holds and a post is still verified
            // against the exact assistant row in the linked conversation.
            $reviewed=(int)$row['attention_reviewed'];
            if($report&&$reviewed>=$this->end&&isset($this->window['id'])){
                $prior=$this->window['prior_holds'][vp3_ddd_key_v14($this->window,'hold',$key)]??null;
                if($prior){
                    $reviewed=$prior[0];$row['attention']=$prior[1]?'held':'historical';
                    $row['attention_reason']='other_hold';
                }else ++$this->leadership['unverified'];
            }
            // A deadline can stay pending while the delivery check records
            // a new hold. Its check time belongs to the event, not the first
            // review. Do not infer a hold from a future reminder alone.
            $pending=$this->pending[$key]??null;
            $rechecked=$pending&&$pending['at']>=$reviewed&&$row['attention']==='pending'
                &&!in_array($row['attention_reason'],['review_finding','capture_deadline'],true);
            if($rechecked)$reviewed=$pending['at'];
            if($report&&$this->in($reviewed)){
                if($row['attention']==='held'||$rechecked){
                    ++$this->roles[$role]['held_decisions'];
                    $this->hold($role,(string)$row['attention_reason']);
                    if($pending&&$pending['next']>$reviewed)
                        $this->nextCheck[$role]=min($this->nextCheck[$role]??PHP_INT_MAX,$pending['next']);
                }elseif($row['attention']==='private')++$this->roles[$role]['private_decisions'];
                elseif($row['attention']==='pending')++$this->roles[$role]['proposals'];
            }
            $origin=match(true){
                $report&&$row['attention']==='posted'&&in_array($row['attention_reason'],['review_finding','capture_deadline'],true)
                    &&$reviewed>0&&$reviewed<$this->end=>'proactive',
                $row['kind']==='work'=>'unknown_origin',
                default=>'native',
            };
            $this->link((int)$row['message_id'],$role,$origin);
        }
        if(!$eligible)return;
        $marks=self::marks($eligible);
        $actions=['useful'=>'useful','unhelpful'=>'unhelpful','accept'=>'accepted','decline'=>'declined',
            'correct'=>'corrected','dismiss'=>'dismissed','snooze'=>'snoozed','performed'=>'performed'];
        $positive=[];
        foreach($this->rows('feedback',1024,"SELECT decision_id,version_no,observed_epoch,action_name FROM vp3_owner_feedback_v6
            WHERE decision_id IN ($marks) AND observed_epoch>=? AND observed_epoch<?
            AND action_name IN ('useful','unhelpful','correct','accept','decline','dismiss','snooze','performed')",
            [...array_keys($eligible),$this->start,$this->end]) as $row){
            $key=$row['decision_id'];$field=$actions[$row['action_name']]??null;
            [$role,$version,$created]=$eligible[$key];$at=(int)$row['observed_epoch'];
            if(!$field||$at<$created||(int)$row['version_no']>$version||!$this->event($role,'feedback',$at))continue;
            ++$this->roles[$role][$field];
            if($created<$this->start)++$this->roles[$role]['prior_feedback'];
            if(!isset($positive[$key])&&in_array($field,['accepted','useful','performed'],true)){
                ++$this->roles[$role]['positive'];$positive[$key]=true;
            }
        }
    }

    /** Recover native deliveries even if the journal projection was pruned.
     * No labels, message content, or context metadata establish ownership. */
    private function native():void
    {
        if(!schema_metadata_table_exists($this->db,'vp3_specialist_events_v1')){
            $this->issue('native_unavailable','native');return;
        }
        $where=VP3_ROLE_WHERE_V3;
        foreach($this->rows('native',512,"SELECT specialist,message_id,state,source_key,checked_epoch,next_epoch
            FROM vp3_specialist_events_v1
            WHERE $where AND ((state IN ('posted','recovered') AND message_id>0 AND kind<>'test')
                OR (state='pending' AND kind IN ('review_finding','report_decision')))
            AND ((checked_epoch>=? AND checked_epoch<?) OR (created_epoch>=? AND created_epoch<?))",
            [...$this->scope,$this->start,$this->end,$this->start,$this->end]) as $row){
            if(!isset($this->epochs[$row['specialist']]))continue;
            if($row['state']!=='pending')$this->link((int)$row['message_id'],$row['specialist'],'native');
            elseif($this->in((int)$row['checked_epoch'])){
                $key=vp3_owner_key_v6($this->scope,$row['specialist'],'report',$row['source_key']);
                if(($this->pending[$key]['at']??0)<(int)$row['checked_epoch'])
                    $this->pending[$key]=['at'=>(int)$row['checked_epoch'],'next'=>(int)$row['next_epoch']];
            }
        }
    }

    private function unlinked():void
    {
        // Includes ordinary conversation. Keep this count outside team totals
        // so a direct answer or an unidentified post never inflates outreach.
        $count=0;
        foreach($this->rows('assistant',2048,"SELECT id FROM chat_messages WHERE conversation_id=?
            AND role='assistant' AND user_id IS NULL AND created_at>=? AND created_at<?",
            [$this->scope[2],gmdate('Y-m-d H:i:s',$this->start),gmdate('Y-m-d H:i:s',$this->end)]) as $row)
            if(!isset($this->messages[(int)$row['id']]))++$count;
        if(!isset($this->issues['assistant_limit']))$this->unlinked=$count;
    }

    private function posts():void
    {
        $verified=[];
        foreach(array_chunk(array_filter($this->messages),300,true) as $page){
            $marks=self::marks($page);
            foreach($this->rows('post',300,"SELECT id,created_at FROM chat_messages WHERE conversation_id=? AND id IN ($marks)
                AND role='assistant' AND user_id IS NULL",[$this->scope[2],...array_keys($page)]) as $row){
                $message=(int)$row['id'];$at=vp3_specialist_task_epoch_v1($row['created_at']);
                if(!$at){$this->issue('post_time');continue;}
                if($at>=$this->end)continue;
                $role=$verified[$message]=$page[$message];
                if($this->event($role,'posted',$at))++$this->roles[$role][$this->origins[$message]??'unknown_origin'];
            }
        }
        $this->messages=$verified;
        if(!$this->replyPosts)return;
        $marks=self::marks($this->replyPosts);
        foreach($this->rows('reply',512,"SELECT id,created_at FROM chat_messages WHERE conversation_id=? AND user_id=?
            AND role='user' AND id IN ($marks)",[$this->scope[2],$this->scope[0],...array_keys($this->replyPosts)]) as $row){
            $post=$this->replyPosts[(int)$row['id']];
            if(isset($verified[$post])&&$this->event($verified[$post],'replies',vp3_specialist_task_epoch_v1($row['created_at']))){
                $this->creditedReplies[(int)$row['id']]=true;
                if(($this->staleTurns[(int)$row['id']]??0)===$post)++$this->roles[$verified[$post]]['stale_replies'];
            }
        }
    }

    // A reply to an older card belongs to the window of the owner turn.
    // The receipt verifier checks both ends of the link and all native proofs.
    private function findingReplies():void
    {
        $turns=[];
        foreach($this->rows('finding_reply',512,"SELECT id,created_at FROM chat_messages WHERE conversation_id=? AND user_id=?
            AND role='user' AND created_at>=? AND created_at<? AND INSTR(context_json,'finding_reply_v2')>0 ORDER BY id DESC",
            [$this->scope[2],$this->scope[0],gmdate('Y-m-d H:i:s',$this->start),gmdate('Y-m-d H:i:s',$this->end)]) as $row){
            $turns[(int)$row['id']]=vp3_specialist_task_epoch_v1($row['created_at']);
        }
        if(!$turns)return;
        require_once __DIR__.'/agent-finding-replies-v2.php';
        foreach(array_chunk(array_keys($turns),200) as $chunk){
            foreach(vp3_finding_receipts_v3($this->db,$this->scope[0],$this->scope[1],$this->scope[2],$chunk) as $id=>$proof){
                $role=$proof['role'];$field='finding_'.$proof['disposition'];
                if(($this->epochs[$role]??null)!==$proof['authority']||$proof['revision']!==$this->scope[3]
                    ||!isset($this->roles[$role][$field])||isset($this->creditedReplies[$id]))continue;
                if($this->event($role,'replies',$turns[$id]))++$this->roles[$role][$field];
            }
        }
    }

    /** The pending queue is transient. A transport acceptance is not a
     * display. Only message-linked Main Feed browser evidence is measurable. */
    private function previousPostRuns():void
    {
        // Only late transport receipts need this extra lookup. A Chat
        // context supplies candidate IDs, never independent proof of a post.
        $run="JSON_EXTRACT(CASE WHEN JSON_VALID(m.context_json) THEN m.context_json ELSE '{}' END,'$.initiative_run_id')";
        foreach($this->rows('push_link',256,"SELECT $run AS origin FROM vp3_main_push_v1 b
            JOIN vp3_main_receipts_v2 p ON p.installation=b.installation
            JOIN chat_messages m ON m.id=p.message_id AND m.conversation_id=b.conversation_id
            WHERE b.owner_user_id=? AND b.agent_id=? AND b.conversation_id=? AND m.role='assistant' AND m.user_id IS NULL
            AND p.category IN ('agent_post','chat') AND p.attempt_epoch>=? AND p.attempt_epoch<?
            AND (p.accepted_epoch>=? OR p.observed_epoch>=? OR p.opened_epoch>=?)",
            [$this->scope[0],$this->scope[1],$this->scope[2],$this->start-86400,$this->start,$this->start,$this->start,$this->start]) as $row){
            if((int)$row['origin']>0)$this->replies[(int)$row['origin']]??=[];
        }
    }

    private function push(bool $pending):void
    {
        $source=$pending?'vp3_main_pending_v2':'vp3_main_receipts_v2';
        $fields=$pending?'source_ref,created_epoch':'message_id,p.attempt_epoch,p.accepted_epoch,observed_epoch,opened_epoch,outcome';
        $filter=$pending?"kind='agent_post' AND created_epoch>=? AND created_epoch<?":
            "category IN ('agent_post','chat') AND p.attempt_epoch>=? AND p.attempt_epoch<?
            AND (p.attempt_epoch>=".(int)$this->start." OR p.accepted_epoch>=".(int)$this->start."
                OR p.observed_epoch>=".(int)$this->start." OR p.opened_epoch>=".(int)$this->start.")";
        // A delayed tap is accepted for 24 hours. The exact post still
        // needs its independent owner, role and binding proof.
        $since=$pending?$this->start:$this->start-86400;
        foreach($this->rows('push',2048,"SELECT $fields FROM vp3_main_push_v1 b JOIN $source p ON p.installation=b.installation
            WHERE b.owner_user_id=? AND b.agent_id=? AND b.conversation_id=? AND $filter",
            [$this->scope[0],$this->scope[1],$this->scope[2],$since,$this->end]) as $row){
            $id=$row[$pending?'source_ref':'message_id'];
            if((string)(int)$id!==(string)$id||!isset($this->messages[(int)$id]))continue;
            $r=&$this->roles[$this->messages[(int)$id]];
            if($pending){++$r['push_queued'];continue;}
            if($this->in((int)$row['attempt_epoch'])){
                ++$r['push_attempted'];
                if(in_array($row['outcome'],['failed','gone','invalid'],true))++$r['push_failed'];
            }
            if($this->in((int)$row['accepted_epoch']))++$r['push_accepted'];
            if($this->in((int)$row['observed_epoch'])&&in_array($row['outcome'],['shown','opened'],true))++$r['push_displayed'];
            if($this->in((int)$row['opened_epoch']))++$r['push_opened'];
        }
    }

    /** One ledger row is one call. Never multiply OB1's planner tokens by
     * the number of reviewed roles. Ignore unbound calls from the same chat. */
    private function usage():void
    {
        foreach($this->rows('usage',3072,"SELECT run_id,specialist_key,service_key,service_job_key,usage_known,total_tokens,
            cost_currency,estimated_cost_micros,latency_ms FROM ai_execution_ledger
            WHERE user_id=? AND CAST(COALESCE(agent_id,0) AS CHAR)=? AND conversation_id=?
            AND run_id>0 AND source IN ('user_provider','vp3_cloud','homeserver_local')
            AND service_status<>'legacy' AND created_at>=? AND created_at<?",
            [$this->scope[0],(string)$this->scope[1],$this->scope[2],gmdate('Y-m-d H:i:s',$this->start),
                gmdate('Y-m-d H:i:s',$this->end)]) as $row){
            $id=(int)$row['run_id'];$role=$this->runs[$id]??null;
            if(!$role||(($row['specialist_key']??'')!==''&&$row['specialist_key']!==$role)
                ||($row['service_key']==='initiative'&&$row['service_job_key']!==hash('sha256','run:'.$id)))continue;
            $r=&$this->roles[$role];++$r['calls'];
            if((int)$row['usage_known']===1&&$row['total_tokens']!==null&&(int)$row['total_tokens']>=0){
                ++$r['measured'];$r['tokens']+=(int)$row['total_tokens'];
            }
            if($row['cost_currency']==='USD'&&$row['estimated_cost_micros']!==null&&(int)$row['estimated_cost_micros']>=0){
                ++$r['priced'];$r['cost_micros']+=(int)$row['estimated_cost_micros'];
            }
            if($row['latency_ms']!==null&&(int)$row['latency_ms']>=0){
                ++$r['timed'];$r['latency_sum']+=(int)$row['latency_ms'];
            }
        }
    }

    /** Reconcile whole runs to the exact verified result IDs, including
     * retries before the window. Shared OB1 runs contribute only once. */
    private function resultUsage():void
    {
        foreach(array_chunk($this->resultIds,128,true) as $ids){
            $usage=[];$unknown=[];
            foreach($this->rows('result_usage',3072,"SELECT run_id,specialist_key,service_key,service_job_key,usage_known,total_tokens
                FROM ai_execution_ledger WHERE user_id=? AND CAST(COALESCE(agent_id,0) AS CHAR)=? AND conversation_id=?
                AND run_id IN (".self::marks(array_keys($ids)).") AND created_at<? AND service_status<>'legacy'
                AND source IN ('user_provider','vp3_cloud','homeserver_local')",
                [$this->scope[0],(string)$this->scope[1],$this->scope[2],...array_keys($ids),gmdate('Y-m-d H:i:s',$this->end)]) as $row){
                $id=(int)$row['run_id'];
                if(!isset($ids[$id])||(($row['specialist_key']??'')!==''&&$row['specialist_key']!==$ids[$id])
                    ||($row['service_key']==='initiative'&&$row['service_job_key']!==hash('sha256','run:'.$id)))continue;
                if((int)$row['usage_known']!==1||$row['total_tokens']===null||(int)$row['total_tokens']<0)$unknown[$id]=true;
                else $usage[$id]=($usage[$id]??0)+(int)$row['total_tokens'];
            }
            foreach(array_diff_key($usage,$unknown) as $id=>$tokens){
                ++$this->roles[$ids[$id]]['measured_results'];
                $this->roles[$ids[$id]]['result_tokens']+=$tokens;
            }
        }
    }

    private function finish(array $r,array $times,array $handoff):array
    {
        $r['responses']=$r['feedback']+$r['replies'];
        $terminal=$r['completed']+$r['failed'];
        $r['success_pct']=$terminal?round(100*$r['completed']/$terminal,1):null;
        if(!$r['calls']||$r['measured']!==$r['calls'])$r['tokens']=null;
        if(!$r['calls']||$r['priced']!==$r['calls'])$r['cost_micros']=null;
        $r['latency_ms']=$r['timed']?round($r['latency_sum']/$r['timed']):null;
        if(!$r['completed']||$r['measured_results']!==$r['completed'])$r['result_tokens']=null;
        $r['tokens_per_result']=$r['result_tokens']!==null?round($r['result_tokens']/$r['completed'],1):null;
        sort($times,SORT_NUMERIC);$n=count($times);
        $r['pickup_seconds']=$n?($times[intdiv($n-1,2)]+$times[intdiv($n,2)])/2:null;
        $r['max_pickup_seconds']=$n?max($times):null;
        $r['p95_pickup_seconds']=$n?$times[(int)ceil($n*.95)-1]:null;
        $r['pickup_samples']=$n;
        sort($handoff,SORT_NUMERIC);
        $r['handoff_samples']=$n=count($handoff);
        $r['p95_handoff_seconds']=$n?$handoff[(int)ceil($n*.95)-1]:null;
        unset($r['priced'],$r['latency_sum'],$r['timed']);
        if(($r['eligible']??true)===false){
            foreach($r as $field=>$value)if($field!=='eligible'&&$field!=='label')$r[$field]=null;
        }
        return $this->missing+$r;
    }

    public function read():array
    {
        $this->collect('journal','inspections ready_checks queue_only unconfigured limited findings acknowledgments',fn()=>$this->journal());
        $this->collect('handoff','handoffs received resolved changed_handoffs unchanged_handoffs partial_handoffs '.self::HANDOFF,fn()=>$this->exchanges());
        $this->collect('reply','responses replies stale_replies',fn()=>$this->ownerReplies());
        $this->collect('push_link',self::PUSH,fn()=>$this->previousPostRuns());
        $this->collect('workflow','reviews assignments started plan_started prepare_started completed failed retries held private outputs superseded success_pct pickup_seconds max_pickup_seconds p95_pickup_seconds pickup_samples '.
            self::DIAGNOSTICS.' '.self::USAGE.' '.self::REVIEWS.' responses replies',fn()=>$this->workflows());
        $this->collect('native','native',fn()=>$this->native());
        $this->collect('owner','responses feedback decisions held_decisions private_decisions proposals '.self::FEEDBACK,fn()=>$this->ownerFeedback());
        $this->collect('post','posted responses replies stale_replies push_queued '.self::PUSH.' '.self::ORIGINS,fn()=>$this->posts());
        $this->collect('finding_reply',self::FINDINGS.' responses replies',fn()=>$this->findingReplies());
        if(!isset($this->issues['post_unavailable']))$this->collect('assistant','',fn()=>$this->unlinked());
        $this->collect('push_queue','push_queued',fn()=>$this->push(true));
        $this->collect('push',self::PUSH,fn()=>$this->push(false));
        $this->collect('usage',self::USAGE,fn()=>$this->usage());
        $this->collect('result_usage','result_tokens measured_results tokens_per_result',fn()=>$this->resultUsage());
        $totals=self::blank();$times=[];
        foreach($this->roles as $role=>$r){
            foreach($totals as $field=>$value){
                if($field==='last_at')$totals[$field]=max($value,$r[$field]);
                else $totals[$field]+=$r[$field];
            }
            $samples=$this->pickups[$role]??[];
            array_push($times,...$samples);
            $this->roles[$role]=$this->finish($r,$samples,$this->handoffTimes[$role]??[])+[
                'requested_receipts'=>($this->unavailable[$role]??'')==='on_request'&&!isset($this->missing['completed'])
                    ?count($this->requestedResults[$role]??[]):null,
                'availability'=>$r['eligible']?'enabled':($this->unavailable[$role]??'access_unavailable'),
                'review'=>$this->latestReview[$role]??null,
                'next_hold_check'=>$this->nextCheck[$role]??null,
                'rule_at'=>$this->ruleAt[$role]??null,'finding_at'=>$this->latestFinding[$role]??null,
                'fresh_at'=>$this->fresh[$role]??null,'observation'=>$this->status[$role]??null,'hold_reasons'=>$r['eligible']?($this->holds[$role]??[]):null,
            ];
        }
        return ['start'=>$this->start,'end'=>$this->end,'roles'=>$this->roles,'totals'=>$this->finish($totals,$times,array_merge([],...array_values($this->handoffTimes))),
            'leadership'=>$this->leadership,'observer_queries'=>$this->window?$this->diagnosticCost:null,
            'routing'=>$this->routing,'site_handoffs'=>$this->siteHandoffs,'unlinked_assistant'=>$this->unlinked,'partial'=>(bool)$this->issues,'issues'=>array_keys($this->issues)];
    }
}
