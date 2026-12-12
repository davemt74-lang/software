<?php
declare(strict_types=1);
require_once __DIR__.'/agent-specialist-management-v1.php';
require_once __DIR__.'/specialist-training-v1.php';
require_once __DIR__.'/specialist-training-curriculum-v1.php';
require_once __DIR__.'/phone-workspace-v1.php';
require_once __DIR__.'/specialist-training-calendar-v1.php';

/** Only eligible, still-assigned numbers may supply a lesson resume link. Tests never award credit. */
function vp3_training_operator_card_v1(PDO $pdo, array $user, array &$sessions=[]): array
{
    $card = ['total'=>4,'best'=>0,'action'=>'','url'=>'','note'=>''];
    if (!table_exists('specialist_training_runs_v1')) {
        $card['note'] = 'Run the Cloud database upgrade to enable this lesson.';
        return $card;
    }
    $q = $pdo->prepare("SELECT MAX(stage) FROM specialist_training_runs_v1 WHERE owner_user_id=? AND lesson=? AND mode='learn'");
    $q->execute([$user['id'],VP3_TRAINING_INCOMING_V1]);
    $card['best'] = (int)$q->fetchColumn();
    try {
        $scope = vp3_phone_workspace_scope_v1($pdo,$user,[]);
        $lines = vp3_phone_workspace_numbers_v1($pdo,$scope);
    } catch (VP3PhoneWorkspaceException $e) {
        $card['note'] = $e->getMessage();
        return $card;
    }
    if (!$lines) { $card['note']='An administrator must assign a phone number to your account.'; return $card; }
    $keys = array_map('vp3_training_line_key_v1',$lines);
    $marks = implode(',',array_fill(0,count($keys),'?'));
    $q = $pdo->prepare("SELECT number_id,stage,run_id FROM specialist_training_runs_v1 WHERE owner_user_id=? AND lesson=? AND mode='learn' AND line_key IN ($marks) ORDER BY updated_epoch DESC,started_epoch DESC,run_id DESC LIMIT 1");
    $q->execute([$user['id'],VP3_TRAINING_INCOMING_V1,...$keys]);
    $run = $q->fetch(PDO::FETCH_ASSOC);
    $sql="SELECT number_id,stage,run_id,started_epoch FROM specialist_training_runs_v1 WHERE owner_user_id=? AND lesson=? AND mode='learn' AND line_key IN ($marks) AND stage<4 ORDER BY updated_epoch DESC";
    foreach (vp3_training_rows_v1($pdo,$sql,[$user['id'],VP3_TRAINING_INCOMING_V1,...$keys]) as $attempt) {
        $link=url('/specialist-training.php').'?'.http_build_query(['number_id'=>$attempt['number_id'],'run'=>$attempt['run_id']]);
        $sessions['incoming'][$attempt['run_id']]=['stage'=>$attempt['stage'],'url'=>$link,'detail'=>gmdate('M j, H:i \U\T\C',(int)$attempt['started_epoch'])];
    }
    $params = ['number_id'=>$run['number_id'] ?? vp3_phone_workspace_selected_v1($pdo,$scope,$lines)];
    if ($run) $params['run'] = $run['run_id'];
    $card['url'] = url('/specialist-training.php').'?'.http_build_query($params);
    $card['action'] = !$run ? 'Open lesson' : ((int)$run['stage'] === 4 ? 'Review lesson' : 'Resume lesson');
    return $card;
}

/** Optional shared-shopping module. A staged code/database rollout keeps other lessons available. */
function vp3_training_shopping_card_v1(PDO $pdo, int $owner, array &$sessions=[]): ?array
{
    if (!is_file(__DIR__.'/task-shopping-training-v1.php')) return null;
    $card = ['total'=>3,'best'=>0,'action'=>'','url'=>'','note'=>''];
    if (!table_exists('specialist_training_shopping_v1')) {
        $card['note']='Run the Cloud database upgrade to enable this lesson.';
        return $card;
    }
    $scope = " FROM specialist_training_shopping_v1 s WHERE s.owner_user_id=? AND
        (s.agent_scope_id=0 OR EXISTS(SELECT 1 FROM user_agents a WHERE a.id=s.agent_scope_id AND a.owner_user_id=s.owner_user_id AND a.is_active=1))";
    $checkpoints = '((claim_event IS NOT NULL) + (approval_message IS NOT NULL) + (pickup_event IS NOT NULL))';
    // Earned credit belongs to the owner even after the practice agent is retired.
    $q = $pdo->prepare('SELECT MAX('.$checkpoints.') FROM specialist_training_shopping_v1 WHERE owner_user_id=?');
    $q->execute([$owner]); $card['best']=(int)$q->fetchColumn();
    $q = $pdo->prepare('SELECT s.list_id,s.agent_scope_id,'.$checkpoints.' AS completed'.$scope.' ORDER BY s.list_id DESC LIMIT 1');
    $q->execute([$owner]); $latest=$q->fetch(PDO::FETCH_ASSOC);
    $card['url']=url('/specialist-training.php').'?'.http_build_query(['lesson'=>'shared-shopping','agent'=>(int)($latest['agent_scope_id'] ?? 0),'list'=>$latest['list_id'] ?? null]);
    foreach (vp3_training_rows_v1($pdo,'SELECT s.list_id,s.agent_scope_id,'.$checkpoints.' AS stage'.$scope.' AND pickup_event IS NULL ORDER BY s.list_id DESC',[$owner]) as $attempt) {
        $id=(int)$attempt['list_id'];
        $link=url('/specialist-training.php').'?'.http_build_query(['lesson'=>'shared-shopping','agent'=>$attempt['agent_scope_id'],'list'=>$id]);
        $sessions['shared-shopping'][$id]=['stage'=>$attempt['stage'],'url'=>$link,'detail'=>'Practice list #'.$id];
    }
    $card['action']=!$latest ? 'Open lesson' : ((int)$latest['completed']===3 ? 'Review lesson' : 'Resume lesson');
    return $card;
}

function vp3_training_dashboard_v1(PDO $pdo, array $user, array &$sessions=[]): array
{
    $user = vp3_specialist_management_owner_v1($pdo,$user);
    $state = vp3_specialist_management_state_v1($pdo,$user);
    $courses = ['operator'=>['incoming'=>vp3_training_operator_card_v1($pdo,$user,$sessions)]];
    $tasks = ['total'=>4,'best'=>0,'url'=>'','action'=>'','note'=>''];
    if (table_exists('specialist_training_first_list_v1')) {
        $q=$pdo->prepare('SELECT stage,best_stage,list_id FROM specialist_training_first_list_v1 WHERE owner_user_id=?');
        $q->execute([$user['id']]); $progress=$q->fetch(PDO::FETCH_ASSOC);
        $tasks['best']=(int)($progress['best_stage'] ?? 0);
        $tasks['action']=!$progress || !(int)$progress['stage'] ? 'Open lesson' : ((int)$progress['stage']===4 ? 'Review lesson' : 'Resume lesson');
        $tasks['url']=url('/specialist-training-first-list.php');
        if (!empty($progress['list_id'])) $tasks['url'].='?list='.(int)$progress['list_id'];
        if ($progress && (int)$progress['stage']>0 && (int)$progress['stage']<4) {
            $sessions['first-list'][$progress['list_id']]=['stage'=>$progress['stage'],'url'=>$tasks['url'],'detail'=>''];
        }
    } else $tasks['note']='Run the Cloud database upgrade to enable this lesson.';
    $courses['tasks']['first-list']=$tasks;
    $shopping=vp3_training_shopping_card_v1($pdo,(int)$user['id'],$sessions);
    if ($shopping) $courses['tasks']['shared-shopping']=$shopping;
    $planning=['total'=>4,'best'=>0,'url'=>'','action'=>'Open lesson','note'=>''];
    if (table_exists('specialist_training_planning_v1') && user_calendar_schema_ready_v1300($pdo)) {
        $page=url('/specialist-training-planning.php');
        $planning['url']=$page;
        $attempts=vp3_training_rows_v1($pdo,"SELECT p.event_id,p.stage,e.status FROM specialist_training_planning_v1 p
            LEFT JOIN user_calendar_events e ON e.id=p.event_id AND e.owner_user_id=p.owner_user_id WHERE p.owner_user_id=? ORDER BY p.event_id DESC",[$user['id']]);
        foreach ($attempts as $attempt) {
            $stage=(int)$attempt['stage']; $id=(int)$attempt['event_id'];
            $planning['best']=max($planning['best'],$stage);
            if ($stage===4 && $planning['action']==='Open lesson') {
                $planning['action']='Review lesson'; $planning['url']=$page.'?event='.$id;
            }
            if ($stage<4 && $attempt['status']==='active') $sessions['reschedule'][$id]=['stage'=>$stage,'url'=>$page.'?event='.$id,'detail'=>'Practice event #'.$id];
        }
        if (!empty($sessions['reschedule'])) {
            $planning['action']='Resume lesson'; $planning['url']=reset($sessions['reschedule'])['url'];
        }
    } else $planning['note']='Run the Cloud database upgrade to enable this lesson.';
    $courses['planning']['reschedule']=$planning;
    $practice=$checked=0;
    if(table_exists('agent_education_lessons_v1')&&personal_capability_has_v242('personal_knowledge.access',$user)){
        $q=$pdo->prepare("SELECT l.progress_json FROM agent_education_lessons_v1 l JOIN knowledge_items k ON k.id=l.knowledge_id
            AND k.created_by_user_id=l.owner_user_id WHERE l.owner_user_id=? AND k.knowledge_scope='personal'
            AND k.visibility='private' AND k.is_published=0 ORDER BY l.updated_epoch DESC LIMIT 100");
        $q->execute([(int)$user['id']]);
        while($json=$q->fetchColumn()){
            $p=json_decode($json,true);
            if(!empty($p['attempts']))$practice=1;
            if(!empty($p['correct']))$checked=1;
            if($checked)break;
        }
    }
    $courses['education']['learning-practice']=['total'=>1,'best'=>$practice,'url'=>url('/chat.php?education=home'),
        'action'=>'Open Education','note'=>'Choose a saved exercise, change an input and compare the two results.'];
    $courses['education']['learning-check']=['total'=>1,'best'=>$checked,'url'=>url('/chat.php?education=home'),
        'action'=>'Check understanding','note'=>'Save a practice attempt to unlock a check and an application to your own work.'];
    $curriculum=vp3_training_curriculum_v1();
    $cards=[];
    foreach ($state['specialists'] as $row) {
        $id=$row['id'];
        $lessons=[]; $planned=[];
        foreach ($curriculum[$id] ?? [] as $lessonId=>$title) {
            if (isset($courses[$id][$lessonId])) $lessons[$lessonId]=$courses[$id][$lessonId]+['lesson'=>$title];
            else $planned[$lessonId]=$title;
        }
        if ($id==='tasks' && (!$row['active'] || !personal_capability_has_v242('agent_brain.access',$user))) {
            foreach ($lessons as $index=>$lesson) {
                $lessons[$index]['url']='';
                $lessons[$index]['note']='Tasks & Lists and Agent Brain access are required for this lesson.';
            }
        }
        if ($id==='education' && !$row['active']){
            foreach($lessons as $index=>$lesson)$lessons[$index]['note']='Enable Education in Chat specialist settings to begin.';
        }
        if ($id==='planning' && !$row['active']) {
            $lessons['reschedule']['url']='';
            $lessons['reschedule']['note']='Enable Planning to practice.';
        }
        foreach ($lessons as $key=>$course) {
            if (!$course['url']) unset($sessions[$key]);
            foreach ($sessions[$key]??[] as $attempt=>$item) {
                $sessions[$key][$attempt]+=['name'=>$course['lesson'],'total'=>$course['total'],'specialist'=>$row['display_name']];
            }
        }
        $cards[$id]=['name'=>$row['display_name'],'label'=>$row['label'],'id'=>$id,'description'=>$row['description'],
            'photo'=>(int)$row['photo_asset_id'],'admin_only'=>$row['admin_only'],'active'=>$row['active'],'available'=>$row['available'],
            'proactive'=>$row['activity_mode']==='proactive','planned'=>$planned, 'courses'=>$lessons,'edit'=>url('/chat.php').'?edit_specialist='.rawurlencode($id)];
    }
    return $cards;
}

/** Prefer a saved attempt over an unstarted lesson. Never recommend repeating earned credit. */
function vp3_training_suggestion_v1(array $cards, array $sessions): ?array
{
    $first = null;
    foreach (['tasks','planning','operator'] as $id) {
        $card = $cards[$id] ?? null;
        if (!$card || !$card['active'] || !$card['proactive']) continue;
        foreach ($card['courses'] as $key=>$course) {
            if (!$course['url'] || $course['best'] >= $course['total']) continue;
            $attempts = $sessions[$key] ?? [];
            $session = reset($attempts);
            $stage = (int)($session['stage'] ?? 0);
            $suggestion = ['lesson'=>$course['lesson'],'url'=>$session['url'] ?? $course['url'],
                'action'=>$session?'Continue':'Start','next'=>vp3_training_steps_v1($key)[$stage],
                'stage'=>$stage,'total'=>$course['total']];
            if ($session) return $suggestion;
            $first ??= $suggestion;
        }
    }
    return $first;
}

/** Re-evaluate the suggestion for today's private briefing so stale attempts disappear on reopen. */
function vp3_training_brief_suggestion_v1(PDO $pdo,array $user,int $agent,int $conversation): ?array
{
    try {
        require_once __DIR__.'/private-owner-chat-v1.php';
        vp3_private_owner_chat_scope_v1($pdo,$user,$agent,$conversation,false,true);
        $sessions=[];
        $cards=vp3_training_dashboard_v1($pdo,$user,$sessions);
        return vp3_training_suggestion_v1($cards,$sessions);
    } catch (Throwable $e) {
        return null;
    }
}
