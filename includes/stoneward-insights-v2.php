<?php
declare(strict_types=1);

// No customer, payment, listening or order identifiers enter a case. A stable
// reference identifies the issue. Only its decision inputs change its revision.
function sw_ops_scopes(string $csv):array {return $csv===''?[]:explode(',',$csv);}
function sw_ops_state(array $r):array {return json_decode($r['control_json']??'{}',true,16,JSON_THROW_ON_ERROR);}
function sw_ops_v2_fields(array $b,array $scopes):array {
    $version=$b['ops_version']??1;
    $fields=['request_seq','requested_scopes','run_source','pending_by_scope','releases','release_set','album_v3'];
    if($version===1){
        if(array_intersect($fields,array_keys($b))
            ||array_intersect(['stream_mature','stream_missing','requests_verified','archive_pending'],array_keys($b['metrics']??[])))sw_ops_bad();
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
    $m=$b['metrics']??[];
    if(array_key_exists('release_set',$b)&&(!is_string($b['release_set'])||!preg_match('/^[a-f0-9]{64}$/D',$b['release_set'])
        ||count($groups)!==32||empty($m['releases_omitted'])))sw_ops_bad();
    if(isset($m['stream_mature'])||isset($m['stream_missing'])){
        if(!isset($m['stream_mature'],$m['stream_missing'],$m['stream_attempts'])||$m['stream_mature']>$m['stream_attempts']
            ||$m['stream_missing']>$m['stream_mature']||$m['stream_missing']+($m['stream_starts']??0)+($m['stream_failures']??0)>$m['stream_attempts'])sw_ops_bad();
    }
    foreach(['requests_verified'=>['vinyl','requests_open'],'archive_pending'=>['store','store_live']] as $flag=>[$scope,$counter])
        if(isset($m[$flag])&&($m[$flag]!==1||!isset($m[$counter])||!in_array($scope,$b['incomplete']??[],true)))sw_ops_bad();
    $refs=$albums=[];
    foreach($groups as $g){
        if(!is_array($g)||array_diff(array_keys($g),['ref','label','open','paid','blocked','album_source','block_set'])||
           !is_string($g['ref']??null)||!preg_match('/^[a-f0-9]{64}$/D',$g['ref'])||isset($refs[$g['ref']]))sw_ops_bad();
        $refs[$g['ref']]=true;
        if(array_key_exists('block_set',$g)&&(!is_string($g['block_set'])||!preg_match('/^[a-f0-9]{64}$/D',$g['block_set'])||empty($g['blocked'])))sw_ops_bad();
        if(array_key_exists('album_source',$g)){
            $key=$g['album_source'];
            if(!in_array('music',$scopes,true)||!is_string($key)||!preg_match('/^[a-f0-9]{64}$/D',$key)
                ||empty($g['label'])||isset($albums[$key]))sw_ops_bad();
            $albums[$key]=true;
        }
        foreach(['open','paid','blocked'] as $k)if(!is_int($g[$k]??null)||$g[$k]<0||$g[$k]>9007199254740991)sw_ops_bad();
        if(array_key_exists('label',$g)&&(!is_string($g['label'])||mb_strlen($g['label'])>120||preg_match('/[\x00-\x1f<>]/u',$g['label'])))sw_ops_bad();
    }
    if(array_key_exists('album_v3',$b))sw_album_validate_v3($b,$scopes);
    return ['run_source'=>$b['run_source'],'pending_by_scope'=>$pending,'releases'=>$groups]+array_intersect_key($b,['release_set'=>true,'album_v3'=>true]);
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

/** A question follows an episode. The evidence revision can advance many times
 * while that question is still pending. Reopening a resolved issue is distinct. */
function sw_ops_cases(array $r,array $snap,array $previous,bool $stale=false):array {
    $m=$snap['metrics']??[];$all=sw_ops_scopes($r['scopes']);$skip=sw_ops_uncertain($snap,$all);
    $out=[];
    $add=static function(string $kind,string $scope,string $summary,string $subject='',string $question='',
            array $extra=[],string $evidence='')use(&$out,$r,$all,$skip,$stale,$previous){
        if(!in_array($scope,$all,true)||(!$stale&&in_array($scope,$skip,true)&&empty($extra['provisional'])))return;
        $key=hash('sha256',implode('|',[$r['site_id'],$r['grant_id'],$kind,$subject]));
        $prior=$previous[$key]??[];
        $replaced=isset($extra['block_set'],$prior['block_set'])&&$extra['block_set']!==$prior['block_set'];
        if($kind==='album_trend'&&isset($extra['album_binding'],$prior['album_binding'])
            &&$extra['album_binding']!==$prior['album_binding'])$replaced=true;
        $episode=(!$replaced&&($prior['state']??'')==='open'?$prior['episode']??null:null)
            ??hash('sha256',$key.'|open|'.($r['seq']??0).'|'.($prior['episode']??''));
        $item=compact('key','kind','scope','summary','episode')+['state'=>'open']+$extra;
        if($kind==='vinyl_demand'){
            // Counts can change while a decision is pending. A different
            // threshold, hold or album binding must invalidate that decision.
            $item['intent']=hash('sha256',implode('|',[$episode,$evidence,(int)$item['hold_question'],(int)!empty($item['provisional'])]));
        }
        if($question!=='')$item['question']=$question;
        $item['revision']=hash('sha256',$episode.'|'.$summary.'|'.$evidence);
        $out[$key]=$item;
    };
    if($stale){
        $add('health','health',empty($r['last_seen'])?'First installation report is overdue. Verify the scheduled worker.'
            :'Installation reporting is overdue. Verify the scheduled worker.','overdue');
        return $out;
    }
    $faults=[];
    foreach(['db_ok'=>'database','storage_ok'=>'storage'] as $k=>$label)if(($m[$k]??1)===0)$faults[]=$label;
    foreach(['pending_migrations','site_errors_24h'] as $k)if(!empty($m[$k]))$faults[]=str_replace('_',' ',$k).' '.$m[$k];
    if(isset($m['worker_at'])&&($snap['run_source']??'legacy')!=='legacy'
        &&max((int)($snap['last_worker']??0),(int)$r['approved'])<time()-2700)$faults[]='scheduled delivery overdue';
    if(!empty($m['credential_expires'])&&$m['credential_expires']<time()+86400*7)$faults[]='connection expires soon';
    if($faults)$add('health','health','Check installation · '.implode(', ',$faults));
    $bad=(int)($m['unavailable']??0);$review=(int)($m['hosting_review']??0);
    if($bad||$review)$add('hosting','music',"Hosted audio · $bad unavailable, $review need review.");
    $n=$m['stream_attempts']??0;$fail=$m['stream_failures']??0;$stall=$m['stream_stalls']??0;$p95=$m['stream_p95_ms']??0;
    $starts=$m['stream_starts']??0;
    // Missing callbacks can never establish a healthy recovery. Evaluate
    // worst-case failure rate for attempts that have no terminal observation.
    $healthy=$n>=5&&$starts*5>$n*4&&$starts+$fail<=$n&&$stall*5<$n&&$p95>0&&$p95<=5000;
    if($n>=5&&($fail*5>=$n||$stall*5>=$n||$p95>5000))
        $add('playback','music',"Hosted playback · $starts starts, $fail failures, $stall stalls in $n attempts. P95 $p95 ms.",
            extra:isset($m['stream_progress'])?['progress'=>$m['stream_progress']]:[]);
    $mature=$m['stream_mature']??0;$missing=$m['stream_missing']??0;
    if($mature>=5&&$missing*5>=$mature)
        $add('playback_evidence','music',"$missing of $mature hosted playback attempts have no outcome after the callback window. Verify measurement before judging playback.",
            extra:isset($m['stream_progress'])?['progress'=>$m['stream_progress']]:[]);
    $snap['playback_hold']=array_intersect(['playback','playback_evidence'],array_column($out,'kind'))!==[];
    foreach($snap['album_trends']??[] as $trend){
        $ref='trend.'.$trend['source'];$name='Release '.substr($trend['source'],0,8);
        $week=gmdate('M j',$trend['until']-604800).'–'.gmdate('M j, Y',$trend['until']-1);
        $v3=isset($trend['breakdown'])?sw_album_insight_v3($r,$snap,$trend):null;
        $extra=$v3?['evidence'=>$v3['evidence'],'intent'=>$v3['terms'],'album_hold'=>$v3['hold']!=='',
            'album_binding'=>hash('sha256',$trend['binding'].'|'.$trend['stamp'])]:[];
        $add('album_trend','music',"$name · ".$trend['current']." qualified public plays for $week UTC, up from ".$trend['prior']." in the previous seven days. Plays can include repeat listeners.",
            $ref,"Would you like a breakdown by track for $name?",$extra,music_provider_v1_json([$trend['until'],$extra]));
    }
    $threshold=$m['vinyl_threshold']??0;
    $verified=!empty($m['requests_verified'])&&in_array('vinyl',$snap['incomplete']??[],true)
        &&empty($snap['pending_by_scope']['vinyl'])&&array_sum($snap['pending_by_scope']??[])===($snap['pending']??0);
    $blocked=0;
    foreach($snap['releases']??[] as $group){
        $ref=$group['ref'];$tag=substr($ref,0,8);$blocked+=$group['blocked'];
        $name="Release $tag";
        if($group['blocked'])$add('vinyl_blocked','vinyl',"$name · ".$group['blocked'].' paid pressing lines blocked. Review fulfillment.',$ref,
            "Would you like me to review the paid pressing hold for $name before promising a date?",
            array_intersect_key($group,['block_set'=>true]),$group['block_set']??'');
        if($threshold&&$group['open']>=$threshold)$add('vinyl_demand','vinyl',"$name · ".$group['open']." open requests meet the artist threshold of $threshold."
            .($verified?' Requests verified. Fulfillment is unverified while the order archive is incomplete.':($group['blocked']?' Fulfillment takes priority.':'')),$ref,
            $verified?'':"What pressing capacity and target date should I use to review requests for $name?",
            ['hold_question'=>$verified||(bool)$group['blocked'],'provisional'=>$verified],(string)$threshold);
    }
    if(($m['paid_blocked']??0)>$blocked)$add('vinyl_blocked','vinyl',($m['paid_blocked']-$blocked).' additional paid pressing lines blocked.');
    if(!empty($snap['refunds']))$add('commerce_review','store',$snap['refunds'].' refund records in the past day. Reconcile by currency.'
        .($snap['finance']['refund']['note']??''),'refunds','Would you like a separate refund review for each currency?',[],
        $snap['finance']['refund']['revision']??'');
    if(isset($snap['finance']['purchase'])){
        $sales=$snap['finance']['purchase'];
        $add('purchases','store',$sales['count'].' purchases in the past day.'.$sales['note'],'sales',
            'Would you like to compare verified purchases with the previous day by currency?',[],$sales['revision']);
    }
    if(!empty($m['support_open'])||!empty($m['low_stock']))$add('commerce_review','store',
        'Store review · '.($m['support_open']??0).' support cases, '.($m['low_stock']??0).' low stock items.');
    if(!empty($snap['signups'])||!empty($snap['signup_decline']))$add('audience','audience',$snap['signups'].' new signups in the past day.'.($snap['audience_compare']??''),
        '','Would you like a comparison with the previous complete signup period?');
    if(!empty($snap['membership']))$add('membership','audience','Subscriptions in the past day · '.$snap['membership'],'changes',
        'Would you like a breakdown of activations, returns and cancellations?');
    foreach($previous as $key=>$case){
        if(isset($out[$key])||!in_array($case['scope'],$all,true))continue;
        $below=$snap['trend_below'][$key]??null;
        $proved=is_array($below)&&isset($case['album_binding'])
            &&$case['album_binding']===hash('sha256',$below['binding'].'|'.$below['stamp']);
        if(($case['kind']==='album_trend'&&$case['state']==='open'&&!$proved)
            ||in_array($case['scope'],$skip,true)||($case['scope']==='vinyl'&&!empty($m['releases_omitted']))||
            (in_array($case['kind'],['playback','playback_evidence'],true)&&(
                ($case['kind']==='playback'?!$healthy:($mature<5||$missing*5>=$mature))||
                (isset($case['progress'])&&($m['stream_progress']??0)<=$case['progress'])))){
            $out[$key]=$case+['uncertain'=>true];continue;
        }
        unset($case['evidence'],$case['album_hold'],$case['uncertain'],$case['question'],$case['hold_question'],$case['provisional'],$case['intent'],$case['block_set']);
        if($case['kind']==='album_trend'&&$case['state']==='open'&&$proved)
            $case['album_close']=$below;
        $case['state']='resolved';
        $case['summary']=$case['kind']==='album_trend'?'Album activity no longer meets the trend threshold.':
            'Cleared · '.str_replace('_',' ',$case['kind']).'.';
        $case['revision']=hash('sha256',($case['episode']??$key).'|resolved');
        $out[$key]=$case;
    }
    $resolved=0;
    foreach($out as $key=>$case)if($case['state']==='resolved'&&++$resolved>64)unset($out[$key]);
    ksort($out);return $out;
}

function sw_ops_status(array $row,array $snap,int $now):string {
    return match(true){
        $row['access_state']==='pending'=>'pending',
        !$row['last_seen']=>!empty($row['approved'])&&$row['approved']<$now-2100?'stale':'awaiting',
        min((int)$row['last_seen'],(int)$row['verified_to'])<$now-2100=>'stale',
        !empty($snap['incomplete'])||!empty($snap['pending'])=>'partial',
        default=>'current'
    };
}

/** The sender rotates up to sixteen items around sixteen priority rows.
 * A partial rotation may prove individual issues. Only an exact match of
 * all the ordered groups can clear an issue absent from the latest page. */
function sw_ops_inventory(array &$ctl,array $snap):array {
    $set=$snap['release_set']??'';
    $expected=32+($snap['metrics']['releases_omitted']??0);
    if(!$set||$expected>512){
        unset($ctl['release_inventory']);
        return $snap;
    }
    if(in_array('vinyl',sw_ops_uncertain($snap,['vinyl']),true))return $snap;
    $inventory=$ctl['release_inventory']??[];
    $rows=($inventory['set']??'')===$set?($inventory['rows']??[]):[];
    foreach($snap['releases'] as $group)$rows[$group['ref']]=$group;
    if(count($rows)>$expected)sw_ops_bad();
    $ctl['release_inventory']=compact('set','rows');
    if(count($rows)===$expected){
        $ordered=array_values($rows);
        usort($ordered,static fn($a,$b)=>[$b['blocked'],$b['open'],$b['paid'],$a['ref']]<=>[$a['blocked'],$a['open'],$a['paid'],$b['ref']]);
        $sources=array_column($ordered,'album_source');
        if(count(array_unique($sources))!==count($sources)||hash('sha256',music_provider_v1_json($ordered))!==$set)sw_ops_bad();
        $ctl['release_inventory']['complete']=true;
    }
    return sw_ops_projection($snap,$ctl);
}

function sw_ops_projection(array $snap,array $ctl):array {
    $inventory=$ctl['release_inventory']??[];
    if(!empty($snap['release_set'])&&$snap['release_set']===($inventory['set']??null)
        &&!in_array('vinyl',sw_ops_uncertain($snap,['vinyl']),true)){
        $snap['releases']=array_values($inventory['rows']);
        if(!empty($inventory['complete']))$snap['metrics']['releases_omitted']=0;
    }
    $page=$snap['album_v3']['sales_page']??null;$saved=$ctl['sale_pages']??null;
    if($page&&$saved&&$page['manifest']===$saved['manifest']&&$snap['album_v3']['until']===$saved['until']){
        $eligible=array_column($snap['releases']??[],'paid','album_source');
        $snap['album_v3']['sales']=[];
        foreach($saved['rows'] as $id=>$entry){
            if(!isset($eligible[$id]))continue;
            if(!isset($entry['sales'])){$snap['sales_status'][$id]=$entry['status'];continue;}
            if(array_sum(array_column($entry['sales'],'gross'))!==$eligible[$id])continue;
            foreach($entry['sales'] as $sale)$snap['album_v3']['sales'][]=$sale;
            $snap['sales_status'][$id]='complete';
        }
    }
    $snap['album_trends']=$ctl['trend']['items']??[];
    $snap['trend_below']=$ctl['trend']['below']??[];
    $snap['album_business']=$ctl['album_business']??[];
    return $snap;
}

require_once __DIR__.'/stoneward-album-v3.php';

/** Revalidate the selected public track set on reads without scanning any
 * playback sessions again. Only the resulting digest is stored. */
function sw_ops_album_bindings(PDO $db,array $row,array $albums):array {
    $ids=array_column($albums,'id');
    if(!$ids)return [];
    foreach(['music_provider_selections_v1','music_recordings_v1','artist_catalog_tracks_v181','tracks'] as $table)
        if(!schema_metadata_table_exists($db,$table))return [];
    $in=implode(',',array_fill(0,count($ids),'?'));
    $q=$db->prepare("SELECT c.album_id,c.id,r.revision,r.current_asset_id,sel.selected_ms
        FROM music_provider_selections_v1 sel
        JOIN music_recordings_v1 r ON r.recording_id=sel.recording_id AND r.archived_at IS NULL
        JOIN artist_catalog_tracks_v181 c ON c.id=r.catalog_track_id AND c.workspace_id=r.workspace_id
        JOIN tracks b ON b.id=c.source_track_id AND b.workspace_id=c.workspace_id
        WHERE sel.site_id=? AND c.workspace_id=? AND c.album_id IN ($in)
            AND c.is_published=1 AND c.visibility='public' AND b.is_published=1 AND b.visibility='public'
        ORDER BY c.id");
    $q->execute([$row['site_id'],$row['workspace_id'],...$ids]);
    $hashes=[];
    while($r=$q->fetch(PDO::FETCH_NUM)){
        $hashes[$r[0]]??=hash_init('sha256');
        hash_update($hashes[$r[0]],music_provider_v1_json(array_map('strval',$r)));
    }
    $bindings=[];
    foreach($albums as $ref=>$album){
        if(!isset($hashes[$album['id']]))continue;
        $bindings[$ref]=hash_final(hash_copy($hashes[$album['id']]));
    }
    return $bindings;
}

/** Resolve album IDs only from this site's catalog map under current consent.
 * Never accept VP3 album IDs, attach by title, or persist titles to decision memory.
 * Vinyl attribution also requires vinyl permission. Music-only trends are independent. */
function sw_ops_verified_albums(PDO $db,array $row,array $snap):array {
    if((empty($snap['releases'])&&empty($snap['album_trends']))||($row['access_state']??'')!=='active')return [];
    $scopes=sw_ops_scopes($row['scopes']);
    $skip=sw_ops_uncertain($snap,$scopes);
    if(!in_array('music',$scopes,true)||in_array('music',$skip,true))return [];
    $refs=[];
    foreach($snap['album_trends']??[] as $trend)$refs[$trend['source']]['trend.'.$trend['source']]=$trend['stamp'];
    $vinyl=in_array('vinyl',$scopes,true)&&!in_array('vinyl',$skip,true);
    foreach($vinyl?($snap['releases']??[]):[] as $group){
        if(empty($group['album_source'])||empty($group['label']))continue;
        if(!$group['blocked']&&!(($snap['metrics']['vinyl_threshold']??0)&&$group['open']>=$snap['metrics']['vinyl_threshold']))continue;
        $refs[$group['album_source']][$group['ref']]=null;
    }
    if(!$refs)return [];
    foreach(['music_provider_catalog_map_v1','music_provider_publish_grants_v1','artist_catalog_albums_v181','albums'] as $table)
        if(!schema_metadata_table_exists($db,$table))return [];
    require_once __DIR__.'/music-provider-catalog-sync-v1.php';
    $in=implode(',',array_fill(0,count($refs),'?'));
    $grantStamp=schema_metadata_column_exists($db,'music_provider_publish_grants_v1','updated_ms')?'g.updated_ms':'0';
    $q=$db->prepare("SELECT a.*,m.source_key AS mapping_key,m.native_revision AS mapping_revision,$grantStamp AS grant_stamp
        FROM music_provider_catalog_map_v1 m
        JOIN music_provider_publish_grants_v1 g ON g.site_id=m.site_id AND g.enabled=1 AND g.site_revision=?
        JOIN artist_catalog_albums_v181 a ON a.id=m.catalog_id AND a.workspace_id=m.workspace_id
        LEFT JOIN albums b ON b.id=a.source_album_id AND b.workspace_id=a.workspace_id
        WHERE m.site_id=? AND m.workspace_id=? AND m.kind='album' AND m.source_key IN ($in)
            AND a.is_published=1 AND a.visibility='public'
            AND (COALESCE(a.source_album_id,0)=0 OR (b.is_published=1 AND b.visibility='public'))");
    $q->execute([$row['site_revision'],$row['site_id'],$row['workspace_id'],...array_keys($refs)]);
    $albums=[];
    while($a=$q->fetch(PDO::FETCH_ASSOC)){
        $key=$a['mapping_key'];$stamp=$a['mapping_revision'];
        $grant=(int)$a['grant_stamp'];
        unset($a['mapping_key'],$a['mapping_revision'],$a['grant_stamp']);
        if(!isset($refs[$key])||music_publish_native_stamp($a)!==$stamp)continue;
        $title=trim(preg_replace('/[\p{Cc}\p{Cf}<>]+/u',' ',(string)$a['title'])??'');
        if($title==='')continue;
        foreach($refs[$key] as $ref=>$expected){
            if($expected!==null&&$expected!==$stamp)continue;
            $albums[$ref]=['id'=>(int)$a['id'],'title'=>mb_substr($title,0,96),'stamp'=>$stamp,'grant'=>$grant];
        }
    }
    if(!empty($snap['album_trends'])){
        $mapped=array_filter($albums,static fn($ref)=>str_starts_with($ref,'trend.'),ARRAY_FILTER_USE_KEY);
        $bindings=sw_ops_album_bindings($db,$row,$mapped);
        foreach($snap['album_trends'] as $trend){
            $ref='trend.'.$trend['source'];
            if(!isset($bindings[$ref])||$albums[$ref]['grant']>($trend['until']-1209600)*1000
                ||(isset($trend['binding'])&&$bindings[$ref]!==$trend['binding']))unset($albums[$ref]);
            else $albums[$ref]['binding']=$bindings[$ref];
        }
    }
    return $albums;
}

function sw_ops_current_cases(PDO $db,array $row,array $snap,array $ctl,int $now):array {
    if($row['access_state']!=='active')return [];
    $status=sw_ops_status($row,$snap,$now);
    if($status==='stale')return sw_ops_cases($row,$snap,[],true);
    if($status==='awaiting')return [];
    $snap=sw_ops_projection($snap,$ctl);
    $cases=$ctl['cases']??[];
    // A successful manual sync must not mask a later missed worker deadline.
    if(($snap['run_source']??'legacy')!=='legacy'&&isset($snap['metrics']['worker_at'])
        &&max((int)($ctl['last_worker']??0),(int)$row['approved'])<$now-2700){
        $snap['last_worker']=$ctl['last_worker']??0;
        foreach(sw_ops_cases($row,$snap,$cases) as $key=>$case)
            if($case['kind']==='health'&&$case['state']==='open')$cases[$key]=$case;
    }
    $bound=[];
    // Retain only authorized, verified below-threshold closures. A missing
    // page or remap must never become a recovered trend. One bounded check
    // also protects against a correction before the owner's first return.
    $closed=[];
    foreach($cases as $key=>$case){
        if($case['kind']!=='album_trend'||$case['state']!=='resolved'||empty($case['album_close']))continue;
        $close=$case['album_close'];
        if($close['until']!==($ctl['trend']['until']??0))continue;
        $closed[$close['source']]=$close;
    }
    if($closed){
        $end=(int)$ctl['trend']['until'];
        $latest=sw_album_counts_v3($db,$row,$end,array_keys($closed));
        $mapped=sw_ops_verified_albums($db,$row,['album_trends'=>array_values($closed)]+$snap);
        foreach($closed as $id=>$proof){
            if(!isset($mapped['trend.'.$id],$latest[$id])||sw_album_qualifies_v3($latest[$id])
                ||$latest[$id]['breakdown']!==$proof['breakdown'])continue;
            $key=sw_album_key_v3($row,$id);
            $bound[$key]=true;
            unset($cases[$key]['album_binding'],$cases[$key]['album_close']);
            $cases[$key]['closure_reason']='below_threshold';
            $cases[$key]['period_end']=$end;
        }
    }
    // Revalidate even within one UTC cutoff. A corrected play must not reach
    // a delayed worker or an owner-facing projection of the old conclusion.
    $trends=array_column($snap['album_trends'],null,'source');
    $until=(int)($ctl['trend']['until']??0);
    $artist='';
    if($trends&&schema_metadata_table_exists($db,'artist_workspaces_v181')
        &&schema_metadata_column_exists($db,'artist_workspaces_v181','workspace_name')){
        $q=$db->prepare("SELECT workspace_name FROM artist_workspaces_v181 WHERE id=?");
        $q->execute([$row['workspace_id']]);
        $artist=trim((string)$q->fetchColumn());
    }
    $counts=$trends?sw_album_counts_v3($db,$row,$until,array_keys($trends)):[];
    $snap['playback_hold']=(bool)array_filter($cases,static fn($c)=>$c['state']==='open'&&in_array($c['kind'],['playback','playback_evidence'],true));
    foreach(sw_ops_verified_albums($db,$row,$snap) as $ref=>$album){
        $trend=str_starts_with($ref,'trend.');
        foreach($trend?['album_trend']:['vinyl_blocked','vinyl_demand'] as $kind){
            $key=hash('sha256',implode('|',[$row['site_id'],$row['grant_id'],$kind,$ref]));
            if(($cases[$key]['state']??'')!=='open'||!empty($cases[$key]['uncertain']))continue;
            if($trend){
                $source=substr($ref,6);$t=$trends[$source]??null;
                if(!$t||!isset($t['breakdown'])||($counts[$source]['breakdown']??null)!==$t['breakdown'])continue;
                $review=sw_album_insight_v3($row,$snap,$t);
                // A change in permissions, coverage or holds rebuilds the
                // eligible view even before the next full sender snapshot.
                $cases[$key]['evidence']=$review['evidence'];
                $cases[$key]['album_hold']=$review['hold']!=='';
                $cases[$key]['intent']=$review['terms'];
                $cases[$key]['revision']=hash('sha256',music_provider_v1_json([$cases[$key]['episode'],$review['terms'],$review['evidence']]));
                $cases[$key]['summary'].=' '.$review['notes'];
                $cases[$key]['tracks']=$t['tracks'];
                $cases[$key]['album_title']=$album['title'];
                $cases[$key]['album_artist']=$artist;
                $cases[$key]['rising_tracks']=$t['rising'];
                $cases[$key]['sales_status']=$review['sales_status'];
                $cases[$key]['decision_intent']=hash('sha256',$review['decision'].'|'.music_provider_v1_json($album));
                unset($cases[$key]['album_binding']);
                $cases[$key]['hold_question']=$review['hold']!=='';
                $cases[$key]['total_tracks']=$t['total_tracks'];
                $cases[$key]['album_claims']=$review['claims'];
                $cases[$key]['period_end']=$t['until'];
            }
            $tag='Release '.substr($ref,$trend?6:0,8);
            $bound[$key]=true;
            foreach(['summary','question'] as $field)if(isset($cases[$key][$field]))
                $cases[$key][$field]=str_replace($tag,'“'.$album['title'].'” (VP3 album #'.$album['id'].')',$cases[$key][$field]);
            foreach(['revision','intent'] as $field)if(isset($cases[$key][$field]))
                $cases[$key][$field]=hash('sha256',$cases[$key][$field].'|'.music_provider_v1_json($album));
        }
    }
    // A withdrawn or changed mapping never falls back to a title or
    // a potentially misattributed trend with an anonymous release code.
    foreach($cases as $key=>$case)
        if($case['kind']==='album_trend'&&!isset($bound[$key]))unset($cases[$key]);
    return $cases;
}

function sw_ops_album_stamp(PDO $db,array $row):string {
    $snap=json_decode($row['snapshot']??'{}',true,10,JSON_THROW_ON_ERROR);
    $ctl=sw_ops_state($row);
    $albums=sw_ops_verified_albums($db,$row,sw_ops_projection($snap,$ctl));
    if(!$albums)return '';
    $counts=sw_album_counts_v3($db,$row,(int)($ctl['trend']['until']??0),array_column($ctl['trend']['items']??[],'source'));
    return hash('sha256',music_provider_v1_json([$albums,array_column($counts,'breakdown')]));
}

/** Compare only received, covered UTC event windows. Separate currencies,
 * invoice vs purchase, and paid activation vs signups. Never retain order IDs. */
function sw_ops_business(PDO $db,array $args,array $scopes,array &$snap,array $coverage,int $until):void {
    $allowed=array_diff(array_intersect(['store','audience'],$scopes),sw_ops_uncertain($snap,$scopes));
    if(!$allowed)return;
    $from=$until-86400;$prior=$from-86400;
    // Reuse the same indexed aggregate as the corresponding site report.
    // A late purchase revises its event period, never the receipt's day.
    $periods=sw_ops_periods($db,['site_id'=>$args[0],'grant_id'=>$args[1],'scopes'=>implode(',',$allowed),
        'control_json'=>music_provider_v1_json(['coverage'=>$coverage])],[
        'current'=>[$from,$until,0],'prior'=>[$prior,$from,0]]);
    $now=$periods['current']['counts'];$before=$periods['prior']['counts'];
    $complete=static fn(string $s):bool=>!in_array($s,$periods['current']['partial'],true)
        &&!in_array($s,$periods['prior']['partial'],true);
    if(in_array('audience',$allowed,true)){
        $snap['signups']=$now['signup']??0;
        if($complete('audience')){
            $snap['audience_compare']=' Previous day · '.($before['signup']??0).'.';
            if(!$snap['signups']&&!empty($before['signup']))$snap['signup_decline']=true;
        }
        $parts=[];
        foreach(['paid_activation'=>'paid activations','resumed'=>'resumed','canceled'=>'cancellations'] as $type=>$label)
            if(!empty($now[$type]))$parts[]=$now[$type].' '.$label.($complete('audience')?' (previous '.($before[$type]??0).')':'');
        if($parts)$snap['membership']=implode(', ',$parts);
    }
    if(!in_array('store',$allowed,true))return;
    $compare=$complete('store');
    $format=static fn(int $n):string=>sprintf('%d.%02d',intdiv($n,100),$n%100);
    foreach(['purchase','refund'] as $type){
        $count=$now[$type]??0;
        if(!$count&&($type!=='purchase'||!$compare||empty($before[$type])))continue;
        $totals=$parts=[];
        foreach($periods as $when=>$period){
            if($when==='prior'&&!$compare)continue;
            foreach($period['money'] as $currency=>$amounts)
                if($amounts[$type])$totals[$currency][$when]=$amounts[$type];
        }
        ksort($totals);
        foreach(array_slice($totals,0,4,true) as $currency=>$sums){
            $parts[]=$currency.' '.$format($sums['current']??0).($compare?' (previous '.$format($sums['prior']??0).')':'');
        }
        $extra=count($totals)-count($parts);
        $note=$parts?' '.implode(', ',$parts).($extra?' · '.$extra.' more currencies':'').'.':'';
        $snap['finance'][$type]=['count'=>$count,'note'=>$note,'revision'=>hash('sha256',music_provider_v1_json($totals))];
    }
    $snap['refunds']=$now['refund']??0;
}

// Scope withdrawals take effect on receipt, even while a proposed expansion
// awaits the owner. The retained grant keeps its schedule and event IDs.
function sw_ops_restrict(PDO $db,array &$r,array &$control,array $keep):void {
    $pair=[$r['site_id'],$r['grant_id']];
    $removed=array_diff(sw_ops_scopes($r['scopes']),$keep);
    if(!$removed)return;
    if(!empty($r['owner_id'])&&defined('STONEFELLOW_ROOT')&&is_file(__DIR__.'/ddd-windows-v10.php')){
        require_once __DIR__.'/ddd-windows-v10.php';
        vp3_ddd_observe_v10((int)$r['owner_id'],'grant_change');
    }
    unset($control['content_times']);
    $snap=json_decode($r['snapshot']??'{}',true);
    if(array_intersect(['music','vinyl','store','audience'],$removed)){
        unset($snap['album_v3'],$control['sale_pages']);
        foreach($removed as $scope)unset($control['album_business'][$scope]);
        if(in_array('music',$removed,true))unset($control['album_business']);
        foreach($control['cases']??[] as $key=>$case)if($case['kind']==='album_trend'){
            unset($control['cases'][$key]['evidence'],$control['cases'][$key]['intent']);
        }
    }
    foreach($removed as $scope){
        $db->prepare('DELETE FROM music_provider_ops_changes_v2 WHERE site_id=? AND grant_id=? AND dataset=?')->execute([...$pair,$scope]);
        if($scope==='store')unset($snap['refunds'],$snap['finance']);
        if($scope==='health')unset($snap['last_worker']);
        if(in_array($scope,['music','vinyl'],true))unset($control['release_inventory'],$snap['release_set']);
        if($scope==='music')unset($control['trend']);
        if($scope==='music'&&isset($snap['releases'])){
            foreach($snap['releases'] as &$group)unset($group['album_source']);
            unset($group);
        }
        unset($control['last_complete'][$scope],$control['coverage'][$scope],$snap['pending_by_scope'][$scope]);
        foreach(SW_OP_METRICS[$scope] as $key)unset($snap['metrics'][$key]);
        if($scope==='vinyl')unset($snap['releases']);
        if($scope==='audience')unset($snap['signups'],$snap['signup_decline'],$snap['audience_compare'],$snap['membership']);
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
    $through=min($now,$body['through']);
    $observed=$control['coverage']??[];
    foreach($scopes as $s)$observed[$s]=['from'=>$observed[$s]['from']??(int)$row['approved'],'through'=>$through+1];
    sw_ops_business($db,$args,$scopes,$snap,$observed,$through+1);
    $unknown=sw_ops_uncertain($snap,$scopes);
    foreach($scopes as $s){
        $coverage=$control['coverage'][$s]??['from'=>(int)$row['approved'],'through'=>0];
        if(!in_array($s,$unknown,true)){
            $coverage['through']=max($coverage['through'],min($now,$body['through']));
            $control['last_complete'][$s]=array_intersect_key($snap['metrics'],array_flip(SW_OP_METRICS[$s]));
        }
        $control['coverage'][$s]=$coverage;
    }
    $source=$snap['run_source'];
    if($source==='worker')$control['last_worker']=$now;
    if($source==='manual')$control['last_manual']=$now;
    if(!$unknown)$control['first_verified']??=$now;
    if(in_array('health',$scopes,true))$snap['last_worker']=$control['last_worker']??0;
    $until=intdiv($through,86400)*86400-86400;
    if(in_array('music',$scopes,true)&&!in_array('music',$unknown,true)
        &&$control['coverage']['music']['from']<=$until-1209600){
        $control['trend']=sw_album_scan_v3($db,$row,$until,$control['trend']??[]);
        $control['album_business']=!empty($control['trend']['items'])
            ?sw_album_business_v3($db,$row,$snap,$control['coverage'],$until):[];
    }
    if(isset($snap['album_v3']['attribution'])){
        foreach(['music','audience','store'] as $scope)
            if(($control['coverage'][$scope]['from']??PHP_INT_MAX)>$until-1209600)
                unset($snap['album_v3']['attribution']);
    }
    sw_album_sales_inventory_v1($control,$snap,$row,$until);
    $evidence=sw_ops_projection(sw_ops_inventory($control,$snap),$control);
    $control['cases']=sw_ops_cases($row,$evidence,$control['cases']??[]);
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
