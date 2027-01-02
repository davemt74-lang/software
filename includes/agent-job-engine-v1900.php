<?php
declare(strict_types=1);

/**
 * VP3 Phase 19.0 — Durable Agent Job Engine.
 * Extends Phase 14 workflow runs; Agent Brain remains the decision layer.
 */
const VP3_AGENT_JOB_ENGINE_V1900='agent-job-engine-v1900-20260914';
const VP3_AGENT_JOB_DEFAULT_MAX_ATTEMPTS_V1900=3;
const VP3_AGENT_JOB_DEFAULT_RETRY_SECONDS_V1900=60;
const VP3_AGENT_JOB_DEFAULT_TIMEOUT_SECONDS_V1900=900;
const VP3_AGENT_JOB_DEFAULT_LEASE_SECONDS_V1900=120;
require_once __DIR__.'/agent-workflow-runs-v1400.php';
require_once __DIR__.'/agent-work-dependencies-v174.php';
require_once __DIR__.'/agent-objective-verification-v176.php';
require_once __DIR__.'/agent-specialist-native-v1.php';

function agent_job_engine_schema_ready_v1900(?PDO $pdo=null): bool
{
    $pdo??=db();if(!$pdo||!agent_workflow_schema_ready_v1400($pdo))return false;
    foreach(['next_attempt_at','lease_owner','lease_token','lease_expires_at','heartbeat_at','progress_percent','progress_message','max_attempts','retry_backoff_seconds','timeout_seconds'] as $c)if(!column_exists('agent_workflow_runs',$c))return false;
    foreach(['available_at','heartbeat_at','progress_percent','progress_message','max_attempts','timeout_seconds'] as $c)if(!column_exists('agent_workflow_actions',$c))return false;
    return table_exists('agent_workflow_action_dependencies')&&table_exists('agent_workflow_receipts');
}
function agent_job_engine_add_column_v1900(PDO $pdo,string $table,string $column,string $definition): void
{
    if(!column_exists($table,$column))$pdo->exec('ALTER TABLE `'.$table.'` ADD COLUMN `'.$column.'` '.$definition);
}
function agent_job_engine_index_exists_v1900(PDO $pdo,string $table,string $index): bool
{
    $s=$pdo->prepare('SHOW INDEX FROM `'.$table.'` WHERE Key_name=?');$s->execute([$index]);return (bool)$s->fetch();
}
function agent_job_engine_ensure_schema_v1900(?PDO $pdo=null): void
{
    $pdo??=db();if(!$pdo)throw new RuntimeException('Database connection is unavailable.');agent_workflow_ensure_schema_v1400($pdo);
    $runCols=[
        'next_attempt_at'=>'DATETIME NULL AFTER last_error_class','lease_owner'=>"VARCHAR(120) NOT NULL DEFAULT '' AFTER next_attempt_at",'lease_token'=>"CHAR(64) NOT NULL DEFAULT '' AFTER lease_owner",'lease_expires_at'=>'DATETIME NULL AFTER lease_token','heartbeat_at'=>'DATETIME NULL AFTER lease_expires_at','progress_percent'=>'TINYINT UNSIGNED NOT NULL DEFAULT 0 AFTER heartbeat_at','progress_message'=>"VARCHAR(500) NOT NULL DEFAULT '' AFTER progress_percent",'max_attempts'=>'INT UNSIGNED NOT NULL DEFAULT 3 AFTER progress_message','retry_backoff_seconds'=>'INT UNSIGNED NOT NULL DEFAULT 60 AFTER max_attempts','timeout_seconds'=>'INT UNSIGNED NOT NULL DEFAULT 900 AFTER retry_backoff_seconds'];
    foreach($runCols as $c=>$d)agent_job_engine_add_column_v1900($pdo,'agent_workflow_runs',$c,$d);
    $actionCols=['available_at'=>'DATETIME NULL AFTER error_class','heartbeat_at'=>'DATETIME NULL AFTER available_at','progress_percent'=>'TINYINT UNSIGNED NOT NULL DEFAULT 0 AFTER heartbeat_at','progress_message'=>"VARCHAR(500) NOT NULL DEFAULT '' AFTER progress_percent",'max_attempts'=>'INT UNSIGNED NOT NULL DEFAULT 3 AFTER progress_message','timeout_seconds'=>'INT UNSIGNED NOT NULL DEFAULT 900 AFTER max_attempts'];
    foreach($actionCols as $c=>$d)agent_job_engine_add_column_v1900($pdo,'agent_workflow_actions',$c,$d);
    if(!agent_job_engine_index_exists_v1900($pdo,'agent_workflow_runs','idx_agent_job_due'))$pdo->exec('CREATE INDEX idx_agent_job_due ON agent_workflow_runs (owner_user_id,status,next_attempt_at,lease_expires_at,id)');
    if(!agent_job_engine_index_exists_v1900($pdo,'agent_workflow_actions','idx_agent_job_action_due'))$pdo->exec('CREATE INDEX idx_agent_job_action_due ON agent_workflow_actions (run_id,status,sequence_no,available_at,id)');
    $pdo->exec("CREATE TABLE IF NOT EXISTS agent_workflow_action_dependencies (id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,run_id BIGINT UNSIGNED NOT NULL,owner_user_id INT UNSIGNED NOT NULL,action_id BIGINT UNSIGNED NOT NULL,depends_on_action_id BIGINT UNSIGNED NOT NULL,created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,UNIQUE KEY uq_agent_job_dependency (action_id,depends_on_action_id),INDEX idx_agent_job_dependency_run (run_id,action_id),CONSTRAINT fk_agent_job_dependency_run FOREIGN KEY (run_id) REFERENCES agent_workflow_runs(id) ON DELETE CASCADE,CONSTRAINT fk_agent_job_dependency_action FOREIGN KEY (action_id) REFERENCES agent_workflow_actions(id) ON DELETE CASCADE,CONSTRAINT fk_agent_job_dependency_on_action FOREIGN KEY (depends_on_action_id) REFERENCES agent_workflow_actions(id) ON DELETE CASCADE,CONSTRAINT fk_agent_job_dependency_owner FOREIGN KEY (owner_user_id) REFERENCES users(id) ON DELETE CASCADE) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    $pdo->exec("CREATE TABLE IF NOT EXISTS agent_workflow_receipts (id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,run_id BIGINT UNSIGNED NOT NULL,action_id BIGINT UNSIGNED NOT NULL,owner_user_id INT UNSIGNED NOT NULL,receipt_key CHAR(64) NOT NULL,executor VARCHAR(24) NOT NULL DEFAULT 'cloud',worker_id VARCHAR(120) NOT NULL DEFAULT '',attempt_no INT UNSIGNED NOT NULL DEFAULT 1,status VARCHAR(24) NOT NULL DEFAULT 'completed',summary VARCHAR(500) NOT NULL DEFAULT '',result_json MEDIUMTEXT NULL,error_class VARCHAR(80) NOT NULL DEFAULT '',created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,UNIQUE KEY uq_agent_job_owner_receipt (owner_user_id,receipt_key),INDEX idx_agent_job_receipt_run (run_id,action_id,id),CONSTRAINT fk_agent_job_receipt_run FOREIGN KEY (run_id) REFERENCES agent_workflow_runs(id) ON DELETE CASCADE,CONSTRAINT fk_agent_job_receipt_action FOREIGN KEY (action_id) REFERENCES agent_workflow_actions(id) ON DELETE CASCADE,CONSTRAINT fk_agent_job_receipt_owner FOREIGN KEY (owner_user_id) REFERENCES users(id) ON DELETE CASCADE) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
}
/**
 * Never borrow a long host timeout for a short worker operation. Restrict
 * both metadata and row-lock waits, including the very first statement.
 * Existing tighter limits and caller-owned transactions stay untouched.
 */
function vp3_job_wait_scope_v30(PDO $db,callable $work):mixed
{
    if($db->inTransaction())return $work();
    $driver=$db->getAttribute(PDO::ATTR_DRIVER_NAME);
    if($driver==='mysql'){
        [$row,$metadata]=array_map('intval',$db->query('SELECT @@SESSION.innodb_lock_wait_timeout,@@SESSION.lock_wait_timeout')->fetch(PDO::FETCH_NUM));
        if($row<=1&&$metadata<=1)return $work();
        $restore="SET SESSION innodb_lock_wait_timeout=$row, SESSION lock_wait_timeout=$metadata";
        $db->exec("SET SESSION innodb_lock_wait_timeout=".min(1,$row).", SESSION lock_wait_timeout=".min(1,$metadata));
    }elseif($driver==='sqlite'){
        $ms=(int)$db->query('PRAGMA busy_timeout')->fetchColumn();
        if($ms<=750)return $work();
        $restore='PRAGMA busy_timeout='.$ms;
        $db->exec('PRAGMA busy_timeout=750');
    }else return $work();
    try{return $work();}
    finally{
        try{$db->exec($restore);}
        catch(PDOException $error){
            // A disconnected session has no settings left to restore.
            // Do not mask an exact receipt reconciled on a fresh connection.
            if(!in_array((int)($error->errorInfo[1]??0),[2006,2013,2055],true))throw $error;
        }
    }
}

/** Initiative attempts use the same immutable run/action reference across retries. */
function vp3_job_operation_v30(int $owner,int $run,int $action):string
{
    return substr(hash('sha256',"vp3-job|$owner|$run|$action"),0,24);
}

/** Only inspect while the run lock is held. An unreadable intent is not proof of safety. */
function vp3_job_pending_v30(PDO $db,int $owner,int $run,int $action,int $attempt):bool
{
    $q=$db->prepare("SELECT metadata_json FROM agent_workflow_events
        WHERE owner_user_id=? AND run_id=? AND event_type='model_intent' ORDER BY id DESC LIMIT 1");
    $q->execute([$owner,$run]);
    $raw=$q->fetchColumn();
    if($raw===false)return false;
    $event=json_decode((string)$raw,true);
    if(!is_int($event['attempt']??null)||!is_string($event['operation']??null)
        ||!preg_match('/^[a-f0-9]{24}$/D',$event['operation']))return true;
    return $event['operation']===vp3_job_operation_v30($owner,$run,$action)&&$event['attempt']>=$attempt;
}

function agent_job_retry_delay_v1900(int $attempt,int $baseSeconds): int{return min(3600,max(5,$baseSeconds)*(2**min(5,max(0,$attempt-1))));}
function agent_job_release_sql_v1900(): string{return "lease_owner='',lease_token='',lease_expires_at=NULL,heartbeat_at=NULL,current_action_id=NULL";}
function agent_job_control_ready_v1900(?PDO $pdo=null): bool
{
    $pdo??=db();if(!$pdo)return false;
    foreach(['work_priority','pause_requested_at','paused_at','paused_from_status'] as $c)if(!column_exists('agent_workflow_runs',$c))return false;
    return true;
}
function agent_job_pause_requested_v1900(array $run): bool{return trim((string)($run['pause_requested_at']??''))!=='';}
function agent_job_clear_control_state_v1900(PDO $pdo,int $uid,int $runId): void
{
    if(!agent_job_control_ready_v1900($pdo)||$uid<1||$runId<1)return;
    $pdo->prepare("UPDATE agent_workflow_runs SET pause_requested_at=NULL,paused_at=NULL,paused_from_status='' WHERE id=? AND owner_user_id=?")->execute([$runId,$uid]);
}

function agent_job_public_run_v1900(PDO $pdo,array $row,bool $history=false): array
{
    $out=agent_workflow_public_run_v1400($pdo,$row,$history);$out['job_engine_build']=VP3_AGENT_JOB_ENGINE_V1900;
    foreach(['next_attempt_at','heartbeat_at','lease_expires_at','progress_message'] as $k)$out[$k]=(string)($row[$k]??'');
    $out['progress_percent']=max(0,min(100,(int)($row['progress_percent']??0)));$out['max_attempts']=max(1,(int)($row['max_attempts']??3));$out['retry_backoff_seconds']=max(5,(int)($row['retry_backoff_seconds']??60));$out['timeout_seconds']=max(30,(int)($row['timeout_seconds']??900));
    if(agent_job_control_ready_v1900($pdo)){
        $out['work_priority']=max(1,min(100,(int)($row['work_priority']??50)));
        $out['pause_requested_at']=(string)($row['pause_requested_at']??'');
        $out['paused_at']=(string)($row['paused_at']??'');
        $out['paused_from_status']=(string)($row['paused_from_status']??'');
    }
    if(agent_objective_verification_schema_ready_v176($pdo)&&((string)($row['source_kind']??'')==='objective_plan')){
        $out['objective_verification_status']=(string)($row['objective_verification_status']??'');
        $out['objective_verification_summary']=(string)($row['objective_verification_summary']??'');
        $out['objective_verified_at']=(string)($row['objective_verified_at']??'');
        $out['objective_remediation_count']=(int)($row['objective_remediation_count']??0);
    }
    if($history&&table_exists('agent_workflow_receipts')){$s=$pdo->prepare('SELECT id,action_id,executor,worker_id,attempt_no,status,summary,error_class,created_at FROM agent_workflow_receipts WHERE run_id=? AND owner_user_id=? ORDER BY id DESC LIMIT 100');$s->execute([(int)($row['id']??0),(int)($row['owner_user_id']??0)]);$out['receipts']=$s->fetchAll()?:[];}
    return $out;
}
function agent_job_attach_dependencies_v1900(PDO $pdo,array $user,int $runId,array $priority): void
{
    $uid=(int)($user['id']??0);if($uid<1||$runId<1)return;$actions=agent_workflow_actions_v1400($pdo,$uid,$runId);$byKey=[];foreach($actions as $a)$byKey[(string)($a['action_key']??'')]=(int)$a['id'];
    $plan=is_array($priority['plan']??null)?$priority['plan']:[];$insert=$pdo->prepare('INSERT IGNORE INTO agent_workflow_action_dependencies (run_id,owner_user_id,action_id,depends_on_action_id) VALUES (?,?,?,?)');
    foreach((array)($plan['steps']??[]) as $step){if(!is_array($step))continue;$aid=(int)($byKey[(string)($step['id']??'')]??0);if($aid<1)continue;foreach((array)($step['depends_on']??[]) as $key){$dep=(int)($byKey[(string)$key]??0);if($dep>0&&$dep!==$aid)$insert->execute([$runId,$uid,$aid,$dep]);}}
}
function agent_job_enqueue_from_brain_v1900(PDO $pdo,array $user,array $priority,?int $agentId=null): array
{
    if(!agent_job_engine_schema_ready_v1900($pdo))throw new RuntimeException('Durable Agent Jobs are not ready. An administrator needs to run the Phase 19 upgrade.');$uid=(int)($user['id']??0);
    $run=agent_workflow_create_from_priority_v1400($pdo,$user,$priority,$agentId);$runId=(int)($run['id']??0);if($runId<1)return $run;
    $pdo->prepare("UPDATE agent_workflow_runs SET next_attempt_at=COALESCE(next_attempt_at,UTC_TIMESTAMP()),max_attempts=GREATEST(max_attempts,3),retry_backoff_seconds=GREATEST(retry_backoff_seconds,5),timeout_seconds=GREATEST(timeout_seconds,30) WHERE id=? AND owner_user_id=?")->execute([$runId,$uid]);
    $pdo->prepare("UPDATE agent_workflow_actions SET available_at=COALESCE(available_at,UTC_TIMESTAMP()),max_attempts=GREATEST(max_attempts,3),timeout_seconds=GREATEST(timeout_seconds,30) WHERE run_id=? AND owner_user_id=?")->execute([$runId,$uid]);agent_job_attach_dependencies_v1900($pdo,$user,$runId,$priority);
    $row=agent_workflow_row_v1400($pdo,$uid,$runId);if($row)agent_job_brain_memory_v1900($user,$row,'queued');return $row?agent_job_public_run_v1900($pdo,$row,true):$run;
}
function agent_job_dependencies_satisfied_v1900(PDO $pdo,int $uid,int $actionId): bool
{
    $s=$pdo->prepare("SELECT COUNT(*) FROM agent_workflow_action_dependencies d JOIN agent_workflow_actions a ON a.id=d.depends_on_action_id WHERE d.owner_user_id=? AND d.action_id=? AND a.status<>'completed'");$s->execute([$uid,$actionId]);return (int)$s->fetchColumn()===0;
}

/** Server-only claimant. Global sequence is locked before runtime affinity is checked. */
/** Job timestamps come from UTC_TIMESTAMP() or gmdate(). */
function agent_job_utc_timestamp_v1900(?string $value): int
{
    return $value === null || $value === '' ? 0 : (strtotime($value.' UTC') ?: 0);
}

/**
 * Event/receipt inserts acquire an InnoDB shared lock on users via their
 * foreign key. Take it before locking a run, just like the owner-first
 * Initiative save. Native specialist checks also update-lock the owner, so
 * request that mode up front instead of upgrading two concurrent readers.
 * The capability hint is never an authorization or a substitute for the
 * locked run and action checks.
 */
function agent_job_begin_owner_v1900(PDO $pdo,int $uid,int $runId,bool $nativeCheck=true):void
{
    $mysql=$pdo->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql';
    $mode=' LOCK IN SHARE MODE';
    // Read only the immutable routing hint before the transaction. Never
    // open a repeatable-read snapshot before waiting for the owner lock.
    if($mysql&&$nativeCheck){
        $hint=$pdo->prepare('SELECT capability_key FROM agent_workflow_runs WHERE id=? AND owner_user_id=?');
        $hint->execute([$runId,$uid]);
        if(vp3_specialist_native_capability_v1((string)$hint->fetchColumn())!==null)$mode=' FOR UPDATE';
    }
    $pdo->beginTransaction();
    if(!$mysql)return;
    $at=hrtime(true);
    try{
        $owner=$pdo->prepare('SELECT id FROM users WHERE id=?'.$mode);
        $owner->execute([$uid]);
        if((int)$owner->fetchColumn()!==$uid)throw new RuntimeException('Workflow owner unavailable.',403);
    }finally{
        if(class_exists('Vp3CloudProcessV1',false))Vp3CloudProcessV1::duration('db.owner_lock',$at);
    }
}

function agent_job_claim_run_v1900(PDO $pdo,array $user,int $runId,string $executor,string $workerId,int $leaseSeconds=VP3_AGENT_JOB_DEFAULT_LEASE_SECONDS_V1900): ?array
{
    return vp3_job_wait_scope_v30($pdo,static fn()=>agent_job_claim_run_bounded_v30($pdo,$user,$runId,$executor,$workerId,$leaseSeconds));
}
function agent_job_claim_run_bounded_v30(PDO $pdo,array $user,int $runId,string $executor,string $workerId,int $leaseSeconds=VP3_AGENT_JOB_DEFAULT_LEASE_SECONDS_V1900): ?array
{
    $uid=(int)($user['id']??0);$executor=strtolower(trim($executor));$workerId=agent_workflow_text_v1400($workerId,120);if($uid<1||$runId<1||!in_array($executor,['cloud','homeserver'],true)||$workerId===''||!agent_job_engine_schema_ready_v1900($pdo))return null;$leaseSeconds=max(30,min(900,$leaseSeconds));
    if(function_exists('vp3_cognitive_portfolio_claim_admission_v2480')){
        try{
            $portfolioAdmission=vp3_cognitive_portfolio_claim_admission_v2480($pdo,$user,$runId,$executor);
            if(empty($portfolioAdmission['allowed']))return null;
        }catch(Throwable $e){
            // Portfolio coordination is an admission policy over the existing
            // claimant, not a replacement availability dependency. Fail open
            // so an unavailable projection cannot deadlock already-authorized
            // durable work; leases/approvals/dependencies still gate execution.
        }
    }
    $claimAt=hrtime(true);
    if(method_exists('Vp3CloudProcessV1','claim'))Vp3CloudProcessV1::claim($runId);
    try{
        agent_job_begin_owner_v1900($pdo,$uid,$runId);
        if(method_exists('Vp3CloudProcessV1','ownerHold'))$release=Vp3CloudProcessV1::ownerHold($uid,'job');
        $run=agent_workflow_row_v1400($pdo,$uid,$runId,true);if(!$run||agent_workflow_owner_chat_action_v1400($run)||!in_array((string)$run['status'],['approved','executing'],true)||(int)($run['current_action_id']??0)>0){$pdo->rollBack();return null;}
        if(agent_job_control_ready_v1900($pdo)&&agent_job_pause_requested_v1900($run)){$pdo->rollBack();return null;}
        if(!agent_work_dependencies_satisfied_v174($pdo,$uid,$runId)){$pdo->rollBack();return null;}
        if(agent_job_utc_timestamp_v1900($run['lease_expires_at']??null)>time()||agent_job_utc_timestamp_v1900($run['next_attempt_at']??null)>time()){$pdo->rollBack();return null;}
        $s=$pdo->prepare("SELECT * FROM agent_workflow_actions WHERE run_id=? AND owner_user_id=? AND status='queued' ORDER BY sequence_no,id LIMIT 1 FOR UPDATE");$s->execute([$runId,$uid]);$action=$s->fetch();if(!$action||agent_workflow_owner_chat_action_v1400($action)){$pdo->rollBack();return null;}
        if((string)($action['execution_target']??'cloud')!==$executor){$pdo->rollBack();return null;}if(agent_job_utc_timestamp_v1900($action['available_at']??null)>time()||!agent_job_dependencies_satisfied_v1900($pdo,$uid,(int)$action['id'])){$pdo->rollBack();return null;}
        if (($specialistId=vp3_specialist_native_capability_v1((string)($run['capability_key']??'')))!==null) {
            try { vp3_specialist_native_job_v1($pdo,$user,$specialistId,true,'distributed',(string)$runId); }
            catch (Vp3SpecialistUnavailableV1 $denied) {
                $pdo->prepare("UPDATE agent_workflow_runs SET status='failed',last_error_class='specialist_unavailable',progress_message='Specialist settings changed' WHERE id=? AND owner_user_id=?")->execute([$runId,$uid]);
                $pdo->prepare("UPDATE agent_workflow_actions SET status='failed',error_class='specialist_unavailable' WHERE run_id=? AND owner_user_id=? AND status='queued'")->execute([$runId,$uid]);
                agent_workflow_event_v1400($pdo,$uid,$runId,'failed',(string)$run['status'],'failed','system','Specialist settings changed before dispatch.');
                $pdo->commit(); return null;
            }
        }
        $actionId=(int)$action['id'];$effectiveLease=min($leaseSeconds,max(30,(int)($action['timeout_seconds']??$run['timeout_seconds']??900)));$leaseId=hash('sha256',random_bytes(32));$expires=gmdate('Y-m-d H:i:s',time()+$effectiveLease);
        $pdo->prepare("UPDATE agent_workflow_actions SET status='executing',attempt_count=attempt_count+1,started_at=COALESCE(started_at,UTC_TIMESTAMP()),heartbeat_at=UTC_TIMESTAMP(),progress_percent=0,progress_message='' WHERE id=? AND owner_user_id=? AND status='queued'")->execute([$actionId,$uid]);
        $pdo->prepare("UPDATE agent_workflow_runs SET status='executing',current_action_id=?,attempt_count=attempt_count+1,started_at=COALESCE(started_at,UTC_TIMESTAMP()),lease_owner=?,lease_token=?,lease_expires_at=?,heartbeat_at=UTC_TIMESTAMP(),progress_percent=0,progress_message='Execution started' WHERE id=? AND owner_user_id=?")->execute([$actionId,$workerId,$leaseId,$expires,$runId,$uid]);
        agent_workflow_event_v1400($pdo,$uid,$runId,'job_claimed',(string)$run['status'],'executing','executor','Durable job lease claimed.',['action_id'=>$actionId,'executor'=>$executor,'worker_id'=>$workerId,'lease_seconds'=>$effectiveLease]);$pdo->commit();$action['status']='executing';$action['attempt_count']=(int)$action['attempt_count']+1;
        if(method_exists('Vp3CloudProcessV1','decision'))Vp3CloudProcessV1::decision('job','claimed');
        return ['run_id'=>$runId,'action'=>agent_workflow_public_action_v1400($action),'lease_token'=>$leaseId,'lease_expires_at'=>$expires,'worker_id'=>$workerId,'executor'=>$executor,'build'=>VP3_AGENT_JOB_ENGINE_V1900];
    }catch(Throwable $e){if($pdo->inTransaction())$pdo->rollBack();throw $e;}
    finally{
        if(isset($release))$release();
        if(class_exists('Vp3CloudProcessV1',false))Vp3CloudProcessV1::duration('db.job_claim',$claimAt);
    }
}
/** A per-host search hint, never a claim or a permission. A missing hint always restarts at the front. */
function agent_job_window_v2(string $scope,?int $next=null):int
{
    static $memory=[];
    $key=hash('sha256',$scope);
    $fallback=$memory[$key]??0;
    if($next!==null)$memory[$key]=$next;
    if(!function_exists('agent_runtime_v125_dir'))return $fallback;
    try{
        $path=agent_runtime_v125_dir('workers').'/window-'.$key.'.txt';
        if(is_link($path)||(!is_file($path)&&!$next))return $fallback;
        $handle=@fopen($path,$next===null?'rb':'c+b');
        if(!$handle)return $fallback;
        try{
            if(!flock($handle,($next===null?LOCK_SH:LOCK_EX)|LOCK_NB))return $fallback;
            if($next===null){
                $text=stream_get_contents($handle,16);
                return is_string($text)&&preg_match('/^[0-9]{1,8}$/D',$text)?(int)$text:0;
            }
            if($next!==$fallback||filesize($path)>0){
                @chmod($path,0600);
                if(ftruncate($handle,0))fwrite($handle,(string)$next);
            }
        }finally{fclose($handle);}
    }catch(Throwable $ignored){/* Storage loss does not alter authority. */}
    return $fallback;
}

/**
 * Keep the oldest owner first while rotating the next slot. A shortened minute pass
 * may use just those two positions because a Mission has its own reserved slot.
 */
function agent_job_fair_owners_v2(PDO $pdo,string $sql,array $params,int $limit,string $scope):array
{
    $read=static function(int $offset,int $count)use($pdo,$sql,$params):array{
        $stmt=$pdo->prepare($sql.' LIMIT '.$count.' OFFSET '.$offset);
        $stmt->execute($params);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    };
    $rows=$read(0,$limit+1);
    if(count($rows)<=$limit)return $rows;
    $head=$limit>1?1:0;
    $offset=max($head,agent_job_window_v2($scope));
    $count=$limit-$head;
    $slice=$offset===$head?array_slice($rows,$head,$count):$read($offset,$count);
    if(!$slice){
        $offset=$head;
        $slice=array_slice($rows,$head,$count);
    }
    // Moving one slot at a time keeps the first rotating slot fair even when the caller
    // can only use part of this page. Fill the last short page from the beginning.
    agent_job_window_v2($scope,$offset+1);
    return array_merge(array_slice($rows,0,$head),$slice,array_slice($rows,$head,$count-count($slice)));
}

function agent_job_claim_next_v1900(PDO $pdo,array $user,string $executor,string $workerId,int $limit=25,?string &$selection=null,?array $onlyRoles=null): ?array
{
    $selection='not_ready';
    if($onlyRoles!==null&&(!$onlyRoles||$executor!=='cloud'))return null;
    $uid=(int)($user['id']??0);
    if($uid<1||!agent_job_engine_schema_ready_v1900($pdo))return null;
    $limit=max(1,min(100,$limit));
    $control=agent_job_control_ready_v1900($pdo);
    $pauseSql=$control?' AND pause_requested_at IS NULL':'';
    $order=$control?'work_priority DESC,':'';
    // Cloud and Chat both admit older initiative work to the regular band.
    // Keep the early brief boost. No increase above urgent work, no changes
    // to leases, retry dates, permissions, protected commitments or stored priority.
    if($executor==='cloud'){
        $cutoff=$pdo->getAttribute(PDO::ATTR_DRIVER_NAME)==='sqlite'
            ?"datetime(CURRENT_TIMESTAMP,'-60 seconds')":"DATE_SUB(CURRENT_TIMESTAMP, INTERVAL 60 SECOND)";
        require_once __DIR__.'/agent-work-protocol-v1.php';
        $seconds=VP3_AGENT_PICKUP_SECONDS_V1;
        $aged=$pdo->getAttribute(PDO::ATTR_DRIVER_NAME)==='sqlite'
            ?"datetime(CURRENT_TIMESTAMP,'-$seconds seconds')":"DATE_SUB(CURRENT_TIMESTAMP, INTERVAL $seconds SECOND)";
        require_once __DIR__.'/agent-initiative-fairness-v1.php';
        $effective=$control?vp3_deadline_priority_sql_v9($pdo,''):'0';
        if($control)$order="CASE WHEN source_kind='agent_initiative' AND execution_target='cloud'
            AND capability_key IN ('initiative.plan','initiative.prepare') AND work_priority BETWEEN 0 AND 9
            AND created_at<=$aged THEN 10
            WHEN work_priority IN (0,1) AND execution_target='cloud'
            AND source_kind='agent_initiative' AND capability_key='initiative.prepare'
            AND JSON_EXTRACT(CASE WHEN JSON_VALID(goal) THEN goal ELSE '{}' END,'$.opportunity_lane')='brainstorm'
            THEN CASE WHEN created_at<=$cutoff THEN 10 ELSE 1 END ELSE $effective END DESC,";
        $eligible="source_kind='agent_initiative' AND execution_target='cloud'
            AND capability_key IN ('initiative.plan','initiative.prepare') AND created_at<=$aged"
            .($control?' AND work_priority BETWEEN 0 AND 10':'');
        $order.=vp3_initiative_fair_order_v1($pdo,$uid,$eligible,'','COALESCE(next_attempt_at,created_at),id');
    }
    $flag=$executor==='cloud'?",CASE WHEN $eligible THEN capability_key END AS fair_capability,
        CASE WHEN $eligible AND capability_key='initiative.prepare' THEN ".vp3_initiative_fair_role_sql_v1($pdo,'')." END AS fair_role":'';
    $params=[$uid];
    $independent='';
    if($onlyRoles!==null){
        // Filter before LIMIT. A long backlog in one family cannot hide
        // another role. The normal claimant still verifies every dependency.
        $marks=implode(',',array_fill(0,count($onlyRoles),'?'));
        $independent=" AND source_kind='agent_initiative' AND workflow_type='initiative' AND execution_target='cloud'
            AND status='approved' AND capability_key IN ('initiative.prepare','initiative.plan')
            AND ".vp3_initiative_fair_role_sql_v1($pdo,'')." IN ($marks)";
        array_push($params,...array_values($onlyRoles));
    }
    $sql="SELECT id,status$flag FROM agent_workflow_runs WHERE owner_user_id=? AND status IN ('approved','executing')
        AND current_action_id IS NULL{$pauseSql}{$independent} AND (next_attempt_at IS NULL OR next_attempt_at<=UTC_TIMESTAMP())
        AND (lease_expires_at IS NULL OR lease_expires_at<=UTC_TIMESTAMP())
        ORDER BY {$order}COALESCE(next_attempt_at,created_at),id";
    // Always reconsider the priority head. One additional Cloud window rotates past blocked work.
    // Read one extra ID only to tell a bounded search apart from reaching the end.
    $cloud=$executor==='cloud';
    $scope=($onlyRoles===null?'cloud-claims:':'initiative-extra:').$uid;
    $offset=0;
    $seen=false;
    for($page=0;$page<($cloud?2:1);$page++){
        $s=$pdo->prepare($sql.' LIMIT '.($limit+1).' OFFSET '.$offset);
        $s->execute($params);
        $rows=$s->fetchAll()?:[];
        $more=count($rows)>$limit;
        if($more)array_pop($rows);
        if($rows)$seen=true;
        if($rows&&function_exists('vp3_cognitive_commitment_rank_claims_v2540')){
            try{$rows=vp3_cognitive_commitment_rank_claims_v2540($pdo,$user,$executor,$rows);}catch(Throwable $ignored){}
        }
        if($rows&&function_exists('vp3_cognitive_budget_filter_claim_candidates_v2560')){
            try{$rows=vp3_cognitive_budget_filter_claim_candidates_v2560($pdo,$user,$executor,$rows);}
            catch(Throwable $ignored){if($onlyRoles!==null)return null;}
        }
        foreach($rows as $r){
            $claim=agent_job_claim_run_v1900($pdo,$user,(int)$r['id'],$executor,$workerId);
            if($claim){
                $selection='claimed';
                if($cloud&&!empty($r['fair_capability']))vp3_initiative_fair_claim_v1($uid,$r['fair_capability'],(string)($r['fair_role']??''));
                // Recheck this window next time. Removing a claimed row shifts later rows forward.
                if($offset>$limit)agent_job_window_v2($scope,$offset);
                return $claim;
            }
        }
        if(!$more||!$cloud){
            if($cloud&&$offset>$limit)agent_job_window_v2($scope,0);
            $selection=$offset>$limit?'search_deferred':($seen?'no_eligible_work':'no_work');
            return null;
        }
        if(!$page)$offset=max($limit,agent_job_window_v2($scope));
    }
    agent_job_window_v2($scope,$offset+$limit);
    $selection='search_deferred';
    return null;
}
function agent_job_heartbeat_v1900(PDO $pdo,array $user,int $runId,int $actionId,string $leaseToken,int $progress,string $message='',int $leaseSeconds=120): bool
{
    $uid=(int)($user['id']??0);$progress=max(0,min(99,$progress));$message=agent_workflow_text_v1400($message,500);if($uid<1||$runId<1||$actionId<1||!preg_match('/^[a-f0-9]{64}$/',$leaseToken))return false;$leaseSeconds=max(30,min(900,$leaseSeconds));$expires=gmdate('Y-m-d H:i:s',time()+$leaseSeconds);
    $s=$pdo->prepare("UPDATE agent_workflow_runs SET heartbeat_at=UTC_TIMESTAMP(),lease_expires_at=?,progress_percent=?,progress_message=? WHERE id=? AND owner_user_id=? AND status='executing' AND current_action_id=? AND lease_token=? AND lease_expires_at>=UTC_TIMESTAMP()");$s->execute([$expires,$progress,$message,$runId,$uid,$actionId,$leaseToken]);if($s->rowCount()!==1)return false;$pdo->prepare("UPDATE agent_workflow_actions SET heartbeat_at=UTC_TIMESTAMP(),progress_percent=?,progress_message=? WHERE id=? AND run_id=? AND owner_user_id=? AND status='executing'")->execute([$progress,$message,$actionId,$runId,$uid]);return true;
}
function agent_job_receipt_key_v1900(int $uid,int $runId,int $actionId,string $key): string
{
    $key=trim($key);if($key==='')throw new RuntimeException('A result idempotency key is required.');return hash('sha256',$uid.'|'.$runId.'|'.$actionId.'|'.$key);
}

/** Server-only receipt-backed result commit. */
function agent_job_record_result_v1900(PDO $pdo,array $user,int $runId,int $actionId,string $leaseToken,string $idempotencyKey,bool $success,string $summary,array $result=[],string $errorClass='',bool $retryable=true): array
{
    return vp3_job_wait_scope_v30($pdo,static fn()=>agent_job_record_result_bounded_v30($pdo,$user,$runId,$actionId,$leaseToken,$idempotencyKey,$success,$summary,$result,$errorClass,$retryable));
}
function agent_job_record_result_bounded_v30(PDO $pdo,array $user,int $runId,int $actionId,string $leaseToken,string $idempotencyKey,bool $success,string $summary,array $result=[],string $errorClass='',bool $retryable=true): array
{
    $uid=(int)($user['id']??0);if($uid<1)throw new RuntimeException('A signed-in account is required.');$receiptKey=agent_job_receipt_key_v1900($uid,$runId,$actionId,$idempotencyKey);$summary=agent_workflow_text_v1400($summary,500);$errorClass=agent_workflow_text_v1400($errorClass,80);$terminal='';$receiptId=0;
    $ownsTransaction=!$pdo->inTransaction();
    try{
        if($ownsTransaction){
            agent_job_begin_owner_v1900($pdo,$uid,$runId,$success);
            if(method_exists('Vp3CloudProcessV1','ownerHold'))$release=Vp3CloudProcessV1::ownerHold($uid,'job');
        }
        // The run serializes every transition. A currently leased, single-action
        // Initiative attempt has never committed this attempt-specific key:
        // committing it would release the lease in the same transaction.
        // Even a plain missing-key SELECT takes a gap lock at SERIALIZABLE.
        // Skip that probe for the active writer only. The unique key remains
        // authoritative. Replays always use a current read after the run lock.
        $receiptAt=hrtime(true);
        $run=agent_workflow_row_v1400($pdo,$uid,$runId,true);
        $active=($run['status']??'')==='executing'&&(int)($run['current_action_id']??0)===$actionId
            &&hash_equals((string)($run['lease_token']??''),$leaseToken);
        $newAttempt=$active&&($run['source_kind']??null)==='agent_initiative'
            &&in_array($run['capability_key']??null,['initiative.plan','initiative.prepare'],true)
            &&($run['execution_target']??null)==='cloud'
            &&$idempotencyKey==='v1910-cloud-'.$runId.'-'.$actionId.'-'.(int)($run['attempt_count']??0);
        $receipt=false;
        if(!$newAttempt){
            $e=$ownsTransaction&&$active
                ?$pdo->prepare('SELECT id FROM agent_workflow_receipts WHERE owner_user_id=? AND receipt_key=? LIMIT 1')
                :$pdo->prepare('SELECT * FROM agent_workflow_receipts WHERE owner_user_id=? AND receipt_key=? LIMIT 1 FOR UPDATE');
            $e->execute([$uid,$receiptKey]);
            $receipt=$e->fetch();
        }
        if(class_exists('Vp3CloudProcessV1',false))Vp3CloudProcessV1::duration('db.receipt',$receiptAt);
        if(is_array($receipt)){
            if(method_exists('Vp3CloudProcessV1','decision'))Vp3CloudProcessV1::decision('job','duplicate');
            if($ownsTransaction)$pdo->commit();
            if(isset($release)){$release();$release=null;}
            return ['duplicate'=>true,'receipt_id'=>(int)$receipt['id'],'run'=>$run?agent_job_public_run_v1900($pdo,$run,true):null,'build'=>VP3_AGENT_JOB_ENGINE_V1900];
        }
        if($run)agent_workflow_assert_generic_v1400($run);if(!$run||(string)$run['status']!=='executing'||(int)($run['current_action_id']??0)!==$actionId)throw new RuntimeException('Durable job action is not the active execution.');if(!hash_equals((string)($run['lease_token']??''),$leaseToken))throw new RuntimeException('Durable job lease is invalid.');if(agent_job_utc_timestamp_v1900($run['lease_expires_at']??null)<time())throw new RuntimeException('Durable job lease expired before result commit.');
        if ($success && ($specialistId=vp3_specialist_native_capability_v1((string)($run['capability_key']??'')))!==null) {
            try { vp3_specialist_native_job_v1($pdo,$user,$specialistId,true,'distributed',(string)$runId)->assertCurrent(); }
            catch (Vp3SpecialistUnavailableV1 $denied) {
                $success=false; $retryable=false; $result=[]; $errorClass='specialist_unavailable';
                $summary='Specialist settings changed before this result could be accepted.';
            }
        }
        $control=agent_job_control_ready_v1900($pdo);$pauseAfterCurrent=$control&&agent_job_pause_requested_v1900($run);
        $a=$pdo->prepare('SELECT * FROM agent_workflow_actions WHERE id=? AND run_id=? AND owner_user_id=? LIMIT 1 FOR UPDATE');$a->execute([$actionId,$runId,$uid]);$action=$a->fetch();if(!$action||(string)$action['status']!=='executing')throw new RuntimeException('Durable job action is not executing.');agent_workflow_assert_generic_v1400($action);$safe=$result?agent_workflow_public_json_v1400(agent_workflow_json_v1400($result),($run['source_kind']??'')==='agent_initiative'&&in_array($action['capability_key']??'',['initiative.plan','initiative.prepare'],true)):[];$attempt=(int)($action['attempt_count']??1);$max=max(1,(int)($action['max_attempts']??$run['max_attempts']??3));$receiptStatus=$success?'completed':(($retryable&&$attempt<$max)?'retry_scheduled':'failed');
        $pdo->prepare('INSERT INTO agent_workflow_receipts (run_id,action_id,owner_user_id,receipt_key,executor,worker_id,attempt_no,status,summary,result_json,error_class) VALUES (?,?,?,?,?,?,?,?,?,?,?)')->execute([$runId,$actionId,$uid,$receiptKey,(string)($action['execution_target']??'cloud'),(string)($run['lease_owner']??''),$attempt,$receiptStatus,$summary,$safe?agent_workflow_json_v1400($safe):null,$success?'':$errorClass]);$receiptId=(int)$pdo->lastInsertId();
        if($success){$pdo->prepare("UPDATE agent_workflow_actions SET status='completed',result_summary=?,result_json=?,error_class='',completed_at=UTC_TIMESTAMP(),heartbeat_at=UTC_TIMESTAMP(),progress_percent=100,progress_message='Completed' WHERE id=? AND owner_user_id=?")->execute([$summary,$safe?agent_workflow_json_v1400($safe):null,$actionId,$uid]);agent_workflow_event_v1400($pdo,$uid,$runId,'action_completed','executing','executing','executor',$summary!==''?$summary:'Workflow action completed.',['action_id'=>$actionId,'receipt_id'=>$receiptId]);$p=$pdo->prepare("SELECT COUNT(*) FROM agent_workflow_actions WHERE run_id=? AND owner_user_id=? AND status IN ('queued','approval_pending','executing')");$p->execute([$runId,$uid]);
            if((int)$p->fetchColumn()===0){
                // The receipt verifier compares the two completion times exactly.
                // Reuse the locked final action's time even if the second changed.
                $pdo->prepare("UPDATE agent_workflow_runs SET status='completed',".agent_job_release_sql_v1900().",
                    last_error_class='',next_attempt_at=NULL,progress_percent=100,progress_message='Completed',
                    completed_at=(SELECT completed_at FROM agent_workflow_actions WHERE id=? AND run_id=? AND owner_user_id=?)
                    WHERE id=? AND owner_user_id=?")->execute([$actionId,$runId,$uid,$runId,$uid]);
                if($control)agent_job_clear_control_state_v1900($pdo,$uid,$runId);
                agent_workflow_event_v1400($pdo,$uid,$runId,'completed','executing','completed','executor','Durable workflow completed with receipt-backed execution.',['receipt_id'=>$receiptId]);
                $terminal='completed';
            }
            elseif($pauseAfterCurrent){$pdo->prepare("UPDATE agent_workflow_runs SET status='paused',".agent_job_release_sql_v1900().",last_error_class='',next_attempt_at=COALESCE(next_attempt_at,UTC_TIMESTAMP()),progress_percent=0,progress_message='Paused after current action',pause_requested_at=NULL,paused_at=UTC_TIMESTAMP(),paused_from_status='approved' WHERE id=? AND owner_user_id=?")->execute([$runId,$uid]);agent_workflow_event_v1400($pdo,$uid,$runId,'paused','executing','paused','system','Workflow paused safely after the active leased action completed.',['action_id'=>$actionId,'receipt_id'=>$receiptId]);}
            else{$pdo->prepare("UPDATE agent_workflow_runs SET status='approved',".agent_job_release_sql_v1900().",next_attempt_at=UTC_TIMESTAMP(),progress_percent=0,progress_message='Ready for next action' WHERE id=? AND owner_user_id=?")->execute([$runId,$uid]);}}
        else{$errorClass=$errorClass!==''?$errorClass:'execution_failed';if($retryable&&$attempt<$max){$delay=agent_job_retry_delay_v1900($attempt,(int)($run['retry_backoff_seconds']??60));$when=gmdate('Y-m-d H:i:s',time()+$delay);$pdo->prepare("UPDATE agent_workflow_actions SET status='queued',result_summary=?,result_json=?,error_class=?,available_at=?,heartbeat_at=NULL,progress_percent=0,progress_message='Retry scheduled' WHERE id=? AND owner_user_id=?")->execute([$summary,$safe?agent_workflow_json_v1400($safe):null,$errorClass,$when,$actionId,$uid]);
                if($pauseAfterCurrent){$pdo->prepare("UPDATE agent_workflow_runs SET status='paused',".agent_job_release_sql_v1900().",last_error_class=?,next_attempt_at=?,progress_percent=0,progress_message='Paused · retry waiting',pause_requested_at=NULL,paused_at=UTC_TIMESTAMP(),paused_from_status='approved' WHERE id=? AND owner_user_id=?")->execute([$errorClass,$when,$runId,$uid]);agent_workflow_event_v1400($pdo,$uid,$runId,'paused','executing','paused','system','Workflow paused after the active action failed; bounded retry timing was preserved.',['action_id'=>$actionId,'receipt_id'=>$receiptId,'retry_at'=>$when,'error_class'=>$errorClass]);}
                else{$pdo->prepare("UPDATE agent_workflow_runs SET status='approved',".agent_job_release_sql_v1900().",last_error_class=?,next_attempt_at=?,progress_percent=0,progress_message='Retry scheduled' WHERE id=? AND owner_user_id=?")->execute([$errorClass,$when,$runId,$uid]);agent_workflow_event_v1400($pdo,$uid,$runId,'retry_scheduled','executing','approved','executor','Action failed and was scheduled for bounded retry.',['action_id'=>$actionId,'receipt_id'=>$receiptId,'attempt'=>$attempt,'max_attempts'=>$max,'retry_at'=>$when,'error_class'=>$errorClass]);}}
            else{$pdo->prepare("UPDATE agent_workflow_actions SET status='failed',result_summary=?,result_json=?,error_class=?,completed_at=UTC_TIMESTAMP(),heartbeat_at=UTC_TIMESTAMP(),progress_message='Failed' WHERE id=? AND owner_user_id=?")->execute([$summary,$safe?agent_workflow_json_v1400($safe):null,$errorClass,$actionId,$uid]);$pdo->prepare("UPDATE agent_workflow_runs SET status='failed',".agent_job_release_sql_v1900().",last_error_class=?,next_attempt_at=NULL,progress_message='Failed' WHERE id=? AND owner_user_id=?")->execute([$errorClass,$runId,$uid]);if($control)agent_job_clear_control_state_v1900($pdo,$uid,$runId);agent_workflow_event_v1400($pdo,$uid,$runId,'failed','executing','failed','executor','Durable workflow exhausted execution attempts or received a terminal failure.',['action_id'=>$actionId,'receipt_id'=>$receiptId,'attempt'=>$attempt,'max_attempts'=>$max,'error_class'=>$errorClass]);$terminal='failed';}}
        if(function_exists('agent_objective_verification_after_result_v176')){$verification=agent_objective_verification_after_result_v176($pdo,$user,$run,$action,$success,$summary,$safe,$receiptId,$receiptStatus);if(!empty($verification['reopened']))$terminal='';}
        if($ownsTransaction)$pdo->commit();
    }catch(Throwable $e){if($ownsTransaction&&$pdo->inTransaction())$pdo->rollBack();throw $e;}
    finally{if(isset($release))$release();}
    $row=agent_workflow_row_v1400($pdo,$uid,$runId);
    if($row&&$ownsTransaction){
        agent_job_brain_memory_v1900($user,$row,$terminal!==''?$terminal:'progress');
        if($terminal!=='')agent_job_brain_outcome_v1900($user,$row,$terminal);
    }
    // The internal single-action writer needs the current run and receipt
    // only. Do not scan action/event/receipt history under SERIALIZABLE.
    $history=$ownsTransaction||!$newAttempt;
    return ['duplicate'=>false,'receipt_id'=>$receiptId,'run'=>$row?agent_job_public_run_v1900($pdo,$row,$history):null,
        'build'=>VP3_AGENT_JOB_ENGINE_V1900];
}

function agent_job_recover_expired_v1900(PDO $pdo,array $user,int $limit=25,int $onlyRunId=0): array
{
    return vp3_job_wait_scope_v30($pdo,static fn()=>agent_job_recover_expired_bounded_v30($pdo,$user,$limit,$onlyRunId));
}
function agent_job_recover_expired_bounded_v30(PDO $pdo,array $user,int $limit=25,int $onlyRunId=0): array
{
    $until=hrtime(true)+2_000_000_000;
    $uid=(int)($user['id']??0);if($uid<1||!agent_job_engine_schema_ready_v1900($pdo))return ['recovered'=>0,'failed'=>0];$limit=max(1,min(100,$limit));$exact=$onlyRunId>0?' AND id=?':'';$s=$pdo->prepare("SELECT id FROM agent_workflow_runs WHERE owner_user_id=? AND status='executing' AND lease_expires_at IS NOT NULL AND lease_expires_at<UTC_TIMESTAMP()".$exact." ORDER BY lease_expires_at,id LIMIT ".$limit);$s->execute($onlyRunId>0?[$uid,$onlyRunId]:[$uid]);$recovered=0;$failed=0;
    foreach($s->fetchAll()?:[] as $item){
        if(hrtime(true)+1_000_000_000>=$until)break;
        $runId=(int)$item['id'];$terminal=false;try{
        $release=null;
        agent_job_begin_owner_v1900($pdo,$uid,$runId,false);
        if(method_exists('Vp3CloudProcessV1','ownerHold'))$release=Vp3CloudProcessV1::ownerHold($uid,'recovery');
        $run=agent_workflow_row_v1400($pdo,$uid,$runId,true);if(!$run||agent_workflow_owner_chat_action_v1400($run)||(string)$run['status']!=='executing'||agent_job_utc_timestamp_v1900($run['lease_expires_at']??null)>=time()){$pdo->rollBack();continue;}$control=agent_job_control_ready_v1900($pdo);$pauseAfterCurrent=$control&&agent_job_pause_requested_v1900($run);$actionId=(int)($run['current_action_id']??0);$q=$pdo->prepare('SELECT * FROM agent_workflow_actions WHERE id=? AND run_id=? AND owner_user_id=? LIMIT 1 FOR UPDATE');$q->execute([$actionId,$runId,$uid]);$action=$q->fetch();if(!$action){$pdo->rollBack();continue;}$attempt=(int)($action['attempt_count']??1);$max=max(1,(int)($action['max_attempts']??$run['max_attempts']??3));
        // A lease may expire after a provider accepted work, including when
        // BOTH the save and the failure receipt were rolled back. An intent
        // without a durable outcome cannot be automatically redispatched.
        if(($run['source_kind']??null)==='agent_initiative'&&vp3_job_pending_v30($pdo,$uid,$runId,$actionId,$attempt)){
            $pdo->prepare("UPDATE agent_workflow_actions SET status='failed',error_class='outcome_uncertain',
                completed_at=UTC_TIMESTAMP(),progress_message='Held for provider reconciliation' WHERE id=? AND owner_user_id=?")->execute([$actionId,$uid]);
            $pdo->prepare("UPDATE agent_workflow_runs SET status='failed',".agent_job_release_sql_v1900().",
                last_error_class='outcome_uncertain',next_attempt_at=NULL,progress_message='Held for provider reconciliation'
                WHERE id=? AND owner_user_id=?")->execute([$runId,$uid]);
            if($control)agent_job_clear_control_state_v1900($pdo,$uid,$runId);
            agent_workflow_event_v1400($pdo,$uid,$runId,'outcome_uncertain','executing','failed','system',
                'Provider result unconfirmed. Reconcile the original operation before repeating.',
                ['operation'=>vp3_job_operation_v30($uid,$runId,$actionId),'attempt'=>$attempt]);
            $terminal=true;
        }elseif($attempt<$max){$when=gmdate('Y-m-d H:i:s',time()+agent_job_retry_delay_v1900($attempt,(int)($run['retry_backoff_seconds']??60)));$pdo->prepare("UPDATE agent_workflow_actions SET status='queued',available_at=?,heartbeat_at=NULL,error_class='lease_expired',progress_percent=0,progress_message='Recovered after expired lease' WHERE id=? AND owner_user_id=?")->execute([$when,$actionId,$uid]);
            if($pauseAfterCurrent){$pdo->prepare("UPDATE agent_workflow_runs SET status='paused',".agent_job_release_sql_v1900().",last_error_class='lease_expired',next_attempt_at=?,progress_percent=0,progress_message='Paused · recovered retry waiting',pause_requested_at=NULL,paused_at=UTC_TIMESTAMP(),paused_from_status='approved' WHERE id=? AND owner_user_id=?")->execute([$when,$runId,$uid]);agent_workflow_event_v1400($pdo,$uid,$runId,'paused','executing','paused','system','Expired lease recovered and the requested pause was honored before retry.',['action_id'=>$actionId,'retry_at'=>$when]);}
            else{$pdo->prepare("UPDATE agent_workflow_runs SET status='approved',".agent_job_release_sql_v1900().",last_error_class='lease_expired',next_attempt_at=?,progress_percent=0,progress_message='Recovered after expired lease' WHERE id=? AND owner_user_id=?")->execute([$when,$runId,$uid]);agent_workflow_event_v1400($pdo,$uid,$runId,'lease_recovered','executing','approved','system','Expired execution lease recovered and retry scheduled.',['action_id'=>$actionId,'retry_at'=>$when]);}}
        else{$pdo->prepare("UPDATE agent_workflow_actions SET status='failed',error_class='lease_expired',completed_at=UTC_TIMESTAMP(),progress_message='Lease expired' WHERE id=? AND owner_user_id=?")->execute([$actionId,$uid]);$pdo->prepare("UPDATE agent_workflow_runs SET status='failed',".agent_job_release_sql_v1900().",last_error_class='lease_expired',next_attempt_at=NULL,progress_message='Lease expired' WHERE id=? AND owner_user_id=?")->execute([$runId,$uid]);if($control)agent_job_clear_control_state_v1900($pdo,$uid,$runId);agent_workflow_event_v1400($pdo,$uid,$runId,'failed','executing','failed','system','Execution lease expired after the maximum attempt count.',['action_id'=>$actionId]);$terminal=true;}
        $pdo->commit();
        if($release){$release();$release=null;}
        if($terminal)++$failed;else ++$recovered;
        $row=agent_workflow_row_v1400($pdo,$uid,$runId);if($row){agent_job_brain_memory_v1900($user,$row,$terminal?'failed':'recovered');if($terminal)agent_job_brain_outcome_v1900($user,$row,'failed');}}catch(Throwable $e){if($pdo->inTransaction())$pdo->rollBack();}
        finally{if($release)$release();}
    }
    return ['recovered'=>$recovered,'failed'=>$failed,'build'=>VP3_AGENT_JOB_ENGINE_V1900];
}
function agent_job_cancel_v1900(PDO $pdo,array $user,int $runId,string $actorKind='user'): array
{
    $run=agent_workflow_cancel_v1400($pdo,$user,$runId,$actorKind);$uid=(int)($user['id']??0);if($uid>0){$pdo->prepare("UPDATE agent_workflow_runs SET ".agent_job_release_sql_v1900().",next_attempt_at=NULL,progress_message='Cancelled' WHERE id=? AND owner_user_id=?")->execute([$runId,$uid]);agent_job_clear_control_state_v1900($pdo,$uid,$runId);}$row=agent_workflow_row_v1400($pdo,$uid,$runId);if($row){agent_job_brain_memory_v1900($user,$row,'cancelled');agent_job_brain_outcome_v1900($user,$row,'cancelled');return agent_job_public_run_v1900($pdo,$row,true);}return $run;
}
function agent_job_retry_v1900(PDO $pdo,array $user,int $runId): array
{
    $run=agent_workflow_retry_v1400($pdo,$user,$runId);$uid=(int)($user['id']??0);if($uid>0){$pdo->prepare("UPDATE agent_workflow_runs SET ".agent_job_release_sql_v1900().",next_attempt_at=UTC_TIMESTAMP(),progress_percent=0,progress_message='Retry requested' WHERE id=? AND owner_user_id=?")->execute([$runId,$uid]);$pdo->prepare("UPDATE agent_workflow_actions SET available_at=UTC_TIMESTAMP(),heartbeat_at=NULL,progress_percent=0,progress_message='' WHERE run_id=? AND owner_user_id=? AND status='queued'")->execute([$runId,$uid]);agent_job_clear_control_state_v1900($pdo,$uid,$runId);}$row=agent_workflow_row_v1400($pdo,$uid,$runId);if($row){agent_job_brain_memory_v1900($user,$row,'retry');return agent_job_public_run_v1900($pdo,$row,true);}return $run;
}

function agent_job_brain_outcome_v1900(array $user,array $run,string $terminal): void
{
    if(!function_exists('agent_action_v124_record_outcome'))return;$hash=trim((string)($run['source_hash']??''));if(!preg_match('/^[a-f0-9]{40}$/',$hash))return;$outcome=match($terminal){'completed'=>'successful','failed'=>'unsuccessful','cancelled'=>'ignored',default=>''};if($outcome==='')return;
    try{agent_action_v124_record_outcome($user,$hash,$outcome,'job_engine',['outcome'=>$outcome,'source'=>(string)($run['source_kind']??'agent_brain'),'context'=>['run_id'=>(int)($run['id']??0),'workflow_type'=>(string)($run['workflow_type']??''),'status'=>(string)($run['status']??''),'build'=>VP3_AGENT_JOB_ENGINE_V1900]]);}catch(Throwable $e){}
}
function agent_job_brain_memory_v1900(array $user,array $run,string $event='progress'): void
{
    if(!function_exists('agent_brain_v122_upsert_system_memory'))return;$runId=(int)($run['id']??0);if($runId<1)return;$status=(string)($run['status']??'');$title=agent_workflow_text_v1400($run['title']??'Agent job',190);$progress=max(0,min(100,(int)($run['progress_percent']??0)));$message=agent_workflow_text_v1400($run['progress_message']??'',300);$text='Durable Agent job #'.$runId.' “'.$title.'” is '.$status.'. Progress '.$progress.'%.'.($message!==''?' '.$message:'');$metadata=['run_id'=>$runId,'title'=>$title,'status'=>$status,'event'=>$event,'progress_percent'=>$progress,'execution_target'=>(string)($run['execution_target']??'cloud'),'attempt_count'=>(int)($run['attempt_count']??0),'last_error_class'=>(string)($run['last_error_class']??''),'updated_at'=>(string)($run['updated_at']??gmdate('c')),'build'=>VP3_AGENT_JOB_ENGINE_V1900];try{agent_brain_v122_upsert_system_memory($user,'job_execution','run-'.$runId,$text,$metadata,0.99);}catch(Throwable $e){}
}
