<?php
declare(strict_types=1);
require __DIR__ . '/includes/bootstrap.php';
header('Cache-Control: private, no-store');
if ($_SERVER['REQUEST_METHOD'] === 'POST' && verify_csrf() && isset($_SESSION['user_id'])) {
    logout_user();
    if (!empty($_SESSION['vp3_logout_pending'])) vp3_web_unavailable_v1();
    redirect(url('/index.php'));
}
// Old links, crawlers and previews must never revoke a browser.
if ($_SERVER['REQUEST_METHOD'] !== 'GET') http_response_code(419);
if (empty($_SESSION['user_id'])) {
    // A lost PHP session leaves no usable anti-forgery token. Restore on a
    // navigation, then ask for confirmation instead of accepting a stale POST.
    if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_COOKIE[VP3_WEB_COOKIE])) {
        header('Location: '.url('/logout.php'),true,303);
        exit;
    }
    redirect(url('/home.php'));
}
?>
<!doctype html><html lang="en"><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<title>VP3 · Log out</title><main style="max-width:28em;margin:14vh auto;padding:1em;font:17px/1.5 system-ui">
<h1>Log out of this browser?</h1><p>All tabs in this browser profile will sign out. Your other browsers will stay signed in.</p>
<form method="post" action="<?= e(url('/logout.php')) ?>"><?= csrf_field() ?>
<button type="submit" style="font:inherit;padding:.5em 1em">Log out</button> <a href="<?= e(url('/home.php')) ?>">Cancel</a></form></main></html>
