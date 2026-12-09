<?php
declare(strict_types=1);
require_once dirname(__DIR__).'/includes/chat-archive-recall-v1.php';
require_once dirname(__DIR__).'/includes/knowledge.php';
require_once dirname(__DIR__).'/includes/agent-tool-authorization-v400.php';
require_once dirname(__DIR__).'/includes/cognitive-runtime-v500.php';
require_once dirname(__DIR__).'/includes/extension-device-auth-v2000.php';

$mysql=($argv[1]??'')==='--mysql';$checks=0;$allow=true;$participant=null;
function db():PDO{return $GLOBALS['db'];}
function table_exists(string $name):bool{return schema_metadata_table_exists(db(),$name);}
function column_exists(string $t,string $c):bool{return schema_metadata_column_exists(db(),$t,$c);}
function has_permission(string $key,array $user,bool $fresh=false):bool{return $user['id']>0;}
function personal_capability_has_v242(string $key,array $user):bool{return $GLOBALS['allow'];}
function vp3_participant_scope_v1(){return $GLOBALS['participant'];}
function url(string $p):string{return '/vp3'.$p;}
function user_calendar_default_timezone_v1300(PDO $db,array $user):string{return 'America/Phoenix';}
function ok(bool $cond,string $name):void{if(!$cond)throw new RuntimeException($name);++$GLOBALS['checks'];echo "PASS $name\n";}
function denied(callable $f,int $code,string $name):void{try{$f();}catch(Throwable $e){ok($e->getCode()===$code,$name.' ('.$e->getMessage().')');return;}throw new RuntimeException($name);}
$options=[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC,PDO::ATTR_EMULATE_PREPARES=>false];
if($mysql){
    $dsn=getenv('VP3_TEST_MYSQL_DSN');if(!$dsn)throw new RuntimeException('Set VP3_TEST_MYSQL_DSN to a test server.');
    $admin=new PDO($dsn,getenv('VP3_TEST_MYSQL_USER')?:'root',getenv('VP3_TEST_MYSQL_PASSWORD')?:'',$options);
    $database='recall_'.bin2hex(random_bytes(8));$admin->exec("CREATE DATABASE $database CHARACTER SET utf8mb4");
    register_shutdown_function(static fn()=>$admin->exec("DROP DATABASE $database"));
    $db=new PDO($dsn.';dbname='.$database,getenv('VP3_TEST_MYSQL_USER')?:'root',getenv('VP3_TEST_MYSQL_PASSWORD')?:'',$options);
}else $db=new PDO('sqlite::memory:',null,null,$options);
$pk=$mysql?'INTEGER PRIMARY KEY AUTO_INCREMENT':'INTEGER PRIMARY KEY AUTOINCREMENT';
foreach([
'users(id INTEGER PRIMARY KEY,is_active INTEGER)',
'user_agents(id INTEGER PRIMARY KEY,owner_user_id INTEGER,is_active INTEGER,is_profile_agent INTEGER)',
'chat_conversations(id INTEGER PRIMARY KEY,user_id INTEGER,user_agent_id INTEGER,team_workspace_id INTEGER,is_shared INTEGER,artist_workspace_id INTEGER,title VARCHAR(190))',
'chat_messages(id INTEGER PRIMARY KEY,conversation_id INTEGER,user_id INTEGER,role VARCHAR(15),message TEXT,context_json TEXT)',
'agent_chat_archive(id INTEGER PRIMARY KEY,user_id INTEGER,user_agent_id INTEGER,conversation_id INTEGER,source_message_id INTEGER,role VARCHAR(15),message_text TEXT,created_at DATETIME)',
"artist_transcript_folders_v177(id $pk,created_by_user_id INTEGER,folder_name VARCHAR(80),sort_order INTEGER,created_at DATETIME,updated_at DATETIME)",
"knowledge_items(id $pk,track_id INTEGER,folder_id INTEGER,title VARCHAR(190),description TEXT,file_name VARCHAR(190),file_path TEXT,file_type VARCHAR(30),mime_type TEXT,file_size INTEGER,content_text TEXT,visibility TEXT,is_published INTEGER,created_by_user_id INTEGER,knowledge_scope VARCHAR(25))",
'knowledge_chunks(knowledge_id INTEGER,chunk_index INTEGER,chunk_text TEXT)',
'research_projects_v2060(id INTEGER PRIMARY KEY,public_id VARCHAR(36),title VARCHAR(190),owner_user_id INTEGER,team_owner_user_id INTEGER,deleted_at DATETIME)',
'chat_knowledge_context_r6(owner_user_id INTEGER,agent_namespace VARCHAR(20),context_key VARCHAR(50),scope_json TEXT)'
] as $ddl)$db->exec('CREATE TABLE '.$ddl);
$db->exec("INSERT INTO users VALUES (1,1),(2,1);");
$db->exec("INSERT INTO user_agents VALUES (7,1,1,0)");
$db->exec("INSERT INTO chat_conversations VALUES (10,1,NULL,NULL,0,NULL,'Older plans'),(11,1,NULL,NULL,0,NULL,'Recent'),(12,2,NULL,NULL,0,NULL,'Foreign'),(13,1,7,NULL,0,NULL,'Other Agent'),(14,1,NULL,1,1,NULL,'Shared'),(15,1,NULL,NULL,0,2,'Artist')");
$add=function(int $id,int $cid,string $msg,string $at='2026-12-02 11:00:00',string $context='{}')use($db){
    $owner=$cid===12?2:1;$agent=$cid===13?7:null;
    $db->prepare("INSERT INTO chat_messages VALUES (?,?,?,'user',?,?)")->execute([$id,$cid,$owner,$msg,$context]);
    $db->prepare("INSERT INTO agent_chat_archive VALUES (?,?,?,?,?,'user',?,?)")->execute([$id,$owner,$agent,$cid,$id,$msg,$at]);
};
$add(1,10,'We debated two options. We decided to cap advertising at $450.','2026-11-30 23:59:00');
$add(2,10,'We agreed to bring a second camera.','2026-12-01 06:59:59');
$add(3,10,'Editing began.','2026-12-01 07:00:00');
foreach(range(4,250) as $id)$add($id,11,'Routine update');
foreach([12,13,14,15] as $cid)$add(300+$cid,$cid,'advertising at $450.','2026-11-20 19:00:00');
$add(400,10,'advertising at $450.','2026-11-20 19:00:00','{"skip_brain_archive":true}');
$add(402,10,'advertising at $450.','2026-11-20 19:00:00','invalid json');
$add(401,10,'advertising at $450.');$db->exec('DELETE FROM chat_messages WHERE id=401');
$db->exec("INSERT INTO research_projects_v2060 VALUES (1,'deafefab-1a3b-49d2-a102-233124fde111','North Mountain',1,NULL,NULL)");
$db->exec("INSERT INTO chat_knowledge_context_r6 VALUES (1,'system','cloud:10','{\"mode\":\"project\",\"project_id\":\"deafefab-1a3b-49d2-a102-233124fde111\"}')");
$db->exec("INSERT INTO artist_transcript_folders_v177(id,created_by_user_id,folder_name,sort_order) VALUES (1,1,'North Mountain',0),(2,2,'Private folder',0)");
$user=['id'=>1];$s=vp3_chat_recall_scope_v1($db,$user,0,11);$zone=new DateTimeZone('America/Phoenix');
$now=new DateTimeImmutable('2026-12-09 10:00',$zone);$f=vp3_chat_recall_question_v1('What did we decide about the advertising last month?',$now);
$rows=vp3_chat_recall_posts_v1($db,$s,$f,$zone);
ok($f===['project'=>'','topic'=>'advertising','from'=>'2026-11-01','through'=>'2026-11-30'],'natural-language topic and account calendar month');
ok(array_column($rows,'id')===[1],'post beyond 160 newer messages, scoped to live private owner and Agent, excludes deleted and omitted records');
ok($rows[0]['url']==='/vp3/chat.php?agent=system&conversation_id=10&message_id=1','exact Chat source destination');
ok(array_column(vp3_chat_recall_posts_v1($db,$s,['project'=>'North Mountain','through'=>'2026-11-30'],$zone),'id')===[2,1],'real project association and inclusive local end-of-day boundary');
ok(array_column(vp3_chat_recall_posts_v1($db,$s,['project'=>'Older plans','topic'=>'second camera'],$zone),'id')===[2],'named conversation project plus topic terms');
ok(!vp3_chat_recall_posts_v1($db,$s,['topic'=>'%'],$zone),'literal wildcard and no accidental whole-archive matches');
ok(!vp3_chat_recall_posts_v1($db,$s,[],$zone),'empty filters do not load archive');
$f=['topic'=>'Routine'];$p=vp3_chat_recall_posts_v1($db,$s,$f,$zone);$o=$p[19];$p2=vp3_chat_recall_posts_v1($db,$s,$f,$zone,$o['created_at'].'|'.$o['archive_id']);
ok(count($p)===21&&count($p2)===21&&!array_intersect(array_column(array_slice($p,0,20),'id'),array_column($p2,'id')),'stable paging even for identical timestamps');
denied(fn()=>vp3_chat_recall_filters_v1(['from'=>'2026-02-30']),422,'invalid date rejected');
$tool=vp3_chat_recall_tool_v1($db,$user,0,11,'/recall advertising');
ok($tool['handled']&&$tool['sources'][0]['url']===$rows[0]['url']&&str_contains($tool['actions'][0]['url'],'chat-recall.php'),'real Chat tool returns exact citations and filing control');
$mixed=vp3_chat_recall_question_v1('Find my chats about inventory in the North Mountain project last month',$now);
ok($mixed['project']==='North Mountain'&&$mixed['topic']==='inventory','combined natural project, topic and date filters');
ok(vp3_chat_recall_question_v1('/recall inventory',$now)['topic']==='inventory','literal topic prefix retained');
$projectScope=vp3_chat_recall_scope_v1($db,$user,0,10);
ok(!vp3_chat_recall_posts_v1($db,$projectScope,['topic'=>'routine'],$zone),'project-scoped Chat cannot read other projects');
$here=vp3_chat_recall_question_v1('Save this decision',$now);
ok(isset($here['here'])&&array_column(vp3_chat_recall_posts_v1($db,$projectScope,$here,$zone),'id')===[3,2,1],'filing this decision opens evidence from current conversation');
$current=vp3_chat_recall_posts_v1($db,$projectScope,['topic'=>'camera'],$zone);
$summaryPosts=vp3_chat_recall_selection_v1($db,$projectScope,[$rows[0]['id'].'.'.$rows[0]['revision'],$current[0]['id'].'.'.$current[0]['revision']],$zone);
$tokens=array_map(static fn($p)=>$p['id'].'.'.$p['revision'],$summaryPosts);
$summary=vp3_chat_recall_save_v1($db,$user,0,10,$tokens,$zone,'summary',1,'North Mountain summary',vp3_chat_recall_draft_v1($summaryPosts,'summary'));
$content=$db->query("SELECT content_text FROM knowledge_items WHERE id=$summary")->fetchColumn();
ok(array_keys(personal_knowledge_chat_citations_v1($content))===array_column($summaryPosts,'url'),'project summary keeps distinct chronological citations');
$db->exec("INSERT INTO chat_knowledge_context_r6 VALUES (1,'system','cloud:11','{\"mode\":\"off\"}')");
denied(fn()=>vp3_chat_recall_scope_v1($db,$user,0,11),403,'disabled Knowledge blocks standalone search');
$db->exec("DELETE FROM chat_knowledge_context_r6 WHERE context_key='cloud:11'");
$post=$rows[0];$select=[$post['id'].'.'.$post['revision']];$draft=vp3_chat_recall_draft_v1([$post],'decision');
ok($draft==='We decided to cap advertising at $450. [1]','extractive decision draft from source');
$save=fn($folder=1,$new='')=>vp3_chat_recall_save_v1($db,$user,0,11,$select,$zone,'decision',$folder,'Budget decision',$draft,$new);
$id=$save();ok($id===$save(),'retried save returns the original note');
$note=$db->query("SELECT * FROM knowledge_items WHERE id=$id")->fetch();
ok((int)$note['folder_id']===1&&$note['visibility']==='private'&&(int)$note['is_published']===0&&$note['knowledge_scope']==='personal','canonical note in the correct private folder');
ok(array_keys(personal_knowledge_chat_citations_v1($note['content_text']))===[$post['url']]&&(bool)$db->query("SELECT chunk_text FROM knowledge_chunks WHERE knowledge_id=$id")->fetchColumn(),'clickable canonical citation and searchable Knowledge chunks');
denied(fn()=>$save(2),403,'foreign destination denied');
$new=$save(0,'New project');ok($new===$save(0,'New project')&&$new!==$id,'explicit new folder and retry');
$participant=5;denied(fn()=>$save(),403,'participant cannot file owner archive');$participant=null;
$allow=false;denied(fn()=>$save(),403,'permission rechecked at save');$allow=true;
$db->exec("UPDATE chat_messages SET message='Changed' WHERE id=1");denied(fn()=>$save(),409,'stale evidence rejected even on a retry');
ok(!$db->inTransaction(),'failed save rolls back');
echo 'CHAT_ARCHIVE_RECALL=PASS ('.$checks.' checks; '.$db->getAttribute(PDO::ATTR_DRIVER_NAME).")\n";
