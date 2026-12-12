<?php
declare(strict_types=1);
if(!defined('STONEFELLOW_ROOT'))define('STONEFELLOW_ROOT',sys_get_temp_dir().'/vp3-canvas-github-'.bin2hex(random_bytes(5)));
mkdir(STONEFELLOW_ROOT,0700,true);
if($mysqlDsn=getenv('VP3_TEST_MYSQL_DSN')){
    $server=new PDO($mysqlDsn,getenv('VP3_TEST_MYSQL_USER')?:'root',getenv('VP3_TEST_MYSQL_PASS')?:'',[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);$database='vp3_canvas_github_'.bin2hex(random_bytes(5));
    $server->exec('CREATE DATABASE '.$database.' CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');register_shutdown_function(static fn()=>$server->exec('DROP DATABASE IF EXISTS '.$database));
    putenv('VP3_IMAGE_TEST_DSN='.preg_replace('/;dbname=[^;]*/','',$mysqlDsn).';dbname='.$database);putenv('VP3_IMAGE_TEST_USER='.(getenv('VP3_TEST_MYSQL_USER')?:'root'));putenv('VP3_IMAGE_TEST_PASSWORD='.(getenv('VP3_TEST_MYSQL_PASS')?:''));
    putenv('VP3_CLOUD_SCHEDULE_DSN');
}
require_once dirname(__DIR__).'/includes/ai-settings.php';
require __DIR__.'/fixtures/coding-canvas-images-v1.php';require_once dirname(__DIR__).'/includes/coding-canvas-github-v1.php';
function user_has_role(string $role,?array $user=null,bool $fresh=false):bool{return $role==='admin'&&(int)($user['id']??1)===1;}
$checks=0;
function cg_check(bool $ok,string $why):void{if(!$ok)throw new RuntimeException($why);$GLOBALS['checks']++;}
function cg_reject(callable $work,int $status,string $why):void{try{$work();}catch(Throwable $e){cg_check((int)$e->getCode()===$status,$why.' ('.$e->getMessage().')');return;}throw new RuntimeException($why.' was accepted');}
$owner=['id'=>1,'is_active'=>1];$foreign=['id'=>2,'is_active'=>1];$pdo=db();$mysql=$pdo->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql';$primary=$mysql?'BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY':'INTEGER PRIMARY KEY AUTOINCREMENT';
$pdo->exec("CREATE TABLE agent_connections_v1(id $primary,owner_user_id INT UNSIGNED NOT NULL,provider VARCHAR(32) NOT NULL,external_account_id VARCHAR(100),account_email VARCHAR(255),status VARCHAR(30),read_enabled INT,send_enabled INT,followups_enabled INT,authorization_key VARCHAR(64),client_fingerprint VARCHAR(64),access_token_enc TEXT,refresh_token_enc TEXT,access_expires_at BIGINT,created_at DATETIME DEFAULT CURRENT_TIMESTAMP,updated_at DATETIME DEFAULT CURRENT_TIMESTAMP,UNIQUE(owner_user_id,provider))");
$app=['client_id'=>'Iv1.fixture123456789','client_secret'=>str_repeat('A',40),'slug'=>'fixture-github'];$GLOBALS['imageSettings']['connections_github_app_v1']=ai_encrypt_secret(json_encode($app,JSON_THROW_ON_ERROR));$grant=str_repeat('b',64);
$pdo->prepare("INSERT INTO agent_connections_v1(owner_user_id,provider,external_account_id,account_email,status,read_enabled,send_enabled,followups_enabled,authorization_key,client_fingerprint,access_token_enc,refresh_token_enc,access_expires_at) VALUES(1,'github','1234','fixture-owner','connected',1,0,0,?,?,?,?,?)")->execute([$grant,vp3_github_fingerprint_v1($app),ai_encrypt_secret('ghu_'.str_repeat('C',36)),'',time()+3600]);
$policy=['connection_id'=>(int)$pdo->lastInsertId(),'grant'=>hash('sha256',$grant),'revision'=>str_repeat('d',32),'repositories'=>[['id'=>1357596172,'full_name'=>'davemt74-lang/software','default_branch'=>'main','installation_id'=>5]],'updates'=>false,'agent_read'=>false,'code_read'=>true];
vp3_github_save_setting_v1($pdo,vp3_github_policy_key_v1(1),$policy);
$view=canvas_images_fixture_app(false);$id=$view['canvas']['id'];$revision=$view['revision']['id'];$hash=$view['revision']['source_hash'];$scope=[$pdo,$owner,7,$id,$revision,$hash];$calls=[];
$http=static function($path)use(&$calls):array{$calls[]=$path;if($path==='/repos/davemt74-lang/software')$body=['id'=>1357596172];elseif(str_contains($path,'/branches/'))$body=['name'=>'main','commit'=>['sha'=>str_repeat('e',40)]];elseif(str_contains($path,'/contents/')){$text='<script>untrusted()</script>'; $body=['type'=>'file','encoding'=>'base64','size'=>strlen($text),'content'=>base64_encode($text)];}else throw new RuntimeException('Unexpected GitHub read '.$path);return ['status'=>200,'body'=>$body];};
$empty=vp3_canvas_github_context_v1(...$scope);cg_check($empty['connected']&&$empty['binding']===null,'Saved Canvas exposes only its owner-selected repositories');
$attached=vp3_canvas_github_save_v1(...[...$scope,$empty['expected'],1357596172,'main',$http]);
cg_check($attached['binding']['commit']===str_repeat('e',40)&&$attached['binding']['canvas_source_hash']===$hash,'Attachment pins the verified branch commit and native Canvas source');
cg_check(!str_contains(json_encode($attached),'ghu_')&&!isset($attached['binding']['grant_stamp']),'Canvas projection contains no credentials or grant stamp');
$same=vp3_canvas_github_compare_v1(...[...$scope,$attached['expected'],$http]);
cg_check(!$same['moved']&&$same['head']===$attached['binding']['commit'],'Current pin is verified without a write');
$moved=static fn($path)=>str_contains($path,'/branches/')?['status'=>200,'body'=>['name'=>'main','commit'=>['sha'=>str_repeat('b',40)]]]:$http($path);
$diff=vp3_canvas_github_compare_v1(...[...$scope,$attached['expected'],$moved]);
cg_check($diff['moved']&&$diff['head']===str_repeat('b',40)&&$diff['commit']===str_repeat('e',40),'Drift check keeps the old pin separate from head');
cg_reject(fn()=>vp3_canvas_github_save_v1(...[...$scope,$attached['expected'],1357596172,'main',$moved]),409,'No silent repin');
cg_reject(fn()=>vp3_canvas_github_save_v1(...[...$scope,$attached['expected'],1357596172,'main',$moved,str_repeat('c',40)]),409,'Second move after review invalidates update');
cg_check(vp3_canvas_github_context_v1(...$scope)['expected']===$attached['expected'],'Checks and rejected writes leave the original link intact');
$refresh=vp3_canvas_github_save_v1(...[...$scope,$attached['expected'],1357596172,'main',$moved,$diff['head']]);
cg_check($refresh['binding']['commit']===$diff['head'],'Only the explicitly reviewed commit becomes the new pin');
cg_reject(fn()=>vp3_canvas_github_compare_v1(...[...$scope,$attached['expected'],$http]),409,'Earlier tab cannot stage against a newer link');
$attached=vp3_canvas_github_save_v1(...[...$scope,$refresh['expected'],1357596172,'main',$http,str_repeat('e',40)]);
$before=vp3_coding_canvas_read_v1($pdo,$owner,7,$id,$revision);cg_check(json_encode($before['state'])===json_encode($view['state'])&&$before['revision']['artifact']===$view['revision']['artifact'],'Attaching metadata preserves app code and app data');
cg_reject(fn()=>vp3_canvas_github_save_v1(...[...$scope,$empty['expected'],1357596172,'main',$http]),409,'Stale tab cannot overwrite a moved attachment');
cg_reject(fn()=>vp3_canvas_github_context_v1($pdo,$foreign,7,$id,$revision,$hash),403,'Another owner cannot open a Canvas repository link');
cg_reject(fn()=>vp3_canvas_github_context_v1($pdo,$owner,8,$id,$revision,$hash),404,'Another Agent cannot reuse the binding');
cg_reject(fn()=>vp3_canvas_github_context_v1($pdo,$owner,7,$id,$revision,str_repeat('f',64)),409,'Source hash mismatch cannot reuse an attachment');
cg_reject(fn()=>vp3_canvas_github_context_v1($pdo,$owner,7,$id,$revision+1,$hash),404,'Missing Canvas version cannot inherit a link');
$preview=vp3_canvas_github_preview_v1(...[...$scope,$attached['expected'],'src/app.js',$http]);
cg_check($preview['content']==='<script>untrusted()</script>'&&$preview['untrusted'],'Source preview returns inert text with untrusted provenance');
cg_check(str_ends_with(end($calls),'?ref='.str_repeat('e',40)),'Source read uses the pinned commit, never a moving branch');
foreach(['../private.txt','/absolute','a//b','a/./b',"a\0b",'a\\b'] as $bad)cg_reject(fn()=>vp3_canvas_github_preview_v1(...[...$scope,$attached['expected'],$bad,$http]),422,'Source path traversal is rejected');
$large=static function($path)use($http):array{return str_contains($path,'/contents/')?['status'=>200,'body'=>['type'=>'file','encoding'=>'base64','size'=>40001,'content'=>base64_encode(str_repeat('x',40001))]]:$http($path);};
cg_reject(fn()=>vp3_canvas_github_preview_v1(...[...$scope,$attached['expected'],'big.txt',$large]),422,'Large source files stay outside preview budget');
$policy['code_read']=false;vp3_github_save_setting_v1($pdo,vp3_github_policy_key_v1(1),$policy);
cg_reject(fn()=>vp3_canvas_github_preview_v1(...[...$scope,$attached['expected'],'src/app.js',$http]),403,'Source preview requires separate code-reading consent');
$policy['code_read']=true;vp3_github_save_setting_v1($pdo,vp3_github_policy_key_v1(1),$policy);
$policy['revision']=str_repeat('a',32);vp3_github_save_setting_v1($pdo,vp3_github_policy_key_v1(1),$policy);
$revoked=vp3_canvas_github_context_v1(...$scope);cg_check($revoked['binding']===null,'Moved repository policy hides the earlier private binding');
cg_reject(fn()=>vp3_canvas_github_preview_v1(...[...$scope,$attached['expected'],'src/app.js',$http]),409,'Permission change defeats previously captured source preview');
cg_reject(fn()=>vp3_canvas_github_compare_v1(...[...$scope,$attached['expected'],$http]),409,'A revoked link cannot stage a coding request');
$linked=vp3_canvas_github_save_v1(...[...$scope,$revoked['expected'],1357596172,'main',$http]);
$denied=static fn()=>['status'=>404,'body'=>[]];cg_reject(fn()=>vp3_canvas_github_preview_v1(...[...$scope,$linked['expected'],'src/app.js',$denied]),404,'Upstream repository revocation is observed');
cg_check(vp3_canvas_github_context_v1(...$scope)['binding']===null,'Observed revocation withdraws cached Canvas repository metadata');
$now=vp3_canvas_github_context_v1(...$scope);$detached=vp3_canvas_github_save_v1(...[...$scope,$now['expected'],null,'',$http]);cg_check($detached['binding']===null,'Owner can detach even when repository access is gone');
cg_check(json_encode(vp3_coding_canvas_read_v1($pdo,$owner,7,$id,$revision)['state'])===json_encode($view['state']),'Detachment preserves the app state');
echo 'CODING_CANVAS_GITHUB_V1=PASS ('.$checks.' cases; '.$pdo->getAttribute(PDO::ATTR_DRIVER_NAME).")\n";
