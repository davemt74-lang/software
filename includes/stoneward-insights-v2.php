<?php
declare(strict_types=1);

// No customer, payment, listening or order identifiers enter a case. A stable
// reference identifies the issue. Only its decision inputs change its revision.
function sw_ops_scopes(string $csv):array {return $csv===''?[]:explode(',',$csv);}
function sw_ops_state(array $r):array {return json_decode($r['control_json']??'{}',true,16,JSON_THROW_ON_ERROR);}
function sw_ops_v2_fields(array $b,array $scopes):array {
    $version=$b['ops_version']??1;
    $fields=['request_seq','requested_scopes','run_source','pending_by_scope','releases'];
    if($version===1){
        if(array_intersect($fields,array_keys($b)))sw_ops_bad();
        return ['run_source'=>'legacy'];
    }
    if($version!==2||!in_array($b['run_source']??null,['worker','manual'],true))sw_ops_bad();
    if(isset($b['requested_scopes'])&&(!sw_ops_list($b['requested_scopes'],array_keys(SW_OP_EVENTS))||
        !is_int($b['request_seq']??null)||$b['request_seq']<1))sw_ops_bad();
    $pending=$b['pending_by_scope']??[];
    if(!is_array($pending)||array_diff(array_keys($pending),$scopes))sw_ops_bad();
    foreach($pending as $n)if(!is_int($n)||$n<0||$n>9007199254740991)sw_ops_bad();
    $groups=$b['releases']??[];
    if(!is_array($groups)||!array_is_list($groups)||count($groups)>32||($groups&&!in_array('vinyl',$scopes,true)))sw_ops_bad();
    $refs=[];
    foreach($groups as $g){
        if(!is_array($g)||array_diff(array_keys($g),['ref','label','open','paid','blocked'])||
           !is_string($g['ref']??null)||!preg_match('/^[a-f0-9]{64}$/D',$g['ref'])||isset($refs[$g['ref']]))sw_ops_bad();
        $refs[$g['ref']]=true;
        foreach(['open','paid','blocked'] as $k)if(!is_int($g[$k]??null)||$g[$k]<0||$g[$k]>9007199254740991)sw_ops_bad();
        if(array_key_exists('label',$g)&&(!is_string($g['label'])||mb_strlen($g['label'])>120||preg_match('/[\x00-\x1f<>]/u',$g['label'])))sw_ops_bad();
    }
    return ['run_source'=>$b['run_source'],'pending_by_scope'=>$pending,'releases'=>$groups];
}

function sw_ops_uncertain(array $s,array $scopes):array {
    $bad=$s['incomplete']??[];
    if(!empty($s['pending'])){
        $queue=$s['pending_by_scope']??[];
        if(array_sum($queue)!==$s['pending'])return $scopes;
        $bad=array_merge($bad,array_keys(array_filter($queue)));
    }
    return array_values(array_unique($bad));
}

function sw_ops_cases(array $r,array $snap,array $previous,bool $stale=false):array {
    $m=$snap['metrics']??[];$all=sw_ops_scopes($r['scopes']);$skip=sw_ops_uncertain($snap,$all);
    $out=[];
    $add=static function(string $kind,string $scope,string $summary,string $subject='')use(&$out,$r,$all,$skip,$stale){
        if(!in_array($scope,$all,true)||(!$stale&&in_array($scope,$skip,true)))return;
        $key=hash('sha256',implode('|',[$r['site_id'],$r['grant_id'],$kind,$subject]));
        $out[$key]=compact('key','kind','scope','summary')+['state'=>'open','revision'=>hash('sha256',$key.'|'.$summary)];
    };
    if($stale){
        $add('health','health','Installation reporting is overdue. Verify the scheduled worker.','overdue');
        return $out;
    }
    $faults=[];
    foreach(['db_ok'=>'database','storage_ok'=>'storage'] as $k=>$label)if(($m[$k]??1)===0)$faults[]=$label;
    foreach(['pending_migrations','site_errors_24h'] as $k)if(!empty($m[$k]))$faults[]=str_replace('_',' ',$k).' '.$m[$k];
    if(isset($m['worker_at'])&&$snap['run_source']!=='legacy'&&max($m['worker_at'],(int)$r['approved'])<time()-2700)$faults[]='worker overdue';
    if(!empty($m['credential_expires'])&&$m['credential_expires']<time()+86400*7)$faults[]='connection expires soon';
    if($faults)$add('health','health','Check installation · '.implode(', ',$faults));
    $bad=(int)($m['unavailable']??0);$review=(int)($m['hosting_review']??0);
    if($bad||$review)$add('hosting','music',"Hosted audio · $bad unavailable, $review need review.");
    $n=$m['stream_attempts']??0;$fail=$m['stream_failures']??0;$stall=$m['stream_stalls']??0;$p95=$m['stream_p95_ms']??0;
    if($n>=5&&($fail*5>=$n||$stall*5>=$n||$p95>5000))
        $add('playback','music',"Hosted playback · $fail failures, $stall stalls in $n attempts. P95 $p95 ms.");
    $threshold=$m['vinyl_threshold']??0;
    $blocked=0;
    foreach($snap['releases']??[] as $group){
        $ref=$group['ref'];$tag=substr($ref,0,8);$blocked+=$group['blocked'];
        if($group['blocked'])$add('vinyl_blocked','vinyl',"Release $tag · ".$group['blocked'].' paid pressing lines blocked. Review fulfillment.',$ref);
        elseif($threshold&&$group['open']>=$threshold)$add('vinyl_demand','vinyl',"Release $tag · ".$group['open']." open requests meet the artist threshold of $threshold.",$ref);
    }
    if(($m['paid_blocked']??0)>$blocked)$add('vinyl_blocked','vinyl',($m['paid_blocked']-$blocked).' additional paid pressing lines blocked.');
    if(!empty($snap['refunds']))$add('commerce_review','store',$snap['refunds'].' refund records in the past day. Reconcile by currency.','refunds');
    if(!empty($m['support_open'])||!empty($m['low_stock']))$add('commerce_review','store',
        'Store review · '.($m['support_open']??0).' support cases, '.($m['low_stock']??0).' low stock items.');
    if(!empty($snap['signups']))$add('audience','audience',$snap['signups'].' new signups in the past day. Review aggregate conversion.');
    foreach($previous as $key=>$case){
        if(isset($out[$key])||!in_array($case['scope'],$all,true))continue;
        // Absence from a truncated sample, an unavailable scope or a tiny
        // playback window cannot establish recovery.
        if(in_array($case['scope'],$skip,true)||($case['scope']==='vinyl'&&!empty($m['releases_omitted']))||
            ($case['kind']==='playback'&&$n<5)){
            $out[$key]=$case+['uncertain'=>true];continue;
        }
        unset($case['uncertain']);
        $case['state']='resolved';
        $case['summary']='Cleared · '.str_replace('_',' ',$case['kind']).'.';
        $case['revision']=hash('sha256',$key.'|resolved');
        $out[$key]=$case;
    }
    // Retain a bounded recovery history for offline inspection.
    $resolved=0;
    foreach($out as $key=>$case)if($case['state']==='resolved'&&++$resolved>64)unset($out[$key]);
    ksort($out);return $out;
}

// Scope withdrawals take effect on receipt, even while a proposed expansion
// awaits the owner. The retained grant keeps its schedule and event IDs.
function sw_ops_restrict(PDO $db,array &$r,array &$control,array $keep):void {
    $pair=[$r['site_id'],$r['grant_id']];
    $removed=array_diff(sw_ops_scopes($r['scopes']),$keep);
    if(!$removed)return;
    $snap=json_decode($r['snapshot']??'{}',true);
    foreach($removed as $scope){
        $db->prepare('DELETE FROM music_provider_ops_changes_v2 WHERE site_id=? AND grant_id=? AND dataset=?')->execute([...$pair,$scope]);
        if($scope==='store')unset($snap['refunds']);
        unset($control['last_complete'][$scope],$control['coverage'][$scope],$snap['pending_by_scope'][$scope]);
        foreach(SW_OP_METRICS[$scope] as $key)unset($snap['metrics'][$key]);
        if($scope==='vinyl')unset($snap['releases']);
        if($scope==='audience')unset($snap['signups']);
        foreach(SW_OP_EVENTS[$scope] as $type)
            $db->prepare('DELETE FROM music_provider_ops_events_v1 WHERE site_id=? AND grant_id=? AND event_type=?')->execute([...$pair,$type]);
    }
    $snap['incomplete']=array_values(array_intersect($keep,$snap['incomplete']??[]));
    $snap['pending']=array_sum($snap['pending_by_scope']??[]);$snap['oldest']=0;
    $control['cases']=array_filter($control['cases']??[],static fn($c)=>in_array($c['scope'],$keep,true));
    $r['scopes']=implode(',',$keep);$r['snapshot']=music_provider_v1_json($snap);
    // Historical transport totals span several scopes. Drop mixed receipts.
    $db->prepare('DELETE FROM music_provider_ops_receipts_v2 WHERE site_id=? AND grant_id=?')->execute($pair);
    $db->prepare('UPDATE music_provider_ops_v1 SET scopes=?,snapshot=?,repeat_count=0,last_event=NULL WHERE site_id=? AND grant_id=?')
       ->execute([$r['scopes'],$r['snapshot'],...$pair]);
    $r['last_event']=null;
}

function sw_ops_record(PDO $db,array $row,array $body,array &$snap,array &$control,int $now,int $dupes):void {
    $args=[$row['site_id'],$row['grant_id']];$scopes=sw_ops_scopes($row['scopes']);
    $unknown=sw_ops_uncertain($snap,$scopes);
    if(in_array('audience',$scopes,true)){
        $q=$db->prepare("SELECT COUNT(*) FROM music_provider_ops_events_v1 WHERE site_id=? AND grant_id=? AND occurred>=? AND event_type='signup'");
        $q->execute([...$args,$now-86400]);$snap['signups']=(int)$q->fetchColumn();
    }
    foreach($scopes as $s){
        $coverage=$control['coverage'][$s]??['from'=>(int)$row['approved'],'through'=>0];
        if(!in_array($s,$unknown,true)){
            $coverage['through']=max($coverage['through'],min($now,$body['through']));
            $control['last_complete'][$s]=array_intersect_key($snap['metrics'],array_flip(SW_OP_METRICS[$s]));
        }
        $control['coverage'][$s]=$coverage;
    }
    if(in_array('store',$scopes,true)){
        $q=$db->prepare("SELECT COUNT(*) FROM music_provider_ops_events_v1 WHERE site_id=? AND grant_id=? AND occurred>=? AND event_type='refund'");
        $q->execute([...$args,$now-86400]);$snap['refunds']=(int)$q->fetchColumn();
    }
    $source=$snap['run_source'];
    if($source==='worker')$control['last_worker']=$now;
    $control['cases']=sw_ops_cases($row,$snap,$control['cases']??[]);
    $db->prepare('INSERT INTO music_provider_ops_receipts_v2(site_id,grant_id,seq,received,source_at,run_source,accepted,duplicates,pending,incomplete) VALUES(?,?,?,?,?,?,?,?,?,?)')
       ->execute([...$args,$body['seq'],$now,$body['through'],$source,count($body['events'])-$dupes,$dupes,$snap['pending'],implode(',',$unknown)]);
    $db->prepare('DELETE FROM music_provider_ops_receipts_v2 WHERE site_id=? AND grant_id=? AND received<?')->execute([...$args,$now-172800]);
}

// Each late batch revises a receipt at most once per dataset. This also
// handles corrections in the same UTC second as the initial delivery.
function sw_ops_corrections(PDO $db,array $pair,array $events,int $seq,int $now):void {
    $times=array_column($events,'at');
    $q=$db->prepare("SELECT report_key,window_start,window_end FROM music_provider_ops_reports_v1
        WHERE site_id=? AND grant_id=? AND window_end>? AND window_start<=? AND sent IS NOT NULL");
    $q->execute([...$pair,min($times),max($times)]);
    $add=$db->prepare('INSERT INTO music_provider_ops_changes_v2(site_id,grant_id,report_key,seq,dataset,changed) VALUES(?,?,?,?,?,?)');
    foreach($q->fetchAll(PDO::FETCH_ASSOC) as $report){
        $changed=[];
        foreach($events as $event){
            if($event['at']<$report['window_start']||$event['at']>=$report['window_end'])continue;
            foreach(SW_OP_EVENTS as $scope=>$types)if(in_array($event['type'],$types,true))$changed[$scope]=true;
        }
        foreach(array_keys($changed) as $scope)$add->execute([...$pair,$report['report_key'],$seq,$scope,$now]);
    }
}
