<?php
declare(strict_types=1);

// The isolated native mission fixture and the production policy have different
// authority providers. Pass only results of read-only inspections between them.
if(PHP_SAPI!=='cli')exit(64);
if(($argv[1]??'')==='--rows'){
    ob_start();
    require __DIR__.'/agent-initiative-mission-evidence-v1.php';
    require_once dirname(__DIR__).'/includes/agent-specialist-delivery-v5.php';
    $writer->exec("DELETE FROM agent_cloud_missions_v1");
    $read=static fn(PDO $db,array $u,array $binding,string $role,int $offset,array $stamp)=>vp3_delivery_mission_v5($db,$scope,$offset);
    $sets=[];$seeded=0;
    foreach([5,9,21] as $size){
        while($seeded<$size){
            $m=mission_capability_seed($writer,'archive-'.(++$seeded),['web.search'],false);
            $writer->prepare('UPDATE agent_cloud_missions_v1 SET created_at=? WHERE mission_id=?')
                ->execute([gmdate('Y-m-d H:i:s',time()-100+$seeded),$m['id']]);
        }
        $writer->exec("UPDATE agent_workflow_runs SET status='approved' WHERE id IN (SELECT run_id FROM agent_cloud_missions_v1)");
        $writer->exec("UPDATE agent_workflow_runs SET status='cancelled' WHERE id=(SELECT run_id FROM agent_cloud_missions_v1 ORDER BY created_at ASC LIMIT 1)");
        $writer->exec("UPDATE agent_workflow_runs SET status='failed' WHERE id=(SELECT run_id FROM agent_cloud_missions_v1 ORDER BY created_at DESC LIMIT 1)");
        $first=vp3_delivery_mission_v5($reader,$scope,0)[1];
        $sets[$size]['blockers']=array_keys(array_filter($first,static fn($r)=>$r['observed']==='step_failed'));
        foreach(['active','cancelled'] as $phase){
            if($phase==='cancelled')$writer->exec("UPDATE agent_workflow_runs SET status='cancelled' WHERE id IN (SELECT run_id FROM agent_cloud_missions_v1)");
            for($offset=0;$offset<$size;$offset+=4){
                $sets[$size][$phase][$offset]=vp3_evidence_discovery_v5($reader,$scope['user'],['enabled'=>true],
                    'mission',['review_offset'=>$offset,'stamp'=>['id'=>'mission']],$read,false,null);
            }
        }
    }
    mission_capability_check(!$reader->writeAttempts,'Source inspection did not mutate the store');
    ob_end_clean();
    echo json_encode($sets,JSON_THROW_ON_ERROR);
    exit;
}
require_once dirname(__DIR__).'/includes/agent-specialist-work-cycle-v1.php';
require_once dirname(__DIR__).'/includes/agent-specialist-review-v2.php';
require_once dirname(__DIR__).'/includes/agent-loop-v1.php';
function archive_check(bool $ok,string $label):void{
    if(!$ok)throw new RuntimeException($label);
    echo "OK $label\n";
}
$child=proc_open([PHP_BINARY,__FILE__,'--rows'],[1=>['pipe','w']],$pipes);
$data=stream_get_contents($pipes[1]);fclose($pipes[1]);
archive_check(proc_close($child)===0,'Native inspection in a disposable store');
$sets=json_decode($data,true,512,JSON_THROW_ON_ERROR);
$archiveAuthority=hash('sha256','mission:active');
$now=time();
$advance=static function(array &$row,array $pages,int $steps)use(&$archiveAuthority,&$now){
    for($i=0;$i<$steps;$i++){
        $now=max($now+1,vp3_review_eligible_at_v2($row));
        $token=vp3_review_claim_v2($row,$now);
        $r=$pages[$row['review_offset']??0];
        [$r,$scan]=vp3_review_scan_v7($row,$r,$archiveAuthority,$now);
        if(!$token||!vp3_review_finish_v2($row,$token,$r,$now))throw new RuntimeException('Mission checkpoint failed');
        $row['role_epoch']=$archiveAuthority;
        $row['scan_v7']=$scan;
        $row['source_pages']=vp3_review_pages_v12($row['source_pages']??[],$r,$now);
    }
};
foreach([5,9,21] as $size){
    ['active'=>$active,'cancelled'=>$cancelled,'blockers'=>$blockers]=$sets[$size];
    $row=vp3_review_initial_v2(['id'=>'mission'],$now-301);$turns=(int)ceil($size/4);
    $advance($row,$active,$turns);
    archive_check($row['coverage']==='limited'&&!isset($row['archive_has_findings']),"$size first traversal is partial");
    $advance($row,$active,$turns);
    $proof=$row['evidence'];
    archive_check($row['coverage']==='ready'&&$row['found']===0&&$row['archive_has_findings']&&$blockers
        &&$row['reflection']['reason']==='changed_evidence'&&count($row['source_pages'])<=4
        &&!array_diff($blockers,array_merge(...array_column($row['source_pages'],'keys'))),
        "$size empty tail preserves current first-page blockers with bounded opaque lookups");
    $auth=['mission'=>$archiveAuthority,'ob1'=>hash('sha256','ob1')];
    $loop=static fn($state,$mode,$row,$at)=>vp3_loop_reduce_v1($state,[1,7,11,str_repeat('a',32)],$auth,
        ['mission'=>$row],[],[],$mode,$at,'timer');
    $pending=static fn($state)=>array_values(array_filter($state['exchanges'],
        static fn($x)=>$x['from']==='mission'&&$x['to']==='ob1'&&$x['kind']==='finding'));
    foreach(['recent','away'] as $mode){
        $checked[$mode]=$loop([],$mode,$row,$now);
        $finding=$pending($checked[$mode]);
        archive_check(count($finding)===1&&$finding[0]['reason']==='changed_source'&&$finding[0]['count']>0,
            "$size $mode active finding reaches OB1 even when last page is empty");
    }
    $advance($row,$cancelled,$turns);
    archive_check($row['coverage']==='limited' &&$row['evidence']===$proof,"$size cancellation needs confirmation");
    $advance($row,$cancelled,$turns);
    archive_check($row['coverage']==='ready'&&!$row['archive_has_findings']&&!$row['source_pages']&&$row['evidence']!==$proof,
        "$size actually empty traversal clears the previous active evidence");
    foreach(['recent','away'] as $mode){
        $after=$loop($checked[$mode],$mode,$row,$now);
        $finding=$pending($after);
        $cleared=array_filter($finding,static fn($x)=>$x['reason']==='cleared_source'&&$x['count']===0);
        archive_check(count($cleared)===1&&$after['roles']['mission']['found']===0,
            "$size $mode confirmed cancellation reaches OB1 exactly once");
    }
    $advance($row,$active,1);
    $archiveAuthority=hash('sha256',$archiveAuthority);
    $advance($row,$active,$turns-1);
    archive_check($row['coverage']!=='ready'&&!isset($row['archive_has_findings']),"$size grant change invalidates the traversal");
}
echo "ARCHIVE_INTEGRITY_V12=PASS\n";
