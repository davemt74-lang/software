<?php
declare(strict_types=1);
require_once __DIR__.'/github-release-management-v1.php';require_once __DIR__.'/homeserver-linked-release-v1.php';
function vp3_github_linked_native_v1(PDO $pdo,int $id):array
{
    $q=$pdo->prepare('SELECT * FROM homeserver_releases WHERE id=?'.vp3_chat_github_watch_lock_v1($pdo));$q->execute([$id]);$r=$q->fetch(PDO::FETCH_ASSOC);$q->closeCursor();if(!$r||empty($r['is_published']))throw new DomainException('Choose a published native HomeServer release.',409);
    $e=vp3_homeserver_linked_public_v1($pdo,$r);if(!$e)throw new DomainException('The native release needs source-bound binary evidence from its existing publisher.',409);
    return ['release_id'=>$id,'version'=>vp3_dev_pr_text_v1($r['version'],64),'channel'=>vp3_dev_pr_text_v1($r['channel'],20),'evidence'=>$e,'sha256'=>$r['portable_sha256']];
}
function vp3_github_linked_sources_v1(PDO $pdo,array $actor,int $agent,int $chat,string $group,string $cloudId,int $homeId,bool $background=false):array
{
    $ctx=vp3_github_release_context_v1($pdo,$actor,$agent,$chat,$group,$background);$row=vp3_github_release_row_v1($pdo,(int)$actor['id'],$cloudId);
    if(!$row||(int)$row['agent_id']!==$agent||(int)$row['conversation_id']!==$chat||$row['group_id']!==$group)throw new DomainException('Choose an approved Cloud release from this original private Chat group.',404);
    if($row['state']!=='approved'||(int)$row['expires_epoch']<=time()||!hash_equals($ctx['grant_stamp'],$row['grant_stamp']))throw new DomainException('This Cloud package approval expired or its access changed.',403);
    $proof=vp3_github_release_json_v1($row['proof_enc']);$package=vp3_github_release_json_v1($row['package_enc']);
    if(($package['product']??null)!=='cloud'||($package['artifact_kind']??null)!=='full_source_zip'||empty($package['complete_source_verified'])||($proof['repository']??null)!==$ctx['repository']||($proof['package_sha256']??null)!==($package['package_sha256']??null))throw new DomainException('An exact approved complete Cloud package is required.',409);
    $home=vp3_github_linked_native_v1($pdo,$homeId);
    return ['background'=>$background,'ctx'=>$ctx,'row'=>$row,'proof'=>$proof,'package'=>$package,'home'=>$home,'stamp'=>hash('sha256',json_encode([$ctx['grant_stamp'],$ctx['stamp'],$row['state'],$row['expires_epoch'],$package['package_sha256'],$home],JSON_THROW_ON_ERROR))];
}
function vp3_github_linked_cloud_target_v1(array $source):array
{
    $path=vp3_github_release_file_v1($source['row'],$source['proof']);if(!is_file($path)||is_link($path)||!hash_equals($source['proof']['package_sha256'],hash_file('sha256',$path)))throw new DomainException('The retained approved Cloud archive changed.',409);
    $zip=new ZipArchive();if($zip->open($path,ZipArchive::RDONLY)!==true)throw new DomainException('The retained Cloud archive is unavailable.',409);
    try{$stat=$zip->statName('VP3_LINKED_RELEASE.json');if(!$stat||$stat['size']>8192)throw new DomainException('This Cloud package predates the linked-release protocol.',409);$raw=$zip->getFromName('VP3_LINKED_RELEASE.json');$policy=vp3_github_linked_contract_v1(json_decode($raw,true,16,JSON_THROW_ON_ERROR),'cloud');}
    finally{$zip->close();}
    return ['commit'=>$source['proof']['commit'],'tree_sha'=>$source['proof']['tree_sha'],'manifest_sha256'=>$source['package']['manifest_sha256'],'package_sha256'=>$source['package']['package_sha256'],'protocols'=>$policy,'policy_sha256'=>hash('sha256',$raw),'requires_database_upgrade'=>$source['package']['requires_database_upgrade']];
}
function vp3_github_linked_cloud_current_v1(PDO $pdo,array $source):array
{
    $root=defined('STONEFELLOW_ROOT')?STONEFELLOW_ROOT:dirname(__DIR__);$out=['state'=>'unverified','protocols'=>null,'identity'=>null,'source_files_verified'=>false,'database_upgrade_verified'=>false];
    $m=$root.'/VP3_RELEASE_MANIFEST.json';$p=$root.'/VP3_LINKED_RELEASE.json';foreach([$m,$p] as $f)if(!is_file($f)||is_link($f)||filesize($f)>($f===$p?8192:4194304))return $out;
    try{$raw=file_get_contents($m);$manifest=json_decode($raw,true,32,JSON_THROW_ON_ERROR);$policyRaw=file_get_contents($p);$policy=vp3_github_linked_contract_v1(json_decode($policyRaw,true,16,JSON_THROW_ON_ERROR),'cloud');
        if(($manifest['repository']??null)!==$source['proof']['repository']||($manifest['contract']??null)!=='vp3.release.package.v1'||($manifest['product']??null)!=='cloud')return $out;
        $found=false;foreach($manifest['files']??[] as $entry)if(($entry['path']??null)==='VP3_LINKED_RELEASE.json'&&($entry['sha256']??null)===hash('sha256',$policyRaw))$found=true;if(!$found)return $out;
        $identity=['commit'=>vp3_github_release_sha_v1($manifest['commit']??null),'tree_sha'=>vp3_github_release_sha_v1($manifest['tree_sha']??null),'manifest_sha256'=>hash('sha256',$raw),'policy_sha256'=>hash('sha256',$policyRaw)];
        $out=['state'=>'package_marker_observed','protocols'=>$policy,'identity'=>$identity,'source_files_verified'=>false,'database_upgrade_verified'=>false];
        $install=$source['package']['installation']??[];if(($install['state']??null)==='source_and_upgrade_observed'&&($install['expected_commit']??null)===$identity['commit']&&$identity['manifest_sha256']===$source['package']['manifest_sha256']&&(int)($install['observed_epoch']??0)>=time()-300)$out['source_files_verified']=!empty($install['source_matches']);
        $q=$pdo->prepare('SELECT setting_value FROM settings WHERE setting_key=?');$q->execute(['github_release_upgrade_v1']);$receipt=json_decode((string)$q->fetchColumn(),true);$q->closeCursor();$out['database_upgrade_verified']=is_array($receipt)&&($receipt['contract']??null)==='vp3.release.upgrade-receipt.v1'&&($receipt['commit']??null)===$identity['commit']&&($receipt['manifest_sha256']??null)===$identity['manifest_sha256'];return $out;
    }catch(Throwable){return $out;}
}
function vp3_github_linked_pair_v1(PDO $pdo,int $owner):array
{
    $out=['state'=>'unverified','pairing_stamp'=>'','protocols'=>null,'identity'=>null,'schema_version'=>null];
    try{$q=$pdo->prepare('SELECT device_id,status,session_token_hash,capabilities_json,last_seen_at FROM homeserver_https_sessions WHERE user_id=?'.vp3_chat_github_watch_lock_v1($pdo));$q->execute([$owner]);$row=$q->fetch(PDO::FETCH_ASSOC);$q->closeCursor();if(!$row||$row['status']!=='active')return $out;
        $out['pairing_stamp']=hash('sha256',json_encode([$owner,$row['device_id'],$row['session_token_hash']],JSON_THROW_ON_ERROR));$seen=(new DateTimeImmutable($row['last_seen_at'],new DateTimeZone('UTC')))->getTimestamp();if($seen<time()-120||$seen>time()+30)return $out;
        if(strlen($row['capabilities_json'])>262144)return $out;$caps=json_decode($row['capabilities_json'],true,32,JSON_THROW_ON_ERROR);$r=$caps['linked_release']??null;if(!is_array($r)||($r['state']??null)!=='reported'||($r['mode']??null)!=='frozen'||($r['provenance']??null)!=='paired_device_report')return $out;
        $i=vp3_github_linked_identity_v1($r['identity']??null);if(!is_array($i)||($i['contract']??null)!=='vp3.release.identity.v1'||($i['product']??null)!=='homeserver')return $out;foreach(['commit','tree_sha'] as $field)vp3_github_release_sha_v1($i[$field]??null);foreach([$i['policy_sha256']??null,$r['running_build_sha256']??null] as $sha)if(!is_string($sha)||!preg_match('/\A[a-f0-9]{64}\z/D',$sha))return $out;
        $policy=vp3_github_linked_contract_v1($r['protocols']??null,'homeserver');if($i['policy_sha256']!==vp3_github_linked_policy_digest_v1($policy))return $out;$q=$pdo->prepare('SELECT * FROM homeserver_releases WHERE is_published=1 AND portable_sha256=? ORDER BY id DESC LIMIT 10');$q->execute([$r['running_build_sha256']]);$known=false;foreach($q->fetchAll(PDO::FETCH_ASSOC) as $published){$evidence=vp3_homeserver_linked_public_v1($pdo,$published);if($evidence&&$evidence['compiled_identity']===$i&&$evidence['protocols']===$policy)$known=true;}$q->closeCursor();if(!$known)return $out;return ['state'=>'paired_report_observed','pairing_stamp'=>$out['pairing_stamp'],'protocols'=>$policy,'identity'=>array_intersect_key($i,array_flip(['contract','product','commit','tree_sha','policy_sha256'])),'running_build_sha256'=>$r['running_build_sha256'],'schema_version'=>is_int($r['schema_version']??null)&&$r['schema_version']>0&&$r['schema_version']<=1000000?$r['schema_version']:null,'provenance'=>'paired_device_report','signature_verified'=>false,'runtime_health_verified'=>false];
    }catch(Throwable){return $out;}
}
function vp3_github_linked_capture_v1(PDO $pdo,array $source,array $cloudTarget):array
{
    $cloud=vp3_github_linked_cloud_current_v1($pdo,$source);$home=vp3_github_linked_pair_v1($pdo,(int)$source['ctx']['actor']['id']);$native=$source['home']['evidence'];
    $cloudMatches=($cloud['identity']['manifest_sha256']??null)===$cloudTarget['manifest_sha256']&&($cloud['identity']['commit']??null)===$cloudTarget['commit'];
    $homeMatches=$home['state']==='paired_report_observed'&&($home['running_build_sha256']??null)===$native['running_binary_sha256']&&$home['identity']===$native['compiled_identity']&&$home['protocols']===$native['protocols'];
    $order=vp3_github_linked_order_v1($cloud['protocols'],$home['protocols'],$cloudTarget['protocols'],$native['protocols'],$cloudMatches,$homeMatches);if(!$homeMatches&&$order['state']==='order_available'){if(!is_int($home['schema_version'])){$order['state']='unverified';$order['orders']=[];$order['recommended_order']=[];}elseif($home['schema_version']>$native['required_schema_version']){$order['state']='native_schema_downgrade_requires_review';$order['orders']=[];$order['recommended_order']=[];}}
    return ['cloud'=>$cloud,'homeserver'=>$home,'cloud_target_observed'=>$cloudMatches,'homeserver_target_observed'=>$homeMatches,'home_migration_observed'=>$homeMatches&&is_int($home['schema_version'])&&$home['schema_version']===$native['required_schema_version'],'order'=>$order];
}
function vp3_github_linked_row_v1(PDO $pdo,int $owner,string $id):?array
{
    if(!vp3_chat_github_watch_hex_v1($id))throw new DomainException('Choose a saved linked release plan.',422);$q=$pdo->prepare('SELECT * FROM agent_github_linked_plans_v1 WHERE id=? AND owner_user_id=?'.vp3_chat_github_watch_lock_v1($pdo));$q->execute([$id,$owner]);$r=$q->fetch(PDO::FETCH_ASSOC);$q->closeCursor();return $r?:null;
}
function vp3_github_linked_public_v1(PDO $pdo,array $source,array $row):array
{
    $live=vp3_github_linked_sources_v1($pdo,$source['ctx']['actor'],(int)$row['agent_id'],(int)$row['conversation_id'],$row['group_id'],$row['cloud_release_id'],(int)$row['home_release_id'],!empty($source['background']));if(!hash_equals($source['stamp'],$live['stamp']))throw new DomainException('Linked release access or native publication changed.',409);
    $out=['id'=>$row['id'],'revision'=>$row['revision'],'state'=>$row['state'],'updated_epoch'=>(int)$row['updated_epoch'],'approved_epoch'=>(int)$row['approved_epoch'],'expires_epoch'=>(int)$row['expires_epoch'],'report'=>null,'review_revision'=>'','deployment_executed'=>false];
    if((int)$row['expires_epoch']<=time()){$out['state']='expired';return $out;}$report=vp3_github_release_json_v1($row['report_enc']);if(($report['source_stamp']??null)!==$source['stamp']){$out['state']='source_changed';return $out;}
    $pairBefore=vp3_github_linked_pair_v1($pdo,(int)$row['owner_user_id']);if((int)$row['approved_epoch']>0&&!hash_equals($row['approval_stamp'],hash('sha256',$source['stamp'].'|'.$pairBefore['pairing_stamp']))){$out['state']='pairing_changed';return $out;}
    $out['report']=$report;unset($out['report']['source_stamp']);foreach(['snapshot','last_observation','snapshot_current'] as $key)if(isset($out['report'][$key])){$out['report'][$key]['homeserver']['pairing_bound']=($out['report'][$key]['homeserver']['pairing_stamp']??'')!=='';unset($out['report'][$key]['homeserver']['pairing_stamp']);}
    if($row['state']==='reviewed'&&in_array($report['snapshot']['order']['state']??null,['order_available','targets_observed'],true))$out['review_revision']=hash('sha256',$row['id'].'|'.$row['revision'].'|'.$row['report_enc']);if($pairBefore['pairing_stamp']!==vp3_github_linked_pair_v1($pdo,(int)$row['owner_user_id'])['pairing_stamp'])throw new DomainException('The paired authority changed during plan disclosure.',403);return $out;
}
function vp3_github_linked_review_v1(PDO $pdo,array $actor,int $agent,int $chat,string $group,string $cloudId,int $homeId,string $request):array
{
    if(!vp3_github_linked_ready_v1($pdo))throw new DomainException('Run Database Upgrade to save coordinated plans.',503);if(!vp3_chat_github_watch_hex_v1($request))throw new DomainException('Choose an exact linked review request.',422);
    $source=vp3_github_linked_sources_v1($pdo,$actor,$agent,$chat,$group,$cloudId,$homeId);$q=$pdo->prepare('SELECT * FROM agent_github_linked_plans_v1 WHERE owner_user_id=? AND request_id=?');$q->execute([(int)$actor['id'],$request]);$existing=$q->fetch(PDO::FETCH_ASSOC);$q->closeCursor();if($existing){if($existing['cloud_release_id']!==$cloudId||(int)$existing['home_release_id']!==$homeId)throw new DomainException('This request belongs to another source pair.',409);return vp3_github_linked_public_v1($pdo,$source,$existing);}$target=vp3_github_linked_cloud_target_v1($source);$snapshot=vp3_github_linked_capture_v1($pdo,$source,$target);$owner=(int)$actor['id'];
    return vp3_chat_github_watch_atomic_v1($pdo,$owner,static function()use($pdo,$actor,$agent,$chat,$group,$cloudId,$homeId,$request,$source,$target,$snapshot,$owner):array{
        $live=vp3_github_linked_sources_v1($pdo,$actor,$agent,$chat,$group,$cloudId,$homeId);if($live['stamp']!==$source['stamp']||vp3_github_linked_capture_v1($pdo,$live,$target)!==$snapshot)throw new DomainException('Source, pairing or installed state changed during review.',409);
        $q=$pdo->prepare('SELECT * FROM agent_github_linked_plans_v1 WHERE owner_user_id=? AND request_id=?');$q->execute([$owner,$request]);$old=$q->fetch(PDO::FETCH_ASSOC);$q->closeCursor();if($old){if($old['cloud_release_id']!==$cloudId||(int)$old['home_release_id']!==$homeId)throw new DomainException('This request belongs to another exact source pair.',409);return vp3_github_linked_public_v1($pdo,$live,$old);}
        $q=$pdo->prepare('SELECT COUNT(*) FROM agent_github_linked_plans_v1 WHERE owner_user_id=? AND expires_epoch>?');$q->execute([$owner,time()]);$count=(int)$q->fetchColumn();$q->closeCursor();if($count>=10)throw new DomainException('Keep at most ten retained linked plans.',409);
        $id=bin2hex(random_bytes(16));$report=['source_stamp'=>$source['stamp'],'cloud_target'=>$target,'home_target'=>$source['home'],'snapshot'=>$snapshot,'completed_steps'=>[],'migration_review_required'=>$target['requires_database_upgrade']||($snapshot['homeserver']['schema_version']??null)!==$source['home']['evidence']['required_schema_version'],'database_rollback_verified'=>false,'observed_epoch'=>time(),'meaning'=>'Protocol declarations and package/device observations; no installer signature, remote attestation, runtime health or deployment execution is certified.'];$pdo->prepare("INSERT INTO agent_github_linked_plans_v1(id,owner_user_id,agent_id,conversation_id,group_id,cloud_release_id,home_release_id,request_id,revision,state,report_enc,updated_epoch,expires_epoch) VALUES(?,?,?,?,?,?,?,?,?,'reviewed',?,?,?)")
            ->execute([$id,$owner,$agent,$chat,$group,$cloudId,$homeId,$request,bin2hex(random_bytes(16)),vp3_github_release_encrypt_v1($report),time(),min((int)$source['row']['expires_epoch'],time()+7*86400)]);return vp3_github_linked_public_v1($pdo,$live,vp3_github_linked_row_v1($pdo,$owner,$id));
    });
}
function vp3_github_linked_approve_v1(PDO $pdo,array $actor,int $agent,int $chat,string $group,string $id,string $revision,string $review):array
{
    $owner=(int)$actor['id'];return vp3_chat_github_watch_atomic_v1($pdo,$owner,static function()use($pdo,$actor,$agent,$chat,$group,$id,$revision,$review,$owner):array{
        $row=vp3_github_linked_row_v1($pdo,$owner,$id);if(!$row||(int)$row['agent_id']!==$agent||(int)$row['conversation_id']!==$chat||$row['group_id']!==$group)throw new DomainException('Choose your own original Chat plan.',404);
        $source=vp3_github_linked_sources_v1($pdo,$actor,$agent,$chat,$group,$row['cloud_release_id'],(int)$row['home_release_id']);$public=vp3_github_linked_public_v1($pdo,$source,$row);if($row['revision']!==$revision)throw new DomainException('The coordinated plan changed. Read its receipt.',409);
        if($row['state']==='approved')return $public;
        if($row['state']!=='reviewed'||$review===''||!hash_equals($public['review_revision'],$review))throw new DomainException('Review the exact supported source pair and upgrade order first.',409);
        $report=vp3_github_release_json_v1($row['report_enc']);if(vp3_github_linked_cloud_target_v1($source)!==$report['cloud_target'])throw new DomainException('The retained approved Cloud source changed.',409);$current=vp3_github_linked_capture_v1($pdo,$source,$report['cloud_target']);if($current!==$report['snapshot']||$current['homeserver']['pairing_stamp']==='')throw new DomainException('Installed source, pairing or compatibility changed after review.',409);
        $stamp=hash('sha256',$source['stamp'].'|'.$current['homeserver']['pairing_stamp']);$pdo->prepare("UPDATE agent_github_linked_plans_v1 SET state='approved',approval_stamp=?,approved_epoch=?,updated_epoch=? WHERE id=? AND owner_user_id=?")->execute([$stamp,time(),time(),$id,$owner]);return vp3_github_linked_public_v1($pdo,$source,vp3_github_linked_row_v1($pdo,$owner,$id));
    });
}
function vp3_github_linked_alert_v1(PDO $pdo,array $source,array $row,array $report,string $state,bool $background):array
{
    if(!in_array($state,['incompatible','unexpected_change','source_changed'],true))return [];
    $chatAllowed=true;if($background){try{require_once __DIR__.'/agent-specialist-management-v1.php';$access=vp3_specialist_management_access_v1($pdo,$source['ctx']['actor'],'github',true);$chatAllowed=!empty($access['allowed']);}catch(Throwable){$chatAllowed=false;}}
    $stamp=hash('sha256',json_encode([$state,$report['snapshot']['cloud']['identity'],$report['snapshot']['homeserver']['identity'],$report['snapshot']['homeserver']['running_build_sha256']??''],JSON_THROW_ON_ERROR));if($row['last_alert_stamp']===$stamp)return [];
    $q=$pdo->prepare('UPDATE agent_github_linked_plans_v1 SET last_alert_stamp=? WHERE owner_user_id=? AND id=? AND last_alert_stamp=?');$q->execute([$stamp,(int)$row['owner_user_id'],$row['id'],$row['last_alert_stamp']]);if($q->rowCount()!==1)return [];
    $message=$state==='incompatible'?'The paired Cloud/HomeServer protocol declarations are incompatible. Pause the coordinated upgrade and review its exact release plan.':'Cloud or HomeServer identity changed outside the approved upgrade step. Review the coordinated release plan before continuing.';
    $receipt=['chat'=>$chatAllowed?'deferred':'specialist_unavailable','notification'=>'unavailable','observed_epoch'=>time()];
    try{if($chatAllowed){$pdo->prepare("INSERT INTO chat_messages(conversation_id,user_id,role,message,context_json) VALUES(?,NULL,'assistant',?,?)")->execute([(int)$row['conversation_id'],$message,json_encode(['github_linked_plan_id'=>$row['id'],'specialist'=>'github','priority'=>80,'original_watch_group_id'=>$row['group_id']],JSON_THROW_ON_ERROR)]);$receipt['chat']='posted';}}catch(Throwable){/* Optional delivery must not discard the observed compatibility finding. */}
    try{if(function_exists('create_notification')){create_notification((int)$row['owner_user_id'],'github_update','Release compatibility needs review','Open your original private Chat for the coordinated release status.',url('/chat.php?agent='.(int)$row['agent_id'].'&conversation_id='.(int)$row['conversation_id']),'github_linked_release_v1');$receipt['notification']='submitted';}}catch(Throwable){$receipt['notification']='deferred';}return $receipt;
}
function vp3_github_linked_observe_v1(PDO $pdo,array $actor,int $agent,int $chat,string $group,string $id,string $revision,bool $background=false):array
{
    $owner=(int)$actor['id'];return vp3_chat_github_watch_atomic_v1($pdo,$owner,static function()use($pdo,$actor,$agent,$chat,$group,$id,$revision,$background,$owner):array{
        $row=vp3_github_linked_row_v1($pdo,$owner,$id);if(!$row||(int)$row['agent_id']!==$agent||(int)$row['conversation_id']!==$chat||$row['group_id']!==$group)throw new DomainException('Choose your own original Chat plan.',404);
        if($row['revision']!==$revision||(int)$row['expires_epoch']<=time()||!in_array($row['state'],['approved','monitoring','awaiting_observation','targets_observed','verified_observations'],true))throw new DomainException('Approve a current coordinated plan before checking its progress.',409);
        $source=vp3_github_linked_sources_v1($pdo,$actor,$agent,$chat,$group,$row['cloud_release_id'],(int)$row['home_release_id'],$background);$report=vp3_github_release_json_v1($row['report_enc']);if($source['stamp']!==($report['source_stamp']??null))throw new DomainException('Release sources or permissions changed. Review again.',409);
        $snapshot=vp3_github_linked_capture_v1($pdo,$source,$report['cloud_target']);$binding=hash('sha256',$source['stamp'].'|'.$snapshot['homeserver']['pairing_stamp']);if(!hash_equals($row['approval_stamp'],$binding))throw new DomainException('The paired device/session changed or is unavailable. Review again.',409);
        $previous=$report['last_observation']??$report['snapshot'];$changed=[];if($snapshot['cloud']['identity']!==$previous['cloud']['identity'])$changed[]='cloud';if($snapshot['homeserver']['identity']!==$previous['homeserver']['identity']||($snapshot['homeserver']['running_build_sha256']??null)!==($previous['homeserver']['running_build_sha256']??null))$changed[]='homeserver';
        $state='monitoring';$steps=$report['completed_steps'];$order=$report['snapshot']['order']['recommended_order'];$next=$order[count($steps)]??null;
        if(($snapshot['order']['current']['state']??'unverified')==='unverified')$state='awaiting_observation';
        elseif($snapshot['order']['current']['state']==='incompatible')$state='incompatible';
        elseif($changed){if(count($changed)!==1||$changed[0]!==$next||empty($snapshot[$next==='cloud'?'cloud_target_observed':'homeserver_target_observed']))$state='unexpected_change';else $steps[]=$next;}
        if($state==='monitoring'&&$snapshot['cloud_target_observed']&&$snapshot['homeserver_target_observed'])$state=$snapshot['cloud']['source_files_verified']&&$snapshot['cloud']['database_upgrade_verified']&&$snapshot['home_migration_observed']?'verified_observations':'targets_observed';
        $report['completed_steps']=$steps;$report['last_observation']=$state==='awaiting_observation'?$previous:$snapshot;$report['observed_epoch']=time();$report['snapshot_current']=$snapshot;
        $pdo->prepare('UPDATE agent_github_linked_plans_v1 SET state=?,report_enc=?,revision=?,updated_epoch=? WHERE id=? AND owner_user_id=?')->execute([$state,vp3_github_release_encrypt_v1($report),bin2hex(random_bytes(16)),time(),$id,$owner]);$delivery=vp3_github_linked_alert_v1($pdo,$source,$row,array_replace($report,['snapshot'=>$snapshot]),$state,$background);if($delivery){$report['last_alert_delivery']=$delivery;$pdo->prepare('UPDATE agent_github_linked_plans_v1 SET report_enc=? WHERE id=? AND owner_user_id=?')->execute([vp3_github_release_encrypt_v1($report),$id,$owner]);}
        return vp3_github_linked_public_v1($pdo,$source,vp3_github_linked_row_v1($pdo,$owner,$id));
    });
}
function vp3_github_linked_read_v1(PDO $pdo,array $actor,int $agent,int $chat,string $group,string $cloudId):array
{
    $ctx=vp3_github_release_context_v1($pdo,$actor,$agent,$chat,$group);if(!vp3_github_linked_ready_v1($pdo))return ['available'=>false,'reason'=>'upgrade_required','plans'=>[],'native_releases'=>[]];
    $cloud=vp3_github_release_row_v1($pdo,(int)$actor['id'],$cloudId);if(!$cloud||(int)$cloud['agent_id']!==$agent||(int)$cloud['conversation_id']!==$chat||$cloud['group_id']!==$group)throw new DomainException('Choose your own original Cloud release.',404);
    $choices=[];$q=$pdo->query('SELECT * FROM homeserver_releases WHERE is_published=1 ORDER BY id DESC LIMIT 20');foreach($q->fetchAll(PDO::FETCH_ASSOC) as $r){$e=vp3_homeserver_linked_public_v1($pdo,$r);if($e)$choices[]=['id'=>(int)$r['id'],'version'=>vp3_dev_pr_text_v1($r['version'],64),'channel'=>vp3_dev_pr_text_v1($r['channel'],20),'commit'=>$e['release_commit'],'binary_sha256'=>$e['running_binary_sha256']];}
    $q=$pdo->prepare('SELECT * FROM agent_github_linked_plans_v1 WHERE owner_user_id=? AND cloud_release_id=? ORDER BY updated_epoch DESC,id DESC LIMIT 20');$q->execute([(int)$actor['id'],$cloudId]);$rows=$q->fetchAll(PDO::FETCH_ASSOC);$q->closeCursor();$plans=[];
    foreach($rows as $row){try{$source=vp3_github_linked_sources_v1($pdo,$actor,$agent,$chat,$group,$cloudId,(int)$row['home_release_id']);$plans[]=vp3_github_linked_public_v1($pdo,$source,$row);}catch(DomainException){$plans[]=['id'=>$row['id'],'revision'=>$row['revision'],'state'=>'source_changed','report'=>null,'review_revision'=>'','deployment_executed'=>false];}}
    vp3_github_release_equal_v1($ctx,vp3_github_release_context_v1($pdo,$actor,$agent,$chat,$group));return ['available'=>true,'plans'=>$plans,'native_releases'=>$choices,'meaning'=>'Choose an existing published native release; review exact declared compatibility and separate native update handoffs.'];
}
function vp3_github_linked_cancel_v1(PDO $pdo,array $actor,int $agent,int $chat,string $group,string $id,string $revision):array
{
    $ctx=vp3_github_release_context_v1($pdo,$actor,$agent,$chat,$group);$owner=(int)$actor['id'];return vp3_chat_github_watch_atomic_v1($pdo,$owner,static function()use($pdo,$ctx,$owner,$agent,$chat,$group,$id,$revision):array{vp3_github_release_equal_v1($ctx,vp3_github_release_context_v1($pdo,$ctx['actor'],$agent,$chat,$group));$row=vp3_github_linked_row_v1($pdo,$owner,$id);if(!$row||(int)$row['agent_id']!==$agent||(int)$row['conversation_id']!==$chat||$row['group_id']!==$group)throw new DomainException('Choose your own coordinated plan.',404);if($row['revision']!==$revision)throw new DomainException('The plan changed.',409);$pdo->prepare("UPDATE agent_github_linked_plans_v1 SET state='cancelled',expires_epoch=?,updated_epoch=?,revision=? WHERE id=? AND owner_user_id=?")->execute([time(),time(),bin2hex(random_bytes(16)),$id,$owner]);return ['id'=>$id,'state'=>'cancelled','deployment_executed'=>false];});
}
/** Existing worker only: no GitHub calls, new cron, inference or update dispatch. */
function vp3_github_linked_tick_v1(PDO $pdo,int $now):void
{
    if(!vp3_github_linked_ready_v1($pdo))return;$q=$pdo->prepare("SELECT * FROM agent_github_linked_plans_v1 WHERE state IN ('approved','monitoring','awaiting_observation','targets_observed','verified_observations') AND expires_epoch>? AND updated_epoch<=? ORDER BY updated_epoch LIMIT 10");$q->execute([$now,$now-60]);$rows=$q->fetchAll(PDO::FETCH_ASSOC);$q->closeCursor();
    foreach($rows as $row){try{$q=$pdo->prepare('SELECT * FROM users WHERE id=? AND is_active=1');$q->execute([(int)$row['owner_user_id']]);$actor=$q->fetch(PDO::FETCH_ASSOC);$q->closeCursor();if(!$actor)continue;vp3_github_linked_observe_v1($pdo,$actor,(int)$row['agent_id'],(int)$row['conversation_id'],$row['group_id'],$row['id'],$row['revision'],true);}catch(Throwable){$pdo->prepare("UPDATE agent_github_linked_plans_v1 SET state='needs_review',report_enc='',updated_epoch=?,revision=? WHERE id=? AND owner_user_id=? AND revision=?")->execute([$now,bin2hex(random_bytes(16)),$row['id'],(int)$row['owner_user_id'],$row['revision']]);}}
    $q=$pdo->prepare('SELECT id,owner_user_id FROM agent_github_linked_plans_v1 WHERE expires_epoch<? ORDER BY expires_epoch LIMIT 20');$q->execute([$now-86400]);$expired=$q->fetchAll(PDO::FETCH_ASSOC);$q->closeCursor();foreach($expired as $old)$pdo->prepare('DELETE FROM agent_github_linked_plans_v1 WHERE id=? AND owner_user_id=? AND expires_epoch<?')->execute([$old['id'],(int)$old['owner_user_id'],$now-86400]);
}
