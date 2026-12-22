<?php
declare(strict_types=1);
define('STONEFELLOW_ROOT',sys_get_temp_dir().'/vp3-github-specialist-'.bin2hex(random_bytes(5)));mkdir(STONEFELLOW_ROOT,0700,true);
require __DIR__.'/fixtures/agent-github-specialist-v1.php';require_once dirname(__DIR__).'/includes/ai-settings.php';require_once dirname(__DIR__).'/includes/agent-github-specialist-v1.php';
function url(string $path):string{return $path;}
function setting(string $key,mixed $default=''):mixed{$q=db()->prepare('SELECT setting_value FROM settings WHERE setting_key=?');$q->execute([$key]);$v=$q->fetchColumn();return $v===false?$default:$v;}
function user_has_role(string $role,?array $u=null,bool $fresh=false):bool{$q=db()->prepare('SELECT role FROM users WHERE id=?');$q->execute([(int)($u['id']??0)]);return $q->fetchColumn()===$role;}
vp3_specialist_management_ensure_schema_v1($pdo);vp3_specialist_management_migrate_existing_accounts_v1($pdo);
$pdo->exec("INSERT INTO users VALUES(4,'member',1,1,1,1)");$q->execute([4,2,gmdate('Y-m-d H:i:s',time()-100)]);vp3_specialist_management_ensure_schema_v1($pdo);
sm_check(!vp3_specialist_management_access_v1($pdo,sm_user(4),'github')['allowed'],'GitHub specialist cannot bypass native package access');
$pdo->exec("INSERT INTO package_entitlements VALUES(2,'specialist.github.access',1,NULL,NULL)");
$enabled=sm_save(4,'github',['enabled'=>true,'activity_mode'=>'proactive']);sm_check(sm_item($enabled,'github')['allowed'],'An entitled user can enable the native GitHub specialist');
$owner=sm_user(4);$app=['client_id'=>'Iv1.fixture123456789','client_secret'=>str_repeat('x',40),'slug'=>'fixture'];$cipher=ai_encrypt_secret(json_encode($app,JSON_THROW_ON_ERROR));$pdo->prepare('INSERT INTO settings VALUES(?,?)')->execute(['connections_github_app_v1',$cipher]);
$pdo->exec('CREATE TABLE agent_connections_v1(id INTEGER PRIMARY KEY,owner_user_id INT,provider TEXT,status TEXT,read_enabled INT,authorization_key TEXT,client_fingerprint TEXT,access_token_enc TEXT,refresh_token_enc TEXT,access_expires_at INT)');
$pdo->prepare("INSERT INTO agent_connections_v1 VALUES(1,4,'github','connected',1,?,?,?,'',0)")->execute([str_repeat('a',64),vp3_github_fingerprint_v1($app),ai_encrypt_secret('ghu_'.str_repeat('X',36))]);
$policy=['connection_id'=>1,'grant'=>hash('sha256',str_repeat('a',64)),'revision'=>str_repeat('b',32),'repositories'=>[['id'=>7,'full_name'=>'fixture/project']],'updates'=>false,'agent_read'=>false,'code_read'=>false];vp3_github_save_setting_v1($pdo,vp3_github_policy_key_v1(4),$policy);
$scope=['user'=>$owner,'agent_id'=>0,'conversation_id'=>11];$now=new DateTimeImmutable('now',new DateTimeZone('UTC'));
sm_check(vp3_coordination_github_sources_v1($pdo,$scope,null,$now)['coverage']==='unconfigured','Repository connection alone grants no specialist data reading');
$policy['agent_read']=true;vp3_github_save_setting_v1($pdo,vp3_github_policy_key_v1(4),$policy);$ctx=vp3_github_grant_v1($pdo,$owner);
$r=['repository'=>'fixture/project','number'=>12,'head'=>str_repeat('c',40),'title'=>'Review source evidence','state'=>'failure','counts'=>['success'=>4,'failure'=>1],'checks'=>[],'workflows'=>[],'observed_epoch'=>$now->getTimestamp()-2];
$key=vp3_github_cache_key_v1(4,7,12);vp3_github_save_setting_v1($pdo,$key,['stamp'=>$ctx['stamp'],'record'=>$r]);$read=vp3_coordination_github_sources_v1($pdo,$scope,null,$now);$item=array_values($read['items'])[0];
sm_check(count($read['items'])===1&&$item['specialist']==='github'&&$item['trigger']==='progress','Native source registry receives a scoped GitHub finding');
sm_check($read['coverage']==='limited','Saved observations never imply a complete repository scan');
$r['observed_epoch']++;vp3_github_save_setting_v1($pdo,$key,['stamp'=>$ctx['stamp'],'record'=>$r]);$again=vp3_coordination_github_sources_v1($pdo,$scope,null,$now);
sm_check(array_values($again['items'])[0]['revision']===$item['revision'],'Refreshing an unchanged observation does not invalidate an assessment');
$ref=substr($item['ref'],7);sm_check(vp3_coordination_github_sources_v1($pdo,$scope,[$ref],$now)['coverage']==='ready','Exact source proof can be verified without a GitHub HTTP request');
sm_check(vp3_coordination_github_sources_v1($pdo,$scope,[str_repeat('f',64)],$now)['items']===[],'Unmatched exact source IDs cannot borrow another finding');
sm_check(vp3_coordination_github_sources_v1($pdo,['user'=>sm_user(2)],null,$now)['items']===[],'Another account cannot inherit cached repository evidence');
sm_save(4,'github',['activity_mode'=>'on_request']);sm_check(vp3_coordination_github_sources_v1($pdo,$scope,null,$now)['coverage']==='unconfigured','On-request mode does not start proactive GitHub work');sm_save(4,'github',['activity_mode'=>'proactive']);
$r['observed_epoch']=time()-1000;vp3_github_save_setting_v1($pdo,$key,['stamp'=>$ctx['stamp'],'record'=>$r]);sm_check(vp3_coordination_github_sources_v1($pdo,$scope,null,$now)['items']===[],'Stale observations are excluded from current specialist evidence');
// Keep the broad result bounded. A named, recent observation can still be
// verified past the first 100 saved entries and the eight visible results.
$sample=$r;$sample['observed_epoch']=$now->getTimestamp();
foreach([...range(100,210),999] as $number){
    $sample['number']=$number;
    vp3_github_save_setting_v1($pdo,vp3_github_cache_key_v1(4,7,$number),['stamp'=>$ctx['stamp'],'record'=>$sample]);
}
$target=hash('sha256',$sample['repository'].'|999|'.$sample['head']);
$broad=vp3_coordination_github_sources_v1($pdo,$scope,null,$now);
$exact=vp3_coordination_github_sources_v1($pdo,$scope,[$target],$now);
sm_check(count($broad['items'])===8&&$broad['coverage']==='limited'&&!isset($broad['items']['github:'.$target])
    &&$exact['coverage']==='ready'&&array_keys($exact['items'])===['github:'.$target],
    'A later exact observation is recoverable without a broad completeness claim');
sm_check(vp3_coordination_github_sources_v1($pdo,$scope,[$target,$target],$now)['coverage']==='limited',
    'A duplicate request cannot supply a second observation');
foreach([['number'=>998],['repository'=>'fixture/unlisted'],['head'=>str_repeat('b',40)],
    ['observed_epoch'=>$now->getTimestamp()+60],['observed_epoch'=>$now->getTimestamp()-301]] as $change){
    $bad=array_replace($sample,$change);
    vp3_github_save_setting_v1($pdo,vp3_github_cache_key_v1(4,7,999),['stamp'=>$ctx['stamp'],'record'=>$bad]);
    $badRef=isset($change['head'])?$target:hash('sha256',$bad['repository'].'|'.$bad['number'].'|'.$bad['head']);
    $held=vp3_coordination_github_sources_v1($pdo,$scope,[$badRef],$now);
    sm_check(!$held['items']&&$held['coverage']==='limited','A changed, stale, future or misfiled source stays unverified');
}
$pdo->exec("CREATE TABLE user_agents(id INTEGER PRIMARY KEY,owner_user_id INT,is_default INT,is_active INT,retired_at DATETIME,is_profile_agent INT,agent_role TEXT);INSERT INTO user_agents VALUES(17,4,1,1,NULL,0,'personal');CREATE TABLE chat_conversations(id INTEGER PRIMARY KEY,user_id INT,user_agent_id INT,updated_at DATETIME);INSERT INTO chat_conversations VALUES(11,4,17,CURRENT_TIMESTAMP),(12,2,17,CURRENT_TIMESTAMP);CREATE TABLE chat_messages(id INTEGER PRIMARY KEY AUTOINCREMENT,conversation_id INT,user_id INT,role TEXT,message TEXT,context_json TEXT)");
$policy['updates']=true;vp3_github_save_setting_v1($pdo,vp3_github_policy_key_v1(4),$policy);$r['state']='running';vp3_github_milestone_v1($pdo,$owner,7,$r);$r['state']='passed';$r['url']='https://github.com/fixture/project/pull/12';vp3_github_milestone_v1($pdo,$owner,7,$r);vp3_github_milestone_v1($pdo,$owner,7,$r);
$posts=$pdo->query('SELECT * FROM chat_messages')->fetchAll(PDO::FETCH_ASSOC);sm_check(count($posts)===1&&(int)$posts[0]['conversation_id']===11,'A permitted new milestone reaches exactly the existing private owner Chat once');
sm_check(!str_contains($posts[0]['message'],'fixture/project')&&str_contains($posts[0]['message'],'GitHub: Checks passed'),'Stored Chat notice keeps repository details behind the current-access workspace');
$pdo->exec('UPDATE user_agents SET is_profile_agent=1 WHERE id=17');$r['state']='failure';vp3_github_milestone_v1($pdo,$owner,7,$r);sm_check((int)$pdo->query('SELECT COUNT(*) FROM chat_messages')->fetchColumn()===1,'A public Profile Agent cannot receive a private GitHub notice');
$pdo->exec('UPDATE user_agents SET is_profile_agent=0 WHERE id=17');sm_save(4,'github',['activity_mode'=>'on_request']);$r['state']='merged';vp3_github_milestone_v1($pdo,$owner,7,$r);sm_check((int)$pdo->query('SELECT COUNT(*) FROM chat_messages')->fetchColumn()===1,'On-request mode keeps milestones in the feed without proactive Chat delivery');
$policy['agent_read']=false;vp3_github_save_setting_v1($pdo,vp3_github_policy_key_v1(4),$policy);sm_check(vp3_coordination_github_sources_v1($pdo,$scope,null,$now)['items']===[],'Revoked data-reading consent withdraws saved findings');
echo 'AGENT_GITHUB_SPECIALIST_V1=PASS ('.$checks." cases)\n";
