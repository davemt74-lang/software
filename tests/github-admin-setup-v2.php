<?php
declare(strict_types=1);
require __DIR__.'/fixtures/agent-development-github-v1.php';
require_once dirname(__DIR__).'/includes/agent-connection-github-v1.php';
$pdo=pr_fixture_connect();pr_fixture_seed($pdo);$actor=['id'=>1];$checks=0;
function setup_check(bool $value,string $message):void{global $checks;if(!$value)throw new RuntimeException($message);$checks++;}
function setup_reject(callable $run,int $status,string $message):void{try{$run();}catch(Vp3DevelopmentGitHubErrorV1 $e){setup_check($e->getCode()===$status,$message);return;}throw new RuntimeException($message.' was accepted.');}
$empty=hash('sha256','');$GLOBALS['pr_fixture_base_url']='';
setup_check(vp3_github_public_origin_v2('HTTPS://VP3.EXAMPLE.TEST:443/')==='https://vp3.example.test','Default HTTPS port and host casing normalize to the browser origin');
setup_check(vp3_github_public_origin_v2('https://vp3.example.test:8443')==='https://vp3.example.test:8443','Explicit non-default HTTPS port is preserved');
setup_reject(fn()=>vp3_github_callback_v1(),503,'Missing origin has an actionable setup error');
foreach(['http://example.test','https://user:pass@example.test','https://example.test/path','https://example.test?x=y','https://example.test/#hash','https://example.test\\evil','https://example.test/\ninvalid'] as $bad)
    setup_reject(fn()=>vp3_github_public_origin_save_v2($pdo,$actor,$bad,$empty),422,'Invalid origin refused');
setup_reject(fn()=>vp3_github_public_origin_save_v2($pdo,['id'=>3],'https://example.test',$empty),403,'Members cannot change platform callbacks');
$_SERVER['HTTP_X_TEST_PARTICIPANT']='1';setup_reject(fn()=>vp3_github_public_origin_save_v2($pdo,$actor,'https://example.test',$empty),403,'Participant cannot change callbacks');unset($_SERVER['HTTP_X_TEST_PARTICIPANT']);
vp3_github_public_origin_save_v2($pdo,$actor,' https://vp3.example.test/ ',$empty);
setup_check(vp3_github_callback_v1()==='https://vp3.example.test/connection-github-callback.php','Explicit administrator address enables callbacks');
setup_reject(fn()=>vp3_github_public_origin_save_v2($pdo,$actor,'https://other.example.test',$empty),409,'Stale page cannot replace another saved address');
$GLOBALS['pr_fixture_base_path']='/vp3';
setup_check(vp3_github_callback_v1()==='https://vp3.example.test/vp3/connection-github-callback.php','Configured subfolder is retained exactly once');
$manifest=vp3_github_manifest_v1(str_repeat('a',64));
setup_check($manifest['redirect_url']==='https://vp3.example.test/vp3/admin/github-app.php','Manifest registration retains configured subfolder');
setup_check($manifest['hook_attributes']['url']==='https://vp3.example.test/vp3/api/github-webhook-v1.php'&&$manifest['hook_attributes']['active'],'Webhook callback retains the configured subfolder');
setup_check(count(array_filter($manifest['default_permissions'],fn($value)=>$value!=='read'))===0,'Popup change grants no repository write permissions');
unset($GLOBALS['pr_fixture_base_path']);
$startOrigin=vp3_github_public_origin_v2();
vp3_github_app_save_v1($pdo,$actor,['client_id'=>'Iv1.fixture123456789','client_secret'=>str_repeat('c',40),'slug'=>'vp3-fixture'],$empty);
$start=vp3_github_begin_v1($pdo,$actor);
vp3_github_public_origin_save_v2($pdo,$actor,'https://other.example.test',hash('sha256',$startOrigin));
setup_reject(fn()=>vp3_github_complete_v1($pdo,$actor,$start['pending'],['state'=>$start['pending']['state'],'code'=>'fixture_callback_123']),409,'Changed public address fences an earlier authorization before token exchange');
$GLOBALS['pr_fixture_base_url']='https://configured.example.test';
vp3_github_public_origin_save_v2($pdo,$actor,'',hash('sha256','https://other.example.test'));
setup_check(vp3_github_callback_v1()==='https://configured.example.test/connection-github-callback.php','Clearing override restores canonical configured site address');
echo 'GITHUB_ADMIN_SETUP_V2=PASS ('.$checks.' cases; '.$pdo->getAttribute(PDO::ATTR_DRIVER_NAME).")\n";
