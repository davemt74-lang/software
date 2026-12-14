<?php
declare(strict_types=1);

// Production history reads existing Studio records. All queries receive the
// artist, workspace and track from stem_inspection_context, never the client.
function stem_history_time(PDO $pdo,string $column): string
{
    return $pdo->getAttribute(PDO::ATTR_DRIVER_NAME)==='sqlite'
        ?"CAST(strftime('%s',$column) AS INTEGER)":"UNIX_TIMESTAMP($column)";
}

// Older installations may lack individual ledgers. A missing ledger is a gap,
// not evidence that nothing happened. Surface other database errors normally.
function stem_history_rows(PDO $pdo,string $sql,array $args,string $group,array &$gaps): array
{
    try{return stem_soundbase_query($pdo,$sql,$args)->fetchAll(PDO::FETCH_ASSOC);}
    catch(PDOException $e){
        if(!in_array($e->getCode(),['42S02','42S22'],true)
            &&!preg_match('/no such (table|column):/i',$e->getMessage()))throw $e;
        $gaps[$group]=true;
        return [];
    }
}

function stem_history_sources(PDO $pdo,array $ctx,array &$gaps): array
{
    [, $workspace,$track]=$ctx['scope'];
    $created=stem_history_time($pdo,'created_at');
    $updated=stem_history_time($pdo,'updated_at');
    $song=stem_history_rows($pdo,"SELECT $created AS added FROM tracks WHERE id=? AND workspace_id=?",
        [$track,$workspace],'song dates',$gaps);
    $facts=['master'=>['kind'=>'master','added'=>(int)($song[0]['added']??0)]];
    if(isset($ctx['keys']['mix']))$facts['mix']=['kind'=>'mix','stems'=>count($ctx['keys'])-2];
    $sources=stem_history_rows($pdo,"SELECT id,stem_role,rpp_fx_summary,rpp_track_guid,$created AS added,$updated AS modified
        FROM track_stems WHERE track_id=? AND workspace_id=? AND is_active=1 ORDER BY id",
        [$track,$workspace],'stem details',$gaps);
    foreach($sources as $row){
        $key='stem-'.(int)$row['id'];
        if(!isset($ctx['keys'][$key]))continue;
        $text=(string)$row['rpp_fx_summary'];
        $kind='stem';$parent=null;
        if(stripos($text,'V213 take archive:')!==false)$kind='pending';
        elseif(preg_match('/\bTake of stem:\s*([1-9][0-9]*)\s*$/i',$text,$m)){
            $kind='take';
            $link='stem-'.$m[1];
            if($link!==$key&&isset($ctx['keys'][$link]))$parent=$link;
        }elseif(str_starts_with($text,'Recorded input:')&&str_contains($text,'Recorded tempo:'))$kind='recording';
        elseif(trim((string)$row['rpp_track_guid'])!=='')$kind='reaper';
        $role=$row['stem_role'];
        if(!in_array($role,['Vocal','Vocals','Drums','Percussion','Bass','Guitar','Keys','Synth','Other'],true))$role='Other';
        $facts[$key]=['kind'=>$kind,'added'=>(int)$row['added'],'modified'=>(int)$row['modified'],
            'role'=>$role,'parent'=>$parent];
    }
    return $facts;
}

// Capture only the server's source metadata and project totals at explicit save.
// The source row holds the browser fingerprint. No filenames, device labels,
// prompts, credit names, PCM or credentials become part of a report.
function stem_history_snapshot(PDO $pdo,array $ctx,array $clean): array
{
    [$uid,$workspace,$track]=$ctx['scope'];
    $gaps=[];
    $facts=stem_history_sources($pdo,$ctx,$gaps);
    $totals=[];
    foreach([
        'credits'=>['track_credits WHERE track_id=? AND workspace_id=?',[$track,$workspace]],
        'edits'=>["agent_edit_events WHERE user_id=? AND project_id=? AND editor_kind='stem'",[$uid,$track]],
        'mixes'=>['stem_mix_saves WHERE user_id=? AND track_id=?',[$uid,$track]],
        'reviews'=>["stem_listening_reviews WHERE user_id=? AND track_id=? AND state='completed'",[$uid,$track]]
    ] as $name=>[$sql,$params]){
        $count=stem_history_rows($pdo,'SELECT COUNT(*) AS n FROM '.$sql,$params,$name,$gaps);
        $totals[$name]=$count?(int)$count[0]['n']:null;
    }
    $snapshot=[];
    foreach($clean as $key=>$row){
        $snapshot[$key]=['source'=>$facts[$key]??['kind'=>'unknown'],'project'=>$totals];
        if(isset($row['origin'])){
            $snapshot[$key]['marked']=count(array_filter($row['origin']['sections'],static fn($s)=>$s['score']>=950));
            $snapshot[$key]['score']=$row['origin']['score'];
        }
    }
    return $snapshot;
}

function stem_history_record(PDO $pdo,string $run,string $key,int $actor,int $time,array $snapshot): void
{
    $parent=isset($snapshot['marked'])?hash('sha256',"origin-v1/$run/$key"):null;
    stem_soundbase_query($pdo,"INSERT INTO stem_inspection_events
        (event_id,run_id,source_key,phase,kind,parent_event,schema_version,actor_user_id,created_at,evidence_json)
        VALUES(?,?,?,4,'provenance',?,1,?,?,?)",[
            hash('sha256',"provenance-v1/$run/$key"),$run,$key,$parent,$actor,$time,json_encode($snapshot,JSON_THROW_ON_ERROR)
        ]);
}

// Ledger paths and change values may contain private material. Map only known
// controls and active stems. A transport or selection change is not a mix edit.
function stem_history_edit(array $row,array $keys): ?array
{
    $changes=json_decode((string)$row['diff'],true,12);
    $tags=[];$sources=[];
    $controls=['pan'=>'Pan','volume'=>'Level','trim'=>'Trim','muted'=>'Mute','solo'=>'Solo','clips'=>'Clips',
        'sends'=>'Sends','plugins'=>'Effects','group'=>'Routing','masterVolume'=>'Master level','groups'=>'Groups',
        'customBuses'=>'Buses','channelPlugins'=>'Effects','returns'=>'Returns','sessionTempo'=>'Tempo',
        'markers'=>'Markers','regions'=>'Regions','order'=>'Track order','libraryClips'=>'Arrangement','durationMeasures'=>'Length'];
    if(is_array($changes)){
        foreach($changes as $change){
            if(!is_string($change['path']??null))continue;
            $parts=explode('.',$change['path'],4);
            $field=$parts[0];
            if($field==='stems'){
                $key='stem-'.($parts[1]??'');
                $field=$parts[2]??'';
                if(!isset($keys[$key],$controls[$field]))continue;
                $sources[$key]=true;
            }
            if(isset($controls[$field]))$tags[$controls[$field]]=true;
        }
        if($changes&&!$tags)return null;
    }
    $kind=in_array($row['source_kind'],['manual','agent','restore','import'],true)?$row['source_kind']:'editor';
    return ['group'=>'edits','kind'=>$kind,'at'=>(int)$row['stamp'],'keys'=>array_keys($sources),
        'controls'=>array_keys($tags),'position'=>$row['playhead_seconds']===null?null:(int)round(1000*$row['playhead_seconds'])];
}

// Preserve the relationship between an individual review, its passage and a
// saved or removed reference. Do not copy analysis text or cross-track IDs.
function stem_history_listening(array $row,string $revision): array
{
    $state=$row['state'];
    if(in_array($state,['preparing','sending'],true)&&time()-(int)$row['created_at']>180)
        $state=$row['sent_at']?'unconfirmed':'not_sent';
    $base=['group'=>'listening','key'=>'mix','review'=>(int)$row['id'],'current'=>$row['media_revision']===$revision,
        'variant'=>in_array($row['variant'],['A','B'],true)?$row['variant']:'mix',
        'from'=>(int)$row['from_ms'],'to'=>(int)$row['from_ms']+(int)round($row['frames']/48)];
    $entry=$base+['kind'=>'review','at'=>(int)($row['sent_at']??$row['created_at']),
        'state'=>in_array($state,['completed','rejected','unusable','unconfirmed','not_sent','preparing','sending'],true)?$state:'unknown'];
    if($state==='completed'){
        foreach(['family'=>STEM_ASTRA_FAMILIES,'concern'=>STEM_ASTRA_CONCERNS,'recipe'=>STEM_ASTRA_RECIPES] as $field=>$values)
            if(in_array($row[$field],$values,true))$entry[$field]=$row[$field];
    }
    $items=[$entry];
    if($row['made_at']!==null){
        $base['applied']=in_array($row['applied'],STEM_ASTRA_RECIPES,true)?$row['applied']:null;
        $base['preference']=$row['learned_from']!==null;
        $items[]=$base+['kind'=>'reference','at'=>(int)$row['made_at']];
        if($row['removed_at']!==null)$items[]=$base+['kind'=>'removed','at'=>(int)$row['removed_at']];
    }
    return $items;
}

// Source records and saved reports are bounded by the project and report archive.
// Fetch this part once, even when the owner pages through older activity.
function stem_history_project(PDO $pdo,array $ctx,array &$gaps,bool $includeReports=true): array
{
    [, $workspace,$track]=$ctx['scope'];
    $items=[];
    $created=stem_history_time($pdo,'created_at');
    $imported=stem_history_time($pdo,'imported_at');
    $sources=stem_history_sources($pdo,$ctx,$gaps);
    foreach($sources as $key=>$source){
        if($key==='mix')continue;
        $items[]=['group'=>'sources','at'=>$source['added'],'key'=>$key]+$source;
    }
    $projects=stem_history_rows($pdo,"SELECT $created AS added,$imported AS imported,
        CASE WHEN rpp_file_name<>'' THEN 'project_reaper' WHEN source_zip_name<>'' THEN 'archive' ELSE 'project' END AS kind
        FROM track_projects WHERE track_id=? AND workspace_id=?",[$track,$workspace],'project',$gaps);
    foreach($projects as $p)$items[]=['group'=>'sources','at'=>(int)($p['kind']==='project'?$p['added']:$p['imported']),'kind'=>$p['kind']];

    if(!$includeReports)return $items;
    // Up to 30 reports of 128 sources. Only project the typed snapshot, not
    // waveform arrays, marker bodies or raw origin sections into this view.
    $reports=stem_soundbase_query($pdo,"SELECT r.run_id,r.media_revision,r.schema_version,r.created_at,
        s.source_key,s.fingerprint,e.event_id,e.evidence_json FROM stem_inspection_runs r
        JOIN stem_inspection_sources s ON s.run_id=r.run_id
        LEFT JOIN stem_inspection_events e ON e.run_id=r.run_id AND e.source_key=s.source_key
          AND e.phase=4 AND e.kind='provenance' AND e.actor_user_id=r.user_id AND e.schema_version=1 AND e.marker_no IS NULL
        WHERE r.user_id=? AND r.workspace_id=? AND r.track_id=? ORDER BY r.created_at DESC,r.run_id,s.source_key",$ctx['scope']);
    foreach($reports->fetchAll(PDO::FETCH_ASSOC) as $r){
        $key=$r['source_key'];$run=$r['run_id'];
        $snapshot=$r['event_id']===hash('sha256',"provenance-v1/$run/$key")
            ?json_decode($r['evidence_json'],true,6,JSON_THROW_ON_ERROR):null;
        $items[]=['group'=>'reports','kind'=>'report','at'=>(int)$r['created_at'],'key'=>$key,'run'=>$run,
            'current'=>$r['media_revision']===$ctx['revision'],'fingerprint'=>$r['fingerprint'],
            'origin'=>(int)$r['schema_version']===2,'snapshot'=>$snapshot];
    }
    return $items;
}

function stem_inspection_history(PDO $pdo,array $user,array $ctx,array $input,bool $includeReports=true): array
{
    if(($input['revision']??'')!==$ctx['revision'])throw new DomainException('Song or stems changed. Reload Studio.',409);
    [$uid,$workspace,$track]=$ctx['scope'];
    $gaps=[];$items=[];$limited=[];
    $created=stem_history_time($pdo,'created_at');
    $updated=stem_history_time($pdo,'updated_at');
    $before=$input['before']??null;
    if($before===null)$items=stem_history_project($pdo,$ctx,$gaps,$includeReports);
    else{
        if(!is_array($before)||!$before)throw new DomainException('Invalid history page.',422);
        foreach($before as $stream=>$id){
            if(!in_array($stream,['edits','credits','listening','mixes'],true)||!is_int($id)||$id<1)
                throw new DomainException('Invalid history page.',422);
        }
    }
    // Bound each independent ledger so a long edit session cannot hide the first
    // recording, the entire report archive or the artist's listening receipts.
    $recent=static function(string $name,string $sql,array $args)use($pdo,$before,&$gaps,&$limited):array{
        if($before!==null&&!isset($before[$name]))return [];
        $id=$name==='listening'?'r.id':'id';
        if($before!==null){$sql.=" AND $id<?";$args[]=$before[$name];}
        $rows=stem_history_rows($pdo,$sql." ORDER BY $id DESC LIMIT 201",$args,$name,$gaps);
        if(count($rows)>200){
            array_pop($rows);
            $limited[$name]=(int)$rows[199]['id'];
        }
        return $rows;
    };
    foreach($recent('credits',"SELECT id,display_name,contribution_role,$created AS stamp FROM track_credits
        WHERE track_id=? AND workspace_id=?",[$track,$workspace]) as $row){
        $items[]=['group'=>'credits','kind'=>'credit','at'=>(int)$row['stamp'],
            'name'=>(string)$row['display_name'],'role'=>(string)$row['contribution_role']];
    }
    foreach($recent('mixes',"SELECT id,$created AS added,$updated AS stamp FROM stem_mix_saves
        WHERE user_id=? AND track_id=?",[$uid,$track]) as $row){
        $items[]=['group'=>'edits','kind'=>'saved_mix','key'=>'mix','at'=>(int)$row['stamp'],'added'=>(int)$row['added']];
    }
    foreach($recent('edits',"SELECT id,source_kind,playhead_seconds,$created AS stamp,
        CASE WHEN LENGTH(changes_json)<=16384 THEN changes_json END AS diff
        FROM agent_edit_events WHERE user_id=? AND project_id=? AND editor_kind='stem'",[$uid,$track]) as $row){
        $edit=stem_history_edit($row,$ctx['keys']);
        if($edit)$items[]=$edit;
    }
    foreach($recent('listening',"SELECT r.id,r.variant,r.state,r.created_at,r.sent_at,r.media_revision,r.from_ms,r.frames,
        r.family,r.concern,r.recipe,a.recipe AS applied,a.learned_from,a.created_at AS made_at,a.removed_at
        FROM stem_listening_reviews r LEFT JOIN stem_soundbase_assets a ON a.review_id=r.id
        WHERE r.user_id=? AND r.track_id=?",[$uid,$track]) as $row){
        array_push($items,...stem_history_listening($row,$ctx['listening_revision']));
    }
    usort($items,static fn($a,$b)=>$b['at']<=>$a['at']);
    if(stem_inspection_context($pdo,$user,$track)!==$ctx)throw new DomainException('Project changed. Reload Studio.',409);
    return ['revision'=>$ctx['revision'],'items'=>$items,'gaps'=>array_keys($gaps),'before'=>$limited];
}
