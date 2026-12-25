<?php
declare(strict_types=1);

/**
 * The existing MySQL suite creates and drops a random, disposable database.
 * Each child owns a fresh connection. Provider output is controlled, while
 * claims, result commits, replay handling and the Chat read model are real.
 */
function stress_timeline_v1(PDO $pdo,array $batch,bool $verify):void
{
    foreach(array_chunk($batch,8,true) as $page){
        $q=$pdo->prepare('SELECT * FROM agent_workflow_runs WHERE id IN ('.implode(',',array_fill(0,count($page),'?')).')');
        $q->execute(array_keys($page));
        $runs=$q->fetchAll(PDO::FETCH_ASSOC);
        $timeline=vp3_response_timeline_v1($pdo,1,77,421,$runs,time());
        if(vp3_response_timeline_v1($pdo,2,77,421,$runs,time())
            ||vp3_response_timeline_v1($pdo,1,78,421,$runs,time())
            ||vp3_response_timeline_v1($pdo,1,77,422,$runs,time()))throw new RuntimeException('Chat scope leak');
        if(!$verify)continue;
        if(count($timeline)!==count($page))throw new RuntimeException('Incomplete history after reopening');
        foreach($timeline as $entry){
            $id=$entry['run_id'];
            if(!isset($page[$id]))throw new RuntimeException('Unknown or repeated run');
            if(!$entry['receipt']||$entry['attempts']!==1||$entry['specialist']!==$page[$id]||$entry['state']!=='completed'
                ||($page[$id]!=='ob1'&&$entry['delivery']!=='private'))throw new RuntimeException('Incorrect history for '.$id);
            unset($page[$id]);
        }
    }
}

function stress_workers_v1(PDO $pdo,string $database,PDOStatement $runs,PDOStatement $actions):void
{
    require_once dirname(__DIR__,2).'/includes/agent-initiative-response-v1.php';
    $roles=['ob1',...array_keys(vp3_specialist_catalog_v1())];
    cycle_mysql_check(count(array_unique($roles))===29,'all specialists and OB1 participate');
    $rounds=max(2,min(40,(int)(getenv('VP3_STRESS_BATCHES')?:2)));
    foreach(['open','closed'] as $mode){
        $batch=[];
        for($round=0;$round<$rounds;$round++)foreach($roles as $role){
            $key=hash('sha256',"stress-$mode-$round-$role");
            $goal=['binding'=>['agent_id'=>77,'conversation_id'=>421,'revision'=>'fixture'],'sources'=>[]];
            if($role!=='ob1')$goal+=['tool'=>'coordination.review','coordination_id'=>$key,'coordination_route'=>['specialist'=>$role]];
            $cap=$role==='ob1'?'initiative.plan':'initiative.prepare';
            $at=gmdate('Y-m-d H:i:s',time()-3);
            $runs->execute([1,77,'agent_initiative',$key,hash('sha256',$key),json_encode($goal,JSON_THROW_ON_ERROR),$cap,$at,$at]);
            $id=(int)$pdo->lastInsertId();
            $actions->execute([$id,1,$cap]);
            $batch[$id]=$role;
        }
        $binding=['agent_id'=>77,'conversation_id'=>421,'revision'=>'fixture'];
        $activity=vp3_specialist_task_activity_v1($pdo,1,77,[],$binding);
        $inventory=vp3_specialist_open_assignments_v1($pdo,1,77,$binding);
        $counts=array_count_values(array_column($inventory,'role_id'));
        foreach(array_slice($roles,1) as $role){
            $row=$activity[$role]??[];
            $review=vp3_review_reflect_v1($row+['checked_epoch'=>0],['found'=>0],time());
            if(($row['workload']['waiting']??0)!==$rounds||($counts[$role]??0)!==min(5,$rounds)
                ||$review['reason']!=='check_queue'||$review['interval']!==($rounds>=5?30:60)){
                throw new RuntimeException("Chat $mode failed to schedule $role with $rounds open tasks");
            }
        }
        cycle_mysql_check(count($counts)===28,"Chat $mode gives OB1 scoped work from all 28 queues, with independent review deadlines");
        $workers=[];$claims=0;$polls=0;$active=0;
        try{
            // Four workers compete for each run. An active Chat also has a
            // fifth reader polling independently. Closed mode has no reader.
            for($i=0;$i<($mode==='open'?5:4);$i++){
                $cmd=[PHP_BINARY,'-d','display_errors=stderr',__FILE__,'worker',$database,(string)$i];
                $proc=proc_open($cmd,[['pipe','r'],['pipe','w'],['pipe','w']],$pipes);
                if(!is_resource($proc))throw new RuntimeException('Launch failed');
                $workers[]=[$proc,$pipes];
                stream_set_timeout($pipes[1],120);
                stream_set_blocking($pipes[2],false);
                if(trim((string)fgets($pipes[1]))!=='ready')throw new RuntimeException('Worker setup: '.stream_get_contents($pipes[2]));
            }
            foreach($workers as [, $pipes]){
                fwrite($pipes[0],json_encode($batch,JSON_THROW_ON_ERROR)."\n");
                fclose($pipes[0]);
            }
            foreach($workers as $i=>[$proc,$pipes]){
                $line=fgets($pipes[1]);
                if(!$line)throw new RuntimeException('Worker failed or timed out: '.stream_get_contents($pipes[2]));
                $count=json_decode($line,true,8,JSON_THROW_ON_ERROR);
                if($i===4)$polls=$count;
                else{$claims+=$count;if($count>0)$active++;}
                fclose($pipes[1]);
                stream_set_blocking($pipes[2],true);
                $errors=stream_get_contents($pipes[2]);fclose($pipes[2]);
                $exit=proc_close($proc);unset($workers[$i]);
                if($errors!==''||$exit!==0)throw new RuntimeException("Child $exit: ".$errors);
            }
        }finally{
            foreach($workers as [$proc,$pipes]){
                proc_terminate($proc);foreach($pipes as $pipe)if(is_resource($pipe))fclose($pipe);proc_close($proc);
            }
        }
        $count=count($batch);
        cycle_mysql_check($claims===$count&&$active>=2&&($mode==='open'?$polls>0:$polls===0),
            "Chat $mode: $count claims, $active competing workers, $polls live timeline reads");
        $q=$pdo->query('SELECT COUNT(*),COUNT(DISTINCT run_id) FROM agent_workflow_receipts WHERE run_id IN ('.implode(',',array_keys($batch)).')');
        cycle_mysql_check(array_map('intval',$q->fetch(PDO::FETCH_NUM))===[$count,$count],"Chat $mode: exactly one durable receipt per run");
        $after=vp3_specialist_task_activity_v1($pdo,1,77,[],$binding);
        foreach(array_slice($roles,1) as $role){
            if(!isset($after[$role])||array_sum($after[$role]['workload'])||!$after[$role]['last_work_epoch'])
                throw new RuntimeException("Chat $mode left stale or missing work for $role");
        }
        cycle_mysql_check(vp3_specialist_open_assignments_v1($pdo,1,77,$binding)===[],
            "Chat $mode retires all assignments after completion without leaving a stale busy state");
        stress_timeline_v1($pdo,$batch,true);
        cycle_mysql_check(true,"Chat $mode: all 29 roles verified after refresh or reopen");
    }
}

if(realpath((string)($_SERVER['SCRIPT_FILENAME']??''))!==__FILE__)return;
if(PHP_SAPI!=='cli'||($argv[1]??'')!=='worker'||!preg_match('/^vp3_specialist_cycle_[a-f0-9]{12}$/D',$argv[2]??''))exit(2);
$dsn=rtrim((string)preg_replace('/;dbname=[^;]+/','',(string)getenv('VP3_TEST_MYSQL_DSN')),';').';dbname='.$argv[2];
$pdo=new PDO($dsn,getenv('VP3_TEST_MYSQL_USER')?:'root',getenv('VP3_TEST_MYSQL_PASSWORD')?:getenv('VP3_TEST_MYSQL_PASS')?:'',
    [PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC,PDO::ATTR_EMULATE_PREPARES=>false]);
$pdo->exec("SET time_zone='+00:00'");
if(!function_exists('db')){
    function db():PDO{return $GLOBALS['pdo'];}
    function table_exists(string $name):bool{return schema_metadata_table_exists(db(),$name);}
    function column_exists(string $table,string $name):bool{return schema_metadata_column_exists(db(),$table,$name);}
    function agent_brain_schema_ready():bool{return table_exists('agent_memory_items');}
    function agent_brain_normalize(string $value):string{return strtolower(trim($value));}
    function url(string $path):string{return $path;}
}
$root=dirname(__DIR__,2).'/includes/';
foreach(['schema-metadata','agent-memory-scope-v410','agent-brain-v122','agent-top-of-mind-v1','agent-specialist-work-cycle-v1',
    'agent-initiative-runtime-v1','agent-initiative-response-v1','agent-worker-cloud-v1910'] as $file)require_once $root.$file.'.php';
echo "ready\n";fflush(STDOUT);
$batch=json_decode((string)fgets(STDIN),true,8,JSON_THROW_ON_ERROR);
$worker=(int)$argv[3];$count=0;$user=['id'=>1,'is_active'=>1];
if($worker===4){
    $end=microtime(true)+60;
    $pending=$pdo->prepare("SELECT COUNT(*) FROM agent_workflow_runs WHERE id BETWEEN ? AND ? AND status<>'completed'");
    do{
        $pending->execute([array_key_first($batch),array_key_last($batch)]);
        if(!(int)$pending->fetchColumn())break;
        stress_timeline_v1($pdo,array_slice($batch,($count*8)%count($batch),8,true),false);
        ++$count;usleep(15000);
    }while(microtime(true)<$end);
}else{
    $ids=array_keys($batch);$offset=intdiv(count($ids)*$worker,4);
    foreach([...array_slice($ids,$offset),...array_slice($ids,0,$offset)] as $id){
        $claim=agent_job_claim_run_v1900($pdo,$user,$id,'cloud','stress-'.$worker);
        if(!$claim)continue;
        ++$count;
        usleep($batch[$id]==='ob1'?80000:15000);
        if(agent_job_claim_run_v1900($pdo,$user,$id,'cloud','backup'))throw new RuntimeException('Overlapping claim');
        $result=$batch[$id]==='ob1'?['effect_state'=>'idle','jobs'=>0]
            :['effect_state'=>'private_draft_ready','initiative_delivery'=>'private','initiative_message_id'=>0];
        $first=agent_worker_cloud_result_v1910($pdo,$user,$claim,true,'Controlled result',$result);
        $again=agent_worker_cloud_result_v1910($pdo,$user,$claim,true,'Controlled result',$result);
        if(!$again['duplicate']||$again['receipt_id']!==$first['receipt_id'])throw new RuntimeException('Duplicate receipt');
    }
}
echo $count."\n";
