<?php
declare(strict_types=1);
require_once __DIR__.'/agent-task-controls-v1.php';

function vp3_training_first_list_install_v1(PDO $pdo): void
{
    $suffix = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME)==='sqlite' ? '' : ' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4';
    $pdo->exec("CREATE TABLE IF NOT EXISTS specialist_training_first_list_v1 (
        owner_user_id INT UNSIGNED PRIMARY KEY, list_id BIGINT NOT NULL, task_id BIGINT NOT NULL,
        stage INTEGER NOT NULL, best_stage INTEGER NOT NULL, revision CHAR(32) NOT NULL,
        FOREIGN KEY(owner_user_id) REFERENCES users(id) ON DELETE CASCADE
    )".$suffix);
}

function vp3_training_first_list_progress_v1(PDO $pdo, int $owner): array
{
    $q = $pdo->prepare('SELECT list_id,task_id,stage,best_stage,revision FROM specialist_training_first_list_v1 WHERE owner_user_id=?');
    $q->execute([$owner]);
    return $q->fetch(PDO::FETCH_ASSOC) ?: ['list_id'=>0,'task_id'=>0,'stage'=>0,'best_stage'=>0,'revision'=>''];
}

function vp3_training_first_list_change_v1(PDO $pdo, array $user, array $principal, array $input): void
{
    vp3_specialist_management_begin_v1($pdo);
    try {
        $live = vp3_specialist_management_owner_v1($pdo,$user,true);
        if (!vp3_specialist_management_access_v1($pdo,$live,'tasks')['allowed']) throw new RuntimeException('Enable Tasks & Lists to practice.',403);
        vp3_task_controls_scope_v1($pdo,$live,$principal,0);
        $owner = (int)$live['id'];
        $progress = vp3_training_first_list_progress_v1($pdo,$owner);
        if (($input['revision'] ?? null) !== $progress['revision']) throw new RuntimeException('Your progress changed. Reopen the lesson to continue.',409);
        $stage = (int)$progress['stage'];
        $list = (int)$progress['list_id'];
        $task = (int)$progress['task_id'];
        $revision = bin2hex(random_bytes(16));
        $command = ['request_id'=>'training-'.$revision];
        if (($input['step'] ?? '') === 'restart' && $stage > 0) {
            $stage = $list = $task = 0;
        } else {
            $steps = ['create','add','complete','reopen'];
            if (!isset($steps[$stage]) || ($input['step'] ?? null) !== $steps[$stage]) throw new RuntimeException('Choose the current lesson step.',409);
            if ($stage > 0) vp3_task_controls_record_v1($pdo,$live,$principal,'list',$list);
            if ($stage >= 2) {
                $item = vp3_task_controls_record_v1($pdo,$live,$principal,'task',$task);
                if (!in_array($list,array_map('intval',array_column($item['lists'],'id')),true)) throw new RuntimeException('The item moved out of the practice list. Restore it or start a new practice list.',409);
            }
            if ($stage < 2) {
                $command += ['action'=>'save','kind'=>$stage === 0 ? 'list' : 'task','title'=>$input['title'] ?? ''];
                if ($stage === 1) $command['list_id'] = $list;
                $saved = vp3_task_controls_execute_v1($pdo,$live,$principal,0,$command)['record'];
                if ($stage === 0) $list = (int)$saved['id'];
                else $task = (int)$saved['id'];
            } elseif ($stage === 2 && $item['status'] !== 'completed') {
                $changed = vp3_task_controls_execute_v1($pdo,$live,$principal,0,$command+['action'=>'status','kind'=>'task','id'=>$task,'revision'=>$item['revision'],'status'=>'completed']);
                if ($changed['record']['status'] !== 'completed') throw new RuntimeException('Task completion could not be verified.',409);
            } elseif ($stage === 3 && $item['status'] !== 'completed') {
                throw new RuntimeException('Complete the item in Tasks & Lists before reopening it here.',409);
            }
            ++$stage;
        }
        $args = [$list,$task,$stage,max($stage,(int)$progress['best_stage']),$revision,$owner];
        $sql = $progress['revision'] === '' ? 'INSERT INTO specialist_training_first_list_v1(list_id,task_id,stage,best_stage,revision,owner_user_id) VALUES(?,?,?,?,?,?)'
            : 'UPDATE specialist_training_first_list_v1 SET list_id=?,task_id=?,stage=?,best_stage=?,revision=? WHERE owner_user_id=?';
        $pdo->prepare($sql)->execute($args);
        if (($stage===0 || $stage===4) && table_exists('specialist_training_reminders_v1')) {
            require_once __DIR__.'/specialist-training-calendar-v1.php';
            vp3_training_clear_reminder_v1($pdo,$owner,'first-list',(string)$progress['list_id']);
        }
        $pdo->commit();
    } catch (Throwable $error) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $error;
    }
}
