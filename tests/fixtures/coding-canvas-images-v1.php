<?php
declare(strict_types=1);

require_once __DIR__.'/cloud-mission-isolated-mysql-v1.php';
if(getenv('VP3_CLOUD_SCHEDULE_DSN')){
    putenv('VP3_IMAGE_TEST_DSN='.getenv('VP3_CLOUD_SCHEDULE_DSN'));
    putenv('VP3_IMAGE_TEST_USER='.getenv('VP3_CLOUD_SCHEDULE_USER'));
    putenv('VP3_IMAGE_TEST_PASSWORD='.getenv('VP3_CLOUD_SCHEDULE_PASSWORD'));
}
if(!defined('STONEFELLOW_ROOT'))define('STONEFELLOW_ROOT',getenv('VP3_CANVAS_IMAGES_ROOT')?:sys_get_temp_dir().'/vp3-canvas-images-'.bin2hex(random_bytes(5)));
require_once __DIR__.'/image-generation-v1.php';
require_once dirname(__DIR__,2).'/includes/coding-canvas-images-v1.php';
if(!function_exists('personal_knowledge_available')){function personal_knowledge_available(array $user): bool{return personal_capability_has_v242('personal_knowledge.access',$user);}}
$GLOBALS['initiativeScreenAccess']=true;
if(!table_exists('knowledge_items')){
    $mysql=$pdo->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql';
    $folder=$mysql?'BIGINT UNSIGNED PRIMARY KEY AUTO_INCREMENT':'INTEGER PRIMARY KEY';
    $item=$mysql?'INT UNSIGNED PRIMARY KEY AUTO_INCREMENT':'INTEGER PRIMARY KEY';
    $pdo->exec("CREATE TABLE settings(setting_key VARCHAR(190) PRIMARY KEY,setting_value TEXT);
        CREATE TABLE artist_transcript_folders_v177(id $folder,created_by_user_id INT,folder_name VARCHAR(80),sort_order INT,
            created_at DATETIME DEFAULT CURRENT_TIMESTAMP,updated_at DATETIME DEFAULT CURRENT_TIMESTAMP);
        CREATE TABLE knowledge_items(id $item,title VARCHAR(190),description TEXT,file_name VARCHAR(190),file_type VARCHAR(60),
            mime_type VARCHAR(80),file_size INT,content_text TEXT,visibility VARCHAR(20),is_published INT,created_by_user_id INT,
            knowledge_scope VARCHAR(20),folder_id BIGINT,updated_at DATETIME DEFAULT CURRENT_TIMESTAMP);
        CREATE TABLE ai_execution_ledger(id $item,user_id INT,agent_id INT,conversation_id INT,run_id BIGINT,
            trace_id TEXT,source TEXT,provider TEXT,model TEXT,created_at DATETIME,input_tokens INT,output_tokens INT,total_tokens INT,
            latency_ms INT,estimated_cost_micros INT,cost_rate_source TEXT,cloud_ledger_id INT,cloud_tokens_charged INT DEFAULT 0,failure_class TEXT);
        CREATE TABLE ai_token_reservations(id INTEGER PRIMARY KEY,user_id INTEGER)");
    vp3_ai_service_usage_ensure_schema_v1($pdo);vp3_coding_canvas_schema_v1($pdo);vp3_image_schema_v1($pdo);
}
function canvas_images_fixture_app(bool $active=true,int $agent=7,int $chat=11): array
{
    $pdo=db();$user=['id'=>1,'is_active'=>1];$id=agent_event_uuid_v1920();
    $view=vp3_coding_canvas_save_draft_v1($pdo,$user,$agent,$chat,$id,'Canvas image lab',[
        'html'=>'<h1>Image lab</h1><button id="generate">Generate image</button><div id="image"></div>',
        'css'=>'','js'=>''],[]);
    if($active){
        $view=vp3_coding_canvas_mark_tested_v1($pdo,$user,$agent,$id,1,$view['state']['revision']);
        $view=vp3_coding_canvas_activate_v1($pdo,$user,$agent,$id,1,null);
    }
    return $view;
}
function canvas_images_fixture_settings(array $app,array $changes=[]): array
{
    $pdo=db();$settings=vp3_coding_canvas_images_settings_v1($pdo,$app['canvas'],$app['revision']);
    return vp3_coding_canvas_images_settings_save_v1($pdo,['id'=>1,'is_active'=>1],(int)$app['canvas']['agent_id'],
        (int)$app['canvas']['conversation_id'],$app['canvas']['id'],$app['revision']['id'],$settings['revision_token'],
        array_replace(['enabled'=>true,'phone_enabled'=>false,'daily_limit'=>5],$changes));
}
