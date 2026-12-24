<?php
declare(strict_types=1);

// Exercise the production interval store from four competing CLI processes.
// Advance only the arguments to the interval gate, never application data.
if(PHP_SAPI!=='cli')exit(64);
require_once dirname(__DIR__).'/includes/agent-worker-interval-v1.php';
if(($argv[1]??'')==='runner'){
    while(($request=fgets(STDIN))!==false){
        [$t,$via]=json_decode($request,true,4,JSON_THROW_ON_ERROR);
        $decision=vp3_worker_interval_tick_v1($argv[2],$t,$via,true);
        echo json_encode($decision,JSON_THROW_ON_ERROR)."\n";
        fflush(STDOUT);
    }
    exit;
}
$dir=sys_get_temp_dir().'/vp3-cadence-'.bin2hex(random_bytes(10));
$clients=[];
try{
    mkdir($dir,0700);
    for($i=0;$i<4;$i++){
        $process=proc_open([PHP_BINARY,__FILE__,'runner',$dir],
            [0=>['pipe','r'],1=>['pipe','w'],2=>STDERR],$pipes);
        if(!is_resource($process))throw new RuntimeException('Runner launch failed.');
        $clients[]=[$process,$pipes[0],$pipes[1]];
    }
    foreach([false,true] as $timer){
        foreach([1=>30,5=>6,15=>2] as $minutes=>$expected){
            // Independent installation. Do not import the previous run's
            // scheduled call dispatch time into a new simulated timeline.
            if(is_file($dir.'/worker-interval-v1.json'))unlink($dir.'/worker-interval-v1.json');
            $old=vp3_worker_interval_read_v1($dir);
            $config=vp3_worker_interval_save_v1($dir,(string)$minutes,$old['revision']??'',$timer);
            $starts=$dispatch=$skips=0;
            for($minute=0;$minute<30;$minute++){
                $at=1800000000+60*$minute;
                foreach($clients as $i=>[, $in]){
                    $via=$timer&&($i+$minute)%2?'timer':'cron';
                    fwrite($in,json_encode([$at,$via])."\n");fflush($in);
                }
                $due=$calls=0;
                foreach($clients as [,, $out]){
                    $result=json_decode((string)fgets($out),true,8,JSON_THROW_ON_ERROR);
                    if($result['revision']!==$config['revision'])throw new RuntimeException('Stale configuration');
                    if($result['due'])$due++;
                    else $skips++;
                    if($result['dispatch'])$calls++;
                }
                if($due!==(int)($minute%$minutes===0)||$calls!==$due)throw new RuntimeException('Skipped or duplicate slot');
                $starts+=$due;$dispatch+=$calls;
            }
            if($starts!==$expected||$dispatch!==$expected||$skips!==120-$expected)throw new RuntimeException('Unexpected cadence');
            printf("PASS simulated slots, timer %s, %d min, %d due, %d skipped, %d dispatch\n",$timer?'on':'off',$minutes,$starts,$skips,$dispatch);
        }
    }
}finally{
    foreach($clients as [$process,$in,$out]){
        fclose($in);fclose($out);proc_close($process);
    }
    foreach(glob($dir.'/*')?:[] as $path)unlink($path);
    rmdir($dir);
}
