<?php
declare(strict_types=1);

require_once __DIR__.'/agent-specialist-evidence-v5.php';

const VP3_CREATIVE_ROLES_V5=['production','video','media','image-generator'];

/** A report is private evidence for OB1. It is never a playable item, tool request or release permission. */
function vp3_creative_report_v5(string $role,string $kind,array $proof,array $details):array
{
    $report=['specialist'=>$role,'state'=>'ready','source_kind'=>$kind,'source_revision'=>vp3_role_hash_v3($proof),
        'private_review'=>true]+$details;
    return [vp3_role_hash_v3($report)=>$report];
}

/** Compare each draft only with the inputs actually selected for it. No preview/render runs in this reader. */
function vp3_video_dependencies_v5(PDO $db,int $owner,array $task,?array $source):array
{
    if(!schema_metadata_table_exists($db,'vp3_story_cut_inputs_v5'))return [];
    require_once __DIR__.'/video-project-state-v1.php';
    $q=$db->prepare('SELECT i.asset_id,i.source_revision,i.in_ms,i.out_ms,p.id,p.title,p.user_id,p.settings_json,p.timeline_json
        FROM vp3_story_cut_inputs_v5 i JOIN video_editor_projects p ON p.user_id=i.owner_user_id AND p.id=i.project_id
        WHERE i.owner_user_id=? AND i.task_id=? ORDER BY p.id DESC LIMIT 9');
    $q->execute([$owner,$task['id']]);
    $result=[];
    foreach($q->fetchAll(PDO::FETCH_ASSOC) as $row){
        if(count($result)>=8){$result[]=['status'=>'more_cuts'];break;}
        $clips=json_decode($row['timeline_json'],true);
        $item=['draft'=>(int)$row['id'],'revision'=>vp3_video_project_revision_v1($row)];
        if(!is_array($clips)||!array_is_list($clips)||count($clips)>300){$result[]=$item+['status'=>'unverified'];continue;}
        $used=[];$changed=false;
        foreach($clips as $clip){
            if(($clip['source_kind']??'')!=='asset'||(int)($clip['source_id']??0)!==(int)$row['asset_id']||!empty($clip['muted'])||!empty($clip['lane_muted']))continue;
            $in=vp3_video_rough_cut_ms_v1($clip['trim_start']??0);
            $out=vp3_video_rough_cut_ms_v1($clip['trim_end']??0);
            if($out<=$in)$out=$in+vp3_video_rough_cut_ms_v1($clip['duration']??0);
            $changed=$changed||$in!==(int)$row['in_ms']||$out!==(int)$row['out_ms'];
            $used[]=['at_ms'=>vp3_video_rough_cut_ms_v1($clip['start']??0),'in_ms'=>$in,'out_ms'=>$out];
        }
        if(!$used)continue;
        $state=$row['source_revision']!==($source['source_revision']??null)?'take_changed':($changed?'range_changed':'same_input');
        if($state!=='same_input')$result[]=$item+['status'=>$state,'uses'=>count($used),'ranges'=>array_slice($used,0,4)];
    }
    return $result;
}

/**
 * A private phone submission can need review before it has a production. Skip assigned
 * work, decided takes and retake requests. A saved Chat receipt alone never means approval.
 */
function vp3_creative_video_inbox_v5(PDO $db,array $scope,int $offset):array
{
    $owner=(int)$scope['user']['id'];$agent=$scope['agent_id'];$cid=$scope['conversation_id'];
    if($cid<1||(function_exists('vp3_participant_scope_v1')&&vp3_participant_scope_v1()!==null))return ['unconfigured',[],0,[]];
    if($agent>0&&(!function_exists('user_data_policy_can_use_v236')||
        !user_data_policy_can_use_v236($db,$scope['principal'],$owner,'knowledge','phone-media',false)))return ['unconfigured',[],0,[]];
    foreach(['vp3_phone_media_submissions_v1','user_media_assets','vp3_phone_chat_turns_v1','chat_conversations','chat_messages'] as $table){
        if(!schema_metadata_table_exists($db,$table))return ['unconfigured',[],0,[]];
    }
    require_once __DIR__.'/phone-tracking-v1.php';
    require_once __DIR__.'/phone-media-review-v1.php';
    $unassigned=schema_metadata_table_exists($db,'vp3_production_tasks_v1')
        ?' AND NOT EXISTS (SELECT 1 FROM vp3_production_tasks_v1 t WHERE t.owner_user_id=s.owner_user_id
            AND (t.root_asset_id=s.asset_id OR t.latest_asset_id=s.asset_id))':'';
    $hasReviews=schema_metadata_table_exists($db,'vp3_phone_media_reviews_v1');
    $unreviewed=$hasReviews
        ?" AND NOT EXISTS (SELECT 1 FROM vp3_phone_media_reviews_v1 r WHERE r.owner_user_id=s.owner_user_id AND r.asset_id=s.asset_id AND r.state<>'received')":'';
    $q=$db->prepare("SELECT s.asset_id,s.receipt_id FROM vp3_phone_media_submissions_v1 s
        JOIN user_media_assets a ON a.id=s.asset_id AND a.user_id=s.owner_user_id AND a.media_type='video' AND a.source='phone_companion'
        WHERE s.owner_user_id=? AND s.agent_id=? AND s.conversation_id=? AND s.receipt_id>0 $unassigned $unreviewed
        ORDER BY s.receipt_id DESC,s.id LIMIT 13 OFFSET ".max(0,$offset));
    $q->execute([$owner,$agent,$cid]);
    $rows=$q->fetchAll(PDO::FETCH_ASSOC);$reports=[];$keys=[];$more=count($rows)>12;$partial=false;
    foreach(array_slice($rows,0,12) as $row){
        try{$source=vp3_phone_media_review_source_v1($db,$owner,(int)$row['asset_id']);}
        catch(RuntimeException $e){if(!in_array($e->getCode(),[403,404,409],true))throw $e;$partial=true;continue;}
        if((int)$source['agent_id']!==$agent||(int)$source['conversation_id']!==$cid||
            (int)$source['receipt_id']!==(int)$row['receipt_id']){$partial=true;continue;}
        $review=$hasReviews?vp3_phone_media_review_row_v1($db,$owner,(int)$row['asset_id']):null;
        if($review&&($review['state']!=='received'||!hash_equals($review['source_binding'],$source['binding']))){$partial=true;continue;}
        $proof=[$source['binding'],$review['revision']??null];
        $keys[]=vp3_role_hash_v3($proof);
        $reports+=vp3_creative_report_v5('video','private_submission',$proof,[
            'message_id'=>(int)$row['receipt_id'],'next'=>'Review the submitted clip against the brief before selecting it. Keep the original intact.']);
    }
    return vp3_evidence_page_v7($reports,$offset,$more?$offset+12:0,$keys,!$partial);
}

function vp3_creative_video_page_v5(PDO $db,array $scope,int $offset):array
{
    $shots=vp3_creative_capture_page_v5($db,$scope,'video',$offset);
    $inbox=vp3_creative_video_inbox_v5($db,$scope,$offset);
    if($inbox[0]==='unconfigured')return $shots;
    if($shots[0]==='unconfigured')return $inbox;
    return vp3_evidence_page_v7($shots[1]+$inbox[1],$offset,max($shots[2],$inbox[2]),
        [$shots[3],$inbox[3]],($shots[4]??false)&&($inbox[4]??false));
}

/** Unsent plans have no phone identity. Assigned takes additionally require the original private Agent and Chat. */
function vp3_creative_capture_page_v5(PDO $db,array $scope,string $role,int $offset):array
{
    $owner=(int)$scope['user']['id'];$agent=$scope['agent_id'];$cid=$scope['conversation_id'];
    foreach(['vp3_productions_v1','vp3_production_tasks_v1','vp3_production_stories_v1','vp3_story_shots_v1'] as $table){
        if(!schema_metadata_table_exists($db,$table))return ['unconfigured',[],0,[]];
    }
    if($agent>0&&(!function_exists('user_data_policy_can_use_v236')||
        !user_data_policy_can_use_v236($db,$scope['principal'],$owner,'knowledge','productions',false)))
        return ['unconfigured',[],0,[]];
    require_once __DIR__.'/production-workspace-v1.php';
    require_once __DIR__.'/agent-video-rough-cut-v1.php';
    // Keep the work per claim bounded. Reading a brief must never traverse the entire phone library.
    $q=$db->prepare("SELECT p.id AS production_id,p.revision AS brief_revision,s.revision AS story_revision,
        s.id AS story_id,a.id AS shot,a.media_type AS requested,a.title AS subject,t.id AS assignment
        FROM vp3_story_shots_v1 a JOIN vp3_production_stories_v1 s ON s.id=a.story_id
        JOIN vp3_productions_v1 p ON p.id=s.production_id AND p.owner_user_id=s.owner_user_id
        LEFT JOIN vp3_production_tasks_v1 t ON t.id=a.id AND t.production_id=p.id AND t.story_id=s.id AND t.owner_user_id=p.owner_user_id
        WHERE p.owner_user_id=? AND p.state='active' AND t.id IS NULL
        UNION ALL
        SELECT p.id,p.revision,s.revision,t.story_id,t.id,t.media_type,t.title,t.id
        FROM vp3_production_tasks_v1 t JOIN vp3_productions_v1 p ON p.id=t.production_id AND p.owner_user_id=t.owner_user_id
        LEFT JOIN vp3_production_stories_v1 s ON s.id=t.story_id AND s.production_id=p.id AND s.owner_user_id=t.owner_user_id
        WHERE p.owner_user_id=? AND p.state='active' AND t.state<>'cancelled' AND (t.story_id IS NULL OR s.id IS NOT NULL)
        AND ((t.agent_id=? AND t.conversation_id=?) OR (t.state='draft' AND t.conversation_id=0 AND t.agent_id=0))
        ORDER BY production_id,shot LIMIT 13 OFFSET ".max(0,$offset));
    $q->execute([$owner,$owner,$agent,$cid]);
    $rows=$q->fetchAll(PDO::FETCH_ASSOC);
    $partial=false;$next=count($rows)>12?$offset+12:0;
    $versions=[];$reports=[];
    foreach(array_slice($rows,0,12) as $row){
        $task=$row['assignment']?vp3_production_row_v1($db,$owner,'task',$row['assignment']):null;
        if($task&&($task['production_id']!==$row['production_id']||$task['story_id']!==$row['story_id']||
            $task['state']==='cancelled'||(!($task['state']==='draft'&&!(int)$task['conversation_id']&&!(int)$task['agent_id'])
                &&((int)$task['agent_id']!==$agent||(int)$task['conversation_id']!==$cid)))){
            $partial=true;continue;
        }
        $view=$task?vp3_production_task_view_v1($db,$owner,$task):[];
        $state=$view['state']??'unassigned';
        $cuts=[];$source=null;
        if($role==='video'){
            if(!$task&&$row['requested']!=='video')continue;
            if($task){
                $source=vp3_cut_source_v5($db,$owner,$task);
                $cuts=vp3_video_dependencies_v5($db,$owner,$task,$source);
                if(array_intersect(array_column($cuts,'status'),['more_cuts','unverified']))$partial=true;
            }
        }
        $proof=[$row,$state,$task['revision']??0,$task['assignment_revision']??0,$task['latest_asset_id']??0,
            $view['review']['revision']??0,$view['overdue']??false,$view['due_epoch']??0,$source['source_revision']??null,$cuts];
        $versions[]=vp3_role_hash_v3($proof);
        if($state==='completed'&&!$cuts&&($role==='production'||$source||$row['requested']==='photo'))continue;
        if($role==='video'&&$state==='completed'&&!$source)$state='source_unverified';
        $nextStep=match(true){
            (bool)$cuts=>'Review only the affected passages. Keep the private drafts and independent takes.',
            $state==='type_mismatch'=>'Request the correct media type before counting this shot.',
            $state==='submitted'=>'Review the current submission before selecting it.',
            $state==='unassigned'||$state==='draft'=>'Confirm the shot owner or choose a substitute.',
            default=>'Verify the outstanding capture and its handoff before relying on it.',
        };
        $reports+=vp3_creative_report_v5($role,'production_capture',$proof,[
            'shot_key'=>vp3_role_hash_v3([$owner,$row['production_id'],$row['story_id'],$row['shot']]),
            'subject'=>mb_substr($row['subject'],0,120),'requested'=>$row['requested'],'capture_state'=>$state,
            'due_epoch'=>(int)($view['due_epoch']??0),'overdue'=>!empty($view['overdue']),
            'affected_cuts'=>$cuts,'next'=>$nextStep]);
    }
    return vp3_evidence_page_v7($reports,$offset,$next,$versions,!$partial);
}

/** Personal listening supplies a private hypothesis, never a playback command or an artist statistic. */
function vp3_creative_listening_v5(PDO $db,array $scope,DateTimeImmutable $now):array
{
    require_once __DIR__.'/agent-initiative-native-music-v1.php';
    require_once __DIR__.'/agent-media-playback-v1.php';
    $owner=(int)$scope['user']['id'];
    if(!schema_metadata_table_exists($db,'track_play_sessions')||!schema_metadata_table_exists($db,'settings')
        ||!vp3_media_playback_history_allowed_v1($db,$scope['user'],$scope['principal'])
        ||vp3_native_music_research_grant_v1($db,$owner)==='')return ['unconfigured',[],0,[]];
    $coverage=[];
    $signals=vp3_initiative_native_music_evidence_v1($db,$scope,$now,null,$coverage,true,true);
    if(($coverage['native_artist_research']??null)!=='ready')return ['unavailable',[],0,[]];
    $reports=[];$versions=[];
    foreach($signals as $signal){
        $identity=$signal['archive_identity'];
        $versions[]=$signal['revision'];
        $reports+=vp3_creative_report_v5('media','listening_pattern',[$identity,$signal['revision']],[
            'artist'=>$signal['title'],'basis'=>'Separate qualified VP3 listening sessions in the same verified catalog.',
            'next'=>'Keep this listening pattern private. Check skips and declines before offering anything. Do not start playback, infer intent or change the master.']);
    }
    return ['ready',$reports,0,$versions];
}

/** A probe has no authority to queue a render or spend credits, even when Auto Create is enabled. */
function vp3_creative_visuals_v5(PDO $db,array $scope,array $binding,DateTimeImmutable $now):array
{
    require_once __DIR__.'/agent-initiative-media-image-source-v1.php';
    require_once __DIR__.'/agent-initiative-visual-findings-v1.php';
    $user=$scope['user'];$agent=$scope['agent_id'];
    if(!vp3_initiative_media_image_enabled_v1($db,$user,$agent))return ['unconfigured',[],0,[]];
    $coverage=[];$issues=[];
    $items=vp3_visual_finding($db,$user,$binding,$now,null,$issues);
    if(vp3_specialist_runtime_access_v1($db,$user,'media',true)['allowed'])
        $items+=vp3_initiative_media_image_evidence_v1($db,$user,$scope['principal'],$scope['conversation_id'],$now,null,$coverage);
    $versions=[];$reports=[];
    foreach($items as $source){
        $key=vp3_visual_subject_key_v5($source,$agent,$scope['conversation_id']);
        if(isset($versions[$key]))continue;
        $versions[$key]=$source['revision'];
        // A qualified play can supply a cue, but does not describe the purpose of a new picture.
        if(($source['kind']??'')!=='visual_finding')continue;
        $reports+=vp3_creative_report_v5('image-generator','visual_brief',[$key,$source['revision']],[
            'subject'=>$source['subject'],'origin'=>$source['origin'],'scene'=>$source['scene']??null,
            'next'=>'Check the intended audience and why a picture helps. Compare approved artwork first. A concept gives no likeness, spending or publication permission.']);
    }
    $partial=$issues||($coverage['media_images']??null)==='unavailable';
    return [$partial?($versions?'limited':'unavailable'):'ready',$reports,0,$versions];
}

function vp3_creative_page_v5(PDO $db,array $user,array $binding,string $role,int $offset,array $stamp):array
{
    return vp3_evidence_private_page_v5($db,$user,$binding,$role,$offset,$stamp,
        static function(array $scope)use($db,$binding,$role,$offset){
            $now=new DateTimeImmutable('now',new DateTimeZone('UTC'));
            return match($role){
                'production'=>vp3_creative_capture_page_v5($db,$scope,$role,$offset),
                'video'=>vp3_creative_video_page_v5($db,$scope,$offset),
                'media'=>vp3_creative_listening_v5($db,$scope,$now),
                'image-generator'=>vp3_creative_visuals_v5($db,$scope,$binding,$now),
            };
        });
}

/** The existing Media discovery also covers the catalog and connected listening providers. Keep both receipts. */
function vp3_creative_discovery_v5(PDO $db,array $user,array $binding,string $role,array $claim,?array $catalog=null):array
{
    $result=vp3_evidence_discovery_v5($db,$user,$binding,$role,$claim,'vp3_creative_page_v5',$role==='media',$catalog);
    return $result+['creative_page'=>$result['source_page'],'creative_keys'=>$result['source_keys']];
}

/** Store bounded hashes only. Re-read current source material in the original scope before every use. */
function vp3_creative_reports_v5(PDO $db,array $user,array $policy,array &$coverage):array
{
    return vp3_evidence_reports_v5($db,$user,$policy,$coverage,VP3_CREATIVE_ROLES_V5,'vp3_creative_page_v5');
}

/** Keep both specialists' proofs in their own reviews. Give OB1 one decision per matching capture. */
function vp3_creative_decisions_v5(array $reports):array
{
    $decisions=[];$byShot=[];
    foreach($reports as $key=>$report){
        if($report['source_kind']!=='production_capture'){$decisions[$key]=$report;continue;}
        $shot=vp3_role_hash_v3([$report['shot_key'],$report['subject'],$report['requested'],$report['capture_state'],$report['due_epoch']]);
        $first=$byShot[$shot]??null;
        if(!$first||!isset($decisions[$first])||$decisions[$first]['specialist']===$report['specialist']){
            $byShot[$shot]=$key;$decisions[$key]=$report;
            continue;
        }
        $other=$decisions[$first];unset($decisions[$first]);
        [$production,$video]=$report['specialist']==='production'?[$report,$other]:[$other,$report];
        $joint=$production;
        $joint['reviewed_by']=['production','video'];
        $joint['affected_cuts']=$video['affected_cuts'];
        if($joint['affected_cuts'])$joint['next']=$video['next'];
        $joint['source_revision']=vp3_role_hash_v3([$production['source_revision'],$video['source_revision']]);
        $decisions[vp3_role_hash_v3($joint)]=$joint;
    }
    return $decisions;
}
