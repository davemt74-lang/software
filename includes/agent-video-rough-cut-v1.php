<?php
declare(strict_types=1);

require_once __DIR__.'/phone-media-review-v1.php';
require_once __DIR__.'/schema-metadata.php';

const VP3_VIDEO_ROUGH_CUT_MAX_CLIPS_V1 = 300;
const VP3_VIDEO_ROUGH_CUT_MAX_MS_V1 = 86400000;
const VP3_VIDEO_ROUGH_CUT_MIN_MS_V1 = 100;

function vp3_video_rough_cut_schema_v1(PDO $pdo, string $options): void
{
    // Retain a receipt if its draft is deleted so a delayed retry cannot recreate it.
    $pdo->exec("CREATE TABLE IF NOT EXISTS vp3_video_rough_cut_saves_v1 (
        owner_user_id INT UNSIGNED NOT NULL,
        operation_id CHAR(32) NOT NULL,
        request_hash CHAR(64) NOT NULL,
        draft_project_id BIGINT UNSIGNED NOT NULL,
        PRIMARY KEY(owner_user_id,operation_id),
        FOREIGN KEY(owner_user_id) REFERENCES users(id) ON DELETE CASCADE
    )".$options);
}

function vp3_video_rough_cut_ready_v1(PDO $pdo): bool
{
    return schema_metadata_table_exists($pdo,'vp3_video_rough_cut_saves_v1')
        && schema_metadata_table_exists($pdo,'video_editor_projects')
        && schema_metadata_table_exists($pdo,'user_media_assets')
        && schema_metadata_table_exists($pdo,'vp3_phone_media_submissions_v1')
        && vp3_phone_project_routing_ready_v1($pdo)
        && vp3_phone_media_review_ready_v1($pdo);
}

function vp3_video_rough_cut_projects_v1(PDO $pdo, int $owner, int $before): array
{
    $statement = $pdo->prepare('SELECT id,title FROM video_editor_projects WHERE user_id=?'
        .($before > 0 ? ' AND id<?' : '').' ORDER BY id DESC LIMIT 51');
    $statement->execute($before > 0 ? [$owner,$before] : [$owner]);
    $rows = $statement->fetchAll(PDO::FETCH_ASSOC);
    $more = count($rows) > 50;
    $projects = array_map(static fn(array $row): array => [
        'id'=>(int)$row['id'], 'title'=>(string)$row['title'],
    ],array_slice($rows,0,50));
    return ['projects'=>$projects,'next_before'=>$more ? $projects[49]['id'] : 0];
}

function vp3_video_rough_cut_candidates_v1(PDO $pdo, int $owner, int $project, array $assetIds = []): array
{
    $selected = $assetIds ? ' AND r.asset_id IN ('.implode(',',array_fill(0,count($assetIds),'?')).')' : '';
    $statement = $pdo->prepare("SELECT r.asset_id,r.revision,r.source_binding,s.receipt_id
        FROM vp3_phone_project_deliveries_v1 d
        JOIN vp3_phone_media_submissions_v1 s ON s.id=d.submission_id AND s.owner_user_id=d.owner_user_id
        JOIN vp3_phone_media_reviews_v1 r ON r.asset_id=s.asset_id AND r.owner_user_id=s.owner_user_id
        JOIN user_media_assets a ON a.id=s.asset_id AND a.user_id=s.owner_user_id
        WHERE d.owner_user_id=? AND d.project_id=? AND d.state IN ('project_media','timeline_added')
          AND r.state='approved' AND a.source='phone_companion' AND a.media_type='video'"
        .$selected.' ORDER BY s.receipt_id DESC, r.asset_id DESC LIMIT '.VP3_VIDEO_ROUGH_CUT_MAX_CLIPS_V1);
    $statement->execute([$owner,$project,...$assetIds]);
    $takes = [];
    foreach ($statement->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $id = (int)$row['asset_id'];
        $take = vp3_video_rough_cut_candidate_v1($pdo,$owner,$id,$row);
        if ($take) $takes[$id]=$take;
    }
    return $takes;
}

function vp3_video_rough_cut_candidate_v1(PDO $pdo,int $owner,int $asset,array $review): ?array
{
    try {
        $source=vp3_phone_media_review_source_v1($pdo,$owner,$asset);
    } catch (RuntimeException $error) {
        if ($error->getCode()!==404) throw $error;
        return null;
    }
    if (!hash_equals((string)$review['source_binding'],$source['binding'])
        || $source['asset']['source']!=='phone_companion' || $source['asset']['media_type']!=='video') return null;
    return ['asset_id'=>$asset,'review_revision'=>(int)$review['revision'],'receipt_id'=>(int)$source['receipt_id'],
        'title'=>(string)$source['asset']['title'],'duration_ms'=>vp3_video_rough_cut_ms_v1($source['asset']['duration_seconds'])];
}

function vp3_video_rough_cut_ms_v1(mixed $seconds): int
{
    return is_numeric($seconds) && is_finite((float)$seconds)
        ? (int)round(max(0,min(VP3_VIDEO_ROUGH_CUT_MAX_MS_V1 / 1000,(float)$seconds))*1000) : 0;
}

function vp3_video_rough_cut_preview_v1(PDO $pdo, int $owner, int $projectId): array
{
    $row = vp3_video_project_row_v1($pdo,$owner,$projectId);
    if (!$row) throw new RuntimeException('Video project not found.',404);
    $project = vp3_video_project_snapshot_v1($row);
    $takes = vp3_video_rough_cut_candidates_v1($pdo,$owner,$projectId);
    return vp3_video_rough_cut_prepare_v1($project,$takes,false);
}

/** Find the current approved video for each shot, including takes routed only to the owner's library. */
function vp3_video_rough_cut_story_context_v1(PDO $pdo,int $owner,array $scope,bool $lock=false): array
{
    require_once __DIR__.'/production-workspace-v1.php';
    [$production,$story]=vp3_story_shot_scope_v1($pdo,$owner,$scope,true);
    $plan=vp3_story_shot_state_v1($pdo,$owner,$story);
    $sourceId=(int)($story['project_id']??$production['project_id']??0);
    $row=$sourceId?vp3_video_project_row_v1($pdo,$owner,$sourceId,$lock):null;
    $project=$row?vp3_video_project_snapshot_v1($row):['project_id'=>0,'revision'=>'','timeline'=>[],'settings'=>[]];
    $takes=[];
    foreach ($plan['rows'] as $id=>$shot) {
        $task=$plan['tasks'][$id]??null;
        if (!$task || $task['state']==='cancelled' || !$task['latest_asset_id']) continue;
        $asset=(int)$task['latest_asset_id'];
        $review=vp3_phone_media_review_row_v1($pdo,$owner,$asset);
        if (!$review || $review['state']!=='approved' || (int)$review['root_asset_id']!==(int)$task['root_asset_id']) continue;
        $pickup=vp3_pickup_selected_v1($pdo,$owner,$task,$asset);
        if ($pickup) {
            if (!is_file(STONEFELLOW_ROOT.'/'.$pickup['file_path'])) continue;
            // Check the original signed source even when it was a still image.
            try { $original=vp3_phone_media_review_source_v1($pdo,$owner,$asset); }
            catch (RuntimeException $e) { if ($e->getCode()===404) continue; throw $e; }
            if (!hash_equals($review['source_binding'],$original['binding'])) continue;
            $asset=(int)$pickup['asset_id'];
            $take=['asset_id'=>$asset,'title'=>$pickup['title'],'duration_ms'=>vp3_video_rough_cut_ms_v1($pickup['duration_seconds']),
                'receipt_id'=>(int)$original['receipt_id'],'review_revision'=>(int)$review['revision']];
        } else {
            if ($task['media_type']!=='video') continue;
            $take=vp3_video_rough_cut_candidate_v1($pdo,$owner,$asset,$review);
            if (!$take) continue;
        }
        $take['shot_title']=$shot['title'];
        $takes[$asset]=$take;
    }
    $project['title']=$story['title'];
    $project['revision']=hash('sha256',json_encode([$production['id'],$story['id'],$story['title'],$plan['token'],
        $project['project_id'],$project['revision'],array_values($takes)],JSON_THROW_ON_ERROR));
    return [$project,$takes];
}

function vp3_video_rough_cut_story_preview_v1(PDO $pdo,int $owner,array $scope): array
{
    [$project,$takes]=vp3_video_rough_cut_story_context_v1($pdo,$owner,$scope);
    return vp3_video_rough_cut_prepare_v1($project,$takes,true);
}

function vp3_video_rough_cut_prepare_v1(array $project,array $takes,bool $shotOrder): array
{
    $positions = [];
    foreach ($project['timeline'] as $index => $clip) {
        if (!is_array($clip) || ($clip['source_kind']??null) !== 'asset') continue;
        $id = (int)($clip['source_id']??0);
        if (!isset($takes[$id])) continue;
        $position = [vp3_video_rough_cut_ms_v1($clip['start']??0),$index];
        if (!isset($positions[$id]) || $position < $positions[$id]['position']) {
            $positions[$id] = ['position'=>$position,'clip'=>$clip];
        }
    }
    if (!$shotOrder) usort($takes,static function(array $a,array $b) use ($positions): int {
        $ap = $positions[$a['asset_id']]['position']??[PHP_INT_MAX,$a['receipt_id']];
        $bp = $positions[$b['asset_id']]['position']??[PHP_INT_MAX,$b['receipt_id']];
        return ($ap <=> $bp) ?: ($a['asset_id'] <=> $b['asset_id']);
    });
    foreach ($takes as &$take) {
        $duration = $take['duration_ms'];
        $clip = $positions[$take['asset_id']]['clip']??[];
        $start = vp3_video_rough_cut_ms_v1($clip['trim_start']??0);
        $length = vp3_video_rough_cut_ms_v1($clip['duration']??0);
        $trimEnd = vp3_video_rough_cut_ms_v1($clip['trim_end']??0);
        $end = min($duration, $trimEnd > $start ? $trimEnd : $duration, $length > 0 ? $start + $length : $duration);
        $valid = $end - $start >= VP3_VIDEO_ROUGH_CUT_MIN_MS_V1;
        $take['in_ms'] = $valid ? $start : 0;
        $take['out_ms'] = $valid ? $end : $duration;
        $take['media_url'] = media_studio_asset_url($take['asset_id']);
        unset($take['receipt_id']);
    }
    unset($take);
    return ['project'=>['id'=>$project['project_id'],'title'=>$project['title'],'revision'=>$project['revision']],'takes'=>array_values($takes)];
}

function vp3_video_rough_cut_selection_v1(mixed $value): array
{
    if (!is_array($value) || !array_is_list($value) || !$value || count($value)>VP3_VIDEO_ROUGH_CUT_MAX_CLIPS_V1) {
        throw new RuntimeException('Select up to 300 approved takes.',422);
    }
    $selected = [];
    $keys = ['asset_id','review_revision','duration_ms','in_ms','out_ms'];
    foreach ($value as $take) {
        if (!is_array($take) || array_diff(array_keys($take),$keys)) throw new RuntimeException('Invalid take selection.',422);
        foreach ($keys as $key) {
            if (!is_int($take[$key]??null)) throw new RuntimeException('Choose valid trim times.',422);
        }
        $id = $take['asset_id'];
        if ($id < 1 || isset($selected[$id]) || $take['review_revision'] < 1 || $take['in_ms'] < 0
            || $take['out_ms'] - $take['in_ms'] < VP3_VIDEO_ROUGH_CUT_MIN_MS_V1
            || $take['out_ms'] > $take['duration_ms'] || $take['duration_ms'] > VP3_VIDEO_ROUGH_CUT_MAX_MS_V1) {
            throw new RuntimeException('Choose a valid, distinct range for each selected take.',422);
        }
        $selected[$id] = array_replace(array_fill_keys($keys,0),$take);
    }
    return $selected;
}

function vp3_video_rough_cut_result_v1(array $project, bool $replayed): array
{
    return ['draft'=>['id'=>$project['project_id'],'title'=>$project['title'],
        'editor_url'=>url('/video-editor.php?project='.$project['project_id'])],'replayed'=>$replayed];
}

function vp3_video_rough_cut_save_v1(PDO $pdo, int $owner, int $projectId, array $input, callable $authority, ?array $storyScope=null): array
{
    $revision = $input['project_revision']??null;
    $operation = $input['operation_id']??null;
    if (!is_string($revision) || !preg_match('/^[a-f0-9]{64}$/D',$revision)
        || !is_string($operation) || !preg_match('/^[a-f0-9]{32}$/D',$operation)) {
        throw new RuntimeException('Reload the project before saving a draft.',422);
    }
    $selected = vp3_video_rough_cut_selection_v1($input['takes']??null);
    $identity=[$projectId,$revision,array_values($selected)];
    if ($storyScope!==null) $identity[]=$storyScope;
    $hash = hash('sha256',json_encode($identity,JSON_THROW_ON_ERROR));

    return vp3_phone_transaction_v1($pdo,static function() use ($pdo,$owner,$projectId,$revision,$operation,$selected,$hash,$authority,$storyScope): array {
        $authority(true);
        if ($storyScope!==null) {
            [$project,$current]=vp3_video_rough_cut_story_context_v1($pdo,$owner,$storyScope,true);
        }
        $receipt = $pdo->prepare('SELECT request_hash,draft_project_id FROM vp3_video_rough_cut_saves_v1 WHERE owner_user_id=? AND operation_id=?');
        $receipt->execute([$owner,$operation]);
        $prior = $receipt->fetch(PDO::FETCH_ASSOC);
        if ($prior) {
            if (!hash_equals($prior['request_hash'],$hash)) throw new RuntimeException('This draft request changed. Reload the project.',409);
            $draft = vp3_video_project_row_v1($pdo,$owner,(int)$prior['draft_project_id']);
            if (!$draft) throw new RuntimeException('The saved draft was deleted. Reload the project to start another.',409);
            return vp3_video_rough_cut_result_v1(vp3_video_project_snapshot_v1($draft),true);
        }
        if ($storyScope===null) {
            $row = vp3_video_project_row_v1($pdo,$owner,$projectId,true);
            if (!$row) throw new RuntimeException('Video project not found.',404);
            $project = vp3_video_project_snapshot_v1($row);
            $current = vp3_video_rough_cut_candidates_v1($pdo,$owner,$projectId,array_keys($selected));
        }
        if (!hash_equals($project['revision'],$revision)) throw new RuntimeException(
            $storyScope===null?'The source project changed. Reload its approved takes.':'The shot order or approved takes changed. Reload the story.',409);
        $timeline = [];
        $start = 0;
        foreach ($selected as $id => $take) {
            $source = $current[$id]??null;
            if (!$source || $source['review_revision'] !== $take['review_revision']) {
                throw new RuntimeException('A selected take changed or is no longer approved. Reload the project.',409);
            }
            if ($source['duration_ms'] > 0 && $take['duration_ms'] > $source['duration_ms']) {
                throw new RuntimeException('A trim extends past its take. Review the range.',422);
            }
            $length = $take['out_ms'] - $take['in_ms'];
            if ($start + $length > VP3_VIDEO_ROUGH_CUT_MAX_MS_V1) throw new RuntimeException('A draft timeline can run up to 24 hours.',422);
            $timeline[] = [
                'id'=>'rough-cut-'.$id, 'source_kind'=>'asset', 'source_id'=>$id, 'media_type'=>'video',
                'title'=>$source['title'], 'start'=>$start/1000, 'duration'=>$length/1000,
                'trim_start'=>$take['in_ms']/1000, 'trim_end'=>$take['out_ms']/1000,
                'volume'=>1, 'opacity'=>1, 'lane'=>0, 'order'=>count($timeline),
            ];
            $start += $length;
        }
        $settings = $project['settings'];
        $title = mb_substr($project['title'],0,178).' · rough cut';
        $draft = vp3_video_project_write_v1($pdo,$owner,0,$title,[
            'width'=>max(320,min(3840,(int)($settings['width']??1920))),
            'height'=>max(240,min(2160,(int)($settings['height']??1080))),
            'fps'=>max(12,min(60,(int)($settings['fps']??30))),
        ],$timeline,'');
        $save = $pdo->prepare('INSERT INTO vp3_video_rough_cut_saves_v1(owner_user_id,operation_id,request_hash,draft_project_id) VALUES(?,?,?,?)');
        $save->execute([$owner,$operation,$hash,$draft['project_id']]);
        return vp3_video_rough_cut_result_v1($draft,false);
    });
}
