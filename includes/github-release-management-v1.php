<?php
declare(strict_types=1);
require_once __DIR__.'/github-project-dashboard-v1.php';
require_once __DIR__.'/github-release-schema-v1.php';
require_once __DIR__.'/github-release-proof-v1.php';
require_once __DIR__.'/github-release-download-v1.php';

function vp3_github_release_context_v1(PDO $pdo,array $actor,int $agent,int $chat,string $group,bool $background=false):array
{
    $actor=$background?vp3_github_user_v1($pdo,$actor):vp3_github_dashboard_owner_v1($pdo,$actor);$scope=vp3_private_owner_chat_scope_v1($pdo,$actor,$agent,$chat,$pdo->inTransaction());$row=vp3_chat_github_watch_group_row_v1($pdo,(int)$actor['id'],$group);
    if(!$row||(int)$row['agent_id']!==$agent||(int)$row['conversation_id']!==$chat)throw new DomainException('Choose an original private Chat watch group.',404);
    $q=$pdo->prepare("SELECT context_json FROM chat_messages WHERE id=? AND conversation_id=? AND user_id IS NULL AND role='assistant'");$q->execute([(int)$row['message_id'],$chat]);$marker=$q->fetchColumn();$q->closeCursor();
    if(!is_string($marker)||(json_decode($marker,true)['chat_github_watch_group_id']??null)!==$group)throw new DomainException('The original release watch card is no longer available.',403);
    $grant=vp3_github_grant_v1($pdo,$actor);if(empty($grant['policy']['agent_read'])||empty($grant['policy']['updates'])||empty($grant['policy']['code_read']))throw new DomainException('Release packages require your current GitHub updates, Agent reading and code-reading permission.',403);
    $members=[];$proof=[];$repository=null;$repositoryId=null;$first=null;
    foreach(vp3_chat_github_watch_members_v1($pdo,$group) as $member){
        if((int)$member['owner_user_id']!==(int)$actor['id'])throw new DomainException('Release membership changed.',403);
        $watch=vp3_github_watch_row_v1($pdo,(int)$actor['id'],$member['watch_id']);if(!$watch||!vp3_github_watch_current_v1($watch,$grant))throw new DomainException('Review repository access and resume the selected watches before release work.',403);
        $public=vp3_github_watch_public_v1($pdo,$watch,$grant,time());$record=$public['record'];
        if(!is_array($record)||($record['repository']??null)!==$public['repository']||($record['number']??null)!==$public['number'])throw new DomainException('Wait for verified source observations for all selected PRs.',409);
        $head=vp3_github_release_sha_v1($record['head']??null);$base=vp3_github_release_sha_v1($record['base_sha']??null);
        if($repositoryId!==null&&$repositoryId!==$public['repository_id'])throw new DomainException('One release review must select PRs from one repository.',422);
        $repository=$public['repository'];$repositoryId=$public['repository_id'];$first??=$watch;
        $members[]=['watch_id'=>$watch['id'],'number'=>$public['number'],'head'=>$head,'base'=>$base,'status'=>$watch['status']];$proof[]=[$watch['id'],$watch['revision'],$watch['status'],$watch['grant_stamp'],$public['repository_id'],$public['number'],$head,$base];
    }
    if(!$members||count($members)>10)throw new DomainException('Choose one to ten saved PRs for the release.',422);
    $groupStamp=vp3_github_dashboard_group_stamp_v1($pdo,(int)$actor['id'],$group);
    return ['actor'=>$actor,'scope'=>$scope,'group'=>$row,'grant'=>$grant,'repository'=>$repository,'repository_id'=>$repositoryId,'members'=>$members,'first_watch'=>$first,
        'grant_stamp'=>vp3_github_dashboard_stamp_v1($grant),'stamp'=>hash('sha256',json_encode([$groupStamp,$marker,$proof],JSON_THROW_ON_ERROR))];
}
function vp3_github_release_equal_v1(array $before,array $after):void
{
    if(!hash_equals($before['grant_stamp'],$after['grant_stamp'])||!hash_equals($before['stamp'],$after['stamp']))throw new DomainException('Release source, original Chat or repository authority changed. Review again.',409);
}
function vp3_github_release_row_v1(PDO $pdo,int $owner,string $id):?array
{
    if(!vp3_chat_github_watch_hex_v1($id))throw new DomainException('Choose a saved release.',422);
    $q=$pdo->prepare('SELECT * FROM agent_github_releases_v1 WHERE id=? AND owner_user_id=?'.vp3_chat_github_watch_lock_v1($pdo));$q->execute([$id,$owner]);$row=$q->fetch(PDO::FETCH_ASSOC);$q->closeCursor();return $row?:null;
}
function vp3_github_release_json_v1(string $encrypted):array
{
    if($encrypted==='')return [];$raw=ai_decrypt_secret($encrypted);if(!is_string($raw)||strlen($raw)>2097152)throw new DomainException('Saved release evidence is unavailable.',503);$data=json_decode($raw,true,64,JSON_THROW_ON_ERROR);if(!is_array($data)||array_is_list($data))throw new DomainException('Saved release evidence is unavailable.',503);return $data;
}
function vp3_github_release_encrypt_v1(array $data):string
{
    if(!$data)return '';$raw=json_encode($data,JSON_THROW_ON_ERROR|JSON_UNESCAPED_SLASHES);if(strlen($raw)>2097152)throw new DomainException('Release evidence exceeds its retention budget.',422);return ai_encrypt_secret($raw);
}
function vp3_github_release_directory_v1(int $owner,string $id,bool $create=false):string
{
    if($owner<1||!vp3_chat_github_watch_hex_v1($id))throw new LogicException('Invalid private release identity.');
    $root=defined('STONEFELLOW_ROOT')?STONEFELLOW_ROOT:dirname(__DIR__);$path=$root.'/private/github-releases-v1';
    foreach([$root.'/private',$path,$path.'/'.$owner,$path.'/'.$owner.'/'.$id] as $directory){if(is_link($directory))throw new DomainException('Private release storage is unavailable.',503);if($create&&!is_dir($directory)&&!mkdir($directory,0700,true)&&!is_dir($directory))throw new DomainException('Private release storage could not be created.',503);}
    if(is_link($path.'/.htaccess'))throw new DomainException('Private release protection changed.',503);
    if($create&&!is_file($path.'/.htaccess')){if(file_put_contents($path.'/.htaccess',"Require all denied\n",LOCK_EX)===false)throw new DomainException('Private release protection is unavailable.',503);}
    return $path.'/'.$owner.'/'.$id;
}
function vp3_github_release_file_v1(array $row,array $proof):string
{
    if(!preg_match('/\A[a-f0-9]{64}\z/D',$proof['package_sha256']??''))throw new DomainException('The retained release digest is invalid.',409);
    return vp3_github_release_directory_v1((int)$row['owner_user_id'],$row['id']).'/'.$proof['package_sha256'].'.zip';
}
function vp3_github_release_public_v1(PDO $pdo,array $context,array $row):array
{
    if((int)$row['agent_id']!==$context['scope']['agent_id']||(int)$row['conversation_id']!==$context['scope']['conversation_id']||$row['group_id']!==$context['group']['id'])throw new DomainException('This release belongs to another private Chat.',404);
    $out=['id'=>$row['id'],'revision'=>$row['revision'],'state'=>$row['state'],'reason'=>$row['reason'],'created_epoch'=>(int)$row['created_epoch'],'updated_epoch'=>(int)$row['updated_epoch'],'expires_epoch'=>(int)$row['expires_epoch'],'approved_epoch'=>(int)$row['approved_epoch'],
        'source_current'=>false,'proof'=>null,'package'=>null,'proposal'=>null,'review_revision'=>'','download_url'=>null,'deployment_executed'=>false];
    if(!hash_equals($row['grant_stamp'],$context['grant_stamp']))return array_replace($out,['state'=>'access_changed','reason'=>'renew_release_review']);
    $proof=vp3_github_release_json_v1($row['proof_enc']);$package=vp3_github_release_json_v1($row['package_enc']);$proposal=vp3_github_release_json_v1($row['proposal_enc']);
    if(!$proof)return $out;
    if(($proof['repository_id']??null)!==$context['repository_id']||($proof['repository']??null)!==$context['repository'])throw new DomainException('The release repository binding is invalid.',403);
    $out['source_current']=hash_equals($row['context_stamp'],$context['stamp']);
    $out['proof']=array_intersect_key($proof,array_flip(['repository','repository_id','branch','commit','tree_sha','prs','runs','checks','legacy_status_count','producer','artifact_id','package_sha256','artifact_bytes','observed_epoch','branch_rules_certified','merge_authorized','deployment_authorized']));
    $out['proof']['product']=$proof['policy']['product'];$out['proof']['artifact_kind']=$proof['policy']['artifact_kind'];$out['proof']['requires_database_upgrade']=$proof['policy']['requires_database_upgrade'];$out['proof']['upgrade_notes']=$proof['policy']['upgrade_notes'];$out['proof']['database_rollback_verified']=$proof['policy']['database_rollback_verified'];
    $out['package']=$package?:null;$out['proposal']=$proposal?:null;
    if(in_array($row['state'],['reviewing','preparing'],true)&&(int)$row['lease_until']<=time()){$out['state']='interrupted';$out['reason']='recover_saved_receipt';}
    if((int)$row['expires_epoch']<=time()){$out['state']='expired';$out['reason']='retained_package_expired';return $out;}
    if($row['state']==='prepared'&&$out['source_current'])$out['review_revision']=hash('sha256',$row['id'].'|'.$row['revision'].'|'.vp3_github_release_fingerprint_v1($proof).'|'.json_encode($package,JSON_THROW_ON_ERROR));
    if($row['state']==='approved'&&$package)$out['download_url']=url('/github-release-download-v1.php?id='.$row['id']);
    vp3_github_release_equal_v1($context,vp3_github_release_context_v1($pdo,$context['actor'],$context['scope']['agent_id'],$context['scope']['conversation_id'],$context['group']['id']));return $out;
}
function vp3_github_release_history_v1(PDO $pdo,array $actor,int $agent,int $chat,string $group):array
{
    $ctx=vp3_github_release_context_v1($pdo,$actor,$agent,$chat,$group);
    if(!vp3_github_releases_ready_v1($pdo))return ['available'=>false,'reason'=>'upgrade_required','releases'=>[]];
    $q=$pdo->prepare('SELECT * FROM agent_github_releases_v1 WHERE owner_user_id=? AND agent_id=? AND conversation_id=? AND group_id=? ORDER BY created_epoch DESC,id DESC LIMIT 20');$q->execute([(int)$actor['id'],$agent,$chat,$group]);$rows=$q->fetchAll(PDO::FETCH_ASSOC);$q->closeCursor();$items=[];foreach($rows as $row)$items[]=vp3_github_release_public_v1($pdo,$ctx,$row);
    vp3_github_release_equal_v1($ctx,vp3_github_release_context_v1($pdo,$actor,$agent,$chat,$group));return ['available'=>true,'reason'=>'ready','releases'=>$items,'limit'=>20,'context_revision'=>hash('sha256',$ctx['grant_stamp'].'|'.$ctx['stamp'])];
}
function vp3_github_release_acquire_v1(PDO $pdo,array $ctx,array $row,string $operation):array
{
    $owner=(int)$ctx['actor']['id'];$now=time();$lease=bin2hex(random_bytes(16));
    return vp3_chat_github_watch_atomic_v1($pdo,$owner,static function()use($pdo,$ctx,$row,$owner,$now,$lease,$operation):array{
        $live=vp3_github_release_context_v1($pdo,$ctx['actor'],$ctx['scope']['agent_id'],$ctx['scope']['conversation_id'],$ctx['group']['id']);vp3_github_release_equal_v1($ctx,$live);
        foreach($live['members'] as $member)if($member['status']!=='active')throw new DomainException('Resume the selected watches before release preparation or approval.',409);
        $saved=vp3_github_release_row_v1($pdo,$owner,$row['id']);if(!$saved||$saved['revision']!==$row['revision']||(int)$saved['lease_until']>$now)throw new DomainException('This release changed or another operation is still running.',409);
        $until=vp3_github_watch_backoff_v1($pdo,$owner,$ctx['grant']['stamp']);if($until>$now)throw new Vp3DevelopmentGitHubErrorV1('GitHub reads are paused until the provider reset.',429,$until-$now);
        $q=$pdo->prepare("SELECT COUNT(*) FROM agent_github_watches_v1 WHERE owner_user_id=? AND status='active' AND lease_until>?");$q->execute([$owner,$now]);$busy=(int)$q->fetchColumn();$q->closeCursor();if($busy)throw new Vp3DevelopmentGitHubErrorV1('A GitHub credential read is already running.',429,15);
        $watch=$live['first_watch'];$w=$pdo->prepare('UPDATE agent_github_watches_v1 SET lease_token=?,lease_until=? WHERE owner_user_id=? AND id=? AND revision=? AND lease_until<=?');$w->execute([$lease,$now+120,$owner,$watch['id'],$watch['revision'],$now]);if($w->rowCount()!==1)throw new DomainException('The credential watch changed before release verification.',409);
        $pdo->prepare('UPDATE agent_github_releases_v1 SET state=?,lease_token=?,lease_until=?,updated_epoch=? WHERE id=? AND owner_user_id=?')->execute([$operation,$lease,$now+120,$now,$row['id'],$owner]);
        return ['token'=>$lease,'watch_id'=>$watch['id'],'until'=>$now+120];
    });
}
function vp3_github_release_live_v1(PDO $pdo,array $ctx,array $lease):array
{
    $live=vp3_github_release_context_v1($pdo,$ctx['actor'],$ctx['scope']['agent_id'],$ctx['scope']['conversation_id'],$ctx['group']['id']);vp3_github_release_equal_v1($ctx,$live);
    $watch=vp3_github_watch_row_v1($pdo,(int)$ctx['actor']['id'],$lease['watch_id']);if(!$watch||!hash_equals($lease['token'],$watch['lease_token'])||(int)$watch['lease_until']<=time())throw new DomainException('The release credential lease changed or expired.',409);
    return $live;
}
function vp3_github_release_finish_v1(PDO $pdo,int $owner,string $id,array $lease):void
{
    vp3_chat_github_watch_atomic_v1($pdo,$owner,static function()use($pdo,$owner,$id,$lease):void{
        $pdo->prepare("UPDATE agent_github_watches_v1 SET lease_token='',lease_until=0 WHERE owner_user_id=? AND id=? AND lease_token=?")->execute([$owner,$lease['watch_id'],$lease['token']]);
        $pdo->prepare("UPDATE agent_github_releases_v1 SET lease_token='',lease_until=0 WHERE owner_user_id=? AND id=? AND lease_token=?")->execute([$owner,$id,$lease['token']]);
    });
}
function vp3_github_release_reader_v1(PDO $pdo,array $ctx,array $lease,?callable $http):array
{
    $transport=$http??'vp3_dev_pr_http_v1';$reads=0;
    $bounded=static function(string $path,string $token,int $timeout)use($pdo,$ctx,$lease,$transport,&$reads):array{
        if(++$reads>82)throw new DomainException('Release verification reached its bounded read budget.',409);vp3_github_release_live_v1($pdo,$ctx,$lease);
        $until=vp3_github_watch_backoff_v1($pdo,(int)$ctx['actor']['id'],$ctx['grant']['stamp']);if($until>time())throw new Vp3DevelopmentGitHubErrorV1('GitHub reads are rate limited.',429,$until-time());
        return $transport($path,$token,$timeout);
    };
    return vp3_github_repo_access_v1($pdo,$ctx['actor'],$ctx['repository_id'],true,$bounded);
}
function vp3_github_release_failure_v1(PDO $pdo,array $ctx,string $id,array $lease,Throwable $error):void
{
    vp3_chat_github_watch_atomic_v1($pdo,(int)$ctx['actor']['id'],static function()use($pdo,$ctx,$id,$lease,$error):void{
        $q=$pdo->prepare('SELECT lease_token FROM agent_github_releases_v1 WHERE id=? AND owner_user_id=?');$q->execute([$id,(int)$ctx['actor']['id']]);$token=$q->fetchColumn();$q->closeCursor();if($token!==$lease['token'])return;
        $reason=match((int)$error->getCode()){401,403,404=>'access_changed',429=>'rate_limited',409=>'source_or_receipt_changed',default=>'evidence_unavailable'};
        $pdo->prepare("UPDATE agent_github_releases_v1 SET state='needs_attention',reason=?,revision=?,updated_epoch=? WHERE id=? AND owner_user_id=? AND lease_token=?")
            ->execute([$reason,bin2hex(random_bytes(16)),time(),$id,(int)$ctx['actor']['id'],$lease['token']]);
        if($error instanceof Vp3DevelopmentGitHubErrorV1&&$error->getCode()===429)vp3_github_watch_rate_pause_v1($pdo,(int)$ctx['actor']['id'],$lease['watch_id'],$ctx['grant']['stamp'],time()+min(86400,max(60,$error->retryAfter)),time());
    });
}

function vp3_github_release_selected_v1(PDO $pdo,array $ctx,string $id,string $revision):array
{
    $row=vp3_github_release_row_v1($pdo,(int)$ctx['actor']['id'],$id);if(!$row)throw new DomainException('Choose your own saved release.',404);
    vp3_github_release_public_v1($pdo,$ctx,$row);
    if(!hash_equals($row['grant_stamp'],$ctx['grant_stamp'])||!hash_equals($row['context_stamp'],$ctx['stamp']))throw new DomainException('Source or access changed. Start a new release review.',409);
    if($row['revision']!==$revision||(int)$row['expires_epoch']<=time())throw new DomainException('This release changed or expired. Read its saved receipt.',409);return $row;
}
/** Explicit read-only review. Retrying the same request reads its receipt, never dispatches a second reader/writer. */
function vp3_github_release_review_v1(PDO $pdo,array $actor,int $agent,int $chat,string $group,string $request,string $expected,?callable $http=null):array
{
    if($pdo->inTransaction())throw new LogicException('Review releases outside a transaction.');if(!vp3_github_releases_ready_v1($pdo))throw new DomainException('Run Database Upgrade to save release reviews.',503);
    if(!vp3_chat_github_watch_hex_v1($request)||!vp3_chat_github_watch_hex_v1($expected,64))throw new DomainException('Refresh the original release group.',422);
    $ctx=vp3_github_release_context_v1($pdo,$actor,$agent,$chat,$group);$owner=(int)$actor['id'];
    $row=vp3_chat_github_watch_atomic_v1($pdo,$owner,static function()use($pdo,$ctx,$owner,$request,$expected):array{
        $live=vp3_github_release_context_v1($pdo,$ctx['actor'],$ctx['scope']['agent_id'],$ctx['scope']['conversation_id'],$ctx['group']['id']);vp3_github_release_equal_v1($ctx,$live);
        $q=$pdo->prepare('SELECT * FROM agent_github_releases_v1 WHERE owner_user_id=? AND request_id=?');$q->execute([$owner,$request]);$old=$q->fetch(PDO::FETCH_ASSOC);$q->closeCursor();
        if($old){vp3_github_release_public_v1($pdo,$ctx,$old);return $old+['_existing'=>true];}
        if(!hash_equals(hash('sha256',$ctx['grant_stamp'].'|'.$ctx['stamp']),$expected))throw new DomainException('The selected source group changed. Read it again.',409);
        $q=$pdo->prepare('SELECT COUNT(*) FROM agent_github_releases_v1 WHERE owner_user_id=? AND expires_epoch>?');$q->execute([$owner,time()]);$count=(int)$q->fetchColumn();$q->closeCursor();if($count>=20)throw new DomainException('Keep at most twenty retained release reviews. Cancel an old review first.',409);
        $id=bin2hex(random_bytes(16));$revision=bin2hex(random_bytes(16));$now=time();$pdo->prepare("INSERT INTO agent_github_releases_v1(id,owner_user_id,agent_id,conversation_id,group_id,request_id,repository_id,grant_stamp,context_stamp,state,revision,proof_enc,package_enc,proposal_enc,created_epoch,updated_epoch,expires_epoch) VALUES(?,?,?,?,?,?,?,?,?,'queued',?,'','','',?,?,?)")
            ->execute([$id,$owner,$ctx['scope']['agent_id'],$ctx['scope']['conversation_id'],$ctx['group']['id'],$request,$ctx['repository_id'],$ctx['grant_stamp'],$ctx['stamp'],$revision,$now,$now,$now+7*86400]);return vp3_github_release_row_v1($pdo,$owner,$id);
    });
    if(!empty($row['_existing']))return vp3_github_release_public_v1($pdo,$ctx,$row);
    $lease=vp3_github_release_acquire_v1($pdo,$ctx,$row,'reviewing');
    try{
        $access=vp3_github_release_reader_v1($pdo,$ctx,$lease,$http);$proof=vp3_github_release_inspect_v1($ctx,[$access['client'],'get']);
        vp3_chat_github_watch_atomic_v1($pdo,$owner,static function()use($pdo,$ctx,$lease,$proof,$row,$owner):void{
            vp3_github_release_live_v1($pdo,$ctx,$lease);$pdo->prepare("UPDATE agent_github_releases_v1 SET state='reviewed',reason='',proof_enc=?,revision=?,updated_epoch=? WHERE id=? AND owner_user_id=? AND lease_token=?")
                ->execute([vp3_github_release_encrypt_v1($proof),bin2hex(random_bytes(16)),time(),$row['id'],$owner,$lease['token']]);
        });
    }catch(Throwable $e){vp3_github_release_failure_v1($pdo,$ctx,$row['id'],$lease,$e);throw $e;}finally{vp3_github_release_finish_v1($pdo,$owner,$row['id'],$lease);}
    return vp3_github_release_public_v1($pdo,$ctx,vp3_github_release_row_v1($pdo,$owner,$row['id']));
}
function vp3_github_release_proof_current_v1(PDO $pdo,array $ctx,array $lease,array $proof,?callable $http):array
{
    $access=vp3_github_release_reader_v1($pdo,$ctx,$lease,$http);$fresh=vp3_github_release_inspect_v1($ctx,[$access['client'],'get']);
    if(!hash_equals(vp3_github_release_fingerprint_v1($proof),vp3_github_release_fingerprint_v1($fresh)))throw new DomainException('The merged source, checks, producer or artifact changed. Start a new review.',409);return $access;
}
/** Recover uses only the retained digest path. No archive is dispatched or uploaded by this service. */
function vp3_github_release_prepare_v1(PDO $pdo,array $actor,int $agent,int $chat,string $group,string $id,string $revision,?callable $http=null,?callable $download=null):array
{
    if($pdo->inTransaction())throw new LogicException('Prepare releases outside a transaction.');$ctx=vp3_github_release_context_v1($pdo,$actor,$agent,$chat,$group);$row=vp3_github_release_selected_v1($pdo,$ctx,$id,$revision);
    if(in_array($row['state'],['prepared','approved'],true))return vp3_github_release_public_v1($pdo,$ctx,$row);
    $proof=vp3_github_release_json_v1($row['proof_enc']);if(!$proof||!in_array($row['state'],['reviewed','preparing','needs_attention'],true))throw new DomainException('Complete a source review before preparing the package.',409);
    $lease=vp3_github_release_acquire_v1($pdo,$ctx,$row,'preparing');$temp=null;$owner=(int)$actor['id'];
    try{
        $access=vp3_github_release_proof_current_v1($pdo,$ctx,$lease,$proof,$http);$directory=vp3_github_release_directory_v1($owner,$id,true);$final=vp3_github_release_file_v1($row,$proof);
        $orphans=0;foreach(new DirectoryIterator($directory) as $entry){if(preg_match('/\Apending-[a-f0-9]{32}\.zip\z/D',$entry->getFilename())&&$entry->isFile()&&!$entry->isLink()){if(++$orphans>20)throw new DomainException('Private package recovery needs storage maintenance.',503);if(!unlink($entry->getPathname()))throw new DomainException('An interrupted package could not be cleaned up.',503);}}
        if(!is_file($final)){
            $temp=$directory.'/pending-'.$lease['token'].'.zip';$transport=$download??'vp3_github_release_download_http_v1';
            $transport($proof,$access['token'],$temp,static function()use($pdo,$ctx,$lease):void{vp3_github_release_live_v1($pdo,$ctx,$lease);});
        }else if(is_link($final))throw new DomainException('Private package storage changed.',503);
        $package=vp3_github_release_verify_zip_v1($temp??$final,$proof,$proof['policy'],$proof['source_files']);
        vp3_github_release_proof_current_v1($pdo,$ctx,$lease,$proof,$http);
        vp3_chat_github_watch_atomic_v1($pdo,$owner,static function()use($pdo,$ctx,$lease,$row,$owner,$package,$temp,$final):void{
            vp3_github_release_live_v1($pdo,$ctx,$lease);$live=vp3_github_release_row_v1($pdo,$owner,$row['id']);if(!$live||$live['lease_token']!==$lease['token'])throw new DomainException('The package receipt changed.',409);
            if($temp!==null){if(!rename($temp,$final))throw new DomainException('The verified package could not be retained.',503);@chmod($final,0600);}
            $pdo->prepare("UPDATE agent_github_releases_v1 SET state='prepared',reason='',package_enc=?,revision=?,updated_epoch=? WHERE id=? AND owner_user_id=? AND lease_token=?")
                ->execute([vp3_github_release_encrypt_v1($package+['verified_epoch'=>time(),'installation'=>['state'=>'not_observed']]),bin2hex(random_bytes(16)),time(),$row['id'],$owner,$lease['token']]);
        });
    }catch(Throwable $e){vp3_github_release_failure_v1($pdo,$ctx,$id,$lease,$e);throw $e;}finally{if($temp!==null&&is_file($temp))@unlink($temp);vp3_github_release_finish_v1($pdo,$owner,$id,$lease);}
    return vp3_github_release_public_v1($pdo,$ctx,vp3_github_release_row_v1($pdo,$owner,$id));
}
function vp3_github_release_approve_v1(PDO $pdo,array $actor,int $agent,int $chat,string $group,string $id,string $revision,string $review,?callable $http=null):array
{
    $ctx=vp3_github_release_context_v1($pdo,$actor,$agent,$chat,$group);$row=vp3_github_release_selected_v1($pdo,$ctx,$id,$revision);$public=vp3_github_release_public_v1($pdo,$ctx,$row);
    if($row['state']==='approved')return $public;
    if($row['state']!=='prepared'||$review===''||!hash_equals($public['review_revision'],$review))throw new DomainException('Review the exact prepared package before approval.',409);
    $proof=vp3_github_release_json_v1($row['proof_enc']);$lease=vp3_github_release_acquire_v1($pdo,$ctx,$row,'preparing');$owner=(int)$actor['id'];
    try{
        vp3_github_release_proof_current_v1($pdo,$ctx,$lease,$proof,$http);$path=vp3_github_release_file_v1($row,$proof);
        if(!is_file($path)||is_link($path)||!hash_equals($proof['package_sha256'],hash_file('sha256',$path)))throw new DomainException('The retained package changed. Prepare it again.',409);
        vp3_chat_github_watch_atomic_v1($pdo,$owner,static function()use($pdo,$ctx,$lease,$id,$owner):void{vp3_github_release_live_v1($pdo,$ctx,$lease);$pdo->prepare("UPDATE agent_github_releases_v1 SET state='approved',reason='',approved_epoch=?,updated_epoch=? WHERE id=? AND owner_user_id=? AND lease_token=?")->execute([time(),time(),$id,$owner,$lease['token']]);});
    }catch(Throwable $e){vp3_github_release_failure_v1($pdo,$ctx,$id,$lease,$e);throw $e;}finally{vp3_github_release_finish_v1($pdo,$owner,$id,$lease);}
    return vp3_github_release_public_v1($pdo,$ctx,vp3_github_release_row_v1($pdo,$owner,$id));
}
/** Proposals authorize only a reviewed handoff. Hosting/updater authority and migration/rollback gates remain native. */
function vp3_github_release_proposal_v1(PDO $pdo,array $actor,int $agent,int $chat,string $group,string $id,string $revision,string $kind,?string $approval=null):array
{
    if(!in_array($kind,['deploy','rollback'],true))throw new DomainException('Choose deploy or rollback review.',422);$ctx=vp3_github_release_context_v1($pdo,$actor,$agent,$chat,$group);$owner=(int)$actor['id'];
    vp3_chat_github_watch_atomic_v1($pdo,$owner,static function()use($pdo,$ctx,$id,$revision,$kind,$approval,$owner):void{
        vp3_github_release_equal_v1($ctx,vp3_github_release_context_v1($pdo,$ctx['actor'],$ctx['scope']['agent_id'],$ctx['scope']['conversation_id'],$ctx['group']['id']));$row=vp3_github_release_selected_v1($pdo,$ctx,$id,$revision);
        if($row['state']!=='approved'||(int)$row['lease_until']>time())throw new DomainException('Approve the retained package before proposing a handoff.',409);
        $proof=vp3_github_release_json_v1($row['proof_enc']);$package=vp3_github_release_json_v1($row['package_enc']);$proposal=vp3_github_release_json_v1($row['proposal_enc']);$path=vp3_github_release_file_v1($row,$proof);
        if(!is_file($path)||is_link($path)||!hash_equals($proof['package_sha256'],hash_file('sha256',$path)))throw new DomainException('The retained package is unavailable.',409);
        if($approval!==null){if(($proposal['kind']??null)!==$kind||!hash_equals($proposal['review_revision']??'',$approval)||($proposal['package_sha256']??null)!==$proof['package_sha256'])throw new DomainException('The exact handoff proposal changed.',409);$proposal['state']='handoff_approved';$proposal['approved_epoch']=time();}
        else{$previous=$proposal['history']??[];if($proposal){unset($proposal['history']);$previous[]=$proposal;}$proposal=['kind'=>$kind,'state'=>'proposed','review_revision'=>bin2hex(random_bytes(32)),'commit'=>$proof['commit'],'package_sha256'=>$proof['package_sha256'],'product'=>$package['product'],'artifact_kind'=>$package['artifact_kind'],'created_epoch'=>time(),'approved_epoch'=>0,'native_authority_required'=>true,'database_upgrade_required'=>$package['requires_database_upgrade'],'database_rollback_verified'=>$package['database_rollback_verified'],'deployment_executed'=>false,'history'=>array_slice($previous,-10)];}
        $pdo->prepare('UPDATE agent_github_releases_v1 SET proposal_enc=?,revision=?,updated_epoch=? WHERE id=? AND owner_user_id=?')->execute([vp3_github_release_encrypt_v1($proposal),bin2hex(random_bytes(16)),time(),$id,$owner]);
    });return vp3_github_release_public_v1($pdo,$ctx,vp3_github_release_row_v1($pdo,$owner,$id));
}
function vp3_github_release_cancel_v1(PDO $pdo,array $actor,int $agent,int $chat,string $group,string $id,string $revision):array
{
    $ctx=vp3_github_release_context_v1($pdo,$actor,$agent,$chat,$group);$owner=(int)$actor['id'];
    vp3_chat_github_watch_atomic_v1($pdo,$owner,static function()use($pdo,$ctx,$owner,$id,$revision):void{vp3_github_release_equal_v1($ctx,vp3_github_release_context_v1($pdo,$ctx['actor'],$ctx['scope']['agent_id'],$ctx['scope']['conversation_id'],$ctx['group']['id']));$row=vp3_github_release_selected_v1($pdo,$ctx,$id,$revision);
        $pdo->prepare("UPDATE agent_github_releases_v1 SET state='cancelled',reason='owner_cancelled',revision=?,lease_token='',lease_until=0,expires_epoch=?,updated_epoch=? WHERE id=? AND owner_user_id=?")->execute([bin2hex(random_bytes(16)),time(),time(),$id,$owner]);
        if($row['lease_token']!=='')$pdo->prepare("UPDATE agent_github_watches_v1 SET lease_token='',lease_until=0 WHERE owner_user_id=? AND lease_token=?")->execute([$owner,$row['lease_token']]);
    });return vp3_github_release_public_v1($pdo,$ctx,vp3_github_release_row_v1($pdo,$owner,$id));
}
/** Download is an owner-scoped historical release; it grants no live deployment or current-head certificate. */
function vp3_github_release_download_v1(PDO $pdo,array $actor,string $id):array
{
    $actor=vp3_github_dashboard_owner_v1($pdo,$actor);if(!vp3_github_releases_ready_v1($pdo))throw new DomainException('Release storage is unavailable.',503);$row=vp3_github_release_row_v1($pdo,(int)$actor['id'],$id);if(!$row)throw new DomainException('Choose your own retained release.',404);
    $ctx=vp3_github_release_context_v1($pdo,$actor,(int)$row['agent_id'],(int)$row['conversation_id'],$row['group_id']);$public=vp3_github_release_public_v1($pdo,$ctx,$row);
    if($row['state']!=='approved'||!$public['download_url']||(int)$row['expires_epoch']<=time()||!hash_equals($row['grant_stamp'],$ctx['grant_stamp']))throw new DomainException('This release has not been approved or its access expired.',403);
    $proof=vp3_github_release_json_v1($row['proof_enc']);$path=vp3_github_release_file_v1($row,$proof);if(!is_file($path)||is_link($path)||!hash_equals($proof['package_sha256'],hash_file('sha256',$path)))throw new DomainException('The verified package is unavailable.',409);
    vp3_github_release_equal_v1($ctx,vp3_github_release_context_v1($pdo,$actor,(int)$row['agent_id'],(int)$row['conversation_id'],$row['group_id']));
    $kind=$proof['policy']['product']==='cloud'?'Cloud-Full-Deploy':($proof['policy']['artifact_kind']==='installer_zip'?'HomeServer-Installer':'HomeServer-Portable');
    $guard=static function()use($pdo,$actor,$ctx,$id):void{
        $current=vp3_github_release_row_v1($pdo,(int)$actor['id'],$id);if(!$current||$current['state']!=='approved'||(int)$current['expires_epoch']<=time())throw new DomainException('The retained package is no longer approved.',403);
        $live=vp3_github_release_context_v1($pdo,$actor,(int)$current['agent_id'],(int)$current['conversation_id'],$current['group_id']);vp3_github_release_equal_v1($ctx,$live);if(!hash_equals($current['grant_stamp'],$live['grant_stamp']))throw new DomainException('Release access changed.',403);
    };
    return ['path'=>$path,'filename'=>'VP3-'.$kind.'-'.substr($proof['commit'],0,12).'.zip','sha256'=>$proof['package_sha256'],'bytes'=>filesize($path),'guard'=>$guard];
}

function vp3_github_release_observe_v1(PDO $pdo,array $actor,int $agent,int $chat,string $group,string $id,string $revision,bool $verify):array
{
    require_once __DIR__.'/github-release-installation-v1.php';$ctx=vp3_github_release_context_v1($pdo,$actor,$agent,$chat,$group);$row=vp3_github_release_selected_v1($pdo,$ctx,$id,$revision);$owner=(int)$actor['id'];
    if($row['state']!=='approved'||(int)$row['lease_until']>time())throw new DomainException('Approve the exact package before recording installation evidence.',409);
    $proof=vp3_github_release_json_v1($row['proof_enc']);$package=vp3_github_release_json_v1($row['package_enc']);
    if($verify){vp3_dev_pr_authorize_v1($pdo,$actor);$q=$pdo->prepare('SELECT setting_value FROM settings WHERE setting_key=?');$q->execute(['github_release_upgrade_v1']);$raw=$q->fetchColumn();$q->closeCursor();$receipt=is_string($raw)?json_decode($raw,true):null;
        $path=vp3_github_release_file_v1($row,$proof);if(!is_file($path)||is_link($path)||!hash_equals($proof['package_sha256'],hash_file('sha256',$path)))throw new DomainException('The retained exact package is unavailable.',409);
        $observation=vp3_github_release_installation_v1(defined('STONEFELLOW_ROOT')?STONEFELLOW_ROOT:dirname(__DIR__),$proof,$package,$path,is_array($receipt)?$receipt:null);
    }else $observation=['state'=>'owner_reported','reported_epoch'=>time(),'expected_commit'=>$proof['commit'],'source_matches'=>false,'database_upgrade_verified'=>false,'health_verified'=>false];
    vp3_chat_github_watch_atomic_v1($pdo,$owner,static function()use($pdo,$ctx,$id,$revision,$package,$observation,$owner,$verify):void{
        vp3_github_release_equal_v1($ctx,vp3_github_release_context_v1($pdo,$ctx['actor'],$ctx['scope']['agent_id'],$ctx['scope']['conversation_id'],$ctx['group']['id']));if($verify)vp3_dev_pr_authorize_v1($pdo,$ctx['actor']);vp3_github_release_selected_v1($pdo,$ctx,$id,$revision);
        $history=$package['observations']??[];$history[]=$observation;$package['observations']=array_slice($history,-10);$package['installation']=$observation;
        $pdo->prepare('UPDATE agent_github_releases_v1 SET package_enc=?,revision=?,updated_epoch=? WHERE id=? AND owner_user_id=?')->execute([vp3_github_release_encrypt_v1($package),bin2hex(random_bytes(16)),time(),$id,$owner]);
    });return vp3_github_release_public_v1($pdo,$ctx,vp3_github_release_row_v1($pdo,$owner,$id));
}
/** Existing worker maintenance may remove only bounded expired fixed-path payloads; no GitHub requests. */
function vp3_github_release_cleanup_v1(PDO $pdo,int $now):int
{
    if(!vp3_github_releases_ready_v1($pdo))return 0;$q=$pdo->prepare('SELECT id,owner_user_id,lease_until FROM agent_github_releases_v1 WHERE expires_epoch<=? ORDER BY expires_epoch LIMIT 10');$q->execute([$now-86400]);$rows=$q->fetchAll(PDO::FETCH_ASSOC);$q->closeCursor();$removed=0;
    foreach($rows as $row){if((int)$row['lease_until']>$now)continue;$directory=vp3_github_release_directory_v1((int)$row['owner_user_id'],$row['id']);if(is_dir($directory))foreach(new DirectoryIterator($directory) as $entry){if($entry->isDot())continue;if(preg_match('/\A(?:[a-f0-9]{64}|pending-[a-f0-9]{32})\.zip\z/D',$entry->getFilename())&&$entry->isFile()&&!$entry->isLink())@unlink($entry->getPathname());}
        if(is_dir($directory))@rmdir($directory);$pdo->prepare('DELETE FROM agent_github_releases_v1 WHERE id=? AND owner_user_id=? AND expires_epoch<=? AND lease_until<=?')->execute([$row['id'],(int)$row['owner_user_id'],$now-86400,$now]);$removed++;
    }return $removed;
}
