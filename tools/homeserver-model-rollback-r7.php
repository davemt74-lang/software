<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli'){http_response_code(404);exit;}
require_once dirname(__DIR__).'/includes/homeserver-model-rollback-r7.php';
if($argc!==2||!in_array($argv[1],['install','check'],true)){
    fwrite(STDERR,"Usage: php tools/homeserver-model-rollback-r7.php install|check\n");
    exit(2);
}
try{
    $config=require dirname(__DIR__).'/config.php';
    $db=$config['db'];
    $pdo=new PDO($db['dsn'],$db['user'],$db['pass'],[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
    if($argv[1]==='install'){
        $count=HomeServerModelRollbackR7::install($pdo);
        echo "Protected $count pending model requests.\n";
    }
    if(HomeServerModelRollbackR7::ready($pdo)){
        echo "Model queue guard verified. Keep this database guard in place during rollback.\n";
        exit(0);
    }
}catch(Throwable){}
fwrite(STDERR,"Dual rollback blocked. Check the queue guard, database privileges and outstanding receipts. Keep Cloud current.\n");
exit(1);
