<?php
declare(strict_types=1);

require_once __DIR__.'/phone-push-delivery-fixture-v1.php';

$server=null;$schema=null;$file=null;
$configured=(string)getenv('VP3_TEST_MYSQL_DSN');
if($configured!==''){
    if(!str_starts_with($configured,'mysql:'))throw new RuntimeException('Expected an isolated native MySQL server DSN.');
    $serverDsn=preg_replace('/(?:^mysql:|;)dbname=[^;]*(?:;|$)/',str_starts_with(substr($configured,6),'dbname=')?'mysql:':';',$configured);
    $server=ppd_connect($serverDsn);$schema='vp3_phone_push_test_'.bin2hex(random_bytes(8));
    $server->exec('CREATE DATABASE `'.$schema.'` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');
    $dsn=rtrim($serverDsn,';').';dbname='.$schema;
}else{$file=tempnam(sys_get_temp_dir(),'vp3_phone_push_');$dsn='sqlite:'.$file;}

try{
    $GLOBALS['ppd_db']=$pdo=ppd_connect($dsn);$now=time();$key=random_bytes(32);$admin=['role'=>'admin'];
    putenv('VP3_PUSH_FIXTURE_DSN='.$dsn);putenv('VP3_PUSH_FIXTURE_KEY='.bin2hex($key));
    ppd_schema($pdo);
    vp3_phone_push_delivery_install_v1($pdo);
    vp3_phone_push_configure_v1($pdo,$admin,true,$now,$key);
    vp3_phone_push_delivery_configure_v1($pdo,$admin,['enabled'=>true,'revision'=>1,'subject'=>'ops@example.test'],$now,$key);
    $client=ppd_connect($dsn);
    $device=ppd_make($pdo,1,'Cancellation fixture');
    $sends=0;
    // Fault only the disposable outbox. Session variables survive rollback.
    if($server)$pdo->exec("CREATE TRIGGER conflict_once BEFORE UPDATE ON vp3_phone_push_outbox_v1
        FOR EACH ROW BEGIN IF @fail_write>0 AND NEW.state='cancelled' THEN
        SET @fail_write=@fail_write-1;
        SIGNAL SQLSTATE 'HY000' SET MYSQL_ERRNO=1020, MESSAGE_TEXT='fixture changed record';
        END IF; END");
    for($i=0;$i<100;$i++){
        foreach(['before','accepted','unknown'] as $ordering){
            ppd_subscribe($pdo,$device,$now,$key);
            $event=ppd_enqueue($pdo,$device,ppd_source($pdo,$device,$now),$now,$key);
            $ref=$event['event_ref'];
            if($server&&$i===0)$client->exec('SET @fail_write=2');
            if($ordering==='before'){
                $claim=vp3_phone_push_delivery_claim_v1($pdo,$now,'ppd_source_current',$key,$ref);
                if(($claim['state']??'')!=='claimed')throw new LogicException('Expected worker claim');
                ppd_disable($client,$device,$now,$key,false);
                if(vp3_phone_push_delivery_prepare_v1($pdo,$claim,$now,'ppd_source_current',$key)!==null)
                    throw new LogicException('Revoked claim reached transport');
            }else{
                if($server&&$i===0)$pdo->exec('SET @fail_write=2');
                ppd_run($pdo,$now,$key,static function()use($client,$pdo,$device,$now,$key,$ordering,&$sends):array{
                    if(vp3_phone_transaction_active_v1($pdo))throw new LogicException('Transport under lock');
                    $sends++;
                    ppd_disable($client,$device,$now,$key,false);
                    if($ordering==='unknown')throw new RuntimeException('Fixture lost the provider reply');
                    return ppd_accepted();
                },1);
                if($server&&$i===0&&(int)$pdo->query('SELECT @fail_write')->fetchColumn()!==0)
                    throw new LogicException('Did not exercise result conflict');
            }
            if($server&&$i===0&&(int)$client->query('SELECT @fail_write')->fetchColumn()!==0)
                throw new LogicException('Did not exercise cancellation conflict');
            $e=vp3_phone_push_delivery_event_v1($pdo,$ref);
            if($e['state']!=='cancelled'||$e['lease_token']!==null
                ||(int)$e['attempts']!==($ordering==='before'?0:1)
                ||(bool)$e['provider_accepted_epoch']!==($ordering==='accepted')
                ||($ordering==='unknown'&&$e['provider_state']!=='uncertain'))
                throw new LogicException('Invalid terminal state for '.$ordering);
        }
    }
    ppd_subscribe($pdo,$device,$now,$key);
    ppd_run($pdo,$now+90,$key,static function()use(&$sends):array{$sends++;return ppd_accepted();});
    ppd_check($sends===200&&(int)$pdo->query("SELECT COUNT(*) FROM vp3_phone_push_outbox_v1 WHERE state='cancelled'")->fetchColumn()===300,
        '100 revoked before dispatch, 100 accepted in flight, 100 unknown, zero resends after re-enabling');
    $client=null;
}finally{
    unset($GLOBALS['ppd_db']);$pdo=null;
    if($server&&$schema)$server->exec('DROP DATABASE `'.$schema.'`');
    if($file!==null)@unlink($file);
    putenv('VP3_PUSH_FIXTURE_DSN');putenv('VP3_PUSH_FIXTURE_KEY');
}
