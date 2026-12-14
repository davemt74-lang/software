<?php
declare(strict_types=1);

// Only typed artist decisions can contribute to a proposal. No model or provider calls.
function stem_correction_bad(): never
{
    throw new DomainException('Invalid correction. Compare the marked passage again.',422);
}

function stem_correction_reading(mixed $m): array
{
    if(!is_array($m))stem_correction_bad();
    $clean=[];
    foreach(['peak'=>[-180,100],'rms'=>[-180,100],'right'=>[0,100],'full'=>[0,768000]] as $field=>[$min,$max]){
        $v=$m[$field]??null;
        if(!(is_int($v)||is_float($v))||!is_finite($v)||$v<$min||$v>$max||($field==='full'&&!is_int($v)))stem_correction_bad();
        $clean[$field]=$v;
    }
    return $clean;
}

function stem_correction_target(PDO $pdo,array $ctx,array $input): array
{
    $id=$input['id']??null;$key=$input['key']??null;$number=$input['marker']??null;
    if(!is_string($id)||!preg_match('/\A[a-f0-9]{64}\z/',$id)||!is_string($key)
        ||!is_int($number)||$number<0||$number>79)stem_correction_bad();
    if(!isset($ctx['keys'][$key]))throw new DomainException('Saved marker unavailable. Save a current report.',404);
    $row=stem_soundbase_query($pdo,"SELECT r.media_revision,s.source_kind,s.fingerprint,s.duration_ms,s.metrics_json,
        m.code,m.reading,m.from_ms,m.to_ms,p.event_id,p.evidence_json
        FROM stem_inspection_runs r JOIN stem_inspection_sources s ON r.run_id=s.run_id
        JOIN stem_inspection_markers m ON m.run_id=s.run_id AND m.source_key=s.source_key
        JOIN stem_inspection_events p ON p.run_id=s.run_id AND p.source_key=s.source_key AND p.phase=4
            AND p.actor_user_id=r.user_id AND p.marker_no IS NULL
        WHERE r.user_id=? AND r.workspace_id=? AND r.track_id=? AND r.run_id=? AND s.source_key=? AND m.marker_no=?",
        [...$ctx['scope'],$id,$key,$number])->fetch(PDO::FETCH_ASSOC);
    if(!$row)throw new DomainException('Saved marker unavailable. Save a current report.',404);
    if($row['media_revision']!==$ctx['revision']||($input['fingerprint']??null)!==$row['fingerprint'])
        throw new DomainException('Source changed. Inspect the current audio.',409);
    $kind=$row['source_kind'];$issue=$row['code'];
    if(!in_array($issue,['peak','clip','balance'],true)||($kind==='mix'&&$issue==='balance'))stem_correction_bad();
    $role=json_decode($row['evidence_json'],true,8,JSON_THROW_ON_ERROR)['source']['role']??'';
    $base=match($issue){
        'balance'=>min(40,max(10,(int)round(abs((float)$row['reading'])*1.5))),
        'peak'=>min(60,max(10,(int)round(((float)$row['reading']+1.5)*10))),
        'clip'=>30
    };
    return stem_strategy_target($pdo,$ctx,['run'=>$id,'key'=>$key,'marker'=>$number,'parent'=>$row['event_id'],'source'=>$kind,
        'role'=>$role,'issue'=>$issue,'base'=>$base,'at'=>(int)$row['from_ms'],'end'=>(int)$row['to_ms'],'duration'=>(int)$row['duration_ms']],$row,$input);
}

function stem_correction_proposal(PDO $pdo,array $ctx,array $target): array
{
    [$uid,$workspace,$track]=$ctx['scope'];
    $rows=stem_soundbase_query($pdo,"SELECT r.track_id,f.event_id,f.created_at,f.evidence_json
        FROM stem_inspection_runs r JOIN stem_inspection_events f ON f.run_id=r.run_id AND f.actor_user_id=r.user_id
        WHERE r.user_id=? AND r.workspace_id=? AND f.phase=6 ORDER BY f.created_at DESC,f.event_id DESC LIMIT 512",[$uid,$workspace]);
    $access=stem_learning_access($pdo,['id'=>$uid]);
    $eligible=[];$reasons=[];$refs=[];$total=2*$target['base'];$weights=2;
    foreach($rows->fetchAll(PDO::FETCH_ASSOC) as $row){
        $d=json_decode($row['evidence_json'],true,8,JSON_THROW_ON_ERROR);
        $same=(int)$row['track_id']===$track;
        if(($d['status']??'')!=='active'||!empty($d['paused'])||!($d['scope']==='workspace'||($same&&$d['scope']==='song'))
            ||$d['source']!==$target['source']||$d['role']!==$target['role']||$d['issue']!==$target['issue']
            ||!$access((int)$row['track_id'],$workspace))continue;
        $eligible[]=['d'=>$d,'id'=>$row['event_id'],'same'=>$same,
            'time'=>$d['sequence']??((int)$row['created_at']*1000000)];
    }
    usort($eligible,static fn($a,$b)=>$b['time']<=>$a['time']);
    $losses=0;
    foreach(array_slice($eligible,0,3) as $match){
        if(($match['d']['trialWinner']??'')!=='standard')break;
        $losses++;
    }
    $suspended=$losses===3;
    foreach($suspended?[]:array_slice($eligible,0,12) as $match){
        ['d'=>$d,'same'=>$same]=$match;
        $weight=($same?2:1)/(1+count($refs)*.25);
        $total+=$weight*($d['choice']==='reject'?$d['amount']*.5:$d['amount']);
        $weights+=$weight;$refs[]=$match['id'];
        $reasons[]=['choice'=>$d['choice'],'amount'=>$d['amount'],'sameSong'=>$same,'weight'=>round($weight,3)];
    }
    $amount=min($target['max']??60,max($target['min']??1,(int)round($total/$weights)));
    $held=$suspended?array_column(array_slice($eligible,0,3),'id'):[];
    return ['amount'=>$amount,'count'=>count($refs),'stamp'=>hash('sha256',json_encode([$target,$amount,$refs,$held],JSON_THROW_ON_ERROR)),
        'suspended'=>$suspended,'refs'=>$refs,'base'=>$target['base'],'reasons'=>$reasons];
}

function stem_correction_insert(PDO $pdo,array $ctx,array $input): array
{
    $t=stem_correction_target($pdo,$ctx,$input);
    $choice=$input['choice']??'';$scope=$input['scope']??'';$mode=$input['mode']??'';
    $from=$input['from']??null;$to=$input['to']??null;$amount=$input['amount']??null;
    $nonce=$input['nonce']??'';$wav=$input['wav']??'';
    if(!is_string($nonce)||!preg_match('/\A[a-f0-9]{32}\z/',$nonce)||!is_int($amount)||$amount<($t['min']??1)||$amount>($t['max']??60)||
        (isset($t['vocal'])&&$mode!=='mix')||
        !in_array($choice,['accept','adjust','reject'],true)||!in_array($scope,['history','song','workspace'],true)||
        !in_array($mode,match($t['source']){'master'=>['master'],'stem'=>['solo','mix'],default=>['mix']},true)||
        !is_int($from)||!is_int($to)||$from<0||$to-$from<400||$to-$from>8000||$to>1200000||
        ($t['source']!=='stem'&&($from>=$t['end']||$to<=$t['at']||$to>$t['duration']))||
        ($mode==='master'&&$choice!=='reject'?(!is_string($wav)||!preg_match('/\A[a-f0-9]{64}\z/',$wav)):$wav!==''))stem_correction_bad();
    $before=stem_correction_reading($input['before']??null);$after=stem_correction_reading($input['after']??null);
    $preview=hash('sha256',"preview-v1/{$t['parent']}/{$t['marker']}/$nonce");
    $decision=hash('sha256',"feedback-v1/$preview");
    $trial=$input['trial']??null;
    if($trial!==null&&!is_array($trial))stem_correction_bad();
    $identity=[$amount,$scope,$choice,$mode,$from,$to,$before,$after,$wav];
    if(isset($t['min'])||$trial!==null)$identity[]=[$t['issue'],$t['vocal']??null,$trial];
    $request=hash('sha256',json_encode($identity,JSON_THROW_ON_ERROR));
    $seen=stem_soundbase_query($pdo,'SELECT evidence_json FROM stem_inspection_events WHERE event_id=? AND run_id=? AND actor_user_id=?',
        [$decision,$t['run'],$ctx['scope'][0]])->fetchColumn();
    if($seen!==false){
        if(json_decode($seen,true,8,JSON_THROW_ON_ERROR)['request']!==$request)throw new DomainException('Review already recorded.',409);
        return ['decision'=>$decision];
    }
    $proposal=stem_correction_proposal($pdo,$ctx,$t);
    if(($input['stamp']??null)!==$proposal['stamp'])throw new DomainException('Previous choices changed. Compare again.',409);
    if($choice!=='reject'&&($amount!==$proposal['amount'])!==($choice==='adjust'))stem_correction_bad();
    $count=stem_soundbase_query($pdo,'SELECT COUNT(*) FROM stem_inspection_events WHERE run_id=? AND phase=6',[$t['run']])->fetchColumn();
    if((int)$count>=256)throw new DomainException('Review limit reached for this report.',409);
    $evidence=compact('mode','from','to','before','after','wav')+['base'=>$proposal['base'],'suggested'=>$proposal['amount'],'based_on'=>$proposal['refs']];
    $feedback=compact('choice','amount','scope','request')+['status'=>'active','source'=>$t['source'],'role'=>$t['role'],'issue'=>$t['issue']];
    $feedback['sequence']=(int)round(microtime(true)*1000000);
    if($proposal['suspended'])$evidence['suspended']=true;
    if($trial!==null){
        $evidence['trial']=stem_trial($trial,$proposal,$choice,$amount,$after);
        $feedback['trialWinner']=$evidence['trial']['winner'];
    }
    $now=time();
    foreach([[$preview,5,'preview',$t['parent'],$evidence],[$decision,6,'feedback',$preview,$feedback]] as [$eid,$phase,$kind,$parent,$body]){
        stem_soundbase_query($pdo,'INSERT INTO stem_inspection_events
            (event_id,run_id,source_key,marker_no,phase,kind,parent_event,schema_version,actor_user_id,created_at,evidence_json)
            VALUES(?,?,?,?,?,?,?,1,?,?,?)',[$eid,$t['run'],$t['key'],$t['marker'],$phase,$kind,$parent,$ctx['scope'][0],$now,json_encode($body,JSON_THROW_ON_ERROR)]);
    }
    return ['decision'=>$decision];
}

function stem_correction_handle(PDO $pdo,array $user,array $ctx,array $input): array
{
    $action=$input['action'];
    if($action==='correction_proposal'){
        $p=stem_correction_proposal($pdo,$ctx,stem_correction_target($pdo,$ctx,$input));
        unset($p['refs']);return $p;
    }
    $owner=" FROM stem_inspection_runs r JOIN stem_inspection_events f ON f.run_id=r.run_id AND f.actor_user_id=r.user_id
        JOIN stem_inspection_events p ON p.event_id=f.parent_event AND p.phase=5 AND p.run_id=f.run_id AND p.actor_user_id=r.user_id
        WHERE r.user_id=? AND r.workspace_id=? AND r.track_id=? AND f.phase=6";
    if($action==='corrections'){
        $items=[];
        foreach(stem_soundbase_query($pdo,'SELECT f.event_id,f.source_key,f.created_at,f.evidence_json,p.evidence_json AS preview'.
            $owner.' ORDER BY f.created_at DESC,f.event_id DESC LIMIT 100',$ctx['scope'])->fetchAll(PDO::FETCH_ASSOC) as $row){
            $d=json_decode($row['evidence_json'],true,8,JSON_THROW_ON_ERROR);
            $p=json_decode($row['preview'],true,8,JSON_THROW_ON_ERROR);
            unset($d['request'],$d['sequence'],$p['based_on']);
            $items[]=['decision'=>$row['event_id'],'key'=>$row['source_key'],'at'=>(int)$row['created_at']]+$d+$p;
        }
        return ['choices'=>$items];
    }
    $pdo->beginTransaction();
    try{
        $lock=$pdo->getAttribute(PDO::ATTR_DRIVER_NAME)==='sqlite'?'':' FOR UPDATE';
        stem_soundbase_query($pdo,'SELECT id FROM users WHERE id=?'.$lock,[$ctx['scope'][0]])->fetchColumn();
        if(stem_inspection_context($pdo,$user,$ctx['scope'][2])!==$ctx)throw new DomainException('Recording changed.',409);
        if($action==='correction_review')$result=stem_correction_insert($pdo,$ctx,$input);
        else{
            $id=$input['decision']??'';
            if(!is_string($id)||!preg_match('/\A[a-f0-9]{64}\z/',$id))stem_correction_bad();
            $raw=stem_soundbase_query($pdo,'SELECT f.evidence_json'.$owner.' AND f.event_id=?'.$lock,[...$ctx['scope'],$id])->fetchColumn();
            if(!$raw)throw new DomainException('Decision unavailable.',404);
            $d=json_decode($raw,true,8,JSON_THROW_ON_ERROR);
            if($d['status']!=='forgotten'){
                if($action!=='correction_forget'&&($d['source']==='master'||$d['choice']==='reject'))stem_correction_bad();
                $d['status']=match($action){'correction_undo'=>'undone','correction_redo'=>'active','correction_forget'=>'forgotten'};
                if($d['status']==='forgotten')unset($d['paused']);
                stem_soundbase_query($pdo,'UPDATE stem_inspection_events SET evidence_json=? WHERE event_id=? AND actor_user_id=?',
                    [json_encode($d,JSON_THROW_ON_ERROR),$id,$ctx['scope'][0]]);
            }
            $result=['status'=>$d['status']];
        }
        $pdo->commit();return $result;
    }catch(Throwable $e){if($pdo->inTransaction())$pdo->rollBack();throw $e;}
}
