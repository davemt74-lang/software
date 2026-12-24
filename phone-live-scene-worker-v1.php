<?php
declare(strict_types=1);

// The web request only passes the camera session selector. The private image,
// owner and Chat destination must all be resolved again from the claimed job.
if(PHP_SAPI!=='cli'){http_response_code(404);exit;}
if($argc!==2||!preg_match('/^[a-f0-9]{32}$/D',$argv[1]))exit(2);
require __DIR__.'/includes/bootstrap.php';
require_once __DIR__.'/includes/phone-video-scenes-v1.php';
try {
    vp3_scene_live_work_v1(db(),$argv[1]);
} catch(Throwable $e){
    error_log('Agent Eyes live analysis deferred ('.get_class($e).').');
    exit(1);
}
