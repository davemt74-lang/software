<?php
declare(strict_types=1);
define('STONEFELLOW_ROOT',sys_get_temp_dir().'/vp3-github-watch-chat-'.bin2hex(random_bytes(5)));mkdir(STONEFELLOW_ROOT,0700,true);
require __DIR__.'/fixtures/agent-github-specialist-v1.php';
require_once dirname(__DIR__).'/includes/ai-settings.php';
require_once dirname(__DIR__).'/includes/agent-github-watches-v1.php';
function url(string $path):string{return $path;}
function setting(string $key,mixed $default=''):mixed{$q=db()->prepare('SELECT setting_value FROM settings WHERE setting_key=?');$q->execute([$key]);$v=$q->fetchColumn();return $v===false?$default:$v;}
function user_has_role(string $role,?array $u=null,bool $fresh=false):bool{$q=db()->prepare('SELECT role FROM users WHERE id=?');$q->execute([(int)($u['id']??0)]);return $q->fetchColumn()===$role;}
vp3_specialist_management_ensure_schema_v1($pdo);vp3_specialist_management_migrate_existing_accounts_v1($pdo);
$pdo->exec("INSERT INTO users VALUES(4,'member',1,1,1,1)");$q->execute([4,2,gmdate('Y-m-d H:i:s',time()-100)]);vp3_specialist_management_ensure_schema_v1($pdo);
$pdo->exec("INSERT INTO package_entitlements VALUES(2,'specialist.github.access',1,NULL,NULL)");sm_save(4,'github',['enabled'=>true,'activity_mode'=>'proactive']);
$app=['client_id'=>'Iv1.fixture123456789','client_secret'=>str_repeat('x',40),'slug'=>'fixture'];
$pdo->prepare('INSERT INTO settings VALUES(?,?)')->execute(['connections_github_app_v1',ai_encrypt_secret(json_encode($app,JSON_THROW_ON_ERROR))]);
$pdo->exec('CREATE TABLE agent_connections_v1(id INTEGER PRIMARY KEY,owner_user_id INT,provider TEXT,status TEXT,read_enabled INT,authorization_key TEXT,client_fingerprint TEXT,access_token_enc TEXT,refresh_token_enc TEXT,access_expires_at INT)');
$pdo->prepare("INSERT INTO agent_connections_v1 VALUES(1,4,'github','connected',1,?,?,?,'',0)")->execute([str_repeat('a',64),vp3_github_fingerprint_v1($app),ai_encrypt_secret('ghu_'.str_repeat('X',36))]);
$policy=['connection_id'=>1,'grant'=>hash('sha256',str_repeat('a',64)),'revision'=>str_repeat('b',32),'repositories'=>[['id'=>7,'full_name'=>'fixture/project','installation_id'=>5]],'updates'=>true,'agent_read'=>true,'code_read'=>false];vp3_github_save_setting_v1($pdo,vp3_github_policy_key_v1(4),$policy);
$pdo->exec("CREATE TABLE user_agents(id INTEGER PRIMARY KEY,owner_user_id INT,is_default INT,is_active INT,retired_at DATETIME,is_profile_agent INT,agent_role TEXT);INSERT INTO user_agents VALUES(17,4,1,1,NULL,0,'personal');CREATE TABLE chat_conversations(id INTEGER PRIMARY KEY,user_id INT,user_agent_id INT,updated_at DATETIME);CREATE TABLE chat_messages(id INTEGER PRIMARY KEY AUTOINCREMENT,conversation_id INT,user_id INT,role TEXT,message TEXT,context_json TEXT)");
vp3_github_watches_install_v1($pdo);$owner=sm_user(4);$now=time();$state='running';
$http=static function(string $path,string $token,int $timeout)use(&$state):array{
    $head=str_repeat('c',40);$body=[];
    if($path==='/repos/fixture/project')$body=['id'=>7,'full_name'=>'fixture/project'];
    elseif(preg_match('~/pulls/12$~',$path))$body=['number'=>12,'title'=>'Private release details','head'=>['sha'=>$head,'ref'=>'feature/test'],'base'=>['sha'=>str_repeat('d',40),'ref'=>'main'],'user'=>['login'=>'fixture'],'state'=>'open','draft'=>false,'merged'=>false,'mergeable'=>true,'mergeable_state'=>'clean'];
    elseif(str_contains($path,'/check-runs'))$body=['total_count'=>1,'check_runs'=>[['id'=>100,'name'=>'Build','head_sha'=>$head,'check_suite'=>['id'=>7],'status'=>$state==='running'?'in_progress':'completed','conclusion'=>$state==='running'?null:($state==='failure'?'failure':'success')]]];
    elseif(str_contains($path,'/actions/runs'))$body=['total_count'=>1,'workflow_runs'=>[['id'=>44,'workflow_id'=>3,'check_suite_id'=>7,'head_sha'=>$head,'event'=>'pull_request','name'=>'Build','status'=>$state==='running'?'in_progress':'completed','conclusion'=>$state==='running'?null:($state==='failure'?'failure':'success'),'run_attempt'=>1]]];
    elseif(str_contains($path,'/reviews'))$body=[];
    elseif(str_contains($path,'/status'))$body=['statuses'=>[],'total_count'=>0];
    else throw new RuntimeException('Unexpected fixture route');
    return ['status'=>200,'body'=>$body];
};
$watch=vp3_github_watch_create_v1($pdo,$owner,7,12,$http,$now);vp3_github_watch_tick_v1($pdo,$now,$http);
sm_check(vp3_github_events_v1($pdo,$owner)===[],'First background observation stays quiet even with proactive Chat enabled');
$state='passed';vp3_github_watch_tick_v1($pdo,$now+120,$http);$event=vp3_github_events_v1($pdo,$owner)[0];
sm_check($event['chat_message']===null&&$event['chat_status']==='waiting_for_chat','Missing private conversation leaves a truthful, retryable milestone receipt');
$pdo->exec("INSERT INTO chat_conversations VALUES(11,4,17,CURRENT_TIMESTAMP),(12,2,17,CURRENT_TIMESTAMP)");vp3_github_watch_tick_v1($pdo,$now+240,$http);
$posts=$pdo->query('SELECT * FROM chat_messages')->fetchAll(PDO::FETCH_ASSOC);$recovered=vp3_github_events_v1($pdo,$owner)[0];
sm_check(count($posts)===1&&(int)$posts[0]['conversation_id']===11&&$recovered['chat_message']===(int)$posts[0]['id'],'A later worker retries the same current event into the existing owner conversation');
sm_check($recovered['id']===$event['id']&&$recovered['chat_status']==='delivered','Recovery retains one event identity and records the actual Chat message receipt');
vp3_github_watch_tick_v1($pdo,$now+360,$http);sm_check((int)$pdo->query('SELECT COUNT(*) FROM chat_messages')->fetchColumn()===1,'An already delivered event is never posted twice');
$pdo->exec('UPDATE user_agents SET is_profile_agent=1 WHERE id=17');$state='failure';vp3_github_watch_tick_v1($pdo,$now+480,$http);
sm_check((int)$pdo->query('SELECT COUNT(*) FROM chat_messages')->fetchColumn()===1,'Background retry cannot deliver private GitHub evidence to a public Profile Agent');
$pdo->exec('UPDATE user_agents SET is_profile_agent=0 WHERE id=17');$state='passed';vp3_github_watch_tick_v1($pdo,$now+600,$http);
sm_check((int)$pdo->query('SELECT COUNT(*) FROM chat_messages')->fetchColumn()===1,'An obsolete undelivered failure is not announced after the PR recovers');
sm_check(!str_contains($posts[0]['message'],'Private release details'),'Private repository details remain behind the current-authority workspace link');
echo 'AGENT_GITHUB_WATCH_CHAT_V1=PASS ('.$checks." cases)\n";
