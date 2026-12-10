<?php
declare(strict_types=1);
require_once __DIR__.'/participant-creative-photos-v1.php';
require_once __DIR__.'/agent-initiative-v1.php';
require_once __DIR__.'/agent-image-generation-v1.php';
require_once __DIR__.'/agent-image-reference-v1.php';
require_once __DIR__.'/agent-initiative-visual-findings-v1.php';

/** Keep only the safe theme and exact source identity, then check it again before publication. */
function vp3_participant_creative_inspiration(PDO $pdo,array $user,array $policy,?array $pinned=null,?DateTimeImmutable $now=null): ?array
{
    $owner=(int)$user['id'];$cid=(int)$policy['conversation_id'];
    $now??=new DateTimeImmutable('now',new DateTimeZone('UTC'));
    if(($pinned['family']??'')!=='chat'){
        $rows=vp3_visual_finding($pdo,$user,$policy,$now,$pinned===null?null:[$pinned['ref']]);
        foreach($rows as $item){
            if($item['scene']===null)continue;
            $source=['family'=>$item['origin'],'ref'=>$item['ref'],'revision'=>$item['revision'],'scene'=>$item['scene']];
            if($pinned===null||$source===$pinned)return $source;
        }
        if($pinned!==null)return null;
    }
    $sql="SELECT id,message FROM chat_messages WHERE conversation_id=? AND user_id=? AND role='user'
        AND created_at>? AND created_at<=?";
    $params=[$cid,$owner,gmdate('Y-m-d H:i:s',$now->getTimestamp()-86400),gmdate('Y-m-d H:i:s',$now->getTimestamp())];
    if($pinned!==null){$sql.=' AND id=?';$params[]=$pinned['ref'];}
    $q=$pdo->prepare($sql.' ORDER BY id DESC LIMIT 5');$q->execute($params);
    foreach($q->fetchAll(PDO::FETCH_ASSOC) as $row){
        $scene=vp3_participant_creative_theme(mb_substr((string)$row['message'],0,850));
        if($scene===null)continue;
        $source=['family'=>'chat','ref'=>(string)$row['id'],'revision'=>hash('sha256',$row['message']),'scene'=>$scene];
        if($pinned===null||$source===$pinned)return $source;
    }
    return null;
}

function vp3_participant_creative_due(PDO $pdo,int $owner,int $now): bool
{
    $q=$pdo->prepare('SELECT MAX(last_queued_at) FROM vp3_participant_creative_photos_v1 WHERE owner_user_id=?');
    $q->execute([$owner]);
    if((int)$q->fetchColumn()>$now-86400)return false;
    // The generated job survives deleting (or replacing) an enrolled participant.
    if(!table_exists('agent_image_generations_v1'))return true;
    $q=$pdo->prepare("SELECT 1 FROM agent_image_generations_v1 WHERE owner_user_id=? AND created_at>?
        AND config_json LIKE ? LIMIT 1");
    $q->execute([$owner,gmdate('Y-m-d H:i:s',$now-86400),'%"mode":"participant_creative"%']);
    return $q->fetchColumn()===false;
}

function vp3_participant_creative_schedule(PDO $pdo,array $user,array $binding,DateTimeImmutable $now): string
{
    if(!table_exists('vp3_participant_creative_photos_v1')||!vp3_participant_creative_due($pdo,(int)$user['id'],$now->getTimestamp()))return 'no_opportunity';
    $owner=(int)$user['id'];$agent=vp3_initiative_binding_agent_v1($binding);$cid=(int)$binding['conversation_id'];
    // Consent revisions are opaque tokens. Compare their exact bytes on installations with mixed table collations.
    $revision=$pdo->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql'?'BINARY g.visual_revision':'g.visual_revision';
    $q=$pdo->prepare("SELECT g.participant_id,g.style,g.uses_count,g.revision FROM vp3_participant_creative_photos_v1 g
        JOIN studio_participants p ON p.id=g.participant_id AND p.owner_user_id=g.owner_user_id
        WHERE g.owner_user_id=? AND g.agent_id=? AND g.conversation_id=? AND g.photo_hash<>''
        AND p.is_active=1 AND p.local_visual_consent=1 AND p.local_visual_consent_revision=$revision
        ORDER BY g.last_queued_at,g.participant_id");
    $q->execute([$owner,$agent,$cid]);$picks=$q->fetchAll(PDO::FETCH_ASSOC);
    if(!$picks||vp3_visual_chat_waiting_for_owner_v1($pdo,$user,$binding))return 'no_opportunity';
    $user=vp3_initiative_access_v1($pdo,$user,$binding);$source=null;$searched=false;
    foreach($picks as $pick){
        if(!$searched&&in_array($pick['style'],['surprise','relevant'],true)){
            $source=vp3_participant_creative_inspiration($pdo,$user,$binding,now:$now);$searched=true;
        }
        $context=in_array($pick['style'],['surprise','relevant'],true)?$source:null;
        $plan=vp3_participant_creative_plan($pick['style'],$context['scene']??null,(int)$pick['uses_count']);
        if($plan===null)continue;
        $id=(int)$pick['participant_id'];
        $key=hash('sha256',implode('|',['participant-creative',$owner,$agent,$cid,$id,$pick['revision'],$pick['uses_count']]));
        $principal=vp3_initiative_principal_v1($pdo,$user,$agent);
        try{
            vp3_image_queue_work_v1($pdo,$user,$principal,['conversation_id'=>$cid],$key,
                static function(string $model)use($pdo,$user,$binding,$agent,$owner,$pick,$id,$plan,$context,$now):array{
                    vp3_initiative_access_v1($pdo,$user,$binding);
                    vp3_image_reference_cloud_v1($pdo,$user,$agent);
                    $g=vp3_participant_creative_state($pdo,$user,$id,true);
                    if(!$g['enabled']||$g['revision']!==$pick['revision']||!vp3_participant_creative_due($pdo,$owner,$now->getTimestamp())
                        ||vp3_visual_chat_waiting_for_owner_v1($pdo,$user,$binding))
                        throw new DomainException('Creative portrait already handled or permission changed.',409);
                    require_once __DIR__.'/agent-image-concept-actions.php';
                    $pref=vp3_image_auto_preference($user,$agent,$binding['conversation_id']);
                    if(($pref['enabled']??true)!==true)throw new DomainException('Automatic image creation disabled.',409);
                    $refs=vp3_image_owner_portrait_refs($pdo,$user,$agent,$binding['conversation_id'],$id);
                    $pdo->prepare('UPDATE vp3_participant_creative_photos_v1 SET last_queued_at=?,uses_count=uses_count+1 WHERE owner_user_id=? AND participant_id=?')
                        ->execute([$now->getTimestamp(),$owner,$id]);
                    return $plan+['model'=>$model,'mode'=>'participant_creative','creative'=>['participant_id'=>$id,
                        'auto_grant'=>$pref['grant']??null,'revision'=>$g['revision'],'photo_hash'=>$g['photo_hash'],'policy_revision'=>$binding['revision'],'inspiration'=>$context]]+(count($refs)===2?['references'=>$refs]:[]);
                });
        }catch(DomainException|Vp3ImageActiveRequestExceptionV1 $e){
            if((int)$e->getCode()===409)return 'already_handled';throw $e;
        }
        return 'queued';
    }
    return 'no_opportunity';
}

/** Shared resolver for admission to the provider, after inference and the final publication transaction. */
function vp3_participant_creative_job_source(PDO $pdo,array $user,array $row,array $config,bool $lock=false,bool $pixels=false): ?string
{
    $grant=$config['creative']??[];$owner=(int)$user['id'];$id=(int)($grant['participant_id']??0);
    $agent=(int)$row['agent_id'];$cid=(int)$row['conversation_id'];
    $denied=static fn()=>new RuntimeException('participant_image_permission_changed',409);
    if(($config['mode']??'')!=='participant_creative'||(int)$row['owner_user_id']!==$owner||$id<1||$cid<1||$row['user_message_id']!==null||vp3_participant_scope_v1()!==null)throw $denied();
    try{
        require_once __DIR__.'/agent-image-concept-actions.php';
        $pref=vp3_image_auto_preference($user,$agent,$cid);
        if(($pref['enabled']??true)!==true||($pref['grant']??null)!==($grant['auto_grant']??null))throw $denied();
        $policy=vp3_initiative_policy_v1($user,$agent);
        if(($policy['revision']??null)!==$grant['policy_revision']||($policy['conversation_id']??null)!==$cid)throw $denied();
        vp3_initiative_access_v1($pdo,$user,$policy);
        vp3_image_reference_cloud_v1($pdo,$user,$agent);
        $g=vp3_participant_creative_state($pdo,$user,$id,$lock);
        if(!$g['enabled']||$g['revision']!==$grant['revision']||$g['photo_hash']!==$grant['photo_hash']
            ||$g['agent_id']!==$agent||$g['conversation_id']!==$cid)throw $denied();
        $src=$grant['inspiration']??null;
        if($src!==null&&vp3_participant_creative_inspiration($pdo,$user,$policy,$src)!==$src)throw $denied();
        if(!$pixels)return null;
        $q=$pdo->prepare('SELECT photo FROM vp3_participant_creative_photos_v1 WHERE participant_id=? AND owner_user_id=? AND revision=?');
        $q->execute([$id,$owner,$g['revision']]);$bytes=$q->fetchColumn();
        if(!is_string($bytes)||$bytes===''||!hash_equals($g['photo_hash'],hash('sha256',$bytes)))throw $denied();
        return 'data:image/jpeg;base64,'.base64_encode($bytes);
    }catch(PDOException $e){throw $e;}catch(RuntimeException|DomainException $e){throw $denied();}
}

function vp3_participant_creative_deliver(PDO $pdo,array $row,array $config,int $asset): void
{
    $src=$config['creative']['inspiration']??null;
    $text=$config['title'].'.';
    if($src!==null)$text.=' Inspired by '.(VP3_VISUAL_ORIGINS[$src['family']]??'our Chat').' — '.$src['scene'].'.';
    $context=['canvas_media'=>['asset_ids'=>[$asset],'generation_ids'=>[]]];
    $pdo->prepare("INSERT INTO chat_messages(conversation_id,user_id,role,message,context_json,created_at) VALUES(?,NULL,'assistant',?,?,?)")
        ->execute([(int)$row['conversation_id'],$text,json_encode($context,JSON_THROW_ON_ERROR),gmdate('Y-m-d H:i:s')]);
    $pdo->prepare('UPDATE chat_conversations SET updated_at=? WHERE id=? AND user_id=?')
        ->execute([gmdate('Y-m-d H:i:s'),(int)$row['conversation_id'],(int)$row['owner_user_id']]);
}
