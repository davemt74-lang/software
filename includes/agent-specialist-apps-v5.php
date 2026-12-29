<?php
declare(strict_types=1);

require_once __DIR__.'/agent-initiative-tools-v1.php';
require_once __DIR__.'/agent-initiative-app-suggestions-schedule-v1.php';

/** A review can explain a next step. It cannot create an invitation, approve code or grant app access. */
function vp3_group_c_advice_v5(array $evidence,array $direction=[]):array
{
    $apps=[];$work=[];$practice=[];
    foreach($evidence as $ref=>$source){
        $kind=$source['kind']??'';
        if($kind==='canvas_work'){
            $apps[$ref]=['active'=>$source['active_version']??null,'draft'=>$source['draft_version']??null,
                'next'=>isset($source['draft_version'])?'inspect_private_draft':'check_existing_route'];
        }elseif($kind==='canvas_improvement'){
            $work[$ref]=['next'=>'compare_target_revision','approval'=>'exact_private_change'];
        }elseif($kind==='email_canvas_opportunity'){
            $mail=$source['email_canvas']??[];
            $count=(int)($mail['thread_count']??0);
            $work[$ref]=['next'=>!empty($mail['discovery_qualified'])&&$count>=3&&($mail['deadline_day_count']??0)>=2
                ?'compare_recurring_work':'confirm_need','distinct_threads'=>$count,
                'manual_step'=>'Keep the owner’s final review of each deadline.'];
        }elseif($kind==='curiosity_finding'&&vp3_initiative_curiosity_app_opportunity_v1($source)){
            $work[$ref]=['next'=>'compare_confirmed_workflow'];
        }
    }
    foreach($direction['learning_progress']??[] as $lesson){
        if(count($practice)>=4)break;
        $practice[]=['next'=>match(true){
            ($lesson['last_correct']??null)===false=>'worked_example',
            empty($lesson['fresh_example'])=>'verify_fresh_example',
            $lesson['stage']==='completed'=>'application_reported',
            default=>'continue_practice',
        }];
    }
    if(!$apps&&!$work&&!$practice)return [];
    return ['inventory'=>'partial_metadata','apps'=>$apps,'work'=>$work,'practice'=>$practice,
        'rules'=>'Check an existing route, a hidden shortcut, missing access and unfinished private work before suggesting a new app. '
            .'Silence, a missing annotation or an incomplete inventory cannot establish absence. A lesson is no permission to build. '
            .'Compare distinct occurrences, effort saved and the value of manual review. Keep approval and publication separate.'];
}

/** Look past the planner's short list. A title match calls for comparison, never automatic editing. */
function vp3_canvas_existing_v5(PDO $db,array $user,array $principal,string $title):?array
{
    require_once __DIR__.'/agent-initiative-opportunity-sources-v1.php';
    $title=trim($title);
    if($title===''||!vp3_coding_canvas_ready_v1($db))return null;
    $q=$db->prepare("SELECT id FROM vp3_coding_canvases_v1 WHERE owner_user_id=? AND agent_id=?
        AND LOWER(title)=LOWER(?) ORDER BY id LIMIT 8");
    $q->execute([(int)$user['id'],(int)$principal['agent_id'],$title]);
    $keys=$q->fetchAll(PDO::FETCH_COLUMN);
    if(!$keys)return null;
    // Reuse the exact conversation, Knowledge, ownership and active-Agent policy checks.
    [, $inventory]=vp3_initiative_opportunity_canvases_v1($db,$user,$principal,$keys);
    foreach($inventory as $app){
        if(mb_strtolower($app['title'])!==mb_strtolower($title))continue;
        return ['next'=>isset($app['draft_version'])?'inspect_private_draft':'check_existing_route',
            'active'=>$app['active_version'],'draft'=>$app['draft_version'],'revision'=>$app['revision']];
    }
    return null;
}

/** Look at current private metadata only. No program text, saved row data or model responses enter this snapshot. */
function vp3_coding_review_v5(PDO $db,array $user,array $scope,int $offset):array
{
    require_once __DIR__.'/agent-initiative-opportunity-sources-v1.php';
    if(!vp3_coding_canvas_ready_v1($db)||!vp3_coding_canvas_checks_ready_v1($db))return ['unconfigured',[],0,false];
    $aid=$scope['agent_id'];
    $q=$db->prepare("SELECT id FROM vp3_coding_canvases_v1 WHERE owner_user_id=? AND agent_id=?
        AND draft_revision IS NOT NULL ORDER BY id LIMIT 13 OFFSET ".max(0,$offset));
    $q->execute([(int)$user['id'],$aid]);
    $keys=$q->fetchAll(PDO::FETCH_COLUMN);
    [$coverage,$apps]=vp3_initiative_opportunity_canvases_v1($db,$user,$scope['principal'],array_slice($keys,0,12));
    if(count($apps)!==min(12,count($keys)))$coverage='limited';
    $versions=[];
    foreach($apps as $ref=>$app){
        $id=substr($ref,strlen('canvas-work:'));
        $check=$db->prepare("SELECT artifact_hash,workflow_result_json FROM vp3_coding_canvas_versions_v1
            WHERE canvas_id=? AND revision=?");
        $check->execute([$id,$app['draft_version']]);
        $v=$check->fetch(PDO::FETCH_ASSOC);
        if(!$v){$coverage='limited';continue;}
        $report=vp3_coding_canvas_check_report_v1($v['workflow_result_json']);
        $status=$report['status']??'untested';
        if($report&&$report['source_hash']!==$v['artifact_hash'])$status='stale';
        $versions[$ref]=[$app['revision'],$status,$report['checks_hash']??null,$report['result']['failed_case']??null];
    }
    $next=count($keys)>12?$offset+12:0;
    return [$offset||$next?'limited':$coverage,$versions,$next,$coverage==='ready'];
}

/** The lease is independent of other specialists and OB1. Their availability never substitutes for this read. */
function vp3_app_discovery_v5(PDO $db,array $user,array $binding,string $role,array $claim):array
{
    if($db->inTransaction()||empty($binding['enabled'])||!in_array($role,['education','coding','app-suggestions'],true))
        throw new LogicException('Invalid private review.');
    return vp3_initiative_in_scope_v1($user,vp3_initiative_binding_agent_v1($binding),static function()use($db,$user,$binding,$role,$claim){
        $live=vp3_initiative_access_v1($db,$user,$binding);
        vp3_specialist_runtime_assert_v1($db,$live,$role,true,$claim['stamp']);
        $scope=vp3_initiative_tools_scope_v1($db,$live,$binding);
        $lookups=[];
        $versions=[];$state='ready';$offset=$claim['review_offset']??0;$next=0;
        if($role==='education'){
            require_once __DIR__.'/agent-discovery-v1.php';
            require_once __DIR__.'/agent-education-v1.php';
            $row=vp3_discovery_read_v1($db,$live,$binding);
            if(!$row||!empty($row['body']['paused'])||!personal_knowledge_available($live)||!table_exists('agent_education_lessons_v1')){
                $state='unconfigured';
            }else{
                $lessons=vp3_education_lessons_v1($db,$live,$scope['agent_id'],$scope['conversation_id'],0,$offset,false,true,$page,true);
                if($page['more'])$next=$offset+12;
                if($page['invalid'])$state='limited';
                foreach($lessons as $lesson){
                    foreach($lesson['from'] as $id){
                        if($id!=='chat'&&(!isset(vp3_specialist_catalog_v1()[$id])||!vp3_specialist_runtime_access_v1($db,$live,$id,true)['allowed'])){
                            $state='limited';continue 2;
                        }
                    }
                    $versions[$lesson['id']]=[$lesson['version'],$lesson['stage'],$lesson['fresh_example']];
                }
            }
            $pageComplete=$state==='ready';
            if($pageComplete&&($offset||$next))$state='limited';
        }elseif($role==='coding'){
            [$state,$versions,$next,$pageComplete]=vp3_coding_review_v5($db,$live,$scope,$offset);
            require_once __DIR__.'/agent-specialist-delivery-v5.php';
            [$repairs,$reports,$after,,$complete]=vp3_delivery_repair_page_v12($db,$scope,$offset);
            $lookups=['source_keys'=>array_keys($reports),'page_priority'=>(bool)$reports];
            if($repairs!=='unconfigured'){
                foreach($reports as $key=>$report)$versions['repair:'.$key]=$report['source_revision'];
                $next=max($next,$after);
                $pageComplete=$complete&&($pageComplete||$state==='unconfigured');
                $state=$offset||$next||!$pageComplete?'limited':'ready';
            }
        }else{
            $coverage=[];
            $items=[];
            try{$items=vp3_initiative_email_canvas_evidence_v1($db,$live,$binding);}
            catch(RuntimeException|JsonException $error){$coverage['mail']='unavailable';}
            try{$items+=array_filter(vp3_initiative_curiosity_evidence_v1($db,$scope,null,$coverage),'vp3_initiative_curiosity_app_opportunity_v1');}
            catch(RuntimeException|JsonException $error){$coverage['curiosity']='unavailable';}
            $feedback=vp3_initiative_canvas_feedback_v1($db,$live,$scope['agent_id'],$items);
            foreach($items as $ref=>$item){
                if(($feedback[$ref]['disposition']??'')==='suppress')continue;
                $versions[$ref]=$item['revision'];
            }
            if(in_array('unavailable',$coverage,true))$state=$versions||in_array('ready',$coverage,true)?'limited':'unavailable';
            elseif(in_array('limited',$coverage,true))$state='limited';
            elseif(!$versions&&!in_array('ready',$coverage,true))$state='unconfigured';
        }
        vp3_specialist_runtime_assert_v1($db,$live,$role,true,$claim['stamp']);
        ksort($versions);
        return $lookups+['role'=>$role,'coverage'=>$state,'found'=>count($versions),
            'evidence'=>hash('sha256',json_encode([$role,$state,$versions],JSON_THROW_ON_ERROR))]
            +($role==='app-suggestions'?[]:['review_offset'=>$next,'more_records'=>$next>0,
                'source_page'=>$offset,'page_complete'=>$pageComplete]);
    });
}
