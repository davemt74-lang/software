<?php
declare(strict_types=1);
$source=getenv('VP3_CANVAS_GITHUB_SOURCE');$runtime=getenv('VP3_CANVAS_GITHUB_ROOT');if(!$source||!$runtime)throw new RuntimeException('Missing isolated Canvas GitHub setup');
if(!defined('STONEFELLOW_ROOT'))define('STONEFELLOW_ROOT',$runtime);if(!is_dir($runtime))mkdir($runtime,0700,true);
require_once $source.'/includes/ai-settings.php';
require $source.'/tests/fixtures/coding-canvas-images-v1.php';
require_once $source.'/includes/coding-canvas-github-v1.php';
function agent_brain_schema_ready():bool{return false;}
function vp3_dev_pr_http_v1(string $path,string $token,int $timeout):array{
    if($path==='/repos/davemt74-lang/software')$body=['id'=>1357596172];
    elseif(str_contains($path,'/branches/'))$body=['name'=>'main','commit'=>['sha'=>str_repeat('e',40)]];
    elseif(str_contains($path,'/contents/')){$text='<script>window.untrustedRepositoryExecuted=true;</script>'; $body=['type'=>'file','encoding'=>'base64','size'=>strlen($text),'content'=>base64_encode($text)];}
    else throw new RuntimeException('Unexpected fixture GitHub GET '.$path);
    return ['status'=>200,'body'=>$body];
}
$app=['client_id'=>'Iv1.fixture123456789','client_secret'=>str_repeat('A',40),'slug'=>'fixture-github'];$GLOBALS['imageSettings']['connections_github_app_v1']=ai_encrypt_secret(json_encode($app,JSON_THROW_ON_ERROR));
if(!table_exists('agent_connections_v1')){
    $pdo->exec("CREATE TABLE agent_connections_v1(id INTEGER PRIMARY KEY AUTOINCREMENT,owner_user_id INT NOT NULL,provider VARCHAR(32) NOT NULL,external_account_id VARCHAR(100),account_email VARCHAR(255),status VARCHAR(30),read_enabled INT,send_enabled INT,followups_enabled INT,authorization_key VARCHAR(64),client_fingerprint VARCHAR(64),access_token_enc TEXT,refresh_token_enc TEXT,access_expires_at BIGINT,UNIQUE(owner_user_id,provider))");
    $grant=str_repeat('b',64);$pdo->prepare("INSERT INTO agent_connections_v1(owner_user_id,provider,external_account_id,account_email,status,read_enabled,send_enabled,followups_enabled,authorization_key,client_fingerprint,access_token_enc,refresh_token_enc,access_expires_at) VALUES(1,'github','1234','fixture-owner','connected',1,0,0,?,?,?,?,?)")->execute([$grant,vp3_github_fingerprint_v1($app),ai_encrypt_secret('ghu_'.str_repeat('C',36)),'',time()+3600]);
    vp3_github_save_setting_v1($pdo,vp3_github_policy_key_v1(1),['connection_id'=>(int)$pdo->lastInsertId(),'grant'=>hash('sha256',$grant),'revision'=>str_repeat('d',32),'repositories'=>[['id'=>1357596172,'full_name'=>'davemt74-lang/software','default_branch'=>'main','installation_id'=>5]],'updates'=>false,'agent_read'=>false,'code_read'=>true]);
}
if(PHP_SAPI==='cli')echo json_encode(canvas_images_fixture_app(false),JSON_THROW_ON_ERROR);
