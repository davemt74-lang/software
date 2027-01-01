<?php
declare(strict_types=1);

require_once __DIR__.'/homeserver-health-r7.php';

function homeserver_decision_r7_recent(mixed $last,int $now): bool
{
    $seen=homeserver_health_time_r7($last,$now);
    return $seen!==null && $now-$seen<VP3_HOMESERVER_HTTPS_ONLINE_SECONDS;
}

// Keep the same lock order as the relay. An active session by itself cannot
// authorize delivery after the saved connection was removed or replaced.
function homeserver_decision_r7_connected(PDO $pdo,array $session): bool
{
    $q=$pdo->prepare("SELECT device_id FROM homeserver_connections WHERE user_id=? AND status='paired'
        AND LENGTH(homeserver_token_enc)>0 AND COALESCE(LENGTH(relay_token_enc),0)=0 FOR UPDATE");
    $q->execute([$session['user_id']]);
    return $q->fetchColumn()===$session['device_id'];
}

/** The approval's existing opaque identifier is the operation key, even when
 * both the browser and worker restart. The account scopes it. The decision
 * must never participate in key generation (a conflicting choice must fail).
 */
function homeserver_decision_r7_id(int $actor, string $request): string
{
    if($actor<1||!preg_match('/^[A-Za-z0-9_-]{8,160}$/D',$request)){
        throw new InvalidArgumentException('Invalid approval request.');
    }
    $digest=hash('sha256',"vp3.r7.approval|$actor|$request");
    return substr($digest,0,8).'-'.substr($digest,8,4).'-8'.substr($digest,13,3)
        .'-a'.substr($digest,17,3).'-'.substr($digest,20,12);
}

function homeserver_decision_r7_proof(array $session, string $operation, string $request): array
{
    if(!in_array($operation,['action.approve','action.deny'],true)||!homeserver_https_v1300_transient_session($session,$session)){
        throw new RuntimeException('HomeServer authorization changed.');
    }
    $actor=(int)$session['user_id'];
    return ['request_id'=>$request,'intent'=>[
        'actor'=>$actor,'operation'=>$operation,'expected_state'=>'pending',
        'expected_revision'=>hash('sha256',json_encode([$actor,$session['device_id'],$session['session_token_hash']],JSON_THROW_ON_ERROR)),
        'fingerprint'=>hash('sha256',json_encode([$operation,$request],JSON_THROW_ON_ERROR)),
    ]];
}

function homeserver_decision_r7_reserve(PDO $pdo,array $session,string $operation,array $payload): string
{
    // This internal preflight fence must never cross the native wire.
    $revision=$payload['_approval_revision']??null;
    if(isset($payload['_approval_revision']))unset($payload['_approval_revision']);
    if(array_keys($payload)!==['request_id']||!is_string($payload['request_id'])||$pdo->inTransaction()){
        throw new RuntimeException('Cannot verify approval intent.');
    }
    $actor=(int)$session['user_id'];
    $request=$payload['request_id'];
    $id=homeserver_decision_r7_id($actor,$request);
    $proof=homeserver_decision_r7_proof($session,$operation,$request);
    if($revision!==null&&$revision!==$proof['intent']['expected_revision']){
        throw new RuntimeException('HomeServer authorization changed.');
    }
    $pdo->beginTransaction();
    try{
        $q=$pdo->prepare('SELECT is_active FROM users WHERE id=? FOR UPDATE');
        $q->execute([$actor]);
        if((int)$q->fetchColumn()!==1)throw new RuntimeException('HomeServer authorization changed.');
        $q=$pdo->prepare('SELECT * FROM homeserver_https_sessions WHERE user_id=? FOR UPDATE');
        $q->execute([$actor]);
        $current=$q->fetch(PDO::FETCH_ASSOC);
        if(!$current||!homeserver_https_v1300_transient_session($session,$current)||!homeserver_decision_r7_connected($pdo,$current)){
            throw new RuntimeException('HomeServer authorization changed.');
        }
        $q=$pdo->prepare('SELECT device_id,operation,payload_json FROM homeserver_https_requests WHERE public_id=? AND user_id=? FOR UPDATE');
        $q->execute([$id,$actor]);
        $existing=$q->fetch(PDO::FETCH_ASSOC);
        if($existing){
            if($existing['operation']!==$operation||$existing['device_id']!==$current['device_id']
                ||json_decode($existing['payload_json'],true)!==$proof){
                throw new RuntimeException('Check the existing decision on HomeServer before continuing.');
            }
            // A matching re-entry can only inspect the first dispatch. Neither
            // delivered nor expired decisions are ever requeued.
        }else{
            if(!homeserver_decision_r7_recent($current['last_seen_at'],time())){
                throw new RuntimeException('HomeServer contact is unconfirmed.');
            }
            $q=$pdo->prepare("INSERT INTO homeserver_https_requests(public_id,user_id,device_id,operation,payload_json,status,expires_at)
                VALUES(?,?,?,?,?,'queued',DATE_ADD(UTC_TIMESTAMP(),INTERVAL ? SECOND))");
            $q->execute([$id,$actor,$current['device_id'],$operation,json_encode($proof,JSON_THROW_ON_ERROR),VP3_HOMESERVER_HTTPS_REQUEST_TTL_SECONDS]);
        }
        $pdo->commit();
        return $id;
    }catch(Throwable $error){
        if($pdo->inTransaction())$pdo->rollBack();
        throw $error;
    }
}

function homeserver_decision_r7_matches(array $row,array $session): bool
{
    $payload=json_decode((string)$row['payload_json'],true);
    $request=$payload['request_id']??null;
    return in_array($row['operation'],['action.approve','action.deny'],true)
        &&is_string($request)&&preg_match('/^[A-Za-z0-9_-]{8,160}$/D',$request)
        &&homeserver_https_v1300_transient_session($session,$session)
        &&$row['public_id']===homeserver_decision_r7_id((int)$session['user_id'],$request)
        &&$payload===homeserver_decision_r7_proof($session,$row['operation'],$request);
}

/** Return only the state of this caller's original decision, never the request
 * arguments or a cached remote response. Contact loss has no diagnostic cause
 * unless there is independent evidence of sleep or a transport failure. */
function homeserver_decision_r7_receipt(int $actor,string $request,?callable $reconcile=null,?string $decision=null): array
{
    $id=homeserver_decision_r7_id($actor,$request);
    $pdo=db();
    if(!$pdo)throw new RuntimeException('HomeServer receipt service is unavailable.');
    $q=$pdo->prepare("SELECT r.public_id,r.operation,r.payload_json,r.response_json,r.response_status,r.status AS outcome,
        r.expires_at,r.completed_at,r.delivered_at,r.device_id AS original_device,s.user_id,s.device_id,s.session_token_hash,s.status,s.last_seen_at,c.device_id AS saved_device
        FROM homeserver_https_requests r JOIN users u ON u.id=r.user_id AND u.is_active=1
        JOIN homeserver_https_sessions s ON s.user_id=r.user_id AND s.device_id=r.device_id
        JOIN homeserver_connections c ON c.user_id=r.user_id AND c.status='paired'
            AND LENGTH(c.homeserver_token_enc)>0 AND COALESCE(LENGTH(c.relay_token_enc),0)=0
        WHERE r.user_id=? AND r.public_id=? AND r.operation IN ('action.approve','action.deny') LIMIT 1");
    $q->execute([$actor,$id]);
    $row=$q->fetch(PDO::FETCH_ASSOC);
    if(!$row||$row['saved_device']!==$row['device_id']||$row['original_device']!==$row['device_id']
        ||!homeserver_decision_r7_matches($row,$row)){
        return ['state'=>'unverified','contact'=>'unverified'];
    }
    $now=time();
    $contact=homeserver_decision_r7_recent($row['last_seen_at'],$now)?'recent':'stale';
    if($decision!==null&&$row['operation']!=='action.'.$decision){
        return ['state'=>'conflict','contact'=>$contact];
    }
    $state='unknown';
    $deadline=homeserver_health_time_r7($row['expires_at'],$now+VP3_HOMESERVER_HTTPS_REQUEST_TTL_SECONDS);
    $delivered=homeserver_health_time_r7($row['delivered_at'],$now);
    $completed=homeserver_health_time_r7($row['completed_at'],$now);
    if($row['outcome']==='completed'&&$delivered!==null&&$completed!==null&&$deadline!==null
       &&$delivered<=$completed&&$completed<$deadline
       &&(int)$row['response_status']>=200&&(int)$row['response_status']<300){
        $result=json_decode((string)$row['response_json'],true);
        $receipt=$result['request']??null;
        $wanted=$row['operation']==='action.approve'?'executed':'denied';
        if(($receipt['id']??null)===$request&&($receipt['status']??null)===$wanted)$state=$wanted;
    }elseif(in_array($row['outcome'],['queued','delivered'],true)
       &&$deadline!==null&&$now<$deadline){
        $state='waiting';
    }
    if($state==='unknown'&&$contact==='recent'&&$reconcile!==null){
        // A lost provider response may leave no Cloud receipt. Read the current
        // state from HomeServer once, without repeating the approval. Never
        // accept an old route's answer after a reconnect or account change.
        try{
            $check=$reconcile($actor,$request);
            $fresh=homeserver_decision_r7_receipt($actor,$request,null,$decision);
            if($fresh['state']!=='unknown'||$fresh['contact']!=='recent')return $fresh;
            $wanted=$row['operation']==='action.approve'?'executed':'denied';
            if(($check['ok']??false)===true&&($check['request']['id']??null)===$request
              &&($check['request']['status']??null)===$wanted){
                $state=$wanted;
            }
        }catch(Throwable $ignored){
            // No proof of the intended transition. Stay unresolved.
        }
    }
    return ['state'=>$state,'contact'=>$contact];
}

// Restore the read-only hold on a new page, even if native still lists the
// original request as pending. Do one bounded lookup for the entire page.
function homeserver_decision_r7_mark_held(PDO $pdo,int $actor,array $items): array
{
    $ids=[];
    foreach($items as $index=>$item){
        unset($items[$index]['decision_held']);
        if(($item['status']??null)!=='pending'||!is_string($item['id']??null))continue;
        $ids[homeserver_decision_r7_id($actor,$item['id'])]=$index;
    }
    if(!$ids)return $items;
    $marks=implode(',',array_fill(0,count($ids),'?'));
    $q=$pdo->prepare("SELECT public_id FROM homeserver_https_requests WHERE user_id=?
        AND operation IN ('action.approve','action.deny') AND public_id IN ($marks)");
    $q->execute([$actor,...array_keys($ids)]);
    foreach($q->fetchAll(PDO::FETCH_COLUMN) as $id){
        if(isset($ids[$id]))$items[$ids[$id]]['decision_held']=true;
    }
    return $items;
}
