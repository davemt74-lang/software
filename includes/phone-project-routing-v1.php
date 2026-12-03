<?php
declare(strict_types=1);

require_once __DIR__.'/video-project-state-v1.php';
require_once __DIR__.'/schema-metadata.php';

function vp3_phone_project_routing_schema_v1(PDO $pdo,string $options): void
{
    $pdo->exec("CREATE TABLE IF NOT EXISTS vp3_phone_project_routes_v1 (
        owner_user_id INT UNSIGNED NOT NULL,device_id CHAR(32) NOT NULL,credential_hash CHAR(64) NOT NULL,
        revision INT NOT NULL,project_id BIGINT UNSIGNED NULL,auto_add SMALLINT NOT NULL DEFAULT 0,
        PRIMARY KEY(owner_user_id,device_id),
        FOREIGN KEY(owner_user_id,device_id) REFERENCES vp3_phone_devices_v1(owner_user_id,id) ON DELETE CASCADE
    )".$options);
    $pdo->exec("CREATE TABLE IF NOT EXISTS vp3_phone_project_deliveries_v1 (
        submission_id CHAR(32) PRIMARY KEY,owner_user_id INT UNSIGNED NOT NULL,route_revision INT NOT NULL,
        project_id BIGINT UNSIGNED NULL,auto_add SMALLINT NOT NULL DEFAULT 0,
        state VARCHAR(24) NOT NULL,reason VARCHAR(40) NOT NULL DEFAULT '',clip_id VARCHAR(80) NOT NULL DEFAULT '',
        FOREIGN KEY(submission_id) REFERENCES vp3_phone_media_submissions_v1(id) ON DELETE CASCADE
    )".$options);
}

function vp3_phone_project_routing_ready_v1(PDO $pdo): bool
{
    return schema_metadata_table_exists($pdo,'vp3_phone_project_routes_v1')
        &&schema_metadata_table_exists($pdo,'vp3_phone_project_deliveries_v1');
}

/** A holder sees only the owner-approved destination, never the owner's project catalog. */
function vp3_phone_project_route_view_v1(PDO $pdo,array $device): array
{
    $out=['ready'=>vp3_phone_project_routing_ready_v1($pdo),'revision'=>0,'project_id'=>0,
        'project_title'=>'','auto_add'=>false,'needs_review'=>false];
    if(!$out['ready'])return $out;
    $q=$pdo->prepare('SELECT * FROM vp3_phone_project_routes_v1 WHERE owner_user_id=? AND device_id=?');
    $q->execute([(int)$device['owner_user_id'],$device['id']]);$row=$q->fetch(PDO::FETCH_ASSOC);
    if(!$row||!hash_equals($row['credential_hash'],$device['token_hash']))return $out;
    $out['revision']=(int)$row['revision'];
    if(!(int)$row['project_id'])return $out;
    $project=schema_metadata_table_exists($pdo,'video_editor_projects')
        ?vp3_video_project_row_v1($pdo,(int)$device['owner_user_id'],(int)$row['project_id']):null;
    if(!$project){$out['needs_review']=true;return $out;}
    return array_replace($out,['project_id'=>(int)$project['id'],'project_title'=>(string)$project['title'],'auto_add'=>(bool)$row['auto_add']]);
}

function vp3_phone_project_owner_v1(PDO $pdo,int $owner,array $input,?callable $authority=null): array
{
    if(array_diff(array_keys($input),['device_id','generation','expected_revision','project_id','auto_add'])
        ||!is_int($input['expected_revision']??null)||$input['expected_revision']<0
        ||!is_int($input['project_id']??null)||$input['project_id']<0||!is_bool($input['auto_add']??null)
        ||($input['project_id']===0&&$input['auto_add']))throw new RuntimeException('Choose a project before enabling timeline auto-add.',422);
    $id=vp3_phone_camera_id_v1($input['device_id']??null);
    return vp3_phone_transaction_v1($pdo,static function()use($pdo,$owner,$input,$id,$authority):array{
        vp3_phone_account_v1($pdo,$owner,true);if($authority)$authority();
        $device=vp3_phone_row_v1($pdo,$owner,$id);vp3_phone_generation_v1($device,$input);
        if($device['device_status']!=='approved'||(int)$device['expires_at']<=time()||!vp3_phone_editor_view_v1($pdo,$device)['enabled'])
            throw new RuntimeException('Enable Editor uploads for this phone first.',403);
        $route=vp3_phone_project_route_view_v1($pdo,$device);
        if(!$route['ready'])throw new RuntimeException('Run Database Upgrade to enable project destinations.',503);
        if($route['revision']!==$input['expected_revision'])throw new RuntimeException('Phone destination changed. Refresh and review its current setting.',409);
        if($input['project_id']>0&&(!schema_metadata_table_exists($pdo,'video_editor_projects')
            ||!vp3_video_project_row_v1($pdo,$owner,$input['project_id'],true)))throw new RuntimeException('Video project not found.',404);
        $q=$pdo->prepare('SELECT revision FROM vp3_phone_project_routes_v1 WHERE owner_user_id=? AND device_id=?');$q->execute([$owner,$id]);$revision=$q->fetchColumn();
        if($revision===false){
            $q=$pdo->prepare('INSERT INTO vp3_phone_project_routes_v1(owner_user_id,device_id,credential_hash,revision,project_id,auto_add) VALUES(?,?,?,1,?,?)');
            $q->execute([$owner,$id,$device['token_hash'],$input['project_id']?:null,(int)$input['auto_add']]);
        }else{
            $q=$pdo->prepare('UPDATE vp3_phone_project_routes_v1 SET credential_hash=?,revision=revision+1,project_id=?,auto_add=? WHERE owner_user_id=? AND device_id=?');
            $q->execute([$device['token_hash'],$input['project_id']?:null,(int)$input['auto_add'],$owner,$id]);
        }
        return ['editor_destination'=>vp3_phone_project_route_view_v1($pdo,$device)];
    });
}

/** Pin the destination the companion reviewed. A stale review can save media, never route it. */
function vp3_phone_project_intent_v1(PDO $pdo,array $device,string $submission,int $reviewed): void
{
    $route=vp3_phone_project_route_view_v1($pdo,$device);$matches=$route['revision']===$reviewed;
    $reason=!$matches?'destination_changed':($route['needs_review']?'project_unavailable':'');
    $q=$pdo->prepare("INSERT INTO vp3_phone_project_deliveries_v1(submission_id,owner_user_id,route_revision,project_id,auto_add,state,reason) VALUES(?,?,?,?,?,'pending',?)");
    $q->execute([$submission,(int)$device['owner_user_id'],$reviewed,$matches?($route['project_id']?:null):null,
        $matches?(int)$route['auto_add']:0,$reason]);
}

/** Called in the upload transaction: one asset, one receipt, at most one saved timeline clip. */
function vp3_phone_project_publish_v1(PDO $pdo,array $device,string $submission,int $asset,string $type,string $title,float $duration): array
{
    $owner=(int)$device['owner_user_id'];
    if(function_exists('vp3_production_publish_v1')&&($assignment=vp3_production_publish_v1($pdo,$owner,$submission))!==null)return $assignment;
    if(function_exists('vp3_phone_media_retake_publish_v1')&&($retake=vp3_phone_media_retake_publish_v1($pdo,$owner,$submission))!==null)return $retake;
    $q=$pdo->prepare('SELECT * FROM vp3_phone_project_deliveries_v1 WHERE submission_id=? AND owner_user_id=?');$q->execute([$submission,$owner]);$intent=$q->fetch(PDO::FETCH_ASSOC);
    if(!$intent)throw new RuntimeException('Phone destination receipt unavailable.',503);
    $route=vp3_phone_project_route_view_v1($pdo,$device);
    $state='library';$reason=$intent['reason'];$clipId='';
    if($reason!==''||(int)$intent['route_revision']!==$route['revision']){$state='needs_review';$reason=$reason?:'destination_changed';}
    elseif((int)$intent['project_id']>0){
        $project=vp3_video_project_row_v1($pdo,$owner,(int)$intent['project_id'],true);
        if(!$project){$state='needs_review';$reason='project_unavailable';}
        elseif(!(int)$intent['auto_add'])$state='project_media';
        else{
            try{$clips=json_decode($project['timeline_json'],true,512,JSON_THROW_ON_ERROR);
                $settings=json_decode($project['settings_json'],true,512,JSON_THROW_ON_ERROR);}catch(JsonException){$clips=null;$settings=null;}
            if(!is_array($clips)||!array_is_list($clips)||!is_array($settings)){$state='needs_review';$reason='invalid_timeline';}
            elseif(count($clips)>=300){$state='needs_review';$reason='timeline_full';}
            else{
                $start=0.0;$valid=true;$seen=[];
                foreach($clips as $clip){
                    if(!is_array($clip)||!isset($clip['id'],$clip['media_type'],$clip['start'],$clip['duration'])
                        ||!is_string($clip['id'])||$clip['id']===''||isset($seen[$clip['id']])||$clip['id']==='phone-'.$submission
                        ||!in_array($clip['media_type'],['photo','video','audio'],true)
                        ||!is_numeric($clip['start'])||!is_numeric($clip['duration'])
                        ||!is_finite((float)$clip['start'])||!is_finite((float)$clip['duration'])
                        ||(float)$clip['start']<0||(float)$clip['duration']<0.1){$valid=false;break;}
                    $seen[$clip['id']]=true;
                    if($clip['media_type']==='audio'||(int)($clip['lane']??0)!==0)continue;
                    $length=(float)$clip['duration'];$trim=(float)($clip['trim_end']??0)-(float)($clip['trim_start']??0);
                    if($trim>0)$length=min($length,max(.1,$trim));
                    $start=max($start,(float)$clip['start']+$length);
                }
                $length=$type==='photo'?5.0:($duration>0?$duration:10.0);
                if(!$valid){$state='needs_review';$reason='invalid_timeline';}
                elseif($start+$length>86400){$state='needs_review';$reason='timeline_limit';}
                else{
                    $clipId='phone-'.$submission;
                    $clips[]=['id'=>$clipId,'source_kind'=>'asset','source_id'=>$asset,'media_type'=>$type,'title'=>$title,
                        'start'=>$start,'duration'=>$length,'trim_start'=>0,'trim_end'=>0,'volume'=>1,'muted'=>false,
                        'opacity'=>1,'fade_in'=>0,'fade_out'=>0,'lane'=>0,'locked'=>false,'lane_volume'=>1,
                        'lane_muted'=>false,'lane_solo'=>false,'order'=>count($clips)];
                    $json=json_encode($clips,JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR);
                    $q=$pdo->prepare('UPDATE video_editor_projects SET timeline_json=?,updated_at=CURRENT_TIMESTAMP WHERE id=? AND user_id=?');
                    $q->execute([$json,(int)$project['id'],$owner]);$state='timeline_added';
                }
            }
        }
    }
    $q=$pdo->prepare('UPDATE vp3_phone_project_deliveries_v1 SET state=?,reason=?,clip_id=? WHERE submission_id=? AND owner_user_id=?');
    $q->execute([$state,$reason,$clipId,$submission,$owner]);
    return vp3_phone_project_delivery_v1($pdo,$owner,$submission);
}

function vp3_phone_project_delivery_v1(PDO $pdo,int $owner,string $submission): array
{
    $out=['state'=>'library','reason'=>'','project_id'=>0,'project_title'=>'','clip_id'=>'','managed'=>false];
    if(!vp3_phone_project_routing_ready_v1($pdo))return $out;
    $q=$pdo->prepare('SELECT * FROM vp3_phone_project_deliveries_v1 WHERE submission_id=? AND owner_user_id=?');$q->execute([$submission,$owner]);$row=$q->fetch(PDO::FETCH_ASSOC);
    if(!$row)return $out;
    $out['state']=$row['state'];$out['reason']=$row['reason'];$out['clip_id']=$row['clip_id'];
    $out['managed']=(int)$row['route_revision']>0||$row['reason']!=='';
    if((int)$row['project_id']>0&&schema_metadata_table_exists($pdo,'video_editor_projects')){
        $project=vp3_video_project_row_v1($pdo,$owner,(int)$row['project_id']);
        if($project){$out['project_id']=(int)$project['id'];$out['project_title']=(string)$project['title'];}
        elseif(in_array($out['state'],['timeline_added','project_media'],true)){$out['state']='needs_review';$out['reason']='project_unavailable';$out['clip_id']='';}
    }
    return $out;
}

function vp3_phone_project_assets_v1(PDO $pdo,int $owner,int $project): array
{
    if(!vp3_phone_project_routing_ready_v1($pdo)||!vp3_video_project_row_v1($pdo,$owner,$project))return [];
    $q=$pdo->prepare("SELECT s.asset_id,d.clip_id,d.state FROM vp3_phone_project_deliveries_v1 d
        JOIN vp3_phone_media_submissions_v1 s ON s.id=d.submission_id AND s.owner_user_id=d.owner_user_id
        JOIN user_media_assets a ON a.id=s.asset_id AND a.user_id=s.owner_user_id
        WHERE d.owner_user_id=? AND d.project_id=? AND d.state IN ('project_media','timeline_added') ORDER BY s.asset_id DESC LIMIT 500");
    $q->execute([$owner,$project]);return $q->fetchAll(PDO::FETCH_ASSOC);
}
