<?php
declare(strict_types=1);
require __DIR__.'/fixtures/coding-canvas-images-v1.php';
$owner=['id'=>1,'is_active'=>1];$checks=0;$calls=0;
function check(bool $ok,string $label): void{if(!$ok)throw new RuntimeException($label);$GLOBALS['checks']++;echo "PASS $label\n";}
function denied(int $code,callable $fn,string $label): void{
    try{$fn();}catch(Throwable $e){if($e instanceof PDOException||$e->getCode()!==$code)throw $e;check(true,$label);return;}
    throw new RuntimeException('Expected denial: '.$label);
}
function generate(array $app,array $grant,string $trigger='event',string $key='scene-1',array $extra=[]): array{
    return vp3_coding_canvas_images_generate_v1(db(),$GLOBALS['owner'],(int)$app['canvas']['agent_id'],(int)$app['canvas']['conversation_id'],
        $app['canvas']['id'],$app['revision']['id'],$grant['revision_token'],agent_event_uuid_v1920(),
        $extra+['prompt'=>'A flowering cactus','automatic'=>['trigger'=>$trigger,'key'=>$key]]);
}
function complete(array $app,array $grant,array $job,?callable $transport=null): array{
    return vp3_coding_canvas_images_view_v1(db(),$GLOBALS['owner'],(int)$app['canvas']['agent_id'],(int)$app['canvas']['conversation_id'],
        $app['canvas']['id'],$app['revision']['id'],$grant['revision_token'],$job['id'],true,$transport??function($url,$body,$key){
            $GLOBALS['calls']++;return image_fixture_response_v1($body['size']);
        });
}
if(($argv[1]??'')==='--race'){
    $app=vp3_coding_canvas_read_v1($pdo,$owner,7,$argv[2],1);
    $grant=vp3_coding_canvas_images_settings_v1($pdo,$app['canvas'],$app['revision']);
    echo generate($app,$grant,'event','shared-race')['id'];exit;
}
try{
    // The released manual-only tables must upgrade without changing consent or historical identity.
    $legacy=new PDO('sqlite::memory:',null,null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
    $legacy->exec("CREATE TABLE vp3_coding_canvases_v1(id CHAR(36) PRIMARY KEY);
        CREATE TABLE vp3_coding_canvas_image_permissions_v1(canvas_id CHAR(36) PRIMARY KEY,owner_user_id BIGINT,agent_id BIGINT,conversation_id BIGINT,
            settings_version BIGINT,grant_generation BIGINT,enabled INTEGER,phone_enabled INTEGER,daily_limit INTEGER,revision INTEGER,source_hash CHAR(64),updated_at VARCHAR(32));
        CREATE TABLE vp3_coding_canvas_image_requests_v1(request_key CHAR(64) PRIMARY KEY,canvas_id CHAR(36),owner_user_id BIGINT,agent_id BIGINT,
            conversation_id BIGINT,revision INTEGER,source_hash CHAR(64),grant_generation BIGINT,request_id CHAR(36),generation_id CHAR(36) UNIQUE,
            plan_hash CHAR(64),actor_json TEXT,output_asset_id BIGINT,output_hash CHAR(64),created_at VARCHAR(32));
        INSERT INTO vp3_coding_canvases_v1 VALUES('legacy');
        INSERT INTO vp3_coding_canvas_image_permissions_v1 VALUES('legacy',1,7,11,4,3,1,1,8,1,'source','2026-11-28 10:00:00');
        INSERT INTO vp3_coding_canvas_image_requests_v1 VALUES('old-key','legacy',1,7,11,1,'source',3,'request','generation','plan',NULL,42,'pixels','2026-11-28 10:00:00')");
    $before=$legacy->query('SELECT total_changes()')->fetchColumn();
    check(!vp3_coding_canvas_images_ready_v1($legacy)&&$legacy->query('SELECT total_changes()')->fetchColumn()===$before,'Legacy readiness is read-only and requires the automatic-permission migration');
    vp3_coding_canvas_images_schema_v1($legacy);vp3_coding_canvas_images_schema_v1($legacy);
    $saved=$legacy->query('SELECT * FROM vp3_coding_canvas_image_permissions_v1')->fetch(PDO::FETCH_ASSOC);
    check(vp3_coding_canvas_images_ready_v1($legacy)&&$saved['automatic_triggers_json']===null&&(int)$saved['timer_interval_seconds']===900
        &&(int)$saved['enabled']===1&&(int)$saved['settings_version']===4&&(int)$saved['grant_generation']===3,'Repeated migration preserves manual and phone consent without enabling automation');
    $old=$legacy->query('SELECT * FROM vp3_coding_canvas_image_requests_v1')->fetch(PDO::FETCH_ASSOC);
    check($old['trigger_kind']==='manual'&&$old['event_key_hash']===null&&(int)$old['output_asset_id']===42&&$old['output_hash']==='pixels','Migration preserves old request, asset and receipt identities');
    $app=canvas_images_fixture_app();$id=$app['canvas']['id'];$grant=canvas_images_fixture_settings($app,['daily_limit'=>12]);
    check($grant['automatic_triggers']===[]&&$grant['timer_interval_seconds']===900,'Previously enabled manual apps have no automatic trigger grant');
    denied(403,fn()=>generate($app,$grant),'App code cannot silently opt itself into automatic generation');
    foreach([['automatic_triggers'=>['all']],['automatic_triggers'=>['event','event']],['automatic_triggers'=>'event'],
        ['automatic_triggers'=>[new stdClass]],['timer_interval_seconds'=>0],['timer_interval_seconds'=>59],
        ['timer_interval_seconds'=>61],['timer_interval_seconds'=>'60'],['timer_interval_seconds'=>86460]] as $bad){
        denied(422,fn()=>canvas_images_fixture_settings($app,$bad),'Malformed automatic permissions cannot widen authority');
    }
    $grant=canvas_images_fixture_settings($app,['daily_limit'=>12,'automatic_triggers'=>['event','startup'],'timer_interval_seconds'=>60]);
    check($grant['automatic_triggers']===['startup','event'],'Only the explicitly selected triggers are enabled in canonical order');
    denied(403,fn()=>generate($app,$grant,'timer'),'An allowed event cannot confer timer authority');
    foreach([null,[],['trigger'=>'event'],['trigger'=>'event','key'=>''],['trigger'=>'event','key'=>'a b'],
        ['trigger'=>'event','key'=>str_repeat('a',161)],['trigger'=>'cron','key'=>'one'],['trigger'=>'event','key'=>'one','grant'=>true]] as $bad){
        denied(422,fn()=>generate($app,$grant,extra:['automatic'=>$bad]),'Automatic calls require a strict trigger and stable event key');
    }
    $first=generate($app,$grant,'startup','cover-v1');
    check($first['status']==='queued'&&$first['trigger']==='startup'&&$calls===0,'Startup code admits one canonical image without a click or provider call in admission');
    check(generate($app,$grant,'startup','cover-v1')['id']===$first['id'],'Separate tabs with different request UUIDs share the same automatic event');
    denied(409,fn()=>generate($app,$grant,'startup','cover-v1',['prompt'=>'A different picture']),'A stable event cannot change its already admitted image prompt');
    denied(409,fn()=>generate($app,$grant,'startup','another-cover'),'A different automatic event cannot borrow an active same-prompt image');
    denied(409,fn()=>vp3_coding_canvas_images_generate_v1($pdo,$owner,7,11,$id,1,$grant['revision_token'],agent_event_uuid_v1920(),['prompt'=>'A flowering cactus']),
        'A button request cannot borrow an active automatic image binding');
    $done=complete($app,$grant,$first);
    check($done['image_available']&&$calls===1,'Automatic code uses the existing verified provider, usage and private Media Library completion');
    check(generate($app,$grant,'startup','cover-v1')['id']===$first['id']&&$calls===1,'Reopening an app reuses its completed startup image without another charge');
    $row=$pdo->query("SELECT * FROM vp3_coding_canvas_image_requests_v1 WHERE trigger_kind='startup'")->fetch(PDO::FETCH_ASSOC);
    $config=json_decode(vp3_image_row_v1($pdo,$owner,$first['id'])['config_json'],true);
    check($row['event_key_hash']===hash('sha256','cover-v1')&&!str_contains(json_encode([$row,$config,$done]),'cover-v1'),'Only the logical event hash is stored or projected, never the raw key');
    $grant=canvas_images_fixture_settings($app,['daily_limit'=>12,'automatic_triggers'=>[]]);
    denied(403,fn()=>generate($app,$grant,'startup','cover-v1'),'Disabling a trigger also blocks replay through its automatic API');
    $grant=canvas_images_fixture_settings($app,['daily_limit'=>12,'automatic_triggers'=>['startup','event']]);
    check(generate($app,$grant,'startup','cover-v1')['id']===$first['id']&&$calls===1,'Permission toggles retain the original completed automatic identity');
    $event=generate($app,$grant,'event','scene-sensitive-2');
    $before=$calls;$grant=canvas_images_fixture_settings($app,['daily_limit'=>12,'automatic_triggers'=>['startup']]);
    vp3_image_tick_v1($pdo,$owner,vp3_image_row_v1($pdo,$owner,$event['id']),fn()=>throw new RuntimeException('Must not dispatch'));
    check($calls===$before,'Revoking an event trigger before dispatch spends no credits');
    $grant=canvas_images_fixture_settings($app,['daily_limit'=>12,'automatic_triggers'=>['startup','event']]);
    $recovered=generate($app,$grant,'event','scene-sensitive-2');complete($app,$grant,$recovered);
    check($recovered['id']===$event['id']&&$recovered['status']==='failed'&&$calls===$before,'Restoring a trigger never replays a failed or withdrawn paid identity');
    $late=generate($app,$grant,'event','late-scene');$assets=(int)$pdo->query('SELECT COUNT(*) FROM user_media_assets')->fetchColumn();$usage=count($GLOBALS['imageUsage']);
    denied(409,fn()=>complete($app,$grant,$late,function($url,$body,$key)use($app){
        $GLOBALS['calls']++;$result=image_fixture_response_v1($body['size']);
        canvas_images_fixture_settings($app,['daily_limit'=>12,'automatic_triggers'=>['startup']]);return $result;
    }),'A permission change while the provider runs withdraws the stale app host');
    check((int)$pdo->query('SELECT COUNT(*) FROM user_media_assets')->fetchColumn()===$assets
        &&count($GLOBALS['imageUsage'])===$usage+1,'Automatic revocation records actual paid usage and publishes no stale asset');
    $timerApp=canvas_images_fixture_app();$timerGrant=canvas_images_fixture_settings($timerApp,['daily_limit'=>5,'automatic_triggers'=>['timer'],'timer_interval_seconds'=>60]);
    $timer=generate($timerApp,$timerGrant,'timer','slot-1');complete($timerApp,$timerGrant,$timer);
    check(generate($timerApp,$timerGrant,'timer','slot-1')['id']===$timer['id'],'The same timer event recovers its original result even during cooldown');
    denied(429,fn()=>generate($timerApp,$timerGrant,'timer','slot-2'),'Different event keys cannot bypass the owner timer interval');
    $pdo->prepare('UPDATE vp3_coding_canvas_image_requests_v1 SET created_at=? WHERE generation_id=?')->execute([gmdate('Y-m-d H:i:s',time()-61),$timer['id']]);
    $next=generate($timerApp,$timerGrant,'timer','slot-2');complete($timerApp,$timerGrant,$next);
    check($next['id']!==$timer['id'],'A later permitted timer event can generate a new image');
    $timerGrant=canvas_images_fixture_settings($timerApp,['daily_limit'=>5,'automatic_triggers'=>[]]);
    $timerGrant=canvas_images_fixture_settings($timerApp,['daily_limit'=>5,'automatic_triggers'=>['timer']]);
    denied(429,fn()=>generate($timerApp,$timerGrant,'timer','slot-3'),'Grant toggles cannot reset the server timer interval');
    $limited=canvas_images_fixture_app();$limitGrant=canvas_images_fixture_settings($limited,['daily_limit'=>2,'automatic_triggers'=>['event']]);
    $one=generate($limited,$limitGrant);complete($limited,$limitGrant,$one);
    $two=vp3_coding_canvas_images_generate_v1($pdo,$owner,7,11,$limited['canvas']['id'],1,$limitGrant['revision_token'],agent_event_uuid_v1920(),['prompt'=>'A button image']);
    complete($limited,$limitGrant,$two);
    denied(429,fn()=>generate($limited,$limitGrant,'event','scene-3'),'Manual and automatic requests share the same rolling daily cap');
    check(generate($limited,$limitGrant)['id']===$one['id'],'Daily limits do not obstruct recovery of a known automatic image');
    $changed=vp3_coding_canvas_save_draft_v1($pdo,$owner,7,11,$id,'Changed app',['html'=>'<h1>New app</h1>','css'=>'','js'=>''],[],0,null,1);
    $changed=vp3_coding_canvas_mark_tested_v1($pdo,$owner,7,$id,2,$changed['state']['revision']);
    $changed=vp3_coding_canvas_activate_v1($pdo,$owner,7,$id,2,1);
    $changedGrant=canvas_images_fixture_settings($changed,['daily_limit'=>12]);
    check($changedGrant['automatic_triggers']===[],'A newly applied source version cannot inherit the old automatic grant');
    denied(403,fn()=>generate($changed,$changedGrant),'New code needs its own explicit automatic permission');
    $oldVersion=vp3_coding_canvas_read_v1($pdo,$owner,7,$id,1);
    vp3_coding_canvas_mark_tested_v1($pdo,$owner,7,$id,1,$oldVersion['state']['revision']);
    $restored=vp3_coding_canvas_activate_v1($pdo,$owner,7,$id,1,2);
    $restoredGrant=canvas_images_fixture_settings($restored,['daily_limit'=>12,'automatic_triggers'=>['startup']]);
    check(generate($restored,$restoredGrant,'startup','cover-v1')['id']===$first['id'],'Restoring an exact approved source reuses its existing automatic image');
    $off=canvas_images_fixture_settings($restored,['enabled'=>false,'daily_limit'=>12]);
    check($off['automatic_triggers']===[],'Turning off image generation also clears automatic consent');
    if($pdo->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql'){
        $race=canvas_images_fixture_app();canvas_images_fixture_settings($race,['automatic_triggers'=>['event'],'daily_limit'=>1]);$workers=[];
        for($i=0;$i<2;$i++){$process=proc_open([PHP_BINARY,__FILE__,'--race',$race['canvas']['id']],[1=>['pipe','w'],2=>['pipe','w']],$pipes);$workers[]=[$process,$pipes];}
        $ids=[];foreach($workers as [$process,$pipes]){$ids[]=trim(stream_get_contents($pipes[1]));$error=stream_get_contents($pipes[2]);foreach($pipes as $pipe)fclose($pipe);if(proc_close($process)!==0)throw new RuntimeException($error);}
        check($ids[0]===$ids[1]&&preg_match('/^[a-f0-9-]{36}$/',$ids[0])===1,'Concurrent native MySQL tabs admit one automatic identity and recover it under the owner lock');
        $q=$pdo->prepare('SELECT COUNT(*) FROM vp3_coding_canvas_image_requests_v1 WHERE canvas_id=?');$q->execute([$race['canvas']['id']]);
        check((int)$q->fetchColumn()===1,'Concurrent automatic calls consume exactly one daily request');
    }
    echo "Canvas automatic images: $checks checks passed (".$pdo->getAttribute(PDO::ATTR_DRIVER_NAME).").\n";
}finally{
    if(is_dir(STONEFELLOW_ROOT)){$files=new RecursiveIteratorIterator(new RecursiveDirectoryIterator(STONEFELLOW_ROOT,FilesystemIterator::SKIP_DOTS),RecursiveIteratorIterator::CHILD_FIRST);foreach($files as $file)$file->isDir()?rmdir($file->getPathname()):unlink($file->getPathname());rmdir(STONEFELLOW_ROOT);}
}
