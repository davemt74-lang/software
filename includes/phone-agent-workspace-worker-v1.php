<?php
declare(strict_types=1);

require_once __DIR__.'/phone-agent-workspace-v1.php';
require_once __DIR__.'/phone-agent-workspace-sources-v1.php';
require_once __DIR__.'/phone-push-events-v1.php';
require_once __DIR__.'/phone-draft-bundles-v1.php';

/** A worker verifies a saved explicit owner enrollment without opening or manufacturing a session. */
function vp3_phone_agent_workspace_worker_scope_v1(PDO $pdo,array $expected,int $now,bool $lock=false): array
{
    $owner=(int)$expected['owner_user_id'];$id=$expected['device_id'];
    $user=vp3_phone_agent_workspace_user_v1($pdo,$owner,$lock);
    $device=vp3_phone_sql_v1($pdo,'SELECT * FROM vp3_phone_devices_v1 WHERE owner_user_id=? AND id=?'
        .($lock?vp3_phone_lock_v1($pdo):''),[$owner,$id])->fetch(PDO::FETCH_ASSOC);
    $enrollment=vp3_phone_agent_workspace_enrollment_v1($pdo,$owner,$id,$lock);
    vp3_phone_agent_workspace_need_v1($device!==false&&$device['device_status']==='approved'&&(int)$device['expires_at']>$now
        &&$enrollment!==null&&(int)$enrollment['enabled']===1&&(int)$enrollment['notifications_enabled']===1
        &&(int)$enrollment['notifications_since_epoch']>0&&hash_equals($enrollment['credential_hash'],$device['token_hash'])
        &&hash_equals($enrollment['owner_fingerprint'],hash('sha256',$owner.':'.(string)($user['password_hash']??''))),403);
    foreach(['grant_id','credential_hash','owner_fingerprint'] as $field)
        vp3_phone_agent_workspace_need_v1(is_string($expected[$field]??null)&&hash_equals($enrollment[$field],$expected[$field]),409);
    foreach(['revision','selected_agent_id','conversation_id','notifications_since_epoch'] as $field)
        vp3_phone_agent_workspace_need_v1((int)$enrollment[$field]===(int)($expected[$field]??-1),409);
    $agent=(int)$enrollment['selected_agent_id'];
    // A worker may run before the next phone status check. Each source and tap
    // still requires its own current private Chat within the authorized Agent.
    if(vp3_phone_agent_device_marker_v1($pdo,$enrollment))vp3_phone_agent_workspace_agent_v1($pdo,$owner,$agent);
    else vp3_phone_agent_workspace_chat_v1($pdo,$owner,$agent,(int)$enrollment['conversation_id']);
    vp3_phone_agent_source_scope_v1($pdo,$user,$agent);
    return ['user'=>$user,'device'=>$device,'enrollment'=>$enrollment];
}

/** Silently index old visible work; only a newer native semantic update may request an opted-in push. */
function vp3_phone_agent_workspace_worker_enrollment_v1(PDO $pdo,array $expected,int $now): array
{
    $context=vp3_phone_agent_workspace_worker_scope_v1($pdo,$expected,$now);
    $owner=(int)$context['user']['id'];$agent=(int)$context['enrollment']['selected_agent_id'];
    $positions=null;
    if(schema_metadata_column_exists($pdo,'vp3_phone_agent_ingestion_v1','scan_positions')){
        $value=vp3_phone_sql_v1($pdo,'SELECT scan_positions FROM vp3_phone_agent_ingestion_v1 WHERE owner_user_id=? AND device_id=?',
            [$owner,$expected['device_id']])->fetchColumn();
        $scan=json_decode((string)$value,true);
        $positions=($scan['grant']??null)===$expected['grant_id']?(array)$scan['next']:[];
    }
    $discovery=vp3_phone_agent_sources_discover_v1($pdo,$context['user'],$agent,$now,40,false,$positions);
    // Explicit wakes must not disappear behind the newest-source discovery cap.
    // Rotate bounded pending receipts using internal metadata, without marking
    // anything read/seen or altering the receipt's public concurrency revision.
    $wakeHints=vp3_phone_transaction_v1($pdo,static function()use($pdo,$expected,$owner,$agent,$now):array{
        $current=vp3_phone_agent_workspace_worker_scope_v1($pdo,$expected,$now,true);$e=$current['enrollment'];
        $rows=vp3_phone_sql_v1($pdo,"SELECT r.item_ref,r.source_revision,r.wake_revision,i.source_kind,i.source_id
            FROM vp3_phone_agent_receipts_v1 r JOIN vp3_phone_agent_items_v1 i ON i.owner_user_id=r.owner_user_id AND i.item_ref=r.item_ref AND i.source_revision=r.source_revision
            LEFT JOIN vp3_phone_agent_alerts_v1 a ON a.owner_user_id=r.owner_user_id AND a.device_id=r.device_id AND a.grant_id=r.grant_id AND a.item_ref=r.item_ref AND a.item_revision=i.revision AND a.wake_revision=r.wake_revision
            WHERE r.owner_user_id=? AND r.device_id=? AND r.grant_id=? AND i.agent_id=? AND r.wake_revision>0 AND r.wake_requested_epoch>?
                AND r.read_epoch IS NULL AND r.acknowledged_epoch IS NULL AND (r.snoozed_until IS NULL OR r.snoozed_until<=?) AND a.item_ref IS NULL
            ORDER BY r.updated_epoch,r.item_ref LIMIT 10",[$owner,$e['device_id'],$e['grant_id'],$agent,(int)$e['notifications_since_epoch'],$now])->fetchAll(PDO::FETCH_ASSOC);
        foreach($rows as $row)vp3_phone_sql_v1($pdo,'UPDATE vp3_phone_agent_receipts_v1 SET updated_epoch=? WHERE owner_user_id=? AND device_id=? AND grant_id=? AND item_ref=? AND source_revision=? AND wake_revision=?',
            [$now,$owner,$e['device_id'],$e['grant_id'],$row['item_ref'],$row['source_revision'],$row['wake_revision']]);
        return $rows;
    });
    foreach($wakeHints as $hint){
        try{$candidate=vp3_phone_agent_workspace_source_v1($pdo,$context['user'],$agent,$hint['source_kind'],$hint['source_id'],$now);}
        catch(RuntimeException|DomainException|JsonException $error){if($error instanceof PDOException)throw $error;continue;}
        if($candidate!==null&&hash_equals($hint['source_revision'],$candidate['source_revision']))$discovery['items'][]=$candidate;
    }
    $summary=['indexed'=>0,'eligible_events'=>0,'coverage'=>$discovery['coverage'],'has_more'=>$discovery['has_more']];
    $full=false;
    $families=[];
    foreach($discovery['items'] as $item){
        // An item with a future provider timestamp is not eligible yet. Let the
        // following scan recheck it without blocking unrelated source families.
        if($item['occurred_epoch']>$now||$item['updated_epoch']>$now)continue;
        $families[$item['source_kind']][]=$item;
    }
    foreach($families as $kind=>$items){
        try{
            $batch=vp3_phone_agent_worker_queue_v1($pdo,$expected,$now,$items);
            foreach(['indexed','eligible_events'] as $key)$summary[$key]+=$batch[$key];
            if($batch['capacity']){$full=true;break;}
        }catch(RuntimeException|DomainException|JsonException $error){
            if($error instanceof PDOException||in_array((int)$error->getCode(),[401,403,409],true))throw $error;
            $summary['coverage'][$kind]='unavailable';
            $discovery['next'][$kind]=$positions[$kind]??0;
        }
    }
    // Commit progress only after all item rechecks and outbox writes succeed.
    // A full queue replays this page safely using the persistent revision guard.
    if($positions!==null&&!$full)$summary['positions']=json_encode(
        ['grant'=>$expected['grant_id'],'next'=>$discovery['next']],JSON_THROW_ON_ERROR);
    return $summary;
}

/** The ordinary sweep and the post-commit path share the same grants,
 * source rechecks, receipt revisions, notification opt-in and outbox keys. */
function vp3_phone_agent_worker_queue_v1(PDO $pdo,array $expected,int $now,array $items): array
{
    $owner=(int)$expected['owner_user_id'];$agent=(int)$expected['selected_agent_id'];
    vp3_phone_agent_workspace_worker_scope_v1($pdo,$expected,$now);
    $stored=vp3_phone_agent_workspace_ingest_v1($pdo,$owner,$agent,$items,$now);
    $candidates=[];
    foreach($items as $candidate)$candidates[$candidate['source_kind'].':'.$candidate['source_id']]=$candidate;
    $queue=vp3_phone_transaction_v1($pdo,static function()use($pdo,$expected,$now,$owner,$agent,$stored,$candidates):array{
        $current=vp3_phone_agent_workspace_worker_scope_v1($pdo,$expected,$now,true);
        $since=(int)$current['enrollment']['notifications_since_epoch'];$queued=0;$drafts=[];$decision='not_eligible';$capacity=false;
        foreach($stored as $reference){
            $row=vp3_phone_sql_v1($pdo,'SELECT * FROM vp3_phone_agent_items_v1 WHERE owner_user_id=? AND agent_id=? AND item_ref=?',
                [$owner,$agent,$reference['item_ref']])->fetch(PDO::FETCH_ASSOC);
            if(!$row||(int)$row['revision']!==$reference['revision'])continue;
            require_once __DIR__.'/call-images-v1.php';
            if(!vp3_call_image_phone_allowed_v1($pdo,$current['user'],$row['source_kind'],$row['source_id'],$current['device'],$current['enrollment'],$now))continue;
            try{vp3_phone_dashboard_item_v1($pdo,$current,$row);}
            catch(RuntimeException $e){if((int)$e->getCode()===404)continue;throw $e;}
            $candidate=$candidates[$row['source_kind'].':'.$row['source_id']]??null;
            $receipt=vp3_phone_agent_workspace_receipt_v1($pdo,['enrollment'=>$current['enrollment']],$row);
            $wake=(int)($receipt['wake_revision']??0);
            if($candidate===null||!hash_equals($candidate['source_revision'],$row['source_revision'])
                ||($candidate['notification_eligible']??true)===false
                ||($candidate['updated_epoch']<=$since&&(!$wake||(int)($receipt['wake_requested_epoch']??0)<=$since))
                ||!in_array($candidate['state'],['ready','needs_review'],true))continue;
            $event=vp3_phone_push_event_enqueue_v1($pdo,$current['device'],['type'=>'agent_item','id'=>$row['item_ref'],
                'revision'=>(int)$row['revision'],'expires_epoch'=>min($now+3600,(int)$current['device']['expires_at'])]
                +($wake>0?['wake_revision'=>$wake]:[]),$now);
            $decision=($event['code']??null)==='queue_capacity'?'queue_capacity':($event?'outbox':'route_or_read');
            if($decision==='queue_capacity')$capacity=true;
            if($row['source_kind']==='gmail_draft' && !$wake && ($event['state']??null)==='queued' && !empty($event['event_ref']))
                $drafts[]=['event_ref'=>$event['event_ref'],'item_ref'=>$row['item_ref'],'revision'=>(int)$row['revision']];
            if(is_array($event)&&in_array($event['state']??null,['queued','retry','sending','accepted'],true))$queued++;
        }
        $queued-=vp3_phone_draft_bundle_queue_v1($pdo,$current['device'],$current['enrollment'],$drafts,$now);
        return ['eligible_events'=>$queued,'decision'=>$decision,'capacity'=>$capacity];
    });
    return ['indexed'=>count($stored)]+$queue;
}

/** Only the saved post IDs from this scan. No mailbox reads or provider sends. */
function vp3_phone_gmail_alerts_v1(PDO $pdo,int $owner,int $agent,array $messages,int $now): void
{
    vp3_phone_activity_alerts_v3($pdo,$owner,$agent,'gmail_arrival',$messages,$now);
}

function vp3_phone_activity_alerts_v3(PDO $pdo,int $owner,int $agent,string $kind,array $messages,int $now): void
{
    if(!in_array($kind,['gmail_arrival','image','agent_result'],true))return;
    if(!$messages||$pdo->inTransaction()||vp3_phone_transaction_active_v1($pdo)
        ||!vp3_phone_agent_workspace_worker_ready_v1($pdo))return;
    $q=$pdo->prepare("SELECT * FROM vp3_phone_agent_enrollments_v1 WHERE owner_user_id=? AND selected_agent_id=?
        AND enabled=1 AND notifications_enabled=1 AND notifications_since_epoch>0
        ORDER BY device_id LIMIT 10");
    $q->execute([$owner,$agent]);
    foreach($q->fetchAll(PDO::FETCH_ASSOC) as $expected){
        try{
            $scope=vp3_phone_agent_workspace_worker_scope_v1($pdo,$expected,$now);
            $items=[];
            foreach(array_slice(array_unique($messages),0,10) as $id){
                $item=vp3_phone_agent_workspace_source_v1($pdo,$scope['user'],$agent,$kind,(string)$id,$now);
                if($item!==null)$items[]=$item;
            }
            if($items)vp3_phone_agent_worker_queue_v1($pdo,$expected,$now,$items);
        }catch(Throwable $error){
            // One expired device cannot block another. The normal sweep is the retry path.
            if(!in_array($error->getCode(),[403,404,409],true))error_log('VP3 phone activity deferred to workspace sweep.');
        }
    }
}

/** Bounded rotating background ingestion. This does not dispatch push HTTP, inference, Gmail, or calls. */
function vp3_phone_agent_workspace_sweep_v1(PDO $pdo,int $now,int $limit=10): array
{
    if($now<1||$limit<1||$limit>25)throw new InvalidArgumentException('Choose a bounded Phone Agent sweep.',422);
    $out=['state'=>'upgrade_required','scopes_checked'=>0,'indexed'=>0,'eligible_events'=>0,'unavailable'=>0];
    if(!vp3_phone_agent_workspace_worker_ready_v1($pdo))return $out;
    if(vp3_phone_transaction_active_v1($pdo))throw new LogicException('Phone Agent ingestion requires an independent worker boundary.');
    $out['state']='ready';
    $query=$pdo->prepare("SELECT e.* FROM vp3_phone_agent_enrollments_v1 e
        JOIN vp3_phone_devices_v1 d ON d.owner_user_id=e.owner_user_id AND d.id=e.device_id
        LEFT JOIN vp3_phone_agent_ingestion_v1 s ON s.owner_user_id=e.owner_user_id AND s.device_id=e.device_id
        WHERE e.enabled=1 AND e.notifications_enabled=1 AND e.notifications_since_epoch>0
            AND d.device_status='approved' AND d.expires_at>? AND d.token_hash=e.credential_hash
        ORDER BY COALESCE(s.checked_epoch,0),e.owner_user_id,e.device_id LIMIT ".$limit);
    $query->execute([$now]);
    foreach($query->fetchAll(PDO::FETCH_ASSOC) as $enrollment){
        $out['scopes_checked']++;$result=[];
        try{
            $result=vp3_phone_agent_workspace_worker_enrollment_v1($pdo,$enrollment,$now);
            foreach($result['coverage'] as $family=>$coverage){
                if($coverage==='unavailable')$out['source_errors'][$family]=($out['source_errors'][$family]??0)+1;
            }
            $out['indexed']+=$result['indexed'];$out['eligible_events']+=$result['eligible_events'];
        }catch(RuntimeException|DomainException|JsonException $error){
            $out['unavailable']++;
        }
        // Recording only rotation time cannot renew a grant, change a preference, or acknowledge an item.
        vp3_phone_transaction_v1($pdo,static function()use($pdo,$enrollment,$now,$result):array{
            $params=[(int)$enrollment['owner_user_id'],$enrollment['device_id']];
            $insert=$pdo->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql'?'INSERT IGNORE':'INSERT OR IGNORE';
            vp3_phone_sql_v1($pdo,$insert.' INTO vp3_phone_agent_ingestion_v1(owner_user_id,device_id,checked_epoch) VALUES(?,?,0)',$params);
            vp3_phone_sql_v1($pdo,'UPDATE vp3_phone_agent_ingestion_v1 SET checked_epoch=? WHERE owner_user_id=? AND device_id=?',[$now,...$params]);
            if(isset($result['positions']))vp3_phone_sql_v1($pdo,
                'UPDATE vp3_phone_agent_ingestion_v1 SET scan_positions=? WHERE owner_user_id=? AND device_id=?',
                [$result['positions'],...$params]);
            return ['updated'=>true];
        });
    }
    return $out;
}
