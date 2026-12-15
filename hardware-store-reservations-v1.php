<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli'){http_response_code(404);exit;}
require __DIR__.'/includes/bootstrap.php';
require_once __DIR__.'/includes/hardware-store-v1.php';
try{
    $results=vp3_store_reservations_v1(db());
    echo json_encode(['checked'=>count($results),'outcomes'=>array_count_values($results)],JSON_THROW_ON_ERROR).PHP_EOL;
}catch(Throwable){fwrite(STDERR,"Store reservation check unavailable. Check database and payment configuration.\n");exit(1);}
