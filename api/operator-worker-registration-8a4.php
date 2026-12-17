<?php
declare(strict_types=1);
if(is_file(dirname(__DIR__).'/includes/cloud-process-debug-v1.php')){require_once dirname(__DIR__).'/includes/cloud-process-debug-v1.php';Vp3CloudProcessV1::begin();}
require_once __DIR__.'/../includes/agent-operator-worker-http-8a4.php';
VP3OperatorWorkerHTTP8A4::serve(false);
