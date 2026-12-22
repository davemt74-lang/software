<?php
declare(strict_types=1);

// Deterministic, pre-clock comparisons. These inputs exercise selection and evidence
// semantics only. Real trial attempts come from production adapters in a different process.
require __DIR__.'/fixtures/autonomous-owner-v7.php';
$roles=array_keys($definitions);
$limits=['reads'=>28*16,'model_spend'=>0,'external_effects'=>0,'backlog'=>20,'steps'=>16];
$expected=['silent'=>2,'deadline'=>3,'independent'=>4,'backlog'=>9];
foreach(['full_when_due','selective'] as $policy7){
    $begin=hrtime(true);$read=0;$alerts=[];$credited=[];$origin=[];$queue=[];
    foreach(range(0,15) as $slot){
        foreach($roles as $i=>$role){
            // Identical deadlines, permissions and inputs. Only the change hint is absent on the silent record.
            if($policy7==='selective'&&$slot%5!==0&&!($i===1&&$slot===3)&&!($i===2&&in_array($slot,[4,5],true))&&$i!==3)continue;
            ++$read;
            $found=[];
            if($i===0&&$slot>=2)$found['silent']='entry-1';
            if($i===1&&$slot>=3)$found['deadline']='entry-2';
            if($i===2&&$slot>=4)$found[$slot===4?'independent':'repeat']='entry-3';
            if($i===3){
                $items=[];
                for($j=1;$j<=20;$j++)$items['item-'.$j]=['specialist'=>$role];
                $page=vp3_role_page_v3($items,$queue,2);
                $queue[$role]=hash('sha256',array_key_last($page));
                if(isset($page['item-20']))$found['backlog']='entry-4';
            }
            foreach($found as $name=>$record){
                if(isset($origin[$record]))continue;
                $origin[$record]=true;
                if(isset($expected[$name]))$credited[$name]=$slot-$expected[$name];
                else $alerts[]=$name;
            }
        }
    }
    $result[$policy7]=['verified'=>count($credited),'false_alerts'=>count($alerts),'reads'=>$read,'provider_calls'=>0,
        'lag_in_review_rounds'=>$credited,'cpu_wall_ms'=>round((hrtime(true)-$begin)/1e6,3)];
    scope_check(count($credited)===4&&!$alerts&&$read<=$limits['reads'],$policy7.' respects the same ceiling and deduplicates the original');
}
scope_check(max($result['full_when_due']['lag_in_review_rounds'])===0&&max($result['selective']['lag_in_review_rounds'])>0,
    'scheduled full reads find the silent change first within the zero-spend ceiling');
echo 'POLICY7 '.json_encode(['limits'=>$limits,'result'=>$result,'selection'=>'full_when_due']).PHP_EOL;
foreach($roles as $role){
    $stamp=vp3_specialist_runtime_stamp_v1(vp3_specialist_runtime_access_v1($pdo,$one,$role,true));
    $now=time();
    $row=vp3_review_initial_v2($stamp,$now-301);
    // A misleading record must never turn missing coverage into a quiet success.
    $bad=vp3_review_result_v2($role,['coverage'=>[$role=>'ready'],'items'=>['invalid:1'=>[
        'specialist'=>$role,'ref'=>'invalid:1','revision'=>str_repeat('a',64)]]]);
    $token=vp3_review_claim_v2($row,$now);
    scope_check($bad['coverage']==='unavailable'&&vp3_review_finish_v2($row,$token,$bad,$now)
        &&!$row['checked_epoch']&&!$row['handoff']&&$row['retry_epoch']===$now+30,$role.' rejects a misleading record');
    $queue=['waiting'=>['specialist'=>$role],'alternative'=>['specialist'=>$role]];
    $open=vp3_role_page_v3($queue,[$role=>hash('sha256','waiting')],1);
    scope_check(array_keys($open)===['alternative'],$role.' continues past a dependency');
    $retry=vp3_review_claim_v2($row,$now+30);
    $quiet=vp3_review_result_v2($role,['coverage'=>[$role=>'ready'],'items'=>[]]);
    scope_check($retry!==null&&vp3_review_finish_v2($row,$retry,$quiet,$now+30)
        &&!$row['found']&&$row['next_review_epoch']===$now+330,$role.' credits only the subsequent complete quiet read');
}
echo "CONTRACT7 28\n";
