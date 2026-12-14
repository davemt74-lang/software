<?php
declare(strict_types=1);
require_once __DIR__.'/stem-adaptive.php';

// Admin sees structured trends and lineage. Audio, text, names, private
// settings and content fingerprints never leave the artist's view.
function stem_soundbase_report(PDO $pdo,array $user,int $owner=0,int $before=0): array
{
    if(!user_has_role('admin',$user))throw new DomainException('Administrator access required.',403);
    $join=' FROM stem_listening_reviews r LEFT JOIN stem_soundbase_assets a ON r.id=a.review_id
        LEFT JOIN stem_reference_pauses h ON h.review_id=r.id ';
    $where=$owner>0?' WHERE r.user_id=? ':' WHERE 1=1 ';
    $args=$owner>0?[$owner]:[];
    $counts="COUNT(*) AS attempts,COUNT(r.sent_at) AS dispatched,
        SUM(CASE WHEN r.state='completed' THEN 1 ELSE 0 END) AS reviewed,
        COUNT(a.asset_id) AS `generated`,COUNT(a.learned_from) AS adapted,
        SUM(CASE WHEN r.feedback=1 AND h.review_id IS NULL THEN 1 ELSE 0 END) AS preferred,
        SUM(CASE WHEN r.feedback=-1 AND h.review_id IS NULL THEN 1 ELSE 0 END) AS avoided";
    $all=static function(string $sql,array $params)use($pdo):array{
        $stmt=$pdo->prepare($sql);$stmt->execute($params);return $stmt->fetchAll(PDO::FETCH_ASSOC);
    };
    $summary=$all("SELECT COUNT(DISTINCT r.user_id) AS artists,$counts".$join.$where,$args)[0];
    $patterns=$all("SELECT r.family,r.energy,r.concern,r.recipe,$counts".$join.$where.
        " AND r.state='completed' GROUP BY r.family,r.energy,r.concern,r.recipe ORDER BY reviewed DESC,`generated` DESC,r.family,r.concern LIMIT 60",$args);
    $users=$all("SELECT r.user_id,$counts,MAX(r.created_at) AS last_at".$join.$where.' GROUP BY r.user_id ORDER BY last_at DESC LIMIT 50',$args);
    $history=$all('SELECT r.id,r.user_id,r.track_id,r.created_at,r.sent_at,r.state,r.model,r.from_ms,r.frames,r.variant,r.family,r.energy,
        r.concern,r.recipe,a.asset_id,a.created_at AS generated_at,a.recipe AS applied,a.learned_from,a.removed_at'.$join.$where.
        ' AND r.id<? ORDER BY r.id DESC LIMIT 51',[...$args,$before?:PHP_INT_MAX]);
    $more=count($history)>50;if($more)array_pop($history);
    $corrections=stem_correction_totals($pdo,$user,$owner);
    $outcomes=$all("SELECT CASE WHEN a.learned_from IS NULL THEN 'initial' ELSE 'learned' END AS basis,
        $counts".$join.$where." AND r.state='completed' AND a.asset_id IS NOT NULL AND a.removed_at IS NULL
        GROUP BY CASE WHEN a.learned_from IS NULL THEN 'initial' ELSE 'learned' END",$args);
    return compact('summary','patterns','users','history','more','corrections','outcomes');
}

function stem_correction_totals(PDO $pdo,array $user,int $owner=0): array
{
    if(!user_has_role('admin',$user))throw new DomainException('Administrator access required.',403);
    $empty=['accept'=>0,'adjust'=>0,'reject'=>0];
    $bucket=['original'=>0,'standard'=>0,'personal'=>0];
    $trials=['blind'=>$bucket,'labeled'=>$bucket];
    $totals=$empty+['adapted'=>0,'copies'=>0,'initial'=>$empty,'learned'=>$empty,'issues'=>[]];
    if(!function_exists('stem_inspection_ready')||!stem_inspection_ready($pdo))return $totals;
    $sql="SELECT f.evidence_json,p.evidence_json AS preview FROM stem_inspection_events f
        JOIN stem_inspection_runs r ON f.run_id=r.run_id AND r.user_id=f.actor_user_id
        JOIN tracks t ON t.id=r.track_id AND t.workspace_id=r.workspace_id
        JOIN artist_workspaces_v181 w ON w.id=r.workspace_id AND w.artist_user_id=r.user_id
        JOIN users u ON u.id=r.user_id AND u.is_active=1
        JOIN stem_inspection_events p ON p.event_id=f.parent_event AND p.run_id=r.run_id AND p.phase=5
            AND p.actor_user_id=f.actor_user_id AND p.source_key=f.source_key AND p.marker_no=f.marker_no
        WHERE f.phase=6 AND (t.owner_user_id IS NULL OR t.owner_user_id=0 OR t.owner_user_id=r.user_id)
          AND NOT EXISTS (SELECT 1 FROM track_stems st LEFT JOIN track_projects pr ON pr.id=st.project_id AND pr.track_id=st.track_id
            WHERE st.track_id=r.track_id AND st.is_active=1 AND (st.workspace_id IS NULL OR st.workspace_id<>r.workspace_id
              OR pr.workspace_id IS NULL OR pr.workspace_id<>r.workspace_id OR st.rpp_fx_summary LIKE '%Library tempo:%BPM%'))" .($owner>0?' AND r.user_id=?':'').' ORDER BY f.created_at DESC,f.event_id DESC LIMIT 1000';
    $stmt=$pdo->prepare($sql);$stmt->execute($owner>0?[$owner]:[]);
    while($row=$stmt->fetch(PDO::FETCH_ASSOC)){
        $d=json_decode($row['evidence_json'],true);
        if(($d['scope']??'')!=='workspace'||($d['status']??'')!=='active'||!empty($d['paused'])||
            !isset(STEM_STRATEGIES[$d['issue']??''])||!isset($empty[$d['choice']??'']))continue;
        $totals[$d['choice']]++;
        $p=json_decode($row['preview'],true);
        $totals[empty($p['based_on'])?'initial':'learned'][$d['choice']]++;
        $totals['issues'][$d['issue']]??=$empty;
        $totals['issues'][$d['issue']][$d['choice']]++;
        if(!empty($p['based_on']))$totals['adapted']++;
        if(!empty($p['wav']))$totals['copies']++;
        $trial=$p['trial']??null;
        if(!$owner&&isset($trial['winner'],$trial['blind'])&&isset($bucket[$trial['winner']])
            &&$trial['winner']===($d['trialWinner']??null)&&!empty($p['based_on'])&&$p['base']!==$p['suggested']){
            $trials[$trial['blind']?'blind':'labeled'][$trial['winner']]++;
        }
    }
    if(!$owner)$totals['trials']=array_map('stem_trial_stats',$trials);
    return $totals;
}

// Wilson score interval for a preference proportion. Original votes are shown
// separately because they do not decide between the two treatments.
function stem_trial_stats(array $counts): array
{
    $n=$counts['personal']+$counts['standard'];
    $result=$counts+['total'=>array_sum($counts),'decisive'=>$n];
    if(!$n)return $result+['rate'=>null,'range'=>null,'signal'=>'No comparison yet'];
    $p=$counts['personal']/$n;$z=1.959964;$z2=$z*$z;
    $mid=($p+$z2/(2*$n))/(1+$z2/$n);
    $width=$z*sqrt(($p*(1-$p)+$z2/(4*$n))/$n)/(1+$z2/$n);
    $low=max(0,$mid-$width);$high=min(1,$mid+$width);
    return $result+['rate'=>round(100*$p,1),'range'=>[round(100*$low,1),round(100*$high,1)],
        'signal'=>$n<10?'Small sample':($low>.5?'Favors personalized':($high<.5?'Favors standard':'No clear preference'))];
}
