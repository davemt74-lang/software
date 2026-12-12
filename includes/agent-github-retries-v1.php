<?php
declare(strict_types=1);
require_once __DIR__.'/agent-github-retries-schema-v1.php';
require_once __DIR__.'/agent-github-repairs-v1.php';

/** A retry has its own consent and grants no code publication or merge authority. */
function vp3_github_retry_authority_v1(PDO $pdo,array $scope,string $watchId,?array $receipt=null):array
{
    $private=vp3_private_owner_chat_scope_v1($pdo,$scope['user'],(int)$scope['agent_id'],(int)$scope['conversation_id'],$pdo->inTransaction());
    $watch=vp3_github_watch_row_v1($pdo,(int)$private['user']['id'],$watchId);
    $origin=['owner_user_id'=>$private['user']['id'],'agent_id'=>$private['agent_id'],'conversation_id'=>$private['conversation_id'],'watch_id'=>$watchId];
    if(!$watch||!vp3_github_repair_origin_bound_v1($pdo,$origin))throw new DomainException('Open the original saved GitHub watch card.',403);
    $grant=vp3_github_watch_authority_v1($pdo,$private['user'],(int)$watch['repository_id']);
    if(!vp3_github_watch_current_v1($watch,$grant)||empty($grant['policy']['agent_read'])||empty($grant['policy']['workflow_retry'])
        ||!(vp3_specialist_management_access_v1($pdo,$private['user'],'github',false)['allowed']??false))
        throw new DomainException('Enable reviewed workflow retries and the GitHub specialist in Connections.',403);
    if($receipt&&(!hash_equals($receipt['grant_stamp'],$grant['stamp'])||(int)$receipt['agent_id']!==$private['agent_id']||(int)$receipt['conversation_id']!==$private['conversation_id']))
        throw new DomainException('The original retry account, Chat or GitHub access changed.',403);
    return ['scope'=>$private,'watch'=>$watch,'grant'=>$grant];
}
function vp3_github_retry_rate_v1(PDO $pdo,array $authority,Throwable $error):void
{
    if((int)$error->getCode()!==429)return;
    $owner=(int)$authority['scope']['user']['id'];$stamp=$authority['grant']['stamp'];$now=time();
    $delay=$error instanceof Vp3DevelopmentGitHubErrorV1?$error->retryAfter:60;
    section12_owner_transaction($pdo,$owner,static function()use($pdo,$authority,$owner,$stamp,$now,$delay):void{
        $grant=vp3_github_grant_v1($pdo,$authority['scope']['user']);if(!hash_equals($stamp,$grant['stamp']))return;
        vp3_github_watch_rate_pause_v1($pdo,$owner,$authority['watch']['id'],$stamp,$now+min(86400,max(60,$delay)),$now);
    });
}
/** Fresh source proof: bounded GETs only; never reserve or execute a retry. */
function vp3_github_retry_source_v1(PDO $pdo,array $scope,string $watchId,int $runId,?callable $http=null):array
{
    if($pdo->inTransaction())throw new LogicException('Read retry source outside SQL locks.');
    if(!vp3_github_retries_ready_v1($pdo))throw new DomainException('Run Database Upgrade to enable reviewed workflow retries.',503);
    $a=vp3_github_retry_authority_v1($pdo,$scope,$watchId);$watch=$a['watch'];$grant=$a['grant'];$now=time();
    if($runId<1||$runId>9007199254740991||$watch['status']!=='active'||(int)$watch['last_success_epoch']<$now-300)
        throw new DomainException('Wait for a fresh active watch before reviewing a retry.',409);
    if(vp3_github_watch_backoff_v1($pdo,(int)$scope['user']['id'],$grant['stamp'])>$now)throw new DomainException('GitHub requests are paused until the provider retry delay expires.',429);
    $record=vp3_github_watch_public_v1($pdo,$watch,$grant,$now)['record'];$observed=null;
    foreach($record['workflows']??[] as $run)if(($run['url']??'')==='https://github.com/'.$record['repository'].'/actions/runs/'.$runId)$observed=$run;
    if(!$observed||$observed['state']!=='failure'||!empty($record['merged'])||!empty($record['closed']))throw new DomainException('Choose a failed workflow on the current open PR.',409);
    try{
        $ctx=vp3_github_repo_access_v1($pdo,$scope['user'],(int)$watch['repository_id'],false,$http);$client=$ctx['client'];$prefix='/repos/'.$ctx['repository']['full_name'];
        $repository=$client->get($prefix);
        if(($repository['permissions']['push']??false)!==true||!empty($repository['archived'])||!empty($repository['disabled']))throw new DomainException('Your GitHub account needs write access to retry this repository’s workflows.',403);
        $installation=null;foreach($client->pages('/user/installations','installations') as $item)if(($item['id']??null)===(int)$watch['installation_id'])$installation=$item;
        if(($installation['permissions']['actions']??null)!=='write'||!empty($installation['suspended_at']))throw new DomainException('The installed GitHub App needs Actions write permission for reviewed retries.',403);
        $pr=$client->get($prefix.'/pulls/'.$watch['number']);
        $checkPr=static function(array $pr)use($watch,$record):void{
            if(($pr['number']??null)!==(int)$watch['number']||($pr['base']['repo']['id']??null)!==(int)$watch['repository_id']
                ||($pr['state']??'')!=='open'||!empty($pr['merged'])||!empty($pr['merged_at'])
                ||($pr['head']['sha']??'')!==($record['head']??null)||($pr['base']['sha']??'')!==($record['base_sha']??null))
                throw new DomainException('The PR head or base changed. Wait for the current watch and review again.',409);
        };$checkPr($pr);
        $run=$client->get($prefix.'/actions/runs/'.$runId);$attempt=$run['run_attempt']??null;$workflow=$run['workflow_id']??null;
        $related=false;foreach($run['pull_requests']??[] as $item)if(($item['number']??null)===(int)$watch['number']&&($item['head']['sha']??'')===$record['head']&&($item['base']['sha']??'')===$record['base_sha'])$related=true;
        if(($run['id']??null)!==$runId||($run['repository']['id']??null)!==(int)$watch['repository_id']||($run['head_sha']??'')!==$record['head']
            ||!is_int($attempt)||$attempt!==$observed['attempt']||!is_int($workflow)||$workflow<1||$workflow>9007199254740991||!$related
            ||($run['event']??'')!=='pull_request'||($run['status']??'')!=='completed'||!in_array($run['conclusion']??'', ['failure','timed_out','startup_failure'],true))
            throw new DomainException('The failed run or attempt changed, or it is not an eligible PR workflow.',409);
        $data=$client->get($prefix.'/actions/runs/'.$runId.'/attempts/'.$attempt.'/jobs?per_page=100&page=1');$jobs=$data['jobs']??null;$failed=[];
        if(!is_array($jobs)||!array_is_list($jobs)||count($jobs)>100||($data['total_count']??null)!==count($jobs))throw new DomainException('The complete failed-job list is unavailable.',503);
        foreach($jobs as $job){
            if(!is_int($job['id']??null)||$job['id']<1||$job['id']>9007199254740991||($job['run_id']??null)!==$runId||($job['head_sha']??'')!==$record['head']
                ||($job['run_attempt']??null)!==$attempt||($job['status']??'')!=='completed')throw new DomainException('The job identity or attempt could not be verified.',409);
            if(in_array($job['conclusion']??'', ['failure','timed_out','startup_failure'],true))$failed[]=['id'=>$job['id'],'conclusion'=>$job['conclusion']];
        }
        if(!$failed)throw new DomainException('No failed jobs remain in this run.',409);
        usort($failed,static fn($x,$y)=>$x['id']<=>$y['id']);
        if(count(array_unique(array_column($failed,'id')))!==count($failed))throw new DomainException('GitHub returned duplicate failed jobs.',503);
        $checkPr($client->get($prefix.'/pulls/'.$watch['number']));
        $latest=vp3_github_retry_authority_v1($pdo,$scope,$watchId);
        if(!hash_equals($grant['stamp'],$ctx['stamp'])||!hash_equals($grant['stamp'],$latest['grant']['stamp'])||!hash_equals($watch['revision'],$latest['watch']['revision']))throw new DomainException('The watch or GitHub access changed during review.',409);
        $proof=['watch_id'=>$watchId,'watch_revision'=>$watch['revision'],'grant_stamp'=>$grant['stamp'],'repository_id'=>(int)$watch['repository_id'],
            'repository'=>$ctx['repository']['full_name'],'pr_number'=>(int)$watch['number'],'head_sha'=>$record['head'],'base_sha'=>$record['base_sha'],
            'run_id'=>$runId,'workflow_id'=>$workflow,'source_attempt'=>$attempt,'workflow_name'=>vp3_dev_pr_text_v1($run['name']??'Workflow',160),'failed_jobs'=>$failed];
        return ['authority'=>$latest,'proof'=>$proof,'client'=>$client,'token'=>$ctx['token']];
    }catch(Throwable $error){vp3_github_retry_rate_v1($pdo,$a,$error);throw $error;}
}
function vp3_github_retry_hash_v1(array $proof,int $epoch,array $grant):string
{return hash_hmac('sha256',json_encode([$proof,$epoch],JSON_THROW_ON_ERROR),$grant['row']['authorization_key']);}
function vp3_github_retry_review_v1(PDO $pdo,array $scope,string $watchId,int $runId,?callable $http=null):array
{
    $source=vp3_github_retry_source_v1($pdo,$scope,$watchId,$runId,$http);$epoch=time();
    return ['ready'=>true,'proof'=>$source['proof'],'review_epoch'=>$epoch,'expires_epoch'=>$epoch+120,
        'review_revision'=>vp3_github_retry_hash_v1($source['proof'],$epoch,$source['authority']['grant']),
        'effect'=>'Retry the failed jobs and their dependent jobs in this exact PR workflow once. GitHub Actions usage may be charged. Another failure requires a new review.'];
}
function vp3_github_retry_row_v1(PDO $pdo,int $owner,string $id):?array
{
    if(!vp3_github_retries_ready_v1($pdo)||!preg_match('/\A[a-f0-9]{32}\z/D',$id))return null;
    $q=$pdo->prepare('SELECT * FROM agent_github_retries_v1 WHERE owner_user_id=? AND id=?');$q->execute([$owner,$id]);$row=$q->fetch(PDO::FETCH_ASSOC);$q->closeCursor();return $row?:null;
}
function vp3_github_retry_public_v1(PDO $pdo,array $scope,string $id):array
{
    $row=vp3_github_retry_row_v1($pdo,(int)$scope['user']['id'],$id);
    if(!$row||(int)$row['agent_id']!==(int)$scope['agent_id']||(int)$row['conversation_id']!==(int)$scope['conversation_id'])throw new DomainException('This retry is unavailable in this Chat.',404);
    $base=['id'=>$id,'available'=>false,'state'=>'blocked','reason'=>'access_changed'];
    try{$a=vp3_github_retry_authority_v1($pdo,$scope,$row['watch_id'],$row);}catch(DomainException|Vp3DevelopmentGitHubErrorV1){return $base;}
    $proof=json_decode(ai_decrypt_secret($row['proof_enc']),true,16,JSON_THROW_ON_ERROR);$state=$row['state'];$reason=$row['reason'];
    if($a['watch']['status']!=='active'||!hash_equals($row['watch_revision'],$a['watch']['revision'])){$state='blocked';$reason='watch_changed';}
    return array_replace($base,['available'=>true,'state'=>$state,'reason'=>$reason,'proof'=>$proof,'revision'=>$row['revision'],
        'observed_attempt'=>(int)$row['observed_attempt'],'accepted'=>(int)$row['accepted_epoch']>0,'created_epoch'=>(int)$row['created_epoch'],'updated_epoch'=>(int)$row['updated_epoch']]);
}
function vp3_github_retry_for_watch_v1(PDO $pdo,array $scope,string $watchId):array
{
    if(!vp3_github_retries_ready_v1($pdo))return [];
    $q=$pdo->prepare('SELECT id FROM agent_github_retries_v1 WHERE owner_user_id=? AND agent_id=? AND conversation_id=? AND watch_id=? ORDER BY created_epoch DESC,id DESC LIMIT 5');
    $q->execute([(int)$scope['user']['id'],(int)$scope['agent_id'],(int)$scope['conversation_id'],$watchId]);$ids=$q->fetchAll(PDO::FETCH_COLUMN);$q->closeCursor();
    return array_map(static fn($id)=>vp3_github_retry_public_v1($pdo,$scope,$id),$ids);
}
function vp3_github_retry_update_v1(PDO $pdo,array $row,string $state,string $reason='',int $attempt=0,bool $accepted=false):void
{
    if(!$pdo->inTransaction())throw new LogicException('Update retry receipts inside an owner transaction.');
    if(!in_array($state,['submitting','submitted','uncertain','rejected','blocked','superseded','queued','running','passed','failed','cancelled'],true))throw new LogicException('Invalid retry state.');
    $now=time();
    $pdo->prepare('UPDATE agent_github_retries_v1 SET state=?,reason=?,revision=?,observed_attempt=?,accepted_epoch=?,updated_epoch=? WHERE id=? AND owner_user_id=?')
        ->execute([$state,$reason,bin2hex(random_bytes(16)),max((int)$row['observed_attempt'],$attempt),max((int)$row['accepted_epoch'],$accepted?$now:0),$now,$row['id'],$row['owner_user_id']]);
    vp3_github_watch_card_change_v1($pdo,(int)$row['owner_user_id'],$row['watch_id'],$now);
}
/** The only write transport accepts a fixed failed-jobs endpoint and never retries. */
if(!function_exists('vp3_github_retry_post_v1')){
function vp3_github_retry_post_v1(string $path,string $token,int $timeout):array
{
    if(!preg_match('~\A/repos/[A-Za-z0-9-]+/[A-Za-z0-9_.-]+/actions/runs/[1-9][0-9]{0,15}/rerun-failed-jobs\z~D',$path))throw new LogicException('Invalid retry resource.');
    if(!function_exists('curl_init'))throw new RuntimeException('GitHub retry transport is unavailable.');
    $headers=[];$curl=curl_init('https://api.github.com'.$path);
    curl_setopt_array($curl,[CURLOPT_POST=>true,CURLOPT_POSTFIELDS=>'{}',CURLOPT_FOLLOWLOCATION=>false,CURLOPT_CONNECTTIMEOUT_MS=>1500,CURLOPT_TIMEOUT_MS=>min(4500,max(150,$timeout)),
        CURLOPT_SSL_VERIFYPEER=>true,CURLOPT_SSL_VERIFYHOST=>2,CURLOPT_HTTPHEADER=>['Accept: application/vnd.github+json','Content-Type: application/json','Authorization: Bearer '.$token,'X-GitHub-Api-Version: 2022-11-28','User-Agent: VP3-Reviewed-Workflow-Retry/1'],
        CURLOPT_HEADERFUNCTION=>static function($handle,string $line)use(&$headers):int{if(str_contains($line,':')){[$key,$value]=explode(':',$line,2);$key=strtolower(trim($key));if(in_array($key,['retry-after','x-ratelimit-reset','x-ratelimit-remaining'],true))$headers[$key]=substr(trim($value),0,100);}return strlen($line);},
        CURLOPT_WRITEFUNCTION=>static fn($handle,string $chunk):int=>strlen($chunk)]);
    try{$ok=curl_exec($curl);$status=(int)curl_getinfo($curl,CURLINFO_RESPONSE_CODE);}finally{curl_close($curl);}
    return ['status'=>$ok===false?0:$status,'headers'=>$headers];
}}
/** Resolve only the same approval in its original private Chat, even after a lost response. */
function vp3_github_retry_existing_v1(PDO $pdo,array $scope,string $watchId,int $runId,string $revision):?array
{
    if(!vp3_github_retries_ready_v1($pdo))return null;
    $q=$pdo->prepare('SELECT id FROM agent_github_retries_v1 WHERE owner_user_id=? AND watch_id=? AND run_id=? AND review_revision=?');
    $q->execute([(int)$scope['user']['id'],$watchId,$runId,$revision]);
    $existing=$q->fetchColumn();
    $q->closeCursor();
    return $existing===false?null:vp3_github_retry_public_v1($pdo,$scope,$existing);
}

function vp3_github_retry_approve_v1(PDO $pdo,array $scope,string $watchId,int $runId,int $epoch,string $revision,?callable $http=null,?callable $post=null,?callable $currentAuthority=null):array
{
    require_once __DIR__.'/chat-github-watches-v1.php';vp3_chat_github_watch_current_v1($currentAuthority);
    // Lost browser acknowledgements recover the durable original receipt first.
    $existing=vp3_github_retry_existing_v1($pdo,$scope,$watchId,$runId,$revision);
    if($existing!==null)return $existing;
    if($epoch<time()-120||$epoch>time())throw new DomainException('This retry review expired. Review the current failed run again.',409);
    try{$source=vp3_github_retry_source_v1($pdo,$scope,$watchId,$runId,$http);}
    catch(DomainException $error){
        // Another approval may have already advanced the provider attempt during the remote read.
        if((int)$error->getCode()!==409)throw $error;
        vp3_chat_github_watch_current_v1($currentAuthority);
        $existing=vp3_github_retry_existing_v1($pdo,$scope,$watchId,$runId,$revision);
        if($existing!==null)return $existing;
        throw $error;
    }
    $proof=$source['proof'];$a=$source['authority'];$owner=(int)$scope['user']['id'];
    if(!hash_equals(vp3_github_retry_hash_v1($proof,$epoch,$a['grant']),$revision))throw new DomainException('The reviewed PR, run, failed jobs or permissions changed.',409);
    $id=bin2hex(random_bytes(16));$now=time();$inserted=false;
    try{
        $saved=vp3_chat_github_watch_browser_atomic_v1($pdo,$owner,static function()use($pdo,$scope,$watchId,$a,$proof,$revision,$id,$now,&$inserted,$currentAuthority):string{
            vp3_chat_github_watch_current_v1($currentAuthority);$live=vp3_github_retry_authority_v1($pdo,$scope,$watchId);
            if(!hash_equals($live['grant']['stamp'],$a['grant']['stamp'])||!hash_equals($live['watch']['revision'],$proof['watch_revision'])||$live['watch']['status']!=='active')throw new DomainException('The watch or access changed before approval.',409);
            $q=$pdo->prepare('SELECT id,owner_user_id,agent_id,conversation_id FROM agent_github_retries_v1 WHERE repository_id=? AND run_id=? AND source_attempt=?');$q->execute([$proof['repository_id'],$proof['run_id'],$proof['source_attempt']]);$old=$q->fetch(PDO::FETCH_ASSOC);$q->closeCursor();
            if($old){if((int)$old['owner_user_id']!==(int)$scope['user']['id']||(int)$old['agent_id']!==(int)$scope['agent_id']||(int)$old['conversation_id']!==(int)$scope['conversation_id'])throw new DomainException('This run attempt already has a reviewed retry. Check its original Chat.',409);return $old['id'];}
            $pdo->prepare('INSERT INTO agent_github_retries_v1(id,owner_user_id,agent_id,conversation_id,watch_id,watch_revision,grant_stamp,repository_id,run_id,source_attempt,review_revision,proof_enc,state,revision,created_epoch,updated_epoch) VALUES(?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)')
                ->execute([$id,$scope['user']['id'],$scope['agent_id'],$scope['conversation_id'],$watchId,$proof['watch_revision'],$proof['grant_stamp'],$proof['repository_id'],$proof['run_id'],$proof['source_attempt'],$revision,ai_encrypt_secret(json_encode($proof,JSON_THROW_ON_ERROR)),'submitting',bin2hex(random_bytes(16)),$now,$now]);
            vp3_github_watch_card_change_v1($pdo,(int)$scope['user']['id'],$watchId,$now);$inserted=true;return $id;
        },$currentAuthority);
    }catch(PDOException $error){
        if(!in_array((string)$error->getCode(),['23000','23505'],true))throw $error;
        vp3_chat_github_watch_current_v1($currentAuthority);
        $existing=vp3_github_retry_existing_v1($pdo,$scope,$watchId,$runId,$revision);
        if($existing!==null)return $existing;
        throw new DomainException('This run attempt already has a reviewed retry. Check the original Chat.',409);
    }
    if(!$inserted)return vp3_github_retry_public_v1($pdo,$scope,$saved);
    $dispatched=false;$state='blocked';$reason='verification_unavailable';$accepted=false;$post??='vp3_github_retry_post_v1';
    try{
        // A final live run/PR read fences an intervening manual rerun or new commit.
        $client=$source['client'];$prefix='/repos/'.$proof['repository'];$run=$client->get($prefix.'/actions/runs/'.$runId);$pr=$client->get($prefix.'/pulls/'.$proof['pr_number']);
        if(($run['run_attempt']??null)!==$proof['source_attempt']||($run['id']??null)!==$runId||($run['repository']['id']??null)!==$proof['repository_id']
            ||($run['head_sha']??'')!==$proof['head_sha']||($run['workflow_id']??null)!==$proof['workflow_id']||($run['status']??'')!=='completed'
            ||($run['event']??'')!=='pull_request'||!in_array($run['conclusion']??'', ['failure','timed_out','startup_failure'],true)
            ||($pr['number']??null)!==$proof['pr_number']||($pr['base']['repo']['id']??null)!==$proof['repository_id']
            ||($pr['head']['sha']??'')!==$proof['head_sha']||($pr['base']['sha']??'')!==$proof['base_sha']||($pr['state']??'')!=='open'||!empty($pr['merged'])||!empty($pr['merged_at']))throw new DomainException('The PR or run attempt changed before dispatch.',409);
        vp3_chat_github_watch_browser_atomic_v1($pdo,$owner,static function()use($pdo,$scope,$watchId,$proof,$id,$epoch,$currentAuthority):void{
            vp3_chat_github_watch_current_v1($currentAuthority);$live=vp3_github_retry_authority_v1($pdo,$scope,$watchId);
            if($epoch<time()-120||$live['watch']['status']!=='active'||!hash_equals($proof['grant_stamp'],$live['grant']['stamp'])||!hash_equals($proof['watch_revision'],$live['watch']['revision'])
                ||vp3_github_watch_backoff_v1($pdo,(int)$scope['user']['id'],$live['grant']['stamp'])>time())throw new DomainException('The approval expired, watch changed or provider requests are paused.',409);
            $q=$pdo->prepare("UPDATE agent_github_retries_v1 SET dispatch_epoch=? WHERE id=? AND owner_user_id=? AND state='submitting' AND dispatch_epoch=0");$q->execute([time(),$id,$scope['user']['id']]);
            if($q->rowCount()!==1)throw new DomainException('This retry already reached its dispatch boundary.',409);
        },$currentAuthority);
        vp3_chat_github_watch_current_v1($currentAuthority);$dispatched=true;
        $response=$post($prefix.'/actions/runs/'.$runId.'/rerun-failed-jobs',$source['token'],4500);$status=(int)($response['status']??0);$headers=array_change_key_case($response['headers']??[],CASE_LOWER);
        $accepted=$status===201;$state=$accepted?'submitted':(in_array($status,[401,403,404,422,429],true)?'rejected':'uncertain');$reason=$accepted?'':($state==='rejected'?'provider_rejected':'response_unconfirmed');
        if($status===429||$status===403&&(isset($headers['retry-after'])||(string)($headers['x-ratelimit-remaining']??'')==='0'))
            vp3_github_retry_rate_v1($pdo,$a,new Vp3DevelopmentGitHubErrorV1('GitHub paused requests.',429,max(60,(int)($headers['retry-after']??0),(int)($headers['x-ratelimit-reset']??0)-time())));
    }catch(Throwable $error){$state=$dispatched?'uncertain':((int)$error->getCode()===409?'superseded':'blocked');$reason=$dispatched?'response_unconfirmed':((int)$error->getCode()===409?'source_changed':'verification_unavailable');vp3_github_retry_rate_v1($pdo,$a,$error);}
    // Recovery never invokes this writer again, even after a process interruption.
    // Reserve the same owner writer as the approval before reading the receipt.
    // Otherwise a concurrent approver can acquire the SQLite write lock between the read and the update.
    vp3_chat_github_watch_atomic_v1($pdo,$owner,static function()use($pdo,$owner,$id,$state,$reason,$accepted):void{
        $row=vp3_github_retry_row_v1($pdo,$owner,$id);
        if($row&&$row['state']==='submitting')vp3_github_retry_update_v1($pdo,$row,$state,$reason,0,$accepted);
        elseif($row&&$accepted&&(int)$row['accepted_epoch']===0)vp3_github_retry_update_v1($pdo,$row,$row['state'],$row['reason']==='initiator_unverified'?'':$row['reason'],0,true);
        $pdo->prepare('UPDATE agent_github_watches_v1 SET next_due_epoch=CASE WHEN retry_until>? THEN retry_until ELSE ? END WHERE id=? AND owner_user_id=? AND status=\'active\'')->execute([time(),time(),$row['watch_id'],$owner]);
    });
    vp3_chat_github_watch_current_v1($currentAuthority);return vp3_github_retry_public_v1($pdo,$scope,$id);
}
/** Run only after the ordinary watch verified a fresh source. No additional API reads. */
function vp3_github_retry_observe_v1(PDO $pdo,int $owner,string $watchId,array $record):void
{
    if(!vp3_github_retries_ready_v1($pdo))return;
    $q=$pdo->prepare("SELECT * FROM agent_github_retries_v1 WHERE owner_user_id=? AND watch_id=? AND state IN('submitting','submitted','uncertain','queued','running') ORDER BY created_epoch LIMIT 20");$q->execute([$owner,$watchId]);$rows=$q->fetchAll(PDO::FETCH_ASSOC);$q->closeCursor();
    foreach($rows as $row){
        $scope=['user'=>['id'=>$owner],'agent_id'=>(int)$row['agent_id'],'conversation_id'=>(int)$row['conversation_id']];
        try{$a=vp3_github_retry_authority_v1($pdo,$scope,$watchId,$row);}catch(DomainException|Vp3DevelopmentGitHubErrorV1){vp3_github_retry_update_v1($pdo,$row,'blocked','access_changed');continue;}
        $proof=json_decode(ai_decrypt_secret($row['proof_enc']),true,16,JSON_THROW_ON_ERROR);
        if(!hash_equals($row['watch_revision'],$a['watch']['revision'])||($record['head']??'')!==$proof['head_sha']||($record['base_sha']??'')!==$proof['base_sha']||!empty($record['merged'])||!empty($record['closed'])){vp3_github_retry_update_v1($pdo,$row,'superseded','source_changed');continue;}
        foreach($record['workflows']??[] as $run){
            if(($run['url']??'')!=='https://github.com/'.$proof['repository'].'/actions/runs/'.$proof['run_id']||(int)($run['attempt']??0)<=$proof['source_attempt']
                ||($run['workflow_id']??0)!==$proof['workflow_id']||($run['event']??'')!=='pull_request')continue;
            $state=in_array($run['conclusion']??'', ['cancelled','skipped','neutral'],true)?'cancelled':match($run['state']??''){'success'=>'passed','failure'=>'failed','running'=>'running',default=>'queued'};
            if($state!==$row['state']||(int)$run['attempt']!==(int)$row['observed_attempt'])vp3_github_retry_update_v1($pdo,$row,$state,$row['accepted_epoch']>0?'':'initiator_unverified',(int)$run['attempt']);
        }
    }
}
