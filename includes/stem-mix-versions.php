<?php
declare(strict_types=1);

// Private mix versions share the artist lock, access checks and bounded phone transport of mastering.
function stem_version_row(PDO $p,array $ctx,string $id): array
{
    $row=stem_soundbase_query($p,'SELECT * FROM stem_mix_versions WHERE version_id=? AND user_id=? AND workspace_id=? AND track_id=?',
        [$id,...$ctx['scope']])->fetch(PDO::FETCH_ASSOC);
    stem_master_check((bool)$row,404);
    $row['selection']=json_decode($row['selection'],true,12,JSON_THROW_ON_ERROR);
    $row['sealed']=$row['sealed']===null?null:json_decode($row['sealed'],true,12,JSON_THROW_ON_ERROR);
    return $row;
}
function stem_version_scope(PDO $p,array $ctx,string $id): array
{
    $v=stem_version_row($p,$ctx,$id);
    stem_master_check($v['media_revision']===$ctx['revision'],409);
    return $v;
}
function stem_version_checkpoint(PDO $p,array $ctx,mixed $id): string
{
    stem_master_check(is_int($id)&&$id>0);
    $data=stem_soundbase_query($p,'SELECT mix_json FROM stem_mix_saves WHERE id=? AND user_id=? AND track_id=?',
        [$id,$ctx['scope'][0],$ctx['scope'][2]])->fetchColumn();
    if(!is_string($data))throw new DomainException('A saved mix is missing. Restore it or start a separate draft.',409);
    return hash('sha256',$data);
}
function stem_version_verify(PDO $p,array $ctx,array $v,bool $notes=true): void
{
    if($v['sealed']){
        foreach(['before','after'] as $key)
            if(stem_version_checkpoint($p,$ctx,$v['sealed'][$key])!==$v['sealed'][$key.'Digest'])
                throw new DomainException('The saved mix changed. Start a separate draft.',409);
    }
    if(!$notes)return;
    $fresh=stem_revision_list($p,$ctx);
    stem_master_check($v['preference_hash']===$fresh['stamp'],409);
    $items=array_column($fresh['items'],null,'note_id');
    foreach($v['selection'] as $n)if($n['keep']){
        $a=$items[$n['note']]??null;
        stem_master_check($a&&$a['state']==='open'&&(int)$a['version']===$n['version']&&$n['aligned']&&$n['moves'],409);
    }
}
function stem_version_selection(array $ctx,array $in,array $items): array
{
    $rows=$in['rows']??null;
    stem_master_check(is_array($rows)&&array_is_list($rows)&&count($rows)>0&&count($rows)<=200);
    $known=array_column($items,null,'note_id');$result=[];
    foreach($rows as $r){
        $note=stem_revision_hex($r['note']??null);$a=$known[$note]??null;
        stem_master_check(!isset($result[$note])&&$a&&$a['state']==='open'&&(int)$a['version']===($r['version']??null),409);
        $start=$r['start']??null;$end=$r['end']??null;$keep=$r['keep']??null;$aligned=$r['aligned']??null;
        stem_master_check(is_bool($keep)&&is_bool($aligned)&&is_int($start)&&is_int($end)&&$start>=0&&
            $end<=86400000&&$end-$start>=120&&$end-$start<=8000);
        $moves=$r['moves']??null;
        stem_master_check(is_array($moves)&&array_is_list($moves)&&count($moves)<=8);
        $seen=[];
        foreach($moves as $move){
            stem_master_check(is_array($move)&&array_is_list($move)&&count($move)===3);
            [$id,$key,$amount]=$move;
            stem_master_check(is_int($id)&&isset($ctx['keys']['stem-'.$id])&&in_array($key,['pan','volume'],true)&&
                is_int($amount)&&$amount!==0&&abs($amount)<=($key==='volume'?60:50)&&!isset($seen[$id.$key]));
            $seen[$id.$key]=true;
        }
        $version=(int)$a['version'];
        $result[$note]=compact('note','version','start','end','keep','aligned','moves');
    }
    return array_values($result);
}
function stem_version_save(PDO $p,array $ctx,array $in,string $id,int $now): array
{
    $title=$in['title']??null;$gen=$in['generation']??null;
    $base=stem_revision_hex($in['base']??null,64);
    $fresh=stem_revision_list($p,$ctx);
    stem_master_check($fresh['stamp']===($in['stamp']??null),409);
    stem_master_check(is_string($title)&&trim($title)!==''&&mb_strlen($title)<=80&&is_int($gen)&&$gen>=0);
    $selection=stem_version_selection($ctx,$in,$fresh['items']);
    $cursor=$in['cursor']??0;
    stem_master_check(is_int($cursor)&&$cursor>=0&&$cursor<count($selection));
    $json=json_encode($selection,JSON_THROW_ON_ERROR);
    stem_master_check(strlen($json)<63000);
    if($gen===0){
        $n=stem_soundbase_query($p,'SELECT COUNT(*) FROM stem_mix_versions WHERE user_id=? AND workspace_id=? AND track_id=?',$ctx['scope'])->fetchColumn();
        stem_master_check($n<200,429);
        stem_master_check(!stem_soundbase_query($p,'SELECT 1 FROM stem_mix_versions WHERE version_id=?',[$id])->fetchColumn(),409);
        stem_soundbase_query($p,'INSERT INTO stem_mix_versions
            (version_id,user_id,workspace_id,track_id,media_revision,base_hash,preference_hash,title,selection,cursor_idx,created_at)
            VALUES(?,?,?,?,?,?,?,?,?,?,?)',[$id,...$ctx['scope'],$ctx['revision'],$base,$fresh['stamp'],trim($title),$json,$cursor,$now]);
    }else{
        $v=stem_version_scope($p,$ctx,$id);
        stem_master_check(!$v['sealed']&&$v['base_hash']===$base,409);
        $updated=stem_soundbase_query($p,'UPDATE stem_mix_versions SET title=?,selection=?,preference_hash=?,cursor_idx=?,generation=generation+1
            WHERE version_id=? AND generation=? AND sealed IS NULL',[trim($title),$json,$fresh['stamp'],$cursor,$id,$gen]);
        stem_master_check($updated->rowCount()===1,409);
    }
    return ['generation'=>$gen+1];
}
function stem_version_windows(array $selection,mixed $input): array
{
    stem_master_check(is_array($input)&&array_is_list($input)&&count($input)>0&&count($input)<=200);
    $windows=[];$previous=0;
    foreach($input as $row){
        $from=$row['from']??null;$length=$row['length']??null;
        stem_master_check(is_int($from)&&$from>=$previous&&is_int($length)&&$length>=400&&$length<=8000&&$from+$length<=86400000);
        $previous=$from+$length;
        $windows[]=['from'=>$from,'length'=>$length,'notes'=>[]];
    }
    $lanes=[];
    foreach($selection as $n)if($n['keep']){
        foreach($n['moves'] as [$stem,$key,$amount]){
            $lane=$stem.'/'.$key;
            foreach($lanes[$lane]??[] as [$start,$end,$prior])
                stem_master_check($n['start']>=$end||$n['end']<=$start||$prior===$amount,409);
            $lanes[$lane][]=[$n['start'],$n['end'],$amount];
        }
        $found=false;
        foreach($windows as $i=>$w)if($w['from']<=$n['start']&&$w['from']+$w['length']>=$n['end']){
            $windows[$i]['notes'][]=$n['note'];$found=true;break;
        }
        stem_master_check($found);
    }
    foreach($windows as $w)stem_master_check((bool)$w['notes']);
    return $windows;
}
function stem_version_teachable(PDO $p,array $ctx,array $edit): void
{
    $d=$edit['details'];$v=stem_version_scope($p,$ctx,$d['mixVersion']);
    stem_master_check($v['receipt']&&!(int)$v['undone']&&$d['single'],409);
    $vote=stem_soundbase_query($p,'SELECT winner FROM stem_mix_passages WHERE version_id=? AND window_idx=?',
        [$v['version_id'],$d['window']])->fetch(PDO::FETCH_ASSOC);
    stem_master_check(!$vote||($vote['winner']!==null&&(int)$vote['winner']===1),409);
}
function stem_version_apply(PDO $p,array $ctx,array $v,array $in,int $now): array
{
    $id=$v['version_id'];$s=$v['sealed'];
    stem_master_check($s&&$s['afterHash']===($in['afterHash']??null)&&($in['approved']??null)===true&&($in['auditioned']??null)===true,409);
    $receipt=hash('sha256',json_encode($in,JSON_THROW_ON_ERROR));
    if($v['receipt']){
        stem_master_check($v['receipt']===$receipt,409);
        return ['saved'=>true];
    }
    stem_version_verify($p,$ctx,$v);
    foreach($v['selection'] as $n)if($n['keep']){
        $count=stem_soundbase_query($p,'SELECT COUNT(*) FROM stem_revision_edits WHERE note_id=?',[$n['note']])->fetchColumn();
        stem_master_check((int)$count+count($n['moves'])<=40,422);
        foreach($s['windows'] as $index=>$window)if(in_array($n['note'],$window['notes'],true))break;
        foreach($n['moves'] as [$stem,$key,$amount]){
            $details=['start'=>$n['start'],'end'=>$n['end'],'mixVersion'=>$id,'window'=>$index,
                'single'=>count($window['notes'])===1&&count($n['moves'])===1,'checkpoint'=>$s['before']];
            stem_soundbase_query($p,'INSERT INTO stem_revision_edits
                (edit_id,note_id,media_revision,stem_id,control,amount,details,receipt,created_at,kept)
                VALUES(?,?,?,?,?,?,?,?,?,1)',[bin2hex(random_bytes(16)),$n['note'],$ctx['revision'],$stem,$key,$amount,
                json_encode($details,JSON_THROW_ON_ERROR),$receipt,$now]);
        }
        $updated=stem_soundbase_query($p,'UPDATE stem_revision_notes SET version=version+1 WHERE note_id=? AND version=?',
            [$n['note'],$n['version']]);
        stem_master_check($updated->rowCount()===1,409);
    }
    stem_soundbase_query($p,'UPDATE stem_mix_versions SET receipt=? WHERE version_id=?',[$receipt,$id]);
    return ['saved'=>true];
}

function stem_version_action(PDO $p,array $ctx,array $in,int $now): array
{
    stem_master_check(($in['revision']??null)===$ctx['revision'],409);
    $action=$in['action'];$scope=$ctx['scope'];
    if($action==='version_list'){
        stem_master_expire($p,$now,$scope[0]);
        return ['versions'=>stem_soundbase_query($p,'SELECT version_id,title,generation,created_at,
            CASE WHEN sealed IS NULL THEN 0 ELSE 1 END AS frozen,
            CASE WHEN receipt IS NULL THEN 0 ELSE 1 END AS applied,undone,media_revision
            FROM stem_mix_versions WHERE user_id=? AND workspace_id=? AND track_id=? ORDER BY created_at DESC,version_id DESC',
            $scope)->fetchAll(PDO::FETCH_ASSOC)];
    }
    $id=stem_revision_hex($in['versionId']??null);
    if($action==='version_save')return stem_version_save($p,$ctx,$in,$id,$now);
    $v=stem_version_row($p,$ctx,$id);
    if($action==='version_remove'){
        stem_master_check(!$v['receipt']&&(int)$v['generation']===($in['generation']??null),409);
        stem_soundbase_query($p,'DELETE FROM stem_master_reviews WHERE review_id IN
            (SELECT review_id FROM stem_mix_passages WHERE version_id=?)',[$id]);
        stem_soundbase_query($p,'DELETE FROM stem_mix_versions WHERE version_id=?',[$id]);
        return ['removed'=>true];
    }
    stem_master_check($v['media_revision']===$ctx['revision'],409);
    if($action==='version_open'){
        stem_master_expire($p,$now,$scope[0]);
        $results=stem_soundbase_query($p,'SELECT a.window_idx,a.winner,a.review_id,r.phase FROM stem_mix_passages a
            JOIN stem_master_reviews r ON a.review_id=r.review_id WHERE a.version_id=? ORDER BY a.window_idx',[$id])->fetchAll(PDO::FETCH_ASSOC);
        $available=true;
        try{stem_version_verify($p,$ctx,$v,false);}catch(DomainException){$available=false;}
        unset($v['user_id'],$v['workspace_id'],$v['track_id']);
        return ['record'=>$v,'results'=>$results,'available'=>$available];
    }
    if($action==='version_history'){
        $op=$in['op']??null;
        stem_master_check($v['receipt']&&in_array($op,['undo','redo'],true),409);
        $flag=(int)($op==='undo');
        if((int)$v['undone']!==$flag){
            stem_soundbase_query($p,'UPDATE stem_mix_versions SET undone=? WHERE version_id=?',[$flag,$id]);
            stem_soundbase_query($p,'UPDATE stem_revision_edits SET undone=?,version=version+1 WHERE receipt=?',[$flag,$v['receipt']]);
        }
        return ['saved'=>true];
    }
    stem_master_check(($in['generation']??null)===(int)$v['generation'],409);
    if($action==='version_verify'){
        stem_version_verify($p,$ctx,$v,!$v['receipt']);
        return ['valid'=>true];
    }
    if($action==='version_seal'){
        stem_master_check(!$v['sealed']&&($in['auditioned']??null)===true,409);
        stem_version_verify($p,$ctx,$v);
        $afterHash=stem_revision_hex($in['afterHash']??null,64);
        $before=$in['before']??null;$after=$in['after']??null;
        $beforeDigest=stem_version_checkpoint($p,$ctx,$before);
        $afterDigest=stem_version_checkpoint($p,$ctx,$after);
        stem_master_check($beforeDigest!==$afterDigest&&$afterHash!==$v['base_hash'],409);
        $windows=stem_version_windows($v['selection'],$in['windows']??null);
        $data=compact('before','after','beforeDigest','afterDigest','afterHash','windows');
        $q=stem_soundbase_query($p,'UPDATE stem_mix_versions SET sealed=?,generation=generation+1 WHERE version_id=? AND generation=? AND sealed IS NULL',
            [json_encode($data,JSON_THROW_ON_ERROR),$id,$v['generation']]);
        stem_master_check($q->rowCount()===1,409);
        return ['generation'=>(int)$v['generation']+1,'sealed'=>$data];
    }
    if($action==='version_apply')return stem_version_apply($p,$ctx,$v,$in,$now);
    if($action==='version_send')return stem_version_begin($p,$ctx,$v,$in,$now);
    throw new DomainException('Unknown mix version request.',422);
}

// One master review owns the notification and lifetime. Each window has a separate blind order.
function stem_version_begin(PDO $p,array $ctx,array $v,array $in,int $now): array
{
    $s=$v['sealed'];$windows=$in['windows']??null;$device=$in['device']??null;
    stem_master_check($s&&!$v['receipt']&&($in['approved']??null)===true&&is_string($device)&&is_array($windows)&&
        array_is_list($windows)&&count($windows)>0&&count($windows)<=6);
    stem_version_verify($p,$ctx,$v);
    $binding=stem_master_devices($p,$ctx['scope'][0],$now)[$device]['binding']??null;
    stem_master_check($binding&&$binding===($in['binding']??null),403);
    stem_master_expire($p,$now,$ctx['scope'][0]);
    $id=bin2hex(random_bytes(16));$frames=0;$rows=[];
    foreach($windows as $w){
        $i=$w['index']??null;
        stem_master_check(is_int($i)&&isset($s['windows'][$i])&&!isset($rows[$i]));
        $section=$s['windows'][$i];$a=stem_revision_hex($w['a']??null,64);$b=stem_revision_hex($w['b']??null,64);
        stem_master_check($a!==$b,409);
        if(stem_soundbase_query($p,'SELECT 1 FROM stem_mix_passages WHERE version_id=? AND window_idx=?',[$v['version_id'],$i])->fetchColumn())
            throw new DomainException('This comparison was already shared. Refresh results.',409);
        $frames+=$section['length']*48;
        $rows[$i]=[$section['from']*48,$section['length']*48,random_int(0,1)?'10':'01',$a,$b];
    }
    $quota=stem_soundbase_query($p,"SELECT COUNT(*) AS n,SUM(frames) AS total FROM stem_master_reviews
        WHERE user_id=? AND phase IN ('upload','open')",[$ctx['scope'][0]])->fetch(PDO::FETCH_ASSOC);
    if($quota['n']>=6||(int)$quota['total']+$frames>STEM_MASTER_LIMIT*2)
        throw new DomainException('Remove a pending review or select fewer passages to fit the transfer limit.',429);
    stem_soundbase_query($p,'INSERT INTO stem_master_reviews
        (review_id,user_id,workspace_id,track_id,media_revision,source_hash,goal,device_id,binding,start_frame,frames,
        blind_order,phase,created_at,expires_at,profile_stamp) VALUES(?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)',
        [$id,...$ctx['scope'],$ctx['revision'],$s['afterHash'],'passages',$device,$binding,0,$frames,'01','upload',$now,$now+3600,$v['base_hash']]);
    $ordinal=0;
    foreach($rows as $i=>$data)stem_soundbase_query($p,'INSERT INTO stem_mix_passages
        (review_id,ordinal,version_id,window_idx,start_frame,frames,blind_order,original_hash,changed_hash) VALUES(?,?,?,?,?,?,?,?,?)',
        [$id,$ordinal++,$v['version_id'],$i,...$data]);
    return ['id'=>$id];
}
function stem_version_section(PDO $p,string $id,mixed $index): array
{
    stem_master_check(is_int($index)&&$index>=0&&$index<6);
    $section=stem_soundbase_query($p,'SELECT * FROM stem_mix_passages WHERE review_id=? AND ordinal=?',[$id,$index])->fetch(PDO::FETCH_ASSOC);
    stem_master_check((bool)$section,404);
    return $section;
}
function stem_version_upload(PDO $p,array $ctx,array $r,array $in,?string $pcm,int $now): array
{
    $id=$r['review_id'];
    stem_master_check($r['phase']==='upload'&&(int)$r['expires_at']>$now&&$r['media_revision']===$ctx['revision'],409);
    $device=stem_soundbase_query($p,'SELECT * FROM vp3_phone_devices_v1 WHERE owner_user_id=? AND id=?',[$ctx['scope'][0],$r['device_id']])->fetch(PDO::FETCH_ASSOC);
    stem_master_check($device&&$r['binding']&&$r['binding']===stem_master_binding($p,$device,$now),403);
    if($in['action']==='put'){
        $section=stem_version_section($p,$id,$in['section']??null);
        $size=stem_master_part($section,$in['variant']??null,$in['part']??null);
        stem_master_check($pcm!==null&&strlen($pcm)===$size&&hash('sha256',$pcm)===($in['digest']??null));
        $params=[$id,$in['variant'],$in['section']*2+$in['part']];
        $old=stem_soundbase_query($p,'SELECT digest FROM stem_master_blocks WHERE review_id=? AND variant=? AND part=?',$params)->fetchColumn();
        if($old!==false)stem_master_check($old===$in['digest'],409);
        else{
            $q=$p->prepare('INSERT INTO stem_master_blocks(review_id,variant,part,digest,pcm) VALUES(?,?,?,?,?)');
            foreach([...$params,$in['digest']] as $i=>$value)$q->bindValue($i+1,$value);
            $q->bindValue(5,$pcm,PDO::PARAM_LOB);$q->execute();
        }
        return ['stored'=>true];
    }
    stem_master_check($in['action']==='send');
    $sections=stem_soundbase_query($p,'SELECT * FROM stem_mix_passages WHERE review_id=? ORDER BY ordinal',[$id])->fetchAll(PDO::FETCH_ASSOC);
    stem_master_check((bool)$sections,409);
    $v=stem_version_scope($p,$ctx,$sections[0]['version_id']);
    stem_master_check(!$v['receipt'],409);
    stem_version_verify($p,$ctx,$v);
    foreach($sections as $section)foreach(['original_hash','changed_hash'] as $variant=>$field){
        $parts=stem_soundbase_query($p,'SELECT digest FROM stem_master_blocks WHERE review_id=? AND variant=? AND part IN (?,?) ORDER BY part',
            [$id,$variant,$section['ordinal']*2,$section['ordinal']*2+1])->fetchAll(PDO::FETCH_COLUMN);
        stem_master_check(count($parts)===(int)ceil($section['frames']/STEM_MASTER_PART)&&hash('sha256',implode('',$parts))===$section[$field],409);
    }
    $expires=$now+86400;
    stem_soundbase_query($p,"UPDATE stem_master_reviews SET phase='open',expires_at=? WHERE review_id=?",[$expires,$id]);
    $notice=vp3_phone_push_event_enqueue_v1($p,$device,['type'=>'mix_review','id'=>$id,'revision'=>1,'expires_epoch'=>$expires],$now);
    return ['sent'=>true,'notice'=>!empty($notice)&&($notice['state']??'')!=='skipped'];
}

// Keep already submitted decisions when a partially answered request expires or is revoked.
function stem_version_close_partial(PDO $p,string $id): bool
{
    if(!stem_soundbase_query($p,'SELECT 1 FROM stem_mix_passages WHERE review_id=? AND winner IS NOT NULL',[$id])->fetchColumn())return false;
    stem_soundbase_query($p,'UPDATE stem_mix_passages SET winner=4 WHERE review_id=? AND winner IS NULL',[$id]);
    stem_soundbase_query($p,'DELETE FROM stem_master_blocks WHERE review_id=?',[$id]);
    stem_soundbase_query($p,"UPDATE stem_master_reviews SET phase='done',expires_at=0 WHERE review_id=?",[$id]);
    return true;
}
function stem_version_inbox(PDO $p,string $id): array
{
    $rows=stem_soundbase_query($p,'SELECT ordinal,start_frame,frames,winner FROM stem_mix_passages WHERE review_id=? ORDER BY ordinal',[$id]);
    return array_map(static fn($row)=>['index'=>(int)$row['ordinal'],'from'=>(int)$row['start_frame'],
        'frames'=>(int)$row['frames'],'done'=>$row['winner']!==null],$rows->fetchAll(PDO::FETCH_ASSOC));
}
function stem_version_holder(PDO $p,array $r,array $d,array $user,array $in,int $now): array
{
    $id=$r['review_id'];$action=$in['action']??null;
    $retry=$r['phase']==='done'&&$action==='vote';
    if($retry)stem_master_check((int)$user['id']===(int)$r['user_id']&&$r['binding']&&$r['binding']===stem_master_binding($p,$d,$now)&&
        stem_inspection_context($p,$user,(int)$r['track_id'])['revision']===$r['media_revision'],404);
    else stem_master_check(stem_master_available($p,$r,$d,$user,$now),404);
    $section=stem_version_section($p,$id,$in['section']??null);
    $idx=$in['section'];$slot=$in['slot']??null;$lo=$idx*2;
    if($action==='block'){
        stem_master_check($section['winner']===null,404);
        $size=stem_master_part($section,$slot,$in['part']??null);
        $params=[$id,(int)$section['blind_order'][$slot],$lo+$in['part']];
        $data=stem_soundbase_query($p,'SELECT pcm,digest FROM stem_master_blocks WHERE review_id=? AND variant=? AND part=?',$params)->fetch(PDO::FETCH_ASSOC);
        stem_master_check($data&&strlen($data['pcm'])===$size&&hash('sha256',$data['pcm'])===$data['digest'],409);
        stem_soundbase_query($p,'UPDATE stem_master_blocks SET delivered=1 WHERE review_id=? AND variant=? AND part=?',$params);
        return $data;
    }
    stem_master_check($action==='vote'&&($in['confirmed']??null)===true&&in_array($slot,[0,1,2,3,4],true));
    // 4 explicitly leaves this passage unanswered. It is never a vote or a learning signal.
    $winner=$slot>=2?$slot:(int)$section['blind_order'][$slot];
    if($section['winner']!==null)stem_master_check((int)$section['winner']===$winner,409);
    else{
        stem_master_check(!$retry,409);
        $count=stem_soundbase_query($p,'SELECT COUNT(*) FROM stem_master_blocks WHERE review_id=? AND part IN (?,?) AND delivered=1',[$id,$lo,$lo+1])->fetchColumn();
        stem_master_check($slot===4||(int)$count===2*(int)ceil($section['frames']/STEM_MASTER_PART),409);
        $updated=stem_soundbase_query($p,'UPDATE stem_mix_passages SET winner=? WHERE review_id=? AND ordinal=? AND winner IS NULL',[$winner,$id,$idx]);
        stem_master_check($updated->rowCount()===1,409);
        stem_soundbase_query($p,'DELETE FROM stem_master_blocks WHERE review_id=? AND part IN (?,?)',[$id,$lo,$lo+1]);
        if(!stem_soundbase_query($p,'SELECT 1 FROM stem_mix_passages WHERE review_id=? AND winner IS NULL',[$id])->fetchColumn())
            stem_soundbase_query($p,"UPDATE stem_master_reviews SET phase='done',expires_at=0 WHERE review_id=?",[$id]);
    }
    return ['done'=>true,'passages'=>stem_version_inbox($p,$id)];
}
