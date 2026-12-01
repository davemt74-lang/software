<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli'){http_response_code(404);exit;}
require __DIR__.'/includes/bootstrap.php';
require_once __DIR__.'/includes/phone-test-mode-native-v1.php';
require_once __DIR__.'/includes/agent-image-generation-v1.php';
require_once __DIR__.'/includes/phone-test-mode-notifications-v1.php';
$loop=in_array('--loop',$argv,true);$until=time()+600;
$dir=agent_runtime_v125_dir('workers');$lock=fopen($dir.'/phone-test-mode-v1.lock','c');
if(!$lock||!flock($lock,LOCK_EX|LOCK_NB)){fwrite(STDERR,"TEST MODE runner is already active.\n");exit(0);}
try{
    do{
        $pdo=db();if(!$pdo||!vp3_phone_test_ready_v1($pdo))throw new RuntimeException('Run Database Upgrade first.');
        $health=json_encode(['source'=>'phone_test_cli','observed_epoch'=>time()],JSON_THROW_ON_ERROR);
        file_put_contents($dir.'/phone-test-mode-health-v1.json',$health,LOCK_EX);chmod($dir.'/phone-test-mode-health-v1.json',0600);
        $result=vp3_phone_test_tick_v1($pdo);
        // Claim only an image explicitly belonging to an armed TEST MODE run.
        // Normal scheduled calls, production outreach and unrelated jobs never run here.
        $q=$pdo->query("SELECT * FROM vp3_phone_test_runs_v1 WHERE state='running'");
        foreach($q->fetchAll(PDO::FETCH_ASSOC) as $test){
            if(!vp3_phone_test_image_can_claim_v1($test,time()))continue;
            $r=json_decode($test['result_json'],true);if(($r['image']??null)!=='queued'||!is_string($r['generation_id']??null))continue;
            try{
                $live=vp3_phone_test_current_v1($pdo,$test,time());$image=vp3_image_row_v1($pdo,$live['user'],$r['generation_id']);
                $run=vp3_image_run_v1($pdo,$live['user'],$image);
                if(!in_array($run['status'],['approved','queued'],true))continue;
                $claim=agent_job_claim_run_v1900($pdo,$live['user'],(int)$run['id'],'cloud',agent_worker_cloud_worker_id_v1910((int)$live['user']['id']),180);
                if($claim)vp3_image_execute_v1($pdo,$live['user'],$claim);
            }catch(Throwable){/* Native image run and TEST MODE retain their own failure receipts. */}
        }
        vp3_phone_test_tick_v1($pdo);
        vp3_phone_test_notifications_tick_v1($pdo,time());
        echo json_encode(['mode'=>'TEST MODE','checked'=>$result['checked'],'at'=>gmdate(DATE_ATOM)],JSON_THROW_ON_ERROR).PHP_EOL;
        if($loop&&time()<$until)sleep(1);
    }while($loop&&time()<$until);
}catch(Throwable $error){fwrite(STDERR,"TEST MODE worker unavailable. Check Database Upgrade, carrier and model configuration.\n");exit(1);}
finally{flock($lock,LOCK_UN);fclose($lock);}
