<?php
declare(strict_types=1);

require_once dirname(__DIR__).'/includes/browser-usage-v1.php';
require_once dirname(__DIR__).'/includes/web-login-v1.php';

$count = 0;
function checkUsage(bool $ok, string $reason): void {
    global $count;
    if (!$ok) throw new RuntimeException($reason);
    ++$count;
}
function usageDenial(callable $call, int $expected): void {
    try { $call(); } catch (DomainException|InvalidArgumentException $e) {
        checkUsage($e->getCode() === $expected,'wrong refusal code');
        return;
    }
    throw new RuntimeException('accepted rejected sample');
}
function usageCases(PDO $db, ?PDO $other = null): void {
    $owner = 1;
    $db->exec('INSERT INTO users (id) VALUES (1),(2)');
    $revision = str_repeat('7',64);
    $tz = new DateTimeZone('America/Phoenix');
    $t = (new DateTimeImmutable('2026-12-29 09:00:00',$tz))->getTimestamp();
    $desk = str_repeat('1',32); $phone = str_repeat('2',32); $visitor = str_repeat('3',32);
    $newLogin = $db->prepare("INSERT INTO vp3_web_logins_v1(id,user_id,device,browser,platform,signed_in_at,last_seen_at,expires_at,password_revision,credential_hash)
        VALUES (?,?,'Computer','Chrome','Test OS',?,?,?,?,?)");
    foreach ([$desk, $phone, $visitor] as $id) {
        $newLogin->execute([$id,$id === $visitor ? 2 : 1,$t-86400,$t-86400,$t+86400,$revision,str_repeat('9',64)]);
    }
    $sample = static fn(string $tab,int $seq,int $at,int $seconds=30,string $active='1') => [
        'tab'=>str_repeat($tab,24),'seq'=>$seq,'at'=>$at,'seconds'=>$seconds,'active'=>$active,'gap'=>'0',
    ];
    $write = static fn(string $id,array $row)=>vp3_usage_record_v1($db,1,$id,$revision,$row,$row['at']);
    $show = static fn(int $at,string $id)=>vp3_usage_summary_v1($db,1,$id,$revision,$tz,$at);
    $base = $show($t,$desk);
    checkUsage($base['authorized'] === 2 && $base['active'] === 0 && !$base['history'], 'profile count');
    checkUsage($base['usage']['today'] === 0,'zero passive work');
    checkUsage($base['profiles'][0]['duration'] === 86400,'signed in duration includes idle');
    $old = $show($t+1,$desk);
    checkUsage($old['confirmed']===1 && $old['unconfirmed']===1 && $old['authorized']===2,
        'stale browser remains visible without inflating confirmed profiles');
    checkUsage(array_count_values(array_column($old['profiles'],'state'))===['current'=>1,'unconfirmed'=>1],
        'current and stale profiles labeled separately');
    $first = $sample('a',1,$t+30);
    usageDenial(fn()=>$write($visitor,$first),403);
    usageDenial(fn()=>$show($t,$visitor),403);
    usageDenial(fn()=>vp3_usage_record_v1($db,1,$desk,str_repeat('x',64),$first,$t+30),403);
    usageDenial(fn()=>vp3_usage_record_v1($db,1,$desk,$revision,$first,$t+123),422);
    usageDenial(fn()=>vp3_usage_record_v1($db,1,$desk,$revision,$first,$t),422);
    usageDenial(fn()=>$write($desk,$sample('a',1,$t+31,31)),422);
    usageDenial(fn()=>$write($desk,$sample('a',0,$t+31)),422);
    usageDenial(fn()=>$write($desk,$sample('a',1,$t+31,0)),422);
    // A sample spanning local midnight straddles the prior day.
    $midnight = $t - 9*3600;
    $write($desk,$sample('f',1,$midnight+10,30,'0'));
    $mid = $show($midnight+10,$desk);
    checkUsage($mid['usage'] === ['today'=>10,'week'=>30,'month'=>30],'local boundary');
    $db->exec('DELETE FROM vp3_usage_intervals_v1');
    if ($other) {
        $other->beginTransaction();
        $other->query('SELECT id FROM users WHERE id=1 FOR UPDATE')->fetchColumn();
        $db->exec('SET SESSION innodb_lock_wait_timeout=1');
        $write($desk,$first);
        $other->rollBack();
        $other->beginTransaction();
        $other->query("SELECT id FROM vp3_web_logins_v1 WHERE id='$desk' FOR UPDATE")->fetchColumn();
        $start = microtime(true);
        try {
            $write($desk,$sample('a',2,$t+60));
            throw new RuntimeException('busy login did not yield');
        } catch (PDOException $error) {
            checkUsage(in_array((int)$error->errorInfo[1],[1205,3572],true),'wrong lock type');
            checkUsage(microtime(true)-$start<0.75 && !$db->inTransaction(),'slow profile lock or transaction leak');
        }
        $other->rollBack();
    } else $write($desk,$first);
    usageDenial(fn()=>$write($desk,$first),409);
    for ($i=2;$i<=60;++$i) $write($desk,$sample('a',$i,$t+30*$i,30,$i===60?'0':'1'));
    for ($i=1;$i<=20;++$i) $write($desk,$sample('b',$i,$t+30*$i,30,$i===20?'0':'1'));
    for ($i=1;$i<=50;++$i) $write($phone,$sample('c',$i,$t+1200+30*$i));
    usageDenial(fn()=>$write($phone,$sample('c',49,$t+2690)),409);
    $pair = $show($t+2700,$phone);
    checkUsage($pair['authorized']===2 && $pair['active']===1 && !$pair['partial'],'two devices, one active');
    checkUsage($pair['confirmed']===2 && $pair['unconfirmed']===0
        && in_array('recent',array_column($pair['profiles'],'state'),true),'fresh activity confirms profiles');
    checkUsage($pair['usage']===['today'=>2700,'week'=>2700,'month'=>2700],'30 + 25 - 10 = 45 minutes');
    checkUsage(array_sum(array_column(array_column($pair['profiles'],'usage'),'today'))===3300,'same-device tabs merged');
    checkUsage(array_sum(array_column($pair['profiles'],'current'))===1,'current browser');
    foreach ([$phone,$desk,$visitor,$revision,str_repeat('9',64),str_repeat('a',24)] as $private)
        checkUsage(!str_contains(json_encode($pair),$private),'exposed internal identity');
    checkUsage((int)$db->query('SELECT COUNT(*) FROM vp3_usage_intervals_v1')->fetchColumn() === 13,'batch consolidation');
    $closed = $show($t+3000,$phone);
    checkUsage($closed['active']===0 && $closed['usage']===$pair['usage'],'no credit after departure');
    $write($phone,$sample('c',52,$t+3060,30,'0'));
    checkUsage($show($t+3060,$phone)['partial'],'unconfirmed intervals visible');
    $third = str_repeat('4',32);
    $newLogin->execute([$third,1,$t+3060,$t+3060,$t+86400,$revision,str_repeat('8',64)]);
    $three = $show($t+3060,$third);
    checkUsage($three['authorized']===3 && count($three['profiles'])===3 && $three['history']===[],'third profile accepted');
    checkUsage($three['usage']['today']===2730 && $three['active']===0,'new login does not add usage');
    $db->prepare('UPDATE vp3_web_logins_v1 SET expires_at=? WHERE id=?')->execute([$t+3061,$third]);
    usageDenial(fn()=>$show($t+3061,$third),403);
    usageDenial(fn()=>$write($third,$sample('f',1,$t+3090)),403);
    $q=$db->prepare("UPDATE vp3_web_logins_v1 SET revoked_at=?,revoke_reason='logout' WHERE id=?");
    $q->execute([$t+3061,$phone]);
    usageDenial(fn()=>$write($phone,$sample('c',53,$t+3090)),403);
    usageDenial(fn()=>$show($t+3090,$phone),403);
    $after = $show($t+3090,$desk);
    $ended = array_column($after['history'],null,'reason');
    checkUsage($after['authorized']===1 && isset($ended['Expired'],$ended['Signed out']),'isolated logout');
    checkUsage($after['usage']['today']===2730 && $ended['Signed out']['usage']['today']===1530,'logout preserves previous totals');
    checkUsage((int)$db->query("SELECT expires_at FROM vp3_web_logins_v1 WHERE id='$desk'")->fetchColumn()===$t+86400,'no authorization renewal');
    $db->exec('DELETE FROM users WHERE id=1');
    checkUsage(!(int)$db->query('SELECT COUNT(*) FROM vp3_usage_intervals_v1')->fetchColumn(),'owner deletion clears intervals');
}

if (getenv('VP3_TEST_MYSQL_DSN')) {
    $create = static fn() => new PDO(getenv('VP3_TEST_MYSQL_DSN'), getenv('VP3_TEST_MYSQL_USER') ?: 'root',
        getenv('VP3_TEST_MYSQL_PASS') ?: '', [PDO::ATTR_EMULATE_PREPARES=>false,PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
    $db = $create(); $other = $create();
    $name = 'vp3_test_usage_'.bin2hex(random_bytes(6));
    $db->exec('CREATE DATABASE '.$name);
    try {
        $db->exec('USE '.$name);
        $other->exec('USE '.$name);
        $db->exec('CREATE TABLE users (id INT UNSIGNED NOT NULL PRIMARY KEY) ENGINE=InnoDB');
        vp3_web_install_v1($db);
        vp3_web_install_v1($db);
        usageCases($db,$other);

        // Model the scheduled retention pass in isolation, including the
        // per-run cap. An active authorization must survive history cleanup.
        require_once dirname(__DIR__).'/includes/request-performance.php';
        $now = time();
        $cutoff = $now - 35*86400;
        $profile = str_repeat('f',32);
        $insert = $db->prepare("INSERT INTO vp3_web_logins_v1
            (id,user_id,device,browser,platform,signed_in_at,last_seen_at,expires_at,password_revision,credential_hash,revoked_at)
            VALUES (?,2,'Phone','Safari','iOS',?,?,?,?,?,?)");
        foreach ([[$profile,$now+86400,null],[str_repeat('a',32),$cutoff-86400,null],
            [str_repeat('b',32),$now+86400,$cutoff-86400],[str_repeat('c',32),$now+86400,$now-86400]] as [$id,$expiry,$revoked]) {
            $insert->execute([$id,$cutoff-172800,$cutoff-172800,$expiry,str_repeat('6',64),str_repeat('2',64),$revoked]);
        }
        $events = [];
        for ($i=1; $i<=501; $i++) {
            $start=$cutoff-2*$i;
            $end=$start+1;
            $events[]="('$profile','ffffffffffffffffffffffff',$i,$i,$start,$end)";
        }
        $events[]="('$profile','ffffffffffffffffffffffff',502,502,$cutoff,$now)";
        $db->exec('INSERT INTO vp3_usage_intervals_v1 (login_id,tab_key,first_seq,last_seq,start_at,end_at) VALUES '.implode(',',$events));
        $retention = static fn()=>request_performance_poll_transaction_v1($db,static fn()=>vp3_web_cleanup_v1($db));
        $retention();
        checkUsage((int)$db->query('SELECT COUNT(*) FROM vp3_usage_intervals_v1')->fetchColumn()===2,'bounded retention batch');
        $retention();
        checkUsage((int)$db->query('SELECT COUNT(*) FROM vp3_usage_intervals_v1')->fetchColumn()===1,'retain recent usage');
        checkUsage((int)$db->query("SELECT COUNT(*) FROM vp3_web_logins_v1 WHERE id IN (REPEAT('a',32),REPEAT('b',32))")->fetchColumn()===0,'purge old authorizations');
        checkUsage((int)$db->query("SELECT COUNT(*) FROM vp3_web_logins_v1 WHERE id IN (REPEAT('c',32),REPEAT('f',32))")->fetchColumn()===2,'retain active and recently ended authorizations');
    } finally { $db->exec('DROP DATABASE '.$name); }
} else {
    $db = new PDO('sqlite::memory:');
    $db->exec('PRAGMA foreign_keys=ON');
    $db->exec('CREATE TABLE users (id INTEGER PRIMARY KEY)');
    foreach (['web-logins-v1','usage-intervals-v1'] as $schema) {
        $sql = file_get_contents(__DIR__.'/../sql/'.$schema.'.sql');
        $sql = preg_replace(['/^\s*KEY [^\n]+$/m','/\) ENGINE=.+;/'],['',');'],$sql);
        $db->exec($sql);
    }
    usageCases($db);
}
echo 'Browser usage · '.$db->getAttribute(PDO::ATTR_DRIVER_NAME).' · '.$count." checks passed\n";
