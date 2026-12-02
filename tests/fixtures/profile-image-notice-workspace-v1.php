<?php
declare(strict_types=1);

/** Isolated external image I/O; the request, workflow, files and owner reads are real. */
if(!function_exists('ai_provider_api_key')){function ai_provider_api_key(string $provider):string{return 'fixture-image-key';}}
if(!function_exists('ai_provider_enabled')){function ai_provider_enabled(string $provider):bool{return true;}}
if(!function_exists('subscription_has_entitlement')){function subscription_has_entitlement(...$args):bool{return true;}}
if(!function_exists('subscription_ai_preflight')){function subscription_ai_preflight(...$args):array{return ['reservation_id'=>23,'max_output_tokens'=>16000];}}
if(!function_exists('subscription_ai_commit_usage')){function subscription_ai_commit_usage(...$args):void{}}
if(!function_exists('subscription_ai_release_reservation')){function subscription_ai_release_reservation(int $id):void{}}

function pwin_png(int $size,int $variant):string
{
    $chunk=static fn(string $kind,string $data):string=>pack('N',strlen($data)).$kind.$data.pack('N',crc32($kind.$data));
    $pixels='';
    for($y=0;$y<$size;$y++){
        $pixels.="\0";
        for($x=0;$x<$size;$x++){
            $circle=(($x-$size*.5)/($size*.29))**2+(($y-$size*.43)/($size*.29))**2<1;
            $band=$y>$size*.7&&$x>$size*.15&&$x<$size*.85;
            $r=$circle?232:($band?103:45+$variant*12+(int)($y/$size*38));
            $g=$circle?174:($band?119:95+(int)($x/$size*46));
            $b=$circle?100:($band?172:155+$variant*9);
            $pixels.=chr($r).chr($g).chr($b)."\xff";
        }
    }
    return "\x89PNG\r\n\x1a\n".$chunk('IHDR',pack('NNCCCCC',$size,$size,8,6,0,0,0)).$chunk('IDAT',gzcompress($pixels)).$chunk('IEND','');
}

function pwin_transport(string $endpoint,array $body,string $key):array
{
    $GLOBALS['pwinProviderCalls']=($GLOBALS['pwinProviderCalls']??0)+1;
    return ['data'=>[['b64_json'=>base64_encode(pwin_png(1024,3))]],'usage'=>['input_tokens'=>50,'output_tokens'=>500,'total_tokens'=>550]];
}

/** Add one canonical completed request without resetting the surrounding workspace. */
function pwin_seed(PDO $pdo):array
{
    require_once dirname(__DIR__,2).'/includes/profile-image-edit-v1.php';
    $pdo->exec("CREATE TABLE IF NOT EXISTS user_media_assets(id INTEGER PRIMARY KEY,user_id INTEGER,media_type VARCHAR(20),title VARCHAR(190),mime_type VARCHAR(80),file_path TEXT,file_size INTEGER,source VARCHAR(60),updated_at DATETIME)");
    foreach(['file_size'=>'INTEGER NOT NULL DEFAULT 0','source'=>"VARCHAR(60) NOT NULL DEFAULT 'upload'",'updated_at'=>'DATETIME NULL'] as $column=>$definition)
        profile_specialist_fixture_column_v1($pdo,'user_media_assets',$column,$definition);
    vp3_media_collections_install_v1($pdo);vp3_profile_image_catalog_install_v1($pdo);vp3_profile_image_edit_install_v1($pdo);
    foreach(['input_content'=>'BLOB NULL','provider_started_at'=>'DATETIME NULL','usage_json'=>'TEXT NULL'] as $column=>$definition)
        profile_specialist_fixture_column_v1($pdo,'profile_image_edits_v1',$column,$definition);
    $collection=vp3_media_collection_create_v1($pdo,1,'Warm studio references')['id'];$refs=[];
    foreach([193001=>'Sunlit shapes',193002=>'Soft <b>blue</b> palette'] as $id=>$title){
        $bytes=pwin_png(192,$id===193001?1:2);$path=media_studio_ensure_user_root(1).'/notice-reference-'.$id.'.png';file_put_contents($path,$bytes);
        profile_analytics_period_fixture_row_v1($pdo,'user_media_assets',['id'=>$id,'user_id'=>1,'media_type'=>'photo','title'=>$title,'mime_type'=>'image/png',
            'file_path'=>'private/user-media/1/notice-reference-'.$id.'.png','file_size'=>strlen($bytes),'source'=>'upload','updated_at'=>'2026-11-28 00:00:00']);
        vp3_media_collection_set_asset_v1($pdo,1,$collection,$id,true);$refs[]=['asset_id'=>$id,'price_override_cents'=>null];
    }
    vp3_profile_image_catalog_save_v1($pdo,pa3_owner(),['action'=>'save_catalog','collection_id'=>$collection,'expected_revision'=>0,'approved'=>true,
        'style_instructions'=>'Use soft color shapes.','default_price_cents'=>0,'references'=>$refs]);
    $settings=vp3_profile_image_catalog_settings_v1($pdo,1);
    vp3_profile_image_catalog_save_v1($pdo,pa3_owner(),['action'=>'save_settings','expected_revision'=>$settings['revision'],
        'settings'=>['enabled'=>true,'daily_limit'=>10,'visitor_daily_limit'=>3]]);
    $GLOBALS['pa3Now']=(int)floor(microtime(true)*1000);pfs_clock();$GLOBALS['pwinProviderCalls']=0;
    // Canonical image timestamps use real UTC. Keep the controlled handoff/SQL
    // clock aligned through admission and publication, even on a slower runner.
    $observer=$pdo->afterSql;
    $pdo->afterSql=static function(string $sql,PA3PDO $connection)use($observer):void{
        $GLOBALS['pa3Now']=(int)floor(microtime(true)*1000);if($observer)$observer($sql,$connection);
    };
    try{
        $context=pa3_context(2,'7');$prompt='Please use these references for a warm cover. Keep <img src=x onerror="window.imageNoticeAttack=true"> as literal lettering.';
        $intent=vp3_profile_image_edit_intent_v1(['catalog_id'=>$collection,'catalog_revision'=>1],vp3_profile_image_edit_raster_v1(pwin_png(192,0),'visitor-photo.png'));
        $receipt=vp3_profile_agent_public_message_service_v110($pdo,$context,$prompt,0,['async'=>true,'chat_mode'=>'agent',
            'client_request_id'=>str_repeat('e',32),'image_edit'=>$intent]);
        $dispatch=vp3_profile_handoff_dispatch_pa3($pdo,(int)$receipt['handoff']['turn_id'],'pwin_transport');
        $row=vp3_profile_image_edit_row_v1($pdo,(int)$receipt['visitor_message_id']);
        if(($row['state']??null)!=='completed'||(int)$row['result_message_id']<1||$GLOBALS['pwinProviderCalls']!==1)
            throw new RuntimeException('The real fixture image workflow did not complete exactly once: '.json_encode([
                'state'=>$row['state']??null,'error'=>$row['error_code']??null,'provider_calls'=>$GLOBALS['pwinProviderCalls'],
                'dispatch_reason'=>$dispatch['reason']??null,'turn_state'=>$dispatch['turn']['state']??null],JSON_THROW_ON_ERROR));
    }finally{$pdo->afterSql=$observer;}
    pa3_login(1);
    return ['conversation_id'=>(int)$row['conversation_id'],'request_id'=>$row['request_id'],'turn_id'=>(int)$row['turn_id'],
        'visitor_message_id'=>(int)$row['visitor_message_id'],'result_message_id'=>(int)$row['result_message_id'],
        'reference_ids'=>array_column($refs,'asset_id'),'collection_id'=>$collection,'prompt'=>$prompt,'provider_calls'=>$GLOBALS['pwinProviderCalls']];
}
