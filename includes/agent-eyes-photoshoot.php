<?php
declare(strict_types=1);

function vp3_shoot_install(PDO $db): void
{
    $db->exec("CREATE TABLE IF NOT EXISTS vp3_eyes_account_looks (
        owner_id BIGINT NOT NULL, agent_id BIGINT NOT NULL, chat_id BIGINT NOT NULL,
        participant_id BIGINT UNSIGNED NOT NULL, visual_revision CHAR(32) NOT NULL,
        revision CHAR(32) NOT NULL, photo MEDIUMBLOB NULL,
        PRIMARY KEY(owner_id,agent_id,chat_id,participant_id),
        FOREIGN KEY(participant_id) REFERENCES studio_participants(id) ON DELETE CASCADE
    )");
    $db->exec("CREATE TABLE IF NOT EXISTS vp3_eyes_photoshoot (
        owner_id BIGINT NOT NULL, agent_id BIGINT NOT NULL, chat_id BIGINT NOT NULL, device CHAR(36) NOT NULL,
        mode VARCHAR(12) NOT NULL DEFAULT 'off', subject VARCHAR(120) NOT NULL DEFAULT '',
        minutes INTEGER NOT NULL DEFAULT 60, preference VARCHAR(400) NOT NULL DEFAULT '',
        revision INTEGER NOT NULL DEFAULT 0, next_at BIGINT NOT NULL DEFAULT 0,
        ticket CHAR(36) NOT NULL DEFAULT '', phase VARCHAR(16) NOT NULL DEFAULT '', expires BIGINT NOT NULL DEFAULT 0,
        proactive INTEGER NOT NULL DEFAULT 0, sources VARCHAR(2200) NOT NULL DEFAULT '', baseline_subject VARCHAR(120) NOT NULL DEFAULT '', draft VARCHAR(700) NOT NULL DEFAULT '',
        PRIMARY KEY(owner_id,agent_id,chat_id,device)
    )");
}

function vp3_shoot_query(PDO $db,string $sql,array $args): PDOStatement
{
    $q=$db->prepare($sql);$q->execute($args);return $q;
}

function vp3_shoot_uuid(mixed $id): bool
{
    return is_string($id)&&preg_match('/\A[a-f0-9]{8}-(?:[a-f0-9]{4}-){3}[a-f0-9]{12}\z/D',$id)===1;
}

function vp3_shoot_settings(array $r): array
{
    return ['mode'=>$r['mode'],'subject'=>$r['subject'],'minutes'=>(int)$r['minutes'],
        'preference'=>$r['preference'],'revision'=>(int)$r['revision']];
}

function vp3_shoot_image(mixed $image): string
{
    if(!is_string($image)||strlen($image)>400000||!str_starts_with($image,'data:image/jpeg;base64,'))
        throw new RuntimeException('Take a fresh JPEG photo.',422);
    $bytes=base64_decode(substr($image,23),true);
    $size=is_string($bytes)?@getimagesizefromstring($bytes):false;
    if(!$size||!str_ends_with($bytes,"\xff\xd9")||$size[2]!==IMAGETYPE_JPEG||min($size[0],$size[1])<32||max($size[0],$size[1])>1024)
        throw new RuntimeException('The photo could not be read.',422);
    return $image;
}

function vp3_shoot_decision(string $answer,bool $planning): array
{
    $r=json_decode(trim($answer),true);
    $choices=$planning?['skip','ask','capture','offer_shoot']:['quiet','say'];
    if(!is_array($r)||!in_array($r['action']??null,$choices,true)||!is_string($r['message']??null))
        throw new RuntimeException('The camera model returned an unreadable decision. Try again.',502);
    $message=trim($r['message']);
    if(in_array($r['action'],['ask','say','offer_shoot'],true)&&($message===''||mb_strlen($message)>700))
        throw new RuntimeException('The camera model returned an incomplete response.',502);
    return ['action'=>$r['action'],'message'=>in_array($r['action'],['ask','say','offer_shoot'],true)?$message:''];
}

function vp3_shoot_policy(PDO $db,array $user,int $agent,int $chat,bool $required): array
{
    $policy=vp3_initiative_policy_v1($user,$agent);
    if(empty($policy['enabled'])||(int)($policy['conversation_id']??0)!==$chat){
        if($required)throw new RuntimeException('Enable Initiative for this Chat to use proactive photos.',409);
        return [];
    }
    vp3_initiative_access_v1($db,$user,$policy);
    return $policy;
}

function vp3_shoot_subject_current(PDO $db,array $key,array $row): void
{
    $subjects=[$row['baseline_subject']];
    if(!empty($row['proactive'])&&$row['mode']==='occasional')$subjects[]=$row['subject'];
    foreach(array_unique($subjects) as $subject){
        if(!str_starts_with($subject,'profile:'))continue;
        [, $id,$revision]=explode(':',$subject);
        $q=vp3_shoot_query($db,'SELECT local_visual_consent_revision FROM studio_participants WHERE owner_user_id=? AND id=? AND is_active=1 AND local_visual_consent=1',[$key[0],$id]);
        $version=explode(':',$subject)[3]??'';
        if($version!==''&&(vp3_shoot_account_reference($db,$key,$subject)['revision']??'')!==$version)
            throw new RuntimeException('The account comparison changed. Take a new photo.',409);
        if($q->fetchColumn()!==$revision)throw new RuntimeException('The participant’s camera permission changed.',409);
    }
}

function vp3_shoot_sources_current(PDO $db,array $user,array $key,array $row): void
{
    $pins=json_decode($row['sources']?:'[]',true,8,JSON_THROW_ON_ERROR);
    if(!$pins)return;
    $policy=vp3_shoot_policy($db,$user,$key[1],$key[2],true);
    $current=vp3_visual_finding($db,$user,$policy,new DateTimeImmutable('now'),array_keys($pins));
    foreach($pins as $ref=>$revision){
        if(($current[$ref]['revision']??null)!==$revision)throw new RuntimeException('The source for this camera decision changed.',409);
    }
}

function vp3_shoot_looks(PDO $db,array $key): array
{
    $q=vp3_shoot_query($db,'SELECT l.participant_id,l.revision,l.visual_revision,l.photo IS NOT NULL AS saved,p.display_name
        FROM vp3_eyes_account_looks l JOIN studio_participants p ON p.id=l.participant_id AND p.owner_user_id=l.owner_id
        WHERE l.owner_id=? AND l.agent_id=? AND l.chat_id=? AND p.is_active=1 AND p.local_visual_consent=1
        AND HEX(l.visual_revision)=HEX(p.local_visual_consent_revision) ORDER BY p.display_name,l.participant_id',array_slice($key,0,3));
    $out=[];
    foreach($q as $row)$out[]=['subject'=>'profile:'.$row['participant_id'].':'.$row['visual_revision'],
        'revision'=>$row['revision'],'saved'=>(bool)$row['saved'],'name'=>$row['display_name']];
    return $out;
}

function vp3_shoot_account_change(PDO $db,array $key,array $in,bool $save): array
{
    $subject=$in['subject']??'';
    if(!is_string($subject)||!preg_match('/\Aprofile:([1-9]\d{0,15}):([a-f0-9]{32})\z/D',$subject,$parts))
        throw new RuntimeException('Choose the recognized participant for this look.',422);
    $expected=$in['expected_look']??null;
    if(!is_string($expected)||($expected!==''&&!preg_match('/\A[a-f0-9]{32}\z/D',$expected)))
        throw new RuntimeException('Refresh saved looks and try again.',409);
    $image=$save?base64_decode(substr(vp3_shoot_image($in['image']??''),23),true):null;
    $scope=[...array_slice($key,0,3),(int)$parts[1]];
    $lock=$db->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql'?' FOR UPDATE':'';
    $where='owner_id=? AND agent_id=? AND chat_id=? AND participant_id=?';
    $db->beginTransaction();
    try{
        $visual=vp3_shoot_query($db,'SELECT local_visual_consent_revision FROM studio_participants WHERE owner_user_id=? AND id=? AND is_active=1 AND local_visual_consent=1'.$lock,[$key[0],$parts[1]])->fetchColumn();
        if($visual!==$parts[2])throw new RuntimeException('Participant permission changed.',409);
        $row=vp3_shoot_query($db,"SELECT revision,visual_revision FROM vp3_eyes_account_looks WHERE $where".$lock,$scope)->fetch(PDO::FETCH_ASSOC);
        $current=$row&&$row['visual_revision']===$visual?$row['revision']:'';
        if($expected!==$current)throw new RuntimeException('This account look changed on another device. Review it again.',409);
        $changes=[$visual,bin2hex(random_bytes(16)),$image,...$scope];
        if($row)vp3_shoot_query($db,"UPDATE vp3_eyes_account_looks SET visual_revision=?,revision=?,photo=? WHERE $where",$changes);
        elseif($save)vp3_shoot_query($db,'INSERT INTO vp3_eyes_account_looks(visual_revision,revision,photo,owner_id,agent_id,chat_id,participant_id) VALUES(?,?,?,?,?,?,?)',$changes);
        $db->commit();
    }catch(Throwable $error){if($db->inTransaction())$db->rollBack();throw $error;}
    return ['looks'=>vp3_shoot_looks($db,$key)];
}

function vp3_shoot_account_reference(PDO $db,array $key,string $subject,bool $withPixels=false): ?array
{
    $parts=explode(':',$subject);
    if(count($parts)<3||$parts[0]!=='profile'||!ctype_digit($parts[1])||!preg_match('/\A[a-f0-9]{32}\z/D',$parts[2]))return null;
    $lock=$db->inTransaction()&&$db->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql'?' FOR UPDATE':'';
    $fields=$withPixels?'l.revision,l.photo':'l.revision';
    $r=vp3_shoot_query($db,"SELECT $fields FROM vp3_eyes_account_looks l JOIN studio_participants p ON p.id=l.participant_id AND p.owner_user_id=l.owner_id
        WHERE l.owner_id=? AND l.agent_id=? AND l.chat_id=? AND l.participant_id=? AND l.visual_revision=? AND l.photo IS NOT NULL
        AND p.is_active=1 AND p.local_visual_consent=1 AND HEX(p.local_visual_consent_revision)=HEX(l.visual_revision)".$lock,
        [...array_slice($key,0,3),$parts[1],$parts[2]])->fetch(PDO::FETCH_ASSOC);
    return $r?:null;
}

function vp3_shoot_guided_images(array $input): array
{
    $shots=$input['shots']??null;
    if(!is_array($shots)||!array_is_list($shots)||count($shots)<1||count($shots)>3
        ||!in_array($input['guided']??null,['coach','compare','finish'],true)
        ||!is_string($input['question']??null)||trim($input['question'])===''||mb_strlen($input['question'])>400
        ||($input['guided']==='compare'&&count($shots)<2))
        throw new RuntimeException('Choose a goal and one to three shots from this shoot.',422);
    return array_map('vp3_shoot_image',$shots);
}

function vp3_shoot_guided_decision(string $answer,int $count,string $stage): array
{
    $decision=json_decode(trim($answer),true);
    $best=$decision['best_shot']??null;
    $next=$decision['next']??null;
    $message=$decision['message']??null;
    if(!is_int($best)||$best<1||$best>$count||!in_array($next,['adjust','finish'],true)
        ||!is_string($message)||trim($message)===''||mb_strlen($message)>700)
        throw new RuntimeException('The model could not compare these shots. Try again.',502);
    return ['action'=>$stage==='finish'?'say':'guide','message'=>trim($message),'best_shot'=>$best,'next'=>$next];
}

function vp3_shoot_feedback(PDO $db,array $key,array $input): array
{
    $id=$input['message_id']??null;
    $vote=$input['vote']??null;
    $note=$input['note']??null;
    if(!is_int($id)||$id<1||(!in_array($vote,['useful','less'],true)&&$vote!==null)
        ||($note!==null&&(!is_string($note)||mb_strlen($note)>400))||($note===null&&$vote===null))
        throw new RuntimeException('Choose feedback for this result.',422);
    $db->beginTransaction();
    try{
        $lock=$db->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql'?' FOR UPDATE':'';
        $meta=vp3_shoot_query($db,"SELECT context_json FROM chat_messages WHERE id=? AND conversation_id=? AND role='assistant'".$lock,[$id,$key[2]])->fetchColumn();
        $context=json_decode((string)$meta,true);
        if(($context['source']??'')!=='agent_eyes_photoshoot'||($context['kind']??'')!=='result'
            ||($context['agent_id']??null)!==$key[1]||($context['owner_id']??null)!==$key[0])
            throw new RuntimeException('Open the photographer result in its original private Chat.',409);
        if($vote!==null)$context['vote']=$vote;
        if($note!==null)$context['preference']=trim($note);
        vp3_shoot_query($db,'UPDATE chat_messages SET context_json=? WHERE conversation_id=? AND id=?',[json_encode($context,JSON_THROW_ON_ERROR),$key[2],$id]);
        $db->commit();
        return ['vote'=>$context['vote']??null,'preference'=>$context['preference']??''];
    }catch(Throwable $error){if($db->inTransaction())$db->rollBack();throw $error;}
}

function vp3_shoot_learned_feedback(PDO $db,array $key): array
{
    $json="CASE WHEN JSON_VALID(context_json) THEN context_json ELSE '{}' END";
    $rows=vp3_shoot_query($db,"SELECT message,context_json FROM chat_messages WHERE conversation_id=? AND role='assistant'
        AND JSON_EXTRACT($json,'$.source')=? AND CAST(JSON_EXTRACT($json,'$.owner_id') AS SIGNED)=? AND CAST(JSON_EXTRACT($json,'$.agent_id') AS SIGNED)=?
        AND (JSON_EXTRACT($json,'$.vote') IS NOT NULL OR JSON_EXTRACT($json,'$.preference') IS NOT NULL) ORDER BY id DESC LIMIT 5",
        [$key[2],'agent_eyes_photoshoot',$key[0],$key[1]]);
    $out=[];
    foreach($rows as $row){
        $ctx=json_decode($row['context_json'],true);
        $out[]=['observation'=>mb_substr($row['message'],0,400),'rating'=>$ctx['vote']??null,'stated_preference'=>$ctx['preference']??''];
    }
    return $out;
}

function vp3_shoot_model(PDO $db,array $user,array $key,array $row,array $input,bool $planning,Closure $guard): array
{
    [$owner,$agent,$chat]=$key;
    $auto=(bool)$row['proactive'];
    $policy=vp3_shoot_policy($db,$user,$agent,$chat,$auto);
    if($auto&&$policy&&vp3_visual_chat_waiting_for_owner_v1($db,$user,$policy))return ['action'=>$planning?'skip':'quiet','message'=>''];
    $findings=[];$pins=[];
    if($policy){
        foreach(array_slice(vp3_visual_finding($db,$user,$policy,new DateTimeImmutable('now')),0,3) as $f){
            $pins[$f['ref']]=$f['revision'];
            $findings[]=['source'=>$f['origin'],'finding'=>$f['subject']];
        }
    }
    vp3_shoot_query($db,'UPDATE vp3_eyes_photoshoot SET sources=? WHERE owner_id=? AND agent_id=? AND chat_id=? AND device=? AND ticket=? AND revision=? AND phase=?',
        [json_encode($pins,JSON_THROW_ON_ERROR),...$key,$row['ticket'],$row['revision'],$planning?'planning':'analyzing']);
    $images=[];
    $guided=$planning?null:($input['guided']??null);
    if($guided!==null){
        $images=vp3_shoot_guided_images($input);
    }elseif(!$planning){
        $images[]=vp3_shoot_image($input['image']??null);
        if(!empty($input['reference']))$images[]=vp3_shoot_image($input['reference']);
        elseif(count(explode(':',$row['baseline_subject']))===4){
            $reference=vp3_shoot_account_reference($db,$key,$row['baseline_subject'],true);
            if(!$reference||!str_ends_with($row['baseline_subject'],':'.$reference['revision']))throw new RuntimeException('The account comparison changed.',409);
            $images[]='data:image/jpeg;base64,'.base64_encode($reference['photo']);
        }
    }
    $packet=['stage'=>$planning?'before capture':'after capture','mode'=>$row['mode'],'initiated_by'=>$auto?'agent':'user',
        'preference'=>$row['preference'],'user_request'=>mb_substr((string)($input['question']??''),0,400),
        'top_of_mind_and_specialists'=>$findings,'local_hour'=>max(0,min(23,(int)($input['hour']??12))),
        'photographer_feedback'=>vp3_shoot_learned_feedback($db,$key),
        'has_comparison'=>$guided===null&&count($images)===2];
    $q=vp3_shoot_query($db,"SELECT MAX(created_at) FROM chat_messages WHERE conversation_id=? AND user_id=? AND role='user'",[$chat,$owner]);
    if($guided!==null)$packet['guided_shoot']=['stage'=>$guided,'shot_numbers'=>range(1,count($images))];
    $last=$q->fetchColumn();$packet['minutes_since_owner_message']=$last?max(0,intdiv(time()-(int)strtotime($last.' UTC'),60)):null;
    $packet['camera_opportunity']=in_array($input['opportunity']??'', ['ongoing camera visit','first eligible glance this visit'],true)?$input['opportunity']:'requested session';
    $recent=vp3_shoot_query($db,"SELECT message FROM chat_messages WHERE conversation_id=? AND role='assistant' AND JSON_EXTRACT(CASE WHEN JSON_VALID(context_json) THEN context_json ELSE '{}' END,'$.source')=? AND created_at>=? ORDER BY id DESC LIMIT 2",
        [$chat,'agent_eyes_photoshoot',gmdate('Y-m-d H:i:s',time()-86400)]);
    $packet['recent_photographer_comments']=array_map(static fn($text)=>mb_substr($text,0,400),$recent->fetchAll(PDO::FETCH_COLUMN));
    $guard();
    $call=static fn()=>ai_generate_chat_response(json_encode($packet,JSON_THROW_ON_ERROR),[],[],$user,'main_ai',
        ['surface'=>'eyes_photographer','before_camera_dispatch'=>$guard,'guided'=>$guided!==null],$images);
    $result=ai_v100_with_service_context(['service'=>$auto?'initiative':'conversation','stage'=>$planning?'camera_decision':'photo_observation',
        'agent_id'=>$agent,'conversation_id'=>$chat,'background'=>$auto,'job_key'=>'eyes:'.$row['ticket'].':'.($planning?'plan':'look')],$call);
    if(empty($result['ok']))throw new RuntimeException('Camera reasoning is unavailable. Check the AI service, vision model and allowance.',503);
    $answer=(string)($result['answer']??'');
    return $guided!==null?vp3_shoot_guided_decision($answer,count($images),$guided):vp3_shoot_decision($answer,$planning);
}

function vp3_shoot_action(PDO $db,array $key,array $in,Closure $model,Closure $access): array
{
    $where='owner_id=? AND agent_id=? AND chat_id=? AND device=?';
    $read=static fn()=>vp3_shoot_query($db,"SELECT * FROM vp3_eyes_photoshoot WHERE $where",$key)->fetch(PDO::FETCH_ASSOC);
    $action=$in['action']??'';$ticket=$in['ticket']??'';$now=time();
    $access(false);
    $row=$read();
    if(!$row){
        $prefix=$db->getAttribute(PDO::ATTR_DRIVER_NAME)==='sqlite'?'INSERT OR IGNORE':'INSERT IGNORE';
        vp3_shoot_query($db,"$prefix INTO vp3_eyes_photoshoot(owner_id,agent_id,chat_id,device) VALUES(?,?,?,?)",$key);
        $row=$read();
    }
    if($action==='state')return vp3_shoot_settings($row)+['looks'=>vp3_shoot_looks($db,$key)];
    $revision=$in['revision']??null;
    $write=static function(string $set,array $values,string $condition='',array $params=[])use($db,$where,$key,$revision):bool{
        return vp3_shoot_query($db,"UPDATE vp3_eyes_photoshoot SET $set WHERE $where AND revision=? $condition",
            array_merge($values,$key,[$revision],$params))->rowCount()===1;
    };
    $stale=static fn()=>new RuntimeException('This camera session changed. Reopen the photoshoot.',409);
    if($revision!==(int)$row['revision'])throw $stale();
    if(in_array($action,['remember_account','forget_account'],true))return vp3_shoot_account_change($db,$key,$in,$action==='remember_account');
    if($action==='feedback')return vp3_shoot_feedback($db,$key,$in);
    if($action==='settings'){
        $mode=$in['mode']??'';$subject=$in['subject']??'';$minutes=$in['minutes']??0;
        if(!in_array($mode,['off','ask','occasional'],true)||!in_array($minutes,[15,30,60,120],true)
            ||!is_string($subject)||strlen($subject)>120||($mode==='occasional'&&!preg_match('/\A(?:profile:[1-9]\d*:[a-f0-9]{32}|visit:[a-zA-Z0-9:_-]{1,110})\z/',$subject)))
            throw new RuntimeException('Choose a mode and a single person for occasional photos.',422);
        if(!$write("mode=?,subject=?,minutes=?,preference=?,revision=revision+1,phase='',draft='',sources='',baseline_subject='',ticket=''",[$mode,$subject,$minutes,mb_substr((string)($in['preference']??''),0,400)]))throw $stale();
        return vp3_shoot_settings($read());
    }
    if(!vp3_shoot_uuid($ticket))throw $stale();
    if($action==='cancel'){
        $write("phase='',draft='',expires=0,ticket=?",[$ticket],"AND (ticket=? OR phase='')",[$ticket]);return [];
    }
    if(in_array($action,['manual','plan'],true)){
        $auto=$action==='plan';
        if($auto){
            if($row['mode']==='off'||(int)$row['next_at']>$now)return ['action'=>'skip'];
            $access(true);
            vp3_shoot_subject_current($db,$key,array_replace($row,['proactive'=>1,'baseline_subject'=>'']));
        }
        $condition="AND (phase='' OR expires<=?) AND ticket<>?".($auto?" AND next_at<=? AND mode<>'off'":'');
        $params=$auto?[$now,$ticket,$now]:[$now,$ticket];
        $phase=$auto?'planning':'ready';
        if(!$write('ticket=?,phase=?,expires=?,proactive=?,baseline_subject=\'\',sources=\'\',draft=\'\''.($auto?',next_at=?':''),
            array_merge([$ticket,$phase,$now+180,(int)$auto],$auto?[$now+60*(int)$row['minutes']]:[]),$condition,$params)){
            if($auto)return ['action'=>'skip'];throw $stale();
        }
        if(!$auto)return ['action'=>'ready'];
    }elseif($action==='approve'){
        if(!$write("phase='ready',proactive=?",[$row['phase']==='guided_offered'?0:(int)$row['proactive']],"AND ticket=? AND phase IN ('offered','guided_offered') AND expires>?",[$ticket,$now]))throw $stale();
        return ['action'=>'ready'];
    }elseif($action==='analyze'){
        $baseline=$in['baseline_subject']??'';
        if(!is_string($baseline)||($baseline!==''&&(!preg_match('/\Aprofile:[1-9]\d{0,15}:[a-f0-9]{32}\z/D',$baseline)||empty($in['reference']))))
            throw new RuntimeException('Review the comparison photo again.',422);
        if($baseline===''&&empty($in['reference'])&&is_string($in['account_subject']??null)
            &&preg_match('/\Aprofile:[1-9]\d{0,15}:[a-f0-9]{32}\z/D',$in['account_subject'])){
            $reference=vp3_shoot_account_reference($db,$key,$in['account_subject']);
            if($reference)$baseline=$in['account_subject'].':'.$reference['revision'];
        }
        if(isset($in['guided'])){
            if(!empty($row['proactive'])||!empty($in['reference'])||!empty($in['account_subject'])||$baseline!=='')throw $stale();
            $subject=$in['subject']??'';
            if(!is_string($subject)||!preg_match('/\A(?:profile:[1-9]\d{0,15}:[a-f0-9]{32}|visit:[a-zA-Z0-9:_-]{1,110})\z/D',$subject))
                throw new RuntimeException('Frame the same person for each shot.',422);
            $baseline=$subject;
        }
        if(!$write("phase='analyzing',expires=?,baseline_subject=?",[$now+180,$baseline],"AND ticket=? AND phase='ready' AND expires>?",[$ticket,$now]))throw $stale();
    }elseif($action==='publish'){
        $db->beginTransaction();
        try{
            if(!$write("phase='publishing'",[],"AND ticket=? AND phase IN ('reply','invitation','guided_invite') AND expires>?",[$ticket,$now]))throw $stale();
            $r=$read();$access((bool)$r['proactive'],$r);
            vp3_shoot_subject_current($db,$key,$r);
            $offered=$row['phase']!=='reply';
            $context=['source'=>'agent_eyes_photoshoot','kind'=>$offered?'invitation':'result','owner_id'=>$key[0],'agent_id'=>$key[1]];
            vp3_shoot_query($db,"INSERT INTO chat_messages(conversation_id,user_id,role,message,context_json,created_at) VALUES(?,NULL,'assistant',?,?,?)",
                [$key[2],$r['draft'],json_encode($context,JSON_THROW_ON_ERROR),gmdate('Y-m-d H:i:s')]);
            $messageId=(int)$db->lastInsertId();
            vp3_shoot_query($db,'UPDATE chat_conversations SET updated_at=? WHERE id=? AND user_id=?',[gmdate('Y-m-d H:i:s'),$key[2],$key[0]]);
            $write("phase=?,draft=''",[$row['phase']==='guided_invite'?'guided_offered':($offered?'offered':'')]);
            $db->commit();return ['action'=>$offered?'offered':'posted','message_id'=>$messageId];
        }catch(Throwable $error){if($db->inTransaction())$db->rollBack();throw $error;}
    }else throw new RuntimeException('Unknown photoshoot action.',422);
    $row=$read();$planning=$action==='plan';$phase=$planning?'planning':'analyzing';
    $guard=static function()use($db,$key,$read,$ticket,$phase,$revision,$access,$stale):bool{
        $r=$read();if($r['ticket']!==$ticket||$r['phase']!==$phase||(int)$r['expires']<=time()||(int)$r['revision']!==$revision)throw $stale();
        $access((bool)$r['proactive'],$r);vp3_shoot_subject_current($db,$key,$r);return true;
    };
    try{
        $guard();$out=$model($row,$in,$planning,$guard);$guard();
        $next=match($out['action']){'capture'=>$row['mode']==='occasional'?'ready':'invitation','ask'=>'invitation','offer_shoot'=>'guided_invite','say'=>'reply',default=>''};
        $message=$out['message'];if($next==='invitation'&&$message==='')$message='May I take a photo for a camera check?';
        if(!$write('phase=?,draft=?,expires=?',[$next,$message,time()+120],'AND ticket=? AND phase=?',[$ticket,$phase]))throw $stale();
        return ['action'=>$next?:($out['action']==='guide'?'guide':'quiet'),'message'=>$message]+array_intersect_key($out,['best_shot'=>true,'next'=>true]);
    }catch(Throwable $error){$write("phase='',draft=''",[],'AND ticket=? AND phase=?',[$ticket,$phase]);throw $error;}
}
