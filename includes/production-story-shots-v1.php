<?php
declare(strict_types=1);
require_once __DIR__.'/production-shot-pickup-v1.php';
require_once __DIR__.'/production-take-history-v1.php';

/** A plan keeps its own order. The native capture task owns dispatch, progress and take review. */
function vp3_story_shot_schema_v1(PDO $pdo, string $options): void
{
    vp3_pickup_schema_v1($pdo,$options);
    $pdo->exec("CREATE TABLE IF NOT EXISTS vp3_story_shot_lists_v1 (
        story_id CHAR(32) PRIMARY KEY, revision INT NOT NULL,
        FOREIGN KEY(story_id) REFERENCES vp3_production_stories_v1(id) ON DELETE CASCADE
    )".$options);
    $pdo->exec("CREATE TABLE IF NOT EXISTS vp3_story_shots_v1 (
        id CHAR(32) PRIMARY KEY, story_id CHAR(32) NOT NULL, position_index INT NOT NULL,
        title VARCHAR(190) NOT NULL, instructions TEXT NOT NULL, media_type VARCHAR(8) NOT NULL,
        device_id CHAR(32) NULL, UNIQUE(story_id,position_index),
        FOREIGN KEY(story_id) REFERENCES vp3_story_shot_lists_v1(story_id) ON DELETE CASCADE
    )".$options);
    $pdo->exec("CREATE TABLE IF NOT EXISTS vp3_shot_take_frames_v1 (
        task_id CHAR(32) NOT NULL, story_id CHAR(32) NOT NULL, asset_id BIGINT UNSIGNED NOT NULL, frame_ms INT NOT NULL,
        PRIMARY KEY(task_id,asset_id), FOREIGN KEY(story_id) REFERENCES vp3_production_stories_v1(id) ON DELETE CASCADE
    )".$options);
    $pdo->exec("CREATE TABLE IF NOT EXISTS vp3_shot_match_frames_v1 (
        task_id CHAR(32) PRIMARY KEY, story_id CHAR(32) NOT NULL,
        asset_id BIGINT UNSIGNED NOT NULL, frame_ms INT NOT NULL,
        FOREIGN KEY(story_id) REFERENCES vp3_production_stories_v1(id) ON DELETE CASCADE
    )".$options);
}

function vp3_story_shot_ready_v1(PDO $pdo): bool
{
    return schema_metadata_table_exists($pdo,'vp3_story_shot_lists_v1') && schema_metadata_table_exists($pdo,'vp3_story_shots_v1');
}

// A saved shot belongs to the brief before any phone assignment exists. Count it once.
function vp3_story_unassigned_v5(PDO $pdo,int $owner,string $production,?string $story=null):array
{
    if(!vp3_story_shot_ready_v1($pdo))return [];
    $sql='SELECT p.story_id,COUNT(*) AS missing FROM vp3_story_shots_v1 p
        JOIN vp3_production_stories_v1 s ON s.id=p.story_id
        LEFT JOIN vp3_production_tasks_v1 t ON t.id=p.id AND t.story_id=s.id
            AND t.production_id=s.production_id AND t.owner_user_id=s.owner_user_id
        WHERE s.owner_user_id=? AND s.production_id=? AND t.id IS NULL'
        .($story!==null?' AND s.id=?':'').' GROUP BY p.story_id';
    return array_map('intval',vp3_phone_sql_v1($pdo,$sql,$story===null?[$owner,$production]:[$owner,$production,$story])
        ->fetchAll(PDO::FETCH_KEY_PAIR));
}

/** The signed receipt must still belong to this assignment and its current take chain. */
function vp3_story_take_matches_v5(array $task,array $source,array $review):bool
{
    return (int)$task['latest_asset_id']===(int)$source['asset']['id']
        && (int)$task['root_asset_id']===(int)$review['root_asset_id']
        && (int)$task['agent_id']===(int)$source['agent_id'] && (int)$task['conversation_id']===(int)$source['conversation_id']
        && $task['device_id']===$source['device_id'] && hash_equals($review['source_binding'],$source['binding']);
}

function vp3_story_shot_scope_v1(PDO $pdo,int $owner,array $input,bool $write): array
{
    $production=vp3_production_row_v1($pdo,$owner,'production',vp3_phone_camera_id_v1($input['production_id']??null));
    $story=vp3_production_row_v1($pdo,$owner,'story',vp3_phone_camera_id_v1($input['story_id']??null));
    if ($story['production_id']!==$production['id']) throw new RuntimeException('Story unavailable in this production.',404);
    if ($write && $production['state']!=='active') throw new RuntimeException('Restore this production before editing its shot list.',409);
    if (!vp3_story_shot_ready_v1($pdo)) throw new RuntimeException('Run Database Upgrade for story shot lists.',503);
    return [$production,$story];
}

function vp3_story_shot_fields_v1(array $row): array
{
    return ['id'=>$row['id'],'title'=>$row['title'],'instructions'=>$row['instructions'],'media_type'=>$row['media_type'],'device_id'=>$row['device_id']];
}

function vp3_story_shot_state_v1(PDO $pdo,int $owner,array $story): array
{
    $sid=$story['id'];
    $revision=(int)vp3_phone_sql_v1($pdo,'SELECT revision FROM vp3_story_shot_lists_v1 WHERE story_id=?',[$sid])->fetchColumn();
    $plans=vp3_phone_sql_v1($pdo,'SELECT * FROM vp3_story_shots_v1 WHERE story_id=? ORDER BY position_index',[$sid])->fetchAll(PDO::FETCH_ASSOC);
    $tasks=vp3_phone_sql_v1($pdo,'SELECT * FROM vp3_production_tasks_v1 WHERE owner_user_id=? AND production_id=? AND story_id=? ORDER BY created_epoch,id',
        [$owner,$story['production_id'],$sid])->fetchAll(PDO::FETCH_ASSOC);
    $tasks=array_column($tasks,null,'id');
    $rows=[];
    foreach ($plans as $plan) $rows[$plan['id']]=vp3_story_shot_fields_v1($plan);
    // Earlier releases created native assignments directly. Append them in their original creation order.
    foreach ($tasks as $id=>$task) {
        $fields=vp3_story_shot_fields_v1($task);
        if ($task['state']==='draft') $fields['device_id']=$rows[$id]['device_id']??null;
        $rows[$id]=$fields;
    }
    $token=hash('sha256',json_encode([$sid,$revision,array_values($rows),array_keys($tasks)],JSON_THROW_ON_ERROR));
    return ['revision'=>$revision,'token'=>$token,'rows'=>$rows,'tasks'=>$tasks];
}

function vp3_story_shot_view_v1(PDO $pdo,int $owner,array $story,array $state): array
{
    $rows=[];
    foreach ($state['rows'] as $id=>$fields) {
        $task=$state['tasks'][$id]??null;
        $view=$task?vp3_production_task_view_v1($pdo,$owner,$task):null;
        $rows[]=$fields+['state'=>$view['state']??'planned','native'=>(bool)$task,'sent'=>$task && $task['state']!=='draft',
            'phone_name'=>$view['phone_name']??'','available'=>$view['available']??false];
    }
    return ['saved'=>$state['revision']>0,'token'=>$state['token'],'shots'=>$rows];
}

function vp3_story_shot_save_v1(PDO $pdo,int $owner,array $story,array $state,mixed $input): void
{
    if (!is_array($input)||!array_is_list($input)||count($input)>100) throw new RuntimeException('Choose up to 100 shots per story.',422);
    $rows=[];
    foreach ($input as $shot) {
        if (!is_array($shot)) throw new RuntimeException('Invalid shot.',422);
        $id=vp3_phone_camera_id_v1($shot['id']??null);
        if (isset($rows[$id])) throw new RuntimeException('Each shot may appear once.',422);
        $row=['id'=>$id,'title'=>vp3_production_text_v1($shot['title']??null,190,true),
            'instructions'=>vp3_production_text_v1($shot['instructions']??'',2000),'media_type'=>$shot['media_type']??null,
            'device_id'=>isset($shot['device_id'])?vp3_phone_camera_id_v1($shot['device_id']):null];
        if (!in_array($row['media_type'],['photo','video'],true)) throw new RuntimeException('Choose photo or video for each shot.',422);
        $task=$state['tasks'][$id]??null;
        if ($task) {
            $native=vp3_story_shot_fields_v1($task);
            if ($task['state']==='draft') $native['device_id']=$row['device_id'];
            if ($row!==$native) throw new RuntimeException('This capture already has native instructions. Reopen the shot list.',409);
        }
        if ($row['device_id'] && $row['device_id']!==($state['rows'][$id]['device_id']??null)) vp3_phone_row_v1($pdo,$owner,$row['device_id']);
        $rows[$id]=$row;
    }
    if (array_diff_key($state['tasks'],$rows)) throw new RuntimeException('Keep tracked capture requests in the story.',409);
    if ($state['revision'] && $state['rows']===$rows) return;
    $sid=$story['id'];
    if ($rows) {
        $marks=implode(',',array_fill(0,count($rows),'?'));
        foreach (['vp3_story_shots_v1','vp3_production_tasks_v1'] as $table) {
            if (vp3_phone_sql_v1($pdo,"SELECT 1 FROM $table WHERE id IN ($marks) AND (story_id<>? OR story_id IS NULL) LIMIT 1",
                [...array_keys($rows),$sid])->fetchColumn()) throw new RuntimeException('A shot identity is already in use.',409);
        }
    }
    if ($state['revision']) vp3_phone_sql_v1($pdo,'UPDATE vp3_story_shot_lists_v1 SET revision=revision+1 WHERE story_id=?',[$sid]);
    else vp3_phone_sql_v1($pdo,'INSERT INTO vp3_story_shot_lists_v1(story_id,revision) VALUES(?,1)',[$sid]);
    vp3_phone_sql_v1($pdo,'DELETE FROM vp3_story_shots_v1 WHERE story_id=?',[$sid]);
    $insert=$pdo->prepare('INSERT INTO vp3_story_shots_v1(story_id,position_index,id,title,instructions,media_type,device_id) VALUES(?,?,?,?,?,?,?)');
    foreach (array_values($rows) as $position=>$row) $insert->execute([$sid,$position,...array_values($row)]);
}

function vp3_story_shot_send_v1(array $story,array $state,mixed $ids,string $operation,callable $perform): void
{
    if (!is_array($ids)||!array_is_list($ids)||!$ids||count($ids)>100) throw new RuntimeException('Select the shots to send.',422);
    $seen=[];
    foreach ($ids as $id) {
        $id=vp3_phone_camera_id_v1($id);
        $r=$state['rows'][$id]??null;$task=$state['tasks'][$id]??null;
        if (isset($seen[$id])||!$r||!$r['device_id']||($task && $task['state']!=='draft')) throw new RuntimeException('Choose unsent shots with a connected phone.',409);
        $seen[$id]=true;
        if (!$task) $perform('task_save',['id'=>$id,'expected_revision'=>0,'operation_id'=>substr(hash('sha256',$operation.$id.'save'),0,32),
            'production_id'=>$story['production_id'],'story_id'=>$story['id'],'title'=>$r['title'],'instructions'=>$r['instructions']===''?$r['title']:$r['instructions'],
            'media_type'=>$r['media_type'],'due_epoch'=>0]);
        $perform('task_assign',['id'=>$id,'expected_revision'=>(int)($task['revision']??1),'operation_id'=>substr(hash('sha256',$operation.$id.'send'),0,32),'device_id'=>$r['device_id']]);
    }
}

function vp3_story_shot_action_v1(PDO $pdo,int $owner,string $action,array $input,callable $perform): array
{
    [, $story]=vp3_story_shot_scope_v1($pdo,$owner,$input,$action!=='shot_list_read');
    $state=vp3_story_shot_state_v1($pdo,$owner,$story);
    if ($action==='shot_list_read') return vp3_story_shot_view_v1($pdo,$owner,$story,$state);
    $op=vp3_phone_camera_id_v1($input['operation_id']??null);
    $hash=hash('sha256',json_encode([$action,$input],JSON_THROW_ON_ERROR));
    $prior=vp3_phone_sql_v1($pdo,'SELECT owner_user_id,signature FROM vp3_production_operations_v1 WHERE operation_id=?',[$op])->fetch(PDO::FETCH_ASSOC);
    if ($prior) {
        if ((int)$prior['owner_user_id']!==$owner||!hash_equals($prior['signature'],$hash)) throw new RuntimeException('The shot list request changed.',409);
    } else {
        if ($state['token']!==($input['token']??null)) throw new RuntimeException('The shot list changed. Reload it to see the latest version.',409);
        if ($action==='shot_list_save') vp3_story_shot_save_v1($pdo,$owner,$story,$state,$input['shots']??null);
        else vp3_story_shot_send_v1($story,$state,$input['ids']??null,$op,$perform);
        vp3_phone_sql_v1($pdo,'INSERT INTO vp3_production_operations_v1(operation_id,owner_user_id,actor,signature,entity_id,action,created_epoch) VALUES(?,?,?,?,?,?,?)',
            [$op,$owner,'owner',$hash,$story['id'],$action,time()]);
        $state=vp3_story_shot_state_v1($pdo,$owner,$story);
    }
    return vp3_story_shot_view_v1($pdo,$owner,$story,$state)+['replayed'=>(bool)$prior];
}

/** Runs inside the normal owner transaction and rechecks take approval on every read and save. */
function vp3_shot_match_source_v1(PDO $pdo, int $owner, array $input, bool $write): array
{
    [, $story] = vp3_story_shot_scope_v1($pdo, $owner, $input, $write);
    $task = vp3_production_row_v1($pdo, $owner, 'task', vp3_phone_camera_id_v1($input['task_id'] ?? null));
    if ($task['story_id'] !== $story['id'] || $task['production_id'] !== $story['production_id']) {
        throw new RuntimeException('Shot unavailable in this story.', 404);
    }
    $view = vp3_production_task_view_v1($pdo, $owner, $task);
    $take = $view['review'];
    if ($view['state'] !== 'completed' || ($take['state'] ?? '') !== 'approved') {
        throw new RuntimeException('An approved take is required to match this shot.', 409);
    }
    return [$task,$take];
}

function vp3_shot_match_v1(PDO $pdo, int $owner, array $input, bool $save, bool $requireWrite=false): array
{
    [$task,$take]=vp3_shot_match_source_v1($pdo,$owner,$input,$save || $requireWrite);
    $original = $take['asset_id'];
    $enabled = vp3_pickup_ready_v1($pdo);
    if ($requireWrite && !$enabled) throw new RuntimeException('Run Database Upgrade for pickup recording.',503);
    $selected = $enabled ? vp3_pickup_selected_v1($pdo,$owner,$task,$original) : null;
    if ($selected) {
        if (!$selected['file_path'] || !is_file(STONEFELLOW_ROOT.'/'.$selected['file_path'])) throw new RuntimeException('The approved pickup media is unavailable.',409);
        $take['asset_id']=(int)$selected['asset_id'];
        $take['media_url']=media_studio_asset_url($take['asset_id']);
        $take['duration_ms']=(int)round(1000*(float)$selected['duration_seconds']);
        $take['media_type']='video';
    }
    $asset = $take['asset_id'];
    $params = [$task['id'], $task['story_id'], $asset];
    $perTake = schema_metadata_table_exists($pdo,'vp3_shot_take_frames_v1');
    $stored = $perTake ? vp3_phone_sql_v1($pdo,'SELECT frame_ms FROM vp3_shot_take_frames_v1 WHERE task_id=? AND story_id=? AND asset_id=?',$params)->fetchColumn() : false;
    if ($stored === false) $stored = vp3_phone_sql_v1($pdo,'SELECT frame_ms FROM vp3_shot_match_frames_v1 WHERE task_id=? AND story_id=? AND asset_id=?',$params)->fetchColumn();
    $frame = $stored === false ? 0 : (int)$stored;
    if ($save) {
        $next = $input['frame_ms'] ?? null;
        $end = $take['duration_ms'] > 0 ? min(2147483647, $take['duration_ms'] - 1) : 2147483647;
        if (!is_int($next) || $next < 0 || $next > $end || ($take['media_type'] !== 'video' && $next !== 0)) {
            throw new RuntimeException('Choose a valid frame.', 422);
        }
        if (($input['asset_id'] ?? null) !== $asset || (($input['expected_ms'] ?? null) !== $frame && $next !== $frame)) {
            throw new RuntimeException('The reference changed. Reopen Match this shot.', 409);
        }
        if ($next !== $frame) {
            if ($perTake) {
                vp3_phone_sql_v1($pdo,'DELETE FROM vp3_shot_take_frames_v1 WHERE task_id=? AND story_id=? AND asset_id=?',$params);
                vp3_phone_sql_v1($pdo,'INSERT INTO vp3_shot_take_frames_v1(task_id,story_id,asset_id,frame_ms) VALUES(?,?,?,?)',[...$params,$next]);
            } else {
                vp3_phone_sql_v1($pdo,'DELETE FROM vp3_shot_match_frames_v1 WHERE task_id=?',[$task['id']]);
                vp3_phone_sql_v1($pdo,'INSERT INTO vp3_shot_match_frames_v1(task_id,story_id,asset_id,frame_ms) VALUES(?,?,?,?)',[...$params,$next]);
            }
            $frame = $next;
        }
    }
    return ['original_asset'=>$original,'approval_revision'=>(int)$task['revision'],'pickups_enabled'=>$enabled,'max_bytes'=>vp3_phone_record_max_v1(),
        'pending'=>$enabled?vp3_pickup_pending_v1($pdo,$owner,$task,$asset):[], 'asset_id'=>$asset, 'media_type'=>$take['media_type'], 'media_url'=>$take['media_url'], 'duration_ms'=>$take['duration_ms'], 'frame_ms'=>$frame];
}
