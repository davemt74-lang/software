<?php
declare(strict_types=1);

// Called in the mastering transaction with a freshly verified artist and track.
function stem_revision_hex(mixed $value,int $size=32): string
{
    stem_master_check(is_string($value)&&strlen($value)===$size&&preg_match('/^[0-9a-f]+$/D',$value)===1);
    return $value;
}

function stem_revision_note(PDO $p,array $ctx,string $id): array
{
    $n=stem_soundbase_query($p,'SELECT * FROM stem_revision_notes WHERE note_id=? AND user_id=? AND workspace_id=? AND track_id=?',
        [$id,...$ctx['scope']])->fetch(PDO::FETCH_ASSOC);
    stem_master_check((bool)$n,404);
    return $n;
}

function stem_revision_edit(PDO $p,array $ctx,string $id): array
{
    $e=stem_soundbase_query($p,'SELECT e.* FROM stem_revision_edits e JOIN stem_revision_notes n ON n.note_id=e.note_id
        WHERE e.edit_id=? AND n.user_id=? AND n.workspace_id=? AND n.track_id=?',[$id,...$ctx['scope']])->fetch(PDO::FETCH_ASSOC);
    stem_master_check((bool)$e,404);
    $e['details']=json_decode($e['details'],true,16,JSON_THROW_ON_ERROR);
    return $e;
}

// Isolate votes on before/after audio from the three master preferences.
function stem_revision_result(PDO $p,string $edit): ?array
{
    $result=stem_soundbase_query($p,'SELECT r.review_id,r.phase,r.winner,r.notes,r.expires_at
        FROM stem_revision_links l JOIN stem_master_reviews r ON r.review_id=l.review_id WHERE l.edit_id=?
        ORDER BY r.created_at DESC LIMIT 1',[$edit])->fetch(PDO::FETCH_ASSOC);
    if(!$result)return null;
    $result['notes']=json_decode($result['notes']??'[]',true);
    return $result;
}

function stem_revision_list(PDO $p,array $ctx): array
{
    $notes=stem_soundbase_query($p,'SELECT n.*,r.created_at AS review_date,r.notes,r.goal,r.source_hash,l.recipe_hash FROM stem_revision_notes n
        LEFT JOIN stem_master_reviews r ON n.review_id=r.review_id LEFT JOIN stem_revision_links l ON l.review_id=r.review_id
        WHERE n.user_id=? AND n.workspace_id=? AND n.track_id=? ORDER BY n.created_at DESC,n.note_id DESC',$ctx['scope'])->fetchAll(PDO::FETCH_ASSOC);
    $items=[];
    foreach($notes as $n){
        if($n['review_id']){
            $original=json_decode($n['notes'],true)[$n['ordinal']]??null;
            if(!$original)continue;
            $n['body']=$original['text'];$n['variant']=$original['variant'];
        }
        unset($n['notes'],$n['user_id'],$n['workspace_id'],$n['track_id']);
        $n['edits']=[];$items[$n['note_id']]=$n;
    }
    $edits=stem_soundbase_query($p,'SELECT e.*,r.review_id,r.phase,r.winner,r.notes,r.expires_at FROM stem_revision_edits e
        JOIN stem_revision_notes n ON n.note_id=e.note_id LEFT JOIN stem_revision_links l ON l.edit_id=e.edit_id
        LEFT JOIN stem_master_reviews r ON r.review_id=l.review_id
        WHERE n.user_id=? AND n.workspace_id=? AND n.track_id=? ORDER BY e.created_at DESC,e.edit_id DESC',$ctx['scope']);
    $active=[];
    foreach($edits->fetchAll(PDO::FETCH_ASSOC) as $e){
        if(!isset($items[$e['note_id']]))continue;
        $e['details']=json_decode($e['details'],true);
        $e['notes']=json_decode($e['notes']??'[]',true);
        if((int)$e['learning']===1&&(int)$e['kept']&&!(int)$e['undone']&&$ctx['revision']===$e['media_revision']
            &&isset($ctx['keys']['stem-'.$e['stem_id']])){
            $active[]=['id'=>$e['edit_id'],'stem'=>(int)$e['stem_id'],'control'=>$e['control'],'amount'=>(int)$e['amount']];
        }
        if(isset($e['details']['mixVersion']))$items[$e['note_id']]['versions'][]=$e;
        else $items[$e['note_id']]['edits'][]=$e;
    }
    return ['items'=>array_values($items),'active'=>$active,'stamp'=>hash('sha256',json_encode([$ctx['revision'],$active],JSON_THROW_ON_ERROR))];
}

function stem_revision_add(PDO $p,array $ctx,array $in,int $now): array
{
    $parent=$ordinal=$body=$mix=null;$media=$ctx['revision'];
    if(isset($in['parent'])){
        $parent=stem_revision_hex($in['parent']);$ordinal=$in['ordinal']??null;
        stem_master_check(is_int($ordinal)&&$ordinal>=0&&$ordinal<12);
        $r=stem_soundbase_query($p,"SELECT r.notes,r.media_revision,l.mix_key FROM stem_master_reviews r
            LEFT JOIN stem_revision_links l ON l.review_id=r.review_id WHERE r.review_id=? AND r.user_id=?
            AND r.workspace_id=? AND r.track_id=? AND r.phase='done' AND r.goal NOT IN ('revision','passages')",[$parent,...$ctx['scope']])->fetch(PDO::FETCH_ASSOC);
        stem_master_check((bool)$r,404);
        $original=json_decode($r['notes']??'[]',true)[$ordinal]??null;
        stem_master_check((bool)$original,404);
        $at=$original['ms'];$mix=$r['mix_key'];$media=$r['media_revision'];
        $id=substr(hash('sha256',$parent.':'.$ordinal),0,32);
    }else{
        $id=stem_revision_hex($in['note']??null);$mix=stem_revision_hex($in['mix']??null,64);
        $body=$in['body']??null;$at=$in['ms']??null;
        stem_master_check(is_string($body)&&trim($body)!==''&&mb_strlen($body)<=400);
        $body=trim($body);
    }
    stem_master_check(is_int($at)&&$at>=0&&$at<=86400000);
    $prior=stem_soundbase_query($p,'SELECT * FROM stem_revision_notes WHERE note_id=? AND user_id=? AND workspace_id=? AND track_id=?',
        [$id,...$ctx['scope']])->fetch(PDO::FETCH_ASSOC);
    if($prior){
        stem_master_check($prior['review_id']===$parent&&$prior['body']===$body&&(int)$prior['position_ms']===$at&&$prior['mix_key']===$mix,409);
        return ['note'=>$id];
    }
    $count=stem_soundbase_query($p,'SELECT COUNT(*) FROM stem_revision_notes WHERE user_id=? AND workspace_id=? AND track_id=?',$ctx['scope'])->fetchColumn();
    if($count>=200)throw new DomainException('Remove a previous note before adding another. This song has 200 notes.',422);
    stem_soundbase_query($p,"INSERT INTO stem_revision_notes
        (note_id,user_id,workspace_id,track_id,review_id,ordinal,position_ms,body,media_revision,mix_key,state,created_at)
        VALUES(?,?,?,?,?,?,?,?,?,?,'open',?)",[$id,...$ctx['scope'],$parent,$ordinal,$at,$body,$media,$mix,$now]);
    return ['note'=>$id];
}

function stem_revision_change(PDO $p,array $ctx,array $in): array
{
    $id=stem_revision_hex($in['edit']??null);
    $e=stem_revision_edit($p,$ctx,$id);
    $op=$in['op']??'';
    $kept=(int)$e['kept'];$learn=(int)$e['learning'];$undone=(int)$e['undone'];
    stem_master_check(($in['version']??null)===(int)$e['version'],409);
    if(isset($e['details']['mixVersion'])){
        stem_master_check(in_array($op,['learn','pause','resume','forget'],true),409);
        if(in_array($op,['learn','resume'],true))stem_version_teachable($p,$ctx,$e);
    }
    if($op==='undo'||$op==='redo'){
        $undone=(int)($op==='undo');
        if($undone){
            $r=stem_revision_result($p,$id);
            if($r&&$r['phase']!=='done')stem_soundbase_query($p,'DELETE FROM stem_master_reviews WHERE review_id=?',[$r['review_id']]);
        }
    }elseif($op==='forget')$learn=-1;
    elseif($op==='pause'&&$learn===1)$learn=2;
    else{
        stem_master_check(!$undone&&$ctx['revision']===$e['media_revision']&&isset($ctx['keys']['stem-'.$e['stem_id']]),409);
        if($op==='keep')$kept=1;
        else{
            stem_master_check($kept&&(($op==='learn'&&$learn===0)||($op==='resume'&&$learn===2)),409);
            $r=stem_revision_result($p,$id);
            if($r&&($r['phase']!=='done'||(int)$r['winner']!==1))
                throw new DomainException('Only a confirmed revision win can teach this comparison.',409);
            $learn=1;
        }
    }
    $q=stem_soundbase_query($p,'UPDATE stem_revision_edits SET kept=?,learning=?,undone=?,version=version+1 WHERE edit_id=? AND version=?',
        [$kept,$learn,$undone,$id,$e['version']]);
    stem_master_check($q->rowCount()===1,409);
    return ['version'=>(int)$e['version']+1];
}

function stem_revision_commit(PDO $p,array $ctx,array $in,int $now): array
{
    $id=stem_revision_hex($in['edit']??null);
    $n=stem_revision_note($p,$ctx,stem_revision_hex($in['note']??null));
    $receipt=hash('sha256',json_encode($in,JSON_THROW_ON_ERROR));
    $prior=stem_soundbase_query($p,'SELECT receipt,version FROM stem_revision_edits WHERE edit_id=? AND note_id=?',[$id,$n['note_id']])->fetch(PDO::FETCH_ASSOC);
    if($prior){
        stem_master_check($prior['receipt']===$receipt,409);
        return ['version'=>(int)$prior['version'],'edit'=>$id];
    }
    $stem=$in['stem']??null;$control=$in['control']??null;$amount=$in['amount']??null;
    stem_master_check(is_int($stem)&&isset($ctx['keys']['stem-'.$stem])&&in_array($control,['volume','pan'],true)
        &&is_int($amount)&&$amount!==0&&abs($amount)<=($control==='pan'?50:60));
    $d=[];
    foreach(['before','after','original','changed'] as $field)$d[$field]=stem_revision_hex($in[$field]??null,64);
    foreach(['from','frames','start','end','checkpoint','peakA','peakB','rmsA','rmsB'] as $field){
        stem_master_check(is_int($in[$field]??null));$d[$field]=$in[$field];
    }
    stem_master_check($d['checkpoint']>0&&$d['before']!==$d['after']&&$d['original']!==$d['changed']&&
        $d['from']>=0&&$d['from']<=86400000*48&&$d['frames']>=19200&&$d['frames']<=384000&&
        $d['start']*48>=$d['from']&&$d['end']-$d['start']>=120&&$d['end']*48<=$d['from']+$d['frames']&&
        $d['peakA']>0&&$d['peakA']<1000000&&$d['peakB']>0&&$d['peakB']<1000000&&
        $d['rmsA']>=0&&$d['rmsA']<=$d['peakA']&&$d['rmsB']>=0&&$d['rmsB']<=$d['peakB']&&
        ($in['heard']??null)===true&&($in['confirmed']??null)===true);
    // Check the actual recovery point belongs to this artist and song.
    $checkpoint=stem_soundbase_query($p,'SELECT id FROM stem_mix_saves WHERE id=? AND track_id=? AND user_id=?',
        [$d['checkpoint'],$ctx['scope'][2],$ctx['scope'][0]])->fetchColumn();
    stem_master_check((bool)$checkpoint,409);
    $history=stem_revision_list($p,$ctx);
    stem_master_check($n['state']==='open'&&(int)$n['version']===($in['version']??null)&&$history['stamp']===($in['stamp']??null),409);
    if($n['media_revision']!==$ctx['revision']||$d['before']!==$n['mix_key'])stem_master_check(($in['aligned']??null)===true,409);
    $total=stem_soundbase_query($p,'SELECT COUNT(*) FROM stem_revision_edits WHERE note_id=?',[$n['note_id']])->fetchColumn();
    if($total>=40)throw new DomainException('Start a new note after 40 attempts.',422);
    stem_soundbase_query($p,'INSERT INTO stem_revision_edits (edit_id,note_id,media_revision,stem_id,control,amount,details,receipt,created_at)
        VALUES(?,?,?,?,?,?,?,?,?)',[$id,$n['note_id'],$ctx['revision'],$stem,$control,$amount,json_encode($d,JSON_THROW_ON_ERROR),$receipt,$now]);
    stem_soundbase_query($p,'UPDATE stem_revision_notes SET version=version+1 WHERE note_id=?',[$n['note_id']]);
    return ['version'=>1,'edit'=>$id];
}

function stem_revision_action(PDO $p,array $ctx,array $in,int $now): array
{
    stem_master_check(($in['revision']??null)===$ctx['revision'],409);
    switch($in['action']){
        case 'revision_list':
            stem_master_expire($p,$now,$ctx['scope'][0]);
            return stem_revision_list($p,$ctx)+['devices'=>array_values(stem_master_devices($p,$ctx['scope'][0],$now))];
        case 'revision_add':return stem_revision_add($p,$ctx,$in,$now);
        case 'revision_commit':return stem_revision_commit($p,$ctx,$in,$now);
        case 'revision_change':return stem_revision_change($p,$ctx,$in);
        case 'revision_state':
            $id=stem_revision_hex($in['note']??null);$n=stem_revision_note($p,$ctx,$id);
            $state=$in['state']??'';
            stem_master_check(in_array($state,['open','deferred','resolved','remove'],true));
            stem_master_check(($in['version']??null)===(int)$n['version'],409);
            if($state==='remove'){
                stem_revision_clear_transfers($p,$id);
                stem_soundbase_query($p,'DELETE FROM stem_revision_notes WHERE note_id=?',[$id]);
            }else stem_soundbase_query($p,'UPDATE stem_revision_notes SET state=?,version=version+1 WHERE note_id=?',[$state,$id]);
            return ['note'=>$id];
        default:stem_master_check(false);
    }
}

function stem_revision_clear_transfers(PDO $p,string $note): void
{
    // The selection contains validated 32-character note ids, never the original comment.
    $ids=stem_soundbase_query($p,'SELECT DISTINCT a.review_id FROM stem_mix_passages a
        JOIN stem_mix_versions v ON a.version_id=v.version_id WHERE v.selection LIKE ?',['%"note":"'.$note.'"%'])->fetchAll(PDO::FETCH_COLUMN);
    foreach($ids as $id)stem_soundbase_query($p,'DELETE FROM stem_master_reviews WHERE review_id=?',[$id]);
    stem_soundbase_query($p,'DELETE FROM stem_master_reviews WHERE review_id IN (SELECT l.review_id FROM stem_revision_links l
        JOIN stem_revision_edits e ON l.edit_id=e.edit_id WHERE e.note_id=?)',[$note]);
}
