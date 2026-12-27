<?php
declare(strict_types=1);

require_once __DIR__.'/ddd-productivity-v1.php';
require_once __DIR__.'/ddd-productivity-sources-v1.php';
require_once __DIR__.'/agent-specialist-diagnostics-v1.php';

/** Read the authorized worker's durable facts. Never run the worker or invoke
 * a notification, delivery, model, schema installer or source adapter here. */
function vp3_ddd_metrics_v10(PDO $db,array $user,array $binding,int $start,int $end):array
{
    if($start<1||$end<=$start||$end-$start>86400)throw new InvalidArgumentException('Invalid measurement window.',422);
    [$live,$scope,$grants,$epochs]=vp3_loop_scope_v1($db,$user,$binding);
    $metrics=(new Vp3DddMetricsV10($db,$live,$binding,$scope,$grants,$epochs,$start,$end))->read();
    if(vp3_loop_scope_v1($db,$user,$binding)[3]!=$epochs)throw new RuntimeException('Measurement scope changed.',409);
    return $metrics;
}

final class Vp3DddMetricsV10
{
    private const COUNTS='inspections reviews acknowledgments assignments started completed failed retries held private superseded handoffs received resolved posted responses replies feedback events calls measured push_queued push_attempted push_accepted push_failed push_displayed push_opened';
    private const DIAGNOSTICS='storage_contention source_changed source_unverified';
    private const USAGE='calls measured tokens cost_micros latency_ms tokens_per_result';
    private const PUSH='push_attempted push_accepted push_failed push_displayed push_opened';
    private const RUN_LIMIT=1536;
    private array $roles=[],$issues=[],$missing=[],$messages=[],$runs=[],$replies=[],$pickups=[],$fences=[];
    private bool $sqlite;

    public function __construct(private PDO $db,private array $live,private array $binding,private array $scope,
        private array $grants,private array $epochs,private int $start,private int $end)
    {
        $this->sqlite=$db->getAttribute(PDO::ATTR_DRIVER_NAME)==='sqlite';
        foreach(vp3_prod_roles_v1() as $role=>$label){
            $eligible=isset($epochs[$role]);
            $this->roles[$role]=compact('label','eligible')+self::blank();
        }
    }

    private static function blank():array
    {
        return array_fill_keys(explode(' ',self::COUNTS.' '.self::DIAGNOSTICS.' tokens cost_micros priced latency_sum timed'),0)+['last_at'=>null];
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
        $q=$this->db->prepare($sql.' LIMIT '.($cap+1));
        $q->execute($args);
        try{
            while($row=$q->fetch(PDO::FETCH_ASSOC)){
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

    private function link(int $message,string $role):void
    {
        if($message<1||!isset($this->epochs[$role]))return;
        if(isset($this->messages[$message])&&$this->messages[$message]!==$role){
            $this->messages[$message]='';$this->issue('post_conflict');return;
        }
        $this->messages[$message]=$role;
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
                    $this->link((int)$row['message_id'],$role);
                continue;
            }
            if($row['authority']!==$this->epochs[$role])continue;
            if($row['kind']==='inspection'&&in_array($row['status'],['ready','limited','queue_only','unconfigured'],true))
                $this->event($role,'inspections',(int)$row['observed_epoch']);
            if((int)$row['run_id']>0&&(int)$row['ob1_epoch']>=(int)$row['observed_epoch'])
                $this->event($role,'acknowledgments',(int)$row['ob1_epoch']);
        }
    }

    /** Newest lifecycle state for each durable edge, across retained slots and the current worker turn. */
    private function exchanges():void
    {
        $edges=$issues=[];
        $loop=vp3_loop_load_v1($this->db,$this->scope,$this->epochs);
        if(!$loop)$this->issue('loop_missing');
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
        if(!$history&&!$loop){$this->issue('handoff_missing','handoffs received resolved');return;}
        foreach($edges as $e){
            if(!isset($e['from'],$e['role'],$e['start'],$e['received'],$e['completed'])){$this->issue('handoff_data');continue;}
            $this->event($e['from'],'handoffs',$e['start']);
            $this->event($e['role'],'received',$e['received']);
            if($e['received']&&$e['completed']>=$e['received']&&!in_array($e['status'],['withdrawn','pending','unavailable'],true))
                $this->event($e['role'],'resolved',$e['completed']);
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
        foreach($this->rows('reply',512,"SELECT run_id,event_type,metadata_json FROM agent_workflow_events
            WHERE owner_user_id=? AND created_at>=$when AND created_at<$when
            AND ((event_type='initiative_owner_decision' AND actor_kind='owner') OR
                 (event_type='initiative_reported' AND actor_kind='system'))",[$this->scope[0],$this->start-3600,$this->end]) as $row){
            if($row['event_type']==='initiative_reported'){
                $this->replies[(int)$row['run_id']]??=[];continue;
            }
            $meta=json_decode((string)$row['metadata_json'],true,8);
            $post=$meta['message_id']??0;$reply=$meta['reply_message_id']??0;
            if(is_int($post)&&is_int($reply)&&$post>0&&$reply>$post)$this->replies[(int)$row['run_id']][$reply]=$post;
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
                if(!is_string($role)||!isset($this->epochs[$role]))continue;
                if($role!=='ob1'&&($goal['_specialist_management']??null)!==vp3_specialist_runtime_stamp_v1($this->grants[$role]))continue;
                try{if($guard!==vp3_role_guard_v3($this->live,$goal,$row['capability_key']))continue;}
                catch(Throwable){$this->issue('workflow_authority');continue;}
                $id=(int)$row['id'];$at=(int)$row['created'];$started=vp3_specialist_task_epoch_v1($row['started']);
                unset($row['goal']);
                $accepted[$id]=$row+compact('role');
                $this->runs[$id]=$role;
                $this->event($role,'assignments',$at);
                if($this->event($role,'started',$started)&&$at>0&&$started>=$at)$this->pickups[$role][]=$started-$at;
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
            $in=$this->event($role,'completed',$at);
            if($run['capability_key']==='initiative.plan'){
                if(!$in||$role!=='ob1')continue;
                $reviews=vp3_review_safe_v8($result['role_reviews_v8']??[]);
                foreach($reviews as $reviewed=>$review){
                    if(($this->fences[$reviewed]??null)!==$review['fence'])continue;
                    $advisor=$review['comparison']['advisor']??null;
                    if($advisor!==null&&($this->fences[$advisor]??null)!==$review['comparison']['authority'])continue;
                    $this->event($reviewed,'reviews',$at);
                }
                continue;
            }
            $delivery=$result['initiative_delivery']??null;
            if($delivery==='delivered'&&is_int($result['initiative_message_id']??null)){
                $message=$result['initiative_message_id'];
                $this->link($message,$role);
                foreach($this->replies[$id]??[] as $reply=>$post)if($post===$message)$this->replyPosts[$reply]=$post;
            }
            if($in&&($result['effect_state']??'')==='private_draft_ready'){
                if($delivery==='private')++$this->roles[$role]['private'];
                if(in_array($delivery,['pending','withheld'],true))++$this->roles[$role]['held'];
            }
        }
        foreach($runs as $id=>$run)if(in_array($run['status'],['completed','failed'],true)
            &&!isset($seen[$id][(int)$run['attempt_count']]))$this->issue('receipt_missing');
    }
    private array $replyPosts=[];

    private function ownerFeedback():void
    {
        $eligible=[];
        $rows=vp3_owner_rows_v6($this->db,$this->scope,time(),limit:513);
        if(count($rows)>512){
            $boundary=array_pop($rows);
            if((int)$boundary['changed_epoch']>=$this->start-3600)$this->issue('decision_limit');
        }
        foreach($rows as $row){
            $role=$row['role_id'];$key=$row['decision_id'];
            if(!isset($this->epochs[$role])||!in_array($row['kind'],['work','report','opportunity','ob1_adjustment'],true)
                ||vp3_owner_key_v6($this->scope,$role,$row['kind'],$row['report_id'])!==$key
                ||!vp3_owner_visible_v6($this->live,$row,$this->grants,$this->epochs))continue;
            $eligible[$key]=[$role,(int)$row['version_no']];
            $this->link((int)$row['message_id'],$role);
        }
        if(!$eligible)return;
        $marks=self::marks($eligible);
        foreach($this->rows('feedback',1024,"SELECT decision_id,version_no,observed_epoch FROM vp3_owner_feedback_v6
            WHERE decision_id IN ($marks) AND observed_epoch>=? AND observed_epoch<?
            AND action_name IN ('useful','unhelpful','correct','accept','decline','dismiss','snooze','performed')",
            [...array_keys($eligible),$this->start,$this->end]) as $row){
            [$role,$version]=$eligible[$row['decision_id']];
            if((int)$row['version_no']<=$version)$this->event($role,'feedback',(int)$row['observed_epoch']);
        }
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
                $this->event($role,'posted',$at);
            }
        }
        $this->messages=$verified;
        if(!$this->replyPosts)return;
        $marks=self::marks($this->replyPosts);
        foreach($this->rows('reply',512,"SELECT id,created_at FROM chat_messages WHERE conversation_id=? AND user_id=?
            AND role='user' AND id IN ($marks)",[$this->scope[2],$this->scope[0],...array_keys($this->replyPosts)]) as $row){
            $post=$this->replyPosts[(int)$row['id']];
            if(isset($verified[$post]))$this->event($verified[$post],'replies',vp3_specialist_task_epoch_v1($row['created_at']));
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

    private function finish(array $r,array $times):array
    {
        $r['responses']=$r['feedback']+$r['replies'];
        $terminal=$r['completed']+$r['failed'];
        $r['success_pct']=$terminal?round(100*$r['completed']/$terminal,1):null;
        if(!$r['calls']||$r['measured']!==$r['calls'])$r['tokens']=null;
        if(!$r['calls']||$r['priced']!==$r['calls'])$r['cost_micros']=null;
        $r['latency_ms']=$r['timed']?round($r['latency_sum']/$r['timed']):null;
        $r['tokens_per_result']=$r['tokens']!==null&&$r['completed']?round($r['tokens']/$r['completed'],1):null;
        sort($times,SORT_NUMERIC);$n=count($times);
        $r['pickup_seconds']=$n?($times[intdiv($n-1,2)]+$times[intdiv($n,2)])/2:null;
        unset($r['priced'],$r['latency_sum'],$r['timed']);
        if(($r['eligible']??true)===false){
            foreach($r as $field=>$value)if($field!=='eligible'&&$field!=='label')$r[$field]=null;
        }
        return $this->missing+$r;
    }

    public function read():array
    {
        $this->collect('journal','inspections acknowledgments',fn()=>$this->journal());
        $this->collect('handoff','handoffs received resolved',fn()=>$this->exchanges());
        $this->collect('reply','responses replies',fn()=>$this->ownerReplies());
        $this->collect('push_link',self::PUSH,fn()=>$this->previousPostRuns());
        $this->collect('workflow','reviews assignments started completed failed retries held private superseded success_pct pickup_seconds '.
            self::DIAGNOSTICS.' '.self::USAGE.' responses replies',fn()=>$this->workflows());
        $this->collect('owner','responses feedback',fn()=>$this->ownerFeedback());
        $this->collect('post','posted responses replies push_queued '.self::PUSH,fn()=>$this->posts());
        $this->collect('push_queue','push_queued',fn()=>$this->push(true));
        $this->collect('push',self::PUSH,fn()=>$this->push(false));
        $this->collect('usage',self::USAGE,fn()=>$this->usage());
        $totals=self::blank();$times=[];
        foreach($this->roles as $role=>$r){
            foreach($totals as $field=>$value){
                if($field==='last_at')$totals[$field]=max($value,$r[$field]);
                else $totals[$field]+=$r[$field];
            }
            $samples=$this->pickups[$role]??[];
            array_push($times,...$samples);
            $this->roles[$role]=$this->finish($r,$samples);
        }
        return ['start'=>$this->start,'end'=>$this->end,'roles'=>$this->roles,'totals'=>$this->finish($totals,$times),
            'partial'=>(bool)$this->issues,'issues'=>array_keys($this->issues)];
    }
}
