<?php
declare(strict_types=1);

require_once __DIR__.'/schema-metadata.php';

/** A story edit remains private and editable. Preserve only the inputs actually selected for it. */
function vp3_cut_inputs_schema_v5(PDO $db,string $options):void
{
    $db->exec("CREATE TABLE IF NOT EXISTS vp3_story_cut_inputs_v5 (
        owner_user_id INT UNSIGNED NOT NULL,project_id BIGINT UNSIGNED NOT NULL,
        task_id CHAR(32) NOT NULL,asset_id BIGINT UNSIGNED NOT NULL,source_revision CHAR(64) NOT NULL,
        in_ms INT NOT NULL,out_ms INT NOT NULL,
        PRIMARY KEY(owner_user_id,project_id,asset_id)
    )".$options);
    // Removing an assignment must leave verifiable evidence that its old take is no longer current.
    schema_metadata_ensure_index($db,'vp3_story_cut_inputs_v5','vp3_cut_task_v5',['owner_user_id','task_id']);
}

function vp3_cut_source_v5(PDO $db,int $owner,array $task):?array
{
    require_once __DIR__.'/production-workspace-v1.php';
    require_once __DIR__.'/phone-media-review-v1.php';
    $original=(int)$task['latest_asset_id'];
    if(!$original||$task['state']==='cancelled'||(int)$task['owner_user_id']!==$owner)return null;
    $review=vp3_phone_media_review_row_v1($db,$owner,$original);
    if(!$review||$review['state']!=='approved')return null;
    try{$source=vp3_phone_media_review_source_v1($db,$owner,$original);}
    catch(RuntimeException $e){if(in_array($e->getCode(),[403,404,409],true))return null;throw $e;}
    if(!vp3_story_take_matches_v5($task,$source,$review)||$source['asset']['media_type']!==$task['media_type'])return null;
    $pickup=vp3_pickup_selected_v1($db,$owner,$task,$original);
    $asset=$pickup?:$source['asset'];
    if($pickup){
        if(empty($asset['file_path'])||$asset['media_type']!=='video')return null;
    }elseif($task['media_type']!=='video'||$asset['source']!=='phone_companion')return null;
    $path=realpath(STONEFELLOW_ROOT.'/'.ltrim($asset['file_path'],'/'));
    $root=realpath(media_studio_user_root($owner));
    if(!$path||!$root||!str_starts_with($path,$root.DIRECTORY_SEPARATOR)||!is_file($path))return null;
    clearstatcache(true,$path);
    $stat=stat($path);
    if(!$stat||$stat['size']<1)return null;
    $id=$pickup?(int)$pickup['asset_id']:$original;
    $ms=vp3_video_rough_cut_ms_v1($asset['duration_seconds']??0);
    $proof=hash('sha256',json_encode([$owner,$task['id'],$task['story_id'],(int)$task['assignment_revision'],
        $original,$source['binding'],(int)$review['revision'],$id,$asset['file_path'],$ms,$stat['size'],$stat['mtime']],JSON_THROW_ON_ERROR));
    return ['asset_id'=>$id,'title'=>$asset['title'],'duration_ms'=>$ms,'receipt_id'=>(int)$source['receipt_id'],
        'review_revision'=>(int)$review['revision'],'task_id'=>$task['id'],'source_revision'=>$proof];
}

function vp3_cut_save_inputs_v5(PDO $db,int $owner,int $project,array $selection,array $takes):void
{
    if(!schema_metadata_table_exists($db,'vp3_story_cut_inputs_v5'))return;
    $q=$db->prepare('INSERT INTO vp3_story_cut_inputs_v5
        (owner_user_id,project_id,task_id,asset_id,source_revision,in_ms,out_ms) VALUES(?,?,?,?,?,?,?)');
    foreach($selection as $asset=>$range){
        $q->execute([$owner,$project,$takes[$asset]['task_id'],$asset,$takes[$asset]['source_revision'],$range['in_ms'],$range['out_ms']]);
    }
}

/** Inspect the saved export plan, never a same-named project or a later edit. Muted/deleted clips are absent. */
function vp3_cut_conflicts_v5(PDO $db,int $owner,int $project,array $plan):array
{
    if(!schema_metadata_table_exists($db,'vp3_story_cut_inputs_v5'))return [];
    require_once __DIR__.'/agent-video-rough-cut-v1.php';
    $q=$db->prepare('SELECT i.asset_id AS used_asset,i.source_revision AS expected_source,t.*
        FROM vp3_story_cut_inputs_v5 i LEFT JOIN vp3_production_tasks_v1 t
            ON t.owner_user_id=i.owner_user_id AND t.id=i.task_id WHERE i.owner_user_id=? AND i.project_id=?');
    $q->execute([$owner,$project]);
    $pins=array_column($q->fetchAll(PDO::FETCH_ASSOC),null,'used_asset');
    if(!$pins)return [];
    if(empty($plan['clips'])||!is_array($plan['clips']))throw new RuntimeException('Recheck the saved export before delivery.',409);
    $conflicts=[];$current=[];
    foreach($plan['clips'] as $clip){
        if(!is_array($clip)||!is_string($clip['input']??null))throw new RuntimeException('Invalid saved export input.',409);
        if(!preg_match('/^asset:([1-9][0-9]*)$/D',$clip['input'],$m)||!isset($pins[$m[1]]))continue;
        $id=(int)$m[1];$pin=$pins[$id];
        if(!isset($current[$id]))$current[$id]=!empty($pin['id'])?(vp3_cut_source_v5($db,$owner,$pin)['source_revision']??''):'';
        if(!hash_equals($pin['expected_source'],$current[$id])){
            $conflicts[]=['asset_id'=>$id,'from_frame'=>$clip['from']??null,'to_frame'=>$clip['to']??null];
        }
    }
    return $conflicts;
}

/** Only check images that survived the export's mute and solo decisions. No photograph is fetched. */
function vp3_cut_check_artwork_v5(PDO $db,int $owner,array $plan):void
{
    $ids=[];
    foreach($plan['clips'] as $clip){
        if(preg_match('/^asset:([1-9][0-9]*)$/D',(string)($clip['input']??''),$m))$ids[$m[1]]=(int)$m[1];
    }
    if(!$ids||!schema_metadata_table_exists($db,'agent_image_generations_v1'))return;
    $args=implode(',',array_fill(0,count($ids),'?'));
    $q=$db->prepare("SELECT agent_id,conversation_id,config_json FROM agent_image_generations_v1
        WHERE owner_user_id=? AND asset_id IN ($args)");
    $q->execute([$owner,...array_values($ids)]);
    $deny=new RuntimeException('Recheck permission for the artwork in this cut. Choose approved artwork before submitting a replacement.',409);
    foreach($q->fetchAll(PDO::FETCH_ASSOC) as $row){
        $config=json_decode($row['config_json'],true);
        if(!is_array($config))throw $deny;
        if(($config['mode']??'')!=='participant_creative')continue;
        $grant=$config['creative']??[];
        if(empty($grant['participant_id'])||!schema_metadata_table_exists($db,'vp3_participant_creative_photos_v1')
            ||!schema_metadata_table_exists($db,'studio_participants'))throw $deny;
        require_once __DIR__.'/participant-creative-photos-v1.php';
        try{$g=vp3_participant_creative_state($db,['id'=>$owner],(int)$grant['participant_id'],$db->inTransaction());}
        catch(DomainException $e){throw $deny;}
        if(!$g['enabled']||$g['revision']!==($grant['revision']??null)||$g['photo_hash']!==($grant['photo_hash']??null)
            ||$g['agent_id']!==(int)$row['agent_id']||$g['conversation_id']!==(int)$row['conversation_id'])throw $deny;
    }
}

/** Read the immutable export, never the latest edit, the filename or another user's project. */
function vp3_cut_require_current_v5(PDO $db,int $owner,int $project,string $revision,string $export):array
{
    if(!schema_metadata_table_exists($db,'vp3_video_exports_v1'))throw new RuntimeException('The export receipt is unavailable.',409);
    $q=$db->prepare("SELECT plan_json FROM vp3_video_exports_v1 WHERE owner_user_id=? AND project_id=? AND revision=? AND id=? AND state='ready'");
    $q->execute([$owner,$project,$revision,$export]);
    $plan=json_decode((string)$q->fetchColumn(),true);
    if(!is_array($plan))throw new RuntimeException('The export receipt is unavailable.',409);
    vp3_cut_check_plan_v5($db,$owner,$project,$plan);
    return $plan;
}

/** Check before enqueue, before rendering, at publication and before approving or recording delivery. */
function vp3_cut_check_plan_v5(PDO $db,int $owner,int $project,array $plan):void
{
    if(empty($plan['clips'])||!is_array($plan['clips'])||!array_is_list($plan['clips'])||count($plan['clips'])>300)
        throw new RuntimeException('Recheck the saved export before delivery.',409);
    if(vp3_cut_conflicts_v5($db,$owner,$project,$plan))
        throw new RuntimeException('A take used by this cut changed. Review the affected scene and submit an updated export.',409);
    foreach($plan['clips'] as $clip){
        $input=$clip['input']??null;
        if(!is_string($input)||!preg_match('/^(track|asset):[1-9][0-9]*$/D',$input)||!isset($plan['inputs'][$input]))
            throw new RuntimeException('The export source is unavailable.',409);
    }
    vp3_cut_check_artwork_v5($db,$owner,$plan);
}

/** Source and output positions for the editor's own soundtrack. Never expose private source paths or provider details. */
function vp3_cut_audio_spans_v5(array $plan):array
{
    $fps=$plan['fps']??0;
    if(!is_int($fps)||$fps<1)return [];
    $audio=[];
    foreach($plan['clips'] as $clip){
        if(($clip['type']??'')!=='audio'||($clip['gain']??1)<=0)continue;
        $input=$clip['input'];
        if(!preg_match('/^(track|asset):[1-9][0-9]*$/D',$input)||($plan['inputs'][$input]['type']??'')!=='audio'
            ||!is_int($clip['from']??null)||!is_int($clip['to']??null)||$clip['from']<0||$clip['to']<=$clip['from']
            ||!is_numeric($clip['trim']??null)||$clip['trim']<0)return [];
        $audio[$input][]=['trim_ms'=>(int)round(1000*$clip['trim']),'from'=>$clip['from'],'to'=>$clip['to']];
    }
    return $audio?['fps'=>$fps,'sources'=>$audio]:[];
}
