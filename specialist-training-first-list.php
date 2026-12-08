<?php
declare(strict_types=1);
require __DIR__.'/includes/bootstrap.php';
require_once __DIR__.'/includes/specialist-training-first-list-v1.php';
require_once __DIR__.'/includes/agent-chat-boundary-v380.php';
require_once __DIR__.'/includes/knowledge-retrieval-v162.php';
require_once __DIR__.'/includes/participant-updates-v1.php';
header('Cache-Control: private, no-store');
$progress = null;
$list = $item = null;
$error = '';
try {
    $pdo = db();
    $user = vp3_specialist_management_owner_v1($pdo,current_user() ?: []);
    if (!vp3_specialist_management_access_v1($pdo,$user,'tasks')['allowed']) throw new RuntimeException('Enable Tasks & Lists to practice.',403);
    $principal = vp3_agent_chat_principal_v380($user,null);
    vp3_task_controls_scope_v1($pdo,$user,$principal,0);
    if (!table_exists('specialist_training_first_list_v1')) throw new RuntimeException('Run the Cloud database upgrade to enable this lesson.',503);
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        if (!verify_csrf() || ($_POST['owner_key'] ?? '') !== (string)$user['id']) throw new RuntimeException('Refresh the lesson before saving.',403);
        vp3_training_first_list_change_v1($pdo,$user,$principal,$_POST);
        header('Location: '.url('/specialist-training-first-list.php'),true,303);exit;
    }
    if ($_SERVER['REQUEST_METHOD'] !== 'GET') throw new RuntimeException('Use GET or POST.',405);
    $progress = vp3_training_first_list_progress_v1($pdo,(int)$user['id']);
    if (isset($_GET['list']) && (string)$_GET['list']!==(string)$progress['list_id']) {
        $progress=null;
        throw new RuntimeException('This practice list has been replaced.',404);
    }
    if ($progress['list_id']) $list = vp3_task_controls_record_v1($pdo,$user,$principal,'list',(int)$progress['list_id']);
    if ($progress['task_id']) $item = vp3_task_controls_record_v1($pdo,$user,$principal,'task',(int)$progress['task_id']);
} catch (Throwable $ex) {
    $code = $ex instanceof InvalidArgumentException ? 422 : (int)$ex->getCode();
    http_response_code(in_array($code,[403,404,405,409,422,503],true) ? $code : 503);
    $error = in_array($code,[403,404,405,409,422,503],true) && !$ex instanceof PDOException ? $ex->getMessage() : 'The lesson could not load. Refresh to retry.';
}
$steps = ['Create a list','Add an item','Mark the item complete','Reopen the saved list','Lesson completed'];
?><!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>My first list · Specialist Training</title><link rel="stylesheet" href="<?=e(url('/specialist-training.css'))?>"></head><body><main>
<nav><a href="<?=e(url('/specialist-training-dashboard.php'))?>">Specialist Training</a></nav><header><div>Tasks &amp; Lists</div><h1>My first list</h1></header>
<?php if ($error): ?><p role="alert"><?=e($error)?> <a href="<?=e(url('/specialist-training-first-list.php'))?>">Return to lesson</a></p><?php endif; ?>
<?php if ($progress): $stage=(int)$progress['stage']; ?>
<p>Practice on a real list in your main Agent workspace. You can leave after any step and resume here.</p>
<section><p><?=$stage?> of 4 checkpoints</p><h2><?=e($steps[$stage])?></h2>
<?php if ($list): ?><p>List · <?=e($list['title'])?></p><?php endif; ?>
<?php if ($item): ?><p>Item · <?=e($item['title'])?> (<?=e($item['status'])?>)</p><?php endif; ?>
<form method="post"><?=csrf_field()?><input type="hidden" name="owner_key" value="<?=e($user['id'])?>"><input type="hidden" name="revision" value="<?=e($progress['revision'])?>">
<?php if (!$error && $stage < 4): ?>
<?php if ($stage < 2): ?><label><?=e($stage===0?'List name':'Item name')?><input name="title" required maxlength="<?=$stage===0?120:180?>"></label><?php endif; ?>
<button name="step" value="<?=e(['create','add','complete','reopen'][$stage])?>"><?=e($steps[$stage])?></button>
<?php endif; ?>
<?php if ($stage>0): ?><button name="step" value="restart" formnovalidate>Practice with a new list</button><?php endif; ?></form></section>
<?php endif; ?></main></body></html>
