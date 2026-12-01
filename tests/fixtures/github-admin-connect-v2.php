<?php
declare(strict_types=1);
if(session_status()!==PHP_SESSION_ACTIVE)session_start();
$source=getenv('VP3_PR_HTTP_SOURCE');if(!$source)throw new RuntimeException('Missing isolated source.');
require_once $source.'/tests/fixtures/agent-development-github-v1.php';
$GLOBALS['pr_fixture_base_url']='';
$pdo=pr_fixture_connect();
if(!$pdo->query("SELECT 1 FROM sqlite_master WHERE type='table' AND name='users'")->fetchColumn())pr_fixture_seed($pdo);
require_once $source.'/includes/subscription-access.php';
require_once $source.'/includes/phone-workspace-ui-v1.php';
function require_permission(string $permission):void{
    if(!current_user()||!has_permission($permission,current_user())){http_response_code(403);exit('Sign in');}
}
function vp3_github_post_http_v1(string $url,array $body):array{
    $key='fixture_github_exchange_count';
    if(preg_match('~/app-manifests/[A-Za-z0-9_-]+/conversions$~',$url)){
        return ['status'=>201,'body'=>['client_id'=>'Iv1.fixture123456789','client_secret'=>str_repeat('s',40),'slug'=>'vp3-fixture','name'=>'VP3 Test App','webhook_secret'=>str_repeat('w',40)]];
    }
    if($url!=='https://github.com/login/oauth/access_token'||!isset($body['code_verifier'])||strlen($body['code_verifier'])!==64)throw new RuntimeException('Unexpected OAuth exchange.');
    db()->prepare('INSERT INTO settings(setting_key,setting_value) VALUES(?,?) ON CONFLICT(setting_key) DO UPDATE SET setting_value=CAST(setting_value AS INTEGER)+1')->execute([$key,'1']);
    return ['status'=>200,'body'=>['access_token'=>'ghu_'.str_repeat('R',36),'refresh_token'=>'ghr_'.str_repeat('S',36),'token_type'=>'bearer','expires_in'=>28800,'refresh_token_expires_in'=>15897600]];
}
