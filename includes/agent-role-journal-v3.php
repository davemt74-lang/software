<?php
declare(strict_types=1);

require_once __DIR__.'/schema-metadata.php';

/** Additive upgrade only. No DDL in a request, review or private dashboard read. */
function vp3_role_install_v3(PDO $db):void
{
    $key=$db->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql'
        ?'BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY':'INTEGER PRIMARY KEY AUTOINCREMENT';
    $db->exec("CREATE TABLE IF NOT EXISTS vp3_role_journal_v3 (
        id $key, owner_id BIGINT NOT NULL, agent_id BIGINT NOT NULL, chat_id BIGINT NOT NULL,
        policy_revision CHAR(32) NOT NULL, role_id VARCHAR(48) NOT NULL, kind VARCHAR(16) NOT NULL,
        entry_key CHAR(64) NOT NULL UNIQUE, authority CHAR(64) NOT NULL, evidence CHAR(64) NOT NULL,
        status VARCHAR(24) NOT NULL, item_count INT NOT NULL DEFAULT 0, original_epoch BIGINT NOT NULL,
        observed_epoch BIGINT NOT NULL, expiry_epoch BIGINT NOT NULL, mind_epoch BIGINT NOT NULL DEFAULT 0,
        ob1_epoch BIGINT NOT NULL DEFAULT 0, run_id BIGINT NOT NULL DEFAULT 0, message_id BIGINT NOT NULL DEFAULT 0,
        superseded_by CHAR(64) DEFAULT NULL)");
    schema_metadata_ensure_index($db,'vp3_role_journal_v3','role_progress_v3',
        ['owner_id','agent_id','chat_id','policy_revision','kind','role_id','id']);
    schema_metadata_ensure_index($db,'vp3_role_journal_v3','role_expiry_v3',['expiry_epoch','id']);
    schema_metadata_ensure_index($db,'vp3_role_journal_v3','role_inbox_v7',
        ['owner_id','agent_id','chat_id','policy_revision','kind','ob1_epoch','role_id','id']);
    schema_metadata_ensure_index($db,'vp3_role_journal_v3','role_objective_v8',
        ['owner_id','agent_id','chat_id','policy_revision','kind','evidence']);
    schema_metadata_ensure_index($db,'vp3_role_journal_v3','role_delivery_v8',['kind','status','run_id']);
    require_once __DIR__.'/agent-owner-decisions-v6.php';
    vp3_owner_install_v6($db);
}

/** Upgrade preflight only. Existing readers can still run during a rolling update. */
function vp3_role_delivery_schema_ready_v8(PDO $db):bool
{
    return schema_metadata_column_exists($db,'vp3_main_receipts_v2','source_ref')
        &&schema_metadata_index_exists($db,'vp3_main_receipts_v2','main_receipt_source')
        &&schema_metadata_index_exists($db,'vp3_role_journal_v3','role_objective_v8')
        &&schema_metadata_index_exists($db,'vp3_role_journal_v3','role_delivery_v8');
}

function vp3_role_ready_v3(PDO $db):bool
{
    return schema_metadata_table_exists($db,'vp3_role_journal_v3')
        &&schema_metadata_column_exists($db,'vp3_role_journal_v3','superseded_by');
}

function vp3_role_hash_v3(array $values):string
{
    return hash('sha256',json_encode($values,JSON_THROW_ON_ERROR));
}

const VP3_ROLE_WHERE_V3='owner_id=? AND agent_id=? AND chat_id=? AND policy_revision=?';

function vp3_role_scope_v3(array $user,array $binding):array
{
    $scope=[(int)$user['id'],(int)($binding['agent_id']??0),(int)($binding['conversation_id']??0),$binding['revision']??''];
    if($scope[0]<1||$scope[1]<0||$scope[2]<1||!preg_match('/^[a-f0-9]{32}$/D',$scope[3])
        ||(int)($binding['owner_user_id']??$scope[0])!==$scope[0])throw new RuntimeException('Invalid role scope.',403);
    return $scope;
}

/** The per-scope digest excludes wall time. Replay preserves first arrival and both reader positions. */
function vp3_role_record_v3(PDO $db,array $scope,string $role,string $kind,string $identity,string $authority,
    string $evidence,string $state,int $count,int $origin,int $now,int $expires,int $run=0,int $message=0):string
{
    [$key,$values]=vp3_role_values_v3($scope,$role,$kind,$identity,$authority,$evidence,$state,$count,$origin,$now,$expires,$run,$message);
    vp3_role_insert_v3($db,[$values]);
    return $key;
}

function vp3_role_values_v3(array $scope,string $role,string $kind,string $identity,string $authority,
    string $evidence,string $state,int $count,int $origin,int $now,int $expires,int $run=0,int $message=0):array
{
    if(!preg_match('/^[a-f0-9]{64}$/D',$authority)||!preg_match('/^[a-f0-9]{64}$/D',$evidence)
        ||!preg_match('/^[a-z_]{1,24}$/D',$state)||!preg_match('/^[a-z0-9-]{1,48}$/D',$role))
        throw new InvalidArgumentException('Invalid role record.');
    $key=vp3_role_hash_v3([$scope,$role,$kind,$identity,$authority]);
    return [$key,[...$scope,$role,$kind,$key,$authority,$evidence,$state,$count,$origin,$now,$expires,$run,$message]];
}

function vp3_role_insert_v3(PDO $db,array $rows):void
{
    $suffix=$db->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql'
        ?' ON DUPLICATE KEY UPDATE entry_key=entry_key':' ON CONFLICT(entry_key) DO NOTHING';
    $slots=implode(',',array_fill(0,count($rows),'(?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)'));
    $q=$db->prepare('INSERT INTO vp3_role_journal_v3
        (owner_id,agent_id,chat_id,policy_revision,role_id,kind,entry_key,authority,evidence,status,item_count,
         original_epoch,observed_epoch,expiry_epoch,run_id,message_id)
        VALUES '.$slots.$suffix);
    $q->execute(array_merge(...$rows));
}

/** The receipt transaction already owns users.id. Preserve each individual
 * coverage observation, but avoid two round trips per specialist under that
 * lock. Each role appears once. A replay can supersede only an older row. */
function vp3_role_coverage_batch_v3(PDO $db,array $scope,array $samples,int $now):void
{
    foreach(array_chunk($samples,32,true) as $batch){
        $keys=$rows=[];
        foreach($batch as $id=>[$status,$epoch]){
            [$keys[$id],$rows[]]=vp3_role_values_v3($scope,$id,'coverage',"$now/$status",$epoch,
                vp3_role_hash_v3([$id,$status]),$status,0,$now,$now,$now+86400);
        }
        vp3_role_insert_v3($db,$rows);
        if($db->getAttribute(PDO::ATTR_DRIVER_NAME)!=='mysql'){
            foreach($keys as $id=>$key)vp3_role_replace_v3($db,$scope,$id,'coverage',$key);
            continue;
        }
        $slots=implode(',',array_fill(0,count($keys),'?'));
        $q=$db->prepare("UPDATE vp3_role_journal_v3 past JOIN vp3_role_journal_v3 sample
            ON past.owner_id=sample.owner_id AND past.agent_id=sample.agent_id AND past.chat_id=sample.chat_id
            AND past.policy_revision=sample.policy_revision AND past.kind=sample.kind AND past.role_id=sample.role_id
            SET past.superseded_by=sample.entry_key
            WHERE sample.owner_id=? AND sample.agent_id=? AND sample.chat_id=? AND sample.policy_revision=?
            AND sample.kind='coverage' AND sample.entry_key IN ($slots)
            AND past.superseded_by IS NULL AND past.id<sample.id");
        $q->execute([...$scope,...array_values($keys)]);
    }
}

/** Only the latest version can inform the dashboard. Earlier observations remain evidence of historical work. */
function vp3_role_replace_v3(PDO $db,array $scope,string $role,string $kind,string $key):void
{
    // A replay returns the original key. Only an existing, newer journal entry
    // can retire an earlier one. LIMIT keeps the lookup materialized on MySQL.
    $q=$db->prepare('UPDATE vp3_role_journal_v3 SET superseded_by=? WHERE '.VP3_ROLE_WHERE_V3.'
        AND role_id=? AND kind=? AND superseded_by IS NULL AND id < (
            SELECT id FROM (SELECT id FROM vp3_role_journal_v3 WHERE entry_key=? LIMIT 1) AS incoming
        )');
    $q->execute([$key,...$scope,$role,$kind,$key]);
}

function vp3_role_rows_v3(PDO $db,array $scope,string $kind,int $now):array
{
    $q=$db->prepare('SELECT * FROM vp3_role_journal_v3 WHERE '.VP3_ROLE_WHERE_V3.'
        AND kind=? AND superseded_by IS NULL AND expiry_epoch>? ORDER BY id');
    $q->execute([...$scope,$kind,$now]);
    return $q->fetchAll(PDO::FETCH_ASSOC);
}

/** A position is a hash, never the native reference or a copy of its contents. */
function vp3_role_positions_v3(PDO $db,array $user,array $policy):array
{
    if(!vp3_role_ready_v3($db)||empty($policy['revision']))return [];
    $rows=vp3_role_rows_v3($db,vp3_role_scope_v3($user,$policy),'page',time());
    if(!$rows)return [];
    require_once __DIR__.'/agent-specialist-work-cycle-v1.php';
    $access=vp3_specialist_cycle_access_v1($db,$user);$out=[];
    foreach($rows as $row){
        $id=$row['role_id'];
        if(!empty($access[$id]['allowed'])&&vp3_role_epoch_v3($user,$id,$access[$id])===$row['authority'])
            $out[$id]=$row['evidence'];
    }
    return $out;
}

/** Only the worker projects an observation into Top of Mind or commits an OB1 read. */
function vp3_role_accept_v3(PDO $db,array $scope,array $keys,string $reader,int $now,int $run=0):void
{
    if(!$keys)return;
    if(!in_array($reader,['ob1','mind'],true)||($reader==='ob1'&&$run<1))throw new LogicException('Invalid journal consumer.');
    $column=$reader.'_epoch';
    $set=$reader==='mind'?'mind_epoch=?':'ob1_epoch=?,run_id=?';
    // Only the fenced batch below can acknowledge an inspection for OB1.
    $kind=$reader==='mind'?"kind IN ('inspection','report')":"kind='report'";
    $q=$db->prepare("UPDATE vp3_role_journal_v3 SET $set WHERE ".VP3_ROLE_WHERE_V3."
        AND $kind AND $column=0 AND entry_key=? AND superseded_by IS NULL
        AND status NOT IN ('withdrawn','unavailable') AND expiry_epoch>?");
    foreach(array_unique($keys) as $key)$q->execute([$now,...($reader==='mind'?[]:[$run]),...$scope,$key,$now]);
}

/**
 * superseded_by chooses the latest dashboard sample. It is NOT an acknowledgment.
 * Even identical observations from separate leases have different receipt keys.
 * This inbox supplies history only. Live reports and action authority are rechecked separately.
 */
const VP3_INSPECTION_OPEN_V7="kind='inspection' AND ob1_epoch=0 AND mind_epoch>0
    AND status IN ('ready','limited','queue_only','unconfigured') AND expiry_epoch>?";
const VP3_INSPECTION_BATCH_V7=12; // Per role. Covers a five-minute review at the fastest 30s retry cadence.

// One normal worker tick for batching. An unrelated recent plan cannot hide a waiting handoff.
const VP3_INSPECTION_WAIT_V7=30;

function vp3_role_due_v7(PDO $db,array $scope,int $now,bool $includeFresh=false):bool
{
    $q=$db->prepare('SELECT 1 FROM vp3_role_journal_v3 WHERE '.VP3_ROLE_WHERE_V3.' AND '
        .VP3_INSPECTION_OPEN_V7.' AND observed_epoch<=? LIMIT 1');
    $q->execute([...$scope,$now,$includeFresh?$now:$now-VP3_INSPECTION_WAIT_V7]);
    return (bool)$q->fetchColumn();
}

function vp3_role_waiting_v7(PDO $db,array $scope,int $now):array
{
    $q=$db->prepare('SELECT role_id,authority,MIN(id) AS first_id,MIN(observed_epoch) AS oldest,COUNT(*) AS waiting
        FROM vp3_role_journal_v3 WHERE '.VP3_ROLE_WHERE_V3.' AND '.VP3_INSPECTION_OPEN_V7.'
        GROUP BY role_id,authority');
    $q->execute([...$scope,$now]);
    return $q->fetchAll(PDO::FETCH_ASSOC);
}

/** Bound each role independently in one round trip, including on older MySQL installations. */
function vp3_role_inbox_v7(PDO $db,array $scope,array $epochs,array $due,int $now):array
{
    $parts=[];$args=[];
    $roles=array_intersect_key($epochs,array_flip($due));
    foreach($roles as $role=>$epoch){
        if($role==='ob1')continue;
        $parts[]='SELECT * FROM (SELECT id,role_id,entry_key,observed_epoch,item_count,status,superseded_by
            FROM vp3_role_journal_v3 WHERE '.VP3_ROLE_WHERE_V3.' AND '.VP3_INSPECTION_OPEN_V7.'
            AND role_id=? AND authority=? ORDER BY id LIMIT '.VP3_INSPECTION_BATCH_V7.') AS batch';
        array_push($args,...$scope);
        array_push($args,$now,$role,$epoch);
    }
    if(!$parts)return [];
    $q=$db->prepare(implode(' UNION ALL ',$parts).' ORDER BY id');
    $q->execute($args);
    $batch=[];
    foreach($q as $row){
        $batch[$row['role_id']][$row['entry_key']]=[
            'at'=>(int)$row['observed_epoch'],'coverage'=>$row['status'],'count'=>(int)$row['item_count'],
            'historical'=>$row['superseded_by']!==null,
        ];
    }
    return $batch;
}

/** Called inside the fenced assessment transaction, after source and role revalidation.
 * A retry during inference can append a receipt but cannot change the set the model saw.
 */
function vp3_role_ack_inspections_v7(PDO $db,array $scope,array $epochs,array $batch,int $now,int $run):void
{
    if(!$batch)return;
    if(!$db->inTransaction()||$run<1)throw new LogicException('Missing assessment transaction.');
    $where=[];$args=[$now,$run,...$scope,$now];$expected=0;
    foreach($batch as $role=>$items){
        if(!isset($epochs[$role])||!$items||count($items)>VP3_INSPECTION_BATCH_V7)
            throw new LogicException('Invalid inspection batch.');
        $where[]='(role_id=? AND authority=? AND entry_key IN ('.implode(',',array_fill(0,count($items),'?')).'))';
        array_push($args,$role,$epochs[$role],...array_keys($items));
        $expected+=count($items);
    }
    $q=$db->prepare('UPDATE vp3_role_journal_v3 SET ob1_epoch=?,run_id=? WHERE '.VP3_ROLE_WHERE_V3.'
        AND '.VP3_INSPECTION_OPEN_V7.' AND ('.implode(' OR ',$where).')');
    $q->execute($args);
    if($q->rowCount()!==$expected)throw new Vp3InitiativeSourcesChangedV1('specialist_reports','superseded');
}

// The review interval is a scheduling goal. Page evidence can be rechecked
// across slower worker turns, up to the lifetime of an inspection receipt.
const VP3_INSPECTION_TTL_V7=86400;

function vp3_role_inspection_v3(PDO $db,array $scope,string $role,array $claim,array $result,int $due,int $now):void
{
    $key=vp3_role_record_v3($db,$scope,$role,'inspection',hash('sha256',$claim['token']),$claim['epoch'],
        $result['evidence'],$result['coverage'],$result['found'],$due,$now,$now+VP3_INSPECTION_TTL_V7);
    vp3_role_replace_v3($db,$scope,$role,'inspection',$key);
    vp3_role_accept_v3($db,$scope,[$key],'mind',$now);
}
/** Delivery authority remains with the native event and the locked private conversation. */
function vp3_role_event_v3(PDO $db,array $event,int $message=0):int
{
    if(!vp3_role_ready_v3($db))return 0;
    $scope=[(int)$event['owner_id'],(int)$event['agent_id'],(int)$event['chat_id'],$event['policy_revision']];
    $q=$db->prepare("SELECT message_id FROM vp3_role_journal_v3 WHERE ".VP3_ROLE_WHERE_V3."
        AND kind='event' AND role_id=? AND evidence=?");
    $q->execute([...$scope,$event['specialist'],$event['dedupe']]);
    if($prior=(int)$q->fetchColumn())return $prior;
    if(!$message)return 0;
    $q=$db->prepare("SELECT m.id FROM chat_messages m JOIN chat_conversations c ON c.id=m.conversation_id
        WHERE m.id=? AND m.conversation_id=? AND c.user_id=? AND m.role='assistant'");
    $q->execute([$message,$scope[2],$scope[0]]);
    if(!$q->fetchColumn())throw new RuntimeException('Native event delivery could not be verified.',409);
    vp3_role_record_v3($db,$scope,$event['specialist'],'event',$event['dedupe'],vp3_role_hash_v3($scope),
        $event['dedupe'],'delivered',1,(int)$event['created_epoch'],time(),0,0,$message);
    return $message;
}

/** Retain the native occurrence across snoozes. Each scheduled revision has its own immutable delivery proof. */
function vp3_role_promise_v3(PDO $db,array $user,array $goal,int $run=0,int $message=0):void
{
    if(!vp3_role_ready_v3($db))return;
    $scope=vp3_role_scope_v3($user,$goal['binding']);$f=$goal['followup'];
    $evidence=vp3_role_hash_v3([(int)$user['id'],$f['reminder_id'],$f['occurrence_id'],$f['origin_action_id']]);
    $identity=vp3_role_hash_v3([$evidence,$f['reminder_revision'],$f['wake_at'],$f['context_hash']]);
    $key=vp3_role_record_v3($db,$scope,'planning','promise',$identity,$f['origin_hash'],$evidence,'pending',1,
        (int)strtotime($f['scheduled_at']),time(),0);
    if($message>0){
        $q=$db->prepare("UPDATE vp3_role_journal_v3 SET message_id=?,run_id=?,status='delivered',observed_epoch=?
            WHERE entry_key=? AND status='pending' AND message_id=0");
        $q->execute([$message,$run,time(),$key]);
        if($q->rowCount()!==1)throw new RuntimeException('The promise changed during delivery.',409);
    }
}

function vp3_role_promise_action_v3(PDO $db,array $reminder,int $occurrence,string $action):void
{
    if(empty($reminder['followup_action_id'])||!vp3_role_ready_v3($db))return;
    $owner=(int)$reminder['owner_user_id'];
    $evidence=vp3_role_hash_v3([$owner,(int)$reminder['id'],$occurrence,(int)$reminder['followup_action_id']]);
    $status=match($action){'snooze'=>'snoozed','complete'=>'completed','dismiss'=>'dismissed','update'=>'rescheduled',
        'cancel'=>'cancelled','delete'=>'deleted'};
    $db->prepare("UPDATE vp3_role_journal_v3 SET status=?,observed_epoch=? WHERE owner_id=? AND kind='promise'
        AND evidence=? AND status IN ('pending','delivered','snoozed')")
        ->execute([$status,time(),$owner,$evidence]);
}

function vp3_role_answer_v3(PDO $db,array $loaded,array $state):void
{
    $f=$loaded['goal']['followup']??null;
    if(!$f||!($state['last_reply_explicit']??false)||empty($state['last_reply_message_id'])
        ||$state['last_reply_message_id']===($loaded['state']['last_reply_message_id']??0)
        ||!$db->inTransaction()||!vp3_role_ready_v3($db))return;
    $scope=vp3_role_scope_v3($loaded['user'],$loaded['goal']['binding']);
    $evidence=vp3_role_hash_v3([$scope[0],$f['reminder_id'],$f['occurrence_id'],$f['origin_action_id']]);
    // Only the verified reply anchor closes attention. Keep the original Chat and native proof for chained work.
    $q=$db->prepare("UPDATE vp3_role_journal_v3 SET status='answered',observed_epoch=? WHERE ".VP3_ROLE_WHERE_V3."
        AND evidence=? AND kind='promise' AND status='delivered' AND message_id=? AND run_id=?
        AND EXISTS(SELECT 1 FROM chat_messages WHERE id=? AND user_id=? AND conversation_id=? AND role='user')");
    $q->execute([time(),...$scope,$evidence,(int)$loaded['message']['id'],(int)$loaded['run']['id'],
        $state['last_reply_message_id'],$scope[0],$scope[2]]);
}
