<?php
declare(strict_types=1);

// Keep even the short-lived request nonce out of referrers, login, and application analytics.
header('Referrer-Policy: no-referrer');
$connectQuery = $_GET;
$_GET = [];
$_REQUEST = $_POST;
$_SERVER['QUERY_STRING'] = '';
$_SERVER['REQUEST_URI'] = explode('?', $_SERVER['REQUEST_URI'] ?? '/music-site-connect.php', 2)[0];
require __DIR__.'/includes/bootstrap.php';
require_once __DIR__.'/includes/music-site-connect-v1.php';
require_once __DIR__.'/includes/vp3-public.php';

$nonce = bin2hex(random_bytes(16));
header('Cache-Control: private, no-store, max-age=0');
header('X-Robots-Tag: noindex, nofollow');
header('X-Frame-Options: DENY');
header("Content-Security-Policy: default-src 'none'; base-uri 'none'; form-action 'self'; frame-ancestors 'none'; style-src 'self' 'nonce-$nonce'; script-src 'nonce-$nonce'");
$path = url('/music-site-connect.php');
$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
$sessionKey = 'music_site_connect_v1';
$state = 'error';
$user = null;
$message = '';
$proofCheck = '';
try {
    if (!in_array($method, ['GET', 'POST'], true)) {
        header('Allow: GET, POST');
        music_provider_v1_error('method', 405, 'Open this request from Stoneward.');
    }
    if ($method === 'GET' && $connectQuery) {
        $request = music_site_connect_v1_start($connectQuery, time());
        $request['progress_key']=hash('sha256','progress:'.$connectQuery['request']);
        music_connect_progress_write(db(),$request,'arrived');
        $_SESSION[$sessionKey] = ['request'=>$request];
        redirect($path);
    }
    $pending = $_SESSION[$sessionKey] ?? [];
    $request = $pending['request'] ?? [];
    // Back from a completed same-tab approval may revisit the now consumed form.
    // Show neutral navigation help without reissuing a grant or assuming success.
    if ($method === 'GET' && !$request) {
        $state = 'return';
    } else {
        music_site_connect_v1_check($request, time());
        if (!is_logged_in()) {
            music_connect_progress_write(db(),$request,'signin');
            // VP3 consumes this fixed local destination once after native login.
            // Keep the artist site, proof and return path out of the sign-in URL.
            vp3_funnel_capture(['return_to'=>$path]);
            redirect(url('/login.php'));
        }
        require_login();
        $user = current_user();
        $pdo = db();
        if (!$pdo) music_provider_v1_error('unavailable', 503, 'The music workspace is temporarily unavailable.');
        if ($method === 'POST') {
            if ($connectQuery || !is_string($_POST['csrf_token'] ?? null) || !verify_csrf()
                || ($pending['user_id'] ?? null) !== (int)$user['id'] || !is_string($_POST['form_id'] ?? null)
                || !hash_equals($pending['form_id'] ?? '', $_POST['form_id'])) {
                music_provider_v1_error('forbidden', 403, 'This form has changed. Review the latest request before connecting.');
            }
            unset($_SESSION[$sessionKey]);
            session_write_close();
            if (($_POST['action'] ?? '') === 'cancel') {
                if (($request['v']??1)===2) {
                    $pdo->prepare("UPDATE music_provider_requests_v2 SET state='cancelled'
                        WHERE request_hash=? AND origin=? AND state='pending'")
                        ->execute([$request['request_hash'],$request['origin']]);
                }
                $state = 'cancelled';
                music_connect_progress_write($pdo,$request,'cancelled');
            } else {
                $result = music_site_connect_v1_approve($pdo, (int)$user['id'], $pending, $_POST);
                $workspaceId = (int)$_POST['workspace_id'];
                $state = 'connected';
                music_connect_progress_write($pdo,$request,'approved');
            }
        } else {
            $pending = music_site_connect_v1_review($pdo, $user, $request, music_provider_v1_now(),
                (int)($_SESSION['music_workspace_id'] ?? 0));
            $request = $pending['request'];
            $preferred = $pending['preferred'];
            $reconnecting = $preferred !== null && $pending['workspaces'][$preferred]['snapshot']['site_id'] !== null;
            $_SESSION[$sessionKey] = $pending;
            $state = 'review';
            music_connect_progress_write($pdo,$request,'review');
        }
    }
} catch (MusicProviderV1Exception $error) {
    $phase = 'failed';
    if (str_starts_with($error->publicCode, 'verification_')) {
        $reason = $error->details['proof_reason'] ?? null;
        $phase = in_array($reason, MUSIC_CONNECT_PROOF_REASONS, true) ? 'proof_'.$reason : 'proof_failed';
        $proofCheck = $error->details['check'] ?? '';
    }
    music_connect_progress_write($pdo??null,$request??[],$phase);
    http_response_code($error->httpStatus);
    $message = $error->getMessage();
} catch (Throwable) {
    http_response_code(503);
    $message = 'VP3 could not finish the connection. Check Sites & streaming and try again from Stoneward.';
}
$title = match ($state) {
    'review' => 'Connect Stoneward to VP3',
    'connected' => 'Site connected',
    'cancelled' => 'Connection cancelled',
    'return' => 'Return to Stoneward',
    default => 'Connection unavailable',
};
?><!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<title><?= e($title) ?> · VP3</title>
<link rel="stylesheet" href="<?= e(url('/assets/css/music-provider-sites-v1.css')) ?>">
<style nonce="<?= $nonce ?>">
*{box-sizing:border-box}
body{margin:0;font:15px/1.5 system-ui,sans-serif}
main{max-width:610px;margin:auto;padding:clamp(20px,5vh,68px) 16px}
header,.brand,.actions,.pair{display:flex;align-items:center;gap:12px;flex-wrap:wrap}
header,.pair{justify-content:space-between}
header{margin-bottom:20px;padding:0 2px}
.brand{font-size:22px;letter-spacing:-.05em;color:#17263b}
.vp3-public-mark{display:grid;grid-template:repeat(2,8px)/repeat(2,8px);gap:3px;transform:rotate(45deg);margin:0 3px}
.vp3-public-mark i{background:currentColor;border-radius:1px}
.account,small,p{color:#516076;overflow-wrap:anywhere}
.account,small{font-size:13px}
article{border:1px solid #dce2ea;border-radius:20px;box-shadow:0 10px 28px #132b4908;background:white;padding:clamp(18px,4vw,32px)}
h1{font-size:clamp(26px,5vw,34px);letter-spacing:-.045em;line-height:1.12;margin:0 0 12px}
p{margin:0 0 16px}
.pair{background:#eef4fc;border:1px solid #d7e4f4;border-radius:12px;color:#163e70;padding:14px 16px;margin-bottom:16px}
.pair strong,.workspace strong{display:block;overflow-wrap:anywhere}
.workspace{margin:0 0 16px}
.policy{margin:0 0 16px;border-left:3px solid #28655e;padding:3px 0 3px 12px;overflow-wrap:anywhere}
.policy small{display:block;margin-top:4px}
.policy code{font-size:13px;letter-spacing:0}
.workspace strong{font-size:18px;color:#17263b}
code{font:bold 20px/1.25 ui-monospace,monospace;letter-spacing:.07em}
label,small{display:block}
label{font-size:14px;font-weight:650}
small{font-weight:400;margin-top:3px}
select{display:block;width:100%;border:1px solid #bcc7d6;border-radius:10px;padding:12px 8px;font:inherit;font-size:16px;color:inherit;background:white;margin:6px 0 12px}
.choice{display:flex;align-items:flex-start;gap:10px;margin:16px 0;cursor:pointer}
input{flex:none;width:18px;height:18px;accent-color:#193d68;margin:2px 0}
[hidden]{display:none}
.actions{border-top:1px solid #e1e6ed;padding-top:18px;margin-top:20px}
.actions .music-sites-button{min-height:46px;font-size:14px}
.actions .primary{flex:1}
:focus-visible{outline:3px solid #2b6cc5;outline-offset:3px}
</style>
</head>
<body class="music-provider-page">
<main>
<header><div class="brand"><?= vp3_public_brand() ?></div>
<?php if ($user): ?><span class="account">Signed in as <?= e($user['email'] ?? $user['display_name']) ?></span><?php endif; ?></header>
<article>
<p class="music-sites-kicker">VP3 Connect</p>
<h1><?= e($title) ?></h1>
<?php if ($state === 'return'): ?>
<p>There is no pending approval in this tab. Return to Stoneward Admin → Settings → VP3 Connect to check your connection or start a new request.</p>
<?php elseif ($state === 'review'): ?>
<p>Only continue if you started this request in your Stoneward admin.</p>
<div class="pair">
<div><small>Artist site</small><strong><?= e($request['origin']) ?></strong></div>
<div><small>Verification code</small><code><?= e(strtoupper(substr($request['request_hash'], 0, 8))) ?></code></div>
</div>
<form method="post" action="<?= e($path) ?>" autocomplete="off">
<?= csrf_field() ?>
<input type="hidden" name="form_id" value="<?= e($pending['form_id']) ?>">
<?php if (($request['v']??1)===2): $record=$request['prepared']; $mode=$record['security']; ?>
<section class="policy" aria-label="Connection security">
<strong><?= e(match($mode) {
    'standard'=>'Standard · Installation approval',
    'https'=>'Enhanced · HTTPS verification',
    'dns'=>'Enhanced · DNS verification',
    'managed'=>'Enhanced · Managed hosting',
}) ?></strong>
<?php if ($mode==='standard'): ?>
<small>This installation supplied the address above. VP3 has not verified domain ownership. Public artist details and campaigns require Enhanced security.</small>
<?php elseif ($mode==='dns'): ?>
<small>Confirm this TXT record is published before approving. Keep it in place for renewal.</small>
<code>_vp3-connect.<?= e(substr($request['origin'],8)) ?><br>vp3-connect=<?= e($record['challenge']) ?></code>
<?php else: ?>
<small>VP3 checks domain control before approval and on each renewal.</small>
<?php endif; ?>
<small>Access lasts <?= (int)$record['ttl_days'] ?> days. Stoneward can renew automatically while authorized. Revoke access in Sites &amp; streaming.</small>
</section>
<?php endif; ?>
<?php if (count($pending['workspaces']) === 1): ?>
<div class="workspace"><small>Music workspace</small><strong><?= e($pending['workspaces'][$preferred]['name']) ?></strong></div>
<input type="hidden" name="workspace_id" value="<?= (int)$preferred ?>">
<?php else: ?>
<label for="workspace">Music workspace</label>
<select id="workspace" name="workspace_id" required>
<?php if ($preferred === null): ?><option value="">Choose a workspace</option><?php endif; ?>
<?php foreach ($pending['workspaces'] as $id=>$choice): $existing = $choice['snapshot']['site_id'] !== null; ?>
<option value="<?= (int)$id ?>" data-reconnect="<?= $existing ? '1' : '0' ?>"<?= $id === $preferred ? ' selected' : '' ?>><?= e($choice['name']) ?><?= $existing ? ' · Connected' : '' ?></option>
<?php endforeach; ?>
</select>
<?php endif; ?>
<p>Stoneward will be able to browse your public catalog, select songs and stream them on this site.</p>
<?php if (($request['v']??1)===2): ?>
<label class="choice"><input type="checkbox" name="confirm" value="1" required><span>I matched the site and eight-character code in Stoneward.</span></label>
<?php endif; ?>
<p id="replacement"<?= $reconnecting ? '' : ' hidden' ?>>Reconnecting replaces this site's access and keeps your song selection. To keep publishing enabled, allow it again below.</p>
<label class="choice"><input type="checkbox" name="publish" value="1"><span>Allow song publishing <small>Optional. Stoneward admins can publish songs, albums, credits and artwork here. They can update details and covers for this site’s uploads. Streaming selection stays separate.</small></span></label>
<small>You can revoke access in Sites &amp; streaming.</small>
<div class="actions">
<button class="music-sites-button primary" type="submit" name="action" value="<?= $reconnecting ? 'reconnect' : 'connect' ?>" id="approve"><?= $reconnecting ? 'Reconnect site' : 'Connect site' ?></button>
<button class="music-sites-button" type="submit" name="action" value="cancel" formnovalidate>Cancel</button>
</div>
</form>
<?php if (count($pending['workspaces']) > 1): ?>
<script nonce="<?= $nonce ?>">
const workspace = document.getElementById('workspace');
const replacement = document.getElementById('replacement');
const approve = document.getElementById('approve');
function showAccess() {
    const reconnect = workspace.selectedOptions[0]?.dataset.reconnect === '1';
    replacement.hidden = !reconnect;
    approve.value = reconnect ? 'reconnect' : 'connect';
    approve.textContent = reconnect ? 'Reconnect site' : 'Connect site';
}
workspace.addEventListener('change', () => {
    document.querySelectorAll('input[type=checkbox]').forEach(input => input.checked = false);
    showAccess();
});
showAccess();
</script>
<?php endif; ?>
<?php else: ?>
<?php if ($state === 'connected'): ?>
<p><strong><?= e($request['origin']) ?></strong> is connected to <strong><?= e($pending['workspaces'][$workspaceId]['name']) ?></strong>. Song publishing is <?= $result['publishing'] ? 'enabled' : 'off' ?>.</p>
<?php elseif ($state === 'cancelled'): ?><p>No changes were made.</p>
<?php else: ?><p role="alert"><?= e($message) ?></p>
<?php if ($proofCheck !== ''): ?><p><small><?= e($proofCheck) ?></small></p>
<p>No connection was changed. After correcting the issue, start a new request in Stoneward.</p><?php endif; ?>
<?php endif; ?>
<p>Return to Stoneward Admin → Settings → VP3 Connect to check the connection.</p>
<?php $sameTabStandard = empty($request['popup']) && ($request['prepared']['security']??null)==='standard'; ?>
<?php if ($sameTabStandard): ?>
<p>Reopen Stoneward Admin from your saved site address or choose the original Settings page from your browser’s Back history. <?= $state === 'connected' ? 'Your approval stays saved.' : '' ?></p>
<?php endif; ?>
<div class="actions"><?php if (!$sameTabStandard): ?><button class="music-sites-button primary" type="button" id="close">Return to Stoneward</button><?php endif; ?>
<?php if ($state === 'connected'): ?><a class="music-sites-button" href="<?= e(url('/music-sites.php?workspace='.$workspaceId)) ?>">Sites &amp; streaming</a><?php endif; ?></div>
<script nonce="<?= $nonce ?>">
document.getElementById('close')?.addEventListener('click', function () {
    <?php if ($state === 'connected' && empty($request['popup']) && ($request['prepared']['security']??null)!=='standard'): ?>
    window.location.replace(<?=json_encode($request['origin'].'/admin/?view=settings#vp3-return',JSON_HEX_AMP|JSON_HEX_TAG)?>);
    return;
    <?php endif; ?>
    window.close();
    this.textContent = 'Close this tab to return';
    this.disabled = true;
});
<?php if ($state === 'connected' && !empty($request['popup'])): ?>
window.setTimeout(() => window.close(), 800);
<?php endif; ?>
</script>
<?php endif; ?>
</article>
</main>
</body>
</html>
