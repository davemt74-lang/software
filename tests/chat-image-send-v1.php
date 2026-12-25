<?php
declare(strict_types=1);
require __DIR__.'/fixtures/cloud-mission-isolated-mysql-v1.php';
if(getenv('VP3_CLOUD_SCHEDULE_DSN')){
    putenv('VP3_IMAGE_TEST_DSN='.getenv('VP3_CLOUD_SCHEDULE_DSN'));
    putenv('VP3_IMAGE_TEST_USER='.getenv('VP3_CLOUD_SCHEDULE_USER'));
    putenv('VP3_IMAGE_TEST_PASSWORD='.getenv('VP3_CLOUD_SCHEDULE_PASSWORD'));
}
define('STONEFELLOW_ROOT',sys_get_temp_dir().'/vp3-speed-image-'.bin2hex(random_bytes(5)));
require_once dirname(__DIR__).'/includes/ai-settings.php';
require __DIR__.'/fixtures/image-generation-v1.php';
require_once dirname(__DIR__).'/includes/ai-runtime-v100.php';
require_once dirname(__DIR__).'/includes/ai-gateway-v031.php';
require_once dirname(__DIR__).'/includes/agent-brain-v82.php';
require_once dirname(__DIR__).'/includes/cognitive-runtime-v500.php';
require_once dirname(__DIR__).'/includes/agent-chat-runtime-v2160.php';
if($pdo->getAttribute(PDO::ATTR_DRIVER_NAME)==='sqlite')$pdo->sqliteCreateFunction('NOW',static fn()=>date('Y-m-d H:i:s'));
$pdo->exec('ALTER TABLE chat_conversations ADD COLUMN updated_at DATETIME');
require_once dirname(__DIR__).'/includes/agent-compute-v020.php';
require_once dirname(__DIR__).'/includes/agent-compute-v023.php';
require_once dirname(__DIR__).'/includes/agent-runtime-routing-v420.php';
require_once dirname(__DIR__).'/includes/homeserver-vp3.php';
require_once dirname(__DIR__).'/includes/homeserver-agent-v018.php';
require_once dirname(__DIR__).'/includes/homeserver-capabilities-v024.php';
require_once dirname(__DIR__).'/includes/homeserver-scope-v026.php';
require_once dirname(__DIR__).'/includes/homeserver-https-relay-v1300.php';
try{
    if($pdo->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql'){agent_compute_v020_ensure_schema($pdo);agent_compute_v023_ensure_schema($pdo);homeserver_vp3_ensure_schema($pdo);}
    else{
        $pdo->exec("CREATE TABLE agent_compute_preferences(user_id INTEGER PRIMARY KEY,preference TEXT);
            CREATE TABLE agent_compute_overrides(user_id INTEGER,agent_id INTEGER,preference TEXT,PRIMARY KEY(user_id,agent_id));
            CREATE TABLE homeserver_connections(user_id INTEGER PRIMARY KEY,device_id TEXT,relay_token_enc TEXT,homeserver_token_enc TEXT,
                pending_request_id TEXT,pending_claim_token_enc TEXT,pending_code TEXT,status TEXT,installed_version TEXT,last_seen_at TEXT,
                last_checked_at TEXT,last_error TEXT,capabilities_json TEXT,created_at TEXT,updated_at TEXT);
            CREATE TABLE homeserver_releases(id INTEGER PRIMARY KEY,version TEXT,channel TEXT,release_notes TEXT,
                portable_name TEXT,portable_path TEXT,portable_sha256 TEXT,portable_size INTEGER,installer_name TEXT,installer_path TEXT,
                installer_sha256 TEXT,installer_size INTEGER,is_published INTEGER,is_latest INTEGER,created_by_user_id INTEGER,
                published_at TEXT,created_at TEXT,updated_at TEXT)");
    }
    $pdo->exec("INSERT INTO agent_compute_preferences(user_id,preference) VALUES(1,'vp3_cloud')");
    if(!is_dir(ai_private_dir()))mkdir(ai_private_dir(),0700,true);
    file_put_contents(ai_master_key_file(),'<?php return '.var_export(base64_encode(random_bytes(32)),true).';');
    $GLOBALS['imageSettings']=['ai_openai_enabled'=>'1','ai_openai_api_key'=>ai_encrypt_secret('fixture-image-secret')];
    $owner=['id'=>1,'is_active'=>1];$principal=['kind'=>'user_agent','owner_user_id'=>1,'agent_id'=>7,'display_name'=>'Agent'];
    $agent=['id'=>7,'owner_user_id'=>1,'display_name'=>'Agent','is_active'=>1];
    function chat_photo(string $bytes,string $name,int $owner=1): int {
        $path=media_studio_ensure_user_root($owner).'/'.$name.'.png';file_put_contents($path,$bytes);
        db()->prepare("INSERT INTO user_media_assets(user_id,media_type,title,mime_type,file_path,file_size,duration_seconds,source,metadata_json,created_at,updated_at) VALUES(?,'photo',?,'image/png',?,?,0,'upload','{}',UTC_TIMESTAMP(),UTC_TIMESTAMP())")
            ->execute([$owner,$name,'private/user-media/'.$owner.'/'.$name.'.png',strlen($bytes)]);return (int)db()->lastInsertId();
    }
    function chat_image_provider(string $url,array $body,string $key): array {
        $GLOBALS['calls'][]=[$url,$body];return image_fixture_response_v1($body['size'],$body['n']);
    }

    function verify_image(bool $ok,string $label): void {
        if(!$ok)throw new RuntimeException($label);
        echo "PASS $label\n";
    }
    $calls=[];
    $send=static function(string $query,array $options=[])use($pdo,$owner,$agent,$principal):array{
        return vp3_agent_chat_send_v2160($pdo,$owner,$agent,$principal,$options+[
            'action'=>'send','conversation_id'=>11,'input_mode'=>'text','message'=>$query,
        ],true,allowConnectedSites:true);
    };
    $photos=image_fixture_response_v1('1024x1024',2)['data'];
    $ids=[chat_photo(base64_decode($photos[1]['b64_json']),'second'),chat_photo(base64_decode($photos[0]['b64_json']),'first')];
    $revisions=array_column(vp3_image_references_validate_v1($pdo,$owner,$principal,['conversation_id'=>11],$ids),'revision');
    $multi=['image_reference_asset_ids'=>$ids,'image_reference_revisions'=>$revisions];
    foreach([
        ['Create an image of three red cats',[],[],1],
        ['Design a square album cover for Night Shift with a neon skyline',[],[],1],
        ['Generate a logo for a coffee shop',[],[],1],
        ['Make a cinematic poster of two astronauts',[],[],1],
        ['Can you design a t-shirt graphic featuring a cat?',[],[],1],
        ['Make the background blue',['image_reference_asset_id'=>$ids[0]],[$photos[1]],1],
        ['Use this image as a reference and generate an album cover for Moonrise',['image_reference_asset_id'=>$ids[1]],[$photos[0]],1],
        ['Generate an image using the reference images. Keep the same face.',$multi,array_reverse($photos),1],
        ['Using these two photos, create three landscape posters for Night Shift',$multi,array_reverse($photos),3],
    ] as [$query,$options,$expected,$count]){
        $before=count($calls);
        $start=hrtime(true);
        $response=$send($query,$options);
        $ms=(hrtime(true)-$start)/1e6;
        $r=$response['tool_receipt']??[];
        $jobs=$response['canvas_media']['generation_ids']??[];
        verify_image(($r['capability']??'')==='images.generate'&&$r['status']==='completed'&&$r['operation']==='queue'
            &&count($jobs)===1&&count($calls)===$before,sprintf('Chat saved one job before inference in %.1f ms for %s',$ms,$query));
        $stmt=$pdo->prepare("SELECT context_json FROM chat_messages WHERE id=? AND conversation_id=11 AND role='assistant'");
        $stmt->execute([$response['assistant_message_id']]);
        $context=json_decode($stmt->fetchColumn(),true);
        verify_image(($context['canvas_media']['generation_ids']??[])===$jobs,'Reload binds the same job');
        $row=vp3_image_row_v1($pdo,$owner,$jobs[0]);
        $view=vp3_image_tick_v1($pdo,$owner,$row,'chat_image_provider');
        [$url,$payload]=$calls[$before];
        verify_image($view['status']==='completed'&&$payload['n']===$count&&str_ends_with($url,$expected?'/images/edits':'/images/generations')
            &&($payload['images']??[])===array_map(static fn($p)=>['image_url'=>'data:image/png;base64,'.$p['b64_json']],$expected),
            'Worker completed with the exact output count, route and ordered photo bytes');
        vp3_image_tick_v1($pdo,$owner,vp3_image_row_v1($pdo,$owner,$jobs[0]),'chat_image_provider');
        verify_image(count($calls)===$before+1,'Worker replay incurred no second provider invocation');
    }
    $before=count($calls);
    $jobs=static fn()=>(int)db()->query('SELECT COUNT(*) FROM agent_image_generations_v1')->fetchColumn();
    $total=$jobs();
    $missing=$send('Using these photos, generate a logo for a coffee shop');
    verify_image(($missing['tool_receipt']['status']??'')==='clarification_required'&&str_contains($missing['answer'],'Attach'),'Missing photos are requested explicitly');
    try{
        $send('Create an image based on the attached photos',['image_reference_revisions'=>array_fill(0,2,str_repeat('0',64))]+$multi);
        throw new RuntimeException('Invalid reference revision accepted');
    }catch(DomainException $e){verify_image($e->getCode()===409,'Reference revision changed before submission');}
    $GLOBALS['imageSettings']['ai_openai_enabled']='0';
    $blocked=$send('Design a poster for the local school play');
    verify_image(($blocked['tool_receipt']['status']??'')==='blocked'&&!isset($blocked['canvas_media']['generation_ids'])
        &&$jobs()===$total&&count($calls)===$before,'Provider setup, missing photos and stale selections cannot create phantom jobs');
    echo 'CHAT_IMAGE_SEND=PASS ('.$pdo->getAttribute(PDO::ATTR_DRIVER_NAME).")\n";
}finally{
    if(is_dir(STONEFELLOW_ROOT)){
        foreach(new RecursiveIteratorIterator(new RecursiveDirectoryIterator(STONEFELLOW_ROOT,FilesystemIterator::SKIP_DOTS),RecursiveIteratorIterator::CHILD_FIRST) as $file){if($file->isDir())rmdir($file->getPathname());else unlink($file->getPathname());}
        rmdir(STONEFELLOW_ROOT);
    }
}
