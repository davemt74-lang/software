<?php
declare(strict_types=1);
require __DIR__.'/includes/bootstrap.php';require_once __DIR__.'/includes/agent-connection-github-v1.php';
require_once __DIR__.'/includes/agent-connection-settings-view-v1.php';
require_permission('account.access');header('Cache-Control: private, no-store');header('Referrer-Policy: no-referrer');
$actor=current_user();$pdo=db();$error='';$notice='';$repositories=[];$callback='';$changed=false;
$embedded=($_GET['view']??'')==='specialist-settings';
if($embedded){
    header("Content-Security-Policy: frame-ancestors 'self'");
    if(!vp3_connection_settings_private_v1($actor)||($_GET['owner_user_id']??null)!==(string)$actor['id']){
        http_response_code(403);exit('GitHub settings are unavailable for this account.');
    }
}
try{
    $actor=vp3_github_user_v1($pdo,$actor);
    if(($_SERVER['REQUEST_METHOD']??'')==='POST'){
        if(!verify_csrf()||($_POST['owner_key']??null)!==(string)$actor['id'])throw new Vp3DevelopmentGitHubErrorV1('Your account or session changed. Reload this page.',419);
        $action=$_POST['action']??'';
        if($action==='start'){
            $attempt=$_POST['popup_attempt']??'';
            if(!is_string($attempt)||($attempt!==''&&!preg_match('/\A[a-f0-9]{32}\z/D',$attempt)))throw new Vp3DevelopmentGitHubErrorV1('Start GitHub authorization again.',422);
            $start=vp3_github_begin_v1($pdo,$actor);
            if($attempt!=='')$start['pending']['popup']=['attempt'=>$attempt,'origin'=>vp3_github_public_origin_v2()];
            $_SESSION['connection_github_oauth_v1']=$start['pending'];redirect($start['url']);
        }
        if(session_status()===PHP_SESSION_ACTIVE)session_write_close();
        if($action==='save'){
            $ids=$_POST['repositories']??[];if(!is_array($ids))throw new Vp3DevelopmentGitHubErrorV1('Choose repositories.',422);
            foreach($ids as &$id){if(!is_string($id)||!preg_match('/\A[1-9][0-9]{0,15}\z/D',$id))throw new Vp3DevelopmentGitHubErrorV1('Choose an installed repository.',422);$id=(int)$id;}unset($id);
            vp3_github_policy_save_v1($pdo,$actor,['revision'=>$_POST['revision']??null,'repositories'=>$ids,'updates'=>isset($_POST['updates']),'agent_read'=>isset($_POST['agent_read']),'code_read'=>isset($_POST['code_read']),'investigation_read'=>isset($_POST['investigation_read']),'workflow_retry'=>isset($_POST['workflow_retry'])]);$notice='GitHub permissions saved.';$changed=true;
        }elseif($action==='disconnect'){vp3_github_disconnect_v1($pdo,$actor,(string)($_POST['revision']??''));$notice='GitHub disconnected from VP3.';$changed=true;}
        else throw new Vp3DevelopmentGitHubErrorV1('Choose a supported GitHub action.',422);
    }else{if(session_status()===PHP_SESSION_ACTIVE)session_write_close();}
    $state=vp3_github_state_v1($pdo,$actor);
    if($state['connected'])$repositories=vp3_github_repositories_v1($pdo,$actor)['repositories'];
}catch(Throwable $e){$error=$e instanceof Vp3DevelopmentGitHubErrorV1?$e->getMessage():'GitHub is temporarily unavailable. Retry shortly.';try{$state=vp3_github_state_v1($pdo,$actor);}catch(Throwable){http_response_code(403);exit(e($error));}}
try{$callback=vp3_github_callback_v1();}catch(Throwable $e){if($error==='')$error=$e->getMessage();}
?>
<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>GitHub | VP3 Connections</title>
<link rel="stylesheet" href="<?= e(url('/chat.css?v=82')) ?>"><link rel="stylesheet" href="<?= e(url('/connections-v1.css')) ?>"><link rel="stylesheet" href="<?= e(url('/github-workspace-v1.css')) ?>"><link rel="stylesheet" href="<?= e(url('/github-connect-v2.css?v='.substr(hash_file('sha256',__DIR__.'/github-connect-v2.css'),0,12))) ?>"></head>
<body<?= $embedded?' class="github-connection-embedded" data-vp3-specialist-settings="github" data-owner-user-id="'.(int)$actor['id'].'"':'' ?> data-github-connection data-owner-key="<?= (int)$actor['id'] ?>" data-csrf="<?= e(csrf_token()) ?>" data-state-endpoint="<?= e(url('/api/agent-github-v1.php')) ?>" data-github-settings-changed="<?= $changed?'1':'0' ?>" data-github-origin="<?= e($callback!==''?vp3_github_public_origin_v2():'') ?>">
<?php if(!$embedded): ?>
<div class="chat-app"><?php $mainSidebarUser=$actor;$mainSidebarActive='connections';require __DIR__.'/includes/main-sidebar.php'; ?><div class="chat-sidebar-backdrop" id="chatSidebarBackdrop"></div><main class="chat-main connections-main">
<?php $memberHeaderUser=$actor;$memberHeaderTitle='GitHub';require __DIR__.'/includes/member-header.php'; ?>
<?php endif; ?>
<div class="connections-content github-settings"><?php if(!$embedded): ?><a href="<?= e(url('/connections.php')) ?>">← Connections</a><?php endif; ?><h1>GitHub account &amp; repositories</h1><p>Choose repositories for private PR tracking and Canvas links. Your GitHub account keeps control of repository access.</p>
<?php if($error): ?><p role="alert"><?= e($error) ?></p><?php endif; ?><?php if($notice): ?><p role="status"><?= e($notice) ?></p><?php endif; ?>
<?php if(!$state['app']['ready']): ?><p>The platform administrator needs to register the GitHub App.</p><?php if(user_has_role('admin',$actor,true)): ?><a href="<?= e(url('/admin/github-app.php')) ?>"<?= $embedded?' target="_top"':'' ?>>Set up the GitHub App</a><?php endif; ?>
<?php else: ?>
<?php if($state['app']['slug']!==''): ?><p><a target="_blank" rel="noopener noreferrer" href="https://github.com/apps/<?= e($state['app']['slug']) ?>/installations/new">Install the VP3 GitHub App and choose repositories</a></p><?php endif; ?>
<form method="post" data-github-auth><?= csrf_field() ?><input type="hidden" name="owner_key" value="<?= (int)$actor['id'] ?>"><input type="hidden" name="action" value="start"><input type="hidden" name="popup_attempt" value=""><p><?= $state['connected']?'Connected as '.e($state['login']):'No current GitHub connection.' ?></p><button class="connections-button github-authorize-button" type="submit" <?= $callback!==''&&$state['reason']!=='upgrade_required'?'':'disabled' ?>><?= $state['connected']?'Reconnect GitHub':'Continue with GitHub' ?></button><p role="status" aria-live="polite" data-github-auth-status>Authorization opens in a GitHub window. Keep this page open.</p></form>
<?php if($state['connected']): $selected=array_column($state['repositories'],'id'); ?>
<form method="post" class="github-policy"><?= csrf_field() ?><input type="hidden" name="owner_key" value="<?= (int)$actor['id'] ?>"><input type="hidden" name="revision" value="<?= e($state['revision']) ?>"><input type="hidden" name="action" value="save">
<fieldset><legend>Repositories available to VP3 (up to 20)</legend><?php foreach($repositories as $repo): ?><label><input type="checkbox" name="repositories[]" value="<?= $repo['id'] ?>" <?= in_array($repo['id'],$selected,true)?'checked':'' ?>> <?= e($repo['full_name']) ?><?= $repo['private']?' · Private':'' ?></label><?php endforeach; ?><?php if(!$repositories): ?><p>Install the App on a repository, then reload this page.</p><?php endif; ?></fieldset>
<label><input type="checkbox" name="updates" <?= $state['updates']?'checked':'' ?>> Post PR milestone updates to my private Agent Chat, GitHub feed and notifications</label>
<label><input type="checkbox" name="agent_read" <?= $state['agent_read']?'checked':'' ?>> Allow the GitHub specialist to read saved PR findings for my private Agent</label>
<label><input type="checkbox" name="code_read" <?= $state['code_read']?'checked':'' ?>> Allow explicit source-file previews in linked Coding Canvases</label>
<label><input type="checkbox" name="investigation_read" <?= !empty($state['investigation_read'])?'checked':'' ?>> Investigate failed watched PRs using bounded job logs, annotations, changed file names and previous runs</label>
<label><input type="checkbox" name="workflow_retry" <?= !empty($state['workflow_retry'])?'checked':'' ?>> Allow separately reviewed retries of failed PR workflow jobs</label>
<p class="muted">Each retry needs approval in its original Chat. The installed GitHub App must have Actions write permission, and your GitHub account must have repository write access. The default App registration remains read-only.</p>
<p>Failure investigation requires updates, Agent reading and proactive specialist access. Raw logs and annotation messages are not retained. Only provisional findings are saved. No retries, code edits or merges are authorized.</p>
<p>Tracking reads repository metadata, checks and reviews. Source previews require the separate permission above. No repository changes or merges are granted.</p><button class="connections-button" type="submit">Save repository access</button></form>
<p><a href="<?= e(url('/github-workspace.php')) ?>"<?= $embedded?' target="_blank" rel="noopener noreferrer"':'' ?>>Open GitHub specialist &amp; PR tracking</a><?php if(user_has_role('admin',$actor,true)): ?> · <a href="<?= e(url('/admin/agent-development.php?view=prs')) ?>"<?= $embedded?' target="_blank" rel="noopener noreferrer"':'' ?>>Admin Development tracker</a><?php endif; ?></p>
<?php endif; ?>
<?php if($state['disconnect_revision']!==''): ?>
<form method="post"><?= csrf_field() ?><input type="hidden" name="owner_key" value="<?= (int)$actor['id'] ?>"><input type="hidden" name="revision" value="<?= e($state['disconnect_revision']) ?>"><input type="hidden" name="action" value="disconnect"><button class="connections-button connections-secondary" type="submit">Disconnect GitHub</button></form>
<?php endif; ?><?php endif; ?></div><?php if(!$embedded): ?></main></div><?php endif; ?>
<script src="<?= e(url('/github-connect-v2.js?v='.substr(hash_file('sha256',__DIR__.'/github-connect-v2.js'),0,12))) ?>" defer></script></body></html>
