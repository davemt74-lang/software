<?php
declare(strict_types=1);
require_once __DIR__.'/agent-specialist-management-v1.php';
require_once __DIR__.'/specialist-training-v1.php';
require_once __DIR__.'/phone-workspace-v1.php';

/** Only eligible, still-assigned numbers may supply a lesson resume link. Tests never award credit. */
function vp3_training_operator_card_v1(PDO $pdo, array $user): array
{
    $card = ['lesson'=>'Learn incoming calls','total'=>4,'best'=>0,'action'=>'','url'=>'','note'=>''];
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
    $params = ['number_id'=>$run['number_id'] ?? vp3_phone_workspace_selected_v1($pdo,$scope,$lines)];
    if ($run) $params['run'] = $run['run_id'];
    $card['url'] = url('/specialist-training.php').'?'.http_build_query($params);
    $card['action'] = !$run ? 'Open lesson' : ((int)$run['stage'] === 4 ? 'Review lesson' : 'Resume lesson');
    return $card;
}

/** Optional shared-shopping module. A staged code/database rollout keeps other lessons available. */
function vp3_training_shopping_card_v1(PDO $pdo, int $owner): ?array
{
    if (!is_file(__DIR__.'/task-shopping-training-v1.php')) return null;
    $card = ['lesson'=>'Practice a shared shopping trip','total'=>3,'best'=>0,'action'=>'','url'=>'','note'=>''];
    if (!table_exists('specialist_training_shopping_v1')) {
        $card['note']='Run the Cloud database upgrade to enable this lesson.';
        return $card;
    }
    $scope = " FROM specialist_training_shopping_v1 s WHERE s.owner_user_id=? AND
        (s.agent_scope_id=0 OR EXISTS(SELECT 1 FROM user_agents a WHERE a.id=s.agent_scope_id AND a.owner_user_id=s.owner_user_id AND a.is_active=1))";
    $checkpoints = '((claim_event IS NOT NULL) + (approval_message IS NOT NULL) + (pickup_event IS NOT NULL))';
    $q = $pdo->prepare('SELECT MAX('.$checkpoints.')'.$scope);
    $q->execute([$owner]); $card['best']=(int)$q->fetchColumn();
    $q = $pdo->prepare('SELECT s.agent_scope_id,'.$checkpoints.' AS completed'.$scope.' ORDER BY s.list_id DESC LIMIT 1');
    $q->execute([$owner]); $latest=$q->fetch(PDO::FETCH_ASSOC);
    $card['url']=url('/specialist-training.php').'?'.http_build_query(['lesson'=>'shared-shopping','agent'=>(int)($latest['agent_scope_id'] ?? 0)]);
    $card['action']=!$latest ? 'Open lesson' : ((int)$latest['completed']===3 ? 'Review lesson' : 'Resume lesson');
    return $card;
}

function vp3_training_dashboard_v1(PDO $pdo, array $user): array
{
    $user = vp3_specialist_management_owner_v1($pdo,$user);
    $state = vp3_specialist_management_state_v1($pdo,$user);
    $courses = ['operator'=>[vp3_training_operator_card_v1($pdo,$user)]];
    $tasks = ['lesson'=>'My first list','total'=>4,'best'=>0,'url'=>'','action'=>'','note'=>''];
    if (table_exists('specialist_training_first_list_v1')) {
        $q=$pdo->prepare('SELECT stage,best_stage FROM specialist_training_first_list_v1 WHERE owner_user_id=?');
        $q->execute([$user['id']]); $progress=$q->fetch(PDO::FETCH_ASSOC);
        $tasks['best']=(int)($progress['best_stage'] ?? 0);
        $tasks['action']=!$progress || !(int)$progress['stage'] ? 'Open lesson' : ((int)$progress['stage']===4 ? 'Review lesson' : 'Resume lesson');
        $tasks['url']=url('/specialist-training-first-list.php');
    } else $tasks['note']='Run the Cloud database upgrade to enable this lesson.';
    $courses['tasks']=[$tasks];
    $shopping=vp3_training_shopping_card_v1($pdo,(int)$user['id']);
    if ($shopping) $courses['tasks'][]=$shopping;
    $planned = [
        'planning'=>'Reschedule a practice event','research'=>'Trace a finding to its source',
        'production'=>'Save and reopen a story shot list','brainstorm'=>'Revise an idea after a new constraint',
        'curiosity'=>'Answer or defer an Agent question','profile'=>'Preview what a visitor can see',
        'media'=>'Reorder a queue and resume playback','gmail'=>'Draft a reply to an approved message',
        'github'=>'Find the blocking job on a pull request','coding'=>'Check a saved project revision',
        'app-suggestions'=>'Review and decide on an app suggestion','transcripts'=>'Review a transcript correction',
        'video'=>'Build a rough cut from approved takes','image-generator'=>'Revise an image from a reference',
        'annotation'=>'Reopen a saved highlight','canvas'=>'Save and reopen a canvas change',
        'mission'=>'Verify a mission checkpoint','connected-sites'=>'Read a site connection result',
        'advertising'=>'Test your first campaign','marketing'=>'Draft a campaign follow-up',
        'commerce'=>'Trace a test refund','eyes'=>'Start and stop a scoped sharing session',
        'location'=>'End sharing on a practice trip','development'=>'Review a workflow test result',
    ];
    $cards=[];
    foreach ($state['specialists'] as $row) {
        $id=$row['id'];
        $lessons=$courses[$id] ?? [];
        if ($id==='tasks' && (!$row['active'] || !personal_capability_has_v242('agent_brain.access',$user))) {
            foreach ($lessons as $index=>$lesson) {
                $lessons[$index]['url']='';
                $lessons[$index]['note']='Tasks & Lists and Agent Brain access are required for this lesson.';
            }
        }
        $cards[$id]=['name'=>$row['display_name'],'label'=>$row['label'],'id'=>$id,'description'=>$row['description'],
            'photo'=>(int)$row['photo_asset_id'],'admin_only'=>$row['admin_only'],'active'=>$row['active'],'available'=>$row['available'],
            'planned'=>$planned[$id] ?? '', 'courses'=>$lessons,'edit'=>url('/chat.php').'?edit_specialist='.rawurlencode($id)];
    }
    return $cards;
}
