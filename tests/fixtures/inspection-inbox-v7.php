<?php
declare(strict_types=1);

/** Same receipt and isolation contract on SQLite and two independent MariaDB connections. */
function inspection_inbox_cases_v7(PDO $db,PDO $peer,callable $check):void
{
    $scope=[1,17,901,str_repeat('d',32)];
    $now=time();$roles=array_keys(vp3_specialist_catalog_v1());$epochs=[];
    $append=static function(string $id,int $seq,string $state='limited')use($db,$scope,$now,&$epochs){
        $epoch=$epochs[$id]??=hash('sha256',$id.'/epoch');
        vp3_role_inspection_v3($db,$scope,$id,['epoch'=>$epoch,'token'=>"$id/$seq"],
            ['coverage'=>$state,'evidence'=>hash('sha256',$id.'/'.intdiv($seq,2)),'found'=>1],$now-60,$now);
    };
    foreach($roles as $role){
        $append($role,0);$append($role,1);$append($role,2);
    }
    $noisy=$roles[0];
    for($i=3;$i<VP3_INSPECTION_BATCH_V7+2;$i++)$append($noisy,$i);
    $append($noisy,100,'unavailable');
    $read=static fn()=>vp3_role_inbox_v7($peer,$scope,$epochs,$roles,$now);
    $first=$read();
    $latest=static fn()=>array_column(vp3_role_rows_v3($peer,$scope,'inspection',$now),'entry_key','role_id');
    $before=$latest();
    // Retransmission of an old lease must not supersede the current sample, even
    // if that sample represents an outage and its predecessor was successful.
    foreach($roles as $role)$append($role,0);
    $check(count($before)===28&&$latest()===$before&&$read()===$first,
        'replaying 28 earlier leases preserves all current samples and every pending receipt');
    $size=static fn(array $b)=>array_sum(array_map('count',$b));
    $check(count($roles)===28&&count($first)===28&&$size($first)===27*3+VP3_INSPECTION_BATCH_V7
        &&count($first[$noisy])===VP3_INSPECTION_BATCH_V7,'a noisy role cannot displace same or changed observations from the other 27');
    $check(array_key_first($first[$noisy])===vp3_role_hash_v3([$scope,$noisy,'inspection',
        hash('sha256',"$noisy/0"),$epochs[$noisy]])&&$first[$noisy][array_key_first($first[$noisy])]['historical'],
        'an unavailable latest observation never erases the first unread receipt');
    foreach([0,1,2,3] as $i){
        $other=$scope;
        $other[$i]=$i===3?str_repeat('c',32):$other[$i]+1;
        $check(!vp3_role_inbox_v7($peer,$other,$epochs,$roles,$now),"scope boundary $i isolates inspection history");
    }
    $changed=$epochs;$changed[$noisy]=str_repeat('a',64);
    $check(count(vp3_role_inbox_v7($peer,$scope,$changed,$roles,$now))===27
        &&!vp3_role_inbox_v7($peer,$scope,$epochs,[$noisy],$now+86400),
        'revoked authority and expired history cannot be acknowledged');
    $check(!vp3_role_due_v7($peer,$scope,$now+29)&&vp3_role_due_v7($peer,$scope,$now+30),
        'the independent wake becomes due at the exact batching boundary');
    $db->beginTransaction();
    vp3_role_ack_inspections_v7($db,$scope,$epochs,$first,$now,700);
    $db->rollBack();
    $check($read()===$first,'a rolled-back assessment consumes no handoffs');
    $append($roles[1],20,'ready');
    $peer->beginTransaction();
    vp3_role_ack_inspections_v7($peer,$scope,$epochs,$first,$now,701);
    $peer->commit();
    $next=$read();
    $check(count($next)===2&&count($next[$noisy])===2&&count($next[$roles[1]])===1,
        'arrival during inference and overflow remain pending for the next reviewer');
    $peer->beginTransaction();
    vp3_role_ack_inspections_v7($peer,$scope,$epochs,$next,$now,702);
    $peer->commit();
    $q=$db->prepare('SELECT run_id,COUNT(*) FROM vp3_role_journal_v3 WHERE '.VP3_ROLE_WHERE_V3."
        AND kind='inspection' GROUP BY run_id");
    $q->execute($scope);$counts=$q->fetchAll(PDO::FETCH_KEY_PAIR);
    $check(!$read()&&(int)$counts[701]===$size($first)&&(int)$counts[702]===3&&(int)$counts[0]===1,
        'all eligible receipts reconcile exactly once and unavailable work gets zero credit');
    $after=$latest();
    foreach($roles as $role)$append($role,1);
    $check(count($after)===28&&$latest()===$after&&!$read(),
        'replayed acknowledged receipts cannot erase the dashboard or wake OB1 again');
}
