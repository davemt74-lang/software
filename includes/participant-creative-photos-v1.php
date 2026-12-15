<?php
declare(strict_types=1);

const VP3_PARTICIPANT_IMAGE_STYLES = ['surprise', 'funny', 'serious', 'relevant'];

function vp3_participant_creative_install(PDO $pdo): void
{
    require_once __DIR__.'/ad-shopper.php';
    vp3_ad_shopper_install($pdo);
    $pdo->exec("CREATE TABLE IF NOT EXISTS vp3_ad_likeness_v1 (
        owner_user_id INT UNSIGNED PRIMARY KEY, kind VARCHAR(12) NOT NULL,
        portrait_id BIGINT NOT NULL, portrait_revision VARCHAR(96) NOT NULL, version CHAR(32) NOT NULL
    )");
    $pdo->exec("CREATE TABLE IF NOT EXISTS vp3_participant_creative_photos_v1 (
        owner_user_id INT UNSIGNED NOT NULL, participant_id BIGINT UNSIGNED NOT NULL,
        agent_id BIGINT NOT NULL DEFAULT 0, conversation_id BIGINT NOT NULL DEFAULT 0,
        revision CHAR(32) NOT NULL, visual_revision CHAR(32) NOT NULL DEFAULT '',
        style VARCHAR(16) NOT NULL DEFAULT '', photo BLOB NULL, photo_hash CHAR(64) NOT NULL DEFAULT '',
        last_queued_at BIGINT NOT NULL DEFAULT 0, uses_count INTEGER NOT NULL DEFAULT 0,
        PRIMARY KEY(owner_user_id,participant_id),
        FOREIGN KEY(participant_id) REFERENCES studio_participants(id) ON DELETE CASCADE
    )");
}

function vp3_participant_creative_state(PDO $pdo, array $user, int $id, bool $lock=false): array
{
    $suffix=$lock && $pdo->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql'?' FOR UPDATE':'';
    $q=$pdo->prepare('SELECT id,is_active,local_visual_consent,local_visual_consent_revision FROM studio_participants WHERE id=? AND owner_user_id=?'.$suffix);
    $q->execute([$id,(int)$user['id']]);
    $p=$q->fetch(PDO::FETCH_ASSOC);
    if(!$p)throw new DomainException('Participant unavailable.',404);
    $q=$pdo->prepare('SELECT revision,visual_revision,style,agent_id,conversation_id,photo_hash FROM vp3_participant_creative_photos_v1 WHERE owner_user_id=? AND participant_id=?'.$suffix);
    $q->execute([(int)$user['id'],$id]);$g=$q->fetch(PDO::FETCH_ASSOC)?:[];
    $enabled=!empty($p['is_active'])&&!empty($p['local_visual_consent'])&&!empty($g['photo_hash'])
        &&hash_equals((string)$p['local_visual_consent_revision'],$g['visual_revision']);
    return ['enabled'=>$enabled,'revision'=>$g['revision']??'','style'=>$enabled?$g['style']:'surprise',
        'agent_id'=>$enabled?(int)$g['agent_id']:0,'conversation_id'=>$enabled?(int)$g['conversation_id']:0,
        'visual_revision'=>!empty($p['is_active'])&&!empty($p['local_visual_consent'])?(string)$p['local_visual_consent_revision']:'',
        'photo_hash'=>$enabled?$g['photo_hash']:''];
}

function vp3_participant_creative_clear(PDO $pdo,int $owner,int $id): void
{
    $q=$pdo->prepare("UPDATE vp3_participant_creative_photos_v1 SET photo=NULL,photo_hash='',style='',visual_revision='',revision=? WHERE owner_user_id=? AND participant_id=?");
    $q->execute([bin2hex(random_bytes(16)),$owner,$id]);
}

function vp3_participant_creative_jpeg(mixed $value): string
{
    $prefix='data:image/jpeg;base64,';
    if(!is_string($value)||strlen($value)>88000||!str_starts_with($value,$prefix))throw new InvalidArgumentException('Select a saved Agent Eyes portrait.');
    $bytes=base64_decode(substr($value,strlen($prefix)),true);
    $image=is_string($bytes)?@getimagesizefromstring($bytes):false;
    if(!$image||$image[2]!==IMAGETYPE_JPEG||$image[0]!==160||$image[1]!==160||strlen($bytes)>65535
        ||!str_starts_with($bytes,"\xff\xd8")||!str_ends_with($bytes,"\xff\xd9"))
        throw new InvalidArgumentException('Choose a complete 160-pixel Agent Eyes portrait.');
    return $bytes;
}

/** Serialize with image admission and with withdrawal of the underlying local visual consent. */
function vp3_participant_creative_save(PDO $pdo,array $user,int $id,array $input): array
{
    require_once __DIR__.'/agent-initiative-runtime-v1.php';
    require_once __DIR__.'/agent-image-generation-v1.php';
    if(vp3_participant_scope_v1()!==null)throw new DomainException('Owner Chat required.',403);
    $allow=$input['allow']??null;
    if(!is_bool($allow)||!is_string($input['revision']??null))throw new InvalidArgumentException('Reopen the photo permission.');
    if($allow){
        if(($input['participant_agrees']??false)!==true||!in_array($input['style']??null,VP3_PARTICIPANT_IMAGE_STYLES,true))
            throw new InvalidArgumentException('Confirm permission for this portrait and choose a style.');
        $bytes=vp3_participant_creative_jpeg($input['photo']??null);
        $agent=$input['agent_id']??null;$cid=$input['conversation_id']??null;
        if(!is_int($agent)||$agent<0||!is_int($cid)||$cid<1)throw new InvalidArgumentException('Open the destination in your Agent Chat.');
        $principal=vp3_initiative_principal_v1($pdo,$user,$agent);
        $user=vp3_image_scope_v1($pdo,$user,$principal,['conversation_id'=>$cid]);
    }
    $owner=(int)$user['id'];
    $pdo->beginTransaction();
    try{
        vp3_initiative_owner_lock_v1($pdo,$user);
        $state=vp3_participant_creative_state($pdo,$user,$id,true);
        if(!hash_equals($state['revision'],$input['revision']))throw new DomainException('Photo permission changed. Reopen it to see the current setting.',409);
        if($allow){
            vp3_image_lock_conversation_v1($pdo,$owner,$cid,$agent);
            if($state['visual_revision']===''||$state['visual_revision']!==($input['visual_revision']??null))
                throw new DomainException('The saved portrait changed. Review the current photo.',409);
            $values=[bin2hex(random_bytes(16)),$state['visual_revision'],$input['style'],$agent,$cid,$bytes,hash('sha256',$bytes),$owner,$id];
            $sql=$state['revision']===''?'INSERT INTO vp3_participant_creative_photos_v1 (revision,visual_revision,style,agent_id,conversation_id,photo,photo_hash,owner_user_id,participant_id) VALUES(?,?,?,?,?,?,?,?,?)'
                :'UPDATE vp3_participant_creative_photos_v1 SET revision=?,visual_revision=?,style=?,agent_id=?,conversation_id=?,photo=?,photo_hash=? WHERE owner_user_id=? AND participant_id=?';
            $pdo->prepare($sql)->execute($values);
        }else{vp3_participant_creative_clear($pdo,$owner,$id);}
        $result=vp3_participant_creative_state($pdo,$user,$id);
        $pdo->commit();return $result;
    }catch(Throwable $e){if($pdo->inTransaction())$pdo->rollBack();throw $e;}
}

/** Map recent owner-written text to a bounded visual theme. Only the authored scene goes to the image provider. */
function vp3_participant_creative_theme(string $text): ?string
{
    $themes=[
        'music|song|album|concert|guitar|piano'=>'a recording studio with instruments and warm stage lights',
        'recipe|pizza|cook|kitchen|restaurant|dinner'=>'a busy kitchen with colorful ingredients',
        'film|video|shoot|production|cinema|rehearsal|storyboard|documentary'=>'a film set with a camera and studio lighting',
        'workout|exercise|training|running|fitness'=>'a training studio with exercise equipment',
        'travel|trip|road|vacation|destination'=>'a scenic road with a hand-drawn travel map',
        'garden|flower|hike|mountain|forest'=>'a sunlit outdoor trail surrounded by greenery',
        'design|art|painting|photo|poster'=>'an artist’s studio with a work in progress',
        'code|software|robot|hardware|prototype'=>'a maker’s workbench with an unfinished prototype',
        'birthday|celebrate|party'=>'a celebration with colorful paper decorations',
        'project|launch|presentation|deadline'=>'a project room with a presentation board',
    ];
    foreach($themes as $words=>$scene)if(preg_match('~\b(?:'.$words.')\w*\b~iu',$text)===1)return $scene;
    return null;
}

function vp3_participant_creative_plan(string $style,?string $scene,int $previous): ?array
{
    if(!in_array($style,VP3_PARTICIPANT_IMAGE_STYLES,true))return null;
    if($style==='surprise'){
        $styles=$scene===null?['funny','serious']:['funny','serious','relevant'];
        $style=$styles[$previous%count($styles)];
    }
    if($style==='relevant'&&$scene===null)return null;
    $descriptions=[
        'funny'=>['a giant stack of oversized sticky notes','a tiny crew of paper penguins','a mischievous balloon animal'],
        'serious'=>['soft side light and a thoughtful composition','strong architectural framing and natural daylight','a quiet candid moment with cinematic depth'],
    ];
    $direction=match($style){
        'funny'=>'Make a playful, good-natured illustrated portrait featuring '.$descriptions['funny'][$previous%3].'.',
        'serious'=>'Make a polished editorial portrait with '.$descriptions['serious'][$previous%3].'.',
        'relevant'=>'Illustrate the subject taking part in a scene inspired by current activity.',
    };
    $title=match($style){'funny'=>'A little comic relief','serious'=>'An editorial portrait','relevant'=>'Inspired by your current activity'};
    return ['title'=>$title,'prompt'=>'Use the supplied portrait as the visual reference for the featured person. '.$direction.
        ($scene===null?'':' Set the scene in '.$scene.'.').' Keep the portrayal respectful. Make the result clearly creative artwork, without text or captions.',
        'size'=>'1024x1024','quality'=>'low','background'=>'opaque','count'=>1];
}
