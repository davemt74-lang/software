<?php
declare(strict_types=1);

require_once __DIR__.'/agent-reminders-v1.php';

/** A source binding on the existing reminder ledger, never another scheduler. */
function vp3_media_research_reminder_origin_v1(array $reminder): ?array
{
    $raw=$reminder['research_origin_json']??null;
    if($raw===null||$raw==='')return null;
    if(!is_string($raw)||strlen($raw)>65536)throw new RuntimeException('Saved research reminder binding is unavailable.',409);
    try{$origin=json_decode((string)$raw,true,16,JSON_THROW_ON_ERROR);}
    catch(JsonException){throw new RuntimeException('Saved research reminder binding is unavailable.',409);}
    $fields=['version','owner_user_id','agent_id','conversation_id','reference','result_hash','provenance','request_key','request_hash'];
    if(!is_array($origin)||array_diff(array_keys($origin),$fields)||count($origin)!==count($fields)
        ||($origin['version']??null)!==1||!is_int($origin['owner_user_id']??null)
        ||!is_int($origin['agent_id']??null)||$origin['agent_id']<0
        ||!is_int($origin['conversation_id']??null)||$origin['conversation_id']<1
        ||$origin['owner_user_id']!==(int)($reminder['owner_user_id']??0)
        ||$origin['conversation_id']!==(int)($reminder['conversation_id']??0)
        ||!is_array($origin['reference']??null)||!is_string($origin['result_hash']??null)
        ||!preg_match('/\A[a-f0-9]{64}\z/D',$origin['result_hash'])
        ||!is_array($origin['provenance']??null)||!is_string($origin['request_key']??null)
        ||!preg_match('/\Aresearch_[a-f0-9]{64}\z/D',$origin['request_key'])
        ||!is_string($origin['request_hash']??null)||!preg_match('/\A[a-f0-9]{64}\z/D',$origin['request_hash'])
        ||($reminder['recurrence']??null)!=='none'||($reminder['delivery']??null)!=='chat'
        ||!empty($reminder['followup_action_id'])||!empty($reminder['followup_condition_json'])){
        throw new RuntimeException('Saved research reminder binding changed.',409);
    }
    return array_intersect_key($origin,array_flip($fields));
}

/** The row's source origin must still equal its immutable creation receipt. */
function vp3_media_research_reminder_proof_v1(PDO $pdo,array $reminder): ?array
{
    $origin=vp3_media_research_reminder_origin_v1($reminder);
    if($origin===null)return null;
    $q=$pdo->prepare('SELECT payload_hash,result_json FROM agent_reminder_turns_v1 WHERE owner_user_id=? AND thread_key=? AND request_key=?');
    $q->execute([$origin['owner_user_id'],'media-research:'.$origin['agent_id'].':'.$origin['conversation_id'],$origin['request_key']]);
    $receipt=$q->fetch(PDO::FETCH_ASSOC);
    try{$result=$receipt?json_decode((string)$receipt['result_json'],true,32,JSON_THROW_ON_ERROR):null;}
    catch(JsonException){$result=null;}
    if(!$receipt||!hash_equals($origin['request_hash'],(string)$receipt['payload_hash'])
        ||($result['media_research_origin_v1']??null)!==$origin
        ||($result['tool_receipt']['capability']??null)!=='reminders.manage'
        ||($result['tool_receipt']['operation']??null)!=='create'
        ||($result['tool_receipt']['status']??null)!=='completed'
        ||($result['tool_receipt']['record_id']??null)!==(int)($reminder['id']??0)){
        throw new RuntimeException('Research reminder creation evidence changed.',409);
    }
    return $origin;
}

/** The canonical archive rechecks current account, Agent, both private Chats,
 * consent and immutable result evidence. No provider request is made here. */
function vp3_media_research_reminder_current_v1(PDO $pdo,array $reminder,?int $currentConversation=null): ?array
{
    $origin=vp3_media_research_reminder_proof_v1($pdo,$reminder);
    if($origin===null)return null;
    if($currentConversation!==null&&$currentConversation<1)throw new RuntimeException('Open the research reminder in its private Agent Chat.',403);
    if(!function_exists('vp3_media_research_read_v1'))require_once __DIR__.'/agent-media-research-v1.php';
    $q=$pdo->prepare('SELECT * FROM users WHERE id=?');$q->execute([$origin['owner_user_id']]);$user=$q->fetch(PDO::FETCH_ASSOC);
    if(!$user||empty($user['is_active']))throw new RuntimeException('Research reminder account is unavailable.',403);
    vp3_media_research_read_bound_v1($pdo,$user,$origin['agent_id'],$origin['conversation_id'],$origin['reference'],$origin['result_hash'],$origin['provenance']);
    if($currentConversation!==null&&$currentConversation!==$origin['conversation_id']){
        vp3_media_research_read_bound_v1($pdo,$user,$origin['agent_id'],$currentConversation,$origin['reference'],$origin['result_hash'],$origin['provenance']);
    }
    return ['owner_user_id'=>$origin['owner_user_id'],'agent_id'=>$origin['agent_id'],
        'conversation_id'=>$currentConversation??$origin['conversation_id'],'reference'=>['kind'=>'reminder','reminder_id'=>(int)$reminder['id']],'result_hash'=>$origin['result_hash']];
}

/** Explicit exact local time is required. The frozen request is committed in
 * the same transaction as the existing reminder receipt and source binding. */
function vp3_media_research_reminder_create_v1(PDO $pdo,array $user,int $agentId,int $cid,array $reference,
    string $resultHash,string $startLocal,string $timezone,string $requestId,?DateTimeImmutable $now=null): array
{
    if($pdo->inTransaction())throw new LogicException('Research reminders require their own owner transaction.');
    if(!reminder_ready_v1($pdo)||!function_exists('column_exists')||!column_exists('agent_reminders_v1','research_origin_json')){
        throw new RuntimeException('Run the database upgrade to enable saved research reminders.',503);
    }
    if(!preg_match('/\A[A-Za-z0-9:_-]{8,100}\z/D',$requestId))throw new InvalidArgumentException('Use a valid research reminder request ID.');
    if(!preg_match('/\A\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}\z/D',$startLocal))throw new InvalidArgumentException('Choose a date and time for this reminder.');
    $timezone=reminder_zone_v1($timezone);
    if(!function_exists('vp3_media_research_read_v1'))require_once __DIR__.'/agent-media-research-v1.php';
    $reference=vp3_media_research_reference_v1($reference);$uid=(int)$user['id'];
    if($reference['kind']==='reminder')throw new InvalidArgumentException('Manage the existing research reminder before scheduling another.');
    $query=json_encode(['owner_user_id'=>$uid,'agent_id'=>$agentId,'conversation_id'=>$cid,'reference'=>$reference,
        'result_hash'=>$resultHash,'start_local'=>$startLocal,'timezone'=>$timezone],JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES);
    $thread='media-research:'.$agentId.':'.$cid;$key='research_'.hash('sha256',$requestId);
    $plan=['operation'=>'create','schedule'=>['title'=>'Review research','start_local'=>$startLocal,'timezone'=>$timezone,'recurrence'=>'none','delivery'=>'chat']];
    $pdo->beginTransaction();
    try{
        if(!reminder_owner_lock_v1($pdo,$uid))throw new RuntimeException('Research reminder account is unavailable.',403);
        $q=$pdo->prepare('SELECT 1 FROM agent_reminder_turns_v1 WHERE owner_user_id=? AND thread_key=? AND request_key=?');
        $q->execute([$uid,$thread,$key]);$replayed=(bool)$q->fetchColumn();
        if(!$replayed){
            $capture=vp3_media_research_capture_v1($pdo,$user,$agentId,$cid,$reference,$resultHash);
            $origin=['version'=>1,'owner_user_id'=>$uid,'agent_id'=>$agentId,'conversation_id'=>$cid,
                'reference'=>$capture['reference'],'result_hash'=>$resultHash,'provenance'=>$capture['provenance'],
                'request_key'=>$key,'request_hash'=>hash('sha256',$query)];
            $encoded=json_encode($origin,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES);
        }
        $result=reminder_execute_locked_v1($pdo,$uid,$thread,$key,$query,$plan,[],$cid,$now,$timezone);
        $id=$result['tool_receipt']['record_id']??null;
        if(!is_int($id)||$id<1||($result['tool_receipt']['status']??null)!=='completed')throw new RuntimeException('Research reminder receipt is unavailable.',409);
        $q=$pdo->prepare('SELECT * FROM agent_reminders_v1 WHERE id=? AND owner_user_id=?'.reminder_lock_v1($pdo));$q->execute([$id,$uid]);$row=$q->fetch(PDO::FETCH_ASSOC);
        if(!$row)throw new RuntimeException('That reminder was removed. Use a new request to schedule another.',409);
        if(!$replayed){
            $result['media_research_origin_v1']=$origin;
            $q=$pdo->prepare('UPDATE agent_reminder_turns_v1 SET result_json=? WHERE owner_user_id=? AND thread_key=? AND request_key=? AND payload_hash=?');
            $q->execute([json_encode($result,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES),$uid,$thread,$key,hash('sha256',$query)]);
            if($q->rowCount()!==1)throw new RuntimeException('Research reminder receipt changed.',409);
            $q=$pdo->prepare('UPDATE agent_reminders_v1 SET research_origin_json=? WHERE id=? AND owner_user_id=? AND research_origin_json IS NULL');
            $q->execute([$encoded,$id,$uid]);
            if($q->rowCount()!==1)throw new RuntimeException('Research reminder binding changed.',409);
            $row['research_origin_json']=$encoded;
        }
        $origin=vp3_media_research_reminder_proof_v1($pdo,$row);
        if($origin===null||$origin['agent_id']!==$agentId||$origin['conversation_id']!==$cid
            ||$origin['result_hash']!==$resultHash||$origin['request_key']!==$key||!hash_equals($origin['request_hash'],hash('sha256',$query))){
            throw new RuntimeException('Research reminder source changed.',409);
        }
        vp3_media_research_reminder_current_v1($pdo,$row,$cid);
        $pdo->commit();
        return ['ok'=>true,'reminder_id'=>$id,'start_local'=>$row['start_local'],'timezone'=>$row['timezone'],
            'status'=>$row['status'],'revision'=>(int)$row['revision'],'reference'=>$reference,'result_hash'=>$resultHash,'replayed'=>$replayed];
    }catch(Throwable $error){if($pdo->inTransaction())$pdo->rollBack();throw $error;}
}
