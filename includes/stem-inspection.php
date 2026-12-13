<?php
declare(strict_types=1);
require_once __DIR__.'/stem-soundbase.php';

// These are owner-submitted browser measurements, never provider receipts.
function stem_inspection_context(PDO $pdo,array $user,int $track): array
{
    $workspace=stem_soundbase_artist($pdo,$track,$user);
    if(!$workspace)throw new DomainException('Only the artist owner can manage saved inspections.',403);
    $master=stem_soundbase_query($pdo,'SELECT audio_path,updated_at FROM tracks WHERE id=? AND workspace_id=?',
        [$track,$workspace])->fetch(PDO::FETCH_ASSOC);
    if(!$master)throw new DomainException('Song access changed.',403);
    $sources=stem_soundbase_query($pdo,'SELECT s.id,s.file_path,s.updated_at,s.rpp_fx_summary,s.workspace_id,p.workspace_id AS project_workspace
        FROM track_stems s LEFT JOIN track_projects p ON p.id=s.project_id AND p.track_id=s.track_id
        WHERE s.track_id=? AND s.is_active=1 ORDER BY s.id',[$track])->fetchAll(PDO::FETCH_ASSOC);
    $keys=['master'=>true];
    foreach($sources as $row){
        if((int)$row['workspace_id']!==$workspace||(int)$row['project_workspace']!==$workspace||
            preg_match('/Library tempo:\s*[0-9.]+\s*BPM/i',(string)$row['rpp_fx_summary']))
            throw new DomainException('Only sources owned by this artist workspace can be saved.',403);
        if(!str_contains((string)$row['rpp_fx_summary'],'Empty recording track'))$keys['stem-'.(int)$row['id']]=true;
    }
    if(count($keys)>1)$keys['mix']=true;
    $scope=[(int)$user['id'],$workspace,$track];
    return ['scope'=>$scope,'keys'=>$keys,'revision'=>hash('sha256',json_encode([$scope,$master,$sources],JSON_THROW_ON_ERROR))];
}

function stem_inspection_validate(array $input,array $ctx): array
{
    $bad=static function(): never {throw new DomainException('Invalid inspection data. Run a new inspection.',422);};
    $number=static fn($v,$low,$high)=> (is_int($v)||is_float($v))&&is_finite($v)&&$v>=$low&&$v<=$high;
    if(($input['revision']??'')!==$ctx['revision'])throw new DomainException('Song or stems changed. Reload Studio before saving.',409);
    $sources=$input['sources']??null;
    if(($input['version']??0)!==1||!is_array($sources)||!array_is_list($sources)||!$sources||count($sources)>128
        ||!is_int($input['skipped']??null)||!$number($input['skipped'],0,4096))$bad();
    $clean=[];
    foreach($sources as $s){
        $key=$s['key']??null;
        if(!is_string($key)||!isset($ctx['keys'][$key])||isset($clean[$key])||!is_string($s['fingerprint']??null)
            ||!preg_match('/\A[a-f0-9]{64}\z/D',$s['fingerprint']))$bad();
        $m=[];
        foreach(['duration'=>[1,1200000],'channels'=>[1,2],'peakAt'=>[0,1200000],'fullScale'=>[0,115200000],
                 'quietMs'=>[0,1200000],'omitted'=>[0,6000000]] as $field=>$range){
            if(!is_int($s[$field]??null)||!$number($s[$field],...$range))$bad();
            $m[$field]=$s[$field];
        }
        if(max($m['peakAt'],$m['quietMs'])>$m['duration']||!$number($s['quietPct']??null,0,100))$bad();
        $m['quietPct']=$s['quietPct'];
        foreach(['peak'=>[-1000,100],'lufs'=>[-150,120],'rightPct'=>[0,100],'correlation'=>[-1,1],'crest'=>[0,150]] as $field=>$range){
            $value=$s[$field]??null;
            if($value!==null&&!$number($value,...$range))$bad();
            $m[$field]=$value;
        }
        if(!is_array($s['wave']??null)||!array_is_list($s['wave'])||count($s['wave'])!==96)$bad();
        foreach($s['wave'] as $point)if(!is_int($point)||!$number($point,0,100))$bad();
        $m['wave']=$s['wave'];
        if(!is_array($s['bands']??null)||!array_is_list($s['bands'])||count($s['bands'])!==5)$bad();
        foreach($s['bands'] as $band)if(!$number($band,0,100))$bad();
        $m['bands']=$s['bands'];
        if(!is_array($s['events']??null)||!array_is_list($s['events'])||!$s['events']||count($s['events'])>80)$bad();
        $events=[];
        foreach($s['events'] as $e){
            if(!is_array($e)||!in_array($e['code']??'',['clip','peak','gap','silence','silent','balance','phase','dc'],true)
                ||!is_int($e['from']??null)||!is_int($e['to']??null)||$e['from']<0||$e['from']>=$e['to']||$e['to']>$m['duration']
                ||!$number($e['value']??null,-1000,115200000))$bad();
            $events[]=['code'=>$e['code'],'from'=>$e['from'],'to'=>$e['to'],'value'=>$e['value']];
        }
        $clean[$key]=['fingerprint'=>$s['fingerprint'],'metrics'=>$m,'events'=>$events];
    }
    ksort($clean);
    return $clean;
}

function stem_inspection_save(PDO $pdo,array $user,int $track,array $input): string
{
    $ctx=stem_inspection_context($pdo,$user,$track);
    $clean=stem_inspection_validate($input,$ctx);
    $id=hash('sha256',json_encode(['inspection-v1',$ctx['revision'],$input['skipped'],$clean],JSON_THROW_ON_ERROR));
    $pdo->beginTransaction();
    try{
        $lock=$pdo->getAttribute(PDO::ATTR_DRIVER_NAME)==='sqlite'?'':' FOR UPDATE';
        stem_soundbase_query($pdo,'SELECT id FROM users WHERE id=?'.$lock,[$ctx['scope'][0]])->fetchColumn();
        if(stem_inspection_context($pdo,$user,$track)!==$ctx)throw new DomainException('Recording changed. Refresh Studio.',409);
        $saved=stem_soundbase_query($pdo,'SELECT run_id FROM stem_inspection_runs WHERE user_id=? AND workspace_id=? AND track_id=?',$ctx['scope'])->fetchAll(PDO::FETCH_COLUMN);
        if(in_array($id,$saved,true)){$pdo->commit();return $id;}
        if(count($saved)>=30)throw new DomainException('Remove an older inspection before saving another.',409);
        $count=array_sum(array_map(static fn($row)=>count($row['events']),$clean));
        stem_soundbase_query($pdo,"INSERT INTO stem_inspection_runs
            (run_id,user_id,workspace_id,track_id,media_revision,schema_version,engine,created_at,source_count,finding_count,skipped)
            VALUES(?,?,?,?,?,1,'browser-dsp-1',?,?,?,?)",[$id,...$ctx['scope'],$ctx['revision'],time(),count($clean),$count,$input['skipped']]);
        $source=$pdo->prepare('INSERT INTO stem_inspection_sources
            (run_id,source_key,source_kind,stem_id,fingerprint,duration_ms,metrics_json) VALUES(?,?,?,?,?,?,?)');
        $marker=$pdo->prepare('INSERT INTO stem_inspection_markers
            (run_id,source_key,marker_no,code,from_ms,to_ms,reading) VALUES(?,?,?,?,?,?,?)');
        foreach($clean as $key=>$row){
            $stem=str_starts_with($key,'stem-')?(int)substr($key,5):null;
            $source->execute([$id,$key,$stem?'stem':$key,$stem,$row['fingerprint'],$row['metrics']['duration'],json_encode($row['metrics'],JSON_THROW_ON_ERROR)]);
            foreach($row['events'] as $i=>$event)$marker->execute([$id,$key,$i,...array_values($event)]);
        }
        $pdo->commit();return $id;
    }catch(Throwable $e){if($pdo->inTransaction())$pdo->rollBack();throw $e;}
}

function stem_inspection_handle(PDO $pdo,array $user,int $track,array $input): array
{
    $ctx=stem_inspection_context($pdo,$user,$track);
    $where=' WHERE user_id=? AND workspace_id=? AND track_id=?';
    $action=$input['action']??'';
    if($action==='save')return ['id'=>stem_inspection_save($pdo,$user,$track,$input)];
    if($action==='list')return ['revision'=>$ctx['revision'],'runs'=>stem_soundbase_query($pdo,
        'SELECT run_id,media_revision,created_at,source_count,finding_count,skipped FROM stem_inspection_runs'.$where.
        ' ORDER BY created_at DESC,run_id DESC LIMIT 30',$ctx['scope'])->fetchAll(PDO::FETCH_ASSOC)];
    $id=$input['id']??null;
    if(!in_array($action,['read','remove'],true)||!is_string($id)||!preg_match('/\A[a-f0-9]{64}\z/D',$id))
        throw new DomainException('Unknown inspection.',422);
    $params=[...$ctx['scope'],$id];$where.=' AND run_id=?';
    if($action==='remove'){
        $deleted=stem_soundbase_query($pdo,'DELETE FROM stem_inspection_runs'.$where,$params);
        if(!$deleted->rowCount())throw new DomainException('Inspection unavailable.',404);
        return ['removed'=>true];
    }
    $run=stem_soundbase_query($pdo,'SELECT media_revision,skipped,schema_version FROM stem_inspection_runs'.$where,$params)->fetch(PDO::FETCH_ASSOC);
    if(!$run)throw new DomainException('Inspection unavailable.',404);
    if($run['media_revision']!==$ctx['revision']||(int)$run['schema_version']!==1)
        throw new DomainException('This report belongs to a different recording revision. Inspect again.',409);
    $sources=[];
    foreach(stem_soundbase_query($pdo,'SELECT source_key,fingerprint,metrics_json FROM stem_inspection_sources WHERE run_id=? ORDER BY source_key',[$id])->fetchAll(PDO::FETCH_ASSOC) as $s){
        $key=$s['source_key'];
        $sources[$key]=['key'=>$key,'fingerprint'=>$s['fingerprint'],'events'=>[]]+json_decode($s['metrics_json'],true,6,JSON_THROW_ON_ERROR);
    }
    foreach(stem_soundbase_query($pdo,'SELECT source_key,code,from_ms,to_ms,reading FROM stem_inspection_markers WHERE run_id=? ORDER BY source_key,marker_no',[$id])->fetchAll(PDO::FETCH_ASSOC) as $e){
        $sources[$e['source_key']]['events'][]=['code'=>$e['code'],'from'=>(int)$e['from_ms'],'to'=>(int)$e['to_ms'],'value'=>(float)$e['reading']];
    }
    return ['revision'=>$run['media_revision'],'sources'=>array_values($sources),'skipped'=>(int)$run['skipped']];
}
