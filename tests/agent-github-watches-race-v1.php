<?php
declare(strict_types=1);

// Independent race qualification. Every provider response comes from a local fixture.
if(PHP_SAPI!=='cli')throw new RuntimeException('CLI only.');
$raceChild=($argv[1]??'')==='child';
$raceInput=null;
if($raceChild){
    $path=$argv[2]??'';
    if(!str_starts_with($path,sys_get_temp_dir().'/vp3-github-watch-race-'))throw new RuntimeException('Isolated race input required.');
    $raceInput=json_decode((string)file_get_contents($path),true,32,JSON_THROW_ON_ERROR);
    putenv('VP3_PR_FIXTURE_ROOT='.$raceInput['root']);
}else{
    $raceDirectory=sys_get_temp_dir().'/vp3-github-watch-race-'.bin2hex(random_bytes(8));
    if(!mkdir($raceDirectory,0700))throw new RuntimeException('Cannot create isolated race directory.');
    putenv('VP3_PR_FIXTURE_ROOT='.$raceDirectory);
}
require __DIR__.'/fixtures/agent-development-github-v1.php';
require_once dirname(__DIR__).'/includes/agent-github-watches-v1.php';

if($raceChild){
    $dsn=$raceInput['dsn'];
    if(!is_string($dsn)||!str_starts_with($dsn,'mysql:')||!preg_match('/;dbname=vp3_pr_tracker_[a-f0-9]{10}\z/D',$dsn))throw new RuntimeException('Disposable native database required.');
    $pdo=new PDO($dsn,$raceInput['user'],$raceInput['password'],[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC]);
    $GLOBALS['pr_fixture_pdo']=$pdo;
    $connection=(int)$pdo->query('SELECT CONNECTION_ID()')->fetchColumn();
    $hold=($argv[3]??'')==='hold';
    if($hold)$pdo->beginTransaction();
    else{echo json_encode(['phase'=>'ready','connection'=>$connection])."\n";flush();}
    $claim=vp3_github_watch_claim_v1($pdo,$raceInput['candidate'],(int)$raceInput['now']);
    if($hold){
        echo json_encode(['phase'=>'locked','connection'=>$connection,'claimed'=>$claim!==null])."\n";flush();
        if(trim((string)fgets(STDIN))!=='commit')throw new RuntimeException('Missing native race commit signal.');
        $pdo->commit();
    }
    echo json_encode(['claimed'=>$claim!==null],JSON_THROW_ON_ERROR)."\n";
    exit;
}

$raceChecks=0;
function gwr_check(bool $ok,string $label):void
{
    if(!$ok)throw new RuntimeException($label);
    $GLOBALS['raceChecks']++;
}
function gwr_reject(callable $operation,int $status,string $label):void
{
    try{$operation();}catch(Vp3DevelopmentGitHubErrorV1 $error){gwr_check($error->getCode()===$status,$label.' (status '.$error->getCode().')');return;}
    throw new RuntimeException($label.' was accepted');
}
function gwr_fixture():array
{
    $pdo=pr_fixture_connect();pr_fixture_seed($pdo);vp3_github_watches_install_v1($pdo);
    $owner=current_user();$state=pr_fixture_github_grant($pdo,$owner);
    $state=vp3_github_policy_save_v1($pdo,$owner,['revision'=>$state['revision'],'repositories'=>[1357596172],
        'updates'=>true,'agent_read'=>false,'code_read'=>false],'vp3_dev_pr_http_v1');
    return [$pdo,$owner,$state['revision'],time()];
}
function gwr_create(PDO $pdo,array $owner,string $policy,int $now,int $number=1008):array
{
    return vp3_github_watch_create_v1($pdo,$owner,1357596172,$number,'vp3_dev_pr_http_v1',$now,$policy);
}
function gwr_row(PDO $pdo,string $id):array
{
    $row=vp3_github_watch_row_v1($pdo,1,$id);
    if(!$row)throw new RuntimeException('Missing fixture watch.');
    return $row;
}
function gwr_passed(string $path,string $token,int $timeout):array
{
    $response=vp3_dev_pr_http_v1($path,$token,$timeout);
    foreach(['check_runs','workflow_runs'] as $field){
        if(!isset($response['body'][$field]))continue;
        foreach($response['body'][$field] as &$row){$row['status']='completed';$row['conclusion']='success';}unset($row);
    }
    return $response;
}

try{
    // A current controller session does not grant permission to attach a newly moved policy.
    [$pdo,$owner,$policy,$now]=gwr_fixture();
    $moved=vp3_github_policy_save_v1($pdo,$owner,['revision'=>$policy,'repositories'=>[1357596172],
        'updates'=>true,'agent_read'=>false,'code_read'=>true],'vp3_dev_pr_http_v1');
    gwr_reject(fn()=>gwr_create($pdo,$owner,$policy,$now),409,'Stale policy cannot create a watch');
    gwr_check((int)$pdo->query('SELECT COUNT(*) FROM agent_github_watches_v1')->fetchColumn()===0,'Stale creation leaves no durable watch');
    $watch=gwr_create($pdo,$owner,$moved['revision'],$now);
    $paused=vp3_github_watch_control_v1($pdo,$owner,$watch['id'],$watch['revision'],'pause',$now);
    gwr_reject(fn()=>vp3_github_watch_control_v1($pdo,$owner,$watch['id'],$paused['revision'],'resume',$now,$policy),409,'Stale policy cannot resume a watch');
    gwr_check(gwr_row($pdo,$watch['id'])['status']==='paused','Rejected resume leaves the watch paused');

    // Pause lands after provider work begins but before publication of its new milestone.
    [$pdo,$owner,$policy,$now]=gwr_fixture();$watch=gwr_create($pdo,$owner,$policy,$now);
    vp3_github_watch_tick_v1($pdo,$now,'vp3_dev_pr_http_v1');
    $before=gwr_row($pdo,$watch['id']);$cache=vp3_github_setting_v1($pdo,vp3_github_cache_key_v1(1,1357596172,1008));$pausedDuring=false;
    $transport=static function(string $path,string $token,int $timeout)use($pdo,$owner,$watch,$now,&$pausedDuring):array{
        if(!$pausedDuring&&str_contains($path,'/check-runs')){
            $pausedDuring=true;$current=gwr_row($pdo,$watch['id']);
            vp3_github_watch_control_v1($pdo,$owner,$watch['id'],$current['revision'],'pause',$now+120);
        }
        return gwr_passed($path,$token,$timeout);
    };
    $result=vp3_github_watch_tick_v1($pdo,$now+120,$transport);
    gwr_check($pausedDuring&&$result['superseded']===1,'Pause during a provider read supersedes its result');
    gwr_check(gwr_row($pdo,$watch['id'])['status']==='paused','Late worker cannot undo pause');
    gwr_check(gwr_row($pdo,$watch['id'])['record_enc']===$before['record_enc'],'Late worker cannot replace the paused observation');
    gwr_check(vp3_github_setting_v1($pdo,vp3_github_cache_key_v1(1,1357596172,1008))===$cache,'Late worker cannot publish a cache after pause');
    gwr_check(vp3_github_events_v1($pdo,$owner)===[],'Late passed response creates no milestone after pause');

    // A revoked repository while the source is in flight cannot leave readable evidence.
    [$pdo,$owner,$policy,$now]=gwr_fixture();$watch=gwr_create($pdo,$owner,$policy,$now);$revoked=false;
    $transport=static function(string $path,string $token,int $timeout)use($pdo,$owner,$policy,&$revoked):array{
        if(!$revoked&&str_contains($path,'/check-runs')){
            $revoked=true;vp3_github_policy_save_v1($pdo,$owner,['revision'=>$policy,'repositories'=>[],
                'updates'=>true,'agent_read'=>false,'code_read'=>false],'vp3_dev_pr_http_v1');
        }
        return gwr_passed($path,$token,$timeout);
    };
    vp3_github_watch_tick_v1($pdo,$now,$transport);$state=vp3_github_watches_state_v1($pdo,$owner,$now);
    gwr_check($revoked&&$state['watches'][0]['record']===null&&$state['watches'][0]['repository']==='','Revoked repository response is redacted');
    gwr_check(vp3_github_setting_v1($pdo,vp3_github_cache_key_v1(1,1357596172,1008))===[],'Revoked in-flight response is never published to the shared source cache');
    gwr_check(vp3_github_events_v1($pdo,$owner)===[],'Revoked in-flight response creates no milestone');

    // A newly moving head invalidates the earlier Agent source even while history is retained.
    [$pdo,$owner,$policy,$now]=gwr_fixture();$watch=gwr_create($pdo,$owner,$policy,$now);
    vp3_github_watch_tick_v1($pdo,$now,'gwr_passed');$before=gwr_row($pdo,$watch['id']);$headReads=0;
    $transport=static function(string $path,string $token,int $timeout)use(&$headReads):array{
        $response=gwr_passed($path,$token,$timeout);
        if(str_ends_with($path,'/pulls/1008')&&++$headReads===2)$response['body']['head']['sha']=str_repeat('f',40);
        return $response;
    };
    $changed=vp3_github_watch_tick_v1($pdo,$now+120,$transport);
    gwr_check($changed['deferred']===1&&gwr_row($pdo,$watch['id'])['status']==='active','Moving PR head remains a retryable watch');
    gwr_check(vp3_github_setting_v1($pdo,vp3_github_cache_key_v1(1,1357596172,1008))===[],'Moving head withdraws the old current Agent source');
    gwr_check(gwr_row($pdo,$watch['id'])['record_enc']===$before['record_enc']&&vp3_github_watches_state_v1($pdo,$owner,$now+120)['watches'][0]['health']['state']!=='healthy','Prior observation remains explicitly stale history');

    // A second worker cannot consume the same rotating credential while an owner lease is held.
    [$pdo,$owner,$policy,$now]=gwr_fixture();$one=gwr_create($pdo,$owner,$policy,$now,1008);$two=gwr_create($pdo,$owner,$policy,$now,1011);
    $nested=null;$inside=false;
    $transport=static function(string $path,string $token,int $timeout)use($pdo,$now,&$nested,&$inside):array{
        if(!$inside&&str_contains($path,'/check-runs')){$inside=true;$nested=vp3_github_watch_tick_v1($pdo,$now,'vp3_dev_pr_http_v1');}
        return vp3_dev_pr_http_v1($path,$token,$timeout);
    };
    $outer=vp3_github_watch_tick_v1($pdo,$now,$transport,1);
    gwr_check($nested!==null&&$nested['claimed']===0&&$outer['updated']===1,'Concurrent worker defers both same-owner candidates during a live lease');
    gwr_check((int)$pdo->query('SELECT COUNT(*) FROM agent_github_watches_v1 WHERE last_success_epoch>0')->fetchColumn()===1,'One bounded worker pass publishes one observation');

    // A crashed worker's old token cannot overwrite the worker that reclaimed its lease.
    [$pdo,$owner,$policy,$now]=gwr_fixture();$watch=gwr_create($pdo,$owner,$policy,$now);
    $first=vp3_github_watch_claim_v1($pdo,['id'=>$watch['id'],'owner_user_id'=>1],$now);
    $second=vp3_github_watch_claim_v1($pdo,['id'=>$watch['id'],'owner_user_id'=>1],$now+VP3_GITHUB_WATCH_LEASE_V1+1);
    gwr_check($first!==null&&$second!==null&&$first['lease_token']!==$second['lease_token'],'Expired lease is reclaimed under a new token');
    $ctx=vp3_github_repo_access_v1($pdo,$owner,1357596172,false,'gwr_passed');$record=vp3_github_fetch_pr_v1($ctx,1008);
    $done=$now+VP3_GITHUB_WATCH_LEASE_V1+2;
    gwr_check(vp3_github_watch_complete_v1($pdo,$second,$ctx,$record,$done),'Reclaimed worker can publish');
    $committed=gwr_row($pdo,$watch['id']);$old=$record;$old['head']=str_repeat('f',40);$old['state']='failure';
    gwr_check(!vp3_github_watch_complete_v1($pdo,$first,$ctx,$old,$done),'Expired worker cannot overwrite the current observation');
    gwr_check(vp3_github_watch_fail_v1($pdo,$first,new Vp3DevelopmentGitHubErrorV1('fixture',503),$done)==='superseded','Expired worker failure cannot clear the current result');
    gwr_check(gwr_row($pdo,$watch['id'])===$committed,'Old completion and failure preserve the winner byte for byte');

    // Webhooks arriving during a read survive its completion and trigger one fresh next read.
    [$pdo,$owner,$policy,$now]=gwr_fixture();$watch=gwr_create($pdo,$owner,$policy,$now);$woke=false;
    $transport=static function(string $path,string $token,int $timeout)use($pdo,$now,&$woke):array{
        if(!$woke&&str_contains($path,'/check-runs')){$woke=true;vp3_github_watch_wake_v1($pdo,5,1357596172,1008,$now);}
        return vp3_dev_pr_http_v1($path,$token,$timeout);
    };
    $result=vp3_github_watch_tick_v1($pdo,$now,$transport);
    gwr_check($woke&&$result['updated']===1&&(int)gwr_row($pdo,$watch['id'])['next_due_epoch']===$now,'In-flight webhook wake is not lost at completion');
    $again=vp3_github_watch_tick_v1($pdo,$now,'vp3_dev_pr_http_v1');
    gwr_check($again['updated']===1&&(int)gwr_row($pdo,$watch['id'])['next_due_epoch']>$now,'One subsequent fresh check consumes the wake');
    $stable=gwr_row($pdo,$watch['id'])['evidence_revision'];
    $same=vp3_github_repo_access_v1($pdo,$owner,1357596172,false,'vp3_dev_pr_http_v1');$sameRecord=vp3_github_fetch_pr_v1($same,1008);
    $sameRecord['observed_at']='2099-01-01T00:00:00+00:00';$sameRecord['observed_epoch']=4070908800;
    $claim=vp3_github_watch_claim_v1($pdo,['id'=>$watch['id'],'owner_user_id'=>1],$now+120);
    vp3_github_watch_complete_v1($pdo,$claim,$same,$sameRecord,$now+120);
    gwr_check(gwr_row($pdo,$watch['id'])['evidence_revision']===$stable,'Unchanged provider facts retain a stable evidence revision');

    // Credential-wide backoff cannot be shortened by webhooks or user resume/recreate actions.
    [$pdo,$owner,$policy,$now]=gwr_fixture();$one=gwr_create($pdo,$owner,$policy,$now,1008);$two=gwr_create($pdo,$owner,$policy,$now,1011);
    $rate=static fn()=>['status'=>429,'headers'=>['retry-after'=>'300'],'body'=>[]];
    $result=vp3_github_watch_tick_v1($pdo,$now,$rate);
    gwr_check($result['claimed']===1&&$result['deferred']===1,'Rate limit defers all watches using the same credential');
    vp3_github_watch_wake_v1($pdo,5,1357596172,null,$now+1);
    gwr_check((int)gwr_row($pdo,$one['id'])['next_due_epoch']>=$now+300&&(int)gwr_row($pdo,$two['id'])['next_due_epoch']>=$now+300,'Webhook preserves credential-wide retry boundary');
    $current=gwr_row($pdo,$one['id']);$paused=vp3_github_watch_control_v1($pdo,$owner,$one['id'],$current['revision'],'pause',$now+1);
    vp3_github_watch_control_v1($pdo,$owner,$one['id'],$paused['revision'],'resume',$now+2,$policy);
    gwr_check((int)gwr_row($pdo,$one['id'])['retry_until']>=$now+300,'Resume cannot evade a provider retry boundary');
    $reads=0;$transport=static function(string $path,string $token,int $timeout)use(&$reads):array{$reads++;return vp3_dev_pr_http_v1($path,$token,$timeout);};
    $deferred=vp3_github_watch_tick_v1($pdo,$now+3,$transport);
    gwr_check($deferred['claimed']===0&&$reads===0,'Deferred credential makes no provider requests');

    // An actual second PHP process competes on the native owner row lock.
    if($pdo->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql'){
        [$pdo,$owner,$policy,$now]=gwr_fixture();$watch=gwr_create($pdo,$owner,$policy,$now);
        $database=(string)$pdo->query('SELECT DATABASE()')->fetchColumn();
        $dsn=preg_replace('/;dbname=[^;]*/','',(string)getenv('VP3_TEST_MYSQL_DSN')).';dbname='.$database;
        $input=$raceDirectory.'/native.json';
        file_put_contents($input,json_encode(['dsn'=>$dsn,'user'=>getenv('VP3_TEST_MYSQL_USER')?:'root','password'=>getenv('VP3_TEST_MYSQL_PASS')?:'',
            'root'=>$raceDirectory,'candidate'=>['id'=>$watch['id'],'owner_user_id'=>1],'now'=>$now],JSON_THROW_ON_ERROR));chmod($input,0600);
        $children=[];$connections=[];
        try{
            foreach(['hold','run'] as $mode){
                $process=proc_open([PHP_BINARY,__FILE__,'child',$input,$mode],[0=>['pipe','r'],1=>['pipe','w'],2=>['pipe','w']],$pipes);
                if(!is_resource($process))throw new RuntimeException('Cannot start native watch race.');
                stream_set_timeout($pipes[1],15);$children[]=[$process,$pipes];
                $ready=json_decode((string)fgets($pipes[1]),true);
                $connections[$mode]=(int)($ready['connection']??0);
                gwr_check(($ready['phase']??'')===($mode==='hold'?'locked':'ready')&&$connections[$mode]>0,'Native contender reaches '.$mode.' boundary');
                if($mode==='hold')gwr_check(($ready['claimed']??false)===true,'First native contender holds its durable claim transaction');
            }
            // Prove the contender's users(1) primary record request is blocked by
            // this holder. MySQL 8 exposes this live edge in performance_schema.
            // INNODB_TRX has a 100ms idle cache: 10ms polling can indefinitely
            // preserve the snapshot taken just before the contender starts waiting.
            $mariaDb=str_contains((string)$pdo->getAttribute(PDO::ATTR_SERVER_VERSION),'MariaDB');
            $wait=$pdo->prepare($mariaDb?"SELECT 1 FROM information_schema.innodb_lock_waits w
                JOIN information_schema.innodb_trx requester ON requester.trx_id=w.requesting_trx_id
                JOIN information_schema.innodb_trx blocker ON blocker.trx_id=w.blocking_trx_id
                JOIN information_schema.innodb_locks requested ON requested.lock_id=w.requested_lock_id
                WHERE requester.trx_mysql_thread_id=? AND blocker.trx_mysql_thread_id=?
                    AND requester.trx_state='LOCK WAIT' AND requested.lock_table=?
                    AND requested.lock_index='PRIMARY' AND requested.lock_type='RECORD'
                    AND requested.lock_data='1' LIMIT 1"
                :"SELECT 1 FROM performance_schema.data_lock_waits w
                JOIN performance_schema.threads requester ON requester.THREAD_ID=w.REQUESTING_THREAD_ID
                JOIN performance_schema.threads blocker ON blocker.THREAD_ID=w.BLOCKING_THREAD_ID
                JOIN performance_schema.data_locks requested ON requested.ENGINE=w.ENGINE
                    AND requested.ENGINE_LOCK_ID=w.REQUESTING_ENGINE_LOCK_ID
                WHERE requester.PROCESSLIST_ID=? AND blocker.PROCESSLIST_ID=?
                    AND requested.OBJECT_SCHEMA=? AND requested.OBJECT_NAME='users'
                    AND requested.INDEX_NAME='PRIMARY' AND requested.LOCK_TYPE='RECORD'
                    AND requested.LOCK_STATUS='WAITING' AND requested.LOCK_DATA='1' LIMIT 1");
            $waitParameters=[$connections['run'],$connections['hold'],$mariaDb?'`'.$database.'`.`users`':$database];
            // MariaDB uses the transaction/lock snapshot tables; allow their
            // 100ms cache to refresh between observations, within the same 5s bound.
            $waitIntervalMicros=$mariaDb?150000:10000;$waitDeadline=hrtime(true)+5_000_000_000;$waiting=false;
            while(hrtime(true)<$waitDeadline){
                $wait->execute($waitParameters);$waiting=$wait->fetchColumn()!==false;$wait->closeCursor();
                if($waiting)break;
                $remainingMicros=intdiv($waitDeadline-hrtime(true),1000);
                if($remainingMicros>0)usleep(min($waitIntervalMicros,$remainingMicros));
            }
            if(!$waiting){
                $diagnostic=['connections'=>$connections,'observer'=>$mariaDb?'innodb_lock_waits':'data_lock_waits',
                    'transactions'=>$pdo->query('SELECT trx_mysql_thread_id,trx_state,trx_query FROM information_schema.innodb_trx')->fetchAll(PDO::FETCH_ASSOC)];
                foreach($children as $index=>[$process,$pipes]){
                    stream_set_blocking($pipes[1],false);stream_set_blocking($pipes[2],false);
                    $diagnostic['child_'.$index]=['status'=>proc_get_status($process),'stdout'=>stream_get_contents($pipes[1]),'stderr'=>stream_get_contents($pipes[2])];
                }
                fwrite(STDERR,json_encode($diagnostic,JSON_THROW_ON_ERROR)."\n");
            }
            gwr_check($waiting,'Second native worker waits on the real owner-row transaction lock');
            fwrite($children[0][1][0],"commit\n");
            $outcomes=[];
            foreach($children as [$process,$pipes]){
                fclose($pipes[0]);$out=stream_get_contents($pipes[1]);$error=stream_get_contents($pipes[2]);fclose($pipes[1]);fclose($pipes[2]);
                $exit=proc_close($process);gwr_check($exit===0&&$error==='','Native contenders finish without a deadlock or exception');
                $outcomes[]=(bool)(json_decode(trim($out),true,8,JSON_THROW_ON_ERROR)['claimed']??false);
            }
            $children=[];
            gwr_check($outcomes===[true,false],'Native competing workers produce exactly one claim');
            gwr_check((int)$pdo->query("SELECT COUNT(*) FROM agent_github_watches_v1 WHERE lease_token<>''")->fetchColumn()===1,'Exactly one native lease is persisted');
        }finally{
            foreach($children as [$process,$pipes]){
                if(is_resource($process))proc_terminate($process);
                foreach($pipes as $pipe)if(is_resource($pipe))fclose($pipe);
                if(is_resource($process))proc_close($process);
            }
            unlink($input);
        }
    }
    echo 'AGENT_GITHUB_WATCHES_RACE_V1=PASS ('.$raceChecks.' cases; '.$pdo->getAttribute(PDO::ATTR_DRIVER_NAME).")\n";
}finally{
    foreach(glob($raceDirectory.'/*')?:[] as $path)if(is_file($path))unlink($path);
    // The native encryption helper uses a private key directory in the disposable fixture root.
    foreach(glob($raceDirectory.'/private/*')?:[] as $path)if(is_file($path))unlink($path);
    if(is_dir($raceDirectory.'/private'))rmdir($raceDirectory.'/private');
    if(is_dir($raceDirectory))rmdir($raceDirectory);
}
