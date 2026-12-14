<?php
declare(strict_types=1);

// Build the document only from the owner's persisted records. Labels are local
// to the document, including links between takes and review-derived assets.
function stem_report_labels(array $keys): array
{
    natsort($keys);
    $labels=[];$number=0;
    foreach($keys as $key)$labels[$key]=match($key){
        'master'=>'Saved song','mix'=>'Current mix',default=>'Stem '.(++$number)
    };
    return $labels;
}

function stem_report_snapshot(array $ev,array $labels): array
{
    $raw=$ev['source']??[];
    $result=['kind'=>in_array($raw['kind']??'',['master','mix','recording','take','reaper','stem','pending'],true)?$raw['kind']:'unknown'];
    foreach(['added','modified','stems'] as $field)if(isset($raw[$field]))$result[$field]=(int)$raw[$field];
    if(in_array($raw['role']??'', ['Vocal','Vocals','Drums','Percussion','Bass','Guitar','Keys','Synth','Other'],true))$result['role']=$raw['role'];
    if(isset($raw['parent']))$result['parent']=$labels[$raw['parent']]??'Other source';
    return $result;
}

// The timeline is track-wide at preparation time. Never fold another report,
// credit text, raw ledger changes or a provider response into the export.
function stem_report_timeline(PDO $pdo,array $user,array $ctx,array $labels): array
{
    $timeline=[];$gaps=[];$before=null;$reviews=[];
    for($page=0;$page<5;$page++){
        $history=stem_inspection_history($pdo,$user,$ctx,['revision'=>$ctx['revision'],'before'=>$before],false);
        $gaps=array_merge($gaps,$history['gaps']);
        foreach($history['items'] as $e){
            $item=['kind'=>$e['kind'],'at'=>$e['at']];
            if(isset($e['key']))$item['source']=$labels[$e['key']]??'Other source';
            if($e['group']==='sources'){
                $item+=stem_report_snapshot($e,$labels);
            }elseif($e['group']==='edits'){
                $item['sources']=array_map(static fn($k)=>$labels[$k]??'Other source',$e['keys']??[]);
                $item['controls']=$e['controls']??[];
                if(isset($e['position']))$item['position']=$e['position'];
            }elseif($e['group']==='listening'){
                $reviews[$e['review']]??=count($reviews)+1;
                $item['review']=$reviews[$e['review']];
                // stem_history_listening already constrains these labels to its enums.
                $item+=array_intersect_key($e,array_flip(['current','variant','from','to','state','family',
                    'concern','recipe','applied','preference']));
            }elseif($e['group']!=='credits')continue;
            $timeline[]=$item;
        }
        $before=$history['before'];
        if(!$before)break;
    }
    usort($timeline,static fn($a,$b)=>($a['at']<=>$b['at'])?:strcmp(json_encode($a),json_encode($b)));
    return ['timeline'=>$timeline,'unavailable'=>array_values(array_unique($gaps)),'earlierItemsOmitted'=>array_keys($before)];
}

function stem_report_decisions(PDO $pdo,string $id,int $user,array $labels): array
{
    // Do not use the recent-choices UI slice. Include every linked comparison
    // for this one report, even after its learning influence has ended.
    $rows=stem_soundbase_query($pdo,"SELECT f.source_key,f.marker_no,f.created_at,f.evidence_json,
        p.evidence_json AS preview,m.code
        FROM stem_inspection_events f
        JOIN stem_inspection_events p ON p.event_id=f.parent_event AND p.phase=5 AND p.actor_user_id=f.actor_user_id
            AND p.run_id=f.run_id AND p.source_key=f.source_key AND p.marker_no=f.marker_no
        JOIN stem_inspection_events s ON s.event_id=p.parent_event AND s.phase=4 AND s.actor_user_id=f.actor_user_id
            AND s.run_id=f.run_id AND s.source_key=f.source_key
        JOIN stem_inspection_markers m ON m.run_id=f.run_id AND m.source_key=f.source_key AND m.marker_no=f.marker_no
        WHERE f.run_id=? AND f.actor_user_id=? AND f.phase=6 AND f.schema_version=1 AND p.schema_version=1
        ORDER BY f.created_at,f.event_id",[$id,$user]);
    $decisions=[];
    foreach($rows->fetchAll(PDO::FETCH_ASSOC) as $row){
        $d=json_decode($row['evidence_json'],true,8,JSON_THROW_ON_ERROR);
        $p=json_decode($row['preview'],true,8,JSON_THROW_ON_ERROR);
        if(!isset($labels[$row['source_key']])||!in_array($d['choice']??null,['accept','adjust','reject'],true)
            ||!in_array($d['scope']??null,['history','song','workspace'],true)
            ||!in_array($d['status']??null,['active','undone','forgotten'],true)
            ||!in_array($p['mode']??null,['solo','mix','master'],true))
            throw new DomainException('Incomplete correction record. Inspect the song again.',409);
        $pan=$row['code']==='balance'&&$p['mode']!=='master';
        $decisions[]=['source'=>$labels[$row['source_key']],'marker'=>(int)$row['marker_no']+1,'issue'=>$d['issue']??$row['code'],
            'at'=>(int)$row['created_at'],'from'=>(int)$p['from'],'to'=>(int)$p['to'],'mode'=>$p['mode'],
            'choice'=>$d['choice'],'scope'=>$d['scope'],'status'=>$d['status'],
            'unit'=>$pan?'percent pan':($d['issue']==='compression'?'dB below peak':'dB reduction'),'suggested'=>(int)$p['suggested']/($pan?1:10),
            'compared'=>(int)$d['amount']/($pan?1:10),'priorChoices'=>count($p['based_on']),
            'before'=>stem_correction_reading($p['before']),'after'=>stem_correction_reading($p['after']),
            'wavSha256'=>preg_match('/\A[a-f0-9]{64}\z/',$p['wav']??'')?$p['wav']:null];
        if(isset($p['trial'])){
            $decisions[array_key_last($decisions)]['trial']=[
                'winner'=>$p['trial']['winner'],'blind'=>$p['trial']['blind'],
                'standard'=>stem_correction_reading($p['trial']['standard']),
                'personal'=>stem_correction_reading($p['trial']['personal'])];
        }
        if(!empty($d['paused']))$decisions[array_key_last($decisions)]['paused']=true;
    }
    $expected=stem_soundbase_query($pdo,'SELECT COUNT(*) FROM stem_inspection_events WHERE run_id=? AND actor_user_id=? AND phase=6',[$id,$user])->fetchColumn();
    if(count($decisions)!==(int)$expected)throw new DomainException('A correction link is incomplete. Prepare an inspection summary instead.',409);
    return $decisions;
}

function stem_report_document(PDO $pdo,array $user,array $ctx,array $run,string $scope): array
{
    [$uid,$workspace,$track]=$ctx['scope'];
    $id=$run['run_id'];$private=$scope==='production';
    $read=stem_inspection_handle($pdo,$user,$track,['action'=>'read','id'=>$id]);
    $clean=stem_inspection_validate($read+['version'=>(int)$run['schema_version']],$ctx);
    if(count($clean)!==(int)$run['source_count'])throw new DomainException('Incomplete inspection. Scan again.',409);
    $keys=array_keys($clean);natsort($keys);
    $labels=stem_report_labels($keys);
    $doc=['schema'=>'vp3.studio.report.v1','scope'=>$scope,'inspection'=>hash('sha256','inspection/'.$id),
        'savedAt'=>(int)$run['created_at'],'skipped'=>(int)$run['skipped'],
        'units'=>'UTC Unix seconds for dates. Milliseconds on the source clock for findings and on the audition clock for corrections. Peak in dBFS, loudness in LUFS. Pattern scores range from 0 to 1000.',
        'limits'=>'Browser measurements and pattern similarity cannot establish authorship, rights or AI use. Individual stems are outside the full-song screening model’s training domain.',
        'sources'=>[]];
    $snapshots=[];$totals=null;
    if($private){
        // Keep the selected sources numbered the same across both exports.
        // The production timeline can also reference uninspected takes or the mix.
        $other=0;
        foreach($ctx['keys'] as $key=>$_)$labels[$key]??=match($key){
            'mix'=>'Session mix','master'=>'Saved song',default=>'Other stem '.(++$other)
        };
        $rows=stem_soundbase_query($pdo,"SELECT source_key,evidence_json FROM stem_inspection_events
            WHERE run_id=? AND actor_user_id=? AND phase=4 AND kind='provenance' AND schema_version=1 AND marker_no IS NULL",[$id,$uid]);
        foreach($rows->fetchAll(PDO::FETCH_ASSOC) as $row){
            $ev=json_decode($row['evidence_json'],true,8,JSON_THROW_ON_ERROR);
            $snapshots[$row['source_key']]=stem_report_snapshot($ev,$labels);
            foreach(['credits','edits','mixes','reviews'] as $field)$totals[$field]=isset($ev['project'][$field])?(int)$ev['project'][$field]:null;
        }
    }
    $markers=0;
    foreach($keys as $key){
        $s=$clean[$key];
        $source=['label'=>$labels[$key],'kind'=>str_starts_with($key,'stem-')?'stem':$key,'metrics'=>$s['metrics'],
            'markers'=>$s['events'],'screening'=>$s['origin']??null];
        $markers+=count($s['events']);
        foreach($s['origin']['sections']??[] as $part)if($part['score']>=950)$markers++;
        if($private){
            $source['savedSource']=$snapshots[$key]??null;
            $source['fingerprint']=$s['fingerprint'];
        }
        $doc['sources'][]=$source;
    }
    if($markers!==(int)$run['finding_count'])throw new DomainException('Incomplete marker record. Scan again.',409);
    if($private){
        $gaps=[];
        $titles=stem_history_rows($pdo,'SELECT title FROM tracks WHERE id=? AND workspace_id=?',[$track,$workspace],'song title',$gaps);
        $doc['title']=(string)($titles[0]['title']??'');
        $production=stem_report_timeline($pdo,$user,$ctx,$labels);
        $production['unavailable']=array_merge($production['unavailable'],array_keys($gaps));
        $doc['production']=['atInspection'=>$totals,'decisions'=>stem_report_decisions($pdo,$id,$uid,$labels)]+$production;
    }
    return $doc;
}

function stem_report_handle(PDO $pdo,array $user,array $ctx,array $input): array
{
    $id=$input['id']??null;
    $verify=$input['action']==='verify_report';
    $field=$verify?'sha256':'scope';
    if(!is_string($id)||!preg_match('/\A[a-f0-9]{64}\z/',$id)||!is_string($input[$field]??null)
        ||array_diff(array_keys($input),['track','action','id',$field])
        ||($verify?!preg_match('/\A[a-f0-9]{64}\z/',$input[$field]):!in_array($input[$field],['inspection','production'],true)))
        throw new DomainException('Choose a saved inspection and report format.',422);
    $uid=$ctx['scope'][0];
    $pdo->beginTransaction();
    try{
        $lock=$pdo->getAttribute(PDO::ATTR_DRIVER_NAME)==='sqlite'||$verify?'':' FOR UPDATE';
        $run=stem_soundbase_query($pdo,'SELECT run_id,media_revision,schema_version,created_at,source_count,finding_count,skipped
            FROM stem_inspection_runs WHERE user_id=? AND workspace_id=? AND track_id=? AND run_id=?'.$lock,
            [...$ctx['scope'],$id])->fetch(PDO::FETCH_ASSOC);
        if(!$run)throw new DomainException('Inspection unavailable.',404);
        if($verify)$sha=$input['sha256'];
        else{
            if($run['media_revision']!==$ctx['revision'])throw new DomainException('Earlier recording revision. Inspect the current audio first.',409);
            $doc=stem_report_document($pdo,$user,$ctx,$run,$input['scope']);
            $json=json_encode($doc,JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR)."\n";
            $sha=hash('sha256',$json);
        }
        $event=hash('sha256',"report-v1/$id/$sha");
        $existing=stem_soundbase_query($pdo,"SELECT created_at,evidence_json FROM stem_inspection_events
            WHERE run_id=? AND event_id=? AND actor_user_id=? AND phase=7 AND kind='report' AND schema_version=1",
            [$id,$event,$uid])->fetch(PDO::FETCH_ASSOC);
        if($existing){
            $receipt=json_decode($existing['evidence_json'],true,5,JSON_THROW_ON_ERROR);
            if(!hash_equals($sha,$receipt['sha256']))throw new DomainException('Report verification unavailable.',409);
            $at=(int)$existing['created_at'];
        }elseif(!$verify){
            // The schema anchors an event to a source. The digest covers the entire saved run.
            $key=stem_soundbase_query($pdo,'SELECT source_key FROM stem_inspection_sources WHERE run_id=? ORDER BY source_key LIMIT 1',[$id])->fetchColumn();
            $at=time();
            $receipt=['schema'=>$doc['schema'],'scope'=>$doc['scope'],'sha256'=>$sha,'sources'=>count($doc['sources']),
                'findings'=>(int)$run['finding_count'],'decisions'=>count($doc['production']['decisions']??[]),
                'historyEntries'=>count($doc['production']['timeline']??[])];
            stem_soundbase_query($pdo,"INSERT INTO stem_inspection_events
                (event_id,run_id,source_key,phase,kind,schema_version,actor_user_id,created_at,evidence_json)
                VALUES(?,?,?,7,'report',1,?,?,?)",[$event,$id,$key,$uid,$at,json_encode($receipt,JSON_THROW_ON_ERROR)]);
        }
        if(stem_inspection_context($pdo,$user,$ctx['scope'][2])!==$ctx)throw new DomainException('Recording changed. Reload Studio.',409);
        $pdo->commit();
        if($verify&&!$existing)return ['matched'=>false];
        $meta=['firstPrepared'=>$at,'scope'=>$receipt['scope'],'current'=>$run['media_revision']===$ctx['revision']];
        return ($verify?['matched'=>true]:['document'=>$json,'sha256'=>$sha])+$meta;
    }catch(Throwable $e){if($pdo->inTransaction())$pdo->rollBack();throw $e;}
}
