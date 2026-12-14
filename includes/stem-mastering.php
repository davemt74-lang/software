<?php
declare(strict_types=1);
require_once __DIR__.'/stem-inspection.php';
require_once __DIR__.'/phone-transactions-v1.php';

require_once __DIR__.'/stem-revisions.php';
require_once __DIR__.'/stem-mix-versions.php';

const STEM_MASTER_PART=288000; // Six seconds of stereo 48 kHz PCM per transfer.
const STEM_MASTER_LIMIT=17280000;
function stem_master_check(bool $ok,int $status=422): void
{
    if(!$ok)throw new DomainException(match($status){
        403=>'This private review requires current artist and phone approval.',
        404=>'This review is unavailable.',
        409=>'This music, choice or review changed. Refresh and try again.',
        429=>'Finish or delete a pending review before sending more audio.',
        default=>'Invalid master review request.'
    },$status);
}

function stem_master_profile(PDO $pdo,array $ctx,string $goal): array
{
    // Use the same ownership, scope, pause and underperformance rules as
    // Adaptive Production. A stem-only choice never becomes a master edit.
    stem_master_check(in_array($goal,['natural','vocal','impact'],true));
    $votes=stem_soundbase_query($pdo,"SELECT review_id,winner FROM stem_master_reviews
        WHERE user_id=? AND workspace_id=? AND track_id=? AND phase='done' AND learning=1 AND goal=?
        ORDER BY created_at DESC,review_id DESC LIMIT 12",[...$ctx['scope'],$goal])->fetchAll(PDO::FETCH_ASSOC);
    $strength=[0,0,0];
    foreach($votes as $k=>$v)$strength[(int)$v['winner']]+=1/(1+$k*.25);
    $preferred=$votes?array_search(max($strength),$strength,true):1;
    $levels=[];$stamps=[];$count=0;
    foreach(['master','mix'] as $kind)foreach(['clip','peak'] as $issue){
        $p=stem_correction_proposal($pdo,$ctx,['base'=>$issue==='clip'?30:15,'role'=>'','source'=>$kind,'issue'=>$issue]);
        $stamps[]=$p['stamp'];
        if($p['count']){$levels[]=$p['amount']/10;$count+=$p['count'];}
    }
    return ['headroom'=>$levels?round(max(1.1,min(4,array_sum($levels)/count($levels))),2):1.2,
        'count'=>$count,'votes'=>count($votes),'preferred'=>$preferred,
        'density'=>$votes?round(($strength[2]-$strength[0])/array_sum($strength)*.17,3):0,
        'stamp'=>hash('sha256',json_encode([$ctx['revision'],$goal,$votes,$stamps],JSON_THROW_ON_ERROR))];
}

// Both ends bind to the same specific phone approval and current credentials.
// A new pairing or grant must not inherit the previous phone's recordings.
function stem_master_binding(PDO $pdo,array $d,int $now): ?string
{
    if($d['device_status']!=='approved'||(int)$d['expires_at']<=$now)return null;
    if(!vp3_phone_agent_device_owner_view_v1($pdo,$d)['enabled'])return null;
    $e=vp3_phone_agent_workspace_enrollment_v1($pdo,(int)$d['owner_user_id'],$d['id']);
    return hash('sha256',implode('/',[$d['id'],$d['token_hash'],$e['grant_id'],$e['owner_fingerprint']]));
}

function stem_master_devices(PDO $pdo,int $uid,int $now): array
{
    if(!function_exists('vp3_phone_agent_device_owner_view_v1')||!vp3_phone_agent_device_grants_ready_v1($pdo))return [];
    $devices=[];
    $rows=stem_soundbase_query($pdo,"SELECT * FROM vp3_phone_devices_v1 WHERE owner_user_id=? AND device_status='approved' AND expires_at>? ORDER BY device_name",[$uid,$now]);
    foreach($rows->fetchAll(PDO::FETCH_ASSOC) as $d){
        if($binding=stem_master_binding($pdo,$d,$now))$devices[$d['id']]=['id'=>$d['id'],'name'=>$d['device_name'],'binding'=>$binding];
    }
    return $devices;
}

function stem_master_expire(PDO $pdo,int $now,?int $owner=null): void
{
    // Also used by the existing phone worker on quiet sites.
    $filter="expires_at>0 AND expires_at<=? AND phase IN ('upload','open')";
    $rows=stem_soundbase_query($pdo,"SELECT review_id,goal FROM stem_master_reviews WHERE $filter".
        ($owner===null?'':' AND user_id=?').' ORDER BY expires_at LIMIT 6',$owner===null?[$now]:[$now,$owner]);
    foreach($rows->fetchAll(PDO::FETCH_ASSOC) as $r){
        $id=$r['review_id'];
        if($r['goal']==='passages'&&stem_version_close_partial($pdo,$id))continue;
        stem_soundbase_query($pdo,"DELETE FROM stem_master_reviews WHERE review_id=? AND $filter",[$id,$now]);
    }
}

function stem_master_summary(PDO $pdo,array $ctx,string $goal,int $now,mixed $offset=0): array
{
    stem_master_check(is_int($offset)&&$offset>=0&&$offset<=2147483647);
    $q=stem_soundbase_query($pdo,"SELECT review_id,source_hash,wav_digest,media_revision,device_id,goal,phase,created_at,expires_at,
        winner,learning,notes,start_frame,frames,blind_order FROM stem_master_reviews
        WHERE user_id=? AND workspace_id=? AND track_id=? AND goal NOT IN ('revision','passages') ORDER BY CASE WHEN phase='done' THEN 1 ELSE 0 END,created_at DESC,review_id DESC LIMIT 21 OFFSET $offset",$ctx['scope']);
    $reviews=[];
    foreach($q->fetchAll(PDO::FETCH_ASSOC) as $r){
        $r['current']=$r['media_revision']===$ctx['revision'];
        $r['notes']=json_decode($r['notes']??'[]',true);
        $r['phone']=$r['device_id']!==null;
        unset($r['device_id'],$r['media_revision']);
        $reviews[]=$r;
    }
    return ['reviews'=>array_slice($reviews,0,20),'offset'=>$offset,'more'=>count($reviews)>20,'profile'=>stem_master_profile($pdo,$ctx,$goal),
        'devices'=>array_values(stem_master_devices($pdo,$ctx['scope'][0],$now))];
}

function stem_master_part(array $r,mixed $variant,mixed $part): int
{
    stem_master_check(is_int($variant)&&$variant>=0&&$variant<strlen($r['blind_order'])&&is_int($part)&&$part>=0&&$part<60);
    $n=min(STEM_MASTER_PART,(int)$r['frames']-$part*STEM_MASTER_PART);
    stem_master_check($n>0);
    return $n*4;
}

function stem_master_create(PDO $pdo,array $ctx,array $in,int $now,bool $phone): array
{
    $goal=$in['goal']??'';
    stem_master_check(is_string($goal)&&($in['approved']??null)===true);
    $pair=$goal==='revision';
    if($pair){
        stem_master_check($phone);
        $edit=stem_revision_edit($pdo,$ctx,stem_revision_hex($in['edit']??null));
        $details=$edit['details'];
        stem_master_check(!$edit['undone']&&!(int)$edit['learning']&&$edit['media_revision']===$ctx['revision']&&
            !stem_revision_result($pdo,$edit['edit_id'])&&$details['after']===($in['source']??null)&&
            $details['from']===($in['from']??null)&&$details['frames']===($in['frames']??null),409);
        $profile=['stamp'=>$edit['receipt']];
    }else{
        $profile=stem_master_profile($pdo,$ctx,$goal);
        stem_master_check($profile['stamp']===($in['stamp']??null),409);
    }
    $id=bin2hex(random_bytes(16));$source=$in['source']??null;$from=$in['from']??null;$frames=$in['frames']??null;
    stem_master_check(is_string($source)&&preg_match('/^[a-f0-9]{64}$/D',$source)===1&&
        is_int($from)&&$from>=0&&is_int($frames)&&$frames>=19200&&$frames<=STEM_MASTER_LIMIT&&($pair||$from<=STEM_MASTER_LIMIT-$frames));
    $device=$binding=$winner=$digest=null;$phase='done';$expires=0;$order='012';$learn=0;
    if($phone){
        $device=$in['device']??null;
        stem_master_check(is_string($device));
        $binding=stem_master_devices($pdo,$ctx['scope'][0],$now)[$device]['binding']??null;
        stem_master_check($binding!==null&&$binding===($in['binding']??null),403);
        $quota=stem_soundbase_query($pdo,"SELECT COUNT(*) AS n,SUM(frames) AS total FROM stem_master_reviews WHERE user_id=? AND phase IN ('upload','open')",[$ctx['scope'][0]])->fetch(PDO::FETCH_ASSOC);
        stem_master_check((int)$quota['n']<6&&(int)$quota['total']+$frames<=STEM_MASTER_LIMIT*2,429);
        $phase='upload';$expires=$now+3600;$order=$pair?['01','10'][random_int(0,1)]:['012','021','102','120','201','210'][random_int(0,5)];
    }else{
        $winner=$in['winner']??null;
        $digest=$in['wav']??null;
        stem_master_check(is_string($digest)&&preg_match('/^[a-f0-9]{64}$/D',$digest)===1);
        stem_master_check(in_array($winner,[0,1,2],true)&&is_bool($in['learn']??null)&&$from===0);
        $learn=(int)$in['learn'];
    }
    stem_soundbase_query($pdo,'INSERT INTO stem_master_reviews
        (review_id,user_id,workspace_id,track_id,media_revision,source_hash,goal,device_id,binding,start_frame,frames,blind_order,
        phase,created_at,expires_at,profile_stamp,wav_digest,winner,learning) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)',
        [$id,...$ctx['scope'],$ctx['revision'],$source,$goal,$device,$binding,$from,$frames,$order,$phase,$now,$expires,$profile['stamp'],$digest,$winner,$learn]);
    if($phone&&($pair||isset($in['recipe']))){
        $mix=$pair?$details['after']:(isset($in['mix'])?stem_revision_hex($in['mix'],64):null);
        $recipe=$pair?null:stem_revision_hex($in['recipe'],64);
        stem_soundbase_query($pdo,'INSERT INTO stem_revision_links (review_id,edit_id,mix_key,recipe_hash) VALUES(?,?,?,?)',
            [$id,$edit['edit_id']??null,$mix,$recipe]);
    }
    return ['id'=>$id];
}

function stem_master_owner(PDO $pdo,array $user,array $in,?string $pcm=null): array
{
    $track=$in['track']??null;$action=$in['action']??null;$now=time();
    stem_master_check(is_int($track)&&$track>0&&is_string($action));
    $uid=(int)($user['id']??0);
    if($action!=='summary'&&$pdo->getAttribute(PDO::ATTR_DRIVER_NAME)!=='sqlite')
        stem_soundbase_query($pdo,'SELECT id FROM users WHERE id=? FOR UPDATE',[$uid])->fetchColumn();
    $ctx=stem_inspection_context($pdo,$user,$track);
    if(str_starts_with($action,'version_'))return stem_version_action($pdo,$ctx,$in,$now);
    if(is_string($action)&&str_starts_with($action,'revision_'))return stem_revision_action($pdo,$ctx,$in,$now);
    if(in_array($action,['summary','begin','approve'],true)){
        stem_master_expire($pdo,$now,$uid);
        stem_master_check($ctx['revision']===($in['revision']??null),409);
        if($action==='summary')return stem_master_summary($pdo,$ctx,(string)($in['goal']??''),$now,$in['offset']??0);
        return stem_master_create($pdo,$ctx,$in,$now,$action==='begin');
    }
    $id=$in['id']??null;
    stem_master_check(is_string($id)&&preg_match('/^[0-9a-f]{32}$/D',$id)===1);
    $r=stem_soundbase_query($pdo,'SELECT * FROM stem_master_reviews WHERE user_id=? AND workspace_id=? AND track_id=? AND review_id=?',
        [...$ctx['scope'],$id])->fetch(PDO::FETCH_ASSOC);
    stem_master_check((bool)$r,404);
    $pair=$r['goal']==='revision';
    if($action==='delete'){
        stem_master_check($r['goal']!=='passages'||$r['phase']!=='done',409);
        if($r['goal']==='passages'&&stem_version_close_partial($pdo,$id))return ['removed'=>true];
        foreach(stem_soundbase_query($pdo,'SELECT note_id FROM stem_revision_notes WHERE review_id=?',[$id])->fetchAll(PDO::FETCH_COLUMN) as $note)
            stem_revision_clear_transfers($pdo,$note);
        stem_soundbase_query($pdo,'DELETE FROM stem_master_reviews WHERE review_id=?',[$id]);
        return ['removed'=>true];
    }
    if($r['goal']==='passages')return stem_version_upload($pdo,$ctx,$r,$in,$pcm,$now);
    if($action==='learning'){
        stem_master_check(!$pair&&$r['phase']==='done'&&is_bool($in['enabled']??null)&&($in['was']??null)===(bool)$r['learning'],409);
        stem_soundbase_query($pdo,'UPDATE stem_master_reviews SET learning=? WHERE review_id=?',[(int)$in['enabled'],$id]);
        return ['changed'=>true];
    }
    stem_master_check($r['media_revision']===$ctx['revision']&&(int)$r['expires_at']>$now&&$r['phase']==='upload',409);
    $d=stem_soundbase_query($pdo,'SELECT * FROM vp3_phone_devices_v1 WHERE owner_user_id=? AND id=?',[$uid,$r['device_id']])->fetch(PDO::FETCH_ASSOC);
    stem_master_check($d&&$r['binding']===stem_master_binding($pdo,$d,$now),403);
    if($action==='put'){
        $n=stem_master_part($r,$in['variant']??null,$in['part']??null);
        stem_master_check($pcm!==null&&strlen($pcm)===$n&&($in['digest']??null)===hash('sha256',$pcm));
        $key=[$id,$in['variant'],$in['part']];
        $old=stem_soundbase_query($pdo,'SELECT digest FROM stem_master_blocks WHERE review_id=? AND variant=? AND part=?',$key)->fetchColumn();
        if($old!==false)stem_master_check($old===$in['digest'],409);
        else{
            $q=$pdo->prepare('INSERT INTO stem_master_blocks(review_id,variant,part,digest,pcm) VALUES (?,?,?,?,?)');
            foreach([...$key,$in['digest']] as $i=>$value)$q->bindValue($i+1,$value);
            $q->bindValue(5,$pcm,PDO::PARAM_LOB);$q->execute();
        }
        return ['stored'=>true];
    }
    stem_master_check($action==='send');
    if($pair){
        $linked=stem_soundbase_query($pdo,'SELECT edit_id FROM stem_revision_links WHERE review_id=?',[$id])->fetchColumn();
        $edit=stem_revision_edit($pdo,$ctx,(string)$linked);
        stem_master_check(!$edit['undone']&&$r['profile_stamp']===$edit['receipt'],409);
    }else stem_master_check($r['profile_stamp']===stem_master_profile($pdo,$ctx,$r['goal'])['stamp'],409);
    $sets=stem_soundbase_query($pdo,'SELECT variant,digest FROM stem_master_blocks WHERE review_id=? ORDER BY variant,part',[$id])->fetchAll(PDO::FETCH_ASSOC);
    $variants=$pair?2:3;
    stem_master_check(count($sets)===$variants*(int)ceil($r['frames']/STEM_MASTER_PART),409);
    $hashes=array_fill(0,$variants,'');
    foreach($sets as $item)$hashes[(int)$item['variant']].=$item['digest'];
    if($pair)foreach(['original','changed'] as $v=>$key)
        stem_master_check(hash('sha256',$hashes[$v])===$edit['details'][$key],409);
    if(count(array_unique($hashes))!==$variants)throw new DomainException('The passage has identical versions. Choose another passage.',422);
    $expiry=$now+86400;
    stem_soundbase_query($pdo,"UPDATE stem_master_reviews SET phase='open',expires_at=? WHERE review_id=?",[$expiry,$id]);
    $notice=vp3_phone_push_event_enqueue_v1($pdo,$d,['type'=>'mix_review','id'=>$id,'revision'=>1,'expires_epoch'=>$expiry],$now);
    return ['sent'=>true,'notice'=>!empty($notice)&&($notice['state']??'')!=='skipped'];
}

function stem_master_available(PDO $pdo,array $r,array $d,array $user,int $now): bool
{
    if((int)$user['id']!==(int)$r['user_id']||(int)$d['owner_user_id']!==(int)$r['user_id']||
        $r['device_id']!==$d['id']||$r['phase']!=='open'||(int)$r['expires_at']<=$now||
        !$r['binding']||$r['binding']!==stem_master_binding($pdo,$d,$now))return false;
    try{
        return stem_inspection_context($pdo,$user,(int)$r['track_id'])['revision']===$r['media_revision'];
    }catch(DomainException){return false;}
}

function stem_master_target(PDO $pdo,array $d,array $source,int $now): ?array
{
    $id=$source['id']??'';
    if(!is_string($id)||!preg_match('/^[a-f0-9]{32}$/D',$id)||($source['revision']??0)!==1)return null;
    $row=stem_soundbase_query($pdo,'SELECT * FROM stem_master_reviews WHERE review_id=? AND device_id=?',[$id,$d['id']])->fetch(PDO::FETCH_ASSOC);
    if(!$row)return null;
    try{$user=vp3_phone_agent_workspace_user_v1($pdo,(int)$d['owner_user_id']);}
    catch(RuntimeException){return null;}
    return stem_master_available($pdo,$row,$d,$user,$now)?['tab'=>'requests','mix_ref'=>$id]:null;
}

function stem_master_holder(PDO $pdo,array $scope,array $in): array
{
    $d=$scope['device'];$user=$scope['user'];$now=time();
    stem_master_check(!empty($scope['paired_access'])&&$d['id']===($in['device_id']??null)
        &&(int)$d['generation']===($in['generation']??null),403);
    $action=$in['action']??'';
    if($action==='inbox'){
        $rows=stem_soundbase_query($pdo,"SELECT * FROM stem_master_reviews WHERE user_id=? AND device_id=?
            AND phase='open' AND expires_at>? ORDER BY created_at DESC",[$user['id'],$d['id'],$now]);
        $list=[];
        foreach($rows->fetchAll(PDO::FETCH_ASSOC) as $r){
            if(stem_master_available($pdo,$r,$d,$user,$now))
                $list[]=['id'=>$r['review_id'],'from'=>(int)$r['start_frame'],'frames'=>(int)$r['frames'],
                    'created'=>(int)$r['created_at'],'expires'=>(int)$r['expires_at']]+
                    ($r['goal']==='passages'?['passages'=>stem_version_inbox($pdo,$r['review_id'])]:($r['goal']==='revision'?['pair'=>true]:[]));
        }
        return ['items'=>$list];
    }
    $id=$in['id']??'';
    stem_master_check(is_string($id)&&preg_match('/^[0-9a-f]{32}$/D',$id)===1);
    $r=stem_soundbase_query($pdo,'SELECT * FROM stem_master_reviews WHERE review_id=? AND device_id=?',[$id,$d['id']])->fetch(PDO::FETCH_ASSOC);
    if($r&&$r['goal']==='passages')return stem_version_holder($pdo,$r,$d,$user,$in,$now);
    $pair=$r&&$r['goal']==='revision';
    // Retry a lost acknowledgement only for the identical vote and current paired device.
    $retry=$pair&&$r['phase']==='done'&&$action==='vote';
    if($retry){
        stem_master_check((int)$r['user_id']===(int)$user['id']&&$r['binding']&&$r['binding']===stem_master_binding($pdo,$d,$now)&&
            stem_inspection_context($pdo,$user,(int)$r['track_id'])['revision']===$r['media_revision'],404);
    }else stem_master_check($r&&stem_master_available($pdo,$r,$d,$user,$now),404);
    if($action==='block'){
        $expected=stem_master_part($r,$in['slot']??null,$in['part']??null);
        $slot=$in['slot'];$variant=(int)$r['blind_order'][$slot];
        $part=stem_soundbase_query($pdo,'SELECT pcm,digest FROM stem_master_blocks WHERE review_id=? AND variant=? AND part=?',
            [$id,$variant,$in['part']])->fetch(PDO::FETCH_ASSOC);
        stem_master_check($part&&strlen($part['pcm'])===$expected&&hash('sha256',$part['pcm'])===$part['digest'],409);
        stem_soundbase_query($pdo,'UPDATE stem_master_blocks SET delivered=1 WHERE review_id=? AND variant=? AND part=?',
            [$id,$variant,$in['part']]);
        return $part;
    }
    stem_master_check($action==='vote'&&in_array($in['slot']??null,$pair?[0,1,2,3]:[0,1,2],true)&&($in['confirmed']??null)===true);
    $count=stem_soundbase_query($pdo,'SELECT COUNT(*) FROM stem_master_blocks WHERE review_id=? AND delivered=1',[$id])->fetchColumn();
    stem_master_check($retry||(int)$count===($pair?2:3)*(int)ceil($r['frames']/STEM_MASTER_PART),409);
    $notes=$in['notes']??null;
    stem_master_check(is_array($notes)&&array_is_list($notes)&&count($notes)<=12);
    $saved=[];
    foreach($notes as $note){
        $slot=$note['slot']??null;$time=$note['ms']??null;$text=$note['text']??null;
        stem_master_check(in_array($slot,$pair?[0,1]:[0,1,2],true)&&is_string($text)&&trim($text)!==''&&mb_strlen($text)<=400&&
            is_int($time)&&$time>=0&&$time<=ceil($r['frames']/48));
        $saved[]=['variant'=>(int)$r['blind_order'][$slot],'ms'=>$time+(int)round($r['start_frame']/48),'text'=>trim($text)];
    }
    // The paired device can review, never train or authorize an export.
    $winner=$pair&&$in['slot']>=2?$in['slot']:(int)$r['blind_order'][$in['slot']];
    $encoded=json_encode($saved,JSON_THROW_ON_ERROR);
    if($retry){
        stem_master_check($winner===(int)$r['winner']&&$encoded===$r['notes'],409);
        return ['winner'=>$winner,'order'=>$r['blind_order']];
    }
    $changed=stem_soundbase_query($pdo,"UPDATE stem_master_reviews SET winner=?,notes=?,phase='done',expires_at=0,binding=?
        WHERE review_id=? AND phase='open'",[$winner,$encoded,$pair?$r['binding']:null,$id]);
    stem_master_check($changed->rowCount()===1,409);
    stem_soundbase_query($pdo,'DELETE FROM stem_master_blocks WHERE review_id=?',[$id]);
    return ['winner'=>$winner,'order'=>$r['blind_order']];
}
