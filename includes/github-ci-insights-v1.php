<?php
declare(strict_types=1);
require_once __DIR__.'/github-project-dashboard-v1.php';
require_once __DIR__.'/github-ci-insights-schema-v1.php';
require_once __DIR__.'/github-ci-metrics-v1.php';

function vp3_github_ci_row_v1(PDO $pdo,int $owner,string $watch):?array
{
    $q=$pdo->prepare('SELECT * FROM agent_github_ci_insights_v1 WHERE owner_user_id=? AND watch_id=?'.vp3_chat_github_watch_lock_v1($pdo));$q->execute([$owner,$watch]);$row=$q->fetch(PDO::FETCH_ASSOC);$q->closeCursor();return $row?:null;
}
function vp3_github_ci_source_v1(PDO $pdo,array $actor,string $id,bool $active=false):array
{
    $actor=vp3_github_dashboard_owner_v1($pdo,$actor);$row=vp3_github_watch_row_v1($pdo,(int)$actor['id'],$id);
    if(!$row)throw new DomainException('Choose one of your saved watches.',404);
    $grant=vp3_github_grant_v1($pdo,$actor);
    if(!vp3_github_watch_current_v1($row,$grant))throw new DomainException('GitHub repository access changed. Review your connection.',403);
    if($active&&$row['status']!=='active')throw new DomainException('Resume this watch before analyzing current CI.',409);
    $watch=vp3_github_watch_public_v1($pdo,$row,$grant,time());$record=$watch['record'];
    if(!is_array($record)||($record['repository']??null)!==$watch['repository']||($record['number']??null)!==$watch['number']||!preg_match('/\A[a-f0-9]{40}\z/D',$record['head']??'')||!preg_match('/\A[a-f0-9]{40}\z/D',$record['base_sha']??''))throw new DomainException('Wait for a verified source observation before analyzing CI.',409);
    return ['actor'=>$actor,'grant'=>$grant,'watch'=>$row,'record'=>$record,'stamp'=>vp3_github_dashboard_stamp_v1($grant),
        'source'=>hash('sha256',$row['revision'].'|'.$row['evidence_revision'].'|'.$record['head'].'|'.$record['base_sha'])];
}
function vp3_github_ci_equal_v1(array $old,array $current):void
{
    if(!hash_equals($old['stamp'],$current['stamp'])||!hash_equals($old['source'],$current['source']))throw new DomainException('Source or access changed during CI analysis. Refresh this watch.',409);
}
function vp3_github_ci_read_v1(PDO $pdo,array $actor,string $watch,?string $rate=null):array
{
    vp3_github_ci_cost_v1(0,$rate);$ctx=vp3_github_ci_source_v1($pdo,$actor,$watch);
    if(!vp3_github_ci_ready_v1($pdo))return ['available'=>false,'reason'=>'upgrade_required','report'=>null];
    $row=vp3_github_ci_row_v1($pdo,(int)$actor['id'],$watch);$report=null;
    if($row&&$row['reason']!=='access_changed'&&hash_equals($row['grant_stamp'],$ctx['stamp']))try{
        $saved=json_decode(ai_decrypt_secret($row['report_enc']),true,32,JSON_THROW_ON_ERROR);
        if(is_array($saved)&&($saved['version']??null)===1&&($saved['repository_id']??null)===(int)$ctx['watch']['repository_id']&&($saved['number']??null)===(int)$ctx['watch']['number']&&is_array($saved['attempts']??null)&&count($saved['attempts'])<=10){$metrics=vp3_github_ci_metrics_v1($saved['attempts']);$report=$saved;$report['metrics']=$metrics;}
    }catch(Throwable){}
    $current=vp3_github_ci_source_v1($pdo,$actor,$watch);vp3_github_ci_equal_v1($ctx,$current);
    $last=($row['reason']??'')==='collecting'?((int)$ctx['watch']['lease_until']>time()?'collecting':'interrupted'):($row['reason']??'');
    return ['available'=>true,'reason'=>$report?'saved':($last!==''?$last:'not_analyzed'),'report'=>$report,
        'same_source'=>$report&&$report['head']===$ctx['record']['head']&&$report['base_sha']===$ctx['record']['base_sha']&&$row['watch_revision']===$ctx['watch']['revision'],
        'can_analyze'=>$ctx['watch']['status']==='active'&&(int)($row['requested_epoch']??0)<=time()-300,
        'last_attempt_reason'=>$last,
        'cooldown_seconds'=>max(0,(int)($row['requested_epoch']??0)+300-time()),'analysis_blocked_reason'=>$ctx['watch']['status']!=='active'?'watch_inactive':'',
        'next_allowed_epoch'=>(int)($row['requested_epoch']??0)+300,'estimate'=>vp3_github_ci_cost_v1((int)($report['metrics']['measured_job_seconds']??0),$rate),
        'meaning'=>'Private, bounded CI observations. Does not certify acceptance, prove redundant tests, authorize retries or change workflows.'];
}
/** Explicit read-only provider analysis; one existing owner credential/watch lease fences overlapping collectors. */
function vp3_github_ci_analyze_v1(PDO $pdo,array $actor,string $watch,string $revision,string $head,string $base,?string $rate=null,?callable $http=null):array
{
    vp3_github_ci_cost_v1(0,$rate);
    if($pdo->inTransaction())throw new LogicException('Collect CI outside a database transaction.');
    if(!vp3_github_ci_ready_v1($pdo))throw new DomainException('Run Database Upgrade to save CI analysis.',503);
    $ctx=vp3_github_ci_source_v1($pdo,$actor,$watch,true);$owner=(int)$actor['id'];$now=time();$lease=bin2hex(random_bytes(16));
    if($revision!==$ctx['watch']['revision']||$head!==$ctx['record']['head']||$base!==$ctx['record']['base_sha'])throw new DomainException('The selected watch changed. Refresh its source first.',409);
    vp3_chat_github_watch_atomic_v1($pdo,$owner,static function()use($pdo,$actor,$watch,$ctx,$owner,$now,$lease):void{
        $fresh=vp3_github_ci_source_v1($pdo,$actor,$watch,true);vp3_github_ci_equal_v1($ctx,$fresh);$row=vp3_github_ci_row_v1($pdo,$owner,$watch);
        if((int)($row['requested_epoch']??0)>$now-300)throw new Vp3DevelopmentGitHubErrorV1('CI analysis is cooling down. Open the saved snapshot before refreshing again.',429,300-($now-(int)$row['requested_epoch']));
        $backoff=max((int)$fresh['watch']['retry_until'],vp3_github_watch_backoff_v1($pdo,$owner,$fresh['grant']['stamp']));if($backoff>$now)throw new Vp3DevelopmentGitHubErrorV1('GitHub reads are paused until the provider reset.',429,$backoff-$now);
        $q=$pdo->prepare("SELECT COUNT(*) FROM agent_github_watches_v1 WHERE owner_user_id=? AND status='active' AND lease_until>?");$q->execute([$owner,$now]);$busy=(int)$q->fetchColumn();$q->closeCursor();if($busy)throw new Vp3DevelopmentGitHubErrorV1('A GitHub source read is already running. Retry after it finishes.',429,15);
        $q=$pdo->prepare("UPDATE agent_github_watches_v1 SET lease_token=?,lease_until=? WHERE owner_user_id=? AND id=? AND revision=? AND lease_until<=?");$q->execute([$lease,$now+90,$owner,$watch,$fresh['watch']['revision'],$now]);if($q->rowCount()!==1)throw new DomainException('The watch changed before CI collection.',409);
        if($row)$pdo->prepare("UPDATE agent_github_ci_insights_v1 SET requested_epoch=?,reason='collecting' WHERE owner_user_id=? AND watch_id=?")->execute([$now,$owner,$watch]);
        else $pdo->prepare("INSERT INTO agent_github_ci_insights_v1(owner_user_id,watch_id,grant_stamp,watch_revision,report_enc,requested_epoch,reason) VALUES(?,?,?,?,'',?,'collecting')")->execute([$owner,$watch,$ctx['stamp'],$ctx['watch']['revision'],$now]);
    });
    try{
        $transport=$http??'vp3_dev_pr_http_v1';$started=microtime(true);$requests=0;
        $bounded=static function(string $path,string $token,int $timeout)use($pdo,$actor,$watch,$ctx,$transport,$started,$owner,$lease,&$requests):array{
            if(++$requests>26||microtime(true)-$started>=16)throw new Vp3DevelopmentGitHubErrorV1('CI analysis reached its read budget.',503,30);
            $live=vp3_github_ci_source_v1($pdo,$actor,$watch,true);vp3_github_ci_equal_v1($ctx,$live);
            if(!hash_equals($lease,$live['watch']['lease_token'])||(int)$live['watch']['lease_until']<=time())throw new DomainException('The CI source lease changed. Read the saved snapshot before retrying.',409);
            $until=vp3_github_watch_backoff_v1($pdo,$owner,$ctx['grant']['stamp']);if($until>time())throw new Vp3DevelopmentGitHubErrorV1('GitHub reads are paused until the provider reset.',429,$until-time());
            if(!preg_match('~\A/(?:repos/[A-Za-z0-9-]+/[A-Za-z0-9_.-]+(?:/(?:pulls/[0-9]+|actions/(?:workflows/[0-9]+/runs|runs(?:/[0-9]+(?:/attempts/[0-9]+(?:/jobs)?)?)?)))?)(?:\?[^\s]*)?\z~D',$path))throw new LogicException('CI metadata resource only.');
            return $transport($path,$token,min($timeout,max(150,(int)((16-(microtime(true)-$started))*1000))));
        };
        $access=vp3_github_repo_access_v1($pdo,$actor,(int)$ctx['watch']['repository_id'],false,$bounded);
        if(!hash_equals($ctx['grant']['stamp'],$access['stamp']))throw new DomainException('GitHub access changed during CI analysis.',409);
        $report=vp3_github_ci_collect_v1($ctx['record'],(int)$ctx['watch']['repository_id'],[$access['client'],'get'],time());
        $encoded=json_encode($report,JSON_THROW_ON_ERROR|JSON_UNESCAPED_SLASHES);if(strlen($encoded)>300000)throw new RuntimeException('The bounded CI snapshot exceeded its storage budget.');
        vp3_chat_github_watch_atomic_v1($pdo,$owner,static function()use($pdo,$actor,$watch,$ctx,$lease,$owner,$encoded):void{
            $fresh=vp3_github_ci_source_v1($pdo,$actor,$watch,true);vp3_github_ci_equal_v1($ctx,$fresh);
            if(!hash_equals($lease,$fresh['watch']['lease_token'])||(int)$fresh['watch']['lease_until']<=time())throw new DomainException('CI read lease expired. Refresh after the cooldown.',409);
            $pdo->prepare("UPDATE agent_github_ci_insights_v1 SET report_enc=?,grant_stamp=?,watch_revision=?,refreshed_epoch=?,reason='' WHERE owner_user_id=? AND watch_id=?")
                ->execute([ai_encrypt_secret($encoded),$ctx['stamp'],$ctx['watch']['revision'],time(),$owner,$watch]);
        });
    }catch(Throwable $error){
        vp3_chat_github_watch_atomic_v1($pdo,$owner,static function()use($pdo,$watch,$ctx,$owner,$error,$lease):void{
            $row=vp3_github_watch_row_v1($pdo,$owner,$watch);if(!$row||!hash_equals($lease,$row['lease_token']))return;
            $reason=match((int)$error->getCode()){429=>'rate_limited',401,403,404=>'access_changed',409=>'source_changed',default=>'evidence_unavailable'};
            $pdo->prepare('UPDATE agent_github_ci_insights_v1 SET reason=? WHERE owner_user_id=? AND watch_id=?')->execute([$reason,$owner,$watch]);
            if($error instanceof Vp3DevelopmentGitHubErrorV1&&$error->getCode()===429)vp3_github_watch_rate_pause_v1($pdo,$owner,$watch,$ctx['grant']['stamp'],time()+min(86400,max(60,$error->retryAfter)),time());
            if($error->getCode()===401)try{$current=vp3_github_grant_v1($pdo,$ctx['actor']);if(hash_equals($ctx['grant']['stamp'],$current['stamp']))vp3_github_withdraw_v1($pdo,$ctx['actor'],$current,(int)$ctx['watch']['repository_id'],true);}
            catch(Vp3DevelopmentGitHubErrorV1 $changed){if(!in_array($changed->getCode(),[401,403,409],true))throw $changed;}
        });throw $error;
    }finally{
        vp3_chat_github_watch_atomic_v1($pdo,$owner,static function()use($pdo,$owner,$watch,$lease):void{$pdo->prepare("UPDATE agent_github_watches_v1 SET lease_token='',lease_until=0 WHERE owner_user_id=? AND id=? AND lease_token=?")->execute([$owner,$watch,$lease]);});
    }
    return vp3_github_ci_read_v1($pdo,$actor,$watch,$rate);
}
