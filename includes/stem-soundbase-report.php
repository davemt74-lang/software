<?php
declare(strict_types=1);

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
    $totals=$empty+['adapted'=>0,'copies'=>0,'initial'=>$empty,'learned'=>$empty,'issues'=>[]];
    if(!function_exists('stem_inspection_ready')||!stem_inspection_ready($pdo))return $totals;
    $sql="SELECT f.evidence_json,p.evidence_json AS preview FROM stem_inspection_events f
        JOIN stem_inspection_runs r ON f.run_id=r.run_id AND r.user_id=f.actor_user_id
        JOIN stem_inspection_events p ON p.event_id=f.parent_event AND p.run_id=r.run_id AND p.phase=5
            AND p.actor_user_id=f.actor_user_id AND p.source_key=f.source_key AND p.marker_no=f.marker_no
        WHERE f.phase=6".($owner>0?' AND r.user_id=?':'').' ORDER BY f.created_at DESC,f.event_id DESC LIMIT 1000';
    $stmt=$pdo->prepare($sql);$stmt->execute($owner>0?[$owner]:[]);
    while($row=$stmt->fetch(PDO::FETCH_ASSOC)){
        $d=json_decode($row['evidence_json'],true);
        if(($d['scope']??'')!=='workspace'||($d['status']??'')!=='active'||!empty($d['paused'])||
            !in_array($d['issue']??'',['clip','peak','balance'],true)||!isset($empty[$d['choice']??'']))continue;
        $totals[$d['choice']]++;
        $p=json_decode($row['preview'],true);
        $totals[empty($p['based_on'])?'initial':'learned'][$d['choice']]++;
        $totals['issues'][$d['issue']]??=$empty;
        $totals['issues'][$d['issue']][$d['choice']]++;
        if(!empty($p['based_on']))$totals['adapted']++;
        if(!empty($p['wav']))$totals['copies']++;
    }
    return $totals;
}
