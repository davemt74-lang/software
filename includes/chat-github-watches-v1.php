<?php
declare(strict_types=1);
require_once __DIR__.'/chat-github-watches-schema-v1.php';
require_once __DIR__.'/chat-github-sources-v1.php';
require_once __DIR__.'/chat-sources-v1.php';
require_once __DIR__.'/agent-github-watches-v1.php';

final class Vp3ChatGitHubWatchExceptionV1 extends DomainException
{
    public function __construct(public readonly string $reason,string $message,int $status=409){parent::__construct($message,$status);}
}
function vp3_chat_github_watch_hex_v1(mixed $value,int $length=32):bool
{return is_string($value)&&preg_match('/\A[a-f0-9]{'.$length.'}\z/D',$value)===1;}
function vp3_chat_github_watch_lock_v1(PDO $pdo):string
{return $pdo->inTransaction()&&$pdo->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql'?' FOR UPDATE':'';}
function vp3_chat_github_watch_require_v1(PDO $pdo):void
{if(!vp3_chat_github_watches_ready_v1($pdo)||!vp3_github_watches_ready_v1($pdo))throw new Vp3ChatGitHubWatchExceptionV1('upgrade_required','Run Database Upgrade to save GitHub watch cards.',503);}
function vp3_chat_github_watch_current_v1(?callable $current):void
{if($current!==null&&$current()===false)throw new Vp3ChatGitHubWatchExceptionV1('chat_unavailable','Private Chat access changed.',403);}

/** The inactive-owner mode only preserves terminal receipts/delivery failures. */
function vp3_chat_github_watch_atomic_v1(PDO $pdo,int $owner,callable $write,bool $active=true):mixed
{
    $owned=!$pdo->inTransaction();if($owned)$pdo->beginTransaction();
    try{
        if($pdo->getAttribute(PDO::ATTR_DRIVER_NAME)==='sqlite')$pdo->prepare('UPDATE users SET id=id WHERE id=?')->execute([$owner]);
        $q=$pdo->prepare('SELECT id,is_active FROM users WHERE id=?'.vp3_chat_github_watch_lock_v1($pdo));$q->execute([$owner]);$row=$q->fetch(PDO::FETCH_ASSOC);$q->closeCursor();
        if(!$row||$active&&empty($row['is_active']))throw new Vp3PrivateOwnerChatExceptionV1('owner_unavailable');
        $result=$write();if($owned)$pdo->commit();return $result;
    }catch(Throwable $error){if($owned&&$pdo->inTransaction())$pdo->rollBack();throw $error;}
}
/** Browser authority must hold session -> database locks in that order. */
function vp3_chat_github_watch_browser_atomic_v1(PDO $pdo,int $owner,callable $write,?callable $currentAuthority):mixed
{
    if($currentAuthority===null)return vp3_chat_github_watch_atomic_v1($pdo,$owner,$write);
    if($pdo->inTransaction())throw new LogicException('Start browser-authorized watch changes outside an existing database transaction.');
    // Reopen only the authenticated request's existing session. Never synthesize
    // a worker session, or acquire the session while already holding SQL locks.
    if(session_id()===''||session_status()!==PHP_SESSION_ACTIVE&&!session_start())
        throw new DomainException('Your private Chat session changed. Sign in again.',401);
    try{return vp3_chat_github_watch_atomic_v1($pdo,$owner,$write);}
    finally{if(session_status()===PHP_SESSION_ACTIVE)session_write_close();}
}
function vp3_chat_github_watch_scope_v1(PDO $pdo,array $scope):array
{
    return vp3_private_owner_chat_scope_v1($pdo,$scope['user'],(int)$scope['agent_id'],(int)$scope['conversation_id'],$pdo->inTransaction());
}
function vp3_chat_github_watch_sources_v1(PDO $pdo,array $scope,string $id,string $revision):array
{
    if(!vp3_chat_github_watch_hex_v1($id)||!vp3_chat_github_watch_hex_v1($revision,64))throw new DomainException('Choose an exact reviewed source group.',422);
    $q=$pdo->prepare('SELECT * FROM chat_source_sets_v1 WHERE id=? AND owner_user_id=? AND agent_id=? AND conversation_id=?'.vp3_chat_github_watch_lock_v1($pdo));
    $q->execute([$id,(int)$scope['user']['id'],$scope['agent_id'],$scope['conversation_id']]);$row=$q->fetch(PDO::FETCH_ASSOC);$q->closeCursor();
    if(!$row||!hash_equals($row['revision'],$revision))throw new Vp3ChatGitHubWatchExceptionV1('source_changed','Review the exact source selection in this Chat.',409);
    $sources=json_decode(ai_decrypt_secret($row['sources_enc']),true,32,JSON_THROW_ON_ERROR);
    if(!is_array($sources)||!array_is_list($sources)||!$sources||count($sources)>10||!hash_equals($revision,vp3_chat_sources_hash_v1($sources)))
        throw new Vp3ChatGitHubWatchExceptionV1('source_changed','The saved source selection could not be verified.',409);
    return $sources;
}
function vp3_chat_github_watch_plan_v1(PDO $pdo,array $scope,string $id,string $revision):array
{
    $scope=vp3_chat_github_watch_scope_v1($pdo,$scope);$owner=(int)$scope['user']['id'];$sources=vp3_chat_github_watch_sources_v1($pdo,$scope,$id,$revision);
    foreach($sources as $source)if(($source['kind']??null)!=='github_pr')return ['ready'=>false,'reason'=>'mixed_group','members'=>[],
        'review_revision'=>'','github_revision'=>null,'capacity'=>['used'=>0,'required'=>0,'max'=>50]];
    $ctx=vp3_chat_sources_github_grant_v1($pdo,$scope,true,$pdo->inTransaction());$members=[];$keys=[];$required=0;
    foreach($sources as $index=>$source){
        $origin=$source['origin'];$authority=vp3_chat_sources_github_authority_v1($pdo,$scope,$origin,$pdo->inTransaction());
        if(!hash_equals($authority['stamp'],$ctx['stamp']))throw new Vp3ChatGitHubWatchExceptionV1('access_changed','GitHub access changed.',409);
        $key=$origin['repository_id'].':'.$origin['number'];if(isset($keys[$key]))throw new DomainException('Each selected PR must be unique.',422);$keys[$key]=true;
        $q=$pdo->prepare('SELECT * FROM agent_github_watches_v1 WHERE owner_user_id=? AND repository_id=? AND number=?'.vp3_chat_github_watch_lock_v1($pdo));
        $q->execute([$owner,$origin['repository_id'],$origin['number']]);$watch=$q->fetch(PDO::FETCH_ASSOC)?:null;$q->closeCursor();
        if(!$watch)$required++;
        $members[]=['position'=>$index+1,'source_label'=>$source['label'],'key'=>$source['key'],'repository_id'=>$origin['repository_id'],
            'installation_id'=>$origin['installation_id'],'number'=>$origin['number'],'title'=>$source['title'],'url'=>$source['github']['url'],
            'frozen_head'=>$source['github']['head'],'watch_id'=>$watch['id']??null,'watch_revision'=>$watch['revision']??null,
            'watch_status'=>$watch['status']??null,'effect'=>$watch?'reuse':'create'];
    }
    $q=$pdo->prepare('SELECT id FROM agent_github_watches_v1 WHERE owner_user_id=?'.vp3_chat_github_watch_lock_v1($pdo));$q->execute([$owner]);$used=count($q->fetchAll(PDO::FETCH_COLUMN));$q->closeCursor();
    $hash=vp3_chat_sources_hash_v1(['watch_group_create',$owner,$scope['agent_id'],$scope['conversation_id'],$id,$revision,$ctx['stamp'],
        hash('sha256',(string)($scope['user']['password_hash']??'')),$members]);
    return ['ready'=>$used+$required<=50,'reason'=>$used+$required<=50?'ready':'capacity_reached','review_revision'=>$hash,
        'github_revision'=>$ctx['policy']['revision'],'members'=>$members,'capacity'=>['used'=>$used,'required'=>$required,'max'=>50],
        '_sources'=>$sources,'_grant'=>$ctx,'_scope'=>$scope];
}
function vp3_chat_github_watch_review_v1(PDO $pdo,array $scope,string $sourceGroup,string $sourceRevision,?int $now=null):array
{
    vp3_chat_github_watch_require_v1($pdo);
    $plan=vp3_chat_github_watch_atomic_v1($pdo,(int)$scope['user']['id'],static fn()=>vp3_chat_github_watch_plan_v1($pdo,$scope,$sourceGroup,$sourceRevision));
    unset($plan['_sources'],$plan['_grant'],$plan['_scope']);return $plan;
}
function vp3_chat_github_watch_request_row_v1(PDO $pdo,int $owner,string $id):?array
{
    $q=$pdo->prepare('SELECT * FROM chat_github_watch_requests_v1 WHERE owner_user_id=? AND request_id=?'.vp3_chat_github_watch_lock_v1($pdo));
    $q->execute([$owner,$id]);$row=$q->fetch(PDO::FETCH_ASSOC);$q->closeCursor();return $row?:null;
}
function vp3_chat_github_watch_request_scope_v1(array $row,array $scope):void
{
    if((int)$row['owner_user_id']!==(int)$scope['user']['id']||(int)$row['agent_id']!==(int)$scope['agent_id']||(int)$row['conversation_id']!==(int)$scope['conversation_id'])
        throw new Vp3ChatGitHubWatchExceptionV1('request_conflict','This request belongs to another private Chat.',409);
}
function vp3_chat_github_watch_expire_v1(PDO $pdo,array $row,int $now):array
{
    if($row['state']==='pending'&&(int)$row['lease_until']<=$now){
        $pdo->prepare("UPDATE chat_github_watch_requests_v1 SET state='expired',reason='verification_expired',lease_token='',completed_epoch=?,updated_epoch=? WHERE owner_user_id=? AND request_id=? AND state='pending'")
            ->execute([$now,$now,$row['owner_user_id'],$row['request_id']]);
        $row=vp3_chat_github_watch_request_row_v1($pdo,(int)$row['owner_user_id'],$row['request_id']);
    }return $row;
}
function vp3_chat_github_watch_receipt_v1(PDO $pdo,array $scope,?array $row,string $id,bool $replayed,?int $now=null):array
{
    $request=$row?['id'=>$row['request_id'],'status'=>$row['state'],'reason'=>$row['reason'],'group_id'=>$row['group_id'],
        'expires_epoch'=>(int)$row['lease_until'],'created_epoch'=>(int)$row['created_epoch'],'completed_epoch'=>(int)$row['completed_epoch']]:
        ['id'=>$id,'status'=>'not_found','reason'=>'unconfirmed','group_id'=>null,'expires_epoch'=>0,'created_epoch'=>0,'completed_epoch'=>0];
    $group=null;if($row&&$row['state']==='completed'&&is_string($row['group_id']))$group=vp3_chat_github_watch_group_v1($pdo,$scope,$row['group_id'],$now);
    return ['request'=>$request,'group'=>$group,'replayed'=>$replayed];
}
function vp3_chat_github_watch_request_v1(PDO $pdo,array $scope,string $requestId,?int $now=null,?callable $currentAuthority=null):array
{
    vp3_chat_github_watch_require_v1($pdo);if(!vp3_chat_github_watch_hex_v1($requestId))throw new DomainException('Choose a saved watch request.',422);$now??=time();
    $row=vp3_chat_github_watch_browser_atomic_v1($pdo,(int)$scope['user']['id'],static function()use($pdo,$scope,$requestId,$now,$currentAuthority):?array{
        vp3_chat_github_watch_scope_v1($pdo,$scope);vp3_chat_github_watch_current_v1($currentAuthority);
        $row=vp3_chat_github_watch_request_row_v1($pdo,(int)$scope['user']['id'],$requestId);if(!$row)return null;
        vp3_chat_github_watch_request_scope_v1($row,$scope);return vp3_chat_github_watch_expire_v1($pdo,$row,$now);
    },$currentAuthority);return vp3_chat_github_watch_receipt_v1($pdo,$scope,$row,$requestId,$row!==null,$now);
}
function vp3_chat_github_watch_cancel_v1(PDO $pdo,array $scope,string $requestId,?int $now=null,?callable $currentAuthority=null):array
{
    vp3_chat_github_watch_require_v1($pdo);if(!vp3_chat_github_watch_hex_v1($requestId))throw new DomainException('Choose a saved watch request.',422);$now??=time();
    $row=vp3_chat_github_watch_browser_atomic_v1($pdo,(int)$scope['user']['id'],static function()use($pdo,$scope,$requestId,$now,$currentAuthority):array{
        vp3_chat_github_watch_scope_v1($pdo,$scope);vp3_chat_github_watch_current_v1($currentAuthority);$owner=(int)$scope['user']['id'];
        $row=vp3_chat_github_watch_request_row_v1($pdo,$owner,$requestId);
        if($row){vp3_chat_github_watch_request_scope_v1($row,$scope);if($row['state']!=='pending')return $row;
            $pdo->prepare("UPDATE chat_github_watch_requests_v1 SET state='canceled',reason='canceled_by_owner',lease_token='',completed_epoch=?,updated_epoch=? WHERE owner_user_id=? AND request_id=?")
                ->execute([$now,$now,$owner,$requestId]);
        }else $pdo->prepare("INSERT INTO chat_github_watch_requests_v1(owner_user_id,request_id,agent_id,conversation_id,state,reason,created_epoch,updated_epoch,completed_epoch) VALUES(?,?,?,?,'canceled','canceled_by_owner',?,?,?)")
            ->execute([$owner,$requestId,$scope['agent_id'],$scope['conversation_id'],$now,$now,$now]);
        return vp3_chat_github_watch_request_row_v1($pdo,$owner,$requestId);
    },$currentAuthority);return vp3_chat_github_watch_receipt_v1($pdo,$scope,$row,$requestId,true,$now);
}

function vp3_chat_github_watch_group_row_v1(PDO $pdo,int $owner,string $id):?array
{
    $q=$pdo->prepare('SELECT * FROM chat_github_watch_groups_v1 WHERE id=? AND owner_user_id=?'.vp3_chat_github_watch_lock_v1($pdo));
    $q->execute([$id,$owner]);$row=$q->fetch(PDO::FETCH_ASSOC);$q->closeCursor();return $row?:null;
}
function vp3_chat_github_watch_members_v1(PDO $pdo,string $group):array
{
    $q=$pdo->prepare('SELECT * FROM chat_github_watch_members_v1 WHERE group_id=? ORDER BY position LIMIT 10'.vp3_chat_github_watch_lock_v1($pdo));
    $q->execute([$group]);$rows=$q->fetchAll(PDO::FETCH_ASSOC);$q->closeCursor();return $rows;
}
function vp3_chat_github_watch_generation_v1(PDO $pdo,int $owner,string $watch):int
{
    $q=$pdo->prepare('SELECT generation FROM chat_github_watch_outbox_v1 WHERE watch_id=? AND owner_user_id=?'.vp3_chat_github_watch_lock_v1($pdo));
    $q->execute([$watch,$owner]);$value=$q->fetchColumn();$q->closeCursor();return $value===false?0:(int)$value;
}
function vp3_chat_github_watch_projection_v1(PDO $pdo,array $scope,array $group,int $now):array
{
    $owner=(int)$scope['user']['id'];$members=vp3_chat_github_watch_members_v1($pdo,$group['id']);$sources=[];
    try{$ctx=vp3_chat_sources_github_grant_v1($pdo,$scope,false,$pdo->inTransaction());}catch(Throwable){$ctx=null;}
    try{$saved=vp3_chat_github_watch_sources_v1($pdo,$scope,$group['source_group_id'],$group['source_revision']);
        foreach($saved as $source)if(($source['kind']??null)==='github_pr'){
            try{vp3_chat_sources_github_authority_v1($pdo,$scope,$source['origin'],$pdo->inTransaction());$sources[$source['label']]=$source;}catch(Throwable){}
        }
    }catch(Throwable){}
    $version=0;$out=[];$material=[];$any=false;$worker=vp3_github_watch_health_v1($pdo,$now);
    foreach($members as $member){
        $version=max($version,vp3_chat_github_watch_generation_v1($pdo,$owner,$member['watch_id']));
        $q=$pdo->prepare('SELECT * FROM agent_github_watches_v1 WHERE id=? AND owner_user_id=?'.vp3_chat_github_watch_lock_v1($pdo));$q->execute([$member['watch_id'],$owner]);$watch=$q->fetch(PDO::FETCH_ASSOC);$q->closeCursor();
        $public=$watch?vp3_github_watch_public_v1($pdo,$watch,$ctx,$now,$worker):null;$source=$sources[$member['source_label']]??null;
        if($public&&!$public['access_current'])unset($public['repository_id'],$public['repository'],$public['number']);
        $visible=$source!==null||$public&&$public['access_current'];$any=$any||$visible;
        require_once __DIR__.'/agent-github-repairs-v1.php';
        $repair=vp3_github_repair_for_watch_v1($pdo,$scope,$member['watch_id']);
        require_once __DIR__.'/agent-github-retries-v1.php';
        $retries=vp3_github_retry_for_watch_v1($pdo,$scope,$member['watch_id']);
        $out[]=['position'=>(int)$member['position'],'source_label'=>$member['source_label'],'key'=>$source['key']??'','repair'=>$repair,'retries'=>$retries,
            'watch_id'=>$member['watch_id'],'removed'=>!$watch,'created_watch'=>(bool)$member['created_watch'],
            'snapshot'=>$source?['title'=>$source['title'],'repository'=>$source['github']['repository'],'url'=>$source['github']['url'],'head'=>$source['github']['head']]:null,
            'watch'=>$public];
        $stable=$public;
        if($stable){unset($stable['health'],$stable['last_success_epoch'],$stable['next_due_epoch'],$stable['updated_epoch']);
            if(is_array($stable['record'])){
                $stable['record']=vp3_chat_sources_github_record_v1($stable['record']);
                // The investigation timestamp is freshness, not new evidence.
                // Keep the report in the digest, but do not reorder Chat every ten minutes.
                if(is_array($stable['record']['investigation']??null))unset($stable['record']['investigation']['epoch']);
            }}
        $material[]=['watch_id'=>$member['watch_id'],'removed'=>!$watch,'snapshot'=>$out[count($out)-1]['snapshot'],'watch'=>$stable,'repair'=>$repair,'retries'=>$retries];
    }
    $delivery=$group['delivery_state'];if($version>(int)$group['delivered_version']&&$delivery==='current')$delivery='pending';
    $result=['id'=>$group['id'],'source_group_id'=>$group['source_group_id'],'source_revision'=>$group['source_revision'],'request_id'=>$group['request_id'],
        'message_id'=>(int)$group['message_id'],'owner_user_id'=>$owner,'agent_id'=>(int)$group['agent_id'],'conversation_id'=>(int)$group['conversation_id'],
        'available'=>$any,'reason'=>$any?'ready':'access_changed','github_revision'=>$ctx['policy']['revision']??null,
        'projection_version'=>$version,'created_epoch'=>(int)$group['created_epoch'],'count'=>(int)$group['member_count'],'health'=>$worker,
        'delivery'=>['state'=>$delivery,'reason'=>$delivery==='pending'?'projection_pending':($group['delivery_reason']?:'ready'),
            'delivered_version'=>(int)$group['delivered_version'],'last_success_epoch'=>(int)$group['last_success_epoch'],'next_attempt_epoch'=>(int)$group['next_attempt_epoch']],
        'members'=>$out];
    // Poll timestamps/worker freshness update the card without moving this Chat
    // to the top of the conversation list on every identical successful poll.
    require_once __DIR__.'/chat-github-dependencies-v1.php';
    $result['dependencies']=vp3_github_dependencies_project_v1($pdo,$scope,$group['id'],$out,$ctx,$now);
    $dependencyMaterial=$result['dependencies'];
    foreach($dependencyMaterial['nodes']??[] as $index=>$node)unset($dependencyMaterial['nodes'][$index]['last_checked_epoch']);
    $result['projection_revision']=vp3_chat_sources_hash_v1([$result['available'],$result['github_revision'],$material,$dependencyMaterial]);return $result;
}
function vp3_chat_github_watch_group_v1(PDO $pdo,array $scope,string $id,?int $now=null):array
{
    vp3_chat_github_watch_require_v1($pdo);if(!vp3_chat_github_watch_hex_v1($id))throw new DomainException('Choose a saved watch group.',422);$now??=time();
    return vp3_chat_github_watch_atomic_v1($pdo,(int)$scope['user']['id'],static function()use($pdo,$scope,$id,$now):array{
        $private=vp3_chat_github_watch_scope_v1($pdo,$scope);$group=vp3_chat_github_watch_group_row_v1($pdo,(int)$private['user']['id'],$id);
        if(!$group||(int)$group['agent_id']!==$private['agent_id']||(int)$group['conversation_id']!==$private['conversation_id'])throw new DomainException('This watch card is unavailable in this Chat.',404);
        return vp3_chat_github_watch_projection_v1($pdo,$private,$group,$now);
    });
}

function vp3_chat_github_watch_create_v1(PDO $pdo,array $scope,array $input,?callable $http=null,?int $now=null,?float $deadline=null,?callable $currentAuthority=null):array
{
    vp3_chat_github_watch_require_v1($pdo);$allowed=['source_group_id','source_revision','request_id','review_revision','github_revision'];
    if(array_diff(array_keys($input),$allowed))throw new DomainException('Choose an exact reviewed watch request.',422);
    foreach($allowed as $key)if(!vp3_chat_github_watch_hex_v1($input[$key]??null,in_array($key,['source_revision','review_revision'],true)?64:32))throw new DomainException('Choose an exact reviewed watch request.',422);
    $now??=time();$started=microtime(true);$clock=static fn():int=>$now+(int)(microtime(true)-$started);$owner=(int)$scope['user']['id'];$id=$input['request_id'];
    $intent=[];foreach($allowed as $key)$intent[$key]=$input[$key];
    $fingerprint=vp3_chat_sources_hash_v1(['watch_group_create',$owner,$scope['agent_id'],$scope['conversation_id'],$intent]);$token=bin2hex(random_bytes(16));$reserved=false;
    $row=vp3_chat_github_watch_browser_atomic_v1($pdo,$owner,static function()use($pdo,$scope,$input,$owner,$id,$fingerprint,$token,$clock,$currentAuthority,&$reserved):array{
        vp3_chat_github_watch_scope_v1($pdo,$scope);vp3_chat_github_watch_current_v1($currentAuthority);$at=$clock();
        $row=vp3_chat_github_watch_request_row_v1($pdo,$owner,$id);
        if($row){vp3_chat_github_watch_request_scope_v1($row,$scope);
            if($row['fingerprint']!==''&&!hash_equals($row['fingerprint'],$fingerprint))throw new Vp3ChatGitHubWatchExceptionV1('request_conflict','This request already belongs to another reviewed selection.',409);
            return vp3_chat_github_watch_expire_v1($pdo,$row,$at);
        }
        $pdo->prepare("INSERT INTO chat_github_watch_requests_v1(owner_user_id,request_id,agent_id,conversation_id,fingerprint,state,reason,lease_token,lease_until,created_epoch,updated_epoch) VALUES(?,?,?,?,?,'pending','verifying',?,?,?,?)")
            ->execute([$owner,$id,$scope['agent_id'],$scope['conversation_id'],$fingerprint,$token,$at+35,$at,$at]);$reserved=true;
        return vp3_chat_github_watch_request_row_v1($pdo,$owner,$id);
    },$currentAuthority);
    if(!$reserved)return vp3_chat_github_watch_receipt_v1($pdo,$scope,$row,$id,true,$clock());
    try{
        $plan=vp3_chat_github_watch_plan_v1($pdo,$scope,$input['source_group_id'],$input['source_revision']);
        if(!$plan['ready'])throw new Vp3ChatGitHubWatchExceptionV1($plan['reason'],'Review an entirely GitHub source group within the saved-watch limit.',422);
        if(!hash_equals($plan['review_revision'],$input['review_revision'])||!hash_equals($plan['github_revision'],$input['github_revision']))throw new Vp3ChatGitHubWatchExceptionV1('review_changed','The reviewed watch selection or GitHub settings changed.',409);
        $budget=min($deadline??$started+30,$started+30);$batch=new Vp3ChatGitHubReadBatchV1($pdo,$scope,$http,$budget);
        foreach($plan['_sources'] as $source){$current=vp3_chat_sources_github_source_v1($pdo,$scope,$source['origin'],$http,$budget,$batch);
            if(!hash_equals($source['revision'],$current['revision']))throw new Vp3ChatGitHubWatchExceptionV1('source_changed','A selected PR changed. Review the source selection again.',409);}
        if(microtime(true)>=$budget)throw new Vp3ChatGitHubWatchExceptionV1('verification_expired','GitHub verification exceeded its time limit.',503);
        // Reopen/revalidate the browser session before taking database locks.
        vp3_chat_github_watch_current_v1($currentAuthority);
        $row=vp3_chat_github_watch_browser_atomic_v1($pdo,$owner,static function()use($pdo,$scope,$input,$owner,$id,$token,$clock,$currentAuthority):array{
            vp3_chat_github_watch_scope_v1($pdo,$scope);vp3_chat_github_watch_current_v1($currentAuthority);$at=$clock();
            $request=vp3_chat_github_watch_request_row_v1($pdo,$owner,$id);$request=vp3_chat_github_watch_expire_v1($pdo,$request,$at);
            if($request['state']!=='pending'||!hash_equals($request['lease_token'],$token))return $request;
            $plan=vp3_chat_github_watch_plan_v1($pdo,$scope,$input['source_group_id'],$input['source_revision']);
            if(!$plan['ready']||!hash_equals($plan['review_revision'],$input['review_revision'])||!hash_equals($plan['github_revision'],$input['github_revision']))
                throw new Vp3ChatGitHubWatchExceptionV1('review_changed','The reviewed watches, capacity or GitHub access changed.',409);
            $watches=[];
            foreach($plan['members'] as $member)$watches[]=vp3_github_watch_create_verified_v1($pdo,$plan['_grant'],$member['repository_id'],$member['number'],$at);
            $group=bin2hex(random_bytes(16));$context=['chat_github_watch_group_id'=>$group,'chat_github_watch_projection_version'=>0,'skip_brain_archive'=>true];
            $pdo->prepare("INSERT INTO chat_messages(conversation_id,user_id,role,message,context_json) VALUES(?,NULL,'assistant',?,?)")
                ->execute([$scope['conversation_id'],'GitHub PR watches. Current monitoring status for this reviewed selection.',json_encode($context,JSON_THROW_ON_ERROR)]);$message=(int)$pdo->lastInsertId();
            $pdo->prepare('INSERT INTO chat_github_watch_groups_v1(id,owner_user_id,agent_id,conversation_id,source_group_id,source_revision,request_id,message_id,member_count,created_epoch,updated_epoch) VALUES(?,?,?,?,?,?,?,?,?,?,?)')
                ->execute([$group,$owner,$scope['agent_id'],$scope['conversation_id'],$input['source_group_id'],$input['source_revision'],$id,$message,count($watches),$at,$at]);
            foreach($watches as $index=>$watch){$member=$plan['members'][$index];
                $pdo->prepare('INSERT INTO chat_github_watch_members_v1(group_id,position,owner_user_id,source_label,watch_id,repository_id,installation_id,number,created_watch) VALUES(?,?,?,?,?,?,?,?,?)')
                    ->execute([$group,$index+1,$owner,$member['source_label'],$watch['id'],$watch['repository_id'],$watch['installation_id'],$watch['number'],$member['effect']==='create'?1:0]);
                if(vp3_chat_github_watch_generation_v1($pdo,$owner,$watch['id'])===0)vp3_chat_github_watch_changed_v1($pdo,$owner,$watch['id'],$at);
            }
            vp3_chat_github_watch_project_locked_v1($pdo,$owner,$group,$at);
            if((int)$request['lease_until']<=$clock())throw new Vp3ChatGitHubWatchExceptionV1('verification_expired','This watch request expired before it could be saved.',409);
            $pdo->prepare("UPDATE chat_github_watch_requests_v1 SET state='completed',reason='ready',lease_token='',group_id=?,completed_epoch=?,updated_epoch=? WHERE owner_user_id=? AND request_id=? AND state='pending' AND lease_token=?")
                ->execute([$group,$at,$at,$owner,$id,$token]);
            return vp3_chat_github_watch_request_row_v1($pdo,$owner,$id);
        },$currentAuthority);
    }catch(Throwable $error){
        $reason=$error instanceof Vp3ChatGitHubWatchExceptionV1?$error->reason:($error instanceof Vp3PrivateOwnerChatExceptionV1?'chat_unavailable':match((int)$error->getCode()){401,403=>'access_changed',409=>'source_changed',429=>'rate_limited',default=>'verification_unavailable'});
        $row=vp3_chat_github_watch_atomic_v1($pdo,$owner,static function()use($pdo,$owner,$id,$token,$reason,$clock):array{
            $row=vp3_chat_github_watch_request_row_v1($pdo,$owner,$id);$at=$clock();
            if($row['state']==='pending'&&hash_equals($row['lease_token'],$token))$pdo->prepare("UPDATE chat_github_watch_requests_v1 SET state=?,reason=?,lease_token='',completed_epoch=?,updated_epoch=? WHERE owner_user_id=? AND request_id=?")
                ->execute([$reason==='verification_expired'?'expired':'rejected',$reason,$at,$at,$owner,$id]);
            return vp3_chat_github_watch_request_row_v1($pdo,$owner,$id);
        },false);
    }
    return vp3_chat_github_watch_receipt_v1($pdo,$scope,$row,$id,false,$clock());
}

/** One durable generation replaces any older undelivered observation for this watch. */
function vp3_chat_github_watch_changed_v1(PDO $pdo,int $owner,string $watchId,int $now):int
{
    if(!vp3_chat_github_watches_ready_v1($pdo))return 0;
    if(!$pdo->inTransaction())throw new LogicException('Queue a watch-card change inside its owner transaction.');
    $q=$pdo->prepare('SELECT group_id FROM chat_github_watch_members_v1 WHERE watch_id=? AND owner_user_id=? LIMIT 1');$q->execute([$watchId,$owner]);$bound=$q->fetchColumn();$q->closeCursor();
    if($bound===false)return 0;
    $pdo->prepare('DELETE FROM chat_github_watch_outbox_v1 WHERE watch_id=? AND owner_user_id=?')->execute([$watchId,$owner]);
    $pdo->prepare('INSERT INTO chat_github_watch_outbox_v1(watch_id,owner_user_id,next_attempt_epoch,created_epoch,updated_epoch) VALUES(?,?,?,?,?)')
        ->execute([$watchId,$owner,$now,$now,$now]);return (int)$pdo->lastInsertId();
}

/** Legacy untagged milestones with historical bindings have no safe fallback. */
function vp3_chat_github_watch_bound_v1(PDO $pdo,int $owner,?string $watchId=null,?int $repository=null,?int $number=null):bool
{
    if(!vp3_chat_github_watches_ready_v1($pdo))return false;
    if($watchId!==null){$q=$pdo->prepare('SELECT group_id FROM chat_github_watch_members_v1 WHERE owner_user_id=? AND watch_id=? LIMIT 1');$q->execute([$owner,$watchId]);}
    elseif($repository!==null&&$number!==null){$q=$pdo->prepare('SELECT group_id FROM chat_github_watch_members_v1 WHERE owner_user_id=? AND repository_id=? AND number=? LIMIT 1');$q->execute([$owner,$repository,$number]);}
    else return false;
    $found=$q->fetchColumn()!==false;$q->closeCursor();if($found)return true;
    require_once __DIR__.'/agent-github-repairs-schema-v1.php';
    if(!vp3_github_repairs_ready_v1($pdo))return false;
    $where=$watchId!==null?'r.repair_watch_id=?':'w.repository_id=? AND r.repair_number=?';
    $q=$pdo->prepare('SELECT r.id FROM agent_github_repairs_v1 r INNER JOIN agent_github_watches_v1 w ON w.id=r.repair_watch_id AND w.owner_user_id=r.owner_user_id
        INNER JOIN chat_github_watch_members_v1 m ON m.watch_id=r.watch_id AND m.owner_user_id=r.owner_user_id WHERE r.owner_user_id=? AND '.$where.' LIMIT 1');
    $q->execute($watchId!==null?[$owner,$watchId]:[$owner,$repository,$number]);$found=$q->fetchColumn()!==false;$q->closeCursor();return $found;
}

/** Must commit the exact card, Chat touch and delivery markers together. No network. */
function vp3_chat_github_watch_project_locked_v1(PDO $pdo,int $owner,string $groupId,int $now):array
{
    if(!$pdo->inTransaction())throw new LogicException('Project a watch card inside an owner transaction.');
    $group=vp3_chat_github_watch_group_row_v1($pdo,$owner,$groupId);if(!$group)throw new DomainException('The saved watch group is unavailable.',404);
    $scope=vp3_private_owner_chat_scope_v1($pdo,['id'=>$owner],(int)$group['agent_id'],(int)$group['conversation_id'],true);
    $q=$pdo->prepare('SELECT id,conversation_id,user_id,role,context_json FROM chat_messages WHERE id=?'.vp3_chat_github_watch_lock_v1($pdo));$q->execute([(int)$group['message_id']]);$card=$q->fetch(PDO::FETCH_ASSOC);$q->closeCursor();
    $context=$card?json_decode((string)$card['context_json'],true,16):null;
    if(!$card||(int)$card['conversation_id']!==$scope['conversation_id']||$card['user_id']!==null||$card['role']!=='assistant'
        ||!is_array($context)||($context['chat_github_watch_group_id']??null)!==$groupId)
        throw new Vp3ChatGitHubWatchExceptionV1('card_unavailable','The original private watch card is unavailable.',409);
    $projection=vp3_chat_github_watch_projection_v1($pdo,$scope,$group,$now);$version=$projection['projection_version'];
    $saved=['chat_github_watch_group_id'=>$groupId,'chat_github_watch_projection_version'=>$version,'skip_brain_archive'=>true];
    $pdo->prepare("UPDATE chat_messages SET message=?,context_json=? WHERE id=? AND conversation_id=? AND user_id IS NULL AND role='assistant'")
        ->execute(['GitHub PR watches. Current monitoring status for this reviewed selection.',json_encode($saved,JSON_THROW_ON_ERROR),(int)$card['id'],$scope['conversation_id']]);
    if((int)$group['delivered_version']===0||!hash_equals($group['projection_revision'],$projection['projection_revision']))
        $pdo->prepare('UPDATE chat_conversations SET updated_at=CURRENT_TIMESTAMP WHERE id=? AND user_id=?')->execute([$scope['conversation_id'],$owner]);
    foreach(vp3_chat_github_watch_members_v1($pdo,$groupId) as $member){$generation=vp3_chat_github_watch_generation_v1($pdo,$owner,$member['watch_id']);
        $pdo->prepare('UPDATE chat_github_watch_members_v1 SET target_generation=?,applied_generation=? WHERE group_id=? AND watch_id=?')
            ->execute([$generation,$generation,$groupId,$member['watch_id']]);
    }
    $pdo->prepare("UPDATE chat_github_watch_groups_v1 SET delivered_version=?,projection_revision=?,delivery_state='current',delivery_reason='ready',attempts=0,next_attempt_epoch=0,last_success_epoch=?,updated_epoch=? WHERE id=? AND owner_user_id=?")
        ->execute([$version,$projection['projection_revision'],$now,$now,$groupId,$owner]);
    $projection['delivery']=['state'=>'current','reason'=>'ready','delivered_version'=>$version,'last_success_epoch'=>$now,'next_attempt_epoch'=>0];return $projection;
}

function vp3_chat_github_watch_drain_v1(PDO $pdo,?int $now=null,int $limit=20,?float $deadline=null):array
{
    $now??=time();$started=microtime(true);$deadline=min($deadline??$started+3,$started+3);$limit=max(1,min(50,$limit));
    $stats=['queued'=>0,'projected'=>0,'blocked'=>0,'errors'=>0];if(!vp3_chat_github_watches_ready_v1($pdo))return $stats;
    $q=$pdo->prepare('SELECT generation,watch_id,owner_user_id FROM chat_github_watch_outbox_v1 WHERE pending=1 AND next_attempt_epoch<=? ORDER BY next_attempt_epoch,generation LIMIT 50');
    $q->execute([$now]);$candidates=$q->fetchAll(PDO::FETCH_ASSOC);$q->closeCursor();$remaining=50;
    foreach($candidates as $candidate){
        if($remaining<1||microtime(true)>=$deadline)break;$take=min(25,$remaining);$owner=(int)$candidate['owner_user_id'];
        try{$count=vp3_chat_github_watch_atomic_v1($pdo,$owner,static function()use($pdo,$candidate,$owner,$now,$take):int{
            $q=$pdo->prepare('SELECT * FROM chat_github_watch_outbox_v1 WHERE watch_id=? AND owner_user_id=?'.vp3_chat_github_watch_lock_v1($pdo));$q->execute([$candidate['watch_id'],$owner]);$row=$q->fetch(PDO::FETCH_ASSOC);$q->closeCursor();
            if(!$row||!(int)$row['pending']||(int)$row['generation']!==(int)$candidate['generation'])return 0;
            $q=$pdo->prepare('SELECT group_id FROM chat_github_watch_members_v1 WHERE watch_id=? AND owner_user_id=? AND group_id>? ORDER BY group_id LIMIT '.$take.vp3_chat_github_watch_lock_v1($pdo));
            $q->execute([$row['watch_id'],$owner,$row['cursor_group_id']]);$groups=$q->fetchAll(PDO::FETCH_COLUMN);$q->closeCursor();
            foreach($groups as $id){
                $pdo->prepare('UPDATE chat_github_watch_members_v1 SET target_generation=? WHERE group_id=? AND watch_id=?')->execute([$row['generation'],$id,$row['watch_id']]);
                $pdo->prepare("UPDATE chat_github_watch_groups_v1 SET delivery_state=CASE WHEN delivery_state='blocked' THEN 'blocked' ELSE 'pending' END,delivery_reason=CASE WHEN delivery_state='blocked' THEN delivery_reason ELSE 'projection_pending' END,next_attempt_epoch=CASE WHEN delivery_state='blocked' AND next_attempt_epoch>? THEN next_attempt_epoch ELSE ? END WHERE id=? AND owner_user_id=?")
                    ->execute([$now,$now,$id,$owner]);
            }
            $pdo->prepare('UPDATE chat_github_watch_outbox_v1 SET cursor_group_id=?,pending=?,updated_epoch=? WHERE generation=?')
                ->execute([$groups?end($groups):$row['cursor_group_id'],count($groups)===$take?1:0,$now,$row['generation']]);return count($groups);
        },false);$remaining-=$count;$stats['queued']+=$count;}catch(Throwable){$stats['errors']++;}
    }
    $q=$pdo->prepare("SELECT id,owner_user_id FROM chat_github_watch_groups_v1 WHERE delivery_state IN('pending','blocked') AND next_attempt_epoch<=? ORDER BY next_attempt_epoch,id LIMIT ".$limit);
    $q->execute([$now]);$groups=$q->fetchAll(PDO::FETCH_ASSOC);$q->closeCursor();
    foreach($groups as $candidate){if(microtime(true)>=$deadline)break;$owner=(int)$candidate['owner_user_id'];
        try{vp3_chat_github_watch_atomic_v1($pdo,$owner,static fn()=>vp3_chat_github_watch_project_locked_v1($pdo,$owner,$candidate['id'],$now),false);$stats['projected']++;}
        catch(Throwable $error){
            $reason=$error instanceof Vp3ChatGitHubWatchExceptionV1?$error->reason:($error instanceof Vp3PrivateOwnerChatExceptionV1?'chat_unavailable':'storage_unavailable');
            try{vp3_chat_github_watch_atomic_v1($pdo,$owner,static function()use($pdo,$owner,$candidate,$reason,$now):void{
                $group=vp3_chat_github_watch_group_row_v1($pdo,$owner,$candidate['id']);if(!$group)return;
                $attempts=min(20,(int)$group['attempts']+1);$next=$now+min(3600,30*(2**min(7,$attempts-1)));
                $pdo->prepare("UPDATE chat_github_watch_groups_v1 SET delivery_state='blocked',delivery_reason=?,attempts=?,next_attempt_epoch=?,updated_epoch=? WHERE id=? AND owner_user_id=?")
                    ->execute([$reason,$attempts,$next,$now,$candidate['id'],$owner]);
            },false);$stats['blocked']++;}catch(Throwable){$stats['errors']++;}
        }
    }return $stats;
}

function vp3_chat_github_watch_control_v1(PDO $pdo,array $scope,string $groupId,string $watchId,string $watchRevision,string $operation,?string $githubRevision=null,?int $now=null,?callable $currentAuthority=null):array
{
    vp3_chat_github_watch_require_v1($pdo);$now??=time();
    foreach([$groupId,$watchId,$watchRevision] as $value)if(!vp3_chat_github_watch_hex_v1($value))throw new DomainException('Choose a current watch from this card.',422);
    vp3_chat_github_watch_browser_atomic_v1($pdo,(int)$scope['user']['id'],static function()use($pdo,$scope,$groupId,$watchId,$watchRevision,$operation,$githubRevision,$now,$currentAuthority):void{
        $private=vp3_chat_github_watch_scope_v1($pdo,$scope);vp3_chat_github_watch_current_v1($currentAuthority);$owner=(int)$private['user']['id'];
        $group=vp3_chat_github_watch_group_row_v1($pdo,$owner,$groupId);
        if(!$group||(int)$group['agent_id']!==$private['agent_id']||(int)$group['conversation_id']!==$private['conversation_id'])throw new DomainException('The original watch card is unavailable.',404);
        $q=$pdo->prepare('SELECT watch_id FROM chat_github_watch_members_v1 WHERE group_id=? AND watch_id=? AND owner_user_id=?'.vp3_chat_github_watch_lock_v1($pdo));$q->execute([$groupId,$watchId,$owner]);$found=$q->fetchColumn();$q->closeCursor();
        if($found===false)throw new DomainException('This watch does not belong to this card.',404);
        vp3_github_watch_control_v1($pdo,$private['user'],$watchId,$watchRevision,$operation,$now,$githubRevision);
        // A missing original message must not roll back an owner-safe pause/stop.
        try{vp3_chat_github_watch_project_locked_v1($pdo,$owner,$groupId,$now);}
        catch(Vp3ChatGitHubWatchExceptionV1 $error){if($error->reason!=='card_unavailable')throw $error;}
    },$currentAuthority);return vp3_chat_github_watch_group_v1($pdo,$scope,$groupId,$now);
}

function vp3_chat_github_watches_history_v1(PDO $pdo,array $user,int $agent,int $chat,array $rows,bool $model=false):array
{
    $cache=[];
    foreach($rows as &$row){
        $raw = (string)($row['context_json'] ?? '');
        // Escaped JSON keys must still go through the normal authorization and redaction path.
        if (!str_contains($raw, '"chat_github_watch') && !str_contains($raw, '\\u')) continue;
        $context=json_decode($raw,true,32);if(!is_array($context))continue;
        unset($context['chat_github_watches_v1']);$id=$context['chat_github_watch_group_id']??null;
        if(vp3_chat_github_watch_hex_v1($id)){
            $context=['chat_github_watch_group_id'=>$id,'skip_brain_archive'=>true];
            if($model)$row['message']='A private GitHub watch group is saved in this Chat. Reattach reviewed PR sources to request analysis.';
            else{
                if(!array_key_exists($id,$cache)){
                    try{$scope=['user'=>$user,'agent_id'=>$agent,'conversation_id'=>$chat];$cache[$id]=vp3_chat_github_watch_group_v1($pdo,$scope,$id);}
                    catch(Throwable){$cache[$id]=null;}
                }
                $group=$cache[$id];
                if(!$group||(int)($row['id']??0)!==$group['message_id']||($row['role']??null)!=='assistant'){
                    $row['message']='This private GitHub watch card is unavailable.';
                    $context['chat_github_watches_v1']=['id'=>$id,'available'=>false,'reason'=>'card_unavailable','owner_user_id'=>(int)$user['id'],
                        'agent_id'=>$agent,'conversation_id'=>$chat,'message_id'=>(int)($row['id']??0),'projection_version'=>0,'count'=>0,'members'=>[]];
                }else{
                    $row['message']='GitHub PR watches. Current monitoring status for this reviewed selection.';
                    $context['chat_github_watch_projection_version']=$group['projection_version'];$context['chat_github_watches_v1']=$group;
                }
            }
        }
        $row['context_json']=json_encode($context,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE);
    }unset($row);return $rows;
}
