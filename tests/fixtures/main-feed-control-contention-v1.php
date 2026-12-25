<?php
declare(strict_types=1);
$testRow=$pdo->query('SELECT * FROM vp3_main_push_v1 WHERE owner_user_id=1')->fetch(PDO::FETCH_ASSOC);
$testParams=['endpoint_hash'=>hash('sha256',$mainSub['endpoint']),'installation'=>$testRow['installation']];
$other=new PDO(preg_replace('/;dbname=[^;]+/','',$dsn).';dbname='.$pdo->query('SELECT DATABASE()')->fetchColumn(),$login,$password,$options);
$pdo->exec('SET SESSION innodb_lock_wait_timeout=11');
$other->beginTransaction();
try{
    $other->query('SELECT id FROM users WHERE id=1 FOR UPDATE')->fetchColumn();
    $other->query('SELECT id FROM vp3_phone_push_config_v1 WHERE id=1 FOR UPDATE')->fetchColumn();
    $start=hrtime(true);
    try{
        $sent=vp3_main_push_control_v1($pdo,$owner,['action'=>'test']+$testParams,$clock+31,false);
    }finally{printf("Send Test elapsed %.3fs\n",(hrtime(true)-$start)/1e9);}
    pas_check($sent['result']==='queued'&&$sent['test_at']===$clock+31&&(hrtime(true)-$start)<1800000000,
        'Send Test queues under unrelated account and configuration locks.');
}finally{$other->rollBack();}
$testInput=['action'=>'test']+$testParams;
$duplicate=vp3_main_push_control_v1($pdo,$owner,$testInput,$clock+32,false);
pas_check($duplicate['test_at']===$sent['test_at'],'An already pending test is not requeued.');
pas_reject(409,fn()=>vp3_main_push_control_v1($pdo,$owner,array_replace($testInput,['installation'=>str_repeat('0',32)]),$clock+32,false),'Reject a different installation.');
pas_reject(401,fn()=>vp3_main_push_control_v1($pdo,['id'=>2],$testInput,$clock+32,false),'Reject another owner.');
$other->beginTransaction();
try{
    $other->query('SELECT installation FROM vp3_main_push_v1 WHERE owner_user_id=1 FOR UPDATE')->fetchColumn();
    $start=hrtime(true);
    try{
        vp3_main_push_control_v1($pdo,$owner,$testInput,$clock+33,false);
        throw new RuntimeException('The installation lock was bypassed');
    }catch(PDOException $ex){
        pas_check(request_performance_poll_busy_v1($ex)&&hrtime(true)-$start<3000000000&&!$pdo->inTransaction()
            &&(int)$pdo->query('SELECT @@SESSION.innodb_lock_wait_timeout')->fetchColumn()===11,
            'A busy installation rolls back promptly and restores the connection timeout.');
    }
}finally{$other->rollBack();}
$pdo->exec("UPDATE users SET is_active=0 WHERE id=1");
pas_reject(403,fn()=>vp3_main_push_control_v1($pdo,$owner,$testInput,$clock+34,false),'Reject a disabled account.');
