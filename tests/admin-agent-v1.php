<?php
declare(strict_types=1);
require_once dirname(__DIR__).'/includes/admin-agent-v1.php';
function db():PDO{return $GLOBALS['adminAgentTestDb'];}
function has_permission(string $permission,?array $user=null):bool{return ($user['role']??'')==='admin';}
function table_exists(string $table):bool{$q=db()->prepare("SELECT 1 FROM sqlite_master WHERE type='table' AND name=?");$q->execute([$table]);return (bool)$q->fetchColumn();}
function column_exists(string $table,string $column):bool{return in_array($column,array_column(db()->query('PRAGMA table_info('.$table.')')->fetchAll(PDO::FETCH_ASSOC),'name'),true);}
function url(string $path):string{return $path;}
function admin_agent_check(bool $ok,string $label):void{if(!$ok)throw new RuntimeException($label);$GLOBALS['adminAgentChecks']=($GLOBALS['adminAgentChecks']??0)+1;}
function admin_agent_denied(callable $fn,string $label):void{try{$fn();}catch(PDOException $error){throw $error;}catch(RuntimeException){admin_agent_check(true,$label);return;}throw new RuntimeException($label);}
class AdminAgentTestPDO extends PDO{public function prepare(string $query,array $options=[]):PDOStatement|false{return parent::prepare(str_replace('ON DUPLICATE KEY UPDATE onboarding_dismissed=1','ON CONFLICT(user_id) DO UPDATE SET onboarding_dismissed=1',$query),$options);}}
$GLOBALS['adminAgentTestDb']=$pdo=new AdminAgentTestPDO('sqlite::memory:',null,null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC]);
$pdo->exec('CREATE TABLE users(id INTEGER PRIMARY KEY,role TEXT,is_active INTEGER);INSERT INTO users VALUES(1,\'admin\',1),(2,\'admin\',1),(3,\'member\',1)');
$pdo->exec("CREATE TABLE user_agents(id INTEGER PRIMARY KEY AUTOINCREMENT,owner_user_id INTEGER,agent_key TEXT,display_name TEXT,agent_role TEXT,engine_key TEXT,instructions TEXT,is_default INTEGER,is_profile_agent INTEGER,is_active INTEGER,voice_enabled INTEGER,created_at TEXT DEFAULT CURRENT_TIMESTAMP,updated_at TEXT DEFAULT CURRENT_TIMESTAMP,UNIQUE(owner_user_id,agent_key))");
$pdo->exec('CREATE TABLE user_agent_preferences(user_id INTEGER PRIMARY KEY,onboarding_dismissed INTEGER)');
foreach(['user_data_policies','user_agent_data_rules','user_relationships','user_data_policy_audit'] as $table)$pdo->exec('CREATE TABLE '.$table.'(id INTEGER)');
$pdo->exec('CREATE TABLE chat_conversations(id INTEGER PRIMARY KEY AUTOINCREMENT,user_id INTEGER,user_agent_id INTEGER,artist_workspace_id INTEGER,title TEXT,created_at TEXT DEFAULT CURRENT_TIMESTAMP,updated_at TEXT DEFAULT CURRENT_TIMESTAMP)');
$pdo->exec("INSERT INTO user_agents(owner_user_id,agent_key,display_name,agent_role,engine_key,instructions,is_default,is_profile_agent,is_active,voice_enabled) VALUES(1,'personal','Personal Agent','personal','stonefellow','',1,0,1,0)");
$owner=['id'=>1,'role'=>'admin'];$other=['id'=>2,'role'=>'admin'];
admin_agent_check(vp3_admin_agent_find_v1($pdo,$owner)===null,'A read does not create an Admin Agent');
admin_agent_check((int)$pdo->query('SELECT COUNT(*) FROM user_agents')->fetchColumn()===1,'A read leaves personal agents untouched');
$agent=vp3_admin_agent_prepare_v1($pdo,$owner);
admin_agent_check($agent['agent_role']==='platform_admin'&&$agent['agent_key']===VP3_ADMIN_AGENT_KEY_V1,'The Admin Agent has a reserved named identity');
admin_agent_check((int)$agent['is_default']===0&&(int)$agent['is_profile_agent']===0,'Admin never becomes a personal or public Profile default');
admin_agent_check((int)$pdo->query('SELECT is_default FROM user_agents WHERE id=1')->fetchColumn()===1,'Existing personal default is preserved');
admin_agent_check((int)vp3_admin_agent_prepare_v1($pdo,$owner)['id']===(int)$agent['id'],'First-use retry reuses the exact Admin Agent');
admin_agent_check(count(user_agents_list_v236($pdo,1,true))===1,'Personal Agent pickers exclude the reserved Admin identity');
$otherAgent=vp3_admin_agent_prepare_v1($pdo,$other);
admin_agent_check((int)$otherAgent['id']!==(int)$agent['id'],'Administrators have separate private principals');
$firstPersonal=user_agent_create_v236($pdo,$other,['display_name'=>'Second owner personal','agent_role'=>'personal']);
admin_agent_check((int)$firstPersonal['is_default']===1,'A first personal Agent remains the default when an Admin Agent already exists');
user_agent_delete_v236($pdo,$other,(int)$firstPersonal['id']);
admin_agent_check((int)user_agent_get_v236($pdo,2,(int)$otherAgent['id'])['is_default']===0,'Deleting a personal default never promotes the Admin Agent');
$adminChat=vp3_agent_chat_create_conversation_v380($pdo,$owner,$agent,'Admin operations');
$personalChat=vp3_agent_chat_create_conversation_v380($pdo,$owner,['id'=>1],'PRIVATE PERSONAL');
vp3_agent_chat_create_conversation_v380($pdo,$other,$otherAgent,'OTHER ADMIN');
$state=vp3_admin_agent_state_v1($pdo,$owner,$agent);
$scope=vp3_agent_chat_stream_scope_v380($pdo,$owner,['conversation_id'=>(int)$adminChat['id'],'agent_context'=>['user_agent_id'=>(int)$agent['id']]]);
admin_agent_check((int)$scope['principal']['agent_id']===(int)$agent['id']&&$scope['principal']['display_name']==='VP3 Admin','Typed and voice Chat resolve the dedicated Admin principal');
admin_agent_denied(fn()=>vp3_agent_chat_stream_scope_v380($pdo,$owner,['conversation_id'=>(int)$personalChat['id'],'agent_context'=>['user_agent_id'=>(int)$agent['id']]]),'Typed and voice Admin requests cannot adopt a personal Chat');
admin_agent_check(count($state['threads'])===1&&(int)$state['threads'][0]['id']===(int)$adminChat['id'],'Admin history contains only that administrator and principal');
admin_agent_check(!str_contains(json_encode($state),'PRIVATE PERSONAL')&&!str_contains(json_encode($state),'OTHER ADMIN'),'Personal and other-admin titles stay outside Admin history');
admin_agent_check(str_contains($state['chat_url'],'admin_agent=1&agent='.$agent['id']),'Chat opens through the Admin route guard with the exact named principal');
admin_agent_check(vp3_agent_chat_conversation_v380($pdo,(int)$personalChat['id'],1,$agent)===null,'Admin principal cannot adopt a personal conversation');
admin_agent_check(vp3_agent_chat_conversation_v380($pdo,(int)$adminChat['id'],2,$otherAgent)===null,'Another administrator cannot adopt Admin history');
admin_agent_denied(fn()=>vp3_admin_agent_state_v1($pdo,$owner,$otherAgent),'A supplied foreign Admin identity is rejected');
admin_agent_denied(fn()=>user_agent_update_v236($pdo,$owner,['id'=>(int)$agent['id'],'is_default'=>true]),'Generic Agent settings cannot change the Admin identity or default');
admin_agent_denied(fn()=>vp3_admin_agent_prepare_v1($pdo,['id'=>3,'role'=>'admin']),'A supplied stale admin role cannot grant Admin access');
$pdo->exec("UPDATE users SET role='member' WHERE id=1");
admin_agent_check(user_agent_get_v236($pdo,1,(int)$agent['id'])===null,'Current role revocation blocks generic access to the Admin Agent');
admin_agent_denied(fn()=>vp3_admin_agent_state_v1($pdo,$owner,$agent),'Revocation blocks Admin history');
admin_agent_denied(fn()=>vp3_agent_chat_resolve_agent_v380($pdo,$owner,(int)$agent['id']),'Revocation blocks typed and voice principal resolution');
$pdo->exec("UPDATE users SET role='admin',is_active=0 WHERE id=1");
admin_agent_check(user_agent_get_v236($pdo,1,(int)$agent['id'])===null,'An inactive administrator cannot access the Admin Agent');
echo 'ADMIN_AGENT_V1=PASS '.$GLOBALS['adminAgentChecks'].' checks'.PHP_EOL;
