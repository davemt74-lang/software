<?php
declare(strict_types=1);
require_once __DIR__.'/stem-inspection.php';

// Always derive the artist from the session. A grant on a production workspace
// or an admin session never selects someone else's history.
function stem_library_invalid(): never
{
    throw new DomainException('This Soundbase item is unavailable.',404);
}

function stem_library_query(array $input): array
{
    $view=$input['view']??'listening';
    if(!in_array($view,['listening','references','inspections','decisions','learning'],true))stem_library_invalid();
    $page=filter_var($input['page']??1,FILTER_VALIDATE_INT,['options'=>['min_range'=>1,'max_range'=>10000000]]);
    $track=filter_var($input['track']??0,FILTER_VALIDATE_INT,['options'=>['min_range'=>0]]);
    $id=$input['item']??'';
    $review=in_array($view,['listening','references'],true);
    if($view==='learning'&&($track||$id!==''||$page!==1))stem_library_invalid();
    $source=filter_var($input['source']??0,FILTER_VALIDATE_INT,['options'=>['min_range'=>0]]);
    if($source===false||($source&&$view!=='references'))stem_library_invalid();
    if(!$page||$track===false||!is_string($id)||($id!==''&&!preg_match($review?'/\A[1-9][0-9]{0,18}\z/':'/\A[a-f0-9]{64}\z/',$id)))stem_library_invalid();
    return compact('view','page','track','id','source');
}

function stem_library_page(PDO $pdo,array $user,array $input): array
{
    $uid=(int)$user['id'];$access=stem_learning_access($pdo,$user);
    $query=stem_library_query($input);
    ['view'=>$view,'track'=>$track,'id'=>$id,'page'=>$page]=$query;
    if($view==='learning')return $query+['items'=>stem_learning_patterns($pdo,$user),'more'=>false];
    $select='t.title,r.track_id';$args=[$uid];
    if($view==='listening'||$view==='references'){
        $key='r.id';$order='r.id DESC';$condition=$view==='references'?' AND a.asset_id IS NOT NULL':'';
        $select.=',r.id,r.variant,r.state,r.created_at,r.sent_at,r.model,r.family,r.energy,r.concern,r.assessment,
            r.recipe,r.input_sha256,r.from_ms,r.frames,r.feedback,r.feedback_at,h.paused_at,
            a.asset_id,a.output_sha256,a.learned_from,a.created_at AS made_at,a.recipe AS applied,a.removed_at';
        $from='stem_listening_reviews r LEFT JOIN stem_soundbase_assets a ON a.review_id=r.id
            LEFT JOIN stem_reference_pauses h ON h.review_id=r.id';
    }else{
        $from='stem_inspection_runs r';$condition=' AND r.workspace_id=t.workspace_id';
        $select.=',r.workspace_id,r.run_id';
        if($view==='inspections'){
            $key='r.run_id';$order='r.created_at DESC,r.run_id DESC';
            $select.=',r.run_id AS id,r.created_at,r.schema_version,r.finding_count,r.source_count,r.skipped,r.media_revision';
        }else{
            $key='f.event_id';$order='f.created_at DESC,f.event_id DESC';
            $select.=',f.event_id AS id,f.created_at,f.marker_no,f.source_key,f.evidence_json,p.evidence_json AS preview,
                m.from_ms,m.to_ms,s.fingerprint';
            $from.=" JOIN stem_inspection_events f ON f.run_id=r.run_id AND f.actor_user_id=r.user_id AND f.phase=6
                JOIN stem_inspection_events p ON p.event_id=f.parent_event AND p.run_id=r.run_id AND p.actor_user_id=r.user_id
                    AND p.source_key=f.source_key AND p.marker_no=f.marker_no AND p.phase=5
                JOIN stem_inspection_markers m ON m.run_id=f.run_id AND m.source_key=f.source_key AND m.marker_no=f.marker_no
                JOIN stem_inspection_sources s ON s.run_id=f.run_id AND s.source_key=f.source_key";
        }
    }
    if($track){$condition.=' AND r.track_id=?';$args[]=$track;}
    if($query['source']){
        $parent=stem_soundbase_query($pdo,'SELECT track_id FROM stem_listening_reviews WHERE id=? AND user_id=?',
            [$query['source'],$uid])->fetchColumn();
        if(!$parent||!$access((int)$parent))stem_library_invalid();
        $condition.=' AND a.learned_from=?';$args[]=$query['source'];
    }
    if($id!==''){$condition.=" AND $key=?";$args[]=$id;}
    $sql="SELECT $select FROM $from JOIN tracks t ON t.id=r.track_id
        JOIN artist_workspaces_v181 w ON w.id=t.workspace_id AND w.artist_user_id=r.user_id
        WHERE r.user_id=? AND (t.owner_user_id IS NULL OR t.owner_user_id=0 OR t.owner_user_id=r.user_id)
        $condition ORDER BY $order LIMIT 13 OFFSET ".(($page-1)*12);
    $rows=stem_soundbase_query($pdo,$sql,$args)->fetchAll(PDO::FETCH_ASSOC);
    $more=count($rows)>12;
    if($more)array_pop($rows);
    $items=[];$links=[];
    foreach($rows as $row){
        $song=(int)$row['track_id'];
        if(!$access($song,(int)($row['workspace_id']??0)))continue;
        if($view==='decisions'){
            $row['decision']=json_decode($row['evidence_json'],true,8,JSON_THROW_ON_ERROR);
            $row['comparison']=json_decode($row['preview'],true,8,JSON_THROW_ON_ERROR);
            unset($row['evidence_json'],$row['preview'],$row['decision']['request']);
            foreach($row['comparison']['based_on'] as $key)$links[$key]=true;
        }elseif($view==='inspections'){
            $row['current']=stem_inspection_context($pdo,$user,$song)['revision']===$row['media_revision'];
            if($id!==''){
                if($row['current'])$row['sources']=stem_inspection_handle($pdo,$user,$song,['action'=>'read','id'=>$id])['sources'];
                $row['receipts']=stem_soundbase_query($pdo,"SELECT created_at,evidence_json FROM stem_inspection_events
                    WHERE run_id=? AND actor_user_id=? AND phase=7 AND kind='report' ORDER BY created_at DESC",[$id,$uid])->fetchAll(PDO::FETCH_ASSOC);
            }
        }else{
            if(in_array($row['state'],['preparing','sending'],true)&&time()-(int)$row['created_at']>180)
                $row['state']=$row['sent_at']?'unconfirmed':'not_sent';
            if($row['learned_from'])$links[(int)$row['learned_from']]=true;
        }
        $items[]=$row;
    }
    if($id!==''&&!$items)stem_library_invalid();
    $parents=[];
    if($links){
        // A retained output may outlive a source, its preference or the artist's access.
        $placeholders=implode(',',array_fill(0,count($links),'?'));
        $sql=$view==='decisions'
          ?"SELECT f.event_id AS id,r.track_id,r.workspace_id,t.title,f.created_at,f.evidence_json
            FROM stem_inspection_events f JOIN stem_inspection_runs r ON r.run_id=f.run_id AND r.user_id=f.actor_user_id
            JOIN tracks t ON t.id=r.track_id WHERE r.user_id=? AND f.phase=6 AND f.event_id IN ($placeholders)"
          :"SELECT r.id,r.track_id,t.title,r.from_ms,r.frames,a.recipe,a.removed_at FROM stem_listening_reviews r
            JOIN tracks t ON t.id=r.track_id JOIN stem_soundbase_assets a ON a.review_id=r.id
            WHERE r.user_id=? AND r.id IN ($placeholders)";
        foreach(stem_soundbase_query($pdo,$sql,[$uid,...array_keys($links)])->fetchAll(PDO::FETCH_ASSOC) as $parent){
            if(!$access((int)$parent['track_id'],(int)($parent['workspace_id']??0)))continue;
            if($view==='decisions'){
                $d=json_decode($parent['evidence_json'],true,8,JSON_THROW_ON_ERROR);
                unset($parent['evidence_json']);
                $parent+=array_intersect_key($d,array_flip(['choice','amount','issue','source','paused','status']));
            }
            $parents[$parent['id']]=$parent;
        }
    }
    return $query+compact('items','more','parents');
}

// Snapshot the exact choice shown. A stale tab must never overwrite a different
// vote or silently clear new matching preferences during a reset.
function stem_learning_stamp(array $item): string
{
    $state=isset($item['decision'])?$item['decision']:array_map('intval',[
        $item['feedback'],$item['feedback_at'],$item['paused_at'],$item['removed_at']]);
    return hash('sha256',json_encode([(string)$item['id'],(int)$item['track_id'],$state],JSON_THROW_ON_ERROR));
}

function stem_learning_group(array $item): ?array
{
    if(isset($item['decision'])){
        $d=$item['decision'];
        if($d['scope']==='history'||$d['status']==='forgotten')return null;
        return ['correction',(int)$item['workspace_id'],$d['source'],$d['role'],$d['issue'],$d['scope'],
            $d['scope']==='song'?(int)$item['track_id']:0];
    }
    if(!$item['feedback']||!$item['asset_id']||$item['removed_at']||$item['state']!=='completed')return null;
    return ['reference',$item['family'],$item['concern']];
}

function stem_learning_matches(PDO $pdo,array $user,array $item): array
{
    $access=stem_learning_access($pdo,$user);
    $group=stem_learning_group($item);
    if(!$group)stem_library_invalid();
    $uid=(int)$user['id'];$items=[];
    if($group[0]==='reference'){
        $rows=stem_soundbase_query($pdo,"SELECT r.id,r.track_id,r.feedback,r.feedback_at,r.state,r.family,r.concern,
            a.asset_id,a.removed_at,h.paused_at FROM stem_listening_reviews r
            JOIN stem_soundbase_assets a ON a.review_id=r.id AND a.removed_at IS NULL
            LEFT JOIN stem_reference_pauses h ON h.review_id=r.id
            WHERE r.user_id=? AND r.family=? AND r.concern=? AND r.feedback<>0 ORDER BY r.id",[$uid,$group[1],$group[2]]);
    }else{
        $rows=stem_soundbase_query($pdo,"SELECT f.event_id AS id,r.track_id,r.workspace_id,f.evidence_json
            FROM stem_inspection_events f JOIN stem_inspection_runs r ON r.run_id=f.run_id AND r.user_id=f.actor_user_id
            WHERE r.user_id=? AND r.workspace_id=? AND f.phase=6 ORDER BY f.event_id",[$uid,$group[1]]);
    }
    while($row=$rows->fetch(PDO::FETCH_ASSOC)){
        if(isset($row['evidence_json']))$row['decision']=json_decode($row['evidence_json'],true,8,JSON_THROW_ON_ERROR);
        if(stem_learning_group($row)===$group&&$access((int)$row['track_id'],(int)($row['workspace_id']??0)))$items[]=$row;
    }
    return $items;
}

function stem_learning_change(PDO $pdo,array $user,array $post): array
{
    $action=$post['action']??'';$kind=$post['kind']??'';$id=$post['id']??'';
    if(!in_array($kind,['decisions','references'],true)||!is_string($id)||$id===''||
        !in_array($action,['pause','resume','forget','preview','reset'],true)||
        array_diff(array_keys($post),['action','kind','id','stamp','confirm','csrf_token']))
        throw new DomainException('Choose a saved preference.',422);
    $uid=(int)$user['id'];
    $pdo->beginTransaction();
    try{
        $lock=$pdo->getAttribute(PDO::ATTR_DRIVER_NAME)==='sqlite'?'':' FOR UPDATE';
        stem_soundbase_query($pdo,'SELECT id FROM users WHERE id=?'.$lock,[$uid])->fetchColumn();
        $item=stem_library_page($pdo,$user,['view'=>$kind,'item'=>$id])['items'][0];
        if(!stem_learning_group($item))stem_library_invalid();
        if(stem_learning_stamp($item)!==($post['stamp']??null))
            throw new DomainException('Preference changed. Reload My Soundbase.',409);
        $items=[$item];
        if($action==='preview'||$action==='reset'){
            $items=stem_learning_matches($pdo,$user,$item);
            $token=hash('sha256',implode('/',array_map('stem_learning_stamp',$items)));
            if($action==='preview'){
                $pdo->commit();
                return ['confirm'=>$token,'count'=>count($items),'songs'=>count(array_unique(array_column($items,'track_id'))),'item'=>$item];
            }
            if(!$items||$token!==($post['confirm']??null))throw new DomainException('Matching preferences changed. Review the reset again.',409);
        }
        foreach($items as $i){
            $forget=$action==='forget'||$action==='reset';
            $pause=$action==='pause';
            $paused=!empty($i['decision']['paused'])||!empty($i['paused_at']);
            if(!$forget&&$paused===$pause)throw new DomainException('Preference changed. Reload My Soundbase.',409);
            if($kind==='decisions'){
                $d=$i['decision'];
                if($forget)$d['status']='forgotten';
                if($pause)$d['paused']=true;else unset($d['paused']);
                // Preserve the idempotency token even though it never goes to the view.
                if(!isset($d['request'])){
                    $raw=stem_soundbase_query($pdo,'SELECT evidence_json FROM stem_inspection_events WHERE event_id=? AND actor_user_id=? AND phase=6',[$i['id'],$uid])->fetchColumn();
                    $d['request']=json_decode($raw,true,8,JSON_THROW_ON_ERROR)['request'];
                }
                stem_soundbase_query($pdo,'UPDATE stem_inspection_events SET evidence_json=? WHERE event_id=? AND actor_user_id=? AND phase=6',
                    [json_encode($d,JSON_THROW_ON_ERROR),$i['id'],$uid]);
            }else{
                if($pause)stem_soundbase_query($pdo,'INSERT INTO stem_reference_pauses(review_id,paused_at) VALUES (?,?)',[$i['id'],time()]);
                else stem_soundbase_query($pdo,'DELETE FROM stem_reference_pauses WHERE review_id=?',[$i['id']]);
                if($forget)stem_soundbase_query($pdo,'UPDATE stem_listening_reviews SET feedback=0,feedback_at=? WHERE id=? AND user_id=?',[time(),$i['id'],$uid]);
            }
        }
        $pdo->commit();return ['changed'=>count($items)];
    }catch(Throwable $e){if($pdo->inTransaction())$pdo->rollBack();throw $e;}
}

function stem_learning_label(array $r): string
{
    if(!isset($r['decision']))return ucfirst($r['family']).' · '.$r['concern'].' · Reference WAVs';
    $d=$r['decision'];
    return implode(' · ',array_filter([ucfirst($d['source']),$d['role'],STEM_STRATEGIES[$d['issue']],
        ['workspace'=>'Similar sources','song'=>'This song','history'=>'History only'][$d['scope']]]));
}

// Describe observed choices. A pattern is not a predicted sound quality score.
// Always show its scope and link back to evidence the artist can change.
function stem_learning_patterns(PDO $pdo,array $user): array
{
    $uid=(int)$user['id'];$access=stem_learning_access($pdo,$user);
    $patterns=[];
    $rows=stem_soundbase_query($pdo,"SELECT r.id,r.track_id,r.family,r.concern,r.feedback,a.recipe
        FROM stem_listening_reviews r JOIN stem_soundbase_assets a ON a.review_id=r.id AND a.removed_at IS NULL
        LEFT JOIN stem_reference_pauses h ON h.review_id=r.id
        WHERE r.user_id=? AND r.state='completed' AND r.feedback IN (1,-1) AND h.review_id IS NULL
        ORDER BY r.feedback_at DESC,r.id DESC",[$uid]);
    while($row=$rows->fetch(PDO::FETCH_ASSOC)){
        $key=$row['family'].'/'.$row['concern'];
        if(isset($patterns[$key])||!$access((int)$row['track_id']))continue;
        $patterns[$key]=['title'=>stem_learning_label($row),'view'=>'references','item'=>$row['id'],
            'vote'=>(int)$row['feedback'],'recipe'=>$row['recipe']];
    }
    $rows=stem_soundbase_query($pdo,"SELECT f.event_id,r.workspace_id,r.track_id,t.title,f.evidence_json
        FROM stem_inspection_events f JOIN stem_inspection_runs r ON f.run_id=r.run_id AND f.actor_user_id=r.user_id
        JOIN tracks t ON t.id=r.track_id AND t.workspace_id=r.workspace_id
        WHERE r.user_id=? AND f.phase=6 ORDER BY f.created_at DESC,f.event_id DESC LIMIT 512",[$uid]);
    while($row=$rows->fetch(PDO::FETCH_ASSOC)){
        $d=json_decode($row['evidence_json'],true,8,JSON_THROW_ON_ERROR);
        if($d['status']!=='active'||!empty($d['paused'])||$d['scope']==='history'||!$access((int)$row['track_id'],(int)$row['workspace_id']))continue;
        $record=['decision'=>$d]+$row;
        $key=json_encode(stem_learning_group($record),JSON_THROW_ON_ERROR);
        $patterns[$key]??=['title'=>stem_learning_label($record),'view'=>'decisions','item'=>$row['event_id'],
            'song'=>$d['scope']==='song'?$row['title']:null,'accept'=>0,'adjust'=>0,'reject'=>0,'amounts'=>[],'unit'=>$d['issue']==='balance'&&$d['source']==='stem'?'% pan':'dB'];
        $patterns[$key][$d['choice']]++;
        if($d['choice']!=='reject')$patterns[$key]['amounts'][]=$d['amount'];
    }
    return array_values($patterns);
}

// Revision preferences are deliberately song-specific. Never return the original note.
function stem_revision_preferences(PDO $p,array $artist): array
{
    $query=stem_soundbase_query($p,'SELECT e.edit_id,e.stem_id,e.amount,e.control,e.details,e.learning,e.version,e.media_revision,
        n.track_id,n.workspace_id,t.title FROM stem_revision_edits e JOIN stem_revision_notes n ON n.note_id=e.note_id
        JOIN tracks t ON t.id=n.track_id AND t.workspace_id=n.workspace_id
        WHERE n.user_id=? AND e.learning IN (1,2) AND e.kept=1 AND e.undone=0 ORDER BY e.created_at DESC,e.edit_id DESC LIMIT 512',
        [(int)$artist['id']]);
    $out=[];$contexts=[];
    foreach($query->fetchAll(PDO::FETCH_ASSOC) as $row){
        $track=(int)$row['track_id'];
        try{$ctx=$contexts[$track]??=stem_inspection_context($p,$artist,$track);}
        catch(DomainException){continue;}
        if($ctx['revision']!==$row['media_revision']||!isset($ctx['keys']['stem-'.$row['stem_id']]))continue;
        $detail=json_decode($row['details'],true);
        $row['start']=$detail['start'];
        if(isset($detail['mixVersion']))$row['mix_version']=$detail['mixVersion'];
        unset($row['details']);
        $out[]=$row;
    }
    return $out;
}
