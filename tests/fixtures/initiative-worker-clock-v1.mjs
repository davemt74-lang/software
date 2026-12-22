import assert from 'node:assert/strict';
import {join} from 'node:path';
import {readFileSync,writeFileSync,appendFileSync} from 'node:fs';

// The scenario suites advance a Playwright clock between individual model
// steps. Drive the queued job in a separate PHP CLI, then expose its real
// receipt to those step assertions. The live-context and session suites
// separately exercise the unmodified HTTP 202 and scheduled drain.
export function attachWorkerClock(dir){
  const file=join(dir,'includes/agent-initiative-wake-v1.php');
  let wake=readFileSync(file,'utf8');
  const complete="$state=vp3_initiative_tick_reason_v1($result['reason']??null);";
  assert.ok(wake.includes(complete));
  wake=wake.replace(complete,complete+" $GLOBALS['clockReceipt']=$result;");
  writeFileSync(file,wake);
  appendFileSync(join(dir,'includes/bootstrap.php'),`
if(!defined('STONEFELLOW_ROOT'))define('STONEFELLOW_ROOT',dirname(__DIR__));
if(!function_exists('agent_runtime_v125_root')){
    function agent_runtime_v125_root():string{return STONEFELLOW_ROOT.'/private/runtime-v125';}
}
require_once __DIR__.'/request-performance.php';
`);
  writeFileSync(join(dir,'clock.php'),`<?php
if(PHP_SAPI!=='cli')exit(1);
require __DIR__.'/includes/bootstrap.php';
if(session_status()===PHP_SESSION_ACTIVE)session_write_close();
require_once __DIR__.'/includes/agent-initiative-wake-v1.php';
$state=vp3_initiative_wake_consume_v1(db(),$argv[1]);
if(!isset($GLOBALS['clockReceipt']))throw new RuntimeException('Worker did not complete: '.$state);
echo json_encode($GLOBALS['clockReceipt'],JSON_THROW_ON_ERROR);
`);
  const api=join(dir,'api/cognitive-presentation-v510.php');
  const call="$result=vp3_initiative_wake_request_v1($pdo,$user,$agentId,$conversationId,$revision,$privateOnly,($input['pickup']??false)===true);";
  const source=readFileSync(api,'utf8');assert.ok(source.includes(call));
  writeFileSync(api,source.replace(call,`if(session_status()===PHP_SESSION_ACTIVE)throw new RuntimeException('Web session still locked');
        $clockPath=vp3_initiative_wake_path_v1((int)$user['id'],$agentId,$conversationId);
        // The browser clock advances by 16 seconds while PHP time stands still.
        if(is_file($clockPath.'.status')){
            $previous=vp3_initiative_wake_read_v1($clockPath.'.status');
            $previous['finished']-=16;
            vp3_initiative_wake_write_v1($clockPath.'.status',$previous);
        }
        ${call}
        if($result['reason']==='queued'){
            if(($result['dispatch']??'scheduled_worker')!=='scheduled_worker')throw new RuntimeException('Expected the scheduled fallback');
            $child=proc_open([PHP_BINARY,'-d','disable_functions='.ini_get('disable_functions'),STONEFELLOW_ROOT.'/clock.php',basename($clockPath)],
                [['file','/dev/null','r'],['pipe','w'],['file','php://stderr','a']],$pipes);
            $raw=stream_get_contents($pipes[1]);fclose($pipes[1]);
            if(proc_close($child)!==0)throw new RuntimeException('Worker failed');
            $result=json_decode($raw,true,512,JSON_THROW_ON_ERROR);
        }`));
}
