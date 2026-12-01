<?php
declare(strict_types=1);
require dirname(__DIR__).'/includes/bootstrap.php';require_once dirname(__DIR__).'/includes/agent-connection-github-v1.php';
require_login();header('Cache-Control: private, no-store');header('Referrer-Policy: no-referrer');
$pdo=db();$actor=current_user();try{$actor=vp3_dev_pr_authorize_v1($pdo,$actor);}catch(Throwable){http_response_code(403);exit('Platform administrator access required.');}
$error='';$notice='';$registration=null;$manifest=[];
try{
    if(($_SERVER['REQUEST_METHOD']??'')==='POST'){
        if(!verify_csrf()||($_POST['owner_key']??null)!==(string)$actor['id'])throw new Vp3DevelopmentGitHubErrorV1('Your session changed. Reload first.',419);
        if(($_POST['action']??'')==='register'){
            $state=bin2hex(random_bytes(32));$registration=['state'=>$state,'expires'=>time()+600,'owner'=>(int)$actor['id'],'revision'=>vp3_github_app_state_v1()['revision']];
            $manifest=vp3_github_manifest_v1($state);$_SESSION['github_app_registration_v1']=$registration;
        }elseif(($_POST['action']??'')==='save'){
            vp3_github_app_save_v1($pdo,$actor,$_POST,(string)($_POST['revision']??''));$notice='GitHub App settings saved. Each user can now install and connect their GitHub account.';
        }else throw new Vp3DevelopmentGitHubErrorV1('Choose an App setup action.',422);
    }elseif(isset($_GET['code'])||isset($_GET['state'])){
        $pending=$_SESSION['github_app_registration_v1']??[];unset($_SESSION['github_app_registration_v1']);
        if(!is_string($_GET['state']??null)||!hash_equals((string)($pending['state']??''),$_GET['state'])||($pending['expires']??0)<time()||($pending['owner']??null)!==(int)$actor['id']||!is_string($_GET['code']??null)||!preg_match('/\A[A-Za-z0-9_-]{10,200}\z/D',$_GET['code']))throw new Vp3DevelopmentGitHubErrorV1('GitHub registration expired or changed. Start again.',409);
        if(session_status()===PHP_SESSION_ACTIVE)session_write_close();
        $result=vp3_github_post_v1('https://api.github.com/app-manifests/'.$_GET['code'].'/conversions',[]);
        vp3_github_app_save_v1($pdo,$actor,['client_id'=>$result['client_id']??null,'client_secret'=>$result['client_secret']??null,'slug'=>$result['slug']??null,'name'=>$result['name']??'VP3 GitHub'],$pending['revision']);
        // This read-only user-grant integration does not need the returned private key or webhook secret.
        unset($result);$notice='GitHub App registered. Install it on selected repositories, then connect your account.';
    }
}catch(Throwable $e){$error=$e instanceof Vp3DevelopmentGitHubErrorV1?$e->getMessage():'GitHub App setup could not be completed.';}
$app=vp3_github_app_state_v1();
?>
<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>GitHub App setup | VP3 Admin</title><link rel="stylesheet" href="<?= e(url('/github-workspace-v1.css')) ?>"></head><body><main class="github-settings"><a href="<?= e(url('/admin/connections.php')) ?>">← Admin Connections</a><h1>GitHub App</h1><p>Register one official GitHub App for this VP3 installation. Members install it on selected repositories and sign in with their own GitHub account.</p>
<?php if($error): ?><p role="alert"><?= e($error) ?></p><?php endif; ?><?php if($notice): ?><p role="status"><?= e($notice) ?></p><?php endif; ?>
<p>Requested repository permissions: Metadata, Pull requests, Checks, Actions, Commit statuses and Contents, all read-only. VP3 separately asks each member which repositories and source previews it may use. Updates are checked while VP3 is open; this setup does not enable webhooks.</p>
<?php if($registration): ?><form method="post" action="https://github.com/settings/apps/new?state=<?= e($registration['state']) ?>"><input type="hidden" name="manifest" value="<?= e(json_encode($manifest,JSON_THROW_ON_ERROR|JSON_UNESCAPED_SLASHES)) ?>"><button type="submit">Continue registration on GitHub</button></form>
<?php else: ?><form method="post"><?= csrf_field() ?><input type="hidden" name="owner_key" value="<?= (int)$actor['id'] ?>"><input type="hidden" name="action" value="register"><button type="submit"><?= $app['ready']?'Register replacement App':'Register GitHub App' ?></button></form><?php endif; ?>
<details><summary>Use an existing GitHub App</summary><p>Register this callback exactly: <code><?= e(vp3_github_callback_v1()) ?></code>. Enable expiring user access tokens and PKCE. Use read-only repository permissions. A saved replacement requires members to reconnect.</p><form method="post" autocomplete="off"><?= csrf_field() ?><input type="hidden" name="owner_key" value="<?= (int)$actor['id'] ?>"><input type="hidden" name="action" value="save"><input type="hidden" name="revision" value="<?= e($app['revision']) ?>"><label>Client ID <input name="client_id" maxlength="100" required></label><label>Client secret <input name="client_secret" type="password" autocomplete="new-password" maxlength="500" required></label><label>App slug <input name="slug" maxlength="100" required></label><button type="submit">Save App credentials</button></form></details>
<?php if($app['ready']): ?><p>Configured: <?= e($app['name']) ?>. <a href="<?= e(url('/connection-github.php')) ?>">Connect your GitHub account</a></p><?php endif; ?></main></body></html>
