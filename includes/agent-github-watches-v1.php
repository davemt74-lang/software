<?php
declare(strict_types=1);
require_once __DIR__.'/agent-github-specialist-v1.php';
require_once __DIR__.'/agent-github-watches-schema-v1.php';
require_once __DIR__.'/agent-github-escalations-schema-v1.php';
require_once __DIR__.'/agent-github-investigation-v1.php';

const VP3_GITHUB_WATCH_INTERVAL_V1=120;
const VP3_GITHUB_WATCH_LEASE_V1=180;

function vp3_github_watch_require_v1(PDO $pdo):void
{
    if(!vp3_github_watches_ready_v1($pdo))throw new Vp3DevelopmentGitHubErrorV1('Run Database Upgrade to enable background GitHub watches.',503);
}
function vp3_github_watch_clock_v1(?int $now):int
{
    $now??=time();if($now<1||$now>4102444800)throw new InvalidArgumentException('Invalid GitHub watch clock.');return $now;
}
function vp3_github_watch_row_v1(PDO $pdo,int $owner,string $id):?array
{
    if(!preg_match('/\A[a-f0-9]{32}\z/D',$id))throw new Vp3DevelopmentGitHubErrorV1('Choose a saved GitHub watch.',422);
    $q=$pdo->prepare('SELECT * FROM agent_github_watches_v1 WHERE id=? AND owner_user_id=?');$q->execute([$id,$owner]);return $q->fetch(PDO::FETCH_ASSOC)?:null;
}
function vp3_github_watch_repository_v1(array $ctx,int $repository):?array
{
    foreach($ctx['policy']['repositories'] as $repo)if(($repo['id']??null)===$repository)return $repo;return null;
}
function vp3_github_watch_authority_v1(PDO $pdo,array $actor,int $repository,?string $expectedPolicyRevision=null):array
{
    $ctx=vp3_github_grant_v1($pdo,$actor,$expectedPolicyRevision);
    if(!($ctx['policy']['updates']??false))throw new Vp3DevelopmentGitHubErrorV1('Enable GitHub updates in Connections before starting a background watch.',403);
    $repo=vp3_github_watch_repository_v1($ctx,$repository);
    if(!$repo||!is_int($repo['installation_id']??null)||$repo['installation_id']<1)throw new Vp3DevelopmentGitHubErrorV1('Choose a repository enabled in your GitHub connection.',403);
    return $ctx+['repository'=>$repo];
}
function vp3_github_watch_current_v1(array $row,?array $ctx):bool
{
    if(!$ctx||!($ctx['policy']['updates']??false)||!hash_equals((string)$row['grant_stamp'],$ctx['stamp']))return false;
    $repo=vp3_github_watch_repository_v1($ctx,(int)$row['repository_id']);
    return $repo&&(int)($repo['installation_id']??0)===(int)$row['installation_id'];
}
function vp3_github_watch_backoff_v1(PDO $pdo,int $owner,string $stamp):int
{
    $saved=vp3_github_setting_v1($pdo,'agent_github_watch_backoff_v1.'.$owner);
    return hash_equals((string)($saved['stamp']??''),$stamp)?(int)($saved['until']??0):0;
}
function vp3_github_watch_health_v1(PDO $pdo,int $now):array
{
    if(!vp3_github_watches_ready_v1($pdo))return ['state'=>'unavailable','last_tick_epoch'=>0,'message'=>'Run Database Upgrade to enable background watches.'];
    $worker=$pdo->query('SELECT * FROM agent_github_watch_worker_v1 WHERE id=1')->fetch(PDO::FETCH_ASSOC)?:[];
    $tick=max((int)($worker['last_started_epoch']??0),(int)($worker['last_finished_epoch']??0));
    $state=$tick===0?'unobserved':($tick<$now-180?'delayed':'healthy');
    return ['state'=>$state,'last_tick_epoch'=>$tick,'last_success_epoch'=>(int)($worker['last_success_epoch']??0),
        'message'=>match($state){'unobserved'=>'Background worker has not been observed. Configure the server cron.','delayed'=>'The background worker is overdue. Saved observations may be stale.',default=>'The server worker is checking saved watches.'}];
}
function vp3_github_watch_public_v1(PDO $pdo,array $row,?array $ctx,int $now,?array $worker=null):array
{
    $current=vp3_github_watch_current_v1($row,$ctx);$repo=$current?vp3_github_watch_repository_v1($ctx,(int)$row['repository_id']):null;
    $record=null;if($current&&$row['record_enc']!==''){
        try{$decoded=json_decode(ai_decrypt_secret($row['record_enc']),true,32,JSON_THROW_ON_ERROR);if(is_array($decoded)&&!array_is_list($decoded))$record=$decoded;}catch(Throwable){}
    }
    if(isset($record['investigation'])&&(!$ctx||!vp3_github_investigation_allowed_v1($pdo,$ctx)))unset($record['investigation']);
    $status=(string)$row['status'];$reason=(string)$row['reason'];$worker??=vp3_github_watch_health_v1($pdo,$now);
    if(!$current&&$status!=='stopped'){$status='blocked';$reason='access_changed';}
    if($status!=='active')$health=['state'=>$status,'message'=>match($status){'paused'=>'This watch is paused.','stopped'=>'This watch is stopped.',default=>'Review repository access, then resume this watch.'}];
    elseif($worker['state']!=='healthy')$health=['state'=>$worker['state'],'message'=>$worker['message']];
    elseif((int)$row['retry_until']>$now)$health=['state'=>'deferred','message'=>'GitHub requests are paused until the next scheduled check.'];
    elseif($reason!=='')$health=['state'=>'delayed','message'=>'The latest check could not be confirmed. The worker will retry.'];
    elseif((int)$row['last_success_epoch']===0)$health=['state'=>'waiting','message'=>'Waiting for the first server check.'];
    elseif($record===null)$health=['state'=>'delayed','message'=>'The saved observation is unavailable. Waiting for a fresh server check.'];
    elseif((int)$row['last_success_epoch']<$now-300)$health=['state'=>'delayed','message'=>'The last successful check is overdue. This observation is stale.'];
    else $health=['state'=>'healthy','message'=>'The current PR revision was checked by the server.'];
    return ['id'=>$row['id'],'revision'=>$row['revision'],'repository_id'=>(int)$row['repository_id'],'repository'=>$repo['full_name']??'',
        'number'=>(int)$row['number'],'status'=>$status,'reason'=>$reason,'access_current'=>$current,'record'=>$record,'health'=>$health,
        'last_success_epoch'=>(int)$row['last_success_epoch'],'next_due_epoch'=>$status==='active'?(int)$row['next_due_epoch']:0,
        'created_epoch'=>(int)$row['created_epoch'],'updated_epoch'=>(int)$row['updated_epoch']];
}
function vp3_github_watches_state_v1(PDO $pdo,array $actor,?int $now=null):array
{
    $now=vp3_github_watch_clock_v1($now);$actor=vp3_github_user_v1($pdo,$actor);$health=vp3_github_watch_health_v1($pdo,$now);
    if(!vp3_github_watches_ready_v1($pdo))return ['available'=>false,'watches'=>[],'health'=>$health];
    try{$ctx=vp3_github_grant_v1($pdo,$actor);}catch(Vp3DevelopmentGitHubErrorV1){$ctx=null;}
    $q=$pdo->prepare('SELECT * FROM agent_github_watches_v1 WHERE owner_user_id=? ORDER BY created_epoch DESC,id LIMIT 50');$q->execute([(int)$actor['id']]);
    $rows=$q->fetchAll(PDO::FETCH_ASSOC);$watches=array_map(static fn($row)=>vp3_github_watch_public_v1($pdo,$row,$ctx,$now,$health),$rows);
    // The watches endpoint remains available after disconnect so controls still work. It must
    // independently recheck authority after opening private observations rather than rely on a UI revision.
    try{$latest=vp3_github_grant_v1($pdo,$actor);}catch(Vp3DevelopmentGitHubErrorV1){$latest=null;}
    if(($ctx['stamp']??'')!==($latest['stamp']??''))$watches=array_map(static fn($row)=>vp3_github_watch_public_v1($pdo,$row,$latest,$now,$health),$rows);
    vp3_github_user_v1($pdo,$actor);
    return ['available'=>true,'watches'=>$watches,'health'=>$health];
}
/** Shared no-network insert after an outer request has verified source and authority. */
function vp3_github_watch_create_verified_v1(PDO $pdo,array $ctx,int $repository,int $number,int $now):array
{
    if(!$pdo->inTransaction())throw new LogicException('Save a verified watch inside its owner transaction.');
    $owner=(int)$ctx['user']['id'];$repo=vp3_github_watch_repository_v1($ctx,$repository);
    if(!$repo||$number<1||$number>2147483647||empty($ctx['policy']['updates']))throw new Vp3DevelopmentGitHubErrorV1('Review current repository watch access.',403);
    $lock=$pdo->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql'?' FOR UPDATE':'';
    $q=$pdo->prepare('SELECT * FROM agent_github_watches_v1 WHERE owner_user_id=? AND repository_id=? AND number=?'.$lock);$q->execute([$owner,$repository,$number]);$old=$q->fetch(PDO::FETCH_ASSOC);$q->closeCursor();
    if($old)return $old;
    $q=$pdo->prepare('SELECT id FROM agent_github_watches_v1 WHERE owner_user_id=?'.$lock);$q->execute([$owner]);$count=count($q->fetchAll(PDO::FETCH_COLUMN));$q->closeCursor();
    if($count>=50)throw new Vp3DevelopmentGitHubErrorV1('This account already has 50 saved PR watches.',422);
    $id=bin2hex(random_bytes(16));$revision=bin2hex(random_bytes(16));$backoff=vp3_github_watch_backoff_v1($pdo,$owner,$ctx['stamp']);
    $pdo->prepare("INSERT INTO agent_github_watches_v1(id,owner_user_id,repository_id,installation_id,number,status,revision,grant_stamp,record_enc,next_due_epoch,retry_until,created_epoch,updated_epoch) VALUES(?,?,?,?,?,'active',?,?,'',?,?,?,?)")
        ->execute([$id,$owner,$repository,$repo['installation_id'],$number,$revision,$ctx['stamp'],max($now,$backoff),$backoff,$now,$now]);
    return vp3_github_watch_row_v1($pdo,$owner,$id);
}
function vp3_github_watch_card_change_v1(PDO $pdo,int $owner,string $watch,int $now):void
{
    require_once __DIR__.'/chat-github-watches-schema-v1.php';
    if(!vp3_chat_github_watches_ready_v1($pdo))return;
    require_once __DIR__.'/chat-github-watches-v1.php';vp3_chat_github_watch_changed_v1($pdo,$owner,$watch,$now);
}
function vp3_github_watch_create_v1(PDO $pdo,array $actor,int $repository,int $number,?callable $http=null,?int $now=null,?string $expectedPolicyRevision=null):array
{
    $now=vp3_github_watch_clock_v1($now);vp3_github_watch_require_v1($pdo);
    if($repository<1||$number<1||$number>2147483647)throw new Vp3DevelopmentGitHubErrorV1('Choose a connected repository and a valid PR number.',422);
    $ctx=vp3_github_watch_authority_v1($pdo,$actor,$repository,$expectedPolicyRevision);$owner=(int)$ctx['user']['id'];
    $q=$pdo->prepare('SELECT * FROM agent_github_watches_v1 WHERE owner_user_id=? AND repository_id=? AND number=?');$q->execute([$owner,$repository,$number]);
    if($old=$q->fetch(PDO::FETCH_ASSOC))return vp3_github_watch_public_v1($pdo,$old,$ctx,$now);
    $backoff=vp3_github_watch_backoff_v1($pdo,$owner,$ctx['stamp']);
    if($backoff>$now)throw new Vp3DevelopmentGitHubErrorV1('GitHub requests are paused. Create this watch after the rate-limit reset.',429,$backoff-$now);
    // Verify numeric repository identity before saving a newly requested source.
    $verified=vp3_github_repo_access_v1($pdo,$actor,$repository,false,$http);
    if(!hash_equals($ctx['stamp'],$verified['stamp']))throw new Vp3DevelopmentGitHubErrorV1('GitHub permissions changed. Reload first.',409);
    $row=section12_owner_transaction($pdo,$owner,static function()use($pdo,$actor,$repository,$number,$owner,$ctx,$now,$expectedPolicyRevision):array{
        $current=vp3_github_watch_authority_v1($pdo,$actor,$repository,$expectedPolicyRevision);
        if(!hash_equals($ctx['stamp'],$current['stamp']))throw new Vp3DevelopmentGitHubErrorV1('GitHub permissions changed. Reload first.',409);
        return vp3_github_watch_create_verified_v1($pdo,$current,$repository,$number,$now);
    });
    return vp3_github_watch_public_v1($pdo,$row,$ctx,$now);
}
function vp3_github_watch_control_v1(PDO $pdo,array $actor,string $id,string $revision,string $operation,?int $now=null,?string $expectedPolicyRevision=null):array
{
    $now=vp3_github_watch_clock_v1($now);vp3_github_watch_require_v1($pdo);$actor=vp3_github_user_v1($pdo,$actor);$owner=(int)$actor['id'];
    if(!in_array($operation,['pause','resume','stop','remove'],true)||!preg_match('/\A[a-f0-9]{32}\z/D',$revision))throw new Vp3DevelopmentGitHubErrorV1('Choose a current watch control.',422);
    $row=section12_owner_transaction($pdo,$owner,static function()use($pdo,$actor,$owner,$id,$revision,$operation,$now,$expectedPolicyRevision):array{
        vp3_github_user_v1($pdo,$actor);$row=vp3_github_watch_row_v1($pdo,$owner,$id);
        if(!$row)throw new Vp3DevelopmentGitHubErrorV1('This GitHub watch is unavailable.',404);
        if(!hash_equals($row['revision'],$revision))throw new Vp3DevelopmentGitHubErrorV1('This watch changed. Refresh before updating it.',409);
        if($operation==='remove'){
            if($row['status']!=='stopped')throw new Vp3DevelopmentGitHubErrorV1('Stop this watch before removing it.',409);
            $pdo->prepare("DELETE FROM agent_github_watches_v1 WHERE id=? AND owner_user_id=? AND revision=? AND status='stopped'")->execute([$id,$owner,$revision]);
            vp3_github_watch_card_change_v1($pdo,$owner,$id,$now);
            if(vp3_github_escalations_ready_v1($pdo)){
                $pdo->prepare('DELETE FROM agent_github_escalation_policies_v1 WHERE watch_id=? AND owner_user_id=?')->execute([$id,$owner]);
                $pdo->prepare("UPDATE agent_github_incidents_v1 SET state='superseded',revision=?,resolved_epoch=?,updated_epoch=? WHERE owner_user_id=? AND watch_id=? AND state='open'")
                    ->execute([bin2hex(random_bytes(16)),$now,$now,$owner,$id]);
                // Submitted/uncertain native requests and their immutable receipt binding remain intact.
            }
            return ['id'=>$id,'revision'=>$revision,'status'=>'removed','removed'=>true];
        }
        $status=match($operation){'pause'=>'paused','stop'=>'stopped',default=>'active'};$stamp=$row['grant_stamp'];$installation=(int)$row['installation_id'];
        if($operation==='resume'){$ctx=vp3_github_watch_authority_v1($pdo,$actor,(int)$row['repository_id'],$expectedPolicyRevision);$stamp=$ctx['stamp'];$installation=$ctx['repository']['installation_id'];}
        $changedGrant=!hash_equals($row['grant_stamp'],$stamp);
        if($row['status']===$status&&!$changedGrant)return $row;
        $next=bin2hex(random_bytes(16));$backoff=$status==='active'?vp3_github_watch_backoff_v1($pdo,$owner,$stamp):0;
        $pdo->prepare('UPDATE agent_github_watches_v1 SET status=?,revision=?,grant_stamp=?,installation_id=?,record_enc=?,evidence_revision=?,last_success_epoch=?,reason=\'\',next_due_epoch=?,retry_until=?,lease_token=\'\',lease_until=0,updated_epoch=? WHERE id=? AND owner_user_id=? AND revision=?')
            ->execute([$status,$next,$stamp,$installation,$changedGrant?'':$row['record_enc'],$changedGrant?'':$row['evidence_revision'],$changedGrant?0:$row['last_success_epoch'],$status==='active'?max($now,$backoff):0,$backoff,$now,$id,$owner,$revision]);
        vp3_github_watch_card_change_v1($pdo,$owner,$id,$now);
        return vp3_github_watch_row_v1($pdo,$owner,$id);
    });
    if($row['removed']??false)return $row;
    try{$ctx=vp3_github_grant_v1($pdo,$actor);}catch(Vp3DevelopmentGitHubErrorV1){$ctx=null;}
    return vp3_github_watch_public_v1($pdo,$row,$ctx,$now);
}

/** Signed webhook delivery can only make a still-authorized watch due; it cannot publish facts. */
function vp3_github_watch_wake_v1(PDO $pdo,int $installation,int $repository,?int $number,int $now):int
{
    if(!vp3_github_watches_ready_v1($pdo)||$installation<1||$repository<1||$number!==null&&($number<1||$number>2147483647))return 0;
    vp3_github_watch_clock_v1($now);$q=$pdo->prepare("SELECT * FROM agent_github_watches_v1 WHERE installation_id=? AND repository_id=? AND status='active'".($number===null?'':' AND number=?').' ORDER BY next_due_epoch,id LIMIT 250');
    $q->execute($number===null?[$installation,$repository]:[$installation,$repository,$number]);$rows=$q->fetchAll(PDO::FETCH_ASSOC);$count=0;$contexts=[];
    foreach($rows as $row){
        $owner=(int)$row['owner_user_id'];
        if(!array_key_exists($owner,$contexts)){try{$contexts[$owner]=vp3_github_grant_v1($pdo,['id'=>$owner]);}catch(Throwable){$contexts[$owner]=null;}}
        if(!vp3_github_watch_current_v1($row,$contexts[$owner]))continue;
        // Read retry_until in the UPDATE too: a concurrent rate-limit response must not be undone.
        $update=$pdo->prepare("UPDATE agent_github_watches_v1 SET next_due_epoch=CASE WHEN retry_until>? THEN retry_until WHEN next_due_epoch>? THEN ? ELSE next_due_epoch END,wake_generation=wake_generation+1 WHERE id=? AND status='active' AND revision=? AND grant_stamp=?");
        $update->execute([$now,$now,$now,$row['id'],$row['revision'],$row['grant_stamp']]);$count+=$update->rowCount();
    }
    return $count;
}
function vp3_github_watch_claim_v1(PDO $pdo,array $candidate,int $now):?array
{
    $owner=(int)$candidate['owner_user_id'];
    return section12_owner_transaction($pdo,$owner,static function()use($pdo,$candidate,$owner,$now):?array{
        $row=vp3_github_watch_row_v1($pdo,$owner,$candidate['id']);
        if(!$row||$row['status']!=='active'||(int)$row['next_due_epoch']>$now||(int)$row['retry_until']>$now||(int)$row['lease_until']>$now)return null;
        // One source read at a time per rotating owner credential, across concurrent worker processes.
        $q=$pdo->prepare("SELECT COUNT(*) FROM agent_github_watches_v1 WHERE owner_user_id=? AND status='active' AND lease_until>? AND id<>?");$q->execute([$owner,$now,$row['id']]);if((int)$q->fetchColumn()>0)return null;
        try{$ctx=vp3_github_grant_v1($pdo,['id'=>$owner]);}catch(Throwable){$ctx=null;}
        if(!vp3_github_watch_current_v1($row,$ctx)){
            $pdo->prepare("UPDATE agent_github_watches_v1 SET status='blocked',reason='access_changed',record_enc='',evidence_revision='',last_success_epoch=0,lease_token='',lease_until=0,next_due_epoch=0,revision=?,updated_epoch=? WHERE id=? AND revision=?")
                ->execute([bin2hex(random_bytes(16)),$now,$row['id'],$row['revision']]);vp3_github_watch_card_change_v1($pdo,$owner,$row['id'],$now);return null;
        }
        $backoff=vp3_github_watch_backoff_v1($pdo,$owner,$ctx['stamp']);
        if($backoff>$now){$pdo->prepare('UPDATE agent_github_watches_v1 SET next_due_epoch=?,retry_until=?,reason=\'rate_limited\' WHERE id=?')->execute([$backoff,$backoff,$row['id']]);vp3_github_watch_card_change_v1($pdo,$owner,$row['id'],$now);return null;}
        $token=bin2hex(random_bytes(16));$q=$pdo->prepare("UPDATE agent_github_watches_v1 SET lease_token=?,lease_until=? WHERE id=? AND revision=? AND status='active' AND lease_until<=?");
        $q->execute([$token,$now+VP3_GITHUB_WATCH_LEASE_V1,$row['id'],$row['revision'],$now]);if($q->rowCount()!==1)return null;
        $row['lease_token']=$token;$row['lease_until']=$now+VP3_GITHUB_WATCH_LEASE_V1;return $row;
    });
}
/**
 * Keep one bounded comparison in the existing private cache. The watch still
 * owns its original evidence hash. A new head or missing job cannot clear a fault.
 */
function vp3_github_watch_comparison_v5(array $prior,array $row,array $record,int $now):array
{
    $identity=[$row['id'],$row['revision'],$row['grant_stamp'],$record['head'],$record['base_sha']??''];
    $scope=hash('sha256',json_encode(array_slice($identity,0,3),JSON_THROW_ON_ERROR));
    $revision=hash('sha256',json_encode($identity,JSON_THROW_ON_ERROR));
    if(($prior['scope']??null)!==$scope)$prior=[];
    $jobs=[];
    foreach(array_merge($record['checks'],$record['workflows']) as $job){
        $key=hash('sha256',json_encode([$job['kind']??'workflow',$job['name'],$job['workflow_id']??0,$job['event']??''],JSON_THROW_ON_ERROR));
        $jobs[$key]=isset($jobs[$key])?'ambiguous':$job['state'];
    }
    ksort($jobs);
    $progress=hash('sha256',json_encode([$revision,$record['state'],$record['counts'],$jobs],JSON_THROW_ON_ERROR));
    $previous=$prior['failure']??null;
    $same=($previous['revision']??null)===$revision;
    $unchanged=($prior['progress']??null)===$progress&&is_int($prior['since']??null)&&$prior['since']<=$now;
    $comparison=['scope'=>$scope,'progress'=>$progress,'since'=>$unchanged?$prior['since']:$now];
    if(!empty($prior['rechecked'])&&(!$same||$record['state']!=='passed'))$previous=null;
    // Retain the original unresolved test even if a later head fails differently.
    if($record['state']==='failure'&&(!$previous||$same)){
        $failed=array_keys(array_filter($jobs,static fn($state)=>$state==='failure'||$state==='cancelled'));
        $required=array_unique(array_merge($previous['jobs']??[],$failed));
        sort($required);
        $comparison['failure']=['revision'=>$revision,'head'=>$record['head'],'base'=>$record['base_sha']??'',
            'jobs'=>array_slice($required,0,120),'partial'=>!empty($previous['partial'])||count($required)>120
                ||!empty($record['checks_omitted'])||count($record['workflows'])>=40||in_array('ambiguous',$jobs,true)];
    }elseif($previous){
        $comparison['failure']=$previous;
        $comparison['same_revision']=$same;
        $comparison['rechecked']=$comparison['same_revision']&&$record['state']==='passed'
            &&!$previous['partial']&&$previous['jobs']&&empty($record['checks_omitted'])&&count($record['workflows'])<40
            &&!array_diff($previous['jobs'],array_keys(array_filter($jobs,static fn($state)=>$state==='success')));
    }
    return $comparison;
}

function vp3_github_watch_complete_v1(PDO $pdo,array $claimed,array $ctx,array $record,int $now,?array $investigation=null,int $investigationRetry=0):bool
{
    $owner=(int)$claimed['owner_user_id'];
    return section12_owner_transaction($pdo,$owner,static function()use($pdo,$claimed,$ctx,$record,$now,$owner,$investigation,$investigationRetry):bool{
        $row=vp3_github_watch_row_v1($pdo,$owner,$claimed['id']);
        if(!$row||$row['status']!=='active'||!hash_equals($row['revision'],$claimed['revision'])||!hash_equals($row['lease_token'],$claimed['lease_token'])||(int)$row['lease_until']<=$now)return false;
        $current=vp3_github_grant_v1($pdo,['id'=>$owner]);
        if(!vp3_github_watch_current_v1($row,$current)||!hash_equals($ctx['stamp'],$current['stamp']))return false;
        $raw=json_encode($record,JSON_THROW_ON_ERROR|JSON_UNESCAPED_SLASHES);if(strlen($raw)>60000)throw new Vp3DevelopmentGitHubErrorV1('This PR observation exceeds the saved-data limit.',503);
        $evidence=$record;unset($evidence['observed_epoch'],$evidence['observed_at']);$hash=hash('sha256',json_encode($evidence,JSON_THROW_ON_ERROR|JSON_UNESCAPED_SLASHES));
        $due=(int)$row['wake_generation']>(int)$claimed['wake_generation']?$now:$now+VP3_GITHUB_WATCH_INTERVAL_V1;
        $due=max($due,(int)$row['retry_until']);
        // Publication is inside the same owner/watch fence as the final durable observation.
        $cache=['stamp'=>$current['stamp'],'record'=>$record];
        // Keep investigation separate from the evidence hash used for owner-call authorization.
        if(vp3_github_investigation_allowed_v1($pdo,$current)){
            $report=$investigation??vp3_github_investigation_previous_v1($row,$record);
            if($report&&hash_equals(vp3_github_investigation_signature_v1($record),$report['signature']??'')){
                [$report['summary'],$report['next_step']]=vp3_github_investigation_summary_v1($report);
                $combined=json_encode($record+['investigation'=>$report],JSON_THROW_ON_ERROR|JSON_UNESCAPED_SLASHES);
                if(strlen($combined)<=60000){
                    $raw=$combined;
                    $candidate=$cache+['investigation'=>array_intersect_key($report,array_flip(['head','summary','next_step','coverage']))];
                    if(strlen(json_encode($candidate,JSON_THROW_ON_ERROR|JSON_UNESCAPED_SLASHES))<=60000)$cache=$candidate;
                }
            }
        }
        $key=vp3_github_cache_key_v1($owner,(int)$row['repository_id'],(int)$row['number']);
        if(!empty($current['policy']['agent_read'])){
            try{
                $prior=vp3_github_setting_v1($pdo,$key)['comparison']??[];
                $candidate=$cache+['comparison'=>vp3_github_watch_comparison_v5($prior,$row,$record,$now)];
                if(strlen(json_encode($candidate,JSON_THROW_ON_ERROR|JSON_UNESCAPED_SLASHES))<=60000)$cache=$candidate;
            }catch(JsonException|TypeError){/* An unreadable prior cache cannot invalidate the new observation. */}
        }
        vp3_github_save_setting_v1($pdo,$key,$cache);
        if(vp3_github_escalations_ready_v1($pdo)){
            require_once __DIR__.'/agent-github-escalations-v1.php';
            vp3_github_escalation_observe_v1($pdo,$row,$claimed,$current,$record,$hash,$now);
        }
        $pdo->prepare("UPDATE agent_github_watches_v1 SET record_enc=?,evidence_revision=?,last_success_epoch=?,next_due_epoch=?,reason='',lease_token='',lease_until=0,updated_epoch=? WHERE id=? AND owner_user_id=? AND revision=? AND lease_token=?")
            ->execute([ai_encrypt_secret($raw),$hash,$now,$due,$now,$row['id'],$owner,$row['revision'],$row['lease_token']]);
        if($investigationRetry>0)vp3_github_watch_rate_pause_v1($pdo,$owner,$row['id'],$current['stamp'],$now+min(86400,max(60,$investigationRetry)),$now);
        vp3_github_watch_card_change_v1($pdo,$owner,$row['id'],$now);
        require_once __DIR__.'/agent-github-repair-tracking-v1.php';
        require_once __DIR__.'/agent-github-retries-v1.php';
        try{vp3_github_retry_observe_v1($pdo,$owner,$row['id'],$record);}
        catch(Throwable $error){if($error instanceof PDOException)throw $error;/* Optional retry projection cannot discard a verified PR observation. */}
        try{vp3_github_repair_observe_v1($pdo,$owner,$row['id'],$now);}
        catch(Throwable $error){if($error instanceof PDOException)throw $error;/* Optional repair evidence cannot discard the core observation. */}
        vp3_github_milestone_v1($pdo,$current['user'],(int)$row['repository_id'],$record,$row['id']);
        vp3_github_watch_retry_chat_v1($pdo,$current,(int)$row['repository_id'],$record);
        return true;
    });
}
/** Caller holds the owner lock; all sibling watches share the credential limit. */
function vp3_github_watch_rate_pause_v1(PDO $pdo,int $owner,string $watch,string $stamp,int $until,int $now):void
{
    $until=max($until,vp3_github_watch_backoff_v1($pdo,$owner,$stamp));
    vp3_github_save_setting_v1($pdo,'agent_github_watch_backoff_v1.'.$owner,['stamp'=>$stamp,'until'=>$until]);
    $pdo->prepare("UPDATE agent_github_watches_v1 SET retry_until=CASE WHEN retry_until<? THEN ? ELSE retry_until END,next_due_epoch=CASE WHEN next_due_epoch<? THEN ? ELSE next_due_epoch END,reason='rate_limited' WHERE owner_user_id=? AND grant_stamp=? AND status='active'")
        ->execute([$until,$until,$until,$until,$owner,$stamp]);
    $siblings=$pdo->prepare("SELECT id FROM agent_github_watches_v1 WHERE owner_user_id=? AND grant_stamp=? AND status='active' AND id<>? LIMIT 50");$siblings->execute([$owner,$stamp,$watch]);
    foreach($siblings->fetchAll(PDO::FETCH_COLUMN) as $id)vp3_github_watch_card_change_v1($pdo,$owner,$id,$now);
}

/** A bounded pre-call verification shares the watch worker's credential lease and provider backoff. */
function vp3_github_watch_refresh_v1(PDO $pdo,int $owner,string $watchId,string $expectedWatchRevision,string $expectedGrantStamp,?callable $http=null,?int $now=null,?float $deadline=null):array
{
    if($pdo->inTransaction())throw new LogicException('Refresh GitHub call evidence outside a transaction.');
    vp3_github_watch_require_v1($pdo);$now=vp3_github_watch_clock_v1($now);$started=microtime(true);
    if($owner<1||preg_match('/\A[a-f0-9]{32}\z/D',$watchId)!==1||preg_match('/\A[a-f0-9]{32}\z/D',$expectedWatchRevision)!==1||preg_match('/\A[a-f0-9]{64}\z/D',$expectedGrantStamp)!==1)
        throw new Vp3DevelopmentGitHubErrorV1('Choose a current owner GitHub watch.',422);
    $deadline=min($deadline??($started+28),$started+28);
    $result=static fn(string $status,string $reason,int $retry=0,?array $observation=null):array=>['status'=>$status,'reason'=>$reason,'retry_until'=>$retry,'observation'=>$observation];
    if(!is_finite($deadline)||$deadline-$started<0.15)return $result('deferred','source_budget',$now+1);
    $clock=static fn():int=>$now+(int)(microtime(true)-$started);$claimed=null;$budget=false;
    try{
        $claim=section12_owner_transaction($pdo,$owner,static function()use($pdo,$owner,$watchId,$expectedWatchRevision,$expectedGrantStamp,$clock,$result):array{
            $at=$clock();$row=vp3_github_watch_row_v1($pdo,$owner,$watchId);
            if(!$row||$row['status']!=='active'||!hash_equals($row['revision'],$expectedWatchRevision))return $result('superseded','watch_changed');
            $grant=vp3_github_grant_v1($pdo,['id'=>$owner]);
            if(!vp3_github_watch_current_v1($row,$grant)||!hash_equals($expectedGrantStamp,$grant['stamp']))return $result('blocked','access_changed');
            $backoff=max((int)$row['retry_until'],vp3_github_watch_backoff_v1($pdo,$owner,$grant['stamp']));
            if($backoff>$at)return $result('deferred','source_backoff',$backoff);
            // The nested claim holds the same owner lock, so a pause/resume cannot replace this exact request.
            $pdo->prepare('UPDATE agent_github_watches_v1 SET next_due_epoch=? WHERE owner_user_id=? AND id=? AND revision=?')->execute([$at,$owner,$watchId,$row['revision']]);
            $work=vp3_github_watch_claim_v1($pdo,['owner_user_id'=>$owner,'id'=>$watchId],$at);
            return $work?['claimed'=>$work,'grant'=>$grant]:$result('deferred','source_busy',$at+5);
        });
        if(!isset($claim['claimed']))return $claim;$claimed=$claim['claimed'];
        $baseHttp=$http??'vp3_dev_pr_http_v1';
        $boundedHttp=static function(string $path,string $token,int $timeout)use($baseHttp,$deadline,&$budget):array{
            $remaining=(int)(($deadline-microtime(true))*1000);
            if($remaining<150){$budget=true;throw new Vp3DevelopmentGitHubErrorV1('GitHub verification reached its worker budget.',503,1);}
            return $baseHttp($path,$token,max(1,min($timeout,$remaining)));
        };
        $remaining=$deadline-microtime(true);$expires=(int)$claim['grant']['row']['access_expires_at'];
        // OAuth rotation has a separate bounded 12-second transport; do not start it without room.
        if($remaining<0.15||($expires>0&&$expires<=time()+60&&$remaining<12.2)){$budget=true;throw new Vp3DevelopmentGitHubErrorV1('GitHub verification reached its worker budget.',503,1);}
        $ctx=vp3_github_repo_access_v1($pdo,['id'=>$owner],(int)$claimed['repository_id'],false,$boundedHttp);
        if(!hash_equals($ctx['stamp'],$expectedGrantStamp))throw new Vp3DevelopmentGitHubErrorV1('GitHub access changed.',409);
        $record=vp3_github_fetch_pr_v1($ctx,(int)$claimed['number']);
        if(microtime(true)>=$deadline){$budget=true;throw new Vp3DevelopmentGitHubErrorV1('GitHub verification reached its worker budget.',503,1);}
        $at=$clock();if(!vp3_github_watch_complete_v1($pdo,$claimed,$ctx,$record,$at))return $result('superseded','source_changed');
        $evidence=$record;unset($evidence['observed_epoch'],$evidence['observed_at']);
        return $result('verified','eligible',0,['owner_user_id'=>$owner,'watch_id'=>$watchId,'watch_revision'=>$claimed['revision'],
            // A wake during this read cannot be mistaken for a check of that newer generation.
            'watch_generation'=>(int)$claimed['wake_generation'],'grant_stamp'=>$ctx['stamp'],'installation_id'=>(int)$claimed['installation_id'],
            'repository_id'=>(int)$claimed['repository_id'],'number'=>(int)$claimed['number'],'head_sha'=>$record['head'],
            'evidence_revision'=>hash('sha256',json_encode($evidence,JSON_THROW_ON_ERROR|JSON_UNESCAPED_SLASHES)),'verified_epoch'=>$at,'record'=>$record]);
    }catch(Throwable $error){
        $at=$clock();$outcome='blocked';
        if($claimed){try{$outcome=vp3_github_watch_fail_v1($pdo,$claimed,$error,$at);}catch(Throwable){return $result('deferred','source_unavailable',$at+30);}}
        if($outcome==='superseded')return $result('superseded','source_changed');
        if(!$claimed){
            if($error instanceof PDOException)return $result('deferred','source_busy',$at+5);
            return in_array((int)$error->getCode(),[401,403,404,409],true)?$result('blocked','access_changed'):$result('deferred','source_unavailable',$at+30);
        }
        if($outcome==='blocked')return $result('blocked','access_changed');
        $row=vp3_github_watch_row_v1($pdo,$owner,$watchId);$retry=$row?(int)$row['retry_until']:$at+30;
        return $result('deferred',$budget?'source_budget':((int)$error->getCode()===429?'source_backoff':((int)$error->getCode()===409?'source_required':'source_unavailable')),$retry);
    }
}
/** Retry only the current milestone in the owner's existing eligible private Chat. */
function vp3_github_watch_retry_chat_v1(PDO $pdo,array $ctx,int $repository,array $record):void
{
    if(!($ctx['policy']['agent_read']??false)||!has_permission('chat.access',$ctx['user'],true))return;
    $owner=(int)$ctx['user']['id'];$identity=hash('sha256',$ctx['stamp'].'|'.$record['head'].'|'.$record['state']);
    $key='agent_github_event_v1.'.$owner.'.'.hash('sha256',$repository.'|'.$record['number'].'|'.$identity);$event=vp3_github_setting_v1($pdo,$key);
    if(!$event||!hash_equals($event['stamp']??'',$ctx['stamp'])||($event['chat_message']??null)!==null)return;
    try{$id=vp3_github_chat_milestone_v1($pdo,$ctx['user'],$event);}catch(Throwable $error){if($error instanceof PDOException)throw $error;$id=null;}
    $event['chat_message']=$id;$event['chat_status']=$id===null?'waiting_for_chat':'delivered';vp3_github_save_setting_v1($pdo,$key,$event);
}
function vp3_github_watch_fail_v1(PDO $pdo,array $claimed,Throwable $error,int $now):string
{
    $owner=(int)$claimed['owner_user_id'];
    return section12_owner_transaction($pdo,$owner,static function()use($pdo,$claimed,$error,$now,$owner):string{
        try{$current=vp3_github_grant_v1($pdo,['id'=>$owner]);}catch(Throwable){$current=null;}
        $blocked=!vp3_github_watch_current_v1($claimed,$current)||in_array((int)$error->getCode(),[401,403,404],true);
        // A moving PR head and a credential refresh race both use 409; they remain retryable if authority is unchanged.
        $rate=(int)$error->getCode()===429;$reason=$blocked?'access_changed':($rate?'rate_limited':((int)$error->getCode()===409?'source_changed':'check_unavailable'));
        $retry=$error instanceof Vp3DevelopmentGitHubErrorV1?$error->retryAfter:0;$delay=min(86400,max($rate?60:30,$retry));$until=$now+$delay;
        // Release the lease and establish the credential-wide backoff under the same owner lock.
        // Another worker cannot claim a sibling PR between these writes.
        $q=$pdo->prepare("UPDATE agent_github_watches_v1 SET status=?,reason=?,next_due_epoch=?,retry_until=?,lease_token='',lease_until=0,record_enc=CASE WHEN ?=1 THEN '' ELSE record_enc END,evidence_revision=CASE WHEN ?=1 THEN '' ELSE evidence_revision END,last_success_epoch=CASE WHEN ?=1 THEN 0 ELSE last_success_epoch END,updated_epoch=? WHERE id=? AND owner_user_id=? AND revision=? AND lease_token=? AND status='active'");
        $q->execute([$blocked?'blocked':'active',$reason,$blocked?0:$until,$blocked?0:$until,$blocked?1:0,$blocked?1:0,$blocked?1:0,$now,$claimed['id'],$owner,$claimed['revision'],$claimed['lease_token']]);
        $changed=$q->rowCount()>0;
        if($changed){
            // Historical encrypted watch content can explain a delayed check, but it cannot
            // remain current Agent evidence after this worker failed to verify the source.
            $pdo->prepare('DELETE FROM settings WHERE setting_key=?')->execute([vp3_github_cache_key_v1($owner,(int)$claimed['repository_id'],(int)$claimed['number'])]);
            vp3_github_watch_card_change_v1($pdo,$owner,$claimed['id'],$now);
        }
        if($rate&&!$blocked){
            vp3_github_watch_rate_pause_v1($pdo,$owner,$claimed['id'],$claimed['grant_stamp'],$until,$now);
        }
        return !$changed?'superseded':($blocked?'blocked':'deferred');
    });
}
function vp3_github_watch_preview_v1(PDO $pdo,?int $now=null):array
{
    $now=vp3_github_watch_clock_v1($now);vp3_github_watch_require_v1($pdo);$q=$pdo->prepare("SELECT COUNT(*) FROM agent_github_watches_v1 WHERE status='active' AND next_due_epoch<=? AND retry_until<=? AND lease_until<=?");$q->execute([$now,$now,$now]);
    return ['due'=>(int)$q->fetchColumn(),'health'=>vp3_github_watch_health_v1($pdo,$now),'read_only'=>true];
}
function vp3_github_watch_tick_v1(PDO $pdo,?int $clock=null,?callable $http=null,int $limit=10):array
{
    // Release maintenance is optional on installations whose additive upgrade has not run.
    require_once __DIR__.'/github-release-schema-v1.php';
    if(vp3_github_releases_ready_v1($pdo)){try{require_once __DIR__.'/github-release-management-v1.php';vp3_github_release_cleanup_v1($pdo,$clock??time());}catch(Throwable){error_log('VP3 GitHub release retention maintenance deferred.');}}
    require_once __DIR__.'/github-release-coordination-schema-v1.php';
    if(vp3_github_linked_ready_v1($pdo)){try{require_once __DIR__.'/github-release-coordination-v1.php';vp3_github_linked_tick_v1($pdo,$clock??time());}catch(Throwable){error_log('VP3 coordinated release observation deferred.');}}
    $now=vp3_github_watch_clock_v1($clock);vp3_github_watch_require_v1($pdo);$limit=max(1,min(50,$limit));$started=microtime(true);
    $counts=['claimed'=>0,'updated'=>0,'blocked'=>0,'deferred'=>0,'superseded'=>0,'errors'=>0];
    $pdo->prepare('UPDATE agent_github_watch_worker_v1 SET last_started_epoch=CASE WHEN last_started_epoch<? THEN ? ELSE last_started_epoch END WHERE id=1')->execute([$now,$now]);
    require_once __DIR__.'/chat-github-watches-schema-v1.php';
    if(vp3_chat_github_watches_ready_v1($pdo)){
        require_once __DIR__.'/chat-github-watches-v1.php';
        $inactive=$pdo->query("SELECT w.id,w.owner_user_id FROM agent_github_watches_v1 w INNER JOIN users u ON u.id=w.owner_user_id WHERE w.status='active' AND u.is_active<>1 ORDER BY w.owner_user_id,w.id LIMIT 100")->fetchAll(PDO::FETCH_ASSOC);
        foreach($inactive as $candidate)vp3_chat_github_watch_atomic_v1($pdo,(int)$candidate['owner_user_id'],static function()use($pdo,$candidate,$now):void{
            $q=$pdo->prepare('SELECT is_active FROM users WHERE id=?'.vp3_chat_github_watch_lock_v1($pdo));$q->execute([$candidate['owner_user_id']]);$active=$q->fetchColumn();$q->closeCursor();
            if($active===false||(int)$active===1)return;
            $q=$pdo->prepare("UPDATE agent_github_watches_v1 SET status='blocked',reason='account_unavailable',next_due_epoch=0,lease_token='',lease_until=0,record_enc='',evidence_revision='',last_success_epoch=0,updated_epoch=? WHERE id=? AND owner_user_id=? AND status='active'");
            $q->execute([$now,$candidate['id'],$candidate['owner_user_id']]);
            if($q->rowCount()>0)vp3_github_watch_card_change_v1($pdo,(int)$candidate['owner_user_id'],$candidate['id'],$now);
        },false);
    }else $pdo->prepare("UPDATE agent_github_watches_v1 SET status='blocked',reason='account_unavailable',next_due_epoch=0,lease_token='',lease_until=0,record_enc='',evidence_revision='',last_success_epoch=0,updated_epoch=? WHERE status='active' AND owner_user_id IN(SELECT id FROM users WHERE is_active<>1)")->execute([$now]);
    $q=$pdo->prepare("SELECT id,owner_user_id FROM agent_github_watches_v1 WHERE status='active' AND next_due_epoch<=? AND retry_until<=? AND lease_until<=? ORDER BY next_due_epoch,owner_user_id,id LIMIT 100");$q->execute([$now,$now,$now]);$candidates=$q->fetchAll(PDO::FETCH_ASSOC);
    foreach($candidates as $candidate){
        // Token rotation can take 12 seconds before the 16-second read budget.
        // Leave room for both and the commit before the next cron minute.
        if($counts['claimed']>=$limit||microtime(true)-$started>25)break;
        $at=$now+(int)(microtime(true)-$started);$claimed=null;
        try{
            $claimed=vp3_github_watch_claim_v1($pdo,$candidate,$at);if(!$claimed)continue;$counts['claimed']++;
            $ctx=vp3_github_repo_access_v1($pdo,['id'=>(int)$claimed['owner_user_id']],(int)$claimed['repository_id'],false,$http);
            if(!hash_equals($claimed['grant_stamp'],$ctx['stamp']))throw new Vp3DevelopmentGitHubErrorV1('GitHub permissions changed.',409);
            $record=vp3_github_fetch_pr_v1($ctx,(int)$claimed['number']);$investigation=null;$investigationRetry=0;
            if(vp3_github_investigation_allowed_v1($pdo,$ctx)&&vp3_github_investigation_signature_v1($record)!==''){
                $previous=vp3_github_investigation_previous_v1($claimed,$record);
                // Cache identical evidence; retry limited coverage on a slower cadence.
                if(!$previous||($previous['epoch']??0)<$at-600){
                    try{$investigation=vp3_github_investigation_collect_v1($record,(int)$claimed['repository_id'],[$ctx['client'],'get'],$at);}
                    catch(Throwable $error){
                        // A moving head invalidates the core observation. Optional
                        // evidence failures alone do not block or erase monitoring.
                        if($error instanceof PDOException||(int)$error->getCode()===409)throw $error;
                        $rate=(int)$error->getCode()===429;
                        $investigation=vp3_github_investigation_unavailable_v1($record,$at,$rate);
                        if($rate)$investigationRetry=$error instanceof Vp3DevelopmentGitHubErrorV1?max(60,$error->retryAfter):60;
                    }
                }
            }
            $done=$now+(int)(microtime(true)-$started);
            $committed=vp3_github_watch_complete_v1($pdo,$claimed,$ctx,$record,$done,$investigation,$investigationRetry);
            $counts[$committed?'updated':'superseded']++;
            if($committed&&!$investigationRetry&&microtime(true)-$started<20){
                try{vp3_github_watch_inventory_v7($pdo,$ctx,$claimed);}
                catch(Throwable){error_log('VP3 GitHub inventory refresh deferred.');}
            }
        }catch(Throwable $error){
            $counts['errors']++;$done=$now+(int)(microtime(true)-$started);
            if($claimed){try{$outcome=vp3_github_watch_fail_v1($pdo,$claimed,$error,$done);$counts[$outcome]++;}catch(Throwable){/* The expiring lease permits a later worker to recover. */}}
            elseif(in_array((int)$error->getCode(),[401,403,404],true))$counts['blocked']++;
        }
    }
    $done=$now+(int)(microtime(true)-$started);$column=$counts['errors']?'last_error_epoch':'last_success_epoch';
    $pdo->prepare("UPDATE agent_github_watch_worker_v1 SET last_finished_epoch=CASE WHEN last_finished_epoch<? THEN ? ELSE last_finished_epoch END,$column=CASE WHEN $column<? THEN ? ELSE $column END WHERE id=1")->execute([$done,$done,$done,$done]);
    return $counts;
}
