<?php
declare(strict_types=1);
if(session_status()!==PHP_SESSION_ACTIVE)session_start();
$source=getenv('VP3_PR_HTTP_SOURCE');if(!$source)throw new RuntimeException('Missing isolated source');
require_once $source.'/tests/fixtures/agent-development-github-v1.php';
$pdo=pr_fixture_connect();$GLOBALS['pr_fixture_reads']=[];
if(!$pdo->query("SELECT 1 FROM sqlite_master WHERE type='table' AND name='users'")->fetchColumn()){
    pr_fixture_seed($pdo);pr_fixture_github_grant($pdo,['id'=>1]);pr_fixture_github_grant($pdo,['id'=>3]);
    vp3_dev_pr_save_v1($pdo,['id'=>1],['action'=>'save','revision'=>'','repository'=>'davemt74-lang/software','watched'=>[1008,1011]],'vp3_dev_pr_http_v1');
}

function require_permission(string $permission):void{if(!current_user()||!has_permission($permission,current_user())){http_response_code(403);exit('Sign in');}}
function vp3_github_post_http_v1(string $url,array $body):array{
    if($url!=='https://github.com/login/oauth/access_token'||!isset($body['code_verifier'])||strlen($body['code_verifier'])!==64)throw new RuntimeException('Unexpected OAuth exchange');
    $q=db()->prepare("INSERT INTO settings(setting_key,setting_value) VALUES('fixture_github_exchange_count','1') ON CONFLICT(setting_key) DO UPDATE SET setting_value=CAST(setting_value AS INTEGER)+1");$q->execute();
    return ['status'=>200,'body'=>['access_token'=>'ghu_'.str_repeat('R',36),'refresh_token'=>'ghr_'.str_repeat('S',36),'token_type'=>'bearer','expires_in'=>28800,'refresh_token_expires_in'=>15897600]];
}
