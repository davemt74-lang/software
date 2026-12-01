<?php
declare(strict_types=1);
$githubAdminUser=$memberHeaderUser??current_user();
if($githubAdminUser&&user_has_role('admin',$githubAdminUser,true)&&has_permission('admin.access',$githubAdminUser,true)
    &&(!function_exists('vp3_participant_scope_v1')||vp3_participant_scope_v1()===null)):
?>
<aside class="vp3-github-update" data-github-admin-update hidden aria-label="GitHub update" style="position:fixed;right:20px;bottom:112px;max-width:min(430px,calc(100vw - 40px));padding:16px;border:1px solid #d6dde7;border-radius:14px;background:white;box-shadow:0 8px 30px #16203122;z-index:75">
<strong>GitHub update</strong><p data-github-update-text role="status" aria-live="polite" style="overflow-wrap:anywhere"></p><a href="<?= e(url('/admin/agent-development.php?view=prs')) ?>">Review PR</a> · <a href="<?= e(url('/github-workspace.php')) ?>">All updates</a> <button type="button" data-github-update-dismiss style="margin-left:10px;min-height:36px">Dismiss</button></aside>
<script>window.VP3_GITHUB_ADMIN_UPDATES_V1=<?= json_encode(['owner_key'=>(string)$githubAdminUser['id'],'csrf'=>csrf_token(),'tracker'=>url('/api/agent-development-github-v1.php'),'github'=>url('/api/agent-github-v1.php')],JSON_HEX_TAG|JSON_HEX_AMP|JSON_HEX_APOS|JSON_HEX_QUOT|JSON_THROW_ON_ERROR) ?>;</script><script src="<?= e(url('/github-admin-updates-v1.js?v='.substr(hash_file('sha256',__DIR__.'/../github-admin-updates-v1.js'),0,12))) ?>" defer></script>
<?php endif; ?>
