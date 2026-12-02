<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli'){http_response_code(404);exit;}
$option=$argv[1]??'--once';
if(count($argv)>2||!in_array($option,['--once','--preview'],true)){
    fwrite(STDERR,"Usage: php github-watch-worker.php [--once|--preview]\n");exit(2);
}
require __DIR__.'/includes/bootstrap.php';
require_once __DIR__.'/includes/agent-github-watches-v1.php';
try{
    $result=$option==='--preview'?vp3_github_watch_preview_v1(db()):vp3_github_watch_tick_v1(db());
    if($option!=='--preview'){
        require_once __DIR__.'/includes/chat-github-watches-v1.php';
        if(vp3_chat_github_watches_ready_v1(db()))$result['chat_cards']=vp3_chat_github_watch_drain_v1(db(),time());
        require_once __DIR__.'/includes/agent-github-webhooks-v1.php';
        if(vp3_github_webhooks_ready_v1(db()))$result['webhooks_pruned']=vp3_github_webhook_prune_v1(db(),time());
    }
    echo json_encode($result,JSON_THROW_ON_ERROR).PHP_EOL;exit(($result['errors']??0)>0?1:0);
}catch(Throwable){fwrite(STDERR,"GitHub watch worker unavailable. Check Database Upgrade and server configuration.\n");exit(1);}
