<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli'||!in_array($argc,[2,3],true))exit(1);
$root=$argv[1];
require $root.'/includes/bootstrap.php';
require_once $root.'/includes/phone-agent-workspace-v1.php';
require_once $root.'/includes/coding-canvas-store-v1.php';
$pdo=db();
$pdo->exec(file_get_contents(__DIR__.'/phone-camera-chat-shell.sql'));
$pdo->exec('DROP TABLE knowledge_items');
$pdo->exec("    CREATE TABLE artist_transcript_folders_v177(id INTEGER PRIMARY KEY,created_by_user_id INTEGER,folder_name TEXT,sort_order INTEGER DEFAULT 0,created_at TEXT DEFAULT CURRENT_TIMESTAMP,updated_at TEXT DEFAULT CURRENT_TIMESTAMP,UNIQUE(created_by_user_id,folder_name));
    CREATE TABLE knowledge_items(id INTEGER PRIMARY KEY,title TEXT,description TEXT,file_name TEXT,file_path TEXT,track_id INTEGER,file_type TEXT,mime_type TEXT,file_size INTEGER,content_text TEXT,visibility TEXT,is_published INTEGER,created_by_user_id INTEGER,knowledge_scope TEXT,folder_id INTEGER,created_at TEXT DEFAULT CURRENT_TIMESTAMP,updated_at TEXT DEFAULT CURRENT_TIMESTAMP)");
$pdo->exec("CREATE TABLE agent_workflow_runs(id INTEGER PRIMARY KEY,owner_user_id INTEGER,agent_id INTEGER,source_kind TEXT,goal TEXT,status TEXT)");
vp3_phone_agent_workspace_install_v1($pdo);vp3_coding_canvas_schema_v1($pdo);
$owner=$pdo->query('SELECT * FROM users WHERE id=1')->fetch(PDO::FETCH_ASSOC);
$canvas='10000000-0000-4000-8000-000000000001';
$first=vp3_coding_canvas_save_draft_v1($pdo,$owner,0,8,$canvas,'Phone checklist',[
    'html'=>'<h1>Phone checklist</h1><p id="result">Private saved canvas arrived.</p>','css'=>'body{font-family:system-ui}','js'=>''],[]);
if(($argv[2]??'')==='with-draft'){
    vp3_coding_canvas_mark_tested_v1($pdo,$owner,0,$canvas,1,$first['state']['revision']);
    vp3_coding_canvas_activate_v1($pdo,$owner,0,$canvas,1,null);
    $second=vp3_coding_canvas_save_draft_v1($pdo,$owner,0,8,$canvas,'Phone checklist',[
        'html'=>'<h1>Phone checklist</h1><p>Reviewed second version arrived.</p>','css'=>'','js'=>''],[],0,null,1);
    vp3_coding_canvas_mark_tested_v1($pdo,$owner,0,$canvas,2,$second['state']['revision']);
}
echo json_encode(['canvas_id'=>$canvas,'revision'=>1,'conversation_id'=>8],JSON_THROW_ON_ERROR);
