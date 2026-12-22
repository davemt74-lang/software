<?php
declare(strict_types=1);

/** Keep the foundation's unrelated routing transport shim; load this exact production SQL-only helper. */
if(!function_exists('vp3_agent_runtime_preference_readonly_v420')){
    $source=file_get_contents(dirname(__DIR__,2).'/includes/agent-runtime-routing-v420.php');
    $begin=strpos($source,'function vp3_agent_runtime_preference_readonly_v420(');
    $end=strpos($source,"\nfunction vp3_agent_runtime_cloud_state_v420(",$begin);
    if($begin===false||$end===false)throw new RuntimeException('Canonical readonly compute helper missing.');
    eval(str_replace('__DIR__',var_export(dirname(__DIR__,2).'/includes',true),substr($source,$begin,$end-$begin)));
}
