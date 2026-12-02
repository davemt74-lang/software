<?php
declare(strict_types=1);
$source=getenv('VP3_PR_HTTP_SOURCE');if(!$source)throw new RuntimeException('Missing isolated source.');
require $source.'/tests/fixtures/agent-development-github-v1.php';
require_once $source.'/includes/agent-github-webhooks-v1.php';
require_once $source.'/includes/agent-github-watches-v1.php';
$pdo=pr_fixture_connect();
if(!$pdo->query("SELECT 1 FROM sqlite_master WHERE type='table' AND name='users'")->fetchColumn()){
    pr_fixture_seed($pdo);$state=pr_fixture_github_grant($pdo,['id'=>1]);
    $state=vp3_github_policy_save_v1($pdo,['id'=>1],['revision'=>$state['revision'],'repositories'=>[1357596172],
        'updates'=>true,'agent_read'=>false,'code_read'=>false],'vp3_dev_pr_http_v1');
    vp3_github_webhooks_install_v1($pdo);vp3_github_watches_install_v1($pdo);
    vp3_github_webhook_save_v1($pdo,['id'=>1],str_repeat('fixture-secret-',4),hash('sha256',''),vp3_github_app_state_v1()['revision']);
    vp3_github_watch_create_v1($pdo,['id'=>1],1357596172,1008,'vp3_dev_pr_http_v1',time(),$state['revision']);
}
