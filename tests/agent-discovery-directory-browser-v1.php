<?php
declare(strict_types=1);

// Playwright clients share one isolated database. No network or live account.
if(PHP_SAPI!=='cli')exit;
ob_start();
require __DIR__.'/agent-education-order-v1.php';
ob_end_clean();
echo json_encode($full['directory']['items'],JSON_THROW_ON_ERROR)."\n";
while(($raw=fgets(STDIN))!==false){
    $params=json_decode($raw,true,10,JSON_THROW_ON_ERROR);
    try{
        if(($params['owner']??null)!==1||($params['csrf_token']??null)!=='fixture')throw new RuntimeException('Session changed.',403);
        $s=vp3_discovery_controls_v1($pdo,$owner,$params['agent'],$params['cid'],$params);
        $response=['ok'=>true,'state'=>$s];
    }catch(Throwable $e){$response=['ok'=>false,'status'=>$e->getCode(),'error'=>$e->getMessage()];}
    echo json_encode($response,JSON_THROW_ON_ERROR)."\n";
}
